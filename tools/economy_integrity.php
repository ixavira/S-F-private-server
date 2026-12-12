<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require_once dirname(__DIR__) . '/settings.php';
require_once dirname(__DIR__) . '/sf/economy_integrity.php';
require_once dirname(__DIR__) . '/sf/economy_integrity_bootstrap.php';

$quiet = in_array('--quiet', $argv, true);
$runtime = sf_ei_runtime_dir();
if (!is_dir($runtime) && !@mkdir($runtime, 0775, true) && !is_dir($runtime)) {
    if (!$quiet) fwrite(STDERR, "Could not create economy worker runtime directory.\n");
    exit(1);
}

$lockPath = $runtime . DIRECTORY_SEPARATOR . 'economy-integrity-worker.lock';
$lock = @fopen($lockPath, 'c+');
if (!is_resource($lock) || !@flock($lock, LOCK_EX | LOCK_NB)) {
    if (is_resource($lock)) @fclose($lock);
    if (!$quiet) echo json_encode(['status'=>'already_running'], JSON_UNESCAPED_SLASHES) . PHP_EOL;
    exit(0);
}

try {
    $summary = sf_ei_scan_configured_worlds($db);
    $status = (int) ($summary['errors'] ?? 0) > 0 ? 'partial' : 'ok';
    sf_ei_write_worker_result($summary, $status);
    if (!$quiet) echo json_encode(array_merge(['status'=>$status], $summary),
        JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . PHP_EOL;
    exit(0);
} catch (Throwable $e) {
    sf_ei_write_worker_result([], 'error', $e->getMessage());
    if (!$quiet) fwrite(STDERR, $e->getMessage() . PHP_EOL);
    exit(1);
} finally {
    @flock($lock, LOCK_UN);
    @fclose($lock);
}
