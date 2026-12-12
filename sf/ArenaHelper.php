<?php

/** Integer balances cross the database / packet boundary as decimal strings.
 *  The Unity idle model parses these fields as doubles, unlike normal game gold.
 */
final class ArenaHelper
{
    private const MILESTONES = [25, 50, 100, 250, 500, 1000, 2500, 5000, 10000, 25000, 50000];

    // Keep fractional growth between levels. Round only the individual quote.
    public static function getCost(int $basePrice, int $level): string
    {
        static $growth = ['1'];
        // A newly created account has five notes and no seats. The first seat
        // consumes that starter balance. Subsequent quotes use the six-note base.
        if ($level === 0 && $basePrice === 6) return '5';
        // Beyond this point even a base price of one exceeds the client's double range.
        if ($level < 0 || $level > 24000 || $basePrice < 1) return '0';
        for ($i = count($growth); $i <= $level; ++$i) {
            $growth[] = bcmul($growth[$i - 1], '1.03', 32);
        }
        $price = bcadd(bcmul((string)$basePrice, $growth[$level], 1), '0.5', 0);
        return is_finite((float)$price) ? $price : '0';
    }

    /** Return the cumulative prices for the requested quantities in one pass. */
    public static function prices(int $base, int $level, array $quantities = [1, 10, 25, 100]): array
    {
        $totals = array_fill_keys($quantities, '0');
        $sum = '0';
        $last = max($quantities);
        for ($n = 1; $n <= $last; ++$n) {
            $unit = self::getCost($base, $level + $n - 1);
            if ($unit === '0') break;
            $sum = bcadd($sum, $unit, 0);
            if (isset($totals[$n]) && is_finite((float)$sum)) $totals[$n] = $sum;
        }
        return $totals;
    }

    /** MAX uses the same rounded unit prices as x1, including the unlock. */
    public static function purchase(int $base, int $level, int $quantity, string $money): ?array
    {
        if (!in_array($quantity, [-1, 1, 10, 25, 100], true)) return null;
        $bought = 0;
        while ($quantity === -1 || $bought < $quantity) {
            $unit = self::getCost($base, $level + $bought);
            if ($unit === '0' || bccomp($money, $unit, 0) < 0) break;
            $money = bcsub($money, $unit, 0);
            ++$bought;
        }
        if (!$bought || ($quantity !== -1 && $bought !== $quantity)) return null;
        return [$level + $bought, $money];
    }

    public static function runeMultiplier(string $runes): string
    {
        return bcadd('1', bcdiv($runes, '20', 0), 0);
    }

    public static function scale(string $amount, float $factor): string
    {
        return bcadd(bcmul($amount, sprintf('%.12F', max(0, $factor)), 1), '0.5', 0);
    }

    /** Each entry contains whole notes per cycle and the duration in seconds. */
    public static function production(array $player): array
    {
        $runes = Misc::getArenaRuneForMath($player['arena_rune'] ?? 0);
        $multiplier = self::runeMultiplier($runes);
        $money = explode(',', $player['arena_boost_money'] ?? '');
        $speed = explode(',', $player['arena_boost_speed'] ?? '');
        $income = $GLOBALS['arena_multiply'] * gm_mult($player, 'arena_money');
        $timeFactor = 1 - max(0, gm_bonus($player, 'arena_money_time')) / 100;
        $result = [];
        foreach ($GLOBALS['arena'] as $id => [, $base, $seconds]) {
            $level = max(0, (int)($player['arena_manager_'.$id] ?? 0));
            $tier = 0;
            foreach (self::MILESTONES as $threshold) {
                if ($level < $threshold) break;
                ++$tier;
            }
            $boost = max(0, (int)($money[$id - 1] ?? 0));
            $amount = bcmul($multiplier, (string)$level, 0);
            $amount = bcmul($amount, (string)$base, 0);
            $amount = self::scale($amount, $income * (2 ** ($tier + $boost)));
            $seconds = $GLOBALS['arena_calculator'][$id][$tier] ?? floor($seconds * (0.8 ** $tier));
            if (($speed[$id - 1] ?? 0) > 0) $seconds = floor($seconds / 2);
            $result[$id] = [$amount, max(1, (int)floor($seconds * $timeFactor))];
        }
        return $result;
    }

    public static function balances(array $player): array
    {
        $money = Misc::normalizeUnsignedIntString($player['arena_dollar'] ?? 0);
        $earned = Misc::normalizeUnsignedIntString($player['arena_rune_temp'] ?? 0);
        return [$money, bccomp($money, $earned, 0) > 0 ? $money : $earned];
    }

    public static function sacrifice(array $player): string
    {
        [, $earned] = self::balances($player);
        return bcdiv($earned, '10000', 0);
    }

    public static function credit(array $player, string $notes): array
    {
        [$money, $earned] = self::balances($player);
        $progress = self::scale($notes, gm_mult($player, 'arena_rune_speed'));
        return [bcadd($money, $notes, 0), bcadd($earned, $progress, 0)];
    }

    public static function skip(array $player, int $seconds): array
    {
        $reward = '0';
        foreach (self::production($player) as [$amount, $period]) {
            $share = bcdiv(bcmul($amount, (string)$seconds, 0), (string)$period, 12);
            $reward = bcadd($reward, $share, 12);
        }
        return self::credit($player, bcadd($reward, '0', 0));
    }
}
