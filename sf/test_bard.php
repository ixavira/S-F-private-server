<?php
if (PHP_SAPI !== 'cli') exit;
require_once __DIR__ . '/simulate.php';

// Mock Player Class
class Player {
    public $ID = 1;
    public $name = "BardPlayer";
    public $class = 9; // Bard
    public $hp = 100000;
    public $dmg_min = 100;
    public $dmg_max = 200;
    public $crit = 10;
    public $block = 0;
    public $dmg_bonus = 0;
    
    // Stats for Bard mechanics
    public $wit = 1000; // Constitution (High)
    public $int = 100;
    
    public function dmg($dmg) {
        $this->hp -= $dmg;
    }
    public function getTotalStats() {
        return ['wit' => $this->wit, 'int' => $this->int];
    }
}

// Mock Opponent Class
class Opponent {
    public $ID = 2;
    public $name = "Enemy";
    public $class = 1; // Warrior
    public $hp = 100000;
    public $dmg_min = 50;
    public $dmg_max = 100;
    public $crit = 10;
    public $block = 10;
    public $dmg_bonus = 0;
    
    public $wit = 100;
    public $int = 100; // Low Int
    
    public function dmg($dmg) {
        $this->hp -= $dmg;
    }
    public function getTotalStats() {
        return ['wit' => $this->wit, 'int' => $this->int];
    }
}

$player = new Player();
$opponent = new Opponent();

$simulation = new Simulation($player, $opponent);
$simulation->simulate();

echo "Fight Log Length: " . strlen($simulation->fightLog) . "\n";
// Look for Bard animation codes
if (strpos($simulation->fightLog, '233,0') !== false) {
    echo "Found 233 (3 remaining, quality 3)\n";
} else {
    echo "MISSING 233\n";
}
if (strpos($simulation->fightLog, '223,0') !== false) {
    echo "Found 223 (2 remaining, quality 3)\n";
} else {
    echo "MISSING 223\n";
}
if (strpos($simulation->fightLog, '213,0') !== false) {
    echo "Found 213 (1 remaining, quality 3)\n";
} else {
    echo "MISSING 213\n";
}
if (strpos($simulation->fightLog, '202,0') !== false) {
    echo "Found 202 (end marker, quality 2)\n";
} else {
    echo "No 202 in this run\n";
}

echo "\n--- Simulation 1 (High Stats) ---\n";
// ... (Existing checks)

// Simulation 2: Low Stats (Short Duration)
echo "\n--- Simulation 2 (Low Stats) ---\n";
$player2 = new Player();
$player2->wit = 100; // Low Con
$player2->int = 1000; // High Int Enemy
// Ratio ~ 0.09. 3.5 * 0.09 = 0.3. Round 1. Duration = 1.

$opponent2 = new Opponent();
$opponent2->wit = 100;
$opponent2->int = 1000; // High Int

$sim2 = new Simulation($player2, $opponent2);
$sim2->simulate();

if (strpos($sim2->fightLog, '202,0') !== false) {
    echo "Found 202 in Short Song\n";
} else {
    echo "No 202 in Short Song\n";
}
// Simulation 3: Visual Check (Run multiple times to find different quality colors)
echo "\n--- Simulation 3 (Visual Check for 211/212/213 and 221/222/223) ---\n";
for($i=0; $i<20; $i++){
    $p = new Player();
    $p->wit = 100;
    $p->int = 1000;
    
    $o = new Opponent();
    $o->wit = 100;
    $o->int = 1000;
    
    $s = new Simulation($p, $o);
    $s->simulate();
    
    // Two visual slots (22x / 21x), each with 3 quality colors
    if(strpos($s->fightLog, '211,0') !== false) echo "Found 211\n";
    if(strpos($s->fightLog, '212,0') !== false) echo "Found 212\n";
    if(strpos($s->fightLog, '213,0') !== false) echo "Found 213\n";
    if(strpos($s->fightLog, '221,0') !== false) echo "Found 221\n";
    if(strpos($s->fightLog, '222,0') !== false) echo "Found 222\n";
    if(strpos($s->fightLog, '223,0') !== false) echo "Found 223\n";
}
