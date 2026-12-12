<?php
/**
 * God Mayhem ileri sistemleri.
 *
 * Bu dosya mevcut oyun akisini degistirmez. Favor, haftalik kontratlar,
 * doctrine, sezon Influence'i, relic loadout'u ve izole Divine Trials burada
 * tutulur. Oyun tarafina tek temas noktasi gm_system_bonus_values()'dir.
 */
declare(strict_types=1);

if (!function_exists('gm_system_config')) {

function gm_system_config(): array
{
	static $config = null;
	if ($config === null) $config = require __DIR__ . '/../shop/godmayhem.systems.config.php';
	return $config;
}

/**
 * Yalniz webshop/bootstrap ve acik yazma islemlerinde cagrilmalidir. Bonus
 * okumalarinda DDL calistirilmaz; MySQL'in implicit COMMIT davranisindan kacilir.
 */
function gm_system_schema(PDO $db): void
{
	static $done = [];
	$key = spl_object_id($db);
	if (isset($done[$key])) return;

	$tableNames = ['god_mayhem_progress','god_mayhem_contracts','god_mayhem_doctrines',
		'god_mayhem_influence','god_mayhem_relics','god_mayhem_relic_loadout',
		'god_mayhem_trials','god_mayhem_seasons','god_mayhem_events'];
	try {
		$marks=implode(',',array_fill(0,count($tableNames),'?'));
		$q=$db->prepare("SELECT COUNT(*) FROM information_schema.TABLES
		                 WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME IN ($marks)");
		$q->execute($tableNames);
		if((int)$q->fetchColumn()===count($tableNames)){$done[$key]=true;return;}
	} catch(Throwable $e) { /* DDL asagida gercek hatayi gosterecek. */ }

	$ddl = [
		"CREATE TABLE IF NOT EXISTS god_mayhem_progress (
			player_id INT UNSIGNED NOT NULL PRIMARY KEY,
			favor INT NOT NULL DEFAULT 0,
			favor_lifetime BIGINT NOT NULL DEFAULT 0,
			bonus_devotion INT NOT NULL DEFAULT 0,
			doctrine_respecs INT NOT NULL DEFAULT 0,
			last_doctrine_respec_at BIGINT NOT NULL DEFAULT 0,
			god_changes INT NOT NULL DEFAULT 0,
			last_god_change_at BIGINT NOT NULL DEFAULT 0,
			updated_at BIGINT NOT NULL DEFAULT 0
		) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
		"CREATE TABLE IF NOT EXISTS god_mayhem_contracts (
			player_id INT UNSIGNED NOT NULL,
			week_key INT UNSIGNED NOT NULL,
			god_id TINYINT UNSIGNED NOT NULL,
			contract_key VARCHAR(40) NOT NULL,
			baseline BIGINT NOT NULL DEFAULT 0,
			target INT NOT NULL DEFAULT 0,
			claimed TINYINT(1) NOT NULL DEFAULT 0,
			chosen_at BIGINT NOT NULL DEFAULT 0,
			claimed_at BIGINT NOT NULL DEFAULT 0,
			PRIMARY KEY (player_id, week_key),
			KEY idx_gm_contract_week_god (week_key, god_id)
		) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
		"CREATE TABLE IF NOT EXISTS god_mayhem_doctrines (
			player_id INT UNSIGNED NOT NULL,
			node_key VARCHAR(40) NOT NULL,
			level TINYINT UNSIGNED NOT NULL DEFAULT 0,
			spent_favor INT NOT NULL DEFAULT 0,
			updated_at BIGINT NOT NULL DEFAULT 0,
			PRIMARY KEY (player_id, node_key)
		) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
		"CREATE TABLE IF NOT EXISTS god_mayhem_influence (
			season_key INT UNSIGNED NOT NULL,
			player_id INT UNSIGNED NOT NULL,
			god_id TINYINT UNSIGNED NOT NULL,
			influence INT NOT NULL DEFAULT 0,
			updated_at BIGINT NOT NULL DEFAULT 0,
			PRIMARY KEY (season_key, player_id),
			KEY idx_gm_influence_season_god (season_key, god_id)
		) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
		"CREATE TABLE IF NOT EXISTS god_mayhem_relics (
			player_id INT UNSIGNED NOT NULL,
			relic_key VARCHAR(40) NOT NULL,
			relic_rank TINYINT UNSIGNED NOT NULL DEFAULT 1,
			unlocked_at BIGINT NOT NULL DEFAULT 0,
			updated_at BIGINT NOT NULL DEFAULT 0,
			PRIMARY KEY (player_id, relic_key)
		) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
		"CREATE TABLE IF NOT EXISTS god_mayhem_relic_loadout (
			player_id INT UNSIGNED NOT NULL,
			slot TINYINT UNSIGNED NOT NULL,
			relic_key VARCHAR(40) NOT NULL,
			updated_at BIGINT NOT NULL DEFAULT 0,
			PRIMARY KEY (player_id, slot),
			UNIQUE KEY uq_gm_loadout_relic (player_id, relic_key)
		) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
		"CREATE TABLE IF NOT EXISTS god_mayhem_trials (
			player_id INT UNSIGNED NOT NULL,
			week_key INT UNSIGNED NOT NULL,
			stage TINYINT UNSIGNED NOT NULL DEFAULT 1,
			attempt_day INT UNSIGNED NOT NULL DEFAULT 0,
			attempts_today TINYINT UNSIGNED NOT NULL DEFAULT 0,
			best_stage TINYINT UNSIGNED NOT NULL DEFAULT 0,
			completed TINYINT(1) NOT NULL DEFAULT 0,
			updated_at BIGINT NOT NULL DEFAULT 0,
			PRIMARY KEY (player_id, week_key)
		) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
		"CREATE TABLE IF NOT EXISTS god_mayhem_seasons (
			season_key INT UNSIGNED NOT NULL PRIMARY KEY,
			start_at BIGINT NOT NULL,
			end_at BIGINT NOT NULL,
			winner_god TINYINT UNSIGNED NOT NULL DEFAULT 0,
			winner_score DECIMAL(18,4) NOT NULL DEFAULT 0,
			settled_at BIGINT NOT NULL DEFAULT 0
		) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
		"CREATE TABLE IF NOT EXISTS god_mayhem_events (
			id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
			player_id INT UNSIGNED NOT NULL DEFAULT 0,
			event_type VARCHAR(32) NOT NULL,
			god_id TINYINT UNSIGNED NOT NULL DEFAULT 0,
			value_amount INT NOT NULL DEFAULT 0,
			key_name VARCHAR(48) NOT NULL DEFAULT '',
			season_key INT UNSIGNED NOT NULL DEFAULT 0,
			created_at BIGINT NOT NULL DEFAULT 0,
			KEY idx_gm_event_player_time (player_id, created_at),
			KEY idx_gm_event_type_time (event_type, created_at)
		) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4",
	];

	foreach ($ddl as $sql) $db->exec($sql);
	$done[$key] = true;
}

function gm_week_key(?int $now = null): int
{
	return (int) date('oW', $now ?? time());
}

function gm_day_key(?int $now = null): int
{
	return (int) date('Ymd', $now ?? time());
}

/** @return array{key:int,start:int,end:int} */
function gm_season_info(?int $now = null): array
{
	$config = gm_system_config()['season'];
	$epoch = strtotime((string) $config['epoch']);
	$span = max(1, (int) $config['days']) * 86400;
	$now = $now ?? time();
	$index = max(0, (int) floor(($now - $epoch) / $span));
	$start = $epoch + ($index * $span);
	return ['key' => $index + 1, 'start' => $start, 'end' => $start + $span];
}

/** @return array<string,int> */
function gm_system_progress_default(int $pid): array
{
	return [
		'player_id' => $pid, 'favor' => 0, 'favor_lifetime' => 0,
		'bonus_devotion' => 0, 'doctrine_respecs' => 0,
		'last_doctrine_respec_at' => 0, 'god_changes' => 0,
		'last_god_change_at' => 0, 'updated_at' => 0,
	];
}

function gm_system_progress(PDO $db, int $pid, bool $ensure = false, bool $forUpdate = false): array
{
	if ($pid <= 0) return gm_system_progress_default($pid);
	if ($ensure) {
		$db->prepare('INSERT INTO god_mayhem_progress (player_id, updated_at) VALUES (:p, :t)
		              ON DUPLICATE KEY UPDATE player_id = player_id')
		   ->execute([':p' => $pid, ':t' => time()]);
	}
	try {
		$q = $db->prepare('SELECT * FROM god_mayhem_progress WHERE player_id = :p' . ($forUpdate ? ' FOR UPDATE' : ''));
		$q->execute([':p' => $pid]);
		$row = $q->fetch(PDO::FETCH_ASSOC);
		return $row ?: gm_system_progress_default($pid);
	} catch (Throwable $e) {
		return gm_system_progress_default($pid);
	}
}

function gm_system_bonus_devotion(PDO $db, int $pid): int
{
	try {
		$q = $db->prepare('SELECT bonus_devotion FROM god_mayhem_progress WHERE player_id = :p');
		$q->execute([':p' => $pid]);
		return max(0, (int) $q->fetchColumn());
	} catch (Throwable $e) {
		return 0;
	}
}

function gm_system_event(PDO $db, int $pid, string $type, int $godId, int $value, string $name, int $seasonKey, int $now): void
{
	$db->prepare('INSERT INTO god_mayhem_events
		(player_id,event_type,god_id,value_amount,key_name,season_key,created_at)
		VALUES (:p,:e,:g,:v,:k,:s,:t)')->execute([
			':p'=>$pid, ':e'=>$type, ':g'=>$godId, ':v'=>$value,
			':k'=>substr($name, 0, 48), ':s'=>$seasonKey, ':t'=>$now,
		]);
}

/** Transaction icinde cagrilir; gercekte eklenen Influence'i dondurur. */
function gm_system_add_influence_locked(PDO $db, int $pid, int $godId, int $amount, int $now): int
{
	if ($amount <= 0 || $pid <= 0 || $godId <= 0) return 0;
	$season = gm_season_info($now);
	$cap = max(0, (int) gm_system_config()['season']['player_influence_cap']);
	$q = $db->prepare('SELECT influence FROM god_mayhem_influence
	                   WHERE season_key=:s AND player_id=:p FOR UPDATE');
	$q->execute([':s'=>$season['key'], ':p'=>$pid]);
	$oldRaw = $q->fetchColumn();
	$old = $oldRaw === false ? 0 : max(0, (int) $oldRaw);
	$new = min($cap, $old + $amount);
	$added = max(0, $new - $old);
	if ($oldRaw === false) {
		$db->prepare('INSERT INTO god_mayhem_influence
			(season_key,player_id,god_id,influence,updated_at) VALUES (:s,:p,:g,:i,:t)')
		   ->execute([':s'=>$season['key'], ':p'=>$pid, ':g'=>$godId, ':i'=>$new, ':t'=>$now]);
	} elseif ($added > 0) {
		$db->prepare('UPDATE god_mayhem_influence SET influence=:i, updated_at=:t
		              WHERE season_key=:s AND player_id=:p')
		   ->execute([':i'=>$new, ':t'=>$now, ':s'=>$season['key'], ':p'=>$pid]);
	}
	return $added;
}

function gm_system_award_locked(PDO $db, int $pid, int $godId, int $favor, int $influence, int $devotion, string $event, string $name, int $now): array
{
	gm_system_progress($db, $pid, true, true);
	$favor = max(0, $favor);
	$devotion = max(0, $devotion);
	$db->prepare('UPDATE god_mayhem_progress SET favor=favor+:f,
	              favor_lifetime=favor_lifetime+:f2, bonus_devotion=bonus_devotion+:d,
	              updated_at=:t WHERE player_id=:p')->execute([
		':f'=>$favor, ':f2'=>$favor, ':d'=>$devotion, ':t'=>$now, ':p'=>$pid,
	]);
	$influenceAdded = gm_system_add_influence_locked($db, $pid, $godId, $influence, $now);
	gm_system_event($db, $pid, $event, $godId, $favor, $name, gm_season_info($now)['key'], $now);
	return ['favor'=>$favor, 'influence'=>$influenceAdded, 'devotion'=>$devotion];
}

/** gm_worship() transaction'i icinde cagrilir. */
function gm_system_award_worship_locked(PDO $db, int $pid, int $godId, int $now): array
{
	$c = gm_system_config()['worship'];
	return gm_system_award_locked($db, $pid, $godId, (int)$c['favor'], (int)$c['influence'], 0, 'worship', 'daily', $now);
}

/** @return array<string,array<string,mixed>> */
function gm_contract_options(int $godId): array
{
	return gm_system_config()['contracts'][$godId] ?? [];
}

function gm_contract_metric(array $player, string $metric): int
{
	if (!in_array($metric, ['questsdone','fightswon','fortresswon'], true)) return 0;
	return max(0, (int) ($player[$metric] ?? 0));
}

function gm_contract_current(PDO $db, int $pid, ?int $now = null): ?array
{
	try {
		$q = $db->prepare('SELECT * FROM god_mayhem_contracts WHERE player_id=:p AND week_key=:w');
		$q->execute([':p'=>$pid, ':w'=>gm_week_key($now)]);
		$row = $q->fetch(PDO::FETCH_ASSOC);
		return $row ?: null;
	} catch (Throwable $e) { return null; }
}

function gm_contract_state(PDO $db, array $player, ?int $now = null): ?array
{
	$row = gm_contract_current($db, (int)($player['ID'] ?? 0), $now);
	if (!$row) return null;
	$def = gm_contract_options((int)$row['god_id'])[(string)$row['contract_key']] ?? null;
	if (!$def) return $row + ['progress'=>0,'complete'=>false,'definition'=>null];
	$progress = max(0, gm_contract_metric($player, (string)$def['metric']) - (int)$row['baseline']);
	return $row + ['progress'=>min((int)$row['target'], $progress), 'complete'=>$progress >= (int)$row['target'], 'definition'=>$def];
}

function gm_contract_choose(PDO $db, array $player, string $contractKey, ?int $now = null): array
{
	$pid = (int)($player['ID'] ?? 0); $now = $now ?? time();
	gm_system_schema($db);
	try {
		$db->beginTransaction();
		$q = $db->prepare('SELECT god_id FROM god_mayhem WHERE player_id=:p FOR UPDATE');
		$q->execute([':p'=>$pid]);
		$godId = (int)$q->fetchColumn();
		$def = gm_contract_options($godId)[$contractKey] ?? null;
		if ($pid <= 0 || !$def) { $db->rollBack(); return ['ok'=>false,'code'=>'invalid']; }
		$exists = $db->prepare('SELECT contract_key FROM god_mayhem_contracts
		                        WHERE player_id=:p AND week_key=:w FOR UPDATE');
		$exists->execute([':p'=>$pid, ':w'=>gm_week_key($now)]);
		if ($exists->fetchColumn() !== false) { $db->rollBack(); return ['ok'=>false,'code'=>'already']; }
		$baseline = gm_contract_metric($player, (string)$def['metric']);
		$db->prepare('INSERT INTO god_mayhem_contracts
			(player_id,week_key,god_id,contract_key,baseline,target,chosen_at)
			VALUES (:p,:w,:g,:k,:b,:n,:t)')->execute([
				':p'=>$pid, ':w'=>gm_week_key($now), ':g'=>$godId, ':k'=>$contractKey,
				':b'=>$baseline, ':n'=>(int)$def['target'], ':t'=>$now,
			]);
		gm_system_event($db,$pid,'contract_choose',$godId,0,$contractKey,gm_season_info($now)['key'],$now);
		$db->commit();
		return ['ok'=>true,'code'=>'chosen'];
	} catch (Throwable $e) {
		if ($db->inTransaction()) $db->rollBack();
		return ['ok'=>false,'code'=>'failed'];
	}
}

function gm_contract_claim(PDO $db, int $pid, ?int $now = null): array
{
	$now = $now ?? time(); gm_system_schema($db);
	try {
		$db->beginTransaction();
		$q = $db->prepare('SELECT * FROM god_mayhem_contracts
		                   WHERE player_id=:p AND week_key=:w FOR UPDATE');
		$q->execute([':p'=>$pid, ':w'=>gm_week_key($now)]);
		$row = $q->fetch(PDO::FETCH_ASSOC);
		if (!$row) { $db->rollBack(); return ['ok'=>false,'code'=>'missing']; }
		if ((int)$row['claimed'] === 1) { $db->rollBack(); return ['ok'=>false,'code'=>'claimed']; }
		$def = gm_contract_options((int)$row['god_id'])[(string)$row['contract_key']] ?? null;
		if (!$def) { $db->rollBack(); return ['ok'=>false,'code'=>'invalid']; }
		$pq = $db->prepare('SELECT questsdone,fightswon,fortresswon FROM players WHERE ID=:p');
		$pq->execute([':p'=>$pid]); $fresh = $pq->fetch(PDO::FETCH_ASSOC) ?: [];
		$progress = max(0, gm_contract_metric($fresh,(string)$def['metric']) - (int)$row['baseline']);
		if ($progress < (int)$row['target']) { $db->rollBack(); return ['ok'=>false,'code'=>'incomplete','progress'=>$progress]; }
		$db->prepare('UPDATE god_mayhem_contracts SET claimed=1,claimed_at=:t
		              WHERE player_id=:p AND week_key=:w AND claimed=0')
		   ->execute([':t'=>$now, ':p'=>$pid, ':w'=>gm_week_key($now)]);
		$reward = gm_system_award_locked($db,$pid,(int)$row['god_id'],(int)$def['favor'],(int)$def['influence'],(int)$def['devotion'],'contract_claim',(string)$row['contract_key'],$now);
		$db->commit(); if (function_exists('gm_flush_cache')) gm_flush_cache($pid);
		return ['ok'=>true,'code'=>'claimed'] + $reward;
	} catch (Throwable $e) {
		if ($db->inTransaction()) $db->rollBack();
		return ['ok'=>false,'code'=>'failed'];
	}
}

/** @return array<string,int> */
function gm_doctrine_levels(PDO $db, int $pid): array
{
	$out=[];
	try {
		$q=$db->prepare('SELECT node_key,level FROM god_mayhem_doctrines WHERE player_id=:p');
		$q->execute([':p'=>$pid]);
		foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) $out[(string)$r['node_key']] = (int)$r['level'];
	} catch (Throwable $e) {}
	return $out;
}

function gm_doctrine_buy(PDO $db, int $pid, string $nodeKey, ?int $now = null): array
{
	$now=$now??time(); $nodes=gm_system_config()['doctrines']; $node=$nodes[$nodeKey]??null;
	if ($pid<=0 || !$node) return ['ok'=>false,'code'=>'invalid'];
	gm_system_schema($db);
	try {
		$db->beginTransaction();
		$g=$db->prepare('SELECT god_id FROM god_mayhem WHERE player_id=:p FOR UPDATE');
		$g->execute([':p'=>$pid]); $godId=(int)$g->fetchColumn();
		if ($godId<=0 || $godId!==(int)$node['god_id']) { $db->rollBack(); return ['ok'=>false,'code'=>'wrong_god']; }
		$progress=gm_system_progress($db,$pid,true,true);
		$levels=gm_doctrine_levels($db,$pid); $cur=(int)($levels[$nodeKey]??0); $max=(int)$node['max_level'];
		if ($cur >= $max) { $db->rollBack(); return ['ok'=>false,'code'=>'max']; }
		foreach (($node['requires']??[]) as $required=>$requiredLevel) {
			if ((int)($levels[$required]??0) < (int)$requiredLevel) { $db->rollBack(); return ['ok'=>false,'code'=>'prerequisite']; }
		}
		$group=(string)($node['exclusive_group']??'');
		if ($group!=='') {
			foreach ($nodes as $otherKey=>$other) {
				if ($otherKey!==$nodeKey && (string)($other['exclusive_group']??'')===$group && (int)($levels[$otherKey]??0)>0) {
					$db->rollBack(); return ['ok'=>false,'code'=>'exclusive'];
				}
			}
		}
		$cost=(int)($node['costs'][$cur]??PHP_INT_MAX);
		if ((int)$progress['favor'] < $cost) { $db->rollBack(); return ['ok'=>false,'code'=>'not_enough','cost'=>$cost,'favor'=>(int)$progress['favor']]; }
		$db->prepare('INSERT INTO god_mayhem_doctrines (player_id,node_key,level,spent_favor,updated_at)
		              VALUES (:p,:k,1,:c,:t) ON DUPLICATE KEY UPDATE level=level+1,
		              spent_favor=spent_favor+VALUES(spent_favor),updated_at=VALUES(updated_at)')
		   ->execute([':p'=>$pid,':k'=>$nodeKey,':c'=>$cost,':t'=>$now]);
		$db->prepare('UPDATE god_mayhem_progress SET favor=favor-:c,updated_at=:t
		              WHERE player_id=:p AND favor>=:c2')->execute([':c'=>$cost,':t'=>$now,':p'=>$pid,':c2'=>$cost]);
		gm_system_event($db,$pid,'doctrine_buy',$godId,-$cost,$nodeKey,gm_season_info($now)['key'],$now);
		$db->commit(); if (function_exists('gm_flush_cache')) gm_flush_cache($pid);
		return ['ok'=>true,'code'=>'bought','level'=>$cur+1,'cost'=>$cost];
	} catch (Throwable $e) {
		if ($db->inTransaction()) $db->rollBack();
		return ['ok'=>false,'code'=>'failed'];
	}
}

function gm_doctrine_respec(PDO $db, int $pid, ?int $now = null): array
{
	$now=$now??time(); $c=gm_system_config()['respec']; gm_system_schema($db);
	try {
		$db->beginTransaction();
		$g=$db->prepare('SELECT god_id FROM god_mayhem WHERE player_id=:p FOR UPDATE');
		$g->execute([':p'=>$pid]); $godId=(int)$g->fetchColumn();
		if ($godId<=0) { $db->rollBack(); return ['ok'=>false,'code'=>'no_god']; }
		$progress=gm_system_progress($db,$pid,true,true);
		$s=$db->prepare('SELECT COALESCE(SUM(spent_favor),0) FROM god_mayhem_doctrines WHERE player_id=:p FOR UPDATE');
		$s->execute([':p'=>$pid]); $refund=(int)$s->fetchColumn();
		if ($refund<=0) { $db->rollBack(); return ['ok'=>false,'code'=>'empty']; }
		$isFirst=(int)$progress['doctrine_respecs']===0;
		$cost=($isFirst && !empty($c['first_free'])) ? 0 : (int)$c['later_cost_favor'];
		$cooldown=max(0,(int)$c['cooldown_days'])*86400;
		if (!$isFirst && $now-(int)$progress['last_doctrine_respec_at']<$cooldown) { $db->rollBack(); return ['ok'=>false,'code'=>'cooldown','ready_at'=>(int)$progress['last_doctrine_respec_at']+$cooldown]; }
		if ((int)$progress['favor']+$refund<$cost) { $db->rollBack(); return ['ok'=>false,'code'=>'not_enough','cost'=>$cost]; }
		$db->prepare('DELETE FROM god_mayhem_doctrines WHERE player_id=:p')->execute([':p'=>$pid]);
		$db->prepare('UPDATE god_mayhem_progress SET favor=favor+:r-:c,doctrine_respecs=doctrine_respecs+1,
		              last_doctrine_respec_at=:t,updated_at=:t2 WHERE player_id=:p')
		   ->execute([':r'=>$refund,':c'=>$cost,':t'=>$now,':t2'=>$now,':p'=>$pid]);
		gm_system_event($db,$pid,'doctrine_respec',$godId,$refund-$cost,'all',gm_season_info($now)['key'],$now);
		$db->commit(); if (function_exists('gm_flush_cache')) gm_flush_cache($pid);
		return ['ok'=>true,'code'=>'reset','refund'=>$refund,'cost'=>$cost];
	} catch (Throwable $e) {
		if ($db->inTransaction()) $db->rollBack(); return ['ok'=>false,'code'=>'failed'];
	}
}

function gm_change_god(PDO $db, int $pid, int $newGodId, ?int $now = null): array
{
	$now=$now??time(); $c=gm_system_config()['respec'];
	if (!isset(gm_config()['gods'][$newGodId])) return ['ok'=>false,'code'=>'invalid'];
	gm_system_schema($db);
	try {
		$db->beginTransaction();
		$g=$db->prepare('SELECT * FROM god_mayhem WHERE player_id=:p FOR UPDATE');
		$g->execute([':p'=>$pid]); $state=$g->fetch(PDO::FETCH_ASSOC);
		if (!$state || (int)$state['god_id']<=0) { $db->rollBack(); return ['ok'=>false,'code'=>'no_god']; }
		if ((int)$state['god_id']===$newGodId) { $db->rollBack(); return ['ok'=>false,'code'=>'same']; }
		$progress=gm_system_progress($db,$pid,true,true);
		$first=(int)$progress['god_changes']===0;
		$grace=max(0,(int)$c['god_change_grace_days'])*86400;
		$free=$first && $now-(int)$state['joined_at'] <= $grace;
		$cost=$free ? 0 : (int)$c['god_change_cost_favor'];
		$cooldown=max(0,(int)$c['god_change_cooldown_days'])*86400;
		if (!$first && $now-(int)$progress['last_god_change_at']<$cooldown) { $db->rollBack(); return ['ok'=>false,'code'=>'cooldown','ready_at'=>(int)$progress['last_god_change_at']+$cooldown]; }
		$s=$db->prepare('SELECT COALESCE(SUM(spent_favor),0) FROM god_mayhem_doctrines WHERE player_id=:p FOR UPDATE');
		$s->execute([':p'=>$pid]); $refund=(int)$s->fetchColumn();
		if ((int)$progress['favor']+$refund<$cost) { $db->rollBack(); return ['ok'=>false,'code'=>'not_enough','cost'=>$cost]; }
		$db->prepare('DELETE FROM god_mayhem_doctrines WHERE player_id=:p')->execute([':p'=>$pid]);
		$db->prepare('DELETE FROM god_mayhem_relic_loadout WHERE player_id=:p')->execute([':p'=>$pid]);
		$db->prepare('DELETE FROM god_mayhem_contracts WHERE player_id=:p AND week_key=:w AND claimed=0')
		   ->execute([':p'=>$pid,':w'=>gm_week_key($now)]);
		$db->prepare('UPDATE god_mayhem SET god_id=:g,last_upgrade_at=:t WHERE player_id=:p')
		   ->execute([':g'=>$newGodId,':t'=>$now,':p'=>$pid]);
		$db->prepare('UPDATE god_mayhem_progress SET favor=favor+:r-:c,god_changes=god_changes+1,
		              last_god_change_at=:t,updated_at=:t2 WHERE player_id=:p')
		   ->execute([':r'=>$refund,':c'=>$cost,':t'=>$now,':t2'=>$now,':p'=>$pid]);
		gm_system_event($db,$pid,'god_change',$newGodId,$refund-$cost,(string)$state['god_id'],gm_season_info($now)['key'],$now);
		$db->commit(); if (function_exists('gm_flush_cache')) gm_flush_cache($pid);
		return ['ok'=>true,'code'=>'changed','old_god'=>(int)$state['god_id'],'god_id'=>$newGodId,'refund'=>$refund,'cost'=>$cost];
	} catch (Throwable $e) {
		if ($db->inTransaction()) $db->rollBack(); return ['ok'=>false,'code'=>'failed'];
	}
}

/** @return array<string,int> */
function gm_relic_inventory(PDO $db, int $pid): array
{
	$out=[];
	try { $q=$db->prepare('SELECT relic_key,relic_rank FROM god_mayhem_relics WHERE player_id=:p'); $q->execute([':p'=>$pid]);
		foreach($q->fetchAll(PDO::FETCH_ASSOC) as $r) $out[(string)$r['relic_key']]=(int)$r['relic_rank'];
	} catch(Throwable $e) {}
	return $out;
}

/** @return array<int,string> */
function gm_relic_loadout(PDO $db, int $pid): array
{
	$out=[];
	try { $q=$db->prepare('SELECT slot,relic_key FROM god_mayhem_relic_loadout WHERE player_id=:p ORDER BY slot'); $q->execute([':p'=>$pid]);
		foreach($q->fetchAll(PDO::FETCH_ASSOC) as $r) $out[(int)$r['slot']]=(string)$r['relic_key'];
	} catch(Throwable $e) {}
	return $out;
}

/** Transaction icinde relic ac veya rank arttir. */
function gm_relic_grant_locked(PDO $db, int $pid, string $relicKey, int $now): int
{
	if (!isset(gm_system_config()['relics'][$relicKey])) return 0;
	$max=(int)gm_system_config()['trials']['max_relic_rank'];
	$q=$db->prepare('SELECT relic_rank FROM god_mayhem_relics WHERE player_id=:p AND relic_key=:k FOR UPDATE');
	$q->execute([':p'=>$pid,':k'=>$relicKey]); $raw=$q->fetchColumn();
	if ($raw===false) {
		$db->prepare('INSERT INTO god_mayhem_relics (player_id,relic_key,relic_rank,unlocked_at,updated_at)
		              VALUES (:p,:k,1,:t,:t2)')->execute([':p'=>$pid,':k'=>$relicKey,':t'=>$now,':t2'=>$now]);
		return 1;
	}
	$rank=(int)$raw;
	if ($rank<$max) { $rank++; $db->prepare('UPDATE god_mayhem_relics SET relic_rank=:r,updated_at=:t WHERE player_id=:p AND relic_key=:k')->execute([':r'=>$rank,':t'=>$now,':p'=>$pid,':k'=>$relicKey]); }
	return $rank;
}

function gm_relic_equip(PDO $db, int $pid, string $relicKey, int $slot, ?int $now = null): array
{
	$now=$now??time(); if($slot<1||$slot>3||!isset(gm_system_config()['relics'][$relicKey])) return ['ok'=>false,'code'=>'invalid'];
	gm_system_schema($db);
	try {
		$db->beginTransaction();
		$g=$db->prepare('SELECT god_id FROM god_mayhem WHERE player_id=:p FOR UPDATE');$g->execute([':p'=>$pid]);$godId=(int)$g->fetchColumn();
		$def=gm_system_config()['relics'][$relicKey];
		if($godId<=0||(int)$def['god_id']!==$godId){$db->rollBack();return ['ok'=>false,'code'=>'wrong_god'];}
		$r=$db->prepare('SELECT relic_rank FROM god_mayhem_relics WHERE player_id=:p AND relic_key=:k FOR UPDATE');$r->execute([':p'=>$pid,':k'=>$relicKey]);
		if($r->fetchColumn()===false){$db->rollBack();return ['ok'=>false,'code'=>'locked'];}
		$db->prepare('DELETE FROM god_mayhem_relic_loadout WHERE player_id=:p AND relic_key=:k')->execute([':p'=>$pid,':k'=>$relicKey]);
		$db->prepare('INSERT INTO god_mayhem_relic_loadout (player_id,slot,relic_key,updated_at) VALUES (:p,:s,:k,:t)
		              ON DUPLICATE KEY UPDATE relic_key=VALUES(relic_key),updated_at=VALUES(updated_at)')
		   ->execute([':p'=>$pid,':s'=>$slot,':k'=>$relicKey,':t'=>$now]);
		gm_system_event($db,$pid,'relic_equip',$godId,$slot,$relicKey,gm_season_info($now)['key'],$now);
		$db->commit(); if(function_exists('gm_flush_cache'))gm_flush_cache($pid); return ['ok'=>true,'code'=>'equipped'];
	}catch(Throwable $e){if($db->inTransaction())$db->rollBack();return ['ok'=>false,'code'=>'failed'];}
}

function gm_relic_unequip(PDO $db, int $pid, int $slot, ?int $now = null): array
{
	$now=$now??time(); if($slot<1||$slot>3)return ['ok'=>false,'code'=>'invalid']; gm_system_schema($db);
	try{$q=$db->prepare('DELETE FROM god_mayhem_relic_loadout WHERE player_id=:p AND slot=:s');$q->execute([':p'=>$pid,':s'=>$slot]);
		if(function_exists('gm_flush_cache'))gm_flush_cache($pid);return ['ok'=>true,'code'=>$q->rowCount()?'removed':'empty'];
	}catch(Throwable $e){return ['ok'=>false,'code'=>'failed'];}
}

/**
 * Doctrine ve takili relic etkilerini pozitif/negatif ayirir. Negatif trade-off
 * sadakat dusunce yumusamaz; pozitifler ise temel blessing'lerle ayni sadakate tabidir.
 * @return array{positive:array<string,float>,negative:array<string,float>}
 */
function gm_system_bonus_values(PDO $db, int $pid, int $godId): array
{
	$result=['positive'=>[],'negative'=>[]]; if($pid<=0||$godId<=0)return $result;
	$config=gm_system_config();
	try{
		$q=$db->prepare('SELECT node_key,level FROM god_mayhem_doctrines WHERE player_id=:p');$q->execute([':p'=>$pid]);
		foreach($q->fetchAll(PDO::FETCH_ASSOC) as $r){$def=$config['doctrines'][(string)$r['node_key']]??null;if(!$def||(int)$def['god_id']!==$godId)continue;
			foreach($def['bonuses'] as $key=>$per)$result['positive'][$key]=($result['positive'][$key]??0)+((float)$per*(int)$r['level']);}
		$q=$db->prepare('SELECT l.relic_key,r.relic_rank FROM god_mayhem_relic_loadout l
		                 INNER JOIN god_mayhem_relics r ON r.player_id=l.player_id AND r.relic_key=l.relic_key
		                 WHERE l.player_id=:p');$q->execute([':p'=>$pid]);
		foreach($q->fetchAll(PDO::FETCH_ASSOC) as $r){$def=$config['relics'][(string)$r['relic_key']]??null;if(!$def||(int)$def['god_id']!==$godId)continue;
			foreach($def['bonuses'] as $key=>$per){$amount=(float)$per*(int)$r['relic_rank'];$bucket=$amount>=0?'positive':'negative';$result[$bucket][$key]=($result[$bucket][$key]??0)+$amount;}}
	}catch(Throwable $e){return ['positive'=>[],'negative'=>[]];}
	return $result;
}

/** @return list<array{god_id:int,raw:int,active:int,average:float,score:float}> */
function gm_season_leaderboard(PDO $db, ?int $seasonKey = null): array
{
	$seasonKey=$seasonKey??gm_season_info()['key']; $out=[];
	try{$q=$db->prepare('SELECT god_id,SUM(influence) raw,COUNT(*) active,AVG(influence) average
	                    FROM god_mayhem_influence WHERE season_key=:s AND influence>0 GROUP BY god_id');$q->execute([':s'=>$seasonKey]);
		foreach($q->fetchAll(PDO::FETCH_ASSOC) as $r){$active=max(1,(int)$r['active']);$raw=(int)$r['raw'];
			$out[]=['god_id'=>(int)$r['god_id'],'raw'=>$raw,'active'=>$active,'average'=>(float)$r['average'],'score'=>$raw/sqrt($active)];}
		usort($out,static fn($a,$b)=>($b['score']<=>$a['score'])?:($b['raw']<=>$a['raw'])?:($a['god_id']<=>$b['god_id']));
	}catch(Throwable $e){return [];}
	return $out;
}

function gm_settle_season(PDO $db, int $seasonKey, ?int $now = null): array
{
	$now=$now??time(); if($seasonKey<=0)return ['ok'=>false,'code'=>'invalid']; gm_system_schema($db);
	$current=gm_season_info($now); if($seasonKey >= $current['key'])return ['ok'=>false,'code'=>'active'];
	$span=max(1,(int)gm_system_config()['season']['days'])*86400;
	$epoch=strtotime((string)gm_system_config()['season']['epoch']);$start=$epoch+(($seasonKey-1)*$span);$end=$start+$span;
	try{$db->beginTransaction();
		$db->prepare('INSERT INTO god_mayhem_seasons (season_key,start_at,end_at) VALUES (:s,:a,:b)
		              ON DUPLICATE KEY UPDATE season_key=season_key')->execute([':s'=>$seasonKey,':a'=>$start,':b'=>$end]);
		$l=$db->prepare('SELECT settled_at,winner_god FROM god_mayhem_seasons WHERE season_key=:s FOR UPDATE');$l->execute([':s'=>$seasonKey]);$state=$l->fetch(PDO::FETCH_ASSOC);
		if((int)$state['settled_at']>0){$db->rollBack();return ['ok'=>true,'code'=>'already','winner_god'=>(int)$state['winner_god']];}
		$board=gm_season_leaderboard($db,$seasonKey);$winner=$board[0]??null;$winnerGod=(int)($winner['god_id']??0);$score=(float)($winner['score']??0);
		$db->prepare('UPDATE god_mayhem_seasons SET winner_god=:g,winner_score=:v,settled_at=:t WHERE season_key=:s')
		   ->execute([':g'=>$winnerGod,':v'=>$score,':t'=>$now,':s'=>$seasonKey]);
		$bonus=(int)gm_system_config()['season']['winner_bonus_devotion'];$awarded=0;
		if($winnerGod>0&&$bonus>0){
			$ids=$db->prepare('SELECT player_id FROM god_mayhem_influence WHERE season_key=:s AND god_id=:g AND influence>0 FOR UPDATE');$ids->execute([':s'=>$seasonKey,':g'=>$winnerGod]);
			foreach($ids->fetchAll(PDO::FETCH_COLUMN) as $id){$pid=(int)$id;gm_system_progress($db,$pid,true,true);
				$db->prepare('UPDATE god_mayhem_progress SET bonus_devotion=bonus_devotion+:b,updated_at=:t WHERE player_id=:p')->execute([':b'=>$bonus,':t'=>$now,':p'=>$pid]);
				gm_system_event($db,$pid,'season_win',$winnerGod,$bonus,'season_'.$seasonKey,$seasonKey,$now);$awarded++;}
		}
		$db->commit(); if(function_exists('gm_flush_cache'))gm_flush_cache();return ['ok'=>true,'code'=>'settled','winner_god'=>$winnerGod,'awarded'=>$awarded];
	}catch(Throwable $e){if($db->inTransaction())$db->rollBack();return ['ok'=>false,'code'=>'failed'];}
}

function gm_settle_previous_season(PDO $db, ?int $now = null): array
{
	$info=gm_season_info($now); if($info['key']<=1)return ['ok'=>true,'code'=>'none'];
	return gm_settle_season($db,$info['key']-1,$now);
}

function gm_trial_state(PDO $db, int $pid, ?int $now = null): array
{
	$now=$now??time();$week=gm_week_key($now);$default=['player_id'=>$pid,'week_key'=>$week,'stage'=>1,'attempt_day'=>gm_day_key($now),'attempts_today'=>0,'best_stage'=>0,'completed'=>0,'updated_at'=>0];
	try{$q=$db->prepare('SELECT * FROM god_mayhem_trials WHERE player_id=:p AND week_key=:w');$q->execute([':p'=>$pid,':w'=>$week]);$row=$q->fetch(PDO::FETCH_ASSOC);if(!$row)return $default;
		if((int)$row['attempt_day']!==gm_day_key($now)){$row['attempt_day']=gm_day_key($now);$row['attempts_today']=0;}return $row;
	}catch(Throwable $e){return $default;}
}

function gm_trial_rng(int &$state): float
{
	$state ^= ($state << 13); $state ^= ($state >> 17); $state ^= ($state << 5);
	return (($state & 0x7fffffff) / 2147483647);
}

/** Tamamen izole, DB yazmayan ve ayni seed ile tekrar edilebilir trial savasi. */
function gm_trial_simulate(array $player, int $stage, array $bonuses, int $seed): array
{
	$class=max(1,(int)($player['class']??1));$lvl=max(1,(int)($player['lvl']??1));
	// sf/entity.php::getMainStatNameForClass ile birebir esleme.
	$mainKey=in_array($class,[1,5,6],true)?'str':(in_array($class,[3,4,7],true)?'dex':'intel');
	$main=max(1,(int)($player[$mainKey]??1));$wit=max(1,(int)($player['wit']??1));
	$hpFactor=in_array($class,[1,5,8,11],true)?5:(in_array($class,[2,9],true)?2:4);
	$statMult=1+max(0,(float)($bonuses['base_stats']??0))/100;
	$damageMult=1+max(0,(float)($bonuses['damage']??0))/100;
	$resist=min(50,max(0,(float)($bonuses['resist_monster']??0)))/100;
	$playerHp=max(100,(int)round($wit*$statMult*$hpFactor*($lvl+1)));
	$playerBase=max(10,($main*$statMult*0.45+$lvl*2)*$damageMult);
	$def=gm_system_config()['trials']['stages'][$stage];
	$bossHp=max(100,(int)round($playerBase*(7+$stage*1.5)*(float)$def['hp_scale']));
	/* Savunmasiz karakter son asamada zorlanir; tam resist/damage gelisimi ise
	 * boss-rush'i bitirebilir. Bu denge ana oyun simulatorune tasinmaz. */
	$bossBase=max(10,($playerHp/max(6,18-$stage))*(float)$def['damage_scale']*(1-$resist));
	$pHp=$playerHp;$bHp=$bossHp;$rounds=[];$rng=$seed?:1;
	for($round=1;$round<=40&&$pHp>0&&$bHp>0;$round++){
		$pHit=max(1,(int)round($playerBase*(0.85+gm_trial_rng($rng)*0.30)));if(gm_trial_rng($rng)<0.10)$pHit*=2;$bHp-=$pHit;
		$bHit=0;if($bHp>0){$bHit=max(1,(int)round($bossBase*(0.85+gm_trial_rng($rng)*0.30)));$pHp-=$bHit;}
		if($round<=12)$rounds[]=['round'=>$round,'player_hit'=>$pHit,'boss_hit'=>$bHit,'player_hp'=>max(0,$pHp),'boss_hp'=>max(0,$bHp)];
	}
	return ['won'=>$bHp<=0&&$pHp>0,'player_hp'=>max(0,$pHp),'player_max_hp'=>$playerHp,'boss_hp'=>max(0,$bHp),'boss_max_hp'=>$bossHp,'rounds'=>$rounds];
}

function gm_trial_fight(PDO $db, array $player, ?int $now = null): array
{
	$pid=(int)($player['ID']??0);$now=$now??time();
	/* gm_player_bonuses() asagida gm_state() okuyacak. Eski semanin ilk DDL
	 * kontrolu transaction icinde kalirsa MySQL implicit COMMIT yapar. Bu isitma
	 * Trial web sayfasi disindan dogrudan cagrildiginda da atomikligi korur. */
	if(function_exists('gm_schema'))gm_schema($db);
	gm_system_schema($db);$config=gm_system_config()['trials'];
	try{$db->beginTransaction();
		$g=$db->prepare('SELECT god_id FROM god_mayhem WHERE player_id=:p FOR UPDATE');$g->execute([':p'=>$pid]);$godId=(int)$g->fetchColumn();if($godId<=0){$db->rollBack();return ['ok'=>false,'code'=>'no_god'];}
		$week=gm_week_key($now);$day=gm_day_key($now);
		$db->prepare('INSERT INTO god_mayhem_trials (player_id,week_key,stage,attempt_day,attempts_today,updated_at)
		              VALUES (:p,:w,1,:d,0,:t) ON DUPLICATE KEY UPDATE player_id=player_id')
		   ->execute([':p'=>$pid,':w'=>$week,':d'=>$day,':t'=>$now]);
		$q=$db->prepare('SELECT * FROM god_mayhem_trials WHERE player_id=:p AND week_key=:w FOR UPDATE');$q->execute([':p'=>$pid,':w'=>$week]);$state=$q->fetch(PDO::FETCH_ASSOC);
		$attempts=(int)$state['attempt_day']===$day?(int)$state['attempts_today']:0;
		if((int)$state['completed']===1){$db->rollBack();return ['ok'=>false,'code'=>'completed'];}
		if($attempts>=(int)$config['daily_attempts']){$db->rollBack();return ['ok'=>false,'code'=>'attempts'];}
		$stage=max(1,(int)$state['stage']);$bonuses=function_exists('gm_player_bonuses')?gm_player_bonuses($db,$player):[];
		$seed=(int)sprintf('%u',crc32($pid.'|'.$week.'|'.$stage.'|'.($attempts+1)));
		$fight=gm_trial_simulate($player,$stage,$bonuses,$seed);$attempts++;
		$newStage=$stage;$best=(int)$state['best_stage'];$completed=(int)$state['completed'];$reward=['favor'=>0,'influence'=>0,'devotion'=>0];$relic=null;
		if($fight['won']){$best=max($best,$stage);$completed=$stage>=count($config['stages'])?1:0;$newStage=$completed?$stage:$stage+1;$def=$config['stages'][$stage];
			$reward=gm_system_award_locked($db,$pid,$godId,(int)$def['favor'],(int)$def['influence'],0,'trial_win','stage_'.$stage,$now);
			$relic=$config['relic_rewards'][$godId][$stage]??null;if($relic){$rank=gm_relic_grant_locked($db,$pid,$relic,$now);gm_system_event($db,$pid,'relic_reward',$godId,$rank,$relic,gm_season_info($now)['key'],$now);}
		}else{gm_system_event($db,$pid,'trial_loss',$godId,$stage,'stage_'.$stage,gm_season_info($now)['key'],$now);}
		$db->prepare('UPDATE god_mayhem_trials SET stage=:s,attempt_day=:d,attempts_today=:a,best_stage=:b,completed=:c,updated_at=:t
		              WHERE player_id=:p AND week_key=:w')->execute([':s'=>$newStage,':d'=>$day,':a'=>$attempts,':b'=>$best,':c'=>$completed,':t'=>$now,':p'=>$pid,':w'=>$week]);
		$db->commit();if(function_exists('gm_flush_cache'))gm_flush_cache($pid);
		return ['ok'=>true,'code'=>$fight['won']?'won':'lost','stage'=>$stage,'fight'=>$fight,'reward'=>$reward,'relic'=>$relic,'attempts_left'=>max(0,(int)$config['daily_attempts']-$attempts)];
	}catch(Throwable $e){if($db->inTransaction())$db->rollBack();return ['ok'=>false,'code'=>'failed'];}
}

}
