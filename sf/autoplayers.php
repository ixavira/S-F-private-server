<?php

declare(strict_types=1);

require_once __DIR__ . '/autoplayer_client.php';
require_once __DIR__ . '/autoplayer_behaviour.php';
require_once __DIR__ . '/autoplayer_names.php';
require_once __DIR__ . '/eventcore.php';

const SF_AP_SCHEMA_VERSION = 3;
const SF_AP_BUILD = '2026.08.30-continuous-player-progression-v7';

/** @return array<string,mixed> */
function sf_ap_config(?array $override = null): array
{
    $cfg = is_array($GLOBALS['autoPlayers'] ?? null) ? $GLOBALS['autoPlayers'] : [];
    if ($override !== null) {
        $cfg = array_replace($cfg, $override);
    }
    $cfg['enabled'] = !empty($cfg['enabled']);
    $cfg['dry_run'] = !empty($cfg['dry_run']);
    $cfg['max_online'] = max(0, min(500, (int) ($cfg['max_online'] ?? 0)));
    $cfg['online_variance'] = max(0, min($cfg['max_online'], (int) ($cfg['online_variance'] ?? 0)));
    $cfg['pool_limit'] = max($cfg['max_online'], min(2000, (int) ($cfg['pool_limit'] ?? $cfg['max_online'])));
    $cfg['historical_account_limit'] = max($cfg['pool_limit'], min(10000,
        (int) ($cfg['historical_account_limit'] ?? $cfg['pool_limit'])));
    $cfg['planner_interval_seconds'] = max(60, min(86400, (int) ($cfg['planner_interval_seconds'] ?? 900)));
    $cfg['max_transitions_per_run'] = max(1, min(100, (int) ($cfg['max_transitions_per_run'] ?? 3)));
    $cfg['max_actions_per_run'] = max(1, min(1000, (int) ($cfg['max_actions_per_run'] ?? 30)));
    $cfg['max_new_per_run'] = max(0, min(25, (int) ($cfg['max_new_per_run'] ?? 1)));
    $cfg['max_new_per_day'] = max(0, min(500, (int) ($cfg['max_new_per_day'] ?? 8)));
    $cfg['daily_new_min'] = max(0, min($cfg['max_new_per_day'],
        (int) ($cfg['daily_new_min'] ?? min(1, $cfg['max_new_per_day']))));
    $cfg['daily_new_max'] = max($cfg['daily_new_min'], min($cfg['max_new_per_day'],
        (int) ($cfg['daily_new_max'] ?? min(4, $cfg['max_new_per_day']))));
    $cfg['account_lifetime_min_days'] = max(1, min(365,
        (int) ($cfg['account_lifetime_min_days'] ?? 7)));
    $cfg['account_lifetime_max_days'] = max($cfg['account_lifetime_min_days'], min(365,
        (int) ($cfg['account_lifetime_max_days'] ?? 30)));
    $cfg['offline_min_seconds'] = max(60, min(30 * 86400,
        (int) ($cfg['offline_min_seconds'] ?? 15 * 60)));
    $cfg['offline_max_seconds'] = max($cfg['offline_min_seconds'], min(30 * 86400,
        (int) ($cfg['offline_max_seconds'] ?? 4 * 86400)));
    $cfg['active_progress_timeout_seconds'] = max(15, min(900,
        (int) ($cfg['active_progress_timeout_seconds'] ?? 30)));
    $cfg['poll_min_seconds'] = max(30, min(600, (int) ($cfg['poll_min_seconds'] ?? 90)));
    $cfg['poll_max_seconds'] = max($cfg['poll_min_seconds'], min(840,
        (int) ($cfg['poll_max_seconds'] ?? 240)));
    $cfg['action_min_seconds'] = max(0, min(1800, (int) ($cfg['action_min_seconds'] ?? 35)));
    $cfg['action_max_seconds'] = max($cfg['action_min_seconds'], min(3600,
        (int) ($cfg['action_max_seconds'] ?? 150)));
    $cfg['play_speed'] = max(0.5, min(6.0, (float) ($cfg['play_speed'] ?? 3.0)));
    $cfg['fast_actions_per_account_run'] = max(1, min(20,
        (int) ($cfg['fast_actions_per_account_run'] ?? 4)));
    $cfg['fast_side_actions_per_account_run'] = max(0,
        min(max(0, $cfg['fast_actions_per_account_run'] - 2),
            (int) ($cfg['fast_side_actions_per_account_run'] ?? 2)));
    $cfg['fast_cycle_pause_seconds'] = max(0, min(60,
        (int) ($cfg['fast_cycle_pause_seconds'] ?? 0)));
    $cfg['http_timeout_seconds'] = max(2, min(30, (int) ($cfg['http_timeout_seconds'] ?? 12)));
    $cfg['webshop_mushroom_reserve'] = max(0, min(1000000000,
        (int) ($cfg['webshop_mushroom_reserve'] ?? 500)));
    $cfg['tavern_hourglass_refill_at'] = max(0, min(10000,
        (int) ($cfg['tavern_hourglass_refill_at'] ?? 20)));
    foreach (['allow_mushroom_spend', 'allow_account_creation', 'allow_guild_join', 'allow_arena',
        'allow_dungeons', 'allow_fortress', 'allow_hellevator', 'allow_shops_equipment',
        'allow_blacksmith', 'allow_pets', 'allow_underworld', 'allow_wheel', 'allow_toilet',
        'allow_guild_battles', 'allow_portals_events', 'allow_scrapbook', 'allow_webshop',
        'fast_tavern_progression'] as $flag) {
        $cfg[$flag] = !empty($cfg[$flag]);
    }
    $cfg['internal_http_url'] = rtrim((string) ($cfg['internal_http_url'] ?? 'http://127.0.0.1'), '/');
    $cfg['user_agent'] = trim((string) ($cfg['user_agent'] ?? 'RoadPVP Autonomous Player Worker/1.0'));
    return $cfg;
}

/** @return list<array<string,mixed>> */
function sf_ap_worlds(?array $config = null): array
{
    $cfg = $config ?? sf_ap_config();
    $dbName = (string) ($GLOBALS['database_name'] ?? '');
    $prefix = (string) ($GLOBALS['sfServerPrefix'] ?? '');
    $worldNo = max(1, (int) ($GLOBALS['sfServerNo'] ?? 1));
    $clientHost = strtolower((string) preg_replace('/:\d+$/', '', (string) ($GLOBALS['clientWeb'] ?? 'localhost')));
    $isLocalOverride = $clientHost === 'localhost'
        || !str_contains($clientHost, '.')
        || $dbName === 'sfgame'
        || ($prefix !== '' && $dbName !== $prefix . $worldNo);

    if ($isLocalOverride) {
        return [[
            'world_no' => $worldNo,
            'label' => 'World ' . $worldNo,
            'request_host' => $clientHost !== '' ? $clientHost : 'localhost',
            'internal_http_url' => $cfg['internal_http_url'],
            'database_host' => (string) ($GLOBALS['database_host'] ?? 'localhost'),
            'database_name' => $dbName,
            'database_user' => (string) ($GLOBALS['database_user'] ?? ''),
            'database_password' => (string) ($GLOBALS['database_password'] ?? ''),
        ]];
    }

    $baseHost = (string) preg_replace('/^s\d+\./i', '', $clientHost);
    $passwords = is_array($GLOBALS['sfServerPasswords'] ?? null) ? $GLOBALS['sfServerPasswords'] : [];
    $numbers = array_map('intval', array_keys($passwords));
    sort($numbers, SORT_NUMERIC);
    $worlds = [];
    foreach ($numbers as $number) {
        if ($number <= 0 || !array_key_exists($number, $passwords)) {
            continue;
        }
        $worlds[] = [
            'world_no' => $number,
            'label' => 'World ' . $number,
            'request_host' => 's' . $number . '.' . $baseHost,
            'internal_http_url' => $cfg['internal_http_url'],
            'database_host' => (string) ($GLOBALS['database_host'] ?? 'localhost'),
            'database_name' => $prefix . $number,
            'database_user' => $prefix . $number,
            'database_password' => (string) $passwords[$number],
        ];
    }
    return $worlds;
}

/** @param array<string,mixed> $world */
function sf_ap_connect_world(array $world): PDO
{
    $same = (string) ($world['database_host'] ?? '') === (string) ($GLOBALS['database_host'] ?? '')
        && (string) ($world['database_name'] ?? '') === (string) ($GLOBALS['database_name'] ?? '')
        && (string) ($world['database_user'] ?? '') === (string) ($GLOBALS['database_user'] ?? '');
    if ($same && ($GLOBALS['db'] ?? null) instanceof PDO) {
        return $GLOBALS['db'];
    }
    $db = new PDO(
        'mysql:host=' . (string) $world['database_host'] . ';dbname=' . (string) $world['database_name'] . ';charset=utf8mb4',
        (string) $world['database_user'],
        (string) $world['database_password'],
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false]
    );
    $db->exec("SET sql_mode=''");
    return $db;
}

function sf_ap_schema(PDO $db): void
{
    static $done = [];
    $objectId = spl_object_id($db);
    if (isset($done[$objectId])) {
        return;
    }
    $db->exec("CREATE TABLE IF NOT EXISTS sf_autoplayer_meta (
        meta_key VARCHAR(64) NOT NULL PRIMARY KEY,
        meta_value TEXT NOT NULL,
        updated_at BIGINT NOT NULL DEFAULT 0
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $db->exec("CREATE TABLE IF NOT EXISTS sf_autoplayer_accounts (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        player_id INT NULL,
        world_no INT NOT NULL DEFAULT 1,
        name VARCHAR(26) NOT NULL,
        credential_cipher TEXT NOT NULL,
        session_cipher TEXT NULL,
        persona_json TEXT NOT NULL,
        state VARCHAR(24) NOT NULL DEFAULT 'provisioning',
        lifecycle_until BIGINT NOT NULL DEFAULT 0,
        next_poll_at BIGINT NOT NULL DEFAULT 0,
        next_action_at BIGINT NOT NULL DEFAULT 0,
        active_since BIGINT NOT NULL DEFAULT 0,
        last_action_at BIGINT NOT NULL DEFAULT 0,
        last_progress_at BIGINT NOT NULL DEFAULT 0,
        last_action VARCHAR(64) NOT NULL DEFAULT '',
        last_shop_level INT NOT NULL DEFAULT 0,
        webshop_blocked TINYINT(1) NOT NULL DEFAULT 0,
        last_error VARCHAR(255) NOT NULL DEFAULT '',
        error_count INT NOT NULL DEFAULT 0,
        created_at BIGINT NOT NULL DEFAULT 0,
        account_expires_at BIGINT NOT NULL DEFAULT 0,
        retired_at BIGINT NOT NULL DEFAULT 0,
        updated_at BIGINT NOT NULL DEFAULT 0,
        UNIQUE KEY uq_sf_ap_player (player_id),
        UNIQUE KEY uq_sf_ap_name (name),
        KEY idx_sf_ap_state_due (state,next_action_at),
        KEY idx_sf_ap_poll_due (state,next_poll_at),
        KEY idx_sf_ap_expiry (state,account_expires_at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $shopLevelColumn = $db->query("SHOW COLUMNS FROM sf_autoplayer_accounts LIKE 'last_shop_level'")->fetch();
    if (!$shopLevelColumn) {
        $db->exec('ALTER TABLE sf_autoplayer_accounts ADD COLUMN last_shop_level INT NOT NULL DEFAULT 0 AFTER last_action');
    }
    $webshopBlockedColumn = $db->query("SHOW COLUMNS FROM sf_autoplayer_accounts LIKE 'webshop_blocked'")->fetch();
    if (!$webshopBlockedColumn) {
        $db->exec('ALTER TABLE sf_autoplayer_accounts ADD COLUMN webshop_blocked TINYINT(1) NOT NULL DEFAULT 0 AFTER last_shop_level');
    }
    $lastProgressColumn = $db->query("SHOW COLUMNS FROM sf_autoplayer_accounts LIKE 'last_progress_at'")->fetch();
    if (!$lastProgressColumn) {
        $db->exec('ALTER TABLE sf_autoplayer_accounts ADD COLUMN last_progress_at BIGINT NOT NULL DEFAULT 0 AFTER last_action_at');
    }
    $accountExpiryColumn = $db->query("SHOW COLUMNS FROM sf_autoplayer_accounts LIKE 'account_expires_at'")->fetch();
    if (!$accountExpiryColumn) {
        $db->exec('ALTER TABLE sf_autoplayer_accounts ADD COLUMN account_expires_at BIGINT NOT NULL DEFAULT 0 AFTER created_at');
    }
    $expiryIndex = $db->query("SHOW INDEX FROM sf_autoplayer_accounts WHERE Key_name='idx_sf_ap_expiry'")->fetch();
    if (!$expiryIndex) {
        $db->exec('ALTER TABLE sf_autoplayer_accounts ADD KEY idx_sf_ap_expiry (state,account_expires_at)');
    }
    $schemaConfig = sf_ap_config();
    $lifetimeMin = (int) $schemaConfig['account_lifetime_min_days'];
    $lifetimeMax = (int) $schemaConfig['account_lifetime_max_days'];
    $unplanned = $db->query("SELECT id,world_no,name,created_at FROM sf_autoplayer_accounts
        WHERE account_expires_at<=0 AND state<>'retired'")->fetchAll(PDO::FETCH_ASSOC);
    if ($unplanned) {
        $setExpiry = $db->prepare('UPDATE sf_autoplayer_accounts SET account_expires_at=:expires WHERE id=:id');
        foreach ($unplanned as $legacy) {
            $created = max(1, (int) ($legacy['created_at'] ?? time()));
            $days = sf_ap_deterministic_int('account-life:' . (int) $legacy['world_no'] . ':'
                . (int) $legacy['id'] . ':' . (string) $legacy['name'] . ':' . $created,
                $lifetimeMin, $lifetimeMax);
            $setExpiry->execute([':expires' => $created + $days * 86400, ':id' => (int) $legacy['id']]);
        }
    }
    $returnNow = time();
    $returnMin = (int) $schemaConfig['offline_min_seconds'];
    $returnMax = (int) $schemaConfig['offline_max_seconds'];
    $legacySleeps = $db->prepare("SELECT id,name,next_action_at,account_expires_at FROM sf_autoplayer_accounts
        WHERE state='sleeping' AND (next_action_at<=0 OR next_action_at>:return_cap
            OR (account_expires_at>0 AND next_action_at>=account_expires_at))");
    $legacySleeps->execute([':return_cap' => $returnNow + $returnMax]);
    $setReturn = $db->prepare('UPDATE sf_autoplayer_accounts SET next_action_at=:next_at WHERE id=:id');
    foreach ($legacySleeps->fetchAll(PDO::FETCH_ASSOC) as $legacySleep) {
        $delay = sf_ap_deterministic_int('v6-return:' . date('Y-m-d', $returnNow) . ':'
            . (int) $legacySleep['id'] . ':' . (string) $legacySleep['name'], $returnMin, $returnMax);
        $nextAt = $returnNow + $delay;
        $expiresAt = (int) ($legacySleep['account_expires_at'] ?? 0);
        if ($expiresAt > 0) $nextAt = min($nextAt, $expiresAt);
        $setReturn->execute([':next_at' => $nextAt, ':id' => (int) $legacySleep['id']]);
    }
    $db->exec("UPDATE sf_autoplayer_accounts
        SET last_progress_at=GREATEST(active_since,last_action_at,created_at)
        WHERE state='active' AND last_progress_at<=0");
    $db->exec("CREATE TABLE IF NOT EXISTS sf_autoplayer_control (
        id TINYINT UNSIGNED NOT NULL PRIMARY KEY,
        paused TINYINT(1) NOT NULL DEFAULT 0,
        updated_at BIGINT NOT NULL DEFAULT 0,
        updated_by VARCHAR(64) NOT NULL DEFAULT ''
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $db->exec("INSERT IGNORE INTO sf_autoplayer_control (id,paused,updated_at,updated_by) VALUES (1,0,0,'')");
    $db->exec("CREATE TABLE IF NOT EXISTS sf_autoplayer_events (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        account_id BIGINT UNSIGNED NULL,
        player_id INT NULL,
        event_type VARCHAR(40) NOT NULL,
        action VARCHAR(64) NOT NULL DEFAULT '',
        outcome VARCHAR(24) NOT NULL DEFAULT '',
        detail_json TEXT NULL,
        created_at BIGINT NOT NULL DEFAULT 0,
        KEY idx_sf_ap_event_time (created_at),
        KEY idx_sf_ap_event_account (account_id,created_at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $db->exec("CREATE TABLE IF NOT EXISTS sf_autoplayer_runs (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        started_at BIGINT NOT NULL DEFAULT 0,
        finished_at BIGINT NOT NULL DEFAULT 0,
        mode VARCHAR(24) NOT NULL DEFAULT '',
        target_online INT NOT NULL DEFAULT 0,
        world_quota INT NOT NULL DEFAULT 0,
        managed_count INT NOT NULL DEFAULT 0,
        active_count INT NOT NULL DEFAULT 0,
        online_count INT NOT NULL DEFAULT 0,
        transitions_count INT NOT NULL DEFAULT 0,
        actions_count INT NOT NULL DEFAULT 0,
        errors_count INT NOT NULL DEFAULT 0,
        summary_json TEXT NULL,
        KEY idx_sf_ap_run_time (started_at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $db->exec("UPDATE sf_autoplayer_accounts SET state='provisioning'
        WHERE state='sleeping' AND (player_id IS NULL OR player_id=0)");
    $st = $db->prepare("INSERT INTO sf_autoplayer_meta (meta_key,meta_value,updated_at) VALUES
        ('schema_version',:v,:now) ON DUPLICATE KEY UPDATE meta_value=VALUES(meta_value),updated_at=VALUES(updated_at)");
    $st->execute([':v' => (string) SF_AP_SCHEMA_VERSION, ':now' => time()]);
    $buildSt = $db->prepare("SELECT meta_value FROM sf_autoplayer_meta WHERE meta_key='worker_build' LIMIT 1");
    $buildSt->execute();
    if ((string) $buildSt->fetchColumn() !== SF_AP_BUILD) {
        $wakeAt = time();
        $db->prepare("UPDATE sf_autoplayer_accounts
            SET next_poll_at=IF(next_poll_at<=0 OR next_poll_at>:poll_cap,:poll_wake,next_poll_at),
                next_action_at=IF(next_action_at<=0 OR next_action_at>:action_cap,:action_wake,next_action_at),
                last_progress_at=IF(last_progress_at<=0,:progress_wake,last_progress_at),
                webshop_blocked=0
            WHERE state='active'")->execute([
                ':poll_cap' => $wakeAt + 1, ':poll_wake' => $wakeAt,
                ':action_cap' => $wakeAt + 1, ':action_wake' => $wakeAt,
                ':progress_wake' => $wakeAt,
            ]);
        $db->prepare("INSERT INTO sf_autoplayer_meta (meta_key,meta_value,updated_at)
            VALUES ('worker_build',:build,:updated_at)
            ON DUPLICATE KEY UPDATE meta_value=VALUES(meta_value),updated_at=VALUES(updated_at)")
            ->execute([':build' => SF_AP_BUILD, ':updated_at' => $wakeAt]);
    }
    $done[$objectId] = true;
}

/** @return array{key:string,source:string} */
function sf_ap_master_key(): array
{
    $raw = trim((string) getenv('SF_AUTOPLAYER_MASTER_KEY'));
    if ($raw !== '') {
        if (preg_match('/^[a-f0-9]{64}$/i', $raw)) {
            return ['key' => (string) hex2bin($raw), 'source' => 'environment'];
        }
        $decoded = base64_decode($raw, true);
        if (is_string($decoded) && strlen($decoded) === SODIUM_CRYPTO_SECRETBOX_KEYBYTES) {
            return ['key' => $decoded, 'source' => 'environment'];
        }
        throw new RuntimeException('SF_AUTOPLAYER_MASTER_KEY must be 64 hex characters or base64 of 32 bytes.');
    }
    $material = (string) ($GLOBALS['passSalt'] ?? '') . "\0" . (string) ($GLOBALS['cpSalt'] ?? '');
    return ['key' => hash_hkdf('sha256', $material, SODIUM_CRYPTO_SECRETBOX_KEYBYTES,
        'sf-autoplayer-credentials-v1'), 'source' => 'derived-fallback'];
}

function sf_ap_seal(string $plain): string
{
    $master = sf_ap_master_key()['key'];
    $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
    return 'v1:' . base64_encode($nonce . sodium_crypto_secretbox($plain, $nonce, $master));
}

function sf_ap_open(?string $sealed): ?string
{
    if (!is_string($sealed) || !str_starts_with($sealed, 'v1:')) {
        return null;
    }
    $raw = base64_decode(substr($sealed, 3), true);
    if (!is_string($raw) || strlen($raw) <= SODIUM_CRYPTO_SECRETBOX_NONCEBYTES) {
        return null;
    }
    $nonce = substr($raw, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
    $cipher = substr($raw, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
    $plain = sodium_crypto_secretbox_open($cipher, $nonce, sf_ap_master_key()['key']);
    return is_string($plain) ? $plain : null;
}

function sf_ap_device_token(): string
{
    return substr(hash_hmac('sha256', 'normal-autonomous-player-worker-device', sf_ap_master_key()['key']), 0, 48);
}

function sf_ap_deterministic_int(string $scope, int $min, int $max): int
{
    if ($max <= $min) {
        return $min;
    }
    $hex = substr(hash_hmac('sha256', $scope, sf_ap_master_key()['key']), 0, 7);
    return $min + ((int) hexdec($hex) % ($max - $min + 1));
}

function sf_ap_compute_target(array $config, int $now): int
{
    $max = max(0, (int) ($config['max_online'] ?? 0));
    if ($max === 0) {
        return 0;
    }
    $variance = max(0, min($max, (int) ($config['online_variance'] ?? 0)));
    $epoch = intdiv($now, max(60, (int) ($config['planner_interval_seconds'] ?? 900)));
    $min = $max - $variance;
    if ($min >= $max) return $max;

    /* Consecutive windows use opposite numeric parity. The value remains
       pseudo-random inside 10..26, but it cannot freeze on the same public
       managed-online target for two planning windows in a row. */
    $wantedParity = $epoch & 1;
    $first = (($min & 1) === $wantedParity) ? $min : $min + 1;
    $count = intdiv($max - $first, 2) + 1;
    $index = sf_ap_deterministic_int('target:' . $epoch, 0, max(0, $count - 1));
    return $first + $index * 2;
}

function sf_ap_daily_new_target(array $config, int $now): int
{
    $min = max(0, (int) ($config['daily_new_min'] ?? 0));
    $max = max($min, (int) ($config['daily_new_max'] ?? $min));
    $hard = max(0, (int) ($config['max_new_per_day'] ?? 0));
    if ($hard === 0) return 0;
    $min = min($min, $hard);
    $max = min($max, $hard);
    return sf_ap_deterministic_int('daily-new:' . date('Y-m-d', $now), $min, $max);
}

/** @param list<array<string,mixed>> $worlds @return array<int,int> */
function sf_ap_allocate_target(array $worlds, int $target, int $now, array $config): array
{
    $numbers = array_values(array_map(static fn(array $w): int => (int) $w['world_no'], $worlds));
    $result = array_fill_keys($numbers, 0);
    if ($target <= 0 || !$numbers) {
        return $result;
    }
    $epoch = intdiv($now, max(60, (int) ($config['planner_interval_seconds'] ?? 900)));
    $remaining = $target;
    if ($target >= count($numbers)) {
        foreach ($numbers as $number) {
            $result[$number] = 1;
            $remaining--;
        }
    }
    if ($remaining <= 0) {
        return $result;
    }
    $weights = [];
    $sum = 0;
    foreach ($numbers as $number) {
        $weight = sf_ap_deterministic_int('world-weight:' . $epoch . ':' . $number, 100, 1000);
        $weights[$number] = $weight;
        $sum += $weight;
    }
    $fractions = [];
    $assigned = 0;
    foreach ($numbers as $number) {
        $raw = $remaining * $weights[$number] / max(1, $sum);
        $whole = (int) floor($raw);
        $result[$number] += $whole;
        $assigned += $whole;
        $fractions[$number] = $raw - $whole;
    }
    arsort($fractions, SORT_NUMERIC);
    $left = $remaining - $assigned;
    foreach (array_keys($fractions) as $number) {
        if ($left-- <= 0) {
            break;
        }
        $result[(int) $number]++;
    }
    return $result;
}

/** @return array<string,int|bool> */
function sf_ap_world_status(PDO $db, int $now): array
{
    sf_ap_schema($db);
    $row = $db->query("SELECT
        COUNT(*) AS managed,
        SUM(state='active') AS active,
        SUM(state='sleeping' AND player_id IS NOT NULL AND player_id>0) AS sleeping,
        SUM(state='retired') AS retired,
        SUM(state='error') AS errors
        FROM sf_autoplayer_accounts")->fetch(PDO::FETCH_ASSOC) ?: [];
    $st = $db->prepare("SELECT COUNT(*) FROM sf_autoplayer_accounts a
        INNER JOIN players p ON p.ID=a.player_id
        WHERE a.state='active' AND p.perm=0 AND p.banned=0 AND p.poll>:online_since");
    $st->execute([':online_since' => $now - 900]);
    $paused = (int) $db->query('SELECT paused FROM sf_autoplayer_control WHERE id=1')->fetchColumn() === 1;
    return [
        'managed' => (int) ($row['managed'] ?? 0),
        'active' => (int) ($row['active'] ?? 0),
        'sleeping' => (int) ($row['sleeping'] ?? 0),
        'retired' => (int) ($row['retired'] ?? 0),
        'errors' => (int) ($row['errors'] ?? 0),
        'online' => (int) $st->fetchColumn(),
        'paused' => $paused,
    ];
}

/** @param array<string,mixed> $world @return array{control_changed:int,deactivated:int} */
function sf_ap_set_world_paused(PDO $db, array $world, bool $paused, string $updatedBy): array
{
    $now = time();
    $st = $db->prepare('UPDATE sf_autoplayer_control SET paused=:paused,updated_at=:now,updated_by=:by WHERE id=1');
    $st->execute([':paused' => $paused ? 1 : 0, ':now' => $now, ':by' => mb_substr($updatedBy, 0, 64)]);
    $deactivated = 0;
    if ($paused) {
        $accounts = $db->query("SELECT * FROM sf_autoplayer_accounts WHERE state='active' ORDER BY id ASC")
            ->fetchAll(PDO::FETCH_ASSOC);
        foreach ($accounts as $account) {
            sf_ap_deactivate($db, $world, $account, 'world paused');
            $deactivated++;
        }
    }
    return ['control_changed' => (int) $st->rowCount(), 'deactivated' => $deactivated];
}

/** @param array<string,mixed> $world */
function sf_ap_event(PDO $db, array $world, ?array $account, string $type, string $action,
    string $outcome, array $detail = []): void
{
    $safe = [];
    foreach ($detail as $key => $value) {
        $name = strtolower((string) $key);
        if (str_contains($name, 'pass') || str_contains($name, 'session') || str_contains($name, 'ssid')
            || str_contains($name, 'credential') || str_contains($name, 'body')) {
            continue;
        }
        $safe[$key] = is_string($value) ? mb_substr($value, 0, 300) : $value;
    }
    $safe['world'] = (int) ($world['world_no'] ?? 0);
    $st = $db->prepare('INSERT INTO sf_autoplayer_events
        (account_id,player_id,event_type,action,outcome,detail_json,created_at)
        VALUES (:aid,:pid,:type,:action,:outcome,:detail,:now)');
    $st->execute([
        ':aid' => isset($account['id']) ? (int) $account['id'] : null,
        ':pid' => isset($account['player_id']) ? (int) $account['player_id'] : null,
        ':type' => mb_substr($type, 0, 40), ':action' => mb_substr($action, 0, 64),
        ':outcome' => mb_substr($outcome, 0, 24),
        ':detail' => json_encode($safe, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), ':now' => time(),
    ]);
}

/** @return array<string,mixed> */
function sf_ap_persona(): array
{
    $commitments = ['brief', 'casual', 'regular', 'regular', 'long', 'long'];
    $commitment = $commitments[array_rand($commitments)];
    return [
        'quest' => random_int(3, 10), 'combat' => random_int(2, 10),
        'social' => random_int(1, 10), 'builder' => random_int(1, 10),
        'patience' => random_int(1, 10), 'work_hours' => random_int(2, 10),
        'commitment' => $commitment,
    ];
}

/** @param array<string,mixed> $persona */
function sf_ap_session_duration(array $persona): int
{
    return match ((string) ($persona['commitment'] ?? 'casual')) {
        'brief' => random_int(15 * 60, 60 * 60),
        'regular' => random_int(4 * 3600, 18 * 3600),
        'long' => random_int(12 * 3600, 72 * 3600),
        default => random_int(60 * 60, 6 * 3600),
    };
}

/** @param array<string,mixed> $config @param array<string,mixed> $account */
function sf_ap_sleep_duration(array $config, array $account, string $reason): int
{
    $min = max(60, (int) ($config['offline_min_seconds'] ?? 15 * 60));
    $max = max($min, (int) ($config['offline_max_seconds'] ?? 4 * 86400));
    $roll = random_int(1, 100);
    if (str_contains($reason, 'daily roster rotation')) {
        $lo = max($min, min($max, 2 * 86400));
        $hi = max($lo, min($max, 4 * 86400));
    } elseif (str_contains($reason, 'target adjusted')) {
        if ($roll <= 75) {
            $lo = $min;
            $hi = max($lo, min($max, 6 * 3600));
        } else {
            $lo = max($min, min($max, 6 * 3600));
            $hi = max($lo, $max);
        }
    } elseif ($roll <= 45) {
        $lo = $min;
        $hi = max($lo, min($max, 6 * 3600));
    } elseif ($roll <= 75) {
        $lo = max($min, min($max, 6 * 3600));
        $hi = max($lo, min($max, 2 * 86400));
    } else {
        $lo = max($min, min($max, 2 * 86400));
        $hi = max($lo, $max);
    }
    $duration = random_int($lo, $hi);
    $expires = (int) ($account['account_expires_at'] ?? 0);
    if ($expires > 0) {
        $duration = min($duration, max(0, $expires - time()));
    }
    return $duration;
}

function sf_ap_account_lifetime(array $config): int
{
    return random_int((int) $config['account_lifetime_min_days'],
        (int) $config['account_lifetime_max_days']) * 86400;
}

/** @return array{name:string,email:string,password:string,gender:int,race:int,class:int,face:string,persona:array<string,mixed>} */
function sf_ap_identity(PDO $db, int $worldNo): array
{
    $exists = $db->prepare('SELECT 1 FROM players WHERE name=:player_name '
        . 'UNION SELECT 1 FROM sf_autoplayer_accounts WHERE name=:managed_name LIMIT 1');
    $name = '';
    $nameStyle = 'native';
    for ($try = 0; $try < 80; $try++) {
        $generated = sf_ap_player_name_candidate();
        $candidate = $generated['name'];
        if (!sf_ap_player_name_is_server_valid($candidate)) {
            continue;
        }
        $exists->execute([':player_name' => $candidate, ':managed_name' => $candidate]);
        if ($exists->fetchColumn() === false) {
            $name = $candidate;
            $nameStyle = $generated['style'];
            break;
        }
    }
    if ($name === '') {
        throw new RuntimeException('Could not allocate a unique autonomous-player name.');
    }
    $gender = random_int(1, 2);
    $race = random_int(1, 8);
    $class = random_int(1, 9);
    $face = '';
    try {
        $st = $db->prepare("SELECT face FROM players WHERE race=:race AND gender=:gender AND face<>'' ORDER BY RAND() LIMIT 1");
        $st->execute([':race' => $race, ':gender' => $gender]);
        $face = trim((string) $st->fetchColumn());
    } catch (Throwable $e) {
        $face = '';
    }
    if ($face === '' || strlen($face) > 32 || str_contains($face, '/') || str_contains($face, '|')) {
        $face = '1,1,1,1,1,1,1,1,1';
    }
    $token = strtolower(bin2hex(random_bytes(8)));
    $persona = sf_ap_persona();
    $persona['name_style'] = $nameStyle;
    return [
        'name' => $name,
        'email' => 'apw' . $worldNo . $token . '@autoplayer.invalid',
        'password' => bin2hex(random_bytes(18)),
        'gender' => $gender, 'race' => $race, 'class' => $class, 'face' => $face,
        'persona' => $persona,
    ];
}

/** @param array<string,mixed> $world @param array<string,mixed> $config @return array<string,mixed>|null */
function sf_ap_provision(PDO $db, array $world, array $config): ?array
{
    $identity = sf_ap_identity($db, (int) $world['world_no']);
    $now = time();
    $accountExpiresAt = $now + sf_ap_account_lifetime($config);
    $credential = sf_ap_seal(json_encode([
        'password' => $identity['password'], 'email' => $identity['email'],
        'gender' => $identity['gender'], 'race' => $identity['race'],
        'class' => $identity['class'], 'face' => $identity['face'],
    ], JSON_THROW_ON_ERROR));
    $st = $db->prepare("INSERT INTO sf_autoplayer_accounts
        (world_no,name,credential_cipher,persona_json,state,next_action_at,created_at,account_expires_at,updated_at)
        VALUES (:world,:name,:credential,:persona,'provisioning',:next_at,:created_at,:expires_at,:updated_at)");
    $st->execute([
        ':world' => (int) $world['world_no'], ':name' => $identity['name'], ':credential' => $credential,
        ':persona' => json_encode($identity['persona'], JSON_UNESCAPED_SLASHES),
        ':next_at' => $now, ':created_at' => $now, ':expires_at' => $accountExpiresAt,
        ':updated_at' => $now,
    ]);
    $id = (int) $db->lastInsertId();
    $account = $db->query('SELECT * FROM sf_autoplayer_accounts WHERE id=' . $id)->fetch(PDO::FETCH_ASSOC) ?: null;
    $client = new SfAutoPlayerClient($world, $config, sf_ap_device_token());
    $response = $client->createAccount($identity['name'], $identity['password'], $identity['email'],
        $identity['gender'], $identity['race'], $identity['class'], $identity['face']);
    $find = $db->prepare('SELECT ID,perm,banned FROM players WHERE name=:name LIMIT 1');
    $find->execute([':name' => $identity['name']]);
    $player = $find->fetch(PDO::FETCH_ASSOC) ?: [];
    if (!$response['ok'] && !$player) {
        $db->prepare("UPDATE sf_autoplayer_accounts SET state='error',last_error=:error,error_count=1,updated_at=:now WHERE id=:id")
            ->execute([':error' => mb_substr($response['error'] ?: 'account creation failed', 0, 255), ':now' => time(), ':id' => $id]);
        sf_ap_event($db, $world, $account, 'provision', 'accountcreate', 'error',
            ['error' => $response['error'], 'http_status' => $response['http_status']]);
        return null;
    }
    $playerId = (int) (SfAutoPlayerClient::packetFirst($response, 'playerid') ?? 0);
    if ($playerId <= 0) $playerId = (int) ($player['ID'] ?? 0);
    if ($playerId <= 0 || (int) ($player['ID'] ?? 0) !== $playerId
        || (int) ($player['perm'] ?? -1) !== 0 || (int) ($player['banned'] ?? 1) !== 0) {
        $db->prepare("UPDATE sf_autoplayer_accounts SET state='error',last_error='post-create safety verification failed',error_count=1,updated_at=:now WHERE id=:id")
            ->execute([':now' => time(), ':id' => $id]);
        sf_ap_event($db, $world, $account, 'provision', 'accountcreate', 'safety_error');
        return null;
    }
    $completedAt = time();
    $db->prepare("UPDATE sf_autoplayer_accounts SET player_id=:pid,state='sleeping',next_action_at=:next_at,
        last_error='',error_count=0,updated_at=:updated_at WHERE id=:id")
        ->execute([':pid' => $playerId, ':next_at' => $completedAt, ':updated_at' => $completedAt, ':id' => $id]);
    $account = $db->query('SELECT * FROM sf_autoplayer_accounts WHERE id=' . $id)->fetch(PDO::FETCH_ASSOC) ?: null;
    sf_ap_event($db, $world, $account, 'provision', 'accountcreate', 'success');
    return $account;
}

/** @param array<string,mixed> $world @param array<string,mixed> $config */
function sf_ap_recover_provisioning(PDO $db, array $world, array $config): void
{
    $now = time();
    $missingExpiry = $db->query("SELECT id,name,created_at FROM sf_autoplayer_accounts
        WHERE (player_id IS NULL OR player_id=0) AND state<>'retired' AND account_expires_at<=0")
        ->fetchAll(PDO::FETCH_ASSOC);
    if ($missingExpiry) {
        $setExpiry = $db->prepare('UPDATE sf_autoplayer_accounts SET account_expires_at=:expires WHERE id=:id');
        foreach ($missingExpiry as $legacy) {
            $created = max(1, (int) ($legacy['created_at'] ?? $now));
            $days = sf_ap_deterministic_int('recovery-life:' . (int) $world['world_no'] . ':'
                . (int) $legacy['id'] . ':' . (string) $legacy['name'] . ':' . $created,
                (int) $config['account_lifetime_min_days'], (int) $config['account_lifetime_max_days']);
            $setExpiry->execute([':expires' => max($now + 86400, $created + $days * 86400),
                ':id' => (int) $legacy['id']]);
        }
    }
    $st = $db->prepare("SELECT * FROM sf_autoplayer_accounts
        WHERE (player_id IS NULL OR player_id=0) AND account_expires_at>:expires_after AND (
            (state='provisioning' AND next_action_at<=:due_at)
            OR state='sleeping'
            OR (state='error' AND error_count<5
                AND (last_error='account creation failed'
                     OR last_error='More accounts cannot be created with this IP address.'
                     OR last_error LIKE 'protocol endpoint unavailable (%'
                     OR last_error REGEXP '^HTTP [0-9]{3}$'))
        )
        ORDER BY FIELD(state,'sleeping','provisioning','error'),id ASC LIMIT 1");
    $st->execute([':due_at' => $now, ':expires_after' => $now]);
    $account = $st->fetch(PDO::FETCH_ASSOC) ?: null;
    if ($account === null) return;
    if ((string) $account['state'] !== 'provisioning') {
        $db->prepare("UPDATE sf_autoplayer_accounts SET state='provisioning',next_action_at=:next_at,
            updated_at=:updated_at WHERE id=:id AND (player_id IS NULL OR player_id=0)")
            ->execute([':next_at' => $now, ':updated_at' => $now, ':id' => (int) $account['id']]);
        $account['state'] = 'provisioning';
        $account['next_action_at'] = $now;
    }
    $find = $db->prepare('SELECT ID,perm,banned FROM players WHERE name=:name LIMIT 1');
    $find->execute([':name' => (string) $account['name']]);
    $player = $find->fetch(PDO::FETCH_ASSOC) ?: null;
    if ($player === null) {
        $credentials = json_decode((string) sf_ap_open((string) $account['credential_cipher']), true);
        if (!is_array($credentials) || empty($credentials['password']) || empty($credentials['email'])) {
            sf_ap_account_error($db, $world, $account, 'provision recovery data unavailable', 'accountcreate', false, true);
            return;
        }
        $client = new SfAutoPlayerClient($world, $config, sf_ap_device_token());
        $response = $client->createAccount((string) $account['name'], (string) $credentials['password'],
            (string) $credentials['email'], (int) ($credentials['gender'] ?? 1), (int) ($credentials['race'] ?? 1),
            (int) ($credentials['class'] ?? 1), (string) ($credentials['face'] ?? '1,1,1,1,1,1,1,1,1'));
        if (!$response['ok'] && stripos($response['error'], 'character exists') === false) {
            sf_ap_account_error($db, $world, $account, $response['error'] ?: 'provision recovery failed',
                'accountcreate', false, true);
            return;
        }
        $find->execute([':name' => (string) $account['name']]);
        $player = $find->fetch(PDO::FETCH_ASSOC) ?: null;
    }
    if ($player === null || (int) $player['perm'] !== 0 || (int) $player['banned'] !== 0) {
        sf_ap_account_error($db, $world, $account, 'provision recovery safety verification failed',
            'accountcreate', true, true);
        return;
    }
    $completedAt = time();
    $db->prepare("UPDATE sf_autoplayer_accounts SET player_id=:pid,state='sleeping',next_action_at=:next_at,
        last_error='',error_count=0,updated_at=:updated_at WHERE id=:id")
        ->execute([':pid' => (int) $player['ID'], ':next_at' => $completedAt,
            ':updated_at' => $completedAt, ':id' => (int) $account['id']]);
    $account['player_id'] = (int) $player['ID'];
    sf_ap_event($db, $world, $account, 'provision', 'accountcreate', 'recovered');
}

/** @return array<string,mixed>|null */
function sf_ap_sleeping_candidate(PDO $db, int $now, bool $dueOnly): ?array
{
    $dueSql = $dueOnly ? ' AND next_action_at<=:due_at' : '';
    $st = $db->prepare("SELECT * FROM sf_autoplayer_accounts
        WHERE state='sleeping' AND player_id IS NOT NULL AND player_id>0
          AND account_expires_at>:expires_after{$dueSql}
        ORDER BY next_action_at ASC,updated_at ASC,id ASC LIMIT 1");
    $params = [':expires_after' => $now];
    if ($dueOnly) $params[':due_at'] = $now;
    $st->execute($params);
    return $st->fetch(PDO::FETCH_ASSOC) ?: null;
}

/** @param array<string,mixed> $world @param array<string,mixed> $config @return array<string,mixed>|null */
function sf_ap_activate_one(PDO $db, array $world, array $config, int &$newThisRun, int $newToday,
    int $historical, int $poolCount, bool $forceNew = false, bool $fallbackExisting = true): ?array
{
    $now = time();
    sf_ap_recover_provisioning($db, $world, $config);
    $account = null;
    $earlyReturn = false;
    if (!$forceNew) {
        $account = sf_ap_sleeping_candidate($db, $now, true);
        if ($account === null) {
            $account = sf_ap_sleeping_candidate($db, $now, false);
            $earlyReturn = $account !== null && (int) ($account['next_action_at'] ?? 0) > $now;
        }
    }
    if ($account === null && !empty($config['allow_account_creation'])
        && $newThisRun < (int) $config['max_new_per_run'] && $newToday < (int) $config['max_new_per_day']
        && $historical < (int) $config['historical_account_limit'] && $poolCount < (int) $config['pool_limit']) {
        $account = sf_ap_provision($db, $world, $config);
        if ($account !== null) {
            $newThisRun++;
        }
    }
    if ($account === null && $forceNew && $fallbackExisting) {
        $account = sf_ap_sleeping_candidate($db, $now, true);
        if ($account === null) {
            $account = sf_ap_sleeping_candidate($db, $now, false);
            $earlyReturn = $account !== null && (int) ($account['next_action_at'] ?? 0) > $now;
        }
    }
    if ($account === null) return null;
    if ((int) ($account['account_expires_at'] ?? 0) <= $now) {
        sf_ap_deactivate($db, $world, $account, 'planned account lifetime elapsed', true, $config);
        return null;
    }

    $credentials = json_decode((string) sf_ap_open((string) $account['credential_cipher']), true);
    $password = is_array($credentials) ? (string) ($credentials['password'] ?? '') : '';
    if ($password === '') {
        sf_ap_account_error($db, $world, $account, 'credential decrypt failed', 'login');
        return null;
    }
    $player = sf_ap_load_player_state($db, (int) $account['player_id']);
    if ($player === null || (int) $player['perm'] !== 0 || (int) $player['banned'] !== 0) {
        sf_ap_account_error($db, $world, $account, 'account safety guard failed', 'login', true);
        return null;
    }
    $client = new SfAutoPlayerClient($world, $config, sf_ap_device_token());
    $response = $client->login((string) $account['name'], $password, (string) ($GLOBALS['passSalt'] ?? ''));
    $ssid = SfAutoPlayerClient::packetFirst($response, 'sessionid');
    if (!$response['ok'] || !is_string($ssid) || !preg_match('/^[a-f0-9]{32}$/', $ssid)) {
        sf_ap_account_error($db, $world, $account,
            $response['error'] !== '' ? $response['error'] : 'login did not return a session', 'accountlogin');
        return null;
    }
    $persona = json_decode((string) $account['persona_json'], true);
    if (!is_array($persona)) $persona = sf_ap_persona();
    $initialPoll = $now;
    $initialAction = $now;
    $sessionUntil = min((int) $account['account_expires_at'], $now + sf_ap_session_duration($persona));
    $db->prepare("UPDATE sf_autoplayer_accounts SET state='active',session_cipher=:session,
        lifecycle_until=:until,next_poll_at=:poll,next_action_at=:action,active_since=:active_at,
        last_progress_at=:progress_at,last_error='',error_count=0,updated_at=:updated_at
        WHERE id=:id AND state='sleeping' AND account_expires_at>:expires_after")
        ->execute([
            ':session' => sf_ap_seal($ssid), ':until' => $sessionUntil,
            ':poll' => $initialPoll, ':action' => $initialAction,
            ':active_at' => $now, ':progress_at' => $now, ':updated_at' => $now,
            ':id' => (int) $account['id'], ':expires_after' => $now,
        ]);
    $account['state'] = 'active';
    $account['lifecycle_until'] = $sessionUntil;
    $account['last_progress_at'] = $now;
    sf_ap_event($db, $world, $account, 'lifecycle', 'accountlogin', 'activated',
        ['commitment' => (string) ($persona['commitment'] ?? 'casual'),
            'return_schedule' => $earlyReturn ? 'advanced_for_online_target' : 'due']);
    return $account;
}

/** @param array<string,mixed> $world @param array<string,mixed> $account */
function sf_ap_account_error(PDO $db, array $world, array $account, string $message, string $action,
    bool $retire = false, bool $clearSession = false): void
{
    $now = time();
    $count = (int) ($account['error_count'] ?? 0) + 1;
    $wasActive = (string) ($account['state'] ?? '') === 'active';
    if (!$retire && (int) ($account['account_expires_at'] ?? PHP_INT_MAX) <= $now) {
        $retire = true;
    }
    $state = $retire ? 'retired' : ($wasActive ? 'sleeping'
        : ($count >= 5 ? 'error' : (string) ($account['state'] ?? 'sleeping')));
    $next = $retire ? 0 : $now + min(86400, 60 * (2 ** min(10, $count)));
    $clear = $retire || $clearSession || $wasActive;
    $db->prepare("UPDATE sf_autoplayer_accounts SET state=:state,session_cipher=:session,
        lifecycle_until=:lifecycle,next_poll_at=:poll,last_error=:error,
        error_count=:count,next_action_at=:next,retired_at=:retired,updated_at=:now WHERE id=:id")
        ->execute([
            ':session' => $clear ? null : ($account['session_cipher'] ?? null),
            ':lifecycle' => $clear ? 0 : (int) ($account['lifecycle_until'] ?? 0),
            ':poll' => $clear ? 0 : (int) ($account['next_poll_at'] ?? 0),
            ':state' => $state, ':error' => mb_substr($message, 0, 255), ':count' => $count,
            ':next' => $next, ':retired' => $retire ? $now : (int) ($account['retired_at'] ?? 0),
            ':now' => $now, ':id' => (int) $account['id'],
        ]);
    sf_ap_event($db, $world, $account, 'error', $action,
        $retire ? 'retired' : ($wasActive ? 'sleeping' : 'error'), ['error' => $message]);
}

/** @param array<string,mixed> $world @param array<string,mixed> $account */
function sf_ap_deactivate(PDO $db, array $world, array $account, string $reason, bool $retire = false,
    ?array $config = null): void
{
    $now = time();
    if (!$retire && (int) ($account['account_expires_at'] ?? PHP_INT_MAX) <= $now) {
        $retire = true;
        $reason = 'planned account lifetime elapsed';
    }
    $state = $retire ? 'retired' : 'sleeping';
    $next = $retire ? 0 : $now + sf_ap_sleep_duration($config ?? sf_ap_config(), $account, $reason);
    $db->prepare("UPDATE sf_autoplayer_accounts SET state=:state,session_cipher=NULL,lifecycle_until=0,
        next_poll_at=0,next_action_at=:next,retired_at=:retired,updated_at=:now WHERE id=:id")
        ->execute([':state' => $state, ':next' => $next, ':retired' => $retire ? $now : 0,
            ':now' => $now, ':id' => (int) $account['id']]);
    sf_ap_event($db, $world, $account, 'lifecycle', 'logout', $state, ['reason' => $reason]);
}

/**
 * Execute either a normal encrypted game action or an authenticated Webshop
 * form selected by the behaviour planner.
 *
 * @param array{action:string,args:list<string|int>} $plan
 * @return array{ok:bool,http_status:int,error:string,packets:array<string,list<string>>,body:string}
 */
function sf_ap_execute_plan(SfAutoPlayerClient $client, string $ssid, array $plan): array
{
    $action = (string) ($plan['action'] ?? '');
    $args = is_array($plan['args'] ?? null) ? array_values($plan['args']) : [];
    return match ($action) {
        'webshoptavern' => $client->webshopPurchase($ssid, 'tavern', ['buy' => (int) ($args[0] ?? 0)]),
        'webshopboostxp' => $client->webshopPurchase($ssid, 'boost', ['action' => 'buyboost', 'kind' => 'xp']),
        'webshopboostgold' => $client->webshopPurchase($ssid, 'boost', ['action' => 'buyboost', 'kind' => 'gold']),
        'webshopmount' => $client->webshopPurchase($ssid, 'mount', ['action' => 'buymount', 'pack' => (int) ($args[0] ?? 1)]),
        'webshopgold' => $client->webshopPurchase($ssid, 'gold', ['action' => 'buygold', 'pack' => (int) ($args[0] ?? 0)]),
        'webshopstats' => $client->webshopPurchase($ssid, 'stats', [
            'stat' => ['str', 'dex', 'intel', 'wit', 'luck'][(int) ($args[0] ?? -1)] ?? '',
            'points' => (int) ($args[1] ?? 1),
        ]),
        default => $client->request($ssid, $action, $args),
    };
}

/** @param array<string,mixed> $plan */
function sf_ap_is_equipment_shop_plan(array $plan): bool
{
    $args = is_array($plan['args'] ?? null) ? array_values($plan['args']) : [];
    return (string) ($plan['action'] ?? '') === 'playeritemmove'
        && in_array((int) ($args[0] ?? 0), [3, 4], true)
        && (int) ($args[2] ?? 0) === 2;
}

/** @param array<string,mixed> $plan */
function sf_ap_is_dismantle_plan(array $plan): bool
{
    $args = is_array($plan['args'] ?? null) ? array_values($plan['args']) : [];
    return (string) ($plan['action'] ?? '') === 'playeritemmove'
        && (int) ($args[0] ?? 0) === 2 && (int) ($args[2] ?? 0) === 201;
}

/** @param array<string,mixed> $plan */
function sf_ap_is_fast_chain_plan(array $plan): bool
{
    $action = (string) ($plan['action'] ?? '');
    return $action !== '' && $action !== 'poll';
}

/** @param array<string,mixed> $plan */
function sf_ap_is_fast_tavern_plan(array $plan): bool
{
    return in_array((string) ($plan['action'] ?? ''), [
        'playeradventurestart', 'playeradventurefinished', 'playerbeerbuy',
        'webshoptavern', 'playerworkstop', 'playerworkfinished',
    ], true);
}

/** @param array<string,mixed> $world @param array<string,mixed> $config @param array<string,mixed> $account */
function sf_ap_process_account(PDO $db, array $world, array $config, array $account, int &$budget): array
{
    $result = ['actions' => 0, 'errors' => 0, 'transition' => 0];
    $now = time();
    if ((int) ($account['account_expires_at'] ?? PHP_INT_MAX) <= $now) {
        sf_ap_deactivate($db, $world, $account, 'planned account lifetime elapsed', true, $config);
        $result['transition']++;
        return $result;
    }
    $player = sf_ap_load_player_state($db, (int) ($account['player_id'] ?? 0));
    if ($player === null || (int) $player['perm'] !== 0 || (int) $player['banned'] !== 0) {
        sf_ap_account_error($db, $world, $account, 'active account safety guard failed', 'state', true);
        $result['errors']++;
        $result['transition']++;
        return $result;
    }
    $player['_last_shop_level'] = (int) ($account['last_shop_level'] ?? 0);
    $player['_webshop_blocked'] = (int) ($account['webshop_blocked'] ?? 0);
    $persona = json_decode((string) $account['persona_json'], true);
    if (!is_array($persona)) $persona = sf_ap_persona();
    if ((int) ($account['lifecycle_until'] ?? 0) > 0 && (int) $account['lifecycle_until'] <= $now) {
        sf_ap_deactivate($db, $world, $account, 'session lifecycle elapsed', false, $config);
        $result['transition']++;
        return $result;
    }
    $ssid = sf_ap_open((string) ($account['session_cipher'] ?? ''));
    if (!is_string($ssid) || !preg_match('/^[a-f0-9]{32}$/', $ssid)) {
        sf_ap_deactivate($db, $world, $account, 'active session unavailable', false, $config);
        $result['errors']++;
        $result['transition']++;
        return $result;
    }
    $runtimeConfig = $config;
    $client = new SfAutoPlayerClient($world, $runtimeConfig, sf_ap_device_token());
    if ($budget > 0 && (int) ($account['next_poll_at'] ?? 0) <= $now) {
        $response = $client->request($ssid, 'poll');
        $budget--;
        $result['actions']++;
        if (!$response['ok']) {
            $invalidSession = stripos($response['error'], 'sessionid invalid') !== false;
            if ($invalidSession) {
                sf_ap_deactivate($db, $world, $account, 'server rejected session', false, $config);
                $result['transition']++;
            } else {
                sf_ap_account_error($db, $world, $account, $response['error'] ?: 'poll failed', 'poll');
                $result['transition']++;
            }
            $result['errors']++;
            return $result;
        }
        $nextPoll = $now + random_int((int) $config['poll_min_seconds'], (int) $config['poll_max_seconds']);
        $db->prepare("UPDATE sf_autoplayer_accounts SET next_poll_at=:next,last_action_at=:action_at,
            last_action='poll',last_error='',error_count=0,updated_at=:updated_at WHERE id=:id")
            ->execute([':next' => $nextPoll, ':action_at' => $now, ':updated_at' => $now,
                ':id' => (int) $account['id']]);
        sf_ap_event($db, $world, $account, 'heartbeat', 'poll', 'success');
    }
    if ($budget <= 0 || (int) ($account['next_action_at'] ?? 0) > $now) {
        return $result;
    }

    $fast = !empty($config['fast_tavern_progression']);
    $maxBurst = $fast ? (int) $config['fast_actions_per_account_run'] : 1;
    $burst = 0;
    $sideActions = 0;
    $sideActionLimit = $fast ? (int) ($config['fast_side_actions_per_account_run'] ?? 2) : 0;
    sfSettingCacheClear();
    $phase = getHellevatorPhase($now, $db);
    while ($budget > 0 && $burst < $maxBurst) {
        $player = sf_ap_load_player_state($db, (int) ($account['player_id'] ?? 0));
        if (!is_array($player)) break;
        $player['_last_shop_level'] = (int) ($account['last_shop_level'] ?? 0);
        $player['_webshop_blocked'] = (int) ($account['webshop_blocked'] ?? 0);
        if ($fast) {
            $equipment = is_array($player['_equipment'] ?? null) ? $player['_equipment'] : [];
            $starterGearDue = (int) ($player['lvl'] ?? 1) <= 2
                && (int) ($player['questsdone'] ?? 0) === 0 && !$equipment;
            $sideSlot = $sideActions < $sideActionLimit && ($starterGearDue || $burst % 3 === 2);
            if ($sideSlot) {
                $player['_prefer_side_activity'] = true;
            } else {
                $player['_force_fast_tavern'] = true;
            }
        }
        $actionNow = time();
        $plan = sf_ap_plan_action($db, $player, $persona, $runtimeConfig, $actionNow,
            ($phase['phase'] ?? '') === 'open');
        if ($burst > 0 && !sf_ap_is_fast_chain_plan($plan)) {
            break;
        }
        $actionName = (string) ($plan['action'] ?? '');
        $tavernPlan = sf_ap_is_fast_tavern_plan($plan);
        $lastProgressAt = max((int) ($account['last_progress_at'] ?? 0),
            (int) ($account['active_since'] ?? 0));
        if ($actionName === 'poll'
            && $actionNow - $lastProgressAt >= (int) $config['active_progress_timeout_seconds']) {
            sf_ap_deactivate($db, $world, $account, 'active progress watchdog: poll-only account', false, $config);
            $result['transition']++;
            return $result;
        }
        $response = sf_ap_execute_plan($client, $ssid, $plan);
        $budget--;
        $burst++;
        $result['actions']++;
        $shopPlan = sf_ap_is_equipment_shop_plan($plan);
        $dismantlePlan = sf_ap_is_dismantle_plan($plan);
        $eventAction = $shopPlan ? 'equipment_shop_buy' : ($dismantlePlan ? 'blacksmith_dismantle' : $actionName);
        $eventDetail = ['reason' => (string) ($plan['reason'] ?? ''),
            'level' => (int) ($player['lvl'] ?? 0), 'questsdone' => (int) ($player['questsdone'] ?? 0)];

        if (!$response['ok']) {
            $invalidSession = stripos((string) $response['error'], 'sessionid invalid') !== false;
            if ($invalidSession) {
                sf_ap_deactivate($db, $world, $account, 'server rejected session', false, $config);
                $result['transition']++;
                $result['errors']++;
                return $result;
            }
            $noDismantles = $dismantlePlan
                && stripos((string) ($response['error'] ?? ''), 'no dismantles left') !== false;
            $softFailure = $fast && (str_starts_with($actionName, 'webshop') || $shopPlan || $noDismantles);
            if ($softFailure) {
                if (str_starts_with($actionName, 'webshop')) {
                    $account['webshop_blocked'] = 1;
                    $runtimeConfig['allow_webshop'] = false;
                }
                if ($shopPlan) {
                    $account['last_shop_level'] = (int) ($player['lvl'] ?? 0);
                }
                $error = mb_substr((string) ($response['error'] ?: 'optional preparation failed'), 0, 255);
                $db->prepare("UPDATE sf_autoplayer_accounts SET next_action_at=:next,last_action_at=:action_at,
                    last_action=:action,last_error=:error,error_count=0,last_shop_level=:shop_level,
                    webshop_blocked=:webshop_blocked,updated_at=:updated_at WHERE id=:id")
                    ->execute([':next' => $actionNow, ':action_at' => $actionNow, ':action' => $eventAction,
                        ':error' => $error, ':shop_level' => (int) ($account['last_shop_level'] ?? 0),
                        ':webshop_blocked' => (int) ($account['webshop_blocked'] ?? 0),
                        ':updated_at' => $actionNow, ':id' => (int) $account['id']]);
                $eventDetail['error'] = $error;
                sf_ap_event($db, $world, $account, 'gameplay', $eventAction, 'rejected', $eventDetail);
                if (!$tavernPlan) $sideActions++;
                continue;
            }
            if ((int) ($response['http_status'] ?? 0) >= 200 && (int) ($response['http_status'] ?? 0) < 300
                && trim((string) ($response['body'] ?? '')) !== '' && trim((string) ($response['error'] ?? '')) !== '') {
                sf_ap_account_error($db, $world, $account, (string) $response['error'], $eventAction);
                $result['transition']++;
            } else {
                sf_ap_account_error($db, $world, $account, $response['error'] ?: 'game action failed', $eventAction);
                $result['transition']++;
            }
            $result['errors']++;
            return $result;
        }

        if ($shopPlan) {
            $account['last_shop_level'] = (int) ($player['lvl'] ?? 0);
        }
        $continueBurst = $fast && sf_ap_is_fast_chain_plan($plan)
            && $burst < $maxBurst && $budget > 0;
        $nextAction = $continueBurst ? $actionNow
            : $actionNow + ($fast ? (int) $config['fast_cycle_pause_seconds'] : max(0, (int) $plan['delay']));
        $progressAt = $actionName === 'poll' ? (int) ($account['last_progress_at'] ?? 0) : $actionNow;
        $db->prepare("UPDATE sf_autoplayer_accounts SET next_action_at=:next,last_action_at=:action_at,
            last_progress_at=:progress_at,
            last_action=:action,last_error='',error_count=0,last_shop_level=:shop_level,
            webshop_blocked=:webshop_blocked,updated_at=:updated_at WHERE id=:id")
            ->execute([':next' => $nextAction, ':action_at' => $actionNow, ':updated_at' => $actionNow,
                ':progress_at' => $progressAt,
                ':action' => $eventAction, ':shop_level' => (int) ($account['last_shop_level'] ?? 0),
                ':webshop_blocked' => (int) ($account['webshop_blocked'] ?? 0), ':id' => (int) $account['id']]);
        sf_ap_event($db, $world, $account, 'gameplay', $eventAction, 'success', $eventDetail);
        if ($actionName !== 'poll') {
            $account['last_progress_at'] = $actionNow;
        }
        if ($fast && !$tavernPlan) {
            $sideActions++;
        }
        if (!$continueBurst) break;
    }
    return $result;
}

/** @param array<int,array<string,mixed>> $contexts @param array<int,int> $quotas @param array<int,bool> $blocked */
function sf_ap_pick_deficit_world(array $contexts, array $quotas, array $blocked = []): ?int
{
    $deficitNo = null;
    $deficit = 0;
    foreach ($contexts as $number => $context) {
        if (!empty($context['status']['paused']) || isset($blocked[$number])) continue;
        $delta = (int) ($quotas[$number] ?? 0) - (int) ($context['status']['active'] ?? 0);
        if ($delta > $deficit) {
            $deficit = $delta;
            $deficitNo = (int) $number;
        }
    }
    return $deficitNo;
}

/** @param array<int,array<string,mixed>> $contexts @return array{new_today:int,attempts_today:int,historical:int,pool:int} */
function sf_ap_global_account_metrics(array $contexts, int $now): array
{
    $dayStart = strtotime('today', $now);
    $newToday = 0;
    $attemptsToday = 0;
    $historical = 0;
    $pool = 0;
    foreach ($contexts as $context) {
        $st = $context['db']->prepare('SELECT COUNT(*) FROM sf_autoplayer_accounts
            WHERE created_at>=:day AND player_id IS NOT NULL AND player_id>0');
        $st->execute([':day' => $dayStart]);
        $newToday += (int) $st->fetchColumn();
        $attemptSt = $context['db']->prepare('SELECT COUNT(*) FROM sf_autoplayer_accounts WHERE created_at>=:day');
        $attemptSt->execute([':day' => $dayStart]);
        $attemptsToday += (int) $attemptSt->fetchColumn();
        $historical += (int) ($context['status']['managed'] ?? 0);
        $pool += (int) ($context['status']['active'] ?? 0) + (int) ($context['status']['sleeping'] ?? 0);
    }
    return ['new_today' => $newToday, 'attempts_today' => $attemptsToday,
        'historical' => $historical, 'pool' => $pool];
}

/** @param array<int,array<string,mixed>> $contexts */
function sf_ap_pick_rotation_world(array $contexts, int $now): ?int
{
    $dayStart = strtotime('today', $now);
    $candidates = [];
    foreach ($contexts as $number => $context) {
        if (!empty($context['status']['paused']) || (int) ($context['status']['active'] ?? 0) <= 0) continue;
        $st = $context['db']->prepare('SELECT COUNT(*) FROM sf_autoplayer_accounts
            WHERE created_at>=:day AND player_id IS NOT NULL AND player_id>0');
        $st->execute([':day' => $dayStart]);
        $today = (int) $st->fetchColumn();
        $tie = sf_ap_deterministic_int('daily-world:' . date('Y-m-d', $now) . ':' . (int) $number, 0, 1000000);
        $candidates[] = ['world' => (int) $number, 'today' => $today, 'tie' => $tie];
    }
    if (!$candidates) return null;
    usort($candidates, static fn(array $a, array $b): int => [$a['today'], $a['tie'], $a['world']]
        <=> [$b['today'], $b['tie'], $b['world']]);
    return (int) $candidates[0]['world'];
}

/** @param array<string,mixed> $world */
function sf_ap_retire_expired_accounts(PDO $db, array $world, array $config, int $now): int
{
    $st = $db->prepare("SELECT * FROM sf_autoplayer_accounts
        WHERE state<>'retired' AND account_expires_at>0 AND account_expires_at<=:now
        ORDER BY account_expires_at ASC,id ASC");
    $st->execute([':now' => $now]);
    $count = 0;
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $account) {
        sf_ap_deactivate($db, $world, $account, 'planned account lifetime elapsed', true, $config);
        $count++;
    }
    return $count;
}

/** @return array<string,mixed> */
function sf_ap_run(?array $override = null): array
{
    $config = sf_ap_config($override);
    $started = time();
    $summary = ['started_at' => $started, 'enabled' => $config['enabled'], 'dry_run' => $config['dry_run'],
        'target' => 0, 'online' => 0, 'active' => 0, 'transitions' => 0, 'actions' => 0,
        'new_accounts' => 0, 'errors' => 0, 'worlds' => []];
    if (!$config['enabled']) {
        $summary['status'] = 'disabled';
        return $summary;
    }

    $lockPath = dirname(__DIR__) . DIRECTORY_SEPARATOR . 'tmp' . DIRECTORY_SEPARATOR . 'autoplayers-worker.lock';
    if (!is_dir(dirname($lockPath)) && !mkdir(dirname($lockPath), 0775, true) && !is_dir(dirname($lockPath))) {
        throw new RuntimeException('Could not create worker lock directory.');
    }
    $lock = fopen($lockPath, 'c+');
    if (!is_resource($lock) || !flock($lock, LOCK_EX | LOCK_NB)) {
        $summary['status'] = 'already_running';
        return $summary;
    }
    try {
        $worlds = sf_ap_worlds($config);
        $contexts = [];
        foreach ($worlds as $world) {
            try {
                $db = sf_ap_connect_world($world);
                sf_ap_schema($db);
                $contexts[(int) $world['world_no']] = ['world' => $world, 'db' => $db,
                    'status' => sf_ap_world_status($db, $started)];
            } catch (Throwable $e) {
                $summary['errors']++;
                $summary['worlds'][(int) $world['world_no']] = ['error' => mb_substr($e->getMessage(), 0, 255)];
            }
        }
        if (!$contexts) {
            $summary['status'] = 'no_world_available';
            return $summary;
        }
        $eligibleWorlds = array_map(static fn(array $c): array => $c['world'], array_values(array_filter(
            $contexts, static fn(array $c): bool => empty($c['status']['paused'])
        )));
        $target = $eligibleWorlds ? sf_ap_compute_target($config, $started) : 0;
        $quotas = array_fill_keys(array_map('intval', array_keys($contexts)), 0);
        if ($eligibleWorlds) {
            $quotas = array_replace($quotas, sf_ap_allocate_target($eligibleWorlds, $target, $started, $config));
        }
        $summary['target'] = $target;
        foreach ($contexts as $number => $context) {
            $summary['online'] += (int) $context['status']['online'];
            $summary['active'] += (int) $context['status']['active'];
            $summary['worlds'][$number] = array_merge($context['status'], ['quota' => $quotas[$number] ?? 0]);
        }
        if ($config['dry_run']) {
            $summary['status'] = 'dry_run';
            sf_ap_store_runs($contexts, $summary, $quotas, $started);
            return $summary;
        }

        foreach ($contexts as &$context) {
            $retired = sf_ap_retire_expired_accounts($context['db'], $context['world'], $config, $started);
            $summary['transitions'] += $retired;
            if ($retired > 0) {
                $context['status'] = sf_ap_world_status($context['db'], time());
            }
        }
        unset($context);

        foreach ($contexts as &$context) {
            if (empty($context['status']['paused']) || (int) $context['status']['active'] === 0) continue;
            $accounts = $context['db']->query("SELECT * FROM sf_autoplayer_accounts WHERE state='active' ORDER BY id ASC")
                ->fetchAll(PDO::FETCH_ASSOC);
            foreach ($accounts as $account) {
                sf_ap_deactivate($context['db'], $context['world'], $account, 'world paused');
                $summary['transitions']++;
            }
            $context['status'] = sf_ap_world_status($context['db'], time());
        }
        unset($context);

        $transitionBudget = (int) $config['max_transitions_per_run'];
        foreach ($contexts as $number => &$context) {
            if ($transitionBudget <= 0 || !empty($context['status']['paused'])) continue;
            $db = $context['db'];
            $expired = $db->prepare("SELECT * FROM sf_autoplayer_accounts
                WHERE state='active' AND lifecycle_until>0 AND lifecycle_until<=:now ORDER BY lifecycle_until ASC LIMIT :lim");
            $expired->bindValue(':now', $started, PDO::PARAM_INT);
            $expired->bindValue(':lim', $transitionBudget, PDO::PARAM_INT);
            $expired->execute();
            foreach ($expired->fetchAll(PDO::FETCH_ASSOC) as $account) {
                sf_ap_deactivate($db, $context['world'], $account, 'session lifecycle elapsed', false, $config);
                $summary['transitions']++;
                $transitionBudget--;
            }
            $context['status'] = sf_ap_world_status($db, time());
        }
        unset($context);

        $dailyNewTarget = sf_ap_daily_new_target($config, $started);
        while ($transitionBudget >= 2 && $summary['new_accounts'] < (int) $config['max_new_per_run']) {
            $globalActive = array_sum(array_map(static fn(array $c): int => (int) $c['status']['active'], $contexts));
            if ($globalActive < $target) break;
            $metrics = sf_ap_global_account_metrics($contexts, $started);
            if ($metrics['new_today'] >= $dailyNewTarget) break;
            $rotationWorld = sf_ap_pick_rotation_world($contexts, $started);
            if ($rotationWorld === null) break;
            $context = &$contexts[$rotationWorld];
            $newAccount = sf_ap_activate_one($context['db'], $context['world'], $config,
                $summary['new_accounts'], $metrics['attempts_today'], $metrics['historical'], $metrics['pool'], true, false);
            if ($newAccount === null) {
                unset($context);
                break;
            }
            $summary['transitions']++;
            $transitionBudget--;
            $old = $context['db']->prepare("SELECT * FROM sf_autoplayer_accounts
                WHERE state='active' AND id<>:new_id
                ORDER BY account_expires_at ASC,active_since ASC,id ASC LIMIT 1");
            $old->execute([':new_id' => (int) $newAccount['id']]);
            $oldAccount = $old->fetch(PDO::FETCH_ASSOC) ?: null;
            if ($oldAccount !== null) {
                sf_ap_deactivate($context['db'], $context['world'], $oldAccount,
                    'daily roster rotation', false, $config);
                $summary['transitions']++;
                $transitionBudget--;
            }
            $context['status'] = sf_ap_world_status($context['db'], time());
            unset($context);
        }

        $activationBlocked = [];
        while ($transitionBudget > 0) {
            $globalActive = array_sum(array_map(static fn(array $c): int => (int) $c['status']['active'], $contexts));
            $surplusNo = null;
            $surplus = 0;
            foreach ($contexts as $number => $context) {
                if (!empty($context['status']['paused'])) continue;
                $delta = (int) $context['status']['active'] - (int) ($quotas[$number] ?? 0);
                if ($delta > $surplus) { $surplus = $delta; $surplusNo = $number; }
            }
            if ($surplusNo !== null) {
                $context = &$contexts[$surplusNo];
                $account = $context['db']->query("SELECT * FROM sf_autoplayer_accounts WHERE state='active'
                    ORDER BY lifecycle_until ASC,id ASC LIMIT 1")->fetch(PDO::FETCH_ASSOC) ?: null;
                if ($account !== null) {
                    sf_ap_deactivate($context['db'], $context['world'], $account,
                        'world target adjusted', false, $config);
                    $summary['transitions']++;
                    $transitionBudget--;
                    $context['status'] = sf_ap_world_status($context['db'], time());
                    unset($context);
                    continue;
                }
                unset($context);
            }
            if ($globalActive >= $target || $globalActive >= (int) $config['max_online']) {
                break;
            }
            $deficitNo = sf_ap_pick_deficit_world($contexts, $quotas, $activationBlocked);
            if ($deficitNo === null) break;
            $metrics = sf_ap_global_account_metrics($contexts, $started);
            $context = &$contexts[$deficitNo];
            $account = sf_ap_activate_one($context['db'], $context['world'], $config, $summary['new_accounts'],
                $metrics['attempts_today'], $metrics['historical'], $metrics['pool'],
                $metrics['new_today'] < $dailyNewTarget);
            if ($account === null) {
                $activationBlocked[$deficitNo] = true;
                unset($context);
                continue;
            }
            $summary['transitions']++;
            $transitionBudget--;
            $context['status'] = sf_ap_world_status($context['db'], time());
            unset($context);
        }

        $actionBudget = (int) $config['max_actions_per_run'];
        foreach ($contexts as $number => &$context) {
            if ($actionBudget <= 0 || !empty($context['status']['paused'])) continue;
            $st = $context['db']->prepare("SELECT * FROM sf_autoplayer_accounts
                WHERE state='active' AND (next_poll_at<=:poll_due OR next_action_at<=:action_due
                    OR lifecycle_until<=:lifecycle_due)
                ORDER BY LEAST(IF(next_poll_at=0,2147483647,next_poll_at),IF(next_action_at=0,2147483647,next_action_at)) ASC
                LIMIT :lim");
            $dueAt = time();
            $st->bindValue(':poll_due', $dueAt, PDO::PARAM_INT);
            $st->bindValue(':action_due', $dueAt, PDO::PARAM_INT);
            $st->bindValue(':lifecycle_due', $dueAt, PDO::PARAM_INT);
            $st->bindValue(':lim', max(1, $actionBudget), PDO::PARAM_INT);
            $st->execute();
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $account) {
                if ($actionBudget <= 0) break;
                $out = sf_ap_process_account($context['db'], $context['world'], $config, $account, $actionBudget);
                $summary['actions'] += (int) $out['actions'];
                $summary['errors'] += (int) $out['errors'];
                $summary['transitions'] += (int) $out['transition'];
            }
            $context['status'] = sf_ap_world_status($context['db'], time());
        }
        unset($context);
        $summary['online'] = array_sum(array_map(static fn(array $c): int => (int) $c['status']['online'], $contexts));
        $summary['active'] = array_sum(array_map(static fn(array $c): int => (int) $c['status']['active'], $contexts));
        foreach ($contexts as $number => $context) {
            $summary['worlds'][$number] = array_merge($context['status'], ['quota' => $quotas[$number] ?? 0]);
        }
        $summary['status'] = 'ok';
        sf_ap_store_runs($contexts, $summary, $quotas, $started);
        return $summary;
    } finally {
        flock($lock, LOCK_UN);
        fclose($lock);
    }
}

/** @param array<int,array<string,mixed>> $contexts @param array<int,int> $quotas */
function sf_ap_store_runs(array $contexts, array $summary, array $quotas, int $started): void
{
    foreach ($contexts as $number => $context) {
        try {
            $status = $context['status'];
            $st = $context['db']->prepare('INSERT INTO sf_autoplayer_runs
                (started_at,finished_at,mode,target_online,world_quota,managed_count,active_count,online_count,
                 transitions_count,actions_count,errors_count,summary_json)
                VALUES (:started,:finished,:mode,:target,:quota,:managed,:active,:online,:transitions,:actions,:errors,:summary)');
            $st->execute([
                ':started' => $started, ':finished' => time(),
                ':mode' => !empty($summary['dry_run']) ? 'dry-run' : (string) ($summary['status'] ?? 'run'),
                ':target' => (int) ($summary['target'] ?? 0), ':quota' => (int) ($quotas[$number] ?? 0),
                ':managed' => (int) ($status['managed'] ?? 0), ':active' => (int) ($status['active'] ?? 0),
                ':online' => (int) ($status['online'] ?? 0), ':transitions' => (int) ($summary['transitions'] ?? 0),
                ':actions' => (int) ($summary['actions'] ?? 0), ':errors' => (int) ($summary['errors'] ?? 0),
                ':summary' => json_encode(['global_online' => (int) ($summary['online'] ?? 0),
                    'global_active' => (int) ($summary['active'] ?? 0)], JSON_UNESCAPED_SLASHES),
            ]);
            $context['db']->exec('DELETE FROM sf_autoplayer_events WHERE created_at<' . (time() - 90 * 86400));
            $context['db']->exec('DELETE FROM sf_autoplayer_runs WHERE started_at<' . (time() - 180 * 86400));
        } catch (Throwable $e) {
            // Observability failure must not duplicate gameplay actions by retrying the whole run.
        }
    }
}
