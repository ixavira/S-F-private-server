<?php

declare(strict_types=1);

/**
 * Schedules economy reconciliation after the game response and outside the
 * autonomous-player process. The scanner has its own lock, cadence and result
 * file, so a slow database pass cannot stall world allocation or gameplay.
 */
function sf_ei_register_web_bootstrap(PDO $db): void
{
    if (PHP_SAPI === 'cli' || defined('SF_ECONOMY_BOOTSTRAP_REGISTERED')) return;
    define('SF_ECONOMY_BOOTSTRAP_REGISTERED', true);

    if (empty($GLOBALS['economyIntegrityAutoRemediate'])) return;
    register_shutdown_function(static function () use ($db): void {
        sf_ei_web_bootstrap_tick($db);
    });
}

function sf_ei_runtime_dir(): string
{
    return dirname(__DIR__) . DIRECTORY_SEPARATOR . 'tmp';
}

function sf_ei_result_path(): string
{
    return sf_ei_runtime_dir() . DIRECTORY_SEPARATOR . 'economy-integrity-result.json';
}

function sf_ei_result_is_fresh(int $interval): bool
{
    $path = sf_ei_result_path();
    clearstatcache(true, $path);
    if (!is_file($path) || (int) @filemtime($path) <= time() - $interval) return false;
    $payload = json_decode((string) @file_get_contents($path), true);
    return is_array($payload)
        && (int) ($payload['updated_at'] ?? 0) > time() - $interval
        && in_array((string) ($payload['status'] ?? ''), ['ok', 'partial'], true);
}

/** @param array<string,mixed> $summary */
function sf_ei_write_worker_result(array $summary, string $status = 'ok', string $error = ''): void
{
    $runtime = sf_ei_runtime_dir();
    if (!is_dir($runtime) && !@mkdir($runtime, 0775, true) && !is_dir($runtime)) return;
    $payload = [
        'updated_at' => time(),
        'status' => $status,
        'worlds' => count((array) ($summary['worlds'] ?? [])),
        'corrected_mush' => (int) ($summary['corrected_mush'] ?? 0),
        'review_flags' => (int) ($summary['review_flags'] ?? 0),
        'errors' => (int) ($summary['errors'] ?? 0),
        'error' => mb_substr(str_replace(["\r", "\n"], ' ', $error), 0, 300),
    ];
    @file_put_contents(sf_ei_result_path(), json_encode($payload, JSON_UNESCAPED_SLASHES), LOCK_EX);
}

function sf_ei_resolve_cli_binary(): ?string
{
    $exe = PHP_OS_FAMILY === 'Windows' ? 'php.exe' : 'php';
    $candidates = [];
    if (preg_match('/^php(?:\.exe)?$/i', basename(PHP_BINARY))) $candidates[] = PHP_BINARY;
    $ini = php_ini_loaded_file();
    if (is_string($ini) && $ini !== '') $candidates[] = dirname($ini) . DIRECTORY_SEPARATOR . $exe;
    if (defined('PHP_BINDIR')) $candidates[] = PHP_BINDIR . DIRECTORY_SEPARATOR . $exe;
    $candidates[] = dirname(PHP_BINARY) . DIRECTORY_SEPARATOR . $exe;
    if (PHP_OS_FAMILY !== 'Windows') {
        $candidates[] = '/usr/bin/php';
        $candidates[] = '/usr/local/bin/php';
    }
    foreach (array_unique($candidates) as $candidate) {
        if (is_file($candidate) && is_executable($candidate)) return $candidate;
    }
    return null;
}

function sf_schedule_world_maintenance(int $world): void
{
    if (PHP_SAPI === 'cli' || $world < 1) return;
    register_shutdown_function(static function () use ($world): void {
        $path = sf_ei_runtime_dir() . "/world-$world-maintenance.lock";
        if (@filemtime($path) > time() - 60) return;
        $lock = @fopen($path, 'c+');
        if (!$lock) return;
        try {
            if (!flock($lock, LOCK_EX | LOCK_NB)) return;
            rewind($lock);
            if ((int) stream_get_contents($lock) > time() - 60) return;
            if (sf_ei_spawn_worker($world)) {
                rewind($lock);
                fwrite($lock, (string) time());
            } else {
                error_log("World $world maintenance needs the CLI worker.");
            }
        } finally {
            fclose($lock);
        }
    });
}

function sf_ei_spawn_worker(int $world = 0): bool
{
    $php = sf_ei_resolve_cli_binary();
    $script = dirname(__DIR__) . '/tools/' . ($world > 0 ? 'world_maintenance.php' : 'economy_integrity.php');
    $args = $world > 0 ? ' ' . $world : ' --quiet';
    if ($php === null || !is_file($script)) return false;

    if (PHP_OS_FAMILY === 'Windows' && is_callable('popen')) {
        $command = 'start "" /B "' . str_replace('"', '""', $php) . '" "'
            . str_replace('"', '""', $script) . '"' . $args . ' >NUL 2>&1';
        $handle = @popen($command, 'r');
        if (is_resource($handle)) {
            @pclose($handle);
            return true;
        }
    }

    if (PHP_OS_FAMILY !== 'Windows' && is_callable('exec')) {
        $command = 'nohup ' . escapeshellarg($php) . ' ' . escapeshellarg($script)
            . $args . ' >/dev/null 2>&1 &';
        @exec($command, $discard, $status);
        return $status === 0;
    }

    return false;
}

function sf_ei_web_fallback(PDO $db): void
{
    if (function_exists('fastcgi_finish_request')) @fastcgi_finish_request();
    @ignore_user_abort(true);
    @set_time_limit(55);

    $runtime = sf_ei_runtime_dir();
    $workerLockPath = $runtime . DIRECTORY_SEPARATOR . 'economy-integrity-worker.lock';
    $workerLock = @fopen($workerLockPath, 'c+');
    if (!is_resource($workerLock) || !@flock($workerLock, LOCK_EX | LOCK_NB)) {
        if (is_resource($workerLock)) @fclose($workerLock);
        return;
    }

    try {
        $summary = sf_ei_scan_configured_worlds($db);
        $status = (int) ($summary['errors'] ?? 0) > 0 ? 'partial' : 'ok';
        sf_ei_write_worker_result($summary, $status);
    } catch (Throwable $e) {
        sf_ei_write_worker_result([], 'error', $e->getMessage());
        error_log('[economy-integrity bootstrap] ' . $e->getMessage());
    } finally {
        @flock($workerLock, LOCK_UN);
        @fclose($workerLock);
    }
}

function sf_ei_web_bootstrap_tick(PDO $db): void
{
    if (empty($GLOBALS['economyIntegrityAutoRemediate'])) return;
    $runtime = sf_ei_runtime_dir();
    if (!is_dir($runtime) && !@mkdir($runtime, 0775, true) && !is_dir($runtime)) return;

    $interval = max(30, (int) ($GLOBALS['economyIntegrityScanIntervalSeconds'] ?? 300));
    if (sf_ei_result_is_fresh($interval)) return;

    $lockPath = $runtime . DIRECTORY_SEPARATOR . 'economy-integrity-bootstrap.lock';
    $lock = @fopen($lockPath, 'c+');
    if (!is_resource($lock) || !@flock($lock, LOCK_EX | LOCK_NB)) {
        if (is_resource($lock)) @fclose($lock);
        return;
    }

    try {
        if (sf_ei_result_is_fresh($interval)) return;
        $attemptPath = $runtime . DIRECTORY_SEPARATOR . 'economy-integrity-spawn-attempt';
        clearstatcache(true, $attemptPath);
        if (is_file($attemptPath) && (int) @filemtime($attemptPath) > time() - min(30, $interval)) return;
        @touch($attemptPath);

        if (!sf_ei_spawn_worker()) sf_ei_web_fallback($db);
    } finally {
        @flock($lock, LOCK_UN);
        @fclose($lock);
    }
}
