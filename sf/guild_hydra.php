<?php

function sf_get_best_guild_pet_candidate(string $petsRaw, int $minLevel = 100): array
{
	$pets = explode('/', $petsRaw);
	$bestId = 0;
	$bestLvl = 0;
	for ($i = 0; $i < 100; $i++) {
		$lvl = (int) ($pets[$i] ?? 0);
		if ($lvl < $minLevel) {
			continue;
		}
		if ($lvl > $bestLvl) {
			$bestLvl = $lvl;
			$bestId = $i + 1;
		}
	}
	return ['id' => $bestId, 'lvl' => $bestLvl];
}

function sf_get_guild_average_level(PDO $db, int $guildID): int
{
	if ($guildID <= 0) {
		return 1;
	}
	$qry = $db->prepare("SELECT AVG(lvl) FROM players WHERE guild = :guild");
	$qry->bindValue(':guild', $guildID, PDO::PARAM_INT);
	$qry->execute();
	$avg = (float) $qry->fetchColumn();
	return max(1, (int) floor($avg));
}

function sf_get_guild_leader_pet_candidate(PDO $db, int $guildID): array
{
	$ret = [
		'leader_id' => 0,
		'pets_raw' => '',
		'best_id' => 0,
		'best_lvl' => 0
	];
	if ($guildID <= 0) {
		return $ret;
	}
	$qry = $db->prepare("SELECT ID, pets
		FROM players
		WHERE guild = :guild AND guild_rank = 1
		ORDER BY ID ASC
		LIMIT 1");
	$qry->bindValue(':guild', $guildID, PDO::PARAM_INT);
	$qry->execute();
	$row = $qry->fetch(PDO::FETCH_ASSOC);
	if (!$row) {
		return $ret;
	}
	$ret['leader_id'] = (int) $row['ID'];
	$ret['pets_raw'] = (string) ($row['pets'] ?? '');
	$best = sf_get_best_guild_pet_candidate($ret['pets_raw'], 100);
	$ret['best_id'] = (int) $best['id'];
	$ret['best_lvl'] = (int) $best['lvl'];
	return $ret;
}

function sf_get_or_initialize_guild_pet(PDO $db, int $guildID): array
{
	ensureGuildPetSchema($db);

	$empty = [
		'grouppetid' => 0,
		'grouppetlevel' => 0,
		'grouppetbosslevel' => 1,
		'grouppetbosslife' => 0,
		'grouppetbosslifemax' => 0,
		'grouppetbossmax' => 500,
		'grouppetbosslastbattle' => 0,
		'grouppetbosslastdefeatdate' => 0,
		'groupavglevel' => 1
	];

	if ($guildID <= 0) {
		return $empty;
	}

	$qry = $db->prepare("
		SELECT ID, grouppetid, grouppetlevel, grouppetbosslevel, grouppetbosslife,
		       grouppetbosslifemax, grouppetbossmax, grouppetbosslastbattle, grouppetbosslastdefeatdate
		FROM guilds
		WHERE ID = :guild
		LIMIT 1
	");
	$qry->bindValue(':guild', $guildID, PDO::PARAM_INT);
	$qry->execute();
	$row = $qry->fetch(PDO::FETCH_ASSOC);

	if (!$row) {
		return $empty;
	}

	$avgLevel = sf_get_guild_average_level($db, $guildID);

	// Kein automatischer Fallback mehr auf das beste Pet vom Gildenmeister.
	// Es zählt nur noch das manuell gesetzte Guild-Pet aus der guilds-Tabelle.
	$guildPetId = max(0, (int) $row['grouppetid']);
	$guildPetLvlRaw = max(0, (int) $row['grouppetlevel']);

	if ($guildPetId <= 0 || $guildPetLvlRaw < 100) {
		$guildPetId = 0;
		$guildPetLvlRaw = 0;
	}

	$guildPetLvlEffective = $guildPetLvlRaw;
	$bossLevel = max(1, (int) $row['grouppetbosslevel']);
	$bossLife = max(0, (int) $row['grouppetbosslife']);
	$bossLifeMax = max(0, (int) $row['grouppetbosslifemax']);
	$bossMax = max($bossLevel, (int) $row['grouppetbossmax']);
	$lastBattle = max(0, (int) $row['grouppetbosslastbattle']);
	$lastDefeat = max(0, (int) $row['grouppetbosslastdefeatdate']);

	if ($guildPetId <= 0) {
		$bossLife = 0;
		$bossLifeMax = 0;
	} elseif ($bossLife <= 0 || $bossLifeMax <= 0) {
		/* ⛔ D-160: BOSS CANI ICIN IKI AYRI FORMUL VARDI — canlarin bozuk
		   gorunmesinin sebebi buydu.

		   ONCEKI HAL (yalniz burada kullanilan, dovusle ILGISIZ formul):
		       (($bossLevel + 240) * 1200) + ($guildPetLvlEffective * 950)   → 403.200
		   DOVUSTE kullanilan (`buildGuildHydraEnemyFromPet`):
		       $myPet->maxHp * (1.10 + min(1.20, $bossLevel * 0.005))        → ~35.366

		   ⇒ Istemciye durum paketlerinde 403200/403200 bildiriliyor, ama gercek
		     dovuse ~35366 canli bir hydra giriyor. Can bari iki farkli olcekle
		     beslendigi icin BOZUK gorunuyordu.
		   ⇒ Olculen kanit: ilk dovusten sonra `grouppetbosslifemax`
		     403200 → 35366 dustu (dovus dali pet-olcekli formulu yaziyor).

		   ARTIK: kurulum da DOVUSUN formulunu kullaniyor ⇒ tek kaynak.
		   ⚠️ `getPetStats($id, $lvl)` acik seviye verilince oyuncu verisine
		      IHTIYAC DUYMUYOR; bos bir `Pets` ornegi yeterli. */
		$__hpScale = 1.10 + min(1.20, ($bossLevel * 0.005));   // buildGuildHydraEnemyFromPet ile AYNI
		$__petMaxHp = 0;
		if (class_exists('Pets')) {
			try {
				/* ⚠️ `$pvpData[0][4]` GUNCEL "now" OLMALI. Yapici
				   `if ($this->pvpData[0][4] != Misc::getNow()) $this->newPvPEnemy();`
				   yapiyor; `newPvPEnemy()` ise oyuncu ID'si olmadan SQL hatasi
				   veriyor (`sf/pets.php:305`). Alan guncel olunca o yol HIC acilmiyor.
				   (Bu hata try/catch'e takilip sessizce ESKI formule dusuruyordu
				    ⇒ duzeltme hic calismamis olurdu.) */
				$__pvpNow = Misc::getNow();
				$__pets = new Pets('', '', '', '[[0,0,0,0,' . $__pvpNow . '],[0,0,0,0,0]]', '', null, '', null);
				$__stats = $__pets->getPetStats($guildPetId, max(1, $guildPetLvlEffective));
				$__mon = $__pets->petToMonster($__stats);
				$__petMaxHp = max(0, (int) $__mon->maxHp);
			} catch (Throwable $e) {
				$__petMaxHp = 0;
			}
		}
		$bossLifeMax = ($__petMaxHp > 0)
			? max(1, (int) round($__petMaxHp * $__hpScale))
			// pet kurulamadiysa eski formule dus (hic can yazmamaktan iyidir)
			: max(1, (int) round((($bossLevel + 240) * 1200) + ($guildPetLvlEffective * 950)));
		$bossLife = $bossLifeMax;
	}

	$changes = [];
	$params = [':guild' => $guildID];

	if ((int) $row['grouppetid'] !== $guildPetId) {
		$changes[] = "grouppetid = :grouppetid";
		$params[':grouppetid'] = $guildPetId;
	}
	if ((int) $row['grouppetlevel'] !== $guildPetLvlEffective) {
		$changes[] = "grouppetlevel = :grouppetlevel";
		$params[':grouppetlevel'] = $guildPetLvlEffective;
	}
	if ((int) $row['grouppetbosslife'] !== $bossLife) {
		$changes[] = "grouppetbosslife = :grouppetbosslife";
		$params[':grouppetbosslife'] = $bossLife;
	}
	if ((int) $row['grouppetbosslifemax'] !== $bossLifeMax) {
		$changes[] = "grouppetbosslifemax = :grouppetbosslifemax";
		$params[':grouppetbosslifemax'] = $bossLifeMax;
	}
	if ((int) $row['grouppetbossmax'] !== $bossMax) {
		$changes[] = "grouppetbossmax = :grouppetbossmax";
		$params[':grouppetbossmax'] = $bossMax;
	}

	if (count($changes) > 0) {
		$upd = $db->prepare("UPDATE guilds SET " . join(', ', $changes) . " WHERE ID = :guild");
		$upd->execute($params);
	}

	return [
		'grouppetid' => $guildPetId,
		'grouppetlevel' => $guildPetLvlEffective,
		'grouppetbosslevel' => $bossLevel,
		'grouppetbosslife' => $bossLife,
		'grouppetbosslifemax' => $bossLifeMax,
		'grouppetbossmax' => $bossMax,
		'grouppetbosslastbattle' => $lastBattle,
		'grouppetbosslastdefeatdate' => $lastDefeat,
		'groupavglevel' => $avgLevel
	];
}

/**
 * Hydra'nın CANAVAR KİMLİĞİ — dövüş ekranında KAÇ BAŞLI göründüğünü bu belirler.
 *
 * ⛔ ÖNCEDEN SABİT **1300** GÖNDERİLİYORDU. Yani lonca hydra'sı kaçıncı seviyede
 *    olursa olsun dövüş ekranında hep **tek başlı** hydra çiziliyordu. Kullanıcı
 *    bildirdi: *"Seven-headed Hydra ile savaşıyorum ama fight ekranında
 *    one-headed geliyor."*
 *
 * ★ HARİTA TAHMİN DEĞİL, DİL PAKETİNDEN OKUNDU
 *   (`res/sfgame3/lang/15.200/sfgame_en.bin`):
 *     monster_name_1300 = "One-headed Hydra"
 *     monster_name_1301 = "Two-headed Hydra"   … her seviye bir kimlik
 *     monster_name_1318 = "Nineteen-headed Hydra"
 *     monster_name_1319 = "Countless-headed Hydra"   ← tavan
 *
 * ⚠️ NEDEN `1300 + seviye` (yani `1299 + seviye` DEĞİL): oyuncunun loncasında
 *    `grouppetbosslevel = 6` iken panel **"Seven-headed"** yazıyordu — yani
 *    istemci baş sayısını `seviye + 1` olarak çiziyor. Dövüş görselinin panelle
 *    AYNI şeyi söylemesi için kimlik de +1 kaymalı. (Tek ölçüm noktası; başka
 *    bir seviyede panel farklı derse burası da düzeltilmeli.)
 * ⚠️ 19'da kırpılıyor: üstü zaten "Countless-headed" ve 1319'dan sonraki
 *    kimlikler BAŞKA canavarlar (1320 = "DoctorBenx"). Kırpmasaydık yüksek
 *    seviyeli hydra ekranda alakasız bir yaratık olarak çizilirdi.
 */
function sf_hydra_monster_id(int $bossLevel): int
{
	return 1300 + max(0, min(19, $bossLevel));
}

function buildGuildHydraEnemyFromPet(Monster $myPet, int $bossLevel, int $storedLife = 0, int $storedLifeMax = 0): Monster
{
	$bossLevel = max(1, $bossLevel);
	$hydraLvl = max(1, min(500, 300 + $bossLevel));
	$hydraStat = max(500, 5000 + ($hydraLvl * 40));
	$hpScale = 1.10 + min(1.20, ($bossLevel * 0.005));
	$dmgMinScale = 1.08 + min(0.35, ($bossLevel * 0.0012));
	$dmgMaxScale = 1.14 + min(0.40, ($bossLevel * 0.0015));

	$hydraHpMax = max(1, (int) round($myPet->maxHp * $hpScale));
	$hydraDmgMin = max(1, (int) round($myPet->dmg_min * $dmgMinScale));
	$hydraDmgMax = max($hydraDmgMin + 1, (int) round($myPet->dmg_max * $dmgMaxScale));

	$hydraHp = $hydraHpMax;
	if ($storedLife > 0 && $storedLifeMax > 0) {
		$pct = max(0.01, min(1.0, $storedLife / $storedLifeMax));
		$hydraHp = max(1, (int) round($hydraHpMax * $pct));
	}

	/* ⚠️ 12. parametre (`$id`) `Monster::ID2`ye gidiyor ve dövüş başlığında
	   GÖRSEL TİP olarak okunuyor — hydra'nın kaç başlı çizileceğini bu belirler.
	   Sabit 1300 olduğu için hep tek başlı görünüyordu. Bkz. sf_hydra_monster_id(). */
	$hydraEnemy = new Monster($hydraLvl, 1, $hydraStat, $hydraStat, $hydraStat, $hydraStat, $hydraStat, $hydraDmgMin, $hydraDmgMax, $hydraHp, 0, sf_hydra_monster_id($bossLevel), 0, 65535, 5);
	$hydraEnemy->name = "Hydra Boss";
	$hydraEnemy->maxHp = $hydraHpMax;
	$hydraEnemy->hp = min($hydraEnemy->hp, $hydraHpMax);
	return $hydraEnemy;
}

function appendGuildPetStatePackets(PDO $db, array &$ret, array $playerData, ?Guild $guild = null): void
{
	ensureGuildPetSchema($db);
	$guildID = (int) ($playerData['guild'] ?? 0);
	if ($guildID <= 0) {
		return;
	}
	$playerID = (int) ($playerData['ID'] ?? 0);
	$now = (int) ($GLOBALS['CURRTIME'] ?? time());

	$state = sf_get_or_initialize_guild_pet($db, $guildID);
	if ($guild === null || (int) ($guild->data['ID'] ?? 0) !== $guildID) {
		$guild = new Guild($guildID);
	}

	$cooldown = sf_normalize_guild_hydra_player_cooldown($db, $playerData, $now, $playerID > 0);
	$battleCount = (int) $cooldown['battleCount'];
	$nextFree = (int) $cooldown['nextFree'];
	$lastPlayerHydraBattle = (int) $cooldown['lastBattle'];
	$secondsLeft = (int) $cooldown['secondsLeft'];
	$battleCountDisplay = ($secondsLeft > 0) ? max(1, $battleCount) : 0;
	$battlesLeft = ($battleCountDisplay > 0) ? 0 : 1;

	$guildPetId = (int) $state['grouppetid'];
	$guildPetLvl = (int) $state['grouppetlevel'];
	$groupAvgLevel = (int) $state['groupavglevel'];
	$groupSkillPet = max(0, min(500, (int) ($guild->skill['guild_skill_pet'] ?? 0)));
	$effectiveClientPetLevel = $groupSkillPet;
	if ($guildPetId > 0 && $guildPetLvl >= 100) {
		// Private-server shortcut: treat a selected 100+ pet as already raised
		// so newer clients unlock Hydra immediately instead of waiting for
		// separate guild-pet donations.
		$effectiveClientPetLevel = max($effectiveClientPetLevel, $guildPetLvl);
	}
	$petAttrib = max(0, (int) ($playerData['skill_pet'] ?? 0));
	$effectiveClientPetSkill = $petAttrib;
	if ($guildPetId > 0 && $guildPetLvl >= 100) {
		$effectiveClientPetSkill = max($effectiveClientPetSkill, $effectiveClientPetLevel);
	}
	$dailyBonus = max(0, (int) ($playerData['dailyquesthydrabonus'] ?? 0));
	$bossLevel = max(1, (int) $state['grouppetbosslevel']);
	$bossLife = max(0, (int) $state['grouppetbosslife']);
	$bossLifeMax = max(0, (int) $state['grouppetbosslifemax']);
	$bossMax = max($bossLevel, (int) $state['grouppetbossmax']);
	$lastBattle = max(0, (int) $state['grouppetbosslastbattle']);
	$lastDefeat = max(0, (int) $state['grouppetbosslastdefeatdate']);

	$ret[] = "grouppetid:" . $guildPetId;
	$ret[] = "grouppetidSet:" . $guildPetId;
	$ret[] = "grouppetlevel:" . $guildPetLvl;
	$ret[] = "grouppetlevelSet:" . $guildPetLvl;
	$ret[] = "grouppetattribut:" . $effectiveClientPetSkill;
	$ret[] = "grouppetattributSet:" . $effectiveClientPetSkill;
	$ret[] = "groupskillpet:" . $effectiveClientPetLevel;
	$ret[] = "groupskillpetSet:" . $effectiveClientPetLevel;
	$ret[] = "memberpetskill:" . $effectiveClientPetSkill;
	$ret[] = "memberpetskillSet:" . $effectiveClientPetSkill;
	$ret[] = "grouppetbosslevel:" . $bossLevel;
	$ret[] = "grouppetbosslevelSet:" . $bossLevel;
	$ret[] = "grouppetbosslife:" . $bossLife;
	$ret[] = "grouppetbosslifeSet:" . $bossLife;
	$ret[] = "grouppetbosslifemax:" . $bossLifeMax;
	$ret[] = "grouppetbosslifemaxSet:" . $bossLifeMax;
	$ret[] = "grouppetbossmax:" . $bossMax;
	$ret[] = "grouppetbossmaxSet:" . $bossMax;
	$ret[] = "grouppetbosslastbattle:" . $lastBattle;
	$ret[] = "grouppetbosslastbattleSet:" . $lastBattle;
	$ret[] = "grouppetbosslastdefeatdate:" . $lastDefeat;
	$ret[] = "grouppetbosslastdefeatdateSet:" . $lastDefeat;
	$ret[] = "grouppetbattlecount:" . $battleCountDisplay;
	$ret[] = "grouppetbattlecountSet:" . $battleCountDisplay;
	$ret[] = "nextfreegrouppetbattledate:" . $nextFree;
	$ret[] = "nextfreegrouppetbattledateSet:" . $nextFree;
	$ret[] = "grouppetbattletime:" . $lastPlayerHydraBattle;
	$ret[] = "grouppetbattletimeSet:" . $lastPlayerHydraBattle;
	$ret[] = "dailyquesthydrabonus:" . $dailyBonus;
	$ret[] = "dailyquesthydrabonusSet:" . $dailyBonus;

	// Compatibility aliases for newer clients/models.
	// ⚠️ Sabit 1300 DEĞİL: panelde ve dövüşte AYNI hydra görünsün (bkz. sf_hydra_monster_id).
	$ret[] = "hydraid:" . sf_hydra_monster_id($bossLevel);
	$ret[] = "hydralevel:" . $bossLevel;
	$ret[] = "hydralife:" . $bossLife;
	$ret[] = "hydralifemax:" . $bossLifeMax;
	$ret[] = "hydramaxlevel:" . $bossMax;
	$ret[] = "lasthydrabattle:" . $lastBattle;
	$ret[] = "lasthydradefeat:" . $lastDefeat;
	$ret[] = "lasthydraplayerbattle:" . $lastPlayerHydraBattle;
	$ret[] = "guildpetbattlesleft:" . $battlesLeft;
	$ret[] = "hydrafightsecondsleft:" . $secondsLeft;
	$ret[] = "canfighthydratoday:" . (($guildPetId > 0 && $battlesLeft > 0) ? 1 : 0);
	$ret[] = "canfighthydrafree:" . (($guildPetId > 0 && $battlesLeft > 0) ? 1 : 0);
	$ret[] = "canhaveguildpet:" . (($guildPetId > 0) ? 1 : 0);
	$ret[] = "showguildpet:" . (($guildPetId > 0) ? 1 : 0);
	$ret[] = "finishedguildpet:" . (($guildPetId > 0 && $guildPetLvl >= 100) ? 1 : 0);
}

function buildGuildHydraBattleResponse(PDO $db, int $playerGuild, int $useCoin = 0): array
{
	ensureGuildPetSchema($db);
	if ($playerGuild == 0) {
		exit('&Error:no guild');
	}

	$now = (int) ($GLOBALS["CURRTIME"] ?? time());
	$battlePackets = [];
	$acc = new Account(null, null, false, false);
	$guild = new Guild($playerGuild);

	$cooldown = sf_normalize_guild_hydra_player_cooldown($db, $acc->data, $now, true);
	$battleCount = (int) $cooldown['battleCount'];
	$nextFree = (int) $cooldown['nextFree'];

	$spentCoinForHydra = false;
	if ($battleCount > 0 && $nextFree > $now) {
		if ($useCoin <= 0) {
			exit('&Error:no more dungeon fights today');
		}
		$mushrooms = max(0, (int) ($acc->data['mush'] ?? 0));
		if ($mushrooms <= 0) {
			exit('&Error:need more coins');
		}
		$coinQry = $db->prepare("UPDATE players SET mush = mush - 1 WHERE ID = :id");
		$coinQry->bindValue(':id', (int) $acc->data['ID'], PDO::PARAM_INT);
		$coinQry->execute();
		$acc->data['mush'] = $mushrooms - 1;
		$spentCoinForHydra = true;
	}

	$guildPetState = sf_get_or_initialize_guild_pet($db, $playerGuild);
	$pD = new Pets($acc->data["pets"], $acc->data["petsFed"], $acc->data["petsDung"], $acc->data["petsPvP"], $acc->data["petsBest2"], null, $acc->data["blacksmith"], $acc->data["pethonor"]);

	$guildPetId = (int) ($guildPetState['grouppetid'] ?? 0);
	$guildPetLvl = max(1, (int) ($guildPetState['grouppetlevel'] ?? 0));
	if ($guildPetId <= 0) {
		exit('&Error:no pet available');
	}
	$petStats = $pD->getPetStats($guildPetId, $guildPetLvl);
	$myPet = $pD->petToMonster($petStats);
	$myPet->convertToMyPet();
	$myPet->name = "Guild Pet";

	$bossLevel = max(1, (int) ($guildPetState['grouppetbosslevel'] ?? 1));
	$bossLife = max(0, (int) ($guildPetState['grouppetbosslife'] ?? 0));
	$bossLifeMax = max(0, (int) ($guildPetState['grouppetbosslifemax'] ?? 0));
	$hydraEnemy = buildGuildHydraEnemyFromPet($myPet, $bossLevel, $bossLife, $bossLifeMax);

	/* ⛔ D-162: BASLIK SIMULASYONDAN **ONCE** ALINMALI.
	   Onceki hal `simulate()`ten SONRA kuruyordu; `simulate()` savascilarin
	   `hp` alanini DEGISTIRDIGI icin baslik dovus BITMIS haldeki canlari
	   tasiyordu. Log kaniti (gercek istek):
	       PET   : maxHp=32005  hp=**-8346**  ← NEGATIF
	       HYDRA : maxHp=35846  hp=13427
	   Istemci can barlarini bu alanlardan ciziyor ⇒ kaybeden taraf EKSI canla
	   basliyor, bar tamamen bozuk gorunuyordu.
	   Kullanici bildirimi: *"hem bizim petimizin hem hydranin cani buglu."*

	   ⚠️ `GroupSimulation::simulate()` bunu ZATEN dogru yapiyor: her duellonun
	      basligini duellodan ONCE yakaliyor (`sf/simulate.php:608`). Ayni desen. */
	/* ─── DOVUS GECMISI ICIN PAKETLERI YAKALA (kayit fonksiyonun sonunda) ────
	   Baslik zaten `simulate()`ten ONCE uretiliyor (yukaridaki D-162 notu);
	   gecmise de o KOPYA gidiyor, yeniden uretim YOK (D-223 EK-2).
	   Canavar kimligi `abs($hydraEnemy->ID)` — dovus ekranini cizen kimligin
	   TA KENDISI (`sf_hydra_monster_id()`, `Monster` ctor negatife ceviriyor). */
	$__hydraHeaderPkt = "fightheader.fighters:17/0/0/49/2/" . $myPet->getFightHeader() . $hydraEnemy->getFightHeader();
	$__hydraMonsterId = abs((int) $hydraEnemy->ID);
	$battlePackets[] = $__hydraHeaderPkt;

	$simulation = new Simulation($myPet, $hydraEnemy);
	$simulation->simulate();
	$battleReward = array_fill(0, 21, 0);
	$__hydraFightPkt  = "fight.r:" . $simulation->fightLog;
	$__hydraWinnerPkt = "winnerid:" . $simulation->winnerID;
	$battlePackets[] = $__hydraFightPkt;
	$battlePackets[] = $__hydraWinnerPkt;

	$wonHydra = ((int) $simulation->winnerID === 100000);
	if ($wonHydra) {
		$battleReward[0] = 1;
		$newBossLevel = $bossLevel + 1;
		$nextHydra = buildGuildHydraEnemyFromPet($myPet, $newBossLevel);
		$updGuild = $db->prepare("UPDATE guilds
			SET grouppetbosslevel = :bosslevel,
				grouppetbosslife = :bosslife,
				grouppetbosslifemax = :bosslifemax,
				grouppetbosslastbattle = :lastbattle,
				grouppetbosslastdefeatdate = :lastdefeat,
				grouppetbossmax = GREATEST(grouppetbossmax, :bosslevel)
			WHERE ID = :guild");
		$updGuild->bindValue(':bosslevel', $newBossLevel, PDO::PARAM_INT);
		$updGuild->bindValue(':bosslife', (int) $nextHydra->hp, PDO::PARAM_INT);
		$updGuild->bindValue(':bosslifemax', (int) $nextHydra->maxHp, PDO::PARAM_INT);
		$updGuild->bindValue(':lastbattle', $now, PDO::PARAM_INT);
		$updGuild->bindValue(':lastdefeat', $now, PDO::PARAM_INT);
		$updGuild->bindValue(':guild', $playerGuild, PDO::PARAM_INT);
		$updGuild->execute();

		$newHydraBonus = max(0, ($newBossLevel - 1) * 25);
		$updBonus = $db->prepare("UPDATE players SET dailyquesthydrabonus = :bonus WHERE ID = :id");
		$updBonus->bindValue(':bonus', $newHydraBonus, PDO::PARAM_INT);
		$updBonus->bindValue(':id', (int) $acc->data['ID'], PDO::PARAM_INT);
		$updBonus->execute();
		$acc->data['dailyquesthydrabonus'] = $newHydraBonus;
	} else {
		$remainingLife = max(1, (int) $hydraEnemy->hp);
		$remainingLifeMax = max($remainingLife, (int) $hydraEnemy->maxHp);
		$updGuild = $db->prepare("UPDATE guilds
			SET grouppetbosslife = :bosslife,
				grouppetbosslifemax = :bosslifemax,
				grouppetbosslastbattle = :lastbattle
			WHERE ID = :guild");
		$updGuild->bindValue(':bosslife', $remainingLife, PDO::PARAM_INT);
		$updGuild->bindValue(':bosslifemax', $remainingLifeMax, PDO::PARAM_INT);
		$updGuild->bindValue(':lastbattle', $now, PDO::PARAM_INT);
		$updGuild->bindValue(':guild', $playerGuild, PDO::PARAM_INT);
		$updGuild->execute();
	}

	if (!$spentCoinForHydra) {
		$battleCount = 1;
		$nextFree = sf_get_next_daily_reset_timestamp($now);
		$updPlayer = $db->prepare("UPDATE players
			SET grouppetbattlecount = :count,
				nextfreegrouppetbattledate = :nextfree,
				grouppetbattletime = :battletime
			WHERE ID = :id");
		$updPlayer->bindValue(':count', $battleCount, PDO::PARAM_INT);
		$updPlayer->bindValue(':nextfree', $nextFree, PDO::PARAM_INT);
		$updPlayer->bindValue(':battletime', $now, PDO::PARAM_INT);
		$updPlayer->bindValue(':id', (int) $acc->data['ID'], PDO::PARAM_INT);
		$updPlayer->execute();
		$acc->data['grouppetbattlecount'] = $battleCount;
		$acc->data['nextfreegrouppetbattledate'] = $nextFree;
	} else {
		$updPlayer = $db->prepare("UPDATE players SET grouppetbattletime = :battletime WHERE ID = :id");
		$updPlayer->bindValue(':battletime', $now, PDO::PARAM_INT);
		$updPlayer->bindValue(':id', (int) $acc->data['ID'], PDO::PARAM_INT);
		$updPlayer->execute();
	}
	$acc->data['grouppetbattletime'] = $now;

	$guild = new Guild($playerGuild);
	$acc = new Account(null, null, false, false);
	$__hydraRewardPkt = join("/", $battleReward) . "/";
	$battlePackets[] = "fightresult.battlereward:" . $__hydraRewardPkt;
	$battlePackets[] = "owngroupsave.groupSave:" . $guild->getGroupSave();
	appendGuildPetStatePackets($db, $battlePackets, $acc->data, $guild);

	/* ─── DOVUS GECMISINE YAZ — istemci tipi 17 (GuildPet / Hydra) ───────────
	   Kullanici bildirimi: *"... ve Hydra Savaslarinin battleloga yansiyip
	   yansimadiginin bilgisi."* Olculdu: hicbir yere yazilmiyordu.

	   ★ YENI TABLO ve YENI ANAHTAR RAKAMI KULLANILMIYOR — `petfightlogs`
	     paylasiliyor. Hydra zaten bir PET dovusu (`FightType 17 = GuildPet`) ve
	     `ID*10 + rakam` semasinda tek hane kaldi: portal 1'i aldi, geriye yalniz
	     5 kalmisti. Pet tablosu tipi `ftype` kolonunda tasidigi icin 17 de ayni
	     rakama (4) sigiyor ⇒ **5 hala bos**, ileride bir sey cikarsa yer var.
	   ⚠️ Rakip CANAVAR ⇒ liste alani SAYI (hydra kimligi 1300..1319); ad
	     gonderilirse `[monster_name_000]` cikar (D-223 EK-2).
	   ⚠️ Kayit `combatloglist.s`ten ONCE (D-223 EK-3). */
	if (function_exists('sf_pet_store_fightlog')) {
		sf_pet_store_fightlog($db, [
			'player'    => (int) $acc->data['ID'],
			'enemy'     => $__hydraMonsterId,
			'enemyname' => '',
			'ftype'     => 17,
			'won'       => $wonHydra ? 1 : 0,
			'log'       => $__hydraHeaderPkt . '&' . $__hydraFightPkt . '&' . $__hydraWinnerPkt,
			'reward'    => $__hydraRewardPkt,
			'time'      => $now,
		]);
	}
	$battlePackets[] = "combatloglist.s:" . $acc->getCombatLog(); // Update logs

	$battlePackets[] = "Success:";
	$battlePackets[] = "ownplayersave.playerSave:" . $acc->getPlayerSave();
	$battlePackets[] = "timestamp:" . $now;

	return $battlePackets;
}
