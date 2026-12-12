<?php

declare(strict_types=1);

require_once __DIR__ . '/anticheat.php';

const SF_EI_SCHEMA_VERSION = 1;

function sf_ei_max_mushroom_wager(): int
{
    return max(1, (int) ($GLOBALS['mushroomGambleMaxWager'] ?? 10));
}

function sf_ei_daily_mushroom_win_cap(): int
{
    return max(sf_ei_max_mushroom_wager(), (int) ($GLOBALS['mushroomGambleDailyGrossWinCap'] ?? 100));
}

/** @return array{allowed:bool,code:string,remaining_win:int} */
function sf_ei_mushroom_gamble_policy(int $wager, int $available, int $wonToday, int $maxWager, int $dailyWinCap): array
{
    $remaining = max(0, $dailyWinCap - max(0, $wonToday));
    if ($wager <= 0 || $wager > $available) {
        return ['allowed' => false, 'code' => 'insufficient', 'remaining_win' => $remaining];
    }
    if ($wager > $maxWager) {
        return ['allowed' => false, 'code' => 'wager_cap', 'remaining_win' => $remaining];
    }
    if ($wager > $remaining) {
        return ['allowed' => false, 'code' => 'daily_win_cap', 'remaining_win' => $remaining];
    }
    return ['allowed' => true, 'code' => 'ok', 'remaining_win' => $remaining];
}

/**
 * Replays only server-authored mushroom ledger rows. Positive sources other than
 * the affected gamble endpoint are deliberately ignored; negative deltas consume
 * suspect value first, so purchases and rewards can never be classified as gain.
 *
 * @param iterable<array{id?:int,act?:string,delta_value?:int|string}> $rows
 * @return array{recoverable:int,gross_excess:int,consumed_excess:int,offending_wins:int,first_offending_ledger_id:int,last_ledger_id:int}
 */
function sf_ei_replay_mushroom_ledger(iterable $rows, int $maxWager): array
{
    $recoverable = 0;
    $grossExcess = 0;
    $consumedExcess = 0;
    $offendingWins = 0;
    $firstOffending = 0;
    $lastLedgerId = 0;

    foreach ($rows as $row) {
        $ledgerId = max(0, (int) ($row['id'] ?? 0));
        $lastLedgerId = max($lastLedgerId, $ledgerId);
        $delta = (int) ($row['delta_value'] ?? 0);
        $act = strtolower((string) ($row['act'] ?? ''));

        if ($act === 'playergamblecoins' && $delta > $maxWager) {
            $excess = $delta - $maxWager;
            $recoverable += $excess;
            $grossExcess += $excess;
            $offendingWins++;
            if ($firstOffending === 0) $firstOffending = $ledgerId;
            continue;
        }

        if ($delta < 0 && $recoverable > 0) {
            $consumed = min($recoverable, abs($delta));
            $recoverable -= $consumed;
            $consumedExcess += $consumed;
        }
    }

    return [
        'recoverable' => $recoverable,
        'gross_excess' => $grossExcess,
        'consumed_excess' => $consumedExcess,
        'offending_wins' => $offendingWins,
        'first_offending_ledger_id' => $firstOffending,
        'last_ledger_id' => $lastLedgerId,
    ];
}

function sf_ei_ensure_schema(PDO $db): bool
{
    static $ready = null;
    if (!$ready instanceof WeakMap) $ready = new WeakMap();
    if ($ready->offsetExists($db)) return $ready[$db];

    try {
        $version = (int)$db->query('SELECT schema_version FROM sf_economy_integrity_meta WHERE id=1 LIMIT 1')->fetchColumn();
        if ($version >= SF_EI_SCHEMA_VERSION) {
            $ready[$db] = true;
            return true;
        }
    } catch (Throwable $e) { }

    try {
        $db->exec("CREATE TABLE IF NOT EXISTS sf_economy_integrity_meta (
            id TINYINT UNSIGNED NOT NULL PRIMARY KEY,
            schema_version INT UNSIGNED NOT NULL,
            installed_at INT UNSIGNED NOT NULL,
            updated_at INT UNSIGNED NOT NULL
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        $db->exec("CREATE TABLE IF NOT EXISTS sf_economy_gamble_daily (
            player_id INT NOT NULL,
            day_date DATE NOT NULL,
            bets INT UNSIGNED NOT NULL DEFAULT 0,
            won_mush BIGINT UNSIGNED NOT NULL DEFAULT 0,
            lost_mush BIGINT UNSIGNED NOT NULL DEFAULT 0,
            updated_at INT UNSIGNED NOT NULL,
            PRIMARY KEY (player_id, day_date),
            INDEX idx_ei_gamble_day (day_date)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

        $db->exec("CREATE TABLE IF NOT EXISTS sf_economy_integrity_state (
            player_id INT NOT NULL PRIMARY KEY,
            last_ledger_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
            corrected_total BIGINT UNSIGNED NOT NULL DEFAULT 0,
            unrecovered_total BIGINT UNSIGNED NOT NULL DEFAULT 0,
            observed_excess_total BIGINT UNSIGNED NOT NULL DEFAULT 0,
            last_scan_at INT UNSIGNED NOT NULL DEFAULT 0,
            INDEX idx_ei_state_scan (last_scan_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

        $db->exec("CREATE TABLE IF NOT EXISTS sf_economy_integrity_corrections (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
            player_id INT NOT NULL,
            corrected_mush BIGINT UNSIGNED NOT NULL DEFAULT 0,
            before_mush BIGINT UNSIGNED NOT NULL DEFAULT 0,
            after_mush BIGINT UNSIGNED NOT NULL DEFAULT 0,
            unrecovered_mush BIGINT UNSIGNED NOT NULL DEFAULT 0,
            gross_excess_mush BIGINT UNSIGNED NOT NULL DEFAULT 0,
            consumed_excess_mush BIGINT UNSIGNED NOT NULL DEFAULT 0,
            offending_wins INT UNSIGNED NOT NULL DEFAULT 0,
            first_offending_ledger_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
            source_last_ledger_id BIGINT UNSIGNED NOT NULL,
            evidence_json TEXT NULL,
            created_at INT UNSIGNED NOT NULL,
            UNIQUE KEY uq_ei_correction_source (player_id, source_last_ledger_id),
            INDEX idx_ei_correction_time (created_at),
            INDEX idx_ei_correction_player (player_id, created_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

        $db->exec("CREATE TABLE IF NOT EXISTS sf_economy_integrity_runs (
            id TINYINT UNSIGNED NOT NULL PRIMARY KEY,
            last_claimed_at INT UNSIGNED NOT NULL DEFAULT 0,
            last_completed_at INT UNSIGNED NOT NULL DEFAULT 0,
            last_status VARCHAR(24) NOT NULL DEFAULT 'never',
            last_error VARCHAR(500) NOT NULL DEFAULT '',
            last_candidates INT UNSIGNED NOT NULL DEFAULT 0,
            last_corrected_players INT UNSIGNED NOT NULL DEFAULT 0,
            last_corrected_mush BIGINT UNSIGNED NOT NULL DEFAULT 0
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        $db->exec("INSERT IGNORE INTO sf_economy_integrity_runs(id) VALUES(1)");
        $now = sf_ac_now();
        $st = $db->prepare('INSERT INTO sf_economy_integrity_meta(id,schema_version,installed_at,updated_at)
            VALUES(1,:version,:now,:now2) ON DUPLICATE KEY UPDATE schema_version=VALUES(schema_version),updated_at=VALUES(updated_at)');
        $st->execute([':version'=>SF_EI_SCHEMA_VERSION, ':now'=>$now, ':now2'=>$now]);

        $ready[$db] = true;
        return true;
    } catch (Throwable $e) {
        error_log('[economy-integrity] schema unavailable: ' . $e->getMessage());
        $ready[$db] = false;
        return false;
    }
}

/** @return array{ok:bool,code:string,message:string,delta:int,wager:int,won_today:int,daily_cap:int} */
function sf_ei_play_mushroom_gamble(PDO $db, int $playerId, int $wager): array
{
    $maxWager = sf_ei_max_mushroom_wager();
    $dailyCap = sf_ei_daily_mushroom_win_cap();
    $ownsTransaction = !$db->inTransaction();

    if (!sf_ei_ensure_schema($db)) {
        return ['ok'=>false,'code'=>'unavailable','message'=>'&Error:gamble temporarily unavailable','delta'=>0,'wager'=>$wager,'won_today'=>0,'daily_cap'=>$dailyCap];
    }

    try {
        if ($ownsTransaction) $db->beginTransaction();

        $st = $db->prepare('SELECT mush FROM players WHERE ID=:p FOR UPDATE');
        $st->execute([':p' => $playerId]);
        $availableRaw = $st->fetchColumn();
        if ($availableRaw === false) throw new RuntimeException('player not found');
        $available = max(0, (int) $availableRaw);

        $now = sf_ac_now();
        $st = $db->prepare("INSERT INTO sf_economy_gamble_daily(player_id,day_date,bets,won_mush,lost_mush,updated_at)
            VALUES(:p,CURDATE(),0,0,0,:n) ON DUPLICATE KEY UPDATE updated_at=updated_at");
        $st->execute([':p'=>$playerId, ':n'=>$now]);
        $st = $db->prepare('SELECT won_mush FROM sf_economy_gamble_daily WHERE player_id=:p AND day_date=CURDATE() FOR UPDATE');
        $st->execute([':p'=>$playerId]);
        $wonToday = max(0, (int) $st->fetchColumn());

        $policy = sf_ei_mushroom_gamble_policy($wager, $available, $wonToday, $maxWager, $dailyCap);
        if (!$policy['allowed']) {
            if ($ownsTransaction && $db->inTransaction()) $db->rollBack();
            $message = match ($policy['code']) {
                'wager_cap' => '&Error:maximum mushroom wager is ' . $maxWager,
                'daily_win_cap' => '&Error:daily mushroom gambling win limit reached',
                default => '&Error:need more coins',
            };
            return ['ok'=>false,'code'=>$policy['code'],'message'=>$message,'delta'=>0,'wager'=>$wager,'won_today'=>$wonToday,'daily_cap'=>$dailyCap];
        }

        $won = random_int(1, 3) === 3;
        $delta = $won ? $wager : -$wager;
        $st = $db->prepare('UPDATE players SET mush=mush+:delta WHERE ID=:p AND mush>=:wager');
        $st->execute([':delta'=>$delta, ':p'=>$playerId, ':wager'=>$wager]);
        if ($st->rowCount() !== 1) throw new RuntimeException('concurrent mushroom balance change');

        $st = $db->prepare("UPDATE sf_economy_gamble_daily
            SET bets=bets+1,won_mush=won_mush+:won,lost_mush=lost_mush+:lost,updated_at=:n
            WHERE player_id=:p AND day_date=CURDATE()");
        $st->execute([
            ':won'=>$won ? $wager : 0,
            ':lost'=>$won ? 0 : $wager,
            ':n'=>$now,
            ':p'=>$playerId,
        ]);

        if ($ownsTransaction) $db->commit();
        return ['ok'=>true,'code'=>'ok','message'=>'','delta'=>$delta,'wager'=>$wager,'won_today'=>$wonToday + ($won ? $wager : 0),'daily_cap'=>$dailyCap];
    } catch (Throwable $e) {
        if ($ownsTransaction && $db->inTransaction()) $db->rollBack();
        error_log('[economy-integrity] mushroom gamble failed: ' . $e->getMessage());
        return ['ok'=>false,'code'=>'failed','message'=>'&Error:gamble temporarily unavailable','delta'=>0,'wager'=>$wager,'won_today'=>0,'daily_cap'=>$dailyCap];
    }
}

/** @return array{candidate:bool,corrected:int,unrecovered:int,gross_excess:int,offending_wins:int,player_id:int} */
function sf_ei_reconcile_player(PDO $db, int $playerId): array
{
    $empty = ['candidate'=>false,'corrected'=>0,'unrecovered'=>0,'gross_excess'=>0,'offending_wins'=>0,'player_id'=>$playerId];
    if ($playerId <= 0 || !sf_ei_ensure_schema($db) || !sf_ac_ensure_schema($db)) return $empty;
    if ($db->inTransaction()) return $empty;

    $lockName = 'sfac:p:' . $playerId;
    $lockHeld = false;
    $ownsTransaction = true;
    try {
        $st = $db->prepare('SELECT GET_LOCK(:k,0)');
        $st->execute([':k'=>$lockName]);
        $lockHeld = (int) $st->fetchColumn() === 1;
        if (!$lockHeld) return $empty;
        if ($ownsTransaction) $db->beginTransaction();

        $db->prepare('INSERT IGNORE INTO sf_economy_integrity_state(player_id) VALUES(:p)')->execute([':p'=>$playerId]);
        $st = $db->prepare('SELECT last_ledger_id FROM sf_economy_integrity_state WHERE player_id=:p FOR UPDATE');
        $st->execute([':p'=>$playerId]);
        $lastProcessed = max(0, (int) $st->fetchColumn());

        $st = $db->prepare("SELECT COALESCE(MAX(id),0) FROM sf_anticheat_ledger WHERE player_id=:p AND field_name='mush'");
        $st->execute([':p'=>$playerId]);
        $highWater = max(0, (int) $st->fetchColumn());
        if ($highWater <= $lastProcessed) {
            if ($ownsTransaction) $db->commit();
            return $empty;
        }

        $st = $db->prepare("SELECT id,act,delta_value FROM sf_anticheat_ledger
            WHERE player_id=:p AND field_name='mush' AND id>:last_id AND id<=:high_id ORDER BY id");
        $st->execute([':p'=>$playerId, ':last_id'=>$lastProcessed, ':high_id'=>$highWater]);
        $replay = sf_ei_replay_mushroom_ledger($st->fetchAll(PDO::FETCH_ASSOC) ?: [], sf_ei_max_mushroom_wager());

        $st = $db->prepare('SELECT mush FROM players WHERE ID=:p FOR UPDATE');
        $st->execute([':p'=>$playerId]);
        $beforeRaw = $st->fetchColumn();
        if ($beforeRaw === false) throw new RuntimeException('player not found during reconciliation');
        $before = max(0, (int) $beforeRaw);
        $corrected = min($before, (int) $replay['recoverable']);
        $after = $before - $corrected;
        $unrecovered = max(0, (int) $replay['recoverable'] - $corrected);

        if ($corrected > 0) {
            $st = $db->prepare('UPDATE players SET mush=mush-:amount WHERE ID=:p AND mush>=:amount');
            $st->execute([':amount'=>$corrected, ':p'=>$playerId]);
            if ($st->rowCount() !== 1) throw new RuntimeException('mushroom correction lost its row lock');
        }

        if ((int) $replay['offending_wins'] > 0) {
            $evidence = [
                'policy_max_wager'=>sf_ei_max_mushroom_wager(),
                'gross_excess'=>(int)$replay['gross_excess'],
                'consumed_excess'=>(int)$replay['consumed_excess'],
                'corrected'=>$corrected,
                'unrecovered'=>$unrecovered,
                'before_mush'=>$before,
                'after_mush'=>$after,
                'first_offending_ledger_id'=>(int)$replay['first_offending_ledger_id'],
                'source_last_ledger_id'=>$highWater,
                'offending_wins'=>(int)$replay['offending_wins'],
            ];
            $st = $db->prepare("INSERT INTO sf_economy_integrity_corrections
                (player_id,corrected_mush,before_mush,after_mush,unrecovered_mush,gross_excess_mush,consumed_excess_mush,offending_wins,first_offending_ledger_id,source_last_ledger_id,evidence_json,created_at)
                VALUES(:p,:corrected,:before,:after,:unrecovered,:gross,:consumed,:wins,:first_id,:last_id,:evidence,:n)
                ON DUPLICATE KEY UPDATE source_last_ledger_id=source_last_ledger_id");
            $st->execute([
                ':p'=>$playerId, ':corrected'=>$corrected, ':before'=>$before, ':after'=>$after,
                ':unrecovered'=>$unrecovered, ':gross'=>(int)$replay['gross_excess'],
                ':consumed'=>(int)$replay['consumed_excess'], ':wins'=>(int)$replay['offending_wins'],
                ':first_id'=>(int)$replay['first_offending_ledger_id'], ':last_id'=>$highWater,
                ':evidence'=>sf_ac_json($evidence), ':n'=>sf_ac_now(),
            ]);
        }

        $st = $db->prepare("UPDATE sf_economy_integrity_state SET
            last_ledger_id=:last_id,corrected_total=corrected_total+:corrected,
            unrecovered_total=unrecovered_total+:unrecovered,
            observed_excess_total=observed_excess_total+:gross,last_scan_at=:n WHERE player_id=:p");
        $st->execute([
            ':last_id'=>$highWater, ':corrected'=>$corrected, ':unrecovered'=>$unrecovered,
            ':gross'=>(int)$replay['gross_excess'], ':n'=>sf_ac_now(), ':p'=>$playerId,
        ]);
        if ($ownsTransaction) $db->commit();

        if ($lockHeld) {
            $st = $db->prepare('SELECT RELEASE_LOCK(:k)');
            $st->execute([':k'=>$lockName]);
            $lockHeld = false;
        }

        if ((int) $replay['offending_wins'] > 0) {
            $rule = $corrected > 0 ? 'gamble_mushroom_inflation_remediated' : 'gamble_mushroom_inflation_detected';
            $severity = $corrected > 0 ? 'critical' : 'high';
            sf_ac_raise($db, $playerId, $rule, $severity, $corrected > 0 ? 100 : 60,
                $corrected > 0
                    ? 'Ledger-proven excess mushroom gambling winnings were removed automatically.'
                    : 'Ledger-proven excess mushroom gambling winnings were detected; no suspect balance remained to remove.',
                $evidence, null, 'economy.reconcile');
        }

        return [
            'candidate'=>(int)$replay['offending_wins'] > 0,
            'corrected'=>$corrected,
            'unrecovered'=>$unrecovered,
            'gross_excess'=>(int)$replay['gross_excess'],
            'offending_wins'=>(int)$replay['offending_wins'],
            'player_id'=>$playerId,
        ];
    } catch (Throwable $e) {
        if ($ownsTransaction && $db->inTransaction()) $db->rollBack();
        error_log('[economy-integrity] player reconciliation failed for #' . $playerId . ': ' . $e->getMessage());
        return $empty;
    } finally {
        if ($lockHeld) {
            try {
                $st = $db->prepare('SELECT RELEASE_LOCK(:k)');
                $st->execute([':k'=>$lockName]);
            } catch (Throwable $e) { }
        }
    }
}

/** @return array{checks:int,records:int} */
function sf_ei_known_value_sources(PDO $db, int $playerId): array
{
    $result = ['checks'=>0,'records'=>0];
    $queries = [
        "SELECT COUNT(*) FROM shop_orders WHERE player_id=:p AND granted_at>0",
        "SELECT COUNT(*) FROM rewarble_codes WHERE player_id=:p AND status='approved'",
        "SELECT COUNT(*) FROM premium_gift_claims WHERE player_id=:p AND claimed_at>0",
        "SELECT COUNT(*) FROM sf_giveaway_wins WHERE player_id=:p AND claimed_at>0",
        "SELECT COUNT(*) FROM shop_level_claims WHERE player_id=:p",
        "SELECT COUNT(*) FROM shop_donation_claims WHERE player_id=:p",
        "SELECT COUNT(*) FROM admin_audit WHERE target_id=:p AND action='player.currency'",
    ];
    foreach ($queries as $sql) {
        try {
            $st = $db->prepare($sql);
            $st->execute([':p'=>$playerId]);
            $result['checks']++;
            $result['records'] += max(0, (int)$st->fetchColumn());
        } catch (Throwable $e) { }
    }
    return $result;
}

function sf_ei_scan_balance_anomalies(PDO $db): int
{
    $flagged = 0;
    $reviewLevel = max(1, (int)($GLOBALS['economyIntegrityLowLevelReviewLevel'] ?? 10));
    $reviewMush = max(1000, (int)($GLOBALS['economyIntegrityLowLevelReviewMushrooms'] ?? 10000));
    try {
        $sql = "SELECT ID,name,lvl,mush,silver,questsdone FROM players
            WHERE perm=0 AND banned=0 AND lvl<=:level AND mush>=:mush
            ORDER BY mush DESC LIMIT 100";
        $st = $db->prepare($sql);
        $st->execute([':level'=>$reviewLevel, ':mush'=>$reviewMush]);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) ?: [] as $player) {
            $playerId = (int)$player['ID'];
            if (sf_ac_static_rule_exists($db, $playerId, 'low_level_unattributed_mushroom_balance')) continue;
            $sources = sf_ei_known_value_sources($db, $playerId);
            if ($sources['checks'] === 0 || $sources['records'] > 0) continue;
            sf_ac_raise($db, $playerId, 'low_level_unattributed_mushroom_balance', 'high', 60,
                'A low-level account has a large mushroom balance without a recorded purchase, gift, claim or admin source.', [
                    'level'=>(int)$player['lvl'],
                    'mushrooms'=>(int)$player['mush'],
                    'quests'=>(int)$player['questsdone'],
                    'source_tables_checked'=>$sources['checks'],
                    'automatic_correction'=>false,
                    'reason'=>'No exact invalid amount can be proven from source records.',
                ], null, 'economy.source_review');
            $flagged++;
        }
    } catch (Throwable $e) {
        error_log('[economy-integrity] balance anomaly scan failed: ' . $e->getMessage());
    }
    return $flagged;
}

/** @return array{candidates:int,corrected_players:int,corrected_mush:int,unrecovered_mush:int,review_flags:int} */
function sf_ei_scan(PDO $db, ?int $playerLimit = null): array
{
    $result = ['candidates'=>0,'corrected_players'=>0,'corrected_mush'=>0,'unrecovered_mush'=>0,'review_flags'=>0];
    if (empty($GLOBALS['economyIntegrityAutoRemediate']) || !sf_ei_ensure_schema($db) || !sf_ac_ensure_schema($db)) return $result;
    $limit = max(1, min(500, $playerLimit ?? (int)($GLOBALS['economyIntegrityPlayersPerRun'] ?? 25)));
    $maxWager = sf_ei_max_mushroom_wager();

    try {
        $sql = "SELECT DISTINCT l.player_id FROM sf_anticheat_ledger l
            LEFT JOIN sf_economy_integrity_state s ON s.player_id=l.player_id
            WHERE l.field_name='mush' AND l.act='playergamblecoins'
              AND l.delta_value>" . $maxWager . " AND l.id>COALESCE(s.last_ledger_id,0)
            ORDER BY l.player_id LIMIT " . $limit;
        $players = $db->query($sql)->fetchAll(PDO::FETCH_COLUMN) ?: [];
        foreach ($players as $playerId) {
            $one = sf_ei_reconcile_player($db, (int) $playerId);
            if (!$one['candidate']) continue;
            $result['candidates']++;
            if ($one['corrected'] > 0) $result['corrected_players']++;
            $result['corrected_mush'] += $one['corrected'];
            $result['unrecovered_mush'] += $one['unrecovered'];
        }
        $result['review_flags'] = sf_ei_scan_balance_anomalies($db);
    } catch (Throwable $e) {
        error_log('[economy-integrity] scan failed: ' . $e->getMessage());
        throw $e;
    }
    return $result;
}

/** @return array{ran:bool,candidates:int,corrected_players:int,corrected_mush:int,unrecovered_mush:int,review_flags:int,error:string} */
function sf_ei_maybe_scan(PDO $db, bool $force = false): array
{
    $result = ['ran'=>false,'candidates'=>0,'corrected_players'=>0,'corrected_mush'=>0,'unrecovered_mush'=>0,'review_flags'=>0,'error'=>''];
    if (empty($GLOBALS['economyIntegrityAutoRemediate']) || !sf_ei_ensure_schema($db)) return $result;
    $interval = max(30, (int) ($GLOBALS['economyIntegrityScanIntervalSeconds'] ?? 300));
    $now = sf_ac_now();
    try {
        if (!$force) {
            $st = $db->query('SELECT last_claimed_at FROM sf_economy_integrity_runs WHERE id=1');
            if ((int)$st->fetchColumn() > $now - $interval) return $result;
            $st = $db->prepare("UPDATE sf_economy_integrity_runs SET last_claimed_at=:n,last_status='running',last_error=''
                WHERE id=1 AND last_claimed_at<=:cut");
            $st->execute([':n'=>$now, ':cut'=>$now-$interval]);
            if ($st->rowCount() !== 1) return $result;
        } else {
            $db->prepare("UPDATE sf_economy_integrity_runs SET last_claimed_at=:n,last_status='running',last_error='' WHERE id=1")
                ->execute([':n'=>$now]);
        }

        $retentionDays = max(7, (int)($GLOBALS['economyIntegrityDailyRetentionDays'] ?? 90));
        $db->exec('DELETE FROM sf_economy_gamble_daily WHERE day_date<CURDATE()-INTERVAL ' . $retentionDays . ' DAY LIMIT 5000');
        $scan = sf_ei_scan($db, $force ? 500 : null);
        $result = array_merge($result, $scan, ['ran'=>true]);
        $st = $db->prepare("UPDATE sf_economy_integrity_runs SET last_completed_at=:n,last_status='ok',last_error='',
            last_candidates=:c,last_corrected_players=:p,last_corrected_mush=:m WHERE id=1");
        $st->execute([':n'=>sf_ac_now(), ':c'=>$scan['candidates'], ':p'=>$scan['corrected_players'], ':m'=>$scan['corrected_mush']]);
    } catch (Throwable $e) {
        $result['ran'] = true;
        $result['error'] = mb_substr($e->getMessage(), 0, 500);
        try {
            $db->prepare("UPDATE sf_economy_integrity_runs SET last_completed_at=:n,last_status='error',last_error=:e WHERE id=1")
                ->execute([':n'=>sf_ac_now(), ':e'=>$result['error']]);
        } catch (Throwable $ignored) { }
    }
    return $result;
}

/** @return array{worlds:array<int,array<string,int|string|bool>>,corrected_mush:int,review_flags:int,errors:int} */
function sf_ei_scan_configured_worlds(PDO $currentDb, bool $force = false): array
{
    $summary = ['worlds'=>[],'corrected_mush'=>0,'review_flags'=>0,'errors'=>0];
    $passwords = is_array($GLOBALS['sfServerPasswords'] ?? null) ? $GLOBALS['sfServerPasswords'] : [];
    $currentWorld = max(1, (int)($GLOBALS['sfServerNo'] ?? 1));
    $currentDatabase = (string)($GLOBALS['database_name'] ?? '');
    $prefix = (string)($GLOBALS['sfServerPrefix'] ?? '');
    $clientHost = strtolower((string)preg_replace('/:\d+$/', '', (string)($GLOBALS['clientWeb'] ?? 'localhost')));
    $isLocalOverride = $clientHost === 'localhost'
        || !str_contains($clientHost, '.')
        || $currentDatabase === 'sfgame'
        || ($prefix !== '' && $currentDatabase !== $prefix . $currentWorld);
    if ($isLocalOverride || !$passwords) {
        $passwords = [$currentWorld=>''];
    }
    ksort($passwords, SORT_NUMERIC);

    foreach ($passwords as $worldNoRaw => $password) {
        $worldNo = (int)$worldNoRaw;
        if ($worldNo <= 0) continue;
        $worldDb = null;
        try {
            if ($worldNo === $currentWorld) {
                $worldDb = $currentDb;
            } else {
                $host = (string)($GLOBALS['database_host'] ?? 'localhost');
                if ($prefix === '') throw new RuntimeException('Database prefix is unavailable.');
                $name = $prefix . $worldNo;
                $worldDb = new PDO(
                    'mysql:host=' . $host . ';dbname=' . $name . ';charset=utf8mb4',
                    $name,
                    (string)$password,
                    [
                        PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,
                        PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC,
                        PDO::ATTR_EMULATE_PREPARES=>false,
                    ]
                );
            }
            $one = sf_ei_maybe_scan($worldDb, $force);
            $summary['worlds'][$worldNo] = $one;
            $summary['corrected_mush'] += (int)($one['corrected_mush'] ?? 0);
            $summary['review_flags'] += (int)($one['review_flags'] ?? 0);
            if ((string)($one['error'] ?? '') !== '') $summary['errors']++;
        } catch (Throwable $e) {
            $summary['errors']++;
            $summary['worlds'][$worldNo] = [
                'ran'=>false,
                'error'=>mb_substr($e->getMessage(), 0, 500),
                'candidates'=>0,
                'corrected_players'=>0,
                'corrected_mush'=>0,
                'unrecovered_mush'=>0,
                'review_flags'=>0,
            ];
        } finally {
            if ($worldDb instanceof PDO && $worldDb !== $currentDb) $worldDb = null;
        }
    }
    return $summary;
}

/** @return array<string,int|string> */
function sf_ei_summary(PDO $db): array
{
    $summary = [
        'findings'=>0,'corrected_players'=>0,'corrected_mush'=>0,'unrecovered_mush'=>0,
        'last_claimed_at'=>0,'last_completed_at'=>0,'last_status'=>'never','last_error'=>'',
    ];
    if (!sf_ei_ensure_schema($db)) return $summary;
    try {
        $row = $db->query("SELECT COUNT(*) findings,COUNT(DISTINCT CASE WHEN corrected_mush>0 THEN player_id END) corrected_players,
            COALESCE(SUM(corrected_mush),0) corrected_mush,COALESCE(SUM(unrecovered_mush),0) unrecovered_mush
            FROM sf_economy_integrity_corrections")->fetch(PDO::FETCH_ASSOC) ?: [];
        $run = $db->query('SELECT * FROM sf_economy_integrity_runs WHERE id=1')->fetch(PDO::FETCH_ASSOC) ?: [];
        return array_merge($summary, $row, $run);
    } catch (Throwable $e) {
        return $summary;
    }
}
