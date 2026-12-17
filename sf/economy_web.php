<?php
/**
 * sf/economy_web.php — shared helpers for the web economy pages (2026-12)
 * Used by Chests (sf/chests.php) and the Marketplace (sf/market.php).
 *
 *  · Resources:  sf_ew_resources(), sf_ew_balance(), sf_ew_add(), sf_ew_take()
 *  · Items:      sf_ew_item_view()  — name, picture, rarity and stats of an items row
 *  · Storage:    a per-player box for items that did not fit in the backpack
 *                (sf_ew_store(), sf_ew_storage(), sf_ew_take_from_storage())
 *  · Backpack:   sf_ew_free_slot(), sf_ew_put_in_bag()
 *
 * ⚠️ Callers run inside the player's lock (shop/index.php takes GET_LOCK
 *    'sfac:p:<id>' for every POST), so the game cannot overwrite a change made
 *    here by the same player at the same moment.
 */

declare(strict_types=1);

if (!function_exists('sf_ew_resources')) {

// The first row of a new season or boss cannot itself be locked before insertion.
function sf_ew_serial_create(PDO $db, string $kind, callable $create)
{
    $key = 'sf:' . $kind . ':' . sha1((string) $db->query('SELECT DATABASE()')->fetchColumn());
    $st = $db->prepare('SELECT GET_LOCK(?, 5)');
    $st->execute([$key]);
    if ((int) $st->fetchColumn() !== 1) throw new RuntimeException('World busy. Please retry.');
    try {
        return $create();
    } finally {
        $db->prepare('SELECT RELEASE_LOCK(?)')->execute([$key]);
    }
}

/** key => [label, icon under shop/img, kind]. Gold is shown in gold (DB keeps silver = gold × 100). */
function sf_ew_resources(): array
{
    return [
        'gold'      => ['Gold', 'gold.png'],
        'mush'      => ['Mushrooms', 'mush.png'],
        'hourglass' => ['Hourglasses', 'hourglass.png'],
        'luckycoin' => ['Lucky Coins', 'currency/luckycoin.png'],
        'metal'     => ['Metal', 'metal.png'],
        'arcane'    => ['Arcane splinters', 'arcane.png'],
        'wood'      => ['Wood', 'wood.png'],
        'stone'     => ['Stone', 'stone.png'],
        'soul'      => ['Souls', 'soul.png'],
    ];
}

/** Current amount of a resource (gold in gold, not silver). */
function sf_ew_balance(PDO $db, int $pid, string $res): int
{
    switch ($res) {
        case 'gold':      $q = 'SELECT FLOOR(silver / 100) FROM players WHERE ID = :p'; break;
        case 'mush': case 'hourglass': case 'luckycoin':
                          $q = "SELECT $res FROM players WHERE ID = :p"; break;
        case 'wood': case 'stone':
                          $q = "SELECT $res FROM fortress WHERE owner = :p"; break;
        case 'soul':      $q = 'SELECT soul FROM underworld WHERE owner = :p'; break;
        case 'metal': case 'arcane':
            $st = $db->prepare('SELECT blacksmith FROM players WHERE ID = :p');
            $st->execute([':p' => $pid]);
            $bs = explode('/', (string) $st->fetchColumn());
            return (int) ($bs[$res === 'metal' ? 0 : 1] ?? 0);
        default: return 0;
    }
    $st = $db->prepare($q);
    $st->execute([':p' => $pid]);
    return (int) $st->fetchColumn();
}

/**
 * Change a resource by $delta (positive adds, negative takes).
 * Taking never goes below zero: returns false when there is not enough.
 * Must run inside a transaction when combined with other changes.
 */
function sf_ew_change(PDO $db, int $pid, string $res, int $delta): bool
{
    if ($delta === 0) return true;
    $abs = abs($delta);
    switch ($res) {
        case 'gold':
            $sil = $abs * 100;
            $st = $delta > 0
                ? $db->prepare('UPDATE players SET silver = silver + :a, renew = 1 WHERE ID = :p')
                : $db->prepare('UPDATE players SET silver = silver - :a, renew = 1 WHERE ID = :p AND silver >= :b');
            $args = [':a' => $sil, ':p' => $pid] + ($delta > 0 ? [] : [':b' => $sil]);
            break;
        case 'mush': case 'hourglass': case 'luckycoin':
            $st = $delta > 0
                ? $db->prepare("UPDATE players SET $res = $res + :a, renew = 1 WHERE ID = :p")
                : $db->prepare("UPDATE players SET $res = $res - :a, renew = 1 WHERE ID = :p AND $res >= :b");
            $args = [':a' => $abs, ':p' => $pid] + ($delta > 0 ? [] : [':b' => $abs]);
            break;
        case 'wood': case 'stone':
            $st = $delta > 0
                ? $db->prepare("UPDATE fortress SET $res = $res + :a WHERE owner = :p")
                : $db->prepare("UPDATE fortress SET $res = $res - :a WHERE owner = :p AND $res >= :b");
            $args = [':a' => $abs, ':p' => $pid] + ($delta > 0 ? [] : [':b' => $abs]);
            break;
        case 'soul':
            $st = $delta > 0
                ? $db->prepare('UPDATE underworld SET soul = soul + :a WHERE owner = :p')
                : $db->prepare('UPDATE underworld SET soul = soul - :a WHERE owner = :p AND soul >= :b');
            $args = [':a' => $abs, ':p' => $pid] + ($delta > 0 ? [] : [':b' => $abs]);
            break;
        case 'metal': case 'arcane':
            $q = $db->prepare('SELECT blacksmith FROM players WHERE ID = :p FOR UPDATE');
            $q->execute([':p' => $pid]);
            $bs = array_map('intval', explode('/', (string) $q->fetchColumn()));
            for ($i = count($bs); $i < 4; $i++) $bs[$i] = 0;
            $i = $res === 'metal' ? 0 : 1;
            if ($bs[$i] + $delta < 0) return false;
            $bs[$i] += $delta;
            $db->prepare('UPDATE players SET blacksmith = :b, renew = 1 WHERE ID = :p')
               ->execute([':b' => implode('/', $bs), ':p' => $pid]);
            return true;
        default:
            return false;
    }
    $st->execute($args);
    if ($st->rowCount() === 1) {
        if ($res !== 'gold' && !in_array($res, ['mush', 'hourglass', 'luckycoin'], true)) {
            $db->prepare('UPDATE players SET renew = 1 WHERE ID = :p')->execute([':p' => $pid]);
        }
        return true;
    }
    /* Fortress / underworld row missing: create it only when adding. */
    if ($delta > 0 && in_array($res, ['wood', 'stone', 'soul'], true)) return false;
    return false;
}

/* ───────────────────────────── Items ───────────────────────────── */

/** Names of the 5 attributes as used by item attribute ids 1-5. */
function sf_ew_attr_names(): array
{
    return [1 => 'Strength', 2 => 'Dexterity', 3 => 'Intelligence', 4 => 'Constitution', 5 => 'Luck'];
}

function sf_ew_type_names(): array
{
    return [1 => 'Weapon', 2 => 'Shield', 3 => 'Armor', 4 => 'Boots', 5 => 'Gloves', 6 => 'Helmet',
            7 => 'Belt', 8 => 'Necklace', 9 => 'Ring', 10 => 'Talisman', 11 => 'Key', 12 => 'Potion', 15 => 'Gem', 16 => 'Pet food'];
}

/** Item names from the game's language file (generated, see sf/item_names_en.php). */
function sf_ew_item_names(): array
{
    static $n = null;
    if ($n === null) {
        $f = __DIR__ . '/item_names_en.php';
        $n = is_file($f) ? (array) include $f : [];
    }
    return $n;
}

/**
 * Everything a web page needs to show an items row.
 * Returns: type, pic, class, rarity (normal|epic|legendary|set), name, img (URL path from site root),
 *          lines (stat lines), gem, upgrades, enchanted, set (set key or null).
 */
function sf_ew_item_view(array $row): array
{
    $rawType = (int) $row['type'];
    $type = $rawType % 65536;
    $wire = ((int) $row['item_id']) % 65536;
    if ($wire < 0) $wire += 65536;
    $class = 0; $pic = $wire;
    if ($type >= 1 && $type <= 7) { $class = intdiv($wire, 1000) + 1; $pic = $wire % 1000; }
    $color = 1 + ((int) $row['dmg_min'] + (int) $row['dmg_max'] + (int) $row['a1'] + (int) $row['a2'] + (int) $row['a3']
                 + (int) $row['a4'] + (int) $row['a5'] + (int) $row['a6']) % 5;

    if (!function_exists('sf_sets_piece_set')) require_once __DIR__ . '/item_sets.php';
    $set = ($type >= 1 && $type <= 10) ? sf_sets_piece_set($type, $pic, $class) : null;
    $legendPics = [100, 101, 102, 103, 104, 105, 106, 107];
    $rarity = $set !== null ? 'set' : ($type <= 10 && in_array($pic, $legendPics, true) ? 'legendary'
            : ($type <= 10 && $pic >= 50 ? 'epic' : 'normal'));

    /* Picture: same names as the client's sprites, exported to res/ui/items/. */
    $c = max(1, min(3, $class));
    $cands = [];
    if ($type >= 1 && $type <= 7)      { $cands = ["itm{$type}_{$pic}_{$color}_{$c}", "itm{$type}_{$pic}_1_{$c}"]; }
    elseif ($type === 8 || $type === 9) { $cands = ["itm{$type}_{$pic}_{$color}_1", "itm{$type}_{$pic}_1_1", "itm{$type}_{$pic}_1"]; }
    else                                { $cands = ["itm{$type}_{$pic}_1", "itm{$type}_{$pic}_{$color}_1"]; }
    $img = '';
    $dir = dirname(__DIR__) . '/res/ui/items/';
    foreach ($cands as $cand) if (is_file($dir . $cand . '.webp')) { $img = '/res/ui/items/' . $cand . '.webp'; break; }

    $key = ($type >= 1 && $type <= 7)
        ? sprintf('item_type_%02d_class_%d_pic_%03d', $type, $c, $pic)
        : sprintf('item_type_%02d_pic_%03d', $type, $pic);
    $names = sf_ew_item_names();
    $tn = sf_ew_type_names();
    $name = $names[$key] ?? (($rarity === 'normal' ? '' : ucfirst($rarity) . ' ') . ($tn[$type] ?? 'Item'));

    $an = sf_ew_attr_names();
    $lines = [];
    if ($type === 1 && (int) $row['dmg_max'] > 0) $lines[] = 'Damage ' . number_format((int) $row['dmg_min']) . ' – ' . number_format((int) $row['dmg_max']);
    if ($type >= 3 && $type <= 7 && (int) $row['dmg_min'] > 0) $lines[] = 'Armor ' . number_format((int) $row['dmg_min']);
    if ($type === 2 && (int) $row['dmg_min'] > 0) $lines[] = 'Block ' . (int) $row['dmg_min'] . '%';
    for ($i = 1; $i <= 3; $i++) {
        $id = (int) $row['a' . $i]; $v = (int) $row['a' . ($i + 3)];
        if ($id === 6) { $lines[] = 'All attributes +' . number_format($v); break; }
        if ($id >= 1 && $id <= 5 && $v > 0) $lines[] = $an[$id] . ' +' . number_format($v);
        elseif ($id >= 30 && $id <= 42 && $v > 0) $lines[] = 'Rune +' . $v . '%';
    }
    $gem = null;
    if ($rawType % 16777216 > 65535) {
        $gType = intdiv($rawType % 16777216, 65536);
        $gVal = intdiv((int) $row['value_mush'], 65536);
        $gem = $gVal > 0 ? ['type' => $gType, 'value' => $gVal] : ['type' => 0, 'value' => 0];
        $lines[] = $gVal > 0 ? 'Gem +' . number_format($gVal) : 'Empty gem socket';
    }
    $upg = intdiv(((int) $row['value_mush']) % 65536, 256);
    if ($upg > 0 && $type <= 10) $lines[] = 'Upgraded +' . $upg;
    $enchanted = $rawType > 16777216;
    if ($enchanted) $lines[] = 'Enchanted';

    return ['type' => $type, 'pic' => $pic, 'class' => $class, 'rarity' => $rarity, 'name' => $name,
            'img' => $img, 'lines' => $lines, 'gem' => $gem, 'upgrades' => $upg, 'enchanted' => $enchanted,
            'set' => $set, 'type_name' => $tn[$type] ?? 'Item'];
}

/* ───────────────────────────── Backpack & storage ───────────────────────────── */

/** First free backpack slot (5 bag slots, then the fortress chest) or false. */
function sf_ew_free_slot(PDO $db, int $pid)
{
    $used = [];
    $q = $db->prepare('SELECT slot FROM items WHERE owner = :p AND ((slot >= 0 AND slot < 5) OR (slot >= 100 AND slot < 1000))');
    $q->execute([':p' => $pid]);
    foreach ($q->fetchAll(PDO::FETCH_COLUMN) as $s) $used[(int) $s] = true;
    for ($i = 0; $i < 5; $i++) if (!isset($used[$i])) return $i;
    $b = $db->prepare('SELECT b9 FROM fortress WHERE owner = :p');
    $b->execute([':p' => $pid]);
    $size = (int) $b->fetchColumn();
    for ($i = 0; $i < $size; $i++) if (!isset($used[100 + $i])) return 100 + $i;
    return false;
}

/** The item columns that are copied when an item moves. */
function sf_ew_item_cols(): array
{
    return ['type', 'item_id', 'dmg_max', 'dmg_min', 'a1', 'a2', 'a3', 'a4', 'a5', 'a6', 'value_silver', 'value_mush'];
}

/** Insert an item row into a backpack slot. */
function sf_ew_insert_item(PDO $db, int $pid, int $slot, array $item): int
{
    $cols = sf_ew_item_cols();
    $vals = [':o' => $pid, ':s' => $slot];
    foreach ($cols as $c) $vals[':' . $c] = (int) ($item[$c] ?? 0);
    $db->prepare('INSERT INTO items (owner, slot, ' . implode(', ', $cols) . ') VALUES (:o, :s, :' . implode(', :', $cols) . ')')
       ->execute($vals);
    $db->prepare('UPDATE players SET renew = 1 WHERE ID = :p')->execute([':p' => $pid]);
    return (int) $db->lastInsertId();
}

function sf_ew_schema(PDO $db): void
{
    static $done = false;
    if ($done) return;
    sf_ew_payout_schema($db);
    $db->exec("CREATE TABLE IF NOT EXISTS sf_item_storage (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        player_id INT NOT NULL,
        item_json TEXT NOT NULL,
        source VARCHAR(40) NOT NULL DEFAULT '',
        note VARCHAR(160) NOT NULL DEFAULT '',
        created INT NOT NULL,
        KEY k_player (player_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $done = true;
}

/** Keep an item for a player (when the backpack is full). */
function sf_ew_store(PDO $db, int $pid, array $item, string $source, string $note = ''): void
{
    $keep = [];
    foreach (sf_ew_item_cols() as $c) $keep[$c] = (int) ($item[$c] ?? 0);
    $db->prepare('INSERT INTO sf_item_storage (player_id, item_json, source, note, created) VALUES (:p, :j, :s, :n, :t)')
       ->execute([':p' => $pid, ':j' => json_encode($keep), ':s' => $source, ':n' => mb_substr($note, 0, 160), ':t' => time()]);
}

/** Give an item: into the backpack if there is room, otherwise into storage. Returns 'bag' or 'storage'. */
function sf_ew_give_item(PDO $db, int $pid, array $item, string $source, string $note = ''): string
{
    $slot = sf_ew_free_slot($db, $pid);
    if ($slot !== false) { sf_ew_insert_item($db, $pid, (int) $slot, $item); return 'bag'; }
    sf_ew_store($db, $pid, $item, $source, $note);
    return 'storage';
}

function sf_ew_storage(PDO $db, int $pid): array
{
    $st = $db->prepare('SELECT * FROM sf_item_storage WHERE player_id = :p ORDER BY id');
    $st->execute([':p' => $pid]);
    return $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
}

/** Move stored items into the backpack while there is room. Returns how many moved. */
function sf_ew_take_from_storage(PDO $db, int $pid, int $onlyId = 0): int
{
    $moved = 0;
    foreach (sf_ew_storage($db, $pid) as $row) {
        if ($onlyId > 0 && (int) $row['id'] !== $onlyId) continue;
        $slot = sf_ew_free_slot($db, $pid);
        if ($slot === false) break;
        $db->beginTransaction();
        try {
            $del = $db->prepare('DELETE FROM sf_item_storage WHERE id = :i AND player_id = :p');
            $del->execute([':i' => (int) $row['id'], ':p' => $pid]);
            if ($del->rowCount() !== 1) { $db->rollBack(); continue; }
            sf_ew_insert_item($db, $pid, (int) $slot, (array) json_decode((string) $row['item_json'], true));
            $db->commit();
            $moved++;
        } catch (Throwable $e) {
            if ($db->inTransaction()) $db->rollBack();
            throw $e;
        }
    }
    return $moved;
}

/* ───────────────────────────── Payouts inbox ─────────────────────────────
   Money owed to a player by a web system (bank interest, auction refunds,
   bond repayments, boss rewards …). It is written here — never straight into
   the player's row — because the player may be playing at that moment. The
   player collects it himself (inside his own lock) with "Collect". */

function sf_ew_payout_schema(PDO $db): void
{
    static $done = false;
    if ($done) return;
    $db->exec("CREATE TABLE IF NOT EXISTS sf_payouts (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        player_id INT NOT NULL, gold BIGINT NOT NULL DEFAULT 0, mush BIGINT NOT NULL DEFAULT 0,
        source VARCHAR(24) NOT NULL, note VARCHAR(160) NOT NULL DEFAULT '', created INT NOT NULL,
        KEY k_player (player_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $done = true;
}

function sf_ew_payout_add(PDO $db, int $pid, int $gold, int $mush, string $source, string $note = ''): void
{
    if ($gold <= 0 && $mush <= 0) return;
    $db->prepare('INSERT INTO sf_payouts (player_id, gold, mush, source, note, created) VALUES (:p, :g, :m, :s, :n, :t)')
       ->execute([':p' => $pid, ':g' => max(0, $gold), ':m' => max(0, $mush), ':s' => mb_substr($source, 0, 24), ':n' => mb_substr($note, 0, 160), ':t' => time()]);
}

function sf_ew_payouts(PDO $db, int $pid): array
{
    $st = $db->prepare('SELECT * FROM sf_payouts WHERE player_id = :p ORDER BY id');
    $st->execute([':p' => $pid]);
    return $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
}

/** Collect every payout and every stored item. Returns [gold, mush, items moved, items left]. */
function sf_ew_collect_all(PDO $db, int $pid): array
{
    $gold = $mush = 0;
    $ac = function_exists('sf_ac_external_begin') ? sf_ac_external_begin($db, $pid, 'webshop.payouts', []) : null;
    try {
        $db->beginTransaction();
        $st = $db->prepare('SELECT id, gold, mush FROM sf_payouts WHERE player_id = :p FOR UPDATE');
        $st->execute([':p' => $pid]);
        $ids = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) { $gold += (int) $r['gold']; $mush += (int) $r['mush']; $ids[] = (int) $r['id']; }
        if ($ids) {
            if (!sf_ew_change($db, $pid, 'gold', $gold) || !sf_ew_change($db, $pid, 'mush', $mush)) {
                throw new RuntimeException('Payout credit failed.');
            }
            $db->exec('DELETE FROM sf_payouts WHERE id IN (' . implode(',', $ids) . ')');
        }
        $db->commit();
        if (function_exists('sf_ac_external_finish')) sf_ac_external_finish($db, $ac, 'ok');
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        if (function_exists('sf_ac_external_finish')) sf_ac_external_finish($db, $ac, 'failed');
        throw $e;
    }
    $moved = sf_ew_take_from_storage($db, $pid);
    return [$gold, $mush, $moved, count(sf_ew_storage($db, $pid))];
}

/** HTML of the "waiting for you" bar shared by the new pages ('' when nothing waits). */
function sf_ew_inbox_bar(PDO $db, int $pid, string $tok, string $actField): string
{
    $p = sf_ew_payouts($db, $pid);
    $s = sf_ew_storage($db, $pid);
    if (!$p && !$s) return '';
    $g = array_sum(array_map(static fn($r) => (int) $r['gold'], $p));
    $m = array_sum(array_map(static fn($r) => (int) $r['mush'], $p));
    $parts = [];
    if ($g) $parts[] = '<b>' . number_format($g) . ' gold</b>';
    if ($m) $parts[] = '<b>' . number_format($m) . ' mushrooms</b>';
    if ($s) $parts[] = '<b>' . count($s) . ' item(s)</b>';
    $notes = array_slice(array_unique(array_map(static fn($r) => $r['note'], $p)), -3);
    $h = static fn($v) => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
    return '<div class="ew-inbox"><div>📬 Waiting for you: ' . implode(' · ', $parts)
        . ($notes ? '<small>' . $h(implode(' · ', $notes)) . '</small>' : '') . '</div>'
        . '<form method="post"><input type="hidden" name="tok" value="' . $h($tok) . '"><button type="submit" name="' . $h($actField) . '" value="collect_all">Collect</button></form></div>';
}

/** CSS shared by the new pages. */
function sf_ew_css(): string
{
    return '<style>
.ew-inbox{display:flex;flex-wrap:wrap;align-items:center;justify-content:space-between;gap:12px;margin-bottom:16px;padding:14px 18px;border-radius:14px;
  background:linear-gradient(90deg,rgba(16,185,129,.16),rgba(15,23,42,.4));border:1px solid rgba(16,185,129,.45);color:var(--s200)}
.ew-inbox b{color:var(--emerald400)}.ew-inbox small{display:block;font-size:12px;color:var(--s400);margin-top:2px}.ew-inbox form{margin:0}
.ew-head{text-align:center;display:flex;flex-direction:column;align-items:center;gap:6px;padding-bottom:16px}
.ew-head h2{margin:0}.ew-sub{font-size:14px;color:var(--s400);max-width:680px;line-height:1.55}
.ew-kpis{display:flex;flex-wrap:wrap;justify-content:center;gap:10px;margin:8px 0 4px}
.ew-kpi{min-width:130px;padding:10px 16px;border-radius:12px;text-align:center;background:rgba(30,41,59,.4);border:1px solid var(--ui-border)}
.ew-kpi span{display:block;font-size:11px;text-transform:uppercase;letter-spacing:.05em;color:var(--s400)}
.ew-kpi b{display:block;font-size:18px;color:var(--amber400);font-variant-numeric:tabular-nums}
.ew-box{padding:18px;border-radius:14px;background:rgba(30,41,59,.4);border:1px solid var(--ui-border);margin-bottom:16px}
.ew-box h3{margin:0 0 10px;font-size:16px;color:var(--s200)}
.ew-tabs{display:flex;flex-wrap:wrap;gap:8px;justify-content:center;margin:6px 0 16px}
.ew-tabs a{padding:8px 16px;border-radius:9999px;font-size:14px;font-weight:600;text-decoration:none;color:var(--s300);background:rgba(30,41,59,.8);border:1px solid rgba(51,65,85,.6)}
.ew-tabs a.on{background:rgba(88,28,135,.4);border-color:rgba(168,85,247,.6);color:var(--purple300)}
.ew-grid{display:grid;grid-template-columns:repeat(auto-fill,minmax(250px,1fr));gap:12px}
.ew-card{display:flex;flex-direction:column;gap:6px;padding:14px;border-radius:14px;background:rgba(15,23,42,.6);border:1px solid var(--ui-border)}
.ew-card h4{margin:0;font-size:15px;color:var(--s100)}.ew-card p{margin:0;font-size:13px;color:var(--s400);line-height:1.5}
.ew-card form{display:flex;flex-direction:column;gap:6px;margin:4px 0 0}
.ew-row{display:flex;gap:6px}.ew-row > *{flex:1;min-width:0}
.ew-tbl{width:100%;border-collapse:collapse;font-size:13px}
.ew-tbl th{text-align:left;font-size:11px;text-transform:uppercase;letter-spacing:.05em;color:var(--s400);padding:6px 8px;border-bottom:1px solid var(--ui-divider)}
.ew-tbl td{padding:8px;border-bottom:1px solid var(--ui-divider);color:var(--s300);vertical-align:middle}
.ew-tbl td.n{text-align:right;font-variant-numeric:tabular-nums}.ew-tbl form{margin:0}
.ew-pill{display:inline-block;padding:2px 8px;border-radius:9999px;font-size:11px;font-weight:700;text-transform:uppercase;letter-spacing:.04em;background:rgba(59,130,246,.2);color:#93c5fd}
.ew-pill.ok{background:rgba(16,185,129,.2);color:#6ee7b7}.ew-pill.warn{background:rgba(245,158,11,.2);color:#fcd34d}.ew-pill.bad{background:rgba(239,68,68,.2);color:#fca5a5}
.ew-bar{height:10px;border-radius:9999px;background:rgba(15,23,42,.7);border:1px solid var(--ui-border);overflow:hidden}
.ew-bar i{display:block;height:100%;background:linear-gradient(90deg,#ef4444,#f59e0b)}
.ew-item{display:flex;gap:10px;align-items:center}.ew-item img{width:52px;height:52px;object-fit:contain}
.ew-item b{display:block;font-size:13px;color:var(--s100)}.ew-item small{display:block;font-size:11px;color:var(--s400)}
.ew-muted{font-size:12px;color:var(--s500)}
</style>';
}

/** Time left as "2d 3h" / "4h 10m" / "12m". */
function sf_ew_left(int $until): string
{
    $d = max(0, $until - time());
    if ($d >= 86400) return intdiv($d, 86400) . 'd ' . intdiv($d % 86400, 3600) . 'h';
    if ($d >= 3600) return intdiv($d, 3600) . 'h ' . intdiv($d % 3600, 60) . 'm';
    if ($d >= 60) return intdiv($d, 60) . 'm';
    return $d . 's';
}

/** Parse "1,234,567" style input to int (0 when empty or invalid). */
function sf_ew_int($raw): int
{
    $s = preg_replace('/[^0-9]/', '', (string) $raw);
    return $s === '' ? 0 : (int) min(PHP_INT_MAX, (float) $s);
}

/** Is this player the leader of his guild? */
function sf_ew_is_leader(array $player): bool
{
    return (int) ($player['guild'] ?? 0) > 0 && (int) ($player['guild_rank'] ?? 0) === 1;
}

/** Escape text for the game's mail format (same rules as sf/news.php). */
function sf_ew_mail_escape(string $s): string
{
    $s = str_replace(["\r\n", "\r"], "\n", $s);
    return strtr($s, ['%' => '$P', ':' => '$c', ';' => '$S', '|' => '$p', '/' => '$s',
                      '&' => '$+', '$' => '$d', '"' => '$q', '#' => '$r', "\n" => '$b']);
}

/** In-game mail from the system (shows in the game's inbox). */
function sf_ew_mail(PDO $db, int $pid, string $topic, string $body): void
{
    $topic = sf_ew_mail_escape($topic);
    $body = sf_ew_mail_escape($body);
    try {
        $db->prepare('INSERT INTO messages (sender, reciver, time, topic, message) VALUES (0, :p, :t, :s, :b)')
           ->execute([':p' => $pid, ':t' => (int) ($GLOBALS['CURRTIME'] ?? time()), ':s' => mb_substr($topic, 0, 80), ':b' => mb_substr($body, 0, 1500)]);
        $db->prepare('UPDATE players SET renew = 1 WHERE ID = :p')->execute([':p' => $pid]);
    } catch (Throwable $e) { error_log('sf_ew_mail: ' . $e->getMessage()); }
}

/** In-game mail to every real member of a guild. */
function sf_ew_mail_guild(PDO $db, int $gid, string $topic, string $body): void
{
    if ($gid <= 0) return;
    $st = $db->prepare('SELECT ID FROM players WHERE guild = :g');
    $st->execute([':g' => $gid]);
    foreach (sf_ew_real_players($db, $st->fetchAll(PDO::FETCH_COLUMN)) as $pid) sf_ew_mail($db, (int) $pid, $topic, $body);
}

/** Ids of real players (not World Activity bots) among $ids. */
function sf_ew_real_players(PDO $db, array $ids): array
{
    $ids = array_values(array_unique(array_map('intval', $ids)));
    if (!$ids) return [];
    $bots = [];
    try {
        $in = implode(',', $ids);
        foreach ($db->query("SELECT player_id FROM sf_autoplayer_accounts WHERE player_id IN ($in)")->fetchAll(PDO::FETCH_COLUMN) as $b) {
            $bots[(int) $b] = true;
        }
    } catch (Throwable $e) {}
    return array_values(array_filter($ids, static fn($i) => !isset($bots[$i])));
}

/**
 * Form token for the web economy pages (stops another website from making a
 * logged-in player open chests or buy things). Bound to the session id and scope.
 */
function sf_ew_csrf(string $scope): string
{
    $ssid = (string) ($_COOKIE['ssid'] ?? '');
    $key = (string) ($GLOBALS['cpSalt'] ?? '') . '|ew';
    return substr(hash_hmac('sha256', $scope . '|' . $ssid, $key), 0, 32);
}

function sf_ew_csrf_ok(string $scope): bool
{
    $got = (string) ($_POST['tok'] ?? '');
    return $got !== '' && hash_equals(sf_ew_csrf($scope), $got);
}

/** Short "12.3M" style number. */
function sf_ew_short(int|float $n): string
{
    $a = abs($n);
    if ($a >= 1e12) return round($n / 1e12, 1) . 'T';
    if ($a >= 1e9)  return round($n / 1e9, 1) . 'B';
    if ($a >= 1e6)  return round($n / 1e6, 1) . 'M';
    if ($a >= 1e4)  return round($n / 1e3, 1) . 'K';
    return number_format((float) $n);
}

}
