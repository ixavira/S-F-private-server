<?php
/**
 * shop/pages/forge.php — THE FORGE (crafting, 2026-12)
 * Engine: sf/crafting.php. POST runs inside the shop's per-player lock.
 */

declare(strict_types=1);

if (!isset($index) || !$index) exit;

require_once __DIR__ . '/../../sf/crafting.php';

/** @var PDO $db @var array $player */

sf_craft_schema($db);
$GLOBALS['__forge_result'] = null;

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' && isset($_POST['fg_act'])) {
    $act = (string) $_POST['fg_act'];
    $err = ''; $ok = '';
    try {
        if (!sf_ew_csrf_ok('forge')) $err = 'The page was out of date. Please try again.';
        elseif ($act === 'dismantle') {
            [$err, $y] = sf_craft_dismantle($db, $player, (int) ($_POST['iid'] ?? 0));
            if ($err === '') { $d = sf_craft_mats_def(); $ok = 'Dismantled. You got ' . implode(', ', array_map(static fn($m, $q) => $q . ' ' . $d[$m][0], array_keys($y), $y)) . '.'; }
        } elseif ($act === 'forge' || $act === 'dragon') {
            [$err, $r] = $act === 'forge' ? sf_craft_forge($db, $player, (int) ($_POST['type'] ?? 0)) : sf_craft_dragon($db, $player, (int) ($_POST['type'] ?? 0));
            if ($err === '') { $GLOBALS['__forge_result'] = $r; $ok = 'Forged: ' . $r['view']['name'] . ($r['where'] === 'storage' ? ' (backpack full — it is in Storage).' : '.'); }
        } elseif ($act === 'fuse') {
            [$err, $r] = sf_craft_fuse($db, $player, (array) ($_POST['ids'] ?? []));
            if ($err === '') { $GLOBALS['__forge_result'] = $r; $ok = 'Fusion complete: ' . $r['view']['name'] . '!'; }
        } elseif ($act === 'reforge') {
            [$err, $r] = sf_craft_reforge($db, $player, (int) ($_POST['iid'] ?? 0));
            if ($err === '') { $GLOBALS['__forge_result'] = $r; $ok = 'Reforged ' . $r['view']['name'] . '.'; }
        } elseif ($act === 'transmute') {
            $err = sf_craft_transmute($db, (int) $player['ID'], (string) ($_POST['from'] ?? ''), (int) ($_POST['times'] ?? 1));
            if ($err === '') $ok = 'Transmuted.';
        } elseif ($act === 'collect_all') {
            [, , $moved, $left] = sf_ew_collect_all($db, (int) $player['ID']);
            $ok = $moved . ' item(s) moved to your backpack' . ($left ? ", $left still in Storage." : '.');
        }
    } catch (Throwable $e) {
        error_log('forge: ' . $e->getMessage());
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
    $tok = sf_ew_csrf('forge');
    $hid = '<input type="hidden" name="tok" value="' . e($tok) . '">';
    $mats = sf_craft_mats($db, $pid);
    $def = sf_craft_mats_def();
    $bag = sf_craft_bag($db, $pid);
    $rec = sf_craft_recipes();
    $unit = sf_craft_unit((int) $player['lvl']);
    $types = sf_ew_type_names();
    $class = (int) $player['class'];
    $rarC = ['normal' => '#94a3b8', 'epic' => '#c084fc', 'legendary' => '#fb923c', 'set' => '#f43f5e'];
    $res = $GLOBALS['__forge_result'];
    $cost = static function (string $k) use ($rec, $def, $unit): string {
        [, $m, $u] = $rec[$k]; $p = [];
        foreach ($m as $mat => $q) if ($q > 0) $p[] = $q . ' ' . $def[$mat][1];
        if ($u > 0) $p[] = sf_ew_short($u * $unit) . ' gold';
        return implode(' + ', $p);
    };
    $epics = [];
    foreach ($bag as $b) if ($b['view']['rarity'] === 'epic') $epics[$b['view']['type']][] = $b;
    $setDefs = sf_sets_defs(); $setKey = (string) array_key_first($setDefs);
    ?>
<?= sf_ew_css() ?>
<style>
.fg-mats{display:flex;flex-wrap:wrap;justify-content:center;gap:10px;margin:6px 0 16px}
.fg-mat{min-width:150px;padding:10px 16px;border-radius:12px;text-align:center;background:rgba(15,23,42,.55);border:1px solid color-mix(in srgb,var(--mc) 50%,transparent)}
.fg-mat span{display:block;font-size:11px;text-transform:uppercase;letter-spacing:.05em;color:var(--mc)}
.fg-mat b{font-size:22px;color:var(--s100);font-variant-numeric:tabular-nums}
.fg-result{margin-bottom:16px;padding:18px;border-radius:16px;text-align:center;background:radial-gradient(circle at 50% 0,rgba(249,115,22,.3),rgba(15,23,42,.92) 65%);border:1px solid rgba(249,115,22,.5)}
.fg-result img{width:110px;height:110px;object-fit:contain;filter:drop-shadow(0 0 18px rgba(249,115,22,.7));animation:fgIn .7s cubic-bezier(.2,.9,.3,1.3)}
@keyframes fgIn{from{transform:scale(.2) rotate(-20deg);opacity:0}to{transform:none;opacity:1}}
.fg-result h3{margin:6px 0 4px;color:#fdba74}
.fg-result ul{list-style:none;margin:0;padding:0;font-size:13px;color:var(--s300)}
.fg-bag{display:grid;grid-template-columns:repeat(auto-fill,minmax(210px,1fr));gap:10px}
.fg-it{--rc:#94a3b8;display:flex;flex-direction:column;gap:6px;padding:10px;border-radius:12px;background:rgba(15,23,42,.6);border:1px solid color-mix(in srgb,var(--rc) 45%,transparent)}
.fg-it .ew-item img{width:46px;height:46px}
.fg-it form{display:flex;gap:6px;margin:0}
.fg-it form button{flex:1}
.fg-fuse label{display:flex;align-items:center;gap:8px;padding:6px 8px;border-radius:8px;background:rgba(15,23,42,.5);font-size:13px;color:var(--s200);cursor:pointer}
.fg-fuse label img{width:34px;height:34px;object-fit:contain}
.fg-fuse .grp{margin-bottom:12px}
.fg-fuse .grp h4{margin:0 0 6px;font-size:13px;color:#c084fc}
</style>
<?php if ($msg !== null): ?><div class="msg <?= e($msg['type']) ?>" role="status"><?= e($msg['text']) ?></div><?php endif; ?>
<?= sf_ew_inbox_bar($db, $pid, $tok, 'fg_act') ?>
  <div class="ew-head"><h2>⚒️ The Forge</h2>
    <div class="ew-sub">Break old gear into essences, forge new epics, fuse three epics into a legendary, reforge attributes — and in the Dragon Forge, craft the Infernal Dragon set.</div></div>
  <div class="fg-mats"><?php foreach ($def as $k => [$n, $ico, $c]): ?><div class="fg-mat" style="--mc:<?= e($c) ?>"><span><?= e($ico . ' ' . $n) ?></span><b><?= number_format($mats[$k]) ?></b></div><?php endforeach; ?></div>
<?php if (!sf_craft_enabled()): ?><div class="empty">The Forge is closed right now.</div><?php else: ?>

  <?php if ($res): $v = $res['view']; ?>
  <div class="fg-result"><?php if ($v['img']): ?><img src="..<?= e($v['img']) ?>" alt=""><?php endif; ?>
    <h3 style="color:<?= e($rarC[$v['rarity']] ?? '#fdba74') ?>"><?= e($v['name']) ?></h3>
    <ul><?php foreach ($v['lines'] as $ln): ?><li><?= e($ln) ?></li><?php endforeach; ?></ul>
    <?php if (!empty($res['old'])): ?><p class="ew-muted" style="margin-top:8px">Before: <?= e(implode(' · ', $res['old']['lines'])) ?></p><?php endif; ?>
  </div>
  <?php endif; ?>

  <div class="ew-grid" style="grid-template-columns:repeat(auto-fit,minmax(280px,1fr))">
    <div class="ew-card"><h4>🔨 <?= e($rec['forge'][0]) ?></h4><p>An epic item of the type you choose, for your class, at your level.</p>
      <p class="ew-muted">Cost: <?= e($cost('forge')) ?></p>
      <form method="post"><?= $hid ?><select name="type"><?php foreach ($types as $k => $n) if ($k <= 10 && ($k !== 2 || $class === 1)): ?><option value="<?= $k ?>"><?= e($n) ?></option><?php endif; ?></select>
        <button type="submit" name="fg_act" value="forge">Forge</button></form></div>
    <div class="ew-card" style="border-color:rgba(244,63,94,.45)"><h4>🐉 <?= e($rec['dragon'][0]) ?></h4><p>Craft a piece of the <b>Infernal Dragon</b> set (warrior pieces + talisman).</p>
      <p class="ew-muted">Cost: <?= e($cost('dragon')) ?></p>
      <form method="post" onsubmit="return confirm('Forge this set piece?')"><?= $hid ?><select name="type"><?php foreach ($setDefs[$setKey]['pieces'] as $t => $_): ?><option value="<?= $t ?>"><?= e($types[$t]) ?></option><?php endforeach; ?></select>
        <button type="submit" name="fg_act" value="dragon">Forge set piece</button></form></div>
    <div class="ew-card"><h4>⚗️ Transmute</h4><p>Trade materials up the ladder.</p>
      <?php foreach (sf_craft_transmutes() as $from => [$to, $n]): ?>
        <form method="post" class="ew-row"><?= $hid ?><input type="hidden" name="from" value="<?= e($from) ?>">
          <input type="number" name="times" value="1" min="1" max="1000" title="How many times" style="max-width:80px">
          <button type="submit" class="ghost" name="fg_act" value="transmute"><?= $n ?> <?= e($def[$from][1]) ?> → 1 <?= e($def[$to][1]) ?></button></form>
      <?php endforeach; ?></div>
  </div>

  <div class="ew-box fg-fuse" style="margin-top:16px"><h3>✨ <?= e($rec['fuse'][0]) ?></h3>
    <p class="ew-muted" style="margin:0 0 10px">Pick three epic items of the same type from your backpack. They are destroyed and a legendary of that type is born. Cost: <?= e($cost('fuse')) ?></p>
    <?php $ready = array_filter($epics, static fn($g) => count($g) >= 3);
    if (!$ready): ?><div class="ew-muted">You need three epic items of the same type in your backpack. You have: <?= $epics ? e(implode(', ', array_map(static fn($t, $g) => count($g) . '× ' . $types[$t], array_keys($epics), $epics))) : 'none' ?>.</div>
    <?php else: ?><form method="post" onsubmit="if (this.querySelectorAll('input[type=checkbox]:checked').length !== 3) { alert('Choose exactly three.'); return false; } return confirm('Fuse these three epics? They will be destroyed.')"><?= $hid ?>
      <?php foreach ($ready as $t => $group): ?><div class="grp"><h4><?= e($types[$t]) ?> (<?= count($group) ?>)</h4><div class="ew-grid" style="grid-template-columns:repeat(auto-fill,minmax(220px,1fr));gap:6px">
        <?php foreach ($group as $b): ?><label><input type="checkbox" name="ids[]" value="<?= (int) $b['row']['ID'] ?>"><?php if ($b['view']['img']): ?><img src="..<?= e($b['view']['img']) ?>" alt=""><?php endif; ?><?= e($b['view']['name']) ?></label><?php endforeach; ?>
      </div></div><?php endforeach; ?>
      <button type="submit" name="fg_act" value="fuse">Fuse the three chosen epics</button></form><?php endif; ?>
  </div>

  <div class="ew-box"><h3>🎒 Your backpack</h3>
    <?php if (!$bag): ?><div class="ew-muted">No equipment in your backpack or fortress chest.</div><?php endif; ?>
    <div class="fg-bag">
      <?php foreach ($bag as $b): $v = $b['view']; $y = sf_craft_yield($v); ?>
        <div class="fg-it" style="--rc:<?= e($rarC[$v['rarity']] ?? '#94a3b8') ?>">
          <div class="ew-item"><?php if ($v['img']): ?><img src="..<?= e($v['img']) ?>" alt=""><?php endif; ?><div><b><?= e($v['name']) ?></b><small><?= e(ucfirst($v['rarity'])) ?> · <?= e($v['type_name']) ?></small></div></div>
          <div class="ew-muted">Dismantle: <?= e(implode(' + ', array_map(static fn($m, $q) => $q . ' ' . $def[$m][1], array_keys($y), $y))) ?><?= $v['rarity'] === 'legendary' ? ' (+chance of 🐉)' : '' ?></div>
          <div style="display:flex;gap:6px">
          <form method="post" style="flex:1" onsubmit="return confirm('Dismantle <?= e(addslashes($v['name'])) ?>? It will be destroyed.')"><?= $hid ?><input type="hidden" name="iid" value="<?= (int) $b['row']['ID'] ?>">
            <button type="submit" class="ghost" name="fg_act" value="dismantle">Dismantle</button></form>
          <?php if (in_array($v['rarity'], ['epic', 'legendary', 'set'], true)): ?>
          <form method="post" style="flex:1" onsubmit="return confirm('Reforge the attributes? Cost: <?= e($cost('reforge')) ?><?= $v['rarity'] !== 'epic' ? ' + 1 legendary essence' : '' ?>')"><?= $hid ?><input type="hidden" name="iid" value="<?= (int) $b['row']['ID'] ?>">
            <button type="submit" class="ghost" name="fg_act" value="reforge">Reforge</button></form><?php endif; ?>
          </div>
        </div>
      <?php endforeach; ?>
    </div>
  </div>

  <div class="ew-box"><h3>📜 Forge log</h3>
    <?php $h = sf_craft_history($db, $pid); if (!$h): ?><div class="ew-muted">Nothing yet.</div><?php else: ?>
    <div style="display:flex;flex-direction:column;gap:4px"><?php foreach ($h as $x): ?><div class="ew-muted"><?= e(date('M j H:i', (int) $x['created'])) ?> — <?= e($x['text']) ?></div><?php endforeach; ?></div><?php endif; ?>
  </div>
<?php endif; ?>
<script>try { if (history.replaceState && document.querySelector('.msg')) history.replaceState(null, '', location.href); } catch (e) {}</script>
<?php
}
}
