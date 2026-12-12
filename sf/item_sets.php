<?php
/**
 * sf/item_sets.php — LEGENDARY ITEM SETS (2026-12)
 *
 * A set is a list of item pictures. Wearing several pieces of the same set gives
 * a bonus that grows with the number of pieces worn (tiers).
 *
 * How a piece is recognised:
 *   item type (1 weapon … 10 talisman) + picture number + class.
 *   The picture lives in the client's item bundles (res/sfgame3/assets/…/items),
 *   where the original legendary picture was replaced by the set's own art.
 *   Those pictures are RESERVED: Item::genItem never rolls them as a random
 *   legendary for the set's class (see sf_set_is_reserved_pic), so the only way
 *   to get a piece is a deliberate grant (admin page, later: fusion / market).
 *
 * Where the bonus is applied:
 *   · attributes %  → Player::getPercentStatMultiplier()  (shows on the character
 *                      screen, raises HP, counts in every fight)
 *   · damage %      → gm_bonus('damage')                  (fight damage)
 *
 * Bonus values are Game Settings (group "Legendary sets"), defaults below.
 */

declare(strict_types=1);

if (!function_exists('sf_sets_defs')) {

/** Read a setting from Game Settings, falling back to the default. */
function sf_sets_setting(string $k, $default)
{
    return $GLOBALS[$k] ?? $default;
}

function sf_sets_enabled(): bool
{
    return (bool) sf_sets_setting('setsEnabled', true);
}

/**
 * Every set. `class` = the class whose item pictures are used (1 warrior,
 * 2 mage, 3 scout); accessories (type 8-10) have no class.
 * `pieces` = type => picture number.
 * `tiers`  = pieces worn => [setting key for attributes %, default, setting key for damage %, default].
 */
function sf_sets_defs(): array
{
    return [
        'infernal_dragon' => [
            'name'   => 'Infernal Dragon',
            'icon'   => '🐉',
            'rarity' => 'Legendary',
            'class'  => 1,
            'pieces' => [
                1  => 103,  // weapon
                2  => 103,  // shield
                6  => 103,  // helmet
                3  => 106,  // armor
                4  => 107,  // boots
                10 => 107,  // talisman
            ],
            'tiers' => [
                2 => ['setDragon2Stats', 10, 'setDragon2Dmg', 0],
                4 => ['setDragon4Stats', 25, 'setDragon4Dmg', 10],
                6 => ['setDragon6Stats', 50, 'setDragon6Dmg', 25],
            ],
        ],
    ];
}

/** Names of the 10 equipment types, for pages. */
function sf_sets_type_names(): array
{
    return [1 => 'Weapon', 2 => 'Shield', 3 => 'Armor', 4 => 'Boots', 5 => 'Gloves',
            6 => 'Helmet', 7 => 'Belt', 8 => 'Necklace', 9 => 'Ring', 10 => 'Talisman'];
}

/**
 * Split a raw items row (type, item_id) into [type, picture, class].
 * Class is 0 for accessories. Upper bits (gem slot, enchant) are masked off.
 */
function sf_sets_decode(int $rawType, int $rawItemId): array
{
    $type = $rawType & 65535;
    $wire = $rawItemId % 65536;
    if ($wire < 0) $wire += 65536;
    if ($type >= 1 && $type <= 7) {
        return [$type, $wire % 1000, intdiv($wire, 1000) + 1];
    }
    return [$type, $wire, 0];
}

/** Which set (key) a piece belongs to, or null. */
function sf_sets_piece_set(int $type, int $pic, int $class): ?string
{
    foreach (sf_sets_defs() as $key => $set) {
        if (($set['pieces'][$type] ?? null) !== $pic) continue;
        if ($type <= 7 && $class !== (int) $set['class']) continue;
        return $key;
    }
    return null;
}

/**
 * True when this picture must not be rolled as a random legendary.
 * $itmClass is the item class genItem builds for (1/2/3). Accessories are
 * reserved for everyone because they have no class.
 */
function sf_set_is_reserved_pic(int $type, int $pic, int $itmClass): bool
{
    if (!sf_sets_enabled()) return false;
    return sf_sets_piece_set($type, $pic, $type <= 7 ? $itmClass : 0) !== null;
}

/**
 * Count worn pieces per set.
 * $items: list of raw rows (['type'=>..,'item_id'=>..]) or Item objects (raw kept in ->raw).
 * Returns setKey => ['count' => n, 'types' => [type => true]].
 * A type counts once even if two worn items share it (never happens with normal slots).
 */
function sf_sets_count(iterable $items): array
{
    $out = [];
    foreach ($items as $it) {
        $row = is_object($it) ? ($it->raw ?? null) : $it;
        if (!is_array($row) || !isset($row['type'], $row['item_id'])) continue;
        [$type, $pic, $class] = sf_sets_decode((int) $row['type'], (int) $row['item_id']);
        $key = sf_sets_piece_set($type, $pic, $class);
        if ($key === null) continue;
        $out[$key]['types'][$type] = true;
        $out[$key]['count'] = count($out[$key]['types']);
    }
    return $out;
}

/**
 * Bonus for one set at a given number of worn pieces: the highest tier reached.
 * Returns ['stats' => %, 'damage' => %, 'tier' => pieces needed or 0].
 */
function sf_sets_tier_bonus(string $key, int $count): array
{
    $set = sf_sets_defs()[$key] ?? null;
    $best = ['stats' => 0.0, 'damage' => 0.0, 'tier' => 0];
    if ($set === null) return $best;
    foreach ($set['tiers'] as $need => [$sk, $sd, $dk, $dd]) {
        if ($count < $need) continue;
        $best = [
            'stats'  => max(0.0, (float) sf_sets_setting($sk, $sd)),
            'damage' => max(0.0, (float) sf_sets_setting($dk, $dd)),
            'tier'   => (int) $need,
        ];
    }
    return $best;
}

/** Total bonus of all sets for a list of worn items: ['stats' => %, 'damage' => %]. */
function sf_sets_bonus_for_items(iterable $items): array
{
    $tot = ['stats' => 0.0, 'damage' => 0.0];
    if (!sf_sets_enabled()) return $tot;
    foreach (sf_sets_count($items) as $key => $c) {
        $b = sf_sets_tier_bonus($key, (int) $c['count']);
        $tot['stats']  += $b['stats'];
        $tot['damage'] += $b['damage'];
    }
    return $tot;
}

/** Worn items (slots 10-19) of a player, read from the database. */
function sf_sets_worn_rows(PDO $db, int $pid): array
{
    $st = $db->prepare('SELECT type, item_id FROM items WHERE owner = :p AND slot >= 10 AND slot < 20');
    $st->execute([':p' => $pid]);
    return $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
}

/**
 * Set bonus by key for a player row, read from the database once per request.
 * Used by gm_bonus('damage'): fights run in their own request, after equipping.
 */
function sf_sets_player_bonus(array $player, string $key): float
{
    $pid = (int) ($player['ID'] ?? 0);
    $db  = $GLOBALS['db'] ?? null;
    if ($pid <= 0 || !($db instanceof PDO) || !sf_sets_enabled()) return 0.0;
    if (!isset($GLOBALS['__sets_cache'][$pid])) {
        try {
            $GLOBALS['__sets_cache'][$pid] = sf_sets_bonus_for_items(sf_sets_worn_rows($db, $pid));
        } catch (Throwable $e) {
            $GLOBALS['__sets_cache'][$pid] = ['stats' => 0.0, 'damage' => 0.0];
        }
    }
    return (float) ($GLOBALS['__sets_cache'][$pid][$key] ?? 0.0);
}

/**
 * Load the game classes (Item, Player, Account …) outside the game.
 * In the game (req.php) they are already loaded and nothing happens; the admin
 * panel and the web pages need them to build items or read a Player.
 */
function sf_sets_load_game_classes(): void
{
    foreach (['Misc' => 'misc', 'Entity' => 'entity', 'Fortress' => 'fortress', 'Underworld' => 'underworld',
              'Player' => 'player', 'Account' => 'account', 'Item' => 'item'] as $cls => $file) {
        if (!class_exists($cls, false) && is_file(__DIR__ . "/$file.php")) require_once __DIR__ . "/$file.php";
    }
}

/**
 * Build one set piece for a player: a legendary item of that type at the
 * player's level, with the set's picture. Returns the raw item row (no slot).
 */
function sf_sets_make_piece(string $key, int $type, int $lvl): ?array
{
    $set = sf_sets_defs()[$key] ?? null;
    if ($set === null || !isset($set['pieces'][$type])) return null;
    sf_sets_load_game_classes();
    $class = (int) $set['class'];
    $item = Item::genLegendaryItem($type, max(1, $lvl), $class);
    if (!is_array($item)) return null;
    $pic  = (int) $set['pieces'][$type];
    $wire = ($type <= 7) ? $pic + 1000 * ($class - 1) : $pic;
    $high = (int) $item['item_id'] - ((int) $item['item_id'] % 65536);   // keep enchant bits
    $item['item_id'] = $high + $wire;
    return $item;
}

/**
 * Put a set piece into a player's backpack (5 bag slots, then the fortress
 * chest). Returns the slot or false when the bag is full.
 */
function sf_sets_grant_piece(PDO $db, int $pid, string $key, int $type)
{
    $st = $db->prepare('SELECT lvl, b9 FROM players p LEFT JOIN fortress f ON f.owner = p.ID WHERE p.ID = :p');
    try {
        $st->execute([':p' => $pid]);
        $pl = $st->fetch(PDO::FETCH_ASSOC);
    } catch (Throwable $e) {
        $st = $db->prepare('SELECT lvl FROM players WHERE ID = :p');
        $st->execute([':p' => $pid]);
        $pl = $st->fetch(PDO::FETCH_ASSOC);
    }
    if (!$pl) return false;
    $item = sf_sets_make_piece($key, $type, (int) $pl['lvl']);
    if ($item === null) return false;

    $used = [];
    $q = $db->prepare('SELECT slot FROM items WHERE owner = :p AND ((slot >= 0 AND slot < 5) OR (slot >= 100 AND slot < 1000))');
    $q->execute([':p' => $pid]);
    foreach ($q->fetchAll(PDO::FETCH_COLUMN) as $s) $used[(int) $s] = true;
    $slot = false;
    for ($i = 0; $i < 5; $i++) if (!isset($used[$i])) { $slot = $i; break; }
    if ($slot === false) {
        $size = (int) ($pl['b9'] ?? 0);
        for ($i = 0; $i < $size; $i++) if (!isset($used[100 + $i])) { $slot = 100 + $i; break; }
    }
    if ($slot === false) return false;

    $ins = $db->prepare('INSERT INTO items (owner, slot, type, item_id, dmg_max, dmg_min, a1, a2, a3, a4, a5, a6, value_silver, value_mush)
        VALUES (:o, :s, :t, :i, :dx, :dn, :a1, :a2, :a3, :a4, :a5, :a6, :vs, :vm)');
    $ins->execute([
        ':o' => $pid, ':s' => $slot, ':t' => (int) $item['type'], ':i' => (int) $item['item_id'],
        ':dx' => (int) $item['dmg_max'], ':dn' => (int) $item['dmg_min'],
        ':a1' => (int) $item['a1'], ':a2' => (int) $item['a2'], ':a3' => (int) $item['a3'],
        ':a4' => (int) $item['a4'], ':a5' => (int) $item['a5'], ':a6' => (int) $item['a6'],
        ':vs' => (int) $item['value_silver'], ':vm' => 0,
    ]);
    $db->prepare('UPDATE players SET renew = 1 WHERE ID = :p')->execute([':p' => $pid]);
    return $slot;
}

}
