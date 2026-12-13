<?php
// CLI only. No database or live player data needed.
if (PHP_SAPI !== 'cli') exit;
require_once __DIR__.'/../sf/misc.php';
require_once __DIR__.'/../sf/entity.php';
require_once __DIR__.'/../sf/player.php';
require_once __DIR__.'/../sf/account.php';
require_once __DIR__.'/../sf/item.php';
require_once __DIR__.'/../sf/premium.php';

function sf_terr_keys() { return []; }
function sf_camp_bonus(array $data, string $key): float {
    return $key === 'tavern_gold_limit' ? ($GLOBALS['vault'] ?? 0) : 0;
}

$levelLimit = 10000;
$premiumPerks = ['tavern_gold' => 50];
$boostGoldPercent = 50;
$__gm_cache[1] = [];
$account = new class extends Account {
    public function __construct() {
        $this->data = [
            'ID' => 1, 'lvl' => 999, 'album' => 0, 'tower' => 0, 'guild' => 0,
            'quest_silver1' => 5000000000, 'quest_silver2' => 1000000000,
            'quest_silver3' => 123456789,
        ];
    }
};

function checkTavernSilver(int $expected, int $slot = 1): void {
    global $account;
    $actual = $account->getTavernQuestReward($slot)['silver'];
    if ($actual !== $expected) throw new RuntimeException("Slot $slot expected $expected silver, got $actual");
}

if (Account::getQuestGold(10000, 5) <= 4294967295 || Account::getEconomyGoldUnit(10000, 5) !== 250000000) {
    throw new RuntimeException('Tavern generation and other economy limits must be independent');
}
checkTavernSilver(2000000000);
checkTavernSilver(123456789, 3);
$account->data['tower'] = 25;
checkTavernSilver(2500000000);
$account->data['tower'] = 0;
$account->data['premium'] = 1;
checkTavernSilver(3000000000);
$account->data['boost_gold_until'] = time() + 3600;
checkTavernSilver(4000000000);
checkTavernSilver(2250000000, 2);
$account->data['premium'] = 0;
checkTavernSilver(3000000000);
$account->data['boost_gold_until'] = 0;
$account->equip = [(object)['type' => 9, 'enchanted' => true]];
checkTavernSilver(2200000000);
$account->equip = [(object)['raw' => ['a3' => 31, 'a6' => 30]]];
checkTavernSilver(2600000000);
$account->equip[] = $account->equip[0];
checkTavernSilver(3000000000);
$account->equip = [];
$__gm_cache[1] = ['tavern_gold' => 20];
checkTavernSilver(2400000000);
$account->data['tower'] = 100;
$__gm_cache[1]['tavern_gold_cap'] = 10000000;
$vault = 20;
checkTavernSilver(6000000000);

// Only the accepted slot keeps its value across changes to equipment or boosts.
$account->data['status'] = 2;
$account->data['status_extra'] = 1;
$account->data['quest_reward_silver'] = '4000000000';
checkTavernSilver(4000000000);
checkTavernSilver(2400000000, 2);
$account->data['quest_reward_silver'] = '';
checkTavernSilver(6000000000);
echo "Tavern gold checks passed.\n";
