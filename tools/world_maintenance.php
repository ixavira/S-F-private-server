<?php
declare(strict_types=1);

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
if (!preg_match('/^[1-9][0-9]{0,3}$/', $argv[1] ?? '')) {
    fwrite(STDERR, "Usage: php tools/world_maintenance.php WORLD_NUMBER\n");
    exit(2);
}
define('SF_WORLD_NO', (int) $argv[1]);
chdir(dirname(__DIR__));
require __DIR__ . '/../settings.php';
if (SF_WORLD_NO !== (int) $sfServerNo || !($db instanceof PDO)) exit(2);
sf_live_settings_apply();
require_once __DIR__ . '/../sf/discord.php';
require_once __DIR__ . '/../sf/world_maintenance.php';
$lock = fopen(__DIR__ . '/../tmp/world-' . SF_WORLD_NO . '-worker.lock', 'c');
if (!$lock) exit(1);
if (!flock($lock, LOCK_EX | LOCK_NB)) exit(0);
try {
    $ok = sf_world_maintenance($db);
} finally {
    fclose($lock);
}
exit($ok ? 0 : 1);
