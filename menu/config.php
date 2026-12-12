<?php
/**
 * menu/config.php — OYUN İÇİ MENÜ (Faz 7) ortak altyapısı
 *
 * NE: Sağ üstteki "Menu" butonuna basınca açılan kompakt overlay'in çekirdeği.
 * Eski "Show Panels" şeridi + online sayaç panelleri + ayrı web shop simgesi bunun
 * yerine kaldırıldı (kullanıcı isteği: ekran boyutuna göre kaybolan siyah alan yerine
 * tek, düzgün, tema uyumlu bir bölge).
 *
 * KURALLAR (mevcut web shop'tan devralındı — DECISIONS D-18):
 *   • TAMAMEN self-contained: dış CDN/istek YOK (CDN erişilemezse arayüz çökmesin).
 *   • Kimlik: `ssid` çerezi (32 hex) → players satırı.
 *   • Tüm çıktı escape (XSS), tüm sorgu prepared statement (SQLi).
 *   • Bölüm adı whitelist ile çözülür (LFI).
 *   • Görseller oyunun kendi `res/`/`shop/img` varlıklarından.
 */

declare(strict_types=1);

require_once __DIR__ . '/../settings.php';          // $db + oyun ayarları
require_once __DIR__ . '/../sf/error_logging.php';  // sessiz 500 yerine log
require_once __DIR__ . '/../sf/eventcore.php';      // Hellevator zamanlaması (tek kaynak)
require_once __DIR__ . '/../sf/admin.php';          // sf_admin_is — yetkinin TEK tanımı
require_once __DIR__ . '/../sf/premium.php';        // kalıcı üst çubuk premium durumu
/* Discord bildirimleri: menü (destek talebi) ve chat/api.php (bug report) buradan
   besleniyor. ⚠️ `menu/index.php` sf/ dosyalarını TEK TEK yüklemiyor — duyuru
   motorunda bu yüzden canlıda fatal almıştık (D-178). Bağımlılık burada, tek
   yerde. URL boşsa motor hiçbir şey yapmaz. */
require_once __DIR__ . '/../sf/discord.php';
require_once __DIR__ . '/../sf/anticheat.php';
require_once __DIR__ . '/../sf/economy_integrity.php';

/* ─── Kimlik ──────────────────────────────────────────────────────────── */
function menu_current_player(PDO $db): ?array
{
	$ssid = (string) ($_COOKIE['ssid'] ?? '');
	if (!preg_match('/^[a-f0-9]{32}$/i', $ssid)) {
		return null;
	}
	$q = $db->prepare('SELECT * FROM players WHERE ssid = :s LIMIT 1');
	$q->execute([':s' => $ssid]);
	$row = $q->fetch(PDO::FETCH_ASSOC);
	return is_array($row) && $row ? $row : null;
}

/* ─── Çıktı yardımcıları ──────────────────────────────────────────────── */
function e(?string $s): string { return htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8'); }
function nf(int|float $n): string { return number_format((float) $n, 0, '.', '.'); }

/**
 * Short number for the menu wallet pills: 950 → "950", 91730 → "91.7K",
 * 23832098 → "23.8M", 211.8e9 → "211.8B". Mirrored in res/ui/menu-compact.js
 * (shortNumber) — keep the two in sync. Full value goes in the title attribute.
 */
function menu_nf_short(int|float $n): string
{
	$n = (float) $n;
	$abs = abs($n);
	foreach ([[1e12, 'T'], [1e9, 'B'], [1e6, 'M'], [1e3, 'K']] as [$div, $suffix]) {
		if ($abs >= $div) {
			$v = floor($n / $div * 10) / 10; // truncate, never round up (999.96K ≠ 1000.0K)
			return rtrim(rtrim(number_format($v, 1, '.', ''), '0'), '.') . $suffix;
		}
	}
	return (string) (int) $n;
}

/**
 * Kalıcı menü üst çubuğunda gösterilen güvenli oyuncu özeti.
 *
 * Shop kendi sorgusunda fortress/underworld alanlarını birleştiriyordu. Menü kabuğu
 * artık bütün bölümlerde görünür kaldığı için aynı değerleri burada, oyuncu ID'si
 * üzerinden ve salt-okunur biçimde topluyor. Hiçbir ekonomi yazımı yapılmaz.
 */
function menu_player_wallet(PDO $db, array $player): array
{
	$wallet = [
		'gold' => ((int) ($player['silver'] ?? 0)) / 100,
		'mush' => (int) ($player['mush'] ?? 0),
		'wood' => 0,
		'stone' => 0,
		'soul' => 0,
		'metal' => 0,
		'arcane' => 0,
	];

	$blacksmith = array_map('intval', explode('/', (string) ($player['blacksmith'] ?? '')));
	$wallet['metal'] = max(0, (int) ($blacksmith[0] ?? 0));
	$wallet['arcane'] = max(0, (int) ($blacksmith[1] ?? 0));

	$pid = (int) ($player['ID'] ?? 0);
	if ($pid <= 0) return $wallet;

	try {
		$q = $db->prepare(
			'SELECT fortress.wood, fortress.stone, underworld.soul
			 FROM players
			 LEFT JOIN fortress ON fortress.owner = players.ID
			 LEFT JOIN underworld ON underworld.owner = players.ID
			 WHERE players.ID = :id LIMIT 1'
		);
		$q->execute([':id' => $pid]);
		if ($row = $q->fetch(PDO::FETCH_ASSOC)) {
			$wallet['wood'] = max(0, (int) ($row['wood'] ?? 0));
			$wallet['stone'] = max(0, (int) ($row['stone'] ?? 0));
			$wallet['soul'] = max(0, (int) ($row['soul'] ?? 0));
		}
	} catch (Throwable $e) {
		// Eski/eksik şemada üst çubuk menünün geri kalanını bozmamalı.
	}

	return $wallet;
}

/** Saniyeyi "3d 4h 12m" biçimine çevirir (arayüz İngilizce). */
function menu_duration(int $seconds): string
{
	if ($seconds <= 0) return '—';
	$d = intdiv($seconds, 86400);
	$h = intdiv($seconds % 86400, 3600);
	$m = intdiv($seconds % 3600, 60);
	$out = [];
	if ($d > 0) $out[] = $d . 'd';
	if ($h > 0) $out[] = $h . 'h';
	if ($m > 0 && $d === 0) $out[] = $m . 'm';
	return $out ? implode(' ', $out) : '<1m';
}

function menu_datetime(int $ts): string
{
	if ($ts <= 0) return '—';
	$tz = isset($GLOBALS['timezone']) ? (string) $GLOBALS['timezone'] : 'UTC';
	try {
		return (new DateTime('@' . $ts))->setTimezone(new DateTimeZone($tz))->format('d.m.Y H:i');
	} catch (Throwable $e) {
		return gmdate('d.m.Y H:i', $ts);
	}
}

/* ─── Sunucu geneli sayaçlar ──────────────────────────────────────────── */
function menu_server_stats(PDO $db): array
{
	$out = ['online' => 0, 'online24' => 0, 'total' => 0];
	try {
		// Botlar (arena rakip-doldurma, D-22) sayılmamalı: onlar gerçek oyuncu değil.
		$botFilter = ' AND (arena_bot_owner IS NULL OR arena_bot_owner = 0)';
		$out['total'] = (int) $db->query("SELECT COUNT(*) c FROM players WHERE 1$botFilter")->fetch(PDO::FETCH_ASSOC)['c'];
		$t30 = time() - 1800;
		$out['online'] = (int) $db->query("SELECT COUNT(*) c FROM players WHERE poll > $t30$botFilter")->fetch(PDO::FETCH_ASSOC)['c'];
		$t24 = time() - 86400;
		$out['online24'] = (int) $db->query("SELECT COUNT(*) c FROM players WHERE poll > $t24$botFilter")->fetch(PDO::FETCH_ASSOC)['c'];
	} catch (Throwable $e) {
		// kolon yoksa (eski şema) sayaçlar 0 kalır, sayfa çalışmaya devam eder
	}
	return $out;
}

/**
 * Oyuncunun dövüş kaydı.
 *
 * ⚠️ MAĞLUBİYET SAYISI HİÇBİR YERDE TUTULMUYOR:
 *   • `players` tablosunda yalnız `fightswon` var (kazanılan dövüş).
 *   • `playerfightlogs` şeması `attacker/defender/log/endlog/time` — KAZANAN kolonu yok,
 *     üstelik loglar `$maxBattleLogs` (20) ile budanıyor → geçmiş sayım için kullanılamaz.
 * Bu yüzden `lose` = null döner ve arayüz "—" gösterir. **Uydurma sayı üretilmez.**
 * Kalıcı çözüm: `players`'a `fightslost` sayacı ekleyip dövüş çözümünde artırmak
 * (ayrı iş — ROADMAP Faz 7 notu).
 */
function menu_fight_record(array $player): array
{
	return [
		'win' => (int) ($player['fightswon'] ?? 0),
		'lose' => null, // izlenmiyor — bkz. yukarıdaki not
	];
}

/* ─── Hellevator durumu (tek kaynak: sf/eventcore.php) ────────────────── */
function menu_hellevator_info(PDO $db): array
{
	$now = time();
	$loop = isHellevatorLoopEnabled($db);
	// ★ 2026-07-26: faz hesabı TEK KAYNAKTAN (sf/eventcore.php `getHellevatorPhase`).
	//   Döngü ÜÇ FAZLI: açık (25g) → ödül alma (14g) → cooldown (40g) → başa dön.
	$ph = getHellevatorPhase($now, $db);
	$state = ['open' => 'acik', 'claim' => 'odul', 'cooldown' => 'yakinda', 'off' => 'kapali'][$ph['phase']] ?? 'kapali';

	return [
		'state' => $state,
		'phase' => $ph['phase'],
		'loop' => $loop,
		'start' => $ph['start'],
		'end' => $ph['end'],
		'claim_end' => $ph['claimEnd'],
		'phase_ends' => $ph['ends'],
		'next_start' => $ph['nextStart'],
		'now' => $now,
		'open_days' => (int) ($GLOBALS['hellevatorOpenDays'] ?? 25),
		'claim_days' => (int) ($GLOBALS['hellevatorClaimDays'] ?? 14),
		'cooldown_days' => (int) ($GLOBALS['hellevatorCooldownDays'] ?? 40),
	];
}

/**
 * Aylık honor sıfırlama geri sayımı (Faz 7 md.4).
 * ✅ 2026-08-15 GÜNCELLENDİ — eski yorum ("sıfırlama işlemi henüz kurulmadı, Faz 4
 * admin panelle gelecek") ARTIK YANLIŞ: sıfırlayıcı `sf_maybe_reset_monthly_honor()`
 * (sf/eventcore.php) olarak yazıldı ve admin panelinden açılıp kapanıyor
 * (`?s=admin&p=events` → `sf_settings.honor_auto_reset`).
 *
 * ⚠️ Bu yüzden `auto` alanı eklendi: oyuncu sayfası artık "henüz aktif değil" gibi
 *    SABİT bir cümle yazmak yerine GERÇEK durumu gösteriyor. Sabit metin bir kez daha
 *    bayatlamasın diye durum tek kaynaktan (aynı ayar anahtarı) okunuyor.
 */
function menu_honor_reset_info(PDO $db): array
{
	$tz = isset($GLOBALS['timezone']) ? (string) $GLOBALS['timezone'] : 'UTC';
	try {
		$zone = new DateTimeZone($tz);
		$next = new DateTime('first day of next month 00:00', $zone);
		$nextTs = (int) $next->format('U');
	} catch (Throwable $e) {
		$nextTs = 0;
	}
	$lastRaw = sfSettingGet($db, 'honor_last_reset', null);
	return [
		'next' => $nextTs,
		'last' => ($lastRaw !== null && $lastRaw !== '') ? (int) $lastRaw : 0,
		// `sf_maybe_reset_monthly_honor()` ile BİREBİR aynı anahtar ve aynı varsayılan.
		'auto' => ((string) sfSettingGet($db, 'honor_auto_reset', '0') === '1'),
	];
}

/* ─── Bölüm kayıt defteri (whitelist = LFI koruması) ──────────────────── */
const MENU_SECTIONS = [
	'overview' => ['label' => 'Overview', 'icon' => 'sf_icon-taverne.png'],
	'shop'     => ['label' => 'Shop',     'icon' => 'gold.png'],
	'events'   => ['label' => 'Events',   'icon' => 'sf_icon-gluecksrad.png'],
	'tickets'  => ['label' => 'Support',  'icon' => 'barkeeper_portrait.png'],
	'settings' => ['label' => 'Settings', 'icon' => 'itm17_3_1.png'],
	// Faz 10 · N-2: TAM ADMİN PANELİ. Kendi alt sayfa yönlendirmesi var
	// (`?s=admin&p=…`); yetkiyi `sf_admin_guard()` uygular.
	//
	// ★ 2026-07-28 — `hvadmin` ve `rwadmin` BÖLÜMLERİ KALDIRILDI (kullanıcı isteği):
	//     · Hellevator yönetimi → `?s=admin&p=events` (TAŞINDI, kopyalanmadı)
	//     · Hediye kartı kuyruğu → `?s=admin&p=giftcards` (zaten oradaydı)
	//   Sol menüde ikinci bir "Gift Cards" bağlantısı durması kafa karıştırıcıydı:
	//   panelde zaten aynı ekran vardı. Tek giriş noktası = Admin Panel.
	'admin'    => ['label' => 'Admin Panel', 'icon' => 'itm17_3_1.png'],
];

/**
 * Yönetim bölümlerini görme yetkisi.
 *
 * ⚠️ 2026-07-27 (kullanıcı kararı): LOCALHOST İSTİSNASI KALDIRILDI.
 *    *"Localhost'ta olsam da bu olay tamamen veritabanına bağlı olacak."*
 *    Eskiden `127.0.0.1`/`::1` istekleri otomatik yetkili sayılıyordu; bu yüzden
 *    geliştirme makinesinde HERKESE (perm=0 dâhil) Admin grubu, Hellevator ve
 *    Gift Cards görünüyordu. Artık tek ölçüt `players.perm`.
 *
 * ★ Kendi kopyası YOK: `sf_admin_is()`e delege eder. Önce burada, `hvadmin`de ve
 *   `rwadmin`de üç ayrı kopya vardı; biri değişince diğerleri geride kalıyordu.
 *   "Admin kimdir?" sorusunun TEK bir tanımı olmalı.
 */
function menu_is_admin(?array $player): bool
{
	return sf_admin_is($player);
}

/**
 * ── TEK MENÜ (2026-07-21, kullanıcı isteği) ──────────────────────────────────
 * Önce mağaza sol menüde tek bir "Shop" bağlantısıydı ve içeride KENDİ navigasyonunu
 * açıyordu → iç içe iki menü, "settings/events ayrı yerde, shop ayrı yerde" görüntüsü.
 * Artık mağaza sayfaları da sol menüde, mantıklı gruplar hâlinde listeleniyor;
 * mağaza çerçevede açılır ama kendi navigasyonunu GİZLER (`embed=1`).
 *
 * Yapı: grup => [başlık, [öğeler]]. Öğe biçimleri:
 *   ['sec' => 'overview', ...]  → menü bölümü      (?s=overview)
 *   ['shop' => 'gold', ...]     → mağaza sayfası   (?s=shop&p=gold)
 */
const MENU_GROUPS = [
	/* ★ GIVEAWAY EN ÜSTTE (kullanıcı isteği, liste md.22) ve KOŞULLU.
	   ⚠️ Koşul "açık giveaway var" DEĞİL, `menu_giveaway_visible()`:
	      cüzdanında ödülü olan oyuncu, giveaway bittikten SONRA da bu sayfaya
	      ulaşabilmeli. Yalnız "açık giveaway"e bağlansaydı çekiliş biter bitmez
	      kazananlar ödülüne erişemezdi. */
	'giveaway' => ['title' => 'Giveaway', 'giveaway' => true, 'items' => [
		['shop' => 'giveaway', 'label' => 'Giveaway', 'icon' => 'gift_premium_open.png'],
	]],
	'general' => ['title' => 'General', 'items' => [
		['sec' => 'overview', 'label' => 'Overview', 'icon' => 'sf_icon-taverne.png'],
		['sec' => 'events',   'label' => 'Events',   'icon' => 'sf_icon-gluecksrad.png'],
	]],
	'liveops' => ['title' => 'Adventure Hub', 'liveops' => true, 'items' => [
		['shop' => 'liveops', 'label' => 'Adventure Hub', 'icon' => 'events/event_icon_luckyday.png'],
	]],
	'character' => ['title' => 'Character', 'items' => [
		// Premium ARTIK AYRI SAYFA (kullanıcı 2026-07-21): satın alma portraits.php'ye
		// gömülüydü. İkon `gift_premium.png` = TAÇLI sandık → üyelik anlamına birebir
		// uyuyor; Milestones'a açılmış/ışıldayan sandık verildi ("milestone reached").
		['shop' => 'premium',     'label' => 'Premium',      'icon' => 'gift_premium.png'],
		['shop' => 'stats',       'label' => 'Attributes',   'icon' => 'trank/staerke.png'],
		['shop' => 'portraits',   'label' => 'Portraits',    'icon' => 'CustomAvatar.png'],
		['shop' => 'changeclass', 'label' => 'Change Class', 'icon' => 'class/class1.png'],
		['shop' => 'namechange',  'label' => 'Change Name',  'icon' => 'norank.png'],
	]],
	'shop' => ['title' => 'Shop', 'items' => [
		['shop' => 'resources',  'label' => 'Resources',  'icon' => 'wood.png'],
		['shop' => 'gold',       'label' => 'Gold',       'icon' => 'gold.png'],
		['shop' => 'tavern',     'label' => 'Tavern',     'icon' => 'barkeeper_portrait.png'],
		['shop' => 'dungeons',   'label' => 'Dungeons',   'icon' => 'dung.png'],
		['shop' => 'hellevator', 'label' => 'Hellevator', 'icon' => 'daemonenportal.png'],
		// İkonlar oyun-içi ekran görüntülerinden alınıp zemini temizlendi (2026-07-21).
		// Unity atlasları "Unity Crunch" çatalıyla sıkıştırılmış → standart çözücü açamıyor.
		['shop' => 'toiletkey',  'label' => 'Toilet Key', 'icon' => 'toilet_key.png'],
		['shop' => 'holygrail',  'label' => 'Holy Grail', 'icon' => 'holy_grail.png'],
		// Rewarble hediye kartı ile mantar (N1b) — kripto ödemesinin alternatifi.
		['shop' => 'rewarble',   'label' => 'Gift Card',  'icon' => 'gift_premium.png'],
	]],
	'events' => ['title' => 'Events & Rewards', 'items' => [
		['shop' => 'boost',      'label' => 'Boosts',           'icon' => 'events/event_icon_xp.png'],
		['shop' => 'petfood',    'label' => 'Pet Food',         'icon' => 'events/event_icon_pet.png'],
		['shop' => 'honorshield','label' => 'Honor Shield',     'icon' => 'honor.png'],
		['shop' => 'mount',      'label' => 'Dragon Mount',     'icon' => 'mount_dragon.png'],
		['shop' => 'arena',      'label' => 'Arena',            'icon' => 'arena.png'],
		['shop' => 'rune',       'label' => 'Arena Runes',      'icon' => 'rune.png'],
		['shop' => 'epicgear',   'label' => 'Epic Gear',        'icon' => 'events/event_icon_blacksmith.png'],
		['shop' => 'wheel',      'label' => 'Wheel of Fortune', 'icon' => 'sf_icon-gluecksrad.png'],
		['shop' => 'calendar',   'label' => 'Event Calendar', 'icon' => 'events/event_icon_luckyday.png'],
		['shop' => 'milestones', 'label' => 'Milestones',     'icon' => 'gift_premium_open.png'],
		['shop' => 'guildcamp', 'label' => 'Guild Camp',     'icon' => 'sf_icon-taverne.png'],
		['shop' => 'territory', 'label' => 'Territory War',  'icon' => 'sf_icon-taverne.png'],
		['shop' => 'worldboss', 'label' => 'World Boss',     'icon' => 'events/event_icon_luckyday.png'],
		['shop' => 'auction',   'label' => 'Auction House',  'icon' => 'gold.png'],
		['shop' => 'bank',      'label' => 'Bank',           'icon' => 'gold.png'],
		['shop' => 'forge',     'label' => 'The Forge',      'icon' => 'metal.png'],
		['shop' => 'trade',     'label' => 'Marketplace',    'icon' => 'gold.png'],
		['shop' => 'chests',    'label' => 'Chests',         'icon' => 'ChestsOpenDaily.png'],
		['shop' => 'sets',      'label' => 'Legendary Sets', 'icon' => 'gem_legendary.png'],
		// ⚠️ Üsttekiyle KARIŞTIRMA: 'milestones' BAĞIŞ kademesi (harcanan para),
		//    'levelrewards' SEVİYE kademesi. Ayrı sayfa, ayrı tablo, ayrı claim.
		['shop' => 'levelrewards', 'label' => 'Level Rewards', 'icon' => 'events/event_icon_xp.png'],
		['shop' => 'mystic',     'label' => 'Mystic Level',   'icon' => 'mystic/mysticb_22.png'],
		['shop' => 'mysticrank', 'label' => 'Mystic Ranking', 'icon' => 'mystic/statistics.png'],
	]],
	'account' => ['title' => 'Account', 'items' => [
		['sec' => 'tickets',  'label' => 'Support',  'icon' => 'barkeeper_portrait.png'],
		['sec' => 'settings', 'label' => 'Settings', 'icon' => 'itm17_3_1.png'],
	]],
	// ⚠️ 'admin' grubu YALNIZ yetkiliye çizilir (menu/index.php `menu_is_admin` kontrolü).
	// ★ 2026-07-28: TEK BAĞLANTI. Hellevator ve Gift Cards ayrı bölümlerdi; ikisi de
	//   panelin İÇİNE taşındı (`p=events` · `p=giftcards`). Aynı ekrana iki kapı olması
	//   hem kafa karıştırıyordu hem de hangisinin güncel olduğu belirsizdi.
	'admin' => ['title' => 'Admin', 'admin' => true, 'items' => [
		['sec' => 'admin', 'label' => 'Admin Panel', 'icon' => 'itm17_3_1.png'],
	]],
];

/**
 * Kompakt kabukta gösterilen iki kademeli navigasyon.
 *
 * MENU_GROUPS mevcut sayfa kayıt defteri ve whitelist olarak korunur. Bu ikinci
 * harita yalnızca sunum sırasını değiştirir; hiçbir rota veya sayfa silmez.
 * `giveaway`, `liveops` ve `admin` işaretleri mevcut görünürlük kurallarına bağlıdır.
 */
const MENU_COMPACT_GROUPS = [
	'home' => ['title' => 'Overview', 'icon' => 'sf_icon-taverne.png', 'items' => [
		['sec' => 'overview', 'label' => 'Overview', 'icon' => 'sf_icon-taverne.png'],
		['sec' => 'events', 'label' => 'Server Events', 'icon' => 'sf_icon-gluecksrad.png'],
		['shop' => 'giveaway', 'label' => 'Giveaway', 'icon' => 'gift_premium_open.png', 'giveaway' => true],
	]],
	'market' => ['title' => 'Shop', 'icon' => 'gold.png', 'items' => [
		['shop' => 'resources', 'label' => 'Resources', 'icon' => 'wood.png'],
		['shop' => 'gold', 'label' => 'Gold', 'icon' => 'gold.png'],
		['shop' => 'premium', 'label' => 'Premium', 'icon' => 'gift_premium.png'],
		['shop' => 'rewarble', 'label' => 'Gift Card', 'icon' => 'gift_premium.png'],
	]],
	'adventure' => ['title' => 'Adventure', 'icon' => 'barkeeper_portrait.png', 'items' => [
		['shop' => 'tavern', 'label' => 'Tavern', 'icon' => 'barkeeper_portrait.png'],
		['shop' => 'dungeons', 'label' => 'Dungeons', 'icon' => 'dung.png'],
		['shop' => 'hellevator', 'label' => 'Hellevator', 'icon' => 'daemonenportal.png'],
		['shop' => 'toiletkey', 'label' => 'Toilet Key', 'icon' => 'toilet_key.png'],
		['shop' => 'holygrail', 'label' => 'Holy Grail', 'icon' => 'holy_grail.png'],
	]],
	'character' => ['title' => 'Character', 'icon' => 'trank/staerke.png', 'items' => [
		['shop' => 'mystic', 'label' => 'Mystic Level', 'icon' => 'mystic/mysticb_22.png'],
		['shop' => 'mysticrank', 'label' => 'Mystic Ranking', 'icon' => 'mystic/statistics.png'],
		['shop' => 'stats', 'label' => 'Attributes', 'icon' => 'trank/staerke.png'],
		['shop' => 'portraits', 'label' => 'Portraits', 'icon' => 'CustomAvatar.png'],
		['shop' => 'changeclass', 'label' => 'Change Class', 'icon' => 'class/class1.png'],
		['shop' => 'namechange', 'label' => 'Change Name', 'icon' => 'norank.png'],
		['shop' => 'boost', 'label' => 'Boosts', 'icon' => 'events/event_icon_xp.png'],
		['shop' => 'petfood', 'label' => 'Pet Food', 'icon' => 'events/event_icon_pet.png'],
		['shop' => 'honorshield', 'label' => 'Honor Shield', 'icon' => 'honor.png'],
		['shop' => 'mount', 'label' => 'Dragon Mount', 'icon' => 'mount_dragon.png'],
		['shop' => 'arena', 'label' => 'Arena', 'icon' => 'arena.png'],
		['shop' => 'rune', 'label' => 'Arena Runes', 'icon' => 'rune.png'],
		['shop' => 'epicgear', 'label' => 'Epic Gear', 'icon' => 'events/event_icon_blacksmith.png'],
	]],
	'rewards' => ['title' => 'Events', 'icon' => 'sf_icon-gluecksrad.png', 'items' => [
		['shop' => 'liveops', 'label' => 'Adventure Hub', 'icon' => 'events/event_icon_luckyday.png', 'liveops' => true],
		['shop' => 'wheel', 'label' => 'Wheel of Fortune', 'icon' => 'sf_icon-gluecksrad.png'],
		['shop' => 'calendar', 'label' => 'Event Calendar', 'icon' => 'events/event_icon_luckyday.png'],
		['shop' => 'milestones', 'label' => 'Milestones', 'icon' => 'gift_premium_open.png'],
		['shop' => 'guildcamp', 'label' => 'Guild Camp', 'icon' => 'sf_icon-taverne.png'],
		['shop' => 'territory', 'label' => 'Territory War', 'icon' => 'sf_icon-taverne.png'],
		['shop' => 'worldboss', 'label' => 'World Boss', 'icon' => 'events/event_icon_luckyday.png'],
		['shop' => 'auction', 'label' => 'Auction House', 'icon' => 'gold.png'],
		['shop' => 'bank', 'label' => 'Bank', 'icon' => 'gold.png'],
		['shop' => 'forge', 'label' => 'The Forge', 'icon' => 'metal.png'],
		['shop' => 'trade', 'label' => 'Marketplace', 'icon' => 'gold.png'],
		['shop' => 'chests', 'label' => 'Chests', 'icon' => 'ChestsOpenDaily.png'],
		['shop' => 'sets', 'label' => 'Legendary Sets', 'icon' => 'gem_legendary.png'],
		['shop' => 'levelrewards', 'label' => 'Level Rewards', 'icon' => 'events/event_icon_xp.png'],
	]],
	'account' => ['title' => 'Account', 'icon' => 'itm17_3_1.png', 'items' => [
		['sec' => 'tickets', 'label' => 'Support', 'icon' => 'barkeeper_portrait.png'],
		['sec' => 'settings', 'label' => 'Settings', 'icon' => 'itm17_3_1.png'],
		['sec' => 'admin', 'label' => 'Admin Panel', 'icon' => 'itm17_3_1.png', 'admin' => true],
	]],
];

/** @return array<string,array{title:string,icon:string,items:array<int,array<string,mixed>>}> */
function menu_compact_groups(PDO $db, ?array $player): array
{
	$out = [];
	foreach (MENU_COMPACT_GROUPS as $key => $group) {
		$items = [];
		foreach ($group['items'] as $item) {
			if (!empty($item['admin']) && !menu_is_admin($player)) continue;
			if (!empty($item['giveaway']) && !menu_giveaway_visible($db, $player)) continue;
			if (!empty($item['liveops']) && !menu_liveops_visible($db)) continue;
			$items[] = $item;
		}
		if ($items) {
			$out[$key] = ['title' => $group['title'], 'icon' => $group['icon'], 'items' => $items];
		}
	}
	return $out;
}

/** Menüde listelenen mağaza sayfaları — whitelist (LFI/serbest girdi yok). */
function menu_shop_pages(): array
{
	static $slugs = null;
	if ($slugs !== null) return $slugs;
	$slugs = [];
	foreach (MENU_GROUPS as $g) {
		foreach ($g['items'] as $it) {
			if (isset($it['shop'])) $slugs[] = $it['shop'];
		}
	}
	return $slugs;
}

function menu_resolve_shop_page(string $raw): string
{
	// 2026-12: God Mayhem → Mystic Level. Eski bağlantılar yeni sayfaya düşer.
	if ($raw === 'godmayhem') $raw = 'mystic';
	return in_array($raw, menu_shop_pages(), true) ? $raw : 'resources';
}

function menu_resolve_section(string $raw): string
{
	return array_key_exists($raw, MENU_SECTIONS) ? $raw : 'overview';
}

/**
 * Giveaway grubu menüde çizilsin mi?
 *
 * ⚠️ İKİ KOŞULDAN BİRİ yeter:
 *      · şu an AÇIK bir giveaway var, ya da
 *      · oyuncunun CÜZDANINDA çekilmemiş ödül var
 *    İkincisi olmasaydı çekiliş biter bitmez menü öğesi kaybolur ve kazanan
 *    ödülüne ulaşamazdı — ödül cüzdanının tüm anlamı da o zaman kalmazdı.
 *
 * ⚠️ `sf/giveaway.php` TEMBEL yükleniyor: menü her istekte çiziliyor, ödül
 *    motorunu (ve zincirini) boşuna yüklemesin.
 */
function menu_giveaway_visible(PDO $db, ?array $player): bool
{
	if (!is_array($player)) { return false; }
	try {
		require_once dirname(__DIR__) . '/sf/giveaway.php';
		if (sf_gw_active($db) !== null) { return true; }
		return sf_gw_wallet($db, (int) $player['ID']) !== [];
	} catch (Throwable $e) {
		return false;   // motor yuklenemezse menu bozulmasin
	}
}

function menu_liveops_visible(PDO $db): bool
{
	try {
		require_once dirname(__DIR__) . '/sf/liveops_gate.php';
		return sf_liveops_gate_enabled($db);
	} catch (Throwable $e) {
		return false;
	}
}
