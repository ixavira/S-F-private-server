<?php
class Item{
	public $raw;
	public $forClass;
	public $slot;
	//public $color;
	public $type;
	public $id;
	public $dmg_min;
	public $dmg_max;
	public $stats;
	public $cost;
	public $costMush;
	public $isEpic;
	public $gemSlot;
	public $gem = array(
		"type" => 0,
		"val" => 0);
	public $enchanted;
	public $enchant = array(
		"type" => 0,
		"power" => 0);
	public $upgrades;
	public $charClass;

// ---- Runes ----
// Client expects rune in a3 (ID 30..42) and rune value (percent) in a6.
// IMPORTANT: many clients only draw the rune overlay icon if the rune is in a3/a6.
private static function isRuneAttr($attr){
	$attr = (int)$attr;
	return ($attr >= 30 && $attr <= 42);
}
/**
 * Rün türü başına ÜST SINIR (%). Tek kaynak — hem üretim hem onarım burayı okur.
 *
 * ★ 2026-08-09: oyuncu karakter ekranında **+1.326% Fire damage** bildirdi.
 *   Eski kodda TEK bir sınır vardı (her rün için 60) ve `genItem` rünü
 *   `mt_rand(30, 42)` ile seçip **her eşya türüne** takabiliyordu — yani ateş
 *   hasarı rünü zırha, kemere, yüzüğe de düşüyordu. İstemci bunları TOPLADIĞI
 *   için toplam patlıyordu.
 *
 * Orijinal S&F kuralları (kullanıcı tarafından verildi):
 *   · Element hasarı (ateş/buz/şimşek) — YALNIZ SİLAHTA, tür başına en çok %60
 *   · Element direnci                  — her biri en çok %75
 *   · Can (HP) bonusu                  — en çok %15
 *   · Genel (toplam) direnç            — eşya başına en çok %25
 *     (tüm eşyalar birleşince %75 tavanı istemci tarafında toplanır)
 *
 * @param int $runeId 30..42  (bkz. dil dosyası `attribute_line_rune_*`)
 */
public static function getRuneValueCap($runeId){
	switch((int)$runeId){
		case 31:
		case 32: return 50; // Gold and epic chance
		case 33: return 5;  // Item quality
		case 34: return 10; // Experience
		case 35: return 15; // Hit points
		case 36:            // Fire resistance
		case 37:            // Cold resistance
		case 38: return 75; // Lightning resistance
		case 39: return 25; // Total resistance — EŞYA BAŞINA
		case 40:            // Fire damage
		case 41:            // Cold damage
		case 42: return 60; // Lightning damage
		default: return 60; // Legacy items
	}
}
/**
 * Rune Bonuses, sheet 2073837797. Keys are powers of ten in the rune wallet.
 * Keep the last confirmed bonus for unknown cells. Only affects new rolls.
 */
public static function shopRuneValue(int $runeId, string $runes): int {
	$power = strlen(ltrim($runes, '0')) - 1;
	if ($power < 3) return 0;
	if ($runeId === 31 || $runeId === 32) return min(50, intdiv($power + 1, 2));
	$tiers = match ($runeId) {
		40, 41, 42 => [
			3=>2, 4=>3, 6=>4, 8=>5, 9=>6, 11=>7, 12=>8, 14=>9, 16=>10, 17=>11,
			19=>12, 21=>13, 22=>14, 24=>15, 25=>16, 27=>17, 29=>18, 31=>19, 32=>20, 34=>21,
			35=>22, 37=>23, 39=>24, 40=>25, 42=>26, 44=>27, 45=>28, 47=>29, 49=>30, 51=>31,
			53=>32, 54=>33, 56=>34, 57=>35, 59=>36, 61=>37, 63=>38, 65=>39, 66=>40, 69=>41,
			70=>42, 71=>43, 73=>44, 74=>45, 76=>46, 77=>47, 78=>48, 79=>49, 80=>50, 82=>51,
			84=>52, 87=>53, 95=>56, 100=>60,
		],
		36, 37, 38 => [
			3=>3, 4=>4, 6=>5, 8=>6, 9=>7, 10=>8, 12=>9, 13=>10, 14=>11, 15=>12,
			17=>13, 18=>14, 20=>15, 21=>16, 22=>17, 23=>18, 25=>19, 26=>20, 27=>21, 28=>22,
			30=>23, 31=>24, 32=>25, 33=>26, 35=>27, 36=>28, 38=>29, 40=>30, 41=>31, 42=>32,
			43=>33, 44=>34, 46=>35, 47=>36, 49=>37, 50=>38, 51=>39, 53=>40, 54=>41, 56=>42,
			57=>43, 58=>44, 59=>45, 61=>46, 62=>47, 64=>48, 65=>49, 67=>50, 68=>51, 69=>52,
			70=>53, 71=>54, 75=>56, 79=>59, 80=>60, 81=>61, 82=>62, 84=>63, 85=>64, 87=>65,
			91=>68, 98=>74, 100=>75,
		],
		39 => [
			3=>2, 8=>3, 13=>4, 18=>5, 23=>6, 27=>7, 31=>8, 34=>9, 38=>10, 42=>11,
			46=>12, 50=>13, 54=>14, 58=>15, 62=>16, 66=>17, 70=>18, 74=>19, 78=>20, 82=>21,
			86=>22, 90=>23, 94=>24, 99=>25,
		],
		35 => [
			3=>1, 6=>2, 17=>3, 23=>4, 30=>5, 36=>6, 43=>7, 50=>8, 56=>9, 63=>10,
			70=>11, 77=>12, 84=>13, 91=>14, 98=>15,
		],
		34 => [
			3=>1, 10=>2, 25=>3, 33=>4, 45=>5, 55=>6, 65=>7, 75=>8, 85=>9, 95=>10,
		],
		33 => [
			3=>1, 19=>2, 50=>3, 70=>4, 92=>5,
		],
		default => [],
	};
	$value = 0;
	foreach ($tiers as $threshold => $bonus) {
		if ($power < $threshold) break;
		$value = $bonus;
	}
	return $value;
}

/** Element hasarı rünleri (40..42) YALNIZ silaha (tür 1) takılabilir. */
public static function runeAllowedOnItemType($runeId, $itemType){
	$runeId = (int)$runeId;
	if($runeId >= 40 && $runeId <= 42){
		/* ⚠️ `% 65536` ZORUNLU. `type` kolonu PAKETLI: gerçek tür alt 16 bitte,
		   üst bitlerde gem tipi (×65536) ve enchant (×16777216) duruyor
		   (bkz. Item::__construct → `$this->type = $data['type'] % 65536`).
		   Ham değerle karşılaştırmak, GEM TAKILI ya da ENCHANT'LI bir silahı
		   "silah değil" sayardı (örn. 65537 !== 1) ve rünü sessizce reddederdi. */
		return (((int)$itemType) % 65536 === 1);
	}
	return true;
}
/**
 * İKİ EŞYA ARASINDA RÜN TAKASI — istemci act'i `playersmithswaprunes`.
 *
 * ⛔ Bu act sunucuda HİÇ KARŞILANMIYORDU (2026-08-16 ölçümü: istek kaydına 2 kez
 *    düşmüş, `req.php`'de `case` yok). İstemci gönderiyor, sunucu görmezden
 *    geliyordu ⇒ kullanıcı: *"mantar harcamıyor, rune değiştirmiyor, hiçbir işe
 *    yaramıyor."*
 *
 * Mantık item.php'de çünkü rün bilgisi burada: rün `a3` (30..42), değeri `a6`.
 * Tür kontrolü ÇİFT TARAFLI — element hasarı rünleri (40..42) yalnız silaha
 * takılabilir, dolayısıyla her rün GİDECEĞİ eşyaya göre denetlenir.
 *
 * ⚠️ `a3` rün OLMAYAN bir nitelik taşıyorsa DOKUNULMAZ: takas o niteliği yok
 *    ederdi. (`setRuneA3A6()` böyle bir durumda niteliği a1/a2'ye kaydırıyor ama
 *    orada boş yuva garanti değil; sessizce eşya bozmaktansa reddediyoruz.)
 * ⚠️ Değer tavanı (`getRuneValueCap`) rün TÜRÜNE bağlı, eşyaya değil — rün yer
 *    değiştirince tavan değişmez, yeniden kırpmaya gerek yok.
 *
 * Diziler REFERANSLA değişir; DB'ye yazmak çağıranın işi.
 *
 * @return true|string true = takas yapıldı · string = hata anahtarı
 */
public static function swapRunes(array &$a, array &$b)
{
	$ra = (int) ($a['a3'] ?? 0); $va = (int) ($a['a6'] ?? 0);
	$rb = (int) ($b['a3'] ?? 0); $vb = (int) ($b['a6'] ?? 0);

	$aRune = self::isRuneAttr($ra);
	$bRune = self::isRuneAttr($rb);

	/* a3'te rün olmayan gerçek bir nitelik varsa takas onu silerdi. */
	if ($ra !== 0 && !$aRune) { return 'attribute in rune slot'; }
	if ($rb !== 0 && !$bRune) { return 'attribute in rune slot'; }
	/* İkisinde de rün yoksa takas edilecek şey yok — mantar da alınmamalı. */
	if (!$aRune && !$bRune) { return 'no rune'; }

	/* Her rün, GİDECEĞİ eşyanın türüne uygun mu? */
	if ($aRune && !self::runeAllowedOnItemType($ra, (int) ($b['type'] ?? 0))) {
		return 'rune not allowed on target';
	}
	if ($bRune && !self::runeAllowedOnItemType($rb, (int) ($a['type'] ?? 0))) {
		return 'rune not allowed on target';
	}

	$a['a3'] = $rb; $a['a6'] = $vb;
	$b['a3'] = $ra; $b['a6'] = $va;
	return true;
}

private static function randFloat($min, $max){
	// PHP rand() is int-only; emulate float range using mt_rand.
	$a = (int)round(((float)$min) * 100);
	$b = (int)round(((float)$max) * 100);
	return mt_rand($a, $b) / 100;
}
private static function setRuneA3A6(&$item, $runeId, $percent){
	$runeId = (int)$runeId;
	$percent = (int)$percent;
	if($runeId < 30) $runeId = 30;
	if($runeId > 42) $runeId = 42;
	if($percent < 1) $percent = 1;
	/* Tür başına tavan — sabit 60 DEĞİL. Bkz. getRuneValueCap().
	   (2026-08-09'da bir ara geri alınmıştı: tüm eşyaların bozulduğu bildirilince
	   şüpheliydi. Gerçek sebep bambaşka çıktı — çanta yuvası 5'i aşınca paket
	   içinde görev ödülü bloğunun üstüne yazıyordu, bkz. Account::BACKPACK_SLOTS.
	   Bu kod suçsuzdu, geri kondu.) */
	$__cap = self::getRuneValueCap($runeId);
	if($percent > $__cap) $percent = $__cap;
	/* Element hasarı rünü silah dışı bir eşyaya takılmaya çalışılıyorsa hiç yazma. */
	if(!self::runeAllowedOnItemType($runeId, (int)($item['type'] ?? 0))) return false;

	// If a3 already contains a non-rune attribute, try to move it to a free slot (a1 or a2)
	$a3 = (int)$item['a3'];
	if($a3 !== 0 && !self::isRuneAttr($a3)){
		// Try move to a1
		if((int)$item['a1'] === 0){
			$item['a1'] = $item['a3'];
			$item['a4'] = $item['a6']; // a3's value sits in a6 in this codebase
			$item['a3'] = 0;
			$item['a6'] = 0;
		} elseif((int)$item['a2'] === 0){
			$item['a2'] = $item['a3'];
			$item['a5'] = $item['a6'];
			$item['a3'] = 0;
			$item['a6'] = 0;
		} else {
			// No room to relocate => don't set rune to avoid breaking item stats
			return false;
		}
	}

	// Finally, write rune to a3/a6
	$item['a3'] = $runeId;
	$item['a6'] = $percent;
	return true;
}

	function __construct($data, $charClass = 0){
		$this->raw = $data;
		$this->charClass = $charClass;
		//bad planning on the fly... 
		//fortress backpack 100 offset
		//equip offset 10
		//shop offset 20 and 30
		//copycat equip offset 50, 60, 70
		if($data['slot'] >= 100)
			$this->slot = $data['slot'] - 100;
		else if($data['slot']>= 20 && $data['slot'] <=31)
			$this->slot = $data['slot'] % 20;
		else 
			$this->slot = $data['slot'] % 10;
		// if type > 65536 -> has slot
		if ($data['type'] % 16777216 > 65535) {
			$this->gemSlot = true;
			$this->gem['type'] = floor($data['type'] % 16777216 / 65536);
			$this->gem['val'] = floor($data['value_mush'] / 65536);
		}
		//if id/65536>1 -> enchanted
		if($data['type'] > 16777216){
			$this->enchanted = true;
			$this->enchant['type'] = floor($data['type'] / 16777216);
			$this->enchant['power'] = floor($data['item_id'] / 65536);
		}
		$this->type = $data['type'] % 65536;
		$this->id = $data['item_id'] % 65536;
		$this->dmg_min = $data['dmg_min'];
		$this->dmg_max = $data['dmg_max'];
		//stats
		$this->setStats();
		$this->cost = $data['value_silver'];
		$this->costMush = $data['value_mush'] % 65536;
		// Get upgrades then remove it from mush cost - Greg's fix
		$this->upgrades = floor($this->costMush / 256);
		$this->costMush %= 256;
		// if not accessory, set forclass
		if ($this->type <= 7){
			$this->forClass = floor($this->id / 1000) + 1;
			$this->id = $this->id % 1000;
		}else{
			$this->forClass = 0;
		}
		if ($this->id >= 50) {
			$this->isEpic = true;
		}
		//if you want to this, just make a getter
		//#if(!isEpic && $this->type < 10)
		//	$this->color = (dmg_min + dmg_max + attr_t1 + attr_t2 + attr_t3 + attr_v1 + attr_v2 + attr_v3) % 5;
	}
	public function getColor(){
		return ($this->raw['dmg_min'] + $this->raw['dmg_max'] + $this->raw['a1'] + $this->raw['a2'] + $this->raw['a3'] + $this->raw['a4'] + $this->raw['a5'] + $this->raw['a6']) % 5;
	}
	//set stats in a function for setting gem, incase there was already a gem, delete the stats it gave (for response)
	private function setStats(){
		$this->stats = 
		["str" => "0",
		"dex" => "0",
		"int" => "0",
		"wit" => "0",
		"luck" => "0"];
		//regular stats
		for($i = 1; $i <= 3; $i++){
			$attrIndex = $this->raw['a'.$i];
			if($attrIndex == 6){
				$this->stats["str"] = $this->raw['a4'];
				$this->stats["dex"] = $this->raw['a4'];
				$this->stats["int"] = $this->raw['a4'];
				$this->stats["wit"] = $this->raw['a4'];
				$this->stats["luck"] = $this->raw['a4'];
			}else if($attrIndex > 0){
				if(!self::isRuneAttr((int)$attrIndex)){
					$this->stats[Entity::getStatName($attrIndex)] = $this->raw['a'.(3+$i)];
				}
			}
		}
		//gem stats
	if($this->gemSlot && $this->gem['val'] > 0){
		$gemId = $this->gem['type'];
		// Special logic for "Brachialer Bombast-Beryll" (ID 36) - Synced with client tooltip & character class
		if ($gemId == 16 || $gemId == 26 || $gemId == 36) {
			// Synchronized with mega: Main Stat + Glück (Luck) -> Changed to Stamina for balance
			// $this->stats["luck"] += $this->gem['val'];
			
			// Main Stat based on class
			$mainStat = Entity::getMainStatNameForClass($this->charClass);
			$this->stats[$mainStat] += $this->gem['val'];
			// Secondary Stat: Stamina (Wit) instead of Luck
			$this->stats["wit"] += $this->gem['val'];
		} else if($gemId > 1 && ($gemId+1) % 10 == 6){
			$this->stats["str"] += $this->gem['val'];
			$this->stats["dex"] += $this->gem['val'];
			$this->stats["int"] += $this->gem['val'];
			$this->stats["wit"] += $this->gem['val'];
			$this->stats["luck"] += $this->gem['val'];
		}else{
			$this->stats[Entity::getStatName( ($gemId+1) % 10 )] += $this->gem['val'];
		}
	}
}
	public function getSave(){
		//return explode("/", "2097159/1010/856/0/3/2/5/672/0/0/31002671/19922944");
		return [$this->raw['type'], 
			$this->raw['item_id'],
			$this->raw['dmg_min'],
			$this->raw['dmg_max'], 
			$this->raw['a1'], 
			$this->raw['a2'], 
			$this->raw['a3'], 
			$this->raw['a4'], 
			$this->raw['a5'], 
			$this->raw['a6'], 
			$this->raw['value_silver'], 
			$this->raw['value_mush']];
	}
	public function enchant(){
		//update $this->raw only - for getSave()
		$this->enchant['type'] = ($this->type * 10 + 1);
		$this->enchant['power'] = 10;
		// TODO: better enchants
		$this->raw['type'] = $this->type + ($this->gem['type'] * 65536) + ($this->enchant['type'] * 16777216);
		//enchant power 
		$this->raw['item_id'] += $this->enchant['power'] * 65536;
		$GLOBALS['db']->exec('UPDATE items SET type = '.$this->raw['type'].', item_id = '.$this->raw['item_id'].' WHERE ID = '.$this->raw['ID']);
	}
	public function setGem($gem){
		//here: modify this item with gem
		//remove gem from db, update this item db
		$this->gem['type'] = $gem->id;
		$this->gem['val'] = floor($gem->raw['value_mush'] / 65536);
		//raw = type + (gem*65536) + (ench*16777216)
		$this->raw['type'] = $this->type + ($this->gem['type'] * 65536) + ($this->enchant['type'] * 16777216);
		$this->raw['value_mush'] = ($this->gem['val'] * 65536) + ($this->upgrades * 256); // Greg's fix for BS
		//set stats, used for displaying after setting gem?
		$this->setStats();
		//update item
		$GLOBALS['db']->exec("UPDATE items SET type = ".$this->raw['type'].", value_mush = ".$this->raw['value_mush']." WHERE ID = ".$this->raw['ID']);
		//delete gem
		$GLOBALS['db']->exec("DELETE FROM items WHERE ID = ".$gem->raw['ID']);
	}
	public function move($target, $slot, $rawTargetSlot){
		$slot--;
		if($target == 1 || $target > 100)
			$this->slot = Item::getEquipSlot($this->type);
		else
			$this->slot = $slot;
		$GLOBALS['db']->exec("UPDATE items SET slot = $rawTargetSlot WHERE ID = ".$this->raw['ID']);
	}
	public function buy($target, $slot, $rawTargetSlot){
		$slot--;
		if($target == 1)
			$this->slot = Item::getEquipSlot($this->type);
		else
			$this->slot = $slot;
		// $this->raw['slot'] = $rawTargetSlot;
		// var_dump($slot);
		//decrease value
		$this->cost = floor($this->cost / 3);
		$this->raw['value_silver'] = $this->cost;
		$this->raw['value_mush'] = 0;
		//NOTICE: IF YOU SET GEMS IN SHOPS, THEIR STAT VALUES WILL NULLIFY BECOUSE OF MUSH VALUE HERE
		$GLOBALS['db']->exec("UPDATE items SET slot = $rawTargetSlot, value_mush = 0, value_silver = $this->cost WHERE ID = ".$this->raw['ID']);
	}
	//flush down the toilet
	public function flush($lvl){
		$qry = ['value_silver = 0'];
		$this->raw['value_silver'] = 0;
		$oldClass = $this->forClass;
		$newClass = rand(1, 3);
		//switch class
		if($this->type <= 7 && $this->type != 2){
			$this->raw['item_id'] -= ($this->forClass -1) * 1000;
			$this->forClass = $newClass;
			$this->raw['item_id'] += ($this->forClass - 1) * 1000;
			//armor
			// Armor system by Greg
			$this->raw['dmg_min'] = 1;
			if ($newClass == 1){ // Warrior
				if ($this->type == 3){
					$this->raw['dmg_min'] = $lvl * 15 * self::randFloat(1.5, 1.7) + rand(1, 6);
				}
				if ($this->type == 4){
					$this->raw['dmg_min'] = $lvl * 7 * self::randFloat(1.5, 1.7) + rand(1, 6);
				}
				if ($this->type == 5){
					$this->raw['dmg_min'] = $lvl * 12 * self::randFloat(1.5, 1.7) + rand(1, 6);
				}
				if ($this->type == 6){
						$this->raw['dmg_min'] = $lvl * 13 * self::randFloat(1.5, 1.7) + rand(1, 6);
				}
				if ($this->type == 7){
					$this->raw['dmg_min'] = $lvl * 12 * self::randFloat(1.5, 1.7) + rand(1, 6);
				}
			}
			if ($newClass == 2){ // Mage
				if ($this->type == 3){
					$this->raw['dmg_min'] = $lvl * 3 * self::randFloat(1.5, 1.7)+ rand(1, 6);
				}
				if ($this->type == 4){
					$this->raw['dmg_min'] = round($lvl * 2 * self::randFloat(1.5, 1.7) + rand(1, 6));
				}
				if ($this->type == 5){
					$this->raw['dmg_min'] = $lvl * 3 * self::randFloat(1.5, 1.7) + rand(1, 6);
				}
				if ($this->type == 6){
					$this->raw['dmg_min'] = $lvl * 2 * self::randFloat(1.5, 1.7) + rand(1, 6);
				}
				if ($this->type == 7){
					$this->raw['dmg_min'] = $lvl * 2 * self::randFloat(1.5, 1.7) + rand(1, 6);
				}
			}
			if ($newClass == 3){ // Hunter
				if ($this->type == 3){
					$this->raw['dmg_min'] = $lvl * 6 * self::randFloat(1.5, 1.7) + rand(1, 6);
				}
				if ($this->type == 4){
					$this->raw['dmg_min'] = round($lvl * 5 * self::randFloat(1.5, 1.7) + rand(1, 6));
				}
				if ($this->type == 5){
					$this->raw['dmg_min'] = $lvl * 3 * self::randFloat(1.5, 1.7) + rand(1, 6);
				}
				if ($this->type == 6){
					$this->raw['dmg_min'] = $lvl * 4 * self::randFloat(1.5, 1.7) + rand(1, 6);
				}
				if ($this->type == 7){
					$this->raw['dmg_min'] = $lvl * 5 * self::randFloat(1.5, 1.7) + rand(1, 6);
				}
			}
			if($newClass == 4) { // Assassin
				if ($this->type == 3){
					$this->raw['dmg_min'] = $lvl * 6 * self::randFloat(1.5, 1.7) + rand(1, 6);
				}
				if ($this->type == 4){
					$this->raw['dmg_min'] = round($lvl * 5 * self::randFloat(1.5, 1.7) + rand(1, 6));
				}
				if ($this->type == 5){
					$this->raw['dmg_min'] = $lvl * 3 * self::randFloat(1.5, 1.7) + rand(1, 6);
				}
				if ($this->type == 6){
					$this->raw['dmg_min'] = $lvl * 4 * self::randFloat(1.5, 1.7) + rand(1, 6);
				}
				if ($this->type == 7){
					$this->raw['dmg_min'] = $lvl * 5 * self::randFloat(1.5, 1.7) + rand(1, 6);
				}
			}
		}
		$qry[] = 'dmg_min = '.$this->raw['dmg_min'];
		$this->raw['item_id'] -= $this->id;
		if($this->isEpic){
			$this->id = rand(50, 58);
			if($this->raw['a1'] <  6){
				if($this->type < 8)
					$this->raw['a1'] = [1, 3, 2][$this->forClass - 1];
				else
					$this->raw['a1'] = rand(1, 3);
				$qry[] = 'a1 = '.$this->raw['a1'];
			}
		}else{
			$this->id = rand(1, 10);
			//TODO: check if double stat
			$this->raw['a1'] = rand(1, 5);
			$qry[] = 'a1 = '.$this->raw['a1'];
		}
		$this->raw['item_id'] += $this->id;
		$qry[] = 'item_id = '.$this->raw['item_id'];
		//adjust weapon dmg range
		//weapon multiplier
		if($this->type == 1){
			$weaponMultipliers = $GLOBALS["weaponMultipliers"];
			$wmOld = $weaponMultipliers[$oldClass - 1];
			$wmNew = $weaponMultipliers[$this->forClass - 1];
			$this->raw['dmg_min'] = round($this->raw['dmg_min'] / $wmOld * $wmNew);
			$this->raw['dmg_max'] = round($this->raw['dmg_max'] / $wmOld * $wmNew);
			$qry[] = 'dmg_min = '.$this->raw['dmg_min'];
			$qry[] = 'dmg_max = '.$this->raw['dmg_max'];
		}
		$GLOBALS['db']->exec('UPDATE items SET '.join(',', $qry).' WHERE ID = '.$this->raw['ID']);
	}
	// upgrades item by Greg
	public function upgradeItem()
	{
		$qryArr = [];
		if ($this->type <= 7)
		{
			// Damage or armor upgrade
			if ($this->type == 1)
			{
				$this->raw["dmg_max"] = floor($this->raw["dmg_max"] * 1.05);
				$qryArr[] = "dmg_max = " . $this->raw["dmg_max"];
			}
			else if ($this->type > 1)
			{
				$this->raw["dmg_min"] = floor($this->raw["dmg_min"] * 1.05);
				$qryArr[] = "dmg_min = " . $this->raw["dmg_min"];
			}
		}
		for($i = 1; $i <= 3; $i++)
		{
			if ($this->raw["a$i"] != 0)
			{
				$this->raw["a" . ($i + 3)] = floor($this->raw["a" . ($i + 3)] * 1.03);
				$qryArr[] = "a" . ($i + 3) . " = " . $this->raw["a" . ($i + 3)];
			}
		}
		return implode(", ", $qryArr);
	}
	//returns raw/source slot, for moving items
	public static function getItemSlot($target, $slot, $type = 0){
		$slot--;
		switch($target){
			case 1:
				//equip, return slot for item, new func
				//if slot -1, equiping, target from type
				if($type == 0 || $type >= 14 )
					$slot += 10;
				else
					$slot = 10 + Item::getEquipSlot($type);
				//var_dump($slot);
				//exit();
				break;
			case 2:
				//do nothing, same as given -1
				break;
			case 3:
				$slot += 20;
				break;
			case 4:
				$slot += 26;
				break;
			case 5:
				$slot += 100;
				break;
			/* ⚠️ `$eq === null` KONTROLU SART: giyilemez turlerde (11 iksir, 12, 13 …)
			   `getEquipSlot()` null doner ve `50 + null`/`80 + null` = KASK YUVASI
			   olurdu. Null ise hesaplanan yuvaya DOKUNULMAZ; boyle bir tasima zaten
			   `Account::assertCanEquipOnCompanion()` tarafindan reddediliyor,
			   burada yalnizca yanlis yuva URETILMEDIGINDEN emin oluyoruz. */
			case 101:
			case 102:
			case 103:
				$target-=101;
				$eq = Item::getEquipSlot($type);
				if($type == 0 || $type >= 14 || $eq === null)
					$slot += ($target*10) + 50;
				else
					$slot = ($target*10) + 50 + $eq;
				break;
			/* Current WebGL uses container 301 for Alter Ego. Keep 104 as a
			   compatibility alias for older clients/tools. Both map to 80..89. */
			case 301:
			case 104:
				$eq = Item::getEquipSlot($type);
				if($type == 0 || $type >= 14 || $eq === null)
					$slot += 80;
				else
					$slot = 80 + $eq;
				break;
		}
		return $slot;
	}
	public static function getEquipSlot($type){
		$type = $type;
		switch($type){
			// weapon
	        case 1:
	            return 8;
	        // shield
	        case 2:
	            return 9;
	        // chest
	        case 3:
	            return 1;
	        // boots
	        case 4:
	            return 3;
	        // gloves
	        case 5:
	            return 2;
	        // helmet
	        case 6:
	            return 0;
	        // belt
	        case 7:
	            return 5;        
	        // necklace
	        case 8:            
	            return 4;        
	        // ring
	        case 9:            
	            return 6;        
	        // relic
	        case 10:
	            return 7;
        }
        /* ⚠️ 2026-08-09 — BURADA `default` YOKTU ve fonksiyon NULL donuyordu.
           Tur 11+ (iksir 12, anahtar 11, mucevher 15, alter-ego 20 …) giyilemez
           esyalardir; ama `getItemSlot()` sonucu dogrudan topluyor:
			       case 301/104: $slot = 80 + Item::getEquipSlot($type);
           PHP'de `80 + null === 80` ⇒ esya sessizce **KASK YUVASINA** yaziliyordu.
           Oyuncunun bildirdigi "iksirler bile kask yerine takiliyor" tam olarak buydu
           (mankende 80, refakatcide 50/60/70 = yine kask yuvasi).
           Artik acikca `null` donuyor ve `getItemSlot()` bunu kontrol ediyor. */
        return null;
    }

	private static function getLegendaryShopPics($type){
		return [
			1 => [100, 101, 102, 103],
			2 => [100, 101, 102, 103],
			3 => [100, 101, 102, 103, 104, 105, 106],
			4 => [100, 101, 102, 103, 106, 107],
			5 => [100, 101, 102, 103, 104, 106],
			6 => [100, 101, 102, 103, 104, 105],
			7 => [100, 101, 102, 103, 105],
			8 => [100, 101, 102, 103, 104, 105, 106],
			9 => [100, 101, 102, 103, 104, 105, 106, 107],
			10 => [100, 101, 102, 103, 104, 105, 106, 107],
		][$type] ?? [];
	}

	/**
	 * Legendary pictures that may be rolled at random. Pictures used by a
	 * legendary SET (sf/item_sets.php) are left out for the set's class, so set
	 * pieces only come from their own sources.
	 */
	private static function getDroppableLegendaryPics($type, $itmClass){
		$pics = self::getLegendaryShopPics($type);
		if (!function_exists('sf_set_is_reserved_pic')) require_once __DIR__ . '/item_sets.php';
		$out = [];
		foreach ($pics as $p) {
			if (!sf_set_is_reserved_pic((int)$type, (int)$p, (int)$itmClass)) $out[] = $p;
		}
		return $out;
	}

	public static function isLegendaryShopItemRaw($item){
		if(!is_array($item) || !isset($item['type']) || !isset($item['item_id']))
			return false;
		$type = ((int)$item['type']) & 65535;
		if($type < 1 || $type > 10)
			return false;
		/* Enchant power is packed above the low 16-bit wire item ID. Mask it
		   before reading the picture number or an enchanted Legendary can be
		   misclassified as a Normal/Epic by maintenance and collection code. */
		$wireId = ((int)$item['item_id']) % 65536;
		if($wireId < 0) $wireId += 65536;
		$pic = $wireId % 1000;
		return in_array($pic, self::getLegendaryShopPics($type), true);
	}

	/**
	 * Guaranteed Legendary reward factory used by the Legendary Dungeon.
	 *
	 * This deliberately has its own generation context. Temporarily changing the
	 * shop/quest chance globals would make the result depend on unrelated server
	 * settings and could leak that chance into another reward generated in the
	 * same request.
	 */
	public static function genLegendaryItem($type, $lvl, $class){
		$type = max(1, min(10, (int)$type));
		return self::genItem($type, max(1, (int)$lvl), max(1, (int)$class), 100, 0, 'legendary_dungeon', true);
	}

	/**
	 * Roll one visible attribute value while preserving an explicit rarity order.
	 *
	 * Normal equipment uses the legacy ~2.33x curve below. Epic therefore starts
	 * at 2.50x so even its lowest roll stays above the highest same-level Normal
	 * roll. Legendary is then exactly at least 15% above that Epic roll, matching
	 * the Legendary Dungeon design. This changes attributes only; weapon damage,
	 * armor, runes, gems and blacksmith upgrades keep their existing systems.
	 */
	private static function rollRarityStatValue($lvl, $legendary = false){
		$lvl = max(1, (int)$lvl);
		$value = 2 + (int)round($lvl * 2.5);
		$variance = max(1, (int)round(3 + $lvl * 0.05));
		$half = (int)floor($variance / 2);
		$value += mt_rand(-$half, $half);
		if($legendary) $value = (int)ceil($value * 1.15);
		return max(1, $value);
	}

	private static function applyLegendaryShopStats(&$item, $lvl, $class){
		switch(Entity::getMainStatNameForClass($class)){
			case 'dex':
				$mainStat = 2;
				break;
			case 'int':
				$mainStat = 3;
				break;
			default:
				$mainStat = 1;
				break;
		}
		$statVal = self::rollRarityStatValue($lvl, true);
		$item['a1'] = $mainStat;
		$item['a2'] = 4;
		$item['a3'] = 5;
		$item['a4'] = $statVal;
		$item['a5'] = $statVal;
		$item['a6'] = $statVal;
	}
    //NEW GEN ITEM FUNCTION
    public static function genItem($type, $lvl, $class, $epicCa = 0, $mineLvl = 0, $place = 'shop', $allowLegendary = true){
		if($type >= 1000000){
			$type -= 1000000;
			$place = "other";
		}
    	$epicChance = $GLOBALS['epicbonus'];
		$gE = Misc::getEvent();
		if ($gE[4] == 1 || ($place === 'shop' && function_exists('sf_event_on') && sf_event_on('epic_shop'))) {
			$epicChance = max($epicChance, $GLOBALS["event_epicbonus"]); // event ASLA temeli dusurmesin
		}
		if ($place == 'tower')
			$epicChance = 100;
		if ($place == 'dungeon')
			$epicChance = $epicCa;
    	//sometimes when passing random args 1 through 10 in type, it can end up being shield for a mage/rouge
    	//so just make sure here that it isnt a shield for a mage/rouge, just roll another type
    	while($type == 2 && $class != 1)
    	{	
			$type = rand(1, 7);
			if($class == 4) // Assassin, more chance to get weapon
				$type = 1;
		}
		$itmClass = $class;
		if ($class == 4) $itmClass = ($type == 1) ? 1 : 3;
		if ($class == 5) $itmClass = ($type == 1) ? 1 : 2;
 		if ($class == 6) $itmClass = 1;
 		if ($class == 7) $itmClass = ($type == 1) ? 3 : 1;
 		if ($class == 8) $itmClass = ($type == 1) ? 2 : 3;
 		if ($class == 9) $itmClass = ($type == 1) ? 2 : 3;
		$isLegendary = false;
		$legendaryPic = 0;
		if($allowLegendary && $place == 'legendary_dungeon' && $type <= 10){
			$legendaryPics = self::getDroppableLegendaryPics($type, $itmClass);
			if(!empty($legendaryPics)){
				$isLegendary = true;
				$legendaryPic = $legendaryPics[array_rand($legendaryPics)];
			}
		}
		elseif($allowLegendary && $place == 'shop' && $type <= 10){
			$arenaRunes = (string)($GLOBALS['rune_shop_arena_runes'] ?? '0');
			$unlockAt = isset($GLOBALS['legendary_shop_unlock_at']) ? (int)$GLOBALS['legendary_shop_unlock_at'] : 1000;
			
			if($arenaRunes >= $unlockAt){
			$legendaryChance = isset($GLOBALS['legendary_shop_item_chance']) ? (int)$GLOBALS['legendary_shop_item_chance'] : 0;
			if($legendaryChance > 100) $legendaryChance = 100;
			if($legendaryChance > 0){
				$legendaryPics = self::getDroppableLegendaryPics($type, $itmClass);
				if(!empty($legendaryPics) && rand(1, 100) <= $legendaryChance){
					$isLegendary = true;
					$legendaryPic = $legendaryPics[array_rand($legendaryPics)];
				}
			}
			}
		}
		// ★ LEGENDARY QUEST ödülü (Faz 9 · M1b) — AYRI görev türü, aşağıdaki normal
		//   görev yolundan (%2) BAĞIMSIZ ve kendi şansına sahip.
		//   Buraya yalnız `Account::genQuestItem(true)` üzerinden gelinir; hangi yuvanın
		//   legendary olduğunu `Account::getLegendaryQuestSlot()` belirler (tek kaynak).
		elseif($allowLegendary && $place == 'special_quest' && $type <= 10){
			$minLvl = isset($GLOBALS['legendary_quest_min_level']) ? (int)$GLOBALS['legendary_quest_min_level'] : 50;
			$chance = isset($GLOBALS['legendary_quest_item_chance']) ? (float)$GLOBALS['legendary_quest_item_chance'] : 0.0;
			if((int)$lvl >= $minLvl && $chance > 0){
				$legendaryPics = self::getDroppableLegendaryPics($type, $itmClass);
				// Ondalık şans için 10.000'lik taban (ör. %12.5 ayarlanabilsin).
				if(!empty($legendaryPics) && mt_rand(1, 10000) <= (int)round($chance * 100)){
					$isLegendary = true;
					$legendaryPic = $legendaryPics[array_rand($legendaryPics)];
				}
			}
		}
		// ★ TAVERN GÖREV ÖDÜLÜ — legendary eşya (kullanıcı kuralı 2026-07-20):
		//   "lvl 50'den itibaren tavernadaki görevde %2 şansla legendary item".
		//   ⚠️ Görev eşyası genItem'e `1000000 + $type` ile gelir → $place = 'other'.
		//      Dükkan yolu ($place == 'shop') arena rünü koşuluna bağlı; görev yolu DEĞİL.
		//   Şans ONDALIKLI olabilsin diye 10.000'lik tabanda atılır (%0.5 gibi ayarlar için).
		elseif($allowLegendary && $place == 'other' && $type <= 10){
			$minLvl = isset($GLOBALS['legendary_quest_min_level']) ? (int)$GLOBALS['legendary_quest_min_level'] : 50;
			/* ⚠️ VARSAYILAN 2.0 → 0.0 (2026-08-15). Ayar YOKSA "kapalı" olmalı, "%2" değil.
			   Eski hâlinde `settings.php`'deki `$legendary_quest_chance = 0` satırı bir gün
			   silinse/yeniden adlandırılsa tavern görevleri SESSİZCE %2 efsanevi vermeye
			   dönerdi — ve bunu kimse fark etmezdi. Diğer üç dalın varsayılanı zaten 0.
			   Kullanıcı kararı: efsanevi eşyanın tek kaynağı Legendary Dungeon. */
			$chance = isset($GLOBALS['legendary_quest_chance']) ? (float)$GLOBALS['legendary_quest_chance'] : 0.0;
			if((int)$lvl >= $minLvl && $chance > 0){
				$legendaryPics = self::getDroppableLegendaryPics($type, $itmClass);
				if(!empty($legendaryPics) && mt_rand(1, 10000) <= (int)round($chance * 100)){
					$isLegendary = true;
					$legendaryPic = $legendaryPics[array_rand($legendaryPics)];
				}
			}
		}
     	$item = [
 		"type" => (rand(0, 1) * 65536) + $type,
 		"item_id" => rand(1, 10),
 		"dmg_min" => 0,
		"dmg_max" => 0,
		"a1" => 0,
		"a2" => 0,
		"a3" => 0,
		"a4" => 0,
		"a5" => 0,
		"a6" => 0,
		//"value_silver" => rand(intval( $lvl * $lvl * 300 * 0.9 ), intval( $lvl * $lvl * 300 * 1.1 )), // v2 by Greg
		"value_silver" => 0,
		"value_mush" => 0
		];
		if($lvl < 25) {
			$item['type'] = $type; // No gem slot etc. without fortress
		}
		if($lvl < 50 && rand(1, 2) == 1) {
			$item['type'] = $type;
		}	
		// Money gen v3 by Greg
		$silv = &$item["value_silver"];
		$silvgen = Account::getEconomyGoldUnit($lvl, $GLOBALS["goldbonus"]) * 5;
		$randmulti = rand(10000, 11000) / 10000;
		$silv = intval(explode(".", $silvgen * $randmulti)[0]);
 		if($silv < 0)
 			$silv = abs($silv);
 		if($type <= 10){
 			$isEpic = rand(0, 99) < $epicChance && $lvl > 25;
			if($isLegendary){
				self::applyLegendaryShopStats($item, $lvl, $class);
				$item["value_mush"] = 25;
				$isEpic = true;
			}else if($isEpic){
 				//set stats here
 				//25% for allstat
 				if(rand(1, 4) > 2){
					$statVal = self::rollRarityStatValue($lvl, false);
					$item['a1'] = [1, 3, 2, 2, 1, 1, 2, 3, 3][$class - 1];
					$item['a2'] = 4;
					$item['a3'] = 5;
					$item['a4'] = $statVal;
					$item['a5'] = $statVal;
					$item['a6'] = $statVal;
				}else{
					$statVal = self::rollRarityStatValue($lvl, false);
					$item['a1'] = 6;
 					$item['a4'] = $statVal;
 				}
 				$item["value_mush"] = 25;
 			}else{
 				if(rand(1, 3) == 3){
					$statVal = round($lvl * 2.33);
					$z = round(3 + $lvl * 0.05);
					$statVal += rand($z / -2, $z / 2);
					$statType = rand(1,5);
					$item['a1'] = $statType;
					$item['a4'] = $statVal;
					$statVal = round($lvl * 2.33);
					$z = round(3 + $lvl * 0.05);
					$statVal += rand($z / -2, $z / 2);
					$statType2 = $statType;
					while($statType2 == $statType)
						$statType2 = rand(1,5);
					$item['a2'] = $statType2;
					$item['a5'] = $statVal;
					$item["value_mush"] = 10;
				}
				else{
					$statVal = round($lvl * 2.33);
					$z = round(3 + $lvl * 0.05);
					$statVal += rand($z / -2, $z / 2);
					$item['a1'] = rand(1,5);
					$item['a4'] = $statVal;
				}
			}
		}
		//armor
		if($type > 2 && $type < 8) {
			// Armor system by Greg
			$item['dmg_min'] = 1;
			if ($itmClass == 1){ // Warrior
				if ($type == 3){
					$item ['dmg_min'] = $lvl * 15 * self::randFloat(1.5, 1.7) + rand(1, 6);
				}
				if ($type == 4){
					$item ['dmg_min'] = $lvl * 7 * self::randFloat(1.5, 1.7) + rand(1, 6);
				}
				if ($type == 5){
					$item ['dmg_min'] = $lvl * 12 * self::randFloat(1.5, 1.7) + rand(1, 6);
				}
					if ($type == 6){
						$item ['dmg_min'] = $lvl * 13 * self::randFloat(1.5, 1.7) + rand(1, 6);
				}
				if ($type == 7){
					$item ['dmg_min'] = $lvl * 12 * self::randFloat(1.5, 1.7) + rand(1, 6);
				}
			}
			if ($itmClass == 2){ // Mage
				if ($type == 3){
					$item ['dmg_min'] = $lvl * 3 * self::randFloat(1.5, 1.7)+ rand(1, 6);
				}
				if ($type == 4){
					$item ['dmg_min'] = round($lvl * 2 * self::randFloat(1.5, 1.7) + rand(1, 6));
				}
				if ($type == 5){
					$item ['dmg_min'] = $lvl * 3 * self::randFloat(1.5, 1.7) + rand(1, 6);
				}
				if ($type == 6){
					$item ['dmg_min'] = $lvl * 2 * self::randFloat(1.5, 1.7) + rand(1, 6);
				}
				if ($type == 7){
					$item ['dmg_min'] = $lvl * 2 * self::randFloat(1.5, 1.7) + rand(1, 6);
				}
			}
			if ($itmClass == 3){ // Hunter
				if ($type == 3){
					$item ['dmg_min'] = $lvl * 6 * self::randFloat(1.5, 1.7) + rand(1, 6);
				}
				if ($type == 4){
					$item ['dmg_min'] = round($lvl * 5 * self::randFloat(1.5, 1.7) + rand(1, 6));
				}
				if ($type == 5){
					$item ['dmg_min'] = $lvl * 3 * self::randFloat(1.5, 1.7) + rand(1, 6);
				}
				if ($type == 6){
					$item ['dmg_min'] = $lvl * 4 * self::randFloat(1.5, 1.7) + rand(1, 6);
				}
				if ($type == 7){
					$item ['dmg_min'] = $lvl * 5 * self::randFloat(1.5, 1.7) + rand(1, 6);
				}
			}
		}
		//set class
		// Event workaround by Greg
		// Epic types
		$itemz1 = array(50, 51, 52, 53, 54, 55, 56, 57, 58);
		$itemz2 = array(50, 51, 52, 53, 54, 55, 56, 57, 58, 59, 60);
		if ($lvl >= 200)
		{
			// New Epics above lvl 200
			$itemz1 = array(50, 51, 52, 53, 54, 55, 56, 57, 58, 64, 65, 66);
			$itemz2 = array(50, 51, 52, 53, 54, 55, 56, 57, 58, 59, 60, 64, 65, 66);
		}
		// Event epic
		if ($gE[0] == 6) {
			// Christmas
			$itemz1 = array(63);
			$itemz2 = array(63, 63);
		}elseif ($gE[0] == 7) {
			// Easter
			$itemz1 = array(61);
			$itemz2 = array(61, 61);
		}elseif ($gE[0] == 8) {
			// Halloween
			$itemz1 = array(62);
			$itemz2 = array(62, 62);
		}
		switch($type){
			case 1:
				if($isEpic)
					$item['item_id'] = $itemz2[rand(0, (count($itemz2) - 1))];
				else if($itmClass == 1) // Warrior
					$item['item_id'] = rand(1,30);
				else
					$item['item_id'] = rand(1,10);
				//weapon multiplier
				if($itmClass == 1)
					$weaponMultiplier = $GLOBALS["weaponMultipliers"][0];
				else if($itmClass == 3)
					$weaponMultiplier = $GLOBALS["weaponMultipliers"][2];
				else 
					$weaponMultiplier = $GLOBALS["weaponMultipliers"][1];
				$dmg = 1 + floor($weaponMultiplier * $lvl);
				$minmax = 2 + floor($lvl * rand(5, 100) / 100);
				$item['dmg_min'] = $dmg - $minmax;
				$item['dmg_max'] = $dmg + $minmax;
				break;
			case 2:
				if($isEpic)
					$item['item_id'] = $itemz2[rand(0, (count($itemz2) - 1))];
				else
					$item['item_id'] = rand(1, 10);
				//block
				$item['dmg_min'] = 25;
				break;
			case 3:
				if($isEpic)
					$item['item_id'] = $itemz1[rand(0, (count($itemz1) - 1))];
				else
					$item['item_id'] = rand(1, 10);
				break;
			case 4:
				if($isEpic)
					$item['item_id'] = $itemz1[rand(0, (count($itemz1) - 1))];
				else
					$item['item_id'] = rand(1, 10);
				break;
			case 5:
				if($isEpic)
					$item['item_id'] = $itemz1[rand(0, (count($itemz1) - 1))];
				else
					$item['item_id'] = rand(1, 10);
				break;
			case 6:
				if($isEpic)
					$item['item_id'] = $itemz1[rand(0, (count($itemz1) - 1))];
				else
					$item['item_id'] = rand(1, 10);
				break;
			case 7:
				if($isEpic)
					$item['item_id'] = $itemz1[rand(0, (count($itemz1) - 1))];
				else
					$item['item_id'] = rand(1, 10);
				break;
			case 8:
				if($isEpic)
					$item['item_id'] = $itemz2[rand(0, (count($itemz2) - 1))];
				else
					$item['item_id'] = rand(1, 21);
				break;
			case 9:
				if($isEpic)
					$item['item_id'] = $itemz2[rand(0, (count($itemz2) - 1))];
				else
					$item['item_id'] = rand(1, 16);
				break;
			case 10:
				if($isEpic)
					$item['item_id'] = $itemz2[rand(0, (count($itemz2) - 1))];
				else
					$item['item_id'] = rand(1, 37);
				break;
			case 12: //potion
				//type is always type value, no gems slots etc
				$item['type'] = $type;
				//hp pot 25%
				if(rand(0, 99) > 25){
					if($GLOBALS["justBestPots"])
						$potType = 2;
					else
						$potType = rand(0, 2);
					if($place == "wheel") {
						$potType = 2; // Just best pots if wheel
					}	
					$item['item_id'] = ($potType * 5) + rand(1, 5);
					//duration
					$item['a1'] = 11;
					$item['a4'] = ((2 - $potType) * 48) + 72;
					//value %
					$item['a2'] = $item['item_id'] - ($potType * 5);
					//$item['a5'] = 25;
					switch($potType) { // Potions fix by Jack
						case 0:
							$item['a5'] = 10;
						break;
						case 1:
							$item['a5'] = 15;
						break;
						case 2:
							$item['a5'] = 25;
						break;
					}	
					//always no mush cost
					$item['value_mush'] = 0;
				}else{
					$item['item_id'] = 16;
					//duration
					$item['a1'] = 11;
					$item['a4'] = 168;
					//health 
					$item['a2'] = 12;
					$item['a5'] = 25;
					$item['value_mush'] = 15;
				}
				break;
			case 13: //album
				//type is always type value, no gems slots etc
				$item['type'] = $type;
				$item['item_id'] = 1;
				$item['value_mush'] = 0;
				$item['value_silver'] = 2500;
				$item['a2'] = 0;
				$item['a3'] = 0;
				$item['a4'] = 0;
				$item['a5'] = 0;
				$item['a6'] = 0;
				break;	
				// gem stat
				case 15: // gem v2
					// type is always type value, no gems slots etc
					$item['type'] = $type;
					// Quality 1-3
					$quality = rand(1, 3);
					
					// Stat determination (higher mine lvl -> better chance for all-stat)
					if ($mineLvl < 10) {
						$stat = rand(0, 5);
					} elseif ($mineLvl < 16) {
						$stat = rand(0, 5) < 2 ? 5 : rand(0, 5);
					} elseif ($mineLvl < 20) {
						$stat = rand(0, 4) < 2 ? 5 : rand(0, 5);
					} else { // Mine lvl 20
						$stat = rand(0, 3) < 2 ? 5 : rand(0, 5);
					}

					// Legendary gems chance by mine level and hall of knights
					$legChance = ($GLOBALS['legendary_gem_chance'] > 0) ? $GLOBALS['legendary_gem_chance'] : min(50, floor($epicCa / 10));

					// ★ EĞRİ MODU (kullanıcı kuralı 2026-07-20): şans oyuncunun topladığı
					//   legendary sayısına bağlı — çağıran taraf (gem mine) hesaplayıp
					//   $GLOBALS['__sf_leg_gem_chance'] ile geçiriyor. Ondalıklı olabildiği
					//   için atış 10.000'lik tabanda (rand(1,100) %1'in altını yuvarlar).
					//   n = 0 iken şans 0.0 → legendary gem HİÇ düşmez (ön koşul: en az 1 legendary).
					$curveActive = array_key_exists('__sf_leg_gem_chance', $GLOBALS);
					if ($curveActive) {
						$legChance = (float) $GLOBALS['__sf_leg_gem_chance'];
						$legRoll = ($legChance > 0) && (mt_rand(1, 10000) <= (int) round($legChance * 100));
					} else {
						$legRoll = ($mineLvl >= 10 || $GLOBALS['legendary_gem_chance'] > 0) && rand(1, 100) <= $legChance;
					}

					// Pre-calculate normal gem value for fallback/comparison
					$baseValue = ($mineLvl * 60) + $epicCa + (round($lvl / 2));

					if ($legRoll) {
						$item['item_id'] = 36;
						
						// Legendary Stats Logic
						if($mineLvl < 20) {
							// Below Level 20 Mine: 10-15% stronger than normal gems
							// Normal gem max is capped at 1500, so we base it on that logic
							
							// Calculate normal gem value logic again simply
							$minNorm = floor($baseValue * 0.85);
							$maxNorm = ceil($baseValue * 1.15);
							$normVal = rand((int)$minNorm, (int)$maxNorm);
							if($normVal > 1500) $normVal = 1500;
							
							// Apply 10-15% bonus
							$bonus = rand(110, 115) / 100;
							$value = floor($normVal * $bonus);
							
						} else {
							// Level 20+ Mine: High stats (up to 6000)
							// Max 6000, scaled by legendary_perfect_chance
							$perfectChance = isset($GLOBALS['legendary_perfect_chance']) ? $GLOBALS['legendary_perfect_chance'] : 50;
							
							// Base Range: 2000 - 6000
							$minVal = 2000;
							$chanceFactor = $perfectChance / 100;
							
							// User said: "bis maximal 6000 gehen wenn sie auf 100 sind aber auch nicht immer es sollte immer random sein"
							
							$calcMax = 2500 + (3500 * $chanceFactor); // At 100, max is 6000. At 0, max is 2500.
							$calcMin = 1500 + (1500 * $chanceFactor); // At 100, min is 3000. At 0, min is 1500.
							
							// Add extra randomness
							$value = rand((int)$calcMin, (int)$calcMax);
							// Hard cap
							if($value > 6000) $value = 6000;
						}
						
					} else {
						// Single stat or All-stats (ID 15, 25, 35)
						$item['item_id'] = $quality * 10 + $stat;
						
						// Normal Gem Randomization
						// Variance +/- 15%
						$min = floor($baseValue * 0.85);
						$max = ceil($baseValue * 1.15);
						$value = rand((int)$min, (int)$max);
						
						// Normal Gem Cap
						if($value > 1500) $value = 1500;
					}
					
					$item['value_mush'] = $value * 65536;
					break;
			// Hourglass by Jack	
			case 17:
				//type is always type value, no gems slots etc
				$item['type'] = $type;
				$item['item_id'] = 1;
				$item['value_mush'] = 0;
				$item['a2'] = 0;
				$item['a3'] = 0;
				$item['a4'] = 0;
				$item['a5'] = 0;
				$item['a6'] = 0;
				break;
			case 18: // Heart of Darkness (Underworld key)
				$item['type'] = $type;
				$item['item_id'] = 1;
				$item['value_mush'] = 0;
				$item['value_silver'] = 1000;
				$item['a2'] = 0;
				$item['a3'] = 0;
				$item['a4'] = 0;
				$item['a5'] = 0;
				$item['a6'] = 0;
				break;
 			case 19: //Wheel v2
 				$item['type'] = $type;
 				$item['item_id'] = 1;
 				$item['value_mush'] = 0;
 				$item['value_silver'] *= 2;
 				$item['a2'] = 0;
 				$item['a3'] = 0;
 				$item['a4'] = 0;
 				$item['a5'] = 0;
 				$item['a6'] = 0;
 				break;
			case 20: // Alter Ego (Mannequin)
				$item['type'] = $type;
				$item['item_id'] = 1;
				$item['value_mush'] = 0;
				$item['value_silver'] = 2500;
				$item['dmg_min'] = 0;
				$item['dmg_max'] = 0;
				$item['a1'] = 0;
				$item['a2'] = 0;
				$item['a3'] = 0;
				$item['a4'] = 0;
				$item['a5'] = 0;
				$item['a6'] = 0;
				break;
 		}
		if($isLegendary && $legendaryPic > 0){
			$item['item_id'] = $legendaryPic;
		}
 		//set class + Greg's "EPIC+" (aka new epics) workaround for better items (can be removed if you want to)
 		if($type <= 7)
 		{
 			$item['item_id'] += 1000 * ($itmClass - 1);
			if ($type == 1)
			{
				//if($class == 4) $item['item_id'] -= 1000 * ($class - 1);
				//if($class == 5) $item['item_id'] -= 1000 * ($class - 1);
				//if($class == 6) $item['item_id'] -= 1000 * ($class - 1);
				//if($class == 9) $item['item_id'] -= 6000 * ($class - 1);
				$item["dmg_min"] = round($item["dmg_min"] * 1.01);
				$item["dmg_max"] = round($item["dmg_max"] * 1.01);
			}
			if ($type >= 3)
			{
				//if($class == 4) $item['item_id'] -= 1000;
				//if($class == 5) $item['item_id'] -= 3000;
				//if($class == 9) $item['item_id'] -= 6000;
				$item["dmg_min"] = round($item["dmg_min"] * 1.01);
			}	
		}
		if($place != "shop")
			$item["value_mush"] = 0;

// ===== RUNES =====
// Rune format for this client: a3 = runeId (30..42), a6 = percent value.
// NOTE: many clients only draw the rune icon overlay if a3/a6 are used.
$runesEnabled = isset($GLOBALS['runes_enabled']) ? (bool)$GLOBALS['runes_enabled'] : true;
if($runesEnabled && $place === 'shop' && $type <= 10){
	$arenaRunes = (string)($GLOBALS['rune_shop_arena_runes'] ?? '0');
	$unlockAt = isset($GLOBALS['rune_shop_unlock_at']) ? (int)$GLOBALS['rune_shop_unlock_at'] : 1000;
	if($unlockAt < 0) $unlockAt = 0;

	// Runes unlock only after the player has enough Arena Manager runes.
	if($arenaRunes >= $unlockAt){
		$maxItems = null;
		if(array_key_exists('rune_shop_max_items', $GLOBALS)){
			$maxItems = (int)$GLOBALS['rune_shop_max_items'];
		} elseif(array_key_exists('rune_shop_max_items_per_shop', $GLOBALS)){
			$maxItems = (int)$GLOBALS['rune_shop_max_items_per_shop'];
		} elseif(array_key_exists('rune_shop_max_items_total', $GLOBALS)){
			// Backward compatibility (old name)
			$maxItems = (int)$GLOBALS['rune_shop_max_items_total'];
		} else {
			$maxItems = 1;
		}
		$currentCount = isset($GLOBALS['rune_shop_current_count']) ? (int)$GLOBALS['rune_shop_current_count'] : 0;
		if($currentCount < 0) $currentCount = 0;

		// Respect "max rune items in this shop context" (0/negative = unlimited).
		if($maxItems <= 0 || $currentCount < $maxItems){
			// ----- Chance scaling -----
			$chance = null;
			if(isset($GLOBALS['rune_shop_chance_start']) || isset($GLOBALS['rune_shop_chance_max'])){
				$chanceStart = (float)($GLOBALS['rune_shop_chance_start'] ?? 0);
				$chanceMax = (float)($GLOBALS['rune_shop_chance_max'] ?? $chanceStart);
				$chanceMaxAt = (int)($GLOBALS['rune_shop_chance_max_at'] ?? $unlockAt);
				$chanceCurve = (float)($GLOBALS['rune_shop_chance_curve'] ?? 1.0);
				if($chanceCurve <= 0) $chanceCurve = 1.0;

				$p = 1.0;
				if($chanceMaxAt > $unlockAt){
					$p = ($arenaRunes - $unlockAt) / ($chanceMaxAt - $unlockAt);
					if($p < 0) $p = 0;
					if($p > 1) $p = 1;
					$p = pow($p, $chanceCurve);
				}
				$chance = (int)round($chanceStart + (($chanceMax - $chanceStart) * $p));
			} else {
				$chance = isset($GLOBALS['rune_shop_chance']) ? (int)$GLOBALS['rune_shop_chance'] : 0;
			}
			if($chance < 0) $chance = 0;
			if($chance > 100) $chance = 100;

			if($chance > 0 && mt_rand(1,100) <= $chance){
				// ----- Value scaling -----
				$__itemType = (int)($item['type'] ?? 0);
				$__runePool = [];
				for($__r = 31; $__r <= 42; $__r++){
					if(self::runeAllowedOnItemType($__r, $__itemType)) $__runePool[] = $__r;
				}
				$runeId = $__runePool[array_rand($__runePool)];
				$val = self::shopRuneValue($runeId, $arenaRunes);
				if($val > 0 && self::setRuneA3A6($item, $runeId, $val)){
					$GLOBALS['rune_shop_current_count'] = $currentCount + 1;
				}
			}
		}
	}
}
// ===== /RUNES =====
		return $item;
	}
}
?>
