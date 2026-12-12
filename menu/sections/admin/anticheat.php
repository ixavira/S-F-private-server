<?php
/** Anti-Cheat operations center. All mutating actions pass through the parent CSRF gate. */

declare(strict_types=1);

/** @var PDO $db @var array $player @var bool $adminPost @var string $csrf */
sf_ac_ensure_schema($db);
$scan = sf_ac_scan_existing_accounts($db);
$economyWorldScans = sf_ei_scan_configured_worlds($db);
$economyScan = $economyWorldScans['worlds'][(int)($GLOBALS['sfServerNo'] ?? 1)] ?? sf_ei_maybe_scan($db);
$adminId = (int) ($player['ID'] ?? 0);

if ($adminPost && $adminErr === '') {
    $action = (string) ($_POST['ac_action'] ?? '');
    try {
        if ($action === 'case_status') {
            $caseId = max(0, (int) ($_POST['case_id'] ?? 0));
            $status = (string) ($_POST['status'] ?? 'reviewing');
            $note = trim((string) ($_POST['note'] ?? ''));
            $st = $db->prepare('SELECT player_id FROM sf_anticheat_cases WHERE id=:id');
            $st->execute([':id' => $caseId]);
            $targetId = (int) $st->fetchColumn();
            if ($targetId > 0 && sf_ac_case_action($db, $caseId, $adminId, $status, $note)) {
                sf_admin_audit($db, $player, 'anticheat.case.' . $status, $targetId, ['case' => $caseId, 'note' => $note]);
                $adminMsg = 'Case status updated.';
            } else { $adminErr = 'The case could not be updated.'; }
        } elseif ($action === 'restrict') {
            $targetId = max(0, (int) ($_POST['player_id'] ?? 0));
            $minutes = max(0, min(10080, (int) ($_POST['minutes'] ?? 60)));
            if ($targetId <= 0 || $targetId === $adminId) throw new RuntimeException('Invalid or self target.');
            $until = $minutes > 0 ? time() + ($minutes * 60) : 0;
            $st = $db->prepare('UPDATE sf_anticheat_profiles SET restricted_until=:u WHERE player_id=:p');
            $st->execute([':u' => $until, ':p' => $targetId]);
            sf_admin_audit($db, $player, 'anticheat.restrict', $targetId, ['minutes' => $minutes]);
            $adminMsg = $minutes > 0 ? 'Temporary request restriction applied.' : 'Request restriction removed.';
        } elseif ($action === 'ban') {
            $targetId = max(0, (int) ($_POST['player_id'] ?? 0));
            $kind = (string) ($_POST['kind'] ?? 'account');
            $hours = max(0, min(8760, (int) ($_POST['hours'] ?? 0)));
            $reason = trim((string) ($_POST['reason'] ?? 'Anti-Cheat review'));
            if ($targetId <= 0 || $targetId === $adminId) throw new RuntimeException('Invalid or self target.');
            if (sf_ac_apply_ban($db, $targetId, $kind, $adminId, $reason, $hours * 3600)) {
                sf_admin_audit($db, $player, 'anticheat.ban.' . $kind, $targetId, ['hours' => $hours, 'reason' => $reason]);
                $adminMsg = ucfirst($kind) . ' ban applied.';
            } else { $adminErr = 'Ban was not applied. The signal may be unavailable or shared with your admin account.'; }
        } elseif ($action === 'revoke_ban') {
            $banId = max(0, (int) ($_POST['ban_id'] ?? 0));
            $st = $db->prepare('SELECT player_id,identity_kind FROM sf_anticheat_bans WHERE id=:id');
            $st->execute([':id' => $banId]);
            $ban = $st->fetch(PDO::FETCH_ASSOC) ?: [];
            if (sf_ac_revoke_ban($db, $banId, $adminId)) {
                sf_admin_audit($db, $player, 'anticheat.unban.' . (string) ($ban['identity_kind'] ?? ''), (int) ($ban['player_id'] ?? 0), ['ban' => $banId]);
                $adminMsg = 'Ban revoked.';
            } else { $adminErr = 'Ban could not be revoked.'; }
        } elseif ($action === 'scan_economy') {
            $economyScan = sf_ei_maybe_scan($db, true);
            $economyWorldScans['worlds'][(int)($GLOBALS['sfServerNo'] ?? 1)] = $economyScan;
            sf_admin_audit($db, $player, 'anticheat.economy.scan', 0, $economyScan);
            if ($economyScan['error'] !== '') {
                throw new RuntimeException('Economy scan failed: ' . $economyScan['error']);
            }
            $adminMsg = number_format((int)$economyScan['candidates']) . ' proven finding(s) reviewed; '
                . number_format((int)$economyScan['corrected_mush']) . ' mushroom(s) corrected.';
        } elseif ($action === 'scan_all_economy') {
            $economyWorldScans = sf_ei_scan_configured_worlds($db, true);
            sf_admin_audit($db, $player, 'anticheat.economy.scan_all_worlds', 0, $economyWorldScans);
            $adminMsg = count($economyWorldScans['worlds']) . ' world(s) scanned; '
                . number_format((int)$economyWorldScans['corrected_mush']) . ' mushroom(s) corrected and '
                . number_format((int)$economyWorldScans['review_flags']) . ' review alert(s) opened.';
            if ($economyWorldScans['errors'] > 0) {
                $adminMsg .= ' ' . (int)$economyWorldScans['errors'] . ' world connection/scan error(s) require attention.';
            }
        } elseif ($action === 'clear_activity_logs') {
            if ((string) ($_POST['confirm'] ?? '') !== 'CLEAR LOGS') {
                throw new RuntimeException('Type CLEAR LOGS in the confirmation box.');
            }
            sf_ei_maybe_scan($db, true);
            $deleted = sf_ac_clear_activity_logs($db);
            $deletedTotal = array_sum($deleted);
            sf_admin_audit($db, $player, 'anticheat.activity_logs.clear', 0, [
                'deleted_rows' => $deletedTotal,
                'tables' => $deleted,
            ]);
            $adminMsg = number_format($deletedTotal) . ' Anti-Cheat activity log row(s) cleared.';
        }
    } catch (Throwable $e) {
        $adminErr = $e->getMessage();
    }
}

$validSeverity = ['','low','medium','high','critical'];
$validStatus = ['','open','reviewing','watched','dismissed','closed'];
$fSeverity = in_array((string) ($_GET['severity'] ?? ''), $validSeverity, true) ? (string) ($_GET['severity'] ?? '') : '';
$fStatus = in_array((string) ($_GET['status'] ?? 'open'), $validStatus, true) ? (string) ($_GET['status'] ?? 'open') : 'open';
$fRule = preg_match('/^[a-z0-9_]{0,96}$/', (string) ($_GET['rule'] ?? '')) ? (string) ($_GET['rule'] ?? '') : '';
$fPlayer = max(0, (int) ($_GET['player'] ?? 0));
$detailCaseId = max(0, (int) ($_GET['case'] ?? 0));
$page = max(1, (int) ($_GET['pg'] ?? 1));
$per = 40;

$scalar = static function (PDO $db, string $sql, array $args = []): int {
    try { $st=$db->prepare($sql);$st->execute($args);return (int)$st->fetchColumn(); } catch(Throwable $e) { return 0; }
};
$openCritical = $scalar($db, "SELECT COUNT(*) FROM sf_anticheat_cases WHERE status IN ('open','reviewing','watched') AND severity='critical'");
$openHigh = $scalar($db, "SELECT COUNT(*) FROM sf_anticheat_cases WHERE status IN ('open','reviewing','watched') AND severity='high'");
$blocked24 = $scalar($db, "SELECT COALESCE(SUM(blocked_count),0) FROM sf_anticheat_daily WHERE day_date>=CURDATE()-INTERVAL 1 DAY");
$tracked24 = $scalar($db, "SELECT COUNT(*) FROM sf_anticheat_requests WHERE started_at>=NOW()-INTERVAL 1 DAY");
$activeBansCount = $scalar($db, 'SELECT COUNT(*) FROM sf_anticheat_bans WHERE revoked_at=0 AND (expires_at=0 OR expires_at>:n)', [':n'=>time()]);
$economySummary = sf_ei_summary($db);
$economyCorrections = [];
try {
    $economyCorrections = $db->query("SELECT c.*,p.name,p.lvl FROM sf_economy_integrity_corrections c
        LEFT JOIN players p ON p.ID=c.player_id ORDER BY c.id DESC LIMIT 50")->fetchAll(PDO::FETCH_ASSOC) ?: [];
} catch (Throwable $e) { }

$rules = [];
try { $rules=$db->query('SELECT rule_code,COUNT(*) c FROM sf_anticheat_events GROUP BY rule_code ORDER BY c DESC,rule_code')->fetchAll(PDO::FETCH_ASSOC)?:[]; } catch(Throwable $e) {}

$where=[];$bind=[];
if($fSeverity!==''){$where[]='c.severity=:sev';$bind[':sev']=$fSeverity;}
if($fStatus!==''){$where[]='c.status=:status';$bind[':status']=$fStatus;}
if($fPlayer>0){$where[]='c.player_id=:player';$bind[':player']=$fPlayer;}
if($fRule!==''){$where[]='EXISTS(SELECT 1 FROM sf_anticheat_events er WHERE er.case_id=c.id AND er.rule_code=:rule)';$bind[':rule']=$fRule;}
$whereSql=$where?' WHERE '.implode(' AND ',$where):'';
$count=$db->prepare('SELECT COUNT(*) FROM sf_anticheat_cases c'.$whereSql);$count->execute($bind);$total=(int)$count->fetchColumn();
$sql="SELECT c.*,p.name,p.lvl,p.silver,p.mush,p.questsdone,p.fightswon,p.fortresswon,
             pr.first_seen_at,pr.registered_at,pr.last_seen_at AS profile_last_seen,pr.restricted_until,
             d.request_count AS day_requests,d.quest_count AS day_quests,d.arena_win_count AS day_arena_wins,
             d.level_gain AS day_levels,d.exp_gain AS day_exp,d.silver_gain AS day_silver_gain,d.silver_spend AS day_silver_spend
      FROM sf_anticheat_cases c
      LEFT JOIN players p ON p.ID=c.player_id
      LEFT JOIN sf_anticheat_profiles pr ON pr.player_id=c.player_id
      LEFT JOIN sf_anticheat_daily d ON d.player_id=c.player_id AND d.day_date=CURDATE()
      $whereSql ORDER BY FIELD(c.severity,'critical','high','medium','low'),c.score DESC,c.last_seen_at DESC LIMIT $per OFFSET ".(($page-1)*$per);
$st=$db->prepare($sql);$st->execute($bind);$cases=$st->fetchAll(PDO::FETCH_ASSOC)?:[];

$detail=null;$events=[];$requests=[];$sources=[];$bans=[];$links=[];$auth=[];$historical=[];$economyHistory=[];
if($detailCaseId>0){
    $st=$db->prepare("SELECT c.*,p.name,p.lvl,p.silver,p.mush,p.exp,p.questsdone,p.fightswon,p.fortresswon,pr.first_seen_at,pr.registered_at,pr.last_seen_at AS profile_last_seen,pr.restricted_until FROM sf_anticheat_cases c LEFT JOIN players p ON p.ID=c.player_id LEFT JOIN sf_anticheat_profiles pr ON pr.player_id=c.player_id WHERE c.id=:id");$st->execute([':id'=>$detailCaseId]);$detail=$st->fetch(PDO::FETCH_ASSOC)?:null;
    if($detail){$pid=(int)$detail['player_id'];
        $st=$db->prepare('SELECT * FROM sf_anticheat_events WHERE case_id=:c ORDER BY id DESC LIMIT 100');$st->execute([':c'=>$detailCaseId]);$events=$st->fetchAll(PDO::FETCH_ASSOC)?:[];
        $st=$db->prepare('SELECT id,act,started_at,duration_ms,outcome,delta_json,risk_score,rules_json FROM sf_anticheat_requests WHERE player_id=:p ORDER BY id DESC LIMIT 100');$st->execute([':p'=>$pid]);$requests=$st->fetchAll(PDO::FETCH_ASSOC)?:[];
        $st=$db->prepare("SELECT act,field_name,COUNT(*) changes,SUM(CASE WHEN delta_value>0 THEN delta_value ELSE 0 END) gained,SUM(CASE WHEN delta_value<0 THEN -delta_value ELSE 0 END) spent,MAX(created_at) last_at FROM sf_anticheat_ledger WHERE player_id=:p GROUP BY act,field_name ORDER BY last_at DESC LIMIT 100");$st->execute([':p'=>$pid]);$sources=$st->fetchAll(PDO::FETCH_ASSOC)?:[];
        $st=$db->prepare('SELECT id,identity_kind,reason,created_by,created_at,expires_at FROM sf_anticheat_bans WHERE player_id=:p AND revoked_at=0 AND (expires_at=0 OR expires_at>:n) ORDER BY id DESC');$st->execute([':p'=>$pid,':n'=>time()]);$bans=$st->fetchAll(PDO::FETCH_ASSOC)?:[];
        $st=$db->prepare("SELECT base.identity_kind,COUNT(DISTINCT other.player_id) linked_accounts FROM sf_anticheat_identities base JOIN sf_anticheat_identities other ON other.identity_kind=base.identity_kind AND other.identity_hash=base.identity_hash WHERE base.player_id=:p AND base.identity_kind IN ('ip','device') GROUP BY base.identity_kind");$st->execute([':p'=>$pid]);$links=$st->fetchAll(PDO::FETCH_ASSOC)?:[];
        $st=$db->prepare('SELECT attempt_type,outcome,COUNT(*) c,MIN(created_at) first_at,MAX(created_at) last_at FROM sf_anticheat_auth_attempts WHERE player_id=:p GROUP BY attempt_type,outcome ORDER BY last_at DESC');$st->execute([':p'=>$pid]);$auth=$st->fetchAll(PDO::FETCH_ASSOC)?:[];
		$st=$db->prepare('SELECT * FROM sf_economy_integrity_corrections WHERE player_id=:p ORDER BY id DESC LIMIT 50');$st->execute([':p'=>$pid]);$economyHistory=$st->fetchAll(PDO::FETCH_ASSOC)?:[];
		$historyChecks=[
			['Crypto/webshop orders',"SELECT COUNT(*) c,MAX(granted_at) last_at FROM shop_orders WHERE player_id=:p AND granted_at>0",'c'],
			['Approved gift cards',"SELECT COUNT(*) c,COALESCE(SUM(mush),0) total,MAX(reviewed_at) last_at FROM rewarble_codes WHERE player_id=:p AND status='approved'",'total'],
			['Level milestone claims','SELECT COUNT(*) c,MAX(claimed_at) last_at FROM shop_level_claims WHERE player_id=:p','c'],
			['Donation milestone claims','SELECT COUNT(*) c,MAX(claimed_at) last_at FROM shop_donation_claims WHERE player_id=:p','c'],
			['Claimed giveaway wins','SELECT COUNT(*) c,MAX(claimed_at) last_at FROM sf_giveaway_wins WHERE player_id=:p AND claimed_at>0','c'],
			['Premium gift claims','SELECT COUNT(*) c,MAX(claimed_at) last_at FROM premium_gift_claims WHERE player_id=:p AND claimed_at>0','c'],
			['Admin currency adjustments',"SELECT COUNT(*) c,MAX(created_at) last_at FROM admin_audit WHERE target_id=:p AND action='player.currency'",'c'],
		];
		foreach($historyChecks as [$label,$hsql,$valueKey]){try{$hst=$db->prepare($hsql);$hst->execute([':p'=>$pid]);$hr=$hst->fetch(PDO::FETCH_ASSOC)?:[];$historical[]=['label'=>$label,'count'=>(int)($hr['c']??0),'value'=>(string)($hr[$valueKey]??0),'last_at'=>(int)($hr['last_at']??0)];}catch(Throwable $e){}}
    }
}

$qs=static function(array $over=[])use($fSeverity,$fStatus,$fRule,$fPlayer,$page):string{$q=array_merge(['s'=>'admin','p'=>'anticheat','severity'=>$fSeverity,'status'=>$fStatus,'rule'=>$fRule,'player'=>$fPlayer?:'','pg'=>$page],$over);return'?'.http_build_query(array_filter($q,static fn($v)=>$v!==''&&$v!==0));};
$age=static function(?int $ts):string{if(!$ts)return'Unknown';$s=max(0,time()-$ts);if($s<3600)return intdiv($s,60).'m';if($s<86400)return intdiv($s,3600).'h';return intdiv($s,86400).'d';};
$deltaText=static function(?string $json):string{$d=json_decode((string)$json,true);if(!is_array($d)||!$d)return'-';$p=[];foreach($d as $k=>$v)$p[]=$k.':'.((int)$v>0?'+':'').$v;return implode(' | ',$p);};
?>

<h2>Anti-Cheat operations center</h2>
<p class="hint">Every authenticated action is reconciled against its before/after state. Raw passwords, session IDs, payment data and e-mail addresses are never stored. Browser/device bans use a persistent browser signal; browsers do not expose a trustworthy hardware ID.</p>
<?php if($adminMsg!==''):?><div class="msg"><?=e($adminMsg)?></div><?php endif;?>
<?php if($adminErr!==''):?><div class="msg error"><?=e($adminErr)?></div><?php endif;?>

<div class="adm-grid">
  <div class="adm-kpi<?= $openCritical>0?' warn':''?>"><b><?=sf_admin_n($openCritical)?></b><span>Open critical</span></div>
  <div class="adm-kpi<?= $openHigh>0?' warn':''?>"><b><?=sf_admin_n($openHigh)?></b><span>Open high</span></div>
  <div class="adm-kpi"><b><?=sf_admin_n($blocked24)?></b><span>Blocked (24h)</span></div>
  <div class="adm-kpi"><b><?=sf_admin_n($tracked24)?></b><span>Requests tracked (24h)</span></div>
  <div class="adm-kpi"><b><?=sf_admin_n($activeBansCount)?></b><span>Active bans</span></div>
  <div class="adm-kpi<?=((int)$economySummary['corrected_mush'])>0?' warn':''?>"><b><?=sf_admin_n((int)$economySummary['corrected_mush'])?></b><span>Proven mushrooms corrected</span></div>
</div>

<div class="panel" style="margin-top:12px">
  <h3>Economy integrity</h3>
  <p class="adm-note">Automatic reconciliation uses only the immutable server ledger. It removes the still-present excess from oversized mushroom-gambling wins; webshop purchases, gift cards, premium rewards and every other legitimate positive source are excluded. Every finding opens an Anti-Cheat case and can trigger the configured Discord Anti-Cheat webhook.</p>
  <div class="btnrow">
    <form method="post"><input type="hidden" name="t" value="<?=e($csrf)?>"><input type="hidden" name="ac_action" value="scan_economy"><button class="btn" type="submit">Scan this world now</button></form>
    <form method="post"><input type="hidden" name="t" value="<?=e($csrf)?>"><input type="hidden" name="ac_action" value="scan_all_economy"><button class="btn" type="submit">Scan all configured worlds</button></form>
    <span class="hint">Last run: <?=e((string)$economySummary['last_status'])?><?=((int)$economySummary['last_completed_at'])>0?' · '.e(date('Y-m-d H:i:s',(int)$economySummary['last_completed_at'])):''?> · <?=sf_admin_n((int)$economySummary['findings'])?> finding(s) · <?=sf_admin_n((int)$economySummary['unrecovered_mush'])?> unrecovered</span>
  </div>
  <?php if((string)$economySummary['last_error']!==''):?><p class="msg error"><?=e((string)$economySummary['last_error'])?></p><?php endif;?>
  <?php if(!empty($economyWorldScans['worlds'])):?><div class="adm-scroll" style="margin-top:10px"><table class="adm-tbl"><thead><tr><th>World</th><th>Scheduler</th><th>Findings</th><th>Corrected</th><th>Review alerts</th><th>Error</th></tr></thead><tbody><?php foreach($economyWorldScans['worlds'] as $worldNo=>$worldRun):?><tr><td><b>World<?=(int)$worldNo?></b></td><td><?=!empty($worldRun['ran'])?'ran now':'waiting / already current'?></td><td><?=sf_admin_n((int)($worldRun['candidates']??0))?></td><td><?=sf_admin_n((int)($worldRun['corrected_mush']??0))?></td><td><?=sf_admin_n((int)($worldRun['review_flags']??0))?></td><td class="hint"><?=e((string)($worldRun['error']??''))?></td></tr><?php endforeach;?></tbody></table></div><?php endif;?>
</div>

<?php if($economyCorrections):?>
<h3 style="margin-top:16px">Recent economy findings</h3>
<div class="panel adm-scroll"><table class="adm-tbl"><thead><tr><th>When</th><th>Player</th><th>Level</th><th>Oversized wins</th><th>Proven excess</th><th>Corrected</th><th>After</th><th>Unrecovered</th></tr></thead><tbody>
<?php foreach($economyCorrections as $c):?><tr><td><?=e(date('Y-m-d H:i:s',(int)$c['created_at']))?></td><td><b><?=e((string)($c['name']??('#'.$c['player_id'])))?></b><div class="hint">#<?=(int)$c['player_id']?></div></td><td><?=(int)($c['lvl']??0)?></td><td><?=(int)$c['offending_wins']?></td><td><?=sf_admin_n((int)$c['gross_excess_mush'])?></td><td><b><?=sf_admin_n((int)$c['corrected_mush'])?></b></td><td><?=sf_admin_n((int)$c['after_mush'])?></td><td><?=sf_admin_n((int)$c['unrecovered_mush'])?></td></tr><?php endforeach;?>
</tbody></table></div>
<?php endif;?>

<h3 style="margin-top:16px">Log maintenance</h3>
<div class="panel">
  <p>High-volume Anti-Cheat activity history can be cleared here.</p>
  <form method="post" class="adm-form" style="margin-top:10px">
    <input type="hidden" name="t" value="<?=e($csrf)?>">
    <input type="hidden" name="ac_action" value="clear_activity_logs">
    <div><label>Type CLEAR LOGS to confirm</label><input type="text" name="confirm" placeholder="CLEAR LOGS" autocomplete="off"></div>
    <div><button class="btn adm-danger" type="submit">Clear activity logs</button></div>
  </form>
  <p class="adm-note">Clears gameplay request history, value-change ledger, daily counters and authentication attempts. Suspicion cases and their evidence, active bans, restrictions, identity links, rate limits and active game state are preserved. New activity continues to be recorded immediately.</p>
</div>

<form class="panel adm-form" method="get" style="margin:12px 0">
  <input type="hidden" name="s" value="admin"><input type="hidden" name="p" value="anticheat">
  <div><label>Severity</label><select name="severity"><?php foreach($validSeverity as $v):?><option value="<?=e($v)?>" <?=$fSeverity===$v?'selected':''?>><?=e($v===''?'All':ucfirst($v))?></option><?php endforeach;?></select></div>
  <div><label>Status</label><select name="status"><?php foreach($validStatus as $v):?><option value="<?=e($v)?>" <?=$fStatus===$v?'selected':''?>><?=e($v===''?'All':ucfirst($v))?></option><?php endforeach;?></select></div>
  <div><label>Rule</label><select name="rule"><option value="">All</option><?php foreach($rules as $r):$rc=(string)$r['rule_code'];?><option value="<?=e($rc)?>" <?=$fRule===$rc?'selected':''?>><?=e($rc)?> (<?=(int)$r['c']?>)</option><?php endforeach;?></select></div>
  <div><label>Player ID</label><input type="number" name="player" min="0" value="<?=$fPlayer?:''?>"></div>
  <div><button class="btn" type="submit">Filter</button></div>
</form>

<?php if($detail): $pid=(int)$detail['player_id']; ?>
<div class="panel" style="margin-bottom:14px">
  <h3>Case #<?=(int)$detail['id']?>: <?=e((string)($detail['name']??('#'.$pid)))?></h3>
  <div class="adm-grid">
    <div class="adm-kpi"><b><?=e(strtoupper((string)$detail['severity']))?></b><span>Severity / score <?=(int)$detail['score']?></span></div>
    <div class="adm-kpi"><b><?=sf_admin_n((int)$detail['lvl'])?></b><span>Level</span></div>
    <div class="adm-kpi"><b><?=sf_admin_n(((int)$detail['silver'])/100)?></b><span>Gold</span></div>
    <div class="adm-kpi"><b><?=sf_admin_n((int)$detail['mush'])?></b><span>Mushrooms</span></div>
    <div class="adm-kpi"><b><?=e($age((int)($detail['registered_at']??0)))?></b><span><?=empty($detail['registered_at'])?'Observed since install':'Exact account age'?></span></div>
    <div class="adm-kpi"><b><?=sf_admin_n((int)$detail['evidence_count'])?></b><span>Evidence events</span></div>
  </div>
  <p class="adm-note">Recorded counters: quests <?=sf_admin_n((int)$detail['questsdone'])?>, arena wins <?=sf_admin_n((int)$detail['fightswon'])?>, fortress wins <?=sf_admin_n((int)$detail['fortresswon'])?>. Pre-installation accounts have no exact registration timestamp; the panel labels them as observed, never as newly registered.</p>
  <?php if($links):?><p class="adm-note">Identity correlation: <?php foreach($links as $l):?><?=e((string)$l['identity_kind'])?> signal linked to <?=sf_admin_n((int)$l['linked_accounts'])?> account(s). <?php endforeach;?></p><?php endif;?>

  <form method="post" class="adm-form" style="margin-top:10px"><input type="hidden" name="t" value="<?=e($csrf)?>"><input type="hidden" name="ac_action" value="case_status"><input type="hidden" name="case_id" value="<?=(int)$detail['id']?>">
    <div><label>Review status</label><select name="status"><?php foreach(array_slice($validStatus,1) as $v):?><option value="<?=e($v)?>" <?=(string)$detail['status']===$v?'selected':''?>><?=e(ucfirst($v))?></option><?php endforeach;?></select></div>
    <div><label>Review note</label><input name="note" maxlength="500" value="<?=e((string)($detail['review_note']??''))?>"></div><div><button class="btn" type="submit">Save review</button></div>
  </form>
  <form method="post" class="adm-form" style="margin-top:10px"><input type="hidden" name="t" value="<?=e($csrf)?>"><input type="hidden" name="ac_action" value="restrict"><input type="hidden" name="player_id" value="<?=$pid?>">
    <div><label>Request restriction</label><select name="minutes"><option value="60">1 hour</option><option value="1440">24 hours</option><option value="10080">7 days</option><option value="0">Remove restriction</option></select></div><div><button class="btn" type="submit">Apply restriction</button></div>
  </form>
  <form method="post" class="adm-form" style="margin-top:10px"><input type="hidden" name="t" value="<?=e($csrf)?>"><input type="hidden" name="ac_action" value="ban"><input type="hidden" name="player_id" value="<?=$pid?>">
    <div><label>Ban signal</label><select name="kind"><option value="account">Account</option><option value="device">Browser/device signal</option><option value="ip">Last observed IP</option></select></div>
    <div><label>Duration</label><select name="hours"><option value="24">24 hours</option><option value="168">7 days</option><option value="720">30 days</option><option value="0">Permanent</option></select></div>
    <div><label>Reason</label><input name="reason" maxlength="500" required value="Anti-Cheat case #<?=(int)$detail['id']?>"></div><div><button class="btn adm-danger" type="submit">Apply ban</button></div>
  </form>
</div>

<?php if($bans):?><h3>Active enforcement</h3><div class="panel adm-scroll"><table class="adm-tbl"><thead><tr><th>Type</th><th>Reason</th><th>Created</th><th>Expires</th><th></th></tr></thead><tbody><?php foreach($bans as $b):?><tr><td><?=e((string)$b['identity_kind'])?></td><td><?=e((string)$b['reason'])?></td><td><?=e(date('Y-m-d H:i',(int)$b['created_at']))?></td><td><?=((int)$b['expires_at'])>0?e(date('Y-m-d H:i',(int)$b['expires_at'])):'Permanent'?></td><td><form method="post"><input type="hidden" name="t" value="<?=e($csrf)?>"><input type="hidden" name="ac_action" value="revoke_ban"><input type="hidden" name="ban_id" value="<?=(int)$b['id']?>"><button class="btn" type="submit">Revoke</button></form></td></tr><?php endforeach;?></tbody></table></div><?php endif;?>

<h3 style="margin-top:16px">Detected evidence</h3><div class="panel adm-scroll"><table class="adm-tbl"><thead><tr><th>When</th><th>Rule</th><th>Severity</th><th>Action</th><th>Reason</th><th>Evidence</th></tr></thead><tbody><?php foreach($events as $ev):?><tr><td><?=e(date('Y-m-d H:i:s',(int)$ev['created_at']))?></td><td><b><?=e((string)$ev['rule_code'])?></b></td><td><?=e((string)$ev['severity'])?> +<?=(int)$ev['score']?></td><td><?=e((string)$ev['act'])?></td><td><?=e((string)$ev['summary'])?></td><td class="hint"><?=e(mb_substr((string)$ev['evidence_json'],0,300))?></td></tr><?php endforeach;?></tbody></table></div>

<?php if($economyHistory):?><h3 style="margin-top:16px">Economy correction history</h3><div class="panel adm-scroll"><table class="adm-tbl"><thead><tr><th>When</th><th>Proven excess</th><th>Consumed before scan</th><th>Corrected</th><th>Before</th><th>After</th><th>Ledger range</th></tr></thead><tbody><?php foreach($economyHistory as $h):?><tr><td><?=e(date('Y-m-d H:i:s',(int)$h['created_at']))?></td><td><?=sf_admin_n((int)$h['gross_excess_mush'])?></td><td><?=sf_admin_n((int)$h['consumed_excess_mush'])?></td><td><b><?=sf_admin_n((int)$h['corrected_mush'])?></b></td><td><?=sf_admin_n((int)$h['before_mush'])?></td><td><?=sf_admin_n((int)$h['after_mush'])?></td><td>#<?=(int)$h['first_offending_ledger_id']?> → #<?=(int)$h['source_last_ledger_id']?></td></tr><?php endforeach;?></tbody></table></div><?php endif;?>

<h3 style="margin-top:16px">Value source reconciliation</h3><p class="adm-note">For every tracked field: which server action changed it, how often, total gain/spend and last time. Historical provenance before installation is explicitly marked unknown.</p><div class="panel adm-scroll"><table class="adm-tbl"><thead><tr><th>Source action</th><th>Field</th><th>Changes</th><th>Gained</th><th>Spent</th><th>Last</th></tr></thead><tbody><?php foreach($sources as $s):?><tr><td><b><?=e((string)$s['act'])?></b></td><td><?=e((string)$s['field_name'])?></td><td><?=(int)$s['changes']?></td><td><?=e((string)$s['gained'])?></td><td><?=e((string)$s['spent'])?></td><td><?=e(date('Y-m-d H:i:s',(int)$s['last_at']))?></td></tr><?php endforeach;?></tbody></table></div>

<h3 style="margin-top:16px">Pre-ledger source records</h3><p class="adm-note">These existing claim/order/audit tables can support historical reconciliation, but they cannot prove every old gameplay gain because detailed gameplay logging was not enabled before this installation.</p><div class="panel adm-scroll"><table class="adm-tbl"><thead><tr><th>Source</th><th>Records</th><th>Amount / count</th><th>Last</th></tr></thead><tbody><?php foreach($historical as $h):?><tr><td><?=e((string)$h['label'])?></td><td><?=(int)$h['count']?></td><td><?=e((string)$h['value'])?></td><td><?=((int)$h['last_at'])>0?e(date('Y-m-d H:i:s',(int)$h['last_at'])):'-'?></td></tr><?php endforeach;?></tbody></table></div>

<h3 style="margin-top:16px">Last 100 gameplay requests</h3><div class="panel adm-scroll"><table class="adm-tbl"><thead><tr><th>When</th><th>Action</th><th>Outcome</th><th>Duration</th><th>State delta</th></tr></thead><tbody><?php foreach($requests as $r):?><tr><td><?=e((string)$r['started_at'])?></td><td><b><?=e((string)$r['act'])?></b></td><td><?=e((string)$r['outcome'])?></td><td><?=(int)$r['duration_ms']?> ms</td><td class="hint"><?=e($deltaText((string)$r['delta_json']))?></td></tr><?php endforeach;?></tbody></table></div>

<?php if($auth):?><h3 style="margin-top:16px">Authentication history</h3><div class="panel adm-scroll"><table class="adm-tbl"><thead><tr><th>Type</th><th>Outcome</th><th>Count</th><th>First</th><th>Last</th></tr></thead><tbody><?php foreach($auth as $a):?><tr><td><?=e((string)$a['attempt_type'])?></td><td><?=e((string)$a['outcome'])?></td><td><?=(int)$a['c']?></td><td><?=e(date('Y-m-d H:i:s',(int)$a['first_at']))?></td><td><?=e(date('Y-m-d H:i:s',(int)$a['last_at']))?></td></tr><?php endforeach;?></tbody></table></div><?php endif;?>
<p style="margin-top:12px"><a class="btn" href="<?=e($qs(['case'=>'']))?>">Back to queue</a></p>
<?php endif; ?>

<h3 style="margin-top:16px">Suspicion queue</h3>
<div class="panel adm-scroll"><table class="adm-tbl"><thead><tr><th>Player</th><th>Severity</th><th>Status</th><th>Reasons</th><th>Account time</th><th>Current</th><th>Today</th><th>Last evidence</th></tr></thead><tbody>
<?php if(!$cases):?><tr><td colspan="8" class="empty">No cases match this filter.</td></tr><?php endif;?>
<?php foreach($cases as $c):$reasons=json_decode((string)$c['reasons_json'],true);$reasonNames=is_array($reasons)?array_keys($reasons):[];?><tr>
  <td><a href="<?=e($qs(['case'=>(int)$c['id']]))?>"><b><?=e((string)($c['name']??('#'.$c['player_id'])))?></b></a><div class="hint">#<?=(int)$c['player_id']?> / case #<?=(int)$c['id']?></div></td>
  <td><b><?=e(strtoupper((string)$c['severity']))?></b><div class="hint">score <?=(int)$c['score']?></div></td><td><?=e((string)$c['status'])?></td>
  <td><?=e(implode(', ',array_slice($reasonNames,0,4)))?><div class="hint"><?=sf_admin_n((int)$c['evidence_count'])?> event(s)</div></td>
  <td><?=empty($c['registered_at'])?'Observed '.$age((int)$c['first_seen_at']):'Exact '.$age((int)$c['registered_at'])?></td>
  <td>Lv <?=sf_admin_n((int)$c['lvl'])?><div class="hint"><?=sf_admin_n(((int)$c['silver'])/100)?> gold / <?=sf_admin_n((int)$c['mush'])?> mush</div></td>
  <td><?=sf_admin_n((int)($c['day_requests']??0))?> req<div class="hint">+<?=sf_admin_n((int)($c['day_levels']??0))?> lv / <?=sf_admin_n((int)($c['day_quests']??0))?> quest / <?=sf_admin_n((int)($c['day_arena_wins']??0))?> arena</div></td>
  <td><?=e(date('Y-m-d H:i',(int)$c['last_seen_at']))?></td>
</tr><?php endforeach;?></tbody></table></div>
<?php $pages=max(1,(int)ceil($total/$per));if($pages>1):?><div class="btnrow" style="margin-top:10px"><?php if($page>1):?><a class="btn" href="<?=e($qs(['pg'=>$page-1]))?>">Newer</a><?php endif;?><span class="hint">Page <?=$page?> / <?=$pages?> (<?=sf_admin_n($total)?> cases)</span><?php if($page<$pages):?><a class="btn" href="<?=e($qs(['pg'=>$page+1]))?>">Older</a><?php endif;?></div><?php endif;?>
