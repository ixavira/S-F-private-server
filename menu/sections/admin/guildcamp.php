<?php
/**
 * menu/sections/admin/guildcamp.php — GUILD CAMP admin (2026-12)
 *
 * Find a guild, set building levels, change the treasury, finish a construction.
 * Engine: sf/guild_camp.php. Numbers: Admin → Game Settings → Guild Camp.
 * Every change is written to admin_audit and to the guild's camp activity.
 * ⚠️ CSRF and $adminPost come from the admin shell.
 */

declare(strict_types=1);

require_once dirname(__DIR__, 3) . '/sf/guild_camp.php';

/** @var PDO $db @var array $player @var string $csrf @var bool $adminPost
 *  @var string $adminMsg @var string $adminErr */

sf_camp_schema($db);
$find = trim((string) ($_GET['g'] ?? $_POST['g'] ?? ''));
$guild = null;
if ($find !== '') {
    $q = ctype_digit($find)
        ? $db->prepare('SELECT ID, name FROM guilds WHERE ID = :v LIMIT 1')
        : $db->prepare('SELECT ID, name FROM guilds WHERE name = :v LIMIT 1');
    $q->execute([':v' => ctype_digit($find) ? (int) $find : $find]);
    $guild = $q->fetch(PDO::FETCH_ASSOC) ?: null;
    if (!$guild) $adminErr = 'No guild found for “' . $find . '”.';
}

if ($adminPost && $guild) {
    $gid = (int) $guild['ID'];
    $act = (string) ($_POST['act'] ?? '');
    $max = sf_camp_max_level();
    if ($act === 'set_levels') {
        $changed = [];
        $state = sf_camp_state($db, $gid, true);
        foreach (sf_camp_buildings() as $b => $_) {
            if (!isset($_POST['lvl'][$b])) continue;
            $n = max(0, min($max, (int) $_POST['lvl'][$b]));
            if ($n === (int) $state[$b]['level']) continue;
            $db->prepare('INSERT INTO guild_camp_buildings (guild_id, building, level) VALUES (:g,:b,:l)
                          ON DUPLICATE KEY UPDATE level = :l2, build_until = 0, build_started = 0')
               ->execute([':g' => $gid, ':b' => $b, ':l' => $n, ':l2' => $n]);
            sf_camp_log($db, $gid, (int) $player['ID'], 'Admin', 'admin', '', 0, $b, $n);
            $changed[$b] = [(int) $state[$b]['level'], $n];
        }
        if ($changed) {
            sf_admin_audit($db, $player, 'camp.set_levels', $gid, $changed);
            $adminMsg = count($changed) . ' building level(s) changed.';
        } else {
            $adminMsg = 'Nothing changed.';
        }
    } elseif ($act === 'set_treasury') {
        $tre = sf_camp_treasury($db, $gid);
        $sets = []; $changed = [];
        foreach (sf_camp_resources() as $r => $_) {
            if (!isset($_POST['tre'][$r])) continue;
            $n = max(0, (int) preg_replace('/[^0-9]/', '', (string) $_POST['tre'][$r]));
            if ($n === $tre[$r]) continue;
            $sets[] = "$r = " . $n;
            $changed[$r] = [$tre[$r], $n];
        }
        if ($sets) {
            $db->exec('UPDATE guild_camp_treasury SET ' . implode(', ', $sets) . ' WHERE guild_id = ' . $gid);
            sf_admin_audit($db, $player, 'camp.set_treasury', $gid, $changed);
            $adminMsg = 'Treasury updated.';
        } else {
            $adminMsg = 'Nothing changed.';
        }
    } elseif ($act === 'finish_now') {
        $db->prepare('UPDATE guild_camp_buildings SET build_until = :t WHERE guild_id = :g AND build_until > 0')
           ->execute([':t' => time() - 1, ':g' => $gid]);
        sf_camp_state($db, $gid, true);
        sf_admin_audit($db, $player, 'camp.finish_now', $gid, []);
        $adminMsg = 'Construction finished.';
    }
}

$e = static fn($v): string => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
$rank = sf_camp_ranking($db, 30);
?>
<h2 style="text-align:left">Guild Camp</h2>
<p class="hint">Numbers (costs, build time, bonus per level) are in <a href="?s=admin&amp;p=gamesettings">Game Settings → Guild Camp</a>.</p>
<?php if ($adminMsg !== ''): ?><div class="msg ok"><?= $e($adminMsg) ?></div><?php endif; ?>
<?php if ($adminErr !== ''): ?><div class="msg err"><?= $e($adminErr) ?></div><?php endif; ?>

<div class="panel">
  <form method="get" class="adm-form" style="max-width:520px">
    <input type="hidden" name="s" value="admin"><input type="hidden" name="p" value="guildcamp">
    <?php if (!empty($_GET['sf_world'])): ?><input type="hidden" name="sf_world" value="<?= (int) $_GET['sf_world'] ?>"><?php endif; ?>
    <div><label>Guild name or ID</label><input type="text" name="g" value="<?= $e($find) ?>" required></div>
    <div><button type="submit">Open</button></div>
  </form>
</div>

<?php if ($guild):
    $gid = (int) $guild['ID'];
    $state = sf_camp_state($db, $gid, true);
    $tre = sf_camp_treasury($db, $gid);
    $building = array_filter($state, static fn($s) => $s['build_until'] > 0); ?>
  <div class="panel">
    <h2 style="text-align:left"><?= $e($guild['name']) ?> <span class="hint">(ID <?= $gid ?>, power <?= (int) sf_camp_power($state) ?>)</span></h2>
    <form method="post" class="adm-form">
      <input type="hidden" name="t" value="<?= $e($csrf) ?>"><input type="hidden" name="g" value="<?= $gid ?>">
      <?php foreach (sf_camp_buildings() as $b => [$emo, $name]): ?>
        <div><label><?= $e($name) ?><?= $state[$b]['build_until'] > 0 ? ' (building)' : '' ?></label>
          <input type="number" name="lvl[<?= $e($b) ?>]" value="<?= (int) $state[$b]['level'] ?>" min="0" max="<?= sf_camp_max_level() ?>"></div>
      <?php endforeach; ?>
      <div><button type="submit" name="act" value="set_levels">Save levels</button></div>
    </form>
    <?php if ($building): ?>
      <form method="post" style="margin-top:12px"><input type="hidden" name="t" value="<?= $e($csrf) ?>"><input type="hidden" name="g" value="<?= $gid ?>">
        <button type="submit" class="ghost" name="act" value="finish_now">Finish construction now</button></form>
    <?php endif; ?>
  </div>
  <div class="panel">
    <h2 style="text-align:left">Treasury</h2>
    <form method="post" class="adm-form">
      <input type="hidden" name="t" value="<?= $e($csrf) ?>"><input type="hidden" name="g" value="<?= $gid ?>">
      <?php foreach (sf_camp_resources() as $r => [$label]): ?>
        <div><label><?= $e($label) ?></label><input type="text" inputmode="numeric" name="tre[<?= $e($r) ?>]" value="<?= (int) $tre[$r] ?>"></div>
      <?php endforeach; ?>
      <div><button type="submit" name="act" value="set_treasury" onclick="return confirm('Change this guild\'s treasury?')">Save treasury</button></div>
    </form>
  </div>
<?php endif; ?>

<div class="panel">
  <h2 style="text-align:left">Top camps</h2>
  <?php if (!$rank): ?><div class="empty">No camps yet.</div><?php else: ?>
  <table class="adm-tbl"><thead><tr><th>#</th><th>Guild</th><th>Power</th><th></th></tr></thead><tbody>
    <?php foreach ($rank as $i => $r): ?>
      <tr><td><?= $i + 1 ?></td><td><?= $e($r['name']) ?></td><td><?= (int) $r['power'] ?></td>
        <td><a href="?s=admin&amp;p=guildcamp&amp;g=<?= (int) $r['guild_id'] ?>">Open</a></td></tr>
    <?php endforeach; ?>
  </tbody></table>
  <?php endif; ?>
</div>
