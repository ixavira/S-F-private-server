<?php
/**
 * sf/chests.php — CHESTS (2026-12)
 *
 * Players collect chests and open them on Menu → Chests. Each chest rolls one
 * reward from its loot table: resources, an epic item, a legendary item, a
 * legendary SET piece (sf/item_sets.php) or — from a War Chest — a Dragon Chest.
 *
 * Sources:
 *   · Guild wars: every member of the winning guild gets N War Chests
 *     (sf_chest_award_guild_war, called from req.php `groupgetbattle`).
 *   · Admin → Chests (give to a player or a whole guild).
 *
 * Fairness:
 *   · The odds shown on the page are computed from the same table that rolls.
 *   · Pity: after N openings without a top reward the next one is guaranteed.
 *   · Rewards are rolled on the server; the page only shows the result.
 *   · Items go into the backpack, or into Storage when the backpack is full,
 *     so opening never fails or rerolls because of a full bag.
 *
 * Numbers: Admin → Game Settings → Chests.
 */

declare(strict_types=1);

require_once __DIR__ . '/economy_web.php';
require_once __DIR__ . '/item_sets.php';

if (!function_exists('sf_chest_types')) {

function sf_chest_setting(string $k, $default)
{
    return $GLOBALS[$k] ?? $default;
}

function sf_chests_enabled(): bool
{
    return (bool) sf_chest_setting('chestsEnabled', true);
}

/** Rarity order (higher = better) and colors used by the page. */
function sf_chest_rarities(): array
{
    return [
        'common'    => [1, 'Common',    '#94a3b8'],
        'rare'      => [2, 'Rare',      '#60a5fa'],
        'epic'      => [3, 'Epic',      '#c084fc'],
        'legendary' => [4, 'Legendary', '#fb923c'],
        'set'       => [5, 'Set piece', '#f43f5e'],
    ];
}

/**
 * Chest types. Loot entry: key => [kind, weight setting, default weight, rarity, min, max]
 *   kind = a resource key (sf_ew_resources), or 'epic', 'legendary', 'set', 'chest:<type>'.
 *   Resource amounts: gold = quest-gold units (one unit ≈ one tavern quest step at the
 *   player's level); metal/arcane/wood/stone/soul = × player level; others = plain.
 */
function sf_chest_types(): array
{
    return [
        'war' => [
            'name' => 'War Chest', 'icon' => '⚔️', 'color' => '#f59e0b',
            'about' => 'Won by every member of a guild that wins a guild war.',
            'pity' => ['chestWarPity', 40, 'legendary', 'legendary'],   // after N opens without legendary+, give a legendary item
            'loot' => [
                'gold'      => ['gold',      'chestWarWGold',   260, 'common',    4, 12],
                'metal'     => ['metal',     'chestWarWMetal',   90, 'common',   20, 60],
                'arcane'    => ['arcane',    'chestWarWArcane',  70, 'common',    3, 10],
                'wood'      => ['wood',      'chestWarWWood',    80, 'common',   80, 200],
                'stone'     => ['stone',     'chestWarWStone',   80, 'common',   80, 200],
                'soul'      => ['soul',      'chestWarWSoul',    60, 'common',   50, 150],
                'hourglass' => ['hourglass', 'chestWarWHour',   110, 'rare',      5, 20],
                'mush'      => ['mush',      'chestWarWMush',    90, 'rare',      3, 10],
                'luckycoin' => ['luckycoin', 'chestWarWLucky',   60, 'rare',      1, 3],
                'epic'      => ['epic',      'chestWarWEpic',    70, 'epic',      1, 1],
                'legendary' => ['legendary', 'chestWarWLegend',  12, 'legendary', 1, 1],
                'dragon'    => ['chest:dragon', 'chestWarWDragon', 8, 'legendary', 1, 1],
                'set'       => ['set',       'chestWarWSet',      3, 'set',       1, 1],
            ],
        ],
        'dragon' => [
            'name' => 'Dragon Chest', 'icon' => '🐉', 'color' => '#ef4444',
            'about' => 'A rare jackpot found inside War Chests. Much better odds for legendary and set pieces.',
            'pity' => ['chestDragonPity', 8, 'set', 'set'],               // after N opens without a set piece, give one
            'loot' => [
                'gold'      => ['gold',      'chestDragonWGold',   150, 'rare',     30, 60],
                'mush'      => ['mush',      'chestDragonWMush',   100, 'rare',     20, 50],
                'hourglass' => ['hourglass', 'chestDragonWHour',    80, 'rare',     30, 80],
                'epic'      => ['epic',      'chestDragonWEpic',   200, 'epic',      1, 1],
                'legendary' => ['legendary', 'chestDragonWLegend', 300, 'legendary', 1, 1],
                'set'       => ['set',       'chestDragonWSet',    170, 'set',       1, 1],
            ],
        ],
    ];
}

/** Loot table with the current weights (Game Settings) and odds in %. */
function sf_chest_table(string $chest): array
{
    $def = sf_chest_types()[$chest] ?? null;
    if ($def === null) return [];
    $rows = []; $sum = 0;
    foreach ($def['loot'] as $key => [$kind, $wk, $wd, $rar, $min, $max]) {
        $w = max(0, (int) sf_chest_setting($wk, $wd));
        if ($w <= 0) continue;
        $rows[$key] = ['kind' => $kind, 'weight' => $w, 'rarity' => $rar, 'min' => $min, 'max' => $max];
        $sum += $w;
    }
    foreach ($rows as &$r) $r['pct'] = $sum > 0 ? $r['weight'] * 100 / $sum : 0;
    return $rows;
}

function sf_chest_schema(PDO $db): void
{
    static $done = false;
    if ($done) return;
    sf_ew_schema($db);
    $db->exec("CREATE TABLE IF NOT EXISTS sf_chest_inv (
        player_id INT NOT NULL, chest VARCHAR(20) NOT NULL, qty INT NOT NULL DEFAULT 0,
        PRIMARY KEY (player_id, chest)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $db->exec("CREATE TABLE IF NOT EXISTS sf_chest_grants (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        source VARCHAR(20) NOT NULL, ref VARCHAR(64) NOT NULL, player_id INT NOT NULL,
        chest VARCHAR(20) NOT NULL, qty INT NOT NULL, created INT NOT NULL,
        UNIQUE KEY u_grant (source, ref, player_id, chest), KEY k_player (player_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $db->exec("CREATE TABLE IF NOT EXISTS sf_chest_opens (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        player_id INT NOT NULL, player_name VARCHAR(40) NOT NULL DEFAULT '',
        chest VARCHAR(20) NOT NULL, reward VARCHAR(20) NOT NULL, label VARCHAR(160) NOT NULL,
        rarity VARCHAR(12) NOT NULL, amount BIGINT NOT NULL DEFAULT 0, item_json TEXT NULL,
        pity TINYINT NOT NULL DEFAULT 0, created INT NOT NULL,
        KEY k_player (player_id, id), KEY k_rarity (rarity, id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $db->exec("CREATE TABLE IF NOT EXISTS sf_chest_pity (
        player_id INT NOT NULL, chest VARCHAR(20) NOT NULL, misses INT NOT NULL DEFAULT 0,
        PRIMARY KEY (player_id, chest)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $done = true;
}

function sf_chest_inventory(PDO $db, int $pid): array
{
    $out = array_fill_keys(array_keys(sf_chest_types()), 0);
    $st = $db->prepare('SELECT chest, qty FROM sf_chest_inv WHERE player_id = :p');
    $st->execute([':p' => $pid]);
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) if (isset($out[$r['chest']])) $out[$r['chest']] = (int) $r['qty'];
    return $out;
}

function sf_chest_pity_left(PDO $db, int $pid, string $chest): int
{
    $def = sf_chest_types()[$chest] ?? null;
    if (!$def) return 0;
    $need = max(1, (int) sf_chest_setting($def['pity'][0], $def['pity'][1]));
    $st = $db->prepare('SELECT misses FROM sf_chest_pity WHERE player_id = :p AND chest = :c');
    $st->execute([':p' => $pid, ':c' => $chest]);
    return max(1, $need - (int) $st->fetchColumn());
}

/**
 * Add chests. $source + $ref make the grant unique: the same guild war can never
 * give its chests twice. Returns true when added.
 */
function sf_chest_give(PDO $db, int $pid, string $chest, int $qty, string $source, string $ref): bool
{
    if ($qty <= 0 || !isset(sf_chest_types()[$chest])) return false;
    $ins = $db->prepare('INSERT IGNORE INTO sf_chest_grants (source, ref, player_id, chest, qty, created) VALUES (:s, :r, :p, :c, :q, :t)');
    $ins->execute([':s' => $source, ':r' => $ref, ':p' => $pid, ':c' => $chest, ':q' => $qty, ':t' => time()]);
    if ($ins->rowCount() !== 1) return false;
    $db->prepare('INSERT INTO sf_chest_inv (player_id, chest, qty) VALUES (:p, :c, :q) ON DUPLICATE KEY UPDATE qty = qty + :q2')
       ->execute([':p' => $pid, ':c' => $chest, ':q' => $qty, ':q2' => $qty]);
    return true;
}

/**
 * Guild war won → every member of the winning guild gets War Chests.
 * Called inside req.php's guild-battle transaction (no DDL here: the schema is
 * created before that transaction starts). Returns how many players got chests.
 */
function sf_chest_award_guild_war(PDO $db, int $winnerGuild, int $fightRef, bool $winnerAttacked): int
{
    if (!sf_chests_enabled() || $winnerGuild <= 0) return 0;
    $qty = max(0, (int) sf_chest_setting('chestWarPerWin', 20));
    if ($qty <= 0) return 0;
    $onlyFighters = (bool) sf_chest_setting('chestWarOnlyFighters', false);
    $sql = 'SELECT ID FROM players WHERE guild = :g';
    if ($onlyFighters) $sql .= $winnerAttacked ? ' AND (guild_fight & 1) = 1' : ' AND (guild_fight & 2) = 2';
    $st = $db->prepare($sql);
    $st->execute([':g' => $winnerGuild]);
    $n = 0;
    foreach (sf_ew_real_players($db, $st->fetchAll(PDO::FETCH_COLUMN)) as $pid) {
        if (sf_chest_give($db, (int) $pid, 'war', $qty, 'guildwar', $winnerGuild . ':' . $fightRef)) $n++;
    }
    return $n;
}

/** Pick one loot key by weight. */
function sf_chest_roll(array $table): string
{
    $sum = array_sum(array_column($table, 'weight'));
    $r = random_int(1, max(1, $sum));
    foreach ($table as $key => $row) { $r -= $row['weight']; if ($r <= 0) return $key; }
    return (string) array_key_first($table);
}

/** Set piece for this player: a missing piece if possible (setting), else any piece. */
function sf_chest_pick_set_piece(PDO $db, int $pid): ?array
{
    $defs = sf_sets_defs();
    if (!$defs || !sf_sets_enabled()) return null;
    $key = (string) array_rand($defs);
    $types = array_keys($defs[$key]['pieces']);
    if ((bool) sf_chest_setting('chestSetPreferMissing', true)) {
        $st = $db->prepare('SELECT type, item_id FROM items WHERE owner = :p');
        $st->execute([':p' => $pid]);
        $rows = $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
        foreach (sf_ew_storage($db, $pid) as $s) $rows[] = (array) json_decode((string) $s['item_json'], true);
        $have = sf_sets_count($rows)[$key]['types'] ?? [];
        $missing = array_values(array_diff($types, array_keys($have)));
        if ($missing) $types = $missing;
    }
    return [$key, $types[array_rand($types)]];
}

/** Random equipment type the class can wear (shields only for warriors). */
function sf_chest_item_type(int $class): int
{
    $types = [1, 3, 4, 5, 6, 7, 8, 9, 10];
    if ($class === 1) $types[] = 2;
    return $types[array_rand($types)];
}

/**
 * Turn one loot row into a real reward for the player and apply it.
 * Returns ['reward','label','rarity','amount','item'(row|null),'where'(bag|storage|'')].
 */
function sf_chest_apply(PDO $db, array $player, string $key, array $row): array
{
    $pid = (int) $player['ID'];
    $lvl = max(1, (int) $player['lvl']);
    $class = max(1, (int) $player['class']);
    $kind = $row['kind'];
    $res = sf_ew_resources();
    $out = ['reward' => $key, 'label' => '', 'rarity' => $row['rarity'], 'amount' => 0, 'item' => null, 'where' => ''];

    if (isset($res[$kind])) {
        $roll = random_int((int) $row['min'], (int) $row['max']);
        if ($kind === 'gold') {
            $unit = (int) floor(Account::getEconomyGoldUnit($lvl, (float) ($GLOBALS['goldbonus'] ?? 1)) / 100);
            $amount = max(1, $unit * $roll);
        } elseif (in_array($kind, ['metal', 'arcane', 'wood', 'stone', 'soul'], true)) {
            $amount = $lvl * $roll;
        } else {
            $amount = $roll;
        }
        if (!sf_ew_change($db, $pid, $kind, $amount)) {
            /* No fortress / underworld yet: pay the same value in gold instead. */
            $unit = (int) floor(Account::getEconomyGoldUnit($lvl, (float) ($GLOBALS['goldbonus'] ?? 1)) / 100);
            $kind = 'gold'; $amount = max(1, $unit * 3);
            sf_ew_change($db, $pid, 'gold', $amount);
        }
        $out['reward'] = $kind;
        $out['amount'] = $amount;
        $out['label'] = number_format($amount) . ' ' . $res[$kind][0];
        return $out;
    }

    if (str_starts_with($kind, 'chest:')) {
        $c = substr($kind, 6);
        $db->prepare('INSERT INTO sf_chest_inv (player_id, chest, qty) VALUES (:p, :c, 1) ON DUPLICATE KEY UPDATE qty = qty + 1')
           ->execute([':p' => $pid, ':c' => $c]);
        $out['label'] = sf_chest_types()[$c]['name'] ?? 'Chest';
        $out['amount'] = 1;
        return $out;
    }

    sf_sets_load_game_classes();
    $item = null;
    if ($kind === 'set') {
        $pick = sf_chest_pick_set_piece($db, $pid);
        if ($pick) $item = sf_sets_make_piece($pick[0], (int) $pick[1], $lvl);
        if ($item === null) { $kind = 'legendary'; $out['rarity'] = 'legendary'; }
    }
    if ($kind === 'legendary') {
        $item = Item::genLegendaryItem(sf_chest_item_type($class), $lvl, $class);
    } elseif ($kind === 'epic') {
        $item = Item::genItem(sf_chest_item_type($class), max(26, $lvl), $class, 100, 0, 'dungeon', false);
    }
    if (!is_array($item)) return $out;
    $item['value_mush'] = ((int) ($item['value_mush'] ?? 0)) - (((int) ($item['value_mush'] ?? 0)) % 256); // no mushroom sell value
    $view = sf_ew_item_view($item);
    $out['item'] = $item;
    $out['label'] = $view['name'];
    $out['where'] = sf_ew_give_item($db, $pid, $item, 'chest', $view['name']);
    return $out;
}

/**
 * Open $count chests of one type. Returns ['ok'=>bool,'error'=>string,'results'=>[...]].
 * Runs in one transaction: chests are only spent if every reward was given.
 */
function sf_chest_open(PDO $db, array $player, string $chest, int $count): array
{
    $pid = (int) $player['ID'];
    $types = sf_chest_types();
    if (!sf_chests_enabled()) return ['ok' => false, 'error' => 'Chests are closed right now.', 'results' => []];
    if (!isset($types[$chest])) return ['ok' => false, 'error' => 'Unknown chest.', 'results' => []];
    $count = max(1, min(10, $count));
    $table = sf_chest_table($chest);
    if (!$table) return ['ok' => false, 'error' => 'This chest has no rewards set.', 'results' => []];
    [$pityKey, $pityDef, $pityRarity, $pityGive] = $types[$chest]['pity'];
    $pityNeed = max(1, (int) sf_chest_setting($pityKey, $pityDef));
    $rank = sf_chest_rarities();
    sf_sets_load_game_classes();

    $ac = function_exists('sf_ac_external_begin') ? sf_ac_external_begin($db, $pid, 'webshop.chests', ['chest' => $chest, 'n' => $count]) : null;
    $results = [];
    try {
        $db->beginTransaction();
        $st = $db->prepare('UPDATE sf_chest_inv SET qty = qty - :n WHERE player_id = :p AND chest = :c AND qty >= :n2');
        $st->execute([':n' => $count, ':n2' => $count, ':p' => $pid, ':c' => $chest]);
        if ($st->rowCount() !== 1) {
            $db->rollBack();
            if (function_exists('sf_ac_external_finish')) sf_ac_external_finish($db, $ac, 'skipped');
            return ['ok' => false, 'error' => 'You do not have that many ' . $types[$chest]['name'] . 's.', 'results' => []];
        }
        $pq = $db->prepare('SELECT misses FROM sf_chest_pity WHERE player_id = :p AND chest = :c FOR UPDATE');
        $pq->execute([':p' => $pid, ':c' => $chest]);
        $misses = (int) $pq->fetchColumn();

        $logIns = $db->prepare('INSERT INTO sf_chest_opens (player_id, player_name, chest, reward, label, rarity, amount, item_json, pity, created)
                                VALUES (:p, :n, :c, :r, :l, :ra, :a, :j, :pi, :t)');
        for ($i = 0; $i < $count; $i++) {
            $forced = $misses + 1 >= $pityNeed;
            if ($forced) {
                $key = $pityGive;
                $row = $table[$key] ?? ['kind' => $pityGive, 'rarity' => $pityGive, 'min' => 1, 'max' => 1, 'weight' => 0];
            } else {
                $key = sf_chest_roll($table);
                $row = $table[$key];
            }
            $r = sf_chest_apply($db, $player, $key, $row);
            $r['pity'] = $forced;
            $hit = ($rank[$r['rarity']][0] ?? 0) >= ($rank[$pityRarity][0] ?? 99);
            $misses = $hit ? 0 : $misses + 1;
            $logIns->execute([':p' => $pid, ':n' => mb_substr((string) $player['name'], 0, 40), ':c' => $chest,
                ':r' => mb_substr($r['reward'], 0, 20), ':l' => mb_substr($r['label'], 0, 160), ':ra' => $r['rarity'],
                ':a' => (int) $r['amount'], ':j' => $r['item'] ? json_encode($r['item']) : null, ':pi' => $forced ? 1 : 0, ':t' => time()]);
            $results[] = $r;
        }
        $db->prepare('INSERT INTO sf_chest_pity (player_id, chest, misses) VALUES (:p, :c, :m) ON DUPLICATE KEY UPDATE misses = :m2')
           ->execute([':p' => $pid, ':c' => $chest, ':m' => $misses, ':m2' => $misses]);
        $db->commit();
        if (function_exists('sf_ac_external_finish')) sf_ac_external_finish($db, $ac, 'ok');
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        if (function_exists('sf_ac_external_finish')) sf_ac_external_finish($db, $ac, 'failed');
        throw $e;
    }
    return ['ok' => true, 'error' => '', 'results' => $results];
}

/** Recent best rewards on the whole server (for the live feed). */
function sf_chest_feed(PDO $db, int $limit = 12): array
{
    $st = $db->prepare("SELECT player_name, chest, label, rarity, item_json, created FROM sf_chest_opens
                        WHERE rarity IN ('legendary', 'set') ORDER BY id DESC LIMIT " . max(1, min(50, $limit)));
    $st->execute();
    return $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
}

function sf_chest_history(PDO $db, int $pid, int $limit = 30): array
{
    $st = $db->prepare('SELECT * FROM sf_chest_opens WHERE player_id = :p ORDER BY id DESC LIMIT ' . max(1, min(100, $limit)));
    $st->execute([':p' => $pid]);
    return $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
}

/** Where this player's chests came from (latest first). */
function sf_chest_grants(PDO $db, int $pid, int $limit = 10): array
{
    $st = $db->prepare('SELECT * FROM sf_chest_grants WHERE player_id = :p ORDER BY id DESC LIMIT ' . max(1, min(50, $limit)));
    $st->execute([':p' => $pid]);
    return $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
}

}
