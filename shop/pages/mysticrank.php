<?php
/**
 * shop/pages/mysticrank.php — MYSTIC RANKING (2026-12)
 * En yüksek Mystic seviyeleri (ömür boyu Mystic XP'ye göre). Salt okunur.
 */

declare(strict_types=1);

require_once __DIR__ . '/../../sf/godmayhem.php';

if (!function_exists('sf_shop_render')) {
function sf_shop_render(array $player, array $SHOP, ?array $msg): void
{
	global $db;
	if (function_exists('mystic_schema')) mystic_schema($db);
	$rows = mystic_top($db, 50);
	$me   = mystic_state($db, (int) $player['ID']);
	$myRank = null;
	try {
		$q = $db->prepare('SELECT COUNT(*) FROM god_mayhem WHERE mystic_exp > :e');
		$q->execute([':e' => $me['exp']]);
		$myRank = $me['exp'] > 0 ? (int) $q->fetchColumn() + 1 : null;
	} catch (Throwable $e) {}
	?>
<style>
.gf-page .card.mr-me{display:flex;flex-direction:row;flex-wrap:wrap;justify-content:center;gap:48px;padding:20px;text-align:center}
.mr-me div span{display:block;font-size:12px;text-transform:uppercase;letter-spacing:1px;color:var(--ui-text-dim)}
.mr-me div b{display:block;margin-top:4px;font-size:24px;font-weight:800;color:var(--ui-gold);font-variant-numeric:tabular-nums}
.mr-tbl td{text-align:center;font-variant-numeric:tabular-nums}
.mr-tbl td.n{text-align:left;font-weight:600;color:var(--ui-text-strong)}
.mr-tbl tr.me td{background:#2a1f4d}
.mr-tbl .r1{color:#fbbf24;font-weight:800}.mr-tbl .r2{color:#e5e7eb;font-weight:800}.mr-tbl .r3{color:#f59e0b;font-weight:800}
</style>
<div class="card mr-me" style="margin-bottom:18px">
	<div><span>Your rank</span><b><?= $myRank !== null ? '#' . nf($myRank) : '—' ?></b></div>
	<div><span>Your Mystic Level</span><b><?= nf($me['level']) ?></b></div>
	<div><span>Mystic XP</span><b><?= nf($me['exp']) ?></b></div>
</div>
<div class="card" style="padding:0;overflow:hidden">
	<?php if (!$rows): ?>
		<div class="empty">Nobody has Mystic experience yet. It starts after level <?= nf(mystic_conf()['unlock_level']) ?>.</div>
	<?php else: ?>
	<div style="overflow-x:auto"><table class="mr-tbl">
		<tr><th>Rank</th><th style="text-align:left">Player</th><th>Mystic Level</th><th>Mystic XP</th></tr>
		<?php foreach ($rows as $i => $r): $rk = $i + 1; ?>
			<tr class="<?= (int) $r['player_id'] === (int) $player['ID'] ? 'me' : '' ?>">
				<td class="<?= $rk <= 3 ? 'r' . $rk : '' ?>">#<?= $rk ?></td>
				<td class="n"><?= e((string) $r['name']) ?></td>
				<td><?= nf(mystic_level_for_exp((int) $r['mystic_exp'])) ?></td>
				<td><?= nf((int) $r['mystic_exp']) ?></td>
			</tr>
		<?php endforeach; ?>
	</table></div>
	<?php endif; ?>
</div>
	<?php
}
}
