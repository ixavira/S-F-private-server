<?php
function getFirstPmIdFromMessageList(array $messages): int
{
	foreach ($messages as $m) {
		if (isset($m['ID']) && (int) $m['ID'] > 0)
			return (int) $m['ID'];
	}
	return 0;
}
// Settings file
// Tek-PLAY mimarisinde sayfa roadpvp.online'da kalirken Unity protokolu secilen
// dunyanin sN.roadpvp.online/req.php ucuna gider. settings.php bu isaretle
// yalniz oyun protokolu icin dar CORS politikasini PDO kurulmadan once uygular.
if (!defined('SF_GAME_PROTOCOL_REQUEST')) {
	define('SF_GAME_PROTOCOL_REQUEST', true);
}
/* Ana PLAY same-origin dunya gecidi.
 *
 * `roadpvp.online` sayfasi client'in sN URL'ini `/req.php?sf_world=N` adresine
 * tasir. Burada yalniz tam taban host ve yalniz pozitif tam sayi kabul edilir;
 * settings.php numarayi `$sfServerPasswords` kapali listesine karsi tekrar
 * dogrular. sN hostlarinda bu parametre dikkate alinmaz (host daima ustundur). */
$__gatewayHost = strtolower((string) preg_replace('/:\d+$/', '', trim((string) ($_SERVER['HTTP_HOST'] ?? ''))));
$__gatewayWorld = (string) ($_GET['sf_world'] ?? '');
if ($__gatewayHost === 'roadpvp.online' && preg_match('/^[1-9]\d*$/D', $__gatewayWorld)) {
	define('SF_WORLD_NO', (int) $__gatewayWorld);
	define('SF_GAME_ROOT_GATEWAY', true);
}
include 'settings.php';
// System from here
$errlvl = $sandbox ? E_ALL ^ E_DEPRECATED : 0;
error_reporting($errlvl);
// Diagnostic file logger (writes to log/error.log; display_errors stays OFF). See sf/error_logging.php
include 'sf/error_logging.php';
// Reconstructed request-tracing / game-event logging subsystem (see sf/trace.php)
include 'sf/trace.php';
// Maintenance
if (isset($serverMaintenance) && $serverMaintenance == true)
	exit('&Error:server not available');
// Functions
include 'sf/misc.php';
include 'sf/chat.php';
include 'sf/album.php';
// Legendary koleksiyonu + legendary gem eğrisi + `legendaries.r:` paketi.
// ⚠️ album.php'DEN SONRA gelmeli: Album::addItem legendary'yi buraya devrediyor.
require_once __DIR__ . '/sf/legendary.php';
include 'sf/entity.php';
include 'sf/fortress.php';
include 'sf/player.php';
include 'sf/achievments.php';
include 'sf/account.php';
include 'sf/item.php';
include 'sf/simulate.php';
include 'sf/guild.php';
require_once __DIR__ . '/sf/anticheat.php'; // central request ledger and enforcement
include 'sf/discord.php';   // webhook bildirimleri (liste md.20) — URL bossa no-op
require_once __DIR__ . '/sf/economy_integrity.php';
require_once __DIR__ . '/sf/economy_integrity_bootstrap.php';
sf_ei_register_web_bootstrap($db);
include 'sf/pets.php';
include 'sf/blacksmith.php';
include 'sf/underworld.php';
include 'sf/ArenaHelper.php';
// Olay zamanlama çekirdeği: parseHellevatorTimestamp, sfSettingGet/Set, Hellevator döngüsü.
// ⚠️ require_once ŞART: sf/dot.php ve menu/ de bu dosyaya bağımlı. Düz include ile
// çift yükleme "Cannot redeclare" fatal'i verir. _once ile include SIRASI önemsizleşir.
require_once __DIR__ . '/sf/eventcore.php';
include 'sf/dot.php'; // Legendary Dungeon (client adı "DoT"/IADungeon) — Faz 5
if (file_exists(__DIR__ . '/sf/shoplocal.php')) include 'sf/shoplocal.php'; // itemshop — Faz 3'te geri yüklenecek/yeniden inşa edilecek
include 'sf/payment.php'; // itemshop gerçek-para ödemesi: Bitcoin motoru (sf/bitcoin.php; bkz DECISIONS K-03/D-16)
if (file_exists(__DIR__ . '/meilenstein.php')) include 'meilenstein.php';


function sf_decode_legacy_achi_meta_slot($raw): array
{
	if (!is_string($raw) || strpos($raw, 'm:') !== 0)
		return [];
	$payload = substr($raw, 2);
	if ($payload === '')
		return [];
	$payload = strtr($payload, '-_', '+/');
	$padLen = strlen($payload) % 4;
	if ($padLen !== 0) {
		$payload = str_pad($payload, strlen($payload) + (4 - $padLen), '=', STR_PAD_RIGHT);
	}
	$json = base64_decode($payload, true);
	if ($json === false)
		return [];
	$meta = json_decode($json, true);
	return is_array($meta) ? $meta : [];
}

function sf_decode_achi_meta_json($raw): array
{
	if (!is_string($raw) || trim($raw) === '')
		return [];
	$meta = json_decode($raw, true);
	return is_array($meta) ? $meta : [];
}

function sf_encode_achi_meta_json(array $meta): string
{
	$json = json_encode($meta, JSON_UNESCAPED_SLASHES);
	return is_string($json) ? $json : '';
}

function sf_normalize_unsigned_int_string($value): string
{
	return Misc::normalizeUnsignedIntString($value);
}

function sf_clamp_unsigned_int_string_to_int($value, int $cap): int
{
	return Misc::clampUnsignedIntStringToInt($value, $cap);
}

function sf_add_big_int_strings($left, $right): string
{
	return Misc::addBigIntStrings($left, $right);
}

function sf_get_arena_rune_for_math($value): int
{
	return Misc::getArenaRuneForMath($value);
}

function sf_tower_debug_log(string $event, array $context = []): void
{
	if (function_exists('sf_log_game_event')) {
		sf_log_game_event('tower_debug.' . $event, $context);
		return;
	}

	$line = date('Y-m-d H:i:s') . ' TOWER_DEBUG: ' . $event;
	if (!empty($context)) {
		$json = json_encode($context, JSON_UNESCAPED_SLASHES);
		if ($json !== false) {
			$line .= ' ' . $json;
		}
	}
	/* tower_debug.log yazimi kaldirildi (SECURITY P1); loglama sf_log_game_event uzerinden */
}

/**
 * Kule refakatcilerini (copycats) GEREKTIGINDE olusturur.
 *
 * ESKI HAL: 3 copycat satiri KAYIT ANINDA INSERT ediliyordu (bkz. `accountcreate`).
 * Sonucu: oyuncu daha kuleyi acmadan DB'de refakatcisi oluyordu. Bu,
 *  - `Account::hasAlterEgoUnlocked()` icindeki eski-veri kurtarma dalini
 *    tetikleyebiliyor (copycat ekipmani = alter ego acik sayiliyor),
 *  - `playertowerbuylevel` gibi act'lerin kulesi olmayan oyuncuda da
 *    calisabilmesine kapi araliyordu.
 *
 * YENI HAL: satirlar yalnizca kule EN AZ "acilma animasyonu bekliyor" (-2)
 * durumuna geldiginde yaziliyor. `tower === -1` (kilitli) iken hicbir sey yapilmaz.
 * Idempotent: satir varsa dokunmaz, bu yuzden her istekte guvenle cagrilabilir.
 */
function sf_ensure_copycats(PDO $db, int $playerId, int $towerState): bool
{
	if ($playerId <= 0 || $towerState === -1) {
		return false;
	}

	$cnt = $db->prepare("SELECT COUNT(*) FROM copycats WHERE owner = :pid");
	$cnt->execute([':pid' => $playerId]);
	if ((int) $cnt->fetchColumn() > 0) {
		return false;
	}

	/* Baslangic degerleri kayit akisindaki ESKI INSERT'lerle birebir ayni. */
	$seed = [
		[1, 1046, 358, 531, 1065],
		[2, 358, 531, 1046, 799],
		[3, 358, 1046, 531, 799],
	];
	$ins = $db->prepare("INSERT INTO copycats(owner, class, str, dex, intel, wit) VALUES(:pid, :class, :str, :dex, :intel, :wit)");
	foreach ($seed as $row) {
		$ins->execute([
			':pid' => $playerId,
			':class' => $row[0],
			':str' => $row[1],
			':dex' => $row[2],
			':intel' => $row[3],
			':wit' => $row[4],
		]);
	}

	sf_tower_debug_log('copycats_created_on_unlock', [
		'player_id' => $playerId,
		'tower' => $towerState,
	]);

	return true;
}

function ensureSystemSchema(PDO $db): void
{
	static $alreadyCheckedThisRequest = false;
	if ($alreadyCheckedThisRequest)
		return;
	$alreadyCheckedThisRequest = true;

	// Döngü dönümü kontrolü: saatlik şema önbelleğinden ÖNCE, her istekte bir kez çalışmalı.
	syncHellevatorCycleReset($db, (int) ($GLOBALS['CURRTIME'] ?? time()));
	// ★ ÖDÜL FAZI BİTİŞ TEMİZLİĞİ (D-73): puanlar ödül fazı boyunca durur, cooldown'a
	//   geçilince sıfırlanır. Döngü dönümünü BEKLEMEZ (o 40 gün sonra geliyordu).
	syncHellevatorClaimPhaseEnd($db, (int) ($GLOBALS['CURRTIME'] ?? time()));

	/* ⚠️ Dosya adindaki surum, yeni bir kolon/tip degisikligi eklendiginde BILEREK
	   artirilir: eski marker (v2) yerinde kalir, yenisi yoktur, boylece sema
	   kontrolu YUKLEMEDEN HEMEN SONRA bir kez calisir. Aksi halde "saatte bir"
	   kuralı yuzunden migrasyon 1 saate kadar gecikirdi.
	   v3 = players.mush / players.luckycoin → BIGINT (2026-08-09).
	   v4 = players.hellevator_delevel_day / _notice (gunluk 20 kat geri alma, 2026-08-15).
	   v5 = seviye tavani onarimi (kolon degil VERI duzeltmesi, 2026-08-16):
	        `addExp()` tavani kontrol etmedigi icin canlida 1000'i asan hesaplar
	        olusmustu. Sinir artik zorlaniyor; ASMIS olanlari bu marker bir kez
	        toplu olarak tavana cekiyor. Aktif oyuncular zaten girise girer girmez
	        `sf_enforce_level_cap()` ile duzeliyor — bu tarama HIC girmeyenler icin. */
	$cacheFile = 'tmp/schema_check_v5.txt';
	$now = time();
	if (file_exists($cacheFile)) {
		$lastCheck = (int) file_get_contents($cacheFile);
		if ($now - $lastCheck < 3600) { // Check once per hour
			return;
		}
	}

	try {
		/* ★ SEVIYE TAVANI TOPLU ONARIMI (v5). Kolon degil VERI duzeltmesi.
		   Saatte bir calisir ve tavan altindaki sunucuda 0 satir gunceller —
		   yani pratikte bedava. Aktif oyuncu zaten giriste onariliyor; bu tarama
		   uzun suredir girmeyen hesaplari (siralamalarda gorunuyorlar) kapsiyor. */
		if (function_exists('sf_enforce_level_cap_all')) {
			$__fixedLvl = sf_enforce_level_cap_all($db);
			if ($__fixedLvl > 0) {
				/* ⚠️ `error_log` bilerek: proje geneli bir `sf_log()` yok, ve bu
				   satirin GORULMESI onemli — sessizce oyuncu seviyesi dusurmek
				   kabul edilemez. Normalde 0 satir dokunulur, yani log da olusmaz. */
				error_log('[seviye-tavani] ' . $__fixedLvl . ' hesap '
					. (int) ($GLOBALS['levelLimit'] ?? 0) . ' seviyesine cekildi');
			}
		}

		// Players Schema
		$cols = [];
		$q = $db->query("SHOW COLUMNS FROM players");
		while ($row = $q->fetch(PDO::FETCH_ASSOC)) {
			$cols[$row['Field']] = $row;
		}

		if (!isset($cols['achi_meta']))
			$db->exec("ALTER TABLE players ADD COLUMN achi_meta MEDIUMTEXT NULL");
		if (!isset($cols['holyGrail']))
			$db->exec("ALTER TABLE players ADD COLUMN holyGrail INT NOT NULL DEFAULT 0");
		if (!isset($cols['fortresswon']))
			$db->exec("ALTER TABLE players ADD COLUMN fortresswon INT NOT NULL DEFAULT 0");
		// Kale saldırısı rakip-doldurma botu (arena botunun kale karşılığı).
		// Geçici oyuncular; sahibine bağlı, saldırı çözülünce temizlenir.
		if (!isset($cols['fortress_bot_owner'])) {
			$db->exec("ALTER TABLE players ADD COLUMN fortress_bot_owner INT NULL");
			$db->exec("ALTER TABLE players ADD INDEX idx_fortress_bot_owner (fortress_bot_owner)");
		}
		if (!isset($cols['fortress_bot_created']))
			$db->exec("ALTER TABLE players ADD COLUMN fortress_bot_created INT NULL");
		// Web shop'tan SATIN ALINMIŞ tuvalet anahtarı → `playertoilettopenwithkey`
		// içindeki seviye kapısı YALNIZCA bu oyuncu için atlanır. Anahtar kullanılınca sıfırlanır.
		if (!isset($cols['toilet_key_bought']))
			$db->exec("ALTER TABLE players ADD COLUMN toilet_key_bought INT NOT NULL DEFAULT 0");
		if (!isset($cols['uw_claim_quest']))
			$db->exec("ALTER TABLE players ADD COLUMN uw_claim_quest INT NOT NULL DEFAULT 0");
		// ★ N4e — KAYIT IP'si (DEGISMEZ). `players.ip` bu is icin KULLANILAMAZ:
		//   giris akisi (`accountlogin`) her seferinde `ip`'yi UZERINE YAZIYOR ve
		//   oradaki `Misc::getClientIp()` ozel/yerel araliklari eledigi icin
		//   yerel/vekil arkasi girislerde `ip`'yi BOSALTIYOR. Yani `ip` = "son giris",
		//   kayit sayimi icin guvenilmez. `reg_ip` yalnizca kayitta yazilir.
		if (!isset($cols['reg_ip'])) {
			$db->exec("ALTER TABLE players ADD COLUMN reg_ip VARCHAR(45) NULL");
			$db->exec("ALTER TABLE players ADD INDEX idx_reg_ip (reg_ip)");
		}

		if (isset($cols['arena_rune']) && strpos(strtolower((string) $cols['arena_rune']['Type']), 'varchar') === false) {
			$db->exec("ALTER TABLE players MODIFY COLUMN arena_rune VARCHAR(255) NULL DEFAULT '0'");
		}

		/* ★ MANTAR TAVANI (2026-08-09) — `players.mush` INT idi.
		   Isaretli INT tavani 2.147.483.647. Bu sunucuda mantar ucuz ve milyarlarca
		   satin alinabiliyor; tavani asan her UPDATE MySQL strict mode'da HATA verip
		   islemi geri aliyor (oyuncu parasini oduyor, mantari alamiyor), strict
		   kapaliysa da degeri sessizce tavana kirpiyor.
		   `silver`, `honor`, `hourglass`, `fortress.wood/stone`, `underworld.soul`
		   ZATEN BIGINT — `mush` ve `luckycoin` geride kalmisti.
		   Kolon tipi degistigi icin veri KAYBOLMAZ, sadece aralik genisler. */
		foreach (['mush', 'luckycoin'] as $__bigCol) {
			if (isset($cols[$__bigCol]) && strpos(strtolower((string) $cols[$__bigCol]['Type']), 'bigint') === false) {
				$db->exec("ALTER TABLE players MODIFY COLUMN {$__bigCol} BIGINT NOT NULL DEFAULT 0");
			}
		}

		$reqHellevator = [
			"hellevator_points" => "hellevator_points BIGINT NOT NULL DEFAULT 0",
			"hellevator_points_today" => "hellevator_points_today BIGINT NOT NULL DEFAULT 0",
			"hellevator_points_day" => "hellevator_points_day INT NOT NULL DEFAULT 0",
			"hellevator_daily_claim_day" => "hellevator_daily_claim_day INT NOT NULL DEFAULT 0",
			"hellevator_best" => "hellevator_best INT NOT NULL DEFAULT 1",
			"hellevator_last_fight" => "hellevator_last_fight INT NOT NULL DEFAULT 0",
			"hellevator_tickets" => "hellevator_tickets INT NOT NULL DEFAULT 10",
			"hellevator_ticket_time" => "hellevator_ticket_time INT NOT NULL DEFAULT 0",
			"hellevator_save" => "hellevator_save TEXT NULL",
			"hellevator_reward_frame_end" => "hellevator_reward_frame_end BIGINT NOT NULL DEFAULT 0",
			// ★★★ KATILIM BAYRAGI (2026-07-28) — "GIRIS EKRANLARI HIC GELMIYOR" bugunun coumu.
			//   Client'ta `GuildTournament.Joined = (Level > 0)` (wasm `GuildTournament_get_Joined`
			//   funcIdx 100304: `i64.load offset=80; i64.const 0; i64.gt_s`) ve Level = gtsave[3].
			//   Biz gtsave[3]'e HER ZAMAN >= 1 gonderiyorduk (kat = hellevator+1) => oyuncu daha
			//   ilk girisinde "zaten katilmis" sayiliyordu ve sehirdeki hatirlatma + portal intro
			//   ekranlari MANTIKSAL OLARAK ERISILEMEZDI. Ayrintili kanit: D-115.
			//   0 = katilmadi (Level 0 gider, ekranlar cikar) · 1 = katildi.
			//   Doner degeri olan bir kolon: her yeni event donusunde 0'a cekilir.
			"hellevator_joined" => "hellevator_joined TINYINT NOT NULL DEFAULT 0",
			// ★ ARENA gunluk bedava XP dovusu sayaci (Faz 10 · N4a, 2026-07-26).
			//   `_day` = Ymd; gun degisince sayac sifirlanir (Hellevator'daki ayni desen).
			"arena_xp_fights_today" => "arena_xp_fights_today INT NOT NULL DEFAULT 0",
			"arena_xp_fights_day" => "arena_xp_fights_day INT NOT NULL DEFAULT 0",
			// ★★ ARKADAŞIN BULGUSU (2026-07-21, req.php portu — bizde de aynı açık vardı):
			//    Bu dört kolon KULLANILIYOR ama HİÇBİR YERDE OLUŞTURULMUYORDU
			//    (`clearHellevatorProgress()` / `syncHellevatorCycleReset()` UPDATE'lerinde geçiyor).
			//    Kolon yoksa o UPDATE patlıyor, `catch` yutuyor ve **event SESSİZCE hiç sıfırlanmıyor**.
			//    Bizim veritabanımızda elle eklendikleri için fark edilmemişti; TEMİZ kurulumda
			//    (ör. arkadaşın sunucusu) döngü hiç çalışmaz. Arkadaşın teşhisi birebir doğru.
			"hellevator_chests_yesterday" => "hellevator_chests_yesterday INT NOT NULL DEFAULT 0",
			"hellevator_chests_collected" => "hellevator_chests_collected INT NOT NULL DEFAULT 0",
			"hellevator_chests_day" => "hellevator_chests_day INT NOT NULL DEFAULT 0",
			"hellevator_daily_claim_count" => "hellevator_daily_claim_count INT NOT NULL DEFAULT 0",
			// ★ KAPANIŞTA ALINMAMIŞ SANDIK ANLIK GÖRÜNTÜSÜ (kullanıcı kararı: "a seçeneği").
			//   Event kapanınca clearHellevatorProgress() puanları sıfırlıyor; sandık havuzu
			//   PUANDAN türediği için sonrasında claim edilecek hiçbir şey kalmıyordu
			//   (kullanıcı: "rewards boş ekran geldi"). Bu iki kolon kapanış ANINDA alınmamış
			//   sandık ARALIĞINI [from, to) saklar → kapanıştan sonra tek seferde ödenebilir.
			//   Aralık (sayı değil) saklanıyor çünkü ödül TÜRÜ indeksin %3'üne bağlı.
			"hellevator_pending_from" => "hellevator_pending_from INT NOT NULL DEFAULT 0",
			"hellevator_pending_to" => "hellevator_pending_to INT NOT NULL DEFAULT 0",
			// ★★★ GUNLUK 20 KAT GERI ALMA — "delevel" (2026-08-15).
			//   `_day`  = Ymd, o gunun geri almasi UYGULANDI isareti (diger `_day`
			//             kolonlariyla ayni desen). 0 = oyuncu bu mekanigi hic gormedi.
			//   `_notice` = BEKLEYEN "%1. kata cekildin" bildiriminin KAT degeri (1 tabanli).
			//             gtsave[30] (LevelStartToday) buradan beslenir; oyuncu o gunun
			//             ilk dovusunu yapinca 0'lanir. 0 = bekleyen bildirim yok.
			"hellevator_delevel_day" => "hellevator_delevel_day INT NOT NULL DEFAULT 0",
			"hellevator_delevel_notice" => "hellevator_delevel_notice INT NOT NULL DEFAULT 0"
		];
		foreach ($reqHellevator as $field => $ddl) {
			if (!isset($cols[$field]))
				$db->exec("ALTER TABLE players ADD COLUMN $ddl");
		}

		$reqGuildPetPl = [
			'grouppetbattlecount' => "grouppetbattlecount INT NOT NULL DEFAULT 0",
			'nextfreegrouppetbattledate' => "nextfreegrouppetbattledate INT NOT NULL DEFAULT 0",
			'grouppetbattletime' => "grouppetbattletime INT NOT NULL DEFAULT 0",
			'grouppetattribut' => "grouppetattribut INT NOT NULL DEFAULT 0",
			'dailyquesthydrabonus' => "dailyquesthydrabonus INT NOT NULL DEFAULT 0"
		];
		foreach ($reqGuildPetPl as $field => $ddl) {
			if (!isset($cols[$field]))
				$db->exec("ALTER TABLE players ADD COLUMN $ddl");
		}

		// Guilds Schema
		$gCols = [];
		foreach ($db->query("SHOW COLUMNS FROM guilds") as $row) {
			$gCols[$row['Field']] = true;
		}
		$reqGuildPet = [
			'grouppetid' => "grouppetid INT NOT NULL DEFAULT 0",
			'grouppetlevel' => "grouppetlevel INT NOT NULL DEFAULT 0",
			'grouppetbosslevel' => "grouppetbosslevel INT NOT NULL DEFAULT 1",
			'grouppetbosslife' => "grouppetbosslife BIGINT NOT NULL DEFAULT 0",
			'grouppetbosslifemax' => "grouppetbosslifemax BIGINT NOT NULL DEFAULT 0",
			'grouppetbossmax' => "grouppetbossmax INT NOT NULL DEFAULT 500",
			'grouppetbosslastbattle' => "grouppetbosslastbattle INT NOT NULL DEFAULT 0",
			'grouppetbosslastdefeatdate' => "grouppetbosslastdefeatdate INT NOT NULL DEFAULT 0"
		];
		foreach ($reqGuildPet as $field => $ddl) {
			if (!isset($gCols[$field]))
				$db->exec("ALTER TABLE guilds ADD COLUMN $ddl");
		}

		// Hellevator Event Tables
		$db->exec("CREATE TABLE IF NOT EXISTS hellevator_event_state (
			id TINYINT UNSIGNED NOT NULL PRIMARY KEY,
			event_start BIGINT NOT NULL DEFAULT 0,
			event_end BIGINT NOT NULL DEFAULT 0,
			closed TINYINT(1) NOT NULL DEFAULT 0,
			guild1 INT NOT NULL DEFAULT 0,
			guild2 INT NOT NULL DEFAULT 0,
			guild3 INT NOT NULL DEFAULT 0,
			closed_at BIGINT NOT NULL DEFAULT 0
		) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
		$db->exec("INSERT IGNORE INTO hellevator_event_state (id) VALUES (1)");
		$db->exec("CREATE TABLE IF NOT EXISTS hellevator_reward_claims (
			event_end BIGINT NOT NULL,
			player_id INT NOT NULL,
			place TINYINT NOT NULL DEFAULT 0,
			claimed_at BIGINT NOT NULL DEFAULT 0,
			PRIMARY KEY (event_end, player_id),
			KEY idx_player_event (player_id, event_end),
			KEY idx_event_place (event_end, place)
		) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

		file_put_contents($cacheFile, (string) $now);
	} catch (Throwable $e) {
		error_log("SYSTEM SCHEMA CHECK FAILED: " . $e->getMessage());
	}
}

function ensureAchievementMetaSchema(PDO $db): void
{
	ensureSystemSchema($db);
}

function ensureFortressSchema(PDO $db): void
{
	ensureSystemSchema($db);
}

function ensureUnderworldSchema(PDO $db): void
{
	ensureSystemSchema($db);
}

function sf_get_account_achi_meta(Account $acc): array
{
	$meta = sf_decode_achi_meta_json((string) ($acc->data['achi_meta'] ?? ''));
	if (!empty($meta))
		return $meta;
	if (!isset($acc->achievments) || !is_object($acc->achievments) || !isset($acc->achievments->data) || !is_array($acc->achievments->data)) {
		return [];
	}
	return sf_decode_legacy_achi_meta_slot((string) ($acc->achievments->data[207] ?? ''));
}

function sf_set_account_achi_meta(Account $acc, array $meta): void
{
	if (!isset($acc->achievments) || !is_object($acc->achievments) || !isset($acc->achievments->data) || !is_array($acc->achievments->data)) {
		return;
	}
	if (count($acc->achievments->data) < 208) {
		$acc->achievments->generate();
	}
	if (isset($acc->achievments->data[207]) && is_string($acc->achievments->data[207]) && strpos($acc->achievments->data[207], 'm:') === 0) {
		$acc->achievments->data[207] = 0;
	}
	$acc->data['achi_meta'] = sf_encode_achi_meta_json($meta);
}

function sf_save_account_achi_data(Account $acc): void
{
	if (!isset($acc->achievments) || !is_object($acc->achievments) || !isset($acc->achievments->data) || !is_array($acc->achievments->data)) {
		return;
	}
	if (isset($acc->achievments->data[207]) && is_string($acc->achievments->data[207]) && strpos($acc->achievments->data[207], 'm:') === 0) {
		$acc->achievments->data[207] = 0;
	}
	$newData = implode('/', $acc->achievments->data);
	$achiMeta = (string) ($acc->data['achi_meta'] ?? '');
	try {
		$stmt = $GLOBALS['db']->prepare("UPDATE players SET achiData = ?, achi_meta = ? WHERE ID = ?");
		$stmt->execute([$newData, $achiMeta, (int) $acc->data['ID']]);
	} catch (Throwable $e) {
		$stmt = $GLOBALS['db']->prepare("UPDATE players SET achiData = ? WHERE ID = ?");
		$stmt->execute([$newData, (int) $acc->data['ID']]);
	}
}

function hellvator($lv, $playerLvl = 1)
{
	$maxLevels = getHellevatorMaxLevels();
	$progress = max(0, min($maxLevels - 1, (int) $lv));
	$floor = $progress + 1;
	$monster = Monster::getHellevatorMonster($progress, (int) $playerLvl);

	$monsterId = 6000;
	$monsterLvl = max(1, $floor);
	$monsterClass = (($floor - 1) % 3) + 1;
	if ($monster instanceof Monster) {
		$monsterId = max(6000, abs((int) ($monster->ID2 ?? $monster->ID)));
		// Client shows this value in the card label: "(Stufe %2)".
		// Keep it tied to floor progression, not character level.
		$monsterLvl = max(1, $floor);
		$monsterClass = max(1, (int) $monster->class);
	}

	$tokenReward = getHellevatorPointGain($progress);
	/* ★★ 2026-08-09 — KAT ODUL TABLOSU (sf/hellevator_rewards.php).
	   ESKI HAL: tek bir uydurma formul —
	       $sideReward = floor(($floor + 1) / 4);          // ve DAIMA tip 8 (Arcane)
	       $goldReward = $floor * 26 + $playerLvl * 2.5;
	   Iki hatasi vardi:
	     1. Yan odul her katta **Arcane** gonderiyordu; gercek tabloda o yuvada
	        **6 = ODUN** ve **7 = TAS** var (33 katta, hep birlikte, 3:1 oraninda).
	        "Hellevator odun/tas odulleri bozuk" bildirimi buydu.
	     2. Altin cok dusuktu: formul kat 500'de ~13.500 verirken gercek deger
	        **300.000.000**.
	   Tablo arkadasin req.php'sindeki 500 satirlik switch'ten BIREBIR cikarildi. */
	$goldReward = max(50, (int) round(($floor * 26) + (max(1, (int) $playerLvl) * 2.5)));
	// Keep Hellevator coins always present in the reward payload.
	// Stone reward (type 9) was removed by request.
	// ÖDÜL ÜÇLÜLERİ: tip/amountType/miktar. Tipler `GuildTournamentRewardType` (yarılanmış):
	//   1=RankingPoints(Hell Token) · 2=Tickets · 3=Mushrooms · 4=Gold · 5=LuckyCoins · 8=Arcane · 9=Metal
	// ★★ 2026-07-26 DÜZELTME (PandoraSF logu): Hell Token tipi **1**, biz **0 (Void)** gönderiyorduk.
	//    Log örnekleri: `gtreward:1/1/5/4/0/1815/5/0/30` (5 jeton + 1815 altın + 30 lucky coin),
	//    `gtmonsterreward:1/1/2/2/0/1/4/0/810`. ⇒ ilk üçlü daima jeton ve tipi 1.
	//
	// ★★★ 2026-07-28 — ORTA ALAN (alt tip) DÜZELTİLDİ. Kullanıcı bildirimi:
	//     *"Gold amount wrong calculation (FROM ATTACKS), Hellevator coins count is wrong."*
	//     Aynı iki referans logu üçlülere ayrılınca alt tip kuralı NET:
	//         [1,1,jeton]   [2,0,bilet]   [4,0,altın]   [5,0,luckycoin]
	//     ⇒ Alt tip **yalnız Hell Token üçlüsünde 1**; TÜM kaynak tiplerinde **0**.
	//     Biz altını `4/1/…`, arcane'i `8/1/…` diye gönderiyorduk. Client orta alanı
	//     miktar TÜRÜ olarak okuyor (mutlak / ölçekli); 1 verilince gösterilen altın
	//     hesaplanan altınla tutmuyordu — bildirilen belirti tam olarak buydu.
	/* Uclu dizisi: [tip, altTip, miktar].
	   ⚠️ ALT TIP yalniz Hell Token uclusunde 1, TUM kaynak tiplerinde 0.
	      Kanit: gercek PandoraSF logu  `gtreward:1/1/5 / 4/0/1815 / 5/0/30`.
	      Arkadasin tablosu her yerde `1` yaziyordu — miktarlari aldik ama alt tipi
	      DEGISTIRMEDIK, cunku bu kural 2026-07-28'de oyun-ici dogrulanmisti. */
	static $__hellRewardTable = null;
	if ($__hellRewardTable === null) {
		$__f = __DIR__ . '/sf/hellevator_rewards.php';
		$__hellRewardTable = is_file($__f) ? (array) require $__f : [];
	}

	$reward = "1/1/" . $tokenReward;
	if (isset($__hellRewardTable[$floor]) && is_array($__hellRewardTable[$floor])) {
		foreach ($__hellRewardTable[$floor] as $__pair) {
			$__type = (int) ($__pair[0] ?? 0);
			$__amt = (int) ($__pair[1] ?? 0);
			if ($__type > 0 && $__amt > 0) {
				$reward .= "/" . $__type . "/0/" . $__amt;
			}
		}
	} else {
		/* Tabloda olmayan kat (normalde olmaz — tablo 1..500 tam). Guvenli yedek:
		   yalniz altin. Tablo dosyasi yuklenmemis olsa bile odul BOS kalmaz. */
		$reward .= "/4/0/" . $goldReward;
	}
	return [$monsterId, $monsterLvl, $monsterClass, $reward];
}

function ensureHellevatorSchema(PDO $db): void
{
	ensureSystemSchema($db);

	// Normalize obviously invalid values only if we actually did a check recently
	// or just run it anyway, it's relatively cheap compared to SHOW COLUMNS
	static $normalized = false;
	if ($normalized)
		return;
	$normalized = true;

	[$maxTickets] = getHellevatorTicketConfig();
	$maxTickets = max(1, (int) $maxTickets);
	$maxLevels = getHellevatorMaxLevels();
	/* ⚠️ `$maxLevels`, `$maxLevels - 1` DEGIL. `hellevator` = ilerleme (0 tabanli):
	   0..maxLevels-1 → kat 1..maxLevels dovusuluyor · **maxLevels = hepsi bitti**.
	   Eskiden burada `- 1` vardi ve en ust kat kazanildiginda yazilan degeri
	   sessizce geri kirpiyordu ⇒ oyuncu son kati sonsuza dek tekrar ediyordu
	   (bkz. `grouptournamentbattle` icindeki bitis kontrolu). */
	$maxProgress = max(0, $maxLevels);
	$db->exec("UPDATE players SET hellevator = 0 WHERE hellevator IS NULL OR hellevator < 0");
	$db->exec("UPDATE players SET hellevator = LEAST(" . $maxProgress . ", hellevator)");
	$db->exec("UPDATE players SET hellevator_best = LEAST(" . $maxLevels . ", GREATEST(COALESCE(hellevator_best, 0), COALESCE(hellevator, 0) + 1))");
	$db->exec("UPDATE players SET hellevator_tickets = " . $maxTickets . " WHERE hellevator_tickets IS NULL OR hellevator_tickets < 0");
	$db->exec("UPDATE players SET hellevator_tickets = LEAST(" . $maxTickets . ", hellevator_tickets)");
	$db->exec("UPDATE players SET hellevator_ticket_time = 0 WHERE hellevator_ticket_time IS NULL OR hellevator_ticket_time < 0");
	$db->exec("UPDATE players SET hellevator_daily_claim_day = 0 WHERE hellevator_daily_claim_day IS NULL OR hellevator_daily_claim_day < 0");
	$db->exec("UPDATE players SET hellevator_reward_frame_end = 0 WHERE hellevator_reward_frame_end IS NULL OR hellevator_reward_frame_end < 0");
	// ★ GERIYE DONUK DOLDURMA (2026-07-28): kolon yeni eklendi, mevcut oyuncularda 0.
	//   Ilerlemesi/puani OLAN oyuncu zaten iceri girmis demektir.
	//
	// ⚠️⚠️ TRY/CATCH ZORUNLU — ACI DENEYIM (2026-07-28):
	//   Sema kontrolu `tmp/schema_check_v2.txt` ile SAATTE BIR calisiyor. Kolonu
	//   eklediğim istekte kolon HENUZ YOKTU, bu UPDATE "Unknown column" firlatti ve
	//   `ensureHellevatorSchema()` her istekte cagrildigi icin **GIRIS TAMAMEN COKTU**
	//   (oyuncu profili/portre dahil hicbir sey yuklenmedi).
	//   ⇒ Yeni kolona dokunan hicbir bakim sorgusu korumasiz kalmayacak. Kolon
	//     olusana kadar sessizce atlanir; okuma tarafi zaten `?? 0` ile guvenli ve
	//     `hellevator > 0` yedegiyle dogru davraniyor.
	try {
		$db->exec("UPDATE players SET hellevator_joined = 1
			WHERE hellevator_joined = 0 AND (hellevator > 0 OR hellevator_points > 0 OR hellevator_best > 1)");
	} catch (Throwable $e) {
		// kolon henuz yok — bir sonraki sema kontrolunde olusacak, sorun degil
	}
}

function ensureGuildPetSchema(PDO $db): void
{
	ensureSystemSchema($db);
}

function sf_get_next_daily_reset_timestamp(int $now): int
{
	$next = strtotime('tomorrow', $now);
	if ($next === false || (int) $next <= $now) {
		return $now + 86400;
	}
	return (int) $next;
}

/**
 * GUNLUK GOREV (daily quest) XP odulu — TEK KAYNAK  (Faz 10 · N4f)
 *
 * ⛔ ESKI FORMUL: `max(1000, $lvl * 1000)` — seviyeyle DOGRUSAL artiyordu, oysa
 *    seviye atlamak icin gereken XP seviyeyle cok daha hizli buyuyor. Sonuc:
 *    lvl 1000'de odul 1.000.000 XP ⇒ pratikte anlamsiz (bir seviyenin ~%0,07'si).
 * ★ YENI: seviyenin XP IHTIYACININ yuzdesi → her seviyede AYNI oranda anlamli.
 *    lvl 1000: 1.500.000.000 × 0,15 = 225.000.000 XP.
 *
 * ⚠️ NEDEN FONKSIYON: bu hesap req.php'de UC AYRI yerde kopyalanmisti
 *    (`accountlogin`, `playeradventurefinished`, `playercollectdailyquest`).
 *    Arkadasin yamasi ucunden IKISINI degistirmis, `accountlogin` eski formulde
 *    kalmisti → ekranda yazan odul (playerSave[614]) ile verilen XP AYRISIYORDU.
 *    Tek kaynaga alindi ki bir daha kayamasin.
 */
function sf_daily_quest_reward(int $lvl): int
{
	$lvl = max(1, $lvl);
	$pct = (float) ($GLOBALS['dailyQuestExpPercent'] ?? 0.15);
	$pct = max(0.0, $pct);
	return max(1000, (int) round(Player::getExp($lvl) * $pct));
}

function sf_get_daily_window_start_timestamp(int $now): int
{
	$start = strtotime('today', $now);
	if ($start === false || (int) $start > $now) {
		return max(0, $now - 86400);
	}
	return (int) $start;
}

function sf_normalize_guild_hydra_player_cooldown(PDO $db, array &$playerData, int $now, bool $persist = true): array
{
	$playerID = max(0, (int) ($playerData['ID'] ?? 0));
	$battleCount = max(0, min(1, (int) ($playerData['grouppetbattlecount'] ?? 0)));
	$nextFree = max(0, (int) ($playerData['nextfreegrouppetbattledate'] ?? 0));
	$lastBattle = max(0, (int) ($playerData['grouppetbattletime'] ?? 0));

	$todayStart = sf_get_daily_window_start_timestamp($now);
	$nextDailyReset = sf_get_next_daily_reset_timestamp($now);

	$shouldReset = false;
	if ($battleCount <= 0 || $nextFree <= 0) {
		$shouldReset = ($battleCount > 0 || $nextFree > 0);
		$battleCount = 0;
		$nextFree = 0;
	} elseif ($nextFree <= $now) {
		$shouldReset = true;
		$battleCount = 0;
		$nextFree = 0;
	} elseif ($lastBattle <= 0) {
		// A running cooldown without a recorded Hydra fight is stale client state.
		$shouldReset = true;
		$battleCount = 0;
		$nextFree = 0;
	} elseif ($lastBattle < $todayStart) {
		// Older fights must never lock the current day.
		$shouldReset = true;
		$battleCount = 0;
		$nextFree = 0;
	} elseif ($nextFree > ($nextDailyReset + 86400)) {
		// Guard against corrupted future timestamps keeping Hydra blocked forever.
		$shouldReset = true;
		$battleCount = 0;
		$nextFree = 0;
	}

	if ($shouldReset && $persist && $playerID > 0) {
		$upd = $db->prepare("UPDATE players
			SET grouppetbattlecount = 0,
				nextfreegrouppetbattledate = 0,
				grouppetbattletime = 0
			WHERE ID = :id");
		$upd->bindValue(':id', $playerID, PDO::PARAM_INT);
		$upd->execute();
		$lastBattle = 0;
	}

	$hasActiveCooldown = ($battleCount > 0 && $nextFree > $now);
	if (!$hasActiveCooldown && $lastBattle < $todayStart) {
		$lastBattle = 0;
	}
	if ($battleCount <= 0 || $nextFree <= 0) {
		$battleCount = 0;
		$nextFree = 0;
	}

	$playerData['grouppetbattlecount'] = $battleCount;
	$playerData['nextfreegrouppetbattledate'] = $nextFree;
	$playerData['grouppetbattletime'] = $lastBattle;

	return [
		'battleCount' => $battleCount,
		'nextFree' => $nextFree,
		'lastBattle' => $lastBattle,
		'secondsLeft' => ($battleCount > 0 && $nextFree > $now) ? ($nextFree - $now) : 0
	];
}

function sf_get_best_guild_pet_candidate(string $petsRaw, int $minLevel = 100): array
{
	$pets = explode('/', $petsRaw);
	$bestId = 0;
	$bestLvl = 0;
	for ($i = 0; $i < 100; $i++) {
		$lvl = (int) ($pets[$i] ?? 0);
		if ($lvl < $minLevel) {
			continue;
		}
		if ($lvl > $bestLvl) {
			$bestLvl = $lvl;
			$bestId = $i + 1;
		}
	}
	return ['id' => $bestId, 'lvl' => $bestLvl];
}

function sf_get_guild_average_level(PDO $db, int $guildID): int
{
	if ($guildID <= 0) {
		return 1;
	}
	$qry = $db->prepare("SELECT AVG(lvl) FROM players WHERE guild = :guild");
	$qry->bindValue(':guild', $guildID, PDO::PARAM_INT);
	$qry->execute();
	$avg = (float) $qry->fetchColumn();
	return max(1, (int) floor($avg));
}

function sf_get_guild_leader_pet_candidate(PDO $db, int $guildID): array
{
	$ret = [
		'leader_id' => 0,
		'pets_raw' => '',
		'best_id' => 0,
		'best_lvl' => 0
	];
	if ($guildID <= 0) {
		return $ret;
	}
	$qry = $db->prepare("SELECT ID, pets
		FROM players
		WHERE guild = :guild AND guild_rank = 1
		ORDER BY ID ASC
		LIMIT 1");
	$qry->bindValue(':guild', $guildID, PDO::PARAM_INT);
	$qry->execute();
	$row = $qry->fetch(PDO::FETCH_ASSOC);
	if (!$row) {
		return $ret;
	}
	$ret['leader_id'] = (int) $row['ID'];
	$ret['pets_raw'] = (string) ($row['pets'] ?? '');
	$best = sf_get_best_guild_pet_candidate($ret['pets_raw'], 100);
	$ret['best_id'] = (int) $best['id'];
	$ret['best_lvl'] = (int) $best['lvl'];
	return $ret;
}

function sf_get_or_initialize_guild_pet(PDO $db, int $guildID): array
{
	ensureGuildPetSchema($db);

	$empty = [
		'grouppetid' => 0,
		'grouppetlevel' => 0,
		'grouppetbosslevel' => 1,
		'grouppetbosslife' => 0,
		'grouppetbosslifemax' => 0,
		'grouppetbossmax' => 500,
		'grouppetbosslastbattle' => 0,
		'grouppetbosslastdefeatdate' => 0,
		'groupavglevel' => 1
	];

	if ($guildID <= 0) {
		return $empty;
	}

	$qry = $db->prepare("
		SELECT ID, grouppetid, grouppetlevel, grouppetbosslevel, grouppetbosslife,
		       grouppetbosslifemax, grouppetbossmax, grouppetbosslastbattle, grouppetbosslastdefeatdate
		FROM guilds
		WHERE ID = :guild
		LIMIT 1
	");
	$qry->bindValue(':guild', $guildID, PDO::PARAM_INT);
	$qry->execute();
	$row = $qry->fetch(PDO::FETCH_ASSOC);

	if (!$row) {
		return $empty;
	}

	$avgLevel = sf_get_guild_average_level($db, $guildID);

	// Kein automatischer Fallback mehr auf das beste Pet vom Gildenmeister.
	// Es zählt nur noch das manuell gesetzte Guild-Pet aus der guilds-Tabelle.
	$guildPetId = max(0, (int) $row['grouppetid']);
	$guildPetLvlRaw = max(0, (int) $row['grouppetlevel']);

	if ($guildPetId <= 0 || $guildPetLvlRaw < 100) {
		$guildPetId = 0;
		$guildPetLvlRaw = 0;
	}

	$guildPetLvlEffective = $guildPetLvlRaw;
	$bossLevel = max(1, (int) $row['grouppetbosslevel']);
	$bossLife = max(0, (int) $row['grouppetbosslife']);
	$bossLifeMax = max(0, (int) $row['grouppetbosslifemax']);
	$bossMax = max($bossLevel, (int) $row['grouppetbossmax']);
	$lastBattle = max(0, (int) $row['grouppetbosslastbattle']);
	$lastDefeat = max(0, (int) $row['grouppetbosslastdefeatdate']);

	if ($guildPetId <= 0) {
		$bossLife = 0;
		$bossLifeMax = 0;
	} elseif ($bossLife <= 0 || $bossLifeMax <= 0) {
		/* ⛔ D-160: BOSS CANI ICIN IKI AYRI FORMUL VARDI — canlarin bozuk
		   gorunmesinin sebebi buydu.

		   ONCEKI HAL (yalniz burada kullanilan, dovusle ILGISIZ formul):
		       (($bossLevel + 240) * 1200) + ($guildPetLvlEffective * 950)   → 403.200
		   DOVUSTE kullanilan (`buildGuildHydraEnemyFromPet`):
		       $myPet->maxHp * (1.10 + min(1.20, $bossLevel * 0.005))        → ~35.366

		   ⇒ Istemciye durum paketlerinde 403200/403200 bildiriliyor, ama gercek
		     dovuse ~35366 canli bir hydra giriyor. Can bari iki farkli olcekle
		     beslendigi icin BOZUK gorunuyordu.
		   ⇒ Olculen kanit: ilk dovusten sonra `grouppetbosslifemax`
		     403200 → 35366 dustu (dovus dali pet-olcekli formulu yaziyor).

		   ARTIK: kurulum da DOVUSUN formulunu kullaniyor ⇒ tek kaynak.
		   ⚠️ `getPetStats($id, $lvl)` acik seviye verilince oyuncu verisine
		      IHTIYAC DUYMUYOR; bos bir `Pets` ornegi yeterli. */
		$__hpScale = 1.10 + min(1.20, ($bossLevel * 0.005));   // buildGuildHydraEnemyFromPet ile AYNI
		$__petMaxHp = 0;
		if (class_exists('Pets')) {
			try {
				/* ⚠️ `$pvpData[0][4]` GUNCEL "now" OLMALI. Yapici
				   `if ($this->pvpData[0][4] != Misc::getNow()) $this->newPvPEnemy();`
				   yapiyor; `newPvPEnemy()` ise oyuncu ID'si olmadan SQL hatasi
				   veriyor (`sf/pets.php:305`). Alan guncel olunca o yol HIC acilmiyor.
				   (Bu hata try/catch'e takilip sessizce ESKI formule dusuruyordu
				    ⇒ duzeltme hic calismamis olurdu.) */
				$__pvpNow = Misc::getNow();
				$__pets = new Pets('', '', '', '[[0,0,0,0,' . $__pvpNow . '],[0,0,0,0,0]]', '', null, '', null);
				$__stats = $__pets->getPetStats($guildPetId, max(1, $guildPetLvlEffective));
				$__mon = $__pets->petToMonster($__stats);
				$__petMaxHp = max(0, (int) $__mon->maxHp);
			} catch (Throwable $e) {
				$__petMaxHp = 0;
			}
		}
		$bossLifeMax = ($__petMaxHp > 0)
			? max(1, (int) round($__petMaxHp * $__hpScale))
			// pet kurulamadiysa eski formule dus (hic can yazmamaktan iyidir)
			: max(1, (int) round((($bossLevel + 240) * 1200) + ($guildPetLvlEffective * 950)));
		$bossLife = $bossLifeMax;
	}

	$changes = [];
	$params = [':guild' => $guildID];

	if ((int) $row['grouppetid'] !== $guildPetId) {
		$changes[] = "grouppetid = :grouppetid";
		$params[':grouppetid'] = $guildPetId;
	}
	if ((int) $row['grouppetlevel'] !== $guildPetLvlEffective) {
		$changes[] = "grouppetlevel = :grouppetlevel";
		$params[':grouppetlevel'] = $guildPetLvlEffective;
	}
	if ((int) $row['grouppetbosslife'] !== $bossLife) {
		$changes[] = "grouppetbosslife = :grouppetbosslife";
		$params[':grouppetbosslife'] = $bossLife;
	}
	if ((int) $row['grouppetbosslifemax'] !== $bossLifeMax) {
		$changes[] = "grouppetbosslifemax = :grouppetbosslifemax";
		$params[':grouppetbosslifemax'] = $bossLifeMax;
	}
	if ((int) $row['grouppetbossmax'] !== $bossMax) {
		$changes[] = "grouppetbossmax = :grouppetbossmax";
		$params[':grouppetbossmax'] = $bossMax;
	}

	if (count($changes) > 0) {
		$upd = $db->prepare("UPDATE guilds SET " . join(', ', $changes) . " WHERE ID = :guild");
		$upd->execute($params);
	}

	return [
		'grouppetid' => $guildPetId,
		'grouppetlevel' => $guildPetLvlEffective,
		'grouppetbosslevel' => $bossLevel,
		'grouppetbosslife' => $bossLife,
		'grouppetbosslifemax' => $bossLifeMax,
		'grouppetbossmax' => $bossMax,
		'grouppetbosslastbattle' => $lastBattle,
		'grouppetbosslastdefeatdate' => $lastDefeat,
		'groupavglevel' => $avgLevel
	];
}

/**
 * Hydra'nın CANAVAR KİMLİĞİ — dövüş ekranında KAÇ BAŞLI göründüğünü bu belirler.
 *
 * ⛔ ÖNCEDEN SABİT **1300** GÖNDERİLİYORDU. Yani lonca hydra'sı kaçıncı seviyede
 *    olursa olsun dövüş ekranında hep **tek başlı** hydra çiziliyordu. Kullanıcı
 *    bildirdi: *"Seven-headed Hydra ile savaşıyorum ama fight ekranında
 *    one-headed geliyor."*
 *
 * ★ HARİTA TAHMİN DEĞİL, DİL PAKETİNDEN OKUNDU
 *   (`res/sfgame3/lang/15.200/sfgame_en.bin`):
 *     monster_name_1300 = "One-headed Hydra"
 *     monster_name_1301 = "Two-headed Hydra"   … her seviye bir kimlik
 *     monster_name_1318 = "Nineteen-headed Hydra"
 *     monster_name_1319 = "Countless-headed Hydra"   ← tavan
 *
 * ⚠️ NEDEN `1300 + seviye` (yani `1299 + seviye` DEĞİL): oyuncunun loncasında
 *    `grouppetbosslevel = 6` iken panel **"Seven-headed"** yazıyordu — yani
 *    istemci baş sayısını `seviye + 1` olarak çiziyor. Dövüş görselinin panelle
 *    AYNI şeyi söylemesi için kimlik de +1 kaymalı. (Tek ölçüm noktası; başka
 *    bir seviyede panel farklı derse burası da düzeltilmeli.)
 * ⚠️ 19'da kırpılıyor: üstü zaten "Countless-headed" ve 1319'dan sonraki
 *    kimlikler BAŞKA canavarlar (1320 = "DoctorBenx"). Kırpmasaydık yüksek
 *    seviyeli hydra ekranda alakasız bir yaratık olarak çizilirdi.
 */
function sf_hydra_monster_id(int $bossLevel): int
{
	return 1300 + max(0, min(19, $bossLevel));
}

function buildGuildHydraEnemyFromPet(Monster $myPet, int $bossLevel, int $storedLife = 0, int $storedLifeMax = 0): Monster
{
	$bossLevel = max(1, $bossLevel);
	$hydraLvl = max(1, min(500, 300 + $bossLevel));
	$hydraStat = max(500, 5000 + ($hydraLvl * 40));
	$hpScale = 1.10 + min(1.20, ($bossLevel * 0.005));
	$dmgMinScale = 1.08 + min(0.35, ($bossLevel * 0.0012));
	$dmgMaxScale = 1.14 + min(0.40, ($bossLevel * 0.0015));

	$hydraHpMax = max(1, (int) round($myPet->maxHp * $hpScale));
	$hydraDmgMin = max(1, (int) round($myPet->dmg_min * $dmgMinScale));
	$hydraDmgMax = max($hydraDmgMin + 1, (int) round($myPet->dmg_max * $dmgMaxScale));

	$hydraHp = $hydraHpMax;
	if ($storedLife > 0 && $storedLifeMax > 0) {
		$pct = max(0.01, min(1.0, $storedLife / $storedLifeMax));
		$hydraHp = max(1, (int) round($hydraHpMax * $pct));
	}

	/* ⚠️ 12. parametre (`$id`) `Monster::ID2`ye gidiyor ve dövüş başlığında
	   GÖRSEL TİP olarak okunuyor — hydra'nın kaç başlı çizileceğini bu belirler.
	   Sabit 1300 olduğu için hep tek başlı görünüyordu. Bkz. sf_hydra_monster_id(). */
	$hydraEnemy = new Monster($hydraLvl, 1, $hydraStat, $hydraStat, $hydraStat, $hydraStat, $hydraStat, $hydraDmgMin, $hydraDmgMax, $hydraHp, 0, sf_hydra_monster_id($bossLevel), 0, 65535, 5);
	$hydraEnemy->name = "Hydra Boss";
	$hydraEnemy->maxHp = $hydraHpMax;
	$hydraEnemy->hp = min($hydraEnemy->hp, $hydraHpMax);
	return $hydraEnemy;
}

function appendGuildPetStatePackets(PDO $db, array &$ret, array $playerData, ?Guild $guild = null): void
{
	ensureGuildPetSchema($db);
	$guildID = (int) ($playerData['guild'] ?? 0);
	if ($guildID <= 0) {
		return;
	}
	$playerID = (int) ($playerData['ID'] ?? 0);
	$now = (int) ($GLOBALS['CURRTIME'] ?? time());

	$state = sf_get_or_initialize_guild_pet($db, $guildID);
	if ($guild === null || (int) ($guild->data['ID'] ?? 0) !== $guildID) {
		$guild = new Guild($guildID);
	}

	$cooldown = sf_normalize_guild_hydra_player_cooldown($db, $playerData, $now, $playerID > 0);
	$battleCount = (int) $cooldown['battleCount'];
	$nextFree = (int) $cooldown['nextFree'];
	$lastPlayerHydraBattle = (int) $cooldown['lastBattle'];
	$secondsLeft = (int) $cooldown['secondsLeft'];
	$battleCountDisplay = ($secondsLeft > 0) ? max(1, $battleCount) : 0;
	$battlesLeft = ($battleCountDisplay > 0) ? 0 : 1;

	$guildPetId = (int) $state['grouppetid'];
	$guildPetLvl = (int) $state['grouppetlevel'];
	$groupAvgLevel = (int) $state['groupavglevel'];
	$groupSkillPet = max(0, min(500, (int) ($guild->skill['guild_skill_pet'] ?? 0)));
	$effectiveClientPetLevel = $groupSkillPet;
	if ($guildPetId > 0 && $guildPetLvl >= 100) {
		// Private-server shortcut: treat a selected 100+ pet as already raised
		// so newer clients unlock Hydra immediately instead of waiting for
		// separate guild-pet donations.
		$effectiveClientPetLevel = max($effectiveClientPetLevel, $guildPetLvl);
	}
	$petAttrib = max(0, (int) ($playerData['skill_pet'] ?? 0));
	$effectiveClientPetSkill = $petAttrib;
	if ($guildPetId > 0 && $guildPetLvl >= 100) {
		$effectiveClientPetSkill = max($effectiveClientPetSkill, $effectiveClientPetLevel);
	}
	$dailyBonus = max(0, (int) ($playerData['dailyquesthydrabonus'] ?? 0));
	$bossLevel = max(1, (int) $state['grouppetbosslevel']);
	$bossLife = max(0, (int) $state['grouppetbosslife']);
	$bossLifeMax = max(0, (int) $state['grouppetbosslifemax']);
	$bossMax = max($bossLevel, (int) $state['grouppetbossmax']);
	$lastBattle = max(0, (int) $state['grouppetbosslastbattle']);
	$lastDefeat = max(0, (int) $state['grouppetbosslastdefeatdate']);

	$ret[] = "grouppetid:" . $guildPetId;
	$ret[] = "grouppetidSet:" . $guildPetId;
	$ret[] = "grouppetlevel:" . $guildPetLvl;
	$ret[] = "grouppetlevelSet:" . $guildPetLvl;
	$ret[] = "grouppetattribut:" . $effectiveClientPetSkill;
	$ret[] = "grouppetattributSet:" . $effectiveClientPetSkill;
	$ret[] = "groupskillpet:" . $effectiveClientPetLevel;
	$ret[] = "groupskillpetSet:" . $effectiveClientPetLevel;
	$ret[] = "memberpetskill:" . $effectiveClientPetSkill;
	$ret[] = "memberpetskillSet:" . $effectiveClientPetSkill;
	$ret[] = "grouppetbosslevel:" . $bossLevel;
	$ret[] = "grouppetbosslevelSet:" . $bossLevel;
	$ret[] = "grouppetbosslife:" . $bossLife;
	$ret[] = "grouppetbosslifeSet:" . $bossLife;
	$ret[] = "grouppetbosslifemax:" . $bossLifeMax;
	$ret[] = "grouppetbosslifemaxSet:" . $bossLifeMax;
	$ret[] = "grouppetbossmax:" . $bossMax;
	$ret[] = "grouppetbossmaxSet:" . $bossMax;
	$ret[] = "grouppetbosslastbattle:" . $lastBattle;
	$ret[] = "grouppetbosslastbattleSet:" . $lastBattle;
	$ret[] = "grouppetbosslastdefeatdate:" . $lastDefeat;
	$ret[] = "grouppetbosslastdefeatdateSet:" . $lastDefeat;
	$ret[] = "grouppetbattlecount:" . $battleCountDisplay;
	$ret[] = "grouppetbattlecountSet:" . $battleCountDisplay;
	$ret[] = "nextfreegrouppetbattledate:" . $nextFree;
	$ret[] = "nextfreegrouppetbattledateSet:" . $nextFree;
	$ret[] = "grouppetbattletime:" . $lastPlayerHydraBattle;
	$ret[] = "grouppetbattletimeSet:" . $lastPlayerHydraBattle;
	$ret[] = "dailyquesthydrabonus:" . $dailyBonus;
	$ret[] = "dailyquesthydrabonusSet:" . $dailyBonus;

	// Compatibility aliases for newer clients/models.
	// ⚠️ Sabit 1300 DEĞİL: panelde ve dövüşte AYNI hydra görünsün (bkz. sf_hydra_monster_id).
	$ret[] = "hydraid:" . sf_hydra_monster_id($bossLevel);
	$ret[] = "hydralevel:" . $bossLevel;
	$ret[] = "hydralife:" . $bossLife;
	$ret[] = "hydralifemax:" . $bossLifeMax;
	$ret[] = "hydramaxlevel:" . $bossMax;
	$ret[] = "lasthydrabattle:" . $lastBattle;
	$ret[] = "lasthydradefeat:" . $lastDefeat;
	$ret[] = "lasthydraplayerbattle:" . $lastPlayerHydraBattle;
	$ret[] = "guildpetbattlesleft:" . $battlesLeft;
	$ret[] = "hydrafightsecondsleft:" . $secondsLeft;
	$ret[] = "canfighthydratoday:" . (($guildPetId > 0 && $battlesLeft > 0) ? 1 : 0);
	$ret[] = "canfighthydrafree:" . (($guildPetId > 0 && $battlesLeft > 0) ? 1 : 0);
	$ret[] = "canhaveguildpet:" . (($guildPetId > 0) ? 1 : 0);
	$ret[] = "showguildpet:" . (($guildPetId > 0) ? 1 : 0);
	$ret[] = "finishedguildpet:" . (($guildPetId > 0 && $guildPetLvl >= 100) ? 1 : 0);
}

function buildGuildHydraBattleResponse(PDO $db, int $playerGuild, int $useCoin = 0): array
{
	ensureGuildPetSchema($db);
	if ($playerGuild == 0) {
		exit('&Error:no guild');
	}

	$now = (int) ($GLOBALS["CURRTIME"] ?? time());
	$battlePackets = [];
	$acc = new Account(null, null, false, false);
	$guild = new Guild($playerGuild);

	$cooldown = sf_normalize_guild_hydra_player_cooldown($db, $acc->data, $now, true);
	$battleCount = (int) $cooldown['battleCount'];
	$nextFree = (int) $cooldown['nextFree'];

	$spentCoinForHydra = false;
	if ($battleCount > 0 && $nextFree > $now) {
		if ($useCoin <= 0) {
			exit('&Error:no more dungeon fights today');
		}
		$mushrooms = max(0, (int) ($acc->data['mush'] ?? 0));
		if ($mushrooms <= 0) {
			exit('&Error:need more coins');
		}
		$coinQry = $db->prepare("UPDATE players SET mush = mush - 1 WHERE ID = :id");
		$coinQry->bindValue(':id', (int) $acc->data['ID'], PDO::PARAM_INT);
		$coinQry->execute();
		$acc->data['mush'] = $mushrooms - 1;
		$spentCoinForHydra = true;
	}

	$guildPetState = sf_get_or_initialize_guild_pet($db, $playerGuild);
	$pD = new Pets($acc->data["pets"], $acc->data["petsFed"], $acc->data["petsDung"], $acc->data["petsPvP"], $acc->data["petsBest2"], null, $acc->data["blacksmith"], $acc->data["pethonor"]);

	$guildPetId = (int) ($guildPetState['grouppetid'] ?? 0);
	$guildPetLvl = max(1, (int) ($guildPetState['grouppetlevel'] ?? 0));
	if ($guildPetId <= 0) {
		exit('&Error:no pet available');
	}
	$petStats = $pD->getPetStats($guildPetId, $guildPetLvl);
	$myPet = $pD->petToMonster($petStats);
	$myPet->convertToMyPet();
	$myPet->name = "Guild Pet";

	$bossLevel = max(1, (int) ($guildPetState['grouppetbosslevel'] ?? 1));
	$bossLife = max(0, (int) ($guildPetState['grouppetbosslife'] ?? 0));
	$bossLifeMax = max(0, (int) ($guildPetState['grouppetbosslifemax'] ?? 0));
	$hydraEnemy = buildGuildHydraEnemyFromPet($myPet, $bossLevel, $bossLife, $bossLifeMax);

	/* ⛔ D-162: BASLIK SIMULASYONDAN **ONCE** ALINMALI.
	   Onceki hal `simulate()`ten SONRA kuruyordu; `simulate()` savascilarin
	   `hp` alanini DEGISTIRDIGI icin baslik dovus BITMIS haldeki canlari
	   tasiyordu. Log kaniti (gercek istek):
	       PET   : maxHp=32005  hp=**-8346**  ← NEGATIF
	       HYDRA : maxHp=35846  hp=13427
	   Istemci can barlarini bu alanlardan ciziyor ⇒ kaybeden taraf EKSI canla
	   basliyor, bar tamamen bozuk gorunuyordu.
	   Kullanici bildirimi: *"hem bizim petimizin hem hydranin cani buglu."*

	   ⚠️ `GroupSimulation::simulate()` bunu ZATEN dogru yapiyor: her duellonun
	      basligini duellodan ONCE yakaliyor (`sf/simulate.php:608`). Ayni desen. */
	/* ─── DOVUS GECMISI ICIN PAKETLERI YAKALA (kayit fonksiyonun sonunda) ────
	   Baslik zaten `simulate()`ten ONCE uretiliyor (yukaridaki D-162 notu);
	   gecmise de o KOPYA gidiyor, yeniden uretim YOK (D-223 EK-2).
	   Canavar kimligi `abs($hydraEnemy->ID)` — dovus ekranini cizen kimligin
	   TA KENDISI (`sf_hydra_monster_id()`, `Monster` ctor negatife ceviriyor). */
	$__hydraHeaderPkt = "fightheader.fighters:17/0/0/49/2/" . $myPet->getFightHeader() . $hydraEnemy->getFightHeader();
	$__hydraMonsterId = abs((int) $hydraEnemy->ID);
	$battlePackets[] = $__hydraHeaderPkt;

	$simulation = new Simulation($myPet, $hydraEnemy);
	$simulation->simulate();
	$battleReward = array_fill(0, 21, 0);
	$__hydraFightPkt  = "fight.r:" . $simulation->fightLog;
	$__hydraWinnerPkt = "winnerid:" . $simulation->winnerID;
	$battlePackets[] = $__hydraFightPkt;
	$battlePackets[] = $__hydraWinnerPkt;

	$wonHydra = ((int) $simulation->winnerID === 100000);
	if ($wonHydra) {
		$battleReward[0] = 1;
		$newBossLevel = $bossLevel + 1;
		$nextHydra = buildGuildHydraEnemyFromPet($myPet, $newBossLevel);
		$updGuild = $db->prepare("UPDATE guilds
			SET grouppetbosslevel = :bosslevel,
				grouppetbosslife = :bosslife,
				grouppetbosslifemax = :bosslifemax,
				grouppetbosslastbattle = :lastbattle,
				grouppetbosslastdefeatdate = :lastdefeat,
				grouppetbossmax = GREATEST(grouppetbossmax, :bosslevel)
			WHERE ID = :guild");
		$updGuild->bindValue(':bosslevel', $newBossLevel, PDO::PARAM_INT);
		$updGuild->bindValue(':bosslife', (int) $nextHydra->hp, PDO::PARAM_INT);
		$updGuild->bindValue(':bosslifemax', (int) $nextHydra->maxHp, PDO::PARAM_INT);
		$updGuild->bindValue(':lastbattle', $now, PDO::PARAM_INT);
		$updGuild->bindValue(':lastdefeat', $now, PDO::PARAM_INT);
		$updGuild->bindValue(':guild', $playerGuild, PDO::PARAM_INT);
		$updGuild->execute();

		$newHydraBonus = max(0, ($newBossLevel - 1) * 25);
		$updBonus = $db->prepare("UPDATE players SET dailyquesthydrabonus = :bonus WHERE ID = :id");
		$updBonus->bindValue(':bonus', $newHydraBonus, PDO::PARAM_INT);
		$updBonus->bindValue(':id', (int) $acc->data['ID'], PDO::PARAM_INT);
		$updBonus->execute();
		$acc->data['dailyquesthydrabonus'] = $newHydraBonus;
	} else {
		$remainingLife = max(1, (int) $hydraEnemy->hp);
		$remainingLifeMax = max($remainingLife, (int) $hydraEnemy->maxHp);
		$updGuild = $db->prepare("UPDATE guilds
			SET grouppetbosslife = :bosslife,
				grouppetbosslifemax = :bosslifemax,
				grouppetbosslastbattle = :lastbattle
			WHERE ID = :guild");
		$updGuild->bindValue(':bosslife', $remainingLife, PDO::PARAM_INT);
		$updGuild->bindValue(':bosslifemax', $remainingLifeMax, PDO::PARAM_INT);
		$updGuild->bindValue(':lastbattle', $now, PDO::PARAM_INT);
		$updGuild->bindValue(':guild', $playerGuild, PDO::PARAM_INT);
		$updGuild->execute();
	}

	if (!$spentCoinForHydra) {
		$battleCount = 1;
		$nextFree = sf_get_next_daily_reset_timestamp($now);
		$updPlayer = $db->prepare("UPDATE players
			SET grouppetbattlecount = :count,
				nextfreegrouppetbattledate = :nextfree,
				grouppetbattletime = :battletime
			WHERE ID = :id");
		$updPlayer->bindValue(':count', $battleCount, PDO::PARAM_INT);
		$updPlayer->bindValue(':nextfree', $nextFree, PDO::PARAM_INT);
		$updPlayer->bindValue(':battletime', $now, PDO::PARAM_INT);
		$updPlayer->bindValue(':id', (int) $acc->data['ID'], PDO::PARAM_INT);
		$updPlayer->execute();
		$acc->data['grouppetbattlecount'] = $battleCount;
		$acc->data['nextfreegrouppetbattledate'] = $nextFree;
	} else {
		$updPlayer = $db->prepare("UPDATE players SET grouppetbattletime = :battletime WHERE ID = :id");
		$updPlayer->bindValue(':battletime', $now, PDO::PARAM_INT);
		$updPlayer->bindValue(':id', (int) $acc->data['ID'], PDO::PARAM_INT);
		$updPlayer->execute();
	}
	$acc->data['grouppetbattletime'] = $now;

	$guild = new Guild($playerGuild);
	$acc = new Account(null, null, false, false);
	$__hydraRewardPkt = join("/", $battleReward) . "/";
	$battlePackets[] = "fightresult.battlereward:" . $__hydraRewardPkt;
	$battlePackets[] = "owngroupsave.groupSave:" . $guild->getGroupSave();
	appendGuildPetStatePackets($db, $battlePackets, $acc->data, $guild);

	/* ─── DOVUS GECMISINE YAZ — istemci tipi 17 (GuildPet / Hydra) ───────────
	   Kullanici bildirimi: *"... ve Hydra Savaslarinin battleloga yansiyip
	   yansimadiginin bilgisi."* Olculdu: hicbir yere yazilmiyordu.

	   ★ YENI TABLO ve YENI ANAHTAR RAKAMI KULLANILMIYOR — `petfightlogs`
	     paylasiliyor. Hydra zaten bir PET dovusu (`FightType 17 = GuildPet`) ve
	     `ID*10 + rakam` semasinda tek hane kaldi: portal 1'i aldi, geriye yalniz
	     5 kalmisti. Pet tablosu tipi `ftype` kolonunda tasidigi icin 17 de ayni
	     rakama (4) sigiyor ⇒ **5 hala bos**, ileride bir sey cikarsa yer var.
	   ⚠️ Rakip CANAVAR ⇒ liste alani SAYI (hydra kimligi 1300..1319); ad
	     gonderilirse `[monster_name_000]` cikar (D-223 EK-2).
	   ⚠️ Kayit `combatloglist.s`ten ONCE (D-223 EK-3). */
	if (function_exists('sf_pet_store_fightlog')) {
		sf_pet_store_fightlog($db, [
			'player'    => (int) $acc->data['ID'],
			'enemy'     => $__hydraMonsterId,
			'enemyname' => '',
			'ftype'     => 17,
			'won'       => $wonHydra ? 1 : 0,
			'log'       => $__hydraHeaderPkt . '&' . $__hydraFightPkt . '&' . $__hydraWinnerPkt,
			'reward'    => $__hydraRewardPkt,
			'time'      => $now,
		]);
	}
	$battlePackets[] = "combatloglist.s:" . $acc->getCombatLog(); // Update logs

	$battlePackets[] = "Success:";
	$battlePackets[] = "ownplayersave.playerSave:" . $acc->getPlayerSave();
	$battlePackets[] = "timestamp:" . $now;

	return $battlePackets;
}

// (Olay zamanlama çekirdeği sf/eventcore.php'ye taşındı — dosyanın başında include ediliyor.)

// Yeni döngü başladıysa TÜM oyuncuların Hellevator verisini sıfırlar. Döngü başına BİR kez çalışır
// (hellevator_last_reset_cycle işareti). Kazanılmış portre ödülü (hellevator_reward_frame_end)
// KORUNUR — o bir ödül, döngü durumu değil.
function syncHellevatorCycleReset(PDO $db, int $now): void
{
	if (!isHellevatorLoopEnabled($db)) {
		return;
	}
	[$idx] = getHellevatorCycleWindow($db, $now);
	$lastRaw = sfSettingGet($db, 'hellevator_last_reset_cycle', null);
	if ($lastRaw === null) {
		// İlk kurulum: geçmişe dönük sıfırlama YAPMA, sadece işaretle.
		sfSettingSet($db, 'hellevator_last_reset_cycle', (string) $idx);
		return;
	}
	$last = (int) $lastRaw;
	if ($idx <= $last) {
		return; // bu döngü zaten sıfırlanmış
	}

	[$maxTickets] = getHellevatorTicketConfig();
	try {
		// ★ `hellevator_joined = 0` (2026-07-28): yeni dongu = yeni event. Katilim
		//   bayragi sifirlanir ki oyuncu sehirdeki hatirlatmayi ve portal intro
		//   ekranini HER event'te yeniden gorsun (orijinal oyun boyle davraniyor).
		//   ⚠️ Bu aciklama SQL dizesinin ICINE `--` yorumu olarak yazilmisti ve
		//      icindeki cift tirnak PHP dizesini erkenden kapatip TUM req.php'yi
		//      parse edilemez hale getirdi (giris tamamen coktu). SQL dizesine
		//      serbest metin yorum YAZILMAYACAK; aciklama PHP tarafinda durur.
		$db->prepare("UPDATE players SET
				hellevator = 0,
				hellevator_best = 1,
				hellevator_points = 0,
				hellevator_points_today = 0,
				hellevator_points_day = 0,
				hellevator_last_fight = 0,
				hellevator_save = NULL,
				hellevator_tickets = :tix,
				hellevator_ticket_time = 0,
				hellevator_daily_claim_day = 0,
				hellevator_daily_claim_count = 0,
				hellevator_chests_yesterday = 0,
				hellevator_chests_collected = 0,
				hellevator_chests_day = 0,
				hellevator_pending_from = 0,
				hellevator_pending_to = 0")
			->execute([':tix' => max(1, (int) $maxTickets)]);
	} catch (Throwable $e) {
		return; // sıfırlama başarısızsa işareti İLERLETME, sonraki istekte tekrar denensin
	}
	// Katilim bayragi AYRI ve KORUMALI: kolon yoksa dongu sifirlamasi iptal OLMASIN.
	try {
		$db->exec("UPDATE players SET hellevator_joined = 0 WHERE hellevator_joined <> 0");
	} catch (Throwable $e) {
	}
	// Gunluk delevel damgasi + bekleyen bildirim de yeni event'e tasinmaz (ayni gerekce).
	try {
		$db->exec("UPDATE players SET hellevator_delevel_day = 0, hellevator_delevel_notice = 0
			WHERE hellevator_delevel_day <> 0 OR hellevator_delevel_notice <> 0");
	} catch (Throwable $e) {
	}
	sfSettingSet($db, 'hellevator_last_reset_cycle', (string) $idx);
}

function getHellevatorGuildPodium(PDO $db): array
{
	/* ★ 2026-08-15 — esitlik bozucu `hellevator_best` (siralama sorgulariyla ayni gerekce).
	   Gunluk 20 kat geri alma yazildiktan sonra `MAX(hellevator)` "event kapandiginda
	   gece yarisina ne kadar vardi"ya bagli bir sayi haline geliyor: KAPANIS PODYUMU
	   boyle bir seye gore belirlenemez. `hellevator_best` azalmayan tek olcut.
	   ⚠️ Esik `> 1`: `hellevator_best` 1 TABANLI ve varsayilani 1 (eski kolon 0 tabanliydi). */
	$qry = $db->query("SELECT
			g.ID,
			COALESCE(SUM(p.hellevator_points), 0) AS points,
			COALESCE(MAX(p.hellevator_best), 0) AS max_hellevator
		FROM guilds g
		LEFT JOIN players p ON p.guild = g.ID
		GROUP BY g.ID
		HAVING points > 0 OR max_hellevator > 1
		ORDER BY points DESC, max_hellevator DESC, g.ID ASC
		LIMIT 3");
	if (!$qry) {
		return [];
	}
	$rows = $qry->fetchAll(PDO::FETCH_ASSOC);
	$ret = [];
	foreach ($rows as $row) {
		$guildID = (int) ($row['ID'] ?? 0);
		if ($guildID > 0) {
			$ret[] = $guildID;
		}
	}
	return $ret;
}

function getHellevatorGuildPodiumFromFrames(PDO $db): array
{
	$podium = [0, 0, 0];
	$frameBuckets = [
		1 => [2, 3],
		2 => [4, 5],
		3 => [8, 9],
	];
	foreach ($frameBuckets as $place => $frames) {
		$f1 = (int) $frames[0];
		$f2 = (int) $frames[1];
		$qry = $db->prepare("SELECT guild
			FROM players
			WHERE guild > 0 AND (gframe = :f1 OR gframe = :f2)
			GROUP BY guild
			ORDER BY COUNT(*) DESC, guild ASC
			LIMIT 1");
		$qry->bindValue(':f1', $f1, PDO::PARAM_INT);
		$qry->bindValue(':f2', $f2, PDO::PARAM_INT);
		$qry->execute();
		$guildID = (int) $qry->fetchColumn();
		if ($guildID > 0) {
			$podium[$place - 1] = $guildID;
		}
	}

	$seen = [];
	for ($i = 0; $i < 3; $i++) {
		$guildID = (int) $podium[$i];
		if ($guildID <= 0) {
			continue;
		}
		if (isset($seen[$guildID])) {
			$podium[$i] = 0;
			continue;
		}
		$seen[$guildID] = true;
	}
	return $podium;
}

function ensureHellevatorEventStateSchema(PDO $db): void
{
	ensureSystemSchema($db);
}

function getHellevatorEventState(PDO $db): array
{
	ensureHellevatorEventStateSchema($db);
	$qry = $db->query("SELECT event_start, event_end, closed, guild1, guild2, guild3, closed_at
		FROM hellevator_event_state
		WHERE id = 1
		LIMIT 1");
	$row = $qry ? $qry->fetch(PDO::FETCH_ASSOC) : false;
	if (!is_array($row)) {
		return [
			'event_start' => 0,
			'event_end' => 0,
			'closed' => 0,
			'guild1' => 0,
			'guild2' => 0,
			'guild3' => 0,
			'closed_at' => 0,
		];
	}
	return $row;
}

function setHellevatorEventState(PDO $db, int $start, int $end, int $closed, int $guild1, int $guild2, int $guild3, int $closedAt): void
{
	$upd = $db->prepare("UPDATE hellevator_event_state
		SET event_start = :start,
			event_end = :end,
			closed = :closed,
			guild1 = :guild1,
			guild2 = :guild2,
			guild3 = :guild3,
			closed_at = :closed_at
		WHERE id = 1");
	$upd->bindValue(':start', $start, PDO::PARAM_INT);
	$upd->bindValue(':end', $end, PDO::PARAM_INT);
	$upd->bindValue(':closed', $closed, PDO::PARAM_INT);
	$upd->bindValue(':guild1', $guild1, PDO::PARAM_INT);
	$upd->bindValue(':guild2', $guild2, PDO::PARAM_INT);
	$upd->bindValue(':guild3', $guild3, PDO::PARAM_INT);
	$upd->bindValue(':closed_at', $closedAt, PDO::PARAM_INT);
	$upd->execute();
}

function buildHellevatorRewardFrame(int $currentGFrame, int $place): int
{
	if ($place === 1) {
		// Preserve variant if the player already has it.
		// gframe=1 is the bought gold frame; winners get alternate frames (3/5/9).
		if ($currentGFrame === 1 || $currentGFrame === 3) {
			return 3;
		}
		return 2;
	}
	if ($place === 2) {
		if ($currentGFrame === 1 || $currentGFrame === 5) {
			return 5;
		}
		return 4;
	}
	if ($place === 3) {
		if ($currentGFrame === 1 || $currentGFrame === 9) {
			return 9;
		}
		return 8;
	}
	return $currentGFrame;
}

function getHellevatorGuildRankSnapshot(PDO $db): array
{
	// ★ 2026-08-15 — podyumla AYNI olcut olmak ZORUNDA: bu anlik goruntu odul
	//   dagitiminin kaynagi (`snapshotHellevatorRewardClaims`). Ikisi ayrisirsa
	//   podyumdaki lonca ile odulu alan lonca farkli cikar (D-15 dersi).
	$qry = $db->query("SELECT g.ID,
			COALESCE(SUM(p.hellevator_points), 0) AS points,
			COALESCE(MAX(p.hellevator_best), 0) AS max_hellevator
		FROM guilds g
		LEFT JOIN players p ON p.guild = g.ID
		GROUP BY g.ID
		HAVING points > 0 OR max_hellevator > 1
		ORDER BY points DESC, max_hellevator DESC, g.ID ASC");
	$rows = $qry ? $qry->fetchAll(PDO::FETCH_ASSOC) : [];
	$list = [];
	$rank = 1;
	foreach ($rows as $row) {
		$guildID = (int) ($row['ID'] ?? 0);
		if ($guildID <= 0) {
			continue;
		}
		$list[] = [
			'guild_id' => $guildID,
			'rank' => $rank,
		];
		$rank++;
	}
	return $list;
}

function snapshotHellevatorRewardClaims(PDO $db, int $eventEnd, array $rankedGuilds): void
{
	if ($eventEnd <= 0) {
		return;
	}
	$guildRankMax = count($rankedGuilds);
	if ($guildRankMax <= 0) {
		return;
	}
	$insert = $db->prepare("INSERT INTO hellevator_reward_claims (event_end, player_id, place, claimed_at)
		SELECT :event_end, ID, :place, 0
		FROM players
		WHERE guild = :guild_id
		ON DUPLICATE KEY UPDATE place = VALUES(place)");
	foreach ($rankedGuilds as $idx => $entry) {
		$guildID = 0;
		$rank = $idx + 1;
		if (is_array($entry)) {
			$guildID = (int) ($entry['guild_id'] ?? ($entry['ID'] ?? 0));
			$rank = max(1, (int) ($entry['rank'] ?? $rank));
		} else {
			$guildID = (int) $entry;
		}
		[$place, ,] = resolveHellevatorBracketByRank($rank, $guildRankMax);
		if ($place < 1 || $place > 25) {
			continue;
		}
		if ($guildID <= 0) {
			continue;
		}

		$insert->bindValue(':event_end', $eventEnd, PDO::PARAM_INT);
		$insert->bindValue(':place', $place, PDO::PARAM_INT);
		$insert->bindValue(':guild_id', $guildID, PDO::PARAM_INT);
		$insert->execute();
	}
}

function getHellevatorFinalRewardStatus(PDO $db, int $playerID, int $now): array
{
	if ($playerID <= 0) {
		return [0, 0, 0];
	}
	ensureHellevatorEventStateSchema($db);
	[, $configuredEnd] = getHellevatorTiming($now, $db);
	// ⚠️ Gün sayısı DB'den ezilebilir (yönetim paneli) → tek kaynak getHellevatorPhaseDays().
	$claimDays = getHellevatorPhaseDays($db)['claim'];
	// Rewards are claimable for N days after event_end. After that, treat them as expired.
	$__timeBound = ($claimDays > 0) ? ($now - ($claimDays * 86400)) : ($now + 1);
	// ★★★★★ SADECE İÇİNDE BULUNDUĞUMUZ EVENT'İN ÖDÜLÜ SAYILIR (2026-07-26 · D-74)
	// ══════════════════════════════════════════════════════════════════════════════════
	// ÖNCEDEN yalnız "son $claimDays gün" filtresi vardı → BİR ÖNCEKİ event'in ödül satırı
	// yeni event'e SIZIYORDU. Sonuç (kullanıcı bildirimi): hiç puan kasmamış lonca ödül
	// ekranında **Rank 1** görünüyor ve "ödül zaten alındı" ekranı geliyordu — oysa
	// "ödül kazanamadın" gelmeliydi ve o lonca sıralamada hiç olmamalıydı.
	//
	// ZİNCİR: eski satır → getHellevatorFinalRewardStatus place=1 döndürüyor →
	//   appendHellevatorRankingPackets içindeki
	//   `if ($eventClosed && $ownGuildRank <= 0 && $finalRewardPlace > 0) $ownGuildRank = ...`
	//   fallback'i rank UYDURUYOR → client HasFinalReward true → ödül ekranı.
	//
	// max() İKİ FAZDA DA DOĞRU:
	//   · ödül fazı : $configuredEnd > now-claimDays → alt sınır = bu event'in sonu ✓
	//   · cooldown  : now-claimDays > $configuredEnd → eski satırlar da düşer ✓ (süre doldu)
	// ⚠️ Loncanın sıralamaya girme şartı zaten `HAVING points > 0 OR max_hellevator > 1`;
	//    kapanış anlık görüntüsü de bu listeden üretiliyor. Yani puansız loncaya ödül satırı
	//    HİÇ yazılmıyor — tek sorun eski satırların okunmasıydı.
	$minEventEnd = max($configuredEnd, $__timeBound);
	// ★ ÖDÜL FAZI BİTTİYSE HİÇBİR ÖDÜL GEÇERLİ DEĞİL (2026-07-26 · D-77)
	//   D-73 ilerlemeyi cooldown'a geçerken sıfırlıyor. Ama zaman penceresinin ALT SINIRI
	//   tam o anda `configuredEnd` ile ÇAKIŞIYOR (claimEnd = configuredEnd + claimDays),
	//   yani sınırda mevcut event'in satırları hâlâ "pencerede" kalıyordu → puanlar 0
	//   olmasına rağmen ödül/rank görünmeye devam ediyordu. Sınırı fazın kendisine bağla.
	if (isHellevatorLoopEnabled($db)) {
		[, , , $__claimEndBound] = getHellevatorCycleWindow($db, $now);
		if ($__claimEndBound > 0 && $now >= $__claimEndBound) {
			return [0, 0, $configuredEnd];
		}
	}
	$rewardFrameEnd = 0;
	$qry = $db->prepare("SELECT hellevator_reward_frame_end FROM players WHERE ID = :player_id LIMIT 1");
	$qry->bindValue(':player_id', $playerID, PDO::PARAM_INT);
	$qry->execute();
	$rewardFrameEnd = max(0, (int) $qry->fetchColumn());

	// Prefer unclaimed rewards newer than the last granted frame marker.
	$qry = $db->prepare("SELECT event_end, place
		FROM hellevator_reward_claims
		WHERE player_id = :player_id
		  AND claimed_at = 0
		  AND event_end > :reward_frame_end
		  AND event_end >= :min_event_end
		  AND event_end <= :now
		ORDER BY event_end DESC
		LIMIT 1");
	$qry->bindValue(':player_id', $playerID, PDO::PARAM_INT);
	$qry->bindValue(':reward_frame_end', $rewardFrameEnd, PDO::PARAM_INT);
	$qry->bindValue(':min_event_end', $minEventEnd, PDO::PARAM_INT);
	$qry->bindValue(':now', $now, PDO::PARAM_INT);
	$qry->execute();
	$row = $qry->fetch(PDO::FETCH_ASSOC);
	if (is_array($row)) {
		$place = max(0, (int) ($row['place'] ?? 0));
		$eventEnd = (int) ($row['event_end'] ?? 0);
		if ($place > 0 && $eventEnd > 0) {
			return [1, $place, $eventEnd];
		}
	}

	// If no unclaimed rewards, check for the latest CLAIMED reward
	$qry = $db->prepare("SELECT event_end, place
		FROM hellevator_reward_claims
		WHERE player_id = :player_id
		  AND claimed_at > 0
		  AND event_end >= :min_event_end
		  AND event_end <= :now
		ORDER BY event_end DESC
		LIMIT 1");
	$qry->bindValue(':player_id', $playerID, PDO::PARAM_INT);
	$qry->bindValue(':min_event_end', $minEventEnd, PDO::PARAM_INT);
	$qry->bindValue(':now', $now, PDO::PARAM_INT);
	$qry->execute();
	$row = $qry->fetch(PDO::FETCH_ASSOC);
	if (is_array($row)) {
		$place = max(0, (int) ($row['place'] ?? 0));
		$eventEnd = (int) ($row['event_end'] ?? 0);
		if ($place > 0 && $eventEnd > 0) {
			return [2, $place, $eventEnd];
		}
	}

	// No rewards ever
	return [0, 0, $configuredEnd];
}

/**
 * `getHellevatorFinalRewardStatus()` için İSTEK-ÖMÜRLÜ önbellek (2026-07-26, Faz 10 · N-3).
 *
 * NEDEN: durum artık İKİ yerden birden gerekiyor —
 *   1) `appendHellevatorRankingPackets()`  (sıralama/ödül paketleri)
 *   2) `buildAndStorePlayerHellevatorSave()` (gtsave[6] = IsFinalRewardClaimed)
 * Fonksiyon 2 sorgu + `ensureHellevatorEventStateSchema()` çalıştırıyor; her poll'da iki kez
 * koşturmak gereksiz. Önbellek İSTEK ömürlüdür (statik), kalıcı değil.
 *
 * ⚠️ Claim durumu istek İÇİNDE değişebiliyor (`tryClaimHellevatorFinalReward`) →
 *    orada `invalidateHellevatorFinalRewardStatusCache()` çağrılır, yoksa aynı istekte
 *    ödül alınmış olmasına rağmen gtsave hâlâ "alınmadı" derdi.
 */
function getHellevatorFinalRewardStatusCached(PDO $db, int $playerID, int $now): array
{
	static $cache = [];
	if ($playerID <= 0) {
		return [0, 0, 0];
	}
	// Anahtara "epoch" katılır: geçersiz kılma epoch'u artırır → eski girdi bir daha okunmaz.
	$key = $playerID . ':' . (int) ($GLOBALS['__hellFinalRewardCacheEpoch'] ?? 0);
	if (!array_key_exists($key, $cache)) {
		$cache[$key] = getHellevatorFinalRewardStatus($db, $playerID, $now);
	}
	return $cache[$key];
}

function invalidateHellevatorFinalRewardStatusCache(): void
{
	$GLOBALS['__hellFinalRewardCacheEpoch'] = (int) ($GLOBALS['__hellFinalRewardCacheEpoch'] ?? 0) + 1;
}

function isHellevatorFinalRewardClaimAction(string $actLower): bool
{
	if ($actLower === 'grouptournamentclaim') {
		return true;
	}
	$isRelated = (strpos($actLower, 'tournament') !== false)
		|| (strpos($actLower, 'hellevator') !== false)
		|| (strpos($actLower, 'gt_') !== false);
	if (!$isRelated) {
		return false;
	}
	if (strpos($actLower, 'chest') !== false) {
		return true;
	}
	if (strpos($actLower, 'claim') !== false && strpos($actLower, 'reward') !== false) {
		return true;
	}
	if (strpos($actLower, 'reward') !== false && strpos($actLower, 'open') !== false) {
		return true;
	}
	return false;
}

function tryClaimHellevatorFinalReward(PDO $db, array $playerData, int $now): bool
{
	processHellevatorEventClosure($db, $now);
	$playerIdForClaim = (int) ($playerData['ID'] ?? 0);
	if ($playerIdForClaim <= 0) {
		return false;
	}
	[$finalRewardStatus, $finalRewardPlace, $finalRewardEventEnd] = getHellevatorFinalRewardStatus($db, $playerIdForClaim, $now);
	if (!($finalRewardStatus === 1 && $finalRewardPlace > 0 && $finalRewardEventEnd > 0)) {
		return false;
	}

	try {
		$db->beginTransaction();

		// LOG: Attempting claim
		$logMsg = date('H:i:s') . " - CLAIM START: Player $playerIdForClaim\n";

		// FIX: Find the most recent unclaimed reward for this player
		$claimDays = getHellevatorPhaseDays($db)['claim'];
		// ★ D-74: burada da SADECE içinde bulunduğumuz event'in ödülü claim edilebilir.
		//   Aksi hâlde bir önceki event'ten kalan satır yeni event'te ödül ödetirdi.
		//   Aynı pencere getHellevatorFinalRewardStatus() ile BİREBİR olmalı — yoksa
		//   "ekranda ödül yok ama claim ödeme yapıyor" gibi tutarsızlık çıkar.
		[, $__cfgEnd] = getHellevatorTiming($now, $db);
		$__timeBound = ($claimDays > 0) ? ($now - ($claimDays * 86400)) : ($now + 1);
		$minEventEnd = max($__cfgEnd, $__timeBound);

		$getLatest = $db->prepare("SELECT event_end, place FROM hellevator_reward_claims 
			WHERE player_id = :player_id
			  AND claimed_at = 0
			  AND event_end >= :min_event_end
			  AND event_end <= :now
			ORDER BY event_end DESC LIMIT 1");
		$getLatest->bindValue(":player_id", $playerIdForClaim, PDO::PARAM_INT);
		$getLatest->bindValue(":min_event_end", $minEventEnd, PDO::PARAM_INT);
		$getLatest->bindValue(":now", $now, PDO::PARAM_INT);
		$getLatest->execute();
		$row = $getLatest->fetch(PDO::FETCH_ASSOC);
		$targetEventEnd = $row ? (int) $row['event_end'] : 0;
		$finalRewardPlace = $row ? (int) $row['place'] : 0;

		$logMsg .= "  Latest unclaimed: End $targetEventEnd, Place $finalRewardPlace\n";

		if (!$targetEventEnd) {
			$logMsg .= "  ERROR: No unclaimed reward found.\n";
			/* debug_hell.log yazimi kaldirildi (SECURITY P1) */
			$db->rollBack();
			return false;
		}

		// Mark ALL unclaimed rewards as claimed so we don't get repeats
		$claim = $db->prepare("UPDATE hellevator_reward_claims
			SET claimed_at = :claimed_at
			WHERE player_id = :player_id
			AND claimed_at = 0");
		$claim->bindValue(":claimed_at", $now, PDO::PARAM_INT);
		$claim->bindValue(":player_id", $playerIdForClaim, PDO::PARAM_INT);
		$claim->execute();
		$claimedRows = $claim->rowCount();
		$logMsg .= "  Marked claiming: Rows $claimedRows\n";

		$claimedNow = ($claimedRows > 0);
		if ($claimedNow) {
			// `place` in hellevator_reward_claims is stored as reward *bracket* (1..25), not the exact rank.
			$bracket = max(1, min(25, (int) $finalRewardPlace));
			$logMsg .= "  Using bracket: $bracket (Place $finalRewardPlace)\n";

			$frameMarkerUpd = $db->prepare("UPDATE players
				SET hellevator_reward_frame_end = GREATEST(COALESCE(hellevator_reward_frame_end, 0), :end)
				WHERE ID = :id");
			$frameMarkerUpd->bindValue(":end", $targetEventEnd, PDO::PARAM_INT);
			$frameMarkerUpd->bindValue(":id", $playerIdForClaim, PDO::PARAM_INT);
			$frameMarkerUpd->execute();
			$logMsg .= "  SUCCESS: Claim marker updated to event end $targetEventEnd\n";

			if ($bracket > 0) {
				// 2026-07-26: dilim ayrıştırması `getHellevatorBracketRewardPayload()` içine alındı —
				// kapanış ekranındaki `gtreward` listesi de artık AYNI kaynağı kullanıyor, böylece
				// "ekranda görünen ödül" ile "gerçekten verilen ödül" birbirinden ayrışamaz.
				$bonusTxt = getHellevatorBracketRewardPayload($bracket);

				if ($bonusTxt !== "") {
					$triples = parseHellevatorRewardTriples($bonusTxt);
					$goldReward = 0;
					$metalReward = 0;
					$arcaneReward = 0;

					foreach ($triples as $t) {
						$type = (int) $t[0];
						$val = (int) $t[2];
						if ($type === 4)
							$goldReward += $val;
						elseif ($type === 9)
							$metalReward += $val;
						elseif ($type === 8)
							$arcaneReward += $val;
					}
					$logMsg .= "  Rewards parsed: Silver=$goldReward, Metal=$metalReward, Arcane=$arcaneReward\n";

					$setParts = [];
					if ($goldReward > 0) {
						$setParts[] = "silver = silver + :silver_reward";
					}
					$newBS = null;
					if ($metalReward > 0 || $arcaneReward > 0) {
						$newBS = applyHellevatorBlacksmithReward((string) ($playerData["blacksmith"] ?? "0/0/0/0"), $metalReward, $arcaneReward);
						$setParts[] = "blacksmith = :new_bs";
					}

					$newAchiData = null;
					$achiString = (string) ($playerData["achiData"] ?? "");
					if ($achiString !== "") {
						$achiArr = explode("/", $achiString);
						$idx = 77; // Hellevator ID 78
						if ($finalRewardPlace === 1)
							$idx = 77;
						elseif ($finalRewardPlace <= 10)
							$idx = 78;
						elseif ($finalRewardPlace <= 100)
							$idx = 79;

						if (($achiArr[$idx] ?? "n") !== "y") {
							$achiArr[$idx] = "-2";
							$newAchiData = implode("/", $achiArr);
							$setParts[] = "achiData = :new_achi";
						}
					}

					// Grant Gem and GFrame based on triples
					$targetBackpackSlot = null;
					$targetFortressSlot = null;
					$backpackSlots = range(0, 4); // This codebase uses 5 backpack slots (raw slots 0..4)
					$fortressSize = max(0, (int) ($playerData['b9'] ?? 0));
					foreach ($triples as $t) {
						if (!is_array($t)) {
							continue;
						}
						$type = (int) ($t[0] ?? 0);
						if ($type === 16) {
							// Type 16 = Legendary Gem
							// Find a free backpack slot (0..4). If full, try fortress chest (100..100+b9-1).
							$slotsUsed = $db->prepare("SELECT slot FROM items WHERE owner = :id AND ((slot BETWEEN 0 AND 9) OR (slot BETWEEN 100 AND 199))");
							$slotsUsed->bindValue(":id", $playerIdForClaim, PDO::PARAM_INT);
							$slotsUsed->execute();
							$used = array_map('intval', $slotsUsed->fetchAll(PDO::FETCH_COLUMN));
							$usedSet = array_fill_keys($used, true);
							foreach ($backpackSlots as $rawSlot) {
								if (!isset($usedSet[$rawSlot])) {
									$targetBackpackSlot = $rawSlot;
									break;
								}
							}
							if ($targetBackpackSlot === null && $fortressSize > 0) {
								for ($i = 0; $i < $fortressSize; $i++) {
									$rawSlot = 100 + $i;
									if (!isset($usedSet[$rawSlot])) {
										$targetFortressSlot = $rawSlot;
										break;
									}
								}
							}
							$targetSlot = ($targetBackpackSlot !== null) ? $targetBackpackSlot : (($targetFortressSlot !== null) ? $targetFortressSlot : null);
							if ($targetSlot === null) {
								$logMsg .= "  ERROR: No free backpack/fortress slot for gem.\n";
								throw new RuntimeException('No free inventory slot for legendary gem reward.');
							}

							$playerLvl = max(1, (int) ($playerData['lvl'] ?? 1));
							$gemVal = (150 * 5) + ($playerLvl * 10); // keep existing scaling
							$ins = $db->prepare("INSERT INTO items (owner, slot, type, item_id, dmg_min, dmg_max, a1, a2, a3, a4, a5, a6, value_silver, value_mush)
								VALUES (:owner, :slot, 15, 36, 0, 0, 0, 0, 0, 0, 0, 0, 0, :mush)");
							$ins->bindValue(":owner", $playerIdForClaim, PDO::PARAM_INT);
							$ins->bindValue(":slot", $targetSlot, PDO::PARAM_INT);
							$ins->bindValue(":mush", $gemVal * 65536, PDO::PARAM_INT);
							$ins->execute();
							$logMsg .= "  SUCCESS: Granted Legendary Gem in slot $targetSlot (Value $gemVal)\n";
						} elseif ($type === 17 || $type === 18 || $type === 19) {
							// Hellevator reward frames (podium): gold/silver/bronze.
							$rewardPlace = ($type === 17) ? 1 : (($type === 18) ? 2 : 3);
							$currentGFrame = (int) ($playerData['gframe'] ?? 0);
							$newGFrame = buildHellevatorRewardFrame($currentGFrame, $rewardPlace);

							if ($newGFrame > 0) {
								$updG = $db->prepare("UPDATE players SET gframe = :g, hellevator_reward_frame_end = :end WHERE ID = :id");
								$updG->bindValue(":g", $newGFrame, PDO::PARAM_INT);
								$updG->bindValue(":end", $targetEventEnd, PDO::PARAM_INT);
								$updG->bindValue(":id", $playerIdForClaim, PDO::PARAM_INT);
								$updG->execute();
								$logMsg .= "  SUCCESS: GFrame updated to $newGFrame (Place $rewardPlace, Type $type)\n";
							}
						}
					}

					if (count($setParts) > 0) {
						$updRewards = $db->prepare("UPDATE players SET " . join(", ", $setParts) . " WHERE ID = :id");
						if ($goldReward > 0)
							$updRewards->bindValue(":silver_reward", $goldReward, PDO::PARAM_INT);
						if ($newBS !== null)
							$updRewards->bindValue(":new_bs", $newBS, PDO::PARAM_STR);
						if ($newAchiData !== null)
							$updRewards->bindValue(":new_achi", $newAchiData, PDO::PARAM_STR);
						$updRewards->bindValue(":id", $playerIdForClaim, PDO::PARAM_INT);
						if ($updRewards->execute()) {
							$logMsg .= "  SUCCESS: Player rewards updated in DB.\n";
						} else {
							$logMsg .= "  ERROR: Player rewards update failed.\n";
						}
					}
				}
			}
		}

		$db->commit();
		$logMsg .= "  CLAIM COMPLETE: Committed.\n";
		/* debug_hell.log yazimi kaldirildi (SECURITY P1) */
		// ⚠️ ZORUNLU (2026-07-26): claim durumu AYNI İSTEK içinde değişti. Önbellek temizlenmezse
		//    hemen ardından üretilen gtsave hâlâ IsFinalRewardClaimed=0 taşır → oyuncu ödülü aldığı
		//    hâlde sandık animasyonunu bir kez daha görür (N3d'nin ta kendisi).
		invalidateHellevatorFinalRewardStatusCache();
		return $claimedNow;
	} catch (Throwable $e) {
		$logMsg .= "  FATAL ERROR: " . $e->getMessage() . "\n";
		/* debug_hell.log yazimi kaldirildi (SECURITY P1) */
		if ($db->inTransaction()) {
			$db->rollBack();
		}
		return false;
	}
}

/**
 * KAPANIŞ ANINDA alınmamış sandıkları kalıcı kolonlara yazar.
 *
 * ★ NEDEN GEREKLİ (kullanıcı bildirdi: "rewards boş ekran geldi"):
 *   `clearHellevatorProgress()` kapanışta `hellevator_points_today`'i sıfırlıyor.
 *   Alınabilir sandık havuzu bu puandan TÜRETİLDİĞİ için (buildAndStorePlayerHellevatorSave:
 *   `$earnedChests` = puanı geçen eşik sayısı), sıfırlamadan SONRA havuz da 0 oluyor ve
 *   oyuncunun hak ettiği sandıklar bir daha ASLA claim edilemiyordu.
 *   Sıralama ödülleri zaten `hellevator_reward_claims` ile anlık görüntüye alınıyordu;
 *   sandıklar için aynısı YOKTU — bu fonksiyon o boşluğu kapatıyor.
 *
 * ⚠️ `clearHellevatorProgress()`'ten ÖNCE çağrılmalı, sonra çağrılırsa okuyacak puan kalmaz.
 * ⚠️ Sayı değil ARALIK saklanıyor: ödül türü indeksin %3'üne bağlı (0=Gold/1=Fortress/2=Blacksmith).
 * ⚠️ Üzerine YAZMAZ: önceki kapanıştan alınmamış aralık varsa korunur (aksi hâlde
 *    art arda iki kapanışta ilk birikim silinirdi).
 */
function snapshotHellevatorPendingChests(PDO $db, int $now): void
{
	$thresholds = getHellevatorChestThresholds();

	// ⚠️ KÜMÜLATİF MODELE UYARLANDI (arkadaşın portu): sandıklar artık `hellevator_points`
	//    (event TOPLAMI) ile kazanılıyor, `hellevator_points_today` ile DEĞİL.
	//    buildAndStorePlayerHellevatorSave ile aynı temeli kullanmak ZORUNLU — farklı
	//    temel kullanılsaydı kapanışta yanlış sayıda sandık anlık görüntüye alınırdı.
	$rows = $db->query("SELECT ID, hellevator_points,
			hellevator_chests_collected,
			hellevator_pending_from, hellevator_pending_to
		FROM players
		WHERE hellevator_points > 0")->fetchAll(PDO::FETCH_ASSOC);

	$upd = $db->prepare("UPDATE players
		SET hellevator_pending_from = :f, hellevator_pending_to = :t WHERE ID = :id");

	foreach ($rows as $row) {
		$pointsTotal = (int) $row['hellevator_points'];
		if ($pointsTotal <= 0) {
			continue;
		}
		$earned = 0;
		foreach ($thresholds as $t) {
			if ($pointsTotal >= $t) { $earned++; }
		}
		$earned = min(50, $earned);

		$collected = max(0, (int) $row['hellevator_chests_collected']);
		$collected = min($earned, $collected);

		if ($earned - $collected <= 0) {
			continue;   // alınmamış sandık yok
		}

		// Önceki kapanıştan bekleyen aralık varsa onu KORU, yenisini ucuna ekle.
		$prevFrom = (int) $row['hellevator_pending_from'];
		$prevTo   = (int) $row['hellevator_pending_to'];
		if ($prevTo > $prevFrom) {
			$from = min($prevFrom, $collected);
			$to   = max($prevTo, $earned);
		} else {
			$from = $collected;
			$to   = $earned;
		}
		$upd->execute([':f' => $from, ':t' => $to, ':id' => (int) $row['ID']]);
	}
}

/**
 * Kapanışta biriken sandıkları TEK SEFERDE öder ve ödül ekranı paketlerini gönderir.
 *
 * Kullanıcı kararı ("a seçeneği"): sandıklar event boyunca kasılır, kapanıştan sonra
 * sıralama ödülüyle BİRLİKTE hepsi bir kerede alınır.
 *
 * ⚠️ Ödeme yapılmasa bile `chest.r:Success:` gönderilir — aksi hâlde client'ın ödül
 *    ekranı BOŞ açılır (bu bug'ın ta kendisi).
 */
function payoutHellevatorPendingChests(PDO $db, array $playerData, int $now, array &$ret): array
{
	$playerID = (int) ($playerData['ID'] ?? 0);
	if ($playerID <= 0) {
		return $playerData;
	}
	$from = (int) ($playerData['hellevator_pending_from'] ?? 0);
	$to   = (int) ($playerData['hellevator_pending_to'] ?? 0);
	if ($to - $from <= 0) {
		return $playerData;   // bekleyen sandık yok — paketi çağıran taraf gönderir
	}

	$r = computeHellevatorChestRewards($from, $to);

	if ($r['gold'] > 0) {
		// DİKKAT: `silver` kolonu ALTINI ×100 tutuyor (applyHellevatorChestClaim ile aynı kural).
		$db->prepare("UPDATE players SET silver = silver + :g WHERE ID = :id")
			->execute([':g' => $r['gold'] * 100, ':id' => $playerID]);
	}
	if ($r['wood'] > 0 || $r['stone'] > 0) {
		$db->prepare("UPDATE fortress SET wood = wood + :w, stone = stone + :s WHERE owner = :id")
			->execute([':w' => $r['wood'], ':s' => $r['stone'], ':id' => $playerID]);
	}
	if ($r['metal'] > 0 || $r['arcane'] > 0) {
		$newBS = applyHellevatorBlacksmithReward((string) ($playerData['blacksmith'] ?? '0/0/0/0'),
			$r['metal'], $r['arcane']);
		$db->prepare("UPDATE players SET blacksmith = :bs WHERE ID = :id")
			->execute([':bs' => $newBS, ':id' => $playerID]);
		$playerData['blacksmith'] = $newBS;
	}

	// Aralığı KAPAT → çift ödeme imkânsız.
	$db->prepare("UPDATE players SET hellevator_pending_from = 0, hellevator_pending_to = 0 WHERE ID = :id")
		->execute([':id' => $playerID]);
	$playerData['hellevator_pending_from'] = 0;
	$playerData['hellevator_pending_to'] = 0;

	$GLOBALS['__hellLastClaim'] = ['g' => $r['gold'] * 100, 'w' => $r['wood'], 's' => $r['stone'],
		'm' => $r['metal'], 'a' => $r['arcane'], 'c0' => $r['c0'], 'c1' => $r['c1'], 'c2' => $r['c2']];

	$pairs = [];
	if ($r['gold'] > 0)   { $pairs[] = "4/" . $r['gold']; }
	if ($r['wood'] > 0)   { $pairs[] = "5/" . $r['wood']; }
	if ($r['stone'] > 0)  { $pairs[] = "6/" . $r['stone']; }
	if ($r['metal'] > 0)  { $pairs[] = "9/" . $r['metal']; }
	if ($r['arcane'] > 0) { $pairs[] = "8/" . $r['arcane']; }
	if (!empty($pairs)) {
		$ret[] = "pendingrewardressources:" . implode("/", $pairs);
	}
	return $playerData;
}

/**
 * KAPANISTA SANDIK HAVUZUNU NOTRLE (puanlari KORUYARAK).  2026-07-26 · Faz 10 · N-3
 *
 * NEDEN: Event kapanisinda eskiden `clearHellevatorProgress()` cagriliyordu ve TUM
 * oyuncularin `hellevator_points` / `hellevator` / `hellevator_best` alanlari sifirlaniyordu.
 * Bu iki AYRI hataya yol aciyordu (kullanici bildirimi 2026-07-26):
 *
 *   1) 14 gunluk odul fazinda kazanilan Hell Token puanlari ekranda 0 gorunuyordu.
 *   2) Rank chest claim edilince panel "uzgunuz kazanamadiniz" diyordu.
 *      KOK NEDEN ZINCIRI (uctan uca dogrulandi):
 *        lonca siralamasi = SUM(p.hellevator_points) ... HAVING SUM(points) > 0
 *                                                          OR MAX(hellevator) > 0
 *        puanlar + kat sifirlaninca HER lonca siralamadan dusuyor -> maxRank = 0
 *        -> buildHellevatorBracketList(0) BOS -> client tarafinda
 *           GuildTournament_GetBracketOfRank(Rank) NULL donuyor (wasm funcIdx 6465,
 *           `GuildTournamentRewardsComponent_ShowRewardInfo` icinde `bracket == null`
 *           dali) -> "odul yok" ekrani. Cik-gir yapinca duzelmesi de bunu dogruluyor.
 *
 * ⚠️ SADECE `clearHellevatorProgress()` CAGRISINI KALDIRMAK TEHLIKELIYDI: sandik havuzu
 *    PUANDAN turuyor (`$earnedChests` = puan esiklerinden). `hellevator_pending_from/to`
 *    odendikten sonra o aralik kapaninca claimable yeniden `earned - collected` olur ve
 *    AYNI SANDIKLAR IKINCI KEZ ODENIRDI.
 *
 * COZUM: puan/kat/best KORUNUR, sandik havuzu ayrica notrlenir -> her oyuncunun
 * `hellevator_chests_collected` degeri kendi kazandigi sandik sayisina cekilir, boylece
 * puandan turetilen claimable = earned - collected = 0 olur. Gercek odeme, kapanistan
 * ONCE alinmis `hellevator_pending_from/to` araligindan yapilmaya devam eder.
 *
 * ⚠️ SIRA: `snapshotHellevatorPendingChests()` BUNDAN ONCE calismali (alinmamis araligi
 *    kaydediyor); sonra calisirsa kaydedecek bir sey kalmaz.
 * ⚠️ Tam sifirlama DONGU DONUMUNDE `syncHellevatorCycleReset()` tarafindan yapilir.
 */
function neutralizeHellevatorChestPoolAtClosure(PDO $db): void
{
	$thresholds = getHellevatorChestThresholds();
	if (!$thresholds) {
		return;
	}
	// Buyukten kucuge: ilk eslesen esik = kazanilan sandik sayisi (dizi 50 elemanli -> max 50).
	$cases = '';
	for ($i = count($thresholds) - 1; $i >= 0; $i--) {
		$cases .= ' WHEN hellevator_points >= ' . (int) $thresholds[$i] . ' THEN ' . ($i + 1);
	}
	try {
		$db->exec("UPDATE players
			SET hellevator_chests_collected = CASE" . $cases . " ELSE 0 END
			WHERE hellevator_points > 0");
	} catch (Throwable $e) {
		error_log('HELLEVATOR CLOSURE: chest pool neutralize failed: ' . $e->getMessage());
	}
}

/**
 * ODUL FAZI BITINCE (cooldown'a gecerken) ILERLEMEYI SIFIRLA.  2026-07-26 - D-73
 *
 * D-70'te kapanistaki `clearHellevatorProgress()` kaldirildi (dogru karar: puanlar odul
 * fazinda GORUNUR kalmali, yoksa lonca siralamasi bosaliyor ve claim ekrani bozuluyor).
 * ANCAK silme isi yalnizca `syncHellevatorCycleReset()`'e birakilmisti; o da DONGU
 * DONUMUNDE (yeni acilis) calisiyor -> puanlar 40 gunluk cooldown BOYUNCA duruyordu.
 * Kullanici bildirdi: "Jump to Cooldown dememe ragmen puanlar sifirlanmamis".
 *
 * DOGRU SEMANTIK (3 fazli dongu):
 *   acik (25g)   -> puanlar birikir
 *   odul  (14g)  -> puanlar GORUNUR kalir (siralama/bracket icin SART - D-70/D-72)
 *   cooldown     -> ILERLEME SIFIRLANIR  <-- BU FONKSIYON
 *   yeni dongu   -> tam sifirlama (syncHellevatorCycleReset, emniyet olarak durur)
 *
 * ISARETCI olarak `claimEnd` TIMESTAMP'i saklanir (dongu indeksi DEGIL): yonetim paneli
 * capayi oynattiginda indeks ayni kalabiliyor ama claimEnd degisiyor -> temizlik yine
 * tetiklenir. Test ederken "Open now" / "Jump to cooldown" arasinda gidip gelmek calisir.
 *
 * ⚠️ Odul fazi bittiginde alinmamis sandiklar/oduller EXPIRE olur (pencere kapandi):
 *    `hellevator_pending_from/to` ve sandik sayaclari da sifirlanir.
 * ⚠️ Dongu KAPALIYSA hicbir sey yapilmaz (manuel kontrol).
 */
function syncHellevatorClaimPhaseEnd(PDO $db, int $now): void
{
	if (!isHellevatorLoopEnabled($db)) {
		return;
	}
	[, , , $claimEnd] = getHellevatorCycleWindow($db, $now);
	if ($claimEnd <= 0 || $now < $claimEnd) {
		return; // hâlâ açık faz veya ödül fazı içindeyiz
	}
	$lastRaw = sfSettingGet($db, 'hellevator_last_claim_cleanup_end', null);
	if ($lastRaw !== null && (int) $lastRaw === (int) $claimEnd) {
		return; // bu ödül penceresi için zaten temizlendi
	}
	clearHellevatorProgress($db);
	try {
		// Sandık sayaçları ve bekleyen aralık da biter — ödül penceresi kapandı.
		$db->exec("UPDATE players SET
			hellevator_chests_collected = 0,
			hellevator_chests_yesterday = 0,
			hellevator_chests_day = 0,
			hellevator_daily_claim_count = 0,
			hellevator_pending_from = 0,
			hellevator_pending_to = 0
			WHERE hellevator_chests_collected <> 0
				OR hellevator_chests_yesterday <> 0
				OR hellevator_chests_day <> 0
				OR hellevator_daily_claim_count <> 0
				OR hellevator_pending_from <> 0
				OR hellevator_pending_to <> 0");
	} catch (Throwable $e) {
		error_log('HELLEVATOR CLAIM PHASE END: chest cleanup failed: ' . $e->getMessage());
	}
	sfSettingSet($db, 'hellevator_last_claim_cleanup_end', (string) (int) $claimEnd);
}

function clearHellevatorProgress(PDO $db): void
{
	[$maxTickets] = getHellevatorTicketConfig();
	$reset = $db->prepare("UPDATE players
		SET hellevator = 0,
			hellevator_points = 0,
			hellevator_points_today = 0,
			hellevator_points_day = 0,
			hellevator_daily_claim_day = 0,
			hellevator_best = 1,
			hellevator_last_fight = 0,
			hellevator_tickets = :max_tickets,
			hellevator_ticket_time = 0,
			hellevator_save = NULL
		WHERE hellevator <> 0
		   OR hellevator_points <> 0
		   OR hellevator_points_today <> 0
		   OR hellevator_points_day <> 0
		   OR hellevator_daily_claim_day <> 0
		   OR hellevator_best <> 1
		   OR hellevator_last_fight <> 0
		   OR hellevator_tickets <> :max_tickets_where
		   OR hellevator_ticket_time <> 0
		   OR COALESCE(hellevator_save, '') <> ''");
	$reset->bindValue(':max_tickets', $maxTickets, PDO::PARAM_INT);
	$reset->bindValue(':max_tickets_where', $maxTickets, PDO::PARAM_INT);
	$reset->execute();

	// Katilim bayragi AYRI ve KORUMALI sorguda: kolon henuz olusmamissa event
	// kapanisi bu yuzden patlamasin (yukaridaki aci deneyimin ayni sebebi).
	try {
		$db->exec("UPDATE players SET hellevator_joined = 0 WHERE hellevator_joined <> 0");
	} catch (Throwable $e) {
		// kolon yok — sonraki sema kontrolunde olusur
	}

	// Gunluk delevel damgasi + bekleyen bildirim (ayni korumali desen).
	try {
		$db->exec("UPDATE players SET hellevator_delevel_day = 0, hellevator_delevel_notice = 0
			WHERE hellevator_delevel_day <> 0 OR hellevator_delevel_notice <> 0");
	} catch (Throwable $e) {
		// kolon yok — sonraki sema kontrolunde olusur
	}

	// Remove previous Hellevator frames from all players.
	// Frames 2, 4, 8 are standard Hellevator frames -> revert to 0
	// Frames 3, 5, 9 are Hellevator frames over the gold frame -> revert to 1 (gold frame)
	$db->exec("UPDATE players SET gframe = 0 WHERE gframe IN (2, 4, 8)");
	$db->exec("UPDATE players SET gframe = 1 WHERE gframe IN (3, 5, 9)");
}

function processHellevatorEventClosure(PDO $db, int $now): bool
{
	static $checked = false;
	static $eventClosed = false;
	if ($checked) {
		return $eventClosed;
	}
	$checked = true;

	[$start, $end] = getHellevatorTiming($now, $db);
	if ($end <= $start) {
		$eventClosed = false;
		return false;
	}
	$state = getHellevatorEventState($db);
	$stateStart = (int) ($state['event_start'] ?? 0);
	$stateEnd = (int) ($state['event_end'] ?? 0);
	$stateClosed = ((int) ($state['closed'] ?? 0) === 1);
	if ($stateStart !== $start || $stateEnd !== $end) {
		// Timing config changed. If the previous event is already closed and the new window overlaps,
		// do NOT reset closure state (prevents reward-claim loops when event_end changes).
		$shouldReset = false;
		if (!$stateClosed) {
			$shouldReset = true;
		} elseif ($now < $end) {
			// Config points to an open/future event; state must follow it.
			$shouldReset = true;
		} elseif ($start > $stateEnd) {
			// New event starts after the last closed end.
			$shouldReset = true;
		}

		if ($shouldReset) {
			setHellevatorEventState($db, $start, $end, 0, 0, 0, 0, 0);
			$state = [
				'event_start' => $start,
				'event_end' => $end,
				'closed' => 0,
				'guild1' => 0,
				'guild2' => 0,
				'guild3' => 0,
				'closed_at' => 0,
			];
			$stateClosed = false;
		}
	}
	if ($now < $end) {
		$eventClosed = false;
		return false;
	}

	$isClosed = ((int) ($state['closed'] ?? 0) === 1);
	if (!$isClosed) {
		$rankedGuilds = getHellevatorGuildRankSnapshot($db);

		$podiumGuildIDs = [];
		foreach ($rankedGuilds as $entry) {
			$guildID = (int) ($entry['guild_id'] ?? 0);
			if ($guildID <= 0) {
				continue;
			}
			if (in_array($guildID, $podiumGuildIDs, true)) {
				continue;
			}
			$podiumGuildIDs[] = $guildID;
			if (count($podiumGuildIDs) >= 3) {
				break;
			}
		}
		$guild1 = (int) ($podiumGuildIDs[0] ?? 0);
		$guild2 = (int) ($podiumGuildIDs[1] ?? 0);
		$guild3 = (int) ($podiumGuildIDs[2] ?? 0);

		setHellevatorEventState($db, $start, $end, 1, $guild1, $guild2, $guild3, $now);

		// Check if we already snapshotted this exact event end to avoid duplicates
		$check = $db->prepare("SELECT count(*) FROM hellevator_reward_claims WHERE event_end = :event_end LIMIT 1");
		$check->bindValue(':event_end', $end, PDO::PARAM_INT);
		$check->execute();
		if ((int) $check->fetchColumn() === 0) {
			error_log("HELLEVATOR CLOSURE: Snapshotting rewards for event end $end");
			snapshotHellevatorRewardClaims($db, $end, $rankedGuilds);
		} else {
			error_log("HELLEVATOR CLOSURE: Snapshot already exists for event end $end, skipping.");
		}

		// ★ SIRA ÖNEMLİ: alınmamış sandıkları ÖNCE anlık görüntüye al.
		//   Sandık havuzu puandan türüyor; ters sırada çağrılırsa okunacak puan kalmaz.
		snapshotHellevatorPendingChests($db, $now);
		// ★★★ 2026-07-26: ARTIK `clearHellevatorProgress()` ÇAĞRILMIYOR.
		//   Puanları/katı sıfırlamak lonca sıralamasını boşaltıyor (SUM(points) HAVING > 0)
		//   → maxRank 0 → bracket listesi boş → client GetBracketOfRank(Rank) NULL →
		//   claim sonrası "kazanamadınız" ekranı. Ayrıca ödül fazında puanlar 0 görünüyordu.
		//   Detay + client kanıtı: neutralizeHellevatorChestPoolAtClosure() docblock.
		//   Tam sıfırlama döngü dönümünde syncHellevatorCycleReset() ile yapılır.
		neutralizeHellevatorChestPoolAtClosure($db);
	}
	$eventClosed = true;
	return true;
}

function getHellevatorTicketConfig(): array
{
	$maxTickets = max(1, (int) ($GLOBALS['hellevatorMaxTickets'] ?? 10));
	$regenSeconds = max(60, (int) ($GLOBALS['hellevatorTicketRegenSeconds'] ?? 1800));
	return [$maxTickets, $regenSeconds];
}

function getHellevatorPointGain(int $progress): int
{
	$floor = max(1, $progress + 1);
	$multiplier = max(1, (int) ($GLOBALS['hellevatorPointMultiplier'] ?? 3));
	return $floor * $multiplier;
}

function getHellevatorMaxLevels(): int
{
	return max(50, (int) ($GLOBALS['hellevatorMaxLevels'] ?? 500));
}

/**
 * Hellevator savaş arka planı (1..6) — `fightheader.fighters`'ın 4. alanı.
 *
 * ★ NEDEN DEĞİŞTİ (kullanıcı bildirdi: "fight alanında background değişmeme bugu"):
 *   Önceki formül bölgeyi TOPLAM kat sayısına oranlıyordu:
 *       bg = 6 - floor((kat / 500) * 6)
 *   Matematiksel olarak doğruydu ama her bölge **83 kat** sürüyordu → oyuncu ilk
 *   83 katta hep aynı sahneyi görüyordu ve "hiç değişmiyor" izlenimi doğuyordu.
 *
 * ★ YENİ TASARIM (arkadaşın referans sunucusundan): bölgeler **50 kat** ve
 *   6 bölge bitince baştan DÖNGÜYE giriyor:
 *       1-50→6  51-100→5  101-150→4  151-200→3  201-250→2  251-300→1
 *       301-350→6  351-400→5  401-450→4  451-500→3  …
 *
 * ⚠️ ARKADAŞIN KODU OLDUĞU GİBİ ALINMADI — iki kusuru vardı:
 *   1. 450 ÜSTÜ için `return` YOK. `: int` dönüş tipiyle bu doğrudan **TypeError**
 *      demek; 451. katta dövüş çöker. (Aynı hata daha önce de yaşandı, D-42.)
 *      Burada kapalı biçimli döngüsel formül kullanıldı → HER kat için değer var.
 *   2. Yorumları koduyla çelişiyordu ("Floor 1-83 → gtbackground1" derken kod
 *      `<= 50` ve `return 6` yapıyordu). Yön AZALAN olarak korundu — PandoraSF
 *      loglarıyla doğrulanmıştı (D-42), arkadaşın kodu da azalan.
 *
 * Asset karşılığı: assets/.../WebGL/locations/gtbackground1..6
 * Client bölgeleri: Lust · Anger · Treason · Fraud · Gluttony · Greed
 */
function getHellevatorBackground(int $floor): int
{
	$zoneSize = max(1, (int) ($GLOBALS['hellevatorBackgroundZone'] ?? 50));
	// 0 ve negatif kat da ilk bölgeye düşsün (kat 0 = henüz başlamamış oyuncu)
	$zoneIndex = (int) ceil(max(1, $floor) / $zoneSize);   // 1, 2, 3, …
	// 6 bölgede bir başa sar; azalan yön: 6 → 5 → 4 → 3 → 2 → 1 → 6 → …
	return 6 - (($zoneIndex - 1) % 6);
}

function parseHellevatorRewardTriples(string $raw): array
{
	$parts = array_values(array_filter(explode('/', trim($raw)), static function ($v) {
		return $v !== '';
	}));
	$list = [];
	for ($i = 0; $i + 2 < count($parts); $i += 3) {
		$type = (int) $parts[$i];
		$sub = (int) $parts[$i + 1];
		$amount = max(0, (int) $parts[$i + 2]);
		if ($amount <= 0) {
			continue;
		}
		$list[] = [$type, $sub, $amount];
	}
	return $list;
}

/** Apply treat 13 to material/currency loot while leaving Hell Tokens intact. */
function applyHellevatorLootBonus(string $raw, float $bonus): string
{
	$bonus = max(0.0, min(0.60, $bonus));
	if ($bonus <= 0.0) return $raw;

	$parts = array_values(array_filter(explode('/', trim($raw)), static function ($value) {
		return $value !== '';
	}));
	for ($i = 0; $i + 2 < count($parts); $i += 3) {
		$type = (int) $parts[$i];
		if ($type === 0 || $type === 1) continue; // ranking points / legacy ranking points
		$parts[$i + 2] = (string) max(0, (int) round((int) $parts[$i + 2] * (1.0 + $bonus)));
	}
	return join('/', $parts);
}

/**
 * Ust bardaki kaynak sayaclarini tasiyan `resources:` paketi.
 *
 * ⚠️ NEDEN AYRI FONKSIYON: mantar/altin/odun/tas/ruh/arcane/meyve degerlerinin
 *    HICBIRI `playerSave` icinde degil — ekrandaki sayilari yalniz bu paket
 *    guncelliyor. Arena Manager'in alti islemi (prestij, yukseltme, boost alimi,
 *    zaman atlama, tuccar alimi) mantar harciyordu ama paketi GONDERMIYORDU:
 *    kasa gercekten azaliyor, ekran eski kaliyordu ("cik gir yapinca azaliyor").
 *    Ayni hata carkta da vardi (ruh gelmiyor gorunuyordu).
 *    Metin alti yere kopyalanmadi — bir gun bir alan eklenirse tek yerden degissin.
 *
 * ★ ALAN HARITASI (2026-08-09) — istemci modelinden okundu, tahmin degil.
 *   `global-metadata.dat` icindeki kaynak modelinin backing-field sirasi:
 *     Mushrooms · [Gold] · LuckyCoins · HourGlassCount · Wood · **SecretWood** ·
 *     Stone · **SecretStone** · Metal · Arcane · Souls · Fruits[5]
 *   Paketteki karsiliklari:
 *     1 ID · 2 mush · 3 silver · 4 luckycoin · 5 hourglass · 6 wood ·
 *     7 SECRET WOOD · 8 stone · 9 SECRET STONE · 10 metal · 11 arcane ·
 *     12 soul · 13-17 meyveler
 *
 *   · **4. alan `999` SABITI IDI → gercek `luckycoin`e baglandi.** Ust bardaki
 *     sans parasi sayaci hep 999 gosteriyordu; carktan para kazanmak/harcamak
 *     ekrana yansimiyordu. Arkadasin calisan req.php'si de burada `luckycoin`
 *     gonderiyor — iki bagimsiz kaynak ayni yeri isaret etti.
 *   · ⚠️ **7. ve 9. alanlar HALA SABIT (998 / 997).** Bunlar Gizli Depo'nun
 *     (`fort_secret_resource_depot_*`, "Secret Storage") odun/tas miktari.
 *     Sunucuda o ozellik HIC YOK — ne DB sutunu ne kapasite ne toplama islemi.
 *     Istemci 998 odun/997 tas "var" sanip kapasiteyi asiyor ve
 *     `fort_secret_resource_depot_error_over_capacity` ("Storage capacity
 *     exceeded") cizi yor. Kullanicinin gordugu "hep maximum reached" BUDUR.
 *     Arkadasin dosyasinda da ayni sabitler var — yani o sunucuda da calismiyor.
 *     Ozellik yazilana kadar dokunmuyorum: 0 gondermek ekrani susturur ama
 *     depoyu "bos ve islevsiz" yapar; ikisi de yarim. Bkz. ROADMAP #33.
 */
function sf_resources_packet(Account $acc): string
{
	$uw  = new Underworld($acc->data['ID']);
	$bs  = isset($acc->data['blacksmith']) ? $acc->data['blacksmith'] : "0/0/0/0";
	[$metal, $arcane] = getBlacksmithResourcePair((string) $bs);
	return "resources:" . $acc->data["ID"] . "/" . $acc->data["mush"] . "/" . $acc->data["silver"]
		. "/" . (int) ($acc->data["luckycoin"] ?? 0) . "/" . (int) ($acc->data['hourglass'] ?? 0) . "/" . $acc->data['wood'] . "/" . (int) ($acc->data["safe_wood"] ?? 0) . "/"
		. $acc->data['stone'] . "/" . (int) ($acc->data["safe_stone"] ?? 0) . "/" . $metal . "/" . $arcane . "/"
		. (int) ($uw->data['soul'] ?? 0) . "/" . $acc->data['food_black'] . "/"
		. $acc->data['food_orange'] . "/" . $acc->data['food_green'] . "/"
		. $acc->data['food_red'] . "/" . $acc->data['food_blue'] . "";
}
function applyHellevatorBlacksmithReward(string $blacksmithRaw, int $metalGain, int $arcaneGain): string
{
	$parts = explode('/', $blacksmithRaw);
	while (count($parts) < 4) {
		$parts[] = '0';
	}
	$metal = max(0, (int) $parts[0]) + max(0, $metalGain);
	$arcane = max(0, (int) $parts[1]) + max(0, $arcaneGain);
	$daily = max(0, (int) $parts[2]);
	$stamp = max(0, (int) $parts[3]);
	return $metal . "/" . $arcane . "/" . $daily . "/" . $stamp;
}

function getBlacksmithResourcePair(string $blacksmithRaw): array
{
	$raw = trim($blacksmithRaw);
	if ($raw === '') {
		return [0, 0];
	}
	$parts = (strpos($raw, '/') !== false) ? explode('/', $raw) : explode(':', $raw);
	$metal = max(0, (int) ($parts[0] ?? 0));
	$arcane = max(0, (int) ($parts[1] ?? 0));
	return [$metal, $arcane];
}

function shouldForceHellevatorMushroom(array $args): bool
{
	if (!isset($args[0])) {
		return false;
	}
	$first = trim((string) $args[0]);
	if ($first === '') {
		return false;
	}
	if (is_numeric($first)) {
		$mode = (int) $first;
		return ($mode === 2 || $mode === 3);
	}
	$firstLower = strtolower($first);
	return (strpos($firstLower, 'mush') !== false)
		|| (strpos($firstLower, 'coin') !== false)
		|| (strpos($firstLower, 'shroom') !== false);
}

function persistHellevatorSave(PDO $db, int $playerID, array $save): void
{
	if ($playerID <= 0) {
		return;
	}
	$encoded = json_encode($save, JSON_NUMERIC_CHECK);
	if (!is_string($encoded)) {
		return;
	}
	$update = $db->prepare("UPDATE players SET hellevator_save = :save WHERE ID = :ID");
	$update->bindParam(':save', $encoded, PDO::PARAM_STR);
	$update->bindParam(':ID', $playerID, PDO::PARAM_INT);
	$update->execute();
}

function extractHellevatorShopSlot(array $args, array $save): int
{
	$offers = [
		0 => (int) ($save[8] ?? 0),
		1 => (int) ($save[9] ?? 0),
		2 => (int) ($save[10] ?? 0)
	];
	$ints = [];
	foreach ($args as $arg) {
		$txt = trim((string) $arg);
		if ($txt !== '' && preg_match('/^-?\d+$/', $txt)) {
			$ints[] = (int) $txt;
		}
	}
	foreach ($ints as $v) {
		foreach ($offers as $slot => $snackId) {
			if ($snackId > 0 && $v === $snackId) {
				return $slot;
			}
		}
	}
	foreach ($ints as $v) {
		if ($v >= 0 && $v <= 2) {
			return $v;
		}
	}
	foreach ($ints as $v) {
		if ($v >= 1 && $v <= 3) {
			return $v - 1;
		}
	}
	return 0;
}

function applyHellevatorShopPurchase(PDO $db, array $playerData, array $args, int $now, array &$ret): array
{
	$playerID = (int) ($playerData['ID'] ?? 0);
	if ($playerID <= 0) {
		return $playerData;
	}

	$save = buildAndStorePlayerHellevatorSave($db, $playerData, $now);
	$slot = extractHellevatorShopSlot($args, $save);
	// SLOT DÜZENİ (oyun-içi + client dil dosyasıyla doğrulandı):
	//   [8+s]  = snack ID (gt_snack_01..14)   [14+s] = fiyat (MANTAR)
	//   [17+s] = güç, açıklamadaki %1          [20+s] = süre/kat, açıklamadaki %2
	$snackId = max(1, min(14, (int) ($save[8 + $slot] ?? 1)));
	$cost = max(1, (int) ($save[14 + $slot] ?? 1));
	$durationFloors = max(1, (int) ($save[17 + $slot] ?? 1)); // KAT sayısı ("lasts for N floors")
	$power = max(1, (int) ($save[20 + $slot] ?? 10));         // YÜZDE ("+N%")

	/* Payment: Key Cards first, mushrooms only as a fallback.
	   The client shows a Key Card price in the Emporium (language key
	   gt_tutorial_text_06: "You can get them by paying with your Key Cards.
	   He also takes mushrooms should you not have any."), but the server used
	   to always charge mushrooms, so the Key Card counter never moved.
	   Now identical to the fight handler — made by iamnoobhas. */
	[$ticketsNow, $ticketTimeNow, $maxTicketsNow] = syncHellevatorTickets($db, $playerData, $now);
	$mush = (int) ($playerData['mush'] ?? 0);
	$payWithTickets = ($ticketsNow >= $cost);
	if (!$payWithTickets && $mush < $cost) {
		exit('&Error:need more mushrooms');
	}

	// AKTİF SNACK = [23]=id · [24]=rarity · [25]=KALAN KAT · [26]=YÜZDE.
	// (Oyun-içi tooltip kanıtı: [25]=2 iken "lasts for 2 floors", [26]=18 iken "+18%".)
	$save[23] = $snackId;
	$save[24] = 0;
	$save[25] = $durationFloors;
	$save[26] = $power;
	rerollHellevatorMerchantSlot($save, $slot); // alınan slot yenilenir (PandoraSF de böyle yapıyor)

	$encoded = json_encode($save, JSON_NUMERIC_CHECK);
	// Yarış koşuluna karşı: mantar düşüşü koşullu UPDATE ile atomik yapılır (çift tıkla bedava alım olmasın).
	if ($payWithTickets) {
		/* Spending while the pocket is full starts the regen timer now — same rule
		   the fight handler uses. */
		$newTicketTime = ($ticketsNow >= $maxTicketsNow) ? $now : $ticketTimeNow;
		$update = $db->prepare("UPDATE players SET hellevator_tickets = CAST(hellevator_tickets AS SIGNED) - :cost, hellevator_ticket_time = :ttime, hellevator_save = :save WHERE ID = :ID AND CAST(hellevator_tickets AS SIGNED) >= :cost2");
		$update->bindValue(':ttime', $newTicketTime, PDO::PARAM_INT);
	} else {
		$update = $db->prepare("UPDATE players SET mush = CAST(mush AS SIGNED) - :cost, hellevator_save = :save WHERE ID = :ID AND CAST(mush AS SIGNED) >= :cost2");
	}
	$update->bindValue(':cost', $cost, PDO::PARAM_INT);
	$update->bindValue(':cost2', $cost, PDO::PARAM_INT);
	$update->bindValue(':save', is_string($encoded) ? $encoded : '', PDO::PARAM_STR);
	$update->bindValue(':ID', $playerID, PDO::PARAM_INT);
	$update->execute();
	if ($update->rowCount() < 1) {
		exit($payWithTickets ? '&Error:need more keycards' : '&Error:need more mushrooms');
	}

	if ($payWithTickets) {
		$playerData['hellevator_tickets'] = $ticketsNow - $cost;
		$playerData['hellevator_ticket_time'] = $newTicketTime;
	} else {
		$playerData['mush'] = $mush - $cost;
	}
	$playerData['hellevator_save'] = is_string($encoded) ? $encoded : '';

	// NOT: gt_active_snack / gt_snack_active / gt_shop_purchase paketleri client'ın parse listesinde YOK
	// (GroupTournamentResponseHandler üyeleriyle doğrulandı) — aktif snack bilgisi gtsave[11..13]'ten okunuyor.
	return $playerData;
}

// Emporium slot yenileme. Snack kataloğu client dil dosyasından: gt_snack_01..gt_snack_14.
// Aralıklar PandoraSF'in gerçek gtsave'lerinden alındı (fiyat 2-8, güç 2-8, süre 10-35).
function rerollHellevatorMerchantSlot(array &$save, int $slot): void
{
	$slot = max(0, min(2, $slot));
	// [17+s] = KAT sayısı (PandoraSF: 2,6,8) · [20+s] = YÜZDE (PandoraSF: 30,30,15)
	$percents = [10, 15, 20, 25, 30, 35];
	$save[8 + $slot] = random_int(1, 14);
	$save[14 + $slot] = random_int(4, 8);
	$save[17 + $slot] = random_int(2, 8);
	$save[20 + $slot] = $percents[random_int(0, count($percents) - 1)];
}

// GroupTournamentMerchantReroll — üç teklifi birden yeniler.
function applyHellevatorMerchantReroll(PDO $db, array $playerData, int $now): array
{
	$playerID = (int) ($playerData['ID'] ?? 0);
	if ($playerID <= 0) {
		return $playerData;
	}
	$cost = max(0, (int) ($GLOBALS['hellevatorMerchantRerollCost'] ?? 1));
	$mush = (int) ($playerData['mush'] ?? 0);
	if ($cost > 0 && $mush < $cost) {
		exit('&Error:need more mushrooms');
	}

	$save = buildAndStorePlayerHellevatorSave($db, $playerData, $now);
	for ($s = 0; $s < 3; $s++) {
		rerollHellevatorMerchantSlot($save, $s);
	}
	$encoded = json_encode($save, JSON_NUMERIC_CHECK);

	$upd = $db->prepare("UPDATE players SET mush = CAST(mush AS SIGNED) - :cost, hellevator_save = :save WHERE ID = :ID AND CAST(mush AS SIGNED) >= :cost2");
	$upd->bindValue(':cost', $cost, PDO::PARAM_INT);
	$upd->bindValue(':cost2', $cost, PDO::PARAM_INT);
	$upd->bindValue(':save', is_string($encoded) ? $encoded : '', PDO::PARAM_STR);
	$upd->bindValue(':ID', $playerID, PDO::PARAM_INT);
	$upd->execute();
	if ($upd->rowCount() < 1) {
		exit('&Error:need more mushrooms');
	}

	$playerData['mush'] = $mush - $cost;
	$playerData['hellevator_save'] = is_string($encoded) ? $encoded : '';
	return $playerData;
}

function syncHellevatorTickets(PDO $db, array $playerData, int $now): array
{
	[$maxTickets, $regenSeconds] = getHellevatorTicketConfig();
	$tickets = isset($playerData['hellevator_tickets']) ? (int) $playerData['hellevator_tickets'] : $maxTickets;
	$ticketTime = (int) ($playerData['hellevator_ticket_time'] ?? 0);
	$changed = false;

	if ($tickets < 0) {
		$tickets = 0;
		$changed = true;
	} elseif ($tickets > $maxTickets) {
		$tickets = $maxTickets;
		$changed = true;
	}

	if ($ticketTime < 0) {
		$ticketTime = 0;
		$changed = true;
	}
	if ($ticketTime === 0) {
		$ticketTime = $now;
		$changed = true;
	}

	if ($tickets < $maxTickets) {
		$elapsed = max(0, $now - $ticketTime);
		if ($elapsed >= $regenSeconds) {
			$regen = intdiv($elapsed, $regenSeconds);
			$tickets = min($maxTickets, $tickets + $regen);
			$ticketTime += $regen * $regenSeconds;
			$changed = true;
		}
	} else {
		if ($ticketTime !== $now) {
			$ticketTime = $now;
			$changed = true;
		}
	}

	if ($changed && isset($playerData['ID'])) {
		$update = $db->prepare("UPDATE players SET hellevator_tickets = :tickets, hellevator_ticket_time = :ticket_time WHERE ID = :ID");
		$ID = (int) $playerData['ID'];
		$update->bindParam(':tickets', $tickets, PDO::PARAM_INT);
		$update->bindParam(':ticket_time', $ticketTime, PDO::PARAM_INT);
		$update->bindParam(':ID', $ID, PDO::PARAM_INT);
		$update->execute();
	}

	return [$tickets, $ticketTime, $maxTickets, $regenSeconds];
}

/**
 * Delevel PENCERESI — TEK KAYNAK.
 *
 * ⚠️ NEDEN AYRI FONKSIYON: iki deger BIRBIRINE BAGLI olmak ZORUNDA —
 *   (a) `applyHellevatorDailyDelevel()`'in "bu pencerede dustum mu" isareti
 *       (`players.hellevator_delevel_day`),
 *   (b) istemciye giden `gtsave[2]` = `NextResetDate` = ekrandaki geri sayim
 *       (`gt_delevel` = "20 kat geri alinmaya kalan sure").
 *   Ayri hesaplanirlarsa sayac sifirlanir ama SUNUCU HICBIR SEY YAPMAZ — yani
 *   D-214'te duzeltilen belirtinin ta kendisi geri gelir.
 *
 * NORMAL: pencere = takvim gunu, bitis = yerel gece yarisi.
 * TEST  : `$hellevatorDelevelTestSeconds > 0` ise pencere o kadar SANIYE olur.
 *         Yalniz delevel hizlanir; `hellevator_points_day`, gunluk sandik claim'i
 *         vb. GERCEK takvim gununde kalir (onlar `date('Ymd')` okumaya devam eder).
 *
 * ★★ ISARETIN ISARETI (+/−) MODU TASIR — kasitli:
 *   takvim modu → POZITIF (Ymd, or. 20260815) · test modu → NEGATIF (−(idx+1)).
 *   NEDEN: anahtar acilip kapatilinca isaret NUMARALANDIRMASI komple degisir. Eski
 *   moddan kalan damga yeni modda "gecerli bir onceki pencere" DEGILDIR; oyle
 *   sayilirsa mod degisiminde oyuncu HAK ETMEDIGI bir 20 kat dusus yer.
 *   ⛔ "Ymd araligina benziyor mu" (19700101..29991231) HEURISTIGI DENENDI ve
 *      ELENDI: 60 veya 90 saniyelik test penceresinde `intdiv(now,60)` ≈ 2,98e7
 *      tam o araliga DUSUYOR — sessizce carpisirdi. Isaret bitiyle carpisma YOK.
 *
 * ⚠️ `hellevator_delevel_day` INT (isaretli): test modunda −(idx+1), 30 sn'de
 *    ≈ −5,9e7; 1 sn'de bile ≈ −1,79e9 — tavanin (±2,147e9) altinda.
 *
 * @return array{0:int,1:int} [pencere isareti (modu isaretinde tasir), pencere BITISI]
 */
function getHellevatorDelevelWindow(int $now): array
{
	$test = max(0, (int) ($GLOBALS['hellevatorDelevelTestSeconds'] ?? 0));
	if ($test > 0) {
		$idx = intdiv($now, $test);
		return [-($idx + 1), ($idx + 1) * $test];   // NEGATIF = test modu
	}
	$next = strtotime('tomorrow', $now);
	return [(int) date('Ymd', $now), ($next === false || (int) $next <= $now) ? $now + 86400 : (int) $next];
}

/**
 * ★★★ GUNLUK 20 KAT GERI ALMA ("delevel") — ORIJINAL S&F MEKANIGI.
 * ══════════════════════════════════════════════════════════════════════════════
 * KULLANICI BILDIRIMI (2026-08-15): *"500 seviyeye ulasmis adam 2 gundur 20 floor
 * asagiya atilmadim diyor."* — HAKLIYDI: `$hellevatorResetFloors = 20`
 * settings.php'de duruyordu ama **hicbir yerden okunmuyordu** ve `players.hellevator`
 * kolonunu dusuren tek bir sorgu bile yoktu (yalniz +1 / tam sifirlama vardi).
 *
 * ⚠️ DIL PAKETI TUZAGI — EN/TR CEVIRISI TERS:
 *     EN `gt_info_general_text`: "Every %1 hours, the Hellevator **goes up** %2 floors"
 *     TR `gt_delevel`          : "%1 kat **yukari cikma** zamani: %2"
 *     DE `gt_info_general_text`: "Alle %1 Stunden wird der Hellevator %2 Etagen
 *                                 **zurückgesetzt**, wodurch du die Gegner auf diesen
 *                                 Etagen **erneut besiegen** kannst"
 *     DE `gt_delevel`          : "Zeit bis zum **Zurücksetzen** um %1 Etagen: %2"
 *   Almanca orijinal: asansor 24 saatte bir 20 kat GERI ALINIR, o katlar tekrar
 *   dovusulup Hell Token farmlanir. Anahtarin adi da zaten `gt_delevel`.
 *   ⇒ Bu bir CEZA degil, ust seviye oyuncunun TEK jeton kaynagi. Kat 500'u bitiren
 *     oyuncu icin oyunda yapacak baska bir sey kalmiyordu.
 *
 * ISTEMCI ZATEN GERI SAYIYORDU: `gtsave[2]` (= NextResetDate) = yerel gece yarisi.
 * Yani ekranda "20 kat geri alinmaya kalan sure" tikliyor, sayac sifirlaniyor ve
 * **hicbir sey olmuyordu**. Belirtinin gorunur sebebi buydu.
 *
 * ── KURALLAR ──────────────────────────────────────────────────────────────────
 * · Yalniz event **ACIKKEN** calisir. Claim/cooldown fazinda kat oynatmak yasak:
 *   kapanis anlik goruntuleri (`snapshotHellevatorRewardClaims`) ve siralama
 *   o degere bakiyor, sonradan oynatmak odul dagitimini bozar.
 * · **ILK GORUSTE DUSURMEZ**, sadece gunu damgalar (`_day = 0` → bugun). Aksi halde
 *   guncelleme canliya cikar cikmaz TUM oyuncular ayni saniyede 20 kat kaybederdi.
 *   Ilk gercek dusus bir sonraki gece yarisinda olur — ongorulebilir.
 * · **BIRIKMEZ**: 5 gun girmeyen oyuncu 100 kat degil, 20 kat duser. Kacirilan
 *   gunlerin jetonu zaten geri alinamiyor; ust uste bindirmek sadece cezalandirir.
 * · `hellevator_best` **DOKUNULMAZ** (zaten her yerde `GREATEST(...)` ile yaziliyor).
 *   Siralama da best uzerinden yurur → gunluk dusus siralamayi sarsmaz.
 * · Kat 1'in altina inilmez (`hellevator` 0 tabanli ilerleme, taban 0).
 *
 * Istek basina TEK KEZ calisir (`$done`): hem dovus handler'i hem durum paketleri
 * cagiriyor, ikisi ust uste dusurmesin.
 *
 * @param array $playerData REFERANS — DB ile birlikte cagiranin dizisi de guncellenir
 * @return bool gercek bir dusus uygulandiysa true (yalniz damgalandiysa false)
 */
function applyHellevatorDailyDelevel(PDO $db, array &$playerData, int $now): bool
{
	static $done = [];

	$playerID = (int) ($playerData['ID'] ?? 0);
	if ($playerID <= 0 || isset($done[$playerID])) {
		return false;
	}

	$step = max(0, (int) ($GLOBALS['hellevatorResetFloors'] ?? 20));
	if ($step <= 0) {
		$done[$playerID] = true;   // 0 = mekanik kapali (ayarla devre disi birakilabilir)
		return false;
	}

	$phase = getHellevatorPhase($now, $db);
	if (($phase['phase'] ?? '') !== 'open') {
		$done[$playerID] = true;
		return false;
	}

	// ⚠️ Isaret `getHellevatorDelevelWindow()`'dan gelir — istemcinin geri saydigi
	//    `gtsave[2]` ile AYNI pencereden. Bkz. o fonksiyonun basindaki gerekce.
	[$today] = getHellevatorDelevelWindow($now);
	$lastDay = (int) ($playerData['hellevator_delevel_day'] ?? 0);
	if ($lastDay === $today) {
		$done[$playerID] = true;
		return false;
	}

	$progress = max(0, (int) ($playerData['hellevator'] ?? 0));
	$dropped = max(0, $progress - $step);
	/* Dusus yalniz GECERLI bir onceki pencereden sonra uygulanir. Uc durumda
	   DUSURMEDEN yalniz damgalanir:
	     · damga yok (ilk gorus) — guncelleme canliya cikinca herkes 20 kat kaybetmesin,
	     · damga BASKA MODDAN (isaret farkli) — test anahtari acilip kapatilinca
	       numaralandirma degisiyor, eski damga bu modda anlamli degil,
	     · dusecek kat yok (zaten tabanda).
	   Ikinci madde olmadan `$hellevatorDelevelTestSeconds`'i 0'a cekmek, oyuncuya
	   hak etmedigi bir 20 kat dusus yediriyordu (kullanici bildirdi 2026-08-15). */
	$sameMode = ($lastDay !== 0) && (($lastDay < 0) === ($today < 0));
	$applied = $sameMode && ($dropped < $progress);
	$newProgress = $applied ? $dropped : $progress;
	$notice = $applied ? ($newProgress + 1) : 0;   // gtsave[30] 1 TABANLI kat bekliyor

	// ⚠️ TRY/CATCH ZORUNLU: kolonlar sema kontrolunde olusuyor, o daha calismamis
	//    olabilir. Korumasiz birakilirsa `ensureHellevatorSchema` dersindeki gibi
	//    (2026-07-28, "Unknown column" → giris tamamen coktu) her istek patlar.
	try {
		$st = $db->prepare("UPDATE players SET hellevator = :prog,
			hellevator_delevel_day = :day, hellevator_delevel_notice = :notice WHERE ID = :id");
		$st->execute([
			':prog' => $newProgress,
			':day' => $today,
			':notice' => $notice,
			':id' => $playerID,
		]);
	} catch (Throwable $e) {
		$done[$playerID] = true;
		return false;
	}

	$playerData['hellevator'] = $newProgress;
	$playerData['hellevator_delevel_day'] = $today;
	$playerData['hellevator_delevel_notice'] = $notice;
	$done[$playerID] = true;
	return $applied;
}

/**
 * "%1. kata cekildin" bildirimini KAPATIR (gtsave[30] → 0).
 *
 * Istemci gunluk ekrani kapatirken AYRI bir act GONDERMIYOR (act listesi
 * `isHellevatorAction` ile tarandi: join/preview/ranking/claimdaily/battle/chest/
 * rewardclaim — "daily screen seen" diye bir sey yok). Bu yuzden bildirim, ekranin
 * kendi butonunun tetikledigi ilk DOVUSTE (`gt_daily_text` = "...Haydi savasa!")
 * kapatilir. Bildirim acikken `GuildTournamentInteractionFrameScreen` bilgi ekrani
 * da acilmaz (@184 != 0 → cikis), o yuzden asili birakilmamasi onemli.
 */
function clearHellevatorDelevelNotice(PDO $db, array &$playerData): void
{
	$playerID = (int) ($playerData['ID'] ?? 0);
	if ($playerID <= 0 || (int) ($playerData['hellevator_delevel_notice'] ?? 0) === 0) {
		return;
	}
	try {
		$db->prepare("UPDATE players SET hellevator_delevel_notice = 0 WHERE ID = :id")
			->execute([':id' => $playerID]);
	} catch (Throwable $e) {
		return;   // kolon henuz yok — bildirim zaten gosterilemiyor
	}
	$playerData['hellevator_delevel_notice'] = 0;
}

function getHellevatorDefaultSave(int $now): array
{
	[$maxTickets] = getHellevatorTicketConfig();
	$dailyGoal = max(1, (int) ($GLOBALS['hellevatorDailyCampaignGoal'] ?? 6000));
	return [
		$maxTickets,
		$now,
		strtotime('tomorrow', $now),
		1,
		0,
		$now,
		0,
		1,
		6,
		10,
		11,
		0,
		0,
		1,
		5,
		6,
		5,
		4,
		3,
		2,
		30,
		35,
		20,
		0,
		0,
		0,
		0,
		0,
		0,
		$dailyGoal,
		$dailyGoal,
		0
	];
}

function getHellevatorChestThresholds(): array
{
	// Hell Token Campaign — 50 sandık eşiği (gtchest ile BİREBİR). Tip = index%3: 0=Gold, 1=Fortress, 2=Blacksmith → 17+17+16=50.
	// Kullanıcı kararı (2026-07-19): her 6.000 jetonda 1 sandık (~12 fight). Öncesinde 2.500'lük PandoraSF aralığı çok sıktı.
	return [6000,12000,18000,24000,30000,36000,42000,48000,54000,60000,66000,72000,78000,84000,90000,96000,102000,108000,114000,120000,126000,132000,138000,144000,150000,156000,162000,168000,174000,180000,186000,192000,198000,204000,210000,216000,222000,228000,234000,240000,246000,252000,258000,264000,270000,276000,282000,288000,294000,300000];
}

function buildAndStorePlayerHellevatorSave(PDO $db, array $playerData, int $now): array
{
	$save = getHellevatorDefaultSave($now);
	$raw = isset($playerData['hellevator_save']) ? trim((string) $playerData['hellevator_save']) : '';
	if ($raw !== '') {
		$decoded = json_decode($raw, true);
		if (is_array($decoded)) {
			for ($i = 0; $i < count($save); $i++) {
				if (isset($decoded[$i]) && is_numeric($decoded[$i])) {
					$save[$i] = (int) $decoded[$i];
				}
			}
		}
	}
	// ── BEELZEBUB TEKLİF BLOKLARI ─────────────────────────────────────────────────────────────
	// [8..10]=snack ID · [14..16]=fiyat(🍄) · [17..19]=güç(%1) · [20..22]=süre/kat(%2)
	// ESKİDEN burada SABİT değerler yazılıydı ("keep shop/snack blocks stable"). Merge'den SONRA
	// çalıştığı için satın alma/reroll'ün ürettiği yeni teklifleri HER rebuild'de eziyordu →
	// mantar düşüyor ama vitrin hiç değişmiyordu (kullanıcı 2026-07-19 bildirdi).
	// Artık sabitleme yok, sadece DOĞRULAMA: slot bozuksa/boşsa o slot yeniden üretilir.
	for ($__ms = 0; $__ms < 3; $__ms++) {
		$__mId = (int) ($save[8 + $__ms] ?? 0);
		$__mPr = (int) ($save[14 + $__ms] ?? 0);
		$__mPw = (int) ($save[17 + $__ms] ?? 0);
		$__mDu = (int) ($save[20 + $__ms] ?? 0);
		if ($__mId < 1 || $__mId > 14 || $__mPr < 1 || $__mPw < 1 || $__mDu < 1) {
			rerollHellevatorMerchantSlot($save, $__ms);
		}
	}
	// [11..13] = slot başına RARITY (client enum GuildTournamentSnackRarity). 0 = normal.
	// ⚠️ ESKİDEN buraya AKTİF SNACK (id/süre/başlangıç) yazılıyordu; client bunları "rarity" diye
	// okuduğu için snack yuvası hep boş kalıyordu ("You don't have a Hellevator Treat").
	$save[11] = 0;
	$save[12] = 0;
	$save[13] = 0;
	// [23]=aktif snack ID · [24]=rarity · [25]=KALAN KAT · [26]=YÜZDE
	// KANIT 1 (PandoraSF logu): satın alma sonrası 0,0,0,0 → 1,0,2,30; alınan slot [17]=2, [20]=30.
	// KANIT 2 (oyun-içi tooltip): [25]=2 iken "lasts for 2 floors", [26]=18 iken "+18%".
	// Sandık claimable'ı buraya YAZILMAZ.
	$save[23] = max(0, min(14, (int) ($save[23] ?? 0)));
	$save[24] = max(0, (int) ($save[24] ?? 0));
	$save[25] = max(0, (int) ($save[25] ?? 0));
	$save[26] = max(0, (int) ($save[26] ?? 0));
	if ($save[23] < 1 || $save[25] < 1) {
		$save[23] = 0; $save[24] = 0; $save[25] = 0; $save[26] = 0;
	}

	$maxLevels = getHellevatorMaxLevels();
	/* ★ BITIS EKRANI (kullanici bildirdi 2026-08-09): "kat 500'u kazandiginda
	   hellevator bitti ekrani gelmiyor."
	   ESKI HAL: `min($maxLevels, …)` kirpmasi yuzunden TUM katlari bitiren
	   oyuncuya da `Level = 500` gidiyordu. Client icin bu "kat 500'desin, dovus
	   seni bekliyor" demek — bitis diye bir durum yok, o yuzden ekran hic cikmadi.
	   (Dovusun kendisi ayri bir dalda zaten engellenmisti; eksik olan DURUM'du.)
	   YENI HAL: hepsi bitmisse `maxLevels + 1` gonderiliyor = "son katin OTESI".
	   ⚠️ Kirpma tamamen kaldirilmadi: taban hala `min(...)`, yalniz TAMAMLANMA
	      durumunda bir ustune cikiyor. Yarim ilerlemede davranis AYNEN korunuyor. */
	$__cleared = (int) ($playerData['hellevator'] ?? 0);
	$floor = ($__cleared >= $maxLevels)
		? $maxLevels + 1
		: min($maxLevels, max(1, $__cleared + 1));
	$best = min($maxLevels, max(min($floor, $maxLevels), (int) ($playerData['hellevator_best'] ?? 0)));
	$today = (int) date('Ymd', $now);
	$pointsDay = (int) ($playerData['hellevator_points_day'] ?? 0);
	$pointsToday = ($pointsDay === $today) ? (int) ($playerData['hellevator_points_today'] ?? 0) : 0;
	$pointsTotal = (int) ($playerData['hellevator_points'] ?? 0);
	$dailyGoal = max(1, (int) ($GLOBALS['hellevatorDailyCampaignGoal'] ?? 6000));
	$lastFight = (int) ($playerData['hellevator_last_fight'] ?? 0);
	// ORİJİNAL S&F MEKANİĞİ (dil dosyasıyla kanıtlandı: gt_chests_claimable_yesterday / gt_chests_earned_yesterday /
	// gt_no_chests_from_yesterday): bugün toplanan jetonlarla kazanılan sandıklar YARIN claim edilir.
	// CLAIMABLE = dünkü kazanılan - bugün alınan. Same-day kurgusunda client "Claimable" hep 0 gösteriyordu.
	// ★★ SANDIK KAZANIMI — ARKADAŞIN MODELİ (req.php portu 2026-07-21, kullanıcı onayı).
	//    ÖNCEDEN: eşikler `$pointsToday` ile karşılaştırılıyordu → sandıklar HER GÜN sıfırlanıyor,
	//    oyuncunun gün içinde 6.000 jeton toplaması gerekiyordu.
	//    ARTIK: `$pointsTotal` — sandıklar EVENT BOYUNCA KÜMÜLATİF birikir, günlük sıfırlama yok.
	//    Arkadaşın kullanıcıya anlattığı davranış bu: "chest'leri event boyunca kasıyorlar".
	//    ⇒ `hellevator_chests_day` GÜN DÖNÜMÜ mantığı KALDIRILDI: kümülatif modelde alınan
	//      sayacını her gün sıfırlamak aynı sandığın TEKRAR TEKRAR alınmasına yol açardı.
	$earnedChests = 0;
	foreach (getHellevatorChestThresholds() as $__chestT) { if ($pointsTotal >= $__chestT) { $earnedChests++; } }
	$earnedChests = min(50, $earnedChests);

	$claimedChests = max(0, (int) ($playerData['hellevator_chests_collected'] ?? 0)); // event boyunca alınan
	// Tek güvenlik kontrolü (arkadaşın kodu): alınan > kazanılan ise veri tutarsız —
	// yalnızca event sıfırlandığında (puan 0'landığında) oluşur, sayaç da sıfırlanır.
	if ($claimedChests > $earnedChests) {
		$db->prepare("UPDATE players SET hellevator_chests_collected = 0 WHERE ID = :id")
			->execute([':id' => (int) $playerData['ID']]);
		$claimedChests = 0;
		$playerData['hellevator_chests_collected'] = 0;
	}
	// Ek emniyet (arkadaşın kodunda da var): yukarıdaki UPDATE sessizce başarısız olsa bile
	// alınan sayısı kazanılanı AŞAMAZ → claimable negatife düşmez.
	$claimedChests = max(0, min($earnedChests, $claimedChests));
	$yesterdayChests = $earnedChests; // claim HAVUZU = event boyunca kazanılan toplam
	[$tickets, $ticketTime, $maxTickets, $regenSeconds] = syncHellevatorTickets($db, $playerData, $now);
	$nextTicketAt = 0;
	if ($tickets < $maxTickets) {
		$nextTicketAt = $ticketTime + $regenSeconds;
	}

	$save[0] = max(0, $tickets);
	// Client countdown uses next ticket timestamp, not last regen timestamp.
	$save[1] = max(0, $nextTicketAt);
	// [2] = NextResetDate → ekrandaki "%1 kat geri alinmaya kalan sure" geri sayimi.
	// ⚠️ Delevel'in kendisiyle AYNI kaynaktan gelmeli, yoksa sayac bitiyor ama kat
	//    dusmuyor (D-214 belirtisi). Bkz. `getHellevatorDelevelWindow()`.
	[, $save[2]] = getHellevatorDelevelWindow($now);
	// ★★★★★ [3] = KAT (Level) + "SIRALAMA ODULU ALINDI" BAYRAGI
	// ══════════════════════════════════════════════════════════════════════════════════
	// 2026-07-26 — CLIENT BINARY'SINDEN OKUNDU (tahmin degil, KANIT).
	// Kaynak: res/sfgame3/Build/*.wasm icindeki IL2CPP fonksiyonu
	//   `GroupTournamentResponseHandler_GroupTournamentSave` (funcIdx 100691):
	//
	//     i64.load offset=40      ; = gtsave[3]   (dizi verisi offset 16 + 8*n)
	//     i64.const 9999
	//     i64.gt_s                ; gtsave[3] > 9999 ?
	//     i32.store8 offset=104   ; -> GuildTournament.IsFinalRewardClaimed (1 BYTE / bool)
	//     ...
	//     gtsave[3] >= 10000 ? gtsave[3] - 10000 : gtsave[3]
	//     i64.store offset=80     ; -> GuildTournament.Level  (GERCEK kat)
	//
	// Yani "odul alindi" bayragi AYRI BIR ALAN DEGIL: kata **+10000** eklenerek tasiniyor.
	// Client 10000'i geri cikarip gercek kati gosteriyor.
	//
	// Bu, PandoraSF logunu birebir acikliyor: claim ONCESI gtsave[3]=1, claim SONRASI
	// **10026** = 10000+26 ve o oyuncunun kati image.png'de "Stockwerk 26". Aylarca [6]'ya
	// yazmamizin hicbir etkisi olmamasinin sebebi buydu — [6] bayrak degil, sandik sayaci.
	//
	// NEDEN ONEMLI (client binary, `GuildTournament_get_CanClaimFinalReward` funcIdx 4118):
	//   CanClaimFinalReward = StartTime!=0 && EndTime!=0 && ClaimTime!=0
	//                      && now >= EndTime && now <= ClaimTime
	//                      && Rank>=1 && Rank<=HighestBracketRank
	//                      && !IsFinalRewardClaimed          <- BU BAYRAK
	// ve `GuildTournamentRewardsComponent_UpdateData` (funcIdx 11721):
	//   HideEverything(); if (CanClaimFinalReward) { sandik objesi + animasyon }
	//                     else                     { ShowRewardInfo() }  <- image.png ekrani
	// Ayrica sehirdeki "Collect your reward now!" uyarisi da ayni bayraga bagli:
	//   `TownScreen_TryActivateGuildTournamentClaimReminder` (funcIdx 10185) ve
	//   `TownScreen_GetGuildTournamentClaimStatusText` (funcIdx 18002) -> CanClaimFinalReward.
	// => Tek bu satir UC belirtiyi birden cozuyor.
	//
	// UYARI: ClaimTime (gttime 4. alan) OYNANMAZ. `IsInClaimPhase` TRUE kalmali, yoksa
	//   Hellevator komple erisilemez olur (kullanici bildirdi). Odul fazi 14 gun ACIK kalir.
	// UYARI: sunucu tarafinda [3]'u okuyan hicbir yer yok (grep ile dogrulandi).
	[$__frStatus] = getHellevatorFinalRewardStatusCached($db, (int) ($playerData['ID'] ?? 0), $now);
	// ★★★★★ KATILMAMIS OYUNCU ICIN KAT = 0  (2026-07-28, D-115)
	// ══════════════════════════════════════════════════════════════════════════════════
	// Client: `GuildTournament_get_Joined` (wasm funcIdx 100304) = **Level > 0**, ve
	// Level bu alandan (gtsave[3]) yaziliyor (yukaridaki `i64.store offset=80` kaniti).
	// `TownScreen_ActivateGuildTournamentReminder` (funcIdx 10189) ILK IS olarak
	// `Level > 0` ise HICBIR SEY YAPMADAN cikiyor. Yani:
	//     kat >= 1  ⇒  "zaten katildi"  ⇒  sehirdeki "HELLEVATOR ACILDI!" hatirlatmasi
	//                  ve portal intro ekrani (BETRETEN) **asla** gosterilmez.
	// Biz burada hep `hellevator + 1` (yani en az 1) gonderiyorduk ⇒ iki ekran da
	// hicbir oyuncuda cikmadi. Belirti kullanicidan geldi, kok neden client
	// ikilisinden okundu (tahmin degil).
	//
	// ⚠️ SADECE bu alan 0 olur. `hellevator` ilerlemesi, `$save[7]` (best) ve
	//    `$save[30]` DOKUNULMADAN kalir — katilim bir GORUNURLUK durumu, ilerleme sifirlamasi degil.
	// ⚠️ +10000 bayragi katilmamis oyuncuda ANLAMSIZ (odul alinmis olamaz) ama yine de
	//    korunuyor: eski bir event'in odulunu bekleyen oyuncu yeni event'e katilmamisken
	//    de bayragi tasimali, yoksa "odul zaten alindi" ekrani kaybolur.
	// ⚠️ Bayraga TEK BASINA guvenilmiyor: ilerlemesi olan oyuncu her hâlükârda
	//    katilmis sayilir. Boylece bayrak ile gercek durum ASLA celisemez
	//    (bayrak yazilamadi / eski kayit / elle mudahale → yine dogru davranir).
	$__joined = ((int) ($playerData['hellevator_joined'] ?? 0) === 1)
		|| ((int) ($playerData['hellevator'] ?? 0) > 0)
		|| ((int) ($playerData['hellevator_points'] ?? 0) > 0);
	$save[3] = ($__joined ? $floor : 0) + (($__frStatus === 2) ? 10000 : 0);
	$save[4] = max(0, $pointsTotal); // TOPLAM HELL TOKENS — sağ üstteki pentagram göstergesi (sandık sayısı DEĞİL; 0 yapınca "puan 0 gözüküyor" bug'ı çıkmıştı)
	$save[5] = ($lastFight > 0) ? $lastFight : $now;
	// ★★★ [6] ve [7] — 2026-07-26'da CLIENT MODELİNDEN DÜZELTİLDİ (Faz 10 · N3a/N3c/N3d).
	//
	// KÖK NEDEN: `gtsave` = client'ın `Common.Models.GuildTournament` modelindeki YAZILABİLİR
	// property'lerin TANIM SIRASI (metadata: `scratchpad/il2cpp_meta.php`). Sıra:
	//   [0]Tickets [1]NextTicketDate [2]NextResetDate [3]Level [4]Points [5]StartContributingDate
	//   [6]IsFinalRewardClaimed [7]FinalRewardPlayerLevel [8..22]SnackPurchaseData×3
	//   [23..26]ActiveSnack [27]PointsToday [28]ClaimedDailyRewardLevel [29]PointsYesterday
	//   [30]LevelStartToday [31]ClaimedDailyRewardLevelYesterday   → TOPLAM 32 = dizimizin boyu.
	// Eşleme dört bağımsız noktadan doğrulandı: [0]=bilet, [4]=toplam jeton, [8..22]=merchant (3×5),
	// [23..26]=aktif snack — hepsi zaten oyun-içi kanıtlanmıştı.
	//
	// ÖNCEDEN [6]'ya `$earnedChests` yazılıyordu → client bunu **IsFinalRewardClaimed** diye okuyordu:
	//   · event AÇIKKEN zararsızdı (final ödül yok),
	//   · event KAPANINCA `clearHellevatorProgress()` puanları sıfırlıyor → earned=0 → bayrak hep 0
	//     → ödül alınmış olsa bile client "daha alınmadı" sanıyor: **sandık animasyonu her girişte
	//     yeniden oynuyor** ve "Reward already claimed" (dil anahtarı `gt_claimed_reward`) ekranı
	//     hiç çıkmıyordu. Kullanıcının gönderdiği PandoraSF ekran görüntüsündeki hedef durum budur.
	// [7]'de `best floor` vardı; client bu alanı ödül tutarlarını ÖLÇEKLEMEK için kullanıyor
	//   (`gt_reward_info` = "The reward depends on your guild's rank and scales with your level").
	//
	// ⚠️ `$earnedChests` KAYBOLMADI: paket alanı değil, iç veri. Onu okuyan üç yer artık bu global'i
	// ⛔ 2026-07-26 GERİ ALINDI: `[6]=IsFinalRewardClaimed / [7]=oyuncu seviyesi` denemesi
	//    oyun-içi HİÇBİR ŞEYİ değiştirmedi. `$hellevatorSaveProbe='all:1'` ile 32 alanın
	//    tamamı 1 gönderildi ve sandık yine geldi ⇒ bayrak gtsave'de DEĞİL (eleme kanıtı).
	//    Alanlar eski anlamlarına döndürüldü; yukarıdaki eşleme notu bilgi olarak duruyor.
	// ⛔⛔ 2026-07-26 (SON KARAR — PandoraSF logu ile KESİN olarak elendi):
	//    [6] `IsFinalRewardClaimed` DEĞİLDİR. Faza göre iki iş yapma denemesi de kaldırıldı.
	//
	//    KANIT (`WICHTIG HELLEVATOR FERTIG PANDORA.txt` + `hellevatshitlogagain.txt`):
	//      · Event AÇIKKEN PandoraSF'in beş ayrı gtsave örneğinde de [6] = 0 —
	//        oysa lonca o sırada sandık kazanıyordu ⇒ [6] "kazanılan sandık" da değil.
	//      · `act:GroupTournamentClaim` (= `GroupTournamentClaimRequest`, sıralama ödülü
	//        claim'i) SONRASI [6] 0 → 12 oluyor; 12, o loncanın "earned chests" sayısı
	//        (`gtdailyreward:11/12`) ile birebir aynı ⇒ [6] bir SANDIK SAYACI.
	//      · Aynı claim'de `gttime` HİÇ değişmiyor, [3]/[30] 1 → 10026 (puan) oluyor.
	//
	//    "Alındı" bilgisi gtsave'de TAŞINMIYOR. Client onu `gttime`'ın 4. alanından
	//    (ClaimTime) türetiyor → bkz. `appendHellevatorStatePackets()` içindeki
	//    `$playerVisibilityEnd = $gtEnd` bloğu. [6] tekrar SADECE sandık sayısıdır;
	//    aşağıdaki `$__nextIdx = $gtSave[6]` ("Next chest") de bunu bekliyor.
	$save[6] = $earnedChests; // EARNED (kazanılan) — "Next chest" bunu kullanıyor
	$save[7] = max(1, $best);
	// KUYRUK (27-31) PandoraSF taze/claim-edilmemiş Poll'una hizalandı. ÖNCE: 27=pointsTotal, 28=pointsToday(4539), 29/30=dailyGoal(6000), 31=20.
	// KRİTİK: field 28 = KÜMÜLATİF açılan sandık sayısı. 4539 gönderince client min(4539,50)=50 → 17 gold+17 fortress+16 blacksmith TÜMÜNÜ "claimed" gösterip "Max reached today" veriyordu.
	$save[27] = 1;
	// ★★ KAPANIŞ SONRASI ÖDÜL PENCERESİ (kullanıcı bildirimi 2026-07-21):
	//    Event kapanınca `clearHellevatorProgress()` puanları sıfırlıyor → yukarıdaki
	//    $earnedChests/$claimedChests İKİSİ DE 0 oluyor. Oyuncunun hak ettiği sandıklar
	//    `hellevator_pending_from/to`'ya alınmış olsa bile client claimable=0 görüyordu:
	//    **"Rewards ekranı boş geliyor ve ödül verilmiyor"** şikâyetinin kalan yarısı buydu.
	//    (Diğer yarısı — ödemenin hiç yapılmaması — D-55'te çözülmüştü.)
	//    Bekleyen aralık varsa client'a ONU gösteriyoruz; claim'e basınca
	//    `payoutHellevatorPendingChests()` tam bu aralığı ödüyor → ekran ve ödeme UYUMLU.
	$__pendFrom = max(0, (int) ($playerData['hellevator_pending_from'] ?? 0));
	$__pendTo   = max(0, (int) ($playerData['hellevator_pending_to'] ?? 0));
	if ($__pendTo > $__pendFrom) {
		$claimedChests   = $__pendFrom;
		$yesterdayChests = $__pendTo;
	}
	$save[28] = $claimedChests; // COLLECTED — client bunu "Already collected today: %1" olarak gösteriyor (ekranla kanıtlandı)
	$save[29] = $yesterdayChests; // DÜN kazanılan (bugün claim edilebilir) → claimable = field29 - field28
	// TİP BAŞINA CLAIMABLE (dün kazanılıp bugün alınmamış): ikon altındaki sayılar + tooltip "Claimable: %2".
	// PandoraSF'de 23-26 hep 0 ve onların claimable'ı da 0'dı → uyumlu aday. Shop bloğu 23-26'yı sıfırlıyor ama burası SONRA çalışıyor.
	$__cbt = [0, 0, 0];
	for ($__i = $claimedChests; $__i < $yesterdayChests; $__i++) { $__cbt[$__i % 3]++; }
	// ⚠️ ARTIK gtsave[23..26]'ya YAZILMIYOR — orası AKTİF SNACK'e ait (client sınıf sırası + PandoraSF
	// satın alma logu ile doğrulandı). Claimable client'a zaten gtdailyreward'ın 2/3/4 pozisyonlarından
	// gidiyor (GuildTournamentDailyReward.GoldChests/FortressChests/BlackSmithChests).
	$GLOBALS['__hellClaimableByType'] = $__cbt;
	$GLOBALS['__hellClaimableTotal'] = max(0, $yesterdayChests - $claimedChests);
	// ★★★★★ [30] = LevelStartToday — "BUGUN HANGI KATA CEKILDIN" BILDIRIMI
	// ══════════════════════════════════════════════════════════════════════════════════
	// ⚠️ ESKI DEGER `max(1, $floor)` IDI ve yorumu bir TAHMINDI ("~ kat/floor").
	//    Bu yuzden alan HER ISTEKTE sifirdan farkli gidiyordu. Client icin bu
	//    "oyuncunun ALINMAMIS bir gunluk yukselme bildirimi var" demek.
	//
	// CLIENT KANITI (wasm, iki ayri kullanim yeri — tahmin yok):
	//   · Ayrıştırıcı `GroupTournamentResponseHandler_GroupTournamentSave`:
	//         i64.load offset=256   ; = gtsave[30]   (dizi verisi 16 + 8*30)
	//         i64.store offset=184  ; -> GuildTournament.LevelStartToday
	//   · `GuildTournamentDailyScreen_OnOpenScreen`:
	//         @184 -> LocaExtensions_ToNumberString -> `gt_daily_text` %1
	//         ("You have been pulled up to floor %1. Into battle!")
	//     ⇒ alan bir SAYI DEGIL, BEKLEYEN BILDIRIMIN degeri.
	//   · `GuildTournamentInteractionFrameScreen_OnOpenScreen` (funcIdx 100426):
	//         @184 != 0  -> br_if  (CIK)
	//         !IsActive  -> br_if  (CIK)
	//         @80  <= 0  -> br_if  (CIK)   ; Level, yani katilmamis oyuncu
	//         @88  != 0  -> br_if  (CIK)   ; = gtsave[4] toplam jeton
	//         -> OpenInfoCommand(...)      ; **i3.png — HELLEVATOR BILGI EKRANI**
	//
	// ⇒ Biz [30]'a hep >= 1 gonderdigimiz icin ILK KAPI daima kapaliydi:
	//    **i3 bilgi ekrani hicbir oyuncuda, hicbir zaman acilamiyordu.**
	//    (i1/i2'nin sebebi AYRIYDI — o [3]/Level idi, bkz. yukarisi.)
	//
	// DOGRU DAVRANIS: bekleyen bir "yukari cekildin" bildirimi YOKSA **0**.
	//    · i3, katildiktan sonraki ILK acilista cikar (Level>0 && jeton==0),
	//    · surekli yanlis "%1. kata cekildin" durumu ortadan kalkar.
	// ✅ 2026-08-15: ARTIK SABIT 0 DEGIL. Gunluk 20 kat geri alma yazildi
	//    (`applyHellevatorDailyDelevel`) ve bildirim `hellevator_delevel_notice`
	//    kolonunda tutuluyor: delevel aninda yeni kat yazilir, oyuncunun o gunku
	//    ILK dovusunde `clearHellevatorDelevelNotice()` ile 0'lanir.
	//    Delevel gerceklesmeyen oyuncuda kolon 0 → eski davranis AYNEN korunur,
	//    yani i3 bilgi ekrani hala aciliyor.
	$save[30] = max(0, (int) ($playerData['hellevator_delevel_notice'] ?? 0));
	$save[31] = 0;

	$encoded = json_encode($save, JSON_NUMERIC_CHECK);
	if (is_string($encoded) && $encoded !== $raw) {
		$update = $db->prepare("UPDATE players SET hellevator_save = :save WHERE ID = :ID");
		$ID = (int) $playerData['ID'];
		$update->bindParam(':save', $encoded, PDO::PARAM_STR);
		$update->bindParam(':ID', $ID, PDO::PARAM_INT);
		$update->execute();
	}

	return $save;
}

/**
 * Hell Token Campaign — event İÇİ sandık claim'i (GroupTournamentClaim, event AÇIKKEN).
 * Kazanılan (earned=field28) - claim edilen (field6) kadar sandığı açar, tipine göre ödül verir:
 *   tip 0 = Gold Chest → altın (silver), tip 1 = Fortress Chest → odun+taş, tip 2 = Blacksmith Chest → metal+arcane.
 * Ödül eşikle ölçeklenir; çarpanlar settings ile ayarlanabilir. Günde en çok 50 sandık (earned zaten cap 50).
 */
/**
 * Belirli bir sandık ARALIĞININ [from, to) ödüllerini hesaplar.
 *
 * ★ Neden ayrı fonksiyon: aynı hesap İKİ yerden kullanılıyor —
 *   (1) event AÇIKKEN normal sandık claim'i, (2) event KAPANDIKTAN sonra
 *   biriken sandıkların tek seferde ödenmesi. Kopyalanırsa ikisi zamanla ayrışır.
 *
 * ★ Ödül TÜRÜ indeksin %3'üne bağlı (0=Gold, 1=Fortress, 2=Blacksmith) — bu yüzden
 *   "kaç sandık" değil, HANGİ ARALIK bilgisi taşınmak zorunda.
 *
 * @return array{gold:int,wood:int,stone:int,metal:int,arcane:int,c0:int,c1:int,c2:int}
 */
function computeHellevatorChestRewards(int $from, int $to): array
{
	$thresholds = getHellevatorChestThresholds();
	// Ödül çarpanları (ekonomiyi bozmayacak taban; settings.php ile ayarlanabilir):
	$goldMult = (float) ($GLOBALS['hellevatorChestGoldMult'] ?? 20);   // Gold Chest: eşik × 20
	$resMult  = (float) ($GLOBALS['hellevatorChestResMult'] ?? 3);     // Fortress: eşik × 3 (odun ve taş ayrı ayrı)
	$bsDiv    = max(1.0, (float) ($GLOBALS['hellevatorChestBlacksmithDiv'] ?? 10)); // Blacksmith: eşik ÷ 10

	$gold = 0; $wood = 0; $stone = 0; $metal = 0; $arcane = 0;
	$cnt = [0, 0, 0];
	for ($i = max(0, $from); $i < $to; $i++) {
		$t = (int) ($thresholds[$i] ?? 0);
		if ($t <= 0) { continue; }
		$cnt[$i % 3]++;
		switch ($i % 3) {
			case 0:  $gold += (int) round($t * $goldMult); break;
			case 1:  $wood += (int) round($t * $resMult); $stone += (int) round($t * $resMult); break;
			default: $metal += max(1, (int) round($t / $bsDiv)); $arcane += max(1, (int) round($t / $bsDiv)); break;
		}
	}
	return ['gold' => $gold, 'wood' => $wood, 'stone' => $stone, 'metal' => $metal, 'arcane' => $arcane,
		'c0' => $cnt[0], 'c1' => $cnt[1], 'c2' => $cnt[2]];
}

function applyHellevatorChestClaim(PDO $db, array $playerData, int $now, array &$ret): array
{
	$playerID = (int) ($playerData['ID'] ?? 0);
	if ($playerID <= 0) {
		return $playerData;
	}
	$save = buildAndStorePlayerHellevatorSave($db, $playerData, $now);
	// ORİJİNAL MEKANİK: DÜN kazanılan sandıklar BUGÜN claim edilir (gün dönümünü buildAndStore zaten yaptı).
	$earned = max(0, (int) ($save[29] ?? 0));  // dün kazanılan (claim edilebilir havuz)
	$claimed = max(0, (int) ($save[28] ?? 0)); // bugün alınan
	if ($earned - $claimed <= 0) {
		$ret[] = "chest.r:Success:"; // claim edilecek sandık yok
		return $playerData;
	}

	$__r = computeHellevatorChestRewards($claimed, $earned);
	$gold = $__r['gold']; $wood = $__r['wood']; $stone = $__r['stone'];
	$metal = $__r['metal']; $arcane = $__r['arcane'];

	// Reward popup için az önce alınanı taşı: hem TİP BAŞINA SAYI ("EARNED CHESTS") hem İÇERİK ("CONTENT").
	$GLOBALS['__hellLastClaim'] = ['g' => $gold * 100, 'w' => $wood, 's' => $stone, 'm' => $metal, 'a' => $arcane,
		'c0' => $__r['c0'], 'c1' => $__r['c1'], 'c2' => $__r['c2']];

	if ($gold > 0) {
		// DİKKAT: oyunun `silver` kolonu ALTINI ×100 tutuyor (2700 silver = ekranda 27 altın).
		// ×100 olmadan ödüller ekranda 100 kat küçük görünüyordu (600.000 silver → sadece 6.000 altın).
		$st = $db->prepare("UPDATE players SET silver = silver + :g WHERE ID = :id");
		$st->execute([':g' => $gold * 100, ':id' => $playerID]);
	}
	if ($wood > 0 || $stone > 0) {
		$st = $db->prepare("UPDATE fortress SET wood = wood + :w, stone = stone + :s WHERE owner = :id");
		$st->execute([':w' => $wood, ':s' => $stone, ':id' => $playerID]);
	}
	if ($metal > 0 || $arcane > 0) {
		$newBS = applyHellevatorBlacksmithReward((string) ($playerData['blacksmith'] ?? '0/0/0/0'), $metal, $arcane);
		$st = $db->prepare("UPDATE players SET blacksmith = :bs WHERE ID = :id");
		$st->execute([':bs' => $newBS, ':id' => $playerID]);
		$playerData['blacksmith'] = $newBS;
	}

	// Sandıkların TAMAMI alındı → alınan = kazanılan (kalıcı DB kolonu + gtsave field 28).
	$save[28] = $earned;
	$stCol = $db->prepare("UPDATE players SET hellevator_chests_collected = :c, hellevator_chests_day = :d WHERE ID = :id");
	$stCol->execute([':c' => $earned, ':d' => (int) date('Ymd', $now), ':id' => $playerID]);
	$playerData['hellevator_chests_collected'] = $earned;

	// ★ KAPANIŞ SONRASI: bu claim BEKLEYEN aralıktan ödendiyse aralığı KAPAT.
	//   buildAndStorePlayerHellevatorSave kapanış sonrası field 28/29'a bekleyen aralığı
	//   yazıyor; temizlenmezse oyuncu aynı sandıkları TEKRAR TEKRAR alabilirdi.
	//   `payoutHellevatorPendingChests()` de aynı aralığı kapatıyor → hangisi önce çalışırsa
	//   diğeri boş bulur, çifte ödeme imkânsız.
	if ((int) ($playerData['hellevator_pending_to'] ?? 0) > (int) ($playerData['hellevator_pending_from'] ?? 0)) {
		$db->prepare("UPDATE players SET hellevator_pending_from = 0, hellevator_pending_to = 0 WHERE ID = :id")
			->execute([':id' => $playerID]);
		$playerData['hellevator_pending_from'] = 0;
		$playerData['hellevator_pending_to'] = 0;
	}
	$encoded = json_encode($save, JSON_NUMERIC_CHECK);
	if (is_string($encoded)) {
		$st = $db->prepare("UPDATE players SET hellevator_save = :save WHERE ID = :id");
		$st->execute([':save' => $encoded, ':id' => $playerID]);
		$playerData['hellevator_save'] = $encoded;
	}

	// Ödül ekranı paketi (pendingrewardressources: type/amount; 4=gold, 9=metal, 8=arcane teyitli; 5=wood,6=stone tahmini).
	$pairs = [];
	if ($gold > 0)   { $pairs[] = "4/$gold"; }
	if ($wood > 0)   { $pairs[] = "5/$wood"; }
	if ($stone > 0)  { $pairs[] = "6/$stone"; }
	if ($metal > 0)  { $pairs[] = "9/$metal"; }
	if ($arcane > 0) { $pairs[] = "8/$arcane"; }
	if (!empty($pairs)) {
		$ret[] = "pendingrewardressources:" . implode("/", $pairs);
	}
	$ret[] = "chest.r:Success:";
	return $playerData;
}

function extractHellevatorSearch(array $args): string
{
	// Disable implicit filtering from generic args.
	// Only explicit "search=<name>" style filters should narrow ranking lists.
	foreach ($args as $arg) {
		$txt = trim((string) $arg);
		if ($txt === '' || stripos($txt, 'search=') !== 0) {
			continue;
		}
		$value = trim(substr($txt, 7));
		if ($value === '' || is_numeric($value) || strlen($value) < 2) {
			continue;
		}
		return substr($value, 0, 26);
	}
	return '';
}

function extractHellevatorGuildSearch(array $args): string
{
	// Only explicit search= filters are safe across different GT actions.
	// Implicit arg[1] parsing caused accidental empty ranking pages.
	return extractHellevatorSearch($args);
}

function parseHellevatorRankWindow(array $args): array
{
	$centerRank = (isset($args[0]) && is_numeric($args[0])) ? max(0, (int) $args[0]) : 0;
	$before = (isset($args[2]) && is_numeric($args[2])) ? max(0, (int) $args[2]) : 15;
	$after = (isset($args[3]) && is_numeric($args[3])) ? max(0, (int) $args[3]) : 15;

	$limit = max(1, min(200, $before + $after + 1));
	$offset = ($centerRank > 0) ? max(0, $centerRank - $before - 1) : 0;
	return [$offset, $limit];
}

function buildHellevatorPlayerRankList(PDO $db, string $search = ''): array
{
	/* ★ 2026-08-15 — `hellevator` (ANLIK kat) yerine `hellevator_best` (EN IYI kat).
	   Gunluk 20 kat geri alma yazildiktan sonra anlik kat her gece 20 dusuyor;
	   eskisi gibi ona gore siralasak jetonu esit iki oyuncunun sirasi her gun
	   yer degistirir ve "Floor" kolonu gunde bir 20 kat geri sayardi.
	   `hellevator_best` GREATEST(...) ile yazildigi icin ASLA azalmaz ve zaten
	   1 TABANLI (bkz. ensureHellevatorSchema: `GREATEST(best, hellevator + 1)`),
	   o yuzden burada `+1` YOK. Istemcinin `gt_best_floor` = "Best %1" etiketi de
	   tam bu degeri bekliyor. Birincil sira olcutu her zaman jeton. */
	$sql = "SELECT ID, name, lvl, hellevator_best, hellevator_points FROM players WHERE (hellevator_points > 0 OR hellevator > 0)";
	$params = [];
	if ($search !== '') {
		$sql .= " AND name LIKE :search";
		$params[':search'] = $search . '%';
	}
	$sql .= " ORDER BY hellevator_points DESC, hellevator_best DESC, ID ASC LIMIT 200";
	$qry = $db->prepare($sql);
	$qry->execute($params);

	$list = [];
	$rank = 1;
	foreach ($qry->fetchAll(PDO::FETCH_ASSOC) as $row) {
		$floor = max(1, (int) $row['hellevator_best']);
		$points = max(0, (int) $row['hellevator_points']);
		$list[] = $rank . "," . $row['name'] . "," . (int) $row['lvl'] . "," . $floor . "," . $points;
		$rank++;
	}
	return $list;
}

function buildHellevatorOwnGuildMemberList(PDO $db, int $guildID, string $search = ''): array
{
	if ($guildID <= 0) {
		return [];
	}

	// ★ 2026-08-15 — oyuncu siralamasiyla ayni gerekce: anlik kat degil EN IYI kat.
	$sql = "SELECT ID, name, lvl, hellevator_best, hellevator_points FROM players WHERE guild = :guild";
	$params = [':guild' => $guildID];
	if ($search !== '') {
		$sql .= " AND name LIKE :search";
		$params[':search'] = $search . '%';
	}
	$sql .= " ORDER BY hellevator_points DESC, hellevator_best DESC, lvl DESC, ID ASC LIMIT 200";
	$qry = $db->prepare($sql);
	$qry->execute($params);

	$list = [];
	$rank = 1;
	foreach ($qry->fetchAll(PDO::FETCH_ASSOC) as $row) {
		$floor = max(1, (int) $row['hellevator_best']);
		$points = max(0, (int) $row['hellevator_points']);
		$list[] = $rank . "," . $row['name'] . "," . (int) $row['lvl'] . "," . $floor . "," . $points;
		$rank++;
	}
	return $list;
}

function buildHellevatorOwnGuildInternalList(PDO $db, int $guildID, string $search = ''): array
{
	if ($guildID <= 0) {
		return [];
	}

	$sql = "SELECT ID, name, lvl, hellevator, hellevator_best, hellevator_points, hellevator_last_fight, guild_rank
		FROM players
		WHERE guild = :guild";
	$params = [':guild' => $guildID];
	if ($search !== '') {
		$sql .= " AND name LIKE :search";
		$params[':search'] = $search . '%';
	}
	$sql .= " ORDER BY guild_rank ASC, lvl DESC, ID ASC LIMIT 200";
	$qry = $db->prepare($sql);
	$qry->execute($params);

	$list = [];
	$maxLevels = getHellevatorMaxLevels();
	foreach ($qry->fetchAll(PDO::FETCH_ASSOC) as $row) {
		$progress = max(0, min($maxLevels - 1, (int) $row['hellevator']));
		$points = max(0, (int) $row['hellevator_points']);
		$lastFight = max(0, (int) $row['hellevator_last_fight']);

		$currentFloor = 0;
		$bestFloor = 0;
		if ($points > 0 || $progress > 0 || $lastFight > 0) {
			$currentFloor = $progress + 1;
			$bestFloor = min($maxLevels, max($currentFloor, (int) $row['hellevator_best']));
		}

		// id,points,lastFight,name,lvl,best,current,0,
		$list[] = (int) $row['ID'] . "," . $points . "," . $lastFight . "," . $row['name'] . "," . (int) $row['lvl'] . "," . $bestFloor . "," . $currentFloor . ",0,";
	}
	return $list;
}

function buildHellevatorGuildRankList(PDO $db, string $search = ''): array
{
	$sql = "SELECT g.ID, g.name,
			COALESCE((SELECT p2.name FROM players p2 WHERE p2.guild = g.ID AND p2.guild_rank = 1 ORDER BY p2.ID ASC LIMIT 1), '') AS leader,
			(SELECT COUNT(*) FROM players p3 WHERE p3.guild = g.ID) AS members,
			COALESCE(SUM(p.hellevator_points), 0) AS points,
			COALESCE(MAX(p.hellevator_best), 0) AS max_hellevator
		FROM guilds g
		LEFT JOIN players p ON p.guild = g.ID";
	$params = [];
	if ($search !== '') {
		$sql .= " WHERE g.name LIKE :search";
		$params[':search'] = $search . '%';
	}
	/* ⚠️ ESIK 0 DEGIL 1 (2026-08-15): `hellevator` 0 TABANLIYDI, `hellevator_best`
	   1 TABANLI ve VARSAYILANI 1. Esik 0'da birakilsaydi Hellevator'a hic girmemis
	   HER lonca siralamaya dolardi. `> 1` = "en az bir uye kat 2'ye ulasti". */
	$sql .= " GROUP BY g.ID
		HAVING points > 0 OR max_hellevator > 1
		ORDER BY points DESC, max_hellevator DESC, g.ID ASC
		LIMIT 200";

	$qry = $db->prepare($sql);
	$qry->execute($params);

	$list = [];
	$rank = 1;
	foreach ($qry->fetchAll(PDO::FETCH_ASSOC) as $row) {
		// `hellevator_best` ZATEN 1 tabanli → eski `+1` KALDIRILDI (yoksa kat 1 fazla gorunur).
		$list[] = $rank . "," . $row['name'] . "," . $row['leader'] . "," . (int) $row['members'] . "," . (int) $row['points'] . "," . max(1, (int) $row['max_hellevator']);
		$rank++;
	}
	return $list;
}

function countHellevatorGuildRankList(PDO $db, string $search = ''): int
{
	$sql = "SELECT COUNT(*) AS c FROM (
		SELECT g.ID
		FROM guilds g
		LEFT JOIN players p ON p.guild = g.ID";
	$params = [];
	if ($search !== '') {
		$sql .= " WHERE g.name LIKE :search";
		$params[':search'] = $search . '%';
	}
	// ⚠️ Esik `buildHellevatorGuildRankList` ile AYNI olmak zorunda (best 1 tabanli → > 1).
	$sql .= " GROUP BY g.ID
		HAVING COALESCE(SUM(p.hellevator_points), 0) > 0 OR COALESCE(MAX(p.hellevator_best), 0) > 1
	) AS ranked";
	$qry = $db->prepare($sql);
	$qry->execute($params);
	return max(0, (int) $qry->fetchColumn());
}

function buildHellevatorGuildRankPage(PDO $db, string $search = '', int $offset = 0, int $limit = 31): array
{
	$offset = max(0, $offset);
	$limit = max(1, min(200, $limit));

	$sql = "SELECT g.ID, g.name,
			COALESCE(SUM(p.hellevator_points), 0) AS points,
			COALESCE(MAX(p.hellevator_best), 0) AS max_hellevator
		FROM guilds g
		LEFT JOIN players p ON p.guild = g.ID";
	$params = [];
	if ($search !== '') {
		$sql .= " WHERE g.name LIKE :search";
		$params[':search'] = $search . '%';
	}
	// ⚠️ Esik/siralama `buildHellevatorGuildRankList` + `countHellevatorGuildRankList`
	//    ile BIREBIR ayni: ucu ayrisirsa sayfalama kayar (D-15 dersi).
	$sql .= " GROUP BY g.ID
		HAVING points > 0 OR max_hellevator > 1
		ORDER BY points DESC, max_hellevator DESC, g.ID ASC
		LIMIT " . $offset . ", " . $limit;

	$qry = $db->prepare($sql);
	foreach ($params as $k => $v) {
		$qry->bindValue($k, $v, PDO::PARAM_STR);
	}
	$qry->execute();

	$list = [];
	$rank = $offset + 1;
	foreach ($qry->fetchAll(PDO::FETCH_ASSOC) as $row) {
		// rank,name,points
		$list[] = $rank . "," . $row['name'] . "," . (int) $row['points'];
		$rank++;
	}
	return $list;
}



/**
 * Bir ödül diliminin (bracket 1..25) ham ödül gövdesini döndürür: `"16/0/1/8/1/47040/…"`.
 *
 * ★ TEK KAYNAK (2026-07-26): aynı ayrıştırma İKİ yerde gerekiyordu —
 *   (1) `tryClaimHellevatorFinalReward()` (ödülü GERÇEKTEN veren yer)
 *   (2) `appendHellevatorStatePackets()` (kapanış ekranındaki "GEWINN" listesi = `gtreward`)
 *   İkisi ayrı ayrıştırılırsa "ekranda görünen ≠ verilen" hatası kaçınılmaz olur (D-15 dersi).
 *
 * @return string bulunamazsa boş dizge
 */
function getHellevatorBracketRewardPayload(int $bracket): string
{
	if ($bracket <= 0) {
		return '';
	}
	foreach (explode(",", buildHellevatorPreviewRewardList()) as $entry) {
		$entry = trim($entry);
		if ($entry === '') {
			continue;
		}
		$parts = explode(":", $entry, 2);
		if (count($parts) < 2) {
			continue;
		}
		if ((int) $parts[0] === $bracket) {
			return trim($parts[1], "/ \t\n\r\0\x0B");
		}
	}
	return '';
}

function buildHellevatorPreviewRewardList(): string
{
	static $payload = null;
	if ($payload !== null) {
		return $payload;
	}

	// Compatibility payload matching the older private-server client format (25 reward brackets).
	$payload = "1:17/0/1/16/0/1/8/1/72000/9/1/96000/4/1/4500000/,"
		. "2:18/0/1/16/0/1/8/1/60000/9/1/84000/4/1/4050000/,"
		. "3:19/0/1/16/0/1/8/1/48000/9/1/72000/4/1/3825000/,"
		. "4:16/0/1/8/1/47040/9/1/70560/4/1/3532500/,"
		. "5:16/0/1/8/1/46080/9/1/69120/4/1/3465000/,"
		. "6:16/0/1/8/1/45120/9/1/67680/4/1/3397500/,"
		. "7:16/0/1/8/1/44160/9/1/66240/4/1/3330000/,"
		. "8:16/0/1/8/1/43200/9/1/64800/4/1/3262500/,"
		. "9:16/0/1/8/1/42240/9/1/63360/4/1/3195000/,"
		. "10:16/0/1/8/1/41280/9/1/61920/4/1/3195000/,"
		. "11:16/0/1/8/1/40320/9/1/60480/4/1/3127500/,"
		. "12:16/0/1/8/1/39360/9/1/59040/4/1/3127500/,"
		. "13:16/0/1/8/1/38400/9/1/57600/4/1/3060000/,"
		. "14:16/0/1/8/1/37440/9/1/56160/4/1/3060000/,"
		. "15:16/0/1/8/1/36480/9/1/54720/4/1/2992500/,"
		. "16:16/0/1/8/1/35520/9/1/53280/4/1/2970000/,"
		. "17:8/1/34560/9/1/51840/4/1/2925000/,"
		. "18:8/1/33600/9/1/50400/4/1/2902500/,"
		. "19:4/1/2857500/,"
		. "20:4/1/2790000/,"
		. "21:4/1/2722500/,"
		. "22:4/1/2655000/,"
		. "23:4/1/2587500/,"
		. "24:4/1/2520000/,"
		. "25:4/1/2452500/";
	return $payload;
}

function getHellevatorBracketThresholds(int $maxRank): array
{
	$effectiveMax = max(113, $maxRank);
	$list = [1, 2, 3];
	$end = 8;
	for ($i = 4; $i <= 24; $i++) {
		$list[] = min($end, $effectiveMax);
		$end += 5;
	}
	$list[] = $effectiveMax;
	$prev = 0;
	for ($i = 0; $i < count($list); $i++) {
		$curr = (int) $list[$i];
		if ($curr < $prev) {
			$curr = $prev;
		}
		$list[$i] = min($effectiveMax, $curr);
		$prev = (int) $list[$i];
	}
	return $list;
}

/**
 * `gtbracketlist` paketi — client bu listeyi **DİLİM BOYUTLARI** olarak okuyor.
 *
 * ★★ OYUN-İÇİ KANIT (2026-07-26, kullanıcı ekran görüntüsü "HELLEVATOR REWARDS"):
 *    `1/2/3/8/13/…` gönderdik; client ekranda **"Rewards Rank 1 · 2-3 · 4-6 · 7-14 · 15-27"**
 *    gösterdi. Bunlar bizim değerlerimizin KÜMÜLATİF TOPLAMLARI (1 · +2 · +3 · +8 · +13)
 *    ⇒ değerler bitiş rütbesi DEĞİL, her dilimin KAÇ RÜTBE kapsadığı.
 *    (Client modelinde `GuildTournamentBracket.Size` getter'ı var — tutarlı.)
 *
 * ⇒ Tablomuz BİTİŞ rütbeleri tutuyor (`getHellevatorBracketThresholds`), o yüzden farka
 *   çevriliyor. Böylece ekrandaki aralıklar sunucunun rütbe→dilim eşlemesiyle BİREBİR olur:
 *   1 · 2 · 3 · 4-8 · 9-13 · … (önceden ekranda yanlış aralıklar görünüyordu).
 */
/**
 * `gtbonus` paketi — `{BonusEffectType}/{BonusEffectPower}` (client modeli alan 49/50).
 *
 * ★ PANDORASF LOGU: `gtbonus:14/18` · `gtbonus:14/12`.
 *   Tip **14** = `gt_snack_14` ("+%1% more weapon damage"); güç, event günü ilerledikçe artan
 *   yüzde (dil dosyası `gt_daily_bonus_effect`: *"All treats have an additional effect of
 *   +%1% more damage which they add to your weapon"* — tutorial: "from the second day onwards").
 *
 * Formül: 1. gün 0, sonraki her gün +`$hellevatorSnackBonusPerDay` (varsayılan 6), tavan 60.
 * (PandoraSF'te 12 ve 18 görüldü = 6'nın katları → 3. ve 4. gün.)
 */
function getHellevatorDailyBonusPower(int $now, ?PDO $db = null): int
{
	[$start, , ] = getHellevatorTiming($now, $db);
	$perDay = max(0, (int) ($GLOBALS['hellevatorSnackBonusPerDay'] ?? 6));
	$cap = max(0, (int) ($GLOBALS['hellevatorSnackBonusCap'] ?? 60));
	$dayIndex = ($start > 0 && $now > $start) ? (int) floor(($now - $start) / 86400) : 0;
	return min($cap, max(0, $dayIndex * $perDay));
}

function getHellevatorDailyBonus(int $now, ?PDO $db = null): string
{
	return '14/' . getHellevatorDailyBonusPower($now, $db);
}

/**
 * `gtbracketlist` — client bu listeyi **DİLİM BOYUTLARI** olarak okur (bitiş rütbesi DEĞİL).
 *
 * ★★ PANDORASF LOG KANITI (2026-07-26, `WICHTIG HELLEVATOR FERTIG PANDORA.txt`):
 *      gtbracketlist:1/1/1/5/5/5/5/5/5/6/6/6/6/6/8/8/8/8/8/9/9/9/9/9/11/
 *    Kümülatif okunduğunda: **1 · 2 · 3 · 4-8 · 9-13 · 14-18 …** — yani her sayı o dilimin
 *    KAÇ RÜTBE kapsadığını söylüyor. (Client modelinde `GuildTournamentBracket.Size` var.)
 *    Bizim tablomuz BİTİŞ rütbesi tuttuğu için farka çevriliyor; böylece ekrandaki aralıklar
 *    `resolveHellevatorBracketByRank()` ile birebir aynı oluyor.
 *
 * ⚠️ Bu, aynı gün bir kez uygulanıp sonra "referansa dönelim" diye geri alınmıştı; PandoraSF
 *    logu geldikten sonra KANITLANDI ve tekrar uygulandı. Masaüstü referansı (arkadaşın
 *    sunucusu) bitiş rütbesi gönderiyor — yani orada da ekran yanlış aralık gösteriyor.
 */
function buildHellevatorBracketList(int $maxRank): string
{
	$sizes = [];
	$prev = 0;
	foreach (getHellevatorBracketThresholds($maxRank) as $end) {
		$end = (int) $end;
		$sizes[] = max(1, $end - $prev);
		$prev = $end;
	}
	return join("/", $sizes) . "/";
}

function resolveHellevatorBracketByRank(int $rank, int $maxRank): array
{
	if ($rank <= 0 || $maxRank <= 0) {
		return [0, 0, 0];
	}
	$thresholds = getHellevatorBracketThresholds($maxRank);
	$start = 1;
	foreach ($thresholds as $idx => $end) {
		$end = max($start, (int) $end);
		if ($rank <= $end) {
			return [$idx + 1, $start, $end];
		}
		$start = $end + 1;
		if ($start > $maxRank) {
			break;
		}
	}
	// If rank is beyond covered thresholds, keep the player in the last non-empty bracket.
	for ($i = count($thresholds) - 1; $i >= 0; $i--) {
		$end = (int) $thresholds[$i];
		$prevEnd = ($i > 0) ? (int) $thresholds[$i - 1] : 0;
		if ($end <= $prevEnd) {
			continue;
		}
		return [$i + 1, $prevEnd + 1, $end];
	}
	return [0, 0, 0];
}

function appendHellevatorRankingPackets(PDO $db, array &$ret, array $playerData, array $args): void
{
	$now = (int) ($GLOBALS["CURRTIME"] ?? time());
	$eventClosed = processHellevatorEventClosure($db, $now);
	if ($eventClosed) {
		$playerID = (int) ($playerData['ID'] ?? 0);
		if ($playerID > 0) {
			$qry = $db->prepare("SELECT * FROM players WHERE ID = :id LIMIT 1");
			$qry->bindValue(':id', $playerID, PDO::PARAM_INT);
			$qry->execute();
			$freshData = $qry->fetch(PDO::FETCH_ASSOC);
			if (is_array($freshData) && count($freshData) > 0) {
				$playerData = $freshData;
			}
		}
	}
	$search = extractHellevatorSearch($args);
	$guildSearch = extractHellevatorGuildSearch($args);
	$playerID = (int) ($playerData['ID'] ?? 0);
	$guildID = (int) ($playerData['guild'] ?? 0);
	[$guildOffset, $guildLimit] = parseHellevatorRankWindow($args);

	$playerList = buildHellevatorPlayerRankList($db, $search);
	$ownGuildList = buildHellevatorOwnGuildMemberList($db, $guildID, $search);
	$internalList = buildHellevatorOwnGuildInternalList($db, $guildID, $search);
	$guildList = buildHellevatorGuildRankList($db, $guildSearch); // legacy full guild packet
	$guildRankMax = countHellevatorGuildRankList($db, $guildSearch);
	$rankDisplayFloor = max(113, (int) ($GLOBALS['hellevatorRankingDisplayMax'] ?? 113));
	$guildRankDisplayMax = max($rankDisplayFloor, $guildRankMax);
	if ($guildRankMax > 0 && $guildOffset >= $guildRankMax) {
		$guildOffset = max(0, $guildRankMax - $guildLimit);
	}
	$guildRankPage = buildHellevatorGuildRankPage($db, $guildSearch, $guildOffset, $guildLimit);

	$playerListCount = count($playerList);
	$ownGuildListCount = count($ownGuildList);
	$internalListCount = count($internalList);
	$guildListCount = count($guildList);
	$guildRankPageCount = count($guildRankPage);
	$playerListTxt = ($playerListCount > 0) ? (join(";", $playerList) . ";") : "";
	$ownGuildListTxt = ($ownGuildListCount > 0) ? (join(";", $ownGuildList) . ";") : "";
	$internalListTxt = ($internalListCount > 0) ? (join(";", $internalList) . ";") : "";
	$guildListTxt = ($guildListCount > 0) ? (join(";", $guildList) . ";") : "";
	$guildRankPageTxt = ($guildRankPageCount > 0) ? (join(";", $guildRankPage) . ";") : "";
	if ($guildRankPageCount <= 0 && $guildListCount > 0) {
		$fallback = [];
		foreach ($guildList as $row) {
			$parts = explode(",", $row);
			if (count($parts) < 5) {
				continue;
			}
			$fallback[] = $parts[0] . "," . $parts[1] . "," . $parts[4];
		}
		if (count($fallback) > 0) {
			$guildRankPage = $fallback;
			$guildRankPageCount = count($guildRankPage);
			$guildRankPageTxt = join(";", $guildRankPage) . ";";
		}
	}
	// ★★★★★ ANLIK GÖRÜNTÜDEN LONCA LİSTESİ KURTARMA — SADECE MEVCUT EVENT (D-75)
	// ══════════════════════════════════════════════════════════════════════════════════
	// Bu blok, canlı sıralama BOŞ kaldığında lonca listesini kapanış anlık görüntüsünden
	// yeniden kuruyor. D-70 ÖNCESİ gerekliydi (puanlar kapanışta siliniyordu → sıralama
	// boşalıyordu). Artık puanlar ödül fazı boyunca duruyor, yani normal yol çalışıyor.
	//
	// BUG (kullanıcı bildirimi 2026-07-26): pencere YOKTU (`MAX(event_end) WHERE <= now`),
	// bu yüzden ESKİ event'in anlık görüntüsü sızıyor ve **hiç puan kasmamış lonca
	// "Rewards Rank 1"de görünüyordu** (`gtranking.r: 1,wqdqdqdq,0;` — puan 0 olmasına rağmen).
	// Aynı sızıntı D-74'te ödül DURUMU için düzeltilmişti; burası listenin kendisi.
	//
	// ÇÖZÜM: hem podyum durumu hem yedek sorgu MEVCUT event'e sabitlendi. Mevcut event'e
	// ait anlık görüntü yoksa liste BOŞ kalır → puansız lonca hiçbir yerde görünmez.
	// ★ D-77: kurtarma YALNIZ ödül fazı SÜRERKEN. Cooldown'a geçilince (D-73 ilerlemeyi
	//   sıfırlar) hiçbir lonca listelenmemeli — sınırda anlık görüntü hâlâ "mevcut event"
	//   sayıldığı için puansız lonca görünmeye devam ediyordu.
	$__rankCfgEnd = 0;
	$__rankInClaim = false;
	if ($eventClosed) {
		[, $__rankCfgEnd] = getHellevatorTiming($now, $db);
		if (isHellevatorLoopEnabled($db)) {
			[, , , $__rankClaimEnd] = getHellevatorCycleWindow($db, $now);
			$__rankInClaim = ($__rankClaimEnd <= 0) || ($now < $__rankClaimEnd);
		} else {
			$__rankInClaim = true; // döngü kapalı → manuel kontrol, eski davranış
		}
	}
	if ($eventClosed && $__rankInClaim && $guildListCount <= 0) {
		$snapshotGuilds = [];
		$state = getHellevatorEventState($db);
		// Podyum yalnız MEVCUT event'in kapanışından geliyorsa geçerli.
		if ((int) ($state['event_end'] ?? 0) >= $__rankCfgEnd) {
			foreach (['guild1', 'guild2', 'guild3'] as $key) {
				$gid = (int) ($state[$key] ?? 0);
				if ($gid > 0 && !in_array($gid, $snapshotGuilds, true)) {
					$snapshotGuilds[] = $gid;
				}
			}
		}
		if (count($snapshotGuilds) <= 0) {
			$latestEventQry = $db->prepare("SELECT MAX(event_end) AS event_end
				FROM hellevator_reward_claims
				WHERE event_end <= :now
				  AND event_end >= :cfg_end");
			$latestEventQry->bindValue(':now', $now, PDO::PARAM_INT);
			$latestEventQry->bindValue(':cfg_end', $__rankCfgEnd, PDO::PARAM_INT);
			$latestEventQry->execute();
			$latestEventEnd = (int) $latestEventQry->fetchColumn();
			if ($latestEventEnd > 0) {
				$guildByPlaceQry = $db->prepare("SELECT p.guild
					FROM hellevator_reward_claims rc
					INNER JOIN players p ON p.ID = rc.player_id
					WHERE rc.event_end = :event_end
					  AND rc.place = :place
					  AND p.guild > 0
					GROUP BY p.guild
					ORDER BY COUNT(*) DESC, p.guild ASC
					LIMIT 1");
				for ($place = 1; $place <= 3; $place++) {
					$guildByPlaceQry->bindValue(':event_end', $latestEventEnd, PDO::PARAM_INT);
					$guildByPlaceQry->bindValue(':place', $place, PDO::PARAM_INT);
					$guildByPlaceQry->execute();
					$gid = (int) $guildByPlaceQry->fetchColumn();
					if ($gid > 0 && !in_array($gid, $snapshotGuilds, true)) {
						$snapshotGuilds[] = $gid;
					}
				}
			}
		}
		if (count($snapshotGuilds) > 0) {
			$guildList = [];
			$guildRankPage = [];
			$guildMetaQry = $db->prepare("SELECT g.name,
					COALESCE((SELECT p2.name FROM players p2 WHERE p2.guild = g.ID AND p2.guild_rank = 1 ORDER BY p2.ID ASC LIMIT 1), '') AS leader,
					(SELECT COUNT(*) FROM players p3 WHERE p3.guild = g.ID) AS members
				FROM guilds g
				WHERE g.ID = :gid
				LIMIT 1");
			$rank = 1;
			foreach ($snapshotGuilds as $gid) {
				$guildMetaQry->bindValue(':gid', (int) $gid, PDO::PARAM_INT);
				$guildMetaQry->execute();
				$row = $guildMetaQry->fetch(PDO::FETCH_ASSOC);
				if (!is_array($row)) {
					continue;
				}
				$name = (string) ($row['name'] ?? '');
				$leader = (string) ($row['leader'] ?? '');
				$members = (int) ($row['members'] ?? 0);
				$guildList[] = $rank . "," . $name . "," . $leader . "," . $members . ",0,1";
				$guildRankPage[] = $rank . "," . $name . ",0";
				$rank++;
			}

			$guildListCount = count($guildList);
			$guildRankPageCount = count($guildRankPage);
			$guildListTxt = ($guildListCount > 0) ? (join(";", $guildList) . ";") : "";
			$guildRankPageTxt = ($guildRankPageCount > 0) ? (join(";", $guildRankPage) . ";") : "";
			if ($guildRankPageCount > 0) {
				$guildRankDisplayMax = max($guildRankDisplayMax, $guildRankPageCount);
			}
		}
	}

	$ownGuildPoints = 0;
	$ownGuildName = "";
	$ownGuildMaxProgress = 0;
	if ($guildID > 0) {
		$qry = $db->prepare("SELECT g.name,
				COALESCE(SUM(p.hellevator_points), 0) AS points,
				COALESCE(MAX(p.hellevator_best), 0) AS max_hellevator
			FROM guilds g
			LEFT JOIN players p ON p.guild = g.ID
			WHERE g.ID = :gid
			GROUP BY g.ID");
		$qry->execute([':gid' => $guildID]);
		$row = $qry->fetch(PDO::FETCH_ASSOC);
		if ($row) {
			$ownGuildName = (string) $row['name'];
			$ownGuildPoints = (int) $row['points'];
			$ownGuildMaxProgress = max(0, (int) ($row['max_hellevator'] ?? 0));
		}
	}

	$ownGuildRank = 0;
	// ⚠️ `> 1`: `hellevator_best` 1 tabanli ve varsayilani 1 (yukaridaki HAVING ile ayni).
	if ($guildID > 0 && ($ownGuildPoints > 0 || $ownGuildMaxProgress > 1)) {
		$qry = $db->prepare("SELECT COUNT(*) FROM (
			SELECT g.ID,
				COALESCE(SUM(p.hellevator_points), 0) AS points,
				COALESCE(MAX(p.hellevator_best), 0) AS max_hellevator
			FROM guilds g
			LEFT JOIN players p ON p.guild = g.ID
			GROUP BY g.ID
			HAVING points > 0 OR max_hellevator > 1
		) ranked
		WHERE points > :points
		   OR (points = :points AND max_hellevator > :max_hellevator)
		   OR (points = :points AND max_hellevator = :max_hellevator AND ID < :guild_id)");
		$qry->execute([
			':points' => $ownGuildPoints,
			':max_hellevator' => $ownGuildMaxProgress,
			':guild_id' => $guildID,
		]);
		$ownGuildRank = ((int) $qry->fetchColumn()) + 1;
		if ($ownGuildRank > 0) {
			$guildRankDisplayMax = max($guildRankDisplayMax, $ownGuildRank);
		}
	}

	$ownPoints = max(0, (int) ($playerData['hellevator_points'] ?? 0));
	$ownFloorProgress = max(0, (int) ($playerData['hellevator'] ?? 0));
	// ★ 2026-08-15 — esitlik bozucu `hellevator_best`. Liste sorgusu
	//   (`buildHellevatorPlayerRankList`) ile AYNI olcut olmak ZORUNDA: ayrisirsa
	//   oyuncunun kendi sirasi listede gordugu satirdan farkli cikar.
	$ownBestFloor = max(1, (int) ($playerData['hellevator_best'] ?? 1));
	$ownPlayerRank = 0;
	if ($ownPoints > 0 || $ownFloorProgress > 0) {
		$qry = $db->prepare("SELECT COUNT(*) FROM players
			WHERE (hellevator_points > 0 OR hellevator > 0)
			  AND (hellevator_points > :points
			    OR (hellevator_points = :points AND hellevator_best > :hellevator)
			    OR (hellevator_points = :points AND hellevator_best = :hellevator AND ID < :id))");
		$qry->execute([
			':points' => $ownPoints,
			':hellevator' => $ownBestFloor,
			':id' => $playerID
		]);
		$ownPlayerRank = ((int) $qry->fetchColumn()) + 1;
	}
	[$finalRewardStatus, $finalRewardPlace,] = getHellevatorFinalRewardStatus($db, $playerID, $now);
	if ($eventClosed && $ownGuildRank <= 0 && $finalRewardPlace > 0) {
		$ownGuildRank = $finalRewardPlace;
		$guildRankDisplayMax = max($guildRankDisplayMax, $ownGuildRank);
	}
	// ★ D-74: podyum kurtarma YALNIZ bu event için gerçekten ödül kaydı olan oyuncuya.
	//   Aksi hâlde `hellevator_event_state`'te kalan ESKİ guild1/2/3 değerleri, hiç puan
	//   kasmamış bir loncaya rank 1-3 UYDURABİLİYOR. (Bu blok D-70 öncesi puanlar
	//   kapanışta silindiği için gerekliydi; artık puanlar ödül fazında duruyor ve
	//   normal sıralama yolu zaten çalışıyor.)
	if ($eventClosed && $finalRewardStatus > 0 && $ownGuildRank <= 0 && $guildID > 0) {
		$state = getHellevatorEventState($db);
		$podiumGuilds = [
			1 => (int) ($state['guild1'] ?? 0),
			2 => (int) ($state['guild2'] ?? 0),
			3 => (int) ($state['guild3'] ?? 0),
		];
		foreach ($podiumGuilds as $rank => $gid) {
			if ($gid > 0 && $gid === $guildID) {
				$ownGuildRank = $rank;
				$guildRankDisplayMax = max($guildRankDisplayMax, $ownGuildRank);
				break;
			}
		}
	}
	if ($eventClosed && $ownPlayerRank <= 0 && $finalRewardPlace > 0) {
		$ownPlayerRank = $finalRewardPlace;
	}
	if ($eventClosed && $ownPlayerRank <= 0 && $ownGuildRank > 0) {
		$ownPlayerRank = $ownGuildRank;
	}
	[$currentBracketId, $currentBracketStart, $currentBracketEnd] = resolveHellevatorBracketByRank($ownGuildRank, $guildRankDisplayMax);

	// Newer clients expect gtranking.r as guild ranking (rank,name,points).
	$ret[] = "gtranking.r:" . $guildRankPageTxt;
	$ret[] = "gtranklist.r:" . $guildRankPageTxt;
	$ret[] = "gtrankingmax:" . $guildRankDisplayMax;
	$ret[] = "gtinternal.r:" . $internalListTxt;
	$ret[] = "gtgroup:" . $ownGuildPoints;

	// Keep player ranking packets for compatibility.
	$ret[] = "gtrankingplayer.r:" . $playerListTxt;
	$ret[] = "gt_ranking_player.r:" . $playerListTxt;
	$ret[] = "gt_ranking_players.r:" . $playerListTxt;
	$ret[] = "gt_ranking_world.r:" . $playerListTxt;
	$ret[] = "gt_ranking_global.r:" . $playerListTxt;
	$ret[] = "ranklistgrouptournament.r:" . $playerListTxt;
	$ret[] = "ranklistgrouptournamentplayer.r:" . $playerListTxt;

	$ret[] = "gtrankingownguild.r:" . $ownGuildListTxt;
	$ret[] = "gtranklistownguild.r:" . $ownGuildListTxt;
	$ret[] = "gt_ranking_ownguild.r:" . $ownGuildListTxt;
	$ret[] = "gt_ranking_own_guild.r:" . $ownGuildListTxt;
	$ret[] = "ranklistgrouptournamentownguild.r:" . $ownGuildListTxt;

	$ret[] = "gtrankingguild.r:" . $guildListTxt;
	$ret[] = "gtranklistguild.r:" . $guildListTxt;
	$ret[] = "gt_ranking_guild.r:" . $guildListTxt;
	$ret[] = "gt_ranking_guilds.r:" . $guildListTxt;
	$ret[] = "ranklistgrouptournamentguild.r:" . $guildListTxt;

	$ret[] = "gtrankguildpoints:" . $ownGuildPoints;
	$ret[] = "gtrankguildname:" . $ownGuildName;
	$ret[] = "gt_points:" . $ownPoints;
	$ret[] = "gt_point:" . $ownPoints;
	$ret[] = "gtrank:" . $ownGuildRank;
	$ret[] = "gt_rank:" . $ownGuildRank;
	$ret[] = "gt_rank_player:" . $ownPlayerRank;
	$ret[] = "gt_rank_current:" . $ownGuildRank;
	$ret[] = "gt_bracket:" . $currentBracketId . "/" . $currentBracketStart . "/" . $currentBracketEnd;
	// ⛔ 2026-07-26 REFERANSA GERİ DÖNDÜ (masaüstündeki çalışan req.php ile birebir).
	//    Bu sohbette denenen "(N) kopyalarını sil / sırayı değiştir / yeni sarmalama" hepsi iptal.
	$previewRewardList = buildHellevatorPreviewRewardList();
	$previewBracketList = buildHellevatorBracketList($guildRankDisplayMax);
	$previewRewardCount = 0;
	$previewRewardTrimmed = trim($previewRewardList);
	if ($previewRewardTrimmed !== '') {
		$previewRewardCount = count(array_filter(explode(',', rtrim($previewRewardTrimmed, ',')), static function ($v) {
			return trim((string) $v) !== '';
		}));
	}
	$previewBracketCount = 0;
	$previewBracketTrimmed = trim($previewBracketList, "/ \t\n\r\0\x0B");
	if ($previewBracketTrimmed !== '') {
		$previewBracketCount = count(array_filter(explode('/', $previewBracketTrimmed), static function ($v) {
			return trim((string) $v) !== '';
		}));
	}
	$finalRewardClaimedFlag = ($finalRewardStatus === 2) ? 1 : 0;
	$finalRewardCanClaim = ($finalRewardStatus === 1) ? 1 : 0;
	$finalRewardRank = max(0, (int) $finalRewardPlace);
	$rewardDisplayRank = $finalRewardRank;
	if ($rewardDisplayRank <= 0 && $ownGuildRank > 0) {
		$rewardDisplayRank = $ownGuildRank;
	}
	$hasAnyRewardRank = ($rewardDisplayRank > 0) ? 1 : 0;
	// Claimed rewards must stay in their own UI state.
	// Only players without any reward rank should get the "no reward" door text.
	$noRewardFlag = ($hasAnyRewardRank > 0 || $finalRewardClaimedFlag > 0 || $finalRewardCanClaim > 0) ? 0 : 1;
	$noClaimFlag = ($finalRewardCanClaim > 0 || $finalRewardClaimedFlag > 0) ? 0 : 1;
	// ★★★★★ SIRA KRİTİK: gtbracketlist ÖNCE, gtpreviewreward SONRA (2026-07-26, D-72)
	// ══════════════════════════════════════════════════════════════════════════════════
	// CLIENT BINARY KANITI — `GroupTournamentResponseHandler_GroupTournamentBracketList`:
	//     GT.Brackets.Clear()                 ← LİSTEYİ TEMİZLİYOR
	//     GT.HighestBracketRank = 0
	//     number=1; rankStart=1
	//     foreach (size in arr) if (size >= 1) {
	//         new GuildTournamentBracket(number, rankStart, rankStart + size - 1, NULL)
	//         //                                                                  ↑ Rewards = NULL
	//         rankStart += size; number++
	//     }
	// `GroupTournamentPreviewReward` handler'ı ise `List_1_get_Item(GT.Brackets, i)` ile
	// VAR OLAN bracket'ları bulup `Rewards` alanını (Bracket.@20) dolduruyor.
	//
	// ÖNCEDEN gtpreviewreward ÖNCE gönderiliyordu → hemen ardından gelen gtbracketlist
	// listeyi temizleyip bracket'ları Rewards=NULL ile YENİDEN yaratıyordu. Sonuç:
	// `GuildTournamentRewardsComponent_ShowRewardInfo` içinde
	//     bracket = GetBracketOfRank(GT.Rank)   → bulunuyor
	//     list    = bracket.Rewards             → NULL → bozuk dal
	// yani rank chest claim edilir edilmez **"ödül alamadın" görünümü** çıkıyordu.
	//
	// "Çık-gir yapınca düzeliyor" gözleminin sebebi de bu: `grouptournamentpreview` act'i
	// (aşağıda ~6585) gtpreviewreward'ı TEK BAŞINA gönderiyor → bracket'lar silinmediği
	// için ödüller üzerlerine biniyor ve ekran doğru görünüyor.
	//
	// ⚠️ BU İKİLİNİN SIRASINI DEĞİŞTİRMEYİN. Ödül listesi bracket'lara SONRADAN bağlanır.
	// Boyut formatı DOĞRU (handler rankStart/rankEnd'i boyutlardan türetiyor) — D-59 EK-2.
	$ret[] = "gtbracketlist:" . $previewBracketList;
	$ret[] = "gtbracketlist(" . $previewBracketCount . "):" . $previewBracketList;
	$ret[] = "gtpreviewreward:" . $previewRewardList;
	$ret[] = "gtpreviewreward(" . $previewRewardCount . "):" . $previewRewardList;
	$ret[] = "gt_claimed_reward:" . $finalRewardClaimedFlag;
	$ret[] = "gt_claimed_r:" . $rewardDisplayRank;
	$ret[] = "gt_claim_status:" . $finalRewardStatus;
	// gtchest = guild-sandığı milestone EŞİK LİSTESİ (statik, PandoraSF birebir): her 2500 puanda bir sandık, tip 0/1/2 döngüsü.
	// ÖNCE yanlıştı: finalRewardCanClaim (tek flag) gönderiliyordu — o claim durumu zaten gt_can_claim/gt_claim_status ile gidiyor.
	$ret[] = "gtchest:6000/0/12000/1/18000/2/24000/0/30000/1/36000/2/42000/0/48000/1/54000/2/60000/0/66000/1/72000/2/78000/0/84000/1/90000/2/96000/0/102000/1/108000/2/114000/0/120000/1/126000/2/132000/0/138000/1/144000/2/150000/0/156000/1/162000/2/168000/0/174000/1/180000/2/186000/0/192000/1/198000/2/204000/0/210000/1/216000/2/222000/0/228000/1/234000/2/240000/0/246000/1/252000/2/258000/0/264000/1/270000/2/276000/0/282000/1/288000/2/294000/0/300000/1";
	$ret[] = "gt_can_claim:" . $finalRewardCanClaim;
	$ret[] = "gt_no_claim:" . $noClaimFlag;
	$ret[] = "gt_no_reward:" . $noRewardFlag;
	$ret[] = "gt_rank_final:" . $rewardDisplayRank;
	// Legacy aliases used by several client variants.
	// ⚠️ Yukarıdaki ile AYNI SIRA KURALI: bracketlist ÖNCE, previewreward SONRA (D-72).
	//    Bu takma adlar bu client'ta muhtemelen yok sayılıyor, ama okunuyorsa aynı
	//    "listeyi temizle + Rewards=NULL" tuzağına düşerdi.
	$ret[] = "bracketlist:" . $previewBracketList;
	$ret[] = "bracketlist(" . $previewBracketCount . "):" . $previewBracketList;
	$ret[] = "previewreward:" . $previewRewardList;
	$ret[] = "previewreward(" . $previewRewardCount . "):" . $previewRewardList;
	$ret[] = "_claimed_reward:" . $finalRewardClaimedFlag;
	$ret[] = "_claimed_r:" . $rewardDisplayRank;
	$ret[] = "chest:" . $finalRewardCanClaim;
	$ret[] = "can_claim:" . $finalRewardCanClaim;
	$ret[] = "no_claim:" . $noClaimFlag;
	$ret[] = "no_reward:" . $noRewardFlag;
	$ret[] = "rank_final:" . $rewardDisplayRank;
	$ret[] = "gt_ranking_players(" . $playerListCount . "):" . $playerListTxt;
	$ret[] = "gt_ranking_own_guild(" . $ownGuildListCount . "):" . $ownGuildListTxt;
	$ret[] = "gt_ranking_guilds(" . $guildListCount . "):" . $guildListTxt;
	$ret[] = "gt_ranking_players:" . $playerListTxt;
	$ret[] = "gt_ranking_own_guild:" . $ownGuildListTxt;
	$ret[] = "gt_ranking_guilds:" . $guildListTxt;
}

/* All gt* state packets, including the daily reward objects
   Replaced with a fully debugged implementation - made by iamnoobhas. */
function appendHellevatorStatePackets(PDO $db, array &$ret, array $playerData, int $now, ?string $lastFightReward = null): void
{
	$eventClosed = processHellevatorEventClosure($db, $now);
	if ($eventClosed) {
		$playerID = (int) ($playerData['ID'] ?? 0);
		if ($playerID > 0) {
			$qry = $db->prepare("SELECT * FROM players WHERE ID = :id LIMIT 1");
			$qry->bindValue(':id', $playerID, PDO::PARAM_INT);
			$qry->execute();
			$freshData = $qry->fetch(PDO::FETCH_ASSOC);
			if (is_array($freshData) && count($freshData) > 0) {
				$playerData = $freshData;
			}
		}
	}
	$playerID = (int) ($playerData['ID'] ?? 0);
	/* ★ GUNLUK 20 KAT GERI ALMA — DURUM CIKISININ ONUNDE (2026-08-15).
	   Burasi Hellevator'un TEK durum cikisi: gtsave/gtmonster/gtreward hepsi
	   asagida bu `$playerData`'dan uretiliyor. Delevel'i once uygulamazsak
	   oyuncu bir istek boyunca ESKI kati ve o katin canavarini gorurdu.
	   Fonksiyon istek basina tek kez calisiyor; dovus handler'i da cagirsa
	   ikinci bir dusus OLMAZ. */
	applyHellevatorDailyDelevel($db, $playerData, $now);
	[$gtStart, $gtEnd, $gtStyleId, $gtNextReset] = getHellevatorTiming($now, $db);
	[$finalRewardStatus] = getHellevatorFinalRewardStatus($db, $playerID, $now);
	$playerVisibilityEnd = $gtNextReset;
	// ══════════════════════════════════════════════════════════════════════════════════
	// ★★★ ÖDÜLÜ ALMIŞ OYUNCU İÇİN CLAIM FAZI KAPANIR (referanstan geri getirildi)
	// ══════════════════════════════════════════════════════════════════════════════════
	// gttime'ın 4. alanı = client modelindeki `ClaimTime`. Client'ta:
	//     IsInClaimPhase      = (EndTime <= now && now < ClaimTime)
	//     CanClaimFinalReward = HasFinalReward && IsInClaimPhase && !IsFinalRewardClaimed
	// Ödülünü ALMIŞ oyuncuya ClaimTime = EndTime gönderilince IsInClaimPhase false olur →
	//   · sandık animasyonu / claim ekranı GELMEZ,
	//   · şehirdeki "Collect your reward now!" (dil anahtarı gt_can_claim) uyarısı kalkar,
	//   · panel "HELLEVATOR CLOSED + sıralama + ödül listesi + PASİF buton" dalına düşer
	//     (kullanıcının image.png'si: "Belohnung bereits abgeholt" = gt_claimed_reward).
	//
	// Bu satır ORİJİNAL çalışan sürümde vardı (Desktop\req.php ve
	// scratchpad/req.php.pre-eventcore ikisinde de mevcut); 2026-07-26'da benim
	// gttime denemelerim sırasında yanlışlıkla kaldırılmıştı → sandık geri geldi.
	//
	// ⚠️ Ödülü BEKLEYEN (status 1) oyuncu ETKİLENMEZ: tam claim penceresini görür.
	// ⚠️ Sunucu tarafı GERÇEK takvimi kullanmaya devam eder ($gtNextReset); değişen
	//    yalnızca BU oyuncuya giden ClaimTime.
	// ══════════════════════════════════════════════════════════════════════════════════
	// KALDIRILDI: "odulu almis oyuncuya ClaimTime = EndTime" denemesi (2026-07-26)
	// ══════════════════════════════════════════════════════════════════════════════════
	// Client (`GuildTournament_get_IsInClaimPhase`, funcIdx 3438):
	//     IsInClaimPhase = EndTime!=0 && ClaimTime!=0 && now > EndTime && now <= ClaimTime
	// ClaimTime = EndTime verilince bu FALSE olur, `SecondsLeftClaiming` 0'a duser ->
	// Hellevator odulunu almis oyuncu icin **komple erisilemez** hale geliyordu.
	// Kullanici bunu acikca reddetti: odul fazi boyunca (14 gun) ICERI GIRILEBILMELI,
	// sadece sandik yerine "alinan odul listesi + PASIF buton" ekrani gorunmeli.
	// DOGRU KALDIRAC: gtsave[3] += 10000 (IsFinalRewardClaimed) — yukaridaki blok.
	// TEKRAR EKLEMEYIN.
	// Keep the Hellevator UI visible during the post-event reward window.
	// The client should only see it as fully closed after the visibility window expired.
	$clientClosed = ($now >= $gtNextReset) ? 1 : 0;
	$ret[] = "gttime:$gtStart/$gtEnd/$gtStyleId/$playerVisibilityEnd/";
	$gtSave = buildAndStorePlayerHellevatorSave($db, $playerData, $now);
	$ret[] = "gtsave:" . implode("/", $gtSave);
	$progress = max(0, (int) ($playerData['hellevator'] ?? 0));
	$playerLvl = max(1, (int) ($playerData['lvl'] ?? 1));
	$monsterData = hellvator($progress, $playerLvl);
	$tokenPreview = getHellevatorPointGain($progress);
	$today = (int) date('Ymd', $now);
	$pointsDay = (int) ($playerData['hellevator_points_day'] ?? 0);
	$pointsToday = ($pointsDay === $today) ? max(0, (int) ($playerData['hellevator_points_today'] ?? 0)) : 0;
	$dailyGoal = max(1, (int) ($GLOBALS['hellevatorDailyCampaignGoal'] ?? 6000));
	$dailyClaimed = (((int) ($playerData['hellevator_daily_claim_day'] ?? 0)) === $today) ? 1 : 0; // GERÇEK claim durumu, pointsToday>=goal DEĞİL

	$ret[] = "gtmonster:" . $monsterData[0] . "/" . $monsterData[1] . "/" . $monsterData[2];
	// ★ ARKADAŞIN DÜZELTMESİ (req.php portu 2026-07-21): dövüş SONRASI bu fonksiyon
	//   SIRADAKİ canavarı üretiyor ve `gtreward`'a onun ödülünü basıyordu → oyuncu az önce
	//   kazandığını değil, bir sonraki dövüşün ödülünü görüyordu. Çağıran taraf az önceki
	//   dövüşün ödülünü geçerse o kullanılır. Geçmezse davranış eskisi gibi (önizleme yolu).
	//   ⚠️ `gtmonsterreward` BİLEREK sıradaki canavarın ödülü kalıyor — o alan zaten
	//      "sıradaki canavar" bilgisini taşıyor.
	$ret[] = "gtreward:" . ($lastFightReward ?? $monsterData[3]);
	$ret[] = "gtmonsterreward:" . $monsterData[3];
	// ★★★ SIRALAMA ÖDÜLÜ = BEKLEYEN ÖDÜL (PandoraSF logu 2026-07-26, `hellevatorshit.txt`):
	//     pendingrewards.r:6711087/1/19/pending_gt_final_ranking/1772396938/1773001738/…
	//     pendingrewardressources:8/33228/9/49843/4/472293900
	//   ⇒ Orijinal sunucu, event sonu sıralama ödülünü **bekleyen ödül kutusu** üzerinden
	//     veriyor: satır biçimi `{id}/1/19/{dilAnahtarı}/{başlangıç}/{bitiş}/`,
	//     içerik ise `{tip}/{miktar}` ÇİFTLERİ (üçlü DEĞİL — logda 3 çift var).
	//   ⇒ Ödül ALINDIĞINDA bu satır gönderilmez; ekranın "zaten alındı" hâline geçmesi
	//     bu paketin YOKLUĞUNDAN geliyor olmalı.
	//   ⚠️ Yalnız event kapalıyken ve ödül HENÜZ ALINMAMIŞKEN gönderilir; sandık claim'i
	//     kendi `pendingrewardressources` paketini gönderdiyse üzerine YAZILMAZ.
	if ($eventClosed) {
		[$__prSt, $__prPlace, $__prEnd] = getHellevatorFinalRewardStatus($db, $playerID, $now);
		// ⚠️ 2026-07-26 DÜZELTİLDİ: yalnız ALINMAMIŞ (status 1) ödülde gönderilir.
		//    Kullanıcının PandoraSF alıntısı (`hellevatorshit.txt`) bu paketi
		//    *"um belohnung zu bekommen"* (ödülü ALMAK için) diye tanımlıyor ⇒ BEKLEYEN
		//    ödül kutusudur. Alınmış ödül için göndermek, oyuncuya bir daha alınamayacak
		//    bir "bekleyen ödülünüz var" kutusu bırakır. Panelin ödül listesi bu paketten
		//    GELMİYOR: client onu `gtpreviewreward` + `gtrank` + oyuncu seviyesinden
		//    hesaplıyor (`gt_reward_info` = "...scales with your level").
		if ($__prSt === 1 && $__prPlace > 0) {
			$__prBody = getHellevatorBracketRewardPayload(max(1, min(25, $__prPlace)));
			$__prPairs = [];
			foreach (parseHellevatorRewardTriples($__prBody) as $__t) {
				$__prPairs[] = (int) $__t[0] . '/' . (int) $__t[2];   // {tip}/{miktar}
			}
			$__prId = ($__prEnd > 0) ? $__prEnd : $gtEnd;             // event başına benzersiz
			$ret[] = "pendingrewards.r:" . $__prId . "/1/19/pending_gt_final_ranking/"
				. $gtEnd . "/" . $gtNextReset . "/";
			$__alreadySent = false;
			foreach ($ret as $__line) {
				if (strncmp($__line, 'pendingrewardressources:', 24) === 0) { $__alreadySent = true; break; }
			}
			if (!$__alreadySent && count($__prPairs) > 0) {
				$ret[] = "pendingrewardressources:" . implode('/', $__prPairs);
			}
		}
	}
	// ★ 2026-07-26 (PandoraSF logu): `gtbonus` İKİ değer taşıyor —
	//   {BonusEffectType}/{BonusEffectPower}. Logda `gtbonus:14/18` ve `gtbonus:14/12`.
	//   Tip 14 = `gt_snack_14` ("+%1% more weapon damage"), güç = günlük artan yüzde
	//   (dil dosyası `gt_daily_bonus_effect`). ÖNCE buraya jeton önizlemesi yazılıyordu — yanlıştı.
	$ret[] = "gtbonus:" . getHellevatorDailyBonus($now, $db);
	$ret[] = "gt_bonus:" . $tokenPreview;
	$ret[] = "gtdailypoints:" . $pointsToday;
	// CLAIM BUTONUNU kontrol eden alan → {collected}/{earned}. collected<earned iken aktif, eşitken deaktif olmalı.
	// {bugün alınan}/{dün kazanılan}/{Gold claimable}/{Fortress claimable}/{Blacksmith claimable}/... — buton bu paketten besleniyor,
	// sayı da büyük ihtimalle aynı pakette (client butonu doğru aktif ediyor ama sayıyı 0 gösteriyordu).
	// Son 5 pozisyon = alınabilir sandıkların TOPLAM İÇERİĞİ (altın/odun/taş/metal/arcane) → reward popup "CONTENT".
	// PandoraSF'de burası 0/0/0/240/360 idi = metal 240 + arcane 360 (bir Blacksmith sandığı içeriği) → eşleşiyor.
	$__cg = 0; $__cw = 0; $__cs = 0; $__cm = 0; $__ca = 0;
	$__gm0 = (float) ($GLOBALS['hellevatorChestGoldMult'] ?? 20);
	$__rm0 = (float) ($GLOBALS['hellevatorChestResMult'] ?? 3);
	$__bd0 = max(1.0, (float) ($GLOBALS['hellevatorChestBlacksmithDiv'] ?? 10));
	$__thrAll = getHellevatorChestThresholds();
	for ($__k = (int) ($gtSave[28] ?? 0); $__k < (int) ($gtSave[29] ?? 0); $__k++) {
		$__tt = (int) ($__thrAll[$__k] ?? 0);
		if ($__tt <= 0) { continue; }
		if ($__k % 3 === 0) { $__cg += (int) round($__tt * $__gm0 * 100); }
		elseif ($__k % 3 === 1) { $__cw += (int) round($__tt * $__rm0); $__cs += (int) round($__tt * $__rm0); }
		else { $__cm += max(1, (int) round($__tt / $__bd0)); $__ca += max(1, (int) round($__tt / $__bd0)); }
	}
	// PAKET = GuildTournamentDailyReward NESNESİ (client sınıf üyeleri, sırasıyla):
	//   StartLevel / EndLevel / GoldChests / FortressChests / BlackSmithChests / Rewards[altın,odun,taş,metal,arcane]
	// Doğrulama: PandoraSF "gtdailyrewardnext:12/13/1/0/0/2700/0/0/0/0" = 1 Gold sandık, içinde 2700 altın ✓
	// (gtchest eşik #13 = 32500/0 = Gold). Popup'taki "EARNED CHESTS" kutusu GetChestCount()'tan besleniyor.
	$ret[] = "gtdailyreward:" . (int) ($gtSave[28] ?? 0) . "/" . (int) ($gtSave[29] ?? 0) . "/"
		. (int) ($GLOBALS['__hellClaimableByType'][0] ?? 0) . "/" . (int) ($GLOBALS['__hellClaimableByType'][1] ?? 0) . "/" . (int) ($GLOBALS['__hellClaimableByType'][2] ?? 0) . "/"
		. $__cg . "/" . $__cw . "/" . $__cs . "/" . $__cm . "/" . $__ca;
	// gtdailyrewardclaimed GERİ EKLENDİ: client binary'sinde (Build/*.data) bu key'in PARSE EDİLDİĞİ doğrulandı.
	// PandoraSF logunda görünmemesi "client kullanmıyor" demek değilmiş. 1 = bugünün tüm sandıkları alındı.
	$ret[] = "gtdailyrewardclaimed:" . ((((int) ($gtSave[29] ?? 0)) > 0 && ((int) ($gtSave[28] ?? 0)) >= ((int) ($gtSave[29] ?? 0))) ? 1 : 0);
	// gtpoints (alt çizgisiz) — client bu adı parse ediyor; bizim gönderdiğimiz gt_points/gt_point listede YOK.
	$ret[] = "gtpoints:" . max(0, (int) ($playerData['hellevator_points'] ?? 0));
	// SIRADAKİ SANDIK: ilk sayı = sıradaki sandığın INDEX'i (tip = index%3 → 0=Gold,1=Fortress,2=Blacksmith).
	// Sabit 12/13 iken client hep index12 → 12%3=0 → "Gold Chest" diyordu ve sandık alınınca değişmiyordu.
	// SIRADAKİ SANDIK + ÖDÜL ÖNİZLEMESİ: index = bugün kazanılan (tip = index%3), miktar = o tipin gerçek ödülü.
	// Sabit "2700" iken Fortress sandığında bile "27 gold" gösteriyordu.
	// ⚠️ 2026-07-26: ARTIK gtsave[6] DEĞİL. Orası client'ta `IsFinalRewardClaimed` (bool).
	//    Kazanılan sandık sayısı iç veridir → `buildAndStorePlayerHellevatorSave` global'e koyuyor.
	$__nextIdx = (int) ($gtSave[6] ?? 0);
	$__thr = getHellevatorChestThresholds();
	$__nextT = (int) ($__thr[$__nextIdx] ?? 0);
	$__gm = (float) ($GLOBALS['hellevatorChestGoldMult'] ?? 20);
	$__rm = (float) ($GLOBALS['hellevatorChestResMult'] ?? 3);
	$__bd = max(1.0, (float) ($GLOBALS['hellevatorChestBlacksmithDiv'] ?? 10));
	// SABİT KAYNAK SLOTLARI (oyun-içi kanıtlandı: Fortress ödülü 5. slota konunca ALTIN ikonuyla ÷100 çizildi):
	// [5]=altın(silver) [6]=odun [7]=taş [8]=metal [9]=arcane — miktar sandığın TİPİNE göre doğru slota yazılmalı.
	$__ng = 0; $__nw = 0; $__ns = 0; $__nm = 0; $__na = 0;
	if ($__nextIdx % 3 === 0) { $__ng = (int) round($__nextT * $__gm * 100); }
	elseif ($__nextIdx % 3 === 1) { $__nw = (int) round($__nextT * $__rm); $__ns = $__nw; }
	else { $__nm = max(1, (int) round($__nextT / $__bd)); $__na = $__nm; }
	$ret[] = "gtdailyrewardnext:" . $__nextIdx . "/" . ($__nextIdx + 1) . "/1/0/0/"
		. $__ng . "/" . $__nw . "/" . $__ns . "/" . $__nm . "/" . $__na . "/";
	// SANDIK CLAIMABLE'INI BESLEYEN ALAN (dil dosyasıyla kanıtlandı: gt_chest_status="Already collected today: %1 / Claimable: %2",
	// gt_chests_claimable_yesterday="Chests you did not collect yesterday"). Format: {alınan}/{kazanılan}. Sabit 12/12 iken claimable=12-12=0 çıkıyordu.
	// Kuyruk sabit 1/0/0/2700/... idi → gerçek claimable içerikle dolduruldu (slotlar: [5]altın [6]odun [7]taş [8]metal [9]arcane).
	$ret[] = "gtdailyrewardyesterday:" . (int) ($gtSave[28] ?? 0) . "/" . (int) ($gtSave[29] ?? 0) . "/"
		. (int) ($GLOBALS['__hellClaimableByType'][0] ?? 0) . "/" . (int) ($GLOBALS['__hellClaimableByType'][1] ?? 0) . "/" . (int) ($GLOBALS['__hellClaimableByType'][2] ?? 0) . "/"
		. $__cg . "/" . $__cw . "/" . $__cs . "/" . $__cm . "/" . $__ca;
	$ret[] = "gt_points:" . max(0, (int) ($playerData['hellevator_points'] ?? 0));
	$ret[] = "gt_point:" . max(0, (int) ($playerData['hellevator_points'] ?? 0));
	// gt_active_snack / gt_snack_active / gt_shop_snacks KALDIRILDI: client'ın parse listesinde YOKLAR
	// (GroupTournamentResponseHandler üyeleriyle doğrulandı) ve dahası ESKİ [11]/[12] indekslerini
	// okuyorlardı — orası artık slot rarity'si. Aktif snack + teklifler gtsave'den okunuyor.
	$ret[] = "gt_daily_closed:" . $clientClosed;
	$ret[] = "gt_closed:" . $clientClosed;
	$ret[] = "gt_no_monster:" . $clientClosed;
}

function isHellevatorAction(string $actLower): bool
{
	if ($actLower === 'grouptournamentbattle') {
		return true;
	}
	return (strpos($actLower, 'grouptournament') !== false)
		|| (strpos($actLower, 'guildtournament') !== false)
		|| (strpos($actLower, 'hellevator') !== false)
		|| (strpos($actLower, 'gt_') !== false);
}

function isHellevatorShopPurchaseAction(string $actLower): bool
{
	if (!isHellevatorAction($actLower)) {
		return false;
	}
	// 'merchant' EKSİKTİ: gerçek act adı GroupTournamentMerchantBuy (PandoraSF logunda doğrulandı),
	// bu yüzden Beelzebub's Emporium satın alması hiç bu handler'a ulaşmıyordu.
	$hasShop = (strpos($actLower, 'shop') !== false) || (strpos($actLower, 'snack') !== false)
		|| (strpos($actLower, 'merchant') !== false);
	$hasBuy = (strpos($actLower, 'purchase') !== false) || (strpos($actLower, 'buy') !== false) || (strpos($actLower, 'spend') !== false);
	return $hasShop && $hasBuy;
}

// GroupTournamentMerchantReroll — satın alma değil, teklif yenileme.
function isHellevatorMerchantRerollAction(string $actLower): bool
{
	return isHellevatorAction($actLower)
		&& strpos($actLower, 'merchant') !== false
		&& strpos($actLower, 'reroll') !== false;
}


function getMixedMessageList(PDO $db, int $playerID): array
{
	$sql = "
		(SELECT m.ID, p.name, m.hasRead, m.topic, m.time
		 FROM messages m
		 LEFT JOIN players p ON m.sender = p.ID
		 WHERE m.reciver = :id1)
		UNION ALL
		(SELECT 0 AS ID, 'admin_news' AS name, m.hasRead, m.topic, m.time
		 FROM messages m
		 WHERE m.reciver = 0)
		ORDER BY time DESC
	";
	$stmt = $db->prepare($sql);
	$stmt->execute([':id1' => $playerID]);
	return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

function sf_pick_underworld_opponent(PDO $db, int $ownerId, int $playerLevel, int $underworldHonor): int
{
	// ⛔ HEDEFIN KENDI UNDERWORLD'U OLMAK ZORUNDA — bu bir CLIENT kisiti (D-88).
	//    D-85'te bu sart "oyunun kurali degil" diye kaldirilmisti; YANLISTI ve
	//    lure'un ekranda hic gorunmemesine yol acti. Kanit zinciri:
	//      LurePlayerCommand_DoExecute (wasm 86400) → yanit callback'i
	//      LurePlayerCommand_OpenFightScreen (86398) → savas ekranini acmadan once
	//      ARanking_2_TryGetRank(Ranking@128 → underworldRanking@40, <oyuncuAdi>)
	//    yani hedefi UNDERWORLD SIRALAMASINDA ADIYLA ariyor. O siralama
	//    (`sf_build_underworld_halloffame_list`) yalniz underworld sahiplerini
	//    listeler; ad aramasi da (`sf_resolve_underworld_halloffame_offset`)
	//    `underworld` tablosundan cozuluyor. Hedef orada yoksa TryGetRank asla
	//    tamamlanmaz → ekran acilmaz → ertelenmis paketler uygulanmaz → oyuncu
	//    ruhu ancak yeniden giriste gorur (kullanicinin tarif ettigi belirti).
	// ⇒ Hedef havuzu, client'in cozebildigi kumeyle AYNI olmali.
	$qry = $db->prepare("
		SELECT players.ID
		FROM players
		INNER JOIN underworld ON underworld.owner = players.ID
		WHERE players.ID != :owner
			AND players.lvl > 0
			AND underworld.heart > 0
			AND underworld.uwhonor >= 0
		ORDER BY ABS(players.lvl - :lvl) ASC,
			ABS(underworld.uwhonor - :honor) ASC,
			players.ID ASC
		LIMIT 1
	");
	$qry->bindValue(':owner', $ownerId, PDO::PARAM_INT);
	$qry->bindValue(':lvl', $playerLevel, PDO::PARAM_INT);
	$qry->bindValue(':honor', $underworldHonor, PDO::PARAM_INT);
	$qry->execute();

	return (int) $qry->fetchColumn();
}

function sf_resolve_underworld_halloffame_offset(PDO $db, array $args): int
{
	$offset = isset($args[0]) ? (int) $args[0] : 0;
	$searchName = isset($args[1]) ? trim((string) $args[1]) : '';
	$pageAnchor = isset($args[2]) ? (int) $args[2] : 0;

	if (strlen($searchName) > 2) {
		$searchName = Account::formatUser($searchName);
		$owner = Account::getAccountID($searchName);
		if ($owner > 0) {
			$qry = $db->prepare('SELECT ID, uwhonor FROM underworld WHERE owner = :owner LIMIT 1');
			$qry->bindValue(':owner', $owner, PDO::PARAM_INT);
			$qry->execute();
			$row = $qry->fetch(PDO::FETCH_ASSOC);
			if ($row) {
				$rankQry = $db->prepare('SELECT Count(*) AS `rank` FROM underworld WHERE uwhonor > :honor OR (uwhonor = :honor2 AND ID > :id)');
				$rankQry->execute([
					':honor' => (int) $row['uwhonor'],
					':honor2' => (int) $row['uwhonor'],
					':id' => (int) $row['ID']
				]);
				$offset = (int) $rankQry->fetch(PDO::FETCH_ASSOC)['rank'];
			}
		}
	}

	$offset -= $pageAnchor + 1;
	if ($offset < 0) {
		$offset = 0;
	}

	return $offset;
}

function sf_build_underworld_halloffame_list(PDO $db, int $offset, int $limit = 30): string
{
	$offset = max(0, $offset);
	$limit = max(1, $limit);

	$qry = $db->prepare("SELECT players.name, guilds.name AS gname, underworld.heart AS lvl, underworld.uwhonor AS honor
		FROM players FORCE INDEX(honor)
		LEFT JOIN guilds ON players.guild = guilds.ID
		LEFT JOIN underworld ON players.ID = underworld.owner
		WHERE underworld.uwhonor >= 0
		ORDER BY underworld.uwhonor DESC, players.ID DESC
		LIMIT {$offset}, {$limit}");
	$qry->execute();
	$players = $qry->fetchAll(PDO::FETCH_ASSOC);

	$list = [];
	for ($i = 0; $i < count($players); $i++) {
		if ((int) $players[$i]['lvl'] <= 0) {
			continue;
		}
		$rank = $offset + $i + 1;
		$list[] = $rank . ',' . join(',', $players[$i]) . ",0";
	}

	return join(';', $list);
}

/**
 * Underworld siralama paketi.
 *
 * ⚠️ TEK paket gonderilir. Eskiden ayni liste UC farkli buyuk/kucuk harf
 * varyantiyla ("RanklistUnderworld" / "Ranklistunderworld" / "ranklistunderworld")
 * gonderiliyordu — hangisinin dogru oldugu bilinmedigi icin "tahmin-hedge"iydi.
 * Binary'den KESINLESTI (D-94):
 *   · `Response_Parse` (wasm 6243) her anahtari `String_ToLower` ile KUCULTUYOR,
 *   · sozluge `Dictionary_2_set_Item` (indeksleyici) ile yaziyor — ayni anahtar
 *     tekrar gelirse istisna atmaz, USTUNE YAZAR.
 * ⇒ Uc varyant ayni anahtara dusuyordu; yalnizca SONUNCUSU etkiliydi.
 *   Bu yuzden tek (kucuk harfli) paket birakildi: davranis AYNI, yanit 2 paket kisa.
 * Handler: `RankingResponseHandler_RankListUnderworld` (wasm 75826) → anahtar
 * `ranklistunderworld`.
 */
function sf_append_underworld_halloffame_packets(array &$ret, string $listText): void
{
	$ret[] = "ranklistunderworld.r:" . $listText;
}

function sf_get_player_honor_rank(PDO $db, int $playerId, ?int $honor = null): int
{
	if ($playerId <= 0) {
		return 0;
	}

	if ($honor === null) {
		$qry = $db->prepare('SELECT honor FROM players WHERE ID = :id LIMIT 1');
		$qry->bindValue(':id', $playerId, PDO::PARAM_INT);
		$qry->execute();
		$honor = $qry->fetchColumn();
		if ($honor === false) {
			return 0;
		}
	}

	$rankQry = $db->prepare('SELECT Count(*) FROM players WHERE (honor > :honor OR (honor = :honor AND ID > :id))');
	$rankQry->bindValue(':honor', (int) $honor, PDO::PARAM_INT);
	$rankQry->bindValue(':id', $playerId, PDO::PARAM_INT);
	$rankQry->execute();

	return ((int) $rankQry->fetchColumn()) + 1;
}

function sf_fetch_player_profile_row(PDO $db, int $playerId): ?array
{
	if ($playerId <= 0) {
		return null;
	}

	$qry = $db->prepare("
		SELECT players.*, guilds.portal AS guild_portal, guilds.name AS gname
		FROM players
		LEFT JOIN guilds ON players.guild = guilds.ID
		WHERE players.ID = :id
		LIMIT 1
	");
	$qry->bindValue(':id', $playerId, PDO::PARAM_INT);
	$qry->execute();

	$row = $qry->fetch(PDO::FETCH_ASSOC);
	return $row ?: null;
}

function sf_fetch_player_equipment(PDO $db, int $playerId): array
{
	if ($playerId <= 0) {
		return [];
	}

	$qry = $db->prepare('SELECT * FROM items WHERE owner = :id AND slot BETWEEN 10 AND 19 ORDER BY slot ASC');
	$qry->bindValue(':id', $playerId, PDO::PARAM_INT);
	$qry->execute();

	return $qry->fetchAll(PDO::FETCH_ASSOC) ?: [];
}

function sf_fetch_player_halloffame_rows(PDO $db, int $offset, int $limit = 30): array
{
	$offset = max(0, $offset);
	$limit = max(1, $limit);

	$qry = $db->prepare("
		SELECT players.ID, players.name, guilds.name AS gname, players.lvl, players.honor, players.class, players.flag
		FROM players FORCE INDEX(honor)
		LEFT JOIN guilds ON players.guild = guilds.ID
		WHERE players.honor >= 0
		ORDER BY players.honor DESC, players.ID DESC
		LIMIT {$offset}, {$limit}
	");
	$qry->execute();

	return $qry->fetchAll(PDO::FETCH_ASSOC) ?: [];
}

function sf_build_player_halloffame_list(array $rows, int $offset): string
{
	$list = [];

	for ($i = 0; $i < count($rows); $i++) {
		$rank = $offset + $i + 1;
		$list[] = $rank . ',' . join(',', [
			$rows[$i]['name'],
			$rows[$i]['gname'] ?? '',
			$rows[$i]['lvl'],
			$rows[$i]['honor'],
			$rows[$i]['class'],
			$rows[$i]['flag'] ?? ''
		]);
	}

	return join(';', $list);
}

/**
 * GLOBAL Hall of Fame'deki **WORLD** sutunu. (N4b, D-79 / D-82)
 *
 * Client bu sutunu `ParseRankingEntry` element[2]'den okuyor ve basligi WORLD.
 * Orijinal COK SUNUCULU oyunda oraya `f8.sfgame.net` gibi SUNUCU HOST'u konuyor
 * (kanit: `.claude/30.701ALL.har`). Bizde tek sunucu var → istegin geldigi host
 * OTOMATIK yazilir. `$hallOfFameServerName` doldurulursa onun yerine o metin.
 *
 * ⛔ Buraya lonca/lider adi YAZILMAZ — bir tur denendi, kullanici "WORLD kismi
 *    bozuk" diye bildirdi (D-82). Lonca zaten oyuncunun kendi satirinda degil,
 *    sag paneldeki profilde gorunuyor.
 */
function sf_halloffame_server_label(): string
{
	// Virgul/noktali virgul satir ve alan ayiricilari → satiri bozmasin diye temizlenir.
	$label = trim(str_replace([',', ';'], ' ', (string) ($GLOBALS['hallOfFameServerName'] ?? '')));
	if ($label === '') {
		// Port'suz host: "localhost", "roadpvp.online" …
		$label = trim(str_replace([',', ';'], ' ', preg_replace('/:\d+$/', '', (string) ($_SERVER['HTTP_HOST'] ?? ''))));
	}
	return $label !== '' ? $label : 'server';
}

/** Yerel lonca listesiyle AYNI sorgu (groupgethalloffame ile bicim birligi icin). */
function sf_fetch_guild_halloffame_rows(PDO $db, int $offset, int $limit = 30): array
{
	$offset = max(0, $offset);
	$limit = max(1, $limit);

	$qry = $db->prepare("SELECT guilds.ID as gID, guilds.name, GROUP_CONCAT(players.name ORDER BY guild_rank) AS leader, Count(*) AS membercount, guilds.honor
		FROM guilds FORCE INDEX(honor) LEFT JOIN players ON guilds.ID = players.guild WHERE guilds.honor >= 0 GROUP BY players.guild
		ORDER BY guilds.honor DESC, guilds.ID DESC LIMIT {$offset}, {$limit}");
	$qry->execute();

	return $qry->fetchAll(PDO::FETCH_ASSOC) ?: [];
}

/**
 * `Ranklistplayerglobal.r` satirlari — yerel `Ranklistplayer.r` ile AYNI alan dizilimi.
 * KANIT: RankListPlayer ve RankListPlayerGlobal ayni `ParseRankingEntry`'yi cagiriyor
 * ve element[2] ayni alana yaziliyor (rank, name, guild/server, lvl, honor, class, [flag]).
 * @param string $server WORLD sutunu — sunucu adi (bkz. sf_halloffame_server_label)
 */
function sf_build_global_player_halloffame_list(array $rows, int $offset, string $server): string
{
	$list = [];

	for ($i = 0; $i < count($rows); $i++) {
		$list[] = ($offset + $i + 1) . ',' . join(',', [
			$rows[$i]['name'],
			$server,
			$rows[$i]['lvl'],
			$rows[$i]['honor'],
			$rows[$i]['class'],
			$rows[$i]['flag'] ?? ''
		]);
	}

	return join(';', $list);
}

/**
 * `ranklistgroupglobal.r` satirlari — yerel `ranklistgroup.r` ile ayni dizilim.
 * @param string $server WORLD sutunu — sunucu adi (bkz. sf_halloffame_server_label)
 */
function sf_build_global_guild_halloffame_list(array $rows, int $offset, string $server): string
{
	$list = [];

	for ($i = 0; $i < count($rows); $i++) {
		$list[] = ($offset + $i + 1) . ',' . join(',', [
			$rows[$i]['name'],
			$server,
			$rows[$i]['membercount'],
			$rows[$i]['honor'],
			0
		]);
	}

	return join(';', $list);
}

function sf_build_other_player_equipment_packet(array $items): string
{
	$ret = array_fill(0, 120, 0);

	foreach ($items as $item) {
		$slot = (((int) $item['slot']) - 10) * 12;
		if ($slot < 0 || $slot >= 120) {
			continue;
		}

		$save = [
			(int) $item['type'],
			(int) $item['item_id'],
			(int) $item['dmg_min'],
			(int) $item['dmg_max'],
			(int) $item['a1'],
			(int) $item['a2'],
			(int) $item['a3'],
			(int) $item['a4'],
			(int) $item['a5'],
			(int) $item['a6'],
			(int) $item['value_silver'],
			(int) $item['value_mush']
		];

		for ($i = 0; $i < 12; $i++) {
			$ret[$slot + $i] = $save[$i];
		}
	}

	return join('/', $ret);
}

function sf_build_other_player_potion_packet(array $playerData): string
{
	$ret = [(int) ($playerData['ID'] ?? 0)];
	$now = (int) ($GLOBALS['CURRTIME'] ?? time());

	for ($i = 1; $i <= 3; $i++) {
		$active = ((int) ($playerData['potion_dur' . $i] ?? 0) > $now);
		$ret[] = $active ? (int) ($playerData['potion_type' . $i] ?? 0) : 0;
	}

	while (count($ret) < 10) {
		$ret[] = 0;
	}

	return join('/', $ret);
}

function sf_build_other_player_deeds_packet(array $playerData): string
{
	$ret = [
		(int) ($playerData['ID'] ?? 0),
		0,
		-1,
		0,
		0,
		0,
		0,
		0,
		0,
		((int) ($playerData['gframe'] ?? 0) > 0) ? 1 : 0
	];

	while (count($ret) < 22) {
		$ret[] = 0;
	}

	return join('/', $ret);
}

function sf_build_other_player_preview_packets(PDO $db, Account $viewer, array $playerData, array $options = []): array
{
	$items = sf_fetch_player_equipment($db, (int) $playerData['ID']);
	$player = new Player($playerData, $items);
	$fortressRank = array_key_exists('fortressRank', $options) ? (string) $options['fortressRank'] : '-1';
	$soldierAdvice = array_key_exists('soldierAdvice', $options) ? (string) $options['soldierAdvice'] : '0';
	$includeCompat = array_key_exists('includeCompat', $options) ? (bool) $options['includeCompat'] : true;
	$ret = [];

	if ($includeCompat) {
		$ret[] = "otherplayersavecharacter:" . $player->getLookatSave();
		$ret[] = "otherplayersavepotions:" . sf_build_other_player_potion_packet($playerData);
		$ret[] = "deedsandtitlesplayersave:" . sf_build_other_player_deeds_packet($playerData);
		$ret[] = "otherplayersaveequipment:" . sf_build_other_player_equipment_packet($items);
	}

	$ret[] = "otherplayergroupname.r:" . ($playerData['gname'] ?? "");
	$ret[] = "otherplayer.playerlookat:" . $player->getLookatSave();
	$ret[] = "otherdescription.s:" . ($playerData['description'] ?? "");
	$ret[] = "otherplayername.r:" . $player->data['name'];
	$ret[] = "otherplayerunitlevel(4):" . $player->fortressAttackLevels();
	$ret[] = "otherplayerfriendstatus:" . $viewer->otherPlayerFriendStatus((int) $playerData['ID']);
	$ret[] = "otherplayerfortressrank:" . $fortressRank;
	$ret[] = "otherplayerpetbonus.petbonus:" . (int) $playerData['ID'] . "/0/0/0/0/0";
	$ret[] = "soldieradvice:" . $soldierAdvice;
	$ret[] = "otherequipmentaveragelevel:0";
	$ret[] = "vipstatus:0";

	return $ret;
}



ensureUnderworldSchema($db);
date_default_timezone_set($timezone);

/* AYLIK HONOR SIFIRLAMASI — otomatik tetikleyici (G-2, 2026-08-02).
   ⚠️ Fonksiyon kendi icinde `static $checked` ile istek basina BIR KEZ calisir ve
      `honor_auto_reset` ayari "1" degilse HICBIR SEY yapmaz (varsayilan KAPALI).
   ⚠️ Manuel sifirlama zaten admin panelde vardi; bu yalniz aylik otomatigi ekliyor.
   ⚠️ Buraya konuldu cunku her istek bu satirdan geciyor ve `$db` ile eventcore
      fonksiyonlari bu noktada HAZIR. */
if (isset($db) && $db instanceof PDO && function_exists('sf_maybe_reset_monthly_honor')) {
	sf_maybe_reset_monthly_honor($db);
}
$ip = Misc::getClientIp();
if (!isset($_GET['req']))
	exit("&Error:wrong request");
$req = substr($_GET['req'], 16);
$key = '[_/$VV&*Qg&)r?~g';
$iv = 'jXT#/vz]3]5X7Jl\\';
$keyId = substr($_GET['req'], 0, 16);
if ($keyId == "0-0K36aS2567C735")
	$key = "5O4ddy4KZLs41n6W";
else if ($keyId != "0-00000000000000")
	exit("&Error:cryptoid not found&cryptoid:0-0K36aS2567C735&cryptokey:5O4ddy4KZLs41n6W");
$req = openssl_decrypt(base64_decode(str_pad(strtr($req, '-_', '+/'), strlen($req) % 4, '=', STR_PAD_RIGHT)), 'AES-128-CBC', $key, OPENSSL_RAW_DATA | OPENSSL_ZERO_PADDING, $iv);
$inj = ['--', '*', '+', '"', "'", '\'', ';'];
$req = str_replace($inj, '', $req);
// $passSalt settings.php'ye TAŞINDI (2026-07-20): menü/şifre değiştirme ekranı da
// aynı salt'a ihtiyaç duyuyor; iki yerde tutulup sapmaması için tek kaynak.
// Değer AYNI kaldı — mevcut şifreler etkilenmedi.
if ($logRequests == true) {
	$rlog = "[" . date('Y. m. d. H:i') . "] ";
	$rlog .= $ip;
	$rlog .= ":" . $_SERVER['HTTP_USER_AGENT'];
	$rlog .= ":REQ=" . $req; // Added request logging
	$rlog .= ":" . $cracktrack;
	file_put_contents("log.dat", (file_get_contents("log.dat") . PHP_EOL . $rlog));
}
if ($sandbox)
	$orireq = $req;
$req = explode("|", $req);
if (!isset($req[1]))
	$req = ["00000000000000000000000000000000", "accountcheck:Greg"];
$ssid = $req[0];
$req = explode(":", $req[1]);
$act = $req[0];
$args = explode("/", $req[1]);
// Empty ssid = anonymous request (e.g. PlayerGetHallOfFame fired during load before a session exists).
// Normalize to the anonymous placeholder used elsewhere (see default at ~line 2955 and the anonymous
// skip-load at "if ($ssid != \"000...0\")"). This does NOT grant account access: the anonymous ssid
// matches no real player, so protected actions still fail their per-action auth.
if ($ssid === "")
	$ssid = "00000000000000000000000000000000";
if (strlen($ssid) != 32)
	exit("&Error:invalid ssid length");
# Calender [Only mushrooms]
if ($calenderset == 0) {
	define('CAL', [
		[1, 15000000 * 2], // 1: 2h Gold
		[2, 5],            // 2: 5 Mushrooms
		[3, 250000 * 1],   // 3: 1x Exp
		[23, 1],           // 4: 1 Hourglass
		[1, 15000000 * 4], // 5: 4h Gold
		[11, 2],           // 6: +2 Stat
		[4, 125000 * 1],   // 7: 1x Wood
		[2, 12],           // 8: 12 Mushrooms
		[5, 125000 * 1],   // 9: 1x Stone
		[3, 250000 * 2],   // 10: 2x Exp
		[16, 1],           // 11: Pet Food
		[1, 15000000 * 6], // 12: 6h Gold
		[23, 3],           // 13: 3 Hourglasses
		[2, 25],           // 14: 25 Mushrooms
		[22, 1],           // 15: Random Potion
		[8, 10],           // 16: Runes
		[3, 250000 * 4],   // 17: 4x Exp
		[6, 50000 * 1],    // 18: 1x Souls
		[2, 40],           // 19: 40 Mushrooms
		[21, 1],           // 20: 1 Level Up
	]);
} elseif ($calenderset == 1) {
	define('CAL', [
		[2, 2],//1
		[2, 5],//2
		[2, 3],//3
		[2, 8],//4
		[2, 4],//5
		[2, 10],//6
		[2, 6],//7
		[2, 15],//8
		[2, 5],//9
		[2, 12],//10
		[2, 18],//11
		[2, 8],//12
		[2, 20],//13
		[2, 25],//14
		[2, 12],//15
		[2, 30],//16
		[2, 15],//17
		[2, 22],//18
		[2, 10],//19
		[2, 40],//20
	]);
}

function sf_calendar_get_base_rewards(): array
{
	static $orderedRewards = null;

	if ($orderedRewards !== null) {
		return $orderedRewards;
	}

	$orderedRewards = CAL;
	$orderRaw = trim((string) ($GLOBALS['calendarShuffleOrder'] ?? ''));
	if ($orderRaw === '') {
		return $orderedRewards;
	}

	$parts = preg_split('/\s*,\s*/', $orderRaw);
	if ($parts === false || count($parts) !== count($orderedRewards)) {
		return $orderedRewards;
	}

	$order = [];
	foreach ($parts as $part) {
		if ($part === '' || !ctype_digit($part)) {
			return $orderedRewards;
		}
		$order[] = (int) $part;
	}

	$expected = range(1, count($orderedRewards));
	$sortedOrder = $order;
	sort($sortedOrder);
	if ($sortedOrder !== $expected) {
		return $orderedRewards;
	}

	$reorderedRewards = [];
	foreach ($order as $sourceDay) {
		$reorderedRewards[] = CAL[$sourceDay - 1];
	}

	$orderedRewards = $reorderedRewards;
	return $orderedRewards;
}

function sf_calendar_get_day_count(): int
{
	return count(sf_calendar_get_base_rewards());
}

function sf_calendar_get_previous_day_marker(?int $time = null): int
{
	$baseTime = $time ?? (int) ($GLOBALS['CURRTIME'] ?? time());
	return Misc::getNow($baseTime - 86400);
}

function sf_calendar_normalize_day($rawDay, int $dayCount): int
{
	$day = (int) $rawDay;
	if ($day < 0) {
		return 0;
	}
	if ($dayCount < 1) {
		return 0;
	}
	if ($day > $dayCount) {
		return 0;
	}
	return $day;
}

function sf_calendar_is_legacy_unclaimed_start(array $player, int $dayCount): bool
{
	$storedDay = sf_calendar_normalize_day($player['calenderDay'] ?? 0, $dayCount);
	if ($storedDay !== 1) {
		return false;
	}

	$registerTs = strtotime((string) ($player['register_date'] ?? ''));
	if ($registerTs === false) {
		return false;
	}

	return ((int) ($player['calenderNext'] ?? 0)) === sf_calendar_get_previous_day_marker($registerTs);
}

function sf_calendar_get_seed(array $player, int $slot, string $tag): int
{
	return (int) sprintf(
		'%u',
		crc32(
			'calendar|' .
			((int) ($player['ID'] ?? 0)) . '|' .
			((int) ($player['lvl'] ?? 0)) . '|' .
			((int) ($player['class'] ?? 0)) . '|' .
			$slot . '|' . $tag
		)
	);
}

function sf_calendar_pick_value(int $seed, int $min, int $max): int
{
	if ($max < $min) {
		$max = $min;
	}
	return $min + ($seed % max(1, ($max - $min + 1)));
}

function sf_calendar_get_main_stat_meta(int $class): array
{
	switch (Entity::getMainStatNameForClass($class)) {
		case 'str':
			return [11, 'str'];
		case 'dex':
			return [12, 'dex'];
		default:
			return [13, 'intel'];
	}
}

function sf_calendar_get_feature_flags(array $player): array
{
	static $underworldCache = [];

	$playerId = (int) ($player['ID'] ?? 0);
	$hasUnderworld = false;
	if ($playerId > 0) {
		if (!array_key_exists($playerId, $underworldCache)) {
			$qry = $GLOBALS['db']->prepare('SELECT 1 FROM underworld WHERE owner = :owner LIMIT 1');
			$qry->bindValue(':owner', $playerId, PDO::PARAM_INT);
			$qry->execute();
			$underworldCache[$playerId] = ((int) $qry->fetchColumn() === 1);
		}
		$hasUnderworld = $underworldCache[$playerId];
	}

	$arenaUnlocked = false;
	if (array_key_exists('arena_manager_1', $player)) {
		$arenaUnlocked =
			((int) ($player['lvl'] ?? 0) >= 99) ||
			((int) ($player['arena_manager_1'] ?? 0) > 0) ||
			((float) ($player['arena_dollar'] ?? 0) > 0) ||
			((float) ($player['arena_rune_temp'] ?? 0) > 0) ||
			(sf_get_arena_rune_for_math($player['arena_rune'] ?? 0) > 0);
	}

	return [
		'fortress' => array_key_exists('wood', $player) && $player['wood'] !== null && ((int) ($player['lvl'] ?? 0) >= 25),
		'underworld' => $hasUnderworld,
		'blacksmith' => ((int) ($player['lvl'] ?? 0) >= 90),
		'pets' => ((int) ($player['lvl'] ?? 0) >= 75),
		'arena_manager' => $arenaUnlocked,
	];
}

function sf_calendar_scale_value(int $rewardId, int $baseValue, array $player): int
{
	$lvl = max(1, (int) ($player['lvl'] ?? 1));

	switch ($rewardId) {
		case 1:
			return max(5000, (int) round(Account::getWagesPerHour($lvl) * ($baseValue / 15000000)));
		case 3:
			return max(1000, (int) round(($lvl * $lvl * 25) * ($baseValue / 250000)));
		case 4:
		case 5:
			return max(1000, (int) round(($lvl * $lvl * 12.5) * ($baseValue / 125000)));
		case 6:
		case 7:
			return max(1000, (int) round(($lvl * $lvl * 5) * ($baseValue / 50000)));
		case 11:
		case 12:
		case 13:
			return max(1, (int) round(max($baseValue, $lvl / 10)));
		default:
			return max(0, $baseValue);
	}
}

/**
 * Acilmamis ozellik yerine verilecek ALTIN (silver cinsinden).
 *
 * ⛔ ONCEDEN: `max(10000000, ...)` — yani **sabit 10.000.000 silver = 100.000
 *    altin TABANI** vardi ve seviyeye BAKMIYORDU. Seviye 1 oyuncu icin
 *    olcekleme 5.000 silver (50 altin) hesapliyor, ama `max()` onu ezip
 *    100.000 altina cikariyordu.
 *
 * ⚠️ Etkisi buyuktu cunku bu deger takvimin COGU gununde devreye giriyor:
 *    kale · yeralti · demirci · arena · evcil hayvan odullerinin hepsi, oyuncu
 *    o ozelligi ACMAMISSA altina dusuyor. Yeni oyuncu neredeyse her gun
 *    100.000 altin aliyordu — ekonomi bozulur.
 *    (Kullanici bildirdi: *"1 level adama bile 100000 gold veriyor"*.)
 *
 * ⇒ Taban KALDIRILDI. `sf_calendar_scale_value()` zaten kendi icinde
 *   `max(5000, ...)` tasiyor; yani seviye 1'de 5.000 silver (50 altin) alt
 *   sinir korunuyor, sifir odul verilmiyor.
 */
function sf_calendar_get_fallback_silver(array $player): int
{
	return sf_calendar_scale_value(1, 15000000, $player);
}

function sf_calendar_build_potion_item(int $potionId, int $level, int $class): array
{
	$item = Item::genItem(12, max(1, $level), max(1, $class), 0, 0, 'shop');
	$item['type'] = 12;
	$item['item_id'] = $potionId;
	$item['dmg_min'] = 0;
	$item['dmg_max'] = 0;
	$item['a1'] = 11;
	$item['a3'] = 0;
	$item['a6'] = 0;

	if ($potionId === 16) {
		$item['a2'] = 12;
		$item['a4'] = 168;
		$item['a5'] = 25;
		$item['value_mush'] = 15;
		return $item;
	}

	$item['a2'] = (($potionId - 1) % 5) + 1;
	if ($potionId <= 5) {
		$item['a4'] = 168;
		$item['a5'] = 10;
	} elseif ($potionId <= 10) {
		$item['a4'] = 120;
		$item['a5'] = 15;
	} else {
		$item['a4'] = 72;
		$item['a5'] = 25;
	}
	$item['value_mush'] = 0;
	return $item;
}

function sf_calendar_resolve_reward(array $player, array $baseReward, int $slot, array $flags): array
{
	$baseId = (int) ($baseReward[0] ?? 0);
	$baseValue = max(0, (int) ($baseReward[1] ?? 0));
	$scaledValue = sf_calendar_scale_value($baseId, $baseValue, $player);
	$fallbackGold = sf_calendar_get_fallback_silver($player);

	switch ($baseId) {
		case 11:
		case 12:
		case 13:
			[$displayId, $field] = sf_calendar_get_main_stat_meta((int) ($player['class'] ?? 1));
			return [
				'display_id' => $displayId,
				'display_value' => $scaledValue,
				'grant_kind' => 'stat',
				'grant_field' => $field,
				'grant_value' => $scaledValue,
			];

		case 4:
			if (!$flags['fortress']) {
				return ['display_id' => 1, 'display_value' => $fallbackGold, 'grant_kind' => 'silver', 'grant_value' => $fallbackGold];
			}
			return ['display_id' => 4, 'display_value' => $scaledValue, 'grant_kind' => 'fortress_wood', 'grant_value' => $scaledValue];

		case 5:
			if (!$flags['fortress']) {
				return ['display_id' => 1, 'display_value' => $fallbackGold, 'grant_kind' => 'silver', 'grant_value' => $fallbackGold];
			}
			return ['display_id' => 5, 'display_value' => $scaledValue, 'grant_kind' => 'fortress_stone', 'grant_value' => $scaledValue];

		case 6:
			if (!$flags['underworld']) {
				return ['display_id' => 1, 'display_value' => $fallbackGold, 'grant_kind' => 'silver', 'grant_value' => $fallbackGold];
			}
			return ['display_id' => 6, 'display_value' => $scaledValue, 'grant_kind' => 'underworld_soul', 'grant_value' => $scaledValue];

		case 7:
			if (!$flags['blacksmith']) {
				return ['display_id' => 1, 'display_value' => $fallbackGold, 'grant_kind' => 'silver', 'grant_value' => $fallbackGold];
			}
			return ['display_id' => 7, 'display_value' => $scaledValue, 'grant_kind' => 'blacksmith_arcane', 'grant_value' => $scaledValue];

		case 8:
			if (!$flags['arena_manager']) {
				return ['display_id' => 1, 'display_value' => $fallbackGold, 'grant_kind' => 'silver', 'grant_value' => $fallbackGold];
			}
			$lvl = max(1, (int) ($player['lvl'] ?? 1));
			$maxRunes = min(150, max(10, 10 + (int) floor($lvl / 7)));
			$runeAmount = sf_calendar_pick_value(sf_calendar_get_seed($player, $slot, 'arena-rune'), 10, $maxRunes);
			return ['display_id' => 8, 'display_value' => $runeAmount, 'grant_kind' => 'arena_rune', 'grant_value' => $runeAmount];

		case 16:
		case 17:
		case 18:
		case 19:
		case 20:
			if (!$flags['pets']) {
				return ['display_id' => 1, 'display_value' => $fallbackGold, 'grant_kind' => 'silver', 'grant_value' => $fallbackGold];
			}
			$fruitMap = [
				16 => 'food_black',
				17 => 'food_orange',
				18 => 'food_green',
				19 => 'food_red',
				20 => 'food_blue',
			];
			$fruitIds = array_keys($fruitMap);
			$fruitId = $fruitIds[sf_calendar_get_seed($player, $slot, 'fruit-id') % count($fruitIds)];
			$fruitMax = min(10, max(1, (int) ceil(max(1, (int) ($player['lvl'] ?? 1)) / 15)));
			$fruitAmount = sf_calendar_pick_value(sf_calendar_get_seed($player, $slot, 'fruit-amount'), 1, $fruitMax);
			return [
				'display_id' => $fruitId,
				'display_value' => $fruitAmount,
				'grant_kind' => 'pet_food',
				'grant_field' => $fruitMap[$fruitId],
				'grant_value' => $fruitAmount,
			];

		case 21:
			if ((int) ($player['lvl'] ?? 0) >= 999) {
				$maxLevelGold = max(10000000, $fallbackGold);
				return ['display_id' => 1, 'display_value' => $maxLevelGold, 'grant_kind' => 'silver', 'grant_value' => $maxLevelGold];
			}
			return ['display_id' => 21, 'display_value' => max(1, $baseValue), 'grant_kind' => 'level', 'grant_value' => max(1, $baseValue)];

		case 22:
			return ['display_id' => 22, 'display_value' => 0, 'grant_kind' => 'potion_item', 'grant_value' => 1, 'potion_id' => 16];

		case 24:
		case 25:
		case 26:
		case 27:
		case 28:
			$normalPotionMap = [
				24 => 11,
				25 => 12,
				26 => 13,
				27 => 14,
				28 => 15,
			];
			$potionIds = array_keys($normalPotionMap);
			$displayId = $potionIds[sf_calendar_get_seed($player, $slot, 'potion-id') % count($potionIds)];
			return [
				'display_id' => $displayId,
				'display_value' => 0,
				'grant_kind' => 'potion_item',
				'grant_value' => 1,
				'potion_id' => $normalPotionMap[$displayId],
			];

		case 1:
			return ['display_id' => 1, 'display_value' => $scaledValue, 'grant_kind' => 'silver', 'grant_value' => $scaledValue];

		case 2:
			$mushAmount = sf_calendar_pick_value(sf_calendar_get_seed($player, $slot, 'calendar-mush'), 1, 40);
			return ['display_id' => 2, 'display_value' => $mushAmount, 'grant_kind' => 'mush', 'grant_value' => $mushAmount];

		case 3:
			return ['display_id' => 3, 'display_value' => $scaledValue, 'grant_kind' => 'exp', 'grant_value' => $scaledValue];

		case 23:
			return ['display_id' => 23, 'display_value' => $baseValue, 'grant_kind' => 'hourglass', 'grant_value' => $baseValue];

		default:
			return ['display_id' => $baseId, 'display_value' => $baseValue, 'grant_kind' => 'noop', 'grant_value' => $baseValue];
	}
}

function sf_calendar_get_rewards(array $player): array
{
	$flags = sf_calendar_get_feature_flags($player);
	$rewards = [];
	foreach (sf_calendar_get_base_rewards() as $slot => $pair) {
		$rewards[] = sf_calendar_resolve_reward($player, $pair, $slot + 1, $flags);
	}
	return $rewards;
}

function sf_calendar_get_info_string(array $player): string
{
	$result = '';
	foreach (sf_calendar_get_rewards($player) as $reward) {
		$result .= $reward['display_id'] . '/' . $reward['display_value'] . '/';
	}
	return rtrim($result, '/');
}

function sf_get_shop_catalog_packages(): array
{
	return sf_local_shop_packages();
}

/**
 * Returns the currently active shop event theme.
 * Possible values: default, christmas, blackfriday, newyear, summer, winter
 */
function sf_get_current_shop_event(): string
{
	// Change this value to switch your shop design!
	return 'blackfriday';
}

function sf_shop_copy_catalog_entries($entries): array
{
	if (!is_array($entries)) {
		return [];
	}

	$normalized = [];
	foreach ($entries as $entry) {
		if (!is_array($entry)) {
			continue;
		}

		$copy = $entry;
		$copy['type'] = (string) ($entry['type'] ?? '');
		$copy['amount'] = (int) ($entry['amount'] ?? 0);

		if ($copy['type'] === '') {
			continue;
		}

		$normalized[] = $copy;
	}

	return $normalized;
}

function sf_shop_extract_package_contents(array $package): array
{
	if (isset($package['content']) && is_array($package['content'])) {
		return sf_shop_copy_catalog_entries($package['content']);
	}

	if (isset($package['contents']) && is_array($package['contents'])) {
		return sf_shop_copy_catalog_entries($package['contents']);
	}

	if (isset($package['contentType'])) {
		return [
			[
				'type' => (string) ($package['contentType'] ?? ''),
				'amount' => (int) ($package['contentAmount'] ?? 0),
			]
		];
	}

	return [];
}

function sf_shop_extract_package_costs(array $package): array
{
	if (isset($package['cost']) && is_array($package['cost'])) {
		return sf_shop_copy_catalog_entries($package['cost']);
	}

	if (isset($package['costs']) && is_array($package['costs'])) {
		return sf_shop_copy_catalog_entries($package['costs']);
	}

	if (isset($package['costType'])) {
		return [
			[
				'type' => (string) ($package['costType'] ?? ''),
				'amount' => (int) ($package['costAmount'] ?? 0),
			]
		];
	}

	return [];
}

function sf_shop_extract_package_public_costs(array $package): array
{
	if (function_exists('sf_local_shop_get_display_costs')) {
		return sf_local_shop_get_display_costs($package);
	}

	return sf_shop_extract_package_costs($package);
}

function sf_shop_build_display_price(array $package, array $costs): ?array
{
	if (isset($package['price']) && is_array($package['price'])) {
		$price = [
			'amount' => (int) ($package['price']['amount'] ?? 0),
			'currency' => (string) ($package['price']['currency'] ?? ''),
		];

		if ($price['amount'] > 0 || $price['currency'] !== '') {
			return $price;
		}
	}

	if (array_key_exists('priceAmount', $package) || array_key_exists('priceCurrency', $package)) {
		$price = [
			'amount' => (int) ($package['priceAmount'] ?? 0),
			'currency' => (string) ($package['priceCurrency'] ?? ''),
		];

		if ($price['amount'] > 0 || $price['currency'] !== '') {
			return $price;
		}
	}

	if (!empty($costs)) {
		return [
			'amount' => (int) ($costs[0]['amount'] ?? 0),
			'currency' => (string) ($costs[0]['type'] ?? ''),
		];
	}

	return null;
}

function sf_shop_get_catalog_bonus_settings(): array
{
	if (function_exists('sf_local_shop_get_catalog_bonus_settings')) {
		return sf_local_shop_get_catalog_bonus_settings();
	}

	return [
		'enabled' => false,
		'factor' => 1.0,
		'applyOnPurchase' => false,
	];
}

function sf_shop_prepare_contents(array $package, array $contents): array
{
	if (function_exists('sf_local_shop_prepare_contents')) {
		return sf_local_shop_prepare_contents($package, $contents);
	}

	return $contents;
}

function sf_shop_is_package_bonus_enabled(array $package): bool
{
	if (function_exists('sf_local_shop_is_package_bonus_enabled')) {
		return sf_local_shop_is_package_bonus_enabled($package);
	}

	return false;
}

function sf_shop_get_content_effective_amount(array $article, array $content): int
{
	$amount = max(0, (int) ($content['amount'] ?? 0));
	$bonus = 0;

	if (function_exists('sf_local_shop_get_content_bonus_amount')) {
		$bonus = sf_local_shop_get_content_bonus_amount($article, $content);
	} else {
		$bonus = max(0, (int) ($content['bonus'] ?? 0));
	}

	return $amount + $bonus;
}

function sf_shop_get_article_category_config(array $article): array
{
	$identifier = (string) ($article['identifier'] ?? '');
	$internalIdentifier = (string) ($article['internalIdentifier'] ?? '');
	$categoryIdentifier = trim((string) ($article['categoryIdentifier'] ?? ''));

	if ($categoryIdentifier === '') {
		if (strpos($identifier, 'starterpacks_bonus_v2_') === 0 || strpos($internalIdentifier, 'starterpack_') === 0) {
			$categoryIdentifier = 'StarterPacksBonusV2';
		} elseif (strpos($identifier, 'blackmarketmixed_') === 0) {
			$categoryIdentifier = 'BlackMarketMixed';
		} else {
			$categoryIdentifier = 'MushroomDealer';
		}
	}

	$defaults = [
		'identifier' => $categoryIdentifier,
		'sort' => 0,
		'ruleset' => [],
		'isSpecialOffer' => 0,
		'payByResource' => false,
	];

	switch ($categoryIdentifier) {
		case 'StarterPacksBonusV2':
			$defaults['sort'] = 1;
			$defaults['isSpecialOffer'] = 1;
			break;

		case 'BlackMarketMixed':
			$defaults['sort'] = 2;
			$defaults['ruleset'] = [
				[
					'type' => 'passiveRefreshTimeWeek',
					'values' => ['1'],
					'status' => false,
				]
			];
			$defaults['isSpecialOffer'] = 1;
			$defaults['payByResource'] = true;
			break;
	}

	return [
		'identifier' => $categoryIdentifier,
		'sort' => (int) ($article['categorySort'] ?? $defaults['sort']),
		'ruleset' => (isset($article['categoryRuleset']) && is_array($article['categoryRuleset'])) ? $article['categoryRuleset'] : $defaults['ruleset'],
		'isSpecialOffer' => (int) ($article['categoryIsSpecialOffer'] ?? $defaults['isSpecialOffer']),
		'payByResource' => (bool) ($article['categoryPayByResource'] ?? $defaults['payByResource']),
	];
}

function sf_shop_collect_provider_data(array $articles): array
{
	$seen = [];
	$providerData = [];
	$position = 1;

	foreach ($articles as $article) {
		$providers = $article['providers'] ?? [];
		if (!is_array($providers)) {
			$providers = [$providers];
		}

		foreach ($providers as $providerId) {
			$providerId = (int) $providerId;
			if ($providerId <= 0 || isset($seen[$providerId])) {
				continue;
			}

			$seen[$providerId] = true;
			$providerData[] = [
				'id' => $providerId,
				'position' => $position++,
			];
		}
	}

	if (empty($providerData)) {
		$providerData[] = [
			'id' => 2,
			'position' => 1,
		];
	}

	return $providerData;
}

function sf_shop_filter_public_article(array $article): array
{
	unset(
		$article['categoryIdentifier'],
		$article['categorySort'],
		$article['categoryRuleset'],
		$article['categoryIsSpecialOffer'],
		$article['categoryPayByResource']
	);

	return $article;
}

function sf_shop_should_hide_article_after_purchase(array $article): bool
{
	$identifier = (string) ($article['identifier'] ?? '');
	if ($identifier === '') {
		return false;
	}

	static $alwaysVisibleIdentifiers = [
	'sms_item_23' => true,
	'sms_item_24' => true,
	'sms_item_25' => true,
	'sms_item_26' => true,
	'sms_item_27' => true,
	'sms_item_28' => true,
	];

	return !isset($alwaysVisibleIdentifiers[$identifier]);
}

function sf_shop_get_player_catalog_context(PDO $db, int $playerId): ?array
{
	if ($playerId <= 0) {
		return null;
	}

	$stmt = $db->prepare('SELECT ID, lvl FROM players WHERE ID = :id LIMIT 1');
	$stmt->execute([':id' => $playerId]);
	$player = $stmt->fetch(PDO::FETCH_ASSOC);

	return $player ?: null;
}

function sf_shop_get_article_access_state_for_player(array $article, array $player, array $purchaseRecord = []): array
{
	$state = sf_local_shop_get_package_access_state($article, $player, $purchaseRecord);
	if (!$state['visible']) {
		return $state;
	}

	$purchaseLimit = $state['purchaseLimit'];
	$purchaseCount = max(0, (int) ($purchaseRecord['purchaseCount'] ?? 0));
	$identifier = (string) ($article['identifier'] ?? '');

	if ($purchaseLimit === null && $purchaseCount > 0 && sf_shop_should_hide_article_after_purchase($article)) {
		$state['visible'] = false;
		$state['purchasable'] = false;
		$state['error'] = 'shop_already_purchased';
		$state['message'] = 'Dieses Angebot wurde bereits gekauft und aus dem Shop entfernt.';
		$state['removedArticles'] = $identifier !== '' ? [$identifier] : [];
	}

	return $state;
}

function sf_build_shop_catalog_articles(bool $includeResourceCost = false, int $playerId = 0): array
{
	$articles = [];
	$player = null;
	$purchaseRecords = [];

	if ($playerId > 0 && isset($GLOBALS['db']) && $GLOBALS['db'] instanceof PDO) {
		$player = sf_shop_get_player_catalog_context($GLOBALS['db'], $playerId);
		if ($player !== null) {
			$purchaseRecords = sf_local_shop_get_purchase_records($GLOBALS['db'], $playerId);
		}
	}

	foreach (sf_get_shop_catalog_packages() as $sort => $package) {
		$id = (string) ($package['identifier'] ?? '');
		if ($id === '') {
			continue;
		}

		if ($player !== null) {
			$accessState = sf_shop_get_article_access_state_for_player($package, $player, $purchaseRecords[$id] ?? []);
			if (!$accessState['visible']) {
				continue;
			}
		}

		// Keep the original package asset bundle and only suppress the event-specific override.
		// Old clients still need BlackMarketMixed to look like a valid blackmarket entry.
		$assetBundle = $package['assetBundle'] ?? '-';
		if (!is_string($assetBundle) || trim($assetBundle) === '') {
			$assetBundle = '-';
		}

		$contents = sf_shop_prepare_contents($package, sf_shop_extract_package_contents($package));
		$costs = $includeResourceCost ? sf_shop_extract_package_costs($package) : sf_shop_extract_package_public_costs($package);
		$providers = $package['providers'] ?? [2];
		if (!is_array($providers)) {
			$providers = [$providers];
		}

		$article = [
			'identifier' => $id,
			'internalIdentifier' => $package['internalIdentifier'] ?? $id,
			'localizeKeyTitle' => $package['localizeKeyTitle'] ?? '-',
			'sort' => $sort,
			'assetBundle' => $assetBundle,
			'trackingId' => $package['trackingId'] ?? 0,
			'ruleset' => $package['ruleset'] ?? [],
			'sku' => $package['sku'] ?? $id,
			'skuOriginal' => array_key_exists('skuOriginal', $package) ? $package['skuOriginal'] : ($package['sku'] ?? $id),
			'content' => $contents,
			'id' => array_key_exists('id', $package) ? $package['id'] : $id,
			'providers' => $providers,
			'metadata' => (isset($package['metadata']) && is_array($package['metadata'])) ? $package['metadata'] : [],
			'active' => array_key_exists('active', $package) ? (bool) $package['active'] : true,
			'categoryIdentifier' => $package['categoryIdentifier'] ?? null,
			'categorySort' => $package['categorySort'] ?? null,
			'categoryRuleset' => $package['categoryRuleset'] ?? null,
			'categoryIsSpecialOffer' => $package['categoryIsSpecialOffer'] ?? null,
			'categoryPayByResource' => $package['categoryPayByResource'] ?? null,
		];

		if (sf_shop_is_package_bonus_enabled($package) && array_key_exists('bonusFactor', $package)) {
			$article['bonusFactor'] = (float) $package['bonusFactor'];
		}
		if (sf_shop_is_package_bonus_enabled($package) && array_key_exists('ignore_bonus', $package)) {
			$article['ignore_bonus'] = (bool) $package['ignore_bonus'];
		}
		if (array_key_exists('priceStructure', $package)) {
			$article['priceStructure'] = $package['priceStructure'];
			$article['priceStructureOriginal'] = $package['priceStructureOriginal'] ?? $package['priceStructure'];
		} elseif (array_key_exists('priceStructureOriginal', $package)) {
			$article['priceStructureOriginal'] = $package['priceStructureOriginal'];
		}

		$price = sf_shop_build_display_price($package, $costs);
		if ($price !== null) {
			$article['price'] = $price;
		}

		$categoryConfig = sf_shop_get_article_category_config($article);
		$shouldExposeResourceCost = $includeResourceCost || (bool) $categoryConfig['payByResource'];
		if ($shouldExposeResourceCost && (!empty($costs) || $includeResourceCost)) {
			$article['cost'] = $costs;
		}

		$articles[] = $article;
	}
	return $articles;
}

function sf_shop_normalize_type(string $type): string
{
	$type = strtoupper(trim($type));
	$type = str_replace(['-', ' '], '_', $type);

	$aliases = [
		'COIN' => 'COINS',
		'MUSHROOM' => 'COINS',
		'MUSHROOMS' => 'COINS',
		'HOURGLASS' => 'HOURGLASSES',
		'LUCKY_COIN' => 'LUCKY_COINS',
		'SILVER' => 'GOLD',

		'SOUL' => 'SOULS',
		'UNDERWORLD_SOUL' => 'SOULS',
		'UNDERWORLD_SOULS' => 'SOULS',

		'WOOD' => 'FORTRESS_WOOD',
		'FORTRESSWOOD' => 'FORTRESS_WOOD',

		'STONE' => 'FORTRESS_STONE',
		'FORTRESSSTONE' => 'FORTRESS_STONE',

		'METAL' => 'SMITH_METAL',
		'BLACKSMITH_METAL' => 'SMITH_METAL',
		'SMITHMETAL' => 'SMITH_METAL',

		'ARCANE' => 'SMITH_ARCANE',
		'ARCANE_METAL' => 'SMITH_ARCANE',
		'BLACKSMITH_ARCANE' => 'SMITH_ARCANE',
		'SMITHARCANE' => 'SMITH_ARCANE',

		'LEVEL' => 'XP',
		'LEVELS' => 'XP',

		'WING_POTION' => 'LIFEPOTION',
		'WINGPOTION' => 'LIFEPOTION',
		'LIFE_POTION' => 'LIFEPOTION',
	];

	return $aliases[$type] ?? $type;
}

function sf_shop_get_resource_column(string $type): ?string
{
	switch (sf_shop_normalize_type($type)) {
		case 'COINS':
			return 'mush';
		case 'HOURGLASSES':
			return 'hourglass';
		case 'LUCKY_COINS':
			return 'luckycoin';
		case 'GOLD':
			return 'silver';
		default:
			return null;
	}
}

function sf_shop_get_resource_amount(string $type, int $amount): int
{
	$amount = max(0, $amount);

	switch (sf_shop_normalize_type($type)) {
		case 'GOLD':
			// Gold is stored internally in silver units.
			return $amount * 100;
		default:
			return $amount;
	}
}

function sf_shop_build_resource_snapshot(array $player): array
{
	$mush = (int) ($player['mush'] ?? 0);
	$silver = (int) ($player['silver'] ?? 0);
	$hourglass = (int) ($player['hourglass'] ?? 0);
	$luckycoin = (int) ($player['luckycoin'] ?? 0);

	return [
		'1' => $mush,
		'2' => $silver,
		'3' => $hourglass,
		'mushrooms' => $mush,
		'gold' => $silver,
		'silver' => $silver,
		'hourglasses' => $hourglass,
		'luckyCoins' => $luckycoin,
	];
}

function sf_shop_get_resource_label(string $type): string
{
	switch (sf_shop_normalize_type($type)) {
		case 'COINS':
			return 'Pilze';
		case 'HOURGLASSES':
			return 'Sanduhren';
		case 'LUCKY_COINS':
			return 'Lucky Coins';
		case 'GOLD':
			return 'Gold';
		case 'SOULS':
			return 'Seelen';
		case 'FORTRESS_WOOD':
			return 'Holz';
		case 'FORTRESS_STONE':
			return 'Steine';
		case 'SMITH_METAL':
			return 'Metall';
		case 'SMITH_ARCANE':
			return 'Arcane Metal';
		case 'XP':
			return 'Level';
		case 'LIFEPOTION':
			return 'Flügeltrank';
		default:
			if (preg_match('/^MOUNT_(\d+)$/', sf_shop_normalize_type($type), $matches)) {
				return 'Mount ' . $matches[1];
			}
			return $type;
	}
}

function sf_shop_find_article(array $args): ?array
{
	$articles = sf_build_shop_catalog_articles(true);
	$candidates = [];

	foreach ($args as $arg) {
		$value = strtolower(trim((string) $arg, " \t\n\r\0\x0B\"'"));
		if ($value === '') {
			continue;
		}
		$candidates[$value] = true;

		foreach (preg_split('/[=:&?,;\/]+/', $value) as $part) {
			$part = trim((string) $part);
			if ($part !== '') {
				$candidates[$part] = true;
			}
		}
	}

	$candidates = array_keys($candidates);

	foreach ($articles as $article) {
		foreach (['identifier', 'internalIdentifier', 'sku', 'skuOriginal', 'id'] as $key) {
			if (!isset($article[$key]))
				continue;
			$value = strtolower((string) $article[$key]);
			if ($value !== '' && in_array($value, $candidates, true)) {
				return $article;
			}
		}
	}

	foreach ($candidates as $candidate) {
		if (!ctype_digit($candidate)) {
			continue;
		}

		$index = (int) $candidate;
		if (isset($articles[$index])) {
			return $articles[$index];
		}
		if ($index > 0 && isset($articles[$index - 1])) {
			return $articles[$index - 1];
		}
	}

	return null;
}

function sf_emit_shop_json_response(array $payload, string $completedVia): void
{
	$json = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
	$status = 'ok';

	if ($json === false) {
		http_response_code(500);
		$json = '{"success":false,"error":"shopcatalog_encode_failed"}';
		$status = 'error';
	}

	if (ob_get_level() > 0) {
		ob_clean();
	}

	header('Content-Type: application/json; charset=utf-8');
	sf_finish_request_trace([
		'completed_via' => $completedVia,
		'status' => $status,
		'response' => $json,
	]);

	echo $json;
	exit;
}

function sf_shop_next_weekly_refresh_timestamp(int $now): int
{
	return sf_local_shop_next_weekly_refresh_timestamp($now);
}

function ensureShopPurchaseSchema(PDO $db): void
{
	sf_local_shop_ensure_purchase_schema($db);
}

function sf_shop_get_article_purchase_expiry(array $article, int $now): int
{
	$identifier = (string) ($article['identifier'] ?? '');
	$expiresAt = sf_local_shop_get_package_purchase_expiry($article, $now);
	if ($expiresAt > 0) {
		return $expiresAt;
	}

	if (strpos($identifier, 'blackmarketmixed_') === 0) {
		return sf_shop_next_weekly_refresh_timestamp($now);
	}

	return 0;
}

function sf_shop_get_hidden_article_identifiers(PDO $db, int $playerId): array
{
	$hidden = [];
	if ($playerId <= 0) {
		return $hidden;
	}

	foreach (sf_local_shop_get_purchase_records($db, $playerId) as $identifier => $record) {
		if ((int) ($record['purchaseCount'] ?? 0) > 0) {
			$hidden[(string) $identifier] = true;
		}
	}

	return $hidden;
}

function sf_shop_is_article_hidden_for_player(PDO $db, int $playerId, string $articleIdentifier): bool
{
	if ($playerId <= 0 || $articleIdentifier === '') {
		return false;
	}

	$record = sf_local_shop_get_purchase_record($db, $playerId, $articleIdentifier);
	return (int) ($record['purchaseCount'] ?? 0) > 0;
}

function sf_shop_mark_article_purchased(PDO $db, int $playerId, array $article, int $now): void
{
	$articleIdentifier = (string) ($article['identifier'] ?? '');
	if ($playerId <= 0 || $articleIdentifier === '') {
		return;
	}

	if (!sf_shop_should_hide_article_after_purchase($article)) {
		$purchaseLimit = sf_local_shop_get_package_purchase_limit($article);
		$expiresAt = sf_shop_get_article_purchase_expiry($article, $now);
		if ($purchaseLimit === null && $expiresAt <= 0) {
			return;
		}
	}

	$expiresAt = sf_shop_get_article_purchase_expiry($article, $now);
	sf_local_shop_increment_purchase_record($db, $playerId, $articleIdentifier, $now, $expiresAt);
}

function sf_build_shop_catalog_payload(int $playerId = 0): array
{
	$now = isset($GLOBALS['CURRTIME']) ? (int) $GLOBALS['CURRTIME'] : time();
	$refreshAtTs = sf_shop_next_weekly_refresh_timestamp($now);

	$articles = sf_build_shop_catalog_articles(false, $playerId);
	$providerData = sf_shop_collect_provider_data($articles);
	$publicArticles = [];
	$categoriesByIdentifier = [];
	$catalogBonusSettings = sf_shop_get_catalog_bonus_settings();
	$catalogBonusFactor = (float) ($catalogBonusSettings['factor'] ?? 1.0);

	foreach ($articles as $article) {
		$id = (string) ($article['identifier'] ?? '');
		if ($id === '') {
			continue;
		}

		$categoryConfig = sf_shop_get_article_category_config($article);
		$categoryIdentifier = (string) $categoryConfig['identifier'];
		if (!isset($categoriesByIdentifier[$categoryIdentifier])) {
			$categoriesByIdentifier[$categoryIdentifier] = [
				'identifier' => $categoryIdentifier,
				'sort' => (int) $categoryConfig['sort'],
				'ruleset' => $categoryConfig['ruleset'],
				'isSpecialOffer' => (int) $categoryConfig['isSpecialOffer'],
				'payByResource' => (bool) $categoryConfig['payByResource'],
				'articleList' => [],
			];
		}

		$categoriesByIdentifier[$categoryIdentifier]['articleList'][] = $id;
		$publicArticles[] = sf_shop_filter_public_article($article);
	}

	$categories = array_values($categoriesByIdentifier);
	usort($categories, static function (array $left, array $right): int {
		$sortCompare = ($left['sort'] ?? 0) <=> ($right['sort'] ?? 0);
		if ($sortCompare !== 0) {
			return $sortCompare;
		}

		return strcmp((string) ($left['identifier'] ?? ''), (string) ($right['identifier'] ?? ''));
	});

	foreach ($categories as &$category) {
		$category['refreshAt'] = date('Y-m-d H:i:s', $refreshAtTs);
		$category['refreshAtInSeconds'] = max(0, $refreshAtTs - $now);
	}
	unset($category);

	return [
		'success' => true,
		'refreshCatalog' => true,
		'catalog' => [
			'timestampLastUpdate' => $now,
			'timestampGenerated' => $now,
			'version' => 5,
			'clientReloadKey' => $now,
			'categories' => $categories,
			'articles' => $publicArticles,
			'affiliateCodes' => [
				'12' => [
					'id' => 12,
					'code' => 'zsombey',
				],
			],
			'cached_filename' => '/home/www/sfgame-server/src/Playa/SFServer/Helpers/../../../../web/assets/shop_dashboard_catalogue_2_2004_5.json',
			'providers' => $providerData,
			'bonusFactor' => $catalogBonusFactor,
		],
	];
}

function sf_emit_shop_catalog_response(int $playerId = 0): void
{
	if ($playerId > 0 && isset($GLOBALS['db']) && $GLOBALS['db'] instanceof PDO) {
		ensureShopPurchaseSchema($GLOBALS['db']);
	}
	$payload = sf_build_shop_catalog_payload($playerId);
	sf_emit_shop_json_response($payload, 'shopcatalog_json_exit');
}

function sf_shop_apply_blacksmith_reward(string $blacksmithRaw, int $metalGain, int $arcaneGain): string
{
	$parts = explode('/', trim($blacksmithRaw));
	while (count($parts) < 4) {
		$parts[] = '0';
	}

	$metal = max(0, (int) ($parts[0] ?? 0)) + max(0, $metalGain);
	$arcane = max(0, (int) ($parts[1] ?? 0)) + max(0, $arcaneGain);
	$daily = max(0, (int) ($parts[2] ?? 0));
	$stamp = max(0, (int) ($parts[3] ?? 0));

	return $metal . '/' . $arcane . '/' . $daily . '/' . $stamp;
}

function sf_shop_mount_weeks_from_amount(int $amount): int
{
	$amount = max(0, $amount);
	return max(1, (int) ceil($amount / 8));
}

function sf_shop_create_life_potion_item(): array
{
	return [
		'type' => 12,
		'item_id' => 16,
		'dmg_min' => 0,
		'dmg_max' => 0,
		'a1' => 11,
		'a2' => 12,
		'a3' => 0,
		'a4' => 168,
		'a5' => 25,
		'a6' => 0,
		'value_silver' => 0,
		'value_mush' => 15,
	];
}

function sf_shop_collect_inventory_slots(PDO $db, int $playerId): array
{
	$stmt = $db->prepare('SELECT slot FROM items WHERE owner = :owner AND slot < 1000');
	$stmt->execute([':owner' => $playerId]);

	$used = [];
	foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $slot) {
		$used[(int) $slot] = true;
	}

	return $used;
}

function sf_shop_find_free_inventory_slot(array &$usedSlots, int $fortressBackpackSize)
{
	for ($slot = 0; $slot < 5; $slot++) {
		if (!isset($usedSlots[$slot])) {
			$usedSlots[$slot] = true;
			return $slot;
		}
	}

	$fortressBackpackSize = max(0, $fortressBackpackSize);
	for ($slot = 100; $slot < 100 + $fortressBackpackSize; $slot++) {
		if (!isset($usedSlots[$slot])) {
			$usedSlots[$slot] = true;
			return $slot;
		}
	}

	return false;
}

function sf_shop_insert_inventory_item(PDO $db, int $playerId, int $slot, array $item): void
{
	$stmt = $db->prepare('
		INSERT INTO items(owner, slot, type, item_id, dmg_max, dmg_min, a1, a2, a3, a4, a5, a6, value_silver, value_mush)
		VALUES(:owner, :slot, :type, :item_id, :dmg_max, :dmg_min, :a1, :a2, :a3, :a4, :a5, :a6, :value_silver, :value_mush)
	');

	$stmt->execute([
		':owner' => $playerId,
		':slot' => $slot,
		':type' => (int) ($item['type'] ?? 0),
		':item_id' => (int) ($item['item_id'] ?? 0),
		':dmg_max' => (int) ($item['dmg_max'] ?? 0),
		':dmg_min' => (int) ($item['dmg_min'] ?? 0),
		':a1' => (int) ($item['a1'] ?? 0),
		':a2' => (int) ($item['a2'] ?? 0),
		':a3' => (int) ($item['a3'] ?? 0),
		':a4' => (int) ($item['a4'] ?? 0),
		':a5' => (int) ($item['a5'] ?? 0),
		':a6' => (int) ($item['a6'] ?? 0),
		':value_silver' => (int) ($item['value_silver'] ?? 0),
		':value_mush' => (int) ($item['value_mush'] ?? 0),
	]);
}

function sf_emit_shop_checkout_response(int $playerId, array $args): void
{
	global $db;

	if ($playerId <= 0) {
		sf_emit_shop_json_response([
			'success' => false,
			'error' => 'shop_player_missing',
		], 'shopcheckout_json_exit');
	}

	$article = sf_shop_find_article($args);
	if ($article === null) {
		sf_emit_shop_json_response([
			'success' => false,
			'error' => 'shop_article_not_found',
			'args' => array_values($args),
		], 'shopcheckout_json_exit');
	}

	// ─── ÖDEME KAPISI (gerçek-para paketleri) ────────────────────────────────
	// `price` + gerçek para birimi = gerçek-para paketi → ÖDEME DOĞRULANMADAN İÇERİK VERİLMEZ.
	// (`cost` ile alınan oyun-içi paketler bu kapıdan geçmez, aşağıdaki normal akışa devam eder.)
	// Bu kapı olmadan ShopCheckout içeriği bedava veriyordu (bkz DECISIONS D-16).
	$realMoneyPrice = sf_shop_build_display_price($article, []);
	$priceCurrency  = strtoupper((string) ($realMoneyPrice['currency'] ?? ''));
	$isRealMoney    = $realMoneyPrice !== null
		&& (int) ($realMoneyPrice['amount'] ?? 0) > 0
		&& in_array($priceCurrency, ['EUR', 'USD', 'GBP', 'CHF', 'TRY'], true);

	if ($isRealMoney) {
		$paidContents = sf_shop_prepare_contents($article, sf_shop_extract_package_contents($article));

		// N1a/N1b: BTC'ye özel bayrak yerine "açık YÖNTEM var mı" — LTC veya
		// yalnız Rewarble hediye kartı açıkken de ödeme çalışsın (aksi halde
		// satın alma reddedilirdi).
		if (sf_pay_method_count() > 0) {
			$order = sf_pay_create_order($db, $playerId, $article, $realMoneyPrice, $paidContents);
			if ($order !== null) {
				// Client `checkoutPage`'i ödeme penceresinde açar (thegame.js openPaymentWindow).
				// İçerik, ödeme zincirde onaylanınca payment/pay.php tarafından verilir.
				/* ⚠️⚠️ ISTEK HOST'U KULLANILIR, `$clientWeb` DEGIL  (D-248)
				   `$clientWeb` SABIT (`s1.roadpvp.online`). Coklu sunucuda bu
				   sessiz ama olumcul bir hata: s3'te oynayan oyuncunun siparisi
				   **s3'un veritabaninda** olusuyor (DB HTTP_HOST'tan secilir,
				   D-240), ama odeme sayfasi **s1'de** aciliyordu ⇒ pay.php
				   siparisi s1'in DB'sinde arayip bulamiyor ⇒ oyuncu para
				   gonderecekken *"Invalid or expired payment link"* goruyor.
				   ★ `req.php` ZATEN oyuncunun dunyasinda kosuyor: istek host'unu
				     kullanmak siparisi olusturan sunucu ile odeme sayfasini AYNI
				     yere baglar ⇒ ayni veritabani, sorun kokten biter.
				   ⚠️ Host DOGRULANIR: `Host` basligi istemciden gelir. Yalnizca
				     tanidigimiz kalibi kabul ediyoruz; eslesmezse `$clientWeb`e
				     duseriz. Aksi halde saldirgan odeme baglantisini kendi
				     alanina yonlendirebilirdi. */
				/* ⚠️ AYRI BIR `localhost` DALI YOK — bilerek. Yerelde `$clientWeb`
				   ZATEN `localhost` (`.claude/local/settings.local.php` oyle
				   eziyor), dolayisiyla asagidaki genel kural yereli kendiliginden
				   kabul ediyor. Ozel bir localhost dali eklemek CANLIDA zararli
				   olurdu: `Host: localhost` gonderen biri icin odeme baglantisi
				   localhost'a bakardi. (Ilk yazimda oyle yapilmisti, kaldirildi.) */
				$__payHost = (string) ($GLOBALS['clientWeb'] ?? '');
				$__reqHost = strtolower((string) ($_SERVER['HTTP_HOST'] ?? ''));
				/* Karakter kumesi: harf/rakam/nokta/tire + istege bagli port. */
				if ($__reqHost !== '' && preg_match('/^[a-z0-9.-]+(:\d{1,5})?$/', $__reqHost)) {
					/* Taban alan adi kendi ayarimizdan turer: canlida
					   `s1.roadpvp.online` → `roadpvp.online`, yerelde `localhost`. */
					$__base = (string) preg_replace('/^s\d+\./', '', $__payHost);
					/* ⚠️ `sN.` yalnizca GERCEKTEN TANIMLI sunucu numarasi icin kabul
					   edilir (`$sfServerPasswords` tek kaynak). `s99.` gibi tanimsiz
					   bir alt alan adi kendi alanimizda olsa da odeme baglantisina
					   yazilmaz — var olmayan sunucuya giden odeme sayfasi oyuncuyu
					   cikmaz sokaga sokar. */
					if ($__base !== '' && $__reqHost === $__base) {
						$__payHost = $__reqHost;                       // ana alan adi
					} elseif ($__base !== ''
						&& preg_match('/^s(\d+)\.' . preg_quote($__base, '/') . '$/', $__reqHost, $__sm)
						&& isset(((array) ($GLOBALS['sfServerPasswords'] ?? []))[(int) $__sm[1]])) {
						$__payHost = $__reqHost;                       // tanimli sunucu
					}
					/* Eslesmezse `$clientWeb` yedegi kalir — saldirgan host'u
					   odeme baglantisina asla yazilmaz. */
				}
				$checkoutUrl = 'https://' . $__payHost
					. '/payment/pay.php?order=' . (int) $order['id']
					// Jeton `sf_pay_token()` ile üretilir (TEK KAYNAK). Tabanı adres
					// DEĞİL `id|created_at`; çünkü coin seçilince adres değişir ve
					// adres tabanlı jeton tam o anda geçersizleşirdi. (N1a)
					. '&t=' . sf_pay_token($order);
				$__checkoutWorld = (int) ($GLOBALS['sfRequestWorldNo'] ?? 0);
				if ($__checkoutWorld > 0) {
					$checkoutUrl .= '&sf_world=' . $__checkoutWorld;
				}

				// Client 15.200'ün ShopCheckout yanıtında hangi URL alanını okuduğu belgeli değil
				// (`checkoutPage` 30.700 şeması; client data'sında o string YOK → about:blank açıyordu).
				// Client metadata'sında geçen alan adlarının TÜMÜ gönderilir; hangisini okursa okusun
				// aynı ödeme ekranına gider. (Fazla alanlar client'ta zararsızca yok sayılır.)
				$oid = (int) $order['id'];
				sf_emit_shop_json_response([
					'success'      => true,
					'completed'    => false,
					'id'           => $oid,
					'orderId'      => 'SF_' . $playerId . '_' . $oid,
					'checkoutId'   => $oid,
					'paymentId'    => $oid,
					'paymentActionType' => 'url',
					// URL alan adı adayları (client hangisini okursa okusun):
					'checkoutPage' => $checkoutUrl,
					'checkoutUrl'  => $checkoutUrl,
					'checkoutLink' => $checkoutUrl,
					'paymentUrl'   => $checkoutUrl,
					'paymentPage'  => $checkoutUrl,
					'targetUrl'    => $checkoutUrl,
					'redirectUrl'  => $checkoutUrl,
					'redirect'     => $checkoutUrl,
					'link'         => $checkoutUrl,
					'url'          => $checkoutUrl,
					'Url'          => $checkoutUrl,
					'URL'          => $checkoutUrl,
				], 'shopcheckout_json_exit');
			}
		}

		// Ödeme motoru kapalı veya sipariş açılamadı (ör. tüm kur API'leri yanıt vermedi)
		// → satın alma REDDEDİLİR, içerik VERİLMEZ.
		sf_log_game_event('shop.payment_unavailable', [
			'player_id' => $playerId,
			'article'   => (string) ($article['identifier'] ?? ''),
			'reason'    => !empty($GLOBALS['btc_enabled']) ? 'order_create_failed' : 'disabled',
		]);
		sf_emit_shop_json_response([
			'success' => false,
			'error'   => 'shop_payment_unavailable',
			'message' => 'Payment is temporarily unavailable. Please open a support ticket for manual payment.',
		], 'shopcheckout_json_exit');
	}

	ensureShopPurchaseSchema($db);

	try {
		$db->beginTransaction();

		$stmt = $db->prepare('
			SELECT players.ID, players.mush, players.silver, players.hourglass, players.luckycoin,
			       players.lvl, players.exp, players.expType, players.mount, players.mount_time, players.blacksmith,
			       COALESCE(fortress.b9, 0) AS fortress_backpack_size,
			       COALESCE(fortress.wood, 0) AS fortress_wood,
			       COALESCE(fortress.stone, 0) AS fortress_stone
			FROM players
			LEFT JOIN fortress ON fortress.owner = players.ID
			WHERE players.ID = :id
			FOR UPDATE
		');
		$stmt->execute([':id' => $playerId]);
		$player = $stmt->fetch(PDO::FETCH_ASSOC);

		if (!$player) {
			if ($db->inTransaction()) {
				$db->rollBack();
			}
			sf_emit_shop_json_response([
				'success' => false,
				'error' => 'shop_player_not_found',
			], 'shopcheckout_json_exit');
		}

		$now = isset($GLOBALS['CURRTIME']) ? (int) $GLOBALS['CURRTIME'] : time();
		$articleIdentifier = (string) ($article['identifier'] ?? '');
		$shouldHideAfterPurchase = sf_shop_should_hide_article_after_purchase($article);
		$purchaseRecord = sf_local_shop_get_purchase_record($db, $playerId, $articleIdentifier);
		$accessState = sf_shop_get_article_access_state_for_player($article, $player, $purchaseRecord);
		if (!$accessState['purchasable']) {
			if ($db->inTransaction()) {
				$db->rollBack();
			}
			$payload = sf_build_shop_catalog_payload($playerId);
			$payload['success'] = false;
			$payload['error'] = $accessState['error'] ?? 'shop_article_unavailable';
			$payload['checkout'] = [
				'article' => $articleIdentifier,
				'refreshCatalog' => true,
				'removedArticles' => $accessState['removedArticles'] ?? ($articleIdentifier !== '' ? [$articleIdentifier] : []),
				'message' => $accessState['message'] ?? 'Dieses Angebot ist derzeit nicht verfügbar.',
			];
			sf_emit_shop_json_response($payload, 'shopcheckout_json_exit');
		}

		$updates = [
			'mush' => (int) ($player['mush'] ?? 0),
			'silver' => (int) ($player['silver'] ?? 0),
			'hourglass' => (int) ($player['hourglass'] ?? 0),
			'luckycoin' => (int) ($player['luckycoin'] ?? 0),
			'lvl' => (int) ($player['lvl'] ?? 0),
			'exp' => (int) ($player['exp'] ?? 0),
			'expType' => (int) ($player['expType'] ?? 0),
			'mount' => (int) ($player['mount'] ?? 0),
			'mount_time' => (int) ($player['mount_time'] ?? 0),
			'blacksmith' => (string) ($player['blacksmith'] ?? '0/0/0/0'),
			'fortress_backpack_size' => (int) ($player['fortress_backpack_size'] ?? 0),
			'fortress_wood' => (int) ($player['fortress_wood'] ?? 0),
			'fortress_stone' => (int) ($player['fortress_stone'] ?? 0),
		];

		foreach (($article['cost'] ?? []) as $cost) {
			$type = (string) ($cost['type'] ?? '');
			$amount = sf_shop_get_resource_amount($type, (int) ($cost['amount'] ?? 0));
			$column = sf_shop_get_resource_column($type);

			if ($column === null) {
				if ($db->inTransaction()) {
					$db->rollBack();
				}
				sf_emit_shop_json_response([
					'success' => false,
					'error' => 'shop_unsupported_cost_type',
					'type' => $type,
				], 'shopcheckout_json_exit');
			}

			if ($updates[$column] < $amount) {
				if ($db->inTransaction()) {
					$db->rollBack();
				}
				sf_emit_shop_json_response([
					'success' => false,
					'error' => 'shop_not_enough_resource',
					'type' => $type,
					'needed' => $amount,
					'available' => $updates[$column],
					'resources' => sf_shop_build_resource_snapshot($updates),
				], 'shopcheckout_json_exit');
			}

			$updates[$column] -= $amount;
		}

		$receivedLabels = [];
		$pendingSoulGain = 0;
		$usedSlots = null;

		foreach (($article['content'] ?? []) as $content) {
			$typeRaw = (string) ($content['type'] ?? '');
			$type = sf_shop_normalize_type($typeRaw);
			$amount = sf_shop_get_content_effective_amount($article, $content);

			if ($amount <= 0) {
				continue;
			}

			$column = sf_shop_get_resource_column($type);
			if ($column !== null) {
				$updates[$column] += sf_shop_get_resource_amount($type, $amount);
				$receivedLabels[] = $amount . ' ' . sf_shop_get_resource_label($type);
				continue;
			}

			switch ($type) {
				case 'SOULS':
					$pendingSoulGain += $amount;
					$receivedLabels[] = $amount . ' ' . sf_shop_get_resource_label($type);
					break;

				case 'FORTRESS_WOOD':
					$updates['fortress_wood'] += $amount;
					$receivedLabels[] = $amount . ' ' . sf_shop_get_resource_label($type);
					break;

				case 'FORTRESS_STONE':
					$updates['fortress_stone'] += $amount;
					$receivedLabels[] = $amount . ' ' . sf_shop_get_resource_label($type);
					break;

				case 'SMITH_METAL':
					$updates['blacksmith'] = sf_shop_apply_blacksmith_reward($updates['blacksmith'], $amount, 0);
					$receivedLabels[] = $amount . ' ' . sf_shop_get_resource_label($type);
					break;

				case 'SMITH_ARCANE':
					$updates['blacksmith'] = sf_shop_apply_blacksmith_reward($updates['blacksmith'], 0, $amount);
					$receivedLabels[] = $amount . ' ' . sf_shop_get_resource_label($type);
					break;

				case 'XP':
					$updates['lvl'] += $amount;
					$receivedLabels[] = '+' . $amount . ' ' . sf_shop_get_resource_label($type);
					break;

				case 'LIFEPOTION':
					if ($usedSlots === null) {
						$usedSlots = sf_shop_collect_inventory_slots($db, $playerId);
					}

					for ($i = 0; $i < $amount; $i++) {
						$slot = sf_shop_find_free_inventory_slot($usedSlots, $updates['fortress_backpack_size']);
						if ($slot === false) {
							if ($db->inTransaction()) {
								$db->rollBack();
							}
							sf_emit_shop_json_response([
								'success' => false,
								'error' => 'shop_not_enough_inventory_space',
								'type' => $typeRaw,
								'message' => 'Nicht genug Inventarplatz für ' . $amount . ' ' . sf_shop_get_resource_label($type) . '.',
							], 'shopcheckout_json_exit');
						}
						sf_shop_insert_inventory_item($db, $playerId, (int) $slot, sf_shop_create_life_potion_item());
					}

					$receivedLabels[] = $amount . ' ' . sf_shop_get_resource_label($type);
					break;

				default:
					if (preg_match('/^MOUNT_(\d+)$/', $type, $matches)) {
						$mountId = max(1, (int) $matches[1]);
						$weeks = sf_shop_mount_weeks_from_amount($amount);
						$seconds = $weeks * 604800;

						if ($updates['mount'] === $mountId && $updates['mount_time'] > $now) {
							$updates['mount_time'] += $seconds;
						} else {
							$updates['mount'] = $mountId;
							$updates['mount_time'] = $now + $seconds;
						}

						$receivedLabels[] = $weeks . ' Wochen ' . sf_shop_get_resource_label($type);
						break;
					}

					if ($db->inTransaction()) {
						$db->rollBack();
					}
					sf_emit_shop_json_response([
						'success' => false,
						'error' => 'shop_unsupported_content_type',
						'type' => $typeRaw,
					], 'shopcheckout_json_exit');
			}
		}

		$updateStmt = $db->prepare('
			UPDATE players
			SET mush = :mush,
			    silver = :silver,
			    hourglass = :hourglass,
			    luckycoin = :luckycoin,
			    lvl = :lvl,
			    exp = :exp,
			    mount = :mount,
			    mount_time = :mount_time,
			    blacksmith = :blacksmith
			WHERE ID = :id
		');
		$updateStmt->execute([
			':mush' => $updates['mush'],
			':silver' => $updates['silver'],
			':hourglass' => $updates['hourglass'],
			':luckycoin' => $updates['luckycoin'],
			':lvl' => $updates['lvl'],
			':exp' => $updates['exp'],
			':mount' => $updates['mount'],
			':mount_time' => $updates['mount_time'],
			':blacksmith' => $updates['blacksmith'],
			':id' => $playerId,
		]);

		if ($updates['fortress_wood'] > (int) ($player['fortress_wood'] ?? 0) || $updates['fortress_stone'] > (int) ($player['fortress_stone'] ?? 0)) {
			$db->prepare("INSERT IGNORE INTO fortress (owner, b0, wood, stone) VALUES (:pid,0,0,0)")
				->execute([':pid' => $playerId]);

			$db->prepare('UPDATE fortress SET wood = :wood, stone = :stone WHERE owner = :owner')
				->execute([
					':wood' => $updates['fortress_wood'],
					':stone' => $updates['fortress_stone'],
					':owner' => $playerId,
				]);
		}

		if ($pendingSoulGain > 0) {
			$uwUpdate = $db->prepare('UPDATE underworld SET soul = soul + :soul WHERE owner = :owner');
			$uwUpdate->execute([
				':soul' => $pendingSoulGain,
				':owner' => $playerId,
			]);

			if ($uwUpdate->rowCount() === 0) {
				$db->prepare('INSERT INTO underworld(owner, soul) VALUES(:owner, :soul)')
					->execute([
						':owner' => $playerId,
						':soul' => $pendingSoulGain,
					]);
			}
		}

		sf_shop_mark_article_purchased($db, $playerId, $article, $now);
		$db->commit();

		$postPurchaseRecord = $purchaseRecord;
		$postPurchaseRecord['purchaseCount'] = max(0, (int) ($postPurchaseRecord['purchaseCount'] ?? 0));
		$purchaseWasRecorded = $shouldHideAfterPurchase
			|| $accessState['purchaseLimit'] !== null
			|| sf_shop_get_article_purchase_expiry($article, $now) > 0;
		if ($purchaseWasRecorded && $articleIdentifier !== '') {
			$postPurchaseRecord['purchaseCount']++;
		}
		$postPurchaseAccessState = sf_shop_get_article_access_state_for_player($article, $updates, $postPurchaseRecord);

		$payload = sf_build_shop_catalog_payload($playerId);
		$payload['success'] = true;
		$payload['checkout'] = [
			'article' => $articleIdentifier,
			'resources' => sf_shop_build_resource_snapshot($updates),
			'received' => $receivedLabels,
			'message' => (count($receivedLabels) > 0 ? implode(', ', $receivedLabels) : 'Belohnung') . ' erhalten.',
			'refreshCatalog' => true,
			'reloadShop' => true,
			'removedArticles' => $postPurchaseAccessState['removedArticles'] ?? [],
			'purchaseRecorded' => $purchaseWasRecorded,
		];

		sf_emit_shop_json_response($payload, 'shopcheckout_json_exit');
	} catch (Throwable $e) {
		if ($db->inTransaction()) {
			$db->rollBack();
		}

		sf_emit_shop_json_response([
			'success' => false,
			'error' => 'shop_purchase_exception',
			'message' => 'Der Shop-Kauf ist fehlgeschlagen.',
			'exception' => $e->getMessage(),
		], 'shopcheckout_json_exit');
	}
}

sf_begin_request_trace([
	'act' => $act ?? null,
	'args' => $args ?? [],
	'ssid' => $ssid ?? null,
	'query_string' => $_SERVER['QUERY_STRING'] ?? null,
	'get' => $_GET ?? [],
	'post' => $_POST ?? []
]);

if ($ssid != "00000000000000000000000000000000") {
	$qry = $db->prepare("SELECT players.*, fortress.* FROM players LEFT JOIN fortress ON players.ID = fortress.owner WHERE ssid = :ssid");
	$qry->bindParam(':ssid', $ssid);
	$qry->execute();
	if ($qry->rowCount() == 0) {
		sf_log_game_event('auth.invalid_ssid', [
			'act' => $act ?? null,
			'ssid' => $ssid ?? null
		]);
		exit("&Error:sessionid invalid");
	}
	$playerData = $qry->fetch(PDO::FETCH_ASSOC);
	// Acquire the account lock before the first state write and start the before/after ledger.
	sf_ac_begin_authenticated_request($db, $playerData, (string) $act, $args ?? [], (string) $ssid);
	$calendarDayCount = sf_calendar_get_day_count();
	$playerData['calenderDay'] = sf_calendar_normalize_day($playerData['calenderDay'] ?? 0, $calendarDayCount);
	if (sf_calendar_is_legacy_unclaimed_start($playerData, $calendarDayCount)) {
		$playerData['calenderDay'] = 0;
		$qry = $db->prepare('UPDATE players SET calenderDay = 0 WHERE ID = :id');
		$qry->bindValue(':id', (int) $playerData['ID'], PDO::PARAM_INT);
		$qry->execute();
	}
	$GLOBALS['playerID'] = $playerID = $playerData['ID'];
	$playerPoll = $playerData['poll'];
	$playerGuild = $playerData['guild'];
	$playerPerm = $playerData['perm'];

	// Bekleyen Bitcoin ödemesini arka planda doğrula: oyuncu ödeme ekranını kapatsa bile
	// onaylanan ödeme hesabına geçer. (Sipariş başına en fazla 60 sn'de bir zincir sorgusu.)
	if (function_exists('sf_pay_check_pending_for_player')) {
		sf_pay_check_pending_for_player($db, (int) $playerData['ID']);
	}
	sf_set_request_context([
		'player_id' => (int) $playerData['ID'],
		'player_name' => $playerData['name'] ?? null,
		'guild_id' => (int) ($playerData['guild'] ?? 0),
		'player_level' => (int) ($playerData['lvl'] ?? 0)
	]);
	if ($playerData['banned'] != 0) {
		sf_log_game_event('auth.banned_player', [
			'player_id' => (int) $playerData['ID'],
			'act' => $act ?? null
		]);
		exit('&Error:admin lock permanent');
	}

	// â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€
	// Light Dungeons â€“ nur Padding + initiales Freischalten bei Level 10
	// â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€
	$lightDungs = empty($playerData['lightdungeons']) ? [] : json_decode($playerData['lightdungeons'], true);
	// IMPORTANT:
	// Light dungeon array uses -1 = locked, 0 = unlocked/available, >=10 = progress.
	// Padding with 0 would accidentally mark missing dungeons as unlocked and break unlock triggers.
	if (count($lightDungs) < $maxDungeonsLight + 1) {
		$lightDungs = array_pad($lightDungs, $maxDungeonsLight + 1, -1);
		$qry = $db->prepare('UPDATE players SET lightdungeons = ? WHERE ID = ?');
		$qry->execute([json_encode($lightDungs), $playerData['ID']]);
	}

	// Level-10-Check: Wenn Dungeon 1 zu (-1) und Level >= 10 -> Key 1 (Item ID 11) vergeben
	// Level-10-Check: Wenn Dungeon 1 zu (-1) und Level >= 10 -> Dungeon 1 auf -2 setzen (Animation)
	if ((int) $playerData['lvl'] >= 10 && isset($lightDungs[1]) && $lightDungs[1] == -1) {
		$lightDungs[1] = -2;
		$qry = $db->prepare('UPDATE players SET lightdungeons = ? WHERE ID = ?');
		$qry->execute([json_encode($lightDungs), $playerData['ID']]);
	}

	// Light Dungeons sicherheitshalber nochmal schreiben (falls oben geÃ¤ndert)
	$qry = $db->prepare("UPDATE players SET lightdungeons = ? WHERE ID = ?");
	$qry->execute([json_encode($lightDungs), $playerData['ID']]);

	// â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€
	// Shadow Dungeons â€“ nur Padding + Legacy-Self-Heal.
	// Dungeon 1 wird nicht automatisch freigeschaltet, sondern muss in der Edelsteinmine gefunden werden.
	// â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€
	$shadowDungs = empty($playerData['shadowdungeons']) ? [] : json_decode($playerData['shadowdungeons'], true);
	if (!is_array($shadowDungs)) {
		$shadowDungs = [];
	}
	if (count($shadowDungs) < $maxDungeonsShadow + 1) {
		$shadowDungs = array_pad($shadowDungs, $maxDungeonsShadow + 1, -1);
		$shadowJson = json_encode($shadowDungs);
		$qry = $db->prepare('UPDATE players SET shadowdungeons = ? WHERE ID = ?');
		$qry->execute([$shadowJson, $playerData['ID']]);
		$playerData['shadowdungeons'] = $shadowJson;
	}

	// Shadow Dungeon 1 is gem-mine only.
	// Keep pristine accounts fully locked until the base requirement is met.
	$shadowStartArray = array_fill(0, $maxDungeonsShadow + 1, -1);
	$shadowBaseRequirementMet = ((int) $playerData['lvl'] >= 140) && ((int) $playerData['tower'] >= 0);

	if (!$shadowBaseRequirementMet) {
		// Keep closed unless the player already has a legitimate shadow unlock, pending unlock, or progress.
		$shadowHasAnyUnlockedState = false;
		foreach ($shadowDungs as $i => $v) {
			if ($i >= 1 && (int) $v !== -1) {
				$shadowHasAnyUnlockedState = true;
				break;
			}
		}
		if (!$shadowHasAnyUnlockedState && $shadowDungs !== $shadowStartArray) {
			$shadowDungs = $shadowStartArray;
			$shadowJson = json_encode($shadowDungs);
			$qry = $db->prepare("UPDATE players SET shadowdungeons = ? WHERE ID = ?");
			$qry->execute([$shadowJson, $playerData['ID']]);
			$playerData['shadowdungeons'] = $shadowJson;
		}
	}

	// â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€
	// Check ob irgendein Dungeon Level 10 hat â†’ renew = 1
	// â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€
	$checkLightDungs = is_array($lightDungs) ? $lightDungs : [];
	$checkShadowDungs = is_array($shadowDungs) ? $shadowDungs : [];

	$renewNeeded = false;

	foreach ($checkLightDungs as $i => $lvl) {
		if ($i >= 1 && $lvl == 10) {
			$renewNeeded = true;
			break;
		}
	}

	if (!$renewNeeded) {
		foreach ($checkShadowDungs as $i => $lvl) {
			if ($i >= 1 && $lvl == 10) {
				$renewNeeded = true;
				break;
			}
		}
	}

	if ($renewNeeded) {
		$qry = $db->prepare("UPDATE players SET renew = 1 WHERE ID = ?");
		$qry->execute([$playerData['ID']]);
		error_log("Dungeon Level 10 erkannt fÃ¼r Spieler {$playerData['ID']}, renew=1 gesetzt");
	}

	// â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€
	// MÃ¤rchenturm (Tower) ab Level 125 + 9Ã— Level 10 Light Dungeons
	// â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€
	$allAtLeast10 = true;
	$towerLightSnapshot = [];
	for ($i = 1; $i <= 9; $i++) {
		$towerLightSnapshot[$i] = isset($lightDungs[$i]) ? (int) $lightDungs[$i] : null;
		if (!isset($lightDungs[$i]) || $lightDungs[$i] < 10) {
			$allAtLeast10 = false;
			break;
		}
	}

	$canUnlockTowerByRules = ((int) $playerData['lvl'] >= 125) && $allAtLeast10;

	// Self-heal invalid Tower states without destroying real Tower progress.
	// tower = -1 locked, -2 pending animation, 0 unlocked but untouched, >0 real progress.
	if (!$canUnlockTowerByRules && (int) $playerData['tower'] <= 0) {
		if ((int) $playerData['tower'] !== -1) {
			$towerBeforeReset = (int) $playerData['tower'];
			$qry = $db->prepare("UPDATE players SET tower = -1 WHERE ID = ?");
			$qry->execute([$playerData['ID']]);
			$playerData['tower'] = -1;
			sf_tower_debug_log('poll_reset_invalid_state', [
				'player_id' => (int) $playerData['ID'],
				'lvl' => (int) $playerData['lvl'],
				'tower_before' => $towerBeforeReset,
				'tower_after' => -1,
				'requirements_met' => false,
				'light_1_9' => $towerLightSnapshot
			]);
		}
	}

	// Self-heal legacy bug: item 20 used to set tower = -2 even when requirements were not met.
	if ((int) $playerData['tower'] === -2 && !$canUnlockTowerByRules) {
		$qry = $db->prepare("UPDATE players SET tower = -1 WHERE ID = ?");
		$qry->execute([$playerData['ID']]);
		$playerData['tower'] = -1;
	}

	if ($canUnlockTowerByRules && (int) $playerData['tower'] === -1) {
		$qry = $db->prepare("UPDATE players SET tower = -2 WHERE ID = ?");
		$qry->execute([$playerData['ID']]);
		$playerData['tower'] = -2;
		sf_tower_debug_log('poll_set_pending_unlock', [
			'player_id' => (int) $playerData['ID'],
			'lvl' => (int) $playerData['lvl'],
			'tower_before' => -1,
			'tower_after' => -2,
			'requirements_met' => true,
			'light_1_9' => $towerLightSnapshot
		]);
	}
	/* Refakatciler: kule kilitten cikar cikmaz (>= -2) olustur. Kayit anindaki
	   INSERT kaldirildi; bu cagri hem yeni hem eski hesaplar icin tek kapi.
	   Idempotent — satirlar varsa hicbir sorgu calismaz. */
	sf_ensure_copycats($db, (int) $playerData['ID'], (int) $playerData['tower']);

	// Twister ab Level 130 (wenn Tower bereits 0 ist)
	// Setze auf -2 (pending Animation), damit unlockfeature:31/15 sauber getriggert wird.
	if ((int) $playerData['lvl'] >= 130 && (int) $playerData['twister'] === -1) {
		$stmt = $db->prepare("SELECT tower FROM players WHERE ID = :id");
		$stmt->execute([':id' => (int) $playerData['ID']]);
		$freshTower = (int) $stmt->fetchColumn();
		/* ⚠️ `>= 0`, `=== 0` DEGIL: tower 0 = "acik ama hic girilmemis", >0 = kat
		   ilerlemesi. `=== 0` iken kuleye bir kez giren oyuncuda Twister ASLA
		   `-2` (animasyon bekliyor) durumuna gecmiyordu ⇒ 31/15 hic gonderilmiyordu. */
		if ($freshTower >= 0) {
			$qry = $db->prepare("UPDATE players SET twister = -2 WHERE ID = ?");
			$qry->execute([(int) $playerData['ID']]);
			$playerData['twister'] = -2;
		}
	}

	// Idols ab Level 222 UND Tower = 0
	// Setze auf -2 (pending Animation), damit unlockfeature:31/18 sauber getriggert wird.
	/* ⚠️ `>= 0` — Twister'daki ile ayni hata; bkz. yukaridaki not. */
	if (
		(int) $playerData['lvl'] >= 222
		&& (int) $playerData['tower'] >= 0
		&& (int) $playerData['idols'] === -1
	) {

		$qry = $db->prepare("UPDATE players SET idols = -2 WHERE ID = ?");
		$qry->execute([(int) $playerData['ID']]);
		$playerData['idols'] = -2;
	}

	// Pets
	$unlockPets = empty($playerData['petsunlock']) ? [] : json_decode($playerData['petsunlock'], true);
	if (count($unlockPets) < 100) {
		$unlockPets = array_pad($unlockPets, 100, 0);
		$qry = $db->prepare('UPDATE players SET petsunlock = ? WHERE ID = ?');
		$qry->execute([json_encode(array_values($unlockPets)), $playerData['ID']]);
	}

	// â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€
	// New Day Logik
	// â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€â”€
	$now = Misc::getNow();
	if ($playerData['newday'] != $now) {
		$uw = new Underworld($playerID);
		if ($uw->haveIt) {
			$uw->newHourlyGold($playerData["lvl"]);
			$uw->data["lured"] = 0;
			$stmt = $db->prepare("UPDATE underworld SET lured = :lured WHERE owner = :owner");
			$stmt->execute([':lured' => (int) $uw->data["lured"], ':owner' => (int) $uw->data["owner"]]);

			if ($uw->data['time'] > 0) {
				$thirst = $playerData['thirst'] / 60;
				if ($thirst > $uw->getTimeMachineThirst()[0]) {
					$thirst = $uw->getTimeMachineThirst()[0];
				}
				$days = $now - $playerData['newday'];
				$days--;
				$thirst += $days * $uw->getTimeMachineThirst()[0];
				$timebonus = floor($uw->getTimeMachineThirst()[0] / 4);
				$thirst += $timebonus;
				$thirst += $days * $timebonus;
				$uw->data["timeamount"] += $thirst;
				if ($uw->data["timeamount"] > $uw->getTimeMachineThirst()[1]) {
					$uw->data["timeamount"] = $uw->getTimeMachineThirst()[1];
				}
				$stmt = $db->prepare("UPDATE underworld SET timeamount = :amount WHERE owner = :owner");
				$stmt->execute([':amount' => (int) $uw->data["timeamount"], ':owner' => (int) $uw->data["owner"]]);
			}
		}

		// Blacksmith-Fix
		if (in_array($currSpecialSub, [17154, 33564, 2820, 41820, 22786, 84245])) {
			$stmt = $db->prepare("SELECT blacksmith FROM players WHERE ID = :id");
			$stmt->execute([':id' => (int) $playerData['ID']]);
			$blacksmithData = $stmt->fetchColumn();
			$blacksmithParts = explode("/", $blacksmithData);
			$blacksmithParts[2] = 15;
			$newBlacksmithData = implode("/", $blacksmithParts);
			$stmt = $db->prepare("UPDATE players SET blacksmith = :data WHERE ID = :id");
			$stmt->execute([':data' => $newBlacksmithData, ':id' => (int) $playerData['ID']]);
		} else {
			$stmt = $db->prepare("SELECT blacksmith FROM players WHERE ID = :id");
			$stmt->execute([':id' => (int) $playerData['ID']]);
			$blacksmithData = $stmt->fetchColumn();
			$blacksmithParts = explode("/", $blacksmithData);
			$blacksmithParts[2] = 5;
			$newBlacksmithData = implode("/", $blacksmithParts);
			$stmt = $db->prepare("UPDATE players SET blacksmith = :data WHERE ID = :id");
			$stmt->execute([':data' => $newBlacksmithData, ':id' => (int) $playerData['ID']]);
		}

		// New day reset
		$newday = $now;
		$playerData['beers'] = 0;
		$playerData['thirst'] = 6000;
		$playerData['mush'] += $dailyMushrooms;
		$mush = $playerData['mush'];

		$playerData['claim_dq'] = 0;

		$stmt = $db->prepare("UPDATE players SET newday = :newday, beers = '0', thirst = '6000', mush = :mush, voucherToday = 0, dice = 0, dq_current = 0, dq_type = 0, dq_outof = 0, dq_reward = 0, claim_dq = 0 WHERE ID = :id");
		$stmt->execute([':newday' => $newday, ':mush' => $mush, ':id' => (int) $playerData['ID']]);
		/* ⛔ `dice` TABLOSU BU SUNUCUDA YOK — bu satir gun donumundeki ILK istegi
		   "Base table or view not found: 1146 sfgame.dice" ile OLDURUYORDU
		   (log/error.log 2026-08-10 00:00:01 ve 03:38). Yani her yeni gunun ilk
		   isteginde oyuncu bos yanit aliyordu.

		   ⚠️ Silmek yerine korumaya alindi: zar sayaci zaten YUKARIDAKI
		      `UPDATE players ... dice = 0` ile sifirlaniyor, yani islevsel olarak
		      gereksiz. Ama kurulumu farkli bir sunucuda tablo VARSA calismaya
		      devam etsin diye birakildi; yoksa sessizce atlaniyor. */
		try {
			$stmt = $db->prepare("UPDATE dice SET value = 0 WHERE playerID = :id");
			$stmt->execute([':id' => (int) $playerData['ID']]);
		} catch (Throwable $e) {
			// tablo yok: `players.dice` zaten sifirlandi, yapacak bir sey yok
		}
	}
}
if (strtolower((string) $act) === 'shopcatalog') {
	sf_emit_shop_catalog_response((int) ($playerData['ID'] ?? 0));
}
if (strtolower((string) $act) === 'shopcheckout') {
	sf_emit_shop_checkout_response((int) ($playerData['ID'] ?? 0), $args ?? []);
}
$ret[] = 'sfgame:1'; // <--- SEHR WICHTIG NICHT ENTFERNEN / DA LASSEN
// Newer clients expect an explicit action marker in the response (see act:... in logs).
// Keep it right after sfgame:1 for maximal compatibility.
$ret[] = 'act:' . $act;
sf_log_game_event('action.dispatch', [
	'act' => $act ?? null,
	'player_id' => $playerData['ID'] ?? null,
	'args' => $args ?? []
]);
ensureAchievementMetaSchema($db);
ensureFortressSchema($db);
ensureGuildPetSchema($db);

// GLOBAL ACHIEVEMENT CHECK (Heartbeat)
// This ensures that ANY request triggers pending animations
// Fix: Use null to force FRESH data load to avoid Stale Data
// UPDATE: Load Copycats (true) to ensure Level Sync on every request (for Admin Panel changes)
if (isset($GLOBALS['playerID'])) {
	$actLowerGlobal = strtolower((string) $act);
	$skipGlobalContextActs = [
		'playerarenaenemy',
		'playerarenafight',
		'wheeloffortune',
		'fortressenemy',
		'fortressattack',
		'groupsetpet',
		'groupselectpet',
		'grouppetset',
		'grouppetselect',
		'groupsetguildpet',
		'groupsetpetid',
		'grouppetbattle',
		'groupportalbattle',
		'playerportalbattle',
		// ★ D-90: `underworldattack` (Lure) listede EKSIKTI — oysa o da bir DOVUS
		//   act'i. Eksik olunca `handleContextualUpdates()` yanitin BASINA paket
		//   ekliyordu; ozellikle `"&idle.idlesave:"` elemani (sf/account.php:5649)
		//   basindaki `&` yuzunden `join("&")` sonrasi BOS PAKET uretiyor:
		//        sfgame:1 & act:UnderworldAttack & <BOS> & idle.idlesave:…
		//   Client bu yaniti isleyemiyor → savas ekrani hic acilmiyor; sunucu
		//   dovusu isledigi icin ruh/lured DB'de artiyor ve ancak yeniden giriste
		//   goruluyordu (kullanicinin tarif ettigi belirti).
		//   ⚠️ Neden sondalarda gorunmedi: o paket yalniz
		//      `tickArenaManager() || merchant_empty || merchant_invalid` iken
		//      ekleniyor; sonda kosullarinda tetiklenmiyordu. Canli log yakaladi.
		'underworldattack'
	];
	if (in_array($actLowerGlobal, $skipGlobalContextActs, true)) {
		// Skip global contextual packets for strict-response actions.
		// These actions may break client parsing if additional packets are prepended.
	} else {
		$acc = new Account(null, null, true, true);
		if (isset($acc) && $acc instanceof Account) {
			// Dungeon/Tower/Twister unlocks are handled in the dedicated `poll` response.
			// Sending them in front of arbitrary action responses causes repeated popups and
			// temporary UI opens for features that are not actually confirmed yet.
			foreach ($acc->handleContextualUpdates(false) as $r)
				$ret[] = $r;
		}
	}
}
ensureHellevatorSchema($db);
/* ★ 2026-12 input guards. The real client never sends these, but bots or a
   tampered client did, and each one crashed the request with a PHP error:
     · guild actions from a player who has no guild;
     · missing/non-numeric list positions in the hall-of-fame actions. */
$__actLower = strtolower((string) $act);
if (in_array($__actLower, ['groupattackdeclare', 'groupchat', 'groupgetbattle', 'groupmessagesendaround',
		'groupraiddeclare', 'groupremovemember', 'groupsetdescription', 'groupsetleader', 'groupsetofficer'], true)
	&& (int) ($playerGuild ?? 0) <= 0) {
	exit('&Error:no guild');
}
if ($__actLower === 'groupmessagesendaround' && (trim((string) ($args[0] ?? '')) === '' || !isset($args[1]))) {
	exit('&Error:invalid message');
}
switch (strtolower($act)) {
	case 'accountcreate':
		sf_ac_preflight($db);
		//"00000000000000000000000000000000|accountcreate:sp/pass/ddask@ldpwqe.com/2/8/3/3,302,4,6,5,6,1,2,3/0/sfgame_new_flash/pl
		//race/gender/class/face/

		// Check IP block
		if (Misc::isIpBlocked($ip))
			exit("&Error:your ip is blocked");

		// ══════════════════════════════════════════════════════════════════════
		// IP BASINA HESAP SINIRI  (Faz 10 · N4e)
		// ══════════════════════════════════════════════════════════════════════
		// Metin BILEREK birebir boyle: client `&Error:` govdesini HAM gosterir
		// (dil dosyasinda karsiligi YOK — "character exists" vb. gibi dogrulandi).
		// ⚠️ Sayim `getRegistrationIp()` ile yapilir, `$ip` ile DEGIL: `$ip`
		//    (`Misc::getClientIp()`) istemci kontrollu `X-Forwarded-For` basligini
		//    REMOTE_ADDR'dan ONCE okudugu icin sinir tek baslikla atlatilabilirdi.
		// Muaf IP'de veya IP bilinemiyorsa `countAccountsForIp()` -1 doner → sinir yok.
		$regIp = Misc::getRegistrationIp();
		$maxPerIp = (int) ($maxAccountsPerIp ?? 0);
		if ($maxPerIp > 0) {
			$usedForIp = Misc::countAccountsForIp($regIp);
			if ($usedForIp >= 0 && $usedForIp >= $maxPerIp)
				exit("&Error:More accounts cannot be created with this IP address.");
		}

		// Hole alle Argumente frÃ¼hzeitig
		$name = $args[0] ?? '';
		$pass = $args[1] ?? '';
		$mail = $args[2] ?? ''; // FRÃœHER ZUWEISEN
		$gender = $args[3] ?? '';
		$race = $args[4] ?? '';
		$class = $args[5] ?? '';
		$face = $args[6] ?? '';

		// E-Mail Validation
		if (!filter_var($mail, FILTER_VALIDATE_EMAIL)) {
			exit("&Error:invalid email format");
		}

		//check if name allowed, if not exit like this
		if (preg_match('/[^A-Za-z0-9 ]/', $name) || strlen($name) > 26)
			exit('&Error:Numbers and Signs are Banned');

		//client reserved name
		if (preg_match('/admin/', strtolower($name)) || preg_match('/tulaj/', strtolower($name)) || preg_match('/owner/', strtolower($name)) || preg_match('/system/', strtolower($name)) || preg_match('/nigger/', strtolower($name)) || preg_match('/hitler/', strtolower($name)) || preg_match('/jude/', strtolower($name)) || preg_match('/fuck/', strtolower($name)) || preg_match('/dev/', strtolower($name)))
			exit('&Error:This username is Banned');

		//numeric numbers not allowed, compliactions with arena, clients fault...
		if (is_numeric($name))
			exit('&Error:Numbers and Signs are Banned');

		// Druide und Barb Register sperre dennis
		//  if ($class == 8 || $class == 9) {
		//      exit('&Error:The Class is Buggy and has therefore been deactivated || Die Klasse ist Buggy und wurde deswegen deaktiviert');
		//  }

		$qry = $db->prepare("SELECT name FROM players WHERE name = :name");
		$qry->bindParam(':name', $name);
		$qry->execute();
		if ($qry->fetch(PDO::FETCH_ASSOC))
			exit("&Error:character exists");

		// No multiple e-mails
		$qry = $db->prepare("SELECT email FROM players WHERE email = :email");
		$qry->bindParam(':email', $mail);
		$qry->execute();
		if ($qry->fetch(PDO::FETCH_ASSOC))
			exit("&Error:mail not available");

		$startingGold *= 100;
		$passEnc = sha1($pass . $passSalt);
		// ⚠️ `reg_ip` EKLENDI (N4e) — `ip` DEGIL!
		//    `ip` giris akisinda (`accountlogin`, req.php ~6490) her seferinde UZERINE
		//    YAZILIYOR; ustelik oradaki `Misc::getClientIp()` ozel/yerel araliklari
		//    eledigi icin yerel/vekil arkasi girislerde `ip`'yi BOSALTIYOR.
		//    Canli kanit: tarayicidan acilan hesaplar `ip=''` ile kaliyordu (hesap
		//    olusturulduktan hemen sonra client otomatik giris yapiyor).
		//    ⇒ Kayit IP'si AYRI ve DEGISMEZ kolonda tutulur: `reg_ip`.
		$qry = $db->prepare("INSERT INTO players(name, password, email, face, race, gender, class, silver, mush, calenderDay, calenderNext, hourglass, ip, reg_ip, wcaura, hellevator, hellevator_points, hellevator_points_today, hellevator_points_day, hellevator_best, hellevator_last_fight, hellevator_save)
		VALUES(:name, :pass, :mail, :face, :race, :gender, :class, $startingGold, $startingMush, :calenderDay, :calenderNext, :hourglass, :ip, :regip, 0, 0, 0, 0, 0, 1, 0, NULL)");
		$qry->bindParam(':ip', $regIp);
		$qry->bindParam(':regip', $regIp);
		$calendarStartDay = 0;
		$qry->bindParam(':calenderDay', $calendarStartDay, PDO::PARAM_INT);
		$qry->bindParam(':hourglass', $startingHourglass, PDO::PARAM_INT);
		$qry->bindParam(':name', $name);
		$qry->bindParam(':pass', $passEnc);
		$qry->bindParam(':mail', $mail);
		$qry->bindParam(':face', $face);
		$qry->bindParam(':race', $race);
		$qry->bindParam(':gender', $gender);
		$qry->bindParam(':class', $class);
		// $qry->bindParam(':calenderNext', Misc::getNow()); ist original 
		$yesterday = sf_calendar_get_previous_day_marker();
		$qry->bindParam(':calenderNext', $yesterday);
		$qry->execute();

		$qry = $db->prepare("SELECT ID FROM players WHERE name = :name");
		$qry->bindParam(':name', $name);
		$qry->execute();
		$pid = $qry->fetch(PDO::FETCH_ASSOC)['ID'];

		//insert a nice welcoming message :P
		if ($wmail_enable) {
			$stmt = $db->prepare("INSERT INTO messages(sender, reciver, time, topic, message) VALUES(0, :pid, :time, :topic, :body)");
			$stmt->execute([':pid' => $pid, ':time' => $GLOBALS["CURRTIME"], ':topic' => $wmail_subject, ':body' => $wmail_body]);
		}
		if ($wmail_enable2) {
			$stmt = $db->prepare("INSERT INTO messages(sender, reciver, time, topic, message) VALUES(0, :pid, :time, :topic, :body)");
			$stmt->execute([':pid' => $pid, ':time' => $GLOBALS["CURRTIME"], ':topic' => $wmail_subject2, ':body' => $wmail_body2]);
		}

		//fortress
		$stmt = $db->prepare("INSERT INTO fortress(owner, wood, stone, b0, b1, b2, b3, b4, b5, b6, b7, b8, b9, b10, b11) VALUES(:pid, :wood, :stone, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0)");
		$stmt->execute([':pid' => $pid, ':wood' => $fortStartingWood, ':stone' => $fortStartingStone]);

		/* copycats — KAYIT ANINDA ARTIK OLUSTURULMUYOR.
		   Refakatciler kule (Mahogany Tower) acilana kadar var olmamali; satirlar
		   `sf_ensure_copycats()` tarafindan tower -1'den cikinca yaziliyor. */

		//starting weapon
		$classNew = $class;
		if ($class == 4)
			$classNew = 1;
		if ($class == 5)
			$classNew = 1;
		if ($class == 6)
			$classNew = 1;
		if ($class == 7)
			$classNew = 3;
		if ($class == 8)
			$classNew = 2;
		if ($class == 9)
			$classNew = 2;
		$weapon = Item::genItem(1, 1, $classNew, 0, 0, 'other');
		$weapon['value_silver'] = 1;
		$weapon['item_id'] = 1 + ($classNew - 1) * 1000;
		if ($class == 4) { // Assassin
			$weapon['item_id'] = 1;
			Account::addSecondWep($pid, $class);
		}
		$stmt = $db->prepare('INSERT INTO items(owner, slot, type, item_id, dmg_min, dmg_max, a1, a2, a3, a4, a5, a6, value_silver, value_mush) VALUES(:pid, 18, :type, :item_id, :dmg_min, :dmg_max, :a1, :a2, :a3, :a4, :a5, :a6, :value_silver, :value_mush)');
		$stmt->execute(array_merge([':pid' => $pid], array_combine([':type', ':item_id', ':dmg_min', ':dmg_max', ':a1', ':a2', ':a3', ':a4', ':a5', ':a6', ':value_silver', ':value_mush'], array_values($weapon))));

		//album
		//Removed, album buyable in magic shop - Jack
		//$db->exec('INSERT INTO items(owner, slot, type, item_id, value_silver) VALUES('.$pid.', 0, 13, 1, 1)');

		//shops
		$GLOBALS['rune_shop_arena_runes'] = 0;
		$GLOBALS['rune_shop_current_count'] = 0;
		if (array_key_exists('rune_shop_max_items_per_shop', $GLOBALS)) {
			$GLOBALS['rune_shop_max_items'] = (int) $GLOBALS['rune_shop_max_items_per_shop'];
		} elseif (array_key_exists('rune_shop_max_items_total', $GLOBALS)) {
			// Backward compatibility (old name)
			$GLOBALS['rune_shop_max_items'] = (int) $GLOBALS['rune_shop_max_items_total'];
		} else {
			$GLOBALS['rune_shop_max_items'] = 1;
		}
		$legendaryRolled = [false, false];
		for ($i = 0; $i < 12; $i++) {
			if ($i === 6) {
				// Switch to magic shop => reset rune counter for per-shop limit
				$GLOBALS['rune_shop_current_count'] = 0;
			}
			$type = $i < 6 ? rand(1, 7) : rand(8, 10);
			$shopIndex = ($i < 6) ? 0 : 1;
			$allowLegendary = !$legendaryRolled[$shopIndex];
			$item = Item::genItem($type, 1, $class, 0, 0, 'shop', $allowLegendary);
			if (!$legendaryRolled[$shopIndex] && Item::isLegendaryShopItemRaw($item))
				$legendaryRolled[$shopIndex] = true;
			$slot = 20 + $i;
			$stmt = $db->prepare('INSERT INTO items(owner, slot, type, item_id, dmg_min, dmg_max, a1, a2, a3, a4, a5, a6, value_silver, value_mush) VALUES(:pid, :slot, :type, :item_id, :dmg_min, :dmg_max, :a1, :a2, :a3, :a4, :a5, :a6, :value_silver, :value_mush)');
			$stmt->execute(array_merge([':pid' => $pid, ':slot' => $slot], array_combine([':type', ':item_id', ':dmg_min', ':dmg_max', ':a1', ':a2', ':a3', ':a4', ':a5', ':a6', ':value_silver', ':value_mush'], array_values($item))));
		}

		$updateArgs = [];

		//quests
		for ($i = 1; $i <= 3; $i++) {
			$quest = Account::generateQuest(1);
			$updateArgs[] = "quest_exp$i = " . $quest['exp'];
			$updateArgs[] = "quest_silver$i = " . $quest['silver'];
			$updateArgs[] = "quest_dur$i = " . $quest['duration'];
		}

		// Dungs unlocked on default?
		if (!$defAllDungUnlocked) {
			$lightDungs = array_pad([], $maxDungeonsLight + 1, -1);
			$shadowDungs = array_pad([], $maxDungeonsShadow + 1, -1);
			$updateArgs[] = "lightdungeons = '" . json_encode($lightDungs) . "'";
			$updateArgs[] = "shadowdungeons = '" . json_encode($shadowDungs) . "'";
			$updateArgs[] = "idols = '-1'";
			$updateArgs[] = "twister = '-1'";
			$updateArgs[] = "portal = '0'";
			if (!$defUwUnlocked)
				$updateArgs[] = "tower = '-1'";
		}

		// By Jack
		// Lock/unlock other things if set in settings.php
		if (!$defToiletUnlocked) {
			//Lock WC
			$updateArgs[] = "wcaura = 0";
		} else {
			// Even if unlocked, good to be explicit here if we want to force something
			// but for now we follow settings.
		}

		// FORCE WC LOCK FOR LEVEL 1 REGARDLESS
		if ($lvl == 1 && !$defToiletUnlocked) {
			$updateArgs[] = "wcaura = 0";
		}


		if ($defUwUnlocked) {
			// UNDERWORLD
			$stmt = $db->prepare("INSERT INTO underworld(owner, soul) VALUES(:pid, :soul)");
			$stmt->execute([':pid' => $pid, ':soul' => $uwStartingSoul]);
		}

		if (!$tutorial) // check tutorial
			$updateArgs[] = "tutorial = -1";

		// Starting hourglass
		$updateArgs[] = "hourglass = " . (int) $startingHourglass;
		$updateArgs[] = "calenderDay = 0";

		// Daily Quest Initialization (Level Aware)
		$possible_types = [1, 6, 7, 8, 11, 12, 13, 14, 15, 24]; // Lvl 1 accessible types only
		$lvl = 1; // Always Level 1 for new accounts
		$now = Misc::getNow();

		// Level aware reward — tek kaynak: sf_daily_quest_reward()  (N4f)
		// (lvl 1'de sonuc eskisiyle AYNI: 1000. Yine de ayni fonksiyon kullanilir
		//  ki dorduncu bir kopya olarak zamanla kaymasin.)
		// $dq_ref = Account::generateQuest($lvl, 300);
		// $dq_reward = $dq_ref['exp'];
		$dq_reward = sf_daily_quest_reward((int) $lvl);

		$dq_type = $possible_types[array_rand($possible_types)];
		$dq_outof = 1;
		switch ($dq_type) {
			case 1:
				$dq_outof = 10;
				break; // Win 10 arena fights
			case 6:
				$dq_outof = rand(5, 20);
				break; // Adventures
			case 7:
				$dq_outof = 10;
				break; // Drink Beer
			case 8:
				$dq_outof = rand(5, 20);
				break; // Wheel of Fortune
			case 11:
			case 12:
			case 13:
			case 14:
			case 15:
				$dq_outof = rand(5, 20);
				break; // Attributes
			case 16:
				$dq_outof = 5;
				break; // Dismantle Item
			case 18:
				$dq_outof = 10;
				break; // Dungeon/Pet Fights
			case 19:
				$dq_outof = 10;
				break; // Gem Mine
			case 20:
				$dq_outof = rand(3, 9);
				break; // Feed Pets
			case 24:
				$dq_outof = 5;
				break; // Gambler
			default:
				$dq_outof = 1;
				break;
		}
		$updateArgs[] = "dq_type = $dq_type";
		$updateArgs[] = "dq_outof = $dq_outof";
		$updateArgs[] = "dq_current = 0";
		$updateArgs[] = "dq_reward = $dq_reward";
		$updateArgs[] = "claim_dq = 0";
		$updateArgs[] = "newday = '$now'";

		// PrÃ¼fen, ob $pid gÃ¼ltig ist
		if (is_numeric($pid)) {
			// Update-Statement ausfÃ¼hren
			$sql = 'UPDATE players SET ' . join(', ', $updateArgs) . ' WHERE ID = :pid';
			$stmt = $db->prepare($sql);
			$result = $stmt->execute([':pid' => (int) $pid]);

			// ÃœberprÃ¼fen, ob das Update erfolgreich war
			if ($result === false) {
				// Fehler ausgeben
				$errorInfo = $db->errorInfo();
				error_log("Datenbankfehler in accountcreate: " . $errorInfo[2]);
			}
		} else {
			error_log("Fehler in accountcreate: UngÃ¼ltige Spieler-ID.");
		}

		/* ★ DISCORD BILDIRIMI (liste md.20) — kayit BASARIYLA bittiginde.
		   ⚠️ Yalniz karakter ADI ve sinifi. E-POSTA, IP ve sifre GONDERILMEZ —
		      gizlilik kurali: sf/discord.php basi.
		   ⚠️ `exit()`ten ONCE olmali; sonrasi calismaz. */
		sf_ac_register_account($db, (int) $pid);
		sf_ac_auth_attempt($db, 'register', 'success', (string) $name, (int) $pid);

		if (function_exists('sf_discord_notify')) {
			sf_discord_notify('register', 'Yeni oyuncu katildi', [
				'Karakter' => $name,
				'Sinif'    => (string) $class,
			], 0x3498DB);
		}

		//resp
		exit("skipallow:" . $adventureMushSkip . "&timestamp:" . $GLOBALS["CURRTIME"] . "&playerid:$pid&tracking.s:signup&success:");
		break;
	case 'accountcheck':
		//success if name avalible, error in case of login
		//if keyid default, give out another keyset
		// Check IP block
		if (Misc::isIpBlocked($ip))
			exit("&Error:your ip is blocked");
		$keyId = "0-0K36aS2567C735";
		$key = "5O4ddy4KZLs41n6W";
		$name = $args[0];
		//check if name allowed, if not exit like this
		if (preg_match('/[^A-Za-z0-9 ]/', $name) || strlen($name) > 26)
			exit('&Error:Numbers and Signs are Banned');
		//client reserved name
		if (preg_match('/admin/', strtolower($name)) || preg_match('/tulaj/', strtolower($name)) || preg_match('/owner/', strtolower($name)) || preg_match('/system/', strtolower($name)) || preg_match('/nigger/', strtolower($name)) || preg_match('/hitler/', strtolower($name)) || preg_match('/jude/', strtolower($name)) || preg_match('/fuck/', strtolower($name)) || preg_match('/dev/', strtolower($name)))
			exit('&Error:This username is Banned');
		//numeric numbers not allowed, compliactions with arena, clients fault...
		if (is_numeric($name))
			exit('&Error:Numbers and Signs are Banned');
		$qry = $db->prepare("SELECT name FROM players WHERE name = :name");
		$qry->bindParam(':name', $name);
		$qry->execute();
		//if character exists -> login
		if ($qry->fetch(PDO::FETCH_ASSOC))
			exit("&Error:character exists&cryptoid:$keyId&cryptokey:$key");
		//if name is free
		exit("Success:&cryptoid:$keyId&cryptokey:$key");
		break;
	case 'accountlogin':
		sf_ac_preflight($db);
		// Check IP block
		if (Misc::isIpBlocked($ip))
			exit("&Error:your ip is blocked");
		$qry = $db->prepare("SELECT players.*, fortress.*, guilds.portal AS guild_portal, guilds.instructor, guilds.treasure, guilds.dungeon AS raid FROM players LEFT JOIN fortress ON players.ID = fortress.owner LEFT JOIN guilds ON players.guild = guilds.ID WHERE players.name = :name");
		$qry->bindParam(':name', $args[0]);
		$qry->execute();
		$playerData = $qry->fetch(PDO::FETCH_ASSOC);
		/* ⚠️ SIRA ONEMLI: "bulundu mu" kontrolu satiri OKUMADAN once gelir.
		   Onceden `$playerID = $playerData["ID"];` bu kontrolun USTUNDEYDI; olmayan
		   bir kullanici adiyla her giris denemesinde `$playerData` false oldugu icin
		   log/error.log'a `Trying to access array offset on false` yaziyordu.
		   Davranis dogruydu (hemen "player not found" ile cikiyor) ama log
		   sisiyordu ve gercek hatalari gormek zorlasiyordu. */
		if (!$playerData) {
			sf_ac_auth_attempt($db, 'login', 'not_found', (string) ($args[0] ?? ''), 0);
			exit('&Error:player not found');
		}
		$playerID = $playerData["ID"];
		if (sha1($playerData['password'] . $args[2]) != $args[1]) {
			sf_ac_auth_attempt($db, 'login', 'wrong_pass', (string) ($args[0] ?? ''), (int) $playerID);
			exit('&Error:wrong pass');
		}
		sf_ac_login_guard($db, $playerData);
		// Check ban
		if ($playerData['banned'] != 0) {
			exit('&Error:admin lock permanent');
		}
		//get items
		$stmt = $db->prepare("SELECT * FROM items WHERE owner = :id ORDER BY slot ASC");
		$stmt->execute([':id' => $playerData['ID']]);
		$items = $stmt->fetchAll(PDO::FETCH_ASSOC);
		// gen ssid and randpw (Fix by Greg)
		// also whispers are empty cuz echoed it
		$ssid = md5(microtime() . $playerID);
		$loco = rand(1, 999);
		$time = $GLOBALS["CURRTIME"];
		// ★★★ OTURUM CEREZI SERTLESTIRILDI (2026-07-28, D-119)
		// Onceki hal: `setcookie('ssid', $ssid);` — bayrak YOK.
		// RISK: `ssid` yalniz oturumu degil, **ADMIN PANELININ CSRF JETONUNU** da
		//   uretiyor (`sf_admin_csrf` = sha256(ssid|kapsam|passSalt)). Yani cerezi
		//   okuyabilen bir XSS hem oturumu hem CSRF korumasini birden ele geciriyordu:
		//   tam panel yetkisi, DB dokumu dahil.
		// ⚠️ HttpOnly EKLEMEDEN ONCE dogrulandi: hicbir JS bu cerezi okumuyor
		//   (`res/**/*.js` taramasi bos, loader.js'te `document.cookie` yok). Oyun
		//   istemcisi oturumu GIRIS YANITINDAN aliyor, cerezden degil. Cerezi yalniz
		//   PHP sayfalarimiz kullaniyor (menu · shop · payment · admin).
		// `secure` yalnizca HTTPS'te: localhost http oldugu icin kosulsuz verilseydi
		//   cerez hic kurulmaz ve giris calismazdi.
		$__cookieOpts = [
			'expires'  => 0,          // oturum cerezi
			'path'     => '/',
			'httponly' => true,       // JS okuyamaz
			'samesite' => 'Lax',      // baska siteden gelen isteklerde gonderilmez
			'secure'   => (!empty($_SERVER['HTTPS']) && strtolower((string) $_SERVER['HTTPS']) !== 'off'),
		];
		setcookie('ssid', $ssid, $__cookieOpts);
		setcookie('usid', (string) $playerID, $__cookieOpts);
		/* Root gateway oturumu root hostunda acilir. Menu/shop/support ise secili
		   dunyanin sN hostunda calisir. Genel `ssid`yi domain geneline yaymak ayni
		   anda iki dunya oturumunu birbiriyle ezerdi; bunun yerine dunya-adli,
		   HttpOnly kopru cerezleri tutulur. settings.php yalniz kendi dunyasinin
		   kopyasini `$_COOKIE['ssid'/'usid']` olarak gorur. */
		if (defined('SF_GAME_ROOT_GATEWAY') && SF_GAME_ROOT_GATEWAY) {
			$__bridgeBase = function_exists('sf_world_base') ? sf_world_base() : '';
			$__bridgeWorld = (int) ($GLOBALS['sfServerNo'] ?? 0);
			if ($__bridgeBase !== '' && $__bridgeWorld > 0) {
				$__bridgeOpts = $__cookieOpts;
				$__bridgeOpts['domain'] = '.' . $__bridgeBase;
				setcookie('sfssid_' . $__bridgeWorld, $ssid, $__bridgeOpts);
				setcookie('sfusid_' . $__bridgeWorld, (string) $playerID, $__bridgeOpts);
			}
		}
		/* ⛔ AREYUZ BAYRAGI (D-155) — `ssid` HttpOnly, JS onu OKUYAMAZ (bilerek:
		   admin CSRF jetonunu da uretiyor). Ama sayfa arayuzunun "girisli mi"
		   sorusuna cevap vermesi gerekiyor:
		     · giris YAPMAMIS ziyaretciye sol ustteki `panel` dugmesi gorunuyordu
		     · giris/kayit Unity ICINDE oldugu icin sayfa YENILENMIYOR ⇒ alt cubuk
		       (WEBSHOP · CHAT · BUG REPORT) yenilenene kadar HIC gelmiyordu
		   Bu cerez SIR TASIMAZ — yalniz "arayuz cizilsin mi" bayragi. Uc noktalar
		   oturumu ZATEN `ssid` ile dogruluyor, sahte bir `uiauth` en fazla 401 alan
		   bos bir cubuk cizdirir. Bu yuzden HttpOnly DEGIL; diger bayraklar ayni. */
		$__uiOpts = $__cookieOpts;
		$__uiOpts['httponly'] = false;
		/* ★★★ DEGER ARTIK "1" DEGIL, OTURUMUN ACILDIGI DUNYA NUMARASI (D-250)
		   Tek PLAY mimarisinde sayfa `roadpvp.online`da, oyun istegi ise
		   `s3.roadpvp.online`a gidiyor. Sayfa oyuncunun hangi dunyada oldugunu
		   BASKA HICBIR YERDEN ogrenemez: `ssid` HttpOnly, oyun istemcisi de
		   sayfaya haber vermiyor. Bu cerez `ssid` ILE AYNI ANDA AYNI ISTEKTE
		   kuruluyor ⇒ "oturum hangi host'ta acildi" sorusunun KESIN cevabi.
		   Alt cubuk (WEBSHOP · BUG REPORT) pencerelerini buna gore o dunyanin
		   host'unda aciyor; DB secimi zaten HTTP_HOST'a bakiyor ⇒ webshop ve
		   hata bildirimi kendiliginden DOGRU veritabaninda calisiyor.
		   ⚠️ SIR TASIMIYOR: dunya numarasi `config1.php`de zaten aciktan
		      istemciye veriliyor. `ssid` HOST'A OZEL KALIYOR — genisletilen
		      yalniz bu arayuz bayragi.
		   ⚠️ ALAN ADI GENISLETILDI (`.roadpvp.online`): host'a ozel kalsaydi
		      `s3`e yazilirdi, sayfa `roadpvp.online`da onu OKUYAMAZ ve cubuk hic
		      cizilmezdi. Yerelde taban noktasiz (`localhost`) ⇒ `sf_world_base()`
		      bos doner ve `domain` HIC verilmez: tarayici `localhost` icin
		      `domain=`li cerezi REDDEDIYOR, verilse giris cubugu yerelde olurdu. */
		$__uiWorld = (int) ($GLOBALS['sfServerNo'] ?? 1);
		$__uiBase  = function_exists('sf_world_base') ? sf_world_base() : '';
		if ($__uiBase !== '') {
			/* ⚠️ ESKI HOST'A OZEL KAYDI SIL. Ayni adda iki cerez (biri host'a ozel,
			   biri alan adi genisligi) yan yana YASAR ve `document.cookie` ikisini
			   de gosterir — hangisinin once geldigi TANIMSIZ. Silme `domain`
			   VERMEDEN yapiliyor, yani yalniz host'a ozel olani dusurur; asagida
			   kurulan genis cerezi etkilemez. */
			$__uiKill = $__uiOpts;
			$__uiKill['expires'] = 1;
			setcookie('uiauth', '', $__uiKill);
			$__uiOpts['domain'] = '.' . $__uiBase;
		}
		setcookie('uiauth', (string) $__uiWorld, $__uiOpts);
		// ⚠️ `players.ip` = SON GIRIS IP'si (kayit IP'si `reg_ip`'dedir, N4e).
		//    Eskiden buraya `Misc::getClientIp()` sonucu yaziliyordu; o fonksiyon
		//    ozel/yerel araliklari ELEDIGI icin yerelden veya vekil arkasindan
		//    yapilan her giriste alani NULL'a (bos) cekiyordu — alan pratikte
		//    kullanilamaz haldeydi. `getRegistrationIp()` elemez, REMOTE_ADDR'i verir.
		$loginIp = Misc::getRegistrationIp();
		$qry = $db->prepare('UPDATE players SET whisper = "", ip = ?, ssid = ?, poll = ? WHERE ID = ?');
		$qry->execute([$loginIp, $ssid, $time, $playerData['ID']]);
		sf_ac_record_login($db, (int) $playerData['ID']);
		sf_ac_auth_attempt($db, 'login', 'success', (string) ($args[0] ?? ''), (int) $playerData['ID']);
		//By Jack
		//Infinite beers
		if ($infiniteBeer) {
			$playerData['beers'] = 0;
			$db->prepare("UPDATE players SET beers = 0 WHERE ID = :id")->execute([":id" => $playerData['ID']]);
		}
		//Infinite wheel spins
		if ($infiniteWheel) {
			$playerData['wheelcounts'] = 0;
			$db->prepare("UPDATE players SET wheelcounts = 0 WHERE ID = :id")->execute([":id" => $playerData['ID']]);
		}
		//get copycats
		$stmt = $db->prepare("SELECT * FROM copycats WHERE owner = :id ORDER BY class ASC");
		$stmt->execute([':id' => $playerData['ID']]);
		$copycats = $stmt->fetchAll();
		//get messages (PM + News)
		$messages = getMixedMessageList($db, (int) $playerData['ID']);
		//create account obj
		$acc = new Account($playerData, $items, $copycats, true);

		// Daily Quest Failsafe Initialization
		// Only generate if type is 0 AND not yet claimed today
		if (($acc->data["dq_type"] == 0 || $acc->data["dq_outof"] == 0) && $acc->data["claim_dq"] == 0) {
			// User requested types: 1, 6, 7, 8, 11-15, 16, 18, 19, 20, 24
			$possible_types = [1, 6, 7, 8, 11, 12, 13, 14, 15, 24]; // Base types
			$lvl = (int) $acc->data['lvl'];

			if ($lvl >= 25) {
				$possible_types[] = 19;
			} // Gem Mine (19)
			if ($lvl >= 75) {
				$possible_types[] = 18;
				$possible_types[] = 20;
			} // Dungeon/Pet (18), Feed (20)
			if ($lvl >= 90) {
				$possible_types[] = 16;
			} // Dismantle (16)

			// Level aware reward — tek kaynak: sf_daily_quest_reward()  (N4f)
			$dq_reward = sf_daily_quest_reward((int) $lvl);

			$dq_type = $possible_types[array_rand($possible_types)];
			$dq_outof = 1;

			switch ($dq_type) {
				case 1:
					$dq_outof = 10;
					break; // Win 10 arena fights
				case 6:
					$dq_outof = rand(5, 20);
					break; // Adventures
				case 7:
					$dq_outof = 10;
					break; // Drink Beer
				case 8:
					$dq_outof = rand(5, 20);
					break; // Wheel of Fortune
				case 11:
				case 12:
				case 13:
				case 14:
				case 15:
					$dq_outof = rand(5, 20);
					break; // Attributes
				case 16:
					$dq_outof = 5;
					break; // Dismantle Item
				case 18:
					$dq_outof = 10;
					break; // Dungeon/Pet Fights
				case 19:
					$dq_outof = 10;
					break; // Gem Mine
				case 20:
					$dq_outof = rand(3, 9);
					break; // Feed Pets
				case 24:
					$dq_outof = 5;
					break; // Gambler
				default:
					$dq_outof = 1;
					break;
			}

			$stmt = $db->prepare("UPDATE players SET dq_type = :type, dq_outof = :outof, dq_current = 0, dq_reward = :reward, claim_dq = 0 WHERE ID = :id");
			$stmt->execute([':type' => $dq_type, ':outof' => $dq_outof, ':reward' => $dq_reward, ':id' => (int) $acc->data['ID']]);
			$acc->data["dq_type"] = $dq_type;
			$acc->data["dq_outof"] = $dq_outof;
			$acc->data["dq_current"] = 0;
			$acc->data["dq_reward"] = $dq_reward;
			$acc->data["claim_dq"] = 0;
		}

		$stmt = $db->prepare('SELECT Count(ID) AS c FROM messages WHERE reciver = :id AND hasRead = false');
		$stmt->execute([':id' => $playerData['ID']]);
		$acc->data['new_msg'] = $stmt->fetch(PDO::FETCH_ASSOC)['c'];
		/* tutorial skip — "tum ipuclari kapali" sayilan degerler  (D-146)
		   ⚠️ 2147483647 LISTEYE EKLENDI: `getPlayerSave()` artik 24 bit yerine
		      31 bitlik maske gonderiyor. Istemci o degeri geri kaydederse burasi
		      onu "ayarlanmamis" sanip -1'e EZERDI. Zararsizdi (yine ayni maskeye
		      cevriliyor) ama her istekte gereksiz bir UPDATE uretiyordu. */
		if (!$tutorial) {
			if ($acc->data['tutorial'] != -1
				&& $acc->data['tutorial'] != 16777215
				&& $acc->data['tutorial'] != 2147483647) {
				$stmt = $db->prepare("UPDATE players SET tutorial = -1 WHERE ID = :id");
				$stmt->execute([':id' => $playerData['ID']]);
				$acc->data['tutorial'] = -1;
			}
		}
		//tutorial set
		if ($tutorial && $acc->data['tutorial'] == -1) {
			$stmt = $db->prepare("UPDATE players SET tutorial = 0 WHERE ID = :id");
			$stmt->execute([':id' => $playerData['ID']]);
			$acc->data['tutorial'] = 0;
		}
		$ret[] = "login count:" . $loco;
		$ret[] = "sessionid:" . $ssid;
		$ret[] = "inboxcapacity:100";
		$ret[] = "ownplayersave.playerSave:" . $acc->getPlayerSave();
		$ret[] = "owndescription.s:" . $playerData['description'];
		$ret[] = "ownplayername.r:" . $acc->getName();
		$acc->data['allplayer'] = $db->query("SELECT Count(*) AS c FROM players WHERE honor > -1")->fetch(PDO::FETCH_ASSOC)['c'];
		$ret[] = "maxrank:" . $acc->data['allplayer'];
		//$ret[] = "skipallow:1";
		$ret[] = "skipallow:" . $adventureMushSkip;
		$uw = new Underworld($acc->data["ID"]);
		if ($uw->haveIt) {
			$ret[] = "underworldprice.underworldPrice(10):" . $uw->getUpgradePrice();
			$ret[] = "underworldupgradeprice.underworldupgradePrice(3):" . $uw->getUnitUpgradePrice();
			$ret[] = "underworldmaxsouls:" . $uw->getMaxSouls();
		}
		$ret[] = "fortresspricereroll:" . $acc->fortressRerollPrice();
		$ret[] = "fortressprice.fortressPrice(13):" . $acc->getFortressPriceSave();
		$ownShield = isset($acc->data['shield_until']) ? (int) $acc->data['shield_until'] : 0;
		$ownShieldHalf = ($ownShield > 0) ? ($ownShield + 3600) : 0;
		$ret[] = "fortressprotectiontimerfull:" . $ownShield;
		$ret[] = "fortressprotectiontimerhalf:" . $ownShieldHalf;
		$ret[] = "fortressGroupPrice.fortressPrice:" . $acc->getHallOfKnightsPriceSave();
		$ret[] = "unitprice.fortressPrice(3):" . $acc->getTrainUnitsPrice();
		$ret[] = "upgradeprice.upgradePrice(3):" . $acc->getUpgradeUnitsPrice();
		$ret[] = "unitlevel(4):" . $acc->getUnitLvls();
		// Fixed in PetsSave
		// Blacksmith fix by Jack (4,999,999 bug)
		/*if($acc->data["blacksmith"] != null) {
			$blacksmith = $acc->data["blacksmith"];
		}else{
			$blacksmith = "0/0/0/0";
		}*/
		// Pets by Greg
		$pD = new Pets($acc->data["pets"], $acc->data["petsFed"], $acc->data["petsDung"], $acc->data["petsPvP"], $acc->data["petsBest2"], null, $acc->data['blacksmith'], $acc->data["pethonor"]);
		if ($pD->havePets()) {
			$ret[] = "petsdefensetype:" . $pD->pvpData[0][1];
			$ret[] = "ownpets.petsSave:" . $pD->getPetsSave();
		}
		if (($fortressBackpackSize = $acc->getFortressBackpackSize()) > 0)
			$ret[] = "fortresschest.item(" . $fortressBackpackSize . "):" . $acc->getFortressBackpackSave();
		$ret[] = "singleportalenemylevel:200";
		if ($acc->hasTower()) {
			$ret[] = "owntower.towerSave:" . $acc->getTowerSave($uw);
			$ret[] = "owntowerlevel:0"; // Idk
		} elseif ($uw->haveIt) {
			$ret[] = "owntowerlevel:0"; // Maintain consistency for underworld-only players if needed
		}
		if ($acc->hasDollUnlocked()) {
			foreach ($acc->getDollResponsePackets() as $packet)
				$ret[] = $packet;
		}
		//guild		
		if ($acc->hasGuild()) {
			$guild = new Guild($acc->data['guild']);
			$ret[] = 'owngroupsave.groupSave:' . $guild->getGroupSave();
			$ret[] = "owngrouppotion.r:" . $guild->getPotionData();
			$ret[] = "owngroupknights.r:" . $guild->getHokData();
			$ret[] = "owngroupname.r:" . $guild->data['name'];
			$ret[] = "owngroupdescription.s:" . $guild->data['descr'];
			$ret[] = "owngroupmember.r:" . $guild->getMemberList();
			$ret[] = "owngrouprank:" . $guild->getRank();
			if (($oga = $guild->getOwnGroupAttack()) !== false)
				$ret[] = $oga;
			$stmt = $db->prepare("SELECT Max(chattime) as chattime FROM guildchat WHERE guildID = :gid");
			$stmt->execute([':gid' => $playerData['guild']]);
			$chattime = $stmt->fetch(PDO::FETCH_ASSOC)['chattime'];
			$chat = Chat::getChat($playerData['guild']);
			$ret[] = 'chathistory.s(5):' . Chat::formatChat($chat);
			$ret[] = "chattime:$chattime";
			$ret[] = 'groupskillprice(6):' . $guild->getUpgradeSkillPriceSave();
			appendGuildPetStatePackets($db, $ret, $acc->data, $guild);
		}
		// Whispers by Greg
		$whisper = Chat::formatWhispers($playerData['whisper']);
		if ($whisper != '') {
			$ret[] = 'chatwhisper.s:' . $whisper;
		}
		//  Witch by Greg
		$ret[] = "witch.witchData:9/{$acc->getWitchData()}/1452384000/0/1402139157/9/6/51/1387968268/0/61/1389353441/5/31/1390907951/8/101/1392626428/1/71/1394196822/2/41/1396169319/4/81/1398237044/7/11/1400137421/3/91/1402139201/0/0/0/0/0/0/0/0/0/0/0/0/0/0/0/";
		$ret[] = "tavernspecial:" . $currEvent;
		$ret[] = "tavernspecialsub:" . $currSpecialSub;
		$ret[] = 'wagesperhour:' . Account::getWagesPerHour($playerData['lvl']);
		$ret[] = "dragongoldbonus:13";
		$ret[] = "toilettfull:" . $acc->toiletFullToday();
		$ret[] = 'messagelist.r:' . Chat::formatMessages($messages);
		// Combatlog by Greg
		$ret[] = "combatloglist.s:" . $acc->getCombatLog();
		// Friends by Greg - v2
		$ret[] = "friendlist.r:" . $acc->friendList();
		if ($acc->hasAlbum()) {
			$ret[] = "scrapbook.r:" . $acc->album->data;
			// Legendary albüm AYRI bitfield (48 bayt) — `playerpollscrapbook`'a ek olarak
			// GİRİŞTE de gönderiliyor: client albüm modelini açılışta kurup önbelleğe
			// alıyor olabilir (probe turu 1'de hiçbir şey "bulundu" işaretlenmedi).
			$ret[] = "legendaries.r:" . sf_leg_album_payload($db, (int) $acc->data['ID']);
		}
		//$ret[] = "skipallow:1";
		$ret[] = "skipallow:" . $adventureMushSkip;
		$ret[] = "timestamp:" . $GLOBALS["CURRTIME"];
		//$ret[] = "serverversion:1245";
		//$ret[] = "serverversion:1268";
		$ret[] = "serverversion:" . $gameVersion;
		$ret[] = "preregister:" . ($preregisterStart ?? 0) . "/" . ($preregisterEnd ?? 0) . "/" . ($preregisterTimezone ?? $timezone);
		$ret[] = "rankmaxplayer:" . (int) $db->query("SELECT COUNT(*) AS c FROM players")->fetch(PDO::FETCH_ASSOC)['c'];
		$ret[] = "rankmaxgroup:" . (int) $db->query("SELECT COUNT(*) AS c FROM guilds")->fetch(PDO::FETCH_ASSOC)['c'];
		$ret[] = "country:" . strtoupper($serverCountryIso2 ?? "");
		// Achievments by Greg
		$acc->checkAchievements(); // Update achievements
		$achi = $acc->achievments->getText();
		$ret[] = "achievement(208):" . implode("/", $achi);
		// Boi I ran
		//$ret[] = "fortresswalllevel:3";
		$ret[] = 'languagecodelist.r:' . Misc::getCountryID(0, true);
		$ret[] = $acc->getDungeonResponse();
		$ret[] = 'unlockfeature:' . $acc->unlockFeature();
		$ret[] = "success:";
		// cal
		$ret[] = 'calenderinfo:' . sf_calendar_get_info_string($acc->data);
		ensureHellevatorSchema($db);
		appendHellevatorStatePackets($db, $ret, $acc->data, (int) $GLOBALS["CURRTIME"]);
		appendDotStatePackets($db, $ret, $acc->data, (int) $GLOBALS["CURRTIME"]);
		appendHellevatorRankingPackets($db, $ret, $acc->data, []);

		break;
	case 'accountremove':
	case 'accountremovefromworld':
	case 'accountdeletefromworld':
	case 'accountworlddelete':
	case 'accountdelete': // Delete Account By KaiserNero
		$name = trim($args[0] ?? '');
		if ($name === '') {
			exit('&Error:player not found');
		}
		$qry = $db->prepare("SELECT ID, name, guild, guild_rank FROM players WHERE name = :name LIMIT 1");
		$qry->bindParam(':name', $name, PDO::PARAM_STR);
		$qry->execute();
		$playerData = $qry->fetch(PDO::FETCH_ASSOC);
		if (!$playerData) {
			exit('&Error:player not found');
		}

		$playerId = (int) $playerData['ID'];
		$guildId = (int) $playerData['guild'];
		$guildRank = (int) $playerData['guild_rank'];

		// Optional log table on some setups - ignore if it does not exist.
		try {
			$logQry = $db->prepare("INSERT INTO login_check (username, date, IP, state) VALUES (:username, :date, :IP, :state)");
			$logQry->bindParam(':username', $playerData['name']);
			$date = date('Y-m-d H:i:s');
			$IP = Misc::getClientIp();
			$state = 'Account Delete';
			$logQry->bindParam(':date', $date);
			$logQry->bindParam(':IP', $IP);
			$logQry->bindParam(':state', $state);
			$logQry->execute();
		} catch (Throwable $e) {
			// Best effort only.
		}

		try {
			/* ★ SILME LISTESI, ISLEMDEN ONCE VAR OLAN TABLOLARA GORE SUZULUYOR.
			   ⛔ ONCEDEN SUZULMUYORDU ve bu, hesap silmeyi TAMAMEN COKERTEBILECEK
			      bir tuzakti: listedeki tablolardan biri o kurulumda YOKSA
			      `DELETE` istisna atar, islem geri alinir ve hesap SILINEMEZ.
			      Aday cok: `chat_messages` (bu sunucuda hicbir sey yazmiyor),
			      `arena_merchant`, `hellevator_reward_claims`, `uploaded_portraits`,
			      `fortressfightlogs` — hepsi sonradan eklenmis tablolar ve canliya
			      elle yuklenen bir kurulumda eksik olabilir.
			      Ayni sinif hata `dice` tablosunda GERCEKTEN yasandi (D-200):
			      gun donumundeki ilk istegi olduruyordu.
			   ⚠️ Sessizce atlamak DEGIL, VAR OLANI silmek: tablo varsa silme
			      islemin icinde ve geri alinabilir kaliyor. */
			$hedefler = [
				'copycats'                 => 'owner = :pid',
				'fortress'                 => 'owner = :pid',
				'guildchat'                => 'playerID = :pid',
				'guildinvites'             => 'playerID = :pid',
				'items'                    => 'owner = :pid',
				'messages'                 => 'sender = :pid OR reciver = :pid',
				'playerfightlogs'          => 'attacker = :pid OR defender = :pid',
				'fortressfightlogs'        => 'attacker = :pid OR defender = :pid',
				'hellevatorfightlogs'      => 'player = :pid',
				'underworld'               => 'owner = :pid',
				'arena_merchant'           => 'player_id = :pid',
				'chat_messages'            => 'sender = :pid',
				'hellevator_reward_claims' => 'player_id = :pid',
				'uploaded_portraits'       => 'player_id = :pid',
				// Yeni ozelliklerin kayitlari da hesapla birlikte gitsin
				'premium_gift_claims'      => 'player_id = :pid',
				'shop_level_claims'        => 'player_id = :pid',
				'sf_giveaway_entries'      => 'player_id = :pid',
				'sf_giveaway_wins'         => 'player_id = :pid',
			];
			$deleteStatements = [];
			foreach ($hedefler as $tablo => $kosul) {
				try {
					$q = $db->query("SHOW TABLES LIKE " . $db->quote($tablo));
					if ($q && $q->rowCount() > 0) {
						$deleteStatements[] = "DELETE FROM `$tablo` WHERE $kosul";
					}
				} catch (Throwable $e) {
					// Tablo listesi okunamazsa o tablo atlanir; silme yine calisir.
				}
			}

			$db->beginTransaction();

			foreach ($deleteStatements as $sql) {
				$stmt = $db->prepare($sql);
				$stmt->bindValue(':pid', $playerId, PDO::PARAM_INT);
				$stmt->execute();
			}

			// Indirect references to target player ID
			$arenaRefQry = $db->prepare("UPDATE players
					SET arena_nme1 = IF(arena_nme1 = :pid, 0, arena_nme1),
						arena_nme2 = IF(arena_nme2 = :pid, 0, arena_nme2),
						arena_nme3 = IF(arena_nme3 = :pid, 0, arena_nme3)
					WHERE arena_nme1 = :pid OR arena_nme2 = :pid OR arena_nme3 = :pid");
			$arenaRefQry->bindValue(':pid', $playerId, PDO::PARAM_INT);
			$arenaRefQry->execute();

			$fortressRefQry = $db->prepare("UPDATE fortress SET enemyid = 0, enemytime = 0 WHERE enemyid = :pid");
			$fortressRefQry->bindValue(':pid', $playerId, PDO::PARAM_INT);
			$fortressRefQry->execute();

			// Guild cleanup: if this was the last member, remove guild objects. If leader remains in guild with members, promote one.
			if ($guildId > 0) {
				$guildMembersQry = $db->prepare("SELECT ID FROM players WHERE guild = :guild AND ID <> :pid ORDER BY guild_rank ASC, ID ASC");
				$guildMembersQry->bindValue(':guild', $guildId, PDO::PARAM_INT);
				$guildMembersQry->bindValue(':pid', $playerId, PDO::PARAM_INT);
				$guildMembersQry->execute();
				$remainingMembers = $guildMembersQry->fetchAll(PDO::FETCH_ASSOC);

				if (count($remainingMembers) === 0) {
					$guildDeleteQueries = [
						"DELETE FROM guildchat WHERE guildID = :guild",
						"DELETE FROM guildinvites WHERE guildID = :guild",
						"DELETE FROM guildslots WHERE guildID = :guild",
						"DELETE FROM guildfights WHERE guildAttacker = :guild OR guildDefender = :guild",
						"DELETE FROM guildfightlogs WHERE guildAttacker = :guild OR guildDefender = :guild",
						"DELETE FROM guilds WHERE ID = :guild"
					];
					foreach ($guildDeleteQueries as $guildSql) {
						$guildQry = $db->prepare($guildSql);
						$guildQry->bindValue(':guild', $guildId, PDO::PARAM_INT);
						$guildQry->execute();
					}
				} elseif ($guildRank === 1) {
					$newLeaderId = (int) $remainingMembers[0]['ID'];
					$promoteQry = $db->prepare("UPDATE players SET guild_rank = 1 WHERE ID = :newLeader");
					$promoteQry->bindValue(':newLeader', $newLeaderId, PDO::PARAM_INT);
					$promoteQry->execute();
				}
			}

			$deletePlayerQry = $db->prepare("DELETE FROM players WHERE ID = :pid LIMIT 1");
			$deletePlayerQry->bindValue(':pid', $playerId, PDO::PARAM_INT);
			$deletePlayerQry->execute();

			$db->commit();
			$existsCheckQry = $db->prepare("SELECT COUNT(*) FROM players WHERE ID = :pid");
			$existsCheckQry->bindValue(':pid', $playerId, PDO::PARAM_INT);
			$existsCheckQry->execute();
			$remaining = (int) $existsCheckQry->fetchColumn();
			exit('sfgame:1&act:AccountDelete&success:');
		} catch (Throwable $e) {
			if ($db->inTransaction()) {
				$db->rollBack();
			}
			exit('&Error:delete failed');
		}
		break;
	case 'playerchangebardinstrument':
		if (is_numeric($args[0])) {
			$acc = new Account(null, null, false, false);
			// Validate instrument (1-3) - assuming 3 instruments
			// User provided code didn't check range, but safest to keep it general or check if needed.
			// Let's stick to user's code for now but add basic type safety logic if it was missing.
			// Actually, user provided code:
			$acc->data['mask_type'] = $args[0];
			$ret[701] = $args[0];
			$ret[] = "ownplayersave.playerSave:" . $acc->getPlayerSave();
			$uw = new Underworld($acc->data['ID']);

			// Blacksmith fix if not set
			$blacksmith = isset($acc->data['blacksmith']) ? $acc->data['blacksmith'] : "0/0/0/0";
			[$blacksmithMetal, $blacksmithArcane] = getBlacksmithResourcePair((string) $blacksmith);

			$ret[] = "resources:" . $acc->data["ID"] . "/" . $acc->data["mush"] . "/" . $acc->data["silver"] . "/" . (int) ($acc->data["luckycoin"] ?? 0) . "/" . (int) ($acc->data['hourglass'] ?? 0) . "/" . $acc->data['wood'] . "/" . (int) ($acc->data["safe_wood"] ?? 0) . "/" . $acc->data['stone'] . "/" . (int) ($acc->data["safe_stone"] ?? 0) . "/" . $blacksmithMetal . "/" . $blacksmithArcane . "/" . (int) ($uw->data['soul'] ?? 0) . "/" . $acc->data['food_black'] . "/" . $acc->data['food_orange'] . "/" . $acc->data['food_green'] . "/" . $acc->data['food_red'] . "/" . $acc->data['food_blue'] . "";
			$update = $db->prepare("UPDATE players SET mask_type=:type WHERE ID=:ID");
			$ID = $acc->data['ID'];
			$update->bindParam(':type', $args[0]);
			$update->bindParam(':ID', $ID);
			$update->execute();
		}
		$ret[] = 'Success:';
		break;
	case 'playerchangedruidmask':
		if (is_numeric($args[0])) {
			$acc = new Account(null, null, false, false);
			$type = 2; // Force druid mask type 2
			$acc->data['mask_type'] = $type;
			$ret[653] = $type;
			$ret[] = "ownplayersave.playerSave:" . $acc->getPlayerSave();
			$uw = new Underworld($acc->data['ID']);

			// Blacksmith fix if not set
			$blacksmith = isset($acc->data['blacksmith']) ? $acc->data['blacksmith'] : "0/0/0/0";
			[$blacksmithMetal, $blacksmithArcane] = getBlacksmithResourcePair((string) $blacksmith);

			$ret[] = "resources:" . $acc->data["ID"] . "/" . $acc->data["mush"] . "/" . $acc->data["silver"] . "/" . (int) ($acc->data["luckycoin"] ?? 0) . "/" . (int) ($acc->data['hourglass'] ?? 0) . "/" . $acc->data['wood'] . "/" . (int) ($acc->data["safe_wood"] ?? 0) . "/" . $acc->data['stone'] . "/" . (int) ($acc->data["safe_stone"] ?? 0) . "/" . $blacksmithMetal . "/" . $blacksmithArcane . "/" . (int) ($uw->data['soul'] ?? 0) . "/" . $acc->data['food_black'] . "/" . $acc->data['food_orange'] . "/" . $acc->data['food_green'] . "/" . $acc->data['food_red'] . "/" . $acc->data['food_blue'] . "";
			$update = $db->prepare("UPDATE players SET mask_type=:type WHERE ID=:ID");
			$ID = $acc->data['ID'];
			$update->bindParam(':type', $type);
			$update->bindParam(':ID', $ID);
			$update->execute();
		}
		$ret[] = 'Success:';
		break;
	// ★★★ HELLEVATOR'A KATIL — portal intro ekranindaki "BETRETEN / ENTER" butonu.
	//
	// KANIT ZINCIRI (client ikilisi, tahmin YOK):
	//   `GuildTournamentIntroScreen_OnStartClicked` (funcIdx 100407)
	//        -> `GroupTournamentJoinRequest__ctor`  (funcIdx 28279)
	//   Istek adi kurali BES ornekle dogrulandi (sinif adi -> kucuk harf komut):
	//        GroupTournamentBattleRequest          -> grouptournamentbattle          ✓ (bizde var)
	//        GroupTournamentPreviewRequest         -> grouptournamentpreview         ✓ (bizde var)
	//        GroupTournamentClaimRequest           -> grouptournamentclaim           ✓ (bizde var)
	//        GroupTournamentClaimDailyRequest      -> grouptournamentclaimdaily      ✓ (bizde var)
	//        GroupTournamentRankingOwnGroupRequest -> grouptournamentrankingowngroup ✓ (bizde var)
	//        GroupTournamentJoinRequest            -> grouptournamentjoin            ← EKSIKTI
	//
	// Bu komut olmadan intro ekrani zaten hic acilamiyordu (bkz. gtsave[3] notu),
	// ama acilsa bile "BETRETEN" bir yere varmiyordu. Ikisi birlikte cozulmeli.
	//
	// ⚠️ Yaptigi TEK sey bayragi 1'e cekmek. Kat, puan, bilet, sandik DEGISMEZ —
	//    katilim bir baslangic degil, bir GORUNURLUK esigi. Idempotent: ikinci
	//    cagride hicbir sey degismez, yine guncel durum doner.
	case 'grouptournamentjoin':
		ensureHellevatorSchema($db);
		$now = (int) $GLOBALS["CURRTIME"];
		$acc = new Account(null, null, false, false);
		$__jid = (int) ($acc->data['ID'] ?? 0);
		if ($__jid > 0 && (int) ($acc->data['hellevator_joined'] ?? 0) !== 1) {
			$db->prepare('UPDATE players SET hellevator_joined = 1 WHERE ID = :id')
				->execute([':id' => $__jid]);
			$acc->data['hellevator_joined'] = 1;
			sf_log_game_event('hellevator.join', ['player' => $__jid]);
		}
		// Katilim sonrasi client'in ANA CERCEVEYI acabilmesi icin tam durum lazim;
		// yalniz `gtsave` yetmez (canavar, odul, bilet sayaci hepsi ayri pakette).
		appendHellevatorStatePackets($db, $ret, $acc->data, $now);
		$ret[] = "Success:";
		break;
	case 'grouptournamentpreview':
		ensureHellevatorSchema($db);
		$now = (int) $GLOBALS["CURRTIME"];
		$acc = new Account(null, null, false, false);
		$gtSave = buildAndStorePlayerHellevatorSave($db, $acc->data, $now);
		$ret[] = "gtpreviewreward:" . buildHellevatorPreviewRewardList();
		$ret[] = "gtsave:" . implode("/", $gtSave);
		$ret[] = "Success:";
		break;
	case 'grouptournamentrankingowngroup':
		ensureHellevatorSchema($db);
		$now = (int) $GLOBALS["CURRTIME"];
		$acc = new Account(null, null, false, false);
		$guildID = (int) ($acc->data['guild'] ?? 0);
		$internalList = buildHellevatorOwnGuildInternalList($db, $guildID, '');
		$internalTxt = (count($internalList) > 0) ? (join(";", $internalList) . ";") : "";
		$today = (int) date('Ymd', $now);
		$pointsDay = (int) ($acc->data['hellevator_points_day'] ?? 0);
		$pointsToday = ($pointsDay === $today) ? max(0, (int) ($acc->data['hellevator_points_today'] ?? 0)) : 0;
		$ret[] = "gtinternal.r:" . $internalTxt;
		$ret[] = "gtdailypoints:" . $pointsToday;
		$ret[] = "Success:";
		break;
	case 'grouptournamentclaimdaily':
		ensureHellevatorSchema($db);
		$now = (int) $GLOBALS["CURRTIME"];
		$today = (int) date('Ymd', $now);
		$acc = new Account(null, null, false, false);
		$dailyGoal = max(1, (int) ($GLOBALS['hellevatorDailyCampaignGoal'] ?? 6000));
		$pointsDay = (int) ($acc->data['hellevator_points_day'] ?? 0);
		$pointsToday = ($pointsDay === $today) ? max(0, (int) ($acc->data['hellevator_points_today'] ?? 0)) : 0;
		$alreadyClaimed = ((int) ($acc->data['hellevator_daily_claim_day'] ?? 0) === $today);
		$claimGranted = false;
		// LOG DOĞRULADI: CLAIM butonu bu act'ı (GroupTournamentClaimDaily) gönderiyor → Hell Token SANDIK claim'i burada çalışmalı.
		$acc->data = applyHellevatorChestClaim($db, $acc->data, $now, $ret);
		if (false) { // eski DÜZ günlük ödül DEVRE DIŞI (sandık sistemi devraldı; çift ödül olmasın)
			$silverReward = max(2700, (int) round($dailyGoal * 0.45));
			$upd = $db->prepare("UPDATE players
					SET silver = silver + :silver_reward,
						hellevator_daily_claim_day = :claim_day
					WHERE ID = :id");
			$upd->bindValue(':silver_reward', $silverReward, PDO::PARAM_INT);
			$upd->bindValue(':claim_day', $today, PDO::PARAM_INT);
			$upd->bindValue(':id', (int) $acc->data['ID'], PDO::PARAM_INT);
			$upd->execute();
			$claimGranted = true;
		}
		$acc = new Account(null, null, false, false);
		$gtSave = buildAndStorePlayerHellevatorSave($db, $acc->data, $now);
		$dailyClaimedFlag = ($claimGranted || ((int) ($acc->data['hellevator_daily_claim_day'] ?? 0) === $today)) ? 1 : 0;
		// PandoraSF logu: gtsave 23/24/25 GERÇEK sunucuda HEP 0/0/0 — oraya sandık sayısı yazmak yanlış
		// yoldu (denendi, popup dolmadı). Claimable'ı client gtchest + seviye alanlarından kendi hesaplıyor.
		$__lc = $GLOBALS['__hellLastClaim'] ?? ['g' => 0, 'w' => 0, 's' => 0, 'm' => 0, 'a' => 0, 'c0' => 0, 'c1' => 0, 'c2' => 0];
		$__remC = $GLOBALS['__hellClaimableByType'] ?? [0, 0, 0];
		// ── REWARD POPUP'IN KÖK NEDENİ (client sınıf yapısından ÇÖZÜLDÜ) ───────────────────────────
		// gtdailyrewardclaimed 0/1 BAYRAK DEĞİL: DailyReward/DailyRewardNext/DailyRewardYesterday ile
		// aynı aileden, GuildTournamentDailyReward NESNESİ. Sınıf üyeleri (binary'den, sırasıyla):
		//   StartLevel / EndLevel / GoldChests / FortressChests / BlackSmithChests / Rewards[a,o,t,m,arc]
		// "1" gönderince StartLevel=1 olup sandık sayıları boş kalıyordu → GetChestCount()=0 → POPUP BOŞ.
		// Doğrusu: AZ ÖNCE CLAIM EDİLEN sandıkların tip bazlı sayısı + toplam içeriği.
		$__clG = (int) ($__lc['c0'] ?? 0); // alınan Gold sandık
		$__clF = (int) ($__lc['c1'] ?? 0); // alınan Fortress
		$__clB = (int) ($__lc['c2'] ?? 0); // alınan Blacksmith
		$__clEnd = (int) ($gtSave[6] ?? 0);
		$__clStart = max(0, $__clEnd - ($__clG + $__clF + $__clB));
		$ret[] = "gtdailyrewardclaimed:" . $__clStart . "/" . $__clEnd . "/"
			. $__clG . "/" . $__clF . "/" . $__clB . "/"
			. (int) $__lc['g'] . "/" . (int) $__lc['w'] . "/" . (int) $__lc['s'] . "/" . (int) $__lc['m'] . "/" . (int) $__lc['a'];
		$ret[] = "gtpoints:" . max(0, (int) ($acc->data['hellevator_points'] ?? 0));
		$ret[] = "gtsave:" . implode("/", $gtSave);
		// CLAIM YANITI da Poll ile AYNI dinamik veriyi göndermeli. Sabit 11/12 kalınca client "11 alınmış/12 kazanılmış
		// → 1 claimable" sanıp BUTONU AKTİF TUTUYORDU ve reward popup'ını dolduramıyordu.
		$__nIdx = (int) ($gtSave[6] ?? 0);
		$__nThr = getHellevatorChestThresholds();
		$__nT = (int) ($__nThr[$__nIdx] ?? 0);
		$__ag = 0; $__aw = 0; $__as = 0; $__am = 0; $__aa = 0; // sabit kaynak slotları [5]altın [6]odun [7]taş [8]metal [9]arcane
		if ($__nIdx % 3 === 0) { $__ag = (int) round($__nT * (float) ($GLOBALS['hellevatorChestGoldMult'] ?? 20) * 100); }
		elseif ($__nIdx % 3 === 1) { $__aw = (int) round($__nT * (float) ($GLOBALS['hellevatorChestResMult'] ?? 3)); $__as = $__aw; }
		else { $__am = max(1, (int) round($__nT / max(1.0, (float) ($GLOBALS['hellevatorChestBlacksmithDiv'] ?? 10)))); $__aa = $__am; }
		// gtdailyreward = KALAN claimable durumu (GoldChests/FortressChests/BlackSmithChests = kalan).
		// Claim sonrası 0/0/0 olması DOĞRU; ikonların anında sıfırlanması buna bağlı (oyunda doğrulandı).
		// Az önce alınanlar ayrı pakette: gtdailyrewardclaimed (aşağıda).
		$ret[] = "gtdailyreward:" . (int) ($gtSave[28] ?? 0) . "/" . (int) ($gtSave[29] ?? 0) . "/"
			. (int) $__remC[0] . "/" . (int) $__remC[1] . "/" . (int) $__remC[2] . "/"
			. (int) $__lc['g'] . "/" . (int) $__lc['w'] . "/" . (int) $__lc['s'] . "/" . (int) $__lc['m'] . "/" . (int) $__lc['a'];
		$ret[] = "gtdailyrewardnext:" . $__nIdx . "/" . ($__nIdx + 1) . "/1/0/0/"
			. $__ag . "/" . $__aw . "/" . $__as . "/" . $__am . "/" . $__aa . "/";
		// Popup "CONTENT" denemesi: gtreward ÜÇLÜ formatı (tip/alt/miktar). Tipler fight ödülünden teyitli:
		// 4=altın, 8=arcane, 9=metal, 0=hell token (bkz. hellvator(): "0/0/token/8/1/side/4/1/gold").
		$__rw = [];
		if ((int) $__lc['g'] > 0) { $__rw[] = "4/1/" . (int) $__lc['g']; }
		if ((int) $__lc['w'] > 0) { $__rw[] = "5/1/" . (int) $__lc['w']; }
		if ((int) $__lc['s'] > 0) { $__rw[] = "6/1/" . (int) $__lc['s']; }
		if ((int) $__lc['m'] > 0) { $__rw[] = "9/1/" . (int) $__lc['m']; }
		if ((int) $__lc['a'] > 0) { $__rw[] = "8/1/" . (int) $__lc['a']; }
		if (!empty($__rw)) { $ret[] = "gtreward:" . implode("/", $__rw); }
		// EKSİKTİ: claim yanıtında gtdailyrewardyesterday hiç gönderilmiyordu. Client bunu parse ediyor;
		// popup'ın "EARNED CHESTS" kutusu buradan besleniyor olabilir → az önce alınan sandık sayısı + içeriği.
		$ret[] = "gtdailyrewardyesterday:" . (int) ($gtSave[28] ?? 0) . "/" . (int) ($gtSave[29] ?? 0) . "/"
			. (int) ($__lc['c0'] ?? 0) . "/" . (int) ($__lc['c1'] ?? 0) . "/" . (int) ($__lc['c2'] ?? 0) . "/"
			. (int) $__lc['g'] . "/" . (int) $__lc['w'] . "/" . (int) $__lc['s'] . "/" . (int) $__lc['m'] . "/" . (int) $__lc['a'];
		$ret[] = "ownplayersave.playerSave:" . $acc->getPlayerSave();
		$ret[] = "Success:";
		break;
	case 'grouppetbattle':
		/* ★ 24 SAAT UYELIK KAPISI — bu da bir LONCA ETKINLIGI (D-196).
		   Kullanici bildirdi: yeni uyeyken Iblis Portali'na girilebiliyordu. */
		sf_guild_require_tenure($playerData);
		foreach (buildGuildHydraBattleResponse($db, $playerGuild, isset($args[0]) ? (int) $args[0] : 0) as $packet) {
			$ret[] = $packet;
		}
		break;
	case 'grouptournamentbattle':
		ensureHellevatorSchema($db);
		$now = (int) $GLOBALS["CURRTIME"];
		if (processHellevatorEventClosure($db, $now)) {
			$acc = new Account(null, null, false, false);
			$ret[] = 'Success:';
			$ret[] = 'ownplayersave.playerSave:' . $acc->getPlayerSave();
			$ret[] = "timestamp:" . $now;
			appendHellevatorStatePackets($db, $ret, $acc->data, $now);
			appendDotStatePackets($db, $ret, $acc->data, $now);
			appendHellevatorRankingPackets($db, $ret, $acc->data, []);
			break;
		}
		$acc = new Account(null, null, false, false);
		/* ★ GUNLUK 20 KAT GERI ALMA — `$lv` OKUNMADAN ONCE (2026-08-15).
		   `$lv` bu satirin hemen altinda okunuyor ve dovusun canavari, jetonu,
		   arka plani hep ondan turuyor. Delevel'i sonraya birakirsak oyuncu gunun
		   ilk dovusunu ESKI kattan yapar — bir kat bedavaya kaymis olur. */
		applyHellevatorDailyDelevel($db, $acc->data, $now);
		$lv = isset($acc->data["hellevator"]) ? (int) $acc->data["hellevator"] : 0;
		if ($lv < 0)
			$lv = 0;
		/* ★★ EN UST KAT BITTI — SONSUZ DONGU DUZELTMESI (2026-08-09).
		   ESKI HAL: en ust kat (varsayilan 500) kazanilinca
		       UPDATE ... hellevator = hellevator + 1     → 500
		   yaziliyordu, ama `ensureHellevatorSchema()` her istekte
		       UPDATE players SET hellevator = LEAST(maxLevels - 1, hellevator)
		   ile onu 499'a GERI KIRPIYORDU. Sonuc: oyuncu kat 500'u sonsuza dek
		   tekrar dovusuyor ve bitis ekranini hic gormuyor. Arkadasin
		   *"from floor 500 onwards you'll still see the monster displayed
		   instead of the correct one"* uyarisi tam olarak bu.
		   (Olculdu: ilerleme 499 → dovus → 500 → sema kirpmasi → 499.)

		   YENI HAL: `hellevator` artik maxLevels'a KADAR cikabiliyor; bu deger
		   "tum katlar bitti" demek (bkz. ensureHellevatorSchema kirpmasi).
		   O noktada yeni dovus SUNULMAZ — bunun yerine handler'in en basindaki
		   "olay kapali" dalinin AYNISI donuyor: yalniz durum paketleri.
		   ⚠️ Yeni bir hata anahtari UYDURULMADI bilerek; o dal zaten client'in
		      kabul ettigi, dovussuz gecerli bir yanit sekli. */
		$__hellMax = getHellevatorMaxLevels();
		if ($lv >= $__hellMax) {
			$ret[] = 'Success:';
			$ret[] = 'ownplayersave.playerSave:' . $acc->getPlayerSave();
			$ret[] = "timestamp:" . $now;
			appendHellevatorStatePackets($db, $ret, $acc->data, $now);
			appendDotStatePackets($db, $ret, $acc->data, $now);
			appendHellevatorRankingPackets($db, $ret, $acc->data, []);
			break;
		}
		$gtSaveBefore = buildAndStorePlayerHellevatorSave($db, $acc->data, $now);
		// AKTİF SNACK: [23]=id · [24]=rarity · [25]=KALAN KAT · [26]=YÜZDE. ([11..13] slot rarity'sidir!)
		// Oyun-içi tooltip kanıtı: [25]=2 → "lasts for 2 floors", [26]=18 → "+18%".
		$activeSnackId = max(0, (int) ($gtSaveBefore[23] ?? 0));
		$activeSnackFloors = max(0, (int) ($gtSaveBefore[25] ?? 0));
		$activeSnackPower = max(1, (int) ($gtSaveBefore[26] ?? 1));
		$hasActiveSnack = $activeSnackId > 0 && $activeSnackFloors > 0;
		$activeSnackRatio = $hasActiveSnack ? max(0.0, min(0.60, $activeSnackPower / 100.0)) : 0.0;
		$dailySnackDamageRatio = $hasActiveSnack
			? max(0.0, min(0.60, getHellevatorDailyBonusPower($now, $db) / 100.0))
			: 0.0;
		[$tickets, $ticketTime, $maxTickets] = syncHellevatorTickets($db, $acc->data, $now);
		$forceMushroomCost = shouldForceHellevatorMushroom($args);
		$ID = (int) $acc->data['ID'];
		if ($tickets > 0 && !$forceMushroomCost) {
			$newTickets = $tickets - 1;
			if ($tickets >= $maxTickets) {
				$ticketTime = $now;
			}
			$ticketUpdate = $db->prepare("UPDATE players SET hellevator_tickets = :tickets, hellevator_ticket_time = :ticket_time WHERE ID = :ID");
			$ticketUpdate->bindParam(':tickets', $newTickets, PDO::PARAM_INT);
			$ticketUpdate->bindParam(':ticket_time', $ticketTime, PDO::PARAM_INT);
			$ticketUpdate->bindParam(':ID', $ID, PDO::PARAM_INT);
			$ticketUpdate->execute();
			$acc->data['hellevator_tickets'] = $newTickets;
			$acc->data['hellevator_ticket_time'] = $ticketTime;
		} else {
			$mushrooms = max(0, (int) ($acc->data['mush'] ?? 0));
			if ($mushrooms <= 0) {
				exit('&Error:need more coins');
			}
			$ticketUpdate = $db->prepare("UPDATE players SET mush = mush - 1 WHERE ID = :ID");
			$ticketUpdate->bindParam(':ID', $ID, PDO::PARAM_INT);
			$ticketUpdate->execute();
			$acc->data['mush'] = $mushrooms - 1;
		}

		$hellevator = hellvator($lv, (int) ($acc->data['lvl'] ?? 1));
		if ($hasActiveSnack && $activeSnackId === 13) {
			$hellevator[3] = applyHellevatorLootBonus((string) $hellevator[3], $activeSnackRatio);
		}
		$tokenPreview = getHellevatorPointGain($lv);
		$dailyGoalPreview = max(1, (int) ($GLOBALS['hellevatorDailyCampaignGoal'] ?? 6000));
		$todayPreview = (int) date('Ymd', $now);
		$pointsDayPreview = (int) ($acc->data['hellevator_points_day'] ?? 0);
		$pointsTodayPreview = ($pointsDayPreview === $todayPreview) ? max(0, (int) ($acc->data['hellevator_points_today'] ?? 0)) : 0;
		$ret[] = "gtmonster:" . $hellevator[0] . "/" . $hellevator[1] . "/" . $hellevator[2];
		$ret[] = "gtreward:" . $hellevator[3];
		$ret[] = "gtmonsterreward:" . $hellevator[3];
		// ★ 2026-07-26 (PandoraSF logu): `gtbonus` İKİ değer taşıyor —
	//   {BonusEffectType}/{BonusEffectPower}. Logda `gtbonus:14/18` ve `gtbonus:14/12`.
	//   Tip 14 = `gt_snack_14` ("+%1% more weapon damage"), güç = günlük artan yüzde
	//   (dil dosyası `gt_daily_bonus_effect`). ÖNCE buraya jeton önizlemesi yazılıyordu — yanlıştı.
	$ret[] = "gtbonus:" . getHellevatorDailyBonus($now, $db);
		$ret[] = "gt_bonus:" . $tokenPreview;
		$ret[] = "gtdailypoints:" . $pointsTodayPreview;
		$ret[] = "gtdailyreward:11/12/0/0/0/0/0/0/240/360"; // ödül TANIMI (goal değil), açılış/claim handler ile aynı
		// gtdailyrewardclaimed KALDIRILDI (fight preview) — PandoraSF hiçbir yanıtta bu key'i göndermiyor; Poll ile tutarlı olması için burada da yok.
		$monster = Monster::getHellevatorMonster($lv, (int) ($acc->data['lvl'] ?? 1));
		// ── SNACK ETKİLERİ (dil dosyası gt_snack_01..14 + client enum GuildTournamentSnackType) ──
		// Etki gücü = gtsave[25] (açıklamalardaki %1). Oyuncunun statlarını dövüş simülasyonunda
		// değiştirmek yerine DENK ETKİ canavara uygulanıyor (aynı sonuç, tek dokunuş noktası):
		//   saldırı grubu → canavar HP'si düşer · savunma grubu → canavar hasarı düşer
		if ($hasActiveSnack) {
			$p = $activeSnackRatio; // güvenlik tavanı %60
			// Etki artık OYUNCUYA uygulanıyor (önce canavar zayıflatılıyordu: sonuç aynıydı ama
			// fight header'da görünmüyordu — kullanıcı "can veriyordu, canım artmadı" dedi).
			// getFightHeader() maxHp/hp + baseStats[str,dex,int,wit,luck] okuduğu için burası ekrana yansır.
			$boostMain = 0.0; $boostHp = 0.0; $boostLuck = 0.0; $monsterDmgCut = 0.0;
			$weaponDamageBoost = 0.0; $critDamageBoost = 0.0;
			switch ($activeSnackId) {
				case 1: case 2: case 3:  $weaponDamageBoost = $p; break; // elemental hasar
				case 4: case 5: case 6:  $monsterDmgCut = $p; break;    // çift direnç (header'da karşılığı yok)
				case 7:  $boostMain = $p; $weaponDamageBoost = $p; break; // ana stat
				case 8:  $boostHp = $p; break;                          // dayanıklılık → CAN
				case 9:  $boostLuck = $p; break;                        // şans
				case 10: $critDamageBoost = $p; break;                  // kritik hasar bonusu
				case 11: $monsterDmgCut = $p; break;                    // max hasar azaltma
				case 12: $boostMain = $p; $boostHp = $p; $weaponDamageBoost = $p; break; // iki stat
				case 13: break;                                         // ganimet, ödül dizisine yukarıda uygulanır
				case 14: $weaponDamageBoost = $p; break;                // silah hasarı
			}
			// baseStats PROTECTED — doğrudan yazılamaz; Entity::applyTemporaryStatMultiplier üzerinden.
			$__mainStat = Entity::getMainStatNameForClass((int) ($acc->class ?? ($acc->data['class'] ?? 1)));
			if ($boostMain > 0) {
				$acc->applyTemporaryStatMultiplier($__mainStat, 1 + $boostMain);
			}
			if ($boostLuck > 0) {
				$acc->applyTemporaryStatMultiplier('luck', 1 + $boostLuck);
				$acc->applyTemporaryCritChanceMultiplier(1 + $boostLuck);
			}
			if ($boostHp > 0) {
				$acc->maxHp = max(1, (int) round($acc->maxHp * (1 + $boostHp)));
				$acc->hp = $acc->maxHp;
			}
			if ($monsterDmgCut > 0) {
				$monster->dmg_min = max(1, (int) round($monster->dmg_min * (1 - $monsterDmgCut)));
				$monster->dmg_max = max($monster->dmg_min + 1, (int) round($monster->dmg_max * (1 - $monsterDmgCut)));
			}
			// The daily event bonus is added to the active treat's own weapon effect.
			// No active treat means no daily combat bonus, matching the client text.
			$totalWeaponDamageBoost = $weaponDamageBoost + $dailySnackDamageRatio;
			if ($totalWeaponDamageBoost > 0) {
				$acc->applyTemporaryDamageMultiplier(1 + $totalWeaponDamageBoost);
			}
			if ($critDamageBoost > 0) {
				$acc->temporaryCritDamageBonus = $critDamageBoost;
			}
			// NOT: gt_active_snack paketi client'ın parse listesinde YOK (GroupTournamentResponseHandler
			// üyeleriyle doğrulandı) — aktif snack gtsave[23..26]'dan okunuyor, ayrı paket gereksiz.
		}

		// ── SAVAŞ ARKA PLANI ───────────────────────────────────────────────────────────────────
		// fightheader.fighters formatı: {dövüşTipi}/0/0/{ARKA PLAN}/{5. ALAN}/…
		//
		// ★★ GERÇEK SUNUCU KANITI (.claude/Hellevator Logs/hellevatshitlogagain.txt, PandoraSF):
		//      fightheader.fighters:18/0/0/6/0/24090/sgi/40/…
		//    Aynı loglardaki `gtsave` bu iki dövüşün KAT 1 ve KAT 2 olduğunu gösteriyor.
		//    ⇒ 4. alan = arka plan (kat 1-2'de 6 → formülümüzle birebir uyuyor)
		//    ⇒ **5. alan = 0**
		//
		// ⚠️ BURASI BUGUN KAYNAĞIYDI: 5. alan kodda `{?}` diye "bilinmiyor" işaretliydi ve
		//    TAHMİNEN 1 yazılıyordu. Client 1 gelince arka plan alanını yok sayıp sahneyi
		//    sabit tutuyordu → "51. kattan sonra background değişmiyor" (kullanıcı bildirdi).
		//    Artık referans sunucuyla BİREBİR aynı: 0. Tahmin yok, log kanıtı var.
		//
		// 6 arka plan asset'i: assets/.../WebGL/locations/gtbackground1..6
		// Client bölgeleri: Lust · Anger · Treason · Fraud · Gluttony · Greed
		// Bölge hesabı getHellevatorBackground()'da (50 katlık döngüsel bölgeler).
		$__hellBg = getHellevatorBackground($lv);
		/* ★ Paketler DEGISKENE de aliniyor: dovus gecmisine (tip 18) AYNEN bunlar
		   yaziliyor. Gecmisten acilan dovus canlisiyla birebir ayni ekrani cizsin
		   diye yeniden URETILMIYOR — kale kaydinin (D-199) kurali. */
		$__hellHeaderPkt = "fightheader.fighters:18/0/0/" . $__hellBg . "/0/" . $acc->getFightHeader() . $monster->getFightHeader();
		$ret[] = $__hellHeaderPkt;

		$simulation = new Simulation($acc, $monster);
		$simulation->simulate();
		$gtBattleReward = array_fill(0, 21, 0);
		$__hellFightPkt = "fight.r:" . $simulation->fightLog;
		$__hellWinnerPkt = "winnerid:" . $simulation->winnerID;
		$ret[] = $__hellFightPkt;
		$ret[] = $__hellWinnerPkt;
		$today = (int) date('Ymd', $now);
		$storedDay = (int) ($acc->data['hellevator_points_day'] ?? 0);
		$currentTodayPoints = ($storedDay === $today) ? (int) ($acc->data['hellevator_points_today'] ?? 0) : 0;

		if ($simulation->winnerID == $acc->data['ID']) {
			$gtBattleReward[0] = 1;
			$gtBattleReward[1] = 1;
			$rewardTriples = parseHellevatorRewardTriples($hellevator[3]);
			$pointGainReward = 0;
			$goldReward = 0;
			$metalReward = 0;
			$arcaneReward = 0;
			$woodReward = 0;
			$stoneReward = 0;
			$ticketReward = 0;
			$mushReward = 0;
			$luckyReward = 0;
			$soulReward = 0;
			$foodReward = [];
			foreach ($rewardTriples as $triple) {
				// ⚠️ 2026-07-28: burada `=== 0` yaziyordu — jeton tipi 2026-07-26'da
				//    0 (Void) → 1 (RankingPoints) olarak duzeltilince BU TARAF
				//    GUNCELLENMEMISTI. Sonuc: `$pointGainReward` daima 0 kaliyor,
				//    kod asagidaki `getHellevatorPointGain()` yedegine dusuyordu.
				//    Deger tesadufen ayni ciktigi icin belirti vermedi (sessiz olu kod),
				//    ama odul paketi ile verilen jeton ARTIK ayni kaynaktan gelmiyordu.
				//    Tip 0 da kabul ediliyor: eski `gtsave`/odul dizeleri bozulmasin.
				if ($triple[0] === 1 || $triple[0] === 0) {
					$pointGainReward += $triple[2];
				} elseif ($triple[0] === 4) {
					$goldReward += $triple[2];
				} elseif ($triple[0] === 9) {
					$metalReward += $triple[2];
				} elseif ($triple[0] === 8) {
					$arcaneReward += $triple[2];
				}
				/* ★★ 2026-08-09 — EKSIK TIPLER. Bu blok yalniz jeton/altin/arcane/metal
				   tanıyordu; odul paketinde GOSTERILEN ama hicbir zaman VERILMEYEN
				   tipler vardi. Oyuncunun "Hellevator odun ve tas odulleri bozuk"
				   bildiriminin ikinci yarisi buydu: kat tablosunda odun/tas var,
				   ekranda gorunuyor, kasaya hic gecmiyordu.
				   Odun = 6 · Tas = 7 (kat tablosundan turetildi: 33 katta HER ZAMAN
				   birlikte ve 3:1 oraninda — kat 1 → 45/15, kat 7 → 90/30). */
				elseif ($triple[0] === 6) {
					$woodReward += $triple[2];
				} elseif ($triple[0] === 7) {
					$stoneReward += $triple[2];
				} elseif ($triple[0] === 2) {
					$ticketReward += $triple[2];
				} elseif ($triple[0] === 3) {
					$mushReward += $triple[2];
				} elseif ($triple[0] === 5) {
					$luckyReward += $triple[2];
				} elseif ($triple[0] === 10) {
					$soulReward += $triple[2];
				} elseif ($triple[0] >= 11 && $triple[0] <= 15) {
					/* 11..15 = pet yemi renkleri (siyah/turuncu/yesil/kirmizi/mavi).
					   Kolon adi SABIT LISTEDEN seciliyor — disaridan gelen hicbir
					   deger SQL'e giremez. */
					$__foodCols = [11 => 'food_black', 12 => 'food_orange', 13 => 'food_green',
						14 => 'food_red', 15 => 'food_blue'];
					$foodReward[$__foodCols[$triple[0]]] =
						($foodReward[$__foodCols[$triple[0]]] ?? 0) + $triple[2];
				}
			}
			$pointGain = max(0, $pointGainReward);
			if ($pointGain <= 0) {
				$pointGain = getHellevatorPointGain($lv);
			}
			$newTodayPoints = $currentTodayPoints + $pointGain;
			$setParts = [];
			if ($goldReward > 0) {
				$setParts[] = "silver = silver + :reward_silver";
			}
			if ($mushReward > 0) {
				$setParts[] = "mush = mush + :reward_mush";
			}
			if ($luckyReward > 0) {
				$setParts[] = "luckycoin = luckycoin + :reward_lucky";
			}
			if ($ticketReward > 0) {
				/* Bilet havuzu `$hellevatorMaxTickets` ile sinirli; fazlasi bir sonraki
				   istekte zaten kirpiliyor. Burada da tavani asmayalim. */
				$setParts[] = "hellevator_tickets = LEAST(:reward_tickets_max, hellevator_tickets + :reward_tickets)";
			}
			/* Pet yemleri (tip 11..15). Kolon adlari YUKARIDAKI SABIT LISTEDEN geldi,
			   miktar yer tutucuyla baglaniyor — disaridan gelen veri SQL'e giremez. */
			$__foodBind = [];
			foreach ($foodReward as $__col => $__amt) {
				if ((int) $__amt <= 0) continue;
				$__ph = ':reward_' . $__col;
				$setParts[] = "{$__col} = {$__col} + {$__ph}";
				$__foodBind[$__ph] = (int) $__amt;
			}
			$newBlacksmith = null;
			if ($metalReward > 0 || $arcaneReward > 0) {
				$newBlacksmith = applyHellevatorBlacksmithReward((string) ($acc->data['blacksmith'] ?? '0/0/0/0'), $metalReward, $arcaneReward);
				$setParts[] = "blacksmith = :reward_blacksmith";
			}
			/* RUH (tip 10) — ayri tabloda ve yalniz yeralti ACIKSA verilebilir.
			   Yeralti yoksa odul hicbir yerde gorunmez, o yuzden atlanir. */
			if ($soulReward > 0) {
				$__uwOwner = (int) $db->query("SELECT COUNT(*) FROM underworld WHERE owner = " . (int) $acc->data['ID'])->fetchColumn();
				if ($__uwOwner > 0) {
					$db->prepare("UPDATE underworld SET soul = soul + :soul WHERE owner = :pid")
						->execute([':soul' => (int) $soulReward, ':pid' => (int) $acc->data['ID']]);
				}
			}
			/* ★ CARK KALE DISI bir kaynak ⇒ odun/tas once GIZLI DEPOYA (D-197).
			   `addOutsideResources` kapasiteye kadar gizli depoya yazar, tasani
			   ana depoya akitir; ana depo tavanini asmaz ve tavan ustundeki
			   mevcut degeri HIC AZALTMAZ (D-168 veri kaybinin korumasi
			   yardimcinin icinde, goreli yazim + SQL ici kirpma olarak duruyor). */
			if ($woodReward > 0 || $stoneReward > 0) {
				Fortress::addOutsideResources($db, (int) $acc->data['ID'],
					(int) $woodReward, (int) $stoneReward);
			}
			$setSql = (count($setParts) > 0) ? (", " . join(", ", $setParts)) : "";

			$update = $db->prepare("UPDATE players SET hellevator = hellevator + 1" . $setSql . ", hellevator_points = hellevator_points + :point_gain, hellevator_points_today = :today_points, hellevator_points_day = :points_day, hellevator_best = GREATEST(hellevator_best, hellevator + 1), hellevator_last_fight = :last_fight WHERE ID=:ID");
			$ID = $acc->data['ID'];
			$update->bindParam(':point_gain', $pointGain, PDO::PARAM_INT);
			$update->bindParam(':today_points', $newTodayPoints, PDO::PARAM_INT);
			$update->bindParam(':points_day', $today, PDO::PARAM_INT);
			$update->bindParam(':last_fight', $now, PDO::PARAM_INT);
			if ($goldReward > 0) {
				$update->bindParam(':reward_silver', $goldReward, PDO::PARAM_INT);
			}
			if ($mushReward > 0) {
				$update->bindValue(':reward_mush', (int) $mushReward, PDO::PARAM_INT);
			}
			if ($luckyReward > 0) {
				$update->bindValue(':reward_lucky', (int) $luckyReward, PDO::PARAM_INT);
			}
			if ($ticketReward > 0) {
				[$__maxTk] = getHellevatorTicketConfig();
				$update->bindValue(':reward_tickets', (int) $ticketReward, PDO::PARAM_INT);
				$update->bindValue(':reward_tickets_max', max(1, (int) $__maxTk), PDO::PARAM_INT);
			}
			foreach ($__foodBind as $__ph => $__amt) {
				$update->bindValue($__ph, (int) $__amt, PDO::PARAM_INT);
			}
			if ($newBlacksmith !== null) {
				$update->bindParam(':reward_blacksmith', $newBlacksmith, PDO::PARAM_STR);
			}
			$update->bindParam(':ID', $ID);
			$update->execute();
			$gtBattleReward[2] = max(0, $goldReward);
			$gtBattleReward[6] = $pointGain;
			$ret[] = "gt_point_gain:" . $pointGain;
			$ret[] = "gt_points_gained:" . $pointGain;
			$ret[] = "gt_points:" . (max(0, (int) $acc->data['hellevator_points']) + $pointGain);
		} else {
			// Keep daily point bucket in sync even on losses.
			$update = $db->prepare("UPDATE players SET hellevator_points_today = :today_points, hellevator_points_day = :points_day, hellevator_last_fight = :last_fight WHERE ID=:ID");
			$ID = $acc->data['ID'];
			$update->bindParam(':today_points', $currentTodayPoints, PDO::PARAM_INT);
			$update->bindParam(':points_day', $today, PDO::PARAM_INT);
			$update->bindParam(':last_fight', $now, PDO::PARAM_INT);
			$update->bindParam(':ID', $ID);
			$update->execute();
		}
		/* ★ "%1. kata cekildin" bildirimi KAPANIR (2026-08-15).
		   Kaybedilen dovuste de kapanir: bildirim "bugun geri alindin" demek,
		   "bugun kazandin" demek degil. Bilet zaten harcandi. */
		clearHellevatorDelevelNotice($db, $acc->data);

		$__hellRewardPkt = join("/", $gtBattleReward) . "/";
		$ret[] = "fightresult.battlereward:" . $__hellRewardPkt;

		/* ─── DOVUS GECMISINE YAZ — istemci tipi 18 (Hellevator) ────────────────
		   Kale savasiyla (D-199) ayni desen; ayrintili gerekce `sf/misc.php`.
		   ⚠️ Canavar ID'si `Monster` icinde NEGATIFE cevriliyor ($id > 0 ise
		      `$this->ID *= -1`), dil paketi anahtari ise pozitif: `abs()`.
		   ⚠️ EN SONA birakildi: yukaridaki UPDATE'ler islendi, buradaki bir hata
		      dovusu geri almaz — yardimci zaten istisnalari yutuyor. */
		if (function_exists('sf_hell_store_fightlog')) {
			sf_hell_store_fightlog($db, [
				'player'  => (int) $acc->data['ID'],
				'floor'   => $lv + 1,
				'monster' => abs((int) $monster->ID),
				'won'     => ($simulation->winnerID == $acc->data['ID']) ? 1 : 0,
				'log'     => $__hellHeaderPkt . '&' . $__hellFightPkt . '&' . $__hellWinnerPkt,
				'reward'  => $__hellRewardPkt,
				'time'    => $now,
			]);
		}

		if ($activeSnackId > 0 && $activeSnackFloors > 0) {
			// Her dövüşte 1 KAT tükenir ([25]); bitince aktif snack dörtlüsü ([23..26]) temizlenir.
			$remainingFloors = max(0, $activeSnackFloors - 1);
			$gtSaveBefore[23] = ($remainingFloors > 0) ? $activeSnackId : 0;
			$gtSaveBefore[24] = 0;
			$gtSaveBefore[25] = $remainingFloors;
			$gtSaveBefore[26] = ($remainingFloors > 0) ? $activeSnackPower : 0;
			persistHellevatorSave($db, (int) $acc->data['ID'], $gtSaveBefore);
		}

		// Always return a successful state snapshot so the client can progress
		// regardless of win/loss without hanging in the Hellevator flow.
		$acc = new Account(null, null, false, false);
		$ret[] = 'Success:';
		$ret[] = 'ownplayersave.playerSave:' . $acc->getPlayerSave();
		/* ★ Dovus gecmisi listesi TAZELENIYOR. `combatloglist.s` yalniz giris,
		   arena, kale, lonca ve yeralti yanitlarinda gonderiliyordu; Hellevator
		   kaydi yazilsa bile oyuncu bir sonraki GIRISE kadar goremezdi.
		   `fortressattack` da tam bu sebeple listeyi kendi yanitinda yolluyor. */
		$ret[] = "combatloglist.s:" . $acc->getCombatLog();
		$uw = new Underworld($acc->data['ID']);
		$blacksmith = isset($acc->data['blacksmith']) ? $acc->data['blacksmith'] : "0/0/0/0";
		[$blacksmithMetal, $blacksmithArcane] = getBlacksmithResourcePair((string) $blacksmith);
		$ret[] = "resources:" . $acc->data["ID"] . "/" . $acc->data["mush"] . "/" . $acc->data["silver"] . "/" . (int) ($acc->data["luckycoin"] ?? 0) . "/" . (int) ($acc->data['hourglass'] ?? 0) . "/" . $acc->data['wood'] . "/" . (int) ($acc->data["safe_wood"] ?? 0) . "/" . $acc->data['stone'] . "/" . (int) ($acc->data["safe_stone"] ?? 0) . "/" . $blacksmithMetal . "/" . $blacksmithArcane . "/" . (int) ($uw->data['soul'] ?? 0) . "/" . $acc->data['food_black'] . "/" . $acc->data['food_orange'] . "/" . $acc->data['food_green'] . "/" . $acc->data['food_red'] . "/" . $acc->data['food_blue'] . "";
		$ret[] = "timestamp:" . $now;
		// ★ AZ ÖNCEKİ dövüşün ödülü geçiliyor (arkadaşın portu): fonksiyon içeride SIRADAKİ
		//   canavarı üretiyor; parametre verilmezse `gtreward` bir sonraki dövüşün ödülünü
		//   gösteriyordu. `$hellevator` bu handler'da 6380'de atanıyor → burada erişilebilir.
		$__lastFightReward = isset($hellevator[3]) ? (string) $hellevator[3] : null;
		appendHellevatorStatePackets($db, $ret, $acc->data, $now, $__lastFightReward);
		appendDotStatePackets($db, $ret, $acc->data, $now);
		appendHellevatorRankingPackets($db, $ret, $acc->data, []);

		//$ret[]= "fightheader.fighters:18/0/0/5/1/3/UserDemo/218/2005241/2005241/2404/2476/5936/4317/2627/6/102/101/1/102/4/5/3/1/0/6/1/2/185991169/328690/983/1285/4/3/2/998/0/0/33982684/9633792/0/0/0/0/0/0/0/0/0/0/0/0/0/0/82/146000/146000/770/770/1540/1540/770/-1/0/0/0/0/0/0/0/0/0/0/0/2/1/1002/0/0/0/0/42/0/0/25/0/0/2/5/0/0/0/0/0/0/0/0/0/0";
		//$ret[]= "fight.r:3,1";
		//$ret[]= "winnerid:3";
		break;
	case 'guildtournamentchestopen':
	case 'grouptournamentchestopen':
	case 'guildtournamentchest':
	case 'grouptournamentchest':
	case 'guildtournamentrewardclaim':
	case 'grouptournamentrewardclaim':
		ensureHellevatorSchema($db);
		$now = (int) $GLOBALS["CURRTIME"];
		$acc = new Account(null, null, false, false);
		if (processHellevatorEventClosure($db, $now)) {
			// ── EVENT KAPALI ──────────────────────────────────────────────────────────────
			// Kullanıcı kararı 2026-07-21 ("a seçeneği"): sandıklar event boyunca kasılır,
			// kapanıştan sonra sıralama ödülüyle BİRLİKTE hepsi tek seferde alınır.
			//
			// ⚠️ ÖNCEKİ HÂLİ BUGLUYDU: burada YALNIZ sıralama ödülü çağrılıyordu.
			//    tryClaimHellevatorFinalReward() `$ret` almıyor ve TEK BİR PAKET bile
			//    göndermiyor → oyuncu "rewards boş ekran" görüyordu. Üstelik sandık claim'i
			//    bu daldan hiç erişilemediği için biriken sandıklar da kayboluyordu.
			tryClaimHellevatorFinalReward($db, $acc->data, $now);
			$acc = new Account(null, null, false, false);   // ödül sonrası taze veri
			$acc->data = payoutHellevatorPendingChests($db, $acc->data, $now, $ret);
			// Ödenecek bir şey çıkmasa bile ekranın boş açılmaması için başarı paketi ŞART.
			$ret[] = "chest.r:Success:";
		} else {
			// event AÇIK → normal Hell Token SANDIK claim'i (Gold/Fortress/Blacksmith)
			$acc->data = applyHellevatorChestClaim($db, $acc->data, $now, $ret);
		}

		$acc = new Account(null, null, false, false);
		$ret[] = 'ownplayersave.playerSave:' . $acc->getPlayerSave();
		appendHellevatorStatePackets($db, $ret, $acc->data, $now);
		appendDotStatePackets($db, $ret, $acc->data, $now);
		appendHellevatorRankingPackets($db, $ret, $acc->data, []);
		$ret[] = "timestamp:" . $now;
		$ret[] = 'Success:';
		break;
	case 'playerarenaenemy':
		//act used to get new enemies for arena
		$acc = new Account(null, null, false, false);
		// Yeni rakip gerekiyor mu? (a) hiç yok (arena_nme1==0) YA DA (b) mevcut rakiplerden
		// biri artık DB'de yok (silinmiş bot/hesap) → dangling-ref koruması: aksi halde
		// client ölü ID'ye playerlookat yapıp "CHARACTER NOT FOUND" alır.
		$needNewEnemies = ($acc->data['arena_nme1'] == 0);
		if (!$needNewEnemies) {
			$n1 = (int) $acc->data['arena_nme1'];
			$n2 = (int) $acc->data['arena_nme2'];
			$n3 = (int) $acc->data['arena_nme3'];
			$existing = (int) $db->query("SELECT COUNT(*) FROM players WHERE ID IN ($n1, $n2, $n3)")->fetchColumn();
			if ($existing < 3)
				$needNewEnemies = true;
		}

		//set new enemies for arena if time is up or have no enemies
		if ($needNewEnemies) {
			// Faz 6 — Arena rakip-doldurma (sfgameold portu): uygun seviyedeki gerçek
			// rakipleri seç; yetmiyorsa uygun seviye/güçte GEÇİCİ botlarla doldur
			// (küçük/taze sunucuda veya geniş seviye dağılımında "no player data"yı çözer).
			$myId    = (int) $acc->data['ID'];
			$myLvl   = (int) $acc->data['lvl'];
			$myHonor = (int) $acc->data['honor'];

			// Terk edilmiş oturumların eski botlarını global temizle (TTL) + bu oyuncununkileri
			Account::sweepStaleArenaBots();
			Account::cleanupArenaBots($myId);

			// Seviye bandındaki gerçek oyuncular (bot değil, honor>=0), honor yakınlığına göre
			$band = max(15, (int) ceil($myLvl * 0.25));
			$lo   = $myLvl - $band;
			$hi   = $myLvl + $band;
			$pool = $db->query("SELECT ID FROM players
				WHERE ID <> $myId AND honor >= 0 AND arena_bot_owner IS NULL
				  AND lvl BETWEEN $lo AND $hi
				ORDER BY ABS(honor - $myHonor) ASC, ID DESC
				LIMIT 20")->fetchAll(PDO::FETCH_COLUMN);

			shuffle($pool);
			$enemies = array_slice($pool, 0, 3);

			// Yeterli uygun rakip yoksa botlarla doldur. Bot, oyuncunun EFEKTİF savaş
			// profilinden geri-çözülür → sınıftan bağımsız "neredeyse eşit" dövüş.
			// 3 bota FARKLI sınıflar dağıt (görsel çeşitlilik).
			$myProfile = $acc->getTotalStats(); // ['str','dex','int','wit','luck']
			if (isset($acc->maxHp)   && $acc->maxHp   > 0) $myProfile['maxHp']  = $acc->maxHp;
			if (isset($acc->dmg_min) && $acc->dmg_min > 0) $myProfile['dmgMin'] = $acc->dmg_min;
			if (isset($acc->dmg_max) && $acc->dmg_max > 0) $myProfile['dmgMax'] = $acc->dmg_max;
			$classPool = [1, 2, 3, 4, 5, 6, 7, 8, 9];
			shuffle($classPool);
			$ci = 0; $guard = 0;
			while (count($enemies) < 3 && $guard++ < 5) {
				$forceClass = $classPool[$ci++ % count($classPool)];
				$botId = Account::createArenaBot($myId, $acc->data, $myProfile, $forceClass);
				if ($botId) $enemies[] = $botId;
			}

			// Son çare (bot da üretilemezse): bandı yok say, herhangi gerçek oyuncuyla doldur
			if (count($enemies) < 3) {
				$fallback = $db->query("SELECT ID FROM players WHERE ID <> $myId AND honor >= 0 AND arena_bot_owner IS NULL ORDER BY ID DESC LIMIT 20")->fetchAll(PDO::FETCH_COLUMN);
				shuffle($fallback);
				foreach ($fallback as $fid) {
					if (count($enemies) >= 3) break;
					if (!in_array($fid, $enemies)) $enemies[] = $fid;
				}
			}

			if (count($enemies) < 3)
				exit('&Error:no player data'); // gerçekten hiç veri/bot üretilemedi (olmamalı)

			$acc->data['arena_nme1'] = (int) $enemies[0];
			$acc->data['arena_nme2'] = (int) $enemies[1];
			$acc->data['arena_nme3'] = (int) $enemies[2];

			$db->exec("UPDATE players SET arena_nme1 = " . (int) $enemies[0] . ", arena_nme2 = " . (int) $enemies[1] . ", arena_nme3 = " . (int) $enemies[2] . " WHERE ID = $myId");
		}
		$ret[] = 'Success:';
		$ret[] = 'ownplayersave.playerSave:' . $acc->getPlayerSave();
		break;
	case 'idleprestige':
		// Arena Manager: Reset buildings and Award Runes
		$acc = new Account(null, null, false, false);


		// SELF-HEALING: Sync temp with dollar if needed before prestige
		$current_dollar = (float) $acc->data['arena_dollar'];
		$current_temp = (float) $acc->data['arena_rune_temp'];
		if ($current_temp < $current_dollar) {
			$current_temp = $current_dollar;
		}

		// Award temporary runes to main wallet (based on accumulated money) and reset temp
		$runes_to_give = floor($current_temp / 10000);
		$currentRuneRaw = sf_normalize_unsigned_int_string($acc->data['arena_rune'] ?? 0);
		$addRuneRaw = sf_normalize_unsigned_int_string($runes_to_give);
		$newRuneRaw = sf_add_big_int_strings($currentRuneRaw, $addRuneRaw);
		$stmt = $db->prepare("UPDATE players SET arena_rune = ?, arena_rune_temp = 0 WHERE ID = ?");
		$stmt->execute([$newRuneRaw, (int) $acc->data["ID"]]);
		$acc->data['arena_rune'] = $newRuneRaw;

		// Reset buildings: only building 1 remains at level 1, rest locked (0)
		for ($i = 1; $i < 11; $i++) {
			$new_lv = ($i == 1) ? 1 : 0;
			$stmt = $db->prepare("UPDATE players SET arena_manager_" . $i . " = :lv WHERE ID = :id");
			$stmt->execute([':lv' => $new_lv, ':id' => (int) $acc->data["ID"]]);
			// Also reset timers
			$stmt = $db->prepare("UPDATE players SET arena_manager_" . $i . "_start = 0, arena_manager_" . $i . "_end = 0 WHERE ID = :id");
			$stmt->execute([':id' => (int) $acc->data["ID"]]);
		}

		// Reset Arena Dollars to 0
		$stmt = $db->prepare("UPDATE players SET arena_dollar = 0 WHERE ID = :id");
		$stmt->execute([':id' => (int) $acc->data["ID"]]);

		// Refresh account data and generate full idlesave string (synchronize with account.php logic)
		$acc = new Account(null, null, false, false);
		$ret[] = "&idle.idlesave:" . $acc->getIdleSave();
		$ret[] = sf_resources_packet($acc);   // ust bardaki sayilar aninda guncellensin
		break;
	case 'idleincrease':
	case 'idlemax':
		// Arena Manager: Unlock, upgrade or MAX-upgrade buildings
		$acc = new Account(null, null, false, false);

		$type = isset($args[0]) ? (int) $args[0] : 0; // Building ID (1-10)
		$command = $_GET['q']; // 'idleincrease' or 'idlemax'


		if ($type < 1 || $type > 10) {
			exit("&Error:Invalid building ID");
		}

		// If explicit quantity is -1, treat as idlemax command
		if (isset($args[1]) && (int) $args[1] == -1) {
			$command = 'idlemax';
		}

		global $arena, $arena_multiply, $sacrifice_multiply;
		$current_lv = (int) $acc->data['arena_manager_' . $type];
		$current_dollar = (float) $acc->data['arena_dollar'];
		$current_runes = sf_get_arena_rune_for_math($acc->data['arena_rune'] ?? 0);

		$sacrifice_bonus = round(($current_runes / 100) * 5);
		if ($sacrifice_bonus < 1)
			$sacrifice_bonus = 1;

		// SELF-HEALING: If accumulated money (temp) is less than current money, sync it up.
		$current_temp_val = (float) $acc->data['arena_rune_temp'];
		if ($current_temp_val < $current_dollar) {
			$stmt = $db->prepare("UPDATE players SET arena_rune_temp = :temp WHERE ID = :id");
			$stmt->execute([':temp' => $current_dollar, ':id' => (int) $acc->data["ID"]]);
			$acc->data['arena_rune_temp'] = $current_dollar; // Update local data
		}

		// Determine quantity and cost using ArenaHelper
		if ($command == 'idlemax') {
			$quantity = ArenaHelper::getMaxBuy($arena[$type][0], $current_lv, $current_dollar);
			if ($quantity < 1) {
				// Try to calc cost for 1 level to give proper error if money is really low
				$cost1 = ArenaHelper::getTotalCost($arena[$type][0], $current_lv, 1);
				if ($current_dollar < $cost1) {
					exit("&Error:Not enough Arena Dollar");
				}
				$quantity = 0; // Should be handled by cost check, but just in case
			}
			$total_cost = ArenaHelper::getTotalCost($arena[$type][0], $current_lv, $quantity);

		} else {
			$quantity_req = isset($args[1]) ? (int) $args[1] : 1;
			if ($quantity_req <= 0)
				$quantity = 1; // Fallback
			else
				$quantity = $quantity_req;

			$total_cost = ArenaHelper::getTotalCost($arena[$type][0], $current_lv, $quantity);
		}

		if ($current_dollar < $total_cost) {
			exit("&Error:Not enough Arena Dollar");
		}

		// Execute purchase
		$new_lv = ($current_lv == 0) ? ($quantity) : ($current_lv + $quantity);
		$new_dollar = $current_dollar - $total_cost;

		$stmt = $db->prepare("UPDATE players SET arena_manager_" . $type . " = :lv, arena_dollar = :dollar WHERE ID = :id");
		$stmt->execute([':lv' => $new_lv, ':dollar' => $new_dollar, ':id' => (int) $acc->data["ID"]]);

		// Refresh state for return string
		$acc = new Account(null, null, false, false);
		$ret[] = "&idle.idlesave:" . $acc->getIdleSave();
		$ret[] = sf_resources_packet($acc);   // ust bardaki sayilar aninda guncellensin
		break;


	case 'idlemoneyboost':
		$acc = new Account(null, null, false, false);
		$type = isset($args[0]) ? (int) $args[0] : 0; // 1-10
		$level = isset($args[1]) ? (int) $args[1] : 1; // 1=Gold, 2=Platinum

		if ($type < 1 || $type > 10)
			exit();

		$curr_time = $GLOBALS['CURRTIME'] ?? time();
		$today = (int) date('Ymd', $curr_time);
		$last_purchase = isset($acc->data['arena_merchant_last_purchase']) ? (int) $acc->data['arena_merchant_last_purchase'] : 0;
		if ($last_purchase == $today)
			exit("&Error:Already purchased today");

		$boost_money = isset($acc->data['arena_boost_money']) ? explode(',', $acc->data['arena_boost_money']) : array_fill(0, 10, 0);
		if ($level <= (int) $boost_money[$type - 1])
			exit("&Error:Already owned");

		$cost = ($level == 1) ? 500 : 1000;
		if ($acc->data['mush'] < $cost)
			exit("&Error:Need more mushrooms");

		$boost_money[$type - 1] = $level;
		$boost_money_str = implode(',', $boost_money);

		$stmt = $db->prepare("UPDATE players SET mush = CAST(mush AS SIGNED) - :cost, arena_boost_money = :boost, arena_merchant_items = '0:0,0:0,0:0', arena_merchant_last_purchase = :today WHERE ID = :id");
		$stmt->execute([':cost' => $cost, ':boost' => $boost_money_str, ':today' => $today, ':id' => $acc->data['ID']]);
		$acc = new Account(null, null, false, false);
		$ret[] = "&idle.idlesave:" . $acc->getIdleSave();
		$ret[] = sf_resources_packet($acc);   // ust bardaki sayilar aninda guncellensin
		break;

	case 'idlespeedboost':
		$acc = new Account(null, null, false, false);
		$type = isset($args[0]) ? (int) $args[0] : 0; // 1-10

		if ($type < 1 || $type > 10)
			exit();

		$curr_time = $GLOBALS['CURRTIME'] ?? time();
		$today = (int) date('Ymd', $curr_time);
		$last_purchase = isset($acc->data['arena_merchant_last_purchase']) ? (int) $acc->data['arena_merchant_last_purchase'] : 0;
		if ($last_purchase == $today)
			exit("&Error:Already purchased today");

		$boost_speed = isset($acc->data['arena_boost_speed']) ? explode(',', $acc->data['arena_boost_speed']) : array_fill(0, 10, 0);
		if ((int) $boost_speed[$type - 1] == 1)
			exit("&Error:Already owned");

		$cost = 100;
		if ($acc->data['mush'] < $cost)
			exit("&Error:Need more mushrooms");

		$boost_speed[$type - 1] = 1;
		$boost_speed_str = implode(',', $boost_speed);

		$stmt = $db->prepare("UPDATE players SET mush = CAST(mush AS SIGNED) - :cost, arena_boost_speed = :boost, arena_merchant_items = '0:0,0:0,0:0', arena_merchant_last_purchase = :today WHERE ID = :id");
		$stmt->execute([':cost' => $cost, ':boost' => $boost_speed_str, ':today' => $today, ':id' => $acc->data['ID']]);
		$acc = new Account(null, null, false, false);
		$ret[] = "&idle.idlesave:" . $acc->getIdleSave();
		$ret[] = sf_resources_packet($acc);   // ust bardaki sayilar aninda guncellensin
		break;

	case 'idletimeskip':
		$acc = new Account(null, null, false, false);
		$type = isset($args[0]) ? (int) $args[0] : 0; // 0=1h, 1=1d, 2=7d

		$costs = [0 => 10, 1 => 50, 2 => 150];
		$durations = [0 => 3600, 1 => 86400, 2 => 604800];

		if (!isset($costs[$type]))
			exit();
		$cost = $costs[$type];

		$curr_time = $GLOBALS['CURRTIME'] ?? time();
		$today = (int) date('Ymd', $curr_time);
		$last_purchase = isset($acc->data['arena_merchant_last_purchase']) ? (int) $acc->data['arena_merchant_last_purchase'] : 0;
		if ($last_purchase == $today)
			exit("&Error:Already purchased today");

		if ($acc->data['mush'] < $cost)
			exit("&Error:Need more mushrooms");

		// Calculate total production per second
		global $arena, $arena_multiply, $arena_calculator;
		$runes = sf_get_arena_rune_for_math($acc->data['arena_rune'] ?? 0);
		$sacrifice_bonus = round(($runes / 100) * 5);
		if ($sacrifice_bonus < 1)
			$sacrifice_bonus = 1;

		$boost_money = isset($acc->data['arena_boost_money']) ? explode(',', $acc->data['arena_boost_money']) : array_fill(0, 10, 0);

		$total_prod_sec = 0;
		for ($b = 1; $b <= 10; $b++) {
			$lv = (int) $acc->data['arena_manager_' . $b];
			if ($lv == 0)
				continue;

			// BASE PRODUCTION (per cycle)
			$bm = (isset($boost_money[$b - 1]) && $boost_money[$b - 1] > 0) ? pow(2, (int) $boost_money[$b - 1]) : 1;
			$prod_cycle = ($lv * $arena[$b][1] * $arena_multiply) * $sacrifice_bonus * $bm;

			// CYCLE TIME
			$cycle_time = $arena[$b][2];
			if ($lv > 25 && $lv < 50) {
				$cycle_time = $arena_calculator[$b][1];
			}
			if ($lv > 50 && $lv < 100) {
				$cycle_time = $arena_calculator[$b][2];
			}
			if ($lv > 100 && $lv < 250) {
				$cycle_time = $arena_calculator[$b][3];
			}
			if ($lv > 250 && $lv < 500) {
				$cycle_time = $arena_calculator[$b][4];
			}
			if ($lv > 500 && $lv < 1000) {
				$cycle_time = $arena_calculator[$b][5];
			}
			if ($lv > 1000 && $lv < 2500) {
				$cycle_time = $arena_calculator[$b][6];
			}
			if ($lv > 2500 && $lv < 5000) {
				$cycle_time = $arena_calculator[$b][7];
			}
			if ($lv > 5000 && $lv < 10000) {
				$cycle_time = $arena_calculator[$b][8];
			}
			if ($lv > 10000) {
				$cycle_time = $arena_calculator[$b][9];
			}

			// Apply Speed Boost to cycle time
			$boost_speed = isset($acc->data['arena_boost_speed']) ? explode(',', $acc->data['arena_boost_speed']) : array_fill(0, 10, 0);
			if (isset($boost_speed[$b - 1]) && $boost_speed[$b - 1] > 0) {
				$cycle_time = max(1, floor($cycle_time / 2));
			}

			$total_prod_sec += ($prod_cycle / max(1, $cycle_time));
		}

		$reward = floor($total_prod_sec * $durations[$type]);
		if ($reward <= 0)
			exit("&Error:No production yet");

		$stmt = $db->prepare("UPDATE players SET mush = CAST(mush AS SIGNED) - :cost, arena_dollar = arena_dollar + :reward, arena_rune_temp = arena_rune_temp + :reward2, arena_merchant_items = '0:0,0:0,0:0', arena_merchant_last_purchase = :today WHERE ID = :id");
		$stmt->execute([':cost' => $cost, ':reward' => $reward, ':reward2' => $reward, ':today' => $today, ':id' => $acc->data['ID']]);
		$acc = new Account(null, null, false, false);
		$ret[] = "&idle.idlesave:" . $acc->getIdleSave();
		$ret[] = sf_resources_packet($acc);   // ust bardaki sayilar aninda guncellensin
		break;

	case 'idlemercantbuy':
		// Debug Log
		$log_msg = date('Y-m-d H:i:s') . " REQ: " . $_GET['req'] . " ACT: " . $act . " ARGS: " . implode('/', $args);

		$acc = new Account(null, null, false, false);
		$slot = isset($args[0]) ? (int) $args[0] : 0; // supports 1..3 and 0..2
		$client_type = isset($args[1]) ? (int) $args[1] : 0;
		$client_cost = isset($args[2]) ? (int) $args[2] : 0;

		$curr_time = $GLOBALS['CURRTIME'] ?? time();
		$today = (int) date('Ymd', $curr_time);
		$merchant_items_raw = isset($acc->data['arena_merchant_items']) ? $acc->data['arena_merchant_items'] : "0:0,0:0,0:0";
		$merchant_items = explode(',', $merchant_items_raw);

		// Map slot to index (accept both 1-based and 0-based client variants)
		if ($slot >= 1 && $slot <= 3) {
			$idx = $slot - 1;
		} elseif ($slot >= 0 && $slot <= 2) {
			$idx = $slot;
		} else {
			$idx = -1;
		}
		if ($idx < 0 || !isset($merchant_items[$idx])) {
			/* merchant_debug.txt yazimi kaldirildi (SECURITY P1) */
			exit("&Error:Invalid offer slot");
		}

		$pair = explode(':', $merchant_items[$idx]);
		$type = (int) $pair[0];
		$val = (int) $pair[1];

		if ($type == 0)
			exit("&Error:Invalid offer");

		$last_purchase = isset($acc->data['arena_merchant_last_purchase']) ? (int) $acc->data['arena_merchant_last_purchase'] : 0;
		if ($last_purchase == $today)
			exit("&Error:Already purchased today");

		// Determine cost: trust client if > 0, otherwise fallback.
		/* ⚠️ FALLBACK EKRANLA HIZALANDI (2026-08-09). Eskisi "bina >= 3 ise 8,
		   degilse 1" diyordu; ama arkadasin CALISAN sunucusunun ekraninda
		   MONEY BOOST / SITZPLATZ (bina 1) **8 mantar**, TIME SKIP ise 1 mantar.
		   Yani bedel binaya degil TURE bagli. `sf/account.php` icindeki ekran
		   fiyatiyla ayni kural — ekranda yazan ile kesilen ayrilmasin (D-15). */
		$cost = $client_cost;
		if ($cost <= 0) {
			$cost = ($type == 3) ? 1 : 8;
		}
		$update_fields = [];

		if ($type == 1) { // Speed Boost
			$b = $val; // 1-10
			$boost_speed = isset($acc->data['arena_boost_speed']) ? explode(',', $acc->data['arena_boost_speed']) : array_fill(0, 10, 0);
			if ((int) ($boost_speed[$b - 1] ?? 0) >= 1)
				exit("&Error:Already owned");
			$boost_speed[$b - 1] = 1;
			$update_fields[] = "arena_boost_speed = '" . implode(',', $boost_speed) . "'";
		} elseif ($type == 2) { // Money Boost
			$b = $val; // 1-10
			$boost_money = isset($acc->data['arena_boost_money']) ? explode(',', $acc->data['arena_boost_money']) : array_fill(0, 10, 0);
			if ((int) ($boost_money[$b - 1] ?? 0) >= 1)
				exit("&Error:Already owned");
			$boost_money[$b - 1] = 1;
			$update_fields[] = "arena_boost_money = '" . implode(',', $boost_money) . "'";
		} elseif ($type == 3) { // Time Skip
			// Val is 0, 1, 2 (1h, 24h, 7d)
			global $arena, $arena_multiply, $arena_calculator;
			$runes = sf_get_arena_rune_for_math($acc->data['arena_rune'] ?? 0);
			$sacrifice_bonus = round(($runes / 100) * 5) ?: 1;
			$boost_money = isset($acc->data['arena_boost_money']) ? explode(',', $acc->data['arena_boost_money']) : array_fill(0, 10, 0);
			$total_prod_sec = 0;
			for ($b = 1; $b <= 10; $b++) {
				$lv = (int) $acc->data['arena_manager_' . $b];
				if ($lv == 0)
					continue;
				$bm = (isset($boost_money[$b - 1]) && $boost_money[$b - 1] > 0) ? pow(2, (int) $boost_money[$b - 1]) : 1;
				$prod_cycle = ($lv * $arena[$b][1] * $arena_multiply) * $sacrifice_bonus * $bm;
				$cycle_time = $arena[$b][2];
				$total_prod_sec += ($prod_cycle / max(1, $cycle_time));
			}
			$durations = [0 => 3600, 1 => 86400, 2 => 604800];
			$reward = floor($total_prod_sec * $durations[$val]);
			$update_fields[] = "arena_dollar = arena_dollar + $reward, arena_rune_temp = arena_rune_temp + $reward";
		}

		if ($acc->data['mush'] < $cost)
			exit("&Error:Need more mushrooms");

		$update_fields[] = "mush = CAST(mush AS SIGNED) - :cost";
		$update_fields[] = "arena_merchant_items = '0:0,0:0,0:0'";
		$update_fields[] = "arena_merchant_last_purchase = :today";

		$stmt = $db->prepare("UPDATE players SET " . implode(', ', $update_fields) . " WHERE ID = :id");
		$stmt->execute([':cost' => (int) $cost, ':today' => $today, ':id' => $acc->data['ID']]);

		/* merchant_debug.txt yazimi kaldirildi (SECURITY P1) */

		$acc = new Account(null, null, false, false);
		$ret[] = "&idle.idlesave:" . $acc->getIdleSave();
		$ret[] = sf_resources_packet($acc);   // ust bardaki sayilar aninda guncellensin
		break;

	case 'playershadowbattle':
		$acc = new Account(null, null, true, true);
		$dungeon = (int) $args[0];
		$dungeonID = Misc::dungNumberBattle($dungeon);
		$dungData = json_decode($acc->data['shadowdungeons'], true);
		$idols = false;
		if ($dungeonID == 18 && $dungeon == 18) {
			$dung = $acc->data['idols'];
			if ($dung < 0 or $dung >= 21)
				exit();
			$idols = true;
		} else {
			$dung = $dungData[$dungeonID];
			if ($dung < 0 or $dung >= 10)
				exit();
		}
		$Level = $dung + 1;
		if ($acc->data["mirror"] <= 12 && $acc->data["status"] > 0)
			exit("&error:cannot do this right now");
		if (($freeSlot = $acc->getFreeBackpackSlot()) === false)
			exit("&error:need a free slot");
		$qryArgs = $fightlog = $params = [];
		if ($acc->data['dungeon_time'] > $GLOBALS["CURRTIME"]) {
			$qryArgs[] = "mush = mush - 1";
			$acc->data['mush']--;
			$qryArgs[] = "dungeon_time = :dungeon_time";
			$params[':dungeon_time'] = 0;
		} else {
			$qryArgs[] = "dungeon_time = :dungeon_time";
			$params[':dungeon_time'] = $GLOBALS["CURRTIME"] + 3600;
		}
		//if dung 9 boss, monster = acc, ID -1?
		if ($dungeonID == 9 && $Level == 10) {
			$monster = clone ($acc);
			$monster->exp = 10000000;
			$monster->gold = 1000000;
			$monster->ID = 0;
			$monster->hp = round($monster->hp * 2.5);
			$monster->maxHp = $monster->hp;
			//fightheader takes id from here
			$monster->data['ID'] = 0;
			$mirrorFight = true;
		} else {
			$monster = ($idols) ? Monster::getLoopMonsters($dung + 1) : Monster::getShadowMonster($dungeonID, $dung + 1);
			$mirrorFight = true;
		}
		$playerGroup = $acc->copycats;
		$playerGroup[] = $acc;
		$simulation = new GroupSimulation($playerGroup, [$monster]);
		$simulation->simulate();
		$bgId = $dungeon;
		if ($dungeonID == 26)
			$bgId = 13;
		if ($dungeonID == 22)
			$bgId = 14;
		if ($dungeonID == 23)
			$bgId = 16;
		if ($dungeonID == 25)
			$bgId = 17;
		$bg = $bgId + 50;
		for ($i = 0; $i < count($simulation->simulations); $i++) {
			$fight = $i + 1;
			$fightlog[] = "fightheader" . $fight . ".fighters:12/0/0/" . $bg . "/1/" . $simulation->fightHeaders[$i];
			$fightlog[] = "fight" . $fight . ".r:" . $simulation->simulations[$i]->fightLog;
			$fightlog[] = "winnerid" . $fight . ".s:" . $simulation->simulations[$i]->winnerID;
		}
		$fightAdditional = 'fightadditionalplayers.r:' . $simulation->getAdditionals();
		$rewardLog = [];
		for ($i = 0; $i < 21; $i++)
			$rewardLog[] = 0;
		if ($simulation->win) {
			//win true
			$rewardLog[0] = 1;
			//silver
			// $rewardLog[2] = 1;
			//exp
			// ★ God Mayhem `dungeon_exp` — dungeon/shadow dövüşünden kazanılan XP.
			$__gmExp = (int) round($monster->exp * gm_mult($acc->data, "dungeon_exp"));
			$rewardLog[3] = $__gmExp;
			$acc->addExp($__gmExp);
			$qryArgs[] = "exp = :exp";
			$params[':exp'] = $acc->data['exp'];
			$qryArgs[] = "lvl = :lvl";
			$params[':lvl'] = $acc->data['lvl'];
			if ($idols) {
				$acc->data['idols']++;
				$qryArgs[] = "idols = :idols";
				$params[':idols'] = $acc->data['idols'];
			} else {
				$dungData[$dungeonID]++;
				$qryArgs[] = "shadowdungeons = :shadowdungeons";
				$params[':shadowdungeons'] = json_encode($dungData);
			}
			//item reward, always epic, random class, no silver value, NEVER SHIELD
			while (($itemid = mt_rand(1, 7)) == 2)
				;
			$item = Item::genItem($itemid, $acc->lvl, mt_rand(1, 3), 100, 0, 'tower');
			$item['value_silver'] = 0;
			$itemReward = $acc->insertItem($item, $freeSlot);
			$i = 9;
			foreach ($item as $s) {
				$rewardLog[$i] = $s;
				$i++;
			}
			//album
			if ($acc->hasAlbum() && !$mirrorFight) {
				$a1 = $acc->album->addMonster($monster->ID);
				$a2 = isset($itemReward) ? $acc->album->addItem($itemReward) : false;
				if ($a1 || $a2) {
					$acc->album->encode();
					$ret[] = "scrapbook.r:" . $acc->album->data;
					$acc->data['album'] = $acc->album->count;
					$qryArgs[] = "album = :album";
					$params[':album'] = $acc->album->count;
					$qryArgs[] = "album_data = :album_data";
					$params[':album_data'] = $acc->album->data;
				}
			}
			// Daily Quest logic (shadow dungeon)
			if ($simulation->win && $acc->data["dq_type"] == 22 && $acc->data["dq_current"] < $acc->data["dq_outof"]) {
				$qryArgs[] = "dq_current = dq_current + 1";
				$acc->data["dq_current"]++;
			}
		}
		$sql = "UPDATE players SET " . join(", ", $qryArgs) . " WHERE ID = :id";
		$params[':id'] = $acc->data['ID'];
		$stmt = $db->prepare($sql);
		foreach ($params as $key => &$val) {
			$stmt->bindParam($key, $val);
		}
		$stmt->execute();
		$fightlog = join('&', $fightlog);
		$ret[] = $fightlog;
		$rewardLog = join("/", $rewardLog) . "/";
		//$ret[] = "fightresult.battlereward:".join("/", $rewardLog)."/";
		$ret[] = "fightresult.battlereward:" . $rewardLog;
		$ret[] = "Success:";
		$ret[] = "ownplayersave.playerSave:" . $acc->getPlayerSave();
		if ($acc->hasTower()) {
			$ret[] = "owntower.towerSave:" . $acc->getTowerSave();
		}
		$ret[] = "timestamp:" . $GLOBALS["CURRTIME"];

		// ACHIEVEMENT CHECK
		if (isset($acc) && $acc instanceof Account) {
			foreach ($acc->handleContextualUpdates() as $r)
				$ret[] = $r;
		}
		break;
	case 'playertowerbattle':
		//arg 0 = tower lvl, fuck your input m8
		//args for query
		$qryArgs = [];
		//Tower logs by Jack
		$fightlog = $params = [];
		$acc = new Account(null, null, true, true);
		if (($freeSlot = $acc->getFreeBackpackSlot()) === false)
			exit("&Error:need a free slot");
		if ($acc->data['dungeon_time'] > $GLOBALS["CURRTIME"]) { //if time not up
			if ($acc->data['mush'] <= 0)
				exit("&Error:need more coins");
			$acc->data['mush']--;
			$qryArgs[] = "mush = mush - 1";
			$acc->data['dungeon_time'] = 0;
			$qryArgs[] = "dungeon_time = :dungeon_time";
			$params[':dungeon_time'] = 0;
		} else {
			$acc->data['dungeon_time'] = $GLOBALS["CURRTIME"] + 3600;
			$qryArgs[] = "dungeon_time = :dungeon_time";
			$params[':dungeon_time'] = $acc->data['dungeon_time'];
		}
		$monster = Monster::getTowerMonster($acc->data['tower']);
		if ($monster === null)
			exit("&Error:tower closed");
		$playerGroup = $acc->copycats;
		$playerGroup[] = $acc;
		$simulation = new GroupSimulation($playerGroup, [$monster]);
		$simulation->simulate();
		for ($i = 0; $i < count($simulation->simulations); $i++) {
			$fight = $i + 1;
			$fightlog[] = "fightheader" . $fight . ".fighters:5/0/0/0/1/" . $simulation->fightHeaders[$i];
			$fightlog[] = "fight" . $fight . ".r:" . $simulation->simulations[$i]->fightLog;
			$fightlog[] = "winnerid" . $fight . ".s:" . $simulation->simulations[$i]->winnerID;
		}
		$fightlog[] = 'fightadditionalplayers.r:' . $simulation->getAdditionals();
		$rewardLog = [];
		for ($i = 0; $i < 21; $i++)
			$rewardLog[] = 0;
		if ($simulation->win) {
			//win true
			$rewardLog[0] = 1;
			//silver
			$rewardLog[2] = 1;
			//no exp for tower
			// $rewardLog[3] = $monster->exp;
			$acc->data['tower']++;
			$qryArgs[] = "tower = tower + 1";
			//item reward, always epic for random claass, no silver value, NOT SHIELD
			while (($itemid = mt_rand(1, 7)) == 2)
				;
			$item = Item::genItem($itemid, $acc->lvl, mt_rand(1, 3), 100, 0, 'tower');
			$item['value_silver'] = 0;
			$itemReward = $acc->insertItem($item, $freeSlot);
			$i = 9;
			foreach ($item as $s) {
				$rewardLog[$i] = $s;
				$i++;
			}
			//album
			if ($acc->hasAlbum()) {
				$a1 = $acc->album->addMonster($monster->ID);
				$a2 = $acc->album->addItem($itemReward);
				if ($a1 || $a2) {
					$acc->album->encode();
					$ret[] = "scrapbook.r:" . $acc->album->data;
					$acc->data['album'] = $acc->album->count;
					$qryArgs[] = "album = :album";
					$params[':album'] = $acc->album->count;
					$qryArgs[] = "album_data = :album_data";
					$params[':album_data'] = $acc->album->data;
				}
			}
		}
		$stmt = $db->prepare("UPDATE players SET " . join(", ", $qryArgs) . " WHERE ID = :id");
		$stmt->execute(array_merge($params, [':id' => $acc->data['ID']]));
		$fightlog = join('&', $fightlog);
		$ret[] = $fightlog;
		$rewardLog = join("/", $rewardLog) . "/";
		//$ret[] = "fightresult.battlereward:".join("/", $rewardLog)."/";
		$ret[] = "fightresult.battlereward:" . $rewardLog;
		$ret[] = "Success:";
		$ret[] = "ownplayersave.playerSave:" . $acc->getPlayerSave();
		$ret[] = "timestamp:" . $GLOBALS["CURRTIME"];
		$ret[] = $acc->getDungeonResponse();
		$ret[] = $acc->getDungeonResponse();

		// ACHIEVEMENT CHECK
		if (isset($acc) && $acc instanceof Account) {
			foreach ($acc->handleContextualUpdates() as $r)
				$ret[] = $r;
		}
		break;
	case 'playerdungeonbattle':
		$acc = new Account(null, null, true, true);
		$dungeon = (int) $args[0];
		$dungeonID = Misc::dungNumberBattle($dungeon);
		$dungData = json_decode($acc->data['lightdungeons'], true);
		$twister = false;
		if ($dungeonID == 15 && $dungeon == 15) {
			$dung = $acc->data['twister'];
			if ($dung < 0 or $dung >= 1000)
				exit();
			$twister = true;
		} else {
			$dung = $dungData[$dungeonID];
			if ($dung < 0 or $dung >= 10)
				exit();
		}
		$Level = $dung + 1;
		if ($acc->data["mirror"] <= 12 && $acc->data["status"] > 0)
			exit("&error:cannot do this right now");
		if (($freeSlot = $acc->getFreeBackpackSlot()) === false && (in_array($Level, [3, 5, 7, 10]) || $twister === true))
			exit("&error:need a free slot");
		$qryArgs = $fightlog = $params = [];
		if ($acc->data['dungeon_time'] > $GLOBALS["CURRTIME"]) {
			$qryArgs[] = "mush = mush - 1";
			$acc->data['mush']--;
			$qryArgs[] = "dungeon_time = :dungeon_time";
			$params[':dungeon_time'] = 0;
		} else {
			$qryArgs[] = "dungeon_time = :dungeon_time";
			$params[':dungeon_time'] = $GLOBALS["CURRTIME"] + 3600;
		}
		//if dung 9 boss, monster = acc, ID -1?
		if ($dungeonID == 9 && $Level == 10) {
			$monster = clone ($acc);
			$monster->exp = 10000000;
			$monster->gold = 1000000;
			$monster->ID = 0;
			//fightheader takes id from here
			$monster->data['ID'] = 0;
			$mirrorFight = true;
		} else {
			$monster = ($twister) ? Monster::getTwisterMonster($dung + 1) : Monster::getDungeonMonster($dungeonID, $dung + 1);
			$mirrorFight = false;
		}
		$bgId = $dungeon;
		if ($dungeonID == 26)
			$bgId = 13;
		if ($dungeonID == 22)
			$bgId = 14;
		if ($dungeonID == 23)
			$bgId = 16;
		if ($dungeonID == 25)
			$bgId = 17;
		$bg = $bgId + 50;
		$fightlog[] = "fightheader.fighters:4/0/0/" . $bg . "/2/" . $acc->getFightHeader() . $monster->getFightHeader();
		$simulation = new Simulation($acc, $monster);
		$simulation->simulate();
		$fightlog[] = "fight.r:" . $simulation->fightLog;
		$fightlog[] = "winnerid:" . $simulation->winnerID;
		$rewardLog = [];
		for ($i = 0; $i < 21; $i++)
			$rewardLog[] = 0;
		if ($simulation->winnerID == $acc->data['ID']) {
			if ($twister) {
				if (rand(1, 100) < 50) {
					$item = Item::genItem(rand(1, 10), $acc->lvl, $acc->class, 25, 0, 'dungeon');
					$item['value_silver'] *= 4;
					$itemReward = $acc->insertItem($item, $freeSlot);
					$i = 9;
					foreach ($item as $s) {
						$rewardLog[$i] = $s;
						$i++;
					}
				}
			} else {
				if (in_array($Level, [3, 7])) {
					$item = Item::genItem(rand(1, 10), $acc->lvl, $acc->class, 0, 0, 'dungeon');
					$item['value_silver'] *= 4;
					$itemReward = $acc->insertItem($item, $freeSlot);
					$i = 9;
					foreach ($item as $s) {
						$rewardLog[$i] = $s;
						$i++;
					}
				}
				if (in_array($Level, [5, 10])) {
					$item = Item::genItem(rand(1, 10), $acc->lvl, $acc->class, 100, 0, 'dungeon');
					$item['value_silver'] *= 4;
					$itemReward = $acc->insertItem($item, $freeSlot);
					$i = 9;
					foreach ($item as $s) {
						$rewardLog[$i] = $s;
						$i++;
					}
				}
			}
			//album
			if ($acc->hasAlbum() && !$mirrorFight) {
				$a1 = $acc->album->addMonster($monster->ID);
				$a2 = isset($itemReward) ? $acc->album->addItem($itemReward) : false;
				if ($a1 || $a2) {
					$acc->album->encode();
					$ret[] = "scrapbook.r:" . $acc->album->data;
					$acc->data['album'] = $acc->album->count;
					$qryArgs[] = "album = :album";
					$params[':album'] = $acc->album->count;
					$qryArgs[] = "album_data = :album_data";
					$params[':album_data'] = $acc->album->data;
				}
			}
			//win true
			$rewardLog[0] = 1;
			//silver
			$rewardLog[2] = 0;
			//exp
			// ★ God Mayhem `dungeon_exp` — dungeon/shadow dövüşünden kazanılan XP.
			$__gmExp = (int) round($monster->exp * gm_mult($acc->data, "dungeon_exp"));
			$rewardLog[3] = $__gmExp;
			$acc->addExp($__gmExp);
			$qryArgs[] = "exp = :exp";
			$params[':exp'] = $acc->data['exp'];
			$qryArgs[] = "lvl = :lvl";
			$params[':lvl'] = $acc->data['lvl'];
			if ($twister) {
				$acc->data['twister']++;
				$qryArgs[] = "twister = :twister";
				$params[':twister'] = $acc->data['twister'];
			} else {
				$dungData[$dungeonID]++;
				$qryArgs[] = "lightdungeons = :lightdungeons";
				$params[':lightdungeons'] = json_encode($dungData);
			}
			// Daily Quest logic (dungeon win - Type 18)
			if ($acc->data["dq_type"] == 18 && $acc->data["dq_current"] < $acc->data["dq_outof"]) {
				$qryArgs[] = "dq_current = dq_current + 1";
				$acc->data["dq_current"]++;
			}
		}
		$sql = "UPDATE players SET " . join(", ", $qryArgs) . " WHERE ID = :id";
		$params[':id'] = $acc->data['ID'];
		$stmt = $db->prepare($sql);
		foreach ($params as $key => &$val) {
			$stmt->bindParam($key, $val);
		}
		$stmt->execute();
		$fightlog = join('&', $fightlog);
		$ret[] = $fightlog;
		$rewardLog = join("/", $rewardLog) . "/";
		$ret[] = "fightresult.battlereward:" . $rewardLog;
		$ret[] = "Success:";
		$ret[] = "ownplayersave.playerSave:" . $acc->getPlayerSave();
		if ($acc->hasTower()) {
			$ret[] = "owntower.towerSave:" . $acc->getTowerSave();
		}
		$ret[] = "timestamp:" . $GLOBALS["CURRTIME"];
		$ret[] = $acc->getDungeonResponse();
		$ret[] = $acc->getDungeonResponse();

		// ACHIEVEMENT CHECK
		if (isset($acc) && $acc instanceof Account) {
			foreach ($acc->handleContextualUpdates() as $r)
				$ret[] = $r;
		}
		break;
	case 'playerportalbattle':
		//args for query
		$qryArgs = [];
		$fightlog = []; // Logs by Jack
		$acc = new Account(null, null, false, true);
		//error checking | no need for a free slot here
		// if(($freeSlot = $acc->getFreeBackpackSlot()) === false)
		// 	exit("&Error:need a free slot");
		// 23h cooldown check (82800 seconds) using portal_time as timestamp
		if ($GLOBALS["CURRTIME"] < $acc->data['portal_time'] + 82800) {
			exit("&Error:Portal hat eine Abklingzeit (23h)<br>Portal has a Cooldown (23h)");
		}

		//set new timestamp and update db
		$acc->data['portal_time'] = $GLOBALS["CURRTIME"];
		$params = [':id' => $acc->data['ID']];
		$qryArgs[] = 'portal_time = :portal_time';
		$params[':portal_time'] = $acc->data['portal_time'];
		//set monster current hp to the hp from database
		$monster = Monster::getPortalMonster($acc->data['portal'] + 1);
		$monster->hp = $acc->data['portal_hp'];
		/* Canavar id'si SIMDI alinir — `$acc->data['portal']` asagida artiyor
		   (bkz. lonca portalindaki ayni not). */
		$__portalMonsterId = abs((int) $monster->ID);
		$fightlog[] = "fightheader.fighters:6/0/0/1/2/" . $acc->getFightHeader() . $monster->getFightHeader();
		$simulation = new Simulation($acc, $monster);
		$simulation->simulate();
		$fightlog[] = "fight.r:" . $simulation->fightLog;
		$fightlog[] = "winnerid:" . $simulation->winnerID;
		$rewardLog = array_fill(0, 21, 0);
		//rewarding
		if ($simulation->winnerID == $acc->data['ID']) {
			//win true
			$rewardLog[0] = 1;
			$acc->data['portal']++;
			$qryArgs[] = 'portal = :portal';
			$params[':portal'] = $acc->data['portal'];
			//update mob hp in database
			if ($acc->data['portal'] < 50) {
				$acc->data['portal_hp'] = Monster::getPortalMonster($acc->data['portal'] + 1)->hp;
				$qryArgs[] = 'portal_hp = :portal_hp';
				$params[':portal_hp'] = $acc->data['portal_hp'];
			}
			//album
			if ($acc->hasAlbum()) {
				if ($acc->album->addMonster($monster->ID)) {
					$acc->album->encode();
					$ret[] = "scrapbook.r:" . $acc->album->data;
					$acc->data['album'] = $acc->album->count;
					$qryArgs[] = "album = :album";
					$params[':album'] = $acc->album->count;
					$qryArgs[] = "album_data = :album_data";
					$params[':album_data'] = $acc->album->data;
				}
			}
		} else {
			//if lost, update database with remaining hp of mob
			$qryArgs[] = 'portal_hp = :portal_hp';
			$params[':portal_hp'] = $monster->hp;
			$acc->data['portal_hp'] = $monster->hp;
		}
		$stmt = $db->prepare("UPDATE players SET " . join(", ", $qryArgs) . " WHERE ID = :id");
		$stmt->execute($params);
		$fightlog = join('&', $fightlog);
		$ret[] = $fightlog;
		$rewardLog = join("/", $rewardLog) . "/";
		//$ret[] = "fightresult.battlereward:".join("/", $rewardLog)."/";
		$ret[] = "fightresult.battlereward:" . $rewardLog;

		/* ─── DOVUS GECMISINE YAZ — istemci tipi 6 (PlayerPortal / Iblis kapisi) ─
		   Lonca portaliyla AYNI tablo ve AYNI anahtar rakami (1); gosterilen tipi
		   `ftype` ayiriyor. Dil paketinde etiketi var: `lists_fight_type_6`
		   ("Iblis kapisi") — olculdu.
		   ⚠️ `$fightlog` burada ZATEN birlestirilmis dize; canliya giden metnin ta
		      kendisi saklaniyor, yeniden uretim YOK (D-223 EK-2).
		   ⚠️ Kayit `combatloglist.s`ten ONCE yapilmali (D-223 EK-3). */
		if (function_exists('sf_portal_store_fightlog')) {
			sf_portal_store_fightlog($db, [
				'player'  => (int) $acc->data['ID'],
				'guild'   => 0,
				'monster' => $__portalMonsterId,
				'ftype'   => 6,
				'won'     => ($simulation->winnerID == $acc->data['ID']) ? 1 : 0,
				'log'     => $fightlog,
				'reward'  => $rewardLog,
				'time'    => (int) $GLOBALS["CURRTIME"],
			]);
		}
		$ret[] = "combatloglist.s:" . $acc->getCombatLog(); // Update logs

		$ret[] = "Success:";
		$ret[] = "ownplayersave.playerSave:" . $acc->getPlayerSave();
		$ret[] = "timestamp:" . $GLOBALS["CURRTIME"];
		$ret[] = $acc->getDungeonResponse();
		$ret[] = $acc->getDungeonResponse();

		// ACHIEVEMENT CHECK
		if (isset($acc) && $acc instanceof Account) {
			foreach ($acc->handleContextualUpdates() as $r)
				$ret[] = $r;
		}
		break;
	case 'groupportalbattle':
		/* ★ 24 SAAT UYELIK KAPISI — bu da bir LONCA ETKINLIGI (D-196).
		   Kullanici bildirdi: yeni uyeyken Iblis Portali'na girilebiliyordu. */
		sf_guild_require_tenure($playerData);
		$qryArgs = [];
		$time = $GLOBALS["CURRTIME"];
		$acc = new Account(null, null, false, true);
		$now = md5(date("Y-m-d", $time));
		$portal = md5(date("Y-m-d", $acc->data['gportal_time']));
		$guild = new Guild($playerGuild);
		// Check by Greg
		if ($now == $portal)
			exit('&Error:already fought today');
		//set new date and update db
		$acc->data['gportal_time'] = $time;
		$guild->guildPortalCD($playerID);
		if ($guild->data['portal'] >= 50)
			exit('&Error:');
		$monster = Monster::getGuildPortalMonster($guild->data['portal']);
		$monster->hp = $guild->data['portal_hp'];
		/* ─── DOVUS GECMISI ICIN PAKETLERI YAKALA (kayit asagida) ────────────────
		   ⚠️ Baslik `simulate()`ten ONCE uretilir ve KOPYASI saklanir. Pet
		      zindaninda basligi sonradan yeniden uretmis, gecmiste dovus SONU
		      HP'siyle (480/-233) bozuk kayit almistik (D-223 EK-2). Burada canliya
		      giden dizelerin TA KENDISI saklaniyor — yeniden uretim YOK.
		   ⚠️ Canavar id'si de SIMDI aliniyor: `$guild->data['portal']` asagida
		      artiyor, sonradan bakilirsa bir sonraki canavar kaydedilirdi. */
		$__portalHeaderPkt = "fightheader.fighters:7/0/0/0/1/" . $acc->getFightHeader() . $monster->getFightHeader();
		$__portalMonsterId = abs((int) $monster->ID);
		$ret[] = $__portalHeaderPkt;
		$simulation = new Simulation($acc, $monster);
		$simulation->simulate();
		$__portalFightPkt  = "fight.r:" . $simulation->fightLog;
		$__portalWinnerPkt = "winnerid:" . $simulation->winnerID;
		$ret[] = $__portalFightPkt;
		$ret[] = $__portalWinnerPkt;
		$rewardLog = [];
		for ($i = 0; $i < 21; $i++)
			$rewardLog[] = 0;
		//rewarding
		if ($simulation->winnerID == $acc->data['ID']) {
			//win true
			$rewardLog[0] = 1;
			//chat log
			$dmgdealt = $guild->data['portal_hp'] - $monster->hp;
			$log = "#pw#" . $acc->data['name'] . "#" . $guild->data['portal'] . "#$dmgdealt";
			$guild->data['portal']++;
			$acc->data['guild_portal']++;
			$qryArgs[] = 'portal = :portal';
			$params[':portal'] = $guild->data['portal'];
			//update mob hp in database
			if ($guild->data['portal'] < 50) {
				$guild->data['portal_hp'] = Monster::getGuildPortalMonster($guild->data['portal'])->hp;
				$qryArgs[] = 'portal_hp = :portal_hp';
				$params[':portal_hp'] = $guild->data['portal_hp'];
			}
			//album for all members
			$guild->addAlbumMonster($monster->ID + 1);
		} else {
			//if lost, update database with remaining hp of mob
			$dmgdealt = $guild->data['portal_hp'] - $monster->hp;
			$qryArgs[] = 'portal_hp = :portal_hp';
			$params[':portal_hp'] = $monster->hp;
			$guild->data['portal_hp'] = $monster->hp;
			$hpLeftPrc = round($guild->data['portal_hp'] / $monster->maxHp * 100);
			$log = "#po#" . $acc->data['name'] . "#" . $guild->data['portal'] . "#$dmgdealt#$hpLeftPrc";
		}
		//insert log && update guilds
		$stmt = $db->prepare("UPDATE guilds SET " . join(", ", $qryArgs) . " WHERE ID = :id");
		$stmt->execute(array_merge($params, [':id' => $guild->data['ID']]));
		//get guild chat
		// $chat = $db->query("SELECT players.name, guildchat.message, guildchat.time FROM guildchat LEFT JOIN players ON guildchat.playerID = players.ID 
		// 		WHERE guildchat.guildID = $playerGuild AND guildchat.time > $playerPoll ORDER BY guildchat.time DESC LIMIT 5");
		// $chat = $chat->fetchAll();
		$chattime = Chat::chatInsert($log, $playerGuild, $playerID);
		$chat = Chat::getChat($playerGuild);
		//update player portal time and poll
		$stmt = $db->prepare("UPDATE players SET gportal_time = :gtime, poll = :poll WHERE ID = :pid");
		$stmt->execute([':gtime' => $acc->data['gportal_time'], ':poll' => $time, ':pid' => $playerID]);
		$ret[] = 'chathistory.s(5):' . Chat::formatChat($chat);
		$ret[] = "chattime:$chattime";
		$__portalRewardPkt = join("/", $rewardLog) . "/";
		$ret[] = "fightresult.battlereward:" . $__portalRewardPkt;
		$ret[] = "owngroupsave.groupSave:" . $guild->getGroupSave();
		appendGuildPetStatePackets($db, $ret, $acc->data, $guild);

		/* ─── DOVUS GECMISINE YAZ — istemci tipi 7 (GuildPortal) ─────────────────
		   Kullanici bildirimi: *"Guildlerin ... Portal Savasinin battleloga
		   yansiyip yansimadiginin bilgisi."* Olculdu: hicbir yere yazilmiyordu.
		   ⚠️ `combatloglist.s` HEMEN ASAGIDA gonderiliyor; kayit ONDAN ONCE
		      yapilmali ki yeni dovus AYNI yanitta listeye dussun. Pet loglarinda
		      bu atlanmis, kullanici *"cikip tekrar girmem gerekiyor"* demisti
		      (D-223 EK-3).
		   ⚠️ Rakip CANAVAR ⇒ `monster` alani SAYI olarak gecmise dusuyor. */
		if (function_exists('sf_portal_store_fightlog')) {
			sf_portal_store_fightlog($db, [
				'player'  => (int) $acc->data['ID'],
				'guild'   => (int) $guild->data['ID'],
				'monster' => $__portalMonsterId,
				'ftype'   => 7,
				'won'     => ($simulation->winnerID == $acc->data['ID']) ? 1 : 0,
				'log'     => $__portalHeaderPkt . '&' . $__portalFightPkt . '&' . $__portalWinnerPkt,
				'reward'  => $__portalRewardPkt,
				'time'    => $time,
			]);
		}
		$ret[] = "combatloglist.s:" . $acc->getCombatLog(); // Update logs

		$ret[] = "Success:";
		$ret[] = "ownplayersave.playerSave:" . $acc->getPlayerSave();
		$ret[] = "timestamp:$time";
		$ret[] = "timestamp:$time";

		// ACHIEVEMENT CHECK
		if (isset($acc) && $acc instanceof Account) {
			foreach ($acc->handleContextualUpdates() as $r)
				$ret[] = $r;
		}
		break;
	case 'playertowerbuylevel':
		$acc = new Account(null, null, true, false);
		/* Refakatciler artik kayitla degil kule acilinca olusuyor (sf_ensure_copycats).
		   Kulesi olmayan / satiri henuz yazilmamis oyuncuda `$acc->copycats[...]`
		   tanimsiz indeks verirdi — once kuleyi, sonra slotu dogrula. */
		if (!$acc->hasTower())
			exit('&Error:tower closed');
		$__ccIndex = (int) $args[0] - 1;
		if ($__ccIndex < 0 || !isset($acc->copycats[$__ccIndex]))
			exit('&Error:tower closed');
		$copycat = $acc->copycats[$__ccIndex];
		if (($cost = Copycat::getLvlCost($copycat->data['lvl'])) > $acc->data['silver'])
			exit('&Error:need more gold');
		$acc->data['silver'] -= $cost;
		$stmt = $db->prepare("UPDATE players SET silver = silver - :cost WHERE ID = :id");
		$stmt->execute([':cost' => $cost, ':id' => $acc->data['ID']]);
		$copycat->lvlUp();
		$ret[] = 'Success:';
		$ret[] = 'ownplayersave.playerSave:' . $acc->getPlayerSave();
		$ret[] = 'owntowerlevel:200';
		if ($acc->hasTower()) {
			$ret[] = 'owntower.towerSave:' . $acc->getTowerSave();
		}
		$ret[] = 'timestamp:' . $GLOBALS["CURRTIME"];
		// ACHIEVEMENT CHECK
		if (isset($acc) && $acc instanceof Account) {
			foreach ($acc->handleContextualUpdates() as $r)
				$ret[] = $r;
		}
		break;

	case 'playersetface':
		/* ★ 2026-12: validated. Before, any text was saved as the face (a wrong value
		   broke the character's look and logged warnings on every request) and the
		   mushroom was taken even at 0 mushrooms (balance could go negative). */
		$__race = (int) ($args[0] ?? 0);
		$__gender = (int) ($args[1] ?? 0);
		$__face = rtrim((string) ($args[2] ?? ''), "\0 \t\r\n"); // request padding may leave NUL bytes
		if ($__race < 1 || $__race > 8 || $__gender < 1 || $__gender > 2
			|| !preg_match('/^\d{1,4}(,\d{1,4}){8}$/', $__face)) {
			exit('&Error:invalid face');
		}
		$acc = new Account(null, null, false, false);
		if ((int) $acc->data['mush'] < 1) {
			exit('&Error:need more coins');
		}
		$qry = $db->prepare("UPDATE players SET race = ?, gender = ?, face = ?, mush = mush - 1 WHERE ID = ? AND mush >= 1");
		$qry->execute([$__race, $__gender, $__face, $acc->data['ID']]);
		if ($qry->rowCount() !== 1) {
			exit('&Error:need more coins');
		}
		$acc->data["race"] = $__race;
		$acc->data["gender"] = $__gender;
		$acc->data["face"] = $__face;
		$acc->data["mush"] -= 1;
		$ret[] = 'Success:';
		$ret[] = 'ownplayersave.playerSave:' . $acc->getPlayerSave();
		break;
	// ══════════════════════════════════════════════════════════════════════════════
	// GLOBAL HALL OF FAME — "HEROES" ve "GUILDS" sekmeleri  (Faz 10 · N4b, D-79)
	// ══════════════════════════════════════════════════════════════════════════════
	// Client'ta iki AYRI ekran var:
	//   HallOfFameScreen        → Fortresses / Pets / Underworld  (bunlar zaten calisiyordu)
	//   GlobalHallOfFameScreen  → alanlari `HeroesTab` + `GuildsTab`  ← BOS GORUNENLER
	// Ikincisi `PlayerGetHallOfFameGlobal` / `GroupGetHallOfFameGlobal` gonderiyor;
	// bu act'ler sunucuda YOKTU → default dalinda yalniz `Success:` donuyordu → liste bos.
	//
	// ★ SATIR FORMATI KANITI: `RankingResponseHandler` icinde
	//   RankListPlayer / RankListPlayerGlobal → AYNI `ParseRankingEntry` (wasm 10870),
	//   RankListGroup  / RankListGroupGlobal  → AYNI `ParseGuildRankingEntry` (10871).
	//   Global ve yerel govdeler bayt bayt ayni; tek fark yazildiklari model alani.
	//   ⇒ satir bicimi YEREL LISTEYLE BIREBIR AYNI, tek fark 3. sutun:
	//      yerelde lonca/lider adi, globalde SUNUCU adi (orijinal sunucu HAR'i:
	//      `Ranklistplayerglobal.r:1,Jurik Joriksson,stumblesteppe.sfgame.net,794,530,1;`)
	//   Tek sunucumuz oldugu icin liste yerel siralamayla ayni, sunucu sutunu bizim adimiz.
	case 'playergethalloffameglobal':
		$globalSelectedId = 0;
		if (strlen((string) ($args[1] ?? '')) > 2) {
			$args[1] = Account::formatUser($args[1]);
			$qry = $db->prepare('SELECT ID, honor FROM players WHERE name = :name');
			$qry->bindParam(':name', $args[1]);
			$qry->execute();
			if ($qry->rowCount() == 0)
				exit('&Error:player not found');
			$p = $qry->fetch(PDO::FETCH_ASSOC);
			$stmt = $db->prepare('SELECT Count(*) as `rank` FROM players WHERE (honor > :honor OR (honor = :honor2 AND ID > :id))');
			$stmt->execute([':honor' => $p['honor'], ':honor2' => $p['honor'], ':id' => $p['ID']]);
			$args[0] = $stmt->fetch(PDO::FETCH_ASSOC)['rank'];
			$globalSelectedId = (int) $p['ID'];
		}
		$args[0] = (int) ($args[0] ?? 0) - ((int) ($args[2] ?? 0) + 1);
		if ($args[0] < 0)
			$args[0] = 0;
		$ret[] = "Ranklistplayerglobal.r:" . sf_build_global_player_halloffame_list(
			sf_fetch_player_halloffame_rows($db, (int) $args[0], 30),
			(int) $args[0],
			sf_halloffame_server_label()
		);
		// ★ SAG PANEL (portre / lonca / ekipman) — YEREL Hall of Fame ile AYNI paketler.
		//   Bunlar gonderilmezse liste dolu gelir ama secilen oyuncunun karti BOS kalir
		//   (kullanici bildirimi, D-80).
		if ($globalSelectedId > 0 && isset($GLOBALS['playerID']) && (int) $GLOBALS['playerID'] > 0) {
			$globalViewer = new Account(null, null, false, false);
			$globalSelectedData = sf_fetch_player_profile_row($db, $globalSelectedId);
			if ($globalSelectedData) {
				foreach (sf_build_other_player_preview_packets($db, $globalViewer, $globalSelectedData, ['fortressRank' => -1, 'soldierAdvice' => 1, 'includeCompat' => true]) as $packet) {
					$ret[] = $packet;
				}
				$ret[] = "b";
			}
		}
		$ret[] = "Success:";
		break;
	// ── LATEST FIGHT dugmesi ──────────────────────────────────────────────────
	// `GlobalHallOfFameScreen_OnWatchLatestFightClicked` (wasm 101163) sekmeye gore
	// `GetLastPlayerFightGlobalRequest` / `GetLastGroupFightGlobalRequest` gonderiyor.
	// Parametreler (metadata): { PlayerID|GuildID, ServerName }.
	// ⚠️ `PlayerID` gercek DB id'si DEGIL — global satirda id YOK; `ParseRankingEntry`
	//    element[0]'i (SIRA) id olarak saklıyor. Bu yuzden once sira → oyuncu cozulur.
	// Yanit bicimi yerel "combat log izle" ile ayni: kayitli log + battlereward.
	case 'getlastplayerfightglobal':
		$lastFightRank = max(1, (int) ($args[0] ?? 0));
		$lfRow = $db->prepare("SELECT ID FROM players FORCE INDEX(honor) WHERE honor >= 0
			ORDER BY honor DESC, ID DESC LIMIT " . ($lastFightRank - 1) . ", 1");
		$lfRow->execute();
		$lfTarget = (int) ($lfRow->fetchColumn() ?: 0);
		if ($lfTarget <= 0)
			exit('&Error:player not found');
		$lfLog = $db->prepare("SELECT log, endlog FROM playerfightlogs
			WHERE attacker = :pid ORDER BY time DESC, ID DESC LIMIT 1");
		$lfLog->execute([':pid' => $lfTarget]);
		$lfFetch = $lfLog->fetch(PDO::FETCH_ASSOC);
		if (!$lfFetch)
			exit('&Error:no fight found');
		$ret[] = $lfFetch['log'];
		$ret[] = "Success:";
		$lfEnd = explode('/', (string) $lfFetch['endlog']);
		$lfReward = array_fill(0, 21, 0);
		$lfReward[0] = isset($lfEnd[1]) ? (int) $lfEnd[1] : 0;
		$lfReward[5] = isset($lfEnd[2]) ? (int) $lfEnd[2] : 0;
		$ret[] = 'fightresult.battlereward:' . join('/', $lfReward) . "/";
		break;
	case 'getlastgroupfightglobal':
		$lastFightRank = max(1, (int) ($args[0] ?? 0));
		$lfRow = $db->prepare("SELECT ID FROM guilds FORCE INDEX(honor) WHERE honor >= 0
			ORDER BY honor DESC, ID DESC LIMIT " . ($lastFightRank - 1) . ", 1");
		$lfRow->execute();
		$lfTarget = (int) ($lfRow->fetchColumn() ?: 0);
		if ($lfTarget <= 0)
			exit('&Error:group not found');
		$lfLog = $db->prepare("SELECT log, endLog FROM guildfightlogs
			WHERE guildAttacker = :gid OR guildDefender = :gid2 ORDER BY ID DESC LIMIT 1");
		$lfLog->execute([':gid' => $lfTarget, ':gid2' => $lfTarget]);
		$lfFetch = $lfLog->fetch(PDO::FETCH_ASSOC);
		if (!$lfFetch)
			exit('&Error:no fight found');
		$ret[] = $lfFetch['log'];
		$ret[] = "Success:";
		break;
	case 'groupgethalloffameglobal':
		if (strlen((string) ($args[1] ?? '')) > 2) {
			$qry = $db->prepare('SELECT ID, honor FROM guilds WHERE name = :name');
			$qry->bindParam(':name', $args[1]);
			$qry->execute();
			if ($qry->rowCount() == 0)
				exit('&Error:group not found');
			$p = $qry->fetch(PDO::FETCH_ASSOC);
			$stmt = $db->prepare('SELECT Count(*) as `rank` FROM guilds WHERE honor > :honor OR (honor = :honor2 AND ID > :id)');
			$stmt->execute([':honor' => $p['honor'], ':honor2' => $p['honor'], ':id' => $p['ID']]);
			$args[0] = $stmt->fetch(PDO::FETCH_ASSOC)['rank'];
		}
		$args[0] = (int) ($args[0] ?? 0) - ((int) ($args[2] ?? 0) + 1);
		if ($args[0] < 0)
			$args[0] = 0;
		$ret[] = "ranklistgroupglobal.r:" . sf_build_global_guild_halloffame_list(
			sf_fetch_guild_halloffame_rows($db, (int) $args[0], 30),
			(int) $args[0],
			sf_halloffame_server_label()
		);
		$ret[] = "Success:";
		break;
	case 'groupgethalloffame':
		if (strlen((string) ($args[1] ?? '')) > 2) {
			$qry = $db->prepare('SELECT ID, honor FROM guilds WHERE name = :name');
			$qry->bindParam(':name', $args[1]);
			$qry->execute();
			if ($qry->rowCount() == 0)
				exit('&Error:group not found');
			$p = $qry->fetch(PDO::FETCH_ASSOC);
			$stmt = $db->prepare('SELECT Count(*) as `rank` FROM guilds WHERE honor > :honor OR (honor = :honor2 AND ID > :id)');
			$stmt->execute([':honor' => $p['honor'], ':honor2' => $p['honor'], ':id' => $p['ID']]);
			$args[0] = $stmt->fetch(PDO::FETCH_ASSOC)['rank'];
			// var_dump($args[0]);
		}
		$args[0] = (int) ($args[0] ?? 0) - ((int) ($args[2] ?? 0) + 1);
		if ($args[0] < 0)
			$args[0] = 0;
		//SELECT guilds.*, count(players.guild) AS membercount FROM guilds LEFT JOIN players ON guilds.ID = players.guild GROUP BY guild ORDER BY membercount DESC LIMIT 15;
		$qry = $db->prepare("SELECT guilds.ID as gID, guilds.name, GROUP_CONCAT(players.name ORDER BY guild_rank) AS leader, Count(*) AS membercount, guilds.honor, '0' FROM guilds FORCE INDEX(honor) LEFT JOIN players ON guilds.ID = players.guild WHERE guilds.honor >= 0 GROUP BY players.guild 
			ORDER BY guilds.honor DESC, guilds.ID DESC LIMIT :f, 30");
		$qry->bindParam(':f', $args[0], PDO::PARAM_INT);
		$qry->execute();
		$guilds = $qry->fetchAll(PDO::FETCH_ASSOC);
		$list = [];
		$rank = $args[0] + 1;
		// for($i = 0; $i < count($guilds); $i++) {
		// 	var_dump($guilds[$i]);
		// 	// $list[] = "$rank,$guilds[$i]"
		// }
		foreach ($guilds as $g) {
			$g['leader'] = explode(',', $g['leader'])[0];
			$list[] = "$rank,$g[name],$g[leader],$g[membercount],$g[honor],0";
			$rank++;
		}
		//rank, name, leader, memberc, honor, fightstatus
		// ranklistgroup.r:1,Asgard United,guzii,50,37728,0;
		$ret[] = 'ranklistgroup.r:' . join(';', $list);
		if (isset($GLOBALS['playerID']) && (int) $GLOBALS['playerID'] > 0) {
			$hAcc = new Account(null, null, false, false);
			ensureHellevatorSchema($db);
			appendHellevatorStatePackets($db, $ret, $hAcc->data, (int) $GLOBALS["CURRTIME"]);
			appendDotStatePackets($db, $ret, $hAcc->data, (int) $GLOBALS["CURRTIME"]);
			appendHellevatorRankingPackets($db, $ret, $hAcc->data, $args);
		}
		$ret[] = "Success:";
		break;
	case 'playergethalloffame':
		$hallAcc = null;
		$selectedPlayerId = 0;
		$selectedPlayerRank = 0;
		$viewerPlayerRank = 0;
		$specialArenaMode = isset($GLOBALS['playerID']) && (int) $GLOBALS['playerID'] > 0 && (int) ($args[0] ?? 0) < 0 && strlen(trim((string) ($args[1] ?? ''))) <= 2;
		if ($specialArenaMode) {
			$hallAcc = new Account(null, null, false, false);
			$viewerPlayerRank = sf_get_player_honor_rank($db, (int) $hallAcc->data['ID'], (int) $hallAcc->data['honor']);
			$uw = new Underworld((int) $hallAcc->data['ID']);
			if ($uw->haveIt && (int) $uw->data['gate'] > 0 && (int) $uw->data['lured'] < (int) $uw->data['gate']) {
				$selectedPlayerId = sf_pick_underworld_opponent($db, (int) $hallAcc->data['ID'], (int) $hallAcc->data['lvl'], (int) $uw->data['uwhonor']);
			}
			if ($selectedPlayerId <= 0) {
				foreach (['arena_nme1', 'arena_nme2', 'arena_nme3'] as $arenaKey) {
					$candidateId = (int) ($hallAcc->data[$arenaKey] ?? 0);
					if ($candidateId > 0 && $candidateId !== (int) $hallAcc->data['ID']) {
						$selectedPlayerId = $candidateId;
						break;
					}
				}
			}
			if ($selectedPlayerId > 0) {
				$selectedRow = $db->prepare('SELECT honor FROM players WHERE ID = :id LIMIT 1');
				$selectedRow->bindValue(':id', $selectedPlayerId, PDO::PARAM_INT);
				$selectedRow->execute();
				$selectedHonor = $selectedRow->fetchColumn();
				if ($selectedHonor !== false) {
					$selectedPlayerRank = sf_get_player_honor_rank($db, $selectedPlayerId, (int) $selectedHonor);
				}
			}
			if ($selectedPlayerRank > 0) {
				$args[0] = max(0, $selectedPlayerRank - 16);
			}
		}
		if (strlen((string) ($args[1] ?? '')) > 2) {
			$args[1] = Account::formatUser($args[1]);
			$qry = $db->prepare('SELECT ID, honor FROM players WHERE name = :name');
			$qry->bindParam(':name', $args[1]);
			$qry->execute();
			if ($qry->rowCount() == 0)
				exit('&Error:player not found');
			$p = $qry->fetch(PDO::FETCH_ASSOC);
			$stmt = $db->prepare('SELECT Count(*) as `rank` FROM players WHERE (honor > :honor OR (honor = :honor2 AND ID > :id))');
			$stmt->execute([':honor' => $p['honor'], ':honor2' => $p['honor'], ':id' => $p['ID']]);
			$args[0] = $stmt->fetch(PDO::FETCH_ASSOC)['rank'];
			$selectedPlayerId = (int) $p['ID'];
			$selectedPlayerRank = ((int) $args[0]) + 1;
		}
		if (!$specialArenaMode || $selectedPlayerRank <= 0) {
			$args[0] = (int) ($args[0] ?? 0) - ((int) ($args[2] ?? 0) + 1);
			if ($args[0] < 0)
				$args[0] = 0;
		}
		$players = sf_fetch_player_halloffame_rows($db, (int) $args[0], 30);
		if ($specialArenaMode && $selectedPlayerId <= 0 && $hallAcc instanceof Account) {
			foreach ($players as $i => $playerRow) {
				if ((int) $playerRow['ID'] === (int) $hallAcc->data['ID']) {
					continue;
				}
				$selectedPlayerId = (int) $playerRow['ID'];
				$selectedPlayerRank = ((int) $args[0]) + $i + 1;
				break;
			}
		}
		$ret[] = "Ranklistplayer.r:" . sf_build_player_halloffame_list($players, (int) $args[0]);
		if ($selectedPlayerRank > 0) {
			$ret[] = "Arenarank:" . $selectedPlayerRank;
			if ($viewerPlayerRank <= 0 && isset($GLOBALS['playerID']) && (int) $GLOBALS['playerID'] > 0) {
				if (!($hallAcc instanceof Account)) {
					$hallAcc = new Account(null, null, false, false);
				}
				$viewerPlayerRank = sf_get_player_honor_rank($db, (int) $hallAcc->data['ID'], (int) $hallAcc->data['honor']);
			}
			$ret[] = "ranklistplayerposition:" . ($viewerPlayerRank > 0 ? ($viewerPlayerRank - $selectedPlayerRank) : 0);
		}
		if ($selectedPlayerId > 0 && isset($GLOBALS['playerID']) && (int) $GLOBALS['playerID'] > 0) {
			if (!($hallAcc instanceof Account)) {
				$hallAcc = new Account(null, null, false, false);
			}
			$selectedPlayerData = sf_fetch_player_profile_row($db, $selectedPlayerId);
			if ($selectedPlayerData) {
				foreach (sf_build_other_player_preview_packets($db, $hallAcc, $selectedPlayerData, ['fortressRank' => -1, 'soldierAdvice' => 1, 'includeCompat' => true]) as $packet) {
					$ret[] = $packet;
				}
				$ret[] = "b";
			}
		}
		sf_append_underworld_halloffame_packets($ret, sf_build_underworld_halloffame_list($db, sf_resolve_underworld_halloffame_offset($db, $args)));
		if (isset($GLOBALS['playerID']) && (int) $GLOBALS['playerID'] > 0) {
			$hAcc = ($hallAcc instanceof Account) ? $hallAcc : new Account(null, null, false, false);
			ensureHellevatorSchema($db);
			appendHellevatorStatePackets($db, $ret, $hAcc->data, (int) $GLOBALS["CURRTIME"]);
			appendDotStatePackets($db, $ret, $hAcc->data, (int) $GLOBALS["CURRTIME"]);
			appendHellevatorRankingPackets($db, $ret, $hAcc->data, $args);
		}
		$ret[] = "Success:";
		break;
	case 'playerlookat':
		$acc = new Account(null, null, false, false);
		$args[0] = $acc::formatUser($args[0]);
		// Other player data - Fortress data by Greg
		if ($args[0] == "?") {
			$qry = $db->prepare("SELECT players.*, guilds.portal AS guild_portal, guilds.name AS gname FROM players LEFT join guilds ON players.guild = guilds.ID WHERE players.ID = (SELECT enemyid FROM fortress WHERE owner = :pid)");
			$qry->execute([':pid' => $playerID]);
		} else if (is_numeric($args[0])) {
			$qry = $db->prepare("SELECT players.*, guilds.portal AS guild_portal, guilds.name AS gname FROM players LEFT join guilds ON players.guild = guilds.ID WHERE players.ID = :aid");
			$qry->execute([':aid' => $args[0]]);
		} else {
			$qry = $db->prepare("SELECT players.*, guilds.portal AS guild_portal, guilds.name AS gname FROM players LEFT JOIN guilds ON players.guild = guilds.ID WHERE players.name = :name");
			$qry->execute([':name' => $args[0]]);
		}
		if ($qry->rowCount() <= 0)
			exit('&Error:player not found');
		$playerData = $qry->fetch(PDO::FETCH_ASSOC);
		foreach (sf_build_other_player_preview_packets($db, $acc, $playerData, ['fortressRank' => 0, 'soldierAdvice' => 0, 'includeCompat' => true]) as $packet) {
			$ret[] = $packet;
		}
		$ret[] = "b"; // Hey Beter
		$ret[] = "fortresspricereroll:" . $acc->fortressRerollPrice(); // Reroll price
		$ret[] = "success:";
		break;
	case 'playerpollscrapbook':
		// This case seems to be called by client for scrapbook updates
		// We should respond with current data, but NOT trigger animations blindly!
		$stmt = $db->prepare("SELECT album, album_data FROM players WHERE ID = :id");
		$stmt->execute([':id' => $playerID]);
		$albumRow = $stmt->fetch(PDO::FETCH_ASSOC);
		$albumData = $albumRow['album'];
		$albumDataContent = $albumRow['album_data'];

		// Respond with just the success and data, NO animations
		// Animations are handled by handleContextualUpdates (Global Poll)
		$ret[] = "scrapbook.r:$albumDataContent";
		// Restore potentially needed data for rendering the book
		$ret[] = "achievement(208):" . implode("/", $acc->achievments->getText());
		// Legendary scrapbook AYRI bir bitfield (48 bayt/384 bit) — scrapbook.r'ın içinde DEĞİL.
		// Eskiden burası BOŞ gidiyordu → Legendary sayfası hep boştu (kullanıcı bildirdi).
		$ret[] = "legendaries.r:" . sf_leg_album_payload($db, (int) $playerID);

		$ret[] = "success:";
		break;
	case 'playerscrapbookcorrupt':
		//if scrapbook count in player data and count from data don't match, client calls this
		//arg0 clients count from album data
		$ret[] = "Success:";
		$stmt = $db->prepare("SELECT album_data FROM players WHERE ID = :id");
		$stmt->execute([':id' => $playerID]);
		$albumData = $stmt->fetch(PDO::FETCH_ASSOC)['album_data'];
		$ret[] = "scrapbook.r:$albumData";
		break;
	case 'playeradventurestart':
		//arg 0 = quest
		$acc = new Account(null, null, false, false);
		// Warn if inventory is full - Jack
		if (($freeSlot = $acc->getFreeBackpackSlot()) === false && $args[1] == 0)
			exit("&Error:your backpack is full");
		$acc->questStart(intval($args[0]));
		$ret[] = "Success:";
		$ret[] = "ownplayersave.playerSave:" . $acc->getPlayerSave();
		$ret[] = "timestamp:" . $GLOBALS["CURRTIME"];
		break;
	case 'playeradventurestop':
		$acc = new Account(null, null, false, false);
		$acc->questStop();
		$ret[] = "Success:";
		$ret[] = "ownplayersave.playerSave:" . $acc->getPlayerSave();
		$ret[] = "timestamp:" . $GLOBALS["CURRTIME"];
		break;
	case 'playeradventurefinished':
		$acc = new Account(null, null, false, true);
		$fightlog = []; // Save quest fight by Jack
		// Fix by Greg
		if ($acc->data['status_extra'] == 0)
			exit("&Error:no quest atm");
		if ($acc->data['status'] != 2)
			exit("&Error:no quest atm");
		//see if skipped, take mushrooms
		if ($acc->data['status_time'] > $GLOBALS["CURRTIME"] && (($acc->data['mush'] <= 0 && $args[0] != "2")))
			exit('&Error:need more coins');
		else if ($acc->data['status_time'] > $GLOBALS["CURRTIME"] && (($acc->data['hourglass'] <= 0 && $args[0] == "2")))
			exit("&Error:malformed response");
		$monsterID = ($acc->data['quest_exp' . $acc->data['status_extra']] % 163) + 1;
		$questMonsterBalanceMode = strtolower((string) ($GLOBALS['questMonsterBalanceMode'] ?? 'dynamic'));

		if ($questMonsterBalanceMode === 'legacy') {
			// Legacy quest monster generation (old behavior for testing).
			$equipStats = $acc->getEquipStats();
			$w = $acc->data['wit'] + $equipStats['wit'];
			$dmg_min = round($w / 14);
			$dmg_max = round($w / 12);
			$hp = round(($w / 10) * 4 * ($acc->data['lvl'] + 1));

			$str = ($acc->data['str'] / 2);
			$dex = ($acc->data['dex'] / 2);
			$intel = ($acc->data['intel'] / 2);
			$wit = ($acc->data['wit'] / 2);
			$luck = ($acc->data['luck'] / 2);
		} else {
			$questSlot = (int) $acc->data['status_extra'];
			$questDuration = max(300, (int) $acc->data['quest_dur' . $questSlot]);
			$questTier = max(1, min(4, (int) round($questDuration / 300)));
			$questScales = [
				1 => ['dmg' => 0.74, 'hp' => 0.82, 'stat' => 0.80],
				2 => ['dmg' => 0.84, 'hp' => 0.92, 'stat' => 0.90],
				3 => ['dmg' => 0.94, 'hp' => 1.02, 'stat' => 0.98],
				4 => ['dmg' => 1.04, 'hp' => 1.12, 'stat' => 1.06]
			];
			$scale = $questScales[$questTier];
			// Keep quest fights varied, but avoid sharp negative streaks.
			$variance = ((($monsterID * 73) % 7) - 4) / 100;
			$dmgScale = $scale['dmg'] * (1 + $variance);
			$hpScale = $scale['hp'] * (1 + $variance);
			$statScale = $scale['stat'] * (1 + $variance);

			$playerStats = $acc->getTotalStats();

			$dmg_min = max(1, (int) round($acc->dmg_min * $dmgScale));
			$dmg_max = max($dmg_min + 1, (int) round($acc->dmg_max * $dmgScale));
			$hp = max(10, (int) round($acc->maxHp * $hpScale));

			$str = max(1, (int) round($playerStats['str'] * $statScale));
			$dex = max(1, (int) round($playerStats['dex'] * $statScale));
			$intel = max(1, (int) round($playerStats['int'] * $statScale));
			$wit = max(1, (int) round($playerStats['wit'] * $statScale));
			$luck = max(1, (int) round($playerStats['luck'] * $statScale));
		}

		/* No artificial win/loss percentage. The fight result now comes solely
		   from the real Simulation using player stats, equipment, class mechanics,
		   quest duration tier and combat RNG. */
		$monsterClass = rand(1, 11);

		$monster = new Monster($acc->data['lvl'], $monsterClass, $str, $dex, $intel, $wit, $luck, $dmg_min, $dmg_max, $hp, 1, -$monsterID, 1, 10);
		$bg = $acc->questBackground($acc->data['quest_exp' . $acc->data['status_extra']]);
		$fightlog[] = "fightheader.fighters:1/0/0/" . $bg . "/0/" . $acc->getFightHeader() . $monster->getFightHeader();
		$simulation = new Simulation($acc, $monster);
		$simulation->simulate();
		$win = $simulation->winnerID == $acc->data['ID'];
		$fightlog[] = "fight.r:" . $simulation->fightLog;
		$fightlog[] = "winnerid:" . $simulation->winnerID;
		$fightlog = join('&', $fightlog);
		$ret[] = $fightlog;
		$battleReward = $acc->questFinish($win, $monsterID, $args[0]); // Finish quest
		$ret[] = "fightresult.battlereward:" . $battleReward;
		$ret[] = "Success:";

		if (isset($RENEW))
			$acc = new Account(null, null, false, true);

		// Initial daily quest if doesn't exist or corrupted
		if (($acc->data["dq_type"] == 0 || $acc->data["dq_outof"] == 0) && (int) $acc->data["claim_dq"] == 0) {

			// User requested types: 1, 6, 7, 8, 11-15, 16, 18, 19, 20, 24
			$possible_types = [1, 6, 7, 8, 11, 12, 13, 14, 15, 24]; // Base types
			$lvl = (int) $acc->data['lvl'];

			if ($lvl >= 25) {
				$possible_types[] = 19;
			} // Gem Mine (19)
			if ($lvl >= 75) {
				$possible_types[] = 18;
				$possible_types[] = 20;
			} // Dungeon/Pet (18), Feed (20)
			if ($lvl >= 90) {
				$possible_types[] = 16;
			} // Dismantle (16)

			// Level aware reward — tek kaynak: sf_daily_quest_reward()  (N4f)
			$dq_reward = sf_daily_quest_reward((int) $lvl);

			$dq_type = $possible_types[array_rand($possible_types)];
			$dq_outof = 1;

			switch ($dq_type) {
				case 1:
					$dq_outof = 10;
					break; // Win 10 arena fights
				case 6:
					$dq_outof = rand(5, 20);
					break; // Adventures
				case 7:
					$dq_outof = 10;
					break; // Drink Beer
				case 8:
					$dq_outof = rand(5, 20);
					break; // Wheel of Fortune
				case 11:
				case 12:
				case 13:
				case 14:
				case 15:
					$dq_outof = rand(5, 20);
					break; // Attributes
				case 16:
					$dq_outof = 5;
					break; // Dismantle Item
				case 18:
					$dq_outof = 10;
					break; // Dungeon/Pet Fights
				case 19:
					$dq_outof = 10;
					break; // Gem Mine
				case 20:
					$dq_outof = rand(3, 9);
					break; // Feed Pets
				case 24:
					$dq_outof = 5;
					break; // Gambler
				default:
					$dq_outof = 1;
					break;
			}

			$stmt = $db->prepare("UPDATE players SET dq_type = :type, dq_outof = :outof, dq_current = 0, dq_reward = :reward, claim_dq = 0 WHERE ID = :id");
			$stmt->execute([':type' => $dq_type, ':outof' => $dq_outof, ':reward' => $dq_reward, ':id' => (int) $acc->data['ID']]);
			$acc->data["dq_type"] = $dq_type;
			$acc->data["dq_outof"] = $dq_outof;
			$acc->data["dq_current"] = 0;
			$acc->data["dq_reward"] = $dq_reward;
			$acc->data["claim_dq"] = 0;
		}
		$ret[] = "ownplayersave.playerSave:" . $acc->getPlayerSave();
		$ret[] = "timestamp:" . $GLOBALS["CURRTIME"];
		if (($fortressBackpackSize = $acc->getFortressBackpackSize()) > 0)
			$ret[] = "fortresschest.item(" . $fortressBackpackSize . "):" . $acc->getFortressBackpackSave();

		// ACHIEVEMENT CHECK
		if (isset($acc) && $acc instanceof Account) {
			foreach ($acc->handleContextualUpdates() as $r)
				$ret[] = $r;
		}

		break;
	case 'playercollectdailyquest':

		$acc = new Account(null, null, false, true);

		// Check if quest is completed and not yet claimed
		if (
			$acc->data["dq_type"] > 0 &&
			$acc->data["dq_outof"] > 0 &&
			$acc->data["dq_current"] >= $acc->data["dq_outof"]
		) {

			// ★ N4f — odul CLAIM aninda guncel seviyeye gore YENIDEN hesaplanir.
			//   Sebep: DB'de duran `dq_reward` eski (dogrusal) formulle yazilmis
			//   olabilir; o degeri odemek duzeltmeyi etkisiz birakirdi. Atama
			//   yerleri de ayni fonksiyonu kullandigi icin normalde ekranda yazan
			//   (playerSave[614]) ile verilen AYNIDIR; yalniz gorev alindiktan
			//   sonra seviye atlanmissa guncel (daha yuksek) seviye esas alinir.
			$dqReward = sf_daily_quest_reward((int) $acc->data['lvl']);

			// Grant EXP
			$acc->addExp($dqReward);

			// Reset Quest Data AND Set Claim Flag
			$stmt = $db->prepare("
            UPDATE players SET
                dq_type = 0,
                dq_current = 0,
                dq_outof = 0,
                dq_reward = 0,
                claim_dq = 1,
                exp = :exp,
                lvl = :lvl
            WHERE ID = :id
        ");
			$stmt->execute([
				':exp' => $acc->data['exp'],
				':lvl' => $acc->data['lvl'],
				':id' => $acc->data['ID']
			]);

			// Update Local Data
			$acc->data["dq_type"] = 0;
			$acc->data["dq_current"] = 0;
			$acc->data["dq_outof"] = 0;
			$acc->data["dq_reward"] = 0;
			$acc->data["claim_dq"] = 1;

			// Achievement 65 counter: completed daily quests.
			$meta = sf_get_account_achi_meta($acc);
			$meta['daily_quests_completed'] = max(0, (int) ($meta['daily_quests_completed'] ?? 0)) + 1;
			sf_set_account_achi_meta($acc, $meta);
			sf_save_account_achi_data($acc);

		} else {
			exit("&Error:Daily Quest nicht erfÃ¼llt oder bereits eingesammelt");
		}

		$ret[] = "Success:";
		$ret[] = "ownplayersave.playerSave:" . $acc->getPlayerSave();

		// ACHIEVEMENT CHECK
		if (isset($acc) && $acc instanceof Account) {
			foreach ($acc->handleContextualUpdates() as $r)
				$ret[] = $r;
		}
		break;

	case 'playerworkstart':
		$hours = $args[0];

		if (!is_numeric($hours) || $hours < 1 || $hours > 10)
			exit;

		$acc = new Account(null, null, false, false);

		if ($acc->data['status'] != 0)
			exit('&error:invalid status');

		$statusTime = $CURRTIME + 3600 * $hours;
		$workStart = $CURRTIME;

		$qry = $db->prepare('UPDATE players 
		SET status = 1, status_time = :statusTime, status_extra = :hours, quest_start = :workStart 
		WHERE ID = :pid AND status = 0');
		$qry->bindParam(':statusTime', $statusTime, PDO::PARAM_INT);
		$qry->bindParam(':hours', $hours, PDO::PARAM_INT);
		$qry->bindParam(':workStart', $workStart, PDO::PARAM_INT);
		$qry->bindParam(':pid', $playerID, PDO::PARAM_INT);
		$qry->execute();
		if ($qry->rowCount() !== 1) sf_ac_abort('rejected', '&error:invalid status');

		$ret[] = 'Success:';
		$acc = new Account(null, null, false, false);
		$ret[] = 'ownplayersave.playerSave:' . $acc->getPlayerSave();
		break;

	case 'playerworkstop':
		$qry = $db->prepare('UPDATE players 
		SET status = 0, status_extra = 0, status_time = 0, quest_start = 0 
		WHERE ID = :pid');
		$qry->bindParam(':pid', $playerID, PDO::PARAM_INT);
		$qry->execute();

		$ret[] = 'Success:';
		$acc = new Account(null, null, false, false);
		$ret[] = 'ownplayersave.playerSave:' . $acc->getPlayerSave();
		break;

	case 'playerworkfinished':
		$acc = new Account(null, null, false, false);

		if ($acc->data['status'] != 1)
			exit('&error:invalid status');

		if ($acc->data['status_time'] > $CURRTIME)
			exit('&error:invalid status');

		// ★ God Mayhem `cityguard_gold` — City Guard (nöbet) altını.
		$reward = Account::getWagesPerHour($acc->data['lvl']) * $acc->data['status_extra'];
		$reward = (int) round($reward * gm_mult($acc->data, 'cityguard_gold'));

		$acc->data['silver'] += $reward;

		$qry = $db->prepare('UPDATE players 
		SET workedhours = workedhours + :workedhours,
			status = 0,
			status_extra = 0,
			status_time = 0,
			quest_start = 0,
			silver = silver + :silver
		WHERE ID = :pid AND status = 1 AND status_time <= :now');
		$qry->bindParam(':workedhours', $acc->data['status_extra'], PDO::PARAM_INT);
		$qry->bindParam(':silver', $reward, PDO::PARAM_INT);
		$qry->bindParam(':pid', $playerID, PDO::PARAM_INT);
		$qry->bindParam(':now', $CURRTIME, PDO::PARAM_INT);
		$qry->execute();
		if ($qry->rowCount() !== 1) sf_ac_abort('rejected', '&error:invalid status');

		$ret[] = 'Success:';
		$ret[] = 'workreward:' . $reward;
		$acc = new Account(null, null, false, false);
		$ret[] = 'ownplayersave.playerSave:' . $acc->getPlayerSave();
		break;
	case 'playeritemmovemultiple':
		$acc = new Account(null, null, true, false);
		for ($index = 0; $index < count($args); $index++) $args[$index] = intval($args[$index]);
		if (!dotHandleTempItemMove($db, $acc, $args, $CURRTIME, $ret, true)) {
			$ret[] = 'error:unsupported multiple item source';
		}
		break;
	case 'playeritemmove':
		$class = new Account(null, null, false, false);
		$class = $class->data['class'];
		for ($index = 0; $index < count($args); $index++) {
			$args[$index] = intval($args[$index]);
		}
		if ((int) ($args[0] ?? 0) === 401) {
			$acc = new Account(null, null, true, false);
			dotHandleTempItemMove($db, $acc, $args, $CURRTIME, $ret, false);
			break;
		}
		if ($class != 4) {
			if ($args[0] == 1 && $args[2] == 1)
				exit("Success:");
		}
		if ($args[0] == 4 && $args[2] == 4)
			exit("Success:");
		if ($args[0] == 3 && $args[2] == 3)
			exit("Success:");
		// Assassin move equipped swords - Fix
		if ($args[0] == 1 && $args[2] == 1 && $class == 4) {
			if ($args[1] != 9 && $args[1] != 10 && $args[3] != 9 && $args[3] != 10)
				exit("Success:");
		}
		if ($args[0] == 1 && $args[2] == 12)
			exit('&Error:you cannot sell from here');
		if ($args[2] == 3 || $args[2] == 4)
			if ($args[0] == 1)
				exit('&Error:you cannot sell from here');
		$itemBought = false;
		//if source shops, load album
		if ($args[0] == 3 || $args[0] == 4)
			$itemBought = true;
		$acc = new Account(null, null, true, $itemBought);
		$acc->moveItem($args);
		$bufferedPackets = [];
		if (!empty($acc->contextualResponseBuffer) && is_array($acc->contextualResponseBuffer)) {
			$bufferedPackets = $acc->contextualResponseBuffer;
			$acc->contextualResponseBuffer = [];
		}
		// Re-load from DB to avoid stale in-memory equipment state (notably weapon/ability visuals).
		$acc = new Account(null, null, true, true);
		$ret[] = "ownplayersave.playerSave:" . $acc->getPlayerSave();
		/* ★★ "i have to reset to see what i bought for bert, kunigunde" (2026-08-09)
		   Bert / Mark / Kunigunde = KULE REFAKATCILERI (copycat), dukkanci degil
		   (istemci: `card_popup_towergoto1` = "Barbaric Bert",
		    `card_popup_towergoto3` = "Clever Kunigunde").
		   Refakatci ekipmani `ownplayersave` icinde DEGIL, ayri `owntower.towerSave`
		   paketinde tasiniyor. `Account::moveItem()` bu paketi yalnizca ENVANTER ICI
		   tasima dalinda gonderiyordu; DUKKANDAN DOGRUDAN refakatciye alim
		   (`$args[0]` 3/4 → `$args[2]` 101..103) dalinda gonderilmiyordu.
		   Sonuc: sunucu DB'yi doğru yaziyor ama istemci haberi almadigi icin esya
		   ancak yeniden giriste goruluyordu — bildirilen belirti tam olarak bu.
		   Cozum: tasima/alim ne yoldan olursa olsun, kaynak ya da hedef refakatci
		   yuvasiysa TAZE hesaptan tower save gonder.
		   ⚠️ Yineleme kontrolu `$ret` UZERINDE yapiliyor, `$bufferedPackets` uzerinde
		      DEGIL: `moveItem()` bu paketi `$GLOBALS['ret']`'e DOGRUDAN itiyor
		      (contextualResponseBuffer'a degil), yani envanter-ici tasimada zaten
		      listede olur. Iki kez gondermek istemcide yanlis duruma yol acabilir. */
		$__ccTouched = in_array((int) $args[0], [101, 102, 103], true)
			|| in_array((int) ($args[2] ?? 0), [101, 102, 103], true);
		if ($__ccTouched && $acc->hasTower()) {
			$__alreadySent = false;
			foreach ($ret as $pkt) {
				if (strncmp((string) $pkt, 'owntower.towerSave:', 19) === 0) { $__alreadySent = true; break; }
			}
			if (!$__alreadySent) {
				$ret[] = "owntower.towerSave:" . $acc->getTowerSave();
			}
		}
		foreach ($bufferedPackets as $pkt) {
			$ret[] = $pkt;
		}
		if (($fortressBackpackSize = $acc->getFortressBackpackSize()) > 0)
			$ret[] = "fortresschest.item(" . $fortressBackpackSize . "):" . $acc->getFortressBackpackSave();
		$ret[] = "timestamp:" . $GLOBALS["CURRTIME"];
		$ret[] = "Success:";
		// ACHIEVEMENT CHECK
		if (isset($acc) && $acc instanceof Account) {
			foreach ($acc->handleContextualUpdates() as $r)
				$ret[] = $r;
		}
		if ($acc->hasDollUnlocked())
			foreach ($acc->getDollResponsePackets() as $packet)
				$ret[] = $packet;
		break;
	case 'playersmithswaprunes':
		/* ⛔ BU ACT SUNUCUDA HİÇ KARŞILANMIYORDU. Kullanıcı bildirdi: *"Swap Runes
		   sistemi hiç çalışmıyor, mantar harcamıyor, rune değiştirmiyor."*
		   Ölçüm: `sf_anticheat_requests`'te act 2 kez gelmiş (`outcome=ok`, çünkü
		   `default` dalı sessizce geçiyor), `req.php`'de `case` YOKTU.

		   ★ TEL BİÇİMİ ölçüldü, tahmin değil — kayıttaki argümanlar: `["1","4","1","2"]`
		     yani `playeritemmove` ile AYNI düzen: (kaynakTür, kaynakYuva, hedefTür,
		     hedefYuva). Tür 1 = kuşanılmış. Bu yüzden aynı çözümleyiciler
		     (`Item::getItemSlot` + `getItemAtSlot`) kullanılıyor.

		   ⚠️ MANTAR DÜŞÜMÜ ATOMİK: koşullu UPDATE + `rowCount()` (binek satın alma
		      dalındaki desenin aynısı). "Önce oku, sonra çıkar" yapısaydı eşzamanlı
		      iki istek bakiyeyi eksiye indirebilirdi — kale reroll'unda tam bu hata
		      vardı (D-231).
		   ⚠️ İŞLEM (transaction): mantar düşüp eşya yazımı patlarsa oyuncu parasını
		      boşa vermiş olurdu. İkisi tek işlemde. */
		$acc = new Account(null, null, false, false);
		$__runeCost = max(0, (int) ($GLOBALS['rune_swap_cost_mush'] ?? 20));

		$__srcType = (int) ($args[0] ?? 0); $__dstType = (int) ($args[2] ?? 0);
		$__srcSlot = Item::getItemSlot($__srcType, (int) ($args[1] ?? 0));
		$__dstSlot = Item::getItemSlot($__dstType, (int) ($args[3] ?? 0));
		$__srcItem = $acc->getItemAtSlot($__srcType, $__srcSlot);
		$__dstItem = $acc->getItemAtSlot($__dstType, $__dstSlot);
		if (!is_object($__srcItem) || !is_object($__dstItem)) {
			exit('&Error:item not found');
		}
		$__srcRaw = $__srcItem->raw;
		$__dstRaw = $__dstItem->raw;
		if ((int) $__srcRaw['ID'] === (int) $__dstRaw['ID']) {
			exit('&Error:item not found');   // aynı eşya seçilmiş
		}

		/* Doğrulama ÖNCE — reddedilen istekte mantar ALINMAZ. */
		$__swapRes = Item::swapRunes($__srcRaw, $__dstRaw);
		if ($__swapRes !== true) {
			exit('&Error:' . (string) $__swapRes);
		}

		$db->beginTransaction();
		try {
			$__mushStmt = $db->prepare(
				'UPDATE players SET mush = mush - :c WHERE ID = :id AND mush >= :need'
			);
			$__mushStmt->execute([
				':c' => $__runeCost, ':id' => (int) $acc->data['ID'], ':need' => $__runeCost,
			]);
			if ($__runeCost > 0 && $__mushStmt->rowCount() !== 1) {
				$db->rollBack();
				sf_ac_abort('rejected', '&Error:need more coins');
			}
			$__wr = $db->prepare('UPDATE items SET a3 = :a3, a6 = :a6 WHERE ID = :id AND owner = :o');
			foreach ([$__srcRaw, $__dstRaw] as $__it) {
				$__wr->execute([
					':a3' => (int) $__it['a3'], ':a6' => (int) $__it['a6'],
					':id' => (int) $__it['ID'], ':o' => (int) $acc->data['ID'],
				]);
			}
			$db->commit();
		} catch (Throwable $e) {
			if ($db->inTransaction()) { $db->rollBack(); }
			exit('&Error:');
		}

		/* Taze hesap: ekipman/nitelik satırları istemciye doğru gitsin. */
		$acc = new Account(null, null, false, false);
		$ret[] = 'ownplayersave.playerSave:' . $acc->getPlayerSave();
		$ret[] = 'timestamp:' . $GLOBALS["CURRTIME"];
		$ret[] = 'Success:';
		break;
	case 'playerdummyswap':
		$acc = new Account(null, null, true, false);
		$acc->swapWithDoll();
		$acc = new Account(null, null, true, false);
		$ret[] = "ownplayersave.playerSave:" . $acc->getPlayerSave();
		/* ⛔ 2026-08-09 — `ownplayersaveequipment` ve `ownequipmentaveragelevel`
		   GONDERILMIYOR ARTIK. Ikisi de UYDURMA icerik tasiyordu:

		   `buildPaperdollEquipmentSave()` tip kodunu elle yazilmis bir tablodan
		   ureti­yor (`case 1 → 36`, `case 3 → 35`, … ve **`case 2` hic yok**,
		   yani gogus yuvasi 0 aliyor), gorsel numarasini da `($slotNo * 10) + 1`
		   gibi keyfi bir formulle. Fonksiyonun kendi yorumu da bunu itiraf ediyor
		   ("Older Alter-Ego clients expect a compact per-slot type code").
		   `getOwnEquipmentAverageLevel()` ise SABIT 0 donuyor.

		   Bu paket YALNIZCA burada gonderiliyordu. Client, oyuncunun ekipmanini
		   zaten bir satir yukaridaki `ownplayersave.playerSave` icinden dogru
		   sekilde aliyor; bu ikinci paket onun uzerine uydurma veri yaziyordu.
		   Belirti: swap'a basildiktan sonra karakter ekranindaki SINIF YETENEGI
		   yuvasina (Druid maskesi) yanlis bir esya gorseli oturuyor ve
		   cikarilamiyor. Kullanici: "mankenle oynarken orayi buga sokmus".

		   ⚠️ Yeniden eklemek istersen once gercek bicimi KANITLA — bu tablo
		      olculmedi, tahmin edildi. */
		if (($fortressBackpackSize = $acc->getFortressBackpackSize()) > 0)
			$ret[] = "fortresschest.item(" . $fortressBackpackSize . "):" . $acc->getFortressBackpackSave();
		if ($acc->hasTower())
			$ret[] = "owntower.towerSave:" . $acc->getTowerSave();
		$ret[] = "timestamp:" . $GLOBALS["CURRTIME"];
		$ret[] = "Success:";
		if ($acc->hasDollUnlocked())
			foreach ($acc->getDollResponsePackets() as $packet)
				$ret[] = $packet;
		break;
	case 'playertoilettflush':
		$acc = new Account(null, null);
		if ($acc->data['wcaura'] == 0) {
			exit("&error:you need the toilet key");
		}
		if ($acc->toiletFull() != false)
			exit('&Error:toilett is not full');
		if (($freeSlot = $acc->getFreeBackpackSlot()) === false)
			exit('&Error:need a free slot');
		$stmt = $db->prepare("UPDATE players SET wcaura = wcaura + 1, wcexp = 0 WHERE ID = :pid");
		$stmt->execute([':pid' => $playerID]);
		$acc->data['wcaura']++;
		$acc->data['wcexp'] = 0;
		//last arg - epic chance
		$item = Item::genItem(rand(1, 10), $acc->lvl, $acc->class, 100, 0, 'toilet');
		$acc->insertItem($item, $freeSlot);
		$freeSlot += $freeSlot >= 100 ? -94 : +1;
		// Daily Quest logic (toilet)
		$stmt = $db->prepare("SELECT dq_type, dq_current, dq_outof FROM players WHERE ID = :pid OR ssid = :ssid");
		$stmt->execute([':pid' => $playerID, ':ssid' => $ssid]);
		$q = $stmt->fetch(PDO::FETCH_ASSOC);
		if ($q["dq_type"] == 20 && $q["dq_current"] < $q["dq_outof"]) {
			$stmt = $db->prepare("UPDATE players SET dq_current = dq_current + 1 WHERE ID = :pid");
			$stmt->execute([':pid' => $playerID]);
		}

		$ret[] = 'Success:';
		$ret[] = 'toilettspawnslot:' . $freeSlot;
		$ret[] = 'ownplayersave.playerSave:' . $acc->getPlayerSave();
		// ACHIEVEMENT CHECK
		if (isset($acc) && $acc instanceof Account) {
			foreach ($acc->handleContextualUpdates() as $r)
				$ret[] = $r;
		}

		if ($freeSlot >= 100)
			$ret[] = "fortresschest.item(" . $acc->getFortressBackpackSize() . "):" . $acc->getFortressBackpackSave();
		break;
	case 'playertoilettopenwithkey': #?
		$acc = new Account(null, null, false, false);

		// ★ Seviye kapısı, anahtarı WEB SHOP'TAN SATIN ALAN oyuncuda ATLANIR (kullanıcı kararı
		//   2026-07-20: "sadece web shoptan satın alındıysa o limit o satın alana işlemesin").
		//   Bayrak `toilet_key_bought`; shop satın almada 1 yapar, anahtar kullanılınca sıfırlanır.
		//   Normal (görevden düşen) anahtar için kural DEĞİŞMEDİ.
		$toiletKeyBought = ((int) ($acc->data['toilet_key_bought'] ?? 0) === 1);
		if ($acc->data['lvl'] < 100 && !$toiletKeyBought)
			exit("&error:you need level 100");
		if ($acc->data['wcaura'] > 0)
			exit("&error:already unlocked");

		// WC wird NUR freigeschaltet, wenn der Key wirklich benutzt wird:
		// -> Key muss existieren
		// -> Key wird 1x gelÃ¶scht (verbraucht)
		$stmt = $db->prepare("
				SELECT ID 
				FROM items 
				WHERE owner = :pid AND type = 11 AND item_id = 20 
				ORDER BY slot ASC 
				LIMIT 1
			");
		$stmt->execute([':pid' => $acc->data['ID']]);
		$keyRow = $stmt->fetch(PDO::FETCH_ASSOC);

		if (!$keyRow)
			exit("&error:you need the toilet key");

		// Key verbrauchen
		$del = $db->prepare("DELETE FROM items WHERE ID = :iid LIMIT 1");
		$del->execute([':iid' => (int) $keyRow['ID']]);

		// WC freischalten + renew setzen (damit der Client das Inventar sauber neu lÃ¤dt)
		$acc->data['wcaura'] = 1;
		// Satın alınmış anahtar bayrağı tüketilir: bypass tek seferlik ve o anahtara özel.
		$acc->data['toilet_key_bought'] = 0;
		$db->prepare("UPDATE players SET wcaura = 1, toilet_key_bought = 0, renew = 1 WHERE ID = :id")
		   ->execute([":id" => (int) $acc->data['ID']]);

		$ret[] = "Success:";
		$ret[] = "ownplayersave.playerSave:" . $acc->getPlayerSave();
		$ret[] = "timestamp:" . $GLOBALS["CURRTIME"];
		break;
	case 'playertoilettload':  # Toaleta - Wrzucanie przedmiotÃ³w
		$acc = new Account(null, null, true, false);
		if ($acc->data['wcaura'] == 0) {
			exit("&error:you need the toilet key");
		}
		$args[2] = 12;
		$args[3] = 0;
		$acc->moveItem($args);
		$RENEW = 1;
		if (isset($RENEW))
			$acc = new Account(null, null, false, false);
		$ret[] = "ownplayersave.playerSave:" . $acc->getPlayerSave();
		if (($fortressBackpackSize = $acc->getFreeBackpackSlot()) > 0)
			$ret[] = "fortresschest.item(" . $fortressBackpackSize . "):" . $acc->getFortressBackpackSave();
		$ret[] = "timestamp:" . time();
		$ret[] = "Success:";
		break;
	case 'playerattributincrease': // Statbuy
		$args[0] = intval($args[0]);
		$args[0]--;
		if ($args[0] < 0 || $args[0] > 4) {
			sf_ac_security_event('forged_stat_id', 'high', 60, 'An out-of-range attribute id was submitted.', ['attribute' => $args[0] + 1]);
			sf_ac_abort('exploit_blocked', '&Error:invalid attribute');
		}
		$stat = ['str', 'dex', 'intel', 'wit', 'luck'][$args[0]];
		$qry = $db->prepare('SELECT ID, silver, ' . $stat . ', gladiator_points FROM players WHERE ssid = :ssid');
		$qry->bindParam(':ssid', $ssid);
		$qry->execute();
		$playerData = $qry->fetch(PDO::FETCH_ASSOC);
		$price = Account::getStatPrice($playerData[$stat] - 10);
		if ($price > $playerData['silver']) {
			exit("&Error:need more gold");
		}
		$playerData['gladiator_points'] += 1;
		$stmt = $db->prepare("UPDATE players SET silver = silver - :price, $stat = $stat + :statPlus, gladiator_points = :gp WHERE ID = :id AND silver >= :required");
		$stmt->execute([
			':price' => $price,
			':statPlus' => $statPlus,
			':gp' => $playerData['gladiator_points'],
			':id' => $playerData['ID'],
			':required' => $price
		]);
		if ($stmt->rowCount() !== 1) sf_ac_abort('rejected', '&Error:need more gold');

		// Daily Quest logic (upgrade attribute)
		$stmt = $db->prepare("SELECT dq_type, dq_current, dq_outof FROM players WHERE ID = :id");
		$stmt->execute([':id' => $playerData['ID']]);
		$q = $stmt->fetch(PDO::FETCH_ASSOC);
		if ($q["dq_type"] >= 11 && $q["dq_type"] <= 15 && $q["dq_current"] < $q["dq_outof"]) {
			$stmt = $db->prepare("UPDATE players SET dq_current = dq_current + 1 WHERE ID = :id");
			$stmt->execute([':id' => $playerData['ID']]);
		}

		$acc = new Account(null, null, false, true);
		$ret[] = 'Success:';
		$ret[] = 'ownplayersave.playerSave:' . $acc->getPlayerSave();
		// ACHIEVEMENT CHECK
		if (isset($acc) && $acc instanceof Account) {
			foreach ($acc->handleContextualUpdates() as $r)
				$ret[] = $r;
		}

		break;
	case 'playerbeerbuy':
		$qry = $db->prepare('SELECT ID, thirst, beers, mush, class, beer_points FROM players WHERE ssid = :ssid');
		$qry->bindParam(':ssid', $ssid);
		$qry->execute();
		$playerData = $qry->fetch(PDO::FETCH_ASSOC);
		/* ★ 2026-12: limits come from settings (Game Settings panel) instead of
		   fixed numbers. Defaults are the old values: 1200 thirst per beer, no beer
		   above 4800 thirst, 11 beers a day, 1 mushroom per beer. */
		$__beerThirst = max(1, (int) ($beerThirstSeconds ?? 1200));
		$__beerMaxThirst = max(0, (int) ($beerDrinkMaxThirst ?? 4800));
		$__beerDaily = max(0, (int) ($dailyBeerLimit ?? 11));
		$__beerPrice = max(0, (int) ($beerMushPrice ?? 1));
		if ($playerData['thirst'] > $__beerMaxThirst)
			exit("&Error:2muchthirst");
		/*if($playerData['mush'] <= 0)
			exit('&Error:need more coins');*/
		if ($playerData['mush'] < $__beerPrice && !$oktoberfest)
			exit('&Error:cannot afford beer');
		//exit('&Error:need more coins');
		if (!$infiniteBeer && $playerData['beers'] >= $__beerDaily)
			exit("&Error:max beers");
		// Beer update by Jack
		$playerData['thirst'] += $__beerThirst;
		if ($oktoberfest == false)
			$playerData['mush'] -= $__beerPrice;
		$playerData['beer_points']++;
		//temporary for reseting portal timers, to revert, just switch out the comments and edit playersave
		//$stmt = $db->prepare('UPDATE players SET portal_time = 0, gportal_time = 0 WHERE ID = :id'); // portals
		//$stmt->execute([':id' => $playerData['ID']]);
		$beerMushCost = $oktoberfest ? 0 : $__beerPrice;
		$stmt = $db->prepare('UPDATE players SET thirst = thirst + :beerThirst, beers = IF(:infiniteBeer = 1, 0, beers + 1), mush = mush - :mushCost, beer_points = beer_points + 1 WHERE ID = :id AND thirst <= :maxThirst AND (:infiniteBeer2 = 1 OR beers < :dailyBeers) AND mush >= :mushRequired');
		$beersVal = $infiniteBeer ? 0 : ($playerData['beers'] + 1);
		$stmt->execute([
			':infiniteBeer' => $infiniteBeer ? 1 : 0,
			':mushCost' => $beerMushCost,
			':id' => $playerData['ID'],
			':mushRequired' => $beerMushCost,
			':beerThirst' => $__beerThirst,
			':maxThirst' => $__beerMaxThirst,
			':infiniteBeer2' => $infiniteBeer ? 1 : 0,
			':dailyBeers' => $__beerDaily,
		]);
		if ($stmt->rowCount() !== 1) sf_ac_abort('rejected', '&Error:max beers');

		// Daily Quest logic (use beer - Type 7)
		$stmt = $db->prepare("SELECT dq_type, dq_current, dq_outof FROM players WHERE ID = :id");
		$stmt->execute([':id' => $playerData['ID']]);
		$q = $stmt->fetch(PDO::FETCH_ASSOC);
		if ($q && $q["dq_type"] == 7 && $q["dq_current"] < $q["dq_outof"]) {
			$stmt = $db->prepare("UPDATE players SET dq_current = dq_current + 1 WHERE ID = :id");
			$stmt->execute([':id' => $playerData['ID']]);
		}
		$ret[] = 'Success:';
		$acc = new Account(null, null, false, true);
		$ret[] = 'ownplayersave.playerSave:' . $acc->getPlayerSave();
		// ACHIEVEMENT CHECK
		if (isset($acc) && $acc instanceof Account) {
			foreach ($acc->handleContextualUpdates() as $r)
				$ret[] = $r;
		}
		break;
	case 'playernewwares':
		$acc = new Account(null, null, false, false);
		$acc->rerollShop(intval($args[0]));
		$ret[] = "Success:";
		$ret[] = "ownplayersave.playerSave:" . $acc->getPlayerSave();
		$ret[] = "timestamp:" . $GLOBALS["CURRTIME"];
		break;
	case 'playermountbuy':
		$args[0] = intval($args[0]);
		if ($args[0] < 1 || $args[0] > 4) {
			sf_ac_security_event('forged_mount_id', 'high', 60, 'An out-of-range mount id was submitted.', ['mount' => $args[0]]);
			sf_ac_abort('exploit_blocked', '&Error:invalid mount');
		}
		$acc = new Account(null, null, false, true);
		// Mush cost
		$costMush = [0, 0, 1, 25][$args[0] - 1];
		if ($costMush > $acc->data['mush']) {
			exit('&Error:need more coins');
		}
		// Gold cost
		$costSilver = [100, 500, 1000, 0][$args[0] - 1];
		// Bonus for the fourth mount (Umweltprämie)
		if ($args[0] == 4) {
			$lvl = max(1, (int) $acc->data['lvl']);
			// Exact extrapolation from client:
			// L19 = 13.56G, L20 = 15.36G, L21 = 17.16G (+1.80G per level)
			$premiumCopper = ($lvl * 18000) - 206400;
			
			// Prevent negative gold on low levels
			$costSilver += max(1000, $premiumCopper);
		}
		// Skip silver check for the fourth mount
		if ($args[0] < 4 && $costSilver > $acc->data['silver']) {
			exit('&Error:need more gold');
		}
		// Deduct Mush cost and add Silver Bonus
		$acc->data['mush'] -= $costMush;
		if ($args[0] == 4) {
			// Add the random bonus for the fourth mount
			$acc->data['silver'] += $costSilver;
		} else {
			// Deduct silver for other mounts
			$acc->data['silver'] -= $costSilver;
		}
		$resp = [];
		// If the same mount and time not expired, just increase the time
		if ($acc->data['mount'] == $args[0] && $acc->data['mount_time'] > $GLOBALS["CURRTIME"]) {
			$acc->data['mount_time'] += 1209600;
		} else {
			$acc->data['mount'] = $args[0];
			$acc->data['mount_time'] = $GLOBALS["CURRTIME"] + 1209600;
			$mountMultiplier = [0.9, 0.8, 0.7, 0.5][$args[0] - 1];
			for ($i = 1; $i <= 3; $i++) {
				$resp[] = (240 + $i) . '/' . ceil($acc->data["quest_dur$i"] * $mountMultiplier);
			}
		}
		$resp[] = '13/' . $acc->data['silver'] . '/14/' . $acc->data['mush'] . '/286/' . ($acc->data['tower'] * 65536 + $args[0]) . '/451/' . $acc->data['mount_time'];
		// Signed delta is essential: mounts 1-3 cost silver, mount 4 grants the
		// environmental bonus. The old query always added `costSilver` and minted gold.
		$silverDelta = ($args[0] === 4) ? $costSilver : -$costSilver;
		$silverRequired = ($args[0] === 4) ? 0 : $costSilver;
		$stmt = $db->prepare("UPDATE players SET mush = mush - :costMush, silver = silver + :silverDelta, mount = :mount, mount_time = :mount_time WHERE ID = :id AND mush >= :mushRequired AND silver >= :silverRequired");
		$stmt->execute([
			':costMush' => $costMush,
			':silverDelta' => $silverDelta,
			':mount' => $args[0],
			':mount_time' => $acc->data['mount_time'],
			':id' => $acc->data['ID'],
			':mushRequired' => $costMush,
			':silverRequired' => $silverRequired,
		]);
		if ($stmt->rowCount() !== 1) {
			sf_ac_abort('rejected', $costMush > 0 ? '&Error:need more coins' : '&Error:need more gold');
		}
		$ret[] = 'Success:';
		$ret[] = '#ownplayersave.playerSave:' . join('/', $resp);
		$ret[] = 'timestamp:' . $GLOBALS["CURRTIME"];
		// ACHIEVEMENT CHECK
		if (isset($acc) && $acc instanceof Account) {
			foreach ($acc->handleContextualUpdates() as $r)
				$ret[] = $r;
		}
		break;
	case 'playerwitchenchantitem':
		//arg 0 = enchant id counted from left to right
		//table of item types per enchant
		$__enchIdx = (int) ($args[0] ?? 0);
		if ($__enchIdx < 1 || $__enchIdx > 9) exit('&Error:invalid enchantment'); // ★ 2026-12 guard
		$itemType = [5, 6, 3, 10, 7, 4, 8, 1, 9][$__enchIdx - 1];
		$acc = new Account(null, null, false, false);
		$encd = false;
		$allenc = true;
		foreach ($acc->equip as $item) {
			if ($item->type == $itemType && !$item->enchanted) {
				$item->enchant();
				$encd = true;
				break;
			} else if (!$item->enchanted)
				$allenc = false;
		}
		if ($encd) {
			$stmt = $db->prepare("UPDATE players SET silver = silver - :cost WHERE ID = :id");
			$stmt->execute([':cost' => $acc->fortressRerollPrice(), ':id' => $acc->data['ID']]);
			$acc->data['silver'] -= $acc->fortressRerollPrice();
			// Daily Quest logic (witch throw)
			$stmt = $db->prepare("SELECT dq_type, dq_current, dq_outof FROM players WHERE ID = :id");
			$stmt->execute([':id' => $acc->data['ID']]);
			$q = $stmt->fetch(PDO::FETCH_ASSOC);
			if ($q["dq_type"] == 17 && $q["dq_current"] < $q["dq_outof"]) {
				$stmt = $db->prepare("UPDATE players SET dq_current = dq_current + 1 WHERE ID = :id");
				$stmt->execute([':id' => $acc->data['ID']]);
			}
		}
		$ret[] = 'Success:';
		$ret[] = 'ownplayersave.playerSave:' . $acc->getPlayerSave();
		$ret[] = 'timestamp' . $GLOBALS["CURRTIME"];
		$ret[] = 'timestamp' . $GLOBALS["CURRTIME"];

		// ACHIEVEMENT CHECK
		if (isset($acc) && $acc instanceof Account) {
			foreach ($acc->handleContextualUpdates() as $r)
				$ret[] = $r;
		}
		break;
	case 'playermessagesend':
		//args: reciver/topic/message
		//reserve single numeric topic for system, simplier solution
		if (strlen((string) ($args[1] ?? '')) == 1 && is_numeric($args[1]))
			exit();
		$qry = $db->prepare('SELECT ID, friends FROM players WHERE name = :name');
		$qry->bindParam(':name', $args[0]);
		$qry->execute();
		$fetch = $qry->fetch(PDO::FETCH_ASSOC);
		if ($qry->rowCount() == 0)
			exit('&Error:recipient not found');
		if (Account::isUserIgnored($fetch['friends'], $playerID))
			exit("&Error:player not found"); // player is ignored
		$reciver = $fetch['ID'];
		$time = $GLOBALS["CURRTIME"];
		$qry = $db->prepare("INSERT INTO messages(sender, reciver, time, topic, message) VALUES(:sender, :reciver, :time, :topic, :message)");
		$qry->execute([
			':sender' => $playerID,
			':reciver' => $reciver,
			':time' => $time,
			':topic' => $args[1],
			':message' => $args[2]
		]);
		exit('Success:');
		break;
	case 'fortressbuildstart':
		//building id
		$args[0]--;
		$acc = new Account(null, null, false, false);
		$acc->fortressBuild(intval($args[0]));
		$ret[] = "Success:";
		$ret[] = "ownplayersave.playerSave:" . $acc->getPlayerSave();
		$ret[] = "timestamp:" . $GLOBALS["CURRTIME"];
		break;
	case 'fortressbuildstop':
		//REMEMBER TO REDUCE RETURNED RESOURCES
		//arg building id, fuck yo input m89
		$acc = new Account(null, null, false, false);
		$acc->fortressBuildStop();
		$ret[] = "Success:";
		$ret[] = "ownplayersave.playerSave:" . $acc->getPlayerSave();
		$ret[] = "timestamp:" . $GLOBALS["CURRTIME"];
		break;
		break;
	case 'fortressbuildfinished':
		$acc = new Account(null, null, false, false);
		$acc->fortressBuildFinish();
		$ret[] = "Success:";
		$ret[] = "ownplayersave.playerSave:" . $acc->getPlayerSave();
		$ret[] = "fortressprice.fortressPrice(13):" . $acc->getFortressPriceSave();
		$ret[] = "timestamp:" . $GLOBALS["CURRTIME"];
		// Daily Quest logic (upgrade fortress building)
		$stmt = $db->prepare("SELECT dq_type, dq_current, dq_outof FROM players WHERE ID = :id");
		$stmt->execute([':id' => $acc->data['ID']]);
		$q = $stmt->fetch(PDO::FETCH_ASSOC);
		if ($q && $q["dq_type"] == 18 && $q["dq_current"] < $q["dq_outof"]) {
			$stmt = $db->prepare("UPDATE players SET dq_current = dq_current + 1 WHERE ID = :id");
			$stmt->execute([':id' => $acc->data['ID']]);
			$acc->data['dq_current']++;
		}
		//i guess if upgraded bank, mines or other shit that need update, include them
		$args[0]--;
		if ($args[0] == 9) {
			//fortress backpack
			$ret[] = "fortresschest.item(" . $acc->getFortressBackpackSize() . "):" . $acc->getFortressBackpackSave();
		}
		// ACHIEVEMENT CHECK
		if (isset($acc) && $acc instanceof Account) {
			foreach ($acc->handleContextualUpdates() as $r)
				$ret[] = $r;
		}
		break;
	case 'fortressgemstonestart':
		$acc = new Account(null, null, false, false);
		$acc->fortressDigStart();
		$ret[] = "Success:";
		$ret[] = "ownplayersave.playerSave:" . $acc->getPlayerSave();
		$ret[] = "fortressprice.fortressPrice(13):" . $acc->getFortressPriceSave();
		$ret[] = "timestamp:" . $GLOBALS["CURRTIME"];
		break;
	case 'fortressgemstonestop':
		$acc = new Account(null, null, false, false);
		$acc->fortressDigStop();
		$ret[] = "Success:";
		$ret[] = "ownplayersave.playerSave:" . $acc->getPlayerSave();
		$ret[] = "timestamp:" . $GLOBALS["CURRTIME"];
		break;
	case 'fortressgemstonefinished':
		$acc = new Account(null, null, false, false);
		//client check if there is a free slot, doesn't send the request if there is no space, but it's better to keep this here
		if (($freeSlot = $acc->getFreeBackpackSlot()) === false)
			exit("&Error:need a free slot");
		// checks if time's up, if enough mushrooms, resets db
		$acc->fortressDigFinish();
		// Daily Quest logic (gem search - Type 19)
		$stmt = $db->prepare("SELECT dq_type, dq_current, dq_outof FROM players WHERE ID = :id");
		$stmt->execute([':id' => $acc->data['ID']]);
		$q = $stmt->fetch(PDO::FETCH_ASSOC);
		if ($q && $q["dq_type"] == 19 && $q["dq_current"] < $q["dq_outof"]) {
			$stmt = $db->prepare("UPDATE players SET dq_current = dq_current + 1 WHERE ID = :id");
			$stmt->execute([':id' => $acc->data['ID']]);
			$acc->data['dq_current']++;
		}
		// allhok by Greg
		if ($acc->hasGuild()) {
			$allhok = $acc::getAllHok($acc->data['guild']);
		} else {
			//$allhok = 0;
			$allhok = $acc->data['hok']; // v2 - No guild, but we keep the user's hok
		}
		//class is not needed, but have it anyway in case i wanna have higher chance for class specific gems or whatever
		//send hall of knights level as epic chance, so bigger gem stat	(by Greg)
		$mineReward = null;
		$mineAutoUnlockKeyId = 0;
		$mineAutoUnlockUfType = 0;
		$mineAutoUnlockUfValue = 0;
		$mineAutoUnlockSuccessText = '';
		$mineKeyUsedInstantly = false;
		$achiMeta = sf_get_account_achi_meta($acc);
		$mineUsedKeyIds = [];
		if (isset($achiMeta['mine_used_key_ids']) && is_array($achiMeta['mine_used_key_ids'])) {
			foreach ($achiMeta['mine_used_key_ids'] as $usedKeyId) {
				$mineUsedKeyIds[(int) $usedKeyId] = true;
			}
		}
		$mineUsedShadowDungeons = [];
		if (isset($achiMeta['mine_used_shadow_dungeons']) && is_array($achiMeta['mine_used_shadow_dungeons'])) {
			foreach ($achiMeta['mine_used_shadow_dungeons'] as $usedShadowDungeon) {
				$mineUsedShadowDungeons[(int) $usedShadowDungeon] = true;
			}
		}

		// Optional dungeon key drop from gem mine (uses global $keychance from settings.php)
		// Mine-only rules based on your dungeon matrix.
		$keyChance = isset($keychance) ? (int) $keychance : 50;
		$keyChance = max(0, min(100, $keyChance));
		if (!$defAllDungUnlocked && rand(1, 100) <= $keyChance) {
			$lightDungeons = [];
			if (!empty($acc->data['lightdungeons']) && is_string($acc->data['lightdungeons'])) {
				$decoded = json_decode($acc->data['lightdungeons'], true);
				if (is_array($decoded)) {
					$lightDungeons = $decoded;
				}
			}
			if (count($lightDungeons) < 29) {
				$lightDungeons = array_pad($lightDungeons, 29, -1);
			}

			$shadowDungeons = [];
			if (!empty($acc->data['shadowdungeons']) && is_string($acc->data['shadowdungeons'])) {
				$decoded = json_decode($acc->data['shadowdungeons'], true);
				if (is_array($decoded)) {
					$shadowDungeons = $decoded;
				}
			}
			if (count($shadowDungeons) < 29) {
				$shadowDungeons = array_pad($shadowDungeons, 29, -1);
			}

			$lightMineRules = [
				13 => ['min_level' => 210],              // key 24
				14 => ['min_level' => 240],              // key 25
				16 => ['min_level' => 280],              // key 26
				18 => ['dungeon_min' => [11, 4]],        // key 17, dungeon 11 must be >= 4
				20 => ['min_level' => 340],              // key 27
				21 => ['min_level' => 270],              // key 23
				24 => ['min_level' => 180],              // key 19
				27 => ['min_level' => 200],              // key 22
				28 => ['min_level' => 480]               // key 28
			];

			$shadowMineRules = [
				1 => ['min_level' => 140, 'tower_min' => 0],
				2 => ['shadow_dungeon_min' => [1, 5]],
				3 => ['shadow_dungeon_min' => [2, 5]],
				4 => ['shadow_dungeon_min' => [3, 5]],
				5 => ['shadow_dungeon_min' => [4, 5]],
				6 => ['shadow_dungeon_min' => [5, 5]],
				7 => ['shadow_dungeon_min' => [6, 5]],
				8 => ['shadow_dungeon_min' => [7, 5]],
				9 => ['shadow_dungeon_min' => [8, 5]],
				10 => ['shadow_dungeon_min' => [9, 5]],
				11 => ['shadow_dungeon_min' => [10, 5]],
				12 => ['shadow_dungeon_min' => [11, 5]],
				13 => ['min_level' => 320],
				14 => ['min_level' => 350],
				15 => ['shadow_dungeon_min' => [12, 5]],
				16 => ['min_level' => 370],
				17 => ['min_level' => 350],
				18 => ['shadow_dungeon_min' => [12, 5]],
				19 => ['shadow_dungeon_min' => [15, 5]],
				20 => ['min_level' => 500],
				21 => ['min_level' => 350],
				22 => ['shadow_dungeon_complete' => 19],
				23 => ['shadow_dungeon_complete' => 17],
				24 => ['min_level' => 280],
				25 => ['shadow_dungeon_complete' => 18],
				26 => ['shadow_dungeon_complete' => 15],
				27 => ['min_level' => 300],
				28 => ['min_level' => 600]
			];

			$ownedKeyIds = [];
			$ownedQry = $db->prepare("SELECT item_id FROM items WHERE owner = :owner AND type = 11");
			$ownedQry->execute([':owner' => (int) $acc->data['ID']]);
			foreach ($ownedQry->fetchAll(PDO::FETCH_ASSOC) as $row) {
				$ownedKeyIds[(int) $row['item_id']] = true;
			}

			$mineUnlockCandidates = [];
			foreach ($lightMineRules as $dungeonID => $rule) {
				$currentState = isset($lightDungeons[$dungeonID]) ? (int) $lightDungeons[$dungeonID] : -1;
				if ($currentState !== -1) {
					continue;
				}

				$canUnlock = true;
				if (isset($rule['min_level']) && (int) $acc->data['lvl'] < (int) $rule['min_level']) {
					$canUnlock = false;
				}
				if ($canUnlock && isset($rule['dungeon_min']) && is_array($rule['dungeon_min'])) {
					$depDungeon = (int) ($rule['dungeon_min'][0] ?? 0);
					$depMin = (int) ($rule['dungeon_min'][1] ?? 0);
					$depState = isset($lightDungeons[$depDungeon]) ? (int) $lightDungeons[$depDungeon] : -1;
					if ($depState < $depMin) {
						$canUnlock = false;
					}
				}
				if (!$canUnlock) {
					continue;
				}

				$keyId = Misc::dungKey((int) $dungeonID);
				if (isset($mineUsedKeyIds[$keyId])) {
					continue; // already found once in mine -> never drop again
				}
				if (isset($ownedKeyIds[$keyId])) {
					continue; // don't drop duplicate key already owned
				}
				$mineUnlockCandidates[] = [
					'family' => 'light',
					'dungeon_id' => (int) $dungeonID,
					'key_id' => (int) $keyId,
					'unlock_type' => 30,
					'unlock_value' => (int) Misc::dungInternalToClient((int) $dungeonID)
				];
			}

			foreach ($shadowMineRules as $dungeonID => $rule) {
				$currentState = isset($shadowDungeons[$dungeonID]) ? (int) $shadowDungeons[$dungeonID] : -1;
				if ($currentState !== -1) {
					continue;
				}

				if (isset($mineUsedShadowDungeons[$dungeonID])) {
					continue; // already found once in mine -> never drop again
				}

				$canUnlock = true;
				if (isset($rule['min_level']) && (int) $acc->data['lvl'] < (int) $rule['min_level']) {
					$canUnlock = false;
				}
				if ($canUnlock && isset($rule['tower_min']) && (int) $acc->data['tower'] < (int) $rule['tower_min']) {
					$canUnlock = false;
				}
				if ($canUnlock && isset($rule['shadow_dungeon_min']) && is_array($rule['shadow_dungeon_min'])) {
					$depDungeon = (int) ($rule['shadow_dungeon_min'][0] ?? 0);
					$depMin = (int) ($rule['shadow_dungeon_min'][1] ?? 0);
					$depState = isset($shadowDungeons[$depDungeon]) ? (int) $shadowDungeons[$depDungeon] : -1;
					if ($depState < $depMin) {
						$canUnlock = false;
					}
				}
				if ($canUnlock && isset($rule['shadow_dungeon_complete'])) {
					$depDungeon = (int) $rule['shadow_dungeon_complete'];
					$depState = isset($shadowDungeons[$depDungeon]) ? (int) $shadowDungeons[$depDungeon] : -1;
					if ($depState < 10) {
						$canUnlock = false;
					}
				}
				if (!$canUnlock) {
					continue;
				}

				// Uses a visual key item when a confirmed shadow key ID exists.
				$keyId = (int) Misc::shadowDungKey((int) $dungeonID);
				if ($keyId > 0 && isset($ownedKeyIds[$keyId])) {
					continue; // don't drop duplicate key already owned
				}

				$mineUnlockCandidates[] = [
					'family' => 'shadow',
					'dungeon_id' => (int) $dungeonID,
					'key_id' => $keyId,
					'unlock_type' => 31,
					// ★ SHADOW dungeon numaraları client ile 1:1 (oyun-içi doğrulandı 2026-07-20:
					//   internal 17 → client'ta açılan dungeon da 17).
					//   Buraya `dungInternalToClient()` KOYMA: o LIGHT dungeon sıralama tablosudur
					//   (dungNumberBattle: 16→17, 17→18 …). Shadow'a uygulanınca animasyona yanlış
					//   numara gidiyor, ACK yanlış index'e bakıyor ve dungeon `-2`'de ASILI KALIYOR
					//   (anahtar boşa gider — kullanıcıda bir kez yaşandı).
					'unlock_value' => (int) $dungeonID
				];
			}

			if (!empty($mineUnlockCandidates)) {
				$chosenUnlock = $mineUnlockCandidates[array_rand($mineUnlockCandidates)];
				$unlockIndex = (int) $chosenUnlock['dungeon_id'];
				$chosenKeyID = (int) ($chosenUnlock['key_id'] ?? 0);

				if ($chosenUnlock['family'] === 'light') {
					if (isset($lightDungeons[$unlockIndex]) && (int) $lightDungeons[$unlockIndex] === -1) {
						$lightDungeons[$unlockIndex] = -2; // pending unlock animation
						$newJson = json_encode($lightDungeons, JSON_NUMERIC_CHECK);
						$stmt = $db->prepare("UPDATE players SET lightdungeons = ? WHERE ID = ?");
						$stmt->execute([$newJson, (int) $acc->data['ID']]);
						$acc->data['lightdungeons'] = $newJson;
						$mineAutoUnlockKeyId = $chosenKeyID;
						$mineAutoUnlockUfType = 30;
						$mineAutoUnlockUfValue = (int) $chosenUnlock['unlock_value'];
						$mineAutoUnlockSuccessText = "Dungeon key " . $chosenKeyID . " found and used instantly";
						$mineUsedKeyIds[$chosenKeyID] = true;
						$achiMeta['mine_used_key_ids'] = array_values(array_map('intval', array_keys($mineUsedKeyIds)));
					}
				} else {
					if (isset($shadowDungeons[$unlockIndex]) && (int) $shadowDungeons[$unlockIndex] === -1) {
						$shadowDungeons[$unlockIndex] = -2; // pending unlock animation
						$newJson = json_encode($shadowDungeons, JSON_NUMERIC_CHECK);
						$stmt = $db->prepare("UPDATE players SET shadowdungeons = ? WHERE ID = ?");
						$stmt->execute([$newJson, (int) $acc->data['ID']]);
						$acc->data['shadowdungeons'] = $newJson;
						$mineAutoUnlockKeyId = $chosenKeyID;
						$mineAutoUnlockUfType = 31;
						$mineAutoUnlockUfValue = (int) $chosenUnlock['unlock_value'];
						$mineAutoUnlockSuccessText = ($chosenKeyID > 0)
							? ("Shadow dungeon key " . $chosenKeyID . " found and used instantly")
							: ("Shadow dungeon " . $unlockIndex . " unlocked from gem mine");
						$mineUsedShadowDungeons[$unlockIndex] = true;
						$achiMeta['mine_used_shadow_dungeons'] = array_values(array_map('intval', array_keys($mineUsedShadowDungeons)));
					}
				}
			}
		}

		// ⚠️ BURAYA "Holy Grail eşyası düşürme" EKLEME.
		//   Denendi ve YANLIŞTI: Grail madenden çıktığı anda OTOMATİK etkinleşir,
		//   içilmez / envantere alınmaz. Zaten doğru akış şu:
		//   nitelikler (lvl>=85 + album>=1000) sağlanmışken maden koşusu bitince
		//   `unlockfeature:6/1` animasyonu gider ve `holyGrail = 1` olur.
		//   Etki (Hall of Fame'de eksik eşyaların titremesi) CLIENT tarafındadır ve
		//   `playerSave[632]` ile taşınan bu bayrağa bakar.
		//   Tip 17 / item_id 4 olarak eşya üretmek, kum saati ailesinden sürüklenebilir
		//   ama işlevsiz bir nesne yaratır (equipHourglass onu tanımaz).

		// Fallback: normal gem reward (with existing heart-of-darkness chance)
		if ($mineReward === null && $mineAutoUnlockUfType <= 0) {
			// ★ Legendary gem şansı = toplanan legendary sayısına bağlı eğri (sf/legendary.php).
			//   Yalnız BU çağrıyı etkilesin diye global hemen sonrasında kaldırılıyor.
			$legCurveOn = !isset($GLOBALS['legendary_gem_curve_enabled']) || $GLOBALS['legendary_gem_curve_enabled'];
			if ($legCurveOn) {
				$GLOBALS['__sf_leg_gem_chance'] =
					sf_leg_gem_chance(sf_leg_count($db, (int) $acc->data['ID']));
			}
			$mineReward = Item::genItem(15, $acc->lvl, $acc->class, $allhok, $acc->data['b4']);
			/* ★ Guild Camp "Jeweler": + % gem value (stored as value * 65536). */
			if (!function_exists('sf_camp_bonus')) require_once __DIR__ . '/sf/guild_camp.php';
			$__jew = sf_camp_bonus($acc->data, 'gem_value');
			if ($__jew > 0 && (int) ($mineReward['type'] ?? 0) === 15) {
				$__gemVal = intdiv((int) $mineReward['value_mush'], 65536);
				$__gemVal = min(32000, (int) floor($__gemVal * (1 + $__jew / 100)));
				$mineReward['value_mush'] = $__gemVal * 65536;
			}
			unset($GLOBALS['__sf_leg_gem_chance']);
			if (!$defAllDungUnlocked && $acc->data['b4'] >= 10 && $acc->data['lvl'] >= 90 && $acc->data['pets'] != null && $acc->hasTower()) {
				$qry = $db->prepare('SELECT * FROM underworld WHERE owner = :owner');
				$qry->bindParam(':owner', $acc->data['ID']);
				$qry->execute();
				if ($qry->rowCount() <= 0 && !$acc->heartInInv() && rand(1, 10) == 1) {
					$mineReward = Item::genItem(18, $acc->lvl, $acc->class, $allhok, $acc->data['b4']);
				}
			}
		}

		if ($mineReward !== null) {
			$acc->insertItem($mineReward, $freeSlot);
			$freeSlot += $freeSlot >= 100 ? -94 : +1;
			$ret[] = "gemstonebackpackslot:" . $freeSlot;
		} elseif ($mineAutoUnlockUfType > 0 && $mineAutoUnlockUfValue > 0) {
			if ($mineAutoUnlockKeyId > 0) {
				// Show key drop visually first (like a gem), then consume instantly.
				$keyDropSlotRaw = (int) $freeSlot;
				$keyDropDisplaySlot = $keyDropSlotRaw >= 100 ? $keyDropSlotRaw - 94 : $keyDropSlotRaw + 1;
				$keyDrop = [
					"type" => 11,
					"item_id" => (int) $mineAutoUnlockKeyId,
					"dmg_min" => 0,
					"dmg_max" => 0,
					"a1" => 0,
					"a2" => 0,
					"a3" => 0,
					"a4" => 0,
					"a5" => 0,
					"a6" => 0,
					"value_silver" => 2500,
					"value_mush" => 0
				];
				$acc->insertItem($keyDrop, $keyDropSlotRaw);
				$ret[] = "gemstonebackpackslot:" . $keyDropDisplaySlot;

				// Consume key immediately again (same request).
				$delKey = $db->prepare("DELETE FROM items WHERE owner = :owner AND slot = :slot AND type = 11 AND item_id = :item_id LIMIT 1");
				$delKey->execute([
					':owner' => (int) $acc->data['ID'],
					':slot' => $keyDropSlotRaw,
					':item_id' => (int) $mineAutoUnlockKeyId
				]);
			}

			$ret[] = 'unlockfeature:' . $mineAutoUnlockUfType . '/' . $mineAutoUnlockUfValue;
			$ret[] = $acc->getDungeonResponse();
			$mineKeyUsedInstantly = true;
		}

		// Holy Grail unlock announcement is triggered after finishing a gem mine run.
		if ((int) ($acc->data['lvl'] ?? 0) >= 85 && (int) ($acc->data['album'] ?? 0) >= 1000 && (int) ($acc->data['holyGrail'] ?? 0) !== 1) {
			$_SESSION['unlockHolyGrail'] = true;
		}

		// Achievement 44 counter: gems mined.
		$achiMeta['mine_gems_collected'] = max(0, (int) ($achiMeta['mine_gems_collected'] ?? 0)) + 1;
		sf_set_account_achi_meta($acc, $achiMeta);
		sf_save_account_achi_data($acc);
		if ($mineKeyUsedInstantly) {
			$ret[] = "Success:" . $mineAutoUnlockSuccessText;
		} else {
			$ret[] = "Success:";
		}
		$ret[] = "ownplayersave.playerSave:" . $acc->getPlayerSave();
		$ret[] = "timestamp:" . $GLOBALS["CURRTIME"];

		// ACHIEVEMENT CHECK
		if (isset($acc) && $acc instanceof Account) {
			foreach ($acc->handleContextualUpdates() as $r)
				$ret[] = $r;
		}
		break;
	case 'fortressgather':
		$acc = new Account(null, null, false, false);
		$acc->fortressGather(intval($args[0]));
		$ret[] = "Success:";
		$ret[] = "ownplayersave.playerSave:" . $acc->getPlayerSave();
		$ret[] = "fortressprice.fortressPrice(13):" . $acc->getFortressPriceSave();
		$ret[] = "timestamp:" . $GLOBALS["CURRTIME"];
		break;
	case 'fortressgathertreasure':          // ← istemcinin GERCEKTEN gonderdigi ad
	case 'fortresssecretdepotcollect':      //   (tahmini ad; zararsiz takma ad olarak duruyor)
		/* ★★ GIZLI DEPO → ANA DEPO AKTARIMI  (D-197)
		   ⚠️ EYLEM ADI TAHMIN EDILMEDI, OLCULDU. Once istemci sinif adindan
		      (`FortressSecretDepotCollectRequest`) `FortressSecretDepotCollect`
		      turetilmisti — YANLISTI, CLAIM dugmesi islevsiz kaliyordu.
		      Istek kaydi gercegi verdi:
		          FortressGatherTreasure   250000/0    ← odun CLAIM
		          FortressGatherTreasure   0/90000     ← tas CLAIM
		      Yani istek sinifi ile TEL ADI ayni olmak zorunda degil; sinif adi
		      hipotez, kayit KANIT. (Ayni ders: D-191 EK-3, D-195.)
		   Argumanlar: [0] = odun, [1] = tas. Istemci "hepsini al" derken
		   depodaki TAM miktari gonderiyor; arguman gelmezse yine hepsi alinir.
		   ⚠️ Aktarim ana depo tavaniyla ve depodaki miktarla sinirli
		      (`Fortress::collectSafeDepot`), fazlasi depoda KALIR — kaynak
		      buharlasmaz. */
		$acc = new Account(null, null, false, false);
		Fortress::ensureSafeDepotSchema($db);
		$__sdW = isset($args[0]) ? (int) $args[0] : 0;
		$__sdS = isset($args[1]) ? (int) $args[1] : 0;
		if ($__sdW <= 0 && $__sdS <= 0) {
			// miktar gelmediyse: depodaki her seyi aktar
			$__sdW = PHP_INT_MAX;
			$__sdS = PHP_INT_MAX;
		}
		Fortress::collectSafeDepot($db, (int) $acc->data['ID'], $__sdW, $__sdS);
		$acc = new Account(null, null, false, false);   // taze oku
		$ret[] = 'Success:';
		$ret[] = 'ownplayersave.playerSave:' . $acc->getPlayerSave();
		$ret[] = sf_resources_packet($acc);   // ust bardaki sayilar aninda guncellensin
		$ret[] = 'timestamp:' . $GLOBALS["CURRTIME"];
		break;
	case 'fortressenemy':
		$acc = new Account(null, null, false, false);
		/* ★ "change opponent" (args[0] == 1). Olculdu: bu act 14 kez cagrilmis ama
		   HEPSI `args=["0"]` — yani degistirme yolu CANLIDA HIC CALISMAMIS.
		   Kod okunca iki kusur cikti, ikisi de `newFortressEnemy()` icinde
		   duzeltildi (para kontrolu + gunluk bedava hak). Burada yalniz sonucu
		   raporluyoruz: yetmezse rakip DEGISMEZ ve oyuncu hata gorur. */
		if (isset($args[0]) && $args[0] == '1') {
			if ($acc->newFortressEnemy() === false) {
				exit('&Error:need more gold');
			}
		}
		if ($acc->data["enemyid"] == 0)
			$acc->newFortressEnemy(false); // New enemy (required) - without money
		$ret[] = "ownplayersave.playerSave:" . $acc->getPlayerSave();
		// Use real player data instead of hardcoded string
		$enemyId = (int) $acc->data["enemyid"];
		if ($enemyId <= 0) {
			exit('&Error:noenemy');
		}
		$stmt = $db->prepare("SELECT players.*, fortress.*, guilds.name AS gname FROM players LEFT JOIN fortress ON players.ID = fortress.owner LEFT JOIN guilds ON players.guild = guilds.ID WHERE players.ID = :eid");
		$stmt->execute([':eid' => $enemyId]);
		$enemyData = $stmt->fetch(PDO::FETCH_ASSOC);
		$enemyShield = isset($enemyData['shield_until']) ? (int) $enemyData['shield_until'] : 0;
		$ownShield = isset($acc->data['shield_until']) ? (int) $acc->data['shield_until'] : 0;
		$ownShieldHalf = ($ownShield > 0) ? ($ownShield + 3600) : 0;
		/* ⛔ ESKIDEN sabit `strtotime("tomorrow")` gonderiliyordu — herkese, her
		   istekte, DB'deki gercek degerden bagimsiz. Ekrandaki "bir sonraki bedava
		   degisim" sayaci bu yuzden uyduruktu. Artik gercek `fortress.enemytime`
		   gidiyor; 0 ise bedava hak SU ANDA var demektir (istemci sayac cizmez).
		   Ayni deger `playerSave[586]`de de okunuyor — iki yer artik tutarli. */
		$nextFreeEnemyDate = (int) ($acc->data['enemytime'] ?? 0);
		$ret[] = "fortressenemyshield:" . $enemyShield;
		$ret[] = "fortresslastenemyid:" . $enemyId;
		$ret[] = "fortressnextenemyid:" . $enemyId;
		$ret[] = "fortressnextfreeenemydate:" . $nextFreeEnemyDate;
		$ret[] = "fortressprotectiontimerfull:" . $ownShield;
		$ret[] = "fortressprotectiontimerhalf:" . $ownShieldHalf;
		$ret[] = "fortresswalllevel:" . (isset($enemyData['b11']) ? (int) $enemyData['b11'] : 0);
		$ret[] = "otherplayerfortressrank:0";
		$ret[] = "soldieradvice:0";
		$stmt = $db->prepare("SELECT * FROM items WHERE owner = :eid");
		$stmt->execute([':eid' => $enemyId]);
		$enemyItems = $stmt->fetchAll(PDO::FETCH_ASSOC);
		if ($enemyData) {
			$enemyPlayer = new Player($enemyData, $enemyItems);
			$ret[] = "otherplayer.playerlookat:" . $enemyPlayer->getLookatSave();
			$ret[] = "otherplayername.r:" . $enemyData['name'];
			$ret[] = "otherplayergroupname.r:" . ($enemyData['gname'] ?? "");
			$ret[] = "otherplayerunitlevel(4):" . $enemyPlayer->fortressAttackLevels();
		} else {
			$ret[] = "otherplayer.playerlookat:{$acc->data['enemyid']}/0/65537/0/100/100/2/0/2/307/305/5/304/1/4/9/0/0/6/1/3/10/10/10/10/10/0/3/0/3/3/0/0/0/0/0/0/0/0/0/0/0/0/0/0/0/0/0/0/0/0/0/0/0/0/0/0/0/0/0/0/0/0/0/0/0/0/0/0/0/0/0/0/0/0/0/0/0/0/0/0/0/0/0/0/0/0/0/0/0/0/0/0/0/0/0/0/0/0/0/0/0/0/0/0/0/0/0/0/0/0/0/0/0/0/0/0/0/0/0/0/0/0/0/0/0/0/0/0/0/0/0/0/0/0/65537/2001/2/6/2/4/5/3/3/3/1/0/0/0/0/0/0/0/0/0/0/0/0/0/0/0/0/10005/0/0/0/0/0/2/6/0/0/0/123/0/0/0/0/0/0/0/0/0/0/0/0/0/0/0/0/0/0/0/0/0/0/0/0/0/0/0/0/0/0/0/0/0/0/0/0/0/0/0/0/0/0/0/0/0/0/0/0/0/0/0/0/0/0/0/0/0/0/0/0/0/0/0/0/0/0/0/0/0/0/0/0/0/0/0/0/0/0/0/0/0/0/0/";
		}
		$ret[] = "Success:";
		break;
	case 'fortressattack':
		$acc = new Account(null, null, false, false);
		$ua1 = isset($args[0]) ? max(0, (int) $args[0]) : 0;
		$ua2 = isset($args[1]) ? max(0, (int) $args[1]) : 0;
		$ua3 = isset($args[2]) ? max(0, (int) $args[2]) : 0;

		// Compatibility:
		// - old client sends only soldiers in arg[0]
		// - newer clients can send 3 values
		$q = $ua1;
		if ($q < 1) {
			$q = $ua1 + $ua2 + $ua3;
		}
		$q = min($q, (int) $acc->data['u1']);

		if ($q < 1) {
			$ret[] = "&Error:more";
			break;
		}

		$res = $acc->fortressAttack($q);
		if (isset($res[0]) && strpos($res[0], '&Error:') === 0) {
			exit($res[0]);
		}
		$ret[] = implode("&", $res);
		$isWin = false;
		foreach ($res as $r) {
			if (strpos($r, "fightresult.battlereward:1") !== false) {
				$isWin = true;
				break;
			}
		}
		if ($isWin && $acc->data["dq_type"] == 2 && $acc->data["dq_current"] < $acc->data["dq_outof"]) {
			$stmt = $db->prepare("UPDATE players SET dq_current = dq_current + 1 WHERE ID = :id");
			$stmt->execute([':id' => $acc->data['ID']]);
			$acc->data['dq_current']++;
		}
		$ret[] = "Success:";
		$ret[] = 'ownplayersave.playerSave:' . $acc->getPlayerSave();
		$ret[] = "combatloglist.s:" . $acc->getCombatLog(); // Update logs
		break;
	case 'fortressupgrade':
		$acc = new Account(null, null, false, false);
		$acc->fortressUnitUpgrade(intval($args[0]));
		$ret[] = 'Success:';
		$ret[] = 'ownplayersave.playerSave:' . $acc->getPlayerSave();
		$ret[] = 'unitprice.fortressPrice(3):' . $acc->getTrainUnitsPrice();
		$ret[] = 'upgradeprice.upgradePrice(3):' . $acc->getUpgradeUnitsPrice();
		$ret[] = 'unitlevel(4):' . $acc->getUnitLvls();
		break;
	case 'fortressbuildunitstart':
		$acc = new Account(null, null, false, false);
		$acc->fortressUnitTrain(intval($args[0]), intval($args[1]));
		$ret[] = 'Success:';
		$ret[] = 'ownplayersave.playerSave:' . $acc->getPlayerSave();
		/* ★ DORT PAKET EKSIKTI — egitim ekrani bekleme animasyonundan cikmiyordu.
		   Yanitlar paket paket karsilastirildi (scratchpad/respcmp.php):

		     fortressupgrade (birlik SEVIYE yukseltme, CALISIYOR):
		         Success · playerSave · unitprice · upgradeprice · unitlevel
		     fortressbuildstart (bina insaati, CALISIYOR):
		         Success · playerSave · timestamp
		     fortressbuildunitstart (BOZUK):
		         Success · playerSave                       ← hepsi eksik

		   Ucu de ayni kale ekranini besliyor; birlik sayilari ve fiyatlar
		   degistigi halde istemciye YENILENMIS hali hic gonderilmiyordu.
		   Yanit, calisan kardes eylemin ust kumesi yapildi.
		   ⚠️ Dordu de SALT OKUNUR durum paketi — yan etkisi yok.
		   ⚠️ Arkadasin req.php'si de burada bizimkiyle BIREBIR AYNI (yani onda da
		      eksik); referans dosya "dogru" demek degil (D-187'nin aynisi). */
		$ret[] = 'unitprice.fortressPrice(3):' . $acc->getTrainUnitsPrice();
		$ret[] = 'upgradeprice.upgradePrice(3):' . $acc->getUpgradeUnitsPrice();
		$ret[] = 'unitlevel(4):' . $acc->getUnitLvls();
		$ret[] = 'timestamp:' . $GLOBALS["CURRTIME"];
		break;
	case 'fortressgroupbonusupgrade':
		/* ★ 24 SAAT UYELIK KAPISI — yeni uye lonca etkinligine katilamaz.
		   Anahtar dil paketinde dogrulandi: error_not_24_hours_member_title
		   = "Membership too short". Ayrinti: sf/guild.php */
		sf_guild_require_tenure($playerData);
		// Upgrading this fortress bonus shit
		// Aka hall of knights upgrade
		// By Greg
		$acc = new Account(null, null, false, false);
		$guild = new Guild($acc->data['guild']);
		$hokp = Fortress::getHallOfKnightsPrice($acc->data['hok']);
		if (!$hokp[4]) {
			exit("Success:");
		}
		if ($hokp[2] > $acc->data['wood'] || $hokp[3] > $acc->data['stone']) {
			exit();
		}
		$acc->data['wood'] -= $hokp[2];
		$acc->data['stone'] -= $hokp[3];
		$acc->data['hok'] += 1;
		// Update datas
		$stmt = $db->prepare("UPDATE fortress SET wood = :wood, stone = :stone, hok = :hok WHERE owner = :pid");
		$stmt->execute([
			':wood' => $acc->data['wood'],
			':stone' => $acc->data['stone'],
			':hok' => $acc->data['hok'],
			':pid' => $playerID
		]);
		$ret[] = 'Success:';
		$ret[] = 'ownplayersave.playerSave:' . $acc->getPlayerSave();
		//$ret[] = 'othergroup.groupSave:'.$guild->getGroupSave();
		$ret[] = "fortressGroupPrice.fortressPrice:" . $acc->getHallOfKnightsPriceSave();
		if ($playerGuild > 0) {
			$guild = new Guild($playerGuild);
			if (!empty($guild->data)) {
				$ret[] = 'owngroupsave.groupSave:' . $guild->getGroupSave();
				$ret[] = "owngrouppotion.r:" . $guild->getPotionData();
				$ret[] = "owngroupknights.r:" . $guild->getHokData();
				$ret[] = "owngroupname.r:" . $guild->data['name'];
				$ret[] = "owngroupdescription.s:" . $guild->data['descr'];
				$ret[] = "owngroupmember.r:" . $guild->getMemberList();
				$ret[] = "owngrouprank:" . $guild->getRank();
			}
		}
		break;
	case 'groupfound':
		//create guild
		//arg 0 name
		$acc = new Account(null, null, false, false);
		if ($acc->data['guild'] > 0)
			exit("&error:must leave group first");
		if ($acc->data['silver'] < 1000)
			exit('&Error:need more gold');
		$name = $args[0] ?? '';
		if (preg_match('/[^A-Za-z0-9 ]/', $name))
			exit('&Error:groupname is not available');
		if (strlen($name) > 17)
			exit('&Error:groupname is not available');
		if (strlen($name) < 4)
			exit('&Error:groupname is not available');
		if (is_numeric($name))
			exit('&Error:groupname is not available');
		$qry = $db->prepare('SELECT ID FROM guilds WHERE name = :name');
		$qry->execute([':name' => $name]);
		if ($qry->rowCount() > 0)
			exit('&Error:groupname is not available');
		$qry = $db->prepare('INSERT INTO guilds(name) VALUES(:name)');
		$qry->execute([':name' => $name]);
		$guildID = $db->lastInsertId();
		$acc->data['silver'] -= 1000;
		$acc->data['guild'] = $guildID;
		$acc->data['guild_rank'] = 1;
		$acc->data['event_trigger_count'] = 0;
		$acc->data['guild_fight'] = 0;
		/* ★ 24 SAAT SAYACI — lonca KURMA da bir katilimdir (bkz. sf/guild.php).
		   Kurucuya muafiyet TANINMADI: lonca kurup aninda savasa girmek,
		   kuralin engellemek istedigi istismarin ta kendisi. */
		sf_guild_ensure_schema($db);
		$qry = $db->prepare('UPDATE players SET guild = :guild, guild_rank = 1, silver = :silver, event_trigger_count = 0, guild_fight = 0, guild_joined = :gj WHERE ID = :ID');
		$qry->execute([':guild' => $guildID, ':silver' => $acc->data['silver'], ':gj' => $GLOBALS["CURRTIME"], ':ID' => $acc->data['ID']]);
		$time = $GLOBALS["CURRTIME"];
		$message = '#in#' . $acc->data['name'];
		$qry = $db->prepare("INSERT INTO guildchat(guildID, playerID, message, time, chattime) VALUES(?, ?, ?, ?, 1)");
		$qry->execute([$guildID, $acc->data['ID'], $message, $time]);
		$guild = new Guild($guildID);
		$ret[] = "ownplayersave.playerSave:" . $acc->getPlayerSave();
		$ret[] = 'owngroupsave.groupSave:' . $guild->getGroupSave();
		$ret[] = "owngrouppotion.r:" . $guild->getPotionData();
		$ret[] = "owngroupknights.r:" . $guild->getHokData();
		$ret[] = "owngroupname.r:" . $guild->data['name'];
		$ret[] = "owngroupdescription.s:" . $guild->data['descr'];
		$ret[] = "owngroupmember.r:" . $guild->getMemberList();
		$ret[] = "owngrouprank:" . $guild->getRank();
		$ret[] = 'groupskillprice(6):' . $guild->getUpgradeSkillPriceSave();
		$ret[] = 'timestamp:' . $CURRTIME;
		break;
	case 'playerarenafight':

		$qryArgs = [];
		$fightlog = [];

		// Gegner laden
		$qry = $db->prepare("
			SELECT players.*, guilds.portal AS guild_portal
			FROM players
			LEFT JOIN guilds ON players.guild = guilds.ID
			WHERE players.name = :name
		");
		$qry->bindParam(':name', $args[0]);
		$qry->execute();

		if ($qry->rowCount() == 0)
			exit("&Error:player not found");

		$opponentData = $qry->fetch(PDO::FETCH_ASSOC);

		$stmt = $db->prepare("
			SELECT * FROM items
			WHERE owner = :oid 
			AND slot BETWEEN 10 AND 19
		");
		$stmt->execute([':oid' => $opponentData['ID']]);
		$items = $stmt->fetchAll(PDO::FETCH_ASSOC);

		$opponent = new Player($opponentData, $items);

		$acc = new Account(null, null, false, true);

		if ($acc->data['ID'] == $opponentData['ID'])
			exit('&Error:');

		// ══════════════════════════════════════════════════════════════════════════════
		// ARENA — GUNLUK BEDAVA XP DOVUSU, SONRA MANTAR  (Faz 10 · N4a, 2026-07-26)
		// ══════════════════════════════════════════════════════════════════════════════
		// ESKI DAVRANIS (bug): yalnizca 10 dk cooldown vardi ve cooldown icindeki HER
		// dovuste 1 mantar aliniyordu. Gunluk bedava hak diye bir sey YOKTU, dolayisiyla
		// oyuncu hakki dolmamisken de ucret oduyordu (x.txt N4a).
		//
		// YENI DAVRANIS (kullanicinin tarifi): gunde $arenaFreeXpFightsPerDay (=10) dovus
		// TAMAMEN BEDAVA ve cooldown'a takilmaz. Hak dolduktan sonra ESKI kural aynen
		// devreye girer: cooldown bittiyse bedava, bitmediyse 1 mantar ile atlanir.
		$__arenaToday = (int) date('Ymd', (int) $GLOBALS["CURRTIME"]);
		$__arenaDay = (int) ($acc->data['arena_xp_fights_day'] ?? 0);
		$__arenaUsed = ($__arenaDay === $__arenaToday)
			? max(0, (int) ($acc->data['arena_xp_fights_today'] ?? 0))
			: 0;
		$__arenaFreeMax = max(0, (int) ($GLOBALS['arenaFreeXpFightsPerDay'] ?? 10));
		// ★ D-81: "Fights for XP today" sayacinin ANLAMI — bu hak dolana kadar dovus
		//   XP VERIR. Bayrak asagida odul hesabinda kullaniliyor.
		$__arenaXpFight = false;
		if ($__arenaUsed < $__arenaFreeMax) {
			// BEDAVA HAK — mantar ISTENMEZ, cooldown UYGULANMAZ, sayac artar, XP VERIR.
			$__arenaXpFight = true;
			$__arenaUsed++;
			$acc->data['arena_xp_fights_today'] = $__arenaUsed;
			$acc->data['arena_xp_fights_day'] = $__arenaToday;
			$qryArgs[] = 'arena_xp_fights_today = ' . $__arenaUsed;
			$qryArgs[] = 'arena_xp_fights_day = ' . $__arenaToday;
		} elseif ($acc->data['arena_time'] > $GLOBALS["CURRTIME"]) {
			// Hak bitti + cooldown suruyor → 1 mantar ile atla.
			if ($acc->data['mush'] < 1)
				exit('&Error:need more coins');

			$acc->data['mush']--;
			$qryArgs[] = 'mush = mush - 1';
		} else {
			// Hak bitti + cooldown bitti → bedava, cooldown yeniden baslar.
			$acc->data['arena_time'] = $GLOBALS["CURRTIME"] + 600;
			$qryArgs[] = 'arena_time = ' . $acc->data['arena_time'];
		}

		// Header (Attacker Sicht)
		$headerAtt = "fightheader.fighters:0/0/0/0/1/"
			. $acc->getFightHeader()
			. $opponent->getFightHeader();

		// Header (Defender Sicht) - Muss VOR der Simulation erstellt werden (wegen HP)
		$headerDef = "fightheader.fighters:0/0/0/0/1/"
			. $opponent->getFightHeader()
			. $acc->getFightHeader();

		$simulation = new Simulation($acc, $opponent);
		$simulation->simulate();

		// Honor Berechnung
		if ($opponent->data['honor'] > $acc->data['honor'])
			$honor = min(200, 100 + round(($opponent->data['honor'] - $acc->data['honor']) / 20));
		else
			$honor = max(0, 100 + round(($opponent->data['honor'] - $acc->data['honor']) / 20));

		$rewardLog = array_fill(0, 21, 0);

		$winFlag = 0;
		$playerHonorDelta = 0;

		// ══════════════════════════════════════════════════════════════════════════
		// SAVAS SONUCU EKRANI — battlereward alanlari  (Faz 10 · N4a devami, D-81)
		// ══════════════════════════════════════════════════════════════════════════
		// Alan haritasi `battlerewardDataType` [MessageOrder] ozniteliklerinden
		// cikarildi (scratchpad/il2cpp_attrs.php):
		//   0 won · 1 fightnr · 2 gold · 3 exp · 4 coins · 5 honor · 6 grouphonor
		//   7 rankold · 8 ranknew · 9-20 item
		// Eskiden yalniz [0] ve [5] doluyordu → ekranda SADECE honor gorunuyordu.
		// "X ranks gained/lost" satirini client rankold-ranknew farkindan uretiyor,
		// bu yuzden sira DEGISMESE BILE ikisi de gonderilmeli.
		$rewardLog[1] = 1; // fightnr — orijinal sunucu HAR'inda arena dovusunde 1
		$__rankOld = sf_get_player_honor_rank($db, (int) $acc->data['ID'], (int) $acc->data['honor']);
		// Dovus kaydina (endlog) da yazilir ki SONRADAN IZLENEN dovuste de ayni
		// satirlar cikabilsin — eskiden kayitta yalniz win/honor vardi (D-82).
		$__arenaExpGained = 0;
		$__arenaGoldDelta = 0;
		// Rakibin sira degisimi de kaydedilir: SALDIRILAN oyuncu dovusu sonradan
		// izlediginde onun ekraninda da "ranks gained/lost" ciksin (D-82).
		// ⚠️ Kalkan aciksa saldiranin kaybi 0 olur ama rakibin kazanci DEVAM EDER →
		//    iki delta ayri tutulmali, biri digerinin eksisi DEGIL.
		$__oppHonorDelta = 0;
		$__oppRankOld = sf_get_player_honor_rank($db, (int) $opponent->data['ID'], (int) $opponent->data['honor']);

		if ($simulation->winnerID == $acc->data['ID']) {

			$winFlag = 1;
			$rewardLog[0] = 1;
			$rewardLog[5] = $honor;
			$playerHonorDelta = (int) $honor;

			$qryArgs[] = "fightswon = fightswon + 1";
			$qryArgs[] = "honor = honor + :honor";
			$params[':honor'] = (int) $honor;

			// XP + ganimet HER galibiyette verilir.  (D-84)
			// Gunluk bedava "XP dovusu" hakki (ekrandaki N/10) dolduktan SONRA oyuncular
			// mantar odeyip / cooldown bekleyip dovusmeye devam ediyor; o dovuslerde de
			// XP-altin bekleniyor (kullanici karari). Kota sonrasi icin AYRI carpan:
			//   1.0 = bedava haktakiyle ayni odul (varsayilan)
			//   0.0 = eski davranis (kota sonrasi yalniz honor)
			$__arenaRewardMult = $__arenaXpFight
				? 1.0
				: max(0.0, (float) ($GLOBALS['arenaRewardAfterFreeQuotaFactor'] ?? 1.0));
			if ($__arenaRewardMult > 0.0) {
				[$__arenaExp, $__arenaGold] = Account::getArenaFightReward((int) $acc->data['lvl']);
				$__arenaExp = (int) round($__arenaExp * $__arenaRewardMult);
				$__arenaGold = (int) round($__arenaGold * $__arenaRewardMult);
				if ($__arenaExp > 0) {
					$rewardLog[3] = $__arenaExp;
					$__arenaExpGained = $__arenaExp;
					$acc->addExp($__arenaExp);           // boost + seviye atlama + basarimlar
					$qryArgs[] = "exp = " . (int) $acc->data['exp'];
					$qryArgs[] = "lvl = " . (int) $acc->data['lvl'];
				}
				if ($__arenaGold > 0) {
					$rewardLog[2] = $__arenaGold;
					$__arenaGoldDelta = $__arenaGold;
					$acc->data['silver'] = (int) $acc->data['silver'] + $__arenaGold;
					$qryArgs[] = "silver = " . (int) $acc->data['silver'];
				}
			}

			// Achievement 13 counter: arena wins in one day.
			$meta = sf_get_account_achi_meta($acc);
			$todayAchi = Misc::getNow();
			if ((int) ($meta['arena_win_day'] ?? -1) !== $todayAchi) {
				$meta['arena_win_day'] = $todayAchi;
				$meta['arena_wins_today'] = 0;
			}
			$meta['arena_wins_today'] = max(0, (int) ($meta['arena_wins_today'] ?? 0)) + 1;
			sf_set_account_achi_meta($acc, $meta);
			sf_save_account_achi_data($acc);

			$stmt = $db->prepare("UPDATE players SET honor = GREATEST(0, honor - :h) WHERE ID = :id");
			$stmt->execute([':h' => (int) $honor, ':id' => $opponent->data['ID']]);
			$__oppHonorDelta = -(int) $honor;

		} else {

			$honor = 200 - $honor;

			/* ★ HONOR KALKANI (ROADMAP F-11, sf/honor_shield.php).
			   Kalkan açıksa oyuncunun honor KAYBI uygulanmaz. Rakibin kazancı
			   (aşağıdaki UPDATE) BİLEREK korunur — kalkan kendi kaybını engeller,
			   rakibin hak ettiğini çalmaz. Kalkan yoksa davranış birebir eskisi gibi. */
			$__honorShielded = function_exists('sf_honor_shield_active')
				&& sf_honor_shield_active($acc->data);

			if ($__honorShielded) {
				$rewardLog[5] = 0;
				$playerHonorDelta = 0;
			} else {
				$rewardLog[5] = '-' . $honor;
				$playerHonorDelta = -(int) $honor;

				$qryArgs[] = "honor = GREATEST(0, honor - :honor_lost)";
				$params[':honor_lost'] = (int) $honor;
			}

			// ★ GANIMET KAYBI — "%1 lost" (dil anahtari `fight_result_gold_lost`).
			//   Client ayni `gold` alanini (dizin 2) NEGATIF gorunce "lost" yaziyor;
			//   yani satirin ekranda cikmasi icin altin GERCEKTEN dusulmeli.
			//   ⚠️ Orijinal oyunda arena yenilgisinde altin kaybi YOK; bu kullanicinin
			//      istegi (D-82) ve `$arenaGoldLossFactor = 0.0` ile tamamen kapanir.
			//   Honor kalkani aktifse ceza da uygulanmaz (kalkanin anlami budur).
			if (!$__honorShielded) {
				$__arenaLoss = (int) max(0, round(((float) ($GLOBALS['arenaGoldLossFactor'] ?? 0.0)) * (int) $acc->data['silver']));
				if ($__arenaLoss > 0) {
					$rewardLog[2] = '-' . $__arenaLoss;
					$__arenaGoldDelta = -$__arenaLoss;
					$acc->data['silver'] = max(0, (int) $acc->data['silver'] - $__arenaLoss);
					$qryArgs[] = "silver = " . (int) $acc->data['silver'];
				}
			}

			$stmt = $db->prepare("UPDATE players SET honor = honor + :h WHERE ID = :id");
			$stmt->execute([':h' => (int) $honor, ':id' => $opponent->data['ID']]);
			$__oppHonorDelta = (int) $honor;
		}

		// Arena Gegner Reset
		for ($i = 1; $i <= 3; $i++) {
			$qryArgs[] = "arena_nme$i = 0";
		}

		$stmt = $db->prepare("UPDATE players SET " . join(',', $qryArgs) . " WHERE ID = :id");
		$stmt->execute(array_merge($params ?? [], [':id' => $playerID]));

		// Sira DEGISIMI — honor guncellendikten SONRA olculur (rakibin honor'u da
		// degistigi icin yeni sira ancak simdi dogru cikar). D-81.
		$rewardLog[7] = $__rankOld;
		$rewardLog[8] = sf_get_player_honor_rank($db, (int) $acc->data['ID'], max(0, (int) $acc->data['honor'] + $playerHonorDelta));
		$acc->data['honor'] = max(0, (int) $acc->data['honor'] + $playerHonorDelta);

		// Fightlog Strings bauen
		$fightR = $simulation->fightLog;     // comma separated
		$winnerID = (int) $simulation->winnerID;

		$attId = (int) $acc->data['ID'];
		$defId = (int) $opponent->data['ID'];
		$time = (int) $GLOBALS["CURRTIME"];

		// Attacker Log (wie Simulation)
		$fightlogAtt = $headerAtt
			. "&fight.r:" . $fightR
			. "&winnerid:" . $winnerID;

		// ===============================
		// Defender Log: Header drehen + IDs in fight.r tauschen + winnerid tauschen
		// ===============================


		$fightRDef = $fightR;
		$winnerDef = $winnerID;

		$fightlogDef = $headerDef
			. "&fight.r:" . $fightRDef
			. "&winnerid:" . $winnerDef;

		// ===============================
		// Logs speichern (2 EintrÃ¤ge)
		// endlog: 0/<winFlag>/<honorDelta>/<enemyId>
		// ===============================
		try {

			// endlog: 0/<winFlag>/<honorDelta>/<enemyId>[/<exp>/<goldDelta>/<rankold>/<ranknew>]
			// ⚠️ Ek alanlar SONA eklendi → eski kayitlar (4 alanli) bozulmadan okunur.
			$endLogAtt = "0/$winFlag/$playerHonorDelta/$defId"
				. "/$__arenaExpGained/$__arenaGoldDelta/" . (int) $rewardLog[7] . "/" . (int) $rewardLog[8];
			$__oppRankNew = sf_get_player_honor_rank($db, (int) $opponent->data['ID'], max(0, (int) $opponent->data['honor'] + $__oppHonorDelta));
			$endLogDef = "0/" . (1 - $winFlag) . "/" . $__oppHonorDelta . "/$attId"
				. "/0/0/$__oppRankOld/$__oppRankNew";

			$db->beginTransaction();

			$ins = $db->prepare("
				INSERT INTO playerfightlogs
				(attacker, defender, log, endlog, time, save)
				VALUES (:att, :def, :log, :endlog, :time, 0)
			");

			// Angreifer
			$ins->execute([
				':att' => $attId,
				':def' => $defId,
				':log' => $fightlogAtt,
				':endlog' => $endLogAtt,
				':time' => $time
			]);

			// Verteidiger
			$ins->execute([
				':att' => $defId,
				':def' => $attId,
				':log' => $fightlogDef,
				':endlog' => $endLogDef,
				':time' => $time
			]);

			$db->commit();

		} catch (Throwable $e) {
			if ($db->inTransaction())
				$db->rollBack();
		}

		// Response an den Attacker
		$ret[] = $fightlogAtt;
		$ret[] = "Success:";
		$ret[] = "fightresult.battlereward:" . join("/", $rewardLog) . "/";
		$ret[] = "ownplayersave.playerSave:" . $acc->getPlayerSave();
		$ret[] = "combatloglist.s:" . $acc->getCombatLog();
		$ret[] = "timestamp:" . $GLOBALS["CURRTIME"];

		// ACHIEVEMENT CHECK
		if (isset($acc) && $acc instanceof Account) {
			foreach ($acc->handleContextualUpdates() as $r)
				$ret[] = $r;
		}

		break;


	case 'wheeloffortune':
		try {
			// Wheel of fortune by Greg
			$qry = $db->prepare("SELECT lvl, wheelcounts, newwheel, mush, luckycoin, wheelcount_points, dq_type, dq_current, dq_outof FROM players WHERE ssid = :ssid");
			$qry->bindParam(':ssid', $ssid);
			$qry->execute();
			$prpa = $qry->fetch(PDO::FETCH_ASSOC);
			$prlvl = $prpa['lvl'];

			/* ⚠️ D-164 GERI ALINDI — burada bir hata YOK.
			   `&Error:need more gold` ham metin DEGIL, istemcide gomulu bir
			   ANAHTAR: cark baglaminda **"no more spins today"** olarak
			   ciziliyor (kullanici oyun ici dogruladi). Yani mesaj ZATEN dogru.
			   ⛔ Anahtari degistirmek calisan bir metni bozardi — DOKUNMA. */
			if ($prpa['wheelcounts'] >= 40)
				exit("&Error:need more gold");

			/* ★ BUG: "cark 10 mantar dedi ama 9 geldi".
			   Gunun ilk cevirimi bedava; sonrakiler 10 lucky coin ya da 1 MANTAR.
			   Mantarla odenen bir cevirimde MANTAR DILIMI cikarsa oyuncu once 1
			   mantar odemis, sonra 10 kazanmis oluyordu ⇒ kasada net +9, ama
			   `wheelresult` paketi 10 yaziyordu. Ekrandaki sayi ile kasadaki artis
			   birbirini tutmuyordu.
			   COZUM: mantarla odenen bedeli hatirla; odul MANTAR ise bedeli geri
			   ver (asagida `case 5`). Boylece "10 yazan yerde net +10" olur.
			   Diger odul turlerinde (gold/xp/odun/tas/yem) bedel duruyor — orada
			   zaten farkli para birimleri, karisiklik yok. */
			$mushSpinCost = 0;
			if ($prpa['newwheel'] > $GLOBALS["CURRTIME"]) {
				if ($prpa['luckycoin'] >= 10) {
					$prpa['luckycoin'] -= 10;
					$stmt = $db->prepare("UPDATE players SET luckycoin = luckycoin - 10 WHERE ID = :pid");
					$stmt->execute([':pid' => $playerID]);
				} else {
					$prpa['mush'] -= 1;
					if ($prpa['mush'] < 0)
						exit("&Error:need more coins");
					$stmt = $db->prepare("UPDATE players SET mush = mush - 1 WHERE ID = :pid");
					$stmt->execute([':pid' => $playerID]);
					$mushSpinCost = 1;
				}
			}

			$prpa['newwheel'] = strtotime('tomorrow');
			$db->prepare("UPDATE players SET wheelcounts = wheelcounts + 1, newwheel = :nw WHERE ID = :id")->execute([":nw" => $prpa['newwheel'], ":id" => $playerID]);
			$prpa['wheelcount_points'] += 1;
			$db->prepare("UPDATE players SET wheelcount_points = :pts WHERE ID = :id")->execute([":pts" => $prpa['wheelcount_points'], ":id" => $playerID]);

			if ($prpa["dq_type"] == 8 && $prpa["dq_current"] < $prpa["dq_outof"]) {
				$db->prepare("UPDATE players SET dq_current = dq_current + 1 WHERE ID = :id")->execute([":id" => $playerID]);
			}

			// Fortress data with fallback
			$qry = $db->prepare("SELECT b0, wood, stone FROM fortress WHERE owner = :pid");
			$qry->bindParam(':pid', $playerID);
			$qry->execute();
			$fortdata = $qry->fetch(PDO::FETCH_ASSOC);
			if (!$fortdata) {
				$fortdata = ['b0' => 0, 'wood' => 0, 'stone' => 0];
				$db->prepare("INSERT IGNORE INTO fortress (owner, b0, wood, stone) VALUES (:pid,0,0,0)")
					->execute([':pid' => $playerID]);
			}

			$acc = new Account(null, null, false, false);
			/* ⚠️ 6 = PET YEMI — YENI (D-145).
			   ONCEDEN `rand(1, 5)` idi ve carkin **slot 5 dilimi HIC gelmiyordu**.
			   Kanit: log acikken 20 cevirim yapildi, gelen slotlar 0,1,2,3,4,6,7,8,9 —
			   slot 5 bir kez bile cikmadi. Sebep: kod 5 odul turu uretiyordu ama
			   `$bonus`+`$normal`+mantar toplami 9 slot kapliyordu; 10. dilimin
			   karsiligi yoktu. Kullanici o dilimin **meyve (pet yemi)** oldugunu
			   soyledi — cark gorselindeki "meyve 3x" dilimi. */
			/* ══ CARK v2 DILIM HARITASI — OLCULDU, TAHMIN DEGIL (2026-08-09) ══════
			   Oyuncu carki v2 ise (`players.wheel = 1`) dilim duzeni v1'den FARKLI:
			   dil paketi `feature_unlock_wheel_text` diyor ki v2'de **ruh, arcane ve
			   meyve** dilimleri VAR. Sunucu ise v1 varsayimiyla sabit numara
			   gonderiyordu ⇒ client ruh dilimini cizip animasyonu oynatiyor, kasaya
			   odun/altin giriyordu. ("1m+ ruh cikti ama hesaba gecmedi.")

			   OLCUM (6 cevirim, log + oyuncunun gordugu):
			     dilim 0 → mantar  ✔   dilim 2 → XP  ✔   dilim 5 → "?" torbasi ✘
			   Bu iki sabit nokta + carkin ekran goruntusu numaralandirmayi cozdu:
			   **tepeden SAAT YONUNUN TERSINE**, cift dilimler kaynak, tek dilimler ozel:

			     0 mantar · 1 ARCANE · 2 XP · 3 MEYVE · 4 altin
			     5 SURPRISE (client sabiti `ResultSurpriseItem` — "?" torbasi)
			     6 odun · 7 (tanimlanamadi) · 8 tas · 9 RUH

			   Eski kodun "bonus" dilimleri (0,2,4,6,8) ZATEN DOGRUYDU; yanlis olan
			   "normal" dilimlerdi (9,7,1,3) ve pet yemi icin kullanilan 5'ti.
			   ⚠️ 7 HALA KULLANILMIYOR — ne oldugu kanitlanmadi. Kanitlanmamis
			      dilime odul baglamak D-145'in (manken) tekrari olurdu.
			   ✔ 5 = "?" torbasi ARTIK BAGLI: epic esya (asagida $r == 9). */
			/* ═══ ISTEMCININ ODUL KIMLIKLERI — global-metadata.dat, WheelScreen ══
			   `ResultLocaPrefix = "wheel_result_"` ve on adet kimlik:
			     gold · wood · stones · souls · mushroom · exp · arcane
			     surprise · petfood · petfoodnew
			   Ilk YEDISININ dil paketinde `wheel_result_<kimlik>` METNI VAR
			   (olculdu: sfgame_en.bin, 7/7). Son UCUNUN metni YOK — cunku onlar
			   metin degil ESYA odulu; istemci `prizeSlotIndex` alanini kullanip
			   CANTADAKI esyayi okuyup ciziyor.
			   ⇒ Bu iki dilimde `wheelresult`in 2. degeri MIKTAR DEGIL,
			      **canta yuvasi + 1**. (1 gonderilince 0. yuvadaki zirh cizilmisti.)
			   Ayrica `WheelType` enum'u: Normal=0 · New=1 · NewWithFruit=2. */
			$wheelV2 = ((int) ($acc->data['wheel'] ?? 0) === 1);

			if ($wheelV2) {
				// 1=Gold 2=XP 3=Wood 4=Stone 5=Mushroom 6=PetFood 7=Souls 8=Arcane 9=EPIC ESYA
				/* ★ EPIC ESYA (dilim 5, "?" torbasi) — D-188'de "carkta epic yolu HIC
				   YOK, yani artirilacak taban yok" diye acik birakilan bosluk.
				   Epic Good Luck Extravaganza'nin ikinci vaadi tam buydu:
				   *"Increased chance of an epic from the wheel of fortune."*
				   Taban %3, olay acikken %10. TEK SATIR: dengelemek isterseniz
				   burayi degistirin, baska hicbir yer bu sayiyi bilmiyor. */
				$__wheelEpicChance = (function_exists('sf_event_on') && sf_event_on('epic_gamble')) ? 10 : 3;
				$r = (rand(1, 100) <= $__wheelEpicChance) ? 9 : rand(1, 8);
				$more = true;                 // v2'de her dilim tek: gorseldeki 2x/5x carpanlari
				$bonus = [4, 2, 6, 8];        // altin, XP, odun, tas
				$normal = [4, 2, 6, 8];       // ayni dilimler — v2'de "kucuk" varyant YOK
			} else {
				$r = rand(1, 6); // 1=Gold, 2=XP, 3=Wood, 4=Stone, 5=Mushroom, 6=PetFood
				$more = rand(1, 3) == 3 ? true : false;
				$bonus = [4, 2, 6, 8];
				$normal = [9, 7, 1, 3];
			}
			$waa = 0;
			$muu = 0;

			$fortLevel = max(1, (int) ($fortdata['b0'] ?? 0));
			$fortWood = (int) ($fortdata['wood'] ?? 0);
			$fortStone = (int) ($fortdata['stone'] ?? 0);

			if ($more) {
				switch ($r) {
					case 1:
						$waa = $bonus[0];
						$muu = (int) round(Account::getQuestGold($prlvl, $goldbonus) * 4);
						break;
					case 2:
						$waa = $bonus[1];
						// Use wheel quest scaling like the original flow; avoid zero XP.
						$muu = (int) ($acc->generateQuest($prlvl, 0, 2)['exp'] ?? 0);
						if ($muu <= 0)
							$muu = 1;
						break;
					case 3:
						$waa = $bonus[2];
						$muu = (int) floor((Fortress::getGlobalMaxResources(1, $fortLevel) / 7) * (rand(1000, 1100) / 1000));
						if ($muu <= 0)
							$muu = 1;
						break;
					case 4:
						$waa = $bonus[3];
						$muu = (int) floor((Fortress::getGlobalMaxResources(2, $fortLevel) / 7) * (rand(1000, 1100) / 1000));
						if ($muu <= 0)
							$muu = 1;
						break;
				}
			} else {
				switch ($r) {
					case 1:
						$waa = $normal[0];
						$muu = (int) round(Account::getQuestGold($prlvl, $goldbonus) * 2);
						break;
					case 2:
						$waa = $normal[1];
						// Use wheel quest scaling like the original flow; avoid zero XP.
						$muu = (int) ($acc->generateQuest($prlvl, 0, 1)['exp'] ?? 0);
						if ($muu <= 0)
							$muu = 1;
						break;
					case 3:
						$waa = $normal[2];
						$muu = (int) floor((Fortress::getGlobalMaxResources(1, $fortLevel) / 7) * (rand(500, 550) / 1000));
						if ($muu <= 0)
							$muu = 1;
						break;
					case 4:
						$waa = $normal[3];
						$muu = (int) floor((Fortress::getGlobalMaxResources(2, $fortLevel) / 7) * (rand(500, 550) / 1000));
						if ($muu <= 0)
							$muu = 1;
						break;
				}
			}
			if ($r == 5) {
				$waa = 0;
				$muu = 10 + (10 * floor($prlvl / 100));
				if ($muu <= 0)
					$muu = 1;
			}

			/* ─── PET YEMI — carkin 10. dilimi (slot 5)  (D-145) ─────────────────
			   Miktar takvimdeki pet odulu ile AYNI olceklemeyi kullaniyor
			   (`sf_calendar_resolve_reward` case 16-20): seviye/15, en cok 10.
			   Iki yerde iki farkli formul olsa oyuncu tutarsizlik gorurdu.

			   ⚠️ Pet ozelligi ACILMAMISSA (lvl < 75) yem verilmez — kullanamayacagi
			      bir sey vermek odulu bosa harcamaktir. O durumda mantara dusuluyor;
			      mantar her seviyede ise yarar. */
			/* ═══ v2'YE OZEL DILIMLER: RUH ve ARCANE ═══════════════════════════
			   Ikisi de v1 carkinda YOK. Yalniz `$wheelV2` iken uretiliyor.
			   ⚠️ Ozelligi ACILMAMIS oyuncuya verilmez (yeraltı yoksa ruh, demirci
			      yoksa arcane) — kullanamayacagi bir odul dilimi bosa harcar.
			      O durumda mantara dusuluyor, mantar her seviyede ise yarar
			      (pet yemindeki `lvl < 75` dalinin ayni mantigi). */
			$soulGain = 0; $arcaneGain = 0;
			if ($r == 7) {   // RUH — dilim 9
				$__hasUw = (int) $db->query("SELECT COUNT(*) FROM underworld WHERE owner = " . (int) $playerID)->fetchColumn() > 0;
				if ($__hasUw) {
					$waa = 9;
					$soulGain = max(1, (int) round(Account::getQuestGold($prlvl, $goldbonus) / 100));
					$muu = $soulGain;
				} else {
					$r = 5; $waa = 0;
					$muu = max(1, 10 + (10 * (int) floor($prlvl / 100)));
				}
			} elseif ($r == 8) {   // ARCANE — dilim 1
				$waa = 1;
				$arcaneGain = max(1, (int) floor($prlvl / 4));
				$muu = $arcaneGain;
			}

			/* ★★ MEYVE DILIMI — ESYA CIZILIYOR, SAYI DEGIL (2026-08-10) ═══════════
			   Eski hal `wheelresult:3/<miktar>` gonderiyordu. Istemci o ikinci
			   degeri MIKTAR sanmiyor, **canta yuvasi + 1** olarak okuyor
			   (yukaridaki kimlik notu) ⇒ ekranda meyve yerine cantadaki rastgele
			   esya ciziliyordu. Sayac dogru artiyordu, GORUNTU yalandi.

			   YENI AKIS — uc adim:
			     1) bos canta yuvasina GECICI meyve esyasi (tip 16, item_id 31..35),
			     2) `food_*` sayaci +1  → pet sekmesi ANINDA dogru,
			     3) playerSave uretildikten SONRA gecici esya SILINIR.
			   3. adim sart: bu kod tabaninda cantadaki meyve esyasinin HICBIR
			   kullanimi yok (gorev yolu da esyayi saklamiyor — account.php:3760
			   dogrudan sayaci artirip esyayi yalnizca GOSTERIYOR). Birakirsak
			   oyuncunun cantasinda ise yaramaz bir meyve kalir.

			   ⚠️ MIKTAR 1: ekranda TEK esya ciziliyor ve pakette ikinci bir sayi
			      YOK. Daha fazla vermek "ekranda gorunen ≠ kasaya giren" olurdu —
			      mantar diliminde yasanan hatanin (yukaridaki $mushSpinCost notu)
			      birebir aynisi.
			   ⚠️ Canta doluysa esya konulamaz ⇒ mantara duser. Cevirim zaten
			      odendi; oyuncuyu eli bos gondermiyoruz (lvl<75 dalinin mantigi). */
			$petFoodField = null;
			$petFoodAmount = 0;
			$petFoodTempSlot = null;     // silinecek gecici esyanin yuvasi
			$petFoodTempItemId = null;
			if ($r == 6) {
				$__fruitSlot = ((int) $prlvl >= 75) ? $acc->getFreeBackpackSlot() : false;
				if ($__fruitSlot !== false && $__fruitSlot < 5) {
					$fruitMap = ['food_black', 'food_orange', 'food_green', 'food_red', 'food_blue'];
					$__fruitIdx = array_rand($fruitMap);            // 0..4
					$petFoodField = $fruitMap[$__fruitIdx];
					$petFoodAmount = 1;
					$petFoodTempSlot = (int) $__fruitSlot;
					/* item_id 31..35 = siyah/turuncu/yesil/kirmizi/mavi meyve.
					   Esleme account.php:3761'deki `item_id - 30` switch'i ile AYNI. */
					$petFoodTempItemId = 31 + (int) $__fruitIdx;
					$acc->insertItem([
						'type' => 16, 'item_id' => $petFoodTempItemId,
						'dmg_max' => 0, 'dmg_min' => 0,
						'a1' => 0, 'a2' => 0, 'a3' => 0, 'a4' => 0, 'a5' => 0, 'a6' => 0,
						'value_silver' => 0, 'value_mush' => 0,
					], $petFoodTempSlot);
					/* ⚠️ v2'de meyve dilimi **3**, v1'deki 5 DEGIL. 5 = surprise
					   ("?" torbasi) — oyuncu tam bunu goruyordu. */
					$waa = $wheelV2 ? 3 : 5;
					$muu = $petFoodTempSlot + 1;
				} else {
					/* Pet ozelligi yok (lvl<75) ya da canta dolu → mantar dilimi (slot 0) */
					$r = 5;
					$waa = 0;
					$muu = 10 + (10 * (int) floor($prlvl / 100));
					if ($muu <= 0)
						$muu = 1;
				}
			}

			/* ★★ EPIC ESYA — dilim 5, "?" torbasi (istemci sabiti ResultSurpriseItem)
			   Esya GERCEKTEN cantada KALIR (meyvenin tersine): epic esya oyuncunun
			   isine yarayan bir odul, gosterimlik degil.
			   Uretim D-189'daki ZAR yoluyla BIREBIR ayni cagri — ikinci bir "epic
			   uretme" varyanti yazmak D-15'teki "iki kaynak zamanla sapar" hatasi
			   olurdu: `place='dungeon'` + epicCa=100 ⇒ sf/item.php icinde
			   $epicChance = 100.
			   ⚠️ Canta doluysa esya URETILMEZ (D-188'in canta notu) ⇒ mantara duser. */
			if ($r == 9) {
				$__epicSlot = $acc->getFreeBackpackSlot();
				if ($__epicSlot === false || $__epicSlot >= 5) {
					$r = 5;
					$waa = 0;
					$muu = max(1, 10 + (10 * (int) floor($prlvl / 100)));
				} else {
					$__epicItem = Item::genItem(rand(1, 10), $acc->lvl, $acc->class, 100, 0, 'dungeon');
					$acc->insertItem($__epicItem, $__epicSlot);
					$waa = 5;                       // "?" torbasi dilimi
					$muu = (int) $__epicSlot + 1;   // MIKTAR DEGIL: canta yuvasi + 1
				}
			}

			// Apply rewards
			switch ($r) {
				case 1:
					$stmt = $db->prepare("UPDATE players SET silver = silver + :val WHERE ID = :pid");
					$stmt->execute([':val' => $muu, ':pid' => $playerID]);
					break;
				case 2:
					$acc->addExp($muu);
					$stmt = $db->prepare("UPDATE players SET exp = :exp, lvl = :lvl WHERE ID = :pid");
					$stmt->execute([':exp' => $acc->data['exp'], ':lvl' => $acc->data['lvl'], ':pid' => $playerID]);
					break;
				/* ★★ VERI KAYBI BUGU (2026-08-09) — "cark odun/tas verdi ama VARIMI ALDI".
				   ESKI HAL: mutlak yazim.  wood = min($fortWood + $muu, $maxWood)
				   Iki ayri sekilde kaybettiriyordu:
				     1) `$maxWood` = `getGlobalMaxResources(1, b0)`. Ana bina seviyesi
				        dusuk oyuncuda bu 900 gibi kucuk bir sayi. Ama odun BASKA
				        kaynaklardan (Hellevator, olaylar, sandiklar) bu tavani ASARAK
				        birikebiliyor. Boyle bir oyuncu carkta odun dilimine dusunce
				        satir `wood = 900` olarak EZILIYOR → yuz binlerce odun siliniyor.
				     2) `$fortWood` istegin BASINDA okunmus bir anlik deger; ayni istek
				        icinde baska bir kod odunu degistirirse mutlak yazim onu da eziyor.
				   YENI HAL: goreli (`wood + :gain`) yazim, SQL icinde kirpma ile:
				     · tavani asamaz,
				     · zaten tavanin ustundeyse HIC AZALMAZ (GREATEST(wood, :max)),
				     · okuma ile yazma arasinda yaris yok. */
				/* ★ Cark KALE DISI kaynak ⇒ once GIZLI DEPOYA (D-197).
				   Yukarida anlatilan goreli-yazim + kirpma korumasi
				   `Fortress::addOutsideResources` icinde aynen duruyor. */
				case 3:
					Fortress::addOutsideResources($db, (int) $playerID, max(0, (int) $muu), 0);
					break;
				case 4:
					Fortress::addOutsideResources($db, (int) $playerID, 0, max(0, (int) $muu));
					break;
				case 5:
					/* `+ $mushSpinCost` = bu cevirim icin odenen mantarin iadesi.
					   Bedava cevirimde 0'dir, dolayisiyla ekstra bir sey vermez. */
					$stmt = $db->prepare("UPDATE players SET mush = mush + :val WHERE ID = :pid");
					$stmt->execute([':val' => $muu + $mushSpinCost, ':pid' => $playerID]);
					break;
				case 6:
					/* ⚠️ Kolon adi degiskenden geliyor ama PARAMETRE OLARAK BAGLANAMAZ
					   (SQL'de kolon adi yer tutucu kabul etmez). Bu yuzden ad
					   YUKARIDAKI SABIT LISTEDEN seciliyor ve burada bir kez daha
					   dogrulaniyor — disaridan gelen hicbir veri buraya giremez. */
					/* ⚠️ ARTIK `$muu` DEGIL `$petFoodAmount`. `$muu` bu dilimde
					   MIKTAR degil canta yuvasi+1 tasiyor; oraya baglamak yuva 3'e
					   dusen oyuncuya 4 meyve verirdi. */
					$__allowedFood = ['food_black', 'food_orange', 'food_green', 'food_red', 'food_blue'];
					if ($petFoodField !== null && $petFoodAmount > 0 && in_array($petFoodField, $__allowedFood, true)) {
						$stmt = $db->prepare("UPDATE players SET {$petFoodField} = {$petFoodField} + :val WHERE ID = :pid");
						$stmt->execute([':val' => (int) $petFoodAmount, ':pid' => $playerID]);
					}
					break;
				case 7:
					/* RUH — `underworld.soul`. Goreli yazim: ayni istek icinde baska
					   bir kod ruhu degistirse bile kaybolmaz (carkin odun/tas
					   VERI KAYBI bugundan alinan ders, bkz. case 3/4). */
					$db->prepare("UPDATE underworld SET soul = soul + :val WHERE owner = :pid")
						->execute([':val' => max(0, (int) $soulGain), ':pid' => $playerID]);
					break;
				case 8:
					/* ARCANE — `players.blacksmith` = "metal/arcane/..." tek metin alani.
					   Kolon sayisal olmadigi icin SQL'de toplanamaz; parcalanip
					   yeniden kuruluyor. Bicim BOZULMAMALI: eksik parcalar korunur. */
					$__bs = explode('/', (string) ($acc->data['blacksmith'] ?? '0/0'));
					$__bs[1] = (string) (((int) ($__bs[1] ?? 0)) + max(0, (int) $arcaneGain));
					$db->prepare("UPDATE players SET blacksmith = :bs WHERE ID = :pid")
						->execute([':bs' => implode('/', $__bs), ':pid' => $playerID]);
					break;
				case 9:
					/* EPIC ESYA — odul zaten `insertItem` ile verildi (yukarida).
					   Burada yapilacak bir kasa islemi YOK; case yine de duruyor ki
					   "9 unutulmus mu?" diye bakan bir sonraki kisi aramasin. */
					break;
			}

			/* ⓘ TESHIS (2026-08-09): "carkta 1M+ ruh cikti ama hesaba gecmedi".
			   Sunucunun odul tablosunda RUH DILIMI YOK (1=altin 2=xp 3=odun 4=tas
			   5=mantar 6=pet yemi). Yani client BIZIM gonderdigimiz dilim numarasini
			   kendi tablosuyla cizerken farkli bir odul gosteriyor olabilir —
			   ozellikle `players.wheel = 1` (Cark v2) oyuncularinda, cunku v2'nin
			   dilim duzeni v1'den farkli ve sunucu bu ayrimi HIC yapmiyor.
			   Dilim haritasini kanitlamadan odul eklemek D-145'teki hatayi tekrarlar,
			   o yuzden once olcuyoruz: her cevirimde cark tipi + gonderilen dilim +
			   gercekten verilen odul loglanir. Birkac cevirimden sonra oyun-ici
			   goruntu ile bu log karsilastirilinca harita kesinlesir. */
			if (function_exists('sf_log_game_event')) {
				sf_log_game_event('wheel.spin', [
					'player_id' => (int) $playerID,
					'wheel_type' => (int) ($acc->data['wheel'] ?? 0),
					'slot_sent' => (int) $waa,
					'reward_kind' => (int) $r,   // 1=gold 2=xp 3=wood 4=stone 5=mush 6=petfood 7=souls 8=arcane 9=epic
					/* ⚠️ 6 (meyve) ve 9 (epic) dilimlerinde bu deger MIKTAR DEGIL,
					   canta yuvasi + 1. Logu okurken karistirmayin. */
					'amount' => (int) $muu,
					'petfood_given' => (int) $petFoodAmount,
					'paid_mush' => (int) $mushSpinCost,
				]);
			}

			$acc = new Account(null, null, false, false);
			$ret[] = "Success:";
			$ret[] = "wheelresult(2):{$waa}/{$muu}";
			$ret[] = 'ownplayersave.playerSave:' . $acc->getPlayerSave();

			/* ★ GECICI MEYVE ESYASI SILINIYOR — playerSave URETILDIKTEN SONRA.
			   Sira onemli: istemci odul animasyonunu YUKARIDAKI save'den okuyor,
			   yani meyvenin o pakette DURMASI sart. Silme ondan sonra oluyor ki
			   oyuncunun cantasinda ise yaramaz bir meyve esyasi kalmasin.
			   Sayac (`food_*`) zaten guncellendi ve asagidaki `resources:` paketi
			   pet sekmesini ayni yanitta tazeliyor.
			   ⚠️ Silme KOSULLARI dar tutuldu (yuva + tip + item_id): oyuncunun
			      ayni yuvadaki baska bir esyasini asla silemez. */
			if ($petFoodTempSlot !== null && $petFoodTempItemId !== null) {
				$db->prepare("DELETE FROM items WHERE owner = :pid AND slot = :slot AND type = 16 AND item_id = :iid LIMIT 1")
					->execute([':pid' => $playerID, ':slot' => (int) $petFoodTempSlot, ':iid' => (int) $petFoodTempItemId]);
			}

			/* ★ `resources:` PAKETI (kullanici bildirdi 2026-08-09: "souls calisti
			   ama anlik guncellenmiyor, cik-gir yapmak gerekiyor").
			   Sebep: RUH `underworld.soul`da, ARCANE `players.blacksmith`te ve ODUN/TAS
			   `fortress`ta durur — bunlarin HICBIRI `playerSave` icinde DEGIL. Ust
			   bardaki sayilari yalniz `resources:` paketi tasiyor. Cark yanitina o
			   paket konmadigi icin kasa gercekten artiyor ama ekran eski kaliyordu;
			   yeniden giriste dogru gorunmesinin sebebi buydu.
			   ⚠️ Paket bicimi 7798'deki ile BIREBIR ayni tutuldu — ikinci bir
			      varyant yazmak D-15'teki "iki kaynak zamanla sapar" hatasi olurdu. */
			$uwW = new Underworld($acc->data['ID']);
			$bsW = isset($acc->data['blacksmith']) ? $acc->data['blacksmith'] : "0/0/0/0";
			[$bsMetalW, $bsArcaneW] = getBlacksmithResourcePair((string) $bsW);
			$ret[] = "resources:" . $acc->data["ID"] . "/" . $acc->data["mush"] . "/" . $acc->data["silver"] . "/" . (int) ($acc->data["luckycoin"] ?? 0) . "/" . (int) ($acc->data['hourglass'] ?? 0) . "/" . $acc->data['wood'] . "/" . (int) ($acc->data["safe_wood"] ?? 0) . "/" . $acc->data['stone'] . "/" . (int) ($acc->data["safe_stone"] ?? 0) . "/" . $bsMetalW . "/" . $bsArcaneW . "/" . (int) ($uwW->data['soul'] ?? 0) . "/" . $acc->data['food_black'] . "/" . $acc->data['food_orange'] . "/" . $acc->data['food_green'] . "/" . $acc->data['food_red'] . "/" . $acc->data['food_blue'] . "";

			$ret[] = "timestamp:" . $GLOBALS["CURRTIME"];
		} catch (Throwable $e) {
			error_log('wheeloffortune: ' . $e->getMessage());
			exit('&Error:wheel failed');
		}
		break;

	case 'playernewsview':
		// Ã–ffnet Admin-News (name == admin_news)
		// Client kann je nach Version INDEX, ID oder TIME schicken -> robust behandeln
		$selRaw = $args[0] ?? 0;
		$selInt = (int) $selRaw;

		// 1) Wenn es wie eine Message-ID aussieht und existiert
		$q = $db->prepare("SELECT ID, message FROM messages WHERE reciver = 0 AND ID = :id LIMIT 1");
		$q->execute([':id' => $selInt]);
		$row = $q->fetch(PDO::FETCH_ASSOC);

		// 2) Wenn nicht gefunden: wenn es wie Unix-Timestamp aussieht und existiert
		if (!$row && $selInt > 1000000000) {
			$q = $db->prepare("SELECT ID, message FROM messages WHERE reciver = 0 AND time = :t ORDER BY ID DESC LIMIT 1");
			$q->execute([':t' => $selInt]);
			$row = $q->fetch(PDO::FETCH_ASSOC);
		}

		// 3) Fallback: INDEX (0..n-1), neueste zuerst
		if (!$row) {
			$sel = max(0, $selInt);
			$news = $db->query("SELECT ID, message FROM messages WHERE reciver = 0 ORDER BY time DESC")->fetchAll(PDO::FETCH_ASSOC);
			if (count($news) > 0) {
				$sel = min($sel, count($news) - 1);
				$row = $news[$sel];
			}
		}

		$text = '';
		if ($row) {
			$text = (string) $row['message'];
			$nid = (int) $row['ID'];
			if ($nid > 0) {
				$stmt = $db->prepare("UPDATE messages SET hasRead = 1 WHERE ID = :nid");
				$stmt->execute([':nid' => $nid]);
			}
		}

		$messages = getMixedMessageList($db, (int) $playerID);
		$ret[] = "messagetext.s:" . $text;
		$ret[] = "messagelist.r:" . Chat::formatMessages($messages);
		$ret[] = "Success:";

		break;

	case 'playernewsdelete':
		// News NICHT lÃ¶schbar -> ignorieren, Liste neu senden
		$messages = getMixedMessageList($db, (int) $playerID);
		$ret[] = "messagelist.r:" . Chat::formatMessages($messages);
		$ret[] = "Success:";
		break;

	case 'playernewssend':
		// Server-Admin News erstellen
		// args[0] = Topic, args[1] = Text
		if (!isset($playerPerm) || (int) $playerPerm < 1)
			exit('&Error:no permission');

		$time = $GLOBALS["CURRTIME"];
		$topic = $args[0] ?? '';
		$text = $args[1] ?? '';

		$qry = $db->prepare("
			INSERT INTO messages(sender, reciver, time, topic, message, hasRead)
			VALUES(0, 0, $time, :topic, :message, 1)
		");
		$qry->bindParam(':topic', $topic);
		$qry->bindParam(':message', $text);
		$qry->execute();

		exit('Success:');
		break;

	case 'playermessageview':
		//arg0 = messageID
		$qry = $db->prepare("SELECT ID, message FROM messages WHERE reciver = :pid AND ID = :msgid");
		$qry->bindValue(':pid', (int) $playerID, PDO::PARAM_INT);
		$qry->bindParam(':msgid', $args[0]);
		$qry->execute();
		$msg = $qry->fetch(PDO::FETCH_ASSOC);
		if ($qry->rowCount() > 0) {
			$stmt = $db->prepare('UPDATE messages SET hasRead = 1 WHERE ID = :id');
			$stmt->execute([':id' => $msg['ID']]);
			$ret[] = 'messagetext.s:' . $msg['message'];
			$ret[] = 'Success:';
			$messages = getMixedMessageList($db, (int) $playerID);
			// $msgs = [];
			// foreach($messages as $msg){
			// 	if(strlen($msg['name']) == 0)
			// 		$msg['name'] = 'admin';
			// 	$msgs[] = join(',', $msg);
			// }
			$ret[] = 'Success:';
			$ret[] = 'messagelist.r:' . Chat::formatMessages($messages);
		}
		break;
	case 'playermessagedelete':
		if ($args[0] == -1) {
			$stmt = $db->prepare("DELETE FROM messages WHERE reciver = :pid");
			$stmt->execute([':pid' => $playerID]);
			exit('Success:&messagelist.r:');
		} else {
			$args[0] = intval($args[0]);
			$stmt = $db->prepare("DELETE FROM messages WHERE reciver = :pid AND ID = :mid");
			$stmt->execute([':pid' => $playerID, ':mid' => $args[0]]);
			$messages = getMixedMessageList($db, (int) $playerID);
			// $msgs = [];
			// foreach($messages as $msg){
			// 	if(strlen($msg['name']) == 0)
			// 		$msg['name'] = 'admin';
			// 	$msgs[] = join(',', $msg);
			// }
			$ret[] = 'Success:';
			$ret[] = 'messagelist.r:' . Chat::formatMessages($messages);
		}
		break;
	case 'groupsetjoinslot':
		$acc = new Account($playerData, null, false, false);
		$action = $args[0];
		$minLvl = $args[1];
		$country = $args[2];
		$minLvl = min($minLvl, 999);
		$countryID = Misc::getCountryID($country);
		if ($acc->data['guild'] == 0 || $acc->data['guild_rank'] > 1)
			exit('&error:no guild');
		$guild = new Guild($acc->data["guild"]);
		if (empty($guild->data))
			exit('&error:no guild');
		if ($action == "-1") {
			if (!$guild->hasFreeInvitePlace())
				exit('&error:maxed');
			$qry = $db->prepare("INSERT INTO guildslots (guildID, minLvl, country) VALUES(?, ?, ?)");
			$qry->execute([$acc->data["guild"], $minLvl, $countryID]);
		} else {
			$littleBoy = $action - count($guild->invites) - count($guild->players) + 1;
			$g_slot = (int) ($littleBoy - 1);
			$slotID = $guild->slots[$g_slot]["ID"];
			if (!empty($slotID)) {
				$qry = $db->query("DELETE FROM guildslots WHERE ID = " . $slotID);
			}
		}
		$guild = new Guild($acc->data["guild"]);
		$ret[] = "owngroupsave.groupSave:" . $guild->getGroupSave();
		break;
	case 'groupjoinlist':
		$acc = new Account($playerData, null, false, false);
		$countryID = Misc::getCountryID($args[0]);
		$qry = $db->prepare("SELECT g.ID, g.name, (SELECT name FROM players WHERE guild = g.ID AND guild_rank = 1 LIMIT 1) AS leader, (SELECT COUNT(*) FROM players WHERE guild = g.ID) AS members, g.honor, @position := @position + 1 AS position FROM guilds g INNER JOIN guildslots gs ON g.ID = gs.guildID LEFT JOIN players p ON g.ID = p.guild AND p.guild_rank = 1 CROSS JOIN (SELECT @position := 0) AS pos WHERE gs.country = ? AND gs.minLvl <= ? GROUP BY g.ID ORDER BY g.honor DESC, g.name ASC");
		$qry->execute([$countryID, $acc->data["lvl"]]);
		$guildslots = $qry->fetchAll(PDO::FETCH_ASSOC);
		if (empty($guildslots)) {
			$ret[] = "joinablegrouplist.r:";
		} else {
			$ranklist = [];
			foreach ($guildslots as $slot) {
				$ranklist[] = implode(",", [
					$slot["position"],
					$slot["ID"],
					$slot["name"],
					$slot["leader"] ?? "",
					$slot["members"],
					$slot["honor"],
				]);
			}
			$ret[] = "joinablegrouplist.r:" . join(";", $ranklist);
		}
		$ret[] = "Success:";
		break;
	case 'groupjoin':
		$acc = new Account($playerData, null, false, false);
		$country = $args[1] == "int" ? 0 : Misc::getCountryID($args[1]);
		$qry = $db->prepare("SELECT guilds.*, guildslots.ID AS slot_id, guildslots.guildID, guildslots.minLvl, guildslots.country FROM guilds JOIN guildslots ON guildslots.guildID = guilds.ID WHERE guilds.name = ? AND guildslots.minLvl <= ? ORDER BY guildslots.ID DESC LIMIT 1");
		$qry->execute([$args[0], $acc->data["lvl"]]);
		$slotData = $qry->fetchAll(PDO::FETCH_ASSOC)[0];
		if (empty($slotData))
			exit("&error:must leave group first");
		$qry = $db->prepare("DELETE FROM guildslots WHERE ID = ?");
		$qry->execute([$slotData["slot_id"]]);
		$playerID = $acc->data['ID'];
		$guildID = $slotData['guildID'];
		$qry = $db->prepare("DELETE FROM guildinvites WHERE guildID = ? AND playerID = ?");
		$qry->execute([$slotData["guildID"], $acc->data["ID"]]);
		$acc->data['guild'] = $guildID;
		$acc->data['guild_rank'] = 3;
		$acc->data['event_trigger_count'] = $slotData['event_trigger_count'];
		//insert message
		$message = '#in#' . $acc->data['name'];
		$time = $GLOBALS["CURRTIME"];
		$chattime = Chat::chatInsert($message, $guildID, $playerID);
		$chat = Chat::getChat($guildID);
		sf_guild_ensure_schema($db);   // ★ 24 saat sayaci (bkz. sf/guild.php)
		$stmt = $db->prepare("UPDATE players SET guild = :gid, guild_rank = 3, event_trigger_count = :etc, guild_fight = 0, guild_joined = " . (int) $GLOBALS["CURRTIME"] . " WHERE ID = :pid");
		$stmt->execute([
			':gid' => $guildID,
			':etc' => $slotData['event_trigger_count'],
			':pid' => $playerID
		]);
		$guild = new Guild($guildID);
		$ret[] = 'Success:';
		$ret[] = 'ownplayersave.playerSave:' . $acc->getPlayerSave();
		$ret[] = 'owngroupsave.groupSave:' . $guild->getGroupSave();
		$ret[] = "owngrouppotion.r:" . $guild->getPotionData();
		$ret[] = "owngroupknights.r:" . $guild->getHokData();
		$ret[] = "owngroupname.r:" . $guild->data['name'];
		$ret[] = "owngroupdescription.s:" . $guild->data['descr'];
		$ret[] = "owngroupmember.r:" . $guild->getMemberList();
		$ret[] = "owngrouprank:" . $guild->getRank();
		$ret[] = "chathistory.s(5):" . Chat::formatChat($chat);
		$ret[] = "chattime:$chattime";
		$ret[] = 'groupskillprice(6):' . $guild->getUpgradeSkillPriceSave();
		appendGuildPetStatePackets($db, $ret, $acc->data, $guild);
		break;
	case 'grouplookat':
		// arg 0 = guild name
		$qry = $db->prepare('SELECT ID, descr FROM guilds WHERE name = :name OR ID = :name');
		$qry->bindParam(':name', $args[0]);
		$qry->execute();
		$fetch = $qry->fetch(PDO::FETCH_ASSOC);
		if ($qry->rowCount() == 0)
			exit('&Error:group not found');
		$guild = new Guild($fetch['ID']);
		$ret[] = 'Success:';
		$ret[] = 'othergroup.groupSave:' . $guild->getGroupSave();
		$ret[] = 'othergroupdescription.s:' . $fetch['descr'];
		$ret[] = 'othergroupname.r:' . $guild->data['name'];
		$ret[] = 'othergroupmember.s:' . $guild->getMemberList();
		$ret[] = 'othergrouprank:1';
		$ret[] = 'othergroupfightcost:' . Guild::getAttackCost($guild->data['base']);
		if (($oga = $guild->getOtherGroupAttack()) !== false)
			$ret[] = $oga;
		break;
	case 'groupsetofficer':
		$time = $GLOBALS["CURRTIME"];
		$args[0] = intval($args[0]);
		$stmt = $db->prepare("SELECT name, guild_rank FROM players WHERE ID = :pid OR ID = :aid ORDER BY guild_rank");
		$stmt->execute([':pid' => $playerID, ':aid' => $args[0]]);
		$names = $stmt->fetchAll();
		$promote = $names[1]['guild_rank'] == 2 ? 3 : 2;
		$upd = $db->prepare("UPDATE players SET guild_rank = :promote WHERE ID = :aid AND guild = :gid");
		if (!$upd->execute([':promote' => $promote, ':aid' => $args[0], ':gid' => $playerGuild]))
			exit('&Error:');
		$ftime = gmdate("H:i", $GLOBALS["CURRTIME"] + 3600);
		$name1 = $names[0]['name'];
		$name2 = $names[1]['name'];
		$message = "#ra#$ftime $name1#$promote#$name2";
		$chattime = Chat::chatInsert($message, $playerGuild, $playerID);
		$chat = Chat::getChat($playerGuild);
		//update player poll
		$stmt = $db->prepare("UPDATE players SET poll = :time WHERE ID = :pid");
		$stmt->execute([':time' => $time, ':pid' => $playerID]);
		$guild = new Guild($playerGuild);
		$ret[] = 'Success:';
		$ret[] = 'owngroupsave.groupSave:' . $guild->getGroupSave();
		$ret[] = 'chathistory.s(5):' . Chat::formatChat($chat);
		$ret[] = "chattime:$chattime";
		break;
	case 'groupsetleader':
		$args[0] = intval($args[0]);
		$stmt = $db->prepare("SELECT name, guild, guild_rank FROM players WHERE ID = :aid OR ID = :pid ORDER BY guild_rank DESC");
		$stmt->execute([':aid' => $args[0], ':pid' => $playerID]);
		$qry = $stmt->fetchAll(PDO::FETCH_ASSOC);
		$newleader = $qry[0];
		$player = $qry[1];
		if ($newleader['guild'] != $player['guild'] || $player['guild_rank'] != 1)
			exit();
		$stmt1 = $db->prepare("UPDATE players SET guild_rank = 2 WHERE ID = :pid");
		$stmt1->execute([':pid' => $playerID]);
		$stmt2 = $db->prepare("UPDATE players SET guild_rank = 1 WHERE ID = :aid");
		$stmt2->execute([':aid' => $args[0]]);
		$message = "#rv#$newleader[name]#$player[name]";
		$chattime = Chat::chatInsert($message, $playerGuild, $playerID);
		$guild = new Guild($playerGuild);
		$ret[] = 'Success:';
		$ret[] = 'owngroupsave.groupSave:' . $guild->getGroupSave();
		$ret[] = 'owngroupmember.r:' . $guild->getMemberList();
		$ret[] = 'chathistory.s(5):' . Chat::formatChat(Chat::getChat($playerGuild));
		$ret[] = "chattime:$chattime";
		break;
	case 'groupremovemember':
		$time = $GLOBALS["CURRTIME"];
		$args[0] = intval($args[0]);
		if ($playerID == $args[0]) {
			$acc = new Account(null, null, false, false);
			//disband guild
			if ($acc->data['guild_rank'] == 1) {
				$stmt = $db->prepare("INSERT INTO messages(sender, reciver, time, topic, message) SELECT :pid, players.ID, :time, '1', :gname FROM players WHERE guild = :gid AND players.ID != :pid2");
				$stmt->execute([':pid' => $playerID, ':time' => time(), ':gname' => $acc->data['gname'], ':gid' => $playerGuild, ':pid2' => $playerID]);

				$stmt1 = $db->prepare("UPDATE players SET guild = 0, guild_rank = 3, guild_fight = 0 WHERE guild = :gid");
				$stmt1->execute([':gid' => $playerGuild]);

				$stmt2 = $db->prepare("DELETE FROM guilds WHERE ID = :gid");
				$stmt2->execute([':gid' => $playerGuild]);

				$stmt3 = $db->prepare("DELETE FROM guildchat WHERE guildID = :gid");
				$stmt3->execute([':gid' => $playerGuild]);

				$stmt4 = $db->prepare("DELETE FROM guildinvites WHERE guildID = :gid");
				$stmt4->execute([':gid' => $playerGuild]);

				$stmt5 = $db->prepare("DELETE FROM guildfights WHERE guildAttacker = :gid OR guildDefender = :gid2 LIMIT 2");
				$stmt5->execute([':gid' => $playerGuild, ':gid2' => $playerGuild]);
			} else {
				$ftime = gmdate("H:i", $time + 30);
				$name = $acc->data['name'];
				$message = "#ou#$ftime $name";
				Chat::chatInsert($message, $playerGuild, $playerID);
				$stmt = $db->prepare("UPDATE players SET guild = 0, guild_rank = 3, guild_fight = 0, event_trigger_count = 0 WHERE ID = :pid");
				$stmt->execute([':pid' => $playerID]);
			}
			$acc->data['guild'] = 0;
			$acc->data['guild_rank'] = 3;
			$ret[] = 'Success:';
			$ret[] = 'ownplayersave.playerSave:' . $acc->getPlayerSave();
			break;
		}
		/* ═══ BURADAN AŞAĞISI: BAŞKASINI ATMA ══════════════════════════════════════
		   Yukarıdaki dal (`$playerID == $args[0]`) "kendim ayrılıyorum / loncayı
		   dağıtıyorum" — herkese açık olmalı, dokunulmadı. Aşağısı BAŞKA bir
		   oyuncunun satırını değiştiriyor, o yüzden yetki kontrolü şart.

		   ⚠️⚠️ ESKİDEN HİÇBİR KONTROL YOKTU (2026-08-15'te bulundu). Atma sorgusu
		      `UPDATE players SET guild = 0 … WHERE ID = :aid`
		   idi: ne atanın rütbesi, ne hedefin hangi loncada olduğu soruluyordu.
		   Aşağıdaki `rowCount()` düzeltmesi TEK BAŞINA yapılsaydı, o güne kadar
		   ölü olan bu kod canlanır ve **herkes, herkesi, herhangi bir loncadan
		   atabilir** hâle gelirdi. Kontroller düzeltmenin ayrılmaz parçasıdır.
		   İfade `groupinvitemember` ile birebir aynı (rütbe 1=lider, 2=subay, 3=üye). */
		if ($playerGuild == 0)
			exit('&error:no guild');
		$__kickActor = new Account($playerData, null, false, false);
		$__actorRank = (int) ($__kickActor->data['guild_rank'] ?? 3);
		if ($__actorRank > 2)
			exit('&error:invalid guild rank');

		/* Bekleyen DAVET mi iptal ediliyor, gerçek ÜYE mi atılıyor?
		   ⛔ ESKİ HAL:  `if (!$stmt->execute(...)) { …atma… }`
		      `PDOStatement::execute()` BAŞARIDA `true` döner ve **sıfır satır silen
		      bir DELETE de başarılıdır**. Yani `!true` daima `false` olup atma bloğu
		      HİÇBİR ZAMAN çalışmadı. Kullanıcı bildirimi: *"lonca sahipleri üyeleri
		      kickleyemiyor, hiçbir şey olmuyor"*. İstek kaydıyla doğrulandı:
		      `groupremovemember` → outcome=ok, delta=[], 12 ms (yani sunucu isteği
		      alıp hiçbir şey yapmadan Success dönüyordu).
		   ✅ DOĞRU ÖLÇÜT: silinen SATIR SAYISI (`rowCount()`), execute'un dönüşü değil. */
		$__delInvite = $db->prepare("DELETE FROM guildinvites WHERE guildID = :gid AND playerID = :aid");
		$__delInvite->execute([':gid' => $playerGuild, ':aid' => $args[0]]);
		if ($__delInvite->rowCount() === 0) {
			//send message to the kicked player
			$stmt = $db->prepare("SELECT name, guild, guild_rank FROM players WHERE ID = :aid");
			$stmt->execute([':aid' => $args[0]]);
			$__target = $stmt->fetch(PDO::FETCH_ASSOC);
			// Hedef gerçekten BU loncanın üyesi mi? (yoksa başka loncadan atma yolu açılırdı)
			if (!is_array($__target) || (int) $__target['guild'] !== (int) $playerGuild)
				exit('&Error:player not found');
			/* Kendinden ÜST ya da EŞİT rütbeye dokunulamaz:
			   lider (1) subayı (2) ve üyeyi (3) atar · subay (2) yalnız üyeyi (3) atar ·
			   subay ne lideri ne başka bir subayı atabilir. */
			if ((int) $__target['guild_rank'] <= $__actorRank)
				exit('&error:invalid guild rank');

			$db->prepare("UPDATE players SET guild = 0, guild_rank = 3, guild_fight = 0, event_trigger_count = 0
				WHERE ID = :aid AND guild = :gid")
				->execute([':aid' => $args[0], ':gid' => $playerGuild]);
			$ftime = gmdate("H:i", $time + 30);
			$name = $__target['name'];
			$message = "#ou#$ftime $name";
			//get chat before updating poll
			$chattime = Chat::chatInsert($message, $playerGuild, $playerID);
			$chat = Chat::getChat($playerGuild);
			//update player poll
			$stmt = $db->prepare("UPDATE players SET poll = :time WHERE ID = :pid");
			$stmt->execute([':time' => $time, ':pid' => $playerID]);
			$ret[] = 'chathistory.s(5):' . Chat::formatChat($chat);
			$ret[] = "chattime:$chattime";
		}
		$guild = new Guild($playerGuild);
		$ret[] = 'Success:';
		$ret[] = 'owngroupsave.groupSave:' . $guild->getGroupSave();
		break;
	case 'groupinvitemember':
		if ($playerGuild == 0)
			exit('&error:no guild');
		$guild = new Guild($playerGuild);
		if (empty($guild->data))
			exit('&error:no guild');
		$acc = new Account($playerData, null, false, false);
		if ($acc->data['guild_rank'] > 2)
			exit('&error:invalid guild rank');
		if (!$guild->hasFreeInvitePlace())
			exit('&Error:group is full');
		$time = $GLOBALS["CURRTIME"];
		$gName = $guild->data['name'];
		$qry = $db->prepare("SELECT ID, guild, name FROM players WHERE ID = :name");
		$qry->bindParam(":name", $args[0]);
		$qry->execute();
		$fetchF = $qry->fetch();
		$uID = $fetchF['ID'];
		if ($acc::isUserIgnored($fetchF['friends'], $playerID))
			exit('&Error:player not found');
		if ($acc->data['guild'] == $fetchF['guild'])
			exit("&Success:");
		$qry = $db->prepare("INSERT INTO messages(sender, reciver, time, topic, message) VALUES (:pid, :reciver, :time, :topic, :message)");
		$qry->execute(array(':pid' => $acc->data['ID'], ':reciver' => $uID, ':time' => time(), ':topic' => 5, ':message' => $gName));
		$qry = $db->prepare("INSERT INTO guildinvites(guildID, playerID) SELECT :gid, players.ID FROM players WHERE ID = :aid");
		$qry->execute([':gid' => $playerGuild, ':aid' => $args[0]]);
		$stmt = $db->prepare("SELECT players.ID, players.name, players.lvl FROM guildinvites LEFT JOIN players ON guildinvites.playerID = players.ID WHERE guildinvites.guildID = :gid ORDER BY players.lvl DESC");
		$stmt->execute([':gid' => $playerGuild]);
		$guild->invites = $stmt->fetchAll(PDO::FETCH_ASSOC);
		$ret[] = 'Success:';
		$ret[] = 'owngroupsave.groupSave:' . $guild->getGroupSave();
		$ret[] = 'owngroupmember.r:' . $guild->getMemberList();
		break;
	case 'groupinviteaccept':
		if ($playerGuild != 0)
			exit('&Error:must leave group first');
		$qry = $db->prepare("SELECT guilds.ID, event_trigger_count FROM guilds WHERE name = :name");
		$qry->bindParam(':name', $args[0]);
		$qry->execute();
		$obj = $qry->fetch(PDO::FETCH_ASSOC);
		$guildID = $obj['ID'];
		$etc = $obj['event_trigger_count'];
		if ($qry->rowCount() == 0)
			exit('&Error:group not found');
		if (!$db->exec("DELETE FROM guildinvites WHERE guildID = $guildID AND playerID = $playerID"))
			exit('&Error:you are not invited');
		$acc = new Account(null, null, false, false);
		$acc->data['guild'] = $guildID;
		$acc->data['guild_rank'] = 3;
		$acc->data['event_trigger_count'] = $etc;
		//insert message
		$message = '#in#' . $acc->data['name'];
		$time = $GLOBALS["CURRTIME"];
		// $db->exec("INSERT INTO guildchat(guildID, playerID, message, time) VALUES($guildID, $playerID, '$message', $time)");
		$chattime = Chat::chatInsert($message, $guildID, $playerID);
		$chat = Chat::getChat($guildID);
		sf_guild_ensure_schema($db);   // ★ 24 saat sayaci (bkz. sf/guild.php)
		$db->prepare("UPDATE players SET guild = :gid, guild_rank = 3, event_trigger_count = :etc, guild_fight = 0, guild_joined = :gj WHERE ID = :pid")
			->execute([":gid" => $guildID, ":etc" => $etc, ":gj" => $GLOBALS["CURRTIME"], ":pid" => $playerID]);
		$guild = new Guild($guildID);
		$ret[] = 'Success:';
		$ret[] = 'ownplayersave.playerSave:' . $acc->getPlayerSave();
		$ret[] = 'owngroupsave.groupSave:' . $guild->getGroupSave();
		$ret[] = "owngrouppotion.r:" . $guild->getPotionData();
		$ret[] = "owngroupknights.r:" . $guild->getHokData();
		$ret[] = "owngroupname.r:" . $guild->data['name'];
		$ret[] = "owngroupdescription.s:" . $guild->data['descr'];
		$ret[] = "owngroupmember.r:" . $guild->getMemberList();
		$ret[] = "owngrouprank:" . $guild->getRank();
		$ret[] = "chathistory.s(5):" . Chat::formatChat($chat);
		$ret[] = "chattime:$chattime";
		$ret[] = 'groupskillprice(6):' . $guild->getUpgradeSkillPriceSave();
		break;
	case 'groupsetpet':
	case 'groupselectpet':
	case 'grouppetset':
	case 'grouppetselect':
	case 'groupsetguildpet':
	case 'groupsetpetid':
		ensureGuildPetSchema($db);
		if ($playerGuild == 0)
			exit('&Error:no guild');
		$acc = new Account(null, null, false, false);
		if ((int) ($acc->data['guild_rank'] ?? 3) !== 1)
			exit('&Error:cannot do this right now');
		$petId = isset($args[0]) ? (int) $args[0] : 0;
		if ($petId <= 0) {
			$upd = $db->prepare("UPDATE guilds SET grouppetid = 0, grouppetlevel = 0 WHERE ID = :guild");
			$upd->bindValue(':guild', $playerGuild, PDO::PARAM_INT);
			$upd->execute();
		} else {
			if ($petId < 1 || $petId > 100) {
				exit('&Error:no pet available');
			}
			$pD = new Pets($acc->data["pets"], $acc->data["petsFed"], $acc->data["petsDung"], $acc->data["petsPvP"], $acc->data["petsBest2"], null, $acc->data["blacksmith"], $acc->data["pethonor"]);
			$petLvl = (int) ($pD->petData[$petId - 1] ?? 0);
			if ($petLvl < 100) {
				exit('&Error:no pet available');
			}
			$effectiveLvl = $petLvl;
			$upd = $db->prepare("UPDATE guilds
				SET grouppetid = :petid,
					grouppetlevel = :petlvl
				WHERE ID = :guild");
			$upd->bindValue(':petid', $petId, PDO::PARAM_INT);
			$upd->bindValue(':petlvl', $effectiveLvl, PDO::PARAM_INT);
			$upd->bindValue(':guild', $playerGuild, PDO::PARAM_INT);
			$upd->execute();
		}

		// Ensure boss state is initialized for the selected pet.
		sf_get_or_initialize_guild_pet($db, $playerGuild);
		$guild = new Guild($playerGuild);
		$acc = new Account(null, null, false, false);
		$ret[] = 'owngroupsave.groupSave:' . $guild->getGroupSave();
		appendGuildPetStatePackets($db, $ret, $acc->data, $guild);
		$ret[] = 'ownplayersave.playerSave:' . $acc->getPlayerSave();
		$ret[] = 'Success:';
		break;
	case 'groupskillincrease':
		/* ★ 24 SAAT UYELIK KAPISI — yeni uye lonca etkinligine katilamaz.
		   Anahtar dil paketinde dogrulandi: error_not_24_hours_member_title
		   = "Membership too short". Ayrinti: sf/guild.php */
		sf_guild_require_tenure($playerData);
		$type = (int) $args[0] ?? 0;
		$selType = ['skill_treasure', 'skill_instructor', 'skill_pet'][$type] ?? null;
		if ($selType === null)
			exit('&error:');
		if ($playerGuild == 0)
			exit('&error:no guild');
		$guild = new Guild($playerGuild);
		if (empty($guild->data))
			exit('&error:no guild');
		$acc = new Account($playerData, null, false, false);
		list($costSilver, $costMush) = $guild->getUpgradeSkillPrice($acc->data[$selType]);
		$acc->data['silver'] -= $costSilver;
		if ($acc->data['silver'] < 0)
			exit('&error:need more coins');
		$acc->data['mush'] -= $costMush;
		if ($acc->data['mush'] < 0)
			exit('&error:need more coins');
		switch ($type) {
			case 0:
			case 1:
				$levelAdd = 1;
				break;
			case 2:
				$levelAdd = 5;
				break;
		}
		$guild->skill['guild_' . $selType] += $levelAdd;
		$acc->data[$selType] += $levelAdd;
		$qry = $db->prepare('UPDATE players SET mush = :mush, silver = :silver, ' . $selType . ' = :level, spent_mush_guild = spent_mush_guild + :spent_mush WHERE ID = :ID');
		$qry->execute([
			':mush' => $acc->data['mush'],
			':silver' => $acc->data['silver'],
			':level' => $acc->data[$selType],
			':spent_mush' => $costMush,
			':ID' => $acc->data['ID']
		]);
		// ★ $guild, UPDATE'ten ÖNCE kurulmuştu → üye dizisi (skill_treasure/instructor)
		//   bayat kalıyor ve üye listesindeki "Upgrades" bir yükseltme geriden geliyordu.
		//   Paketleri kurmadan önce guild'i tazele.
		$guild = new Guild($playerGuild);
		$ret[] = 'Success:';
		$ret[] = 'owngroupsave.groupSave:' . $guild->getGroupSave();
		$ret[] = 'ownplayersave.playerSave:' . $acc->getPlayerSave();
		$ret[] = 'chathistory.s(5):' . Chat::formatChat(Chat::getChat($playerGuild));
		$ret[] = 'groupskillprice(6):' . $guild->getUpgradeSkillPriceSave();
		appendGuildPetStatePackets($db, $ret, $acc->data, $guild);
		break;
	case 'groupincreasebuilding':
		/* ★ 24 SAAT UYELIK KAPISI — yeni uye lonca etkinligine katilamaz.
		   Anahtar dil paketinde dogrulandi: error_not_24_hours_member_title
		   = "Membership too short". Ayrinti: sf/guild.php */
		sf_guild_require_tenure($playerData);
		if ($playerGuild == 0)
			exit('&error:no guild');
		$guild = new Guild($playerGuild);
		if (empty($guild->data))
			exit('&error:no guild');
		$acc = new Account($playerData, null, false, false);
		if ($acc->data['mush'] < 5)
			exit('&Error:need more coins');
		if ($guild->data['catapult'] >= 3)
			exit('&error:max catapult');
		$acc->data['mush'] -= 5;
		$guild->data['catapult']++;
		$stmt1 = $db->prepare("UPDATE guilds SET catapult = catapult + 1 WHERE ID = :gid");
		$stmt1->execute([':gid' => $playerGuild]);
		$stmt2 = $db->prepare("UPDATE players SET mush = mush - 5 WHERE ID = :pid");
		$stmt2->execute([':pid' => $playerID]);
		$ret[] = 'Success:';
		$ret[] = 'owngroupsave.groupSave:' . $guild->getGroupSave();
		$ret[] = 'chathistory.s(5):' . Chat::formatChat($chat);
		$ret[] = "chattime:$chattime";
		$time = $GLOBALS["CURRTIME"];
		$ftime = gmdate("H:i", $time + 3600);
		$message = "#bd#$ftime $player[name]#$args[0]";
		$chattime = Chat::chatInsert($message, $playerGuild, $playerID);
		$chat = Chat::getChat($playerGuild);
		$stmt = $db->prepare("UPDATE players SET poll = :time WHERE ID = :pid");
		$stmt->execute([':time' => $time, ':pid' => $playerID]);
		$ret[] = 'Success:';
		$ret[] = 'owngroupsave.groupSave:' . $guild->getGroupSave();
		$ret[] = 'chathistory.s(5):' . Chat::formatChat($chat);
		$ret[] = 'groupskillprice(6):' . $guild->getUpgradeSkillPriceSave();
		$ret[] = "chattime:$chattime";
		$ret[] = '#ownplayersave.playerSave:14/' . $acc->data['mush'];
		break;
	case 'groupchat':
		$time = $GLOBALS["CURRTIME"];
		$limit = 5;
		$ins = $args[0];
		if (substr($ins, 0, 2) == "--") {
			$spc = explode(" ", substr($ins, 2));
			switch ($spc[0]) {
				default:
					exit("&Error:invalid command");
			}
		}
		$chattime = Chat::chatInsert($ins, $playerGuild, $playerID, $playerPerm);
		$chat = Chat::getChat($playerGuild, $limit);
		$stmt = $db->prepare("UPDATE players SET poll = :time WHERE ID = :pid");
		$stmt->execute([':time' => $time, ':pid' => $playerID]);
		$ret[] = 'Success:';
		$ret[] = 'chathistory.s(5):' . Chat::formatChat($chat);
		$ret[] = "chattime:$chattime";
		break;
	case 'groupraiddeclare':
		/* ★ 24 SAAT UYELIK KAPISI — yeni uye lonca etkinligine katilamaz.
		   Anahtar dil paketinde dogrulandi: error_not_24_hours_member_title
		   = "Membership too short". Ayrinti: sf/guild.php */
		sf_guild_require_tenure($playerData);
		//
		$args[0] = 1000000;
		$guild = new Guild($playerGuild);
		/* ⚠️ BU BEKLEME SÜRESİ ŞU AN İŞLEMİYOR — bilerek böyle bırakıldı.
		   `guilds` tablosunda `next_fight` kolonu YOK ve kodun hiçbir yeri onu
		   YAZMIYOR (tüm proje tarandı: yalnız burada ve `groupattackdeclare`de
		   OKUNUYOR). Kolonu eklemek tek başına bir şey değiştirmez — değer hep 0
		   kalır. Gerçekten çalışması için bir süre belirleyip yazan kod eklemek
		   gerekir ki bu, oyuncuların şu an sahip OLMADIĞI yeni bir kısıt demektir;
		   sunucu sahibinin kararı olmadan konmaz.
		   ⚠️ Yine de lonca üst üste savaş ilan EDEMEZ: `Guild::declareFight()`
		      başında açık bir savaşı olan loncayı zaten reddediyor.
		   ⚠️ `?? 0` şart: kolon yokken ham okuma her istekte
		      "Undefined array key next_fight" uyarısı basıyordu. */
		$nextfight = (int) ($guild->data["next_fight"] ?? 0);
		if ($nextfight > time()) {
			/* ⚠️ ESKIDEN buraya elle yazilmis LEHCE bir cumle konuyordu
			   ("Ponownie mozesz zaatakowac <tarih>"). Istemci `&Error:`ten sonrasini
			   EKRANA BASMAZ, dil paketinde `error_<anahtar>_title/_text` diye ARAR;
			   karsiligi olmayan cumle bos/anlamsiz kutu cizdirir. Dil paketinde
			   DOGRULANAN anahtar kullaniliyor:
			     error_you_can_only_fight_once_per_day_text
			       = "This fight is only possible once a day." */
			exit_fixed('Error:you can only fight once per day');
		}
		$guild->declareFight($args[0], $playerID);
		$ret[] = 'Success:';
		// $ret[] = '#ownplayersave:508/1';
		$ret[] = 'timestamp:' . time();
		$ret[] = 'owngroupsave.groupSave:' . $guild->getGroupSave();
		$stmt1 = $db->prepare("UPDATE guilds SET event_trigger_count = event_trigger_count + 1 WHERE ID = :gid");
		$stmt1->execute([':gid' => $playerGuild]);
		$stmt2 = $db->prepare("UPDATE players SET event_trigger_count = 0 WHERE ID = :pid");
		$stmt2->execute([':pid' => $playerID]);
		break;
	case 'groupattackdeclare':
		/* ★ 24 SAAT UYELIK KAPISI — yeni uye lonca etkinligine katilamaz.
		   Anahtar dil paketinde dogrulandi: error_not_24_hours_member_title
		   = "Membership too short". Ayrinti: sf/guild.php */
		sf_guild_require_tenure($playerData);
		if (!is_numeric($args[0]))
			exit_fixed();
		$guild = new Guild($playerGuild);
		// ⚠️ Bekleme süresi ŞU AN İŞLEMİYOR — gerekçe `groupraiddeclare`de yazılı.
		$nextfight = (int) ($guild->data["next_fight"] ?? 0);
		if ($nextfight > time()) {
			// bkz. groupraiddeclare: anahtar dil paketinden, elle cumle DEGIL
			exit_fixed('Error:you can only fight once per day');
		}
		$guild->declareFight($args[0], $playerID);
		$ret[] = 'Success:';
		// $ret[] = '#ownplayersave:508/1';
		$ret[] = 'timestamp:' . time();
		$ret[] = 'owngroupsave.groupSave:' . $guild->getGroupSave();
		if ($args[0] != 1000000) {
			$stmt = $db->prepare("SELECT name FROM guilds WHERE ID = :id");
			$stmt->execute([':id' => intval($args[0])]);
			$aname = $stmt->fetch(PDO::FETCH_ASSOC)['name'];
			$ret[] = "owngroupattack.r:" . $aname;
		}
		$stmt1 = $db->prepare("UPDATE guilds SET event_trigger_count = event_trigger_count + 1 WHERE ID = :gid");
		$stmt1->execute([':gid' => $playerGuild]);
		$stmt2 = $db->prepare("UPDATE players SET event_trigger_count = 0 WHERE ID = :pid");
		$stmt2->execute([':pid' => $playerID]);
		break;
	case 'groupreadyattack':
		/* ★ 24 SAAT UYELIK KAPISI — yeni uye lonca etkinligine katilamaz.
		   Anahtar dil paketinde dogrulandi: error_not_24_hours_member_title
		   = "Membership too short". Ayrinti: sf/guild.php */
		sf_guild_require_tenure($playerData);
		if ($playerGuild == 0)
			exit_fixed();
		$stmt = $db->prepare("SELECT guild_fight FROM players WHERE ID = :pid");
		$stmt->execute([':pid' => $playerID]);
		$fight = $stmt->fetch(PDO::FETCH_ASSOC)['guild_fight'];
		$fight = ((int) $fight) | 1;
		$stmt2 = $db->prepare("UPDATE players SET guild_fight = :f, event_trigger_count = 0 WHERE ID = :pid");
		$stmt2->execute([':f' => $fight, ':pid' => $playerID]);
		$guild = new Guild($playerGuild);
		$ret[] = 'Success:';
		$ret[] = "#ownplayersave:508/$fight";
		$ret[] = 'timestamp:' . time();
		$ret[] = 'owngroupsave.groupSave:' . $guild->getGroupSave();
		$stmt3 = $db->prepare("UPDATE guilds SET event_trigger_count = event_trigger_count + 1 WHERE ID = :gid");
		$stmt3->execute([':gid' => $playerGuild]);
		break;
	case 'groupreadydefense':
		/* ★ 24 SAAT UYELIK KAPISI — yeni uye lonca etkinligine katilamaz.
		   Anahtar dil paketinde dogrulandi: error_not_24_hours_member_title
		   = "Membership too short". Ayrinti: sf/guild.php */
		sf_guild_require_tenure($playerData);
		if ($playerGuild == 0)
			exit_fixed();
		$stmt = $db->prepare("SELECT guild_fight FROM players WHERE ID = :pid");
		$stmt->execute([':pid' => $playerID]);
		$fight = $stmt->fetch(PDO::FETCH_ASSOC)['guild_fight'];
		$fight = ((int) $fight) | 2;
		$stmt2 = $db->prepare("UPDATE players SET guild_fight = :f, event_trigger_count = 0 WHERE ID = :pid");
		$stmt2->execute([':f' => $fight, ':pid' => $playerID]);
		$guild = new Guild($playerGuild);
		$ret[] = 'Success:';
		$ret[] = "#ownplayersave:508/$fight";
		$ret[] = 'timestamp:' . time();
		$ret[] = 'owngroupsave.groupSave:' . $guild->getGroupSave();
		$stmt3 = $db->prepare("UPDATE guilds SET event_trigger_count = event_trigger_count + 1 WHERE ID = :gid");
		$stmt3->execute([':gid' => $playerGuild]);
		break;
	case 'playerpotionkill':
		$args[0] = (int) ($args[0] ?? 0);
		if ($args[0] < 1 || $args[0] > 3)
			exit_fixed();

		$stmt = $db->prepare("UPDATE players SET potion_dur{$args[0]} = 0, potion_type{$args[0]} = 0, renew = 1 WHERE ID = :pid");
		$stmt->execute([':pid' => $playerID]);

		$acc = new Account();
		$ret[] = "Success:";
		$ret[] = "ownplayersave.playerSave:" . $acc->getPlayerSave();
		break;
	case 'groupgetbattle':
		// Fixed by Greg
		$time = $GLOBALS["CURRTIME"];
		$acc = new Account(null, null, false, false); // New acc
		$guild = new Guild($playerGuild);
		$requestBattle = ((int) trim((string) ($args[0] ?? '0')) === 1);
		$groupBattleOwnTransaction = false;

		$stmt1 = $db->prepare("SELECT event_trigger_count, dungeon, honor, name FROM guilds WHERE ID = :gid");
		$stmt1->execute([':gid' => $playerGuild]);
		$guildData = $stmt1->fetch(PDO::FETCH_ASSOC);

		try {
			$fights = [];
			/* Client kaniti: CheckGuildFightCommand iki ayri yol kullanir.
			 * RequestBattle=1 "savasi goster", RequestBattle=0 ise "gostermeden
			 * sonuclandir" secimidir. Ikisi de vadesi dolan savasi atomik olarak
			 * cozumler; yalniz 1 fightheader dondurur. */
			// Prime schema DDL before opening the atomic guild-fight transaction.
			if (function_exists('gm_schema')) {
				gm_schema($db);
			}
			/* ★ 2026-12 CHESTS: guild-war winners get War Chests inside the transaction
			   below, so the chest tables are created here, before it starts (DDL would
			   commit the transaction). */
			if (!function_exists('sf_chest_schema')) require_once __DIR__ . '/sf/chests.php';
			try { sf_chest_schema($db); } catch (Throwable $e) { error_log('chests schema: ' . $e->getMessage()); }
			/* ★ 2026-12 TERRITORY WAR: same reason (map changes inside the transaction). */
			if (!function_exists('sf_terr_schema')) require_once __DIR__ . '/sf/territory.php';
			try { sf_terr_schema($db); sf_terr_state($db); sf_terr_season($db); } catch (Throwable $e) { error_log('territory schema: ' . $e->getMessage()); }
			if (!$db->inTransaction()) {
				$db->beginTransaction();
				$groupBattleOwnTransaction = true;
			}
			$stmt2 = $db->prepare("SELECT guildfights.ID, guildfights.guildAttacker, g1.name AS attacker, guildfights.guildDefender, g2.name AS defender, time
				FROM guildfights LEFT JOIN guilds AS g1 ON guildfights.guildAttacker = g1.ID LEFT JOIN guilds AS g2 ON guildfights.guildDefender = g2.ID
				WHERE (guildfights.guildAttacker = :gid1 OR guildfights.guildDefender = :gid2) AND time <= :time ORDER BY time ASC FOR UPDATE");
			$stmt2->execute([':gid1' => $playerGuild, ':gid2' => $playerGuild, ':time' => $time]);
			$fights = $stmt2->fetchAll(PDO::FETCH_ASSOC);

		// if simfight
		if (count($fights) > 0) {
			$viewerFightLog = null;
			$viewerEndLog = null;
			$viewerPriority = -1;

			// delete only the processed fights (time <= now), keep other scheduled fights intact
			$fightIds = [];
			foreach ($fights as $fightRow) {
				$fightIds[] = (int) $fightRow['ID'];
			}
			if (!empty($fightIds)) {
				$placeholders = implode(',', array_fill(0, count($fightIds), '?'));
				$stmt = $db->prepare("DELETE FROM guildfights WHERE ID IN ($placeholders)");
				$stmt->execute($fightIds);
			}

			// update trigger count, defenders guild too
			foreach ($fights as $fight) {
				if ($fight['guildDefender'] != 1000000) {
					$stmt = $db->prepare("UPDATE guilds SET event_trigger_count = event_trigger_count + 1 WHERE ID = :gid1 OR ID = :gid2");
					$stmt->execute([':gid1' => $fight['guildAttacker'], ':gid2' => $fight['guildDefender']]);
				} else {
					$stmt = $db->prepare("UPDATE guilds SET event_trigger_count = event_trigger_count + 1 WHERE ID = :gid");
					$stmt->execute([':gid' => $fight['guildAttacker']]);
				}
				$guildData['event_trigger_count']++;
			}

			// simulate fights (ordered by time)
			foreach ($fights as $fight) {
				$fightLog = [];

				// get players (attacker guild) - only declared players
				$stmt = $db->prepare("SELECT players.*, guilds.portal AS guild_portal FROM players LEFT JOIN guilds ON players.guild = guilds.ID WHERE players.guild = :gid AND (players.guild_fight & 1) = 1 ORDER BY lvl ASC");
				$stmt->execute([':gid' => $fight['guildAttacker']]);
				$players = $stmt->fetchAll(PDO::FETCH_ASSOC);

				$playerObjects = [];
				$stmt2 = $db->prepare("SELECT players.ID AS pid, items.* FROM items LEFT JOIN players ON items.owner = players.ID WHERE players.guild = :gid AND items.slot BETWEEN 10 AND 19");
				$stmt2->execute([':gid' => $fight['guildAttacker']]);
				$items = $stmt2->fetchAll(PDO::FETCH_GROUP);

				foreach ($players as $player) {
					$items_p = (isset($items[$player['ID']])) ? $items[$player['ID']] : [];
					@$playerObjects[] = new Player($player, $items_p);
				}

				// get opponents (defender guild) or raid
				if ($fight['guildDefender'] == 1000000) {
					$opponentObjects = Monster::getGuildRaid($guildData['dungeon']);

					// guild raid 150 lvl update - Jack
					if ($guildData['dungeon'] >= 50 && $guildData['dungeon'] < 100) {
						$opponentObjects = [];
						$i = 0;
						foreach (Monster::getGuildRaid($guildData['dungeon'] - 50) as $monster) {
							if ($i == count(Monster::getGuildRaid($guildData['dungeon'] - 50)) - 1)
								$monster->raidbuff(true);
							else
								$monster->raidbuff(false);
							$opponentObjects[] = $monster;
							$i++;
						}
					} else if ($guildData['dungeon'] >= 100) {
						$opponentObjects = [];
						$i = 0;
						foreach (Monster::getGuildRaid($guildData['dungeon'] - 100) as $monster) {
							if ($i == count(Monster::getGuildRaid($guildData['dungeon'] - 100)) - 1)
								$monster->raidbuff2(true);
							else
								$monster->raidbuff2(false);
							$opponentObjects[] = $monster;
							$i++;
						}
					}
				} else {
					$stmt = $db->prepare("SELECT players.*, guilds.portal AS guild_portal, guilds.honor as ghonor FROM players LEFT JOIN guilds ON players.guild = guilds.ID WHERE players.guild = :gid AND (players.guild_fight & 2) = 2 ORDER BY lvl ASC");
					$stmt->execute([':gid' => $fight['guildDefender']]);
					$opponents = $stmt->fetchAll(PDO::FETCH_ASSOC);

					$opponentObjects = [];
					$stmt2 = $db->prepare("SELECT players.ID as pid, items.* FROM items LEFT JOIN players ON items.owner = players.ID WHERE players.guild = :gid AND items.slot BETWEEN 10 AND 19");
					$stmt2->execute([':gid' => $fight['guildDefender']]);
					$items = $stmt2->fetchAll(PDO::FETCH_GROUP);

					foreach ($opponents as $opponent) {
						$items_p = (isset($items[$opponent['ID']])) ? $items[$opponent['ID']] : [];
						@$opponentObjects[] = new Player($opponent, $items_p);
					}
				}

				// simulate fight
				$simulation = new GroupSimulation($playerObjects, $opponentObjects);
				$simulation->simulate();

				// output logs
				for ($i = 0; $i < count($simulation->simulations); $i++) {
					$fightn = $i + 1;
					$fightLog[] = "fightheader" . $fightn . ".fighters:3/0/0/1/1/" . $simulation->fightHeaders[$i];
					$fightLog[] = "fight" . $fightn . ".r:" . $simulation->simulations[$i]->fightLog;
					$fightLog[] = "winnerid" . $fightn . ".s:" . $simulation->simulations[$i]->winnerID;
				}
				$fightLog[] = 'fightadditionalplayers.r:' . $simulation->getAdditionals();

				$honor = 0;

				if ($fight['guildDefender'] == 1000000) {
					// insert raid chat logs
					$guildData['dungeon']++;
					if ($simulation->win)
						$chatTime = Chat::chatInsert("#rplus#$guildData[dungeon]#", $playerGuild, 0);
					else
						$chatTime = Chat::chatInsert("#rminus#$guildData[dungeon]#", $playerGuild, 0);
				} else {
					// count out honor
					/* Honor, istegi hangi lonca uyesinin tetiklediginden bagimsizdir.
					 * Eski kod `$guildData` ile izleyenin loncasini saldiran sanip,
					 * savunma tarafinin tetikledigi her savasta farki 0 ve odulu 100
					 * hesapliyordu. Iki lonca satiri transaction icinde kilitlenir. */
					$honorStmt = $db->prepare("SELECT ID, honor FROM guilds WHERE ID IN (:att, :def) FOR UPDATE");
					$honorStmt->execute([
						':att' => (int) $fight['guildAttacker'],
						':def' => (int) $fight['guildDefender'],
					]);
					$guildHonors = [];
					foreach ($honorStmt->fetchAll(PDO::FETCH_ASSOC) as $honorRow) {
						$guildHonors[(int) $honorRow['ID']] = (int) $honorRow['honor'];
					}
					if (!isset($guildHonors[(int) $fight['guildAttacker']], $guildHonors[(int) $fight['guildDefender']])) {
						throw new RuntimeException('Guild battle honor rows are missing.');
					}
					$attHonor = $guildHonors[(int) $fight['guildAttacker']];
					$defHonor = $guildHonors[(int) $fight['guildDefender']];
					if (abs($diff = $defHonor - $attHonor) < 2000)
						$honor = 100 + round($diff / 20);
					else
						$honor = 0;

					// update guilds honor
					if ($simulation->win) {
						if ($honor > $defHonor)
							$honor = $defHonor;
						$stmt1 = $db->prepare("UPDATE guilds SET honor = honor + :h WHERE ID = :gid");
						$stmt1->execute([':h' => $honor, ':gid' => $fight['guildAttacker']]);
						$stmt2 = $db->prepare("UPDATE guilds SET honor = GREATEST(0, honor - :h) WHERE ID = :gid");
						$stmt2->execute([':h' => $honor, ':gid' => $fight['guildDefender']]);
					} else {
						if ($honor > $attHonor)
							$honor = $attHonor;
						$stmt1 = $db->prepare("UPDATE guilds SET honor = honor + :h WHERE ID = :gid");
						$stmt1->execute([':h' => $honor, ':gid' => $fight['guildDefender']]);
						$stmt2 = $db->prepare("UPDATE guilds SET honor = GREATEST(0, honor - :h) WHERE ID = :gid");
						$stmt2->execute([':h' => $honor, ':gid' => $fight['guildAttacker']]);
					}

					$attName = $fight['attacker'];
					$defName = $fight['defender'];

					if ($simulation->win) {
						$chatTimeAtt = Chat::chatInsert("#aplus#$defName#$honor#", $fight['guildAttacker'], 0);
						$chatTimeDef = Chat::chatInsert("#dminus#$attName#$honor#", $fight['guildDefender'], 0);
					} else {
						$chatTimeAtt = Chat::chatInsert("#aminus#$defName#$honor#", $fight['guildAttacker'], 0);
						$chatTimeDef = Chat::chatInsert("#dplus#$attName#$honor#", $fight['guildDefender'], 0);
					}
				}

				// battlereward
				$battleReward = [0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0];

				if ($simulation->win) {
					$battleReward[0] = 1;
					if ($fight['guildDefender'] == 1000000) {
						$stmt = $db->prepare("UPDATE guilds SET dungeon = dungeon + 1 WHERE ID = :gid");
						$stmt->execute([':gid' => $fight['guildAttacker']]);
					} else {
						$battleReward[6] = $honor;
					}
				}

				$fightLog[] = 'fightresult.battlereward:' . join('/', $battleReward);

				/* ★ 2026-12 CHESTS: every member of the guild that won a guild war
				   (not a raid) gets War Chests (Menu → Chests). Unique per fight, so a
				   repeated request can never give them twice. A failure here must not
				   break the battle, so it is only logged. */
				if ((int) $fight['guildDefender'] !== 1000000 && function_exists('sf_chest_award_guild_war')) {
					try {
						$__winG = $simulation->win ? (int) $fight['guildAttacker'] : (int) $fight['guildDefender'];
						sf_chest_award_guild_war($db, $__winG, (int) $fight['ID'], (bool) $simulation->win);
					} catch (Throwable $e) {
						error_log('guild war chests: ' . $e->getMessage());
					}
				}

				/* ★ 2026-12 TERRITORY WAR: a won war against the owner of the winner's
				   target region (or a won raid against a neutral target) breaks a wall;
				   the last wall captures the region (sf/territory.php). */
				if (function_exists('sf_terr_on_battle')) {
					try {
						if ((int) $fight['guildDefender'] === 1000000) {
							if ($simulation->win) sf_terr_on_battle($db, (int) $fight['guildAttacker'], 0);
						} else {
							$__tw = $simulation->win ? (int) $fight['guildAttacker'] : (int) $fight['guildDefender'];
							$__tl = $simulation->win ? (int) $fight['guildDefender'] : (int) $fight['guildAttacker'];
							sf_terr_on_battle($db, $__tw, $__tl);
						}
					} catch (Throwable $e) {
						error_log('territory war: ' . $e->getMessage());
					}
				}

				// âœ… endLog korrekt setzen (wird beim Log-View ausgewertet)
				if ((int) $fight['guildDefender'] === 1000000) {
					// Raid: 0/<winFlag>/<dungeonLevel>
					$endLog = "0/" . ($simulation->win ? "1" : "0") . "/" . (int) $guildData['dungeon'];
				} else {
					// Guildwar: 1/<winnerGuildId>/<honor>
					$winnerGuild = $simulation->win ? (int) $fight['guildAttacker'] : (int) $fight['guildDefender'];
					$endLog = "1/" . $winnerGuild . "/" . (int) $honor;
				}

				// clear only the flag used by this specific fight, preserve the other one
				$stmt1 = $db->prepare("UPDATE players SET guild_fight = (guild_fight & 2) WHERE guild = :gid");
				$stmt1->execute([':gid' => $fight['guildAttacker']]);
				if ((int) $fight['guildDefender'] !== 1000000) {
					$stmt2 = $db->prepare("UPDATE players SET guild_fight = (guild_fight & 1) WHERE guild = :gid");
					$stmt2->execute([':gid' => $fight['guildDefender']]);
				}

				$fightLog = join('&', $fightLog);

				// âœ… SAVE LOGS: prepared statement (keine kaputten Inserts mehr)
				$ins = $db->prepare("
					INSERT INTO guildfightlogs (guildAttacker, guildDefender, log, endLog, time)
					VALUES (:att, :def, :log, :endlog, :time)
				");
				$ins->execute([
					':att' => (int) $fight['guildAttacker'],
					':def' => (int) $fight['guildDefender'],
					':log' => $fightLog,
					':endlog' => $endLog,
					':time' => (int) $fight['time'],
				]);

				if ($requestBattle) {
					$currentPriority = -1;
					if ((int) $fight['guildAttacker'] === (int) $playerGuild) {
						$currentPriority = 2; // prefer own attack view
					} else if ((int) $fight['guildDefender'] === (int) $playerGuild) {
						$currentPriority = 1; // fallback to defense view
					}

					if ($currentPriority >= $viewerPriority) {
						$viewerPriority = $currentPriority;
						$viewerFightLog = $fightLog;
						if ((int) $fight['guildDefender'] === (int) $playerGuild && (int) $fight['guildDefender'] !== 1000000) {
							$viewerFightLog = GroupSimulation::reverseGuildFightLog($viewerFightLog);
						}
						$viewerEndLog = $endLog;
					}
				}
			}

			if ($requestBattle && $viewerFightLog !== null) {
				$ret[] = $viewerFightLog;

				$battleReward = [0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0];
				$endLog = explode("/", $viewerEndLog);
				if ($endLog[0] == "0" && $endLog[1] == "1") {
					$battleReward[0] = 1;
				} else if ($endLog[0] == "1" && $playerGuild == $endLog[1]) {
					$battleReward[0] = 1;
					$battleReward[6] = $endLog[2];
				}
				$battleReward[3] = isset($endLog[3]) ? $endLog[3] : 0;
				$ret[] = 'fightresult.battlereward:' . join('/', $battleReward);
			}
		} else if ($requestBattle) {
			// else if fight already simulated and player wants to see the fight
			$stmt = $db->prepare("SELECT guildAttacker, guildDefender, log, endLog FROM guildfightlogs WHERE (guildAttacker = :gid1 OR guildDefender = :gid2) ORDER BY (guildAttacker = :gid3) DESC, time DESC LIMIT 1");
			$stmt->execute([':gid1' => $playerGuild, ':gid2' => $playerGuild, ':gid3' => $playerGuild]);
			$fetch = $stmt->fetch(PDO::FETCH_ASSOC);

			if ($fetch !== false) {
				$viewLog = $fetch['log'];
				if ((int) $fetch['guildDefender'] === (int) $playerGuild && (int) $fetch['guildDefender'] !== 1000000) {
					$viewLog = GroupSimulation::reverseGuildFightLog($viewLog);
				}
				$ret[] = $viewLog;

				// Get battlereward by Greg
				$battleReward = [0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0];
				$endLog = explode("/", $fetch["endLog"]);

				if ($endLog[0] == "0" && $endLog[1] == "1")
					$battleReward[0] = 1;
				else if ($endLog[0] == "1" && $playerGuild == $endLog[1]) {
					$battleReward[0] = 1;
					$battleReward[6] = $endLog[2];
				}
				$battleReward[3] = isset($endLog[3]) ? $endLog[3] : 0;

				$ret[] = 'fightresult.battlereward:' . join('/', $battleReward);
			}
		}

		// update player trigger count
		$acc->data['event_trigger_count'] = $guildData['event_trigger_count'];
		$stmt = $db->prepare("UPDATE players SET event_trigger_count = :etc WHERE ID = :pid");
		$stmt->execute([':etc' => $guildData['event_trigger_count'], ':pid' => $playerID]);
		if ($groupBattleOwnTransaction) {
			$db->commit();
			$groupBattleOwnTransaction = false;
		}
		// The first Guild object still contains the now-deleted scheduled fight.
		$guild = new Guild($playerGuild);

		$ret[] = 'Success:';
		$ret[] = "combatloglist.s:" . $acc->getCombatLog(); // Update logs
		$ret[] = 'owngroupsave.groupSave:' . $guild->getGroupSave();
		$ret[] = 'ownplayersave.playerSave:' . $acc->getPlayerSave();
		} catch (Throwable $groupBattleError) {
			if ($groupBattleOwnTransaction && $db->inTransaction()) {
				$db->rollBack();
			}
			throw $groupBattleError;
		}
		break;

	case 'playermessagewhisper':
		// Whispering by Greg
		// 19:37 Brayght:Â§ Szia
		// Args: 0 = name, 1 = message
		if (strlen((string) ($args[1] ?? '')) > 255)
			exit("&Error:text too long");
		$acc = new Account(null, null, false, false);
		$args[0] = $acc::formatUser($args[0]);
		$msg = $acc->data['name'] . ':' . ($GLOBALS["CURRTIME"]) . ':' . $args[1];
		$qry = $db->prepare('SELECT ID, name, whisper, friends, guild FROM players WHERE name=:name');
		$qry->execute([':name' => $args[0]]);
		if ($qry->rowCount() == 0)
			exit('&Error:player not found');
		$fetch = $qry->fetchAll()[0];
		if ($fetch["guild"] <= 0)
			exit("&Error:player no guild");
		if (Account::isUserIgnored($fetch['friends'], $acc->data["ID"]))
			exit("&Error:player not found"); // player is ignored
		if ($fetch['whisper'] == '') {
			$whisper = $msg;
		} else {
			$whisper = $fetch['whisper'] . '/' . $msg;
		}
		$stmt = $db->prepare("UPDATE players SET whisper = :whisper WHERE ID = :pid");
		$stmt->execute([':whisper' => $whisper, ':pid' => $fetch['ID']]);
		$ret[] = "Success:";
		break;
	case 'playercombatlogmark':
		// I don't need this
		$ret[] = 'Success:';
		break;
	case 'playerlastfightstore': // Removed
		$ret[] = 'Success:';
		break;
	case 'playercombatlogview':

		// Erwartetes Format: (DB_ID * 10) + Type
		// 0 = Arena
		// 1 = PORTAL (iblis/lonca)  (portalfightlogs) — listede tip 6/7 gorunur
		// 2 = Guild Fight
		// 3 = Raid
		// 4 = PET (zindan/arena) (petfightlogs) — listede tip 13/14 gorunur
		// 6 = UNDERWORLD        (underworldfightlogs) — listede tip 16 gorunur
		// 7 = HELLEVATOR        (hellevatorfightlogs) — listede tip 18 gorunur
		// 8 = Fortress attack   (fortressfightlogs, oyuncu SALDIRAN)
		// 9 = Fortress defense  (fortressfightlogs, oyuncu SAVUNAN)

		$val = (int) $args[0];
		$type = $val % 10;
		$id = floor($val / 10);

		// Standard Reward Array
		$battleReward = array_fill(0, 21, 0);

		// ==========================
		// ARENA
		// ==========================
		if ($type === 0) {
			$stmt = $db->prepare("
				SELECT log, endlog
				FROM playerfightlogs
				WHERE (attacker = :pid1 OR defender = :pid2)
				AND ID = :id
				LIMIT 1
			");
			$stmt->execute([':pid1' => $playerID, ':pid2' => $playerID, ':id' => $id]);
			$log = $stmt;

			if ($log->rowCount() == 0)
				exit("not found");

			$fetch = $log->fetch(PDO::FETCH_ASSOC);
			$ret[] = $fetch['log'];
			$ret[] = "Success:";

			// endlog: 0/<winFlag>/<honorDelta>/<enemyId>[/<exp>/<goldDelta>/<rankold>/<ranknew>]
			// Son dort alan D-82'de eklendi; ESKI kayitlarda yok → varsa gosterilir.
			$end = explode("/", (string) $fetch["endlog"]);

			$winFlag = isset($end[1]) ? (int) $end[1] : 0;
			$honorDiff = isset($end[2]) ? (int) $end[2] : 0;

			$battleReward[0] = $winFlag;
			$battleReward[1] = 1;
			$battleReward[5] = $honorDiff;
			if (isset($end[4])) { $battleReward[3] = (int) $end[4]; }                 // exp
			if (isset($end[5]) && (int) $end[5] !== 0) { $battleReward[2] = (int) $end[5]; } // gold (+/-)
			if (isset($end[6], $end[7])) {                                            // sira degisimi
				$battleReward[7] = (int) $end[6];
				$battleReward[8] = (int) $end[7];
			}

			$ret[] = 'fightresult.battlereward:' . join('/', $battleReward) . "/";
			break;
		}

		/* ── PORTAL — anahtar rakami 1 (listede tip 6 iblis / 7 lonca) ──────────
		   Saklanan `log`, dovus bittiginde ekrani cizen uc paketin TA KENDISI
		   (`fightheader.fighters` + `fight.r` + `winnerid`) — yeniden uretilmiyor.
		   ⚠️ TEK odul paketi: portal ekrani yalniz `battlereward` okuyor (canli
		      dovus de tek paket gonderiyor). Ikinci bir paket uydurmak ayni alani
		      kazir ve odul kutusunu bosaltirdi (D-191 EK-4).
		   ⚠️ Odul dizesi SONDAKI "/" ile birlikte saklandi; canli yanitla birebir
		      ayni olsun diye burada da oldugu gibi geri veriliyor.
		   ⚠️ Yetki: satir yalniz SAHIBINE acik (`player = :pid`). */
		if ($type === 1) {
			sf_portal_ensure_fightlog_schema($db);

			$stmt = $db->prepare("
				SELECT log, reward FROM portalfightlogs
				WHERE ID = :id AND player = :pid
				LIMIT 1
			");
			$stmt->execute([':id' => $id, ':pid' => $playerID]);

			if ($stmt->rowCount() == 0)
				exit("not found");

			$fetch = $stmt->fetch(PDO::FETCH_ASSOC);
			$ret[] = $fetch['log'];
			$ret[] = 'fightresult.battlereward:' . (string) $fetch['reward'];
			$ret[] = "Success:";
			break;
		}

		// ==========================
		// GUILD FIGHT / RAID
		// ==========================
		if ($type === 2 || $type === 3) {
			$stmt = $db->prepare("
				SELECT log, endLog
				FROM guildfightlogs
				WHERE (guildAttacker = :gid1 OR guildDefender = :gid2)
				AND ID = :id
				LIMIT 1
			");
			$stmt->execute([':gid1' => $playerGuild, ':gid2' => $playerGuild, ':id' => $id]);
			$log = $stmt;

			if ($log->rowCount() == 0)
				exit("not found");

			$fetch = $log->fetch(PDO::FETCH_ASSOC);
			$ret[] = $fetch['log'];

			$endLog = explode("/", (string) $fetch["endLog"]);

			// RAID
			if (isset($endLog[0]) && $endLog[0] == "0") {
				if (isset($endLog[1]) && $endLog[1] == "1")
					$battleReward[0] = 1;
			}

			// GUILD WAR
			if (isset($endLog[0]) && $endLog[0] == "1") {
				if (isset($endLog[1]) && (int) $endLog[1] === (int) $playerGuild) {
					$battleReward[0] = 1;
					$battleReward[6] = isset($endLog[2]) ? (int) $endLog[2] : 0;
				}
			}

			$ret[] = 'fightresult.battlereward:' . join('/', $battleReward);
			$ret[] = "Success:";
			break;
		}

		// ==========================
		// HELLEVATOR — anahtar rakami 7 (listede tip 18)
		// ==========================
		/* Saklanan `log`, dovus bittiginde ekrani cizen uc paketin TA KENDISI
		   (`fightheader.fighters` + `fight.r` + `winnerid`) — yeniden
		   uretilmiyor, oldugu gibi geri veriliyor.
		   ⚠️ Kale kaydinin tersine BURADA IKINCI BIR ODUL PAKETI YOK: Hellevator
		      ekrani yalniz `battlereward` okuyor (canli dovus de tek paket
		      gonderiyor). Ikinci bir paket uydurmak, ayni alani kazidigi icin
		      odul kutusunu BOSALTIRDI (D-191 EK-4'te yasanan hata).
		   ⚠️ Yetki: satir yalniz SAHIBINE acik (`player = :pid`). */
		/* ── PET PvP — anahtar rakami 4 (listede tip 14) ────────────────────────
		   Saklanan `log`, dovus bittiginde ekrani cizen paketlerin TA KENDISI;
		   yeniden uretilmiyor, oldugu gibi geri veriliyor (Hellevator/kale deseni).
		   ⚠️ TEK odul paketi: pet ekrani yalniz `battlereward` okuyor. Ikinci bir
		      paket uydurmak ayni alani kazir ve odul kutusunu bosaltirdi (D-191 EK-4).
		   ⚠️ Yetki: satir yalniz SAHIBINE acik (`player = :pid`). */
		if ($type === 4) {
			sf_pet_ensure_fightlog_schema($db);

			$stmt = $db->prepare("
				SELECT log, reward FROM petfightlogs
				WHERE ID = :id AND player = :pid
				LIMIT 1
			");
			$stmt->execute([':id' => $id, ':pid' => $playerID]);

			if ($stmt->rowCount() == 0)
				exit("not found");

			$fetch = $stmt->fetch(PDO::FETCH_ASSOC);
			$ret[] = $fetch['log'];
			$ret[] = 'fightresult.battlereward:' . (string) $fetch['reward'];
			$ret[] = "Success:";
			break;
		}

		/* ── UNDERWORLD — anahtar rakami 6 (listede tip 16) ─────────────────────
		   ⚠️ ODUL ANAHTARI FARKLI: underworld `fightresult.underworldpillage:`
		      kullaniyor, digerlerindeki `battlereward` DEGIL. Yanlis anahtar
		      gonderilirse ganimet ekrani bos cikar.
		   ⚠️ Saklanan log `fightadditionalplayers.r` ile BASLIYOR (basliklardaki
		      negatif id'leri o tanimliyor, D-87) — oldugu gibi geri veriliyor.
		   ⚠️ Yetki: satir yalniz SAHIBINE acik (`player = :pid`). */
		if ($type === 6) {
			sf_uw_ensure_fightlog_schema($db);

			$stmt = $db->prepare("
				SELECT log, reward FROM underworldfightlogs
				WHERE ID = :id AND player = :pid
				LIMIT 1
			");
			$stmt->execute([':id' => $id, ':pid' => $playerID]);

			if ($stmt->rowCount() == 0)
				exit("not found");

			$fetch = $stmt->fetch(PDO::FETCH_ASSOC);
			$ret[] = $fetch['log'];
			$ret[] = 'fightresult.underworldpillage:' . (string) $fetch['reward'];
			$ret[] = "Success:";
			break;
		}

		if ($type === 7) {
			sf_hell_ensure_fightlog_schema($db);

			$stmt = $db->prepare("
				SELECT log, reward FROM hellevatorfightlogs
				WHERE ID = :id AND player = :pid
				LIMIT 1
			");
			$stmt->execute([':id' => $id, ':pid' => $playerID]);

			if ($stmt->rowCount() == 0)
				exit("not found");

			$fetch = $stmt->fetch(PDO::FETCH_ASSOC);
			$ret[] = $fetch['log'];
			$ret[] = 'fightresult.battlereward:' . (string) $fetch['reward'];
			$ret[] = "Success:";
			break;
		}

		// ==========================
		// KALE SAVASI — 8 saldiri · 9 savunma  (Bugs #35)
		// ==========================
		/* Saklanan `log` alani, dovus bittiginde ekrani cizen paketlerin TA
		   KENDISI (fightheaderN/fightN/winneridN/fightgroups/additionalplayers).
		   Bu yuzden burada yeniden uretilmiyor, oldugu gibi geri veriliyor —
		   gecmisten acilan dovus canlisiyla birebir ayni cizilsin.

		   ⚠️ Odul paketlerinin SIRASI canlidakiyle AYNI olmali: iki paket de
		      `fightresult` alanina yaziyor ve SON gelen kaziyor. WIN/LOSS afisi
		      ile ganimet sayilari `fortresspillagerv1`den okunuyor (D-191 EK-4),
		      dolayisiyla o SON gelecek.
		   ⚠️ Uzunluk 25 — kisaltmak istemcinin tum yaniti dusurmesine yol aciyor
		      (`battlereward`in son alani 12 sayilik bir esya). */
		if ($type === 8 || $type === 9) {
			Fortress::ensureFightLogSchema($db);

			$stmt = $db->prepare("
				SELECT * FROM fortressfightlogs
				WHERE ID = :id AND (attacker = :pid1 OR defender = :pid2)
				LIMIT 1
			");
			$stmt->execute([':id' => $id, ':pid1' => $playerID, ':pid2' => $playerID]);

			if ($stmt->rowCount() == 0)
				exit("not found");

			$fetch = $stmt->fetch(PDO::FETCH_ASSOC);

			/* Tip, oyuncunun o satirdaki GERCEK rolunu tutmali. Tutmuyorsa istek
			   uydurulmus demektir (ornegin savunan, ayni kaydi 8 ile isteyip
			   saldiranin ganimetini gormeye calisiyor) → reddet. */
			$saldiran = ($type === 8);
			if ($saldiran !== ((int) $fetch['attacker'] === (int) $playerID))
				exit("not found");

			$kazandi = $saldiran ? (int) $fetch['won'] : (1 - (int) $fetch['won']);

			$ret[] = $fetch['log'];

			$fortReward = array_fill(0, 25, 0);
			$fortReward[0] = $kazandi;
			$ret[] = 'fightresult.battlereward:' . join('/', $fortReward);

			$pillage     = array_fill(0, 25, 0);
			$pillage[0]  = $kazandi;
			$pillage[21] = (int) ($saldiran ? $fetch['att_stone'] : $fetch['def_stone']);
			$pillage[22] = (int) ($saldiran ? $fetch['att_wood']  : $fetch['def_wood']);
			$pillage[23] = (int) ($saldiran ? $fetch['att_honor'] : $fetch['def_honor']);
			$pillage[24] = (int) ($saldiran ? $fetch['att_units'] : $fetch['def_units']);
			$ret[] = 'fightresult.fortresspillagerv1:' . join('/', $pillage);

			$ret[] = "Success:";
			break;
		}

		exit("not found");
		break;

	case 'playersetdescription':
		$qry = $db->prepare("UPDATE players SET description = :description WHERE ID = :pid");
		$qry->execute([
			':description' => $args[0],
			':pid' => $playerID
		]);
		$ret[] = 'Success:';
		break;
	case 'poll':
		if (isset($GLOBALS['playerID']) && (int) $GLOBALS['playerID'] > 0) {
			ensureHellevatorSchema($db);
			processHellevatorEventClosure($db, (int) $GLOBALS["CURRTIME"]);
		}

		if ($GLOBALS["CURRTIME"] >= $eventend && ($currEvent != 0 || $currSpecialSub != 0)) {
			$currEvent = 0;
			$currSpecialSub = 0;

			// Update settings.php
			$settingsFile = 'settings.php'; // Pfad anpassen falls nÃ¶tig
			if (file_exists($settingsFile)) {
				$content = file_get_contents($settingsFile);

				// Ersetze nur die Zahlenwerte der beiden Variablen
				$content = preg_replace(
					'/(\$currEvent\s*=\s*)(\d+)(;)/',
					'${1}0${3}',
					$content
				);
				$content = preg_replace(
					'/(\$currSpecialSub\s*=\s*)(\d+)(;)/',
					'${1}0${3}',
					$content
				);

				file_put_contents($settingsFile, $content);
			}
		}

		$ret[] = 'tavernspecial:' . $currEvent;
		$ret[] = 'tavernspecialsub:' . $currSpecialSub;
		$ret[] = 'tavernspecialend:' . $eventend;
		$time = $GLOBALS["CURRTIME"];
		$update = false;
		// Live Unlocks (Achievements + Dungeons) direkt Ã¼ber Poll
		// Dadurch kommen Unlock/Animationen sofort, ohne dass der Spieler eine Aktion machen muss.
		$acc_live = new Account();
		foreach ($acc_live->handleContextualUpdates(true) as $pkt) {
			$ret[] = $pkt;
		}

		//fortress unit train
		if ($playerData['ut1'] > 0 || $playerData['ut2'] > 0 || $playerData['ut3'] > 0) {
			$accUpdate = false;
			$qryArgs = [];
			for ($i = 1; $i <= 3; $i++) {
				if ($playerData["ut$i"] > 0 && ($timeElapsed = $GLOBALS["CURRTIME"] - $playerData["uttime$i"]) > 600) {
					$accUpdate = true;
					$units = floor($timeElapsed / 600);
					if ($units > $playerData["ut$i"]) {
						// Important fix by Greg - no minus soldier training, no more than max soldiers
						$units = $playerData["ut$i"];
					}
					if ($units < $playerData["ut$i"])
						$newtime = $playerData["uttime$i"] + $units * 600;
					else
						$newtime = 0;
					$qryArgs[] = "ut$i = ut$i - $units, u$i = u$i + $units, uttime$i = $newtime";
				}
			}
			if ($accUpdate) {
				$stmt = $db->prepare("UPDATE fortress SET " . join(',', $qryArgs) . " WHERE owner = :pid");
				$stmt->execute([':pid' => $playerID]);
				$acc = new Account();
				$ret[] = 'ownplayersave.playerSave:' . $acc->getPlayerSave();
			}
		} else {
			// Live messages + Admin-News (ohne 30s Intervall)
			// - PMs: reciver = playerID, neu seit poll (Sekunden-Race vermeiden)
			// - Admin-News: reciver = 0, nur "neu seit letztem Poll" -> Popup kommt genau 1x
			$pollCutoff = max(0, (int) $playerPoll - 1);

			$stmt1 = $db->prepare("SELECT COUNT(*) AS c FROM messages WHERE reciver = :pid AND time >= :cutoff");
			$stmt1->execute([':pid' => $playerID, ':cutoff' => $pollCutoff]);
			$pmNew = (int) $stmt1->fetch(PDO::FETCH_ASSOC)['c'];

			$stmt2 = $db->prepare("SELECT COUNT(*) AS c FROM messages WHERE reciver = 0 AND hasRead = 0 AND time >= :cutoff");
			$stmt2->execute([':cutoff' => $pollCutoff]);
			$newsNew = (int) $stmt2->fetch(PDO::FETCH_ASSOC)['c'];

			if ($pmNew > 0 || $newsNew > 0) {
				$update = true;

				$messages = getMixedMessageList($db, (int) $playerID);
				$ret[] = 'messagelist.r:' . Chat::formatMessages($messages);

				// Trigger-Wert fÃ¼r Client-Popup/Refresh:
				// - bevorzugt echte PM-ID
				// - falls nur Admin-News (ID=0), nimm Zeitstempel der neuesten Nachricht
				$trigger = getFirstPmIdFromMessageList($messages);
				if ($trigger <= 0 && isset($messages[0]['time'])) {
					$trigger = (int) $messages[0]['time'];
				}
				$ret[] = '#ownplayersave.playerSave:434/' . $trigger;

				//check if kick from guild message, load playerdata
			}
		}
		//types: 1 - quest, 2 - guild, 3 - raid, 4 - dungeon, 5 - tower, 6 - portal, 7 = gportal, 8 - fortressAtt, 9 - fortressDef, 10 - dark dungeons
		//ID,target name, win, type, time, marked
		// $ret[] = "combatloglist.s:1234,603,0,1,1456680807,0;1234,Nowakowscy,1,2,1456677448,0;";
		//guild chat and guild refreshing
		if ($playerGuild > 0) {
			$stmt1 = $db->prepare("SELECT event_trigger_count FROM guilds WHERE ID = :gid");
			$stmt1->execute([':gid' => $playerGuild]);
			$guildEtc = (int) $stmt1->fetch(PDO::FETCH_ASSOC)['event_trigger_count'];
			$forceGuildRefresh = $guildEtc > (int) $playerData['event_trigger_count'];

			// $chat = $db->query("SELECT players.name, guildchat.message, guildchat.time FROM guildchat LEFT JOIN players ON guildchat.playerID = players.ID 
			//  WHERE guildchat.guildID = $playerGuild AND guildchat.time > $playerPoll ORDER BY guildchat.time DESC LIMIT 5");
			$stmt2 = $db->prepare("SELECT Max(time) as newm, Max(chattime) as chattime FROM guildchat WHERE guildID = :gid");
			$stmt2->execute([':gid' => $playerGuild]);
			$chat = $stmt2->fetch(PDO::FETCH_ASSOC);

			$stmt3 = $db->prepare("SELECT whisper FROM players WHERE ID = :pid");
			$stmt3->execute([':pid' => $playerID]);
			$whisperRow = $stmt3->fetch(PDO::FETCH_ASSOC);
			$whisper = $whisperRow ? $whisperRow['whisper'] : '';
			if ($chat['newm'] > $playerPoll || $whisper != '' || $forceGuildRefresh) {
				$update = true;
				$chattime = $chat['chattime'];
				$chat = Chat::getChat($playerGuild);
				$ret[] = 'chathistory.s(5):' . Chat::formatChat($chat);
				$ret[] = "chattime:$chattime";
				// Whispers by Greg
				$whisper = Chat::formatWhispers($whisper);
				if ($whisper != '') {
					$ret[] = 'chatwhisper.s:' . $whisper;
					$stmt = $db->prepare("UPDATE players SET whisper = '' WHERE ID = :pid");
					$stmt->execute([':pid' => $playerID]);
				}
				//IF system message, poll guild dataww
				if (Chat::containsSystemMessage($chat) || $playerPoll < $time - 10 || $forceGuildRefresh) {
					$guild = new Guild($playerGuild);
					$ret[] = 'owngroupsave.groupSave:' . $guild->getGroupSave();
					$ret[] = "owngrouppotion.r:" . $guild->getPotionData();
					$ret[] = "owngroupknights.r:" . $guild->getHokData();
					$ret[] = "owngroupname.r:" . $guild->data['name'];
					//$ret[] = "owngroupdescription.s:".$guild->data['descr']; // TODO DESCR
					$ret[] = "owngroupmember.r:" . $guild->getMemberList();
					$ret[] = "owngrouprank:" . $guild->getRank();
					appendGuildPetStatePackets($db, $ret, $acc_live->data, $guild);
					if (($oga = $guild->getOwnGroupAttack()) !== false)
						$ret[] = $oga;
					if ($forceGuildRefresh) {
						$stmt = $db->prepare("UPDATE players SET event_trigger_count = :etc WHERE ID = :pid");
						$stmt->execute([':etc' => $guildEtc, ':pid' => $playerID]);
						$playerData['event_trigger_count'] = $guildEtc;
					}
				}
				//pull all shit above and bellow, namelist, potionlist, etc...
			} else if ($playerPoll < $time - 30) {
				//check time and load guild here every 60 sec or something?
				$update = true;
				$guild = new Guild($playerGuild);
				$ret[] = 'owngroupsave.groupSave:' . $guild->getGroupSave();
				$ret[] = "owngrouppotion.r:" . $guild->getPotionData();
				$ret[] = "owngroupknights.r:" . $guild->getHokData();
				$ret[] = "owngroupname.r:" . $guild->data['name'];
				//$ret[] = "owngroupdescription.s:".$guild->data['descr']; // TODO DESCR
				$ret[] = "owngroupmember.r:" . $guild->getMemberList();
				$ret[] = "owngrouprank:" . $guild->getRank();
				appendGuildPetStatePackets($db, $ret, $acc_live->data, $guild);
				if (($oga = $guild->getOwnGroupAttack()) !== false)
					$ret[] = $oga;
			}
		}
		//LIMIT THIS, CHECK IF 1 MIN GONE BY, chat will rek dis
		//update variable is true if player has recieved a message or read chat, without it shit will keep pulling
		if ($update || $playerPoll < $time - 90) {
			$stmt = $db->prepare("UPDATE players SET poll = :time WHERE ID = :pid");
			$stmt->execute([':time' => $time, ':pid' => $playerID]);
		}
		$acc = new Account();

		// Standard-State IMMER mitschicken (damit alles live aktuell bleibt â€“ ohne renew-Flag)
		$ret[] = "ownplayersave.playerSave:" . $acc->getPlayerSave();
		$ret[] = $acc->getDungeonResponse();
		if ((int) ($acc->data['guild'] ?? 0) > 0) {
			appendGuildPetStatePackets($db, $ret, $acc->data);
		}

		// IMPORTANT:
// Unlock animations (incl. dungeon unlocks) are already handled above via:
//   foreach ($acc_live->handleContextualUpdates(true) as $pkt) { ... }
// Sending another unlockfeature packet here (especially an empty one) can override/cancel
// the client-side animation. So we intentionally DO NOT send a second unlockfeature here.

		// Kalenderinfo IMMER mitschicken (damit Kalender sofort aktuell ist)
		$ret[] = 'calenderinfo:' . sf_calendar_get_info_string($acc->data);

		$ret[] = 'Success:';

		break;
	case 'groupsetdescription':
		// By Greg
		// args 0 is description
		if ($playerData['guild_rank'] != 1) {
			exit('&Error:');
		}
		$qry = $db->prepare("UPDATE guilds SET descr = :descr WHERE ID = :playerGuild");
		$qry->execute([
			':descr' => $args[0],
			':playerGuild' => $playerGuild
		]);
		$ret[] = "Success:";
		break;
	case "playergamblegold":
		// By Greg
		// args 0 is how much the player would gamble
		$qry = $db->prepare("SELECT silver FROM players WHERE ID = :pid");
		$qry->execute([':pid' => $playerID]);
		$currentSilver = (int) $qry->fetchColumn();
		$wager = sf_ac_parse_positive_int($args[0] ?? '', $currentSilver, 'forged_gold_wager');
		if (rand(1, 3) == 3) {
			$gamble = $wager;
		} else {
			$gamble = -$wager;
		}
		$stmt = $db->prepare("UPDATE players SET silver = silver + :delta WHERE ID = :pid AND silver >= :wager");
		$stmt->execute([':delta' => $gamble, ':pid' => $playerID, ':wager' => $wager]);
		if ($stmt->rowCount() !== 1) sf_ac_abort('rejected', '&Error:need more gold');
		if ($gamble > 0) {
			/* This is not a raised cap: the exact positive delta comes from the
			 * server-generated win and is registered only after the guarded UPDATE. */
			sf_ac_allow_positive_delta('silver', $gamble, 'authoritative_gold_gamble_win');
		}

		// Daily Quest logic (gambler - Type 24)
		$acc = new Account(null, null, false, false);
		if ($gamble > 0 && $acc->data["dq_type"] == 24 && $acc->data["dq_current"] < $acc->data["dq_outof"]) {
			$stmt = $db->prepare("UPDATE players SET dq_current = dq_current + 1 WHERE ID = :id");
			$stmt->execute([':id' => $acc->data['ID']]);
			$acc->data['dq_current']++;
		}
		if ($gamble > 0) {
			$meta = sf_get_account_achi_meta($acc);
			$meta['hutch_wins'] = max(0, (int) ($meta['hutch_wins'] ?? 0)) + 1;
			sf_set_account_achi_meta($acc, $meta);
			sf_save_account_achi_data($acc);
		}
		$ret[] = "Success:";
		$ret[] = "gamblegoldvalue:" . $gamble;
		$ret[] = "ownplayersave.playerSave:" . $acc->getPlayerSave();
		$ret[] = "timestamp:" . $GLOBALS["CURRTIME"];
		break;
	case 'rolldice':
		$acc = new Account(null, null, false, false);
		if (time() > strtotime($acc->data['dice_time'])) {
			$cost = 0;
		} else {
			$cost = 1;
		}

		/* ⚠️ Odeme ve gunluk hak kontrolu BURADAN ASAGI TASINDI (2026-08-09).
		   Ikisi de yalnizca YENI OYUN baslatilirken gecerli; ikinci atista
		   uygulanirsa oyuncu kendi oyununu bitiremiyor. Bkz. asagidaki blok. */

		$uw = new Underworld($acc->data['ID']);
		$qry = $db->prepare("SELECT b0, wood, stone FROM fortress WHERE owner = :pid");
		$qry->bindParam(':pid', $acc->data["ID"]);
		$qry->execute();
		$fortdata = $qry->fetch(PDO::FETCH_ASSOC);

		$dice = [];
		$reward = false;
		$rolledFiveOfKind = false;
		$activeDiceRound = sf_ac_dice_active($db, (int) $acc->data['ID']);
		if ($activeDiceRound !== null && time() - (int) $activeDiceRound['started_at'] > 300) {
			sf_ac_dice_consume($db, (int) $acc->data['ID']);
			$activeDiceRound = null;
		}
		$submittedDice = [];
		for ($i = 0; $i < 5; $i++) {
			$rawDie = (string) ($args[$i + 1] ?? '');
			if (!preg_match('/^[0-6]$/', $rawDie)) {
				sf_ac_security_event('forged_dice_value', 'critical', 100, 'An invalid dice face was submitted.', ['slot' => $i]);
				sf_ac_abort('exploit_blocked', '&Error:cannot roll yet');
			}
			$submittedDice[$i] = (int) $rawDie;
		}
		if ($activeDiceRound !== null) {
			for ($i = 0; $i < 5; $i++) {
				if ($submittedDice[$i] !== 0 && $submittedDice[$i] !== (int) $activeDiceRound['dice'][$i]) {
					sf_ac_security_event('forged_dice_result', 'critical', 100, 'A held die did not match the server-issued first roll.', ['slot' => $i]);
					sf_ac_abort('exploit_blocked', '&Error:cannot roll yet');
				}
				$dice[$i] = $submittedDice[$i] === 0 ? rand(1, 6) : $submittedDice[$i];
			}
			$reward = true;
			if (!sf_ac_dice_consume($db, (int) $acc->data['ID'])) {
				sf_ac_security_event('dice_replay', 'critical', 100, 'A dice reward round was already consumed.');
				sf_ac_abort('exploit_blocked', '&Error:cannot roll yet');
			}
		} else {
			foreach ($submittedDice as $die) {
				if ($die !== 0) {
					sf_ac_security_event('dice_reward_without_round', 'critical', 100, 'A dice reward was requested without a server-issued first roll.');
					sf_ac_abort('exploit_blocked', '&Error:cannot roll yet');
				}
			}
			for ($i = 0; $i < 5; $i++) $dice[$i] = rand(1, 6);
		}

		/* ★★ GUNLUK HAK KONTROLU ARTIK YALNIZ YENI OYUNDA (2026-08-09)
		   Bir zar OYUNU istemciden IKI istek olarak gelir:
		     1. atis → bes arg da 0 → rastgele zar, oyun sayaci (`dice`) +1, ucret alinir
		     2. atis → tutulan zarlarin degeri gonderilir → `$reward = true`, odul verilir
		   Gunluk sinir ikisine birden uygulaniyordu. Sinir 11'ken bu gorunmuyordu
		   (11. oyun tamponu yutuyordu); 10'a cekince 10. oyunun IKINCI atisi
		   `dice >= 10` diye reddedildi: oyuncu son oyununu bitiremiyor, ekranda
		   hata kutusu aciliyordu. Kullanici bildirdi: "roll'a tiklaninca o hata
		   cikiyor, oysa hak bitince direkt 'enough for today' ekrani gelmeli."
		   Duzeltme: kontrol `!$reward` ile sinirli — 10 oyun tam oynanir, 11.'si baslamaz.

		   "Enough for today" EKRANINI bu blok cizdirmez; onu istemci `dicerolltoday`
		   (playerSave 651, bkz. sf/account.php) 0 olunca kendisi cizer. Buradaki
		   hata anahtari yalnizca panel bayatken tiklanirsa devreye giren emniyet.

		   Odeme kontrolu de buraya alindi: ikinci atista `mush < 1` diye
		   reddedilmemeli, o atis zaten ucretsiz. */
		if (!$reward) {
			if ($cost > $acc->data['mush']) {
				exit_fixed('Error:need more coins');
			}
			/* ★ Lucky Day HAM SAYI listesiyle degil BIT TESTIYLE (`sf_event_on`).
			   Sinir istemcinin cizdigi degerle ayni olmali: normalde 10, Lucky Day'de 20.
			   Istemci sayaci "x / 10" gosteriyor; sunucu 11 kabul edince sayac tasip
			   geri sariyordu (10/10 → 9/10). */
			$maxDiceLimit = sf_event_on('luckyday') ? 20 : 10;
			if ($acc->data['dice'] >= $maxDiceLimit) {
				/* ★ ISTEMCININ TANIDIGI ANAHTAR — ham metin degil.
				   `&Error:cannot roll yet` → error_cannot_roll_yet_title/_text
				   = "Enough for today! / You rolled enough dice for today!"
				   (Eskisi `'&Error: Du kannst nicht mehr'` idi: Almanca ham metin,
				   ustelik iki nokta sonrasi bosluklu → istemci hicbir sey cizmiyordu.)
				   ⚠️ Yeni bir hata mesaji yazmadan once dil paketinde
				      `error_<anahtar>_title` var mi BAK — D-164. */
				exit('&Error:cannot roll yet');
			}
		}
		//dennis ErhÃ¶hung der blacksmith_points
		$acc->data['diceroll_points'] += 1; // ErhÃ¶hung der diceroll_points
		$stmt = $db->prepare("UPDATE players SET diceroll_points = :pts WHERE ID = :pid");
		$stmt->execute([':pts' => $acc->data['diceroll_points'], ':pid' => $acc->data['ID']]);
		// Daily Quest logic (dice)
		if ($acc->data["dq_type"] == 21 && $acc->data["dq_current"] < $acc->data["dq_outof"]) {
			$stmt = $db->prepare("UPDATE players SET dq_current = dq_current + 1 WHERE ID = :pid");
			$stmt->execute([':pid' => $acc->data['ID']]);
		}
		/* ★★ ZAR OYUNU — OLAY KONTROLLERI HAM SAYI LISTESIYDI, BIT TESTINE CEVRILDI.
		   Buradaki ve asagidaki `$currEvent == 22 || $currEvent == 105` gibi listeler
		   ELLE yazilmis ve EKSIK: ilan edilen bonusu tasiyan bircok event listede yok,
		   dolayisiyla oyuncu takvimde gordugu bonusu ALMIYORDU. Olculen eksikler:
		     · altin  (bit 1  Glorious Gold Galore)      → 17, 11, 14, 15 listede yok
		     · odun/tas (bit 4 Fantastic Fortress Fest.) → 12, 25, 8
		     · ruh    (bit 5  Days of Doomed Souls)      → 15
		     · arcane (bit 8  Forge Frenzy Festival)     → 11, 12, 25, 8
		     · 21 zar (bit 14 Lucky Day)                 → 11, 25
		   Bit karsiliklari, listelerin ORTAK bitinden geri turetildi ve istemcinin
		   kendi `event_description_*` metinleriyle dogrulandi (ornegin Fantastic
		   Fortress Festivity: "You can find wood and stone on quests"). */
		if ($reward) {
			$dice_data = array_count_values($dice);
			arsort($dice_data);
			$__epicWin  = false;   // 1 numarali yuz bu turda EPIC olarak mi odendi
			$__epicSlot = false;

			foreach ($dice_data as $type => $count) {
				if ($count >= 3) {
					if ($count >= 5) {
						$rolledFiveOfKind = true;
					}
					// Multiplikator bestimmen
					$m = match ($count) {
						4 => 2,
						5 => 5,
						default => 1,
					};

					// Berechnung des Wertes fÃ¼r jede WÃ¼rfelart
					$value = 0;
					switch ($type) {
						case 1: // Gold  —  ya da olay acikken EPIC (bkz. asagidaki not)
							/* ═══ EPIC GOOD LUCK EXTRAVAGANZA (bit 10) — liste md.26 ═══
							   MEKANIK ISTEMCIDEN OKUNDU, TAHMIN DEGIL:
							     · `DiceRewardType` enum'u (global-metadata.dat):
							         1 RewardGoldOrEpic · 2 RewardStone · 3 RewardWood
							         4 RewardSouls      · 5 RewardArcane · 6 RewardHourglass
							       Yani ALTIN YUZU ile EPIC YUZU AYNI YUZ. Olay acikken
							       istemci o zarin dokusunu degistiriyor
							       (`DiceGameDiceComponent.normalTexture / epicTexture`,
							        `DiceGameScreen.IsEpicGambleEvent`, `rewardIconEpic`).
							     · Odul dil paketinde acikca yaziyor:
							         dice_epic_reward_3 = epic item
							         dice_epic_reward_4 = epic weapon
							         dice_epic_reward_5 = epic weapon (level+3)
							       Yani epik de diger yuzler gibi 3/4/5 ESLESME kuralina
							       tabi; ayri bir sans atisi YOK.
							   ⚠️ ONCEKI HALI YANLISTI: oyun basina `rand(1,100) <= 10`
							      ile rastgele epik veriyordu — zarla hicbir ilgisi yoktu.
							   ⚠️ Olay acikken bu yuzden ALTIN CIKMAZ; oyunun tasarimi bu.
							      Tek istisna canta dolu olmasi: esya konulamayacagi icin
							      oyuncuyu bos birakmamak adina altina donuyoruz.
							   ⚠️ Canta yuvasi `getFreeBackpackSlot()` ile aliniyor; kendi
							      aralik hesabimi YAZMIYORUM (D-176'da esyalar tam bu
							      yuzden bozulmustu). */
							if (sf_event_on('epic_gamble')) {
								$__epicSlot = $acc->getFreeBackpackSlot();
								if ($__epicSlot !== false) {
									$__epicWin = true;
									$value = 1;   // adet; istemci metni dice_epic_reward_<count>
									break;
								}
							}
							$value = sf_event_on("gold")       /* bit 1  Glorious Gold Galore */
								? rand(500000000, 1000000000)
								: rand(25000000, 50000000);
							break;

						case 2: // Stone
							$value = sf_event_on("fortress")   /* bit 4  Fantastic Fortress Festivity */
								? rand(50000, 2500000)
								: rand(25000, 500000);
							break;

						case 3: // Wood
							$value = sf_event_on("fortress")   /* bit 4  Fantastic Fortress Festivity */
								? rand(500000, 1000000)
								: rand(25000, 500000);
							break;

						case 4: // Soul
							$value = sf_event_on("souls")      /* bit 5  Days of Doomed Souls */
								? rand(10000, 150000)
								: rand(5000, 75000);
							break;

						case 5: // Arcane
							$value = sf_event_on("blacksmith") /* bit 8  Forge Frenzy Festival */
								? rand(3000, 100000)
								: rand(1500, 50000);
							break;

						case 6: // Hourglass
							$value = match ($count) {
								3 => 10,
								4 => 25,
								5 => 50,
								default => 0,
							};
							break;
					}

					// Multiplikation anwenden, nur wenn es keine festen Werte sind
					// (epik odul bir ADET, carpilmaz — 4/5 eslesme zaten daha iyi esya verir)
					if (!$__epicWin && $type !== 6 && $m > 1) {
						$value *= $m;
					}

					// Sicherstellen, dass der Wert mindestens 1 ist
					$value = max($value, 1);

					// Datenbank-Update basierend auf dem Typ
					switch ($type) {
						case 1: // Gold  —  ya da EPIC (yukaridaki nota bak)
							if ($__epicWin) {
								/* dice_epic_reward_3/4/5 birebir:
								     3 eslesme → epic item   (tur rastgele 1..10)
								     4 eslesme → epic weapon (tur 1)
								     5 eslesme → epic weapon, seviye +3
								   `place='dungeon'` + `epicCa=100` ⇒ genItem icinde
								   `$epicChance = 100` (sf/item.php:589-590). */
								$__epicItem = Item::genItem(
									($count >= 4) ? 1 : rand(1, 10),
									($count >= 5) ? $acc->lvl + 3 : $acc->lvl,
									$acc->class,
									100,
									0,
									'dungeon'
								);
								$acc->insertItem($__epicItem, $__epicSlot);
								sf_log_game_event('event.epic_gamble_item', [
									'player' => (int) $acc->data['ID'],
									'count'  => (int) $count,
									'slot'   => (int) $__epicSlot,
								]);
								break;
							}
							$stmt = $db->prepare("UPDATE players SET silver = silver + :val WHERE ID = :pid");
							$stmt->execute([':val' => $value, ':pid' => $acc->data["ID"]]);
							break;
						case 2: // Stone
							/* ★ KALE DISI kaynak ⇒ once GIZLI DEPO, tasan ana depoya (D-197) */
							Fortress::addOutsideResources($db, (int) $acc->data["ID"], 0, (int) $value);
							break;
						case 3: // Wood
							/* ★ KALE DISI kaynak ⇒ once GIZLI DEPO, tasan ana depoya (D-197) */
							Fortress::addOutsideResources($db, (int) $acc->data["ID"], (int) $value, 0);
							break;
						case 4: // Soul
							$stmt = $db->prepare("UPDATE underworld SET soul = soul + :val WHERE owner = :pid");
							$stmt->execute([':val' => (int) $value, ':pid' => $acc->data["ID"]]);
							break;
						case 5: // Arcane
							$blacksmith_parts = explode("/", $acc->data["blacksmith"]);
							$blacksmith_parts[1] += $value;
							$acc->data["blacksmith"] = implode("/", $blacksmith_parts);
							$stmt = $db->prepare("UPDATE players SET blacksmith = :bs WHERE ID = :pid");
							$stmt->execute([':bs' => $acc->data['blacksmith'], ':pid' => $acc->data["ID"]]);
							break;
						case 6: // Hourglass
							$stmt = $db->prepare("UPDATE players SET hourglass = hourglass + :val WHERE ID = :pid");
							$stmt->execute([':val' => $value, ':pid' => $acc->data["ID"]]);
							break;
					}

					$ret[] = 'dicereward:' . $type . '/' . $value;
					break;
				}
			}
		} else {
			$date = date('Y-m-d H:i:s', time() + 3600);
			$stmt = $db->prepare("SELECT mush, hourglass FROM players WHERE ID = :pid");
			$stmt->execute([':pid' => $acc->data["ID"]]);
			$player = $stmt->fetch(PDO::FETCH_ASSOC);
			$paid = false;
			if ($player['hourglass'] >= $cost) {
				$stmt = $db->prepare("UPDATE players SET hourglass = hourglass - :cost, dice = dice + 1, dice_time = :dt WHERE ID = :pid AND hourglass >= :required");
				$stmt->execute([':cost' => $cost, ':dt' => $date, ':pid' => $acc->data["ID"], ':required' => $cost]);
				$paid = $stmt->rowCount() === 1;
			} elseif ($player['mush'] >= $cost) {
				$stmt = $db->prepare("UPDATE players SET mush = mush - :cost, dice = dice + 1, dice_time = :dt WHERE ID = :pid AND mush >= :required");
				$stmt->execute([':cost' => $cost, ':dt' => $date, ':pid' => $acc->data["ID"], ':required' => $cost]);
				$paid = $stmt->rowCount() === 1;
			} else {
				echo "Nicht genÃ¼gend Ressourcen, um zu bezahlen.";
			}
			if (!$paid) sf_ac_abort('rejected', '&Error:need more coins');
			sf_ac_dice_start($db, (int) $acc->data['ID'], $dice);
		}
		if ($rolledFiveOfKind) {
			$meta = sf_get_account_achi_meta($acc);
			$meta['dice_five_of_kind'] = 1;
			sf_set_account_achi_meta($acc, $meta);
			sf_save_account_achi_data($acc);
		}

		$acc2 = new Account(null, null, true, false);
		$ret[] = 'args:' . join('|', $args);
		$ret[] = 'dicestatus:' . join('/', $dice);
		$ret[] = "ownplayersave.playerSave:" . $acc2->getPlayerSave();

		if ($uw->haveIt) {
			$uw2 = new Underworld($acc2->data['ID']);
			if ($acc2->hasTower()) {
				$ret[] = "owntower.towerSave:" . $acc2->getTowerSave($uw2) . "/";
			}
			$ret[] = "underworldprice.underworldPrice(10):" . $uw2->getUpgradePrice();
			$ret[] = "underworldupgradeprice.underworldupgradePrice(3):" . $uw2->getUnitUpgradePrice();
			$ret[] = "underworldmaxsouls:" . $uw2->getMaxSouls();
		}

		$ret[] = "Success:";
		break;
	case "playergamblecoins":
		$qry = $db->prepare("SELECT mush FROM players WHERE ID = :pid");
		$qry->execute([':pid' => $playerID]);
		$currentMush = (int) $qry->fetchColumn();
		$wager = sf_ac_parse_positive_int($args[0] ?? '', $currentMush, 'forged_mushroom_wager', '&Error:need more coins');
		$gambleResult = sf_ei_play_mushroom_gamble($db, (int) $playerID, $wager);
		if (!$gambleResult['ok']) sf_ac_abort('rejected', (string) $gambleResult['message']);
		$gamble = (int) $gambleResult['delta'];
		if ($gamble > 0) sf_ac_allow_positive_delta('mush', $gamble, 'authoritative_capped_mushroom_gamble_win');
		// Daily Quest logic (gambler - Type 24)
		$acc = new Account(null, null, false, false);
		if ($gamble > 0 && $acc->data["dq_type"] == 24 && $acc->data["dq_current"] < $acc->data["dq_outof"]) {
			$stmt = $db->prepare("UPDATE players SET dq_current = dq_current + 1 WHERE ID = :pid");
			$stmt->execute([':pid' => $acc->data['ID']]);
			$acc->data['dq_current']++;
		}
		if ($gamble > 0) {
			$meta = sf_get_account_achi_meta($acc);
			$meta['hutch_wins'] = max(0, (int) ($meta['hutch_wins'] ?? 0)) + 1;
			sf_set_account_achi_meta($acc, $meta);
			sf_save_account_achi_data($acc);
		}
		$ret[] = "Success:";
		$ret[] = "gamblegoldvalue:" . $gamble;
		$ret[] = "ownplayersave.playerSave:" . $acc->getPlayerSave();
		$ret[] = "timestamp:" . $GLOBALS["CURRTIME"];
		break;
	case "playergoldframebuy":
		$acc = new Account($playerData, null, false, false);
		if ($acc->data['gframe'] == 1)
			exit('&Error:');
		$acc->data['mush'] -= 1000;
		$acc->data['gframe'] = 1;
		if ($acc->data['mush'] < 0)
			exit('&Error:need more coins');
		$stmt = $db->prepare("UPDATE players SET gframe = :gf, mush = :mush WHERE ID = :pid");
		$stmt->execute([':gf' => $acc->data['gframe'], ':mush' => $acc->data['mush'], ':pid' => $acc->data['ID']]);
		$ret[] = "Success:";
		$ret[] = "ownplayersave.playerSave:" . $acc->getPlayerSave();
		$ret[] = "timestamp:" . $GLOBALS["CURRTIME"];
		break;
	case 'playergetpets':
		$acc = new Account(null, null, true, true);
		$pD = new Pets();
		if ($pD->havePets()) {
			$ret[] = "petsdefensetype:" . $pD->pvpData[0][1];
			$ret[] = "ownpets.petsSave:" . $pD->getPetsSave();
		}
		$ret[] = "Success:";
		break;
	case "petsgetstats":
		// Pet stats by Greg
		$pet = intval($args[0]);
		$pD = new Pets();
		$pS = $pD->getPetStats($pet);
		if ($pS[0] < 1)
			exit("Success:"); // Don't have pet wtf, kys tryhard hacker
		$ret[] = "ownpetsstats.petsStats:$pet/$pS[0]/50/$pS[2]/" . implode("/", $pS[3]) . "/0/0/0/0/0/4/4/0/";
		$ret[] = "Success:";
		break;
	case "playerpetfeed":
		$acc = new Account(null, null, false, false);
		$pD = new Pets();
		$now = floor((time() - strtotime("2010-01-01")) / 86400) % 365;
		$pet = $pD->getPetStats($args[0]);
		if ($pet[0] == 0) { // Don't have pet
			exit('&error:this pet is not in your collection');
		}
		if ($pet[0] >= 100) // Pet max 100
			exit("&Error:pet is maxed out");//dennis
		$petFed = isset($pD->fedData[$args[0] - 1]) ? $pD->fedData[$args[0] - 1] : [0, 0];
		/* ★ ASSEMBLY OF AWESOME ANIMALS — "Pets can be fed with 9 fruits a day"
		   (istemcinin kendi metni: `event_description_petday`).

		   ESKI HAL: ham deger listesi
		       $currSpecialSub == 2632 || 106 || 33564 || 42 || 1055 || 131690
		   Iki ayri sekilde bozuktu:
		     · **2632 ve 106 preset tablosunda HIC YOK** — olu degerler, hicbir gun eslesmez.
		     · Pet biti (bit 3) tasiyan `27`, `12` ve `8` numarali eventler listede YOK
		       ⇒ o gunlerde takvim "9 meyve" diyor, sunucu 3'te birakiyordu.
		   Oyuncunun "its 3 always" bildirimi tam olarak bu.

		   YENI HAL: bit 3 testi. Limit tek yerde tanimli, olay acikken 9, degilse 3. */
		$petFeedLimit = sf_event_on('pets') ? 9 : 3;
		if ($petFed[0] >= $petFeedLimit && $petFed[1] == $now) { // bugun zaten doydu
			exit('&Error: pet is not hungry');
		}
		$names = ["food_black", "food_orange", "food_green", "food_red", "food_blue"][$pet[1] - 1];
		$food = $acc->data[$names];
		if ($food < 1) { // Wrong class? IDK
			exit('&error:');
		}
		$pD->petData[$args[0] - 1] += 1;
		// Fed++
		if ($petFed[1] != $now) {
			$petFed[0] = 1;
			$petFed[1] = $now;
		} else
			$petFed[0]++;
		$acc->data[$names] -= 1;
		$stmt = $db->prepare("UPDATE players SET {$names} = {$names} - 1 WHERE ID = :pid");
		$stmt->execute([':pid' => $acc->data['ID']]);
		$pD->fedData[$args[0] - 1] = $petFed;
		$petData = implode("/", $pD->petData);
		$fedData = json_encode($pD->fedData);
		$qry = $db->prepare('UPDATE players SET pets = ?, petsFed = ? WHERE ID = ?');
		$qry->execute([$petData, $fedData, $acc->data['ID']]);
		// Daily Quest logic (Feed Pets - Type 20)
		if ($acc->data["dq_type"] == 20 && $acc->data["dq_current"] < $acc->data["dq_outof"]) {
			$stmt = $db->prepare("UPDATE players SET dq_current = dq_current + 1 WHERE ID = :pid");
			$stmt->execute([':pid' => $acc->data['ID']]);
			$acc->data['dq_current']++;
		}
		// Daily Quest logic (Feed Pets - Type 20)
		if ($acc->data["dq_type"] == 20 && $acc->data["dq_current"] < $acc->data["dq_outof"]) {
			$db->prepare("UPDATE players SET dq_current = dq_current + 1 WHERE ID = :id")->execute([":id" => $acc->data['ID']]);
			$acc->data['dq_current']++;
		}
		$pD2 = new Pets();
		$ret[] = "petsHatchIndex:" . $args[0];
		$ret[] = "ownpets.petsSave:" . $pD2->getPetsSave();
		$ret[] = "ownplayersave.playerSave:" . $acc->getPlayerSave();
		$ret[] = "Success:";
		break;
	case "petsdungeonfight":
		// Dungeon fight of pets by Greg
		$acc = new Account(null, null, false, false); // New acc
		$place = $args[1]; // Place
		$mypet = $args[3]; // Fighting pet
		if ($acc->data['dungeon_time'] > $GLOBALS["CURRTIME"]) { //if time not up
			if ($acc->data['mush'] <= 0)
				exit("&Error:need more coins");
			$acc->data['mush']--;
			$acc->data['dungeon_time'] = 0;
			$stmt = $db->prepare("UPDATE players SET mush = mush - 1, dungeon_time = 0 WHERE ID = :pid");
			$stmt->execute([':pid' => $acc->data['ID']]);
		} else {
			$acc->data['dungeon_time'] = $GLOBALS["CURRTIME"] + 3600;
			$stmt = $db->prepare("UPDATE players SET dungeon_time = :dt WHERE ID = :pid");
			$stmt->execute([':dt' => $acc->data['dungeon_time'], ':pid' => $acc->data['ID']]);
		}
		$freeSlot = $acc->getFreeBackpackSlot();
		if ($freeSlot === false) {
			exit("&Error:need a free slot");
		}
		$pD = new Pets($acc->data["pets"], $acc->data["petsFed"], $acc->data["petsDung"], $acc->data["petsPvP"], $acc->data["petsBest2"], null, $acc->data["blacksmith"], $acc->data["pethonor"]);
		$enemyLvl = 1 + ($pD->dungData[$place - 1] * 2);
		$enemyId = ($place - 1) * 20 + $pD->dungData[$place - 1] + 1;
		$me = $pD->getPetStats($mypet);
		if ($me[0] == 0)
			exit("&Error:");
		$enemy = $pD->getPetStats($enemyId, $enemyLvl);
		$meM = $pD->petToMonster($me);
		$meM->convertToMyPet();
		$enemyM = $pD->petToMonster($enemy);
		/* ⚠️⚠️ BASLIK `simulate()`DEN **ONCE** URETILMEK ZORUNDA.
		   `getFightHeader()` monsterin O ANKI canini yaziyor; `simulate()` ise
		   $meM/$enemyM nesnelerini YERINDE degistiriyor. Dovus bittikten sonra
		   ikinci kez cagrilirsa baslik "480/-233" gibi BITIS canlarini tasir ve
		   istemci dovusu bozuk cizer.
		   Bu satirlar bir DEGISKENE alindi ki gecmise AYNI dize yazilabilsin —
		   yeniden uretmek tam bu hataya yol acti (kullanici bildirdi 2026-08-16:
		   "senin testinde gelenlerde buglu gozukuyor, savas bile duzgun gozukmuyor"). */
		$__petDungHeader = "fightheader.fighters:13/0/0/49/2/" . $meM->getFightHeader() . $enemyM->getFightHeader();
		$ret[] = $__petDungHeader;
		$simulation = new Simulation($meM, $enemyM);
		$simulation->simulate();
		$__petDungFight  = "fight.r:" . $simulation->fightLog;
		$__petDungWinner = "winnerid:" . $simulation->winnerID;
		$ret[] = $__petDungFight;
		$ret[] = $__petDungWinner;
		$rewardLog = [];
		for ($i = 0; $i < 21; $i++)
			$rewardLog[] = 0;
		$win = $simulation->winnerID == 100000;
		// rewarding
		if ($win) {
			// win true
			$rewardLog[0] = 1;
			switch ($place) {
				case 1:
					$stmt = $db->prepare("UPDATE players SET food_black = food_black + 1 WHERE ID = :pid");
					$stmt->execute([':pid' => $playerID]);
					break;
				case 2:
					$stmt = $db->prepare("UPDATE players SET food_orange = food_orange + 1 WHERE ID = :pid");
					$stmt->execute([':pid' => $playerID]);
					break;
				case 3:
					$stmt = $db->prepare("UPDATE players SET food_green = food_green + 1 WHERE ID = :pid");
					$stmt->execute([':pid' => $playerID]);
					break;
				case 4:
					$stmt = $db->prepare("UPDATE players SET food_red = food_red + 1 WHERE ID = :pid");
					$stmt->execute([':pid' => $playerID]);
					break;
				case 5:
					$stmt = $db->prepare("UPDATE players SET food_blue = food_blue + 1 WHERE ID = :pid");
					$stmt->execute([':pid' => $playerID]);
					break;
			}
			// Give item
			$it['type'] = 16;
			$it['item_id'] = 30 + $place;
			$it['dmg_max'] = 0;
			$it['dmg_min'] = 0;
			$it['a1'] = 0;
			$it['a2'] = 0;
			$it['a3'] = 0;
			$it['a4'] = 0;
			$it['a5'] = 0;
			$it['a6'] = 0;
			$it['value_silver'] = 1;
			$it['value_mush'] = 0;
			$rewardLog[9] = $it['type'];
			$rewardLog[10] = $it['item_id'];
			//$GLOBALS['acc']->insertItem($it, $GLOBALS['freeSlot']);
			// Daily Quest logic (pet dungeon win)
			$stmt = $db->prepare("SELECT ID, dq_type, dq_current, dq_outof FROM players WHERE ID = :pid OR ssid = :ssid");
			$stmt->execute([':pid' => $playerID, ':ssid' => $ssid]);
			$q = $stmt->fetch(PDO::FETCH_ASSOC);
			if ($q["dq_type"] == 3 && $q["dq_current"] < $q["dq_outof"]) {
				$stmt = $db->prepare("UPDATE players SET dq_current = dq_current + 1 WHERE ID = :id");
				$stmt->execute([':id' => $q['ID']]);
				$acc->data["dq_current"]++;
			}
			$pD->dungData[$place - 1]++;
			$stmt = $db->prepare("UPDATE players SET petsDung = :pd WHERE ssid = :ssid");
			$stmt->execute([':pd' => implode("/", $pD->dungData), ':ssid' => $ssid]);
		}
		$pD = new Pets();
		$__petDungReward = join("/", $rewardLog) . "/";

		/* ─── DOVUS GECMISINE YAZ — istemci tipi 13 (PetsDungeon) ──────────────
		   ⚠️ Bu handler ZINDAN dovusudur ve paketleri TEKIL isimli
		      (`fightheader` / `fight.r` / `winnerid` — numarasiz), arenadakinin
		      (`fightheaderN` …) aksine. Saklanan log, ekrani cizen paketlerin TA
		      KENDISI; gecmisten acilinca yeniden uretilmeden geri verilir.
		   ⚠️ Ilk surumde YALNIZ arena baglanmisti ve gecmis bos kaldi: oynanan
		      sey zindandi (istek kaydiyla olculdu). Ikisi de bagli artik.
		   ⚠️ Odul dizesi canli yanitla AYNI olmali — ikisi de `$__petDungReward`. */
		if (function_exists('sf_pet_store_fightlog')) {
			sf_pet_store_fightlog($db, [
				'player'    => (int) $playerID,
				/* ⚠️ DUSMAN ALANI **SAYI** OLMAK ZORUNDA — ad degil.
				   Istemci `MailLocaHelper_GetOpponentText` icinde bu alani
				   `Int32.TryParse` ile SAYIYA cevirip `QuestLocaHelper_MonsterTextID`
				   ile `monster_name_<id>` anahtarini ariyor (wasm'dan okundu).
				   Bos dize 0'a parse olup ekranda **`[monster_name_000]`** cikiyordu
				   (kullanici bildirdi 2026-08-16).
                                   Pet'in monster ID'si `799 + petTipi` — `Pets::petToMonster()` de
				   ayni ifadeyi kullaniyor ve dil paketinde karsiligi var:
				   `monster_name_800` = Slurp · `monster_name_806` = Shrimpfly.
				   ⚠️ `$enemyId` (zindan ilerleme sayaci 1..20) DEGIL; `$enemy[4]` (pet tipi). */
				'enemy'     => 799 + (int) $enemy[4],
				'enemyname' => '',            // zindanda ad istemcide `monster_name_<id>`den gelir
				'ftype'     => 13,            // PetsDungeon
				'won'       => !empty($win) ? 1 : 0,
				/* ⚠️ Paketler YENIDEN URETILMIYOR — canliya giden dizelerin TA
				   KENDISI saklaniyor. Yeniden uretmek baslikta bitis canlarini
				   yaziyordu (bkz. yukaridaki uyari). */
				'log'       => implode("&", [$__petDungHeader, $__petDungFight, $__petDungWinner]),
				'reward'    => $__petDungReward,
				'time'      => (int) $GLOBALS["CURRTIME"],
			]);
		}

		$ret[] = "fightresult.battlereward:" . $__petDungReward;
		$ret[] = "Success:";
		$ret[] = "ownplayersave.playerSave:" . $acc->getPlayerSave();
		$ret[] = "ownpets.petsSave:" . $pD->getPetsSave();
		/* ⚠️ LISTEYI TAZELE — yoksa yeni dovus ancak YENIDEN GIRISTE goruluyor
		   (kullanici bildirdi 2026-08-16: "logun gozukmesi icin hesaptan cikip
		   tekrar girmem gerekiyor"). Kale/arena handler'lari bunu zaten yapiyor;
		   pet handler'larinda eksikti. */
		$ret[] = "combatloglist.s:" . $acc->getCombatLog();
		$ret[] = "timestamp:" . $GLOBALS["CURRTIME"];
		break;
	case "petspvpfight":
		$now = Misc::getNow();
		$acc = new Account(null, null, false, false); // New acc
		$freeSlot = $acc->getFreeBackpackSlot();
		if ($freeSlot === false) {
			exit("&Error:need a free slot");
		}
		$pclass = intval($args[2]) - 1; // Attack enemy with which pet class
		if ($pclass < 0 || $pclass > 4)
			exit();
		$myPets = [];
		$enemyPets = [];
		// My Pet class
		$pD = new Pets($acc->data["pets"], $acc->data["petsFed"], $acc->data["petsDung"], $acc->data["petsPvP"], $acc->data["petsBest2"], null, $acc->data["blacksmith"], $acc->data["pethonor"]);
		if ($pD->pvpData[1][$pclass] == $now)
			exit();
		for ($i = ($pclass * 20); $i < ($pclass * 20 + 20); $i++) {
			$stats = $pD->getPetStats($i + 1);
			if ($stats[0] == 0)
				continue;
			$temp = $pD->petToMonster($stats);
			$temp->convertToMyPet();
			$myPets[] = $temp;
		}
		usort($myPets, function ($a, $b) {
			return $a->lvl - $b->lvl;
		});
		// Enemy Pet class
		$epD = new Pets(null, null, null, null, $pD->pvpData[0][3], $pD->pvpData[0][0]);
		for ($i = (($pD->pvpData[0][1] - 1) * 20); $i < (($pD->pvpData[0][1] - 1) * 20 + 20); $i++) {
			$stats = $epD->getPetStats($i + 1);
			if ($stats[0] == 0)
				continue;
			$enemyPets[] = $epD->petToMonster($stats);
		}
		usort($enemyPets, function ($a, $b) {
			return $a->lvl - $b->lvl;
		});
		//simulate fight
		$simulation = new GroupSimulation($myPets, $enemyPets);
		$simulation->simulate();
		//output logs
		for ($i = 0; $i < count($simulation->simulations); $i++) {
			$fightn = $i + 1;
			$fightLog[] = "fightheader" . $fightn . ".fighters:14/0/0/0/1/" . $simulation->fightHeaders[$i];
			$fightLog[] = "fight" . $fightn . ".r:" . $simulation->simulations[$i]->fightLog;
			$fightLog[] = "winnerid" . $fightn . ".s:" . $simulation->simulations[$i]->winnerID;
		}
		$fightLog[] = 'fightadditionalplayers.r:' . $simulation->getAdditionals();
		$stmt = $db->prepare("SELECT name, pethonor FROM players WHERE ID = :pid");
		$stmt->execute([':pid' => $pD->pvpData[0][0]]);
		$enemyFetch = $stmt->fetch(PDO::FETCH_ASSOC);
		$enemyName = $enemyFetch["name"];
		$enemyHonor = $enemyFetch["pethonor"];
		$fightLog[] = 'fightgroups.r:100000,100001,' . $acc->data["name"] . ',' . $enemyName;
		$battleReward = [0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0];
		// Calculate honor
		if ($enemyHonor > $acc->data['pethonor'])
			$honor = min(200, 100 + round(($enemyHonor - $acc->data['pethonor']) / 20));
		else
			$honor = max(0, 100 + round(($enemyHonor - $acc->data['pethonor']) / 20));
		if ($simulation->win) {
			$battleReward[0] = 1;
			switch ($args[2]) {
				case 1:
					$stmt = $db->prepare("UPDATE players SET food_black = food_black + 1 WHERE ID = :pid");
					$stmt->execute([':pid' => $playerID]);
					break;
				case 2:
					$stmt = $db->prepare("UPDATE players SET food_orange = food_orange + 1 WHERE ID = :pid");
					$stmt->execute([':pid' => $playerID]);
					break;
				case 3:
					$stmt = $db->prepare("UPDATE players SET food_green = food_green + 1 WHERE ID = :pid");
					$stmt->execute([':pid' => $playerID]);
					break;
				case 4:
					$stmt = $db->prepare("UPDATE players SET food_red = food_red + 1 WHERE ID = :pid");
					$stmt->execute([':pid' => $playerID]);
					break;
				case 5:
					$stmt = $db->prepare("UPDATE players SET food_blue = food_blue + 1 WHERE ID = :pid");
					$stmt->execute([':pid' => $playerID]);
					break;
			}
			// Give item
			$it['type'] = 16;
			$it['item_id'] = 30 + $args[2];
			$it['dmg_max'] = 0;
			$it['dmg_min'] = 0;
			$it['a1'] = 0;
			$it['a2'] = 0;
			$it['a3'] = 0;
			$it['a4'] = 0;
			$it['a5'] = 0;
			$it['a6'] = 0;
			$it['value_silver'] = 1;
			$it['value_mush'] = 0;
			$battleReward[9] = $it['type'];
			$battleReward[10] = $it['item_id'];
			//$acc->insertItem($it, $GLOBALS['freeSlot']);
			$battleReward[5] = $honor;
			$acc->data["pethonor"] += $honor;
			$enemyQueryPart = "pethonor = GREATEST(0, pethonor - :h)";
			// Daily Quest logic (pet dungeon win - Type 18)
			if ($acc->data["dq_type"] == 18 && $acc->data["dq_current"] < $acc->data["dq_outof"]) {
				$stmt = $db->prepare("UPDATE players SET dq_current = dq_current + 1 WHERE ID = :pid");
				$stmt->execute([':pid' => $acc->data['ID']]);
				$acc->data["dq_current"]++;
			}
		} else {
			$honor = 200 - $honor;
			$battleReward[5] = -1 * $honor;
			$acc->data["pethonor"] -= $honor;
			$enemyQueryPart = "pethonor = pethonor + :h";
		}
		$pD->honor = $acc->data["pethonor"];
		$stmt = $db->prepare("UPDATE players SET $enemyQueryPart WHERE ID = :pid");
		$stmt->execute([':h' => $honor, ':pid' => $pD->pvpData[0][0]]);
		$pD->pvpData[1][$pclass] = $now;
		$petsPvP = json_encode($pD->pvpData);
		// Daily Quest logic (pet pvp win)
		$q_extra = "";
		if ($simulation->win) {
			$stmt = $db->prepare("SELECT dq_type, dq_current, dq_outof FROM players WHERE ID = :pid");
			$stmt->execute([':pid' => $playerID]);
			$q = $stmt->fetch(PDO::FETCH_ASSOC);
			if ($q["dq_type"] == 3 && $q["dq_current"] < $q["dq_outof"]) {
				$q_extra = ", dq_current = dq_current + 1";
				$acc->data["dq_current"]++;
			}
		}
		$qry = $db->prepare("UPDATE players SET petsPvp = :pvp, pethonor = :honor $q_extra WHERE ID = :pid");
		$qry->execute([
			':pvp' => $petsPvP,
			':honor' => $acc->data["pethonor"],
			':pid' => $playerID
		]);
		/* ─── DOVUS GECMISINE YAZ — istemci tipi 14 (PetsAttack) ───────────────
		   Kullanici bildirimi 2026-08-15: *"Pet savaslarinin battleloga islenmesi."*
		   Dovus paketleri zaten uretiliyordu ama HICBIR YERE saklanmiyordu; bu
		   yuzden pet arenasi gecmiste hic gorunmuyordu.

		   ⚠️ `newPvPEnemy()`den ONCE olmak ZORUNDA: o cagri `pvpData`yi yeni
		      rakiple EZIYOR, sonrasinda dusman ID'si okunamaz.
		   ⚠️ Saklanan `log`, ekrani cizen paketlerin TA KENDISI — gecmisten
		      acilinca yeniden uretilmeden geri verilir (kale/Hellevator deseni).
		   ⚠️ Yardimci istisnalari yutuyor: kayit basarisiz olsa bile dovus ve
		      oduller etkilenmez (oduller bu noktada zaten islendi). */
		if (function_exists('sf_pet_store_fightlog')) {
			sf_pet_store_fightlog($db, [
				'player'    => (int) $playerID,
				'enemy'     => (int) $pD->pvpData[0][0],
				'enemyname' => (string) $enemyName,
				'ftype'     => 14,            // PetsAttack (arena)
				'won'       => $simulation->win ? 1 : 0,
				'log'       => implode("&", $fightLog),
				'reward'    => join('/', $battleReward),
				'time'      => (int) $GLOBALS["CURRTIME"],
			]);
		}

		$pD->newPvPEnemy(); // Get a new enemy
		$pD = new Pets();
		$ret[] = "Success:";
		$ret[] = implode("&", $fightLog);
		$ret[] = 'fightresult.battlereward:' . join('/', $battleReward);
		$ret[] = "ownplayersave.playerSave:" . $acc->getPlayerSave();
		$ret[] = "timestamp:" . $GLOBALS["CURRTIME"];
		$ret[] = "ownpets.petsSave:" . $pD->getPetsSave();
		$ret[] = "petsdefensetype:" . $pD->pvpData[0][1];
		// ⚠️ Zindandaki ayni gerekce: liste tazelenmezse dovus yeniden girise kadar gorunmez.
		$ret[] = "combatloglist.s:" . $acc->getCombatLog();
		break;
	case 'playerfriendset':
		// Set player friend status by Greg - v2
		// Args: 0 = ID, 1 = Status
		$id = intval($args[0]);
		$status = intval($args[1]);
		$acc = new Account(null, null, false, false); // New acc
		if ($id == $acc->data["ID"])
			exit(); // WTF LEL
		$acc->setFriendStatus($id, $status);
		$ret[] = "ownplayersave.playerSave:" . $acc->getPlayerSave();
		$ret[] = "friendlist.r:" . $acc->friendList();
		$ret[] = "Success:";
		break;
	case 'petsgethalloffame':
		if (strlen((string) ($args[1] ?? '')) > 2) {
			$args[1] = Account::formatUser($args[1]);
			$qry = $db->prepare('SELECT ID, pethonor FROM players WHERE name = :name');
			$qry->bindParam(':name', $args[1]);
			$qry->execute();
			if ($qry->rowCount() == 0)
				exit('&Error:player not found');
			$p = $qry->fetch(PDO::FETCH_ASSOC);
			$stmtValue = $db->prepare('SELECT Count(*) as `rank` FROM players WHERE pethonor > :h OR (pethonor = :h2 AND ID > :pid)');
			$stmtValue->execute([':h' => $p['pethonor'], ':h2' => $p['pethonor'], ':pid' => $p['ID']]);
			$args[0] = $stmtValue->fetch(PDO::FETCH_ASSOC)['rank'];
		}
		$args[0] = (int) ($args[0] ?? 0) - ((int) ($args[2] ?? 0) + 1);
		if ($args[0] < 0)
			$args[0] = 0;
		$qry = $db->prepare("SELECT players.name, guilds.name AS gname, players.petsDung, players.pethonor FROM players FORCE INDEX(pethonor) LEFT JOIN guilds ON players.guild = guilds.ID 
			WHERE players.pethonor >= 0 ORDER BY players.pethonor DESC, players.ID DESC LIMIT {$args[0]}, 30");
		$qry->execute();
		$players = $qry->fetchAll(PDO::FETCH_ASSOC);
		$list = [];
		for ($i = 0; $i < count($players); $i++) {
			//$players[$i]["petsDung"] = explode("/", $players[$i]["petsDung"])[5] ?? 0;
			if ($players[$i]["petsDung"] != null) {
				$petsDung = explode("/", $players[$i]["petsDung"])[5];
			} else {
				$petsDung = 0;
			}
			$players[$i]["petsDung"] = $petsDung;
			$rank = $args[0] + $i + 1;
			$list[] = $rank . ',' . join(',', $players[$i]) . ",0";
		}
		//rank, name, gname, lvl, honor
		$ret[] = "RanklistPets.r:" . join(';', $list);
		$ret[] = "Success:";
		break;
	case 'fortressgethalloffame':
		// Another useless..........
		/*
		$sql = "SELECT * FROM players WHERE ssid = '$ssid'";
		$qry = $db->query($sql);
		$name = $qry->fetch(PDO::FETCH_ASSOC)["name"];
		*/
		if (strlen((string) ($args[1] ?? '')) > 2) {
			$args[1] = Account::formatUser($args[1]);
			$owner = Account::getAccountID($args[1]);
			$qry = $db->prepare('SELECT fortressID, forthonor FROM fortress WHERE owner = :owner');
			$qry->bindParam(':owner', $owner);
			$qry->execute();
			if ($qry->rowCount() == 0)
				exit('&Error:player not found');
			$p = $qry->fetch(PDO::FETCH_ASSOC);
			$stmtValue = $db->prepare('SELECT Count(*) as `rank` FROM fortress WHERE forthonor > :h OR (forthonor = :h2 AND fortressID > :fid)');
			$stmtValue->execute([':h' => $p['forthonor'], ':h2' => $p['forthonor'], ':fid' => $p['fortressID']]);
			$args[0] = $stmtValue->fetch(PDO::FETCH_ASSOC)['rank'];
		}
		$args[0] = (int) ($args[0] ?? 0) - ((int) ($args[2] ?? 0) + 1);
		if ($args[0] < 0)
			$args[0] = 0;
		$upgraded = "fortress.b0 * 10 + fortress.b1 + fortress.b2 + fortress.b3 + fortress.b4 + fortress.b5 + fortress.b6
			+ fortress.b7 + fortress.b8 + fortress.b9 + fortress.b10 + fortress.b11";
		$qry = $db->prepare("SELECT players.name, guilds.name AS gname, {$upgraded} AS upgraded, fortress.forthonor AS forthonor FROM players FORCE INDEX(forthonor) LEFT JOIN guilds ON players.guild = guilds.ID 
			LEFT JOIN fortress ON players.ID = fortress.owner WHERE fortress.forthonor >= 0 ORDER BY fortress.forthonor DESC, players.ID DESC LIMIT :offset, 30");
		$qry->bindValue(':offset', (int) $args[0], PDO::PARAM_INT);
		$qry->execute();
		$players = $qry->fetchAll(PDO::FETCH_ASSOC);
		$list = [];
		for ($i = 0; $i < count($players); $i++) {
			if ($players[$i]["upgraded"] > 0) {
				$rank = $args[0] + $i + 1;
				$list[] = $rank . ',' . join(',', $players[$i]) . ",0";
			}
		}
		//rank, name, gname, upgraded, honor
		$ret[] = "Ranklistfortress.r:" . join(';', $list);
		$ret[] = "Success:";
		//$ret[] = "Ranklistfortress.r:1591,kreszko1,,218,1417,0;1592,gergc33,Fairy Tail,250,1417,0;1593,Rara,FÃ¡raÃ³k CÃ©he,238,1417,0;1594,Disturbed,,249,1416,0;1595,Drub,,248,1415,0;1596,Vasznpszvotsz,,228,1413,0;1597,Essneki,,266,1413,0;1598,stark2015,EmErGiNgS,226,1413,0;1599,Lazuman,,244,1413,0;1600,Piskota,,226,1413,0;1601,HarcicickÃ¡ny,,254,1412,0;1602,DeepDildoHentaiMonster,Magyar BetyÃ¡r Sereg,209,1412,0;1603,oldtibi,KitaszÃ­tottak,290,1412,0;1604,EthanW,rablok cÃ©h,257,1412,0;1605,AkcioooK,,258,1412,0;1606," . $name . ",NOT WORKING,285,1412,0;1607,adrianbuzi,SCBP,210,1411,0;1608,ladymoon,Shadow Sword,249,1411,0;1609,benedek11,,240,1411,0;1610,Szaura,,249,1410,0;1611,kompusz123,,231,1410,0;1612,TÃ³bi,We are the best,267,1410,0;1613,laczkovics123,,249,1410,0;1614,Sir Andreas,,258,1410,0;1615,Mazs,Kekuravtyemuj,211,1409,0;1616,A20,awful,227,1409,0;1617,Khyra,,238,1409,0;1618,Lanselot,,239,1408,0;1619,Bridget01,Angyalok Ã‰s Ã–rdÃ¶gÃ¶k,253,1407,0;1620,IKIHUN,,229,1407,0;1621,varÃ¡zslatos mÃ¡rkÃ³cska,EmErGiNgS,223,1407,0;&Success:";
		break;
	case 'underworldgethalloffame':
		$listText = sf_build_underworld_halloffame_list($db, sf_resolve_underworld_halloffame_offset($db, $args));
		sf_append_underworld_halloffame_packets($ret, $listText);
		$ret[] = "Success:";
		break;
	case "playersetnogroupinvite":
		// No group invite by Greg
		$val = $args[0] == 1 ? 1 : 0;
		$stmt = $db->prepare("UPDATE players SET noinv = :val WHERE ID = :pid");
		$stmt->execute([':val' => $val, ':pid' => $playerID]);
		$acc = new Account(null, null, false, false); // New acc
		$ret[] = "Success:";
		$ret[] = "ownplayersave.playerSave:" . $acc->getPlayerSave();
		break;
	case 'playerwitchspenditem':
		$acc = new Account($playerData, null, false, false);
		if ($acc->data['lvl'] < 66)
			exit('&Error:too low level');
		(int) $args[0];
		(int) $args[1];
		$args[2] = 11;
		$args[3] = 0;
		$acc->moveItem($args);
		$ret[] = "ownplayersave.playerSave:" . $acc->getPlayerSave();
		break;
	case 'groupmessagesendaround':
		// Guild mail by Greg
		$subject = $args[0];
		$body = $args[1];
		$time = $GLOBALS["CURRTIME"];
		$stmt_list = $db->prepare("SELECT ID FROM players WHERE guild = :gid");
		$stmt_list->execute([':gid' => $playerGuild]);
		$stmt_ins = $db->prepare("INSERT INTO messages(sender, reciver, time, topic, message) VALUES(:sender, :reciver, :time, :topic, :message)");
		foreach ($stmt_list->fetchAll() as $row) {
			$reciver = $row['ID'];
			$stmt_ins->execute([
				':sender' => $playerID,
				':reciver' => $reciver,
				':time' => $time,
				':topic' => $subject,
				':message' => $body
			]);
		}
		exit("Success:");
		break;
	default:
		$actLower = strtolower($act);
		// ── LEGENDARY DUNGEON (DoT) ───────────────────────────────────────────────
		// Act'ler `IADungeon*` önekli (sf/dot.php). Hellevator bloğundan ÖNCE ele
		// alınır ki oraya sızmasın. Bkz. DOT_PROTOCOL.md §2.
		if (isDotAction($actLower) && isset($GLOBALS['playerID'])) {
			$now = (int) $GLOBALS["CURRTIME"];
			$dotAcc = new Account(null, null, false, false);
			if ($actLower === 'iadungeonstart') {
				dotHandleStart($db, $dotAcc, $args, $now, $ret);
			} elseif ($actLower === 'iadungeoninteract') {
				dotHandleInteract($db, $dotAcc, $args, $now, $ret);
			} elseif ($actLower === 'iadungeongetlife') {
				// Mantarla diriltme (D-184). Karşılıksız bırakılınca client düğmeyi
				// "başarılı" sayıp CONTINUE'yu açıyor, ama can artmadığı için oyuncu
				// aynı ekrana geri düşüyordu — bildirilen kısır döngü buydu.
				dotHandleGetLife($db, $dotAcc, $args, $now, $ret);
			} elseif ($actLower === 'iadungeonmerchantbuy') {
				dotHandleMerchantBuy($db, $dotAcc, $args, $now, $ret);
			} elseif ($actLower === 'iadungeondebuffmerchantbuy') {
				dotHandleDebuffMerchantBuy($db, $dotAcc, $args, $now, $ret);
			} elseif ($actLower === 'iadungeonselectgemoffate' || $actLower === 'iadungeonselectsoulstone') {
				// Current client uses SelectGemOfFate; older builds called the same
				// one-argument request SelectSoulStone. Both send the raw gem Type ID.
				dotHandleSelectGem($db, $dotAcc, $args, $now, $ret);
			} elseif ($actLower === 'iadungeonend') {
				dotHandleEnd($db, $dotAcc, $args, $now, $ret);
			} else {
				// Diğer DoT act'leri (interact/end/getlife/merchant/soulstone) Faz 3'te.
				// Şimdilik güncel durumu döndür ki client kilitlenmesin.
				appendDotRunPackets($db, $ret, (int) $GLOBALS['playerID'], $now);
			}
			break;
		}
		if ($actLower !== 'grouptournamentbattle' && isHellevatorAction($actLower) && isset($GLOBALS['playerID'])) {
			$now = (int) $GLOBALS["CURRTIME"];
			$eventClosed = processHellevatorEventClosure($db, $now);
			$hellevatorChanged = false;
			$acc = new Account(null, null, false, false);
			$msg = date('Y-m-d H:i:s') . " - HELL_DEBUG: Client act: $actLower, playerID: " . $GLOBALS['playerID'] . ", silver in DB: " . ($acc->data['silver'] ?? 'N/A') . "\n";
			/* debug_hell.log yazimi kaldirildi (SECURITY P1) */
			if (isHellevatorFinalRewardClaimAction($actLower)) {
				if (!$eventClosed) { /* Event AÇIK → Hell Token Campaign SANDIK claim'i (Gold/Fortress/Blacksmith) */ $acc->data = applyHellevatorChestClaim($db, $acc->data, $now, $ret); $hellevatorChanged = true; } else
				if (tryClaimHellevatorFinalReward($db, $acc->data, $now)) {
					$ret[] = "chest.r:Success:";
					// Force a fresh load of account data to include new rewards/achievements
					$acc = new Account(null, null, true, true);
					$hellevatorChanged = true;
				}
			}
			if (!$eventClosed && isHellevatorShopPurchaseAction($actLower)) {
				$acc->data = applyHellevatorShopPurchase($db, $acc->data, $args, $now, $ret);
				$hellevatorChanged = true;
			}
			if (!$eventClosed && isHellevatorMerchantRerollAction($actLower)) {
				$acc->data = applyHellevatorMerchantReroll($db, $acc->data, $now);
				$hellevatorChanged = true;
			}
			appendHellevatorStatePackets($db, $ret, $acc->data, $now);
			appendDotStatePackets($db, $ret, $acc->data, $now);
			appendHellevatorRankingPackets($db, $ret, $acc->data, $args);
			// Live update: after claim/purchase, send a fresh playerSave so client updates rewards immediately.
			if ($hellevatorChanged && ($acc instanceof Account)) {
				// Force a fresh load so items/currencies match DB after state-changing actions.
				$acc = new Account(null, null, true, true);
				$ret[] = "ownplayersave.playerSave:" . $acc->getPlayerSave();
				$fcSize = (int) $acc->getFortressBackpackSize();
				if ($fcSize > 0) {
					$ret[] = "fortresschest.item(" . $fcSize . "):" . $acc->getFortressBackpackSave();
				}
			}
			$ret[] = "Success:";
		} else if ($sandbox) {
			var_dump($act);
			var_dump($args);
			$ret[] = "";
			$ret[] = "Error: not implemented";
		} else
			$ret[] = "Success:";
		break;
	case 'underworldbuildstart': // Underworld building by Jack
		$acc = new Account(null, null, true, false); // New acc
		$uw = new Underworld($acc->data["ID"]);
		$b = $uw->getBuilding($args[0]);
		$silvercost = $uw->getBuildingPrice($args[0], $uw->data[$b] + 1);
		if ($acc->data['silver'] >= $silvercost[0]) {
			$acc->data['silver'] -= $silvercost[0];
			$stmt = $db->prepare("UPDATE players SET silver = :silver WHERE ID = :pid");
			$stmt->execute([':silver' => $acc->data['silver'], ':pid' => $acc->data['ID']]);
		} else {
			exit('&Error:need more gold');
		}
		$uw->startBuilding($args[0]);
		$ret[] = "timestamp:" . $GLOBALS["CURRTIME"];
		$ret[] = "Success:";
		$ret[] = "ownplayersave.playerSave:" . $acc->getPlayerSave();
		if ($acc->hasTower()) {
			$ret[] = "owntower.towerSave:" . $acc->getTowerSave();
		}
		$ret[] = "underworldprice.underworldPrice(10):" . $uw->getUpgradePrice();
		$ret[] = "underworldupgradeprice.underworldupgradePrice(3):" . $uw->getUnitUpgradePrice();
		$ret[] = "underworldmaxsouls:" . $uw->getMaxSouls();
		break;
	case 'underworldbuildfinished':
		// Update v2
		$acc = new Account(null, null, true, false); // New acc
		$uw = new Underworld($acc->data["ID"]);
		$id = $uw->data['build_id'];
		$b = $uw->getBuilding($id);
		$qry = [];
		//By Jack
		//Stop when not building anything, fixes a click "hack"
		if ($uw->data["build_id"] == null || $uw->data["build_id"] == 0)
			exit();
		// Soul Extractor, Gold Mine
		// Fix - after building done, current soul/gold 0
		if ($id == 3 || $id == 4) {
			$g = $id - 2;
			$uw->data['gather' . $g] = $GLOBALS["CURRTIME"];
			$stmt = $db->prepare("UPDATE underworld SET gather{$g} = :time WHERE owner = :pid");
			$stmt->execute([':time' => $GLOBALS["CURRTIME"], ':pid' => $acc->data['ID']]);
			if ($id == 3)
				$uw->newHourlyGold($acc->data["lvl"]);
		}
		$mushcost = 0;
		if ($uw->data['build_end'] > $GLOBALS["CURRTIME"])
			$mushcost = ceil(($uw->data['build_end'] - $GLOBALS["CURRTIME"]) / 600);
		if ($mushcost > $acc->data['mush'])
			exit("&Error:need more coins");
		if ($mushcost > 0) {
			$acc->data['mush'] -= $mushcost;
			$stmt = $db->prepare("UPDATE players SET mush = mush - :cost WHERE ID = :pid");
			$stmt->execute([':cost' => $mushcost, ':pid' => $acc->data['ID']]);
		}
		$uw->finishBuilding($args[0]);
		// Daily Quest logic (upgrade underworld building)
		if ($acc->data["dq_type"] == 10 && $acc->data["dq_current"] < $acc->data["dq_outof"]) {
			$stmt = $db->prepare("UPDATE players SET dq_current = dq_current + 1 WHERE ID = :pid");
			$stmt->execute([':pid' => $acc->data['ID']]);
			$acc->data['dq_current']++;
		}
		// Honor system as fortress
		$uw->data['uwhonor'] += 10;
		$stmt = $db->prepare("UPDATE underworld SET uwhonor = :honor WHERE owner = :pid");
		$stmt->execute([':honor' => $uw->data['uwhonor'], ':pid' => $acc->data['ID']]);
		$uw = new Underworld($acc->data["ID"]);
		$ret[] = "timestamp:" . $GLOBALS["CURRTIME"];
		$ret[] = "Success:";
		$ret[] = "ownplayersave.playerSave:" . $acc->getPlayerSave();
		if ($acc->hasTower()) {
			$ret[] = "owntower.towerSave:" . $acc->getTowerSave();
		}
		$ret[] = "underworldprice.underworldPrice(10):" . $uw->getUpgradePrice();
		$ret[] = "underworldupgradeprice.underworldupgradePrice(3):" . $uw->getUnitUpgradePrice();
		$ret[] = "underworldmaxsouls:" . $uw->getMaxSouls();
		break;
	case 'underworldgather': // By Jack
		//1 - Gold ($ret[17])
		//2 - Soul Extractor ($ret[12])
		//3 - Time ($ret[26])
		$args[0] = (int) ($args[0] ?? 0);
		if ($args[0] < 1 || $args[0] > 3) exit('&Error:invalid building'); // ★ 2026-12 guard (gather0 column crash)
		$acc = new Account(null, null, true, false); // New acc
		$uw = new Underworld($acc->data["ID"]);
		$qry = [];
		$gain = 0;
		$shouldUpdateGatherTime = true;
		switch ($args[0]) {
			case 1: // Gold  ← GOLD PIT
				// ★ God Mayhem: `goldpit_speed` birikim HIZINI, `goldpit_amount` hem kazancı
				//   HEM TAVANI çarpar. Tavan çarpılmazsa "miktar" upgrade'i sadece tavana
				//   daha hızlı vardırır — yani gizlice "hız" olur ve oyuncu farkı kaybeder.
				$__gpSpeed  = gm_mult($acc->data, 'goldpit_speed');
				$__gpAmount = gm_mult($acc->data, 'goldpit_amount');
				$gain = floor(($GLOBALS["CURRTIME"] - $uw->data["gather1"]) * (($uw->data["claim_gold"] * $__gpSpeed) / 3600) * $__gpAmount);
				$__gpCap = floor(floor($uw->data["claim_gold"]) * 10 * $__gpAmount);
				if ($gain > $__gpCap)
					$gain = $__gpCap;
				// Add
				$acc->data['silver'] += $gain;
				$stmt = $db->prepare("UPDATE players SET silver = :silver WHERE ID = :pid");
				$stmt->execute([':silver' => $acc->data['silver'], ':pid' => $acc->data['ID']]);
				break;
			case 2: // Soul
				//$last_gather = max($uw->data["gather1"], $uw->data["gather2"], $uw->data["gather3"]);
				//$gain = floor(($last_gather - $uw->data["gather2"]) * ($uw->getSoulExtractorResources($uw->data["extractor"])[0] / 3600) * $soulbonus);
				// ★ God Mayhem: `uw_extract_speed` (hız) + `uw_extract_amount` (miktar + tavan).
				//   Gold Pit ile aynı mantık: tavan da çarpılmazsa "miktar" upgrade'i işe yaramaz.
				$__uwSpeed  = gm_mult($acc->data, 'uw_extract_speed');
				$__uwAmount = gm_mult($acc->data, 'uw_extract_amount');
				$gain = floor(($GLOBALS["CURRTIME"] - $uw->data["gather2"]) * (($uw->getSoulExtractorResources($uw->data["extractor"])[0] * $__uwSpeed) / 3600) * $soulbonus * $__uwAmount);
				$__uwCap = floor($uw->getSoulExtractorResources($uw->data["extractor"])[1] * $__uwAmount);
				if ($gain > $__uwCap) {
					$gain = $__uwCap;
				}
				// Add
				$uw->data['soul'] += $gain;
				$stmt = $db->prepare("UPDATE underworld SET soul = :soul WHERE owner = :pid");
				$stmt->execute([':soul' => $uw->data['soul'], ':pid' => $acc->data['ID']]);
				break;
			case 3: // Time
				$shouldUpdateGatherTime = $uw->gatherTimeMachine();
				break;
		}
		// Remove gathered
		if ($shouldUpdateGatherTime) {
			$uw->data["gather" . $args[0]] = $GLOBALS["CURRTIME"];
			$stmt = $db->prepare("UPDATE underworld SET gather" . (int) $args[0] . " = :time WHERE owner = :pid");
			$stmt->execute([':time' => $GLOBALS["CURRTIME"], ':pid' => $acc->data['ID']]);
		}
		$ret[] = "timestamp:" . $GLOBALS["CURRTIME"];
		$ret[] = "Success:";
		$ret[] = "ownplayersave.playerSave:" . $acc->getPlayerSave();
		if ($acc->hasTower()) {
			$ret[] = "owntower.towerSave:" . $acc->getTowerSave($uw);
		}
		break;
	case 'playersetflag': // Flag by Jack
		$val = $args[0] ?? '';
		$qry = $db->prepare('UPDATE players SET flag = :flag WHERE ID = :ID');
		$qry->execute([':flag' => $val, ':ID' => $playerID]);
		$ret[] = "Success:";
		break;
	case 'accountsetlanguage':
		$lang = $args[0] ?? '';
		$qry = $db->prepare('UPDATE players SET language = ? WHERE ID = ?');
		$qry->execute([$lang, $playerData['ID']]);
		$ret[] = 'success:';
		break;
	case 'playertutorialstatus': // Tutorial by Jack		
		$val = (int) ($args[0] ?? 0);
		$qry = $db->prepare('UPDATE players SET tutorial = :tutorial WHERE ID = :ID');
		$qry->execute([':tutorial' => $val, ':ID' => $playerID]);
		$ret[] = "Success:";
		$ret[] = '#ownplayersave:597/' . $val;
		break;
	// ══════════════════════════════════════════════════════════════════════════════
	// ADVENTUROMAT (Time Machine) — mantarla YUKLEME  (N4c · D-85)
	// ══════════════════════════════════════════════════════════════════════════════
	// ★ DOGRU DAVRANIS (client'in KENDI metni, `tutorial_text_time_machine`):
	//   "Adventuromatic stores unconsumed thirst for adventure at midnight.
	//    LOAD IT WITH MUSHROOMS AND IT WILL BUY AND USE UNCONSUMED BEERS."
	//   ⇒ Makineyi gun donumunde KALAN macera susuzlugu doldurur (bu zaten
	//     req.php'deki "New Day Logik" blogunda calisiyor). Mantar ise GUNUN
	//     KALAN BIRA HAKKINI satin alir — yani gunluk kotaya baglidir.
	//
	// ⛔ ESKIDEN: 1 mantar dogrudan `gunlukMax + gunlukMax/4` susuzluk ekliyordu,
	//    HICBIR gunluk sinir yoktu → mantar basina sinirsiz doldurma (x.txt N4c).
	case 'underworldloadtimemachine':
		$acc = new Account(null, null, true, false);

		if ($acc->data['mush'] < 1)
			exit('&Error:need more coins');

		$uw = new Underworld($acc->data['ID']);

		if ($uw->haveIt) {
			if ($uw->data['time'] > 0) {
				// Gunluk bira kotasi — normal birahane satin alimiyla AYNI sinir
				// (`playerbeerbuy`: `beers >= 11` engelliyor).
				$__beerMax = (int) ($GLOBALS['dailyBeerLimit'] ?? 11);
				$__beersUsed = (int) ($acc->data['beers'] ?? 0);
				if ($__beersUsed >= $__beerMax)
					exit('&Error:max beers');

				// Bir bira = birahanedeki ile ayni susuzluk (saniye) → dakikaya cevrilir.
				$__beerThirst = (int) ($GLOBALS['beerThirstSeconds'] ?? 1200);
				$thirst = (int) floor($__beerThirst / 60);

				// Yukseltme seviyesi bonusu (client: "every upgrade level adds a bonus").
				$thirst += (int) floor($uw->getTimeMachineThirst()[0] / 4);

				$acc->data['mush'] -= 1;
				$acc->data['beers'] = $__beersUsed + 1;
				$uw->data['timeamount'] += $thirst;

				if ($uw->data['timeamount'] > $uw->getTimeMachineThirst()[1])
					$uw->data['timeamount'] = $uw->getTimeMachineThirst()[1];

				$db->prepare("UPDATE underworld SET timeamount = :amt WHERE owner = :pid")->execute([':amt' => $uw->data['timeamount'], ':pid' => $uw->data['owner']]);
				$db->prepare("UPDATE players SET mush = :mush, beers = :beers WHERE ID = :pid")
				   ->execute([':mush' => $acc->data['mush'], ':beers' => $acc->data['beers'], ':pid' => $acc->data['ID']]);
			}

			$ret[] = 'ownplayersave.playerSave:' . $acc->getPlayerSave();
			if ($acc->hasTower()) {
				$ret[] = "owntower.towerSave:" . $acc->getTowerSave($uw);
			}
			$ret[] = 'underworldprice.underworldPrice(10):' . $uw->getUpgradePrice();
			$ret[] = 'underworldupgradeprice.underworldupgradePrice(3):' . $uw->getUnitUpgradePrice();
			$ret[] = 'underworldmaxsouls:' . $uw->getMaxSouls();
		}

		$ret[] = 'timestamp:' . $GLOBALS["CURRTIME"];
		$ret[] = 'Success:';
		break;

	case 'itemchancepicture':
		$acc = new Account(null, null, false, false);

		if ($acc->data['lvl'] < 90)
			exit();

		if (!$acc->hasAlbum())
			exit();

		$album = new Album($acc->data['album_data'], $acc->data['album'], $acc->data['ID']);

		$target = intval($args[0]);
		$slot = intval($args[1]);
		$new_item_id = intval($args[2]);

		$itemSlot = Item::getItemSlot($target, $slot);
		$sourceItem = $acc->getItemAtSlot($target, $itemSlot);

		if (!$itemSlot OR !$sourceItem)
			exit();

		$item_id_class = [0, 1000, 2000][$sourceItem->forClass - 1];
		$item_id_check = $new_item_id - $item_id_class;

		if ($item_id_check < 50 OR $item_id_check > 67)
			exit();

		/* ★★ BUYU GUCU KORUNUR (2026-08-09).
		   ESKI HAL: `raw["item_id"] = $new_item_id % 65536;` — item_id'nin TAMAMINI
		   yalniz gorunumle degistiriyordu. Oysa `sf/item.php`:
		       gorunum   = item_id % 65536
		       buyu gucu = floor(item_id / 65536)   → `enchant['power']`
		   Yani gorunum degistiren oyuncu esyasinin BUYUSUNU kaybediyordu
		   (kullanicinin silahi "Sword of Vengeance" buyusu tasiyor).
		   YENI: ust bitler oldugu gibi kalir, yalniz alt 16 bit yazilir. */
		$__oldItemId = (int) $sourceItem->raw["item_id"];
		$sourceItem->raw["item_id"] = ($__oldItemId - ($__oldItemId % 65536)) + ($new_item_id % 65536);

		/* ★★ ASIL HATA BURADAYDI — "change look hicbir sey yapmiyor" (2026-08-09).
		   `Album::getItemIndex()` esyanin **`id`** OZELLIGINI okuyor, `raw['item_id']`
		   dizisini DEGIL. Ustteki satir yalniz `raw`'i degistiriyordu ⇒ album kontrolu
		   hala ESKI gorunume bakiyor, yeni secilene degil.
		   Olculdu (oyuncu 4, silah): yeni gorunum 55 → album indeksi 1669 → **VAR**,
		   eski gorunum 52 → indeks 1666 → yok. Yani kural saglaniyordu ama kontrol
		   yanlis degeri sorgulayip sessizce `exit()` ediyordu — ekranda hicbir sey
		   olmamasinin sebebi tam olarak buydu.
		   ⚠️ Kontrol KALDIRILMADI, DOGRU degere baktiriliyor: oyuncu ancak
		      scrapbook'unda TOPLADIGI bir gorunumu kullanabilir. Kaldirsaydik istemci
		      istedigi gorseli yazdirabilirdi. */
		$sourceItem->id = $new_item_id % 65536;

		if (!$album->hasItem($sourceItem))
			exit();

		$acc->data['mush'] -= 10;

		$db->prepare("UPDATE items SET item_id = :iid WHERE ID = :id AND owner = :pid")->execute([':iid' => $sourceItem->raw['item_id'], ':id' => $sourceItem->raw["ID"], ':pid' => $playerID]);
		$db->prepare("UPDATE players SET mush = mush - 10 WHERE ID = :pid")->execute([':pid' => $playerID]);

		/* Esya ve mantar DEGISTI → taze okuma sart, yoksa ekran eski gorunumu
		   ve eski mantari gosterir (carktaki ve tuccardaki ile ayni sinif hata). */
		$acc = new Account(null, null, true, false);
		$ret[] = 'Success:';
		$ret[] = 'ownplayersave.playerSave:' . $acc->getPlayerSave();
		$ret[] = sf_resources_packet($acc);
		$ret[] = 'timestamp:' . $GLOBALS['CURRTIME'];
		break;
	case 'underworldbuildstop':
		$qry = [];
		$acc = new Account(null, null, true, false); // New acc
		$uw = new Underworld($acc->data['ID']);
		//Stop build
		$uw->stopBuilding();
		//Recieve 75% back of the resources
		$building = $uw->getBuilding($args[0]);
		$price = $uw->getBuildingPrice($args[0], ($uw->data[$building] + 1));
		$acc->data['silver'] += floor($price[0] * 0.75);
		$uw->data['soul'] += floor($price[1] * 0.75);
		$qry[] = "UPDATE players SET silver = " . $acc->data['silver'] . " WHERE ID = " . $acc->data['ID'];
		$qry[] = "UPDATE underworld SET soul = " . $uw->data['soul'] . " WHERE owner = " . $acc->data['ID'];
		$db->exec(join(';', $qry));
		$ret[] = "timestamp:" . $GLOBALS["CURRTIME"];
		$ret[] = "Success:";
		$ret[] = "ownplayersave.playerSave:" . $acc->getPlayerSave();
		if ($acc->hasTower()) {
			$ret[] = "owntower.towerSave:" . $acc->getTowerSave();
		}
		break;
	case 'underworldenemy':
	case 'underworldgetenemy':
	case 'underworldlurehero':
	case 'underworldlure':
		$acc = new Account(null, null, false, false);
		$uw = new Underworld($acc->data['ID']);
		if (!$uw->haveIt || (int) $uw->data['gate'] <= 0 || (int) $uw->data['lured'] >= (int) $uw->data['gate'])
			exit('&Error:noenemy');

		$enemyId = isset($args[0]) ? (int) $args[0] : 0;
		if ($enemyId <= 0 || $enemyId === (int) $acc->data['ID'])
			$enemyId = sf_pick_underworld_opponent($db, (int) $acc->data['ID'], (int) $acc->data['lvl'], (int) $uw->data['uwhonor']);
		if ($enemyId <= 0)
			exit('&Error:noenemy');

		$qry = $db->prepare("SELECT players.*, guilds.portal AS guild_portal, guilds.name AS gname FROM players LEFT JOIN guilds ON players.guild = guilds.ID WHERE players.ID = :id LIMIT 1");
		$qry->bindValue(':id', $enemyId, PDO::PARAM_INT);
		$qry->execute();
		$enemyData = $qry->fetch(PDO::FETCH_ASSOC);
		if (!$enemyData)
			exit('&Error:noenemy');
		foreach (sf_build_other_player_preview_packets($db, $acc, $enemyData, ['fortressRank' => -1, 'soldierAdvice' => 1, 'includeCompat' => true]) as $packet) {
			$ret[] = $packet;
		}
		// ⛔ D-93'un siralama enjeksiyonu KALDIRILDI (D-95).
		//    D-93, `LurePlayerCommand_OpenFightScreen`'in `TryGetRank` cagrisina
		//    dayaniyordu. Ama kullanicinin bastigi yol O KOMUT DEGIL:
		//    `UnderworldLureHeroCommand_DoExecute` (wasm 53228) → onay diyalogu →
		//    `_OnFight` (53227) → `OpenFightScreenCommand(16)`.
		//    Bu zincirde `TryGetRank` HIC cagrilmiyor ⇒ siralama paketi gereksiz.
		//    Orijinal sunucu da lure yanitinda `ranklistunderworld` GONDERMIYOR.
		//    (Siralama yalniz `underworldgethalloffame` act'inde gonderilir.)
		$ret[] = "Success:";
		break;
	case 'underworldattack': // By Jack
		$acc = new Account(null, null, true, false);
		$uw = new Underworld($acc->data["ID"]);
		//Log fight
		$fightlog = [];
		if (!$uw->haveIt) {
			exit();
		}
		if ($uw->data["lured"] >= $uw->data["gate"]) {
			exit("&Error:noenemy");
		}
		//get opponent
		$opponentId = isset($args[0]) ? (int) $args[0] : 0;
		if ($opponentId <= 0 || $opponentId === (int) $acc->data['ID'])
			$opponentId = sf_pick_underworld_opponent($db, (int) $acc->data['ID'], (int) $acc->data['lvl'], (int) $uw->data['uwhonor']);
		if ($opponentId <= 0)
			exit("&Error:noenemy");

		$qry = $db->prepare("SELECT players.*, guilds.portal AS guild_portal FROM players LEFT JOIN guilds ON players.guild = guilds.ID WHERE players.ID = :ID");
		$qry->bindValue(':ID', $opponentId, PDO::PARAM_INT);
		$qry->execute();
		//player not found
		if ($qry->rowCount() == 0)
			exit("&Error:player not found");
		$opponentData = $qry->fetch(PDO::FETCH_ASSOC);
		$item_stmt = $db->prepare("SELECT * FROM items WHERE owner = :pid AND slot BETWEEN 10 AND 19");
		$item_stmt->execute([':pid' => $opponentData['ID']]);
		$items = $item_stmt->fetchAll(PDO::FETCH_ASSOC);
		$p = new Player($opponentData, $items);
		$opponent = [$p];
		$unit = $uw->getUnderworldUnits();
		//simulate fight
		$simulation = new GroupSimulation($unit, $opponent);
		$simulation->simulate();
		//output logs
		// ══════════════════════════════════════════════════════════════════════════
		// SAVAS PAKETLERI — orijinal sunucu yanitiyla BIREBIR bicim  (D-87)
		// ══════════════════════════════════════════════════════════════════════════
		// Kanit: `.claude/30.701ALL.har` icindeki gercek underworld pillage yaniti:
		//   0 fightadditionalplayers.r     ← EN BASTA
		//   1 fightresult.underworldpillage:1/1/0/3528/0/0
		//   2 underworldmaxsouls · 3 owntower · 4 timestamp · 5 resources
		//   6 fightversion:2 · 7 fightheader1 · … · 12 winnerid1.s
		//  13 fightversion:2 · 14 fightheader2 · …            ← HER RAUNDDAN ONCE
		//
		// ⚠️ `fightadditionalplayers.r` savas basliklarindaki NEGATIF id'leri
		//    (-903 gibi canavarlar) tanimliyor; basliklar ayristirilmadan ONCE
		//    gonderilmeli. Bizde en SONDA gidiyordu → client savasi cizemiyordu
		//    ("OK'a basinca hicbir sey olmuyor", ruh ancak yeniden girince goruldu).
		$fightAdditionalPacket = 'fightadditionalplayers.r:' . $simulation->getAdditionals();
		// ⛔ `fightversion:2` KALDIRILDI (D-94 — D-87 GERI ALINDI)
		//    D-87 bu alani `.claude/30.701ALL.har`'dan kopyalamisti; O KAYIT
		//    **30.701** protokolune ait, bizim client **15.200**. Iki surumun
		//    dovus logu bicimi FARKLI: 30.701 slash ayracli ~9 alanli, 15.200 ise
		//    `Fight_AddRounds` (wasm 28961) ile VIRGUL ayracli, 3 alan/raund
		//    (`String_Split(log, ',')` + `parts.Length / 3`) — bizim uretimimiz budur.
		//    `fightversion` client'ta `Fight.FightVersion`e (offset 36) yaziliyor;
		//    ayrica sunucumuzdaki CALISAN hicbir dovus yolu (arena/dungeon/quest/
		//    guild/hellevator) bu alani GONDERMIYOR. Baska surumun alanini
		//    gondermenin gerekcesi yok → kaldirildi.
		for ($i = 0; $i < count($simulation->simulations); $i++) {
			$fightn = $i + 1;
			$fightlog[] = "fightheader" . $fightn . ".fighters:16/0/0/0/1/" . $simulation->fightHeaders[$i];
			$fightlog[] = "fight" . $fightn . ".r:" . $simulation->simulations[$i]->fightLog;
			$fightlog[] = "winnerid" . $fightn . ".s:" . $simulation->simulations[$i]->winnerID;
		}
		$uw->data["lured"]++;
		$db->prepare("UPDATE underworld SET lured = :l WHERE owner = :pid")->execute([':l' => $uw->data["lured"], ':pid' => $acc->data["ID"]]);
		$rewardLog = [];
		for ($i = 0; $i < 6; $i++)
			$rewardLog[] = 0;
		// fightnr — orijinal sunucu bu alanda 1 gonderiyor (`1/1/0/3528/0/0`).
		// Odul, ayni numarali savas nesnesine bagleniyor (`Battles_GetBattle`).
		$rewardLog[1] = 1;
		if ($simulation->win) {
			$rewardLog[0] = 1;
			// ══════════════════════════════════════════════════════════════════════
			// RUH ODULU  (N4d — D-85)
			// ══════════════════════════════════════════════════════════════════════
			// ⛔ ESKI FORMUL SEVIYEYLE IKI KEZ CARPIYORDU ve sinirsizdi:
			//      $soul += $soul * floor($lvl / 2.5);      // $lvl = iki seviyenin TOPLAMI
			//      $soul += floor($soul * ($lvl / 4));
			//    2×200 seviyede: ~7.000 → ~113.000.000 → tek dovuste tavan asiliyordu
			//    ("Souls miktarini aniden max cap'e firlatiyor"). Ustelik toplam ruh
			//    HIC `getMaxSouls()` ile sinirlanmiyordu (canli: tavanin ~97 KATI).
			//
			// ★ DOGRU DAVRANIS (client metni, `dungeon_pull_confirmation_text`):
			//    "You'll get the most Souls if the lured hero is AT LEAST level %3"
			//    ⇒ odul kahramanin seviyesiyle artar ama DOYUMA ULASIR; sinirsiz degil.
			//    Esik = oyuncunun kendi seviyesi (en dogal okuma); esikte/ustunde tam odul.
			$soulres = $uw->getSoulExtractorResources($uw->data["extractor"])[0];
			$soul = $soulres + (rand((int) floor($soulres / 8), (int) floor($soulres / 6)));
			$ownLvl = max(1, (int) $acc->data['lvl']);
			$ratio = min(1.0, max(0.0, ((int) $opponentData['lvl']) / $ownLvl));
			$soul = (int) round($soul * $ratio * max(0.0, (float) ($GLOBALS['uwLureSoulMultiplier'] ?? 5.0)));
			// Tek dovuste tavanin en fazla su kadari kazanilabilir → asla "firlamaz".
			$maxSouls = (int) $uw->getMaxSouls();
			$perFightCap = (int) floor($maxSouls * max(0.0, (float) ($GLOBALS['uwLureSoulMaxPercentPerFight'] ?? 0.10)));
			if ($perFightCap > 0 && $soul > $perFightCap) {
				$soul = $perFightCap;
			}
			$soulbonus = (int) floor($soul * (0.1 * $uw->data["torture"]));
			// TOPLAM TAVANI: depo `getMaxSouls()`u asamaz. ⚠️ Mevcut fazlalik
			// AZALTILMAZ (eski bugla birikmis ruhlar musadere edilmesin) — yalniz artis durur.
			$soulRoom = max(0, $maxSouls - (int) $uw->data["soul"]);
			$soulGain = min($soul + $soulbonus, $soulRoom);
			if ($soulGain < $soul + $soulbonus) {
				// Ekranda gosterilen degerler de gercekten yazilanla ayni olsun.
				$soulbonus = (int) min($soulbonus, $soulGain);
				$soul = $soulGain - $soulbonus;
			}
			$rewardLog[3] = $soul;
			$rewardLog[4] = $soulbonus;
			$uw->data["soul"] += $soulGain;
			$db->prepare("UPDATE underworld SET soul = :s WHERE owner = :pid")->execute([':s' => $uw->data["soul"], ':pid' => $acc->data["ID"]]);
			//Max soul at lvl
			if ($uw->data["battle_lvl"] <= 0)
				$uw->data["battle_lvl"] = $opponentData["lvl"] + 1;
			else
				$uw->data["battle_lvl"]++;
			// Honor system as fortress
			$uw->data['uwhonor'] += round($opponentData["lvl"] / 40);
			$db->prepare("UPDATE underworld SET uwhonor = :h WHERE owner = :pid")->execute([':h' => $uw->data['uwhonor'], ':pid' => $acc->data['ID']]);
		} else {
			// Max soul at lvl if loss
			$uw->data["battle_lvl"] -= 5;
			if ($uw->data["battle_lvl"] < 0)
				$uw->data["battle_lvl"] = 0;
			// Honor system loss 5
			$uw->data['uwhonor'] -= 5;
			if ($uw->data['uwhonor'] < 0)
				$uw->data['uwhonor'] = 0;
			$db->prepare("UPDATE underworld SET uwhonor = :h WHERE owner = :pid")->execute([':h' => $uw->data['uwhonor'], ':pid' => $acc->data['ID']]);
		}
		// Update max soul
		$db->prepare("UPDATE underworld SET battle_lvl = :bl WHERE owner = :pid")->execute([':bl' => $uw->data["battle_lvl"], ':pid' => $acc->data['ID']]);
		//"underworldpillage\":[\"won\",\"fightnr\",\"gold\",\"souls\",\"bonussouls\",\"exp\"]
		$acc = new Account(null, null, false, false);
		$uw = new Underworld($acc->data["ID"]);
		$blacksmith = isset($acc->data['blacksmith']) ? $acc->data['blacksmith'] : "0/0/0/0";
		[$blacksmithMetal, $blacksmithArcane] = getBlacksmithResourcePair((string) $blacksmith);
		$fightlog = join('&', $fightlog);
		$rewardLog = join("/", $rewardLog);
		// ══════════════════════════════════════════════════════════════════════════
		// YANIT SIRASI — orijinal sunucu HAR'iyla ayni  (D-87)
		// ══════════════════════════════════════════════════════════════════════════
		// ⛔ ESKIDEN iki kusur vardi:
		//    (a) `$ret[] = $fightAdditional;` — o degisken BU case'de hic tanimli
		//        degil (7728. satirdaki baska dalin degiskeni) → yanita BOS paket.
		//    (b) `fightadditionalplayers.r` en SONDA (raundlardan sonra) gidiyordu;
		//        oysa savas basliklarindaki negatif id'leri O tanimliyor.
		//    Sonuc: lure sunucuda islenip ruh ekleniyor ama client savasi cizemiyor
		//        → "OK'a basinca hicbir sey olmuyor" (kullanici bildirimi).
		// ══════════════════════════════════════════════════════════════════════════
		// ⛔ D-93'un UNDERWORLD SIRALAMA enjeksiyonu KALDIRILDI  (D-95)
		// ══════════════════════════════════════════════════════════════════════════
		// D-93 su varsayima dayaniyordu: client savas ekranini acmadan once hedefi
		// `TryGetRank` ile underworld siralamasinda ariyor. Bu, `LurePlayerCommand`
		// (wasm 86398) icin DOGRU — ama kullanicinin bastigi yol O KOMUT DEGIL:
		//     UnderworldLureHeroCommand_DoExecute (53228) → onay diyalogu
		//       → _OnFight (53227) → OpenFightScreenCommand(16) + istek
		// Bu zincirde `TryGetRank` HIC cagrilmiyor. Ayrica orijinal sunucunun lure
		// yanitinda da `ranklistunderworld` YOK. ⇒ Paket gereksizdi; yanittan
		// cikarildi (siralama artik yalniz `underworldgethalloffame`de gonderilir).
		$ret[] = $fightAdditionalPacket;
		$ret[] = "fightresult.underworldpillage:" . $rewardLog;
		$ret[] = "underworldmaxsouls:" . $uw->getMaxSouls();
		if ($acc->hasTower()) {
			$ret[] = "owntower.towerSave:" . $acc->getTowerSave($uw);
		}
		$ret[] = "timestamp:" . $GLOBALS["CURRTIME"];
		$ret[] = "resources:" . $acc->data["ID"] . "/" . $acc->data["mush"] . "/" . $acc->data["silver"] . "/" . (int) ($acc->data["luckycoin"] ?? 0) . "/" . (int) ($acc->data['hourglass'] ?? 0) . "/" . $acc->data['wood'] . "/" . (int) ($acc->data["safe_wood"] ?? 0) . "/" . $acc->data['stone'] . "/" . (int) ($acc->data["safe_stone"] ?? 0) . "/" . $blacksmithMetal . "/" . $blacksmithArcane . "/" . (int) ($uw->data['soul'] ?? 0) . "/" . $acc->data['food_black'] . "/" . $acc->data['food_orange'] . "/" . $acc->data['food_green'] . "/" . $acc->data['food_red'] . "/" . $acc->data['food_blue'] . "";
		$ret[] = $fightlog;   // her raund: fightversion:2 + fightheaderN + fightN.r + winneridN.s
		$ret[] = "ownplayersave.playerSave:" . $acc->getPlayerSave();

		/* ─── DOVUS GECMISINE YAZ — istemci tipi 16 (Underworld) ───────────────
		   Kullanici bildirimi: *"Underworld Lure Hero savaslari battlelog'a yansimiyor."*
		   ⚠️ `combatloglist.s` ASAGIDA gonderiliyor; kayit ONDAN ONCE yapilmali
		      ki yeni dovus AYNI yanitta listeye dussun (yoksa yeniden giris gerekir).
		   ⚠️ Paketler YENIDEN URETILMIYOR — canliya giden `$fightAdditionalPacket`
		      ve `$fightlog` dizelerinin TA KENDISI saklaniyor. Yeniden uretmek pet
		      zindaninda bozuk kayit uretmisti (D-223 EK-2).
		   ⚠️ SIRA: `fightadditionalplayers.r` basliklardan ONCE (D-87) — burada da oyle. */
		if (function_exists('sf_uw_store_fightlog')) {
			sf_uw_store_fightlog($db, [
				'player'    => (int) $acc->data['ID'],
				'enemy'     => (int) ($opponentData['ID'] ?? 0),
				'enemyname' => (string) ($opponentData['name'] ?? ''),
				'won'       => !empty($simulation->win) ? 1 : 0,
				'log'       => $fightAdditionalPacket . '&' . $fightlog,
				'reward'    => $rewardLog,
				'time'      => (int) $GLOBALS["CURRTIME"],
			]);
		}

		$ret[] = "combatloglist.s:" . $acc->getCombatLog(); // Update logs
		$ret[] = 'Success:';
		break;
	case 'getserverversion':
		$ret[] = "Success:";
		$ret[] = "serverversion:$gameVersion";
		$ret[] = "preregister:" . ($preregisterStart ?? 0) . "/" . ($preregisterEnd ?? 0) . "/" . ($preregisterTimezone ?? $timezone);
		$ret[] = "timestamp:" . ($GLOBALS["CURRTIME"] ?? time());
		$ret[] = "rankmaxplayer:" . (int) $db->query("SELECT COUNT(*) AS c FROM players")->fetch(PDO::FETCH_ASSOC)['c'];
		$ret[] = "rankmaxgroup:" . (int) $db->query("SELECT COUNT(*) AS c FROM guilds")->fetch(PDO::FETCH_ASSOC)['c'];
		$ret[] = "country:" . strtoupper($serverCountryIso2 ?? "");
		break;
	case 'underworldupgradeunit': //By Jack
		// Args 0: unit
		// 1 - Goblins, 2 - Trolls, 3 - Keeper
		$qry = [];
		$acc = new Account(null, null, true, false);
		$uw = new Underworld($acc->data["ID"]);
		$defender = null;
		if (!$uw->haveIt)
			exit();
		switch ($args[0]) {
			case 1: // Goblins
				if ($uw->data['goblin'] <= 0)
					exit();
				$defender = "goblins";
				break;
			case 2: // Trolls
				if ($uw->data['troll'] <= 0)
					exit();
				$defender = "trolls";
				break;
			case 3: // Keeper
				if ($uw->data['keeper'] <= 0)
					exit();
				$defender = "keeper";
				break;
		}
		if ($defender == null)
			exit();
		$price = $uw->getUnitUpgradePrice($args[0]);
		// Check player has enough gold and soul
		if ($acc->data['silver'] < $price[0])
			exit();
		if ($uw->data['soul'] < $price[1])
			exit();
		//Remove prices
		$acc->data['silver'] -= $price[0];
		$uw->data['soul'] -= $price[1];
		$qry[] = "UPDATE players SET silver = " . $acc->data['silver'] . " WHERE ID = " . $acc->data['ID'];
		$qry[] = "UPDATE underworld SET soul = " . $uw->data['soul'] . " WHERE owner = " . $acc->data['ID'];
		//Upgrade
		$unit = "unit_" . $defender;
		$uw->data[$unit]++;
		$qry[] = "UPDATE underworld SET " . $unit . " = " . $uw->data[$unit] . " WHERE owner = " . $acc->data['ID'];
		if (!empty($qry)) {
			$db->exec(join(';', $qry));
		}
		$ret[] = "timestamp:" . $GLOBALS["CURRTIME"];
		$ret[] = 'Success:';
		$ret[] = "ownplayersave.playerSave:" . $acc->getPlayerSave();
		if ($acc->hasTower()) {
			$ret[] = "owntower.towerSave:" . $acc->getTowerSave();
		}
		$ret[] = "underworldprice.underworldPrice(10):" . $uw->getUpgradePrice();
		$ret[] = "underworldupgradeprice.underworldupgradePrice(3):" . $uw->getUnitUpgradePrice();
		$ret[] = "underworldmaxsouls:" . $uw->getMaxSouls();
		break;
	case 'playerhelpshiftauthtoken':
		$ret[] = 'success:';
		break;
	case 'accountsave':
		$mail = $args[0] ?? '';
		$pass = $args[1] ?? '';

		if (!filter_var($mail, FILTER_VALIDATE_EMAIL))
			exit("&Error:invalid email format");

		if (strlen($pass) != 40)
			exit("&Error:invalid password");

		$qry = $db->prepare("SELECT email FROM players WHERE email = ?");
		$qry->execute([$mail]);
		if ($qry->fetch(PDO::FETCH_ASSOC))
			exit("&Error:email already in use");

		$acc = new Account($playerData, null, false, false);
		if ($acc->data['accountsave'] == 1)
			exit("&Error:already saved");

		$acc->data['mush'] += 10;

		// KORREKTUR: $email zu $mail Ã¤ndern
		$qry = $db->prepare('UPDATE players SET email = ?, password = ?, accountsave = ?, mush = ? WHERE ID = ?');
		$qry->execute([$mail, $pass, 1, $acc->data['mush'], $acc->data['ID']]);

		$ret[] = "timestamp:" . $CURRTIME;
		$ret[] = 'Success:';
		$ret[] = "ownplayersave.playerSave:" . $acc->getPlayerSave();
		break;
	case 'unlockfeature':
		$type = intval($args[0]);
		$value = intval($args[1]);
		sf_log_game_event('unlockfeature.request', [
			'player_id' => $playerData['ID'] ?? null,
			'type' => $type,
			'value' => $value
		]);

		$acc = new Account(null, null, false, false);

		$unlocked = false;

			switch ($type) {
				case 1:
					/* Duplicate animation ACKs are idempotent. The old empty `exit`
					   left WebGL without a closing state response; if another shard was
					   queued it could also consume that next pending count as though it
					   belonged to the same visual shard. */
					if ((int)$acc->data['mirror'] >= 13 || (int)$acc->data['unlockmirror'] < 1) {
						sf_log_game_event('unlockfeature.mirror_duplicate_ack', [
							'player_id' => (int)$acc->data['ID'],
							'mirror' => (int)$acc->data['mirror'],
							'pending' => (int)$acc->data['unlockmirror'],
						]);
						$unlocked = true;
						break;
					}

					$acc->data['mirror'] = min(13, (int)$acc->data['mirror'] + 1);
					$acc->data['unlockmirror']--;

				$qry = $db->prepare('UPDATE players SET mirror = ?, unlockmirror = ? WHERE ID = ?');
				$qry->execute([$acc->data['mirror'], $acc->data['unlockmirror'], $acc->data['ID']]);

				$unlocked = true;
				break;
			case 4:
				// Underworld unlock animation ACK (idempotent).
				$unlocked = true;
				break;
			case 6:
				if ($acc->data['lvl'] < 85 || $acc->data['album'] < 1000 || $acc->data['holyGrail'] != 0)
					exit;

				$db->prepare("UPDATE players SET holyGrail = '1' WHERE ID = :pid")->execute([':pid' => $acc->data['ID']]);
				unset($_SESSION['unlockHolyGrail']);

				$unlocked = true;
				break;
			case 20:
				if ($acc->data['petnest'] == 0)
					exit;

				if (!empty($acc->data['pets']))
					exit;

				$pD = new Pets();

				$pD->petData[rand(0, 2)] = 1;
				$pD->petData[rand(20, 22)] = 1;
				$pD->petData[rand(40, 42)] = 1;
				$pD->petData[rand(60, 62)] = 1;
				$pD->petData[rand(80, 82)] = 1;

				$petData = implode('/', $pD->petData);
				$pD->recountBest();

				$qry = $db->prepare('UPDATE players SET pets = ?, petNest = 0 WHERE ID = ?');
				$qry->execute([$petData, $acc->data['ID']]);

				$ret[] = 'ownpets.petsSave:' . $pD->getPetsSave();

				$unlocked = true;
				break;
			case 21:
				if ($value < 1 || $value > 100)
					exit('&Error:invalid pet egg');

				$unlockPets = json_decode((string)$acc->data['petsunlock'], true);
				if (!is_array($unlockPets)) $unlockPets = [];
				$unlockPets = array_pad(array_slice(array_values($unlockPets), 0, 100), 100, 0);

				if (empty($acc->data['pets']))
					exit('&Error:pet collection is not available');

				$pet_class = ($value <= 20) ? 1 : floor(($value - 1) / 20) + 1;



				/* Use the same authoritative Account snapshot as the pending-egg
				   check. `new Pets()` used to perform another ssid lookup and the
				   duplicate branch then exited with an empty response. The client
				   interpreted that missing ACK as a still-open egg and allowed the
				   same hatch animation to be clicked forever. */
				$pD = new Pets(
					$acc->data['pets'], $acc->data['petsFed'], $acc->data['petsDung'],
					$acc->data['petsPvP'], $acc->data['petsBest2'], null,
					$acc->data['blacksmith'], $acc->data['pethonor']
				);

				$pet_dung = (int) $pD->dungData[$pet_class - 1];

				$pet_position = $value % 20;
				if ($value % 20 == 0)
					$pet_position = 20;

				$alreadyHatched = (int)($pD->petData[$value - 1] ?? 0) > 0;
				$hasPendingEgg = (int)($unlockPets[$value - 1] ?? 0) > 0;
				if ($alreadyHatched) {
					/* Idempotent duplicate ACK. Never grant the pet again, but always
					   return the current state so the WebGL hatch screen can close. A
					   stale pending bit is healed at the same time. */
					if ($hasPendingEgg) {
						$unlockPets[$value - 1] = 0;
						$qry = $db->prepare('UPDATE players SET petsunlock = ? WHERE ID = ?');
						$qry->execute([json_encode(array_values($unlockPets)), $acc->data['ID']]);
					}
					sf_log_game_event('unlockfeature.pet_duplicate_ack', [
						'player_id' => (int)$acc->data['ID'],
						'pet_index' => $value,
					]);
					$ret[] = 'ownpets.petsSave:' . $pD->getPetsSave();
					$unlocked = true;
					break;
				}

				if (!$hasPendingEgg)
					exit('&Error:pet egg is no longer available');

				if (($pet_position > 3) && ($pet_dung < $pet_position))
					exit;

				$pD->petData[$value - 1] = 1;

				$petData = implode('/', $pD->petData);
				$pD->recountBest();

				$unlockPets[$value - 1] = 0;

				$qry = $db->prepare('UPDATE players SET pets = ?, petsunlock = ? WHERE ID = ?');
				$qry->execute([$petData, json_encode(array_values($unlockPets)), $acc->data['ID']]);

				$ret[] = 'ownpets.petsSave:' . $pD->getPetsSave();

				$unlocked = true;
				break;
			case 30:
				sf_log_game_event('unlockfeature.case30_enter', [
					'player_id' => $acc->data['ID'] ?? null,
					'value' => $value,
					'tower' => $acc->data['tower'] ?? null
				]);
				$lightDungeons = [];
				if (!empty($acc->data['lightdungeons']) && is_string($acc->data['lightdungeons'])) {
					$tmp = json_decode($acc->data['lightdungeons'], true);
					if (is_array($tmp)) {
						$lightDungeons = $tmp;
					}
				}

				$pendingLightUnlockIndex = 0;
				foreach ($lightDungeons as $idx => $state) {
					if ((int) $idx > 0 && (int) $idx < 30 && (int) $state === -2) {
						$pendingLightUnlockIndex = (int) $idx;
						break;
					}
				}

				// Some clients ACK a normal light-dungeon unlock with value=15 as well.
				// Treat 30/15 as tower only if tower is really pending and no light dungeon
				// is currently waiting for confirmation.
				$isTowerAck = ((int) $value === 15) && ((int) $acc->data['tower'] === -2) && ($pendingLightUnlockIndex === 0);

				if (!$isTowerAck) {
					sf_log_game_event('unlockfeature.case30_dungeon_ack', [
						'player_id' => $acc->data['ID'] ?? null,
						'value' => $value,
						'pending_light_unlock' => $pendingLightUnlockIndex
					]);
					// Normal dungeon unlock flow.
					// Prefer unlockfeature dungeon mapping (e.g. 22 -> dungeon 13),
					// but keep key-item mapping fallback for legacy clients.
					$unlockIndex = (int) $value;
					$candidates = [];
					if (class_exists('Misc')) {
						$candidates[] = (int) Misc::dungNumberBattle((int) $value);
						$candidates[] = (int) Misc::dungKeyRestore((int) $value);
					} else {
						$candidates[] = (int) $value;
					}
					$candidates = array_values(array_unique(array_filter($candidates, function ($idx) {
						return (int) $idx > 0 && (int) $idx < 30;
					})));
					if (!empty($candidates)) {
						$unlockIndex = (int) $candidates[0];
						foreach ($candidates as $cand) {
							if (isset($lightDungeons[$cand]) && (int) $lightDungeons[$cand] === -2) {
								$unlockIndex = (int) $cand;
								break;
							}
						}
					}
					if ($pendingLightUnlockIndex > 0 && (!isset($lightDungeons[$unlockIndex]) || (int) $lightDungeons[$unlockIndex] !== -2)) {
						$unlockIndex = $pendingLightUnlockIndex;
					}
					$acc->confirmDungeonUnlock((int) $unlockIndex);
				} else {
					sf_log_game_event('unlockfeature.case30_tower_ack', [
						'player_id' => $acc->data['ID'] ?? null,
						'value' => $value
					]);
					// Tower unlock confirm (pending -2 -> unlocked 0), but only if requirements still match.
					$allAtLeast10 = true;
					$towerLightSnapshot = [];
					for ($i = 1; $i <= 9; $i++) {
						$towerLightSnapshot[$i] = isset($lightDungeons[$i]) ? (int) $lightDungeons[$i] : null;
						if (!isset($lightDungeons[$i]) || (int) $lightDungeons[$i] < 10) {
							$allAtLeast10 = false;
							break;
						}
					}

					$canUnlockTower = ((int) $acc->data['lvl'] >= 125) && $allAtLeast10;

					if ($canUnlockTower) {
						if ((int) $acc->data['tower'] === -2) {
							$qry = $db->prepare('UPDATE players SET tower = 0 WHERE ID = ?');
							$qry->execute([$acc->data['ID']]);
							sf_tower_debug_log('ack_confirm_unlock', [
								'player_id' => (int) $acc->data['ID'],
								'lvl' => (int) $acc->data['lvl'],
								'tower_before' => -2,
								'tower_after' => 0,
								'requirements_met' => true,
								'light_1_9' => $towerLightSnapshot
							]);
						}
					} else {
						if ((int) $acc->data['tower'] <= 0 && (int) $acc->data['tower'] !== -1) {
							$towerBeforeReset = (int) $acc->data['tower'];
							$qry = $db->prepare('UPDATE players SET tower = -1 WHERE ID = ?');
							$qry->execute([$acc->data['ID']]);
							sf_tower_debug_log('ack_reject_reset_locked', [
								'player_id' => (int) $acc->data['ID'],
								'lvl' => (int) $acc->data['lvl'],
								'tower_before' => $towerBeforeReset,
								'tower_after' => -1,
								'requirements_met' => false,
								'light_1_9' => $towerLightSnapshot
							]);
						}
					}
				}

				// WICHTIG: Account neu aus der DB laden, damit Response garantiert den DB-Stand nutzt
				$acc = new Account(null, null, false, false);

				$ret[] = $acc->getDungeonResponse();
				$unlocked = true;
				break;
			case 31:
				sf_log_game_event('unlockfeature.case31_enter', [
					'player_id' => $acc->data['ID'] ?? null,
					'value' => $value
				]);
				$dungeonShadow = json_decode($acc->data['shadowdungeons'], true);
				if (!is_array($dungeonShadow)) {
					$dungeonShadow = array_fill(0, 29, -1);
				}
				$pendingShadowUnlockIndex = Account::resolveShadowDungeonUnlockAck($dungeonShadow, (int)$value);
				$hasPendingShadowUnlock = $pendingShadowUnlockIndex > 0
					&& isset($dungeonShadow[$pendingShadowUnlockIndex])
					&& (int)$dungeonShadow[$pendingShadowUnlockIndex] === -2;

				// 31/15 and 31/18 are overloaded by the client. A pending Shadow
				// dungeon has priority; unlockFeature() never emits Twister/Idols
				// while a Shadow animation is outstanding.
				if ($value == 15 && !$hasPendingShadowUnlock) {
					if ($acc->data['twister'] >= 0)
						exit;

					$qry = $db->prepare('UPDATE players SET twister = 0 WHERE ID = ?');
					$qry->execute([$acc->data['ID']]);
				} else if ($value == 18 && !$hasPendingShadowUnlock) {
					if ($acc->data['idols'] >= 0)
						exit;

					$qry = $db->prepare('UPDATE players SET idols = 0 WHERE ID = ?');
					$qry->execute([$acc->data['ID']]);
				} else {
					$unlockIndex = $pendingShadowUnlockIndex > 0
						? $pendingShadowUnlockIndex
						: Account::resolveShadowDungeonUnlockAck($dungeonShadow, (int)$value);
					if ($unlockIndex > 0 && $unlockIndex < 30) {
						$current = isset($dungeonShadow[$unlockIndex]) ? (int) $dungeonShadow[$unlockIndex] : -1;
						// Idempotent ACK: if already unlocked, do nothing.
						if ($current < 0) {
							// Supports both -1 and pending -2 states.
							$dungeonShadow[$unlockIndex] = 0;
							$qry = $db->prepare('UPDATE players SET shadowdungeons = ? WHERE ID = ?');
							$qry->execute([json_encode($dungeonShadow), $acc->data['ID']]);
						}
					}
				}
				$ret[] = $acc->getDungeonResponse();
				$unlocked = true;
				break;
			case 32:
				sf_log_game_event('unlockfeature.case32_enter', [
					'player_id' => $acc->data['ID'] ?? null,
					'value' => $value,
					'portal' => $acc->data['portal'] ?? null,
					'portal_time' => $acc->data['portal_time'] ?? null
				]);
				// Idempotent ACK: client may confirm animation even if portal is already open.
				$qry = $db->prepare('UPDATE players SET portal_time = CASE WHEN portal_time <= 1 THEN 2 ELSE portal_time END WHERE ID = ?');
				$qry->execute([$acc->data['ID']]);
				if ($acc->data['portal'] < 0) {
					$qry = $db->prepare('UPDATE players SET portal = 0 WHERE ID = ?');
					$qry->execute([$acc->data['ID']]);
				}

				$ret[] = $acc->getDungeonResponse();
				$unlocked = true;
				break;
		}

		if ($unlocked)
			$acc = new Account(null, null, false, false);

		$ret[] = 'ownplayersave.playerSave:' . $acc->getPlayerSave();
		$ret[] = 'unlockfeature:' . $acc->unlockFeature();
		break;
	case 'playeropencalender':
		$acc = new Account($playerData, null, false, false);
		if ($acc->data['calenderNext'] == Misc::getNow()) {
			exit('&error:already claimed today');
		}
		$dayCount = sf_calendar_get_day_count();
		$acc->data['calenderDay'] = sf_calendar_normalize_day($acc->data['calenderDay'] ?? 0, $dayCount);
		$acc->data['calenderDay']++;
		if ($acc->data['calenderDay'] > $dayCount) {
			$acc->data['calenderDay'] = 1;
		}
		$acc->data['calenderNext'] = Misc::getNow();
		$calendarRewards = sf_calendar_get_rewards($acc->data);
		$reward = $calendarRewards[$acc->data['calenderDay'] - 1];
		$id = (int) $reward['display_id'];
		$val = (int) $reward['display_value'];
		$sendIdleSave = false;

		switch ($reward['grant_kind']) {
			case 'silver':
				$acc->data['silver'] += (int) $reward['grant_value'];
				$db->prepare("UPDATE players SET silver = :s WHERE ID = :pid")->execute([':s' => $acc->data['silver'], ':pid' => $acc->data['ID']]);
				break;
			case 'mush':
				$acc->data['mush'] += (int) $reward['grant_value'];
				$db->prepare("UPDATE players SET mush = :m WHERE ID = :pid")->execute([':m' => $acc->data['mush'], ':pid' => $acc->data['ID']]);
				break;
			case 'exp':
				$acc->data['exp'] += (int) $reward['grant_value'];
				$db->prepare("UPDATE players SET exp = :e WHERE ID = :pid")->execute([':e' => $acc->data['exp'], ':pid' => $acc->data['ID']]);
				break;
			case 'stat':
				$field = $reward['grant_field'];
				$acc->data[$field] += (int) $reward['grant_value'];
				$db->prepare("UPDATE players SET {$field} = :val WHERE ID = :pid")->execute([':val' => $acc->data[$field], ':pid' => $acc->data['ID']]);
				break;
			case 'fortress_wood':
				/* ★ KALE DISI kaynak ⇒ once GIZLI DEPO, tasan ana depoya (D-197) */
				Fortress::addOutsideResources($db, (int) $acc->data['ID'], (int) $reward['grant_value'], 0);
				break;
			case 'fortress_stone':
				/* ★ KALE DISI kaynak ⇒ once GIZLI DEPO, tasan ana depoya (D-197) */
				Fortress::addOutsideResources($db, (int) $acc->data['ID'], 0, (int) $reward['grant_value']);
				break;
			case 'underworld_soul':
				$qry = $db->prepare('UPDATE underworld SET soul = soul + :amount WHERE owner = :owner');
				$qry->bindValue(':amount', (int) $reward['grant_value'], PDO::PARAM_INT);
				$qry->bindValue(':owner', (int) $acc->data['ID'], PDO::PARAM_INT);
				$qry->execute();
				break;
			case 'blacksmith_arcane':
				$blacksmithParts = explode('/', (string) ($acc->data['blacksmith'] ?? '0/0/0/0'));
				$blacksmithParts = array_pad($blacksmithParts, 4, '0');
				$blacksmithParts[1] = (string) (((int) $blacksmithParts[1]) + (int) $reward['grant_value']);
				$acc->data['blacksmith'] = implode('/', $blacksmithParts);
				$qry = $db->prepare('UPDATE players SET blacksmith = :blacksmith WHERE ID = :id');
				$qry->execute([
					':blacksmith' => $acc->data['blacksmith'],
					':id' => (int) $acc->data['ID'],
				]);
				break;
			case 'pet_food':
				$field = $reward['grant_field'];
				$acc->data[$field] += (int) $reward['grant_value'];
				$db->prepare("UPDATE players SET {$field} = :val WHERE ID = :pid")->execute([':val' => $acc->data[$field], ':pid' => $acc->data['ID']]);
				break;
			case 'hourglass':
				$acc->data['hourglass'] += (int) $reward['grant_value'];
				$db->prepare("UPDATE players SET hourglass = :val WHERE ID = :pid")->execute([':val' => $acc->data['hourglass'], ':pid' => $acc->data['ID']]);
				break;
			case 'level':
				$acc->data['lvl'] = min(999, (int) $acc->data['lvl'] + (int) $reward['grant_value']);
				$db->prepare("UPDATE players SET lvl = :val WHERE ID = :pid")->execute([':val' => $acc->data['lvl'], ':pid' => $acc->data['ID']]);
				break;
			case 'arena_rune':
				$currentRuneRaw = sf_normalize_unsigned_int_string($acc->data['arena_rune'] ?? 0);
				$addRuneRaw = sf_normalize_unsigned_int_string($reward['grant_value']);
				$newRuneRaw = sf_add_big_int_strings($currentRuneRaw, $addRuneRaw);
				$stmt = $db->prepare("UPDATE players SET arena_rune = ? WHERE ID = ?");
				$stmt->execute([$newRuneRaw, (int) $acc->data['ID']]);
				$acc->data['arena_rune'] = $newRuneRaw;
				$sendIdleSave = true;
				break;
			case 'potion_item':
				if (($freeSlot = $acc->getFreeBackpackSlot()) === false) {
					exit('&Error:need a free slot');
				}
				$potionItem = sf_calendar_build_potion_item((int) $reward['potion_id'], (int) $acc->data['lvl'], (int) $acc->data['class']);
				$acc->insertItem($potionItem, $freeSlot);
				break;
		}

		$db->prepare("UPDATE players SET calenderDay = :d, calenderNext = :n WHERE ID = :pid")->execute([':d' => $acc->data['calenderDay'], ':n' => $acc->data['calenderNext'], ':pid' => $acc->data['ID']]);
		$ret[] = 'calenderinfo:' . sf_calendar_get_info_string($acc->data);
		$ret[] = 'calenderreward.r:' . $id . '/' . $val;
		if ($sendIdleSave) {
			$ret[] = 'idle.idlesave:' . $acc->getIdleSave();
		}
		$ret[] = 'ownplayersave.playerSave:' . $acc->getPlayerSave();
		$ret[] = 'unlockfeature:' . $acc->unlockFeature();
		$ret[] = 'Success:';
		break;
		$calData = CAL[$acc->data['calenderDay'] - 1];
		$id = $calData[0];
		$val = $calData[1] * 1;
		switch ($id) {
			case 1: # silver
				$acc->data['silver'] += $val;
				$db->prepare("UPDATE players SET silver = :val WHERE ID = :pid")->execute([':val' => $acc->data['silver'], ':pid' => $acc->data['ID']]);
				break;
			case 2: # mush
				$acc->data['mush'] += $val;
				$db->prepare("UPDATE players SET mush = :val WHERE ID = :pid")->execute([':val' => $acc->data['mush'], ':pid' => $acc->data['ID']]);
				break;
			case 3: # exp
				$acc->data['exp'] += $val;
				$db->prepare("UPDATE players SET exp = :val WHERE ID = :pid")->execute([':val' => $acc->data['exp'], ':pid' => $acc->data['ID']]);
				break;
			case 4: // wood
				/* ★ KALE DISI kaynak ⇒ once GIZLI DEPO, tasan ana depoya (D-197) */
				Fortress::addOutsideResources($db, (int) $acc->data['ID'], 125000, 0);
				break;
			case 5: // stone
				/* ★ KALE DISI kaynak ⇒ once GIZLI DEPO, tasan ana depoya (D-197) */
				Fortress::addOutsideResources($db, (int) $acc->data['ID'], 0, 125000);
				break;
			case 6: // soul test
				$qry = $db->prepare('UPDATE underworld SET soul = soul + 50000 WHERE owner = :owner');
				$qry->execute([
					':owner' => $acc->data['ID']
				]);
				break;
			case 7: // food green pet
				$increment = 50000; // Wert, um den erhÃ¶ht werden soll
				$currentBlacksmithValue = intval(explode('/', $acc->data['blacksmith'])[1]); // Aktueller Wert als ganze Zahl extrahieren
				$newBlacksmithValue = $currentBlacksmithValue + $increment; // Neuen Wert berechnen
				$blacksmithParts = explode('/', $acc->data['blacksmith']);
				$blacksmithParts[1] = $newBlacksmithValue; // Neue Zahl einsetzen
				$newBlacksmithData = implode('/', $blacksmithParts);
				$db->query("UPDATE players SET 
							blacksmith = '{$newBlacksmithData}'
							WHERE ID = {$acc->data['ID']}");
				break;
			case 11: # stÃ¤rke
				$acc->data['str'] += $val;
				$db->prepare("UPDATE players SET str = :val WHERE ID = :pid")->execute([':val' => $acc->data['str'], ':pid' => $acc->data['ID']]);
				break;
			case 12: # geschik
				$acc->data['dex'] += $val;
				$db->prepare("UPDATE players SET dex = :val WHERE ID = :pid")->execute([':val' => $acc->data['dex'], ':pid' => $acc->data['ID']]);
				break;
			case 16: # food black pet
				$acc->data['food_black'] += $val;
				$db->prepare("UPDATE players SET food_black = :val WHERE ID = :pid")->execute([':val' => $acc->data['food_black'], ':pid' => $acc->data['ID']]);
				break;
			case 18: # food green pet
				$acc->data['food_green'] += $val;
				$db->prepare("UPDATE players SET food_green = :val WHERE ID = :pid")->execute([':val' => $acc->data['food_green'], ':pid' => $acc->data['ID']]);
				break;
			case 23: # hourglass
				$acc->data['hourglass'] += $val;
				$db->prepare("UPDATE players SET hourglass = :val WHERE ID = :pid")->execute([':val' => $acc->data['hourglass'], ':pid' => $acc->data['ID']]);
				break;
			case 21: # lvl
				$acc->data['lvl'] += $val;
				$db->prepare("UPDATE players SET lvl = :val WHERE ID = :pid")->execute([':val' => $acc->data['lvl'], ':pid' => $acc->data['ID']]);
				break;
			case 22: # Wing Potion
				$sevenDays = 7 * 24 * 3600;
				$currentTime = time();
				$updated = false;
				for ($i = 1; $i <= 3; $i++) {
					if (isset($acc->data['potion_type' . $i]) && $acc->data['potion_type' . $i] == 16) {
						if ($acc->data['potion_dur' . $i] > $currentTime) {
							$acc->data['potion_dur' . $i] += $sevenDays;
						} else {
							$acc->data['potion_dur' . $i] = $currentTime + $sevenDays;
						}
						$db->prepare("UPDATE players SET potion_dur{$i} = :dur WHERE ID = :pid")->execute([':dur' => $acc->data['potion_dur' . $i], ':pid' => $acc->data['ID']]);
						$updated = true;
						break;
					}
				}
				if (!$updated) {
					for ($i = 1; $i <= 3; $i++) {
						if (!isset($acc->data['potion_type' . $i]) || $acc->data['potion_type' . $i] == 0) {
							$acc->data['potion_type' . $i] = 16;
							$acc->data['potion_dur' . $i] = $currentTime + $sevenDays;
							$db->prepare("UPDATE players SET potion_type{$i} = 16, potion_dur{$i} = :dur WHERE ID = :pid")->execute([':dur' => $acc->data['potion_dur' . $i], ':pid' => $acc->data['ID']]);
							$updated = true;
							break;
						}
					}
				}
				if (!$updated) {
					exit('&Error:Du hast keine platz mehr frei im TrÃ¤nke Slot <br><br>You have no more space free in the potion slot');
				}
				break;
			case 27: # Life Potion
				// Dauer in Sekunden fÃ¼r 3 Tage
				$threeDays = 3 * 24 * 3600;
				$currentTime = time();
				$updated = false;
				for ($i = 1; $i <= 3; $i++) {
					if (isset($acc->data['potion_type' . $i]) && $acc->data['potion_type' . $i] == 14) {
						if ($acc->data['potion_dur' . $i] > $currentTime) {
							$acc->data['potion_dur' . $i] += $threeDays;
						} else {
							$acc->data['potion_dur' . $i] = $currentTime + $threeDays;
						}
						$db->prepare("UPDATE players SET potion_dur{$i} = :dur WHERE ID = :pid")->execute([':dur' => $acc->data['potion_dur' . $i], ':pid' => $acc->data['ID']]);
						$updated = true;
						break;
					}
				}
				if (!$updated) {
					for ($i = 1; $i <= 3; $i++) {
						if (!isset($acc->data['potion_type' . $i]) || $acc->data['potion_type' . $i] == 0) {
							$acc->data['potion_type' . $i] = 14;
							$acc->data['potion_dur' . $i] = $currentTime + $threeDays;
							$db->prepare("UPDATE players SET potion_type{$i} = 14, potion_dur{$i} = :dur WHERE ID = :pid")->execute([':dur' => $acc->data['potion_dur' . $i], ':pid' => $acc->data['ID']]);
							$updated = true;
							break;
						}
					}
				}
				if (!$updated) {
					exit('&Error:Du hast keine platz mehr frei im TrÃ¤nke Slot <br><br>You have no more space free in the potion slot');
				}
				break;
			case 28: # GlÃ¼ck Potion
				// Dauer in Sekunden fÃ¼r 3 Tage
				$threeDays = 3 * 24 * 3600;
				$currentTime = time();
				$updated = false;
				for ($i = 1; $i <= 3; $i++) {
					if (isset($acc->data['potion_type' . $i]) && $acc->data['potion_type' . $i] == 15) {
						if ($acc->data['potion_dur' . $i] > $currentTime) {
							$acc->data['potion_dur' . $i] += $threeDays;
						} else {
							$acc->data['potion_dur' . $i] = $currentTime + $threeDays;
						}
						$db->prepare("UPDATE players SET potion_dur{$i} = :dur WHERE ID = :pid")->execute([':dur' => $acc->data['potion_dur' . $i], ':pid' => $acc->data['ID']]);
						$updated = true;
						break;
					}
				}
				if (!$updated) {
					for ($i = 1; $i <= 3; $i++) {
						if (!isset($acc->data['potion_type' . $i]) || $acc->data['potion_type' . $i] == 0) {
							$acc->data['potion_type' . $i] = 15;
							$acc->data['potion_dur' . $i] = $currentTime + $threeDays;
							$db->prepare("UPDATE players SET potion_type{$i} = 15, potion_dur{$i} = :dur WHERE ID = :pid")->execute([':dur' => $acc->data['potion_dur' . $i], ':pid' => $acc->data['ID']]);
							$updated = true;
							break;
						}
					}
				}
				if (!$updated) {
					exit('&Error:Du hast keine platz mehr frei im TrÃ¤nke Slot <br><br>You have no more space free in the potion slot');
				}
				break;
			case 26: # Intigilgentz Potion
				// Dauer in Sekunden fÃ¼r 3 Tage
				$threeDays = 3 * 24 * 3600;
				$currentTime = time();
				$updated = false;
				for ($i = 1; $i <= 3; $i++) {
					if (isset($acc->data['potion_type' . $i]) && $acc->data['potion_type' . $i] == 13) {
						if ($acc->data['potion_dur' . $i] > $currentTime) {
							$acc->data['potion_dur' . $i] += $threeDays;
						} else {
							$acc->data['potion_dur' . $i] = $currentTime + $threeDays;
						}
						$db->prepare("UPDATE players SET potion_dur{$i} = :dur WHERE ID = :pid")->execute([':dur' => $acc->data['potion_dur' . $i], ':pid' => $acc->data['ID']]);
						$updated = true;
						break;
					}
				}
				if (!$updated) {
					for ($i = 1; $i <= 3; $i++) {
						if (!isset($acc->data['potion_type' . $i]) || $acc->data['potion_type' . $i] == 0) {
							$acc->data['potion_type' . $i] = 13;
							$acc->data['potion_dur' . $i] = $currentTime + $threeDays;
							$db->prepare("UPDATE players SET potion_type{$i} = 13, potion_dur{$i} = :dur WHERE ID = :pid")->execute([':dur' => $acc->data['potion_dur' . $i], ':pid' => $acc->data['ID']]);
							$updated = true;
							break;
						}
					}
				}
				if (!$updated) {
					exit('&Error:Du hast keine platz mehr frei im TrÃ¤nke Slot <br><br>You have no more space free in the potion slot');
				}
				break;
			case 24: # StÃ¤rke Potion
				// Dauer in Sekunden fÃ¼r 3 Tage
				$threeDays = 3 * 24 * 3600;
				$currentTime = time();
				$updated = false;
				for ($i = 1; $i <= 3; $i++) {
					if (isset($acc->data['potion_type' . $i]) && $acc->data['potion_type' . $i] == 11) {
						if ($acc->data['potion_dur' . $i] > $currentTime) {
							$acc->data['potion_dur' . $i] += $threeDays;
						} else {
							$acc->data['potion_dur' . $i] = $currentTime + $threeDays;
						}
						$db->prepare("UPDATE players SET potion_dur{$i} = :dur WHERE ID = :pid")->execute([':dur' => $acc->data['potion_dur' . $i], ':pid' => $acc->data['ID']]);
						$updated = true;
						break;
					}
				}
				if (!$updated) {
					for ($i = 1; $i <= 3; $i++) {
						if (!isset($acc->data['potion_type' . $i]) || $acc->data['potion_type' . $i] == 0) {
							$acc->data['potion_type' . $i] = 11;
							$acc->data['potion_dur' . $i] = $currentTime + $threeDays;
							$db->prepare("UPDATE players SET potion_type{$i} = 11, potion_dur{$i} = :dur WHERE ID = :pid")->execute([':dur' => $acc->data['potion_dur' . $i], ':pid' => $acc->data['ID']]);
							$updated = true;
							break;
						}
					}
				}
				if (!$updated) {
					exit('&Error:Du hast keine platz mehr frei im TrÃ¤nke Slot <br><br>You have no more space free in the potion slot');
				}
				break;
			case 25: # StÃ¤rke Potion
				// Dauer in Sekunden fÃ¼r 3 Tage
				$threeDays = 3 * 24 * 3600;
				$currentTime = time();
				$updated = false;
				for ($i = 1; $i <= 3; $i++) {
					if (isset($acc->data['potion_type' . $i]) && $acc->data['potion_type' . $i] == 12) {
						if ($acc->data['potion_dur' . $i] > $currentTime) {
							$acc->data['potion_dur' . $i] += $threeDays;
						} else {
							$acc->data['potion_dur' . $i] = $currentTime + $threeDays;
						}
						$db->prepare("UPDATE players SET potion_dur{$i} = :dur WHERE ID = :pid")->execute([':dur' => $acc->data['potion_dur' . $i], ':pid' => $acc->data['ID']]);
						$updated = true;
						break;
					}
				}
				if (!$updated) {
					for ($i = 1; $i <= 3; $i++) {
						if (!isset($acc->data['potion_type' . $i]) || $acc->data['potion_type' . $i] == 0) {
							$acc->data['potion_type' . $i] = 12;
							$acc->data['potion_dur' . $i] = $currentTime + $threeDays;
							$db->prepare("UPDATE players SET potion_type{$i} = 12, potion_dur{$i} = :dur WHERE ID = :pid")->execute([':dur' => $acc->data['potion_dur' . $i], ':pid' => $acc->data['ID']]);
							$updated = true;
							break;
						}
					}
				}
				if (!$updated) {
					exit('&Error:Du hast keine platz mehr frei im TrÃ¤nke Slot <br><br>You have no more space free in the potion slot');
				}
				break;
		}
		$db->prepare("UPDATE players SET calenderDay = :d, calenderNext = :n WHERE ID = :pid")->execute([':d' => $acc->data['calenderDay'], ':n' => $acc->data['calenderNext'], ':pid' => $acc->data['ID']]);
		$result = "";
		foreach (CAL as $pair) {
			$result .= $pair[0] . "/" . $pair[1] . "/";
		}
		$ret[] = 'calenderinfo:' . rtrim($result, "/");
		$ret[] = 'calenderreward.r:' . $id . '/' . $val;
		$ret[] = 'ownplayersave.playerSave:' . $acc->getPlayerSave();
		$ret[] = 'Success:';
		break;
}


// Datenbankverbindung herstellen (ersetze die Platzhalter durch deine eigenen Daten)
// irgendwo als helper (z.B. in misc.php) oder direkt im req.php:
// ══════════════════════════════════════════════════════════════════════════════════
// ARENA — "Fights for XP today: %1/%2" SAYACI  (Faz 10 · N4a → ÇÖZÜLDÜ, D-78)
// ══════════════════════════════════════════════════════════════════════════════════
// Buradaki AYRI ANAHTAR emisyonu KALDIRILDI. Sayac `playersaveDataType` DTO'sunun bir
// alani ve DTO tel uzerinde SADECE `ownplayersave.playerSave:` dizisiyle tasiniyor:
//   [MessageOrder(30, 31, 1)] → playerSave[7]'in YUKSEK 16 biti.
// Uygulama: sf/account.php → getPlayerSave() içindeki `$ret[7]`.
// ⛔ Ayri anahtar (`pvpbattlewithexpcount:`) ETKISIZ; `ownplayersave*` anahtarina
//    ekleme yapmak ise OYUNA GIRISI BOZUYOR (D-69/D-76). Buraya kod EKLEMEYIN.

$out = join("&", $ret);

// /uf trigger pickup from chat.php
if (isset($playerID)) {
	$uf_trigger_file = "tmp/uf_" . $playerID . ".txt";
	if (file_exists($uf_trigger_file)) {
		$custom_uf = file_get_contents($uf_trigger_file);
		if (!empty($custom_uf)) {
			$custom_uf = Account::filterUnlockFeatureSignalForPlayer((int) $playerID, (string) $custom_uf);
			if ($custom_uf !== '') {
				$out .= "&unlockfeature:" . $custom_uf;
			}
		}
		unlink($uf_trigger_file);
	}
}

// if (strpos($out, "unlockfeature") !== false) {
//     file_put_contents("debug_packet.log", date('Y-m-d H:i:s') . " FINAL PACKET: " . $out . PHP_EOL, FILE_APPEND);
// }

$__sfAcInitialOutcome = (strpos($out, '&Error:') !== false || strpos($out, '&error:') !== false) ? 'error' : 'ok';
$__sfAcBlocked = sf_ac_finish_request($db, $__sfAcInitialOutcome);
if ($__sfAcBlocked) {
	$out = '&Error:invalid economy change; progress was restored and the attempt was logged';
}

sf_finish_request_trace([
	'completed_via' => 'main_exit',
	'status' => $__sfAcBlocked || $__sfAcInitialOutcome === 'error' ? 'error' : 'ok',
	'response' => $out
]);

echo $out;
?>
