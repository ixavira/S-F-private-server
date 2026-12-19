<?php
// Standalone regression checks with no live database or player session.
if (PHP_SAPI !== 'cli') exit;
require_once __DIR__.'/../sf/misc.php';
require_once __DIR__.'/../sf/entity.php';
require_once __DIR__.'/../sf/player.php';
require_once __DIR__.'/../sf/account.php';
require_once __DIR__.'/../sf/simulate.php';
require_once __DIR__.'/../sf/settings.helpers.php';

function checkProgression($ok, string $message): void {
    if (!$ok) throw new RuntimeException($message);
}
function sf_camp_bonus(array $data, string $key): float { return 0; }
function sf_terr_keys(): array { return []; }
$levelLimit = 999;
$__gm_cache[17] = [];
$account = new class extends Account {
    public function __construct() {
        $this->data = ['ID'=>17, 'guild'=>0, 'album'=>0, 'tower'=>0, 'lvl'=>1, 'expType'=>0, 'exp'=>0,
            'quest_exp1'=>1, 'quest_exp2'=>1000, 'quest_silver1'=>123, 'quest_silver2'=>456];
    }
    public function checkAchievements() {}
    public function unlockFeature($forceDungeons=false) { return ''; }
};
for ($level = 0; $level <= 999; ++$level) {
    $account->data['lvl'] = $level;
    $reward = $account->getTavernQuestReward(1);
    checkProgression($reward['exp'] === 1 + intdiv($level, 100), "XP at level $level");
    checkProgression($reward['silver'] === 123, "Gold at level $level");
}
$account->data['lvl'] = 998;
$account->data['exp'] = Player::getExp(997) - 1;
$account->addExp(2, false);
checkProgression($account->data['lvl'] === 999 && $account->data['exp'] === 0, 'Reached the cap');
$account->addExp(1234, false);
checkProgression($account->data['lvl'] === 999 && $account->data['exp'] === 0, 'Stayed at the cap');
checkProgression($account->getTavernQuestReward(2)['exp'] === 10000, 'Quest XP at the cap');
$xpGenVersion = $goldbonus = $xpbonus = 1;
$currEvent = $currSpecialSub = 0;
checkProgression(Account::generateQuest(999)['exp'] > 0, 'Generated XP at the cap');

$mask = sf_tavern_event_bits(['1','8','14']);
sf_apply_tavern_override($mask);
checkProgression(sf_event_on('gold') && sf_event_on('blacksmith') && sf_event_on('luckyday'), 'Selected events');
checkProgression(!sf_event_on('xp') && Misc::getEvent()[2] === 1 && $goldbonus === 5, 'Independent bonuses');
sf_apply_tavern_override(0);
checkProgression(sf_event_mask() === 0 && $xpbonus === 1 && $goldbonus === 1, 'Events off');
try {
    sf_tavern_event_bits(['1','99']);
    throw new RuntimeException('Accepted an unknown event');
} catch (InvalidArgumentException $expected) {}

class TestFighter {
    public $class = 2, $crit = 0, $block = 0, $maxHp = 100, $hp = 100, $dmg_min = 1000, $dmg_max = 1000;
    public function __construct(public int $ID) {}
    public function getReactionValue() { return $this->ID === 1 ? 10 : 0; }
    public function dmg($amount) { $this->hp -= $amount; }
}
foreach ([100,1000,5000000000] as $damage) {
    $attacker = new TestFighter(1);
    $attacker->dmg_min = $attacker->dmg_max = $damage;
    $sim = new Simulation($attacker, new TestFighter(2));
    $sim->simulate();
    checkProgression($sim->winnerID === 1 && $sim->fightLog === '1,0,'.(100 - $damage), 'Lethal hit '.$damage);
}
echo "Tavern XP, normal cap, events and damage checks passed.\n";
