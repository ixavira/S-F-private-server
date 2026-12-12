<?php
// Monster class:
// ($lvl, $class, $str, $agi, $int, $wit, $luck, $dmg_min, $dmg_max, $hp, $armor, $id, $exp, $weapon_id, $shield_id = 0)

//base entity with nothing more than base stats
//base for simulator
class Entity{

	//DB player ID, monster ID, and what not to display in fight correctly
	public $ID;

	//used for simulator
	public $hp;

	public $maxHp;

	public $class;
	public $lvl;

	protected $baseStats = [
	"str" => "0",
	"dex" => "0",
	"int" => "0",
	"wit" => "0",
	"luck" => "0"];

	//dmg range
	public $dmg_min;
	public $dmg_max;
	public $sec_dmg_min;
	public $sec_dmg_max;
	// Request-local combat modifiers. They default to neutral and are currently
	// used by Hellevator treats only; no value is persisted to the database.
	public $temporaryCritDamageBonus = 0.0;

	//block/dodge chance, range 1-100, 0 = no dodge/block
	public $block;

	//crit chance, float? tbd
	public $crit;

	//items shown in fights
	public $weapon;
	public $shield;
	
	// armor
	public $armor;

	function __construct(){
		$this->NewEntity();
	}
	
	//sets hp based on lvl, stats etc	
	protected static function getHpFactorForClass($class){
		switch((int)$class){
			case 1: // Warrior
			case 5: // Battle Mage
			case 11: // Paladin
				return 5;

			case 2: // Mage
			case 9: // Bard
				return 2;

			case 8: // Druid
				return 5;

			case 3: // Scout
			case 4: // Assassin
			case 6: // Berserker
			case 7: // Demon Hunter
			case 10: // Necromancer
				return 4;

			default:
				return 4;
		}
	}

	public function NewEntity(){
		$stats = $this->getTotalStats();
		$constitution = isset($stats['wit']) ? (int)$stats['wit'] : 0;
		$levelFactor = ((int)$this->lvl) + 1;
		$hpFactor = self::getHpFactorForClass($this->class);

		$this->maxHp = $constitution * $hpFactor * $levelFactor;
		$this->hp = $this->maxHp;

		//TODO: delete this later
		$this->crit = 50;
	}

	//used for simulation
	public function dmg($dmg){
		$this->hp -= $dmg;
	}

	//in case i need to reset for simulations
	public function resetHp(){
		$this->hp = $this->maxHp;
	}

	//override in subclasses, to add equipstats
	public function getTotalStats(){
		return $this->baseStats;
	}

	public static function getStatName($index){
		switch($index){
			case 1:
				return "str";
				break;
			case 2:
				return "dex";
				break;
			case 3:
				return "int";
				break;
			case 4:
				return "wit";
				break;
			case 5:
				return "luck";
				break;
		}
	}

	// Centralized class mapping keeps damage calculations aligned across entities.
	public static function getMainStatNameForClass($class){
		switch((int)$class){
			case 1:
			case 5:
			case 6:
				return "str";
			case 3:
			case 4:
			case 7:
				return "dex";
			default:
				return "int";
		}
	}

	// GEÇİCİ dövüş bonusu (ör. Hellevator snack'leri) için base stat çarpanı.
	// $baseStats protected olduğundan dışarıdan yazılamıyor; bu kapı SADECE bellekteki
	// dövüş nesnesini değiştirir, DB'ye hiçbir şey yazmaz. Çarpan 1.0 = etkisiz.
	public function applyTemporaryStatMultiplier(string $stat, float $mult): void
	{
		if ($mult > 0 && isset($this->baseStats[$stat])) {
			$this->baseStats[$stat] = max(1, (int) round($this->baseStats[$stat] * $mult));
		}
	}

	public function applyTemporaryDamageMultiplier(float $mult): void
	{
		if (!is_finite($mult) || $mult <= 0) return;

		$this->dmg_min = max(1, (int) round((float) $this->dmg_min * $mult));
		$this->dmg_max = max($this->dmg_min + 1, (int) round((float) $this->dmg_max * $mult));
		if (isset($this->sec_dmg_min, $this->sec_dmg_max)) {
			$this->sec_dmg_min = max(1, (int) round((float) $this->sec_dmg_min * $mult));
			$this->sec_dmg_max = max($this->sec_dmg_min + 1, (int) round((float) $this->sec_dmg_max * $mult));
		}
	}

	public function applyTemporaryCritChanceMultiplier(float $mult): void
	{
		if (!is_finite($mult) || $mult <= 0) return;
		$this->crit = max(0, min(100, (int) round((float) $this->crit * $mult)));
	}

	/**
	 * TEPKI DEGERI — eldiven buyusu (enchant 51).
	 *
	 * Kullanici bildirimi: *"Enemies sometimes attack first even though the glove
	 * enchantment was purchased for the Witch."*
	 *
	 * ⛔ MEKANIZMA SUNUCUDA HIC YOKTU. `Item::enchant()` esyaya damga vuruyor ama
	 *    dovuste HICBIR buyu okunmuyordu; kimin once vurdugu `sf/simulate.php`de
	 *    duz yazi-turaydi (`rand(0,1)`). Yani buyu alinsa da alinmasa da sonuc ayni.
	 *
	 * ★ ETKI DIL PAKETINDEN OLCULDU — "her zaman ilk vur" DEGIL:
	 *     `attribute_line_enchantment_effect_051`
	 *       EN "Reaction boost  %1 (**higher strikes first**)"
	 *       DE "Reaktionswert  %1 (**höher beginnt Kampf**)"
	 *   ⇒ Bir TEPKI DEGERI; kimin degeri YUKSEKSE o baslar. Iki taraf da esitse
	 *     (ikisi de buyusuz ya da esit guclu) eski yazi-tura gecerli.
	 *     Kullanicinin *"belki rakibin reaction'i daha yuksekti"* sezgisi dogruydu.
	 *
	 * ⚠️ Buyu turu = `esyaTipi * 10 + 1` (bkz. `Item::enchant()`); eldiven tip 5 ⇒ **51**.
	 * ⚠️ Guc = `floor(item_id / 65536)` (bkz. `Item::__construct`); "change look"
	 *    bu ust bitleri KORUYOR, yani gorunum degistiren oyuncu tepkisini kaybetmez.
	 * ⚠️ ENTITY duzeyinde: Monster ve Copycat da miras alir. `equip` yoksa/bossa 0
	 *    doner ve kavga eskisi gibi isler — canavarlarda davranis DEGISMEZ.
	 */
	public function getReactionValue(){
		if (!is_array($this->equip ?? null)) { return 0; }
		$best = 0;
		foreach ($this->equip as $item) {
			if (!is_object($item) || empty($item->enchanted)) { continue; }
			if ((int) ($item->enchant['type'] ?? 0) !== 51) { continue; }
			/* Ayni yuvada tek eldiven olur; yine de EN YUKSEGI aliniyor —
			   toplamak DEGIL, cunku deger bir "tepki" olcusu, yigilan bonus degil. */
			$p = (int) ($item->enchant['power'] ?? 0);
			if ($p > $best) { $best = $p; }
		}
		return $best;
	}
}

//dungeon monsters, maybe quest monsters?
class Monster extends Entity{

	public $exp;
	public $gold;
	public $weaponID;
	public $ID2;


	function __construct($lvl, $class, $str, $agi, $int, $wit, $luck, $dmg_min, $dmg_max, $hp, $armor, $id, $exp, $weapon_id, $shield_id = 5){
		$this->lvl = $lvl;
		$this->class = $class;
		$this->baseStats['str'] = $str;
		$this->baseStats['dex'] = $agi;
		$this->baseStats['int'] = $int;
		$this->baseStats['wit'] = $wit;
		$this->baseStats['luck'] = $luck;

		$this->hp = $hp;
		$this->maxHp = $hp;

		$this->dmg_min = $dmg_min;
		$this->dmg_max = $dmg_max;

		$this->armor = $armor;

		$this->ID = $id;
		if($id>0)
			$this->ID *= -1;
		
		$this->ID2 = $this->ID;

		$this->exp = $exp;

		$this->weaponID = $weapon_id;

		if($this->class == 1){
			if($shield_id > 0){
				$this->block = 25;
				$this->shield = $shield_id;
			}
		}else if($this->class == 3){
			$this->block = 50;
			// $mainStat = "dex";
		}else{
			$this->block = 0;
			// $mainStat = "int";
		}

		//temporary
		$this->crit = 25;

	}

	//temp shit, buffs the mob to dark zone status 
	public function buff(){
		$this->maxHp += 10000000;
		$this->hp = $this->maxHp;
		$this->dmg_min += 1000000;
		$this->dmg_max += 1500000;
		$this->baseStats['str'] += 5000;
		$this->baseStats['dex'] += 5000;
		$this->baseStats['int'] += 5000;
		$this->baseStats['wit'] += 5000;
		$this->baseStats['luck'] += 5000;
		$this->lvl += 100;}
	
	public function raidbuff($boss) {
		
		//By Jack
		//Guild raid lvl 50-100
		if($boss) {
			$this->maxHp += 4000000;
			$this->hp = $this->maxHp;
			$this->baseStats['wit'] += 30000;
		}
		$this->dmg_min *= 8;
		$this->dmg_max *= 10;
		$this->lvl += 356;
		//Add some random things, we don't right data - Jack
		$this->baseStats['str'] += 24;
		$this->baseStats['dex'] += 36;
		$this->baseStats['int'] += 51;
		$this->baseStats['wit'] += 68;
		$this->baseStats['luck'] += 10;
		
	}

	public function raidbuff2($boss) {
		
		//By Jack
		//Guild raid shit 100-150 lvl - Difficulty: Hard
		//100% random, no data 
		
		if($boss) {
			$this->maxHp += 12000000;
			$this->hp = $this->maxHp;
			$this->baseStats['wit'] += 50000;
		}
		$this->maxHp += 4000000;
			$this->hp = $this->maxHp;
		$this->dmg_min *= 1010;
		$this->dmg_max *= 1290;
		$this->lvl += 532;
		
		$this->baseStats['str'] *= 116;
		$this->baseStats['dex'] *= 108;
		$this->baseStats['int'] *= 101;
		$this->baseStats['wit'] *= 129;
		$this->baseStats['luck'] *= 110;
		
	}
	
	public function convertToMyPet()
	{
		$this->ID2 = $this->ID;
		$this->ID = 100000;
	}

	public function getFightHeader(){

		$ret = [];
		for($i = 0; $i < 47; $i++)
			$ret[] = 0;

		$ret[47] = "";

		$ret[0] = $this->ID;
		$ret[1] = 0;
		$ret[2] = $this->lvl;
		$ret[3] = $this->maxHp;
		$ret[4] = $this->hp;
		$ret[5] = $this->baseStats['str'];
		$ret[6] = $this->baseStats['dex'];
		$ret[7] = $this->baseStats['int'];
		$ret[8] = $this->baseStats['wit'];
		$ret[9] = $this->baseStats['luck'];
		$ret[10] = abs($this->ID2) * -1;
		$ret[11] = property_exists($this, 'currCount') ? (int)$this->currCount : 0;
		$ret[12] = property_exists($this, 'allCount') ? (int)$this->allCount : 0;
		$ret[13] = 0;
		$ret[14] = 0;
		$ret[15] = 0;
		$ret[16] = 0;
		$ret[17] = 0;
		$ret[18] = 0;
		$ret[19] = 0;
		$ret[20] = 0;
		$ret[21] = 0;

		// Keep the fighter class in the same slot as player headers so the client
		// can pick class-specific combat animations for monster fights as well.
		$ret[22] = $this->class;

		//weapon id, if weapon is an item, 23 = 1 and 24 = item_id, else 23 is hittype
		if ($this->weaponID == 65535)
			$ret[23] = 65535; // Pet is my bitch
		else if ($this->weaponID > 0){
			$ret[23] = 1;
			$ret[24] = $this->weaponID;
		}else{
			$ret[23] = $this->weaponID;
		}


		$ret[25] = 0;
		$ret[26] = 0;
		$ret[27] = 0;
		$ret[28] = 0;
		$ret[29] = 0;
		$ret[30] = 0;
		$ret[31] = 0;
		$ret[32] = 0;
		$ret[33] = 0;
		$ret[34] = 0;
		$ret[35] = 2;
		$ret[36] = 5;
		$ret[37] = 0;
		$ret[38] = 0;
		$ret[39] = 0;
		$ret[40] = 0;
		$ret[41] = 0;
		$ret[42] = 0;
		$ret[43] = 0;
		$ret[44] = 0;
		$ret[45] = 0;
		$ret[46] = 0;

		return join("/", $ret);
	}
	
	/**
	 * ÜST KADEME ZİNDANLARI — canavar kimlikleri istemciden ÖLÇÜLDÜ (D-239).
	 *
	 * SORUN: Aşağıdaki sekiz iç kat tek bir `default:` dalı taşıyordu ve hepsi
	 * AYNI canavarı döndürüyordu: `Monster(410, …, 610, …)` = id 610
	 * ("Cool Villain", City of Intrigues'in 1. katı). Sonuç: sekiz zindanın
	 * seksen katında da tek ve aynı resim + aynı istatistik.
	 *
	 * KİMLİK NASIL BULUNDU: `$id` (12. argüman) istemcinin çizdiği görseli seçer —
	 * `WebGL/monsters/m<0000>` paketi ve `monster_name_<id>` dil anahtarı.
	 * Her blok, istemcinin KENDİ kat metniyle (`dungeon_<istemci>_level_<kat>_text`)
	 * birebir karşılaştırılarak doğrulandı; altı zindanda 10/10 tuttu. Örnek:
	 *   dungeon_24_level_03_text = "Always on his way to the next toilet…"
	 *   monster_name_1152        = "Toilet Tracker"
	 *
	 * ⚠️ İKİ VEKİL: Ash Mountain ve Playa HQ bu istemci sürümünde (15.200) YOK —
	 * ne canavar sprite'ı, ne kat metni, ne arka planı var (ölçüldü: `WebGL.manifest`
	 * 914 `monsters/m….` kaydının tamamı listelendi). Onlara, sunucunun HİÇBİR
	 * yerde kullanmadığı iki serbest blok verildi; böylece hiçbir mevcut zindanın
	 * görüntüsü değişmiyor. Gerçek veri gelirse yalnız bu iki satır değişir.
	 *
	 * @var array<int,int> iç kat => bloğun ilk canavar kimliği (kat k → temel + k - 1)
	 */
	private static $ustKademeCanavarTemeli = [
		21 => 1120, # Tavern of the Dark Doppelgangers (istemci 21) — 10/10 doğrulandı
		13 => 1130, # Dragon's Hoard                   (istemci 22) — 10/10 doğrulandı
		14 => 1140, # House of Horrors                 (istemci 23) — 10/10 doğrulandı
		16 => 1150, # The 3rd League of Superheroes    (istemci 24) — 10/10 doğrulandı
		20 => 1160, # Dojo of Childhood Heroes         (istemci 25) — 10/10 doğrulandı
		28 => 1170, # Monster Grotto                   (istemci 26) — 10/10 doğrulandı
		25 => 1200, # Ash Mountain (istemci 29) — VEKİL: Mordor/yüzük seti, serbest blok
		26 =>  253, # Playa HQ     (istemci 30) — VEKİL: Playa ekibi portreleri, serbest blok
	];

	/**
	 * İstatistik eğrisi: City of Intrigues'ün (iç kat 22) ON KADEMESİ, birebir.
	 *
	 * NEDEN UYDURMA DEĞİL: Bozuk yer tutucu zaten City of Intrigues'in 1. katıydı
	 * (seviye 410, HP 89.568.000) — yani bu zindanların hedef kademesi kodda
	 * yazılıydı, eksik olan yalnız 2..10 kademeleriydi. Buradaki her sayı dosyada
	 * halihazırda var ve canlıda çalışıyor; yeni bir denge değeri UYDURULMADI.
	 * Kazanım: kat 1→10 artık 410→500 diye TIRMANIYOR (eskiden onu da sabitti).
	 *
	 * Alan sırası — `Monster::__construct` ile aynı, yalnız `id` dışarıdan gelir:
	 * lvl, sınıf, str, dex, int, wit, luck, dmgMin, dmgMax, hp, armor, exp, silah
	 */
	private static $ustKademeEgrisi = [
		[410, 1,  64000,  21200,  20950,  57600,  14100, 3100000,  4400000,  89568000, 1, 300000000, 0],
		[420, 2,  62400,  21900,  21650,  59600,  14500, 7200000,  9000000,  36058000, 1, 300000000, 0],
		[430, 1,  32000,  32400, 130400, 121600,  46400, 3700000,  5800000,  95033067, 1, 300000000, 0],
		[440, 3, 132800,  46600,  46100, 127200,  30600, 5000000,  7600000,  80876000, 1, 300000000, 0],
		[450, 1, 136800,  48000,  47500, 131200,  31400, 4000000,  6100000, 126256000, 1, 300000000, 0],
		[460, 1,  59100,  59700, 240000, 226800,  85140, 4300000,  6400000, 132583200, 1, 300000000, 0],
		[470, 2,  65400, 260400,  65100, 252000,  93270, 8500000, 10500000,  55084000, 1, 300000000, 0],
		[480, 2, 320700, 112440, 111660, 312300,  70200, 9000000, 11500000,  67331520, 1, 300000000, 0],
		[490, 1, 501600, 175800, 174480, 490400, 108400, 4800000,  7000000, 177732000, 1, 300000000, 0],
		[500, 3, 168000, 168000, 676800, 659200, 238400, 5000000,  9000000, 148226133, 1, 300000000, 0],
	];

	/**
	 * Yer tutucuyla doldurulmuş üst kademe zindanlarının canavarını üretir.
	 *
	 * Kapsam dışı kademede `null` döner — çalışan diğer yirmi zindanla AYNI
	 * sözleşme. (Eski `default:` dalı 0 ve 11 gibi geçersiz kademelerde de canavar
	 * üretiyordu; `dungeonEnemies()` bu yüzden zindan başına beş önizleme
	 * satırı yazıyordu, oysa sağlam zindanlar üç yazar.)
	 */
	public static function getUpperTierDungeonMonster($dung, $stage) {
		$dung  = (int) $dung;
		$stage = (int) $stage;
		if (!isset(self::$ustKademeCanavarTemeli[$dung]))    return null;
		if ($stage < 1 || $stage > count(self::$ustKademeEgrisi)) return null;

		$s  = self::$ustKademeEgrisi[$stage - 1];
		$id = self::$ustKademeCanavarTemeli[$dung] + $stage - 1;

		return new Monster($s[0], $s[1], $s[2], $s[3], $s[4], $s[5], $s[6],
		                   $s[7], $s[8], $s[9], $s[10], $id, $s[11], $s[12]);
	}

	public static function getDungeonMonster($dung, $stage) {
		switch ($dung) {
			case 1: # Desecrated catacombs
				switch ($stage) {
					case 1:
						return new Monster(10, 2, 48, 52, 104, 77, 470, 342, 513, 1694, 85, 129, 1287, -2);
					case 2:
						return new Monster(12, 1, 120, 6, 59, 101, 51, 208, 312, 6565, 510, 112, 1785, -1);
					case 3:
						return new Monster(14, 1, 149, 78, 69, 124, 65, 302, 445, 9300, 595, 6, 2395, -1);
					case 4:
						return new Monster(16, 3, 84, 195, 83, 131, 94, 554, 820, 8908, 340, 84, 3146, -1);
					case 5:
						return new Monster(18, 1, 97, 99, 303, 198, 137, 2097, 3130, 9108, 187, 31, 4050, -1);
					case 6:
						return new Monster(22, 2, 97, 99, 303, 198, 137, 2097, 3130, 9108, 187, 74, 6412, -2);
					case 7:
						return new Monster(26, 1, 359, 135, 122, 260, 142, 1292, 1956, 35100, 1105, 116, 9631, 24);
					case 8:
						return new Monster(30, 2, 126, 130, 460, 279, 193, 4277, 6439, 17298, 255, 114, 13952, 1004);
					case 9:
						return new Monster(40, 1, 614, 207, 191, 445, 238, 3370, 5054, 91225, 1700, 4, 30909, -1);
					case 10:
						return new Monster(50, 3, 221, 847, 213, 561, 292, 7284, 10884, 114444, 1065, 166, 60343, -1);
					default: return null;
				}
				
			case 2: # The mines of gloria
				switch ($stage) {
					case 1:
						return new Monster(20, 3, 101, 264, 101, 174, 119, 932, 1397, 14616, 425, 131, 2124, -1);
					case 2:
						return new Monster(24, 1, 317, 126, 117, 238, 130, 1046, 1570, 29750, 1020, 38, 7909, -5);
					case 3:
						return new Monster(28, 1, 393, 138, 125, 284, 152, 1531, 2297, 41180, 1190, 112, 11652, -1);
					case 4:
						return new Monster(34, 3, 143, 554, 144, 303, 216, 3215, 4850, 42420, 722, 86, 19539, -1);
					case 5:
						return new Monster(38, 1, 592, 178, 162, 398, 195, 3070, 4635, 77610, 1615, 51, 26652, -1);
					case 6:
						return new Monster(44, 2, 191, 190, 780, 411, 259, 10586, 15879, 36990, 374, 102, 40886, -2);
					case 7:
						return new Monster(48, 1, 744, 243, 230, 563, 246, 4901, 7314, 137935, 2040, 23, 53228, -4);
					case 8:
						return new Monster(56, 3, 250, 960, 240, 680, 345, 9215, 13774, 155040, 1190, 67, 86309, 9);
					case 9:
						return new Monster(66, 3, 300, 1160, 290, 880, 420, 13104, 19656, 233840, 1420, 92, 148282, 8);
					case 10:
						return new Monster(70, 1, 1240, 385, 360, 960, 340, 11875, 17750, 340800, 2975, 169, 181085, -2);
					default: return null;
				}
				
			case 3: # The ruins of gnark
				switch ($stage) {
					case 1:
						return new Monster(32, 3, 155, 486, 161, 276, 205, 2678, 4018, 36432, 680, 28, 16557, -1);
					case 2:
						return new Monster(36, 3, 141, 602, 149, 344, 230, 3733, 5569, 50912, 765, 3, 22893, -1);
					case 3:
						return new Monster(42, 3, 205, 726, 224, 403, 247, 5226, 7875, 69316, 892, 57, 35642, -1);
					case 4:
						return new Monster(54, 1, 920, 265, 240, 640, 260, 6789, 10230, 176000, 2295, 94, 46757, 9);
					case 5:
						return new Monster(46, 1, 768, 215, 183, 539, 249, 4824, 7235, 126665, 1955, 140, 76872, 7);
					case 6:
						return new Monster(60, 3, 270, 1040, 260, 760, 375, 10710, 16065, 185440, 1275, 78, 108013, -1);
					case 7:
						return new Monster(64, 1, 1120, 340, 315, 840, 310, 9831, 14690, 273000, 2720, 93, 133734, 9);
					case 8:
						return new Monster(76, 3, 350, 1360, 340, 1080, 495, 17673, 26441, 332640, 1615, 162, 240784, -1);
					case 9:
						return new Monster(86, 1, 1560, 505, 480, 1280, 420, 18212, 27475, 556800, 3655, 142, 374041, 7);
					case 10:
						return new Monster(90, 1, 1640, 535, 510, 1360, 440, 20130, 30195, 618800, 3825, 170, 441608, 50);
						
					default: return null;
				}
				
			case 4: # The cutthroat grotto
				switch ($stage) {
					case 1:
						return new Monster(52, 3, 230, 880, 220, 601, 315, 7832, 11748, 127412, 1105, 124, 68234, -2);
					case 2:
						return new Monster(58, 3, 260, 1000, 250, 720, 360, 9898, 14847, 169920, 1232, 45, 96706, 7);
					case 3:
						return new Monster(62, 1, 1080, 325, 300, 800, 300, 9156, 13734, 252000, 2635, 94, 120287, 9);
					case 4:
						return new Monster(68, 1, 1200, 370, 345, 920, 330, 11132, 16698, 317400, 2890, 107, 163994, -1);
					case 5:
						return new Monster(74, 1, 1320, 415, 390, 1040, 360, 13300, 19950, 390000, 3145, 46, 163994, 21);
					case 6:
						return new Monster(82, 3, 380, 1480, 370, 1200, 540, 20711, 31141, 398400, 1742, 39, 315135, 9);
					case 7:
						return new Monster(84, 1, 1520, 490, 465, 1240, 410, 17442, 26163, 527000, 3570, 141, 343618, 7);
					case 8:
						return new Monster(102, 3, 480, 1880, 470, 1600, 690, 32697, 49140, 659200, 2167, 47, 560797, 21);
					case 9:
						return new Monster(96, 1, 1760, 580, 555, 1480, 470, 23010, 34515, 717800, 4080, 137, 704509, -1);
					case 10:
						return new Monster(110, 3, 520, 2040, 510, 1760, 750, 38335, 57400, 781440, 2337, 172, 940791, 24);
						
					default: return null;
				}
				
			case 5: # The emerald scale altar
				switch ($stage) {
					case 1:
						return new Monster(72, 3, 330, 1280, 320, 1000, 465, 15738, 23607, 292000, 1530, 9, 199497, -1);
					case 2:
						return new Monster(78, 3, 360, 1400, 350, 1120, 510, 18612, 27918, 353920, 1657, 150, 263817, 27);
					case 3:
						return new Monster(80, 3, 370, 1440, 360, 1160, 525, 19720, 29580, 375840, 1700, 36, 288496, -1);
					case 4:
						return new Monster(88, 3, 410, 1600, 400, 1320, 585, 23989, 36064, 469920, 1870, 153, 406744, 27);
					case 5:
						return new Monster(94, 1, 1720, 565, 540, 1440, 460, 21971, 33043, 684000, 3995, 17, 518518, -1);
					case 6:
						return new Monster(100, 3, 470, 1840, 460, 1560, 675, 31450, 47175, 630240, 2125, 151, 653687, 27);
					case 7:
						return new Monster(108, 1, 2000, 670, 645, 1720, 530, 29346, 44220, 937400, 4590, 161, 876584, -1);
					case 8:
						return new Monster(114, 2, 520, 540, 2200, 1760, 775, 76908, 115583, 404800, 969, 118, 1081088, -1);
					case 9:
						return new Monster(122, 1, 2280, 775, 750, 2000, 600, 37785, 56792, 1230000, 5185, 160, 1412064, -1);
					case 10:
						return new Monster(130, 3, 620, 2440, 610, 2160, 900, 54145, 81095, 1131840, 2762, 171, 1821461, 20);
						
					default: return null;
				}
				
			case 6: # The toxic tree
				switch ($stage) {
					case 1:
						return new Monster(92, 1, 1680, 550, 525, 1400, 450, 21125, 31603, 651000, 3910, 128, 478738, -1);
					case 2:
						return new Monster(98, 3, 460, 1800, 450, 1520, 660, 30046, 45069, 601920, 2082, 86, 605700, -1);
					case 3:
						return new Monster(104, 2, 470, 490, 2000, 1560, 700, 63918, 95877, 327600, 884, 77, 758451, -1);
					case 4:
						return new Monster(106, 3, 500, 1960, 490, 1680, 720, 35460, 53190, 719040, 2252, 81, 815853, -3);
					case 5:
						return new Monster(118, 3, 560, 2200, 520, 1920, 810, 44200, 66300, 913920, 2507, 89, 1237696, -1);
					case 6:
						return new Monster(124, 1, 2320, 790, 765, 2040, 610, 39144, 58716, 1275000, 5270, 16, 1506706, -1);
					case 7:
						return new Monster(128, 3, 610, 2400, 600, 2120, 885, 52297, 78566, 1093920, 2720, 88, 1710914, -1);
					case 8:
						return new Monster(136, 2, 630, 650, 2640, 2200, 940, 110240, 165360, 602800, 1156, 30, 2187846, -1);
					case 9:
						return new Monster(144, 3, 690, 2720, 680, 2440, 1005, 66612, 100191, 1415200, 3060, 87, 2767832, -1);
					case 10:
						return new Monster(150, 3, 720, 2840, 710, 2560, 1050, 72675, 108870, 1546240, 3187, 167, 3280697, -1);
						
					default: return null;
				}
				
			case 7: # The magma stream
				switch ($stage) {
					case 1:
						return new Monster(112, 3, 530, 2080, 520, 1800, 765, 39710, 59565, 813600, 2380, 66, 1009041, -1);
					case 2:
						return new Monster(116, 3, 550, 2160, 540, 1880, 795, 42749, 64015, 879840, 2465, 97, 1157092, -1);
					case 3:
						return new Monster(120, 2, 550, 570, 2320, 1880, 820, 85511, 128150, 454960, 1020, 82, 1322625, -3);
					case 4:
						return new Monster(126, 1, 2360, 805, 780, 2080, 620, 40527, 60909, 1320800, 5355, 52, 1606255, -6);
					case 5:
						return new Monster(138, 1, 2600, 895, 870, 2320, 680, 48807, 73341, 1612400, 5865, 158, 2059369, -1);
					case 6:
						return new Monster(134, 1, 2520, 865, 840, 2240, 660, 46046, 69069, 1512000, 5695, 135, 2322552, -1);
					case 7:
						return new Monster(142, 2, 660, 680, 2760, 2320, 985, 120218, 180327, 663520, 1207, 102, 2612278, -2);
					case 8:
						return new Monster(146, 1, 2760, 955, 930, 2480, 720, 54846, 82269, 1822800, 6205, 52, 2930646, -6);
					case 9:
						return new Monster(148, 1, 2800, 970, 945, 2520, 730, 56481, 84581, 1877400, 6290, 149, 3101774, -1);
					case 10:
						return new Monster(170, 1, 3240, 1135, 1110, 2960, 840, 75075, 112450, 2530800, 7225, 168, 5583708, -6);
						
					default: return null;
				}
				
			case 8: # The frost blood temple
				switch ($stage) {
					case 1:
						return new Monster(132, 1, 2480, 850, 825, 2200, 650, 44571, 66981, 1463000, 5610, 38, 1937541, -5);
					case 2:
						return new Monster(140, 3, 670, 2640, 660, 2360, 975, 63070, 94605, 1331040, 2975, 143, 2463717, -2);
					case 3:
						return new Monster(154, 1, 2920, 1015, 990, 2640, 760, 61237, 92002, 2046000, 6545, 147, 3663979, -1);
					case 4:
						return new Monster(158, 3, 760, 3000, 750, 2720, 1110, 80668, 121002, 1729920, 3357, 144, 4082943, -2);
					case 5:
						return new Monster(164, 3, 790, 3120, 780, 2840, 1155, 87014, 130834, 1874400, 3485, 99, 4785109, -1);
					case 6:
						return new Monster(168, 2, 790, 810, 3280, 2840, 1180, 169106, 253659, 959920, 1428, 154, 5306545, -3);
					case 7:
						return new Monster(172, 1, 3280, 1150, 1125, 3000, 850, 76657, 115150, 2595000, 7310, 146, 5873522, -1);
					case 8:
						return new Monster(180, 3, 870, 3340, 860, 3160, 1275, 102510, 153765, 2287840, 3825, 98, 7157815, -1);
					case 9:
						return new Monster(185, 2, 875, 895, 3620, 3180, 1305, 205458, 308187, 1182960, 1572, 156, 8070081, -3);
					case 10:
						return new Monster(200, 2, 950, 970, 3920, 3480, 1410, 240516, 360774, 1398960, 1700, 164, 11412835, 2051);
						
					default: return null;
				}
				
			case 9: # The pyramids of madness
				switch ($stage) {
					case 1:
						return new Monster(152, 1, 2880, 1000, 975, 2600, 750, 59534, 89590, 1989000, 6460, 136, 3467701, -1);
					case 2:
						return new Monster(156, 2, 730, 750, 3040, 2600, 1090, 145485, 218380, 816400, 1326, 125, 3868959, -2);
					case 3:
						return new Monster(160, 3, 770, 3040, 760, 2760, 1125, 82960, 124440, 1777440, 3400, 99, 4307201, -1);
					case 4:
						return new Monster(162, 1, 3080, 1075, 1050, 2800, 800, 67980, 101970, 2282000, 6885, 37, 4541147, -5);
					case 5:
						return new Monster(166, 2, 780, 800, 3240, 2800, 1165, 164775, 247325, 935200, 1411, 129, 5040468, -2);
					case 6:
						return new Monster(174, 1, 3320, 1165, 1140, 3040, 860, 78588, 117882, 2660000, 7395, 138, 6175189, 2004);
					case 7:
						return new Monster(176, 3, 850, 3360, 840, 3080, 1245, 100763, 150976, 2180640, 3740, 90, 6489101, 8);
					case 8:
						return new Monster(178, 3, 860, 3400, 850, 3120, 1260, 102982, 154473, 2233920, 3782, 42, 6816906, 9);
					case 9:
						return new Monster(190, 2, 900, 920, 3720, 3280, 1340, 216713, 325256, 1252960, 1615, 74, 9081081, -2);
						
					default: return null;
				}
				
			case 10: # Black skull fortress
				switch ($stage) {
					case 1:
						return new Monster(205, 3, 995, 3940, 985, 3660, 1450, 137460, 206190, 3015840, 4356, 101, 12751538, 24);
					case 2:
						return new Monster(210, 1, 4040, 1420, 1395, 3760, 1010, 115425, 173340, 3966800, 8925, 115, 14222021, 24);
					case 3:
						return new Monster(215, 1, 4140, 1455, 1430, 3860, 1030, 121180, 181770, 4168800, 9137, 159, 15824529, 13);
					case 4:
						return new Monster(220, 1, 4240, 1490, 1465, 3960, 1050, 127075, 190400, 4375800, 9350, 21, 17581974, -4);
					case 5:
						return new Monster(225, 3, 1095, 4340, 1085, 4060, 1590, 166170, 249255, 3670240, 4781, 61, 19491852, -1);
					case 6:
						return new Monster(230, 3, 1120, 4440, 1110, 4160, 1615, 173995, 260770, 3843840, 4887, 163, 21576743, -1);
					case 7:
						return new Monster(235, 2, 1125, 1145, 4620, 4180, 1655, 332897, 499114, 1972960, 1997, 161, 23839326, -1);
					case 8:
						return new Monster(240, 1, 4640, 1630, 1605, 4360, 1130, 151590, 227385, 5253800, 10200, 159, 26302843, 13);
					case 9:
						return new Monster(245, 1, 4740, 1665, 1640, 4460, 1150, 158175, 237025, 5485800, 10412, 158, 28966329, -1);
					case 10:
						return new Monster(250, 1, 4840, 1700, 1675, 4560, 1170, 164900, 247350, 5722800, 10625, 165, 31862139, 10);
						
					default: return null;
				}
				
			case 11: # Circus of terror
				switch ($stage) {
					case 1:
						return new Monster(255, 1, 4940, 1735, 1710, 4660, 1190, 171270, 257400, 5964800, 10837, 173, 34985806, 20);
					case 2:
						return new Monster(260, 3, 1270, 5040, 1260, 4760, 1835, 223210, 334815, 4969440, 5525, 174, 38369989, 7);
					case 3:
						return new Monster(265, 1, 5140, 1805, 1780, 4860, 1230, 185400, 278100, 6463800, 11262, 175, 42016588, 12);
					case 4:
						return new Monster(270, 1, 5240, 1840, 1815, 4960, 1250, 192675, 288750, 6720800, 11475, 176, 45958126, 6);
					case 5:
						return new Monster(275, 2, 1325, 1345, 5420, 4980, 1935, 456663, 685266, 2748960, 2337, 177, 50191950, -1);
					case 6:
						return new Monster(280, 3, 1370, 5440, 1360, 5160, 1975, 259420, 389130, 5799840, 5950, 178, 54764133, -4);
					case 7:
						return new Monster(285, 1, 5540, 1945, 1920, 5260, 1310, 214785, 322455, 7521800, 12112, 179, 59666036, 20);
					case 8:
						return new Monster(290, 3, 1420, 5640, 1410, 5360, 2045, 278545, 417535, 6239040, 6162, 180, 64942539, 29);
					case 9:
						return new Monster(295, 2, 1425, 1445, 5820, 5380, 2075, 525866, 789382, 3184960, 2507, 181, 70595045, 6);
					case 10:
						return new Monster(300, 1, 5840, 2050, 2025, 5560, 1370, 238680, 358020, 8367800, 12750, 182, 76669139, -1);
						
					default: return null;
				}
				
			case 12: # Hell
				switch ($stage) {
					case 1:
						return new Monster(305, 2, 1475, 1495, 6020, 5580, 2145, 662599, 843597, 3414960, 2592, 183, 83158305, -1);
					case 2:
						return new Monster(310, 2, 1500, 1520, 6120, 5680, 2180, 681124, 971686, 3532960, 2635, 184, 90125436, -1);
					case 3:
						return new Monster(315, 1, 6140, 2155, 2130, 5860, 1430, 283220, 394830, 9258800, 13387, 185, 97556858, -1);
					case 4:
						return new Monster(320, 3, 1570, 6240, 1560, 5960, 2255, 370000, 560000, 7652640, 6800, 186, 105514978, -5);
					case 5:
						return new Monster(325, 2, 1575, 1595, 6420, 5980, 2285, 699142, 1008713, 3898960, 2762, 187, 113997992, -1);
					case 6:
						return new Monster(330, 1, 6440, 2260, 2235, 6160, 1490, 318960, 454085, 10194800, 14025, 188, 123067419, 30);
					case 7:
						return new Monster(335, 3, 1645, 6540, 1635, 6260, 2360, 472695, 599370, 8413440, 7118, 189, 132712488, -1);
					case 8:
						return new Monster(340, 1, 6640, 2330, 2305, 6360, 1530, 347230, 490845, 10843800, 14450, 190, 143018630, -5);
					case 9:
						return new Monster(345, 1, 6740, 2365, 2340, 6460, 1150, 366575, 524525, 11175800, 14662, 191, 153964246, 53);
					case 10:
						return new Monster(350, 1, 6840, 2400, 2375, 6560, 1570, 376060, 579090, 11512800, 14875, 192, 165631756, 51);
						
					default: return null;
				}
			
			case 13: # Dragon's Hoard (istemci 22) — canavarlar 1130-1139
				return self::getUpperTierDungeonMonster($dung, $stage);

			case 14: # House of Horrors (istemci 23) — canavarlar 1140-1149
				# NOT: eski yorum "The 3rd league of superheroses" diyordu, kopya
				# hatasiydi; `getDungeonsLevel()` bu yuvayi zaten "House of horrors"
				# olarak etiketliyor (sf/account.php) ve istemci basligi da oyle.
				return self::getUpperTierDungeonMonster($dung, $stage);

			case 15: # 13th floor
				switch ($stage) {
					case 1:
						return new Monster(355, 1, 7570, 2655, 2630, 7290, 1716, 415356, 608792, 12976200, 15087, 243, 178017293, -1);
					case 2:
						return new Monster(360, 2, 1970, 1990, 8000, 7560, 2838, 991901, 1563252, 5458320, 3060, 244, 191202824, 1003);
					case 3:
						return new Monster(365, 1, 8290, 2908, 2882, 8010, 1860, 461680, 677520, 14658300, 15512, 245, 205171015, -1);
					case 4:
						return new Monster(370, 2, 2160, 2180, 8760, 8320, 3104, 1192764, 1889146, 6173440, 3145, 246, 220033230, 1008);
					case 5:
						return new Monster(375, 1, 9340, 3275, 3250, 9060, 2070, 576850, 795275, 17032800, 15937, 247, 235758967, 0);
					case 6:
						return new Monster(380, 3, 2682, 10690, 2672, 10410, 3812, 991220, 1436830, 15864840, 8075, 248, 252458197, 2056);
					case 7:
						return new Monster(385, 2, 2888, 2908, 11670, 11230, 4122, 1675904, 2663856, 8669560, 3272, 249, 270120546, 1056);
					case 8:
						return new Monster(390, 1, 12540, 4395, 4370, 12260, 2710, 865150, 1357725, 23968300, 16575, 250, 288853442, 55);
					case 9:
						return new Monster(395, 1, 13540, 4724, 4720, 13260, 2910, 1047635, 1490775, 26254800, 16787, 251, 308630400, 11);
					case 10:
						return new Monster(400, 1, 16840, 5900, 5875, 16540, 3570, 1316640, 1974960, 33162700, 17000, 252, 329599075, 22);
						
					default: return null;
				}
			
			case 16: # The 3rd League of Superheroes (istemci 24) — canavarlar 1150-1159
				return self::getUpperTierDungeonMonster($dung, $stage);

			case 17: # Time-honored school of magic
				switch($stage) {
					case 1:
						return new Monster(250, 3, 1400, 11000, 1400, 35000, 4500, 673812, 979890, 62500000, 1, 1100, 31862139, -1);
					case 2:
						return new Monster(257, 1, 9722, 2404, 2426, 43730, 4764, 924350, 1202628, 79681528, 1, 1101, 36305620, 0);
					case 3:
						return new Monster(265, 3, 1550, 11290, 1560, 44000, 4800, 733370, 1065590, 68425000, 1, 1102, 42016588, -1);
					case 4:
						return new Monster(272, 3, 1965, 12320, 1980, 46000, 5940, 821178, 1193544, 73970000, 1, 1103, 47615630, -1);
					case 5:
						return new Monster(280, 2, 3869, 3865, 12249, 49255, 7662, 1696625, 2078825, 39995056, 1, 1104, 54764113, 1003);
					case 6:
						return new Monster(287, 3, 4465, 12440, 4430, 54100, 7960, 875235, 1271145, 94220000, 1, 1105, 61727510, -1);
					case 7:
						return new Monster(295, 3, 3910, 12980, 3850, 54500, 7970, 937878, 1363950, 96325000, 1, 1106, 70595045, -1);
					case 8:
						return new Monster(302, 1, 14874, 3132, 1986, 58295, 8022, 1660608, 2160576, 138640080, 1, 1107, 79213665, -1);
					case 9:
						return new Monster(310, 1, 14470, 5540, 5569, 70050, 10197, 1659408, 2157520, 174284400, 1, 1108, 90125436, 0);
					case 10:
						return new Monster(317, 2, 5911, 4338, 12174, 70050, 8540, 1909824, 2338560, 71282872, 1, 1109, 100672054, 1007);
						
					default: return null;
				}
			
			case 18: # Hemorridor
				switch ($stage) {
					case 1:
						return new Monster(222, 1, 90000, 2000, 2000, 74000, 5000, 150000, 270000, 80000000 , 1, 1320, 18327374, 0);
					case 2:
						return new Monster(244, 1, 100000, 2500, 2500, 84000, 6000, 210000, 300000, 100000000 , 1, 1321, 28420280, 0);
					case 3:
						return new Monster(266, 2, 3000, 3000, 120000, 100000, 7200, 920000, 1400000, 120000000 , 1, 1322, 42784003, 0);
					case 4:
						return new Monster(288, 1, 3500, 140000, 3500, 120000, 8600, 340000, 500000, 144000000 , 1, 1323, 62790319, 0);
					case 5:
						return new Monster(333, 3, 4000, 4000, 160000, 144000, 10300, 400000, 550000, 172000000 , 1, 1324, 128778486, 0);
					case 6:
						return new Monster(366, 2, 4500, 4500, 275000, 172000, 12400, 2000000, 3500000, 206000000 , 1, 1325, 208088681, 0);
					case 7:
						return new Monster(399, 3, 5000, 5000, 240000, 240000, 15000, 1800000, 3200000, 248000000 , 1, 1326, 63853128, 0);
					case 8:
						return new Monster(305, 2, 3163, 3163, 15023, 58878, 8102, 2300000, 3200000, 36033336 , 1, 1327, 83158305, 0);
					case 9:
						return new Monster(319, 1, 14904, 5706, 5736, 72152, 10503, 2500000, 4000000, 115443200 , 1, 1328, 103875282, 0);
					case 10:
						return new Monster(333, 3, 6207, 12783, 6207, 73553, 8967, 6900000, 8600000, 98266808 , 1, 1329, 128778486, 0);
						
					default: return null;
				}
			
			case 19: # Easteros
				switch ($stage) {
					case 1:
						return new Monster(310, 1, 6400, 2120, 2095, 5760, 1410, 150000, 270000, 8956800, 1, 600, 91000000, 0);
					case 2:
						return new Monster(320, 1, 6240, 2190, 2165, 5960, 1450, 210000, 300000, 9565800, 1, 601, 106000000, 0);
					case 3:
						return new Monster(330, 2, 3200, 3240, 13040, 12160, 4640, 920000, 1400000, 8049920, 1, 602, 123000000, 0);
					case 4:
						return new Monster(340, 1, 13280, 4660, 4610, 12720, 3060, 340000, 500000, 21687600, 1, 603, 143000000, 0);
					case 5:
						return new Monster(350, 1, 13680, 4800, 4750, 13120, 3140, 400000, 550000, 23025600, 1, 604, 165000000, 0);
					case 6:
						return new Monster(360, 2, 5910, 5970, 24000, 22680, 8514, 2000000, 3500000, 16374960, 1, 605, 191000000, 0);
					case 7:
						return new Monster(370, 3, 6540, 26040, 6510, 25200, 9327, 1800000, 3200000, 37396800, 1, 606, 220000000, 0);
					case 8:
						return new Monster(380, 1, 32070, 11244, 11166, 31230, 7020, 2300000, 3200000, 59493152, 1, 607, 252000000, 0);
					case 9:
						return new Monster(390, 1, 50160, 17580, 17480, 49040, 10840, 2500000, 4000000, 95873200, 1, 608, 289000000, 0);
					case 10:
						return new Monster(400, 2, 16800, 16800, 67680, 65920, 23840, 6900000, 8600000, 52867840, 1, 609, 300000000, 0);
					default: return null;
				}
				
			case 20: # Dojo of Childhood Heroes (istemci 25) — canavarlar 1160-1169
				return self::getUpperTierDungeonMonster($dung, $stage);

			case 21: # Tavern of the Dark Doppelgangers (istemci 21) — canavarlar 1120-1129
				return self::getUpperTierDungeonMonster($dung, $stage);

			case 22: # City of intrigues
				switch ($stage) {
					case 1:
						return new Monster(410, 1, 64000, 21200, 20950, 57600, 14100, 3100000, 4400000, 89568000, 1, 610, 300000000, 0);
					case 2:
						return new Monster(420, 2, 62400, 21900, 21650, 59600, 14500, 7200000, 9000000, 36058000, 1, 611, 300000000, 0);
					case 3:
						return new Monster(430, 1, 32000, 32400, 130400, 121600, 46400, 3700000, 5800000, 95033067, 1, 612, 300000000, 0);
					case 4:
						return new Monster(440, 3, 132800, 46600, 46100, 127200, 30600, 5000000, 7600000, 80876000, 1, 613, 300000000, 0);
					case 5:
						return new Monster(450, 1, 136800, 48000, 47500, 131200, 31400, 4000000, 6100000, 126256000, 1, 614, 300000000, 0);
					case 6:
						return new Monster(460, 1, 59100, 59700, 240000, 226800, 85140, 4300000, 6400000, 132583200, 1, 615, 300000000, 0);
					case 7:
						return new Monster(470, 2, 65400, 260400, 65100, 252000, 93270, 8500000, 10500000, 55084000, 1, 616, 300000000, 0);
					case 8:
						return new Monster(480, 2, 320700, 112440, 111660, 312300, 70200, 9000000, 11500000, 67331520, 1, 617, 300000000, 0);
					case 9:
						return new Monster(490, 1, 501600, 175800, 174480, 490400, 108400, 4800000, 7000000, 177732000, 1, 618, 300000000, 0);
					case 10:
						return new Monster(500, 3, 168000, 168000, 676800, 659200, 238400, 5000000, 9000000, 148226133, 1, 619, 300000000, 0);
						
					default: return null;
				}
				
			case 23: # School of magic express
				switch ($stage) {
					case 1:
						return new Monster(325, 2, 3221, 3221, 16577, 61790, 8964, 2666064, 3262944, 64459324, 1, 1110, 113997992, 1010);
					case 2:
						return new Monster(332, 2, 6128, 6057, 17028, 76695, 10905, 2798029, 3424733, 83003160, 1, 1111, 126854805, 1008);
					case 3:
						return new Monster(340, 2, 5151, 5237, 18553, 79880, 12130, 3121792, 3823360, 90152560, 1, 1112, 143018630, 1002);
					case 4:
						return new Monster(347, 3, 5875, 20170, 5870, 72300, 9320, 1715300, 2490212, 168640000, 1, 1113, 158537364, 0);
					case 5:
						return new Monster(355, 2, 5650, 5744, 19876, 86520, 12519, 3490928, 4274200, 104723808, 1, 1114, 178017293, 1003);
					case 6:
						return new Monster(362, 1, 19163, 9228, 9077, 96410, 13359, 2564946, 3335580, 306222272, 1, 1115, 196694080, -1);
					case 7:
						return new Monster(370, 2, 7773, 7772, 19358, 91315, 13191, 3544816, 4338576, 116878632, 1, 1116, 220033230, 1004);
					case 8:
						return new Monster(377, 2, 5774, 5775, 24520, 96430, 13751, 4574845, 5600199, 125754360, 1, 1117, 242313317, 1009);
					case 9:
						return new Monster(385, 3, 12400, 29300, 12600, 130350, 18640, 2763933, 4012539, 379430016, 1, 1118, 270120546, -1);
					case 10:
						return new Monster(400, 2, 8447, 8378, 30585, 126470, 18375, 6053761, 7411957, 190324704, 1, 1119, 300000000, 1051);	
						
					default: return null;
				}
				
			case 24: # Nordic gods
				switch ($stage) {
					case 1:
						return new Monster(210, 1, 8000, 2000, 2000, 36000, 4000, 150000, 270000, 43560000 , 1, 1400, 14222021, 0);
					case 2:
						return new Monster(240, 2, 10965, 1762, 12000, 40500, 5000, 210000, 300000, 55687500 , 1, 1401, 26302843, 0);
					case 3:
						return new Monster(270, 2, 4000, 4000, 11500, 51000, 7500, 920000, 1400000, 31416000 , 1, 1402, 45958126, 0);
					case 4:
						return new Monster(305, 1, 15000, 3500, 3500, 58500, 8000, 340000, 500000, 101351256 , 1, 1403, 83158305, 0);
					case 5:
						return new Monster(330, 1, 12500, 6000, 6000, 73500, 9000, 400000, 550000, 137445008 , 1, 1404, 123067419, 0);
					case 6:
						return new Monster(360, 3, 6500, 18500, 6500, 83500, 11500, 2000000, 3500000, 135938000 , 1, 1405, 191202824, 0);
					case 7:
						return new Monster(390, 1, 22500, 6500, 6500, 81500, 10500, 1800000, 3200000, 143440000 , 1, 1406, 288853442, 0);
					case 8:
						return new Monster(420, 3, 10500, 22500, 10500, 112500, 15500, 2300000, 3200000, 212850000 , 1, 1407, 300000000, 0);
					case 9:
						return new Monster(455, 1, 29500, 7000, 7000, 115000, 16000, 2500000, 4000000, 235290000 , 1, 1408, 300000000, 0);
					case 10:
						return new Monster(500, 1, 38500, 10500, 10500, 158000, 23000, 6900000, 8600000, 354552000 , 1, 1409, 300000000, 0);
					default: return null;
				}
				
			case 25: # Ash Mountain (istemci 29) — VEKİL set 1200-1209 (bkz. tablo notu)
				return self::getUpperTierDungeonMonster($dung, $stage);

			case 26: # Playa HQ (istemci 30) — VEKİL set 253-262 (bkz. tablo notu)
				return self::getUpperTierDungeonMonster($dung, $stage);

			case 27: # Mount olympus
				switch ($stage) {
					 case 1:
                         return new Monster(210, 2, 2000, 2000, 8000, 80000, 4000, 150000, 270000, 52800000 , 1, 1410, 14222021, 0);
                     case 2:
                         return new Monster(240, 1, 12000, 4000, 4000, 100000, 5000, 210000, 300000, 187500000 , 1, 1411, 26302843, 0);
                     case 3:
                         return new Monster(270, 3, 6000, 16000, 6000, 120000, 6000, 920000, 1400000, 201600000 , 1, 1412, 45958126, 0);
                     case 4:
                         return new Monster(305, 2, 8000, 8000, 20000, 140000, 7000, 340000, 500000, 132300000 , 1, 1413, 83158305, 0);
                     case 5:
                         return new Monster(330, 2, 10000, 10000, 24000, 160000, 8000, 400000, 550000, 163200000 , 1, 1414, 123067419, 0);
                     case 6:
                         return new Monster(360, 1, 28000, 12000, 12000, 180000, 10000, 2000000, 3500000, 499500000 , 1, 1415, 191202824, 0);
                     case 7:
                         return new Monster(390, 1, 32000, 14000, 14000, 200000, 11000, 1800000, 3200000, 600000000 , 1, 1416, 288853442, 0);
                     case 8:
                         return new Monster(420, 3, 16000, 36000, 16000, 220000, 12000, 2300000, 3200000, 567600000 , 1, 1417, 300000000, 0);
                     case 9:
                         return new Monster(455, 3, 28000, 40000, 28000, 250000, 13000, 2500000, 4000000, 697500032 , 1, 1418, 300000000, 0);
                     case 10:
                         return new Monster(500, 2, 33333, 33333, 44444, 300000, 15000, 6900000, 8600000, 459000000 , 1, 1419, 300000000, 0);
						 
						default: return null;
				}
				
			case 28: # Monster Grotto (istemci 26) — canavarlar 1170-1179
				return self::getUpperTierDungeonMonster($dung, $stage);

		}
		
		return null;
	}
	
	public static function getShadowMonster($dung, $stage) {
		$monster = self::getDungeonMonster($dung, $stage);
		if ($monster === null) return null;
		$monster->buff();
		return $monster;
	}

	public static function getTwisterMonster($stage) {
		$monster_ids = [1, 493, 813, 899, 565, 489, 210, 589, 45, 455, 860, 533, 800, 2, 6, 186, 540, 180, 510, 250, 562, 451, 847, 407, 522, 84, 538, 53, 887, 510, 860, 801, 101, 475, 61, 46, 17, 49, 569, 883, 425, 510, 29, 518, 544, 491, 225, 472, 505, 505, 894, 555, 198, 811, 840, 202, 139, 73, 840, 542, 213, 518, 13, 861, 29, 812, 94, 477, 492, 470, 801, 155, 548, 857, 458, 143, 53, 479, 204, 498, 540, 241, 165, 223, 148, 899, 816, 414, 863, 421, 890, 203, 831, 99, 234, 425, 599, 214, 434, 124, 1, 891, 505, 1, 523, 448, 598, 251, 62, 125, 519, 548, 416, 862, 204, 488, 114, 836, 588, 229, 24, 28, 559, 848, 119, 494, 597, 806, 852, 897, 212, 17, 197, 881, 874, 542, 196, 579, 548, 860, 570, 248, 524, 873, 196, 514, 59, 415, 148, 105, 475, 170, 845, 233, 200, 551, 847, 41, 402, 31, 17, 829, 63, 864, 897, 481, 471, 810, 516, 431, 817, 503, 860, 428, 409, 538, 199, 529, 461, 581, 513, 491, 534, 211, 847, 581, 17, 160, 516, 207, 510, 112, 83, 426, 515, 852, 834, 460, 806, 166, 1, 35, 425, 38, 436, 182, 885, 235, 193, 416, 199, 825, 596, 146, 163, 482, 564, 495, 881, 502, 442, 472, 801, 201, 860, 1, 193, 461, 415, 542, 533, 582, 74, 223, 599, 599, 548, 888, 202, 247, 52, 212, 573, 829, 868, 595, 554, 513, 96, 812, 231, 49, 528, 836, 452, 139, 845, 899, 197, 25, 800, 3, 94, 212, 864, 472, 879, 543, 438, 837, 899, 404, 594, 43, 459, 14, 599, 75, 138, 808, 168, 127, 876, 418, 821, 470, 834, 526, 543, 66, 199, 488, 171, 468, 841, 828, 580, 545, 423, 229, 443, 225, 225, 564, 540, 121, 410, 486, 852, 530, 190, 222, 98, 801, 113, 445, 451, 452, 427, 421, 532, 468, 209, 508, 486, 191, 839, 567, 833, 844, 893, 199, 252, 521, 227, 222, 17, 90, 176, 224, 433, 534, 30, 536, 251, 501, 67, 79, 554, 895, 447, 438, 861, 532, 70, 894, 869, 567, 855, 448, 505, 578, 481, 3, 103, 597, 171, 558, 139, 25, 868, 562, 862, 577, 199, 183, 199, 453, 436, 1, 1, 1, 1, 1, 1, 1, 1, 2, 3, 50, 535, 161, 800, 8, 543, 65, 864, 842, 184, 830, 195, 891, 104, 130, 117, 8, 535, 588, 809, 241, 13, 807, 576, 897, 202, 106, 232, 820, 868, 247, 887, 459, 444, 31, 466, 580, 243, 102, 885, 817, 465, 571, 897, 541, 75, 166, 590, 864, 252, 46, 5, 464, 888, 248, 195, 521, 72, 36, 164, 2, 10, 33, 442, 169, 582, 415, 843, 511, 873, 203, 853, 584, 132, 566, 192, 233, 31, 868, 894, 64, 3, 67, 891, 818, 64, 522, 131, 465, 804, 573, 845, 828, 221, 502, 171, 894, 32, 243, 416, 518, 11, 19, 184, 185, 444, 124, 210, 842, 207, 802, 403, 885, 76, 199, 859, 895, 87, 7, 190, 892, 146, 11, 837, 558, 595, 881, 201, 840, 828, 82, 185, 506, 12, 855, 813, 14, 181, 182, 453, 12, 171, 51, 201, 548, 459, 213, 445, 7, 195, 412, 553, 218, 90, 194, 197, 475, 196, 489, 485, 169, 403, 458, 511, 519, 11, 31, 404, 425, 410, 48, 46, 823, 17, 445, 898, 873, 251, 441, 413, 57, 536, 510, 43, 427, 248, 578, 252, 417, 883, 470, 804, 491, 433, 844, 218, 188, 569, 404, 411, 455, 212, 227, 93, 242, 223, 14, 818, 489, 178, 881, 52, 819, 870, 147, 846, 599, 129, 496, 3, 25, 474, 410, 873, 208, 121, 234, 899, 434, 452, 454, 198, 240, 410, 424, 551, 838, 498, 564, 1, 25, 429, 593, 563, 416, 137, 857, 445, 436, 173, 462, 187, 544, 445, 212, 871, 553, 531, 867, 92, 506, 240, 478, 527, 810, 463, 815, 201, 221, 573, 499, 458, 566, 425, 898, 175, 472, 513, 168, 433, 191, 198, 420, 599, 877, 546, 208, 242, 468, 803, 878, 809, 478, 219, 835, 15, 67, 2, 7, 456, 436, 862, 597, 810, 805, 230, 55, 829, 447, 30, 541, 505, 803, 182, 46, 65, 848, 238, 244, 888, 883, 123, 234, 24, 233, 211, 144, 521, 897, 168, 559, 471, 187, 563, 223, 868, 843, 134, 239, 505, 461, 489, 234, 819, 825, 448, 128, 409, 78, 520, 239, 241, 250, 402, 898, 428, 884, 210, 40, 2, 6, 485, 416, 591, 513, 519, 412, 235, 185, 830, 39, 870, 236, 424, 108, 847, 481, 898, 132, 34, 524, 552, 76, 212, 529, 175, 238, 428, 411, 212, 860, 107, 548, 443, 196, 827, 494, 227, 530, 472, 565, 532, 572, 449, 535, 20, 824, 469, 177, 243, 593, 413, 7, 579, 412, 425, 418, 227, 211, 223, 575, 434, 123, 833, 187, 194, 524, 198, 477, 815, 428, 827, 228, 548, 593, 4, 498, 149, 541, 180, 247, 28, 217, 884, 5, 457, 408, 476, 836, 427, 1, 576, 190, 416, 898, 562, 529, 476, 425, 54, 535, 810, 5, 537, 840, 120, 434, 885, 28, 516, 553, 531, 522, 422, 231, 252, 436, 164, 1, 1, 1, 1, 1, 1, 1, 1, 1, 6, 183, 199, 829, 3, 40, 402, 200, 558, 417, 181, 207, 220, 851, 573, 503, 510, 39, 230, 853, 150, 880, 103, 91, 582, 828, 417, 554, 587, 198, 511, 843, 889, 438, 417, 85, 565, 811, 822, 533, 855, 26, 590, 582, 896, 402, 481, 15, 890, 561, 852, 236, 12, 559, 805, 825, 241, 211, 402, 227, 2, 3, 53, 148, 410, 54, 893, 92, 485, 66, 542, 433, 487, 846, 832, 599, 206, 570, 64, 552, 804, 164, 5, 424, 809, 76, 175, 167, 515, 534, 40, 573, 409, 198, 595, 10, 125, 814, 118, 832, 96, 72, 68, 41, 208, 216, 403, 556, 467, 404, 408, 11, 23, 867, 496, 210, 476, 802, 493, 25, 234, 844, 824, 68, 228];
		$monster_id = $stage;
		$monsterID = $monster_ids[$monster_id];
		
		switch($stage) {
			case 1:
				return new Monster(100, 1, 1840, 610, 585, 2179, 490, 31440, 55020, 1100395, 1, $monsterID, 65368, 50, 0);
			case 2:
				return new Monster(105, 2, 480, 500, 2040, 1680, 715, 10176, 17808, 356160, 1, $monsterID, 78646, 50, 0);
			case 3:
				return new Monster(110, 3, 520, 2040, 510, 1848, 750, 23443, 41026, 820512, 1, $monsterID, 94079, 50, 0);
			case 4:
				return new Monster(115, 3, 550, 2160, 540, 1974, 795, 26170, 45797, 915936, 1, $monsterID, 111819, 50, 0);
			case 5:
				return new Monster(120, 2, 550, 570, 2320, 1974, 820, 13649, 23885, 477708, 1, $monsterID, 132262, 50, 0);
			case 6:
				return new Monster(125, 3, 600, 2360, 590, 2184, 870, 31450, 55037, 1100736, 1, $monsterID, 155508, 50, 0);
			case 7:
				return new Monster(130, 3, 620, 2440, 610, 2268, 900, 33955, 59422, 1188432, 1, $monsterID, 182146, 50, 0);
			case 8:
				return new Monster(135, 3, 650, 2560, 640, 2394, 945, 37210, 65117, 1302336, 1, $monsterID, 212225, 50, 0);
			case 9:
				return new Monster(140, 2, 650, 670, 2720, 2394, 970, 19289, 33755, 675108, 1, $monsterID, 246371, 50, 0);
			case 10:
				return new Monster(145, 3, 700, 2760, 690, 2604, 1020, 43450, 76037, 1520736, 1, $monsterID, 284763, 50, 0);
			case 11:
				return new Monster(150, 2, 700, 720, 2920, 2604, 1045, 22469, 39320, 786408, 1, $monsterID, 328069, 50, 0);
			case 12:
				return new Monster(152, 2, 710, 730, 2960, 2646, 1060, 23134, 40484, 809676, 1, $monsterID, 346770, 50, 0);
			case 13:
				return new Monster(154, 1, 2920, 1015, 990, 3687, 760, 81641, 142871, 2857425, 1, $monsterID, 366397, 50, 0);
			case 14:
				return new Monster(156, 1, 2960, 1030, 1005, 3742, 770, 83928, 146874, 2937470, 1, $monsterID, 386895, 50, 0);
			case 15:
				return new Monster(158, 1, 3000, 1045, 1020, 3799, 780, 86292, 151010, 3020205, 1, $monsterID, 408294, 50, 0);
			case 16:
				return new Monster(160, 2, 750, 770, 3120, 2814, 1120, 25889, 45305, 906108, 1, $monsterID, 430720, 50, 0);
			case 17:
				return new Monster(162, 1, 3080, 1075, 1050, 3910, 800, 91047, 159333, 3186650, 1, $monsterID, 454114, 50, 0);
			case 18:
				return new Monster(164, 2, 770, 790, 3200, 2898, 1150, 27324, 47817, 956340, 1, $monsterID, 478510, 50, 0);
			case 19:
				return new Monster(166, 1, 3160, 1105, 1080, 4022, 820, 95953, 167919, 3358370, 1, $monsterID, 504046, 50, 0);
			case 20:
				return new Monster(168, 1, 3200, 1120, 1095, 4078, 830, 98455, 172296, 3445910, 1, $monsterID, 530654, 50, 0);
			case 21:
				return new Monster(170, 2, 800, 820, 3320, 3024, 1195, 29549, 51710, 1034208, 1, $monsterID, 558370, 50, 0);
			case 22:
				return new Monster(172, 2, 810, 830, 3360, 3066, 1210, 30310, 53042, 1060836, 1, $monsterID, 587352, 50, 0);
			case 23:
				return new Monster(174, 2, 820, 840, 3400, 3108, 1225, 31080, 54390, 1087800, 1, $monsterID, 617518, 50, 0);
			case 24:
				return new Monster(176, 2, 830, 850, 2440, 3150, 1240, 31860, 55755, 1115100, 1, $monsterID, 648910, 50, 0);
			case 25:
				return new Monster(178, 3, 860, 3400, 850, 3276, 1260, 67018, 117281, 2345616, 1, $monsterID, 681690, 50, 0);
			case 26:
				return new Monster(180, 3, 870, 3440, 860, 3318, 1275, 68635, 120112, 2402232, 1, $monsterID, 715781, 50, 0);
			case 27:
				return new Monster(182, 2, 875, 895, 3620, 3339, 1305, 34916, 61104, 1222074, 1, $monsterID, 751224, 50, 0);
			case 28:
				return new Monster(184, 2, 875, 895, 3620, 3339, 1305, 35298, 61772, 1235430, 1, $monsterID, 788201, 50, 0);
			case 29:
				return new Monster(186, 2, 900, 920, 3720, 3444, 1340, 36802, 64403, 1288056, 1, $monsterID, 826619, 50, 0);
			case 30:
				return new Monster(188, 1, 3640, 1280, 1255, 4692, 930, 126684, 221697, 4433940, 1, $monsterID, 866521, 50, 0);
			case 31:
				return new Monster(190, 1, 3640, 1280, 1255, 4692, 930, 128025, 224043, 4480860, 1, $monsterID, 908108, 50, 0);
			case 32:
				return new Monster(192, 1, 3740, 1315, 1290, 4832, 950, 133225, 233144, 4662880, 1, $monsterID, 951278, 50, 0);
			case 33:
				return new Monster(194, 2, 925, 945, 3820, 3549, 1375, 39546, 69206, 1384110, 1, $monsterID, 996080, 50, 0);
			case 34:
				return new Monster(196, 2, 950, 970, 3920, 3654, 1410, 41134, 71984, 1439676, 1, $monsterID, 1042727, 50, 0);
			case 35:
				return new Monster(198, 2, 950, 970, 3920, 3654, 1410, 41551, 72715, 1454292, 1, $monsterID, 1091110, 50, 0);
			case 36:
				return new Monster(200, 2, 950, 970, 3920, 3654, 1410, 41969, 73445, 1468908, 1, $monsterID, 1141283, 50, 0);
			case 37:
				return new Monster(201, 3, 995, 3940, 985, 3843, 1450, 88718, 155257, 3105144, 1, $monsterID, 1166970, 50, 0);
			case 38:
				return new Monster(202, 3, 995, 3940, 985, 3843, 1450, 89158, 156026, 3120516, 1, $monsterID, 1193476, 50, 0);
			case 39:
				return new Monster(203, 2, 975, 995, 4020, 3759, 1445, 43819, 76684, 1533672, 1, $monsterID, 1219983, 50, 0);
			case 40:
				return new Monster(204, 3, 995, 3940, 985, 3843, 1450, 90036, 157563, 3151260, 1, $monsterID, 1247568, 50, 0);
			case 41:
				return new Monster(205, 3, 995, 3940, 985, 3843, 1450, 90475, 158332, 3166632, 1, $monsterID, 1275153, 50, 0);
			case 42:
				return new Monster(206, 1, 4040, 1420, 1395, 5251, 1010, 155280, 271739, 5434785, 1, $monsterID, 1303614, 50, 0);
			case 43:
				return new Monster(207, 1, 4040, 1420, 1395, 5251, 1010, 156030, 273052, 5461040, 1, $monsterID, 1332282, 50, 0);
			case 44:
				return new Monster(208, 2, 1000, 1020, 4120, 3864, 1480, 46147, 80758, 1615152, 1, $monsterID, 1361870, 50, 0);
			case 45:
				return new Monster(209, 3, 1020, 4040, 1010, 3948, 1485, 94752, 165816, 3316320, 1, $monsterID, 1391459, 50, 0);
			case 46:
				return new Monster(210, 2, 1000, 1020, 4120, 3864, 1480, 46589, 81530, 1630608, 1, $monsterID, 1422202, 50, 0);
			case 47:
				return new Monster(211, 3, 1045, 4140, 1035, 4053, 1520, 98198, 171847, 3436944, 1, $monsterID, 1452944, 50, 0);
			case 48:
				return new Monster(212, 2, 1025, 1045, 4220, 3969, 1515, 48308, 84540, 1690794, 1, $monsterID, 1484667, 50, 0);
			case 49:
				return new Monster(213, 1, 4140, 1455, 1430, 5391, 1030, 164811, 288419, 5768370, 1, $monsterID, 1516609, 50, 0);
			case 50:
				return new Monster(214, 1, 4140, 1455, 1430, 5391, 1030, 165581, 289766, 5795325, 1, $monsterID, 1549531, 50, 0);
			case 51:
				return new Monster(215, 3, 1045, 4140, 1035, 4053, 1520, 100051, 175090, 3501792, 1, $monsterID, 1582452, 50, 0);
			case 52:
				return new Monster(216, 3, 1070, 4240, 1060, 4158, 1555, 103118, 180457, 3609144, 1, $monsterID, 1616659, 50, 0);
			case 53:
				return new Monster(217, 2, 1050, 1070, 4320, 4074, 1550, 50750, 88813, 1776264, 1, $monsterID, 1650866, 50, 0);
			case 54:
				return new Monster(218, 1, 4240, 1490, 1465, 5530, 1050, 173010, 302768, 6055350, 1, $monsterID, 1686118, 50, 0);
			case 55:
				return new Monster(219, 2, 1050, 1070, 4320, 4074, 1550, 51216, 89628, 1792560, 1, $monsterID, 1721610, 50, 0);
			case 56:
				return new Monster(220, 1, 4240, 1490, 1465, 5530, 1050, 174590, 305533, 6110650, 1, $monsterID, 1758197, 50, 0);
			case 57:
				return new Monster(221, 1, 4340, 1525, 1500, 5670, 1070, 179820, 314685, 6293700, 1, $monsterID, 1794784, 50, 0);
			case 58:
				return new Monster(222, 2, 1075, 1095, 4420, 4179, 1585, 53252, 93192, 1863834, 1, $monsterID, 1832737, 50, 0);
			case 59:
				return new Monster(223, 3, 1095, 4340, 1085, 4263, 1590, 109133, 190982, 3819648, 1, $monsterID, 1870690, 50, 0);
			case 60:
				return new Monster(224, 3, 1095, 4340, 1085, 4263, 1590, 109620, 191835, 3836700, 1, $monsterID, 1909807, 50, 0);
			case 61:
				return new Monster(225, 2, 1075, 1095, 4420, 4179, 1585, 53969, 94445, 1888908, 1, $monsterID, 1949185, 50, 0);
			case 62:
				return new Monster(226, 3, 1120, 4440, 1110, 4368, 1625, 113318, 198307, 3966144, 1, $monsterID, 1989727, 50, 0);
			case 63:
				return new Monster(227, 2, 1100, 1120, 4520, 4284, 1620, 55814, 97675, 1953504, 1, $monsterID, 2030270, 50, 0);
			case 64:
				return new Monster(228, 1, 4440, 1560, 1535, 5810, 1090, 190070, 332623, 6652450, 1, $monsterID, 2072325, 50, 0);
			case 65:
				return new Monster(229, 1, 4440, 1560, 1535, 5810, 1090, 190900, 334075, 6681500, 1, $monsterID, 2114381, 50, 0);
			case 66:
				return new Monster(230, 2, 1100, 1120, 4520, 4284, 1620, 56549, 98960, 1979208, 1, $monsterID, 2157674, 50, 0);
			case 67:
				return new Monster(231, 2, 1125, 1145, 4620, 4389, 1655, 58186, 101825, 2036496, 1, $monsterID, 2201243, 50, 0);
			case 68:
				return new Monster(232, 2, 1125, 1145, 4620, 4389, 1655, 58436, 102264, 2045274, 1, $monsterID, 2246109, 50, 0);
			case 69:
				return new Monster(233, 1, 4540, 1595, 1570, 5949, 1110, 198867, 348017, 6960330, 1, $monsterID, 2290975, 50, 0);
			case 70:
				return new Monster(234, 2, 1125, 1145, 4620, 4389, 1655, 58938, 103142, 2062830, 1, $monsterID, 2337454, 50, 0);
			case 71:
				return new Monster(235, 1, 4540, 1595, 1570, 5949, 1110, 200566, 350991, 7019820, 1, $monsterID, 2383932, 50, 0);
			case 72:
				return new Monster(236, 1, 4640, 1630, 1605, 6089, 1130, 206156, 360773, 7215465, 1, $monsterID, 2431784, 50, 0);
			case 73:
				return new Monster(237, 3, 1170, 4640, 1160, 4578, 1695, 124522, 217913, 4358256, 1, $monsterID, 2479935, 50, 0);
			case 74:
				return new Monster(238, 3, 1170, 4640, 1160, 4578, 1695, 125045, 218828, 4376568, 1, $monsterID, 2529460, 50, 0);
			case 75:
				return new Monster(239, 3, 1170, 4640, 1160, 4578, 1695, 125568, 219744, 4394880, 1, $monsterID, 2578984, 50, 0);
			case 76:
				return new Monster(240, 1, 4640, 1630, 1605, 6089, 1130, 209636, 366862, 7337245, 1, $monsterID, 2630284, 50, 0);
			case 77:
				return new Monster(241, 2, 1175, 1195, 4820, 4599, 1725, 63598, 111296, 2225916, 1, $monsterID, 2681584, 50, 0);
			case 78:
				return new Monster(242, 1, 4740, 1665, 1640, 6229, 1150, 216235, 378412, 7568235, 1, $monsterID, 2734341, 50, 0);
			case 79:
				return new Monster(243, 3, 1195, 4740, 1185, 4683, 1730, 130589, 228530, 4570608, 1, $monsterID, 2787423, 50, 0);
			case 80:
				return new Monster(244, 2, 1175, 1195, 4820, 4599, 1725, 64386, 112676, 2253510, 1, $monsterID, 2842028, 50, 0);
			case 81:
				return new Monster(245, 3, 1195, 4740, 1185, 4683, 1730, 131659, 230404, 4608072, 1, $monsterID, 2896632, 50, 0);
			case 82:
				return new Monster(246, 2, 1200, 1220, 4920, 4704, 1760, 66394, 116189, 2323776, 1, $monsterID, 2953122, 50, 0);
			case 83:
				return new Monster(247, 1, 4840, 1700, 1675, 6368, 1170, 225609, 394816, 7896320, 1, $monsterID, 3009611, 50, 0);
			case 84:
				return new Monster(248, 2, 1200, 1220, 4920, 4704, 1760, 66931, 117130, 2342592, 1, $monsterID, 3067713, 50, 0);
			case 85:
				return new Monster(249, 2, 1200, 1220, 4920, 4704, 1760, 67200, 117600, 2352000, 1, $monsterID, 3126157, 50, 0);
			case 86:
				return new Monster(250, 2, 1200, 1220, 4920, 4704, 1760, 67469, 118070, 2361408, 1, $monsterID, 3186213, 50, 0);
			case 87:
				return new Monster(250, 3, 1220, 4840, 1210, 4788, 1765, 137347, 240358, 4807152, 1, $monsterID, 3186213, 50, 0);
			case 88:
				return new Monster(251, 1, 4860, 1707, 1682, 6396, 1174, 230256, 402948, 8058960, 1, $monsterID, 3246270, 50, 0);
			case 89:
				return new Monster(252, 1, 4880, 1714, 1689, 6424, 1178, 232182, 406318, 8126360, 1, $monsterID, 3308402, 50, 0);
			case 90:
				return new Monster(252, 2, 1210, 1230, 4960, 4746, 1774, 68614, 120074, 2401476, 1, $monsterID, 3308402, 50, 0);
			case 91:
				return new Monster(252, 1, 4880, 1714, 1689, 6424, 1178, 232182, 406318, 8126360, 1, $monsterID, 3308402, 50, 0);
			case 92:
				return new Monster(253, 2, 1215, 1235, 4980, 4767, 1781, 69190, 121082, 2421636, 1, $monsterID, 3370535, 50, 0);
			case 93:
				return new Monster(254, 1, 4920, 1728, 1703, 6480, 1186, 236057, 413100, 8262000, 1, $monsterID, 3434372, 50, 0);
			case 94:
				return new Monster(254, 1, 4920, 1728, 1703, 6480, 1186, 236057, 413100, 8262000, 1, $monsterID, 3434372, 50, 0);
			case 95:
				return new Monster(254, 3, 1240, 4920, 1230, 4872, 1793, 141984, 248472, 4969440, 1, $monsterID, 3434372, 50, 0);
			case 96:
				return new Monster(255, 1, 4940, 1735, 1710, 6508, 1190, 238007, 416512, 8330240, 1, $monsterID, 3498580, 50, 0);
			case 97:
				return new Monster(256, 2, 1230, 1250, 5040, 4830, 1802, 70932, 124131, 2482620, 1, $monsterID, 3564571, 50, 0);
			case 98:
				return new Monster(256, 3, 1250, 4960, 1240, 4914, 1807, 144331, 252580, 5051592, 1, $monsterID, 3564571, 50, 0);
			case 99:
				return new Monster(256, 1, 4960, 1742, 1717, 6535, 1194, 239928, 419874, 8397475, 1, $monsterID, 3564571, 50, 0);
			case 100:
				return new Monster(257, 2, 1235, 1255, 5060, 4851, 1809, 71518, 125156, 2503116, 1, $monsterID, 3630562, 50, 0);
			case 101:
				return new Monster(258, 3, 1273, 5050, 1263, 5005, 1839, 148148, 259259, 5185180, 1, $monsterID, 3698747, 50, 0);
			case 102:
				return new Monster(258, 1, 5100, 1791, 1766, 6724, 1226, 248788, 435379, 8707580, 1, $monsterID, 3698747, 50, 0);
			case 103:
				return new Monster(258, 2, 1277, 1298, 5232, 5018, 1870, 74266, 129966, 2599324, 1, $monsterID, 3698747, 50, 0);
			case 104:
				return new Monster(259, 2, 1295, 1316, 5304, 5088, 1896, 75593, 132288, 2645760, 1, $monsterID, 3766932, 50, 0);
			case 105:
				return new Monster(260, 3, 1334, 5292, 1323, 5248, 1927, 156540, 273946, 5478912, 1, $monsterID, 3836998, 50, 0);
			case 106:
				return new Monster(260, 2, 1325, 1346, 5427, 5209, 1940, 77689, 135955, 2719098, 1, $monsterID, 3836998, 50, 0);
			case 107:
				return new Monster(260, 2, 1338, 1359, 5478, 5258, 1958, 78419, 137234, 2744676, 1, $monsterID, 3836998, 50, 0);
			case 108:
				return new Monster(261, 2, 1355, 1377, 5551, 5330, 1984, 79798, 139646, 2792920, 1, $monsterID, 3907462, 50, 0);
			case 109:
				return new Monster(262, 1, 5537, 1945, 1917, 7307, 1328, 274534, 480435, 9608705, 1, $monsterID, 3979807, 50, 0);
			case 110:
				return new Monster(262, 2, 1386, 1408, 5676, 5452, 2028, 81936, 143388, 2867752, 1, $monsterID, 3979807, 50, 0);
			case 111:
				return new Monster(262, 3, 1421, 5639, 1410, 5594, 2052, 168140, 294244, 5884888, 1, $monsterID, 3979807, 50, 0);
			case 112:
				return new Monster(263, 3, 1439, 5712, 1428, 5668, 2079, 171012, 299270, 5985408, 1, $monsterID, 4052152, 50, 0);
			case 113:
				return new Monster(264, 3, 1458, 5786, 1446, 5742, 2105, 173901, 304326, 6086520, 1, $monsterID, 4126905, 50, 0);
			case 114:
				return new Monster(264, 1, 5837, 2050, 2021, 7705, 1398, 291689, 510456, 10209125, 1, $monsterID, 4126905, 50, 0);
			case 115:
				return new Monster(264, 1, 5888, 2068, 2039, 7773, 1410, 294264, 514961, 10299225, 1, $monsterID, 4126905, 50, 0);
			case 116:
				return new Monster(265, 1, 5962, 2094, 2065, 7873, 1427, 299174, 523555, 10471090, 1, $monsterID, 4201658, 50, 0);
			case 117:
				return new Monster(266, 2, 1498, 1521, 6131, 5897, 2190, 89971, 157450, 3148998, 1, $monsterID, 4278400, 50, 0);
			case 118:
				return new Monster(266, 1, 6089, 2138, 2109, 8041, 1456, 306707, 536737, 10734735, 1, $monsterID, 4278400, 50, 0);
			case 119:
				return new Monster(266, 2, 1523, 1547, 6236, 5998, 2228, 91512, 160147, 3202932, 1, $monsterID, 4278400, 50, 0);
			case 120:
				return new Monster(267, 3, 1566, 6216, 1554, 6174, 2261, 189101, 330926, 6618528, 1, $monsterID, 4355562, 50, 0);
			case 121:
				return new Monster(268, 1, 6292, 2209, 2176, 8314, 1503, 319495, 559117, 11182330, 1, $monsterID, 4434796, 50, 0);
			case 122:
				return new Monster(268, 3, 1598, 6344, 1586, 6302, 2307, 193741, 339048, 6780952, 1, $monsterID, 4434796, 50, 0);
			case 123:
				return new Monster(268, 3, 1611, 6396, 1599, 6355, 2326, 195371, 341899, 6837980, 1, $monsterID, 4434796, 50, 0);
			case 124:
				return new Monster(269, 2, 1606, 1631, 6572, 6327, 2347, 97617, 170829, 3416580, 1, $monsterID, 4514030, 50, 0);
			case 125:
				return new Monster(270, 1, 6550, 2300, 2269, 8658, 1562, 335188, 586580, 11731590, 1, $monsterID, 4595812, 50, 0);
			case 126:
				return new Monster(270, 3, 1663, 6602, 1651, 6563, 2400, 203265, 355715, 7114292, 1, $monsterID, 4595812, 50, 0);
			case 127:
				return new Monster(270, 1, 6655, 2337, 2305, 8797, 1588, 340570, 595997, 11919935, 1, $monsterID, 4595812, 50, 0);
			case 128:
				return new Monster(271, 2, 1670, 1696, 6835, 6586, 2441, 102365, 179139, 3582784, 1, $monsterID, 4677594, 50, 0);
			case 129:
				return new Monster(272, 2, 1690, 1716, 6914, 6664, 2469, 103958, 181927, 3638544, 1, $monsterID, 4761563, 50, 0);
			case 130:
				return new Monster(272, 1, 6864, 2410, 2378, 9077, 1635, 354003, 619505, 12390105, 1, $monsterID, 4761563, 50, 0);
			case 131:
				return new Monster(272, 2, 1716, 1742, 7022, 6767, 2507, 105565, 184739, 3694782, 1, $monsterID, 4761563, 50, 0);
			case 132:
				return new Monster(273, 1, 6996, 2457, 2424, 9255, 1666, 362267, 633968, 12679350, 1, $monsterID, 4845982, 50, 0);
			case 133:
				return new Monster(274, 2, 1756, 1782, 7182, 6927, 2564, 108853, 190493, 3809850, 1, $monsterID, $monsterID2588, 50, 0);
			case 134:
				return new Monster(274, 3, 1796, 7129, 1782, 7092, 2590, 222891, 390060, 7801200, 1, $monsterID, $monsterID2588, 50, 0);
			case 135:
				return new Monster(274, 3, 1809, 7182, 1796, 7144, 2610, 224526, 392920, 7858400, 1, $monsterID, $monsterID2588, 50, 0);
			case 136:
				return new Monster(275, 2, 1802, 1829, 7371, 7112, 2632, 112166, 196291, 3925824, 1, $monsterID, 5019195, 50, 0);
			case 137:
				return new Monster(276, 1, 7343, 2578, 2544, 9719, 1745, 384595, 673041, 13460815, 1, $monsterID, 5108581, 50, 0);
			case 138:
				return new Monster(276, 1, 7397, 2597, 2563, 9789, 1758, 387365, 677888, 13557765, 1, $monsterID, 5108581, 50, 0);
			case 139:
				return new Monster(276, 2, 1849, 1876, 7562, 7298, 2699, 115517, 202155, 4043092, 1, $monsterID, 5108581, 50, 0);
			case 140:
				return new Monster(277, 3, 1897, 7532, 1883, 7497, 2736, 238190, 416833, 8336664, 1, $monsterID, 5197968, 50, 0);
			case 141:
				return new Monster(278, 2, 1889, 1918, 7727, 7461, 2758, 118950, 208162, 4163238, 1, $monsterID, 5289659, 50, 0);
			case 142:
				return new Monster(278, 1, 7668, 2692, 2657, 10154, 1820, 404709, 708242, 14164830, 1, $monsterID, 5289659, 50, 0);
			case 143:
				return new Monster(278, 1, 7722, 2711, 2676, 10225, 1833, 407539, 713194, 14263875, 1, $monsterID, 5289659, 50, 0);
			case 144:
				return new Monster(279, 2, 1937, 1966, 7920, 7650, 2827, 122400, 214200, 4284000, 1, $monsterID, 5381834, 50, 0);
			case 145:
				return new Monster(280, 2, 1957, 1986, 8004, 7734, 2856, 124186, 217325, 4346508, 1, $monsterID, 5476411, 50, 0);
			case 146:
				return new Monster(280, 3, 2000, 7942, 1986, 7911, 2883, 254056, 444598, 8891964, 1, $monsterID, 5476411, 50, 0);
			case 147:
				return new Monster(280, 3, 2014, 7997, 1999, 7964, 2903, 255758, 447577, 8951536, 1, $monsterID, 5476411, 50, 0);
			case 148:
				return new Monster(281, 2, 2005, 2035, 8199, 7925, 2926, 127706, 223485, 4469700, 1, $monsterID, 5570988, 50, 0);
			case 149:
				return new Monster(282, 3, 2056, 8165, 2041, 8135, 2964, 263109, 460441, 9208820, 1, $monsterID, 5668502, 50, 0);
			case 150:
				return new Monster(282, 2, 2040, 2070, 8340, 8064, 2976, 130406, 228211, 4564224, 1, $monsterID, 5668502, 50, 0);
			case 151:
				return new Monster(282, 3, 2084, 8275, 2069, 8245, 3003, 266667, 466667, 9333340, 1, $monsterID, 5668502, 50, 0);
			case 152:
				return new Monster(283, 2, 2075, 2105, 8482, 8204, 3026, 133139, 232994, 4659872, 1, $monsterID, 5766016, 50, 0);
			case 153:
				return new Monster(284, 3, 2127, 8446, 2111, 8418, 3065, 274186, 479826, 9596520, 1, $monsterID, 5866054, 50, 0);
			case 154:
				return new Monster(284, 2, 2110, 2141, 8624, 8343, 3077, 135872, 237776, 4755510, 1, $monsterID, 5866054, 50, 0);
			case 155:
				return new Monster(284, 3, 2155, 8556, 2139, 8528, 3105, 277769, 486096, 9721920, 1, $monsterID, 5866054, 50, 0);
			case 156:
				return new Monster(285, 2, 2145, 2176, 8767, 8485, 3128, 138669, 242671, 4853420, 1, $monsterID, 5966603, 50, 0);
			case 157:
				return new Monster(286, 1, 8729, 3065, 3025, 11576, 2063, 474616, 830578, 16611560, 1, $monsterID, 6069677, 50, 0);
			case 158:
				return new Monster(286, 1, 8785, 3084, 3045, 11650, 2076, 477650, 835888, 16717750, 1, $monsterID, 6069677, 50, 0);
			case 159:
				return new Monster(286, 1, 8840, 3104, 3064, 11723, 2089, 480643, 841125, 16822504, 1, $monsterID, 6069677, 50, 0);
			case 160:
				return new Monster(287, 2, 2216, 2248, 9056, 8770, 3230, 144329, 252576, 5051520, 1, $monsterID, 6172751, 50, 0);
			case 161:
				return new Monster(288, 3, 2270, 9016, 2254, 8993, 3270, 297026, 519795, 10395908, 1, $monsterID, 6279031, 50, 0);
			case 162:
				return new Monster(288, 2, 2252, 2284, 9202, 8913, 3282, 147192, 257586, 5151714, 1, $monsterID, 6279031, 50, 0);
			case 163:
				return new Monster(288, 3, 2298, 9128, 2282, 9106, 3311, 300758, 526327, 10526536, 1, $monsterID, 6279031, 50, 0);
			case 164:
				return new Monster(289, 3, 2321, 9217, 2304, 9196, 3342, 304782, 533368, 10667360, 1, $monsterID, 6385312, 50, 0);
			case 165:
				return new Monster(290, 2, 2310, 2343, 9438, 9148, 3366, 152118, 266207, 5324136, 1, $monsterID, 6494253, 50, 0);
			case 166:
				return new Monster(290, 1, 9362, 3287, 3245, 12426, 2208, 516567, 903992, 18079830, 1, $monsterID, 6494253, 50, 0);
			case 167:
				return new Monster(290, 2, 2338, 2371, 9552, 9259, 3407, 153964, 269437, 5388738, 1, $monsterID, 6494253, 50, 0);
			case 168:
				return new Monster(291, 1, 9509, 3338, 3296, 12621, 2241, 526476, 921333, 18426660, 1, $monsterID, 6603742, 50, 0);
			case 169:
				return new Monster(292, 3, 2417, 9599, 2400, 9582, 3480, 320860, 561505, 11230104, 1, $monsterID, 6715997, 50, 0);
			case 170:
				return new Monster(292, 1, 9656, 3390, 3347, 12819, 2275, 536567, 938992, 18779836, 1, $monsterID, 6715997, 50, 0);
			case 171:
				return new Monster(292, 1, 9713, 3410, 3367, 12895, 2288, 539748, 944559, 18891176, 1, $monsterID, 6715997, 50, 0);
			case 172:
				return new Monster(293, 1, 9804, 3442, 3399, 13019, 2308, 546798, 956897, 19137930, 1, $monsterID, 6828252, 50, 0);
			case 173:
				return new Monster(294, 1, 9896, 3474, 3431, 13143, 2329, 553884, 969296, 19385924, 1, $monsterID, 6943878, 50, 0);
			case 174:
				return new Monster(294, 3, 2506, 9953, 2488, 9939, 3607, 335086, 586401, 11728020, 1, $monsterID, 6943878, 50, 0);
			case 175:
				return new Monster(294, 3, 2520, 10010, 2502, 9996, 3628, 337008, 589764, 11795280, 1, $monsterID, 6943878, 50, 0);
			case 176:
				return new Monster(295, 3, 2543, 10102, 2526, 10091, 3661, 341364, 597387, 11947744, 1, $monsterID, 7059504, 50, 0);
			case 177:
				return new Monster(296, 3, 2567, 10195, 2549, 10185, 3694, 345708, 604989, 12099780, 1, $monsterID, 7178039, 50, 0);
			case 178:
				return new Monster(296, 2, 2545, 2581, 10395, 10093, 3706, 171293, 299762, 5995242, 1, $monsterID, 7178039, 50, 0);
			case 179:
				return new Monster(296, 1, 10310, 3619, 3575, 13698, 2424, 581187, 1017077, 20341530, 1, $monsterID, 7178039, 50, 0);
			case 180:
				return new Monster(297, 1, 10404, 3652, 3607, 13825, 2444, 588550, 1029963, 20599250, 1, $monsterID, 7297158, 50, 0);
			case 181:
				return new Monster(298, 3, 2643, 10498, 2625, 10491, 3803, 358492, 627362, 12547236, 1, $monsterID, 7419187, 50, 0);
			case 182:
				return new Monster(298, 1, 10556, 3706, 3660, 14030, 2479, 599281, 1048743, 20974850, 1, $monsterID, 7419187, 50, 0);
			case 183:
				return new Monster(298, 3, 2672, 10614, 2654, 10607, 3845, 362456, 634299, 12685972, 1, $monsterID, 7419187, 50, 0);
			case 184:
				return new Monster(299, 3, 2696, 10709, 2677, 10704, 3879, 366994, 642240, 12844800, 1, $monsterID, 7541215, 50, 0);
			case 185:
				return new Monster(300, 1, 10804, 3793, 3746, 14365, 2535, 617695, 1080966, 21619324, 1, $monsterID, 7666913, 50, 0);
			case 186:
				return new Monster(300, 1, 10862, 3813, 3767, 14443, 2548, 621049, 1086836, 21736716, 1, $monsterID, 7666913, 50, 0);
			case 187:
				return new Monster(300, 1, 10921, 3834, 3787, 14520, 2562, 624360, 1092630, 21852600, 1, $monsterID, 7666913, 50, 0);
			case 188:
				return new Monster(301, 3, 2773, 11017, 2754, 11015, 3989, 380175, 665306, 13306120, 1, $monsterID, 7792612, 50, 0);
			case 189:
				return new Monster(301, 3, 2788, 11075, 2769, 11073, 4011, 382177, 668809, 13376184, 1, $monsterID, 7792612, 50, 0);
			case 190:
				return new Monster(301, 2, 2764, 2802, 11286, 10973, 4022, 189363, 331385, 6627692, 1, $monsterID, 7792612, 50, 0);
			case 191:
				return new Monster(302, 1, 11231, 3942, 3894, 14937, 2632, 646559, 1131478, 22629556, 1, $monsterID, 7921366, 50, 0);
			case 192:
				return new Monster(302, 1, 11290, 3963, 3915, 15015, 2646, 649935, 1137386, 22747724, 1, $monsterID, 7921366, 50, 0);
			case 193:
				return new Monster(302, 2, 2818, 2856, 11503, 11187, 4099, 193695, 338966, 6779322, 1, $monsterID, 7921366, 50, 0);
			case 194:
				return new Monster(303, 3, 2881, 11446, 2861, 11448, 4144, 397736, 696038, 13920768, 1, $monsterID, 8050735, 50, 0);
			case 195:
				return new Monster(303, 2, 2857, 2896, 11661, 11343, 4155, 197044, 344827, 6896544, 1, $monsterID, 8050735, 50, 0);
			case 196:
				return new Monster(303, 1, 11564, 4059, 4010, 15384, 2709, 668105, 1169184, 23383680, 1, $monsterID, 8050735, 50, 0);
			case 197:
				return new Monster(304, 2, 2896, 2935, 11820, 11501, 4212, 200446, 350781, 7015610, 1, $monsterID, 8183283, 50, 0);
			case 198:
				return new Monster(304, 1, 11722, 4114, 4065, 15595, 2744, 679496, 1189119, 23782376, 1, $monsterID, 8183283, 50, 0);
			case 199:
				return new Monster(304, 2, 2925, 2965, 11940, 11617, 4255, 202468, 354319, 7086370, 1, $monsterID, 8183283, 50, 0);
			case 200:
				return new Monster(305, 1, 11880, 4170, 4120, 15809, 2780, 691079, 1209389, 24187770, 1, $monsterID, 8315830, 50, 0);
			case 201:
				return new Monster(305, 1, 11939, 4191, 4141, 15888, 2794, 694533, 1215432, 24308640, 1, $monsterID, 8315830, 50, 0);
			case 202:
				return new Monster(305, 2, 2980, 3020, 12160, 11836, 4333, 206961, 362182, 7243632, 1, $monsterID, 8315830, 50, 0);
			case 203:
				return new Monster(306, 2, 3004, 3045, 12261, 11936, 4369, 209392, 366435, 7328704, 1, $monsterID, 8452244, 50, 0);
			case 204:
				return new Monster(306, 1, 12158, 4268, 4217, 16181, 2844, 709652, 1241892, 24837836, 1, $monsterID, 8452244, 50, 0);
			case 205:
				return new Monster(306, 1, 12218, 4289, 4237, 16260, 2858, 713117, 1247955, 24959100, 1, $monsterID, 8452244, 50, 0);
			case 206:
				return new Monster(307, 1, 12319, 4324, 4272, 16398, 2880, 721512, 1262646, 25252920, 1, $monsterID, 8588658, 50, 0);
			case 207:
				return new Monster(307, 3, 3115, 12379, 3095, 12389, 4479, 436093, 763162, 15263248, 1, $monsterID, 8588658, 50, 0);
			case 208:
				return new Monster(307, 1, 12438, 4366, 4314, 16556, 2908, 728464, 1274812, 25496240, 1, $monsterID, 8588658, 50, 0);
			case 209:
				return new Monster(308, 1, 12540, 4402, 4349, 16696, 2930, 737009, 1289766, 25795320, 1, $monsterID, 8728404, 50, 0);
			case 210:
				return new Monster(308, 2, 3129, 3171, 12768, 12436, 4549, 219584, 384272, 7685448, 1, $monsterID, 8728404, 50, 0);
			case 211:
				return new Monster(308, 3, 3186, 12660, 3165, 12672, 4581, 447503, 783130, 15662592, 1, $monsterID, 8728404, 50, 0);
			case 212:
				return new Monster(309, 2, 3169, 3212, 12932, 12599, 4607, 223182, 390569, 7811380, 1, $monsterID, 8868807, 50, 0);
			case 213:
				return new Monster(309, 2, 3184, 3227, 12993, 12659, 4628, 224245, 392429, 7848580, 1, $monsterID, 8868807, 50, 0);
			case 214:
				return new Monster(309, 3, 3242, 12883, 3221, 12898, 4661, 456958, 799676, 15993520, 1, $monsterID, 8868807, 50, 0);
			case 215:
				return new Monster(310, 3, 3268, 12986, 3246, 13003, 4698, 462164, 808787, 16175732, 1, $monsterID, 9012543, 50, 0);
			case 216:
				return new Monster(310, 2, 3240, 3283, 13219, 12882, 4709, 228932, 400630, 8012604, 1, $monsterID, 9012543, 50, 0);
			case 217:
				return new Monster(310, 1, 13107, 4600, 4546, 17455, 3060, 775501, 1357126, 27142524, 1, $monsterID, 9012543, 50, 0);
			case 218:
				return new Monster(311, 1, 13211, 4637, 4582, 17596, 3083, 784279, 1372488, 27449760, 1, $monsterID, 9156279, 50, 0);
			case 219:
				return new Monster(311, 2, 3296, 3340, 13447, 13107, 4790, 233679, 408938, 8178768, 1, $monsterID, 9156279, 50, 0);
			case 220:
				return new Monster(311, 1, 13332, 4679, 4624, 17757, 3111, 791455, 1385046, 27700920, 1, $monsterID, 9156279, 50, 0);
			case 221:
				return new Monster(312, 3, 3381, 13437, 3359, 13459, 4860, 481448, 842533, 16850668, 1, $monsterID, 9304206, 50, 0);
			case 222:
				return new Monster(312, 2, 3352, 3397, 13675, 13333, 4871, 238470, 417323, 8346458, 1, $monsterID, 9304206, 50, 0);
			case 223:
				return new Monster(312, 1, 13558, 4759, 4703, 18062, 3162, 807629, 1413352, 28267030, 1, $monsterID, 9304206, 50, 0);
			case 224:
				return new Monster(313, 2, 3394, 3438, 13843, 13501, $monsterID0, 242247, 423931, 8478628, 1, $monsterID, 9452132, 50, 0);
			case 225:
				return new Monster(313, 1, 13725, 4817, 4761, 18288, 3200, 820347, 1435608, 28712160, 1, $monsterID, 9452132, 50, 0);
			case 226:
				return new Monster(313, 1, 13786, 4839, 4782, 18370, 3214, 824026, 1442045, 28840900, 1, $monsterID, 9452132, 50, 0);
			case 227:
				return new Monster(314, 1, 13892, 4876, 4819, 18513, 3237, 833085, 1457899, 29157976, 1, $monsterID, 9603558, 50, 0);
			case 228:
				return new Monster(314, 1, 13954, 4897, 4840, 18594, 3251, 836730, 1464278, 29285550, 1, $monsterID, 9603558, 50, 0);
			case 229:
				return new Monster(314, 2, 3481, 3527, 14198, 13850, 5056, 249300, 436275, 8725500, 1, $monsterID, 9603558, 50, 0);
			case 230:
				return new Monster(315, 1, 14122, 4956, 4899, 18822, 3289, 849679, 1486938, 29738760, 1, $monsterID, 9755685, 50, 0);
			case 231:
				return new Monster(315, 1, 14183, 4978, 4920, 18904, 3303, 853381, 1493416, 29868320, 1, $monsterID, 9755685, 50, 0);
			case 232:
				return new Monster(315, 3, 3584, 14245, 3561, 14275, 5150, 515531, 902180, 18043600, 1, $monsterID, 9755685, 50, 0);
			case 233:
				return new Monster(316, 1, 14353, 5037, 4979, 19132, 3341, 866406, 1516211, 30324220, 1, $monsterID, 9911445, 50, 0);
			case 234:
				return new Monster(316, 2, 3580, 3627, 14602, 14251, 5199, 258147, 451757, 9035134, 1, $monsterID, 9911445, 50, 0);
			case 235:
				return new Monster(316, 3, 3643, 14476, 3619, 14509, 5233, 525640, 919871, 18397412, 1, $monsterID, 9911445, 50, 0);
			case 236:
				return new Monster(316, 1, 14538, 5102, 5043, 19378, 3384, 877547, 1535707, 30714130, 1, $monsterID, 9911445, 50, 0);
			case 237:
				return new Monster(317, 3, 3685, 14647, 3662, 14682, 5295, 533586, 933775, 18675504, 1, $monsterID, 10067205, 50, 0);
			case 238:
				return new Monster(317, 1, 14708, 5162, 5103, 19610, 3422, 890854, 1558995, 31179900, 1, $monsterID, 10067205, 50, 0);
			case 239:
				return new Monster(317, 2, 3669, 3716, 14961, 14606, 5327, 265412, 464471, 9289416, 1, $monsterID, 10067205, 50, 0);
			case 240:
				return new Monster(318, 3, 3744, 14880, 3720, 14918, 5378, 543868, 951768, 19035368, 1, $monsterID, 10227366, 50, 0);
			case 241:
				return new Monster(318, 3, 3760, 14942, 3736, 14980, 5401, 546128, 955724, 19114480, 1, $monsterID, 10227366, 50, 0);
			case 242:
				return new Monster(318, 3, 3775, 15004, 3751, 15042, 5423, 548388, 959680, 19193592, 1, $monsterID, 10227366, 50, 0);
			case 243:
				return new Monster(319, 3, 3803, 15115, 3779, 15156, 5463, 554277, 969984, 19399680, 1, $monsterID, 10387528, 50, 0);
			case 244:
				return new Monster(319, 2, 3770, 3819, 15372, 15013, 5473, 274523, 480416, 9608320, 1, $monsterID, 10387528, 50, 0);
			case 245:
				return new Monster(319, 1, 15239, 5348, 5287, 20323, 3543, 929051, 1625840, 32516800, 1, $monsterID, 10387528, 50, 0);
			case 246:
				return new Monster(320, 1, 15350, 5387, 5326, 20475, 3567, 938925, 1643119, 32862376, 1, $monsterID, 10551497, 50, 0);
			case 247:
				return new Monster(320, 2, 3829, 3878, 15610, 15250, 5558, 279729, 489525, 9790500, 1, $monsterID, 10551497, 50, 0);
			case 248:
				return new Monster(320, 3, 3894, 15475, 3869, 15520, 5592, 569362, 996384, 19927680, 1, $monsterID, 10551497, 50, 0);
			case 249:
				return new Monster(321, 1, 15587, 5471, 5408, 20793, 3620, 956478, 1673837, 33476730, 1, $monsterID, 10716202, 50, 0);
			case 250:
				return new Monster(321, 2, 3888, 3938, 15850, 15488, 5642, 284979, 498714, 9974272, 1, $monsterID, 10716202, 50, 0);
			case 251:
				return new Monster(321, 1, 15713, 5514, 5452, 20960, 3650, 964160, 1687280, 33745600, 1, $monsterID, 10716202, 50, 0);
			case 252:
				return new Monster(322, 3, 3982, 15826, 3956, 15876, 5718, 586051, 1025590, 20511792, 1, $monsterID, 10884714, 50, 0);
			case 253:
				return new Monster(322, 3, 3997, 15888, 3972, 15939, 5741, 588377, 1029659, 20593188, 1, $monsterID, 10884714, 50, 0);
			case 254:
				return new Monster(322, 3, 4013, 15951, 3988, 16002, 5763, 590702, 1033729, 20674584, 1, $monsterID, 10884714, 50, 0);
			case 255:
				return new Monster(323, 1, 16065, 5638, 5574, 21439, 3728, 992319, 1736559, 34731180, 1, $monsterID, 11053227, 50, 0);
			case 256:
				return new Monster(323, 3, 4058, 16128, 4032, 16182, 5827, 599196, 1048594, 20971872, 1, $monsterID, 11053227, 50, 0);
			case 257:
				return new Monster(323, 1, 16191, 5682, 5618, 21607, 3757, 1000095, 1750167, 35003340, 1, $monsterID, 11053227, 50, 0);
			case 258:
				return new Monster(324, 3, 4102, 16306, 4076, 16362, 5890, 607731, 1063530, 21270600, 1, $monsterID, 11226513, 50, 0);
			case 259:
				return new Monster(324, 2, 4066, 4118, 16576, 16208, 5900, 301006, 526760, 10535200, 1, $monsterID, 11226513, 50, 0);
			case 260:
				return new Monster(324, 1, 16432, 5767, 5702, 21930, 3812, 1018179, 1781812, 35636248, 1, $monsterID, 11226513, 50, 0);
			case 261:
				return new Monster(325, 1, 16547, 5807, 5742, 22089, 3837, 1028716, 1800254, 36005072, 1, $monsterID, 11399799, 50, 0);
			case 262:
				return new Monster(325, 1, 16611, 5830, 5764, 22173, 3851, 1032628, 1807100, 36141992, 1, $monsterID, 11399799, 50, 0);
			case 263:
				return new Monster(325, 3, 4195, 16674, 4169, 16735, 6023, 623498, 1091122, 21822440, 1, $monsterID, 11399799, 50, 0);
			case 264:
				return new Monster(326, 1, 16790, 5892, 5826, 22414, 3891, 1047054, 1832344, 36646888, 1, $monsterID, 11577075, 50, 0);
			case 265:
				return new Monster(326, 3, 4240, 16854, 4213, 16918, 6087, 632250, 1106437, 22128744, 1, $monsterID, 11577075, 50, 0);
			case 266:
				return new Monster(326, 1, 16918, 5937, 5871, 22584, 3921, 1054995, 1846242, 36924840, 1, $monsterID, 11577075, 50, 0);
			case 267:
				return new Monster(327, 1, 17035, 5978, 5911, 22745, 3946, 1065766, 1865090, 37301800, 1, $monsterID, 11755135, 50, 0);
			case 268:
				return new Monster(327, 1, 17098, 6001, 5934, 22830, 3961, 1069749, 1872060, 37441200, 1, $monsterID, 11755135, 50, 0);
			case 269:
				return new Monster(327, 3, 4317, 17162, 4291, 17229, 6198, 645841, 1130222, 22604448, 1, $monsterID, 11755135, 50, 0);
			case 270:
				return new Monster(328, 1, 17280, 6064, 5997, 23077, 4001, 1084619, 1898083, 37961664, 1, $monsterID, 11937336, 50, 0);
			case 271:
				return new Monster(328, 1, 17344, 6087, 6019, 23162, 4016, 1088614, 1905074, 38101488, 1, $monsterID, 11937336, 50, 0);
			case 272:
				return new Monster(328, 1, 17408, 6109, 6041, 23248, 4031, 1092656, 1912148, 38242960, 1, $monsterID, 11937336, 50, 0);
			case 273:
				return new Monster(329, 3, 4409, 17527, 4382, 17600, 6328, 663771, 1161600, 23232000, 1, $monsterID, 12119538, 50, 0);
			case 274:
				return new Monster(329, 3, 4425, 17591, 4398, 17665, 6351, 666223, 1165890, 23317800, 1, $monsterID, 12119538, 50, 0);
			case 275:
				return new Monster(329, 1, 17655, 6196, 6127, 23579, 4086, 1111581, 1945268, 38905352, 1, $monsterID, 12119538, 50, 0);
			case 276:
				return new Monster(330, 2, 4416, 4471, 17995, 17620, 6403, 333270, 583222, 11664440, 1, $monsterID, 12306741, 50, 0);
			case 277:
				return new Monster(330, 2, 4432, 4487, 18060, 17684, 6426, 334480, 585340, 11706808, 1, $monsterID, 12306741, 50, 0);
			case 278:
				return new Monster(330, 3, 4504, 17903, 4476, 17981, 6463, 680196, 1190342, 23806844, 1, $monsterID, 12306741, 50, 0);
			case 279:
				return new Monster(331, 3, 4534, 18023, 4506, 18104, 6506, 686917, 1202106, 24042112, 1, $monsterID, 12493945, 50, 0);
			case 280:
				return new Monster(331, 3, 4550, 18088, 4522, 18169, 6530, 689384, 1206422, 24128432, 1, $monsterID, 12493945, 50, 0);
			case 281:
				return new Monster(331, 1, 18153, 6370, 6300, 24250, 4198, 1150143, 2012750, 40255000, 1, $monsterID, 12493945, 50, 0);
			case 282:
				return new Monster(332, 1, 18274, 6413, 6342, 24417, 4224, 1161552, 2032715, 40654304, 1, $monsterID, 12685480, 50, 0);
			case 283:
				return new Monster(332, 2, 4556, 4613, 18565, 18186, 6605, 346054, 605594, 12111876, 1, $monsterID, 12685480, 50, 0);
			case 284:
				return new Monster(332, 2, 4572, 4629, 18630, 18250, 6629, 347271, 607725, 12154500, 1, $monsterID, 12685480, 50, 0);
			case 285:
				return new Monster(333, 2, 4603, 4660, 18753, 18374, 6672, 350681, 613692, 12273832, 1, $monsterID, 12877848, 50, 0);
			case 286:
				return new Monster(333, 1, 18590, 6524, 6452, 24844, 4296, 1185414, 2074474, 41489480, 1, $monsterID, 12877848, 50, 0);
			case 287:
				return new Monster(333, 1, 18655, 6546, 6475, 24931, 4311, 1189565, 2081738, 41634768, 1, $monsterID, 12877848, 50, 0);
			case 288:
				return new Monster(334, 3, 4723, 18778, 4694, 18870, 6777, 722451, 1264290, 25285800, 1, $monsterID, 13074548, 50, 0);
			case 289:
				return new Monster(334, 1, 18843, 6612, 6540, 25183, 4352, 1205186, 2109076, 42181524, 1, $monsterID, 13074548, 50, 0);
			case 290:
				return new Monster(334, 1, 18908, 6635, 6563, 25270, 4367, 1209350, 2116362, 42327248, 1, $monsterID, 13074548, 50, 0);
			case 291:
				return new Monster(335, 2, 4729, 4787, 19264, 18883, 6853, 362554, 634469, 12689376, 1, $monsterID, 13271248, 50, 0);
			case 292:
				return new Monster(335, 2, 4745, 4803, 19330, 18948, 6877, 363802, 636653, 12733056, 1, $monsterID, 13271248, 50, 0);
			case 293:
				return new Monster(335, 2, 4761, 4820, 19397, 19012, 6900, 365030, 638803, 12776064, 1, $monsterID, 13271248, 50, 0);
			case 294:
				return new Monster(336, 3, 4851, 19286, 4822, 19386, 6959, 746638, 1306616, 26132328, 1, $monsterID, 13473359, 50, 0);
			case 295:
				return new Monster(336, 2, 4809, 4868, 19588, 19205, 6968, 369833, 647209, 12944170, 1, $monsterID, 13473359, 50, 0);
			case 296:
				return new Monster(336, 2, 4825, 4884, 19654, 19270, 6992, 371085, 649399, 12987980, 1, $monsterID, 13473359, 50, 0);
			case 297:
				return new Monster(337, 1, 19543, 6858, 6783, 26130, 4508, 1261706, 2207985, 44159700, 1, $monsterID, 13675470, 50, 0);
			case 298:
				return new Monster(337, 3, $monsterID2, 19608, 4902, 19713, 7075, 761485, 1332599, 26651976, 1, $monsterID, 13675470, 50, 0);
			case 299:
				return new Monster(337, 3, 4948, 19674, 4919, 19779, 7098, 764035, 1337060, 26741208, 1, $monsterID, 13675470, 50, 0);
			case 300:
				return new Monster(338, 1, 19800, 6948, 6873, 26479, 4566, 1282340, 2244095, 44881904, 1, $monsterID, 13882118, 50, 0);
			case 301:
				return new Monster(338, 3, 4997, 19866, 4966, 19974, 7167, 773850, 1354237, 27084744, 1, $monsterID, 13882118, 50, 0);
			case 302:
				return new Monster(338, 2, 4953, 5013, 20174, 19787, 7176, 383302, 670779, 13415586, 1, $monsterID, 13882118, 50, 0);
			case 303:
				return new Monster(339, 1, 20059, 7039, 6963, 26826, 4624, 1302977, 2280210, 45604200, 1, $monsterID, 14089639, 50, 0);
			case 304:
				return new Monster(339, 3, 5062, 20125, 5031, 20238, 7260, 786391, 1376184, 27523680, 1, $monsterID, 14089639, 50, 0);
			case 305:
				return new Monster(339, 2, 5017, 5078, 20435, 20048, 7268, 389504, 681632, 13632640, 1, $monsterID, 14089639, 50, 0);
			case 306:
				return new Monster(340, 2, 5049, 5110, 20563, 20178, 7313, 393183, 688070, 13761396, 1, $monsterID, 14301863, 50, 0);
			case 307:
				return new Monster(340, 1, 20385, 7153, 7076, 27267, 4697, 1328292, 2324512, 46490236, 1, $monsterID, 14301863, 50, 0);
			case 308:
				return new Monster(340, 1, 20451, 7176, 7099, 27357, 4712, 1332677, 2332184, 46643684, 1, $monsterID, 14301863, 50, 0);
			case 309:
				return new Monster(341, 3, 5176, 20579, 5145, 20700, 7422, 809074, 1415880, 28317600, 1, $monsterID, 14514086, 50, 0);
			case 310:
				return new Monster(341, 1, 20646, 7245, 7167, 27619, 4755, 1349385, 2361424, 47228488, 1, $monsterID, 14514086, 50, 0);
			case 311:
				return new Monster(341, 3, 5209, 20713, 5178, 20834, 7470, 814312, 1425046, 28500912, 1, $monsterID, 14514086, 50, 0);
			case 312:
				return new Monster(341, 3, 5226, 20779, 5195, 20901, 7494, 816931, 1429628, 28592568, 1, $monsterID, 14514086, 50, 0);
			case 313:
				return new Monster(342, 1, 20908, 7337, 7258, 27975, 4814, 1370775, 2398856, 47977124, 1, $monsterID, 14731980, 50, 0);
			case 314:
				return new Monster(342, 1, 20975, 7360, 7282, 28064, 4829, 1375136, 2406488, 48129760, 1, $monsterID, 14731980, 50, 0);
			case 315:
				return new Monster(342, 3, 5292, 21042, 5260, 21168, 7588, 829786, 1452125, 29042496, 1, $monsterID, 14731980, 50, 0);
			case 316:
				return new Monster(342, 1, 21109, 7407, 7328, 28243, 4860, 1383907, 2421837, 48436744, 1, $monsterID, 14731980, 50, 0);
			case 317:
				return new Monster(343, 1, 21239, 7453, 7373, 28422, 4888, 1396738, 2444292, 48885840, 1, $monsterID, 14949874, 50, 0);
			case 318:
				return new Monster(343, 1, 21306, 7476, 7397, 28512, 4904, 1401161, 2452032, 49040640, 1, $monsterID, 14949874, 50, 0);
			case 319:
				return new Monster(343, 3, 5375, 21373, 5343, 21504, 7707, 845414, 1479475, 29589504, 1, $monsterID, 14949874, 50, 0);
			case 320:
				return new Monster(343, 2, 5328, 5392, 21696, 21302, 7715, 418736, 732789, 14655776, 1, $monsterID, 14949874, 50, 0);
			case 321:
				return new Monster(344, 2, 5361, 5425, 21828, 21437, 7762, 422615, 739577, 14791530, 1, $monsterID, 15172685, 50, 0);
			case 322:
				return new Monster(344, 3, 5442, 21638, 5410, 21774, 7802, 858518, 1502406, 30048120, 1, $monsterID, 15172685, 50, 0);
			case 323:
				return new Monster(344, 2, 5394, 5459, 21964, 21570, 7810, 425237, 744165, 14883300, 1, $monsterID, 15172685, 50, 0);
			case 324:
				return new Monster(344, 3, 5476, 21773, 5443, 21909, 7851, 863841, 1511721, 30234420, 1, $monsterID, 15172685, 50, 0);
			case 325:
				return new Monster(345, 2, 5444, 5509, 22165, 21772, 7881, 430464, 753311, 15066224, 1, $monsterID, 15396424, 50, 0);
			case 326:
				return new Monster(345, 1, 21972, 7710, 7628, 29411, 5053, 1453744, 2544052, 50881032, 1, $monsterID, 15396424, 50, 0);
			case 327:
				return new Monster(345, 2, 5477, 5543, 22301, 21906, 7930, 433113, 757948, 15158952, 1, $monsterID, 15396424, 50, 0);
			case 328:
				return new Monster(345, 1, 22107, 7757, 7675, 29591, 5084, 1462641, 2559622, 51192432, 1, $monsterID, 15396424, 50, 0);
			case 329:
				return new Monster(346, 2, 5527, 5593, 22504, 22109, 8001, 438390, 767182, 15343646, 1, $monsterID, 15625080, 50, 0);
			case 330:
				return new Monster(346, 3, 5610, 22308, 5577, 22453, 8042, 890422, 1558238, 31164764, 1, $monsterID, 15625080, 50, 0);
			case 331:
				return new Monster(346, 1, 22376, 7851, 7769, 29952, 5144, 1484763, 2598336, 51966720, 1, $monsterID, 15625080, 50, 0);
			case 332:
				return new Monster(346, 1, 22443, 7875, 7792, 30043, 5159, 1489274, 2606230, 52124604, 1, $monsterID, 15625080, 50, 0);
			case 333:
				return new Monster(347, 1, 22577, 7922, 7839, 30227, 5188, 1502714, 2629749, 52594980, 1, $monsterID, 15853736, 50, 0);
			case 334:
				return new Monster(347, 3, 5695, 22645, 5661, 22796, 8163, 906629, 1586602, 31732032, 1, $monsterID, 15853736, 50, 0);
			case 335:
				return new Monster(347, 2, 5645, 5712, 22981, 22582, 8171, 449059, 785854, 15717072, 1, $monsterID, 15853736, 50, 0);
			case 336:
				return new Monster(347, 3, 5729, 22781, 5695, 22932, 8212, 912038, 1596067, 31921344, 1, $monsterID, 15853736, 50, 0);
			case 337:
				return new Monster(348, 1, 22916, 8041, 7957, 30686, 5264, 1529916, 2677354, 53547072, 1, $monsterID, 16088503, 50, 0);
			case 338:
				return new Monster(348, 3, 5780, 22984, 5746, 23140, 8284, 922955, 1615172, 32303440, 1, $monsterID, 16088503, 50, 0);
			case 339:
				return new Monster(348, 3, 5797, 23052, 5763, 23208, 8309, 925668, 1619918, 32398368, 1, $monsterID, 16088503, 50, 0);
			case 340:
				return new Monster(348, 2, 5746, 5814, 23392, 22991, 8316, 458506, 802386, 16047718, 1, $monsterID, 16088503, 50, 0);
			case 341:
				return new Monster(349, 1, 23256, 8160, 8075, 31143, 5340, 1557150, 2725012, 54500248, 1, $monsterID, 16323270, 50, 0);
			case 342:
				return new Monster(349, 3, 5865, 23324, 5831, 23485, 8406, 939400, 1643950, 32879000, 1, $monsterID, 16323270, 50, 0);
			case 343:
				return new Monster(349, 1, 23393, 8208, 8122, 31326, 5371, 1566300, 2741025, 54820500, 1, $monsterID, 16323270, 50, 0);
			case 344:
				return new Monster(349, 2, 5831, 5900, 23736, 23333, 8438, 466660, 816655, 16333100, 1, $monsterID, 16323270, 50, 0);
			case 345:
				return new Monster(350, 3, 5934, 23598, 5900, 23764, 8504, 953276, 1668233, 33364656, 1, $monsterID, 16563175, 50, 0);
			case 346:
				return new Monster(350, 1, 23666, 8304, 8217, 31697, 5432, 1589378, 2781412, 55628236, 1, $monsterID, 16563175, 50, 0);
			case 347:
				return new Monster(350, 2, 5899, 5968, 24012, 23610, 8536, 473549, 828711, 16574220, 1, $monsterID, 16563175, 50, 0);
			case 348:
				return new Monster(350, 1, 23803, 8352, 8265, 31881, 5464, 1598604, 2797558, 55951156, 1, $monsterID, 16563175, 50, 0);
			case 349:
				return new Monster(351, 3, 6373, 25351, 6338, 25593, 9119, 1029570, 1801747, 36034944, 1, $monsterID, 16804066, 50, 0);
			case 350:
				return new Monster(351, 2, 6321, 6391, 25704, 25372, 9128, 510340, 893094, 17861888, 1, $monsterID, 16804066, 50, 0);
			case 351:
				return new Monster(351, 1, 25497, 8943, 8856, 34234, 5809, 1721481, 3012592, 60251840, 1, $monsterID, 16804066, 50, 0);
			case 352:
				return new Monster(351, 1, 25569, 8969, 8881, 34332, 5826, 1726409, 3021216, 60424320, 1, $monsterID, 16804066, 50, 0);
			case 353:
				return new Monster(352, 3, 6467, 25727, 6432, 25975, 9256, 1047906, 1833835, 36676700, 1, $monsterID, 17050281, 50, 0);
			case 354:
				return new Monster(352, 1, 25800, 9052, 8963, 34646, 5876, 1747148, 3057510, 61150192, 1, $monsterID, 17050281, 50, 0);
			case 355:
				return new Monster(352, 1, 25872, 9077, 8989, 34745, 5893, 1752141, 3066246, 61324924, 1, $monsterID, 17050281, 50, 0);
			case 356:
				return new Monster(352, 3, 6522, 25945, 6486, 26195, 9334, 1056781, 1849367, 36987340, 1, $monsterID, 17050281, 50, 0);
			case 357:
				return new Monster(353, 2, 6490, 6562, 26389, 26060, 9371, 527157, 922524, 18450480, 1, $monsterID, 17296497, 50, 0);
			case 358:
				return new Monster(353, 1, 26177, 9183, 9093, 35158, 5957, 1777990, 3111483, 62229660, 1, $monsterID, 17296497, 50, 0);
			case 359:
				return new Monster(353, 3, 6598, 26250, 6563, 26507, 9442, 1072397, 1876696, 37533912, 1, $monsterID, 17296497, 50, 0);
			case 360:
				return new Monster(353, 1, 26323, 9234, 9144, 35355, 5990, 1787953, 3128918, 62578352, 1, $monsterID, 17296497, 50, 0);
			case 361:
				return new Monster(354, 1, 26483, 9292, 9202, 35570, 6025, 1803907, 3156838, 63136752, 1, $monsterID, 17549113, 50, 0);
			case 362:
				return new Monster(354, 2, 6603, 6675, 26846, 26516, 9535, 537896, 941318, 18826360, 1, $monsterID, 17549113, 50, 0);
			case 363:
				return new Monster(354, 1, 26630, 9344, 9253, 35767, 6058, 1813898, 3174321, 63486424, 1, $monsterID, 17549113, 50, 0);
			case 364:
				return new Monster(354, 1, 26703, 9369, 9278, 35866, 6075, 1818919, 3183108, 63662152, 1, $monsterID, 17549113, 50, 0);
			case 365:
				return new Monster(355, 2, 6869, 6942, 27922, 27632, 9910, 562114, 983699, 19673984, 1, $monsterID, 17801729, 50, 0);
			case 366:
				return new Monster(355, 2, 6888, 6961, 27999, 27708, 9937, 563660, 986405, 19728096, 1, $monsterID, 17801729, 50, 0);
			case 367:
				return new Monster(355, 3, 6980, 27782, 6944, 28092, 9982, 1142943, 2000150, 40003008, 1, $monsterID, 17801729, 50, 0);
			case 368:
				return new Monster(355, 2, 6926, 6999, 28152, 27860, 9991, 566752, 991816, 19836320, 1, $monsterID, 17801729, 50, 0);
			case 369:
				return new Monster(356, 3, 6849, 27247, 6812, 27525, 9797, 1123020, 1965285, 39305700, 1, $monsterID, 18059901, 50, 0);
			case 370:
				return new Monster(356, 1, 27321, 9583, 9491, 36706, 6212, 1872006, 3276010, 65520208, 1, $monsterID, 18059901, 50, 0);
			case 371:
				return new Monster(356, 1, 27395, 9609, 9516, 36805, 6229, 1877055, 3284846, 65696924, 1, $monsterID, 18059901, 50, 0);
			case 372:
				return new Monster(356, 2, 6830, 6904, 27766, 27435, 9858, 559674, 979430, 19588590, 1, $monsterID, 18059901, 50, 0);
			case 373:
				return new Monster(357, 1, 27632, 9694, 9601, 37128, 6281, 1898832, 3322956, 66459120, 1, $monsterID, 18319104, 50, 0);
			case 374:
				return new Monster(357, 1, 27706, 9720, 9627, 37228, 6298, 1903946, 3331906, 66638120, 1, $monsterID, 18319104, 50, 0);
			case 375:
				return new Monster(357, 1, 27780, 9746, 9652, 37328, 6315, 1909, 3341, 66817, 1, $monsterID, 18319104, 50, 0);
			case 376:
				return new Monster(357, 3, 7001, 27854, 6964, 28141, 10017, 1151369, 2014896, 40297912, 1, $monsterID, 18319104, 50, 0);
			case 377:
				return new Monster(358, 3, 7042, 28019, 7005, 28311, 10073, 1161560, 2032730, 40654596, 1, $monsterID, 18583863, 50, 0);
			case 378:
				return new Monster(358, 2, 6985, 7061, 28395, 28069, 10081, 575815, 1007677, 20153542, 1, $monsterID, 15583863, 50, 0);
			case 379:
				return new Monster(358, 1, 28167, 9881, 9786, 37853, 6398, 1941318, 3397307, 67946136, 1, $monsterID, 18583863, 50, 0);
			case 380:
				return new Monster(358, 1, 28242, 9907, 9812, 37953, 6414, 1946447, 3406282, 68125632, 1, $monsterID, 18583863, 50, 0);
			case 381:
				return new Monster(359, 1, 28407, 9967, 9872, 38181, 6450, 1963594, 3436290, 68725800, 1, $monsterID, 18848623, 50, 0);
			case 382:
				return new Monster(359, 1, 28482, 9993, 9898, 38281, 6467, 1968737, 3445290, 68905800, 1, $monsterID, 18848623, 50, 0);
			case 383:
				return new Monster(359, 1, 28556, 10019, 9924, 38382, 6486, 1973931, 3454380, 69087600, 1, $monsterID, 18848623, 50, 0);
			case 384:
				return new Monster(359, 1, 28631, 10045, 9949, 38481, 6501, 1979023, 3463290, 69265800, 1, $monsterID, 18848623, 50, 0);
			case 385:
				return new Monster(360, 1, 30492, 10695, 10599, 41076, 6876, 2118348, 3707109, 74142176, 1, $monsterID, 19120282, 50, 0);
			case 386:
				return new Monster(360, 1, 30571, 10723, 10627, 41182, 6894, 2123815, 3716676, 74333512, 1, $monsterID, 19120282, 50, 0);
			case 387:
				return new Monster(360, 1, 30650, 10751, 10654, 41289, 6912, 2129333, 3726332, 74526648, 1, $monsterID, 19120282, 50, 0);
			case 388:
				return new Monster(360, 1, 30730, 10779, 10683, 41396, 6930, 2134851, 3735989, 74719776, 1, $monsterID, 19120282, 50, 0);
			case 389:
				return new Monster(361, 1, 29191, 10238, 10141, 39244, 6625, 2029475, 3551582, 71031640, 1, $monsterID, 19391941, 50, 0);
			case 390:
				return new Monster(361, 1, 29266, 10265, 10167, 39345, 6642, 2034699, 3560722, 71214448, 1, $monsterID, 19391941, 50, 0);
			case 391:
				return new Monster(361, 2, 7296, 7374, 29653, 29330, 10526, 606712, 1061746, 21234920, 1, $monsterID, 19391941, 50, 0);
			case 392:
				return new Monster(361, 1, 29416, 10317, 10219, 39546, 6676, 2045093, 3578913, 71578256, 1, $monsterID, 19391941, 50, 0);
			case 393:
				return new Monster(362, 1, 29585, 10379, 10281, 39779, 6712, 2062825, 3609944, 72198888, 1, $monsterID, 19669408, 50, 0);
			case 394:
				return new Monster(362, 1, 29660, 10406, 10307, 39881, 6730, 2068115, 3619201, 72384016, 1, $monsterID, 19669408, 50, 0);
			case 395:
				return new Monster(362, 1, 29736, 10432, 10333, 39982, 6747, 2073352, 3628366, 72567328, 1, $monsterID, 19669408, 50, 0);
			case 396:
				return new Monster(362, 2, 7413, 7492, 30128, 29804, 10696, 618220, 1081885, 21637704, 1, $monsterID, 19669408, 50, 0);
			case 397:
				return new Monster(363, 2, 7456, 7535, 30299, 29980, 10755, 623584, 1091272, 21825440, 1, $monsterID, 19947967, 50, 0);
			case 398:
				return new Monster(363, 1, 30057, 10543, 10444, 40420, 6814, 2101840, 3678220, 73564400, 1, $monsterID, 19947967, 50, 0);
			case 399:
				return new Monster(363, 1, 30132, 10570, 10470, 40521, 6831, 2107092, 3687411, 73748224, 1, $monsterID, 19947967, 50, 0);
			case 400:
				return new Monster(363, 2, 7512, 7592, 30528, 30206, 10836, 628285, 1099498, 21989968, 1, $monsterID, 19947967, 50, 0);
			case 401:
				return new Monster(364, 2, 7555, 7635, 30701, 30383, 10899, 633703, 1108980, 22179590, 1, $monsterID, 20232534, 50, 0);
			case 402:
				return new Monster(364, 2, 7574, 7654, 30777, 30458, 10926, 635267, 1111717, 22234340, 1, $monsterID, 20232534, 50, 0);
			case 403:
				return new Monster(364, 3, 7673, 30531, 7633, 30873, 10974, 1287845, 2253729, 45074580, 1, $monsterID, 20232534, 50, 0);
			case 404:
				return new Monster(364, 1, 30607, 10738, 10637, 41164, 6937, 2146409, 3756215, 75124304, 1, $monsterID, 20232534, 50, 0);
			case 405:
				return new Monster(365, 1, 33574, 11777, 11672, 45302, 7533, 2368647, 4145133, 82902656, 1, $monsterID, 20517101, 50, 0);
			case 406:
				return new Monster(365, 1, 33657, 11806, 11701, 45414, 7552, 2374503, 4155381, 83107616, 1, $monsterID, 20517101, 50, 0);
			case 407:
				return new Monster(365, 3, 8474, 33740, 8433, 34231, 12096, 1431834, 2505709, 50114184, 1, $monsterID, 20517101, 50, 0);
			case 408:
				return new Monster(365, 2, 8413, 8495, 34150, 33972, 12109, 710500, 1243375, 24867504, 1, $monsterID, 20517101, 50, 0);
			case 409:
				return new Monster(366, 3, 7836, 31182, 7796, 31539, 11203, 1322836, 2314963, 46299252, 1, $monsterID, 20808868, 50, 0);
			case 410:
				return new Monster(366, 3, 7856, 31258, 7815, 31616, 11230, 1326065, 2320614, 46412288, 1, $monsterID, 20808868, 50, 0);
			case 411:
				return new Monster(366, 2, 7793, 7875, 31663, 31348, 11237, 657412, 1150472, 23009432, 1, $monsterID, 20808868, 50, 0);
			case 412:
				return new Monster(366, 2, 7812, 7894, 31740, 31424, 11264, 659006, 1153261, 23065216, 1, $monsterID, 20808868, 50, 0);
			case 413:
				return new Monster(367, 3, 7938, 31586, 7897, 31952, 11349, 1343810, 2351667, 47033344, 1, $monsterID, 21100634, 50, 0);
			case 414:
				return new Monster(367, 1, 31663, 11108, 11004, 42596, 7170, 2239333, 3918832, 78376640, 1, $monsterID, 21100634, 50, 0);
			case 415:
				return new Monster(367, 1, 31739, 11134, 11031, 42699, 7188, 2244747, 3928308, 78566160, 1, $monsterID, 21100634, 50, 0);
			case 416:
				return new Monster(367, 2, 7912, 7996, 32148, 31834, 11411, 669424, 1171491, 23429824, 1, $monsterID, 21100634, 50, 0);
			case 417:
				return new Monster(368, 3, 8040, 31992, 7998, 32366, 11493, 1364920, 2388611, 47772216, 1, $monsterID, 21398670, 50, 0);
			case 418:
				return new Monster(368, 2, 7975, 8059, 32403, 32092, 11499, 676683, 1184195, 23683896, 1, $monsterID, 21398670, 50, 0);
			case 419:
				return new Monster(368, 1, 32146, 11275, 11171, 43252, 7274, 2279998, 3989997, 79799936, 1, $monsterID, 21398670, 50, 0);
			case 420:
				return new Monster(368, 2, 8014, 8098, 32558, 32246, 11554, 679930, 1189877, 23797548, 1, $monsterID, 21398670, 50, 0);
			case 421:
				return new Monster(369, 3, 8142, 32400, 8100, 32782, 11641, 1386210, 2425868, 48517360, 1, $monsterID, 21697862, 50, 0);
			case 422:
				return new Monster(369, 2, 8077, 8161, 32815, 32506, 11647, 687270, 1202722, 24054440, 1, $monsterID, 21697862, 50, 0);
			case 423:
				return new Monster(369, 1, 32554, 11421, 11315, 43806, 7364, 2315460, 4052055, 81041104, 1, $monsterID, 21697862, 50, 0);
			case 424:
				return new Monster(369, 2, 8115, 8200, 32970, 32660, 11702, 690526, 1208420, 24168400, 1, $monsterID, 21697862, 50, 0);
			case 425:
				return new Monster(370, 2, 9180, 9265, 37230, 37128, 13192, 787114, 1377449, 27548976, 1, $monsterID, 22003323, 50, 0);
			case 426:
				return new Monster(370, 1, 36977, 12967, 12861, 49973, 8256, 2648569, 4634996, 92699912, 1, $monsterID, 22003323, 50, 0);
			case 427:
				return new Monster(370, 1, 37064, 12998, 12891, 50089, 8275, 2654717, 4645755, 92915096, 1, $monsterID, 22003323, 50, 0);
			case 428:
				return new Monster(370, 1, 37150, 13028, 12921, 50207, 8295, 2660971, 4656699, 93133984, 1, $monsterID, 22003323, 50, 0);
			case 429:
				return new Monster(371, 2, 8263, 8348, 33565, 33261, 11909, 707034, 1237309, 24746184, 1, $monsterID, 22308783, 50, 0);
			case 430:
				return new Monster(371, 1, 33299, 11679, 11571, 44820, 7529, 2381863, 4168260, 83365200, 1, $monsterID, 22308783, 50, 0);
			case 431:
				return new Monster(371, 3, 8387, 33377, 8344, 33779, 11986, 1436090, 2513158, 50263152, 1, $monsterID, 22308783, 50, 0);
			case 432:
				return new Monster(371, 3, 8407, 33454, 8364, 33856, 12014, 1439364, 2518886, 50377728, 1, $monsterID, 22308783, 50, 0);
			case 433:
				return new Monster(372, 3, 8452, 33635, 8409, 34044, 12081, 1451247, 2539682, 50793648, 1, $monsterID, 22621991, 50, 0);
			case 434:
				return new Monster(372, 1, 33713, 11826, 11718, 45383, 7621, 2418266, 4231965, 84639296, 1, $monsterID, 22621991, 50, 0);
			case 435:
				return new Monster(372, 3, 8491, 33791, 8448, 34202, 12136, 1457982, 2551469, 51029384, 1, $monsterID, 22621991, 50, 0);
			case 436:
				return new Monster(372, 1, 33868, 11881, 11772, 45592, 7656, 2429402, 4251454, 85029080, 1, $monsterID, 22621991, 50, 0);
			case 437:
				return new Monster(373, 3, 8556, 34051, 8513, 34468, 12227, 1473261, 2578206, 51564128, 1, $monsterID, 22935198, 50, 0);
			case 438:
				return new Monster(373, 2, 8488, 8576, 34479, 34180, 12233, 730475, 1278332, 25566640, 1, $monsterID, 22935198, 50, 0);
			case 439:
				return new Monster(373, 2, 8508, 8596, 34558, 34257, 12261, 732121, 1281212, 25624236, 1, $monsterID, 22935198, 50, 0);
			case 440:
				return new Monster(373, 3, 8615, 34285, 8571, 34706, 12311, 1483434, 2596009, 51920176, 1, $monsterID, 22935198, 50, 0);
			case 441:
				return new Monster(374, 1, 34469, 12092, 11982, 46411, 7784, 2486304, 4351031, 87020624, 1, $monsterID, 23254942, 50, 0);
			case 442:
				return new Monster(374, 2, 8592, 8681, 34900, 34604, 12385, 741514, 1297650, 25953000, 1, $monsterID, 23254942, 50, 0);
			case 443:
				return new Monster(374, 1, 34625, 12147, 12036, 46622, 7819, 2497607, 4370812, 87416248, 1, $monsterID, 23254942, 50, 0);
			case 444:
				return new Monster(374, 1, 34703, 12174, 12063, 46727, 7837, 2503232, 4380656, 87613128, 1, $monsterID, 23254942, 50, 0);
			case 445:
				return new Monster(375, 3, 10435, 41563, 10391, 42333, 14863, 1819109, 3183442, 63668832, 1, $monsterID, 23575896, 50, 0);
			case 446:
				return new Monster(375, 2, 10369, 10459, 42013, 42054, 14874, 903560, 1581230, 31624608, 1, $monsterID, 23575896, 50, 0);
			case 447:
				return new Monster(375, 1, 41750, 14639, 14527, 56556, 9253, 3037865, 5316264, 106325280, 1, $monsterID, 23575896, 50, 0);
			case 448:
				return new Monster(375, 3, 10506, 41843, 10461, 42618, 14963, 1831356, 3204874, 64097472, 1, $monsterID, 23575896, 50, 0);
			case 449:
				return new Monster(376, 1, 35309, 12383, 12271, 47556, 7970, 2561230, 4482153, 89643056, 1, $monsterID, 23903614, 50, 0);
			case 450:
				return new Monster(376, 1, 35388, 12411, 12298, 47662, 7988, 2566939, 4492144, 89842872, 1, $monsterID, 23903614, 50, 0);
			case 451:
				return new Monster(376, 1, 35467, 12439, 12326, 47767, 8005, 2572594, 4502040, 90040792, 1, $monsterID, 23903614, 50, 0);
			case 452:
				return new Monster(376, 3, 8932, 35545, 8896, 35994, 12760, 1550827, 2713948, 54278952, 1, $monsterID, 23903614, 50, 0);
			case 453:
				return new Monster(377, 1, 35733, 12535, 12421, 48131, 8063, 2599074, 4548380, 90967592, 1, $monsterID, 24231331, 50, 0);
			case 454:
				return new Monster(377, 1, 35812, 12562, 12449, 48237, 8081, 2604798, 4558396, 91167928, 1, $monsterID, 24231331, 50, 0);
			case 455:
				return new Monster(377, 3, 9018, 35890, 8973, 36347, 12886, 1570190, 2747833, 54956664, 1, $monsterID, 24231331, 50, 0);
			case 456:
				return new Monster(377, 2, 8947, 9038, 36334, 36044, 12891, 778550, 1362463, 27249264, 1, $monsterID, 24231331, 50, 0);
			case 457:
				return new Monster(378, 3, 9085, 36158, 9039, 36622, 12979, 1586256, 2775948, 55518952, 1, $monsterID, 24567146, 50, 0);
			case 458:
				return new Monster(378, 2, 9013, 9105, 36603, 36317, 12984, 786522, 1376414, 27528286, 1, $monsterID, 24567146, 50, 0);
			case 459:
				return new Monster(378, 2, 9033, 9125, 36683, 36397, 13013, 788255, 1379446, 27588926, 1, $monsterID, 24567146, 50, 0);
			case 460:
				return new Monster(378, 1, 36395, 12765, 12650, 49030, 8206, 2654624, 4645592, 92911848, 1, $monsterID, 24567146, 50, 0);
			case 461:
				return new Monster(379, 3, 9192, 36585, 9146, 37059, 13134, 1609419, 2816484, 56329680, 1, $monsterID, 24902960, 50, 0);
			case 462:
				return new Monster(379, 2, 9120, 9212, 37034, 36751, 13139, 798022, 1396538, 27930760, 1, $monsterID, 24902960, 50, 0);
			case 463:
				return new Monster(379, 1, 36744, 12890, 12774, 49500, 8283, 2687143, 4702500, 94050000, 1, $monsterID, 24902960, 50, 0);
			case 464:
				return new Monster(379, 3, 9252, 36823, 9206, 37300, 13219, 1619886, 2834800, 56696000, 1, $monsterID, 24902960, 50, 0);
			case 465:
				return new Monster(380, 2, 12378, 12471, 50081, 50437, 17707, 1098085, 1921650, 38432992, 1, $monsterID, 25245819, 50, 0);
			case 466:
				return new Monster(380, 3, 12498, 49815, 12452, 50937, 17764, 2217942, 3881399, 77627984, 1, $monsterID, 25245819, 50, 0);
			case 467:
				return new Monster(380, 2, 12432, 12525, 50296, 50653, 17783, 1102788, 1929879, 38597584, 1, $monsterID, 25245819, 50, 0);
			case 468:
				return new Monster(380, 2, 12458, 12552, 50404, 50761, 17821, 1105139, 1933994, 38679880, 1, $monsterID, 25245819, 50, 0);
			case 469:
				return new Monster(381, 1, 37445, 13132, 13015, 50457, 8437, 2753511, 4818644, 96372872, 1, $monsterID, 25589958, 50, 0);
			case 470:
				return new Monster(381, 1, 37525, 13160, 13043, 50564, 8455, 2759350, 4828862, 96577240, 1, $monsterID, 25589958, 50, 0);
			case 471:
				return new Monster(381, 1, 37605, 13188, 13070, 50672, 8473, 2765243, 4839176, 96783520, 1, $monsterID, 25589958, 50, 0);
			case 472:
				return new Monster(381, 1, 37684, 13216, 13098, 50779, 8491, 2771083, 4849394, 96987888, 1, $monsterID, 25589958, 50, 0);
			case 473:
				return new Monster(382, 1, 37878, 13287, 13168, 51046, 8533, 2792945, 4887654, 97753088, 1, $monsterID, 25941140, 50, 0);
			case 474:
				return new Monster(382, 2, 9442, 9537, 38337, 38065, 13599, 833080, 1457890, 29157790, 1, $monsterID, 25941140, 50, 0);
			case 475:
				return new Monster(382, 1, 38038, 13343, 13224, 51261, 8569, 2804709, 4908241, 98164816, 1, $monsterID, 25941140, 50, 0);
			case 476:
				return new Monster(382, 1, 38118, 13371, 13252, 51369, 8587, 2810618, 4918582, 98371632, 1, $monsterID, 25941140, 50, 0);
			case 477:
				return new Monster(383, 1, 38313, 13437, 13318, 51638, 8624, 2832713, 4957248, 99144960, 1, $monsterID, 26292323, 50, 0);
			case 478:
				return new Monster(383, 2, 9550, 9646, 38775, 38506, 13752, 844932, 1478630, 29572608, 1, $monsterID, 26292323, 50, 0);
			case 479:
				return new Monster(383, 1, 38473, 13493, 13374, 51854, 8660, 2844562, 4977984, 99559680, 1, $monsterID, 26292323, 50, 0);
			case 480:
				return new Monster(383, 3, 9686, 38554, 9638, 39071, 13834, 1714659, 3000653, 60013056, 1, $monsterID, 26292323, 50, 0);
			case 481:
				return new Monster(384, 1, 38749, 13593, 13473, 52232, 8721, 2872760, 5027330, 100546600, 1, $monsterID, 26652189, 50, 0);
			case 482:
				return new Monster(384, 2, 9659, 9756, 39216, 38950, 13911, 856900, 1499575, 29991500, 1, $monsterID, 26652189, 50, 0);
			case 483:
				return new Monster(384, 3, 9776, 38910, 9728, 39436, 13964, 1735184, 3036572, 60731440, 1, $monsterID, 26652189, 50, 0);
			case 484:
				return new Monster(384, 1, 38991, 13678, 13557, 52558, 8775, 2890690, 5058708, 101174152, 1, $monsterID, 26652189, 50, 0);
			case 485:
				return new Monster(385, 3, 14104, 56211, 14055, 57596, 20021, 2540806, 4446411, 88928224, 1, $monsterID, 27012054, 50, 0);
			case 486:
				return new Monster(385, 1, 56327, 19741, 19625, 76759, 12247, 4232710, 7407243, 148144864, 1, $monsterID, 27012054, 50, 0);
			case 487:
				return new Monster(385, 3, 14162, 56443, 14113, 57834, 20103, 2551306, 4464785, 89295696, 1, $monsterID, 27012054, 50, 0);
			case 488:
				return new Monster(385, 1, 56559, 19823, 19705, 77075, 12298, 4250136, 7437738, 148754752, 1, $monsterID, 27012054, 50, 0);
			case 489:
				return new Monster(386, 2, 9858, 9956, 40020, 39761, 14191, 879286, 1538751, 30775014, 1, $monsterID, 27379265, 50, 0);
			case 490:
				return new Monster(386, 2, 9878, 9976, 40102, 39843, 14220, 881099, 1541924, 30838482, 1, $monsterID, 27379265, 50, 0);
			case 491:
				return new Monster(386, 2, 9899, 9997, 40183, 39924, 14249, 882891, 1545059, 30901176, 1, $monsterID, 27379265, 50, 0);
			case 492:
				return new Monster(386, 1, 39872, 13983, 13860, 53758, 8969, 2972049, 5201086, 104021728, 1, $monsterID, 27379265, 50, 0);
			case 493:
				return new Monster(387, 2, 9968, 10067, 40465, 40211, 14351, 891535, 1560187, 31203736, 1, $monsterID, 27747829, 50, 0);
			case 494:
				return new Monster(387, 2, 9989, 10087, 40548, 40293, 14380, 893353, 1563368, 31267368, 1, $monsterID, 27747829, 50, 0);
			case 495:
				return new Monster(387, 1, 40234, 14112, 13989, 54251, 9049, 3007056, 5262347, 105246944, 1, $monsterID, 27747829, 50, 0);
			case 496:
				return new Monster(387, 2, 10029, 10128, 40712, 40455, 14439, 896945, 1569654, 31393080, 1, $monsterID, 27747829, 50, 0);
			case 497:
				return new Monster(388, 3, 10179, 40515, 10129, 41080, 14532, 1826299, 3196024, 63920480, 1, $monsterID, 28123981, 50, 0);
			case 498:
				return new Monster(388, 1, 40597, 14238, 14113, 54748, 9123, 3042425, 5324243, 106484864, 1, $monsterID, 28123981, 50, 0);
			case 499:
				return new Monster(388, 1, 40678, 14266, 14142, 54857, 9142, 3048482, 5334843, 106696864, 1, $monsterID, 28123981, 50, 0);
			case 500:
				return new Monster(388, 1, 40760, 14295, 14170, 54968, 9160, 3054650, 5345638, 106912760, 1, $monsterID, 28123981, 50, 0);
			case 501:
				return new Monster(389, 1, 40962, 14369, 14243, 55246, 9203, 3077991, 5386485, 107729696, 1, $monsterID, 28500134, 50, 0);
			case 502:
				return new Monster(389, 3, 10311, 41044, 10261, 41620, 14724, 1855063, 3246360, 64927200, 1, $monsterID, 28500134, 50, 0);
			case 503:
				return new Monster(389, 3, 10332, 41125, 10281, 41703, 14753, 1858762, 3252834, 65056680, 1, $monsterID, 28500134, 50, 0);
			case 504:
				return new Monster(389, 2, 10251, 10352, 41610, 41363, 14757, 921804, 1613157, 32263140, 1, $monsterID, 28500134, 50, 0);
			case 505:
				return new Monster(390, 3, 15882, 63327, 15832, 65009, 22523, 2904974, 5083704, 101674080, 1, $monsterID, 28885344, 50, 0);
			case 506:
				return new Monster(390, 1, 63452, 22239, 22112, 86633, 13713, 4839072, 8468376, 169367520, 1, $monsterID, 28885344, 50, 0);
			case 507:
				return new Monster(390, 3, 15945, 63578, 15894, 65266, 22612, 2916458, 5103801, 102076024, 1, $monsterID, 28885344, 50, 0);
			case 508:
				return new Monster(390, 1, 63703, 22327, 22200, 86976, 13767, 4858231, 8501904, 170038080, 1, $monsterID, 28885344, 50, 0);
			case 509:
				return new Monster(391, 3, 10516, 41860, 10465, 42457, 15010, 1902074, 3328629, 66572576, 1, $monsterID, 29270554, 50, 0);
			case 510:
				return new Monster(391, 2, 10435, 10537, 42350, 42111, 15014, 943286, 1650751, 33015024, 1, $monsterID, 29270554, 50, 0);
			case 511:
				return new Monster(391, 1, 42025, 14737, 14609, 56692, 9438, 3174752, 5555816, 111116320, 1, $monsterID, 29270554, 50, 0);
			case 512:
				return new Monster(391, 2, 10476, 10578, 42516, 42277, 15073, 947005, 1657258, 33145168, 1, $monsterID, 29270554, 50, 0);
			case 513:
				return new Monster(392, 3, 10629, 42312, 10578, 42920, 15175, 1927721, 3373512, 67470240, 1, $monsterID, 29663666, 50, 0);
			case 514:
				return new Monster(392, 1, 42395, 14870, 14742, 57192, 9519, 3210922, 5619114, 112382280, 1, $monsterID, 29663666, 50, 0);
			case 515:
				return new Monster(392, 2, 10568, 10671, 42889, 42654, 15208, 957887, 1676302, 33526044, 1, $monsterID, 29663666, 50, 0);
			case 516:
				return new Monster(392, 3, 10692, 42560, 10640, 43171, 15263, 1938995, 3393241, 67864816, 1, $monsterID, 29663666, 50, 0);
			case 517:
				return new Monster(393, 2, 10640, 10743, 43180, 42950, 15308, 966989, 1692230, 33844600, 1, $monsterID, 30000000, 50, 0);
			case 518:
				return new Monster(393, 2, 10660, 10764, 43263, 43033, 15338, 968857, 1695500, 33910004, 1, $monsterID, 30000000, 50, 0);
			case 519:
				return new Monster(393, 1, 42932, 15056, 14926, 57923, 9633, 3260237, 5705416, 114108312, 1, $monsterID, 30000000, 50, 0);
			case 520:
				return new Monster(393, 3, 10806, 43014, 10754, 43636, 15423, 1964867, 3438517, 68770336, 1, $monsterID, 30000000, 50, 0);
			case 521:
				return new Monster(394, 3, 10858, 43222, 10806, 43851, 15500, 1979559, 3464229, 69284576, 1, $monsterID, 30000000, 50, 0);
			case 522:
				return new Monster(394, 2, 10774, 10878, 43723, 43497, 15503, 981789, 1718132, 34362632, 1, $monsterID, 30000000, 50, 0);
			case 523:
				return new Monster(394, 2, 10795, 10899, 43806, 43580, 15533, 983663, 1721410, 34428200, 1, $monsterID, 30000000, 50, 0);
			case 524:
				return new Monster(394, 1, 43471, 15248, 15117, 58657, 9752, 3309931, 5792379, 115847576, 1, $monsterID, 30000000, 50, 0);
			case 525:
				return new Monster(395, 3, 17824, 71085, 17771, 73096, 25252, 3308116, 5789203, 115784064, 1, $monsterID, 30000000, 50, 0);
			case 526:
				return new Monster(395, 2, 17752, 17858, 71641, 72793, 25274, 1647202, 2882603, 57652056, 1, $monsterID, 30000000, 50, 0);
			case 527:
				return new Monster(395, 3, 17892, 71356, 17839, 73374, 25349, 3320698, 5811221, 116224416, 1, $monsterID, 30000000, 50, 0);
			case 528:
				return new Monster(395, 1, 71491, 25054, 24922, 97774, 15365, 5531215, 9679626, 193592512, 1, $monsterID, 30000000, 50, 0);
			case 529:
				return new Monster(396, 1, 44140, 15479, 15346, 59572, 9898, 3378583, 5912521, 118250416, 1, $monsterID, 30000000, 50, 0);
			case 530:
				return new Monster(396, 2, 11003, 11109, 44647, 44431, 15826, 1007949, 1763911, 35278216, 1, $monsterID, 30000000, 50, 0);
			case 531:
				return new Monster(396, 3, 11130, 44307, 11077, 44961, 15882, 2039945, 3569903, 71398064, 1, $monsterID, 30000000, 50, 0);
			case 532:
				return new Monster(396, 2, 11044, 11151, 44816, 44599, 15886, 1011760, 1770580, 35411608, 1, $monsterID, 30000000, 50, 0);
			case 533:
				return new Monster(397, 3, 11204, 44601, 11150, 45264, 15990, 2058865, 3603014, 72060288, 1, $monsterID, 30000000, 50, 0);
			case 534:
				return new Monster(397, 2, 11118, 11225, 45112, 44901, 15993, 1021177, 1787060, 35741196, 1, $monsterID, 30000000, 50, 0);
			case 535:
				return new Monster(397, 3, 11246, 44769, 11192, 45435, 16050, 2066643, 3616626, 72332520, 1, $monsterID, 30000000, 50, 0);
			case 536:
				return new Monster(397, 3, 11267, 44852, 11213, 45520, 16080, 2070510, 3623392, 72467840, 1, $monsterID, 30000000, 50, 0);
			case 537:
				return new Monster(398, 1, 45065, 15804, 15670, 60834, 10096, 3467538, 6068192, 121363832, 1, $monsterID, 30000000, 50, 0);
			case 538:
				return new Monster(398, 1, 45149, 15833, 15699, 60947, 10114, 3473979, 6079463, 121589264, 1, $monsterID, 30000000, 50, 0);
			case 539:
				return new Monster(398, 1, 45233, 15863, 15728, 61061, 10133, 3480477, 6090835, 121816696, 1, $monsterID, 30000000, 50, 0);
			case 540:
				return new Monster(398, 2, 11275, 11383, 45749, 45542, 16216, 1038358, 1817126, 36342516, 1, $monsterID, 30000000, 50, 0);
			case 541:
				return new Monster(399, 1, 45531, 15970, 15835, 61469, 10198, 3512514, 6146900, 122938000, 1, $monsterID, 30000000, 50, 0);
			case 542:
				return new Monster(399, 1, 45615, 16000, 15864, 61583, 10217, 3519029, 6158300, 123166000, 1, $monsterID, 30000000, 50, 0);
			case 543:
				return new Monster(399, 1, 45699, 16029, 15894, 61696, 10236, 3525486, 6169600, 123392000, 1, $monsterID, 30000000, 50, 0);
			case 544:
				return new Monster(399, 3, 11500, 45783, 11446, 46473, 16412, 2124480, 3717840, 74356800, 1, $monsterID, 30000000, 50, 0);
			case 545:
				return new Monster(400, 2, 22890, 22999, 92214, 94307, 32482, 2160978, 3781711, 75634216, 1, $monsterID, 30000000, 50, 0);
			case 546:
				return new Monster(400, 1, 91946, 32214, 32077, 126269, 19492, 7233410, 12658467, 253169344, 1, $monsterID, 30000000, 50, 0);
			case 547:
				return new Monster(400, 3, 23083, 92115, 23029, 95112, 32629, 4358847, 7627982, 152559648, 1, $monsterID, 30000000, 50, 0);
			case 548:
				return new Monster(400, 3, 23126, 92283, 23071, 95286, 32688, 4366821, 7641938, 152838752, 1, $monsterID, 30000000, 50, 0);
			case 549:
				return new Monster(401, 3, 11672, 46467, 11617, 47177, 16651, 2167446, 3793031, 75860616, 1, $monsterID, 30000000, 50, 0);
			case 550:
				return new Monster(401, 2, 11583, 11693, 46992, 46801, 16654, 1075086, 1881400, 37628004, 1, $monsterID, 30000000, 50, 0);
			case 551:
				return new Monster(401, 1, 46637, 16354, 16216, 62975, 10441, 3616564, 6328988, 126579752, 1, $monsterID, 30000000, 50, 0);
			case 552:
				return new Monster(401, 1, 46721, 16383, 16245, 63089, 10460, 3623111, 6340444, 126808888, 1, $monsterID, 30000000, 50, 0);
			case 553:
				return new Monster(402, 2, 11679, 11790, 47381, 47195, 16795, 1086833, 1901958, 38039168, 1, $monsterID, 30000000, 50, 0);
			case 554:
				return new Monster(402, 3, 11811, 47024, 11756, 47746, 16853, 2199044, 3848328, 76966552, 1, $monsterID, 30000000, 50, 0);
			case 555:
				return new Monster(402, 2, 11722, 11833, 47552, 47366, 16855, 1090771, 1908850, 38176996, 1, $monsterID, 30000000, 50, 0);
			case 556:
				return new Monster(402, 2, 11743, 11854, 47638, 47452, 16886, 1092752, 1912316, 38246312, 1, $monsterID, 30000000, 50, 0);
			case 557:
				return new Monster(403, 1, 47412, 16626, 16487, 64035, 10605, 3695734, 6467535, 129350704, 1, $monsterID, 30000000, 50, 0);
			case 558:
				return new Monster(403, 1, 47497, 16656, 16517, 64150, 10624, 3702371, 6479150, 129583000, 1, $monsterID, 30000000, 50, 0);
			case 559:
				return new Monster(403, 1, 47582, 16686, 16546, 64265, 10643, 3709008, 6490765, 129815296, 1, $monsterID, 30000000, 50, 0);
			case 560:
				return new Monster(403, 2, 11861, 11973, 48115, 47934, 17052, 1106591, 1936534, 38730672, 1, $monsterID, 30000000, 50, 0);
			case 561:
				return new Monster(404, 3, 12028, 47887, 11972, 48632, 17161, 2250967, 3939192, 78783840, 1, $monsterID, 30000000, 50, 0);
			case 562:
				return new Monster(404, 2, 11937, 12049, 48422, 48246, 17163, 1116550, 1953963, 39079260, 1, $monsterID, 30000000, 50, 0);
			case 563:
				return new Monster(404, 3, 12071, 48058, 12014, 48805, 17222, 2258974, 3953205, 79064096, 1, $monsterID, 30000000, 50, 0);
			case 564:
				return new Monster(404, 2, 11979, 12092, 48594, 48419, 17225, 1120554, 1960970, 39219392, 1, $monsterID, 30000000, 50, 0);
			case 565:
				return new Monster(405, 2, 12034, 12148, 48816, 48646, 17300, 1128587, 1975028, 39500552, 1, $monsterID, 30000000, 50, 0);
			case 566:
				return new Monster(405, 3, 12169, 48450, 12112, 49208, 17359, 2283251, 3995690, 79913792, 1, $monsterID, 30000000, 50, 0);
			case 567:
				return new Monster(405, 3, 12190, 48535, 12134, 49295, 17390, 2287288, 4002754, 80055080, 1, $monsterID, 30000000, 50, 0);
			case 568:
				return new Monster(405, 3, 12212, 48621, 12155, $monsterID82, 17421, 2291325, 4009818, 80196368, 1, $monsterID, 30000000, 50, 0);
			case 569:
				return new Monster(406, 3, 12268, 48843, 12211, 49612, 17497, 2307667, 4038417, 80768336, 1, $monsterID, 30000000, 50, 0);
			case 570:
				return new Monster(406, 3, 12289, 48929, 12232, 49700, 17528, 2311760, 4045580, 80911600, 1, $monsterID, 30000000, 50, 0);
			case 571:
				return new Monster(406, 2, 12197, 12311, 49471, $monsterID07, 17530, 1146740, 2006795, 40135896, 1, $monsterID, 30000000, 50, 0);
			case 572:
				return new Monster(406, 1, 49100, 17217, 17074, 66331, 10977, 3856674, 6749179, 134983584, 1, $monsterID, 30000000, 50, 0);
			case 573:
				return new Monster(407, 3, 12388, $monsterID24, 12331, 50105, 17671, 2336325, 4088568, 81771360, 1, $monsterID, 30000000, 50, 0);
			case 574:
				return new Monster(407, 2, 12295, 12410, 49869, 49711, 17673, 1158976, 2028209, 40564176, 1, $monsterID, 30000000, 50, 0);
			case 575:
				return new Monster(407, 1, 49496, 17359, 17216, 66871, 11063, 3897624, 6820842, 136416832, 1, $monsterID, 30000000, 50, 0);
			case 576:
				return new Monster(407, 3, 12453, 49582, 12396, 50367, 17764, 2348541, 4109947, 82198944, 1, $monsterID, 30000000, 50, 0);
			case 577:
				return new Monster(408, 2, 12394, 12509, 50268, 50115, 17812, 1171259, 2049704, 40994072, 1, $monsterID, 30000000, 50, 0);
			case 578:
				return new Monster(408, 1, 49893, 17496, 17352, 67414, 11144, 3938904, 6893082, 137861632, 1, $monsterID, 30000000, 50, 0);
			case 579:
				return new Monster(408, 1, 49979, 17526, 17382, 67531, 11163, 3945740, 6905045, 138100896, 1, $monsterID, 30000000, 50, 0);
			case 580:
				return new Monster(408, 3, 12574, 50066, 12516, 50864, 17934, 2377529, 4160675, 83213504, 1, $monsterID, 30000000, 50, 0);
			case 581:
				return new Monster(409, 1, 50291, 17639, 17494, 67959, 11231, 3980456, 6965798, 139315952, 1, $monsterID, 30000000, 50, 0);
			case 582:
				return new Monster(409, 2, 12536, 12653, 50844, 50697, 18019, 1187758, 2078577, 41571540, 1, $monsterID, 30000000, 50, 0);
			case 583:
				return new Monster(409, 2, 12558, 12674, 50931, 50784, 18050, 1189797, 2082144, 41642880, 1, $monsterID, 30000000, 50, 0);
			case 584:
				return new Monster(409, 3, 12696, 50551, 12638, 51362, 18110, 2406677, 4211684, 84233680, 1, $monsterID, 30000000, 50, 0);
			case 585:
				return new Monster(410, 1, 50778, 17807, 17661, 68624, 11337, 4029209, 7051116, 141022320, 1, $monsterID, 30000000, 50, 0);
			case 586:
				return new Monster(410, 2, 12658, 12775, 51334, 51193, 18189, 1202304, 2104032, 42080648, 1, $monsterID, 30000000, 50, 0);
			case 587:
				return new Monster(410, 1, 50952, 17868, 17722, 68859, 11376, 4043007, 7075262, 141505248, 1, $monsterID, 30000000, 50, 0);
			case 588:
				return new Monster(410, 1, 51038, 17899, 17752, 68976, 11395, 4049877, 7087284, 141745680, 1, $monsterID, 30000000, 50, 0);
			case 589:
				return new Monster(411, 2, 12758, 12876, 51738, 51603, 18330, 1214882, 2126044, 42520872, 1, $monsterID, 30000000, 50, 0);
			case 590:
				return new Monster(411, 2, 12779, 12897, 51826, 51692, 18361, 1216977, 2129710, 42594208, 1, $monsterID, 30000000, 50, 0);
			case 591:
				return new Monster(411, 1, 51441, 18037, 17890, 69527, 11483, 4092160, 7161281, 143225616, 1, $monsterID, 30000000, 50, 0);
			case 592:
				return new Monster(411, 1, 51528, 18068, 17920, 69644, 11503, 4099047, 7173332, 143466640, 1, $monsterID, 30000000, 50, 0);
			case 593:
				return new Monster(412, 3, 12999, 51757, 12939, 52602, 18537, 2482814, 4344925, 86898504, 1, $monsterID, 30000000, 50, 0);
			case 594:
				return new Monster(412, 3, 13020, 51844, 12961, 52690, 18568, 2486968, 4352194, 87043880, 1, $monsterID, 30000000, 50, 0);
			case 595:
				return new Monster(412, 1, 51932, 18213, 18064, 70197, 11591, 4141623, 7247840, 144956800, 1, $monsterID, 30000000, 50, 0);
			case 596:
				return new Monster(412, 3, 13064, 52019, 13005, 52868, 18631, 2495370, 4366897, 87337936, 1, $monsterID, 30000000, 50, 0);
			case 597:
				return new Monster(413, 1, 52249, 18322, 18173, 70634, 11653, 4177497, 7310619, 146212384, 1, $monsterID, 30000000, 50, 0);
			case 598:
				return new Monster(413, 1, 52337, 18353, 18203, 70752, 11673, 4184475, 7322832, 146456640, 1, $monsterID, 30000000, 50, 0);
			case 599:
				return new Monster(413, 3, 13166, 52424, 13106, 53284, 18773, 2521094, 4411915, 88238304, 1, $monsterID, 30000000, 50, 0);
			case 600:
				return new Monster(413, 3, 13188, 52512, 13128, 53374, 18804, 2525353, 4419367, 88387344, 1, $monsterID, 30000000, 50, 0);
			case 601:
				return new Monster(414, 3, 13246, 52744, 13186, 53614, 18889, 2542835, 4449962, 88999240, 1, $monsterID, 30000000, 50, 0);
			case 602:
				return new Monster(414, 3, 13268, 52832, 13208, 53703, 18921, 2547056, 4457349, 89146976, 1, $monsterID, 30000000, 50, 0);
			case 603:
				return new Monster(414, 1, 52919, 18560, 18410, 71546, 11801, 4241656, 7422898, 148457952, 1, $monsterID, 30000000, 50, 0);
			case 604:
				return new Monster(414, 2, 13191, 13312, 53490, 53375, 18954, 1265750, 2215062, 44301248, 1, $monsterID, 30000000, 50, 0);
			case 605:
				return new Monster(415, 1, 53240, 18670, 18519, 71987, 11870, 4278085, 7486648, 149732960, 1, $monsterID, 30000000, 50, 0);
			case 606:
				return new Monster(415, 2, 13271, 13393, 53813, 53703, 19065, 1276597, 2234045, 44680896, 1, $monsterID, 30000000, 50, 0);
			case 607:
				return new Monster(415, 1, 53416, 18732, 18580, 72224, 11909, 4292169, 7511296, 150225920, 1, $monsterID, 30000000, 50, 0);
			case 608:
				return new Monster(415, 3, 13437, 53504, 13376, 54392, 19158, 2585951, 4525414, 90508288, 1, $monsterID, 30000000, 50, 0);
			case 609:
				return new Monster(416, 1, 53738, 18842, 18690, 72667, 11979, 4328877, 7575534, 151510688, 1, $monsterID, 30000000, 50, 0);
			case 610:
				return new Monster(416, 1, 53826, 18873, 18721, 72786, 11999, 4335966, 7587941, 151758816, 1, $monsterID, 30000000, 50, 0);
			case 611:
				return new Monster(416, 3, 13540, 53915, 13479, 54814, 19301, 2612279, 4571488, 91429752, 1, $monsterID, 30000000, 50, 0);
			case 612:
				return new Monster(416, 1, 54003, 18935, 18782, 73025, 12038, 4350203, 7612856, 152257120, 1, $monsterID, 30000000, 50, 0);
			case 613:
				return new Monster(417, 3, 13621, 54238, 13560, 55148, 19420, 2634499, 4610373, 92207456, 1, $monsterID, 30000000, 50, 0);
			case 614:
				return new Monster(417, 2, 13520, 13643, 54818, 54722, 19421, 1307074, 2287380, 45747592, 1, $monsterID, 30000000, 50, 0);
			case 615:
				return new Monster(417, 2, 13542, 13665, 54907, 54811, 19452, 1309200, 2291100, 45821996, 1, $monsterID, 30000000, 50, 0);
			case 616:
				return new Monster(417, 1, 54504, 19114, 18960, 73703, 12148, 4401122, 7701963, 154039264, 1, $monsterID, 30000000, 50, 0);
			case 617:
				return new Monster(418, 3, 13747, 54740, 13685, 55664, 19596, 2665510, 4664643, 93292864, 1, $monsterID, 30000000, 50, 0);
			case 618:
				return new Monster(418, 3, 13769, 54829, 13707, 55754, 19628, 2669820, 4672185, 93443704, 1, $monsterID, 30000000, 50, 0);
			case 619:
				return new Monster(418, 3, 13791, 54918, 13729, 55843, 19659, 2674082, 4679643, 93592864, 1, $monsterID, 30000000, 50, 0);
			case 620:
				return new Monster(418, 2, 13690, 13814, 55502, 55413, 19660, 1326746, 2321805, 46436096, 1, $monsterID, 30000000, 50, 0);
			case 621:
				return new Monster(419, 3, 13873, 55244, 13811, 56180, 19779, 2696640, 4719120, 94382400, 1, $monsterID, 30000000, 50, 0);
			case 622:
				return new Monster(419, 3, 13895, 55333, 13833, 56272, 19811, 2701056, 4726848, 94536960, 1, $monsterID, 30000000, 50, 0);
			case 623:
				return new Monster(419, 1, 55422, 19438, 19282, 74960, 12342, 4497600, 7870800, 157416000, 1, $monsterID, 30000000, 50, 0);
			case 624:
				return new Monster(419, 3, 13940, 55511, 13878, 56452, 19874, 2709696, 4741968, 94839360, 1, $monsterID, 30000000, 50, 0);
			case 625:
				return new Monster(420, 2, 13875, 14000, 56250, 56175, 19925, 1351410, 2364968, 47299352, 1, $monsterID, 30000000, 50, 0);
			case 626:
				return new Monster(420, 2, 13897, 14022, 56340, 56265, 19957, 1353575, 2368756, 47375128, 1, $monsterID, 30000000, 50, 0);
			case 627:
				return new Monster(420, 3, 14045, 55928, 13982, 56882, 20020, 2736837, 4789464, 95789288, 1, $monsterID, 30000000, 50, 0);
			case 628:
				return new Monster(420, 3, 14067, 56018, 14004, 56972, 20052, 2741167, 4797042, 95940848, 1, $monsterID, 30000000, 50, 0);
			case 629:
				return new Monster(421, 1, 56258, 19725, 19568, 76104, 12523, 4587984, 8028972, 160579440, 1, $monsterID, 30000000, 50, 0);
			case 630:
				return new Monster(421, 1, 56347, 19757, 19599, 76225, 12543, 4595279, 8041738, 160834752, 1, $monsterID, 30000000, 50, 0);
			case 631:
				return new Monster(421, 2, 14046, 14172, 56941, 56873, 20167, 1371452, 2400041, 48000812, 1, $monsterID, 30000000, 50, 0);
			case 632:
				return new Monster(421, 2, 14068, 14195, 57032, 56964, 20199, 1373646, 2403881, 48077616, 1, $monsterID, 30000000, 50, 0);
			case 633:
				return new Monster(422, 2, 14129, 14255, 57274, 57213, 20288, 1382920, 2420110, 48402200, 1, $monsterID, 30000000, 50, 0);
			case 634:
				return new Monster(422, 3, 14278, 56857, 14214, 57836, 20351, 2795957, 4892926, 97858512, 1, $monsterID, 30000000, 50, 0);
			case 635:
				return new Monster(422, 2, 14173, 14300, 57455, 57394, 20352, 1387295, 2427766, 48555324, 1, $monsterID, 30000000, 50, 0);
			case 636:
				return new Monster(422, 3, 14323, 57036, 14259, 58019, 20416, 2804804, 4908407, 98168144, 1, $monsterID, 30000000, 50, 0);
			case 637:
				return new Monster(423, 2, 14256, 14383, 57789, 57735, 20467, 1398837, 2447964, 48959280, 1, $monsterID, 30000000, 50, 0);
			case 638:
				return new Monster(423, 1, 57369, 20116, 19957, 77621, 12760, 4701615, 8227826, 164556512, 1, $monsterID, 30000000, 50, 0);
			case 639:
				return new Monster(423, 1, 57459, 20148, 19988, 77743, 12780, 4709005, 8240758, 164815168, 1, $monsterID, 30000000, 50, 0);
			case 640:
				return new Monster(423, 1, 57549, 20179, 20019, 77865, 12800, 4716394, 8253690, 165073792, 1, $monsterID, 30000000, 50, 0);
			case 641:
				return new Monster(424, 1, 57793, 20268, 20108, 78202, 12852, 4747979, 8308962, 166179248, 1, $monsterID, 30000000, 50, 0);
			case 642:
				return new Monster(424, 2, 14406, 14535, 58396, 58351, 20685, 1417096, 2479918, 49598352, 1, $monsterID, 30000000, 50, 0);
			case 643:
				return new Monster(424, 2, 14429, 14558, 58487, 58441, 20717, 1419281, 2483742, 49674848, 1, $monsterID, 30000000, 50, 0);
			case 644:
				return new Monster(424, 1, 58063, 20363, 20202, 78567, 12912, 4770139, 8347744, 166954880, 1, $monsterID, 30000000, 50, 0);
			case 645:
				return new Monster(425, 2, 14513, 14642, 58824, 58785, 20834, 1430995, 2504241, 50084820, 1, $monsterID, 30000000, 50, 0);
			case 646:
				return new Monster(425, 3, 14664, 58398, 14600, 59420, 20898, 2892905, 5062584, 101251680, 1, $monsterID, 30000000, 50, 0);
			case 647:
				return new Monster(425, 3, 14687, 58489, 14622, 59511, 20930, 2897336, 5070337, 101406744, 1, $monsterID, 30000000, 50, 0);
			case 648:
				return new Monster(425, 2, 14580, 14710, 59098, 59058, 20930, 1437640, 2515871, 50317416, 1, $monsterID, 30000000, 50, 0);
			case 649:
				return new Monster(426, 3, 14771, 58825, 14706, 59858, 21047, 2921070, 5111873, 102237464, 1, $monsterID, 30000000, 50, 0);
			case 650:
				return new Monster(426, 2, 14664, 14794, 59436, 59405, 21047, 1449482, 2536594, 50731872, 1, $monsterID, 30000000, 50, 0);
			case 651:
				return new Monster(426, 1, 59007, 20689, 20526, 79859, 13118, 4871399, 8524948, 170498960, 1, $monsterID, 30000000, 50, 0);
			case 652:
				return new Monster(426, 3, 14840, 59097, 14774, 60136, 21144, 2934637, 5135614, 102712288, 1, $monsterID, 30000000, 50, 0);
			case 653:
				return new Monster(427, 2, 14771, 14901, 59867, 59844, 21203, 1463613, 2561323, 51226464, 1, $monsterID, 30000000, 50, 0);
			case 654:
				return new Monster(427, 1, 59436, 20843, 20679, 80447, 13211, 4918759, 8607829, 172156576, 1, $monsterID, 30000000, 50, 0);
			case 655:
				return new Monster(427, 1, 59526, 20875, 20711, 80570, 13231, 4926280, 8620990, 172419808, 1, $monsterID, 30000000, 50, 0);
			case 656:
				return new Monster(427, 2, 14839, 14970, 60142, 60119, 21300, 1470339, 2573093, 51461864, 1, $monsterID, 30000000, 50, 0);
			case 657:
				return new Monster(428, 1, 59866, 20991, 20827, 81037, 13298, 4966411, 8691218, 173824368, 1, $monsterID, 30000000, 50, 0);
			case 658:
				return new Monster(428, 1, 59957, 21023, 20859, 81160, 13318, 4973948, 8704410, 174088192, 1, $monsterID, 30000000, 50, 0);
			case 659:
				return new Monster(428, 2, 14946, 15078, 60575, 60560, 21450, 1484585, 2598024, 51960480, 1, $monsterID, 30000000, 50, 0);
			case 660:
				return new Monster(428, 2, 14969, 15101, 60667, 60651, 21483, 1486816, 2601928, 52038560, 1, $monsterID, 30000000, 50, 0);
			case 661:
				return new Monster(429, 3, 15163, 60389, 15097, 61465, 21608, 3020566, 5285990, 105719800, 1, $monsterID, 30000000, 50, 0);
			case 662:
				return new Monster(429, 3, 15186, 60480, 15120, 61558, 21641, 3025136, 5293988, 105879760, 1, $monsterID, 30000000, 50, 0);
			case 663:
				return new Monster(429, 2, 15077, 15209, 61102, 61094, 21640, 1501167, 2627042, 52540840, 1, $monsterID, 30000000, 50, 0);
			case 664:
				return new Monster(429, 2, 15099, 15232, 61194, 61187, 21673, 1503452, 2631041, 52620820, 1, $monsterID, 30000000, 50, 0);
			case 665:
				return new Monster(430, 2, 15162, 15295, 61446, 61446, 21759, 1513327, 2648323, 52966452, 1, $monsterID, 30000000, 50, 0);
			case 666:
				return new Monster(430, 3, 15318, 61006, 15251, 62098, 21825, 3058770, 5352848, 107056952, 1, $monsterID, 30000000, 50, 0);
			case 667:
				return new Monster(430, 3, 15341, 61097, 15274, 62192, 21858, 3063400, 5360950, 107219008, 1, $monsterID, 30000000, 50, 0);
			case 668:
				return new Monster(430, 1, 61189, 21456, 21289, 82836, 13587, 5100331, 8925579, 178511584, 1, $monsterID, 30000000, 50, 0);
			case 669:
				return new Monster(431, 3, 15427, 61441, 15360, 62546, 21977, 3087985, 5403974, 108079488, 1, $monsterID, 30000000, 50, 0);
			case 670:
				return new Monster(431, 1, 61533, 21574, 21406, 83308, 13661, 5141294, 8997264, 179945280, 1, $monsterID, 30000000, 50, 0);
			case 671:
				return new Monster(431, 3, 15473, 61625, 15406, 62733, 22042, 3097218, 5420131, 108402624, 1, $monsterID, 30000000, 50, 0);
			case 672:
				return new Monster(431, 1, 61716, 21638, 21470, 83557, 13702, 5156661, 9024156, 180483120, 1, $monsterID, 30000000, 50, 0);
			case 673:
				return new Monster(432, 1, 61970, 21731, 21563, 83908, 13756, 5190309, 9083041, 181660816, 1, $monsterID, 30000000, 50, 0);
			case 674:
				return new Monster(432, 2, 15448, 15583, 62601, 62618, 22168, 1549348, 2711359, 54227188, 1, $monsterID, 30000000, 50, 0);
			case 675:
				return new Monster(432, 1, 62154, 21796, 21627, 84158, 13797, 5205773, 9110103, 182202064, 1, $monsterID, 30000000, 50, 0);
			case 676:
				return new Monster(432, 3, 15629, 62246, 15562, 63371, 22267, 3135959, 5487929, 109758576, 1, $monsterID, 30000000, 50, 0);
			case 677:
				return new Monster(433, 3, 15693, 62501, 15625, 63635, 22355, 3156296, 5523518, 110470360, 1, $monsterID, 30000000, 50, 0);
			case 678:
				return new Monster(433, 2, 15580, 15716, 63135, 63160, 22354, 1566368, 2741144, 54822880, 1, $monsterID, 30000000, 50, 0);
			case 679:
				return new Monster(433, 1, 62685, 21979, 21809, 84884, 13906, 5262808, 9209914, 184198272, 1, $monsterID, 30000000, 50, 0);
			case 680:
				return new Monster(433, 1, 62778, 22012, 21842, 85009, 13926, 5270558, 9223477, 184469536, 1, $monsterID, 30000000, 50, 0);
			case 681:
				return new Monster(434, 3, 15826, 63033, 15758, 64183, 22548, 3190812, 5583921, 111678416, 1, $monsterID, 30000000, 50, 0);
			case 682:
				return new Monster(434, 3, 15850, 63126, 15781, 64277, 22581, 3195485, 5592099, 111841984, 1, $monsterID, 30000000, 50, 0);
			case 683:
				return new Monster(434, 3, 15873, 63218, 15805, 64371, 22614, 3200158, 5600277, 112005536, 1, $monsterID, 30000000, 50, 0);
			case 684:
				return new Monster(434, 3, 15896, 63311, 15828, 64466, 22647, 3204881, 5608542, 112170840, 1, $monsterID, 30000000, 50, 0);
			case 685:
				return new Monster(435, 3, 15960, 63568, 15892, 64733, 22735, 3225553, 5644718, 112894352, 1, $monsterID, 30000000, 50, 0);
			case 686:
				return new Monster(435, 2, 15847, 15984, 64210, 64251, 22734, 1600768, 2801344, 56026872, 1, $monsterID, 30000000, 50, 0);
			case 687:
				return new Monster(435, 1, 63754, 22355, 22183, 86346, 14138, 5378122, 9411714, 188234272, 1, $monsterID, 30000000, 50, 0);
			case 688:
				return new Monster(435, 1, 63846, 22388, 22216, 86472, 14159, 5385970, 9425448, 188508960, 1, $monsterID, 30000000, 50, 0);
			case 689:
				return new Monster(436, 1, 64105, 22475, 22303, 86829, 14214, 5420610, 9486068, 189721360, 1, $monsterID, 30000000, 50, 0);
			case 690:
				return new Monster(436, 2, 15980, 16118, 64750, 64800, 22922, 1618149, 2831760, 56635200, 1, $monsterID, 30000000, 50, 0);
			case 691:
				return new Monster(436, 2, 16004, 16142, 64843, 64893, 22955, 1620471, 2835824, 56716480, 1, $monsterID, 30000000, 50, 0);
			case 692:
				return new Monster(436, 1, 64384, 22573, 22400, 87207, 14276, 5444208, 9527365, 190547296, 1, $monsterID, 30000000, 50, 0);
			case 693:
				return new Monster(437, 1, 64643, 22668, 22495, 87566, 14331, 5479130, 9588477, 191769536, 1, $monsterID, 30000000, 50, 0);
			case 694:
				return new Monster(437, 1, 64736, 22701, 22527, 87692, 14352, 5487013, 9602274, 192045472, 1, $monsterID, 30000000, 50, 0);
			case 695:
				return new Monster(437, 1, 64830, 22733, 22560, 87818, 14373, 5494898, 9616071, 192321424, 1, $monsterID, 30000000, 50, 0);
			case 696:
				return new Monster(437, 1, 64923, 22766, 22592, 87945, 14393, 5502844, 9629978, 192599552, 1, $monsterID, 30000000, 50, 0);
			case 697:
				return new Monster(438, 2, 16226, 16366, 65741, 65808, 23273, 1650841, 2888971, 57779424, 1, $monsterID, 30000000, 50, 0);
			case 698:
				return new Monster(438, 1, 65277, 22887, 22713, 88432, 14463, 5545950, 9705412, 194108240, 1, $monsterID, 30000000, 50, 0);
			case 699:
				return new Monster(438, 1, 65370, 22920, 22745, 88558, 14483, 5553852, 9719241, 194384816, 1, $monsterID, 30000000, 50, 0);
			case 700:
				return new Monster(438, 2, 16296, 16436, 66024, 66091, 23373, 1657940, 2901395, 58027896, 1, $monsterID, 30000000, 50, 0);
			case 701:
				return new Monster(439, 1, 65726, 23049, 22874, 89047, 14560, 5597240, 9795170, 195903392, 1, $monsterID, 30000000, 50, 0);
			case 702:
				return new Monster(439, 1, 65820, 23082, 22906, 89174, 14581, 5605223, 9809140, 196182800, 1, $monsterID, 30000000, 50, 0);
			case 703:
				return new Monster(439, 1, 65913, 23115, 22939, 89301, 14601, 5613206, 9823110, 196462208, 1, $monsterID, 30000000, 50, 0);
			case 704:
				return new Monster(439, 2, 16431, 16572, 66570, 66647, 23570, 1675696, 2932468, 58649360, 1, $monsterID, 30000000, 50, 0);
			case 705:
				return new Monster(440, 1, 66270, 23237, 23061, 89792, 14678, 5656896, 9899568, 197991360, 1, $monsterID, 30000000, 50, 0);
			case 706:
				return new Monster(440, 1, 66364, 23270, 23093, 89920, 14699, 5664960, 9913680, 198273600, 1, $monsterID, 30000000, 50, 0);
			case 707:
				return new Monster(440, 2, 16544, 16685, 67024, 67109, 23727, 1691147, 2959507, 59190136, 1, $monsterID, 30000000, 50, 0);
			case 708:
				return new Monster(440, 1, 66552, 23336, 23159, 90174, 14741, 5680962, 9941683, 198833664, 1, $monsterID, 30000000, 50, 0);
			case 709:
				return new Monster(441, 1, 66816, 23425, 23248, 90540, 14797, 5716955, 10004670, 200093408, 1, $monsterID, 30000000, 50, 0);
			case 710:
				return new Monster(441, 1, 66910, 23458, 23281, 90668, 14818, 5725037, 10018814, 200376288, 1, $monsterID, 30000000, 50, 0);
			case 711:
				return new Monster(441, 1, 67005, 23491, 23314, 90796, 14839, 5733119, 10032958, 200659168, 1, $monsterID, 30000000, 50, 0);
			case 712:
				return new Monster(441, 2, 16704, 16846, 67668, 67763, 23952, 1711500, 2995125, 59902492, 1, $monsterID, 30000000, 50, 0);
			case 713:
				return new Monster(442, 1, 67364, 23622, 23443, 91283, 14916, 5776910, 10109592, 202191840, 1, $monsterID, 30000000, 50, 0);
			case 714:
				return new Monster(442, 2, 16793, 16936, 68030, 68132, 24083, 1724713, 3018248, 60364952, 1, $monsterID, 30000000, 50, 0);
			case 715:
				return new Monster(442, 3, 16960, 67553, 16888, 68829, 24153, 3484714, 6098250, 121964992, 1, $monsterID, 30000000, 50, 0);
			case 716:
				return new Monster(442, 1, 67648, 23721, 23542, 91667, 14979, 5801211, 10152120, 203042400, 1, $monsterID, 30000000, 50, 0);
			case 717:
				return new Monster(443, 2, 16907, 17050, 68488, 68600, 24242, 1740480, 3045840, 60916800, 1, $monsterID, 30000000, 50, 0);
			case 718:
				return new Monster(443, 1, 68009, 23845, 23665, 92165, 15049, 5845894, 10230315, 204606304, 1, $monsterID, 30000000, 50, 0);
			case 719:
				return new Monster(443, 1, 68104, 23878, 23698, 92293, 15070, 5854013, 10244523, 204890464, 1, $monsterID, 30000000, 50, 0);
			case 720:
				return new Monster(443, 2, 16978, 17122, 68774, 68886, 24343, 1747736, 3058538, 61170768, 1, $monsterID, 30000000, 50, 0);
			case 721:
				return new Monster(444, 2, 17044, 17189, 69043, 69165, 24442, 1758767, 3077842, 61556848, 1, $monsterID, 30000000, 50, 0);
			case 722:
				return new Monster(444, 3, 17212, 68561, 17140, 69867, 24512, 3553236, 6218163, 124363264, 1, $monsterID, 30000000, 50, 0);
			case 723:
				return new Monster(444, 2, 17092, 17236, 69234, 69356, 24510, 1763624, 3086342, 61726840, 1, $monsterID, 30000000, 50, 0);
			case 724:
				return new Monster(444, 3, 17260, 68751, 17188, 70060, 24580, 3563051, 6235340, 124706800, 1, $monsterID, 30000000, 50, 0);
			case 725:
				return new Monster(445, 3, 17328, 69020, 17255, 70340, 24672, 3585330, 6274328, 125486560, 1, $monsterID, 30000000, 50, 0);
			case 726:
				return new Monster(445, 2, 17206, 17351, 69696, 69827, 24669, 1779591, 3114284, 62285684, 1, $monsterID, 30000000, 50, 0);
			case 727:
				return new Monster(445, 3, 17375, 69210, 17303, 70534, 24740, 3595219, 6291633, 125832656, 1, $monsterID, 30000000, 50, 0);
			case 728:
				return new Monster(445, 1, 69306, 24301, 24119, 93937, 15332, 5985129, 10473975, 209479504, 1, $monsterID, 30000000, 50, 0);
			case 729:
				return new Monster(446, 1, 69576, 24392, 24210, 94311, 15389, 6022431, 10539254, 210785088, 1, $monsterID, 30000000, 50, 0);
			case 730:
				return new Monster(446, 1, 69671, 24426, 24243, 94440, 15410, 6030669, 10553670, 211073408, 1, $monsterID, 30000000, 50, 0);
			case 731:
				return new Monster(446, 2, 17369, 17515, 70351, 70492, 24898, 1800567, 3150992, 63019848, 1, $monsterID, 30000000, 50, 0);
			case 732:
				return new Monster(446, 3, 17539, 69862, 17466, 71203, 24969, 3637456, 6365548, 127310960, 1, $monsterID, 30000000, 50, 0);
			case 733:
				return new Monster(447, 3, 17607, 70133, 17533, 71485, 25069, 3660032, 6405056, 128101120, 1, $monsterID, 30000000, 50, 0);
			case 734:
				return new Monster(447, 3, 17631, 70229, 17557, 71583, 25103, 3665050, 6413837, 128276736, 1, $monsterID, 30000000, 50, 0);
			case 735:
				return new Monster(447, 2, 17508, 17655, 70913, 71063, 25100, 1819213, 3183622, 63672448, 1, $monsterID, 30000000, 50, 0);
			case 736:
				return new Monster(447, 1, 70420, 24693, 24509, 95464, 15574, 6109696, 10691968, 213839360, 1, $monsterID, 30000000, 50, 0);
			case 737:
				return new Monster(448, 3, 17747, 70693, 17673, 72060, 25264, 3697707, 6470988, 129419760, 1, $monsterID, 30000000, 50, 0);
			case 738:
				return new Monster(448, 2, 17623, 17771, 71379, 71539, 25262, 1835486, 3212101, 64242024, 1, $monsterID, 30000000, 50, 0);
			case 739:
				return new Monster(448, 1, 70885, 24853, 24668, 96101, 15667, 6164193, 10787338, 215746752, 1, $monsterID, 30000000, 50, 0);
			case 740:
				return new Monster(448, 3, 17819, 70981, 17745, 72354, 25367, 3712794, 6497389, 129947784, 1, $monsterID, 30000000, 50, 0);
			case 741:
				return new Monster(449, 3, 17888, 71255, 17814, 72639, 25468, 3735720, 6537510, 130750200, 1, $monsterID, 30000000, 50, 0);
			case 742:
				return new Monster(449, 2, 17763, 17912, 71944, 72114, 25465, 1854360, 3245130, 64902600, 1, $monsterID, 30000000, 50, 0);
			case 743:
				return new Monster(449, 1, 71447, 25054, 24868, 96871, 15789, 6227421, 10897987, 217959744, 1, $monsterID, 30000000, 50, 0);
			case 744:
				return new Monster(449, 3, 17960, 71543, 17886, 72933, 25571, 3750840, 6563970, 131279400, 1, $monsterID, 30000000, 50, 0);
			case 745:
				return new Monster(450, 3, 18029, 71818, 17955, 73219, 25665, 3773916, 6604354, 132087072, 1, $monsterID, 30000000, 50, 0);
			case 746:
				return new Monster(450, 1, 71914, 25215, 25028, 97514, 15890, 6282688, 10994703, 219894064, 1, $monsterID, 30000000, 50, 0);
			case 747:
				return new Monster(450, 1, 72011, 25249, 25062, 97644, 15911, 6291063, 11009361, 220187216, 1, $monsterID, 30000000, 50, 0);
			case 748:
				return new Monster(450, 3, 18102, 72107, 18027, 73514, 25769, 3789122, 6630963, 132619256, 1, $monsterID, 30000000, 50, 0);
			case 749:
				return new Monster(450, 1, 72204, 25316, 25129, 97905, 15954, 6307879, 11038789, 220775776, 1, $monsterID, 30000000, 50, 0);
			case 750:
				return new Monster(451, 1, 72480, 25410, 25222, 98288, 16012, 6346597, 11106544, 222130880, 1, $monsterID, 30000000, 50, 0);
			case 751:
				return new Monster(451, 1, 72577, 25444, 25256, 98419, 16034, 6355056, 11121347, 222426944, 1, $monsterID, 30000000, 50, 0);
			case 752:
				return new Monster(451, 3, 18244, 72673, 18168, 74096, 25967, 3827588, 6698278, 133965568, 1, $monsterID, 30000000, 50, 0);
			case 753:
				return new Monster(451, 2, 18117, 18268, 73372, 73562, 25963, 1900001, 3325002, 66500048, 1, $monsterID, 30000000, 50, 0);
			case 754:
				return new Monster(451, 3, 18292, 72867, 18217, 74293, 26036, 3837764, 6716087, 134321744, 1, $monsterID, 30000000, 50, 0);
			case 755:
				return new Monster(452, 3, 18362, 73144, 18286, 74582, 26138, 3861217, 6757130, 135142592, 1, $monsterID, 30000000, 50, 0);
			case 756:
				return new Monster(452, 2, 18235, 18386, 73846, 74046, 26135, 1916734, 3354284, 67085676, 1, $monsterID, 30000000, 50, 0);
			case 757:
				return new Monster(452, 3, 18410, 73338, 18335, 74780, 26207, 3871467, 6775068, 135501360, 1, $monsterID, 30000000, 50, 0);
			case 758:
				return new Monster(452, 3, 18435, 73435, 18359, 74879, 26242, 3876593, 6784038, 135680752, 1, $monsterID, 30000000, 50, 0);
			case 759:
				return new Monster(452, 2, 18307, 18459, 74139, 74340, 26239, 1924344, 3367602, 67352040, 1, $monsterID, 30000000, 50, 0);
			case 760:
				return new Monster(453, 2, 18377, 18529, 74419, 74629, 26334, 1936090, 3388157, 67763136, 1, $monsterID, 30000000, 50, 0);
			case 761:
				return new Monster(453, 1, 73908, 25912, 25722, 100240, 16316, 6501280, 11377240, 227544800, 1, $monsterID, 30000000, 50, 0);
			case 762:
				return new Monster(453, 2, 18425, 18578, 74615, 74825, 26403, 1941174, 3397055, 67941104, 1, $monsterID, 30000000, 50, 0);
			case 763:
				return new Monster(453, 1, 74103, 25980, 25789, 100504, 16359, 6518402, 11407204, 228144080, 1, $monsterID, 30000000, 50, 0);
			case 764:
				return new Monster(453, 2, 18474, 18626, 74811, 75021, 26473, 1946259, 3405954, 68119072, 1, $monsterID, 30000000, 50, 0);
			case 765:
				return new Monster(454, 1, 74480, 26117, 25926, 101016, 16440, 6566040, 11490570, 229811392, 1, $monsterID, 30000000, 50, 0);
			case 766:
				return new Monster(454, 1, 74578, 26151, 25960, 101149, 16461, 6574685, 11505698, 230113968, 1, $monsterID, 30000000, 50, 0);
			case 767:
				return new Monster(454, 3, 18745, 74675, 18669, 76154, 26684, 3960008, 6930014, 138600288, 1, $monsterID, 30000000, 50, 0);
			case 768:
				return new Monster(454, 1, 74772, 26220, 26028, 101413, 16504, 6591845, 11535729, 230714576, 1, $monsterID, 30000000, 50, 0);
			case 769:
				return new Monster(454, 1, 74870, 26254, 26061, 101544, 16526, 6600360, 11550630, 231012608, 1, $monsterID, 30000000, 50, 0);
			case 770:
				return new Monster(455, 3, 18865, 75152, 18788, 76646, 26850, 3994352, 6990115, 139802304, 1, $monsterID, 30000000, 50, 0);
			case 771:
				return new Monster(455, 2, 18735, 18889, 75866, 76098, 26846, 1982896, 3470069, 69401376, 1, $monsterID, 30000000, 50, 0);
			case 772:
				return new Monster(455, 3, 18914, 75347, 18837, 76845, 26920, 4004722, 7008264, 140165280, 1, $monsterID, 30000000, 50, 0);
			case 773:
				return new Monster(455, 2, 18784, 18939, 76063, 76295, 26916, 1988030, 3479052, 69581040, 1, $monsterID, 30000000, 50, 0);
			case 774:
				return new Monster(455, 3, 18963, 75542, 18886, 77044, 26989, 4015093, 7026413, 140528256, 1, $monsterID, 30000000, 50, 0);
			case 775:
				return new Monster(456, 2, 18879, 19034, 76446, 76688, 27048, 2002652, 3504642, 70092832, 1, $monsterID, 30000000, 50, 0);
			case 776:
				return new Monster(456, 3, 19059, 75924, 18981, 77439, 27121, 4044528, 7077925, 141558496, 1, $monsterID, 30000000, 50, 0);
			case 777:
				return new Monster(456, 1, 76022, 26651, 26457, 103124, 16775, 6732524, 11781917, 235638336, 1, $monsterID, 30000000, 50, 0);
			case 778:
				return new Monster(456, 2, 18952, 19108, 76742, 76985, 27152, 2010408, 3518214, 70364288, 1, $monsterID, 30000000, 50, 0);
			case 779:
				return new Monster(456, 2, 18976, 19132, 76841, 77084, 27187, 2012994, 3522739, 70454776, 1, $monsterID, 30000000, 50, 0);
			case 780:
				return new Monster(457, 1, 76502, 26824, 26629, 103784, 16879, 6790439, 11883268, 237665360, 1, $monsterID, 30000000, 50, 0);
			case 781:
				return new Monster(457, 2, 19072, 19228, 77225, 77478, 27327, 2027710, 3548492, 70969848, 1, $monsterID, 30000000, 50, 0);
			case 782:
				return new Monster(457, 3, 19253, 76699, 19175, 78234, 27401, 4094991, 7166234, 143324688, 1, $monsterID, 30000000, 50, 0);
			case 783:
				return new Monster(457, 3, 19277, 76797, 19199, 78334, 27436, 4100225, 7175394, 143507888, 1, $monsterID, 30000000, 50, 0);
			case 784:
				return new Monster(457, 2, 19145, 19302, 77522, 77776, 27432, 2035509, 3562141, 71242816, 1, $monsterID, 30000000, 50, 0);
			case 785:
				return new Monster(458, 3, 19374, 77181, 19295, 78732, 27569, 4130056, 7227598, 144551952, 1, $monsterID, 30000000, 50, 0);
			case 786:
				return new Monster(458, 2, 19241, 19398, 77908, 78173, 27565, 2050366, 3588141, 71762816, 1, $monsterID, 30000000, 50, 0);
			case 787:
				return new Monster(458, 1, 77378, 27128, 26931, 104979, 17062, 6883623, 12046340, 240926800, 1, $monsterID, 30000000, 50, 0);
			case 788:
				return new Monster(458, 2, 19290, 19448, 78107, 78371, 27635, 2055559, 3597229, 71944576, 1, $monsterID, 30000000, 50, 0);
			case 789:
				return new Monster(458, 1, 77574, 27197, 27000, 105247, 17106, 6901196, 12077094, 241541872, 1, $monsterID, 30000000, 50, 0);
			case 790:
				return new Monster(459, 2, 19387, 19545, 78494, 78769, 27776, 2070499, 3623374, 72467480, 1, $monsterID, 30000000, 50, 0);
			case 791:
				return new Monster(459, 3, 19569, 77961, 19490, 79533, 27851, 4181163, 7317036, 146340720, 1, $monsterID, 30000000, 50, 0);
			case 792:
				return new Monster(459, 3, 19594, 78060, 19515, 79634, 27886, 4186473, 7326328, 146526560, 1, $monsterID, 30000000, 50, 0);
			case 793:
				return new Monster(459, 1, 78158, 27406, 27208, 106046, 17232, 6968737, 12195290, 243905792, 1, $monsterID, 30000000, 50, 0);
			case 794:
				return new Monster(459, 2, 19485, 19644, 78892, 79168, 27917, 2080987, 3641728, 72834560, 1, $monsterID, 30000000, 50, 0);
			case 795:
				return new Monster(460, 2, 19557, 19716, 79182, 79468, 28016, 2093414, 3663475, 73269496, 1, $monsterID, 30000000, 50, 0);
			case 796:
				return new Monster(460, 3, 19741, 78645, 19661, 80237, 28091, 4227344, 7397851, 147957024, 1, $monsterID, 30000000, 50, 0);
			case 797:
				return new Monster(460, 3, 19766, 78744, 19686, 80338, 28126, 4232665, 7407163, 148143264, 1, $monsterID, 30000000, 50, 0);
			case 798:
				return new Monster(460, 2, 19631, 19790, 79481, 79769, 28122, 2101343, 3677351, 73547016, 1, $monsterID, 30000000, 50, 0);
			case 799:
				return new Monster(460, 1, 78941, 27677, 27478, 107117, 17402, 7054420, 12345234, 246904688, 1, $monsterID, 30000000, 50, 0);
			case 800:
				return new Monster(461, 1, 79232, 27776, 27576, 107520, 17464, 7096320, 12418560, 248371200, 1, $monsterID, 30000000, 50, 0);
			case 801:
				return new Monster(461, 3, 19913, 79331, 19833, 80942, 28331, 4273738, 7479041, 149580816, 1, $monsterID, 30000000, 50, 0);
			case 802:
				return new Monster(461, 1, 79430, 27845, 27645, 107789, 17508, 7114074, 12449630, 248992592, 1, $monsterID, 30000000, 50, 0);
			case 803:
				return new Monster(461, 2, 19802, 19963, 80172, 80470, 28362, 2124408, 3717714, 74354280, 1, $monsterID, 30000000, 50, 0);
			case 804:
				return new Monster(461, 2, 19827, 19987, 80271, 80571, 28397, 2127074, 3722380, 74447600, 1, $monsterID, 30000000, 50, 0);
			case 805:
				return new Monster(462, 2, 19900, 20061, 80564, 80873, 28505, 2139669, 3744420, 74888400, 1, $monsterID, 30000000, 50, 0);
			case 806:
				return new Monster(462, 2, 19924, 20086, 80664, 80974, 28540, 2142341, 3749096, 74981920, 1, $monsterID, 30000000, 50, 0);
			case 807:
				return new Monster(462, 2, 19949, 20110, 80765, 81075, 28576, 2145013, 3753772, 75075448, 1, $monsterID, 30000000, 50, 0);
			case 808:
				return new Monster(462, 3, 20135, 80218, 20055, 81854, 28652, 4331246, 7579680, 151593600, 1, $monsterID, 30000000, 50, 0);
			case 809:
				return new Monster(462, 2, 19998, 20160, 80965, 81275, 28647, 2150304, 3763032, 75260648, 1, $monsterID, 30000000, 50, 0);
			case 810:
				return new Monster(463, 2, 20072, 20234, 81259, 81580, 28747, 2163035, 3785312, 75706240, 1, $monsterID, 30000000, 50, 0);
			case 811:
				return new Monster(463, 2, 20097, 20259, 81360, 81681, 28782, 2165713, 3789998, 75799968, 1, $monsterID, 30000000, 50, 0);
			case 812:
				return new Monster(463, 2, 20121, 20284, 81460, 81781, 28818, 2168365, 3794638, 75892768, 1, $monsterID, 30000000, 50, 0);
			case 813:
				return new Monster(463, 1, 80910, 28366, 28162, 109813, 17821, 7279033, 12738308, 254766160, 1, $monsterID, 30000000, 50, 0);
			case 814:
				return new Monster(463, 3, 20334, 81009, 20252, 82666, 28930, 4383660, 7671405, 153428096, 1, $monsterID, 30000000, 50, 0);
			case 815:
				return new Monster(464, 3, 20408, 81304, 20326, 82973, 29038, 4409422, 7716489, 154329776, 1, $monsterID, 30000000, 50, 0);
			case 816:
				return new Monster(464, 3, 20433, 81404, 20351, 83075, 29074, 4414843, 7725975, 154519504, 1, $monsterID, 30000000, 50, 0);
			case 817:
				return new Monster(464, 3, 20458, 81504, 20376, 83177, 29110, 4420263, 7735461, 154709216, 1, $monsterID, 30000000, 50, 0);
			case 818:
				return new Monster(464, 3, 20483, 81604, 20401, 83279, 29145, 4425684, 7744947, 154898944, 1, $monsterID, 30000000, 50, 0);
			case 819:
				return new Monster(464, 1, 81703, 28649, 28444, 110899, 17993, 7366862, 12892009, 257840176, 1, $monsterID, 30000000, 50, 0);
			case 820:
				return new Monster(465, 2, 20418, 20582, 82656, 83000, 29241, 2210171, 3867800, 77356000, 1, $monsterID, 30000000, 50, 0);
			case 821:
				return new Monster(465, 3, 20607, 82100, 20525, 83791, 29318, 4462469, 7809322, 156186432, 1, $monsterID, 30000000, 50, 0);
			case 822:
				return new Monster(465, 1, 82200, 28819, 28614, 111581, 18100, 7428107, 12999186, 259983728, 1, $monsterID, 30000000, 50, 0);
			case 823:
				return new Monster(465, 2, 20493, 20657, 82958, 83304, 29348, 2218267, 3881966, 77639328, 1, $monsterID, 30000000, 50, 0);
			case 824:
				return new Monster(465, 1, 82400, 28889, 28683, 111853, 18144, 7446214, 13030874, 260617488, 1, $monsterID, 30000000, 50, 0);
			case 825:
				return new Monster(466, 1, 82698, 28990, 28784, 112266, 18208, 7489746, 13107055, 262141104, 1, $monsterID, 30000000, 50, 0);
			case 826:
				return new Monster(466, 1, 82798, 29026, 28819, 112403, 18230, 7498886, 13123050, 262461008, 1, $monsterID, 30000000, 50, 0);
			case 827:
				return new Monster(466, 2, 20642, 20807, 83560, 83917, 29557, 2239385, 3918924, 78378480, 1, $monsterID, 30000000, 50, 0);
			case 828:
				return new Monster(466, 2, 20667, 20832, 83661, 84019, 29593, 2242107, 3923687, 78473744, 1, $monsterID, 30000000, 50, 0);
			case 829:
				return new Monster(466, 2, 20692, 20858, 83762, 84121, 29628, 2244829, 3928451, 78569016, 1, $monsterID, 30000000, 50, 0);
			case 830:
				return new Monster(467, 1, 83398, 29241, 29033, 113216, 18360, 7569298, 13246272, 264925440, 1, $monsterID, 30000000, 50, 0);
			case 831:
				return new Monster(467, 3, 20958, 83499, 20875, 85231, 29816, 4558641, 7977622, 159552432, 1, $monsterID, 30000000, 50, 0);
			case 832:
				return new Monster(467, 2, 20817, 20983, 84265, 84634, 29811, 2263355, 3960871, 79217424, 1, $monsterID, 30000000, 50, 0);
			case 833:
				return new Monster(467, 2, 20842, 21008, 84366, 84736, 29846, 2266083, 3965645, 79312896, 1, $monsterID, 30000000, 50, 0);
			case 834:
				return new Monster(467, 1, 83800, 29382, 29173, 113762, 18448, 7605802, 13310154, 266203072, 1, $monsterID, 30000000, 50, 0);
			case 835:
				return new Monster(468, 1, 84101, 29484, 29275, 114179, 18504, 7649993, 13387488, 267749760, 1, $monsterID, 30000000, 50, 0);
			case 836:
				return new Monster(468, 3, 21134, 84202, 21050, 85954, 30063, 4607134, 8062485, 161249696, 1, $monsterID, 30000000, 50, 0);
			case 837:
				return new Monster(468, 3, 21159, 84303, 21076, 86057, 30099, 4612655, 8072146, 161442928, 1, $monsterID, 30000000, 50, 0);
			case 838:
				return new Monster(468, 2, 21017, 21185, 85074, 85456, 30093, 2290221, 4007886, 80157728, 1, $monsterID, 30000000, 50, 0);
			case 839:
				return new Monster(468, 2, 21042, 21210, 85175, 85558, 30128, 2292955, 4012670, 80253408, 1, $monsterID, 30000000, 50, 0);
			case 840:
				return new Monster(469, 3, 21286, 84806, 21202, 86577, 30282, 4650422, 8138238, 162764768, 1, $monsterID, 30000000, 50, 0);
			case 841:
				return new Monster(469, 2, 21143, 21311, 85580, 85974, 30276, 2309016, 4040778, 80815560, 1, $monsterID, 30000000, 50, 0);
			case 842:
				return new Monster(469, 1, 85008, 29807, 29596, 115419, 18701, 7749562, 13561733, 271234656, 1, $monsterID, 30000000, 50, 0);
			case 843:
				return new Monster(469, 3, 21362, 85109, 21277, 86886, 30390, 4667019, 8167284, 163345680, 1, $monsterID, 30000000, 50, 0);
			case 844:
				return new Monster(469, 3, 21387, 85210, 21303, 86989, 30426, 4672552, 8176966, 163539328, 1, $monsterID, 30000000, 50, 0);
			case 845:
				return new Monster(470, 2, 21294, 21463, 86190, 86596, 30488, 2330669, 4078672, 81573432, 1, $monsterID, 30000000, 50, 0);
			case 846:
				return new Monster(470, 3, 21488, 85615, 21404, 87408, 30566, 4705048, 8233834, 164676672, 1, $monsterID, 30000000, 50, 0);
			case 847:
				return new Monster(470, 2, 21344, 21514, 86394, 86800, 30560, 2336160, 4088280, 81765600, 1, $monsterID, 30000000, 50, 0);
			case 848:
				return new Monster(470, 3, 21539, 85818, 21454, 87615, 30638, 4716190, 8253333, 165066656, 1, $monsterID, 30000000, 50, 0);
			case 849:
				return new Monster(470, 3, 21565, 85919, 21480, 87719, 30674, 4721788, 8263130, 165262592, 1, $monsterID, 30000000, 50, 0);
			case 850:
				return new Monster(471, 2, 21471, 21641, 86904, 87322, 30736, 2355199, 4121598, 82431968, 1, $monsterID, 30000000, 50, 0);
			case 851:
				return new Monster(471, 1, 86325, 30262, 30049, 117225, 18986, 7904315, 13832550, 276651008, 1, $monsterID, 30000000, 50, 0);
			case 852:
				return new Monster(471, 1, 86427, 30297, 30084, 117363, 19008, 7913619, 13848834, 276976672, 1, $monsterID, 30000000, 50, 0);
			case 853:
				return new Monster(471, 3, 21717, 86528, 21632, 88347, 30887, 4765690, 8339957, 166799136, 1, $monsterID, 30000000, 50, 0);
			case 854:
				return new Monster(471, 1, 86630, 30368, 30155, 117638, 19053, 7932162, 13881283, 277625664, 1, $monsterID, 30000000, 50, 0);
			case 855:
				return new Monster(472, 3, 21820, 86936, 21734, 88769, 31037, 4798598, 8397547, 167950944, 1, $monsterID, 30000000, 50, 0);
			case 856:
				return new Monster(472, 1, 87038, 30516, 30302, 118202, 19140, 7987078, 13977387, 279547744, 1, $monsterID, 30000000, 50, 0);
			case 857:
				return new Monster(472, 1, 87140, 30552, 30338, 118339, 19163, 7996336, 13993587, 279871744, 1, $monsterID, 30000000, 50, 0);
			case 858:
				return new Monster(472, 3, 21896, 87241, 21810, 89081, 31145, 4815464, 8427062, 168541248, 1, $monsterID, 30000000, 50, 0);
			case 859:
				return new Monster(472, 3, 21922, 87343, 21836, 89185, 31182, 4821086, 8436901, 168738016, 1, $monsterID, 30000000, 50, 0);
			case 860:
				return new Monster(473, 3, 21999, 87651, 21913, 89505, 31287, 4848613, 8485074, 169701472, 1, $monsterID, 30000000, 50, 0);
			case 861:
				return new Monster(473, 3, 22024, 87753, 21938, 89609, 31323, 4854247, 8494933, 169898656, 1, $monsterID, 30000000, 50, 0);
			case 862:
				return new Monster(473, 1, 87855, 30799, 30584, 119319, 19309, 8079600, 14139301, 282786016, 1, $monsterID, 30000000, 50, 0);
			case 863:
				return new Monster(473, 1, 87957, 30835, 30619, 119457, 19331, 8088945, 14155654, 283113088, 1, $monsterID, 30000000, 50, 0);
			case 864:
				return new Monster(473, 2, 21928, 22101, 88750, 89195, 31389, 2415910, 4227843, 84556864, 1, $monsterID, 30000000, 50, 0);
			case 865:
				return new Monster(474, 2, 22006, 22179, 89060, 89517, 31503, 2429747, 4252058, 85041152, 1, $monsterID, 30000000, 50, 0);
			case 866:
				return new Monster(474, 2, 22031, 22204, 89163, 89621, 31540, 2432570, 4256998, 85139952, 1, $monsterID, 30000000, 50, 0);
			case 867:
				return new Monster(474, 1, 88573, 31056, 30839, 120303, 19464, 8163418, 14285981, 285719616, 1, $monsterID, 30000000, 50, 0);
			case 868:
				return new Monster(474, 1, 88675, 31092, 30875, 120441, 19487, 8172782, 14302368, 286047360, 1, $monsterID, 30000000, 50, 0);
			case 869:
				return new Monster(474, 1, 88777, 31128, 30910, 120580, 19509, 8182214, 14318875, 286377504, 1, $monsterID, 30000000, 50, 0);
			case 870:
				return new Monster(475, 1, 89088, 31233, 31015, 121011, 19575, 8228748, 14400309, 288006176, 1, $monsterID, 30000000, 50, 0);
			case 871:
				return new Monster(475, 1, 89190, 31269, 31051, 121150, 19598, 8238200, 14416850, 288336992, 1, $monsterID, 30000000, 50, 0);
			case 872:
				return new Monster(475, 1, 89293, 31305, 31087, 121290, 19620, 8247720, 14433510, 288670208, 1, $monsterID, 30000000, 50, 0);
			case 873:
				return new Monster(475, 1, 89395, 31341, 31122, 121428, 19643, 8257104, 14449933, 288998656, 1, $monsterID, 30000000, 50, 0);
			case 874:
				return new Monster(475, 1, 89498, 31377, 31158, 121568, 19665, 8266624, 14466592, 289331840, 1, $monsterID, 30000000, 50, 0);
			case 875:
				return new Monster(476, 1, 89810, 31482, 31264, 122001, 19731, 8313497, 14548619, 290972384, 1, $monsterID, 30000000, 50, 0);
			case 876:
				return new Monster(476, 1, 89913, 31518, 31299, 122140, 19754, 8322969, 14565195, 291303904, 1, $monsterID, 30000000, 50, 0);
			case 877:
				return new Monster(476, 1, 90015, 31554, 31335, 122280, 19776, 8332508, 14581890, 291637792, 1, $monsterID, 30000000, 50, 0);
			case 878:
				return new Monster(476, 2, 22442, 22617, 90820, 91305, 32117, 2488713, 4355248, 87104968, 1, $monsterID, 30000000, 50, 0);
			case 879:
				return new Monster(476, 1, 90221, 31626, 31407, 122558, 19821, 8351452, 14615042, 292300832, 1, $monsterID, 30000000, 50, 0);
			case 880:
				return new Monster(477, 3, 22722, 90534, 22634, 92474, 32314, 5051723, 8840514, 176810288, 1, $monsterID, 30000000, 50, 0);
			case 881:
				return new Monster(477, 1, 90637, 31778, 31557, 123134, 19911, 8408293, 14714514, 294290272, 1, $monsterID, 30000000, 50, 0);
			case 882:
				return new Monster(477, 3, 22773, 90740, 22685, 92685, 32387, 5063249, 8860686, 177213728, 1, $monsterID, 30000000, 50, 0);
			case 883:
				return new Monster(477, 1, 90843, 31850, 31629, 123413, 19956, 8427344, 14747853, 294957056, 1, $monsterID, 30000000, 50, 0);
			case 884:
				return new Monster(477, 3, 22825, 90946, 22736, 92895, 32460, 5074721, 8880762, 177615232, 1, $monsterID, 30000000, 50, 0);
			case 885:
				return new Monster(478, 3, 22904, 91261, 22815, 93222, 32568, 5103238, 8930667, 178613344, 1, $monsterID, 30000000, 50, 0);
			case 886:
				return new Monster(478, 1, 91364, 32029, 31807, 124130, 20059, 8494039, 14864568, 297291360, 1, $monsterID, 30000000, 50, 0);
			case 887:
				return new Monster(478, 3, 22956, 91467, 22867, 93433, 32642, 5114789, 8950882, 179017632, 1, $monsterID, 30000000, 50, 0);
			case 888:
				return new Monster(478, 2, 22804, 22981, 92281, 92793, 32634, 2539877, 4444785, 88895696, 1, $monsterID, 30000000, 50, 0);
			case 889:
				return new Monster(478, 3, 23007, 91674, 22918, 93643, 32715, 5126285, 8970999, 179419984, 1, $monsterID, 30000000, 50, 0);
			case 890:
				return new Monster(479, 1, 91990, 32254, 32031, 124980, 20194, 8570057, 14997600, 299952000, 1, $monsterID, 30000000, 50, 0);
			case 891:
				return new Monster(479, 1, 92094, 32290, 32067, 125120, 20217, 8579657, 15014400, 300288000, 1, $monsterID, 30000000, 50, 0);
			case 892:
				return new Monster(479, 1, 92197, 32326, 32103, 125261, 20239, 8589326, 15031320, 300626400, 1, $monsterID, 30000000, 50, 0);
			case 893:
				return new Monster(479, 1, 92300, 32362, 32139, 125402, 20262, 8598994, 15048240, 300964800, 1, $monsterID, 30000000, 50, 0);
			case 894:
				return new Monster(479, 2, 23012, 23190, 93119, 93644, 32935, 2568521, 4494912, 89898240, 1, $monsterID, 30000000, 50, 0);
			case 895:
				return new Monster(480, 3, 23270, 92722, 23180, 94727, 33088, 5207279, 9112738, 182254752, 1, $monsterID, 30000000, 50, 0);
			case 896:
				return new Monster(480, 3, 23296, 92826, 23206, 94833, 33125, 5213105, 9122934, 182458688, 1, $monsterID, 30000000, 50, 0);
			case 897:
				return new Monster(480, 1, 92929, 32579, 32355, 126265, 20398, 8676209, 15183366, 303667328, 1, $monsterID, 30000000, 50, 0);
			case 898:
				return new Monster(480, 1, 93033, 32615, 32391, 126405, 20421, 8685829, 15200202, 304004032, 1, $monsterID, 30000000, 50, 0);
			case 899:
				return new Monster(480, 3, 23374, 93136, 23284, 95150, 33236, 5230532, 9153430, 183068608, 1, $monsterID, 30000000, 50, 0);
			case 900:
				return new Monster(481, 3, 23454, 93456, 23364, 95483, 33345, 5259749, 9204562, 184091232, 1, $monsterID, 30000000, 50, 0);
			case 901:
				return new Monster(481, 3, 23480, 93560, 23390, 95589, 33382, 5265588, 9214779, 184295584, 1, $monsterID, 30000000, 50, 0);
			case 902:
				return new Monster(481, 1, 93664, 32833, 32607, 127272, 20557, 8763586, 15336275, 306725504, 1, $monsterID, 30000000, 50, 0);
			case 903:
				return new Monster(481, 1, 93768, 32869, 32643, 127412, 20579, 8773226, 15353146, 307062912, 1, $monsterID, 30000000, 50, 0);
			case 904:
				return new Monster(481, 1, 93871, 32906, 32680, 127554, 20602, 8783004, 15370258, 307405152, 1, $monsterID, 30000000, 50, 0);
			case 905:
				return new Monster(482, 3, 23639, 94192, 23548, 96241, 33612, 5312503, 9296881, 185937616, 1, $monsterID, 30000000, 50, 0);
			case 906:
				return new Monster(482, 3, 23665, 94296, 23574, 96348, 33649, 5318410, 9307217, 186144336, 1, $monsterID, 30000000, 50, 0);
			case 907:
				return new Monster(482, 1, 94401, 33096, 32870, 128282, 20716, 8851458, 15490051, 309801024, 1, $monsterID, 30000000, 50, 0);
			case 908:
				return new Monster(482, 3, 23717, 94505, 23626, 96560, 33723, 5330112, 9327696, 186553920, 1, $monsterID, 30000000, 50, 0);
			case 909:
				return new Monster(482, 2, 23561, 23743, 95336, 95903, 33715, 2646923, 4632115, 92642296, 1, $monsterID, 30000000, 50, 0);
			case 910:
				return new Monster(483, 2, 23642, 23824, 95659, 96238, 33825, 2661668, 4657919, 93158384, 1, $monsterID, 30000000, 50, 0);
			case 911:
				return new Monster(483, 1, 95036, 33315, 33088, 129153, 20844, 8930008, 15627514, 312550272, 1, $monsterID, 30000000, 50, 0);
			case 912:
				return new Monster(483, 2, 23694, 23876, 95869, 96450, 33899, 2667531, 4668180, 93363600, 1, $monsterID, 30000000, 50, 0);
			case 913:
				return new Monster(483, 3, 23902, 95244, 23811, 97322, 33982, 5383297, 9420770, 188415392, 1, $monsterID, 30000000, 50, 0);
			case 914:
				return new Monster(483, 1, 95348, 33425, 33196, 129578, 20912, 8959393, 15678938, 313578752, 1, $monsterID, 30000000, 50, 0);
			case 915:
				return new Monster(484, 1, 95672, 33544, 33315, 130028, 20981, 9009083, 15765894, 315317888, 1, $monsterID, 30000000, 50, 0);
			case 916:
				return new Monster(484, 3, 24036, 95777, 23944, 97873, 34176, 5424960, 9493681, 189873616, 1, $monsterID, 30000000, 50, 0);
			case 917:
				return new Monster(484, 3, 24062, 95882, 23970, 97980, 34213, 5430891, 9504060, 190081200, 1, $monsterID, 30000000, 50, 0);
			case 918:
				return new Monster(484, 2, 23905, 24088, 96720, 97315, 34205, 2697016, 4719778, 94395552, 1, $monsterID, 30000000, 50, 0);
			case 919:
				return new Monster(484, 2, 23931, 24115, 96826, 97421, 34242, 2699953, 4724918, 94498368, 1, $monsterID, 30000000, 50, 0);
			case 920:
				return new Monster(485, 3, 24196, 96416, 24104, 98532, 34399, 5472749, 9577310, 191546208, 1, $monsterID, 30000000, 50, 0);
			case 921:
				return new Monster(485, 3, 24222, 96521, 24130, 98639, 34436, 5478692, 9587710, 191754208, 1, $monsterID, 30000000, 50, 0);
			case 922:
				return new Monster(485, 1, 96626, 33874, 33644, 131333, 21188, 9118263, 15956960, 319139200, 1, $monsterID, 30000000, 50, 0);
			case 923:
				return new Monster(485, 1, 96730, 33911, 33680, 131475, 21211, 9128122, 15974213, 319484256, 1, $monsterID, 30000000, 50, 0);
			case 924:
				return new Monster(485, 3, 24301, 96835, 24209, 98960, 34548, 5496521, 9618912, 192378240, 1, $monsterID, 30000000, 50, 0);
			case 925:
				return new Monster(486, 3, 24383, 97162, 24290, 99301, 34660, 5526810, 9671918, 193438352, 1, $monsterID, 30000000, 50, 0);
			case 926:
				return new Monster(486, 1, 97267, 34095, 33864, 132213, 21326, 9198247, 16096933, 321938656, 1, $monsterID, 30000000, 50, 0);
			case 927:
				return new Monster(486, 1, 97372, 34132, 33900, 132356, 21349, 9208196, 16114342, 322286848, 1, $monsterID, 30000000, 50, 0);
			case 928:
				return new Monster(486, 1, 97477, 34169, 33937, 132498, 21372, 9218075, 16131632, 322632640, 1, $monsterID, 30000000, 50, 0);
			case 929:
				return new Monster(486, 2, 24303, 24488, 98325, 98950, 34763, 2753637, 4818865, 96377296, 1, $monsterID, 30000000, 50, 0);
			case 930:
				return new Monster(487, 3, 24571, 97910, 24478, 100071, 34931, 5581103, 9766930, 195338592, 1, $monsterID, 30000000, 50, 0);
			case 931:
				return new Monster(487, 1, 98016, 34363, 34130, 133240, 21487, 9288731, 16255280, 325105600, 1, $monsterID, 30000000, 50, 0);
			case 932:
				return new Monster(487, 2, 24437, 24623, 98867, 99504, 34959, 2774740, 4855795, 97115904, 1, $monsterID, 30000000, 50, 0);
			case 933:
				return new Monster(487, 3, 24650, 98226, 24557, 100395, 35043, 5599173, 9798552, 195971040, 1, $monsterID, 30000000, 50, 0);
			case 934:
				return new Monster(487, 1, 98332, 34474, 34240, 133669, 21557, 9318639, 16307618, 326152352, 1, $monsterID, 30000000, 50, 0);
			case 935:
				return new Monster(488, 1, 98661, 34586, 34352, 134127, 21617, 9369729, 16397026, 327940512, 1, $monsterID, 30000000, 50, 0);
			case 936:
				return new Monster(488, 1, 98767, 34623, 34389, 134270, 21640, 9379718, 16414507, 328290144, 1, $monsterID, 30000000, 50, 0);
			case 937:
				return new Monster(488, 1, 98872, 34660, 34425, 134414, 21663, 9389778, 16432112, 328642240, 1, $monsterID, 30000000, 50, 0);
			case 938:
				return new Monster(488, 1, 98978, 34697, 34462, 134558, 21687, 9399837, 16449715, 328994304, 1, $monsterID, 30000000, 50, 0);
			case 939:
				return new Monster(488, 1, 99083, 34734, 34499, 134700, 21710, 9409757, 16467075, 329341504, 1, $monsterID, 30000000, 50, 0);
			case 940:
				return new Monster(489, 2, 24760, 24948, 100166, 100832, 35419, 2823296, 4940768, 98815360, 1, $monsterID, 30000000, 50, 0);
			case 941:
				return new Monster(489, 1, 99520, 34892, 34657, 135304, 21803, 9471280, 16574739, 331494784, 1, $monsterID, 30000000, 50, 0);
			case 942:
				return new Monster(489, 2, 24812, 25001, 100380, 101047, 35495, 2829316, 4951303, 99026064, 1, $monsterID, 30000000, 50, 0);
			case 943:
				return new Monster(489, 2, 24839, 25027, 100486, 101154, 35532, 2832312, 4956546, 99130920, 1, $monsterID, 30000000, 50, 0);
			case 944:
				return new Monster(489, 3, 25054, 99837, 24959, 102054, 35617, 5715024, 10001292, 200025840, 1, $monsterID, 30000000, 50, 0);
			case 945:
				return new Monster(490, 3, 25137, 100170, 25042, 102400, 35730, 5746103, 10055680, 201113600, 1, $monsterID, 30000000, 50, 0);
			case 946:
				return new Monster(490, 3, 25164, 100276, 25069, 102508, 35768, 5752163, 10066286, 201325712, 1, $monsterID, 30000000, 50, 0);
			case 947:
				return new Monster(490, 1, 100382, 35191, 34954, 136484, 21989, 9573378, 16753411, 335068224, 1, $monsterID, 30000000, 50, 0);
			case 948:
				return new Monster(490, 3, 25217, 100488, 25122, 102726, 35844, 5764396, 10087693, 201753856, 1, $monsterID, 30000000, 50, 0);
			case 949:
				return new Monster(490, 3, 25243, 100594, 25149, 102834, 35882, 5770457, 10098299, 201965984, 1, $monsterID, 30000000, 50, 0);
			case 950:
				return new Monster(491, 1, 100928, 35378, 35140, 137236, 22106, 9645731, 16880029, 337600576, 1, $monsterID, 30000000, 50, 0);
			case 951:
				return new Monster(491, 3, 25354, 101034, 25259, 103290, 36033, 5807849, 10163736, 203274720, 1, $monsterID, 30000000, 50, 0);
			case 952:
				return new Monster(491, 1, 101140, 35452, 35214, 137525, 22153, 9666043, 16915574, 338311488, 1, $monsterID, 30000000, 50, 0);
			case 953:
				return new Monster(491, 1, 101247, 35490, 35251, 137670, 22176, 9676234, 16933410, 338668192, 1, $monsterID, 30000000, 50, 0);
			case 954:
				return new Monster(491, 1, 101353, 35527, 35288, 137814, 22200, 9686355, 16951122, 339022432, 1, $monsterID, 30000000, 50, 0);
			case 955:
				return new Monster(492, 3, 25518, 101688, 25422, 103965, 36271, 5857685, 10250949, 205018976, 1, $monsterID, 30000000, 50, 0);
			case 956:
				return new Monster(492, 3, 25544, 101795, 25449, 104074, 36309, 5863826, 10261696, 205233920, 1, $monsterID, 30000000, 50, 0);
			case 957:
				return new Monster(492, 1, 101901, 35725, 35486, 138559, 22317, 9758512, 17077397, 341547936, 1, $monsterID, 30000000, 50, 0);
			case 958:
				return new Monster(492, 1, 102008, 35762, 35523, 138704, 22341, 9768724, 17095267, 341905344, 1, $monsterID, 30000000, 50, 0);
			case 959:
				return new Monster(492, 1, 102114, 35799, 35560, 138849, 22364, 9778937, 17113139, 342262784, 1, $monsterID, 30000000, 50, 0);
			case 960:
				return new Monster(493, 3, 25709, 102451, 25613, 104751, 36538, 5913942, 10349398, 206987968, 1, $monsterID, 30000000, 50, 0);
			case 961:
				return new Monster(493, 3, 25736, 102558, 25639, 104860, 36576, 5920096, 10360168, 207203360, 1, $monsterID, 30000000, 50, 0);
			case 962:
				return new Monster(493, 1, 102665, 35988, 35748, 139606, 22472, 9852195, 17241341, 344826816, 1, $monsterID, 30000000, 50, 0);
			case 963:
				return new Monster(493, 2, 25597, 25789, 103542, 104270, 36604, 2943393, 5150938, 103018760, 1, $monsterID, 30000000, 50, 0);
			case 964:
				return new Monster(493, 1, 102878, 36063, 35822, 139896, 22519, 9872660, 17277155, 345543104, 1, $monsterID, 30000000, 50, 0);
			case 965:
				return new Monster(494, 2, 25708, 25901, 103988, 104729, 36767, 2962335, 5184086, 103681712, 1, $monsterID, 30000000, 50, 0);
			case 966:
				return new Monster(494, 3, 25927, 103323, 25831, 105650, 36853, 5976772, 10459350, 209187008, 1, $monsterID, 30000000, 50, 0);
			case 967:
				return new Monster(494, 3, 25954, 103430, 25858, 105759, 36891, 5982938, 10470141, 209402816, 1, $monsterID, 30000000, 50, 0);
			case 968:
				return new Monster(494, 3, 25981, 103537, 25884, 105868, 36929, 5989104, 10480932, 209618640, 1, $monsterID, 30000000, 50, 0);
			case 969:
				return new Monster(494, 3, 26008, 103644, 25911, 105978, 36967, 5995327, 10491822, 209836448, 1, $monsterID, 30000000, 50, 0);
			case 970:
				return new Monster(495, 2, 25899, 26093, 104760, 105517, 37035, 2990653, 5233643, 104672864, 1, $monsterID, 30000000, 50, 0);
			case 971:
				return new Monster(495, 2, 25926, 26120, 104868, 105626, 37073, 2993743, 5239050, 104780992, 1, $monsterID, 30000000, 50, 0);
			case 972:
				return new Monster(495, 1, 104198, 36528, 36285, 141710, 22803, 10041166, 17572040, 351440800, 1, $monsterID, 30000000, 50, 0);
			case 973:
				return new Monster(495, 3, 26174, 104306, 26076, 106660, 37198, 6046098, 10580672, 211613440, 1, $monsterID, 30000000, 50, 0);
			case 974:
				return new Monster(495, 1, 104413, 36603, 36359, 142002, 22850, 10061856, 17608248, 352164960, 1, $monsterID, 30000000, 50, 0);
			case 975:
				return new Monster(496, 1, 104754, 36718, 36475, 142476, 22922, 10115796, 17702643, 354052864, 1, $monsterID, 30000000, 50, 0);
			case 976:
				return new Monster(496, 2, 26118, 26313, 105642, 106415, 37342, 3022186, 5288826, 105776512, 1, $monsterID, 30000000, 50, 0);
			case 977:
				return new Monster(496, 3, 26340, 104969, 26242, 107345, 37429, 6097196, 10670093, 213401856, 1, $monsterID, 30000000, 50, 0);
			case 978:
				return new Monster(496, 1, 105076, 36831, 36587, 142913, 22993, 10146823, 17756941, 355138816, 1, $monsterID, 30000000, 50, 0);
			case 979:
				return new Monster(496, 1, 105184, 36869, 36624, 143059, 23016, 10157189, 17775080, 355501600, 1, $monsterID, 30000000, 50, 0);
			case 980:
				return new Monster(497, 1, 105526, 36995, 36750, 143535, 23089, 10211490, 17870107, 357402144, 1, $monsterID, 30000000, 50, 0);
			case 981:
				return new Monster(497, 1, 105634, 37033, 36788, 143682, 23112, 10221948, 17888410, 357768192, 1, $monsterID, 30000000, 50, 0);
			case 982:
				return new Monster(497, 2, 26337, 26534, 106527, 107317, 37660, 3053935, 5344386, 106887728, 1, $monsterID, 30000000, 50, 0);
			case 983:
				return new Monster(497, 1, 105849, 37108, 36863, 143975, 23159, 10242793, 17924888, 358497760, 1, $monsterID, 30000000, 50, 0);
			case 984:
				return new Monster(497, 2, 26391, 26588, 106744, 107536, 37736, 3060167, 5355293, 107105856, 1, $monsterID, 30000000, 50, 0);
			case 985:
				return new Monster(498, 3, 26674, 106301, 26575, 108720, 37903, 6200146, 10850256, 217005120, 1, $monsterID, 30000000, 50, 0);
			case 986:
				return new Monster(498, 1, 106409, 37300, 37054, 144746, 23270, 10318322, 18057064, 361141280, 1, $monsterID, 30000000, 50, 0);
			case 987:
				return new Monster(498, 3, 26728, 106517, 26629, 108941, 37980, 6212750, 10872312, 217446240, 1, $monsterID, 30000000, 50, 0);
			case 988:
					return new Monster(498, 2, 26557, 26755, 107415, 108221, 37969, 3085845, 5400228, 108004560, 1, $monsterID, 30000000, 50, 0);
			case 989:
				return new Monster(498, 3, 26782, 106733, 26683, 109162, 38057, 6225353, 10894368, 217887360, 1, $monsterID, 30000000, 50, 0);
			case 990:
				return new Monster(499, 1, 107078, 37541, 37293, 145665, 23414, 10404643, 18208125, 364162496, 1, $monsterID, 30000000, 50, 0);
			case 991:
				return new Monster(499, 1, 107187, 37579, 37331, 145812, 23437, 10415142, 18226499, 364529984, 1, $monsterID, 30000000, 50, 0);
			case 992:
				return new Monster(499, 3, 26923, 107295, 26824, 109743, 38261, 6271029, 10974300, 219486000, 1, $monsterID, 30000000, 50, 0);
			case 993:
				return new Monster(499, 3, 26950, 107403, 26851, 109853, 38300, 6277314, 10985300, 219706000, 1, $monsterID, 30000000, 50, 0);
			case 994:
				return new Monster(499, 1, 107511, 37692, 37444, 146253, 23508, 10446643, 18281626, 365632512, 1, $monsterID, 30000000, 50, 0);
			case 995:
				return new Monster(500, 1, 107858, 37810, 37561, 146735, 23581, 10502033, 18378558, 367571168, 1, $monsterID, 30000000, 50, 0);
			case 996:
				return new Monster(500, 2, 26892, 27091, 108763, 109600, 38446, 3137691, 5490960, 109819200, 1, $monsterID, 30000000, 50, 0);
			case 997:
				return new Monster(500, 3, 27118, 108075, 27019, 110547, 38534, 6329605, 11076810, 221536192, 1, $monsterID, 30000000, 50, 0);
			case 998:
				return new Monster(500, 1, 108183, 37924, 37675, 147177, 23653, 10533669, 18433920, 368678400, 1, $monsterID, 30000000, 50, 0);
			case 999:
				return new Monster(500, 1, 108292, 37962, 37712, 147326, 23676, 10544332, 18452581, 369051616, 1, $monsterID, 30000000, 50, 0);
			case 1000:
				return new Monster(501, 3, 34075, 135800, 33950, 138915, 48412, 7969752, 13947066, 278941312, 1, $monsterID, 30000000, 50, 0);
		}
	}
	
	public static function getLoopMonsters($stage) {
		switch ($stage) {
			default:
				return new Monster(250, 3, 1400, 11000, 1400, 35000, 4500, 673812, 979890, 62500000, 1, 1100, 31862139, -1);
		}
	}

	public static function getTowerMonster($stage){
		//raw stange +1
		$stage++;
		switch ($stage) {
			case 1:
				return new Monster((198 + 2 * $stage) , 1, 4194, 1697, 1665, 3985, 2589, 365356, 548792, 16019700, 15087, -1 * (399 + $stage) , 178017293, -1);
			case 2:
				return new Monster((198 + 2 * $stage) , 2, 1714, 1682, 4240, 4034, 2621, 365356, 548792, 6551216, 15087, -1 * (399 + $stage) , 178017293, -1);
			case 3:
				return new Monster((198 + 2 * $stage) , 3, 1733, 4288, 1696, 4081, 2655, 365356, 548792, 13385680, 15087, -1 * (399 + $stage) , 178017293, -1);
			case 4:
				return new Monster((198 + 2 * $stage) , 1, 4340, 1746, 1715, 4128, 2690, 365356, 548792, 17089920, 15087, -1 * (399 + $stage) , 178017293, -1);
			case 5:
				return new Monster((198 + 2 * $stage) , 1, 4385, 1763, 1733, 4178, 2726, 365356, 548792, 17464040, 15087, -1 * (399 + $stage) , 178017293, -1);
			case 6:
				return new Monster((198 + 2 * $stage) , 2, 1780, 1750, 4434, 4228, 2756, 365356, 548792, 7136864, 15087, -1 * (399 + $stage) , 178017293, -1);
			case 7:
				return new Monster((198 + 2 * $stage) , 1, 4482, 1794, 1766, 4275, 2790, 365356, 548792, 18211500, 15087, -1 * (399 + $stage) , 178017293, -1);
			case 8:
				return new Monster((198 + 2 * $stage) , 2, 1811, 1784, 4532, 4321, 2826, 365356, 548792, 7432120, 15087, -1 * (399 + $stage) , 178017293, -1);
			case 9:
				return new Monster((198 + 2 * $stage) , 2, 1828, 1804, 4577, 4370, 2857, 365356, 548792, 7586320, 15087, -1 * (399 + $stage) , 178017293, -1);
			case 10:
				return new Monster((198 + 2 * $stage) , 1, 4627, 1847, 1818, 4420, 2891, 365356, 548792, 19359600, 15087, -1 * (399 + $stage) , 178017293, -1);
			case 11:
				return new Monster((198 + 2 * $stage) , 2, 1864, 1835, 4678, 4463, 2925, 365356, 548792, 7890584, 15087, -1 * (399 + $stage) , 178017293, -1);
			case 12:
				return new Monster((198 + 2 * $stage) , 2, 1877, 1853, 4721, 4513, 2960, 365356, 548792, 8051192, 15087, -1 * (399 + $stage) , 178017293, -1);
			case 13:
				return new Monster((198 + 2 * $stage) , 1, 4771, 1898, 1869, 4561, 2991, 365356, 548792, 20524500, 15087, -1 * (399 + $stage) , 178017293, -1);
			case 14:
				return new Monster((198 + 2 * $stage) , 1, 4820, 1909, 1887, 4610, 3027, 365356, 548792, 20929400, 15087, -1 * (399 + $stage) , 178017293, -1);
			case 15:
				return new Monster((198 + 2 * $stage) , 1, 4870, 1928, 1907, 4655, 3060, 365356, 548792, 21319900, 15087, -1 * (399 + $stage) , 178017293, -1);
			case 16:
				return new Monster((198 + 2 * $stage) , 2, 1943, 1925, 4914, 4705, 3092, 365356, 548792, 8694840, 15087, -1 * (399 + $stage) , 178017293, -1);
			case 17:
				return new Monster((198 + 2 * $stage) , 1, 4964, 1962, 1940, 4755, 3126, 365356, 548792, 22158300, 15087, -1 * (399 + $stage) , 178017293, -1);
			case 18:
				return new Monster((198 + 2 * $stage) , 3, 1976, 5013, 1958, 4800, 3163, 365356, 548792, 18048000, 15087, -1 * (399 + $stage) , 178017293, -1);
			case 19:
				return new Monster((198 + 2 * $stage) , 1, 5059, 1993, 1975, 4848, 3198, 365356, 548792, 22979520, 15087, -1 * (399 + $stage) , 178017293, -1);
			case 20:
				return new Monster((198 + 2 * $stage) , 3, 2010, 5107, 1992, 4897, 3228, 365356, 548792, 18726128, 15087, -1 * (399 + $stage) , 178017293, -1);
			case 21:
				return new Monster((198 + 2 * $stage) , 1, 5157, 2024, 2009, 4945, 3262, 365356, 548792, 23834900, 15087, -1 * (399 + $stage) , 178017293, -1);
			case 22:
				return new Monster((198 + 2 * $stage) , 1, 5206, 2043, 2028, 4990, 3295, 365356, 548792, 24251400, 15087, -1 * (399 + $stage) , 178017293, -1);
			case 23:
				return new Monster((198 + 2 * $stage) , 1, 5252, 2058, 2042, 5040, 3330, 365356, 548792, 24696000, 15087, -1 * (399 + $stage) , 178017293, -1);
			case 24:
				return new Monster((198 + 2 * $stage) , 1, 5302, 2077, 2061, 5090, 3362, 365356, 548792, 25144600, 15087, -1 * (399 + $stage) , 178017293, -1);
			case 25:
				return new Monster((198 + 2 * $stage) , 2, 2092, 2078, 5352, 5135, 3397, 365356, 548792, 10228920, 15087, -1 * (399 + $stage) , 178017293, -1);
			case 26:
				return new Monster((198 + 2 * $stage) , 3, 2108, 5400, 2094, 5183, 3429, 365356, 548792, 20814928, 15087, -1 * (399 + $stage) , 178017293, -1);
			case 27:
				return new Monster((198 + 2 * $stage) , 3, 2141, 5446, 2129, 5237, 3475, 365356, 548792, 21199376, 15087, -1 * (399 + $stage) , 178017293, -1);
			case 28:
				return new Monster((198 + 2 * $stage) , 1, 5498, 2173, 2162, 5290, 3522, 365356, 548792, 26979000, 15087, -1 * (399 + $stage) , 178017293, -1);
			case 29:
				return new Monster((198 + 2 * $stage) , 1, 5549, 2207, 2198, 5339, 3567, 365356, 548792, 27442460, 15087, -1 * (399 + $stage) , 178017293, -1);
			case 30:
				return new Monster((198 + 2 * $stage) , 1, 5596, 2241, 2228, 5393, 3613, 365356, 548792, 27935740, 15087, -1 * (399 + $stage) , 178017293, -1);
			case 31:
				return new Monster((198 + 2 * $stage) , 1, 5646, 2275, 2263, 5448, 3657, 365356, 548792, 28438560, 15087, -1 * (399 + $stage) , 178017293, -1);
			case 32:
				return new Monster((198 + 2 * $stage) , 2, 2309, 2296, 5698, 5497, 3703, 365356, 548792, 11565688, 15087, -1 * (399 + $stage) , 178017293, -1);
			case 33:
				return new Monster((198 + 2 * $stage) , 1, 5744, 2340, 2331, 5551, 3751, 365356, 548792, 29420300, 15087, -1 * (399 + $stage) , 178017293, -1);
			case 34:
				return new Monster((198 + 2 * $stage) , 1, 5796, 2377, 2362, 5603, 3794, 365356, 548792, 29920020, 15087, -1 * (399 + $stage) , 178017293, -1);
			case 35:
				return new Monster((198 + 2 * $stage) , 1, 5846, 2405, 2396, 5657, 3840, 365356, 548792, 30434660, 15087, -1 * (399 + $stage) , 178017293, -1);
			case 36:
				return new Monster((198 + 2 * $stage) , 3, 2438, 5895, 2429, 5708, 3886, 365356, 548792, 24749888, 15087, -1 * (399 + $stage) , 178017293, -1);
			case 37:
				return new Monster((198 + 2 * $stage) , 3, 2473, 5947, 2464, 5763, 3930, 365356, 548792, 25172784, 15087, -1 * (399 + $stage) , 178017293, -1);
			case 38:
				return new Monster((198 + 2 * $stage) , 1, 5995, 2507, 2498, 5816, 3975, 365356, 548792, 31988000, 15087, -1 * (399 + $stage) , 178017293, -1);
			case 39:
				return new Monster((198 + 2 * $stage) , 1, 6046, 2538, 2531, 5863, 4022, 365356, 548792, 32481020, 15087, -1 * (399 + $stage) , 178017293, -1);
			case 40:
				return new Monster((198 + 2 * $stage) , 1, 6092, 2572, 2566, 5917, 4069, 365356, 548792, 33016860, 15087, -1 * (399 + $stage) , 178017293, -1);
			case 41:
				return new Monster((198 + 2 * $stage) , 2, 2606, 2600, 6144, 5972, 4112, 365356, 548792, 13425056, 15087, -1 * (399 + $stage) , 178017293, -1);
			case 42:
				return new Monster((198 + 2 * $stage) , 2, 2641, 2631, 6194, 6021, 4158, 365356, 548792, 13631544, 15087, -1 * (399 + $stage) , 178017293, -1);
			case 43:
				return new Monster((198 + 2 * $stage) , 1, 6245, 2671, 2668, 6073, 4203, 365356, 548792, 34616100, 15087, -1 * (399 + $stage) , 178017293, -1);
			case 44:
				return new Monster((198 + 2 * $stage) , 3, 2705, 6295, 2699, 6130, 4248, 365356, 548792, 28148960, 15087, -1 * (399 + $stage) , 178017293, -1);
			case 45:
				return new Monster((198 + 2 * $stage) , 3, 2741, 6342, 2733, 6178, 4295, 365356, 548792, 28567072, 15087, -1 * (399 + $stage) , 178017293, -1);
			case 46:
				return new Monster((198 + 2 * $stage) , 1, 6396, 2771, 2765, 6231, 4340, 365356, 548792, 36264420, 15087, -1 * (399 + $stage) , 178017293, -1);
			case 47:
				return new Monster((198 + 2 * $stage) , 3, 2804, 6444, 2798, 6284, 4385, 365356, 548792, 29459392, 15087, -1 * (399 + $stage) , 178017293, -1);
			case 48:
				return new Monster((198 + 2 * $stage) , 1, 2838, 2834, 6492, 6340, 4430, 365356, 548792, 14962400, 15087, -1 * (399 + $stage) , 178017293, -1);
			case 49:
				return new Monster((198 + 2 * $stage) , 2, 2874, 2866, 6542, 6388, 4477, 365356, 548792, 15177888, 15087, -1 * (399 + $stage) , 178017293, -1);
			case 50:
				return new Monster((198 + 2 * $stage) , 1, 6593, 2905, 2902, 6441, 4523, 365356, 548792, 38517180, 15087, -1 * (399 + $stage) , 178017293, -1);
			case 51:
				return new Monster((198 + 2 * $stage) , 1, 6640, 2937, 2932, 6494, 4569, 365356, 548792, 39093880, 15087, -1 * (399 + $stage) , 178017293, -1);
			case 52:
				return new Monster((198 + 2 * $stage) , 1, 2977, 6707, 2973, 6555, 4612, 365356, 548792, 31778640, 15087, -1 * (399 + $stage) , 178017293, -1);
			case 53:
				return new Monster((198 + 2 * $stage) , 3, 6776, 3010, 3013, 6616, 4654, 365356, 548792, 40357600, 15087, -1 * (399 + $stage) , 178017293, -1);
			case 54:
				return new Monster((198 + 2 * $stage) , 2, 3047, 3052, 6839, 6679, 4699, 365356, 548792, 16403624, 15087, -1 * (399 + $stage) , 178017293, -1);
			case 55:
				return new Monster((198 + 2 * $stage) , 1, 6906, 3089, 3091, 6741, 4741, 365356, 548792, 41659380, 15087, -1 * (399 + $stage) , 178017293, -1);
			case 56:
				return new Monster((198 + 2 * $stage) , 1, 6973, 3121, 3132, 6805, 4784, 365356, 548792, 42327100, 15087, -1 * (399 + $stage) , 178017293, -1);
			case 57:
				return new Monster((198 + 2 * $stage) , 1, 7040, 3160, 3173, 6864, 4828, 365356, 548792, 42968640, 15087, -1 * (399 + $stage) , 178017293, -1);
			case 58:
				return new Monster((198 + 2 * $stage) , 1, 3197, 7106, 3211, 6930, 4871, 365356, 548792, 34927200, 15087, -1 * (399 + $stage) , 178017293, -1);
			case 59:
				return new Monster((198 + 2 * $stage) , 3, 3235, 3249, 7171, 6990, 4915, 365356, 548792, 17726640, 15087, -1 * (399 + $stage) , 178017293, -1);
			case 60:
				return new Monster((198 + 2 * $stage) , 1, 7240, 3270, 3291, 7049, 4958, 365356, 548792, 44972620, 15087, -1 * (399 + $stage) , 178017293, -1);
			case 61:
				return new Monster((198 + 2 * $stage) , 1, 7303, 3309, 3331, 7112, 5005, 365356, 548792, 45659040, 15087, -1 * (399 + $stage) , 178017293, -1);
			case 62:
				return new Monster((198 + 2 * $stage) , 3, 7370, 3348, 3368, 7173, 5043, 365356, 548792, 46337580, 15087, -1 * (399 + $stage) , 178017293, -1);
			case 63:
				return new Monster((198 + 2 * $stage) , 2, 7436, 3382, 3409, 7236, 5088, 365356, 548792, 47034000, 15087, -1 * (399 + $stage) , 178017293, -1);
			case 64:
				return new Monster((198 + 2 * $stage) , 1, 3148, 7502, 3447, 7298, 5134, 365356, 548792, 38183136, 15087, -1 * (399 + $stage) , 178017293, -1);
			case 65:
				return new Monster((198 + 2 * $stage) , 1, 7567, 3458, 3487, 7359, 5177, 365356, 548792, 48422220, 15087, -1 * (399 + $stage) , 178017293, -1);
			case 66:
				return new Monster((198 + 2 * $stage) , 1, 7634, 3495, 3528, 7424, 5217, 365356, 548792, 49146880, 15087, -1 * (399 + $stage) , 178017293, -1);
			case 67:
				return new Monster((198 + 2 * $stage) , 1, 3531, 7701, 3568, 7483, 5265, 365356, 548792, 39869424, 15087, -1 * (399 + $stage) , 178017293, -1);
			case 68:
				return new Monster((198 + 2 * $stage) , 2, 3567, 3607, 7767, 7544, 5307, 365356, 548792, 20217920, 15087, -1 * (399 + $stage) , 178017293, -1);
			case 69:
				return new Monster((198 + 2 * $stage) , 1, 7833, 3609, 3645, 7606, 5347, 365356, 548792, 51264440, 15087, -1 * (399 + $stage) , 178017293, -1);
			case 70:
				return new Monster((198 + 2 * $stage) , 1, 7900, 3641, 3687, 7669, 5392, 365356, 548792, 51995820, 15087, -1 * (399 + $stage) , 178017293, -1);
			case 71:
				return new Monster((198 + 2 * $stage) , 1, 7967, 3680, 3729, 7728, 5436, 365356, 548792, 52704960, 15087, -1 * (399 + $stage) , 178017293, -1);
			case 72:
				return new Monster((198 + 2 * $stage) , 1, 8031, 3717, 3764, 7792, 5480, 365356, 548792, 53453120, 15087, -1 * (399 + $stage) , 178017293, -1);
			case 73:
				return new Monster((198 + 2 * $stage) , 1, 3755, 3804, 8098, 7855, 5523, 365356, 548792, 21679800, 15087, -1 * (399 + $stage) , 178017293, -1);
			case 74:
				return new Monster((198 + 2 * $stage) , 3, 8167, 3790, 3845, 7914, 5566, 365356, 548792, 54923160, 15087, -1 * (399 + $stage) , 178017293, -1);
			case 75:
				return new Monster((198 + 2 * $stage) , 1, 8229, 3829, 3886, 7977, 5611, 365356, 548792, 55679460, 15087, -1 *(399 + $stage) , 178017293, -1);
			case 76:
				return new Monster((198 + 2 * $stage) , 1, 8297, 3868, 3923, 8038, 5651, 365356, 548792, 56426760, 15087, -1 *(399 + $stage) , 178017293, -1);
			case 77:
				return new Monster((198 + 2 * $stage) , 1, 8541, 3976, 4007, 8268, 5767, 365356, 548792, 58372080, 15087, -1 *(399 + $stage) , 178017293, -1);
			case 78:
				return new Monster((198 + 2 * $stage) , 1, 8787, 4088, 4093, 8494, 5881, 365356, 548792, 60307400, 15087, -1 *(399 + $stage) , 178017293, -1);
			case 79:
				return new Monster((198 + 2 * $stage) , 1, 4200, 9030, 4174, 8726, 5993, 365356, 548792, 49842912, 15087, -1 *(399 + $stage) , 178017293, -1);
			case 80:
				return new Monster((198 + 2 * $stage) , 1, 9274, 4313, 4256, 8956, 6107, 365356, 548792, 64304080, 15087, -1 *(399 + $stage) , 178017293, -1);
			case 81:
				return new Monster((198 + 2 * $stage) , 1, 9996, 4642, 4556, 9639, 6534, 365356, 548792, 69593584, 15087, -1 *(399 + $stage) , 178017293, -1);
			case 82:
				return new Monster((198 + 2 * $stage) , 1, 10761, 4999, 4877, 10373, 6989, 365356, 548792, 75311608, 15087, -1 *(399 + $stage) , 178017293, -1);
			case 83:
				return new Monster((198 + 2 * $stage) , 1, 11583, 5380, 5215, 11157, 7466, 365356, 548792, 81447928, 15087, -1 *(399 + $stage) , 178017293, -1);
			case 84:
				return new Monster((198 + 2 * $stage) , 1, 12460, 5781, 5578, 11994, 7980, 365356, 548792, 88041464, 15087, -1 *(399 + $stage) , 178017293, -1);
			case 85:
				return new Monster((198 + 2 * $stage) , 3, 6214, 5957, 12883, 8525, 11994, 365356, 548792, 95076544, 15087, -1 *(399 + $stage) , 178017293, -1);
			case 86:
				return new Monster((198 + 2 * $stage) , 2, 3567, 3607, 7767, 7544, 5307, 365356, 548792, 39498144, 15087, -1 *(399 + $stage) , 178017293, -1);
			case 87:
				return new Monster((198 + 2 * $stage) , 1, 12410, 5781, 5578, 11994, 7980, 365356, 548792, 45123431, 15087, -1 *(399 + $stage) , 178017293, -1);
			case 88:
				return new Monster((198 + 2 * $stage) , 1, 12820, 5781, 5578, 11994, 7980, 365356, 548792, 57432123, 15087, -1 *(399 + $stage) , 178017293, -1);
			case 89:
				return new Monster((198 + 2 * $stage) , 1, 13230, 5781, 5578, 12394, 7980, 365356, 548792, 75123785, 15087, -1 *(399 + $stage) , 178017293, -1);
			case 90:
				return new Monster((198 + 2 * $stage) , 1, 14360, 5781, 5578, 12994, 7980, 365356, 548792, 95126412, 15087, -1 *(399 + $stage) , 178017293, -1);
			case 91:
				return new Monster((198 + 2 * $stage) , 1, 14440, 5781, 5578, 13594, 7980, 365356, 548792, 63234112, 15087, -1 *(399 + $stage) , 178017293, -1);
			case 92:
				return new Monster((198 + 2 * $stage) , 1, 14830, 5781, 5578, 13994, 7980, 365356, 548792, 84412354, 15087, -1 *(399 + $stage) , 178017293, -1);
			case 93:
				return new Monster((198 + 2 * $stage) , 1, 15020, 5781, 5578, 14994, 7980, 365356, 548792, 96543213, 15087, -1 *(399 + $stage) , 178017293, -1);
			case 94:
				return new Monster((198 + 2 * $stage) , 1, 15430, 5781, 5578, 14394, 7980, 365356, 548792, 80541035, 15087, -1 *(399 + $stage) , 178017293, -1);
			case 95:
				return new Monster((198 + 2 * $stage) , 1, 15680, 5781, 5578, 15994, 7980, 365356, 548792, 93312345, 15087, -1 *(399 + $stage) , 178017293, -1);
			case 96:
				return new Monster((198 + 2 * $stage) , 1, 16070, 5781, 5578, 15994, 7980, 365356, 548792, 53354621, 15087, -1 *(399 + $stage) , 178017293, -1);
			case 97:
				return new Monster((198 + 2 * $stage) , 1, 16210, 5781, 5578, 16494, 7980, 365356, 548792, 65432163, 15087, -1 *(399 + $stage) , 178017293, -1);
			case 98:
				return new Monster((198 + 2 * $stage) , 1, 16420, 5781, 5578, 16994, 7980, 365356, 548792, 85531567, 15087, -1 *(399 + $stage) , 178017293, -1);
			case 99:
				return new Monster((198 + 2 * $stage) , 1, 17450, 5781, 5578, 17594, 7980, 365356, 548792, 98543123, 15087, -1 *(399 + $stage) , 178017293, -1);
			case 100:
				return new Monster((198 + 2 * $stage) , 1, 18000, 5781, 5578, 18994, 7980, 365356, 548792, 100000000, 15087, -1 *(399 + $stage) , 178017293, -1);
		}
		
		return null;
	}

	public static function getGuildPortalMonster($lvl){
		$stage = (($lvl - 1) % 10) + 1;
		// $lvl++;
		// var_dump($stage);
		// var_dump($lvl);
		$lvl++;
		switch($lvl){
			case 1:
				return new Monster(200, 3, 955, 3836, 967, 1248100, 1432, 365356, 548792, 1003472384, 15087, 500, 178017293, -1);
			case 2:
				return new Monster(206, 3, 1057, 4257, 1057, 1394050, 1570, 365356, 548792, 1154273408, 15087, 501, 178017293, -1);
			case 3:
				return new Monster(212, 1, 4644, 1648, 1619, 1504650, 1141, 365356, 548792, 1602452224, 15087, 502, 178017293, -1);
			case 4:
				return new Monster(218, 1, 4989, 1755, 1737, 1638000, 1257, 365356, 548792, 1793609984, 15087, 503, 178017293, -1);
			case 5:
				return new Monster(224, 1, 5359, 1867, 1847, 1761200, 1324, 365356, 548792, 1981350016, 15087, 504, 178017293, -1);
			case 6:
				return new Monster(230, 1, 6394, 2047, 2013, 1703665, 1405, 365356, 548792, 1967733120, 15087, 505, 178017293, -1);
			case 7:
				return new Monster(236, 1, 7864, 2215, 2192, 1664159, 1556, 365356, 548792, 1972028416, 15087, 506, 178017293, -1);
			case 8:
				return new Monster(242, 3, 1675, 7273, 1671, 2044152, 2455, 365356, 548792, 1986915712, 15087, 507, 178017293, -1);
			case 9:
				return new Monster(248, 1, 10527, 2536, 2458, 1603929, 1721, 365356, 548792, 1996891648, 15087, 508, 178017293, -1);
			case 10:
				return new Monster(254, 2, 1879, 1909, 7710, 2465050, 2774, 365356, 548792, 1257175552, 15087, 509, 178017293, -1);
			
			case 11:
				return new Monster(260 , 3, 2011, 11354, 2005, 1890766, 2947, 365356, 548792, 1973959680, 15087, 510, 178017293, -1);
			case 12:
				return new Monster(266, 1, 16374, 3029, 2946, 1481540, 2038, 365356, 548792, 1977855872, 15087, 511, 178017293, -1);
			case 13:
				return new Monster(274, 2, 2254, 2288, 9230, 2969400, 3313, 365356, 548792, 1621292416, 15087, 512, 178017293, -1);
			case 14:
				return new Monster(280, 2, 2365, 2412, 9744, 3140200, 3494, 365356, 548792, 1752231552, 15087, 513, 178017293, -1);
			case 15:
				return new Monster(286, 1, 24734, 3588, 3501, 1384461, 2394, 365356, 548792, 1972856960, 15087, 514, 178017293, -1);
			case 16:
				return new Monster(292, 3, 2700, 22630, 2691, 1691729, 3907, 365356, 548792, 1969172608, 15087, 515, 178017293, -1);
			case 17:
				return new Monster(298, 3, 2823, 25316, 2813, 1675855, 4104, 365356, 548792, 1990915712, 15087, 516, 178017293, -1);
			case 18:
				return new Monster(304, 1, 35079, 4151, 4060, 1315900, 2748, 365356, 548792, 1993588480, 15087, 517, 178017293, -1);
			case 19:
				return new Monster(310, 1, 37208, 4226, 4175, 1294388, 2787, 365356, 548792, 1999829504, 15087, 518, 178017293, -1);
			case 20:
				return new Monster(314, 2, 3022, 3073, 15808, 3164802, 4430, 365356, 548792, 1993825280, 15087, 519, 178017293, -1);
		
			case 21:
				return new Monster(320, 1, 42026, 4404, 4313, 1240767, 2893, 365356, 548792, 1991431040, 15087, 520, 178017293, -1);
			case 22:
				return new Monster(326, 2, 3164, 3215, 17814, 3046282, 4568, 365356, 548792, 1992268416, 15087, 521, 178017293, -1);
			case 23:
				return new Monster(332, 2, 3203, 3254, 18881, 2978933, 4683, 365356, 548792, 1983969408, 15087, 522, 178017293, -1);
			case 24:
				return new Monster(338, 1, 50181, 4657, 4566, 1165639, 3038, 365356, 548792, 1975758080, 15087, 523, 178017293, -1);
			case 25:
				return new Monster(344, 3, 3385, 42562, 3375, 1428058, 4831, 365356, 548792, 1970720000, 15087, 524, 178017293, -1);
			case 26:
				return new Monster(350, 1, 56194, 4795, 4756, 1117865, 3156, 365356, 548792, 1961853056, 15087, 525, 178017293, -1);
			case 27:
				return new Monster(356, 1, 73865, 5464, 5413, 1111913, 3535, 365356, 548792, 1984764672, 15087, 526, 178017293, -1);
			case 28:
				return new Monster(362, 3, 4126, 66187, 4076, 1373206, 5868, 365356, 548792, 1993895168, 15087, 527, 178017293, -1);
			case 29:
				return new Monster(368, 1, 94038, 6040, 6001, 1070322, 3867, 365356, 548792, 1974744064, 15087, 528, 178017293, -1);
			case 30:
				return new Monster(374, 2, 4484, 4535, 41801, 2658346, 6480, 365356, 548792, 1993759488, 15087, 529, 178017293, -1);
				// end of known data
		
			case 31:
				return new Monster(380, 2, 955, 3836, 967, 1248100, 1432, 365356, 548792, 1003472384, 15087, 530, 178017293, -1);
			case 32:
				return new Monster(386, 2, 955, 3836, 967, 1248100, 1432, 365356, 548792, 1003472384, 15087, 531, 178017293, -1);
			case 33:
				return new Monster(392, 2, 955, 3836, 967, 1248100, 1432, 365356, 548792, 1003472384, 15087, 532, 178017293, -1);
			case 34:
				return new Monster(398, 2, 955, 3836, 967, 1248100, 1432, 365356, 548792, 1003472384, 15087, 533, 178017293, -1);
			case 35:
				return new Monster(404, 2, 955, 3836, 967, 1248100, 1432, 365356, 548792, 1003472384, 15087, 534, 178017293, -1);
			case 36:
				return new Monster(410, 2, 955, 3836, 967, 1248100, 1432, 365356, 548792, 1003472384, 15087, 535, 178017293, -1);
			case 37:
				return new Monster(416, 2, 955, 3836, 967, 1248100, 1432, 365356, 548792, 1003472384, 15087, 536, 178017293, -1);
			case 38:
				return new Monster(422, 2, 955, 3836, 967, 1248100, 1432, 365356, 548792, 1003472384, 15087, 537, 178017293, -1);
			case 39:
				return new Monster(428, 2, 955, 3836, 967, 1248100, 1432, 365356, 548792, 1003472384, 15087, 538, 178017293, -1);
			case 40:
				return new Monster(434, 2, 955, 3836, 967, 1248100, 1432, 365356, 548792, 1003472384, 15087, 539, 178017293, -1);
		
			case 41:
				return new Monster(440, 2, 955, 3836, 967, 1248100, 1432, 365356, 548792, 1003472384, 15087, 540, 178017293, -1);
			case 42:
				return new Monster(446, 2, 955, 3836, 967, 1248100, 1432, 365356, 548792, 1003472384, 15087, 541, 178017293, -1);
			case 43:
				return new Monster(452, 2, 955, 3836, 967, 1248100, 1432, 365356, 548792, 1003472384, 15087, 542, 178017293, -1);
			case 44:
				return new Monster(458, 2, 955, 3836, 967, 1248100, 1432, 365356, 548792, 1003472384, 15087, 543, 178017293, -1);
			case 45:
				return new Monster(464, 2, 955, 3836, 967, 1248100, 1432, 365356, 548792, 1003472384, 15087, 544, 178017293, -1);
			case 46:
				return new Monster(470, 2, 955, 3836, 967, 1248100, 1432, 365356, 548792, 1003472384, 15087, 545, 178017293, -1);
			case 47:
				return new Monster(476, 2, 955, 3836, 967, 1248100, 1432, 365356, 548792, 1003472384, 15087, 546, 178017293, -1);
			case 48:
				return new Monster(482, 2, 955, 3836, 967, 1248100, 1432, 365356, 548792, 1003472384, 15087, 547, 178017293, -1);
			case 49:
				return new Monster(488, 2, 955, 3836, 967, 1248100, 1432, 365356, 548792, 1003472384, 15087, 548, 178017293, -1);
			case 50:
				return new Monster(494, 2, 955, 3836, 967, 1248100, 1432, 365356, 548792, 1003472384, 15087, 549, 178017293, -1);
		
		}
	}

	public static function getPortalMonster($lvl){
		$stage = (($lvl - 1) % 10) + 1;
		switch ($lvl) {
				case 1:
					return new Monster((194 + 6 * $stage) , 1, 3835, 1344, 1330, 35760, 945, 365356, 548792, 35938800, 15087, (549 + $stage) , 178017293, -1);
				case 2:
					return new Monster((194 + 6 * $stage) , 1, 4308, 1490, 1475, 39810, 1077, 365356, 548792, 41203352, 15087, (549 + $stage) , 178017293, -1);
				case 3:
					return new Monster((194 + 6 * $stage) , 1, 4654, 1646, 1577, 43090, 1141, 365356, 548792, 45890848, 15087, (549 + $stage) , 178017293, -1);
				case 4:
					return new Monster((194 + 6 * $stage) , 3, 1259, 5010, 1257, 46900, 1811, 365356, 548792, 41084400, 15087, (549 + $stage) , 178017293, -1);
				case 5:
					return new Monster((194 + 6 * $stage) , 1, 5357, 1877, 1857, 50300, 1334, 365356, 548792, 56587500, 15087, (549 + $stage) , 178017293, -1);
				case 6:
					return new Monster((194 + 6 * $stage) , 2, 1448, 1473, 5852, 52910, 2092, 365356, 548792, 24444420, 15087, (549 + $stage) , 178017293, -1);
				case 7:
					return new Monster((194 + 6 * $stage) , 1, 6307, 2225, 2190, 59480, 1514, 365356, 548792, 70483800, 15087, (549 + $stage) , 178017293, -1);
				case 8:
					return new Monster((194 + 6 * $stage) , 1, 6707, 2351, 2327, 63300, 1641, 365356, 548792, 76909504, 15087, (549 + $stage) , 178017293, -1);
				case 9:
					return new Monster((194 + 6 * $stage) , 3, 1825, 7181, 1768, 67370, 2599, 365356, 548792, 67100520, 15087, (549 + $stage) , 178017293, -1);
				case 10:
					return new Monster((194 + 6 * $stage) , 1, 7575, 2670, 2643, 71650, 1804, 365356, 548792, 91353752, 15087, (549 + $stage) , 178017293, -1);
				
				case 11:
					return new Monster((254 + 6 * $stage) , 3, 2021, 8052, 2015, 76260, 2945, 365356, 548792, 79615440, 15087, (559 + $stage) , 178017293, -1);
				case 12:
					return new Monster((254 + 6 * $stage) , 2, 2145, 2137, 8676, 79570, 3108, 365356, 548792, 42490380, 15087, (559 + $stage) , 178017293, -1);
				case 13:
					return new Monster((254 + 6 * $stage) , 2, 2252, 2298, 9240, 84820, 3271, 365356, 548792, 46311720, 15087, (559 + $stage) , 178017293, -1);
				case 14:
					return new Monster((254 + 6 * $stage) , 3, 2411, 9601, 2403, 91250, 3501, 365356, 548792, 101835000, 15087, (559 + $stage) , 178017293, -1);
				case 15:
					return new Monster((254 + 6 * $stage) , 1, 10178, 3546, 3499, 96320, 2404, 365356, 548792, 137256000, 15087, (559 + $stage) , 178017293, -1);
				case 16:
					return new Monster((254 + 6 * $stage) , 1, 10716, 3773, 3736, 102050, 2507, 365356, 548792, 148482752, 15087, (559 + $stage) , 178017293, -1);
				case 17:
					return new Monster((254 + 6 * $stage) , 3, 2833, 11280, 2823, 107530, 4102, 365356, 548792, 127745640, 15087, (559 + $stage) , 178017293, -1);
				case 18:
					return new Monster((254 + 6 * $stage) , 2, 2942, 2941, 11900, 110310, 4250, 365356, 548792, 66847860, 15087, (559 + $stage) , 178017293, -1);
				case 19:
					return new Monster((254 + 6 * $stage) , 2, 2993, 3032, 12183, 112620, 4313, 365356, 548792, 69599160, 15087, (559 + $stage) , 178017293, -1);
				case 20:
					return new Monster((254 + 6 * $stage) , 2, 3032, 3083, 12402, 115330, 4440, 365356, 548792, 72657904, 15087, (559 + $stage) , 178017293, -1);
			
				case 21:
					return new Monster((314 + 6 * $stage) , 3, 3163, 12462, 3113, 119120, 4513, 365356, 548792, 152950080, 15087, (569 + $stage) , 178017293, -1);
				case 22:
					return new Monster((314 + 6 * $stage) , 3, 3214, 12733, 3204, 121430, 4576, 365356, 548792, 158830432, 15087, (569 + $stage) , 178017293, -1);
				case 23:
					return new Monster((314 + 6 * $stage) , 3, 3253, 12964, 3243, 124140, 4703, 365356, 548792, 165354480, 15087, (569 + $stage) , 178017293, -1);
				case 24:
					return new Monster((314 + 6 * $stage) , 2, 3304, 3303, 13354, 124730, 4756, 365356, 548792, 84566944, 15087, (569 + $stage) , 178017293, -1);
				case 25:
					return new Monster((314 + 6 * $stage) , 3, 3395, 13454, 3385, 128640, 4829, 365356, 548792, 177853200, 15087, (569 + $stage) , 178017293, -1);
				case 26:
					return new Monster((314 + 6 * $stage) , 1, 13674, 4805, 4754, 131350, 3166, 365356, 548792, 230519248, 15087, (569 + $stage) , 178017293, -1);
				case 27:
					return new Monster((314 + 6 * $stage) , 3, 3909, 15600, 3899, 150620, 5613, 365356, 548792, 215085360, 15087, (569 + $stage) , 178017293, -1);
				case 28:
					return new Monster((314 + 6 * $stage) , 1, 16416, 5727, 5728, 158250, 3680, 365356, 548792, 287223744, 15087, (569 + $stage) , 178017293, -1);
				case 29:
					return new Monster((314 + 6 * $stage) , 2, 4283, 4334, 17409, 165280, 6139, 365356, 548792, 121976640, 15087, (569 + $stage) , 178017293, -1);
				case 30:
					return new Monster((314 + 6 * $stage) , 2, 4494, 4533, 18268, 173990, 6478, 365356, 548792, 130492496, 15087, (569 + $stage) , 178017293, -1);
			
				case 31:
					return new Monster((374 + 6 * $stage) , 3, 4733, 18756, 4671, 182060, 6713, 365356, 548792, 277459456, 15087, (579 + $stage) , 178017293, -1);
				case 32:
					return new Monster((374 + 6 * $stage) , 1, 19740, 6929, 6890, 192010, 4328, 365356, 548792, 371539360, 15087, (579 + $stage) , 178017293, -1);
				case 33:
					return new Monster((374 + 6 * $stage) , 1, 20459, 7164, 7125, 199200, 4505, 365356, 548792, 391428000, 15087, (579 + $stage) , 178017293, -1);
				case 34:
					return new Monster((374 + 6 * $stage) , 1, 21242, 7417, 7366, 206510, 4646, 365356, 548792, 411987456, 15087, (579 + $stage) , 178017293, -1);
				case 35:
					return new Monster((374 + 6 * $stage) , 2, 5477, 5528, 22179, 212580, 7809, 365356, 548792, 172189792, 15087, (579 + $stage) , 178017293, -1);
					// end of known data :(
				case 36:
					return new Monster((374 + 6 * $stage) , 2, 955, 3836, 967, 1248100, 1432, 365356, 548792, 1003472384, 15087, (579 + $stage) , 178017293, -1);
				case 37:
					return new Monster((374 + 6 * $stage) , 2, 955, 3836, 967, 1248100, 1432, 365356, 548792, 1003472384, 15087, (579 + $stage) , 178017293, -1);
				case 38:
					return new Monster((374 + 6 * $stage) , 2, 955, 3836, 967, 1248100, 1432, 365356, 548792, 1003472384, 15087, (579 + $stage) , 178017293, -1);
				case 39:
					return new Monster((374 + 6 * $stage) , 2, 955, 3836, 967, 1248100, 1432, 365356, 548792, 1003472384, 15087, (579 + $stage) , 178017293, -1);
				case 40:
					return new Monster((374 + 6 * $stage) , 2, 955, 3836, 967, 1248100, 1432, 365356, 548792, 1003472384, 15087, (579 + $stage) , 178017293, -1);
			
				case 41:
					return new Monster((434 + 6 * $stage) , 2, 955, 3836, 967, 1248100, 1432, 365356, 548792, 1003472384, 15087, (589 + $stage) , 178017293, -1);
				case 42:
					return new Monster((434 + 6 * $stage) , 2, 955, 3836, 967, 1248100, 1432, 365356, 548792, 1003472384, 15087, (589 + $stage) , 178017293, -1);
				case 43:
					return new Monster((434 + 6 * $stage) , 2, 955, 3836, 967, 1248100, 1432, 365356, 548792, 1003472384, 15087, (589 + $stage) , 178017293, -1);
				case 44:
					return new Monster((434 + 6 * $stage) , 2, 955, 3836, 967, 1248100, 1432, 365356, 548792, 1003472384, 15087, (589 + $stage) , 178017293, -1);
				case 45:
					return new Monster((434 + 6 * $stage) , 2, 955, 3836, 967, 1248100, 1432, 365356, 548792, 1003472384, 15087, (589 + $stage) , 178017293, -1);
				case 46:
					return new Monster((434 + 6 * $stage) , 2, 955, 3836, 967, 1248100, 1432, 365356, 548792, 1003472384, 15087, (589 + $stage) , 178017293, -1);
				case 47:
					return new Monster((434 + 6 * $stage) , 2, 955, 3836, 967, 1248100, 1432, 365356, 548792, 1003472384, 15087, (589 + $stage) , 178017293, -1);
				case 48:
					return new Monster((434 + 6 * $stage) , 2, 955, 3836, 967, 1248100, 1432, 365356, 548792, 1003472384, 15087, (589 + $stage) , 178017293, -1);
				case 49:
					return new Monster((434 + 6 * $stage) , 2, 955, 3836, 967, 1248100, 1432, 365356, 548792, 1003472384, 15087, (589 + $stage) , 178017293, -1);
				case 50:
					return new Monster((434 + 6 * $stage) , 2, 955, 3836, 967, 1248100, 1432, 365356, 548792, 1003472384, 15087, (589 + $stage) , 178017293, -1);
				
		}
	}

	public static function getHellevatorMonster($lvl, $playerLvl = 1){
		$floor = max(0, (int)$lvl) + 1;
		$classCycle = [1, 2, 3];
		$class = $classCycle[($floor - 1) % 3];

		$monsterLvl = max(1, min(500, $floor));
		$growth = 1 + (($floor - 1) * 0.065);

		$main = (int)round((35 + ($monsterLvl * 5)) * $growth);
		$side = max(1, (int)round($main * 0.62));
		$wit = max(1, (int)round($main * 0.92));
		$luck = max(1, (int)round($main * 0.55));

		$str = $side;
		$dex = $side;
		$int = $side;
		if ($class == 1) {
			$str = $main;
		} elseif ($class == 2) {
			$int = $main;
		} else {
			$dex = $main;
		}

		$dmgMin = max(1, (int)round((($monsterLvl * 2) + ($floor * 2)) * $growth));
		$dmgMax = max($dmgMin + 1, (int)round($dmgMin * 1.35));
		$hp = max(1, (int)round((($monsterLvl * 95) + 350) * (1 + (($floor - 1) * 0.07))));
		$exp = max(1, (int)round(($monsterLvl * 75) + ($floor * 25)));

		$cap = 2000000000;
		$str = max(1, min($cap, $str));
		$dex = max(1, min($cap, $dex));
		$int = max(1, min($cap, $int));
		$wit = max(1, min($cap, $wit));
		$luck = max(1, min($cap, $luck));
		$dmgMin = max(1, min($cap, $dmgMin));
		$dmgMax = max($dmgMin + 1, min($cap, $dmgMax));
		$hp = max(1, min($cap, $hp));
		$exp = max(0, min($cap, $exp));

		// ── HELLEVATOR CANAVAR ID → BÖLGE/ARKA PLAN ────────────────────────────────────────────
		// Dil dosyasında yerelleştirilmiş isimler 6000-6077 arasında (78 canavar) ve BÖLGEYE göre
		// gruplanmış (client enum GuildTournamentArea): 6000-6012 Anger · 6014-6025 Lust ·
		// 6026-6037 Treason · 6038 Lucifer(boss) · 6039+ Fraud/Gluttony/Greed.
		// ESKİDEN: 6000 + (($floor-1) % 39) → sadece ilk 39 ID kullanılıyor, her 39 katta başa
		// sarıyor ve Fraud/Gluttony/Greed bölgelerine HİÇ ulaşılmıyordu → savaş arka planı
		// beklenen şekilde ilerlemiyordu (kullanıcının arkadaşı bildirdi: "bg hep aynı kalıyor").
		// ŞİMDİ: ID kat ilerledikçe MONOTON artar; oyuncu Dante'nin katmanları gibi bölge bölge iner.
		$__hellFirstId = 6000;
		$__hellIdCount = 78; // 6000..6077
		$__hellMaxFloor = function_exists('getHellevatorMaxLevels') ? max(1, (int) getHellevatorMaxLevels()) : 500;
		$__hellIdx = (int) floor((($floor - 1) / $__hellMaxFloor) * $__hellIdCount);
		$monsterId = $__hellFirstId + max(0, min($__hellIdCount - 1, $__hellIdx));

		return new Monster($monsterLvl, $class, $str, $dex, $int, $wit, $luck, $dmgMin, $dmgMax, $hp, 1, $monsterId, $exp, 50, 0);
	}

	public static function getGuildRaid($lvl){
		switch ($lvl) {
			case 0:
			return [new Monster(10, 2, 45, 49, 98, 146, 44, 130, 390, 3212, 100, 74, 0, 0),
					new Monster(10, 2, 45, 49, 98, 146, 44, 130, 390, 3212, 100, 24, 0, 0),
					new Monster(10, 2, 45, 49, 98, 146, 44, 130, 390, 3212, 100, 74, 0, 0),
					new Monster(10, 2, 45, 49, 98, 146, 44, 130, 390, 3212, 100, 24, 0, 0),
					new Monster(10, 2, 45, 49, 98, 146, 44, 130, 390, 3212, 100, 74, 0, 0),
					new Monster(10, 2, 45, 49, 98, 146, 44, 130, 390, 3212, 100, 24, 0, 0),
					new Monster(10, 2, 45, 49, 98, 146, 44, 130, 390, 3212, 100, 74, 0, 0),
					new Monster(10, 2, 45, 49, 98, 146, 44, 130, 390, 3212, 100, 24, 0, 0),
					new Monster(16, 3, 79, 185, 78, 373, 89, 266, 798, 25364, 400, 74, 0, 0),
					new Monster(26, 1, 341, 128, 115, 741, 134, 735, 2205, 100035, 1300, 24, 0, 0),
					new Monster(36, 3, 133, 571, 141, 1634, 218, 2262, 6786, 241832, 900, 74, 0, 0),
					new Monster(50, 3, 209, 804, 202, 5329, 277, 4536, 13608, 1087116, 1250, 195, 0, 0)];
			case 1:
			return [new Monster(10, 2, 45, 49, 98, 146, 44, 130, 390, 3212, 100, 74, 0, 0),
					new Monster(10, 2, 45, 49, 98, 146, 44, 130, 390, 3212, 100, 24, 0, 0),
					new Monster(10, 2, 45, 49, 98, 146, 44, 130, 390, 3212, 100, 74, 0, 0),
					new Monster(10, 2, 45, 49, 98, 146, 44, 130, 390, 3212, 100, 24, 0, 0),
					new Monster(10, 2, 45, 49, 98, 146, 44, 130, 390, 3212, 100, 74, 0, 0),
					new Monster(10, 2, 45, 49, 98, 146, 44, 130, 390, 3212, 100, 24, 0, 0),
					new Monster(10, 2, 45, 49, 98, 146, 44, 130, 390, 3212, 100, 74, 0, 0),
					new Monster(10, 2, 45, 49, 98, 146, 44, 130, 390, 3212, 100, 24, 0, 0),
					new Monster(12, 1, 114, 64, 56, 191, 48, 84, 252, 12415, 600, 74, 0, 0),
					new Monster(16, 3, 79, 185, 78, 248, 89, 266, 798, 16864, 400, 24, 0, 0),
					new Monster(26, 1, 341, 128, 115, 741, 134, 735, 2205, 100035, 1300, 74, 0, 0),
					new Monster(36, 3, 133, 571, 141, 980, 218, 2262, 6786, 145040, 900, 24, 0, 0),
					new Monster(46, 1, 729, 204, 173, 2048, 236, 2993, 8979, 481280, 2300, 74, 0, 0),
					new Monster(60, 3, 256, 988, 247, 7220, 356, 6831, 20493, 1761680, 1500, 193, 0, 0)];
			case 2:
			return [new Monster(10, 2, 45, 49, 98, 146, 44, 130, 390, 3212, 100, 24, 0, 0),
					new Monster(10, 2, 45, 49, 98, 146, 44, 130, 390, 3212, 100, 74, 0, 0),
					new Monster(10, 2, 45, 49, 98, 146, 44, 130, 390, 3212, 100, 24, 0, 0),
					new Monster(10, 2, 45, 49, 98, 146, 44, 130, 390, 3212, 100, 74, 0, 0),
					new Monster(10, 2, 45, 49, 98, 146, 44, 130, 390, 3212, 100, 24, 0, 0),
					new Monster(10, 2, 45, 49, 98, 146, 44, 130, 390, 3212, 100, 74, 0, 0),
					new Monster(10, 2, 45, 49, 98, 146, 44, 130, 390, 3212, 100, 24, 0, 0),
					new Monster(14, 1, 141, 74, 65, 235, 61, 135, 405, 17625, 700, 74, 0, 0),
					new Monster(18, 1, 203, 95, 84, 321, 88, 273, 819, 30495, 900, 24, 0, 0),
					new Monster(22, 2, 92, 94, 287, 376, 130, 1131, 3393, 17296, 220, 74, 0, 0),
					new Monster(26, 1, 341, 128, 115, 494, 134, 735, 2205, 66690, 1300, 24, 0, 0),
					new Monster(36, 3, 133, 571, 141, 980, 218, 2262, 6786, 145040, 900, 74, 0, 0),
					new Monster(46, 1, 729, 204, 173, 1536, 236, 2993, 8979, 360960, 2300, 24, 0, 0),
					new Monster(56, 3, 237, 912, 228, 2584, 327, 5888, 17664, 589152, 1400, 74, 0, 0),
					new Monster(70, 1, 1178, 365, 342, 9120, 323, 7670, 23010, 3237600, 3500, 194, 0, 0)];
			case 3:
			return [new Monster(10, 2, 45, 49, 98, 146, 44, 130, 390, 3212, 100, 10, 0, 0),
					new Monster(10, 2, 45, 49, 98, 146, 44, 130, 390, 3212, 100, 19, 0, 0),
					new Monster(10, 2, 45, 49, 98, 146, 44, 130, 390, 3212, 100, 41, 0, 0),
					new Monster(10, 2, 45, 49, 98, 146, 44, 130, 390, 3212, 100, 11, 0, 0),
					new Monster(12, 1, 114, 64, 56, 191, 48, 84, 252, 12415, 600, 39, 0, 0),
					new Monster(16, 3, 79, 185, 78, 248, 89, 266, 798, 16864, 400, 10, 0, 0),
					new Monster(20, 3, 95, 250, 95, 330, 113, 494, 1482, 27720, 500, 19, 0, 0),
					new Monster(24, 1, 301, 119, 111, 452, 123, 589, 1767, 56500, 1200, 41, 0, 0),
					new Monster(28, 1, 373, 131, 118, 539, 144, 874, 2622, 78155, 1400, 11, 0, 0),
					new Monster(32, 3, 147, 461, 152, 524, 194, 1598, 4794, 69168, 800, 39, 0, 0),
					new Monster(36, 3, 133, 571, 141, 653, 218, 2262, 6786, 96644, 900, 10, 0, 0),
					new Monster(46, 1, 729, 204, 173, 1024, 236, 2993, 8979, 240640, 2300, 19, 0, 0),
					new Monster(56, 3, 237, 912, 228, 1938, 327, 5888, 17664, 441864, 1400, 41, 0, 0),
					new Monster(66, 3, 285, 1102, 275, 3344, 399, 8436, 25308, 896192, 1650, 11, 0, 0),
					new Monster(80, 3, 351, 1368, 342, 11020, 498, 12878, 38634, 3570480, 2000, 196, 0, 0)];
			case 4:
			return [new Monster(10, 2, 45, 49, 98, 146, 44, 130, 390, 3212, 100, 86, 0, 0),
					new Monster(10, 2, 45, 49, 98, 146, 44, 130, 390, 3212, 100, 144, 0, 0),
					new Monster(14, 1, 141, 74, 65, 235, 61, 135, 405, 17625, 700, 87, 0, 0),
					new Monster(18, 1, 203, 95, 84, 321, 88, 273, 819, 30495, 900, 121, 0, 0),
					new Monster(22, 2, 92, 94, 287, 376, 130, 1160, 3480, 17296, 220, 191, 0, 0),
					new Monster(26, 1, 341, 128, 115, 494, 134, 735, 2205, 66690, 1300, 86, 0, 0),
					new Monster(30, 2, 119, 123, 437, 530, 183, 2552, 7656, 32860, 300, 53, 0, 0),
					new Monster(34, 3, 135, 526, 136, 575, 205, 1961, 5883, 80500, 850, 191, 0, 0),
					new Monster(38, 1, 562, 169, 153, 756, 185, 1881, 5643, 147420, 1900, 86, 0, 0),
					new Monster(42, 3, 194, 689, 212, 765, 234, 3243, 9729, 131580, 1050, 53, 0, 0),
					new Monster(46, 1, 729, 204, 173, 1024, 236, 2993, 8979, 240640, 2300, 191, 0, 0),
					new Monster(56, 3, 237, 912, 228, 1292, 327, 5888, 17664, 294576, 1400, 86, 0, 0),
					new Monster(66, 3, 285, 1102, 275, 2508, 399, 8547, 25641, 672144, 1650, 144, 0, 0),
					new Monster(76, 3, 332, 1292, 323, 4104, 470, 11570, 34710, 1264032, 1900, 130, 0, 0),
					new Monster(90, 1, 1558, 508, 484, 12920, 418, 13260, 39780, 5878600, 4500, 197, 0, 0)];
			case 5:
			return [new Monster(16, 3, 79, 185, 78, 248, 89, 266, 798, 16864, 400, 74, 0, 0),
					new Monster(20, 3, 95, 250, 95, 330, 113, 494, 1482, 27720, 500, 136, 0, 0),
					new Monster(24, 1, 301, 119, 111, 452, 123, 589, 1767, 56500, 1200, 71, 0, 0),
					new Monster(28, 1, 373, 131, 118, 539, 144, 874, 2622, 78155, 1400, 71, 0, 0),
					new Monster(32, 3, 147, 461, 152, 524, 194, 1598, 4794, 69168, 800, 50, 0, 0),
					new Monster(36, 3, 133, 571, 141, 653, 218, 2262, 6786, 96644, 900, 134, 0, 0),
					new Monster(40, 1, 583, 196, 181, 845, 226, 2065, 6195, 173225, 2000, 57, 0, 0),
					new Monster(44, 2, 181, 180, 741, 780, 246, 6675, 20025, 70200, 440, 74, 0, 0),
					new Monster(48, 1, 706, 230, 218, 1069, 233, 3053, 9159, 261905, 2400, 136, 0, 0),
					new Monster(52, 3, 218, 836, 209, 1141, 299, 4956, 14868, 241892, 1300, 71, 0, 0),
					new Monster(56, 3, 237, 912, 228, 1292, 327, 5888, 17664, 294576, 1400, 71, 0, 0),
					new Monster(66, 3, 285, 1102, 275, 1672, 399, 8547, 25641, 448096, 1650, 71, 0, 0),
					new Monster(76, 3, 332, 1292, 323, 3078, 470, 11570, 34710, 948024, 1900, 74, 0, 0),
					new Monster(86, 1, 1482, 479, 456, 4864, 399, 12069, 36207, 2115840, 4300, 112, 0, 0),
					new Monster(100, 3, 446, 1748, 437, 14820, 641, 20825, 62475, 5987280, 2500, 198, 0, 0)];
			case 6:
			return [new Monster(26, 1, 341, 128, 115, 494, 134, 735, 2205, 66690, 1300, 186, 0, 0),
					new Monster(30, 2, 119, 123, 437, 530, 183, 2552, 7656, 32860, 300, 104, 0, 0),
					new Monster(34, 3, 135, 526, 136, 575, 205, 1961, 5883, 80500, 850, 117, 0, 0),
					new Monster(38, 1, 562, 169, 153, 756, 185, 1881, 5643, 147420, 1900, 124, 0, 0),
					new Monster(42, 3, 194, 689, 212, 765, 234, 3243, 9729, 131580, 1050, 113, 0, 0),
					new Monster(46, 1, 729, 204, 173, 1024, 236, 2993, 8979, 240640, 2300, 3, 0, 0),
					new Monster(50, 3, 209, 804, 202, 1065, 277, 4617, 13851, 217260, 1250, 1, 0, 0),
					new Monster(54, 1, 874, 251, 228, 1216, 247, 4312, 12936, 334400, 2700, 113, 0, 0),
					new Monster(58, 3, 247, 950, 237, 1368, 342, 6432, 19296, 322848, 1450, 3, 0, 0),
					new Monster(62, 1, 1026, 308, 285, 1520, 285, 5871, 17613, 478800, 3100, 1, 0, 0),
					new Monster(66, 3, 285, 1102, 275, 1672, 399, 8547, 25641, 448096, 1650, 124, 0, 0),
					new Monster(76, 3, 332, 1292, 323, 2052, 470, 11570, 34710, 632016, 1900, 186, 0, 0),
					new Monster(86, 1, 1482, 479, 456, 3648, 399, 12069, 36207, 1586880, 4300, 104, 0, 0),
					new Monster(96, 1, 1672, 551, 527, 5624, 446, 15288, 45864, 2727640, 4800, 117, 0, 0),
					new Monster(110, 3, 494, 1938, 484, 16720, 712, 25608, 76824, 7423680, 2750, 199, 0, 0)];
			case 7:
			return [new Monster(36, 3, 133, 571, 141, 653, 218, 2262, 6786, 96644, 900, 106, 0, 0),
					new Monster(40, 1, 583, 196, 181, 845, 226, 2065, 6195, 173225, 2000, 5, 0, 0),
					new Monster(44, 2, 181, 180, 741, 780, 246, 6675, 20025, 70200, 440, 95, 0, 0),
					new Monster(48, 1, 706, 230, 218, 1069, 233, 3053, 9159, 261905, 2400, 191, 0, 0),
					new Monster(52, 3, 218, 836, 209, 1141, 299, 4956, 14868, 241892, 1300, 95, 0, 0),
					new Monster(56, 3, 237, 912, 228, 1292, 327, 5888, 17664, 294576, 1400, 86, 0, 0),
					new Monster(60, 3, 256, 988, 247, 1444, 356, 6831, 20493, 352336, 1500, 108, 0, 0),
					new Monster(64, 1, 1064, 323, 299, 1596, 294, 6313, 18939, 518700, 3200, 6, 0, 0),
					new Monster(68, 1, 1140, 351, 327, 1748, 313, 7245, 21735, 603060, 3400, 106, 0, 0),
					new Monster(72, 3, 313, 1216, 304, 1900, 441, 10248, 30744, 554800, 1800, 5, 0, 0),
					new Monster(76, 3, 332, 1292, 323, 2052, 470, 11570, 34710, 632016, 1900, 95, 0, 0),
					new Monster(86, 1, 1482, 479, 456, 2432, 399, 12069, 36207, 1057920, 4300, 191, 0, 0),
					new Monster(96, 1, 1672, 551, 527, 4218, 446, 15288, 45864, 2045730, 4800, 95, 0, 0),
					new Monster(106, 3, 475, 1862, 465, 6384, 684, 23749, 71247, 2732352, 2650, 86, 0, 0),
					new Monster(120, 2, 522, 541, 2204, 17860, 779, 57460, 172380, 4322120, 1200, 200, 0, 0)];
			case 8:
			return [new Monster(46, 1, 729, 204, 173, 1024, 236, 2993, 8979, 240640, 2300, 84, 0, 0),
					new Monster(50, 3, 209, 804, 202, 1065, 277, 4617, 13851, 217260, 1250, 6, 0, 0),
					new Monster(54, 1, 874, 251, 228, 1216, 247, 4312, 12936, 334400, 2700, 90, 0, 0),
					new Monster(58, 3, 247, 950, 237, 1368, 342, 6432, 19296, 322848, 1450, 84, 0, 0),
					new Monster(62, 1, 1026, 308, 285, 1520, 285, 5871, 17613, 478800, 3100, 122, 0, 0),
					new Monster(66, 3, 285, 1102, 275, 1672, 399, 8547, 25641, 448096, 1650, 6, 0, 0),
					new Monster(70, 1, 1178, 365, 342, 1824, 323, 7670, 23010, 647520, 3500, 31, 0, 0),
					new Monster(74, 1, 1254, 394, 370, 1976, 342, 8694, 26082, 741000, 3700, 32, 0, 0),
					new Monster(78, 3, 342, 1330, 332, 2128, 484, 12328, 36984, 672448, 1950, 32, 0, 0),
					new Monster(82, 3, 361, 1406, 351, 2280, 513, 13677, 41031, 756960, 2050, 3, 0, 0),
					new Monster(86, 1, 1482, 479, 456, 2432, 399, 12069, 36207, 1057920, 4300, 1, 0, 0),
					new Monster(96, 1, 1672, 551, 527, 2812, 446, 15288, 45864, 1363820, 4800, 57, 0, 0),
					new Monster(106, 3, 475, 1862, 465, 4788, 684, 23749, 71247, 2049264, 2650, 92, 0, 0),
					new Monster(116, 3, 522, 2052, 513, 7144, 779, 28634, 85902, 3343392, 2900, 85, 0, 0),
					new Monster(130, 3, 589, 2318, 579, 20520, 855, 36424, 109272, 10752480, 3250, 201, 0, 0)];
			case 9:
			return [new Monster(56, 3, 237, 912, 228, 1292, 327, 5888, 17664, 294576, 1400, 88, 0, 0),
					new Monster(60, 3, 256, 988, 247, 1444, 356, 6831, 20493, 352336, 1500, 86, 0, 0),
					new Monster(64, 1, 1064, 323, 299, 1596, 294, 6313, 18939, 518700, 3200, 155, 0, 0),
					new Monster(68, 1, 1140, 351, 327, 1748, 313, 7245, 21735, 603060, 3400, 167, 0, 0),
					new Monster(72, 3, 313, 1216, 304, 1900, 441, 10248, 30744, 554800, 1800, 88, 0, 0),
					new Monster(76, 3, 332, 1292, 323, 2052, 470, 11570, 34710, 632016, 1900, 86, 0, 0),
					new Monster(80, 3, 351, 1368, 342, 2204, 498, 12878, 38634, 714096, 2000, 155, 0, 0),
					new Monster(84, 1, 1444, 465, 441, 2356, 389, 11455, 34365, 1001300, 4200, 167, 0, 0),
					new Monster(88, 3, 389, 1520, 380, 2660, 555, 15912, 47736, 946960, 2200, 88, 0, 0),
					new Monster(92, 1, 1596, 522, 498, 2660, 427, 13920, 41760, 1236900, 4600, 86, 0, 0),
					new Monster(96, 1, 1672, 551, 527, 2660, 446, 15288, 45864, 1290100, 4800, 155, 0, 0),
					new Monster(106, 3, 475, 1862, 465, 3192, 684, 23749, 71247, 1366176, 2650, 167, 0, 0),
					new Monster(116, 3, 522, 2052, 513, 5358, 779, 28634, 85902, 2507544, 2900, 88, 0, 0),
					new Monster(126, 1, 2242, 764, 741, 7904, 589, 27225, 81675, 5019040, 6300, 156, 0, 0),
					new Monster(140, 3, 636, 2508, 627, 22420, 926, 42419, 127257, 12644880, 3500, 202, 0, 0)];
			case 10:
			return [new Monster(66, 3, 285, 1102, 275, 1672, 399, 8547, 25641, 448096, 1650, 9, 0, 0),
					new Monster(70, 1, 1178, 365, 342, 1824, 323, 7670, 23010, 647520, 3500, 12, 0, 0),
					new Monster(74, 1, 1254, 394, 370, 1976, 342, 8694, 26082, 741000, 3700, 97, 0, 0),
					new Monster(78, 3, 342, 1330, 332, 2128, 484, 12328, 36984, 672448, 1950, 112, 0, 0),
					new Monster(82, 3, 361, 1406, 351, 2280, 513, 13677, 41031, 756960, 2050, 115, 0, 0),
					new Monster(86, 1, 1482, 479, 456, 2432, 399, 12069, 36207, 1057920, 4300, 9, 0, 0),
					new Monster(90, 1, 1558, 508, 484, 2584, 418, 13260, 39780, 1175720, 4500, 12, 0, 0),
					new Monster(94, 1, 1634, 536, 513, 2736, 437, 14596, 43788, 1299600, 4700, 97, 0, 0),
					new Monster(98, 3, 437, 1710, 427, 2888, 627, 20124, 60372, 1143648, 2450, 112, 0, 0),
					new Monster(102, 3, 480, 1880, 470, 3192, 655, 23058, 69174, 1315104, 2550, 115, 0, 0),
					new Monster(106, 3, 475, 1862, 465, 3344, 684, 23749, 71247, 1431232, 2650, 9, 0, 0),
					new Monster(116, 3, 522, 2052, 513, 3572, 779, 28634, 85902, 1671696, 2900, 12, 0, 0),
					new Monster(126, 1, 2242, 764, 741, 5928, 589, 27225, 81675, 3764280, 6300, 97, 0, 0),
					new Monster(136, 2, 598, 617, 2508, 8360, 893, 74296, 222888, 2290640, 1360, 112, 0, 0),
					new Monster(150, 3, 684, 2698, 674, 24320, 997, 49140, 147420, 14689280, 3750, 203, 0, 0)];
			case 11:
			return [new Monster(76, 3, 332, 1292, 323, 2052, 470, 11570, 34710, 632016, 1900, 9, 0, 0),
					new Monster(80, 3, 351, 1368, 342, 2204, 498, 12878, 38634, 714096, 2000, 12, 0, 0),
					new Monster(84, 1, 1444, 465, 441, 2356, 389, 11455, 34365, 1001300, 4200, 97, 0, 0),
					new Monster(88, 3, 389, 1520, 380, 2660, 555, 15912, 47736, 946960, 2200, 112, 0, 0),
					new Monster(92, 1, 1596, 522, 498, 2660, 427, 13920, 41760, 1236900, 4600, 115, 0, 0),
					new Monster(96, 1, 1672, 551, 527, 2812, 446, 15288, 45864, 1363820, 4800, 9, 0, 0),
					new Monster(100, 3, 446, 1748, 437, 2964, 641, 20825, 62475, 1197456, 2500, 12, 0, 0),
					new Monster(104, 2, 446, 465, 2000, 2964, 665, 45024, 135072, 622440, 1040, 97, 0, 0),
					new Monster(108, 1, 1900, 636, 612, 3268, 503, 19673, 59019, 1781060, 5400, 112, 0, 0),
					new Monster(112, 3, 503, 1976, 494, 3420, 726, 26532, 79596, 1545840, 2800, 115, 0, 0),
					new Monster(116, 3, 522, 2052, 513, 3572, 779, 28634, 85902, 1671696, 2900, 9, 0, 0),
					new Monster(126, 1, 2242, 764, 741, 3952, 589, 27225, 81675, 2509520, 6300, 12, 0, 0),
					new Monster(136, 2, 598, 617, 2508, 6270, 893, 74296, 222888, 1717980, 1360, 97, 0, 0),
					new Monster(146, 1, 2622, 907, 883, 9576, 684, 37083, 111249, 7038360, 7300, 112, 0, 0),
					new Monster(160, 3, 731, 2888, 722, 26220, 1068, 56066, 168198, 16885680, 4000, 204, 0, 0)];
			case 12:
			return [new Monster(86, 1, 1482, 479, 456, 2432, 399, 12069, 36207, 1057920, 4300, 15, 0, 0),
					new Monster(90, 1, 1558, 508, 484, 2584, 418, 13260, 39780, 1175720, 4500, 16, 0, 0),
					new Monster(94, 1, 1634, 536, 513, 2736, 437, 14596, 43788, 1299600, 4700, 4, 0, 0),
					new Monster(98, 3, 437, 1710, 427, 2888, 627, 20124, 60372, 1143648, 2450, 14, 0, 0),
					new Monster(102, 3, 480, 1880, 470, 3040, 655, 23058, 69174, 1252480, 2550, 135, 0, 0),
					new Monster(106, 3, 475, 1862, 465, 3192, 684, 23749, 71247, 1366176, 2650, 133, 0, 0),
					new Monster(110, 3, 494, 1938, 484, 3344, 712, 25608, 76824, 1484736, 2750, 51, 0, 0),
					new Monster(114, 2, 494, 513, 2090, 3344, 736, 51870, 155610, 769120, 1140, 22, 0, 0),
					new Monster(118, 3, 532, 2090, 522, 3648, 769, 29820, 89460, 1736448, 2950, 16, 0, 0),
					new Monster(122, 1, 2166, 736, 712, 3800, 570, 25389, 76167, 2337000, 6100, 4, 0, 0),
					new Monster(126, 1, 2242, 764, 741, 3952, 589, 27225, 81675, 2509520, 6300, 14, 0, 0),
					new Monster(136, 2, 598, 617, 2508, 4180, 893, 74296, 222888, 1145320, 1360, 135, 0, 0),
					new Monster(146, 1, 2622, 907, 883, 7068, 684, 37083, 111249, 5194980, 7300, 133, 0, 0),
					new Monster(156, 2, 693, 712, 2888, 9880, 1035, 98549, 295647, 3102320, 1560, 51, 0, 0),
					new Monster(170, 1, 3078, 1078, 1054, 28120, 798, 50820, 152460, 24042600, 8500, 205, 0, 0)];
			case 13:
			return [new Monster(96, 1, 1672, 551, 527, 2812, 446, 15288, 45864, 1363820, 4800, 6, 0, 0),
					new Monster(100, 3, 446, 1748, 437, 2964, 641, 20825, 62475, 1197456, 2500, 11, 0, 0),
					new Monster(104, 2, 446, 465, 2000, 2964, 665, 45024, 135072, 622440, 1040, 5, 0, 0),
					new Monster(108, 1, 1900, 636, 612, 3268, 503, 19673, 59019, 1781060, 5400, 10, 0, 0),
					new Monster(112, 3, 503, 1976, 494, 3420, 726, 26532, 79596, 1545840, 2800, 5, 0, 0),
					new Monster(116, 3, 522, 2052, 513, 3572, 779, 28634, 85902, 1671696, 2900, 10, 0, 0),
					new Monster(120, 2, 522, 541, 2204, 3572, 779, 57460, 172380, 864424, 1200, 96, 0, 0),
					new Monster(124, 1, 2204, 750, 726, 3876, 579, 26299, 78897, 2422500, 6200, 6, 0, 0),
					new Monster(128, 3, 579, 2280, 570, 4028, 840, 35266, 105798, 2078448, 3200, 11, 0, 0),
					new Monster(132, 1, 2356, 807, 783, 4180, 617, 29972, 89916, 2779700, 6600, 5, 0, 0),
					new Monster(136, 2, 598, 617, 2508, 4180, 893, 74296, 222888, 1145320, 1360, 10, 0, 0),
					new Monster(146, 1, 2622, 907, 883, 4712, 684, 37083, 111249, 3463320, 7300, 5, 0, 0),
					new Monster(156, 2, 693, 712, 2888, 7410, 1035, 98549, 295647, 2326740, 1560, 10, 0, 0),
					new Monster(166, 2, 741, 760, 3078, 10640, 1106, 112112, 336336, 3553760, 1660, 5, 0, 0),
					new Monster(180, 3, 826, 3268, 817, 30210, 1211, 71613, 214839, 21872040, 4500, 206, 0, 0)];
			case 14:
			return [new Monster(106, 3, 475, 1862, 465, 3192, 684, 23749, 71247, 1366176, 2650, 115, 0, 0),
					new Monster(110, 3, 494, 1938, 484, 3344, 712, 25608, 76824, 1484736, 2750, 117, 0, 0),
					new Monster(114, 2, 494, 513, 2090, 3344, 736, 51870, 155610, 769120, 1140, 85, 0, 0),
					new Monster(118, 3, 532, 2090, 522, 3648, 769, 29820, 89460, 1736448, 2950, 115, 0, 0),
					new Monster(122, 1, 2166, 736, 712, 3800, 570, 25389, 76167, 2337000, 6100, 84, 0, 0),
					new Monster(126, 1, 2242, 764, 741, 3952, 589, 27225, 81675, 2509520, 6300, 84, 0, 0),
					new Monster(130, 3, 589, 2318, 579, 4104, 855, 36424, 109272, 2150496, 3250, 112, 0, 0),
					new Monster(134, 1, 2394, 821, 798, 4256, 627, 30960, 92880, 2872800, 6700, 6, 0, 0),
					new Monster(138, 1, 2470, 850, 826, 4408, 646, 32984, 98952, 3063560, 6900, 112, 0, 0),
					new Monster(142, 2, 627, 646, 2622, 4408, 935, 81530, 244590, 1260688, 1420, 6, 0, 0),
					new Monster(146, 1, 2622, 907, 883, 4712, 684, 37083, 111249, 3463320, 7300, 27, 0, 0),
					new Monster(156, 2, 693, 712, 2888, 4940, 1035, 98549, 295647, 1551160, 1560, 113, 0, 0),
					new Monster(166, 2, 741, 760, 3078, 7980, 1106, 112112, 336336, 2665320, 1660, 122, 0, 0),
					new Monster(176, 3, 807, 3192, 798, 11704, 1182, 68480, 205440, 8286432, 4400, 114, 0, 0),
					new Monster(190, 2, 855, 874, 3534, 31160, 1273, 147972, 443916, 11903120, 1900, 207, 0, 0)];
			case 15:
			return [new Monster(116, 3, 522, 2052, 513, 3572, 779, 28634, 85902, 1671696, 2900, 73, 0, 0),
					new Monster(120, 2, 522, 541, 2204, 3572, 779, 57460, 172380, 864424, 1200, 71, 0, 0),
					new Monster(124, 1, 2204, 750, 726, 3876, 579, 26299, 78897, 2422500, 6200, 24, 0, 0),
					new Monster(128, 3, 579, 2280, 570, 4028, 840, 35266, 105798, 2078448, 3200, 63, 0, 0),
					new Monster(132, 1, 2356, 807, 783, 4180, 617, 29972, 89916, 2779700, 6600, 50, 0, 0),
					new Monster(136, 2, 598, 617, 2508, 4180, 893, 74296, 222888, 1145320, 1360, 63, 0, 0),
					new Monster(140, 3, 636, 2508, 627, 4484, 926, 42419, 127257, 2528976, 3500, 50, 0, 0),
					new Monster(144, 3, 655, 2584, 646, 4636, 954, 45066, 135198, 2688880, 3600, 63, 0, 0),
					new Monster(148, 1, 2800, 970, 945, 4788, 730, 40183, 120549, 3567060, 7400, 50, 0, 0),
					new Monster(152, 1, 2736, 950, 926, 4940, 712, 40278, 120834, 3779100, 7600, 63, 0, 0),
					new Monster(156, 2, 693, 712, 2888, 4940, 1035, 98549, 295647, 1551160, 1560, 66, 0, 0),
					new Monster(166, 2, 741, 760, 3078, 5320, 1106, 112112, 336336, 1776880, 1660, 65, 0, 0),
					new Monster(176, 3, 807, 3192, 798, 8778, 1182, 68480, 205440, 6214824, 4400, 25, 0, 0),
					new Monster(185, 2, 831, 850, 3439, 12084, 1239, 140008, 420024, 4495248, 1850, 71, 0, 0),
					new Monster(200, 2, 902, 921, 3724, 33060, 1339, 164120, 492360, 13290120, 2000, 208, 0, 0)];
			case 16:
			return [new Monster(126, 1, 2242, 764, 741, 3952, 589, 27225, 81675, 2509520, 6300, 153, 0, 0),
					new Monster(130, 3, 589, 2318, 579, 4104, 855, 36424, 109272, 2150496, 3250, 151, 0, 0),
					new Monster(134, 1, 2394, 821, 798, 4256, 627, 30960, 92880, 2872800, 6700, 150, 0, 0),
					new Monster(138, 1, 2470, 850, 826, 4408, 646, 32984, 98952, 3063560, 6900, 150, 0, 0),
					new Monster(142, 2, 627, 646, 2622, 4408, 935, 81530, 244590, 1260688, 1420, 109, 0, 0),
					new Monster(146, 1, 2622, 907, 883, 4712, 684, 37083, 111249, 3463320, 7300, 131, 0, 0),
					new Monster(150, 3, 684, 2698, 674, 4864, 997, 49140, 147420, 2937856, 3750, 153, 0, 0),
					new Monster(154, 1, 2774, 964, 940, 5016, 722, 41422, 124266, 3887400, 7700, 151, 0, 0),
					new Monster(158, 3, 722, 2850, 712, 5168, 1054, 54912, 164736, 3286848, 3950, 150, 0, 0),
					new Monster(162, 1, 2926, 1021, 997, 5320, 760, 46001, 138003, 4335800, 8100, 150, 0, 0),
					new Monster(166, 2, 741, 760, 3078, 5320, 1106, 112112, 336336, 1776880, 1660, 109, 0, 0),
					new Monster(176, 3, 807, 3192, 798, 5852, 1182, 68480, 205440, 4143216, 4400, 131, 0, 0),
					new Monster(185, 2, 831, 850, 3439, 9063, 1239, 140008, 420024, 3371436, 1850, 153, 0, 0),
					new Monster(195, 2, 878, 897, 3629, 12844, 1306, 155727, 467181, 5034848, 1950, 111, 0, 0),
					new Monster(210, 1, 3838, 1349, 1325, 35720, 959, 78720, 236160, 37684600, 10500, 209, 0, 0)];
			case 17:
			return [new Monster(136, 2, 598, 617, 2508, 4180, 893, 74296, 222888, 1145320, 1360, 37, 0, 0),
					new Monster(140, 3, 636, 2508, 627, 4484, 926, 42419, 127257, 2528976, 3500, 74, 0, 0),
					new Monster(144, 3, 655, 2584, 646, 4636, 954, 45066, 135198, 2688880, 3600, 67, 0, 0),
					new Monster(148, 1, 2800, 970, 945, 4788, 730, 40183, 120549, 3567060, 7400, 68, 0, 0),
					new Monster(152, 1, 2736, 950, 926, 4940, 712, 40278, 120834, 3779100, 7600, 37, 0, 0),
					new Monster(156, 2, 693, 712, 2888, 4940, 1035, 98549, 295647, 1551160, 1560, 74, 0, 0),
					new Monster(160, 3, 731, 2888, 722, 5244, 1068, 56066, 168198, 3377136, 4000, 67, 0, 0),
					new Monster(164, 3, 750, 2964, 741, 5396, 1097, 59103, 177309, 3561360, 4100, 68, 0, 0),
					new Monster(168, 2, 750, 769, 3116, 5396, 1121, 114816, 344448, 1823848, 1680, 37, 0, 0),
					new Monster(172, 1, 3116, 1092, 1068, 5700, 807, 52104, 156312, 4930500, 8600, 74, 0, 0),
					new Monster(176, 3, 807, 3192, 798, 5852, 1182, 68480, 205440, 4143216, 4400, 13, 0, 0),
					new Monster(185, 2, 831, 850, 3439, 6042, 1239, 140008, 420024, 2247624, 1850, 23, 0, 0),
					new Monster(195, 2, 878, 897, 3629, 9633, 1306, 155727, 467181, 3776136, 1950, 21, 0, 0),
					new Monster(205, 3, 945, 3743, 935, 13908, 1377, 94125, 282375, 11460192, 5125, 4, 0, 0),
					new Monster(220, 1, 4028, 1415, 1391, 37620, 997, 86645, 259935, 41570100, 11000, 210, 0, 0)];
			case 18:
			return [new Monster(144, 3, 655, 2584, 646, 4636, 954, 45066, 135198, 2688880, 3600, 155, 0, 0),
					new Monster(148, 1, 2800, 970, 945, 4788, 730, 40183, 120549, 3567060, 7400, 155, 0, 0),
					new Monster(152, 1, 2736, 950, 926, 4940, 712, 40278, 120834, 3779100, 7600, 155, 0, 0),
					new Monster(156, 2, 693, 712, 2888, 4940, 1035, 98549, 295647, 1551160, 1560, 155, 0, 0),
					new Monster(160, 3, 731, 2888, 722, 5244, 1068, 56066, 168198, 3377136, 4000, 155, 0, 0),
					new Monster(164, 3, 750, 2964, 741, 5396, 1097, 59103, 177309, 3561360, 4100, 155, 0, 0),
					new Monster(168, 2, 750, 769, 3116, 5396, 1121, 114816, 344448, 1823848, 1680, 157, 0, 0),
					new Monster(172, 1, 3116, 1092, 1068, 5700, 807, 52104, 156312, 4930500, 8600, 155, 0, 0),
					new Monster(176, 3, 807, 3192, 798, 5852, 1182, 68480, 205440, 4143216, 4400, 155, 0, 0),
					new Monster(180, 3, 826, 3268, 817, 6004, 1211, 71613, 214839, 4346896, 4500, 155, 0, 0),
					new Monster(185, 2, 831, 850, 3439, 6042, 1239, 140008, 420024, 2247624, 1850, 155, 0, 0),
					new Monster(195, 2, 878, 897, 3629, 6422, 1306, 155727, 467181, 2517424, 1950, 155, 0, 0),
					new Monster(205, 3, 945, 3743, 935, 10431, 1377, 94125, 282375, 8595144, 5125, 155, 0, 0),
					new Monster(215, 1, 3933, 1382, 1358, 14668, 978, 82740, 248220, 15841440, 10750, 155, 0, 0),
					new Monster(230, 3, 1064, 4218, 1054, 39520, 1543, 119004, 357012, 36516480, 5750, 213, 0, 0)];
			case 19:
			return [new Monster(152, 1, 2736, 950, 926, 4940, 712, 40278, 120834, 3779100, 7600, 114, 0, 0),
					new Monster(156, 2, 693, 712, 2888, 4940, 1035, 98549, 295647, 1551160, 1560, 67, 0, 0),
					new Monster(160, 3, 731, 2888, 722, 5244, 1068, 56066, 168198, 3377136, 4000, 116, 0, 0),
					new Monster(164, 3, 750, 2964, 741, 5396, 1097, 59103, 177309, 3561360, 4100, 114, 0, 0),
					new Monster(168, 2, 750, 769, 3116, 5396, 1121, 114816, 344448, 1823848, 1680, 67, 0, 0),
					new Monster(172, 1, 3116, 1092, 1068, 5700, 807, 52104, 156312, 4930500, 8600, 116, 0, 0),
					new Monster(176, 3, 807, 3192, 798, 5852, 1182, 68480, 205440, 4143216, 4400, 114, 0, 0),
					new Monster(180, 3, 826, 3268, 817, 6004, 1211, 71613, 214839, 4346896, 4500, 67, 0, 0),
					new Monster(185, 2, 831, 850, 3439, 6042, 1239, 140008, 420024, 2247624, 1850, 116, 0, 0),
					new Monster(190, 2, 855, 874, 3534, 6232, 1273, 147972, 443916, 2380624, 1900, 114, 0, 0),
					new Monster(195, 2, 878, 897, 3629, 6422, 1306, 155727, 467181, 2517424, 1950, 67, 0, 0),
					new Monster(205, 3, 945, 3743, 935, 6954, 1377, 94125, 282375, 5730096, 5125, 116, 0, 0),
					new Monster(215, 1, 3933, 1382, 1358, 11001, 978, 82740, 248220, 11881080, 10750, 68, 0, 0),
					new Monster(225, 3, 1040, 4123, 1030, 15428, 1510, 113988, 341964, 13946912, 5625, 102, 0, 0),
					new Monster(240, 1, 4408, 1548, 1524, 41420, 1073, 103635, 310905, 49911100, 12000, 211, 0, 0)];
			case 20:
			return [new Monster(160, 3, 731, 2888, 722, 5244, 1068, 56066, 168198, 3377136, 4000, 168, 0, 0),
					new Monster(164, 3, 750, 2964, 741, 5396, 1097, 59103, 177309, 3561360, 4100, 168, 0, 0),
					new Monster(168, 2, 750, 769, 3116, 5396, 1121, 114816, 344448, 1823848, 1680, 166, 0, 0),
					new Monster(172, 1, 3116, 1092, 1068, 5700, 807, 52104, 156312, 4930500, 8600, 168, 0, 0),
					new Monster(176, 3, 807, 3192, 798, 5852, 1182, 68480, 205440, 4143216, 4400, 168, 0, 0),
					new Monster(180, 3, 826, 3268, 817, 6004, 1211, 71613, 214839, 4346896, 4500, 166, 0, 0),
					new Monster(185, 2, 831, 850, 3439, 6042, 1239, 140008, 420024, 2247624, 1850, 168, 0, 0),
					new Monster(190, 2, 855, 874, 3534, 6232, 1273, 147972, 443916, 2380624, 1900, 168, 0, 0),
					new Monster(195, 2, 878, 897, 3629, 6422, 1306, 155727, 467181, 2517424, 1950, 166, 0, 0),
					new Monster(200, 2, 902, 921, 3724, 6612, 1339, 164120, 492360, 2658024, 2000, 168, 0, 0),
					new Monster(205, 3, 945, 3743, 935, 6954, 1377, 94125, 282375, 5730096, 5125, 168, 0, 0),
					new Monster(215, 1, 3933, 1382, 1358, 7334, 978, 82740, 248220, 7920720, 10750, 166, 0, 0),
					new Monster(225, 3, 1040, 4123, 1030, 11571, 1510, 113988, 341964, 10460184, 5625, 168, 0, 0),
					new Monster(235, 2, 1068, 1087, 4389, 17556, 1572, 227841, 683523, 8286432, 2350, 168, 0, 0),
					new Monster(250, 1, 4598, 1615, 1591, 43320, 1111, 112700, 338100, 54366600, 12500, 212, 0, 0)];
			case 21:
			return [new Monster(168, 2, 750, 769, 3116, 5396, 1121, 114816, 344448, 1823848, 1680, 44, 0, 0),
					new Monster(172, 1, 3116, 1092, 1068, 5700, 807, 52104, 156312, 4930500, 8600, 41, 0, 0),
					new Monster(176, 3, 807, 3192, 798, 5852, 1182, 68480, 205440, 4143216, 4400, 120, 0, 0),
					new Monster(180, 3, 826, 3268, 817, 6004, 1211, 71613, 214839, 4346896, 4500, 40, 0, 0),
					new Monster(185, 2, 831, 850, 3439, 6042, 1239, 140008, 420024, 2247624, 1850, 110, 0, 0),
					new Monster(190, 2, 855, 874, 3534, 6232, 1273, 147972, 443916, 2380624, 1900, 110, 0, 0),
					new Monster(195, 2, 878, 897, 3629, 6422, 1306, 155727, 467181, 2517424, 1950, 110, 0, 0),
					new Monster(200, 2, 902, 921, 3724, 6612, 1339, 164120, 492360, 2658024, 2000, 110, 0, 0),
					new Monster(205, 3, 945, 3743, 935, 6954, 1377, 94125, 282375, 5730096, 5125, 42, 0, 0),
					new Monster(210, 1, 3838, 1349, 1325, 7144, 959, 78720, 236160, 7536920, 10500, 40, 0, 0),
					new Monster(215, 1, 3933, 1382, 1358, 7334, 978, 82740, 248220, 7920720, 10750, 39, 0, 0),
					new Monster(225, 3, 1040, 4123, 1030, 7714, 1510, 113988, 341964, 6973456, 5625, 44, 0, 0),
					new Monster(235, 2, 1068, 1087, 4389, 11913, 1572, 227841, 683523, 5622936, 2350, 41, 0, 0),
					new Monster(245, 1, 4503, 1581, 1558, 16948, 1092, 108240, 324720, 20846040, 12250, 42, 0, 0),
					new Monster(260, 3, 1206, 4788, 1197, 45220, 1743, 152801, 458403, 47209680, 6500, 214, 0, 0)];
			case 22:
			return [new Monster(176, 3, 807, 3192, 798, 5852, 1182, 68480, 205440, 4143216, 4400, 91, 0, 0),
					new Monster(180, 3, 826, 3268, 817, 6004, 1211, 71613, 214839, 4346896, 4500, 91, 0, 0),
					new Monster(185, 2, 831, 850, 3439, 6042, 1239, 140008, 420024, 2247624, 1850, 91, 0, 0),
					new Monster(190, 2, 855, 874, 3534, 6232, 1273, 147972, 443916, 2380624, 1900, 91, 0, 0),
					new Monster(195, 2, 878, 897, 3629, 6422, 1306, 155727, 467181, 2517424, 1950, 91, 0, 0),
					new Monster(200, 2, 902, 921, 3724, 6612, 1339, 164120, 492360, 2658024, 2000, 91, 0, 0),
					new Monster(205, 3, 945, 3743, 935, 6954, 1377, 94125, 282375, 5730096, 5125, 90, 0, 0),
					new Monster(210, 1, 3838, 1349, 1325, 7144, 959, 78720, 236160, 7536920, 10500, 96, 0, 0),
					new Monster(215, 1, 3933, 1382, 1358, 7334, 978, 82740, 248220, 7920720, 10750, 92, 0, 0),
					new Monster(220, 1, 4028, 1415, 1391, 7524, 997, 86645, 259935, 8314020, 11000, 97, 0, 0),
					new Monster(225, 3, 1040, 4123, 1030, 7714, 1510, 113988, 341964, 6973456, 5625, 147, 0, 0),
					new Monster(235, 2, 1068, 1087, 4389, 7942, 1572, 227841, 683523, 3748624, 2350, 90, 0, 0),
					new Monster(245, 1, 4503, 1581, 1558, 12711, 1092, 108240, 324720, 15634530, 12250, 90, 0, 0),
					new Monster(255, 1, 4693, 1648, 1624, 17708, 1130, 117500, 352500, 22666240, 12750, 96, 0, 0),
					new Monster(270, 1, 4978, 1748, 1724, 47120, 1187, 131970, 395910, 63847600, 13500, 215, 0, 0)];
			case 23:
			return [new Monster(185, 2, 831, 850, 3439, 6042, 1239, 140008, 420024, 2247624, 1850, 79, 0, 0),
					new Monster(190, 2, 855, 874, 3534, 6232, 1273, 147972, 443916, 2380624, 1900, 79, 0, 0),
					new Monster(195, 2, 878, 897, 3629, 6422, 1306, 155727, 467181, 2517424, 1950, 79, 0, 0),
					new Monster(200, 2, 902, 921, 3724, 6612, 1339, 164120, 492360, 2658024, 2000, 79, 0, 0),
					new Monster(205, 3, 945, 3743, 935, 6954, 1377, 94125, 282375, 5730096, 5125, 79, 0, 0),
					new Monster(210, 1, 3838, 1349, 1325, 7144, 959, 78720, 236160, 7536920, 10500, 79, 0, 0),
					new Monster(215, 1, 3933, 1382, 1358, 7334, 978, 82740, 248220, 7920720, 10750, 79, 0, 0),
					new Monster(220, 1, 4028, 1415, 1391, 7524, 997, 86645, 259935, 8314020, 11000, 79, 0, 0),
					new Monster(225, 3, 1040, 4123, 1030, 7714, 1510, 113988, 341964, 6973456, 5625, 79, 0, 0),
					new Monster(230, 3, 1064, 4218, 1054, 7904, 1543, 119004, 357012, 7303296, 5750, 79, 0, 0),
					new Monster(235, 2, 1068, 1087, 4389, 7942, 1572, 227841, 683523, 3748624, 2350, 79, 0, 0),
					new Monster(245, 1, 4503, 1581, 1558, 8474, 1092, 108240, 324720, 10423020, 12250, 79, 0, 0),
					new Monster(255, 1, 4693, 1648, 1624, 13281, 1130, 117500, 352500, 16999680, 12750, 79, 0, 0),
					new Monster(265, 1, 4883, 1714, 1691, 18468, 1168, 127140, 381420, 24562440, 13250, 79, 0, 0),
					new Monster(280, 3, 1301, 5168, 1292, 49020, 1876, 177848, 533544, 55098480, 7000, 216, 0, 0)];
			case 24:
			return [new Monster(195, 2, 878, 897, 3629, 6422, 1306, 155727, 467181, 2517424, 1950, 88, 0, 0),
					new Monster(200, 2, 902, 921, 3724, 6612, 1339, 164120, 492360, 2658024, 2000, 132, 0, 0),
					new Monster(205, 3, 945, 3743, 935, 6954, 1377, 94125, 282375, 5730096, 5125, 88, 0, 0),
					new Monster(210, 1, 3838, 1349, 1325, 7144, 959, 78720, 236160, 7536920, 10500, 88, 0, 0),
					new Monster(215, 1, 3933, 1382, 1358, 7334, 978, 82740, 248220, 7920720, 10750, 88, 0, 0),
					new Monster(220, 1, 4028, 1415, 1391, 7524, 997, 86645, 259935, 8314020, 11000, 132, 0, 0),
					new Monster(225, 3, 1040, 4123, 1030, 7714, 1510, 113988, 341964, 6973456, 5625, 88, 0, 0),
					new Monster(230, 3, 1064, 4218, 1054, 7904, 1543, 119004, 357012, 7303296, 5750, 88, 0, 0),
					new Monster(235, 2, 1068, 1087, 4389, 7942, 1572, 227841, 683523, 3748624, 2350, 88, 0, 0),
					new Monster(240, 1, 4408, 1548, 1524, 8284, 1073, 103635, 310905, 9982220, 12000, 132, 0, 0),
					new Monster(245, 1, 4503, 1581, 1558, 8474, 1092, 108240, 324720, 10423020, 12250, 132, 0, 0),
					new Monster(255, 1, 4693, 1648, 1624, 8854, 1130, 117500, 352500, 11333120, 12750, 103, 0, 0),
					new Monster(265, 1, 4883, 1714, 1691, 13851, 1168, 127140, 381420, 18421830, 13250, 133, 0, 0),
					new Monster(275, 2, 1258, 1277, 5149, 18924, 1838, 313635, 940905, 10446048, 2750, 130, 0, 0),
					new Monster(290, 3, 1349, 5358, 1339, 50920, 1942, 191352, 574056, 59270880, 7250, 217, 0, 0)];
			case 25:
			return [new Monster(205, 3, 945, 3743, 935, 6954, 1377, 94125, 282375, 5730096, 5125, 56, 0, 0),
					new Monster(210, 1, 3838, 1349, 1325, 7144, 959, 78720, 236160, 7536920, 10500, 3, 0, 0),
					new Monster(215, 1, 3933, 1382, 1358, 7334, 978, 82740, 248220, 7920720, 10750, 2, 0, 0),
					new Monster(220, 1, 4028, 1415, 1391, 7524, 997, 86645, 259935, 8314020, 11000, 1, 0, 0),
					new Monster(225, 3, 1040, 4123, 1030, 7714, 1510, 113988, 341964, 6973456, 5625, 122, 0, 0),
					new Monster(230, 3, 1064, 4218, 1054, 7904, 1543, 119004, 357012, 7303296, 5750, 56, 0, 0),
					new Monster(235, 2, 1068, 1087, 4389, 7942, 1572, 227841, 683523, 3748624, 2350, 3, 0, 0),
					new Monster(240, 1, 4408, 1548, 1524, 8284, 1073, 103635, 310905, 9982220, 12000, 2, 0, 0),
					new Monster(245, 1, 4503, 1581, 1558, 8474, 1092, 108240, 324720, 10423020, 12250, 1, 0, 0),
					new Monster(250, 1, 4598, 1615, 1591, 8664, 1111, 112700, 338100, 10873320, 12500, 122, 0, 0),
					new Monster(255, 1, 4693, 1648, 1624, 8854, 1130, 117500, 352500, 11333120, 12750, 56, 0, 0),
					new Monster(265, 1, 4883, 1714, 1691, 9234, 1168, 127140, 381420, 12281220, 13250, 3, 0, 0),
					new Monster(275, 2, 1258, 1277, 5149, 14193, 1838, 313635, 940905, 7834536, 2750, 2, 0, 0),
					new Monster(285, 1, 5263, 1847, 1824, 19988, 1244, 147560, 442680, 28582840, 14250, 1, 0, 0),
					new Monster(300, 1, 5548, 1947, 1923, 52820, 1301, 163725, 491175, 79494100, 15000, 218, 0, 0)];
			case 26:
			return [new Monster(215, 1, 3933, 1382, 1358, 7334, 978, 82740, 248220, 7920720, 10750, 4, 0, 0),
					new Monster(220, 1, 4028, 1415, 1391, 7524, 997, 86645, 259935, 8314020, 11000, 21, 0, 0),
					new Monster(225, 3, 1040, 4123, 1030, 7714, 1510, 113988, 341964, 6973456, 5625, 23, 0, 0),
					new Monster(230, 3, 1064, 4218, 1054, 7904, 1543, 119004, 357012, 7303296, 5750, 23, 0, 0),
					new Monster(235, 2, 1068, 1087, 4389, 7942, 1572, 227841, 683523, 3748624, 2350, 37, 0, 0),
					new Monster(240, 1, 4408, 1548, 1524, 8284, 1073, 103635, 310905, 9982220, 12000, 48, 0, 0),
					new Monster(245, 1, 4503, 1581, 1558, 8474, 1092, 108240, 324720, 10423020, 12250, 37, 0, 0),
					new Monster(250, 1, 4598, 1615, 1591, 8664, 1111, 112700, 338100, 10873320, 12500, 4, 0, 0),
					new Monster(255, 1, 4693, 1648, 1624, 8854, 1130, 117500, 352500, 11333120, 12750, 21, 0, 0),
					new Monster(260, 3, 1206, 4788, 1197, 9044, 1743, 152801, 458403, 9441936, 6500, 23, 0, 0),
					new Monster(265, 1, 4883, 1714, 1691, 9234, 1168, 127140, 381420, 12281220, 13250, 21, 0, 0),
					new Monster(275, 2, 1258, 1277, 5149, 9462, 1838, 313635, 940905, 5223024, 2750, 37, 0, 0),
					new Monster(285, 1, 5263, 1847, 1824, 14991, 1244, 147560, 442680, 21437130, 14250, 48, 0, 0),
					new Monster(295, 2, 1353, 1372, 5529, 20444, 1971, 361662, 1084986, 12102848, 2950, 37, 0, 0),
					new Monster(310, 2, 1425, 1444, 5814, 53960, 2071, 400416, 1201248, 33563120, 3100, 219, 0, 0)];
			case 27:
			return [new Monster(225, 3, 1040, 4123, 1030, 7714, 1510, 113988, 341964, 6973456, 5625, 93, 0, 0),
					new Monster(230, 3, 1064, 4218, 1054, 7904, 1543, 119004, 357012, 7303296, 5750, 115, 0, 0),
					new Monster(235, 2, 1068, 1087, 4389, 7942, 1572, 227841, 683523, 3748624, 2350, 93, 0, 0),
					new Monster(240, 1, 4408, 1548, 1524, 8284, 1073, 103635, 310905, 9982220, 12000, 115, 0, 0),
					new Monster(245, 1, 4503, 1581, 1558, 8474, 1092, 108240, 324720, 10423020, 12250, 93, 0, 0),
					new Monster(250, 1, 4598, 1615, 1591, 8664, 1111, 112700, 338100, 10873320, 12500, 115, 0, 0),
					new Monster(255, 1, 4693, 1648, 1624, 8854, 1130, 117500, 352500, 11333120, 12750, 93, 0, 0),
					new Monster(260, 3, 1206, 4788, 1197, 9044, 1743, 152801, 458403, 9441936, 6500, 115, 0, 0),
					new Monster(265, 1, 4883, 1714, 1691, 9234, 1168, 127140, 381420, 12281220, 13250, 93, 0, 0),
					new Monster(270, 1, 4978, 1748, 1724, 9424, 1187, 131970, 395910, 12769520, 13500, 115, 0, 0),
					new Monster(275, 2, 1258, 1277, 5149, 9462, 1838, 313635, 940905, 5223024, 2750, 93, 0, 0),
					new Monster(285, 1, 5263, 1847, 1824, 9994, 1244, 147560, 442680, 14291420, 14250, 141, 0, 0),
					new Monster(295, 2, 1353, 1372, 5529, 15333, 1971, 361662, 1084986, 9077136, 2950, 140, 0, 0),
					new Monster(305, 2, 1401, 1420, 5719, 21204, 2037, 387244, 1161732, 12976848, 3050, 94, 0, 0),
					new Monster(320, 3, 1491, 5928, 1482, 56620, 2142, 233642, 700926, 72700080, 8000, 220, 0, 0)];
			case 28:
			return [new Monster(235, 2, 1068, 1087, 4389, 7942, 1572, 227841, 683523, 3748624, 2350, 25, 0, 0),
					new Monster(240, 1, 4408, 1548, 1524, 8284, 1073, 103635, 310905, 9982220, 12000, 25, 0, 0),
					new Monster(245, 1, 4503, 1581, 1558, 8474, 1092, 108240, 324720, 10423020, 12250, 33, 0, 0),
					new Monster(250, 1, 4598, 1615, 1591, 8664, 1111, 112700, 338100, 10873320, 12500, 28, 0, 0),
					new Monster(255, 1, 4693, 1648, 1624, 8854, 1130, 117500, 352500, 11333120, 12750, 24, 0, 0),
					new Monster(260, 3, 1206, 4788, 1197, 9044, 1743, 152801, 458403, 9441936, 6500, 26, 0, 0),
					new Monster(265, 1, 4883, 1714, 1691, 9234, 1168, 127140, 381420, 12281220, 13250, 32, 0, 0),
					new Monster(270, 1, 4978, 1748, 1724, 9424, 1187, 131970, 395910, 12769520, 13500, 25, 0, 0),
					new Monster(275, 2, 1258, 1277, 5149, 9462, 1838, 313635, 940905, 5223024, 2750, 25, 0, 0),
					new Monster(280, 3, 1301, 5168, 1292, 9804, 1876, 177848, 533544, 11019696, 7000, 33, 0, 0),
					new Monster(285, 1, 5263, 1847, 1824, 9994, 1244, 147560, 442680, 14291420, 14250, 28, 0, 0),
					new Monster(295, 2, 1353, 1372, 5529, 10222, 1971, 361662, 1084986, 6051424, 2950, 24, 0, 0),
					new Monster(305, 2, 1401, 1420, 5719, 15903, 2037, 387244, 1161732, 9732636, 3050, 26, 0, 0),
					new Monster(315, 1, 5833, 2047, 2023, 22268, 1358, 181040, 543120, 35183440, 15750, 32, 0, 0),
					new Monster(330, 1, 6118, 2147, 2123, 58520, 1415, 198900, 596700, 96850600, 16500, 221, 0, 0)];
			case 29:
			return [new Monster(245, 1, 4503, 1581, 1558, 8474, 1092, 108240, 324720, 10423020, 12250, 48, 0, 0),
					new Monster(250, 1, 4598, 1615, 1591, 8664, 1111, 112700, 338100, 10873320, 12500, 54, 0, 0),
					new Monster(255, 1, 4693, 1648, 1624, 8854, 1130, 117500, 352500, 11333120, 12750, 51, 0, 0),
					new Monster(260, 3, 1206, 4788, 1197, 9044, 1743, 152801, 458403, 9441936, 6500, 50, 0, 0),
					new Monster(265, 1, 4883, 1714, 1691, 9234, 1168, 127140, 381420, 12281220, 13250, 92, 0, 0),
					new Monster(270, 1, 4978, 1748, 1724, 9424, 1187, 131970, 395910, 12769520, 13500, 48, 0, 0),
					new Monster(275, 2, 1258, 1277, 5149, 9462, 1838, 313635, 940905, 5223024, 2750, 54, 0, 0),
					new Monster(280, 3, 1301, 5168, 1292, 9804, 1876, 177848, 533544, 11019696, 7000, 51, 0, 0),
					new Monster(285, 1, 5263, 1847, 1824, 9994, 1244, 147560, 442680, 14291420, 14250, 50, 0, 0),
					new Monster(290, 3, 1349, 5358, 1339, 10184, 1942, 191352, 574056, 11854176, 7250, 92, 0, 0),
					new Monster(295, 2, 1353, 1372, 5529, 10222, 1971, 361662, 1084986, 6051424, 2950, 48, 0, 0),
					new Monster(305, 2, 1401, 1420, 5719, 10602, 2037, 387244, 1161732, 6488424, 3050, 54, 0, 0),
					new Monster(315, 1, 5833, 2047, 2023, 16701, 1358, 181040, 543120, 26387580, 15750, 51, 0, 0),
					new Monster(325, 2, 1496, 1515, 6099, 22724, 2170, 440420, 1321260, 14816048, 3250, 50, 0, 0),
					new Monster(340, 1, 6308, 2213, 2189, 60420, 1453, 211385, 634155, 103016100, 17000, 222, 0, 0)];
			case 30:
			return [new Monster(260, 3, 1206, 4788, 1197, 9044, 1743, 152801, 458403, 9441936, 6500, 129, 0, 0),
					new Monster(265, 1, 4883, 1714, 1691, 9234, 1168, 127140, 381420, 12281220, 13250, 137, 0, 0),
					new Monster(270, 1, 4978, 1748, 1724, 9424, 1187, 131970, 395910, 12769520, 13500, 13, 0, 0),
					new Monster(275, 2, 1258, 1277, 5149, 9462, 1838, 313635, 940905, 5223024, 2750, 67, 0, 0),
					new Monster(280, 3, 1301, 5168, 1292, 9804, 1876, 177848, 533544, 11019696, 7000, 129, 0, 0),
					new Monster(285, 1, 5263, 1847, 1824, 9994, 1244, 147560, 442680, 14291420, 14250, 137, 0, 0),
					new Monster(290, 3, 1349, 5358, 1339, 10184, 1942, 191352, 574056, 11854176, 7250, 13, 0, 0),
					new Monster(295, 2, 1353, 1372, 5529, 10222, 1971, 361662, 1084986, 6051424, 2950, 67, 0, 0),
					new Monster(300, 1, 5548, 1947, 1923, 10564, 1301, 163725, 491175, 15898820, 15000, 129, 0, 0),
					new Monster(305, 2, 1401, 1420, 5719, 10602, 2037, 387244, 1161732, 6488424, 3050, 156, 0, 0),
					new Monster(315, 1, 5833, 2047, 2023, 11134, 1358, 181040, 543120, 17591720, 15750, 7, 0, 0),
					new Monster(325, 2, 1496, 1515, 6099, 17043, 2170, 440420, 1321260, 11112036, 3250, 129, 0, 0),
					new Monster(335, 3, 1562, 6213, 1553, 23788, 2242, 256886, 770658, 31971072, 8375, 137, 0, 0),
					new Monster(350, 1, 6498, 2280, 2256, 62320, 1491, 224250, 672750, 109371600, 17500, 223, 0, 0)];
			case 31:
			return [new Monster(265, 1, 4883, 1714, 1691, 9234, 1168, 127140, 381420, 12281220, 13250, 132, 0, 0),
					new Monster(270, 1, 4978, 1748, 1724, 9424, 1187, 131970, 395910, 12769520, 13500, 144, 0, 0),
					new Monster(275, 2, 1258, 1277, 5149, 9462, 1838, 313635, 940905, 5223024, 2750, 68, 0, 0),
					new Monster(280, 3, 1301, 5168, 1292, 9804, 1876, 177848, 533544, 11019696, 7000, 144, 0, 0),
					new Monster(285, 1, 5263, 1847, 1824, 9994, 1244, 147560, 442680, 14291420, 14250, 59, 0, 0),
					new Monster(290, 3, 1349, 5358, 1339, 10184, 1942, 191352, 574056, 11854176, 7250, 61, 0, 0),
					new Monster(295, 2, 1353, 1372, 5529, 10222, 1971, 361662, 1084986, 6051424, 2950, 68, 0, 0),
					new Monster(300, 1, 5548, 1947, 1923, 10564, 1301, 163725, 491175, 15898820, 15000, 144, 0, 0),
					new Monster(305, 2, 1401, 1420, 5719, 10602, 2037, 387244, 1161732, 6488424, 3050, 68, 0, 0),
					new Monster(310, 2, 1425, 1444, 5814, 10792, 2071, 400416, 1201248, 6712624, 3100, 144, 0, 0),
					new Monster(315, 1, 5833, 2047, 2023, 11134, 1358, 181040, 543120, 17591720, 15750, 59, 0, 0),
					new Monster(325, 2, 1496, 1515, 6099, 11362, 2170, 440420, 1321260, 7408024, 3250, 61, 0, 0),
					new Monster(335, 3, 1562, 6213, 1553, 17841, 2242, 256886, 770658, 23978304, 8375, 59, 0, 0),
					new Monster(345, 1, 6403, 2246, 2223, 24548, 1472, 217940, 653820, 42468040, 17250, 61, 0, 0),
					new Monster(350, 1, 6498, 2280, 2256, 62320, 1491, 224250, 672750, 109371600, 17500, 224, 0, 0)];
			case 32:
			return [new Monster(275, 2, 1258, 1277, 5149, 9462, 1838, 313635, 940905, 5223024, 2750, 110, 0, 0),
					new Monster(280, 3, 1301, 5168, 1292, 9804, 1876, 177848, 533544, 11019696, 7000, 79, 0, 0),
					new Monster(285, 1, 5263, 1847, 1824, 9994, 1244, 147560, 442680, 14291420, 14250, 108, 0, 0),
					new Monster(290, 3, 1349, 5358, 1339, 10184, 1942, 191352, 574056, 11854176, 7250, 110, 0, 0),
					new Monster(295, 2, 1353, 1372, 5529, 10222, 1971, 361662, 1084986, 6051424, 2950, 79, 0, 0),
					new Monster(300, 1, 5548, 1947, 1923, 10564, 1301, 163725, 491175, 15898820, 15000, 108, 0, 0),
					new Monster(305, 2, 1401, 1420, 5719, 10602, 2037, 387244, 1161732, 6488424, 3050, 110, 0, 0),
					new Monster(310, 2, 1425, 1444, 5814, 10792, 2071, 400416, 1201248, 6712624, 3100, 79, 0, 0),
					new Monster(315, 1, 5833, 2047, 2023, 11134, 1358, 181040, 543120, 17591720, 15750, 108, 0, 0),
					new Monster(320, 3, 1491, 5928, 1482, 11324, 2142, 233642, 700926, 14540016, 8000, 110, 0, 0),
					new Monster(325, 2, 1496, 1515, 6099, 11362, 2170, 440420, 1321260, 7408024, 3250, 79, 0, 0),
					new Monster(335, 3, 1562, 6213, 1553, 11894, 2242, 256886, 770658, 15985536, 8375, 108, 0, 0),
					new Monster(345, 1, 6403, 2246, 2223, 18411, 1472, 217940, 653820, 31851030, 17250, 62, 0, 0),
					new Monster(350, 1, 6498, 2280, 2256, 24928, 1491, 224250, 672750, 43748640, 17500, 29, 0, 0),
					new Monster(350, 1, 6498, 2280, 2256, 62320, 1491, 224250, 672750, 109371600, 17500, 225, 0, 0)];
			case 33:
			return [new Monster(285, 1, 5263, 1847, 1824, 9994, 1244, 147560, 442680, 14291420, 14250, 60, 0, 0),
					new Monster(290, 3, 1349, 5358, 1339, 10184, 1942, 191352, 574056, 11854176, 7250, 110, 0, 0),
					new Monster(295, 2, 1353, 1372, 5529, 10222, 1971, 361662, 1084986, 6051424, 2950, 106, 0, 0),
					new Monster(300, 1, 5548, 1947, 1923, 10564, 1301, 163725, 491175, 15898820, 15000, 105, 0, 0),
					new Monster(305, 2, 1401, 1420, 5719, 10602, 2037, 387244, 1161732, 6488424, 3050, 60, 0, 0),
					new Monster(310, 2, 1425, 1444, 5814, 10792, 2071, 400416, 1201248, 6712624, 3100, 62, 0, 0),
					new Monster(315, 1, 5833, 2047, 2023, 11134, 1358, 181040, 543120, 17591720, 15750, 121, 0, 0),
					new Monster(320, 3, 1491, 5928, 1482, 11324, 2142, 233642, 700926, 14540016, 8000, 62, 0, 0),
					new Monster(325, 2, 1496, 1515, 6099, 11362, 2170, 440420, 1321260, 7408024, 3250, 105, 0, 0),
					new Monster(330, 1, 6118, 2147, 2123, 11704, 1415, 198900, 596700, 19370120, 16500, 60, 0, 0),
					new Monster(335, 3, 1562, 6213, 1553, 11894, 2242, 256886, 770658, 15985536, 8375, 62, 0, 0),
					new Monster(345, 1, 6403, 2246, 2223, 12274, 1472, 217940, 653820, 21234020, 17250, 105, 0, 0),
					new Monster(350, 1, 6498, 2280, 2256, 18696, 1491, 224250, 672750, 32811480, 17500, 9, 0, 0),
					new Monster(350, 1, 6498, 2280, 2256, 24928, 1491, 224250, 672750, 43748640, 17500, 107, 0, 0),
					new Monster(350, 1, 6498, 2280, 2256, 62320, 1491, 224250, 672750, 109371600, 17500, 226, 0, 0)];
			case 34:
			return [new Monster(295, 2, 1353, 1372, 5529, 10222, 1971, 361662, 1084986, 6051424, 2950, 157, 0, 0),
					new Monster(300, 1, 5548, 1947, 1923, 10564, 1301, 163725, 491175, 15898820, 15000, 161, 0, 0),
					new Monster(305, 2, 1401, 1420, 5719, 10602, 2037, 387244, 1161732, 6488424, 3050, 157, 0, 0),
					new Monster(310, 2, 1425, 1444, 5814, 10792, 2071, 400416, 1201248, 6712624, 3100, 161, 0, 0),
					new Monster(315, 1, 5833, 2047, 2023, 11134, 1358, 181040, 543120, 17591720, 15750, 157, 0, 0),
					new Monster(320, 3, 1491, 5928, 1482, 11324, 2142, 233642, 700926, 14540016, 8000, 161, 0, 0),
					new Monster(325, 2, 1496, 1515, 6099, 11362, 2170, 440420, 1321260, 7408024, 3250, 157, 0, 0),
					new Monster(330, 1, 6118, 2147, 2123, 11704, 1415, 198900, 596700, 19370120, 16500, 161, 0, 0),
					new Monster(335, 3, 1562, 6213, 1553, 11894, 2242, 256886, 770658, 15985536, 8375, 157, 0, 0),
					new Monster(340, 1, 6308, 2213, 2189, 12084, 1453, 211385, 634155, 20603220, 17000, 161, 0, 0),
					new Monster(345, 1, 6403, 2246, 2223, 12274, 1472, 217940, 653820, 21234020, 17250, 157, 0, 0),
					new Monster(350, 1, 6498, 2280, 2256, 12464, 1491, 224250, 672750, 21874320, 17500, 161, 0, 0),
					new Monster(350, 1, 6498, 2280, 2256, 18696, 1491, 224250, 672750, 32811480, 17500, 81, 0, 0),
					new Monster(350, 1, 6498, 2280, 2256, 24928, 1491, 224250, 672750, 43748640, 17500, 70, 0, 0),
					new Monster(350, 1, 6498, 2280, 2256, 62320, 1491, 224250, 672750, 109371600, 17500, 227, 0, 0)];
			case 35:
			return [new Monster(305, 2, 1401, 1420, 5719, 10602, 2037, 387244, 1161732, 6488424, 3050, 150, 0, 0),
					new Monster(310, 2, 1425, 1444, 5814, 10792, 2071, 400416, 1201248, 6712624, 3100, 69, 0, 0),
					new Monster(315, 1, 5833, 2047, 2023, 11134, 1358, 181040, 543120, 17591720, 15750, 40, 0, 0),
					new Monster(320, 3, 1491, 5928, 1482, 11324, 2142, 233642, 700926, 14540016, 8000, 152, 0, 0),
					new Monster(325, 2, 1496, 1515, 6099, 11362, 2170, 440420, 1321260, 7408024, 3250, 43, 0, 0),
					new Monster(330, 1, 6118, 2147, 2123, 11704, 1415, 198900, 596700, 19370120, 16500, 142, 0, 0),
					new Monster(335, 3, 1562, 6213, 1553, 11894, 2242, 256886, 770658, 15985536, 8375, 41, 0, 0),
					new Monster(340, 1, 6308, 2213, 2189, 12084, 1453, 211385, 634155, 20603220, 17000, 153, 0, 0),
					new Monster(345, 1, 6403, 2246, 2223, 12274, 1472, 217940, 653820, 21234020, 17250, 43, 0, 0),
					new Monster(350, 1, 6498, 2280, 2256, 12464, 1491, 224250, 672750, 21874320, 17500, 142, 0, 0),
					new Monster(350, 1, 6498, 2280, 2256, 12464, 1491, 224250, 672750, 21874320, 17500, 41, 0, 0),
					new Monster(350, 1, 6498, 2280, 2256, 12464, 1491, 224250, 672750, 21874320, 17500, 141, 0, 0),
					new Monster(350, 1, 6498, 2280, 2256, 18696, 1491, 224250, 672750, 32811480, 17500, 41, 0, 0),
					new Monster(350, 1, 6498, 2280, 2256, 24928, 1491, 224250, 672750, 43748640, 17500, 141, 0, 0),
					new Monster(350, 1, 6498, 2280, 2256, 62320, 1491, 224250, 672750, 109371600, 17500, 228, 0, 0)];
			case 36:
			return [new Monster(315, 1, 5833, 2047, 2023, 11134, 1358, 181040, 543120, 17591720, 15750, 12, 0, 0),
					new Monster(320, 3, 1491, 5928, 1482, 11324, 2142, 233642, 700926, 14540016, 8000, 3, 0, 0),
					new Monster(325, 2, 1496, 1515, 6099, 11362, 2170, 440420, 1321260, 7408024, 3250, 12, 0, 0),
					new Monster(330, 1, 6118, 2147, 2123, 11704, 1415, 198900, 596700, 19370120, 16500, 3, 0, 0),
					new Monster(335, 3, 1562, 6213, 1553, 11894, 2242, 256886, 770658, 15985536, 8375, 104, 0, 0),
					new Monster(340, 1, 6308, 2213, 2189, 12084, 1453, 211385, 634155, 20603220, 17000, 12, 0, 0),
					new Monster(345, 1, 6403, 2246, 2223, 12274, 1472, 217940, 653820, 21234020, 17250, 3, 0, 0),
					new Monster(350, 1, 6498, 2280, 2256, 12464, 1491, 224250, 672750, 21874320, 17500, 104, 0, 0),
					new Monster(350, 1, 6498, 2280, 2256, 12464, 1491, 224250, 672750, 21874320, 17500, 12, 0, 0),
					new Monster(350, 1, 6498, 2280, 2256, 12464, 1491, 224250, 672750, 21874320, 17500, 3, 0, 0),
					new Monster(350, 1, 6498, 2280, 2256, 12464, 1491, 224250, 672750, 21874320, 17500, 12, 0, 0),
					new Monster(350, 1, 6498, 2280, 2256, 12464, 1491, 224250, 672750, 21874320, 17500, 3, 0, 0),
					new Monster(350, 1, 6498, 2280, 2256, 18696, 1491, 224250, 672750, 32811480, 17500, 104, 0, 0),
					new Monster(350, 1, 6498, 2280, 2256, 24928, 1491, 224250, 672750, 43748640, 17500, 12, 0, 0),
					new Monster(350, 1, 6498, 2280, 2256, 62320, 1491, 224250, 672750, 109371600, 17500, 229, 0, 0)];
			case 37:
			return [new Monster(325, 2, 1496, 1515, 6099, 11362, 2170, 440420, 1321260, 7408024, 3250, 149, 0, 0),
					new Monster(330, 1, 6118, 2147, 2123, 11704, 1415, 198900, 596700, 19370120, 16500, 149, 0, 0),
					new Monster(335, 3, 1562, 6213, 1553, 11894, 2242, 256886, 770658, 15985536, 8375, 149, 0, 0),
					new Monster(340, 1, 6308, 2213, 2189, 12084, 1453, 211385, 634155, 20603220, 17000, 149, 0, 0),
					new Monster(345, 1, 6403, 2246, 2223, 12274, 1472, 217940, 653820, 21234020, 17250, 149, 0, 0),
					new Monster(350, 1, 6498, 2280, 2256, 12464, 1491, 224250, 672750, 21874320, 17500, 149, 0, 0),
					new Monster(350, 1, 6498, 2280, 2256, 12464, 1491, 224250, 672750, 21874320, 17500, 149, 0, 0),
					new Monster(350, 1, 6498, 2280, 2256, 12464, 1491, 224250, 672750, 21874320, 17500, 149, 0, 0),
					new Monster(350, 1, 6498, 2280, 2256, 12464, 1491, 224250, 672750, 21874320, 17500, 149, 0, 0),
					new Monster(350, 1, 6498, 2280, 2256, 12464, 1491, 224250, 672750, 21874320, 17500, 149, 0, 0),
					new Monster(350, 1, 6498, 2280, 2256, 12464, 1491, 224250, 672750, 21874320, 17500, 149, 0, 0),
					new Monster(350, 1, 6498, 2280, 2256, 12464, 1491, 224250, 672750, 21874320, 17500, 149, 0, 0),
					new Monster(350, 1, 6498, 2280, 2256, 18696, 1491, 224250, 672750, 32811480, 17500, 149, 0, 0),
					new Monster(350, 1, 6498, 2280, 2256, 24928, 1491, 224250, 672750, 43748640, 17500, 149, 0, 0),
					new Monster(350, 1, 6498, 2280, 2256, 62320, 1491, 224250, 672750, 109371600, 17500, 230, 0, 0)];
			case 38:
			return [new Monster(335, 3, 1562, 6213, 1553, 11894, 2242, 256886, 770658, 15985536, 8375, 29, 0, 0),
					new Monster(340, 1, 6308, 2213, 2189, 12084, 1453, 211385, 634155, 20603220, 17000, 14, 0, 0),
					new Monster(345, 1, 6403, 2246, 2223, 12274, 1472, 217940, 653820, 21234020, 17250, 2, 0, 0),
					new Monster(350, 1, 6498, 2280, 2256, 12464, 1491, 224250, 672750, 21874320, 17500, 1, 0, 0),
					new Monster(350, 1, 6498, 2280, 2256, 12464, 1491, 224250, 672750, 21874320, 17500, 29, 0, 0),
					new Monster(350, 1, 6498, 2280, 2256, 12464, 1491, 224250, 672750, 21874320, 17500, 14, 0, 0),
					new Monster(350, 1, 6498, 2280, 2256, 12464, 1491, 224250, 672750, 21874320, 17500, 2, 0, 0),
					new Monster(350, 1, 6498, 2280, 2256, 12464, 1491, 224250, 672750, 21874320, 17500, 1, 0, 0),
					new Monster(350, 1, 6498, 2280, 2256, 12464, 1491, 224250, 672750, 21874320, 17500, 29, 0, 0),
					new Monster(350, 1, 6498, 2280, 2256, 12464, 1491, 224250, 672750, 21874320, 17500, 14, 0, 0),
					new Monster(350, 1, 6498, 2280, 2256, 12464, 1491, 224250, 672750, 21874320, 17500, 2, 0, 0),
					new Monster(350, 1, 6498, 2280, 2256, 12464, 1491, 224250, 672750, 21874320, 17500, 1, 0, 0),
					new Monster(350, 1, 6498, 2280, 2256, 18696, 1491, 224250, 672750, 32811480, 17500, 29, 0, 0),
					new Monster(350, 1, 6498, 2280, 2256, 24928, 1491, 224250, 672750, 43748640, 17500, 14, 0, 0),
					new Monster(350, 1, 6498, 2280, 2256, 62320, 1491, 224250, 672750, 109371600, 17500, 231, 0, 0)];
			case 39:
			return [new Monster(345, 1, 6403, 2246, 2223, 12274, 1472, 217940, 653820, 21234020, 17250, 18, 0, 0),
					new Monster(350, 1, 6498, 2280, 2256, 12464, 1491, 224250, 672750, 21874320, 17500, 106, 0, 0),
					new Monster(350, 1, 6498, 2280, 2256, 12464, 1491, 224250, 672750, 21874320, 17500, 18, 0, 0),
					new Monster(350, 1, 6498, 2280, 2256, 12464, 1491, 224250, 672750, 21874320, 17500, 12, 0, 0),
					new Monster(350, 1, 6498, 2280, 2256, 12464, 1491, 224250, 672750, 21874320, 17500, 34, 0, 0),
					new Monster(350, 1, 6498, 2280, 2256, 12464, 1491, 224250, 672750, 21874320, 17500, 106, 0, 0),
					new Monster(350, 1, 6498, 2280, 2256, 12464, 1491, 224250, 672750, 21874320, 17500, 18, 0, 0),
					new Monster(350, 1, 6498, 2280, 2256, 12464, 1491, 224250, 672750, 21874320, 17500, 106, 0, 0),
					new Monster(350, 1, 6498, 2280, 2256, 12464, 1491, 224250, 672750, 21874320, 17500, 18, 0, 0),
					new Monster(350, 1, 6498, 2280, 2256, 12464, 1491, 224250, 672750, 21874320, 17500, 12, 0, 0),
					new Monster(350, 1, 6498, 2280, 2256, 12464, 1491, 224250, 672750, 21874320, 17500, 12, 0, 0),
					new Monster(350, 1, 6498, 2280, 2256, 12464, 1491, 224250, 672750, 21874320, 17500, 105, 0, 0),
					new Monster(350, 1, 6498, 2280, 2256, 18696, 1491, 224250, 672750, 32811480, 17500, 9, 0, 0),
					new Monster(350, 1, 6498, 2280, 2256, 24928, 1491, 224250, 672750, 43748640, 17500, 18, 0, 0),
					new Monster(350, 1, 6498, 2280, 2256, 62320, 1491, 224250, 672750, 109371600, 17500, 232, 0, 0)];
			case 40:
			return [new Monster(350, 1, 6498, 2280, 2256, 12464, 1491, 224250, 672750, 21874320, 17500, 132, 0, 0),
					new Monster(350, 1, 6498, 2280, 2256, 12464, 1491, 224250, 672750, 21874320, 17500, 16, 0, 0),
					new Monster(350, 1, 6498, 2280, 2256, 12464, 1491, 224250, 672750, 21874320, 17500, 132, 0, 0),
					new Monster(350, 1, 6498, 2280, 2256, 12464, 1491, 224250, 672750, 21874320, 17500, 16, 0, 0),
					new Monster(350, 1, 6498, 2280, 2256, 12464, 1491, 224250, 672750, 21874320, 17500, 132, 0, 0),
					new Monster(350, 1, 6498, 2280, 2256, 12464, 1491, 224250, 672750, 21874320, 17500, 16, 0, 0),
					new Monster(350, 1, 6498, 2280, 2256, 12464, 1491, 224250, 672750, 21874320, 17500, 132, 0, 0),
					new Monster(350, 1, 6498, 2280, 2256, 12464, 1491, 224250, 672750, 21874320, 17500, 16, 0, 0),
					new Monster(350, 1, 6498, 2280, 2256, 12464, 1491, 224250, 672750, 21874320, 17500, 132, 0, 0),
					new Monster(350, 1, 6498, 2280, 2256, 12464, 1491, 224250, 672750, 21874320, 17500, 16, 0, 0),
					new Monster(350, 1, 6498, 2280, 2256, 12464, 1491, 224250, 672750, 21874320, 17500, 132, 0, 0),
					new Monster(350, 1, 6498, 2280, 2256, 12464, 1491, 224250, 672750, 21874320, 17500, 16, 0, 0),
					new Monster(350, 1, 6498, 2280, 2256, 18696, 1491, 224250, 672750, 32811480, 17500, 132, 0, 0),
					new Monster(350, 1, 6498, 2280, 2256, 24928, 1491, 224250, 672750, 43748640, 17500, 16, 0, 0),
					new Monster(350, 1, 6498, 2280, 2256, 62320, 1491, 224250, 672750, 109371600, 17500, 233, 0, 0)];
			case 41:
			return [new Monster(350, 1, 6498, 2280, 2256, 12464, 1491, 224250, 672750, 21874320, 17500, 91, 0, 0),
					new Monster(350, 1, 6498, 2280, 2256, 12464, 1491, 224250, 672750, 21874320, 17500, 31, 0, 0),
					new Monster(350, 1, 6498, 2280, 2256, 12464, 1491, 224250, 672750, 21874320, 17500, 91, 0, 0),
					new Monster(350, 1, 6498, 2280, 2256, 12464, 1491, 224250, 672750, 21874320, 17500, 51, 0, 0),
					new Monster(350, 1, 6498, 2280, 2256, 12464, 1491, 224250, 672750, 21874320, 17500, 31, 0, 0),
					new Monster(350, 1, 6498, 2280, 2256, 12464, 1491, 224250, 672750, 21874320, 17500, 91, 0, 0),
					new Monster(350, 1, 6498, 2280, 2256, 12464, 1491, 224250, 672750, 21874320, 17500, 31, 0, 0),
					new Monster(350, 1, 6498, 2280, 2256, 12464, 1491, 224250, 672750, 21874320, 17500, 91, 0, 0),
					new Monster(350, 1, 6498, 2280, 2256, 12464, 1491, 224250, 672750, 21874320, 17500, 51, 0, 0),
					new Monster(350, 1, 6498, 2280, 2256, 12464, 1491, 224250, 672750, 21874320, 17500, 31, 0, 0),
					new Monster(350, 1, 6498, 2280, 2256, 12464, 1491, 224250, 672750, 21874320, 17500, 91, 0, 0),
					new Monster(350, 1, 6498, 2280, 2256, 12464, 1491, 224250, 672750, 21874320, 17500, 31, 0, 0),
					new Monster(350, 1, 6498, 2280, 2256, 18696, 1491, 224250, 672750, 32811480, 17500, 91, 0, 0),
					new Monster(350, 1, 6498, 2280, 2256, 24928, 1491, 224250, 672750, 43748640, 17500, 51, 0, 0),
					new Monster(350, 1, 6498, 2280, 2256, 62320, 1491, 224250, 672750, 109371600, 17500, 234, 0, 0)];
			case 42:
			return [new Monster(350, 1, 6498, 2280, 2256, 12464, 1491, 224250, 672750, 21874320, 17500, 25, 0, 0),
					new Monster(350, 1, 6498, 2280, 2256, 12464, 1491, 224250, 672750, 21874320, 17500, 4, 0, 0),
					new Monster(350, 1, 6498, 2280, 2256, 12464, 1491, 224250, 672750, 21874320, 17500, 69, 0, 0),
					new Monster(350, 1, 6498, 2280, 2256, 12464, 1491, 224250, 672750, 21874320, 17500, 5, 0, 0),
					new Monster(350, 1, 6498, 2280, 2256, 12464, 1491, 224250, 672750, 21874320, 17500, 67, 0, 0),
					new Monster(350, 1, 6498, 2280, 2256, 12464, 1491, 224250, 672750, 21874320, 17500, 4, 0, 0),
					new Monster(350, 1, 6498, 2280, 2256, 12464, 1491, 224250, 672750, 21874320, 17500, 24, 0, 0),
					new Monster(350, 1, 6498, 2280, 2256, 12464, 1491, 224250, 672750, 21874320, 17500, 68, 0, 0),
					new Monster(350, 1, 6498, 2280, 2256, 12464, 1491, 224250, 672750, 21874320, 17500, 72, 0, 0),
					new Monster(350, 1, 6498, 2280, 2256, 12464, 1491, 224250, 672750, 21874320, 17500, 72, 0, 0),
					new Monster(350, 1, 6498, 2280, 2256, 12464, 1491, 224250, 672750, 21874320, 17500, 6, 0, 0),
					new Monster(350, 1, 6498, 2280, 2256, 12464, 1491, 224250, 672750, 21874320, 17500, 71, 0, 0),
					new Monster(350, 1, 6498, 2280, 2256, 18696, 1491, 224250, 672750, 32811480, 17500, 25, 0, 0),
					new Monster(350, 1, 6498, 2280, 2256, 24928, 1491, 224250, 672750, 43748640, 17500, 72, 0, 0),
					new Monster(350, 1, 6498, 2280, 2256, 62320, 1491, 224250, 672750, 109371600, 17500, 235, 0, 0)];
			case 43:
			return [new Monster(350, 1, 6498, 2280, 2256, 12464, 1491, 224250, 672750, 21874320, 17500, 49, 0, 0),
					new Monster(350, 1, 6498, 2280, 2256, 12464, 1491, 224250, 672750, 21874320, 17500, 49, 0, 0),
					new Monster(350, 1, 6498, 2280, 2256, 12464, 1491, 224250, 672750, 21874320, 17500, 49, 0, 0),
					new Monster(350, 1, 6498, 2280, 2256, 12464, 1491, 224250, 672750, 21874320, 17500, 49, 0, 0),
					new Monster(350, 1, 6498, 2280, 2256, 12464, 1491, 224250, 672750, 21874320, 17500, 49, 0, 0),
					new Monster(350, 1, 6498, 2280, 2256, 12464, 1491, 224250, 672750, 21874320, 17500, 49, 0, 0),
					new Monster(350, 1, 6498, 2280, 2256, 12464, 1491, 224250, 672750, 21874320, 17500, 49, 0, 0),
					new Monster(350, 1, 6498, 2280, 2256, 12464, 1491, 224250, 672750, 21874320, 17500, 49, 0, 0),
					new Monster(350, 1, 6498, 2280, 2256, 12464, 1491, 224250, 672750, 21874320, 17500, 49, 0, 0),
					new Monster(350, 1, 6498, 2280, 2256, 12464, 1491, 224250, 672750, 21874320, 17500, 49, 0, 0),
					new Monster(350, 1, 6498, 2280, 2256, 12464, 1491, 224250, 672750, 21874320, 17500, 49, 0, 0),
					new Monster(350, 1, 6498, 2280, 2256, 12464, 1491, 224250, 672750, 21874320, 17500, 49, 0, 0),
					new Monster(350, 1, 6498, 2280, 2256, 18696, 1491, 224250, 672750, 32811480, 17500, 49, 0, 0),
					new Monster(350, 1, 6498, 2280, 2256, 24928, 1491, 224250, 672750, 43748640, 17500, 49, 0, 0),
					new Monster(350, 1, 6498, 2280, 2256, 62320, 1491, 224250, 672750, 109371600, 17500, 236, 0, 0)];
			case 44:
			return [new Monster(360, 1, 9025, 3167, 3134, 16446, 2072, 692289, 1395927, 29685030, 0, 119, 0, 0),
					new Monster(360, 1, 9025, 3167, 3134, 16446, 2072, 692289, 1395927, 29685030, 0, 119, 0, 0),
					new Monster(360, 1, 9025, 3167, 3134, 16446, 2072, 692289, 1395927, 29685030, 0, 119, 0, 0),
					new Monster(360, 1, 9025, 3167, 3134, 16446, 2072, 692289, 1395927, 29685030, 0, 119, 0, 0),
					new Monster(360, 1, 9025, 3167, 3134, 16446, 2072, 692289, 1395927, 29685030, 0, 119, 0, 0),
					new Monster(360, 1, 9025, 3167, 3134, 16446, 2072, 692289, 1395927, 29685030, 0, 119, 0, 0),
					new Monster(360, 1, 9025, 3167, 3134, 16446, 2072, 692289, 1395927, 29685030, 0, 119, 0, 0),
					new Monster(360, 1, 9025, 3167, 3134, 16446, 2072, 692289, 1395927, 29685030, 0, 119, 0, 0),
					new Monster(360, 1, 9025, 3167, 3134, 16446, 2072, 692289, 1395927, 29685030, 0, 119, 0, 0),
					new Monster(360, 1, 9025, 3167, 3134, 16446, 2072, 692289, 1395927, 29685030, 0, 119, 0, 0),
					new Monster(360, 1, 9025, 3167, 3134, 16446, 2072, 692289, 1395927, 29685030, 0, 119, 0, 0),
					new Monster(360, 1, 9025, 3167, 3134, 24670, 2072, 692289, 1395927, 44529352, 0, 119, 0, 0),
					new Monster(360, 1, 9025, 3167, 3134, 24670, 2072, 692289, 1395927, 44529352, 0, 119, 0, 0),
					new Monster(360, 1, 9025, 3167, 3134, 32893, 2072, 692289, 1395927, 59371864, 0, 119, 0, 0),
					new Monster(360, 1, 9025, 3167, 3134, 82232, 2072, 692289, 1395927, 146750800, 0, 237, 0, 0)];
			case 45:
			return [new Monster(370, 1, 0, 0, 0, 0, 0, 598598, 1105104, 35879408, 0, 12, 0, 0),
					new Monster(370, 1, 0, 0, 0, 0, 0, 598598, 1105104, 35879408, 0, 3, 0, 0),
					new Monster(370, 1, 0, 0, 0, 0, 0, 598598, 1105104, 35879408, 0, 2, 0, 0),
					new Monster(370, 1, 0, 0, 0, 0, 0, 598598, 1105104, 35879408, 0, 1, 0, 0),
					new Monster(370, 1, 0, 0, 0, 0, 0, 598598, 1105104, 35879408, 0, 10, 0, 0),
					new Monster(370, 1, 0, 0, 0, 0, 0, 598598, 1105104, 35879408, 0, 2, 0, 0),
					new Monster(370, 1, 0, 0, 0, 0, 0, 598598, 1105104, 35879408, 0, 1, 0, 0),
					new Monster(370, 1, 0, 0, 0, 0, 0, 598598, 1105104, 35879408, 0, 10, 0, 0),
					new Monster(370, 1, 0, 0, 0, 0, 0, 598598, 1105104, 35879408, 0, 2, 0, 0),
					new Monster(370, 1, 0, 0, 0, 0, 0, 598598, 1105104, 35879408, 0, 1, 0, 0),
					new Monster(370, 1, 0, 0, 0, 0, 0, 598598, 1105104, 35879408, 0, 10, 0, 0),
					new Monster(370, 1, 0, 0, 0, 0, 0, 598598, 1105104, 53819116, 0, 2, 0, 0),
					new Monster(370, 1, 0, 0, 0, 0, 0, 598598, 1105104, 53819116, 0, 12, 0, 0),
					new Monster(370, 1, 0, 0, 0, 0, 0, 598598, 1105104, 71758816, 0, 3, 0, 0),
					new Monster(370, 2, 0, 0, 0, 0, 0, 1790789, 2283281, 178586064, 0, 238, 0, 0)];
			case 46:
			return [new Monster(380, 1, 11909, 4179, 4135, 21701, 2734, 960882, 1243346, 41340404, 0, 31, 0, 0),
					new Monster(380, 1, 11909, 4179, 4135, 21701, 2734, 960882, 1243346, 41340404, 0, 115, 0, 0),
					new Monster(380, 1, 11909, 4179, 4135, 21701, 2734, 960882, 1243346, 41340404, 0, 113, 0, 0),
					new Monster(380, 1, 11909, 4179, 4135, 21701, 2734, 960882, 1243346, 41340404, 0, 31, 0, 0),
					new Monster(380, 1, 11909, 4179, 4135, 21701, 2734, 960882, 1243346, 41340404, 0, 115, 0, 0),
					new Monster(380, 1, 11909, 4179, 4135, 21701, 2734, 960882, 1243346, 41340404, 0, 113, 0, 0),
					new Monster(380, 1, 11909, 4179, 4135, 21701, 2734, 960882, 1243346, 41340404, 0, 113, 0, 0),
					new Monster(380, 1, 11909, 4179, 4135, 21701, 2734, 960882, 1243346, 41340404, 0, 101, 0, 0),
					new Monster(380, 1, 11909, 4179, 4135, 21701, 2734, 960882, 1243346, 41340404, 0, 129, 0, 0),
					new Monster(380, 1, 11909, 4179, 4135, 21701, 2734, 960882, 1243346, 41340404, 0, 115, 0, 0),
					new Monster(380, 1, 11909, 4179, 4135, 21701, 2734, 960882, 1243346, 41340404, 0, 113, 0, 0),
					new Monster(380, 1, 11909, 4179, 4135, 32552, 2734, 960882, 1243346, 62011560, 0, 31, 0, 0),
					new Monster(380, 1, 11909, 4179, 4135, 32552, 2734, 960882, 1243346, 62011560, 0, 33, 0, 0),
					new Monster(380, 1, 11909, 4179, 4135, 43402, 2734, 960882, 1243346, 82680808, 0, 129, 0, 0),
					new Monster(380, 1, 11909, 4179, 4135, 108505, 2734, 960882, 1243346, 206702032, 0, 239, 0, 0)];
			case 47:
			return [new Monster(390, 1, 0, 0, 0, 0, 0, 789386, 1472848, 46386284, 0, 56, 0, 0),
					new Monster(390, 1, 0, 0, 0, 0, 0, 789386, 1472848, 46386284, 0, 65, 0, 0),
					new Monster(390, 1, 0, 0, 0, 0, 0, 789386, 1472848, 46386284, 0, 155, 0, 0),
					new Monster(390, 1, 0, 0, 0, 0, 0, 789386, 1472848, 46386284, 0, 66, 0, 0),
					new Monster(390, 1, 0, 0, 0, 0, 0, 789386, 1472848, 46386284, 0, 53, 0, 0),
					new Monster(390, 1, 0, 0, 0, 0, 0, 789386, 1472848, 46386284, 0, 66, 0, 0),
					new Monster(390, 1, 0, 0, 0, 0, 0, 789386, 1472848, 46386284, 0, 53, 0, 0),
					new Monster(390, 1, 0, 0, 0, 0, 0, 789386, 1472848, 46386284, 0, 65, 0, 0),
					new Monster(390, 1, 0, 0, 0, 0, 0, 789386, 1472848, 46386284, 0, 63, 0, 0),
					new Monster(390, 1, 0, 0, 0, 0, 0, 789386, 1472848, 46386284, 0, 155, 0, 0),
					new Monster(390, 1, 0, 0, 0, 0, 0, 789386, 1472848, 46386284, 0, 66, 0, 0),
					new Monster(390, 1, 0, 0, 0, 0, 0, 789386, 1472848, 69580408, 0, 53, 0, 0),
					new Monster(390, 1, 0, 0, 0, 0, 0, 789386, 1472848, 69580408, 0, 65, 0, 0),
					new Monster(390, 1, 0, 0, 0, 0, 0, 789386, 1472848, 92772568, 0, 64, 0, 0),
					new Monster(390, 1, 0, 0, 0, 0, 0, 789386, 1472848, 231933376, 0, 240, 0, 0)];
			case 48:
			return [new Monster(395, 1, 0, 0, 0, 0, 0, 865046, 1427452, 50533560, 0, 99, 0, 0),
					new Monster(395, 1, 0, 0, 0, 0, 0, 865046, 1427452, 50533560, 0, 99, 0, 0),
					new Monster(395, 1, 0, 0, 0, 0, 0, 865046, 1427452, 50533560, 0, 99, 0, 0),
					new Monster(395, 1, 0, 0, 0, 0, 0, 865046, 1427452, 50533560, 0, 156, 0, 0),
					new Monster(395, 1, 0, 0, 0, 0, 0, 865046, 1427452, 50533560, 0, 154, 0, 0),
					new Monster(395, 1, 0, 0, 0, 0, 0, 865046, 1427452, 50533560, 0, 100, 0, 0),
					new Monster(395, 1, 0, 0, 0, 0, 0, 865046, 1427452, 50533560, 0, 115, 0, 0),
					new Monster(395, 1, 0, 0, 0, 0, 0, 865046, 1427452, 50533560, 0, 113, 0, 0),
					new Monster(395, 1, 0, 0, 0, 0, 0, 865046, 1427452, 50533560, 0, 154, 0, 0),
					new Monster(395, 1, 0, 0, 0, 0, 0, 865046, 1427452, 50533560, 0, 157, 0, 0),
					new Monster(395, 1, 0, 0, 0, 0, 0, 865046, 1427452, 50533560, 0, 154, 0, 0),
					new Monster(395, 1, 0, 0, 0, 0, 0, 865046, 1427452, 75800336, 0, 116, 0, 0),
					new Monster(395, 1, 0, 0, 0, 0, 0, 865046, 1427452, 75800336, 0, 98, 0, 0),
					new Monster(395, 1, 0, 0, 0, 0, 0, 865046, 1427452, 101067120, 0, 114, 0, 0),
					new Monster(395, 1, 0, 0, 0, 0, 0, 865046, 1427452, 252669776, 0, 241, 0, 0)];
			case 49:
			return [new Monster(400, 1, 14897, 5227, 5173, 27145, 3419, 1046630, 1273610, 54425724, 0, 165, 0, 0),
					new Monster(400, 1, 14897, 5227, 5173, 27145, 3419, 1046630, 1273610, 54425724, 0, 143, 0, 0),
					new Monster(400, 1, 14897, 5227, 5173, 27145, 3419, 1046630, 1273610, 54425724, 0, 165, 0, 0),
					new Monster(400, 1, 14897, 5227, 5173, 27145, 3419, 1046630, 1273610, 54425724, 0, 143, 0, 0),
					new Monster(400, 1, 14897, 5227, 5173, 27145, 3419, 1046630, 1273610, 54425724, 0, 165, 0, 0),
					new Monster(400, 1, 14897, 5227, 5173, 27145, 3419, 1046630, 1273610, 54425724, 0, 143, 0, 0),
					new Monster(400, 1, 14897, 5227, 5173, 27145, 3419, 1046630, 1273610, 54425724, 0, 165, 0, 0),
					new Monster(400, 1, 14897, 5227, 5173, 27145, 3419, 1046630, 1273610, 54425724, 0, 143, 0, 0),
					new Monster(400, 1, 14897, 5227, 5173, 27145, 3419, 1046630, 1273610, 54425724, 0, 165, 0, 0),
					new Monster(400, 1, 14897, 5227, 5173, 27145, 3419, 1046630, 1273610, 54425724, 0, 143, 0, 0),
					new Monster(400, 1, 14897, 5227, 5173, 27145, 3419, 1046630, 1273610, 54425724, 0, 165, 0, 0),
					new Monster(400, 1, 14897, 5227, 5173, 40718, 3419, 1046630, 1273610, 81639592, 0, 143, 0, 0),
					new Monster(400, 1, 14897, 5227, 5173, 40718, 3419, 1046630, 1273610, 81639592, 0, 165, 0, 0),
					new Monster(400, 1, 14897, 5227, 5173, 54291, 3419, 1046630, 1273610, 108853456, 0, 143, 0, 0),
					new Monster(400, 1, 14897, 5227, 5173, 135727, 3419, 1046630, 1273610, 272132640, 0, 242, 0, 0)];
			}
	}
}

//tower helpers
class Copycat extends Entity{

	//set from account class
	public $equip;
	public $data;

	//items are set in account class c
	function __construct($data, $items){
		$this->data = $data;
		$this->equip = $items;

		// var_dump($items);

		$this->class = $data['class'];
		$this->ID = -390 - $this->class;
		$this->lvl = $data['lvl'];

		$this->baseStats = [
			"str" => $data['str'],
			"dex" => $data['dex'],
			"int" => $data['intel'],
			"wit" => $data['wit'],
			"luck" => $data['luck']];

			
		if($this->class == 1){
			//TODO: get shield block
			$this->block = 0;
		}else if($this->class == 3){
			$this->block = 50;
		}else{
			$this->block = 0;
		}
		$mainStat = self::getMainStatNameForClass($this->class);



		if($weapon = $this->getWeapon()){
			$dmgStat = $this->getTotalStats()[$mainStat];
			$this->dmg_min = floor($weapon->raw['dmg_min'] * (1 + $dmgStat/10));
			$this->dmg_max = floor($weapon->raw['dmg_max'] * (1 + $dmgStat/10));
		}else{
			//default dmg without weapon 1-2
			$dmgStat = $this->getTotalStats()[$mainStat];
			$this->dmg_min = floor(1 + $dmgStat/10);
			$this->dmg_max = floor(2 * (1 + $dmgStat/10));
		}

		parent::NewEntity();
	}

	public function getSave(){
		$ret = [];
		for($i = 0; $i <= 147;$i++)
			$ret[] = 0;

		$ret[0] = $this->data['lvl'];
		$ret[1] = $this->data['class'];
		$ret[2] = 0;
		$ret[3] = 0;


		//base stats
		$ret[4] = $this->baseStats['str'];
		$ret[5] = $this->baseStats['dex'];
		$ret[6] = $this->baseStats['int'];
		$ret[7] = $this->baseStats['wit'];
		$ret[8] = $this->baseStats['luck'];

		//equip stats
		$eqStats = $this->getEquipStats();
		$ret[9] = $eqStats['str'];
		$ret[10] = $eqStats['dex'];
		$ret[11] = $eqStats['int'];
		$ret[12] = $eqStats['wit'];
		$ret[13] = $eqStats['luck'];

		//potion stats? prolly not, dunno what this is
		// $ret[14] = 0;
		// $ret[15] = 0;
		// $ret[16] = 0;
		// $ret[17] = 0;
		// $ret[18] = 0;

		//armor
		$ret[19] = 0; // Base

		//weapon dmgs
		if(($weapon = $this->getWeapon()) !== false){
			$ret[20] = $weapon->raw['dmg_min'];
			$ret[21] = $weapon->raw['dmg_max'];
		}else{
			$ret[20] = 1;
			$ret[21] = 2;
		}


		//items start 22
		foreach($this->equip as $item){
			$slot = $item->slot * 12;
			// $slot = 1*12;
			$itemSave = $item->getSave();
			if ($item->type > 2 && $item->type < 8) {
				$ret[19] += $itemSave[2];
			}
			for($i = 0; $i < 12; $i++)
				$ret[22 + $slot + $i] = $itemSave[$i];
		}

		//cena lvla
		$ret[142] = Copycat::getLvlCost($this->data['lvl']);

		//chuj wi
		// $ret[143] = 0;
		// $ret[144] = 0;
		// $ret[145] = 0;
		// $ret[146] = 0;
		// $ret[147] = 0;

		return join("/", $ret);
	}

	public function getFightHeader(){
		$ret = [];
		for($i = 0; $i < 47; $i++)
			$ret[] = 0;
		$ret[47] = "";

		$ret[0] = $this->ID;
		$ret[1] = $this->ID;

		$ret[2] = $this->lvl;
		$ret[3] = $this->maxHp;
		$ret[4] = $this->hp;

		$stats = $this->getTotalStats();
		$ret[5] = $stats['str'];
		$ret[6] = $stats['dex'];
		$ret[7] = $stats['int'];
		$ret[8] = $stats['wit'];
		$ret[9] = $stats['luck'];

		$ret[10] = $this->ID;
		// $ret[11] = 0;
		// $ret[12] = 0;
		// $ret[13] = 0;
		// $ret[14] = 0;
		// $ret[15] = 0;
		// $ret[16] = 0;
		// $ret[17] = 0;
		// $ret[18] = 0;
		// $ret[19] = 0;
		// $ret[20] = 0;
		// $ret[21] = 0;
		//tu bylo 1 chuj wie czemu, to jest raczej tylko dla potworow
		//class z tego co wynika
		$ret[22] = $this->class;
		//bron
		if($weapon = $this->getWeapon()){
			$ret[23] = 1;
			$ret[24] = $weapon->raw['item_id'];
			$ret[25] = $weapon->raw['dmg_min'];
			$ret[26] = $weapon->raw['dmg_max'];
			$ret[27] = $weapon->raw['a1'];
			$ret[28] = $weapon->raw['a2'];
			$ret[29] = $weapon->raw['a3'];
			$ret[30] = $weapon->raw['a4'];
			$ret[31] = $weapon->raw['a5'];
			$ret[32] = $weapon->raw['a6'];
			$ret[33] = $weapon->raw['value_silver'];
			$ret[34] = $weapon->raw['value_mush'];
		}

		// $ret[27] = 0;
		// $ret[28] = 0;
		// $ret[29] = 0;
		// $ret[30] = 0;
		// $ret[31] = 0;
		// $ret[32] = 0;
		// $ret[33] = 0;
		// $ret[34] = 0;
		// $ret[35] = 0;
		// $ret[36] = 0;
		// $ret[37] = 0;
		// $ret[38] = 0;
		// $ret[39] = 0;
		// $ret[40] = 0;
		// $ret[41] = 0;
		// $ret[42] = 0;
		// $ret[43] = 0;
		// $ret[44] = 0;
		// $ret[45] = 0;
		// $ret[46] = 0;
		

		return join("/", $ret);
	}

	public function lvlUp(){
		//warrior lvls starting from 150
		//1046, 358, 531, 1065, 547
		//1053, 360, 535, 1072, 551
		//1060, 363, 539, 1080, 555

		// var_dump($this->data);

		$this->syncToPlayerLevel($this->data['lvl'] + 1);
	}

	public function syncToPlayerLevel($targetLvl) {
		$currentLvl = $this->data['lvl'];
		
		// If levels match, do nothing
		if ($targetLvl == $currentLvl) return false;

		// If downgrading (target < current), just set the level to match, preserve stats
		// This handles the "Copycat higher than Player" anomaly safely.
		if ($targetLvl < $currentLvl) {
			$this->data['lvl'] = $targetLvl;
			$this->lvl = $targetLvl;
			$GLOBALS['db']->exec("UPDATE copycats SET lvl = $targetLvl WHERE ID = " . $this->data['ID']);
			return true;
		}

		$levelsToGain = $targetLvl - $currentLvl;
		
		// Update Level
		$this->data['lvl'] = $targetLvl;
		$this->lvl = $targetLvl;

		// Base stat increase per level: +10 to all
		$baseIncrease = 10 * $levelsToGain;
		
		$this->baseStats['str'] += $baseIncrease;
		$this->baseStats['dex'] += $baseIncrease;
		$this->baseStats['int'] += $baseIncrease;
		$this->baseStats['wit'] += ($baseIncrease * 2); // +20 wit per level based on lvlUp logic
		$this->baseStats['luck'] += ($baseIncrease * 3); // +30 luck per level based on lvlUp logic

		// Main stat bonus: +40 specific stat per level
		$mainStatBonus = 40 * $levelsToGain;
		
		switch(self::getMainStatNameForClass($this->class)){
			case 'str':
				$this->baseStats['str'] += $mainStatBonus;
				$this->baseStats['wit'] += (20 * $levelsToGain);
				break;
			case 'dex':
				$this->baseStats['dex'] += $mainStatBonus;
				$this->baseStats['wit'] += (20 * $levelsToGain);
				break;
			default:
				$this->baseStats['int'] += $mainStatBonus;
				$this->baseStats['wit'] += (20 * $levelsToGain);
				break;
		}

		// Update Database in ONE query
		$sql = "UPDATE copycats SET 
				lvl = :lvl, 
				str = :str, 
				dex = :dex, 
				intel = :int, 
				wit = :wit, 
				luck = :luck 
				WHERE ID = :id";
		
		$stmt = $GLOBALS['db']->prepare($sql);
		$stmt->execute([
			':lvl' => $this->data['lvl'],
			':str' => $this->baseStats['str'],
			':dex' => $this->baseStats['dex'],
			':int' => $this->baseStats['int'],
			':wit' => $this->baseStats['wit'],
			':luck' => $this->baseStats['luck'],
			':id' => $this->data['ID']
		]);

		return true;
	}

	public function getWeapon(){
		foreach($this->equip as $item)
			if($item->type == 1)
				return $item;
		return false;
	}

	//copycat can't use shield
	public function getShield(){
		return false;
	}

	public function getEquipStats(){
		$stats = [
		"str" => "0",
		"dex" => "0",
		"int" => "0",
		"wit" => "0",
		"luck" => "0"];
		foreach($this->equip as $item){
			$itemStats = $item->stats;

			$stats['str'] += $itemStats['str'];
			$stats['dex'] += $itemStats['dex'];
			$stats['int'] += $itemStats['int'];
			$stats['wit'] += $itemStats['wit'];
			$stats['luck'] += $itemStats['luck'];
		}

		return $stats;
	}

	public function getTotalStats(){
		$stats = $this->baseStats;
		$equipStats = $this->getEquipStats();

		$stats['str'] += $equipStats['str'];
		$stats['dex'] += $equipStats['dex'];
		$stats['int'] += $equipStats['int'];
		$stats['wit'] += $equipStats['wit'];
		$stats['luck'] += $equipStats['luck'];

		return $stats;
	}

	public static function getLvlCost($lvl){
		return $lvl * 10000;
	}
	
	//Dmg-min, Dmg-max calculate script
	/*
	$lvl = 15;
	$class = 3;
	$statToUse = 12015; // Main Stat
	
	if($class == 1)
	{
		$weaponMultiplier = 4.25;

	}
	else if($class == 2)
	{	
		$weaponMultiplier = 5.5;
	}				
	else
	{
		$weaponMultiplier = 3;
	}
			
	$dmg = 1 + floor($weaponMultiplier * $lvl);
	$minmax = 2 + floor($lvl * 55 / 100);
	$dmg_min = ($dmg - $minmax) * floor(1 + $statToUse / 10);
	$dmg_max = ($dmg + $minmax) * floor(1 + $statToUse / 10);
	*/
}
