<?php
/**
 * shop/pages/trade.php — MARKETPLACE (2026-12)
 *
 * Tabs: Items · Resources · Sell · My offers. Engine: sf/market.php.
 * POST runs inside the shop's per-player lock and needs the page's form token.
 */

declare(strict_types=1);

if (!isset($index) || !$index) exit;

require_once __DIR__ . '/../../sf/market.php';

/** @var PDO $db @var array $player */

sf_mk_schema($db);
sf_mk_expire($db);

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' && isset($_POST['mk_act'])) {
    $act = (string) $_POST['mk_act'];
    $pid = (int) $player['ID'];
    $err = ''; $ok = '';
    try {
        if (!sf_ew_csrf_ok('market')) {
            $err = 'The page was out of date. Please try again.';
        } elseif ($act === 'buy') {
            $r = sf_mk_buy($db, $player, (int) ($_POST['lid'] ?? 0));
            if (!$r['ok']) $err = $r['error'];
            else {
                $l = $r['listing'];
                $what = $l['kind'] === 'item' ? $l['item_name'] : number_format((int) $l['res_qty']) . ' ' . (sf_ew_resources()[$l['res_key']][0] ?? '');
                $ok = 'Bought: ' . $what . ($r['where'] === 'storage' ? ' — your backpack is full, it waits in Storage (Menu → Chests).' : ($l['kind'] === 'item' ? ' — it is in your backpack.' : '.'));
            }
        } elseif ($act === 'sell_item') {
            $err = sf_mk_list_item($db, $player, (int) ($_POST['iid'] ?? 0), (string) ($_POST['price'] ?? ''), (string) ($_POST['cur'] ?? 'gold'), (int) ($_POST['days'] ?? 3));
            if ($err === '') $ok = 'Your item is now for sale.';
        } elseif ($act === 'sell_res') {
            $err = sf_mk_list_res($db, $player, (string) ($_POST['res'] ?? ''), (string) ($_POST['qty'] ?? ''), (string) ($_POST['price'] ?? ''), (int) ($_POST['days'] ?? 3));
            if ($err === '') $ok = 'Your resources are now for sale.';
        } elseif ($act === 'cancel') {
            $err = sf_mk_cancel($db, $pid, (int) ($_POST['lid'] ?? 0));
            if ($err === '') $ok = 'Offer cancelled. Press "Collect" to get it back.';
        } elseif ($act === 'collect') {
            [$g, $m, $it, $rb] = sf_mk_collect($db, $pid);
            $parts = [];
            if ($g) $parts[] = number_format($g) . ' gold';
            if ($m) $parts[] = number_format($m) . ' mushrooms';
            if ($it) $parts[] = $it . ' item(s) back';
            foreach ($rb as $x) $parts[] = $x . ' back';
            $ok = $parts ? 'Collected: ' . implode(', ', $parts) . '.' : 'Nothing to collect.';
        }
    } catch (Throwable $e) {
        error_log('market: ' . $e->getMessage());
        $err = 'Something went wrong. Nothing was changed.';
    }
    $msg = $err !== '' ? ['type' => 'err', 'text' => $err] : ['type' => 'ok', 'text' => $ok];
    $rq = $db->prepare('SELECT * FROM players WHERE ID = :id LIMIT 1');
    $rq->execute([':id' => $pid]);
    $player = $rq->fetch(PDO::FETCH_ASSOC) ?: $player;
}

if (!function_exists('sf_mk_left')) {
function sf_mk_left(int $exp): string
{
    $d = max(0, $exp - time());
    if ($d >= 86400) return intdiv($d, 86400) . 'd ' . intdiv($d % 86400, 3600) . 'h';
    if ($d >= 3600) return intdiv($d, 3600) . 'h ' . intdiv($d % 3600, 60) . 'm';
    return max(1, intdiv($d, 60)) . 'm';
}
function sf_mk_price_html(int $p, string $cur): string
{
    $img = $cur === 'mush' ? 'mush.png' : 'gold.png';
    return '<span class="mk-price"><img src="img/' . $img . '" alt="">' . number_format($p) . '</span>';
}
function sf_mk_url(array $q): string
{
    $base = ['page' => 'trade'];
    if (!empty($_GET['embed'])) $base['embed'] = 1;
    if (!empty($_GET['sf_world'])) $base['sf_world'] = (int) $_GET['sf_world'];
    return '?' . http_build_query($base + array_filter($q, static fn($v) => $v !== '' && $v !== null && $v !== 0));
}
}

if (!function_exists('sf_shop_render')) {
function sf_shop_render(array $player, array $SHOP, ?array $msg): void
{
    global $db;
    $pid  = (int) $player['ID'];
    $tok  = sf_ew_csrf('market');
    $tab  = in_array($_GET['tab'] ?? '', ['items', 'res', 'sell', 'mine'], true) ? $_GET['tab'] : 'items';
    $res  = sf_ew_resources();
    $tres = sf_mk_trade_resources();
    $types = sf_ew_type_names();
    $wal  = sf_mk_wallet($db, $pid);
    $st   = sf_mk_stats($db);
    $tax  = sf_mk_tax_pct();
    $rarC = ['normal' => '#94a3b8', 'epic' => '#c084fc', 'legendary' => '#fb923c', 'set' => '#f43f5e'];
    $rarL = ['normal' => 'Normal', 'epic' => 'Epic', 'legendary' => 'Legendary', 'set' => 'Set piece'];
    $classL = [1 => 'Warrior', 2 => 'Mage', 3 => 'Scout'];
    $myClass = (int) $player['class'] === 2 ? 2 : (in_array((int) $player['class'], [3, 4], true) ? 3 : 1);
    $canTrade = (int) $player['lvl'] >= sf_mk_min_level() && sf_mk_enabled();
    $f = [
        'type' => (int) ($_GET['type'] ?? 0), 'rarity' => (string) ($_GET['rarity'] ?? ''), 'class' => (int) ($_GET['class'] ?? 0),
        'q' => mb_substr(trim((string) ($_GET['q'] ?? '')), 0, 40), 'sort' => (string) ($_GET['sort'] ?? 'new'),
        'cur' => (string) ($_GET['cur'] ?? ''), 'page' => (int) ($_GET['pg'] ?? 1),
    ];
    $collectN = ($wal['gold'] > 0 ? 1 : 0) + ($wal['mush'] > 0 ? 1 : 0) + $wal['returns'];
    ?>
<style>
.mk-head{text-align:center;display:flex;flex-direction:column;align-items:center;gap:6px;padding-bottom:14px}
.mk-head h2{margin:0}
.mk-sub{font-size:14px;color:var(--s400);max-width:660px}
.mk-kpis{display:flex;flex-wrap:wrap;justify-content:center;gap:10px;margin:6px 0 16px}
.mk-kpi{min-width:130px;padding:10px 16px;border-radius:12px;text-align:center;background:rgba(30,41,59,.4);border:1px solid var(--ui-border)}
.mk-kpi span{display:block;font-size:11px;text-transform:uppercase;letter-spacing:.05em;color:var(--s400)}
.mk-kpi b{display:block;font-size:18px;color:var(--amber400);font-variant-numeric:tabular-nums}
.mk-wallet{display:flex;flex-wrap:wrap;align-items:center;justify-content:space-between;gap:12px;margin-bottom:16px;padding:14px 18px;border-radius:14px;
  background:linear-gradient(90deg,rgba(16,185,129,.16),rgba(15,23,42,.4));border:1px solid rgba(16,185,129,.45)}
.mk-wallet b{color:var(--emerald400)}
.mk-wallet form{margin:0}
.mk-tabs{display:flex;flex-wrap:wrap;gap:8px;justify-content:center;margin:4px 0 16px}
.mk-tabs a{padding:8px 16px;border-radius:9999px;font-size:14px;font-weight:600;text-decoration:none;color:var(--s300);background:rgba(30,41,59,.8);border:1px solid rgba(51,65,85,.6)}
.mk-tabs a.on{background:rgba(88,28,135,.4);border-color:rgba(168,85,247,.6);color:var(--purple300)}
.mk-tabs a .n{display:inline-block;min-width:18px;margin-left:6px;padding:0 6px;border-radius:9999px;background:var(--emerald500,#10b981);color:#04130d;font-size:11px}
.mk-filters{display:flex;flex-wrap:wrap;gap:8px;align-items:flex-end;margin-bottom:14px;padding:12px;border-radius:12px;background:rgba(15,23,42,.45);border:1px solid var(--ui-border)}
.mk-filters label{display:flex;flex-direction:column;gap:3px;font-size:11px;color:var(--s400);text-transform:uppercase;letter-spacing:.04em}
.mk-filters select,.mk-filters input{min-width:120px}
.mk-grid{display:grid;grid-template-columns:repeat(auto-fill,minmax(210px,1fr));gap:12px}
.mk-it{--rc:#94a3b8;display:flex;flex-direction:column;gap:6px;padding:12px;border-radius:14px;background:rgba(15,23,42,.6);
  border:1px solid color-mix(in srgb,var(--rc) 45%,transparent);transition:transform .15s,box-shadow .15s}
.mk-it:hover{transform:translateY(-2px);box-shadow:0 8px 22px rgba(0,0,0,.35),0 0 16px color-mix(in srgb,var(--rc) 30%,transparent)}
.mk-it .top{display:flex;gap:10px;align-items:center}
.mk-it img.pic{width:64px;height:64px;object-fit:contain;flex:none;border-radius:10px;background:radial-gradient(circle,color-mix(in srgb,var(--rc) 25%,transparent),transparent 70%)}
.mk-it h4{margin:0;font-size:14px;line-height:1.3;color:var(--s100)}
.mk-it .rar{font-size:11px;font-weight:700;letter-spacing:.05em;text-transform:uppercase;color:var(--rc)}
.mk-it ul{margin:0;padding:0;list-style:none;font-size:12px;color:var(--s300);line-height:1.6}
.mk-it .meta{display:flex;justify-content:space-between;font-size:11px;color:var(--s500)}
.mk-it .foot{margin-top:auto;display:flex;align-items:center;justify-content:space-between;gap:8px;padding-top:8px;border-top:1px solid var(--ui-divider)}
.mk-it .foot form{margin:0}
.mk-it .guide{font-size:11px;color:var(--s500)}
.mk-price{display:inline-flex;align-items:center;gap:5px;font-weight:800;font-size:15px;color:var(--amber300);font-variant-numeric:tabular-nums}
.mk-price img{width:16px;height:16px;object-fit:contain}
.mk-tbl{width:100%;border-collapse:collapse;font-size:13px}
.mk-tbl th{text-align:left;font-size:11px;text-transform:uppercase;letter-spacing:.05em;color:var(--s400);padding:6px 8px;border-bottom:1px solid var(--ui-divider)}
.mk-tbl td{padding:8px;border-bottom:1px solid var(--ui-divider);color:var(--s300);vertical-align:middle}
.mk-tbl td.n{text-align:right;font-variant-numeric:tabular-nums}
.mk-tbl img.r{width:22px;height:22px;vertical-align:middle;margin-right:6px}
.mk-tbl form{margin:0}
.mk-pager{display:flex;gap:8px;justify-content:center;margin-top:14px}
.mk-box{padding:16px;border-radius:14px;background:rgba(30,41,59,.4);border:1px solid var(--ui-border);margin-bottom:16px}
.mk-box h3{margin:0 0 10px;font-size:16px;color:var(--s200)}
.mk-sell{display:grid;grid-template-columns:repeat(auto-fill,minmax(250px,1fr));gap:12px}
.mk-sell form{display:flex;flex-direction:column;gap:6px;margin-top:6px}
.mk-sell .row{display:flex;gap:6px}
.mk-sell .row > *{flex:1;min-width:0}
.mk-st{display:inline-block;padding:2px 8px;border-radius:9999px;font-size:11px;font-weight:700;text-transform:uppercase;letter-spacing:.04em}
.mk-st.active{background:rgba(59,130,246,.2);color:#93c5fd}.mk-st.sold{background:rgba(16,185,129,.2);color:#6ee7b7}
.mk-st.expired,.mk-st.cancelled{background:rgba(245,158,11,.2);color:#fcd34d}
.mk-feed{display:flex;flex-direction:column;gap:6px}
.mk-feed div{font-size:12px;color:var(--s400)}
.mk-feed b{color:var(--s200)}
</style>
<?php if ($msg !== null): ?><div class="msg <?= e($msg['type']) ?>" role="status"><?= e($msg['text']) ?></div><?php endif; ?>
  <div class="mk-head">
    <h2>Marketplace</h2>
    <div class="mk-sub">Buy and sell equipment, gems and resources with other players. Your goods are held safely by the market
      until they sell; money from sales waits in your market wallet. Sales tax: <b><?= rtrim(rtrim(number_format($tax, 1), '0'), '.') ?>%</b>.</div>
    <div class="mk-kpis">
      <div class="mk-kpi"><span>For sale now</span><b><?= number_format($st['active'] ?? 0) ?></b></div>
      <div class="mk-kpi"><span>Sold in 24h</span><b><?= number_format($st['sold24'] ?? 0) ?></b></div>
      <div class="mk-kpi"><span>Gold traded 24h</span><b><?= e(sf_ew_short($st['gold24'] ?? 0)) ?></b></div>
    </div>
  </div>
<?php if (!sf_mk_enabled()): ?><div class="msg err">The Marketplace is closed right now. You can still collect your money and goods.</div><?php endif; ?>

  <?php if ($collectN > 0): ?>
  <div class="mk-wallet">
    <div>💰 Waiting for you:
      <?php if ($wal['gold'] > 0): ?><b><?= number_format($wal['gold']) ?> gold</b><?php endif; ?>
      <?php if ($wal['mush'] > 0): ?> · <b><?= number_format($wal['mush']) ?> mushrooms</b><?php endif; ?>
      <?php if ($wal['returns'] > 0): ?> · <b><?= $wal['returns'] ?> offer(s)</b> to take back<?php endif; ?></div>
    <form method="post"><input type="hidden" name="tok" value="<?= e($tok) ?>"><button type="submit" name="mk_act" value="collect">Collect</button></form>
  </div>
  <?php endif; ?>

  <nav class="mk-tabs">
    <?php foreach (['items' => '🗡️ Items', 'res' => '⛏️ Resources', 'sell' => '🏷️ Sell', 'mine' => '📋 My offers'] as $k => $label): ?>
      <a class="<?= $tab === $k ? 'on' : '' ?>" href="<?= e(sf_mk_url(['tab' => $k])) ?>"><?= e($label) ?><?php
        if ($k === 'mine') { $n = sf_mk_active_count($db, $pid); if ($n) echo '<span class="n">' . $n . '</span>'; } ?></a>
    <?php endforeach; ?>
  </nav>

<?php if ($tab === 'items'):
    $b = sf_mk_browse_items($db, $f); ?>
  <form method="get" class="mk-filters">
    <input type="hidden" name="page" value="trade"><input type="hidden" name="tab" value="items">
    <?php if (!empty($_GET['embed'])): ?><input type="hidden" name="embed" value="1"><?php endif; ?>
    <label>Search<input type="search" name="q" value="<?= e($f['q']) ?>" placeholder="Item name"></label>
    <label>Type<select name="type"><option value="0">All</option><?php foreach ($types as $k => $n) if (sf_mk_item_allowed($k)): ?><option value="<?= $k ?>" <?= $f['type'] === $k ? 'selected' : '' ?>><?= e($n) ?></option><?php endif; ?></select></label>
    <label>Rarity<select name="rarity"><option value="">All</option><?php foreach ($rarL as $k => $n): ?><option value="<?= $k ?>" <?= $f['rarity'] === $k ? 'selected' : '' ?>><?= e($n) ?></option><?php endforeach; ?></select></label>
    <label>Class<select name="class"><option value="0">Any</option><?php foreach ($classL as $k => $n): ?><option value="<?= $k ?>" <?= $f['class'] === $k ? 'selected' : '' ?>><?= e($n) ?><?= $k === $myClass ? ' (you)' : '' ?></option><?php endforeach; ?></select></label>
    <label>Price in<select name="cur"><option value="">Gold & mushrooms</option><option value="gold" <?= $f['cur'] === 'gold' ? 'selected' : '' ?>>Gold</option><option value="mush" <?= $f['cur'] === 'mush' ? 'selected' : '' ?>>Mushrooms</option></select></label>
    <label>Sort<select name="sort"><?php foreach (['new' => 'Newest', 'cheap' => 'Cheapest', 'dear' => 'Most expensive', 'ending' => 'Ending soon'] as $k => $n): ?><option value="<?= $k ?>" <?= $f['sort'] === $k ? 'selected' : '' ?>><?= e($n) ?></option><?php endforeach; ?></select></label>
    <button type="submit">Search</button>
    <a class="btn ghost" href="<?= e(sf_mk_url(['tab' => 'items', 'class' => $myClass])) ?>">For my class</a>
  </form>
  <?php if (!$b['rows']): ?><div class="empty">No items for sale<?= $f['q'] !== '' || $f['type'] || $f['rarity'] ? ' with these filters' : '' ?> yet.</div><?php endif; ?>
  <div class="mk-grid">
    <?php foreach ($b['rows'] as $l):
        $item = (array) json_decode((string) $l['item_json'], true);
        $v = sf_ew_item_view($item);
        $g = sf_mk_price_guide($db, $l);
        $mine = (int) $l['seller_id'] === $pid; ?>
      <div class="mk-it" style="--rc:<?= e($rarC[$v['rarity']] ?? '#94a3b8') ?>">
        <div class="top"><?php if ($v['img']): ?><img class="pic" src="..<?= e($v['img']) ?>" alt=""><?php endif; ?>
          <div><h4><?= e($v['name']) ?></h4><div class="rar"><?= e($rarL[$v['rarity']] ?? '') ?> · <?= e($v['type_name']) ?><?= $v['class'] ? ' · ' . e($classL[$v['class']] ?? '') : '' ?></div></div></div>
        <ul><?php foreach ($v['lines'] as $ln): ?><li><?= e($ln) ?></li><?php endforeach; ?></ul>
        <div class="meta"><span>by <?= e($l['seller_name']) ?></span><span>⏳ <?= e(sf_mk_left((int) $l['expires'])) ?></span></div>
        <?php if ($g): ?><div class="guide">Last <?= $g[1] ?> sale(s): avg <?= number_format((int) $g[0]) ?> <?= $g[2] === 'mush' ? 'mushrooms' : 'gold' ?></div><?php endif; ?>
        <div class="foot"><?= sf_mk_price_html((int) $l['price'], $l['currency']) ?>
          <?php if ($mine): ?><span class="hint">Your offer</span>
          <?php else: ?>
          <form method="post" onsubmit="return confirm('Buy <?= e(addslashes($v['name'])) ?> for <?= number_format((int) $l['price']) ?> <?= $l['currency'] === 'mush' ? 'mushrooms' : 'gold' ?>?')">
            <input type="hidden" name="tok" value="<?= e($tok) ?>"><input type="hidden" name="lid" value="<?= (int) $l['id'] ?>">
            <button type="submit" name="mk_act" value="buy" <?= $canTrade ? '' : 'disabled' ?>>Buy</button></form>
          <?php endif; ?></div>
      </div>
    <?php endforeach; ?>
  </div>
  <?php if ($b['pages'] > 1): ?><div class="mk-pager">
    <?php if ($b['page'] > 1): ?><a class="btn ghost" href="<?= e(sf_mk_url(['tab' => 'items'] + $f + ['pg' => $b['page'] - 1])) ?>">← Previous</a><?php endif; ?>
    <span class="hint" style="align-self:center">Page <?= $b['page'] ?> / <?= $b['pages'] ?></span>
    <?php if ($b['page'] < $b['pages']): ?><a class="btn ghost" href="<?= e(sf_mk_url(['tab' => 'items'] + $f + ['pg' => $b['page'] + 1])) ?>">Next →</a><?php endif; ?>
  </div><?php endif; ?>

<?php elseif ($tab === 'res'):
    $rows = sf_mk_browse_res($db); ?>
  <div class="mk-box">
    <h3>Resource offers — cheapest per unit first</h3>
    <?php if (!$rows): ?><div class="empty">No resources for sale yet.</div><?php else: ?>
    <table class="mk-tbl"><thead><tr><th>Resource</th><th class="n">Amount</th><th class="n">Price</th><th class="n">Per unit</th><th>Seller</th><th>Ends</th><th></th></tr></thead><tbody>
      <?php foreach ($rows as $l): $rk = $l['res_key']; $mine = (int) $l['seller_id'] === $pid; ?>
        <tr><td><img class="r" src="img/<?= e($res[$rk][1] ?? 'gold.png') ?>" alt=""><?= e($res[$rk][0] ?? $rk) ?></td>
          <td class="n"><?= number_format((int) $l['res_qty']) ?></td>
          <td class="n"><?= sf_mk_price_html((int) $l['price'], 'gold') ?></td>
          <td class="n"><?= number_format((float) $l['unit'], (float) $l['unit'] < 10 ? 2 : 0) ?></td>
          <td><?= e($l['seller_name']) ?></td><td><?= e(sf_mk_left((int) $l['expires'])) ?></td>
          <td><?php if (!$mine): ?><form method="post" onsubmit="return confirm('Buy <?= number_format((int) $l['res_qty']) ?> <?= e($res[$rk][0] ?? '') ?> for <?= number_format((int) $l['price']) ?> gold?')">
            <input type="hidden" name="tok" value="<?= e($tok) ?>"><input type="hidden" name="lid" value="<?= (int) $l['id'] ?>">
            <button type="submit" name="mk_act" value="buy" <?= $canTrade ? '' : 'disabled' ?>>Buy</button></form><?php else: ?><span class="hint">Yours</span><?php endif; ?></td></tr>
      <?php endforeach; ?>
    </tbody></table>
    <?php endif; ?>
  </div>

<?php elseif ($tab === 'sell'):
    $sellable = sf_mk_sellable($db, $pid);
    $days = array_filter(sf_mk_durations(), static fn($d) => $d <= sf_mk_max_days(), ARRAY_FILTER_USE_KEY);
    $active = sf_mk_active_count($db, $pid); ?>
  <?php if (!$canTrade): ?><div class="msg err">You can trade from level <?= sf_mk_min_level() ?>.</div><?php endif; ?>
  <p class="hint" style="text-align:center">You have <b><?= $active ?> / <?= sf_mk_max_listings() ?></b> offers. The item leaves your backpack when you put it up for sale;
    if it does not sell, you collect it back. You receive the price minus <?= rtrim(rtrim(number_format($tax, 1), '0'), '.') ?>% tax.</p>
  <div class="mk-box">
    <h3>🗡️ Sell an item from your backpack</h3>
    <?php if (!$sellable): ?><div class="empty">No sellable items in your backpack or fortress chest.</div><?php endif; ?>
    <div class="mk-sell">
      <?php foreach ($sellable as $s): $v = $s['view']; $mushOk = (bool) sf_mk_setting('marketMushPrices', true)
            && (!(bool) sf_mk_setting('marketMushOnlyLegendary', true) || in_array($v['rarity'], ['legendary', 'set'], true));
            $g = sf_mk_price_guide($db, ['kind' => 'item', 'item_name' => $v['name'], 'item_type' => $v['type'], 'currency' => 'gold']); ?>
        <div class="mk-it" style="--rc:<?= e($rarC[$v['rarity']] ?? '#94a3b8') ?>">
          <div class="top"><?php if ($v['img']): ?><img class="pic" src="..<?= e($v['img']) ?>" alt=""><?php endif; ?>
            <div><h4><?= e($v['name']) ?></h4><div class="rar"><?= e($rarL[$v['rarity']] ?? '') ?> · <?= e($v['type_name']) ?></div></div></div>
          <ul><?php foreach (array_slice($v['lines'], 0, 4) as $ln): ?><li><?= e($ln) ?></li><?php endforeach; ?></ul>
          <?php if ($g): ?><div class="guide">Recent sales: avg <?= number_format((int) $g[0]) ?> gold</div><?php endif; ?>
          <form method="post" onsubmit="return confirm('Put <?= e(addslashes($v['name'])) ?> up for sale? It leaves your backpack now.')">
            <input type="hidden" name="tok" value="<?= e($tok) ?>"><input type="hidden" name="iid" value="<?= (int) $s['row']['ID'] ?>">
            <div class="row"><input type="text" inputmode="numeric" name="price" placeholder="Price" required>
              <select name="cur"><option value="gold">Gold</option><?php if ($mushOk): ?><option value="mush">Mushrooms</option><?php endif; ?></select></div>
            <div class="row"><select name="days"><?php foreach ($days as $d => $n): ?><option value="<?= $d ?>" <?= $d === sf_mk_max_days() ? 'selected' : '' ?>><?= e($n) ?></option><?php endforeach; ?></select>
              <button type="submit" name="mk_act" value="sell_item" <?= $canTrade ? '' : 'disabled' ?>>Sell</button></div>
          </form>
        </div>
      <?php endforeach; ?>
    </div>
  </div>
  <div class="mk-box">
    <h3>⛏️ Sell resources</h3>
    <form method="post" class="mk-filters" style="margin:0">
      <input type="hidden" name="tok" value="<?= e($tok) ?>">
      <label>Resource<select name="res"><?php foreach ($tres as $k => [$n]): ?><option value="<?= $k ?>"><?= e($n) ?> (you have <?= number_format(sf_ew_balance($db, $pid, $k)) ?>)</option><?php endforeach; ?></select></label>
      <label>Amount<input type="text" inputmode="numeric" name="qty" required></label>
      <label>Total price (gold)<input type="text" inputmode="numeric" name="price" required></label>
      <label>Duration<select name="days"><?php foreach ($days as $d => $n): ?><option value="<?= $d ?>" <?= $d === sf_mk_max_days() ? 'selected' : '' ?>><?= e($n) ?></option><?php endforeach; ?></select></label>
      <button type="submit" name="mk_act" value="sell_res" <?= $canTrade ? '' : 'disabled' ?>>Sell</button>
    </form>
  </div>

<?php else:
    $mine = sf_mk_mine($db, $pid);
    $bought = sf_mk_bought($db, $pid); ?>
  <div class="mk-box">
    <h3>📋 My offers</h3>
    <?php if (!$mine): ?><div class="empty">You have not sold anything yet. Open the “Sell” tab.</div><?php else: ?>
    <table class="mk-tbl"><thead><tr><th>What</th><th class="n">Price</th><th>Status</th><th>Info</th><th></th></tr></thead><tbody>
      <?php foreach ($mine as $l):
          $what = $l['kind'] === 'item' ? $l['item_name'] : number_format((int) $l['res_qty']) . ' ' . ($res[$l['res_key']][0] ?? '');
          $img = '';
          if ($l['kind'] === 'item') { $v = sf_ew_item_view((array) json_decode((string) $l['item_json'], true)); $img = $v['img'] ? '..' . $v['img'] : ''; }
          else $img = 'img/' . ($res[$l['res_key']][1] ?? 'gold.png'); ?>
        <tr><td><?php if ($img): ?><img class="r" src="<?= e($img) ?>" alt=""><?php endif; ?><?= e($what) ?></td>
          <td class="n"><?= sf_mk_price_html((int) $l['price'], $l['currency']) ?></td>
          <td><span class="mk-st <?= e($l['status']) ?>"><?= e($l['status']) ?></span></td>
          <td><?php if ($l['status'] === 'active'): ?>ends in <?= e(sf_mk_left((int) $l['expires'])) ?>
              <?php elseif ($l['status'] === 'sold'): ?>to <b><?= e($l['buyer_name']) ?></b> — you got <?= number_format((int) $l['price'] - (int) $l['tax']) ?> (tax <?= number_format((int) $l['tax']) ?>)
              <?php else: ?>press Collect to take it back<?php endif; ?></td>
          <td><?php if ($l['status'] === 'active'): ?><form method="post" onsubmit="return confirm('Cancel this offer?')">
            <input type="hidden" name="tok" value="<?= e($tok) ?>"><input type="hidden" name="lid" value="<?= (int) $l['id'] ?>">
            <button type="submit" class="ghost" name="mk_act" value="cancel">Cancel</button></form><?php endif; ?></td></tr>
      <?php endforeach; ?>
    </tbody></table>
    <?php endif; ?>
  </div>
  <div class="mk-box">
    <h3>🛒 What I bought</h3>
    <?php if (!$bought): ?><div class="hint">Nothing yet.</div><?php else: ?>
    <div class="mk-feed"><?php foreach ($bought as $l): ?>
      <div><b><?= e($l['kind'] === 'item' ? $l['item_name'] : number_format((int) $l['res_qty']) . ' ' . ($res[$l['res_key']][0] ?? '')) ?></b>
        from <?= e($l['seller_name']) ?> for <?= number_format((int) $l['price']) ?> <?= $l['currency'] === 'mush' ? 'mushrooms' : 'gold' ?> · <?= e(date('M j, H:i', (int) $l['sold_at'])) ?></div>
    <?php endforeach; ?></div>
    <?php endif; ?>
  </div>
<?php endif; ?>

  <div class="mk-box">
    <h3>📈 Latest sales on the server</h3>
    <?php $recent = sf_mk_recent_sales($db, 12); if (!$recent): ?><div class="hint">No sales yet.</div><?php else: ?>
    <div class="mk-feed"><?php foreach ($recent as $l): ?>
      <div><b><?= e($l['buyer_name']) ?></b> bought <b style="color:<?= e($l['kind'] === 'item' ? ($rarC[$l['item_rarity']] ?? '#fff') : '#e2e8f0') ?>"><?= e($l['kind'] === 'item' ? $l['item_name'] : number_format((int) $l['res_qty']) . ' ' . ($res[$l['res_key']][0] ?? '')) ?></b>
        for <?= number_format((int) $l['price']) ?> <?= $l['currency'] === 'mush' ? 'mushrooms' : 'gold' ?></div>
    <?php endforeach; ?></div>
    <?php endif; ?>
  </div>
<script>try { if (history.replaceState && document.querySelector('.msg')) history.replaceState(null, '', location.href); } catch (e) {}</script>
<?php
}
}
