<?php
// ═══════════════════════════════════════════════════════════════════════════════
//  LEGENDARY DUNGEON  (client içi adı: "DoT" / IADungeon)
// ═══════════════════════════════════════════════════════════════════════════════
//  Bu dosya, Legendary Dungeon'ın SUNUCU tarafını taşır. Kaynakta hiç yoktu;
//  client (15.200) ise özelliği TAM destekliyor.
//
//  PROTOKOL (client binary'sinden çıkarıldı — res/sfgame3/Build/*.data.gz):
//    Sunucu → client paketleri : iadungeontime, iadungeon (IADUNGEONSAVE), iamap,
//                                iamerchant, iausedbuffs, iadungeonsoulstones,
//                                iadungeon20cost, iadungeonstats,
//                                iadungeonstatstotal
//    Ultimate çoklu ödülleri `tempitems(N):` ile gider: her kayıt geçici slot
//    + normal 12 eşya alanı olmak üzere tam 13 long'dur.
//    Client → sunucu act'leri  : IADungeonStart, IADungeonInteract, IADungeonEnd,
//                                IADungeonGetLife, IADungeonMerchantBuy,
//                                IADungeonDebuffMerchantBuy,
//                                IADungeonSelectGemOfFate, IADungeonLastTry
//    Eski `IADungeonSelectSoulStone` adı geriye uyumlu takma ad olarak kabul edilir.
//
//  ⚠️ DoT `unlockfeature` İLE AÇILMAZ. Client'ın UnlockType enum'unda DoT yok
//     (MirrorShards/PetNest/ShadowDungeon/MirrorCompleted/Fort/ShadowDungeons/
//     TutorialItem). Görünürlük yalnızca `iadungeontime` penceresinden gelir.
//
//  Bu dosya portal, mod seçimi, 100 odalı koşu, savaş/kapı/özel oda akışı,
//  Kader Taşları, lütuf/lanetler ve gerçek envanter ödüllerini birlikte yönetir.
// ═══════════════════════════════════════════════════════════════════════════════

// `iadungeontime` alan düzeni — ORİJİNAL SUNUCUDAN DOĞRULANDI (.claude/30.701ALL.har):
//     iadungeontime:4/1781884800/1782676800/1782763200
//     {tema}/{açılış}/{kapanış}/{kapanış+ek süre}
// Gerçek S&F penceresi: 2026-06-19 16:00 UTC → 2026-06-28 20:00 UTC (9g 4s açık),
// ardından 1 gün "grace" (başlanmış koşuyu bitirme/ödül alma süresi).

// `sfSettingGet/Set` (sf_settings deposu) sf/eventcore.php'de TEK yerde tanımlı.
// Burada function_exists ile İKİNCİ bir kopya tutuluyordu; include sırası ters olunca
// "Cannot redeclare sfSettingGet()" fatal'i veriyordu (2026-07-20'de yaşandı).
// Kopya yerine doğrudan bağımlılık: require_once hem sırayı önemsizleştirir hem de
// çift tanım ihtimalini tamamen ortadan kaldırır.
require_once __DIR__ . '/eventcore.php';
require_once __DIR__ . '/rewards.php';

/**
 * Legendary Dungeon açık mı? settings.php varsayılanı, DB (sf_settings) ile ezilebilir.
 * Admin event paneli `dot_enabled` anahtarını yazar.
 */
function isDotEnabled(PDO $db): bool
{
	$override = sfSettingGet($db, 'dot_enabled', null);
	if ($override !== null && $override !== '') {
		return $override === '1';
	}
	return !empty($GLOBALS['dotEnabled']);
}

/**
 * Döngü modu açık mı? (Hellevator ile aynı mimari: sabit tarih yerine sonsuz döngü.)
 */
function isDotLoopEnabled(PDO $db): bool
{
	$override = sfSettingGet($db, 'dot_loop_enabled', null);
	if ($override !== null && $override !== '') {
		return $override === '1';
	}
	return !empty($GLOBALS['dotLoopEnabled']);
}

/**
 * Döngü çapası: döngünün BAŞLADIĞI an. Admin "şimdi baştan başlat" derse buraya now yazılır.
 */
function getDotCycleAnchor(PDO $db, int $now): int
{
	$raw = sfSettingGet($db, 'dot_cycle_anchor', null);
	$anchor = ($raw !== null) ? (int) $raw : 0;
	if ($anchor <= 0) {
		$anchor = max(0, (int) ($GLOBALS['dotEventStart'] ?? 0));
		if ($anchor <= 0) {
			$anchor = $now;
		}
		sfSettingSet($db, 'dot_cycle_anchor', (string) $anchor);
	}
	return $anchor;
}

/**
 * Admin panelinden değiştirilebilen Legendary Dungeon faz uzunlukları.
 * Grace ayrı bir fazdır; cooldown'dan düşülmez. Döngü sırası:
 * OPEN -> GRACE -> COOLDOWN -> yeni event.
 *
 * @return array{open:int,grace_hours:int,cooldown:int}
 */
function getDotPhaseLengths(?PDO $db = null): array
{
	$read = static function (string $key, int $fallback, int $min, int $max) use ($db): int {
		$value = $fallback;
		if ($db instanceof PDO) {
			$raw = sfSettingGet($db, $key, null);
			if ($raw !== null && preg_match('/^\d+$/', (string) $raw)) $value = (int) $raw;
		}
		return max($min, min($max, $value));
	};
	return [
		'open' => $read('dot_open_days', (int) ($GLOBALS['dotOpenDays'] ?? 10), 1, 365),
		'grace_hours' => $read('dot_grace_hours', (int) ($GLOBALS['dotGraceHours'] ?? 24), 0, 8760),
		'cooldown' => $read('dot_cooldown_days', (int) ($GLOBALS['dotCooldownDays'] ?? 80), 0, 365),
	];
}

/**
 * `iadungeontime` için [tema, açılış, kapanış, kapanış+grace] döndürür.
 *
 * Kapalıyken de gönderilir (orijinal sunucu da böyle yapıyor): açılış GELECEKTEyse
 * client "The Legendary Dungeon will open soon!" (dot_coming_soon), tamamen
 * geçmişse "already closed" (dot_too_late) gösterir.
 */
/** Geçerli IADungeonType değerleri — `dot_themes.json`daki `iaDungeonType` ile aynı. */
const DOT_VALID_TYPES = [1, 2, 3, 4];

/** Admin panelinden yönetilebilen tema adları (client `dot_subtitle_*` metinleri). */
const DOT_TYPE_LABELS = [
	1 => 'Diabolical Company Party (treat)',
	2 => 'Lord of the Things (gloria)',
	3 => 'Fantastic Legendaries (wizard)',
	4 => 'Shady Birthday Bash (birthday)',
];

/**
 * `sf_settings` geçersiz kılması — panelden değiştirilebilsin diye.
 * Satır yoksa `settings.php`teki değer geçerli kalır (dosyaya DOKUNULMAZ).
 * `dotEnabled()` zaten bu deseni kullanıyordu; burada tek yardımcıya toplandı.
 */
function dotAdminSetting(?PDO $db, string $key, $default)
{
	if (!($db instanceof PDO) || !function_exists('sfSettingGet')) return $default;
	$v = sfSettingGet($db, $key, null);
	return ($v === null || $v === '') ? $default : $v;
}

function getDotTiming(int $now, ?PDO $db = null): array
{
	/* ★★★ IADungeonType — **1=treat 2=gloria 3=wizard 4=birthday** (D-185).
	 *
	 * ⚠️ BURASI D-168'DE GÖZDEN KAÇMIŞTI. Eski hâli `[2,4,6,8]` kabul edip gerisini
	 * 4'e zorluyordu; bunlar enum okuyucusunun 2× katladığı sahte değerlerdi
	 * (2/4/6/8 ÷ 2 = 1/2/3/4). Sonuç sessizdi: panelden treat(1) ya da wizard(3)
	 * seçilse bile birthday açılırdı. `dot_themes.json`daki `iaDungeonType` ve
	 * oyun-içi doğrulama (type 4 → "Shady Birthday Bash") 1..4'ü kanıtlıyor.
	 *
	 * Tema adları (client `dot_subtitle_*`):
	 *   1 treat    — Diabolical Company Party
	 *   2 gloria   — Lord of the Things
	 *   3 wizard   — Fantastic Legendaries and Where to Find Them
	 *   4 birthday — Shady Birthday Bash
	 */
	$type = (int) dotAdminSetting($db, 'dot_type', (int) ($GLOBALS['dotType'] ?? 4));
	if (!in_array($type, DOT_VALID_TYPES, true)) {
		$type = 4; // birthday — oyun-içi doğrulanmış
	}
	$phaseLengths = getDotPhaseLengths($db);
	$graceSeconds = $phaseLengths['grace_hours'] * 3600;

	if ($db instanceof PDO && isDotLoopEnabled($db)) {
		// DÖNGÜ MODU: settings.php'deki sabit start/end YOK SAYILIR.
		$openLen = $phaseLengths['open'] * 86400;
		$coolLen = $phaseLengths['cooldown'] * 86400;
		$cycleLen = max(1, $openLen + $graceSeconds + $coolLen);
		$anchor = getDotCycleAnchor($db, $now);
		$idx = (int) floor(($now - $anchor) / $cycleLen);
		if ($idx < 0) {
			$idx = 0; // çapa gelecekteyse ilk döngü kabul et
		}
		$start = $anchor + ($idx * $cycleLen);
		$end = $start + $openLen;
		// Grace penceresi de bittiyse SIRADAKİ döngüyü göster ki client geri sayabilsin
		// (Hellevator D-24 dersi: geri sayım GELECEK bir başlangıç tarihi ister).
		if ($now >= $end + $graceSeconds) {
			$start += $cycleLen;
			$end += $cycleLen;
		}
	} else {
		// Panelden verilen pencere `settings.php`teki sabiti geçersiz kılar (D-185).
		$start = max(0, (int) dotAdminSetting($db, 'dot_start', (int) ($GLOBALS['dotEventStart'] ?? 0)));
		$end = max(0, (int) dotAdminSetting($db, 'dot_end', (int) ($GLOBALS['dotEventEnd'] ?? 0)));
	}

	if ($end <= $start) {
		// Bozuk ayar: özelliği açmak yerine KAPALI kabul et (Hellevator'daki
		// "365 gün açılır" tuzağının tersi — burada güvenli taraf kapalıdır).
		$start = 0;
		$end = 0;
	}

	return [$type, $start, $end, ($end > 0 ? $end + $graceSeconds : 0)];
}

/**
 * Admin ve oyun motorunun kullandığı tek Legendary Dungeon faz görünümü.
 *
 * @return array{phase:string,ends:int,start:int,end:int,graceEnd:int,nextStart:int,type:int}
 */
function getDotPhase(int $now, ?PDO $db = null): array
{
	[$type, $start, $end, $graceEnd] = getDotTiming($now, $db);
	$loop = $db instanceof PDO && isDotLoopEnabled($db);
	$enabled = $db instanceof PDO ? isDotEnabled($db) : !empty($GLOBALS['dotEnabled']);
	$lengths = getDotPhaseLengths($db);
	$cycleLen = ($lengths['open'] + $lengths['cooldown']) * 86400
		+ ($lengths['grace_hours'] * 3600);

	if (!$enabled) $phase = 'disabled';
	elseif ($start <= 0 || $end <= $start) $phase = 'off';
	elseif ($now < $start) $phase = 'cooldown';
	elseif ($now < $end) $phase = 'open';
	elseif ($now < $graceEnd) $phase = 'grace';
	else $phase = $loop ? 'cooldown' : 'off';

	$ends = match ($phase) {
		'open' => $end,
		'grace' => $graceEnd,
		'cooldown' => $start,
		default => 0,
	};
	$nextStart = $loop
		? (($start > $now) ? $start : $start + max(1, $cycleLen))
		: $start;

	return compact('phase', 'ends', 'start', 'end', 'graceEnd', 'nextStart', 'type');
}

/**
 * Şu an dungeon'a GİRİLEBİLİR mi (grace hariç, sadece açık pencere)?
 */
function isDotOpen(PDO $db, int $now): bool
{
	if (!isDotEnabled($db)) {
		return false;
	}
	[, $start, $end] = getDotTiming($now, $db);
	return ($start > 0 && $now >= $start && $now < $end);
}

/** Açık pencere kapandıktan sonra yalnız mevcut koşuların sürdüğü dönem. */
function isDotGrace(PDO $db, int $now): bool
{
	return getDotPhase($now, $db)['phase'] === 'grace';
}

// ═══════════════════════════════════════════════════════════════════════════════
//  FAZ 2 — DUNGEON DURUMU, HARİTA ÜRETİMİ, PAKETLER
// ═══════════════════════════════════════════════════════════════════════════════

// ═══════════════════════════════════════════════════════════════════════════════
//  ★★★ 2026-08-10 — TÜM BU SABİTLER 2 KAT YANLIŞTI (bkz. DECISIONS D-168)
//
//  `scratchpad/il2cpp_meta.php` enum sabitlerini İŞARETSİZ okuyordu; oysa int32
//  tabanlı enum'lar ECMA **işaretli/zigzag** kodlamada saklanıyor (bayt 02 → 1).
//  Tablo kendi içinde tutarlı göründüğü için (0,2,4,6…) fark edilmedi.
//
//  YAKALANMA BİÇİMİ: client'ın `EnterDungeonAction.DoExecute` gövdesi `Status`'ü
//  **1 / 10-12 / 100** ile karşılaştırıyor. Biz `status=2` gönderiyorduk — bu
//  DEĞER ENUM'DA HİÇ YOK. Client tanımsız dala düşüyor, hiçbir şey olmuyordu.
//  ⇒ "ENTER'a basınca bir şey olmuyor" bugunun KÖK NEDENİ buydu.
//
//  Bağımsız doğrulamalar:
//   · `$dotType = 4` gönderiyorduk, ekranda "Shady Birthday Bash" çıkıyordu.
//     Düzeltilmiş tabloda IADungeonType.Birthday = 4 ✓ (D-167'deki açık soru kapandı)
//   · DungeonStep.Special_* = 301..327, `dot/specialroom01..26` asset adlarıyla
//     birebir örtüşüyor (301 ↔ specialroom01) ✓
//   · DungeonInteractionType bit bayrakları tutarlı: GoLeft|WithKey = 1|4 = 5 ✓
// ═══════════════════════════════════════════════════════════════════════════════

// ── DungeonStep — client enum, ZIGZAG okuma (kanıt: specialroom asset adları) ──
const DOT_STEP_NONE            = 0;
const DOT_STEP_MONSTER         = 1;
const DOT_STEP_MONSTER_WEAK    = 2;
const DOT_STEP_MONSTER_STRONG  = 3;
const DOT_STEP_MINIBOSS        = 4;
const DOT_STEP_BOSS            = 5;
const DOT_STEP_TRAP            = 50;
const DOT_STEP_CONTAINER       = 100;
const DOT_STEP_EMPTY           = 200;
const DOT_STEP_STAIRS          = 250;
// Special_* = 300 + `dot/specialroomNN` asset numarası.
const DOT_STEP_SPECIAL_FIRST   = 301;
const DOT_STEP_SPECIAL_LAST    = 327;
const DOT_STEP_SPECIAL_MERCHANT       = 315;
const DOT_STEP_SPECIAL_DEBUFFMERCHANT = 323;
const DOT_STEP_LOOT_ITEM       = 900;
const DOT_STEP_LOOT_GOLD       = 901;
const DOT_STEP_RECEIVE_BUFF    = 902;
const DOT_STEP_LOOT_LUCKY_COINS = 903;
const DOT_STEP_LOOT_GEM_OF_FATE = 904;
const DOT_STEP_CHANGE_HEALTH   = 905;
const DOT_STEP_LOOT_SOULS      = 906;
const DOT_STEP_LOOT_METAL      = 907;
const DOT_STEP_LOOT_ARCANE     = 908;
const DOT_STEP_LOOT_HOURGLASS  = 909;
const DOT_STEP_BLOCKED         = 1000;  // tuğlayla örülü — geçilmez, diğer kapıya zorlar
const DOT_STEP_DARK            = 1001;  // "?" — arkası bilinmiyor
const DOT_STEP_DOOR_SPECIAL    = 1006;  // özel oda kapısı (ShopSign vb.)
const DOT_STEP_DOOR_LOCKED     = 1002;
const DOT_STEP_DOOR_LOCKED_HALF   = 1003;
const DOT_STEP_DOOR_LOCKED_EPIC   = 1004;
const DOT_STEP_DOOR_LOCKED_DOUBLE = 1005;
const DOT_STEP_DOOR_HP         = 1007;
const DOT_STEP_DOOR_CURSE      = 1008;
const DOT_STEP_DOOR_MERCHANT   = 1009;

/**
 * ⚠️ GÖNDERİLMEMESİ GEREKEN ÖZEL ODA NUMARALARI — asset yok = SESSİZ SONSUZ LOADING.
 * `dot/specialroomNN` klasöründe 06 · 10 · 13 · 18 · 20 · 27 YOK:
 *   306 Water · 310 Lantern_Monster · 313 Balrog · 320 TV · 327 Empire
 *   318 → client enum'unda BÖYLE BİR ÜYE YOK (317'den 319'a atlıyor); hem
 *        asset'i hem tanımı olmadığı için burada tutuluyor.
 * Balrog zaten yalnız "Lord of the Things" temasına ait.
 * Harness bu listeyi dosya sisteminden yeniden türetip kilitliyor.
 */
// Client CreateRoom uses dedicated WaterRoom/SpecialMonsterRoom classes for
// 306/310/313/320; no specialroomNN folder is required. Step 318 is a real enum
// hole. Step 327 renders an untranslated [dot_misc_9] placeholder in client
// 15.200, so both remain suppressed.
const DOT_SPECIAL_MISSING = [318, 327];

/**
 * Üretime GİREBİLECEK özel oda tipleri.
 *
 * Kural: `Special_* = 300 + specialroomNN`; asset'i olmayan HİÇBİR tip buraya
 * giremez (`DOT_SPECIAL_MISSING`). Liste `$dotSpecialRooms` ile daraltılabilir —
 * bir oda tipi oyun-içi sorun çıkarırsa tek satırla devre dışı bırakmak için.
 *
 * ⚠️ Bazı özel odalar TEMAYA özgü içerik barındırıyor (araştırma §8.2: Pigs ve
 * Rainbow "Diabolical Company Party"ye ait). Asset'leri paylaşımlı olduğu için
 * teknik olarak her temada çiziliyorlar; yanlış temada tuhaf durmasınlar diye
 * varsayılan havuzun DIŞINDA bırakıldılar.
 */
function dotSpecialRoomPool(int $themeType = 0): array
{
	static $cache = [];
	if (isset($cache[$themeType])) return $cache[$themeType];
	$default = [
		306, // Water room uses the dedicated WaterRoom client class (WebGL verified).
		301, // Hayat Pınarı — %25 can (+ mavi varyantı lanetleri siler)
		302, // Delik
		303, // Kaya yığını (taş)
		304, // Lav zemin — sabit %10 can
		305, // Zindan Anlatıcısı — çay: %25 can + lütuf
		307, // Dilek Kuyusu — 1 sikke → destansı eşya/lütuf
		308, // Taş-Kağıt-Makas
		309, // Kanalizasyon — yıkanmış destansı eşya
		311, // Değişim Odası
		312, // Mezar
		314, // Odun yığını
		315, // Anahtar Ustası dükkânı
		316, // Çarkıfelek
		317, // Örümcek ağı
		321, // Ruh banyosu
		322, // Arcane mağarası
		323, // Lanet tüccarı
		326, // Müzayede
	];
	// Client asset'i bulunan tema odalari. Fight odalarinin monster ID'si harita
	// uretilirken tema havuzundan ayrica atanir.
	$themeExtras = [
		1 => [310, 313, 324, 325], // Treat: Lantern, Balrog, Rainbow + Pigs
		4 => [319, 320],           // Birthday: Beta + TV
	];
	if ($themeType === 0) {
		foreach ($themeExtras as $extra) $default = array_merge($default, $extra);
	} elseif (isset($themeExtras[$themeType])) {
		$default = array_merge($default, $themeExtras[$themeType]);
	}
	$want = $GLOBALS['dotSpecialRooms'] ?? $default;
	if (!is_array($want) || !$want) $want = $default;
	$pool = array_values(array_unique(array_filter($want, static fn($id) =>
		(int) $id >= DOT_STEP_SPECIAL_FIRST && (int) $id <= DOT_STEP_SPECIAL_LAST
		&& !in_array((int) $id, DOT_SPECIAL_MISSING, true))));
	if (!$pool) $pool = [DOT_STEP_SPECIAL_MERCHANT];   // en kötü ihtimalle tek güvenli oda
	return $cache[$themeType] = $pool;
}

// ── DungeonStatus — ZIGZAG (KANIT: EnterDungeonAction.DoExecute'un sabitleri) ──
// CanExecute = (Status != 0). Status geçersizse ENTER sessizce hiçbir şey yapmaz.
const DOT_STATUS_NONE      = 0;
const DOT_STATUS_DECISION  = 1;    // kapı seçimi bekleniyor
const DOT_STATUS_STEP1     = 10;
const DOT_STATUS_STEP2     = 11;
const DOT_STATUS_STEP3     = 12;
const DOT_STATUS_ROOM_DONE = 100;
const DOT_STATUS_DEAD      = 101;
const DOT_STATUS_COMPLETED = 102;

// ── ContainerType — ZIGZAG ──────────────────────────────────────────────────────
const DOT_CONTAINERS = [0, 1, 2, 100, 101, 102, 200, 201, 202, 300, 301, 400, 500, 600, 601];

// ── DungeonTrap — ZIGZAG: 1..9 (Spear, Pendulum, Bucket, Beartrap, Cleaver,
//    Hammer, Tripwire, Woodspear, Shark) ─────────────────────────────────────────
const DOT_TRAP_FIRST = 1;
const DOT_TRAP_LAST  = 9;

/**
 * ── DungeonBuffType — ⚠️ BU ENUM **HAM** OKUNUR, ZIGZAG DEĞİL ────────────────────
 * Temel tipi 1 bayt (`LatestBuffType` model alanı `i64.store8` ile yazılıyor), ve
 * 1 baytlık enum'lar ham saklanıyor. Ham baytlarla ölçüldü: 01..08 ve 65..69.
 *   Lütuflar 1-8 : Greed · OneHitWonder · Masquerade · TrapDefuser · Crowbar ·
 *                  Magnet · Potion · HealOverTime
 *   Lanetler 101-105 : BrokenArmor · Poisoned · OpenShoelace · Modesty · TwoLeftHands
 * 8 lütuf + 5 lanet sayısı araştırma dosyasıyla birebir uyuşuyor
 * (`Shakes and Fidget_ Legendary Dungeon Analizi.md` §7).
 * Sandık açılışında buff ikonu, yükselme animasyonu ve aktif yuva WebGL'de doğrulandı.
 */
const DOT_BUFF_FIRST  = 1;
const DOT_BUFF_LAST   = 8;
const DOT_CURSE_FIRST = 101;
const DOT_CURSE_LAST  = 105;

// DungeonGemOfFateEffect — client enum (signed/zigzag metadata decoding verified).
const DOT_GEM_EFFECT_NONE                    = 0;
const DOT_GEM_EFFECT_KEY_CHANCE              = 1;
const DOT_GEM_EFFECT_FLEE_CHANCE             = 10;
const DOT_GEM_EFFECT_FLEE_DAMAGE             = 11;
const DOT_GEM_EFFECT_FLEE_KEY_CHANCE         = 12;
const DOT_GEM_EFFECT_FLEE_DEBUFF_CHANCE      = 13;
const DOT_GEM_EFFECT_GOLD_AMOUNT             = 20;
const DOT_GEM_EFFECT_GOLD_FIGHTS             = 21;
const DOT_GEM_EFFECT_GOLD_CONTAINERS         = 22;
const DOT_GEM_EFFECT_BUFF_DURATION           = 30;
const DOT_GEM_EFFECT_DEBUFF_DURATION         = 31;
const DOT_GEM_EFFECT_DEBUFF_TIER2_CHANCE     = 32;
const DOT_GEM_EFFECT_MONSTER_DAMAGE          = 40;
const DOT_GEM_EFFECT_MONSTER_BUFF_CHANCE     = 41;
const DOT_GEM_EFFECT_MONSTER_DEBUFF_CHANCE   = 42;
const DOT_GEM_EFFECT_BARREL_BUFF_CHANCE      = 50;
const DOT_GEM_EFFECT_BARREL_BUFF_TIER2       = 51;
const DOT_GEM_EFFECT_HP_DOOR_DAMAGE          = 70;
const DOT_GEM_EFFECT_HP_CHEST_DAMAGE         = 71;
const DOT_GEM_EFFECT_CURSE_DOOR_TIER2        = 80;
const DOT_GEM_EFFECT_CURSE_CHEST_TIER2       = 81;
const DOT_GEM_EFFECT_TRAP_DAMAGE             = 90;
const DOT_GEM_EFFECT_TRAP_DEBUFF_TIER2       = 91;
const DOT_GEM_EFFECT_START_LIFE              = 100;
const DOT_GEM_EFFECT_CONTAINER_EXTRA_BUFF    = 110;
const DOT_GEM_EFFECT_ITEM_CHANCE             = 120;
const DOT_GEM_EFFECT_HEALING_POWER           = 130;

// DungeonGemOfFateGenerationEffect — client enum.
const DOT_GEM_GEN_NONE                = 0;
const DOT_GEM_GEN_WEAKER_MONSTER      = 1;
const DOT_GEM_GEN_STRONGER_MONSTER    = 2;
const DOT_GEM_GEN_MORE_TRAPS          = 3;
const DOT_GEM_GEN_MORE_SPECIAL        = 4;
const DOT_GEM_GEN_MORE_CHESTS         = 5;
const DOT_GEM_GEN_MORE_HP_CHESTS      = 6;
const DOT_GEM_GEN_LESS_HP_CHESTS      = 7;
const DOT_GEM_GEN_MORE_HP_DOORS       = 8;
const DOT_GEM_GEN_LESS_HP_DOORS       = 9;
const DOT_GEM_GEN_MORE_CURSE_CHESTS   = 10;
const DOT_GEM_GEN_LESS_CURSE_CHESTS   = 11;
const DOT_GEM_GEN_MORE_CURSE_DOORS    = 12;
const DOT_GEM_GEN_LESS_CURSE_DOORS    = 13;
const DOT_GEM_GEN_MORE_EMPTY          = 14;
const DOT_GEM_GEN_MORE_CRATES         = 15;
const DOT_GEM_GEN_MORE_CONTAINERS     = 16;
const DOT_GEM_GEN_EPIC_DOORS          = 17;
const DOT_GEM_GEN_AJAR_DOORS          = 18;
const DOT_GEM_GEN_DOUBLE_LOCKED       = 19;
const DOT_GEM_GEN_MORE_UNKNOWN        = 20;
const DOT_GEM_GEN_LESS_UNKNOWN        = 21;
const DOT_GEM_GEN_ALWAYS_TRAPS        = 22;
const DOT_GEM_GEN_ALWAYS_LOCKED       = 23;
const DOT_GEM_GEN_MONSTER_DOORS       = 24;
const DOT_GEM_GEN_NO_EPIC_CHESTS      = 25;
const DOT_GEM_GEN_CURSED_TRAPS        = 26;

/**
 * Server-owned Gems of Fate catalogue.
 * Row layout is exactly what the client parses:
 * [Type, PositiveEffect, PositiveValue, NegativeEffect, NegativeValue, GenEffect].
 *
 * Types 5 and 15 are deliberately not offered: the available public descriptions
 * for those two conflict with each other. Sending a plausible-looking, unmeasured
 * tuple would make the UI promise mechanics the server cannot defend.
 */
function dotGemDefinitions(): array
{
	return [
		1  => [1,  DOT_GEM_EFFECT_NONE, 0, DOT_GEM_EFFECT_MONSTER_DAMAGE, 25, DOT_GEM_GEN_EPIC_DOORS],
		2  => [2,  DOT_GEM_EFFECT_TRAP_DAMAGE, 20, DOT_GEM_EFFECT_NONE, 0, DOT_GEM_GEN_ALWAYS_TRAPS],
		3  => [3,  DOT_GEM_EFFECT_HEALING_POWER, 20, DOT_GEM_EFFECT_DEBUFF_DURATION, 1, DOT_GEM_GEN_NONE],
		4  => [4,  DOT_GEM_EFFECT_MONSTER_DAMAGE, 20, DOT_GEM_EFFECT_ITEM_CHANCE, 25, DOT_GEM_GEN_NONE],
		6  => [6,  DOT_GEM_EFFECT_NONE, 0, DOT_GEM_EFFECT_DEBUFF_TIER2_CHANCE, 20, DOT_GEM_GEN_LESS_UNKNOWN],
		7  => [7,  DOT_GEM_EFFECT_NONE, 0, DOT_GEM_EFFECT_KEY_CHANCE, 15, DOT_GEM_GEN_AJAR_DOORS],
		8  => [8,  DOT_GEM_EFFECT_BARREL_BUFF_CHANCE, 50, DOT_GEM_EFFECT_NONE, 0, DOT_GEM_GEN_CURSED_TRAPS],
		9  => [9,  DOT_GEM_EFFECT_FLEE_DAMAGE, 40, DOT_GEM_EFFECT_FLEE_DEBUFF_CHANCE, 20, DOT_GEM_GEN_NONE],
		10 => [10, DOT_GEM_EFFECT_MONSTER_BUFF_CHANCE, 10, DOT_GEM_EFFECT_NONE, 0, DOT_GEM_GEN_MORE_CURSE_CHESTS],
		11 => [11, DOT_GEM_EFFECT_START_LIFE, 30, DOT_GEM_EFFECT_NONE, 0, DOT_GEM_GEN_NO_EPIC_CHESTS],
		12 => [12, DOT_GEM_EFFECT_BUFF_DURATION, 1, DOT_GEM_EFFECT_BARREL_BUFF_CHANCE, 50, DOT_GEM_GEN_NONE],
		13 => [13, DOT_GEM_EFFECT_FLEE_KEY_CHANCE, 20, DOT_GEM_EFFECT_NONE, 0, DOT_GEM_GEN_ALWAYS_LOCKED],
		14 => [14, DOT_GEM_EFFECT_BARREL_BUFF_TIER2, 40, DOT_GEM_EFFECT_NONE, 0, DOT_GEM_GEN_MORE_CURSE_DOORS],
		16 => [16, DOT_GEM_EFFECT_CONTAINER_EXTRA_BUFF, 20, DOT_GEM_EFFECT_NONE, 0, DOT_GEM_GEN_MORE_UNKNOWN],
		17 => [17, DOT_GEM_EFFECT_HP_DOOR_DAMAGE, 20, DOT_GEM_EFFECT_NONE, 0, DOT_GEM_GEN_MORE_HP_DOORS],
		18 => [18, DOT_GEM_EFFECT_MONSTER_DAMAGE, 20, DOT_GEM_EFFECT_NONE, 0, DOT_GEM_GEN_MONSTER_DOORS],
		19 => [19, DOT_GEM_EFFECT_FLEE_CHANCE, 20, DOT_GEM_EFFECT_DEBUFF_DURATION, 1, DOT_GEM_GEN_NONE],
		20 => [20, DOT_GEM_EFFECT_NONE, 0, DOT_GEM_EFFECT_FLEE_CHANCE, 30, DOT_GEM_GEN_WEAKER_MONSTER],
		21 => [21, DOT_GEM_EFFECT_HP_CHEST_DAMAGE, 20, DOT_GEM_EFFECT_NONE, 0, DOT_GEM_GEN_MORE_HP_CHESTS],
		22 => [22, DOT_GEM_EFFECT_NONE, 0, DOT_GEM_EFFECT_FLEE_DAMAGE, 30, DOT_GEM_GEN_LESS_HP_DOORS],
		23 => [23, DOT_GEM_EFFECT_FLEE_CHANCE, 20, DOT_GEM_EFFECT_NONE, 0, DOT_GEM_GEN_STRONGER_MONSTER],
	];
}

/** Decode a JSON array without leaking malformed legacy state into game logic. */
function dotJsonArray($value): array
{
	if (is_array($value)) return array_values($value);
	$decoded = json_decode((string) $value, true);
	return is_array($decoded) ? array_values($decoded) : [];
}

/** Aggregate either the positive or negative side of selected Gems of Fate. */
function dotGemEffectValue(array $s, int $effect, bool $negative = false): int
{
	$total = 0;
	foreach (dotJsonArray($s['gems'] ?? '[]') as $gem) {
		if (!is_array($gem) || count($gem) < 6) continue;
		$effectIndex = $negative ? 3 : 1;
		$valueIndex = $negative ? 4 : 2;
		if ((int) ($gem[$effectIndex] ?? 0) === $effect) $total += (int) ($gem[$valueIndex] ?? 0);
	}
	return $total;
}

/** 3 selected rows + 3 offered rows, each six longs: exactly 36 values. */
function buildDotGemsPacket(array $s): string
{
	$flat = [];
	foreach (['gems', 'gem_offers'] as $field) {
		$rows = array_slice(dotJsonArray($s[$field] ?? '[]'), 0, 3);
		for ($i = 0; $i < 3; $i++) {
			$row = isset($rows[$i]) && is_array($rows[$i]) ? array_values($rows[$i]) : [];
			for ($j = 0; $j < 6; $j++) $flat[] = (int) ($row[$j] ?? 0);
		}
	}
	return 'iadungeonsoulstones:' . implode('/', $flat);
}

/** Deterministically produce three unique offers not already selected. */
function dotOfferGems(array &$s): array
{
	$selected = [];
	foreach (dotJsonArray($s['gems'] ?? '[]') as $row) {
		if (is_array($row) && (int) ($row[0] ?? 0) > 0) $selected[(int) $row[0]] = true;
	}
	if (count($selected) >= 3) {
		$s['gem_offers'] = '[]';
		return [];
	}
	$defs = dotGemDefinitions();
	$pool = array_values(array_diff(array_keys($defs), array_keys($selected)));
	$random = (((int) ($s['seed'] ?? 1)) ^ (((int) ($s['room'] ?? 1)) * 1103515245)) & 0x7FFFFFFF;
	if ($random <= 0) $random = 1;
	$offers = [];
	while ($pool && count($offers) < 3) {
		$idx = dotRandRange($random, 0, count($pool) - 1);
		$type = (int) $pool[$idx];
		$offers[] = $defs[$type];
		array_splice($pool, $idx, 1);
	}
	$s['gem_offers'] = json_encode($offers);
	return $offers;
}

/** Apply generation-side effects only to rooms that have not been entered yet. */
function dotApplyGemGenerationEffect(array &$s, int $effect): void
{
	if ($effect === DOT_GEM_GEN_NONE) return;
	$map = dotJsonArray($s['map'] ?? '[]');
	if (!$map) return;
	$from = max(0, (int) ($s['room'] ?? 1));
	$seed = max(1, (int) ($s['seed'] ?? 1));
	$theme = (int) ($s['dungeon_type'] ?? 0);
	$special = dotSpecialRoomPool($theme);
	$monsterPool = dotThemeMonsters($theme);
	if (!$monsterPool) $monsterPool = [dotSafeFaceId(0)];
	for ($i = $from; $i < count($map); $i++) {
		if (!is_array($map[$i])) continue;
		$isBoss = in_array((int) ($map[$i]['s'] ?? 0), [DOT_STEP_MINIBOSS, DOT_STEP_BOSS], true);
		$mark = (($i + $seed) % 6) === 0;
		$isUnknown = (int) ($map[$i]['s'] ?? 0) >= DOT_STEP_SPECIAL_FIRST
			&& (int) ($map[$i]['s'] ?? 0) <= DOT_STEP_SPECIAL_LAST;
		if (!$isBoss && $mark && $effect === DOT_GEM_GEN_LESS_UNKNOWN && $isUnknown) {
			$map[$i]['s'] = DOT_STEP_EMPTY; $map[$i]['v'] = 0;
		}
		if (!$isBoss && in_array((int) ($map[$i]['s'] ?? 0), [DOT_STEP_MONSTER, DOT_STEP_MONSTER_WEAK, DOT_STEP_MONSTER_STRONG], true)) {
			if ($effect === DOT_GEM_GEN_WEAKER_MONSTER) $map[$i]['s'] = DOT_STEP_MONSTER_WEAK;
			if ($effect === DOT_GEM_GEN_STRONGER_MONSTER) $map[$i]['s'] = DOT_STEP_MONSTER_STRONG;
		}
		if (!$isBoss && $mark) {
			if (in_array($effect, [DOT_GEM_GEN_MORE_SPECIAL, DOT_GEM_GEN_MORE_UNKNOWN], true)) {
				$newStep = $special[($i + $seed) % count($special)];
				$map[$i]['s'] = $newStep;
				if (dotIsFightStep($newStep)) {
					$wantedEnemyType = $newStep === 325 ? 14 : ($newStep === 320 ? 13 : ($newStep === 313 ? 3 : -1));
					$specialPool = $wantedEnemyType >= 0 ? dotThemeMonstersOfEnemyType($theme, $wantedEnemyType) : [];
					$pickPool = $specialPool ?: $monsterPool;
					$map[$i]['v'] = $pickPool[($i + $seed) % count($pickPool)];
				} else {
					$map[$i]['v'] = 0;
				}
			} elseif (in_array($effect, [DOT_GEM_GEN_MORE_CHESTS, DOT_GEM_GEN_MORE_CONTAINERS], true)) {
				$map[$i]['s'] = DOT_STEP_CONTAINER; $map[$i]['v'] = 1;
			} elseif ($effect === DOT_GEM_GEN_MORE_CRATES) {
				$map[$i]['s'] = DOT_STEP_CONTAINER; $map[$i]['v'] = 101;
			} elseif ($effect === DOT_GEM_GEN_MORE_HP_CHESTS) {
				$map[$i]['s'] = DOT_STEP_CONTAINER; $map[$i]['v'] = 600;
			} elseif ($effect === DOT_GEM_GEN_MORE_CURSE_CHESTS) {
				$map[$i]['s'] = DOT_STEP_CONTAINER; $map[$i]['v'] = 601;
			} elseif ($effect === DOT_GEM_GEN_MORE_EMPTY) {
				$map[$i]['s'] = DOT_STEP_EMPTY; $map[$i]['v'] = 0;
			} elseif ($effect === DOT_GEM_GEN_MONSTER_DOORS) {
				$map[$i]['s'] = DOT_STEP_MONSTER_STRONG;
				$map[$i]['v'] = $monsterPool[($i + $seed) % count($monsterPool)];
			}
		}
		if ($effect === DOT_GEM_GEN_LESS_HP_CHESTS && (int) ($map[$i]['v'] ?? 0) === 600) $map[$i]['v'] = 1;
		if ($effect === DOT_GEM_GEN_LESS_CURSE_CHESTS && (int) ($map[$i]['v'] ?? 0) === 601) $map[$i]['v'] = 1;
		if ($effect === DOT_GEM_GEN_NO_EPIC_CHESTS && in_array((int) ($map[$i]['v'] ?? 0), [2, 102], true)) $map[$i]['v'] = 1;
	}

	// Content-changing gems must also rebuild every still-unseen incoming branch;
	// otherwise choosing a door would restore the pre-gem room from nl/nr.
	$doorFrom = max(0, $from - 1);
	dotAttachDoorBranches($map, $seed, true, $doorFrom);
	for ($i = $doorFrom; $i < count($map) - 1; $i++) {
		$mark = (($i + $seed) % 6) === 0;
		$leadsToBoss = in_array((int) ($map[$i + 1]['s'] ?? 0), [DOT_STEP_MINIBOSS, DOT_STEP_BOSS], true);
		if ($leadsToBoss) continue;
		foreach (['dl', 'dr'] as $doorKey) {
			if (!isset($map[$i][$doorKey]) || !is_array($map[$i][$doorKey])) continue;
			$door =& $map[$i][$doorKey];
			if (dotDoorAllowsTrap((int) ($door['s'] ?? 0))
				&& ($effect === DOT_GEM_GEN_ALWAYS_TRAPS || ($effect === DOT_GEM_GEN_MORE_TRAPS && $mark))) {
				$door['t'] = (($i % DOT_TRAP_LAST) + 1);
			}
			if ($effect === DOT_GEM_GEN_CURSED_TRAPS && (int) ($door['t'] ?? 0) > 0) {
				$door['s'] = DOT_STEP_DOOR_CURSE;
				$door['c'] = 1; // cursed trap, not a cursed-chest door
			}
			if ($mark && $effect === DOT_GEM_GEN_EPIC_DOORS) $door['s'] = DOT_STEP_DOOR_LOCKED_EPIC;
			if ($mark && $effect === DOT_GEM_GEN_MORE_HP_DOORS) $door['s'] = DOT_STEP_DOOR_HP;
			if ($mark && $effect === DOT_GEM_GEN_MORE_CURSE_DOORS) $door['s'] = DOT_STEP_DOOR_CURSE;
			if ($effect === DOT_GEM_GEN_LESS_HP_DOORS && (int) ($door['s'] ?? 0) === DOT_STEP_DOOR_HP) $door['s'] = DOT_STEP_DARK;
			if ($effect === DOT_GEM_GEN_LESS_CURSE_DOORS && (int) ($door['s'] ?? 0) === DOT_STEP_DOOR_CURSE) $door['s'] = DOT_STEP_DARK;
			if ($effect === DOT_GEM_GEN_AJAR_DOORS && $mark && in_array((int) ($door['s'] ?? 0), [DOT_STEP_DOOR_LOCKED, DOT_STEP_DOOR_LOCKED_DOUBLE], true)) $door['s'] = DOT_STEP_DARK;
			if ($effect === DOT_GEM_GEN_DOUBLE_LOCKED && (int) ($door['s'] ?? 0) === DOT_STEP_DOOR_LOCKED) $door['s'] = DOT_STEP_DOOR_LOCKED_DOUBLE;
			if ($effect === DOT_GEM_GEN_ALWAYS_LOCKED && $doorKey === 'dl') $door['s'] = DOT_STEP_DOOR_LOCKED;
			unset($door);
		}
	}
	dotRepairMapInvariants($map, $seed, $doorFrom);
	$s['map'] = json_encode($map);
}

/** Select by raw gem Type ID; an offer index is intentionally rejected. */
function dotSelectGem(array &$s, int $gemType): bool
{
	$offers = dotJsonArray($s['gem_offers'] ?? '[]');
	$chosen = null;
	foreach ($offers as $row) {
		if (is_array($row) && (int) ($row[0] ?? 0) === $gemType) { $chosen = array_values($row); break; }
	}
	if ($chosen === null) return false;
	$selected = dotJsonArray($s['gems'] ?? '[]');
	if (count($selected) >= 3) return false;
	foreach ($selected as $row) if (is_array($row) && (int) ($row[0] ?? 0) === $gemType) return false;
	$selected[] = $chosen;
	$s['gems'] = json_encode($selected);
	$s['gem_offers'] = '[]';
	dotApplyGemGenerationEffect($s, (int) ($chosen[5] ?? 0));
	// BossRoom_LeaveRoom only opens the selection dialog while CurrentStep is
	// LootGemOfFate (904). Once the player confirms, return the room to its
	// normal completed state so the client can run EndBossRoom/Proceed.
	$s['status'] = DOT_STATUS_ROOM_DONE;
	$s['step_type'] = DOT_STEP_NONE;
	$s['step_value'] = 0;
	return true;
}

/** Active buff/curse power; zero when the type is not active. */
function dotGetBuffPower(array $s, int $type): int
{
	$field = ($type >= DOT_CURSE_FIRST) ? 'debuffs' : 'buffs';
	foreach (dotJsonArray($s[$field] ?? '[]') as $row) {
		if (is_array($row) && (int) ($row[0] ?? 0) === $type && (int) ($row[2] ?? 0) > 0) return (int) ($row[3] ?? 0);
	}
	return 0;
}

function dotHasBuff(array $s, int $type): bool
{
	$field = ($type >= DOT_CURSE_FIRST) ? 'debuffs' : 'buffs';
	foreach (dotJsonArray($s[$field] ?? '[]') as $row) {
		if (is_array($row) && (int) ($row[0] ?? 0) === $type && (int) ($row[2] ?? 0) > 0) return true;
	}
	return false;
}

/** Add/refresh one buff. New fourth distinct entry drops the oldest (3+3 FIFO). */
function dotAddBuff(array &$s, int $type, int $duration, int $power): void
{
	if (($type < DOT_BUFF_FIRST || $type > DOT_BUFF_LAST)
		&& ($type < DOT_CURSE_FIRST || $type > DOT_CURSE_LAST)) return;
	$isCurse = $type >= DOT_CURSE_FIRST;
	$field = $isCurse ? 'debuffs' : 'buffs';
	$usedField = $isCurse ? 'used_debuffs' : 'used_buffs';
	$duration = max(1, $duration);

	$used = array_map('intval', dotJsonArray($s[$usedField] ?? '[]'));
	if (!in_array($type, $used, true)) $used[] = $type;
	$s[$usedField] = json_encode($used);
	$s['latest_buff_type'] = $type;

	// Elixir of Life is immediate; duration carries the heal percentage.
	if ($type === 7) {
		$boost = dotGemEffectValue($s, DOT_GEM_EFFECT_HEALING_POWER, false);
		dotApplyHeal($s, ($duration / 100) * (1 + ($boost / 100)));
		return;
	}
	if ($isCurse) $duration += dotGemEffectValue($s, DOT_GEM_EFFECT_DEBUFF_DURATION, true);
	else $duration += dotGemEffectValue($s, DOT_GEM_EFFECT_BUFF_DURATION, false);

	$rows = [];
	foreach (dotJsonArray($s[$field] ?? '[]') as $row) {
		if (is_array($row) && (int) ($row[0] ?? 0) !== $type) $rows[] = array_values($row);
	}
	$rows[] = [$type, $duration, $duration, max(0, $power)];
	while (count($rows) > 3) array_shift($rows);
	$s[$field] = json_encode($rows);
}

/** Consume one count/room from a specific active buff and remove it at zero. */
function dotConsumeBuff(array &$s, int $type, int $amount = 1): bool
{
	$field = ($type >= DOT_CURSE_FIRST) ? 'debuffs' : 'buffs';
	$rows = dotJsonArray($s[$field] ?? '[]');
	$found = false;
	foreach ($rows as $i => &$row) {
		if (!is_array($row) || (int) ($row[0] ?? 0) !== $type || (int) ($row[2] ?? 0) <= 0) continue;
		$row[2] = max(0, (int) $row[2] - max(1, $amount));
		$found = true;
		if ((int) $row[2] <= 0) unset($rows[$i]);
		break;
	}
	unset($row);
	$s[$field] = json_encode(array_values($rows));
	return $found;
}

/** Apply per-room effects, then decrement only room-duration buffs/curses. */
function dotTickRoomEffects(array &$s): void
{
	$heal = dotGetBuffPower($s, 8);
	$poison = dotGetBuffPower($s, 102);
	if ($heal > 0) dotApplyHeal($s, $heal / 100);
	if ($poison > 0 && (int) ($s['status'] ?? 0) !== DOT_STATUS_DEAD) dotApplyDamage($s, $poison / 100);
	foreach ([1, 2, 3, 8, 101, 102, 103, 104, 105] as $type) {
		if (dotHasBuff($s, $type)) dotConsumeBuff($s, $type);
	}
}

/** Client'taki blessing/curse tier tablolarinin tek dogruluk kaynagi. */
function dotBuffDefinitions(bool $curse = false): array
{
	if ($curse) {
		return [
			101 => [[4, 50], [8, 50]],
			102 => [[5, 5], [10, 5]],
			103 => [[5, 80], [10, 80]],
			104 => [[5, 50], [10, 50]],
			105 => [[4, 2], [8, 2]],
		];
	}
	return [
		1 => [[5, 100], [10, 100]],
		2 => [[4, 0], [8, 0]],
		3 => [[5, 80], [10, 80]],
		4 => [[2, 0], [4, 0], [8, 0]],
		5 => [[2, 0], [4, 0]],
		6 => [[2, 70], [4, 70], [8, 70]],
		7 => [[25, 0], [50, 0], [100, 0]],
		8 => [[3, 10], [6, 20]],
	];
}

/**
 * Internal rows: Type / Duration / Power / KeyPrice. The client has exactly two
 * offer cards; buildDotMerchantPacket() converts these rows to its packed wire format.
 * Curse shop ayni dorduncu alani oyuncuya VERILECEK anahtar sayisi olarak kullanir.
 */
function dotGenerateMerchantOffers(array &$s, bool $curse): array
{
	$defs = dotBuffDefinitions($curse);
	$types = array_keys($defs);
	$nonce = max(0, (int) ($s['merchant_rerolls'] ?? 0));
	$state = max(1, (((int) ($s['seed'] ?? 1))
		^ (((int) ($s['room'] ?? 1)) * 1103515245)
		^ (($nonce + 1) * 2654435761)
		^ ($curse ? 0x5A17 : 0x2C31)) & 0x7FFFFFFF);
	for ($i = count($types) - 1; $i > 0; $i--) {
		$j = dotRandRange($state, 0, $i);
		[$types[$i], $types[$j]] = [$types[$j], $types[$i]];
	}

	$firstRunFloorOne = !$curse
		&& (int) ($s['attempts'] ?? 0) <= 1
		&& (int) ($s['floor'] ?? 1) === 1;
	$offers = [];
	foreach (array_slice($types, 0, 2) as $type) {
		$tiers = $defs[$type];
		$tier = dotRandRange($state, 0, count($tiers) - 1);
		[$duration, $power] = $tiers[$tier];
		$price = $curse ? max(1, min(5, 1 + $tier + ((int) $duration >= 8 ? 1 : 0)))
			: ($firstRunFloorOne ? 0 : max(1, min(5, 1 + $tier + ((int) $duration >= 8 ? 1 : 0))));
		$offers[] = [(int) $type, (int) $duration, (int) $power, (int) $price];
	}
	$s['merchant'] = json_encode($offers);
	return $offers;
}

/** Measured tier sets from the client localization strings. */
function dotAddRandomBlessing(array &$s, bool $forceStrong = false): int
{
	$type = dotRandRangeState($s, DOT_BUFF_FIRST, DOT_BUFF_LAST);
	$defs = dotBuffDefinitions(false);
	$tier = dotRandRangeState(
		array_replace($s, ['room' => (int) ($s['room'] ?? 0) + $type]),
		0,
		count($defs[$type]) - 1
	);
	if ($forceStrong) $tier = count($defs[$type]) - 1;
	[$duration, $power] = $defs[$type][$tier];
	dotAddBuff($s, $type, $duration, $power);
	return $type;
}

function dotAddRandomCurse(array &$s, bool $forceStrong = false): int
{
	$type = dotRandRangeState(array_replace($s, ['room' => (int) ($s['room'] ?? 0) + 97]), DOT_CURSE_FIRST, DOT_CURSE_LAST);
	$defs = dotBuffDefinitions(true);
	$tier = dotRandRangeState(array_replace($s, ['room' => (int) ($s['room'] ?? 0) + $type]), 0, count($defs[$type]) - 1);
	$tier2Chance = dotGemEffectValue($s, DOT_GEM_EFFECT_DEBUFF_TIER2_CHANCE, true);
	if ($forceStrong || ($tier2Chance > 0 && dotRandChance(
		array_replace($s, ['room' => (int) ($s['room'] ?? 0) + $type + 401]),
		min(100, $tier2Chance)
	))) $tier = count($defs[$type]) - 1;
	[$duration, $power] = $defs[$type][$tier];
	dotAddBuff($s, $type, $duration, $power);
	return $type;
}

/** Apply Gems of Fate that trigger only when a dead run is entered again. */
function dotApplyReentryGemEffects(array &$s): void
{
	$recoveryRooms = dotGemEffectValue($s, DOT_GEM_EFFECT_START_LIFE, false);
	if ($recoveryRooms > 0) dotAddBuff($s, 8, $recoveryRooms, 10);
	$poisonRooms = dotGemEffectValue($s, DOT_GEM_EFFECT_START_LIFE, true);
	if ($poisonRooms > 0) dotAddBuff($s, 102, $poisonRooms, 5);
}

// Canavar ID blokları — KABA aralık. Gerçek seçim `sf/dot_themes.json`'dan yapılır.
const DOT_MONSTER_FIRST = 1;
const DOT_MONSTER_LAST  = 5239;
const DOT_BOSS_FIRST    = 5200;
const DOT_BOSS_LAST     = 5239;

/**
 * ★★★ TEMA VERİSİ — client'ın KENDİ ScriptableObject'lerinden çıkarıldı.
 *
 * Kaynak: `dot/dot_data_<tema>` paketleri → `DotMonsterMapping` + `DotInfo`.
 * Üretici: `php scratchpad/dot_theme_report.php --write` (Unity SerializedFile
 * okuyucusu: `scratchpad/unity_serialized.php`).
 *
 * ⚠️ NEDEN GEREKLİ: `dotGenerateMap()` canavarları 5000-5199 arasından RASTGELE
 * seçiyordu. Oysa her temanın KENDİ kümesi var ve kümeler örtüşmüyor:
 *     treat  5000-5217 (59) · gloria 1210-5229 (59)
 *     wizard 1-5239    (79) · birthday 5000-5205 (81)
 * Temaya ait olmayan bir ID göndermek = yanlış/eksik sprite ⇒ oyun-içi bildirilen
 * "canavarlar görünmüyor, resimler bozuk" şikâyetinin ana kaynağı buydu.
 *
 * ⚠️ BOSS'LAR DA TEMAYA ÖZEL: birthday 5141-5148 · gloria 5197-5200 + 5226-5229 …
 * Eski `DOT_BOSS_FIRST..LAST` (5200-5239) aralığı üç farklı temanın bosslarını
 * karıştırıyordu.
 *
 * JSON'a yalnız **asset dosyası GERÇEKTEN olan** ID'ler yazılıyor (ör. birthday'in
 * 5151 TV canavarı elendi — bu yapıda sprite'ı yok, göndermek 404 → sessiz kilitlenme).
 */
function dotThemeData(): array
{
	static $d = null;
	if ($d !== null) return $d;
	$path = __DIR__ . '/dot_themes.json';
	$raw = is_file($path) ? json_decode((string) file_get_contents($path), true) : null;
	return $d = (is_array($raw) && isset($raw['temalar'])) ? $raw['temalar'] : [];
}

/** IADungeonType → tema adı (1=treat 2=gloria 3=wizard 4=birthday). */
function dotThemeName(int $type): string
{
	foreach (dotThemeData() as $name => $t) {
		if ((int) ($t['iaDungeonType'] ?? 0) === $type) return $name;
	}
	return '';
}

/**
 * Temanın normal canavarları (boss HARİÇ). Veri yoksa boş döner — çağıran
 * tarafın güvenli bir davranışa düşmesi gerekir; UYDURMA ID üretilmez.
 */
function dotThemeMonsters(int $type): array
{
	$t = dotThemeData()[dotThemeName($type)] ?? null;
	return is_array($t['canavarlar'] ?? null) ? $t['canavarlar'] : [];
}

/** Theme monster mapping filtered by the client EnemyType and real sprite assets. */
function dotThemeMonstersOfEnemyType(int $type, int $enemyType): array
{
	$t = dotThemeData()[dotThemeName($type)] ?? null;
	$list = is_array($t['tipDetay'][$enemyType] ?? null) ? $t['tipDetay'][$enemyType] : [];
	$usable = array_flip(array_merge($t['canavarlar'] ?? [], $t['bosslar'] ?? []));
	return array_values(array_filter(array_map('intval', $list), static fn($id) => isset($usable[$id])));
}

/** Temanın boss'ları (mini boss + final boss havuzu). */
function dotThemeBosses(int $type): array
{
	$t = dotThemeData()[dotThemeName($type)] ?? null;
	return is_array($t['bosslar'] ?? null) ? $t['bosslar'] : [];
}

/** Kaç oda / kaç kat (dot_info: "%1 rooms spread over %2 floors") */
function dotRoomsTotal(): int { return max(4, (int) ($GLOBALS['dotRoomsTotal'] ?? 100)); }
function dotFloorCount(): int { return max(1, (int) ($GLOBALS['dotFloors'] ?? 4)); }
function dotRoomsPerFloor(): int { return max(1, (int) floor(dotRoomsTotal() / dotFloorCount())); }

/**
 * Oyuncu başına DoT durumu. Kullanıcı elle SQL çalıştırmadığı için şema burada
 * garanti ediliyor (D-23 deseni: CREATE TABLE IF NOT EXISTS).
 */
function ensureDotSchema(PDO $db): void
{
	static $done = false;
	if ($done) return;
	$done = true;
	try {
		$db->exec("CREATE TABLE IF NOT EXISTS dot_state (
			player_id INT UNSIGNED NOT NULL PRIMARY KEY,
			seed INT UNSIGNED NOT NULL DEFAULT 0,
			look INT NOT NULL DEFAULT 0,
			dungeon_type INT NOT NULL DEFAULT 0,
			event_start INT NOT NULL DEFAULT 0,
			is_ultimate TINYINT NOT NULL DEFAULT 0,
			status INT NOT NULL DEFAULT 0,
			floor INT NOT NULL DEFAULT 0,
			room INT NOT NULL DEFAULT 0,
			rooms_total INT NOT NULL DEFAULT 0,
			dkeys INT NOT NULL DEFAULT 0,
			keys_last INT NOT NULL DEFAULT 0,
			hp BIGINT NOT NULL DEFAULT 0,
			hp_last BIGINT NOT NULL DEFAULT 0,
			hp_max BIGINT NOT NULL DEFAULT 0,
			step_type INT NOT NULL DEFAULT 0,
			step_value BIGINT NOT NULL DEFAULT 0,
			door_trap INT NOT NULL DEFAULT 0,
			loot_item BIGINT NOT NULL DEFAULT 0,
			latest_buff_type INT NOT NULL DEFAULT 0,
			buffs TEXT NULL,
			debuffs TEXT NULL,
			merchant TEXT NULL,
			merchant_rerolls INT NOT NULL DEFAULT 0,
			gems TEXT NULL,
			gem_offers TEXT NULL,
			used_buffs TEXT NULL,
			used_debuffs TEXT NULL,
			loot_item_data TEXT NULL,
			pending_items MEDIUMTEXT NULL,
			pending_effects MEDIUMTEXT NULL,
			loot_after_status INT NOT NULL DEFAULT 100,
			map MEDIUMTEXT NULL,
			run_items INT NOT NULL DEFAULT 0,
			run_epics INT NOT NULL DEFAULT 0,
			run_keys INT NOT NULL DEFAULT 0,
			run_gold BIGINT NOT NULL DEFAULT 0,
			attempts INT NOT NULL DEFAULT 0,
			prev_items INT NOT NULL DEFAULT 0,
			prev_epics INT NOT NULL DEFAULT 0,
			prev_keys INT NOT NULL DEFAULT 0,
			prev_gold BIGINT NOT NULL DEFAULT 0,
			prev_room INT NOT NULL DEFAULT 0,
			prev_attempts INT NOT NULL DEFAULT 0,
			complete_runs INT NOT NULL DEFAULT 0,
			attempts_best INT NOT NULL DEFAULT 0,
			total_monsters INT NOT NULL DEFAULT 0,
			total_epics INT NOT NULL DEFAULT 0,
			total_gold BIGINT NOT NULL DEFAULT 0,
			total_legendaries INT NOT NULL DEFAULT 0,
			last_try INT NOT NULL DEFAULT 0,
			hp_regen_stamp INT NOT NULL DEFAULT 0,
			updated_at INT NOT NULL DEFAULT 0
		) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

		/* ★ SÜTUN GÖÇÜ — `CREATE TABLE IF NOT EXISTS` MEVCUT tabloya sütun EKLEMEZ.
		   Tablo eski bir sürümde oluşmuşsa yukarıya sonradan eklenen her sütun
		   sessizce yok olur ve ona yazan kod SQL hatası verip yutulur. `hp_regen_stamp`
		   tam bu tehlikedeydi: can havuzu (D-183) o sütuna yazıyor.
		   Kullanıcı elle SQL çalıştırmıyor ⇒ göç BURADA olmak zorunda (D-23 deseni). */
		$want = [
			'hp_regen_stamp' => 'INT NOT NULL DEFAULT 0',
			'gem_offers'     => 'TEXT NULL',
			'used_buffs'     => 'TEXT NULL',
			'used_debuffs'   => 'TEXT NULL',
			'loot_item_data' => 'TEXT NULL',
			'pending_items'  => 'MEDIUMTEXT NULL',
			'pending_effects' => 'MEDIUMTEXT NULL',
			'loot_after_status' => 'INT NOT NULL DEFAULT 100',
			'merchant_rerolls' => 'INT NOT NULL DEFAULT 0',
			'event_start' => 'INT NOT NULL DEFAULT 0',
			'revives'        => 'INT NOT NULL DEFAULT 0',   // diriltme sayacı → 10/15/20
		];
		$have = [];
		foreach ($db->query("SHOW COLUMNS FROM dot_state")->fetchAll(PDO::FETCH_ASSOC) as $c) {
			$have[strtolower((string) ($c['Field'] ?? ''))] = true;
		}
		foreach ($want as $col => $def) {
			if (!isset($have[$col])) $db->exec("ALTER TABLE dot_state ADD COLUMN `$col` $def");
		}
	} catch (Throwable $e) {
		// şema kurulamazsa oyun akışı durmasın; handler'lar defansif çalışıyor
	}
}

/** Oyuncunun DoT satırı (yoksa varsayılan dizi). */
function dotLoadState(PDO $db, int $playerId): array
{
	ensureDotSchema($db);
	try {
		$st = $db->prepare("SELECT * FROM dot_state WHERE player_id = :p LIMIT 1");
		$st->execute([':p' => $playerId]);
		$row = $st->fetch(PDO::FETCH_ASSOC);
		if (is_array($row) && $row) return $row;
	} catch (Throwable $e) {
	}
	return ['player_id' => $playerId];
}

function dotSaveState(PDO $db, int $playerId, array $fields): void
{
	if ($playerId <= 0 || !$fields) return;
	ensureDotSchema($db);
	$fields['player_id'] = $playerId;
	$fields['updated_at'] = time();
	$cols = array_keys($fields);
	$place = array_map(static fn($c) => ':' . $c, $cols);
	$upd = [];
	foreach ($cols as $c) {
		if ($c === 'player_id') continue;
		$upd[] = "`$c` = VALUES(`$c`)";
	}
	$sql = "INSERT INTO dot_state (`" . implode('`,`', $cols) . "`) VALUES (" . implode(',', $place) . ")
			ON DUPLICATE KEY UPDATE " . implode(',', $upd);
	try {
		$st = $db->prepare($sql);
		foreach ($fields as $k => $v) $st->bindValue(':' . $k, $v);
		$st->execute();
	} catch (Throwable $e) {
	}
}

/**
 * Bir admin faz atlamasında devam eden koşuları yeni event kimliğine taşır.
 *
 * Event kimliği `event_start`tır. Grace'i "şimdi" başlatmak için cycle anchor
 * değiştiğinde kimlik de değişir; bu güncelleme yapılmazsa oyuncuların açık
 * koşuları yanlışlıkla önceki eventten kalmış sayılır. Yalnız eski kimliği tam
 * eşleşen ve halen client'a gösterilebilen satırlar taşınır.
 */
function dotRetagActiveEvent(PDO $db, int $fromEventStart, int $toEventStart): int
{
	if ($fromEventStart <= 0 || $toEventStart <= 0 || $fromEventStart === $toEventStart) return 0;
	ensureDotSchema($db);
	$statuses = [DOT_STATUS_DECISION, DOT_STATUS_STEP1, DOT_STATUS_STEP2, DOT_STATUS_STEP3,
		DOT_STATUS_ROOM_DONE, DOT_STATUS_DEAD, DOT_STATUS_COMPLETED];
	$placeholders = implode(',', array_fill(0, count($statuses), '?'));
	$st = $db->prepare("UPDATE dot_state
		SET event_start = ?, updated_at = ?
		WHERE event_start = ? AND status IN ($placeholders)");
	$st->execute(array_merge([$toEventStart, time(), $fromEventStart], $statuses));
	return $st->rowCount();
}

/** Admin test aracı: yalnız seçilen oyuncunun DoT satırını siler. */
function dotResetPlayerData(PDO $db, int $playerId): int
{
	if ($playerId <= 0) return 0;
	ensureDotSchema($db);
	$st = $db->prepare('DELETE FROM dot_state WHERE player_id = :id');
	$st->execute([':id' => $playerId]);
	return $st->rowCount();
}

/**
 * Tohumdan deterministik sözde-rastgele üretici (xorshift32).
 * Aynı seed → aynı dungeon. Sunucu OTORİTE; client'a yalnız bulunduğu odanın
 * step'i gönderilir, tüm harita gitmez.
 */
function dotRandom(int &$state): int
{
	$state ^= ($state << 13) & 0xFFFFFFFF;
	$state ^= ($state >> 17);
	$state ^= ($state << 5) & 0xFFFFFFFF;
	$state &= 0xFFFFFFFF;
	return $state;
}

function dotRandRange(int &$state, int $min, int $max): int
{
	if ($max <= $min) return $min;
	return $min + (dotRandom($state) % (($max - $min) + 1));
}

/**
 * 100 odalık dungeon üretir. Her oda: [step, value, door] üçlüsü.
 *  - `step`  : DungeonStep (oda içeriği)
 *  - `value` : step'e özel yük (canavar ID / altın / tuzak tipi / sandık tipi …)
 *  - `door`  : bu odadan ÇIKIŞTAKİ kapı tipi (0 = düz geçiş)
 * Her katın SON odası mini boss, en son oda final boss.
 */
function dotGenerateMap(int $seed, bool $ultimate, ?int $themeType = null): array
{
	$rooms = dotRoomsTotal();
	$perFloor = dotRoomsPerFloor();
	$state = ($seed > 0) ? $seed : 1;

	// ★ Canavarlar TEMANIN kendi kümesinden seçilir (bkz. dotThemeData()).
	// Veri yoksa boss'ları güvenli varsayılana, normalleri de boss havuzuna
	// düşürüyoruz — UYDURMA ID üretmiyoruz, çünkü asset'i olmayan tek ID bile
	// client'ı sessiz sonsuz loading'e sokuyor.
	$themeType ??= (int) ($GLOBALS['dotType'] ?? 4);
	$pool = dotThemeMonsters($themeType);
	$bossPool = dotThemeBosses($themeType);
	if (!$bossPool) $bossPool = [dotSafeFaceId(0)];
	if (!$pool) $pool = $bossPool;
	$pick = static function (array $list) use (&$state): int {
		return $list[dotRandRange($state, 0, count($list) - 1)];
	};
	// ★ BOSS'LAR BİRBİRİNDEN FARKLI OLMALI — oyun-içi bildirildi:
	// *"son 3 boss bölgesi tıpatıp aynıydı."* Rastgele seçim aynı ID'yi tekrar
	// verebiliyordu. Havuz karıştırılıp SIRAYLA dağıtılıyor (tema başına 8 boss var,
	// 4 kat için fazlasıyla yeter); havuz biterse başa dönülür.
	$bossOrder = $bossPool;
	for ($i = count($bossOrder) - 1; $i > 0; $i--) {
		$j = dotRandRange($state, 0, $i);
		[$bossOrder[$i], $bossOrder[$j]] = [$bossOrder[$j], $bossOrder[$i]];
	}
	$bossSeq = 0;
	$nextBoss = static function () use (&$bossSeq, $bossOrder): int {
		return $bossOrder[$bossSeq++ % count($bossOrder)];
	};

	$map = [];
	for ($i = 1; $i <= $rooms; $i++) {
		$floor = min(dotFloorCount(), (int) ceil($i / $perFloor));
		$isFloorEnd = ($i % $perFloor === 0);
		$isLast = ($i === $rooms);

		$door = 0;
		$value = 0;

		if ($isLast) {
			$step = DOT_STEP_BOSS;
			$value = $nextBoss();
			$door = DOT_STEP_DOOR_LOCKED_EPIC;
		} elseif ($isFloorEnd) {
			$step = DOT_STEP_MINIBOSS;
			$value = $nextBoss();
			$door = DOT_STEP_DOOR_LOCKED;
		} else {
			// ══ İÇERİK DAĞILIMI ═══════════════════════════════════════════════════
			// ★ 2026-08-11: önceden client'ın tanıdığı 45 oda tipinden yalnız 12'si
			// üretiliyordu; asset'i olan 28 tip oyuncunun HİÇ görmediği içerikti
			// ("her bölümünde eksik npc'ler" şikâyeti). Ölçüm: `dot_coverage.php`.
			//
			// ⚠️ Bir oda tipini üretebilmenin ŞARTI asset'inin olması. `Special_*`
			// için `dot/specialroomNN` (NN = step-300) bulunmalı; olmayanlar
			// `DOT_SPECIAL_MISSING`te ve havuza HİÇ girmiyor (404 = sessiz kilitlenme).
			// ⚠️⚠️ YALNIZ CLIENT'IN ODA SINIFI OLAN TİPLER ÜRETİLİR.
			// `DungeonRoomScreen.CreateRoom` gövdesindeki eşikler KESİN:
			//     1-4 → MonsterRoom · 5 → BossRoom · 100 → ContainerRoom
			//     200 → EmptyRoom   · 301-327 → özel oda `br_table`'ı
			// Bunun DIŞINDA hiçbir eşik yok. Özellikle:
			//   · **50 (Trap) bir ODA DEĞİL** — tuzaklar KAPIYA iliştirilir
			//     (`DotDoorTraps` = DungeonTrap; `GoLeftDefuse`/`GoRightDefuse`).
			//   · **900-909 (LootGold/Souls/Metal/…) ODA DEĞİL** — bunlar sandık ve
			//     canavar çözümünden çıkan ÖDÜLLER.
			// Bu tipleri oda içeriği diye göndermek client'ta oda nesnesi kurulmamasına
			// yol açıyordu: arka plan çiziliyor, üstünde hiçbir şey olmuyor, hiçbir yere
			// tıklanmıyor. Oyun-içi bildirilen "oda bomboş" belirtisinin kök nedeni buydu.
			$roll = dotRandRange($state, 1, 100);
			if ($roll <= 42) {
				$step = DOT_STEP_MONSTER;
				if ($roll <= 10) $step = DOT_STEP_MONSTER_WEAK;
				elseif ($roll >= 36) $step = DOT_STEP_MONSTER_STRONG;
				$value = $pick($pool);
			} elseif ($roll <= 70) {
				// Sandık: altın/kaynak/lütuf hep BURADAN çıkar (ayrı "ganimet odası" yok).
				$step = DOT_STEP_CONTAINER;
				$value = DOT_CONTAINERS[dotRandRange($state, 0, count(DOT_CONTAINERS) - 1)];
			} elseif ($roll <= 96) {
				// ── Özel odalar (anlatıcı, pınar, çark, örümcek, tüccar…)
				$specials = dotSpecialRoomPool($themeType);
				$step = $specials[dotRandRange($state, 0, count($specials) - 1)];
				if (dotIsFightStep($step)) {
					$wantedEnemyType = $step === 325 ? 14 : ($step === 320 ? 13 : ($step === 313 ? 3 : -1));
					$specialPool = $wantedEnemyType >= 0
						? dotThemeMonstersOfEnemyType($themeType, $wantedEnemyType) : [];
					$value = $pick($specialPool ?: $pool);
				}
				if ($step === DOT_STEP_SPECIAL_MERCHANT || $step === DOT_STEP_SPECIAL_DEBUFFMERCHANT) {
					$door = DOT_STEP_DOOR_MERCHANT;
				}
			} else {
				$step = DOT_STEP_EMPTY;
			}
			// A fresh run starts by rendering room 1 directly. An empty first room
			// would immediately fall into Decision and make the client show 2/100,
			// silently skipping one of the advertised 100 rooms.
			if ($i === 1 && $step === DOT_STEP_EMPTY) {
				$step = DOT_STEP_MONSTER_WEAK;
				$value = $pick($pool);
			}

			// Kapı tipi: bazı odalardan çıkış kilitli/lanetli/HP bedelli olsun
			if ($door === 0) {
				$d = dotRandRange($state, 1, 100);
				if ($d <= 22) $door = DOT_STEP_DOOR_LOCKED;
				elseif ($d <= 28) $door = DOT_STEP_DOOR_LOCKED_DOUBLE;
				elseif ($d <= 32) $door = DOT_STEP_DOOR_CURSE;
				elseif ($d <= 36) $door = DOT_STEP_DOOR_HP;
				elseif ($d <= 39) $door = DOT_STEP_DOOR_LOCKED_EPIC;
			}
		}

		// ★★★ İKİ KAPI — `dl`/`dr` görünüm+tuzak, `nl`/`nr` gerçek hedef odadır.
		// Client Decision fazında iki kapıyı, hareket isteğinde seçilen tarafı gönderir.
		// Kapı semantiği oda arkasındaki hedefe göre aşağıda ikinci geçişte kuruluyor.
		// Gerçek sol/sağ hedefler, bütün taban odalar üretildikten sonra eklenir.
		$map[] = ['s' => $step, 'v' => $value, 'd' => $door, 'f' => $floor,
			'dl' => ['s' => DOT_STEP_DARK, 't' => 0],
			'dr' => ['s' => DOT_STEP_DARK, 't' => 0]];
	}
	dotAttachDoorBranches($map, $seed, true);
	return $map;
}

/** A door that consumes keys when selected. */
function dotDoorKeyCost(int $doorType): int
{
	if ($doorType === DOT_STEP_DOOR_LOCKED || $doorType === DOT_STEP_DOOR_LOCKED_EPIC) return 1;
	if ($doorType === DOT_STEP_DOOR_LOCKED_DOUBLE) return 2;
	return 0;
}

/** A route is usable without a key; a bricked-up door is never a route. */
function dotDoorIsKeylessRoute(int $doorType): bool
{
	return $doorType !== DOT_STEP_BLOCKED && dotDoorKeyCost($doorType) === 0;
}

/** Stable unsigned hash for branch layout; avoids changing the dungeon on reconnect. */
function dotBranchHash(int $seed, int $transition, string $salt): int
{
	return (int) sprintf('%u', crc32($seed . ':' . $transition . ':' . $salt));
}

/** Door artwork/cost semantics for the room actually located behind it. */
function dotDoorForOutcome(array $outcome, int $hash, bool $allowGenericLock = true): int
{
	$step = (int) ($outcome['s'] ?? DOT_STEP_EMPTY);
	$value = (int) ($outcome['v'] ?? 0);
	if (in_array($step, [DOT_STEP_MINIBOSS, DOT_STEP_BOSS], true)) return DOT_STEP_BOSS;
	if ($step === DOT_STEP_SPECIAL_MERCHANT || $step === DOT_STEP_SPECIAL_DEBUFFMERCHANT) {
		return DOT_STEP_DOOR_MERCHANT;
	}
	if ($step >= DOT_STEP_SPECIAL_FIRST && $step <= DOT_STEP_SPECIAL_LAST) return DOT_STEP_DOOR_SPECIAL;
	if ($step === DOT_STEP_CONTAINER && $value === 600) return DOT_STEP_DOOR_HP;
	if ($step === DOT_STEP_CONTAINER && $value === 601) return DOT_STEP_DOOR_CURSE;
	if ($step === DOT_STEP_CONTAINER && in_array($value, [2, 102], true)) {
		// A fallback route must remain usable even when its hidden outcome is an
		// epic chest. The normal semantic path still advertises the epic lock.
		return $allowGenericLock ? DOT_STEP_DOOR_LOCKED_EPIC : DOT_STEP_CONTAINER;
	}
	// GetDoorSprite handles DungeonStep.Container (100) as the golden-room door.
	if ($step === DOT_STEP_CONTAINER) return DOT_STEP_CONTAINER;

	$semantic = in_array($step, [DOT_STEP_MONSTER, DOT_STEP_MONSTER_WEAK, DOT_STEP_MONSTER_STRONG], true)
		? DOT_STEP_MONSTER : DOT_STEP_DARK;
	if (!$allowGenericLock) return $semantic;
	$roll = $hash % 100;
	if ($roll < 16) return DOT_STEP_DOOR_LOCKED;
	if ($roll < 22) return DOT_STEP_DOOR_LOCKED_DOUBLE;
	if ($roll < 29) return DOT_STEP_DOOR_LOCKED_HALF;
	return $semantic;
}

/** Officially only mysterious, golden and monster doors may carry visible traps. */
function dotDoorAllowsTrap(int $doorType): bool
{
	return in_array($doorType, [DOT_STEP_DARK, DOT_STEP_CONTAINER, DOT_STEP_MONSTER], true);
}

/**
 * Add two deterministic destinations (`nl`/`nr`) to every transition.
 * The old map generated doors from the room being completed, one row too late,
 * and both choices always entered the same next room.
 */
function dotAttachDoorBranches(array &$map, int $seed, bool $force = false, int $fromTransition = 0): bool
{
	$count = count($map);
	if ($count < 1) return false;
	$changed = false;
	$fromTransition = max(0, min($count - 1, $fromTransition));

	for ($i = $fromTransition; $i < $count; $i++) {
		if (!$force && isset($map[$i]['nl'], $map[$i]['nr'])) continue;
		if ($i >= $count - 1) {
			$map[$i]['dl'] = ['s' => DOT_STEP_BLOCKED, 't' => 0];
			$map[$i]['dr'] = ['s' => DOT_STEP_BLOCKED, 't' => 0];
			$map[$i]['nl'] = ['s' => DOT_STEP_NONE, 'v' => 0];
			$map[$i]['nr'] = ['s' => DOT_STEP_NONE, 'v' => 0];
			$changed = true;
			continue;
		}

		$targetIndex = $i + 1;
		$target = ['s' => (int) ($map[$targetIndex]['s'] ?? DOT_STEP_EMPTY),
			'v' => (int) ($map[$targetIndex]['v'] ?? 0)];
		$leadsToBoss = in_array($target['s'], [DOT_STEP_MINIBOSS, DOT_STEP_BOSS], true);
		if ($leadsToBoss) {
			$bossLeft = (dotBranchHash($seed, $i, 'boss-side') % 2) === 0;
			$map[$i]['dl'] = ['s' => $bossLeft ? DOT_STEP_BOSS : DOT_STEP_BLOCKED, 't' => 0];
			$map[$i]['dr'] = ['s' => $bossLeft ? DOT_STEP_BLOCKED : DOT_STEP_BOSS, 't' => 0];
			$map[$i]['nl'] = $target;
			$map[$i]['nr'] = $target;
			$changed = true;
			continue;
		}

		// Alternate content stays on the same floor and never steals a boss room.
		$candidates = [];
		$floor = (int) ($map[$targetIndex]['f'] ?? 1);
		foreach ($map as $candidateIndex => $candidate) {
			if ((int) ($candidate['f'] ?? 0) !== $floor) continue;
			if (in_array((int) ($candidate['s'] ?? 0), [DOT_STEP_MINIBOSS, DOT_STEP_BOSS], true)) continue;
			$pair = [(int) ($candidate['s'] ?? 0), (int) ($candidate['v'] ?? 0)];
			if ($pair === [$target['s'], $target['v']]) continue;
			$candidates[] = $candidateIndex;
		}
		$alternate = $target;
		if ($candidates) {
			$pick = $candidates[dotBranchHash($seed, $i, 'alternate') % count($candidates)];
			$alternate = ['s' => (int) $map[$pick]['s'], 'v' => (int) $map[$pick]['v']];
		}

		$baseLeft = (dotBranchHash($seed, $i, 'base-side') % 2) === 0;
		$left = $baseLeft ? $target : $alternate;
		$right = $baseLeft ? $alternate : $target;
		$doorL = dotDoorForOutcome($left, dotBranchHash($seed, $i, 'door-left'));
		$doorR = dotDoorForOutcome($right, dotBranchHash($seed, $i, 'door-right'));
		// A zero-key player must always have one selectable route. Trying both
		// sides matters when one hidden outcome is an intrinsically locked chest.
		if (!dotDoorIsKeylessRoute($doorL) && !dotDoorIsKeylessRoute($doorR)) {
			$doorR = dotDoorForOutcome($right, 99, false);
		}
		if (!dotDoorIsKeylessRoute($doorL) && !dotDoorIsKeylessRoute($doorR)) {
			$doorL = dotDoorForOutcome($left, 99, false);
		}
		$trapL = dotBranchHash($seed, $i, 'trap-left') % 100 < 18
			? 1 + (dotBranchHash($seed, $i, 'trap-type-left') % DOT_TRAP_LAST) : 0;
		$trapR = dotBranchHash($seed, $i, 'trap-right') % 100 < 18
			? 1 + (dotBranchHash($seed, $i, 'trap-type-right') % DOT_TRAP_LAST) : 0;
		if (!dotDoorAllowsTrap($doorL)) $trapL = 0;
		if (!dotDoorAllowsTrap($doorR)) $trapR = 0;

		$map[$i]['dl'] = ['s' => $doorL, 't' => $trapL];
		$map[$i]['dr'] = ['s' => $doorR, 't' => $trapR];
		$map[$i]['nl'] = $left;
		$map[$i]['nr'] = $right;
		$changed = true;
	}
	return $changed;
}

/**
 * Repair safety invariants in already persisted branch maps without changing
 * room content, progress, HP, keys or rewards.
 */
function dotRepairMapInvariants(array &$map, int $seed, int $fromTransition = 0): bool
{
	$count = count($map);
	if ($count < 2) return false;
	$changed = false;
	$validSteps = dotValidStepTypes();
	$fromTransition = max(0, min($count - 2, $fromTransition));

	for ($i = $fromTransition; $i < $count - 1; $i++) {
		$fallback = [
			's' => (int) ($map[$i + 1]['s'] ?? DOT_STEP_EMPTY),
			'v' => (int) ($map[$i + 1]['v'] ?? 0),
		];
		foreach ([['dl', 'nl', 'door-left'], ['dr', 'nr', 'door-right']] as [$doorKey, $nextKey, $salt]) {
			$outcome = $map[$i][$nextKey] ?? null;
			$step = is_array($outcome) ? (int) ($outcome['s'] ?? -1) : -1;
			if (!is_array($outcome) || !in_array($step, $validSteps, true)) {
				$map[$i][$nextKey] = $fallback;
				$outcome = $fallback;
				$changed = true;
			}
			if (!isset($map[$i][$doorKey]) || !is_array($map[$i][$doorKey])) {
				$map[$i][$doorKey] = [
					's' => dotDoorForOutcome((array) $outcome, dotBranchHash($seed, $i, $salt)),
					't' => 0,
				];
				$changed = true;
			}
		}

		$doorL = (int) ($map[$i]['dl']['s'] ?? DOT_STEP_BLOCKED);
		$doorR = (int) ($map[$i]['dr']['s'] ?? DOT_STEP_BLOCKED);
		if (!dotDoorIsKeylessRoute($doorL) && !dotDoorIsKeylessRoute($doorR)) {
			$newRight = dotDoorForOutcome((array) $map[$i]['nr'], 99, false);
			if ($newRight !== $doorR) {
				$map[$i]['dr']['s'] = $newRight;
				$doorR = $newRight;
				$changed = true;
			}
		}
		if (!dotDoorIsKeylessRoute($doorL) && !dotDoorIsKeylessRoute($doorR)) {
			$newLeft = dotDoorForOutcome((array) $map[$i]['nl'], 99, false);
			if ($newLeft !== $doorL) {
				$map[$i]['dl']['s'] = $newLeft;
				$doorL = $newLeft;
				$changed = true;
			}
		}
		foreach (['dl', 'dr'] as $doorKey) {
			// Cursed Traps gem deliberately changes a trapped door's visible type to
			// DoorCurse and marks it with c=1. DoorCurse normally cannot carry an
			// ordinary damage trap, but clearing this explicitly marked trap erases the
			// gem's entire effect. Preserve only that measured special case.
			$isCursedTrap = (int) ($map[$i][$doorKey]['c'] ?? 0) === 1
				&& (int) ($map[$i][$doorKey]['t'] ?? 0) > 0;
			if (!$isCursedTrap
				&& !dotDoorAllowsTrap((int) ($map[$i][$doorKey]['s'] ?? DOT_STEP_BLOCKED))
				&& (int) ($map[$i][$doorKey]['t'] ?? 0) !== 0) {
				$map[$i][$doorKey]['t'] = 0;
				$changed = true;
			}
		}
	}
	return $changed;
}

/**
 * `iadungeon.iadungeonsave` paketi — **50 slot** (0..49).
 *
 * ★★★ 2026-08-04 DÜZELTME: burası 23 değer gönderiyordu ve bu yüzden save HİÇ
 * uygulanmıyordu. Düzen `iadungeonsaveDataType` üzerindeki `[MessageOrder(bayt…)]`
 * özniteliklerinden ÇIKARILDI (araç: `scratchpad/il2cpp_attrs.php order`):
 *
 *   0 seed · 1 look · 2 hp · 3 hpLast · 4 hpMax
 *   5-7   playerbuff[3]                 ← 3 blessing YUVASI (ekrandaki 3 daire)
 *   8-10  playerdebuff[3]               ← 3 curse yuvası
 *   11-13 playerbuffpower[3]             ← kalanSüre*10000 + güç
 *   14    playerdebuffpower             ← curse kalanSüre*10000 + güç #1
 *   15 status · 16 level(kat) · 17 room · 18 roomstotal
 *   19-21 steptype[3] · 22-24 stepvalue[3] · 25-26 doortrap[2]
 *   27-38 lootitem                      ← 12 int = TEK bir S&F eşya bloğu
 *   39    keys
 *   40-41 playerdebuffpower2[2]         ← curse paketleri #2 ve #3
 *   42-44 playerbufforigduration[3] · 45-47 playerdebufforigduration[3]
 *   48    latestbufftype · 49 dungeonmode
 *
 * Alan adları yanıltıcı. Client `DungeonBuff.ctor(type, packed, origDuration)`
 * içinde `Duration = packed / 10000`, `Power = packed % 10000` olarak ayırıyor.
 * Yalnız güç gönderilirse Duration=0 olur ve UI "active for 0 rooms" yazar.
 *
 * ⚠️ EKSİK GÖNDERMEK SESSİZCE ÖLDÜRÜR: client dizinin 49. elemanına kadar
 * konumla okuyor. Kısa liste → istisna → yanıtın TAMAMI (save + sonrası) düşer.
 * Fazla göndermek zararsız (playersave 758 gönderiyor, client 750 tanıyor).
 */
const DOT_SAVE_SLOTS = 50;

/* ═══ KOŞULAR ARASI CAN HAVUZU (D-183) ══════════════════════════════════════════
 *
 * Ölünce zindandan çıkılır; geri dönmek için canın yeniden dolması gerekir.
 * Dil dosyası (`dot_tutorial_text_03`) mekaniği açıkça anlatıyor:
 *   "Canınız %2 saat içinde kendiliğinden dolar, ya da mantar yiyip daha erken
 *    dönebilirsiniz. Girmek için toplam canınızın en az %1'i gerekir."
 *
 * ★ Client bu havuzu bir MİKTAR olarak değil, TEK BİR ZAMAN DAMGASI olarak tutuyor.
 *   `Dungeons.get_DotLifePercent` gövdesinden birebir:
 *
 *       pct = clamp01( (Server.EstimatedServerTime − playerSave[661]) / 86400 )
 *       DotLifeMax     = Players.Own.LifeBarValue      (oyuncunun kendi can barı)
 *       DotLifeCurrent = pct × DotLifeMax
 *
 *   `playerSave[661]` = `playersaveDataType.iadungeontries` → `Dungeons` off=368.
 *   (Ad yanıltıcı: "tries" deniyor ama taşıdığı şey ZAMAN DAMGASI.)
 *
 * ⚠️ ALANI HİÇ GÖNDERMEMEK = 0 GÖNDERMEK = 1970 ⇒ geçen süre devasa ⇒ pct 1.0'a
 *    kırpılır ⇒ ekran HEP %100 gösterir ve iyileştirme düğmeleri ölü görünür
 *    (dolu cana can satılmaz). Kullanıcının bildirdiği tam tablo buydu.
 *
 * Mantar fiyatı da aynı damgadan türüyor (`DotFullLifeMushroomCost`):
 *       maliyet = 48 − floor(pct × 48)
 *   ⇒ sıfırdan tam can = **48 mantar**, yani 1 mantar = 24s/48 = **30 dakika** = %2,083 can.
 *   ⇒ "+%20 can" = 4,8 saat ≈ 10 mantar — araştırmadaki ilk diriltme bedeliyle örtüşüyor.
 */
const DOT_LIFE_FULL_SECONDS = 86400;   // tam dolum süresi — client'ta f32.const 86400
const DOT_LIFE_FULL_COST    = 48;      // sıfırdan tam can — client'ta f32.const 48

/**
 * `playerSave[661]` değeri: canın SIFIRLANDIĞI an. Hiç ölmemişse 0 değil,
 * "çoktan dolmuş" anlamına gelen ESKİ bir damga döner — 0 göndermek de %100
 * gösterirdi ama anlamı "1970'te öldü" olurdu; niyeti kodda açık tutuyoruz.
 */
function dotLifeStamp(PDO $db, int $playerId): int
{
	$now = (int) ($GLOBALS['CURRTIME'] ?? time());
	if ($playerId <= 0) return $now - DOT_LIFE_FULL_SECONDS;
	$s = dotLoadState($db, $playerId);
	$stamp = (int) ($s['hp_regen_stamp'] ?? 0);
	return $stamp > 0 ? $stamp : $now - DOT_LIFE_FULL_SECONDS;
}

/** Damgadan can yüzdesi [0..1] — client'ın formülünün birebir aynısı. */
function dotLifePercent(int $stamp, ?int $now = null): float
{
	$now ??= (int) ($GLOBALS['CURRTIME'] ?? time());
	return max(0.0, min(1.0, ($now - $stamp) / DOT_LIFE_FULL_SECONDS));
}

/**
 * Mantarla iyileştirme = damgayı GERİYE almak. `$pct` kadar can eklemek,
 * damgayı `$pct × 86400` saniye geriye çekmekle aynı şey.
 * Damga asla "gelecek" olamaz (tam dolu = tam 86400 saniye önce).
 */
function dotLifeAdvanceStamp(int $stamp, float $pct, ?int $now = null): int
{
	$now ??= (int) ($GLOBALS['CURRTIME'] ?? time());
	$stamp -= (int) round($pct * DOT_LIFE_FULL_SECONDS);
	return max($stamp, $now - DOT_LIFE_FULL_SECONDS);
}

/** Verili can yüzdesinden TAM cana kaç mantar — `DotFullLifeMushroomCost` ile aynı. */
function dotLifeFullCost(float $pct): int
{
	return max(0, DOT_LIFE_FULL_COST - (int) floor($pct * DOT_LIFE_FULL_COST));
}

/**
 * Zindana girmek için gereken ASGARİ can oranı.
 *
 * Client'tan ÖLÇÜLDÜ: `DungeonContinueScreen_OnContinueClicked` doğrudan
 * `Dungeons_get_DotLifePercent()` çağırıp sonucu `f32.const 0.75` ile
 * karşılaştırıyor; yetersizse `dot_enter_life_too_low` diyaloğuna `75` yazıyor.
 * `+20%` ise ayrı bir iyileştirme adımıdır ve giriş eşiği değildir.
 */
const DOT_LIFE_MIN_ENTER_PCT = 0.75;

/**
 * Ölümden dönen koşu hangi duruma açılmalı? Oda içeriği duruyorsa oyuncu o adımı
 * çözmeye devam eder, yoksa kapı seçimine döner — `dotApplyRoomToState` ile aynı
 * kural, tek yerde tutulmasın diye buraya çıkarıldı.
 */
function dotResumeStatus(array $s): int
{
	return ((int) ($s['step_type'] ?? 0) !== 0) ? DOT_STATUS_STEP1 : DOT_STATUS_DECISION;
}

/**
 * ★★★ DÖVÜŞ ADIMLARINDA `stepvalue` **NEGATİF** GÖNDERİLİR (D-182).
 *
 * `DungeonRoomFight.SetMonster` gövdesinden KESİN olarak çıkarıldı:
 *
 *     int  monsterId = (int) Mathf.Abs(stepValue);     // f32.abs — işaret atılır
 *     bool isFight   = DotStepExtensions.IsFightStep(stepType);
 *     monsterObj.SetActive(monsterObj.activeSelf || isFight);
 *     if (isFight) {
 *         if (stepType == 320)  { SetCurrentMonster(monsterId, i); … }   // Special_TV
 *         else if (stepValue < 0) {                     // ★ i64.const -1 / i64.gt_s
 *             SetCurrentMonster(monsterId, i);
 *             MonsterSprites.Load(monsterId, true);     // ← sprite İSTEĞİ burada
 *         }
 *     }
 *
 * Pozitif gönderince `stepValue > -1` dalı `MonsterSprites.Load`'u tamamen
 * atlıyordu: nesne aktif oluyor (dövüş ikonu ÇIKIYOR) ama sprite hiç istenmiyor.
 * Kullanıcının "ağ sekmesine hiçbir şey gelmedi" ölçümü bunun doğrudan kanıtı —
 * istek yapılmadığı için görünmüyordu.
 *
 * ⚠️ İşaret YALNIZCA KABLODA çevrilir. Harita, DB ve tüm sunucu mantığı POZİTİF
 *    ID ile çalışmaya devam eder; aksi halde `dotThemeMonsters` üyelik kontrolü,
 *    `dotSafeFaceId` ve kayıtlı haritalar bozulurdu.
 * ⚠️ Dövüş OLMAYAN adımlarda (sandık/ganimet/özel oda) değer pozitif kalmalı —
 *    oralarda `stepvalue` miktar/ödül taşıyor, canavar ID'si değil.
 * ⚠️ 320 (Special_TV) istisnası: client zaten işarete bakmıyor, dokunmuyoruz.
 */
function dotWireStepValue(int $stepType, int $stepValue): int
{
	if ($stepValue <= 0 || $stepType === 320) return $stepValue;
	return dotIsFightStep($stepType) ? -$stepValue : $stepValue;
}

/**
 * `DotStepExtensions.IsFightStep` — WASM gövdesinden birebir:
 *     if (type <= 313) return (type-1) < 5 ? true : (type == 313 || type == 310);
 *     return ((type & ~2) == 325) || ((type - 319) < 2);
 *
 * ⚠️ `DotTools.HasMonster` ile KARIŞTIRMA: o yalnız 1,2,3'ü kabul eder.
 *    MiniBoss(4)/Boss(5) burada VAR ama orada YOK — boss'ları ayrı `BossRoom` çiziyor.
 */
function dotIsFightStep(int $type): bool
{
	if ($type >= 1 && $type <= 5) return true;
	return in_array($type, [310, 313, 319, 320, 325, 327], true);
}

/** Exact 12-field item prefix consumed from iadungeonsave slots 27..38. */
function dotItemSaveKeys(): array
{
	return ['type', 'item_id', 'dmg_min', 'dmg_max', 'a1', 'a2', 'a3', 'a4', 'a5', 'a6', 'value_silver', 'value_mush'];
}

function dotLootRaw($value): array
{
	$raw = is_array($value) ? $value : json_decode((string) $value, true);
	if (!is_array($raw)) return [];
	$out = [];
	foreach (dotItemSaveKeys() as $key) $out[$key] = (int) ($raw[$key] ?? 0);
	return ((int) ($out['type'] ?? 0) > 0) ? $out : [];
}

function buildDotSavePacket(array $s): string
{
	// 🔬 PROBE: ayırt edici değerlerle "save uygulanıyor mu" testi.
	// Ekranda "33/77" görünürse save işleniyor; 3 daireden birine ikon düşerse
	// buff yuvaları da doğru. Değerler DB'ye YAZILMAZ, yalnız kabloya çıkar.
	if (!empty($GLOBALS['dotSaveProbe'])) {
		$s = array_merge($s, [
			'room' => 33,
			'rooms_total' => 77,
			'buffs' => json_encode([[1, 5, 5, 25]]), // [tip, origSüre, süre, güç]
			'latest_buff_type' => 1,
		]);
	}

	$f = array_fill(0, DOT_SAVE_SLOTS, 0);
	$f[0]  = (int) ($s['seed'] ?? 0);
	$f[1]  = (int) ($s['look'] ?? 0);
	$f[2]  = (int) ($s['hp'] ?? 0);
	$f[3]  = (int) ($s['hp_last'] ?? 0);
	$f[4]  = (int) ($s['hp_max'] ?? 0);

	// 3 blessing + 3 curse yuvası: tip / (kalan süre*10000+güç) /
	// orijinal süre paralel dizilerde.
	for ($i = 0; $i < 3; $i++) {
		$f[5 + $i]  = dotBuffField($s['buffs'] ?? null, 0, $i);    // playerbuff
		$f[8 + $i]  = dotBuffField($s['debuffs'] ?? null, 0, $i);  // playerdebuff
		$f[11 + $i] = dotBuffWireValue($s['buffs'] ?? null, $i);   // playerbuffpower
		$f[42 + $i] = dotBuffField($s['buffs'] ?? null, 1, $i);    // playerbufforigduration
		$f[45 + $i] = dotBuffField($s['debuffs'] ?? null, 1, $i);  // playerdebufforigduration
	}
	// Curse packed değerleri iki ayrı alana bölünmüş (protokolün büyüme izi): 14 + 40..41
	$f[14] = dotBuffWireValue($s['debuffs'] ?? null, 0);
	$f[40] = dotBuffWireValue($s['debuffs'] ?? null, 1);
	$f[41] = dotBuffWireValue($s['debuffs'] ?? null, 2);

	$f[15] = (int) ($s['status'] ?? 0);
	$f[16] = (int) ($s['floor'] ?? 0);
	$f[17] = (int) ($s['room'] ?? 0);
	$f[18] = (int) ($s['rooms_total'] ?? 0);

	// ★★★ SLOT ANLAMLARI — içerik ve kapı ekranı aynı StepType dizisini farklı
	// durumlarda kullanıyor:
	//     if (Status == 100) → Proceed
	//     if (Status ∉ {10,11,12}) → hiçbir etkileşim YOK
	//     stepIdx = Status - 10;  step = StepType[stepIdx]
	//
	//   İçerik fazında [19][20][21] = odanın üç ardışık adımı (Status-10).
	//   Decision(1) fazında [19][20] = SOL / SAĞ KAPI TİPİ. Kesin kanıt:
	//   `EnterDungeonRoomCommand.DoExecute` seçilen tarafı StepType[0/1]'den okur;
	//   1002/1004/1005 ise WithKey bayrağıyla 5/6 gönderir.
	//
	$doors = dotCurrentDoors($s);
	if ((int) ($s['status'] ?? DOT_STATUS_NONE) === DOT_STATUS_DECISION) {
		$f[19] = (int) $doors['left']['s'];
		$f[20] = (int) $doors['right']['s'];
	} else {
		$f[19] = (int) ($s['step_type'] ?? 0);
		$f[22] = dotWireStepValue((int) ($s['step_type'] ?? 0), (int) ($s['step_value'] ?? 0));
		// 2. ve 3. içerik adımı henüz üretilmiyor; Status hiç 11/12 olmuyor.
	}

	// [25][26] = SOL / SAĞ `DungeonTrap`; kapı tipi değildir. `DotTutorial` bu iki
	// alanı yalnız tuzak eğitimi/Defuse seçimi için okur.
	$f[25] = (int) $doors['left']['t'];
	$f[26] = (int) $doors['right']['t'];

	// 27..38 = fiziksel ödül eşyası bloğu; 0 = "eşya yok".
	$loot = dotLootRaw($s['loot_item_data'] ?? '');
	if ($loot) {
		foreach (dotItemSaveKeys() as $i => $key) $f[27 + $i] = (int) $loot[$key];
	}

	$f[39] = (int) ($s['dkeys'] ?? 0);
	$f[48] = (int) ($s['latest_buff_type'] ?? 0);
	$f[49] = (int) ($s['is_ultimate'] ?? 0);   // dungeonmode

	return 'iadungeon.iadungeonsave:' . implode('/', $f);
}

/** buffs/debuffs JSON'undan n. kaydın belirli alanını okur ([type,origDur,dur,power]). */
function dotBuffField(?string $json, int $field, int $index = 0): int
{
	if ($json === null || $json === '') return 0;
	$arr = json_decode($json, true);
	if (!is_array($arr) || !isset($arr[$index]) || !is_array($arr[$index])) return 0;
	return (int) ($arr[$index][$field] ?? 0);
}

/**
 * Client wire format: DungeonBuff.ctor ikinci argümanını
 * `Duration * 10000 + Power` olarak açar. DB satırında kalan süre index 2,
 * güç index 3'tedir. Güç remainder olduğu için 0..9999'a sınırlıdır.
 */
function dotBuffWireValue(?string $json, int $index = 0): int
{
	$duration = max(0, dotBuffField($json, 2, $index));
	$power = max(0, min(9999, dotBuffField($json, 3, $index)));
	return ($duration * 10000) + $power;
}

/**
 * `iamap`'e konulabilecek GÜVENLİ canavar yüzü.
 *
 * ★ HAYATİ KURAL: `bossFaceId` olarak giden değer için client
 * `monsters_dot_sd/m####_dot_sd` asset'ini istiyor. Olmayan asset →
 * **sessiz sonsuz loading** (konsolda hata YOK). Bkz. DOT_PROTOCOL §A7c.
 *
 * ⚠️ 2026-08-04: sadece "5000–5239 aralığında mı" bakmak YETMİYOR —
 * bu aralıkta iki ID'nin dosyası hiç yok. Diskten doğrulandı:
 *   res/sfgame3/assets/sfprod15.200.956.*   → WebGL/monsters_dot_sd altında
 *   5151 ve 5195 EKSİK (240 ID beklenirken 238 dosya var).
 * Harness bu listeyi dosya sistemi üzerinden yeniden türetip kilitliyor.
 */
const DOT_FACE_MISSING = [5151, 5195];

/**
 * Client'ın TANIDIĞI tüm canavar ID'leri (dört temanın birleşimi).
 * Bu küme `sf/dot_themes.json` üretilirken **asset dosyası diskte doğrulanarak**
 * süzülüyor; yani buradaki her ID'nin `monsters_dot_sd/mNNNN_dot_sd` karşılığı var.
 */
function dotAllFaceIds(): array
{
	static $set = null;
	if ($set !== null) return $set;
	$set = [];
	foreach (dotThemeData() as $t) {
		foreach (array_merge($t['canavarlar'] ?? [], $t['bosslar'] ?? []) as $id) $set[(int) $id] = true;
	}
	return $set;
}

/**
 * ⚠️ ARALIK KONTROLÜ YETMEZ. Eskiden "5000-5239 arası mı" bakılıyordu; tema verisi
 * gelince aralık 1-5239'a genişledi ve o aralıkta asset'i OLMAYAN yüzlerce ID var
 * (4, 25, 400 …). Artık **üyelik** kontrol ediliyor: ID gerçekten bir temanın
 * listesinde ve dosyası diskte varsa geçer. Tek bir 404 = sessiz sonsuz loading.
 */
function dotSafeFaceId(int $id): int
{
	$set = dotAllFaceIds();
	if ($id > 0 && isset($set[$id]) && !in_array($id, DOT_FACE_MISSING, true)) return $id;
	if ($set) { foreach ($set as $k => $_) return $k; }   // veri varsa ilk geçerli ID
	return DOT_BOSS_FIRST;                                // veri hiç yoksa son çare
}

/**
 * `iamap` — kat özeti. ★★★ BİÇİM ÇÖZÜLDÜ (2026-08-04).
 *
 * 7 tahmin turu sonuç vermemişti; bu kez client'ın KENDİ KODU okundu.
 * Unity WebGL build'i "name" custom section'ını koruyor, yani IL2CPP metot
 * adları wasm içinde duruyor:
 *   Build/49512cbacaf9d9806d56a7c446b9cfd2.wasm.gz  (aslında SIKIŞTIRILMAMIŞ wasm)
 *   → `DungeonResponseHandler_DungeonMap_mB71533…` gövdesi.
 *
 * Ayrıştırıcının birebir davranışı:
 *
 *   arr = response["iamap"] değerleri            // '/' ile bölünmüş long dizisi
 *   startRoom = 1                                 // ★ SUNUCU GÖNDERMİYOR, client sayıyor
 *   i = 0
 *   while (i < arr.Length) {
 *       if (arr.Length <= i + 2) { hata; dur }    // her kat en az 3 değer
 *       roomCount  = arr[i]
 *       bossFaceId = arr[i+1]
 *       extraCount = arr[i+2]                     // negatifse hata; dur
 *       i += 3
 *       floor = new DungeonFloorData(
 *                   startRoom,
 *                   startRoom + roomCount - 1,    // ← EndRoom TÜRETİLİYOR
 *                   bossFaceId,
 *                   extraCount)
 *       startRoom += roomCount
 *       for (k = 0; k < extraCount; k++) {
 *           if (i >= arr.Length) { hata; dur }
 *           floor.Extra[k] = { StepType       = (int) arr[i],
 *                              HasBeenVisited =       arr[i] > 0 }   // ★ TEK DEĞER
 *           i++
 *       }
 *       list.Add(floor)
 *   }
 *
 * Bundan çıkan üç kritik sonuç — önceki 7 denemenin hepsi bunlardan birini kaçırmıştı:
 *  1. Kat başlığı **3 değer**, 4 değil. `StartRoom`/`EndRoom` KABLODA YOK; client
 *     1'den başlayıp `roomCount` toplayarak kendisi hesaplıyor. (3. deneme `EndRoom=25`
 *     gönderdiği için hizalama kayıyor, kayan değer bossFaceId slotuna düşüp
 *     `m0025_dot_sd` → 404 → sessiz sonsuz loading üretiyordu. HAR'daki 404 kümesi
 *     "her değer canavar sanılıyor" diye yorumlanmıştı; gerçekte MİSPARSE'ın izleriydi.)
 *  2. Oda başına **1 değer**, 2 değil: `HasBeenVisited` ayrı alan değil, aynı değerin
 *     `> 0` olup olmamasından türetiliyor. Yani "gezilmemiş oda" = **0**.
 *  3. `(N)` parantez sayısı handler tarafından KULLANILMIYOR — `Response.Parse` onu
 *     yalnız `!= 0` diye kapı olarak sınıyor, gövde her hâlükârda '/' ile bölünüyor.
 *     Kardeş paket `dungeonenemieslight(N)` de kayıt sayısı gönderiyor; aynısını yapıyoruz.
 *
 * Araç: `scratchpad/wasmfn.js` (bu turda yazıldı) — `node wasmfn.js <wasm> full <adRegex>`
 */
function buildDotMapPacket(array $s): string
{
	$map = json_decode((string) ($s['map'] ?? ''), true);
	if (!is_array($map) || !$map) return '';

	$perFloor = dotRoomsPerFloor();
	$floors = dotFloorCount();
	$roomsTotal = dotRoomsTotal();
	$currentRoom = max(0, (int) ($s['room'] ?? 0));

	$out = [];
	$first = 1;
	for ($fl = 1; $fl <= $floors; $fl++) {
		// Son kat, bölünmeden artan odaları da yutar; böylece katların toplamı
		// her zaman roomsTotal eder ve client'ın saydığı EndRoom bizimkiyle uyuşur.
		$last = ($fl === $floors) ? $roomsTotal : ($fl * $perFloor);
		if ($last < $first) break;

		// ⚠️ 2026-08-10: varsayılan 0 DEĞİL. Boss bulunamayan bir katta 0 göndermek
		// client'ı `monsters_dot_sd/m0000_dot_sd` istemeye götürebilir → 404 →
		// SESSİZ SONSUZ LOADING (portal hiç açılmaz, yalnız tık sesi gelir).
		// `dotSafeFaceId()` her durumda asset'i GARANTİLİ bir ID döndürür; en fazla
		// boş bir katta biraz alakasız portre görünür — kilitlenmeye yeğdir.
		$bossFace = dotSafeFaceId(0);
		$extra = [];
		for ($i = $first; $i <= $last; $i++) {
			$r = $map[$i - 1] ?? null;
			$step = is_array($r) ? (int) $r['s'] : DOT_STEP_EMPTY;
			if ($step === DOT_STEP_MINIBOSS || $step === DOT_STEP_BOSS) {
				$bossFace = dotSafeFaceId((int) ($r['v'] ?? 0));
			}
			// Henüz varılmamış oda 0 gider → client onu "gezilmemiş" çiziyor.
			// (dotGenerateMap hiç 0 step üretmiyor, yani gezilen oda 0 olamaz.)
			$extra[] = ($i < $currentRoom) ? $step : 0;
		}

		$out[] = $last - $first + 1;   // roomCount
		$out[] = $bossFace;            // bossFaceId — asset'i GARANTİLİ
		$out[] = count($extra);        // extraCount
		foreach ($extra as $e) $out[] = $e;

		$first = $last + 1;
	}
	if (!$out) return '';

	return 'iamap(' . $floors . '):' . implode('/', $out);
}

/**
 * İstatistik paketleri.
 *
 * 🔬 PROBE MODU (`$dotStatsProbe`): alan sırasını TEK TURDA öğrenmek için ayırt
 * edici değerler gönderilir. Oyuncu ekrandaki hangi sayaçta hangi sayıyı gördüğünü
 * söyleyince sıra kesinleşir. DB'ye YAZILMAZ — yalnız kabloya çıkar.
 * Sıra doğrulanınca bu bayrak kapatılır.
 */
function buildDotStatsPackets(array $s): array
{
	// ★ ALAN SIRASI OYUN-İÇİ DOĞRULANDI (2026-07-19, probe 100+i / ekran görüntüsü):
	//   0 items(sandık=100) · 1 epics(kılıç=101) · 2 keys(anahtar=102)
	//   3 gold → **SILVER** (para=1, yani 103 silver ÷ 100) · 4 attempts(kafatası=104)
	// ⚠️ Liste UZUN olmalı: kısa liste (11/6 değer) client'ın TÜM DoT arayüzünü düşürüyor.
	//    32 değer doğrulandı → sabit uzunluk, kullanılmayanlar 0.
	if (!empty($GLOBALS['dotStatsProbe'])) {
		// 2026-07-19 REGRESYON DERSİ: 11/22/33… ile 11 ve 6 değer gönderilince client'ın
		// TÜM DoT arayüzü düştü (portal bile açılmadı). En olası neden: handler SABİT
		// indeks okuyor, liste kısa kalınca IndexOutOfRange → model hiç kurulmuyor.
		//
		// Yeni probe iki sorunu birden çözüyor:
		//   1) Liste UZUN (32 değer) → indeks taşması imkânsız, fazlası yok sayılır.
		//   2) Her değer KENDİ İNDEKSİNİ söylüyor (100+i / 200+i) → ekranda "107" gören
		//      sayaç indeks 7'dir. Tek turda tüm eşleme çıkar.
		$a = [];
		for ($i = 0; $i < 32; $i++) $a[] = 100 + $i;
		$b = [];
		for ($i = 0; $i < 32; $i++) $b[] = 200 + $i;
		return [
			'iadungeonstats:' . implode('/', $a),
			'iadungeonstatstotal:' . implode('/', $b),
		];
	}
	$stats = [
		(int) ($s['run_items'] ?? 0), (int) ($s['run_epics'] ?? 0), (int) ($s['run_keys'] ?? 0),
		(int) ($s['run_gold'] ?? 0), (int) ($s['attempts'] ?? 0),
		// 5..10 = önceki koşu (sıra HENÜZ doğrulanmadı — UI'da görünen sayaç yok)
		(int) ($s['prev_items'] ?? 0), (int) ($s['prev_epics'] ?? 0), (int) ($s['prev_keys'] ?? 0),
		(int) ($s['prev_gold'] ?? 0), (int) ($s['prev_room'] ?? 0), (int) ($s['prev_attempts'] ?? 0),
	];
	$total = [
		(int) ($s['complete_runs'] ?? 0), (int) ($s['attempts_best'] ?? 0),
		(int) ($s['total_monsters'] ?? 0), (int) ($s['total_epics'] ?? 0),
		(int) ($s['total_gold'] ?? 0), (int) ($s['total_legendaries'] ?? 0),
	];
	return [
		'iadungeonstats:' . implode('/', dotPadList($stats)),
		'iadungeonstatstotal:' . implode('/', dotPadList($total)),
	];
}

/** Listeyi sabit uzunluğa 0 ile tamamlar (kısa liste client'ı düşürüyor — bkz. yukarı). */
function dotPadList(array $v, int $len = 32): array
{
	for ($i = count($v); $i < $len; $i++) $v[$i] = 0;
	return array_slice($v, 0, $len);
}

/**
 * `iadungeon20cost` (client: `Dungeon20Cost`) — muhtemelen GİRİŞ HAKKI / deneme
 * maliyeti tablosu. Bölge ekranındaki kırmızı gözün altındaki **"0/0"** sayacının
 * bundan beslendiğinden şüpheleniliyor: 0/0 iken ENTER hiçbir şey yapmıyor.
 * İlgili alanlar: `DotEnterMushroomCost`, `DotFullLifeMushroomCost`, `IADungeonLastTry`.
 *
 * 🔬 Bu paket GÖRÜNTÜLENEN sayı taşıyor (yapısal değil) → self-index probe burada
 * çalışır (stats'te çalıştı, iamap'te çalışmadı — bkz. DECISIONS).
 */
function buildDotCostPacket(array $s): string
{
	if (!empty($GLOBALS['dotCostProbe'])) {
		$p = [];
		for ($i = 0; $i < 32; $i++) $p[] = 100 + $i;
		return 'iadungeon20cost:' . implode('/', $p);
	}
	// ★ DİRİLTME BEDELİ — araştırma §3.2 (oyun-içi ekranla da uyumlu):
	// "+%20 can" ilk kullanımda **10**, ikincide **15**, üçüncü ve sonrasında **20** mantar.
	// ⚠️ Önceki tablo `5*i*i` ile üretiliyordu ve ilk değeri 0'dı ⇒ ekranda
	// "+20% HIT POINTS ()" boş parantez ve "+0% (0)" çıkıyordu (oyun-içi görüldü).
	/* ★★★ BU PAKET **TEK SAYI** TAŞIR — liste DEĞİL (D-187).
	 *
	 * `DungeonResponseHandler_Dungeon20Cost` gövdesi:
	 *     deger = ResponseHelper.AsLong( dict[anahtar] );   // TEK skaler
	 *     deger = (deger << 32) >> 32;                      // int32'ye kırp
	 *     Dungeons.field352 = deger;
	 *
	 * 32 elemanlı `10/15/20/…` gönderdiğimizde `AsLong` çözemiyordu ⇒ ekranda
	 * **"+20% HIT POINTS ()"** boş parantez çıkıyordu (oyun-içi bildirildi).
	 * Değer "+%20 doldur" düğmesinin BİR SONRAKİ bedeli; her diriltmede artar.
	 */
	return 'iadungeon20cost:' . dotReviveCost(max(0, (int) ($s['revives'] ?? 0)));
}

/**
 * n. diriltmenin mantar bedeli (0 tabanlı) — araştırma §3.2: **10 / 15 / 20…**
 *
 * ⚠️ TEK DOĞRULUK KAYNAĞI. `iadungeon20cost` paketi de, `dotHandleGetLife`teki
 *    tahsilat da buradan okur; ikisi ayrışırsa oyuncu ekranda bir fiyat görüp
 *    başka bir fiyat öder.
 */
function dotReviveCost(int $n): int
{
	return $n <= 0 ? 10 : ($n === 1 ? 15 : 20);
}

/** Bir diriltme adımının can katkısı — ekrandaki düğme "+20% HIT POINTS" diyor. */
const DOT_REVIVE_STEP_PCT = 0.20;

/** Oyuncunun DoT can havuzu (dövüş HP'siyle aynı formül). */
function dotPlayerMaxHp($acc): int
{
	try {
		$acc->NewEntity();
		return max(1, (int) $acc->maxHp);
	} catch (Throwable $e) {
		return 1000;
	}
}

/**
 * `IADungeonStart` — args: [modus(=IADungeonType), ultimate(0/1)].
 * Oyun-içi logdan doğrulandı: ["4","0"] normal, ["4","1"] Ultimate.
 */
function dotHandleStart(PDO $db, $acc, array $args, int $now, array &$ret): void
{
	$playerId = (int) ($acc->data['ID'] ?? 0);
	if ($playerId <= 0) return;
	$minLevel = max(1, (int) ($GLOBALS['dotMinLevel'] ?? 50));
	if ((int) ($acc->data['lvl'] ?? 0) < $minLevel) {
		$ret[] = 'error:dot level';
		return;
	}

	$ultimate = ((int) ($args[1] ?? 0)) === 1 ? 1 : 0;
	$phase = getDotPhase($now, $db);
	$type = (int) $phase['type'];
	$eventStart = (int) $phase['start'];

	// ★★★ 2026-08-11 — DEVAM EDEN KOŞU SIFIRLANMAMALI.
	//
	// Ölüm ekranındaki **CONTINUE** ve kat seçimindeki ENTER, client'ta yine
	// `IADungeonStart` gönderiyor. Bu fonksiyon her çağrıda SIFIRDAN koşu
	// yazdığı için oyuncu 26/100'deyken CONTINUE'ya basınca her şeyini
	// kaybediyordu. Aynı sebep "çık-gir yapınca baştan başlıyor"un da kaynağı.
	//
	// ⇒ Geçerli ve BİTMEMİŞ bir koşu varsa YENİDEN KURMUYORUZ: mevcut durumu
	//   olduğu gibi geri gönderip çıkıyoruz. Ücret de tekrar alınmıyor
	//   (yukarıdaki tahsilat bu noktadan sonra çalışmaz).
	$existing = dotLoadState($db, $playerId);
	$sameEvent = isset($existing['seed'])
		&& (int) ($existing['event_start'] ?? 0) === $eventStart;
	$canContinue = in_array((string) $phase['phase'], ['open', 'grace'], true);
	if ($canContinue && $sameEvent && !dotStateIsStale($existing)) {
		$st = (int) ($existing['status'] ?? 0);
		// The current client build does not send IADungeonEnd after the final
		// DungeonEndScreen item is pocketed; it closes to mode selection directly.
		// Completed + empty reward queue therefore means "ready for another run",
		// not an in-progress run to resume. Completed runs with pending items still
		// resume the victory screen so no reward can be skipped or duplicated.
		$finishedAndClaimed = $st === DOT_STATUS_COMPLETED && !dotQueuedLootItems($existing);
		if ($st !== DOT_STATUS_NONE && !$finishedAndClaimed) {
			// ★ D-183: ÖLÜ koşuya dönüş. Dil dosyası (`dot_tutorial_text_03`):
			// "…yeterince can topladığınızda KALDIĞINIZ YERDEN devam edebilirsiniz."
			// Yani ölüm koşuyu bitirmez; oda/anahtar/altın korunur, sadece dışarı
			// atar. Can havuzu eşiği geçtiyse koşuyu O CANLA yeniden ayağa kaldır.
			// Eşik geçilmediyse durumu DEAD bırak — client iyileşme ekranında tutar.
			if ($st === DOT_STATUS_DEAD) {
				$pct = dotLifePercent(dotLifeStamp($db, $playerId), $now);
				if ($pct >= DOT_LIFE_MIN_ENTER_PCT) {
					$maxHp = max(1, (int) ($existing['hp_max'] ?? 1));
					$hp = max(1, (int) round($maxHp * $pct));
					$existing['hp'] = $hp;
					$existing['hp_last'] = $hp;
					$existing['status'] = dotResumeStatus($existing);
					dotApplyReentryGemEffects($existing);
					dotSaveState($db, $playerId, [
						'hp' => $existing['hp'],
						'hp_last' => $existing['hp_last'], // animasyon oynatma: bkz. D-179
						'status' => $existing['status'],
						'buffs' => $existing['buffs'] ?? '[]',
						'debuffs' => $existing['debuffs'] ?? '[]',
						'used_buffs' => $existing['used_buffs'] ?? '[]',
						'used_debuffs' => $existing['used_debuffs'] ?? '[]',
						'latest_buff_type' => (int) ($existing['latest_buff_type'] ?? 0),
					]);
				}
			}
			appendDotRunPackets($db, $ret, $playerId, $now);
			return;
		}
	}

	// Grace yalnız daha önce başlanmış, aynı event kimliğindeki koşuyu bitirmek
	// içindir. Kapalı/cooldown fazında da yeni koşu oluşturulmaz. Bu kontrolün
	// mevcut koşu kontrolünden SONRA olması grace devamlılığını sağlar.
	if ((string) $phase['phase'] !== 'open') {
		$ret[] = 'error:dot closed';
		return;
	}

	// ★★★ ULTIMATE MOD ÜCRETİ — 2026-08-10'da eklendi (oyun-içi bildirildi: "ücretli
	// olana girdim, mantar çekmedi"). Öncesinde Ultimate BEDAVAYDI: 3× kaynak/altın
	// ve final boss'ta 1 yerine 3 efsanevi eşya veriyordu ⇒ açık istismar.
	//
	// Fiyat CLIENT'TA GÖMÜLÜ: `ADotModeSelectScreen.SetUltimateEnterButtonValues`
	// gövdesinde `i32.const 650`. Buton da yalnız oyuncunun ≥650 mantarı varken
	// aktif — ama bu YALNIZCA arayüz kısıtı, gerçek tahsilat sunucunun işi.
	//
	// ⚠️ Tahsilat TEK SORGUDA, ATOMİK ve KORUMALI:
	//    `WHERE ID = … AND CAST(mush AS SIGNED) >= :cost`
	//    Önce okuyup sonra yazmak yarış durumunda bakiyeyi negatife düşürebilir;
	//    koşul UPDATE'in içinde olduğu için ya hepsi olur ya hiçbiri.
	//    `rowCount() < 1` = yeterli bakiye yoktu.
	// ℹ️ `CAST` bu şemada ZORUNLU DEĞİL — ölçüldü, `players.mush` **bigint**, yani
	//    Bugs.txt'teki string-karşılaştırma tuzağı burada geçerli değil (harness
	//    bunu da kanıtlıyor: CAST'siz sürüm de 9 >= 650'yi reddediyor). Yine de
	//    `req.php:2449` Hellevator biletindeki desenle aynı kalsın diye korundu;
	//    sütun tipi ileride değişirse ücretsiz sigorta.
	// ⚠️ Ücret ALINAMAZSA koşu OLUŞTURULMAZ — önce tahsil, sonra durum yazımı.
	if ($ultimate === 1) {
		$cost = max(0, (int) ($GLOBALS['dotUltimateCost'] ?? 650));
		if ($cost > 0) {
			$pay = $db->prepare(
				"UPDATE players SET mush = CAST(mush AS SIGNED) - :cost
				 WHERE ID = :id AND CAST(mush AS SIGNED) >= :cost2"
			);
			$pay->bindValue(':cost', $cost, PDO::PARAM_INT);
			$pay->bindValue(':cost2', $cost, PDO::PARAM_INT);
			$pay->bindValue(':id', $playerId, PDO::PARAM_INT);
			$pay->execute();
			if ($pay->rowCount() < 1) {
				// Yeterli mantar yok (ya da yarışta başkası harcadı) → koşu AÇILMAZ.
				exit('&Error:need more mushrooms');
			}
			// Bellekteki kopya da düşülür — `getPlayerSave()` bunu okuyor.
			$acc->data['mush'] = max(0, (int) ($acc->data['mush'] ?? 0) - $cost);

			// ★ 2026-08-10: EKRANDAKİ SAYAÇ da güncellenmeli.
			// Oyun-içi bildirildi: *"aldığım anda gitmedi, çık gir yapınca gitti."*
			// Para gerçekten düşüyordu (DB doğru), ama yanıtta client'a yeni bakiye
			// söylenmediği için sayaç bir sonraki tam senkrona kadar eski kalıyordu.
			// `mush` playerSave'in **14** ve **437**. slotlarında; güncel save'i
			// göndermek sayacı anında düzeltiyor. Kod tabanındaki standart desen
			// (`req.php` içinde ~20 yerde aynısı var).
			$ret[] = 'ownplayersave.playerSave:' . $acc->getPlayerSave();
		}
	}

	$prev = dotLoadState($db, $playerId);
	$sameEvent = (int) ($prev['event_start'] ?? 0) === $eventStart
		&& (int) ($prev['dungeon_type'] ?? 0) === $type;
	$seed = random_int(1, 0x7FFFFFFF);
	$maxHp = dotPlayerMaxHp($acc);
	// ★ Harita TEMAYA göre üretilir: canavar/boss havuzu temanın kendi kümesi.
	$map = dotGenerateMap($seed, $ultimate === 1, $type);
	// `look` = oda görsel seti. Asset'ler tema başına DÖRT set ve **1-tabanlı**
	// (`dot/gloria_rooms01..04`, `treat_rooms01..04`, …). 0 göndermek client'ı var
	// olmayan bir bundle'ı beklerken bırakabilir → sonsuz loading şüphelisi.
	// Probe süresince SABİT 1; doğrulanınca rastgeleye çevrilecek.
	$look = max(1, min(4, (int) ($GLOBALS['dotLook'] ?? 1)));

	$s = [
		'seed' => $seed,
		'look' => $look,
		'dungeon_type' => $type,
		'event_start' => $eventStart,
		'is_ultimate' => $ultimate,
		'status' => DOT_STATUS_DECISION,
		'floor' => 1,
		'room' => 1,
		'rooms_total' => dotRoomsTotal(),
		'dkeys' => 0,
		'keys_last' => 0,
		'hp' => $maxHp,
		'hp_last' => $maxHp,
		'hp_max' => $maxHp,
		// 1. oda GİRİŞ odası: nötr bırakılıyor. status=Decision iken steptype=Trap göndermek
		// çelişkili (client hem kapı seçimi hem tuzak bekler) → sonsuz loading şüphelisi.
		// Aşağıda dotApplyRoomToState bu nötr alanları gerçek birinci oda içeriğiyle doldurur.
		'step_type' => DOT_STEP_NONE,
		'step_value' => 0,
		'door_trap' => 0,
		'loot_item' => 0,
		'loot_item_data' => '',
		'pending_items' => '[]',
		'pending_effects' => '[]',
		'loot_after_status' => DOT_STATUS_ROOM_DONE,
		'latest_buff_type' => 0,
		'buffs' => '[]',
		'debuffs' => '[]',
		'used_buffs' => '[]',
		'used_debuffs' => '[]',
		'merchant' => '[]',
		'merchant_rerolls' => 0,
		'gems' => '[]',
		'gem_offers' => '[]',
		'map' => json_encode($map),
		// koşu istatistikleri sıfırlanır, ÖNCEKİ koşu saklanır
		'run_items' => 0, 'run_epics' => 0, 'run_keys' => 0, 'run_gold' => 0,
		'attempts' => ($sameEvent ? (int) ($prev['attempts'] ?? 0) : 0) + 1,
		'prev_items' => (int) ($prev['run_items'] ?? 0),
		'prev_epics' => (int) ($prev['run_epics'] ?? 0),
		'prev_keys' => (int) ($prev['run_keys'] ?? 0),
		'prev_gold' => (int) ($prev['run_gold'] ?? 0),
		'prev_room' => (int) ($prev['room'] ?? 0),
		'prev_attempts' => (int) ($prev['attempts'] ?? 0),
		'complete_runs' => (int) ($prev['complete_runs'] ?? 0),
		'attempts_best' => (int) ($prev['attempts_best'] ?? 0),
		'total_monsters' => (int) ($prev['total_monsters'] ?? 0),
		'total_epics' => (int) ($prev['total_epics'] ?? 0),
		'total_gold' => (int) ($prev['total_gold'] ?? 0),
		'total_legendaries' => (int) ($prev['total_legendaries'] ?? 0),
		'last_try' => $now,
		'hp_regen_stamp' => $now,
	];
	// Do not leave a new run at room=1 + Decision: the overview labels a Decision
	// as the NEXT room, so that state starts at 2/100. Publishing room 1's actual
	// content preserves all 100 rooms and opens the correct first encounter.
	dotApplyRoomToState($s, $map);
	dotSaveState($db, $playerId, $s);
	appendDotRunPackets($db, $ret, $playerId, $now);
}

/**
 * Koşu durumunu anlatan paketleri ekler (start / interact / poll sonrası).
 *
 * ⚠️ `$dotPackets` (settings.php) hangi paketlerin gideceğini seçer; client
 * "sonsuz loading"e girdiğinde suçluyu izole etmek için tek tek kapatılabilir.
 *
 * 2026-08-04 itibarıyla `save` ve `map` biçimleri TAHMİN DEĞİL, client'ın kendi
 * kodundan çıkarıldı (save → [MessageOrder] öznitelikleri, map → WASM handler
 * gövdesi). `stats` zaten oyun-içi doğrulanmıştı.
 *
 * `$dotVerified` ise ayrı bir kapı: POLL yanıtına yalnız OYUN-İÇİ doğrulanmış
 * paketler girer. Reconnect testinde save/stats/cost/map/lists birlikte doğrulandı;
 * cost fiyatı, map ise bölge kartlarını yeniden yüklemede ayakta tutar.
 */
/**
 * ★ 2026-08-10 — BAYAT KOŞU KORUMASI (D-168 devamı).
 *
 * D-168'de tüm enum sabitleri 2'ye bölündü. `dot_state`'te ESKİ sabitlerle yazılmış
 * satırlar kalabiliyor: `status = 2` gibi, artık client enum'unda KARŞILIĞI OLMAYAN
 * değerler. Böyle bir koşuyu göndermek client'ı tanımsız duruma sokuyor — portal
 * bile açılmıyor, yalnız tık sesi geliyor. (Bu, düzeltmeden sonra oyun-içi ölçüldü.)
 *
 * Çözüm SİLMEK DEĞİL: satır olduğu gibi bırakılıyor, yalnızca paketleri
 * GÖNDERİLMİYOR. Client "aktif koşu yok" görüp mod seçimini açıyor, oyuncu
 * moda basınca `IADungeonStart` satırın üstüne temiz bir koşu yazıyor.
 * Böylece `total_*` / `prev_*` istatistikleri de korunuyor.
 */
/**
 * Bulunulan odanın SOL/SAĞ kapı tanımları. Harita eski biçimdeyse (kapısız)
 * güvenli varsayılan döner: iki taraf da "bilinmeyen", tuzaksız.
 * @return array{left:array{s:int,t:int,c:int},right:array{s:int,t:int,c:int}}
 */
function dotCurrentDoors(array $s): array
{
	$fallback = ['left' => ['s' => DOT_STEP_DARK, 't' => 0, 'c' => 0],
		'right' => ['s' => DOT_STEP_DARK, 't' => 0, 'c' => 0]];
	$map = json_decode((string) ($s['map'] ?? ''), true);
	$room = max(1, (int) ($s['room'] ?? 1));
	$r = is_array($map) ? ($map[$room - 1] ?? null) : null;
	if (!is_array($r) || !isset($r['dl'], $r['dr'])) return $fallback;
	return [
		'left'  => ['s' => (int) ($r['dl']['s'] ?? DOT_STEP_DARK), 't' => (int) ($r['dl']['t'] ?? 0), 'c' => (int) ($r['dl']['c'] ?? 0)],
		'right' => ['s' => (int) ($r['dr']['s'] ?? DOT_STEP_DARK), 't' => (int) ($r['dr']['t'] ?? 0), 'c' => (int) ($r['dr']['c'] ?? 0)],
	];
}

/** Upgrade an active pre-branch run in place without resetting room or rewards. */
function dotUpgradeDoorBranches(PDO $db, int $playerId, array &$s): bool
{
	$map = json_decode((string) ($s['map'] ?? ''), true);
	if (!is_array($map) || !$map) return false;
	$seed = max(1, (int) ($s['seed'] ?? 1));
	$changed = dotAttachDoorBranches($map, $seed, false);
	if (dotRepairMapInvariants($map, $seed)) $changed = true;
	if (!$changed) return false;
	$s['map'] = json_encode($map);
	dotSaveState($db, $playerId, ['map' => $s['map']]);
	return true;
}

/**
 * Sunucunun üretebileceği TÜM `DungeonStep` değerleri — tek doğruluk kaynağı.
 *
 * ⚠️ Bu liste `dotGenerateMap()` ile AYNI ANDA büyümeli. 2026-08-11'de tam bu
 * yüzden bir hata yaşandı: 28 yeni oda tipi üretime girdi ama `dotStateIsStale()`
 * içindeki sabit liste güncellenmeyince **taze koşular "bayat" sayılıp hiç
 * gönderilmedi**. Harness yakaladı; artık iki taraf da buradan besleniyor.
 */
function dotValidStepTypes(): array
{
	static $v = null;
	if ($v !== null) return $v;
	// ⚠️ Client'ta ODA SINIFI OLAN tipler — `DungeonRoomScreen.CreateRoom` eşikleri.
	// Trap(50) ve Loot*(900-909) BİLEREK YOK: onlar oda değil (bkz. dotGenerateMap).
	return $v = array_merge([
		DOT_STEP_NONE, DOT_STEP_MONSTER, DOT_STEP_MONSTER_WEAK, DOT_STEP_MONSTER_STRONG,
		DOT_STEP_MINIBOSS, DOT_STEP_BOSS, DOT_STEP_CONTAINER, DOT_STEP_EMPTY,
	], dotSpecialRoomPool());
}

function dotStateIsStale(array $s): bool
{
	$validStatus = [DOT_STATUS_NONE, DOT_STATUS_DECISION, DOT_STATUS_STEP1, DOT_STATUS_STEP2,
		DOT_STATUS_STEP3, DOT_STATUS_ROOM_DONE, DOT_STATUS_DEAD, DOT_STATUS_COMPLETED];
	if (!in_array((int) ($s['status'] ?? 0), $validStatus, true)) return true;

	// Harita eski sabitlerle üretilmişse oda içerikleri de anlamsızdır.
	$map = json_decode((string) ($s['map'] ?? ''), true);
	if (!is_array($map) || !$map) return true;
	$validSteps = dotValidStepTypes();
	foreach ($map as $r) {
		if (!is_array($r)) return true;
		// İki kapılı biçimden ÖNCE üretilmiş harita → yenilensin (kapılar boş kalırdı).
		if (!isset($r['dl'], $r['dr'])) return true;
		$st = (int) ($r['s'] ?? -1);
		if ($st >= DOT_STEP_SPECIAL_FIRST && $st <= DOT_STEP_SPECIAL_LAST) {
			if (in_array($st, DOT_SPECIAL_MISSING, true)) return true; // asset yok → 404
			continue;
		}
		if (!in_array($st, $validSteps, true)) return true;
	}
	return false;
}

function appendDotRunPackets(PDO $db, array &$ret, int $playerId, int $now, bool $full = true, array $responseState = []): void
{
	$s = dotLoadState($db, $playerId);
	if (!isset($s['seed'])) return;
	if ($responseState) $s = array_replace($s, $responseState);
	// Existing runs created before real left/right destinations are migrated in
	// place. Room, HP, keys, rewards and career totals are intentionally untouched.
	dotUpgradeDoorBranches($db, $playerId, $s);
	$phase = getDotPhase($now, $db);
	// Yalnız güncel eventin koşusu OPEN veya GRACE sırasında yayınlanır. Admin
	// "Start fresh now" dediğinde eski satır kariyer toplamları için DB'de kalır,
	// fakat yeni event ekranını artık bloke edemez.
	if (!in_array((string) $phase['phase'], ['open', 'grace'], true)) return;
	if ((int) ($s['event_start'] ?? 0) !== (int) $phase['start']) return;
	// Eski sabitlerle yazılmış koşu → hiç göndermeyip mod seçimine düşür.
	if (dotStateIsStale($s)) return;
	// `status = None` = AKTİF KOŞU YOK. Satır kariyer istatistikleri için duruyor
	// (`total_*`, `prev_*`) ama client'a koşu diye sunulmamalı; aksi hâlde mod
	// seçim ekranı hiç açılmaz. Koşuyu sıfırlamanın da temiz yolu bu.
	if ((int) ($s['status'] ?? 0) === DOT_STATUS_NONE) return;
	$enabled = $GLOBALS['dotPackets'] ?? ['save'];
	if (!is_array($enabled)) $enabled = ['save'];
	// ⚠️ PATLAMA YARIÇAPINI SINIRLA (2026-07-19 regresyonu): bozuk bir paket POLL'a
	// karışırsa client'ın DoT arayüzü komple düşer ve oyuncu portala bile giremez.
	// Bu yüzden poll'da yalnız DOĞRULANMIŞ paketler gider; deneysel olanlar sadece
	// açık bir DoT act'ine cevapta çıkar. `$dotVerified` doğrulandıkça büyütülür.
	if (!$full) {
		$verified = $GLOBALS['dotVerified'] ?? ['save'];
		if (!is_array($verified)) $verified = ['save'];
		$enabled = array_values(array_intersect($enabled, $verified));
	}

	// List models must reach Dungeons BEFORE iadungeonsave dirties the room.
	// BossRoom and ADungeonRoom callbacks inspect OfferedGemsOfFate and
	// PendingItemsLeft synchronously; publishing save first makes the client skip
	// the gem dialog or strand Ultimate rewards until a reconnect.
	if (in_array('lists', $enabled, true)) {
		$tempItemsPacket = buildDotTempItemsPacket($s);
		if ($tempItemsPacket !== '') $ret[] = $tempItemsPacket;
		$merchantPacket = buildDotMerchantPacket($s);
		if ($merchantPacket !== '') $ret[] = $merchantPacket;
		$used = array_merge(dotJsonArray($s['used_buffs'] ?? '[]'), dotJsonArray($s['used_debuffs'] ?? '[]'));
		if ($used) $ret[] = 'iausedbuffs:' . implode('/', array_map('intval', $used));
		$ret[] = buildDotGemsPacket($s);
	}
	if (in_array('save', $enabled, true)) {
		$ret[] = buildDotSavePacket($s);
	}
	if (in_array('map', $enabled, true)) {
		$mapPacket = buildDotMapPacket($s);
		if ($mapPacket !== '') $ret[] = $mapPacket;
	}
	if (in_array('stats', $enabled, true)) {
		foreach (buildDotStatsPackets($s) as $p) $ret[] = $p;
	}
	if (in_array('cost', $enabled, true)) {
		$ret[] = buildDotCostPacket($s);
	}

	// Visual reward steps remain authoritative until the client acknowledges
	// them with Proceed(70). WheelRoom spins longer than the five-second poll;
	// auto-acknowledging here lets that poll erase LootGold/ReceiveBuff before
	// WheelRoom calls ADungeonRoom.Loot, leaving the wheel permanently open.
}

/** İç içe JSON dizilerini S&F'nin düz slash formatına çevirir. */
function dotJsonToSlash(?string ...$jsons): string
{
	$flat = [];
	foreach ($jsons as $json) {
		$arr = json_decode((string) $json, true);
		if (!is_array($arr)) continue;
		foreach ($arr as $row) {
			if (is_array($row)) { foreach ($row as $v) $flat[] = (int) $v; }
			else { $flat[] = (int) $row; }
		}
	}
	return implode('/', $flat);
}

/** Client wire format: Type / (Duration * 10000 + Power) / KeyPrice. */
function buildDotMerchantPacket(array $s): string
{
	$wire = [];
	foreach (dotJsonArray($s['merchant'] ?? '[]') as $row) {
		if (!is_array($row) || count($row) < 4) continue;
		$type = (int) $row[0];
		$duration = max(0, (int) $row[1]);
		$power = max(0, min(9999, (int) $row[2]));
		$price = max(0, (int) $row[3]);
		$wire[] = $type;
		$wire[] = ($duration * 10000) + $power;
		$wire[] = $price;
	}
	return $wire ? 'iamerchant:' . implode('/', $wire) : '';
}

/** @return array<int,array<string,int>> Current visible loot followed by its queue. */
function dotQueuedLootItems(array $s): array
{
	$items = [];
	$current = dotLootRaw($s['loot_item_data'] ?? '');
	if ($current) $items[] = $current;
	foreach (dotJsonArray($s['pending_items'] ?? '[]') as $raw) {
		$item = dotLootRaw($raw);
		if ($item) $items[] = $item;
	}
	return $items;
}

/**
 * Ultimate mode's final reward is a real client-side multi-reward dialog.
 *
 * `tempitems(N)` is a counted `pendingItemType[]`; every record is exactly
 * 13 longs: temporary slot + the normal twelve item fields. This layout is
 * taken from the client's MessageOrder metadata (slot 0..3, item 4..51).
 * Single-item Ultimate tail queues are also published so reconnecting players
 * can still finish the reward chest after claiming the first item.
 */
function buildDotTempItemsPacket(array $s): string
{
	$items = dotQueuedLootItems($s);
	$isCompletedFinal = (int) ($s['status'] ?? 0) === DOT_STATUS_COMPLETED
		&& (int) ($s['room'] ?? 0) >= max(1, (int) ($s['rooms_total'] ?? 100));
	if (!$items) {
		// Count zero does not dirty PendingItemRewards in this client build. Its
		// `Handled` property is the sign bit of SlotIndex, so acknowledge the last
		// real reward as a one-response tombstone with slot -1. This lets
		// DungeonEndScreen observe PendingItemsLeft=false and close cleanly.
		$handled = dotLootRaw($s['_handled_temp_item'] ?? '');
		if (!$isCompletedFinal || !$handled) return '';
		$wire = [-1];
		foreach (dotItemSaveKeys() as $field) $wire[] = (int) ($handled[$field] ?? 0);
		return 'tempitems(1):' . implode('/', $wire);
	}
	// A single Normal-mode final reward must also be published. EnterDungeonAction
	// opens the original victory screen only while AllItemsCollected is false;
	// omitting this one-item list makes Enumerable.All(empty) true and incorrectly
	// redirects the player straight to Normal/Ultimate mode selection.
	if (count($items) < 2 && !$isCompletedFinal) return '';
	$wire = [];
	foreach ($items as $slot => $raw) {
		$wire[] = $slot;
		foreach (['type','item_id','dmg_min','dmg_max','a1','a2','a3','a4','a5','a6','value_silver','value_mush'] as $field) {
			$wire[] = (int) ($raw[$field] ?? 0);
		}
	}
	return 'tempitems(' . count($items) . '):' . implode('/', $wire);
}

/**
 * Legendary Dungeon durum paketlerini yanıta ekler.
 * Faz 1: `iadungeontime`. Faz 2: aktif koşu varsa save/map/stats.
 */
function appendDotStatePackets(PDO $db, array &$ret, array $playerData, int $now): void
{
	if (!isDotEnabled($db)) {
		return; // kapalıyken hiç gönderme → mevcut davranış birebir korunur
	}
	[$type, $start, $end, $endGrace] = getDotTiming($now, $db);
	$ret[] = "iadungeontime:$type/$start/$end/$endGrace";

	$playerId = (int) ($playerData['ID'] ?? 0);
	if ($playerId > 0) {
		// poll → yalnız doğrulanmış paketler (bkz. appendDotRunPackets $full açıklaması)
		appendDotRunPackets($db, $ret, $playerId, $now, false);
	}
}

// ── DungeonInteractionType — ★ 2026-08-10'da 2'ye BÖLÜNDÜ (D-168) ───────────────
// Alt 4 bit BAYRAK, üstü ayrık aile numarası:
//   GoLeft=1 · GoRight=2 · WithKey=4 · Defuse=8
//   → GoLeftWithKey = 1|4 = 5 · GoRightWithKey = 6 · GoLeftDefuse = 9
//   → GoLeftWithKeyAndDefuse = 1|4|8 = 13 · GoRightWithKeyAndDefuse = 14
// Bu bayrak tutarlılığı, zigzag okumanın doğruluğunun bağımsız kanıtı.
const DOT_IA_GO_LEFT         = 1;
const DOT_IA_GO_RIGHT        = 2;
const DOT_IA_WITH_KEY        = 4;
const DOT_IA_DEFUSE          = 8;
/** Hareket ailesinin üst sınırı: 1..14 hareket, 20+ diğer etkileşimler. */
const DOT_IA_MOVE_MAX        = 14;
const DOT_IA_MONSTER_FIGHT   = 20;
const DOT_IA_MONSTER_FLEE    = 21;
const DOT_IA_TRAP_ACTIVATE   = 30;
const DOT_IA_TRAP_DEFUSE     = 31;
const DOT_IA_CONTAINER_OPEN  = 40;
const DOT_IA_CONTAINER_OPEN_KEY = 41;
const DOT_IA_CONTAINER_IGNORE   = 42;
const DOT_IA_SPECIAL_USE     = 50;
const DOT_IA_SPECIAL_IGNORE  = 51;
const DOT_IA_ITEM_COLLECT    = 60;
const DOT_IA_ITEM_IGNORE     = 61;
const DOT_IA_PROCEED         = 70;
const DOT_IA_MERCHANT_REROLL = 80;
const DOT_IA_RPS_ROCK        = 90;
const DOT_IA_RPS_PAPER       = 91;
const DOT_IA_RPS_SCISSORS    = 92;
const DOT_PENDING_RESOURCE_COLLECT = 'resource_collect';
const DOT_ERROR_INVENTORY_FULL = 'error:Inventory is full. Free a backpack slot and try again.';
// Positive and below signed INT_MAX: compatible with both legacy unsigned and current schemas.
const DOT_LOOT_ITEM_COLLECT_ACK = 2147483600;

/** Special rooms whose client performs SpecialUse(50) then ItemCollect(60). */
function dotIsResourceRoomStep(int $step): bool
{
	return in_array($step, [303, 314, 321, 322], true);
}

/** External player-save field animated by each ResourceRoom step. */
function dotResourceRoomRewardKey(int $step): string
{
	return match ($step) {
		303 => 'stone',
		314 => 'wood',
		321 => 'souls',
		322 => 'arcane',
		default => '',
	};
}

/** Exact reward held between ResourceRoom's SpecialUse(50) and ItemCollect(60). */
function dotPendingResourceCollectReward(array $s): array
{
	$step = (int) ($s['step_type'] ?? DOT_STEP_NONE);
	$expectedKey = dotResourceRoomRewardKey($step);
	if ($expectedKey === '') return [];
	foreach (dotJsonArray($s['pending_effects'] ?? '[]') as $row) {
		if (!is_array($row) || count($row) < 4) continue;
		if ((string) ($row[0] ?? '') === DOT_PENDING_RESOURCE_COLLECT
			&& (int) ($row[1] ?? 0) === $step
			&& (string) ($row[2] ?? '') === $expectedKey
			&& (int) ($row[3] ?? 0) > 0) {
			return [$expectedKey => (int) $row[3]];
		}
	}
	return [];
}

/** Marker shape used by the immediately previous live build (reward was already paid on request 50). */
function dotHasLegacyResourceCollect(array $s): bool
{
	$step = (int) ($s['step_type'] ?? DOT_STEP_NONE);
	if (!dotIsResourceRoomStep($step)) return false;
	foreach (dotJsonArray($s['pending_effects'] ?? '[]') as $row) {
		if (is_array($row) && count($row) === 2
			&& (string) ($row[0] ?? '') === DOT_PENDING_RESOURCE_COLLECT
			&& (int) ($row[1] ?? 0) === $step) return true;
	}
	return false;
}

/** True while a ResourceRoom is between its two client requests. */
function dotHasPendingResourceCollect(array $s): bool
{
	return dotPendingResourceCollectReward($s) !== [] || dotHasLegacyResourceCollect($s);
}

/** A server-authored item remains authoritative even if an online request sees a stale step. */
function dotHasCollectibleLoot(array $s): bool
{
	return dotLootRaw($s['loot_item_data'] ?? '') !== [];
}

/**
 * Online clients can repeat ItemCollect after the first request already committed.
 * Accept only the exact empty post-pickup state so the replay is a no-op, never a
 * second inventory grant or a way to skip another room interaction.
 */
function dotIsIdempotentItemCollectReplay(array $s): bool
{
	return (int) ($s['status'] ?? DOT_STATUS_NONE) === DOT_STATUS_ROOM_DONE
		&& (int) ($s['step_type'] ?? DOT_STEP_NONE) === DOT_STEP_NONE
		&& (int) ($s['loot_item'] ?? 0) === DOT_LOOT_ITEM_COLLECT_ACK
		&& !dotHasCollectibleLoot($s)
		&& dotJsonArray($s['pending_items'] ?? '[]') === []
		&& !dotHasPendingResourceCollect($s);
}

/** Persist the one-shot reward hand-off from SpecialUse to ItemCollect. */
function dotQueueResourceCollect(array &$s, int $step, array $reward): bool
{
	$key = dotResourceRoomRewardKey($step);
	$amount = max(0, (int) ($reward[$key] ?? 0));
	if ($key === '' || $amount <= 0) return false;
	$pending = [];
	foreach (dotJsonArray($s['pending_effects'] ?? '[]') as $row) {
		if (is_array($row) && (string) ($row[0] ?? '') === DOT_PENDING_RESOURCE_COLLECT) continue;
		$pending[] = $row;
	}
	$pending[] = [DOT_PENDING_RESOURCE_COLLECT, $step, $key, $amount];
	$s['pending_effects'] = json_encode(array_values($pending));
	$s['step_type'] = $step;
	$s['step_value'] = 0;
	$s['status'] = DOT_STATUS_STEP1;
	return true;
}

/**
 * Consume the ResourceRoom ItemCollect acknowledgement exactly once.
 *
 * The database advances to RoomDone immediately, while this one response keeps
 * the original resource step visible. ResourceRoom's completion coroutine reads
 * that step after ItemCollect succeeds to choose the stone/wood/souls/arcane
 * ShowLoot animation.
 */
function dotCompleteResourceCollect(array &$s, array &$responseState = []): ?array
{
	$reward = dotPendingResourceCollectReward($s);
	if (!$reward && !dotHasLegacyResourceCollect($s)) return null;
	$step = (int) ($s['step_type'] ?? DOT_STEP_NONE);
	$pending = [];
	foreach (dotJsonArray($s['pending_effects'] ?? '[]') as $row) {
		if (is_array($row)
			&& (string) ($row[0] ?? '') === DOT_PENDING_RESOURCE_COLLECT
			&& (int) ($row[1] ?? 0) === $step) continue;
		$pending[] = $row;
	}
	$s['pending_effects'] = json_encode(array_values($pending));
	$s['step_type'] = DOT_STEP_NONE;
	$s['step_value'] = 0;
	$s['status'] = DOT_STATUS_ROOM_DONE;
	$responseState['step_type'] = $step;
	$responseState['step_value'] = 0;
	return $reward;
}

/** Let the same room be retried when the external resource grant failed. */
function dotCancelResourceCollect(array &$s, int $step = 0): void
{
	if (!dotIsResourceRoomStep($step)) $step = (int) ($s['step_type'] ?? DOT_STEP_NONE);
	$pending = [];
	foreach (dotJsonArray($s['pending_effects'] ?? '[]') as $row) {
		if (is_array($row) && (string) ($row[0] ?? '') === DOT_PENDING_RESOURCE_COLLECT) continue;
		$pending[] = $row;
	}
	$s['pending_effects'] = json_encode(array_values($pending));
	if (dotIsResourceRoomStep($step)) $s['step_type'] = $step;
	$s['step_value'] = 0;
	$s['status'] = DOT_STATUS_STEP1;
}

/**
 * One duration unit of this player's existing Tavern gold curve, in silver.
 * Reusing the already generated quest offers keeps DoT proportional to level
 * without introducing a second progression curve. A formula fallback is only
 * used for accounts whose quest offers have not been generated yet.
 */
function dotGoldRewardUnit($acc): int
{
	$data = (is_object($acc) && isset($acc->data) && is_array($acc->data)) ? $acc->data : [];
	$units = [];
	for ($slot = 1; $slot <= 3; $slot++) {
		$silver = max(0, (int) ($data['quest_silver' . $slot] ?? 0));
		$duration = max(0, (int) ($data['quest_dur' . $slot] ?? 0));
		if ($silver > 0 && $duration > 0) $units[] = intdiv($silver, $duration);
	}
	if ($units) {
		sort($units, SORT_NUMERIC);
		$unitCap = (int)($GLOBALS['economyGoldUnitCap'] ?? 2500000) * 100;
		return max(100, min(intdiv($unitCap, 300), (int) $units[intdiv(count($units), 2)]));
	}

	$lvl = max(1, (int) ($data['lvl'] ?? 1));
	$unit = 0;
	if (class_exists('Account') && is_callable(['Account', 'getEconomyGoldUnit'])) {
		try { $unit = (int) Account::getEconomyGoldUnit($lvl, 1.0); } catch (Throwable $e) { $unit = 0; }
	}
	if ($unit <= 0) {
		$a = (float) $lvl * $lvl * ($lvl * 3 + 7);
		$b = (float) $lvl * $lvl * ($lvl * 2 + 7);
		$unit = (int) round(((($a + $b) / 2) / 9) + $lvl + 2.5);
		$unitCap = (int)($GLOBALS['economyGoldUnitCap'] ?? 2500000) * 100;
		$unit = min($unit, $unitCap);
	}
	return max(100, min(2000000000, $unit));
}

/** Level-scaled DoT gold; floor growth is gradual and Ultimate stays exactly 3x. */
function dotScaleGoldReward(array $s, $acc, int $weight, int $weightBase = 10000): int
{
	$weight = max(0, $weight);
	$weightBase = max(1, $weightBase);
	$floor = max(1, min(4, (int) ($s['floor'] ?? 1)));
	$floorPct = 100 + (($floor - 1) * 25);
	$ultimate = (int) ($s['is_ultimate'] ?? 0) === 1 ? 3 : 1;
	$amount = round(dotGoldRewardUnit($acc) * ($weight / $weightBase) * ($floorPct / 100) * $ultimate);
	return max(0, min(2000000000, (int) $amount));
}

/** Odanın içeriğini `dot_state`'e yansıtır (client'a `iadungeonsave` ile gider). */
function dotApplyRoomToState(array &$s, array $map): void
{
	// An ItemCollect replay marker belongs only to the room whose pickup created it.
	if ((int) ($s['loot_item'] ?? 0) === DOT_LOOT_ITEM_COLLECT_ACK) $s['loot_item'] = 0;
	$idx = max(1, (int) $s['room']) - 1;
	$r = $map[$idx] ?? null;
	if (!is_array($r)) {
		$s['step_type'] = DOT_STEP_NONE;
		$s['step_value'] = 0;
		$s['door_trap'] = 0;
		return;
	}
	$s['floor'] = (int) $r['f'];
	$s['step_type'] = (int) $r['s'];
	$s['step_value'] = (int) $r['v'];
	$s['door_trap'] = 0;
	$s['merchant'] = '[]';
	$s['merchant_rerolls'] = 0;
	if ((int) $r['s'] === DOT_STEP_SPECIAL_MERCHANT) dotGenerateMerchantOffers($s, false);
	elseif ((int) $r['s'] === DOT_STEP_SPECIAL_DEBUFFMERCHANT) dotGenerateMerchantOffers($s, true);

	// ★★★ ODA İKİ FAZLI — client durum makinesinden KESİN (D-175):
	//   `DotInteractions.GetLeftInteraction`:
	//       if (Status == 100) → Proceed
	//       if (Status ∉ {10,11,12}) → hiçbir etkileşim YOK
	//       step = StepType[Status - 10]
	//   `DotTutorial.TryGetDecisionData`:
	//       if (Status != 1) return;   → kapı seçimi YALNIZCA Decision'da
	//
	// ⇒ İÇERİK FAZI = Step1/2/3 (10/11/12) · KAPI SEÇİM FAZI = Decision (1)
	//   İçeriği olan odaya Decision yazmak = içerik hiç sunulmaz.
	// EmptyRoom is real client content: in Step1 its own interaction sends
	// Proceed(70). Publishing Decision immediately skips SetInterior, so the
	// transient room has neither content nor doors until the player reconnects.
	$s['status'] = ((int) $r['s'] === DOT_STEP_NONE) ? DOT_STATUS_DECISION : DOT_STATUS_STEP1;
}

/** Generate an inventory-compatible reward and keep Legendary guarantees explicit. */
function dotGenerateRewardItem($acc, bool $legendary = false, bool $epic = false): array
{
	if (!class_exists('Item')) return [];
	$data = (is_object($acc) && isset($acc->data) && is_array($acc->data)) ? $acc->data : [];
	$lvl = max(1, (int) ($data['lvl'] ?? 1));
	$class = max(1, (int) ($data['class'] ?? 1));
	$type = random_int(1, 10);
	if ($legendary && method_exists('Item', 'genLegendaryItem')) {
		return dotLootRaw(Item::genLegendaryItem($type, $lvl, $class));
	}
	return dotLootRaw(Item::genItem($type, $lvl, $class, $epic ? 100 : 12, 0, 'dungeon', false));
}

/**
 * Expose one physical item at a time through iadungeonsave. Ultimate's three
 * Legendaries are queued and collected sequentially, so no reward is silently
 * lost and every one receives the normal item pickup animation.
 */
function dotQueueLootItems(array &$s, array $items, int $afterStatus = DOT_STATUS_ROOM_DONE): bool
{
	$valid = [];
	foreach ($items as $raw) {
		$item = dotLootRaw($raw);
		if ($item) $valid[] = $item;
	}
	if (!$valid) return false;
	$current = array_shift($valid);
	$s['loot_item_data'] = json_encode($current);
	$s['loot_item'] = (int) $current['type'];
	$s['pending_items'] = json_encode($valid);
	$s['loot_after_status'] = $afterStatus;
	$s['step_type'] = DOT_STEP_LOOT_ITEM;
	$s['step_value'] = 0;
	$s['status'] = DOT_STATUS_STEP1;
	return true;
}

/** Resource/buff reward steps which ADungeonRoom.Loot animates before Proceed. */
function dotIsRewardEffectStep(int $step): bool
{
	return $step >= DOT_STEP_LOOT_GOLD && $step <= DOT_STEP_LOOT_HOURGLASS;
}

/**
 * Physical LootItem(900) uses ItemCollect(60). ADungeonRoom.Loot acknowledges
 * visual rewards 901-903/905-909 with Proceed(70); Gem of Fate(904) has its own
 * request and must never enter this queue.
 */
function dotRewardUsesProceed(int $step): bool
{
	return dotIsRewardEffectStep($step) && $step !== DOT_STEP_LOOT_GEM_OF_FATE;
}

/** @return array<int,array{0:int,1:int}> */
function dotPendingRewardEffects(array $s): array
{
	$out = [];
	foreach (dotJsonArray($s['pending_effects'] ?? '[]') as $row) {
		if (!is_array($row) || count($row) < 2) continue;
		$step = (int) ($row[0] ?? 0);
		if (!dotIsRewardEffectStep($step) || $step === DOT_STEP_LOOT_GEM_OF_FATE) continue;
		$out[] = [$step, (int) ($row[1] ?? 0)];
	}
	return $out;
}

/** Publish the next queued effect through iadungeonsave so the client plays it. */
function dotActivateNextRewardEffect(array &$s): bool
{
	$pending = dotPendingRewardEffects($s);
	if (!$pending) {
		$s['pending_effects'] = '[]';
		return false;
	}
	[$step, $value] = array_shift($pending);
	$s['pending_effects'] = json_encode(array_values($pending));
	$s['step_type'] = $step;
	$s['step_value'] = $value;
	$s['status'] = DOT_STATUS_STEP1;
	// ReceiveBuff already carries its type in StepValue. Publishing the same type
	// through LatestBuffType as well makes the client play the reward twice.
	if ($step === DOT_STEP_RECEIVE_BUFF) $s['latest_buff_type'] = 0;
	return true;
}

/**
 * Queue client-visible reward effects. An item pickup already on screen remains
 * first; effects are revealed one by one after it is collected/ignored.
 */
function dotQueueRewardEffects(array &$s, array $effects, int $afterStatus = DOT_STATUS_ROOM_DONE): bool
{
	$valid = [];
	foreach ($effects as $row) {
		if (!is_array($row) || count($row) < 2) continue;
		$step = (int) ($row[0] ?? 0);
		if (!dotIsRewardEffectStep($step) || $step === DOT_STEP_LOOT_GEM_OF_FATE) continue;
		$valid[] = [$step, (int) ($row[1] ?? 0)];
	}
	if (!$valid) return false;

	$pending = array_merge(dotPendingRewardEffects($s), $valid);
	$s['pending_effects'] = json_encode(array_values($pending));
	$s['loot_after_status'] = $afterStatus;
	$visibleStep = (int) ($s['step_type'] ?? DOT_STEP_NONE);
	$visibleReward = (int) ($s['status'] ?? DOT_STATUS_NONE) === DOT_STATUS_STEP1
		&& ($visibleStep === DOT_STEP_LOOT_ITEM || dotIsRewardEffectStep($visibleStep));
	return $visibleReward ? true : dotActivateNextRewardEffect($s);
}

/** Continue from item/effect rewards to another effect, a gem choice, or room end. */
function dotContinueRewardSequence(array &$s): void
{
	if (dotActivateNextRewardEffect($s)) return;
	$awaitingGem = (int) ($s['loot_after_status'] ?? DOT_STATUS_ROOM_DONE) === DOT_STATUS_ROOM_DONE
		&& count(dotJsonArray($s['gem_offers'] ?? '[]')) > 0;
	$s['step_type'] = $awaitingGem ? DOT_STEP_LOOT_GEM_OF_FATE : DOT_STEP_NONE;
	$s['step_value'] = 0;
	$s['status'] = $awaitingGem
		? DOT_STATUS_STEP1
		: (int) ($s['loot_after_status'] ?? DOT_STATUS_ROOM_DONE);
}

/** Replace the temporary reward queue without changing its final destination status. */
function dotSetQueuedLootItems(array &$s, array $items): void
{
	$keepCompleted = (int) ($s['status'] ?? 0) === DOT_STATUS_COMPLETED
		|| (int) ($s['loot_after_status'] ?? DOT_STATUS_ROOM_DONE) === DOT_STATUS_COMPLETED;
	$valid = [];
	foreach ($items as $raw) {
		$item = dotLootRaw($raw);
		if ($item) $valid[] = $item;
	}
	if ($valid) {
		$current = array_shift($valid);
		$s['loot_item_data'] = json_encode($current);
		$s['loot_item'] = (int) $current['type'];
		$s['pending_items'] = json_encode(array_values($valid));
		$s['step_type'] = $keepCompleted ? DOT_STEP_NONE : DOT_STEP_LOOT_ITEM;
		$s['step_value'] = 0;
		$s['status'] = $keepCompleted ? DOT_STATUS_COMPLETED : DOT_STATUS_STEP1;
		return;
	}
	$s['loot_item_data'] = '';
	$s['loot_item'] = 0;
	$s['pending_items'] = '[]';
	$s['step_type'] = DOT_STEP_NONE;
	$s['step_value'] = 0;
	$s['status'] = $keepCompleted
		? DOT_STATUS_COMPLETED
		: (int) ($s['loot_after_status'] ?? DOT_STATUS_ROOM_DONE);
}

/** Count an item exactly once when it is pocketed or sold from temporary rewards. */
function dotRecordLootStats(array &$s, array $raw): void
{
	$s['run_items'] = (int) ($s['run_items'] ?? 0) + 1;
	if (class_exists('Item') && Item::isLegendaryShopItemRaw($raw)) {
		$s['total_legendaries'] = (int) ($s['total_legendaries'] ?? 0) + 1;
	} elseif ((int) ($raw['item_id'] ?? 0) % 1000 >= 50) {
		$s['run_epics'] = (int) ($s['run_epics'] ?? 0) + 1;
		$s['total_epics'] = (int) ($s['total_epics'] ?? 0) + 1;
	}
}

/**
 * Find a real DoT reward slot without counting hidden legacy slots 5..9.
 *
 * Account::getFreeBackpackSlot() first compares count($backpack) with five.
 * Legacy rows in slots 5..9 are deliberately hidden from playerSave but still
 * live in that array, so one such row can make a visibly non-full bag look full.
 * Keep the compatibility repair local to Legendary Dungeon rewards.
 */
function dotFreeLootSlot($acc)
{
	if (!is_object($acc) || !method_exists($acc, 'getFreeBackpackSlot')) return false;
	$slot = $acc->getFreeBackpackSlot();
	if ($slot !== false) return (int) $slot;
	if (!isset($acc->backpack) || !is_array($acc->backpack)) return false;

	$used = [];
	foreach ($acc->backpack as $item) {
		$itemSlot = is_object($item)
			? (int) ($item->slot ?? ($item->raw['slot'] ?? -1))
			: (int) ($item['slot'] ?? -1);
		if ($itemSlot >= 0 && $itemSlot < 5) $used[$itemSlot] = true;
	}
	for ($candidate = 0; $candidate < 5; $candidate++) {
		if (!isset($used[$candidate])) return $candidate;
	}
	return false;
}

/** Insert the visible item into a real backpack slot, then reveal the next one. */
function dotCollectLootItem(array &$s, $acc, array &$ret = []): bool
{
	$raw = dotLootRaw($s['loot_item_data'] ?? '');
	if (!$raw) return false;
	$completeAfterCollect = (int) ($s['loot_after_status'] ?? DOT_STATUS_ROOM_DONE) === DOT_STATUS_COMPLETED;
	if ($completeAfterCollect) {
		// The final boss-room pickup is a hand-off to the original completion chest,
		// not the inventory grant itself. Keeping every reward unhandled in tempitems
		// makes EnterDungeonAction open DungeonEndScreen; its backpack/sell action is
		// the sole place that actually grants the item and advances PendingItemsLeft.
		$s['pending_effects'] = '[]';
		$s['status'] = DOT_STATUS_COMPLETED;
		$s['step_type'] = DOT_STEP_NONE;
		$s['step_value'] = 0;
		$s['complete_runs'] = (int) ($s['complete_runs'] ?? 0) + 1;
		return true;
	}
	if (!is_object($acc) || !method_exists($acc, 'getFreeBackpackSlot') || !method_exists($acc, 'insertItem')) return false;
	$slot = dotFreeLootSlot($acc);
	if ($slot === false) {
		$ret[] = DOT_ERROR_INVENTORY_FULL;
		return false;
	}
	$itemObject = $acc->insertItem($raw, $slot);
	if (!$itemObject) return false;
	dotRecordLootStats($s, $raw);
	$pending = dotJsonArray($s['pending_items'] ?? '[]');
	if ($pending) {
		$next = dotLootRaw(array_shift($pending));
		$s['loot_item_data'] = $next ? json_encode($next) : '';
		$s['loot_item'] = $next ? (int) $next['type'] : 0;
		$s['pending_items'] = json_encode(array_values($pending));
		$s['step_type'] = $completeAfterCollect ? DOT_STEP_NONE : DOT_STEP_LOOT_ITEM;
		$s['step_value'] = 0;
		$s['status'] = $completeAfterCollect ? DOT_STATUS_COMPLETED : DOT_STATUS_STEP1;
	} else {
		$s['loot_item_data'] = '';
		$s['loot_item'] = 0;
		$s['pending_items'] = '[]';
		dotContinueRewardSequence($s);
	}
	if (method_exists($acc, 'getPlayerSave')) $ret[] = 'ownplayersave.playerSave:' . $acc->getPlayerSave();
	return true;
}

/** Mark only the empty, non-final state left by a completed physical pickup. */
function dotMarkItemCollectAcknowledged(array &$s, array $collectedLoot, bool $completionLoot): void
{
	if ($collectedLoot && !$completionLoot
		&& (int) ($s['status'] ?? DOT_STATUS_NONE) === DOT_STATUS_ROOM_DONE
		&& (int) ($s['step_type'] ?? DOT_STEP_NONE) === DOT_STEP_NONE
		&& !dotHasCollectibleLoot($s)
		&& dotJsonArray($s['pending_items'] ?? '[]') === []) {
		$s['loot_item'] = DOT_LOOT_ITEM_COLLECT_ACK;
	}
}

/**
 * Convert the current server-authored physical reward to its exact sell value.
 * This is the common fallback for every non-final Legendary Dungeon item room.
 */
function dotAutoSellLootItem(array &$s, bool $showGoldEffect = true): int
{
	$raw = dotLootRaw($s['loot_item_data'] ?? '');
	if (!$raw) return -1;
	$saleSilver = max(0, (int) ($raw['value_silver'] ?? 0));
	dotRecordLootStats($s, $raw);
	$s['run_gold'] = (int) ($s['run_gold'] ?? 0) + $saleSilver;
	$s['total_gold'] = (int) ($s['total_gold'] ?? 0) + $saleSilver;

	// ItemCollect's client callback owns one fixed ShowLoot coroutine: after the
	// pickup sound it leaves the room. It does not dispatch ADungeonRoom.Loot a
	// second time for a LootGold/ReceiveBuff step returned by the same request.
	// Keeping such a step authoritative makes the character walk to the exit while
	// the server still waits for Proceed(70), so the door never opens. In the
	// inventory-full path all rewards are already applied server-side; finish that
	// one callback without leaving a second visual acknowledgement behind.
	$effects = $showGoldEffect ? dotPendingRewardEffects($s) : [];
	// BossRoom must transition directly Item -> GemOfFate. An intermediate
	// LootGold leaves its camera zoomed and suppresses the gem dialog.
	if ($showGoldEffect) array_unshift($effects, [DOT_STEP_LOOT_GOLD, $saleSilver]);
	$s['pending_effects'] = json_encode(array_values($effects));

	$pending = [];
	foreach (dotJsonArray($s['pending_items'] ?? '[]') as $candidate) {
		$item = dotLootRaw($candidate);
		if ($item) $pending[] = $item;
	}
	if ($pending) {
		$next = array_shift($pending);
		$s['loot_item_data'] = json_encode($next);
		$s['loot_item'] = (int) $next['type'];
		$s['pending_items'] = json_encode(array_values($pending));
		$s['step_type'] = DOT_STEP_LOOT_ITEM;
		$s['step_value'] = 0;
		$s['status'] = DOT_STATUS_STEP1;
	} else {
		$s['loot_item_data'] = '';
		$s['loot_item'] = 0;
		$s['pending_items'] = '[]';
		dotContinueRewardSequence($s);
		// Internal replay tombstone only; buildDotSavePacket serialises item data,
		// so the positive marker can never appear as a client-side reward item.
		$s['loot_item'] = DOT_LOOT_ITEM_COLLECT_ACK;
	}
	return $saleSilver;
}

/**
 * Handle items shown by DotMultiRewardScreen (source area 401).
 *
 * Multiple request: sourceArea/targetArea + N * (slot/type/pic/coins/mushrooms)
 * Single request:   sourceArea/sourceSlot/targetArea/targetSlot/type/pic/coins/mushrooms
 * Target area 2 pockets rewards; target area 3 sells them for their server-side value.
 */
function dotTempItemRequestMatches(array $raw, array $signature): bool
{
	return (((int) ($raw['type'] ?? 0)) & 0xFFFF) === (int) ($signature[0] ?? -1)
		&& (int) ($raw['item_id'] ?? 0) === (int) ($signature[1] ?? -1)
		&& (int) ($raw['value_silver'] ?? 0) === (int) ($signature[2] ?? -1)
		&& (int) ($raw['value_mush'] ?? 0) === (int) ($signature[3] ?? -1);
}

function dotHandleTempItemMove(PDO $db, $acc, array $args, int $now, array &$ret, bool $multiple): bool
{
	$sourceArea = (int) ($args[0] ?? 0);
	if ($sourceArea !== 401) return false;
	$playerId = (int) ($acc->data['ID'] ?? 0);
	if ($playerId <= 0) { $ret[] = 'error:invalid player'; return true; }
	$s = dotLoadState($db, $playerId);
	$items = dotQueuedLootItems($s);
	$isRewardState = (int) ($s['step_type'] ?? 0) === DOT_STEP_LOOT_ITEM
		|| (int) ($s['status'] ?? 0) === DOT_STATUS_COMPLETED;
	if (!$isRewardState || !$items) {
		$ret[] = 'error:no pending legendary dungeon items';
		appendDotRunPackets($db, $ret, $playerId, $now);
		return true;
	}

	$targetArea = $multiple ? (int) ($args[1] ?? 0) : (int) ($args[2] ?? 0);
	if (!in_array($targetArea, [2, 3], true)) {
		$ret[] = 'error:invalid temporary item target';
		appendDotRunPackets($db, $ret, $playerId, $now);
		return true;
	}
	$requested = [];
	if ($multiple) {
		if (count($args) < 7 || ((count($args) - 2) % 5) !== 0) {
			$ret[] = 'error:invalid temporary item list';
			return true;
		}
		for ($i = 2; $i + 4 < count($args); $i += 5) {
			$requested[(int) $args[$i]] = array_map('intval', array_slice($args, $i + 1, 4));
		}
	} else {
		$requested[(int) ($args[1] ?? -1)] = array_map('intval', array_slice($args, 4, 4));
	}
	$requested = array_filter($requested,
		fn($_, $slot) => $slot >= 0 && $slot < count($items), ARRAY_FILTER_USE_BOTH);
	if (!$requested) {
		$ret[] = 'error:invalid temporary item slot';
		appendDotRunPackets($db, $ret, $playerId, $now);
		return true;
	}
	foreach ($requested as $slot => $signature) {
		if (!dotTempItemRequestMatches($items[$slot], $signature)) {
			$ret[] = 'error:invalid temporary item signature';
			appendDotRunPackets($db, $ret, $playerId, $now);
			return true;
		}
	}

	$remaining = [];
	$moved = 0;
	$saleSilver = 0;
	$lastMovedItem = [];
	// insertItem() records Legendaries and its first schema check may issue DDL.
	// Run that check before our transaction because MySQL DDL commits implicitly;
	// otherwise the later commit throws after the item was already inserted.
	if (function_exists('sf_leg_ensure_schema')) sf_leg_ensure_schema($db);
	$ownsTransaction = !$db->inTransaction();
	try {
		if ($ownsTransaction) $db->beginTransaction();
		foreach ($items as $slotIndex => $raw) {
			if (!isset($requested[$slotIndex])) { $remaining[] = $raw; continue; }
			if ($targetArea === 2) {
				if (!is_object($acc) || !method_exists($acc, 'getFreeBackpackSlot') || !method_exists($acc, 'insertItem')) {
					$remaining[] = $raw;
					continue;
				}
				$backpackSlot = $acc->getFreeBackpackSlot();
				if ($backpackSlot === false || !$acc->insertItem($raw, $backpackSlot)) {
					$remaining[] = $raw;
					continue;
				}
			} else {
				$saleSilver += max(0, (int) ($raw['value_silver'] ?? 0));
			}
			dotRecordLootStats($s, $raw);
			$lastMovedItem = $raw;
			$moved++;
		}
		if ($moved < 1) {
			if ($ownsTransaction && $db->inTransaction()) $db->rollBack();
			$ret[] = 'error:inventory full';
			appendDotRunPackets($db, $ret, $playerId, $now);
			return true;
		}
		if ($saleSilver > 0) {
			$credit = $db->prepare('UPDATE players SET silver = silver + :silver WHERE ID = :id');
			$credit->bindValue(':silver', $saleSilver, PDO::PARAM_INT);
			$credit->bindValue(':id', $playerId, PDO::PARAM_INT);
			$credit->execute();
			$acc->data['silver'] = (int) ($acc->data['silver'] ?? 0) + $saleSilver;
		}
		dotSetQueuedLootItems($s, $remaining);
		dotSaveState($db, $playerId, [
			'status' => $s['status'], 'step_type' => $s['step_type'], 'step_value' => $s['step_value'],
			'loot_item' => $s['loot_item'], 'loot_item_data' => $s['loot_item_data'],
			'pending_items' => $s['pending_items'], 'pending_effects' => $s['pending_effects'] ?? '[]',
			'latest_buff_type' => (int) ($s['latest_buff_type'] ?? 0), 'run_items' => $s['run_items'],
			'run_epics' => $s['run_epics'], 'total_epics' => $s['total_epics'],
			'total_legendaries' => $s['total_legendaries'],
		]);
		if ($ownsTransaction) $db->commit();
	} catch (Throwable $e) {
		if ($ownsTransaction && $db->inTransaction()) $db->rollBack();
		$ret[] = 'error:temporary item move failed';
		return true;
	}

	if ($moved < count($requested)) $ret[] = 'error:inventory full';
	if (method_exists($acc, 'getPlayerSave')) $ret[] = 'ownplayersave.playerSave:' . $acc->getPlayerSave();
	$ret[] = 'Success:';
	$responseState = !$remaining && $lastMovedItem ? ['_handled_temp_item' => $lastMovedItem] : [];
	appendDotRunPackets($db, $ret, $playerId, $now, true, $responseState);
	return true;
}

/** IADungeonSelectGemOfFate — request argument is the raw Type ID (1..23). */
function dotHandleSelectGem(PDO $db, $acc, array $args, int $now, array &$ret): void
{
	$playerId = (int) ($acc->data['ID'] ?? 0);
	if ($playerId <= 0) return;
	$s = dotLoadState($db, $playerId);
	$type = (int) ($args[0] ?? 0);
	if ((int) ($s['status'] ?? DOT_STATUS_NONE) !== DOT_STATUS_STEP1
		|| (int) ($s['step_type'] ?? DOT_STEP_NONE) !== DOT_STEP_LOOT_GEM_OF_FATE) {
		$ret[] = 'error:gem of fate selection is not active';
		appendDotRunPackets($db, $ret, $playerId, $now);
		return;
	}
	if (!dotSelectGem($s, $type)) {
		$ret[] = 'error:invalid gem of fate';
		appendDotRunPackets($db, $ret, $playerId, $now);
		return;
	}
	dotSaveState($db, $playerId, [
		'gems' => $s['gems'], 'gem_offers' => $s['gem_offers'], 'map' => $s['map'],
		'status' => $s['status'], 'step_type' => $s['step_type'], 'step_value' => $s['step_value'],
	]);
	appendDotRunPackets($db, $ret, $playerId, $now);
}

/** Archive the finished run and remove only transient state after the win screen closes. */
function dotCompletedRunResetFields(array $s): array
{
	return [
		'status' => DOT_STATUS_NONE,
		'prev_items' => (int) ($s['run_items'] ?? 0),
		'prev_epics' => (int) ($s['run_epics'] ?? 0),
		'prev_keys' => (int) ($s['run_keys'] ?? 0),
		'prev_gold' => (int) ($s['run_gold'] ?? 0),
		'prev_room' => (int) ($s['room'] ?? 0),
		'prev_attempts' => (int) ($s['attempts'] ?? 0),
		'step_type' => DOT_STEP_NONE, 'step_value' => 0,
		'loot_item' => 0, 'loot_item_data' => '', 'pending_items' => '[]', 'pending_effects' => '[]',
		'gem_offers' => '[]', 'gems' => '[]',
		'merchant' => '[]', 'merchant_rerolls' => 0,
		'buffs' => '[]', 'debuffs' => '[]', 'used_buffs' => '[]', 'used_debuffs' => '[]',
		'latest_buff_type' => 0,
	];
}

/** IADungeonEnd is the acknowledgement after the completed-run win/reward flow. */
function dotHandleEnd(PDO $db, $acc, array $args, int $now, array &$ret): void
{
	$playerId = (int) ($acc->data['ID'] ?? 0);
	if ($playerId <= 0) return;
	$s = dotLoadState($db, $playerId);
	if ((int) ($s['status'] ?? 0) !== DOT_STATUS_COMPLETED) {
		appendDotRunPackets($db, $ret, $playerId, $now);
		return;
	}
	// The completed screen can be revisited while Ultimate rewards are queued.
	// Never archive the run before every source-area 401 item is pocketed/sold.
	if (dotQueuedLootItems($s)) {
		$ret[] = 'error:pending legendary dungeon items';
		appendDotRunPackets($db, $ret, $playerId, $now);
		return;
	}
	dotSaveState($db, $playerId, dotCompletedRunResetFields($s));
	$ret[] = 'Success:';
}

/**
 * `IADungeonInteract` — args[0] = DungeonInteractionType.
 *
 * ⚠️ Bu akışın SEMANTİĞİ (hangi status ne zaman) client'tan doğrulanmadı; alan
 * DÜZENİ kesin (iadungeonsave), değerlerin anlamı probe ediliyor. Her etkileşim
 * log'a düştüğü için client'ın kabul edip etmediği bir sonraki istekten anlaşılır.
 */
/**
 * `IADungeonGetLife` — mantarla diriltme (D-184).
 *
 * Client tarafı: `DungeonGetLifeRequest` **ARGÜMANSIZ** (ctor doğrudan `ARequest`e
 * gidiyor, `ToString`teki 3 değer taban sınıfın alanları). Yani "ne kadar can"
 * bilgisi kabloda YOK — bir istek = bir adım. Adım büyüklüğü ekrandaki düğmenin
 * yazdığı değer: **+%20 can**, bedeli `iadungeon20cost` listesinden (10/15/20).
 *
 * ⚠️ Bu, `DotFullLifeMushroomCost`tan (48 tavanlı doğrusal hesap) AYRI mekanizma —
 *    bkz. D-183. Client tam-iyileştirme fiyatını kendi hesaplar, biz burada
 *    yalnız artan listeyi uyguluyoruz.
 *
 * ⚠️ Mantar tahsilatı `dotHandleStart`taki Ultimate ücretiyle AYNI atomik desende:
 *    tek UPDATE içinde bakiye kontrolü. Önce oku-sonra-yaz yapılırsa çift tıkla
 *    bakiye eksiye düşer.
 */
function dotHandleGetLife(PDO $db, $acc, array $args, int $now, array &$ret): void
{
	$playerId = (int) ($GLOBALS['playerID'] ?? 0);
	if ($playerId <= 0) return;

	$s = dotLoadState($db, $playerId);
	$stamp = dotLifeStamp($db, $playerId);
	$pct = dotLifePercent($stamp, $now);

	// Dolu canda satın alma yok — client de düğmeyi kapatıyor, sunucu da reddetsin.
	if ($pct >= 1.0) { appendDotRunPackets($db, $ret, $playerId, $now); return; }

	/* ★ HANGİ DÜĞME? — `args[1]` (istek alanı `field40`) ayırt ediyor (D-187):
	 *     1 = OnLifeRefillPartialClicked  → sabit **+%20**, bedel `iadungeon20cost`
	 *     2 = OnLifeRefillFullClicked     → **TAM** doldur, bedel 48−floor(pct×48)
	 * Ctor argümansız olduğu için önce "tek istek" sanmıştım; alanlar ctor'dan
	 * SONRA yazılıyor (`i32.store off=40`), yani ayırt edici kabloda VAR.
	 * Bilinmeyen mod güvenli tarafa, kısmi doldurmaya düşer. */
	$mode = (int) ($args[1] ?? 1);
	$full = ($mode === 2);

	$revives = max(0, (int) ($s['revives'] ?? 0));
	$step = $full ? (1.0 - $pct) : DOT_REVIVE_STEP_PCT;
	$cost = $full ? dotLifeFullCost($pct) : dotReviveCost($revives);
	if ($cost <= 0) { appendDotRunPackets($db, $ret, $playerId, $now); return; }

	$st = $db->prepare("UPDATE players SET mush = CAST(mush AS SIGNED) - :cost
		WHERE ID = :id AND CAST(mush AS SIGNED) >= :cost2");
	$st->execute([':cost' => $cost, ':id' => $playerId, ':cost2' => $cost]);
	if ($st->rowCount() < 1) exit('&Error:need more mushrooms');

	// İyileştirme = damgayı GERİYE almak (D-183). Sayaç YALNIZ kısmi doldurmada
	// artar — artan bedel "+%20" düğmesine ait; tam doldurma kendi doğrusal
	// fiyatını `dotLifeFullCost` ile ödüyor.
	$newStamp = dotLifeAdvanceStamp($stamp, $step, $now);
	$fields = ['hp_regen_stamp' => $newStamp];
	if (!$full) $fields['revives'] = $revives + 1;

	// Ölü koşuyu, eşiği geçtiyse hemen ayağa kaldır — oyuncunun ikinci kez
	// ENTER'a basması gerekmesin.
	$newPct = dotLifePercent($newStamp, $now);
	if ((int) ($s['status'] ?? 0) === DOT_STATUS_DEAD && $newPct >= DOT_LIFE_MIN_ENTER_PCT) {
		$maxHp = max(1, (int) ($s['hp_max'] ?? 1));
		$hp = max(1, (int) round($maxHp * $newPct));
		$s['hp'] = $hp; $s['hp_last'] = $hp; $s['status'] = dotResumeStatus($s);
		dotApplyReentryGemEffects($s);
		$fields = array_merge($fields, [
			'hp' => $s['hp'], 'hp_last' => $s['hp_last'], 'status' => $s['status'],
			'buffs' => $s['buffs'] ?? '[]', 'debuffs' => $s['debuffs'] ?? '[]',
			'used_buffs' => $s['used_buffs'] ?? '[]', 'used_debuffs' => $s['used_debuffs'] ?? '[]',
			'latest_buff_type' => (int) ($s['latest_buff_type'] ?? 0),
		]);
	}
	dotSaveState($db, $playerId, $fields);

	// Mantar bakiyesi ekranda ANINDA güncellensin (Ultimate ücretinde de böyle —
	// yoksa oyuncu "gitmedi" diyor, çık-gir yapınca düşmüş görünüyordu).
	if (method_exists($acc, 'getPlayerSave')) {
		$ret[] = 'ownplayersave.playerSave:' . $acc->getPlayerSave();
	}
	appendDotRunPackets($db, $ret, $playerId, $now);
}

/** Sunucu-otoriter interaction/status/room eslesmesi; replay ve sahte act'leri reddeder. */
function dotInvalidInteractionError(array $s, int $ia): string
{
	return sprintf(
		'dot invalid interaction v0824k i=%d s=%d t=%d r=%d l=%d d=%d q=%d e=%d',
		$ia,
		(int) ($s['status'] ?? DOT_STATUS_NONE),
		(int) ($s['step_type'] ?? DOT_STEP_NONE),
		(int) ($s['room'] ?? 0),
		(int) ($s['loot_item'] ?? 0),
		dotHasCollectibleLoot($s) ? 1 : 0,
		count(dotJsonArray($s['pending_items'] ?? '[]')),
		count(dotJsonArray($s['pending_effects'] ?? '[]'))
	);
}

function dotInteractionAllowed(array $s, int $ia): bool
{
	$status = (int) ($s['status'] ?? DOT_STATUS_NONE);
	$step = (int) ($s['step_type'] ?? DOT_STEP_NONE);
	$isMove = $ia >= 1 && $ia <= DOT_IA_MOVE_MAX
		&& ((($ia & DOT_IA_GO_LEFT) === DOT_IA_GO_LEFT) || (($ia & DOT_IA_GO_RIGHT) === DOT_IA_GO_RIGHT));
	if ($isMove) return $status === DOT_STATUS_DECISION;
	if ($ia === DOT_IA_PROCEED) {
		return $status === DOT_STATUS_ROOM_DONE
			|| ($status === DOT_STATUS_STEP1 && dotRewardUsesProceed($step))
			|| ($status === DOT_STATUS_STEP1 && $step === DOT_STEP_EMPTY)
			// Generic special-room screens use Proceed; specialised screens can
			// send SpecialUse. The server accepts both but resolves the room once.
			|| ($status === DOT_STATUS_STEP1
				&& $step >= DOT_STEP_SPECIAL_FIRST && $step <= DOT_STEP_SPECIAL_LAST);
	}
	if ($ia === DOT_IA_ITEM_COLLECT) {
		return $step === DOT_STEP_LOOT_ITEM
			|| dotHasPendingResourceCollect($s)
			|| dotHasCollectibleLoot($s)
			|| dotIsIdempotentItemCollectReplay($s);
	}
	if (!in_array($status, [DOT_STATUS_STEP1, DOT_STATUS_STEP2, DOT_STATUS_STEP3], true)) return false;

	if (in_array($ia, [DOT_IA_MONSTER_FIGHT, DOT_IA_MONSTER_FLEE], true)) return dotIsFightStep($step);
	if (in_array($ia, [DOT_IA_CONTAINER_OPEN, DOT_IA_CONTAINER_OPEN_KEY, DOT_IA_CONTAINER_IGNORE], true)) {
		return $step === DOT_STEP_CONTAINER;
	}
	if ($ia === DOT_IA_ITEM_IGNORE) return $step === DOT_STEP_LOOT_ITEM;
	if (in_array($ia, [DOT_IA_TRAP_ACTIVATE, DOT_IA_TRAP_DEFUSE], true)) return $step === DOT_STEP_TRAP;
	if (in_array($ia, [DOT_IA_RPS_ROCK, DOT_IA_RPS_PAPER, DOT_IA_RPS_SCISSORS], true)) return $step === 308;
	if ($ia === DOT_IA_MERCHANT_REROLL) {
		return in_array($step, [DOT_STEP_SPECIAL_MERCHANT, DOT_STEP_SPECIAL_DEBUFFMERCHANT], true);
	}
	if (in_array($ia, [DOT_IA_SPECIAL_USE, DOT_IA_SPECIAL_IGNORE], true)) {
		if ($ia === DOT_IA_SPECIAL_USE && dotHasPendingResourceCollect($s)) return false;
		return $step >= DOT_STEP_SPECIAL_FIRST && $step <= DOT_STEP_SPECIAL_LAST;
	}
	return false;
}

/** Official post-victory effects of named golden-room enemies. */
function dotApplySpecialFightVictory(array &$s, int $step): array
{
	if ($step === 325) dotApplyHeal($s, 0.30);       // Pig room: net life gain.
	if ($step === 313) dotAddBuff($s, 8, 3, 10);    // Valaraukar: Road to Recovery.
	if ($step === 327) dotAddRandomBlessing($s);    // 3D Shakes (suppressed in client 15.200).
	// Special_TV is the birthday Flying Tube: exactly ten Lucky Coins, not a blessing.
	return $step === 320 ? ['luckycoin' => 10] : [];
}

/** Resolve the official golden-room rock-paper-scissors outcome.
 * Return value: 0 draw, 1 player wins, 2 gambler wins.
 */
function dotResolveRps(array &$s, int $interaction): int
{
	$mine = $interaction - DOT_IA_RPS_ROCK; // 0 rock, 1 paper, 2 scissors
	if ($mine < 0 || $mine > 2) return 0;
	if (!isset($s['seed'])) $s['seed'] = 0;
	$his = dotRandRange($s['seed'], 0, 2);
	$outcome = ($mine - $his + 3) % 3;
	if ($outcome === 1) {
		// Official reward is a blessing only; no extra epic/item is awarded.
		dotAddRandomBlessing($s);
	} elseif ($outcome === 2) {
		dotAddRandomCurse($s);
		dotApplyDamage($s, 0.10);
	}
	return $outcome;
}

/** @return array<int,int>|null */
function dotMerchantOffer(array $s, int $type): ?array
{
	foreach (dotJsonArray($s['merchant'] ?? '[]') as $row) {
		if (is_array($row) && count($row) >= 4 && (int) $row[0] === $type) {
			return array_map('intval', array_slice(array_values($row), 0, 4));
		}
	}
	return null;
}

/** `IADungeonMerchantBuy(BuffType, KeyPrice)`. */
function dotHandleMerchantBuy(PDO $db, $acc, array $args, int $now, array &$ret): void
{
	$playerId = (int) ($acc->data['ID'] ?? 0);
	if ($playerId <= 0) return;
	$s = dotLoadState($db, $playerId);
	$type = (int) ($args[0] ?? 0);
	$sentPrice = (int) ($args[1] ?? -1);
	$offer = dotMerchantOffer($s, $type);
	if ((int) ($s['status'] ?? 0) !== DOT_STATUS_STEP1
		|| (int) ($s['step_type'] ?? 0) !== DOT_STEP_SPECIAL_MERCHANT
		|| $offer === null || $sentPrice !== (int) $offer[3]) {
		$ret[] = 'error:dot invalid merchant offer';
		appendDotRunPackets($db, $ret, $playerId, $now);
		return;
	}
	$price = max(0, (int) $offer[3]);
	if ((int) ($s['dkeys'] ?? 0) < $price) {
		$ret[] = 'error:dot no keys';
		appendDotRunPackets($db, $ret, $playerId, $now);
		return;
	}
	$s['dkeys'] = (int) ($s['dkeys'] ?? 0) - $price;
	dotAddBuff($s, $type, (int) $offer[1], (int) $offer[2]);
	$s['merchant'] = '[]';
	$s['status'] = DOT_STATUS_ROOM_DONE;
	dotSaveState($db, $playerId, [
		'dkeys' => $s['dkeys'], 'buffs' => $s['buffs'], 'used_buffs' => $s['used_buffs'],
		'latest_buff_type' => $s['latest_buff_type'], 'merchant' => '[]', 'status' => $s['status'],
	]);
	appendDotRunPackets($db, $ret, $playerId, $now);
}

/** `IADungeonDebuffMerchantBuy(DebuffType, KeysReceived)`. */
function dotHandleDebuffMerchantBuy(PDO $db, $acc, array $args, int $now, array &$ret): void
{
	$playerId = (int) ($acc->data['ID'] ?? 0);
	if ($playerId <= 0) return;
	$s = dotLoadState($db, $playerId);
	$type = (int) ($args[0] ?? 0);
	$sentKeys = (int) ($args[1] ?? -1);
	$offer = dotMerchantOffer($s, $type);
	if ((int) ($s['status'] ?? 0) !== DOT_STATUS_STEP1
		|| (int) ($s['step_type'] ?? 0) !== DOT_STEP_SPECIAL_DEBUFFMERCHANT
		|| $offer === null || $sentKeys !== (int) $offer[3]) {
		$ret[] = 'error:dot invalid debuff merchant offer';
		appendDotRunPackets($db, $ret, $playerId, $now);
		return;
	}
	$keys = max(1, (int) $offer[3]);
	$s['dkeys'] = (int) ($s['dkeys'] ?? 0) + $keys;
	$s['run_keys'] = (int) ($s['run_keys'] ?? 0) + $keys;
	dotAddBuff($s, $type, (int) $offer[1], (int) $offer[2]);
	$s['merchant'] = '[]';
	$s['status'] = DOT_STATUS_ROOM_DONE;
	dotSaveState($db, $playerId, [
		'dkeys' => $s['dkeys'], 'run_keys' => $s['run_keys'], 'debuffs' => $s['debuffs'],
		'used_debuffs' => $s['used_debuffs'], 'latest_buff_type' => $s['latest_buff_type'],
		'merchant' => '[]', 'status' => $s['status'],
	]);
	appendDotRunPackets($db, $ret, $playerId, $now);
}

function dotHandleInteract(PDO $db, $acc, array $args, int $now, array &$ret): void
{
	$playerId = (int) ($acc->data['ID'] ?? 0);
	if ($playerId <= 0) return;
	$s = dotLoadState($db, $playerId);
	if (!isset($s['seed'])) return;
	dotUpgradeDoorBranches($db, $playerId, $s);

	$map = json_decode((string) ($s['map'] ?? ''), true);
	if (!is_array($map) || !$map) return;

	$ia = (int) ($args[0] ?? 0);
	if (!dotInteractionAllowed($s, $ia)) {
		$ret[] = 'error:' . dotInvalidInteractionError($s, $ia);
		appendDotRunPackets($db, $ret, $playerId, $now);
		return;
	}
	$roomsTotal = max(1, (int) $s['rooms_total']);
	$room = max(1, (int) $s['room']);
	$changed = [];
	$goldBefore = (int) ($s['run_gold'] ?? 0);
	$externalRewards = [];
	$responseState = [];
	$resourceCollectStep = 0;

	// ── Kapı seçimi (GoLeft/GoRight + WithKey/Defuse bayrakları) ────────────────
	if (($ia & DOT_IA_GO_LEFT) === DOT_IA_GO_LEFT || ($ia & DOT_IA_GO_RIGHT) === DOT_IA_GO_RIGHT) {
		if ($ia <= DOT_IA_MOVE_MAX) { // yalnız hareket ailesi (20+ dövüş/sandık vb.)
			// ★ Bedel SEÇİLEN kapıya göre: sol mu sağ mı? (önce tek kapı varsayılıyordu)
			$side = (($ia & DOT_IA_GO_RIGHT) === DOT_IA_GO_RIGHT) ? 'right' : 'left';
			$doors = dotCurrentDoors($s);
			$doorType = $doors[$side]['s'];
			// Örülü kapıdan geçilemez — client zaten tıklatmaz, sunucu da reddeder.
			if ($doorType === DOT_STEP_BLOCKED) return;
			$keyCost = dotDoorKeyCost($doorType);
			if ($keyCost > 0 && dotHasBuff($s, 105)) $keyCost *= max(2, dotGetBuffPower($s, 105));
			if ($keyCost > 0 && dotConsumeBuff($s, 5)) $keyCost = 0;
			if ($keyCost > 0 && ($ia & DOT_IA_WITH_KEY) !== DOT_IA_WITH_KEY) {
				$ret[] = 'error:dot key required';
				return;
			}
			if ($keyCost > 0) {
				$have = (int) $s['dkeys'];
				if ($have < $keyCost) { $ret[] = 'error:dot no keys'; return; }
				$s['dkeys'] = $have - $keyCost;
			}
			if ($doorType === DOT_STEP_DOOR_HP) {
				// Kurban kapısı: anahtar yerine CAN bedeli — %12-15 (araştırma §5).
				$reduction = dotGemEffectValue($s, DOT_GEM_EFFECT_HP_DOOR_DAMAGE, false);
				dotApplyDamage($s, 0.13 * max(0.10, 1 - ($reduction / 100)));
			}
			$cursedTrap = (int) ($doors[$side]['c'] ?? 0) === 1;
			if ((int) ($s['hp'] ?? 0) > 0 && $doorType === DOT_STEP_DOOR_CURSE && !$cursedTrap) dotAddRandomCurse($s);
			$trap = (int) ($doors[$side]['t'] ?? 0);
			if ((int) ($s['hp'] ?? 0) > 0 && $trap > 0) {
				$defused = (($ia & DOT_IA_DEFUSE) === DOT_IA_DEFUSE) || dotConsumeBuff($s, 4);
				if (!$defused) {
					if ($cursedTrap) {
						dotAddRandomCurse($s);
					} else {
						$reduction = dotGemEffectValue($s, DOT_GEM_EFFECT_TRAP_DAMAGE, false);
						dotApplyDamage($s, 0.10 * max(0.10, 1 - ($reduction / 100)));
						if (dotGemEffectValue($s, DOT_GEM_EFFECT_TRAP_DEBUFF_TIER2, true) > 0) dotAddRandomCurse($s);
					}
				}
			}
			if ((int) ($s['hp'] ?? 0) > 0) {
				$currentIndex = $room - 1;
				$branchKey = $side === 'right' ? 'nr' : 'nl';
				$destination = $map[$currentIndex][$branchKey] ?? null;
				$room = min($roomsTotal, $room + 1);
				$s['room'] = $room;
				$targetIndex = $room - 1;
				if (is_array($destination) && isset($map[$targetIndex])) {
					$nextStep = (int) ($destination['s'] ?? DOT_STEP_EMPTY);
					if (in_array($nextStep, dotValidStepTypes(), true)) {
						$map[$targetIndex]['s'] = $nextStep;
						$map[$targetIndex]['v'] = (int) ($destination['v'] ?? 0);
						$s['map'] = json_encode($map);
					}
				}
				dotApplyRoomToState($s, $map);
				dotTickRoomEffects($s);
			}
		}
	}

	// ── Oda içeriğini çöz ───────────────────────────────────────────────────────
	switch ($ia) {
		case DOT_IA_MONSTER_FIGHT: {
			$step = (int) ($s['step_type'] ?? 0);
			$isBoss = ($step === DOT_STEP_MINIBOSS || $step === DOT_STEP_BOSS);
			$rewardEffects = [];
			$rewardAfterStatus = DOT_STATUS_ROOM_DONE;
			$itemQueued = false;
			$s['total_monsters'] = (int) ($s['total_monsters'] ?? 0) + 1;
			// Hasar oda bandından; boss daha sert vurur (kaçış da yok).
			$oneHit = !$isBoss && dotHasBuff($s, 2);
			if (!$oneHit) dotApplyDamage($s, null, true, $isBoss);
			if ($isBoss) dotApplyDamage($s, 0.08, true, true);      // boss ek darbe
			if ((int) $s['hp'] <= 0) break;             // öldüyse oda çözülmez
			$externalRewards = array_merge($externalRewards, dotApplySpecialFightVictory($s, $step));
			if (!$isBoss) {
				$blessingChance = dotGemEffectValue($s, DOT_GEM_EFFECT_MONSTER_BUFF_CHANCE, false);
				if ($blessingChance > 0 && dotRandChance(
					array_replace($s, ['room' => (int) ($s['room'] ?? 0) + 211]),
					min(100, $blessingChance)
				)) dotAddRandomBlessing($s);
			}
			// Canavardan anahtar (araştırma §5: "Key Moment" lütfu bunu 2'ye çıkarır)
			$keyChance = 30 + dotGemEffectValue($s, DOT_GEM_EFFECT_KEY_CHANCE, false)
				- dotGemEffectValue($s, DOT_GEM_EFFECT_KEY_CHANCE, true);
			$keyCount = 1;
			if (!$isBoss && dotHasBuff($s, 6)) {
				$keyChance = max($keyChance, dotGetBuffPower($s, 6));
				$keyCount = 2;
				dotConsumeBuff($s, 6);
			}
			if (dotRandChance($s, max(0, min(100, $keyChance)))) {
				$s['dkeys'] = (int) $s['dkeys'] + $keyCount;
				$s['run_keys'] = (int) ($s['run_keys'] ?? 0) + $keyCount;
			}
			$gold = dotScaleGoldReward($s, $acc, dotRandRangeState($s, 100, 900));
			$gold = (int) round($gold * (1 + (dotGemEffectValue($s, DOT_GEM_EFFECT_GOLD_FIGHTS, false) / 100)
				- (dotGemEffectValue($s, DOT_GEM_EFFECT_GOLD_FIGHTS, true) / 100)));
			$gold = max(0, min(2000000000, $gold));
			$s['run_gold'] = (int) ($s['run_gold'] ?? 0) + $gold;
			$s['total_gold'] = (int) ($s['total_gold'] ?? 0) + $gold;
			// Special_TV awards Lucky Coins. It is a client-visible loot step,
			// not merely a silent playerSave delta.
			if ((int) ($externalRewards['luckycoin'] ?? 0) > 0) {
				$rewardEffects[] = [DOT_STEP_LOOT_LUCKY_COINS, (int) $externalRewards['luckycoin']];
			}
			// BossRoom supports exactly one terminal reward transition: physical item
			// -> GemOfFate (mini boss) or physical item -> Completed (final boss).
			// Inserting LootGold between those states makes BossRoom.LeaveRoom take the
			// normal exit branch, leaving the camera zoomed and skipping the dedicated
			// Gem/End screens. Boss gold is still credited through run_gold/playerSave.
			if (!$isBoss && $gold > 0) $rewardEffects[] = [DOT_STEP_LOOT_GOLD, $gold];
			// Mini boss / final boss destansı ya da efsanevi düşürür
			if (!$isBoss && (int) ($s['floor'] ?? 1) >= 2
				&& dotRandChance($s, 12 + dotGemEffectValue($s, DOT_GEM_EFFECT_MONSTER_DEBUFF_CHANCE, true))) {
				dotAddRandomCurse($s);
			}
			if ($step === DOT_STEP_MINIBOSS) {
				dotOfferGems($s);
				$epic = dotGenerateRewardItem($acc, false, true);
				$itemQueued = $epic ? dotQueueLootItems($s, [$epic], DOT_STATUS_ROOM_DONE) : false;
			} elseif ($step === DOT_STEP_BOSS) {
				$count = ((int) ($s['is_ultimate'] ?? 0) === 1) ? 3 : 1;
				$rewards = [];
				for ($i = 0; $i < $count; $i++) {
					$reward = dotGenerateRewardItem($acc, true, true);
					if ($reward) $rewards[] = $reward;
				}
				// Both Normal and Ultimate final bosses must expose Completed as soon as
				// their first physical reward is handled. EnterDungeonAction uses this
				// status to open the original DungeonEndScreen.
				$rewardAfterStatus = DOT_STATUS_COMPLETED;
				$itemQueued = dotQueueLootItems($s, $rewards, $rewardAfterStatus);
			}
			// Ultimate's remaining rewards are handled by DotMultiRewardScreen
			// immediately after the first item, so room-level effects cannot follow it.
			if ($rewardAfterStatus === DOT_STATUS_COMPLETED && $itemQueued) $rewardEffects = [];
			$effectQueued = dotQueueRewardEffects($s, $rewardEffects, $rewardAfterStatus);
			if (!$itemQueued && !$effectQueued) {
				$s['status'] = $rewardAfterStatus;
				if ($rewardAfterStatus === DOT_STATUS_COMPLETED) {
					$s['complete_runs'] = (int) ($s['complete_runs'] ?? 0) + 1;
				}
			}
			break;
		}
		// Kaçış: temel şans %50 (araştırma §6.2). Başarısızsa TAM hasar, ganimet yok.
		// ⚠️ Boss odasından kaçılamaz — client de sunmaz, sunucu da reddeder.
		case DOT_IA_MONSTER_FLEE: {
			$step = (int) ($s['step_type'] ?? 0);
			if ($step === DOT_STEP_MINIBOSS || $step === DOT_STEP_BOSS) return;
			$fleeChance = 50 + dotGetBuffPower($s, 3) - dotGetBuffPower($s, 103)
				+ dotGemEffectValue($s, DOT_GEM_EFFECT_FLEE_CHANCE, false)
				- dotGemEffectValue($s, DOT_GEM_EFFECT_FLEE_CHANCE, true);
			$escaped = dotRandChance($s, max(5, min(95, $fleeChance)));
			if (!$escaped) {
				$base = 1 - (dotGemEffectValue($s, DOT_GEM_EFFECT_FLEE_DAMAGE, false) / 100)
					+ (dotGemEffectValue($s, DOT_GEM_EFFECT_FLEE_DAMAGE, true) / 100);
				dotApplyDamage($s, null, true, false, max(0.10, $base));
				if ((int) $s['hp'] <= 0) break;
			} else {
				if (dotRandChance($s, dotGemEffectValue($s, DOT_GEM_EFFECT_FLEE_KEY_CHANCE, false))) {
					$s['dkeys'] = (int) $s['dkeys'] + 1; $s['run_keys'] = (int) ($s['run_keys'] ?? 0) + 1;
				}
				if (dotRandChance($s, dotGemEffectValue($s, DOT_GEM_EFFECT_FLEE_DEBUFF_CHANCE, true))) dotAddRandomCurse($s);
			}
			$s['status'] = DOT_STATUS_ROOM_DONE;
			break;
		}
		case DOT_IA_CONTAINER_OPEN:
		case DOT_IA_CONTAINER_OPEN_KEY: {
			// ★ ALTIN SILVER cinsinden (oyun-içi doğrulandı: 103 silver = 1 altın)
			if ($ia === DOT_IA_CONTAINER_OPEN_KEY) {
				if ((int) ($s['dkeys'] ?? 0) < 1) { $ret[] = 'error:dot no keys'; return; }
				$s['dkeys'] = (int) $s['dkeys'] - 1;
			}
			$container = (int) ($s['step_value'] ?? 0);
			$rewardEffects = [];
			$receivedBuff = false;
			if ($container === 600) {
				$reduction = dotGemEffectValue($s, DOT_GEM_EFFECT_HP_CHEST_DAMAGE, false);
				dotApplyDamage($s, 0.13 * max(0.10, 1 - ($reduction / 100)));
				if ((int) ($s['hp'] ?? 0) <= 0) break;
			}
			if ($container === 601) {
				dotAddRandomCurse($s);
				$receivedBuff = (int) ($s['latest_buff_type'] ?? 0) !== 0;
			}
			$isBarrel = in_array($container, [200, 201, 202, 400], true);
			$rollState = array_replace($s, ['room' => (int) $s['room'] + $container + $ia]);
			$roll = dotRandRangeState($rollState, 1, 100);
			$itemChance = max(0, 28 - dotGemEffectValue($s, DOT_GEM_EFFECT_ITEM_CHANCE, true));
			// Client ContainerType is authoritative here: 0/1/2 are the three actual
			// chests (Bronze/Silver/Gold). Opening one and silently resolving to a
			// non-item roll made the chest animation finish without ever entering the
			// measured LootItem(900) -> ItemCollect(60) -> ShowLoot sequence. Keep the
			// random table for boxes/barrels/corpses/risk chests, but make every real
			// chest expose a physical reward. Gold and Box3 remain guaranteed epic.
			$isPhysicalChest = in_array($container, [0, 1, 2], true);
			$isGuaranteedItem = $isPhysicalChest || in_array($container, [102], true);
			$isEpicItem = in_array($container, [2, 102], true);
			$queued = false;
			if ($isBarrel) {
				$buffChance = 50 + dotGemEffectValue($s, DOT_GEM_EFFECT_BARREL_BUFF_CHANCE, false)
					- dotGemEffectValue($s, DOT_GEM_EFFECT_BARREL_BUFF_CHANCE, true);
				$betterChance = dotGemEffectValue($s, DOT_GEM_EFFECT_BARREL_BUFF_TIER2, false);
				$betterBlessing = $betterChance > 0 && dotRandChance(
					array_replace($rollState, ['room' => (int) ($rollState['room'] ?? 0) + 307]),
					min(100, $betterChance)
				);
				if ($roll <= max(5, min(95, $buffChance))) dotAddRandomBlessing($s, $betterBlessing);
				else dotAddRandomCurse($s);
				$receivedBuff = (int) ($s['latest_buff_type'] ?? 0) !== 0;
			} elseif ($isGuaranteedItem || $roll <= $itemChance) {
				$reward = dotGenerateRewardItem($acc, false, $isEpicItem);
				$queued = $reward ? dotQueueLootItems($s, [$reward], DOT_STATUS_ROOM_DONE) : false;
				// A real chest must never become an empty room even if item generation is
				// unavailable for a malformed/legacy account. The normal online account
				// path queues 900 above; this is only a visible, reconnect-safe fallback.
				if ($isGuaranteedItem && !$queued) {
					$gold = dotScaleGoldReward($s, $acc, dotRandRangeState($s, 2500, 5000));
					$s['run_gold'] = (int) ($s['run_gold'] ?? 0) + $gold;
					$s['total_gold'] = (int) ($s['total_gold'] ?? 0) + $gold;
					if ($gold > 0) $rewardEffects[] = [DOT_STEP_LOOT_GOLD, $gold];
				}
			} elseif ($roll <= 45) {
				dotAddRandomBlessing($s);
				$receivedBuff = (int) ($s['latest_buff_type'] ?? 0) !== 0;
			} elseif ($roll <= 92) {
				$gold = dotScaleGoldReward($s, $acc, dotRandRangeState($s, 500, 5000));
				$goldPct = 100 + dotGetBuffPower($s, 1)
					+ dotGemEffectValue($s, DOT_GEM_EFFECT_GOLD_AMOUNT, false)
					+ dotGemEffectValue($s, DOT_GEM_EFFECT_GOLD_CONTAINERS, false)
					- dotGemEffectValue($s, DOT_GEM_EFFECT_GOLD_AMOUNT, true)
					- dotGemEffectValue($s, DOT_GEM_EFFECT_GOLD_CONTAINERS, true);
				if (dotHasBuff($s, 104)) $goldPct = min($goldPct, max(0, dotGetBuffPower($s, 104)));
				$gold = max(0, min(2000000000, (int) round($gold * max(0, $goldPct) / 100)));
				$s['run_gold'] = (int) ($s['run_gold'] ?? 0) + $gold;
				$s['total_gold'] = (int) ($s['total_gold'] ?? 0) + $gold;
				if ($gold > 0) $rewardEffects[] = [DOT_STEP_LOOT_GOLD, $gold];
			}
			if (!$isBarrel) {
				$extraBuffChance = dotGemEffectValue($s, DOT_GEM_EFFECT_CONTAINER_EXTRA_BUFF, false);
				if ($extraBuffChance > 0 && dotRandChance(
					array_replace($rollState, ['room' => (int) ($rollState['room'] ?? 0) + 509]),
					min(100, $extraBuffChance)
				)) {
					dotAddRandomBlessing($s);
					$receivedBuff = (int) ($s['latest_buff_type'] ?? 0) !== 0;
				}
			}
			// The container callback already displays LatestBuffType alongside an
			// item/gold reward. Use 902 only when the buff itself is the sole loot;
			// otherwise the same buff would animate twice.
			if ($receivedBuff && !$queued && !$rewardEffects) {
				$rewardEffects[] = [DOT_STEP_RECEIVE_BUFF, (int) $s['latest_buff_type']];
			}
			$effectQueued = dotQueueRewardEffects($s, $rewardEffects, DOT_STATUS_ROOM_DONE);
			if (!$queued && !$effectQueued) $s['status'] = DOT_STATUS_ROOM_DONE;
			break;
		}
		case DOT_IA_CONTAINER_IGNORE:
		case DOT_IA_SPECIAL_IGNORE:
		case DOT_IA_ITEM_IGNORE:
			// WaterRoom's client-side timer sends SpecialIgnore (51) when the
			// 10-second escape window expires. Official behavior is drowning,
			// not a consequence-free skip.
			if ($ia === DOT_IA_SPECIAL_IGNORE && (int) ($s['step_type'] ?? 0) === 306) {
				dotApplyDamage($s, 1.0);
				break;
			}
			if ($ia === DOT_IA_ITEM_IGNORE) {
				$s['loot_item_data'] = ''; $s['loot_item'] = 0; $s['pending_items'] = '[]';
				dotContinueRewardSequence($s);
				break;
			}
			if ($ia === DOT_IA_SPECIAL_IGNORE
				&& in_array((int) ($s['step_type'] ?? 0), [DOT_STEP_SPECIAL_MERCHANT, DOT_STEP_SPECIAL_DEBUFFMERCHANT], true)) {
				$s['merchant'] = '[]';
			}
			$s['status'] = DOT_STATUS_ROOM_DONE;
			break;
		case DOT_IA_ITEM_COLLECT:
			$resourceCollectStep = (int) ($s['step_type'] ?? DOT_STEP_NONE);
			$resourceReward = dotCompleteResourceCollect($s, $responseState);
			if ($resourceReward !== null) {
				$externalRewards = $resourceReward;
				break;
			}
			if (dotIsIdempotentItemCollectReplay($s)) {
				// The first online request already saved the item. Return the current
				// room state without granting or advancing anything a second time.
				break;
			}
			$collectedLoot = dotLootRaw($s['loot_item_data'] ?? '');
			$completionLoot = (int) ($s['loot_after_status'] ?? DOT_STATUS_ROOM_DONE) === DOT_STATUS_COMPLETED;
			$autoSold = false;
			if (!dotCollectLootItem($s, $acc, $ret)) {
				if (in_array(DOT_ERROR_INVENTORY_FULL, $ret, true)) {
					$ret = array_values(array_filter($ret,
						static fn($packet) => $packet !== DOT_ERROR_INVENTORY_FULL));
					// ItemCollect has no second reward callback. Credit the exact sell
					// value and persist RoomDone/GemOfFate directly; queuing LootGold
					// here strands the client at the exit until a reconnect.
					$autoSaleSilver = dotAutoSellLootItem($s, false);
					if ($autoSaleSilver >= 0) {
						$autoSold = true;
					}
				}
				if (!$autoSold) return;
			}
			if (!$autoSold) dotMarkItemCollectAcknowledged($s, $collectedLoot, $completionLoot);
			if (!$autoSold && $collectedLoot && !$completionLoot) {
				// ADungeonRoom starts ShowLoot only after ItemCollect's response has
				// updated the Dungeons model. Persisting the cleared/next queue is
				// correct, but publishing that state immediately removes the Item at
				// DotInfo offset 148 before ItemSprites.LoadItem can render it. Keep
				// the item in this one response only; the DB and later polls remain
				// consumed, so reconnect/replay cannot grant it twice.
				$responseState['loot_item_data'] = json_encode($collectedLoot);
				$responseState['loot_item'] = (int) $collectedLoot['type'];
			}
			break;
		case DOT_IA_TRAP_DEFUSE:
			$s['status'] = DOT_STATUS_ROOM_DONE;
			break;

		// ★★★ 2026-08-11 — BUNLAR HİÇ KARŞILANMIYORDU ⇒ client SONSUZA KADAR BEKLİYORDU.
		// Oyun-içi belirti: çarkıfelek çevrildi, ödül gelmedi, ekran KİLİTLİ kaldı.
		// Client bir etkileşim gönderdiğinde sunucu durumu ilerletmezse hiçbir şey
		// olmuyor ve oda asla bitmiyor. Özel odaların TAMAMI bu yüzden çıkmazdı.
		case DOT_IA_SPECIAL_USE:
			$externalRewards = dotResolveAndQueueSpecialRoom($s, (int) ($s['step_type'] ?? 0), $acc);
			break;

		// Resmî davranış: kazanç = lütuf; beraberlik = hiçbir şey;
		// kayıp = lanet + can kaybı. Eşya ödülü yoktur.
		case DOT_IA_RPS_ROCK:
		case DOT_IA_RPS_PAPER:
		case DOT_IA_RPS_SCISSORS: {
			dotResolveRps($s, $ia);
			$s['status'] = DOT_STATUS_ROOM_DONE;
			break;
		}

		// Tüccar tezgâhını deterministik biçimde yenile; iamerchant yeni teklifleri yayımlar.
		case DOT_IA_MERCHANT_REROLL:
			$s['merchant_rerolls'] = max(0, (int) ($s['merchant_rerolls'] ?? 0)) + 1;
			dotGenerateMerchantOffers($s,
				(int) ($s['step_type'] ?? 0) === DOT_STEP_SPECIAL_DEBUFFMERCHANT);
			$s['status'] = DOT_STATUS_STEP1;
			break;
		case DOT_IA_TRAP_ACTIVATE:
			if (!dotConsumeBuff($s, 4)) {
				$reduction = dotGemEffectValue($s, DOT_GEM_EFFECT_TRAP_DAMAGE, false);
				dotApplyDamage($s, 0.10 * max(0.10, 1 - ($reduction / 100)));
			}
			$s['status'] = DOT_STATUS_ROOM_DONE;
			break;
		// ★ `Proceed` ODAYI İLERLETMEZ — içerik fazından KAPI SEÇİM fazına geçirir.
		// Client `GetLeftInteraction` gövdesi: `Status == 100` iken tek geçerli
		// etkileşim `Proceed(70)`. Ondan sonra kapı seçimi (`Decision`) gelmeli;
		// odayı burada ilerletmek kapı seçimini komple atlatıyordu.
		// Sonraki odaya geçiş `GoLeft`/`GoRight` ile oluyor (yukarıdaki blok).
		case DOT_IA_PROCEED:
			if ((int) ($s['status'] ?? DOT_STATUS_NONE) === DOT_STATUS_STEP1
				&& (int) ($s['step_type'] ?? 0) >= DOT_STEP_SPECIAL_FIRST
				&& (int) ($s['step_type'] ?? 0) <= DOT_STEP_SPECIAL_LAST) {
				$externalRewards = dotResolveAndQueueSpecialRoom($s, (int) $s['step_type'], $acc);
				break;
			}
			// ADungeonRoom.Loot acknowledges visual reward steps with Proceed(70).
			if ((int) ($s['status'] ?? DOT_STATUS_NONE) === DOT_STATUS_STEP1
				&& dotRewardUsesProceed((int) ($s['step_type'] ?? DOT_STEP_NONE))) {
				$s['step_type'] = DOT_STEP_NONE;
				$s['step_value'] = 0;
				dotContinueRewardSequence($s);
				if ((int) ($s['status'] ?? 0) === DOT_STATUS_COMPLETED) {
					$s['complete_runs'] = (int) ($s['complete_runs'] ?? 0) + 1;
				}
				break;
			}
			if ($room >= $roomsTotal) {
				$s['status'] = DOT_STATUS_COMPLETED;
				$s['complete_runs'] = (int) ($s['complete_runs'] ?? 0) + 1;
			} else {
				$s['status'] = DOT_STATUS_DECISION;   // iki kapı sunulsun
			}
			break;
	}

	// ⚠️ `hp_regen_stamp` BURADA OLMAK ZORUNDA: ölümde yazılıyor ama kaydedilen
	// alanlar listesinde olmayan hiçbir değer DB'ye ulaşmıyor (buffs/debuffs aynı
	// hatayı bir kez yaşadı — D-179).
	foreach (['room','floor','status','step_type','step_value','door_trap','dkeys','hp','hp_last',
		'run_items','run_epics','run_keys','run_gold','total_monsters','total_gold','complete_runs',
		'total_epics','total_legendaries','buffs','debuffs','used_buffs','used_debuffs',
		'latest_buff_type','gems','gem_offers','map','loot_item','loot_item_data','pending_items','pending_effects',
		'loot_after_status','hp_regen_stamp','merchant','merchant_rerolls'] as $k) {
		if (array_key_exists($k, $s)) $changed[$k] = $s[$k];
	}
	if ($externalRewards) {
		$grant = dotGrantPlayerResources($db, $acc, $externalRewards, $ret);
		if (empty($grant['ok'])) {
			$ret[] = 'error:dot resource reward failed';
			if (dotIsResourceRoomStep($resourceCollectStep)) {
				dotCancelResourceCollect($s, $resourceCollectStep);
				$changed['status'] = (int) $s['status'];
				$changed['step_type'] = (int) $s['step_type'];
				$changed['step_value'] = (int) ($s['step_value'] ?? 0);
				$changed['pending_effects'] = (string) $s['pending_effects'];
			}
		}
	}
	$goldDelta = max(0, (int) ($s['run_gold'] ?? 0) - $goldBefore);
	if ($goldDelta > 0) {
		$credit = $db->prepare('UPDATE players SET silver = silver + :gold WHERE ID = :id');
		$credit->execute([':gold' => $goldDelta, ':id' => $playerId]);
		if (isset($acc->data['silver'])) $acc->data['silver'] = (int) $acc->data['silver'] + $goldDelta;
		if (method_exists($acc, 'getPlayerSave')) $ret[] = 'ownplayersave.playerSave:' . $acc->getPlayerSave();
	}
	dotSaveState($db, $playerId, $changed);
	appendDotRunPackets($db, $ret, $playerId, $now, true, $responseState);

	// ★★★ 2026-08-11 — CAN BARININ "İNİP GERİ DÖNMESİ"NİN KÖK NEDENİ.
	//
	// `iadungeonsave`de iki alan var: `playerhealth` (şu an) ve `playerhealthlast`
	// (önceki). Client can barını `DotConsts.UpdatePlayerLifeDuration` süresince
	// **hp_last → hp** diye ANİMASYONLA çiziyor; yani `hp_last` "nereden başlasın"
	// demek, kalıcı bir veri değil.
	//
	// Biz `hp_last`i DB'ye kalıcı yazıyorduk. Sonraki HER poll aynı çifti tekrar
	// gönderiyor ⇒ bar her seferinde eski değere SIÇRAYIP yeniden iniyordu.
	// Oyun-içi belirti: *"can iniyor sonra eski hâline dönüyor."*
	//
	// ⇒ Yanıt üretildikten SONRA `hp_last = hp` yazılıyor: animasyon bir kez oynar,
	//   sonraki poll'larda fark kalmadığı için bar sabit durur.
	if (array_key_exists('hp', $s) && (int) ($s['hp_last'] ?? 0) !== (int) $s['hp']) {
		dotSaveState($db, $playerId, ['hp_last' => (int) $s['hp']]);
	}
	if ((int) ($s['latest_buff_type'] ?? 0) !== 0) {
		dotSaveState($db, $playerId, ['latest_buff_type' => 0]);
	}
}

/**
 * ★★★ HASAR + ÖLÜM — 2026-08-11.
 *
 * ⚠️ ÖNCEKİ HÂLİ ÖLÜMSÜZLÜK ÜRETİYORDU: her yerde `max(1, hp - x)` yazıyordu,
 * yani can 1'in altına HİÇ inemiyordu ve `DungeonStatus.Dead(101)` hiç yazılmıyordu.
 * Oyun-içi belirti: *"HP barı bir süre sonra hiç değişmiyor, herkes ölümsüz."*
 *
 * ⚠️ HASAR YÜZDESEL ve ODA DERİNLİĞİNE bağlı (araştırma §6.1) — sabit %5 değil:
 *   1-25 → %11.78-14.40 · 26-50 → %16.83-20.57
 *   51-75 → %14.57-23.25 · 76-100 → %17.31-25.71
 * "Kırık Zırh" laneti normal canavar hasarını %50 artırır; boss hasarına uygulanmaz.
 *
 * @param float|null $pct null ise oda bandından hesaplanır
 */
function dotApplyDamage(array &$s, ?float $pct = null, bool $fromMonster = false, bool $isBoss = false, float $multiplier = 1.0): void
{
	$maxHp = max(1, (int) ($s['hp_max'] ?? 1));
	if ($pct === null) {
		$room = max(1, (int) ($s['room'] ?? 1));
		$band = [[25, 11.78, 14.40], [50, 16.83, 20.57], [75, 14.57, 23.25], [PHP_INT_MAX, 17.31, 25.71]];
		[$lo, $hi] = [17.31, 25.71];
		foreach ($band as [$upTo, $l, $h]) { if ($room <= $upTo) { [$lo, $hi] = [$l, $h]; break; } }
		$pct = dotRandRangeState($s, (int) round($lo * 100), (int) round($hi * 100)) / 10000;
	}
	if ($fromMonster && !$isBoss) {
		$brokenArmor = dotGetBuffPower($s, 101);
		$gemReduction = dotGemEffectValue($s, DOT_GEM_EFFECT_MONSTER_DAMAGE, false);
		$gemIncrease = dotGemEffectValue($s, DOT_GEM_EFFECT_MONSTER_DAMAGE, true);
		$pct *= max(0.05, 1 + ($brokenArmor / 100) - ($gemReduction / 100) + ($gemIncrease / 100));
	}
	$pct *= max(0.0, $multiplier);
	$s['hp_last'] = (int) $s['hp'];
	$s['hp'] = (int) $s['hp'] - (int) round($maxHp * $pct);
	if ($s['hp'] <= 0) {
		// ÖLÜM: oda/anahtar/altın/kader taşları KORUNUR, yalnız lütuf ve lanetler silinir
		// (araştırma §3.2). Diriltme `IADungeonGetLife` ile.
		$s['hp'] = 0;
		$s['status'] = DOT_STATUS_DEAD;
		$s['buffs'] = '[]';
		$s['debuffs'] = '[]';
		// ★ D-183: koşular arası CAN HAVUZU sıfırlanır. Client bunu bir SAYI olarak
		// değil, ZAMAN DAMGASI olarak okuyor (bkz. dotLifeStamp) — o yüzden "şimdi"
		// yazmak "can = %0, 24 saatte dolacak" demektir.
		$s['hp_regen_stamp'] = (int) ($GLOBALS['CURRTIME'] ?? time());
	}
}

/** Can yenileme — tavanı aşmaz. */
function dotApplyHeal(array &$s, float $pct): void
{
	$maxHp = max(1, (int) ($s['hp_max'] ?? 1));
	$s['hp_last'] = (int) $s['hp'];
	$s['hp'] = min($maxHp, (int) $s['hp'] + (int) round($maxHp * $pct));
}

/** Kaynak odulu gercek oyuncu depolarina yazar ve gorunen sayaclari tazeler. */
function dotGrantPlayerResources(PDO $db, $acc, array $reward, array &$ret = []): array
{
	$playerId = (int) ($acc->data['ID'] ?? 0);
	$allowed = ['wood', 'stone', 'souls', 'metal', 'arcane', 'hourglass', 'luckycoin', 'mush'];
	$clean = [];
	foreach ($allowed as $key) {
		$value = max(0, (int) ($reward[$key] ?? 0));
		if ($value > 0) $clean[$key] = $value;
	}
	if ($playerId <= 0 || !$clean) return ['ok' => $playerId > 0, 'error' => '', 'given' => []];
	$result = sf_reward_grant($db, $playerId, $clean);
	if (empty($result['ok'])) return $result;

	$db->prepare('UPDATE players SET renew = 1 WHERE ID = :id')->execute([':id' => $playerId]);
	if (is_object($acc) && isset($acc->data) && is_array($acc->data)) {
		$st = $db->prepare('SELECT mush, silver, hourglass, luckycoin, blacksmith FROM players WHERE ID = :id');
		$st->execute([':id' => $playerId]);
		$fresh = $st->fetch(PDO::FETCH_ASSOC);
		if (is_array($fresh)) foreach ($fresh as $key => $value) $acc->data[$key] = $value;
		$st = $db->prepare('SELECT wood, stone, safe_wood, safe_stone FROM fortress WHERE owner = :id');
		$st->execute([':id' => $playerId]);
		$fortress = $st->fetch(PDO::FETCH_ASSOC);
		if (is_array($fortress)) foreach ($fortress as $key => $value) $acc->data[$key] = $value;
		if (method_exists($acc, 'getPlayerSave')) $ret[] = 'ownplayersave.playerSave:' . $acc->getPlayerSave();
	}
	return $result;
}

/**
 * Özel odanın etkisini uygular. Değerler araştırma dosyasından
 * (`Shakes and Fidget_ Legendary Dungeon Analizi.md` §7), uydurulmadı.
 *
 * ⚠️ Ödül HER ZAMAN verilmeli: client etkileşimi gönderip durumun ilerlemesini
 * bekliyor. Karşılıksız bırakmak odayı çıkmaza sokuyor (çarkıfelek vakası).
 */
function dotResolveSpecialRoom(array &$s, int $step, $acc = null): array
{
	$external = [];
	$maxHp = max(1, (int) ($s['hp_max'] ?? 1));
	$heal = static function (array &$s, float $pct) use ($maxHp) {
		$s['hp_last'] = (int) $s['hp'];
		$s['hp'] = min($maxHp, (int) $s['hp'] + (int) round($maxHp * $pct));
	};
	$hurt = static function (array &$s, float $pct): void { dotApplyDamage($s, $pct); };
	$gold = static function (array &$s, int $weight) use ($acc) {
		$amount = dotScaleGoldReward($s, $acc, $weight);
		$s['run_gold'] = (int) ($s['run_gold'] ?? 0) + $amount;
		$s['total_gold'] = (int) ($s['total_gold'] ?? 0) + $amount;
	};
	$keys = static function (array &$s, int $n) {
		$s['dkeys'] = (int) ($s['dkeys'] ?? 0) + $n;
		$s['run_keys'] = (int) ($s['run_keys'] ?? 0) + $n;
	};
	$floor = max(1, (int) ($s['floor'] ?? 1));
	$mult = ((int) ($s['is_ultimate'] ?? 0) === 1) ? 3 : 1;   // Ultimate 3× KAYNAK (lütuf/anahtar muaf)

	switch ($step) {
		case 301: $heal($s, 0.25); break;                       // Hayat Pınarı
		case 305: $heal($s, 0.25); dotAddRandomBlessing($s); break;
		case 304: $hurt($s, 0.10); break;                       // Lav zemin — sabit %10
		case 302: $hurt($s, 0.05); break;                       // Delik
		case 317: {
			$roll = dotRandRangeState($s, 1, 100);
			if ($roll <= 65) $keys($s, dotRandRange($s['seed'], 1, 5));
			else dotAddBuff($s, 102, 5, 5);
			break;
		}
		case 316: {                                             // Çarkıfelek
			$slice = dotRandRange($s['seed'], 1, 6);
			if ($slice <= 2) $gold($s, dotRandRange($s['seed'], 500, 4000));
			elseif ($slice <= 4) dotAddRandomBlessing($s);
			elseif ($slice === 5) $s['dkeys'] = max(0, (int) ($s['dkeys'] ?? 0) - 1);
			else dotAddRandomCurse($s);
			break;
		}
		case 307: {
			if (dotRandChance($s, 55)) dotAddRandomBlessing($s);
			else { $item = dotGenerateRewardItem($acc, false, true); if ($item) dotQueueLootItems($s, [$item]); }
			break;
		}
		case 309: {
			$item = dotGenerateRewardItem($acc, false, true);
			if ($item) dotQueueLootItems($s, [$item]);
			break;
		}
		case 311: {
			$item = dotGenerateRewardItem($acc, false, true);
			if ($item) dotQueueLootItems($s, [$item]);
			break;
		}
		case 312: $gold($s, dotRandRange($s['seed'], 300, 2500)); break; // Mezar
		case 324: dotAddRandomBlessing($s); $hurt($s, 0.10); break;
		case 326: {
			$item = dotGenerateRewardItem($acc, false, dotRandChance($s, 60));
			if ($item) dotQueueLootItems($s, [$item]);
			break;
		}
		case 303: $external['stone'] = dotRandRange($s['seed'], 200, 1500) * $floor * $mult; break;
		case 314: $external['wood'] = dotRandRange($s['seed'], 200, 1500) * $floor * $mult; break;
		case 321: $external['souls'] = dotRandRange($s['seed'], 100, 800) * $floor * $mult; break;
		case 322: $external['arcane'] = dotRandRange($s['seed'], 10, 80) * $floor * $mult; break;
		default: break;                                         // etkisiz ama oda KAPANIR
	}
	return $external;
}

/**
 * Resolve a special room and expose its primary reward through ADungeonRoom.Loot.
 * ResourceRoom rewards (wood/stone/souls/arcane) keep their original step because
 * that specialised client screen animates playerSave deltas via ShowResourceLoot.
 */
function dotResolveAndQueueSpecialRoom(array &$s, int $step, $acc = null): array
{
	$goldBefore = (int) ($s['run_gold'] ?? 0);
	$external = dotResolveSpecialRoom($s, $step, $acc);
	// ResourceRoom has a measured two-request protocol. SpecialUse computes and
	// persists the exact reward; ItemCollect grants it in the same response that
	// starts the client's ShowLoot animation.
	if ($external && dotIsResourceRoomStep($step)) {
		if (dotQueueResourceCollect($s, $step, $external)) return [];
	}
	$effects = [];
	$goldDelta = max(0, (int) ($s['run_gold'] ?? 0) - $goldBefore);
	if ($goldDelta > 0) $effects[] = [DOT_STEP_LOOT_GOLD, $goldDelta];

	$itemQueued = (int) ($s['status'] ?? DOT_STATUS_NONE) === DOT_STATUS_STEP1
		&& (int) ($s['step_type'] ?? DOT_STEP_NONE) === DOT_STEP_LOOT_ITEM;
	// HealthRoom (301/305) owns its health and LatestBuffType animation. Client
	// U3CSpecialGetHealth...MoveNext calls ShowReceivedBuff itself and then leaves
	// the room; inserting a second ReceiveBuff(902) step delays that exit behind an
	// extra Proceed and can leave the narrator/tea room stuck at its doorway.
	$clientOwnsBuffAnimation = in_array($step, [301, 305], true);
	if (!$clientOwnsBuffAnimation && !$itemQueued && !$effects
		&& (int) ($s['latest_buff_type'] ?? 0) !== 0) {
		$effects[] = [DOT_STEP_RECEIVE_BUFF, (int) $s['latest_buff_type']];
	}
	$effectQueued = dotQueueRewardEffects($s, $effects, DOT_STATUS_ROOM_DONE);
	if (!$itemQueued && !$effectQueued && (int) ($s['hp'] ?? 0) > 0) {
		$s['status'] = DOT_STATUS_ROOM_DONE;
	}
	return $external;
}

/** Durum tabanlı deterministik şans (seed + oda → tekrar üretilebilir). */
function dotRandChance(array $s, int $percent): bool
{
	$st = ((int) ($s['seed'] ?? 1)) ^ (((int) ($s['room'] ?? 0)) * 2654435761);
	$st = max(1, $st & 0x7FFFFFFF);
	return dotRandRange($st, 1, 100) <= $percent;
}

function dotRandRangeState(array $s, int $min, int $max): int
{
	$st = ((int) ($s['seed'] ?? 1)) ^ (((int) ($s['room'] ?? 0)) * 40503);
	$st = max(1, $st & 0x7FFFFFFF);
	return dotRandRange($st, $min, $max);
}

/** DoT act'i mi? (req.php dispatcher'ından çağrılır) */
function isDotAction(string $actLower): bool
{
	return str_starts_with($actLower, 'iadungeon');
}
