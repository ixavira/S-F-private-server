<?php
declare(strict_types=1);

// CLI only. Uses an empty, randomly named schema on a local test instance.
// php tools/economy_mysql_test.php PORT    (SF_TEST_USER and SF_TEST_PASSWORD optional)
if (PHP_SAPI !== 'cli') exit;
require_once __DIR__ . '/../sf/world_maintenance.php';
require_once __DIR__ . '/../sf/rewarble.php';
require_once __DIR__ . '/../sf/mystic.php';

function checkEconomy(bool $ok, string $test): void
{
    if (!$ok) throw new RuntimeException($test);
    echo "PASS $test\n";
}

$port = (int) ($argv[1] ?? 0);
if ($port < 1 || $port > 65535) throw new InvalidArgumentException('Specify the local MySQL test port.');
$db = new PDO("mysql:host=127.0.0.1;port=$port;charset=utf8mb4", getenv('SF_TEST_USER') ?: 'root',
    getenv('SF_TEST_PASSWORD') ?: '', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$db->exec("SET sql_mode=''");
if (isset($argv[2])) {
    if (!preg_match('/^sf_test_[a-f0-9]{16}$/D', $argv[2])) exit(2);
    $db->exec("USE " . $argv[2]);
    if ($argv[3] === 'score') sf_terr_tick($db, 1);
    elseif ($argv[3] === 'spawn') sf_boss_current($db);
    else exit(2);
    exit;
}
$schema = 'sf_test_' . bin2hex(random_bytes(8));
$one = static fn(string $sql) => $db->query($sql)->fetchColumn();
$race = static function (string $job) use ($port, $schema): void {
    $jobs = [];
    for ($i=0; $i<4; ++$i) {
        $jobs[] = proc_open([PHP_BINARY, __FILE__, (string) $port, $schema, $job], [], $pipes);
    }
    foreach ($jobs as $worker) if (proc_close($worker) !== 0) throw new RuntimeException("Failed $job worker");
};
$db->exec("CREATE DATABASE $schema CHARACTER SET utf8mb4");
try {
    $db->exec("USE $schema");
    $db->exec("CREATE TABLE players(ID INT PRIMARY KEY, name TEXT, guild INT, poll INT, mush BIGINT, renew INT DEFAULT 0,
        silver BIGINT DEFAULT 0, premium INT DEFAULT 0, premium_until BIGINT DEFAULT 0, premium_daily_last BIGINT DEFAULT 0);
        INSERT INTO players(ID,name,guild,poll,mush) VALUES (1,'Fixture',1,0,0);
        CREATE TABLE guilds(ID INT PRIMARY KEY, name TEXT);
        INSERT INTO guilds VALUES(1,'Guild');
        CREATE TABLE fortress(owner INT);
        CREATE TABLE underworld(owner INT);
        CREATE TABLE items(owner INT,ID INT,slot INT,type INT,item_id INT,dmg_min INT,dmg_max INT,
            a1 INT,a2 INT,a3 INT,a4 INT,a5 INT,a6 INT,value_silver INT,value_mush INT);
        CREATE TABLE messages(sender INT,reciver INT,time INT,topic TEXT,message TEXT)");
    sf_pay_ensure_schema($db);
    sf_rw_ensure_schema($db);
    sf_bank_schema($db);
    sf_boss_schema($db);
    sf_terr_schema($db);
    mystic_schema($db);
    mystic_schema($db);
    $xp = mystic_conf()['xp_per_level'];
    mystic_add_exp($db, ['ID'=>1,'lvl'=>999], $xp);
    checkEconomy((int) $one('SELECT mystic_level FROM god_mayhem WHERE player_id=1') === 1, 'Fresh Mystic schema and XP');
    $order = $db->prepare("INSERT INTO shop_orders(id,player_id,article_identifier,address,addr_index,content_json,status)
                            VALUES(?,?,?,?,0,?,?)");
    $pack = json_encode([['type'=>'mushrooms','amount'=>100]]);
    $order->execute([1,99,'pack','a',$pack,'confirming']);
    checkEconomy(!sf_pay_grant_order($db,1) && (int) $one('SELECT granted_at FROM shop_orders WHERE id=1') === 0,
        'Missing recipient leaves order undelivered');
    $db->exec("UPDATE shop_orders SET satoshi=100, received_satoshi=100 WHERE id=1");
    checkEconomy(iterator_to_array(sf_pay_claim_due_orders($db)) === [1]
        && !iterator_to_array(sf_pay_claim_due_orders($db)), 'Confirmation retry after expiry observes the poll interval');
    $order->execute([2,1,'pack','b',$pack,'confirming']);
    checkEconomy(sf_pay_grant_order($db,2) && !sf_pay_grant_order($db,2) && (int) $one('SELECT mush FROM players') === 100,
        'One credit for repeated order checks');
    $order->execute([3,1,'bundle','c',json_encode([['type'=>'mushrooms','amount'=>50],['type'=>'premium','days'=>1]]),'giftcard']);
    $db->exec("INSERT INTO rewarble_codes(id,player_id,code,code_hash,article_identifier,mush,order_id)
               VALUES(1,1,'fixture','1','bundle',50,3),(2,0,'fixture','2','source-files',0,4)");
    $db->exec("CREATE TRIGGER reject_receipt BEFORE UPDATE ON shop_orders FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Simulated failure'");
    $failed = sf_rw_approve($db,1,1);
    checkEconomy(!$failed['ok'] && $one('SELECT status FROM rewarble_codes WHERE id=1') === 'pending'
        && (int) $one('SELECT mush FROM players') === 100 && !(int) $one('SELECT premium FROM players'),
        'Failed gift receipt rolls back code, premium and currency');
    $db->exec('DROP TRIGGER reject_receipt');
    checkEconomy(sf_rw_approve($db,1,1)['ok'] && !sf_rw_approve($db,1,1)['ok']
        && (int) $one('SELECT mush FROM players') === 150 && (int) $one('SELECT premium FROM players') === 1,
        'Gift retry delivers once');
    $order->execute([4,0,'source-files','d',json_encode([['type'=>'source_files','amount'=>1]]),'giftcard']);
    checkEconomy(sf_rw_approve($db,2,1)['ok'] && $one('SELECT fulfilment_status FROM shop_orders WHERE id=4') === 'paid_contact_pending',
        'Guest order creates a manual fulfilment task');
    $db->exec("INSERT INTO sf_bank_bonds(guild_id,issuer_id,target,sold,rate,days,created,sale_ends) VALUES(1,1,100,100,5,7,0,0)");
    sf_bank_bond_settle($db);
    checkEconomy((int) $one('SELECT gold FROM guild_camp_treasury') === 100, 'First guild bond initializes treasury');
    $race('spawn');
    checkEconomy((int) $one("SELECT COUNT(*) FROM sf_boss WHERE status='live'") === 1, 'Concurrent boss creation');
    $db->exec('UPDATE players SET silver=10000');
    checkEconomy(sf_bank_fund_invest($db, ['ID'=>1], 100) === '' && (int) $one('SELECT silver FROM players') === 0,
        'Investment debits gold once');
    $db->exec("UPDATE sf_boss SET status='dead', finished=UNIX_TIMESTAMP();
        INSERT INTO sf_boss_hits(boss_id,player_id,player_name,damage) VALUES(1,1,'Fixture',100);
        CREATE TRIGGER reject_payout BEFORE INSERT ON sf_payouts FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='Simulated failure'");
    try { sf_bank_settle_fund($db,1); } catch (PDOException $e) { if ($e->getCode() != 45000) throw $e; }
    try { sf_boss_pay($db,1); } catch (PDOException $e) { if ($e->getCode() != 45000) throw $e; }
    checkEconomy($one('SELECT result FROM sf_bank_fund') === '' && !(int) $one('SELECT paid FROM sf_boss')
        && !(int) $one('SELECT COUNT(*) FROM sf_chest_grants'), 'Payout failures keep boss and fund retryable');
    $db->exec('DROP TRIGGER reject_payout');
    sf_terr_state($db);
    sf_terr_season($db);
    $db->exec("UPDATE sf_terr_seasons SET started=1000,ends=4600;
        UPDATE sf_terr_state SET owner=1,last_tick=1000 WHERE region=1");
    $db->beginTransaction();
    sf_terr_tick($db, 1);
    $db->rollBack();
    checkEconomy(!(int) $one('SELECT COUNT(*) FROM sf_terr_points') && (int) $one('SELECT last_tick FROM sf_terr_state WHERE region=1') === 1000,
        'Scoring respects the caller transaction');
    $race('score');
    checkEconomy((float) $one('SELECT points FROM sf_terr_points') === 5.0, 'Concurrent scoring counts one hour and stops at deadline');
    checkEconomy(sf_world_maintenance($db) && sf_world_maintenance($db), 'Repeatable background maintenance');
    checkEconomy((int) $one("SELECT COUNT(*) FROM sf_payouts WHERE source='boss'") === 1
        && (int) $one("SELECT SUM(gold) FROM sf_payouts WHERE source='fund'") === 130, 'Exactly one boss and fund payout');
    checkEconomy((int) $one("SELECT COUNT(*) FROM sf_terr_seasons WHERE status='live'") === 1
        && (int) $one("SELECT COUNT(*) FROM sf_terr_seasons WHERE status='done'") === 1
        && (int) $one('SELECT MAX(owner) FROM sf_terr_state') === 0, 'Season closes once and resets map');
} finally {
    if ($db->inTransaction()) $db->rollBack();
    $db->exec("DROP DATABASE $schema");
}
