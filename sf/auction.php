<?php
/**
 * sf/auction.php — AUCTION HOUSE (2026-12)
 *
 * Two kinds of auction:
 *  · English: highest bid wins. A bid is your MAXIMUM — the house bids for you
 *    only as much as needed (proxy bidding). The whole maximum is held from your
 *    gold while you lead; when someone outbids you it comes back to your
 *    payouts inbox at once. A bid in the last minutes extends the auction
 *    (no sniping).
 *  · Dutch: the price starts high and drops every few minutes; the first player
 *    to press "Buy now" wins.
 *
 * Lots: legendary items, set pieces, Dragon/War Chest bundles. New lots are
 * created automatically (daily English + Dutch + one weekly Grand Auction);
 * admins add their own; items the bank keeps from unpaid loans are sold here.
 * The winning price leaves the game (gold sink). Numbers: Game Settings → Auction House.
 */

declare(strict_types=1);

require_once __DIR__ . '/economy_web.php';
require_once __DIR__ . '/item_sets.php';

if (!function_exists('sf_auc_schema')) {

function sf_auc_setting(string $k, $default) { return $GLOBALS[$k] ?? $default; }
function sf_auc_enabled(): bool { return (bool) sf_auc_setting('aucEnabled', true); }

function sf_auc_schema(PDO $db): void
{
    static $done = false;
    if ($done) return;
    sf_ew_schema($db);
    $db->exec("CREATE TABLE IF NOT EXISTS sf_auc_lots (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY, kind VARCHAR(8) NOT NULL, tag VARCHAR(10) NOT NULL DEFAULT '',
        item_json TEXT NULL, chest VARCHAR(20) NOT NULL DEFAULT '', chest_qty INT NOT NULL DEFAULT 0,
        title VARCHAR(140) NOT NULL, note VARCHAR(140) NOT NULL DEFAULT '',
        start_price BIGINT NOT NULL, price BIGINT NOT NULL, floor_price BIGINT NOT NULL DEFAULT 0,
        leader_id INT NOT NULL DEFAULT 0, leader_name VARCHAR(40) NOT NULL DEFAULT '', leader_max BIGINT NOT NULL DEFAULT 0,
        bids INT NOT NULL DEFAULT 0, starts INT NOT NULL, ends INT NOT NULL,
        status VARCHAR(8) NOT NULL DEFAULT 'live', settled INT NOT NULL DEFAULT 0,
        KEY k_status (status, ends)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $db->exec("CREATE TABLE IF NOT EXISTS sf_auc_bids (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY, lot_id BIGINT NOT NULL, player_id INT NOT NULL,
        player_name VARCHAR(40) NOT NULL, amount BIGINT NOT NULL, created INT NOT NULL, KEY k_lot (lot_id, id), KEY k_player (player_id, id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $done = true;
}

/** Gold value of one tavern-quest unit for the average active player (prices scale with it). */
function sf_auc_unit(PDO $db): int
{
    static $u = null;
    if ($u !== null) return $u;
    $lvl = 100;
    try {
        $avg = $db->query('SELECT AVG(lvl) FROM players WHERE poll > ' . (time() - 7 * 86400) . ' AND ID NOT IN (SELECT player_id FROM sf_autoplayer_accounts WHERE player_id IS NOT NULL)')->fetchColumn();
        if ($avg) $lvl = (int) $avg;
    } catch (Throwable $e) {
        try { $avg = $db->query('SELECT AVG(lvl) FROM players WHERE poll > ' . (time() - 7 * 86400))->fetchColumn(); if ($avg) $lvl = (int) $avg; } catch (Throwable $e2) {}
    }
    $lv = max(1, $lvl);
    $mid = (int) floor((($lv * $lv * ($lv * 3 + 7) + $lv * $lv * ($lv * 2 + 7)) / 2 / 9) / 100);
    $cap = (int)($GLOBALS['economyGoldUnitCap'] ?? 2500000);
    return $u = max(1000, min($mid, $cap));
}

function sf_auc_avg_level(PDO $db): int
{
    try { $a = $db->query('SELECT AVG(lvl) FROM players WHERE poll > ' . (time() - 7 * 86400))->fetchColumn(); return max(1, (int) $a); } catch (Throwable $e) { return 100; }
}

/** Minimum raise above a price. */
function sf_auc_step(int $price): int
{
    return max(1, (int) ceil($price * max(0.1, (float) sf_auc_setting('aucMinStepPct', 5)) / 100));
}

/**
 * Create a lot. $item = items row (or null), $chest = ['dragon', 3] (or null).
 * English: $start = starting price. Dutch: $start = top price, floor = 40% of it.
 */
function sf_auc_create_lot(PDO $db, string $kind, ?array $item, ?array $chest, int $start, int $hours, string $note = '', string $tag = ''): int
{
    $kind = $kind === 'dutch' ? 'dutch' : 'english';
    $title = 'Lot';
    if ($item) { $title = sf_ew_item_view($item)['name']; }
    elseif ($chest) {
        if (!function_exists('sf_chest_types')) require_once __DIR__ . '/chests.php';
        $title = (int) $chest[1] . ' × ' . (sf_chest_types()[$chest[0]]['name'] ?? 'Chest');
    }
    $keep = null;
    if ($item) { $keep = []; foreach (sf_ew_item_cols() as $c) $keep[$c] = (int) ($item[$c] ?? 0); }
    $start = max(1, $start);
    $floor = $kind === 'dutch' ? max(1, (int) floor($start * (float) sf_auc_setting('aucDutchFloorPct', 40) / 100)) : 0;
    $db->prepare('INSERT INTO sf_auc_lots (kind, tag, item_json, chest, chest_qty, title, note, start_price, price, floor_price, starts, ends)
                  VALUES (:k, :tg, :j, :c, :q, :t, :n, :s, :p, :f, :st, :e)')
       ->execute([':k' => $kind, ':tg' => $tag, ':j' => $keep ? json_encode($keep) : null, ':c' => $chest[0] ?? '', ':q' => (int) ($chest[1] ?? 0),
                  ':t' => mb_substr($title, 0, 140), ':n' => mb_substr($note, 0, 140), ':s' => $start, ':p' => $start, ':f' => $floor,
                  ':st' => time(), ':e' => time() + max(1, $hours) * 3600]);
    return (int) $db->lastInsertId();
}

/** Current Dutch price: drops every N minutes down to the floor. */
function sf_auc_dutch_price(array $lot): int
{
    $every = max(1, (int) sf_auc_setting('aucDutchEveryMin', 30)) * 60;
    $drop = max(0.1, (float) sf_auc_setting('aucDutchDropPct', 5)) / 100;
    $steps = intdiv(max(0, time() - (int) $lot['starts']), $every);
    $p = (int) $lot['start_price'] * pow(1 - $drop, $steps);
    return max((int) $lot['floor_price'], (int) floor($p));
}

function sf_auc_next_drop(array $lot): int
{
    $every = max(1, (int) sf_auc_setting('aucDutchEveryMin', 30)) * 60;
    $since = max(0, time() - (int) $lot['starts']);
    return (int) $lot['starts'] + (intdiv($since, $every) + 1) * $every;
}

/** Keep the house stocked: daily English lots, one Dutch lot, one weekly Grand Auction. */
function sf_auc_autostock(PDO $db): void
{
    if (!sf_auc_enabled()) return;
    $unit = sf_auc_unit($db);
    $lvl = sf_auc_avg_level($db);
    sf_sets_load_game_classes();
    $live = static function (string $kind, string $tag) use ($db): int {
        $st = $db->prepare("SELECT COUNT(*) FROM sf_auc_lots WHERE status = 'live' AND kind = :k AND tag = :t");
        $st->execute([':k' => $kind, ':t' => $tag]);
        return (int) $st->fetchColumn();
    };
    $types = [1, 3, 4, 5, 6, 7, 8, 9, 10];
    $pick = static function (string $what) use ($lvl): ?array {
        if ($what === 'set') {
            $defs = sf_sets_defs(); if (!$defs) return null;
            $key = (string) array_rand($defs); $t = array_rand($defs[$key]['pieces']);
            return sf_sets_make_piece($key, (int) $t, $lvl);
        }
        $cls = [1, 2, 3][array_rand([1, 2, 3])];
        $t = [1, 3, 4, 5, 6, 7, 8, 9, 10][array_rand([0, 1, 2, 3, 4, 5, 6, 7, 8])];
        $it = Item::genLegendaryItem($t, $lvl, $cls);
        return is_array($it) ? $it : null;
    };
    $hours = max(1, (int) sf_auc_setting('aucHours', 24));
    for ($n = $live('english', ''); $n < max(0, (int) sf_auc_setting('aucAutoEnglish', 2)); $n++) {
        $r = random_int(1, 100);
        if ($r <= 55)      { $it = $pick('legendary'); if ($it) sf_auc_create_lot($db, 'english', $it, null, $unit * 10, $hours, 'Daily auction'); }
        elseif ($r <= 80)  sf_auc_create_lot($db, 'english', null, ['dragon', 3], $unit * 20, $hours, 'Daily auction');
        else               { $it = $pick('set'); if ($it) sf_auc_create_lot($db, 'english', $it, null, $unit * 40, $hours, 'Daily auction'); }
    }
    for ($n = $live('dutch', ''); $n < max(0, (int) sf_auc_setting('aucAutoDutch', 1)); $n++) {
        if (random_int(0, 1)) sf_auc_create_lot($db, 'dutch', null, ['dragon', 5], $unit * 100, $hours, 'Price drops until someone buys');
        else { $it = $pick('legendary'); if ($it) sf_auc_create_lot($db, 'dutch', $it, null, $unit * 40, $hours, 'Price drops until someone buys'); }
    }
    if ((bool) sf_auc_setting('aucGrand', true) && $live('english', 'grand') === 0) {
        $last = (int) $db->query("SELECT COALESCE(MAX(starts),0) FROM sf_auc_lots WHERE tag = 'grand'")->fetchColumn();
        if (time() - $last >= 6 * 86400) {
            $it = $pick('set');
            if ($it) sf_auc_create_lot($db, 'english', $it, null, $unit * 60, 72, 'THE GRAND AUCTION of the week', 'grand');
        }
    }
}

/** Finish every auction whose time is over. */
function sf_auc_settle(PDO $db): void
{
    $rows = $db->query("SELECT id FROM sf_auc_lots WHERE status = 'live' AND ends <= " . time())->fetchAll(PDO::FETCH_COLUMN);
    foreach ($rows as $id) {
        $db->beginTransaction();
        try {
            $st = $db->prepare("SELECT * FROM sf_auc_lots WHERE id = :i AND status = 'live' FOR UPDATE");
            $st->execute([':i' => (int) $id]);
            $lot = $st->fetch(PDO::FETCH_ASSOC);
            // A bidder may have extended the lot while we waited for the lock.
            if (!$lot || (int)$lot['ends'] > time()) { $db->rollBack(); continue; }
            $winner = (int) $lot['leader_id'];
            if ($winner > 0) {
                $price = (int) $lot['price'];
                $refund = max(0, (int) $lot['leader_max'] - $price);
                if ($refund > 0) sf_ew_payout_add($db, $winner, $refund, 0, 'auction', 'Auction #' . $lot['id'] . ': unused part of your bid');
                sf_auc_deliver($db, $lot, $winner);
                sf_ew_mail($db, $winner, 'Auction won: ' . $lot['title'], 'You won "' . $lot['title'] . '" for ' . number_format($price) . ' gold. Find it in Menu - Chests (Storage / chests).');
            }
            $db->prepare('UPDATE sf_auc_lots SET status = :s, settled = :t WHERE id = :i')->execute([':s' => $winner > 0 ? 'sold' : 'unsold', ':t' => time(), ':i' => (int) $id]);
            $db->commit();
        } catch (Throwable $e) { if ($db->inTransaction()) $db->rollBack(); throw $e; }
    }
}

/** Give the lot to the winner: items to storage (safe while he plays), chests to his chest inventory. */
function sf_auc_deliver(PDO $db, array $lot, int $pid, bool $toBag = false): string
{
    if ($lot['item_json']) {
        $item = (array) json_decode((string) $lot['item_json'], true);
        if ($toBag) return sf_ew_give_item($db, $pid, $item, 'auction', 'Auction: ' . $lot['title']);
        sf_ew_store($db, $pid, $item, 'auction', 'Auction: ' . $lot['title']);
        return 'storage';
    }
    if ($lot['chest'] !== '') {
        if (!function_exists('sf_chest_give')) require_once __DIR__ . '/chests.php';
        sf_chest_give($db, $pid, (string) $lot['chest'], (int) $lot['chest_qty'], 'auction', 'lot' . $lot['id']);
        return 'chests';
    }
    return '';
}

/**
 * Place a bid (English). $max = the most you are willing to pay.
 * Returns [error, state] — state: 'leading' or 'outbid'.
 */
function sf_auc_bid(PDO $db, array $player, int $lotId, int $max): array
{
    if (!sf_auc_enabled()) return ['The Auction House is closed right now.', ''];
    $pid = (int) $player['ID'];
    $ac = function_exists('sf_ac_external_begin') ? sf_ac_external_begin($db, $pid, 'webshop.auction', ['lot' => $lotId]) : null;
    try {
        $db->beginTransaction();
        $st = $db->prepare("SELECT * FROM sf_auc_lots WHERE id = :i AND status = 'live' AND kind = 'english' FOR UPDATE");
        $st->execute([':i' => $lotId]);
        $lot = $st->fetch(PDO::FETCH_ASSOC);
        if (!$lot || (int) $lot['ends'] <= time()) { $db->rollBack(); sf_auc_ac($db, $ac, 'skipped'); return ['This auction is over.', '']; }
        $leader = (int) $lot['leader_id'];
        $price = (int) $lot['price'];
        $min = $leader > 0 ? $price + sf_auc_step($price) : (int) $lot['start_price'];
        if ($leader === $pid) {
            /* Raise my own maximum: hold only the difference. */
            if ($max <= (int) $lot['leader_max']) { $db->rollBack(); sf_auc_ac($db, $ac, 'skipped'); return ['Your maximum is already ' . number_format((int) $lot['leader_max']) . '.', '']; }
            if (!sf_ew_change($db, $pid, 'gold', -($max - (int) $lot['leader_max']))) { $db->rollBack(); sf_auc_ac($db, $ac, 'skipped'); return ['You do not have that much gold.', '']; }
            $db->prepare('UPDATE sf_auc_lots SET leader_max = :m WHERE id = :i')->execute([':m' => $max, ':i' => $lotId]);
            $db->commit(); sf_auc_ac($db, $ac, 'ok');
            return ['', 'leading'];
        }
        if ($max < $min) { $db->rollBack(); sf_auc_ac($db, $ac, 'skipped'); return ['The lowest bid now is ' . number_format($min) . ' gold.', '']; }
        if (!sf_ew_change($db, $pid, 'gold', -$max)) { $db->rollBack(); sf_auc_ac($db, $ac, 'skipped'); return ['You do not have that much gold.', '']; }
        $name = mb_substr((string) $player['name'], 0, 40);
        $state = 'leading';
        if ($leader === 0) {
            $newPrice = (int) $lot['start_price'];
            $db->prepare('UPDATE sf_auc_lots SET leader_id = :p, leader_name = :n, leader_max = :m, price = :pr, bids = bids + 1 WHERE id = :i')
               ->execute([':p' => $pid, ':n' => $name, ':m' => $max, ':pr' => $newPrice, ':i' => $lotId]);
        } elseif ($max > (int) $lot['leader_max']) {
            $newPrice = min($max, (int) $lot['leader_max'] + sf_auc_step((int) $lot['leader_max']));
            sf_ew_payout_add($db, $leader, (int) $lot['leader_max'], 0, 'auction', 'Outbid on "' . $lot['title'] . '" — your bid came back');
            sf_ew_mail($db, $leader, 'Outbid!', 'Someone outbid you on "' . $lot['title'] . '". Your gold is waiting in Menu - Auction House (Collect). Bid again before it ends!');
            $db->prepare('UPDATE sf_auc_lots SET leader_id = :p, leader_name = :n, leader_max = :m, price = :pr, bids = bids + 1 WHERE id = :i')
               ->execute([':p' => $pid, ':n' => $name, ':m' => $max, ':pr' => $newPrice, ':i' => $lotId]);
        } else {
            /* The leader's hidden maximum beats this bid: the price rises, the leader stays. */
            $newPrice = min((int) $lot['leader_max'], $max + sf_auc_step($max));
            sf_ew_payout_add($db, $pid, $max, 0, 'auction', 'Bid on "' . $lot['title'] . '" was beaten at once — your gold came back');
            $db->prepare('UPDATE sf_auc_lots SET price = :pr, bids = bids + 1 WHERE id = :i')->execute([':pr' => $newPrice, ':i' => $lotId]);
            $state = 'outbid';
        }
        $db->prepare('INSERT INTO sf_auc_bids (lot_id, player_id, player_name, amount, created) VALUES (:l, :p, :n, :a, :t)')
           ->execute([':l' => $lotId, ':p' => $pid, ':n' => $name, ':a' => $state === 'leading' ? $newPrice : $max, ':t' => time()]);
        $snipe = max(0, (int) sf_auc_setting('aucSnipeSeconds', 120));
        if ($snipe > 0 && (int) $lot['ends'] - time() < $snipe) {
            $db->prepare('UPDATE sf_auc_lots SET ends = :e WHERE id = :i')->execute([':e' => time() + $snipe, ':i' => $lotId]);
        }
        $db->commit(); sf_auc_ac($db, $ac, 'ok');
        return ['', $state];
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        sf_auc_ac($db, $ac, 'failed');
        throw $e;
    }
}

/** Dutch: buy now at the current price. Returns [error, where]. */
function sf_auc_buy_dutch(PDO $db, array $player, int $lotId, int $seenPrice): array
{
    if (!sf_auc_enabled()) return ['The Auction House is closed right now.', ''];
    $pid = (int) $player['ID'];
    $ac = function_exists('sf_ac_external_begin') ? sf_ac_external_begin($db, $pid, 'webshop.auction', ['lot' => $lotId]) : null;
    try {
        $db->beginTransaction();
        $st = $db->prepare("SELECT * FROM sf_auc_lots WHERE id = :i AND status = 'live' AND kind = 'dutch' FOR UPDATE");
        $st->execute([':i' => $lotId]);
        $lot = $st->fetch(PDO::FETCH_ASSOC);
        if (!$lot || (int) $lot['ends'] <= time()) { $db->rollBack(); sf_auc_ac($db, $ac, 'skipped'); return ['Too late — this one is gone.', '']; }
        $price = sf_auc_dutch_price($lot);
        if ($seenPrice > 0 && $price > $seenPrice) { $db->rollBack(); sf_auc_ac($db, $ac, 'skipped'); return ['The price changed. Please look again.', '']; }
        if (!sf_ew_change($db, $pid, 'gold', -$price)) { $db->rollBack(); sf_auc_ac($db, $ac, 'skipped'); return ['You need ' . number_format($price) . ' gold.', '']; }
        $db->prepare("UPDATE sf_auc_lots SET status = 'sold', price = :p, leader_id = :l, leader_name = :n, leader_max = :p2, bids = 1, settled = :t, ends = :t2 WHERE id = :i")
           ->execute([':p' => $price, ':p2' => $price, ':l' => $pid, ':n' => mb_substr((string) $player['name'], 0, 40), ':t' => time(), ':t2' => time(), ':i' => $lotId]);
        $db->prepare('INSERT INTO sf_auc_bids (lot_id, player_id, player_name, amount, created) VALUES (:l, :p, :n, :a, :t)')
           ->execute([':l' => $lotId, ':p' => $pid, ':n' => mb_substr((string) $player['name'], 0, 40), ':a' => $price, ':t' => time()]);
        $where = sf_auc_deliver($db, $lot, $pid, true);
        $db->commit(); sf_auc_ac($db, $ac, 'ok');
        return ['', $where];
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        sf_auc_ac($db, $ac, 'failed');
        throw $e;
    }
}

function sf_auc_ac(PDO $db, ?array $ac, string $outcome): void
{
    if (function_exists('sf_ac_external_finish')) sf_ac_external_finish($db, $ac, $outcome);
}

/** Admin: cancel a live lot (the leader gets his gold back). */
function sf_auc_cancel(PDO $db, int $lotId): bool
{
    $db->beginTransaction();
    try {
        $st = $db->prepare("SELECT * FROM sf_auc_lots WHERE id = :i AND status = 'live' FOR UPDATE");
        $st->execute([':i' => $lotId]);
        $lot = $st->fetch(PDO::FETCH_ASSOC);
        if (!$lot) { $db->rollBack(); return false; }
        if ((int) $lot['leader_id'] > 0 && $lot['kind'] === 'english') sf_ew_payout_add($db, (int) $lot['leader_id'], (int) $lot['leader_max'], 0, 'auction', 'Auction #' . $lotId . ' was cancelled — your bid came back');
        $db->prepare("UPDATE sf_auc_lots SET status = 'cancelled', settled = :t WHERE id = :i")->execute([':t' => time(), ':i' => $lotId]);
        $db->commit();
        return true;
    } catch (Throwable $e) { if ($db->inTransaction()) $db->rollBack(); throw $e; }
}

function sf_auc_tick(PDO $db): void
{
    sf_auc_settle($db);
    sf_auc_autostock($db);
}

}
