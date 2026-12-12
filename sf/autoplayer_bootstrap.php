<?php

declare(strict_types=1);

/* ★ 2026-12: second pass of the admin "Game Settings" overrides. This file is the
   last thing settings.php loads, so values settings.php defines late (premium,
   boosts, arena, portraits) are now set and can be overridden. */
require_once __DIR__ . '/live_settings.php';
sf_live_settings_apply();

require_once __DIR__ . '/autoplayer_request_auth.php';

const SF_AP_EXPECTED_BUILD = '2026.08.30-continuous-player-progression-v7';

/**
 * Registers a zero-setup web bootstrap for the autonomous-player worker.
 * The normal request is allowed to finish before any worker lifecycle work.
 *
 * @param array<string,mixed> $config
 */
function sf_ap_register_web_bootstrap(array $config): void
{
    /* This must run before the worker User-Agent recursion guard: a signed
       accountcreate request still uses that agent and needs its per-request IP
       exemption to be visible later in req.php. */
    sf_ap_register_signed_request_ip_exemption();

    if (PHP_SAPI === 'cli' || defined('SF_AUTOPLAYER_BOOTSTRAP_REGISTERED')) {
        return;
    }
    define('SF_AUTOPLAYER_BOOTSTRAP_REGISTERED', true);

    $webshopPage = strtolower(trim((string) ($_GET['page'] ?? '')));
    if ($webshopPage !== '' && sf_ap_request_auth_valid('webshop:' . $webshopPage)) {
        return;
    }

    $workerAgent = trim((string) ($config['user_agent'] ?? ''));
    $requestAgent = trim((string) ($_SERVER['HTTP_USER_AGENT'] ?? ''));
    if ($workerAgent !== '' && hash_equals($workerAgent, $requestAgent)) {
        return;
    }

    register_shutdown_function(static function () use ($config): void {
        sf_ap_web_bootstrap_tick($config);
    });
}

/** @param array<string,mixed> $config */
function sf_ap_web_bootstrap_tick(array $config): void
{
    $runtime = dirname(__DIR__) . DIRECTORY_SEPARATOR . 'tmp';
    if (!is_dir($runtime) && !@mkdir($runtime, 0775, true) && !is_dir($runtime)) {
        return;
    }

    $enabled = !empty($config['enabled']);
    $dryRun = !empty($config['dry_run']);
    $stopFile = $runtime . DIRECTORY_SEPARATOR . 'autoplayers-daemon.stop';
    if (!$enabled || $dryRun) {
        @file_put_contents($stopFile, (string) time(), LOCK_EX);
        return;
    }

    if (is_file($stopFile)) {
        @unlink($stopFile);
    }

    $heartbeat = $runtime . DIRECTORY_SEPARATOR . 'autoplayers-daemon.heartbeat';
    $configFingerprint = sf_ap_bootstrap_config_fingerprint($config);
    if (sf_ap_heartbeat_is_fresh($heartbeat, 90, $configFingerprint, SF_AP_EXPECTED_BUILD)) {
        return;
    }

    $lockPath = $runtime . DIRECTORY_SEPARATOR . 'autoplayers-bootstrap.lock';
    $lock = @fopen($lockPath, 'c+');
    if (!is_resource($lock) || !@flock($lock, LOCK_EX | LOCK_NB)) {
        if (is_resource($lock)) {
            @fclose($lock);
        }
        return;
    }

    try {
        clearstatcache(true, $heartbeat);
        if (sf_ap_heartbeat_is_fresh($heartbeat, 90, $configFingerprint, SF_AP_EXPECTED_BUILD)) {
            return;
        }

        /* A previous release treated a recently touched heartbeat as healthy
           even when the supervisor reported that it could not launch a child.
           Ask that unhealthy/stale-config supervisor to stop, then let the new
           code start a clean one. The web fallback below remains available if
           the hosting runtime delays process termination. */
        $unhealthySupervisorAlive = false;
        if (sf_ap_heartbeat_is_recent($heartbeat, 90)) {
            $beforeHeartbeat = is_file($heartbeat) ? (string) @file_get_contents($heartbeat) : '';
            @file_put_contents($stopFile, (string) time(), LOCK_EX);
            for ($wait = 0; $wait < 20; $wait++) {
                usleep(100000);
                clearstatcache(true, $heartbeat);
                if (!is_file($heartbeat)) break;
            }
            clearstatcache(true, $heartbeat);
            if (is_file($heartbeat)) {
                $afterHeartbeat = (string) @file_get_contents($heartbeat);
                $unhealthySupervisorAlive = $afterHeartbeat !== $beforeHeartbeat;
                if (!$unhealthySupervisorAlive) {
                    @unlink($heartbeat);
                }
            }
            if (!$unhealthySupervisorAlive) {
                @unlink($stopFile);
            }
        }

        $attemptFile = $runtime . DIRECTORY_SEPARATOR . 'autoplayers-spawn-attempt';
        $lastAttempt = is_file($attemptFile) ? (int) @filemtime($attemptFile) : 0;
        $spawned = false;
        if (!$unhealthySupervisorAlive && $lastAttempt <= time() - 20) {
            @touch($attemptFile);
            $spawned = sf_ap_spawn_supervisor();
            if ($spawned) {
                usleep(250000);
            }
        }

        clearstatcache(true, $heartbeat);
        if (!sf_ap_heartbeat_is_fresh($heartbeat, 90, $configFingerprint, SF_AP_EXPECTED_BUILD)) {
            sf_ap_run_web_fallback($runtime);
        }
    } finally {
        @flock($lock, LOCK_UN);
        @fclose($lock);
    }
}

function sf_ap_bootstrap_config_fingerprint(array $config): string
{
    ksort($config, SORT_STRING);
    return hash('sha256', (string) json_encode($config, JSON_UNESCAPED_SLASHES));
}

function sf_ap_heartbeat_is_recent(string $path, int $maxAge): bool
{
    clearstatcache(true, $path);
    return is_file($path) && (int) @filemtime($path) >= time() - $maxAge;
}

function sf_ap_heartbeat_is_fresh(string $path, int $maxAge, string $expectedFingerprint = '',
    string $expectedBuild = ''): bool
{
    if (!sf_ap_heartbeat_is_recent($path, $maxAge)) {
        return false;
    }
    $payload = json_decode((string) @file_get_contents($path), true);
    if (!is_array($payload)) {
        return false;
    }
    if ($expectedFingerprint !== ''
        && !hash_equals($expectedFingerprint, (string) ($payload['config_fingerprint'] ?? ''))) {
        return false;
    }
    if ($expectedBuild !== '' && !hash_equals($expectedBuild, (string) ($payload['build'] ?? ''))) {
        return false;
    }
    return in_array((string) ($payload['status'] ?? ''), ['starting', 'ok', 'already_running'], true);
}

function sf_ap_spawn_supervisor(): bool
{
    $php = sf_ap_resolve_cli_binary();
    $script = dirname(__DIR__) . DIRECTORY_SEPARATOR . 'tools' . DIRECTORY_SEPARATOR . 'autoplayers.php';
    if ($php === null || !is_file($script)) {
        return false;
    }

    if (PHP_OS_FAMILY === 'Windows' && is_callable('popen')) {
        $command = 'start "" /B "' . str_replace('"', '""', $php) . '" "'
            . str_replace('"', '""', $script) . '" daemon --quiet >NUL 2>&1';
        $handle = @popen($command, 'r');
        if (is_resource($handle)) {
            @pclose($handle);
            return true;
        }
    }

    if (PHP_OS_FAMILY !== 'Windows' && is_callable('exec')) {
        $command = 'nohup ' . escapeshellarg($php) . ' ' . escapeshellarg($script)
            . ' daemon --quiet >/dev/null 2>&1 &';
        @exec($command, $discard, $status);
        return $status === 0;
    }

    return false;
}

function sf_ap_resolve_cli_binary(): ?string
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

function sf_ap_run_web_fallback(string $runtime): void
{
    $stamp = $runtime . DIRECTORY_SEPARATOR . 'autoplayers-web-run.stamp';
    $rawSpeed = (float) (($GLOBALS['autoPlayers']['play_speed'] ?? 3.0));
    $webInterval = max(3, min(10, (int) round(18 / max(0.5, min(6.0, $rawSpeed)))));
    clearstatcache(true, $stamp);
    if (is_file($stamp) && (int) @filemtime($stamp) > time() - $webInterval) {
        return;
    }
    @touch($stamp);

    if (function_exists('fastcgi_finish_request')) {
        @fastcgi_finish_request();
    }
    @ignore_user_abort(true);
    @set_time_limit(55);

    $resultPath = $runtime . DIRECTORY_SEPARATOR . 'autoplayers-web-result.json';
    try {
        require_once __DIR__ . '/autoplayers.php';
        $summary = sf_ap_run();
        $payload = [
            'updated_at' => time(),
            'status' => (string) ($summary['status'] ?? 'unknown'),
            'error' => '',
            'target' => (int) ($summary['target'] ?? 0),
            'active' => (int) ($summary['active'] ?? 0),
            'online' => (int) ($summary['online'] ?? 0),
            'new_accounts' => (int) ($summary['new_accounts'] ?? 0),
            'actions' => (int) ($summary['actions'] ?? 0),
            'errors' => (int) ($summary['errors'] ?? 0),
            'build' => defined('SF_AP_BUILD') ? SF_AP_BUILD : 'unknown',
        ];
        @file_put_contents($resultPath, json_encode($payload, JSON_UNESCAPED_SLASHES), LOCK_EX);
    } catch (Throwable $e) {
        $message = mb_substr(str_replace(["\r", "\n"], ' ', $e->getMessage()), 0, 255);
        @file_put_contents($resultPath, json_encode([
            'updated_at' => time(), 'status' => 'error', 'error' => $message,
            'build' => defined('SF_AP_BUILD') ? SF_AP_BUILD : 'unknown',
        ], JSON_UNESCAPED_SLASHES), LOCK_EX);
        error_log('[autoplayers bootstrap] ' . $message);
    }
}
