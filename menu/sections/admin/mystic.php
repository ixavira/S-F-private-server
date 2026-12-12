<?php
/**
 * menu/sections/admin/mystic.php — MYSTIC LEVEL yönetimi (2026-12)
 *
 * Oyuncu bul · Mystic seviyesini ayarla / ekle · ücretsiz reset · sıralama · son kayıtlar.
 * ⚠️ MANTIK BURADA DEĞİL: sf/mystic.php. Her değişiklik `admin_audit` VE `mystic_log`a yazılır.
 * ⚠️ CSRF ve `$adminPost` kabuktan (menu/sections/admin.php) gelir.
 */

declare(strict_types=1);

require_once dirname(__DIR__, 3) . '/sf/godmayhem.php';

/** @var PDO $db @var array $player @var string $csrf @var bool $adminPost
 *  @var string $adminMsg @var string $adminErr */

mystic_schema($db);
$MC = mystic_conf();
$adminId = (int) ($player['ID'] ?? 0);
$e = static fn($v): string => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');

$find = trim((string) ($_GET['who'] ?? $_POST['who'] ?? ''));
$target = null;
if ($find !== '') {
	$q = ctype_digit($find)
		? $db->prepare('SELECT ID, name, lvl FROM players WHERE ID = :v LIMIT 1')
		: $db->prepare('SELECT ID, name, lvl FROM players WHERE name = :v LIMIT 1');
	$q->execute([':v' => ctype_digit($find) ? (int) $find : $find]);
	$target = $q->fetch(PDO::FETCH_ASSOC) ?: null;
	if (!$target && !$adminPost) $adminErr = 'No player found for “' . $find . '”.';
}

if ($adminPost && $target) {
	$tid = (int) $target['ID'];
	$act = (string) ($_POST['act'] ?? '');
	$st  = mystic_state($db, $tid);
	if ($act === 'set_level' || $act === 'add_levels') {
		$n = (int) ($_POST['n'] ?? 0);
		$newLevel = $act === 'set_level' ? max(0, $n) : max(0, $st['level'] + $n);
		$into = $st['exp'] % $MC['xp_per_level'];
		$newExp = $newLevel * $MC['xp_per_level'] + $into;
		$minLevel = intdiv($st['spent'], max(1, $MC['points_per_level']));
		if ($newLevel * $MC['points_per_level'] < $st['spent']) {
			$adminErr = 'This player has spent ' . number_format($st['spent']) . ' points. Reset their bonuses first, or set at least level ' . number_format($minLevel) . '.';
		} elseif (mystic_admin_set_exp($db, $tid, $newExp, $adminId)) {
			sf_admin_audit($db, $player, 'mystic.' . $act, $tid, ['from' => $st['level'], 'to' => $newLevel]);
			$adminMsg = $target['name'] . ' is now Mystic Level ' . number_format($newLevel) . '.';
		} else {
			$adminErr = 'Could not update Mystic Level.';
		}
	} elseif ($act === 'free_reset') {
		if (mystic_admin_reset($db, $tid, $adminId)) {
			sf_admin_audit($db, $player, 'mystic.free_reset', $tid, ['refund' => $st['spent']]);
			$adminMsg = 'Bonuses of ' . $target['name'] . ' were reset for free (' . number_format($st['spent']) . ' points returned).';
		} else {
			$adminErr = 'Reset failed.';
		}
	}
}

$top = mystic_top($db, 20);
$log = [];
try {
	$log = $db->query('SELECT l.*, p.name FROM mystic_log l LEFT JOIN players p ON p.ID = l.player_id ORDER BY l.id DESC LIMIT 30')->fetchAll(PDO::FETCH_ASSOC);
} catch (Throwable $ex) {}
$tState = $target ? mystic_state($db, (int) $target['ID']) : null;
$tUps   = $target ? gm_upgrades($db, (int) $target['ID']) : [];
?>
<?php if ($adminMsg !== ''): ?><div class="msg ok"><?= $e($adminMsg) ?></div><?php endif; ?>
<?php if ($adminErr !== ''): ?><div class="msg err"><?= $e($adminErr) ?></div><?php endif; ?>

<div class="adm-grid">
	<div class="adm-kpi"><b><?= number_format($MC['unlock_level']) ?></b><span>Unlock level</span></div>
	<div class="adm-kpi"><b><?= $e(number_format($MC['xp_per_level'])) ?></b><span>XP per Mystic level</span></div>
	<div class="adm-kpi"><b><?= (int) $MC['points_per_level'] ?></b><span>Points per level</span></div>
	<div class="adm-kpi"><b><?= number_format($MC['reset_cost_mush']) ?></b><span>Reset cost (mushrooms)</span></div>
</div>
<p class="adm-note">These values live in <code>shop/godmayhem.config.php</code> → <code>mystic</code>.</p>

<div class="gf-panel">
	<h2>Find a player</h2>
	<form method="get" class="adm-form">
		<input type="hidden" name="s" value="admin"><input type="hidden" name="p" value="mystic">
		<div><label>Name or ID</label><input name="who" value="<?= $e($find) ?>" required></div>
		<div><button type="submit">Open</button></div>
	</form>
</div>

<?php if ($target && $tState): ?>
<div class="gf-panel">
	<h2><?= $e($target['name']) ?> · ID <?= (int) $target['ID'] ?> · level <?= number_format((int) $target['lvl']) ?></h2>
	<div class="adm-grid">
		<div class="adm-kpi"><b><?= number_format($tState['level']) ?></b><span>Mystic level</span></div>
		<div class="adm-kpi"><b><?= $e(number_format($tState['exp'])) ?></b><span>Mystic XP</span></div>
		<div class="adm-kpi"><b><?= number_format($tState['level'] * $MC['points_per_level'] - $tState['spent']) ?></b><span>Points available</span></div>
		<div class="adm-kpi"><b><?= number_format($tState['spent']) ?></b><span>Points spent</span></div>
		<div class="adm-kpi"><b><?= number_format($tState['reset_count']) ?></b><span>Resets</span></div>
	</div>
	<form method="post" class="adm-form" style="margin-top:10px">
		<input type="hidden" name="t" value="<?= $e($csrf) ?>"><input type="hidden" name="who" value="<?= (int) $target['ID'] ?>">
		<div><label>Set Mystic level to</label><input type="number" name="n" min="0" value="<?= (int) $tState['level'] ?>"></div>
		<div><button type="submit" name="act" value="set_level">Set level</button></div>
	</form>
	<form method="post" class="adm-form" style="margin-top:10px">
		<input type="hidden" name="t" value="<?= $e($csrf) ?>"><input type="hidden" name="who" value="<?= (int) $target['ID'] ?>">
		<div><label>Add Mystic levels (negative removes)</label><input type="number" name="n" value="10"></div>
		<div><button type="submit" name="act" value="add_levels">Add levels</button></div>
	</form>
	<form method="post" style="margin-top:14px" onsubmit="return confirm('Reset every Mystic bonus of this player for free?');">
		<input type="hidden" name="t" value="<?= $e($csrf) ?>"><input type="hidden" name="who" value="<?= (int) $target['ID'] ?>">
		<button type="submit" name="act" value="free_reset" class="danger">Free reset of all bonuses</button>
	</form>
	<?php if ($tUps): ?>
	<div class="adm-scroll" style="margin-top:14px"><table class="adm-tbl"><tr><th>Bonus</th><th>Level</th><th>Value</th></tr>
		<?php foreach ($tUps as $k => $l): $u = gm_config()['upgrades'][$k] ?? null; if (!$u) continue; ?>
			<tr><td><?= $e($u['label']) ?></td><td><?= (int) $l ?> / <?= gm_max_level($u) ?></td><td><?= $e(min((float) $u['max'], $l * (float) $u['per_level']) . ($u['unit'] === '%' ? '%' : '')) ?></td></tr>
		<?php endforeach; ?>
	</table></div>
	<?php endif; ?>
</div>
<?php endif; ?>

<div class="gf-panel">
	<h2>Top Mystic levels</h2>
	<?php if (!$top): ?><div class="empty">Nobody has Mystic XP yet.</div><?php else: ?>
	<div class="adm-scroll"><table class="adm-tbl"><tr><th>#</th><th>Player</th><th>Mystic level</th><th>Mystic XP</th><th>Spent</th></tr>
		<?php foreach ($top as $i => $r): ?>
			<tr><td><?= $i + 1 ?></td><td><a href="?s=admin&amp;p=mystic&amp;who=<?= (int) $r['player_id'] ?>"><?= $e($r['name']) ?></a></td><td><?= number_format(mystic_level_for_exp((int) $r['mystic_exp'])) ?></td><td><?= $e(number_format((int) $r['mystic_exp'])) ?></td><td><?= number_format((int) $r['spent_points']) ?></td></tr>
		<?php endforeach; ?>
	</table></div>
	<?php endif; ?>
</div>

<div class="gf-panel">
	<h2>Recent activity</h2>
	<?php if (!$log): ?><div class="empty">No Mystic activity yet.</div><?php else: ?>
	<div class="adm-scroll"><table class="adm-tbl"><tr><th>When</th><th>Player</th><th>Action</th><th>Points</th><th>Mushrooms</th><th>Detail</th></tr>
		<?php foreach ($log as $r): ?>
			<tr><td><?= $e(date('d.m.Y H:i', (int) $r['created_at'])) ?></td><td><?= $e($r['name'] ?? ('#' . $r['player_id'])) ?></td><td><?= $e($r['action']) ?></td><td><?= (int) $r['points'] ?></td><td><?= (int) $r['mush'] ?></td><td style="max-width:320px;word-break:break-all"><?= $e($r['detail']) ?></td></tr>
		<?php endforeach; ?>
	</table></div>
	<?php endif; ?>
</div>
