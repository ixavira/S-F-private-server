<?php
/**
 * sf/eventcore.php — OLAY ZAMANLAMA ÇEKİRDEĞİ (req.php'den TAŞINDI, 2026-07-20)
 *
 * NEDEN AYRI DOSYA: Bu fonksiyonlara artık üç yer ihtiyaç duyuyor:
 *   1) req.php        — oyun protokolü (gttime paketi)
 *   2) menu/          — oyuncuya Hellevator başlangıç/bitiş/sonraki bilgisini göstermek
 *   3) Faz 4 admin panel — döngüyü aç/kapat, "şimdi baştan başlat"
 * Aynı mantığı kopyalamak yerine tek kaynak: iki yerde ayrı tutulan değerlerin zamanla
 * birbirinden sapması bu projede daha önce bug üretmişti (DECISIONS D-15).
 *
 * ⚠️ Fonksiyon gövdeleri BİREBİR taşındı; davranış değişmedi.
 * `sfSettingGet/Set` genel amaçlıdır (tablo: sf_settings), yalnız Hellevator'a ait değildir.
 */

/* ═══════════════════════ GÜNLÜK OLAY BAYRAKLARI ═══════════════════════
 *
 * `$currSpecialSub` (client'a `tavernspecialsub:` olarak giden sayı) TEK BİR
 * OLAY DEĞİL, **bit maskesidir**: aynı anda birden fazla günlük olay açık olur.
 * Her bit bir olaya karşılık gelir; bit N (0'dan başlayarak) = olay numarası N+1.
 *
 * ⚠️ BU EŞLEME TAHMİN DEĞİL, TÜRETİLDİ. Arkadaşın verdiği "witch event'leri
 *    17, 10, 27, 12, 15, 8" listesi ile `sf_get_event_presets()` karşılaştırıldı:
 *    **bit 6 (=64)** tam olarak o altı preset'te açık, diğer 13'ünde kapalı.
 *    Yani bit 6 = Witches' Dance. Kalan bitler S&F'nin resmî olay sırasından
 *    (client `event_name_*` dil anahtarlarının sırası) aynı hizadan okundu.
 *
 * NEDEN GEREKLİ: olay etkileri koda bağlanırken tek tek sayı karşılaştırmak
 * (`$currEvent == 17`) YANLIŞ — aynı olay altı farklı `currEvent` altında
 * açık olabiliyor. Doğru ölçüt her zaman bit maskesi.
 */
const SF_EV_XP            = 1 << 0;  // Exceptional XP
const SF_EV_GOLD          = 1 << 1;  // Glorious Gold Galore
const SF_EV_TOILET        = 1 << 2;  // Tidy Toilet Time
const SF_EV_PETS          = 1 << 3;  // Assembly of Awesome Animals
const SF_EV_FORTRESS      = 1 << 4;  // Fantastic Fortress Festivity
const SF_EV_SOULS         = 1 << 5;  // Days of Doomed Souls
const SF_EV_WITCH         = 1 << 6;  // Witches' Dance      ← doğrulandı
const SF_EV_HOURGLASS     = 1 << 7;  // Sands of Time Special
const SF_EV_BLACKSMITH    = 1 << 8;  // Forge Frenzy Festival
const SF_EV_EPIC_ADVENTURE= 1 << 9;  // Epic Quest Extravaganza
const SF_EV_EPIC_GAMBLE   = 1 << 10; // Epic Good Luck Extravaganza
const SF_EV_EPIC_SHOP     = 1 << 11; // Epic Shopping Spree Extravaganza
/* Asagidaki iki bit, kodda ONCEDEN ham sayi listesi olarak duran davranistan
   GERI TURETILDI — yani tahmin degil, mevcut davranisin birebir karsiligi:
     bit 14 → eski `[85649, 17154, 22786, 84245]` (görev sonu +1 lucky coin)
     bit 17 → eski `[131690]`                     (görev sonu +5 woodcoin)
   Her iki bit de preset tablosunda tam o kombinasyonlarda acik, baskasinda kapali. */
const SF_EV_LUCKYDAY      = 1 << 14; // Lucky Day (görev sonu lucky coin)
const SF_EV_WOODCOIN      = 1 << 17; // Woodcoin günü

/**
 * BIT → (dil paketi anahtarı, ikon dosyası) — EKRAN İÇİN.
 *
 * ⚠️ Bu tablo yeni bir eşleme KURMUYOR; yukarıdaki sabitlerin taşıdığı adları
 *    oyunun kendi varlıklarına bağlıyor. Tek kaynak yukarısı.
 *
 * ⚠️ KANIT DURUMU DÜRÜSTÇE:
 *    · bit 6 (witch) — KANITLI (arkadaşın verdiği altı preset ile birebir)
 *    · bit 3 (pets), 5 (souls), 10 (epic gamble) — kullanıcı OYUN İÇİNDE
 *      doğruladı (liste md.8, md.7, md.26 düzeltmeleri çalıştı)
 *    · bit 14, 17 — koddaki eski ham sayı listelerinden geri türetildi
 *    · kalanlar VARSAYIM (kod zaten bu adlarla çalışıyor)
 * ⚠️ Tabloda OLMAYAN bitler ekranda "Special event" olarak çizilir; ad
 *    UYDURULMAZ. Verilerde bit 12/13/15/16 geçiyor ama karşılıkları bilinmiyor.
 *
 * @return array<int,array{key:string,icon:string}>
 */
function sf_event_display_map(): array
{
	return [
		0  => ['key' => 'xp',             'icon' => 'event_icon_xp.png'],
		1  => ['key' => 'gold',           'icon' => 'event_icon_gold.png'],
		2  => ['key' => 'cleaning',       'icon' => 'event_icon_cleaning.png'],
		3  => ['key' => 'petday',         'icon' => 'event_icon_pet.png'],
		4  => ['key' => 'fortress',       'icon' => 'event_icon_fortress.png'],
		5  => ['key' => 'underworld',     'icon' => 'event_icon_underworld.png'],
		6  => ['key' => 'witch',          'icon' => 'event_icon_witch.png'],
		7  => ['key' => 'hourglass',      'icon' => 'event_icon_hourglass.png'],
		8  => ['key' => 'blacksmith',     'icon' => 'event_icon_blacksmith.png'],
		9  => ['key' => 'epic_adventure', 'icon' => 'event_icon_epicadventure.png'],
		10 => ['key' => 'epic_gamble',    'icon' => 'event_icon_epicgamble.png'],
		11 => ['key' => 'epic_shop',      'icon' => 'event_icon_epicshop.png'],
		14 => ['key' => 'luckyday',       'icon' => 'event_icon_luckyday.png'],
		/* ⚠️ bit 17 = "görev sonu +5 woodcoin". Dil paketinde WoodCoin YALNIZ
		   `event_description_valentine` içinde geçiyor ("5 WoodCoins can be
		   found and spent in the shop") → Valentine's Blessing. Güçlü ama
		   dolaylı bir eşleşme; yanlışsa yalnız ADI yanlış olur, davranış değil. */
		17 => ['key' => 'valentine',      'icon' => 'event_icon_valentinesday.png'],
	];
}

/**
 * Bir bit maskesindeki olayları ekrana hazır hâlde döner.
 *
 * @return array<int,array{bit:int,key:string,icon:string,name:string,desc:array<int,string>}>
 */
function sf_event_list_from_mask(int $mask, string $lang = 'en'): array
{
	require_once __DIR__ . '/langpack.php';
	$metin = sf_lang_events($lang);
	$harita = sf_event_display_map();

	$out = [];
	for ($b = 0; $b < 24; $b++) {
		if (!($mask & (1 << $b))) { continue; }
		$m = $harita[$b] ?? null;
		if ($m === null) {
			// Bilinmeyen bit: ad UYDURULMAZ.
			$out[] = ['bit' => $b, 'key' => '', 'icon' => 'event_icon_sale.png',
			          'name' => 'Special event', 'desc' => []];
			continue;
		}
		$t = $metin[$m['key']] ?? ['name' => '', 'desc' => []];
		$out[] = [
			'bit'  => $b,
			'key'  => $m['key'],
			'icon' => $m['icon'],
			'name' => $t['name'] !== '' ? $t['name'] : ucfirst(str_replace('_', ' ', $m['key'])),
			'desc' => $t['desc'],
		];
	}
	return $out;
}

/** Şu an geçerli günlük-olay bit maskesi. */
function sf_event_mask(): int
{
	return (int) ($GLOBALS['currSpecialSub'] ?? 0);
}

/** Verilen olay bayrağı şu an açık mı? Örn: `sf_event_active(SF_EV_WITCH)`. */
function sf_event_active(int $flag): bool
{
	return $flag > 0 && (sf_event_mask() & $flag) === $flag;
}

/**
 * Ada göre olay sorgusu — SABİT YERİNE METİN alır.
 *
 * ⚠️ NEDEN VAR: `sf_event_active(SF_EV_X)` çağrısı, bu dosya yüklenmemişse
 *    **"Undefined constant" FATAL'i** verir; çağrı `questFinish()` gibi sıcak bir
 *    yoldaysa sunucu o istekte tamamen düşer. Bu tam olarak 2026-08-09'da bir kez
 *    yaşandı (sabit eklenmeden önce kullanan kod canlıya çıktı).
 *    Dosyalar canlıya ELLE yükleniyor; birini unutmak gerçek bir ihtimal.
 *    Bu sarmalayıcı sabite hiç dokunmaz → eksik yükleme en kötü ihtimalle
 *    "olay kapalı" davranışı verir, sunucuyu düşürmez.
 */
function sf_event_on(string $name): bool
{
	static $map = null;
	if ($map === null) {
		$map = [
			'xp' => SF_EV_XP, 'gold' => SF_EV_GOLD, 'toilet' => SF_EV_TOILET,
			'pets' => SF_EV_PETS, 'fortress' => SF_EV_FORTRESS, 'souls' => SF_EV_SOULS,
			'witch' => SF_EV_WITCH, 'hourglass' => SF_EV_HOURGLASS,
			'blacksmith' => SF_EV_BLACKSMITH, 'epic_adventure' => SF_EV_EPIC_ADVENTURE,
			'epic_gamble' => SF_EV_EPIC_GAMBLE, 'epic_shop' => SF_EV_EPIC_SHOP,
			'luckyday' => SF_EV_LUCKYDAY, 'woodcoin' => SF_EV_WOODCOIN,
		];
	}
	return isset($map[$name]) && sf_event_active($map[$name]);
}

// null means use the server schedule. Zero is an explicit no-events override.
function sf_tavern_event_bits(array $bits): int
{
	$known = sf_event_display_map();
	$mask = 0;
	foreach ($bits as $bit) {
		if ((!is_string($bit) && !is_int($bit)) || !isset($known[$bit])) {
			throw new InvalidArgumentException('Unknown Tavern event.');
		}
		$mask |= 1 << (int)$bit;
	}
	return $mask;
}

function sf_tavern_override(PDO $db): ?int
{
	$value = sfSettingGet($db, 'tavern_event_mask', 'auto');
	if (!is_string($value) || !ctype_digit($value)) return null;
	$mask = (int)$value;
	$allowed = sf_tavern_event_bits(array_keys(sf_event_display_map()));
	return ($mask & ~$allowed) === 0 ? $mask : null;
}

function sf_apply_tavern_override(int $mask): void
{
	// Manual combinations use the same multipliers as the existing daily presets.
	// The client reads the individual flags from tavernspecialsub.
	$presets = sf_get_event_presets();
	$preset = $presets['set_event_0'];
	$preset['currEvent'] = $mask === 0 ? 0 : 100;
	$preset['currSpecialSub'] = $mask;
	if ($mask & SF_EV_XP) $preset['xpbonus'] = $presets['set_event_100']['xpbonus'];
	if ($mask & SF_EV_GOLD) $preset['goldbonus'] = $presets['set_event_102']['goldbonus'];
	if ($mask & SF_EV_EPIC_ADVENTURE) $preset['epicbonus'] = $presets['set_event_101']['epicbonus'];
	sf_apply_event_preset_runtime($preset);
	$GLOBALS['tavernManualEvents'] = true;
	$GLOBALS['event_onlyWeekend'] = false;
	// Keep the override in force until an admin releases it, even past the scheduled end.
	$GLOBALS['eventend'] = $mask ? max((int)($GLOBALS['eventend'] ?? 0), time() + 86400) : 0;
}

function parseHellevatorTimestamp($value, int $fallback): int
{
	if ($value === null) {
		return $fallback;
	}

	if (is_int($value) || is_float($value)) {
		return (int) $value;
	}

	$raw = trim((string) $value);
	if ($raw === '' || $raw === '0') {
		return $fallback;
	}

	if (preg_match('/^-?\d+$/', $raw)) {
		return (int) $raw;
	}

	if (function_exists('sf_parse_time_to_unix')) {
		$tz = isset($GLOBALS['timezone']) ? (string) $GLOBALS['timezone'] : 'UTC';
		$parsed = (int) sf_parse_time_to_unix($raw, $tz);
		if ($parsed > 0) {
			return $parsed;
		}
	}

	$ts = strtotime($raw);
	if ($ts === false) {
		return $fallback;
	}

	return (int) $ts;
}

// ── Genel amaçlı kalıcı ayar deposu (tablo: sf_settings; migration 2026-07-19_hellevator_loop.sql)
// settings.php STATİK kalır; çalışma zamanında değişen durum buraya yazılır. Faz 4 admin paneli de
// bunu kullanacak (döngüyü aç/kapat, "şimdi baştan başlat").
/**
 * `sfSettingGet`'in istek-içi önbelleğini temizler.
 * ★ GEREKLİ: yönetim paneli aynı istekte önce YAZIP sonra OKUYOR; önbellek temizlenmezse
 *   panel eski değeri gösterir ("kaydettim ama değişmedi" hissi).
 */
function sfSettingCacheClear(): void
{
	$GLOBALS['__sfSettingEpoch'] = (int) ($GLOBALS['__sfSettingEpoch'] ?? 0) + 1;
}

function sfSettingGet(PDO $db, string $key, ?string $default = null): ?string
{
	static $cache = [];
	// Önbellek anahtarına "epoch" katılır → sfSettingCacheClear() tüm girdileri geçersiz kılar.
	$ck = ((int) ($GLOBALS['__sfSettingEpoch'] ?? 0)) . '|' . $key;
	if (array_key_exists($ck, $cache)) {
		return $cache[$ck];
	}
	try {
		$st = $db->prepare("SELECT svalue FROM sf_settings WHERE skey = :k LIMIT 1");
		$st->execute([':k' => $key]);
		$row = $st->fetch(PDO::FETCH_ASSOC);
		$cache[$ck] = ($row && $row['svalue'] !== null) ? (string) $row['svalue'] : $default;
	} catch (Throwable $e) {
		$cache[$ck] = $default; // tablo yoksa sessizce varsayılana düş
	}
	return $cache[$ck];
}

function sfSettingSet(PDO $db, string $key, string $value): void
{
	try {
		$st = $db->prepare("INSERT INTO sf_settings (skey, svalue, updated_at) VALUES (:k, :v, :t)
			ON DUPLICATE KEY UPDATE svalue = VALUES(svalue), updated_at = VALUES(updated_at)");
		$st->execute([':k' => $key, ':v' => $value, ':t' => time()]);
		// Yazdıktan sonra okuma önbelleği bayat kalmasın (panel aynı istekte yazıp okuyor).
		sfSettingCacheClear();
	} catch (Throwable $e) {
		// yoksay: ayar yazılamazsa oyun akışı durmasın
	}
}

function isHellevatorLoopEnabled(PDO $db): bool
{
	// Admin panel DB'den override edebilir; yoksa settings.php varsayılanı.
	$override = sfSettingGet($db, 'hellevator_loop_enabled', null);
	if ($override !== null && $override !== '') {
		return $override === '1';
	}
	return !empty($GLOBALS['hellevatorLoopEnabled']);
}

// Döngü çapası: döngünün BAŞLADIĞI an. Admin "şimdi baştan başlat" derse buraya now yazılır.
function getHellevatorCycleAnchor(PDO $db, int $now): int
{
	$raw = sfSettingGet($db, 'hellevator_cycle_anchor', null);
	$anchor = ($raw !== null) ? (int) $raw : 0;
	if ($anchor <= 0) {
		// İlk kurulum: çapa YOK. settings.php'deki event başlangıcını çapa kabul et ki
		// mevcut event ortada kesilmesin; o da yoksa şimdiyi kullan.
		$anchor = parseHellevatorTimestamp($GLOBALS['hellevatorEventStart'] ?? 0, $now);
		if ($anchor <= 0) {
			$anchor = $now;
		}
		sfSettingSet($db, 'hellevator_cycle_anchor', (string) $anchor);
	}
	return $anchor;
}

/**
 * DÖNGÜ PENCERESİ — [döngüIndeksi, döngüBaşı, açıkBitiş, **claimBitiş**, döngüUzunluğu]
 *
 * ★★ 2026-07-26 DÜZELTME (kullanıcı bildirimi): döngü ÜÇ FAZLIDIR ve claim penceresi
 *    cooldown'un İÇİNDEN kesilmez, kendi başına bir fazdır:
 *
 *        │◄── 25 gün AÇIK ──►│◄── 14 gün ÖDÜL ALMA ──►│◄──── 40 gün COOLDOWN ────►│
 *        ▲                    ▲                        ▲                          ▲
 *      start                 end                   claimEnd                 sıradaki start
 *
 *    ⇒ döngü uzunluğu = açık + claim + cooldown = 25 + 14 + 40 = **79 gün**
 *
 *    ÖNCEDEN `cycleLen = açık + cooldown` (65 gün) idi ve 14 günlük claim penceresi
 *    cooldown'un ilk 14 gününe biniyordu → cooldown fiilen 26 gün oluyordu ve
 *    "kapanış" ile "ödül alma" aynı şey sanılıyordu. Kullanıcının tarifi:
 *    *"40 gün bekliyorlar geri sayım var, 40 günün sonunda 25 günlüğüne açık oluyor,
 *      bittikten sonra 14 günlük ödül geri sayımı başlıyor ve tekrar 40 güne geçiliyor."*
 */
/**
 * Faz gün sayıları — DB (sf_settings) settings.php'yi EZER.
 *
 * ★ NEDEN: mini yönetim paneli (Faz 10 · N-2) gün sayılarını settings.php'yi düzenlemeden
 *   değiştirebilsin. Anahtarlar: `hellevator_open_days` · `hellevator_claim_days` ·
 *   `hellevator_cooldown_days`. Boş/yoksa settings.php varsayılanı kullanılır.
 *
 * @return array{open:int,claim:int,cooldown:int} gün cinsinden
 */
function getHellevatorPhaseDays(?PDO $db = null): array
{
	$read = static function (string $key, $fallback, int $min, int $max) use ($db): int {
		$v = null;
		if ($db instanceof PDO) {
			$raw = sfSettingGet($db, $key, null);
			if ($raw !== null && $raw !== '' && preg_match('/^\d+$/', (string) $raw)) {
				$v = (int) $raw;
			}
		}
		if ($v === null) {
			$v = (int) $fallback;
		}
		return max($min, min($max, $v));
	};
	return [
		'open' => $read('hellevator_open_days', $GLOBALS['hellevatorOpenDays'] ?? 25, 1, 365),
		'claim' => $read('hellevator_claim_days', $GLOBALS['hellevatorClaimDays'] ?? 14, 0, 365),
		'cooldown' => $read('hellevator_cooldown_days', $GLOBALS['hellevatorCooldownDays'] ?? 40, 0, 365),
	];
}

/**
 * Bir zaman damgasina TAKVIM gunu ekler (yapilandirilmis zaman diliminde).
 *
 * ⛔ NEDEN `+ $gun * 86400` DEGIL (D-153):
 *   `$timezone` = `Europe/Budapest` → DST'li. Sabit 86400 sn adimlariyla ilerlemek
 *   yaz/kis saati gecisi asildiginda olayin DUVAR SAATINI 1 saat kaydiriyor.
 *   Olculdu (capa 2026-03-01 20:00, 35 gunluk dongu):
 *       dongu 0 → 20:00 CET · dongu 1..6 → **21:00 CEST** · dongu 7 → 20:00 CET
 *   Kullanici belirtisi: *"Hellevator event_end ~1 saat kayiyor."*
 *   Takvimle eklendiginde 8 dongunun 8'i de 20:00'da kaliyor.
 */
function hellevatorAddDays(int $ts, int $days): int
{
	if ($days === 0) {
		return $ts;
	}
	$tzId = isset($GLOBALS['timezone']) ? (string) $GLOBALS['timezone'] : 'UTC';
	try {
		$tz = new DateTimeZone($tzId);
	} catch (Exception $e) {
		return $ts + ($days * 86400); // gecersiz tz → eski davranis
	}
	$d = (new DateTimeImmutable('@' . $ts))->setTimezone($tz)->modify(($days >= 0 ? '+' : '-') . abs($days) . ' days');
	return $d === false ? $ts + ($days * 86400) : $d->getTimestamp();
}

function getHellevatorCycleWindow(PDO $db, int $now): array
{
	$__d = getHellevatorPhaseDays($db);
	$openLen = $__d['open'] * 86400;
	$claimLen = $__d['claim'] * 86400;
	$coolLen = $__d['cooldown'] * 86400;
	$cycleLen = max(1, $openLen + $claimLen + $coolLen);
	$cycleDays = max(1, $__d['open'] + $__d['claim'] + $__d['cooldown']);
	$anchor = getHellevatorCycleAnchor($db, $now);

	/* Dongu indeksi: once ucuz bolmeyle TAHMIN, sonra takvimle DUZELT.
	   DST yuzunden gercek dongu uzunlugu 1 saat oynayabildigi icin bolme tek
	   basina sinirda yanlis dongu secebiliyor; asagidaki iki dongu en fazla
	   birkac adim doner. */
	$idx = ($now > $anchor && $cycleLen > 0) ? (int) floor(($now - $anchor) / $cycleLen) : 0;
	if ($idx < 0) {
		$idx = 0; // çapa gelecekteyse ilk döngü kabul et
	}
	$guard = 0;
	while ($guard++ < 1000 && hellevatorAddDays($anchor, ($idx + 1) * $cycleDays) <= $now) {
		$idx++;
	}
	$guard = 0;
	while ($guard++ < 1000 && $idx > 0 && hellevatorAddDays($anchor, $idx * $cycleDays) > $now) {
		$idx--;
	}

	$cycleStart = hellevatorAddDays($anchor, $idx * $cycleDays);
	$openEnd    = hellevatorAddDays($cycleStart, $__d['open']);
	$claimEnd   = hellevatorAddDays($cycleStart, $__d['open'] + $__d['claim']);
	/* ⚠️ `$cycleLen` NOMINAL saniye olarak donmeye devam ediyor: cagiranlar bunu
	      yalniz "sonraki dongu" onizlemesi icin kullaniyor (`+ $cycleLen`), ve o
	      onizleme bir sonraki istekte `$idx` ilerleyince zaten takvime oturuyor. */
	return [$idx, $cycleStart, $openEnd, $claimEnd, $cycleLen];
}

/**
 * Hangi fazdayız + o fazın bitişi. TEK KAYNAK: req.php, menu ve admin panel aynı yeri kullanır.
 *
 * @return array{phase:string,ends:int,start:int,end:int,claimEnd:int,nextStart:int}
 *   phase: 'cooldown' (açılış bekleniyor) · 'open' · 'claim' (ödül alma) · 'off' (döngü kapalı)
 */
function getHellevatorPhase(int $now, ?PDO $db = null): array
{
	if (!($db instanceof PDO) || !isHellevatorLoopEnabled($db)) {
		// Döngü kapalı: sabit tarihlerle çalış (settings.php'deki start/end).
		[$start, $end, , $claimEnd] = getHellevatorTiming($now, $db);
		$phase = ($now < $start) ? 'cooldown' : (($now < $end) ? 'open' : (($now < $claimEnd) ? 'claim' : 'off'));
		$ends = ($phase === 'cooldown') ? $start : (($phase === 'open') ? $end : (($phase === 'claim') ? $claimEnd : 0));
		return ['phase' => $phase, 'ends' => $ends, 'start' => $start, 'end' => $end,
			'claimEnd' => $claimEnd, 'nextStart' => $start];
	}
	[, $cycleStart, $openEnd, $claimEnd, $cycleLen] = getHellevatorCycleWindow($db, $now);
	if ($now < $cycleStart) {
		// Çapa gelecekte: ilk açılış bekleniyor.
		return ['phase' => 'cooldown', 'ends' => $cycleStart, 'start' => $cycleStart, 'end' => $openEnd,
			'claimEnd' => $claimEnd, 'nextStart' => $cycleStart];
	}
	if ($now < $openEnd) {
		return ['phase' => 'open', 'ends' => $openEnd, 'start' => $cycleStart, 'end' => $openEnd,
			'claimEnd' => $claimEnd, 'nextStart' => $cycleStart + $cycleLen];
	}
	if ($now < $claimEnd) {
		return ['phase' => 'claim', 'ends' => $claimEnd, 'start' => $cycleStart, 'end' => $openEnd,
			'claimEnd' => $claimEnd, 'nextStart' => $cycleStart + $cycleLen];
	}
	// COOLDOWN: sıradaki döngünün açılışına geri sayım.
	return ['phase' => 'cooldown', 'ends' => $cycleStart + $cycleLen, 'start' => $cycleStart + $cycleLen,
		'end' => $openEnd + $cycleLen, 'claimEnd' => $claimEnd + $cycleLen,
		'nextStart' => $cycleStart + $cycleLen];
}

function getHellevatorTiming(int $now, ?PDO $db = null): array
{
	$defaultStart = $now - 86400;
	$defaultEnd = $now + (365 * 24 * 3600);

	if ($db instanceof PDO && isHellevatorLoopEnabled($db)) {
		// DÖNGÜ MODU: settings.php'deki sabit start/end YOK SAYILIR.
		[, $cycleStart, $cycleOpenEnd, $cycleClaimEnd, $cycleLen] = getHellevatorCycleWindow($db, $now);
		// ÜÇ FAZ: açık → ödül alma (claim) → cooldown. Claim penceresi de kapandıysa SIRADAKİ
		// event'in tarihleri gönderilir; aksi hâlde client'ın geri sayacağı GELECEK bir tarih
		// olmuyor ve şehir haritasındaki cooldown rozeti (pentagram + "35D 2:03:26") çizilmiyor.
		// ⚠️ Claim penceresi BOYUNCA eski tarihler korunmalı — yoksa ödül claim'i bozulur.
		if ($now >= $cycleClaimEnd) {
			$cycleStart += $cycleLen;
			$cycleOpenEnd += $cycleLen;
		}
		$start = $cycleStart;
		$end = $cycleOpenEnd;
	} else {
		$start = parseHellevatorTimestamp($GLOBALS['hellevatorEventStart'] ?? 0, $defaultStart);
		$end = parseHellevatorTimestamp($GLOBALS['hellevatorEventEnd'] ?? 0, $defaultEnd);
	}
	if ($end <= $start) {
		$end = $defaultEnd;
	}

	$resetHours = max(1, (int) ($GLOBALS['hellevatorResetHours'] ?? 24));
	// gttime field 3 controls the town portal/hellevator appearance in client.
	$styleId = max(0, (int) ($GLOBALS['hellevatorGttimeStyle'] ?? 1));

	$cycle = $resetHours * 3600;
	// Event bittikten sonra ödül alma penceresi N gün daha açık kalır.
	// ⚠️ Gün sayısı DB'den (sf_settings) EZİLEBİLİR — yönetim paneli için (getHellevatorPhaseDays).
	$claimDays = getHellevatorPhaseDays($db)['claim'];
	$visibilityEnd = $end + ($claimDays * 24 * 3600);

	return [$start, $end, $styleId, $visibilityEnd];
}

/**
 * AYLIK HONOR SIFIRLAMASI — otomatik çalıştırıcı  (G-2, 2026-08-02)
 *
 * ⚠️ Manuel sıfırlama ZATEN VARDI (`menu/sections/admin/events.php`, "RESET" onaylı).
 *    Eksik olan otomatik aylık tetikleme ve aç/kapat düğmesiydi — bu fonksiyon onu ekliyor.
 *
 * Anahtarlar (`sf_settings`):
 *   · `honor_auto_reset`  — "1" ise otomatik çalışır. VARSAYILAN KAPALI ("0").
 *   · `honor_last_reset`  — son sıfırlamanın zaman damgası (manuel sıfırlama da yazıyor).
 *
 * ⚠️ AY KARŞILAŞTIRMASI, "30 gün geçti mi" DEĞİL: yapılandırılmış zaman diliminde
 *    `Y-m` değişince tetiklenir. Böylece her ayın 1'inde 00:00'da sıfırlanır ve
 *    D-153'teki DST tuzağına düşülmez (86400 aritmetiği duvar saatini kaydırıyordu).
 *
 * ⚠️ İlk çalıştırmada (`honor_last_reset` boşsa) SIFIRLAMA YAPMAZ — yalnız içinde
 *    bulunulan ayı işaretler. Aksi hâlde özellik açılır açılmaz herkesin onuru
 *    beklenmedik şekilde sıfırlanırdı.
 *
 * @return bool gerçekten sıfırlama yapıldıysa true
 */
function sf_maybe_reset_monthly_honor(PDO $db, ?int $now = null): bool
{
	static $checked = false;
	if ($checked) {
		return false;
	}
	$checked = true;

	if ((string) sfSettingGet($db, 'honor_auto_reset', '0') !== '1') {
		return false; // özellik kapalı
	}

	$now = $now ?? (int) ($GLOBALS['CURRTIME'] ?? time());
	$tzId = isset($GLOBALS['timezone']) ? (string) $GLOBALS['timezone'] : 'UTC';
	try {
		$tz = new DateTimeZone($tzId);
	} catch (Exception $e) {
		$tz = new DateTimeZone('UTC');
	}
	$buAy = (new DateTimeImmutable('@' . $now))->setTimezone($tz)->format('Y-m');

	$lastRaw = sfSettingGet($db, 'honor_last_reset', null);
	if ($lastRaw === null || $lastRaw === '' || (int) $lastRaw <= 0) {
		// İlk kurulum: sıfırlama YAPMA, yalnız ayı işaretle.
		sfSettingSet($db, 'honor_last_reset', (string) $now);
		return false;
	}
	$sonAy = (new DateTimeImmutable('@' . (int) $lastRaw))->setTimezone($tz)->format('Y-m');
	if ($sonAy === $buAy) {
		return false; // bu ay zaten sıfırlanmış
	}

	try {
		$affected = (int) $db->query('SELECT COUNT(*) FROM players WHERE honor <> 1000')->fetchColumn();
		$db->exec('UPDATE players SET honor = 1000 WHERE honor <> 1000');
		sfSettingSet($db, 'honor_last_reset', (string) $now);
		if (function_exists('sf_log_game_event')) {
			sf_log_game_event('honor.auto_reset', ['players' => $affected, 'month' => $buAy]);
		}
		return true;
	} catch (Throwable $e) {
		// Sıfırlama başarısızsa işareti YAZMA ki sonraki istekte tekrar denensin.
		if (function_exists('sf_log_game_event')) {
			sf_log_game_event('honor.auto_reset_failed', ['message' => $e->getMessage()]);
		}
		return false;
	}
}
