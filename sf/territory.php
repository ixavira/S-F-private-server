<?php
/**
 * sf/territory.php — TERRITORY WAR: "Ashkar, the Shattered Realm" (2026-12)
 *
 * 19 regions on a hex map around the Dragon Throne. Guilds own regions and get
 * their bonuses; the map is fought over with the game's OWN guild wars:
 *
 *   1. The guild leader picks a target region on Menu → Territory War
 *      (it must border land the guild owns; a guild with no land starts on the
 *      outer ring; the Throne needs 3 inner regions).
 *   2. The guild plays guild wars in the game as always. When it WINS a war
 *      against the guild that owns its target, the target's wall drops by 1.
 *      Neutral regions (Army of Darkness) are sieged by winning guild RAIDS.
 *   3. Wall 0 → the region is captured, gets a shield (no attacks for N hours)
 *      and both guilds get an in-game mail.
 *
 * Bonuses go through gm_bonus() keys that the game already uses (quest gold,
 * attributes, damage, fortress resources …), so they work inside the game.
 * Seasons: points = hours × region value; at the end the top guilds get
 * chests, the map resets and a new season starts.
 *
 * req.php calls sf_terr_on_battle() from `groupgetbattle`, inside the battle
 * transaction (the schema is created before that transaction).
 */

declare(strict_types=1);

require_once __DIR__ . '/economy_web.php';

if (!function_exists('sf_terr_regions')) {

function sf_terr_setting(string $k, $default) { return $GLOBALS[$k] ?? $default; }
function sf_terr_enabled(): bool { return (bool) sf_terr_setting('terrEnabled', true); }

/** Region kinds: icon, label, bonus key (gm_bonus), value, unit, season points per hour. */
function sf_terr_kinds(): array
{
    return [
        'throne'  => ['👑', 'Throne',          [['base_stats', 5, '%', 'all attributes'], ['damage', 5, '%', 'fight damage']], 5],
        'war'     => ['⚔️', 'War camp',        [['damage', 3, '%', 'fight damage']], 2],
        'gold'    => ['💰', 'Gold mine',       [['tavern_gold', 5, '%', 'quest gold']], 2],
        'xp'      => ['📜', 'Library',         [['tavern_exp', 5, '%', 'quest experience']], 2],
        'arcane'  => ['🔮', 'Sanctum',         [['academy_exp', 10, '%', 'academy experience']], 2],
        'forest'  => ['🌲', 'Wildwood',        [['fort_res_amount', 10, '%', 'wood & stone']], 1],
        'crypt'   => ['💀', 'Crypt',           [['uw_extract_amount', 10, '%', 'souls']], 1],
        'arena'   => ['🏟️', 'Arena',           [['arena_money', 10, '%', 'Arena Manager money']], 1],
        'honor'   => ['🎖️', 'Bastion',         [['tavern_honor', 5, '', 'honor per quest']], 1],
        'guard'   => ['🛡️', 'Watchpost',       [['cityguard_gold', 10, '%', 'guard duty gold']], 1],
        'pit'     => ['⛏️', 'Deep pit',        [['goldpit_amount', 10, '%', 'gold pit gold']], 1],
        'shroom'  => ['🍄', 'Mushroom vale',   [['quest_mushroom', 1, '', 'mushroom per quest']], 2],
    ];
}

/**
 * The world of Ashkar. id => [name, kind, q, r] (axial hex coordinates, radius 2).
 * Ring 0 = Throne, ring 1 = inner six, ring 2 = outer twelve (start regions).
 */
function sf_terr_regions(): array
{
    return [
        1  => ['The Dragon Throne',   'throne',  0,  0],
        2  => ['Ember Citadel',       'war',     1, -1],
        3  => ['Moonwell Sanctum',    'arcane',  1,  0],
        4  => ['Goldvein Hollow',     'gold',    0,  1],
        5  => ['Bonewatch Crypt',     'crypt',  -1,  1],
        6  => ['Stormspire',          'arena',  -1,  0],
        7  => ['Gloomroot Wilds',     'forest',  0, -1],
        8  => ['Frostfang Peaks',     'guard',   0, -2],
        9  => ['Ashen Fields',        'war',     1, -2],
        10 => ['Sunscar Dunes',       'pit',     2, -2],
        11 => ['Crow\'s Harbor',      'gold',    2, -1],
        12 => ['Silverbrook',         'xp',      2,  0],
        13 => ['Mushroom Vale',       'shroom',  1,  1],
        14 => ['Duskmire Bog',        'crypt',   0,  2],
        15 => ['Thornwall Keep',      'honor',  -1,  2],
        16 => ['Saltmarsh Coast',     'forest', -2,  2],
        17 => ['Rustfang Pass',       'guard',  -2,  1],
        18 => ['Cinderreach',         'arena',  -2,  0],
        19 => ['Whispering Woods',    'arcane', -1, -1],
    ];
}

function sf_terr_ring(int $id): int
{
    [, , $q, $r] = sf_terr_regions()[$id];
    return (int) max(abs($q), abs($r), abs(-$q - $r));
}

/** Neighbours of a region (hex adjacency). */
function sf_terr_neighbours(int $id): array
{
    static $cache = [];
    if (isset($cache[$id])) return $cache[$id];
    $all = sf_terr_regions();
    [, , $q, $r] = $all[$id];
    $out = [];
    foreach ([[1, 0], [-1, 0], [0, 1], [0, -1], [1, -1], [-1, 1]] as [$dq, $dr]) {
        foreach ($all as $oid => [, , $oq, $or]) if ($oq === $q + $dq && $or === $r + $dr) $out[] = $oid;
    }
    return $cache[$id] = $out;
}

function sf_terr_schema(PDO $db): void
{
    static $done = false;
    if ($done) return;
    sf_ew_schema($db);
    $db->exec("CREATE TABLE IF NOT EXISTS sf_terr_state (
        region INT NOT NULL PRIMARY KEY, owner INT NOT NULL DEFAULT 0, wall INT NOT NULL DEFAULT 2,
        captured_at INT NOT NULL DEFAULT 0, shield_until INT NOT NULL DEFAULT 0, last_tick INT NOT NULL DEFAULT 0
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $db->exec("CREATE TABLE IF NOT EXISTS sf_terr_targets (
        guild_id INT NOT NULL PRIMARY KEY, region INT NOT NULL, set_by INT NOT NULL, set_at INT NOT NULL
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $db->exec("CREATE TABLE IF NOT EXISTS sf_terr_log (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY, season INT NOT NULL DEFAULT 0,
        region INT NOT NULL, kind VARCHAR(12) NOT NULL, guild INT NOT NULL DEFAULT 0, other INT NOT NULL DEFAULT 0,
        wall INT NOT NULL DEFAULT 0, note VARCHAR(160) NOT NULL DEFAULT '', created INT NOT NULL,
        KEY k_region (region, id), KEY k_season (season, id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $db->exec("CREATE TABLE IF NOT EXISTS sf_terr_seasons (
        id INT NOT NULL AUTO_INCREMENT PRIMARY KEY, started INT NOT NULL, ends INT NOT NULL,
        status VARCHAR(8) NOT NULL DEFAULT 'live', results TEXT NULL
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $db->exec("CREATE TABLE IF NOT EXISTS sf_terr_points (
        season INT NOT NULL, guild INT NOT NULL, points DOUBLE NOT NULL DEFAULT 0,
        captures INT NOT NULL DEFAULT 0, sieges INT NOT NULL DEFAULT 0,
        PRIMARY KEY (season, guild)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $done = true;
}

/** Current state: region => row (creates missing rows with the neutral wall). */
function sf_terr_state(PDO $db): array
{
    $rows = [];
    foreach ($db->query('SELECT * FROM sf_terr_state')->fetchAll(PDO::FETCH_ASSOC) as $r) $rows[(int) $r['region']] = array_map('intval', $r);
    $now = time();
    foreach (sf_terr_regions() as $id => $_) {
        if (isset($rows[$id])) continue;
        $wall = sf_terr_neutral_wall($id);
        $db->prepare('INSERT IGNORE INTO sf_terr_state (region, owner, wall, last_tick) VALUES (:r, 0, :w, :t)')
           ->execute([':r' => $id, ':w' => $wall, ':t' => $now]);
        $rows[$id] = ['region' => $id, 'owner' => 0, 'wall' => $wall, 'captured_at' => 0, 'shield_until' => 0, 'last_tick' => $now];
    }
    ksort($rows);
    return $rows;
}

/** Wall of a neutral region: outer ring 1, inner ring 2, throne 3 (× setting). */
function sf_terr_neutral_wall(int $id): int
{
    $base = [3, 2, 1][sf_terr_ring($id)] ?? 1;
    return max(1, (int) round($base * (float) sf_terr_setting('terrNeutralWallMult', 1)));
}

function sf_terr_max_wall(): int { return max(1, (int) sf_terr_setting('terrMaxWall', 5)); }

/** The live season (created when none). */
function sf_terr_season(PDO $db): array
{
    $s = $db->query("SELECT * FROM sf_terr_seasons WHERE status = 'live' ORDER BY id DESC LIMIT 1")->fetch(PDO::FETCH_ASSOC);
    if ($s) return $s;
    if ($db->inTransaction()) throw new RuntimeException('Season is changing.');
    return sf_ew_serial_create($db, 'territory', static function () use ($db) {
        $current = $db->query("SELECT * FROM sf_terr_seasons WHERE status = 'live' ORDER BY id DESC LIMIT 1")->fetch(PDO::FETCH_ASSOC);
        if ($current) return $current;
        $days = max(1, (int) sf_terr_setting('terrSeasonDays', 28));
        $now = time();
        $db->prepare('INSERT INTO sf_terr_seasons (started, ends) VALUES (?, ?)')->execute([$now, $now + $days * 86400]);
        return $db->query('SELECT * FROM sf_terr_seasons WHERE id = LAST_INSERT_ID()')->fetch(PDO::FETCH_ASSOC);
    });
}

/** Add season points for the time each owned region was held since the last tick. */
function sf_terr_tick(PDO $db, int $season): void
{
    $own = !$db->inTransaction();
    if ($own) $db->beginTransaction();
    try {
        $lock = $db->prepare("SELECT started, ends FROM sf_terr_seasons WHERE id = ? AND status IN ('live','ending') FOR UPDATE");
        $lock->execute([$season]);
        $window = $lock->fetch(PDO::FETCH_ASSOC);
        if (!$window) throw new RuntimeException('Season has ended. Please refresh.');
        $kinds = sf_terr_kinds();
        $regs = sf_terr_regions();
        $rows = $db->query('SELECT region, owner, last_tick FROM sf_terr_state WHERE owner > 0 ORDER BY region FOR UPDATE')->fetchAll(PDO::FETCH_ASSOC);
        $now = min(time(), (int) $window['ends']);
        $award = $db->prepare('INSERT INTO sf_terr_points (season, guild, points) VALUES (?, ?, ?) ON DUPLICATE KEY UPDATE points = points + ?');
        $advance = $db->prepare('UPDATE sf_terr_state SET last_tick = ? WHERE region = ?');
        foreach ($rows as $st) {
            $id = (int) $st['region'];
            $dt = $now - max((int) $window['started'], (int) $st['last_tick']);
            if ($dt <= 0) continue;
            $pts = $dt / 3600 * ($kinds[$regs[$id][1]][3] ?? 1);
            $award->execute([$season, $st['owner'], $pts, $pts]);
            $advance->execute([$now, $id]);
        }
        if ($own) $db->commit();
    } catch (Throwable $e) {
        if ($own && $db->inTransaction()) $db->rollBack();
        throw $e;
    }
}

function sf_terr_guild_regions(array $state, int $gid): array
{
    return array_keys(array_filter($state, static fn($s) => (int) $s['owner'] === $gid && $gid > 0));
}

/**
 * Can this guild target this region? Returns '' or the reason it cannot.
 */
function sf_terr_can_target(array $state, int $gid, int $region): string
{
    $regs = sf_terr_regions();
    if (!isset($regs[$region])) return 'Unknown region.';
    if ((int) $state[$region]['owner'] === $gid) return 'Your guild already owns this region.';
    $mine = sf_terr_guild_regions($state, $gid);
    if (count($mine) >= max(1, (int) sf_terr_setting('terrMaxRegions', 6))) return 'Your guild already holds the most regions allowed.';
    if ($region === 1) {
        $inner = array_filter($mine, static fn($r) => sf_terr_ring($r) === 1);
        if (count($inner) < max(1, (int) sf_terr_setting('terrThroneNeeds', 3))) {
            return 'The Throne can only be attacked by a guild that holds ' . (int) sf_terr_setting('terrThroneNeeds', 3) . ' inner regions.';
        }
        return '';
    }
    if (!$mine) return sf_terr_ring($region) === 2 ? '' : 'A guild without land starts on the outer ring.';
    foreach (sf_terr_neighbours($region) as $n) if (in_array($n, $mine, true)) return '';
    return 'This region does not border your land.';
}

function sf_terr_set_target(PDO $db, array $player, int $region): string
{
    if (!sf_terr_enabled()) return 'Territory War is closed right now.';
    if (!sf_ew_is_leader($player)) return 'Only the guild leader chooses the target.';
    $gid = (int) $player['guild'];
    $state = sf_terr_state($db);
    if (($err = sf_terr_can_target($state, $gid, $region)) !== '') return $err;
    $db->prepare('INSERT INTO sf_terr_targets (guild_id, region, set_by, set_at) VALUES (:g, :r, :p, :t)
                  ON DUPLICATE KEY UPDATE region = :r2, set_by = :p2, set_at = :t2')
       ->execute([':g' => $gid, ':r' => $region, ':p' => (int) $player['ID'], ':t' => time(), ':r2' => $region, ':p2' => (int) $player['ID'], ':t2' => time()]);
    return '';
}

function sf_terr_targets(PDO $db): array
{
    $out = [];
    foreach ($db->query('SELECT guild_id, region FROM sf_terr_targets')->fetchAll(PDO::FETCH_ASSOC) as $r) $out[(int) $r['guild_id']] = (int) $r['region'];
    return $out;
}

function sf_terr_guild_names(PDO $db, array $ids): array
{
    $ids = array_values(array_filter(array_unique(array_map('intval', $ids))));
    if (!$ids) return [];
    $out = [];
    foreach ($db->query('SELECT ID, name FROM guilds WHERE ID IN (' . implode(',', $ids) . ')')->fetchAll(PDO::FETCH_ASSOC) as $r) $out[(int) $r['ID']] = $r['name'];
    return $out;
}

function sf_terr_log(PDO $db, int $season, int $region, string $kind, int $guild, int $other, int $wall, string $note = ''): void
{
    $db->prepare('INSERT INTO sf_terr_log (season, region, kind, guild, other, wall, note, created) VALUES (:s,:r,:k,:g,:o,:w,:n,:t)')
       ->execute([':s' => $season, ':r' => $region, ':k' => $kind, ':g' => $guild, ':o' => $other, ':w' => $wall, ':n' => mb_substr($note, 0, 160), ':t' => time()]);
}

/**
 * A guild battle was decided. $loser = 0 for a raid (against the Army of Darkness).
 * Returns a short description of what happened on the map ('' = nothing).
 */
function sf_terr_on_battle(PDO $db, int $winner, int $loser): string
{
    if (!sf_terr_enabled() || $winner <= 0) return '';
    // Lock the season before any map row, as in scoring and season close.
    $live = $db->query("SELECT id, ends FROM sf_terr_seasons WHERE status = 'live' ORDER BY id DESC LIMIT 1 FOR UPDATE")->fetch(PDO::FETCH_ASSOC);
    if (!$live || (int) $live['ends'] <= time()) return '';
    $season = (int) $live['id'];
    $tq = $db->prepare('SELECT region FROM sf_terr_targets WHERE guild_id = :g FOR UPDATE');
    $tq->execute([':g' => $winner]);
    $region = (int) $tq->fetchColumn();
    if ($region <= 0) return '';
    $st = $db->prepare('SELECT * FROM sf_terr_state WHERE region = :r FOR UPDATE');
    $st->execute([':r' => $region]);
    $row = $st->fetch(PDO::FETCH_ASSOC);
    if (!$row) return '';
    $owner = (int) $row['owner'];
    if ($owner !== $loser) return '';                      // the war was not against the target's owner
    if ((int) $row['shield_until'] > time()) return '';     // still shielded
    $state = sf_terr_state($db);
    if (sf_terr_can_target($state, $winner, $region) !== '') return '';
    $regs = sf_terr_regions();
    $name = $regs[$region][0];
    $names = sf_terr_guild_names($db, [$winner, $loser]);
    $wName = $names[$winner] ?? 'A guild';
    $lName = $loser > 0 ? ($names[$loser] ?? 'a guild') : 'the Army of Darkness';

    $wall = (int) $row['wall'] - 1;
    $db->prepare('INSERT INTO sf_terr_points (season, guild, sieges) VALUES (:s, :g, 1) ON DUPLICATE KEY UPDATE sieges = sieges + 1')
       ->execute([':s' => $season, ':g' => $winner]);
    if ($wall > 0) {
        $db->prepare('UPDATE sf_terr_state SET wall = :w WHERE region = :r')->execute([':w' => $wall, ':r' => $region]);
        sf_terr_log($db, $season, $region, 'siege', $winner, $loser, $wall);
        sf_ew_mail_guild($db, $winner, 'Territory War: siege', "Your guild broke a wall of $name. Walls left: $wall. Win more wars against $lName to take it.");
        if ($loser > 0) sf_ew_mail_guild($db, $loser, 'Territory War: under siege!', "$wName broke a wall of your region $name. Walls left: $wall. Raise the wall in Menu - Territory War.");
        return "$name: wall $wall left";
    }
    sf_terr_tick($db, $season);
    $shield = time() + max(0, (int) sf_terr_setting('terrShieldHours', 24)) * 3600;
    $db->prepare('UPDATE sf_terr_state SET owner = :g, wall = 1, captured_at = :t, shield_until = :s, last_tick = :t2 WHERE region = :r')
       ->execute([':g' => $winner, ':t' => time(), ':s' => $shield, ':t2' => time(), ':r' => $region]);
    $db->prepare('DELETE FROM sf_terr_targets WHERE guild_id = :g OR region = :r')->execute([':g' => $winner, ':r' => $region]);
    $db->prepare('INSERT INTO sf_terr_points (season, guild, captures) VALUES (:s, :g, 1) ON DUPLICATE KEY UPDATE captures = captures + 1')
       ->execute([':s' => $season, ':g' => $winner]);
    sf_terr_log($db, $season, $region, 'capture', $winner, $loser, 1);
    $bonus = implode(', ', array_map(static fn($b) => '+' . $b[1] . $b[2] . ' ' . $b[3], sf_terr_kinds()[$regs[$region][1]][2]));
    sf_ew_mail_guild($db, $winner, 'Territory War: ' . $name . ' is ours!', "Your guild captured $name from $lName. Every member now gets $bonus. Choose the next target in Menu - Territory War.");
    if ($loser > 0) sf_ew_mail_guild($db, $loser, 'Territory War: ' . $name . ' lost', "$wName captured your region $name. Win it back!");
    return "$name captured";
}

/** Raise a region's wall with gold from the guild camp treasury. */
function sf_terr_wall_cost(int $toLevel): int
{
    return (int) max(0, (int) sf_terr_setting('terrWallCost', 50000000) * $toLevel * $toLevel);
}

function sf_terr_raise_wall(PDO $db, array $player, int $region): string
{
    if (!sf_terr_enabled()) return 'Territory War is closed right now.';
    if (!sf_ew_is_leader($player)) return 'Only the guild leader can raise walls.';
    $gid = (int) $player['guild'];
    if (!function_exists('sf_camp_schema')) require_once __DIR__ . '/guild_camp.php';
    sf_camp_schema($db);
    $db->beginTransaction();
    try {
        $season = $db->query("SELECT id FROM sf_terr_seasons WHERE status = 'live' AND ends > UNIX_TIMESTAMP() ORDER BY id DESC LIMIT 1 FOR UPDATE")->fetchColumn();
        if (!$season) { $db->rollBack(); return 'Season ending. Please refresh.'; }
        $st = $db->prepare('SELECT * FROM sf_terr_state WHERE region = :r FOR UPDATE');
        $st->execute([':r' => $region]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        if (!$row || (int) $row['owner'] !== $gid) { $db->rollBack(); return 'Your guild does not own this region.'; }
        $to = (int) $row['wall'] + 1;
        if ($to > sf_terr_max_wall()) { $db->rollBack(); return 'The wall is already at its highest level.'; }
        $cost = sf_terr_wall_cost($to);
        $db->prepare('INSERT IGNORE INTO guild_camp_treasury (guild_id) VALUES (:g)')->execute([':g' => $gid]);
        $up = $db->prepare('UPDATE guild_camp_treasury SET gold = gold - :c WHERE guild_id = :g AND gold >= :c2');
        $up->execute([':c' => $cost, ':c2' => $cost, ':g' => $gid]);
        if ($up->rowCount() !== 1) { $db->rollBack(); return 'The guild treasury needs ' . number_format($cost) . ' gold (members deposit gold in Menu - Guild Camp).'; }
        $db->prepare('UPDATE sf_terr_state SET wall = :w WHERE region = :r')->execute([':w' => $to, ':r' => $region]);
        sf_terr_log($db, (int) $season, $region, 'wall', $gid, 0, $to, 'Raised by ' . $player['name']);
        $db->commit();
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        throw $e;
    }
    return '';
}

/** Total bonus from the regions of the player's guild, for one gm_bonus key. */
function sf_terr_bonus(array $player, string $key): float
{
    if (!sf_terr_enabled()) return 0.0;
    $gid = (int) ($player['guild'] ?? -1);
    $db = $GLOBALS['db'] ?? null;
    if (!($db instanceof PDO)) return 0.0;
    if ($gid < 0 && !empty($player['ID'])) {
        try { $q = $db->prepare('SELECT guild FROM players WHERE ID = :p'); $q->execute([':p' => (int) $player['ID']]); $gid = (int) $q->fetchColumn(); }
        catch (Throwable $e) { return 0.0; }
    }
    if ($gid <= 0) return 0.0;
    if (!isset($GLOBALS['__terr_cache'][$gid])) {
        $sum = [];
        try {
            $st = $db->prepare('SELECT region FROM sf_terr_state WHERE owner = :g');
            $st->execute([':g' => $gid]);
            $kinds = sf_terr_kinds(); $regs = sf_terr_regions();
            $mult = max(0.0, (float) sf_terr_setting('terrBonusMult', 1));
            foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $r) {
                foreach ($kinds[$regs[(int) $r][1] ?? 'war'][2] ?? [] as [$k, $v]) $sum[$k] = ($sum[$k] ?? 0) + $v * $mult;
            }
        } catch (Throwable $e) { $sum = []; }
        $GLOBALS['__terr_cache'][$gid] = $sum;
    }
    return (float) ($GLOBALS['__terr_cache'][$gid][$key] ?? 0.0);
}

/** Keys the territory adds to (so gm_bonus only looks it up for these). */
function sf_terr_keys(): array
{
    $k = [];
    foreach (sf_terr_kinds() as $kind) foreach ($kind[2] as $b) $k[$b[0]] = true;
    return $k;
}

function sf_terr_ranking(PDO $db, int $season, int $limit = 20): array
{
    $st = $db->prepare('SELECT p.guild, p.points, p.captures, p.sieges, g.name FROM sf_terr_points p LEFT JOIN guilds g ON g.ID = p.guild
                        WHERE p.season = :s ORDER BY p.points DESC, p.captures DESC LIMIT ' . max(1, $limit));
    $st->execute([':s' => $season]);
    return $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
}

function sf_terr_recent(PDO $db, int $limit = 20): array
{
    return $db->query('SELECT * FROM sf_terr_log ORDER BY id DESC LIMIT ' . max(1, $limit))->fetchAll(PDO::FETCH_ASSOC) ?: [];
}

/**
 * End the live season when its time is over (or when $force): rewards for the
 * best guilds, then the map resets and a new season starts.
 */
function sf_terr_maybe_end_season(PDO $db, bool $force = false): ?array
{
    $s = sf_terr_season($db);
    if (!$force && (int) $s['ends'] > time()) return null;
    if (!function_exists('sf_chest_give')) require_once __DIR__ . '/chests.php';
    sf_chest_schema($db);
    $db->beginTransaction();
    try {
        $lock = $db->prepare("UPDATE sf_terr_seasons SET status = 'ending' WHERE id = :i AND status = 'live'");
        $lock->execute([':i' => (int) $s['id']]);
        if ($lock->rowCount() !== 1) { $db->rollBack(); return null; }
        sf_terr_tick($db, (int) $s['id']);
        $rank = sf_terr_ranking($db, (int) $s['id'], 50);
        $prize = [
            1 => ['dragon', (int) sf_terr_setting('terrPrize1Dragon', 3), (int) sf_terr_setting('terrPrize1War', 40)],
            2 => ['dragon', (int) sf_terr_setting('terrPrize2Dragon', 1), (int) sf_terr_setting('terrPrize2War', 25)],
            3 => ['dragon', 0, (int) sf_terr_setting('terrPrize3War', 15)],
        ];
        $joinWar = (int) sf_terr_setting('terrPrizeJoinWar', 5);
        $res = [];
        foreach ($rank as $i => $g) {
            $pos = $i + 1;
            [$c, $dragon, $war] = $prize[$pos] ?? ['war', 0, $joinWar];
            if ((float) $g['points'] <= 0 && (int) $g['captures'] === 0) continue;
            $m = $db->prepare('SELECT ID FROM players WHERE guild = :g');
            $m->execute([':g' => (int) $g['guild']]);
            foreach (sf_ew_real_players($db, $m->fetchAll(PDO::FETCH_COLUMN)) as $pid) {
                if ($dragon > 0) sf_chest_give($db, (int) $pid, 'dragon', $dragon, 'territory', 's' . $s['id'] . ':d');
                if ($war > 0) sf_chest_give($db, (int) $pid, 'war', $war, 'territory', 's' . $s['id'] . ':w');
            }
            sf_ew_mail_guild($db, (int) $g['guild'], 'Territory War: season over',
                'The season ended. Your guild finished #' . $pos . ' with ' . number_format((float) $g['points']) . ' points. Every member got '
                . ($dragon ? $dragon . ' Dragon Chest(s) and ' : '') . $war . ' War Chests (Menu - Chests).');
            $res[] = ['pos' => $pos, 'guild' => (int) $g['guild'], 'name' => $g['name'], 'points' => (float) $g['points']];
        }
        $db->prepare("UPDATE sf_terr_seasons SET status = 'done', results = :r, ends = LEAST(ends, :t) WHERE id = :i")
           ->execute([':r' => json_encode($res), ':t' => time(), ':i' => (int) $s['id']]);
        foreach (sf_terr_regions() as $id => $_) {
            $db->prepare('UPDATE sf_terr_state SET owner = 0, wall = :w, captured_at = 0, shield_until = 0, last_tick = :t WHERE region = :r')
               ->execute([':w' => sf_terr_neutral_wall($id), ':t' => time(), ':r' => $id]);
        }
        $db->exec('DELETE FROM sf_terr_targets');
        $db->commit();
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        throw $e;
    }
    sf_terr_season($db);
    return $res;
}

/** A stable colour per guild for the map. */
function sf_terr_color(int $gid): string
{
    if ($gid <= 0) return '#334155';
    $h = (int) (fmod($gid * 137.508, 360));
    return "hsl($h 65% 45%)";
}

}
