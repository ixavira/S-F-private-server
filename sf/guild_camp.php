<?php
/**
 * sf/guild_camp.php — GUILD CAMP (2026-12)
 *
 * A guild-wide camp: members deposit resources into a shared treasury, the guild
 * leader spends it to upgrade 11 buildings (max level 50 by default), and every
 * member of the guild gets the building bonuses.
 *
 * Numbers were measured from the reference camp page the owner sent:
 *   upgrade cost at level L (to reach L+1) = 1,000,000 gold × 1.15^L
 *   other resources = gold ÷ (4,000 mushrooms · 4 wood · 10 stone · 10 souls · 20 metal ·
 *                             40 arcane · 10,000 lucky coins)
 *   build time = 150 s × 1.15^L × (1 − Camp Builder bonus)
 *   camp power = 2 × sum of building levels
 * Every number is a setting (Admin → Game Settings → Guild Camp).
 *
 * Tables (created on first use): guild_camp_buildings, guild_camp_treasury,
 * guild_camp_contrib, guild_camp_log.
 *
 * Game hooks (bonuses for members of the guild):
 *   guardhouse → gm_bonus('cityguard_gold')  · laundry → gm_bonus('arena_money')
 *   training   → gm_bonus('base_stats')      · blacksmith → gm_bonus('damage')
 *   citadel    → quest honor (Account::questFinish)
 *   vault      → tavern gold limit (Account::getTavernQuestReward)
 *   armory     → equipment attributes (Player::getTotalStats)
 *   jeweler    → gem mine gem value (req.php fortress dig finish)
 *   treasurer  → metal & arcane from dismantling (Account::dismantleBlacksmithItemAtomically)
 *   builder    → camp build time
 */

if (!function_exists('sf_camp_buildings')) {

/** Building list: key => [emoji, name, description, percent-per-level setting, bonus key]. */
function sf_camp_buildings(): array
{
    return [
        'quarters'   => ['🏰', 'Camp Quarters', 'Lets you upgrade the other buildings to a higher level.', null, null],
        'jeweler'    => ['💎', 'Jeweler', 'Increases the stats of gems dug from the fortress gem mine.', 'campPctJeweler', 'gem_value'],
        'guardhouse' => ['🛡️', 'Guardhouse', 'Increases earnings from guard duty.', 'campPctGuardhouse', 'cityguard_gold'],
        'training'   => ['⚔️', 'Training Camp', 'Increases your character\'s base attributes.', 'campPctTraining', 'base_stats'],
        'vault'      => ['🏦', 'The Secret Vault', 'Increases the gold limit of tavern quests.', 'campPctVault', 'tavern_gold_limit'],
        'laundry'    => ['🧺', 'Laundry', 'Increases the Arena Manager\'s money earnings.', 'campPctLaundry', 'arena_money'],
        'citadel'    => ['🏛️', 'The Citadel of the Unbreakables', 'Increases the honor earned from the tavern.', 'campPctCitadel', 'tavern_honor_pct'],
        'blacksmith' => ['⚒️', 'Blacksmith', 'Increases weapon damage in fights.', 'campPctBlacksmith', 'damage'],
        'armory'     => ['🛡️', 'Armory', 'Increases the attributes of your equipped items.', 'campPctArmory', 'item_stats'],
        'treasurer'  => ['💰', 'Treasurer', 'Increases metal and arcane from dismantling items at the blacksmith.', 'campPctTreasurer', 'smith_resources'],
        'builder'    => ['🏗️', 'Camp Builder', 'Reduces the construction time of camp buildings.', 'campPctBuilder', 'build_time'],
    ];
}

/** Treasury resources: key => [label, icon, cost divisor setting]. Gold is the base. */
function sf_camp_resources(): array
{
    return [
        'gold'      => ['Gold', 'gold.png', null],
        'mush'      => ['Mushrooms', 'mush.png', 'campCostDivMush'],
        'wood'      => ['Wood', 'wood.png', 'campCostDivWood'],
        'stone'     => ['Stone', 'stone.png', 'campCostDivStone'],
        'soul'      => ['Souls', 'soul.png', 'campCostDivSoul'],
        'metal'     => ['Metal', 'metal.png', 'campCostDivMetal'],
        'arcane'    => ['Arcane', 'arcane.png', 'campCostDivArcane'],
        'luckycoin' => ['Lucky Coins', 'currency/luckycoin.png', 'campCostDivLucky'],
    ];
}

function sf_camp_setting(string $k, $default)
{
    return $GLOBALS[$k] ?? $default;
}

function sf_camp_enabled(): bool { return (bool) sf_camp_setting('campEnabled', true); }
function sf_camp_max_level(): int { return max(1, (int) sf_camp_setting('campMaxLevel', 50)); }

function sf_camp_schema(PDO $db): void
{
    static $done = false;
    if ($done) return;
    $done = true;
    try {
        $db->exec("CREATE TABLE IF NOT EXISTS guild_camp_buildings (
            guild_id INT NOT NULL, building VARCHAR(24) NOT NULL, level INT NOT NULL DEFAULT 0,
            build_until BIGINT NOT NULL DEFAULT 0, build_started BIGINT NOT NULL DEFAULT 0,
            PRIMARY KEY (guild_id, building), KEY idx_build (build_until)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        $db->exec("CREATE TABLE IF NOT EXISTS guild_camp_treasury (
            guild_id INT NOT NULL PRIMARY KEY,
            gold BIGINT NOT NULL DEFAULT 0, mush BIGINT NOT NULL DEFAULT 0, wood BIGINT NOT NULL DEFAULT 0,
            stone BIGINT NOT NULL DEFAULT 0, soul BIGINT NOT NULL DEFAULT 0, metal BIGINT NOT NULL DEFAULT 0,
            arcane BIGINT NOT NULL DEFAULT 0, luckycoin BIGINT NOT NULL DEFAULT 0
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        $db->exec("CREATE TABLE IF NOT EXISTS guild_camp_contrib (
            guild_id INT NOT NULL, player_id INT NOT NULL, resource VARCHAR(12) NOT NULL, amount BIGINT NOT NULL DEFAULT 0,
            PRIMARY KEY (guild_id, player_id, resource)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        $db->exec("CREATE TABLE IF NOT EXISTS guild_camp_log (
            id INT AUTO_INCREMENT PRIMARY KEY, guild_id INT NOT NULL, player_id INT NOT NULL DEFAULT 0,
            player_name VARCHAR(32) NOT NULL DEFAULT '', action VARCHAR(16) NOT NULL,
            resource VARCHAR(12) NOT NULL DEFAULT '', amount BIGINT NOT NULL DEFAULT 0,
            building VARCHAR(24) NOT NULL DEFAULT '', level INT NOT NULL DEFAULT 0, created_at BIGINT NOT NULL DEFAULT 0,
            KEY idx_guild_time (guild_id, created_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    } catch (Throwable $e) {
        if (function_exists('sf_log_game_event')) sf_log_game_event('camp.schema_error', ['message' => $e->getMessage()]);
    }
}

/* ─── Formulas ───────────────────────────────────────────────────────────── */

/** Cost to upgrade a building that is at $level. */
function sf_camp_cost(int $level): array
{
    // Rounding as on the reference page: gold rounded down, the others to the nearest.
    $gold = floor((float) sf_camp_setting('campCostBaseGold', 1000000) * pow((float) sf_camp_setting('campCostGrowth', 1.15), max(0, $level)));
    $out = [];
    foreach (sf_camp_resources() as $res => [, , $divKey]) {
        if ($divKey === null) { $out[$res] = (int) $gold; continue; }
        $div = (float) sf_camp_setting($divKey, 0);
        $out[$res] = $div > 0 ? (int) round($gold / $div) : 0;
    }
    return $out;
}

/** Seconds to build from $level to $level+1, with this guild's Camp Builder bonus. */
function sf_camp_build_seconds(int $level, float $builderPct): int
{
    $base = (float) sf_camp_setting('campBuildBaseSeconds', 150) * pow((float) sf_camp_setting('campCostGrowth', 1.15), max(0, $level));
    return max(0, (int) round($base * max(0.05, 1.0 - $builderPct / 100.0))); // reduction capped at 95%
}

function sf_camp_pct_per_level(string $building): float
{
    $key = sf_camp_buildings()[$building][3] ?? null;
    return $key === null ? 0.0 : (float) sf_camp_setting($key, 0);
}

/* ─── State ──────────────────────────────────────────────────────────────── */

/**
 * Levels of a guild's buildings. Finished constructions are completed here
 * (lazy: no cron needed). Returns building => ['level','build_until','build_started'].
 */
function sf_camp_state(PDO $db, int $gid, bool $complete = true): array
{
    $out = [];
    foreach (array_keys(sf_camp_buildings()) as $b) $out[$b] = ['level' => 0, 'build_until' => 0, 'build_started' => 0];
    if ($gid <= 0) return $out;
    $now = (int) ($GLOBALS['CURRTIME'] ?? time());
    $st = $db->prepare('SELECT building, level, build_until, build_started FROM guild_camp_buildings WHERE guild_id = :g');
    $st->execute([':g' => $gid]);
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        if (!isset($out[$r['building']])) continue;
        $lvl = (int) $r['level']; $bu = (int) $r['build_until'];
        if ($bu > 0 && $bu <= $now) {
            if ($complete) {
                $u = $db->prepare('UPDATE guild_camp_buildings SET level = level + 1, build_until = 0, build_started = 0
                                   WHERE guild_id = :g AND building = :b AND build_until = :bu');
                $u->execute([':g' => $gid, ':b' => $r['building'], ':bu' => $bu]);
                if ($u->rowCount() === 1) sf_camp_log($db, $gid, 0, '', 'built', '', 0, $r['building'], $lvl + 1, $bu);
            }
            $lvl++; $bu = 0;
        }
        $out[$r['building']] = ['level' => $lvl, 'build_until' => $bu, 'build_started' => $bu > 0 ? (int) $r['build_started'] : 0];
    }
    return $out;
}

function sf_camp_power(array $state): int
{
    return 2 * array_sum(array_map(static fn($b) => (int) $b['level'], $state));
}

function sf_camp_treasury(PDO $db, int $gid, bool $forUpdate = false): array
{
    $empty = array_fill_keys(array_keys(sf_camp_resources()), 0);
    if ($gid <= 0) return $empty;
    $db->prepare('INSERT IGNORE INTO guild_camp_treasury (guild_id) VALUES (:g)')->execute([':g' => $gid]);
    $st = $db->prepare('SELECT * FROM guild_camp_treasury WHERE guild_id = :g' . ($forUpdate ? ' FOR UPDATE' : ''));
    $st->execute([':g' => $gid]);
    $row = $st->fetch(PDO::FETCH_ASSOC) ?: [];
    foreach ($empty as $k => $_) $empty[$k] = (int) ($row[$k] ?? 0);
    return $empty;
}

function sf_camp_log(PDO $db, int $gid, int $pid, string $name, string $action, string $res, int $amount, string $building = '', int $level = 0, ?int $at = null): void
{
    try {
        $db->prepare('INSERT INTO guild_camp_log (guild_id, player_id, player_name, action, resource, amount, building, level, created_at)
                      VALUES (:g,:p,:n,:a,:r,:m,:b,:l,:t)')
           ->execute([':g' => $gid, ':p' => $pid, ':n' => mb_substr($name, 0, 32), ':a' => $action, ':r' => $res,
                      ':m' => $amount, ':b' => $building, ':l' => $level, ':t' => $at ?? (int) ($GLOBALS['CURRTIME'] ?? time())]);
    } catch (Throwable $e) {}
}

/* ─── Bonuses for the game ───────────────────────────────────────────────── */

/** Bonus percents of a guild: bonus key => percent. Cached per request. */
function sf_camp_guild_bonuses(int $gid): array
{
    static $cache = [];
    if ($gid <= 0 || !sf_camp_enabled()) return [];
    if (isset($cache[$gid])) return $cache[$gid];
    $db = $GLOBALS['db'] ?? null;
    if (!$db instanceof PDO) return $cache[$gid] = [];
    $out = [];
    try {
        $state = sf_camp_state($db, $gid, false); // read-only here: never write during a game request
        foreach (sf_camp_buildings() as $b => [, , , $pctKey, $bonusKey]) {
            if ($bonusKey === null) continue;
            $v = (int) $state[$b]['level'] * sf_camp_pct_per_level($b);
            if ($v > 0) $out[$bonusKey] = $v;
        }
    } catch (Throwable $e) {
        $out = []; // tables not created yet → no bonus, game unaffected
    }
    return $cache[$gid] = $out;
}

/** Guild of a player row (or of a bare ['ID'=>..] row). */
function sf_camp_player_guild(array $player): int
{
    static $byId = [];
    if (isset($player['guild'])) return (int) $player['guild'];
    $pid = (int) ($player['ID'] ?? 0);
    if ($pid <= 0) return 0;
    if (!isset($byId[$pid])) {
        $byId[$pid] = 0;
        $db = $GLOBALS['db'] ?? null;
        if ($db instanceof PDO) {
            try {
                $st = $db->prepare('SELECT guild FROM players WHERE ID = :p');
                $st->execute([':p' => $pid]);
                $byId[$pid] = (int) $st->fetchColumn();
            } catch (Throwable $e) {}
        }
    }
    return $byId[$pid];
}

/** Camp bonus (percent) of a player for a bonus key; 0 when the player has no guild. */
function sf_camp_bonus(array $player, string $bonusKey): float
{
    $gid = sf_camp_player_guild($player);
    return $gid > 0 ? (float) (sf_camp_guild_bonuses($gid)[$bonusKey] ?? 0.0) : 0.0;
}

/* ─── Actions (web page) ─────────────────────────────────────────────────── */

/**
 * Move $amount of $res from the player to the guild treasury, atomically.
 * Returns '' on success or an error text.
 */
function sf_camp_deposit(PDO $db, array $player, string $res, int $amount): string
{
    $gid = (int) ($player['guild'] ?? 0);
    $pid = (int) $player['ID'];
    if ($gid <= 0) return 'You are not in a guild.';
    if (!isset(sf_camp_resources()[$res])) return 'Unknown resource.';
    if ($amount <= 0) return 'Enter an amount above 0.';
    try {
        $db->beginTransaction();
        switch ($res) {
            case 'gold':
                $st = $db->prepare('UPDATE players SET silver = silver - :a, renew = 1 WHERE ID = :p AND silver >= :a2');
                $st->execute([':a' => $amount * 100, ':a2' => $amount * 100, ':p' => $pid]);
                break;
            case 'mush': case 'luckycoin':
                $st = $db->prepare("UPDATE players SET $res = $res - :a, renew = 1 WHERE ID = :p AND $res >= :a2");
                $st->execute([':a' => $amount, ':a2' => $amount, ':p' => $pid]);
                break;
            case 'wood': case 'stone':
                $st = $db->prepare("UPDATE fortress SET $res = $res - :a WHERE owner = :p AND $res >= :a2");
                $st->execute([':a' => $amount, ':a2' => $amount, ':p' => $pid]);
                break;
            case 'soul':
                $st = $db->prepare('UPDATE underworld SET soul = soul - :a WHERE owner = :p AND soul >= :a2');
                $st->execute([':a' => $amount, ':a2' => $amount, ':p' => $pid]);
                break;
            case 'metal': case 'arcane':
                $q = $db->prepare('SELECT blacksmith FROM players WHERE ID = :p FOR UPDATE');
                $q->execute([':p' => $pid]);
                $bs = array_map('intval', explode('/', (string) $q->fetchColumn()));
                for ($i = count($bs); $i < 4; $i++) $bs[$i] = 0;
                $idx = $res === 'metal' ? 0 : 1;
                if ($bs[$idx] < $amount) { $db->rollBack(); return 'You do not have that much ' . sf_camp_resources()[$res][0] . '.'; }
                $bs[$idx] -= $amount;
                $st = $db->prepare('UPDATE players SET blacksmith = :b, renew = 1 WHERE ID = :p');
                $st->execute([':b' => implode('/', $bs), ':p' => $pid]);
                break;
        }
        if ($st->rowCount() !== 1) { $db->rollBack(); return 'You do not have that much ' . sf_camp_resources()[$res][0] . '.'; }
        $db->prepare("INSERT INTO guild_camp_treasury (guild_id, $res) VALUES (:g, :a) ON DUPLICATE KEY UPDATE $res = $res + :a2")
           ->execute([':g' => $gid, ':a' => $amount, ':a2' => $amount]);
        $db->prepare('INSERT INTO guild_camp_contrib (guild_id, player_id, resource, amount) VALUES (:g,:p,:r,:a)
                      ON DUPLICATE KEY UPDATE amount = amount + :a2')
           ->execute([':g' => $gid, ':p' => $pid, ':r' => $res, ':a' => $amount, ':a2' => $amount]);
        sf_camp_log($db, $gid, $pid, (string) $player['name'], 'deposit', $res, $amount);
        $db->commit();
        return '';
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        if (function_exists('sf_log_game_event')) sf_log_game_event('camp.deposit_error', ['message' => $e->getMessage()]);
        return 'Deposit failed. Please try again.';
    }
}

function sf_camp_can_build(array $player): bool
{
    $rank = (int) ($player['guild_rank'] ?? 3);
    return $rank === 1 || ($rank === 2 && !empty(sf_camp_setting('campOfficersCanBuild', false)));
}

/** Start upgrading $building. Returns '' on success or an error text. */
function sf_camp_upgrade(PDO $db, array $player, string $building): string
{
    $gid = (int) ($player['guild'] ?? 0);
    if ($gid <= 0) return 'You are not in a guild.';
    if (!sf_camp_can_build($player)) return 'Only the guild leader can upgrade buildings.';
    if (!isset(sf_camp_buildings()[$building])) return 'Unknown building.';
    $now = (int) ($GLOBALS['CURRTIME'] ?? time());
    try {
        $db->beginTransaction();
        $tre = sf_camp_treasury($db, $gid, true); // row lock: one upgrade at a time per guild
        $state = sf_camp_state($db, $gid, true);
        $lvl = (int) $state[$building]['level'];
        if ($state[$building]['build_until'] > 0) { $db->rollBack(); return 'This building is already under construction.'; }
        $busy = count(array_filter($state, static fn($s) => $s['build_until'] > 0));
        if ($busy >= max(1, (int) sf_camp_setting('campParallelBuilds', 1))) { $db->rollBack(); return 'Another building is under construction. Wait until it is finished.'; }
        if ($lvl >= sf_camp_max_level()) { $db->rollBack(); return 'Maximum level reached.'; }
        if ($building !== 'quarters' && !empty(sf_camp_setting('campQuartersLimit', true)) && $lvl >= (int) $state['quarters']['level']) {
            $db->rollBack(); return 'Upgrade Camp Quarters first (buildings cannot be higher than Camp Quarters).';
        }
        $cost = sf_camp_cost($lvl);
        foreach ($cost as $res => $need) {
            if ($need > $tre[$res]) { $db->rollBack(); return 'The treasury does not have enough ' . sf_camp_resources()[$res][0] . '.'; }
        }
        $sets = [];
        foreach ($cost as $res => $need) if ($need > 0) $sets[] = "$res = $res - " . (int) $need;
        if ($sets) $db->exec('UPDATE guild_camp_treasury SET ' . implode(', ', $sets) . ' WHERE guild_id = ' . $gid);
        $secs = sf_camp_build_seconds($lvl, $state['builder']['level'] * sf_camp_pct_per_level('builder'));
        if ($secs <= 0) {
            $db->prepare('INSERT INTO guild_camp_buildings (guild_id, building, level) VALUES (:g,:b,1)
                          ON DUPLICATE KEY UPDATE level = level + 1, build_until = 0, build_started = 0')
               ->execute([':g' => $gid, ':b' => $building]);
            sf_camp_log($db, $gid, (int) $player['ID'], (string) $player['name'], 'built', '', 0, $building, $lvl + 1);
        } else {
            $db->prepare('INSERT INTO guild_camp_buildings (guild_id, building, level, build_until, build_started) VALUES (:g,:b,0,:u,:s)
                          ON DUPLICATE KEY UPDATE build_until = :u2, build_started = :s2')
               ->execute([':g' => $gid, ':b' => $building, ':u' => $now + $secs, ':s' => $now, ':u2' => $now + $secs, ':s2' => $now]);
            sf_camp_log($db, $gid, (int) $player['ID'], (string) $player['name'], 'upgrade', '', 0, $building, $lvl + 1);
        }
        $db->commit();
        return '';
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        if (function_exists('sf_log_game_event')) sf_log_game_event('camp.upgrade_error', ['message' => $e->getMessage()]);
        return 'Upgrade failed. Please try again.';
    }
}

/** Guild ranking by camp power (this world). */
function sf_camp_ranking(PDO $db, int $limit = 50): array
{
    try {
        $rows = $db->query('SELECT b.guild_id, SUM(b.level) AS lv, g.name FROM guild_camp_buildings b
                            JOIN guilds g ON g.ID = b.guild_id GROUP BY b.guild_id, g.name
                            ORDER BY lv DESC, b.guild_id ASC LIMIT ' . max(1, $limit))->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable $e) { return []; }
    return array_map(static fn($r) => ['guild_id' => (int) $r['guild_id'], 'name' => (string) $r['name'], 'power' => 2 * (int) $r['lv']], $rows);
}

}
