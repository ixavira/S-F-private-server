<?php

// Blacksmith calculation by Greg
// 100%

// Gets exact same result as swf

class blacksmith
{
	private $item;

	function __construct($item)
	{
		// Set item
		$this->item = $item;
	}

	public static function ensureUpgradeLedger(PDO $db): void
	{
		static $ready = false;
		if ($ready) return;
		$db->exec("CREATE TABLE IF NOT EXISTS sf_blacksmith_upgrade_ledger (
			item_id BIGINT UNSIGNED NOT NULL,
			owner_id BIGINT UNSIGNED NOT NULL,
			paid_mask INT UNSIGNED NOT NULL DEFAULT 0,
			updated_at INT UNSIGNED NOT NULL DEFAULT 0,
			PRIMARY KEY (item_id),
			KEY idx_blacksmith_upgrade_owner (owner_id)
		) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
		$ready = true;
	}

	public static function getUpgradeLevelFromRaw(array $raw): int
	{
		$packed = max(0, (int) ($raw['value_mush'] ?? 0));
		return max(0, min(255, intdiv($packed % 65536, 256)));
	}

	public static function getMaxUpgradeLevel(): int
	{
		return max(1, min(20, (int) ($GLOBALS['blacksmithMaxUpgradeLevel'] ?? 20)));
	}

	public static function legacyPaidMask(int $upgradeLevel): int
	{
		$paidLevels = min(
			max(0, $upgradeLevel),
			self::getMaxUpgradeLevel(),
			max(0, (int) ($GLOBALS['blacksmithLegacyPaidUpgradeLimit'] ?? 10))
		);
		return $paidLevels <= 0 ? 0 : ((1 << $paidLevels) - 1);
	}

	public static function getPaidUpgradeMask(PDO $db, int $itemId, int $ownerId, int $upgradeLevel, bool $forUpdate = false): int
	{
		$sql = 'SELECT paid_mask FROM sf_blacksmith_upgrade_ledger WHERE item_id = :item AND owner_id = :owner';
		if ($forUpdate) $sql .= ' FOR UPDATE';
		$stmt = $db->prepare($sql);
		$stmt->execute([':item' => $itemId, ':owner' => $ownerId]);
		$value = $stmt->fetchColumn();
		if ($value !== false) return max(0, (int) $value);

		$mask = self::legacyPaidMask($upgradeLevel);
		$insert = $db->prepare('INSERT IGNORE INTO sf_blacksmith_upgrade_ledger(item_id,owner_id,paid_mask,updated_at) VALUES(:item,:owner,:mask,:stamp)');
		$insert->execute([':item' => $itemId, ':owner' => $ownerId, ':mask' => $mask, ':stamp' => time()]);

		$stmt = $db->prepare($sql);
		$stmt->execute([':item' => $itemId, ':owner' => $ownerId]);
		$value = $stmt->fetchColumn();
		if ($value === false) throw new RuntimeException('blacksmith upgrade ledger initialization failed');
		return max(0, (int) $value);
	}

	public static function storePaidUpgradeMask(PDO $db, int $itemId, int $ownerId, int $mask): void
	{
		$stmt = $db->prepare('INSERT INTO sf_blacksmith_upgrade_ledger(item_id,owner_id,paid_mask,updated_at) VALUES(:item,:owner,:mask,:stamp) ON DUPLICATE KEY UPDATE owner_id=VALUES(owner_id),paid_mask=VALUES(paid_mask),updated_at=VALUES(updated_at)');
		$stmt->execute([':item' => $itemId, ':owner' => $ownerId, ':mask' => max(0, $mask), ':stamp' => time()]);
	}

	public static function deleteUpgradeLedger(PDO $db, int $itemId, int $ownerId): void
	{
		$stmt = $db->prepare('DELETE FROM sf_blacksmith_upgrade_ledger WHERE item_id = :item AND owner_id = :owner');
		$stmt->execute([':item' => $itemId, ':owner' => $ownerId]);
	}

	private static function clientRound(float $value): int
	{
		// WebGL uses Math.Round(value, 0, MidpointRounding.AwayFromZero).
		return (int) round($value, 0, PHP_ROUND_HALF_UP);
	}

	private function withUpgradeLevel(array $raw, int $level): array
	{
		$packed = max(0, (int) ($raw['value_mush'] ?? 0));
		$low = $packed % 65536;
		$high = $packed - $low;
		$baseMushroomCost = $low % 256;
		$raw['value_mush'] = $high + $baseMushroomCost + (max(0, $level) * 256);
		return $raw;
	}

	private function calculateItemLevel(array $raw): int
	{
		$num = max(0, (int) ($raw['a4'] ?? 0));
		if ((int) ($raw['a1'] ?? 0) === 6) $num = self::clientRound($num * 1.2);
		if ((int) $this->item->type === 1 && (int) $this->item->forClass !== 1) $num = self::clientRound($num * 0.5);

		$itemId = (int) $this->item->id;
		if (in_array($itemId, [52, 66], true) && (int) ($raw['a1'] ?? 0) === 5 && (int) ($raw['a2'] ?? 0) === 0) {
			$num = self::clientRound($num / 5);
		} elseif ($this->quality($raw) === 1 && $num >= 67) {
			$num = self::clientRound($num * 0.75);
		}

		return max(0, (int) floor(pow($num, 1.2)));
	}

	public function getUpgradePrice(?array $raw = null, ?int $upgradeLevel = null): array
	{
		$raw = $raw ?? $this->item->raw;
		$upgradeLevel = $upgradeLevel ?? self::getUpgradeLevelFromRaw($raw);
		if ($upgradeLevel < 0 || $upgradeLevel >= self::getMaxUpgradeLevel()) return [0, 0];

		$itemLevel = $this->calculateItemLevel($raw);
		$qualityFactor = max(1, min(3, $this->quality($raw))) * 25;
		if ($upgradeLevel === 0) {
			$metalFactor = 150; $arcaneFactor = 0;
		} elseif ($upgradeLevel === 1) {
			$metalFactor = 200; $arcaneFactor = 1;
		} elseif ($upgradeLevel <= 7) {
			$metalFactor = ($upgradeLevel + 3) * 50;
			$arcaneFactor = $qualityFactor * ($upgradeLevel - 1);
		} elseif ($upgradeLevel === 8) {
			$metalFactor = 600; $arcaneFactor = $qualityFactor * 8;
		} elseif ($upgradeLevel === 9) {
			$metalFactor = 750; $arcaneFactor = $qualityFactor * 10;
		} else {
			$metalFactor = ($upgradeLevel + 6) * 50;
			$arcaneFactor = $qualityFactor * (($upgradeLevel * 2) - 8);
		}

		$metal = intdiv($itemLevel * $metalFactor, 100);
		$arcane = intdiv($itemLevel * $arcaneFactor, 100);
		if ((int) $this->item->type === 1 && (int) $this->item->forClass !== 1) {
			$metal *= 2; $arcane *= 2;
		}
		return [max(0, $metal), max(0, $arcane)];
	}

	public function getPaidUpgradeRefund(int $paidMask): array
	{
		$raw = $this->item->raw;
		$currentLevel = min(self::getUpgradeLevelFromRaw($raw), self::getMaxUpgradeLevel());
		$metal = 0; $arcane = 0;

		for ($cursor = $currentLevel; $cursor > 0; $cursor--) {
			$priorLevel = $cursor - 1;
			$raw = $this->withUpgradeLevel($raw, $priorLevel);
			foreach (['a4', 'a5', 'a6'] as $field) {
				$raw[$field] = self::clientRound(max(0, (int) ($raw[$field] ?? 0)) * 1.04);
			}
			if (($paidMask & (1 << $priorLevel)) === 0) continue;
			[$stepMetal, $stepArcane] = $this->getUpgradePrice($raw, $priorLevel);
			$metal += $stepMetal;
			$arcane += $stepArcane;
		}
		return [max(0, $metal), max(0, $arcane)];
	}
	
	private function random($d)
	{
		$ret = 0;
		
		// Do random things
		$ret += $this->item->raw["type"] * 37;
		$ret += $this->item->raw["item_id"] * 83;
		$ret += $this->item->raw["dmg_min"] * 1731;
		$ret += $this->item->raw["dmg_max"] * 162;
		
		// divison rest
		$ret %= $d + 1;
		
		return $ret;
	}

	private function quality(?array $raw = null)
	{
		$raw = $raw ?? $this->item->raw;
		if($raw["a4"] > 0 && $raw["a5"] > 0 && $raw["a6"] > 0)
		{
            return 3;
		}
		if($raw["a1"] != 6)
		{
			if(!($raw["a4"] > 0 && $raw["a5"] > 0))
			{
				return 1;
			}
			return 2;
		}
		return 3;
	}
	
	// Actions returning [dismantle, removestone, addsocket, upgradeitem]
	
	public function getData(?int $paidUpgradeMask = null)
	{
		// _loc3_ = q;
		// _loc4_ = num;
		// _loc5_, _loc6_ = rnd1, rnd2;
		
		// Declare variables
		$ret = [];
		$ret["dismantle"] = [0, 0];
		$ret["removestone"] = [0, 0];
		$ret["addsocket"] = [0, 0];
		$ret["upgradeitem"] = [0, 0];
		
		$item = $this->item->raw;
		
		// Start the things ayy
		//if($item["type"] < 1 || $item["type"] > 7)
			//return $ret;
		
		$q = $this->quality();
		$num = $item["a4"];
		
		if($item["a1"] == 6)
			$num *= 1.2;
		
		if($item["type"] == 1 && $this->item->forClass != 1)
			$num /= 2;
		
		if(($this->item->id % 1000) == 52 && $item["a1"] == 5 && $item["a2"] == 0)
			$num /= 5;
		else if($q == 1 && $num > 66)
			$num *= 0.75;
		
		$num = floor(pow($num, 1.2));
		
		// Declare rands
		$rnd1 = 0;
		$rnd2 = 0;
		
		// <dismantle>
		if($q == 1)
		{
			$rnd1 = 75 + $this->random(25);
			$rnd2 = $this->random(1);
		}
		else if($q == 2)
		{
			$rnd1 = 50 + $this->random(30);
			$rnd2 = 5 + $this->random(5);
		}
		else if($q == 3)
		{
			$rnd1 = 25 + $this->random(25);
			$rnd2 = 50 + $this->random(50);
		}
		
		if($item["type"] == 1 && $this->item->forClass != 1)
		{
			$rnd1 *= 2;
			$rnd2 *= 2;
		}
		
		$ret["dismantle"][0] = floor($num * $rnd1 / 100);
		$ret["dismantle"][1] = floor($num * $rnd2 / 100);
		// </dismantle>
		
		if($item["type"] != 2)
		{
			// <removestone>
			$rnd1 = 25;
			$rnd2 = 0;
			
			if($q == 1)
				$rnd2 = 1;
			else if($q == 2)
				$rnd2 = 5;
			else if($q == 3)
				$rnd2 = 50;
			
			$ret["removestone"][0] = Misc::biggest(floor($num * $rnd1 / 100) * 10, 10);
			//$ret["removestone"][1] = Misc::biggest(floor($num * $rnd2 / 100) * 10, 10);
			$ret["removestone"][1] = Misc::biggest(floor($num * $rnd2 / 100) * 5, 5);
			// </removestone>
			
			// <addsocket>
			$rnd1 = 500;
			$rnd2 = 0;
			
			if($q == 1)
				$rnd2 = 25;
			else if($q == 2)
				$rnd2 = 50;
			else if($q == 3)
				$rnd2 = 100;
			
			$ret["addsocket"][0] = $num * $rnd1 / 100;
			$ret["addsocket"][1] = Misc::biggest(floor($num * $rnd2 / 100) * 10, 10);
			// </addsocket>
		}
		
		// Current WebGL pricing, including levels 10..19.
		$ret["upgradeitem"] = $this->getUpgradePrice($item);
		$currentLevel = min(self::getUpgradeLevelFromRaw($item), self::getMaxUpgradeLevel());
		if ($paidUpgradeMask === null) {
			$paidUpgradeMask = $currentLevel <= 0 ? 0 : ((1 << $currentLevel) - 1);
		}
		if ($paidUpgradeMask !== 0) {
			[$refundMetal, $refundArcane] = $this->getPaidUpgradeRefund($paidUpgradeMask);
			$ret["dismantle"][0] += $refundMetal;
			$ret["dismantle"][1] += $refundArcane;
		}
		// </upgradeitem>
		
		return $ret;
	}
}
