<?php
/**
 * shop/pages/territory.php — TERRITORY WAR map (2026-12)
 *
 * The live map of Ashkar, the guild's regions and bonuses, the leader's
 * command panel (target + walls), the season ranking and the war log.
 * Battles themselves happen in the game (guild wars and raids). Engine:
 * sf/territory.php. POST runs inside the shop's per-player lock.
 */

declare(strict_types=1);

if (!isset($index) || !$index) exit;

require_once __DIR__ . '/../../sf/territory.php';

/** @var PDO $db @var array $player */

sf_terr_schema($db);
try {
    sf_terr_maybe_end_season($db);
    $__season = sf_terr_season($db);
    sf_terr_tick($db, (int) $__season['id']);
} catch (Throwable $e) {
    error_log('Territory update: ' . $e->getMessage());
    echo '<div class="msg err">The territory map is updating. Please refresh.</div>';
    return;
}

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' && isset($_POST['tw_act'])) {
    $act = (string) $_POST['tw_act'];
    $err = ''; $ok = '';
    try {
        if (!sf_ew_csrf_ok('territory')) $err = 'The page was out of date. Please try again.';
        elseif ($act === 'target') {
            $r = (int) ($_POST['region'] ?? 0);
            $err = sf_terr_set_target($db, $player, $r);
            if ($err === '') $ok = 'Target set: ' . (sf_terr_regions()[$r][0] ?? '') . '. Now win guild wars against its owner' . ((int) sf_terr_state($db)[$r]['owner'] === 0 ? ' — for a neutral region: win guild raids.' : '.');
        } elseif ($act === 'clear') {
            if (!sf_ew_is_leader($player)) $err = 'Only the guild leader chooses the target.';
            else { $db->prepare('DELETE FROM sf_terr_targets WHERE guild_id = :g')->execute([':g' => (int) $player['guild']]); $ok = 'Target cleared.'; }
        } elseif ($act === 'wall') {
            $r = (int) ($_POST['region'] ?? 0);
            $err = sf_terr_raise_wall($db, $player, $r);
            if ($err === '') $ok = 'The wall of ' . (sf_terr_regions()[$r][0] ?? '') . ' was raised.';
        }
    } catch (Throwable $e) {
        error_log('territory: ' . $e->getMessage());
        $err = 'Something went wrong. Nothing was changed.';
    }
    $msg = $err !== '' ? ['type' => 'err', 'text' => $err] : ['type' => 'ok', 'text' => $ok];
}

if (!function_exists('sf_shop_render')) {
function sf_shop_render(array $player, array $SHOP, ?array $msg): void
{
    global $db;
    $season = sf_terr_season($db);
    $state = sf_terr_state($db);
    $regs  = sf_terr_regions();
    $kinds = sf_terr_kinds();
    $targets = sf_terr_targets($db);
    $gid = (int) ($player['guild'] ?? 0);
    $leader = sf_ew_is_leader($player);
    $myTarget = $targets[$gid] ?? 0;
    $owners = array_unique(array_merge(array_column($state, 'owner'), array_keys($targets)));
    $names = sf_terr_guild_names($db, array_merge($owners, [$gid]));
    $mine = sf_terr_guild_regions($state, $gid);
    $tok = sf_ew_csrf('territory');
    $rank = sf_terr_ranking($db, (int) $season['id'], 10);
    $treasury = 0;
    if ($gid > 0) {
        try { $q = $db->prepare('SELECT gold FROM guild_camp_treasury WHERE guild_id = :g'); $q->execute([':g' => $gid]); $treasury = (int) $q->fetchColumn(); } catch (Throwable $e) {}
    }
    $bonus = [];
    foreach ($mine as $r) foreach ($kinds[$regs[$r][1]][2] as [$k, $v, $u, $label]) {
        $bonus[$label] = [($bonus[$label][0] ?? 0) + $v * max(0.0, (float) sf_terr_setting('terrBonusMult', 1)), $u];
    }
    /* hex layout (pointy top) */
    $size = 58; $w = sqrt(3) * $size;
    $pos = static function (int $q, int $r) use ($size, $w): array { return [$w * ($q + $r / 2) + 320, $size * 1.5 * $r + 290]; };
    $hex = static function (float $cx, float $cy, float $s): string {
        $p = [];
        for ($i = 0; $i < 6; $i++) { $a = deg2rad(60 * $i - 30); $p[] = round($cx + $s * cos($a), 1) . ',' . round($cy + $s * sin($a), 1); }
        return implode(' ', $p);
    };
    $data = [];
    foreach ($regs as $id => [$name, $kind, $q, $r]) {
        $s = $state[$id];
        $data[$id] = [
            'name' => $name, 'kind' => $kinds[$kind][1], 'icon' => $kinds[$kind][0],
            'bonus' => implode(' · ', array_map(static fn($b) => '+' . $b[1] . $b[2] . ' ' . $b[3], $kinds[$kind][2])),
            'owner' => $s['owner'] > 0 ? ($names[$s['owner']] ?? 'Guild #' . $s['owner']) : 'Army of Darkness (neutral)',
            'mine' => $s['owner'] === $gid && $gid > 0, 'wall' => $s['wall'], 'maxWall' => sf_terr_max_wall(),
            'shield' => $s['shield_until'] > time() ? sf_ew_left($s['shield_until']) : '',
            'can' => $gid > 0 ? sf_terr_can_target($state, $gid, $id) : 'Join a guild to take part.',
            'attackers' => array_values(array_map(static fn($g) => $names[$g] ?? ('#' . $g), array_keys(array_filter($targets, static fn($t) => $t === $id)))),
            'wallCost' => $s['wall'] < sf_terr_max_wall() ? sf_terr_wall_cost($s['wall'] + 1) : 0,
            'pts' => $kinds[$kind][3],
        ];
    }
    ?>
<?= sf_ew_css() ?>
<style>
.tw-wrap{display:grid;grid-template-columns:minmax(0,1.5fr) minmax(280px,1fr);gap:16px;align-items:start}
@media (max-width:980px){.tw-wrap{grid-template-columns:1fr}}
.tw-map{position:relative;border-radius:16px;overflow:hidden;background:radial-gradient(circle at 50% 48%,#3b1d0e 0,#1a1030 45%,#0b1020 100%);border:1px solid rgba(251,146,60,.35)}
.tw-map svg{display:block;width:100%;height:auto}
.tw-map .hx{cursor:pointer;transition:filter .15s}
.tw-map .hx:hover{filter:brightness(1.35)}
.tw-map .hx.sel polygon.f{stroke:#fde68a;stroke-width:4}
.tw-map text{pointer-events:none;font-family:Inter,system-ui,sans-serif}
.tw-map .tgt{animation:twPulse 1.4s ease-in-out infinite}
@keyframes twPulse{50%{opacity:.35}}
.tw-legend{position:absolute;left:12px;bottom:10px;font-size:11px;color:#cbd5e1;background:rgba(2,6,23,.6);padding:6px 10px;border-radius:8px}
.tw-side{display:flex;flex-direction:column;gap:12px}
.tw-info h3{margin:0 0 2px;font-size:18px;color:#fdba74}
.tw-info .k{font-size:12px;color:var(--s400);text-transform:uppercase;letter-spacing:.05em}
.tw-info dl{display:grid;grid-template-columns:auto 1fr;gap:4px 10px;margin:10px 0;font-size:13px}
.tw-info dt{color:var(--s400)}.tw-info dd{margin:0;color:var(--s200)}
.tw-walls{letter-spacing:2px;color:#f59e0b}
.tw-why{font-size:12px;color:#fca5a5}
.tw-bon{display:flex;flex-wrap:wrap;gap:6px}
.tw-bon span{padding:4px 10px;border-radius:9999px;font-size:12px;background:rgba(16,185,129,.15);border:1px solid rgba(16,185,129,.35);color:#a7f3d0}
.tw-log{display:flex;flex-direction:column;gap:6px;max-height:340px;overflow:auto}
.tw-log div{font-size:12px;color:var(--s400);padding:6px 10px;border-radius:8px;background:rgba(15,23,42,.5)}
.tw-log b{color:var(--s200)}
.tw-how ol{margin:0;padding-left:20px;font-size:13px;color:var(--s300);line-height:1.7}
</style>
<?php if ($msg !== null): ?><div class="msg <?= e($msg['type']) ?>" role="status"><?= e($msg['text']) ?></div><?php endif; ?>
  <div class="ew-head">
    <h2>Territory War — Ashkar</h2>
    <div class="ew-sub">Nineteen regions of the Shattered Realm, fought over with real guild wars. Every region gives its bonus to all members of the guild that holds it.
      Season <?= (int) $season['id'] ?> ends in <b><?= e(sf_ew_left((int) $season['ends'])) ?></b>.</div>
    <div class="ew-kpis">
      <div class="ew-kpi"><span>Your guild</span><b><?= $gid > 0 ? e($names[$gid] ?? '—') : '—' ?></b></div>
      <div class="ew-kpi"><span>Regions held</span><b><?= count($mine) ?> / <?= (int) sf_terr_setting('terrMaxRegions', 6) ?></b></div>
      <div class="ew-kpi"><span>Current target</span><b><?= $myTarget ? e($regs[$myTarget][0]) : 'none' ?></b></div>
      <div class="ew-kpi"><span>Guild treasury</span><b><?= e(sf_ew_short($treasury)) ?></b></div>
    </div>
  </div>
<?php if (!sf_terr_enabled()): ?><div class="empty">Territory War is closed right now.</div><?php else: ?>
  <?php if ($bonus): ?>
  <div class="ew-box"><h3>🏰 Your guild's bonuses (active in the game)</h3><div class="tw-bon">
    <?php foreach ($bonus as $label => [$v, $u]): ?><span>+<?= e(rtrim(rtrim(number_format($v, 1), '0'), '.')) ?><?= e($u) ?> <?= e($label) ?></span><?php endforeach; ?>
  </div></div>
  <?php endif; ?>

  <div class="tw-wrap">
    <div class="tw-map">
      <svg viewBox="0 0 640 590" role="img" aria-label="Map of Ashkar">
        <defs><filter id="twGlow"><feGaussianBlur stdDeviation="4" result="b"/><feMerge><feMergeNode in="b"/><feMergeNode in="SourceGraphic"/></feMerge></filter></defs>
        <?php foreach ($regs as $id => [$name, $kind, $q, $r]):
            [$cx, $cy] = $pos($q, $r);
            $s = $state[$id];
            $fill = sf_terr_color($s['owner']);
            $isMine = $gid > 0 && $s['owner'] === $gid;
            $short = mb_strlen($name) > 15 ? mb_substr(preg_replace('/^The /', '', $name), 0, 14) . '…' : $name; ?>
          <g class="hx" data-id="<?= $id ?>" tabindex="0">
            <polygon class="f" points="<?= $hex($cx, $cy, $size - 3) ?>" fill="<?= e($fill) ?>" fill-opacity="<?= $s['owner'] > 0 ? '.85' : '.55' ?>"
              stroke="<?= $isMine ? '#34d399' : '#0f172a' ?>" stroke-width="<?= $isMine ? 4 : 2 ?>"/>
            <?php if ($id === $myTarget): ?><polygon class="tgt" points="<?= $hex($cx, $cy, $size - 8) ?>" fill="none" stroke="#f87171" stroke-width="3" stroke-dasharray="8 5"/><?php endif; ?>
            <text x="<?= round($cx, 1) ?>" y="<?= round($cy - 14, 1) ?>" text-anchor="middle" font-size="22"><?= $kinds[$kind][0] ?></text>
            <text x="<?= round($cx, 1) ?>" y="<?= round($cy + 9, 1) ?>" text-anchor="middle" font-size="10.5" font-weight="700" fill="#fff"><?= e($short) ?></text>
            <text x="<?= round($cx, 1) ?>" y="<?= round($cy + 23, 1) ?>" text-anchor="middle" font-size="9" fill="#e2e8f0" opacity=".85"><?= e(mb_substr($s['owner'] > 0 ? ($names[$s['owner']] ?? '') : 'neutral', 0, 16)) ?></text>
            <text x="<?= round($cx, 1) ?>" y="<?= round($cy + 37, 1) ?>" text-anchor="middle" font-size="9" fill="#fbbf24"><?= str_repeat('▮', max(0, $s['wall'])) ?><?= $s['shield_until'] > time() ? ' 🛡' : '' ?></text>
          </g>
        <?php endforeach; ?>
      </svg>
      <div class="tw-legend">▮ wall · 🛡 shield · <span style="color:#34d399">green edge</span> = yours · <span style="color:#f87171">dashed</span> = your target</div>
    </div>

    <div class="tw-side">
      <div class="ew-box tw-info" id="twInfo">
        <div class="k">Region</div><h3 id="twName">Click a region</h3>
        <div id="twBody" class="ew-muted">Click any region on the map to see its owner, walls and bonus<?= $leader ? ', and to set it as your guild\'s target' : '' ?>.</div>
      </div>
      <div class="ew-box tw-how"><h3>How to fight</h3><ol>
        <li>The guild <b>leader</b> picks a target region here (it must border your land; without land, start on the outer ring).</li>
        <li>In the game, win <b>guild wars</b> against the target's owner. Each win breaks one wall. Neutral regions: win guild <b>raids</b>.</li>
        <li>The last wall falls → the region is yours, with a <?= (int) sf_terr_setting('terrShieldHours', 24) ?>h shield. Every member gets its bonus.</li>
        <li>Leaders raise walls with gold from the Guild Camp treasury.</li>
        <li>The Throne opens to a guild holding <?= (int) sf_terr_setting('terrThroneNeeds', 3) ?> inner regions.</li>
      </ol></div>
    </div>
  </div>

  <div class="ew-grid" style="grid-template-columns:repeat(auto-fit,minmax(320px,1fr));margin-top:16px">
    <div class="ew-box"><h3>🏆 Season <?= (int) $season['id'] ?> ranking</h3>
      <?php if (!$rank): ?><div class="ew-muted">No guild holds land yet. The realm waits for its first conqueror.</div><?php else: ?>
      <table class="ew-tbl"><thead><tr><th>#</th><th>Guild</th><th class="n">Points</th><th class="n">Captures</th><th class="n">Regions</th></tr></thead><tbody>
        <?php foreach ($rank as $i => $g): ?>
          <tr<?= (int) $g['guild'] === $gid ? ' style="background:rgba(88,28,135,.25)"' : '' ?>><td><?= $i + 1 ?></td><td><span style="display:inline-block;width:10px;height:10px;border-radius:3px;background:<?= e(sf_terr_color((int) $g['guild'])) ?>;margin-right:6px"></span><?= e($g['name'] ?? ('#' . $g['guild'])) ?></td>
            <td class="n"><?= number_format((float) $g['points']) ?></td><td class="n"><?= (int) $g['captures'] ?></td><td class="n"><?= count(sf_terr_guild_regions($state, (int) $g['guild'])) ?></td></tr>
        <?php endforeach; ?>
      </tbody></table>
      <?php endif; ?>
      <p class="ew-muted" style="margin-top:8px">Points = hours held × region value (Throne 5, inner 2, outer 1–2). Season prizes: #1 <?= (int) sf_terr_setting('terrPrize1Dragon', 3) ?> Dragon + <?= (int) sf_terr_setting('terrPrize1War', 40) ?> War Chests per member, #2 <?= (int) sf_terr_setting('terrPrize2Dragon', 1) ?> + <?= (int) sf_terr_setting('terrPrize2War', 25) ?>, #3 <?= (int) sf_terr_setting('terrPrize3War', 15) ?> War Chests, every other guild with land <?= (int) sf_terr_setting('terrPrizeJoinWar', 5) ?>.</p>
    </div>
    <div class="ew-box"><h3>📜 War log</h3><div class="tw-log">
      <?php $log = sf_terr_recent($db, 25); $ln = sf_terr_guild_names($db, array_merge(array_column($log, 'guild'), array_column($log, 'other')));
      if (!$log): ?><div>Quiet… for now.</div><?php endif;
      foreach ($log as $l): $rn = $regs[(int) $l['region']][0] ?? '?'; $g = $ln[(int) $l['guild']] ?? 'A guild'; $o = (int) $l['other'] > 0 ? ($ln[(int) $l['other']] ?? 'a guild') : 'the Army of Darkness'; ?>
        <div><?php if ($l['kind'] === 'capture'): ?>🏴 <b><?= e($g) ?></b> captured <b><?= e($rn) ?></b> from <?= e($o) ?>
          <?php elseif ($l['kind'] === 'siege'): ?>💥 <b><?= e($g) ?></b> broke a wall of <b><?= e($rn) ?></b> (<?= (int) $l['wall'] ?> left)
          <?php elseif ($l['kind'] === 'wall'): ?>🧱 <b><?= e($g) ?></b> raised the wall of <b><?= e($rn) ?></b> to <?= (int) $l['wall'] ?>
          <?php elseif ($l['kind'] === 'admin'): ?>🛠 <b><?= e($rn) ?></b> was changed by the team
          <?php else: ?><?= e($l['kind']) ?> · <?= e($rn) ?><?php endif; ?>
          <span class="ew-muted"> · <?= e(date('M j H:i', (int) $l['created'])) ?></span></div>
      <?php endforeach; ?>
    </div></div>
  </div>

<script>
(function(){
  var D = <?= json_encode($data, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
  var LEADER = <?= $leader ? 'true' : 'false' ?>, TOK = <?= json_encode($tok) ?>, MYT = <?= (int) $myTarget ?>;
  var nm = document.getElementById('twName'), body = document.getElementById('twBody');
  function esc(s){ return String(s).replace(/[&<>"']/g, function(c){ return {'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]; }); }
  function form(act, id, label, confirmText, cls){
    return '<form method="post" style="margin-top:8px"' + (confirmText ? ' onsubmit="return confirm(\'' + esc(confirmText).replace(/'/g, "\\'") + '\')"' : '') + '>'
      + '<input type="hidden" name="tok" value="' + esc(TOK) + '"><input type="hidden" name="region" value="' + id + '">'
      + '<button type="submit" ' + (cls ? 'class="' + cls + '" ' : '') + 'name="tw_act" value="' + act + '">' + esc(label) + '</button></form>';
  }
  function show(id){
    var r = D[id]; if (!r) return;
    document.querySelectorAll('.hx').forEach(function(g){ g.classList.toggle('sel', g.dataset.id == id); });
    nm.textContent = r.icon + ' ' + r.name;
    var walls = ''; for (var i = 0; i < r.maxWall; i++) walls += i < r.wall ? '▮' : '▯';
    var h = '<div class="k">' + esc(r.kind) + ' · ' + r.pts + ' pts/h</div><dl>'
      + '<dt>Owner</dt><dd>' + esc(r.owner) + (r.mine ? ' <span class="ew-pill ok">yours</span>' : '') + '</dd>'
      + '<dt>Bonus</dt><dd>' + esc(r.bonus) + '</dd>'
      + '<dt>Walls</dt><dd class="tw-walls">' + walls + ' <span class="ew-muted">(' + r.wall + ' wins to take)</span></dd>'
      + (r.shield ? '<dt>Shield</dt><dd>🛡 ' + esc(r.shield) + ' left</dd>' : '')
      + (r.attackers.length ? '<dt>Targeted by</dt><dd>' + esc(r.attackers.join(', ')) + '</dd>' : '')
      + '</dl>';
    if (LEADER) {
      if (r.mine) {
        if (r.wallCost > 0) h += form('wall', id, 'Raise wall (' + r.wallCost.toLocaleString() + ' treasury gold)', 'Spend ' + r.wallCost.toLocaleString() + ' gold from the guild treasury?');
        else h += '<div class="ew-muted">The wall is at its highest level.</div>';
      } else if (r.can === '') {
        h += id == MYT ? '<div class="ew-pill bad">Your current target</div>' + form('clear', id, 'Clear target', '', 'ghost')
                       : form('target', id, '🎯 Set as our target', 'Make ' + r.name + ' your guild\'s target?');
      } else h += '<div class="tw-why">' + esc(r.can) + '</div>';
    } else if (!r.mine && r.can !== '') {
      h += '<div class="tw-why">' + esc(r.can) + '</div>';
    } else if (!r.mine) {
      h += '<div class="ew-muted">Your guild leader can set this region as the target.</div>';
    }
    body.className = ''; body.innerHTML = h;
  }
  document.querySelectorAll('.hx').forEach(function(g){
    g.addEventListener('click', function(){ show(g.dataset.id); });
    g.addEventListener('keydown', function(e){ if (e.key === 'Enter' || e.key === ' ') { e.preventDefault(); show(g.dataset.id); } });
  });
  show(MYT || <?= (int) ($mine[0] ?? 1) ?>);
  try { if (history.replaceState && document.querySelector('.msg')) history.replaceState(null, '', location.href); } catch (e) {}
})();
</script>
<?php endif;
}
}
