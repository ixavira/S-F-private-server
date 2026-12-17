<?php
/**
 * menu/sections/admin/territory.php — TERRITORY WAR admin (2026-12)
 *
 * Change the owner or wall of a region, end the season now (prizes + reset),
 * clear all targets. Engine: sf/territory.php. Numbers: Game Settings → Territory War.
 * ⚠️ CSRF and $adminPost come from the admin shell.
 */

declare(strict_types=1);

require_once dirname(__DIR__, 3) . '/sf/territory.php';

/** @var PDO $db @var array $player @var string $csrf @var bool $adminPost
 *  @var string $adminMsg @var string $adminErr */

sf_terr_schema($db);
$season = sf_terr_season($db);
$regs = sf_terr_regions();

if ($adminPost) {
    $act = (string) ($_POST['act'] ?? '');
    try {
        if ($act === 'set_region') {
            $r = (int) ($_POST['region'] ?? 0);
            $who = trim((string) ($_POST['owner'] ?? ''));
            $wall = max(1, min(sf_terr_max_wall(), (int) ($_POST['wall'] ?? 1)));
            if (!isset($regs[$r])) throw new RuntimeException('Unknown region.');
            $gid = 0;
            if ($who !== '' && $who !== '0') {
                $q = ctype_digit($who) ? $db->prepare('SELECT ID FROM guilds WHERE ID = :v') : $db->prepare('SELECT ID FROM guilds WHERE name = :v');
                $q->execute([':v' => ctype_digit($who) ? (int) $who : $who]);
                $gid = (int) $q->fetchColumn();
                if ($gid <= 0) throw new RuntimeException('No guild “' . $who . '”.');
            }
            $db->beginTransaction();
            sf_terr_tick($db, (int) $season['id']);
            $db->prepare('UPDATE sf_terr_state SET owner = :g, wall = :w, captured_at = :t, shield_until = 0 WHERE region = :r')
               ->execute([':g' => $gid, ':w' => $wall, ':t' => $gid ? time() : 0, ':r' => $r]);
            sf_terr_log($db, (int) $season['id'], $r, 'admin', $gid, 0, $wall, 'Set by admin');
            $db->commit();
            sf_admin_audit($db, $player, 'territory.set_region', $r, ['owner' => $gid, 'wall' => $wall]);
            $adminMsg = $regs[$r][0] . ' updated.';
        } elseif ($act === 'end_season') {
            $res = sf_terr_maybe_end_season($db, true);
            sf_admin_audit($db, $player, 'territory.end_season', (int) $season['id'], ['results' => $res]);
            $adminMsg = 'Season ' . (int) $season['id'] . ' ended. Prizes were given to ' . count((array) $res) . ' guild(s); the map was reset.';
            $season = sf_terr_season($db);
        } elseif ($act === 'clear_targets') {
            $db->exec('DELETE FROM sf_terr_targets');
            sf_admin_audit($db, $player, 'territory.clear_targets', 0, []);
            $adminMsg = 'All targets cleared.';
        }
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        $adminErr = $e->getMessage();
    }
}

$e = static fn($v): string => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
$state = sf_terr_state($db);
$targets = sf_terr_targets($db);
$names = sf_terr_guild_names($db, array_merge(array_column($state, 'owner'), array_keys($targets)));
$kinds = sf_terr_kinds();
?>
<h2 style="text-align:left">Territory War</h2>
<p class="hint">Season <?= (int) $season['id'] ?> ends <?= $e(date('Y-m-d H:i', (int) $season['ends'])) ?>. Numbers (walls, shield, prizes, bonus strength):
  <a href="?s=admin&amp;p=gamesettings">Game Settings → Territory War</a>. Players see the map in Menu → Territory War.</p>
<?php if ($adminMsg !== ''): ?><div class="msg ok"><?= $e($adminMsg) ?></div><?php endif; ?>
<?php if ($adminErr !== ''): ?><div class="msg err"><?= $e($adminErr) ?></div><?php endif; ?>

<div class="panel">
  <h2 style="text-align:left">Regions</h2>
  <div class="adm-scroll"><table class="adm-tbl"><thead><tr><th>#</th><th>Region</th><th>Kind</th><th>Owner</th><th>Wall</th><th>Shield</th><th>Targeted by</th><th>Change</th></tr></thead><tbody>
  <?php foreach ($regs as $id => [$name, $kind]): $s = $state[$id];
      $by = array_keys(array_filter($targets, static fn($t) => $t === $id)); ?>
    <tr><td><?= $id ?></td><td><?= $e($kinds[$kind][0] . ' ' . $name) ?></td><td><?= $e($kinds[$kind][1]) ?></td>
      <td><?= $s['owner'] ? $e($names[$s['owner']] ?? '#' . $s['owner']) : '<span class="hint">neutral</span>' ?></td>
      <td><?= (int) $s['wall'] ?></td><td><?= $s['shield_until'] > time() ? $e(date('m-d H:i', $s['shield_until'])) : '—' ?></td>
      <td><?= $e(implode(', ', array_map(static fn($g) => $names[$g] ?? '#' . $g, $by))) ?></td>
      <td><form method="post" style="display:flex;gap:6px;flex-wrap:wrap">
        <input type="hidden" name="t" value="<?= $e($csrf) ?>"><input type="hidden" name="region" value="<?= $id ?>">
        <input type="text" name="owner" placeholder="guild name/ID, 0 = neutral" value="<?= $s['owner'] ? (int) $s['owner'] : 0 ?>" style="width:160px">
        <input type="number" name="wall" value="<?= (int) $s['wall'] ?>" min="1" max="<?= sf_terr_max_wall() ?>" style="width:64px">
        <button type="submit" class="ghost" name="act" value="set_region">Save</button></form></td></tr>
  <?php endforeach; ?>
  </tbody></table></div>
</div>

<div class="panel">
  <h2 style="text-align:left">Season</h2>
  <form method="post" style="display:flex;gap:8px;flex-wrap:wrap"><input type="hidden" name="t" value="<?= $e($csrf) ?>">
    <button type="submit" name="act" value="end_season" onclick="return confirm('End the season now? Prizes are given and the map resets.')">End season now (give prizes, reset map)</button>
    <button type="submit" class="ghost" name="act" value="clear_targets" onclick="return confirm('Clear every guild target?')">Clear all targets</button>
  </form>
  <?php $past = $db->query("SELECT * FROM sf_terr_seasons WHERE status = 'done' ORDER BY id DESC LIMIT 5")->fetchAll(PDO::FETCH_ASSOC);
  foreach ($past as $p): $r = (array) json_decode((string) $p['results'], true); ?>
    <p class="hint">Season <?= (int) $p['id'] ?>: <?= $e(implode(' · ', array_map(static fn($x) => '#' . $x['pos'] . ' ' . ($x['name'] ?? ''), array_slice($r, 0, 3))) ?: 'no winners') ?></p>
  <?php endforeach; ?>
</div>
