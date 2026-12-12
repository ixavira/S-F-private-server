<?php

class ArenaHelper {

    /**
     * Breakpoints for cost increment tiers.
     * key = Max Level for this tier
     * value = Multiplier for the Increment (Base increment * value)
     */
    private static $tiers = [
        25 => 1,
        100 => 2,
        250 => 5,
        500 => 10,
        1000 => 25,
        2500 => 50,
        5000 => 100,
        10000 => 250,
        25000 => 500,
        50000 => 1000,
        PHP_INT_MAX => 2500 // Cap at some point
    ];

    /**
     * Calculates the Base Increment based on the building's base cost.
     * Heuristic: Increment is roughly BaseCost / 25 (4%), but at least 1.
     */
    private static function getBaseIncrement($basePrice) {
        $inc = floor($basePrice / 25);
        return max(1, $inc);
    }

    /**
     * Returns the Increment for a specific level.
     */
    private static function getIncrementStep($basePrice, $level) {
        $baseInc = self::getBaseIncrement($basePrice);
        
        foreach (self::$tiers as $limit => $mult) {
            if ($level <= $limit) {
                return $baseInc * $mult;
            }
        }
        return $baseInc * 2500;
    }

    /**
     * Returns the accumulated cost offset for a given level.
     * This is the "Sum of increments" up to this level.
     * Calculating this dynamically can be expensive, so for now we stick to 
     * a simplified model or iterate if levels are low. For high levels we need a formula.
     * 
     * To keep it simple and performant for now:
     * We will APPROXIMATE just for the single-level calc if needed, 
     * but strictly speaking, Cost(L) = Base + Sum(Steps[1..L]).
     */
    public static function getCost($basePrice, $level) {
        // IF Level 0 (Upgrade to 1), Cost = BasePrice
        if ($level == 0) return $basePrice;

        // Otherwise: Cost = PreviousCost + Increment(PreviousLevel)
        // This recursive definition is hard for random access.
        // Let's implement an explicit formula summation.
        
        $currentCost = $basePrice;
        $currentLvl = 0; // Start at 0 to ensure L=1 cost is Base + Step
        $baseInc = self::getBaseIncrement($basePrice);

        // Fast-forward tiers
        foreach (self::$tiers as $limit => $mult) {
            $step = $baseInc * $mult;
            
            if ($level <= $limit) {
                // The target level is in this tier.
                // Levels covered in this tier so far: ($level - $currentLvl)
                $count = $level - $currentLvl;
                $currentCost += $count * $step;
                return $currentCost;
            } else {
                // We pass this entire tier.
                $count = $limit - $currentLvl; // e.g. 0 to 25 is 25 steps
                $currentCost += $count * $step;
                $currentLvl = $limit; 
            }
        }
        return $currentCost;
    }

    /**
     * Calculates how many levels can be bought with $money.
     * Returns total levels purchasable.
     */
    public static function getMaxBuy($basePrice, $currentLevel, $money) {
        if ($money <= 0) return 0;

        // If locked (Level 0), buy unlock first
        $levelsBought = 0;
        if ($currentLevel == 0) {
            if ($money < $basePrice) return 0;
            $money -= $basePrice;
            $currentLevel = 1;
            $levelsBought = 1;
        }

        $baseInc = self::getBaseIncrement($basePrice);
        $currentCost = self::getCost($basePrice, $currentLevel);

        // Iterate through tiers
        foreach (self::$tiers as $limit => $mult) {
            if ($currentLevel > $limit) continue;

            $step = $baseInc * $mult;
            
            // In this tier, cost increases linearly: Cost(k) = StartCost + k*Step
            // We want to buy n items.
            // Sum = n*StartCost + Step * (n*(n-1)/2)  <-- Arithmetic Series Sum?
            // Actually:
            // Item 1 (Level L): Cost C
            // Item 2 (Level L+1): Cost C + S
            // Item 3 (Level L+2): Cost C + 2S
            // ...
            // Item n: Cost C + (n-1)S
            // Sum = n*C + S * ( (n-1)*n / 2 )
            
            // We need to solve for n within this tier limit.
            // Max items we can buy in this tier:
            $maxInTier = $limit - $currentLevel; // e.g. L=1, Limit=25. Can buy 24 more upgrades (to reach L=25 cost).
            // Wait, logic: At level 1, price is X. We buy to become Level 2.
            // So if currentLevel = 1, we are buying upgrade TO Level 2.
            $maxInTier = $limit - $currentLevel + 1; 

            // Quadratic equation: A*n^2 + B*n - Money = 0
            // Sum = n*C + S/2 * (n^2 - n)
            // Sum = (S/2)n^2 + (C - S/2)n
            
            $A = $step / 2;
            $B = $currentCost - ($step / 2);
            $C_val = -$money;
            
            // n = (-B + sqrt(B^2 - 4AC)) / 2A
            $discriminant = $B*$B - 4*$A*$C_val;
            
            if ($discriminant < 0) $n = 0;
            else $n = floor( (-$B + sqrt($discriminant)) / (2*$A) );
            
            // Clamp to tier limit
            if ($n > $maxInTier) {
                // We can afford more than this tier offers.
                // Pay for this entire tier and continue.
                $n = $maxInTier;
                
                // Cost for n items:
                $tierCost = $n * $currentCost + $step * ($n * ($n - 1) / 2);
                
                $money -= $tierCost;
                $levelsBought += $n;
                $currentLevel += $n;
                
                // Update current cost for next tier
                // Next item cost = Cost of last item + Step
                // Last item was index (n-1) => Cost + (n-1)Step
                // Next start cost (start of next tier) logic: 
                // Actually, just re-calculate getCost or update properly.
                // CurrentCost at start of loop was Cost(L).
                // We bought n items. New level is L+n.
                // Cost(L+n) needs to be calculated for next loop.
                // But wait, the Step changes!
                // The cost at the boundary needs to be continuous??
                // Usually games do: New Tier Step applied to the Base of that tier.
                // Let's assume Cost jumps continuosly based on previous cost.
                // Cost(NewL) = Cost(OldL + n - 1) + OldStep ?? Or NewStep?
                // Step implies increase for NEXT level.
                // Let's assume the Cost value itself just keeps incrementing, but the AMOUNT it increments by changes.
                // So LastCost = Cost + (n-1)*Step.
                // NewStartCost = LastCost + NewStep? Or LastCost + OldStep?
                // Usually logic is: "To upgrade FROM L to L+1 costs X".
                // If L is in Tier 1, increment is Step1.
                // So if we are at Limit (e.g. 25). Upgrade 25->26. L=25.
                // Increment is Step1.
                // So Cost(26) = Cost(25) + Step1.
                // Then at L=26 (Tier 2). Upgrade 26->27. Increment is Step2.
                // So Cost(27) = Cost(26) + Step2.
                
                $lastItemCost = $currentCost + ($n - 1) * $step;
                $currentCost = $lastItemCost + $step; // Cost for *next* item still uses old step? 
                // No, if we cross tier, the NEXT increment depends on the new level.
                // Let's rely on getCost for safety between tiers to avoid drift.
                $currentCost = self::getCost($basePrice, $currentLevel);
                
            } else {
                // We cannot finish this tier.
                $levelsBought += $n;
                return $levelsBought;
            }
        }
        
        return $levelsBought;
    }

    /**
     * Calculates the total cost to buy $quantity levels starting from $currentLevel.
     */
    public static function getTotalCost($basePrice, $currentLevel, $quantity) {
        if ($quantity <= 0) return 0;
        
        $totalCost = 0;
        $levelsToBuy = $quantity;

        // If locked (Level 0), first level is fixed base price
        if ($currentLevel == 0) {
            $totalCost += $basePrice;
            $levelsToBuy--;
            $currentLevel = 1;
        }

        if ($levelsToBuy <= 0) return $totalCost;

        $baseInc = self::getBaseIncrement($basePrice);
        $currentCost = self::getCost($basePrice, $currentLevel);

        // Iterate through tiers
        foreach (self::$tiers as $limit => $mult) {
            if ($currentLevel > $limit) continue;

            $step = $baseInc * $mult;
            $maxInTier = $limit - $currentLevel; // quantity remaining in this tier logic?
            // currentLevel is ALREADY bought. We are buying level currentLevel+1.
            // So if L=1, Limit=25. We can buy 2, 3... 25.
            // Items count = 25 - 1 = 24 items.
            // Wait, standard fencepost check.
            // Cost(L) is cost to reach L+1? No, my definition:
            // getCost(L) = Cost to buy next level.
            // So if I am at L=1. getCost(1) = Cost of L=2.
            // The tier Limit 25 usually means "Up to Level 25".
            // So Level 25 uses Step 1. Level 26 uses Step 2.
            // So if currentLevel = 1. We occupy "Level 1 slot".
            // We can upgrade until we ARE Level 25.
            // So we can buy (25 - 1) times?
            // Yes.
            
            $availableSlots = $limit - $currentLevel;
            
            if ($availableSlots <= 0) continue; // Should not happen if loop logic is correct

            $n = min($levelsToBuy, $availableSlots);
            
            // Sum of n items with arithmetic progression
            // First item cost: $currentCost
            // Last item cost: $currentCost + ($n-1)*$step
            // Sum = n * ($First + $Last) / 2
            
            $lastItemCost = $currentCost + ($n - 1) * $step;
            $sum = $n * ($currentCost + $lastItemCost) / 2;
            
            $totalCost += $sum;
            $levelsToBuy -= $n;
            $currentLevel += $n;
            
            // Advance current cost to the start of next block
            // New cost starts at LastItemCost + Step
            // But wait, if we cross tier, the next item might have different Step.
            // So we should rely on getCost or calculate carefully.
            // To be safe: Re-calculate currentCost using getCost($currentLevel)
            // Optimization: The next item will be at $currentLevel (which is now $limit or intermediate).
            // If it's intermediate, we stay in loop (but $levelsToBuy is 0).
            // If it's Limit, next iteration handles it.
            // Just update $currentCost for the next iteration (if needed).
            if ($levelsToBuy > 0) {
                $currentCost = self::getCost($basePrice, $currentLevel);
            } else {
                break;
            }
        }
        
        return $totalCost;
    }
}
?>
