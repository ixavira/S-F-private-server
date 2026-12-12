<?php
/**
 * menu/sections/overview.php — Genel Bakış
 * Eski "Show Panels" panellerinin (res/stats/p1.php, p2.php) yerini alır.
 * Not: O paneller 2–4 saniyede bir AJAX ile yenileniyordu; burada sayfa açılışında
 * tek sorgu yapılıyor → sunucuya sürekli yük binmiyor.
 */

declare(strict_types=1);

/** @var array $player @var array $stats @var PDO $db */
$fight = menu_fight_record($player);
$hell  = menu_hellevator_info($db);

/* ★ DUYURULAR — admin panelinde `?s=admin&p=announcements` sayfasından yazılır.
   Eskiden burada tek satırlık `server_motd` ayarı okunuyordu; başlık/tarih/birden
   fazla duyuru desteklemiyordu. Eski metin kaybolmadı: `sf_ann_ensure_schema()`
   onu ilk çalışmada duyuruya çevirdi (bkz. sf/announcements.php).
   ⚠️ Gövde `sf_ann_body_html()` ile basılır: ÖNCE escape, SONRA satır sonu → `<br>`.
      Metni yazan yetkili de olsa HTML enjeksiyonuna açık bırakmanın gerekçesi yok.
   Burada yalnız SABİTLENMİŞ/EN YENİ üç tanesi var — tamamı Events sayfasında. */
require_once dirname(__DIR__, 2) . '/sf/announcements.php';
$anns  = sf_ann_active($db, 3);
$kinds = sf_ann_kinds();
?>
<h1>Overview</h1>
<?php
/* 2026-12 redesign: the "Server" block moved to the shell sidebar (menu/index.php).
   Character stats: one row of six (3 / 2 columns on smaller screens — never an
   orphan card). Honor gets a progress bar against the player's best. */
$honor    = (int) ($player['honor'] ?? 0);
$maxHonor = (int) ($player['maxhonor'] ?? 0);
$honorPct = $maxHonor > 0 ? (int) max(0, min(100, round($honor / $maxHonor * 100))) : 0;
$hellText = [
	'acik'    => 'Hellevator is open',
	'odul'    => 'Hellevator rewards can be claimed',
	'yakinda' => 'Next Hellevator coming soon',
][$hell['state']] ?? 'No event running right now';
$charCards = [
	['Quests completed', nf((int) ($player['questsdone'] ?? 0)), '', '#60a5fa', null],
	['Fights won', nf($fight['win']), $fight['lose'] === null ? 'losses not tracked' : nf((int) $fight['lose']) . ' losses', '#f87171', null],
	['Honor', nf($honor), $maxHonor > 0 ? $honorPct . '% of your best (' . nf($maxHonor) . ')' : 'best: —', '#fbbf24', $maxHonor > 0 ? $honorPct : null],
	['Mushrooms found', nf((int) ($player['mushrooms_found'] ?? 0)), '', '#fb923c', null],
	['Hours worked', nf((int) ($player['workedhours'] ?? 0)), '', '#a3e635', null],
	['Fortress wins', nf((int) ($player['fortresswon'] ?? 0)), '', '#c084fc', null],
];
?>
<style>
.ov-ann{display:flex;flex-direction:column;gap:6px;margin-bottom:12px}
.ov-ann-top{display:flex;justify-content:space-between;gap:10px;align-items:center;flex-wrap:wrap}
.ov-ann-kind{display:inline-flex;align-items:center;gap:6px;font-size:11px;font-weight:700;text-transform:uppercase;letter-spacing:.6px;color:var(--ui-text-muted)}
.ov-ann-kind i{width:8px;height:8px;border-radius:50%;display:inline-block}
.ov-ann-title{font-size:15px;font-weight:700;color:var(--ui-text-strong)}
.ov-ann-date{font-size:11.5px;color:var(--ui-text-dim);white-space:nowrap}
.ov-ann-body{font-size:13.5px;line-height:1.6;color:var(--ui-text)}
.ov-chars{display:grid;grid-template-columns:repeat(6,minmax(0,1fr));gap:12px}
.ov-chars .card{min-height:0}
.ov-chars .k{display:flex;justify-content:space-between;align-items:center;gap:6px}
.ov-chars .k i{width:8px;height:8px;border-radius:50%;flex-shrink:0}
.gf-page .ov-chars .card .v{font-size:30px}
.ov-bar{height:6px;border-radius:3px;background:var(--ui-border);margin-top:8px;overflow:hidden}
.ov-bar span{display:block;height:100%;border-radius:3px;background:var(--ui-gold)}
.ov-links{display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:12px}
.ov-links .card{gap:14px}
.ov-links .lt{font-size:16px;font-weight:700;color:var(--ui-gold)}
.ov-links .ld{font-size:13px;color:var(--ui-text-muted);margin-top:3px}
.gf-page .ov-links .btn{margin-top:auto;width:100%;min-height:42px}
@media(max-width:1000px){.ov-chars{grid-template-columns:repeat(3,minmax(0,1fr))}}
@media(max-width:600px){.ov-chars,.ov-links{grid-template-columns:repeat(2,minmax(0,1fr))}}
@media(max-width:420px){.ov-links{grid-template-columns:1fr}}
</style>

<?php foreach ($anns as $a):
	[$kLabel, $kColor] = $kinds[(string) $a['kind']] ?? ['News', 'rgba(232,196,106,.55)'];
?>
	<div class="panel ov-ann">
		<div class="ov-ann-top">
			<span class="ov-ann-kind"><i style="background:<?= e($kColor) ?>"></i><?= e($kLabel) ?></span>
			<span class="ov-ann-date"><?= e(menu_datetime((int) $a['created_at'])) ?></span>
		</div>
		<?php if ((string) $a['title'] !== ''): ?><div class="ov-ann-title"><?= e((string) $a['title']) ?></div><?php endif; ?>
		<div class="ov-ann-body"><?= sf_ann_body_html((string) $a['body']) ?></div>
	</div>
<?php endforeach; ?>

<?php
/* Mystic Level card (2026-12). */
require_once dirname(__DIR__, 2) . '/sf/godmayhem.php';
if (function_exists('mystic_enabled') && mystic_enabled()):
	$myC = mystic_conf();
	$mySt = mystic_state($db, (int) $player['ID']);
	$myProg = mystic_progress($mySt['exp']);
	$myAvail = max(0, $mySt['level'] * $myC['points_per_level'] - $mySt['spent']);
	$myLocked = (int) ($player['lvl'] ?? 0) < $myC['unlock_level']; ?>
<h2>Mystic Level</h2>
<div class="card ov-my">
	<div style="display:flex;flex-wrap:wrap;align-items:center;gap:18px">
		<img src="/shop/img/mystic/mysticb_22.png" alt="" style="width:56px;height:56px;object-fit:contain">
		<div style="flex:1 1 260px;min-width:0">
			<div style="font-size:16px;font-weight:700;color:var(--ui-text-strong)">Current Mystic Level: <span style="color:var(--ui-gold)"><?= $myLocked ? '—' : nf($mySt['level']) ?></span></div>
			<?php if ($myLocked): ?>
				<div class="sub" style="margin-top:4px">Unlocks after reaching level <?= nf($myC['unlock_level']) ?>.</div>
			<?php else: ?>
				<div class="ds-bar" style="margin-top:10px"><span style="width:<?= (int) $myProg['pct'] ?>%"></span></div>
				<div class="sub" style="margin-top:6px"><?= nf($myProg['into']) ?> / <?= nf($myProg['need']) ?> XP (<?= (int) $myProg['pct'] ?>%) · <?= nf($myAvail) ?> point<?= $myAvail === 1 ? '' : 's' ?> available</div>
			<?php endif; ?>
		</div>
		<a class="btn" href="?s=shop&amp;p=mystic">Open Mystic Level</a>
	</div>
</div>
<?php endif; ?>

<h2>Your Character</h2>
<div class="ov-chars">
	<?php foreach ($charCards as [$label, $value, $sub, $dot, $pct]): ?>
	<div class="card">
		<div class="k"><span><?= e($label) ?></span><i style="background:<?= e($dot) ?>" aria-hidden="true"></i></div>
		<div class="v"><?= e($value) ?></div>
		<?php if ($pct !== null): ?><div class="ov-bar" role="img" aria-label="<?= (int) $pct ?>%"><span style="width:<?= (int) $pct ?>%"></span></div><?php endif; ?>
		<?php if ($sub !== ''): ?><div class="sub"><?= e($sub) ?></div><?php endif; ?>
	</div>
	<?php endforeach; ?>
</div>

<h2>Quick Links</h2>
<div class="ov-links">
	<div class="card">
		<div><div class="lt">Events</div><div class="ld"><?= e($hellText) ?></div></div>
		<a class="btn" href="?s=events">Details</a>
	</div>
	<div class="card">
		<div><div class="lt">Need help?</div><div class="ld">Open a support ticket</div></div>
		<a class="btn" href="?s=tickets">Open ticket</a>
	</div>
	<div class="card">
		<div><div class="lt">Password &amp; settings</div><div class="ld">Manage your account</div></div>
		<a class="btn" href="?s=settings">Settings</a>
	</div>
</div>
