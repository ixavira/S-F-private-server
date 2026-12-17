<?php
/**
 * sf/mystic.php — MYSTIC LEVEL motoru (2026-12)
 *
 * NE: God Mayhem'in oyuncuya görünen yeni yüzü. Bonus tablosu, `god_mayhem_upgrades`
 *     ve oyun içi 26 bağlantı (`gm_mult` / `gm_bonus`) AYNEN kullanılır; burada
 *     yalnız PUAN KAYNAĞI (Mystic XP) ve yeni işlemler (toplu yükseltme, reset) var.
 *
 * Schema initialization runs before gameplay or web transactions.
 *   god_mayhem.mystic_exp   BIGINT UNSIGNED  — ömür boyu Mystic XP
 *   god_mayhem.mystic_level INT UNSIGNED     — floor(mystic_exp / xp_per_level) (görüntü/sıralama)
 *   god_mayhem.reset_count  INT UNSIGNED
 *   mystic_log                                — her yükseltme / reset / admin düzeltmesi
 *
 * PUAN = floor(mystic_exp / xp_per_level) × points_per_level − spent_points
 *   Ayrı bir bakiye tutulmaz (God Mayhem'in aynı ilkesi): kazanılan her seferinde
 *   XP'den yeniden hesaplanır, harcanan `spent_points`te durur.
 */

declare(strict_types=1);

require_once __DIR__ . '/godmayhem.php';

if (!function_exists('mystic_conf')) {

/** @return array{enabled:bool,unlock_level:int,xp_per_level:int,points_per_level:int,reset_cost_mush:int,max_batch_levels:int} */
function mystic_conf(): array
{
	$m = (array) (gm_config()['mystic'] ?? []);
	return [
		'enabled'          => (bool) ($m['enabled'] ?? false),
		'unlock_level'     => max(1, (int) ($m['unlock_level'] ?? 393)),
		'xp_per_level'     => max(1, (int) ($m['xp_per_level'] ?? 1500000000)),
		'points_per_level' => max(0, (int) ($m['points_per_level'] ?? 1)),
		'reset_cost_mush'  => max(0, (int) ($m['reset_cost_mush'] ?? 500)),
		'max_batch_levels' => max(1, (int) ($m['max_batch_levels'] ?? 1000)),
	];
}

function mystic_enabled(): bool
{
	return mystic_conf()['enabled'];
}

/** Initialize outside transactions. Schema changes implicitly commit in MySQL. */
function mystic_schema(PDO $db): void
{
	static $done = [];
	$k = spl_object_id($db);
	if (isset($done[$k])) return;
	if ($db->inTransaction()) throw new LogicException('Mystic schema requires an idle connection.');
	gm_schema($db);
	try {
		$q = $db->query("SELECT COLUMN_NAME FROM information_schema.COLUMNS
		                 WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'god_mayhem'");
		$have = array_flip(array_map('strval', $q->fetchAll(PDO::FETCH_COLUMN)));
		$add = [];
		if (!isset($have['mystic_exp']))   $add[] = 'ADD COLUMN mystic_exp BIGINT UNSIGNED NOT NULL DEFAULT 0';
		if (!isset($have['mystic_level'])) $add[] = 'ADD COLUMN mystic_level INT UNSIGNED NOT NULL DEFAULT 0';
		if (!isset($have['reset_count']))  $add[] = 'ADD COLUMN reset_count INT UNSIGNED NOT NULL DEFAULT 0';
		if ($add) $db->exec('ALTER TABLE god_mayhem ' . implode(', ', $add));
		if (!$db->query("SHOW INDEX FROM god_mayhem WHERE Key_name = 'idx_mystic_level'")->fetch()) {
			$db->exec('ALTER TABLE god_mayhem ADD KEY idx_mystic_level (mystic_level)');
		}
		$db->exec("CREATE TABLE IF NOT EXISTS mystic_log (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
			player_id INT UNSIGNED NOT NULL,
			action VARCHAR(16) NOT NULL,
			detail VARCHAR(500) NOT NULL DEFAULT '',
			points INT NOT NULL DEFAULT 0,
			mush INT NOT NULL DEFAULT 0,
			actor_id INT UNSIGNED NOT NULL DEFAULT 0,
			created_at BIGINT NOT NULL DEFAULT 0,
			KEY idx_player (player_id, created_at)
		) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
		$done[$k] = true;
	} catch (Throwable $e) {
		if (function_exists('sf_log_game_event')) sf_log_game_event('mystic.schema_failed', ['error' => $e->getMessage()]);
		throw $e;
	}
}

/** @return array{exp:int,level:int,spent:int,reset_count:int} */
function mystic_state(PDO $db, int $pid): array
{
	$out = ['exp' => 0, 'level' => 0, 'spent' => 0, 'reset_count' => 0];
	if ($pid <= 0) return $out;
	try {
		$q = $db->prepare('SELECT mystic_exp, spent_points, reset_count FROM god_mayhem WHERE player_id = :p');
		$q->execute([':p' => $pid]);
		if ($r = $q->fetch(PDO::FETCH_ASSOC)) {
			$out['exp']         = max(0, (int) $r['mystic_exp']);
			$out['spent']       = max(0, (int) $r['spent_points']);
			$out['reset_count'] = max(0, (int) $r['reset_count']);
		}
	} catch (Throwable $e) { /* kolon henüz yok → 0 */ }
	$out['level'] = mystic_level_for_exp($out['exp']);
	return $out;
}

function mystic_level_for_exp(int $exp): int
{
	return intdiv(max(0, $exp), mystic_conf()['xp_per_level']);
}

function mystic_earned_points(PDO $db, int $pid): int
{
	return mystic_level_for_exp(mystic_state($db, $pid)['exp']) * mystic_conf()['points_per_level'];
}

/** İlerleme çubuğu için: mevcut seviyedeki XP, gereken, yüzde. */
function mystic_progress(int $exp): array
{
	$per  = mystic_conf()['xp_per_level'];
	$into = max(0, $exp) % $per;
	return ['into' => $into, 'need' => $per, 'pct' => (int) floor($into * 100 / $per)];
}

/**
 * ★ OYUN TARAFI GİRİŞİ — `Account::addExp()` çağırır (seviye döngüsünden ÖNCE,
 *   boost ve tek-seferlik XP tavanı uygulandıktan SONRA). Oyuncu `unlock_level`e
 *   ulaştıysa verilen XP'nin TAMAMI Mystic XP'ye de eklenir; seviye tavanında
 *   yanacak XP de buraya akar.
 * Tek atomik sorgu; DDL yok; hata oyun akışını ASLA bozmaz.
 */
function mystic_add_exp(?PDO $db, array $playerData, int $exp): void
{
	if (!$db instanceof PDO || $exp <= 0) return;
	$c = mystic_conf();
	if (!$c['enabled']) return;
	$pid = (int) ($playerData['ID'] ?? 0);
	if ($pid <= 0 || (int) ($playerData['lvl'] ?? 0) < $c['unlock_level']) return;
	try {
		$st = $db->prepare('INSERT INTO god_mayhem (player_id, god_id, spent_points, joined_at, last_upgrade_at, mystic_exp, mystic_level)
		                    VALUES (:p, 0, 0, 0, 0, :e, FLOOR(:e2 / :per))
		                    ON DUPLICATE KEY UPDATE
		                      mystic_exp   = mystic_exp + VALUES(mystic_exp),
		                      mystic_level = FLOOR(mystic_exp / :per2)');
		$st->execute([':p' => $pid, ':e' => $exp, ':e2' => $exp, ':per' => $c['xp_per_level'], ':per2' => $c['xp_per_level']]);
	} catch (Throwable $e) {
		// Kolon yoksa (migration çalışmadı) XP oyunda normal işlemeye devam eder.
		static $logged = false;
		if (!$logged && function_exists('sf_log_game_event')) {
			$logged = true;
			sf_log_game_event('mystic.add_exp_failed', ['player' => $pid, 'error' => $e->getMessage()]);
		}
	}
}

function mystic_log(PDO $db, int $pid, string $action, string $detail, int $points, int $mush = 0, int $actor = 0): void
{
	try {
		$db->prepare('INSERT INTO mystic_log (player_id, action, detail, points, mush, actor_id, created_at)
		              VALUES (:p, :a, :d, :pt, :m, :ac, :t)')
		   ->execute([':p' => $pid, ':a' => $action, ':d' => mb_substr($detail, 0, 500), ':pt' => $points,
		              ':m' => $mush, ':ac' => $actor, ':t' => time()]);
	} catch (Throwable $e) { /* log yazılamazsa işlem geri alınmaz */ }
}

/**
 * TOPLU YÜKSELTME — "sepet": birden çok bonusa birden çok seviye, TEK transaction.
 * Hepsi ya uygulanır ya hiçbiri (kısmi harcama yok).
 *
 * @param array<string,int> $items upgrade_key => eklenecek seviye
 * @return array{ok:bool,code:string,spent:int,available:int,levels:array<string,int>,bad?:string}
 */
function mystic_buy_batch(PDO $db, array $player, array $items): array
{
	$pid  = (int) ($player['ID'] ?? 0);
	$conf = gm_config();
	$c    = mystic_conf();
	$fail = static fn(string $code, int $avail = 0, string $bad = '') =>
		['ok' => false, 'code' => $code, 'spent' => 0, 'available' => $avail, 'levels' => [], 'bad' => $bad];

	if ($pid <= 0) return $fail('unknown');
	$clean = [];
	foreach ($items as $key => $n) {
		$key = (string) $key;
		$n   = (int) $n;
		if ($n <= 0) continue;
		if (!isset($conf['upgrades'][$key])) return $fail('unknown', 0, $key);
		$clean[$key] = min($n, $c['max_batch_levels']);
	}
	if (!$clean) return $fail('empty');

	try {
		$db->beginTransaction();
		$db->prepare('INSERT INTO god_mayhem (player_id, god_id, spent_points, joined_at, last_upgrade_at)
		              VALUES (:p, 0, 0, 0, 0) ON DUPLICATE KEY UPDATE player_id = player_id')->execute([':p' => $pid]);
		$s = $db->prepare('SELECT mystic_exp, spent_points FROM god_mayhem WHERE player_id = :p FOR UPDATE');
		$s->execute([':p' => $pid]);
		$row = $s->fetch(PDO::FETCH_ASSOC);
		$earned = mystic_level_for_exp((int) $row['mystic_exp']) * $c['points_per_level'];
		$avail  = $earned - (int) $row['spent_points'];

		$total = 0;
		$plan  = [];
		$l = $db->prepare('SELECT level FROM god_mayhem_upgrades WHERE player_id = :p AND upgrade_key = :k FOR UPDATE');
		foreach ($clean as $key => $n) {
			$u    = $conf['upgrades'][$key];
			$maxL = gm_max_level($u);
			$l->execute([':p' => $pid, ':k' => $key]);
			$cur = (int) ($l->fetchColumn() ?: 0);
			if ($cur + $n > $maxL) { $db->rollBack(); return $fail('max', $avail, $key); }
			$total += $n * (int) $u['cost'];
			$plan[$key] = [$cur, $n];
		}
		if ($total > $avail) { $db->rollBack(); return $fail('not_enough', $avail); }

		$up = $db->prepare('INSERT INTO god_mayhem_upgrades (player_id, upgrade_key, level) VALUES (:p, :k, :n)
		                    ON DUPLICATE KEY UPDATE level = level + VALUES(level)');
		$levels = [];
		foreach ($plan as $key => [$cur, $n]) {
			$up->execute([':p' => $pid, ':k' => $key, ':n' => $n]);
			$levels[$key] = $cur + $n;
		}
		$sp = $db->prepare('UPDATE god_mayhem SET spent_points = spent_points + :c, last_upgrade_at = :t
		                    WHERE player_id = :p AND spent_points + :c2 <= :earned');
		$sp->execute([':c' => $total, ':t' => time(), ':p' => $pid, ':c2' => $total, ':earned' => $earned]);
		if ($sp->rowCount() !== 1) throw new RuntimeException('mystic debit race');

		mystic_log($db, $pid, 'upgrade', json_encode(array_map(static fn($p) => $p[1], $plan)), -$total);
		$db->commit();
		gm_flush_cache($pid);
		return ['ok' => true, 'code' => 'bought', 'spent' => $total, 'available' => $avail - $total, 'levels' => $levels];
	} catch (Throwable $e) {
		if ($db->inTransaction()) $db->rollBack();
		return $fail('failed');
	}
}

/**
 * RESET ALL BONUSES — tüm seviyeleri siler, harcanan puanı iade eder, mantar keser.
 * Mantar KOŞULLU düşülür (yetmiyorsa hiçbir şey değişmez).
 * @return array{ok:bool,code:string,refund:int,cost:int}
 */
function mystic_reset(PDO $db, array $player): array
{
	$pid  = (int) ($player['ID'] ?? 0);
	$cost = mystic_conf()['reset_cost_mush'];
	if ($pid <= 0) return ['ok' => false, 'code' => 'unknown', 'refund' => 0, 'cost' => $cost];
	try {
		$db->beginTransaction();
		$s = $db->prepare('SELECT spent_points FROM god_mayhem WHERE player_id = :p FOR UPDATE');
		$s->execute([':p' => $pid]);
		$spent = (int) ($s->fetchColumn() ?: 0);
		if ($spent <= 0) { $db->rollBack(); return ['ok' => false, 'code' => 'empty', 'refund' => 0, 'cost' => $cost]; }
		if ($cost > 0) {
			$m = $db->prepare('UPDATE players SET mush = mush - :c WHERE ID = :p AND mush >= :c2');
			$m->execute([':c' => $cost, ':p' => $pid, ':c2' => $cost]);
			if ($m->rowCount() !== 1) { $db->rollBack(); return ['ok' => false, 'code' => 'no_mush', 'refund' => 0, 'cost' => $cost]; }
		}
		$db->prepare('DELETE FROM god_mayhem_upgrades WHERE player_id = :p')->execute([':p' => $pid]);
		$db->prepare('UPDATE god_mayhem SET spent_points = 0, reset_count = reset_count + 1, last_upgrade_at = :t WHERE player_id = :p')
		   ->execute([':t' => time(), ':p' => $pid]);
		mystic_log($db, $pid, 'reset', 'all bonuses', $spent, -$cost);
		$db->commit();
		gm_flush_cache($pid);
		return ['ok' => true, 'code' => 'reset', 'refund' => $spent, 'cost' => $cost];
	} catch (Throwable $e) {
		if ($db->inTransaction()) $db->rollBack();
		return ['ok' => false, 'code' => 'failed', 'refund' => 0, 'cost' => $cost];
	}
}

/** ADMIN: Mystic XP'yi mutlak değere ayarlar (seviye XP'den türetilir). */
function mystic_admin_set_exp(PDO $db, int $pid, int $exp, int $actorId): bool
{
	$exp = max(0, $exp);
	$per = mystic_conf()['xp_per_level'];
	try {
		$db->beginTransaction();
		$db->prepare('INSERT INTO god_mayhem (player_id, god_id, spent_points, joined_at, last_upgrade_at)
		              VALUES (:p, 0, 0, 0, 0) ON DUPLICATE KEY UPDATE player_id = player_id')->execute([':p' => $pid]);
		$old = $db->prepare('SELECT mystic_exp FROM god_mayhem WHERE player_id = :p FOR UPDATE');
		$old->execute([':p' => $pid]);
		$prev = (int) $old->fetchColumn();
		$db->prepare('UPDATE god_mayhem SET mystic_exp = :e, mystic_level = :l WHERE player_id = :p')
		   ->execute([':e' => $exp, ':l' => intdiv($exp, $per), ':p' => $pid]);
		mystic_log($db, $pid, 'admin_exp', $prev . ' -> ' . $exp, 0, 0, $actorId);
		$db->commit();
		gm_flush_cache($pid);
		return true;
	} catch (Throwable $e) {
		if ($db->inTransaction()) $db->rollBack();
		return false;
	}
}

/** ADMIN: ücretsiz reset (mantar kesmez). */
function mystic_admin_reset(PDO $db, int $pid, int $actorId): bool
{
	try {
		$db->beginTransaction();
		$s = $db->prepare('SELECT spent_points FROM god_mayhem WHERE player_id = :p FOR UPDATE');
		$s->execute([':p' => $pid]);
		$spent = (int) ($s->fetchColumn() ?: 0);
		$db->prepare('DELETE FROM god_mayhem_upgrades WHERE player_id = :p')->execute([':p' => $pid]);
		$db->prepare('UPDATE god_mayhem SET spent_points = 0 WHERE player_id = :p')->execute([':p' => $pid]);
		mystic_log($db, $pid, 'admin_reset', 'free reset by admin', $spent, 0, $actorId);
		$db->commit();
		gm_flush_cache($pid);
		return true;
	} catch (Throwable $e) {
		if ($db->inTransaction()) $db->rollBack();
		return false;
	}
}

/** Sıralama (top N) — admin ve sayfa için. */
function mystic_top(PDO $db, int $limit = 10): array
{
	try {
		$q = $db->prepare('SELECT g.player_id, p.name, g.mystic_exp, g.spent_points
		                   FROM god_mayhem g JOIN players p ON p.ID = g.player_id
		                   WHERE g.mystic_exp > 0 ORDER BY g.mystic_exp DESC LIMIT ' . max(1, min(100, $limit)));
		$q->execute();
		return $q->fetchAll(PDO::FETCH_ASSOC) ?: [];
	} catch (Throwable $e) {
		return [];
	}
}

}
