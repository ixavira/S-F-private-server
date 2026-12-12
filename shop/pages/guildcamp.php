<?php
/**
 * shop/pages/guildcamp.php — GUILD CAMP (2026-12)
 *
 * Members deposit resources into the guild treasury; the guild leader upgrades
 * buildings; every member gets the bonuses. Engine and numbers: sf/guild_camp.php.
 * POST runs inside the shop's per-player lock (shop/index.php).
 */

declare(strict_types=1);

if (!isset($index) || !$index) exit;

require_once __DIR__ . '/../../sf/guild_camp.php';

/** @var PDO $db @var array $player */

sf_camp_schema($db);

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' && isset($_POST['camp_act'])) {
    $act = (string) $_POST['camp_act'];
    $err = '';
    if (!sf_camp_enabled()) {
        $err = 'The Guild Camp is closed right now.';
    } elseif ($act === 'deposit') {
        $res = (string) ($_POST['res'] ?? '');
        $amt = (int) preg_replace('/[^0-9]/', '', (string) ($_POST['amount'] ?? '0'));
        $err = sf_camp_deposit($db, $player, $res, $amt);
        if ($err === '') $msg = ['type' => 'ok', 'text' => 'Deposited ' . nf($amt) . ' ' . sf_camp_resources()[$res][0] . ' into the guild treasury.'];
    } elseif ($act === 'upgrade') {
        $b = (string) ($_POST['building'] ?? '');
        $err = sf_camp_upgrade($db, $player, $b);
        if ($err === '') $msg = ['type' => 'ok', 'text' => (sf_camp_buildings()[$b][1] ?? 'Building') . ': upgrade started.'];
    }
    if ($err !== '') $msg = ['type' => 'err', 'text' => $err];
    // fresh balances for the page
    $rq = $db->prepare('SELECT players.*, fortress.wood, fortress.stone, fortress.b0 AS fort_level, underworld.soul
                        FROM players LEFT JOIN fortress ON fortress.owner = players.ID
                        LEFT JOIN underworld ON underworld.owner = players.ID WHERE players.ID = :id LIMIT 1');
    $rq->execute([':id' => (int) $player['ID']]);
    $player = $rq->fetch(PDO::FETCH_ASSOC) ?: $player;
}

if (!function_exists('sf_camp_fmt_time')) {
function sf_camp_fmt_time(int $s): string
{
    if ($s <= 0) return 'instant';
    $d = intdiv($s, 86400); $h = intdiv($s % 86400, 3600); $m = intdiv($s % 3600, 60); $sec = $s % 60;
    if ($d > 0) return $d . 'd ' . $h . 'h ' . $m . 'm';
    if ($h > 0) return $h . 'h ' . $m . 'm ' . $sec . 's';
    return $m . 'm ' . $sec . 's';
}
}

if (!function_exists('sf_shop_render')) {
function sf_shop_render(array $player, array $SHOP, ?array $msg): void
{
    global $db;
    $gid  = (int) ($player['guild'] ?? 0);
    $res  = sf_camp_resources();
    $blds = sf_camp_buildings();
    $max  = sf_camp_max_level();
    $now  = (int) ($GLOBALS['CURRTIME'] ?? time());
    ?>
<style>
.cp-head{text-align:center;display:flex;flex-direction:column;align-items:center;gap:6px;padding-bottom:20px}
.cp-head h2{margin:0}
.cp-sub{font-size:14px;color:var(--s400)}
.cp-kpis{display:flex;flex-wrap:wrap;justify-content:center;gap:12px;margin-top:10px}
.cp-kpi{min-width:150px;padding:12px 20px;border-radius:12px;text-align:center;background:rgba(30,41,59,.4);border:1px solid var(--ui-border)}
.cp-kpi.hi{background:rgba(168,85,247,.15);border-color:rgba(168,85,247,.4);box-shadow:0 0 15px rgba(168,85,247,.25)}
.cp-kpi span{display:block;font-size:12px;text-transform:uppercase;letter-spacing:.05em;color:var(--s400)}
.cp-kpi b{display:block;font-size:22px;color:var(--amber400);font-variant-numeric:tabular-nums}
.cp-tre{margin-top:6px}
.cp-tre h3{text-align:center;color:var(--s200);font-size:18px}
.cp-tre .hint{text-align:center;margin:2px 0 12px}
.cp-res{display:grid;grid-template-columns:repeat(auto-fill,minmax(112px,1fr));gap:10px}
.cp-r{position:relative;padding:12px 8px;border-radius:12px;text-align:center;background:rgba(30,41,59,.4);border:1px solid var(--ui-border)}
.cp-r img{display:block;width:24px;height:24px;margin:0 auto 4px;object-fit:contain}
.cp-r span{display:block;font-size:12px;color:var(--s400)}
.cp-r b{display:block;font-size:14px;color:var(--s200);font-variant-numeric:tabular-nums}
.cp-r details{position:absolute;top:6px;right:6px}
.cp-r summary{list-style:none;cursor:pointer;width:22px;height:22px;border-radius:6px;display:flex;align-items:center;justify-content:center;
  background:var(--ui-grad);color:#fff;font-weight:700;font-size:14px}
.cp-r summary::-webkit-details-marker{display:none}
.cp-r details[open]{position:static;margin-top:8px}
.cp-r details[open] summary{display:none}
.cp-r form{display:flex;flex-direction:column;gap:6px}
.cp-tabs{display:flex;flex-wrap:wrap;gap:8px;justify-content:center;margin:22px 0 18px}
.gf-page .cp-tabs button{background:rgba(30,41,59,.8);border:1px solid rgba(51,65,85,.6);color:var(--s300);font-weight:500;box-shadow:none;padding:8px 16px}
.gf-page .cp-tabs button[aria-selected=true]{background:rgba(88,28,135,.4);border-color:rgba(168,85,247,.6);color:var(--purple300)}
.gf-page .cp-tabs button:hover{transform:none}
.cp-grid{display:grid;grid-template-columns:repeat(auto-fill,minmax(300px,1fr));gap:16px}
.cp-b{display:flex;flex-direction:column;gap:6px;padding:18px;border-radius:12px;background:rgba(30,41,59,.4);border:1px solid var(--ui-border)}
.cp-b .top{display:flex;align-items:center;gap:10px}
.cp-b .em{font-size:28px;line-height:1}
.cp-b h4{margin:0;font-size:16px;color:var(--amber400);font-weight:700}
.cp-b .lv{display:flex;gap:8px;font-size:12px;color:var(--s400)}
.cp-b .lv b{color:var(--indigo300)}
.cp-b p{font-size:13px;color:var(--s400);line-height:1.55}
.cp-b .bn{font-size:13px;color:var(--s400)}
.cp-b .bn b{color:var(--s200)}
.cp-cost{display:grid;grid-template-columns:1fr 1fr;gap:4px 12px;font-size:12px;padding:10px;border-radius:8px;background:rgba(15,23,42,.5);border:1px solid var(--ui-border)}
.cp-cost div{display:flex;align-items:center;gap:6px;color:var(--s300);font-variant-numeric:tabular-nums}
.cp-cost div.no{color:#fca5a5}
.cp-cost img{width:16px;height:16px;object-fit:contain}
.cp-b .ft{margin-top:auto;display:flex;align-items:center;justify-content:space-between;gap:8px;padding-top:10px;border-top:1px solid var(--ui-divider);font-size:12px;color:var(--s400)}
.cp-max{color:var(--emerald400);font-weight:600;font-size:13px}
.cp-build{color:var(--amber300);font-weight:600;font-size:13px}
.cp-bar{height:8px;border-radius:9999px;background:rgba(15,23,42,.6);border:1px solid var(--ui-border);overflow:hidden}
.cp-bar span{display:block;height:100%;background:var(--amber500)}
.cp-tbl td,.cp-tbl th{text-align:left}
.cp-tbl td.n{font-variant-numeric:tabular-nums;text-align:right}
.cp-tbl tr.me td{background:rgba(88,28,135,.25)}
.cp-info p{font-size:14px;color:var(--s300);line-height:1.7;margin-bottom:10px}
</style>
<?php if ($msg !== null): ?><div class="msg <?= e($msg['type']) ?>" role="status"><?= e($msg['text']) ?></div><?php endif; ?>
<?php if (!sf_camp_enabled()): ?>
  <div class="empty">The Guild Camp is closed right now.</div>
<?php elseif ($gid <= 0): ?>
  <div class="cp-head"><h2>Guild Camp</h2><div class="cp-sub">Join a guild in the game to use the Guild Camp.</div></div>
<?php else:
    $state = sf_camp_state($db, $gid, true);
    $tre   = sf_camp_treasury($db, $gid);
    $power = sf_camp_power($state);
    $rank  = null;
    $ranking = sf_camp_ranking($db, 100);
    foreach ($ranking as $i => $r) if ($r['guild_id'] === $gid) { $rank = $i + 1; break; }
    $gname = '';
    try { $q = $db->prepare('SELECT name FROM guilds WHERE ID = :g'); $q->execute([':g' => $gid]); $gname = (string) $q->fetchColumn(); } catch (Throwable $e) {}
    $canBuild = sf_camp_can_build($player);
    $builderPct = $state['builder']['level'] * sf_camp_pct_per_level('builder');
    $busy = count(array_filter($state, static fn($s) => $s['build_until'] > 0));
    $myBal = [
        'gold' => intdiv((int) $player['silver'], 100), 'mush' => (int) $player['mush'], 'wood' => (int) ($player['wood'] ?? 0),
        'stone' => (int) ($player['stone'] ?? 0), 'soul' => (int) ($player['soul'] ?? 0), 'luckycoin' => (int) ($player['luckycoin'] ?? 0),
    ];
    [$myBal['metal'], $myBal['arcane']] = sf_shop_blacksmith($player);
?>
  <div class="cp-head">
    <h2><?= e($gname) ?></h2>
    <div class="cp-sub">Cooperative camp progression for all members</div>
    <div class="cp-kpis">
      <div class="cp-kpi hi"><span>Camp Power</span><b><?= nf($power) ?></b></div>
      <div class="cp-kpi"><span>Global Rank</span><b><?= $rank ? '#' . nf($rank) : '—' ?></b></div>
    </div>
  </div>

  <div class="cp-tre">
    <h3>Guild Treasury</h3>
    <div class="hint">Tap + to deposit from your balance. Deposits cannot be taken back.</div>
    <div class="cp-res">
      <?php foreach ($res as $k => [$label, $icon]): ?>
        <div class="cp-r">
          <img src="img/<?= e($icon) ?>" alt="">
          <span><?= e($label) ?></span>
          <b><?= nf($tre[$k]) ?></b>
          <details>
            <summary title="Deposit <?= e($label) ?>">+</summary>
            <form method="post">
              <input type="hidden" name="camp_act" value="deposit">
              <input type="hidden" name="res" value="<?= e($k) ?>">
              <input type="text" inputmode="numeric" name="amount" placeholder="Amount" aria-label="Amount of <?= e($label) ?>" required>
              <span>You have <?= nf($myBal[$k] ?? 0) ?></span>
              <button type="submit">Deposit</button>
            </form>
          </details>
        </div>
      <?php endforeach; ?>
    </div>
  </div>

  <div class="cp-tabs" role="tablist">
    <button type="button" role="tab" aria-selected="true" data-cp-tab="b">Buildings</button>
    <button type="button" role="tab" aria-selected="false" data-cp-tab="r">Ranking</button>
    <button type="button" role="tab" aria-selected="false" data-cp-tab="a">Activity &amp; Contributions</button>
    <button type="button" role="tab" aria-selected="false" data-cp-tab="i">Informations</button>
  </div>

  <div data-cp-pane="b" class="cp-grid">
    <?php foreach ($blds as $b => [$emo, $name, $desc]):
        $lvl = (int) $state[$b]['level'];
        $pct = sf_camp_pct_per_level($b);
        $bu  = (int) $state[$b]['build_until'];
        $cost = sf_camp_cost($lvl);
        $limitQ = $b !== 'quarters' && !empty(sf_camp_setting('campQuartersLimit', true)) && $lvl >= (int) $state['quarters']['level'];
        $enough = true;
        foreach ($cost as $rk => $need) if ($need > $tre[$rk]) $enough = false; ?>
      <div class="cp-b">
        <div class="top"><span class="em" aria-hidden="true"><?= $emo ?></span><div><h4><?= e($name) ?></h4>
          <div class="lv"><span>Max Lv <?= nf($max) ?></span><span>Lv <b><?= nf($lvl) ?></b></span></div></div></div>
        <p><?= e($desc) ?></p>
        <?php if ($pct > 0): ?>
          <div class="bn">Current bonus: <b>+<?= e(rtrim(rtrim(number_format($lvl * $pct, 2, '.', ''), '0'), '.')) ?>%</b> / +<?= e(rtrim(rtrim(number_format($max * $pct, 2, '.', ''), '0'), '.')) ?>%</div>
          <div class="bn">Each upgrade: <b>+<?= e(rtrim(rtrim(number_format($pct, 2, '.', ''), '0'), '.')) ?>%</b></div>
        <?php endif; ?>
        <?php if ($bu > 0):
            $st = (int) $state[$b]['build_started']; $tot = max(1, $bu - $st); $done = min(100, max(0, (int) round(($now - $st) * 100 / $tot))); ?>
          <div class="cp-build">Building level <?= nf($lvl + 1) ?> — <span data-cp-left="<?= $bu ?>"><?= e(sf_camp_fmt_time($bu - $now)) ?></span> left</div>
          <div class="cp-bar"><span style="width:<?= $done ?>%"></span></div>
        <?php elseif ($lvl >= $max): ?>
          <div class="cp-max">Maximum level reached.</div>
        <?php else: ?>
          <div style="font-size:12px;color:var(--s400)">Next level cost</div>
          <div class="cp-cost">
            <?php foreach ($cost as $rk => $need): if ($need <= 0) continue; ?>
              <div class="<?= $need > $tre[$rk] ? 'no' : '' ?>"><img src="img/<?= e($res[$rk][1]) ?>" alt="<?= e($res[$rk][0]) ?>"><?= nf($need) ?></div>
            <?php endforeach; ?>
          </div>
          <div style="font-size:12px;color:var(--s400)">Build time: <b style="color:var(--s200)"><?= e(sf_camp_fmt_time(sf_camp_build_seconds($lvl, $builderPct))) ?></b></div>
        <?php endif; ?>
        <div class="ft">
          <?php if ($lvl >= $max): ?><span class="cp-max">Maxed</span>
          <?php elseif ($bu > 0): ?><span>Under construction</span>
          <?php elseif (!$canBuild): ?><span><?= !empty(sf_camp_setting('campOfficersCanBuild', false)) ? 'Leader & officers only' : 'Guild Leader Only' ?></span>
          <?php elseif ($limitQ): ?><span>Upgrade Camp Quarters first</span>
          <?php else: ?>
            <span><?= $enough ? '' : 'Not enough in the treasury' ?></span>
            <form method="post"><input type="hidden" name="camp_act" value="upgrade"><input type="hidden" name="building" value="<?= e($b) ?>">
              <button type="submit" <?= ($enough && $busy < max(1, (int) sf_camp_setting('campParallelBuilds', 1))) ? '' : 'disabled' ?>>Upgrade</button></form>
          <?php endif; ?>
        </div>
      </div>
    <?php endforeach; ?>
  </div>

  <div data-cp-pane="r" hidden>
    <table class="cp-tbl">
      <thead><tr><th>#</th><th>Guild</th><th style="text-align:right">Camp Power</th></tr></thead>
      <tbody>
      <?php if (!$ranking): ?><tr><td colspan="3"><div class="empty">No camps yet.</div></td></tr><?php endif; ?>
      <?php foreach ($ranking as $i => $r): ?>
        <tr class="<?= $r['guild_id'] === $gid ? 'me' : '' ?>"><td><?= $i + 1 ?></td><td><?= e($r['name']) ?></td><td class="n"><?= nf($r['power']) ?></td></tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </div>

  <div data-cp-pane="a" hidden>
    <?php
    $contrib = [];
    try {
        $q = $db->prepare('SELECT c.player_id, p.name, c.resource, c.amount FROM guild_camp_contrib c LEFT JOIN players p ON p.ID = c.player_id WHERE c.guild_id = :g');
        $q->execute([':g' => $gid]);
        foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $contrib[(int) $r['player_id']]['name'] = (string) ($r['name'] ?: '#' . $r['player_id']);
            $contrib[(int) $r['player_id']][(string) $r['resource']] = (int) $r['amount'];
        }
    } catch (Throwable $e) {}
    uasort($contrib, static fn($a, $b) => ($b['gold'] ?? 0) <=> ($a['gold'] ?? 0));
    $log = [];
    try {
        $q = $db->prepare('SELECT * FROM guild_camp_log WHERE guild_id = :g ORDER BY id DESC LIMIT 40');
        $q->execute([':g' => $gid]);
        $log = $q->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable $e) {}
    ?>
    <h3 style="color:var(--s200);margin-bottom:10px">Contributions</h3>
    <div style="overflow-x:auto">
    <table class="cp-tbl">
      <thead><tr><th>Member</th><?php foreach ($res as $k => [$label, $icon]): ?><th style="text-align:right"><img src="img/<?= e($icon) ?>" alt="<?= e($label) ?>" title="<?= e($label) ?>" style="width:18px;height:18px;vertical-align:middle"></th><?php endforeach; ?></tr></thead>
      <tbody>
      <?php if (!$contrib): ?><tr><td colspan="<?= count($res) + 1 ?>"><div class="empty">No deposits yet.</div></td></tr><?php endif; ?>
      <?php foreach ($contrib as $pid => $c): ?>
        <tr class="<?= $pid === (int) $player['ID'] ? 'me' : '' ?>"><td><?= e($c['name']) ?></td>
          <?php foreach (array_keys($res) as $k): ?><td class="n"><?= nf($c[$k] ?? 0) ?></td><?php endforeach; ?></tr>
      <?php endforeach; ?>
      </tbody>
    </table>
    </div>
    <h3 style="color:var(--s200);margin:22px 0 10px">Activity</h3>
    <table class="cp-tbl">
      <tbody>
      <?php if (!$log): ?><tr><td><div class="empty">Nothing yet.</div></td></tr><?php endif; ?>
      <?php foreach ($log as $l):
          $who = (string) $l['player_name'];
          $bn  = $blds[(string) $l['building']][1] ?? (string) $l['building'];
          $txt = match ((string) $l['action']) {
              'deposit' => ($who ?: 'Someone') . ' deposited ' . nf((int) $l['amount']) . ' ' . ($res[(string) $l['resource']][0] ?? ''),
              'upgrade' => ($who ?: 'The leader') . ' started ' . $bn . ' level ' . nf((int) $l['level']),
              'built'   => $bn . ' reached level ' . nf((int) $l['level']),
              default   => (string) $l['action'],
          }; ?>
        <tr><td style="white-space:nowrap;color:var(--s500)"><?= e(date('Y-m-d H:i', (int) $l['created_at'])) ?></td><td><?= e($txt) ?></td></tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </div>

  <div data-cp-pane="i" hidden class="cp-info">
    <p><b>How it works.</b> Every member can put resources into the guild treasury. The guild leader<?= !empty(sf_camp_setting('campOfficersCanBuild', false)) ? ' and the officers' : '' ?> spend it to upgrade the camp buildings. Every member of the guild gets the bonuses of all buildings.</p>
    <p><b>Camp Quarters</b> decides how high the other buildings can go<?= !empty(sf_camp_setting('campQuartersLimit', true)) ? '' : ' (this limit is turned off on this server)' ?>. <b>Camp Builder</b> makes construction faster. Only <?= nf(max(1, (int) sf_camp_setting('campParallelBuilds', 1))) ?> building can be under construction at a time.</p>
    <p><b>Costs</b> grow with every level. <b>Camp Power</b> is twice the sum of all building levels and decides the ranking.</p>
    <p><b>Leaving the guild</b> ends your bonuses. What you deposited stays with the guild.</p>
  </div>

<script>
(function () {
  var tabs = document.querySelectorAll('[data-cp-tab]');
  tabs.forEach(function (t) {
    t.addEventListener('click', function () {
      tabs.forEach(function (x) { x.setAttribute('aria-selected', x === t ? 'true' : 'false'); });
      document.querySelectorAll('[data-cp-pane]').forEach(function (p) { p.hidden = p.getAttribute('data-cp-pane') !== t.getAttribute('data-cp-tab'); });
    });
  });
  var left = document.querySelectorAll('[data-cp-left]');
  if (left.length) setInterval(function () {
    var now = Math.floor(Date.now() / 1000);
    left.forEach(function (el) {
      var s = parseInt(el.getAttribute('data-cp-left'), 10) - now;
      if (s <= 0) { el.textContent = 'done — reload'; return; }
      var d = Math.floor(s / 86400), h = Math.floor(s % 86400 / 3600), m = Math.floor(s % 3600 / 60), x = s % 60;
      el.textContent = d > 0 ? d + 'd ' + h + 'h ' + m + 'm' : (h > 0 ? h + 'h ' + m + 'm ' + x + 's' : m + 'm ' + x + 's');
    });
  }, 1000);
})();
</script>
<?php endif;
}
}
