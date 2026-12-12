<?php
/**
 * shop/pages/mystic.php — MYSTIC LEVEL (2026-12, God Mayhem'in yeni yüzü)
 *
 * Motor: sf/mystic.php (puan = Mystic XP) + sf/godmayhem.php (bonus tablosu, gm_mult).
 * Bu sayfa: durum + toplu yükseltme ("sepet") + Reset All Bonuses.
 * Mystic kapalıysa (config `mystic.enabled = false`) eski God Mayhem sayfası açılır.
 */

declare(strict_types=1);

require_once __DIR__ . '/../../sf/godmayhem.php';

if (!mystic_enabled()) {
	require __DIR__ . '/godmayhem.php';
	return;
}

mystic_schema($db);

$pid    = (int) $player['ID'];
$GM     = gm_config();
$MC     = mystic_conf();

/* ─── Güvenli POST akışları ───────────────────────────────────────────── */
$action = (string) ($_POST['action'] ?? '');
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $action !== '') {
	if (!gm_csrf_ok($pid, $action, (string) ($_POST['t'] ?? ''))) {
		$msg = ['type' => 'err', 'text' => 'Your session token expired. Refresh the page and try again.'];
	} elseif ($action === 'mystic_buy') {
		$items = [];
		foreach ((array) ($_POST['buy'] ?? []) as $k => $n) {
			if (is_string($k) && is_scalar($n) && preg_match('/^\d{1,6}$/', (string) $n)) $items[$k] = (int) $n;
		}
		$r = mystic_buy_batch($db, $player, $items);
		if ($r['ok']) {
			$n = count($r['levels']);
			$msg = ['type' => 'ok', 'text' => 'Upgraded ' . $n . ' bonus' . ($n === 1 ? '' : 'es') . ' for ' . nf($r['spent']) . ' point' . ($r['spent'] === 1 ? '' : 's') . '. ' . nf($r['available']) . ' left.'];
		} else {
			$label = isset($GM['upgrades'][$r['bad'] ?? '']) ? $GM['upgrades'][$r['bad']]['label'] : 'That bonus';
			$msg = ['type' => 'err', 'text' => [
				'empty'      => 'Choose at least one upgrade first.',
				'unknown'    => 'Unknown bonus. Nothing was spent.',
				'max'        => $label . ' would go past its maximum. Nothing was spent.',
				'not_enough' => 'Not enough Mystic points for this selection. Nothing was spent.',
			][$r['code']] ?? 'Upgrade failed, please try again. Nothing was spent.'];
		}
	} elseif ($action === 'mystic_reset') {
		$r = mystic_reset($db, $player);
		if ($r['ok']) {
			$player['mush'] = (int) $player['mush'] - $r['cost'];
			$msg = ['type' => 'ok', 'text' => 'All bonuses were reset. ' . nf($r['refund']) . ' points returned for ' . nf($r['cost']) . ' mushrooms.'];
		} else {
			$msg = ['type' => 'err', 'text' => [
				'empty'   => 'You have no upgrades to reset.',
				'no_mush' => 'You need ' . nf($r['cost']) . ' mushrooms to reset.',
			][$r['code']] ?? 'Reset failed, please try again. Nothing was changed.'];
		}
	} else {
		$msg = ['type' => 'err', 'text' => 'Unknown Mystic action.'];
	}
}

/* ─── Görünüm (2026-12 dashboard layout) ─────────────────────────────────
   Üstte seviye + XP çubuğu, altında puan + Reset, sonra her bonus için kart:
   mevcut / azami değer, seviye başı artış, yükseltme sayısı, maliyet ve
   adet girilen "Upgrade" formu (POST mystic_buy, buy[key]=adet). */
if (!function_exists('sf_shop_render')) {
function sf_shop_render(array $player, array $SHOP, ?array $msg): void
{
	global $db;
	$pid  = (int) $player['ID'];
	$GM   = gm_config();
	$MC   = mystic_conf();
	$st   = mystic_state($db, $pid);
	$prog = mystic_progress($st['exp']);
	$earned = $st['level'] * $MC['points_per_level'];
	$avail  = max(0, $earned - $st['spent']);
	$locked = (int) ($player['lvl'] ?? 0) < $MC['unlock_level'];
	$ups    = gm_upgrades($db, $pid);
	$mushNow = (int) ($player['mush'] ?? 0);
	$tokBuy = gm_csrf_token($pid, 'mystic_buy');
	$fmt = static function (float $v, string $unit): string {
		$t = rtrim(rtrim(number_format($v, 1, '.', ','), '0'), '.');
		return $unit === '%' ? $t . '%' : ($v >= 1000 ? nf($v) : $t);
	};
	?>
<style>
/* Sizes from the reference page: section p-6, h3 text-xl, bar h-8 max-w-2xl,
   cards p-4 rounded-xl, icon 96px in a p-2 box, title text-base bold, lines text-sm. */
.ml{display:flex;flex-direction:column}
.ml-top{text-align:center;padding:0 0 24px;display:flex;flex-direction:column;gap:12px;align-items:center}
.ml-top .lv{font-size:20px;line-height:28px;font-weight:600;color:var(--s200)}
.ml-top .lv b{color:var(--amber400);font-weight:700}
.ml-top .xp{font-size:16px;line-height:24px;color:var(--s400);font-variant-numeric:tabular-nums}
.ml-top .ds-bar{width:100%;max-width:672px}
.ml-top .note{font-size:14px;line-height:20px;color:var(--s500)}
.ml-ex{padding-top:24px;border-top:1px solid var(--ui-divider);display:flex;flex-direction:column;gap:24px}
.ml-ex-head{text-align:center;display:flex;flex-direction:column;gap:8px;align-items:center}
.ml-ex .t{font-size:20px;line-height:28px;font-weight:600;color:var(--s200)}
.ml-ex .ap{font-size:16px;line-height:24px;color:var(--s400)}
.ml-ex .ap b{color:var(--amber400)}
.gf-page .ml-ex button.danger img{width:16px;height:16px}
.ml-grid{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:16px}
.ml-card{display:flex;align-items:flex-start;gap:16px;padding:16px;border-radius:12px;background:rgba(30,41,59,.4);border:1px solid var(--ui-border);transition:all .3s}
.ml-card:hover{box-shadow:0 20px 25px -5px rgba(88,28,135,.2)}
.ml-ico{flex-shrink:0;padding:8px;border-radius:8px;background:rgba(15,23,42,.5);border:1px solid var(--ui-border)}
.ml-ico img{display:block;width:96px;height:96px;object-fit:contain;border-radius:4px}
.ml-body{flex:1;min-width:0}
.ml-body h3{margin:0 0 8px;font-size:16px;line-height:24px;font-weight:700;letter-spacing:0;color:var(--amber400)}
.ml-lines{margin-bottom:12px;font-size:14px;line-height:1.625;color:var(--s400)}
.ml-lines span{display:block}
.ml-lines b{color:var(--s200)}
.ml-max{font-size:14px;line-height:20px;font-weight:600;color:var(--emerald400)}
.ml-form{display:flex;gap:8px;align-items:stretch}
.gf-page .ml-form input{flex:1;min-width:0}
.gf-page .ml-form button{width:auto}
.ml-locked{max-width:672px;padding:12px 16px;border-radius:12px;background:rgba(30,41,59,.4);border:1px solid var(--ui-border);font-size:14px;color:var(--s400)}
@media(max-width:1023px){.ml-grid{grid-template-columns:1fr}}
@media(max-width:639px){.ml-card{flex-direction:column}}
</style>

<div class="ml">
	<?php if ($msg !== null): ?><div class="msg <?= e($msg['type']) ?>" role="status"><?= e($msg['text']) ?></div><?php endif; ?>

	<section class="ml-top">
		<div class="lv">Current Mystic Level: <b><?= nf($st['level']) ?></b></div>
		<div class="xp"><?= nf($prog['into']) ?>/<?= nf($prog['need']) ?> XP (<?= (int) $prog['pct'] ?>%)</div>
		<div class="ds-bar" role="img" aria-label="<?= (int) $prog['pct'] ?>% to the next Mystic Level"><span style="width:<?= (int) $prog['pct'] ?>%"></span></div>
		<div class="note">Gaining experience to mystic level, unlocks after reaching level <?= nf($MC['unlock_level']) ?></div>
	</section>

	<section class="ml-ex">
		<div class="ml-ex-head">
		<div class="t">Exchange Points for Bonuses</div>
		<div class="ap">Available Points: <b><?= nf($avail) ?></b></div>
		<form method="post" onsubmit="return confirm('Reset all bonuses for <?= nf($MC['reset_cost_mush']) ?> mushrooms? You get <?= nf($st['spent']) ?> points back.');">
			<input type="hidden" name="action" value="mystic_reset">
			<input type="hidden" name="t" value="<?= e(gm_csrf_token($pid, 'mystic_reset')) ?>">
			<button type="submit" class="danger" <?= $st['spent'] > 0 && $mushNow >= $MC['reset_cost_mush'] ? '' : 'disabled' ?>>Reset All Bonuses (<?= nf($MC['reset_cost_mush']) ?> <img src="img/mush.png" alt="mushrooms">)</button>
		</form>
		<?php if ($locked): ?><div class="ml-locked">You are level <?= nf((int) $player['lvl']) ?>. Mystic experience starts after level <?= nf($MC['unlock_level']) ?>.</div><?php endif; ?>
		</div>

	<div class="ml-grid">
	<?php foreach ($GM['upgrades'] as $key => $u):
		$level = (int) ($ups[$key] ?? 0);
		$maxL  = gm_max_level($u);
		$left  = max(0, $maxL - $level);
		$unit  = (string) $u['unit'];
		$cur   = min((float) $u['max'], $level * (float) $u['per_level']);
		$cost  = (int) $u['cost'];
		$canN  = $cost > 0 ? min($left, intdiv($avail, $cost)) : $left; ?>
		<div class="ml-card">
			<div class="ml-ico"><img src="img/<?= e((string) ($u['icon'] ?? 'mystic/mysticb_22.png')) ?>" alt="" loading="lazy"></div>
			<div class="ml-body">
				<h3><?= e((string) ($u['desc'] ?? $u['label'])) ?></h3>
				<div class="ml-lines">
					<span>Current Bonus: <b><?= e($fmt($cur, $unit)) ?></b> / <?= e($fmt((float) $u['max'], $unit)) ?></span>
					<span>Each Upgrade Adds: <b><?= e($fmt((float) $u['per_level'], $unit)) ?></b></span>
					<span>Upgrades: <b><?= nf($level) ?></b></span>
					<span>Cost per Upgrade: <b><?= nf($cost) ?> point<?= $cost === 1 ? '' : 's' ?></b></span>
				</div>
				<?php if ($left === 0): ?>
					<div class="ml-max">The maximum bonus value has been reached.</div>
				<?php else: ?>
					<form method="post" class="ml-form">
						<input type="hidden" name="action" value="mystic_buy">
						<input type="hidden" name="t" value="<?= e($tokBuy) ?>">
						<input type="number" name="buy[<?= e($key) ?>]" value="1" min="1" max="<?= (int) min($left, $MC['max_batch_levels']) ?>" inputmode="numeric" aria-label="Number of upgrades for <?= e((string) $u['label']) ?>">
						<button type="submit" <?= $canN > 0 ? '' : 'disabled' ?>>Upgrade</button>
					</form>
				<?php endif; ?>
			</div>
		</div>
	<?php endforeach; ?>
	</div>
	</section>
</div>
	<?php
}
}

/** "1.5B" biçimi (sayfa içi; menü yardımcısı shop bağlamında yüklü değil). */
if (!function_exists('menu_like_short')) {
function menu_like_short(int $n): string
{
	foreach ([[1e12, 'T'], [1e9, 'B'], [1e6, 'M'], [1e3, 'K']] as [$d, $s]) {
		if ($n >= $d) return rtrim(rtrim(number_format(floor($n / $d * 10) / 10, 1, '.', ''), '0'), '.') . $s;
	}
	return (string) $n;
}
}
