<?php
/**
 * sf/market.php — MARKETPLACE (2026-12)
 *
 * Players sell items (equipment, gems) and resources to each other.
 *
 * Money and goods are always safe:
 *   · Listing an item takes it out of the seller's backpack at once (escrow);
 *     listing resources takes them at once. Nothing can be sold twice.
 *   · A purchase is one transaction: the listing is marked sold only if it was
 *     still for sale, and only if the buyer could pay.
 *   · The seller's money goes to his Market wallet and he collects it himself.
 *     Every change to a player's own gold/items happens inside HIS OWN lock
 *     (the page POST), so a running game request can never overwrite it.
 *   · Expired or cancelled goods also wait in the wallet / storage until the
 *     seller collects them.
 *
 * Rules (Admin → Game Settings → Marketplace): tax, max listings, duration,
 * price limits, mushroom prices, minimum level, same-IP block.
 */

declare(strict_types=1);

require_once __DIR__ . '/economy_web.php';
require_once __DIR__ . '/item_sets.php';

if (!function_exists('sf_mk_enabled')) {

function sf_mk_setting(string $k, $default) { return $GLOBALS[$k] ?? $default; }
function sf_mk_enabled(): bool { return (bool) sf_mk_setting('marketEnabled', true); }
function sf_mk_tax_pct(): float { return max(0.0, min(90.0, (float) sf_mk_setting('marketTaxPct', 5))); }
function sf_mk_max_listings(): int { return max(1, (int) sf_mk_setting('marketMaxListings', 10)); }
function sf_mk_min_level(): int { return max(1, (int) sf_mk_setting('marketMinLevel', 50)); }
function sf_mk_durations(): array { return [1 => '1 day', 2 => '2 days', 3 => '3 days', 7 => '7 days']; }
function sf_mk_max_days(): int { return max(1, (int) sf_mk_setting('marketMaxDays', 3)); }

/** Resources that may be traded (gold and mushrooms are the currencies, not goods). */
function sf_mk_trade_resources(): array
{
    $all = sf_ew_resources();
    $out = [];
    foreach (['metal', 'arcane', 'wood', 'stone', 'soul', 'hourglass'] as $k) $out[$k] = $all[$k];
    if ((bool) sf_mk_setting('marketAllowLucky', false)) $out['luckycoin'] = $all['luckycoin'];
    return $out;
}

/** Item types that may be listed: equipment 1-10 and gems (15). */
function sf_mk_item_allowed(int $type): bool
{
    return ($type >= 1 && $type <= 10) || $type === 15;
}

function sf_mk_schema(PDO $db): void
{
    static $done = false;
    if ($done) return;
    sf_ew_schema($db);
    $db->exec("CREATE TABLE IF NOT EXISTS sf_market_listings (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
        seller_id INT NOT NULL, seller_name VARCHAR(40) NOT NULL DEFAULT '',
        kind VARCHAR(4) NOT NULL,                       -- item | res
        res_key VARCHAR(16) NOT NULL DEFAULT '', res_qty BIGINT NOT NULL DEFAULT 0,
        item_json TEXT NULL, item_type TINYINT NOT NULL DEFAULT 0, item_class TINYINT NOT NULL DEFAULT 0,
        item_rarity VARCHAR(10) NOT NULL DEFAULT '', item_name VARCHAR(120) NOT NULL DEFAULT '',
        set_key VARCHAR(40) NOT NULL DEFAULT '',
        price BIGINT NOT NULL, currency VARCHAR(5) NOT NULL DEFAULT 'gold',
        status VARCHAR(10) NOT NULL DEFAULT 'active',    -- active | sold | cancelled | expired | returned
        created INT NOT NULL, expires INT NOT NULL,
        buyer_id INT NOT NULL DEFAULT 0, buyer_name VARCHAR(40) NOT NULL DEFAULT '',
        sold_at INT NOT NULL DEFAULT 0, tax BIGINT NOT NULL DEFAULT 0,
        KEY k_browse (status, kind, item_type, id), KEY k_seller (seller_id, status), KEY k_sold (status, sold_at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $db->exec("CREATE TABLE IF NOT EXISTS sf_market_wallet (
        player_id INT NOT NULL PRIMARY KEY, gold BIGINT NOT NULL DEFAULT 0, mush BIGINT NOT NULL DEFAULT 0,
        earned_total BIGINT NOT NULL DEFAULT 0, updated INT NOT NULL DEFAULT 0
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $done = true;
}

/** Mark listings whose time ran out as expired (goods wait for the seller). */
function sf_mk_expire(PDO $db): void
{
    $db->prepare("UPDATE sf_market_listings SET status = 'expired' WHERE status = 'active' AND expires <= :t")
       ->execute([':t' => time()]);
}

function sf_mk_wallet(PDO $db, int $pid): array
{
    $st = $db->prepare('SELECT gold, mush, earned_total FROM sf_market_wallet WHERE player_id = :p');
    $st->execute([':p' => $pid]);
    $w = $st->fetch(PDO::FETCH_ASSOC) ?: ['gold' => 0, 'mush' => 0, 'earned_total' => 0];
    $q = $db->prepare("SELECT COUNT(*) FROM sf_market_listings WHERE seller_id = :p AND status IN ('expired','cancelled')");
    $q->execute([':p' => $pid]);
    $w['returns'] = (int) $q->fetchColumn();
    return array_map('intval', $w);
}

function sf_mk_active_count(PDO $db, int $pid): int
{
    $st = $db->prepare("SELECT COUNT(*) FROM sf_market_listings WHERE seller_id = :p AND status = 'active'");
    $st->execute([':p' => $pid]);
    return (int) $st->fetchColumn();
}

/** Common checks for selling. Returns '' or an error. */
function sf_mk_can_sell(PDO $db, array $player): string
{
    if (!sf_mk_enabled()) return 'The Marketplace is closed right now.';
    if ((int) $player['lvl'] < sf_mk_min_level()) return 'You can trade from level ' . sf_mk_min_level() . '.';
    if (sf_mk_active_count($db, (int) $player['ID']) >= sf_mk_max_listings()) return 'You already have ' . sf_mk_max_listings() . ' things for sale. Wait for a sale or cancel one.';
    return '';
}

/** Validate price + currency for one listing. Returns [price, currency, error]. */
function sf_mk_price(string $rawPrice, string $currency, string $rarity): array
{
    $price = (int) preg_replace('/[^0-9]/', '', $rawPrice);
    $currency = $currency === 'mush' ? 'mush' : 'gold';
    if ($currency === 'mush') {
        if (!(bool) sf_mk_setting('marketMushPrices', true)) return [0, $currency, 'Selling for mushrooms is switched off.'];
        if ((bool) sf_mk_setting('marketMushOnlyLegendary', true) && !in_array($rarity, ['legendary', 'set'], true)) {
            return [0, $currency, 'Only legendary items and set pieces can be sold for mushrooms.'];
        }
        $max = max(1, (int) sf_mk_setting('marketMaxPriceMush', 100000));
    } else {
        $max = max(1, (int) sf_mk_setting('marketMaxPriceGold', 1000000000000));
    }
    if ($price < 1) return [0, $currency, 'Enter a price.'];
    if ($price > $max) return [0, $currency, 'The highest price is ' . number_format($max) . ($currency === 'mush' ? ' mushrooms.' : ' gold.')];
    return [$price, $currency, ''];
}

function sf_mk_expires(int $days): int
{
    $days = max(1, min(sf_mk_max_days(), $days));
    return time() + $days * 86400;
}

/** Put an item from the backpack up for sale. $itemId = items.ID. Returns '' or an error. */
function sf_mk_list_item(PDO $db, array $player, int $itemId, string $rawPrice, string $currency, int $days): string
{
    $pid = (int) $player['ID'];
    if (($err = sf_mk_can_sell($db, $player)) !== '') return $err;
    $st = $db->prepare('SELECT * FROM items WHERE ID = :i AND owner = :p AND ((slot >= 0 AND slot < 5) OR (slot >= 100 AND slot < 1000))');
    $st->execute([':i' => $itemId, ':p' => $pid]);
    $row = $st->fetch(PDO::FETCH_ASSOC);
    if (!$row) return 'That item is not in your backpack any more.';
    $v = sf_ew_item_view($row);
    if (!sf_mk_item_allowed($v['type'])) return 'This kind of item cannot be sold on the Marketplace.';
    [$price, $currency, $perr] = sf_mk_price($rawPrice, $currency, $v['rarity']);
    if ($perr !== '') return $perr;

    $keep = [];
    foreach (sf_ew_item_cols() as $c) $keep[$c] = (int) $row[$c];
    $db->beginTransaction();
    try {
        $del = $db->prepare('DELETE FROM items WHERE ID = :i AND owner = :p');
        $del->execute([':i' => $itemId, ':p' => $pid]);
        if ($del->rowCount() !== 1) { $db->rollBack(); return 'That item is not in your backpack any more.'; }
        $db->prepare('INSERT INTO sf_market_listings (seller_id, seller_name, kind, item_json, item_type, item_class, item_rarity, item_name, set_key, price, currency, created, expires)
                      VALUES (:s, :sn, \'item\', :j, :t, :c, :r, :n, :sk, :pr, :cu, :cr, :ex)')
           ->execute([':s' => $pid, ':sn' => mb_substr((string) $player['name'], 0, 40), ':j' => json_encode($keep),
                      ':t' => $v['type'], ':c' => $v['class'], ':r' => $v['rarity'], ':n' => mb_substr($v['name'], 0, 120),
                      ':sk' => (string) ($v['set'] ?? ''), ':pr' => $price, ':cu' => $currency, ':cr' => time(), ':ex' => sf_mk_expires($days)]);
        $db->prepare('UPDATE players SET renew = 1 WHERE ID = :p')->execute([':p' => $pid]);
        $db->commit();
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        throw $e;
    }
    return '';
}

/** Put resources up for sale. */
function sf_mk_list_res(PDO $db, array $player, string $res, string $rawQty, string $rawPrice, int $days): string
{
    $pid = (int) $player['ID'];
    if (($err = sf_mk_can_sell($db, $player)) !== '') return $err;
    if (!isset(sf_mk_trade_resources()[$res])) return 'This resource cannot be traded.';
    $qty = (int) preg_replace('/[^0-9]/', '', $rawQty);
    if ($qty < 1) return 'Enter an amount.';
    [$price, $currency, $perr] = sf_mk_price($rawPrice, 'gold', 'normal');
    if ($perr !== '') return $perr;
    $db->beginTransaction();
    try {
        if (!sf_ew_change($db, $pid, $res, -$qty)) { $db->rollBack(); return 'You do not have that much ' . sf_mk_trade_resources()[$res][0] . '.'; }
        $db->prepare('INSERT INTO sf_market_listings (seller_id, seller_name, kind, res_key, res_qty, price, currency, created, expires)
                      VALUES (:s, :sn, \'res\', :k, :q, :pr, \'gold\', :cr, :ex)')
           ->execute([':s' => $pid, ':sn' => mb_substr((string) $player['name'], 0, 40), ':k' => $res, ':q' => $qty,
                      ':pr' => $price, ':cr' => time(), ':ex' => sf_mk_expires($days)]);
        $db->commit();
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        throw $e;
    }
    return '';
}

/** Same network? (registration IP or last IP equal). */
function sf_mk_same_ip(PDO $db, int $a, int $b): bool
{
    $st = $db->prepare('SELECT ID, ip, reg_ip FROM players WHERE ID IN (:a, :b)');
    $st->execute([':a' => $a, ':b' => $b]);
    $r = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $x) $r[(int) $x['ID']] = $x;
    if (!isset($r[$a], $r[$b])) return false;
    $ips = static fn($x) => array_filter([trim((string) $x['ip']), trim((string) $x['reg_ip'])], static fn($v) => $v !== '' && $v !== '0' && $v !== '127.0.0.1' && $v !== '::1');
    return (bool) array_intersect($ips($r[$a]), $ips($r[$b]));
}

/** Buy a listing. Returns ['ok'=>bool,'error'=>string,'where'=>bag|storage|res]. */
function sf_mk_buy(PDO $db, array $buyer, int $listingId): array
{
    $pid = (int) $buyer['ID'];
    if (!sf_mk_enabled()) return ['ok' => false, 'error' => 'The Marketplace is closed right now.'];
    if ((int) $buyer['lvl'] < sf_mk_min_level()) return ['ok' => false, 'error' => 'You can trade from level ' . sf_mk_min_level() . '.'];
    $st = $db->prepare('SELECT * FROM sf_market_listings WHERE id = :i');
    $st->execute([':i' => $listingId]);
    $l = $st->fetch(PDO::FETCH_ASSOC);
    if (!$l || $l['status'] !== 'active' || (int) $l['expires'] <= time()) return ['ok' => false, 'error' => 'This offer is not for sale any more.'];
    if ((int) $l['seller_id'] === $pid) return ['ok' => false, 'error' => 'You cannot buy your own offer. Cancel it in "My offers".'];
    if ((bool) sf_mk_setting('marketBlockSameIp', true) && sf_mk_same_ip($db, $pid, (int) $l['seller_id'])) {
        return ['ok' => false, 'error' => 'You cannot trade with an account from the same network.'];
    }
    $price = (int) $l['price']; $cur = $l['currency'] === 'mush' ? 'mush' : 'gold';
    $tax = (int) floor($price * sf_mk_tax_pct() / 100);

    $ac = function_exists('sf_ac_external_begin') ? sf_ac_external_begin($db, $pid, 'webshop.market', ['listing' => $listingId]) : null;
    $where = 'res';
    try {
        $db->beginTransaction();
        $up = $db->prepare("UPDATE sf_market_listings SET status = 'sold', buyer_id = :b, buyer_name = :bn, sold_at = :t, tax = :tax
                            WHERE id = :i AND status = 'active' AND expires > :t2");
        $up->execute([':b' => $pid, ':bn' => mb_substr((string) $buyer['name'], 0, 40), ':t' => time(), ':t2' => time(), ':tax' => $tax, ':i' => $listingId]);
        if ($up->rowCount() !== 1) { $db->rollBack(); sf_mk_ac_end($db, $ac, 'skipped'); return ['ok' => false, 'error' => 'Someone was faster — this offer is gone.']; }
        if (!sf_ew_change($db, $pid, $cur, -$price)) {
            $db->rollBack(); sf_mk_ac_end($db, $ac, 'skipped');
            return ['ok' => false, 'error' => 'You do not have enough ' . ($cur === 'mush' ? 'mushrooms' : 'gold') . '.'];
        }
        if ($l['kind'] !== 'item' && in_array($l['res_key'], ['wood', 'stone'], true)) {
            require_once __DIR__ . '/rewards.php';
            $store = $db->prepare('SELECT b0, wood, stone FROM fortress WHERE owner = ? FOR UPDATE');
            $store->execute([$pid]);
            $fort = $store->fetch(PDO::FETCH_ASSOC);
            $resource = $l['res_key'] === 'wood' ? 1 : 2;
            if (!$fort || !sf_reward_load_fortress() || Fortress::room($fort, $resource) < (int)$l['res_qty']) {
                $db->rollBack(); sf_mk_ac_end($db, $ac, 'skipped');
                return ['ok' => false, 'error' => 'You need more fortress storage space for this purchase.'];
            }
        }
        if ($l['kind'] === 'item') {
            $where = sf_ew_give_item($db, $pid, (array) json_decode((string) $l['item_json'], true), 'market', (string) $l['item_name']);
        } else {
            if (!sf_ew_change($db, $pid, (string) $l['res_key'], (int) $l['res_qty'])) {
                $db->rollBack(); sf_mk_ac_end($db, $ac, 'skipped');
                return ['ok' => false, 'error' => 'You cannot receive ' . (sf_ew_resources()[$l['res_key']][0] ?? 'this') . ' yet (unlock the fortress / underworld first).'];
            }
        }
        $col = $cur === 'mush' ? 'mush' : 'gold';
        $net = $price - $tax;
        $db->prepare("INSERT INTO sf_market_wallet (player_id, $col, earned_total, updated) VALUES (:p, :a, :e, :t)
                      ON DUPLICATE KEY UPDATE $col = $col + :a2, earned_total = earned_total + :e2, updated = :t2")
           ->execute([':p' => (int) $l['seller_id'], ':a' => $net, ':a2' => $net, ':e' => $cur === 'gold' ? $net : 0,
                      ':e2' => $cur === 'gold' ? $net : 0, ':t' => time(), ':t2' => time()]);
        $db->commit();
        sf_mk_ac_end($db, $ac, 'ok');
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        sf_mk_ac_end($db, $ac, 'failed');
        throw $e;
    }
    return ['ok' => true, 'error' => '', 'where' => $where, 'listing' => $l];
}

function sf_mk_ac_end(PDO $db, ?array $ac, string $outcome): void
{
    if (function_exists('sf_ac_external_finish')) sf_ac_external_finish($db, $ac, $outcome);
}

/** Cancel one of my active offers (goods come back when I collect). */
function sf_mk_cancel(PDO $db, int $pid, int $listingId): string
{
    $st = $db->prepare("UPDATE sf_market_listings SET status = 'cancelled' WHERE id = :i AND seller_id = :p AND status = 'active'");
    $st->execute([':i' => $listingId, ':p' => $pid]);
    if ($st->rowCount() !== 1) return 'This offer is not for sale any more.';
    return '';
}

/**
 * Collect: earnings into my gold/mushrooms, and my cancelled/expired goods back.
 * Returns [gold, mush, items, resources(label list), error].
 */
function sf_mk_collect(PDO $db, int $pid): array
{
    $gold = $mush = 0; $items = 0; $resBack = []; $err = '';
    $ac = function_exists('sf_ac_external_begin') ? sf_ac_external_begin($db, $pid, 'webshop.market', ['collect' => 1]) : null;
    try {
        $db->beginTransaction();
        $w = $db->prepare('SELECT gold, mush FROM sf_market_wallet WHERE player_id = :p FOR UPDATE');
        $w->execute([':p' => $pid]);
        $row = $w->fetch(PDO::FETCH_ASSOC);
        if ($row) {
            $gold = (int) $row['gold']; $mush = (int) $row['mush'];
            if ($gold > 0) sf_ew_change($db, $pid, 'gold', $gold);
            if ($mush > 0) sf_ew_change($db, $pid, 'mush', $mush);
            $db->prepare('UPDATE sf_market_wallet SET gold = 0, mush = 0, updated = :t WHERE player_id = :p')->execute([':t' => time(), ':p' => $pid]);
        }
        $q = $db->prepare("SELECT * FROM sf_market_listings WHERE seller_id = :p AND status IN ('expired','cancelled') FOR UPDATE");
        $q->execute([':p' => $pid]);
        $res = sf_ew_resources();
        foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $l) {
            if ($l['kind'] === 'item') {
                sf_ew_give_item($db, $pid, (array) json_decode((string) $l['item_json'], true), 'market', 'Returned: ' . $l['item_name']);
                $items++;
            } else {
                if (!sf_ew_change($db, $pid, (string) $l['res_key'], (int) $l['res_qty'])) continue;
                $resBack[] = number_format((int) $l['res_qty']) . ' ' . ($res[$l['res_key']][0] ?? $l['res_key']);
            }
            $db->prepare("UPDATE sf_market_listings SET status = 'returned' WHERE id = :i")->execute([':i' => (int) $l['id']]);
        }
        $db->commit();
        sf_mk_ac_end($db, $ac, 'ok');
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        sf_mk_ac_end($db, $ac, 'failed');
        throw $e;
    }
    return [$gold, $mush, $items, $resBack, $err];
}

/**
 * Browse active item offers.
 * $f: type, rarity, class, q (name), sort (new|cheap|dear), cur (gold|mush|''), page.
 */
function sf_mk_browse_items(PDO $db, array $f, int $perPage = 24): array
{
    $w = ["status = 'active'", "kind = 'item'", 'expires > :now'];
    $a = [':now' => time()];
    if (!empty($f['type']))   { $w[] = 'item_type = :t'; $a[':t'] = (int) $f['type']; }
    if (!empty($f['rarity']) && in_array($f['rarity'], ['normal', 'epic', 'legendary', 'set'], true)) { $w[] = 'item_rarity = :r'; $a[':r'] = $f['rarity']; }
    if (!empty($f['class']))  { $w[] = '(item_class = :c OR item_class = 0)'; $a[':c'] = (int) $f['class']; }
    if (!empty($f['cur']) && in_array($f['cur'], ['gold', 'mush'], true)) { $w[] = 'currency = :cu'; $a[':cu'] = $f['cur']; }
    if (($f['q'] ?? '') !== '') { $w[] = 'item_name LIKE :q'; $a[':q'] = '%' . str_replace(['%', '_'], ['\\%', '\\_'], (string) $f['q']) . '%'; }
    $order = ['new' => 'id DESC', 'cheap' => 'currency ASC, price ASC', 'dear' => 'currency DESC, price DESC', 'ending' => 'expires ASC'][$f['sort'] ?? 'new'] ?? 'id DESC';
    $where = implode(' AND ', $w);
    $cnt = $db->prepare("SELECT COUNT(*) FROM sf_market_listings WHERE $where");
    $cnt->execute($a);
    $total = (int) $cnt->fetchColumn();
    $page = max(1, (int) ($f['page'] ?? 1));
    $off = ($page - 1) * $perPage;
    $st = $db->prepare("SELECT * FROM sf_market_listings WHERE $where ORDER BY $order LIMIT $perPage OFFSET $off");
    $st->execute($a);
    return ['rows' => $st->fetchAll(PDO::FETCH_ASSOC) ?: [], 'total' => $total, 'page' => $page, 'pages' => max(1, (int) ceil($total / $perPage))];
}

/** Active resource offers, cheapest price per unit first. */
function sf_mk_browse_res(PDO $db, string $res = ''): array
{
    $sql = "SELECT *, price / res_qty AS unit FROM sf_market_listings WHERE status = 'active' AND kind = 'res' AND expires > :now";
    $a = [':now' => time()];
    if ($res !== '') { $sql .= ' AND res_key = :k'; $a[':k'] = $res; }
    $st = $db->prepare($sql . ' ORDER BY res_key, unit ASC LIMIT 200');
    $st->execute($a);
    return $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
}

function sf_mk_mine(PDO $db, int $pid, int $limit = 60): array
{
    $st = $db->prepare("SELECT * FROM sf_market_listings WHERE seller_id = :p AND status <> 'returned' ORDER BY FIELD(status,'active','expired','cancelled','sold'), id DESC LIMIT " . max(1, $limit));
    $st->execute([':p' => $pid]);
    return $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
}

function sf_mk_bought(PDO $db, int $pid, int $limit = 30): array
{
    $st = $db->prepare("SELECT * FROM sf_market_listings WHERE buyer_id = :p AND status = 'sold' ORDER BY sold_at DESC LIMIT " . max(1, $limit));
    $st->execute([':p' => $pid]);
    return $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
}

/** Recent sales on the server (price history). */
function sf_mk_recent_sales(PDO $db, int $limit = 20): array
{
    $st = $db->prepare("SELECT * FROM sf_market_listings WHERE status = 'sold' ORDER BY sold_at DESC LIMIT " . max(1, $limit));
    $st->execute();
    return $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
}

/**
 * Price guide: average of the last 10 sales for the same set piece / same item
 * name, or gold per unit for a resource. Returns [avg, count, currency] or null.
 */
function sf_mk_price_guide(PDO $db, array $l): ?array
{
    if ($l['kind'] === 'res') {
        $st = $db->prepare("SELECT price / res_qty u FROM sf_market_listings WHERE status = 'sold' AND kind = 'res' AND res_key = :k ORDER BY sold_at DESC LIMIT 10");
        $st->execute([':k' => $l['res_key']]);
        $u = array_map('floatval', $st->fetchAll(PDO::FETCH_COLUMN));
        return $u ? [array_sum($u) / count($u), count($u), 'gold'] : null;
    }
    $st = $db->prepare("SELECT price FROM sf_market_listings WHERE status = 'sold' AND kind = 'item' AND item_name = :n AND item_type = :t AND currency = :c ORDER BY sold_at DESC LIMIT 10");
    $st->execute([':n' => $l['item_name'], ':t' => (int) $l['item_type'], ':c' => $l['currency']]);
    $p = array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN));
    return $p ? [array_sum($p) / count($p), count($p), $l['currency']] : null;
}

function sf_mk_stats(PDO $db): array
{
    $day = time() - 86400;
    $r = $db->query("SELECT
        (SELECT COUNT(*) FROM sf_market_listings WHERE status = 'active' AND expires > UNIX_TIMESTAMP()) active,
        (SELECT COUNT(*) FROM sf_market_listings WHERE status = 'sold' AND sold_at > $day) sold24,
        (SELECT COALESCE(SUM(price),0) FROM sf_market_listings WHERE status = 'sold' AND currency = 'gold' AND sold_at > $day) gold24,
        (SELECT COALESCE(SUM(tax),0) FROM sf_market_listings WHERE status = 'sold' AND currency = 'gold') taxgold")->fetch(PDO::FETCH_ASSOC);
    return array_map('intval', $r ?: []);
}

/** Items in my backpack that can be sold. */
function sf_mk_sellable(PDO $db, int $pid): array
{
    $st = $db->prepare('SELECT * FROM items WHERE owner = :p AND ((slot >= 0 AND slot < 5) OR (slot >= 100 AND slot < 1000)) ORDER BY slot');
    $st->execute([':p' => $pid]);
    $out = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $v = sf_ew_item_view($row);
        if (!sf_mk_item_allowed($v['type'])) continue;
        $out[] = ['row' => $row, 'view' => $v];
    }
    return $out;
}

}
