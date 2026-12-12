<?php
/**
 * shop/pages/worldboss.php — WORLD RAID BOSS (2026-12)
 * Engine: sf/worldboss.php. POST runs inside the shop's per-player lock.
 */

declare(strict_types=1);

if (!isset($index) || !$index) exit;

require_once __DIR__ . '/../../sf/worldboss.php';

/** @var PDO $db @var array $player */

sf_boss_schema($db);
$GLOBALS['__boss_hit'] = null;

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' && isset($_POST['wb_act'])) {
    $act = (string) $_POST['wb_act'];
    try {
        if (!sf_ew_csrf_ok('boss')) $msg = ['type' => 'err', 'text' => 'The page was out of date. Please try again.'];
        elseif ($act === 'attack' || $act === 'attack_paid') {
            $r = sf_boss_attack($db, $player, $act === 'attack_paid');
            if (!$r['ok']) $msg = ['type' => 'err', 'text' => $r['error']];
            else {
                $GLOBALS['__boss_hit'] = $r;
                if ($r['killed']) $msg = ['type' => 'ok', 'text' => 'YOU LANDED THE KILLING BLOW! Rewards were sent to everyone who fought.'];
            }
        } elseif ($act === 'collect_all') {
            [$g, $m, $moved] = sf_ew_collect_all($db, (int) $player['ID']);
            $msg = ['type' => 'ok', 'text' => 'Collected ' . number_format($g) . ' gold' . ($m ? ', ' . number_format($m) . ' mushrooms' : '') . ($moved ? ", $moved item(s)" : '') . '.'];
        }
    } catch (Throwable $e) {
        error_log('boss: ' . $e->getMessage());
        $msg = ['type' => 'err', 'text' => 'Something went wrong. Nothing was changed.'];
    }
    $rq = $db->prepare('SELECT * FROM players WHERE ID = :id LIMIT 1');
    $rq->execute([':id' => (int) $player['ID']]);
    $player = $rq->fetch(PDO::FETCH_ASSOC) ?: $player;
}

if (!function_exists('sf_shop_render')) {
function sf_shop_render(array $player, array $SHOP, ?array $msg): void
{
    global $db;
    $pid = (int) $player['ID'];
    $tok = sf_ew_csrf('boss');
    $boss = sf_boss_current($db);
    $roster = sf_boss_roster();
    $hit = $GLOBALS['__boss_hit'];
    $last = $db->query("SELECT * FROM sf_boss WHERE status <> 'live' ORDER BY id DESC LIMIT 1")->fetch(PDO::FETCH_ASSOC);
    $cost = (int) sf_boss_setting('bossExtraAttackMush', 5);
    $famL = ['warrior' => 'Warriors, Berserkers, Battle Mages', 'mage' => 'Mages, Druids, Bards', 'scout' => 'Scouts, Assassins, Demon Hunters'];
    ?>
<?= sf_ew_css() ?>
<style>
.wb-stage{position:relative;overflow:hidden;display:grid;grid-template-columns:minmax(220px,340px) 1fr;gap:22px;align-items:center;padding:22px;border-radius:18px;margin-bottom:16px;
  background:radial-gradient(circle at 25% 40%,rgba(239,68,68,.35),transparent 55%),linear-gradient(135deg,#1c0b0b,#0b1020 70%);border:1px solid rgba(239,68,68,.45)}
@media (max-width:820px){.wb-stage{grid-template-columns:1fr;text-align:center}}
.wb-art{position:relative}
.wb-art img{width:100%;max-width:340px;border-radius:18px;border:2px solid rgba(239,68,68,.55);filter:drop-shadow(0 0 26px rgba(239,68,68,.55));animation:wbBreath 3.2s ease-in-out infinite}
.wb-art.hit img{animation:wbHit .45s ease-in-out 3}
@keyframes wbBreath{50%{transform:scale(1.03) translateY(-4px)}}
@keyframes wbHit{25%{transform:translateX(-10px) rotate(-3deg);filter:brightness(2) drop-shadow(0 0 30px #fff)}75%{transform:translateX(10px) rotate(3deg)}}
.wb-name{font-size:30px;font-weight:900;color:#fecaca;margin:0;line-height:1.1;text-shadow:0 2px 18px rgba(239,68,68,.6)}
.wb-title{font-size:14px;color:#fca5a5;text-transform:uppercase;letter-spacing:.12em;margin-top:4px}
.wb-hp{margin:16px 0 6px;height:22px;border-radius:9999px;background:rgba(0,0,0,.55);border:1px solid rgba(239,68,68,.5);overflow:hidden;position:relative}
.wb-hp i{display:block;height:100%;background:linear-gradient(90deg,#7f1d1d,#ef4444,#f97316);box-shadow:0 0 18px rgba(239,68,68,.7);transition:width 1.2s ease}
.wb-hp span{position:absolute;inset:0;display:flex;align-items:center;justify-content:center;font-size:12px;font-weight:800;color:#fff;text-shadow:0 1px 2px #000}
.wb-meta{display:flex;flex-wrap:wrap;gap:8px 18px;font-size:13px;color:#fecaca}
.wb-meta b{color:#fff}
.wb-weak{display:inline-block;margin-top:10px;padding:6px 12px;border-radius:9999px;background:rgba(250,204,21,.15);border:1px solid rgba(250,204,21,.45);color:#fde68a;font-size:13px}
.wb-act{display:flex;flex-wrap:wrap;gap:10px;margin-top:16px}
@media (max-width:820px){.wb-act{justify-content:center}}
.wb-act form{margin:0}
.gf-page .wb-act button.big{font-size:17px;padding:12px 26px;background:linear-gradient(90deg,#dc2626,#f97316);box-shadow:0 0 20px rgba(239,68,68,.5)}
.wb-cd{font-size:13px;color:#fca5a5;align-self:center}
.wb-result{margin-bottom:16px;padding:16px;border-radius:14px;background:rgba(15,23,42,.75);border:1px solid rgba(249,115,22,.45);text-align:center}
.wb-result .big{font-size:34px;font-weight:900;color:#fdba74;font-variant-numeric:tabular-nums;text-shadow:0 0 18px rgba(249,115,22,.6)}
.wb-hits{display:flex;flex-wrap:wrap;justify-content:center;gap:6px;margin-top:10px}
.wb-hits span{padding:4px 9px;border-radius:8px;background:rgba(30,41,59,.9);font-size:12px;color:var(--s200);font-variant-numeric:tabular-nums;opacity:0;animation:wbPop .35s ease-out forwards;animation-delay:calc(var(--i) * .12s)}
.wb-hits span.c{background:rgba(234,88,12,.35);color:#fff;font-weight:800}
@keyframes wbPop{from{opacity:0;transform:translateY(8px) scale(.8)}to{opacity:1;transform:none}}
.wb-tiers td{font-size:13px}
</style>
<?php if ($msg !== null): ?><div class="msg <?= e($msg['type']) ?>" role="status"><?= e($msg['text']) ?></div><?php endif; ?>
<?= sf_ew_inbox_bar($db, $pid, $tok, 'wb_act') ?>
<?php if (!sf_boss_enabled()): ?><div class="empty">The World Boss is resting.</div>
<?php elseif (!$boss): ?>
  <div class="ew-head"><h2>World Boss</h2><div class="ew-sub">The realm is quiet… the next boss rises in a few hours.
    <?php if ($last): ?><br>Last: <b><?= e(($roster[$last['bkey']][0] ?? '') . ' ' . ($roster[$last['bkey']][1] ?? '')) ?></b> — <?= $last['status'] === 'dead' ? 'slain by <b>' . e($last['killer_name']) . '</b>' : 'fled' ?>.<?php endif; ?></div></div>
<?php else:
    $b = $roster[$boss['bkey']];
    $pct = (int) $boss['hp_max'] > 0 ? 100 * (int) $boss['hp'] / (int) $boss['hp_max'] : 0;
    $cd = sf_boss_cooldown_left($db, (int) $boss['id'], $pid);
    $me = sf_boss_my_rank($db, (int) $boss['id'], $pid);
    $weakMe = sf_boss_family((int) $player['class']) === $b[2]; ?>
  <section class="wb-stage">
    <div class="wb-art<?= $hit ? ' hit' : '' ?>"><img src="../res/ui/boss/<?= e($b[3]) ?>" alt=""></div>
    <div>
      <h2 class="wb-name"><?= e($b[0]) ?></h2><div class="wb-title"><?= e($b[1]) ?></div>
      <div class="wb-hp"><i style="width:<?= max(0.3, round($pct, 2)) ?>%"></i><span><?= number_format((int) $boss['hp']) ?> / <?= number_format((int) $boss['hp_max']) ?> HP (<?= number_format($pct, 1) ?>%)</span></div>
      <div class="wb-meta"><span>Flees in <b><?= e(sf_ew_left((int) $boss['ends'])) ?></b></span>
        <span>Fighters <b><?= number_format((int) $db->query('SELECT COUNT(*) FROM sf_boss_hits WHERE boss_id = ' . (int) $boss['id'])->fetchColumn()) ?></b></span>
        <?php if ($me['rank']): ?><span>You: <b>#<?= $me['rank'] ?></b> · <?= e(sf_ew_short($me['damage'])) ?> damage · <?= $me['attacks'] ?> attacks</span><?php endif; ?></div>
      <div class="wb-weak">⚡ Weak to <?= e($famL[$b[2]] ?? $b[2]) ?>: +<?= (int) sf_boss_setting('bossWeakPct', 50) ?>% damage<?= $weakMe ? ' — that is you!' : '' ?></div>
      <div class="wb-act">
        <form method="post"><input type="hidden" name="tok" value="<?= e($tok) ?>"><button type="submit" class="big" name="wb_act" value="attack" <?= $cd > 0 ? 'disabled' : '' ?>>⚔️ Attack</button></form>
        <?php if ($cd > 0): ?>
          <span class="wb-cd">Free attack in <b data-cd="<?= $cd ?>"><?= e(sf_ew_left(time() + $cd)) ?></b></span>
          <?php if ($cost > 0): ?><form method="post"><input type="hidden" name="tok" value="<?= e($tok) ?>"><button type="submit" name="wb_act" value="attack_paid">Attack now (<?= $cost ?> <img src="img/mush.png" alt="" style="width:14px;vertical-align:middle">)</button></form><?php endif; ?>
        <?php endif; ?>
      </div>
    </div>
  </section>

  <?php if ($hit): $r = $hit['result']; ?>
  <div class="wb-result">
    <div class="ew-muted">Your attack<?= $r['weak'] ? ' — weak spot hit!' : '' ?><?= $r['crits'] ? ' — ' . $r['crits'] . ' critical hit(s)' : '' ?></div>
    <div class="big"><?= number_format((int) $r['damage']) ?></div>
    <div class="wb-hits"><?php foreach ($r['hits'] as $i => $h): ?><span class="<?= $h > $r['per_hit'] * $r['mult'] * 1.3 ? 'c' : '' ?>" style="--i:<?= $i ?>"><?= e(sf_ew_short($h)) ?></span><?php endforeach; ?></div>
  </div>
  <?php endif; ?>

  <div class="ew-grid" style="grid-template-columns:repeat(auto-fit,minmax(320px,1fr))">
    <div class="ew-box"><h3>🏆 Damage ranking</h3>
      <?php $rank = sf_boss_ranking($db, (int) $boss['id'], 15); if (!$rank): ?><div class="ew-muted">Nobody has struck yet. Be the first!</div><?php else: ?>
      <table class="ew-tbl"><thead><tr><th>#</th><th>Player</th><th class="n">Damage</th><th class="n">Share</th><th class="n">Best hit</th></tr></thead><tbody>
        <?php $tot = max(1, (int) $boss['hp_max'] - (int) $boss['hp']); foreach ($rank as $i => $h): ?>
          <tr<?= (int) $h['player_id'] === $pid ? ' style="background:rgba(88,28,135,.25)"' : '' ?>><td><?= $i + 1 ?></td><td><?= e($h['player_name']) ?></td>
            <td class="n"><?= e(sf_ew_short((int) $h['damage'])) ?></td><td class="n"><?= number_format(100 * (int) $h['damage'] / $tot, 1) ?>%</td><td class="n"><?= e(sf_ew_short((int) $h['best'])) ?></td></tr>
        <?php endforeach; ?>
      </tbody></table><?php endif; ?>
    </div>
    <div class="ew-box"><h3>🎁 Rewards when it dies</h3>
      <table class="ew-tbl wb-tiers"><tbody>
        <?php foreach (sf_boss_tiers() as [$from, $to, $dragon, $war, $label]): ?>
          <tr><td><b><?= e($label) ?></b></td><td><?= $dragon ? $dragon . ' Dragon Chest' . ($dragon > 1 ? 's' : '') . ' + ' : '' ?><?= $war ?> War Chests</td></tr>
        <?php endforeach; ?>
        <tr><td><b>Killing blow</b></td><td>+<?= (int) sf_boss_setting('bossKillerDragon', 1) ?> Dragon Chest</td></tr>
        <tr><td><b>Gold pool</b></td><td><?= e(sf_ew_short((int) sf_boss_setting('bossGoldPool', 2000000000))) ?> gold shared by damage</td></tr>
      </tbody></table>
      <p class="ew-muted" style="margin-top:8px">If it flees, every fighter gets <?= (int) sf_boss_setting('bossFledWar', 1) ?> War Chest. Your damage uses your real attributes, weapon and every damage bonus (Mystic, Guild Camp, sets, territory).</p>
    </div>
    <div class="ew-box"><h3>🔥 Live battle</h3><div style="display:flex;flex-direction:column;gap:6px;max-height:320px;overflow:auto">
      <?php foreach (sf_boss_feed($db, (int) $boss['id'], 20) as $f): ?>
        <div style="font-size:12px;color:var(--s400);padding:6px 10px;border-radius:8px;background:rgba(15,23,42,.5)"><b style="color:var(--s200)"><?= e($f['player_name']) ?></b> hit for <b style="color:#fdba74"><?= e(sf_ew_short((int) $f['damage'])) ?></b><?= (int) $f['weak'] ? ' ⚡' : '' ?><?= (int) $f['crits'] ? ' 💥×' . (int) $f['crits'] : '' ?>
          <span class="ew-muted"> · <?= e(date('H:i', (int) $f['created'])) ?></span></div>
      <?php endforeach; ?>
    </div></div>
  </div>
<?php endif; ?>
<script>
(function(){
  var el = document.querySelector('[data-cd]'); if (!el) return;
  var left = +el.dataset.cd, t = setInterval(function(){
    left--; if (left <= 0) { clearInterval(t); location.href = location.href.split('#')[0]; return; }
    var h = Math.floor(left / 3600), m = Math.floor(left % 3600 / 60), s = left % 60;
    el.textContent = (h ? h + 'h ' : '') + m + 'm ' + s + 's';
  }, 1000);
  try { if (history.replaceState && document.querySelector('.msg,.wb-result')) history.replaceState(null, '', location.href); } catch (e) {}
})();
</script>
<?php
}
}
