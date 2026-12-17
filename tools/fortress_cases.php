<?php
if (PHP_SAPI !== 'cli' || !isset($schema, $db) || !preg_match('/^sf_test_[a-f0-9]{16}$/D', $schema)
    || $db->query('SELECT DATABASE()')->fetchColumn() !== $schema) exit(2);
define('SF_SKIP_LOCAL_OVERRIDE', true);
$_SERVER['DOCUMENT_ROOT'] = dirname(__DIR__);
$_SERVER['HTTP_HOST'] = 'localhost';
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
$_SERVER['REQUEST_METHOD'] = 'GET';
$_SERVER['REQUEST_URI'] = '/';
require dirname(__DIR__) . '/settings.php';
$CURRTIME = time();
foreach (['settings.helpers','misc','chat','album','legendary','entity','fortress','player','achievments','account',
    'item','simulate','guild','anticheat','pets','blacksmith','underworld','game_shop','account_achievements',
    'guild_hydra','market','bank','auction','chests','eventcore'] as $module) require_once __DIR__ . '/../sf/' . $module . '.php';

function checkFort($ok, string $test): void {
    if (!$ok) throw new RuntimeException($test);
    echo "PASS $test\n";
}
$one = static fn($sql) => $db->query($sql)->fetchColumn();
$fort = static fn($id) => $db->query("SELECT * FROM fortress WHERE owner=$id")->fetch(PDO::FETCH_ASSOC);
$player = static fn($id) => $db->query("SELECT * FROM players WHERE ID=$id")->fetch(PDO::FETCH_ASSOC);
$playerID = 1;
$ssid = md5('fixture1');
for ($id=1; $id<=3; ++$id) {
    $db->exec("INSERT INTO players (ID,name,password,ip,email,face,description,ssid,exp,quest_start,race,gender,class,
        str,dex,intel,wit,luck,lvl,honor,pethonor,silver,mush,album_data,pets,petsDung,petsFed,petsPvP,whisper,invites,
        friends,blacksmith,achiData,flag,food_black,food_orange,food_green,food_red,food_blue)
        VALUES ($id,'Fixture$id','','127.0.0.1','','0,0,0,0,0,0,0,0,0','',MD5('fixture$id'),'0',0,1,1,1,100,100,100,100,100,
        200,10,10,1000000000,1000,'','','','','','','','','0/0/5/0','','',0,0,0,0,0)");
    $db->exec("INSERT INTO fortress (owner,b0,b11) VALUES ($id,10,5)");
}
$reset = static function () use ($db) {
    $db->exec("UPDATE fortress SET b0=10,b11=1,u1=IF(owner=1,5,0),u2=0,u3=0,ul1=IF(owner=1,20,1),ul2=1,ul3=1,
        ut1=0,uttime1=0,wood=100000,stone=50000,forthonor=10,enemyid=IF(owner=1,2,0),enemytime=0,shield_until=0 WHERE owner<=3");
    $db->exec("UPDATE players SET silver=1000000000 WHERE ID=1");
};
$reset();
mt_srand(123);
$a = new Account();
checkFort($a->newFortressEnemy() && $fort(1)['enemyid']==3 && $fort(1)['enemytime']>$CURRTIME && $player(1)['silver']==1000000000,'free change finds a different player');
checkFort($a->newFortressEnemy() && $fort(1)['enemyid']==2 && $player(1)['silver']==997979800,'paid change deducts once');
$db->exec("CREATE TRIGGER reject_change BEFORE UPDATE ON fortress FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='fixture'");
try { $a->newFortressEnemy(); throw new RuntimeException('missing fixture failure'); }
catch (PDOException $e) { if ($e->getCode()!='45000') throw $e; }
finally { $db->exec('DROP TRIGGER reject_change'); }
checkFort($player(1)['silver']==997979800 && $fort(1)['enemyid']==2 && $a->data['silver']==997979800,'failed opponent update rolls back payment');
$db->exec("UPDATE players SET silver=0 WHERE ID=1");
checkFort(!$a->newFortressEnemy() && $fort(1)['enemyid']==2,'insufficient silver preserves target');
$db->exec("UPDATE players SET silver=12345 WHERE ID=1");
for ($i=0; $i<500; ++$i) {
    $old = $a->data['enemyid'];
    if (!$a->newFortressEnemy(false) || $old==$a->data['enemyid']) throw new RuntimeException("Repeat on draw $i");
}
checkFort($player(1)['silver']==12345, '500 automatic changes without repeats or wallet overwrites');
$reset();
$db->exec("UPDATE fortress SET shield_until=UNIX_TIMESTAMP()+1000 WHERE owner=2");
$a = new Account();
checkFort(!$a->fortressOpponent() && $a->newFortressEnemy() && $fort(1)['enemyid']==3 && !$fort(1)['enemytime'], 'shielded preview replaced for free');
$db->exec("UPDATE fortress SET shield_until=UNIX_TIMESTAMP()+1000 WHERE owner=3");
checkFort($a->fortressAttack(1)==['&Error:enemyshield'] && !$fort(1)['enemyid'] && $fort(1)['u1']==5,'late shield stops combat and clears target');
$db->exec('UPDATE fortress SET enemyid=999 WHERE owner=1');
$a = new Account();
checkFort(!$a->fortressOpponent() && $a->newFortressEnemy(false) && $a->fortressOpponent()['fortress_bot_owner']==1, 'stale target and no available humans produce private bot');
checkFort(count($a->fortressAttack(1))>=5, 'bot battle and replacement');
$reset();
$db->exec("UPDATE fortress SET ul1=1,u1=1 WHERE owner=1; UPDATE fortress SET ul1=20,u1=6,u2=7,u3=8,b11=10 WHERE owner=2");
$a = new Account();
$loss=$a->fortressAttack(1);
$f=$fort(2);
checkFort(substr_count($loss[0],'fightheader')===1 && [$f['u1'],$f['u2'],$f['u3']]==[6,7,8], 'one lost duel preserves all 21 defenders');
checkFort($fort(1)['forthonor']==0 && $one('SELECT att_honor FROM fortressfightlogs ORDER BY ID DESC LIMIT 1')==-10, 'actual honor loss logged');
checkFort($a->data['wood']==98900 && $a->data['stone']==49450,'loss balances synchronized');
$reset();
$db->exec('UPDATE fortress SET ul1=6 WHERE owner=1; UPDATE fortress SET u1=1,ul1=1,u3=8,ul3=20,u2=7,ul2=20 WHERE owner=2');
$a=new Account();
$partial=$a->fortressAttack(1);
$f=$fort(2);
checkFort($f['u1']==0 && $f['u3']>0 && $f['u2']==7 && $one('SELECT def_units FROM fortressfightlogs ORDER BY ID DESC LIMIT 1')==9-$f['u3'], 'partial breach keeps surviving archers and untouched mages');
$reset();
$db->exec('UPDATE fortress SET u1=0,ut1=1,uttime1=UNIX_TIMESTAMP()-720 WHERE owner=1');
$a = new Account();
checkFort(Fortress::loot($fort(2),$a->data)==[1100,550],'preview rate');
$win=$a->fortressAttack(1);
checkFort($fort(1)['wood']==101100 && $fort(1)['stone']==50550 && !$fort(1)['ut1'] && !$fort(1)['u1'],'finished soldier attacks immediately and wins');
$save=explode('/',$a->getPlayerSave());
checkFort([$save[544],$save[545]]==[101100,50550] && $save[587]!=2,'actual player save balances and new target');
$reset();
$db->exec('UPDATE fortress SET wood=600000,stone=200000,b2=5,gather1=UNIX_TIMESTAMP()-7200 WHERE owner=1');
$a = new Account();
$a->fortressAttack(1);
$a->fortressGather(1);
checkFort($fort(1)['wood']==600000 && $fort(1)['stone']==200000, 'battle and gather preserve excess');
$db->exec('UPDATE fortress SET safe_wood=124200 WHERE owner=1');
checkFort(array_sum(Fortress::addOutsideResources($db,1,750,0))==0,'full depot credits zero');
$reset();
foreach (['defender'=>'BEFORE UPDATE ON fortress FOR EACH ROW BEGIN IF OLD.owner=2 THEN SIGNAL SQLSTATE \'45000\' SET MESSAGE_TEXT=\'fixture\'; END IF; END',
    'log'=>"BEFORE INSERT ON fortressfightlogs FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='fixture'"] as $stage=>$trigger) {
    $a = new Account();
    $before=[$fort(1),$fort(2),$player(1)['fortresswon'],$one('SELECT COUNT(*) FROM fortressfightlogs')];
    $db->exec("CREATE TRIGGER reject_write $trigger");
    try { $a->fortressAttack(1); throw new RuntimeException('missing fixture failure'); }
    catch (PDOException $e) { if ($e->getCode()!='45000') throw $e; }
    finally { $db->exec("DROP TRIGGER reject_write"); }
    checkFort($before==[$fort(1),$fort(2),$player(1)['fortresswon'],$one('SELECT COUNT(*) FROM fortressfightlogs')] && !$db->inTransaction(), "$stage failure rolls back the entire fight");
}
$reset();
$db->exec('UPDATE players SET dq_type=2,dq_current=0,dq_outof=2 WHERE ID=1');
$db->exec('UPDATE fortress SET enemytime=1 WHERE owner=1');
$a = new Account();
checkFort($a->fortressNextFreeChange()===0,'expired timer normalized');
$db->exec('UPDATE fortress SET enemyid=3 WHERE owner=1');
checkFort($a->fortressAttack(1)===['&Error:noenemy'] && $fort(1)['u1']==5,'changed opponent cannot be attacked by a stale account');
$reset();
$db->exec('UPDATE fortress SET b0=11 WHERE owner=3');
$a = new Account();
checkFort($a->newFortressEnemy() && $a->fortressOpponent()['fortress_bot_owner']==1 && $fort(1)['enemyid']!=2,'single human opponent switches to a new bot');
$reset();
$db->exec('UPDATE fortress SET ut1=1,uttime1=UNIX_TIMESTAMP()-720,ul1=20 WHERE owner=2; UPDATE fortress SET ul1=1 WHERE owner=1');
$a = new Account();
checkFort($a->fortressOpponent()['u1']==1 && !$fort(2)['u1'],'preview projects completed training without writes');
$a->fortressAttack(1);
checkFort($fort(2)['u1']==1 && !$fort(2)['ut1'], 'defender training credited before combat');
$reset();
$db->exec('UPDATE fortress SET wood=413950,stone=133198 WHERE owner=1');
$a=new Account();
$opp=new Player($a->fortressOpponent(),[]);
$preview=explode('/', $opp->getLookatSave($a->data));
checkFort([$preview[228],$preview[229]]==[50,2], 'preview respects remaining capacity');
$a->fortressAttack(1);
checkFort($fort(1)['wood']==414000 && $fort(1)['stone']==133200, 'victory honors capacity');
checkFort($player(1)['dq_current']==1,'daily win progress saved once');
$reset();
$db->exec('UPDATE fortress SET wood=413980,safe_wood=124180 WHERE owner=1');
$gain=Fortress::addOutsideResources($db,1,100,0);
checkFort($gain['safe_wood']==20 && $gain['main_wood']==20 && $fort(1)['wood']==414000, 'partial depot receipt matches both balances');
require_once __DIR__ . '/../sf/rewards.php';
$before=$player(1)['silver'];
$grant=sf_reward_grant($db,1,['wood'=>1,'gold'=>25]);
checkFort(!$grant['ok'] && !$grant['given'] && $player(1)['silver']==$before && !$db->inTransaction(), 'full depot rejects entire reward before credit');
$db->exec('UPDATE fortress SET safe_wood=124199 WHERE owner=1');
$grant=sf_reward_grant($db,1,['wood'=>1,'gold'=>25]);
checkFort($grant['ok'] && $grant['given_amounts']['wood']==1 && $player(1)['silver']==$before+2500, 'reward fits and credits once after room opens');
sf_mk_schema($db);
checkFort(sf_mk_list_res($db,$player(2),'wood','100','1000',1)==='', 'list market wood');
$listing=(int)$one('SELECT MAX(id) FROM sf_market_listings');
$before=$player(1)['silver'];
$refused=sf_mk_buy($db,$player(1),$listing);
checkFort(!$refused['ok'] && $player(1)['silver']==$before && $one("SELECT status FROM sf_market_listings WHERE id=$listing")==='active', 'full store blocks sale without charging');
$db->exec('UPDATE fortress SET wood=413900 WHERE owner=1');
checkFort(sf_mk_buy($db,$player(1),$listing)['ok'] && $fort(1)['wood']==414000 && $player(1)['silver']==$before-100000, 'purchase fits after space opens');
$db->exec("INSERT INTO underworld(owner) VALUES (1)");
$uw = new Underworld(1);
checkFort(count(explode('/',$uw->getSave()))===29,'new Underworld save');
checkFort($uw->getSoulExtractorResources(0)===[0,0], 'level zero extractor');
$pets = new Pets();
checkFort(!$pets->pvpData[0][0], 'empty pool cannot return self');
$db->exec("UPDATE players SET pets='1/', petsBest1=1,petsBest2=1,petsBest3=1 WHERE ID=3");
$pets->newPvPEnemy();
checkFort($pets->pvpData[0][0]==3, 'eligible pet opponent');
foreach ([17=>185,18=>195,19=>205,20=>215] as $tier=>$level) {
    $wall=Fortress::unitStats(4,$tier);
    checkFort($wall[2]==$level && $wall[6]==8475+150*($tier-17), "wall tier $tier");
}
sf_bank_schema($db);
sf_auc_schema($db);
$item=['type'=>2,'item_id'=>103] + array_fill_keys(sf_ew_item_cols(),0);
$db->prepare("INSERT INTO sf_bank_loans(player_id,principal,interest,created,due,item_json,item_name) VALUES(1,100,10,1,2,?,'Fixture')")->execute([json_encode($item)]);
$lid=(int)$db->lastInsertId();
$db->exec("CREATE TRIGGER reject_lot BEFORE INSERT ON sf_auc_lots FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='expected test failure'");
try { sf_bank_default_overdue($db); } finally { $db->exec("DROP TRIGGER reject_lot"); }
checkFort($one("SELECT status FROM sf_bank_loans WHERE id=$lid")==='active' && !$one('SELECT COUNT(*) FROM sf_auc_lots'), 'failed listing leaves collateral pending');
sf_bank_default_overdue($db);
sf_bank_default_overdue($db);
checkFort($one("SELECT status FROM sf_bank_loans WHERE id=$lid")==='defaulted' && $one('SELECT COUNT(*) FROM sf_auc_lots')==1, 'overdue retry creates one lot');
$lot=(int)$one('SELECT MAX(id) FROM sf_auc_lots');
$db->exec("UPDATE sf_auc_lots SET ends=1 WHERE id=$lot");
$other = new PDO("mysql:host=127.0.0.1;port=$port;dbname=$schema",getenv('SF_TEST_USER') ?: 'root',getenv('SF_TEST_PASSWORD') ?: '');
$reset();
$db->exec('SET SESSION innodb_lock_wait_timeout=3');
$db->exec('UPDATE fortress SET enemytime=UNIX_TIMESTAMP()+600 WHERE owner=1');
$other->beginTransaction();
$other->exec('UPDATE fortress SET wood=wood+1 WHERE owner=3');
try {
    $a=new Account();
    $before=$fort(1);
    checkFort(!$a->newFortressEnemy() && $fort(1)===$before && $player(1)['silver']==1000000000, 'busy replacement preserves target, timer and silver');
} finally { $other->rollBack(); }
checkFort($a->newFortressEnemy() && $fort(1)['enemyid']==3 && $player(1)['silver']==997979800, 'retry after lock release charges once');
$reset();
$other->beginTransaction();
$other->exec('UPDATE fortress SET wood=wood+1 WHERE owner=3');
try {
    $a=new Account();
    $fight=$a->fortressAttack(1);
    checkFort(count($fight)>=5 && $fort(1)['wood']==101100 && !$fort(1)['enemyid'], 'fight completes even if next target is busy');
} finally { $other->rollBack(); }
checkFort($a->newFortressEnemy(false) && !$fort(1)['enemytime'] && $player(1)['silver']==1000000000,'free preview recovers after busy target');
$other->beginTransaction();
$other->exec("UPDATE sf_auc_lots SET ends=UNIX_TIMESTAMP()+120 WHERE id=$lot");
$worker = proc_open([PHP_BINARY, __DIR__.'/fortress_mysql_test.php', (string)$port, $schema, 'settle'], [], $pipes);
try {
    for ($i=0; $i<100; $i++) {
        if ($one("SELECT COUNT(*) FROM performance_schema.data_lock_waits WHERE BLOCKING_ENGINE_TRANSACTION_ID IN
            (SELECT trx_id FROM information_schema.innodb_trx WHERE trx_mysql_thread_id=" . (int)$other->query("SELECT CONNECTION_ID()")->fetchColumn() . ")")) break;
        usleep(50000);
    }
} finally { $other->commit(); }
checkFort(proc_close($worker)===0 && $i<100 && $one("SELECT status FROM sf_auc_lots WHERE id=$lot")==='live', 'settlement rechecks extension after lock wait');
$db->exec("UPDATE sf_auc_lots SET ends=1 WHERE id=$lot");
sf_auc_settle($db);
checkFort($one("SELECT status FROM sf_auc_lots WHERE id=$lot")==='unsold','expired auction still closes');
