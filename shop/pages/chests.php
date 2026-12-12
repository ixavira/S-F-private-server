<?php
/**
 * shop/pages/chests.php — CHESTS (2026-12)
 *
 * Open War Chests (guild-war wins) and Dragon Chests. Rewards are rolled on the
 * server (sf/chests.php); this page shows them with a reveal animation, the
 * exact odds, the pity counter, the player's storage, history and a live feed.
 * POST runs inside the shop's per-player lock (shop/index.php) and needs the
 * page's form token.
 */

declare(strict_types=1);

if (!isset($index) || !$index) exit;

require_once __DIR__ . '/../../sf/chests.php';

/** @var PDO $db @var array $player */

sf_chest_schema($db);
$GLOBALS['__chest_results'] = null;
$GLOBALS['__chest_opened']  = '';

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' && isset($_POST['ch_act'])) {
    $act = (string) $_POST['ch_act'];
    if (!sf_ew_csrf_ok('chests')) {
        $msg = ['type' => 'err', 'text' => 'The page was out of date. Please try again.'];
    } elseif ($act === 'open') {
        $chest = (string) ($_POST['chest'] ?? '');
        $n = (int) ($_POST['n'] ?? 1);
        try {
            $r = sf_chest_open($db, $player, $chest, $n);
            if ($r['ok']) {
                $GLOBALS['__chest_results'] = $r['results'];
                $GLOBALS['__chest_opened'] = $chest;
                $inStorage = count(array_filter($r['results'], static fn($x) => $x['where'] === 'storage'));
                if ($inStorage) $msg = ['type' => 'ok', 'text' => $inStorage . ' item(s) went to your Storage because the backpack is full.'];
            } else {
                $msg = ['type' => 'err', 'text' => $r['error']];
            }
        } catch (Throwable $e) {
            error_log('chest open: ' . $e->getMessage());
            $msg = ['type' => 'err', 'text' => 'Something went wrong. No chest was spent.'];
        }
    } elseif ($act === 'take') {
        $moved = sf_ew_take_from_storage($db, (int) $player['ID'], (int) ($_POST['sid'] ?? 0));
        $left = count(sf_ew_storage($db, (int) $player['ID']));
        $msg = $moved > 0
            ? ['type' => 'ok', 'text' => $moved . ' item(s) moved to your backpack.' . ($left ? " $left still in Storage (backpack full)." : '')]
            : ['type' => 'err', 'text' => 'Your backpack is full. Free a bag or fortress-chest slot first.'];
    }
    $rq = $db->prepare('SELECT * FROM players WHERE ID = :id LIMIT 1');
    $rq->execute([':id' => (int) $player['ID']]);
    $player = $rq->fetch(PDO::FETCH_ASSOC) ?: $player;
}

if (!function_exists('sf_chest_svg')) {
/** A drawn chest (no external art). $c = main color. */
function sf_chest_svg(string $c, string $cls = ''): string
{
    $id = 'g' . substr(md5($c . $cls), 0, 6);
    return '<svg class="' . $cls . '" viewBox="0 0 120 100" aria-hidden="true"><defs>'
        . '<linearGradient id="' . $id . 'a" x1="0" y1="0" x2="0" y2="1"><stop offset="0" stop-color="' . $c . '"/><stop offset="1" stop-color="#3b1d0e"/></linearGradient>'
        . '<linearGradient id="' . $id . 'b" x1="0" y1="0" x2="0" y2="1"><stop offset="0" stop-color="#fde68a"/><stop offset="1" stop-color="#b45309"/></linearGradient></defs>'
        . '<g class="lid"><path d="M14 44 Q14 14 60 14 Q106 14 106 44 Z" fill="url(#' . $id . 'a)" stroke="#1c0f06" stroke-width="3"/>'
        . '<path d="M54 14 h12 v30 h-12z" fill="url(#' . $id . 'b)" stroke="#1c0f06" stroke-width="2"/></g>'
        . '<rect x="14" y="44" width="92" height="44" rx="4" fill="url(#' . $id . 'a)" stroke="#1c0f06" stroke-width="3"/>'
        . '<rect x="54" y="44" width="12" height="44" fill="url(#' . $id . 'b)" stroke="#1c0f06" stroke-width="2"/>'
        . '<rect x="50" y="50" width="20" height="16" rx="3" fill="#fbbf24" stroke="#1c0f06" stroke-width="2"/>'
        . '<circle cx="60" cy="58" r="3" fill="#1c0f06"/>'
        . '<path d="M14 52 h92 M14 80 h92" stroke="#1c0f06" stroke-width="2" opacity=".5"/></svg>';
}

/** Icon for a reward row (item picture or resource icon). */
function sf_chest_reward_img(array $r): string
{
    if (!empty($r['item'])) {
        $v = sf_ew_item_view(is_array($r['item']) ? $r['item'] : (array) json_decode((string) $r['item'], true));
        return $v['img'] !== '' ? '..' . $v['img'] : '';
    }
    $res = sf_ew_resources();
    if (isset($res[$r['reward']])) return 'img/' . $res[$r['reward']][1];
    return '';
}

function sf_chest_ago(int $t): string
{
    $d = max(0, time() - $t);
    if ($d < 60) return 'just now';
    if ($d < 3600) return intdiv($d, 60) . 'm ago';
    if ($d < 86400) return intdiv($d, 3600) . 'h ago';
    return intdiv($d, 86400) . 'd ago';
}
}

if (!function_exists('sf_shop_render')) {
function sf_shop_render(array $player, array $SHOP, ?array $msg): void
{
    global $db;
    $pid   = (int) $player['ID'];
    $types = sf_chest_types();
    $rar   = sf_chest_rarities();
    $inv   = sf_chest_inventory($db, $pid);
    $store = sf_ew_storage($db, $pid);
    $res   = sf_ew_resources();
    $tok   = sf_ew_csrf('chests');
    $results = $GLOBALS['__chest_results'];
    $opened  = $GLOBALS['__chest_opened'];
    $kindLabel = static function (string $kind, array $res, array $types): string {
        if (isset($res[$kind])) return $res[$kind][0];
        if ($kind === 'epic') return 'Epic item';
        if ($kind === 'legendary') return 'Legendary item';
        if ($kind === 'set') return 'Legendary set piece';
        if (str_starts_with($kind, 'chest:')) return $types[substr($kind, 6)]['name'] ?? 'Chest';
        return $kind;
    };
    ?>
<style>
.ch-head{text-align:center;display:flex;flex-direction:column;align-items:center;gap:6px;padding-bottom:18px}
.ch-head h2{margin:0}
.ch-sub{font-size:14px;color:var(--s400);max-width:640px}
.ch-grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(300px,1fr));gap:18px;margin-bottom:22px}
.ch-card{position:relative;overflow:hidden;padding:20px;border-radius:16px;background:rgba(30,41,59,.45);border:1px solid var(--ui-border);
  display:flex;flex-direction:column;align-items:center;gap:10px;text-align:center}
.ch-card::before{content:"";position:absolute;inset:-40% -20% auto;height:120%;background:radial-gradient(closest-side,var(--cc),transparent);opacity:.18;pointer-events:none}
.ch-card h3{margin:0;font-size:20px;color:var(--cc)}
.ch-card p{margin:0;font-size:13px;color:var(--s400);line-height:1.5;max-width:320px}
.ch-art{width:150px;height:125px;filter:drop-shadow(0 10px 18px rgba(0,0,0,.45)) drop-shadow(0 0 14px var(--cc))}
.ch-card.has .ch-art{animation:chBob 2.6s ease-in-out infinite}
.ch-card:not(.has) .ch-art{filter:grayscale(.8) brightness(.6)}
@keyframes chBob{50%{transform:translateY(-6px) rotate(-1.5deg)}}
.ch-qty{font-size:28px;font-weight:800;color:var(--amber400);font-variant-numeric:tabular-nums;line-height:1}
.ch-qty span{display:block;font-size:11px;font-weight:600;letter-spacing:.08em;text-transform:uppercase;color:var(--s400);margin-top:4px}
.ch-btns{display:flex;gap:8px;flex-wrap:wrap;justify-content:center}
.ch-btns form{margin:0}
.ch-pity{width:100%;max-width:300px;font-size:12px;color:var(--s400)}
.ch-pity .bar{height:7px;border-radius:9999px;background:rgba(15,23,42,.7);border:1px solid var(--ui-border);overflow:hidden;margin-top:5px}
.ch-pity .bar i{display:block;height:100%;background:linear-gradient(90deg,var(--cc),#fde68a)}
.ch-odds{width:100%;text-align:left}
.ch-odds summary{cursor:pointer;font-size:13px;color:var(--indigo300);text-align:center}
.ch-odds table{width:100%;margin-top:8px;font-size:12px;border-collapse:collapse}
.ch-odds td{padding:4px 6px;border-bottom:1px solid var(--ui-divider);color:var(--s300)}
.ch-odds td.p{text-align:right;font-variant-numeric:tabular-nums;color:var(--s200)}
.ch-dot{display:inline-block;width:8px;height:8px;border-radius:50%;margin-right:6px;vertical-align:middle}
/* reveal */
.ch-reveal{margin:0 0 24px;padding:22px;border-radius:16px;background:radial-gradient(circle at 50% 0,rgba(120,72,10,.55),rgba(15,23,42,.94) 62%);border:1px solid rgba(251,191,36,.35)}
.ch-reveal h3{margin:0 0 4px;text-align:center;color:var(--amber300)}
.ch-reveal .hint{text-align:center;margin:0 0 16px;color:var(--s300)}
.ch-res{display:grid;grid-template-columns:repeat(auto-fill,minmax(150px,1fr));gap:12px}
.ch-r{--rc:#94a3b8;position:relative;padding:14px 10px 12px;border-radius:14px;text-align:center;background:rgba(15,23,42,.7);
  border:1px solid color-mix(in srgb,var(--rc) 55%,transparent);box-shadow:0 0 0 0 var(--rc);opacity:0;transform:translateY(14px) scale(.9) rotateY(70deg);
  animation:chIn .55s cubic-bezier(.2,.9,.3,1.2) forwards;animation-delay:calc(var(--i) * .22s + .35s)}
.ch-r.top{animation-name:chInTop;box-shadow:0 0 22px color-mix(in srgb,var(--rc) 55%,transparent)}
@keyframes chIn{to{opacity:1;transform:none}}
@keyframes chInTop{0%{opacity:0;transform:scale(.4) rotateY(90deg)}60%{opacity:1;transform:scale(1.12)}100%{opacity:1;transform:none}}
.ch-r img{display:block;width:76px;height:76px;margin:0 auto 8px;object-fit:contain;filter:drop-shadow(0 0 10px color-mix(in srgb,var(--rc) 70%,transparent))}
.ch-r .ico{font-size:42px;line-height:76px;height:76px;margin-bottom:8px}
.ch-r b{display:block;font-size:13px;color:var(--s100);line-height:1.35}
.ch-r em{display:block;font-style:normal;font-size:11px;font-weight:700;letter-spacing:.06em;text-transform:uppercase;color:var(--rc);margin-top:4px}
.ch-r small{display:block;font-size:11px;color:var(--s500);margin-top:2px}
.ch-r .pity{position:absolute;top:6px;right:8px;font-size:10px;color:#fde68a}
.ch-burst{display:flex;justify-content:center;margin:-4px 0 10px}
.ch-burst svg{width:110px;height:92px;animation:chShake .5s ease-in-out 2}
.ch-burst svg .lid{transform-origin:20px 44px;animation:chLid .5s ease-out .9s forwards}
@keyframes chShake{25%{transform:rotate(-5deg)}75%{transform:rotate(5deg)}}
@keyframes chLid{to{transform:rotate(-38deg) translateY(-6px)}}
.ch-two{display:grid;grid-template-columns:repeat(auto-fit,minmax(320px,1fr));gap:18px}
.ch-box{padding:18px;border-radius:14px;background:rgba(30,41,59,.4);border:1px solid var(--ui-border)}
.ch-box h3{margin:0 0 10px;font-size:16px;color:var(--s200)}
.ch-list{display:flex;flex-direction:column;gap:6px;max-height:360px;overflow:auto}
.ch-li{display:flex;align-items:center;gap:10px;padding:7px 10px;border-radius:10px;background:rgba(15,23,42,.5);font-size:13px;color:var(--s300)}
.ch-li img{width:34px;height:34px;object-fit:contain}
.ch-li .t{margin-left:auto;font-size:11px;color:var(--s500);white-space:nowrap}
.ch-li b{color:var(--s100)}
.ch-store{display:flex;flex-wrap:wrap;gap:10px;margin-top:6px}
.ch-store .it{width:92px;padding:8px;border-radius:10px;text-align:center;background:rgba(15,23,42,.55);border:1px solid var(--ui-border);font-size:11px;color:var(--s300)}
.ch-store .it img{width:60px;height:60px;object-fit:contain;display:block;margin:0 auto 4px}
@media (prefers-reduced-motion:reduce){.ch-r,.ch-burst svg,.ch-burst svg .lid,.ch-card.has .ch-art{animation:none;opacity:1;transform:none}}
</style>
<?php if ($msg !== null): ?><div class="msg <?= e($msg['type']) ?>" role="status"><?= e($msg['text']) ?></div><?php endif; ?>
  <div class="ch-head">
    <h2>Chests</h2>
    <div class="ch-sub">Win a guild war and every member of your guild gets <b><?= (int) sf_chest_setting('chestWarPerWin', 20) ?> War Chests</b>.
      Open them for gold, resources, epic and legendary items — and with luck a Dragon Chest or a piece of the <b>Infernal Dragon</b> set.</div>
  </div>
<?php if (!sf_chests_enabled()): ?>
  <div class="empty">Chests are closed right now.</div>
<?php else: ?>

  <?php if (is_array($results) && $results):
      $c = $types[$opened]['color'] ?? '#f59e0b'; ?>
  <section class="ch-reveal" id="reveal" style="--cc:<?= e($c) ?>">
    <div class="ch-burst"><?= sf_chest_svg($c) ?></div>
    <h3>You opened <?= count($results) ?> <?= e($types[$opened]['name'] ?? 'chest') ?><?= count($results) > 1 ? 's' : '' ?></h3>
    <p class="hint">Items are in your backpack (or Storage when it is full). Refresh the game to see them.</p>
    <div class="ch-res">
      <?php foreach ($results as $i => $r):
          $rc = $rar[$r['rarity']][2] ?? '#94a3b8';
          $img = sf_chest_reward_img($r);
          $top = in_array($r['rarity'], ['legendary', 'set'], true); ?>
        <div class="ch-r<?= $top ? ' top' : '' ?>" style="--rc:<?= e($rc) ?>;--i:<?= (int) $i ?>">
          <?php if (!empty($r['pity'])): ?><span class="pity" title="Guaranteed by the pity counter">★ guaranteed</span><?php endif; ?>
          <?php if ($img !== ''): ?><img src="<?= e($img) ?>" alt="">
          <?php else: ?><div class="ico"><?= str_starts_with($r['reward'], 'dragon') || $r['label'] === ($types['dragon']['name'] ?? '') ? '🐉' : '🎁' ?></div><?php endif; ?>
          <b><?= e($r['label']) ?></b>
          <em><?= e($rar[$r['rarity']][1] ?? $r['rarity']) ?></em>
          <?php if ($r['where'] === 'storage'): ?><small>In Storage</small><?php elseif ($r['where'] === 'bag'): ?><small>In your backpack</small><?php endif; ?>
        </div>
      <?php endforeach; ?>
    </div>
  </section>
  <?php endif; ?>

  <div class="ch-grid">
    <?php foreach ($types as $key => $t):
        $qty = (int) ($inv[$key] ?? 0);
        $table = sf_chest_table($key);
        $need = max(1, (int) sf_chest_setting($t['pity'][0], $t['pity'][1]));
        $left = sf_chest_pity_left($db, $pid, $key);
        $pityName = $t['pity'][2] === 'set' ? 'a set piece' : 'a legendary'; ?>
      <div class="ch-card<?= $qty > 0 ? ' has' : '' ?>" style="--cc:<?= e($t['color']) ?>">
        <?= sf_chest_svg($t['color'], 'ch-art') ?>
        <h3><?= e($t['name']) ?></h3>
        <p><?= e($t['about']) ?></p>
        <div class="ch-qty"><?= number_format($qty) ?><span>owned</span></div>
        <div class="ch-btns">
          <?php foreach ([1, 10] as $n): ?>
            <form method="post">
              <input type="hidden" name="tok" value="<?= e($tok) ?>"><input type="hidden" name="ch_act" value="open">
              <input type="hidden" name="chest" value="<?= e($key) ?>"><input type="hidden" name="n" value="<?= $n ?>">
              <button type="submit" <?= $qty >= $n ? '' : 'disabled' ?>>Open <?= $n ?></button>
            </form>
          <?php endforeach; ?>
        </div>
        <div class="ch-pity"><?= e(ucfirst($pityName)) ?> guaranteed in <b><?= $left ?></b> opening<?= $left === 1 ? '' : 's' ?>
          <div class="bar"><i style="width:<?= round(100 * ($need - $left) / $need) ?>%"></i></div></div>
        <details class="ch-odds"><summary>Rewards &amp; exact odds</summary>
          <table><?php foreach ($table as $row): $rc = $rar[$row['rarity']][2] ?? '#94a3b8'; ?>
            <tr><td><span class="ch-dot" style="background:<?= e($rc) ?>"></span><?= e($kindLabel($row['kind'], $res, $types)) ?></td>
                <td class="p"><?= $row['pct'] >= 1 ? number_format($row['pct'], 1) : number_format($row['pct'], 2) ?>%</td></tr>
          <?php endforeach; ?></table>
        </details>
      </div>
    <?php endforeach; ?>
  </div>

  <?php if ($store): ?>
  <div class="ch-box" style="margin-bottom:18px">
    <h3>📦 Storage (<?= count($store) ?>)</h3>
    <p class="hint" style="margin:0 0 8px">Items that did not fit in your backpack wait here. Free a slot in the game, then take them.</p>
    <div class="ch-store">
      <?php foreach (array_slice($store, 0, 40) as $s): $v = sf_ew_item_view((array) json_decode((string) $s['item_json'], true)); ?>
        <div class="it" title="<?= e(implode("\n", $v['lines'])) ?>"><?php if ($v['img']): ?><img src="..<?= e($v['img']) ?>" alt=""><?php endif; ?><?= e($v['name']) ?></div>
      <?php endforeach; ?>
    </div>
    <form method="post" style="margin-top:12px"><input type="hidden" name="tok" value="<?= e($tok) ?>">
      <button type="submit" name="ch_act" value="take">Take all to my backpack</button></form>
  </div>
  <?php endif; ?>

  <div class="ch-two">
    <div class="ch-box">
      <h3>🔥 Server — latest big finds</h3>
      <div class="ch-list">
        <?php $feed = sf_chest_feed($db, 15); if (!$feed): ?><div class="hint">Nothing big yet. Be the first!</div><?php endif; ?>
        <?php foreach ($feed as $f): $img = sf_chest_reward_img(['item' => $f['item_json'], 'reward' => '']); ?>
          <div class="ch-li"><?php if ($img): ?><img src="<?= e($img) ?>" alt=""><?php endif; ?>
            <span><b><?= e($f['player_name']) ?></b> found <b style="color:<?= e($rar[$f['rarity']][2] ?? '#fff') ?>"><?= e($f['label']) ?></b>
            in a <?= e($types[$f['chest']]['name'] ?? 'chest') ?></span><span class="t"><?= e(sf_chest_ago((int) $f['created'])) ?></span></div>
        <?php endforeach; ?>
      </div>
    </div>
    <div class="ch-box">
      <h3>📜 Your last openings</h3>
      <div class="ch-list">
        <?php $hist = sf_chest_history($db, $pid, 25); if (!$hist): ?><div class="hint">You have not opened a chest yet.</div><?php endif; ?>
        <?php foreach ($hist as $h): $img = sf_chest_reward_img(['item' => $h['item_json'], 'reward' => $h['reward']]); ?>
          <div class="ch-li"><?php if ($img): ?><img src="<?= e($img) ?>" alt=""><?php endif; ?>
            <span><b style="color:<?= e($rar[$h['rarity']][2] ?? '#fff') ?>"><?= e($h['label']) ?></b> · <?= e($types[$h['chest']]['name'] ?? '') ?></span>
            <span class="t"><?= e(sf_chest_ago((int) $h['created'])) ?></span></div>
        <?php endforeach; ?>
      </div>
      <?php $gr = sf_chest_grants($db, $pid, 5); if ($gr): ?>
        <h3 style="margin-top:14px">🎖️ Where your chests came from</h3>
        <div class="ch-list">
          <?php foreach ($gr as $g): ?>
            <div class="ch-li"><span><b><?= (int) $g['qty'] ?> × <?= e($types[$g['chest']]['name'] ?? $g['chest']) ?></b> —
              <?= $g['source'] === 'guildwar' ? 'guild war won' : ($g['source'] === 'admin' ? 'gift from the team' : e($g['source'])) ?></span>
              <span class="t"><?= e(sf_chest_ago((int) $g['created'])) ?></span></div>
          <?php endforeach; ?>
        </div>
      <?php endif; ?>
    </div>
  </div>
<?php endif; ?>
<script>
/* After opening, turn this page back into a normal GET so a browser refresh never opens again. */
try { if (document.getElementById('reveal') && history.replaceState) history.replaceState(null, '', location.href); } catch (e) {}
</script>
<?php
}
}
