<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once dirname(__DIR__) . '/settings.php';
require_once dirname(__DIR__) . '/sf/autoplayers.php';
require_once dirname(__DIR__) . '/sf/autoplayer_bootstrap.php';

$command = strtolower((string) ($argv[1] ?? 'status'));
$json = in_array('--json', $argv, true);

/** @param mixed $value */
function sf_ap_cli_print($value, bool $json): void
{
    if ($json || is_array($value)) {
        echo json_encode($value, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . PHP_EOL;
        return;
    }
    echo (string) $value . PHP_EOL;
}

/** @return array<string,mixed> */
function sf_ap_cli_fresh_run(): array
{
    $command = [PHP_BINARY, __FILE__, 'run', '--json'];
    if (function_exists('proc_open')) {
        $pipes = [];
        $process = @proc_open($command, [
            0 => ['file', PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ], $pipes, dirname(__DIR__), null, ['bypass_shell' => true]);
        if (is_resource($process)) {
            $stdout = stream_get_contents($pipes[1]);
            $stderr = stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            $exit = proc_close($process);
            $decoded = json_decode((string) $stdout, true);
            if (is_array($decoded)) {
                return $decoded;
            }
            return ['status' => 'error', 'error' => trim((string) $stderr) ?: 'Fresh worker returned invalid JSON.',
                'exit_code' => $exit];
        }
    }

    if (is_callable('exec')) {
        $output = [];
        $exitCode = 1;
        $commandLine = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__FILE__) . ' run --json 2>&1';
        @exec($commandLine, $output, $exitCode);
        $decoded = json_decode(implode("\n", $output), true);
        if (is_array($decoded)) {
            return $decoded;
        }
        if ($exitCode === 0) {
            return ['status' => 'error', 'error' => 'Fresh exec worker returned invalid JSON.'];
        }
    }

    /* Last hosting fallback: the daemon already has settings and the normal
       worker lock still prevents overlap. A settings change is detected by the
       web bootstrap fingerprint and restarts this supervisor automatically. */
    try {
        return sf_ap_run();
    } catch (Throwable $e) {
        return ['status' => 'error', 'error' => $e->getMessage()];
    }
}

/** @param array<string,mixed> $last */
function sf_ap_cli_heartbeat(string $path, array $last = []): void
{
    $rawConfig = is_array($GLOBALS['autoPlayers'] ?? null) ? $GLOBALS['autoPlayers'] : [];
    $payload = [
        'pid' => getmypid(),
        'updated_at' => time(),
        'status' => (string) ($last['status'] ?? 'starting'),
        'actions' => (int) ($last['actions'] ?? 0),
        'errors' => (int) ($last['errors'] ?? 0),
        'error' => mb_substr((string) ($last['error'] ?? ''), 0, 220),
        'config_fingerprint' => sf_ap_bootstrap_config_fingerprint($rawConfig),
        'build' => defined('SF_AP_BUILD') ? SF_AP_BUILD : '',
    ];
    $json = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR);
    $temp = tempnam(dirname($path), 'ap-heartbeat-');
    if ($temp === false) throw new RuntimeException('Cannot create worker heartbeat.');
    try {
        if (file_put_contents($temp, $json) !== strlen($json) || !rename($temp, $path)) {
            throw new RuntimeException('Cannot publish worker heartbeat.');
        }
    } finally {
        if (is_file($temp)) unlink($temp);
    }
}

try {
    $config = sf_ap_config();
    $worlds = sf_ap_worlds($config);
    if ($command === 'run') {
        $result = sf_ap_run();
        sf_ap_cli_print($result, true);
        exit(in_array($result['status'] ?? '', ['ok', 'dry_run', 'disabled', 'already_running'], true) ? 0 : 1);
    }
    if ($command === 'fresh-run') {
        $result = sf_ap_cli_fresh_run();
        sf_ap_cli_print($result, true);
        exit(in_array($result['status'] ?? '', ['ok', 'dry_run', 'disabled', 'already_running'], true) ? 0 : 1);
    }

    $runtimeDir = dirname(__DIR__) . DIRECTORY_SEPARATOR . 'tmp';
    $daemonStop = $runtimeDir . DIRECTORY_SEPARATOR . 'autoplayers-daemon.stop';
    $daemonPid = $runtimeDir . DIRECTORY_SEPARATOR . 'autoplayers-daemon.pid';
    $daemonLock = $runtimeDir . DIRECTORY_SEPARATOR . 'autoplayers-daemon.lock';
    $daemonHeartbeat = $runtimeDir . DIRECTORY_SEPARATOR . 'autoplayers-daemon.heartbeat';
    if ($command === 'stop-daemon') {
        if (!is_dir($runtimeDir) && !mkdir($runtimeDir, 0775, true) && !is_dir($runtimeDir)) {
            throw new RuntimeException('Could not create worker runtime directory.');
        }
        file_put_contents($daemonStop, (string) time(), LOCK_EX);
        sf_ap_cli_print(['status' => 'stop_requested', 'pid' => is_file($daemonPid)
            ? (int) trim((string) file_get_contents($daemonPid)) : null], true);
        exit(0);
    }

    if ($command === 'daemon') {
        if (!is_dir($runtimeDir) && !mkdir($runtimeDir, 0775, true) && !is_dir($runtimeDir)) {
            throw new RuntimeException('Could not create worker runtime directory.');
        }
        if (is_file($daemonStop)) unlink($daemonStop);
        $daemonHandle = fopen($daemonLock, 'c+');
        if (!is_resource($daemonHandle) || !flock($daemonHandle, LOCK_EX | LOCK_NB)) {
            throw new RuntimeException('Autoplayer daemon is already running.');
        }
        file_put_contents($daemonPid, (string) getmypid(), LOCK_EX);
        $quiet = in_array('--quiet', $argv, true);
        set_time_limit(0);
        try {
            while (!is_file($daemonStop)) {
                sf_ap_cli_heartbeat($daemonHeartbeat);
                $iteration = sf_ap_cli_fresh_run();
                sf_ap_cli_heartbeat($daemonHeartbeat, $iteration);
                if (!$quiet) sf_ap_cli_print($iteration, true);
                if (in_array((string) ($iteration['status'] ?? ''), ['disabled', 'dry_run'], true)) {
                    break;
                }
                $loopSeconds = max(3, min(10, (int) round(18 / max(0.5, (float) ($config['play_speed'] ?? 3.0)))));
                for ($second = 0; $second < $loopSeconds && !is_file($daemonStop); $second++) sleep(1);
            }
        } finally {
            if (is_file($daemonPid)) unlink($daemonPid);
            if (is_file($daemonHeartbeat)) unlink($daemonHeartbeat);
            if (is_file($daemonStop)) unlink($daemonStop);
            flock($daemonHandle, LOCK_UN);
            fclose($daemonHandle);
        }
        if (!$quiet) sf_ap_cli_print(['status' => 'daemon_stopped'], true);
        exit(0);
    }

    if ($command === 'schema') {
        $installed = [];
        foreach ($worlds as $world) {
            $change = ['deactivated' => 0];
            $db = sf_ap_connect_world($world);
            sf_ap_schema($db);
            $installed[] = ['world' => (int) $world['world_no'], 'database' => (string) $world['database_name'],
                'schema_version' => SF_AP_SCHEMA_VERSION];
        }
        sf_ap_cli_print(['status' => 'schema_ready', 'worlds' => $installed], true);
        exit(0);
    }

    if (in_array($command, ['pause', 'resume', 'retry-errors'], true)) {
        $changed = [];
        foreach ($worlds as $world) {
            $db = sf_ap_connect_world($world);
            sf_ap_schema($db);
            if ($command === 'retry-errors') {
                $count = $db->exec("UPDATE sf_autoplayer_accounts
                    SET state=IF(player_id IS NULL OR player_id=0,'provisioning','sleeping'),session_cipher=NULL,
                    error_count=0,last_error='',next_action_at=" . time() . ",updated_at=" . time() . " WHERE state='error'");
            } else {
                $paused = $command === 'pause' ? 1 : 0;
                $change = sf_ap_set_world_paused($db, $world, $paused === 1, 'cli');
                $count = $change['control_changed'];
            }
            $changed[] = ['world' => (int) $world['world_no'], 'changed' => (int) $count,
                'deactivated' => (int) ($change['deactivated'] ?? 0)];
        }
        sf_ap_cli_print(['status' => $command, 'worlds' => $changed], true);
        exit(0);
    }

    if ($command === 'status') {
        $now = time();
        $worldStates = [];
        $eligibleWorlds = [];
        foreach ($worlds as $world) {
            $db = sf_ap_connect_world($world);
            sf_ap_schema($db);
            $number = (int) $world['world_no'];
            $worldStates[$number] = ['world' => $world, 'status' => sf_ap_world_status($db, $now)];
            if (empty($worldStates[$number]['status']['paused'])) $eligibleWorlds[] = $world;
        }
        $target = $eligibleWorlds ? sf_ap_compute_target($config, $now) : 0;
        $quotas = array_fill_keys(array_map('intval', array_keys($worldStates)), 0);
        if ($eligibleWorlds) $quotas = array_replace($quotas, sf_ap_allocate_target($eligibleWorlds, $target, $now, $config));
        $status = [
            'enabled' => $config['enabled'], 'dry_run' => $config['dry_run'],
            'hard_max_online' => $config['max_online'], 'variance' => $config['online_variance'],
            'current_target' => $target, 'credential_key_source' => sf_ap_master_key()['source'], 'worlds' => [],
        ];
        foreach ($worldStates as $number => $worldState) {
            $status['worlds'][$number] = array_merge($worldState['status'],
                ['quota' => $quotas[$number] ?? 0, 'database' => (string) $worldState['world']['database_name']]);
        }
        sf_ap_cli_print($status, true);
        exit(0);
    }

    sf_ap_cli_print([
        'error' => 'unknown command',
        'usage' => 'php tools/autoplayers.php [status|schema|run|fresh-run|daemon|stop-daemon|pause|resume|retry-errors] [--json]',
    ], true);
    exit(2);
} catch (Throwable $e) {
    sf_ap_cli_print(['status' => 'error', 'error' => $e->getMessage()], true);
    exit(1);
}
