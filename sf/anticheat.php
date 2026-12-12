<?php
/**
 * sf/anticheat.php - central request ledger, anomaly detection and enforcement.
 *
 * Security/privacy boundary:
 * - Raw passwords, e-mail addresses, session ids, payment data and request bodies are never stored.
 * - IP/device/session values are stored as one-way hashes. IP bytes are retained only in the ban
 *   record so an administrator can enforce a previously observed address without displaying it.
 * - A browser cannot expose a trustworthy hardware id. `sf_device` is therefore a persistent,
 *   HttpOnly server token and is deliberately described as a device/browser signal, not HWID.
 *
 * The subsystem is fail-open for telemetry failures (gameplay must not die because a log table is
 * unavailable), but fail-closed for confirmed exploit signatures and active bans.
 */

declare(strict_types=1);

const SF_AC_SCHEMA_VERSION = 4;
const SF_AC_DEVICE_COOKIE = 'sf_device';

function sf_ac_now(): int
{
	return time();
}

function sf_ac_secret(): string
{
	return (string) ($GLOBALS['passSalt'] ?? $GLOBALS['cpSalt'] ?? 'sf-anticheat-local-secret');
}

function sf_ac_hash(string $kind, string $value): string
{
	return hash_hmac('sha256', $kind . "\0" . $value, sf_ac_secret(), true);
}

function sf_ac_hash_hex(string $kind, string $value): string
{
	return bin2hex(sf_ac_hash($kind, $value));
}

function sf_ac_client_ip(): string
{
	if (class_exists('Misc') && method_exists('Misc', 'getRegistrationIp')) {
		$ip = (string) Misc::getRegistrationIp();
		if (filter_var($ip, FILTER_VALIDATE_IP)) return $ip;
	}
	$ip = trim((string) ($_SERVER['REMOTE_ADDR'] ?? ''));
	return filter_var($ip, FILTER_VALIDATE_IP) ? $ip : '';
}

function sf_ac_device_token(): string
{
	$token = strtolower(trim((string) ($_COOKIE[SF_AC_DEVICE_COOKIE] ?? '')));
	if (!preg_match('/^[a-f0-9]{48}$/', $token)) {
		try {
			$token = bin2hex(random_bytes(24));
		} catch (Throwable $e) {
			$token = hash('sha256', uniqid('sfac', true) . microtime(true));
			$token = substr($token, 0, 48);
		}
		if (!headers_sent()) {
			setcookie(SF_AC_DEVICE_COOKIE, $token, [
				'expires' => time() + 31536000,
				'path' => '/',
				'httponly' => true,
				'samesite' => 'Lax',
				'secure' => (!empty($_SERVER['HTTPS']) && strtolower((string) $_SERVER['HTTPS']) !== 'off'),
			]);
		}
		$_COOKIE[SF_AC_DEVICE_COOKIE] = $token;
	}
	return $token;
}

/** @return array{ip:string,ip_hash:string,device_hash:string,session_hash:string,ua_hash:string} */
function sf_ac_identity(string $ssid = ''): array
{
	$ip = sf_ac_client_ip();
	$device = sf_ac_device_token();
	$ua = mb_substr((string) ($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 1024);
	return [
		'ip' => $ip,
		'ip_hash' => sf_ac_hash('ip', $ip),
		'device_hash' => sf_ac_hash('device', $device),
		'session_hash' => sf_ac_hash('session', $ssid),
		'ua_hash' => sf_ac_hash('ua', $ua),
	];
}

function sf_ac_ensure_schema(PDO $db): bool
{
	static $ready = null;
	if (!$ready instanceof WeakMap) $ready = new WeakMap();
	if ($ready->offsetExists($db)) return $ready[$db];
	$currentVersion = 0;
	try {
		$currentVersion = (int) $db->query('SELECT schema_version FROM sf_anticheat_meta WHERE id = 1 LIMIT 1')->fetchColumn();
		if ($currentVersion >= SF_AC_SCHEMA_VERSION) {
			$ready[$db] = true;
			return true;
		}
	} catch (Throwable $e) {
		// First installation continues below.
	}

	try {
		$ddl = [
			"CREATE TABLE IF NOT EXISTS sf_anticheat_meta (
				id TINYINT UNSIGNED NOT NULL PRIMARY KEY,
				schema_version INT UNSIGNED NOT NULL,
				installed_at INT UNSIGNED NOT NULL,
				updated_at INT UNSIGNED NOT NULL
			) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
			"CREATE TABLE IF NOT EXISTS sf_anticheat_profiles (
				player_id INT NOT NULL PRIMARY KEY,
				first_seen_at INT UNSIGNED NOT NULL,
				last_seen_at INT UNSIGNED NOT NULL,
				registered_at INT UNSIGNED NULL,
				baseline_level INT NOT NULL DEFAULT 0,
				baseline_silver DECIMAL(65,0) NOT NULL DEFAULT 0,
				baseline_mush DECIMAL(65,0) NOT NULL DEFAULT 0,
				risk_score INT NOT NULL DEFAULT 0,
				restricted_until INT UNSIGNED NOT NULL DEFAULT 0,
				request_count BIGINT UNSIGNED NOT NULL DEFAULT 0,
				last_ip_hash VARBINARY(32) NULL,
				last_device_hash VARBINARY(32) NULL,
				last_ua_hash VARBINARY(32) NULL,
				INDEX idx_ac_profile_risk (risk_score, last_seen_at),
				INDEX idx_ac_profile_restrict (restricted_until)
			) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
			"CREATE TABLE IF NOT EXISTS sf_anticheat_requests (
				id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
				request_uuid CHAR(32) NOT NULL,
				player_id INT NOT NULL,
				act VARCHAR(96) NOT NULL,
				started_at DATETIME(6) NOT NULL,
				completed_at DATETIME(6) NOT NULL,
				duration_ms INT UNSIGNED NOT NULL DEFAULT 0,
				outcome VARCHAR(24) NOT NULL DEFAULT 'ok',
				ip_hash VARBINARY(32) NULL,
				device_hash VARBINARY(32) NULL,
				session_hash VARBINARY(32) NULL,
				ua_hash VARBINARY(32) NULL,
				args_json TEXT NULL,
				before_json MEDIUMTEXT NULL,
				after_json MEDIUMTEXT NULL,
				delta_json TEXT NULL,
				risk_score SMALLINT UNSIGNED NOT NULL DEFAULT 0,
				rules_json TEXT NULL,
				UNIQUE KEY uq_ac_request_uuid (request_uuid),
				INDEX idx_ac_req_player_time (player_id, started_at),
				INDEX idx_ac_req_player_act_id (player_id, act, id),
				INDEX idx_ac_req_act_time (act, started_at),
				INDEX idx_ac_req_outcome_time (outcome, started_at)
			) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
			"CREATE TABLE IF NOT EXISTS sf_anticheat_ledger (
				id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
				request_id BIGINT UNSIGNED NOT NULL,
				player_id INT NOT NULL,
				act VARCHAR(96) NOT NULL,
				field_name VARCHAR(64) NOT NULL,
				before_value DECIMAL(65,0) NOT NULL,
				after_value DECIMAL(65,0) NOT NULL,
				delta_value DECIMAL(65,0) NOT NULL,
				created_at INT UNSIGNED NOT NULL,
				INDEX idx_ac_ledger_player_time (player_id, created_at),
				INDEX idx_ac_ledger_field_time (field_name, created_at),
				INDEX idx_ac_ledger_request (request_id)
			) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
			"CREATE TABLE IF NOT EXISTS sf_anticheat_cases (
				id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
				player_id INT NOT NULL,
				status ENUM('open','reviewing','watched','dismissed','closed') NOT NULL DEFAULT 'open',
				severity ENUM('low','medium','high','critical') NOT NULL DEFAULT 'low',
				score INT NOT NULL DEFAULT 0,
				reasons_json TEXT NULL,
				evidence_count INT UNSIGNED NOT NULL DEFAULT 0,
				first_seen_at INT UNSIGNED NOT NULL,
				last_seen_at INT UNSIGNED NOT NULL,
				last_notified_at INT UNSIGNED NOT NULL DEFAULT 0,
				reviewed_by INT NOT NULL DEFAULT 0,
				review_note VARCHAR(500) NOT NULL DEFAULT '',
				UNIQUE KEY uq_ac_case_player (player_id),
				INDEX idx_ac_case_queue (status, severity, score, last_seen_at)
			) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
			"CREATE TABLE IF NOT EXISTS sf_anticheat_events (
				id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
				case_id BIGINT UNSIGNED NULL,
				request_id BIGINT UNSIGNED NULL,
				player_id INT NOT NULL,
				rule_code VARCHAR(96) NOT NULL,
				severity ENUM('low','medium','high','critical') NOT NULL,
				score INT NOT NULL,
				act VARCHAR(96) NOT NULL DEFAULT '',
				summary VARCHAR(500) NOT NULL,
				evidence_json MEDIUMTEXT NULL,
				created_at INT UNSIGNED NOT NULL,
				INDEX idx_ac_event_player_time (player_id, created_at),
				INDEX idx_ac_event_rule_time (rule_code, created_at),
				INDEX idx_ac_event_case (case_id, created_at)
			) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
			"CREATE TABLE IF NOT EXISTS sf_anticheat_daily (
				player_id INT NOT NULL,
				day_date DATE NOT NULL,
				first_at INT UNSIGNED NOT NULL,
				last_at INT UNSIGNED NOT NULL,
				request_count INT UNSIGNED NOT NULL DEFAULT 0,
				blocked_count INT UNSIGNED NOT NULL DEFAULT 0,
				quest_count INT UNSIGNED NOT NULL DEFAULT 0,
				arena_win_count INT UNSIGNED NOT NULL DEFAULT 0,
				fortress_win_count INT UNSIGNED NOT NULL DEFAULT 0,
				level_gain BIGINT NOT NULL DEFAULT 0,
				exp_gain DECIMAL(65,0) NOT NULL DEFAULT 0,
				silver_gain DECIMAL(65,0) NOT NULL DEFAULT 0,
				silver_spend DECIMAL(65,0) NOT NULL DEFAULT 0,
				mush_gain DECIMAL(65,0) NOT NULL DEFAULT 0,
				mush_spend DECIMAL(65,0) NOT NULL DEFAULT 0,
				stat_gain DECIMAL(65,0) NOT NULL DEFAULT 0,
				PRIMARY KEY (player_id, day_date),
				INDEX idx_ac_daily_date (day_date)
			) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
			"CREATE TABLE IF NOT EXISTS sf_anticheat_rate_limits (
				player_id INT NOT NULL,
				bucket VARCHAR(96) NOT NULL,
				window_started_at INT UNSIGNED NOT NULL,
				request_count INT UNSIGNED NOT NULL DEFAULT 0,
				strikes INT UNSIGNED NOT NULL DEFAULT 0,
				last_blocked_at INT UNSIGNED NOT NULL DEFAULT 0,
				cooldown_until INT UNSIGNED NOT NULL DEFAULT 0,
				PRIMARY KEY (player_id, bucket)
			) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
			"CREATE TABLE IF NOT EXISTS sf_anticheat_identities (
				player_id INT NOT NULL,
				identity_kind ENUM('ip','device','ua') NOT NULL,
				identity_hash VARBINARY(32) NOT NULL,
				first_seen_at INT UNSIGNED NOT NULL,
				last_seen_at INT UNSIGNED NOT NULL,
				seen_count INT UNSIGNED NOT NULL DEFAULT 1,
				PRIMARY KEY (player_id, identity_kind, identity_hash),
				INDEX idx_ac_identity_lookup (identity_kind, identity_hash, last_seen_at)
			) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
			"CREATE TABLE IF NOT EXISTS sf_anticheat_bans (
				id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
				player_id INT NOT NULL DEFAULT 0,
				identity_kind ENUM('account','ip','device') NOT NULL,
				identity_hash VARBINARY(32) NULL,
				reason VARCHAR(500) NOT NULL,
				evidence_event_id BIGINT UNSIGNED NULL,
				created_by INT NOT NULL DEFAULT 0,
				created_at INT UNSIGNED NOT NULL,
				expires_at INT UNSIGNED NOT NULL DEFAULT 0,
				revoked_at INT UNSIGNED NOT NULL DEFAULT 0,
				revoked_by INT NOT NULL DEFAULT 0,
				INDEX idx_ac_ban_account (player_id, identity_kind, revoked_at, expires_at),
				INDEX idx_ac_ban_identity (identity_kind, identity_hash, revoked_at, expires_at)
			) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
			"CREATE TABLE IF NOT EXISTS sf_anticheat_dice_rounds (
				player_id INT NOT NULL PRIMARY KEY,
				dice_json VARCHAR(64) NOT NULL,
				started_at INT UNSIGNED NOT NULL,
				request_uuid CHAR(32) NOT NULL
			) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
			"CREATE TABLE IF NOT EXISTS sf_anticheat_auth_attempts (
				id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
				player_id INT NOT NULL DEFAULT 0,
				attempt_type ENUM('login','register') NOT NULL,
				outcome VARCHAR(32) NOT NULL,
				username_hash VARBINARY(32) NULL,
				ip_hash VARBINARY(32) NULL,
				device_hash VARBINARY(32) NULL,
				ua_hash VARBINARY(32) NULL,
				created_at INT UNSIGNED NOT NULL,
				INDEX idx_ac_auth_player_time (player_id, created_at),
				INDEX idx_ac_auth_ip_time (ip_hash, created_at),
				INDEX idx_ac_auth_device_time (device_hash, created_at),
				INDEX idx_ac_auth_outcome_time (outcome, created_at)
			) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
		];
		foreach ($ddl as $sql) $db->exec($sql);
		if ($currentVersion < 3) {
			$idx = $db->prepare("SELECT COUNT(*) FROM information_schema.statistics
				WHERE table_schema=DATABASE() AND table_name='sf_anticheat_requests'
				AND index_name='idx_ac_req_player_act_id'");
			$idx->execute();
			if ((int)$idx->fetchColumn() === 0)
				$db->exec('ALTER TABLE sf_anticheat_requests ADD INDEX idx_ac_req_player_act_id (player_id,act,id)');
		}
		if ($currentVersion < 4) {
			$column = $db->prepare("SELECT COUNT(*) FROM information_schema.columns
				WHERE table_schema=DATABASE() AND table_name='sf_anticheat_rate_limits'
				AND column_name='cooldown_until'");
			$column->execute();
			if ((int)$column->fetchColumn() === 0)
				$db->exec('ALTER TABLE sf_anticheat_rate_limits ADD COLUMN cooldown_until INT UNSIGNED NOT NULL DEFAULT 0 AFTER last_blocked_at');
		}
		$now = sf_ac_now();
		$st = $db->prepare('INSERT INTO sf_anticheat_meta(id,schema_version,installed_at,updated_at) VALUES(1,:v,:n,:n) ON DUPLICATE KEY UPDATE schema_version=VALUES(schema_version), updated_at=VALUES(updated_at)');
		$st->execute([':v' => SF_AC_SCHEMA_VERSION, ':n' => $now]);
		$ready[$db] = true;
		return true;
	} catch (Throwable $e) {
		error_log('[anticheat] schema unavailable: ' . $e->getMessage());
		$ready[$db] = false;
		return false;
	}
}

function sf_ac_setting(PDO $db, string $key, string $default): string
{
	if (function_exists('sfSettingGet')) {
		try { return (string) sfSettingGet($db, $key, $default); } catch (Throwable $e) { }
	}
	return $default;
}

function sf_ac_json($value): string
{
	$json = json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
	return is_string($json) ? $json : '{}';
}

/** Only numbers and hashes of short non-secret strings survive. */
function sf_ac_safe_args(string $act, array $args): array
{
	$act = strtolower($act);
	$sensitive = ['accountcreate','accountlogin','accountsave','accountchangepassword','accountchangeemail','shopcheckout','payment','redeem','giftcard'];
	foreach ($sensitive as $needle) {
		if (str_contains($act, $needle)) return ['redacted' => true, 'count' => count($args)];
	}
	$out = [];
	foreach (array_slice($args, 0, 24) as $i => $value) {
		$value = (string) $value;
		if (preg_match('/^-?\d{1,20}$/', $value)) {
			$out[(string) $i] = $value;
		} elseif ($value === '') {
			$out[(string) $i] = '';
		} else {
			$out[(string) $i] = 'sha256:' . substr(hash('sha256', $value), 0, 16) . ':len=' . strlen($value);
		}
	}
	return $out;
}

/** @return array<string,int> */
function sf_ac_snapshot(PDO $db, int $playerId): array
{
	$sensitive = array_fill_keys(['ID','owner','password','email','ssid','ip','reg_ip','name','description','whisper','face','poll'],true);
	$numeric = static function(array $row,string $prefix='')use($sensitive):array{
		$out=[];
		foreach($row as $key=>$value){if(isset($sensitive[$key])||$value===null||$value==='')continue;$text=(string)$value;if(!preg_match('/^-?\d{1,19}$/',$text))continue;$out[$prefix.(string)$key]=(int)$text;}
		return$out;
	};
	try{
		$st=$db->prepare('SELECT * FROM players WHERE ID=:id LIMIT 1');$st->execute([':id'=>$playerId]);$player=$st->fetch(PDO::FETCH_ASSOC);if(!is_array($player))return[];$out=$numeric($player);
		$st=$db->prepare('SELECT * FROM fortress WHERE owner=:id LIMIT 1');$st->execute([':id'=>$playerId]);$fort=$st->fetch(PDO::FETCH_ASSOC);if(is_array($fort))$out+= $numeric($fort,'fortress_');
		$st=$db->prepare('SELECT * FROM underworld WHERE owner=:id LIMIT 1');$st->execute([':id'=>$playerId]);$under=$st->fetch(PDO::FETCH_ASSOC);if(is_array($under))$out+= $numeric($under,'underworld_');
		$blacksmith=explode('/',(string)($player['blacksmith']??''));foreach(['metal','arcane','daily','stamp']as$i=>$label)$out['blacksmith_'.$label]=(int)($blacksmith[$i]??0);
		$st=$db->prepare('SELECT COUNT(*) item_count,COALESCE(SUM(value_silver),0) item_value_silver,COALESCE(SUM(value_mush),0) item_value_mush,COALESCE(SUM(CRC32(CONCAT_WS(\':\',ID,slot,type,item_id,dmg_min,dmg_max,a1,a2,a3,a4,a5,a6))),0) item_state_checksum FROM items WHERE owner=:id');$st->execute([':id'=>$playerId]);$items=$st->fetch(PDO::FETCH_ASSOC);if(is_array($items))$out+=$numeric($items,'inventory_');
		ksort($out);return$out;
	}catch(Throwable $e){error_log('[anticheat] snapshot failed: '.$e->getMessage());return[];}
}

/** @return array<string,int> */
function sf_ac_delta(array $before, array $after): array
{
	$out = [];
	foreach ($after as $field => $value) {
		if (!array_key_exists($field, $before)) continue;
		$delta = (int) $value - (int) $before[$field];
		if ($delta !== 0) $out[$field] = $delta;
	}
	return $out;
}

function sf_ac_severity_rank(string $severity): int
{
	return ['low'=>1,'medium'=>2,'high'=>3,'critical'=>4][$severity] ?? 1;
}

function sf_ac_severity_for_score(int $score): string
{
	if ($score >= 90) return 'critical';
	if ($score >= 50) return 'high';
	if ($score >= 20) return 'medium';
	return 'low';
}

function sf_ac_raise(PDO $db, int $playerId, string $rule, string $severity, int $score, string $summary, array $evidence = [], ?int $requestId = null, string $act = ''): int
{
	if (!sf_ac_ensure_schema($db)) return 0;
	$now = sf_ac_now();
	$summary = mb_substr(preg_replace('/\s+/u', ' ', trim($summary)) ?? trim($summary), 0, 500);
	try {
		// The immutable request ledger already preserves every attempt. Collapse identical alert
		// noise for five minutes so a spam loop cannot create millions of case rows/webhooks.
		$dedupe = $db->prepare('SELECT id FROM sf_anticheat_events WHERE player_id=:p AND rule_code=:r AND created_at>:cut ORDER BY id DESC LIMIT 1');
		$dedupe->execute([':p'=>$playerId,':r'=>$rule,':cut'=>$now-300]);
		$recentEvent = (int) $dedupe->fetchColumn();
		if ($recentEvent > 0) return $recentEvent;
		$st = $db->prepare('SELECT * FROM sf_anticheat_cases WHERE player_id=:p LIMIT 1');
		$st->execute([':p' => $playerId]);
		$case = $st->fetch(PDO::FETCH_ASSOC) ?: null;
		$reasons = [];
		if ($case && !empty($case['reasons_json'])) {
			$decoded = json_decode((string) $case['reasons_json'], true);
			if (is_array($decoded)) $reasons = $decoded;
		}
		$reasons[$rule] = [
			'count' => (int) (($reasons[$rule]['count'] ?? 0) + 1),
			'last_at' => $now,
			'last_summary' => $summary,
		];
		$newScore = min(1000, (int) ($case['score'] ?? 0) + max(1, $score));
		$newSeverity = sf_ac_severity_for_score($newScore);
		if (sf_ac_severity_rank($severity) > sf_ac_severity_rank($newSeverity)) $newSeverity = $severity;
		$status = (string) ($case['status'] ?? 'open');
		if (in_array($status, ['dismissed','closed'], true) && sf_ac_severity_rank($severity) >= 3) $status = 'open';
		$up = $db->prepare("INSERT INTO sf_anticheat_cases(player_id,status,severity,score,reasons_json,evidence_count,first_seen_at,last_seen_at)
			VALUES(:p,'open',:sev,:score,:reasons,1,:n,:n)
			ON DUPLICATE KEY UPDATE status=:status,severity=:sev2,score=:score2,reasons_json=:reasons2,evidence_count=evidence_count+1,last_seen_at=:n2");
		$up->execute([':p'=>$playerId,':sev'=>$newSeverity,':score'=>$newScore,':reasons'=>sf_ac_json($reasons),':n'=>$now,':status'=>$status,':sev2'=>$newSeverity,':score2'=>$newScore,':reasons2'=>sf_ac_json($reasons),':n2'=>$now]);
		$caseId = (int) ($case['id'] ?? $db->lastInsertId());
		if ($caseId <= 0) {
			$st = $db->prepare('SELECT id FROM sf_anticheat_cases WHERE player_id=:p');
			$st->execute([':p'=>$playerId]);
			$caseId = (int) $st->fetchColumn();
		}
		$ev = $db->prepare('INSERT INTO sf_anticheat_events(case_id,request_id,player_id,rule_code,severity,score,act,summary,evidence_json,created_at) VALUES(:c,:r,:p,:rule,:sev,:score,:act,:summary,:evidence,:n)');
		$ev->execute([':c'=>$caseId,':r'=>$requestId,':p'=>$playerId,':rule'=>$rule,':sev'=>$severity,':score'=>$score,':act'=>mb_substr(strtolower($act),0,96),':summary'=>$summary,':evidence'=>sf_ac_json($evidence),':n'=>$now]);
		$eventId = (int) $db->lastInsertId();
		$db->prepare('UPDATE sf_anticheat_profiles SET risk_score=LEAST(1000,risk_score+:s) WHERE player_id=:p')->execute([':s'=>max(1,$score),':p'=>$playerId]);

		$notifyAt = (int) ($case['last_notified_at'] ?? 0);
		if (empty($evidence['suppress_notify']) && sf_ac_severity_rank($severity) >= 3 && $now - $notifyAt >= 900 && function_exists('sf_discord_notify')) {
			$name = '#' . $playerId;
			$world = 'World' . max(1, (int)($GLOBALS['sfServerNo'] ?? 1));
			try {
				$st = $db->prepare('SELECT name FROM players WHERE ID=:p');
				$st->execute([':p'=>$playerId]);
				$found = $st->fetchColumn();
				if (is_string($found) && $found !== '') $name = $found . ' (#' . $playerId . ')';
				$dbName = (string)$db->query('SELECT DATABASE()')->fetchColumn();
				if (preg_match('/_s(\d+)$/i', $dbName, $match)) $world = 'World' . (int)$match[1];
			} catch (Throwable $e) { }
			sf_discord_notify('anticheat', 'Anti-Cheat: ' . strtoupper($severity), [
				'Dünya' => $world,
				'Oyuncu' => $name,
				'Kural' => $rule,
				'Neden' => $summary,
				'Dosya' => '#' . $caseId,
			], $severity === 'critical' ? 0xC0392B : 0xE67E22);
			$db->prepare('UPDATE sf_anticheat_cases SET last_notified_at=:n WHERE id=:c')->execute([':n'=>$now,':c'=>$caseId]);
		}
		return $eventId;
	} catch (Throwable $e) {
		error_log('[anticheat] event write failed: ' . $e->getMessage());
		return 0;
	}
}

function sf_ac_security_event(string $rule, string $severity, int $score, string $summary, array $evidence = []): int
{
	$db = $GLOBALS['db'] ?? null;
	if (!$db instanceof PDO) return 0;
	$state = $GLOBALS['sf_ac_request'] ?? [];
	$playerId = (int) ($state['player_id'] ?? $GLOBALS['playerID'] ?? 0);
	$act = (string) ($state['act'] ?? $GLOBALS['act'] ?? '');
	$eventId = sf_ac_raise($db, $playerId, $rule, $severity, $score, $summary, $evidence, $state['request_id'] ?? null, $act);
	if (is_array($state)) {
		$state['rules'][$rule] = $severity;
		$state['risk_score'] = (int) ($state['risk_score'] ?? 0) + $score;
		$GLOBALS['sf_ac_request'] = $state;
	}
	return $eventId;
}

/**
 * Register an exact, server-authoritative positive economy delta for the active
 * request. This never trusts a client argument: callers invoke it only after
 * their own database mutation succeeds and pass an amount derived from
 * server-owned state (for example an item's stored sale value).
 */
function sf_ac_allow_positive_delta(string $field, int $amount, string $reason): void
{
	if ($amount <= 0 || !in_array($field, ['silver','mush','exp','luckycoin','hourglass'], true)) return;
	$state = $GLOBALS['sf_ac_request'] ?? null;
	if (!is_array($state) || empty($state['active']) || !empty($state['finished'])) return;
	$state['allowed_positive_deltas'][$field] = max(0, (int)($state['allowed_positive_deltas'][$field] ?? 0)) + $amount;
	$state['allowance_reasons'][$field][] = mb_substr($reason, 0, 80);
	$GLOBALS['sf_ac_request'] = $state;
}

function sf_ac_record_identity(PDO $db, int $playerId, array $identity): void
{
	$now = sf_ac_now();
	try {
		foreach (['ip'=>'ip_hash','device'=>'device_hash','ua'=>'ua_hash'] as $kind=>$key) {
			if ($kind === 'ip' && (string) ($identity['ip'] ?? '') === '') continue;
			$hash = $identity[$key] ?? '';
			if (!is_string($hash) || strlen($hash) !== 32) continue;
			$st = $db->prepare('INSERT INTO sf_anticheat_identities(player_id,identity_kind,identity_hash,first_seen_at,last_seen_at,seen_count) VALUES(:p,:k,:h,:n,:n,1) ON DUPLICATE KEY UPDATE last_seen_at=VALUES(last_seen_at),seen_count=seen_count+1');
			$st->bindValue(':p',$playerId,PDO::PARAM_INT); $st->bindValue(':k',$kind); $st->bindValue(':h',$hash,PDO::PARAM_LOB); $st->bindValue(':n',$now,PDO::PARAM_INT); $st->execute();
		}
	} catch (Throwable $e) { error_log('[anticheat] identity write failed: ' . $e->getMessage()); }
}

function sf_ac_active_ban(PDO $db, int $playerId, array $identity): ?array
{
	$now = sf_ac_now();
	try {
		$sql = "SELECT id,identity_kind,reason,expires_at FROM sf_anticheat_bans
			WHERE revoked_at=0 AND (expires_at=0 OR expires_at>:n) AND (
				(identity_kind='account' AND player_id=:p)
				OR (identity_kind='ip' AND identity_hash=:ip)
				OR (identity_kind='device' AND identity_hash=:dev)
			) ORDER BY FIELD(identity_kind,'account','device','ip'),id DESC LIMIT 1";
		$st = $db->prepare($sql);
		$st->bindValue(':n',$now,PDO::PARAM_INT); $st->bindValue(':p',$playerId,PDO::PARAM_INT);
		$st->bindValue(':ip',$identity['ip_hash'],PDO::PARAM_LOB); $st->bindValue(':dev',$identity['device_hash'],PDO::PARAM_LOB);
		$st->execute();
		$row = $st->fetch(PDO::FETCH_ASSOC);
		return is_array($row) && $row ? $row : null;
	} catch (Throwable $e) { return null; }
}

function sf_ac_preflight(PDO $db): void
{
	if (!sf_ac_ensure_schema($db)) return;
	$identity = sf_ac_identity('');
	$ban = sf_ac_active_ban($db, 0, $identity);
	if ($ban) exit('&Error:your ip is blocked');
	try {
		$cut = sf_ac_now() - 600;
		$st = $db->prepare("SELECT
			SUM(CASE WHEN device_hash=:dev THEN 1 ELSE 0 END) AS device_failures,
			SUM(CASE WHEN ip_hash=:ip THEN 1 ELSE 0 END) AS ip_failures
			FROM sf_anticheat_auth_attempts WHERE created_at>:cut AND outcome IN ('wrong_pass','not_found','blocked')");
		$st->bindValue(':dev',$identity['device_hash'],PDO::PARAM_LOB);$st->bindValue(':ip',$identity['ip_hash'],PDO::PARAM_LOB);$st->bindValue(':cut',$cut,PDO::PARAM_INT);$st->execute();$fail=$st->fetch(PDO::FETCH_ASSOC)?:[];
		if ((int)($fail['device_failures']??0)>=15 || ((string)($identity['ip']??'')!=='' && (int)($fail['ip_failures']??0)>=50)) {
			exit('&Error:Please slow down. Repeated request spam can result in a ban.');
		}
	} catch (Throwable $e) { }
}

function sf_ac_auth_attempt(PDO $db,string $type,string $outcome,string $username='',int $playerId=0):void
{
	if(!sf_ac_ensure_schema($db)||!in_array($type,['login','register'],true))return;$identity=sf_ac_identity('');
	try{$st=$db->prepare('INSERT INTO sf_anticheat_auth_attempts(player_id,attempt_type,outcome,username_hash,ip_hash,device_hash,ua_hash,created_at) VALUES(:p,:t,:o,:user,:ip,:dev,:ua,:n)');$st->bindValue(':p',$playerId,PDO::PARAM_INT);$st->bindValue(':t',$type);$st->bindValue(':o',mb_substr($outcome,0,32));$st->bindValue(':user',$username===''?null:sf_ac_hash('username',mb_strtolower($username)),$username===''?PDO::PARAM_NULL:PDO::PARAM_LOB);$st->bindValue(':ip',$identity['ip_hash'],PDO::PARAM_LOB);$st->bindValue(':dev',$identity['device_hash'],PDO::PARAM_LOB);$st->bindValue(':ua',$identity['ua_hash'],PDO::PARAM_LOB);$st->bindValue(':n',sf_ac_now(),PDO::PARAM_INT);$st->execute();}catch(Throwable $e){error_log('[anticheat] auth attempt write failed: '.$e->getMessage());}
}

function sf_ac_login_guard(PDO $db, array $playerData): void
{
	if (!sf_ac_ensure_schema($db)) return;
	$identity = sf_ac_identity('');
	$playerId = (int) ($playerData['ID'] ?? 0);
	sf_ac_record_identity($db, $playerId, $identity);
	$ban = sf_ac_active_ban($db, $playerId, $identity);
	if ($ban || (int) ($playerData['banned'] ?? 0) !== 0) exit('&Error:admin lock permanent');
}

function sf_ac_profile_touch(PDO $db, int $playerId, array $snapshot, array $identity): void
{
	$now = sf_ac_now();
	$st = $db->prepare('INSERT INTO sf_anticheat_profiles(player_id,first_seen_at,last_seen_at,baseline_level,baseline_silver,baseline_mush,request_count,last_ip_hash,last_device_hash,last_ua_hash) VALUES(:p,:n,:n,:lvl,:silver,:mush,1,:ip,:dev,:ua) ON DUPLICATE KEY UPDATE last_seen_at=VALUES(last_seen_at),request_count=request_count+1,last_ip_hash=VALUES(last_ip_hash),last_device_hash=VALUES(last_device_hash),last_ua_hash=VALUES(last_ua_hash)');
	$st->bindValue(':p',$playerId,PDO::PARAM_INT);$st->bindValue(':n',$now,PDO::PARAM_INT);$st->bindValue(':lvl',(int)($snapshot['lvl']??0),PDO::PARAM_INT);
	$st->bindValue(':silver',(string)($snapshot['silver']??0));$st->bindValue(':mush',(string)($snapshot['mush']??0));
	$st->bindValue(':ip',$identity['ip_hash'],PDO::PARAM_LOB);$st->bindValue(':dev',$identity['device_hash'],PDO::PARAM_LOB);$st->bindValue(':ua',$identity['ua_hash'],PDO::PARAM_LOB);$st->execute();
}

/** @return array{0:int,1:int} limit/window seconds */
function sf_ac_rate_policy(string $act): array
{
	return match (strtolower($act)) {
		'playerbeerbuy' => [12,60],
		/* Input-specific Enter protection is applied separately. This endpoint
		   ceiling only catches direct request automation and is deliberately far
		   above any plausible quick mouse play. */
		'playeradventurestart','playeradventurefinished','playeradventurestop',
		'playerqueststart','playerquestfinish','playerworkfinished'
			=> [max(60, (int)($GLOBALS['tavernQuestHardActionLimitPerMinute'] ?? 120)),60],
		'playerarenafight' => [120,60],
		'playergamblegold','playergamblecoins' => [36,60],
		'rolldice' => [50,60],
		'wheeloffortune' => [45,60],
		'poll','playerpoll','playergetpoll' => [600,60],
		default => [180,60],
	};
}

function sf_ac_is_enter_request(): bool
{
	return strtolower(trim((string)($_SERVER['HTTP_X_SF_INPUT_SOURCE'] ?? ''))) === 'enter';
}

function sf_ac_is_tavern_enter_action(string $act): bool
{
	return in_array(strtolower($act), [
		'playeradventurestart','playeradventurefinished',
		'playerqueststart','playerquestfinish','playerworkfinished',
	], true);
}

function sf_ac_set_rate_error(string $message): void
{
	$GLOBALS['sf_ac_rate_error'] = $message;
}

function sf_ac_rate_error_message(): string
{
	return (string)($GLOBALS['sf_ac_rate_error'] ?? 'Please slow down. Repeated request spam can result in a ban.');
}

function sf_ac_gameplay_rate_enforcement_enabled(): bool
{
	return !empty($GLOBALS['sfAcEnforceGameplayRateLimits']);
}

function sf_ac_tavern_enter_cooldown_remaining(PDO $db, int $playerId): int
{
	try {
		$st = $db->prepare("SELECT cooldown_until FROM sf_anticheat_rate_limits
			WHERE player_id=:p AND bucket='tavern_enter_cooldown'");
		$st->execute([':p'=>$playerId]);
		return max(0, (int)$st->fetchColumn() - sf_ac_now());
	} catch (Throwable $e) {
		return 0;
	}
}

function sf_ac_start_tavern_enter_cooldown(PDO $db, int $playerId, int $now): void
{
	$seconds = max(30, (int)($GLOBALS['tavernEnterSpamCooldownSeconds'] ?? 120));
	$until = $now + $seconds;
	$st = $db->prepare("INSERT INTO sf_anticheat_rate_limits
		(player_id,bucket,window_started_at,request_count,strikes,last_blocked_at,cooldown_until)
		VALUES(:p,'tavern_enter_cooldown',:n,0,0,:n2,:u)
		ON DUPLICATE KEY UPDATE last_blocked_at=:n3,cooldown_until=GREATEST(cooldown_until,:u2)");
	$st->execute([':p'=>$playerId,':n'=>$now,':n2'=>$now,':u'=>$until,':n3'=>$now,':u2'=>$until]);
}

/**
 * Reject one-second Tavern completion loops even when the player spends an
 * hourglass/mushroom. The normal status checks still protect reward replay;
 * this guard targets bot cadence and Enter-key automation itself.
 */
function sf_ac_tavern_finish_cooldown(PDO $db, int $playerId, string $act): bool
{
	if (strtolower($act) !== 'playeradventurefinished' || !sf_ac_is_enter_request()) return true;
	$minimumMs = max(200, (int)($GLOBALS['tavernEnterMinFinishIntervalMs'] ?? 350));
	try {
		$st = $db->prepare("SELECT TIMESTAMPDIFF(MICROSECOND,completed_at,NOW(6))
			FROM sf_anticheat_requests
			WHERE player_id=:p AND act='playeradventurefinished' AND outcome='ok'
			ORDER BY id DESC LIMIT 1");
		$st->execute([':p'=>$playerId]);
		$elapsedMicros = $st->fetchColumn();
		if ($elapsedMicros === false || $elapsedMicros === null) return true;
		$elapsedMs = max(0, (int)floor((int)$elapsedMicros / 1000));
		if ($elapsedMs >= $minimumMs) return true;

		$now = sf_ac_now();
		$bucket = 'tavern_enter_finish_cadence';
		$up = $db->prepare('INSERT INTO sf_anticheat_rate_limits(player_id,bucket,window_started_at,request_count,strikes,last_blocked_at,cooldown_until)
			VALUES(:p,:b,:n,1,1,:n2,0)
			ON DUPLICATE KEY UPDATE
			request_count=IF(window_started_at<:cut,1,request_count+1),
			strikes=IF(window_started_at<:cut2,1,strikes+1),
			window_started_at=IF(window_started_at<:cut3,:n3,window_started_at),
			last_blocked_at=:n4');
		$up->execute([':p'=>$playerId,':b'=>$bucket,':n'=>$now,':n2'=>$now,
			':cut'=>$now-60,':cut2'=>$now-60,':cut3'=>$now-60,':n3'=>$now,':n4'=>$now]);
		$read = $db->prepare('SELECT request_count,strikes FROM sf_anticheat_rate_limits WHERE player_id=:p AND bucket=:b');
		$read->execute([':p'=>$playerId,':b'=>$bucket]);
		$row = $read->fetch(PDO::FETCH_ASSOC) ?: [];
		$strikes = max(1, (int)($row['strikes'] ?? 1));
		$threshold = max(2, (int)($GLOBALS['tavernEnterCooldownStrikeThreshold'] ?? 5));
		if ($strikes >= $threshold) {
			sf_ac_start_tavern_enter_cooldown($db, $playerId, $now);
			sf_ac_set_rate_error('Tavern Enter spam detected. Enter actions are on cooldown for 2 minutes. You can keep playing elsewhere.');
		} else {
			sf_ac_set_rate_error('Please do not spam Enter in the Tavern. Mouse play and other game areas are still available.');
		}
		sf_ac_raise($db,$playerId,'tavern_enter_spam',$strikes>=$threshold?'high':'medium',$strikes>=$threshold?35:15,
			'Tavern quests were completed with confirmed rapid Enter-key input.',[
				'elapsed_ms'=>$elapsedMs,'minimum_ms'=>$minimumMs,'strikes_60s'=>$strikes,
				'input_source'=>'enter','cooldown_seconds'=>$strikes >= $threshold ? 120 : 0,
			],null,$act);
		return false;
	} catch (Throwable $e) {
		error_log('[anticheat] tavern cooldown check failed: '.$e->getMessage());
		/* If only the dedicated detector is unavailable, the normal action/all
		   rate buckets below still protect the endpoint. */
		return true;
	}
}

function sf_ac_rate_check(PDO $db, int $playerId, string $act): bool
{
	unset($GLOBALS['sf_ac_rate_error']);
	$lowerAct = strtolower($act);
	$isEnterTavern = sf_ac_is_enter_request() && sf_ac_is_tavern_enter_action($lowerAct);
	if ($isEnterTavern) {
		$remaining = sf_ac_tavern_enter_cooldown_remaining($db, $playerId);
		if ($remaining > 0) {
			$minutes = max(1, (int)ceil($remaining / 60));
			sf_ac_set_rate_error('Tavern Enter cooldown is active for about '.$minutes.' more minute'.($minutes === 1 ? '' : 's').'. You can keep playing elsewhere.');
			return false;
		}
	}
	if (!sf_ac_tavern_finish_cooldown($db, $playerId, $act)) return false;
	[$limit,$window] = sf_ac_rate_policy($act);
	$policies = [
		['all_actions', 600, 60],
		[strtolower($act), $limit, $window],
	];
	if ($isEnterTavern) {
		$cycles = max(1, (int)($GLOBALS['tavernEnterCycleLimitPerMinute'] ?? 12));
		$policies[] = ['tavern_enter_cycle', $cycles * 2, 60];
	}
	$now = sf_ac_now();
	try {
		foreach ($policies as [$bucket,$bucketLimit,$bucketWindow]) {
			$st=$db->prepare('INSERT INTO sf_anticheat_rate_limits(player_id,bucket,window_started_at,request_count,strikes,last_blocked_at,cooldown_until) VALUES(:p,:b,:n,1,0,0,0) ON DUPLICATE KEY UPDATE request_count=IF(window_started_at<:cut,1,request_count+1),strikes=IF(window_started_at<:cut2,0,strikes),window_started_at=IF(window_started_at<:cut3,:n2,window_started_at)');
			$st->execute([':p'=>$playerId,':b'=>$bucket,':n'=>$now,':cut'=>$now-$bucketWindow,':cut2'=>$now-$bucketWindow,':cut3'=>$now-$bucketWindow,':n2'=>$now]);
			$st=$db->prepare('SELECT request_count,strikes FROM sf_anticheat_rate_limits WHERE player_id=:p AND bucket=:b');$st->execute([':p'=>$playerId,':b'=>$bucket]);$row=$st->fetch(PDO::FETCH_ASSOC)?:[];
			if ((int)($row['request_count']??0) <= $bucketLimit) continue;
			$db->prepare('UPDATE sf_anticheat_rate_limits SET strikes=strikes+1,last_blocked_at=:n WHERE player_id=:p AND bucket=:b')->execute([':n'=>$now,':p'=>$playerId,':b'=>$bucket]);
			$strikes=(int)($row['strikes']??0)+1;
			if ($bucket === 'tavern_enter_cycle') {
				sf_ac_start_tavern_enter_cooldown($db, $playerId, $now);
				sf_ac_set_rate_error('Tavern Enter spam detected. Enter actions are on cooldown for 2 minutes. You can keep playing elsewhere.');
			}
			sf_ac_raise($db,$playerId,'request_spam',$strikes>=3?'high':'medium',$strikes>=3?35:15,'Action rate exceeded: '.$bucket.' ('.$bucketLimit.'/'.$bucketWindow.'s).',['count'=>(int)($row['request_count']??0),'limit'=>$bucketLimit,'window_seconds'=>$bucketWindow],null,$act);
			return false;
		}
		return true;
	} catch (Throwable $e) { return true; }
}

/**
 * Starts authenticated telemetry and obtains the per-player serialization lock.
 * `$playerData` is refreshed after waiting so no stale pre-lock state can be used.
 */
function sf_ac_begin_authenticated_request(PDO $db, array &$playerData, string $act, array $args, string $ssid): void
{
	if (!sf_ac_ensure_schema($db)) return;
	$playerId = (int) ($playerData['ID'] ?? 0);
	if ($playerId <= 0) return;
	$lockName = 'sfac:p:' . $playerId;
	try {
		$st=$db->prepare('SELECT GET_LOCK(:k,20)');$st->execute([':k'=>$lockName]);$locked=(int)$st->fetchColumn()===1;
	} catch (Throwable $e) { $locked=false; }
	if (!$locked) {
		sf_ac_raise($db,$playerId,'parallel_request_flood','high',40,'Concurrent requests exceeded the account serialization wait.',['act'=>strtolower($act)],null,$act);
		exit('&Error:server busy, please retry');
	}
	try {
		$st=$db->prepare('SELECT players.*, fortress.* FROM players LEFT JOIN fortress ON players.ID=fortress.owner WHERE players.ID=:p LIMIT 1');$st->execute([':p'=>$playerId]);
		$fresh=$st->fetch(PDO::FETCH_ASSOC);if(is_array($fresh)&&$fresh)$playerData=$fresh;
	} catch(Throwable $e) { }
	$identity = sf_ac_identity($ssid);
	$before = sf_ac_snapshot($db,$playerId);
	try { sf_ac_profile_touch($db,$playerId,$before,$identity); sf_ac_record_identity($db,$playerId,$identity); } catch(Throwable $e) { }
	$GLOBALS['sf_ac_request'] = [
		'active'=>true,'finished'=>false,'player_id'=>$playerId,'act'=>strtolower($act),
		'args'=>sf_ac_safe_args($act,$args),'ssid'=>$ssid,'identity'=>$identity,'before'=>$before,
		'start_micro'=>microtime(true),'start_at'=>date('Y-m-d H:i:s.u'),'uuid'=>bin2hex(random_bytes(16)),
		'lock'=>$lockName,'rules'=>[],'risk_score'=>0,'outcome'=>'ok','request_id'=>null,
		'allowed_positive_deltas'=>[],'allowance_reasons'=>[],
	];
	register_shutdown_function(static function() use($db):void { sf_ac_finish_request($db,null); });
	$ban=sf_ac_active_ban($db,$playerId,$identity);
	if($ban || (int)($playerData['banned']??0)!==0){$GLOBALS['sf_ac_request']['outcome']='banned';sf_ac_finish_request($db,'banned');exit('&Error:admin lock permanent');}
	try{$st=$db->prepare('SELECT restricted_until FROM sf_anticheat_profiles WHERE player_id=:p');$st->execute([':p'=>$playerId]);$until=(int)$st->fetchColumn();if($until>sf_ac_now()){$GLOBALS['sf_ac_request']['outcome']='rate_blocked';sf_ac_finish_request($db,'rate_blocked');exit('&Error:account temporarily restricted by administration');}}catch(Throwable $e){}
	if(sf_ac_gameplay_rate_enforcement_enabled()&&!sf_ac_rate_check($db,$playerId,$act)){$GLOBALS['sf_ac_request']['outcome']='rate_blocked';$message=sf_ac_rate_error_message();sf_ac_finish_request($db,'rate_blocked');exit('&Error:'.$message);}
}

function sf_ac_is_trusted_source(string $act): bool
{
	$act = strtolower($act);
	return str_starts_with($act, 'admin.')
		|| str_starts_with($act, 'webshop.')
		|| str_starts_with($act, 'premium.')
		|| str_starts_with($act, 'giveaway.');
}

/**
 * Restore impossible gameplay deltas before a response is sent.
 *
 * @return array<int,array<string,mixed>> forensic violations with attempted values
 */
function sf_ac_enforce_post_delta(PDO $db, int $playerId, string $act, array $before, array $after, array $delta, array $allowedPositiveDeltas = []): array
{
	if ($playerId <= 0 || sf_ac_is_trusted_source($act)) return [];

	$caps = [
		'silver' => max(1, (int)($GLOBALS['anticheatGameplaySilverGainHardCap'] ?? 2000000000)),
		'mush' => max(1, (int)($GLOBALS['anticheatGameplayMushGainHardCap'] ?? 100000)),
		'exp' => max(1, (int)($GLOBALS['anticheatGameplayExpGainHardCap'] ?? 1500000000)),
		'luckycoin' => max(1, (int)($GLOBALS['anticheatGameplayMinorCurrencyGainHardCap'] ?? 10000)),
		'hourglass' => max(1, (int)($GLOBALS['anticheatGameplayMinorCurrencyGainHardCap'] ?? 10000)),
	];
	$playerRestore = [];
	$violations = [];
	$addViolation = static function(string $rule, string $field, int $cap) use (&$violations, $before, $after, $delta): void {
		$violations[] = [
			'rule' => $rule,
			'field' => $field,
			'cap' => $cap,
			'before' => (string)($before[$field] ?? 0),
			'attempted_after' => (string)($after[$field] ?? 0),
			'attempted_delta' => (string)($delta[$field] ?? 0),
		];
	};

	foreach ($caps as $field => $cap) {
		$gain = max(0, (int)($delta[$field] ?? 0));
		$serverAllowed = max(0, (int)($allowedPositiveDeltas[$field] ?? 0));
		if ($gain > $cap && $gain > $serverAllowed && array_key_exists($field, $before)) {
			$playerRestore[$field] = (string)$before[$field];
			$addViolation('blocked_' . $field . '_gain', $field, $cap);
		}
	}

	$levelCap = max(1, (int)($GLOBALS['anticheatGameplayLevelGainHardCap'] ?? 1));
	if (max(0, (int)($delta['lvl'] ?? 0)) > $levelCap) {
		foreach (['lvl','exp'] as $field) {
			if (array_key_exists($field, $before)) $playerRestore[$field] = (string)$before[$field];
		}
		$addViolation('blocked_level_gain', 'lvl', $levelCap);
	}

	$statCap = max(1, (int)($GLOBALS['anticheatGameplayBaseStatGainHardCap'] ?? 10));
	$statGain = 0;
	foreach (['str','dex','intel','wit','luck'] as $field) $statGain += max(0, (int)($delta[$field] ?? 0));
	if ($statGain > $statCap) {
		foreach (['str','dex','intel','wit','luck'] as $field) {
			if (array_key_exists($field, $before)) $playerRestore[$field] = (string)$before[$field];
		}
		$violations[] = [
			'rule' => 'blocked_base_stat_gain', 'field' => 'base_stats', 'cap' => $statCap,
			'before' => sf_ac_json(array_intersect_key($before, array_flip(['str','dex','intel','wit','luck']))),
			'attempted_after' => sf_ac_json(array_intersect_key($after, array_flip(['str','dex','intel','wit','luck']))),
			'attempted_delta' => (string)$statGain,
		];
	}

	$resourceCap = max(1, (int)($GLOBALS['anticheatGameplayResourceGainHardCap'] ?? 100000000));
	$resourceMap = [
		'fortress_wood' => ['fortress','wood'],
		'fortress_stone' => ['fortress','stone'],
		'fortress_safe_wood' => ['fortress','safe_wood'],
		'fortress_safe_stone' => ['fortress','safe_stone'],
		'underworld_soul' => ['underworld','soul'],
	];
	$tableRestore = ['fortress'=>[], 'underworld'=>[]];
	foreach ($resourceMap as $field => [$table,$column]) {
		$gain = max(0, (int)($delta[$field] ?? 0));
		if ($gain > $resourceCap && array_key_exists($field, $before)) {
			$tableRestore[$table][$column] = (string)$before[$field];
			$addViolation('blocked_resource_gain', $field, $resourceCap);
		}
	}

	if ($playerRestore) {
		$sets = [];
		$params = [':id' => $playerId];
		foreach ($playerRestore as $field => $value) {
			$placeholder = ':v_' . $field;
			$sets[] = '`' . $field . '`=' . $placeholder;
			$params[$placeholder] = $value;
		}
		$db->prepare('UPDATE players SET ' . implode(',', $sets) . ' WHERE ID=:id')->execute($params);
	}
	foreach ($tableRestore as $table => $fields) {
		if (!$fields) continue;
		$sets = [];
		$params = [':owner' => $playerId];
		foreach ($fields as $column => $value) {
			$placeholder = ':v_' . $column;
			$sets[] = '`' . $column . '`=' . $placeholder;
			$params[$placeholder] = $value;
		}
		$db->prepare('UPDATE `' . $table . '` SET ' . implode(',', $sets) . ' WHERE owner=:owner')->execute($params);
	}

	return $violations;
}

function sf_ac_finish_request(PDO $db, ?string $outcome = 'ok'): bool
{
	$state=$GLOBALS['sf_ac_request']??null;
	if(!is_array($state)||empty($state['active'])||!empty($state['finished']))return false;
	$state['finished']=true;$GLOBALS['sf_ac_request']=$state;
	if($outcome===null){$last=error_get_last();$outcome=$last&&in_array((int)$last['type'],[E_ERROR,E_PARSE,E_CORE_ERROR,E_COMPILE_ERROR,E_USER_ERROR],true)?'fatal':(string)($state['outcome']??'exit');}
	$playerId=(int)$state['player_id'];$after=[];$delta=[];$requestId=0;$violations=[];
	try{
		$after=sf_ac_snapshot($db,$playerId);$delta=sf_ac_delta($state['before'],$after);$duration=max(0,(int)round((microtime(true)-(float)$state['start_micro'])*1000));
		$attemptedAfter=$after;$attemptedDelta=$delta;
		$violations=sf_ac_enforce_post_delta($db,$playerId,(string)$state['act'],$state['before'],$attemptedAfter,$attemptedDelta,(array)($state['allowed_positive_deltas']??[]));
		if($violations){
			$after=sf_ac_snapshot($db,$playerId);$delta=sf_ac_delta($state['before'],$after);$outcome='exploit_blocked';
			foreach($violations as $violation){$rule=(string)$violation['rule'];$state['rules'][$rule]='critical';}
			$state['risk_score']=max((int)$state['risk_score'],100);$GLOBALS['sf_ac_request']=$state;
		}
		$st=$db->prepare('INSERT INTO sf_anticheat_requests(request_uuid,player_id,act,started_at,completed_at,duration_ms,outcome,ip_hash,device_hash,session_hash,ua_hash,args_json,before_json,after_json,delta_json,risk_score,rules_json) VALUES(:u,:p,:act,:started,NOW(6),:duration,:outcome,:ip,:dev,:sess,:ua,:args,:before,:after,:delta,:risk,:rules)');
		$st->bindValue(':u',$state['uuid']);$st->bindValue(':p',$playerId,PDO::PARAM_INT);$st->bindValue(':act',$state['act']);$st->bindValue(':started',date('Y-m-d H:i:s',(int)floor((float)$state['start_micro'])));$st->bindValue(':duration',$duration,PDO::PARAM_INT);$st->bindValue(':outcome',$outcome);
		$st->bindValue(':ip',$state['identity']['ip_hash'],PDO::PARAM_LOB);$st->bindValue(':dev',$state['identity']['device_hash'],PDO::PARAM_LOB);$st->bindValue(':sess',$state['identity']['session_hash'],PDO::PARAM_LOB);$st->bindValue(':ua',$state['identity']['ua_hash'],PDO::PARAM_LOB);
		$changedBefore=$delta?array_intersect_key($state['before'],$delta):[];$changedAfter=$delta?array_intersect_key($after,$delta):[];
		$st->bindValue(':args',sf_ac_json($state['args']));$st->bindValue(':before',sf_ac_json($changedBefore));$st->bindValue(':after',sf_ac_json($changedAfter));$st->bindValue(':delta',sf_ac_json($delta));$st->bindValue(':risk',(int)$state['risk_score'],PDO::PARAM_INT);$st->bindValue(':rules',sf_ac_json($state['rules']));$st->execute();$requestId=(int)$db->lastInsertId();
		if($delta){$ins=$db->prepare('INSERT INTO sf_anticheat_ledger(request_id,player_id,act,field_name,before_value,after_value,delta_value,created_at) VALUES(:r,:p,:act,:f,:b,:a,:d,:n)');foreach($delta as $field=>$value){$ins->execute([':r'=>$requestId,':p'=>$playerId,':act'=>$state['act'],':f'=>$field,':b'=>(string)$state['before'][$field],':a'=>(string)$after[$field],':d'=>(string)$value,':n'=>sf_ac_now()]);}}
		if($violations){
			$blockedLedger=$db->prepare('INSERT INTO sf_anticheat_ledger(request_id,player_id,act,field_name,before_value,after_value,delta_value,created_at) VALUES(:r,:p,:act,:f,:b,:a,:d,:n)');
			foreach($violations as $violation){
				$field='blocked_attempt.'.mb_substr((string)$violation['field'],0,104);
				$blockedLedger->execute([':r'=>$requestId,':p'=>$playerId,':act'=>$state['act'],':f'=>$field,':b'=>(string)$violation['before'],':a'=>(string)$violation['attempted_after'],':d'=>(string)$violation['attempted_delta'],':n'=>sf_ac_now()]);
				sf_ac_raise($db,$playerId,(string)$violation['rule'],'critical',100,'An impossible gameplay mutation was blocked and restored.',$violation,$requestId,(string)$state['act']);
			}
		}
		sf_ac_daily_update($db,$playerId,(string)$outcome,$delta);
		sf_ac_detect_delta($db,$playerId,$state['act'],$state['before'],$after,$delta,$requestId);
	}catch(Throwable $e){error_log('[anticheat] request finish failed: '.$e->getMessage());}
	try{$st=$db->prepare('SELECT RELEASE_LOCK(:k)');$st->execute([':k'=>$state['lock']]);}catch(Throwable $e){}
	return !empty($violations);
}

function sf_ac_daily_update(PDO $db,int $playerId,string $outcome,array $delta):void
{
	$now=sf_ac_now();$gain=static fn(string $f):int=>max(0,(int)($delta[$f]??0));$spend=static fn(string $f):int=>max(0,-(int)($delta[$f]??0));
	$statGain=0;foreach(['str','dex','intel','wit','luck'] as $f)$statGain+=$gain($f);
	$st=$db->prepare("INSERT INTO sf_anticheat_daily(player_id,day_date,first_at,last_at,request_count,blocked_count,quest_count,arena_win_count,fortress_win_count,level_gain,exp_gain,silver_gain,silver_spend,mush_gain,mush_spend,stat_gain) VALUES(:p,CURDATE(),:n,:n,1,:blocked,:quest,:arena,:fort,:lvl,:exp,:sg,:ss,:mg,:ms,:stats) ON DUPLICATE KEY UPDATE last_at=VALUES(last_at),request_count=request_count+1,blocked_count=blocked_count+VALUES(blocked_count),quest_count=quest_count+VALUES(quest_count),arena_win_count=arena_win_count+VALUES(arena_win_count),fortress_win_count=fortress_win_count+VALUES(fortress_win_count),level_gain=level_gain+VALUES(level_gain),exp_gain=exp_gain+VALUES(exp_gain),silver_gain=silver_gain+VALUES(silver_gain),silver_spend=silver_spend+VALUES(silver_spend),mush_gain=mush_gain+VALUES(mush_gain),mush_spend=mush_spend+VALUES(mush_spend),stat_gain=stat_gain+VALUES(stat_gain)");
	$blockedOutcome=in_array($outcome,['rate_blocked','exploit_blocked','banned'],true)?1:0;
	$st->execute([':p'=>$playerId,':n'=>$now,':blocked'=>$blockedOutcome,':quest'=>$gain('questsdone'),':arena'=>$gain('fightswon'),':fort'=>$gain('fortresswon'),':lvl'=>$gain('lvl'),':exp'=>(string)$gain('exp'),':sg'=>(string)$gain('silver'),':ss'=>(string)$spend('silver'),':mg'=>(string)$gain('mush'),':ms'=>(string)$spend('mush'),':stats'=>(string)$statGain]);
}

function sf_ac_detect_delta(PDO $db,int $playerId,string $act,array $before,array $after,array $delta,int $requestId):void
{
	$silverGain=max(0,(int)($delta['silver']??0));$mushGain=max(0,(int)($delta['mush']??0));$levelGain=max(0,(int)($delta['lvl']??0));
	$trustedSource=sf_ac_is_trusted_source($act);
	if((int)($after['silver']??0)<0||(int)($after['mush']??0)<0){sf_ac_raise($db,$playerId,'negative_balance','critical',100,'A protected balance became negative.',['act'=>$act,'delta'=>$delta],$requestId,$act);}
	if(!$trustedSource&&$silverGain>=10000000000000){sf_ac_raise($db,$playerId,'impossible_single_gold_gain','critical',100,'A single request created an impossible amount of silver.',['gain'=>(string)$silverGain,'before'=>(string)($before['silver']??0),'after'=>(string)($after['silver']??0)],$requestId,$act);}
	elseif(!$trustedSource&&$silverGain>=1000000000000&&!in_array($act,['shopcheckout'],true)){sf_ac_raise($db,$playerId,'extreme_single_gold_gain','high',60,'A single gameplay request produced an extreme silver gain.',['gain'=>(string)$silverGain],$requestId,$act);}
	if(!$trustedSource&&$mushGain>=1000000&&!in_array($act,['shopcheckout'],true)){sf_ac_raise($db,$playerId,'extreme_single_mush_gain','critical',90,'A single gameplay request produced an extreme mushroom gain.',['gain'=>(string)$mushGain],$requestId,$act);}
	if(!$trustedSource&&$levelGain>5){sf_ac_raise($db,$playerId,'multi_level_single_request','critical',90,'More than five levels were gained in one request.',['gain'=>$levelGain,'before'=>(int)($before['lvl']??0),'after'=>(int)($after['lvl']??0)],$requestId,$act);}
	$statGain=0;foreach(['str','dex','intel','wit','luck']as$f)$statGain+=max(0,(int)($delta[$f]??0));
	if(!$trustedSource&&$statGain>100){sf_ac_raise($db,$playerId,'extreme_stat_gain','high',55,'More than 100 base stat points were gained in one request.',['gain'=>$statGain,'delta'=>$delta],$requestId,$act);}
	foreach(['fortress_wood','fortress_stone','fortress_safe_wood','fortress_safe_stone','underworld_soul'] as $resourceField){$gain=max(0,(int)($delta[$resourceField]??0));if(!$trustedSource&&$gain>=1000000000000){sf_ac_raise($db,$playerId,'extreme_resource_gain','critical',85,'A single request produced an extreme fortress/underworld resource gain.',['field'=>$resourceField,'gain'=>(string)$gain],$requestId,$act);break;}}
	try{
		$dayStart=strtotime('today');
		$st=$db->prepare("SELECT d.*,p.registered_at,
			(SELECT COALESCE(SUM(l.delta_value),0) FROM sf_anticheat_ledger l WHERE l.player_id=d.player_id AND l.field_name='silver' AND l.delta_value>0 AND l.created_at>=:ds AND l.act NOT LIKE 'admin.%' AND l.act NOT LIKE 'webshop.%' AND l.act NOT LIKE 'premium.%' AND l.act NOT LIKE 'giveaway.%') gameplay_silver_gain,
			(SELECT COALESCE(SUM(l.delta_value),0) FROM sf_anticheat_ledger l WHERE l.player_id=d.player_id AND l.field_name='lvl' AND l.delta_value>0 AND l.created_at>=:ds2 AND l.act NOT LIKE 'admin.%' AND l.act NOT LIKE 'webshop.%') gameplay_level_gain
			FROM sf_anticheat_daily d LEFT JOIN sf_anticheat_profiles p ON p.player_id=d.player_id WHERE d.player_id=:p AND d.day_date=CURDATE()");$st->execute([':p'=>$playerId,':ds'=>$dayStart,':ds2'=>$dayStart]);$day=$st->fetch(PDO::FETCH_ASSOC)?:[];
		if(!$trustedSource&&$silverGain>0&&(int)($day['gameplay_silver_gain']??0)>=100000000000000){sf_ac_raise($db,$playerId,'impossible_daily_gold_gain','critical',80,'Daily gameplay silver gains exceeded the hard forensic ceiling.',['daily_gain'=>(string)$day['gameplay_silver_gain']],$requestId,$act);}
		if(!$trustedSource&&$levelGain>0&&(int)($day['gameplay_level_gain']??0)>=50){sf_ac_raise($db,$playerId,'extreme_daily_level_gain','critical',90,'Fifty or more gameplay levels were gained in one day.',['daily_level_gain'=>(int)$day['gameplay_level_gain']],$requestId,$act);}
		elseif(!$trustedSource&&$levelGain>0&&(int)($day['gameplay_level_gain']??0)>=20){sf_ac_raise($db,$playerId,'high_daily_level_gain','high',55,'Twenty or more gameplay levels were gained in one day.',['daily_level_gain'=>(int)$day['gameplay_level_gain']],$requestId,$act);}
		if((int)($delta['questsdone']??0)>0&&(int)($day['quest_count']??0)>300){sf_ac_raise($db,$playerId,'quest_velocity','high',45,'More than 300 quests were completed in one day.',['daily_quests'=>(int)$day['quest_count']],$requestId,$act);}
		if((int)($delta['fightswon']??0)>0&&(int)($day['arena_win_count']??0)>1000){sf_ac_raise($db,$playerId,'arena_velocity','high',45,'More than 1000 arena wins were recorded in one day.',['daily_wins'=>(int)$day['arena_win_count']],$requestId,$act);}
		$registered=(int)($day['registered_at']??0);if($registered>0&&sf_ac_now()-$registered<=86400&&(int)($after['lvl']??0)>=100){sf_ac_raise($db,$playerId,'new_account_level_velocity','critical',90,'A precisely tracked account reached level 100 or more within its first day.',['registered_at'=>$registered,'level'=>(int)($after['lvl']??0),'age_seconds'=>sf_ac_now()-$registered],$requestId,$act);}
	}catch(Throwable $e){}
}

function sf_ac_register_account(PDO $db,int $playerId):void
{
	if(!sf_ac_ensure_schema($db)||$playerId<=0)return;$identity=sf_ac_identity('');$snap=sf_ac_snapshot($db,$playerId);$now=sf_ac_now();
	try{sf_ac_profile_touch($db,$playerId,$snap,$identity);$db->prepare('UPDATE sf_anticheat_profiles SET registered_at=:n,first_seen_at=:n2,baseline_level=:l,baseline_silver=:s,baseline_mush=:m WHERE player_id=:p')->execute([':n'=>$now,':n2'=>$now,':l'=>(int)($snap['lvl']??1),':s'=>(string)($snap['silver']??0),':m'=>(string)($snap['mush']??0),':p'=>$playerId]);sf_ac_record_identity($db,$playerId,$identity);}catch(Throwable $e){error_log('[anticheat] registration record failed: '.$e->getMessage());}
}

function sf_ac_record_login(PDO $db,int $playerId):void
{
	if(!sf_ac_ensure_schema($db)||$playerId<=0)return;$identity=sf_ac_identity('');$snap=sf_ac_snapshot($db,$playerId);
	try{sf_ac_profile_touch($db,$playerId,$snap,$identity);sf_ac_record_identity($db,$playerId,$identity);}catch(Throwable $e){}
}

/** Begin a non-game mutation (payment, webshop reward, admin adjustment). */
function sf_ac_external_begin(PDO $db,int $playerId,string $source,array $meta=[]):?array
{
	if(!sf_ac_ensure_schema($db)||$playerId<=0)return null;
	$active=$GLOBALS['sf_ac_request']??null;
	if(is_array($active)&&!empty($active['active'])&&(int)($active['player_id']??0)===$playerId)return['nested'=>true];
	$lock='sfac:p:'.$playerId;
	try{$st=$db->prepare('SELECT GET_LOCK(:k,5)');$st->execute([':k'=>$lock]);if((int)$st->fetchColumn()!==1)return null;}catch(Throwable $e){return null;}
	return['nested'=>false,'player_id'=>$playerId,'source'=>mb_substr(strtolower(preg_replace('/[^a-zA-Z0-9_.-]/','_',$source)??$source),0,96),'meta'=>$meta,'before'=>sf_ac_snapshot($db,$playerId),'start'=>microtime(true),'lock'=>$lock];
}

function sf_ac_external_finish(PDO $db,?array $context,string $outcome='ok'):void
{
	if(!$context||!empty($context['nested']))return;$old=$GLOBALS['sf_ac_request']??null;$identity=sf_ac_identity((string)($_COOKIE['ssid']??''));
	try{
		$GLOBALS['sf_ac_request']=['active'=>true,'finished'=>false,'player_id'=>(int)$context['player_id'],'act'=>(string)$context['source'],'args'=>$context['meta'],'identity'=>$identity,'before'=>$context['before'],'start_micro'=>(float)$context['start'],'uuid'=>bin2hex(random_bytes(16)),'lock'=>(string)$context['lock'],'rules'=>[],'risk_score'=>0,'outcome'=>$outcome,'request_id'=>null];
		sf_ac_finish_request($db,$outcome);
	}finally{if($old===null)unset($GLOBALS['sf_ac_request']);else$GLOBALS['sf_ac_request']=$old;}
}

function sf_ac_parse_positive_int($raw,int $available,string $rule='forged_amount',string $insufficientError='&Error:need more gold'):int
{
	$text=(string)$raw;
	if(!preg_match('/^[1-9]\d{0,18}$/',$text)){$GLOBALS['sf_ac_request']['outcome']='exploit_blocked';sf_ac_security_event($rule,'critical',100,'A non-canonical or non-positive economy amount was submitted.',['length'=>strlen($text)]);sf_ac_abort('exploit_blocked','&Error:invalid amount');}
	$value=(int)$text;
	if($value<=0||$value>$available){$GLOBALS['sf_ac_request']['outcome']='exploit_blocked';sf_ac_security_event($rule,'critical',100,'An economy amount exceeded the player balance.',['requested'=>(string)$value,'available'=>(string)$available]);sf_ac_abort('exploit_blocked',$insufficientError);}
	return $value;
}

function sf_ac_abort(string $outcome,string $message):never
{
	$db=$GLOBALS['db']??null;if($db instanceof PDO){if(isset($GLOBALS['sf_ac_request'])&&is_array($GLOBALS['sf_ac_request']))$GLOBALS['sf_ac_request']['outcome']=$outcome;sf_ac_finish_request($db,$outcome);}exit($message);
}

/** @return array{dice:array<int,int>,started_at:int}|null */
function sf_ac_dice_active(PDO $db,int $playerId):?array
{
	if(!sf_ac_ensure_schema($db))return null;try{$st=$db->prepare('SELECT dice_json,started_at FROM sf_anticheat_dice_rounds WHERE player_id=:p');$st->execute([':p'=>$playerId]);$r=$st->fetch(PDO::FETCH_ASSOC);if(!$r)return null;$dice=json_decode((string)$r['dice_json'],true);if(!is_array($dice)||count($dice)!==5)return null;return ['dice'=>array_map('intval',array_values($dice)),'started_at'=>(int)$r['started_at']];}catch(Throwable $e){return null;}
}

function sf_ac_dice_start(PDO $db,int $playerId,array $dice):void
{
	$uuid=(string)(($GLOBALS['sf_ac_request']['uuid']??bin2hex(random_bytes(16))));$st=$db->prepare('INSERT INTO sf_anticheat_dice_rounds(player_id,dice_json,started_at,request_uuid) VALUES(:p,:d,:n,:u) ON DUPLICATE KEY UPDATE dice_json=VALUES(dice_json),started_at=VALUES(started_at),request_uuid=VALUES(request_uuid)');$st->execute([':p'=>$playerId,':d'=>sf_ac_json(array_values($dice)),':n'=>sf_ac_now(),':u'=>$uuid]);
}

function sf_ac_dice_consume(PDO $db,int $playerId):bool
{
	$st=$db->prepare('DELETE FROM sf_anticheat_dice_rounds WHERE player_id=:p');$st->execute([':p'=>$playerId]);return $st->rowCount()===1;
}

/**
 * High-volume Anti-Cheat history that may be cleared from the admin panel.
 *
 * Detection cases/evidence and live enforcement state are deliberately absent:
 * bans, restrictions, identities, rate limits and active dice rounds must survive
 * log maintenance.
 *
 * @return list<string>
 */
function sf_ac_activity_log_tables():array
{
	return [
		'sf_anticheat_ledger',
		'sf_anticheat_requests',
		'sf_anticheat_daily',
		'sf_anticheat_auth_attempts',
	];
}

/** @return array<string,int> */
function sf_ac_activity_log_counts(PDO $db):array
{
	if(!sf_ac_ensure_schema($db))throw new RuntimeException('Anti-Cheat schema is unavailable.');
	$counts=[];
	foreach(sf_ac_activity_log_tables() as $table){
		$counts[$table]=(int)$db->query("SELECT COUNT(*) FROM `{$table}`")->fetchColumn();
	}
	return$counts;
}

/**
 * Clears only high-volume history and returns the deleted row count per table.
 * Uses DELETE instead of TRUNCATE so the four-table operation remains atomic.
 *
 * @return array<string,int>
 */
function sf_ac_clear_activity_logs(PDO $db):array
{
	if(!sf_ac_ensure_schema($db))throw new RuntimeException('Anti-Cheat schema is unavailable.');
	$ownsTransaction=!$db->inTransaction();
	if($ownsTransaction)$db->beginTransaction();
	try{
		$deleted=[];
		foreach(sf_ac_activity_log_tables() as $table){
			$deleted[$table]=(int)$db->exec("DELETE FROM `{$table}`");
		}
		if($ownsTransaction)$db->commit();
		return$deleted;
	}catch(Throwable $e){
		if($ownsTransaction&&$db->inTransaction())$db->rollBack();
		throw$e;
	}
}

function sf_ac_case_action(PDO $db,int $caseId,int $adminId,string $action,string $note=''):bool
{
	if(!sf_ac_ensure_schema($db))return false;$allowed=['open','reviewing','watched','dismissed','closed'];if(!in_array($action,$allowed,true))return false;
	$st=$db->prepare('UPDATE sf_anticheat_cases SET status=:s,reviewed_by=:a,review_note=:n,last_seen_at=last_seen_at WHERE id=:id');$st->execute([':s'=>$action,':a'=>$adminId,':n'=>mb_substr(trim($note),0,500),':id'=>$caseId]);return $st->rowCount()===1;
}

function sf_ac_apply_ban(PDO $db,int $targetId,string $kind,int $adminId,string $reason,int $durationSeconds=0):bool
{
	if(!sf_ac_ensure_schema($db)||$targetId<=0||!in_array($kind,['account','ip','device'],true))return false;$reason=mb_substr(trim($reason),0,500);if($reason==='')$reason='Anti-Cheat review';$hash=null;
	if($kind!=='account'){$st=$db->prepare('SELECT identity_hash FROM sf_anticheat_identities WHERE player_id=:p AND identity_kind=:k ORDER BY last_seen_at DESC LIMIT 1');$st->execute([':p'=>$targetId,':k'=>$kind]);$hash=$st->fetchColumn();if(!is_string($hash)||strlen($hash)!==32)return false;if($adminId>0){$guard=$db->prepare('SELECT COUNT(*) FROM sf_anticheat_identities WHERE player_id=:a AND identity_kind=:k AND identity_hash=:h');$guard->bindValue(':a',$adminId,PDO::PARAM_INT);$guard->bindValue(':k',$kind);$guard->bindValue(':h',$hash,PDO::PARAM_LOB);$guard->execute();if((int)$guard->fetchColumn()>0)return false;}}
	$now=sf_ac_now();$expires=$durationSeconds>0?$now+$durationSeconds:0;$st=$db->prepare('INSERT INTO sf_anticheat_bans(player_id,identity_kind,identity_hash,reason,created_by,created_at,expires_at) VALUES(:p,:k,:h,:r,:a,:n,:e)');$st->bindValue(':p',$targetId,PDO::PARAM_INT);$st->bindValue(':k',$kind);$st->bindValue(':h',$hash,$hash===null?PDO::PARAM_NULL:PDO::PARAM_LOB);$st->bindValue(':r',$reason);$st->bindValue(':a',$adminId,PDO::PARAM_INT);$st->bindValue(':n',$now,PDO::PARAM_INT);$st->bindValue(':e',$expires,PDO::PARAM_INT);$st->execute();
	if($kind==='account')$db->prepare('UPDATE players SET banned=1 WHERE ID=:p')->execute([':p'=>$targetId]);return true;
}

function sf_ac_static_rule_exists(PDO $db,int $playerId,string $rule):bool
{
	try{$st=$db->prepare('SELECT 1 FROM sf_anticheat_events WHERE player_id=:p AND rule_code=:r LIMIT 1');$st->execute([':p'=>$playerId,':r'=>$rule]);return(bool)$st->fetchColumn();}catch(Throwable $e){return false;}
}

/** One-time baseline audit for accounts that predate installation. */
function sf_ac_scan_existing_accounts(PDO $db):array
{
	$result=['scanned'=>0,'flagged'=>0];if(!sf_ac_ensure_schema($db))return$result;$now=sf_ac_now();
	try{
		$db->exec("INSERT IGNORE INTO sf_anticheat_profiles(player_id,first_seen_at,last_seen_at,registered_at,baseline_level,baseline_silver,baseline_mush,risk_score,restricted_until,request_count) SELECT ID,$now,$now,NULL,lvl,silver,mush,0,0,0 FROM players");
		$rows=$db->query("SELECT ID,name,lvl,silver,mush,questsdone,fightswon,fortresswon,perm FROM players WHERE banned=0 AND name NOT LIKE 'AUTO BOT%' AND name NOT LIKE 'FORT BOT%' AND name NOT LIKE 'CODEX%' AND (silver>=100000000000 OR lvl>=500 OR mush>=10000000)")->fetchAll(PDO::FETCH_ASSOC)?:[];
		foreach($rows as $p){$result['scanned']++;$pid=(int)$p['ID'];$activity=(int)$p['questsdone']+(int)$p['fightswon']+(int)$p['fortresswon'];
			if((int)$p['silver']>=1000000000000000&&!sf_ac_static_rule_exists($db,$pid,'legacy_impossible_balance')){sf_ac_raise($db,$pid,'legacy_impossible_balance','critical',100,'The pre-installation snapshot contains an impossible silver balance.',['silver'=>(string)$p['silver'],'provenance'=>'unknown_before_ledger','suppress_notify'=>true],null,'baseline_scan');$result['flagged']++;}
			elseif((int)$p['silver']>=100000000000&&(int)$p['questsdone']<100&&!sf_ac_static_rule_exists($db,$pid,'legacy_gold_activity_mismatch')){sf_ac_raise($db,$pid,'legacy_gold_activity_mismatch','high',60,'The pre-installation silver balance is inconsistent with the recorded quest count.',['silver'=>(string)$p['silver'],'quests'=>(int)$p['questsdone'],'provenance'=>'unknown_before_ledger','suppress_notify'=>true],null,'baseline_scan');$result['flagged']++;}
			if((int)$p['lvl']>=500&&$activity<250&&!sf_ac_static_rule_exists($db,$pid,'legacy_level_activity_mismatch')){sf_ac_raise($db,$pid,'legacy_level_activity_mismatch','high',60,'The pre-installation level is inconsistent with recorded gameplay counters.',['level'=>(int)$p['lvl'],'activity_count'=>$activity,'provenance'=>'unknown_before_ledger','suppress_notify'=>true],null,'baseline_scan');$result['flagged']++;}
			if((int)$p['mush']>=10000000&&!sf_ac_static_rule_exists($db,$pid,'legacy_mushroom_source_review')){sf_ac_raise($db,$pid,'legacy_mushroom_source_review','medium',25,'A large pre-installation mushroom balance requires purchase/admin/reward source reconciliation.',['mushrooms'=>(string)$p['mush'],'provenance'=>'unknown_before_ledger','suppress_notify'=>true],null,'baseline_scan');$result['flagged']++;}
		}
	}catch(Throwable $e){error_log('[anticheat] baseline scan failed: '.$e->getMessage());}
	return$result;
}

function sf_ac_revoke_ban(PDO $db,int $banId,int $adminId):bool
{
	$st=$db->prepare('SELECT * FROM sf_anticheat_bans WHERE id=:id AND revoked_at=0');$st->execute([':id'=>$banId]);$ban=$st->fetch(PDO::FETCH_ASSOC);if(!$ban)return false;$db->prepare('UPDATE sf_anticheat_bans SET revoked_at=:n,revoked_by=:a WHERE id=:id')->execute([':n'=>sf_ac_now(),':a'=>$adminId,':id'=>$banId]);
	if((string)$ban['identity_kind']==='account'){$check=$db->prepare("SELECT COUNT(*) FROM sf_anticheat_bans WHERE player_id=:p AND identity_kind='account' AND revoked_at=0 AND (expires_at=0 OR expires_at>:n)");$check->execute([':p'=>(int)$ban['player_id'],':n'=>sf_ac_now()]);if((int)$check->fetchColumn()===0)$db->prepare('UPDATE players SET banned=0 WHERE ID=:p')->execute([':p'=>(int)$ban['player_id']]);}return true;
}
