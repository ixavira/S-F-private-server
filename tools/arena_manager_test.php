<?php
// CLI regression checks. No database or player session required.
if (PHP_SAPI !== 'cli') exit;
require_once __DIR__.'/../sf/misc.php';
require_once __DIR__.'/../sf/ArenaHelper.php';
require_once __DIR__.'/../sf/item.php';

function arenaCheck(bool $ok, string $label): void
{
    if (!$ok) throw new RuntimeException($label);
}

$examples = [
    // Base, displayed x1 at levels 1, 2 and 10, high level and its abbreviated MIN.
    [6, 6, 6, 8, 961, 13.023e12],
    [100, 103, 106, 134, 706, 115.633e9],
    [2500, 2575, 2652, 3360, 1091, 253.135e15],
    [50000, 51500, 53045, 67196, 866, 6.546e15],
    [1000000, 1030000, 1060900, 1343916, 629, 118.745e12],
    [25000000, 25750000, 26522500, 33597909, 315, 276.481e9],
    [500000000, 515000000, 530450000, 671958190, 49, 2.128e9],
    [10000000000, 10300000000, 10609000000, 13439163793, 341, 238.503e12],
    [250000000000, 257500000000, 265225000000, 335979094836, 401, 35.129e15],
    [5000000000000, 5150000000000, 5304500000000, 6719581896721, 10, 6.72e12],
];
foreach ($examples as [$base, $first, $second, $tenth, $high, $minimum]) {
    foreach ([0 => $base === 6 ? 5 : $base, 1 => $first, 2 => $second, 10 => $tenth] as $level => $price) {
        arenaCheck(ArenaHelper::getCost($base, $level) === (string)$price, "Price $base at $level");
    }
    arenaCheck(abs(ArenaHelper::getCost($base, $high) / $minimum - 1) < 0.00015, "MIN $base at $high");
    foreach (ArenaHelper::prices($base, $high) as $count => $cost) {
        $expected = [$high + $count, '0'];
        arenaCheck(ArenaHelper::purchase($base, $high, $count, $cost) === $expected, "Bulk $base x$count");
        arenaCheck(ArenaHelper::purchase($base, $high, -1, $cost) === $expected, "MAX $base x$count");
        arenaCheck(ArenaHelper::purchase($base, $high, $count, bcsub($cost, '1', 0)) === null, 'Overspend');
    }
}
$balance = '1'.str_repeat('0', 165);
arenaCheck(Misc::getArenaRuneForMath($balance) === $balance, 'Rune truncation');
arenaCheck(ArenaHelper::runeMultiplier('2000') === '101', 'Rune bonus');
arenaCheck(ArenaHelper::sacrifice(['arena_rune_temp' => $balance]) === substr($balance, 0, -4), 'Sacrifice');
foreach ([31=>50, 32=>50, 33=>5, 34=>10, 35=>15, 36=>75, 37=>75, 38=>75, 39=>25, 40=>60, 41=>60, 42=>60] as $id=>$max) {
    arenaCheck(Item::shopRuneValue($id, '999') === 0, 'Rune unlock');
    arenaCheck(Item::shopRuneValue($id, $balance) === $max, "Rune $id");
}
echo "Arena Manager checks passed.\n";
