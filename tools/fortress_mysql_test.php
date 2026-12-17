<?php
// php tools/fortress_mysql_test.php PORT TEMPLATE_SCHEMA
// Copies table definitions only into a disposable schema on a local test instance.
if (PHP_SAPI !== 'cli') exit;
$port = (int)($argv[1] ?? 0);
$template = $argv[2] ?? '';
if ($port < 1 || $port > 65535 || !preg_match('/^[a-zA-Z0-9_]+$/D', $template)) exit(2);
$db = new PDO("mysql:host=127.0.0.1;port=$port;charset=utf8mb4", getenv('SF_TEST_USER') ?: 'root',
    getenv('SF_TEST_PASSWORD') ?: '', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_ORACLE_NULLS => PDO::NULL_TO_STRING]);
$db->exec("SET sql_mode=''");
if (($argv[3] ?? '') === 'settle') {
    if (!preg_match('/^sf_test_[a-f0-9]{16}$/D', $template)) exit(2);
    $db->exec("USE $template");
    require __DIR__ . '/../sf/auction.php';
    sf_auc_settle($db);
    exit;
}
$schema = 'sf_test_' . bin2hex(random_bytes(8));
$db->exec("CREATE DATABASE $schema CHARACTER SET utf8mb4");
try {
    $db->exec("USE $schema");
    foreach ($db->query("SHOW FULL TABLES FROM `$template` WHERE Table_type = 'BASE TABLE'")->fetchAll(PDO::FETCH_COLUMN) as $table) {
        if (preg_match('/^[a-zA-Z0-9_]+$/D', $table)) $db->exec("CREATE TABLE `$table` LIKE `$template`.`$table`");
    }
    require __DIR__ . '/fortress_cases.php';
} finally {
    if ($db->inTransaction()) $db->rollBack();
    $db->exec("DROP DATABASE $schema");
}
