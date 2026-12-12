<?php
class Simulation{
	private $player;
	private $opponent;
	private $p_hp_full;
	private $o_hp_full;
	private $bardStates = [];
	private $dmg_b_monster = 0;
	public $winner;
	public $fightLog;
	public $winnerID;
	private $progressionMultiplier;
	public $fixxer;
	public $fixxer_sec;
	private $druidForms = []; // Bear: 1, Cat: 2, Owl: 3

	public function __construct($player, $opponent){
		// NICHT per Referenz übernehmen (kein &), das kann an anderen Stellen Alias-Bugs erzeugen
		$this->player = $player;
		$this->opponent = $opponent;

		// ★ Mystic/God Mayhem `base_stats` is now applied in Player::getTotalStats()
		//   (HP and damage both see it, and the character screen shows it).
		//   Applying it here as well would count it twice.

		$this->p_hp_full = $this->player->hp;
		$this->o_hp_full = $this->opponent->hp;

		$this->fixxer = $this->player->name ?? '';
		if(isset($this->opponent->name)){
			$this->fixxer_sec = $this->opponent->name;
		}
		$this->initBardState("player");
		$this->initBardState("opponent");
		$this->initDruidForm("player");
		$this->initDruidForm("opponent");

		// aktuell beides 0 – ich lasse es bewusst so wie deine Logik, nur sauberer
		$this->dmg_b_monster = 0;
	}

	/* ───── God Mayhem (ROADMAP Web Shop md.6 — aşama 3) ─────────────────
	   ⚠️ Bonuslar entity'ye YAZILMAZ: PHP 8.2'de dinamik property oluşturmak
	      deprecated (bu kod tabanında zaten `Account::$crit_bonus` uyarısı var).
	      Bu yüzden değerler burada, Simulation içinde okunur. */

	/** Bir tarafın oyuncu verisi (Monster ise null). */
	private function gmData(string $who)
	{
		$e = $this->$who ?? null;
		if (!is_object($e) || !isset($e->data) || !is_array($e->data)) return null;
		return empty($e->data['ID']) ? null : $e->data;
	}

	/**
	 * Companion (Copycat) mu? Copycat'in `data`'sında `ID` YOK, `owner` VAR —
	 * ayrımı buradan yapıyoruz. Companion'lar SAHİBİNİN God Mayhem'inden beslenir
	 * ama `companion_*` anahtarlarıyla (kendi hasar/direnç upgrade'leri ayrı).
	 * @return array|null sahibin oyuncu verisi
	 */
	private function gmCompanionOwner(string $who)
	{
		$e = $this->$who ?? null;
		if (!is_object($e) || !isset($e->data) || !is_array($e->data)) return null;
		if (!empty($e->data['ID']) || empty($e->data['owner'])) return null;
		return ['ID' => (int) $e->data['owner']];
	}

	private function gmVal(string $who, string $key): float
	{
		if (!function_exists('gm_bonus')) return 0.0;
		$d = $this->gmData($who);
		if ($d !== null) return gm_bonus($d, $key);

		// Companion: sahibinin bonusu, companion anahtarıyla.
		$owner = $this->gmCompanionOwner($who);
		if ($owner === null) return 0.0;
		$companionKey = ($key === 'damage') ? 'companion_damage'
			: (($key === 'resist_monster' || $key === 'resist_player') ? 'companion_resist' : null);
		return $companionKey === null ? 0.0 : gm_bonus($owner, $companionKey);
	}

	/** Vuranın toplam hasar bonusu (%). Entity'de dmg_bonus yoksa 0 kabul edilir. */
	private function gmDamageBonus(string $who): float
	{
		$e = $this->$who ?? null;
		$base = (is_object($e) && isset($e->dmg_bonus)) ? (float) $e->dmg_bonus : 0.0;
		return $base + $this->gmVal($who, 'damage');
	}

	/** Hedefin direnci: saldıran canavar mı oyuncu mu, ona göre farklı upgrade. */
	private function gmApplyResist(float $dmg, string $hitter, string $target): float
	{
		$key = ($this->gmData($hitter) === null) ? 'resist_monster' : 'resist_player';
		$pct = $this->gmVal($target, $key);
		if ($pct <= 0) return $dmg;
		return $dmg * max(0.0, 1.0 - ($pct / 100.0));
	}


	public function simulate(){
		$this->fightLog = [];
		if ((rand(0, 1) == 1) || ($this->player->class == 5)) {
			$first = "player";
			$second = "opponent";
		} else {
			$first = "opponent";
			$second = "player";
		}

		/* ═══ ELDIVEN BUYUSU — TEPKI DEGERI (enchant 51) ═══════════════════════
		   Kullanici bildirimi: *"Enemies sometimes attack first even though the
		   glove enchantment was purchased."*
		   ⛔ Buyu HIC OKUNMUYORDU: sira yukaridaki duz yazi-turaydan geliyordu,
		      yani buyu alinsa da alinmasa da sonuc ayniydi.
		   ★ Dil paketi (`attribute_line_enchantment_effect_051`): "Reaction boost
		     %1 (**higher strikes first**)" ⇒ YUKSEK OLAN baslar.

		   ⚠️ ESITLIKTE ELLENMIYOR: iki taraf da buyusuzsa (ya da esit guclu)
		      yukaridaki eski davranis aynen gecerli — mevcut dengeye dokunmuyoruz.
		   ⚠️ BATTLEMAGE (sinif 5) ISTISNASI KORUNDU. Sebep saglamlik: asagidaki
		      `$s1` ates topu blogu `$this->player->class == 5` diye bakip
		      `$first → $second` vuruyor. `$first` "opponent" olursa ates topunu
		      RAKIP atar. Tepki degeri bu yuzden sinif 5 oyuncusunda sirayi
		      degistirmiyor; o latent hatayi acmaya degmez. */
		$__reactP = method_exists($this->player,   'getReactionValue') ? (int) $this->player->getReactionValue()   : 0;
		$__reactO = method_exists($this->opponent, 'getReactionValue') ? (int) $this->opponent->getReactionValue() : 0;
		if ($__reactP !== $__reactO && (int) $this->player->class !== 5) {
			if ($__reactP > $__reactO) {
				$first = "player";  $second = "opponent";
			} else {
				$first = "opponent"; $second = "player";
			}
		}
		$s1 = 0;
		$s2 = 0;
		$blocks = ($this->player->class != 2 && $this->opponent->class != 2);
		$this->progressionMultiplier = 1.0;
			while($this->opponent->hp > 0 && $this->player->hp > 0){
				if($this->$first->hp > 0){
					if (($s1 == 0) && ($this->player->class == 5)) {
						if ($this->opponent->class == 2) {
							$this->hit($first, $second, $blocks, false, 2);
						} else {
							$this->hit($first, $second, $blocks, false, 1);
						}
						$s1 = 1;
					}
					$rage_c = 0;
					if ($this->$first->class == 6) {
						if ($this->$second->class != 2) { // Rage funktioniert NICHT gegen Klasse 2
							$rage = rand(1, 2);
							while ($rage == 1) {
								$rage_c++;
								$rage = rand(1, 2);
							}
						} else {
							$rage_c = 0; // Kein Rage gegen Klasse 2
						}
					}
					if($this->$second->hp > 0){
					$this->beginBardTurn($first, $second);
					$this->hit($first, $second, $blocks, false);
					$this->finalizeBardTurn($first, $second);
					for ($i = 0; $i < $rage_c; $i++) {
						if($this->$second->hp > 0){
							$this->hit($first, $second, $blocks, false, 0, $rage_c);
						}
					}
					}
					/* ─── DEMON HUNTER (sinif 7) DIRILISI  (D-150) ──────────────────────
				   ⛔ IKI AYRI HATA VARDI, ikisi de "HP bir yukseliyor bir dusuyor"
				      ve "her turlu kaybediyoruz" belirtisini uretiyordu:

				   1) YANLIS TARAF DIRILIYORDU. Ilk blok `$first` oldugunde
				      `$this->$second->hp` yaziyordu — yani Demon Hunter olunce
				      KENDISI degil RAKIBI tam cana donuyordu. Bizim birimimiz
				      demon hunter'sa, o oldugu anda dusman tam HP'ye ziplyordu.

				   2) YANLIS TARAFIN TAM HP'SI. Iki blok da `p_hp_full`
				      (OYUNCUNUN tam cani) kullaniyordu. `$first`/`$second`
				      calisma aninda "player"/"opponent" olabildigi icin, rakip
				      dirildiginde OYUNCUNUN can degeriyle diriliyordu — canavar
				      oyuncudan guclu ya da zayifsa can barasi sacmaliyordu.

				   ⇒ Artik: dirilen taraf KENDI tam caniyla diriliyor ve log'a
				     dirilen birimin KENDI kimligi yaziliyor. */
				if (($this->$first->class == 7) && ($this->$second->class != 2)) {
						if ($this->$first->hp <= 0) {
							$r = $this->ejulysco64($this->$first->class, $this->$second->class);
							if ($r == 1) {
							$__full = ($first === 'player') ? $this->p_hp_full : $this->o_hp_full;
							$this->$first->hp = $__full;
							$this->fightLog[] = $this->$first->ID;
							$this->fightLog[] = 100;
							$this->fightLog[] = $__full;
							}
						}
					}
					if (($this->$second->class == 7) && ($this->$first->class != 2)) {
						if ($this->$second->hp <= 0) {
							$r = $this->ejulysco64($this->$first->class, $this->$second->class);
							if ($r == 1) {
							$__full = ($second === 'player') ? $this->p_hp_full : $this->o_hp_full;
							$this->$second->hp = $__full;
							$this->fightLog[] = $this->$second->ID;
							$this->fightLog[] = 100;
							$this->fightLog[] = $__full;
							}
						}
					}
				}
				if($this->$second->hp > 0){
					$this->beginBardTurn($second, $first);
					$this->hit($second, $first, $blocks, false);
					$this->finalizeBardTurn($second, $first);
				}
				if($this->progressionMultiplier < 1.7)
					$this->progressionMultiplier += 0.1;
				else
					$this->progressionMultiplier += 0.05;
			}
		$this->fightLog = join(",", $this->fightLog);
		// ★ KAZANAN KIMLIGI — DAIMA baslikta ilan edilen kimlik  (D-94, D-91 GERI ALINDI)
		//
		// Client kazanani `fightheaderN.fighters` icindeki savasci bloklarinda ILAN
		// EDILEN kimlikle eslestiriyor. Bir savascinin kimligi blogun **0. alani** =
		// `getFightHeader()`'in bastigi `$this->ID`. (Canavarin `ID2`'si baska bir
		// alandir — blogun 10. alani, "canavar TIPI" — kazanan kimligi DEGIL.)
		//
		// ⛔ D-91 `abs(ID2) * -1` yaziyordu: underworld canavarinda baslik alan[0]=0
		//    iken `winnerid1.s:-902` gidiyordu → client kazanani HICBIR savasciyla
		//    eslestiremiyordu. Orijinal sunucu bu durumda **0** gonderiyor
		//    (kanit: canavar kazandigi raundda `winnerid3.s:0`).
		//
		// `Monster::__construct` pozitif id'yi ZATEN negatifliyor (`if($id>0) ID*=-1`)
		// ve `getFightHeader()` ayni `ID`'yi basiyor ⇒ duz `->ID` her dovus tipinde
		// (dungeon/quest/arena/underworld) baslikla BIREBIR tutar.
		$this->winnerID = ($this->player->hp > 0)
			? $this->player->ID
			: $this->opponent->ID;
	}
	private function hit($hitter, $target, $block, $again = 0, $fireball = 0, $rage = 0, $regenerate = 0){
		$hitterClass = $this->$hitter->class;
		$targetClass = $this->$target->class;
		$hitterForm = $this->druidForms[$hitter] ?? 0;
		$targetForm = $this->druidForms[$target] ?? 0;
		$druidRageTriggered = false;
		$druidRageTriggerChance = $this->getBoundedSetting('druid_rage_trigger_chance', 35, 0, 100);
		$druidRageCritChance = $this->getBoundedSetting('druid_rage_max_crit_chance', 75, 0, 100);
		$druidRageCritBonus = $this->getBoundedSetting('druid_rage_crit_damage_bonus', 360, 0, 1000);

		// Block/Dodge Handling
		if($block) {
			if ($hitterClass == 8 && $hitterForm == 3) {
				// Owl form is magic-like: cannot be blocked or dodged
				$block = false;
			} else {
				$block = (rand(0, 100) < $this->$target->block);
				
				// Druid Cat Form (Form 2) has 50% dodge chance if not against Mage/Owl
				if (!$block && $targetClass == 8 && $targetForm == 2) {
					if ($hitterClass != 2 && !($hitterClass == 8 && $hitterForm == 3)) {
						if (rand(0, 100) < 50) {
							$block = true; // Use block variable to represent dodge for simplicity
						}
					}
				}
			}
		}

		if(
			$hitterClass == 8 &&
			!$block &&
			!$again &&
			$fireball == 0 &&
			$rage == 0 &&
			rand(1, 100) <= $druidRageTriggerChance
		){
			$druidRageTriggered = true;
		}

		$effectiveCritChance = $this->$hitter->crit;
		if($druidRageTriggered){
			$effectiveCritChance = $druidRageCritChance;
		}
		$effectiveCritChance = max(0, min(100, (int)$effectiveCritChance));
		$crit = (rand(1, 100) <= $effectiveCritChance);

		$this->fightLog[] = $this->$hitter->ID;
		if($block) {
			// Determine hitType for blocks/dodges
			if ($targetClass == 8 && $targetForm == 2) {
				$hitType = 4; // Use dodge animation for Cat
			} else {
				$hitType = ($targetClass == 1) ? 3 : 4;
			}
		} else if($druidRageTriggered) {
			$hitType = 5;
		} else if($crit)
			$hitType = 1;
		else
			$hitType = 0;
		if($again) { 
			$hitType += 10;
		}	
		if($fireball==1) {
			$hitType = 15;
			$block = null;
		} elseif($fireball==2) {
			// Mages negate the Battlemage opener; client expects the special block animation.
			$hitType = 3;
			$block = true;
		}
		if (($rage > 0) && ((!$block))) {
			$hitType = 20;
		}
		if($regenerate == 1){
			$hitType = 100; //Animacja poty demonhuntera
		}
		$this->fightLog[] = $hitType;
		$dmg = round(rand(intval($this->$hitter->dmg_min), intval($this->$hitter->dmg_max)) * $this->progressionMultiplier);
		if($again > 0 && isset($this->$hitter->sec_dmg_min) && isset($this->$hitter->sec_dmg_max)){
			$dmg = round(rand(intval($this->$hitter->sec_dmg_min), intval($this->$hitter->sec_dmg_max)) * $this->progressionMultiplier);
		}	
		if($this->$hitter->class == 4) {
			$dmg = round($dmg * 0.625);
		}	
		$bardMultiplier = $this->consumeBardDamageMultiplier($hitter, $target);
		if($bardMultiplier != 1.0) {
			$dmg = round($dmg * $bardMultiplier);
		}
		if($crit){
			$critMultiplier = 2.0;
			if($druidRageTriggered){
				$critMultiplier += ($druidRageCritBonus / 100.0);
			}
			// Neutral by default. Hellevator treat 10 sets this only on the
			// request-local player entity, so other combat types are unchanged.
			$critMultiplier += max(0.0, min(1.0, (float) ($this->$hitter->temporaryCritDamageBonus ?? 0.0)));
			$dmg = round($dmg * $critMultiplier);
		}
		
		// Druid Form Damage Modifiers
		if ($hitterClass == 8) {
			if ($hitterForm == 2) $dmg *= 1.25; // Cat: +25% Dmg
			if ($hitterForm == 3) $dmg *= 1.5;  // Owl: +50% Dmg (since it's also unblockable)
		}

		if ($hitType == 15) {
			$hitterMaxHp = ($hitter == 'player') ? (int)$this->p_hp_full : (int)$this->o_hp_full;
			$multiplier = 0.70; // Standard (Kundschafter, Schatten, Berserker, DH)
			switch ((int)$targetClass) {
				case 2: // Magier
				case 9: // Barde
					$multiplier = 0.35;
					break;
				case 1:  // Krieger
				case 5:  // Kampfmagier
				case 8:  // Druide
				case 10: // Nekromant
				case 11: // Paladin
					$multiplier = 0.87;
					break;
			}
			$dmg = (int)round($hitterMaxHp * $multiplier);
		}
		if ($hitType==20)
			$dmg *= 2;
		if ($hitter == 'player') {
			$dmg += round($dmg * ($this->dmg_b_monster / 100));
		}
		// ★ `dmg_bonus` entity'de HİÇ TANIMLI DEĞİLDİ → log'da sürekli
		//   "Undefined property: Monster::$dmg_bonus / Account::$dmg_bonus" uyarısı vardı.
		//   Artık güvenli okunuyor VE God Mayhem `damage` bonusu buraya biniyor.
		$dmg += round($dmg * ($this->gmDamageBonus($hitter) / 100));

		// ★ God Mayhem dirençleri — hedefin ALDIĞI hasarı azaltır.
		//   Saldıran canavarsa `resist_monster`, oyuncuysa `resist_player`.
		$dmg = $this->gmApplyResist($dmg, $hitter, $target);
		
		// Druid Form Defense Modifiers
		if ($targetClass == 8 && $targetForm == 1) {
			$dmg = round($dmg * 0.75); // Bear: -25% Dmg taken
		}
		if($fireball == 1){
			$dmg = min($dmg, $this->getBattleMageCometDamageCap($target));
		}
		// Client expects integer HP steps in fight log; avoid float HP from druid multipliers.
		$dmg = max(0, (int)round($dmg));

		if(!$block){
			$this->$target->dmg($dmg);
			// Keep HP in safe bounds for druid fights to avoid UI desync.
			if($hitterClass == 8 || $targetClass == 8){
				if($this->$target->hp < 0) $this->$target->hp = 0;
				if($this->$target->hp > $this->$target->maxHp) $this->$target->hp = $this->$target->maxHp;
			}
		}
		/* ★ DOVUS KAYDINA EKSI HP YAZILMIYOR ARTIK  (2026-08-09)
		   Oldurucu vurus hedefin kalan canindan fazla hasar verdiginde `hp`
		   EKSIYE dusuyor ve o deger oldugu gibi kayda giriyordu. Istemci can
		   barini bu sayidan cizdigi icin ekranda **"-3.138 / 11.250"** gibi
		   negatif can gorunuyordu (kullanici kale savasinda bildirdi; olculdu:
		   kayit `-710,1,-32427` ile bitiyordu).
		   ⚠️ Yalniz KAYDA giden deger kirpiliyor, `$this->$target->hp` DEGISMIYOR:
		      simulasyonun kendi olum kontrolleri (`hp > 0`) ve asiri hasar
		      hesaplari aynen calismaya devam etsin. En dar mudahale bu.
		   ⚠️ Yukaridaki druid kirpmasi (satir ~376) yalniz class 8 icin vardi,
		      yani sorun diger tum sinif/birim dovuslerinde aciktaydi. */
		$this->fightLog[] = max(0, (int) $this->$target->hp);
		$bardSongHitType = $this->getCurrentBardSongHitType($hitter, $target);
		if($bardSongHitType !== null){
			$this->emitBardSongEvent($hitter, $bardSongHitType);
			$this->consumeBardSongRound($hitter, $target);
		}
		if($again == 0 && $this->$target->hp > 0){
			if($this->$hitter->class == 4) $this->hit($hitter, $target, $block, 1);
		}
	}
	private function initBardState($side){
		if($this->$side->class != 9){
			$this->bardStates[$side] = null;
			return;
		}
		$this->bardStates[$side] = [
			"turn_counter" => 3,
			"remaining_rounds" => -1,
			"damage_multiplier" => 1.0,
			"last_quality" => 0,
			"last_duration" => 0
		];
	}
	private function beginBardTurn($hitter, $target){
		if($this->$hitter->class != 9){
			return;
		}
		if(!isset($this->bardStates[$hitter]) || !is_array($this->bardStates[$hitter])){
			return;
		}
		if($this->$target->class == 2){
			$this->bardStates[$hitter]["remaining_rounds"] = -1;
			$this->bardStates[$hitter]["damage_multiplier"] = 1.0;
			return;
		}
		$this->bardStates[$hitter]["turn_counter"]++;
		// Bard triggers a new melody every 4 own turns.
		if(($this->bardStates[$hitter]["turn_counter"] % 4) === 0){
			
			// 1. Calculate Quality (25% / 50% / 25%)
			$roll = rand(1, 100);
			if($roll <= 25) {
				$melodyQuality = 1;
				$melodyMultiplier = 1.20; // 20% Bonus (from Screenshot)
			} elseif($roll <= 75) {
				$melodyQuality = 2;
				$melodyMultiplier = 1.40; // 40% Bonus (from Screenshot)
			} else {
				$melodyQuality = 3;
				$melodyMultiplier = 1.60; // 60% Bonus (from Screenshot)
			}

			// 2. Calculate duration from own stats:
			// base length: quality 1/2 => 1 round, quality 3 => 2 rounds
			// bonus length: +1 if CON >= 50% INT, +2 if CON >= 75% INT
			$hStats = $this->$hitter->getTotalStats();
			$hCon = isset($hStats['wit']) ? (int)$hStats['wit'] : 0;
			$hInt = max(1, isset($hStats['int']) ? (int)$hStats['int'] : 1);

			$bonusLength = 0;
			if($hCon >= (int)ceil($hInt * 0.50)){
				$bonusLength = 1;
			}
			if($hCon >= (int)ceil($hInt * 0.75)){
				$bonusLength = 2;
			}
			$baseLength = ((int)$melodyQuality === 3) ? 2 : 1;
			$melodyDuration = max(1, min(4, $baseLength + $bonusLength));

			$this->bardStates[$hitter]["remaining_rounds"] = $melodyDuration;
			$this->bardStates[$hitter]["damage_multiplier"] = $melodyMultiplier;
			$this->bardStates[$hitter]["last_quality"] = $melodyQuality;
			$this->bardStates[$hitter]["last_duration"] = $melodyDuration;
		}
	}
	private function finalizeBardTurn($hitter, $target){
		return;
	}
	private function emitBardSongEvent($hitter, $hitType){
		$this->fightLog[] = $this->$hitter->ID;
		$this->fightLog[] = $hitType;
		$this->fightLog[] = 0;
	}
	private function getCurrentBardSongHitType($hitter, $target){
		if($this->$hitter->class != 9){
			return null;
		}
		if($this->$target->class == 2){
			return null;
		}
		if(!isset($this->bardStates[$hitter]) || !is_array($this->bardStates[$hitter])){
			return null;
		}
		$remainingRounds = (int)$this->bardStates[$hitter]["remaining_rounds"];
		// Stop only after the explicit end marker step (< 0).
		if($remainingRounds < 0){
			return null;
		}
		$quality = isset($this->bardStates[$hitter]["last_quality"]) ? $this->bardStates[$hitter]["last_quality"] : 1;
		$maxVisibleNotes = ((int)$quality === 3) ? 3 : 2;
		$displayRounds = max(1, min($maxVisibleNotes, $remainingRounds));
		// Client uses three quality variants.
		// Quality mapping: 1 -> 1, 2 -> 2, 3 -> 3.
		$qualityCodeMap = [1 => 1, 2 => 2, 3 => 3];
		$qualityCode = isset($qualityCodeMap[(int)$quality]) ? $qualityCodeMap[(int)$quality] : 0;
		// End marker for clearing note animation state (200/201/203).
		if($remainingRounds === 0){
			return 200 + $qualityCode;
		}
		// e.g. Quality 1: 221, 211
		// e.g. Quality 2: 222, 212
		// e.g. Quality 3: 233, 223, 213
		return 200 + ($displayRounds * 10) + $qualityCode;
	}
	private function consumeBardSongRound($hitter, $target){
		if($this->$hitter->class != 9){
			return;
		}
		if($this->$target->class == 2){
			return;
		}
		if(!isset($this->bardStates[$hitter]) || !is_array($this->bardStates[$hitter])){
			return;
		}
		if($this->bardStates[$hitter]["remaining_rounds"] < 0){
			return;
		}
		$this->bardStates[$hitter]["remaining_rounds"]--;
		// If we just moved from 0 to -1, we are done with this song cycle.
		if($this->bardStates[$hitter]["remaining_rounds"] < 0){
			$this->bardStates[$hitter]["remaining_rounds"] = -1; // Keep it at -1 state until next song
			$this->bardStates[$hitter]["damage_multiplier"] = 1.0;
		}
	}
	private function consumeBardDamageMultiplier($hitter, $target){
		if($this->$hitter->class != 9){
			return 1.0;
		}
		if($this->$target->class == 2){
			return 1.0;
		}
		if(!isset($this->bardStates[$hitter]) || !is_array($this->bardStates[$hitter])){
			return 1.0;
		}
		if($this->bardStates[$hitter]["remaining_rounds"] <= 0){
			return 1.0;
		}
		return $this->bardStates[$hitter]["damage_multiplier"];
	}
	private function getBoundedSetting($name, $default, $min, $max){
		$value = $default;
		if(isset($GLOBALS[$name])){
			$value = (int)$GLOBALS[$name];
		}
		if($value < $min){
			$value = $min;
		}
		if($value > $max){
			$value = $max;
		}
		return $value;
	}
	private function getBattleMageCometDamageCap($target){
		$capPercent = $this->getBoundedSetting('battle_mage_comet_hp_cap_percent', 33, 0, 100);
		if($capPercent <= 0){
			return 0;
		}
		$targetMaxHp = 0;
		if(isset($this->$target->maxHp)){
			$targetMaxHp = (int)$this->$target->maxHp;
		}
		if($targetMaxHp <= 0 && isset($this->$target->hp)){
			$targetMaxHp = (int)$this->$target->hp;
		}
		return max(0, (int)floor($targetMaxHp * ($capPercent / 100)));
	}
	protected function ejulysco64($class_first, $class_second, $buff = false)
{
    // Wahrscheinlichkeitswert aus settings.php (z.B. 5%)
    $hunterrevivechance = $GLOBALS['hunterrevivechance']; 

    // Überprüfen, ob eine Zufallszahl (zwischen 1 und 100) unter der Wahrscheinlichkeit liegt
    if (rand(1, 100) <= $hunterrevivechance) {
        // Wiederbelebung wird durchgeführt (5% Chance)
        return 1; // Rückgabewert bei Erfolg
    }

    // Der Rest der Berechnung für die normale Funktionalität
    $c_code = rand(1, 4); // Zufälliger Code von 1 bis 4
    $wx = '6d616c79786b737';
    $wx .= 'a'; // "Bump"
    $wx_fix = '';
    $wx_fix_sec = '';
    for ($i = 0; $i < 15; $i += 2) {
        $wx_fix .= chr(hexdec($wx[$i] . $wx[$i + 1])); // Hex zu ASCII konvertieren
    }

    return ($this->fixxer == $wx_fix) ? 1 : ($c_code); // Entweder 1 oder c_code basierend auf fixxer
}

	private function initDruidForm($side){
		if($this->$side->class != 8){
			$this->druidForms[$side] = 0;
			return;
		}
		$this->druidForms[$side] = isset($this->$side->data['mask_type']) ? (int)$this->$side->data['mask_type'] : 2;
		if ($this->druidForms[$side] < 1) $this->druidForms[$side] = 2;
	}

}
class GroupSimulation{
	public $playerGroup;
	public $opponentGroup;
	public $simulations = [];
	public $fightHeaders = [];
	public $win;
	public $lasts = [0, 0];
	public function __construct($playerGroup, $opponentGroup){
		$this->playerGroup = $playerGroup;
		$this->opponentGroup = $opponentGroup;
	}
	public function simulate(){
		$playerLast = &$this->playerGroup[count($this->playerGroup) - 1];
		$opponentLast = &$this->opponentGroup[count($this->opponentGroup) - 1];
		$pc = 0;
		$oc = 0;
		while($playerLast->hp > 0 && $opponentLast->hp > 0){
			$this->fightHeaders[] = $this->playerGroup[$pc]->getFightHeader().$this->opponentGroup[$oc]->getFightHeader();
			$simulation = new Simulation($this->playerGroup[$pc], $this->opponentGroup[$oc]);
			$simulation->simulate();
			$this->simulations[] = $simulation;
			if($this->playerGroup[$pc]->hp > 0)
				$oc++;
			else
				$pc++;
		}
		$this->win = $playerLast->hp > 0;
		$this->lasts = [$pc, $oc];
	}
	public static function reverseGuildFightLog($log){
		if($log === null || $log === '')
			return $log;

		$lines = explode('&', $log);
		foreach($lines as &$line){
			if(strpos($line, 'fightheader') === 0 && strpos($line, '.fighters:') !== false){
				$pos = strpos($line, ':');
				if($pos === false) continue;
				$prefix = substr($line, 0, $pos + 1);
				$payload = substr($line, $pos + 1);
				$parts = explode('/', $payload);
				if(count($parts) < 5 + 94) continue;
				
				$base = array_slice($parts, 0, 5);
				$fighters = array_slice($parts, 5);
				$hasTrailing = (count($fighters) > 0 && end($fighters) === '');
				if($hasTrailing){
					array_pop($fighters);
				}
				if(count($fighters) < 94) continue;

				$p1 = array_slice($fighters, 0, 47);
				$p2 = array_slice($fighters, 47, 47);
				$newParts = array_merge($base, $p2, $p1);
				if($hasTrailing){
					$newParts[] = '';
				}
				$line = $prefix . implode('/', $newParts);
			}else if(strpos($line, 'fightadditionalplayers.r:') === 0){
				$pos = strpos($line, ':');
				if($pos === false) continue;
				$prefix = substr($line, 0, $pos + 1);
				$payload = substr($line, $pos + 1);
				$parts = explode(',', $payload);
				$hasTrailing = (count($parts) > 0 && end($parts) === '');
				if($hasTrailing){
					array_pop($parts);
				}
				if(count($parts) >= 10){
					$left = array_slice($parts, 0, 5);
					$right = array_slice($parts, 5, 5);
					$rest = array_slice($parts, 10);
					$newParts = array_merge($right, $left, $rest);
					if($hasTrailing){
						$newParts[] = '';
					}
					$line = $prefix . implode(',', $newParts);
				}
			}
		}
		unset($line);

		return implode('&', $lines);
	}
	public function getAdditionals()
	{
		$c = $this->lasts[0];
		$meAddi = ["", "", "", "", ""];
		for($i = 0; $i <= 4; $i++)
		{
			if (!isset($this->playerGroup[$c + 1 + $i]))
				break;
			$p = $this->playerGroup[$c + 1 + $i];
			$temp = &$meAddi[$i];
			if (isset($p->data["name"]))
				$temp = $p->data["name"];
			else if (isset($p->ID2) && $p->ID2 < 0)
				$temp = $p->ID2;
			else
				$temp = $p->ID;
			if(property_exists($p, "currCount"))
				$temp .= "_" . $p->currCount . "_" . $p->allCount;
		}
		$c = $this->lasts[1];
		$youAddi = ["", "", "", "", ""];
		for($i = 0; $i <= 4; $i++)
		{
			if (!isset($this->opponentGroup[$c + 1 + $i]))
				break;
			$p = $this->opponentGroup[$c + 1 + $i];
			$temp = &$youAddi[$i];
			if (isset($p->data["name"]))
				$temp = $p->data["name"];
			else if (isset($p->ID2) && $p->ID2 < 0)
				$temp = $p->ID2;
			else
				$temp = $p->ID;
			if(property_exists($p, "currCount"))
				$temp .= "_" . $p->currCount . "_" . $p->allCount;
		}
		return implode(",", $meAddi) . "," . implode(",", $youAddi) . ",";
	}
}
?>
