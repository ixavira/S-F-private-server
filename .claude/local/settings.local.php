<?php
/* Local settings for Laragon. settings.php loads this file automatically.
 * Path: <site folder>/.claude/local/settings.local.php
 * Do not upload this file to the live server. */

// One world only, and its database password (Laragon default: root with no password)
$sfServerPasswords = [1 => ''];
$sfServerNo        = 1;

$database_host     = 'localhost';
$database_name     = 'roadpvpo76_s1';
$database_user     = 'root';
$database_password = '';

// Local address instead of the live domain
$clientWeb = 'localhost';
$sites['s1']['url'] = '/?play=1';

// Turn off the background bots locally (otherwise they create accounts and keep sending requests)
$autoPlayers['enabled'] = false;
