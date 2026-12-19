<?php

require_once __DIR__ . '/settings.helpers.php';

/* ★ 2026-12: values changed in the admin "Game Settings" page (sf/data/live_settings.json).
   Applied here — after settings.php's own values, before the daily event rotation —
   and once more at the end of settings.php (sf/autoplayer_bootstrap.php). */
require_once __DIR__ . '/live_settings.php';
sf_live_settings_apply();

if (!defined('SF_SETTINGS_FILE')) {
    define('SF_SETTINGS_FILE', dirname(__DIR__) . DIRECTORY_SEPARATOR . 'settings.php');
}

$resolvedTimezone = !empty($timezone) ? (string)$timezone : 'UTC';
if (@date_default_timezone_set($resolvedTimezone) === false) {
    date_default_timezone_set('UTC');
}

$CURRTIME = time();

$preregisterTzId = !empty($preregisterTimezone) ? (string)$preregisterTimezone : $resolvedTimezone;
$preregisterStart = sf_parse_time_to_unix($preregisterStart ?? 0, $preregisterTzId);
$preregisterEnd = sf_parse_time_to_unix($preregisterEnd ?? 0, $preregisterTzId);


if (isset($GLOBALS['db']) && $GLOBALS['db'] instanceof PDO) {
    $db = $GLOBALS['db'];
} elseif (!isset($db) || !($db instanceof PDO)) {
    try {
        $db = new PDO(
            "mysql:host=$database_host;dbname=$database_name;charset=utf8",
            $database_user,
            $database_password
        );
        $db->setAttribute(PDO::ATTR_ORACLE_NULLS, PDO::NULL_TO_STRING);
        $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $db->exec("SET sql_mode=''");
        $GLOBALS['db'] = $db;
    } catch (PDOException $e) {
        // The public homepage can still show downloads, help and other worlds.
        if (defined('SF_LANDING_REQUEST') && SF_LANDING_REQUEST) {
            $db = null;
            return;
        }
        die('Database connection failed: ' . $e->getMessage());
    }
} else {
    $GLOBALS['db'] = $db;
}

sf_maybe_rotate_daily_event(SF_SETTINGS_FILE);

// Leave the daily schedule running in the background for the other worlds.
require_once __DIR__ . '/eventcore.php';
$scheduledTavernMask = sf_event_mask();
$tavernEventOverride = sf_tavern_override($db);
if ($tavernEventOverride !== null) sf_apply_tavern_override($tavernEventOverride);

