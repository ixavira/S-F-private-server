<?php
/**
 * shop/pages/godmayhem.php — GOD MAYHEM (ROADMAP Web Shop md.6)
 *
 * Çekirdek mantık `sf/godmayhem.php`'de (oyun tarafı da aynı kaynağı kullanacak).
 * Bu dosya yalnız arayüz + satın alma akışı.
 *
 * Tum listelenen upgrade'lerin oyun ici etkileri baglidir. Bu sayfa yalniz
 * guvenli secim/satin alma akisini ve oyuncuya donen durum bilgisini yonetir.
 */

declare(strict_types=1);

require_once __DIR__ . '/../../sf/godmayhem.php';

$pid   = (int) $player['ID'];
$GM    = gm_config();
$minLvl = (int) $GM['min_level'];
$lvl   = (int) ($player['lvl'] ?? 0);

gm_schema($db);
gm_system_schema($db);
gm_settle_previous_season($db);

/* ─── Guvenli POST akislari ───────────────────────────────────────────── */
$action = (string) ($_POST['action'] ?? '');
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $action !== '') {
	if (!gm_csrf_ok($pid, $action, (string) ($_POST['t'] ?? ''))) {
		$msg = ['type' => 'err', 'text' => 'Your session token expired. Refresh the page and try again.'];
	} elseif ($lvl < $minLvl) {
		$msg = ['type' => 'err', 'text' => 'You must be level ' . nf($minLvl) . ' to enter God Mayhem.'];
	} elseif ($action === 'choosegod') {
		$god = (int) ($_POST['god'] ?? 0);
		if (!isset($GM['gods'][$god])) {
			$msg = ['type' => 'err', 'text' => 'Pick a god.'];
		} else {
			$result = gm_choose_god($db, $pid, $god);
			if ($result['ok']) {
				$msg = ['type' => 'ok', 'text' => $GM['gods'][$god]['name'] . ' accepts your devotion.'];
			} elseif ($result['code'] === 'already_chosen') {
				$actual = (int) $result['god_id'];
				$name = $GM['gods'][$actual]['name'] ?? 'your current god';
				$msg = ['type' => 'err', 'text' => 'You already serve ' . $name . '. That choice is final.'];
			} else {
				$msg = ['type' => 'err', 'text' => 'Could not join, please try again.'];
			}
		}
	} elseif ($action === 'buyupgrade') {
		$key = (string) ($_POST['key'] ?? '');
		$result = gm_buy_upgrade($db, $player, $key);
		if ($result['ok']) {
			$msg = ['type' => 'ok', 'text' => $GM['upgrades'][$key]['label'] . ' raised to level ' . (int) $result['level'] . '.'];
		} elseif ($result['code'] === 'no_god') {
			$msg = ['type' => 'err', 'text' => 'Choose a god first.'];
		} elseif ($result['code'] === 'unknown') {
			$msg = ['type' => 'err', 'text' => 'Unknown upgrade.'];
		} elseif ($result['code'] === 'max') {
			$msg = ['type' => 'err', 'text' => 'That upgrade is already at maximum. No devotion was spent.'];
		} elseif ($result['code'] === 'not_enough') {
			$missing = max(0, (int) $result['cost'] - (int) $result['available']);
			$msg = ['type' => 'err', 'text' => 'Not enough devotion — you need ' . nf($missing) . ' more.'];
		} else {
			$msg = ['type' => 'err', 'text' => 'Upgrade failed, please try again. No devotion was spent.'];
		}
	} elseif ($action === 'worship') {
		$result = gm_worship($db, $pid);
		if ($result['ok']) {
			$reward = $result['reward'] ?? ['favor'=>0,'influence'=>0];
			$msg = ['type' => 'ok', 'text' => 'Daily worship renewed: +' . (int)$reward['favor'] . ' Favor, +' . (int)$reward['influence'] . ' Influence. Your loyalty is full.'];
		} elseif ($result['code'] === 'already') {
			$msg = ['type' => 'err', 'text' => 'You have already renewed your devotion today.'];
		} else {
			$msg = ['type' => 'err', 'text' => 'Devotion could not be renewed, please try again.'];
		}
	} elseif ($action === 'contract_choose') {
		$result = gm_contract_choose($db, $player, (string)($_POST['key'] ?? ''));
		$msg = $result['ok']
			? ['type'=>'ok','text'=>'Weekly contract accepted. Only progress earned from now on counts.']
			: ['type'=>'err','text'=>$result['code']==='already'?'You already chose a contract this week.':'That contract could not be accepted.'];
	} elseif ($action === 'contract_claim') {
		$result = gm_contract_claim($db, $pid);
		if ($result['ok']) {
			$msg=['type'=>'ok','text'=>'Contract claimed: +'.(int)$result['favor'].' Favor, +'.(int)$result['influence'].' Influence, +'.(int)$result['devotion'].' permanent Devotion.'];
		} else {
			$text=['missing'=>'Choose a contract first.','claimed'=>'This contract was already claimed.','incomplete'=>'The contract is not complete yet.'][$result['code']]??'Contract claim failed; no reward was granted.';
			$msg=['type'=>'err','text'=>$text];
		}
	} elseif ($action === 'doctrine_buy') {
		$result=gm_doctrine_buy($db,$pid,(string)($_POST['key']??''));
		if($result['ok'])$msg=['type'=>'ok','text'=>'Doctrine raised to level '.(int)$result['level'].'.'];
		else{$text=['prerequisite'=>'Complete both doctrine branches first.','exclusive'=>'You already chose the other capstone.','not_enough'=>'Not enough Favor.','max'=>'That doctrine is already at maximum.','wrong_god'=>'That doctrine belongs to another god.'][$result['code']]??'Doctrine purchase failed; no Favor was spent.';$msg=['type'=>'err','text'=>$text];}
	} elseif ($action === 'doctrine_respec') {
		$result=gm_doctrine_respec($db,$pid);
		if($result['ok'])$msg=['type'=>'ok','text'=>'Doctrine reset. '.(int)$result['refund'].' Favor returned'.((int)$result['cost']>0?' after the '.(int)$result['cost'].' Favor fee.':'.')];
		else{$text=['empty'=>'You have no doctrine points to reset.','cooldown'=>'Doctrine reset is still on cooldown.','not_enough'=>'Not enough Favor for the reset fee.'][$result['code']]??'Doctrine reset failed.';$msg=['type'=>'err','text'=>$text];}
	} elseif ($action === 'changegod') {
		$newGod=(int)($_POST['god']??0);$result=gm_change_god($db,$pid,$newGod);
		if($result['ok'])$msg=['type'=>'ok','text'=>'You now serve '.($GM['gods'][$newGod]['name']??'your new god').'. Doctrine Favor was refunded and the relic loadout was cleared.'];
		else{$text=['same'=>'You already serve that god.','cooldown'=>'Changing gods is still on cooldown.','not_enough'=>'Not enough Favor to change gods.','invalid'=>'Pick a valid god.'][$result['code']]??'God change failed; nothing was altered.';$msg=['type'=>'err','text'=>$text];}
	} elseif ($action === 'relic_equip') {
		$result=gm_relic_equip($db,$pid,(string)($_POST['key']??''),(int)($_POST['slot']??0));
		$msg=$result['ok']?['type'=>'ok','text'=>'Relic equipped. Its blessing and trade-off are now active.']:['type'=>'err','text'=>'Relic could not be equipped (locked, wrong god or invalid slot).'];
	} elseif ($action === 'relic_unequip') {
		$result=gm_relic_unequip($db,$pid,(int)($_POST['slot']??0));
		$msg=$result['ok']?['type'=>'ok','text'=>'Relic slot cleared.']:['type'=>'err','text'=>'Relic slot could not be cleared.'];
	} elseif ($action === 'trial_fight') {
		$result=gm_trial_fight($db,$player);$GLOBALS['__gm_trial_result']=$result;
		if($result['ok'])$msg=['type'=>$result['code']==='won'?'ok':'err','text'=>$result['code']==='won'?'Trial stage defeated. Rewards were granted once.':'The trial defeated you. The attempt was consumed, but no resources were lost.'];
		else{$text=['attempts'=>'No Divine Trial attempts remain today.','completed'=>'You already completed this week’s Trial.','no_god'=>'Choose a god first.'][$result['code']]??'Trial could not start; no attempt was consumed.';$msg=['type'=>'err','text'=>$text];}
	} else {
		$msg = ['type' => 'err', 'text' => 'Unknown God Mayhem action.'];
	}
}

/* ─── Görünüm ─────────────────────────────────────────────────────────── */
if (!function_exists('sf_shop_render')) {
function sf_shop_render(array $player, array $SHOP, ?array $msg): void
{
	global $db;
	$pid    = (int) $player['ID'];
	$GM     = gm_config();
	$GS     = gm_system_config();
	$minLvl = (int) $GM['min_level'];
	$lvl    = (int) ($player['lvl'] ?? 0);

	$state     = gm_state($db, $pid);
	$godId     = (int) $state['god_id'];
	$ups       = gm_upgrades($db, $pid);
	$breakdown = gm_earned_breakdown($db, $player);
	$earned    = (int) $breakdown['total'];
	$avail     = $earned - (int) $state['spent_points'];
	$loy       = gm_loyalty(gm_loyalty_anchor($state));
	$strongest = gm_strongest_god($db);
	$follows   = $strongest !== null && (int) $strongest['god_id'] === $godId;
	$canWorship = gm_can_worship($state);
	$progress   = gm_system_progress($db, $pid);
	$season     = gm_season_info();
	$influence  = 0;
	$seasonGodId= $godId;
	try {
		$q=$db->prepare('SELECT influence,god_id FROM god_mayhem_influence WHERE season_key=:s AND player_id=:p');
		$q->execute([':s'=>$season['key'],':p'=>$pid]);$influenceRow=$q->fetch(PDO::FETCH_ASSOC);
		if($influenceRow){$influence=max(0,(int)$influenceRow['influence']);$seasonGodId=(int)$influenceRow['god_id'];}
	} catch(Throwable $e) {}
	$contract   = gm_contract_state($db, $player);
	$doctrines  = gm_doctrine_levels($db, $pid);
	$relics     = gm_relic_inventory($db, $pid);
	$loadout    = gm_relic_loadout($db, $pid);
	$trial      = gm_trial_state($db, $pid);
	$warBoard   = gm_season_leaderboard($db, $season['key']);
	$trialResult= $GLOBALS['__gm_trial_result'] ?? null;
	?>
	<h1>God Mayhem</h1>
	<div class="sub">Serve a god, spend devotion, rise &middot; level <?= nf($minLvl) ?>+ only</div>

	<?php if ($msg !== null): ?>
	  <div class="msg <?= e($msg['type']) ?>" style="margin-top:12px"><?= e($msg['text']) ?></div>
	<?php endif; ?>

	<?php if ($lvl < $minLvl): ?>
	  <div class="notice" style="margin-top:12px">
	    God Mayhem opens at level <b><?= nf($minLvl) ?></b>. You are level <?= nf($lvl) ?> —
	    <?= nf($minLvl - $lvl) ?> to go.
	  </div>
	  <?php return; ?>
	<?php endif; ?>

	<?php if ($godId === 0): ?>
	  <h2 style="margin-top:16px">Choose your god</h2>
	  <div class="d" style="margin-bottom:10px">Your first choice starts a seven-day grace period. Later changes cost Favor and have a cooldown; invested base Devotion stays with your character.</div>
	  <div class="grid">
	    <?php foreach ($GM['gods'] as $id => $g): ?>
	      <div class="item">
	        <div class="t" style="color:var(--gf-gold-bright);min-height:0"><?= e($g['name']) ?></div>
	        <div class="d" style="margin:4px 0 8px"><?= e($g['title']) ?></div>
	        <div class="d" style="font-style:italic;line-height:1.5">&ldquo;<?= e($g['greet']) ?>&rdquo;</div>
	        <div class="d" style="margin:8px 0"><?= e($g['blurb']) ?></div>
	        <form method="post" style="margin-top:auto">
	          <input type="hidden" name="action" value="choosegod">
	          <input type="hidden" name="god" value="<?= (int) $id ?>">
	          <input type="hidden" name="t" value="<?= e(gm_csrf_token($pid, 'choosegod')) ?>">
	          <button type="submit" onclick="return confirm('Serve <?= e(addslashes($g['name'])) ?>?')">Serve <?= e(explode(' ', $g['name'])[0]) ?></button>
	        </form>
	      </div>
	    <?php endforeach; ?>
	  </div>
	  <?php return; ?>
	<?php endif; ?>

	<?php $god = $GM['gods'][$godId]; ?>

	<div class="grid" style="margin-top:12px">
	  <div class="item">
	    <div class="t" style="min-height:0">Your god</div>
	    <div class="p" style="font-size:13px"><?= e($god['name']) ?></div>
	    <div class="d"><?= e($god['title']) ?></div>
	  </div>
	  <div class="item">
	    <img class="ico" src="img/mush.png" alt="">
	    <div class="t">Devotion available</div>
	    <div class="p"><?= nf(max(0, $avail)) ?></div>
	    <div class="d"><?= nf($earned) ?> earned &middot; <?= nf((int) $state['spent_points']) ?> spent</div>
	  </div>
	  <div class="item">
	    <img class="ico" src="img/honor.png" alt="">
	    <div class="t">Loyalty</div>
	    <div class="p"><?= (int) $loy['pct'] ?>%</div>
	    <div class="d" style="margin-bottom:7px"><?= $loy['lapsed'] ? 'idle ' . (int) $loy['idle_days'] . ' days' : 'in favour' ?></div>
	    <?php if ($canWorship): ?>
	      <form method="post" style="margin:0">
	        <input type="hidden" name="action" value="worship">
	        <input type="hidden" name="t" value="<?= e(gm_csrf_token($pid, 'worship')) ?>">
	        <button type="submit" style="width:auto;padding:0 12px;min-height:28px">Renew devotion</button>
	      </form>
	    <?php else: ?>
	      <div class="d">renewed today</div>
	    <?php endif; ?>
	  </div>
	  <div class="item">
	    <img class="ico" src="img/events/event_icon_underworld.png" alt="">
	    <div class="t">Strongest god</div>
	    <div class="p" style="font-size:13px">
	      <?= $strongest ? e(explode(' ', $GM['gods'][$strongest['god_id']]['name'])[0]) : '&mdash;' ?>
	    </div>
	    <div class="d"><?= $follows ? '+' . (int) $GM['strongest_god_bonus_pct'] . '% for you' : ($strongest ? 'not your god' : 'nobody yet') ?></div>
	  </div>
	  <div class="item">
	    <div class="t" style="min-height:0">Favor</div>
	    <div class="p"><?= nf((int)$progress['favor']) ?></div>
	    <div class="d">spent on doctrines and controlled changes</div>
	  </div>
	  <div class="item">
	    <div class="t" style="min-height:0">Season Influence</div>
	    <div class="p"><?= nf($influence) ?> / <?= nf((int)$GS['season']['player_influence_cap']) ?></div>
	    <div class="d">Season <?= (int)$season['key'] ?> &middot; <?= e(explode(' ',$GM['gods'][$seasonGodId]['name'])[0]) ?> allegiance &middot; ends <?= e(date('M j', $season['end'])) ?></div>
	  </div>
	</div>

	<?php if ($loy['lapsed']): ?>
	  <div class="notice" style="margin-top:12px">
	    &ldquo;<?= e($GM['loyalty']['messages'][$god['tone']] ?? 'Your god is displeased.') ?>&rdquo;
	    <br><span class="d">Your bonuses run at <?= (int) $loy['pct'] ?>% until you worship or buy an upgrade again.</span>
	  </div>
	<?php endif; ?>

	<div class="notice" style="margin-top:12px">
	  <b>All listed blessings are live.</b> Current values already include loyalty and the strongest-god
	  bonus; no blessing can exceed the maximum shown in its configuration.
	</div>

	<details style="margin-top:12px" open>
	  <summary style="cursor:pointer;color:var(--gf-gold-bright);font-weight:700">How your devotion was earned</summary>
	  <?php
	    $sources = [
	      'quests' => 'Completed quests', 'fights' => 'Fights won', 'fortress' => 'Fortress victories',
	      'honor' => 'Maximum honor', 'level' => 'Character level',
	      'contributions' => 'Approved support contributions', 'shop_gold' => 'Webshop gold packages',
	      'system_rewards' => 'Contracts and season rewards',
	    ];
	  ?>
	  <div class="grid" style="margin-top:10px">
	    <?php foreach ($sources as $sourceKey => $sourceLabel): ?>
	      <div class="item" style="min-height:0">
	        <div class="t" style="min-height:0"><?= e($sourceLabel) ?></div>
	        <div class="p"><?= nf((float) $breakdown[$sourceKey], 1) ?></div>
	      </div>
	    <?php endforeach; ?>
	  </div>
	  <div class="d" style="margin-top:8px">Fractional progress is kept in the calculation; spendable devotion is the floored total shown above.</div>
	</details>

	<h2 style="margin-top:18px">Weekly Contract</h2>
	<?php if ($contract === null): ?>
	  <div class="d" style="margin-bottom:9px">Choose one contract for this ISO week. Its counter starts when you accept it; earlier activity does not count.</div>
	  <div class="grid">
	    <?php foreach (gm_contract_options($godId) as $key=>$def): ?>
	      <?php $metricLabel=['questsdone'=>'quests','fightswon'=>'arena wins','fortresswon'=>'fortress victories'][(string)$def['metric']]??'actions'; ?>
	      <div class="item">
	        <div class="t" style="min-height:0"><?= e($def['label']) ?></div>
	        <div class="p"><?= nf((int)$def['target']) ?> <?= e($metricLabel) ?></div>
	        <div class="d" style="margin-bottom:8px"><?= e(ucfirst((string)$def['tier'])) ?> &middot; +<?= (int)$def['favor'] ?> Favor &middot; +<?= (int)$def['influence'] ?> Influence &middot; +<?= (int)$def['devotion'] ?> Devotion</div>
	        <form method="post" style="margin-top:auto">
	          <input type="hidden" name="action" value="contract_choose"><input type="hidden" name="key" value="<?= e($key) ?>">
	          <input type="hidden" name="t" value="<?= e(gm_csrf_token($pid,'contract_choose')) ?>">
	          <button type="submit">Accept</button>
	        </form>
	      </div>
	    <?php endforeach; ?>
	  </div>
	<?php else: ?>
	  <?php $contractDef=$contract['definition'];$contractProgress=(int)($contract['progress']??0);$contractTarget=(int)$contract['target']; ?>
	  <div class="item" style="min-height:0">
	    <div class="t" style="min-height:0"><?= e($contractDef['label']??$contract['contract_key']) ?></div>
	    <div class="p"><?= nf($contractProgress) ?> / <?= nf($contractTarget) ?></div>
	    <div class="d" style="margin-bottom:8px"><?= (int)$contract['claimed']===1?'Reward claimed for this week.':'Only post-acceptance progress is counted.' ?></div>
	    <?php if ((int)$contract['claimed']!==1 && !empty($contract['complete'])): ?>
	      <form method="post" style="margin:0"><input type="hidden" name="action" value="contract_claim"><input type="hidden" name="t" value="<?= e(gm_csrf_token($pid,'contract_claim')) ?>"><button type="submit" style="width:auto">Claim reward</button></form>
	    <?php endif; ?>
	  </div>
	<?php endif; ?>

	<h2 style="margin-top:18px">Doctrine of <?= e(explode(' ',$god['name'])[0]) ?></h2>
	<div class="d" style="margin-bottom:9px">Two three-level branches lead to one exclusive capstone choice until reset. Doctrine uses Favor, not Devotion.</div>
	<div class="grid">
	  <?php foreach ($GS['doctrines'] as $nodeKey=>$node): ?>
	    <?php if((int)$node['god_id']!==$godId)continue;$cur=(int)($doctrines[$nodeKey]??0);$max=(int)$node['max_level'];$cost=(int)($node['costs'][$cur]??0);$requirements=[];$requirementsMet=true;foreach(($node['requires']??[]) as $rk=>$rl){$requirements[]=($GS['doctrines'][$rk]['label']??$rk).' '.$rl;if((int)($doctrines[$rk]??0)<(int)$rl)$requirementsMet=false;}$exclusiveTaken=false;$group=(string)($node['exclusive_group']??'');if($group!=='')foreach($GS['doctrines'] as $ok=>$other)if($ok!==$nodeKey&&(string)($other['exclusive_group']??'')===$group&&(int)($doctrines[$ok]??0)>0)$exclusiveTaken=true; ?>
	    <div class="item" style="<?= $node['branch']==='Capstone'?'border-color:rgba(232,196,106,.55)':'' ?>">
	      <div class="t" style="min-height:0"><?= e($node['label']) ?></div>
	      <div class="p">Level <?= $cur ?> / <?= $max ?></div>
	      <div class="d"><?= e($node['branch']) ?><?php if($requirements): ?> &middot; requires <?= e(implode(' + ',$requirements)) ?><?php endif; ?></div>
	      <div class="d" style="margin:6px 0 9px">
	        <?php foreach($node['bonuses'] as $bonusKey=>$per): ?>
	          <?= e($GM['upgrades'][$bonusKey]['label']??$bonusKey) ?> +<?= nf((float)$per,((float)$per<1?1:0)) ?><?= ($GM['upgrades'][$bonusKey]['unit']??'%')==='%'?'%':'' ?> / level<br>
	        <?php endforeach; ?>
	      </div>
	      <?php if($cur>=$max): ?><span class="d">maximum</span>
	      <?php elseif(!$requirementsMet): ?><span class="d">locked by prerequisites</span>
	      <?php elseif($exclusiveTaken): ?><span class="d">other capstone chosen</span>
	      <?php elseif((int)$progress['favor']<$cost): ?><span class="d"><?= $cost ?> Favor required</span>
	      <?php else: ?><form method="post" style="margin-top:auto"><input type="hidden" name="action" value="doctrine_buy"><input type="hidden" name="key" value="<?= e($nodeKey) ?>"><input type="hidden" name="t" value="<?= e(gm_csrf_token($pid,'doctrine_buy')) ?>"><button type="submit">Raise for <?= $cost ?> Favor</button></form>
	      <?php endif; ?>
	    </div>
	  <?php endforeach; ?>
	</div>
	<?php if($doctrines): ?>
	  <?php $resetFee=(int)$progress['doctrine_respecs']===0&&$GS['respec']['first_free']?0:(int)$GS['respec']['later_cost_favor']; ?>
	  <form method="post" style="margin-top:10px"><input type="hidden" name="action" value="doctrine_respec"><input type="hidden" name="t" value="<?= e(gm_csrf_token($pid,'doctrine_respec')) ?>"><button type="submit" style="width:auto" onclick="return confirm('Reset every doctrine node? Spent Favor will be returned, minus the shown fee.')">Reset doctrine<?= $resetFee?' ('.$resetFee.' Favor fee)':' (first reset free)' ?></button></form>
	<?php endif; ?>

	<h2 style="margin-top:18px">Divine Trials</h2>
	<?php $trialStage=min(count($GS['trials']['stages']),max(1,(int)$trial['stage']));$trialDef=$GS['trials']['stages'][$trialStage];$attemptsLeft=max(0,(int)$GS['trials']['daily_attempts']-(int)$trial['attempts_today']); ?>
	<div class="grid">
	  <div class="item">
	    <div class="t" style="min-height:0">Stage <?= $trialStage ?> &middot; <?= e($trialDef['name']) ?></div>
	    <div class="p"><?= (int)$trial['completed']===1?'Complete':$attemptsLeft.' attempt'.($attemptsLeft===1?'':'s').' left' ?></div>
	    <div class="d" style="margin-bottom:8px">Weekly boss-rush &middot; rewards <?= (int)$trialDef['favor'] ?> Favor and <?= (int)$trialDef['influence'] ?> Influence on first victory.</div>
	    <?php if((int)$trial['completed']!==1&&$attemptsLeft>0): ?><form method="post" style="margin-top:auto"><input type="hidden" name="action" value="trial_fight"><input type="hidden" name="t" value="<?= e(gm_csrf_token($pid,'trial_fight')) ?>"><button type="submit">Enter the Trial</button></form><?php endif; ?>
	  </div>
	  <div class="item">
	    <div class="t" style="min-height:0">Weekly path</div>
	    <div class="p">Best stage <?= (int)$trial['best_stage'] ?> / <?= count($GS['trials']['stages']) ?></div>
	    <div class="d">Stages 3 and 5 unlock or rank up relics belonging to your current god. A loss consumes only the attempt.</div>
	  </div>
	</div>
	<?php if(is_array($trialResult)&&isset($trialResult['fight'])): ?>
	  <details style="margin-top:10px" open><summary style="cursor:pointer;color:var(--gf-gold-bright);font-weight:700">Last Trial report &middot; stage <?= (int)$trialResult['stage'] ?></summary>
	    <div class="d" style="margin:8px 0">You <?= $trialResult['fight']['won']?'won':'lost' ?> &middot; your HP <?= nf((int)$trialResult['fight']['player_hp']) ?>/<?= nf((int)$trialResult['fight']['player_max_hp']) ?> &middot; boss HP <?= nf((int)$trialResult['fight']['boss_hp']) ?>/<?= nf((int)$trialResult['fight']['boss_max_hp']) ?></div>
	    <div style="overflow-x:auto"><table style="width:100%;font-size:12px;border-collapse:collapse"><tr style="color:var(--gf-gold)"><th>Round</th><th>Your hit</th><th>Boss hit</th><th>Your HP</th><th>Boss HP</th></tr><?php foreach($trialResult['fight']['rounds'] as $round): ?><tr style="text-align:center"><td><?= (int)$round['round'] ?></td><td><?= nf((int)$round['player_hit']) ?></td><td><?= nf((int)$round['boss_hit']) ?></td><td><?= nf((int)$round['player_hp']) ?></td><td><?= nf((int)$round['boss_hp']) ?></td></tr><?php endforeach; ?></table></div>
	  </details>
	<?php endif; ?>

	<h2 style="margin-top:18px">Relic Loadout</h2>
	<div class="grid">
	  <?php for($slot=1;$slot<=3;$slot++): ?>
	    <?php $equippedKey=$loadout[$slot]??'';$equipped=$GS['relics'][$equippedKey]??null; ?>
	    <div class="item"><div class="t" style="min-height:0">Slot <?= $slot ?></div><div class="p" style="font-size:13px"><?= $equipped?e($equipped['label']):'Empty' ?></div>
	      <?php if($equipped): ?><div class="d" style="margin-bottom:8px">Rank <?= (int)($relics[$equippedKey]??1) ?> &middot; blessing and trade-off active</div><form method="post" style="margin-top:auto"><input type="hidden" name="action" value="relic_unequip"><input type="hidden" name="slot" value="<?= $slot ?>"><input type="hidden" name="t" value="<?= e(gm_csrf_token($pid,'relic_unequip')) ?>"><button type="submit">Unequip</button></form><?php else: ?><div class="d">Equip an unlocked relic below.</div><?php endif; ?>
	    </div>
	  <?php endfor; ?>
	</div>
	<?php $visibleRelics=array_filter($relics,static fn($rank,$key)=>(int)($GS['relics'][$key]['god_id']??0)===$godId,ARRAY_FILTER_USE_BOTH); ?>
	<?php if(!$visibleRelics): ?><div class="notice" style="margin-top:10px">No relics for this god yet. Defeat Divine Trial stages 3 and 5 to unlock them.</div>
	<?php else: ?><div class="grid" style="margin-top:10px"><?php foreach($visibleRelics as $relicKey=>$rank): ?><?php $relicDef=$GS['relics'][$relicKey]; ?><div class="item"><div class="t" style="min-height:0"><?= e($relicDef['label']) ?></div><div class="p">Rank <?= (int)$rank ?></div><div class="d" style="margin-bottom:8px"><?php foreach($relicDef['bonuses'] as $bonusKey=>$per): ?><?= e($GM['upgrades'][$bonusKey]['label']??$bonusKey) ?> <?= (float)$per>=0?'+':'' ?><?= nf((float)$per*(int)$rank,((float)$per<1?1:0)) ?><?= ($GM['upgrades'][$bonusKey]['unit']??'%')==='%'?'%':'' ?><br><?php endforeach; ?></div><form method="post" style="margin-top:auto"><input type="hidden" name="action" value="relic_equip"><input type="hidden" name="key" value="<?= e($relicKey) ?>"><input type="hidden" name="t" value="<?= e(gm_csrf_token($pid,'relic_equip')) ?>"><select name="slot" style="margin-bottom:7px;width:100%;min-height:30px"><?php for($slot=1;$slot<=3;$slot++): ?><option value="<?= $slot ?>">Slot <?= $slot ?></option><?php endfor; ?></select><button type="submit">Equip</button></form></div><?php endforeach; ?></div><?php endif; ?>

	<h2 style="margin-top:18px">War of Gods &middot; Season <?= (int)$season['key'] ?></h2>
	<div class="d" style="margin-bottom:9px">Ends <?= e(date('M j, Y H:i',$season['end'])) ?>. Score = total Influence / square root of active followers, so one large faction cannot win by headcount alone. Your first Influence locks your allegiance for this season; winning followers earn +<?= (int)$GS['season']['winner_bonus_devotion'] ?> permanent Devotion.</div>
	<div class="grid">
	  <?php foreach($GM['gods'] as $id=>$g): ?>
	    <?php $war=null;foreach($warBoard as $row)if((int)$row['god_id']===(int)$id){$war=$row;break;} ?>
	    <div class="item" style="<?= isset($warBoard[0])&&(int)$warBoard[0]['god_id']===(int)$id?'border-color:var(--gf-gold)':'' ?>"><div class="t" style="min-height:0"><?= e($g['name']) ?></div><div class="p"><?= nf((float)($war['score']??0),1) ?></div><div class="d"><?= nf((int)($war['raw']??0)) ?> raw Influence &middot; <?= nf((int)($war['active']??0)) ?> active</div></div>
	  <?php endforeach; ?>
	</div>

	<details style="margin-top:14px"><summary style="cursor:pointer;color:var(--gf-gold-bright);font-weight:700">Change god safely</summary>
	  <?php $firstChange=(int)$progress['god_changes']===0;$inGrace=$firstChange&&(time()-(int)$state['joined_at'])<=((int)$GS['respec']['god_change_grace_days']*86400);$changeCost=$inGrace?0:(int)$GS['respec']['god_change_cost_favor']; ?>
	  <div class="notice" style="margin-top:8px">Base Devotion upgrades remain. Doctrine Favor is refunded, your relic loadout is cleared, and this week’s unclaimed contract is cancelled. Existing seasonal Influence stays with <?= e(explode(' ',$GM['gods'][$seasonGodId]['name'])[0]) ?> until the next season, preventing faction hopping. Cost now: <b><?= $changeCost ?> Favor</b>; later changes have a <?= (int)$GS['respec']['god_change_cooldown_days'] ?>-day cooldown.</div>
	  <form method="post" style="margin-top:8px"><input type="hidden" name="action" value="changegod"><input type="hidden" name="t" value="<?= e(gm_csrf_token($pid,'changegod')) ?>"><select name="god" style="min-height:34px;margin-right:6px"><?php foreach($GM['gods'] as $id=>$g):if((int)$id===$godId)continue;?><option value="<?= (int)$id ?>"><?= e($g['name']) ?></option><?php endforeach;?></select><button type="submit" style="width:auto" onclick="return confirm('Change god under the stated refund, contract and cooldown rules?')">Change god</button></form>
	</details>

	<h2 style="margin-top:18px">Upgrades</h2>
	<div style="overflow-x:auto">
	  <table style="width:100%;border-collapse:collapse;font-size:12.5px">
	    <thead>
	      <tr style="color:var(--gf-gold);text-align:left">
	        <th style="padding:8px 10px;border-bottom:1px solid var(--gf-line)">Upgrade</th>
	        <th style="padding:8px 10px;border-bottom:1px solid var(--gf-line)">Level</th>
	        <th style="padding:8px 10px;border-bottom:1px solid var(--gf-line)">Current</th>
	        <th style="padding:8px 10px;border-bottom:1px solid var(--gf-line)">Cost</th>
	        <th style="padding:8px 10px;border-bottom:1px solid var(--gf-line)"></th>
	      </tr>
	    </thead>
	    <tbody>
	    <?php foreach ($GM['upgrades'] as $key => $u): ?>
	      <?php
	        $cur   = (int) ($ups[$key] ?? 0);
	        $maxL  = gm_max_level($u);
	        $eff   = gm_effective_value($key, $cur, (int) $loy['pct'], $follows);
	        $unit  = $u['unit'] === '%' ? '%' : '';
	        $maxed = $cur >= $maxL;
	        $afford = $avail >= (int) $u['cost'];
	      ?>
	      <tr>
	        <td style="padding:7px 10px;border-bottom:1px solid rgba(232,196,106,.12);color:#e6f1f7">
	          <?= e($u['label']) ?>
	          <?php if (!empty($u['note'])): ?>
	            <br><span class="d"><?= e($u['note']) ?></span>
	          <?php endif; ?>
	        </td>
	        <td style="padding:7px 10px;border-bottom:1px solid rgba(232,196,106,.12);white-space:nowrap">
	          <?= $cur ?> / <?= $maxL ?>
	        </td>
	        <td style="padding:7px 10px;border-bottom:1px solid rgba(232,196,106,.12);white-space:nowrap;color:var(--gf-gold-bright)">
	          <?= $eff > 0 ? nf($eff, ($eff < 10 ? 1 : 0)) . $unit : '<span class="d">&mdash;</span>' ?>
	        </td>
	        <td style="padding:7px 10px;border-bottom:1px solid rgba(232,196,106,.12);white-space:nowrap">
	          <?= (int) $u['cost'] ?>
	        </td>
	        <td style="padding:7px 10px;border-bottom:1px solid rgba(232,196,106,.12);white-space:nowrap">
	          <?php if ($maxed): ?>
	            <span class="d">max</span>
	          <?php elseif (!$afford): ?>
	            <span class="d">locked</span>
	          <?php else: ?>
	            <form method="post" style="margin:0">
	              <input type="hidden" name="action" value="buyupgrade">
	              <input type="hidden" name="key" value="<?= e($key) ?>">
	              <input type="hidden" name="t" value="<?= e(gm_csrf_token($pid, 'buyupgrade')) ?>">
	              <button type="submit" style="width:auto;padding:0 14px;min-height:28px">+1</button>
	            </form>
	          <?php endif; ?>
	        </td>
	      </tr>
	    <?php endforeach; ?>
	    </tbody>
	  </table>
	</div>

	<h2 style="margin-top:18px">God Mayhem List</h2>
	<?php
	  $rows = [];
	  try {
	      $rows = $db->query('SELECT god_id, COALESCE(SUM(spent_points),0) score, COUNT(*) followers
	                          FROM god_mayhem WHERE god_id > 0
	                          GROUP BY god_id ORDER BY score DESC, god_id ASC')->fetchAll(PDO::FETCH_ASSOC);
	  } catch (Throwable $e) { $rows = []; }
	?>
	<div class="grid">
	  <?php foreach ($GM['gods'] as $id => $g): ?>
	    <?php
	      $r = null;
	      foreach ($rows as $x) if ((int) $x['god_id'] === (int) $id) { $r = $x; break; }
	      $isTop = $strongest && (int) $strongest['god_id'] === (int) $id;
	    ?>
	    <div class="item" style="<?= $isTop ? 'border-color:var(--gf-gold)' : '' ?>">
	      <div class="t" style="min-height:0;color:<?= $isTop ? 'var(--gf-gold-bright)' : '#e6f1f7' ?>">
	        <?= e($g['name']) ?><?= $isTop ? ' 👑' : '' ?>
	      </div>
	      <div class="p"><?= nf((int) ($r['score'] ?? 0)) ?></div>
	      <div class="d">
	        devotion invested &middot; <?= nf((int) ($r['followers'] ?? 0)) ?> follower(s)
	        <?= (int) $id === $godId ? '<br><b>you serve here</b>' : '' ?>
	      </div>
	    </div>
	  <?php endforeach; ?>
	</div>

	<div class="d" style="margin-top:14px;line-height:1.6">
	  Devotion is earned from quests, fights won, fortress victories, honor, your level, approved
	  contributions and webshop gold packages. It is deliberately slow: maxing every upgrade costs
	  thousands of points. Renew devotion daily or buy an upgrade to keep your blessings at full loyalty.
	</div>
	<?php
}
}
