<?php
/**
 * sf/crafting.php — THE FORGE (crafting, 2026-12)
 *
 *  · Dismantle items from the backpack into materials:
 *      normal → Common Essence · epic → Epic Essence · legendary → Legendary
 *      Essence (and a chance of a Dragon Scale) · set piece → Dragon Scales.
 *  · Forge: an epic item of the type you choose (for your class).
 *  · Fuse: three epic items of the same type → one legendary of that type.
 *  · Dragon Forge: a set piece you are missing, from Dragon Scales.
 *  · Reforge: new attributes for an epic / legendary item (same look).
 *  · Transmute: trade lower materials up (e.g. 20 Common → 1 Epic Essence).
 *
 * Materials live in sf_craft_mats (web only — the game does not know them).
 * Results go into the backpack, or Storage when it is full.
 * Costs: Game Settings → Forge.
 */

declare(strict_types=1);

require_once __DIR__ . '/economy_web.php';
require_once __DIR__ . '/item_sets.php';

if (!function_exists('sf_craft_mats_def')) {

function sf_craft_setting(string $k, $default) { return $GLOBALS[$k] ?? $default; }
function sf_craft_enabled(): bool { return (bool) sf_craft_setting('craftEnabled', true); }

function sf_craft_mats_def(): array
{
    return [
        'common'    => ['Common Essence',    '⚪', '#94a3b8'],
        'epic'      => ['Epic Essence',      '🟣', '#c084fc'],
        'legendary' => ['Legendary Essence', '🟠', '#fb923c'],
        'scale'     => ['Dragon Scale',      '🐉', '#f43f5e'],
    ];
}

function sf_craft_schema(PDO $db): void
{
    static $done = false;
    if ($done) return;
    sf_ew_schema($db);
    $db->exec("CREATE TABLE IF NOT EXISTS sf_craft_mats (
        player_id INT NOT NULL, mat VARCHAR(12) NOT NULL, qty BIGINT NOT NULL DEFAULT 0, PRIMARY KEY (player_id, mat)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $db->exec("CREATE TABLE IF NOT EXISTS sf_craft_log (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY, player_id INT NOT NULL, action VARCHAR(12) NOT NULL,
        text VARCHAR(200) NOT NULL, created INT NOT NULL, KEY k_player (player_id, id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $done = true;
}

function sf_craft_mats(PDO $db, int $pid): array
{
    $out = array_fill_keys(array_keys(sf_craft_mats_def()), 0);
    $st = $db->prepare('SELECT mat, qty FROM sf_craft_mats WHERE player_id = :p');
    $st->execute([':p' => $pid]);
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) if (isset($out[$r['mat']])) $out[$r['mat']] = (int) $r['qty'];
    return $out;
}

/** Change a material; taking fails (false) when there is not enough. */
function sf_craft_change(PDO $db, int $pid, string $mat, int $delta): bool
{
    if ($delta >= 0) {
        $db->prepare('INSERT INTO sf_craft_mats (player_id, mat, qty) VALUES (:p, :m, :q) ON DUPLICATE KEY UPDATE qty = qty + :q2')
           ->execute([':p' => $pid, ':m' => $mat, ':q' => $delta, ':q2' => $delta]);
        return true;
    }
    $st = $db->prepare('UPDATE sf_craft_mats SET qty = qty - :q WHERE player_id = :p AND mat = :m AND qty >= :q2');
    $st->execute([':q' => -$delta, ':q2' => -$delta, ':p' => $pid, ':m' => $mat]);
    return $st->rowCount() === 1;
}

function sf_craft_log(PDO $db, int $pid, string $action, string $text): void
{
    $db->prepare('INSERT INTO sf_craft_log (player_id, action, text, created) VALUES (:p, :a, :t, :c)')
       ->execute([':p' => $pid, ':a' => $action, ':t' => mb_substr($text, 0, 200), ':c' => time()]);
}

/** Gold value of one quest unit at the player's level (for gold costs). */
function sf_craft_unit(int $lvl): int
{
    $lv = max(1, $lvl);
    $mid = (int) floor((($lv * $lv * ($lv * 3 + 7) + $lv * $lv * ($lv * 2 + 7)) / 2 / 9) / 100);
    $cap = (int) floor(max(1, (int) ($GLOBALS['tavernQuestBaseGoldCap'] ?? 10000000)) / 4);
    return max(100, min($mid, $cap));
}

/** What dismantling an item gives: [mat => qty]. */
function sf_craft_yield(array $view): array
{
    if ($view['type'] < 1 || $view['type'] > 10) return [];
    switch ($view['rarity']) {
        case 'set':       return ['scale' => (int) sf_craft_setting('craftSetScales', 3), 'legendary' => 1];
        case 'legendary': return ['legendary' => 1, 'epic' => 2];
        case 'epic':      return ['epic' => 1, 'common' => 2];
        default:          return ['common' => 1];
    }
}

/** A bag item row of this player (bag slots and fortress chest only). */
function sf_craft_bag_item(PDO $db, int $pid, int $itemId): ?array
{
    $st = $db->prepare('SELECT * FROM items WHERE ID = :i AND owner = :p AND ((slot >= 0 AND slot < 5) OR (slot >= 100 AND slot < 1000))');
    $st->execute([':i' => $itemId, ':p' => $pid]);
    return $st->fetch(PDO::FETCH_ASSOC) ?: null;
}

function sf_craft_bag(PDO $db, int $pid): array
{
    $st = $db->prepare('SELECT * FROM items WHERE owner = :p AND ((slot >= 0 AND slot < 5) OR (slot >= 100 AND slot < 1000)) ORDER BY slot');
    $st->execute([':p' => $pid]);
    $out = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) { $v = sf_ew_item_view($r); if ($v['type'] >= 1 && $v['type'] <= 10) $out[] = ['row' => $r, 'view' => $v]; }
    return $out;
}

/** Dismantle one bag item. Returns [error, yield]. */
function sf_craft_dismantle(PDO $db, array $player, int $itemId): array
{
    if (!sf_craft_enabled()) return ['The Forge is closed right now.', []];
    $pid = (int) $player['ID'];
    $row = sf_craft_bag_item($db, $pid, $itemId);
    if (!$row) return ['That item is not in your backpack.', []];
    $v = sf_ew_item_view($row);
    $y = sf_craft_yield($v);
    if (!$y) return ['This item cannot be dismantled.', []];
    if ($v['rarity'] === 'legendary' && random_int(1, 100) <= (int) sf_craft_setting('craftLegendScaleChance', 10)) $y['scale'] = ($y['scale'] ?? 0) + 1;
    $db->beginTransaction();
    try {
        $del = $db->prepare('DELETE FROM items WHERE ID = :i AND owner = :p');
        $del->execute([':i' => $itemId, ':p' => $pid]);
        if ($del->rowCount() !== 1) { $db->rollBack(); return ['That item is not in your backpack.', []]; }
        foreach ($y as $m => $q) sf_craft_change($db, $pid, $m, $q);
        $db->prepare('UPDATE players SET renew = 1 WHERE ID = :p')->execute([':p' => $pid]);
        sf_craft_log($db, $pid, 'dismantle', 'Dismantled ' . $v['name']);
        $db->commit();
    } catch (Throwable $e) { if ($db->inTransaction()) $db->rollBack(); throw $e; }
    return ['', $y];
}

/** Costs of the recipes (materials + gold in quest units). */
function sf_craft_recipes(): array
{
    return [
        'forge'   => ['Forge an epic item',      ['epic' => (int) sf_craft_setting('craftForgeEpic', 6)], (int) sf_craft_setting('craftForgeGoldUnits', 2)],
        'fuse'    => ['Fuse 3 epics → legendary', ['legendary' => (int) sf_craft_setting('craftFuseLegend', 2)], (int) sf_craft_setting('craftFuseGoldUnits', 5)],
        'dragon'  => ['Dragon Forge: set piece',  ['scale' => (int) sf_craft_setting('craftSetScaleCost', 12), 'legendary' => (int) sf_craft_setting('craftSetLegendCost', 4)], (int) sf_craft_setting('craftSetGoldUnits', 20)],
        'reforge' => ['Reforge attributes',       ['epic' => 2], (int) sf_craft_setting('craftReforgeGoldUnits', 1)],
    ];
}

/** Transmute ladder: from => [to, how many from for one to]. */
function sf_craft_transmutes(): array
{
    return [
        'common'    => ['epic', (int) sf_craft_setting('craftT1', 20)],
        'epic'      => ['legendary', (int) sf_craft_setting('craftT2', 8)],
        'legendary' => ['scale', (int) sf_craft_setting('craftT3', 5)],
    ];
}

/** Take the materials + gold of a recipe. Must run in a transaction. Returns '' or an error. */
function sf_craft_pay(PDO $db, array $player, string $recipe, array $extraMats = []): string
{
    $pid = (int) $player['ID'];
    [, $mats, $units] = sf_craft_recipes()[$recipe];
    foreach ($extraMats as $m => $q) $mats[$m] = ($mats[$m] ?? 0) + $q;
    $defs = sf_craft_mats_def();
    foreach ($mats as $m => $q) if ($q > 0 && !sf_craft_change($db, $pid, $m, -$q)) return 'You need ' . $q . ' ' . $defs[$m][0] . '.';
    $gold = $units * sf_craft_unit((int) $player['lvl']);
    if ($gold > 0 && !sf_ew_change($db, $pid, 'gold', -$gold)) return 'You need ' . number_format($gold) . ' gold.';
    return '';
}

function sf_craft_player_item_class(int $class): int
{
    return $class === 2 ? 2 : (in_array($class, [3, 4], true) ? 3 : 1);
}

/** Forge an epic item of a chosen type. */
function sf_craft_forge(PDO $db, array $player, int $type): array
{
    if (!sf_craft_enabled()) return ['The Forge is closed right now.', null];
    $pid = (int) $player['ID']; $class = max(1, (int) $player['class']);
    if ($type < 1 || $type > 10 || ($type === 2 && $class !== 1)) return ['Choose an item type your class can wear.', null];
    sf_sets_load_game_classes();
    $db->beginTransaction();
    try {
        if (($err = sf_craft_pay($db, $player, 'forge')) !== '') { $db->rollBack(); return [$err, null]; }
        $item = Item::genItem($type, max(26, (int) $player['lvl']), $class, 100, 0, 'dungeon', false);
        $item['value_mush'] = 0;
        $where = sf_ew_give_item($db, $pid, $item, 'forge', 'Forged');
        $v = sf_ew_item_view($item);
        sf_craft_log($db, $pid, 'forge', 'Forged ' . $v['name']);
        $db->commit();
        return ['', ['view' => $v, 'where' => $where]];
    } catch (Throwable $e) { if ($db->inTransaction()) $db->rollBack(); throw $e; }
}

/** Fuse three epic bag items of the same type into one legendary of that type. */
function sf_craft_fuse(PDO $db, array $player, array $itemIds): array
{
    if (!sf_craft_enabled()) return ['The Forge is closed right now.', null];
    $pid = (int) $player['ID'];
    $itemIds = array_values(array_unique(array_map('intval', $itemIds)));
    if (count($itemIds) !== 3) return ['Choose exactly three epic items of the same type.', null];
    $rows = [];
    foreach ($itemIds as $id) { $r = sf_craft_bag_item($db, $pid, $id); if (!$r) return ['An item is not in your backpack any more.', null]; $rows[] = $r; }
    $views = array_map('sf_ew_item_view', $rows);
    $type = $views[0]['type'];
    foreach ($views as $v) {
        if ($v['rarity'] !== 'epic') return ['Only epic items can be fused.', null];
        if ($v['type'] !== $type) return ['All three items must be the same type (' . $views[0]['type_name'] . ').', null];
    }
    sf_sets_load_game_classes();
    $class = max(1, (int) $player['class']);
    $db->beginTransaction();
    try {
        foreach ($itemIds as $id) {
            $d = $db->prepare('DELETE FROM items WHERE ID = :i AND owner = :p');
            $d->execute([':i' => $id, ':p' => $pid]);
            if ($d->rowCount() !== 1) { $db->rollBack(); return ['An item is not in your backpack any more.', null]; }
        }
        if (($err = sf_craft_pay($db, $player, 'fuse')) !== '') { $db->rollBack(); return [$err, null]; }
        /* Same class as the epics that went in (accessories: the player's class). */
        $useClass = $type <= 7 ? max(1, $views[0]['class']) : $class;
        $item = Item::genLegendaryItem($type, (int) $player['lvl'], $useClass);
        $where = sf_ew_give_item($db, $pid, $item, 'forge', 'Fused');
        $v = sf_ew_item_view($item);
        sf_craft_log($db, $pid, 'fuse', 'Fused 3 epic ' . $views[0]['type_name'] . 's into ' . $v['name']);
        $db->commit();
        return ['', ['view' => $v, 'where' => $where]];
    } catch (Throwable $e) { if ($db->inTransaction()) $db->rollBack(); throw $e; }
}

/** Dragon Forge: a piece of the set (the type chosen). */
function sf_craft_dragon(PDO $db, array $player, int $type): array
{
    if (!sf_craft_enabled()) return ['The Forge is closed right now.', null];
    $pid = (int) $player['ID'];
    $defs = sf_sets_defs(); $key = (string) array_key_first($defs);
    if (!isset($defs[$key]['pieces'][$type])) return ['The set has no such piece.', null];
    $db->beginTransaction();
    try {
        if (($err = sf_craft_pay($db, $player, 'dragon')) !== '') { $db->rollBack(); return [$err, null]; }
        $item = sf_sets_make_piece($key, $type, (int) $player['lvl']);
        if (!$item) { $db->rollBack(); return ['The forge failed. Nothing was spent.', null]; }
        $where = sf_ew_give_item($db, $pid, $item, 'forge', 'Dragon Forge');
        $v = sf_ew_item_view($item);
        sf_craft_log($db, $pid, 'dragon', 'Forged ' . $v['name']);
        $db->commit();
        return ['', ['view' => $v, 'where' => $where]];
    } catch (Throwable $e) { if ($db->inTransaction()) $db->rollBack(); throw $e; }
}

/** Reforge: new attribute values for an epic/legendary/set bag item; look, gem and upgrades stay. */
function sf_craft_reforge(PDO $db, array $player, int $itemId): array
{
    if (!sf_craft_enabled()) return ['The Forge is closed right now.', null];
    $pid = (int) $player['ID'];
    $row = sf_craft_bag_item($db, $pid, $itemId);
    if (!$row) return ['That item is not in your backpack.', null];
    $v = sf_ew_item_view($row);
    if (!in_array($v['rarity'], ['epic', 'legendary', 'set'], true)) return ['Only epic, legendary and set items can be reforged.', null];
    sf_sets_load_game_classes();
    $cls = $v['type'] <= 7 ? max(1, $v['class']) : max(1, (int) $player['class']);
    $fresh = $v['rarity'] === 'epic'
        ? Item::genItem($v['type'], max(26, (int) $player['lvl']), $cls, 100, 0, 'dungeon', false)
        : Item::genLegendaryItem($v['type'], (int) $player['lvl'], $cls);
    $extra = $v['rarity'] === 'epic' ? [] : ['legendary' => 1];
    $db->beginTransaction();
    try {
        if (($err = sf_craft_pay($db, $player, 'reforge', $extra)) !== '') { $db->rollBack(); return [$err, null]; }
        $db->prepare('UPDATE items SET dmg_min = :dn, dmg_max = :dx, a1 = :a1, a2 = :a2, a3 = :a3, a4 = :a4, a5 = :a5, a6 = :a6 WHERE ID = :i AND owner = :p')
           ->execute([':dn' => (int) $fresh['dmg_min'], ':dx' => (int) $fresh['dmg_max'], ':a1' => (int) $fresh['a1'], ':a2' => (int) $fresh['a2'],
                      ':a3' => (int) $fresh['a3'], ':a4' => (int) $fresh['a4'], ':a5' => (int) $fresh['a5'], ':a6' => (int) $fresh['a6'], ':i' => $itemId, ':p' => $pid]);
        $db->prepare('UPDATE players SET renew = 1 WHERE ID = :p')->execute([':p' => $pid]);
        sf_craft_log($db, $pid, 'reforge', 'Reforged ' . $v['name']);
        $db->commit();
    } catch (Throwable $e) { if ($db->inTransaction()) $db->rollBack(); throw $e; }
    $new = sf_craft_bag_item($db, $pid, $itemId);
    return ['', ['view' => sf_ew_item_view($new ?: $row), 'old' => $v]];
}

/** Transmute $times batches of one material up the ladder. */
function sf_craft_transmute(PDO $db, int $pid, string $from, int $times): string
{
    $t = sf_craft_transmutes();
    if (!isset($t[$from])) return 'Unknown material.';
    $times = max(1, min(1000, $times));
    [$to, $n] = $t[$from];
    $db->beginTransaction();
    try {
        if (!sf_craft_change($db, $pid, $from, -$n * $times)) { $db->rollBack(); return 'You need ' . ($n * $times) . ' ' . sf_craft_mats_def()[$from][0] . '.'; }
        sf_craft_change($db, $pid, $to, $times);
        sf_craft_log($db, $pid, 'transmute', 'Transmuted ' . ($n * $times) . ' ' . sf_craft_mats_def()[$from][0] . ' into ' . $times . ' ' . sf_craft_mats_def()[$to][0]);
        $db->commit();
    } catch (Throwable $e) { if ($db->inTransaction()) $db->rollBack(); throw $e; }
    return '';
}

function sf_craft_history(PDO $db, int $pid, int $limit = 15): array
{
    $st = $db->prepare('SELECT * FROM sf_craft_log WHERE player_id = :p ORDER BY id DESC LIMIT ' . max(1, $limit));
    $st->execute([':p' => $pid]);
    return $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
}

}
