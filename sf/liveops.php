<?php
declare(strict_types=1);

if (!function_exists('sf_lo_config')) {

function sf_lo_config(): array
{
    static $config = null;
    if ($config === null) {
        $config = require __DIR__ . '/../shop/liveops.config.php';
    }
    return $config;
}

function sf_lo_feature_defs(): array
{
    return sf_lo_config()['features'];
}

function sf_lo_seed_defaults(PDO $db): void
{
    $insert = $db->prepare('INSERT IGNORE INTO sf_settings (skey,svalue,updated_at) VALUES (:k,\'0\',:t)');
    $insert->execute([':k' => 'liveops.enabled', ':t' => time()]);
    foreach (array_keys(sf_lo_feature_defs()) as $feature) {
        $insert->execute([':k' => 'liveops.' . $feature, ':t' => time()]);
    }
    $survey = sf_lo_config()['default_survey'];
    $db->prepare('INSERT IGNORE INTO sf_liveops_surveys
        (survey_key,question_text,options_json,starts_at,ends_at,active,created_at)
        VALUES (:k,:q,:o,0,0,0,:t)')->execute([
            ':k' => $survey['key'], ':q' => $survey['question'],
            ':o' => json_encode($survey['options'], JSON_UNESCAPED_UNICODE), ':t' => time(),
        ]);
}

function sf_lo_schema(PDO $db): void
{
    static $done = [];
    $id = spl_object_id($db);
    if (isset($done[$id])) return;

    $tableNames = ['sf_liveops_claims','sf_liveops_events','sf_liveops_weekly','sf_liveops_world_boss',
        'sf_liveops_world_boss_players','sf_liveops_guild_projects','sf_liveops_guild_contrib','sf_liveops_arena',
        'sf_liveops_cosmetics','sf_liveops_profiles','sf_liveops_returnee','sf_liveops_mentors',
        'sf_liveops_hellevator_signup','sf_liveops_pass','sf_liveops_surveys','sf_liveops_votes','sf_liveops_tower'];
    try {
        $marks = implode(',', array_fill(0, count($tableNames), '?'));
        $q = $db->prepare("SELECT COUNT(*) FROM information_schema.tables
            WHERE table_schema=DATABASE() AND table_name IN ($marks)");
        $q->execute($tableNames);
        if ((int) $q->fetchColumn() === count($tableNames)) {
            $done[$id] = true;
            return;
        }
    } catch (Throwable $e) { }

    $ddl = [
        "CREATE TABLE IF NOT EXISTS sf_liveops_claims (
            player_id INT UNSIGNED NOT NULL,
            claim_key VARCHAR(120) NOT NULL,
            reward_json TEXT NULL,
            claimed_at BIGINT UNSIGNED NOT NULL DEFAULT 0,
            PRIMARY KEY (player_id, claim_key),
            KEY idx_lo_claim_time (claimed_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
        "CREATE TABLE IF NOT EXISTS sf_liveops_events (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            player_id INT UNSIGNED NOT NULL DEFAULT 0,
            event_type VARCHAR(40) NOT NULL,
            metric VARCHAR(40) NOT NULL DEFAULT '',
            amount BIGINT NOT NULL DEFAULT 0,
            context_key VARCHAR(80) NOT NULL DEFAULT '',
            created_at BIGINT UNSIGNED NOT NULL DEFAULT 0,
            KEY idx_lo_event_player_time (player_id, created_at),
            KEY idx_lo_event_type_context (event_type, context_key)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
        "CREATE TABLE IF NOT EXISTS sf_liveops_weekly (
            player_id INT UNSIGNED NOT NULL,
            week_key INT UNSIGNED NOT NULL,
            board_json TEXT NOT NULL,
            baseline_json TEXT NOT NULL,
            claimed_json TEXT NOT NULL,
            created_at BIGINT UNSIGNED NOT NULL DEFAULT 0,
            updated_at BIGINT UNSIGNED NOT NULL DEFAULT 0,
            PRIMARY KEY (player_id, week_key),
            KEY idx_lo_weekly_week (week_key)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
        "CREATE TABLE IF NOT EXISTS sf_liveops_world_boss (
            event_key INT UNSIGNED NOT NULL PRIMARY KEY,
            starts_at BIGINT UNSIGNED NOT NULL,
            ends_at BIGINT UNSIGNED NOT NULL,
            boss_hp BIGINT UNSIGNED NOT NULL,
            boss_max_hp BIGINT UNSIGNED NOT NULL,
            weakpoint VARCHAR(12) NOT NULL,
            defeated_at BIGINT UNSIGNED NOT NULL DEFAULT 0,
            updated_at BIGINT UNSIGNED NOT NULL DEFAULT 0
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
        "CREATE TABLE IF NOT EXISTS sf_liveops_world_boss_players (
            event_key INT UNSIGNED NOT NULL,
            player_id INT UNSIGNED NOT NULL,
            damage BIGINT UNSIGNED NOT NULL DEFAULT 0,
            attempt_day INT UNSIGNED NOT NULL DEFAULT 0,
            attempts_today TINYINT UNSIGNED NOT NULL DEFAULT 0,
            best_hit BIGINT UNSIGNED NOT NULL DEFAULT 0,
            updated_at BIGINT UNSIGNED NOT NULL DEFAULT 0,
            PRIMARY KEY (event_key, player_id),
            KEY idx_lo_boss_damage (event_key, damage)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
        "CREATE TABLE IF NOT EXISTS sf_liveops_guild_projects (
            season_key INT UNSIGNED NOT NULL,
            guild_id INT UNSIGNED NOT NULL,
            project_key VARCHAR(40) NOT NULL,
            wood BIGINT UNSIGNED NOT NULL DEFAULT 0,
            stone BIGINT UNSIGNED NOT NULL DEFAULT 0,
            gold BIGINT UNSIGNED NOT NULL DEFAULT 0,
            points BIGINT UNSIGNED NOT NULL DEFAULT 0,
            completed_at BIGINT UNSIGNED NOT NULL DEFAULT 0,
            updated_at BIGINT UNSIGNED NOT NULL DEFAULT 0,
            PRIMARY KEY (season_key, guild_id, project_key),
            KEY idx_lo_project_points (season_key, points)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
        "CREATE TABLE IF NOT EXISTS sf_liveops_guild_contrib (
            season_key INT UNSIGNED NOT NULL,
            guild_id INT UNSIGNED NOT NULL,
            player_id INT UNSIGNED NOT NULL,
            day_key INT UNSIGNED NOT NULL,
            wood BIGINT UNSIGNED NOT NULL DEFAULT 0,
            stone BIGINT UNSIGNED NOT NULL DEFAULT 0,
            gold BIGINT UNSIGNED NOT NULL DEFAULT 0,
            points BIGINT UNSIGNED NOT NULL DEFAULT 0,
            updated_at BIGINT UNSIGNED NOT NULL DEFAULT 0,
            PRIMARY KEY (season_key, guild_id, player_id, day_key),
            KEY idx_lo_contrib_player (player_id, season_key)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
        "CREATE TABLE IF NOT EXISTS sf_liveops_arena (
            season_key INT UNSIGNED NOT NULL,
            player_id INT UNSIGNED NOT NULL,
            level_band SMALLINT UNSIGNED NOT NULL,
            score BIGINT NOT NULL DEFAULT 0,
            honor_snapshot BIGINT NOT NULL DEFAULT 0,
            wins_snapshot BIGINT NOT NULL DEFAULT 0,
            updated_at BIGINT UNSIGNED NOT NULL DEFAULT 0,
            PRIMARY KEY (season_key, player_id),
            KEY idx_lo_arena_board (season_key, level_band, score)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
        "CREATE TABLE IF NOT EXISTS sf_liveops_cosmetics (
            player_id INT UNSIGNED NOT NULL,
            cosmetic_key VARCHAR(100) NOT NULL,
            cosmetic_kind VARCHAR(20) NOT NULL,
            source_key VARCHAR(100) NOT NULL DEFAULT '',
            unlocked_at BIGINT UNSIGNED NOT NULL DEFAULT 0,
            PRIMARY KEY (player_id, cosmetic_key),
            KEY idx_lo_cosmetic_kind (player_id, cosmetic_kind)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
        "CREATE TABLE IF NOT EXISTS sf_liveops_profiles (
            player_id INT UNSIGNED NOT NULL PRIMARY KEY,
            frame_key VARCHAR(100) NOT NULL DEFAULT '',
            banner_key VARCHAR(100) NOT NULL DEFAULT '',
            title_key VARCHAR(100) NOT NULL DEFAULT '',
            showcase_json TEXT NOT NULL,
            planner_json TEXT NOT NULL,
            last_visit_at BIGINT UNSIGNED NOT NULL DEFAULT 0,
            returnee_started_at BIGINT UNSIGNED NOT NULL DEFAULT 0,
            returnee_step TINYINT UNSIGNED NOT NULL DEFAULT 0,
            updated_at BIGINT UNSIGNED NOT NULL DEFAULT 0
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
        "CREATE TABLE IF NOT EXISTS sf_liveops_returnee (
            player_id INT UNSIGNED NOT NULL PRIMARY KEY,
            started_at BIGINT UNSIGNED NOT NULL DEFAULT 0,
            expires_at BIGINT UNSIGNED NOT NULL DEFAULT 0,
            baseline_json TEXT NOT NULL,
            claimed_mask TINYINT UNSIGNED NOT NULL DEFAULT 0,
            updated_at BIGINT UNSIGNED NOT NULL DEFAULT 0
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
        "CREATE TABLE IF NOT EXISTS sf_liveops_mentors (
            mentor_id INT UNSIGNED NOT NULL,
            mentee_id INT UNSIGNED NOT NULL,
            status VARCHAR(16) NOT NULL DEFAULT 'active',
            created_at BIGINT UNSIGNED NOT NULL DEFAULT 0,
            completed_at BIGINT UNSIGNED NOT NULL DEFAULT 0,
            PRIMARY KEY (mentee_id),
            KEY idx_lo_mentor (mentor_id, status)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
        "CREATE TABLE IF NOT EXISTS sf_liveops_hellevator_signup (
            cycle_key BIGINT UNSIGNED NOT NULL,
            guild_id INT UNSIGNED NOT NULL,
            player_id INT UNSIGNED NOT NULL,
            role_key VARCHAR(16) NOT NULL,
            note_text VARCHAR(120) NOT NULL DEFAULT '',
            created_at BIGINT UNSIGNED NOT NULL DEFAULT 0,
            updated_at BIGINT UNSIGNED NOT NULL DEFAULT 0,
            PRIMARY KEY (cycle_key, player_id),
            KEY idx_lo_hv_guild (cycle_key, guild_id, role_key)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
        "CREATE TABLE IF NOT EXISTS sf_liveops_pass (
            season_key INT UNSIGNED NOT NULL,
            player_id INT UNSIGNED NOT NULL,
            pass_xp INT UNSIGNED NOT NULL DEFAULT 0,
            free_claim_mask INT UNSIGNED NOT NULL DEFAULT 0,
            support_claim_mask INT UNSIGNED NOT NULL DEFAULT 0,
            supporter TINYINT(1) NOT NULL DEFAULT 0,
            updated_at BIGINT UNSIGNED NOT NULL DEFAULT 0,
            PRIMARY KEY (season_key, player_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
        "CREATE TABLE IF NOT EXISTS sf_liveops_surveys (
            survey_key VARCHAR(60) NOT NULL PRIMARY KEY,
            question_text VARCHAR(240) NOT NULL,
            options_json TEXT NOT NULL,
            starts_at BIGINT UNSIGNED NOT NULL DEFAULT 0,
            ends_at BIGINT UNSIGNED NOT NULL DEFAULT 0,
            active TINYINT(1) NOT NULL DEFAULT 0,
            created_at BIGINT UNSIGNED NOT NULL DEFAULT 0
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
        "CREATE TABLE IF NOT EXISTS sf_liveops_votes (
            survey_key VARCHAR(60) NOT NULL,
            player_id INT UNSIGNED NOT NULL,
            choice_no TINYINT UNSIGNED NOT NULL,
            voted_at BIGINT UNSIGNED NOT NULL DEFAULT 0,
            PRIMARY KEY (survey_key, player_id),
            KEY idx_lo_vote_choice (survey_key, choice_no)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
        "CREATE TABLE IF NOT EXISTS sf_liveops_tower (
            season_key INT UNSIGNED NOT NULL,
            player_id INT UNSIGNED NOT NULL,
            floor_no SMALLINT UNSIGNED NOT NULL DEFAULT 1,
            best_floor SMALLINT UNSIGNED NOT NULL DEFAULT 0,
            attempt_day INT UNSIGNED NOT NULL DEFAULT 0,
            attempts_today TINYINT UNSIGNED NOT NULL DEFAULT 0,
            updated_at BIGINT UNSIGNED NOT NULL DEFAULT 0,
            PRIMARY KEY (season_key, player_id),
            KEY idx_lo_tower_best (season_key, best_floor)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"
    ];

    foreach ($ddl as $sql) $db->exec($sql);

    sf_lo_seed_defaults($db);
    $done[$id] = true;
}

function sf_lo_setting(PDO $db, string $key, string $default = '0'): string
{
    try {
        $q = $db->prepare('SELECT svalue FROM sf_settings WHERE skey=:k LIMIT 1');
        $q->execute([':k' => $key]);
        $v = $q->fetchColumn();
        return $v === false ? $default : (string) $v;
    } catch (Throwable $e) {
        return $default;
    }
}

function sf_lo_feature_enabled(PDO $db, string $feature): bool
{
    if (!array_key_exists($feature, sf_lo_feature_defs())) return false;
    return sf_lo_setting($db, 'liveops.enabled') === '1'
        && sf_lo_setting($db, 'liveops.' . $feature) === '1';
}

function sf_lo_master_enabled(PDO $db): bool
{
    return sf_lo_setting($db, 'liveops.enabled') === '1';
}

function sf_lo_hub_enabled(PDO $db): bool
{
    if (!sf_lo_master_enabled($db)) return false;
    foreach (array_keys(sf_lo_feature_defs()) as $feature) {
        if (sf_lo_setting($db, 'liveops.' . $feature) === '1') return true;
    }
    return false;
}

function sf_lo_csrf_token(int $playerId, string $action): string
{
    return substr(hash('sha256', (string) ($_COOKIE['ssid'] ?? '') . '|liveops|' . $playerId
        . '|' . $action . '|' . (string) ($GLOBALS['passSalt'] ?? '')), 0, 40);
}

function sf_lo_csrf_ok(int $playerId, string $action, string $token): bool
{
    return $playerId > 0 && hash_equals(sf_lo_csrf_token($playerId, $action), $token);
}

function sf_lo_day_key(?int $now = null): int { return (int) date('Ymd', $now ?? time()); }
function sf_lo_week_key(?int $now = null): int { return (int) date('oW', $now ?? time()); }

function sf_lo_season_info(?int $now = null): array
{
    $cfg = sf_lo_config()['season'];
    $epoch = (int) strtotime((string) $cfg['epoch']);
    $span = max(1, (int) $cfg['days']) * 86400;
    $now = $now ?? time();
    $idx = max(0, (int) floor(($now - $epoch) / $span));
    $start = $epoch + ($idx * $span);
    return ['key' => $idx + 1, 'start' => $start, 'end' => $start + $span];
}

function sf_lo_json_array(mixed $raw): array
{
    $v = is_string($raw) ? json_decode($raw, true) : $raw;
    return is_array($v) ? $v : [];
}

function sf_lo_event(PDO $db, int $playerId, string $type, string $metric = '', int $amount = 0, string $context = ''): void
{
    $db->prepare('INSERT INTO sf_liveops_events
        (player_id,event_type,metric,amount,context_key,created_at) VALUES (:p,:e,:m,:a,:c,:t)')
       ->execute([':p' => max(0, $playerId), ':e' => mb_substr($type, 0, 40),
           ':m' => mb_substr($metric, 0, 40), ':a' => $amount,
           ':c' => mb_substr($context, 0, 80), ':t' => time()]);
}

function sf_lo_claim_exists(PDO $db, int $playerId, string $claimKey): bool
{
    $q = $db->prepare('SELECT 1 FROM sf_liveops_claims WHERE player_id=:p AND claim_key=:k LIMIT 1');
    $q->execute([':p' => $playerId, ':k' => $claimKey]);
    return (bool) $q->fetchColumn();
}

function sf_lo_claim_insert(PDO $db, int $playerId, string $claimKey, array $reward = []): bool
{
    $q = $db->prepare('INSERT IGNORE INTO sf_liveops_claims (player_id,claim_key,reward_json,claimed_at)
        VALUES (:p,:k,:r,:t)');
    $q->execute([':p' => $playerId, ':k' => mb_substr($claimKey, 0, 120),
        ':r' => json_encode($reward, JSON_UNESCAPED_UNICODE), ':t' => time()]);
    return $q->rowCount() === 1;
}

function sf_lo_unlock_cosmetic(PDO $db, int $playerId, string $key, string $kind, string $source): bool
{
    $q = $db->prepare('INSERT IGNORE INTO sf_liveops_cosmetics
        (player_id,cosmetic_key,cosmetic_kind,source_key,unlocked_at) VALUES (:p,:k,:kind,:s,:t)');
    $q->execute([':p' => $playerId, ':k' => mb_substr($key, 0, 100),
        ':kind' => mb_substr($kind, 0, 20), ':s' => mb_substr($source, 0, 100), ':t' => time()]);
    return $q->rowCount() === 1;
}

function sf_lo_cosmetics(PDO $db, int $playerId): array
{
    $q = $db->prepare('SELECT cosmetic_key,cosmetic_kind,source_key,unlocked_at
        FROM sf_liveops_cosmetics WHERE player_id=:p ORDER BY unlocked_at DESC,cosmetic_key LIMIT 200');
    $q->execute([':p' => $playerId]);
    return $q->fetchAll(PDO::FETCH_ASSOC) ?: [];
}

function sf_lo_player_metrics(array $player): array
{
    return [
        'questsdone' => max(0, (int) ($player['questsdone'] ?? 0)),
        'fightswon' => max(0, (int) ($player['fightswon'] ?? 0)),
        'fortresswon' => max(0, (int) ($player['fortresswon'] ?? 0)),
        'hellevator_points' => max(0, (int) ($player['hellevator_points'] ?? 0)),
    ];
}

function sf_lo_load_player(PDO $db, int $playerId, bool $forUpdate = false): array
{
    $q = $db->prepare('SELECT * FROM players WHERE ID=:p' . ($forUpdate ? ' FOR UPDATE' : ''));
    $q->execute([':p' => $playerId]);
    return $q->fetch(PDO::FETCH_ASSOC) ?: [];
}

function sf_lo_weekly_state(PDO $db, array $player, bool $ensure = true, ?int $now = null): array
{
    sf_lo_schema($db);
    $pid = (int) ($player['ID'] ?? 0);
    $week = sf_lo_week_key($now);
    $q = $db->prepare('SELECT * FROM sf_liveops_weekly WHERE player_id=:p AND week_key=:w');
    $q->execute([':p' => $pid, ':w' => $week]);
    $row = $q->fetch(PDO::FETCH_ASSOC);
    if (!$row && $ensure && $pid > 0) {
        $all = array_keys(sf_lo_config()['weekly_tasks']);
        $offset = $week % count($all);
        $rotated = array_merge(array_slice($all, $offset), array_slice($all, 0, $offset));
        $board = array_slice($rotated, 0, 3);
        $baseline = sf_lo_player_metrics($player);
        $now = $now ?? time();
        $db->prepare('INSERT IGNORE INTO sf_liveops_weekly
            (player_id,week_key,board_json,baseline_json,claimed_json,created_at,updated_at)
            VALUES (:p,:w,:b,:base,\'[]\',:t,:t2)')->execute([
                ':p' => $pid, ':w' => $week, ':b' => json_encode($board),
                ':base' => json_encode($baseline), ':t' => $now, ':t2' => $now,
            ]);
        $q->execute([':p' => $pid, ':w' => $week]);
        $row = $q->fetch(PDO::FETCH_ASSOC);
    }
    if (!$row) return ['player_id' => $pid, 'week_key' => $week, 'board' => [], 'baseline' => [], 'claimed' => []];
    $row['board'] = sf_lo_json_array($row['board_json']);
    $row['baseline'] = sf_lo_json_array($row['baseline_json']);
    $row['claimed'] = sf_lo_json_array($row['claimed_json']);
    return $row;
}

function sf_lo_weekly_progress(array $player, array $state): array
{
    $defs = sf_lo_config()['weekly_tasks'];
    $metrics = sf_lo_player_metrics($player);
    $out = [];
    foreach ($state['board'] as $taskKey) {
        if (!isset($defs[$taskKey])) continue;
        $def = $defs[$taskKey];
        $metric = (string) $def['metric'];
        $progress = max(0, ($metrics[$metric] ?? 0) - (int) ($state['baseline'][$metric] ?? 0));
        $out[$taskKey] = ['label' => $def['label'], 'target' => (int) $def['target'],
            'progress' => min((int) $def['target'], $progress),
            'claimed' => in_array($taskKey, $state['claimed'], true)];
    }
    return $out;
}

function sf_lo_pass_add_xp_locked(PDO $db, int $playerId, int $amount, ?int $now = null): void
{
    if ($amount <= 0) return;
    $season = sf_lo_season_info($now)['key'];
    $db->prepare('INSERT INTO sf_liveops_pass (season_key,player_id,pass_xp,updated_at)
        VALUES (:s,:p,:x,:t) ON DUPLICATE KEY UPDATE pass_xp=LEAST(1000000,pass_xp+VALUES(pass_xp)),updated_at=VALUES(updated_at)')
       ->execute([':s' => $season, ':p' => $playerId, ':x' => $amount, ':t' => $now ?? time()]);
}

function sf_lo_weekly_claim(PDO $db, int $playerId, string $taskKey, ?int $now = null): array
{
    sf_lo_schema($db);
    if (!sf_lo_feature_enabled($db, 'weekly')) return ['ok' => false, 'code' => 'disabled'];
    $now = $now ?? time();
    $week = sf_lo_week_key($now);
    $player = sf_lo_load_player($db, $playerId);
    if (!$player) return ['ok' => false, 'code' => 'player'];
    sf_lo_weekly_state($db, $player, true, $now);
    try {
        $db->beginTransaction();
        $q = $db->prepare('SELECT * FROM sf_liveops_weekly WHERE player_id=:p AND week_key=:w FOR UPDATE');
        $q->execute([':p' => $playerId, ':w' => $week]);
        $row = $q->fetch(PDO::FETCH_ASSOC);
        if (!$row) throw new RuntimeException('state');
        $board = sf_lo_json_array($row['board_json']);
        $base = sf_lo_json_array($row['baseline_json']);
        $claimed = sf_lo_json_array($row['claimed_json']);
        $defs = sf_lo_config()['weekly_tasks'];
        if (!in_array($taskKey, $board, true) || !isset($defs[$taskKey])) {
            $db->rollBack(); return ['ok' => false, 'code' => 'task'];
        }
        if (in_array($taskKey, $claimed, true)) {
            $db->rollBack(); return ['ok' => false, 'code' => 'claimed'];
        }
        $lockedPlayer = sf_lo_load_player($db, $playerId, true);
        $def = $defs[$taskKey];
        $metric = (string) $def['metric'];
        $progress = max(0, (int) ($lockedPlayer[$metric] ?? 0) - (int) ($base[$metric] ?? 0));
        if ($progress < (int) $def['target']) {
            $db->rollBack(); return ['ok' => false, 'code' => 'progress'];
        }
        $claimKey = 'weekly:' . $week . ':' . $taskKey;
        $cosmetic = 'weekly_' . $week . '_' . $taskKey;
        if (!sf_lo_claim_insert($db, $playerId, $claimKey, ['cosmetic' => $cosmetic, 'pass_xp' => 20])) {
            $db->rollBack(); return ['ok' => false, 'code' => 'claimed'];
        }
        sf_lo_unlock_cosmetic($db, $playerId, $cosmetic, 'badge', $claimKey);
        sf_lo_pass_add_xp_locked($db, $playerId, 20, $now);
        $claimed[] = $taskKey;
        $db->prepare('UPDATE sf_liveops_weekly SET claimed_json=:c,updated_at=:t WHERE player_id=:p AND week_key=:w')
           ->execute([':c' => json_encode(array_values(array_unique($claimed))), ':t' => $now, ':p' => $playerId, ':w' => $week]);
        sf_lo_event($db, $playerId, 'weekly_claim', $taskKey, 1, (string) $week);
        $db->commit();
        return ['ok' => true, 'code' => 'claimed', 'cosmetic' => $cosmetic, 'pass_xp' => 20];
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        return ['ok' => false, 'code' => 'error'];
    }
}

function sf_lo_order_history(PDO $db, int $playerId, int $limit = 12): array
{
    try {
        $limit = max(1, min(50, $limit));
        $q = $db->prepare('SELECT id,article_identifier,fiat_amount,fiat_currency,status,coin,content_json,created_at,expires_at,granted_at
            FROM shop_orders WHERE player_id=:p ORDER BY id DESC LIMIT ' . $limit);
        $q->execute([':p' => $playerId]);
        $rows = $q->fetchAll(PDO::FETCH_ASSOC) ?: [];
        foreach ($rows as &$row) {
            $parts = [];
            foreach (sf_lo_json_array($row['content_json'] ?? '') as $item) {
                if (!is_array($item)) continue;
                $type = preg_replace('/[^a-z0-9_ -]/i', '', (string) ($item['type'] ?? 'item'));
                $amount = max(0, (int) ($item['amount'] ?? 0)) + max(0, (int) ($item['bonus'] ?? 0));
                $parts[] = number_format($amount) . ' ' . $type;
            }
            $row['content_summary'] = implode(', ', array_slice($parts, 0, 5));
            unset($row['content_json']);
        }
        unset($row);
        return $rows;
    } catch (Throwable $e) {
        return [];
    }
}

function sf_lo_active_surveys(PDO $db, int $playerId, ?int $now = null): array
{
    sf_lo_schema($db);
    $now = $now ?? time();
    $q = $db->prepare('SELECT s.*,(SELECT choice_no FROM sf_liveops_votes v WHERE v.survey_key=s.survey_key AND v.player_id=:p) choice_no
        FROM sf_liveops_surveys s WHERE s.active=1 AND (s.starts_at=0 OR s.starts_at<=:n)
        AND (s.ends_at=0 OR s.ends_at>:n2) ORDER BY s.created_at DESC');
    $q->execute([':p' => $playerId, ':n' => $now, ':n2' => $now]);
    $rows = $q->fetchAll(PDO::FETCH_ASSOC) ?: [];
    foreach ($rows as &$row) $row['options'] = sf_lo_json_array($row['options_json']);
    unset($row);
    return $rows;
}

function sf_lo_vote(PDO $db, int $playerId, string $surveyKey, int $choice, ?int $now = null): array
{
    sf_lo_schema($db);
    if (!sf_lo_feature_enabled($db, 'surveys')) return ['ok' => false, 'code' => 'disabled'];
    $now = $now ?? time();
    $q = $db->prepare('SELECT options_json FROM sf_liveops_surveys WHERE survey_key=:k AND active=1
        AND (starts_at=0 OR starts_at<=:n) AND (ends_at=0 OR ends_at>:n2) LIMIT 1');
    $q->execute([':k' => $surveyKey, ':n' => $now, ':n2' => $now]);
    $raw = $q->fetchColumn();
    if ($raw === false) return ['ok' => false, 'code' => 'survey'];
    $options = sf_lo_json_array($raw);
    if ($choice < 0 || !array_key_exists($choice, $options)) return ['ok' => false, 'code' => 'choice'];
    $db->prepare('INSERT INTO sf_liveops_votes (survey_key,player_id,choice_no,voted_at)
        VALUES (:k,:p,:c,:t) ON DUPLICATE KEY UPDATE choice_no=VALUES(choice_no),voted_at=VALUES(voted_at)')
       ->execute([':k' => $surveyKey, ':p' => $playerId, ':c' => $choice, ':t' => $now]);
    sf_lo_event($db, $playerId, 'survey_vote', $surveyKey, $choice, $surveyKey);
    return ['ok' => true, 'code' => 'voted'];
}

function sf_lo_hellevator_cycle(PDO $db, ?int $now = null): array
{
    $now = $now ?? time();
    try {
        require_once __DIR__ . '/eventcore.php';
        if (function_exists('getHellevatorPhase')) {
            $p = getHellevatorPhase($now, $db);
            return ['key' => max(1, (int) ($p['start'] ?? $now)), 'phase' => (string) ($p['phase'] ?? 'off'),
                'start' => (int) ($p['start'] ?? 0), 'end' => (int) ($p['end'] ?? 0), 'claim_end' => (int) ($p['claimEnd'] ?? 0)];
        }
    } catch (Throwable $e) { }
    return ['key' => (int) date('Ym', $now), 'phase' => 'off', 'start' => 0, 'end' => 0, 'claim_end' => 0];
}

function sf_lo_hellevator_signup(PDO $db, int $playerId, string $role, string $note, ?int $now = null): array
{
    sf_lo_schema($db);
    if (!sf_lo_feature_enabled($db, 'hellevator_board')) return ['ok' => false, 'code' => 'disabled'];
    $roles = ['push', 'support', 'late'];
    if (!in_array($role, $roles, true)) return ['ok' => false, 'code' => 'role'];
    $now = $now ?? time();
    $note = trim(preg_replace('/[\x00-\x1F\x7F]/u', '', $note) ?? '');
    $note = mb_substr($note, 0, 120);
    $cycle = sf_lo_hellevator_cycle($db, $now);
    $player = sf_lo_load_player($db, $playerId);
    $guildId = max(0, (int) ($player['guild'] ?? 0));
    if ($guildId <= 0) return ['ok' => false, 'code' => 'guild'];
    try {
        $db->beginTransaction();
        $existing = $db->prepare('SELECT guild_id FROM sf_liveops_hellevator_signup WHERE cycle_key=:c AND player_id=:p FOR UPDATE');
        $existing->execute([':c' => $cycle['key'], ':p' => $playerId]);
        $oldGuild = $existing->fetchColumn();
        if ($oldGuild === false) {
            $count = $db->prepare('SELECT COUNT(*) FROM sf_liveops_hellevator_signup WHERE cycle_key=:c AND guild_id=:g');
            $count->execute([':c' => $cycle['key'], ':g' => $guildId]);
            if ((int) $count->fetchColumn() >= 50) {
                $db->rollBack(); return ['ok' => false, 'code' => 'full'];
            }
        }
        $db->prepare('INSERT INTO sf_liveops_hellevator_signup
            (cycle_key,guild_id,player_id,role_key,note_text,created_at,updated_at)
            VALUES (:c,:g,:p,:r,:n,:t,:t2)
            ON DUPLICATE KEY UPDATE guild_id=VALUES(guild_id),role_key=VALUES(role_key),note_text=VALUES(note_text),updated_at=VALUES(updated_at)')
           ->execute([':c' => $cycle['key'], ':g' => $guildId, ':p' => $playerId,
               ':r' => $role, ':n' => $note, ':t' => $now, ':t2' => $now]);
        sf_lo_event($db, $playerId, 'hellevator_signup', $role, 1, (string) $cycle['key']);
        $db->commit();
        return ['ok' => true, 'code' => 'saved'];
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        return ['ok' => false, 'code' => 'error'];
    }
}

function sf_lo_hellevator_board(PDO $db, int $guildId, ?int $now = null): array
{
    if ($guildId <= 0) return [];
    $cycle = sf_lo_hellevator_cycle($db, $now);
    $q = $db->prepare('SELECT s.role_key,s.note_text,s.updated_at,p.ID,p.name,p.lvl,p.hellevator_points
        FROM sf_liveops_hellevator_signup s INNER JOIN players p ON p.ID=s.player_id
        WHERE s.cycle_key=:c AND s.guild_id=:g ORDER BY FIELD(s.role_key,\'push\',\'support\',\'late\'),p.lvl DESC,p.ID');
    $q->execute([':c' => $cycle['key'], ':g' => $guildId]);
    return $q->fetchAll(PDO::FETCH_ASSOC) ?: [];
}

function sf_lo_operations(PDO $db, array $player): array
{
    $pid = (int) ($player['ID'] ?? 0);
    $now = time();
    $weekly = sf_lo_weekly_state($db, $player, true, $now);
    $season = sf_lo_season_info($now);
    $pass = $db->prepare('SELECT * FROM sf_liveops_pass WHERE season_key=:s AND player_id=:p');
    $pass->execute([':s' => $season['key'], ':p' => $pid]);
    return [
        'premium_active' => (int) ($player['premium'] ?? 0) === 1 && ((int) ($player['premium_until'] ?? 0) === 0 || (int) $player['premium_until'] > $now),
        'premium_until' => (int) ($player['premium_until'] ?? 0),
        'boost_xp_until' => (int) ($player['boost_xp_until'] ?? 0),
        'boost_gold_until' => (int) ($player['boost_gold_until'] ?? 0),
        'hellevator_tickets' => (int) ($player['hellevator_tickets'] ?? 0),
        'weekly' => sf_lo_weekly_progress($player, $weekly),
        'orders' => sf_lo_order_history($db, $pid),
        'cosmetics' => sf_lo_cosmetics($db, $pid),
        'pass' => $pass->fetch(PDO::FETCH_ASSOC) ?: ['pass_xp' => 0, 'supporter' => 0],
    ];
}

function sf_lo_player_power(array $player, string $focus = ''): int
{
    $stats = [];
    foreach (['str', 'dex', 'intel', 'wit', 'luck'] as $key) $stats[$key] = max(0, (int) ($player[$key] ?? 0));
    $sum = array_sum($stats);
    $focusValue = $stats[$focus] ?? max($stats);
    $level = max(1, (int) ($player['lvl'] ?? 1));
    return max(1000, min(1000000000000, ($level * 1000) + ($sum * 5) + ($focusValue * 15)));
}

function sf_lo_world_boss_state(PDO $db, ?int $now = null, bool $forUpdate = false): array
{
    sf_lo_schema($db);
    $now = $now ?? time();
    $key = sf_lo_week_key($now);
    $start = (int) strtotime('monday this week 00:00:00', $now);
    $end = $start + 7 * 86400;
    $cfg = sf_lo_config()['world_boss'];
    $weakpoints = $cfg['weakpoints'];
    $weakpoint = (string) $weakpoints[$key % count($weakpoints)];
    $maxHp = max(1, (int) $cfg['max_hp']);
    $db->prepare('INSERT IGNORE INTO sf_liveops_world_boss
        (event_key,starts_at,ends_at,boss_hp,boss_max_hp,weakpoint,updated_at)
        VALUES (:k,:s,:e,:hp,:max,:w,:t)')->execute([
            ':k' => $key, ':s' => $start, ':e' => $end, ':hp' => $maxHp,
            ':max' => $maxHp, ':w' => $weakpoint, ':t' => $now,
        ]);
    $q = $db->prepare('SELECT * FROM sf_liveops_world_boss WHERE event_key=:k' . ($forUpdate ? ' FOR UPDATE' : ''));
    $q->execute([':k' => $key]);
    return $q->fetch(PDO::FETCH_ASSOC) ?: [];
}

function sf_lo_world_boss_attack(PDO $db, int $playerId, ?int $now = null): array
{
    sf_lo_schema($db);
    if (!sf_lo_feature_enabled($db, 'world_boss')) return ['ok' => false, 'code' => 'disabled'];
    $now = $now ?? time();
    $day = sf_lo_day_key($now);
    $state = sf_lo_world_boss_state($db, $now);
    if (!$state || $now < (int) $state['starts_at'] || $now >= (int) $state['ends_at']) return ['ok' => false, 'code' => 'closed'];
    try {
        $db->beginTransaction();
        $boss = sf_lo_world_boss_state($db, $now, true);
        if ((int) $boss['boss_hp'] <= 0 || (int) $boss['defeated_at'] > 0) {
            $db->rollBack(); return ['ok' => false, 'code' => 'defeated'];
        }
        $player = sf_lo_load_player($db, $playerId, true);
        if (!$player) { $db->rollBack(); return ['ok' => false, 'code' => 'player']; }
        $db->prepare('INSERT IGNORE INTO sf_liveops_world_boss_players
            (event_key,player_id,attempt_day,updated_at) VALUES (:e,:p,:d,:t)')
           ->execute([':e' => $boss['event_key'], ':p' => $playerId, ':d' => $day, ':t' => $now]);
        $q = $db->prepare('SELECT * FROM sf_liveops_world_boss_players WHERE event_key=:e AND player_id=:p FOR UPDATE');
        $q->execute([':e' => $boss['event_key'], ':p' => $playerId]);
        $ps = $q->fetch(PDO::FETCH_ASSOC);
        $attempts = (int) $ps['attempts_today'];
        if ((int) $ps['attempt_day'] !== $day) $attempts = 0;
        $limit = max(1, (int) sf_lo_config()['world_boss']['daily_attempts']);
        if ($attempts >= $limit) { $db->rollBack(); return ['ok' => false, 'code' => 'attempts']; }
        $attemptNo = $attempts + 1;
        $power = sf_lo_player_power($player, (string) $boss['weakpoint']);
        $seed = hexdec(substr(hash('sha256', $boss['event_key'] . '|' . $playerId . '|' . $day . '|' . $attemptNo), 0, 8));
        $factor = 850 + ($seed % 301);
        $damage = (int) min(50000000, max(1000, intdiv($power * $factor, 1000)));
        $damage = min($damage, (int) $boss['boss_hp']);
        $remaining = max(0, (int) $boss['boss_hp'] - $damage);
        $defeatedAt = $remaining === 0 ? $now : (int) $boss['defeated_at'];
        $db->prepare('UPDATE sf_liveops_world_boss SET boss_hp=:hp,defeated_at=:d,updated_at=:t WHERE event_key=:e')
           ->execute([':hp' => $remaining, ':d' => $defeatedAt, ':t' => $now, ':e' => $boss['event_key']]);
        $db->prepare('UPDATE sf_liveops_world_boss_players SET damage=damage+:dmg,attempt_day=:day,
            attempts_today=:a,best_hit=GREATEST(best_hit,:best),updated_at=:t WHERE event_key=:e AND player_id=:p')
           ->execute([':dmg' => $damage, ':day' => $day, ':a' => $attemptNo, ':best' => $damage,
               ':t' => $now, ':e' => $boss['event_key'], ':p' => $playerId]);
        sf_lo_pass_add_xp_locked($db, $playerId, 5, $now);
        sf_lo_event($db, $playerId, 'world_boss_attack', (string) $boss['weakpoint'], $damage, (string) $boss['event_key']);
        if ($attemptNo === $limit) {
            sf_lo_unlock_cosmetic($db, $playerId, 'boss_scout_' . $boss['event_key'], 'badge', 'world_boss_participation');
        }
        $db->commit();
        return ['ok' => true, 'code' => $remaining === 0 ? 'defeated' : 'hit', 'damage' => $damage,
            'remaining' => $remaining, 'attempts_left' => $limit - $attemptNo, 'pass_xp' => 5];
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        return ['ok' => false, 'code' => 'error'];
    }
}

function sf_lo_world_boss_claim(PDO $db, int $playerId, ?int $now = null): array
{
    sf_lo_schema($db);
    if (!sf_lo_feature_enabled($db, 'world_boss')) return ['ok' => false, 'code' => 'disabled'];
    $boss = sf_lo_world_boss_state($db, $now);
    if (!$boss || (int) $boss['defeated_at'] <= 0) return ['ok' => false, 'code' => 'active'];
    $q = $db->prepare('SELECT damage FROM sf_liveops_world_boss_players WHERE event_key=:e AND player_id=:p');
    $q->execute([':e' => $boss['event_key'], ':p' => $playerId]);
    if ((int) $q->fetchColumn() <= 0) return ['ok' => false, 'code' => 'participation'];
    try {
        $db->beginTransaction();
        $claimKey = 'world_boss:' . $boss['event_key'];
        $cosmetic = 'boss_slayer_' . $boss['event_key'];
        if (!sf_lo_claim_insert($db, $playerId, $claimKey, ['cosmetic' => $cosmetic])) {
            $db->rollBack(); return ['ok' => false, 'code' => 'claimed'];
        }
        sf_lo_unlock_cosmetic($db, $playerId, $cosmetic, 'frame', $claimKey);
        sf_lo_event($db, $playerId, 'world_boss_claim', '', 1, (string) $boss['event_key']);
        $db->commit();
        return ['ok' => true, 'code' => 'claimed', 'cosmetic' => $cosmetic];
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        return ['ok' => false, 'code' => 'error'];
    }
}

function sf_lo_world_boss_board(PDO $db, int $eventKey, int $limit = 20): array
{
    $limit = max(1, min(100, $limit));
    $q = $db->prepare('SELECT p.ID,p.name,p.lvl,b.damage,b.best_hit FROM sf_liveops_world_boss_players b
        INNER JOIN players p ON p.ID=b.player_id WHERE b.event_key=:e ORDER BY b.damage DESC,p.ID LIMIT ' . $limit);
    $q->execute([':e' => $eventKey]);
    return $q->fetchAll(PDO::FETCH_ASSOC) ?: [];
}

function sf_lo_guild_project_state(PDO $db, int $guildId, ?int $now = null, bool $forUpdate = false): array
{
    sf_lo_schema($db);
    if ($guildId <= 0) return [];
    $now = $now ?? time();
    $season = sf_lo_season_info($now);
    $key = 'guild_hall';
    $db->prepare('INSERT IGNORE INTO sf_liveops_guild_projects
        (season_key,guild_id,project_key,updated_at) VALUES (:s,:g,:k,:t)')
       ->execute([':s' => $season['key'], ':g' => $guildId, ':k' => $key, ':t' => $now]);
    $q = $db->prepare('SELECT * FROM sf_liveops_guild_projects WHERE season_key=:s AND guild_id=:g AND project_key=:k'
        . ($forUpdate ? ' FOR UPDATE' : ''));
    $q->execute([':s' => $season['key'], ':g' => $guildId, ':k' => $key]);
    $row = $q->fetch(PDO::FETCH_ASSOC) ?: [];
    if ($row) $row['target_points'] = (int) sf_lo_config()['guild_project']['target_points'];
    return $row;
}

function sf_lo_guild_contribute(PDO $db, int $playerId, string $resource, int $amount, ?int $now = null): array
{
    sf_lo_schema($db);
    if (!sf_lo_feature_enabled($db, 'guild_projects')) return ['ok' => false, 'code' => 'disabled'];
    $caps = sf_lo_config()['guild_project']['daily_caps'];
    if (!array_key_exists($resource, $caps) || $amount <= 0) return ['ok' => false, 'code' => 'amount'];
    $now = $now ?? time();
    $day = sf_lo_day_key($now);
    $season = sf_lo_season_info($now);
    $player = sf_lo_load_player($db, $playerId);
    $guildId = max(0, (int) ($player['guild'] ?? 0));
    if ($guildId <= 0) return ['ok' => false, 'code' => 'guild'];
    sf_lo_guild_project_state($db, $guildId, $now);
    try {
        $db->beginTransaction();
        $project = sf_lo_guild_project_state($db, $guildId, $now, true);
        if ((int) $project['completed_at'] > 0) { $db->rollBack(); return ['ok' => false, 'code' => 'complete']; }
        $db->prepare('INSERT IGNORE INTO sf_liveops_guild_contrib
            (season_key,guild_id,player_id,day_key,updated_at) VALUES (:s,:g,:p,:d,:t)')
           ->execute([':s' => $season['key'], ':g' => $guildId, ':p' => $playerId, ':d' => $day, ':t' => $now]);
        $q = $db->prepare('SELECT * FROM sf_liveops_guild_contrib WHERE season_key=:s AND guild_id=:g AND player_id=:p AND day_key=:d FOR UPDATE');
        $q->execute([':s' => $season['key'], ':g' => $guildId, ':p' => $playerId, ':d' => $day]);
        $daily = $q->fetch(PDO::FETCH_ASSOC);
        $remainingCap = max(0, (int) $caps[$resource] - (int) ($daily[$resource] ?? 0));
        if ($amount > $remainingCap) { $db->rollBack(); return ['ok' => false, 'code' => 'daily', 'remaining' => $remainingCap]; }
        if ($resource === 'gold') {
            $silver = $amount * 100;
            $up = $db->prepare('UPDATE players SET silver=silver-:s,renew=1 WHERE ID=:p AND silver>=:s2');
            $up->execute([':s' => $silver, ':p' => $playerId, ':s2' => $silver]);
        } else {
            $up = $db->prepare('UPDATE fortress SET ' . $resource . '=' . $resource . '-:a WHERE owner=:p AND ' . $resource . '>=:a2');
            $up->execute([':a' => $amount, ':p' => $playerId, ':a2' => $amount]);
        }
        if ($up->rowCount() !== 1) { $db->rollBack(); return ['ok' => false, 'code' => 'balance']; }
        $points = match ($resource) { 'wood' => max(1, intdiv($amount, 1000)), 'stone' => max(1, intdiv($amount, 500)), default => max(1, intdiv($amount, 1000)) };
        $db->prepare('UPDATE sf_liveops_guild_contrib SET ' . $resource . '=' . $resource . '+:a,
            points=points+:pts,updated_at=:t WHERE season_key=:s AND guild_id=:g AND player_id=:p AND day_key=:d')
           ->execute([':a' => $amount, ':pts' => $points, ':t' => $now, ':s' => $season['key'], ':g' => $guildId, ':p' => $playerId, ':d' => $day]);
        $target = (int) sf_lo_config()['guild_project']['target_points'];
        $newPoints = min($target, (int) $project['points'] + $points);
        $completeAt = $newPoints >= $target ? $now : 0;
        $db->prepare('UPDATE sf_liveops_guild_projects SET ' . $resource . '=' . $resource . '+:a,
            points=:pts,completed_at=IF(completed_at=0,:done,completed_at),updated_at=:t
            WHERE season_key=:s AND guild_id=:g AND project_key=:k')
           ->execute([':a' => $amount, ':pts' => $newPoints, ':done' => $completeAt, ':t' => $now,
               ':s' => $season['key'], ':g' => $guildId, ':k' => 'guild_hall']);
        sf_lo_event($db, $playerId, 'guild_contribute', $resource, $points, (string) $season['key']);
        $db->commit();
        return ['ok' => true, 'code' => $completeAt ? 'completed' : 'contributed', 'points' => $points,
            'total_points' => $newPoints, 'daily_remaining' => $remainingCap - $amount];
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        return ['ok' => false, 'code' => 'error'];
    }
}

function sf_lo_guild_project_claim(PDO $db, int $playerId, ?int $now = null): array
{
    if (!sf_lo_feature_enabled($db, 'guild_projects')) return ['ok' => false, 'code' => 'disabled'];
    $player = sf_lo_load_player($db, $playerId);
    $guildId = max(0, (int) ($player['guild'] ?? 0));
    if ($guildId <= 0) return ['ok' => false, 'code' => 'guild'];
    $project = sf_lo_guild_project_state($db, $guildId, $now);
    if ((int) ($project['completed_at'] ?? 0) <= 0) return ['ok' => false, 'code' => 'active'];
    $season = (int) $project['season_key'];
    $q = $db->prepare('SELECT SUM(points) FROM sf_liveops_guild_contrib WHERE season_key=:s AND guild_id=:g AND player_id=:p');
    $q->execute([':s' => $season, ':g' => $guildId, ':p' => $playerId]);
    if ((int) $q->fetchColumn() <= 0) return ['ok' => false, 'code' => 'participation'];
    try {
        $db->beginTransaction();
        $claimKey = 'guild_project:' . $season . ':' . $guildId;
        $cosmetic = 'guild_founder_' . $season;
        if (!sf_lo_claim_insert($db, $playerId, $claimKey, ['cosmetic' => $cosmetic])) {
            $db->rollBack(); return ['ok' => false, 'code' => 'claimed'];
        }
        sf_lo_unlock_cosmetic($db, $playerId, $cosmetic, 'banner', $claimKey);
        sf_lo_event($db, $playerId, 'guild_project_claim', '', 1, (string) $season);
        $db->commit();
        return ['ok' => true, 'code' => 'claimed', 'cosmetic' => $cosmetic];
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        return ['ok' => false, 'code' => 'error'];
    }
}

function sf_lo_arena_sync(PDO $db, array $player, ?int $now = null): array
{
    sf_lo_schema($db);
    $season = sf_lo_season_info($now);
    $pid = (int) ($player['ID'] ?? 0);
    $level = max(1, (int) ($player['lvl'] ?? 1));
    $band = intdiv($level - 1, 100) * 100 + 1;
    $score = max(0, (int) ($player['honor'] ?? 0)) + max(0, (int) ($player['league_points'] ?? 0)) * 25
        + max(0, (int) ($player['league_wins'] ?? 0)) * 50;
    $db->prepare('INSERT INTO sf_liveops_arena
        (season_key,player_id,level_band,score,honor_snapshot,wins_snapshot,updated_at)
        VALUES (:s,:p,:b,:score,:h,:w,:t)
        ON DUPLICATE KEY UPDATE level_band=VALUES(level_band),score=GREATEST(score,VALUES(score)),
        honor_snapshot=VALUES(honor_snapshot),wins_snapshot=VALUES(wins_snapshot),updated_at=VALUES(updated_at)')
       ->execute([':s' => $season['key'], ':p' => $pid, ':b' => $band, ':score' => $score,
           ':h' => (int) ($player['honor'] ?? 0), ':w' => (int) ($player['league_wins'] ?? 0), ':t' => $now ?? time()]);
    $q = $db->prepare('SELECT * FROM sf_liveops_arena WHERE season_key=:s AND player_id=:p');
    $q->execute([':s' => $season['key'], ':p' => $pid]);
    return $q->fetch(PDO::FETCH_ASSOC) ?: [];
}

function sf_lo_arena_board(PDO $db, int $seasonKey, int $band, int $limit = 50): array
{
    $limit = max(1, min(100, $limit));
    $q = $db->prepare('SELECT p.ID,p.name,p.lvl,a.score,a.honor_snapshot,a.wins_snapshot
        FROM sf_liveops_arena a INNER JOIN players p ON p.ID=a.player_id
        WHERE a.season_key=:s AND a.level_band=:b ORDER BY a.score DESC,p.ID LIMIT ' . $limit);
    $q->execute([':s' => $seasonKey, ':b' => $band]);
    return $q->fetchAll(PDO::FETCH_ASSOC) ?: [];
}

function sf_lo_arena_claim(PDO $db, int $playerId, int $tier, ?int $now = null): array
{
    sf_lo_schema($db);
    if (!sf_lo_feature_enabled($db, 'arena_seasons')) return ['ok' => false, 'code' => 'disabled'];
    $thresholds = [5000, 25000, 100000];
    if (!isset($thresholds[$tier])) return ['ok' => false, 'code' => 'tier'];
    $player = sf_lo_load_player($db, $playerId);
    if (!$player) return ['ok' => false, 'code' => 'player'];
    $row = sf_lo_arena_sync($db, $player, $now);
    if ((int) ($row['score'] ?? 0) < $thresholds[$tier]) return ['ok' => false, 'code' => 'score'];
    try {
        $db->beginTransaction();
        $claimKey = 'arena:' . $row['season_key'] . ':tier:' . $tier;
        $cosmetic = 'arena_' . $row['season_key'] . '_tier_' . $tier;
        if (!sf_lo_claim_insert($db, $playerId, $claimKey, ['cosmetic' => $cosmetic])) {
            $db->rollBack(); return ['ok' => false, 'code' => 'claimed'];
        }
        sf_lo_unlock_cosmetic($db, $playerId, $cosmetic, $tier === 2 ? 'frame' : 'badge', $claimKey);
        sf_lo_event($db, $playerId, 'arena_claim', 'tier', $tier, (string) $row['season_key']);
        $db->commit();
        return ['ok' => true, 'code' => 'claimed', 'cosmetic' => $cosmetic];
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        return ['ok' => false, 'code' => 'error'];
    }
}

function sf_lo_profile_state(PDO $db, int $playerId, bool $ensure = true): array
{
    sf_lo_schema($db);
    if ($ensure && $playerId > 0) {
        $db->prepare('INSERT IGNORE INTO sf_liveops_profiles
            (player_id,showcase_json,planner_json,updated_at) VALUES (:p,\'[]\',\'{}\',:t)')
           ->execute([':p' => $playerId, ':t' => time()]);
    }
    $q = $db->prepare('SELECT * FROM sf_liveops_profiles WHERE player_id=:p');
    $q->execute([':p' => $playerId]);
    $row = $q->fetch(PDO::FETCH_ASSOC) ?: [];
    if ($row) {
        $row['showcase'] = sf_lo_json_array($row['showcase_json']);
        $row['planner'] = sf_lo_json_array($row['planner_json']);
    }
    return $row;
}

function sf_lo_profile_save(PDO $db, int $playerId, array $input): array
{
    sf_lo_schema($db);
    if (!sf_lo_feature_enabled($db, 'profiles') && !sf_lo_feature_enabled($db, 'wardrobe')) {
        return ['ok' => false, 'code' => 'disabled'];
    }
    $ownedRows = sf_lo_cosmetics($db, $playerId);
    $owned = [];
    foreach ($ownedRows as $row) $owned[(string) $row['cosmetic_key']] = (string) $row['cosmetic_kind'];
    $select = [];
    foreach (['frame' => 'frame_key', 'banner' => 'banner_key', 'title' => 'title_key'] as $kind => $field) {
        $key = trim((string) ($input[$field] ?? ''));
        if ($key !== '' && (($owned[$key] ?? '') !== $kind)) return ['ok' => false, 'code' => 'cosmetic'];
        $select[$field] = $key;
    }
    $showcase = $input['showcase'] ?? [];
    if (!is_array($showcase)) $showcase = [];
    $showcase = array_values(array_unique(array_filter(array_map('strval', $showcase), static fn($v) => isset($owned[$v]))));
    $showcase = array_slice($showcase, 0, 6);
    $planner = [];
    $total = 0;
    foreach (['str', 'dex', 'intel', 'wit', 'luck'] as $stat) {
        $value = max(0, min(1000000, (int) ($input['planner'][$stat] ?? 0)));
        $planner[$stat] = $value;
        $total += $value;
    }
    if ($total > 2500000) return ['ok' => false, 'code' => 'planner'];
    sf_lo_profile_state($db, $playerId, true);
    $db->prepare('UPDATE sf_liveops_profiles SET frame_key=:f,banner_key=:b,title_key=:title,
        showcase_json=:s,planner_json=:pl,updated_at=:t WHERE player_id=:p')
       ->execute([':f' => $select['frame_key'], ':b' => $select['banner_key'], ':title' => $select['title_key'],
           ':s' => json_encode($showcase), ':pl' => json_encode($planner), ':t' => time(), ':p' => $playerId]);
    sf_lo_event($db, $playerId, 'profile_save', '', 1, 'profile');
    return ['ok' => true, 'code' => 'saved'];
}

function sf_lo_public_profile(PDO $db, int $playerId): array
{
    $q = $db->prepare('SELECT ID,name,lvl,class,honor,guild,portrait,portrait_frame FROM players WHERE ID=:p LIMIT 1');
    $q->execute([':p' => $playerId]);
    $player = $q->fetch(PDO::FETCH_ASSOC);
    if (!$player) return [];
    $profile = sf_lo_profile_state($db, $playerId, false);
    $guild = '';
    if ((int) $player['guild'] > 0) {
        $g = $db->prepare('SELECT name FROM guilds WHERE ID=:g');
        $g->execute([':g' => (int) $player['guild']]);
        $guild = (string) ($g->fetchColumn() ?: '');
    }
    return ['player' => $player, 'guild_name' => $guild, 'profile' => $profile,
        'cosmetics' => sf_lo_cosmetics($db, $playerId)];
}

function sf_lo_returnee_state(PDO $db, array $player, bool $touch = true, ?int $now = null): array
{
    sf_lo_schema($db);
    $now = $now ?? time();
    $pid = (int) ($player['ID'] ?? 0);
    $profile = sf_lo_profile_state($db, $pid, true);
    $last = (int) ($profile['last_visit_at'] ?? 0);
    $q = $db->prepare('SELECT * FROM sf_liveops_returnee WHERE player_id=:p');
    $q->execute([':p' => $pid]);
    $journey = $q->fetch(PDO::FETCH_ASSOC) ?: [];
    $eligibleGap = $last > 0 && $now - $last >= 14 * 86400;
    $expired = !$journey || (int) ($journey['expires_at'] ?? 0) < $now;
    if ($touch && $eligibleGap && $expired && sf_lo_feature_enabled($db, 'returnee')) {
        $baseline = sf_lo_player_metrics($player);
        $db->prepare('INSERT INTO sf_liveops_returnee
            (player_id,started_at,expires_at,baseline_json,claimed_mask,updated_at)
            VALUES (:p,:s,:e,:b,0,:t)
            ON DUPLICATE KEY UPDATE started_at=VALUES(started_at),expires_at=VALUES(expires_at),
            baseline_json=VALUES(baseline_json),claimed_mask=0,updated_at=VALUES(updated_at)')
           ->execute([':p' => $pid, ':s' => $now, ':e' => $now + 14 * 86400,
               ':b' => json_encode($baseline), ':t' => $now]);
        $q->execute([':p' => $pid]);
        $journey = $q->fetch(PDO::FETCH_ASSOC) ?: [];
    }
    if ($touch) {
        $db->prepare('UPDATE sf_liveops_profiles SET last_visit_at=:n,updated_at=:n2 WHERE player_id=:p')
           ->execute([':n' => $now, ':n2' => $now, ':p' => $pid]);
    }
    if ($journey) $journey['baseline'] = sf_lo_json_array($journey['baseline_json']);
    return $journey;
}

function sf_lo_returnee_claim(PDO $db, int $playerId, int $step, ?int $now = null): array
{
    sf_lo_schema($db);
    if (!sf_lo_feature_enabled($db, 'returnee')) return ['ok' => false, 'code' => 'disabled'];
    if ($step < 0 || $step > 2) return ['ok' => false, 'code' => 'step'];
    $now = $now ?? time();
    try {
        $db->beginTransaction();
        $q = $db->prepare('SELECT * FROM sf_liveops_returnee WHERE player_id=:p FOR UPDATE');
        $q->execute([':p' => $playerId]);
        $state = $q->fetch(PDO::FETCH_ASSOC);
        if (!$state || (int) $state['expires_at'] <= $now) { $db->rollBack(); return ['ok' => false, 'code' => 'journey']; }
        $mask = (int) $state['claimed_mask'];
        $bit = 1 << $step;
        if (($mask & $bit) !== 0) { $db->rollBack(); return ['ok' => false, 'code' => 'claimed']; }
        if ($step > 0 && (($mask & (1 << ($step - 1))) === 0)) { $db->rollBack(); return ['ok' => false, 'code' => 'order']; }
        $player = sf_lo_load_player($db, $playerId, true);
        $base = sf_lo_json_array($state['baseline_json']);
        if ($step === 1 && (int) $player['questsdone'] - (int) ($base['questsdone'] ?? 0) < 3) {
            $db->rollBack(); return ['ok' => false, 'code' => 'progress'];
        }
        if ($step === 2 && (int) $player['fightswon'] - (int) ($base['fightswon'] ?? 0) < 5) {
            $db->rollBack(); return ['ok' => false, 'code' => 'progress'];
        }
        $claimKey = 'returnee:' . $state['started_at'] . ':' . $step;
        $cosmetic = 'returnee_' . $state['started_at'] . '_step_' . $step;
        if (!sf_lo_claim_insert($db, $playerId, $claimKey, ['cosmetic' => $cosmetic])) {
            $db->rollBack(); return ['ok' => false, 'code' => 'claimed'];
        }
        sf_lo_unlock_cosmetic($db, $playerId, $cosmetic, $step === 2 ? 'banner' : 'badge', $claimKey);
        $db->prepare('UPDATE sf_liveops_returnee SET claimed_mask=:m,updated_at=:t WHERE player_id=:p')
           ->execute([':m' => $mask | $bit, ':t' => $now, ':p' => $playerId]);
        sf_lo_event($db, $playerId, 'returnee_claim', 'step', $step, (string) $state['started_at']);
        $db->commit();
        return ['ok' => true, 'code' => 'claimed', 'cosmetic' => $cosmetic];
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        return ['ok' => false, 'code' => 'error'];
    }
}

function sf_lo_mentor_code(int $playerId): string
{
    $id = strtoupper(base_convert((string) max(1, $playerId), 10, 36));
    $sig = strtoupper(substr(hash_hmac('sha256', 'mentor|' . $playerId, (string) ($GLOBALS['passSalt'] ?? '')), 0, 6));
    return $id . '-' . $sig;
}

function sf_lo_mentor_id_from_code(string $code): int
{
    $code = strtoupper(trim($code));
    if (!preg_match('/^([0-9A-Z]{1,8})-([0-9A-F]{6})$/', $code, $m)) return 0;
    $id = (int) base_convert($m[1], 36, 10);
    return $id > 0 && hash_equals(sf_lo_mentor_code($id), $code) ? $id : 0;
}

function sf_lo_mentorship_join(PDO $db, int $menteeId, string $code, ?int $now = null): array
{
    sf_lo_schema($db);
    if (!sf_lo_feature_enabled($db, 'mentorship')) return ['ok' => false, 'code' => 'disabled'];
    $mentorId = sf_lo_mentor_id_from_code($code);
    if ($mentorId <= 0 || $mentorId === $menteeId) return ['ok' => false, 'code' => 'code'];
    $now = $now ?? time();
    try {
        $db->beginTransaction();
        $q = $db->prepare('SELECT ID,lvl FROM players WHERE ID IN (:a,:b) ORDER BY ID FOR UPDATE');
        $q->execute([':a' => $mentorId, ':b' => $menteeId]);
        $rows = $q->fetchAll(PDO::FETCH_KEY_PAIR);
        if (!isset($rows[$mentorId], $rows[$menteeId])) { $db->rollBack(); return ['ok' => false, 'code' => 'player']; }
        if ((int) $rows[$mentorId] < 200 || (int) $rows[$menteeId] > 50) { $db->rollBack(); return ['ok' => false, 'code' => 'level']; }
        $count = $db->prepare("SELECT COUNT(*) FROM sf_liveops_mentors WHERE mentor_id=:m AND status='active'");
        $count->execute([':m' => $mentorId]);
        if ((int) $count->fetchColumn() >= 5) { $db->rollBack(); return ['ok' => false, 'code' => 'full']; }
        $ins = $db->prepare("INSERT IGNORE INTO sf_liveops_mentors (mentor_id,mentee_id,status,created_at) VALUES (:m,:e,'active',:t)");
        $ins->execute([':m' => $mentorId, ':e' => $menteeId, ':t' => $now]);
        if ($ins->rowCount() !== 1) { $db->rollBack(); return ['ok' => false, 'code' => 'existing']; }
        sf_lo_event($db, $menteeId, 'mentorship_join', '', 1, (string) $mentorId);
        $db->commit();
        return ['ok' => true, 'code' => 'joined', 'mentor_id' => $mentorId];
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        return ['ok' => false, 'code' => 'error'];
    }
}

function sf_lo_mentorship_state(PDO $db, int $playerId): array
{
    $q = $db->prepare('SELECT m.*,mentor.name mentor_name,mentor.lvl mentor_level,mentee.name mentee_name,mentee.lvl mentee_level
        FROM sf_liveops_mentors m INNER JOIN players mentor ON mentor.ID=m.mentor_id INNER JOIN players mentee ON mentee.ID=m.mentee_id
        WHERE m.mentor_id=:p OR m.mentee_id=:p2 ORDER BY m.created_at DESC');
    $q->execute([':p' => $playerId, ':p2' => $playerId]);
    return $q->fetchAll(PDO::FETCH_ASSOC) ?: [];
}

function sf_lo_mentorship_complete(PDO $db, int $menteeId, ?int $now = null): array
{
    sf_lo_schema($db);
    if (!sf_lo_feature_enabled($db, 'mentorship')) return ['ok' => false, 'code' => 'disabled'];
    $now = $now ?? time();
    try {
        $db->beginTransaction();
        $q = $db->prepare("SELECT * FROM sf_liveops_mentors WHERE mentee_id=:p AND status='active' FOR UPDATE");
        $q->execute([':p' => $menteeId]);
        $state = $q->fetch(PDO::FETCH_ASSOC);
        if (!$state) { $db->rollBack(); return ['ok' => false, 'code' => 'state']; }
        $mentee = sf_lo_load_player($db, $menteeId, true);
        if ((int) ($mentee['lvl'] ?? 0) < 100) { $db->rollBack(); return ['ok' => false, 'code' => 'level']; }
        $mentorId = (int) $state['mentor_id'];
        $db->prepare("UPDATE sf_liveops_mentors SET status='completed',completed_at=:t WHERE mentee_id=:p")
           ->execute([':t' => $now, ':p' => $menteeId]);
        $context = $mentorId . ':' . $menteeId;
        sf_lo_unlock_cosmetic($db, $mentorId, 'mentor_star_' . $menteeId, 'title', $context);
        sf_lo_unlock_cosmetic($db, $menteeId, 'mentee_star_' . $mentorId, 'title', $context);
        sf_lo_event($db, $menteeId, 'mentorship_complete', '', 1, $context);
        $db->commit();
        return ['ok' => true, 'code' => 'completed'];
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        return ['ok' => false, 'code' => 'error'];
    }
}

function sf_lo_pass_state(PDO $db, int $playerId, bool $ensure = true, ?int $now = null): array
{
    sf_lo_schema($db);
    $season = sf_lo_season_info($now);
    if ($ensure) {
        $db->prepare('INSERT IGNORE INTO sf_liveops_pass (season_key,player_id,updated_at) VALUES (:s,:p,:t)')
           ->execute([':s' => $season['key'], ':p' => $playerId, ':t' => $now ?? time()]);
    }
    $q = $db->prepare('SELECT * FROM sf_liveops_pass WHERE season_key=:s AND player_id=:p');
    $q->execute([':s' => $season['key'], ':p' => $playerId]);
    $row = $q->fetch(PDO::FETCH_ASSOC) ?: [];
    $row['season'] = $season;
    return $row;
}

function sf_lo_pass_claim(PDO $db, int $playerId, int $tier, bool $support, ?int $now = null): array
{
    sf_lo_schema($db);
    if (!sf_lo_feature_enabled($db, 'event_pass')) return ['ok' => false, 'code' => 'disabled'];
    $cfg = sf_lo_config()['event_pass'];
    if (!isset($cfg['tiers'][$tier])) return ['ok' => false, 'code' => 'tier'];
    $now = $now ?? time();
    $state = sf_lo_pass_state($db, $playerId, true, $now);
    if ((int) $state['pass_xp'] < (int) $cfg['tiers'][$tier]) return ['ok' => false, 'code' => 'xp'];
    if ($support && (int) $state['supporter'] !== 1) return ['ok' => false, 'code' => 'supporter'];
    $maskField = $support ? 'support_claim_mask' : 'free_claim_mask';
    $bit = 1 << $tier;
    if (((int) $state[$maskField] & $bit) !== 0) return ['ok' => false, 'code' => 'claimed'];
    $cosmetic = (string) ($support ? $cfg['support_cosmetics'][$tier] : $cfg['free_cosmetics'][$tier]);
    $claimKey = 'pass:' . $state['season_key'] . ':' . ($support ? 'support' : 'free') . ':' . $tier;
    try {
        $db->beginTransaction();
        $q = $db->prepare('SELECT * FROM sf_liveops_pass WHERE season_key=:s AND player_id=:p FOR UPDATE');
        $q->execute([':s' => $state['season_key'], ':p' => $playerId]);
        $locked = $q->fetch(PDO::FETCH_ASSOC);
        if (!$locked || (int) $locked['pass_xp'] < (int) $cfg['tiers'][$tier]
            || ($support && (int) $locked['supporter'] !== 1) || (((int) $locked[$maskField] & $bit) !== 0)) {
            $db->rollBack(); return ['ok' => false, 'code' => 'state'];
        }
        if (!sf_lo_claim_insert($db, $playerId, $claimKey, ['cosmetic' => $cosmetic])) {
            $db->rollBack(); return ['ok' => false, 'code' => 'claimed'];
        }
        sf_lo_unlock_cosmetic($db, $playerId, $cosmetic, $tier >= 3 ? 'banner' : 'badge', $claimKey);
        $db->prepare('UPDATE sf_liveops_pass SET ' . $maskField . '=' . $maskField . '|:bit,updated_at=:t
            WHERE season_key=:s AND player_id=:p')->execute([
                ':bit' => $bit, ':t' => $now, ':s' => $state['season_key'], ':p' => $playerId,
            ]);
        sf_lo_event($db, $playerId, 'pass_claim', $support ? 'support' : 'free', $tier, (string) $state['season_key']);
        $db->commit();
        return ['ok' => true, 'code' => 'claimed', 'cosmetic' => $cosmetic];
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        return ['ok' => false, 'code' => 'error'];
    }
}

function sf_lo_pass_set_supporter(PDO $db, int $playerId, bool $enabled, ?int $now = null): bool
{
    $state = sf_lo_pass_state($db, $playerId, true, $now);
    $q = $db->prepare('UPDATE sf_liveops_pass SET supporter=:v,updated_at=:t WHERE season_key=:s AND player_id=:p');
    $q->execute([':v' => $enabled ? 1 : 0, ':t' => $now ?? time(), ':s' => $state['season_key'], ':p' => $playerId]);
    return $q->rowCount() <= 1;
}

function sf_lo_tower_state(PDO $db, int $playerId, bool $ensure = true, ?int $now = null, bool $forUpdate = false): array
{
    sf_lo_schema($db);
    $season = sf_lo_season_info($now);
    if ($ensure) {
        $db->prepare('INSERT IGNORE INTO sf_liveops_tower (season_key,player_id,attempt_day,updated_at)
            VALUES (:s,:p,:d,:t)')->execute([':s' => $season['key'], ':p' => $playerId,
                ':d' => sf_lo_day_key($now), ':t' => $now ?? time()]);
    }
    $q = $db->prepare('SELECT * FROM sf_liveops_tower WHERE season_key=:s AND player_id=:p' . ($forUpdate ? ' FOR UPDATE' : ''));
    $q->execute([':s' => $season['key'], ':p' => $playerId]);
    return $q->fetch(PDO::FETCH_ASSOC) ?: [];
}

function sf_lo_tower_fight(PDO $db, int $playerId, ?int $now = null): array
{
    sf_lo_schema($db);
    if (!sf_lo_feature_enabled($db, 'endless_tower')) return ['ok' => false, 'code' => 'disabled'];
    $now = $now ?? time();
    sf_lo_tower_state($db, $playerId, true, $now);
    try {
        $db->beginTransaction();
        $state = sf_lo_tower_state($db, $playerId, true, $now, true);
        $player = sf_lo_load_player($db, $playerId, true);
        $day = sf_lo_day_key($now);
        $attempts = (int) $state['attempts_today'];
        if ((int) $state['attempt_day'] !== $day) $attempts = 0;
        $limit = max(1, (int) sf_lo_config()['tower']['daily_attempts']);
        if ($attempts >= $limit) { $db->rollBack(); return ['ok' => false, 'code' => 'attempts']; }
        $floor = max(1, (int) $state['floor_no']);
        $maxFloor = max(1, (int) sf_lo_config()['tower']['max_floor']);
        if ($floor > $maxFloor) { $db->rollBack(); return ['ok' => false, 'code' => 'complete']; }
        $attemptNo = $attempts + 1;
        $seed = hexdec(substr(hash('sha256', $state['season_key'] . '|' . $playerId . '|' . $floor . '|' . $day . '|' . $attemptNo), 0, 8));
        $factor = 800 + ($seed % 401);
        $attack = intdiv(sf_lo_player_power($player) * $factor, 1000);
        $difficulty = ($floor * $floor * 15000) + ($floor * 50000);
        $won = $attack >= $difficulty;
        $next = $won ? min($maxFloor + 1, $floor + 1) : $floor;
        $best = max((int) $state['best_floor'], $won ? $floor : 0);
        $db->prepare('UPDATE sf_liveops_tower SET floor_no=:f,best_floor=:b,attempt_day=:d,
            attempts_today=:a,updated_at=:t WHERE season_key=:s AND player_id=:p')
           ->execute([':f' => $next, ':b' => $best, ':d' => $day, ':a' => $attemptNo,
               ':t' => $now, ':s' => $state['season_key'], ':p' => $playerId]);
        if ($won) sf_lo_pass_add_xp_locked($db, $playerId, 5, $now);
        sf_lo_event($db, $playerId, $won ? 'tower_win' : 'tower_loss', 'floor', $floor, (string) $state['season_key']);
        $db->commit();
        return ['ok' => true, 'code' => $won ? 'won' : 'lost', 'floor' => $floor,
            'attack' => $attack, 'difficulty' => $difficulty, 'attempts_left' => $limit - $attemptNo,
            'pass_xp' => $won ? 5 : 0];
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        return ['ok' => false, 'code' => 'error'];
    }
}

function sf_lo_tower_claim(PDO $db, int $playerId, int $floor, ?int $now = null): array
{
    if (!sf_lo_feature_enabled($db, 'endless_tower')) return ['ok' => false, 'code' => 'disabled'];
    $milestones = [10, 25, 50, 100, 250];
    if (!in_array($floor, $milestones, true)) return ['ok' => false, 'code' => 'floor'];
    $state = sf_lo_tower_state($db, $playerId, true, $now);
    if ((int) $state['best_floor'] < $floor) return ['ok' => false, 'code' => 'progress'];
    $claimKey = 'tower:' . $state['season_key'] . ':' . $floor;
    $cosmetic = 'tower_' . $state['season_key'] . '_floor_' . $floor;
    try {
        $db->beginTransaction();
        if (!sf_lo_claim_insert($db, $playerId, $claimKey, ['cosmetic' => $cosmetic])) {
            $db->rollBack(); return ['ok' => false, 'code' => 'claimed'];
        }
        sf_lo_unlock_cosmetic($db, $playerId, $cosmetic, $floor >= 100 ? 'frame' : 'badge', $claimKey);
        sf_lo_event($db, $playerId, 'tower_claim', 'floor', $floor, (string) $state['season_key']);
        $db->commit();
        return ['ok' => true, 'code' => 'claimed', 'cosmetic' => $cosmetic];
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        return ['ok' => false, 'code' => 'error'];
    }
}

function sf_lo_tower_board(PDO $db, int $seasonKey, int $limit = 30): array
{
    $limit = max(1, min(100, $limit));
    $q = $db->prepare('SELECT p.ID,p.name,p.lvl,t.best_floor FROM sf_liveops_tower t
        INNER JOIN players p ON p.ID=t.player_id WHERE t.season_key=:s ORDER BY t.best_floor DESC,p.ID LIMIT ' . $limit);
    $q->execute([':s' => $seasonKey]);
    return $q->fetchAll(PDO::FETCH_ASSOC) ?: [];
}

function sf_lo_community_state(PDO $db, ?int $now = null): array
{
    sf_lo_schema($db);
    $season = sf_lo_season_info($now);
    $q = $db->prepare("SELECT COALESCE(SUM(CASE event_type
        WHEN 'weekly_claim' THEN 20 WHEN 'world_boss_attack' THEN 2 WHEN 'guild_contribute' THEN 5
        WHEN 'tower_win' THEN 3 WHEN 'survey_vote' THEN 1 WHEN 'mentorship_complete' THEN 25 ELSE 0 END),0)
        FROM sf_liveops_events WHERE created_at>=:s AND created_at<:e");
    $q->execute([':s' => $season['start'], ':e' => $season['end']]);
    return ['season' => $season, 'points' => (int) $q->fetchColumn(),
        'target' => (int) sf_lo_config()['community_goal']['target_points']];
}

function sf_lo_community_claim(PDO $db, int $playerId, ?int $now = null): array
{
    sf_lo_schema($db);
    if (!sf_lo_feature_enabled($db, 'community_goals')) return ['ok' => false, 'code' => 'disabled'];
    $state = sf_lo_community_state($db, $now);
    if ($state['points'] < $state['target']) return ['ok' => false, 'code' => 'progress'];
    $q = $db->prepare('SELECT COUNT(*) FROM sf_liveops_events WHERE player_id=:p AND created_at>=:s AND created_at<:e');
    $q->execute([':p' => $playerId, ':s' => $state['season']['start'], ':e' => $state['season']['end']]);
    if ((int) $q->fetchColumn() <= 0) return ['ok' => false, 'code' => 'participation'];
    $claimKey = 'community:' . $state['season']['key'];
    $cosmetic = 'community_' . $state['season']['key'];
    try {
        $db->beginTransaction();
        if (!sf_lo_claim_insert($db, $playerId, $claimKey, ['cosmetic' => $cosmetic])) {
            $db->rollBack(); return ['ok' => false, 'code' => 'claimed'];
        }
        sf_lo_unlock_cosmetic($db, $playerId, $cosmetic, 'banner', $claimKey);
        sf_lo_event($db, $playerId, 'community_claim', '', 1, (string) $state['season']['key']);
        $db->commit();
        return ['ok' => true, 'code' => 'claimed', 'cosmetic' => $cosmetic];
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        return ['ok' => false, 'code' => 'error'];
    }
}

function sf_lo_god_war(PDO $db, int $playerId): array
{
    if (!sf_lo_feature_enabled($db, 'god_war')) return [];
    try {
        require_once __DIR__ . '/godmayhem.php';
        if (!function_exists('gm_season_info') || !function_exists('gm_season_leaderboard')) return [];
        $season = gm_season_info();
        return ['season' => $season, 'leaderboard' => gm_season_leaderboard($db, $season['key']),
            'state' => gm_state($db, $playerId), 'progress' => gm_system_progress($db, $playerId)];
    } catch (Throwable $e) {
        return [];
    }
}

}
