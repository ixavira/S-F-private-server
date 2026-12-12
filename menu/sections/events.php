<?php
/**
 * menu/sections/events.php — Etkinlikler
 * Hellevator başlangıç/bitiş/sonraki + aylık onur sıfırlama geri sayımı (Faz 7 md.2/md.4).
 * Zamanlama TEK KAYNAKTAN gelir: sf/eventcore.php (req.php ile aynı fonksiyonlar).
 */

declare(strict_types=1);

/** @var PDO $db */
$hell  = menu_hellevator_info($db);
$honor = menu_honor_reset_info($db);
$now   = $hell['now'];
?>
<h1>Events</h1>

<h2>Hellevator</h2>
<div class="panel">
	<div class="row">
		<span>Status</span>
		<span>
			<?php if ($hell['state'] === 'acik'): ?>
				<span class="badge b-on">Open</span>
			<?php elseif ($hell['state'] === 'yakinda'): ?>
				<span class="badge b-soon">Soon</span>
			<?php elseif ($hell['state'] === 'odul'): ?>
				<span class="badge b-soon">Reward claim period</span>
			<?php else: ?>
				<span class="badge b-off">Closed</span>
			<?php endif; ?>
		</span>
	</div>
	<div class="row"><span>Start</span><span><?= e(menu_datetime($hell['start'])) ?></span></div>
	<div class="row"><span>End</span><span><?= e(menu_datetime($hell['end'])) ?></span></div>

	<?php /* ÜÇ FAZ: cooldown (açılış bekleniyor) → open → claim (ödül alma). Her fazın geri sayımı. */ ?>
	<?php if ($hell['state'] === 'yakinda'): ?>
		<div class="row"><span>Opens in</span><span><?= e(menu_duration($hell['phase_ends'] - $now)) ?></span></div>
	<?php elseif ($hell['state'] === 'acik'): ?>
		<div class="row"><span>Closes in</span><span><?= e(menu_duration($hell['phase_ends'] - $now)) ?></span></div>
		<div class="row"><span>Reward claim window</span><span><?= (int) $hell['claim_days'] ?> days after closing</span></div>
	<?php elseif ($hell['state'] === 'odul'): ?>
		<div class="row"><span>Reward claim ends in</span><span><?= e(menu_duration($hell['phase_ends'] - $now)) ?></span></div>
		<div class="row"><span>Next Hellevator opens</span><span><?= e(menu_datetime($hell['next_start'])) ?></span></div>
	<?php else: ?>
		<div class="row"><span>Last ended</span><span><?= e(menu_datetime($hell['end'])) ?></span></div>
	<?php endif; ?>

	<?php if ($hell['loop']): ?>
		<div class="row">
			<span>Cycle</span>
			<span>
				<?= (int) $hell['open_days'] ?> days open /
				<?= (int) $hell['claim_days'] ?> days reward claim /
				<?= (int) $hell['cooldown_days'] ?> days cooldown
				(<?= (int) $hell['open_days'] + (int) $hell['claim_days'] + (int) $hell['cooldown_days'] ?> days total)
			</span>
		</div>
	<?php endif; ?>
</div>
<?php if (!$hell['loop'] && $hell['state'] === 'kapali'): ?>
	<p class="hint">The Hellevator is currently closed. The next event date will be announced.</p>
<?php endif; ?>

<h2>Monthly Honor Reset</h2>
<div class="panel">
	<div class="row"><span>Next reset</span><span><?= e(menu_datetime($honor['next'])) ?></span></div>
	<div class="row">
		<span>Time left</span>
		<span><?= e($honor['next'] > $now ? menu_duration($honor['next'] - $now) : '—') ?></span>
	</div>
	<div class="row">
		<span>Last reset</span>
		<span><?= $honor['last'] > 0 ? e(menu_datetime($honor['last'])) : 'not yet performed' ?></span>
	</div>
</div>
<?php /* ⚠️ 2026-08-15: burada SABİT bir "henüz aktif değil (admin paneliyle gelecek)"
	cümlesi duruyordu. Admin paneli geldi, otomatik sıfırlayıcı da yazıldı
	(`sf_maybe_reset_monthly_honor`) — cümle bayatlamıştı ve oyuncuya YANLIŞ bilgi
	veriyordu. Artık metin gerçek ayardan (`honor_auto_reset`) türetiliyor, yani
	bir daha kendiliğinden eskiyemez. */ ?>
<p class="hint">
	<?php if (!empty($honor['auto'])): ?>
		Honor is reset automatically at the start of every month.
	<?php else: ?>
		Automatic monthly reset is currently <b>off</b> — the date above is when it would run.
	<?php endif; ?>
</p>

<?php
/* ⚠️ Bu panel 2026-08-09'a kadar SABİT "No announcements right now." yazıyordu —
   hiçbir veri kaynağına bağlı değildi. Artık admin panelindeki duyurulardan
   besleniyor (`?s=admin&p=announcements`). Overview yalnız ilk 3'ünü gösterir,
   tam liste burada. */
require_once dirname(__DIR__, 2) . '/sf/announcements.php';
$anns  = sf_ann_active($db, 20);
$kinds = sf_ann_kinds();
?>
<h2>Announcements</h2>
<?php if (!$anns): ?>
	<div class="panel">
		<div class="empty">No announcements right now.</div>
	</div>
	<p class="hint">Announcements sent by the administrator will appear here.</p>
<?php else: ?>
	<?php foreach ($anns as $a):
		[$kLabel, $kColor] = $kinds[(string) $a['kind']] ?? ['News', 'rgba(232,196,106,.55)'];
	?>
		<div class="panel" style="border-color:<?= e($kColor) ?>">
			<div style="display:flex;justify-content:space-between;gap:10px;align-items:baseline;margin-bottom:5px">
				<div style="font-size:11px;text-transform:uppercase;letter-spacing:.6px;color:var(--gf-dim)">
					<?= e($kLabel) ?><?= (string) $a['title'] !== '' ? ' · ' : '' ?><?php
					if ((string) $a['title'] !== ''): ?><b style="color:var(--gf-gold-bright);text-transform:none;
						letter-spacing:0;font-size:13px"><?= e((string) $a['title']) ?></b><?php endif; ?>
				</div>
				<div style="font-size:11px;color:var(--gf-dim);white-space:nowrap">
					<?= e(menu_datetime((int) $a['created_at'])) ?>
				</div>
			</div>
			<div style="font-size:13.5px;line-height:1.55"><?= sf_ann_body_html((string) $a['body']) ?></div>
		</div>
	<?php endforeach; ?>
<?php endif; ?>
