<?php
/**
 * menu/sections/admin/trade.php — MARKETPLACE admin (2026-12)
 *
 * See every offer and sale, search by player, and take an offer off the market
 * (the seller gets the goods back with "Collect"). Rules: Game Settings → Marketplace.
 * ⚠️ CSRF and $adminPost come from the admin shell.
 */

declare(strict_types=1);

require_once dirname(__DIR__, 3) . '/sf/market.php';

/** @var PDO $db @var array $player @var string $csrf @var bool $adminPost
 *  @var string $adminMsg @var string $adminErr */

sf_mk_schema($db);
sf_mk_expire($db);

if ($adminPost && ($_POST['act'] ?? '') === 'remove') {
    $id = (int) ($_POST['lid'] ?? 0);
    $st = $db->prepare("UPDATE sf_market_listings SET status = 'cancelled' WHERE id = :i AND status = 'active'");
    $st->execute([':i' => $id]);
    if ($st->rowCount() === 1) {
        sf_admin_audit($db, $player, 'market.remove', $id, []);
        $adminMsg = 'Offer #' . $id . ' removed. The seller gets it back with “Collect”.';
    } else {
        $adminErr = 'That offer is not active.';
    }
}

$e = static fn($v): string => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
$who = trim((string) ($_GET['q'] ?? ''));
$w = ''; $a = [];
if ($who !== '') { $w = ' AND (seller_name = :q OR buyer_name = :q2 OR item_name LIKE :q3)'; $a = [':q' => $who, ':q2' => $who, ':q3' => '%' . $who . '%']; }
$act = $db->prepare("SELECT * FROM sf_market_listings WHERE status = 'active'$w ORDER BY id DESC LIMIT 100");
$act->execute($a);
$active = $act->fetchAll(PDO::FETCH_ASSOC);
$sold = $db->prepare("SELECT * FROM sf_market_listings WHERE status = 'sold'$w ORDER BY sold_at DESC LIMIT 100");
$sold->execute($a);
$sales = $sold->fetchAll(PDO::FETCH_ASSOC);
$st = sf_mk_stats($db);
$taxMush = (int) $db->query("SELECT COALESCE(SUM(tax),0) FROM sf_market_listings WHERE status='sold' AND currency='mush'")->fetchColumn();
$res = sf_ew_resources();
$what = static fn($l) => $l['kind'] === 'item' ? $l['item_name'] . ' (' . $l['item_rarity'] . ')' : number_format((int) $l['res_qty']) . ' ' . ($res[$l['res_key']][0] ?? $l['res_key']);
?>
<h2 style="text-align:left">Marketplace</h2>
<p class="hint">Tax, limits and prices: <a href="?s=admin&amp;p=gamesettings">Game Settings → Marketplace</a>.
  Active offers: <b><?= number_format($st['active'] ?? 0) ?></b> · sold in 24h: <b><?= number_format($st['sold24'] ?? 0) ?></b> ·
  gold removed by tax (all time): <b><?= number_format($st['taxgold'] ?? 0) ?></b> · mushrooms removed by tax: <b><?= number_format($taxMush) ?></b></p>
<?php if ($adminMsg !== ''): ?><div class="msg ok"><?= $e($adminMsg) ?></div><?php endif; ?>
<?php if ($adminErr !== ''): ?><div class="msg err"><?= $e($adminErr) ?></div><?php endif; ?>

<div class="panel">
  <form method="get" class="adm-form" style="max-width:520px">
    <input type="hidden" name="s" value="admin"><input type="hidden" name="p" value="trade">
    <div><label>Player name or item name</label><input type="text" name="q" value="<?= $e($who) ?>"></div>
    <div><button type="submit">Search</button></div>
  </form>
</div>

<div class="panel">
  <h2 style="text-align:left">Active offers</h2>
  <?php if (!$active): ?><div class="empty">None.</div><?php else: ?>
  <div class="adm-scroll"><table class="adm-tbl"><thead><tr><th>#</th><th>Seller</th><th>Offer</th><th>Price</th><th>Ends</th><th></th></tr></thead><tbody>
    <?php foreach ($active as $l): ?>
      <tr><td><?= (int) $l['id'] ?></td><td><?= $e($l['seller_name']) ?></td><td><?= $e($what($l)) ?></td>
        <td><?= number_format((int) $l['price']) ?> <?= $l['currency'] === 'mush' ? 'mush' : 'gold' ?></td>
        <td><?= $e(date('Y-m-d H:i', (int) $l['expires'])) ?></td>
        <td><form method="post" onsubmit="return confirm('Remove this offer? The seller gets it back.')">
          <input type="hidden" name="t" value="<?= $e($csrf) ?>"><input type="hidden" name="lid" value="<?= (int) $l['id'] ?>">
          <button type="submit" class="ghost" name="act" value="remove">Remove</button></form></td></tr>
    <?php endforeach; ?>
  </tbody></table></div>
  <?php endif; ?>
</div>

<div class="panel">
  <h2 style="text-align:left">Sales</h2>
  <?php if (!$sales): ?><div class="empty">None.</div><?php else: ?>
  <div class="adm-scroll"><table class="adm-tbl"><thead><tr><th>When</th><th>Seller</th><th>Buyer</th><th>Offer</th><th>Price</th><th>Tax</th></tr></thead><tbody>
    <?php foreach ($sales as $l): ?>
      <tr><td><?= $e(date('Y-m-d H:i', (int) $l['sold_at'])) ?></td><td><?= $e($l['seller_name']) ?></td><td><?= $e($l['buyer_name']) ?></td>
        <td><?= $e($what($l)) ?></td><td><?= number_format((int) $l['price']) ?> <?= $l['currency'] === 'mush' ? 'mush' : 'gold' ?></td><td><?= number_format((int) $l['tax']) ?></td></tr>
    <?php endforeach; ?>
  </tbody></table></div>
  <?php endif; ?>
</div>
