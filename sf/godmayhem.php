<?php
/**
 * sf/godmayhem.php — GOD MAYHEM çekirdeği (ROADMAP Web Shop md.6)
 *
 * NEDEN sf/ altında: web shop sayfası VE (3. aşamada) oyun tarafı `req.php`
 * aynı hesabı kullanacak. Bonus değerleri iki yerde ayrı hesaplanırsa kaçınılmaz
 * olarak sapar — tek kaynak burası.
 *
 * ⚠️ PUAN BAKİYESİ TUTULMAZ. Kazanılan puan her seferinde ömür-boyu sayaçlardan
 *    YENİDEN hesaplanır (`gm_earned_points`), harcanan ise `god_mayhem.spent_points`
 *    ile takip edilir. Bakiye = kazanılan − harcanan. Böylece bir yerde bakiye
 *    güncellemesi atlanırsa sistem tutarsızlaşmaz.
 */

declare(strict_types=1);

require_once __DIR__ . '/contributions.php';   // gm_earned_points() bağış toplamı buradan
require_once __DIR__ . '/godmayhem_systems.php'; // Favor/contracts/doctrine/relic/trials (izole)

if (!function_exists('gm_config')) {

function gm_config(): array
{
	static $conf = null;
	if ($conf === null) {
		$conf = require __DIR__ . '/../shop/godmayhem.config.php';
		// ★ 2026-12: Mystic values changed in Admin → Game Settings.
		require_once __DIR__ . '/live_settings.php';
		$conf = sf_mystic_config_apply($conf);
	}
	return $conf;
}

function gm_schema(PDO $db): void
{
	/* `CREATE TABLE IF NOT EXISTS` bile MySQL'de aktif transaction'i ortuk
	 * commit eder. gm_bonus() bir savas simulasyonunun icinden cagrilabildigi icin
	 * schema DDL'sini her bonus okumasinda tekrarlamak lonca savasi gibi atomik
	 * akislari yarida birakiyordu. Istek basina yalniz ilk cagrida dene. */
	static $attempted = false;
	if ($attempted) return;
	$attempted = true;
	try {
		$db->exec("CREATE TABLE IF NOT EXISTS god_mayhem (
			player_id INT UNSIGNED NOT NULL PRIMARY KEY,
			god_id INT NOT NULL DEFAULT 0,
			spent_points INT NOT NULL DEFAULT 0,
			joined_at BIGINT NOT NULL DEFAULT 0,
			last_upgrade_at BIGINT NOT NULL DEFAULT 0,
			KEY idx_god (god_id)
		) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
		$db->exec("CREATE TABLE IF NOT EXISTS god_mayhem_upgrades (
			player_id INT UNSIGNED NOT NULL,
			upgrade_key VARCHAR(32) NOT NULL,
			level INT NOT NULL DEFAULT 0,
			PRIMARY KEY (player_id, upgrade_key)
		) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
	} catch (Throwable $e) {
		// Zaten varsa sorun değil.
	}
}

/** Bir upgrade'in maksimum seviyesi (tavan / seviye başına). */
function gm_max_level(array $u): int
{
	$per = (float) $u['per_level'];
	if ($per <= 0) return 0;
	return (int) floor((float) $u['max'] / $per);
}

/**
 * Devotion kaynaklarini tek tek verir. UI bu dokumu gosterir; toplam puan da
 * ayni kaynaktan hesaplandigi icin ekranda yazan ile harcanabilen sapmaz.
 * Yalnizca DB'de gercekten tutulan omur-boyu sayaclar kullanilir.
 *
 * @return array{quests:float,fights:float,fortress:float,honor:float,level:float,contributions:float,shop_gold:float,total:int}
 */
function gm_earned_breakdown(PDO $db, array $player): array
{
	$conf = gm_config();
	$w    = $conf['earn'];
	$pid  = (int) $player['ID'];

	/* ★ MYSTIC LEVEL (2026-12): puanın TEK kaynağı Mystic XP. Eski sayaç/bağış
	   kaynakları bu modda sayılmaz (kullanıcı kararı). */
	if (function_exists('mystic_enabled') && mystic_enabled()) {
		$m = (float) mystic_earned_points($db, $pid);
		return ['mystic' => $m, 'total' => (int) floor($m)];
	}

	$div = static fn($val, $per) => ($per > 0 ? ((float) $val / (float) $per) : 0.0);
	$parts = [
		'quests'        => $div((int) ($player['questsdone']  ?? 0), $w['per_quest']),
		'fights'        => $div((int) ($player['fightswon']   ?? 0), $w['per_fight_won']),
		'fortress'      => $div((int) ($player['fortresswon'] ?? 0), $w['per_fortress_won']),
		'honor'         => $div(max(0, (int) ($player['maxhonor'] ?? 0)), $w['per_maxhonor']),
		'level'         => $div((int) ($player['lvl'] ?? 0), $w['per_level']),
		'contributions' => 0.0,
		'shop_gold'     => 0.0,
		'system_rewards'=> 0.0,
	];

	// Onaylanmış gerçek bağış (teslim edilmemiş sipariş SAYILMAZ).
	// ⚠️ Hediye kartı (Rewarble) ödemeleri `shop_orders`'ta granted olmaz; yalnız o
	//    tabloya bakan eski sorgu onları puanlamıyordu. Tek kaynak: sf/contributions.php
	$parts['contributions'] = $div(sf_contrib_total($db, $pid), $w['per_eur_donated']);

	// Web shop aktivitesi — şimdilik satın alınan altın (shop_res_daily gün gün birikir).
	try {
		$q = $db->prepare("SELECT COALESCE(SUM(total),0) t FROM shop_res_daily
		                   WHERE player_id = :p AND resource = 'gold'");
		$q->execute([':p' => $pid]);
		$parts['shop_gold'] = $div((float) $q->fetch(PDO::FETCH_ASSOC)['t'], $w['per_shop_gold']);
	} catch (Throwable $e) { /* tablo yoksa 0 */ }

	// Kontrat ve sezon odulleri kalici Devotion kaynagidir. Ayri tabloda tutulur;
	// tablo henuz kurulmamissa eski hesap birebir 0 ile devam eder.
	$parts['system_rewards'] = (float) gm_system_bonus_devotion($db, $pid);

	$parts['total'] = (int) floor(array_sum($parts));
	return $parts;
}

function gm_earned_points(PDO $db, array $player): int
{
	return (int) gm_earned_breakdown($db, $player)['total'];
}

/** Oyuncunun God Mayhem satırı (yoksa varsayılan). */
function gm_state(PDO $db, int $pid): array
{
	gm_schema($db);
	try {
		$q = $db->prepare('SELECT * FROM god_mayhem WHERE player_id = :p');
		$q->execute([':p' => $pid]);
		$row = $q->fetch(PDO::FETCH_ASSOC);
		if ($row) return $row;
	} catch (Throwable $e) { /* düş */ }
	return ['player_id' => $pid, 'god_id' => 0, 'spent_points' => 0, 'joined_at' => 0, 'last_upgrade_at' => 0];
}

/** @return array<string,int> upgrade_key => level */
function gm_upgrades(PDO $db, int $pid): array
{
	gm_schema($db);
	$out = [];
	try {
		$q = $db->prepare('SELECT upgrade_key, level FROM god_mayhem_upgrades WHERE player_id = :p');
		$q->execute([':p' => $pid]);
		foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) $out[(string) $r['upgrade_key']] = (int) $r['level'];
	} catch (Throwable $e) { /* boş */ }
	return $out;
}

/** POST islemleri icin ssid + sunucu salt'ina bagli, action-scope CSRF jetonu. */
function gm_csrf_token(int $pid, string $action): string
{
	$ssid   = (string) ($_COOKIE['ssid'] ?? ($GLOBALS['ssid'] ?? ''));
	$secret = (string) ($GLOBALS['cpSalt'] ?? ($GLOBALS['passSalt'] ?? ''));
	if ($pid <= 0 || $action === '' || $ssid === '' || $secret === '') return '';
	$key = hash('sha256', $secret . '|' . $ssid, true);
	return hash_hmac('sha256', 'godmayhem|' . $pid . '|' . $action, $key);
}

function gm_csrf_ok(int $pid, string $action, string $token): bool
{
	$expected = gm_csrf_token($pid, $action);
	return $expected !== '' && $token !== '' && hash_equals($expected, $token);
}

/** Eski satirlarda last_upgrade_at=0 ise tanriya katilma zamani sadakat baslangicidir. */
function gm_loyalty_anchor(array $state): int
{
	$last = (int) ($state['last_upgrade_at'] ?? 0);
	return $last > 0 ? $last : (int) ($state['joined_at'] ?? 0);
}

function gm_worship_day_start(?int $now = null): int
{
	$now = $now ?? time();
	return strtotime(date('Y-m-d 00:00:00', $now));
}

function gm_can_worship(array $state, ?int $now = null): bool
{
	return (int) ($state['god_id'] ?? 0) > 0
		&& gm_loyalty_anchor($state) < gm_worship_day_start($now);
}

/**
 * Sadakat çarpanı. Kullanıcı: "bir gün bile tapınmayı bırakan oyuncunun
 * buff'ları yüzdesel düşer."
 * @return array{pct:int,idle_days:int,lapsed:bool}
 */
function gm_loyalty(int $lastUpgradeAt, ?int $now = null): array
{
	$conf = gm_config()['loyalty'];
	$now  = $now ?? time();

	if ($lastUpgradeAt <= 0) {
		return ['pct' => 100, 'idle_days' => 0, 'lapsed' => false];
	}
	$idle = (int) floor(($now - $lastUpgradeAt) / 86400);
	$over = $idle - (int) $conf['grace_days'];
	if ($over <= 0) {
		return ['pct' => 100, 'idle_days' => max(0, $idle), 'lapsed' => false];
	}
	$pct = 100 - ($over * (int) $conf['decay_per_day']);
	$pct = max((int) $conf['floor_pct'], $pct);
	return ['pct' => $pct, 'idle_days' => $idle, 'lapsed' => true];
}

/**
 * "En Guclu Tanri" — takipçilerinin yatirdigi TOPLAM Devotion en yuksek olan.
 * Ham level toplami kullanilmaz: 1 puanlik 100 level, 200 puanlik tek leveli
 * siyasi olarak ezmemeli. Sonuc request boyunca cache'lenir.
 * @return array{god_id:int,score:int}|null
 */
function gm_strongest_god(PDO $db): ?array
{
	gm_schema($db);
	$cacheKey = spl_object_id($db);
	if (isset($GLOBALS['__gm_strongest_cache'])
		&& array_key_exists($cacheKey, $GLOBALS['__gm_strongest_cache'])) {
		return $GLOBALS['__gm_strongest_cache'][$cacheKey];
	}
	$result = null;
	try {
		$q = $db->query('SELECT god_id, COALESCE(SUM(spent_points),0) AS score
		                 FROM god_mayhem WHERE god_id > 0
		                 GROUP BY god_id ORDER BY score DESC, god_id ASC LIMIT 1');
		$row = $q->fetch(PDO::FETCH_ASSOC);
		if ($row && (int) $row['score'] > 0) {
			$result = ['god_id' => (int) $row['god_id'], 'score' => (int) $row['score']];
		}
	} catch (Throwable $e) { /* düş */ }
	$GLOBALS['__gm_strongest_cache'][$cacheKey] = $result;
	return $result;
}

/**
 * Bir upgrade'in oyuncu için GEÇERLİ değeri (sadakat + en güçlü tanrı bonusu dahil).
 * Oyun ve webshop ayni hesabi kullanir.
 */
function gm_effective_value(string $key, int $level, int $loyaltyPct, bool $followsStrongest): float
{
	$conf = gm_config();
	if (!isset($conf['upgrades'][$key]) || $level <= 0) return 0.0;

	$u    = $conf['upgrades'][$key];
	$base = min((float) $u['max'], $level * (float) $u['per_level']);
	$val  = $base * ($loyaltyPct / 100);
	if ($followsStrongest) {
		$val *= 1 + ((float) $conf['strongest_god_bonus_pct'] / 100);
	}
	// Config'deki `max` oyuncuya verilen gercek tavandir; fraksiyon bonusu da asamaz.
	return min((float) $u['max'], max(0.0, $val));
}

/**
 * Kalici tanri secimi. Oyuncu satiri transaction icinde kilitlenir; iki eszamanli
 * secimden yalniz ilki kazanir ve ikinci istek gercekte secilen tanriyi doner.
 * @return array{ok:bool,code:string,god_id:int}
 */
function gm_choose_god(PDO $db, int $pid, int $godId, ?int $now = null): array
{
	$conf = gm_config();
	if ($pid <= 0 || !isset($conf['gods'][$godId])) {
		return ['ok' => false, 'code' => 'invalid', 'god_id' => 0];
	}
	gm_schema($db);
	$now = $now ?? time();
	try {
		$db->beginTransaction();
		$db->prepare('INSERT INTO god_mayhem (player_id, god_id, spent_points, joined_at, last_upgrade_at)
		              VALUES (:p, 0, 0, 0, 0)
		              ON DUPLICATE KEY UPDATE player_id = player_id')->execute([':p' => $pid]);
		$q = $db->prepare('SELECT god_id FROM god_mayhem WHERE player_id = :p FOR UPDATE');
		$q->execute([':p' => $pid]);
		$current = (int) $q->fetchColumn();
		if ($current > 0) {
			$db->rollBack();
			return ['ok' => false, 'code' => 'already_chosen', 'god_id' => $current];
		}
		$u = $db->prepare('UPDATE god_mayhem
		                   SET god_id = :g, joined_at = :t, last_upgrade_at = :t2
		                   WHERE player_id = :p AND god_id = 0');
		$u->execute([':g' => $godId, ':t' => $now, ':t2' => $now, ':p' => $pid]);
		if ($u->rowCount() !== 1) throw new RuntimeException('god choice race');
		$db->commit();
		gm_flush_cache($pid);
		return ['ok' => true, 'code' => 'chosen', 'god_id' => $godId];
	} catch (Throwable $e) {
		if ($db->inTransaction()) $db->rollBack();
		return ['ok' => false, 'code' => 'failed', 'god_id' => 0];
	}
}

/**
 * Upgrade satin alimini oyuncu satiri kilidi altinda yapar. Seviye ve harcama
 * ayni transaction'dadir; max-1 seviyesine gelen iki istek iki kez puan dusuremez.
 * @return array{ok:bool,code:string,level:int,cost:int,available:int}
 */
function gm_buy_upgrade(PDO $db, array $player, string $key, ?int $now = null): array
{
	$pid  = (int) ($player['ID'] ?? 0);
	$conf = gm_config();
	if ($pid <= 0 || !isset($conf['upgrades'][$key])) {
		return ['ok' => false, 'code' => 'unknown', 'level' => 0, 'cost' => 0, 'available' => 0];
	}
	gm_schema($db);
	$earned = gm_earned_points($db, $player);
	$u      = $conf['upgrades'][$key];
	$maxL   = gm_max_level($u);
	$cost   = (int) $u['cost'];
	$now    = $now ?? time();
	try {
		$db->beginTransaction();
		$s = $db->prepare('SELECT god_id, spent_points FROM god_mayhem WHERE player_id = :p FOR UPDATE');
		$s->execute([':p' => $pid]);
		$state = $s->fetch(PDO::FETCH_ASSOC);
		$mysticMode = function_exists('mystic_enabled') && mystic_enabled();
		if (!$state || (!$mysticMode && (int) $state['god_id'] <= 0)) {
			$db->rollBack();
			return ['ok' => false, 'code' => 'no_god', 'level' => 0, 'cost' => $cost, 'available' => 0];
		}
		$available = $earned - (int) $state['spent_points'];
		$l = $db->prepare('SELECT level FROM god_mayhem_upgrades
		                   WHERE player_id = :p AND upgrade_key = :k FOR UPDATE');
		$l->execute([':p' => $pid, ':k' => $key]);
		$row = $l->fetch(PDO::FETCH_ASSOC);
		$cur = $row ? (int) $row['level'] : 0;
		if ($cur >= $maxL) {
			$db->rollBack();
			return ['ok' => false, 'code' => 'max', 'level' => $cur, 'cost' => $cost, 'available' => $available];
		}
		if ($available < $cost) {
			$db->rollBack();
			return ['ok' => false, 'code' => 'not_enough', 'level' => $cur, 'cost' => $cost, 'available' => $available];
		}
		if ($row) {
			$levelWrite = $db->prepare('UPDATE god_mayhem_upgrades SET level = level + 1
			                            WHERE player_id = :p AND upgrade_key = :k AND level < ' . (int) $maxL);
			$levelWrite->execute([':p' => $pid, ':k' => $key]);
		} else {
			$levelWrite = $db->prepare('INSERT INTO god_mayhem_upgrades (player_id, upgrade_key, level)
			                            VALUES (:p, :k, 1)');
			$levelWrite->execute([':p' => $pid, ':k' => $key]);
		}
		if ($levelWrite->rowCount() !== 1) throw new RuntimeException('upgrade level race');
		$sp = $db->prepare('UPDATE god_mayhem
		                    SET spent_points = spent_points + :c, last_upgrade_at = :t
		                    WHERE player_id = :p AND spent_points + :c2 <= :earned');
		$sp->execute([':c' => $cost, ':t' => $now, ':p' => $pid, ':c2' => $cost, ':earned' => $earned]);
		if ($sp->rowCount() !== 1) throw new RuntimeException('devotion debit race');
		$db->commit();
		gm_flush_cache($pid);
		return ['ok' => true, 'code' => 'bought', 'level' => $cur + 1, 'cost' => $cost, 'available' => $available - $cost];
	} catch (Throwable $e) {
		if ($db->inTransaction()) $db->rollBack();
		return ['ok' => false, 'code' => 'failed', 'level' => 0, 'cost' => $cost, 'available' => 0];
	}
}

/** Gunluk ibadet, upgrade alma zorunlulugu olmadan sadakati yeniler. */
function gm_worship(PDO $db, int $pid, ?int $now = null): array
{
	gm_schema($db);
	gm_system_schema($db);
	$now = $now ?? time();
	try {
		$db->beginTransaction();
		$q = $db->prepare('SELECT * FROM god_mayhem WHERE player_id = :p FOR UPDATE');
		$q->execute([':p' => $pid]);
		$state = $q->fetch(PDO::FETCH_ASSOC);
		if (!$state || (int) $state['god_id'] <= 0) {
			$db->rollBack();
			return ['ok' => false, 'code' => 'no_god'];
		}
		if (!gm_can_worship($state, $now)) {
			$db->rollBack();
			return ['ok' => false, 'code' => 'already'];
		}
		$u = $db->prepare('UPDATE god_mayhem SET last_upgrade_at = :t WHERE player_id = :p');
		$u->execute([':t' => $now, ':p' => $pid]);
		if ($u->rowCount() !== 1) throw new RuntimeException('worship update failed');
		$reward = gm_system_award_worship_locked($db, $pid, (int) $state['god_id'], $now);
		$db->commit();
		gm_flush_cache($pid);
		return ['ok' => true, 'code' => 'renewed', 'reward' => $reward];
	} catch (Throwable $e) {
		if ($db->inTransaction()) $db->rollBack();
		return ['ok' => false, 'code' => 'failed'];
	}
}

/**
 * ★ OYUN TARAFI GİRİŞ NOKTASI — istek başına BİR KEZ hesaplar, sonra önbellekten verir.
 *
 * NEDEN önbellek: `gm_player_bonuses()` 3-4 sorgu atıyor. Dövüş/quest gibi sık çağrılan
 * yollarda her seferinde çalışırsa istek başına onlarca gereksiz sorgu olur.
 * Önbellek oyuncu ID'sine göre; aynı istekte iki farklı oyuncu (ör. rakip) da doğru çalışır.
 */
function gm_bonus(array $player, string $key): float
{
	$pid = (int) ($player['ID'] ?? 0);
	if ($pid <= 0) return 0.0;
	if (!isset($GLOBALS['__gm_cache'][$pid])) {
		$db = $GLOBALS['db'] ?? null;
		$GLOBALS['__gm_cache'][$pid] = ($db instanceof PDO) ? gm_player_bonuses($db, $player) : [];
	}
	$v = (float) ($GLOBALS['__gm_cache'][$pid][$key] ?? 0.0);
	/* ★ 2026-12 GUILD CAMP: the guild's building bonus is added to the same keys,
	   so every place that already uses these Mystic bonuses gets it too
	   (guard duty, Arena Manager, base attributes, fight damage). */
	static $campKeys = ['cityguard_gold' => 1, 'arena_money' => 1, 'base_stats' => 1, 'damage' => 1];
	if (isset($campKeys[$key])) {
		if (!function_exists('sf_camp_bonus')) require_once __DIR__ . '/guild_camp.php';
		$v += sf_camp_bonus($player, $key);
	}
	/* ★ LEGENDARY SETS: fight damage % for wearing several pieces of one set.
	   (Set attributes % are applied in Player::getPercentStatMultiplier.) */
	if ($key === 'damage') {
		if (!function_exists('sf_sets_player_bonus')) require_once __DIR__ . '/item_sets.php';
		$v += sf_sets_player_bonus($player, 'damage');
	}
	/* ★ TERRITORY WAR: bonuses of the regions the player's guild owns (sf/territory.php). */
	static $terrKeys = null;
	if ($terrKeys === null) {
		if (!function_exists('sf_terr_keys')) require_once __DIR__ . '/territory.php';
		$terrKeys = sf_terr_keys();
	}
	if (isset($terrKeys[$key])) $v += sf_terr_bonus($player, $key);
	return $v;
}

/** Yüzde bonusunu ÇARPAN olarak verir: %25 → 1.25. Bonus yoksa tam olarak 1.0. */
function gm_mult(array $player, string $key): float
{
	$mult = 1.0 + (gm_bonus($player, $key) / 100.0);

	/* ★ ALTIN BOOST (ROADMAP F-1, sf/boost.php). gm_mult zaten TÜM ödül noktalarında
	   çağrıldığı için boost buradan akar — çekirdek ödül kodlarına dokunmaya gerek yok.
	   Yalnız ALTIN anahtarları eşlenir (sf_boost_kind_for_gm_key); XP anahtarları
	   BİLEREK dışarıda, çünkü XP boost'u addExp()'te uygulanıyor (çifte çarpma olmaz).
	   Boost yoksa çarpan 1.0 → davranış birebir eskisi gibi. */
	if (function_exists('sf_boost_kind_for_gm_key')) {
		$kind = sf_boost_kind_for_gm_key($key);
		if ($kind !== null) {
			$mult *= sf_boost_mult($player, $kind);
		}
	}

	/* ★ PREMIUM AYRICALIKLARI (liste md.21, sf/premium.php). Boost ile AYNI
	   gerekçe: gm_mult zaten tüm ödül noktalarında çağrılıyor, premium de
	   buradan akar → çekirdek ödül kodlarına dokunulmuyor.
	   ⚠️ Anahtar bazlı olması ŞART: kullanıcı meyhanede %100, zindanda %25
	      istedi. `addExp()` XP'nin nereden geldiğini bilmediği için orada
	      ayrılamazdı — bkz. sf/premium.php'deki uzun not.
	   Premium yoksa çarpan tam 1.0 → davranış birebir eskisi gibi. */
	if (function_exists('sf_premium_mult')) {
		$mult *= sf_premium_mult($player, $key);
	}

	return $mult;
}

/** Önbelleği düşür (bir upgrade satın alındıktan sonra aynı istekte gerekirse). */
function gm_flush_cache(?int $pid = null): void
{
	// Bir upgrade harcamasi global tanri siralamasini da degistirebilir.
	unset($GLOBALS['__gm_strongest_cache']);
	if ($pid === null) { unset($GLOBALS['__gm_cache']); return; }
	unset($GLOBALS['__gm_cache'][$pid]);
}

/** Oyuncunun tüm geçerli bonusları — oyun tarafı için tek çağrı. @return array<string,float> */
function gm_player_bonuses(PDO $db, array $player): array
{
	$pid   = (int) $player['ID'];

	/* ★ MYSTIC LEVEL: tanrı şartı, sadakat düşüşü, en-güçlü-tanrı çarpanı ve
	   doctrine/relic etkileri YOK — yalnız satın alınan seviyeler, config tavanında. */
	if (function_exists('mystic_enabled') && mystic_enabled()) {
		$out = [];
		foreach (gm_upgrades($db, $pid) as $key => $lvl) {
			$v = gm_effective_value($key, (int) $lvl, 100, false);
			if ($v > 0) $out[$key] = $v;
		}
		return $out;
	}

	$state = gm_state($db, $pid);
	if ((int) $state['god_id'] <= 0) return [];

	$loy       = gm_loyalty(gm_loyalty_anchor($state));
	$strongest = gm_strongest_god($db);
	$follows   = $strongest !== null && (int) $strongest['god_id'] === (int) $state['god_id'];

	$out = [];
	foreach (gm_upgrades($db, $pid) as $key => $lvl) {
		$v = gm_effective_value($key, $lvl, $loy['pct'], $follows);
		if ($v > 0) $out[$key] = $v;
	}

	/* Doctrine ve relic etkileri ayni 26 bagli anahtardan akar. Pozitif yeni
	 * etkiler sadakat/en-guclu carpani alir; relic cezasi sabit kalir. Nihai deger
	 * her durumda mevcut config tavaninda kalir. */
	$system = gm_system_bonus_values($db, $pid, (int) $state['god_id']);
	$positiveMultiplier = ((int) $loy['pct'] / 100.0)
		* ($follows ? (1.0 + ((float) gm_config()['strongest_god_bonus_pct'] / 100.0)) : 1.0);
	foreach ($system['positive'] as $key => $value) {
		if (!isset(gm_config()['upgrades'][$key])) continue;
		$out[$key] = ($out[$key] ?? 0.0) + ((float) $value * $positiveMultiplier);
	}
	foreach ($system['negative'] as $key => $value) {
		if (!isset(gm_config()['upgrades'][$key])) continue;
		$out[$key] = ($out[$key] ?? 0.0) + (float) $value;
	}
	foreach ($out as $key => $value) {
		$max = (float) (gm_config()['upgrades'][$key]['max'] ?? 0);
		$out[$key] = min($max, max(0.0, (float) $value));
		if ($out[$key] <= 0.0) unset($out[$key]);
	}
	return $out;
}

}

// Mystic Level motoru (puan kaynağı + toplu yükseltme + reset). Karşılıklı require_once güvenli.
require_once __DIR__ . '/mystic.php';
