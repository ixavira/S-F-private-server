<?php
/**
 * shop/pages/auction.php — AUCTION HOUSE (2026-12)
 * Engine: sf/auction.php. POST runs inside the shop's per-player lock.
 */

declare(strict_types=1);

if (!isset($index) || !$index) exit;

require_once __DIR__ . '/../../sf/auction.php';
require_once __DIR__ . '/../../sf/chests.php';

/** @var PDO $db @var array $player */

sf_auc_schema($db);
sf_chest_schema($db);
try { sf_auc_tick($db); } catch (Throwable $e) { error_log('auction tick: ' . $e->getMessage()); }

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' && isset($_POST['au_act'])) {
    $act = (string) $_POST['au_act'];
    $err = ''; $ok = '';
    try {
        if (!sf_ew_csrf_ok('auction')) $err = 'The page was out of date. Please try again.';
        elseif ($act === 'bid') {
            [$err, $state] = sf_auc_bid($db, $player, (int) ($_POST['lot'] ?? 0), sf_ew_int($_POST['max'] ?? ''));
            if ($err === '') $ok = $state === 'leading' ? 'You are the highest bidder! The house bids for you up to your maximum.'
                                                       : 'Someone already bid more than that. Your gold came back (Collect) — bid higher!';
        } elseif ($act === 'buy') {
            [$err, $where] = sf_auc_buy_dutch($db, $player, (int) ($_POST['lot'] ?? 0), sf_ew_int($_POST['seen'] ?? ''));
            if ($err === '') $ok = 'Bought! ' . ($where === 'chests' ? 'The chests are in Menu → Chests.' : ($where === 'storage' ? 'Your backpack is full — it waits in Storage.' : 'It is in your backpack.'));
        } elseif ($act === 'collect_all') {
            [$g, $m, $moved] = sf_ew_collect_all($db, (int) $player['ID']);
            $ok = 'Collected ' . number_format($g) . ' gold' . ($moved ? ", $moved item(s)" : '') . '.';
        }
    } catch (Throwable $e) {
        error_log('auction: ' . $e->getMessage());
        $err = 'Something went wrong. Nothing was changed.';
    }
    $msg = $err !== '' ? ['type' => 'err', 'text' => $err] : ['type' => 'ok', 'text' => $ok];
    $rq = $db->prepare('SELECT * FROM players WHERE ID = :id LIMIT 1');
    $rq->execute([':id' => (int) $player['ID']]);
    $player = $rq->fetch(PDO::FETCH_ASSOC) ?: $player;
}

if (!function_exists('sf_shop_render')) {
function sf_shop_render(array $player, array $SHOP, ?array $msg): void
{
    global $db;
    $pid = (int) $player['ID'];
    $tok = sf_ew_csrf('auction');
    $live = $db->query("SELECT * FROM sf_auc_lots WHERE status = 'live' ORDER BY tag = 'grand' DESC, kind, ends")->fetchAll(PDO::FETCH_ASSOC);
    $ended = $db->query("SELECT * FROM sf_auc_lots WHERE status IN ('sold','unsold') ORDER BY settled DESC LIMIT 12")->fetchAll(PDO::FETCH_ASSOC);
    $types = sf_chest_types();
    $rarC = ['normal' => '#94a3b8', 'epic' => '#c084fc', 'legendary' => '#fb923c', 'set' => '#f43f5e'];
    $burn = (int) $db->query("SELECT COALESCE(SUM(price),0) FROM sf_auc_lots WHERE status = 'sold'")->fetchColumn();
    $hid = '<input type="hidden" name="tok" value="' . e($tok) . '">';
    $visual = static function (array $lot) use ($types, $rarC): array {
        if ($lot['item_json']) {
            $v = sf_ew_item_view((array) json_decode((string) $lot['item_json'], true));
            return ['img' => $v['img'] ? '..' . $v['img'] : '', 'color' => $rarC[$v['rarity']] ?? '#94a3b8', 'lines' => $v['lines'], 'sub' => ucfirst($v['rarity']) . ' · ' . $v['type_name']];
        }
        $c = $types[$lot['chest']] ?? null;
        return ['img' => '', 'emoji' => $c['icon'] ?? '🎁', 'color' => $c['color'] ?? '#f59e0b', 'lines' => ['Opens in Menu → Chests'], 'sub' => 'Chest bundle'];
    };
    ?>
<?= sf_ew_css() ?>
<style>
.au-grid{display:grid;grid-template-columns:repeat(auto-fill,minmax(270px,1fr));gap:14px}
.au-lot{--lc:#f59e0b;position:relative;display:flex;flex-direction:column;gap:8px;padding:16px;border-radius:16px;background:rgba(15,23,42,.65);border:1px solid color-mix(in srgb,var(--lc) 45%,transparent)}
.au-lot.grand{grid-column:1/-1;flex-direction:row;flex-wrap:wrap;align-items:center;gap:20px;padding:22px;
  background:radial-gradient(circle at 15% 50%,color-mix(in srgb,var(--lc) 30%,transparent),rgba(15,23,42,.75) 60%);border-width:2px;box-shadow:0 0 30px color-mix(in srgb,var(--lc) 25%,transparent)}
.au-lot.grand .pic{width:130px;height:130px}
.au-lot .tag{position:absolute;top:10px;right:12px;font-size:10px;font-weight:800;letter-spacing:.08em;text-transform:uppercase;padding:3px 8px;border-radius:9999px;background:rgba(0,0,0,.4);color:var(--lc)}
.au-lot .pic{width:84px;height:84px;object-fit:contain;filter:drop-shadow(0 0 12px color-mix(in srgb,var(--lc) 60%,transparent))}
.au-lot .emo{font-size:58px;line-height:84px;height:84px;text-align:center}
.au-lot h4{margin:0;font-size:16px;color:var(--s100)}
.au-lot .sub{font-size:11px;font-weight:700;text-transform:uppercase;letter-spacing:.05em;color:var(--lc)}
.au-lot ul{margin:0;padding:0;list-style:none;font-size:12px;color:var(--s300);line-height:1.6}
.au-price{font-size:24px;font-weight:900;color:var(--amber300);font-variant-numeric:tabular-nums;display:flex;align-items:center;gap:6px}
.au-price img{width:20px}
.au-meta{display:flex;justify-content:space-between;gap:8px;font-size:12px;color:var(--s400)}
.au-meta b{color:var(--s200)}
.au-lot form{display:flex;gap:6px;margin:0}
.au-lot form input{flex:1;min-width:0}
.au-lead{font-size:12px;padding:4px 10px;border-radius:9999px;display:inline-block}
.au-lead.me{background:rgba(16,185,129,.2);color:#6ee7b7}.au-lead.other{background:rgba(239,68,68,.15);color:#fca5a5}
.au-time{font-variant-numeric:tabular-nums}
.au-time.hot{color:#f87171;font-weight:800;animation:auBlink 1s steps(2) infinite}
@keyframes auBlink{50%{opacity:.5}}
</style>
<?php if ($msg !== null): ?><div class="msg <?= e($msg['type']) ?>" role="status"><?= e($msg['text']) ?></div><?php endif; ?>
<?= sf_ew_inbox_bar($db, $pid, $tok, 'au_act') ?>
  <div class="ew-head">
    <h2>🔨 Auction House</h2>
    <div class="ew-sub">Legendary items, set pieces and chest bundles that you cannot buy anywhere else. In an <b>English auction</b> you enter your maximum and the house bids for you only as much as needed. In a <b>Dutch auction</b> the price falls until someone buys. Bids in the last <?= (int) round(sf_auc_setting('aucSnipeSeconds', 120) / 60) ?> minutes extend the auction.</div>
    <div class="ew-kpis"><div class="ew-kpi"><span>Live lots</span><b><?= count($live) ?></b></div>
      <div class="ew-kpi"><span>Gold removed by auctions</span><b><?= e(sf_ew_short($burn)) ?></b></div></div>
  </div>
<?php if (!sf_auc_enabled()): ?><div class="empty">The Auction House is closed right now.</div><?php else: ?>
  <?php if (!$live): ?><div class="empty">No lots right now — new ones arrive soon.</div><?php endif; ?>
  <div class="au-grid">
  <?php foreach ($live as $lot):
      $v = $visual($lot);
      $dutch = $lot['kind'] === 'dutch';
      $price = $dutch ? sf_auc_dutch_price($lot) : (int) $lot['price'];
      $min = (int) $lot['leader_id'] > 0 ? $price + sf_auc_step($price) : (int) $lot['start_price'];
      $me = (int) $lot['leader_id'] === $pid;
      $grand = $lot['tag'] === 'grand'; ?>
    <div class="au-lot<?= $grand ? ' grand' : '' ?>" style="--lc:<?= e($v['color']) ?>">
      <span class="tag"><?= $grand ? '👑 Grand auction' : ($dutch ? '⬇ Dutch' : 'English') ?></span>
      <?php if ($v['img']): ?><img class="pic" src="<?= e($v['img']) ?>" alt=""><?php else: ?><div class="emo"><?= $v['emoji'] ?></div><?php endif; ?>
      <div style="flex:1;min-width:220px;display:flex;flex-direction:column;gap:6px">
        <div><h4><?= e($lot['title']) ?></h4><div class="sub"><?= e($v['sub']) ?></div></div>
        <ul><?php foreach (array_slice($v['lines'], 0, 4) as $ln): ?><li><?= e($ln) ?></li><?php endforeach; ?></ul>
        <div class="au-price"><img src="img/gold.png" alt=""><?= number_format($price) ?></div>
        <div class="au-meta"><span><?= $dutch ? 'Next drop <b class="au-time" data-end="' . sf_auc_next_drop($lot) . '"></b>' : '<b>' . (int) $lot['bids'] . '</b> bid(s)' ?></span>
          <span>Ends <b class="au-time" data-end="<?= (int) $lot['ends'] ?>"><?= e(sf_ew_left((int) $lot['ends'])) ?></b></span></div>
        <?php if (!$dutch && (int) $lot['leader_id'] > 0): ?>
          <span class="au-lead <?= $me ? 'me' : 'other' ?>"><?= $me ? '✔ You lead (your max ' . number_format((int) $lot['leader_max']) . ')' : 'Leader: ' . e($lot['leader_name']) ?></span>
        <?php endif; ?>
        <?php if ($dutch): ?>
          <form method="post" onsubmit="return confirm('Buy <?= e(addslashes($lot['title'])) ?> for <?= number_format($price) ?> gold?')"><?= $hid ?>
            <input type="hidden" name="lot" value="<?= (int) $lot['id'] ?>"><input type="hidden" name="seen" value="<?= $price ?>">
            <button type="submit" name="au_act" value="buy" style="flex:1">Buy now for <?= e(sf_ew_short($price)) ?></button></form>
          <div class="ew-muted">Lowest it can go: <?= number_format((int) $lot['floor_price']) ?></div>
        <?php else: ?>
          <form method="post"><?= $hid ?><input type="hidden" name="lot" value="<?= (int) $lot['id'] ?>">
            <input type="text" inputmode="numeric" name="max" placeholder="Your max (min <?= e(sf_ew_short($min)) ?>)" required>
            <button type="submit" name="au_act" value="bid"><?= $me ? 'Raise max' : 'Bid' ?></button></form>
          <div class="ew-muted">Your whole maximum is held while you lead and comes back the moment you are outbid.</div>
        <?php endif; ?>
        <?php if ($lot['note'] !== '' && !$grand): ?><div class="ew-muted"><?= e($lot['note']) ?></div><?php endif; ?>
      </div>
    </div>
  <?php endforeach; ?>
  </div>

  <div class="ew-box" style="margin-top:16px"><h3>📜 Recently ended</h3>
    <?php if (!$ended): ?><div class="ew-muted">Nothing yet.</div><?php else: ?>
    <table class="ew-tbl"><thead><tr><th>Lot</th><th>Kind</th><th>Winner</th><th class="n">Price</th></tr></thead><tbody>
      <?php foreach ($ended as $l): ?><tr><td><?= e($l['title']) ?><?= $l['tag'] === 'grand' ? ' 👑' : '' ?></td><td><?= e($l['kind']) ?></td>
        <td><?= $l['status'] === 'sold' ? e($l['leader_name']) : '<span class="ew-muted">no bids</span>' ?></td><td class="n"><?= $l['status'] === 'sold' ? number_format((int) $l['price']) : '—' ?></td></tr><?php endforeach; ?>
    </tbody></table><?php endif; ?>
  </div>
<?php endif; ?>
<script>
(function(){
  var els = document.querySelectorAll('.au-time[data-end]');
  function fmt(s){ if (s <= 0) return 'now'; var d = Math.floor(s/86400), h = Math.floor(s%86400/3600), m = Math.floor(s%3600/60), x = s%60;
    return d ? d+'d '+h+'h' : h ? h+'h '+m+'m' : m+'m '+(x<10?'0':'')+x+'s'; }
  function tick(){ var now = Math.floor(Date.now()/1000); els.forEach(function(el){ var l = +el.dataset.end - now; el.textContent = fmt(l); el.classList.toggle('hot', l > 0 && l < 300); }); }
  tick(); setInterval(tick, 1000);
  try { if (history.replaceState && document.querySelector('.msg')) history.replaceState(null, '', location.href); } catch (e) {}
})();
</script>
<?php
}
}
