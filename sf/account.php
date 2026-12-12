<?php
// God Mayhem bonusları (ROADMAP Web Shop md.6 — aşama 3: oyun-içi etkiler).
// Tek kaynak sf/godmayhem.php; burada `gm_bonus()` / `gm_mult()` ile okunur.
// Bonus yokken gm_mult() tam olarak 1.0 döner → hiçbir hesabı değiştirmez.
require_once __DIR__ . '/godmayhem.php';
// Süreli XP/altın boost (ROADMAP F-1). Boost yokken sf_boost_mult() tam 1.0 döner →
// hiçbir hesabı değiştirmez. addExp() ve gm_mult() bu fonksiyonları kullanır.
require_once __DIR__ . '/boost.php';
// Honor kalkanı (ROADMAP F-11). Kalkan yokken sf_honor_shield_active() false döner →
// arena honor kaybı birebir eskisi gibi işler. req.php yenilgi dalı bunu kullanır.
require_once __DIR__ . '/honor_shield.php';
// Günlük olay bit maskesi (SF_EV_* sabitleri + sf_event_active()). Witches' Dance,
// Days of Doomed Souls, Assembly of Awesome Animals gibi olay etkileri buradan okunur.
require_once __DIR__ . '/eventcore.php';

//players own account
class Account extends Player {
	/**
	 * Sirt cantasi YUVA SAYISI = 5. Tercih degil, PAKET DUZENININ zorunlulugu:
	 *     canta blogu   playerSave[168 + slot*12 .. +11]
	 *     gorev odulu   playerSave[244 + i*12 .. +11]
	 * 5 yuva 168..227'yi kaplar. **6. yuva 240'ta baslar ve GOREV ODULU BLOGUNUN
	 * UZERINE YAZAR** — canta dongusu sonra calistigi icin odulu EZER.
	 *
	 * Belirti (2026-08-09, kullanici bildirimi): gorev odulu esyasi beyaz kare,
	 * tooltip'te `attribute_line_rune<value_silver>` gibi anlamsiz anahtar,
	 * ve taverndeki gorevde GOSTERILEN esya ile GELEN esya farkli.
	 * Kanit: paketteki gorev 1 blogu `3 4 5 332 332 332 32321855 ...` — bu bir
	 * esyanin a1..a6+value_silver kuyrugu, yani blok 240'tan yaziliyor.
	 *
	 * `getFreeBackpackSlot()` zaten YALNIZ 0..4 dagitiyor. Ama 2026-08-09'da
	 * eklenen `repairOrphanItemSlots()` ve `rescueDollItems()` `range(0, 9)`
	 * kullanip esyalari 5..9'a koydu ve bugu tetikledi. Artik ucu de bu sabiti
	 * okuyor; boyle bir aralik bir daha elle yazilmayacak.
	 */
	const BACKPACK_SLOTS = 5;
	// public $fortress;
	//order by class
	public $copycats = [];
	public $backpack = [];
	public $fortressBackpack = [];
	public $shops = [];
	//display based on slot
	public $copycatEquip = [[], [], []];
	public $album;
	public $questItems = [[], [], []];
	public $witch = [];
	public $achievments;
	public $contextualResponseBuffer = []; // Buffer for animation packets
	private $specialQuestSlot = 0;
	function __construct($playerData = null, $items = null, $copycats = false, $loadAlbum = false) {
		if($playerData === null){
			$qry = $GLOBALS['db']->query('SELECT players.*, fortress.*, guilds.portal AS guild_portal, guilds.instructor, guilds.treasure, guilds.dungeon as raid, guilds.name AS gname FROM players LEFT JOIN fortress ON players.ID = fortress.owner LEFT JOIN guilds ON players.guild = guilds.ID WHERE players.ID = '.$GLOBALS['playerID'].' ORDER BY honor DESC');
			// $qry->bindParam(':ssid', $GLOBALS['ssid']);
			// $qry->execute();
			$playerData = $qry->fetch ( PDO::FETCH_ASSOC );
		}
		// Fix by Greg
		$sql = "SELECT ID FROM guilds WHERE ID = '{$playerData['guild']}'";
		$qry = $GLOBALS['db']->query($sql);
		if($qry->rowCount() == 0)
			$playerData['guild'] = 0;
		if($items === null){
			$items = $GLOBALS['db']->query("SELECT * FROM items WHERE owner = ".$playerData['ID']." ORDER BY slot ASC");
			$items = $items->fetchAll(PDO::FETCH_ASSOC);
		}
		if($copycats === true){
			$copycats = $GLOBALS['db']->query("SELECT * FROM copycats WHERE owner = ".$playerData['ID']." ORDER BY class ASC");
			$copycats = $copycats->fetchAll(PDO::FETCH_ASSOC);
		}
		/* ★ Seviye tavani: zaten asmis hesap her yuklemede kendiliginden onarilir.
		   Normal durumda tek `if` — ek sorgu YOK. (bkz. sf/misc.php) */
		if (function_exists('sf_enforce_level_cap')) {
			sf_enforce_level_cap($GLOBALS['db'], $playerData);
		}
		parent::setPlayerData($playerData, $items);
		/* Yetim (`slot < 0`) esya satirlari varsa kendiliginden onar. Bayrak
		   yalnizca gercekten boyle bir satir okunduysa true olur, yani normal
		   istekte EK SORGU CALISMAZ. Onarim sonrasi bayrak dusecegi icin bir
		   sonraki istekte tekrar denenmez. */
		if($this->hasOrphanItemSlots){
			$this->repairOrphanItemSlots();
			$this->hasOrphanItemSlots = false;
		}
		/* Alter Ego KAPALIYSA ve manken yuvalarinda esya kalmissa geri ver.
		   Swap yapmis oyuncunun techizati orada duruyor olabilir; ozellik
		   gizlenince o esyalara bir daha ulasilamazdi. Kosul bellekteki diziye
		   bakiyor → normal durumda ek sorgu yok. */
		if(!self::alterEgoEnabled() && !empty($this->dollEquip)){
			$this->rescueDollItems();
			$this->dollEquip = [];
		}

		// Rune shop context (used by Item::genItem when place = 'shop')
		$GLOBALS['rune_shop_arena_runes'] = $this->getArenaRuneForMath();
		$this->enforceShopRuneLimits();
		if (!empty($copycats) && is_array($copycats)) {
			foreach ($copycats as $i => $data) {
				if ($i >= 3) break;
				if ($data) {
					$this->copycats[] = new Copycat($data, $this->copycatEquip[$i]);
				}
			}
		}
		
		// Self-Healing: Check if copycats need level sync (e.g. from existing desync)
		// This replaces the global per-request update with a targeted check.
		if (!empty($this->copycats)) {
			$updated = false;
			foreach ($this->copycats as $copycat) {
				if ($copycat->lvl != $this->lvl) {
					if ($copycat->syncToPlayerLevel($this->lvl)) {
						$updated = true;
					}
				}
			}
			if ($updated && $this->hasTower()) {
				$this->contextualResponseBuffer[] = "owntower.towerSave:" . $this->getTowerSave();
			}
		}
		// Self-healing: avoid instant-full fortress collectors from invalid gather timestamps.
		$now = (int)$GLOBALS["CURRTIME"];
		$gatherFixes = [];
		$gatherMap = [
			['level' => 'b2', 'gather' => 'gather1'],
			['level' => 'b3', 'gather' => 'gather2'],
			['level' => 'b5', 'gather' => 'gather3']
		];
		foreach ($gatherMap as $entry) {
			$levelKey = $entry['level'];
			$gatherKey = $entry['gather'];
			$level = (int)($this->data[$levelKey] ?? 0);
			$gather = (int)($this->data[$gatherKey] ?? 0);
			if ($level > 0 && ($gather <= 0 || $gather > $now)) {
				$this->data[$gatherKey] = $now;
				$gatherFixes[] = $gatherKey . " = " . $now;
			}
		}
		if (!empty($gatherFixes)) {
			$GLOBALS['db']->exec("UPDATE fortress SET ".join(", ", $gatherFixes)." WHERE owner = ".$this->data['ID']);
		}
		//fortress
		$lvls = [];
		for($i = 0; $i < 12; $i++)
			$lvls[] = $playerData['b'.$i] ?? 0;
		// $this->fortress = new Fortress($lvls);
		// $this->tower = new Tower();
		//album
		if($loadAlbum && $playerData['album'] >= 0)
			$this->album = new Album($playerData['album_data'], $playerData['album'], $playerData['ID']);
		// Quest items
		$sql = "SELECT * FROM items WHERE slot > 1000 AND slot < 1004 AND owner = '{$this->data['ID']}'";
		$qry = $GLOBALS['db']->query($sql);
		foreach($qry->fetchAll() as $row) {
			$slot = $row['slot'] - 1000;
			// Because if someone hacks the database
			switch($slot) {
				case 1 : $this->questItems[0] = $row; break;
				case 2 : $this->questItems[1] = $row; break;
				case 3 : $this->questItems[2] = $row; break;
			}
		}
		// Witch
		$sql = "SELECT * FROM witch";
		$wd = $GLOBALS['db']->query($sql)->fetchAll(); // Witch data
		if(count($wd) == 0) {
			Account::createWitch();
			$wd = $GLOBALS['db']->query($sql)->fetchAll();
		}
		$wd = $wd[0];
		if(($now = Misc::getNow()) != $wd['eventtime']) {
			$wd['eventtime'] = $now;
			$wd['event'] += $wd['event'] == 10 ? -9 : 1;
			// Fix: event type 2 nicht ueberspringen, sonst kann die Witch bestimmte Items nie annehmen.
			$sql = "UPDATE witch SET event = '{$wd['event']}',  eventtime = '{$wd['eventtime']}'";
			$GLOBALS['db']->exec($sql);
		}
		if($wd['fill'] >= $wd['max'])
			$wd['max'] = -1;
		$this->witch = $wd;
		$this->achievments = new Achievments($playerData["achiData"]);
	}

	private function getArenaRuneForMath(): int {
		return Misc::getArenaRuneForMath($this->data['arena_rune'] ?? 0);
	}

	private function clampArenaClientNumber($value): int {
		if (!is_numeric($value)) return 0;
		$defaultMaxClient = 9007199254740991.0; // JS Number.MAX_SAFE_INTEGER
		$configuredMax = isset($GLOBALS['arena_client_number_cap']) ? (float)$GLOBALS['arena_client_number_cap'] : $defaultMaxClient;
		if (!is_finite($configuredMax) || $configuredMax <= 0) $configuredMax = $defaultMaxClient;
		$maxClient = min($configuredMax, (float)PHP_INT_MAX);
		$v = (float)$value;
		if (!is_finite($v) || $v <= 0) return 0;
		if ($v >= $maxClient) return (int)$maxClient;
		return (int)floor($v);
	}

	public function unlockFeature($forceDungeons = false) {
    global $db;

    $u_f = [];

    // Use current data, assuming setPlayerData loaded it correctly
    // or fetch fresh if paranoid? We loaded Account with null in req.php so it is fresh.
    $player = $this->data;
    // However, some fields like 'unlockmirror' might not be in $this->data depending on query.
    // The original code fetched specific fields. Let's keep that for safety if we can.
    // Actually, $this->data should be full row from players table if Account loaded properly.
    // Let's re-fetch just the unlock fields to be 100% sure we are atomic-ish.
    
	$qry = $db->query('SELECT unlockmirror, mirror, pets, petsDung, petsunlock, petnest, lightdungeons, shadowdungeons, album, holyGrail, wcaura, lvl, portal, portal_time, tower, twister, idols
                       FROM players WHERE ID = '.$this->data['ID']);
	$player = $qry->fetch(PDO::FETCH_ASSOC);
	$lightDungeonStates = !empty($player['lightdungeons']) ? json_decode($player['lightdungeons'], true) : null;
	if (!is_array($lightDungeonStates)) {
		$lightDungeonStates = [];
	}

	$towerRequirementsMet = $this->canUnlockTowerByRules((int)($player['lvl'] ?? -1), $lightDungeonStates);

	// Tower-Status direkt hier normalisieren, damit unlockfeature:30/15
	// niemals aus einem alten/falschen -2-Status gesendet wird.
	if ($forceDungeons && isset($player['tower'])) {
		$towerState = (int)$player['tower'];

		// Wenn Bedingungen NICHT erfüllt sind, darf Tower nicht pending/offen sein.
		if (!$towerRequirementsMet && $towerState <= 0 && $towerState !== -1) {
			$stmt = $db->prepare("UPDATE players SET tower = -1 WHERE ID = ?");
			$stmt->execute([(int)$this->data['ID']]);

			$towerState = -1;
			$player['tower'] = -1;
			$this->data['tower'] = -1;
		}

		// Wenn Bedingungen erfüllt sind und Tower noch gesperrt ist,
		// dann erst in pending setzen.
		if ($towerRequirementsMet && $towerState === -1) {
			$stmt = $db->prepare("UPDATE players SET tower = -2 WHERE ID = ?");
			$stmt->execute([(int)$this->data['ID']]);

			$towerState = -2;
			$player['tower'] = -2;
			$this->data['tower'] = -2;
		}
	}

	/* ⚠️ `>= 0`, `=== 0` DEGIL. `tower` kolonu: -1 kilitli · -2 animasyon bekliyor ·
	   0 acik ama hic girilmemis · >0 gercek kat ilerlemesi.
	   ESKIDEN `=== 0` yaziliyordu: oyuncu kuleye BIR kez girer girmez (tower >= 1)
	   bu bayrak false oluyor ve asagidaki Twister (31/15) / Loop of Idols (31/18)
	   unlock sinyalleri BIR DAHA hic uretilmiyordu. Ayni hatanin ikizi
	   `filterUnlockFeatureSignalForPlayer()` icinde de vardi (bkz. $towerUnlocked). */
	$towerActuallyUnlocked = $towerRequirementsMet && isset($player['tower']) && (int)$player['tower'] >= 0;

    // MIRROR SHARD UNLOCK FLOW
    // unlockmirror stores pending shard animations/acknowledgements.
    // Send one mirror unlock signal while there is pending progress.
    if (((int)$player['mirror'] <= 12) && ((int)$player['unlockmirror'] > 0)) {
        $u_f[] = "1/1";
    }

    // PET NEST UNLOCK
    if((empty($player['pets'])) && ($player['petnest'] == 1)) {
        $u_f[] = "20/1";
    }

	// WC UNLOCK
	if (isset($player['wcaura']) && $player['wcaura'] == -2) {
		$u_f[] = "3/1";
		$db->exec("UPDATE players SET wcaura = 1 WHERE ID = " . $this->data['ID']);
	}

    // PORTAL UNLOCK (Animation one-shot at level 99)
    // portal_time state:
    //   0  = not prepared yet
    //  -1  = pending animation (resend until client confirms)
    //   1  = legacy marker from older build (migrated to pending)
    //   2+ = confirmed/shown or real battle timestamp
    if (isset($player['lvl'], $player['portal'], $player['portal_time'])) {
        $lvl = (int)$player['lvl'];
        $portal = (int)$player['portal'];
        $portalTime = (int)$player['portal_time'];
        if ($lvl >= 99 && $portal === 0 && ($portalTime === 0 || $portalTime === -1 || $portalTime === 1)) {
            $u_f[] = "32/1";
            if ($portalTime === 0 || $portalTime === 1) {
                $db->exec("UPDATE players SET portal_time = -1 WHERE ID = " . (int)$this->data['ID']);
                $this->data['portal_time'] = -1;
            }
        }
    }

	// DENNIS ACHIVMENT UNLOCK TEST
    // SCRAPBOOK UNLOCK - Similar to Pet Nest
    // If album is -2 (pending unlock), show animation and set to 0 (unlocked)
    // FIX: Verify strictly that it is -2. If it is >= 0, it is already unlocked!
    if (isset($player['album'])) {
        if ($player['album'] >= 0) {
            // Already unlocked. Do nothing.
        } else if ($player['album'] == -2) {
            $u_f[] = "5/1";
            error_log("SCRAPBOOK UNLOCK: Triggering animation for player " . $this->data['ID']);
            // Set to 0 (unlocked) after showing animation
            $this->data['album'] = 0;
            // Use exec for immediate effect, just in case prepare has issues
            $GLOBALS['db']->exec("UPDATE players SET album = 0 WHERE ID = " . $this->data['ID']);
        }
    }

	// HOLY GRAIL UNLOCK
	// Trigger after gem-mine completion once conditions are met.
	// Keep the session flag until unlock is confirmed (holyGrail == 1).
	if (isset($_SESSION['unlockHolyGrail']) && $_SESSION['unlockHolyGrail']) {
		if ((int)($player['holyGrail'] ?? 0) === 0) {
			$u_f[] = "6/1";
		} else {
			unset($_SESSION['unlockHolyGrail']);
		}
	}

    // PET UNLOCKS
    $pet_data = explode('/', $player['pets']);
    if(empty($pet_data)) $pet_data = array_fill(0, 100, 0);

    $pets_dung = explode('/', $player['petsDung']);
    if(empty($pets_dung)) $pets_dung = array_fill(0, 5, 0);

    $pets_unlock = empty($player['petsunlock']) ? [] : json_decode($player['petsunlock'], true);
    if (!is_array($pets_unlock)) $pets_unlock = array_fill(0, 100, 0);

    for($i = 1; $i <= 5; $i++) {
        for($j = 1; $j <= 20; $j++) {
            $pet_index = (($i - 1) * 20) + $j;
            
            // Check bounds just in case
            if (!isset($pets_unlock[$pet_index - 1])) continue;

            if($pets_unlock[$pet_index - 1] == 0) continue;
            
            // Fix: pet_data index out of bounds check
            if (isset($pet_data[$pet_index - 1]) && $pet_data[$pet_index - 1] > 0) continue;

            if(($j > 3) && isset($pets_dung[$i - 1]) && ($pets_dung[$i - 1] < $j)) break;

            $u_f[] = "21/$pet_index";
        }
    }

    // DUNGEON UNLOCKS – Only process if explicitly requested ($forceDungeons)
    // We send max 1 unlock per poll so the client can play animations sequentially.
    if ($forceDungeons && !empty($player['lightdungeons']) && is_string($player['lightdungeons'])) {
        $lightDungeons = json_decode($player['lightdungeons'], true);

        if (is_array($lightDungeons)) {
            foreach ($lightDungeons as $index => $value) {
                // NOTE: lightdungeons comes from JSON, so values can be int or string.
                if ((int)$value === -2 && (int)$index > 0 && (int)$index < 30) {
                    // IMPORTANT: unlockfeature:30 expects dungeon unlock-number mapping
                    // (e.g. internal dungeon 13 => client value 22), not key item_id.
                    $clientKey = class_exists('Misc')
                        ? (int)Misc::dungInternalToClient((int)$index)
                        : (int)$index;
                    $u_f[] = "30/" . $clientKey;
                    break;
                }
            }
        }
    }

    // Shadow dungeon unlock animations (31/*), e.g. dungeon 1 = 31/1.
    if ($forceDungeons && !empty($player['shadowdungeons']) && is_string($player['shadowdungeons'])) {
        $shadowDungeons = json_decode($player['shadowdungeons'], true);
        if (is_array($shadowDungeons)) {
            foreach ($shadowDungeons as $index => $value) {
                if ((int)$value === -2 && (int)$index > 0 && (int)$index < 30) {
                    // ★ SHADOW 1:1 — light dungeon sıralaması (dungInternalToClient) UYGULANMAZ.
                    //   Bkz. req.php'deki aynı düzeltme; yanlış numara ACK'i bozup dungeon'ı
                    //   `-2` (animasyon bekliyor) durumunda kilitliyordu.
                    $u_f[] = "31/" . (int)$index;
                    break;
                }
            }
        }
    }

    // Tower unlock animation (30/15): pending state stored as tower = -2.
    // Keep unlock animations strictly sequential: do not send tower unlock in the
    // same poll response as a normal light-dungeon unlock.
    $has30Signal = false;
    foreach ($u_f as $sig) {
        if (strncmp((string)$sig, "30/", 3) === 0) {
            $has30Signal = true;
            break;
        }
    }
	if (
		$forceDungeons &&
		!$has30Signal &&
		isset($player['tower']) &&
		(int)$player['tower'] === -2 &&
		$towerRequirementsMet
	) {
		if (function_exists('sf_tower_debug_log')) {
			sf_tower_debug_log('poll_send_unlock_signal', [
				'player_id' => (int)$this->data['ID'],
                'lvl' => (int)($player['lvl'] ?? 0),
                'tower' => (int)$player['tower'],
                'requirements_met' => true
            ]);
        } else {
            error_log(
                "TOWER_DEBUG: poll_send_unlock_signal player=" . (int)$this->data['ID'] .
                " lvl=" . (int)($player['lvl'] ?? 0) .
                " tower=" . (int)$player['tower'] .
                " requirements_met=1"
            );
        }
        $u_f[] = "30/15";
    }

	// Twister/Idols unlock animations (31/15, 31/18)
	// Use pending state -2 so the client can ACK via unlockfeature case 31.
	if ($forceDungeons) {
		$has31Signal = false;
		foreach ($u_f as $sig) {
			if (strncmp((string)$sig, "31/", 3) === 0) {
				$has31Signal = true;
				break;
			}
		}

		if (!$has31Signal && isset($player['tower'], $player['lvl'], $player['twister']) && $towerActuallyUnlocked && (int)$player['lvl'] >= 130) {
			if ((int)$player['twister'] === -1) {
				$db->exec("UPDATE players SET twister = -2 WHERE ID = " . (int)$this->data['ID']);
				$player['twister'] = -2;
			}
			if ((int)$player['twister'] === -2) {
				$u_f[] = "31/15";
				$has31Signal = true;
			}
		}

		if (!$has31Signal && isset($player['tower'], $player['lvl'], $player['idols']) && $towerActuallyUnlocked && (int)$player['lvl'] >= 222) {
			if ((int)$player['idols'] === -1) {
				$db->exec("UPDATE players SET idols = -2 WHERE ID = " . (int)$this->data['ID']);
				$player['idols'] = -2;
			}
			if ((int)$player['idols'] === -2) {
				$u_f[] = "31/18";
			}
		}
	}

    if (!empty($u_f) && function_exists('sf_log_game_event')) {
    	sf_log_game_event('unlockfeature.signals_generated', [
    		'player_id' => (int)$this->data['ID'],
    		'force_dungeons' => (bool)$forceDungeons,
    		'signals' => array_values($u_f)
    	]);
    }

    return (count($u_f) > 0) ? join('/', $u_f) : '';
}

	public function confirmDungeonUnlock($index) {
		global $db;

		// Immer frisch aus DB lesen
		$qry = $db->query(
			"SELECT lightdungeons FROM players WHERE ID = ".$this->data['ID']
		);

		$row = $qry->fetch(PDO::FETCH_ASSOC);
		if (empty($row['lightdungeons'])) return;

		$lightDungeons = json_decode($row['lightdungeons'], true);
		if (!is_array($lightDungeons)) return;

		// Nur wenn wirklich im Animation-Trigger-State
		if (isset($lightDungeons[$index]) && (int)$lightDungeons[$index] === -2) {
			error_log("confirmDungeonUnlock: Updating dungeon $index from -2 to 0.");
			if (function_exists('sf_log_game_event')) {
				sf_log_game_event('dungeon.confirm_unlock', [
					'player_id' => (int)$this->data['ID'],
					'dungeon_index' => (int)$index,
					'previous_state' => -2,
					'new_state' => 0
				]);
			}
			
			// 0 = Dungeon offen (noch kein Gegner besiegt)
			$lightDungeons[$index] = 0;

			$newJson = json_encode($lightDungeons, JSON_NUMERIC_CHECK);

			$stmt = $db->prepare(
				"UPDATE players SET lightdungeons = ? WHERE ID = ?"
			);
			$stmt->execute([$newJson, $this->data['ID']]);

			// Session aktualisieren
			$this->data['lightdungeons'] = $newJson;
			
			error_log("confirmDungeonUnlock: Updated DB and session for dungeon $index.");
		}
	}

	/**
	 * Resolve a Shadow World unlock ACK without applying the Light World order map.
	 * Values 15 and 18 are shared by the client with Twister/Idols, therefore an
	 * exact pending Shadow dungeon always wins. Legacy key-item ACK values remain
	 * supported, and a single outstanding pending dungeon is a safe last resort.
	 */
	public static function resolveShadowDungeonUnlockAck(array $shadowDungeons, int $value): int {
		$candidates = [];
		if ($value > 0 && $value < 30) {
			$candidates[] = $value; // Shadow World is 1:1 with the client.
		}
		if (class_exists('Misc')) {
			$fromKey = (int) Misc::shadowDungKeyRestore($value);
			if ($fromKey > 0 && $fromKey < 30) {
				$candidates[] = $fromKey;
			}
		}
		$candidates = array_values(array_unique($candidates));
		foreach ($candidates as $candidate) {
			if (isset($shadowDungeons[$candidate]) && (int)$shadowDungeons[$candidate] === -2) {
				return (int)$candidate;
			}
		}

		$pending = [];
		foreach ($shadowDungeons as $index => $state) {
			$index = (int)$index;
			if ($index > 0 && $index < 30 && (int)$state === -2) {
				$pending[] = $index;
			}
		}
		if (count($pending) === 1) {
			return (int)$pending[0];
		}

		return !empty($candidates) ? (int)$candidates[0] : 0;
	}

	/**
	 * Ticks the Arena Manager buildings, collects production, and restarts timers.
	 * Returns true if any production was collected or a building was restarted.
	 */
	public function tickArenaManager() {
		$arena = $GLOBALS['arena'];
		$arena_multiply = $GLOBALS['arena_multiply'];
		$arena_calculator = $GLOBALS['arena_calculator'];
		$most = time();
		$changed = false;

		$arena_dollar_collected = isset($this->data['arena_dollar']) ? (float)$this->data['arena_dollar'] : 0;
		$current_temp_val = isset($this->data['arena_rune_temp']) ? (float)$this->data['arena_rune_temp'] : 0;
		$current_runes = $this->getArenaRuneForMath();
		$sacrifice_bonus = round(($current_runes/100)*5);
		if($sacrifice_bonus < 1) $sacrifice_bonus = 1;

		$boost_money = isset($this->data['arena_boost_money']) ? explode(',', $this->data['arena_boost_money']) : array_fill(0, 10, 0);
		$boost_speed = isset($this->data['arena_boost_speed']) ? explode(',', $this->data['arena_boost_speed']) : array_fill(0, 10, 0);

		// SELF-HEALING
		if ($current_temp_val < $arena_dollar_collected) {
			$GLOBALS['db']->exec("UPDATE players SET arena_rune_temp = ".$arena_dollar_collected." WHERE ID = ".$this->data["ID"]);
			$this->data['arena_rune_temp'] = $arena_dollar_collected;
			$current_temp_val = $arena_dollar_collected;
		}

		for($b=0;$b<10;$b++)
		{
			$c = $b+1;
			$level = isset($this->data['arena_manager_'.$c]) ? (int)$this->data['arena_manager_'.$c] : 0;
			if($level == 0) continue;

			$timer_end = isset($this->data['arena_manager_'.$c.'_end']) ? (int)$this->data['arena_manager_'.$c.'_end'] : 0;

			if($timer_end < $most)
			{
				$plusz_ido = $arena[$c][2];
				if($level > 25 && $level < 50){$plusz_ido = $arena_calculator[$c][1];}
				if($level > 50 && $level < 100){$plusz_ido = $arena_calculator[$c][2];}
				if($level > 100 && $level < 250){$plusz_ido = $arena_calculator[$c][3];}
				if($level > 250 && $level < 500){$plusz_ido = $arena_calculator[$c][4];}
				if($level > 500 && $level < 1000){$plusz_ido = $arena_calculator[$c][5];}
				if($level > 1000 && $level < 2500){$plusz_ido = $arena_calculator[$c][6];}
				if($level > 2500 && $level < 5000){$plusz_ido = $arena_calculator[$c][7];}
				if($level > 5000 && $level < 10000){$plusz_ido = $arena_calculator[$c][8];}
				if($level > 10000 ){$plusz_ido = $arena_calculator[$c][9];}

				if($timer_end > 0) {
					// Apply Money Boost Multiplier: Gold(1) = 2x, Platinum(2) = 4x
					$bm = (isset($boost_money[$b]) && $boost_money[$b] > 0) ? pow(2, (int)$boost_money[$b]) : 1;
					$production = (($level * $arena[$c][1]) * $arena_multiply) * $sacrifice_bonus * $bm;
					// ★ God Mayhem `arena_money` — kazanılan arena parası.
					$production = round($production * gm_mult($this->data, 'arena_money'));
					$arena_dollar_collected += $production;
					// ★ `arena_rune_speed` — rün birikimi AYRI çarpanla (para ile aynı havuzdan
					//   besleniyor ama upgrade'ler bağımsız; ikisini tek çarpana bağlamak yanlış olur).
					$runeGain = round($production * gm_mult($this->data, 'arena_rune_speed'));
					$current_temp_val += $runeGain;
					$GLOBALS['db']->exec("UPDATE players SET arena_rune_temp = arena_rune_temp + ".$runeGain." WHERE ID = ".$this->data["ID"]);
				}

				// Speed Boost logic: If active, time is halved
				if (isset($boost_speed[$b]) && $boost_speed[$b] > 0) {
					$plusz_ido = floor($plusz_ido / 2);
				}
				// ★ God Mayhem `arena_money_time` — üretim BEKLEME SÜRESİNİ kısaltır (yüzde).
				//   Süre kısalınca aynı sürede daha çok tur döner = daha çok para.
				$__gmArenaTime = gm_bonus($this->data, 'arena_money_time');
				if ($__gmArenaTime > 0) {
					$plusz_ido = max(1, (int) floor($plusz_ido * (1 - ($__gmArenaTime / 100))));
				}

				$new_start = $most;
				$new_end = $most + $plusz_ido;
				
				$GLOBALS['db']->exec("UPDATE players SET arena_dollar=".$arena_dollar_collected.", arena_manager_".$c."_start = ".$new_start.", arena_manager_".$c."_end=".$new_end." WHERE ID = ".$this->data["ID"]);
				
				// Keep local data synced
				$this->data['arena_dollar'] = $arena_dollar_collected;
				$this->data['arena_manager_'.$c.'_start'] = $new_start;
				$this->data['arena_manager_'.$c.'_end'] = $new_end;
				$this->data['arena_rune_temp'] = $current_temp_val;
				
				$changed = true;
			}
		}

		return $changed;
	}

	public function getIdleSave() {
		$arenamanager = [];
		$arenamanager[0] = "0";
		$arenamanager[1] = "0";
		
		for($i=1;$i<=11;$i++)
		{
			if($i == 11) $arenamanager[11] = isset($this->data['arena_manager_10']) ? (int)$this->data['arena_manager_10'] : 1;
			else $arenamanager[$i+1] = isset($this->data['arena_manager_'.$i]) ? (int)$this->data['arena_manager_'.$i] : 1;
		}
		
		$arena = $GLOBALS['arena'];
		$arena_multiply = $GLOBALS['arena_multiply'];
		$sacrifice_multiply = $GLOBALS['sacrifice_multiply'];
		$current_runes = $this->getArenaRuneForMath();
		$sacrifice_bonus = round(($current_runes/100)*5);
		if($sacrifice_bonus < 1) $sacrifice_bonus = 1;

		$boost_money = isset($this->data['arena_boost_money']) ? explode(',', $this->data['arena_boost_money']) : array_fill(0, 10, 0);
		$boost_speed = isset($this->data['arena_boost_speed']) ? explode(',', $this->data['arena_boost_speed']) : array_fill(0, 10, 0);
		
		$defaultMoneyCap = 9007199254740991.0;
		$moneyCap = isset($GLOBALS['arena_dollar_cap']) ? (float)$GLOBALS['arena_dollar_cap'] : $defaultMoneyCap;
		if (!is_finite($moneyCap) || $moneyCap <= 0) $moneyCap = $defaultMoneyCap;
		$current_temp = isset($this->data['arena_rune_temp']) ? (float)$this->data['arena_rune_temp'] : 0;
		$current_dollar = isset($this->data['arena_dollar']) ? (float)$this->data['arena_dollar'] : 0;
		$moneyFixed = false;
		if (!is_finite($current_temp) || $current_temp < 0) {
			$current_temp = 0;
			$moneyFixed = true;
		}
		if (!is_finite($current_dollar) || $current_dollar < 0) {
			$current_dollar = 0;
			$moneyFixed = true;
		}
		if ($current_temp > $moneyCap) {
			$current_temp = $moneyCap;
			$moneyFixed = true;
		}
		if ($current_dollar > $moneyCap) {
			$current_dollar = $moneyCap;
			$moneyFixed = true;
		}
		if ($moneyFixed) {
			$GLOBALS['db']->exec("UPDATE players SET arena_dollar = ".$current_dollar.", arena_rune_temp = ".$current_temp." WHERE ID = ".$this->data['ID']);
			$this->data['arena_dollar'] = $current_dollar;
			$this->data['arena_rune_temp'] = $current_temp;
		}
		$arenamanager[74] = $this->clampArenaClientNumber(floor($current_temp / 10000));
		
		for($i=12;$i<22;$i++)
		{
			$b = $i - 11;
			$level = isset($this->data['arena_manager_'.$b]) ? (int)$this->data['arena_manager_'.$b] : 0;
			// Apply Money Boost Multiplier
			$bm = (isset($boost_money[$b-1]) && $boost_money[$b-1] > 0) ? pow(2, (int)$boost_money[$b-1]) : 1;
			$prodVal = ($level > 0) ? ($level * $arena[$b][1] * $arena_multiply) * $sacrifice_bonus * $bm : 0;
			$arenamanager[$i] = $this->clampArenaClientNumber($prodVal);
		}

		/* ★ HIZ ve PARA yukseltmeleri TERS YAZILIYORDU (2026-08-09).
		   Client modelinin sirasi: … timerstart[10] · timerend[10] ·
		   **upgradefactorspeed[10]** · **upgradefactormoney[10]** ·
		   travelingmercantnextappear …
		   Yani ONCE HIZ, sonra PARA. Kod tam tersini yaziyordu.
		   Belirti (oyuncu bildirdi): tuccardaki uc tekliften **yalniz hiz
		   yukseltmesi bozuk gorunuyor**, para teklifleri dogru — cunku iki dizi
		   ayni uzunlukta olunca kayma degil KARISMA oluyor; para verisi hiz
		   alanina, hiz verisi para alanina dusuyor.
		   Hizalama tuccar blogunun kendisiyle ayni kaynaktan geliyor ve UC
		   bagimsiz noktadan dogrulandi (money→[71], runestotal→[75],
		   yazilmayan [72]/[73]/[76] modelin bosluklariyla ortusuyor). */
		for($b=0;$b<10;$b++) {
			$arenamanager[42+$b] = isset($boost_speed[$b]) ? (int)$boost_speed[$b] : 0; // upgradefactorspeed
			$arenamanager[52+$b] = isset($boost_money[$b]) ? (int)$boost_money[$b] : 0; // upgradefactormoney
		}
		
		$arenamanager[71] = $this->clampArenaClientNumber($current_dollar);
		
		for($b=1;$b<=10;$b++)
		{
			$lv = isset($this->data['arena_manager_'.$b]) ? (int)$this->data['arena_manager_'.$b] : 0;
			$is_locked = ($lv == 0);
			$base_unit_cost = ($is_locked) ? (float)$arena[$b][0] : ArenaHelper::getCost($arena[$b][0], $lv);
			
			$arenamanager[76+$b] = $this->clampArenaClientNumber($base_unit_cost); // 1x
			$arenamanager[86+$b] = $this->clampArenaClientNumber($base_unit_cost * 10);
			$arenamanager[96+$b] = $this->clampArenaClientNumber($base_unit_cost * 25);
			$arenamanager[106+$b] = $this->clampArenaClientNumber($base_unit_cost * 100);
			$arenamanager[116+$b] = $this->clampArenaClientNumber(ArenaHelper::getMaxBuy($arena[$b][0], $lv, $current_dollar));
		}
		
		$arenamanager[75] = $this->clampArenaClientNumber($current_runes);
		// Randomized Merchant Offers (Indices 65-70)
		$merchant_items_raw = isset($this->data['arena_merchant_items']) ? (string)$this->data['arena_merchant_items'] : "0:0,0:0,0:0";
		$merchant_items = explode(',', $merchant_items_raw);
		
		$curr_time = $GLOBALS['CURRTIME'] ?? time();
		$today = (int)date('Ymd', $curr_time);
		$last_purchase = isset($this->data['arena_merchant_last_purchase']) ? (int)$this->data['arena_merchant_last_purchase'] : 0;
		
		// Parse current items to check if they are all empty
		$parsed = [];
		for ($i = 0; $i < 3; $i++) {
			$pair = isset($merchant_items[$i]) ? explode(':', $merchant_items[$i]) : [0, 0];
			$parsed[$i] = [(int)($pair[0] ?? 0), (int)($pair[1] ?? 0)];
		}

		// REGENERATE if format matches empty patterns OR if metadata is missing OR if we have the "0,0,0" bug
		$is_empty = ($merchant_items_raw == "0:0,0:0,0:0" || $merchant_items_raw == "0,0,0,0,0,0" || $merchant_items_raw == "0,0,0" || $merchant_items_raw == "");
		$is_invalid = ($parsed[0][0] == 0 && $parsed[1][0] == 0 && $parsed[2][0] == 0);

		if (($is_empty || $is_invalid) && $last_purchase != $today) {
			/* Teklif havuzu: hiz / para / zaman atlama.
			   (Zaman atlama bir ara KALDIRILMISTI — hatali karardi. Arkadasin
			    CALISAN sunucusunun ekran goruntusu "TIME SKIP / 24 STUNDEN"
			    karosunu duzgun cizdigini gosterdi; sorun tipin varligi degil,
			    `item` alanina yanlis deger yazilmasiydi. Geri kondu.) */
			/* ★ YALNIZ GERCEKTEN SATIN ALINABILIR TEKLIF URETILIR (2026-08-09).
			   Kullanici: *"tum itemlerin duzgunce calisiyor olmasi lazim."*

			   IKI KUSUR VARDI:
			   1. **Sahip olunan yukseltme tekrar teklif ediliyordu.** Satin alma
			      handler'i o durumda `&Error:Already owned` ile REDDEDIYOR — yani
			      karo goruluyor, tiklaniyor, hicbir sey olmuyor. Ustelik gunde tek
			      alim hakki var; oyuncu ucunden birini secmek zorunda kalirken
			      olulerden secmis oluyordu.
			   2. **Zaman atlamada sure uyusmuyordu.** Handler `val 0,1,2` icin
			      1 saat / 24 saat / 7 gun veriyor; arkadasin CALISAN sunucusunun
			      ekraninda ise karo "TIME SKIP / 24 STUNDEN" yaziyor. Hangi item
			      kodunun hangi sureyi cizdigi yalniz BIR noktadan biliniyor, o da
			      24 saat. Ucunu birden uydurmak yerine yalniz DOGRULANMIS olani
			      uretiyoruz; boylece ekranda yazan ile verilen daima ayni.
			      (`$__SKIP_VAL` degistirilmeden once client'ta olculmelidir.) */
			$__SKIP_VAL = 1;   // handler: 1 => 86400 sn = 24 saat  (ekranla dogrulanan tek deger)

			$__ownedSpeed = isset($this->data['arena_boost_speed'])
				? array_map('intval', explode(',', (string) $this->data['arena_boost_speed'])) : [];
			$__ownedMoney = isset($this->data['arena_boost_money'])
				? array_map('intval', explode(',', (string) $this->data['arena_boost_money'])) : [];

			$__havuz = [];
			for ($b = 1; $b <= 10; $b++) {
				if (($__ownedSpeed[$b - 1] ?? 0) < 1) { $__havuz[] = [1, $b]; }
				if (($__ownedMoney[$b - 1] ?? 0) < 1) { $__havuz[] = [2, $b]; }
			}
			// Zaman atlama her zaman alinabilir (sahiplik kavrami yok) → havuzda hep var.
			$__havuz[] = [3, $__SKIP_VAL];

			shuffle($__havuz);
			$new_items = [];
			for ($o = 0; $o < 3; $o++) {
				// Havuz 3'ten kisaysa (neredeyse her sey alinmis) zaman atlamayla doldur.
				$sec = $__havuz[$o] ?? [3, $__SKIP_VAL];
				$new_items[] = $sec[0] . ':' . $sec[1];
				$parsed[$o] = [$sec[0], $sec[1]];
			}
			$merchant_items_raw = implode(',', $new_items);
			$GLOBALS['db']->exec("UPDATE players SET arena_merchant_items = '$merchant_items_raw' WHERE ID = ".$this->data['ID']);
			$this->data['arena_merchant_items'] = $merchant_items_raw;
		}

		/* ★★ TUCCAR BLOGU — CLIENT MODELINDEN HIZALANDI (2026-08-09)
		   ══════════════════════════════════════════════════════════════════════
		   Belirti: ekran KALICI "MERCHANT FINISHED!", beklemek ise yaramiyor,
		   teklifler tiklanamiyor. (Oyuncu Danolexepic bildirdi.)

		   ESKI HAL iki ayri hata tasiyordu:
		     1. `[62]`'ye 1/2 gibi bir DURUM BAYRAGI yaziliyordu — oysa orada
		        ZAMAN DAMGASI olmali. Client onu `nextappear` diye okuyunca
		        "2" = 1970 cikiyor ⇒ "tuccar coktan gelip gitti" ⇒ FINISHED.
		     2. Teklifler ARA ARA yaziliyordu (tip,deger,tip,deger,tip,deger)
		        ama client UC TIP + UC FIYAT olarak GRUPLU bekliyor.

		   Duzen client modelinin property SIRASINDAN cikarildi (idle modeli):
		     … upgradefactormoney[10] · travelingmercantnextappear ·
		       travelingmercantoffervaliduntil · travelingmercantitem[3] ·
		       travelingmercantitemprice[3] · timerlastcollected · money …
		   Hizalama UC BAGIMSIZ noktadan dogrulandi: `money` → [71],
		   `runestotal` → [75], `pricenext1[10]` → [77..86]; ayrica bizim kodun
		   HIC yazmadigi [72], [73], [76] tam olarak modelin `moneytotalgained`,
		   `moneygainedthissession`, `buildingtenboost` alanlarina denk geliyor.

		   ⚠️ `[62]` = "tuccar NE ZAMAN GELECEK". Bugun alisveris yapildiysa
		      YARIN, yapilmadiysa BUGUN (yani "su an burada"). */
		$__sold    = ($last_purchase == $today);
		$__dayStart = (int) strtotime('today', $curr_time);
		$__dayEnd   = (int) strtotime('tomorrow', $curr_time);

		/* ⚠️ TUKENDIGINDE TEKLIF SURESI DE GECMISTE OLMALI.
		   Once `offervaliduntil` kosulsuz YARIN yaziliyordu. Sonuc (oyuncu ekran
		   goruntusu): alisveris yapildiktan sonra `arena_merchant_items` sifirlanip
		   `0:0,0:0,0:0` oluyor ama teklif suresi hala gecerli gorundugu icin client
		   UC BOS KART ciziyordu — beyaz gorsel, bos fiyat plakasi ve cozulemeyen
		   `[IDLE_GAME_ITEM_0]` anahtari (cunku gecerli bina ID'leri 1..10).
		   Dogrusu: tuccar bugunluk gitti ⇒ suresi DOLMUS + yarin gelecek. */
		$arenamanager[62] = $__sold ? $__dayEnd : $__dayStart; // travelingmercantnextappear
		$arenamanager[63] = $__sold ? ($curr_time - 1) : $__dayEnd; // travelingmercantoffervaliduntil

		/* ★ TEKLIFLER: GRUPLU duzen + item = BINA INDEKSI  (2026-08-09)
		   Model: `travelingmercantitem[3]` sonra `travelingmercantitemprice[3]`.
		   ESKI HAL ara-ara yaziyordu (tip,deger,tip,deger,…) ⇒ client'in item
		   dizisine bizim TIP degerlerimiz, price dizisine yine tip/deger karisimi
		   dusuyordu.

		   `item`in NE oldugu dil paketinden KANITLANDI: yalnizca
		   `idle_game_item_1` … `idle_game_item_10` var (Seat · Popcorn stand ·
		   Parking lot · Trap · Drinks · Deadly trap · VIP seat · Snacks ·
		   Straying monsters · Toilet). Yani item = **BINA INDEKSI 1..10**,
		   boost turu DEGIL. Oyuncunun ekranindaki cozulemeyen
		   `[IDLE_GAME_ITEM_0]` da bunun kanitiydi.

		   ⚠️ Boost TURU (hiz/para/atlama) ekrana bu paketten gitmiyor; zaten
		      GEREKMIYOR de: satin alma handler'i turu CLIENT'tan degil
		      `arena_merchant_items` DB alanindan okuyor. Yani gorunum bina + fiyat,
		      teslim ise sunucunun kendi kaydina gore — client'a guvenilen bir yer yok. */
		/* ★ `item` HEM TURU HEM HEDEFI KODLUYOR — modelde ayri bir "tur" alani YOK
		   (73 property tarandi: yalnizca nextappear/offervaliduntil/item/itemprice).

		   Kodlama su iki gozlemden turetildi:
		     · Biz item'a 1..10 (duz bina indeksi) yazdik → client UC KARTI DA
		       "SPEED BOOST" cizdi  ⇒ 1..10 araligi = HIZ yukseltmesi.
		     · Arkadasin CALISAN sunucusunda ayni ekran "MONEY BOOST / SITZPLATZ"
		       (bina 1) ve "SPEED BOOST / POPCORNSTAND" (bina 2) gosteriyor
		       ⇒ para yukseltmesi bina 1 icin 1'den FARKLI bir item degeri olmali.
		   ⇒ Blok duzeni:  1..10 hiz · 11..20 para · 21.. zaman atlama.
		   Alt basliktaki bina adini client `idle_game_item_<bina>` ile ciziyor,
		   yani bina indeksini item'dan kendisi turetiyor.

		   ⚠️ Bu KANIT DEGIL, iki gozlemden turetilmis en tutarli aciklama.
		      Ekranda tur/bina yanlis eslesirse blok siniri (10) veya taban (21)
		      duzeltilecek — ama artik hangi degiskeni oynatacagimiz belli. */
		$__itemCode = static function (int $type, int $val): int {
			if ($type === 1) { return max(1, min(10, $val)); }        // hiz  → 1..10
			if ($type === 2) { return 10 + max(1, min(10, $val)); }   // para → 11..20
			if ($type === 3) { return 21 + max(0, min(2, $val)); }    // atlama → 21..23
			return 0;
		};
		/* Fiyat: arkadasin ekraninda yukseltmeler 8, zaman atlama 1 mantar.
		   ⚠️ Tahsilat handler'i once CLIENT'in gonderdigi fiyati kabul ediyor
		      (`$client_cost`), yani ekranda yazan ile kesilen kendiliginden ayni.
		      Fallback kurali da bununla hizalandi (bkz. req.php `idlemercantbuy`). */
		$__price = static function (int $type): int { return $type === 3 ? 1 : 8; };

		for ($o = 0; $o < 3; $o++) {
			$__t = (int) $parsed[$o][0];
			$__v = (int) $parsed[$o][1];
			$arenamanager[64 + $o] = $__itemCode($__t, $__v);
			$arenamanager[67 + $o] = $__t > 0 ? $__price($__t) : 0;
		}
		
		for($b=0;$b<10;$b++)
		{
			$c = $b+1;
			$arenamanager[22+$b] = isset($this->data['arena_manager_'.$c.'_start']) ? $this->data['arena_manager_'.$c.'_start'] : 0;
			$arenamanager[32+$b] = isset($this->data['arena_manager_'.$c.'_end']) ? $this->data['arena_manager_'.$c.'_end'] : 0;
		}

		for($i=0;$i<150;$i++) if(!isset($arenamanager[$i])) $arenamanager[$i] = 0;

		$string = "1";
		for($i=0;$i<150;$i++) $string .= "/" . $arenamanager[$i];
		return $string;
	}

	public function getPlayerSave() {
		$ret = array_fill(0, 758, 0);
		$calendarToday = (int) Misc::getNow();
		$calendarLastClaim = isset($this->data['calenderNext']) ? (int)$this->data['calenderNext'] : 0;
		$nowTs = (int)($GLOBALS["CURRTIME"] ?? time());
		$calendarLocked = ($calendarToday === $calendarLastClaim);
		// Use a clear "past" timestamp when claim is available so clients can enable pickup immediately.
		$calT = $calendarLocked ? (int)strtotime('tomorrow', $nowTs) : max(0, $nowTs - 60);
		$ret[648] = 65536 * ((int)($this->data['calenderDay'] ?? 0));
		$ret[649] = $calT;

		/* ★ Legendary Dungeon can havuzu — `playersaveDataType.iadungeontries`.
		   Adı "tries" ama client bunu ZAMAN DAMGASI olarak okuyor:
		       canYüzdesi = clamp01((sunucuZamanı − buDeğer) / 86400)
		   Göndermezsek 0 kalır ⇒ 1970 ⇒ yüzde hep %100 ⇒ ölüm/iyileşme ekranı
		   dolu can gösterir ve mantar düğmeleri ölü görünür (D-183). */
		if (function_exists('dotLifeStamp')) {
			global $db;
			$ret[661] = dotLifeStamp($db, (int) $this->data['ID']);
		}
		//player ID
		$ret[0] = 1545570852;
		$ret[1] = $this->data['ID'];
		$ret[2] = $GLOBALS["CURRTIME"];
		$ret[3] = 1311714336;
		$ret[4] = 1126959955;
		//message count
		$ret[5] = 0;
		//exp
		$ret[8] = $this->data['exp'];
		$ret[9] = Player::getExp($this->data['lvl'] - 1);
		//Hourglass count
		//$ret[542] = 3;
		//exptype by Greg
		if($this->data['expType'] == '1')
			$ret[8] *= 1000000000;
		// $SF_STATUS = 45; // 2 quest /1work /0none
		$ret[45] = $this->data['status'];
		$ret[46] = $this->data['status_extra'];
		$ret[47] = $this->data['status_time'];
		//guild bonus
		$ret[461] = self::getGuildBonusNew($this->data['guild'], 'guild_skill_instructor');
		$ret[462] = self::getGuildBonusNew($this->data['guild'], 'guild_skill_treasure');
		$ret[521] = $this->data["noinv"];
		//	if ($this->data['rune_xp'] == 1) {
		//        $expBonus += 0.30;
		//    }
		//    if ($this->data['rune_gold'] == 1) {
		//        $goldBonus += 0.30;
		//    }
		// $SF_QUEST_DURATION_1 = 241;
		$ret[241] = $this->data['quest_dur1'];
		$ret[242] = $this->data['quest_dur2'];
		$ret[243] = $this->data['quest_dur3'];
		// Calculate Location (1-21)
		$ret[229] = ($this->data['quest_exp1'] % 21) + 1;
		$ret[230] = ($this->data['quest_exp2'] % 21) + 1;
		$ret[231] = ($this->data['quest_exp3'] % 21) + 1;

		// Calculate Task Type (1-6)
		$ret[232] = ($this->data['quest_dur1'] % 6) + 1;
		$ret[233] = ($this->data['quest_dur2'] % 6) + 1;
		$ret[234] = ($this->data['quest_dur3'] % 6) + 1;

		// Calculate Monster (Negative 1-163)
		$ret[235] = -((int)($this->data['quest_exp1'] % 163) + 1);
		$ret[236] = -((int)($this->data['quest_exp2'] % 163) + 1);
		$ret[237] = -((int)($this->data['quest_exp3'] % 163) + 1);

		// Etkinlik 22/105 (oyunun KENDİ özelliği): görevlerden biri özel görünüme geçer.
		if (Misc::getEvent()[0] == 22 || Misc::getEvent()[0] == 105) {
			$specialIndex = ($this->data['quest_exp1'] % 3);
			$ret[229 + $specialIndex] = 7;
			$ret[232 + $specialIndex] = 1;
			$ret[235 + $specialIndex] = -139;
		} else {
			// ★ LEGENDARY QUEST (Faz 9 · M1b): etkinlik dışında da, ayarlı bir oranla
			//   görevlerden biri "legendary görev" olur. Görsel işaret AYNI mekanizma —
			//   client'ta ayrı bir "legendary quest" kavramı YOK (dil dosyasında yok),
			//   oyuncu bunu konum 7 + Gray Dragon (139) görünümünden tanır.
			$__legSlot = $this->getLegendaryQuestSlot();
			if ($__legSlot >= 0) {
				$ret[229 + $__legSlot] = 7;
				$ret[232 + $__legSlot] = 1;
				$ret[235 + $__legSlot] = -139;
			}
		}
		// Set max honor by Greg
		if($this->data['honor'] > $this->data['maxhonor']) {
			$this->data['maxhonor'] = $this->data['honor'];
			$sql = "UPDATE players SET maxhonor = '{$this->data['maxhonor']}' WHERE ID = '{$this->data['ID']}'";
			$GLOBALS['db']->exec($sql);
		}
		//quest background - by Greg
		$ret[238] = $this->questBackground($this->data['quest_exp1']);
		$ret[239] = $this->questBackground($this->data['quest_exp2']);
		$ret[240] = $this->questBackground($this->data['quest_exp3']);
		/* Tavern offer values must be the exact final rewards. The old path applied
		   only album/guild/tower here, then additional Premium/Boost/God Mayhem
		   multipliers at payout. At high level those values overflowed the client's
		   signed reward fields and the quest giver disappeared. */
		for($questSlot = 1; $questSlot <= 3; $questSlot++){
			$questReward = $this->getTavernQuestReward($questSlot);
			$ret[279 + $questSlot] = $questReward['exp'];
			$ret[282 + $questSlot] = $questReward['silver'];
		}
		// $SF_QUEST_REWARD_1_TYPE = 244;
		// $SF_QUEST_REWARD_2_TYPE = 256;
		// $SF_QUEST_REWARD_3_TYPE = 268;
		// Quest rewards
		for($i = 0; $i < 3; $i++) {
			if(count($this->questItems[$i]) == 0) {
				continue;
			}
			$item = $this->questItems[$i];
			$base = 244 + ($i * 12);
			$ret[$base] = $item['type'];
			$ret[$base + 1] = $item['item_id'];
			$ret[$base + 2] = $item['dmg_min'];
			$ret[$base + 3] = $item['dmg_max'];
			$ret[$base + 4] = $item['a1'];
			$ret[$base + 5] = $item['a2'];
			$ret[$base + 6] = $item['a3'];
			$ret[$base + 7] = $item['a4'];
			$ret[$base + 8] = $item['a5'];
			$ret[$base + 9] = $item['a6'];
			$ret[$base + 10] = $item['value_silver'];
			$ret[$base + 11] = $item['value_mush'];
		}
		$ret[543] = $this->data['quest_start']; // Quest timer by Jack (blue bar at travel)
		$face = explode(",", $this->data['face']);	
		for($i = 0; $i < 9; $i++)
			$ret[17 + $i] = $face[$i];
		$ret[26] = $this->data['portrait'] * -1;
		$ret[27] = $this->data['race'] + 50 * 65536;
		$ret[28] = $this->data['gender'];
		$ret[28] += $this->data['mirror'] == 13 ? 256 : self::getMirror($this->data['mirror']);
		// Convert timestamp to day-indicator for client
		$isLocked = ($GLOBALS["CURRTIME"] < $this->data['portal_time'] + 82800);
		// OPEN: send Today. LOCKED: send Tomorrow.
		$portalDayIndicator = $isLocked ? date('z', $GLOBALS["CURRTIME"] + 86400) : date('z', $GLOBALS["CURRTIME"]);
		$ret[29] = $this->data['class'] + ($portalDayIndicator * 65536);
		// ══════════════════════════════════════════════════════════════════════════
		// [7] = level (DÜŞÜK 16 bit) + pvpbattlewithexpcount (YÜKSEK 16 bit)
		// ══════════════════════════════════════════════════════════════════════════
		// ★ KANIT (D-78): client'ın playersaveDataType property'lerindeki
		//   [MessageOrder(başlangıçBaytı, bitişBaytı, elemanSayısı)] özniteliği
		//   global-metadata.dat'tan çözüldü (`scratchpad/il2cpp_attrs.php ... order`):
		//        level                  → bayt 28..29  → [7] DÜŞÜK 16
		//        pvpbattlewithexpcount  → bayt 30..31  → [7] YÜKSEK 16
		//   Dizin = floor(başlangıçBaytı / 4). Aynı tablo bu dosyadaki ÇALIŞAN
		//   eşlemelerle bağımsız doğrulandı (exp=8, expnext=9, honor=10, rank=11,
		//   gold=13, coins=14, race=27 düşük, gender=28 bayt0, mirror=28 bayt1,
		//   class=29 düşük, attribut=30-34, hourglascount=542 …).
		//   ⛔ Bu değer AYRI BİR ANAHTARLA gönderilemez; `ownplayersave` anahtarına
		//      bir şey eklemek oyuna girişi bozar (D-69/D-76). Yeri BURASI.
		$__arenaXpFights = 0;
		if (($GLOBALS['arenaSendXpFightCount'] ?? true)) {
			$__arenaDayNow = (int) date('Ymd', (int) ($GLOBALS["CURRTIME"] ?? time()));
			if ((int) ($this->data['arena_xp_fights_day'] ?? 0) === $__arenaDayNow) {
				$__arenaXpFights = (int) ($this->data['arena_xp_fights_today'] ?? 0);
			}
			// Alan i16 (client: i32.load16_s offset=24) → 0..32767 ile sınırla.
			$__arenaXpFights = max(0, min(32767, $__arenaXpFights));
		}
		$ret[7] = ((int) $this->data['lvl'] & 0xFFFF) + ($__arenaXpFights * 65536);
		//portal hp
		if($this->data['portal'] < 50){
			$portalMaxHp = Monster::getPortalMonster($this->data['portal'] + 1)->hp;
			//class rank?? + portal hp percent
			$ret[12] = 0 + round($this->data['portal_hp'] / $portalMaxHp * 100)  * 65536;
		}
		//silver
		$ret[13] = $this->data['silver'];
		//mush
		$ret[14] = $this->data['mush'];
		//shrooms may donate
		$ret[437] = $this->data['mush'];
		//honor
		$ret[10] = $this->data['honor'];
		// Armor by Greg
		$armor = 0;
		foreach($this->equip as $item)
		{
			if ($item->type <= 2 || $item->type >= 8)
				continue;
			$armor += $item->dmg_min;
		}
		$ret[447] = $armor;
		//rank - Greg
		$rank = $GLOBALS['db']->query("SELECT Count(*) as `rank` FROM players WHERE honor > {$this->data['honor']} OR (honor = {$this->data['honor']} AND ID > {$this->data["ID"]})");
		$rank = $rank->fetch(PDO::FETCH_ASSOC)['rank'] + 1;
		$ret[11] = $rank;
		//album + 10 000
		if($this->hasAlbum())
			$ret[438] = 10000 + $this->data['album'];
		$stats = $this->baseStats;
		$equipStats = $this->getEquipStats();
		$ret[30] = $stats['str'];
		$ret[31] = $stats['dex'];
		$ret[32] = $stats['int'];
		$ret[33] = $stats['wit'];
		$ret[34] = $stats['luck'];
		/* ★ Bonus column on the character screen = equipment + percentage bonuses
		   (premium, Mystic `base_stats`). Same numbers the fights use. */
		$__pctExtra = ['str'=>0,'dex'=>0,'int'=>0,'wit'=>0,'luck'=>0];
		if (method_exists($this, 'getTotalStatsBeforePercent')) {
			$__pre = $this->getTotalStatsBeforePercent();
			$__tot = $this->getTotalStats();
			foreach ($__pctExtra as $__k => $__v) $__pctExtra[$__k] = max(0, (int)$__tot[$__k] - (int)$__pre[$__k]);
		}
		$ret[35] = $equipStats['str'] + $__pctExtra['str'];
		$ret[36] = $equipStats['dex'] + $__pctExtra['dex'];
		$ret[37] = $equipStats['int'] + $__pctExtra['int'];
		$ret[38] = $equipStats['wit'] + $__pctExtra['wit'];
		$ret[39] = $equipStats['luck'] + $__pctExtra['luck'];
		$ret[40] = $stats['str'] - 10;
		$ret[41] = $stats['dex'] - 10;
		$ret[42] = $stats['int'] - 10;
		$ret[43] = $stats['wit'] - 10;
		$ret[44] = $stats['luck'] - 10;
		/* ★★ 2026-08-09 — `$item->slot` NEGATIF OLABILIYOR ve BLOKLAR BIRBIRINE TASIYORDU.
		   `Item::__construct` yuvayi `$data['slot'] % 10` ile hesapliyor; DB'de
		   `slot = -1` kalmis bir esyada bu **-1** olur. O zaman:
		         sirt cantasi:  (-1 * 12) + 168 = 156
		         ekipman yuva 9: ( 9 * 12) +  48 = 156     ← AYNI INDEKS
		   Yani cantadaki bozuk bir satir, karakter ekranindaki 9. EKIPMAN
		   YUVASINA (yan-el / sinif yetenegi) ciziliyordu. Druid oyuncuda bu yuva
		   maskeyi gosterir; oraya rastgele bir esya oturuyor, gercekte takili
		   olmadigi icin cikarilamiyor ve `playerSave` her istekte gittigi icin
		   "her tikladigimda geri geliyor" oluyordu. Bildirilen bug tam olarak bu.
		   ⇒ Her iki dongude de yuva araligi DOGRULANIYOR; disarida kalan satir
		     hic yazilmaz (veri silinmez, sadece cizilmez). Kalici temizlik icin
		     bkz. `repairOrphanItemSlots()`. */
		//backpack 168
		foreach($this->backpack as $item){
			if($item->slot < 0 || $item->slot >= self::BACKPACK_SLOTS) continue;
			$save = $item->getSave();
			$slot = ($item->slot * 12) + 168;
			for($i = 0; $i < 12; $i++){
				$ret[$slot + $i] = $save[$i];
			}
		}
		//equip 48
		foreach($this->equip as $item){
			if($item->slot < 0 || $item->slot > 9) continue;
			$save = $item->getSave();
			$slot = ($item->slot * 12) + 48;
			for($i = 0; $i < 12; $i++){
				$ret[$slot + $i] = $save[$i];
			}
		}
		//dmg min max, clients counts shit
		if($weapon = $this->getWeapon()){
			$ret[448] = $weapon->raw['dmg_min'];
			$ret[449] = $weapon->raw['dmg_max'];
		}else{
			$ret[448] = 1;
			$ret[449] = 2;
		}
		//shops
		foreach($this->shops as $item){
			$save = $item->getSave();
			$slot = ($item->slot * 12) + 288;
			//360 is what?? skip
			if($slot >= 360)
				$slot++;
			for($i = 0; $i < 12; $i++){
				$ret[$slot + $i] = $save[$i];
			}
		}
		//dungeon end time
		$ret[459] = $this->data['dungeon_time'];
		//ARENA END TIME 460
		$ret[460] = $this->data['arena_time'];
		//thirst
		$ret[456] = $this->data['thirst'];
		$ret[457] = $this->data['beers'];
		//potions
		for($i = 1; $i <= 3; $i++){
            if($this->data['potion_dur'.$i] > $GLOBALS["CURRTIME"]){
                $ret[492 + $i] = $this->data['potion_type'.$i];
                $ret[495 + $i] = $this->data['potion_dur'.$i];
                // Potions fix by Jack
                if($this->data['potion_type'.$i] <= 5){
                    $ret[498 + $i] = 10;
                }else if ($this->data['potion_type'.$i] > 5 && $this->data['potion_type'.$i] <= 10){
                    $ret[498 + $i] = 15;
                }else if ($this->data['potion_type'.$i] > 10 && $this->data['potion_type'.$i] <= 15){
                    $ret[498 + $i] = 25;
                }else if ($this->data['potion_type'.$i] > 15 && $this->data['potion_type'.$i] <= 16){
                    $ret[498 + $i] = 35;
                }
                if($this->data['potion_type'.$i] < 16){
                    $stat = ($ret[492 + $i] - 1) % 5;
                    //$ret[35 + $stat] += ceil(($ret[30 + $stat] + $ret[35 + $stat]) * 0.25) + 1;
                    $ret[35 + $stat] += ceil(($ret[30 + $stat] + $ret[35 + $stat]) * $ret[498 + $i] / 100) + 1;
                }
            }else{
                $sql = "UPDATE players SET " . 'potion_type' . $i . "='0' WHERE ID='{$this->data['ID']}'";
                $GLOBALS['db']->exec($sql);
            }
        }
		$ret[287] = $GLOBALS["CURRTIME"] - (3600 * 24 * 3);
		//mount
		if($this->data['mount_time'] > $GLOBALS["CURRTIME"] && $this->data['mount'] > 0){
			$ret[286] = $this->data['mount'];
			$ret[451] = $this->data['mount_time'];
			$mountMultiplier = [0.9, 0.8, 0.7, 0.5][$this->data['mount'] - 1];
			//adjust quest duration
			$ret[241] = ceil($this->data['quest_dur1'] * $mountMultiplier);
			$ret[242] = ceil($this->data['quest_dur2'] * $mountMultiplier);
			$ret[243] = ceil($this->data['quest_dur3'] * $mountMultiplier);
		}
		for($i = 0; $i < 12; $i++)
			$ret[524 + $i] = $this->data['b'.$i];

		#$ret[493] = 9;
		/* fortress backpack size
		   ⚠️ HAM `b9` DEGIL, `getFortressBackpackSize()`. Ikisi ayni sayiyi
		   soylemek ZORUNDA: istemci yuva sayisini bu alandan okuyor, veriyi ise
		   `fortresschest.item(N)` paketinden. N kirpilip bu alan kirpilmayinca
		   (Hazine Odasi 45'e cikarilinca oldu: 516=39 iken paket 30 tasiyordu)
		   istemci uyusmazligi yutup sandigi HIC BUYUTMUYOR. */
		$ret[516] = $this->getFortressBackpackSize();
		// ⚠️ BURADA `include_once 'settings.php'` VARDI ve ÇALIŞMIYORDU:
		// settings.php req.php'nin başında zaten yüklendiği için `_once` hiçbir şey
		// yapmıyor, dolayısıyla $currEvent bu metodun kapsamına HİÇ girmiyordu →
		// her oyun isteğinde "Undefined variable $currEvent" (log/error.log dolduruyordu).
		// settings.php global kapsamda yüklendiği için doğrusu $GLOBALS üzerinden okumak.
		// `$currEvent` çalışma zamanında da değişebiliyor (req.php:10303 event rotasyonu).
		$currEvent = (int) ($GLOBALS['currEvent'] ?? 0);
		/* ★ ZAR HAKKI (650 = nextfreediceroll, 651 = dicerolltoday, 2026-08-09)
		   Alan sırası istemci modelinden okundu (global-metadata.dat):
		       ... nextcalenderdate → nextfreediceroll → dicerolltoday → lastdicerolldate ...
		   İstemci bu alanı KALAN HAK olarak kullanıyor: ekrana `max - deger` yazıyor
		   ve deger 0 olunca paneli kendi kapatıp `dice_limit_title/_text`
		   ("Enough for today! / You've played enough dice today.") çiziyor.
		   Yani "hakkın bitti" ekranını tetikleyen tek şey BURASI — sunucudan hata
		   metni göndermek o ekranı çizdirmez, ayrı bir hata kutusu açar.

		   İKİ HATA DÜZELTİLDİ:
		   1) `$currEvent == 22 || $currEvent == 105` — Lucky Day HAM SAYI listesiydi.
		      `currSpecialSub` bir BİT MASKESİ; listede olmayan Lucky Day varyantlarında
		      sunucu 20 hak veriyor ama sayaç 10 üzerinden hesaplanıyordu.
		   2) `abs()` — sayaç taşarsa geri sarıyordu: dice=11 iken abs(11-10)=1,
		      yani "hakkın bitti" yerine "1 hak var" görünüyordu (kullanıcı bunu
		      10/10 sonrası 9/10 olarak bildirdi). Taşma artık 0'a sabitleniyor. */
		$maxDiceRolls = (function_exists('sf_event_on') && sf_event_on('luckyday')) ? 20 : 10;
		$ret[651] = max(0, $maxDiceRolls - (int) $this->data['dice']);
		$ret[650] = strtotime($this->data['dice_time']);
		//hourglass by Jack
		$ret[542] = $this->data['hourglass'];
		//required lvl for upgrades (Soldier, Archer, Mage)
		$indices = [1, 3, 2];
		foreach($indices as $idx => $i)
			$ret[588 + $idx] = $this->data["ul$i"] - 1;
		//stone & wood
		$ret[544] = $this->data['wood'];
		$ret[545] = $this->data['stone'];
		/* ★ EGITIMI BITEN BIRLIKLERI ORDUYA KAT — bu cagri OLMADAN kuyruk hic
		   bosalmiyordu (bkz. fortressFinishUnits). Birlik sayilari asagida
		   paketleniyor, dolayisiyla settlement TAM BURADA yapilmali. */
		$this->fortressFinishUnits();
		//army -> warrior, archer, mage (Standard SF: u1, u2, u3)
		// We swap internal u2 (Mage) and u3 (Archer) to match client expectation
		$ret[547] = $this->data['u1'] + $this->data['u3'] * 65536; // Soldier + Archer
		$ret[548] = $this->data['u2'] + 65536 * $this->data['ut1']; // Mage + Soldier Train
		$ret[549] = $this->data['ut3'] + 65536 * $this->data['ut2']; // Archer Train + Mage Train
		// Swap training times to match unit swap (Unit 1, 2=Archer, 3=Mage)
		// Indices: 550 = Unit1, 551 = Unit2, 552 = Unit3
		// End Indices: 553 = Unit1, 554 = Unit2, 555 = Unit3
		$times = [1 => $this->data['uttime1'], 2 => $this->data['uttime3'], 3 => $this->data['uttime2']];
		$counts = [1 => $this->data['ut1'], 2 => $this->data['ut3'], 3 => $this->data['ut2']];
		for($i = 1; $i <= 3; $i++){
			$ret[549 + $i] = $counts[$i] > 0 ? $times[$i] : 0;
			$ret[552 + $i] = $counts[$i] > 0 ? ($times[$i] + $counts[$i] * self::UNIT_TRAIN_SECONDS) : 0;
		}
		// // ----fortressunitsbuildstarttime(3)
		// $ret[550] = $this->data['uttime1'];
		// $ret[551] = $this->data['uttime2'];
		// $ret[552] = $this->data['uttime3'];
		// // ----fortressunitsbuildfinishtime(3)
		// $ret[553] = $this->data['uttime1'];
		// $ret[554] = $this->data['uttime2'];
		// $ret[555] = $this->data['uttime3'];
		//UNITS BUILD = floor(time elapsed / build time), then modulo to get current progress
		//max resources in buildings
		$ret[565] = Fortress::getMaxResources(1, $this->data['b2']);
		$ret[566] = Fortress::getMaxResources(2, $this->data['b3']);
		$ret[567] = Fortress::getMaxResources(3, $this->data['b5'], $this->data['lvl']);
		//max resources globaly
		$ret[568] = Fortress::getGlobalMaxResources(1, $this->data['b0']);
		$ret[569] = Fortress::getGlobalMaxResources(2, $this->data['b0']);
		/* budowanie — insaat kuyrugu: [571]=bina id (b<n>+1) · [572]=bitis · [573]=baslangic
		   ⚠️ UCU DE TUTARLI OLMALI. Eskiden uc alan DB'den oldugu gibi yaziliyordu;
		   satirda yarim kalmis bir durum varsa (ornegin `build_id = 0` ama
		   `build_end` gelecekte, ya da tersi) client sehir ekranindaki KALE
		   IKONUNUN uzerine hayalet bir geri sayim ciziyordu — kalesi hic
		   olmayan oyuncuda bile. Uclusu birden gecerli degilse hepsi 0 gider. */
		$__bId    = (int)($this->data['build_id'] ?? 0);
		$__bEnd   = (int)($this->data['build_end'] ?? 0);
		$__bStart = (int)($this->data['build_start'] ?? 0);
		$__buildValid = ($__bId > 0 && $__bEnd > 0 && $__bEnd > $__bStart);
		$ret[571] = $__buildValid ? $__bId : 0;
		$ret[572] = $__buildValid ? $__bEnd : 0;
		$ret[573] = $__buildValid ? $__bStart : 0;
		//resources per hour
		$ret[574] = Fortress::getResourcesPerHour(1, $this->data['b2']);
		$ret[575] = Fortress::getResourcesPerHour(2, $this->data['b3']);
		$ret[576] = Fortress::getResourcesPerHour(3, $this->data['b5']);
		//last gather time
		$ret[577] = max($this->data['gather1'], $this->data['gather2'], $this->data['gather3']);
		//current resources in buildings -> wood, stone, exp, works together with 577
		//count resources gathered since ret[577]
		$ret[562] = floor(($ret[577] - $this->data['gather1']) * (Fortress::getResourcesPerHour(1, $this->data['b2']) / 3600));
		$ret[563] = floor(($ret[577] - $this->data['gather2']) * (Fortress::getResourcesPerHour(2, $this->data['b3']) / 3600));
		$ret[564] = floor(($ret[577] - $this->data['gather3']) * (Fortress::getResourcesPerHour(3, $this->data['b5']) / 3600));
		// $ret[562] = floor(( $this->data['gather1'] - $ret[577] ) * (Fortress::getResourcesPerHour(1, $this->data['b2']) / 3600));
		// $ret[563] = floor(( $this->data['gather2'] - $ret[577] ) * (Fortress::getResourcesPerHour(2, $this->data['b3']) / 3600));
		// $ret[564] = floor(( $this->data['gather3'] - $ret[577] ) * (Fortress::getResourcesPerHour(3, $this->data['b5']) / 3600));
		// Wheel of fortune by Greg
		$wof = self::getWheelData($this->data['ID']);
		$ret[579] = $wof[0];
		$ret[580] = $wof[1];
		// Wheel type
		$ret[476] = $this->data['wheel'];
		// Golden frame
		$ret[444] = 32 * $this->data['gframe'];
		/* kopanie klejnotow — mucevher aramasi: [594]=13 (bina) · [595]=bitis · [596]=baslangic
		   `dig_end` de sart: yalniz `dig_start > 0` bakmak, yarim kalmis satirda
		   bitisi 0 olan bir "arama" gonderip ayni hayalet sayaci uretiyordu. */
		if((int)($this->data['dig_start'] ?? 0) > 0 && (int)($this->data['dig_end'] ?? 0) > (int)$this->data['dig_start']){
			$ret[594] = 13;
			$ret[595] = (int)$this->data['dig_end'];
			$ret[596] = (int)$this->data['dig_start'];
		}
		$ret[578] = $this->data['luckycoin']; // Wheel coin by Jack
		//email valid
		$ret[463] = 1;
		//dafuq is this
		if($this->data['class'] == 8 )
		{
			$ret[653] = 2; // Force druid mask type 2
		}
		if($this->data['class'] == 9)
		{
			$ret[701] = $this->data['mask_type'];
		}
		// $ret[464] = 1;
		//witch cost
		$ret[519] = $this->fortressRerollPrice();
		//portal lvls and bonuses | (portal * 256 + guild_portal) * 65536
		// $portal = is_numeric($this->data['guild_portal']) ? $this->data['guild_portal'] : 0;
		$ret[445] = (((int)$this->data['portal']) * 256 + (int)$this->data['guild_portal']) * 65536;
		//guild and rank
		$ret[435] = $this->data['guild'];
		if($this->data['guild'] > 0)
			$ret[436] = $this->data['guild_rank'];
		//questrerolltime
		// $ret[228] = 1435802478;
		//new messags temp 
		$ret[434] = isset($this->data['new_msg']) ? $this->data['new_msg'] : 0;
		//guild attacks
		$ret[508] = $this->data['guild_fight'];
		$ret[509] = $this->data['event_trigger_count'];
		//tutorial skip
		//$ret[597] = 16777215;
		$ret[597] = $this->data['tutorial'];
		if($this->data['tutorial'] == -1 || !$GLOBALS['tutorial']) { // No wasting space - Jack
			/* ⚠️ MASKE GENISLETILDI: 16777215 → 2147483647  (D-146)
			   16777215 = 0xFFFFFF = yalnizca **ilk 24 bit**. Her bit bir ipucunu
			   "gosterme" olarak isaretliyor. Istemci 15.200'de ipucu sayisi 24'u
			   astigi icin ust bitler 0 kaliyordu ve o ipuclari KAPANMIYORDU —
			   kullanicinin bildirdigi Stable (binek) uyarisi bunlardan biri:
			   "Don't show again" isaretlense bile her aciliste geri geliyordu.

			   2147483647 = 0x7FFFFFFF = 31 bitin hepsi. Isaretli int32'nin en
			   buyuk pozitif degeri; `-1` KULLANILMADI cunku kod `-1`i AYRI bir
			   anlamda ("ayarlanmamis") kullaniyor (bkz. yukaridaki kosul ve
			   req.php'deki `tutorial != -1` kontrolleri) — karistirmamak icin.

			   ⛔⛔ D-146 EKSIK KALMISTI (2026-08-16): 0x7FFFFFFF'te **32. BIT (0x80000000)
			   BOS**. Istemci `Tutorial_ReturnUncompletedTutorial` icinde TAM O BITI
			   test ediyor — wasm sabiti `i32.const -2147483648` (= 0x80000000).
			   Bit 0 kaldigi icin o ipucu "tamamlanmadi" sayiliyor ve
			   `ShowTutorialAction_CanShowTutorial` → true donuyordu:
			   **sinif bilgi popup'i profile her girildiginde kendiliginden aciliyordu**
			   (kullanici bildirdi: Bard/Battlemage/Druid).

			   ⇒ Artik **-1** gonderiliyor = tel uzerinde 0xFFFFFFFF = 32 bitin HEPSI.
			   ⚠️ Bu YALNIZ PAKET degeri; `players.tutorial` kolonu ve
			      req.php'deki `!= -1` kontrolleri DEGISMEDI, karisiklik yok.
			   ⚠️ Istemci alani (`tutorialstatus`, playerSave 597) 4 bayt INT32;
			      `-1` dogru "hepsi set" gosterimi. `4294967295` gonderilemez, tasar. */
			$ret[597] = -1;
		}
		//hall of knights
		$ret[598] = $this->data['hok'];
		//arena enemies
		$ret[599] = $this->data['arena_nme1'];
		$ret[600] = $this->data['arena_nme2'];
		$ret[601] = $this->data['arena_nme3'];
		//REROLL TIME FOR ARENA, client calls for reroll
		$ret[602] = 1956232814;
		//WC
		$ret[491] = $this->data['wcaura'];
		$ret[492] = $this->data['wcexp'];
		$ret[515] = Account::getWcRequiredExp($this->data['wcaura']);
		if (
			(int)$this->data['guild'] > 0 &&
			function_exists('ensureGuildPetSchema') &&
			function_exists('sf_get_or_initialize_guild_pet') &&
			function_exists('sf_normalize_guild_hydra_player_cooldown')
		) {
			$now = (int)($GLOBALS["CURRTIME"] ?? time());
			$guild = new Guild((int)$this->data['guild']);
			$guildState = sf_get_or_initialize_guild_pet($GLOBALS['db'], (int)$this->data['guild']);
			$playerHydraData = $this->data;
			$cooldown = sf_normalize_guild_hydra_player_cooldown($GLOBALS['db'], $playerHydraData, $now, false);
			$battleCount = (int)($cooldown['battleCount'] ?? 0);
			$secondsLeft = (int)($cooldown['secondsLeft'] ?? 0);
			$battleCountDisplay = ($secondsLeft > 0) ? max(1, $battleCount) : 0;
			$battlesLeft = ($battleCountDisplay > 0) ? 0 : 1;
			$nextFree = (int)($cooldown['nextFree'] ?? 0);

			$guildPetId = (int)($guildState['grouppetid'] ?? 0);
			$guildPetLvl = (int)($guildState['grouppetlevel'] ?? 0);
			$groupSkillPet = max(0, min(500, (int)($guild->skill['guild_skill_pet'] ?? 0)));
			$effectiveClientPetLevel = $groupSkillPet;
			if ($guildPetId > 0 && $guildPetLvl >= 100) {
				$effectiveClientPetLevel = max($effectiveClientPetLevel, $guildPetLvl);
			}
			$effectiveOwnPetLevel = max(0, (int)($this->data['skill_pet'] ?? 0));
			if ($guildPetId > 0 && $guildPetLvl >= 100) {
				$effectiveOwnPetLevel = max($effectiveOwnPetLevel, $effectiveClientPetLevel);
			}

			// Some clients read the member's own guild skill values from this extended
			// playerSave block. Upgrade prices are sent separately via `groupskillprice`,
			// otherwise the instructor skill is rendered as "300" on fresh guilds.
			// ★ KANIT: çalışan bir sunucudan (Pandora SF) alınan HAR'da GroupSkillIncrease
			//   yanıtı delta olarak geldi:  &#ownplayersave.playerSave:624/1/13/360/14/4999/16/1
			//   Instructor yükseltilmişti → playerSave[624] = kendi Instructor skill'i.
			//   620/621/622 ESKİ TAHMİNDİ ve yanlıştı (o yüzden ekranda hep 0 görünüyordu).
			//   623 (treasure) ve 629 (pet) metadata alan sırasından türetildi:
			//   _groupskillgold, _groupskillexp yan yana; _groupskillpet 5 alan sonra.
			$ret[620] = 0;
			$ret[621] = 0;
			$ret[622] = 0;
			$ret[623] = (int)($this->data['skill_treasure'] ?? 0);   // _groupskillgold  (türetildi)
			$ret[624] = (int)($this->data['skill_instructor'] ?? 0); // _groupskillexp   (KANITLI)
			$ret[625] = 0;
			$ret[626] = $effectiveOwnPetLevel;
			/* ⚠️ D-159 GERI ALINDI: burasi "Fights today" sayacinin kaynagi DEGIL.
			   Kanit: indeks probunda 627'ye **627** yazildi, ekran yine "0/1"
			   gosterdi. Kaynak olsaydi "627/1" gorunurdu. Sayaci besleyen alan
			   HENUZ BULUNMADI — bkz. DECISIONS D-159. */
			$ret[627] = $battlesLeft;
			/* ⛔ D-157: BURASI HYDRA "FIGHT" DUGMESINI KILITLIYORDU.
			   `playerSave[628]` = istemcideki **NextFreePetBattle**. Cooldown YOKKEN
			   `$nextFree` **0** oluyordu ve istemci 0'i "hak dolmadi/ayarlanmadi"
			   sayip dugmeyi KAPALI birakiyordu — ekranda "Fights today: 1/1" ve
			   "+" ile UCRETLI dovus teklifi (10.000 altin / 10 mantar) cikiyordu.

			   KANIT (ikili arama, oyun ici olcum — tahmin DEGIL):
			     [620,643] -> ACIK · [632,643] -> KAPALI · [626,631] -> ACIK
			     [626,628] -> ACIK · **[628,628] tek basina -> ACIK**
			   ⇒ 628 tek basina yeterli. Prob 628 yaziyordu (=1970, GECMIS bir an)
			     ve dugme aciliyordu ⇒ istemci "gecmis bir zaman damgasi" bekliyor.

			   ⚠️ Cooldown VARKEN `$nextFree` gercek gelecek zamandir — DEGISTIRILMEZ.
			      Yalniz 0 durumu, gecmiste bir ana cevriliyor.
			   ⚠️ Sunucunun cooldown yazmasi ZATEN DOGRUYDU (olculdu:
			      grouppetbattlecount=1, nextfreegrouppetbattledate dolu). Sorun
			      yalniz bu alanin istemciye 0 gitmesiydi. */
			/* ⚠️ D-161: `[628]` HEM dugmeyi HEM sayaci besliyor gorunuyor.
			     [628] = 0        -> sayac 1/1 DOGRU, ama FIGHT KAPALI (kullanilamaz)
			     [628] = gecmis   -> FIGHT ACIK, ama sayac hep 0/1
			     [628] = gelecek  -> FIGHT kapali, sayac 0/1 (dovus sonrasi: dogru)
			   Ikisini tek alanla birden dogru yapmak MUMKUN GORUNMUYOR.
			   Asagidaki anahtar iki davranisi karsilastirmak icin:
			     true  = D-157 (dugme calisir, sayac 0/1'de takili)
			     false = orijinal (sayac dogru, dugme kapali)
			   `.claude/local/settings.local.php` icinden ayarlanir. */
			$__hydraBtnFix = $GLOBALS['hydraEnableFightButton'] ?? true;
			$ret[628] = ($nextFree > 0) ? $nextFree : ($__hydraBtnFix ? ($now - 1) : 0);
			$ret[629] = (int)($this->data['skill_pet'] ?? 0);        // _groupskillpet   (türetildi)
			/* ⛔ D-163: 630 SABIT 0 yaziliyordu — sayacin hep "0/1" gostermesinin
			   sebebi bu olabilir.
			   CIPA: `playerSave[629] = "Pet level"` OYUN ICI KANITLANDI (indeks
			   probunda ekranda 629 cikti, uc bagimsiz turda). Istemcinin ozellik
			   sirasi ARDISIK:
			       OwnPetLevel · GuildPetBattlesLeft · NextFreePetBattle · LastFightXP
			   ⇒ 629 = OwnPetLevel ise 630 = GuildPetBattlesLeft, 631 = NextFreePetBattle.
			   Onceki denemeler 627/628'i hedefliyordu; cipa yanlis yerdeydi. */
			/* ⚠️ D-163 DENENDI, SAYACI DUZELTMEDI. 630 sabit 0 yerine
			   `$battlesLeft` yaziliyor (anlamsal olarak dogru ve zararsiz),
			   ama ekrandaki "Fights today" bundan BESLENMIYOR.
			   631 `guild_fight`e GERI ALINDI — degistirmek fortress gosterimini
			   riske atiyordu ve sayaca faydasi olmadi. */
			$ret[630] = $battlesLeft;
			$ret[631] = (int)($this->data['guild_fight'] ?? 0);
			// ★ 632 = holyGrail (KANIT: .claude/sfgameold/sf/account.php:670 — aynı dosyada
			//   623/624'ü de doğru yazıyor ve o ikisi Pandora HAR'ıyla bağımsız doğrulandı).
			//   Buraya event_trigger_count yazılıyordu → client oyuncunun Holy Grail'i
			//   olduğunu HİÇ öğrenemiyordu (Bugs.txt "Holy Grail failing to trigger").
			$ret[632] = (int)($this->data['holyGrail'] ?? 0);
			$ret[633] = 0;
			$ret[634] = 0;
			$ret[635] = ($guildPetId > 0) ? 1 : 0;
			$ret[636] = $nextFree;
			$ret[637] = $secondsLeft;
			$ret[638] = ($guildPetId > 0 && $battlesLeft > 0) ? 1 : 0;
			$ret[639] = ($guildPetId > 0 && $battlesLeft > 0) ? 1 : 0;
			$ret[640] = 0;
			$ret[641] = (int)($this->data['wheel'] ?? 0);
			$ret[642] = (int)($this->data['spent_mush_guild'] ?? 0);
			$ret[643] = 0;
		}
		/* ★★ HAYALET KALE SAYACI (2026-08-09) — asil kaynak BURASIYMIS.
		   ESKI HAL:  $ret[586] = strtotime("tomorrow");
		   Yani "kale rakibi ne zaman yenilenecek" alanina, DB'deki gercek deger
		   yerine HER OYUNCUYA SABIT "yarin gece yarisi" gonderiliyordu. Client
		   bunu sehir menusundeki KALE BUTONUNUN uzerinde geri sayim olarak
		   ciziyor — kalesi hic olmayan oyuncuda bile. Bildirilen ekran goruntusu
		   (10:16:31) saat 13:43'te gece yarisina kalan sureyle birebir tutuyor.
		   `fortress.enemytime` kolonu ise HICBIR YERDE YAZILMIYOR (yalniz hesap
		   silinirken 0'lanıyor) — yani bu bekleme suresi hic uygulanmamis.
		   YENI HAL: gercek deger okunuyor; kalesi yoksa ya da gecerli bir bekleme
		   yoksa 0 gider ⇒ sayac cizilmez. Ileride ozellik gercekten yazilirsa
		   kolonu doldurmak yeterli, burasi kendiliginden dogru calisir. */
		$__hasFortress = ((int) ($this->data['b0'] ?? 0) > 0);
		$__enemyTime = (int) ($this->data['enemytime'] ?? 0);
		$ret[586] = ($__hasFortress && $__enemyTime > $GLOBALS["CURRTIME"]) ? $__enemyTime : 0;
		// fortress enemy id
		$ret[587] = $__hasFortress ? (int) ($this->data['enemyid'] ?? 0) : 0;
		$holyGrailIndex = ((int)$this->data['guild'] > 0) ? 644 : 632;
		$ret[$holyGrailIndex] = (int)($this->data['holyGrail'] ?? 0);

		// Own fortress protection timers (Unix Timestamp).
		$ownShield = array_key_exists('shield_until', $this->data) ? (int)$this->data['shield_until'] : 0;
		$ownShieldHalf = ($ownShield > 0) ? ($ownShield + 3600) : 0;
		$ret[591] = $ownShield; // fortressprotectiontimerfull
		$ret[592] = $ownShieldHalf; // fortressprotectiontimerhalf

		// Building idlesave string
		$ret[] = "&idle.idlesave:" . $this->getIdleSave();
		
		/* ═══ GIZLI DEPO (Secret Storage) — INDEKSLER OYUN ICINDE OLCULDU ═══
		   600..757 arasindaki bos alanlara kendi indeksi yazilip Gizli Depo
		   ekrani acildi; ekranda **odun 697 · tas 699** gorundu ve iki bar da
		   TAM DOLU cizildi ⇒ limitler bir sonraki alanlar:
		       697 = fortresssafewood        698 = fortresssafewoodlimit
		       699 = fortresssafestone       700 = fortresssafestonelimit
		   (Bar'in dolu gorunmesi 697/698 oranindan; limit alanlari da boylece
		    dogrulanmis oldu — tek olcumle dordu birden cikti.)
		   ⚠️ Tip uye adi sirasindan TURETILMEDI; D-191 EK-3'te o yolun tel
		      duzenini vermedigi pahali ogrenilmisti. */
		$__sdB0    = (int) ($this->data['b0'] ?? 0);
		$ret[697]  = (int) ($this->data['safe_wood'] ?? 0);
		$ret[698]  = Fortress::getSafeDepotLimit(1, $__sdB0);
		$ret[699]  = (int) ($this->data['safe_stone'] ?? 0);
		$ret[700]  = Fortress::getSafeDepotLimit(2, $__sdB0);

		// DQ_PACKET_MAPPING_VER_2
		$ret[611] = (int)$this->data['dq_type'];
		$ret[612] = (int)$this->data['dq_outof'];
		$ret[613] = (int)$this->data['dq_current'];
		$ret[614] = (int)$this->data['dq_reward'];
		
		return join("/", $ret);

	}
	/**
	 * `owntower.towerSave` — SABIT 476 alan.
	 *
	 * ══════════════════════════════════════════════════════════════════════════
	 * ★ D-96 — LURE'UN GERCEK KOK NEDENI BURASIYDI
	 * ══════════════════════════════════════════════════════════════════════════
	 * Client `towersaveDataType` (metadata idx 3697) alanlarini KONUMLA okur;
	 * `[MessageOrder]` ozniteliklerinden cozulen kesin duzen:
	 *     0        playerid
	 *     1        fileoffset
	 *     2        towerlevel
	 *     3..446   companion            ← 3 refakatci x 148 slot = **444 SLOT**
	 *     447      lasttrydate
	 *     448..457 underworldbuildinglevel[10]
	 *     458..471 souls / gold / timestamp / enemylevel
	 *     472      **underworldbattlestoday**  ← "Lured today" SAYACI
	 *     473..475 adventure (time machine)
	 *
	 * `Underworld::getSave()` tam 29 alan uretir ve **447'den baslamak uzere**
	 * tasarlanmistir (getSave[25] → 472 = lured). Ama eski kod companion blogunu
	 * yalnizca `$this->copycats` VARSA yaziyordu; refakatci yoksa blok hic
	 * olusmuyor ve underworld verisi **idx 3'ten** basliyordu. Ustelik
	 * `$ret[146] = ...` gibi atamalar dizide BOSLUK birakiyor; `implode` bunlari
	 * sona ekleyerek diziyi busbutun kaydiriyordu.
	 * ⇒ Canli: orijinal sunucu **476** alan gonderiyor, biz **41** gonderiyorduk.
	 *   Client'in okudugu TUM underworld alanlari (447+) hic gelmiyordu:
	 *   lure sayaci hep eski degerde kaliyor, ruhlar guncellenmiyordu — kullanicinin
	 *   "0/3 degismiyor, ruh ancak cikip girince geliyor" belirtisinin ta kendisi.
	 *
	 * ⚠️ Underworld BIRIM seviyeleri bilerek companion slotlarinda tasinir
	 *    (146/148/149 · 294/296/297 · 442/444/445) — client onlari oradan okur.
	 */
	public const TOWERSAVE_FIELDS      = 476;
	public const TOWERSAVE_COMPANION_0 = 3;    // companion blogunun ilk indeksi
	public const TOWERSAVE_UNDERWORLD_0 = 447; // underworld blogunun ilk indeksi

	public function getTowerSave($underworld = null) {
		if ($underworld === null) {
			$underworld = new Underworld($this->data["ID"]);
		}

		// Sabit uzunlukta, boslukSUZ dizi — kaymayi yapisal olarak imkansiz kilar.
		$ret = array_fill(0, self::TOWERSAVE_FIELDS, 0);

		$ret[0] = (int) $this->data['ID'];
		$ret[1] = 0;
		$ret[2] = (int) $this->data['tower'];

		// idx 3..446 — refakatciler (yoksa sifir kalir, blok yine de AYRILIR)
		$o = self::TOWERSAVE_COMPANION_0;
		foreach ($this->copycats as $copycat) {
			foreach (explode("/", $copycat->getSave()) as $v) {
				if ($o >= self::TOWERSAVE_UNDERWORLD_0) { break 2; }
				$ret[$o++] = $v;
			}
		}

		// Underworld birim seviyeleri — MUTLAK indeksler (client boyle okur)
		if ($underworld->haveIt) {
			$unit = $underworld->getUnitSave();
			$ret[146] = $unit[0];
			$ret[149] = $unit[1];
			$ret[148] = $unit[2];
			$ret[294] = $unit[3];
			$ret[297] = $unit[4];
			$ret[296] = $unit[5];
			$ret[442] = $unit[6];
			$ret[445] = $unit[7];
			$ret[444] = $unit[8];
		}

		// idx 447..475 — underworld durumu (29 alan)
		foreach (explode("/", $underworld->getSave()) as $i => $v) {
			$slot = self::TOWERSAVE_UNDERWORLD_0 + $i;
			if ($slot >= self::TOWERSAVE_FIELDS) { break; }
			$ret[$slot] = $v;
		}

		return implode("/", $ret);
	}
	public static function getAllHok($gid) {
		// Getting all hall of knights level by Greg
		$qry = $GLOBALS['db']->prepare("SELECT players.ID, fortress.hok FROM players LEFT JOIN fortress ON players.ID = fortress.owner WHERE players.guild = '$gid'");
		$qry->execute();
		$all = 0;
		while($row = $qry->fetch(PDO::FETCH_ASSOC)) {
			$all += (int) $row['hok']; // ★ 2026-12: a member without a fortress row ('' value) no longer crashes
		}
		return $all;
	}
	public function getFortressPriceSave(){
		$ret = [];
		//upgrade prices, dig for gems price last
		//time/gold/wood/stone
		for($i = 0; $i < 12; $i++)
			foreach(Fortress::getUpgradePrice($i, $this->data['b'.$i], $this->data['b1']) as $s)
				$ret[] = $s;
		// for($i = 0; $i < 12; $i++){
		// 	$price = Fortress::getUpgradePriceNew($i, $this->data['b'.$i]);
		// 	$ret[] = round($price[0] * (1.0 - $this->data['b1'] * 0.05));
		// 	$ret[] = $price[1];
		// 	$ret[] = $price[2];
		// 	$ret[] = $price[3];
		// }
		$gemSearchPrice = Fortress::getSearchGemPrice($this->data['b4']);
		$shorter = 1 - ($this->data['b1'] * 5 / 100);
		$gemSearchPrice[0] *= $shorter;
		foreach ($gemSearchPrice as $x) {
			$ret[] = $x;
		}
		return join("/", $ret);
	}
	public function getTrainUnitsPrice(){
		//time/silver/wood/stone
		// Client Order: Soldier, Archer, Mage
		// Our DB: u1, u3, u2
		$ret = [];
		$indices = [1, 3, 2];
		foreach($indices as $i)
			foreach(Fortress::getUnitTrainPrice($i, $this->data["ul$i"]) as $a)
				$ret[] = $a;
		return join('/', $ret);
		// return "600/0/15/5/900/0/11/6/600/0/19/4/";
	}
	public function getUpgradeUnitsPrice(){
		//next lvl, wood, stone
		// Client Order: Soldier, Archer, Mage
		// DB Order: u1, u3, u2
		$ret = [];
		$indices = [1, 3, 2];
		foreach($indices as $i){
			$ret[] = Fortress::getUnitLvl($this->data["ul$i"] + 1);
			$price = Fortress::getUnitUpgradePrice($i, $this->data["ul$i"]);
			$ret[] = $price[0];
			$ret[] = $price[1];
		}
		return join('/', $ret);
	}
	public function getUnitLvls(){
		// Client Order: Soldier, Archer, Mage, Wall
		// Our DB: u1, u3, u2, b11
		$ret = [];
		$ret[] = Fortress::getUnitLvl($this->data['ul1']);
		$ret[] = Fortress::getUnitLvl($this->data['ul3']);
		$ret[] = Fortress::getUnitLvl($this->data['ul2']);
		$ret[] = Fortress::getUnitLvl($this->data['b11']);
		return join('/', $ret);
	}
	public function getHallOfKnightsPriceSave(){
		return join('/', Fortress::getHallOfKnightsPrice($this->data['hok']));
	}

	// ---- Rune shop helpers ----
	private static function isShopRuneAttrId($attr){
		$attr = (int)$attr;
		return ($attr >= 30 && $attr <= 42);
	}
	private function getRuneShopMaxItemsPerShop(){
		if(array_key_exists('rune_shop_max_items_per_shop', $GLOBALS))
			return (int)$GLOBALS['rune_shop_max_items_per_shop'];
		if(array_key_exists('rune_shop_max_items_total', $GLOBALS))
			return (int)$GLOBALS['rune_shop_max_items_total'];
		return 1;
	}
	private function getAlterEgoShopRuneThreshold(){
		$threshold = isset($GLOBALS['alter_ego_shop_rune_threshold']) ? (int)$GLOBALS['alter_ego_shop_rune_threshold'] : 1000;
		return max(0, $threshold);
	}
	private function getAlterEgoShopChancePercent(){
		$chance = isset($GLOBALS['alter_ego_shop_chance']) ? (int)$GLOBALS['alter_ego_shop_chance'] : 100; //dennis alter ego test
		if($chance < 0) $chance = 0;
		if($chance > 100) $chance = 100;
		return $chance;
	}
	private function getAchiMetaArray(){
		$raw = isset($this->data['achi_meta']) ? trim((string)$this->data['achi_meta']) : '';
		if($raw === '')
			return [];
		$meta = json_decode($raw, true);
		return is_array($meta) ? $meta : [];
	}
	private function hasCopycatItemsEquipped(){
		foreach(($this->copycatEquip ?? []) as $bucket){
			if(is_array($bucket) && count($bucket) > 0)
				return true;
		}
		return false;
	}
	private function hasDollItemsEquipped(){
		foreach(($this->dollEquip ?? []) as $item){
			if(is_object($item))
				return true;
		}
		return false;
	}
	private function hasAlterEgoUnlocked(){
		$meta = $this->getAchiMetaArray();
		if(isset($meta['alter_ego_unlocked']) && (int)$meta['alter_ego_unlocked'] === 1)
			return true;
		// Legacy fallback: players that already used Alter Ego may have companion (50+)
		// or doll (80+) equipment but no achi_meta flag yet.
		if($this->hasCopycatItemsEquipped() || $this->hasDollItemsEquipped()){
			// Self-heal flag once legacy state is detected.
			$this->setAlterEgoUnlocked(true);
			return true;
		}
		return false;
	}
	private function setAlterEgoUnlocked($unlocked){
		$unlocked = $unlocked ? 1 : 0;
		$meta = $this->getAchiMetaArray();
		if(isset($meta['alter_ego_unlocked']) && (int)$meta['alter_ego_unlocked'] === $unlocked)
			return;
		$meta['alter_ego_unlocked'] = $unlocked;
		$json = json_encode($meta, JSON_UNESCAPED_SLASHES);
		if(!is_string($json))
			return;
		try {
			$stmt = $GLOBALS['db']->prepare("UPDATE players SET achi_meta = ? WHERE ID = ?");
			$stmt->execute([$json, $this->data['ID']]);
			$this->data['achi_meta'] = $json;
		} catch (Throwable $e) {
			// Keep gameplay functional even if achi_meta persistence fails.
		}
	}
	public function hasDollUnlocked(){
		/* Ozellik kapaliysa client'a "manken acik" DEMEYIZ: Alter Ego paketi
		   gonderilmez, sekme/dugme cizilmez.
		   `achi_meta.alter_ego_unlocked` bayragi DB'de DURUYOR — ozellik
		   duzgun calisir hale gelince tek satirla geri acilir, oyuncu
		   ilerlemesini kaybetmez. Bkz. settings.php → $alterEgoEnabled. */
		if(!self::alterEgoEnabled())
			return false;
		return $this->hasAlterEgoUnlocked();
	}
	/**
	 * Client contract, verified from the current IL2CPP build:
	 * `DollResponseHandler_Doll` casts its response child to the exact
	 * same `ComplexDataTypeArray<itemDataType>` used by
	 * `FortressResponseHandler_FortressChest`. It does not parse a 148-field
	 * `companionDataType` save. Each of the ten doll slots is therefore one
	 * regular 12-long `itemDataType`, in slot order, including zero placeholders.
	 */
	private function buildDollInventorySave(){
		$ret = array_fill(0, 10 * 12, 0);
		foreach(($this->dollEquip ?? []) as $item){
			if(!$item instanceof Item)
				continue;
			$slot = (int)$item->slot;
			if($slot < 0 || $slot > 9)
				continue;
			$save = $item->getSave();
			for($i = 0; $i < 12; $i++)
				$ret[($slot * 12) + $i] = (int)($save[$i] ?? 0);
		}
		return implode('/', $ret);
	}
	public function getDollSave(){
		return $this->buildDollInventorySave();
	}
	private function getPaperdollEquipmentTypeCode($slotNo, $item){
		if(!$item instanceof Item)
			return 0;
		// Older Alter-Ego clients expect a compact per-slot type code rather than the
		// server's raw item type. Keep shield slot hidden when no normal offhand is used.
		if((int)$slotNo === 2 && (int)$item->type === 2)
			return 0;
		switch((int)$slotNo){
			case 1: return 36;
			case 3: return 35;
			case 4: return 13;
			case 5: return 35;
			case 6:
			case 7:
			case 8:
				return 33;
			case 9: return 35;
			case 10: return 36;
		}
		return 0;
	}
	private function getPaperdollEquipmentPicBase($slotNo, $item){
		if(!$item instanceof Item)
			return 0;
		if((int)$slotNo === 2 && (int)$item->type === 2)
			return 0;
		return ((int)$slotNo * 10) + 1;
	}
	private function getPaperdollEquipmentItemLevel($item){
		if(!$item instanceof Item)
			return 0;
		// The newer client can calculate richer values itself; a stable player-level
		// fallback is enough to keep the Alter Ego paperdoll functional.
		return max(0, (int)($this->data['lvl'] ?? 0));
	}
	private function buildPaperdollEquipmentSave($items){
		$itemsBySlot = [];
		foreach(($items ?? []) as $item){
			if(!$item instanceof Item)
				continue;
			$slotNo = ((int)$item->slot) + 1;
			if($slotNo < 1 || $slotNo > 10)
				continue;
			$itemsBySlot[$slotNo] = $item;
		}

		$ret = [];
		for($slotNo = 1; $slotNo <= 10; $slotNo++){
			$item = $itemsBySlot[$slotNo] ?? null;
			$ret[] = $slotNo;
			if(!$item instanceof Item){
				for($i = 0; $i < 18; $i++)
					$ret[] = 0;
				continue;
			}

			$ret[] = $this->getPaperdollEquipmentTypeCode($slotNo, $item);
			$ret[] = $this->getPaperdollEquipmentPicBase($slotNo, $item);
			$ret[] = (int)($item->id ?? 0);
			$ret[] = (int)($item->enchanted ? ($item->enchant['type'] ?? 0) : 0);
			$ret[] = (int)($item->raw['dmg_min'] ?? 0);
			$ret[] = (int)($item->raw['dmg_max'] ?? 0);
			$ret[] = (int)($item->raw['a1'] ?? 0);
			$ret[] = (int)($item->raw['a2'] ?? 0);
			$ret[] = (int)($item->raw['a3'] ?? 0);
			$ret[] = (int)($item->raw['a4'] ?? 0);
			$ret[] = (int)($item->raw['a5'] ?? 0);
			$ret[] = (int)($item->raw['a6'] ?? 0);
			$ret[] = (int)($item->raw['value_silver'] ?? 0);
			$ret[] = (int)($item->costMush ?? 0);
			$ret[] = (int)($item->upgrades ?? 0);
			$ret[] = $this->getPaperdollEquipmentItemLevel($item);
			$ret[] = (int)(($item->gem['val'] ?? 0));
			$ret[] = (int)(!empty($item->gemSlot));
		}

		return implode('/', $ret);
	}
	public function getDummieEquipmentSave(){
		return $this->buildPaperdollEquipmentSave($this->dollEquip ?? []);
	}
	public function getOwnEquipmentSave(){
		return $this->buildPaperdollEquipmentSave($this->equip ?? []);
	}
	public function getOwnEquipmentAverageLevel(){
		// Keep compatibility packet stable without depending on a newer-only formula.
		return 0;
	}
	public function getDollResponse(){
		$packets = $this->getDollResponsePackets();
		return $packets[0];
	}
	public function getDollResponsePackets(){
		/* Gercek istemci olcumu `dummies` ust anahtarinin Alter Ego UI yolunu
		   actigini gosteriyor. `DollResponseHandler_Doll` ve FortressChest ise
		   ayni ComplexDataTypeArray<itemDataType> sinifina cast ediyor; dolayisiyla
		   alt anahtar `companion` degil `item` olmali. `(10)` esya sayisidir. */
		return ['dummies.item(10):'.$this->getDollSave()];
	}
	private function queueDollResponse(){
		if($this->hasDollUnlocked()){
			foreach($this->getDollResponsePackets() as $packet){
				$this->contextualResponseBuffer[] = $packet;
			}
		}
	}
	private function resolveEquipClassForPlayerLikeTarget($playerClass, $sourceItem, $targetItem){
		$playerClass = (int)$playerClass;
		/* Assassin offhand is transported as item type 1 and only represented as
		   type 2 in-memory while targeting slot 10. Read the original raw type so
		   its class pool remains Warrior, not Scout armour. */
		$sourceRawType = (int)($sourceItem->raw['type'] ?? $sourceItem->type) % 65536;
		$targetRawType = $targetItem
			? (int)($targetItem->raw['type'] ?? $targetItem->type) % 65536
			: 0;
		$isWeaponContext = ($sourceRawType === 1 || $targetRawType === 1);

		// Hybrid classes use base class item pools (1=Warrior, 2=Mage, 3=Scout).
		if($playerClass === 5) return $isWeaponContext ? 1 : 2; // Battlemage
		if($playerClass === 6) return 1; // Berserker
		if($playerClass === 7) return $isWeaponContext ? 3 : 1; // Demon Hunter
		if($playerClass === 8) return $isWeaponContext ? 2 : 3; // Druid
		if($playerClass === 9) return $isWeaponContext ? 2 : 3; // Bard
		if($playerClass === 4) return $isWeaponContext ? 1 : 3; // Assassin

		return $playerClass;
	}
	private static function isDollContainer($container){
		$container = (int)$container;
		return $container === 301 || $container === 104;
	}
	public function swapWithDoll(){
		$playerByRawSlot = [];
		foreach($this->equip as $item){
			$rawSlot = (int)($item->raw['slot'] ?? -1);
			if($rawSlot >= 10 && $rawSlot < 20){
				$playerByRawSlot[$rawSlot] = $item;
			}
		}

		$dollByRawSlot = [];
		foreach(($this->dollEquip ?? []) as $item){
			$rawSlot = (int)($item->raw['slot'] ?? -1);
			if($rawSlot >= 80 && $rawSlot < 90){
				$dollByRawSlot[$rawSlot] = $item;
			}
		}

		$updates = [];
		for($slot = 0; $slot < 10; $slot++){
			$playerRawSlot = 10 + $slot;
			$dollRawSlot = 80 + $slot;
			$tmpRawSlot = 990 + $slot;

			$playerItem = $playerByRawSlot[$playerRawSlot] ?? null;
			$dollItem = $dollByRawSlot[$dollRawSlot] ?? null;

			/* Validate the complete set before the first UPDATE. This prevents a
			   legacy/corrupt wrong-class item from entering either loadout and keeps
			   the swap atomic on validation failure. */
			if($playerItem)
				$this->assertCanEquipOnCompanion($playerItem, 301, null, $slot + 1);
			if($dollItem)
				$this->assertCanEquipOnCompanion($dollItem, 301, null, $slot + 1);

			if($playerItem && $dollItem){
				$playerId = (int)$playerItem->raw['ID'];
				$dollId = (int)$dollItem->raw['ID'];
				$updates[] = ['id' => $playerId, 'slot' => $tmpRawSlot];
				$updates[] = ['id' => $dollId, 'slot' => $playerRawSlot];
				$updates[] = ['id' => $playerId, 'slot' => $dollRawSlot];
			}else if($playerItem){
				$updates[] = ['id' => (int)$playerItem->raw['ID'], 'slot' => $dollRawSlot];
			}else if($dollItem){
				$updates[] = ['id' => (int)$dollItem->raw['ID'], 'slot' => $playerRawSlot];
			}
		}

		if(empty($updates))
			return false;

		try {
			$db = $GLOBALS['db'];
			// Normal requestte kendi islemini acar. Transactional harness veya daha
			// buyuk atomik akistan cagrilirsa mevcut islemi sahiplenmez/geri almaz.
			$ownsTransaction = !$db->inTransaction();
			if($ownsTransaction)
				$db->beginTransaction();
			$stmt = $db->prepare("UPDATE items SET slot = :slot WHERE ID = :id");
			foreach($updates as $upd){
				$stmt->execute([
					':slot' => (int)$upd['slot'],
					':id' => (int)$upd['id']
				]);
			}
			if($ownsTransaction)
				$db->commit();
			return true;
		} catch (Throwable $e) {
			if(!empty($ownsTransaction) && isset($db) && $db->inTransaction())
				$db->rollBack();
			if(empty($ownsTransaction))
				throw $e;
			return false;
		}
	}
	private function hasAlterEgoItemInInventory(){
		$sql = "SELECT 1 FROM items WHERE owner = ".$this->data['ID']." AND type = 20 AND item_id = 1 LIMIT 1";
		$existing = $GLOBALS['db']->query($sql)->fetchColumn();
		return $existing !== false;
	}
	private function weaponShopHasAlterEgoOffer(){
		foreach($this->shops as $item){
			$slot = (int)($item->raw['slot'] ?? -1);
			if($slot < 20 || $slot > 25)
				continue;
			if((int)($item->raw['type'] ?? 0) === 20 && (int)($item->raw['item_id'] ?? 0) === 1)
				return true;
		}
		return false;
	}
	private function canOfferAlterEgoInWeaponShop($ignoreCurrentWeaponShopOffer = false){
		/* Ozellik kapaliyken Alter Ego anahtari dukkanda HIC cikmaz — oyuncu
		   calismayan bir seye altin harcamasin. */
		if(!self::alterEgoEnabled())
			return false;
		if($this->hasAlterEgoUnlocked())
			return false;
		if($this->getArenaRuneForMath() < $this->getAlterEgoShopRuneThreshold())
			return false;
		if($this->hasAlterEgoItemInInventory())
			return false;
		if(!$ignoreCurrentWeaponShopOffer && $this->weaponShopHasAlterEgoOffer())
			return false;
		return true;
	}
	private function countShopRuneItemsInRange($slotStart, $slotEnd, $excludeSlot = null){
		$count = 0;
		$slotStart = (int)$slotStart;
		$slotEnd = (int)$slotEnd;
		$excludeSlot = ($excludeSlot !== null) ? (int)$excludeSlot : null;
		foreach($this->shops as $item){
			$slot = (int)($item->raw['slot'] ?? -1);
			if($slot < $slotStart || $slot > $slotEnd)
				continue;
			if($excludeSlot !== null && $slot === $excludeSlot)
				continue;
			$a3 = (int)($item->raw['a3'] ?? 0);
			if(self::isShopRuneAttrId($a3))
				$count++;
		}
		return $count;
	}
	private function getShopRuneItemIdsInRange($slotStart, $slotEnd){
		$ids = [];
		$slotStart = (int)$slotStart;
		$slotEnd = (int)$slotEnd;
		foreach($this->shops as $item){
			$slot = (int)($item->raw['slot'] ?? -1);
			if($slot < $slotStart || $slot > $slotEnd)
				continue;
			$a3 = (int)($item->raw['a3'] ?? 0);
			if(!self::isShopRuneAttrId($a3))
				continue;
			$id = (int)($item->raw['ID'] ?? 0);
			if($id > 0)
				$ids[] = $id;
		}
		return $ids;
	}
	private function clearShopRunesByItemIds($itemIds){
		if(!is_array($itemIds) || empty($itemIds))
			return;

		$idSet = [];
		$ids = [];
		foreach($itemIds as $id){
			$id = (int)$id;
			if($id <= 0 || isset($idSet[$id]))
				continue;
			$idSet[$id] = true;
			$ids[] = $id;
		}
		if(empty($ids))
			return;

		$GLOBALS['db']->exec("UPDATE items SET a3 = 0, a6 = 0 WHERE ID IN (".join(',', $ids).")");
		foreach($this->shops as $item){
			$id = (int)($item->raw['ID'] ?? 0);
			if($id > 0 && isset($idSet[$id])){
				$item->raw['a3'] = 0;
				$item->raw['a6'] = 0;
			}
		}
	}
	private function enforceShopRuneLimits(){
		$runesEnabled = isset($GLOBALS['runes_enabled']) ? (bool)$GLOBALS['runes_enabled'] : true;
		$unlockAt = isset($GLOBALS['rune_shop_unlock_at']) ? (int)$GLOBALS['rune_shop_unlock_at'] : 1000;
		if($unlockAt < 0) $unlockAt = 0;
		$arenaRunes = $this->getArenaRuneForMath();
		$maxPerShop = $this->getRuneShopMaxItemsPerShop();

		$runeItemIds = [];
		foreach($this->shops as $item){
			$slot = (int)($item->raw['slot'] ?? -1);
			if($slot < 20 || $slot > 31)
				continue;
			$a3 = (int)($item->raw['a3'] ?? 0);
			if(self::isShopRuneAttrId($a3)){
				$runeItemIds[] = (int)($item->raw['ID'] ?? 0);
			}
		}
		if(empty($runeItemIds))
			return;

		// If runes are disabled or not unlocked yet, remove rune overlays from shop items.
		if(!$runesEnabled || $arenaRunes < $unlockAt){
			$this->clearShopRunesByItemIds($runeItemIds);
			return;
		}

		// Enforce max rune items per shop (weapon 20-25, magic 26-31).
		if($maxPerShop > 0){
			$weaponIds = $this->getShopRuneItemIdsInRange(20, 25);
			if(count($weaponIds) > $maxPerShop){
				$this->clearShopRunesByItemIds(array_slice($weaponIds, $maxPerShop));
			}
			$magicIds = $this->getShopRuneItemIdsInRange(26, 31);
			if(count($magicIds) > $maxPerShop){
				$this->clearShopRunesByItemIds(array_slice($magicIds, $maxPerShop));
			}
		}
	}
	private function shopHasLegendary($shopSource){
		$shopSource = (int)$shopSource;
		$slotStart = ($shopSource === 3) ? 20 : 26;
		$slotEnd = $slotStart + 5;
		foreach($this->shops as $item){
			$slot = (int)($item->raw['slot'] ?? -1);
			if($slot < $slotStart || $slot > $slotEnd)
				continue;
			if(Item::isLegendaryShopItemRaw($item->raw))
				return true;
		}
		return false;
	}
	public function rerollShop($shop){
		if($this->data['mush'] < 1)
			exit("&Error:need more coins");
		$GLOBALS['db']->exec("UPDATE players SET mush = mush - 1 WHERE ID = ".$this->data['ID']);
		$this->data['mush'] --;
		$qry = [];
		$is_album = false;
		$legendaryRolled = false;

		// Rune context for shop generation (enforces max rune items per shop)
		$GLOBALS['rune_shop_arena_runes'] = $this->getArenaRuneForMath();
		$GLOBALS['rune_shop_max_items'] = $this->getRuneShopMaxItemsPerShop();
		$GLOBALS['rune_shop_current_count'] = 0;

		$shop1 = ($shop - 1) * 6;
		$indices = range($shop1, $shop1 + 5);
		shuffle($indices);

		$alterEgoTargetIndex = null;
		if($shop == "1" && $this->canOfferAlterEgoInWeaponShop(true)) {
			$alterEgoChance = $this->getAlterEgoShopChancePercent();
			if($alterEgoChance > 0 && rand(1, 100) <= $alterEgoChance) {
				$alterEgoTargetIndex = (int)$indices[array_rand($indices)];
			}
		}

		foreach($indices as $i){
			//Weapon shop
			if($shop == "1" && $alterEgoTargetIndex !== null && (int)$i === $alterEgoTargetIndex) {
				$type = 20;
			} else if($shop == "1") {
				$type = rand(1, 7);
			//Magic shop	
			} else {
				$type = rand(8, 11);
				//hourglass
				if(rand(1, 100) <= (isset($GLOBALS['hourglass_100_chance']) ? (int)$GLOBALS['hourglass_100_chance'] : 5)) {
					$type = 17;
				}
				//album
				if (!$this->albumInInv() && !$is_album && $this->data['album'] == -1) {
					if(rand(1, 20) == 20) {
						$type = 13; 
						$is_album = true;
					}	
				}
			}
			//potion
			if($type == 11)
				$type = 12;
			$item = Item::genItem($type, $this->lvl, $this->class, 10, 0, 'shop', !$legendaryRolled);
			// Hourglass bundle (100) in magic shop
			if ($shop != "1" && (int)$type === 17) {
				$item['item_id'] = 5;
			}
			if(!$legendaryRolled && Item::isLegendaryShopItemRaw($item))
				$legendaryRolled = true;
			$slot = 20 + $i;
			$qry[] = "UPDATE items SET type = ".$item['type'].", item_id = ".$item['item_id'].", dmg_min = ".$item['dmg_min'].", dmg_max = ".$item['dmg_max'].", a1 = ".$item['a1'].", a2 = ".$item['a2'].", a3 = ".$item['a3'].", a4 = ".$item['a4'].", a5 = ".$item['a5'].", a6 = ".$item['a6'].", value_silver = ".$item['value_silver'].", value_mush = ".$item['value_mush']." WHERE owner = ".$this->data['ID']." AND slot = $slot";
			//this is enought to display the items correctly
			if (isset($this->shops[$i]) && is_object($this->shops[$i])) $this->shops[$i]->raw = $item; // ★ 2026-12 guard
		}
		$GLOBALS['db']->exec(join(';', $qry));
	}
	//TODO: check fortress backpack size, if not exceeding
	private function normalizeBlacksmithState($raw): array
	{
		$state = array_map('intval', explode('/', (string) $raw));
		for ($i = count($state); $i < 4; $i++) $state[$i] = 0;
		if (count($state) < 4 || (string) $raw === '0' || (string) $raw === '') $state = [0, 0, 5, 0];
		return array_slice($state, 0, 4);
	}

	private function abortBlacksmithMutation(PDO $db, bool $ownTransaction, string $message): never
	{
		if ($ownTransaction && $db->inTransaction()) $db->rollBack();
		exit($message);
	}

	private function queueBlacksmithResourceState(array $state): void
	{
		$this->data['blacksmith'] = implode('/', $state);
		$pets = new Pets($this->data['pets'], $this->data['petsFed'], $this->data['petsDung'], $this->data['petsPvP'], $this->data['petsBest2'], null, $this->data['blacksmith'], $this->data['pethonor']);
		$GLOBALS['ret'][] = 'ownpets.petsSave:' . $pets->getPetsSave();
	}

	private function upgradeBlacksmithItemAtomically(array $args, $sourceItem): void
	{
		$db = $GLOBALS['db'];
		$ownerId = (int) $this->data['ID'];
		$itemId = (int) ($sourceItem->raw['ID'] ?? 0);
		blacksmith::ensureUpgradeLedger($db); // DDL must run before the transaction (MySQL implicit commit).
		$ownTransaction = !$db->inTransaction();

		try {
			if ($ownTransaction) $db->beginTransaction();
			$playerStmt = $db->prepare('SELECT blacksmith,dq_type,dq_current,dq_outof FROM players WHERE ID = :owner FOR UPDATE');
			$playerStmt->execute([':owner' => $ownerId]);
			$playerRow = $playerStmt->fetch(PDO::FETCH_ASSOC);
			if (!is_array($playerRow)) $this->abortBlacksmithMutation($db, $ownTransaction, '&Error:player not found');

			$itemStmt = $db->prepare('SELECT * FROM items WHERE ID = :item AND owner = :owner FOR UPDATE');
			$itemStmt->execute([':item' => $itemId, ':owner' => $ownerId]);
			$itemRow = $itemStmt->fetch(PDO::FETCH_ASSOC);
			if (!is_array($itemRow)) {
				if (function_exists('sf_ac_security_event')) sf_ac_security_event('blacksmith_item_replay', 'critical', 100, 'A blacksmith upgrade referenced an item that is not owned by the player.', ['item_id' => $itemId]);
				$this->abortBlacksmithMutation($db, $ownTransaction, '&Error:source item not found');
			}

			$lockedItem = new Item($itemRow, $this->class);
			$currentLevel = blacksmith::getUpgradeLevelFromRaw($itemRow);
			if ($currentLevel >= blacksmith::getMaxUpgradeLevel()) {
				$this->abortBlacksmithMutation($db, $ownTransaction, '&Error:max upgrade level');
			}
			$paidMask = blacksmith::getPaidUpgradeMask($db, $itemId, $ownerId, $currentLevel, true);
			$calculator = new blacksmith($lockedItem);
			[$metalCost, $arcaneCost] = $calculator->getUpgradePrice($itemRow, $currentLevel);
			$state = $this->normalizeBlacksmithState($playerRow['blacksmith'] ?? '0');
			if ($metalCost <= 0 || $state[0] < $metalCost || $state[1] < $arcaneCost) {
				$this->abortBlacksmithMutation($db, $ownTransaction, '&Error:not enough resources');
			}

			$state[0] -= $metalCost;
			$state[1] -= $arcaneCost;
			$lockedItem->raw['value_mush'] = (int) $lockedItem->raw['value_mush'] + 256;
			$lockedItem->upgradeItem();
			$updateItem = $db->prepare('UPDATE items SET value_mush=:value_mush,dmg_min=:dmg_min,dmg_max=:dmg_max,a4=:a4,a5=:a5,a6=:a6 WHERE ID=:item AND owner=:owner');
			$updateItem->execute([
				':value_mush' => (int) $lockedItem->raw['value_mush'], ':dmg_min' => (int) $lockedItem->raw['dmg_min'],
				':dmg_max' => (int) $lockedItem->raw['dmg_max'], ':a4' => (int) $lockedItem->raw['a4'],
				':a5' => (int) $lockedItem->raw['a5'], ':a6' => (int) $lockedItem->raw['a6'],
				':item' => $itemId, ':owner' => $ownerId,
			]);
			if ($updateItem->rowCount() !== 1) throw new RuntimeException('blacksmith item upgrade update failed');

			$paidMask |= (1 << $currentLevel);
			blacksmith::storePaidUpgradeMask($db, $itemId, $ownerId, $paidMask);
			$newDq = (int) ($playerRow['dq_current'] ?? 0);
			if ((int) ($playerRow['dq_type'] ?? 0) === 19 && $newDq < (int) ($playerRow['dq_outof'] ?? 0)) $newDq++;
			$updatePlayer = $db->prepare('UPDATE players SET blacksmith=:blacksmith,dq_current=:dq WHERE ID=:owner');
			$updatePlayer->execute([':blacksmith' => implode('/', $state), ':dq' => $newDq, ':owner' => $ownerId]);
			if ($updatePlayer->rowCount() !== 1) throw new RuntimeException('blacksmith resource debit failed');
			if ($ownTransaction) $db->commit();

			$sourceItem->raw = $lockedItem->raw;
			$sourceItem->upgrades = $currentLevel + 1;
			$this->data['dq_current'] = $newDq;
			$this->queueBlacksmithResourceState($state);
		} catch (Throwable $error) {
			if ($ownTransaction && $db->inTransaction()) $db->rollBack();
			throw $error;
		}
	}

	private function dismantleBlacksmithItemAtomically(array $args, $sourceItem): void
	{
		$db = $GLOBALS['db'];
		$ownerId = (int) $this->data['ID'];
		$itemId = (int) ($sourceItem->raw['ID'] ?? 0);
		blacksmith::ensureUpgradeLedger($db);
		$ownTransaction = !$db->inTransaction();

		try {
			if ($ownTransaction) $db->beginTransaction();
			$playerStmt = $db->prepare('SELECT blacksmith,blacksmith_points,dq_type,dq_current,dq_outof FROM players WHERE ID = :owner FOR UPDATE');
			$playerStmt->execute([':owner' => $ownerId]);
			$playerRow = $playerStmt->fetch(PDO::FETCH_ASSOC);
			if (!is_array($playerRow)) $this->abortBlacksmithMutation($db, $ownTransaction, '&Error:player not found');

			$itemStmt = $db->prepare('SELECT * FROM items WHERE ID = :item AND owner = :owner FOR UPDATE');
			$itemStmt->execute([':item' => $itemId, ':owner' => $ownerId]);
			$itemRow = $itemStmt->fetch(PDO::FETCH_ASSOC);
			if (!is_array($itemRow)) {
				if (function_exists('sf_ac_security_event')) sf_ac_security_event('blacksmith_item_replay', 'critical', 100, 'A dismantle request referenced an item that is not owned by the player.', ['item_id' => $itemId]);
				$this->abortBlacksmithMutation($db, $ownTransaction, '&Error:source item not found');
			}

			$state = $this->normalizeBlacksmithState($playerRow['blacksmith'] ?? '0');
			$today = Misc::getNow();
			if ($state[3] !== $today) {
				$eventBits = (int) ($GLOBALS['currSpecialSub'] ?? 0);
				$state[2] = ($eventBits === 17154 || $eventBits === 33564) ? 15 : 5;
				$state[3] = $today;
			}
			if ($state[2] <= 0) $this->abortBlacksmithMutation($db, $ownTransaction, '&Error:no dismantles left');

			$lockedItem = new Item($itemRow, $this->class);
			$currentLevel = blacksmith::getUpgradeLevelFromRaw($itemRow);
			$paidMask = blacksmith::getPaidUpgradeMask($db, $itemId, $ownerId, $currentLevel, true);
			$reward = (new blacksmith($lockedItem))->getData($paidMask)['dismantle'];
			// ★ Guild Camp "Treasurer": + % metal and arcane from dismantling.
			if (!function_exists('sf_camp_bonus')) require_once __DIR__ . '/guild_camp.php';
			$__treas = 1 + sf_camp_bonus($this->data, 'smith_resources') / 100;
			$state[0] += max(0, (int) round((int) $reward[0] * $__treas));
			$state[1] += max(0, (int) round((int) $reward[1] * $__treas));
			$state[2]--;

			$deleteItem = $db->prepare('DELETE FROM items WHERE ID = :item AND owner = :owner');
			$deleteItem->execute([':item' => $itemId, ':owner' => $ownerId]);
			if ($deleteItem->rowCount() !== 1) throw new RuntimeException('blacksmith dismantle delete failed');
			blacksmith::deleteUpgradeLedger($db, $itemId, $ownerId);

			$newPoints = max(0, (int) ($playerRow['blacksmith_points'] ?? 0)) + 1;
			$newDq = (int) ($playerRow['dq_current'] ?? 0);
			if ((int) ($playerRow['dq_type'] ?? 0) === 16 && $newDq < (int) ($playerRow['dq_outof'] ?? 0)) $newDq++;
			$updatePlayer = $db->prepare('UPDATE players SET blacksmith=:blacksmith,blacksmith_points=:points,dq_current=:dq WHERE ID=:owner');
			$updatePlayer->execute([':blacksmith' => implode('/', $state), ':points' => $newPoints, ':dq' => $newDq, ':owner' => $ownerId]);
			if ($updatePlayer->rowCount() !== 1) throw new RuntimeException('blacksmith dismantle credit failed');
			if ($ownTransaction) $db->commit();

			$this->removeItem($args[0], $sourceItem);
			$this->data['blacksmith_points'] = $newPoints;
			$this->data['dq_current'] = $newDq;
			$this->queueBlacksmithResourceState($state);
		} catch (Throwable $error) {
			if ($ownTransaction && $db->inTransaction()) $db->rollBack();
			throw $error;
		}
	}

	public function moveItem($args){
		$sourceSlot = Item::getItemSlot($args[0], $args[1]);
		$sourceItem = $this->getItemAtSlot($args[0], $sourceSlot);
		if(!is_object($sourceItem)) {
			exit();
		}
		$class = $this->class;
		$slot = $args[2];
		$moveEquipped = false;
		//if there are any items in that slot already, type if target slot -1	
		$targetSlot = Item::getItemSlot($args[2], $args[3], $sourceItem->type);
		$targetItem = $this->getItemAtSlot($args[2], $targetSlot);
		//moving between equip, backpack and fortress backpack
		if(($args[0] == 2 || $args[0] == 5 || $args[0] == 1) && ($args[2] == 2 || $args[2] == 5 || $args[2] == 1)){
			//on equiping/using items 
			if($args[2] == 1 || $args[0] == 1){
				//BM moveitem
				if($this->class == 5) $class = (($targetItem && $targetItem->type == 1) || (!$targetItem && $sourceItem->type == 1)) ? 1 : 2;	
				if($this->class == 6) $class = 1;
				if($this->class == 7) $class = (($targetItem && $targetItem->type == 1) || (!$targetItem && $sourceItem->type == 1)) ? 3 : 1;	
				if($this->class == 8) $class = (($targetItem && $targetItem->type == 1) || (!$targetItem && $sourceItem->type == 1)) ? 2 : 3;	
				if($this->class == 9) $class = (($targetItem && $targetItem->type == 1) || (!$targetItem && $sourceItem->type == 1)) ? 2 : 3;	
				//Assassins
				if($class == 4) {
					if(($targetItem && $targetItem->type == 1) || (!$targetItem && $sourceItem->type == 1))
						$class = 1;
					else
						$class = 3;	
					// Equip 2nd weapon
					if($args[3] == 10 && ($args[0] == 2 || $args[0] == 5) && $sourceItem->type == 1) {
						$sourceItem->type = 2;
						$targetSlot += 1;
						$targetItem = $this->getItemAtSlot($args[2], $targetSlot);
						if(isset($targetItem->type))
							$targetItem->type = 2;
					}
					// Assassins
					// Move equipped weapons; Switch swords
					if($args[0] == 1 && $args[2] == 1) {
						$moveEquipped = true;
						if($args[1] == 9 && $args[3] == 10) {
							$sourceItem->type = 1;
							$targetSlot += 1;
							$targetItem = $this->getItemAtSlot($args[2], $targetSlot);
							if(isset($targetItem->type))
								$targetItem->type = 1;
							$slot = 2;
						}else if($args[1] == 10 && $args[3] == 9) {
							//$sourceItem->type = 2;
							$targetItem = $this->getItemAtSlot($args[2], $targetSlot);
							if(isset($targetItem->type))
								$targetItem->type = 2;
						}else{
							exit('Success:');
						}	
					}	
				}	
				//check if equiping items that are not equipable
				if($targetItem){
					if($sourceItem->type <= 10 && $targetItem->type > 10)
						exit("&Error:class cannot use this item");
					/*
					if($sourceItem->type <= 10 && $sourceItem->type != $targetItem->type)
						exit("&Error:item does not belong here");
					*/
					if($sourceItem->type <= 10 && $sourceItem->type != $targetItem->type && $moveEquipped == false)
						exit("&Error:item does not belong here");
					if($targetItem->type <= 7 && $targetItem->forClass != $class)
						exit("&Error:class cannot use this item");
				}
				//check if item for your class
				if($sourceItem->type <= 7){
					if($sourceItem->forClass != $class)
						exit("&Error:class cannot use this item");
				}else if($sourceItem->type > 10){ 
					$this->useItem($args, $sourceItem, $targetItem);
					return;
				}
			}
			//see if not moving to an additional slot that player does not have yet
			if($args[2] == 5 && $args[3] > $this->getFortressBackpackSize())
				exit('&Error:target item not found');
			$sourceItem->move($slot, $args[3], $targetSlot);
			//$sourceItem->move($args[2], $args[3], $targetSlot);
			//remove item from array, add to target array
			$this->removeItem($args[0], $sourceItem);
			$this->addItem($args[2], $sourceItem);
			//$this->addItem($slot, $sourceItem);
			if($targetItem){
				//$GLOBALS['db']->exec("UPDATE items SET slot = ".$sourceSlot." WHERE ID = ".$targetItem->getID());
				$targetItem->move($args[0], $args[1], $sourceSlot);
				$this->removeItem($slot, $targetItem);
				//$this->removeItem($args[2], $targetItem);
				$this->addItem($args[0], $targetItem);
			}
			$this->equipHourglass($sourceItem, $args);
		}else if($args[0] == 3 || $args[0] == 4){
			//buying items, if source = shops
			//check if not putting item in non active fortress backpack slot
			if($args[2] == 5 && $args[3] > $this->getFortressBackpackSize())
				exit('&Error:target item not found');
			/* ★★ DUKKANDAN DOGRUDAN REFAKATCIYE/MANKENE ALIM (2026-08-09)
			   Bu dal `else if` zincirinde 101..103/301 dalindan ONCE geldigi icin
			   oradaki takilabilirlik kontrollerine HIC ULASILMIYORDU. Sonuc:
			   dukkandan iksir alinip kask yuvasina takilabiliyor, kalkan
			   refakatciye giriyor, baska sinifin esyasi kabul ediliyordu.
			   ⚠️ Kontrol FIYATTAN ONCE: gecersiz alimda oyuncunun altini gitmesin. */
			$isCopycatShopTarget = ((int)$args[2] >= 101 && (int)$args[2] <= 103);
			$isDollShopTarget = self::isDollContainer($args[2]);
			if($isCopycatShopTarget || $isDollShopTarget)
				$this->assertCanEquipOnCompanion($sourceItem, $args[2], null, (int)$args[3]);
			//check price
			if($sourceItem->cost > $this->data['silver'])
				exit("&Error:need more gold");
			if($sourceItem->costMush > $this->data['mush'])
				exit("&Error:need more coins");
			/* Assassins, equip 2nd weapon at shop
			   ⚠️ `$args[2] == 1` SARTI EKLENDI: bu donusum silahi tur 2'ye (kalkan
			   yuvasi) ceviriyor ve YALNIZ OYUNCUNUN KENDI ekipmani icin gecerli.
			   Hedef kontrolu olmadigi icin refakatci yuvasina (101..103) alimda da
			   tetiklenip, yukaridaki "refakatci kalkan kullanamaz" kuralini
			   ATLATIYORDU — dogrulama once calistigi icin esya tur 1 gibi gecip
			   sonra tur 2 olarak refakatciye yaziliyordu. */
			if($this->class == 4 && (int)$args[2] === 1) {
				if($args[3] == 10 && $args[0] == 3 && $sourceItem->type == 1) {
					$sourceItem->type = 2;
					$targetSlot += 1;
					$targetItem = $this->getItemAtSlot($args[2], $targetSlot);
					if(isset($targetItem->type))
						$targetItem->type = 2;
				}	
			}
			/* The current client buys an Assassin's second weapon directly into
			   Alter Ego container 301, slot 10. Persisted type remains weapon (1);
			   the temporary type 2 only selects the secondary raw slot 89. */
			if($isDollShopTarget && (int)$this->class === 4
				&& (int)$args[3] === 10 && (int)$sourceItem->type === 1){
				$sourceItem->type = 2;
				$targetSlot += 1;
				$targetItem = $this->getItemAtSlot($args[2], $targetSlot);
				if(isset($targetItem->type))
					$targetItem->type = 2;
			}
			if($sourceItem->type > 10 && $args[2] == 1)
				$this->useItem($args, $sourceItem, $targetItem);
			else{
				if($targetItem){
					if(($freeslot = $this->getFreeBackpackSlot()) === false)
						exit('&Error:no backspace free');
					// exit("&Error:$freeslot");
					$this->removeItem($args[2], $targetItem);
					if($freeslot >= 100){
						$targetItem->move(5, $freeslot - 99, $freeslot);
						$this->addItem(5, $targetItem);
					}else{
						$targetItem->move(2, $freeslot + 1, $freeslot);
						$this->addItem(2, $targetItem);
					}
				}
				//item->buy, updates the item
				$sourceItem->buy($args[2], $args[3], $targetSlot);
				$this->removeItem($args[0], $sourceItem);
				$this->addItem($args[2], $sourceItem);
			}
			$this->equipHourglass($sourceItem, $args);
				//generate new item, insert into db
			if($args[0] == "3"){ // Shop
				$type = rand(1, 7);
			}else{ // Magic Shop
				// Check for Scrapbook purchase (Type 11 ID 1 or Type 13 ID 1)
				if (($sourceItem->type == 11 || $sourceItem->type == 13) && $sourceItem->raw['item_id'] == 1) {
					// Initialize Album if not already present
					if ($this->data['album'] < 0) {
						// Set album to -2 (pending unlock animation) instead of 0
						// unlockFeature() will detect this, show animation, and set to 0
						$this->data['album'] = -2;
						$this->data['album_data'] = Album::getDefaultData(); // Ensure empty album data is set
						$GLOBALS['db']->exec("UPDATE players SET album = -2, album_data = '" . $this->data['album_data'] . "' WHERE ID = " . $this->data['ID']);
						
						error_log("SCRAPBOOK: Set album to -2 (pending unlock) for player " . $this->data['ID']);
						
						// Check for achievements (Level 18, Stats) and set them to pending
						$this->checkAchievements();
						
						// Send current achievement list so client sees them immediately
						if ($this->achievments) {
							$achi = $this->achievments->getText();
							$GLOBALS['ret'][] = "achievement(208):" . implode("/", $achi);
						}
					}
				}
				$type = rand(8, 11);
				//hourglass
				if(rand(1, 100) <= (isset($GLOBALS['hourglass_100_chance']) ? (int)$GLOBALS['hourglass_100_chance'] : 5)) {
					$type = 17;
				}
				//potion
				if($type == 11)
					$type = 12;
			}
			// Alter Ego (20/1): random weapon shop offer after Arena Manager reaches rune threshold.
			if((int)$args[0] === 3 && $this->canOfferAlterEgoInWeaponShop()) {
				$alterEgoChance = $this->getAlterEgoShopChancePercent();
				if($alterEgoChance > 0 && rand(1, 100) <= $alterEgoChance) {
					$type = 20;
				}
			}
			$allowLegendary = !$this->shopHasLegendary($args[0]);

			// Rune context for shop replacement item generation
			$GLOBALS['rune_shop_arena_runes'] = $this->getArenaRuneForMath();
			$GLOBALS['rune_shop_max_items'] = $this->getRuneShopMaxItemsPerShop();
			$slotStart = ($args[0] == "3") ? 20 : 26;
			$excludeSlot = $slotStart + ((int)$args[1] - 1);
			$GLOBALS['rune_shop_current_count'] = $this->countShopRuneItemsInRange($slotStart, $slotStart + 5, $excludeSlot);

			$newItem = Item::genItem($type, $this->lvl, $this->class, 0, 0, 'shop', $allowLegendary);
			if ($args[0] != "3" && (int)$type === 17) {
				$newItem['item_id'] = 5;
			}
			$newItem['slot'] = 20 + (($args[0] - 3) * 6) + $args[1] - 1;
			$newItemObj = new Item($newItem, $this->class);
			$this->addItem($args[0], $newItemObj);
			$GLOBALS['db']->exec("INSERT INTO items(owner, slot, type, item_id, dmg_min, dmg_max, a1, a2, a3, a4, a5, a6, value_silver, value_mush) 
				VALUES(".$this->data['ID'].", $newItem[slot], $newItem[type], $newItem[item_id], $newItem[dmg_min], $newItem[dmg_max], 
					$newItem[a1], $newItem[a2], $newItem[a3], $newItem[a4], $newItem[a5], $newItem[a6], $newItem[value_silver], $newItem[value_mush])");
			//pay up bitch
			$GLOBALS['db']->exec("UPDATE players SET silver = silver - $sourceItem->cost, mush = mush - $sourceItem->costMush WHERE ID = ".$this->data['ID']);
			$this->data['silver'] -= $sourceItem->cost;
			$this->data['mush'] -= $sourceItem->costMush;
			//album add
			if($this->hasAlbum() && $sourceItem->type <= 10){
				$this->album = new Album($this->data['album_data'], $this->data['album'], $this->data['ID']);
				if($this->album->addItem($sourceItem)){
					$this->album->encode();
					$GLOBALS['db']->exec("UPDATE players SET album_data = '".$this->album->data."', album = ".$this->album->count." WHERE ID = ".$this->data['ID']);
					$GLOBALS['ret'][] = "scrapbook.r:".$this->album->data;
					$this->data['album'] = $this->album->count;
				}
			}
		}else if($args[2] == 3 || $args[2] == 4){
			//selling items
			// $valS = $sourceItem->cost;
			//DELETE item from db
			$__sellDb = $GLOBALS['db'];
			// ★ God Mayhem `item_sell_gold` — satılan eşyadan gelen ALTIN (mantar etkilenmez).
			$__sellCalculated = max(0, (int) round($sourceItem->cost * gm_mult($this->data, 'item_sell_gold')));
			/* Item identity, ownership and value all come from the server-owned row.
			   High-level items can legitimately exceed the generic gameplay ceiling,
			   so the authoritative sale amount must not be silently truncated. */
			$__sellGold = $__sellCalculated;
			//give value to player
			// Delete and credit atomically. Ignoring DELETE rowCount allowed replayed sales.
			$__sellOwnTx = !$__sellDb->inTransaction();
			try {
				if ($__sellOwnTx) $__sellDb->beginTransaction();
				$__del = $__sellDb->prepare('DELETE FROM items WHERE ID = :item AND owner = :owner');
				$__del->execute([':item' => (int) $sourceItem->raw['ID'], ':owner' => (int) $this->data['ID']]);
				if ($__del->rowCount() !== 1) {
					if ($__sellOwnTx && $__sellDb->inTransaction()) $__sellDb->rollBack();
					if (function_exists('sf_ac_security_event')) sf_ac_security_event('duplicate_item_sale', 'critical', 100, 'An item sale was replayed after the item no longer existed.', ['item_id' => (int) $sourceItem->raw['ID']]);
					if (function_exists('sf_ac_abort')) sf_ac_abort('exploit_blocked', '&Error:source item not found');
					exit('&Error:source item not found');
				}
				$__sellMush = max(0, (int) $sourceItem->costMush);
				/* Toilet items intentionally have no resale reward. On MySQL an
				   UPDATE adding 0 silver and 0 mushrooms reports rowCount() = 0;
				   treating that as a failed credit rolled the preceding DELETE back,
				   so the zero-value item stayed in the backpack forever. No balance
				   update is required for these items: deleting the owned row is the
				   complete, valid sale operation. */
				if ($__sellGold > 0 || $__sellMush > 0) {
					$__credit = $__sellDb->prepare('UPDATE players SET silver = silver + :silver, mush = mush + :mush WHERE ID = :owner');
					$__credit->execute([':silver' => $__sellGold, ':mush' => $__sellMush, ':owner' => (int) $this->data['ID']]);
					if ($__credit->rowCount() !== 1) throw new RuntimeException('item sale credit failed');
				}
				if ($__sellOwnTx) $__sellDb->commit();
				if ($__sellGold > 0 && function_exists('sf_ac_allow_positive_delta')) {
					sf_ac_allow_positive_delta('silver', $__sellGold, 'authoritative_item_sale');
				}
			} catch (Throwable $__sellError) {
				if ($__sellOwnTx && $__sellDb->inTransaction()) $__sellDb->rollBack();
				throw $__sellError;
			}
			//for display data
			$this->data['silver'] +=  $__sellGold;
			$this->data['mush'] += $sourceItem->costMush;
			$this->removeItem($args[0], $sourceItem);
		}else if(($args[2] >= 200 && $args[2] <= 204) || $args[2] == 212 || $args[2] == 213){
			// Blacksmith by Greg
			$spec = false;
			if (floor($args[2] / 210) == 1)
			{
				$spec = true;
				$args[2] -= 10;
			}
			$what = [
				204 => "upgradeitem",
				201 => "dismantle",
				203 => "removestone",
				202 => "addsocket"
			];
			$act = $what[$args[2]] ?? "";
			if ($act == "")
				exit();
			if ($act === 'upgradeitem') {
				$this->upgradeBlacksmithItemAtomically($args, $sourceItem);
				return;
			}
			if ($act === 'dismantle') {
				$this->dismantleBlacksmithItemAtomically($args, $sourceItem);
				return;
			}
			$prize = (new blacksmith($sourceItem))->getData(0)[$act];
			if ($this->data["blacksmith"] == 0)
				$this->data["blacksmith"] = "0/0/5/0";
			//$ts = explode("/", $this->data["blacksmith"]); // temporary blacksmith
			$ts = array_map('intval', explode("/", $this->data["blacksmith"]));
			switch($act)
			{
				case "removestone":
					if(($freeSlot = $this->getFreeBackpackSlot()) === false)
						exit('&Error:no backspace free');
					// Add stone to inventory
					$stone = [
					"type" => 15,
					"item_id" => $sourceItem->gem["type"],
					"dmg_min" => 0,
					"dmg_max" => 0,
					"a1" => 0,
					"a2" => 0,
					"a3" => 0,
					"a4" => 0,
					"a5" => 0,
					"a6" => 0,
					"value_silver" => 2500,
					"value_mush" => $sourceItem->gem["val"] * 65536,
					"slot" => $freeSlot];
					$this->insertItem($stone, $freeSlot);
					// Remove stone from item
					$sourceItem->raw['type'] = $sourceItem->type + ($sourceItem->enchant['type'] * 16777216) + ($sourceItem->gemSlot ? 65536 : 0);
					$sourceItem->raw['value_mush'] = $sourceItem->raw['value_mush'] % 65536;
					$sourceItem->gemSlot = false;
					$sourceItem->gem["type"] = 0;
					$sourceItem->gem["val"] = 0;
					if(!$spec)
					{
						$ts[0] -= $prize[0];
						$ts[1] -= $prize[1];
						if ($ts[0] < 0 || $ts[1] < 0)
							exit();
					}
					else
					{
						$this->data["mush"] -= 10;
						if ($this->data["mush"] < 0)
							exit("&Error:need more coins");
						$GLOBALS["db"]->exec("UPDATE players SET mush = mush - 10 WHERE ID = " . $this->data["ID"]);
					}
					$GLOBALS["db"]->exec("UPDATE items SET value_mush = " . $sourceItem->raw['value_mush'] . ", type = " . $sourceItem->raw['type'] . " WHERE ID = ".$sourceItem->raw['ID']);
					break;
				case "addsocket":
					$sourceItem->raw["type"] += 65536;
					if(!$spec)
					{
						$ts[0] -= $prize[0];
						$ts[1] -= $prize[1];
						if ($ts[0] < 0 || $ts[1] < 0)
							exit();
					}
					else
					{
						$this->data["mush"] -= 25;
						if ($this->data["mush"] < 0)
							exit("&Error:need more coins");
						$GLOBALS["db"]->exec("UPDATE players SET mush = mush - 25 WHERE ID = " . $this->data["ID"]);
					}
					$GLOBALS["db"]->exec("UPDATE items SET type = type + 65536 WHERE ID = ".$sourceItem->raw['ID']);
					// Daily Quest logic (add socket)
					if($this->data["dq_type"] == 19 && $this->data["dq_current"] < $this->data["dq_outof"]) {
						$this->data["dq_current"]++;
						$GLOBALS['db']->exec("UPDATE players SET dq_current = dq_current + 1 WHERE ID = ".$this->data['ID']);
					}
					break;
			}
			$this->data["blacksmith"] = implode("/", $ts); // new blacksmith
			$GLOBALS["db"]->exec("UPDATE players SET blacksmith = '" . $this->data["blacksmith"] . "' WHERE ID = " . $this->data["ID"]);
			$pD = new Pets($this->data["pets"], $this->data["petsFed"], $this->data["petsDung"], $this->data["petsPvP"], $this->data["petsBest2"], null, $this->data["blacksmith"], $this->data["pethonor"]);
			$GLOBALS['ret'][] = "ownpets.petsSave:" . $pD->getPetsSave();
		}else if($args[0] > 100 || $args[2] > 100){
			$sourceContainer = (int)$args[0];
			$targetContainer = (int)$args[2];

			$isCopycatSource = ($sourceContainer >= 101 && $sourceContainer <= 103);
			$isCopycatTarget = ($targetContainer >= 101 && $targetContainer <= 103);
			$isDollSource = self::isDollContainer($sourceContainer);
			$isDollTarget = self::isDollContainer($targetContainer);
			$isCopycatTransfer = ($isCopycatSource || $isCopycatTarget);
			$isDollTransfer = ($isDollSource || $isDollTarget);

			if(!$isCopycatTransfer && !$isDollTransfer)
				exit("&Error:target item not found");

			$dollClassForEquip = null;
			if($isDollTarget){
				$dollClassForEquip = $this->resolveEquipClassForPlayerLikeTarget((int)$this->data['class'], $sourceItem, $targetItem);
			}

			// Assassin offhand handling for doll equipment (slot 10).
			if($isDollTarget && (int)$this->data['class'] === 4){
				if($args[3] == 10 && $sourceItem->type == 1){
					$sourceItem->type = 2;
					$targetSlot += 1;
					$targetItem = $this->getItemAtSlot($args[2], $targetSlot);
					if(isset($targetItem->type))
						$targetItem->type = 2;
				}
			}

			// If both items are set, they must be compatible.
			if($targetItem){
				if($sourceItem->type == 15){
					if($targetItem->gemSlot){
						$targetItem->setGem($sourceItem);
						$this->removeItem($args[0], $sourceItem);
						if($isCopycatTransfer && $this->hasTower()) {
							$GLOBALS['ret'][] = "owntower.towerSave:".$this->getTowerSave();
						}
						return;
					}else{
						exit('&Error:item has no socket');
					}
				}
				if($sourceItem->type != $targetItem->type)
					exit("&Error:target item not found");
				if($sourceItem->type <= 7 && $targetItem->type <= 7 && $sourceItem->forClass != $targetItem->forClass)
					exit("&Error:class cannot use this item");
			}

			/* Takilabilirlik kurallari (giyilebilir mi · kalkan mi · sinif uyar mi)
			   TEK YERDE: assertCanEquipOnCompanion(). Ayni cagri dukkandan
			   dogrudan alim dalinda da yapiliyor — orada eskiden hicbir kontrol yoktu. */
			if($isCopycatTarget || $isDollTarget)
				$this->assertCanEquipOnCompanion($sourceItem, $targetContainer, $dollClassForEquip, (int)$args[3]);
			/* Refakatciden/mankenden ESYA CIKARMA da giyilemez esya tasiyamaz
			   (bozuk veriyle olusmus bir yuva envantere sizmasin). */
			elseif($sourceItem->type > 10)
				exit("&Error:class cannot use this item");

			$sourceItem->move($args[2], $args[3], $targetSlot);
			//remove item from array, add to target array
			$this->removeItem($args[0], $sourceItem);
			$this->addItem($args[2], $sourceItem);
			if($targetItem){
				$targetItem->move($args[0], $args[1], $sourceSlot);
				$this->removeItem($args[2], $targetItem);
				$this->addItem($args[0], $targetItem);
			}
			if($isCopycatTransfer && $this->hasTower()) {
				$GLOBALS['ret'][] = "owntower.towerSave:".$this->getTowerSave();
			}
		}else if($args[2] == 12){
			//spooling items in the toilet
			// Eggs are fucked up? (Greg) - Edit: No, they're not.
			//if($sourceItem->raw['type'] == 16)
				//exit("&Error:");
			//only from equip
			if($args[0] != 2 && $args[0] != 5)
				exit('&Error:');

			// Check if toilet full today BEFORE flushing item
			if($this->toiletFullToday()) {
				exit("&Error:Toilet already full today");
			}

			if($sourceItem->raw['value_silver'] <= 0)
				exit("&Error:items cannot be flushed twice");
			if($sourceItem->type <= 10)
				$sourceItem->flush($this->data['lvl']);
			else{
				// Just keep the item, flushed of course
				$sourceItem->raw['value_silver'] = 0;
				$GLOBALS['db']->exec("UPDATE items SET value_silver = 0 WHERE ID = ".$sourceItem->raw['ID']);
			}
			
			$reqExp = Account::getWcRequiredExp($this->data['wcaura']);
			//dennis wc xp boost
			//$this->data['wcexp'] += 25;
			if ($GLOBALS["currSpecialSub"] == 1055 || $GLOBALS["currSpecialSub"] == 1153 || $GLOBALS["currSpecialSub"] == 33564 || $GLOBALS["currSpecialSub"] == 2820 || $GLOBALS["currSpecialSub"] == 41495 || $GLOBALS["currSpecialSub"] == 21020 || $GLOBALS["currSpecialSub"] == 41820 || $GLOBALS["currSpecialSub"] == 84245) {
				$this->data['wcexp'] += 50;
				$wcdate = $GLOBALS["CURRTIME"]; // Zeitstempel auf das aktuelle Datum setzen
			} else {
				$this->data['wcexp'] += 25;
				$wcdate = $GLOBALS["CURRTIME"]; // Zeitstempel auf das aktuelle Datum setzen
			}
			if($this->data['wcexp'] > $reqExp) {
				$this->data['wcexp'] = $reqExp;
			}
			$increase = "";
			if($this->data["dq_type"] == 20 && $this->data["dq_current"] < $this->data["dq_outof"]) {
				$increase = ", dq_current = dq_current + 1";
				$this->data["dq_current"]++;
			}
			$GLOBALS['db']->exec("UPDATE players SET wcexp = ".$this->data['wcexp'].", wcdate = ".$wcdate."$increase WHERE ID = ".$this->data['ID']);
			$GLOBALS['ret'][] = "toilettfull:1";
		}else if($args[2] == 13) {
			// Moving item into pets by Greg (Feeding / Unlocking a pet)
			$now = Misc::getNow();
			//only from equip
			if($args[0] != 2 && $args[0] != 5) {
				exit('&Error:');
			}
			if($sourceItem->type != 16) { // Invalid item
				exit('&Error:this is not an egg');
			}
			// First, load pets' data
			$pD = new Pets($this->data["pets"], $this->data["petsFed"], $this->data["petsDung"], $this->data["petsPvP"], $this->data["petsBest2"], null, $this->data["blacksmith"], $this->data["pethonor"]);
			$pet = $pD->getPetStats($args[3]);
			if($sourceItem->id > 30 && $sourceItem->id < 36) {
				// Feeding pet
				if($pet[0] == 0) { // Don't have pet
					exit('&Error:this pet is not in your collection');
				}
				if ($pet[0] >= 100) // Pet max 100
					exit("&Error:pet is maxed out");
				$petFed = isset($pD->fedData[$args[3] - 1]) ? $pD->fedData[$args[3] - 1] : [0, 0];
				if($petFed[0] >= 3 && $petFed[1] == $now) { // Pet fed max today
					exit('&Error:pet is not hungry');
				}
				$it_c = $sourceItem->id - 30;
				if($pet[1] != $it_c) { // Wrong class? IDK
					exit('&Error:');
				}
				$pD->petData[$args[3] - 1] += 1; // Add level to pet
				// Fed++
				if($petFed[1] != $now)
				{
					$petFed[0] = 1;
					$petFed[1] = $now;
				}
				else
					$petFed[0]++;
				$pD->fedData[$args[3] - 1] = $petFed;
				
				// Daily Quest logic (pet feeding)
				if($this->data["dq_type"] == 4 && $this->data["dq_current"] < $this->data["dq_outof"]) {
					$this->data["dq_current"]++;
					$GLOBALS['db']->exec("UPDATE players SET dq_current = dq_current + 1 WHERE ID = ".$this->data['ID']);
				}
				
				$unlock = $args[3] - 1;
			}else if($sourceItem->id > 0 && $sourceItem->id < 16) {
				// Unlocking a pet with normal/rare egg
				$rare = false;
				$item = $sourceItem->id;
				if($item > 10) {
					$rare = true;
					$item -= 10;
				}
				$base = ($item - 1) * 20;
				$unlock = 0;
				$unlockable = $pD->petsUnlockable($item);
				if(count($unlockable) == 0)
					exit("Success:");
				if($pD->petData[$base] == 0 || $pD->petData[$base + 1] == 0 || $pD->petData[$base + 2] == 0)
				{
					$rand = rand(0, 2);
					while($pD->petData[$base + $rand] != 0)
						$rand = rand(0, 2);
					$unlock = $base + $rand;
				}
				else if(!$rare)
				{
					$unlockable = $pD->petsUnlockable($item, 0, 13);
					if(count($unlockable) == 0)
						exit("Success:");
					$unlock = $unlockable[rand(0, (count($unlockable) - 1))];
				}
				else if($rare)
				{
					$unlockable = $pD->petsUnlockable($item, 14, 17);
					if(count($unlockable) == 0)
						$unlockable = $pD->petsUnlockable($item, 0, 17);
					if(count($unlockable) == 0)
						exit("Success:");
					$unlock = $unlockable[rand(0, (count($unlockable) - 1))];
				}
				$pD->petData[$unlock] = 1;
			}else if($sourceItem->id == 21) {
				$unlockable = [];
				for($i = 0; $i <= 4; $i++)
				{
					$base = $i * 20;
					if ($pD->petData[$base + 18] == 0)
						$unlockable[] = $base + 18;
					else if($pD->petData[$base + 19] == 0)
						$unlockable[] = $base + 19;
				}
				if(count($unlockable) == 0)
					exit("Success:");
				$unlock = $unlockable[rand(0, (count($unlockable) - 1))];
				$pD->petData[$unlock] = 1;
			}else{
				exit("&Error:item does not belong here");
			}
			$petData = implode("/", $pD->petData);
			$fedData = json_encode($pD->fedData);
			$GLOBALS['db']->exec("UPDATE players SET pets = '$petData', petsFed = '$fedData' WHERE ID = {$this->data["ID"]};DELETE FROM items WHERE ID = ".$sourceItem->raw['ID']);
			$this->removeItem($args[0], $sourceItem); // Remove item
			$pD->recountBest(); // Recount best pet
			$GLOBALS['ret'][] = "petsHatchIndex:".($unlock + 1);
			$GLOBALS['ret'][] = "petsdefensetype:" . $pD->pvpData[0][1];
			$GLOBALS['ret'][] = "ownpets.petsSave:" . $pD->getPetsSave();
		}else if($args[2] == 11) {
			// Donating to witch by Greg
			/* ★ WITCHES' DANCE (2026-08-09) — olay açıkken kazan HER ekipmanı kabul eder.
			   Normalde cadı günde tek bir eşya TÜRÜ ister (`witch.event`, 1..10 döngüsü)
			   ve başka tür atılırsa istek sessizce yutulurdu. Oyuncunun bildirdiği
			   "sadece silah kabul ediyor" tam olarak buydu: o gün `witch.event == 1`
			   (silah) idi ve olay bayrağı hiçbir yerde okunmuyordu.
			   Bayrak kaynağı `$currSpecialSub` bit 6 — bkz. sf/eventcore.php. */
			$witchDance = function_exists("sf_event_on") && sf_event_on("witch");
			if(!$witchDance && $sourceItem->type != $this->witch['event'])
				exit("Success:"); // Not the type
			/* Olay açıkken bile kazan yalnız GİYİLEBİLİR eşya alır (tür 1..10);
			   iksir/anahtar/kaynak gibi şeyler kazana atılamaz. */
			if($witchDance && ((int)$sourceItem->type < 1 || (int)$sourceItem->type > 10))
				exit("Success:");
			// Set fill lvl
			$this->witch['fill']++;
			$sql = "UPDATE witch SET fill = fill + 1";
			$GLOBALS['db']->exec($sql);
			// Add gold
			$gold = $sourceItem->raw['value_silver'] * 2;
			$this->data['silver'] += $gold;
			$increase = "";
			if ($sourceItem->isEpic){
				if($this->data["dq_type"] == 17 && $this->data["dq_current"] < $this->data["dq_outof"]) {
					$increase = ", dq_current = dq_current + 1";
					$this->data["dq_current"]++;
				}
			}
			$sql = "UPDATE players SET silver = '{$this->data['silver']}'$increase WHERE ID = '{$this->data['ID']}'";
			$GLOBALS['db']->exec($sql);
			$GLOBALS['ret'][] = "witch.witchData:9/{$this->getWitchData()}/1452384000/0/1402139157/9/6/51/1387968268/0/61/1389353441/5/31/1390907951/8/101/1392626428/1/71/1394196822/2/41/1396169319/4/81/1398237044/7/11/1400137421/3/91/1402139201/0/0/0/0/0/0/0/0/0/0/0/0/0/0/0/";
			$this->removeItem($args[0], $sourceItem); // Remove item
			$GLOBALS['db']->exec("DELETE FROM items WHERE ID = ".$sourceItem->raw['ID']);
		}
	}
	public function useItem($args, $sourceItem, $targetItem){
    switch($sourceItem->type){
      case 11:
    $itemId = (int) $sourceItem->raw['item_id'];

		$shadowDungeonIndex = class_exists('Misc') ? (int)Misc::shadowDungKeyRestore($itemId) : 0;
		if ($shadowDungeonIndex >= 1 && $shadowDungeonIndex <= 28) {
			$keyName = "Shadow Dungeon Key " . $shadowDungeonIndex;

			$requiredShadowSlots = (isset($GLOBALS['maxDungeonsShadow']) ? (int)$GLOBALS['maxDungeonsShadow'] : 28) + 1;
			if ($requiredShadowSlots < 29) $requiredShadowSlots = 29;

			$qry = $GLOBALS['db']->query("SELECT shadowdungeons FROM players WHERE ID = ".$this->data['ID']);
			$row = $qry->fetch(PDO::FETCH_ASSOC);
			$shadowDungeons = [];
			if (!empty($row['shadowdungeons'])) {
				$decoded = json_decode($row['shadowdungeons'], true);
				if (is_array($decoded)) {
					$shadowDungeons = $decoded;
				}
			}

			if (!is_array($shadowDungeons)) $shadowDungeons = [];
			if (count($shadowDungeons) < $requiredShadowSlots) {
				$shadowDungeons = array_pad($shadowDungeons, $requiredShadowSlots, -1);
			}

			$currentShadowState = isset($shadowDungeons[$shadowDungeonIndex])
				? (int)$shadowDungeons[$shadowDungeonIndex]
				: -1;
			if ($currentShadowState >= 0) {
				$GLOBALS['ret'][] = "Success:$keyName -> Shadow Dungeon $shadowDungeonIndex ist bereits freigeschaltet.";
				return; // Never regress live progress back to the pending state.
			}
			$shadowDungeons[$shadowDungeonIndex] = -2;

			$newJson = json_encode($shadowDungeons, JSON_NUMERIC_CHECK);
			$stmt = $GLOBALS['db']->prepare("UPDATE players SET shadowdungeons = ? WHERE ID = ?");
			$stmt->execute([$newJson, $this->data['ID']]);
			$this->data['shadowdungeons'] = $newJson;

			$GLOBALS['db']->exec('DELETE FROM items WHERE ID = '.(int)$sourceItem->raw['ID']);
			$this->removeItem($args[0], $sourceItem);

			// ★ SHADOW 1:1 — light sıralaması (dungInternalToClient) UYGULANMAZ; uygulanırsa
			//   animasyona yanlış numara gider, ACK eşleşmez ve dungeon `-2`'de asılı kalır.
			$this->contextualResponseBuffer[] = 'unlockfeature:31/' . (int)$shadowDungeonIndex;

			$GLOBALS['ret'][] = "Success:$keyName benutzt -> Shadow Dungeon $shadowDungeonIndex freigeschaltet!";
			return;
		}

		if ($itemId != 20 && !($itemId > 29 && $itemId < 43)) {
			$dungeonIndex = class_exists('Misc') ? (int)Misc::dungKeyRestore($itemId) : (int)$itemId;
			if ($dungeonIndex >= 1 && $dungeonIndex <= 28) {
				$keyName = "Dungeon Key " . $dungeonIndex;

				$requiredLightSlots = (isset($GLOBALS['maxDungeonsLight']) ? (int)$GLOBALS['maxDungeonsLight'] : 28) + 1;
				if ($requiredLightSlots < 29) $requiredLightSlots = 29;

				// load from DB
				$qry = $GLOBALS['db']->query("SELECT lightdungeons FROM players WHERE ID = ".$this->data['ID']);
				$row = $qry->fetch(PDO::FETCH_ASSOC);
				$lightDungeons = [];
				if (!empty($row['lightdungeons'])) {
					$decoded = json_decode($row['lightdungeons'], true);
					if (is_array($decoded)) {
						$lightDungeons = $decoded;
					}
				}

				if (!is_array($lightDungeons)) $lightDungeons = [];
				if (count($lightDungeons) < $requiredLightSlots) {
					$lightDungeons = array_pad($lightDungeons, $requiredLightSlots, -1);
				}
				if (!isset($lightDungeons[1])) $lightDungeons[1] = 0;

				$currentLightState = isset($lightDungeons[$dungeonIndex])
					? (int)$lightDungeons[$dungeonIndex]
					: -1;
				if ($currentLightState >= 0) {
					$GLOBALS['ret'][] = "Success:$keyName -> Dungeon $dungeonIndex ist bereits freigeschaltet.";
					return; // A duplicate/legacy key must never reset completed progress.
				}
				$lightDungeons[$dungeonIndex] = -2;

				$newJson = json_encode($lightDungeons, JSON_NUMERIC_CHECK);
				$stmt = $GLOBALS['db']->prepare("UPDATE players SET lightdungeons = ? WHERE ID = ?");
				$stmt->execute([$newJson, $this->data['ID']]);
				$this->data['lightdungeons'] = $newJson;

				$GLOBALS['db']->exec('DELETE FROM items WHERE ID = '.(int)$sourceItem->raw['ID']);
				$this->removeItem($args[0], $sourceItem);

				// unlockfeature:30 expects dungeon unlock-number mapping
				// (e.g. internal dungeon 13 => client value 22).
				$ufValue = class_exists('Misc')
					? (int)Misc::dungInternalToClient($dungeonIndex)
					: (int)$dungeonIndex;
				$this->contextualResponseBuffer[] = 'unlockfeature:30/' . (int)$ufValue;

				$GLOBALS['ret'][] = "Success:$keyName benutzt -> Dungeon $dungeonIndex freigeschaltet!";
				return;
			}
		}

			// Für andere item_id Werte (Mirror, WC Aura, etc.)
			if($sourceItem->raw['item_id'] > 29 && $sourceItem->raw['item_id'] < 43) {
				// Mirror
				if($this->data['mirror'] >= 13) {
					break; // Mirror full
				}
				// Update mirror
				$sql = "UPDATE players SET mirror = mirror + 1 WHERE ID = '{$this->data['ID']}'";
				$GLOBALS['db']->exec($sql);
				$this->data['mirror']++;
				// Remove item
				$GLOBALS['db']->exec('DELETE FROM items WHERE ID = '.$sourceItem->raw['ID']);
				$this->removeItem($args[0], $sourceItem);
				
				// renew setzen
				$GLOBALS['db']->exec("UPDATE players SET renew = 1 WHERE ID = " . $this->data['ID']);
			}
			else if($sourceItem->raw["item_id"] == 20) {
			// WC Key - remove item first
			$GLOBALS['db']->exec('DELETE FROM items WHERE ID = '.$sourceItem->raw['ID']);
			$this->removeItem($args[0], $sourceItem);
			
			// If wcaura already > 0, player already used WC before - just renew
			if($this->data['wcaura'] > 0) {
				$ret[] = "ownplayersave.playerSave:".$this->getPlayerSave();
				
				// renew setzen
				$GLOBALS['db']->exec("UPDATE players SET renew = 1 WHERE ID = " . $this->data['ID']);
				
				break;
			}    
			
			// First time using WC key - trigger unlock animation!
			$this->data['wcaura'] = 1;
			// Update WC
			$sql = "UPDATE players SET wcaura = 1 WHERE ID = '{$this->data['ID']}'";
			$GLOBALS['db']->exec($sql);
			$GLOBALS['RENEW'] = true;
			
			// Trigger WC unlock animation
			// Manual buffer (Race Condition Fix: State is already 1, unlockFeature won't catch it)
			$this->contextualResponseBuffer[] = 'unlockfeature:3/1';
			error_log("WC UNLOCK: Triggered animation for player " . $this->data['ID']);
		}	
			break;
			case 12:
				// Luckycoin reward item
				if ((int)$sourceItem->raw['item_id'] === 22) {
					$luckycoinAmount = max(1, (int)($sourceItem->raw['a4'] ?? 1));
					$GLOBALS['db']->exec("UPDATE players SET luckycoin = luckycoin + $luckycoinAmount WHERE ID = ".$this->data['ID']);
					$this->data['luckycoin'] = (int)$this->data['luckycoin'] + $luckycoinAmount;
					$GLOBALS['db']->exec('DELETE FROM items WHERE ID = '.$sourceItem->raw['ID']);
					$this->removeItem($args[0], $sourceItem);
					break;
				}
				//elixirs
				for($i = 1; $i <= 3; $i++) {
					if($this->data["potion_type$i"] == $sourceItem->raw['item_id'] && $this->data["potion_dur$i"] >= $GLOBALS["CURRTIME"]){
						$this->data["potion_dur$i"] += $sourceItem->raw['a4'] * 3600;
						$GLOBALS['db']->exec("UPDATE players SET potion_dur$i = ".$this->data["potion_dur$i"]." WHERE ID = ".$this->data['ID']);
						$GLOBALS['db']->exec('DELETE FROM items WHERE ID = '.$sourceItem->raw['ID']);
						$this->removeItem($args[0], $sourceItem);
						break 2;
					}
				}
				for($i = 1; $i <= 3; $i++){
					if($this->data["potion_dur$i"] < $GLOBALS["CURRTIME"]){
						//if there is no potion in this slot (if expired basicaly)
						$this->data["potion_dur$i"] = $sourceItem->raw['a4'] * 3600 + $GLOBALS["CURRTIME"];
						$this->data["potion_type$i"] = $sourceItem->raw['item_id'];
						$GLOBALS['db']->exec("UPDATE players SET potion_dur$i = ".$this->data["potion_dur$i"].", potion_type$i = ".$this->data["potion_type$i"]." WHERE ID = ".$this->data['ID']);
						$GLOBALS['db']->exec('DELETE FROM items WHERE ID = '.$sourceItem->raw['ID']);
						$this->removeItem($args[0], $sourceItem);
						break 2;
					}
				}
				exit("&Error:no potion downgrade");
				break;
			case 13:
				//klaser
				$this->album = new Album(Album::getDefaultData(), 0, $this->data['ID']);
				foreach($this->equip as $item)
					$this->album->addItem($item);
				foreach($this->backpack as $item)
					$this->album->addItem($item);
				foreach($this->fortressBackpack as $item)
					$this->album->addItem($item);
				foreach($this->copycatEquip as $cceq)
					foreach($cceq as $item)
						$this->album->addItem($item);
				$this->album->encode();
				$firstTime = ($this->data['album'] < 0);
				if ($firstTime) {
					$this->data['album'] = -2;
				} else {
					$this->data['album'] = $this->album->count;
				}
				$this->removeItem($args[0], $sourceItem);
				$GLOBALS['ret'][] = 'scrapbook.r:'.$this->album->data;
				$GLOBALS['db']->exec('DELETE FROM items WHERE ID = '.$sourceItem->raw['ID']);
				$GLOBALS['db']->exec('UPDATE players SET album = '.$this->data['album'].', album_data = "'.$this->album->data.'" WHERE ID = '.$this->data['ID']);
				break;
			case 15:
				//gems
				if($targetItem){
					if($targetItem->gemSlot){
						$targetItem->setGem($sourceItem);
						$this->removeItem($args[0], $sourceItem);
					}else{
						exit('&Error:item has no socket');
					}
				}
				break;
			case 16 :
				// Eggs by Greg
				$pD = new Pets();
				if($sourceItem->id == 22) {
					// Generate random pets
					$pD->petData[rand(0, 2)] = 1;
					$pD->petData[rand(20, 22)] = 1;
					$pD->petData[rand(40, 42)] = 1;
					$pD->petData[rand(60, 62)] = 1;
					$pD->petData[rand(80, 82)] = 1;
					$this->removeItem($args[0], $sourceItem); // Remove source item
					$petData = implode("/", $pD->petData);
					$rand = rand(1, 5);
					$pD->recountBest(); // Recount best pet
					$GLOBALS['db']->exec("UPDATE players SET pets = '$petData' WHERE ID = {$this->data["ID"]};DELETE FROM items WHERE ID = ".$sourceItem->raw['ID']);
					$GLOBALS['ret'][] = "ownpets.petsSave:" . $pD->getPetsSave(); // Echo data
				}else if($sourceItem->id > 0 && $sourceItem->id < 16) {
					$this->moveItem([$args[0], $args[1], 13, 1]); // Do it at move item thx :)
				}
			default:
				break;
			case 18: // Heart of Darkness (Underworld key)
				$qry = $GLOBALS['db']->prepare('SELECT 1 FROM underworld WHERE owner = :owner LIMIT 1');
				$qry->bindParam(':owner', $this->data['ID']);
				$qry->execute();
				$hasUnderworld = ($qry->rowCount() > 0);

				if(!$hasUnderworld) {
					// Consume key only on first successful unlock.
					$GLOBALS['db']->exec('DELETE FROM items WHERE ID = '.$sourceItem->raw['ID']);
					$this->removeItem($args[0], $sourceItem);
					$sql = "INSERT INTO underworld(owner, soul) VALUES(".$this->data['ID'].", ".$GLOBALS["uwStartingSoul"].")";
					$GLOBALS['db']->exec($sql);
				}

				$GLOBALS['RENEW'] = true;
				$uw = new Underworld($this->data["ID"]);
				$GLOBALS['ret'][] = "owntower.towerSave:".$this->getTowerSave($uw);
				$GLOBALS['ret'][] = "underworldprice.underworldPrice(10):".$uw->getUpgradePrice();
				$GLOBALS['ret'][] = "underworldupgradeprice.underworldupgradePrice(3):".$uw->getUnitUpgradePrice();
				$GLOBALS['ret'][] = "underworldmaxsouls:".$uw->getMaxSouls();
				$this->contextualResponseBuffer[] = 'unlockfeature:4/1';
				break;
				case 19: // Wheel v2
					// Remove item
					$GLOBALS['db']->exec('DELETE FROM items WHERE ID = '.$sourceItem->raw['ID']);
					$this->removeItem($args[0], $sourceItem);
					$GLOBALS['RENEW'] = true;
					if($this->data['wheel'] == 1) { // Wheel v2 already unlocked
						$ret[] = "ownplayersave.playerSave:".$this->getPlayerSave();
						break;
					}
					// Unlock wheel v2
					$this->data['wheel'] = 1;
					$GLOBALS['db']->exec("UPDATE players SET wheel = ".$this->data['wheel']." WHERE ID = ".$this->data['ID']);
					$this->contextualResponseBuffer[] = 'unlockfeature:2/1';
					$GLOBALS['RENEW'] = true;
					break;
			case 20: // Alter Ego (Mannequin / Copycat unlock)
				if((int)$sourceItem->raw['item_id'] !== 1)
					break;

				// Consume item first (same behavior as other feature keys).
				$GLOBALS['db']->exec('DELETE FROM items WHERE ID = '.$sourceItem->raw['ID']);
				$this->removeItem($args[0], $sourceItem);
				$GLOBALS['RENEW'] = true;
				$this->setAlterEgoUnlocked(true);
				$this->queueDollResponse();
				// Alter Ego must never change Tower progress/state.
				if($this->hasTower()) {
					$this->contextualResponseBuffer[] = "owntower.towerSave:".$this->getTowerSave();
				}
				break;
		}
	}
	/**
	 * Refakatci (101..103) / manken (104) yuvasina TAKILABILIRLIK dogrulamasi.
	 *
	 * ★ 2026-08-09: bu kurallar `moveItem()` icinde YALNIZCA envanter-ici tasima
	 *   dalinda (`$args[0] > 100 || $args[2] > 100`) uygulaniyordu. Ama DUKKANDAN
	 *   DOGRUDAN refakatciye alim daha ONCEKI bir dala (`$args[0] == 3 || == 4`)
	 *   dusuyor ve `else if` zinciri oraya hic varmiyordu ⇒ satin alma HICBIR
	 *   kontrolden gecmiyordu. Sonuc: iksir (tur 12) kask yuvasina takilabiliyor,
	 *   kalkan refakatciye giriyor, baska sinifin esyasi kabul ediliyordu.
	 *   Kurallar tek yere alindi; iki dal da burayi cagiriyor.
	 *
	 * Ihlalde `exit()` eder — cagiran tarafta ek kontrol gerekmez.
	 *
	 * @param Item      $sourceItem      takilmak istenen esya
	 * @param int       $targetContainer 101..103 refakatci · 104 manken
	 * @param int|null  $dollClassForEquip manken icin onceden cozulmus sinif (varsa)
	 */
	/**
	 * `slot < 0` kalmis YETIM esya satirlarini bos bir canta yuvasina tasir.
	 *
	 * Bu satirlar `Item::getItemSlot()` icindeki `$slot--` yuzunden olusuyor:
	 * switch'te ele alinmayan bir hedef kabi geldiginde yuva hesabi yapilmiyor ve
	 * `$args[3] = 0` ise sonuc **-1** kaliyor. Esya kaybolmuyor ama:
	 *   · `setPlayerData()` onu "canta" sayiyor (`slot >= 10` degil → else dali),
	 *   · `getPlayerSave()` icinde `(-1 * 12) + 168 = 156` = **ekipman 9. yuvasi**
	 *     ile carpisip karakter ekranini bozuyor (bkz. oradaki not).
	 *
	 * Gorunum tarafi zaten korumaya alindi; bu yordam KAYNAGI temizler.
	 * Bos canta yuvasi yoksa satira DOKUNULMAZ — esya asla silinmez.
	 *
	 * @return int tasinan satir sayisi
	 */
	public function repairOrphanItemSlots(){
		$db = $GLOBALS['db'];
		$pid = (int)$this->data['ID'];
		$orphans = $db->query("SELECT ID FROM items WHERE owner = $pid AND slot < 0 ORDER BY ID")
			->fetchAll(PDO::FETCH_COLUMN);
		if(empty($orphans))
			return 0;

		// Dolu canta yuvalari (DB slot 0..9)
		$used = $db->query("SELECT slot FROM items WHERE owner = $pid AND slot BETWEEN 0 AND 9")
			->fetchAll(PDO::FETCH_COLUMN);
		$used = array_map('intval', $used);
		$free = array_values(array_diff(range(0, self::BACKPACK_SLOTS - 1), $used));

		$moved = 0;
		$stmt = $db->prepare("UPDATE items SET slot = :slot WHERE ID = :id AND slot < 0");
		foreach($orphans as $id){
			if(empty($free))
				break; // yer yok → dokunma, kaybetmektense gizli kalsin
			$slot = array_shift($free);
			$stmt->execute([':slot' => $slot, ':id' => (int)$id]);
			$moved += $stmt->rowCount();
		}
		if($moved > 0 && function_exists('sf_log_game_event')){
			sf_log_game_event('items.orphan_slot_repaired', ['player_id' => $pid, 'moved' => $moved]);
		}
		return $moved;
	}
	/**
	 * Alter Ego (manken) ozelligi acik mi?  `settings.php` → `$alterEgoEnabled`.
	 * Ayar yoksa KAPALI sayilir (guvenli varsayilan).
	 */
	public static function alterEgoEnabled(){
		return !empty($GLOBALS['alterEgoEnabled']);
	}

	/**
	 * Manken yuvalarinda (DB slot 80..89) kalmis esyalari oyuncuya GERI verir.
	 *
	 * Ozellik kapatildiginda cagrilir. Swap yapmis bir oyuncunun techizati manken
	 * yuvalarinda duruyor olabilir; ozellik gizlenirse o esyalara bir daha
	 * ULASILAMAZDI. Once esyanin KENDI ekipman yuvasi denenir (80+i → 10+i),
	 * doluysa bos bir canta yuvasina konur. Yer yoksa satira DOKUNULMAZ —
	 * esya hicbir kosulda silinmez.
	 *
	 * @return int tasinan satir sayisi
	 */
	public function rescueDollItems(){
		$db = $GLOBALS['db'];
		$pid = (int)$this->data['ID'];
		$rows = $db->query("SELECT ID, slot FROM items WHERE owner = $pid AND slot BETWEEN 80 AND 89 ORDER BY slot")
			->fetchAll(PDO::FETCH_ASSOC);
		if(empty($rows))
			return 0;

		$usedEquip = array_map('intval', $db->query(
			"SELECT slot FROM items WHERE owner = $pid AND slot BETWEEN 10 AND 19")->fetchAll(PDO::FETCH_COLUMN));
		$usedBag = array_map('intval', $db->query(
			"SELECT slot FROM items WHERE owner = $pid AND slot BETWEEN 0 AND 9")->fetchAll(PDO::FETCH_COLUMN));
		$freeBag = array_values(array_diff(range(0, self::BACKPACK_SLOTS - 1), $usedBag));

		$moved = 0;
		$stmt = $db->prepare("UPDATE items SET slot = :slot WHERE ID = :id");
		foreach($rows as $r){
			$equipSlot = 10 + ((int)$r['slot'] - 80);   // 80..89 → 10..19
			if(!in_array($equipSlot, $usedEquip, true)){
				$target = $equipSlot;
				$usedEquip[] = $equipSlot;
			}elseif(!empty($freeBag)){
				$target = array_shift($freeBag);
			}else{
				continue; // yer yok → birak, kaybetme
			}
			$stmt->execute([':slot' => $target, ':id' => (int)$r['ID']]);
			$moved += $stmt->rowCount();
		}
		if($moved > 0 && function_exists('sf_log_game_event')){
			sf_log_game_event('items.doll_items_rescued', ['player_id' => $pid, 'moved' => $moved]);
		}
		return $moved;
	}
	private function canEquipOnDoll($sourceItem, $dollClassForEquip = null, $targetSlotNo = null){
		$type = (int)$sourceItem->type;
		if($type < 1 || $type > 10)
			return false;

		$rawBaseType = (int)($sourceItem->raw['type'] ?? $type) % 65536;
		$playerClass = (int)$this->data['class'];
		$isWarriorShield = ($playerClass === 1 && $rawBaseType === 2);
		$isAssassinOffhand = ($playerClass === 4 && $rawBaseType === 1);
		if($type === 2 && !$isWarriorShield && !$isAssassinOffhand)
			return false;
		if((int)$targetSlotNo === 10 && !$isWarriorShield && !$isAssassinOffhand)
			return false;

		if($dollClassForEquip === null)
			$dollClassForEquip = $this->resolveEquipClassForPlayerLikeTarget($playerClass, $sourceItem, null);
		return $type > 7 || (int)$sourceItem->forClass === (int)$dollClassForEquip;
	}
	private function assertCanEquipOnCompanion($sourceItem, $targetContainer, $dollClassForEquip = null, $targetSlotNo = null){
		$targetContainer = (int)$targetContainer;
		$isCopycat = ($targetContainer >= 101 && $targetContainer <= 103);
		$isDoll    = self::isDollContainer($targetContainer);
		if(!$isCopycat && !$isDoll)
			return;
		/* Ozellik kapaliyken mankene esya TASINAMAZ. Client sekmeyi zaten
		   cizmiyor ama act elle de gonderilebilir; esyanin gorunmez bir yuvaya
		   kacmasini burada engelliyoruz. */
		if($isDoll && !self::alterEgoEnabled())
			exit("&Error:target item not found");

		$type = (int)$sourceItem->type;

		// 1) Yalniz GIYILEBILIR esya (tur 1..10). Iksir/anahtar/mucevher/kaynak giremez.
		if($type < 1 || $type > 10)
			exit("&Error:class cannot use this item");

		// 2) Refakatci KALKAN kullanamaz (manken kullanabilir).
		if($isCopycat && $type == 2)
			exit("&Error:class cannot use this item");

		/* Slot 10 exists only for Warrior shields and Assassin offhand weapons;
		   classed armour/weapons must use the player's exact base-class pool. */
		if($isDoll && !$this->canEquipOnDoll($sourceItem, $dollClassForEquip, $targetSlotNo))
			exit("&Error:class cannot use this item");

		// 3) Sinif uyumu — silah/zirh parcalari (tur 1..7) icin.
		if($isCopycat){
			$idx = $targetContainer - 101;
			if(!isset($this->copycats[$idx]))
				exit("&Error:target item not found");
			if($type <= 7 && $sourceItem->forClass != $this->copycats[$idx]->class)
				exit("&Error:class cannot use this item");
		}
	}
	public function getItemAtSlot($source, $rawSlot){
		//sources
		//equip = 1 ?
		//backpack = 2, 
		//fortress backpack = 5;
		//shops = 3/4
		switch($source){
			case 1:
				//moved to Item::getItemSlot
				//if($type > 0)
				//	$rawSlot = Item::getItemSlot($source, $rawSlot, $type);
				foreach($this->equip as $item)
					if($rawSlot == $item->raw['slot'])
						return $item;
				break;
			case 2:
				foreach($this->backpack as $item)
					if($rawSlot == $item->raw['slot'])
						return $item;
				break;
			case 3:
			case 4:
				foreach($this->shops as $item)
					if($rawSlot == $item->raw['slot'])
						return $item;
				break;
			case 5:
				foreach($this->fortressBackpack as $item)
					if($rawSlot == $item->raw['slot'])
						return $item;
				break;
			case 101:
			case 102:
			case 103:
				$source-=101;
				foreach($this->copycats[$source]->equip as $item)
					if($rawSlot == $item->raw['slot'])
						return $item;
				break;
			case 301:
			case 104:
				foreach(($this->dollEquip ?? []) as $item)
					if($rawSlot == $item->raw['slot'])
						return $item;
				break;
		}
		return null;
	}
	//used in moveItem
	private function addItem($target, $item){
		switch($target){
			case 1:
				$this->equip[] = $item;
				break;
			case 2:
				$this->backpack[] = $item;
				break;
			case 3:
			case 4:
				$this->shops[] = $item;
				break;
			case 5:
				$this->fortressBackpack[] = $item;
				break;
			case 101:
			case 102:
			case 103:
				$target-=101;
				$this->copycatEquip[$target][] = $item;
				$this->copycats[$target]->equip[] = $item;
				break;
			case 301:
			case 104:
				$this->dollEquip[] = $item;
				break;
		}
	}
	//used in moveItem
	public function removeItem($source, $item){
		switch($source){
			case 1:
				for($i = 0; $i < count($this->equip); $i++){
					if($this->equip[$i]->raw['ID'] == $item->raw['ID'])
						unset($this->equip[$i]);
				}
				break;
			case 2:
				for($i = 0; $i < count($this->backpack); $i++){
					if($this->backpack[$i]->raw['ID'] == $item->raw['ID']){
						unset($this->backpack[$i]);
						$this->backpack = array_values($this->backpack);
					}
				}
				break;
			case 3:
			case 4:
				for($i = 0; $i < count($this->shops); $i++){
					if($this->shops[$i]->raw['ID'] == $item->raw['ID']){
						unset($this->shops[$i]);
						$this->shops = array_values($this->shops);
					}
				}
				break;
			case 5:
				for($i = 0; $i < count($this->fortressBackpack); $i++){
					if($this->fortressBackpack[$i]->raw['ID'] == $item->raw['ID']){
						unset($this->fortressBackpack[$i]);
						$this->fortressBackpack = array_values($this->fortressBackpack);
					}
				}
				break;
			case 101:
			case 102:
			case 103:
				$source-=101;
				for($i = 0; $i < count($this->copycats[$source]->equip); $i++){
					if($this->copycats[$source]->equip[$i]->raw['ID'] == $item->raw['ID']){
						// unset($this->copycatEquip[$source][$i]);
						// $this->copycatEquip[$source] = array_values($this->copycatEquip);
						unset($this->copycats[$source]->equip[$i]);
						$this->copycats[$source]->equip = array_values($this->copycats[$source]->equip);
					}
				}
				break;
			case 301:
			case 104:
				for($i = 0; $i < count($this->dollEquip); $i++){
					if($this->dollEquip[$i]->raw['ID'] == $item->raw['ID']){
						unset($this->dollEquip[$i]);
						$this->dollEquip = array_values($this->dollEquip);
					}
				}
				break;
		}
	}
	//inserts item into a free slot, adds to db
	//params: items - raw values for db, 
	//slot - if have target slot, if you checked wether or not there is a free slot before using this function 
	//returns item object
	public function insertItem($item, $slot = false){
		if($slot === false)
			$item['slot'] = $this->getFreeBackpackSlot();
		else
			$item['slot'] = $slot;
		$itemObject = new Item($item, $this->class);
		if($item['slot'] < 5)
			$this->backpack[] = $itemObject;
		else{
			$this->fortressBackpack[] = $itemObject;
			$GLOBALS['ret'][] = "fortresschest.item(".$this->getFortressBackpackSize()."):".$this->getFortressBackpackSave();
		}
		$GLOBALS['db']->exec("INSERT INTO items(owner, slot, type, item_id, dmg_max, dmg_min, a1, a2, a3, a4, a5, a6, value_silver, value_mush)
			VALUES(".$this->data['ID'].", $item[slot], $item[type], $item[item_id], $item[dmg_max], $item[dmg_min], $item[a1], $item[a2], $item[a3], $item[a4], $item[a5], $item[a6], $item[value_silver], $item[value_mush])");
		// ★ LEGENDARY KOLEKSİYONU (Faz 9): `Album::addItem` yalnız DÖVÜŞ ve DÜKKAN
		//   yollarında çağrılıyor (req.php 6902/7006/7136, account.php 1981) — maden,
		//   tuvalet, çark gibi yollar oradan GEÇMİYOR. Bu yüzden kayıt, eşyanın oyuncuya
		//   girdiği GENEL noktaya da bağlandı. `INSERT IGNORE` olduğu için tekrar zararsız.
		if (function_exists('sf_leg_record')) {
			sf_leg_record($GLOBALS['db'], (int) $this->data['ID'], $item);
		}
		return $itemObject;
	}
	//returns raw backpack slot
	public function getFreeBackpackSlot(){
		$bool = [true, true, true, true, true];
		//look at backpack first
		$size = count($this->backpack);
		if($size < 5){
			foreach($this->backpack as $item)
				$bool[$item->slot] = false;
			for($i = 0; $i < 5; $i++)
				if($bool[$i] == true)
					return $i;
		}
		//if nothing found, look at fortress backpack
		$size = $this->getFortressBackpackSize();
		$arSize = count($this->fortressBackpack);
		if($size > 0 && $arSize < $size){
			$bool = [];
			for($i = 0; $i < $size; $i++)
				$bool[] = true;
			foreach($this->fortressBackpack as $item)
				$bool[$item->slot] = false;
			for($i = 0; $i < $size; $i++)
				if($bool[$i] == true)
					return $i + 100;
		}
		return false;
	}
	//lvling up displaying and all that shit
	//Exptype By Greg (for more than bigint limit i guess)
	public function addExp($exp, $applyBoost = true){
		/* ★ XP BOOST (ROADMAP F-1, sf/boost.php). Burası XP'nin TEK merkezi girişi —
		   7 çağrı buraya akıyor (görev, dungeon, God Mayhem, günlük görev, çark) →
		   boost tek satırla TÜM XP kaynaklarını kapsar.
		   ⚠️ `gm_mult('tavern_exp')` içine KONULMADI: görev XP'si iki kez çarpılırdı.
		   Boost yoksa sf_boost_mult() tam 1.0 döner → davranış birebir eskisi gibi. */
		if ($applyBoost && function_exists('sf_boost_mult')) {
			$exp = (int) round($exp * sf_boost_mult($this->data, 'xp'));
		}
		$exp = max(0, (int)$exp);
		/* One mutation may never inject more than one full level requirement. This
		   is a progression invariant: oversized rewards are clamped before the
		   level loop, so a replay/misconfiguration cannot jump hundreds of levels. */
		$singleGrantFraction = max(0.01, min(1.0, (float)($GLOBALS['gameplayXpSingleGrantLevelCap'] ?? 1.0)));
		$singleGrantCap = max(1, (int)floor(Player::getExp(max(0, (int)$this->data['lvl'] - 1)) * $singleGrantFraction));
		if($exp > $singleGrantCap){
			if(function_exists('sf_log_game_event'))
				sf_log_game_event('economy.xp_grant_capped', ['player'=>(int)$this->data['ID'], 'requested'=>(string)$exp, 'granted'=>(string)$singleGrantCap]);
			$exp = $singleGrantCap;
		}
		/* ★ MYSTIC LEVEL (2026-12, sf/mystic.php). Boost ve tek-seferlik tavan
		   uygulandiktan SONRA, seviye dongusunden ONCE: `unlock_level` (393) ve
		   ustundeki oyuncunun kazandigi XP'nin TAMAMI Mystic XP'ye de yazilir.
		   Seviye tavaninda asagida yanan XP de boylece kaybolmaz. Tek atomik
		   sorgu; hata olursa oyun akisi etkilenmez. */
		if ($exp > 0 && function_exists('mystic_add_exp')) {
			mystic_add_exp($GLOBALS['db'] ?? null, $this->data, (int) $exp);
		}
		// Achievment check
		if($this->data['expType'] == '1')
			$this->data['exp'] *= 1000000000;
		$this->data['exp'] = intval($this->data['exp']);
		$this->data['exp'] += $exp;
		$leveledUp = false;

		/* ★★ SEVIYE TAVANI — 2026-08-16, kullanici bildirdi: *"1000 sinirina
		   ragmen canlida 1033 seviyeye ulasanlar var."*

		   ⛔ TAVAN BU DONGUDE HIC KONTROL EDILMIYORDU. Tek sinir kontrolu
		      `getQuestReward()` icindeydi ve yalniz GOREV XP'sini sifirliyordu
		      (`if($lvl >= levelLimit) $exp = 0;`). Ama BURASI XP'nin TEK merkezi
		      girisi — gorev, zindan, God Mayhem, gunluk gorev, cark ve digerleri
		      hep buraya akiyor. Gorev disindaki her kaynak tavani deliyordu.

		   Tavanda: seviye artmaz ve **XP birikmez** (`exp = 0`) — gorev tarafinin
		   zaten yaptiginin aynisi, iki yer artik tutarli. */
		$__cap = (int) ($GLOBALS['levelLimit'] ?? 0);
		if ($__cap > 0 && (int) $this->data['lvl'] >= $__cap) {
			$this->data['exp'] = 0;
		} else {
			while($this->data['exp'] >= Player::getExp($this->data['lvl'] - 1)){
				$this->data['exp'] -= Player::getExp($this->data['lvl'] - 1);
				$this->data['lvl']++;
				$leveledUp = true;
				if ($__cap > 0 && (int) $this->data['lvl'] >= $__cap) {
					$this->data['exp'] = 0;   // tavana degdi, artan XP yanar
					break;
				}
			}
		}
		// Check achievements after level-up
		if ($leveledUp) {
			$this->checkAchievements();
			// Trigger unlock feature to show pending animations (Buffered)
			$uf = $this->unlockFeature(); 
			if ($uf) {
				$this->contextualResponseBuffer[] = 'unlockfeature:'.$uf;
			}

			// Sync Copycats (Tower Companions)
			if (!empty($this->copycats)) {
				foreach ($this->copycats as $copycat) {
					$copycat->syncToPlayerLevel($this->data['lvl']);
				}
				// Force client update for companions only when tower is actually unlocked.
				if ($this->hasTower()) {
					$this->contextualResponseBuffer[] = "owntower.towerSave:" . $this->getTowerSave();
				}
			}
		}
		if($this->data['expType'] == '1')
		{
			$exp = &$this->data['exp'];
			$exp /= 1000000000;
			$exp = explode(".", $exp)[0];
		}
		else if($this->data["exp"] > 18446744073709000000)
		{
			$exp = &$this->data["exp"];
			$exp /= 1000000000;
			$exp = explode(".", $exp)[0];
			$GLOBALS["db"]->exec("UPDATE players SET expType = 1 WHERE ID = " . $this->data["ID"]);
		}
	}
	public function questStart($quest){
		// TODO: Warn about not recieving item // Done by Jack in req.php 
		if($this->data['mount_time'] > $GLOBALS["CURRTIME"])
			$mountMultiplier = [0.9, 0.8, 0.7, 0.5][$this->data['mount'] - 1];
		else
			$mountMultiplier = 1;
		
		if($this->data["quest_dur$quest"] * $mountMultiplier > $this->data['thirst'])
			exit('&Error:need more adventurelust');
		
		if($this->data["status"] != 0)
			exit();
		
		// Set player status to questing
		$this->data['status'] = 2;
		$this->data['status_extra'] = $quest;
		$this->data['status_time'] = $GLOBALS["CURRTIME"] + ceil($this->data['quest_dur'.$quest] * $mountMultiplier);
		
		// By Jack
		// Set the time when the player starts the quest
		$this->data['quest_start'] = $GLOBALS["CURRTIME"];
		//dennis arvichemnt shop
		// Increment tavern_arch by 1
		$this->data['tavern_arch'] += 1; // Incrementation
		
		// Update player data in the database
		$GLOBALS['db']->exec("UPDATE players SET 
			status = 2, 
			status_extra = ".$quest.", 
			status_time = ".$this->data['status_time'].", 
			quest_start = ".$this->data['quest_start'].", 
			tavern_arch = ".$this->data['tavern_arch']." 
			WHERE ID = ".$this->data['ID']);
	}
	
	public function questStop(){
		$this->data['status'] = 0;
		$this->data['status_extra'] = 0;
		$this->data['status_time'] = 0;
		$this->data['quest_start'] = 0; // Reset timer
		$GLOBALS['db']->exec("UPDATE players SET status = 0, status_extra = 0, status_time = 0, quest_start = 0 WHERE ID = ".$this->data['ID']);
	}
	public function questFinish($win, $monsterID, $type){
		$ret = [];
		for($i = 0; $i < 21; $i++)
			$ret[] = 0;
		$qryArgs = [];
		// ★ Fonksiyon kapsamında ÖNCE tanımlanmalı: aşağıdaki atama (`= false`, ~3142) eşya
		//   ödülü bloğunun İÇİNDE; o blok çalışmazsa ~3345'teki `newQuestItem($i, $isSpecialItemReward, …)`
		//   tanımsız değişken gönderiyordu (log'u dolduran uyarı). Davranış aynı kalıyor —
		//   `newQuestItem` bunu `$lastSpec` olarak alıp yalnız doğruluk değerine bakıyor (null ≡ false).
		$isSpecialItemReward = false;
		//picked quest
		$pickedQuest = $this->data['status_extra'];
		//thirst
		$mountMultiplier = $this->data['mount_time'] > $GLOBALS["CURRTIME"] ? [0.9, 0.8, 0.7, 0.5][$this->data['mount'] - 1] : 1;
		$this->data['thirst'] -= ceil($this->data['quest_dur'.$pickedQuest] * $mountMultiplier);
		$qryArgs[] = "thirst = ".$this->data['thirst'];
		//skip cost
		if($this->data['status_time'] > $GLOBALS["CURRTIME"] && $type != "2"){
			$this->data['mush']--;
			$qryArgs[] = 'mush = mush - 1';
		}
		else if($this->data['status_time'] > $GLOBALS["CURRTIME"] && $type == 2)
		{
			// 2nd type skip by Greg
			$this->data['hourglass']--;
			$qryArgs[] = 'hourglass = hourglass - 1';
		}
		//status reset
		$this->data['status'] = 0;
		$this->data['status_extra'] = 0;
		$this->data['status_time'] = 0;
		$qryArgs[] = "status = 0, status_extra = 0, status_time = 0";
		// By Jack
		// Reset bar (quest travel, blue timer thing)
		$this->data['quest_start'] = 0;
		$qryArgs[] = "quest_start = 0";

		// Daily Quest progress
		if($this->data["dq_type"] == 6 && $this->data["dq_current"] < $this->data["dq_outof"]) {
			$qryArgs[] = "dq_current = dq_current + 1";
			$this->data["dq_current"]++;
		}
		if($win){
			$luckycoinBattleReward = 0;
			$hasQuestRewardItem = !empty($this->questItems[$pickedQuest - 1]);
			$ret[0] = 1;
			//silver
			// ★ God Mayhem: tavern_gold / tavern_exp / tavern_honor / tavern_gold_cap
			//   Çarpanlar mevcut bonusların (tower, guild skill, album) ÜZERİNE binerler.
			$questReward = $this->getTavernQuestReward((int)$pickedQuest);
			$ret[2] = $questReward['silver'];
			/* ★ 2026-12: the client can only SHOW about 20M gold per quest. Gold above
			   that (Mystic gold-limit upgrades, Secret Vault) is still PAID here, so the
			   player receives more than the quest window shows. */
			$__paidSilver = (int) ($questReward['silver_paid'] ?? $ret[2]);
			$this->data['silver'] += $__paidSilver;
			if ($__paidSilver > (int) $ret[2] && function_exists('sf_ac_allow_positive_delta')) {
				sf_ac_allow_positive_delta('silver', $__paidSilver, 'tavern_quest_gold_above_display');
			}
			//exp
			//$ret[3] = $this->data['quest_exp'.$pickedQuest];
			$ret[3] = $questReward['exp'];
			// Reward already includes the active XP boost so the popup and DB match.
			$this->addExp($ret[3], false);
			//honor
			//dennis honor2
			// tavern_honor FLAT bonus (+1..+5), yüzde değil.
			$ret[5] = max(0, (int) ($GLOBALS['questHonorPerWin'] ?? 10)) + (int) gm_bonus($this->data, 'tavern_honor');
			// ★ Guild Camp "Citadel": + % honor from the tavern.
			if (!function_exists('sf_camp_bonus')) require_once __DIR__ . '/guild_camp.php';
			$__citadel = sf_camp_bonus($this->data, 'tavern_honor_pct');
			if ($__citadel > 0) $ret[5] = (int) round($ret[5] * (1 + $__citadel / 100));
			$this->data['honor'] += $ret[5];
			//achievment
			$this->data['questsdone']++;
			$qryArgs[] = "questsdone = questsdone + 1";
			/* ⚠️ BURADA KUCUK = IYI: sans `rand(0,$mushMax) == $mushMax`, yani
			   $mushMax dustukce mantar bulma sansi ARTAR. Bu yuzden XP/altin/epic'te
			   kullanilan `max()` yerine `min()` — event hicbir kosulda oyuncunun
			   aleyhine calismasin. */
			$mushMax = (int) $GLOBALS['mushbonus'];
			if(Misc::getEvent()[3] == 1) {
				$mushMax = min($mushMax, (int) $GLOBALS['event_mushbonus']);
			}
			$mushMax = max(0, $mushMax);
			//shrooms gained
			if(rand(0, $mushMax) == $mushMax){
				/* ★ 2026-12 fix + admin settings. Before:
				     · the Mystic `quest_mushroom` bonus was added to the in-memory
				       value only; the database always got a fixed +1 or +10;
				     · the event-104 branch read an undefined local `$currSpecialSub`,
				       so it never ran;
				     · amounts were hard-coded.
				   Now ONE number is computed and used for the DB, the popup and the
				   achievement counter. Amounts come from the Game Settings panel. */
				$__sub = (int) ($GLOBALS['currSpecialSub'] ?? 0);
				$__mushEventCodes = array_filter(array_map('intval', explode(',', (string) ($GLOBALS['questMushEventCodes'] ?? '33564,41495'))));
				$__mushEventDay = in_array($__sub, $__mushEventCodes, true);
				$__mushGain = $__mushEventDay
					? max(0, (int) ($GLOBALS['questMushEventAmount'] ?? 10))
					: max(0, (int) ($GLOBALS['questMushNormalAmount'] ?? 1));
				$__mushGain += (int) gm_bonus($this->data, 'quest_mushroom');
				$gmMush = $__mushGain;
				$this->data['mush'] += $__mushGain;
				if(!isset($this->data['mushrooms_found'])) $this->data['mushrooms_found'] = 0;
				$this->data['mushrooms_found'] += $__mushGain;
				$qryArgs[] = 'mushrooms_found = mushrooms_found + ' . (int) $__mushGain;
				$qryArgs[] = 'mush = mush + ' . (int) $__mushGain;
				$ret[4] = $__mushGain;

				if ($__mushEventDay && !empty($GLOBALS['questMushEventPetFood'] ?? true)) {
					$__foodMin = max(0, (int) ($GLOBALS['questMushEventPetFoodMin'] ?? 1));
					$__foodMax = max($__foodMin, (int) ($GLOBALS['questMushEventPetFoodMax'] ?? 3));
					$__foodCol = ['food_black', 'food_green', 'food_orange', 'food_red', 'food_blue'][rand(0, 4)];
					$__foodAmt = rand($__foodMin, $__foodMax);
					if ($__foodAmt > 0) $qryArgs[] = "$__foodCol = $__foodCol + " . (int) $__foodAmt;
				}
				if (!$__mushEventDay) {

					/* ⚠️ ESKIDEN BURADA HAM SAYI LISTESI VARDI:
					     $allowedValues  = [85649, 17154, 22786, 84245];  // luckycoin
					     $allowedValues2 = [131690];                       // woodcoin
					   `currSpecialSub` TEK BIR OLAY DEGIL, BIT MASKESIDIR. Tam-deger
					   karsilastirmasi bugun dogru sonuc veriyor cunku preset tablosunda
					   o bitleri tasiyan baska kombinasyon yok — ama preset eklenir
					   eklenmez sessizce yanlisa doner. Bit testine cevrildi; davranis
					   BUGUN AYNI (dogrulandi: bit 14 tam o dort preset'te, bit 17 tam
					   `set_event_15`'te acik). Bkz. sf/eventcore.php. */
					if (!$hasQuestRewardItem && function_exists("sf_event_on") && sf_event_on("luckyday")) {
						// Dennis Luckycoin
						$qryArgs[] = 'luckycoin = luckycoin + 1';
						$luckycoinBattleReward += 1;
					}
					if (function_exists("sf_event_on") && sf_event_on("woodcoin")) {
						$qryArgs[] = 'woodcoin = woodcoin + 5';
					}
				}

				/* ★ DAYS OF DOOMED SOULS (2026-08-09) — "tavern gorevlerinden ruh bulunur".
				   Olay ilan ediliyordu ama koda HIC baglanmamisti: gorev bitisinde
				   ruh veren tek bir satir yoktu. Ruh yalnizca yeraltina (Underworld)
				   yazilabilir, o yuzden yeralti acilmamis oyuncuya verilmez —
				   verilse hicbir yerde gorunmez ve kaybolurdu.
				   Miktar seviyeye olceklenir ve yeraltinin ruh tavanini asmaz. */
				if (function_exists("sf_event_on") && sf_event_on("souls")) {
					$__uw = new Underworld((int)$this->data['ID']);
					if ($__uw->haveIt) {
						$__soulMax  = (int) $__uw->getMaxSouls();
						$__soulHave = (int) ($__uw->data['soul'] ?? 0);
						if ($__soulHave < $__soulMax) {
							$__lvl = max(1, (int)$this->data['lvl']);
							$__soulGain = max(1, (int) round($__lvl * 1.5 * rand(80, 120) / 100));
							$__soulGain = min($__soulGain, $__soulMax - $__soulHave);
							$GLOBALS['db']->prepare("UPDATE underworld SET soul = soul + :s WHERE owner = :o")
								->execute([':s' => $__soulGain, ':o' => (int)$this->data['ID']]);
							$__uw->data['soul'] = $__soulHave + $__soulGain;
							/* Ayri bir "underworld save" paketi YOK — yeralti durumu tower
							   save'in icine gomulu geliyor (bkz. getTowerSave, idx 447+).
							   Uydurma paket gondermek yaniti bozar; DB guncellemesi yeterli,
							   oyuncu yeralti ekranini actiginda taze deger okunur. */
						}
					}
				}
			}
			$qryArgs[] = 'silver = '.$this->data['silver'];
			$qryArgs[] = 'exp = '.$this->data['exp'];
			$qryArgs[] = 'lvl = '.$this->data['lvl'];
			//dennis Honor
			/* ★ 2026-12 fix: the honor actually written now matches the number shown
			   (base + Mystic `tavern_honor`). It was a fixed +10 before, so the Mystic
			   bonus was displayed but never saved. */
			$qryArgs[] = 'honor = honor + ' . (int) ($ret[5] ?? 10);
			//add monster to scrapbook
			if($this->hasAlbum() && $this->album->addMonster($monsterID)){
				$this->album->encode();
				$this->data['album']++;
				$GLOBALS['ret'][] = "scrapbook.r:".$this->album->data;
				$qryArgs[] = "album = ".$this->data['album'];
				$qryArgs[] = "album_data = '".$this->album->data."'";
			}
			// Get item
			$getItem = false;
			if(count($this->questItems[$pickedQuest - 1]) != 0) {
				$itemForSlotCheck = $this->questItems[$pickedQuest - 1];
				$freeSlot = $this->getFreeBackpackSlot();
				$isAutoLuckycoin = ((int)($itemForSlotCheck['type'] ?? 0) === 12 && (int)($itemForSlotCheck['item_id'] ?? 0) === 22);
				if($freeSlot !== false || $isAutoLuckycoin) {
					$getItem = true;
				}
			}
			$isSpecialItemReward = false;
			if($getItem) {
				$displayItm = true;
				// Add item
				$slot = 1000 + $pickedQuest;
				// Show item
				$item = $this->questItems[$pickedQuest - 1];
				if (($item['type'] == 16) && ($item['item_id'] > 30)) { # Pet fruits
					switch ($item['item_id'] - 30) {
						default: $GLOBALS['db']->exec("UPDATE players SET food_black = food_black + 1 WHERE ID = '{$this->data['ID']}'"); break;
						case 1: $GLOBALS['db']->exec("UPDATE players SET food_black = food_black + 1 WHERE ID = '{$this->data['ID']}'"); break;
						case 2: $GLOBALS['db']->exec("UPDATE players SET food_orange = food_orange + 1 WHERE ID = '{$this->data['ID']}'"); break;
						case 3: $GLOBALS['db']->exec("UPDATE players SET food_green = food_green + 1 WHERE ID = '{$this->data['ID']}'"); break;
						case 4: $GLOBALS['db']->exec("UPDATE players SET food_red = food_red + 1 WHERE ID = '{$this->data['ID']}'"); break;
						case 5: $GLOBALS['db']->exec("UPDATE players SET food_blue = food_blue + 1 WHERE ID = '{$this->data['ID']}'"); break;
					}
				} elseif (($item['type'] == 16) && ($item['item_id'] <= 15)) { # Pet egg (feature) [common / rare]
					$pets = explode('/', $this->data['pets']);
					$petsDung = explode('/', $this->data['petsDung']);
					$petsUnlock = json_decode($this->data['petsunlock'], true);
					$itemId = $item['item_id'];
					list ($from, $to) = [1, 14];
					if ($itemId > 10) {
						$itemId -= 10;
						list ($from, $to) = [15, 18];
					}
					$env = $itemId;
					$unlockedIndex = 0;
					for ($slot = $from; $slot <= $to; $slot++) {
						$base = (($env - 1) * 20) + $slot;
						if ($petsUnlock[$base - 1] > 0) continue; # Already in unlockfeature
						if ($pets[$base - 1] > 0) continue; # Already unlocked pet
						if (($slot > 3) && ($petsDung[$env - 1] < $slot)) break; # No unlocked slot yet
						$unlockedIndex = $base;
					}
					if ($unlockedIndex > 0) {
						$petsUnlock[$unlockedIndex - 1] = 1;
						$qry = $GLOBALS['db']->prepare("UPDATE players SET petsunlock = ? WHERE ID = ?");
						$qry->execute([json_encode(array_values($petsUnlock)), $this->data['ID']]);
					}
					$displayItm = false;
				} elseif (($item['type'] == 16) && ($item['item_id'] == 21)) { # Pet egg (feature) [gold]
					$pets = explode('/', $this->data['pets']);
					$petsDung = explode('/', $this->data['petsDung']);
					$petsUnlock = json_decode($this->data['petsunlock'], true);
					$itemId = 21;
					list($from, $to) = [19, 20];
					$unlockedIndex = 0;
					for ($env = 1; $env <= 5; $env++) {
						for ($slot = $from; $slot <= $to; $slot++) {
							$base = (($env - 1) * 20) + $slot;
							if ($petsUnlock[$base - 1] > 0) continue; # Already in unlockfeature
							if ($pets[$base - 1] > 0) continue; # Already unlocked pet
							if (($slot > 3) && ($petsDung[$env - 1] < $slot)) break; # No unlocked slot yet
							$unlockedIndex = $base;
						}
					}
					if ($unlockedIndex > 0) {
						$petsUnlock[$unlockedIndex - 1] = 1;
						$qry = $GLOBALS['db']->prepare("UPDATE players SET petsunlock = ? WHERE ID = ?");
						$qry->execute([json_encode(array_values($petsUnlock)), $this->data['ID']]);
					}
					$displayItm = false;
				} elseif (($item['type'] == 16) && ($item['item_id'] == 22)) { # Pet nest (feature)
					$GLOBALS['db']->exec("UPDATE players SET petnest = 1 WHERE ID = '{$this->data['ID']}'");
					$displayItm = false;
					} elseif (($item['type'] == 12) && ($item['item_id'] == 22)) { # Luckycoin reward
						$luckycoinAmount = max(1, (int)($item['a4'] ?? 1));
						$this->data['luckycoin'] = (int)$this->data['luckycoin'] + $luckycoinAmount;
						$qryArgs[] = 'luckycoin = luckycoin + '.$luckycoinAmount;
						$luckycoinBattleReward += $luckycoinAmount;
					} elseif (((int)$item['type'] === 19) && ((int)$item['item_id'] === 1)) { # Wheel v2 (feature)
						$displayItm = false;
						if ((int)$this->data['wheel'] !== 1) {
							$this->data['wheel'] = 1;
							$qryArgs[] = 'wheel = 1';
							$this->contextualResponseBuffer[] = 'unlockfeature:2/1';
						}
					} elseif (($item['type'] == 11) && (($item['item_id'] >= 2 && $item['item_id'] <= 29 && $item['item_id'] != 20) || ($item['item_id'] >= 43 && $item['item_id'] <= 45))) { # Dungeon Keys (feature)
						// Load dungeon data
						$lightDungeons = [];
					if (!empty($this->data['lightdungeons']) && is_string($this->data['lightdungeons'])) {
						$decoded = json_decode($this->data['lightdungeons'], true);
						if (is_array($decoded)) {
							$lightDungeons = $decoded;
						}
					}
					
					if (empty($lightDungeons) || count($lightDungeons) < 30) {
						$lightDungeons = array_fill(0, 30, -1);
						$lightDungeons[1] = 0; // Dungeon 1 is always unlocked
					}
					
					// Map key item_id to dungeon number
					$keyToDungeon = [
						2 => 2, 3 => 3, 4 => 4, 5 => 5, 6 => 6,
						7 => 7, 8 => 8, 9 => 9, 10 => 10, 14 => 11,
						12 => 12, 24 => 13, 25 => 14, 13 => 15, 26 => 16,
						16 => 17, 17 => 18, 11 => 19, 27 => 20, 23 => 21,
						29 => 22, 43 => 23, 19 => 24, 44 => 25, 45 => 26,
						22 => 27, 28 => 28
					];
					
					$itemId = $item['item_id'];
					if (isset($keyToDungeon[$itemId])) {
						$dungeonNumber = $keyToDungeon[$itemId];
						
						// Check if dungeon is locked
						if (isset($lightDungeons[$dungeonNumber]) && $lightDungeons[$dungeonNumber] == -1) {
							// Unlock it! (Status -2 für Animationstrigger)
							$lightDungeons[$dungeonNumber] = -2;
							$newJson = json_encode($lightDungeons, JSON_NUMERIC_CHECK);
							
							// Update database
							$GLOBALS['db']->exec("UPDATE players SET lightdungeons = '$newJson' WHERE ID = {$this->data['ID']}");
							$this->data['lightdungeons'] = $newJson;
							
							// Track which dungeon was just unlocked
							$GLOBALS['NEW_DUNGEON_UNLOCK'] = $dungeonNumber;
							
							// Dungeon signals need explicit opt-in; buffer them outside the fixed
							// 21-field battle reward instead of corrupting that positional packet.
							$unlockSignal = $this->unlockFeature(true);
							if ($unlockSignal !== '')
								$this->contextualResponseBuffer[] = 'unlockfeature:'.$unlockSignal;
						}
					}
					// Keep the key visible in the reward popup even though it is consumed
					// immediately for the dungeon unlock.
					$displayItm = true;
				} elseif (($item['type'] == 11) && ($item['item_id'] >= 30) && ($item['item_id'] <= 42)) { # Mirror (feature)
					$mirrorLevel = max(0, min(13, (int)($this->data['mirror'] ?? 0)));
					$pendingMirror = max(0, (int)($this->data['unlockmirror'] ?? 0));
					$expectedShard = self::getNextMirrorShardItemId($mirrorLevel, $pendingMirror);
					if ($expectedShard !== null && (int)$item['item_id'] === $expectedShard) {
						/* Keep the in-memory snapshot synchronized with the DB. New quests
						   are generated later in this SAME request; the old code updated
						   only SQL, so newQuestItem() still saw unlockmirror=0 and could
						   immediately roll the exact same shard again. */
						$this->data['unlockmirror'] = $pendingMirror + 1;
						$stmt = $GLOBALS['db']->prepare('UPDATE players SET unlockmirror = ? WHERE ID = ?');
						$stmt->execute([$this->data['unlockmirror'], $this->data['ID']]);
					} else if (function_exists('sf_log_game_event')) {
						sf_log_game_event('mirror.duplicate_or_out_of_order_shard_rejected', [
							'player_id' => (int)$this->data['ID'],
							'item_id' => (int)$item['item_id'],
							'expected_item_id' => $expectedShard,
							'mirror' => $mirrorLevel,
							'pending' => $pendingMirror,
						]);
					}
					$displayItm = false;
				} else {
					$sql = "UPDATE items SET slot = $freeSlot WHERE slot = $slot AND owner = '{$this->data['ID']}'";
					$GLOBALS['db']->exec($sql);
					$GLOBALS['RENEW'] = true;
				}
				$isSpecialItemReward = $item['type'] == 11;
				// ★★ LEGENDARY KOLEKSİYONU — GÖREV ÖDÜLÜ (Faz 9, canlıda yakalanan bug):
				//   Görev eşyası envantere ham `UPDATE items SET slot=…` ile taşınıyor;
				//   ne `insertItem()`'den ne `Album::addItem`'dan geçiyor → legendary görev
				//   eşyası scrapbook'un Legendary bölümünde AÇILMIYORDU (kullanıcı bildirdi).
				if (function_exists('sf_leg_record')) {
					sf_leg_record($GLOBALS['db'], (int) $this->data['ID'], $item);
				}
				if ($displayItm === true) {
					$base = 9;
					$ret[$base] = $item['type'];
					$ret[$base + 1] = $item['item_id'];
					$ret[$base + 2] = $item['dmg_min'];
					$ret[$base + 3] = $item['dmg_max'];
					$ret[$base + 4] = $item['a1'];
					$ret[$base + 5] = $item['a2'];
					$ret[$base + 6] = $item['a3'];
					$ret[$base + 7] = $item['a4'];
					$ret[$base + 8] = $item['a5'];
					$ret[$base + 9] = $item['a6'];
					$ret[$base + 10] = $item['value_silver'];
					$ret[$base + 11] = $item['value_mush'];
				}
			}
			// If luckycoins were granted via quest logic but no reward item is visible,
			// force a visible Luckycoin reward in the battle popup.
			if ($luckycoinBattleReward > 0 && (int)$ret[9] === 0) {
				$ret[9] = 12;
				$ret[10] = 22;
				$ret[11] = 0;
				$ret[12] = 0;
				$ret[13] = 0;
				$ret[14] = 0;
				$ret[15] = 0;
				$ret[16] = $luckycoinBattleReward;
				$ret[17] = 0;
				$ret[18] = 0;
				$ret[19] = 0;
				$ret[20] = 0;
			}
		}
		// Remove old quest items
		$sql = "DELETE FROM items WHERE owner = '{$this->data['ID']}' AND slot > 1000 AND slot < 1004";
		$GLOBALS['db']->exec($sql);
		$this->questItems = [[], [], []]; // null
		//generate new quests
		for($i = 1; $i <= 3; $i++){
			$quest = self::generateQuest($this->data['lvl'], $this->data['thirst']);
			$item_chance = mt_rand(1, 10000);

			$qryArgs[] = "quest_exp$i = ".$quest['exp'];
			$qryArgs[] = "quest_silver$i = ".$quest['silver'];
			$qryArgs[] = "quest_dur$i = ".$quest['duration'];

			$this->data["quest_exp$i"] = $quest['exp'];
			$this->data["quest_silver$i"] = $quest['silver'];
			$this->data["quest_dur$i"] = $quest['duration'];
			//
			// var_dump($quest);
			
			// item by Greg
			$item_chance_bool = ($item_chance <= 5000);
			$this->newQuestItem($i, $isSpecialItemReward, $item_chance_bool);
			/*if ($item_chance <= 5000) {
				$this->newQuestItem($i, $isSpecialItemReward);
			}*/
		}

		// Ensure all numeric fields are set to avoid potential update failures
		if(!isset($this->data['mushrooms_found'])) $this->data['mushrooms_found'] = 0;

		try {
			// Final database update for all consolidated changes
			$GLOBALS['db']->exec("UPDATE players SET ".join(", ", $qryArgs)." WHERE ID = ".$this->data['ID']);
		} catch (Exception $e) {
			// Log error but ensure player status is reset so they aren't stuck questing
			error_log("DATABASE ERROR in questFinish: " . $e->getMessage());
			$GLOBALS['db']->exec("UPDATE players SET status = 0, status_extra = 0, status_time = 0 WHERE ID = ".$this->data['ID']);
		}
		
		return join("/", $ret)."/";
	}
	// Hourglass equip by Jack
	public function equipHourglass($sourceItem, $args) {
		if ((int)$sourceItem->raw['type'] !== 17) {
			return;
		}
		$hourglassAmount = 0;
		if ((int)$sourceItem->raw['item_id'] === 1) {
			$hourglassAmount = 1;
		} elseif ((int)$sourceItem->raw['item_id'] === 5) {
			$hourglassAmount = 100;
		}
		if ($hourglassAmount <= 0) {
			return;
		}
		// Update hourglass
		$sql = "UPDATE players SET hourglass = hourglass + $hourglassAmount WHERE ID = '{$this->data['ID']}'";
		$GLOBALS['db']->exec($sql);
		$GLOBALS['RENEW'] = true;
		$this->data['hourglass'] += $hourglassAmount;
		// Remove item
		$GLOBALS['db']->exec('DELETE FROM items WHERE ID = '.$sourceItem->raw['ID']);
		$this->removeItem($args[0], $sourceItem);
		$this->removeItem($args[2], $sourceItem);
	}
	public function fortressBuild($id){
		/* ★ TAVAN KONTROLU TEK KAYNAKTAN  (2026-08-09)
		   ESKI HAL: `if($id=='9'||'7'||'1'||'6'||'8') if(b > 14) exit('&Error:not implented');`
		   Uc ayri sorun vardi:
		     1) Liste ELLE yazilmisti ve `Fortress::getMaxLevel()` ile AYRI bir
		        gercek anlatiyordu — ikisi zamanla sapabilirdi (D-15 kalibi).
		        Hazine Odasi 45'e cikarilinca tam da bu oldu: getMaxLevel 45
		        derken buradaki sabit 14 hala engelliyordu.
		     2) `> 14` degil `>= tavan` olmali; 15 tavanli binada 15. seviyeye
		        cikis zaten olmamali.
		     3) `&Error:not implented` istemcinin TANIMADIGI bir metin (ustelik
		        yazim hatali). Dil paketinde `error_not_implented_*` YOK ⇒
		        istemci hicbir sey cizmiyor, dugme sessizce oluyordu.
		        D-164/D-187'deki ayni ders.
		   ⚠️ Yerine UYDURMA anahtar KOYMADIM: dil paketinde binaya uygun bir
		      `error_*` yok (en yakini `error_skill_is_maxed` = "...for that
		      skill", yanlis metin). Istemci zaten tavandaki binayi
		      `fort_building_dialog_text_no_higher_level` ("This building has
		      been fully upgraded.") ile gosteriyor ve istegi HIC gondermiyor —
		      burasi yalnizca emniyet supabi. Bu yuzden bu dosyadaki diger
		      kontrollerle ayni bicimde sessiz `exit()`. */
		$__maxLvl = Fortress::getMaxLevel((int) $id);
		if ((int) $this->data['b' . $id] >= $__maxLvl) {
			exit();
		}
		//time/silver/wood/stone
		$price = Fortress::getUpgradePriceNew($id, $this->data['b'.$id]);
		//check if enough resources, if not exit(), no errors, client doesnt allow to build if not enough anyway
		if($price[0] > $this->data['silver'] || $price[1] > $this->data['wood'] || $price[2] > $this->data['stone'])
			exit();
		// -- by Greg
		$shorter = 1 - ($this->data['b1'] * 5 / 100);
		$this->data['silver'] -= $price[0];
		$this->data['wood'] -= $price[1];
		$this->data['stone'] -= $price[2];
		$GLOBALS['db']->exec("UPDATE players SET silver = silver - $price[0] WHERE ID = ".$this->data['ID'].";UPDATE fortress SET wood = wood - $price[1], stone = stone - $price[2] WHERE owner = ".$this->data['ID']);
		// by Jack
		$time = Fortress::getUpgradeTime($id, $this->data['b'.$id]);
		//update db and display variables
		$this->data['build_id'] = $id + 1;
		$this->data['build_start'] = $GLOBALS["CURRTIME"];
		$this->data['build_end'] = $this->data['build_start'] + ($time * $shorter);
		//TODO: decrease resources in this query, another query for gold
		$GLOBALS['db']->query("UPDATE fortress SET build_id = ".$this->data['build_id'].", build_start = ".$this->data['build_start'].", build_end = ".$this->data['build_end']." WHERE owner = ".$this->data['ID']);
	}
	public function fortressBuildStop(){
		$id = $this->data['build_id'] - 1;
		//decrease the returned resources
		$price = Fortress::getUpgradePrice($id, $this->data['b'.$id], $this->data['b1']);
		$this->data['build_id'] = 0;
		$this->data['build_start'] = 0;
		$this->data['build_end'] = 0;
		$GLOBALS['db']->query("UPDATE fortress SET build_id = 0, build_start = 0, build_end = 0 WHERE owner = ".$this->data['owner']);
	}
	public function fortressDigStart(){
		$price = Fortress::getSearchGemPrice($this->data['b4']);
		if($price[1] > $this->data['silver'] || $price[2] > $this->data['wood'] || $price[3] > $this->data['stone'])
			exit();
		$this->data['silver'] -= $price[1];
		$this->data['wood'] -= $price[2];
		$this->data['stone'] -= $price[3];
		// getFortressPriceSave() ile AYNI formül (client'ın satın alma ekranında gördüğü süreyle
		// tutarlı olsun — eskiden 1/(1+b1*0.1) idi, client 1-(b1*5/100) görüyordu → uyumsuz süre).
		$shorter = 1 - ($this->data['b1'] * 5 / 100);
		$price[0] *= $shorter;
		$GLOBALS['db']->exec("UPDATE players SET silver = silver - $price[1] WHERE ID = ".$this->data['ID'].";UPDATE fortress SET wood = wood - $price[2], stone = stone - $price[3] WHERE owner = ".$this->data['ID']);
		$this->data['dig_start'] = $GLOBALS["CURRTIME"];
		// ⚠️ dig_end TAM SAYI olmalı. $price[0] float olduğundan dig_end de float (ör. ...508.8462)
		// gidiyordu; client bu ondalıklı timestamp'i yanlış yorumlayıp dig'i "done" gösteriyor,
		// gem anında toplanabiliyordu (HAR ile doğrulandı). round()+cast ile tam sayıya çevir.
		$this->data['dig_end'] = $GLOBALS["CURRTIME"] + max(60, (int)round($price[0])); // Min 60 saniye
		$GLOBALS['db']->exec("UPDATE fortress SET dig_start = ".$this->data['dig_start'].", dig_end = ".$this->data['dig_end']." WHERE owner = ".$this->data['ID']);
	}
	public function fortressDigStop(){
		$this->data['dig_start'] = 0;
		$this->data['dig_end'] = 0;
		$GLOBALS['db']->exec("UPDATE fortress SET dig_start = 0, dig_end = 0 WHERE owner = ".$this->data['ID']);
	}
	public function fortressDigFinish(){
		if($this->data['dig_end'] == 0 || $this->data['dig_start'] == 0)
			exit('&Error:status wtf');
		$mushcost = 0;
		if($this->data['dig_end'] > $GLOBALS["CURRTIME"])
			$mushcost = ceil(($this->data['dig_end'] - $GLOBALS["CURRTIME"]) / 600);
		if($mushcost > $this->data['mush'])
			exit("&Error:need more coins");
		$this->data['dig_start'] = 0;
		$this->data['dig_end'] = 0;
		$GLOBALS['db']->exec("UPDATE fortress SET dig_start = 0, dig_end = 0 WHERE owner = ".$this->data['ID']);
		if($mushcost > 0){
			$this->data['mush'] -= $mushcost;
			$GLOBALS['db']->exec("UPDATE players SET mush = mush - ".$mushcost." WHERE ID = ".$this->data['ID']);
		}
	}
	public function fortressBuildFinish(){
		try
		{
			$mushcost = 0;
			if($this->data['build_end'] > $GLOBALS["CURRTIME"])
				$mushcost = ceil(($this->data['build_end'] - $GLOBALS["CURRTIME"]) / 600);
			if($mushcost > $this->data['mush'])
				exit("&Error:need more coins");
			$id = $this->data['build_id'] - 1;
			$this->data['b'.$id] ++;
			$this->data['build_id'] = 0;
			$this->data['build_end'] = 0;
			$this->data['build_start'] = 0;
			$GLOBALS['db']->exec("UPDATE fortress SET b$id = ".$this->data["b$id"].", build_id = 0, build_end = 0, build_start = 0 WHERE owner = ".$this->data['ID']);

			// --- SCHUTZSCHILD vergeben ---
			// 12h bei Hauptgebäude (b0) oder Befestigung/Mauer (b11), sonst 8h
			// Activate shield only when wall (b11) reaches level 1.
			if ($id == 11 && (int)$this->data["b$id"] === 1 && array_key_exists('shield_until', $this->data)) {
				$shieldUntil = $GLOBALS["CURRTIME"] + (3 * 24 * 3600);
				$GLOBALS['db']->exec("UPDATE fortress SET shield_until = $shieldUntil WHERE owner = ".$this->data['ID']);
				$this->data['shield_until'] = $shieldUntil;
			}

			//if finishing first lvl of mines, set gather time to timestamp
			if($id == 2 || $id == 3 || $id == 5){
				if($this->data["b$id"] == 1){
					$gather = $id < 4 ? 'gather'.($id - 1) : 'gather3';
					$this->data[$gather] = $GLOBALS["CURRTIME"];
					// var_dump("UPDATE fortress SET $gather = ".$this->data[$gather]." WHERE owner = ".$this->data['ID']);
					$GLOBALS['db']->exec("UPDATE fortress SET $gather = ".$this->data[$gather]." WHERE owner = ".$this->data['ID']);
				}
			}
			if($mushcost > 0){
				$this->data['mush'] -= $mushcost;
				$GLOBALS['db']->exec("UPDATE players SET mush = mush - ".$mushcost." WHERE ID = ".$this->data['ID']);
			}
			//Honor system add 10 honor
			$this->data['forthonor'] += 10;
			$GLOBALS['db']->exec("UPDATE fortress SET forthonor = ".$this->data['forthonor']." WHERE owner = ".$this->data['ID']);
		}
		catch(Throwable $e)
		{
			error_log("fortressBuildFinish failed for player ".$this->data['ID'].": ".$e->getMessage());
		}
	}
	public function fortressGather($building){
		$building = (int)$building;
		if($building < 1 || $building > 3)
			return;
		$time = (int)$GLOBALS["CURRTIME"];
		if($building == 3){
			if((int)$this->data['b5'] <= 0)
				return;
			if((int)$this->data['gather3'] <= 0 || (int)$this->data['gather3'] > $time){
				$this->data['gather3'] = $time;
				$GLOBALS['db']->exec("UPDATE fortress SET gather3 = $time WHERE owner = ".$this->data['ID']);
				return;
			}
			// ★ God Mayhem: Akademi (fortress b5 = XP binası).
			//   `academy_speed` toplama HIZINI, `academy_exp` kazanılan XP MİKTARINI çarpar.
			//   Bu sistemde kazanç = geçen süre × hız olduğu için ikisi de çarpan olarak uygulanır.
			$gain = floor(($time - (int)$this->data['gather3'])
				* (Fortress::getResourcesPerHour(3, $this->data['b5']) / 3600)
				* gm_mult($this->data, 'academy_speed'));
			$gain = (int) floor($gain * gm_mult($this->data, 'academy_exp'));
			$this->data['gather3'] = $time;
			$this->addExp($gain);
			$GLOBALS['db']->exec("UPDATE players SET exp = ".$this->data['exp'].", lvl = ".$this->data['lvl']." WHERE ID = ".$this->data['ID']);
			$GLOBALS['db']->exec("UPDATE fortress SET gather3 = $time WHERE owner = ".$this->data['ID']);
		}else{
			$resource = $building == 1 ? "wood" : "stone";
			$levelKey = 'b'.($building + 1);
			$gatherKey = 'gather'.$building;
			if((int)$this->data[$levelKey] <= 0)
				return;
			if((int)$this->data[$gatherKey] <= 0 || (int)$this->data[$gatherKey] > $time){
				$this->data[$gatherKey] = $time;
				$GLOBALS['db']->exec("UPDATE fortress SET gather$building = $time WHERE owner = ".$this->data['ID']);
				return;
			}
			//count gain
			// ★ God Mayhem: fort_res_speed (toplama hızı) + fort_res_amount (miktar).
			//   ⚠️ `$gainMax` DEPO TAVANI — bonusla ÇARPILMAZ, yoksa depo kapasitesi aşılır
			//   ve fazlası zaten aşağıdaki global cap kontrolünde kırpılırdı (oyuncu kaybederdi).
			$gainMax = Fortress::getMaxResources($building, $this->data[$levelKey]);
			$gain = min($gainMax, floor(($time - (int)$this->data[$gatherKey])
				* (Fortress::getResourcesPerHour($building, $this->data[$levelKey]) / 3600)
				* gm_mult($this->data, 'fort_res_speed')
				* gm_mult($this->data, 'fort_res_amount')));
			//see if not going over fortress cap
			$gainMaxGlobal = Fortress::getGlobalMaxResources($building, $this->data['b0']);
			if($this->data[$resource] + $gain > $gainMaxGlobal){
				// $gain = $gainMaxGlobal - $this->data[$resource];
				//count out the gather time, time - leftovers / res/min 
				$time -= round((($this->data[$resource] + $gain) - $gainMaxGlobal) / (Fortress::getResourcesPerHour($building, $this->data[$levelKey]) / 3600));
				$this->data[$resource] = $gainMaxGlobal;
				$this->data[$gatherKey] = $time;
			}else{
				$this->data[$gatherKey] = $time;
				$this->data[$resource] += $gain;
			}
			$GLOBALS['db']->exec("UPDATE fortress SET gather$building = $time, $resource = ".$this->data[$resource]." WHERE owner = ".$this->data['ID']);
		}
	}
	public function fortressUnitUpgrade($unit){
		// Client: 1=Soldier, 2=Archer, 3=Mage
		// DB: 1=Soldier, 2=Mage, 3=Archer
		if($unit == 2) $unit = 3;
		else if($unit == 3) $unit = 2;

		$price = Fortress::getUnitUpgradePrice($unit, $this->data["ul$unit"]);
		if($price[0] > $this->data['wood'] || $price[1] > $this->data['stone'])
			exit();
		$this->data['wood'] -= $price[0];
		$this->data['stone'] -= $price[1];
		$this->data["ul$unit"] ++;
		if($this->data["ul$unit"] > 20) {
			exit("Success:");
		}
		$GLOBALS['db']->exec("UPDATE fortress SET wood = wood - $price[0], stone = stone - $price[1], ul$unit = ul$unit + 1 WHERE owner = ".$this->data['ID']);
	}
	/** Bir birligin egitim suresi (sn). playerSave bitis zamani da BUNU kullanir. */
	const UNIT_TRAIN_SECONDS = 600;

	/**
	 * ★★ EGITIMI BITEN BIRLIKLERI ORDUYA KATAR  (2026-08-09)
	 *
	 * ⛔ SUNUCUDA BU ISLEM HIC YOKTU. `fortressbuildunitstart` kuyruga ekliyor
	 *    (`ut1/ut2/ut3` +N, odun/tas dusuyor) ama kodun HICBIR yerinde `ut*`
	 *    azalmiyor, `u*` artmiyordu — yani egitilen asker ORDUYA HIC KATILMIYOR.
	 *    Oyuncu odemesini yapiyor, kuyruk sonsuza kadar buyuyor.
	 *
	 *    Kullanicinin bildirdigi *"Soldiers + butonuna basinca sonsuz mantar
	 *    yukleme ekrani"* bunun yuzu: istek kaydindan olculdu →
	 *    `FortressBuildUnitStart 1/29/0`, sunucu `Success:` donuyor, kuyruk
	 *    2'den 31'e cikiyor, ama egitim asla tamamlanmadigi icin panel kalici
	 *    "devam ediyor" halinde kaliyor.
	 *    ⚠️ `fortressbuildunitfinished` diye bir eylem YOK (req.php'de yalniz
	 *       `fortressbuildunitstart` var), yani istemci de tetikleyemez.
	 *       Bu yuzden cozum ISTEK ANINDA (lazy) hesaplamak.
	 *
	 * Zaman modeli playerSave'le ayni: birimler SIRAYLA, her biri
	 * `UNIT_TRAIN_SECONDS` saniyede biter; bitis = baslangic + kuyruk * sure.
	 * Biten sayisi kadar `uttime` ileri alinir ki kalan kuyrugun bitisi kaymasin.
	 *
	 * ⚠️ Ust sinir UYGULANMIYOR: sunucuda birlik tavani tanimlayan bir fonksiyon
	 *    yok ve uydurmak bu turda iki kez geri tepti. Istemci zaten kac birim
	 *    egitilebilecegini kendi hesaplayip istiyor.
	 */
	public function fortressFinishUnits(): void {
		if (!isset($this->data['ID'], $this->data['ut1'])) { return; }
		$now = (int) ($GLOBALS['CURRTIME'] ?? time());
		$sets = [];
		for ($u = 1; $u <= 3; $u++) {
			$kuyruk = (int) ($this->data["ut$u"] ?? 0);
			if ($kuyruk <= 0) { continue; }
			$bas = (int) ($this->data["uttime$u"] ?? 0);
			if ($bas <= 0) {
				// Eski/bozuk veri: sayac hic baslamamis → simdi baslat.
				$this->data["uttime$u"] = $now;
				$sets[] = "uttime$u = $now";
				continue;
			}
			$biten = (int) floor(($now - $bas) / self::UNIT_TRAIN_SECONDS);
			if ($biten <= 0) { continue; }
			if ($biten > $kuyruk) { $biten = $kuyruk; }
			$this->data["u$u"]  = (int) $this->data["u$u"] + $biten;
			$this->data["ut$u"] = $kuyruk - $biten;
			$this->data["uttime$u"] = $this->data["ut$u"] > 0
				? $bas + $biten * self::UNIT_TRAIN_SECONDS
				: 0;
			$sets[] = "u$u = " . (int) $this->data["u$u"];
			$sets[] = "ut$u = " . (int) $this->data["ut$u"];
			$sets[] = "uttime$u = " . (int) $this->data["uttime$u"];
		}
		if ($sets) {
			$GLOBALS['db']->exec("UPDATE fortress SET " . implode(', ', $sets)
				. " WHERE owner = " . (int) $this->data['ID']);
		}
	}

	/**
	 * Bir birlik turunun ORDU TAVANI. Ilgili binanin seviyesi x 3.
	 *
	 * ★ FORMUL TAHMIN DEGIL, OYUN ICINDE OLCULDU (2026-08-10):
	 *   Ordu bilinen bir degere cekildi (`u1 = 10`, kuyruk 0) ve kullanici
	 *   "+" a bir kez basti; istemci **23** asker istedi.
	 *   ⇒ tavan = 23 + 10 = **33** = kisla seviyesi (b7 = 11) x 3.
	 *   Istemci "+" ile daima `tavan - sahip - kuyruk` kadar istiyor.
	 *
	 * DB↔istemci takasina dikkat: DB'de u1=asker, u2=buyucu, u3=okcu;
	 * binalar b7=Kisla, b8=Buyucu Kulesi, b6=Okcu Loncasi.
	 */
	public function fortressMaxUnits(int $dbUnit): int {
		$bina = [1 => 'b7', 2 => 'b8', 3 => 'b6'][$dbUnit] ?? null;
		if ($bina === null) { return 0; }
		return max(0, (int) ($this->data[$bina] ?? 0)) * 3;
	}

	public function fortressUnitTrain($unit, $quantity){
		// Client: 1=Soldier, 2=Archer, 3=Mage
		// DB: 1=Soldier, 2=Mage, 3=Archer
		if($unit == 2) $unit = 3;
		else if($unit == 3) $unit = 2;

		/* ⚠️ ONCE biten birlikleri sil: kuyruk bosalmissa `uttime` yeniden
		   baslatilabilsin. Yoksa asagidaki `ut == 0` kontrolu hic tutmaz ve
		   yeni parti eski (cok gerideki) baslangic zamanini devralirdi. */
		$this->fortressFinishUnits();

		/* ★★ ORDU TAVANI — SUNUCUDA HIC YOKTU  (2026-08-10)
		   `ut*` sinirsiz buyuyebiliyordu. Kuyrugu topluca tamamlayinca ordu
		   77'ye cikti, oysa tavan 33 (kisla 11 x 3). Bu ILLEGAL durumda istemci
		   "+" ile `tavan - sahip - kuyruk` = **0** (hatta negatif) istiyor,
		   sunucu hicbir sey degistirmiyor ve ekran bekledigi degisimi hic
		   goremeyip yukleme animasyonunda kaliyor. Kullanicinin bildirdigi
		   *"ne zaman bassam mantar loading"* tam olarak buydu.

		   ⚠️ MEVCUT DEGERI ASLA DUSURMEZ — yalnizca EKLEMEYI sinirlar.
		      (Oyuncunun buyucusu b8=4 iken 22, yani zaten tavan ustu; bunu
		       kirpmak 10 birligi yok etmek olurdu. Uzerine ekleme yapilamaz,
		       var olan durur.)
		   ⚠️ Negatif adet de burada eleniyor: eskiden `ut* += -44` gibi bir sey
		      kuyrugu eksiye dusurebilirdi. */
		$quantity = (int) $quantity;
		$tavan = $this->fortressMaxUnits((int) $unit);
		$dolu  = (int) $this->data["u$unit"] + (int) $this->data["ut$unit"];
		$yer   = max(0, $tavan - $dolu);
		if ($yer < 1) {
			/* ★ ORDU DOLU — SESSIZ KALMA, CEVAP VER.
			   Sessizce donmek istemciyi bekleme ekraninda birakma RISKI tasiyor:
			   77 askerlik illegal durumda tam bunu yasadik. Dolu ordu MESRU bir
			   durum, ama istemci yine de bir degisim bekliyor olabilir.
			   ⚠️ Dil paketinde "ordu dolu" icin ozel anahtar YOK (arandi).
			      En yakini `error_skill_is_maxed`: basligi **"Maximum reached"**
			      tam yerinde, govdesi "...for that skill" biraz genel kaciyor.
			      Uydurma anahtar koymaktansa (istemci onu HIC cizmez, D-164/D-187)
			      basligi dogru olan gercek anahtari kullaniyorum — sonsuz bekleme
			      her ihtimalde daha kotu.
			   ⚠️ Yalnizca YER YOKKEN; yer varken kirpma sessizce calisir. */
			exit('&Error:skill is maxed');
		}
		if ($quantity > $yer) { $quantity = $yer; }
		if ($quantity < 1) { return; }

		//time/gold(0)/wood/stone
		$price = Fortress::getUnitTrainPrice($unit, $this->data["ul$unit"]);
		$price[2] *= $quantity;
		$price[3] *= $quantity;
		if($price[2] > $this->data['wood'] || $price[3] > $this->data['stone'])
			exit();
		$this->data['wood'] -= $price[2];
		$this->data['stone'] -= $price[3];
		//$this->data["ut$unit"] += $quantity;
		// Yo wat Krexxon, it's bug
		/*if($this->data["uttime$unit"] == 0)
			$this->data["uttime$unit"] = $GLOBALS["CURRTIME"];*/
		// Fix v1, bug too, it resets time
		//$this->data["uttime$unit"] = $GLOBALS["CURRTIME"];
		// Fix v2, final
		if($this->data["ut$unit"] == 0) {
			$this->data["uttime$unit"] = $GLOBALS["CURRTIME"];
		}
		// Moved this here to make this work
		$this->data["ut$unit"] += $quantity;
		$GLOBALS['db']->exec("UPDATE fortress SET wood = wood - $price[2], stone = stone - $price[3], ut$unit = ut$unit + $quantity, uttime$unit = ".$this->data["uttime$unit"]." WHERE owner = ".$this->data['ID']);
	}
	//saveData for shadow world dungeon
	/*	private function getShadowDungSave($d1, $d2, $d3, $d4){
		return  ($d4 * 16843008) + ($d1)  + (256 * ($d2 - $d4)) + (65536 * ($d3 - $d4));
	}*/
	public function getFortressBackpackSize(){
		/* ★ SANDIK BOYU = HAZINE ODASI SEVIYESI. TAVAN/KIRPMA YOK.  (2026-08-09)
		   `fort_capabilities_10` = "Backpack capacity: %1 slots" ⇒ seviye = yuva.

		   ⚠️ BUGUN IKI KEZ YANLIS TAVAN KOYDUM, IKISI DE OYUN-ICINDE BOZDU.
		   Once `min(30,…)`, sonra `min(25,…)`. Kullanicinin olcumu ikisini de curuttu:
		       b9 = 39  →  516 = 39  →  **2 sekme acik**
		       b9 = 41  →  516 = 25  →  **1 sekme acik**   ← benim kirpmam yuzunden
		   Yani sekmeler 15'er yuvalik ve bir sekme ancak TAMAMEN kapsaninca aciliyor
		   (30 ≤ 39 → 2 sekme · 15 ≤ 25 < 30 → 1 sekme). Uc sekme = **45 yuva**,
		   ki bu Hazine Odasi'nin tavaniyla (45) birebir ortusuyor — arkadasin
		   *"treasury need lvl 45 max"* dedigi sey tam olarak bu.
		   ⇒ Kirpmak yalnizca oyuncudan yuva CALIYOR. Kaldirildi.

		   ⚠️ Bu deger `getPlayerSave()[516]` ile AYNI kaynaktan gelmek ZORUNDA;
		      ikisi ayrilirsa istemci sandigi hic buyutmuyor. */
		return (int) $this->data['b9'];
	}
	public function getFortressBackpackSave(){
		$ret = [];
		for($i = 0; $i < $this->getFortressBackpackSize() * 12; $i++){
				$ret[] = 0;
		}
		foreach($this->fortressBackpack as $item){
			$save = $item->getSave();
			$slot = $item->slot * 12;
			for($i = 0; $i < 12; $i++)
				$ret[$slot + $i] = $save[$i];
		}
		return join("/", $ret);
	}
	public function hasTower(){
		if ((int)($this->data['tower'] ?? -1) < 0) {
			return false;
		}

		$lvl = isset($this->data['lvl']) ? (int)$this->data['lvl'] : null;
		$lightDungeons = null;
		if (isset($this->data['lightdungeons'])) {
			$decoded = json_decode($this->data['lightdungeons'], true);
			if (is_array($decoded)) {
				$lightDungeons = $decoded;
			}
		}

		if ($lvl === null || !is_array($lightDungeons)) {
			global $db;
			$qry = $db->query('SELECT lvl, lightdungeons FROM players WHERE ID = '.(int)$this->data['ID']);
			$row = $qry->fetch(PDO::FETCH_ASSOC);
			$lvl = isset($row['lvl']) ? (int)$row['lvl'] : -1;
			$decoded = !empty($row['lightdungeons']) ? json_decode($row['lightdungeons'], true) : null;
			$lightDungeons = is_array($decoded) ? $decoded : [];
		}

		return $this->canUnlockTowerByRules($lvl, $lightDungeons);
	}
	private static function canUnlockTowerByRulesFromState($lvl, array $lightDungeons) {
		if ((int)$lvl < 125) {
			return false;
		}

		for ($i = 1; $i <= 9; $i++) {
			if (!isset($lightDungeons[$i]) || (int)$lightDungeons[$i] < 10) {
				return false;
			}
		}

		return true;
	}
	private function canUnlockTowerByRules($lvl, array $lightDungeons) {
		return self::canUnlockTowerByRulesFromState($lvl, $lightDungeons);
	}
	public static function filterUnlockFeatureSignalForPlayer(int $playerId, string $signal): string {
		global $db;

		$signal = trim($signal, " \t\n\r\0\x0B/&");
		if ($signal === '' || $playerId <= 0) {
			return $signal;
		}

		$parts = array_values(array_filter(explode('/', $signal), function ($part) {
			return $part !== '';
		}));
		if (count($parts) < 2) {
			return $signal;
		}

		$stmt = $db->prepare('SELECT lvl, tower, twister, idols, lightdungeons, shadowdungeons FROM players WHERE ID = ? LIMIT 1');
		$stmt->execute([$playerId]);
		$row = $stmt->fetch(PDO::FETCH_ASSOC);
		if (!$row) {
			return '';
		}

		$lightDungeons = [];
		if (!empty($row['lightdungeons'])) {
			$decoded = json_decode($row['lightdungeons'], true);
			if (is_array($decoded)) {
				$lightDungeons = $decoded;
			}
		}

		$lvl = (int)($row['lvl'] ?? 0);
		$towerRulesMet = self::canUnlockTowerByRulesFromState($lvl, $lightDungeons);
		$towerPending = $towerRulesMet && (int)($row['tower'] ?? -1) === -2;
		/* ⚠️ `>= 0` — bkz. unlockFeature() icindeki ayni not. `=== 0` iken kuleye
		   girmis oyuncuda twister/idols sinyalleri BURADA da filtrelenip siliniyordu. */
		$towerUnlocked = $towerRulesMet && (int)($row['tower'] ?? -1) >= 0;
		$twisterPending = $towerUnlocked && $lvl >= 130 && (int)($row['twister'] ?? -1) === -2;
		$idolsPending = $towerUnlocked && $lvl >= 222 && (int)($row['idols'] ?? -1) === -2;
		$shadowDungeons = [];
		if (!empty($row['shadowdungeons'])) {
			$decoded = json_decode($row['shadowdungeons'], true);
			if (is_array($decoded)) {
				$shadowDungeons = $decoded;
			}
		}
		$shadow15Pending = isset($shadowDungeons[15]) && (int)$shadowDungeons[15] === -2;
		$shadow18Pending = isset($shadowDungeons[18]) && (int)$shadowDungeons[18] === -2;

		$filtered = [];
		for ($i = 0; $i + 1 < count($parts); $i += 2) {
			if (!is_numeric($parts[$i]) || !is_numeric($parts[$i + 1])) {
				continue;
			}

			$type = (int)$parts[$i];
			$value = (int)$parts[$i + 1];

			if ($type === 30 && $value === 15 && !$towerPending) {
				continue;
			}
			if ($type === 31 && $value === 15 && !$twisterPending && !$shadow15Pending) {
				continue;
			}
			if ($type === 31 && $value === 18 && !$idolsPending && !$shadow18Pending) {
				continue;
			}

			$filtered[] = (string)$type;
			$filtered[] = (string)$value;
		}

		$result = implode('/', $filtered);
		if ($result !== $signal && function_exists('sf_log_game_event')) {
			sf_log_game_event('unlockfeature.signal_filtered', [
				'player_id' => $playerId,
				'original_signal' => $signal,
				'filtered_signal' => $result,
				'tower_rules_met' => $towerRulesMet,
				'tower' => (int)($row['tower'] ?? -1),
				'twister' => (int)($row['twister'] ?? -1),
				'idols' => (int)($row['idols'] ?? -1)
				,'shadow_15' => isset($shadowDungeons[15]) ? (int)$shadowDungeons[15] : null
				,'shadow_18' => isset($shadowDungeons[18]) ? (int)$shadowDungeons[18] : null
			]);
		}

		return $result;
	}
	private function getSanitizedSpecialDungeonStates(array $dungeon, array $lightDungeons) {
		$lvl = isset($dungeon['lvl']) ? (int)$dungeon['lvl'] : (int)($this->data['lvl'] ?? -1);
		$tower = isset($dungeon['tower']) ? (int)$dungeon['tower'] : -1;
		$twister = isset($dungeon['twister']) ? (int)$dungeon['twister'] : -1;
		$idols = isset($dungeon['idols']) ? (int)$dungeon['idols'] : -1;

		$sanitizedTower = ($tower >= 0 && $this->canUnlockTowerByRules($lvl, $lightDungeons)) ? $tower : -1;
		$sanitizedTwister = ($twister >= 0 && $lvl >= 130 && $sanitizedTower >= 0) ? $twister : -1;
		$sanitizedIdols = ($idols >= 0 && $lvl >= 222 && $sanitizedTower >= 0) ? $idols : -1;

		return [
			'tower' => $sanitizedTower,
			'twister' => $sanitizedTwister,
			'idols' => $sanitizedIdols
		];
	}
	public function hasGuild(){
		return $this->data['guild'] > 0;
	}
	private function getAlbumMultiplier(){
		if($this->data['album'] > 0)
			return 1 + round($this->data['album'] / 2022, 2);
		return 1;
	}
	/**
	 * Exact final Tavern reward for one offer.
	 *
	 * Silver is stored in DB/client silver units (100 silver = 1 displayed gold).
	 * Both fields are capped below signed-int overflow. The base gold ceiling is
	 * reachable without perks; Premium/Boost/God Mayhem raise the effective
	 * ceiling up to the hard ceiling. `tavern_gold_cap` is a flat GOLD bonus.
	 *
	 * @return array{exp:int,silver:int}
	 */
	public function getTavernQuestReward($slot){
		$slot = max(1, min(3, (int)$slot));
		$clientMax = max(1, min(2147483000, (int)($GLOBALS['tavernQuestClientValueMax'] ?? 2000000000)));

		$goldMult = max(1.0, (float)gm_mult($this->data, 'tavern_gold'));
		$rawSilver = max(0.0, (float)($this->data['quest_silver'.$slot] ?? 0))
			* (1 + max(0, (int)$this->data['tower']) / 100)
			* (1 + self::getGuildBonusNew((int)$this->data['guild'], 'guild_skill_treasure') / 100)
			* $goldMult;
		$baseGoldCap = max(1, (int)($GLOBALS['tavernQuestBaseGoldCap'] ?? 10000000));
		$hardGoldCap = max($baseGoldCap, (int)($GLOBALS['tavernQuestHardGoldCap'] ?? 20000000));
		$perkCapGold = (int)round($baseGoldCap * min(2.0, $goldMult));
		$flatCapGold = max(0, (int)gm_bonus($this->data, 'tavern_gold_cap'));
		/* ★ 2026-12: the Mystic "gold limit" upgrades (flat) and the Guild Camp
		   Secret Vault (%) are added ON TOP of the hard limit, so each upgrade
		   really adds gold. Before, the flat bonus sat inside the 20M hard limit
		   and did nothing for players who already reached it.
		   `silver` = what the client can show (≤ ~20M gold);
		   `silver_paid` = what the player receives (questFinish pays this). */
		if (!function_exists('sf_camp_bonus')) require_once __DIR__ . '/guild_camp.php';
		$vaultPct = sf_camp_bonus($this->data, 'tavern_gold_limit');
		$effectiveGoldCap = (int) round((min($hardGoldCap, $perkCapGold) + $flatCapGold) * (1 + $vaultPct / 100));
		$paidSilver = (int)min((float)$effectiveGoldCap * 100.0, round($rawSilver), 9.0e15);
		$silver = (int)min((float)$clientMax, (float)$paidSilver);

		if((int)$this->data['lvl'] >= (int)($GLOBALS['levelLimit'] ?? PHP_INT_MAX)){
			$exp = 0;
		}else{
			$xpMult = max(1.0, (float)gm_mult($this->data, 'tavern_exp'));
			$xpBoost = function_exists('sf_boost_mult') ? max(1.0, (float)sf_boost_mult($this->data, 'xp')) : 1.0;
			$rawExp = max(0.0, (float)($this->data['quest_exp'.$slot] ?? 0))
				* $this->getAlbumMultiplier()
				* (1 + self::getGuildBonusNew((int)$this->data['guild'], 'guild_skill_instructor') / 100)
				* $xpMult * $xpBoost;
			$levelNeed = max(1, (int)Player::getExp(max(0, (int)$this->data['lvl'] - 1)));
			$levelFraction = max(0.01, min(1.0, (float)($GLOBALS['tavernQuestXpLevelFractionCap'] ?? 0.20)));
			/* ★ Mystic/premium `tavern_exp` also raises the 20%-of-level ceiling (max x2),
			   same as gold. Without this a high-level quest already sits on the
			   ceiling and the XP bonus never shows. */
			$exp = (int)min((float)$clientMax, floor($levelNeed * $levelFraction * min(2.0, $xpMult)), round($rawExp));
		}

		return ['exp'=>max(0,$exp), 'silver'=>max(0,$silver), 'silver_paid'=>max(0,$paidSilver)];
	}
	public static function getGuildBonusNew($guildID, $skill) {
		global $db;
		if($guildID <= 0) return 0;
		$qry = $db->query('SELECT sum(skill_instructor) as guild_skill_instructor, sum(skill_treasure) as guild_skill_treasure, guilds.dungeon FROM players LEFT JOIN guilds ON guilds.ID = players.guild WHERE guild = '.$guildID);
		$guild_bonus = $qry->fetch (PDO::FETCH_ASSOC);
		// ★ Üyesiz guild'de SUM() NULL döner; PDO ATTR_ORACLE_NULLS ile '' olur ve
		//   PHP 8'de "Unsupported operand types: string * float" FATAL verir.
		//   Silinmiş guild'de LEFT JOIN yüzünden `dungeon` de '' olabilir. (bkz. guild.php:41)
		if (!is_array($guild_bonus)) $guild_bonus = [];
		$skillValue = (int) ($guild_bonus[$skill] ?? 0);
		$dungeon    = (int) ($guild_bonus['dungeon'] ?? 0);
		return min(200, round(0.2 * $skillValue) + ($dungeon * 2));
	}
	public function toiletFullToday(){
		//if not same day or been more than 24 hours
		if(($GLOBALS["CURRTIME"] / 86400) % 365 != ($this->data['wcdate'] / 86400) % 365 || $GLOBALS["CURRTIME"] - $this->data['wcdate'] > 86400)
			return 0;
		return 1;
	}
	public function toiletFull(){
		return Account::getWcRequiredExp($this->data['wcaura']) > $this->data['wcexp'];
	}
	public static function getWagesPerHour($lvl){
		return 9 + round(pow($lvl, 2.9));
	}
	public static function getQuestGold($lvl, $goldBonus) {
		$lvl = max(1, (int)$lvl);
		$goldBonus = max(0.0, (float)$goldBonus);
		$a = (int)($lvl * $lvl * ($lvl * 3 + 7));
		$b = (int)($lvl * $lvl * ($lvl * 2 + 7));
		$c = (int)($lvl + 3);
		$d = (int)($lvl + 2);
		$e = ((rand(min($a,$b), max($a,$b)) / 9) + rand(min($c,$d), max($c,$d))) * $goldBonus;
		/* One duration unit contributes at most one quarter of the normal four-unit
		   Tavern ceiling. Wheel/item formulas sharing this base remain bounded too. */
		$unitCap = max(1, (int)floor(((int)($GLOBALS['tavernQuestBaseGoldCap'] ?? 10000000) * 100) / 4));
		return min(max(0, (int)round($e)), $unitCap);
	}
	/**
	 * ARENA (PvP) dövüş ödülü — [exp, gold].  (Faz 10 · N4a devamı, D-81)
	 *
	 * ★ NEDEN VAR: client'ın savaş sonucu ekranı `fightresult.battlereward` içindeki
	 *   `exp` (dizin 3) ve `gold` (dizin 2) alanlarını okuyor; bunlar 0 gönderilirse
	 *   ekranda YALNIZ honor satırı görünür (kullanıcı bildirimi). Orijinal sunucu
	 *   HAR'ında gerçek bir arena galibiyeti: `1/1/0/41267/0/97/0/119565/117805/…`
	 *   → exp GERÇEKTEN veriliyor (gold o örnekte 0'dı).
	 *
	 * ★ TABAN: görev formülünün AYNISI (tek süre birimi), sonra ayarlanabilir oran.
	 *   Etkinlik bonusları görevlerdekiyle aynı yoldan geçer → ekranda
	 *   "incl. 2x event bonus" doğru görünür.
	 *
	 * ⚠️ Ölçek SALDIRANIN seviyesine bağlı, rakibinkine DEĞİL: rakip seviyesi
	 *   kullanılsaydı düşük seviyeli oyuncu Hall of Fame'den yüksek seviyeli birini
	 *   seçip XP çiftliği yapardı.
	 *
	 * @return array{0:int,1:int} [exp, gold]
	 */
	public static function getArenaFightReward($lvl): array
	{
		$lvl = max(1, (int) $lvl);
		$xpbonus = $GLOBALS['xpbonus'];
		$goldbonus = $GLOBALS['goldbonus'];
		$xpGenVersion = $GLOBALS['xpGenVersion'];
		$gE = Misc::getEvent();
		if ($gE[1] == 1) {
			$xpbonus = max($xpbonus, $GLOBALS["event_xpbonus"]);   // event ASLA temeli dusurmesin
		}
		if ($gE[2] == 1) {
			$goldbonus = max($goldbonus, $GLOBALS["event_goldbonus"]); // event ASLA temeli dusurmesin
		}
		$expFactor = max(0.0, (float) ($GLOBALS['arenaXpFightRewardFactor'] ?? 0.25));
		$goldFactor = max(0.0, (float) ($GLOBALS['arenaGoldFightRewardFactor'] ?? 0.10));

		$exp = (int) max(0, round(self::getQuestExp($lvl, $xpbonus, $xpGenVersion, 1) * $expFactor));
		$gold = (int) max(0, round(self::getQuestGold($lvl, $goldbonus) * $goldFactor));

		return [$exp, $gold];
	}

	//returns an array with 3 values: exp, silver, duration
	public static function generateQuest($lvl, $perm = 0, $loo = 0){
		$xpbonus = $GLOBALS['xpbonus'];
		$goldbonus = $GLOBALS['goldbonus'];
		$xpGenVersion = $GLOBALS['xpGenVersion'];
		$gE = Misc::getEvent();
		if($gE[1] == 1) {
			$xpbonus = max($xpbonus, $GLOBALS["event_xpbonus"]);   // event ASLA temeli dusurmesin
		}
		if($gE[2] == 1) {
			$goldbonus = max($goldbonus, $GLOBALS["event_goldbonus"]); // event ASLA temeli dusurmesin
		}
		//random duration 5, 10, 15, 20 min
		if($loo != 0) {
			// Wheel of Fortune duration
			$duration = $loo == 1 ? 2 : 4;
		}else{
			$duration = rand(1,4);
		}
		//TODO: Normal quest time 0.05 = 15 sec, 0.2 = 1 minute
		$exp = self::getQuestExp($lvl, $xpbonus, $xpGenVersion, $duration);
		//Lvl up system by Zsolt
		if ($lvl > 0) {$exp = $exp / 1.3;}
		if ($lvl > 1) {$exp = $exp / 1.1;}
		if ($lvl > 2) {$exp = $exp / 1.1;}
		if ($lvl > 3) {$exp = $exp / 1.07;}
		if ($lvl > 4) {$exp = $exp / 1.06;}
		if ($lvl > 5) {$exp = $exp / 1.05;}
		if ($lvl > 6) {$exp = $exp / 1.04;}
		if ($lvl > 7) {$exp = $exp / 1.03;}
		if ($lvl > 8) {$exp = $exp / 1.05;}
		if ($lvl > 9) {$exp = $exp / 1.02;}
		if ($lvl > 10) {$exp = $exp / 1.06;}
		if ($lvl > 11) {$exp = $exp / 1.01;}
		if ($lvl > 12) {$exp = $exp / 1.01;}
		if ($lvl > 13) {$exp = $exp / 1.01;}
		if ($lvl > 14) {$exp = $exp / 1.01;}
		if ($lvl > 15) {$exp = $exp / 1.01;}
		if ($lvl > 16) {$exp = $exp / 1.02;}
		if ($lvl > 17) {$exp = $exp / 1.01;}
		if ($lvl > 18) {$exp = $exp / 1.01;}
		if ($lvl > 19) {$exp = $exp / 1.01;}
		if ($lvl > 20) {$exp = $exp / 1.01;}
		if ($lvl > 21) {$exp = $exp / 1.02;}
		if ($lvl > 22) {$exp = $exp / 1.02;}
		if ($lvl > 23) {$exp = $exp / 1.01;}
		if ($lvl > 24) {$exp = $exp / 1.01;}
		if ($lvl > 25) {$exp = $exp / 1.01;}
		if ($lvl > 26) {$exp = $exp / 1.01;}
		if ($lvl > 27) {$exp = $exp / 1.01;}
		if ($lvl > 28) {$exp = $exp / 1.01;}
		if ($lvl > 29) {$exp = $exp / 1.01;}
		if ($lvl > 30) {$exp = $exp / 1.01;}
		if ($lvl > 31) {$exp = $exp / 1.01;}
		if ($lvl > 32) {$exp = $exp / 1.01;}
		if ($lvl > 33) {$exp = $exp / 1.02;}
		if ($lvl > 34) {$exp = $exp / 1.01;}
		if ($lvl > 35) {$exp = $exp / 1.01;}
		if ($lvl > 36) {$exp = $exp / 1.01;}
		if ($lvl > 37) {$exp = $exp / 1.01;}
		if ($lvl > 38) {$exp = $exp / 1.01;}
		if ($lvl > 39) {$exp = $exp / 1.01;}
		if ($lvl > 40) {$exp = $exp / 1.02;}
		if ($lvl > 41) {$exp = $exp / 1.01;}
		if ($lvl > 42) {$exp = $exp / 1.01;}
		if ($lvl > 43) {$exp = $exp / 1.01;}
		if ($lvl > 44) {$exp = $exp / 1.01;}
		if ($lvl > 45) {$exp = $exp / 1.01;}
		if ($lvl > 46) {$exp = $exp / 1.01;}
		if ($lvl > 47) {$exp = $exp / 1.01;}
		if ($lvl > 48) {$exp = $exp / 1.01;}
		if ($lvl > 49) {$exp = $exp / 1.01;}
		if ($lvl > 50) {$exp = $exp / 1.01;}
		if ($lvl > 51) {$exp = $exp / 1.01;}
		if ($lvl > 52) {$exp = $exp / 1.02;}
		if ($lvl > 53) {$exp = $exp / 1.01;}
		if ($lvl > 54) {$exp = $exp / 1.01;}
		if ($lvl > 55) {$exp = $exp / 1.01;}
		if ($lvl > 56) {$exp = $exp / 1.01;}
		if ($lvl > 57) {$exp = $exp / 1.01;}
		if ($lvl > 58) {$exp = $exp / 1.01;}
		if ($lvl > 59) {$exp = $exp / 1.01;}
		if ($lvl > 60) {$exp = $exp / 1.01;}
		if ($lvl > 61) {$exp = $exp / 1.01;}
		if ($lvl > 62) {$exp = $exp / 1.01;}
		if ($lvl > 63) {$exp = $exp / 1.01;}
		if ($lvl > 64) {$exp = $exp / 1.01;}
		if ($lvl > 65) {$exp = $exp / 1.001;}
		if ($lvl > 66) {$exp = $exp / 1.01;}
		if ($lvl > 67) {$exp = $exp / 1.01;}
		if ($lvl > 68) {$exp = $exp / 1.01;}
		if ($lvl > 69) {$exp = $exp / 1.01;}
		if ($lvl > 70) {$exp = $exp / 1.01;}
		if ($lvl > 71) {$exp = $exp / 1.01;}
		if ($lvl > 72) {$exp = $exp / 1.01;}
		if ($lvl > 73) {$exp = $exp / 1.01;}
		if ($lvl > 74) {$exp = $exp / 1.01;}
		if ($lvl > 75) {$exp = $exp / 1.01;}
		if ($lvl > 76) {$exp = $exp / 1.01;}
		if ($lvl > 77) {$exp = $exp / 1.01;}
		if ($lvl > 78) {$exp = $exp / 1.01;}
		if ($lvl > 79) {$exp = $exp / 1.02;}
		if ($lvl > 80) {$exp = $exp / 1.01;}
		if ($lvl > 81) {$exp = $exp / 1.01;}
		if ($lvl > 82) {$exp = $exp / 1.01;}
		if ($lvl > 83) {$exp = $exp / 1.01;}
		if ($lvl > 84) {$exp = $exp / 1.01;}
		if ($lvl > 85) {$exp = $exp / 1.01;}
		if ($lvl > 86) {$exp = $exp / 1.01;}
		if ($lvl > 87) {$exp = $exp / 1.01;}
		if ($lvl > 88) {$exp = $exp / 1.01;}
		if ($lvl > 89) {$exp = $exp / 1.01;}
		if ($lvl > 90) {$exp = $exp / 1.01;}
		if ($lvl > 91) {$exp = $exp / 1.01;}
		if ($lvl > 92) {$exp = $exp / 1.001;}
		if ($lvl > 93) {$exp = $exp / 1.01;}
		if ($lvl > 94) {$exp = $exp / 1.01;}
		if ($lvl > 95) {$exp = $exp / 1.01;}
		if ($lvl > 96) {$exp = $exp / 1.01;}
		if ($lvl > 97) {$exp = $exp / 1.015;}
		if ($lvl > 98) {$exp = $exp / 1.01;}
		if ($lvl > 99) {$exp = $exp / 1.01;}
		if ($lvl > 100) {$exp = $exp / 1.0065;}
		if ($lvl > 101) {$exp = $exp / 1.0065;}
		if ($lvl > 102) {$exp = $exp / 1.0065;}
		if ($lvl > 103) {$exp = $exp / 1.0065;}
		if ($lvl > 104) {$exp = $exp / 1.0065;}
		if ($lvl > 105) {$exp = $exp / 1.0065;}
		if ($lvl > 106) {$exp = $exp / 1.0065;}
		if ($lvl > 107) {$exp = $exp / 1.0065;}
		if ($lvl > 108) {$exp = $exp / 1.0065;}
		if ($lvl > 109) {$exp = $exp / 1.0065;}
		if ($lvl > 110) {$exp = $exp / 1.0065;}
		if ($lvl > 111) {$exp = $exp / 1.0065;}
		if ($lvl > 112) {$exp = $exp / 1.0065;}
		if ($lvl > 113) {$exp = $exp / 1.0065;}
		if ($lvl > 114) {$exp = $exp / 1.0065;}
		if ($lvl > 115) {$exp = $exp / 1.0065;}
		if ($lvl > 116) {$exp = $exp / 1.0065;}
		if ($lvl > 117) {$exp = $exp / 1.0065;}
		if ($lvl > 118) {$exp = $exp / 1.0065;}
		if ($lvl > 119) {$exp = $exp / 1.0065;}
		if ($lvl > 120) {$exp = $exp / 1.0065;}
		if ($lvl > 121) {$exp = $exp / 1.0065;}
		if ($lvl > 122) {$exp = $exp / 1.0065;}
		if ($lvl > 123) {$exp = $exp / 1.0065;}
		if ($lvl > 124) {$exp = $exp / 1.0065;}
		if ($lvl > 125) {$exp = $exp / 1.0065;}
		if ($lvl > 126) {$exp = $exp / 1.0065;}
		if ($lvl > 127) {$exp = $exp / 1.0065;}
		if ($lvl > 128) {$exp = $exp / 1.0065;}
		if ($lvl > 129) {$exp = $exp / 1.0065;}
		if ($lvl > 130) {$exp = $exp / 1.0065;}
		if ($lvl > 131) {$exp = $exp / 1.0065;}
		if ($lvl > 132) {$exp = $exp / 1.0065;}
		if ($lvl > 133) {$exp = $exp / 1.0065;}
		if ($lvl > 134) {$exp = $exp / 1.0065;}
		if ($lvl > 135) {$exp = $exp / 1.0065;}
		if ($lvl > 136) {$exp = $exp / 1.0065;}
		if ($lvl > 137) {$exp = $exp / 1.0065;}
		if ($lvl > 138) {$exp = $exp / 1.0065;}
		if ($lvl > 139) {$exp = $exp / 1.0065;}
		if ($lvl > 140) {$exp = $exp / 1.0065;}
		if ($lvl > 141) {$exp = $exp / 1.0065;}
		if ($lvl > 142) {$exp = $exp / 1.0065;}
		if ($lvl > 143) {$exp = $exp / 1.0065;}
		if ($lvl > 144) {$exp = $exp / 1.0065;}
		if ($lvl > 145) {$exp = $exp / 1.0065;}
		if ($lvl > 146) {$exp = $exp / 1.0065;}
		if ($lvl > 147) {$exp = $exp / 1.0065;}
		if ($lvl > 148) {$exp = $exp / 1.0065;}
		if ($lvl > 149) {$exp = $exp / 1.0005;}
		if ($lvl > 150) {$exp = $exp / 1.0005;}
		if ($lvl > 151) {$exp = $exp / 1.0005;}
		if ($lvl > 152) {$exp = $exp / 1.0005;}
		if ($lvl > 153) {$exp = $exp / 1.0005;}
		if ($lvl > 154) {$exp = $exp / 1.0005;}
		if ($lvl > 155) {$exp = $exp / 1.0005;}
		if ($lvl > 156) {$exp = $exp / 1.0005;}
		if ($lvl > 157) {$exp = $exp / 1.0005;}
		if ($lvl > 158) {$exp = $exp / 1.0005;}
		if ($lvl > 159) {$exp = $exp / 1.0005;}
		if ($lvl > 160) {$exp = $exp / 1.0005;}
		if ($lvl > 161) {$exp = $exp / 1.0005;}
		if ($lvl > 162) {$exp = $exp / 1.0005;}
		if ($lvl > 163) {$exp = $exp / 1.0005;}
		if ($lvl > 164) {$exp = $exp / 1.0005;}
		if ($lvl > 165) {$exp = $exp / 1.0005;}
		if ($lvl > 166) {$exp = $exp / 1.0005;}
		if ($lvl > 167) {$exp = $exp / 1.0005;}
		if ($lvl > 168) {$exp = $exp / 1.0005;}
		if ($lvl > 169) {$exp = $exp / 1.0005;}
		if ($lvl > 170) {$exp = $exp / 1.0005;}
		if ($lvl > 171) {$exp = $exp / 1.0005;}
		if ($lvl > 172) {$exp = $exp / 1.0005;}
		if ($lvl > 173) {$exp = $exp / 1.0005;}
		if ($lvl > 174) {$exp = $exp / 1.0005;}
		if ($lvl > 175) {$exp = $exp / 1.0006;}
		if ($lvl > 176) {$exp = $exp / 1.0006;}
		if ($lvl > 177) {$exp = $exp / 1.0006;}
		if ($lvl > 178) {$exp = $exp / 1.0006;}
		if ($lvl > 179) {$exp = $exp / 1.0006;}
		if ($lvl > 180) {$exp = $exp / 1.0006;}
		if ($lvl > 181) {$exp = $exp / 1.0006;}
		if ($lvl > 182) {$exp = $exp / 1.0006;}
		if ($lvl > 183) {$exp = $exp / 1.0007;}
		if ($lvl > 184) {$exp = $exp / 1.0006;}
		if ($lvl > 185) {$exp = $exp / 1.0006;}
		if ($lvl > 186) {$exp = $exp / 1.0006;}
		if ($lvl > 187) {$exp = $exp / 1.0006;}
		if ($lvl > 188) {$exp = $exp / 1.0006;}
		if ($lvl > 189) {$exp = $exp / 1.0006;}
		if ($lvl > 190) {$exp = $exp / 1.0006;}
		if ($lvl > 191) {$exp = $exp / 1.0006;}
		if ($lvl > 192) {$exp = $exp / 1.0006;}
		if ($lvl > 193) {$exp = $exp / 1.0006;}
		if ($lvl > 194) {$exp = $exp / 1.0006;}
		if ($lvl > 195) {$exp = $exp / 1.0006;}
		if ($lvl > 196) {$exp = $exp / 1.0006;}
		if ($lvl > 197) {$exp = $exp / 1.0006;}
		if ($lvl > 198) {$exp = $exp / 1.0006;}
		if ($lvl > 199) {$exp = $exp / 1.0006;}
		if ($lvl > 200) {$exp = $exp / 1.0065;}
		if ($lvl > 201) {$exp = $exp / 1.0065;}
		if ($lvl > 202) {$exp = $exp / 1.0065;}
		if ($lvl > 203) {$exp = $exp / 1.0065;}
		if ($lvl > 204) {$exp = $exp / 1.0065;}
		if ($lvl > 205) {$exp = $exp / 1.0065;}
		if ($lvl > 206) {$exp = $exp / 1.0065;}
		if ($lvl > 207) {$exp = $exp / 1.0065;}
		if ($lvl > 208) {$exp = $exp / 1.0065;}
		if ($lvl > 209) {$exp = $exp / 1.0065;}
		if ($lvl > 210) {$exp = $exp / 1.0065;}
		if ($lvl > 211) {$exp = $exp / 1.0065;}
		if ($lvl > 212) {$exp = $exp / 1.0065;}
		if ($lvl > 213) {$exp = $exp / 1.0005;}
		if ($lvl > 214) {$exp = $exp / 1.0065;}
		if ($lvl > 215) {$exp = $exp / 1.0065;}
		if ($lvl > 216) {$exp = $exp / 1.0065;}
		if ($lvl > 217) {$exp = $exp / 1.0065;}
		if ($lvl > 218) {$exp = $exp / 1.0065;}
		if ($lvl > 219) {$exp = $exp / 1.0065;}
		if ($lvl > 220) {$exp = $exp / 1.0065;}
		if ($lvl > 221) {$exp = $exp / 1.0065;}
		if ($lvl > 222) {$exp = $exp / 1.0065;}
		if ($lvl > 223) {$exp = $exp / 1.0065;}
		if ($lvl > 224) {$exp = $exp / 1.0065;}
		if ($lvl > 225) {$exp = $exp / 1.0065;}
		if ($lvl > 226) {$exp = $exp / 1.0065;}
		if ($lvl > 227) {$exp = $exp / 1.0065;}
		if ($lvl > 228) {$exp = $exp / 1.0065;}
		if ($lvl > 229) {$exp = $exp / 1.0065;}
		if ($lvl > 230) {$exp = $exp / 1.0065;}
		if ($lvl > 231) {$exp = $exp / 1.0065;}
		if ($lvl > 232) {$exp = $exp / 1.0065;}
		if ($lvl > 233) {$exp = $exp / 1.0065;}
		if ($lvl > 234) {$exp = $exp / 1.0065;}
		if ($lvl > 235) {$exp = $exp / 1.0065;}
		if ($lvl > 236) {$exp = $exp / 1.0065;}
		if ($lvl > 237) {$exp = $exp / 1.0065;}
		if ($lvl > 238) {$exp = $exp / 1.0065;}
		if ($lvl > 239) {$exp = $exp / 1.0065;}
		if ($lvl > 240) {$exp = $exp / 1.0065;}
		if ($lvl > 241) {$exp = $exp / 1.0065;}
		if ($lvl > 242) {$exp = $exp / 1.0065;}
		if ($lvl > 243) {$exp = $exp / 1.0065;}
		if ($lvl > 244) {$exp = $exp / 1.0065;}
		if ($lvl > 245) {$exp = $exp / 1.0065;}
		if ($lvl > 246) {$exp = $exp / 1.0065;}
		if ($lvl > 247) {$exp = $exp / 1.0065;}
		if ($lvl > 248) {$exp = $exp / 1.0065;}
		if ($lvl > 249) {$exp = $exp / 1.0072;}
		if ($lvl > 250) {$exp = $exp / 1.0072;}
		if ($lvl > 251) {$exp = $exp / 1.0072;}
		if ($lvl > 252) {$exp = $exp / 1.0072;}
		if ($lvl > 253) {$exp = $exp / 1.0072;}
		if ($lvl > 254) {$exp = $exp / 1.0072;}
		if ($lvl > 255) {$exp = $exp / 1.0072;}
		if ($lvl > 256) {$exp = $exp / 1.0072;}
		if ($lvl > 257) {$exp = $exp / 1.0072;}
		if ($lvl > 258) {$exp = $exp / 1.0072;}
		if ($lvl > 259) {$exp = $exp / 1.0072;}
		if ($lvl > 260) {$exp = $exp / 1.0072;}
		if ($lvl > 261) {$exp = $exp / 1.0072;}
		if ($lvl > 262) {$exp = $exp / 1.0072;}
		if ($lvl > 263) {$exp = $exp / 1.0072;}
		if ($lvl > 264) {$exp = $exp / 1.0072;}
		if ($lvl > 265) {$exp = $exp / 1.0072;}
		if ($lvl > 266) {$exp = $exp / 1.0072;}
		if ($lvl > 267) {$exp = $exp / 1.0072;}
		if ($lvl > 268) {$exp = $exp / 1.0072;}
		if ($lvl > 269) {$exp = $exp / 1.0072;}
		if ($lvl > 270) {$exp = $exp / 1.0072;}
		if ($lvl > 271) {$exp = $exp / 1.0072;}
		if ($lvl > 272) {$exp = $exp / 1.0072;}
		if ($lvl > 273) {$exp = $exp / 1.0072;}
		if ($lvl > 274) {$exp = $exp / 1.0072;}
		if ($lvl > 275) {$exp = $exp / 1.0072;}
		if ($lvl > 276) {$exp = $exp / 1.0072;}
		if ($lvl > 277) {$exp = $exp / 1.0072;}
		if ($lvl > 278) {$exp = $exp / 1.0072;}
		if ($lvl > 279) {$exp = $exp / 1.0072;}
		if ($lvl > 280) {$exp = $exp / 1.0072;}
		if ($lvl > 281) {$exp = $exp / 1.0072;}
		if ($lvl > 282) {$exp = $exp / 1.0072;}
		if ($lvl > 283) {$exp = $exp / 1.0072;}
		if ($lvl > 284) {$exp = $exp / 1.0072;}
		if ($lvl > 285) {$exp = $exp / 1.0072;}
		if ($lvl > 286) {$exp = $exp / 1.0072;}
		if ($lvl > 287) {$exp = $exp / 1.0072;}
		if ($lvl > 288) {$exp = $exp / 1.0072;}
		if ($lvl > 289) {$exp = $exp / 1.0072;}
		if ($lvl > 290) {$exp = $exp / 1.0072;}
		if ($lvl > 291) {$exp = $exp / 1.0072;}
		if ($lvl > 292) {$exp = $exp / 1.0072;}
		if ($lvl > 293) {$exp = $exp / 1.0072;}
		if ($lvl > 294) {$exp = $exp / 1.0072;}
		if ($lvl > 295) {$exp = $exp / 1.0072;}
		if ($lvl > 296) {$exp = $exp / 1.0072;}
		if ($lvl > 297) {$exp = $exp / 1.0072;}
		if ($lvl > 298) {$exp = $exp / 1.0072;}
		if ($lvl > 299) {$exp = $exp / 1.0025;}
		if ($lvl > 300) {$exp = $exp / 1.004;}
		if ($lvl > 301) {$exp = $exp / 1.002;}
		if ($lvl > 302) {$exp = $exp / 1.002;}
		if ($lvl > 303) {$exp = $exp / 1.002;}
		if ($lvl > 304) {$exp = $exp / 1.002;}
		if ($lvl > 305) {$exp = $exp / 1.002;}
		if ($lvl > 306) {$exp = $exp / 1.002;}
		if ($lvl > 307) {$exp = $exp / 1.002;}
		if ($lvl > 308) {$exp = $exp / 1.002;}
		if ($lvl > 309) {$exp = $exp / 1.002;}
		if ($lvl > 310) {$exp = $exp / 1.003;}
		if ($lvl > 311) {$exp = $exp / 1.002;}
		if ($lvl > 312) {$exp = $exp / 1.002;}
		if ($lvl > 313) {$exp = $exp / 1.002;}
		if ($lvl > 314) {$exp = $exp / 1.002;}
		if ($lvl > 315) {$exp = $exp / 1.002;}
		if ($lvl > 316) {$exp = $exp / 1.002;}
		if ($lvl > 317) {$exp = $exp / 1.002;}
		if ($lvl > 318) {$exp = $exp / 1.002;}
		if ($lvl > 319) {$exp = $exp / 1.002;}
		if ($lvl > 320) {$exp = $exp / 1.0002;}
		if ($lvl > 321) {$exp = $exp / 1.002;}
		if ($lvl > 322) {$exp = $exp / 1.002;}
		if ($lvl > 323) {$exp = $exp / 1.002;}
		if ($lvl > 324) {$exp = $exp / 1.002;}
		if ($lvl > 325) {$exp = $exp / 1.002;}
		if ($lvl > 326) {$exp = $exp / 1.0002;}
		if ($lvl > 327) {$exp = $exp / 1.002;}
		if ($lvl > 328) {$exp = $exp / 1.002;}
		if ($lvl > 329) {$exp = $exp / 1.004;}
		if ($lvl > 330) {$exp = $exp / 1.002;}
		if ($lvl > 331) {$exp = $exp / 1.002;}
		if ($lvl > 332) {$exp = $exp / 1.002;}
		if ($lvl > 333) {$exp = $exp / 1.002;}
		if ($lvl > 334) {$exp = $exp / 1.002;}
		if ($lvl > 335) {$exp = $exp / 1.0002;}
		if ($lvl > 336) {$exp = $exp / 1.002;}
		if ($lvl > 337) {$exp = $exp / 1.002;}
		if ($lvl > 338) {$exp = $exp / 1.0002;}
		if ($lvl > 339) {$exp = $exp / 1.002;}
		if ($lvl > 340) {$exp = $exp / 1.001;}
		if ($lvl > 341) {$exp = $exp / 1.0002;}
		if ($lvl > 342) {$exp = $exp / 1.002;}
		if ($lvl > 343) {$exp = $exp / 1.0001;}
		if ($lvl > 344) {$exp = $exp / 1.002;}
		if ($lvl > 345) {$exp = $exp / 1.0005;}
		if ($lvl > 346) {$exp = $exp / 1.001;}
		if ($lvl > 347) {$exp = $exp / 1.0002;}
		if ($lvl > 348) {$exp = $exp / 1.0002;}
		if ($lvl > 349) {$exp = $exp / 1.0001;}
		if ($lvl > 350) {$exp = $exp / 1.0001;}
		if ($lvl > 351) {$exp = $exp / 1.0001;}
		if ($lvl > 352) {$exp = $exp / 1.0001;}
		if ($lvl > 353) {$exp = $exp / 1.0001;}
		if ($lvl > 354) {$exp = $exp / 1.0001;}
		if ($lvl > 355) {$exp = $exp / 1.0001;}
		if ($lvl > 356) {$exp = $exp / 1.0001;}
		if ($lvl > 357) {$exp = $exp / 1.0001;}
		if ($lvl > 358) {$exp = $exp / 1.0001;}
		if ($lvl > 359) {$exp = $exp / 1.0001;}
		if ($lvl > 360) {$exp = $exp / 1.0001;}
		if ($lvl > 361) {$exp = $exp / 1.0001;}
		if ($lvl > 362) {$exp = $exp / 1.0001;}
		if ($lvl > 363) {$exp = $exp / 1.0001;}
		if ($lvl > 364) {$exp = $exp / 1.0001;}
		if ($lvl > 365) {$exp = $exp / 1.0001;}
		if ($lvl > 366) {$exp = $exp / 1.0001;}
		if ($lvl > 367) {$exp = $exp / 1.0001;}
		if ($lvl > 368) {$exp = $exp / 1.0001;}
		if ($lvl > 369) {$exp = $exp / 1.0001;}
		if ($lvl > 370) {$exp = $exp / 1.0001;}
		if ($lvl > 371) {$exp = $exp / 1.0001;}
		if ($lvl > 372) {$exp = $exp / 1.0001;}
		if ($lvl > 373) {$exp = $exp / 1.0001;}
		if ($lvl > 374) {$exp = $exp / 1.0001;}
		if ($lvl > 375) {$exp = $exp / 1.0001;}
		if ($lvl > 376) {$exp = $exp / 1.0001;}
		if ($lvl > 377) {$exp = $exp / 1.0001;}
		if ($lvl > 378) {$exp = $exp / 1.0001;}
		if ($lvl > 379) {$exp = $exp / 1.0001;}
		if ($lvl > 380) {$exp = $exp / 1.0001;}
		if ($lvl > 381) {$exp = $exp / 1.0001;}
		if ($lvl > 382) {$exp = $exp / 1.0001;}
		if ($lvl > 383) {$exp = $exp / 1.0001;}
		if ($lvl > 384) {$exp = $exp / 1.0001;}
		if ($lvl > 385) {$exp = $exp / 1.0001;}
		if ($lvl > 386) {$exp = $exp / 1.0001;}
		if ($lvl > 387) {$exp = $exp / 1.0001;}
		if ($lvl > 388) {$exp = $exp / 1.0001;}
		if ($lvl > 389) {$exp = $exp / 1.0001;}
		if ($lvl > 390) {$exp = $exp / 1.0001;}
		if ($lvl > 391) {$exp = $exp / 1.0001;}
		if ($lvl > 392) {$exp = $exp / 1.0001;}
		if ($lvl > 393) {$exp = $exp / 1.0001;}
		if ($lvl > 394) {$exp = $exp / 1.0001;}
		if ($lvl > 395) {$exp = $exp / 1.0001;}
		if ($lvl > 396) {$exp = $exp / 1.0001;}
		if ($lvl > 397) {$exp = $exp / 1.0001;}
		if ($lvl > 398) {$exp = $exp / 1.0001;}
		if ($lvl > 399) {$exp = $exp / 1.0001;}
		//Max level by Greg
		if($lvl >= $GLOBALS["levelLimit"]) {
			$exp = 0;
		}
		$silver = self::getQuestGold($lvl, $goldbonus) * $duration;
		/*if($perm == '13' && $lvl < 750) {
			$exp *= 8;
		}*/
		//By Jack
		//No travel (0:00 duration) setting
		if(isset($GLOBALS['skipAdventureTravel']) && $GLOBALS['skipAdventureTravel'] == true) {
			$duration = 0;
		}	
		return ['exp' => $exp, 'silver' => $silver, 'duration' => $duration * 300];
	}
	public static function getQuestExp($lvl, $xpbonus, $ver, $duration) {
		switch($ver) {
			case 1 :
				// V1: Easy servers, more xp
				$exp = floor(Player::getExp($lvl - 1) / (2 + ($lvl * 0.05)) * (0.85 + mt_rand() / mt_getrandmax() * 0.3)) * $duration;
				$exp = $exp * $xpbonus;
				return $exp;
			case 2 :
				// V2: Real xp, for hard and medium servers
				$gexp = $lvl * $lvl / 5 * 16;
				$m = mt_rand(900, 1100) / 1000; // Multiplier
				$exp = rand($lvl * 7 + 5, $lvl * 35 + 300) + $gexp * $m;
				$exp = $exp * $xpbonus;
				return $exp;
			default:
				return 0;
		}
	}
	public static function getStatPrice($stat){
		if($stat > 3151)
			return 1000000000;
		$stats = [25, 30, 35, 40, 45, 50, 55, 60, 65, 70, 75, 75, 80, 85, 90, 95, 95, 100, 105, 110, 115, 120, 125, 135, 140, 150, 155, 160, 170, 175, 185, 190, 200, 205, 215, 225, 230, 240, 250, 260, 270, 280, 290, 300, 310, 325, 335, 345, 355, 365, 380, 390, 405, 420, 435, 450, 460, 475, 490, 505, 520, 535, 550, 565, 580, 600, 615, 630, 650, 665, 685, 705, 725, 745, 765, 785, 805, 825, 845, 865, 885, 910, 935, 960, 985, 1010, 1035, 1060, 1085, 1110, 1135, 1160, 1190, 1220, 1250, 1280, 1310, 1340, 1370, 1400, 1430, 1460, 1495, 1530, 1565, 1600, 1630, 1665, 1700, 1735, 1770, 1810, 1850, 1890, 1930, 1975, 2015, 2055, 2095, 2135, 2180, 2225, 2270, 2315, 2360, 2405, 2450, 2500, 2545, 2595, 2645, 2695, 2750, 2800, 2855, 2910, 2960, 3015, 3065, 3120, 3175, 3235, 3295, 3355, 3415, 3480, 3540, 3600, 3660, 3720, 3785, 3850, 3920, 3985, 4055, 4125, 4195, 4265, 4335, 4405, 4480, 4555, 4635, 4710, 4790, 4870, 4945, 5025, 5100, 5180, 5260, 5345, 5435, 5525, 5615, 5705, 5790, 5880, 5970, 6060, 6150, 6245, 6345, 6440, 6540, 6640, 6740, 6840, 6940, 7040, 7145, 7255, 7365, 7475, 7585, 7700, 7810, 7920, 8030, 8140, 8255, 8380, 8505, 8630, 8755, 8880, 9005, 9130, 9255, 9380, 9505, 9640, 9775, 9910, 10045, 10185, 10325, 10465, 10605, 10745, 10885, 11035, 11185, 11340, 11490, 11645, 11795, 11945, 12100, 12250, 12405, 12575, 12745, 12915, 13085, 13255, 13425, 13595, 13765, 13935, 14105, 14285, 14470, 14655, 14840, 15025, 15210, 15400, 15590, 15780, 15970, 16170, 16375, 16580, 16785, 16990, 17190, 17395, 17600, 17805, 18010, 18235, 18460, 18685, 18910, 19140, 19365, 19590, 19815, 20040, 20270, 20510, 20755, 21000, 21245, 21490, 21740, 21990, 22240, 22490, 22740, 23005, 23275, 23540, 23810, 24080, 24345, 24615, 24880, 25150, 25420, 25715, 26010, 26305, 26600, 26900, 27195, 27490, 27785, 28080, 28380, 28695, 29010, 29325, 29640, 29960, 30280, 30605, 30925, 31250, 31575, 31920, 32265, 32610, 32955, 33305, 33650, 33995, 34340, 34685, 35035, 35410, 35790, 36165, 36545, 36925, 37300, 37680, 38055, 38435, 38815, 39215, 39620, 40025, 40430, 40835, 41245, 41660, 42070, 42485, 42900, 43335, 43775, 44215, 44655, 45095, 45530, 45970, 46410, 46850, 47290, 47765, 48245, 48720, 49200, 49680, 50155, 50635, 51110, 51590, 52070, 52575, 53085, 53590, 54100, 54610, 55125, 55645, 56165, 56685, 57205, 57755, 58305, 58855, 59405, 59960, 60510, 61060, 61610, 62160, 62715, 63310, 63905, 64500, 65095, 65695, 66290, 66885, 67480, 68075, 68675, 69305, 69940, 70570, 71205, 71840, 72485, 73130, 73775, 74420, 75065, 75745, 76425, 77110, 77790, 78475, 79155, 79835, 80520, 81200, 81885, 82620, 83355, 84095, 84830, 85570, 86305, 87040, 87780, 88515, 89255, 90030, 90810, 91590, 92370, 93150, 93940, 94730, 95525, 96315, 97110, 97945, 98780, 99620, 100455, 101295, 102130, 102965, 103805, 104640, 105480, 106375, 107275, 108175, 109075, 109975, 110870, 111770, 112670, 113570, 114470, 115420, 116370, 117320, 118270, 119220, 120185, 121150, 122115, 123080, 124045, 125060, 126075, 127090, 128105, 129125, 130140, 131155, 132170, 133185, 134205, 135290, 136380, 137470, 138560, 139650, 140735, 141825, 142915, 144005, 145095, 146240, 147385, 148530, 149675, 150825, 151985, 153150, 154315, 155480, 156645, 157870, 159095, 160320, 161545, 162770, 163995, 165220, 166445, 167670, 168895, 170200, 171510, 172815, 174125, 175435, 176740, 178050, 179355, 180665, 181975, 183350, 184725, 186100, 187475, 188855, 190250, 191645, 193040, 194435, 195830, 197290, 198755, 200215, 201680, 203145, 204605, 206070, 207530, 208995, 210460, 212020, 213580, 215140, 216700, 218265, 219825, 221385, 222945, 224505, 226070, 227705, 229340, 230975, 232610, 234250, 235905, 237565, 239220, 240880, 242540, 244280, 246020, 247760, 249500, 251240, 252980, 254720, 256460, 258200, 259940, 261785, 263635, 265480, 267330, 269180, 271025, 272875, 274720, 276570, 278420, 280355, 282290, 284230, 286165, 288105, 290065, 292025, 293990, 295950, 297915, 299965, 302015, 304065, 306115, 308170, 310220, 312270, 314320, 316370, 318425, 320600, 322780, 324955, 327135, 329315, 331490, 333670, 335845, 338025, 340205, 342480, 344755, 347035, 349310, 351590, 353890, 356195, 358500, 360805, 363110, 365515, 367925, 370335, 372745, 375155, 377560, 379970, 382380, 384790, 387200, 389745, 392295, 394845, 397395, 399945, 402490, 405040, 407590, 410140, 412690, 415350, 418015, 420680, 423345, 426010, 428705, 431400, 434095, 436790, 439485, 442295, 445105, 447915, 450725, 453535, 456345, 459155, 461965, 464775, 467585, 470555, 473525, 476495, 479465, 482435, 485405, 488375, 491345, 494315, 497285, 500380, 503475, 506570, 509665, 512765, 515895, 519025, 522155, 525285, 528420, 531685, 534950, 538215, 541480, 544750, 548015, 551280, 554545, 557810, 561080, 564520, 567960, 571405, 574845, 578290, 581730, 585170, 588615, 592055, 595500, 599085, 602675, 606260, 609850, 613440, 617065, 620690, 624315, 627940, 631570, 635340, 639110, 642885, 646655, 650430, 654200, 657970, 661745, 665515, 669290, 673260, 677235, 681210, 685185, 689160, 693130, 697105, 701080, 705055, 709030, 713160, 717295, 721425, 725560, 729695, 733870, 738045, 742220, 746395, 750575, 754920, 759265, 763610, 767955, 772300, 776645, 780990, 785335, 789680, 794025, 798585, 803150, 807715, 812280, 816845, 821405, 825970, 830535, 835100, 839665, 844410, 849160, 853905, 858655, 863405, 868200, 872995, 877790, 882585, 887380, 892355, 897335, 902315, 907295, 912275, 917250, 922230, 927210, 932190, 937170, 942395, 947625, 952855, 958085, 963315, 968540, 973770, 979000, 984230, 989460, 994885, 1000310, 1005740, 1011165, 1016595, 1022070, 1027550, 1033025, 1038505, 1043985, 1049670, 1055360, 1061050, 1066740, 1072430, 1078115, 1083805, 1089495, 1095185, 1100875, 1106835, 1112795, 1118755, 1124715, 1130680, 1136640, 1142600, 1148560, 1154520, 1160485, 1166670, 1172860, 1179045, 1185235, 1191425, 1197670, 1203915, 1210160, 1216405, 1222650, 1229120, 1235590, 1242065, 1248535, 1255010, 1261480, 1267950, 1274425, 1280895, 1287370, 1294145, 1300925, 1307705, 1314485, 1321265, 1328040, 1334820, 1341600, 1348380, 1355160, 1362180, 1369205, 1376230, 1383255, 1390280, 1397365, 1404450, 1411540, 1418625, 1425715, 1433060, 1440405, 1447755, 1455100, 1462450, 1469795, 1477140, 1484490, 1491835, 1499185, 1506860, 1514540, 1522215, 1529895, 1537575, 1545250, 1552930, 1560605, 1568285, 1575965, 1583920, 1591875, 1599835, 1607790, 1615750, 1623770, 1631795, 1639820, 1647845, 1655870, 1664170, 1672475, 1680775, 1689080, 1697385, 1705685, 1713990, 1722290, 1730595, 1738900, 1747575, 1756250, 1764925, 1773600, 1782280, 1790955, 1799630, 1808305, 1816980, 1825660, 1834635, 1843610, 1852585, 1861560, 1870540, 1879590, 1888640, 1897690, 1906740, 1915790, 1925155, 1934520, 1943890, 1953255, 1962625, 1971990, 1981355, 1990725, 2000090, 2009460, 2019225, 2028990, 2038760, 2048525, 2058295, 2068060, 2077825, 2087595, 2097360, 2107130, 2117235, 2127340, 2137445, 2147550, 2157660, 2167845, 2178030, 2188215, 2198400, 2208590, 2219115, 2229640, 2240165, 2250690, 2261215, 2271740, 2282265, 2292790, 2303315, 2313840, 2324815, 2335790, 2346765, 2357740, 2368715, 2379690, 2390665, 2401640, 2412615, 2423590, 2434925, 2446265, 2457600, 2468940, 2480280, 2491700, 2503125, 2514550, 2525975, 2537400, 2549205, 2561010, 2572815, 2584620, 2596430, 2608235, 2620040, 2631845, 2643650, 2655460, 2667745, 2680035, 2692325, 2704615, 2716905, 2729190, 2741480, 2753770, 2766060, 2778350, 2791045, 2803740, 2816440, 2829135, 2841835, 2854625, 2867415, 2880205, 2892995, 2905790, 2918990, 2932190, 2945390, 2958590, 2971790, 2984990, 2998190, 3011390, 3024590, 3037790, 3051525, 3065260, 3079000, 3092735, 3106475, 3120210, 3133945, 3147685, 3161420, 3175160, 3189330, 3203505, 3217675, 3231850, 3246025, 3260300, 3274575, 3288850, 3303125, 3317405, 3332140, 3346875, 3361610, 3376345, 3391080, 3405815, 3420550, 3435285, 3450020, 3464755, 3480060, 3495370, 3510680, 3525990, 3541300, 3556605, 3571915, 3587225, 3602535, 3617845, 3633640, 3649435, 3665235, 3681030, 3696830, 3712735, 3728640, 3744550, 3760455, 3776365, 3792760, 3809155, 3825550, 3841945, 3858340, 3874735, 3891130, 3907525, 3923920, 3940315, 3957350, 3974385, 3991420, 4008455, 4025490, 4042525, 4059560, 4076595, 4093630, 4110665, 4128220, 4145775, 4163330, 4180885, 4198440, 4216110, 4233785, 4251460, 4269135, 4286810, 4305030, 4323250, 4341470, 4359690, 4377910, 4396130, 4414350, 4432570, 4450790, 4469010, 4487905, 4506805, 4525705, 4544605, 4563505, 4582400, 4601300, 4620200, 4639100, 4658000, 4677475, 4696955, 4716435, 4735915, 4755395, 4775000, 4794610, 4814220, 4833830, 4853440, 4873625, 4893815, 4914005, 4934195, 4954385, 4974570, 4994760, 5014950, 5035140, 5055330, 5076270, 5097215, 5118155, 5139100, 5160045, 5180985, 5201930, 5222870, 5243815, 5264760, 5286315, 5307875, 5329435, 5350995, 5372555, 5394250, 5415945, 5437640, 5459335, 5481035, 5503375, 5525715, 5548060, 5570400, 5592745, 5615085, 5637425, 5659770, 5682110, 5704455, 5727600, 5750745, 5773890, 5797035, 5820180, 5843325, 5866470, 5889615, 5912760, 5935905, 5959730, 5983560, 6007390, 6031220, 6055050, 6079025, 6103005, 6126980, 6150960, 6174940, 6199600, 6224260, 6248920, 6273580, 6298245, 6322905, 6347565, 6372225, 6396885, 6421550, 6447095, 6472640, 6498185, 6523730, 6549280, 6574825, 6600370, 6625915, 6651460, 6677010, 6703280, 6729550, 6755825, 6782095, 6808370, 6834800, 6861235, 6887665, 6914100, 6940535, 6967725, 6994915, 7022110, 7049300, 7076495, 7103685, 7130875, 7158070, 7185260, 7212455, 7240585, 7268715, 7296845, 7324975, 7353105, 7381235, 7409365, 7437495, 7465625, 7493755, 7522685, 7551620, 7580550, 7609485, 7638420, 7667520, 7696625, 7725730, 7754835, 7783940, 7813845, 7843750, 7873660, 7903565, 7933475, 7963380, 7993285, 8023195, 8053100, 8083010, 8113950, 8144890, 8175830, 8206770, 8237715, 8268655, 8299595, 8330535, 8361475, 8392420, 8424210, 8456000, 8487790, 8519580, 8551375, 8583350, 8615325, 8647300, 8679275, 8711250, 8744110, 8776975, 8809835, 8842700, 8875565, 8908425, 8941290, 8974150, 9007015, 9039880, 9073835, 9107790, 9141745, 9175700, 9209660, 9243615, 9277570, 9311525, 9345480, 9379440, 9414330, 9449225, 9484115, 9519010, 9553905, 9588995, 9624085, 9659175, 9694265, 9729360, 9765385, 9801410, 9837440, 9873465, 9909495, 9945520, 9981545, 10017575, 10053600, 10089630, 10126855, 10164080, 10201305, 10238530, 10275760, 10312985, 10350210, 10387435, 10424660, 10461890, 10500105, 10538320, 10576535, 10614750, 10652970, 10691395, 10729820, 10768245, 10806670, 10845100, 10884555, 10924015, 10963470, 11002930, 11042390, 11081845, 11121305, 11160760, 11200220, 11239680, 11280405, 11321130, 11361855, 11402580, 11443310, 11484035, 11524760, 11565485, 11606210, 11646940, 11688755, 11730570, 11772385, 11814200, 11856015, 11898055, 11940095, 11982135, 12024175, 12066215, 12109340, 12152470, 12195595, 12238725, 12281855, 12324980, 12368110, 12411235, 12454365, 12497495, 12542005, 12586520, 12631030, 12675545, 12720060, 12764570, 12809085, 12853595, 12898110, 12942625, 12988285, 13033945, 13079605, 13125265, 13170930, 13216830, 13262730, 13308635, 13354535, 13400440, 13447535, 13494635, 13541730, 13588830, 13635930, 13683025, 13730125, 13777220, 13824320, 13871420, 13919980, 13968540, 14017100, 14065660, 14114220, 14162780, 14211340, 14259900, 14308460, 14357020, 14406835, 14456655, 14506470, 14556290, 14606110, 14656180, 14706250, 14756325, 14806395, 14856470, 14907795, 14959125, 15010455, 15061785, 15113115, 15164440, 15215770, 15267100, 15318430, 15369760, 15422685, 15475610, 15528535, 15581460, 15634390, 15687315, 15740240, 15793165, 15846090, 15899020, 15953270, 16007520, 16061770, 16116020, 16170275, 16224795, 16279320, 16333840, 16388365, 16442890, 16498790, 16554690, 16610590, 16666490, 16722390, 16778290, 16834190, 16890090, 16945990, 17001890, 17059465, 17117045, 17174625, 17232205, 17289785, 17347360, 17404940, 17462520, 17520100, 17577680, 17636705, 17695730, 17754760, 17813785, 17872815, 17932130, 17991450, 18050765, 18110085, 18169405, 18230170, 18290935, 18351705, 18412470, 18473240, 18534005, 18594770, 18655540, 18716305, 18777075, 18839665, 18902260, 18964855, 19027450, 19090045, 19152635, 19215230, 19277825, 19340420, 19403015, 19467130, 19531245, 19595360, 19659475, 19723595, 19788015, 19852435, 19916860, 19981280, 20045705, 20111705, 20177710, 20243715, 20309720, 20375725, 20441725, 20507730, 20573735, 20639740, 20705745, 20773675, 20841605, 20909535, 20977465, 21045395, 21113325, 21181255, 21249185, 21317115, 21385045, 21454630, 21524220, 21593810, 21663400, 21732990, 21802905, 21872820, 21942735, 22012650, 22082570, 22154145, 22225720, 22297295, 22368870, 22440450, 22512025, 22583600, 22655175, 22726750, 22798330, 22871990, 22945655, 23019315, 23092980, 23166645, 23240305, 23313970, 23387630, 23461295, 23534960, 23610365, 23685770, 23761175, 23836580, 23911990, 23987745, 24063500, 24139255, 24215010, 24290765, 24368325, 24445890, 24523455, 24601020, 24678585, 24756145, 24833710, 24911275, 24988840, 25066405, 25146160, 25225915, 25305670, 25385425, 25465185, 25544940, 25624695, 25704450, 25784205, 25863965, 25945615, 26027265, 26108920, 26190570, 26272225, 26354240, 26436260, 26518275, 26600295, 26682315, 26766225, 26850140, 26934055, 27017970, 27101885, 27185795, 27269710, 27353625, 27437540, 27521455, 27607745, 27694035, 27780325, 27866615, 27952910, 28039200, 28125490, 28211780, 28298070, 28384365, 28472640, 28560920, 28649195, 28737475, 28825755, 28914420, 29003090, 29091760, 29180430, 29269100, 29359830, 29450560, 29541290, 29632020, 29722755, 29813485, 29904215, 29994945, 30085675, 30176410, 30269630, 30362850, 30456075, 30549295, 30642520, 30735740, 30828960, 30922185, 31015405, 31108630, 31204005, 31299385, 31394765, 31490145, 31585525, 31681315, 31777110, 31872905, 31968700, 32064495, 32162445, 32260395, 32358345, 32456295, 32554250, 32652200, 32750150, 32848100, 32946050, 33044005, 33144650, 33245295, 33345940, 33446585, 33547235, 33647880, 33748525, 33849170, 33949815, 34050465, 34153370, 34256275, 34359180, 34462085, 34564995, 34668335, 34771675, 34875015, 34978355, 35081700, 35187380, 35293060, 35398745, 35504425, 35610110, 35715790, 35821470, 35927155, 36032835, 36138520, 36247025, 36355530, 36464035, 36572540, 36681050, 36789555, 36898060, 37006565, 37115070, 37223580, 37334535, 37445490, 37556445, 37667400, 37778355, 37889770, 38001185, 38112605, 38224020, 38335440, 38449305, 38563170, 38677035, 38790900, 38904770, 39018635, 39132500, 39246365, 39360230, 39474100, 39591010, 39707920, 39824830, 39941740, 40058650, 40175560, 40292470, 40409380, 40526290, 40643200, 40762665, 40882135, 41001605, 41121075, 41240545, 41360500, 41480460, 41600420, 41720380, 41840340, 41962950, 42085560, 42208175, 42330785, 42453400, 42576010, 42698620, 42821235, 42943845, 43066460, 43192255, 43318055, 43443855, 43569655, 43695455, 43821250, 43947050, 44072850, 44198650, 44324450, 44453015, 44581580, 44710150, 44838715, 44967285, 45096365, 45225445, 45354525, 45483605, 45612685, 45744530, 45876375, 46008225, 46140070, 46271920, 46403765, 46535610, 46667460, 46799305, 46931155, 47066435, 47201720, 47337005, 47472290, 47607575, 47742855, 47878140, 48013425, 48148710, 48283995, 48422170, 48560345, 48698520, 48836695, 48974875, 49113595, 49252315, 49391035, 49529755, 49668475, 49810185, 49951895, 50093610, 50235320, 50377035, 50518745, 50660455, 50802170, 50943880, 51085595, 51230890, 51376190, 51521485, 51666785, 51812085, 51957380, 52102680, 52247975, 52393275, 52538575, 52686995, 52835415, 52983835, 53132255, 53280680, 53429675, 53578670, 53727670, 53876665, 54025665, 54177780, 54329900, 54482020, 54634140, 54786260, 54938375, 55090495, 55242615, 55394735, 55546855, 55702830, 55858805, 56014785, 56170760, 56326740, 56482715, 56638690, 56794670, 56950645, 57106625, 57265855, 57425085, 57584320, 57743550, 57902785, 58062620, 58222455, 58382290, 58542125, 58701960, 58865160, 59028365, 59191570, 59354775, 59517980, 59681180, 59844385, 60007590, 60170795, 60334000, 60501235, 60668470, 60835705, 61002940, 61170180, 61337415, 61504650, 61671885, 61839120, 62006360, 62177100, 62347845, 62518590, 62689335, 62860080, 63031460, 63202840, 63374225, 63545605, 63716990, 63891880, 64066770, 64241660, 64416550, 64591440, 64766330, 64941220, 65116110, 65291000, 65465890, 65645100, 65824315, 66003530, 66182745, 66361960, 66541170, 66720385, 66899600, 67078815, 67258030, 67440900, 67623775, 67806645, 67989520, 68172395, 68355940, 68539485, 68723030, 68906575, 69090125, 69277450, 69464775, 69652100, 69839425, 70026755, 70214080, 70401405, 70588730, 70776055, 70963385, 71155220, 71347055, 71538890, 71730725, 71922565, 72114400, 72306235, 72498070, 72689905, 72881745, 73077515, 73273285, 73469055, 73664825, 73860600, 74057070, 74253545, 74450020, 74646495, 74842970, 75043375, 75243785, 75444195, 75644605, 75845015, 76045420, 76245830, 76446240, 76646650, 76847060, 77052305, 77257555, 77462800, 77668050, 77873300, 78078545, 78283795, 78489040, 78694290, 78899540, 79108880, 79318225, 79527570, 79736915, 79946260, 80156345, 80366430, 80576520, 80786605, 80996695, 81211010, 81425330, 81639650, 81853970, 82068290, 82282605, 82496925, 82711245, 82925565, 83139885, 83359240, 83578595, 83797955, 84017310, 84236670, 84456025, 84675380, 84894740, 85114095, 85333455, 85557210, 85780965, 86004725, 86228480, 86452240, 86676780, 86901320, 87125860, 87350400, 87574940, 87803880, 88032820, 88261760, 88490700, 88719640, 88948580, 89177520, 89406460, 89635400, 89864340, 90098675, 90333010, 90567345, 90801680, 91036015, 91270350, 91504685, 91739020, 91973355, 92207690, 92446600, 92685515, 92924430, 93163345, 93402260, 93641990, 93881720, 94121450, 94361180, 94600915, 94845370, 95089825, 95334280, 95578735, 95823190, 96067645, 96312100, 96556555, 96801010, 97045465, 97295535, 97545610, 97795685, 98045760, 98295835, 98545905, 98795980, 99046055, 99296130, 99546205, 99801190, 100056175, 100311160, 100566145, 100821135, 101076980, 101332825, 101588675, 101844520, 102100370, 102361125, 102621885, 102882640, 103143400, 103404160, 103664915, 103925675, 104186430, 104447190, 104707950, 104974705, 105241465, 105508220, 105774980, 106041740, 106308495, 106575255, 106842010, 107108770, 107375530, 107647390, 107919250, 108191110, 108462970, 108734835, 109007600, 109280370, 109553135, 109825905, 110098675, 110376705, 110654740, 110932770, 111210805, 111488840, 111766870, 112044905, 112322935, 112600970, 112879005, 113163280, 113447560, 113731840, 114016120, 114300400, 114584675, 114868955, 115153235, 115437515, 115721795, 116011535, 116301280, 116591025, 116880770, 117170515, 117461200, 117751885, 118042575, 118333260, 118623950, 118920100, 119216250, 119512405, 119808555, 120104710, 120400860, 120697010, 120993165, 121289315, 121585470, 121888290, 122191115, 122493940, 122796765, 123099590, 123402410, 123705235, 124008060, 124310885, 124613710, 124922210, 125230710, 125539215, 125847715, 126156220, 126465715, 126775210, 127084705, 127394200, 127703695, 128019040, 128334385, 128649735, 128965080, 129280430, 129595775, 129911120, 130226470, 130541815, 130857165, 131179435, 131501705, 131823975, 132146245, 132468520, 132790790, 133113060, 133435330, 133757600, 134079875, 134408220, 134736565, 135064910, 135393255, 135721600, 136050985, 136380375, 136709765, 137039155, 137368545, 137704005, 138039465, 138374930, 138710390, 139045855, 139381315, 139716775, 140052240, 140387700, 140723165, 141066010, 141408860, 141751705, 142094555, 142437405, 142780250, 143123100, 143465945, 143808795, 144151645, 144500790, 144849940, 145199085, 145548235, 145897385, 146247615, 146597850, 146948085, 147298320, 147648555, 148005280, 148362005, 148718735, 149075460, 149432190, 149788915, 150145640, 150502370, 150859095, 151215825, 151580225, 151944630, 152309035, 152673440, 153037845, 153402245, 153766650, 154131055, 154495460, 154859865, 155230995, 155602130, 155973265, 156344400, 156715535, 157087810, 157460085, 157832360, 158204635, 158576910, 158955915, 159334920, 159713925, 160092930, 160471935, 160850940, 161229945, 161608950, 161987955, 162366960, 162754130, 163141305, 163528475, 163915650, 164302825, 164689995, 165077170, 165464340, 165851515, 166238690, 166632840, 167026995, 167421150, 167815305, 168209460, 168604810, 169000165, 169395515, 169790870, 170186225, 170588760, 170991300, 171393840, 171796380, 172198920, 172601455, 173003995, 173406535, 173809075, 174211615, 174622630, 175033645, 175444660, 175855675, 176266690, 176677705, 177088720, 177499735, 177910750, 178321765, 178740225, 179158690, 179577150, 179995615, 180414080, 180833785, 181253495, 181673200, 182092910, 182512620, 182939775, 183366930, 183794085, 184221240, 184648395, 185075550, 185502705, 185929860, 186357015, 186784170, 187220345, 187656520, 188092700, 188528875, 188965055, 189401230, 189837405, 190273585, 190709760, 191145940, 191589830, 192033720, 192477615, 192921505, 193365400, 193810600, 194255800, 194701000, 195146200, 195591400, 196044540, 196497685, 196950825, 197403970, 197857115, 198310255, 198763400, 199216540, 199669685, 200122830, 200585320, 201047810, 201510305, 201972795, 202435290, 202897780, 203360270, 203822765, 204285255, 204747750, 205218460, 205689170, 206159885, 206630595, 207101310, 207573390, 208045470, 208517555, 208989635, 209461720, 209942020, 210422320, 210902625, 211382925, 211863230, 212343530, 212823830, 213304135, 213784435, 214264740, 214754980, 215245220, 215735460, 216225700, 216715940, 217206180, 217696420, 218186660, 218676900, 219167140, 219665895, 220164650, 220663405, 221162160, 221660915, 222161090, 222661265, 223161445, 223661620, 224161800, 224670730, 225179665, 225688600, 226197535, 226706470, 227215400, 227724335, 228233270, 228742205, 229251140, 229770375, 230289610, 230808845, 231328080, 231847320, 232366555, 232885790, 233405025, 233924260, 234443500, 234971800, 235500100, 236028400, 236556700, 237085000, 237614790, 238144580, 238674370, 239204160, 239733950, 240272800, 240811655, 241350510, 241889365, 242428220, 242967070, 243505925, 244044780, 244583635, 245122490, 245672265, 246222045, 246771820, 247321600, 247871380, 248421155, 248970935, 249520710, 250070490, 250620270, 251179420, 251738575, 252297730, 252856885, 253416040, 253976755, 254537470, 255098185, 255658900, 256219620, 256789980, 257360340, 257930700, 258501060, 259071420, 259641780, 260212140, 260782500, 261352860, 261923220, 262504895, 263086575, 263668255, 264249935, 264831615, 265413290, 265994970, 266576650, 267158330, 267740010, 268331655, 268923305, 269514950, 270106600, 270698250, 271291515, 271884780, 272478045, 273071310, 273664580, 274267815, 274871050, 275474285, 276077520, 276680755, 277283990, 277887225, 278490460, 279093695, 279696930, 280312170, 280927415, 281542660, 282157905, 282773150, 283388390, 284003635, 284618880, 285234125, 285849370, 286474925, 287100480, 287726040, 288351595, 288977155, 289604405, 290231655, 290858910, 291486160, 292113415, 292751260, 293389110, 294026960, 294664810, 295302660, 295940505, 296578355, 297216205, 297854055, 298491905, 299142165, 299792430, 300442695, 301092960, 301743225, 302393485, 303043750, 303694015, 304344280, 304994545, 305655760, 306316980, 306978195, 307639415, 308300635, 308963620, 309626610, 310289600, 310952590, 311615580, 312289520, 312963465, 313637410, 314311355, 314985300, 315659240, 316333185, 317007130, 317681075, 318355020, 319042115, 319729215, 320416315, 321103415, 321790515, 322477610, 323164710, 323851810, 324538910, 325226010, 325924425, 326622845, 327321260, 328019680, 328718100, 329418355, 330118610, 330818865, 331519120, 332219375, 332931260, 333643145, 334355030, 335066915, 335778805, 336490690, 337202575, 337914460, 338626345, 339338235, 340063735, 340789235, 341514740, 342240240, 342965745, 343691245, 344416745, 345142250, 345867750, 346593255, 347330765, 348068275, 348805785, 349543295, 350280810, 351020240, 351759670, 352499100, 353238530, 353977965, 354729405, 355480845, 356232285, 356983725, 357735165, 358486605, 359238045, 359989485, 360740925, 361492365, 362258200, 363024040, 363789875, 364555715, 365321555, 366087390, 366853230, 367619065, 368384905, 369150745, 369928990, 370707235, 371485480, 372263725, 373041975, 373822225, 374602475, 375382730, 376162980, 376943235, 377736225, 378529215, 379322205, 380115195, 380908190, 381701180, 382494170, 383287160, 384080150, 384873145, 385681020, 386488895, 387296770, 388104645, 388912520, 389720395, 390528270, 391336145, 392144020, 392951895, 393772920, 394593950, 395414975, 396236005, 397057035, 397880135, 398703240, 399526345, 400349450, 401172555, 402008810, 402845065, 403681325, 404517580, 405353840, 406190095, 407026350, 407862610, 408698865, 409535125, 410387125, 411239125, 412091125, 412943125, 413795130, 414647130, 415499130, 416351130, 417203130, 418055135, 418920710, 419786285, 420651860, 421517435, 422383015, 423250760, 424118505, 424986250, 425853995, 426721740, 427603420, 428485105, 429366790, 430248475, 431130160, 432011840, 432893525, 433775210, 434656895, 435538580, 436436520, 437334460, 438232400, 439130340, 440028285, 440926225, 441824165, 442722105, 443620045, 444517990, 445430305, 446342620, 447254940, 448167255, 449079575, 449994150, 450908730, 451823310, 452737890, 453652470, 454581425, 455510380, 456439335, 457368290, 458297245, 459226200, 460155155, 461084110, 462013065, 462942020, 463888155, 464834290, 465780425, 466726560, 467672695, 468618830, 469564965, 470511100, 471457235, 472403370, 473364340, 474325310, 475286285, 476247255, 477208230, 478171540, 479134855, 480098170, 481061485, 482024800, 483003335, 483981870, 484960405, 485938940, 486917475, 487896010, 488874545, 489853080, 490831615, 491810150, 492806425, 493802700, 494798980, 495795255, 496791535, 497787810, 498784085, 499780365, 500776640, 501772920, 502784895, 503796870, 504808845, 505820820, 506832800, 507847215, 508861635, 509876050, 510890470, 511904890, 512935005, 513965120, 514995240, 516025355, 517055475, 518085590, 519115705, 520145825, 521175940, 522206060, 523254890, 524303720, 525352550, 526401380, 527450215, 528499045, 529547875, 530596705, 531645535, 532694370, 533759385, 534824400, 535889420, 536954435, 538019455, 539087015, 540154580, 541222145, 542289710, 543357275, 544441445, 545525615, 546609785, 547693955, 548778125, 549862295, 550946465, 552030635, 553114805, 554198975, 555302465, 556405955, 557509445, 558612935, 559716430, 560819920, 561923410, 563026900, 564130390, 565233885, 566354485, 567475085, 568595685, 569716285, 570836890, 571960120, 573083355, 574206585, 575329820, 576453055, 577593395, 578733735, 579874080, 581014420, 582154765, 583295105, 584435445, 585575790, 586716130, 587856475, 589017200, 590177930, 591338655, 592499385, 593660115, 594820840, 595981570, 597142295, 598303025, 599463755, 600642125, 601820495, 602998865, 604177235, 605355605, 606536715, 607717830, 608898945, 610080060, 611261175, 612460370, 613659565, 614858765, 616057960, 617257160, 618456355, 619655550, 620854750, 622053945, 623253145, 624473350, 625693555, 626913760, 628133965, 629354175, 630574380, 631794585, 633014790, 634234995, 635455205, 636694045, 637932885, 639171725, 640410565, 641649405, 642891100, 644132795, 645374490, 646616185, 647857885, 649118210, 650378540, 651638870, 652899200, 654159530, 655419855, 656680185, 657940515, 659200845, 660461175, 661743645, 663026120, 664308590, 665591065, 666873540, 668156010, 669438485, 670720955, 672003430, 673285905, 674587570, 675889235, 677190900, 678492565, 679794235, 681098850, 682403470, 683708085, 685012705, 686317325, 687641615, 688965910, 690290205, 691614500, 692938795, 694263085, 695587380, 696911675, 698235970, 699560265, 700907400, 702254540, 703601675, 704948815, 706295955, 707643090, 708990230, 710337365, 711684505, 713031645, 714399035, 715766430, 717133825, 718501220, 719868615, 721239080, 722609545, 723980010, 725350475, 726720945, 728111665, 729502385, 730893110, 732283830, 733674555, 735065275, 736455995, 737846720, 739237440, 740628165, 742042925, 743457685, 744872445, 746287205, 747701970, 749116730, 750531490, 751946250, 753361010, 754775775, 756211400, 757647025, 759082650, 760518275, 761953900, 763392720, 764831545, 766270365, 767709190, 769148015, 770608210, 772068405, 773528600, 774988795, 776448990, 777909185, 779369380, 780829575, 782289770, 783749965, 785234930, 786719900, 788204870, 789689840, 791174810, 792659775, 794144745, 795629715, 797114685, 798599655, 800106625, 801613595, 803120565, 804627535, 806134510, 807644780, 809155050, 810665320, 812175590, 813685865, 815218135, 816750405, 818282680, 819814950, 821347225, 822879495, 824411765, 825944040, 827476310, 829008585, 830566930, 832125280, 833683630, 835241980, 836800330, 838358675, 839917025, 841475375, 843033725, 844592075, 846173065, 847754060, 849335050, 850916045, 852497040, 854081465, 855665890, 857250320, 858834745, 860419175, 862026795, 863634420, 865242045, 866849670, 868457295, 870064915, 871672540, 873280165, 874887790, 876495415, 878129885, 879764355, 881398830, 883033300, 884667775, 886302245, 887936715, 889571190, 891205660, 892840135, 894498465, 896156795, 897815125, 899473455, 901131790, 902793690, 904455590, 906117490, 907779390, 909441290, 911127045, 912812805, 914498560, 916184320, 917870080, 919555835, 921241595, 922927350, 924613110, 926298870, 928012865, 929726860, 931440860, 933154855, 934868855, 936582850, 938296845, 940010845, 941724840, 943438840, 945177390, 946915940, 948654490, 950393040, 952131595, 953873825, 955616060, 957358295, 959100530, 960842765, 962610135, 964377505, 966144875, 967912245, 969679615, 971446985, 973214355, 974981725, 976749095, 978516465, 980312910, 982109360, 983905810, 985702260, 987498710, 989295155, 991091605, 992888055, 994684505, 996480955, 998303255];
		return $stats[$stat];
	}
	public static function getWcRequiredExp($lvl){
		return $lvl * 50;
	}
	public static function getMirror($mirrlvl) {
		// By Greg - but got the idea from the old game
		if($mirrlvl == 0)
			return 0;
		$base = '0000000000000000000000000000000'; // Basic mirror data
		$text = '';
		for($i = 0; $i < $mirrlvl; $i++) {
			$text .= '1';
		}
		$mirror = $text . substr($base, strlen($text));
		$mirror = bindec($mirror);
		return $mirror;
	}
	public static function getWheelData($id) {
		// By Greg
		global $db;
		$qry = $db->prepare("SELECT wheelcounts, newwheel FROM players WHERE ID = '$id'");
		$qry->execute();
		$wod = $qry->fetch(PDO::FETCH_ASSOC);
		$newe = $wod['newwheel'];
		$whc = $wod['wheelcounts'];
		if($newe <= $GLOBALS["CURRTIME"] && $whc != '0') {
			$whc = 0;
			$newe = 0;
			$db->exec("UPDATE players SET wheelcounts = '0', newwheel = '$newe' WHERE ID = '$id'");
		}
		return array($whc, $newe);
	}
		public function newQuestItem($in, $lastSpec, $genItem = true) {
			// $slot = 1-3
			$slot = $in + 1000; // Item slot

			// ★ LEGENDARY QUEST (Faz 9 · M1b): bu yuva legendary görev mi?
			//   getLegendaryQuestSlot() 0 tabanlı döner, $in 1 tabanlı → +1.
			//   Legendary görev HER ZAMAN eşya üretir (yoksa "legendary görev ama ödül yok" olurdu).
			$legSlot = $this->getLegendaryQuestSlot();
			$isLegendaryQuest = ($legSlot >= 0 && (int) $in === $legSlot + 1);
			if ($isLegendaryQuest) $genItem = true;

			// Initialize special slot (lucky slot) for keys if not set
			if ($this->specialQuestSlot == 0) {
				$this->specialQuestSlot = rand(1, 3);
			}

			// Only allow special rewards (dungeon keys, mirrors, etc.) in the designated lucky slot
			$isLuckySlot = ($in == $this->specialQuestSlot);

			// Wheel v2 unlock key (type 19 / item_id 1):
			// Ensure it can reliably appear once when eligible, independent from dungeon key priority.
			if ($isLuckySlot && (int)$this->data['lvl'] >= 95 && (int)$this->data['wheel'] === 0 && !$this->wheelInInv()) {
				$newItemWheel = [
					"type" => 19,
					"item_id" => 1,
					"dmg_min" => 0, "dmg_max" => 0, "a1" => 0, "a2" => 0, "a3" => 0, "a4" => 0, "a5" => 0, "a6" => 0,
					"value_silver" => 0, "value_mush" => 0,
					"slot" => $slot
				];
				$this->questItems[$in - 1] = $newItemWheel;
				$GLOBALS['db']->exec("INSERT INTO items(owner, slot, type, item_id, dmg_min, dmg_max, a1, a2, a3, a4, a5, a6, value_silver, value_mush) 
					VALUES(".$this->data['ID'].", $newItemWheel[slot], $newItemWheel[type], $newItemWheel[item_id], $newItemWheel[dmg_min], $newItemWheel[dmg_max], 
						$newItemWheel[a1], $newItemWheel[a2], $newItemWheel[a3], $newItemWheel[a4], $newItemWheel[a5], $newItemWheel[a6], $newItemWheel[value_silver], $newItemWheel[value_mush])");
				return;
			}

			// ---------------------------------------------------------
			// PRIORITY: Dungeon Keys (User Request: 100% Chance if set)
			// ---------------------------------------------------------
		if ($isLuckySlot && $this->data['lvl'] >= 20) {
			// Chance einen Key zu finden
			$chance = isset($GLOBALS['keychance']) ? (int)$GLOBALS['keychance'] : 50;
			
			if (rand(1, 100) <= $chance) {
				// Dungeon Daten laden
				$lightDungeons = [];
				if (!empty($this->data['lightdungeons']) && is_string($this->data['lightdungeons'])) {
					$decoded = json_decode($this->data['lightdungeons'], true);
					if (is_array($decoded)) $lightDungeons = $decoded;
				}
				if (empty($lightDungeons)) $lightDungeons = array_fill(0, 30, -1); // 0-Indiziert

				// Prüfe Bedingungen
				$allDungeons1to9Complete = true;
				for ($d = 1; $d <= 9; $d++) {
					if (!isset($lightDungeons[$d]) || $lightDungeons[$d] < 10) {
						$allDungeons1to9Complete = false;
						break;
					}
				}
				// Quest keys only (mine-only dungeons are intentionally excluded here).
				// Rules follow your dungeon matrix.
				$questKeyRules = [
					2  => ['key' => 2,  'min_level' => 20],
					3  => ['key' => 3,  'min_level' => 30],
					4  => ['key' => 4,  'min_level' => 40],
					5  => ['key' => 5,  'min_level' => 50],
					6  => ['key' => 6,  'min_level' => 70],
					7  => ['key' => 7,  'min_level' => 80],
					8  => ['key' => 8,  'min_level' => 95],
					9  => ['key' => 9,  'min_level' => 110],
					10 => ['key' => 10, 'all_1_to_9_complete' => true],
					11 => ['key' => 14, 'requires_dungeon_complete' => 10],
					12 => ['key' => 12, 'requires_dungeon_complete' => 11],
					15 => ['key' => 13, 'requires_dungeon_complete' => 12],
					17 => ['key' => 16, 'min_level' => 200],
					19 => ['key' => 11, 'requires_dungeon_complete' => 11],
					22 => ['key' => 29, 'requires_dungeon_complete' => 18],
					23 => ['key' => 43, 'requires_dungeon_complete' => 17],
					25 => ['key' => 44, 'requires_dungeon_complete' => 18],
					26 => ['key' => 45, 'requires_dungeon_complete' => 15]
				];

				$unlockableKeyIDs = [];

				foreach ($questKeyRules as $dungeonID => $rule) {
					// Wenn Dungeon noch verschlossen (-1)
					if (isset($lightDungeons[$dungeonID]) && (int)$lightDungeons[$dungeonID] == -1) {
						$canUnlock = true;
						if (isset($rule['min_level']) && (int)$this->data['lvl'] < (int)$rule['min_level']) {
							$canUnlock = false;
						}
						if ($canUnlock && !empty($rule['all_1_to_9_complete'])) {
							$canUnlock = $allDungeons1to9Complete;
						}
						if ($canUnlock && isset($rule['requires_dungeon_complete'])) {
							$reqDung = (int)$rule['requires_dungeon_complete'];
							$canUnlock = isset($lightDungeons[$reqDung]) && (int)$lightDungeons[$reqDung] >= 10;
						}

						if ($canUnlock) {
							$unlockableKeyIDs[] = (int)$rule['key'];
						}
					}
				}

				if (!empty($unlockableKeyIDs)) {
					// Key auswählen
					$chosenKeyID = $unlockableKeyIDs[array_rand($unlockableKeyIDs)];
					
					// Item erstellen
					$newItemKey = [
						"type" => 11,
						"item_id" => $chosenKeyID,
						"dmg_min" => 0, "dmg_max" => 0, "a1" => 0, "a2" => 0, "a3" => 0, "a4" => 0, "a5" => 0, "a6" => 0,
						"value_silver" => 2500, "value_mush" => 0,
						"slot" => $slot
					];

					$this->questItems[$in - 1] = $newItemKey;
					
					// DB Insert
					$GLOBALS['db']->exec("INSERT INTO items(owner, slot, type, item_id, dmg_min, dmg_max, a1, a2, a3, a4, a5, a6, value_silver, value_mush) 
						VALUES(".$this->data['ID'].", $newItemKey[slot], $newItemKey[type], $newItemKey[item_id], $newItemKey[dmg_min], $newItemKey[dmg_max], 
							$newItemKey[a1], $newItemKey[a2], $newItemKey[a3], $newItemKey[a4], $newItemKey[a5], $newItemKey[a6], $newItemKey[value_silver], $newItemKey[value_mush])");
					
					return; // WICHTIG: Hier abbrechen, da Key gefunden!
				}
			}
		}

		// Luckycoin (12/22) for adventure quests.
		// Shows as quest reward and is consumed automatically on finish (+1 luckycoin).
		if ($isLuckySlot && rand(1, 100) <= 20) {
			$luckycoinRewardAmount = rand(1, 10);
			$newItemLuckycoin = [
				"type" => 12,
				"item_id" => 22,
				"dmg_min" => 0, "dmg_max" => 0, "a1" => 0, "a2" => 0, "a3" => 0, "a4" => $luckycoinRewardAmount, "a5" => 0, "a6" => 0,
				"value_silver" => 0, "value_mush" => 0,
				"slot" => $slot
			];
			$this->questItems[$in - 1] = $newItemLuckycoin;
			$GLOBALS['db']->exec("INSERT INTO items(owner, slot, type, item_id, dmg_min, dmg_max, a1, a2, a3, a4, a5, a6, value_silver, value_mush) 
				VALUES(".$this->data['ID'].", $newItemLuckycoin[slot], $newItemLuckycoin[type], $newItemLuckycoin[item_id], $newItemLuckycoin[dmg_min], $newItemLuckycoin[dmg_max], 
					$newItemLuckycoin[a1], $newItemLuckycoin[a2], $newItemLuckycoin[a3], $newItemLuckycoin[a4], $newItemLuckycoin[a5], $newItemLuckycoin[a6], $newItemLuckycoin[value_silver], $newItemLuckycoin[value_mush])");
			return;
		}

		$isSpec = $isLuckySlot && (rand(1, 4) == 1); // Special? 25% Chance (Nur im Glücks-Slot)
		if($lastSpec) {
			$isSpec = false; // Last reward was special
		}
		if($isSpec) {
			// Special items
			// Example item
			$newItem = [
			"type" => 0,
			"item_id" => 0,
			"dmg_min" => 0,
			"dmg_max" => 0,
			"a1" => 0,
			"a2" => 0,
			"a3" => 0,
			"a4" => 0,
			"a5" => 0,
			"a6" => 0,
			"value_silver" => 2500,
			"value_mush" => 0];
			$specType = rand(1, 3); // Mirror, pet, key
			switch($specType) { // Switch: Special type
				case 1 :
					// Magic mirror
					$nextMirrorShard = self::getNextMirrorShardItemId(
						(int)($this->data['mirror'] ?? 0),
						(int)($this->data['unlockmirror'] ?? 0)
					);
					if($nextMirrorShard === null || $this->mirrorInInv() || $this->data['lvl'] < 50) {
						$newItem = $this->genQuestItem($isLegendaryQuest);
					} else {
						$newItem['type'] = 11;
						$newItem['item_id'] = $nextMirrorShard;
					}
				break;
				case 2 :
					// Pet item
					if($this->data['lvl'] < 75 || $this->data['petnest'] == 1) {
						$newItem = $this->genQuestItem($isLegendaryQuest);
						break;
					}
					$newItem['type'] = 16;
					# Pet nest
					if(empty($this->data['pets'])) {
						$newItem['item_id'] = 22;
						break;
					}
					$r = rand(1, 2); // 1 = Egg, 2 = Fruit
					switch ($r) {
						case 1:
							$eggType = 1; # Common
							if (rand(1, 100) <= 10) $eggType = 2; # Rare
							if (rand(1, 100) <= 5) $eggType = 3; # Gold
							// ★ BUG: burası `$petDung` (tek harf eksik) yazılmıştı, aşağıdaki kontrol
							//   `$petsDung` okuyor → değişken hiç tanımlanmıyordu. PHP 8'de
							//   `null[$i] < $slotPet` → 0 < slot → HER ZAMAN true → `break` anında
							//   tetikleniyor ⇒ 3'ten büyük yuvalardaki yumurtalar HİÇ verilmiyordu.
							//   3160/3174 ve 3186/3196'daki aynı desen zaten `$petsDung` kullanıyor.
							// ★ D-39'un DEVAMI: bu blokta iki değişken daha bozuktu.
							//   `$petData` tanımlanıp aşağıda `$pets` okunuyordu (yanlış isim), ve
							//   `$petsUnlock` HİÇ tanımlanmamıştı → `null[$i] > 0` her seferinde
							//   false, yani "zaten açılmış" kontrolü çalışmıyordu.
							//   Doğru üçlü satır 3164-3166'da zaten var, birebir o kullanıldı.
							$pets = explode('/', $this->data['pets']);
							$petsDung = explode('/', $this->data['petsDung']);
							$petsUnlock = json_decode($this->data['petsunlock'], true);
							if (!is_array($petsUnlock)) $petsUnlock = [];
							switch ($eggType) {
								case 1: list ($from, $to) = [1, 14]; break;
								case 2: list ($from, $to) = [15, 18]; break;
								case 3: list ($from, $to) = [19, 20]; break;
							}
							$availableEggs = [];
							for ($env = 1; $env <= 5; $env++) {
								for ($slotPet = $from; $slotPet <= $to; $slotPet++) {
									$base = (($env - 1) * 20) + $slotPet;
									if ($petsUnlock[$base - 1] > 0) continue; # Already in unlockfeature
									if ($pets[$base - 1] > 0) continue; # Already unlocked pet
									if (($slotPet > 3) && ($petsDung[$env - 1] < $slotPet)) break; # No unlocked slot yet
									$itemId = $env;
									if ($eggType == 2) $itemId += 10;
									if ($eggType == 3) $itemId = 21;
									$availableEggs[] = $itemId;
								}
							}
							if (count($availableEggs) > 0) {
								$selectEggKey = array_rand($availableEggs);
								$newItem['item_id'] = $availableEggs[$selectEggKey];
								break;
							} else {
								$newItem = $this->genQuestItem($isLegendaryQuest);
								break;
							}
						break;
						case 2:
							$newItem['item_id'] = 30 + rand(1, 5);
						break;
					}
					if ($newItem['item_id'] == 0) {
						$newItem = $this->genQuestItem($isLegendaryQuest);
						break;
					}
				break;
					case 3 :
						// Dungeon keys, WC key, Wheel v2 item
						
						// WC Key
						if($this->data["lvl"] >= 100 && $this->data["wcaura"] < 1) {
							if($this->WCKeyInInv()) {
								$newItem = $this->genQuestItem($isLegendaryQuest);
								break;
							}	
							$newItem["type"] = 11;
							$newItem["item_id"] = 20;
							break;
						}

						// Wheel v2 key from adventures (type 19 / item_id 1)
						if($this->data["lvl"] >= 95 && (int)$this->data["wheel"] === 0 && $this->data["pets"] != null) {
							$uw = new Underworld($this->data["ID"]);
							if(!$uw->haveIt || $this->wheelInInv()) {
								$newItem = $this->genQuestItem($isLegendaryQuest);
								break;
							}	
							$newItem["type"] = 19;
							$newItem["item_id"] = 1;
							break;
						}
						
						// Fallback: Normales Item
						if ($genItem) {
							$newItem = $this->genQuestItem($isLegendaryQuest);
						} else {
						// Kein Item generieren
						return;
					}
				break;
			}
		}else{
			if ($genItem) {
				$newItem = $this->genQuestItem($isLegendaryQuest);
			} else {
				return;
			}
		}
		if ($newItem['item_id'] != 0) {
		$this->questItems[$in - 1] = $newItem;
		$newItem['slot'] = $slot;
		$GLOBALS['db']->exec("INSERT INTO items(owner, slot, type, item_id, dmg_min, dmg_max, a1, a2, a3, a4, a5, a6, value_silver, value_mush) 
			VALUES(".$this->data['ID'].", $newItem[slot], $newItem[type], $newItem[item_id], $newItem[dmg_min], $newItem[dmg_max], 
				$newItem[a1], $newItem[a2], $newItem[a3], $newItem[a4], $newItem[a5], $newItem[a6], $newItem[value_silver], $newItem[value_mush])");
		}
		// Nothing to return
	}
	/**
	 * ★ LEGENDARY QUEST — hangi görev yuvası "legendary" (Faz 9 · M1b).
	 *
	 * TEK KAYNAK: hem görsel işaret (getPlayerSave) hem ödül üretimi (newQuestItem)
	 * bu metodu çağırır. İkisi ayrı hesaplanırsa "legendary görünen ama normal ödül
	 * veren" görev çıkar (D-15 dersi: aynı değeri iki yerde hesaplama).
	 *
	 * ⚠️ DETERMİNİSTİK olmak ZORUNDA: getPlayerSave HER poll'da çalışıyor; rand()
	 *    kullanılsaydı görev her saniye görünüm değiştirirdi.
	 *
	 * @return int 0..2 = legendary görev yuvası (0 tabanlı) · -1 = bu sette yok
	 */
	public function getLegendaryQuestSlot(): int
	{
		if (empty($GLOBALS['legendary_quest_enabled'])) return -1;

		$minLvl = isset($GLOBALS['legendary_quest_min_level']) ? (int) $GLOBALS['legendary_quest_min_level'] : 50;
		if ((int) $this->data['lvl'] < $minLvl) return -1;

		$chance = isset($GLOBALS['legendary_quest_slot_chance']) ? (int) $GLOBALS['legendary_quest_slot_chance'] : 0;
		if ($chance <= 0) return -1;
		if ($chance > 100) $chance = 100;

		// ⚠️⚠️ HAM `quest_exp1` TOHUM OLARAK KULLANILAMAZ (2026-07-20'de canlıda yakalandı):
		//   · Görev yokken/tükendiğinde değer **0** olur → `0 % 100 = 0` her eşiğin altında
		//     kalır → legendary görev SÜREKLİ açık kalır. (Kullanıcı ~10 görevde 2 legendary
		//     buldu; hedef %3'tü.)
		//   · XP değerleri seviyeye göre ölçeklenir ve mod-100'de tekdüze DEĞİLDİR.
		//   Bu yüzden: (a) görev yoksa çık, (b) crc32 ile düzgün dağılıma serpiştir.
		//   Oyuncu ID'si de karışıma girer → aynı XP'li iki oyuncu aynı anda legendary görev almaz.
		$seed = (int) ($this->data['quest_exp1'] ?? 0);
		if ($seed <= 0) return -1;                      // aktif görev seti yok

		$h = crc32($seed . ':' . (int) ($this->data['ID'] ?? 0));
		if (($h % 100) >= $chance) return -1;
		return $h % 3;
	}

	/**
	 * Görev ödülü eşyası.
	 * @param bool $isLegendaryQuest true → `place = 'special_quest'` (ayrı legendary şansı, item.php)
	 *                               false → `place = 'other'` (mevcut %2 yolu, D-32 — DEĞİŞMEDİ)
	 */
	public function genQuestItem($isLegendaryQuest = false) {
		// Greg
		$type = rand(1, 10);
		if ($isLegendaryQuest) {
			// `1000000 +` kısayolu place'i 'other' yapardı → burada AÇIKÇA geçiyoruz.
			$newItem = Item::genItem($type, $this->lvl, $this->class, 0, 0, 'special_quest');
		} else {
			$newItem = Item::genItem((1000000 + $type), $this->lvl, $this->class);
		}
		$newItem['value_silver'] = floor($newItem['value_silver'] / 3);
		return $newItem;
	}
	/**
	 * Returns the only valid next Mirror Shard item id (30..42).
	 * A pending animation intentionally returns null: only one shard may be in
	 * flight, otherwise two identical client ACK screens can consume one another.
	 */
	public static function getNextMirrorShardItemId(int $mirror, int $pending): ?int {
		$mirror = max(0, min(13, $mirror));
		$pending = max(0, $pending);
		if ($mirror >= 13 || $pending > 0) return null;
		return 30 + $mirror;
	}
	public function mirrorInInv() {
		// Greg
		// Do we have mirror in inventory?
		$sql = "SELECT * FROM items WHERE item_id > 29 AND item_id < 43 AND type = '11' AND owner = '{$this->data['ID']}'";
		$qry = $GLOBALS['db']->query($sql);
		if($qry->rowCount() != 0) {
			return true;
		}
		return false;
	}
	public function nestInInv() {
		// Greg
		// Do we have nest in inventory?
		// Copy of mirrorInInv()
		$sql = "SELECT * FROM items WHERE item_id = '22' AND type = '16' AND owner = '{$this->data['ID']}'";
		$qry = $GLOBALS['db']->query($sql);
		if($qry->rowCount() != 0) {
			return true;
		}
		return false;
	}
	public function WCKeyInInv() {
		// Greg
		// Do we have WC key in inventory?
		// Copy of mirrorInInv()
		$sql = "SELECT * FROM items WHERE item_id = '20' AND type = '11' AND owner = '{$this->data['ID']}'";
		$qry = $GLOBALS['db']->query($sql);
		if($qry->rowCount() != 0) {
			return true;
		}
		return false;
	}
	public function heartInInv() {
		// Greg
		// Do we have heart key in inventory?
		// Copy of mirrorInInv()
		$sql = "SELECT * FROM items WHERE item_id = '1' AND type = '18' AND owner = '{$this->data['ID']}'";
		$qry = $GLOBALS['db']->query($sql);
		if($qry->rowCount() != 0) {
			return true;
		}
		return false;
	}
	public function albumInInv() {
		// Greg
		// Do we have album in inventory?
		// Copy of mirrorInInv()
		$sql = "SELECT * FROM items WHERE item_id = '1' AND type = '13' AND owner = '{$this->data['ID']}'";
		$qry = $GLOBALS['db']->query($sql);
		if($qry->rowCount() != 0) {
			return true;
		}
		return false;
	}
	public function wheelInInv() {
		// Greg
		// Do we have wheel key in inventory?
		// Copy of mirrorInInv()
		$sql = "SELECT * FROM items WHERE item_id = '1' AND type = '19' AND owner = '{$this->data['ID']}'";
		$qry = $GLOBALS['db']->query($sql);
		if($qry->rowCount() != 0) {
			return true;
		}
		return false;
	}
	public function fortressRerollPrice() {
		return ($this->data['lvl'] * 100 + $this->data['lvl']) * 100 + $this->data['lvl'];
	}
	public function genFortressEnemy() {
		// Fortress enemy generation (compat mode with old branch behavior)
		$myId = (int)$this->data['ID'];
		$myB0 = (int)$this->data['b0'];
		$rand = rand(1, 10);

		// ★ INNER JOIN players ŞART: `fortress` tablosunda `players` karşılığı OLMAYAN
		//   öksüz satırlar var (owner 1/2/3). Eski kod bunları hedef gösterebiliyordu →
		//   isimsiz/boş rakip ("Search Enemy doğru hedef göstermiyor", Bugs.txt).
		// ★ Botlar hedef havuzundan dışlanır: başkasının arena/kale botuna saldırılmaz.
		$notBot = "p.arena_bot_owner IS NULL AND p.fortress_bot_owner IS NULL";

		$sql = "SELECT f.owner FROM fortress f INNER JOIN players p ON p.ID = f.owner
		        WHERE f.b11 <> 0 AND f.b0 = {$myB0} AND f.owner <> {$myId} AND {$notBot}
		        ORDER BY f.owner DESC LIMIT {$rand}";
		$qry = $GLOBALS['db']->query($sql);
		if($qry && $qry->rowCount() > 0) {
			$rows = $qry->fetchAll(PDO::FETCH_ASSOC);
			return (int)$rows[rand(0, count($rows) - 1)]['owner'];
		}

		$sql = "SELECT f.owner FROM fortress f INNER JOIN players p ON p.ID = f.owner
		        WHERE f.b11 <> 0 AND f.b0 < {$myB0} AND f.owner <> {$myId} AND {$notBot}
		        ORDER BY f.b0 DESC, f.owner DESC LIMIT {$rand}";
		$qry = $GLOBALS['db']->query($sql);
		if($qry && $qry->rowCount() > 0) {
			$rows = $qry->fetchAll(PDO::FETCH_ASSOC);
			return (int)$rows[rand(0, count($rows) - 1)]['owner'];
		}

		// ★ Gerçek rakip yok → GEÇİCİ BOT üret (arena botuyla aynı mantık).
		//   Eski "rastgele HERHANGİ bir kale" fallback'i KALDIRILDI: öksüz satır seçiyordu.
		//   Önce sahibin eski botları temizlenir ki DB birikmesin.
		self::cleanupFortressBots($myId);
		$botId = self::createFortressBot($myId, $this->data, $this->data);
		if ($botId) {
			return (int)$botId;
		}

		return 0;
	}
	/**
	 * Kale rakibini degistirir ("change opponent").
	 *
	 * ⛔ ESKI HAL IKI YERDE BOZUKTU (2026-08-16, kullanici dogrulama istedi):
	 *   1. **Para kontrolu YOKTU.** Bedel kosulsuz dusuluyordu; parasi yetmeyen
	 *      oyuncuda `silver` EKSIYE iniyordu. Istemci butonu gizlese bile elle
	 *      hazirlanmis bir istek bunu somuruyordu.
	 *   2. **Gunluk BEDAVA hak hic uygulanmamisti.** `fortress.enemytime` kolonu
	 *      duruyor ve `playerSave[586]` onu OKUYOR (bkz. o satirdaki not), ama
	 *      hicbir yer YAZMIYORDU; yanit da sabit `strtotime("tomorrow")`
	 *      gonderiyordu. Yani her degisim ucretliydi ve ekrandaki "bir sonraki
	 *      bedava" sayaci uyduruktu.
	 *
	 * YENI DAVRANIS:
	 *   · Gunun ILK degisimi BEDAVA; `enemytime` yarina yazilir.
	 *   · Sonrakiler `fortressRerollPrice()` kadar gumus ister.
	 *   · Parasi yetmiyorsa **hicbir sey degismez** ve `false` doner (rakip de,
	 *     gumus de, sayac da dokunulmadan kalir) — cagiran taraf hata dondurur.
	 *   · `$money = false` (enemyid 0 oldugu icin ZORUNLU yenileme) her zaman
	 *     bedavadir ve gunluk hakki TUKETMEZ.
	 *
	 * @return bool islem yapildi mi
	 */
	public function newFortressEnemy($money = true) {
		$now = (int) ($GLOBALS['CURRTIME'] ?? time());

		$gunlukHak = false;
		if ($money) {
			$enemyTime = (int) ($this->data['enemytime'] ?? 0);
			$gunlukHak = ($enemyTime <= $now);   // bekleme dolmus ⇒ bedava hak var
		}
		$bedel = ($money && !$gunlukHak) ? (int) $this->fortressRerollPrice() : 0;

		if ($bedel > 0 && $bedel > (int) $this->data['silver']) {
			return false;   // ★ parasi yetmiyor — DB'ye hicbir sey yazilmaz
		}

		$new = (int) $this->genFortressEnemy();
		$this->data['enemyid'] = $new;
		if ($bedel > 0) {
			$this->data['silver'] -= $bedel;
		}
		if ($gunlukHak) {
			$yarin = strtotime('tomorrow', $now);
			$this->data['enemytime'] = ($yarin === false || $yarin <= $now) ? ($now + 86400) : (int) $yarin;
		}

		/* Hazir ifade: `silver` BIGINT ve dize enterpolasyonu buyuk degerlerde
		   bilimsel gosterime kayabiliyor. */
		$GLOBALS['db']->prepare("UPDATE fortress SET enemyid = :e, enemytime = :t WHERE owner = :o")
			->execute([':e' => $new, ':t' => (int) ($this->data['enemytime'] ?? 0), ':o' => (int) $this->data['ID']]);
		$GLOBALS['db']->prepare("UPDATE players SET silver = :s WHERE ID = :o")
			->execute([':s' => (int) $this->data['silver'], ':o' => (int) $this->data['ID']]);
		return true;
	}
	public function getWitchData() {
		$witchData = [
			$this->witch['fill'], // Witch progress
			$this->witch['max'], // Max progress
			$this->witch['event'] // Donation ID
		];
		return implode('/', $witchData);
	}
	public static function formatUser($name) {
		$exp = explode('@', $name);
		$exp = $exp[count($exp) - 1];
		$exp = explode(']', $exp);
		$exp = $exp[count($exp) - 1];
		return $exp;
	}
	public function friendList() {
		// Friends by Greg - v2
		// v2: Changed to JSON from text, optimized the code a lot (much faster than before)
		$friends = $this->data['friends'];
		if($friends == '') {
			return '';
		}
		$friends = json_decode($friends, true);
		$fList = [];
		$dList = [];
		foreach($friends as $id => $status) {
			$sql = "SELECT players.name, guilds.name as gname, players.lvl FROM players LEFT JOIN guilds ON players.guild = guilds.ID WHERE players.ID = '{$id}'";
			$qry = $GLOBALS['db']->query($sql);
			if($qry->rowCount() == 0)
				continue;
			$pdata = $qry->fetchAll()[0];
			$cret = [$id, $pdata['name'], $pdata['gname'], $pdata['lvl'], $status]; // Current ret
			if($status == '1')
				$fList[] = implode(',', $cret);
			else
				$dList[] = implode(',', $cret);
		}
		if(count($fList) != 0)
			$fList[] = '';
		if(count($dList) != 0)
			$dList[] = '';
		$all = implode(';', $fList) . implode(';', $dList);
		return $all;
	}
	public function otherPlayerFriendStatus($id) {
		// Are we friends or denided? by Greg - v2
		$friends = $this->data['friends'];
		if($friends == '') {
			return 0;
		}
		$friends = json_decode($friends, true);
		if(isset($friends[$id]))
			return $friends[$id]; // Return status
		return 0;
	}
	public function setFriendStatus($id, $status) {
		// Set friend status v2 by Greg
		$id = intval($id);
		$status = intval($status);
		$friends = $this->data['friends'];
		if($friends == '')
			$friends = [];
		else
			$friends = json_decode($friends, true);
		if($status == 0) {
			// Remove
			unset($friends[$id]);
		}else{
			// Add friend
			$friends[$id] = $status;
		}
		$this->data["friends"] = json_encode($friends);
		$sql = "UPDATE players SET friends = '{$this->data['friends']}' WHERE ID = '{$this->data['ID']}'";
		$GLOBALS['db']->exec($sql);
	}
	public static function isUserIgnored($flist, $id) {
		// If user in friendlist as ignored v2 by Greg
		if($flist == '')
			return false;
		$flist = json_decode($flist, true);
		if(isset($flist[$id]) && $flist[$id] == "-1")
			return true;
		return false;
	}
	public function questBackground($xp) {
		// Rework by Greg
		$xp = str_split(sha1($xp));
		$bg = "";
		for($i = 0; $i <= 39; $i++)
		{
			if(strlen($bg) == 2)
				break;
			if(is_numeric($xp[$i]) && ($xp[$i] != '0' || strlen($bg) != 0))
				$bg .= $xp[$i];
		}
		$bg = intval($bg);
		if($bg < 11)
			$bg = 11 + round($bg / 2);
		if($bg > 21)
			$bg = intval($bg / 3);
		if($bg > 21)
			$bg = 21;
		if($bg < 11)
			$bg = 11 + round($bg / 2);
		if($bg < 11)
			return 11;
		if($bg > 21)
			return 21;
		return $bg;
	}
	public function questDesc($xp) {
		// Rework by Greg
		$xp = str_split(sha1($xp));
		$bg = "";
		for($i = 0; $i <= 39; $i++)
		{
			if(strlen($bg) == 2)
				break;
			if(is_numeric($xp[$i]) && ($xp[$i] != '0' || strlen($bg) != 0))
				$bg .= $xp[$i];
		}
		$bg = intval($bg);
		if($bg > 15)
			$bg = intval($bg / 4);
		if($bg > 15)
			$bg = intval($bg / 10);
		if($bg < 1)
			$bg = 1;
		if($bg == 4)
			$bg = 1;
		return $bg;
	}

	public function fortressAttack($q) {
		global $db, $CURRTIME;

		if ($q > $this->data['u1'])
			return ['&Error:more'];

		if ((int)$this->data['enemyid'] <= 0)
			return ['&Error:noenemy'];

		if ($this->data['ID'] == $this->data['enemyid'])
			return ['&Error:self'];

		$enemyData = $db->query("SELECT * FROM fortress WHERE owner = '{$this->data['enemyid']}'")->fetch(PDO::FETCH_ASSOC);
		if (!$enemyData)
			return ['&Error:noenemy'];

		/* ─── KORUMA KALKANI — SALDIRIYI ENGELLE  (D-147) ────────────────────────
		   ⛔ ONCEDEN BU KONTROL HIC YOKTU. Kalkan yalnizca EKRANDA vardi:
		      · `req.php` istemciye `fortressenemyshield` ve
		        `fortressprotectiontimerfull/half` gonderiyordu
		      · `getPlayerSave()` 591/592 alanlarini dolduruyordu
		      · yeni oyuncuya duvar (b11) 1. seviyeye gelince 3 GUNLUK kalkan
		        veriliyordu (`account.php` build-finished dali)
		      AMA saldiri akisinda kimse `shield_until`e BAKMIYORDU → kalkanli
		      oyuncu yine dovulebiliyordu. Kullanici bildirdi: *"Fortress kalkanı:
		      kurulu ama saldırıda düzgün devreye girmiyor."*

		   ⚠️ Kontrol SALDIRGANIN degil HEDEFIN kalkanina bakar. Kendi kalkanin
		      seni saldirmaktan alikoymaz — orijinal oyunda da boyle.

		   ⚠️ `$CURRTIME` kullaniliyor (`time()` degil): istegin BASINDA sabitlenen
		      an. Uzun suren bir istekte iki farkli zaman okunursa kalkanin bittigi
		      saniyede tutarsizlik cikardi. */
		$enemyShield = isset($enemyData['shield_until']) ? (int) $enemyData['shield_until'] : 0;
		if ($enemyShield > (int) $CURRTIME) {
			return ['&Error:enemyshield'];
		}

		$unit = [
			Fortress::unitStats(1, $this->data['ul1']), // Soldiers (SALDIRAN)
			Fortress::unitStats(3, $enemyData['ul3']), // Archers
			Fortress::unitStats(2, $enemyData['ul2']), // Mages
			Fortress::unitStats(4, $enemyData['b11']), // Fortress fence
			/* ⚠️ [4] YENI: SAVUNMACININ ASKERLERI  (D-149)
			   Bugs.txt md.15: *"eğitilen birlikler dövüş sahnesinde ve kale
			   arayüzünde tam görünmüyor."* Sebep: savunan kalenin `u1` birlikleri
			   dovuse HIC katilmiyordu — dizide karsiligi bile yoktu. Savunma
			   yalnizca okcu + buyucu + duvardan olusuyordu, askerler seyirciydi.
			   ⚠️ Saldiranin askeriyle AYNI tip ama SAVUNMACININ seviyesiyle
			      (`$enemyData['ul1']`) — yoksa savunmacinin yukseltmesi ise yaramaz. */
			Fortress::unitStats(1, $enemyData['ul1']),
		];

		/* ⚠️ `4` DEGIL `count($unit)` (D-149): dizi 5 elemana cikti. Sabit birakilsaydi
		   yeni eklenen savunmaci askeri bu donguden GECMEZ ve istatistikleri
		   hesaplanmamis (ham) kalirdi — dovuse girer ama gucu yanlis olurdu. */
		for ($i = 0, $__n = count($unit); $i < $__n; $i++) {
			$curr = $unit[$i];
			$class = $curr[1];

			if ($class == 1) {
				$weaponMultiplier = 4.25;
				$statToUse = $curr[3];
			} else if($class == 2) {
				$weaponMultiplier = 5.5;
				$statToUse = $curr[5];
			} else {
				$weaponMultiplier = 3;
				$statToUse = $curr[4];
			}

			$dmg = 1 + floor($weaponMultiplier * $curr[2]);
			$minmax = 2 + floor($curr[2] * 55 / 100);
			$dmg_min = ($dmg - $minmax) * floor(1 + $statToUse / 10);
			$dmg_max = ($dmg + $minmax) * floor(1 + $statToUse / 10);

			if ($class == 0)
				$class = 3;

			$lvl = 5;

			if (!isset($curr[9]))
				$lvl = 5;
			else
				$lvl = $curr[9];

			$add = 3;

			if ($lvl >= 5)
				$add = 10;

			if ($lvl >= 15)
				$add = 50;

			$weapon = ($class - 1) * 1000 + $add;

			if ($weapon < 0)
				$weapon = $add;

			$shield = $class == 1 ? $add : 0;

			$unit[$i] = new FortressMonster($curr[2], $class, $curr[3], $curr[4], $curr[5], $curr[6], $curr[7], $dmg_min, $dmg_max, $curr[8], 0, $curr[0], 0, $weapon, $shield);
		}

		/* ⛔ KIMLIK CAKISMASI  (D-151) — "bir taraf hep saldiriyor" hatasinin kaynagi
		   `unit[4]` (SAVUNMACININ askeri) ile `unit[0]` (SALDIRANIN askeri) ayni tip
		   oldugu icin `unitStats` ikisine de ham id **710** veriyor; `Monster::__construct`
		   ikisini de `ID = -710` yapiyor (`entity.php:176-180`).

		   Istemci her dovus raundunu `simulate.php:274`'te yazilan `->ID` ile bir
		   savasciya esliyor (`getFightHeader()` alan[0] = ayni `ID`). Iki taraf AYNI
		   kimligi ilan edince istemci:
		     • her vurusu TEK savasciya yaziyor   → "bir taraf hep saldiriyor"
		     • iki tarafin HP'sini ayni bara isliyor → "hp bir yukseliyor bir dusuyor"
		     • `winnerid`'yi yanlis savasciyla esliyor → "her turlu kaybediyoruz"

		   D-149 oncesi savunmada asker YOKTU (yalniz okcu 730 / buyucu 720 / duvar 741),
		   bu yuzden cakisma da yoktu — hatayi D-149 getirdi, burada kapatiyoruz.

		   ⚠️ YALNIZ `ID` (kimlik) degisiyor. `ID2` (gorsel tip, baslik alan[1] ve [10])
		      askerde birakiliyor ki savunmacinin askeri ekranda yine ASKER gorunsun.
		   ⚠️ Kopyalamadan (`unserialize(serialize(...))`) ONCE yapilmali, yoksa
		      kopyalar eski kimligi taşır. */
		if (isset($unit[0], $unit[4]) && is_object($unit[0]) && is_object($unit[4])
			&& (int) $unit[4]->ID === (int) $unit[0]->ID) {
			$unit[4]->ID = (int) $unit[0]->ID - 1; // -710 → -711 (ID2 = -710 kaliyor)
		}

		$myUnits = [];
		$enemyUnits = [];
		$soldier = $archer = $mage = 0;

		for ($i = 0; $i < $q; $i++)	{
			$add = unserialize(serialize($unit[0]));
			$add->currCount = $i + 1;
			$add->allCount = $q;
			$myUnits[] = $add;
			$soldier++;
		}

		/* ─── SAVUNMACININ ASKERLERI — YENI  (D-149) ────────────────────────────
		   Okcu/buyucu ile BIREBIR ayni desen kullanildi ki davranis tutarli olsun.
		   ⚠️ Sirasi ONEMLI: askerler on safta, okcu/buyucudan ONCE eklenir. */
		$defSoldier = 0;
		$__enemyU1 = (int) ($enemyData['u1'] ?? 0);
		for ($i = 0; $i < $__enemyU1; $i++) {
			$add = unserialize(serialize($unit[4]));
			$add->currCount = $i + 1;
			$add->allCount = $__enemyU1;
			$enemyUnits[] = $add;
			$defSoldier++;
		}

		for ($i = 0; $i < $enemyData['u3']; $i++) {
			$add = unserialize(serialize($unit[1]));
			$add->currCount = $i + 1;
			$add->allCount = $enemyData['u3'];
			$enemyUnits[] = $add;
			$archer++;
		}

		for ($i = 0; $i < $enemyData['u2']; $i++) {
			$add = unserialize(serialize($unit[2]));
			$add->currCount = $i + 1;
			$add->allCount = $enemyData['u2'];
			$enemyUnits[] = $add;
			$mage++;
		}

		$enemyUnits[] = unserialize(serialize($unit[3]));

		$simulation = new GroupSimulation($myUnits, $enemyUnits);
		$simulation->simulate();

		$fightLog = [];
		for ($i = 0; $i < count($simulation->simulations); $i++) {
			$fightn = $i + 1;
			$fightLog[] = 'fightheader' . $fightn . '.fighters:8/0/0/0/1/' . $simulation->fightHeaders[$i];
			$fightLog[] = 'fight' . $fightn . '.r:' . $simulation->simulations[$i]->fightLog;
			$fightLog[] = 'winnerid' . $fightn . '.s:' . $simulation->simulations[$i]->winnerID;
		}

		/* ⚠️ DOVUSULEN dusmanin kimligi BURADA sabitleniyor. Asagida
		   `newFortressEnemy(false)` cagriliyor ve `$this->data['enemyid']`i YENI
		   rakiple degistiriyor — gecmis kaydi o noktadan sonra okursa yanlis
		   oyuncuyu "savunan" olarak yazar. */
		$__foughtEnemyId = (int) $this->data['enemyid'];
		$enemyNameQry = $db->query("SELECT name FROM players WHERE ID = '{$this->data['enemyid']}'");
		$enemyNameRow = $enemyNameQry ? $enemyNameQry->fetch(PDO::FETCH_ASSOC) : false;
		$enemyName = $enemyNameRow ? $enemyNameRow['name'] : ('#'.$this->data['enemyid']);

		$fightLog[] = 'fightgroups.r:100000,100001,' . $this->data['name'] . ',' . $enemyName;

		/* ★★ ODUL PAKETI TAMAMEN YANLIS BICIMDEYDI  (2026-08-09)
		   Kullanici: *"kale savasini kazandim, hicbir sey vermedi"* — ekranda
		   odul kutusu BOMBOS. Oysa DB'de yagma GERCEKLESIYORDU (olculdu: dusman
		   322.684 odun + 123.702 tas kaybetmis). Yani kayip ekranda, veride degil.

		   Iki AYRI tip ayni `fightresult` alanina yaziliyor ve **son gelen kaziyor**.
		   Eskiden son gelen `battlereward` idi ⇒ odul ekrani yanlis tipi aliyor,
		   hicbir sey cizmiyordu. Sira duzeltildi (asagi bak): `battlereward` once,
		   `fortresspillagerv1` son.

		   ⚠️ INDEKSLER OYUN ICINDE OLCULDU (bkz. `$pillage` blogu). Metadata'daki
		      alan ADLARI (stone/wood/fortresshonor/...) tel duzenini VERMIYOR;
		      gercek duzen seyrek: 21=tas · 22=odun · 23=onur · 24=asker.
		      Eski kod bu indekslerde HAKLIYDI; D-191'de bunlari 0-5'e tasimam
		      hataydi ve geri alindi.
		   ⚠️ `battlereward[1]` = `fightnr`, "kayip" bayragi DEGIL. Kaybetme dalinda
		      oraya 1 yaziliyordu; anlami "1. dovus" idi, zararsiz ama yanlis.
		   ⚠️ Ekranda GERCEKTEN yatan miktar gosteriliyor (depo tavanina kirpilmis
		      hali), ham %1.1 degil — deposu dolu oyuncuya "kazandin" yalani soylemesin.
		      Ilk bos ekran goruntusunde oyuncunun odun VE tas deposu tam doluydu,
		      yani o an dogru cevap zaten 0/0 idi. */
		/* ⚠️ UZUNLUK 25'TE KALIYOR — KISALTMAK DOVUSU HIC CIZDIRMEDI (2026-08-09).
		   Ilk duzeltmemde dizileri tiplerin alan sayisina indirdim (6 ve 10) ve
		   kullanici bildirdi: *"Attack Now'a basinca hicbir sey olmuyor ama askerim
		   azaliyor"* — yani sunucu dovusu isliyor, istemci yaniti CIZMIYOR.
		   Sebep: `battlerewardDataType`in son alani `_item` ve bu protokolde bir
		   esya **12 sayi** tutuyor ⇒ gercek tel uzunlugu 9 + 12 = **21**.
		   10 alan gonderince cozucu esyayi okurken dizinin sonunu asiyor ve TUM
		   yaniti dusuruyor. Nitekim calisan tum diger cagri yerleri (quest,
		   Hellevator, lonca, pet) zaten **21** eleman gonderiyor.
		   ⇒ Uzunluk, ONCEDEN CIZEN hale (25) sabitlendi; degisen yalniz DEGERLER
		     ve hangi indekse yazildiklari. Istemci kendi alan sayisi kadarini okur,
		     fazlasini yok sayar — 25 her iki tip icin de guvenli ust sinir. */
		$battleReward  = array_fill(0, 25, 0);
		$pillageStone  = 0;
		$pillageWood   = 0;
		$pillageHonor  = 0;
		/* SAVUNANIN kendi ekraninda gorecegi sayilar — saldiraninkinin AYNASI
		   DEGIL. Kazanan tarafin kazanci depo tavanina kirpilir, kaybeden taraf
		   tam miktari verir; iki tarafi tek sayidan turetmek yanlis olurdu. */
		$defStone      = 0;
		$defWood       = 0;
		$defHonor      = 0;

		$this->data['u1'] -= $soldier;
		$leftarc = $enemyData['u3'] - $archer;
		$leftmage = $enemyData['u2'] - $mage;
		/* ⚠️ Savunmacinin askerleri de artik kayba dahil (D-149) — okcu/buyucuyle
		   AYNI kural. Aksi halde askerler dovusur ama olmezdi; savunmaci hicbir
		   sey kaybetmeden sonsuza kadar ayni orduyla savunurdu. */
		$leftsoldier = $__enemyU1 - $defSoldier;
		$kill = $archer + $mage + $defSoldier;

		$honorplus = 100;
		$honorminus = 50;

		if ($simulation->win) {
			$wood = intval($enemyData['wood'] * 0.011);
			$stone = intval($enemyData['stone'] * 0.011);

			$max1 = Fortress::getGlobalMaxResources(1, $this->data['b0']);
			$max2 = Fortress::getGlobalMaxResources(2, $this->data['b0']);

			$newWood = $this->data['wood'] + $wood;
			if ($newWood > $max1) $newWood = $max1;

			$newStone = $this->data['stone'] + $stone;
			if ($newStone > $max2) $newStone = $max2;

			// ★ God Mayhem `fort_fight_honor` — kale zaferinden kazanılan honor (FLAT +1..+9).
			//   ⚠️ Yalnız KAZANANIN kazancına eklenir; kaybedenin kaybı ($honorminus) DEĞİŞMEZ.
			$honorplus += (int) gm_bonus($this->data, 'fort_fight_honor');

			$battleReward[0] = 1;                                    // _won
			// depoya GERCEKTEN yazilan miktar (tavana kirpilmis hali)
			$pillageStone = (int) $newStone - (int) $this->data['stone'];
			$pillageWood  = (int) $newWood  - (int) $this->data['wood'];
			$pillageHonor = $honorplus;
			// savunan kaybetti: asagidaki UPDATE deposundan TAM miktari dusuyor
			$defStone     = - (int) $stone;
			$defWood      = - (int) $wood;
			$defHonor     = - $honorminus;

			$this->data['forthonor'] += $honorplus;
			$this->data['fortresswon'] += 1;

			$db->exec("UPDATE players SET fortresswon = '{$this->data['fortresswon']}' WHERE ID = '{$this->data['ID']}'");
			$db->exec("UPDATE fortress SET wood = '{$newWood}', stone = '{$newStone}', u1 = '{$this->data['u1']}', forthonor = '{$this->data['forthonor']}' WHERE owner = '{$this->data['ID']}'");
			/* ⚠️ `u1` EKLENDI (D-149): savunmacinin askerleri artik dovusuyor,
			   dolayisiyla kaybi da yazilmali. Onceden yalniz u2/u3 guncelleniyordu. */
			$db->exec("UPDATE fortress SET wood = wood - {$wood}, stone = stone - {$stone}, u1 = '{$leftsoldier}', u2 = '{$leftmage}', u3 = '{$leftarc}', forthonor = GREATEST(0, forthonor - {$honorminus}) WHERE owner = '{$this->data['enemyid']}'");
		} else {
			$wood = intval($this->data['wood'] * 0.011);
			$stone = intval($this->data['stone'] * 0.011);

			$max1 = Fortress::getGlobalMaxResources(1, $enemyData['b0']);
			$max2 = Fortress::getGlobalMaxResources(2, $enemyData['b0']);

			$newWood = $enemyData['wood'] + $wood;
			if ($newWood > $max1) $newWood = $max1;

			$newStone = $enemyData['stone'] + $stone;
			if ($newStone > $max2) $newStone = $max2;

			$battleReward[0] = 0;                                    // _won
			// kaybeden TAM miktari verir (asagidaki UPDATE kirpmasiz dusuyor)
			$pillageStone = - (int) $stone;
			$pillageWood  = - (int) $wood;
			$pillageHonor = - $honorminus;
			// savunan kazandi: deposuna GERCEKTEN giren miktar (tavana kirpilmis)
			$defStone     = (int) $newStone - (int) $enemyData['stone'];
			$defWood      = (int) $newWood  - (int) $enemyData['wood'];
			$defHonor     = $honorplus;

			$this->data['forthonor'] -= $honorminus;
			if($this->data['forthonor'] < 0)
				$this->data['forthonor'] = 0;

			$db->exec("UPDATE players SET fortresswon = fortresswon + 1 WHERE ID = '{$this->data['enemyid']}'");
			/* ⚠️ `u1` EKLENDI (D-149): kaybetme dalinda da savunmacinin asker kaybi
			   yazilmali. Yazilmazsa saldirgan kaybetse bile savunmacinin askerleri
			   olmez — kazanan taraf HIC kayip vermeden savunmus olurdu ve
			   kazanma/kaybetme dallari tutarsiz davranirdi. */
			$db->exec("UPDATE fortress SET wood = '{$newWood}', stone = '{$newStone}', u1 = '{$leftsoldier}', u2 = '{$leftmage}', u3 = '{$leftarc}', forthonor = forthonor + {$honorplus} WHERE owner = '{$this->data['enemyid']}'");
			$db->exec("UPDATE fortress SET wood = wood - {$wood}, stone = stone - {$stone}, u1 = '{$this->data['u1']}', forthonor = GREATEST(0, forthonor - {$honorminus}) WHERE owner = '{$this->data['ID']}'");
		}

		$this->newFortressEnemy(false);

		$fightLog = join('&', $fightLog);
		$ret = [];
		$ret[] = $fightLog;

		/* fortresspillagerv1: tas / odun / kale onuru / oldurulen asker / okcu / buyucu
		   Uc birlik sayisi SAVUNMACININ kaybi — saldiran yalniz asker goturdugu
		   icin kendi kaybi kullanilsaydi okcu/buyucu daima 0 olurdu ve ekranda
		   uc sayidan ikisi hep bos kalirdi. */
		/* ★★ INDEKS HARITASI — OYUN ICINDE OLCULDU, ARTIK TAHMIN YOK (2026-08-09)
		   Her alana 2000+i isaret degeri konup tek bir saldiri yapildi; ekranda
		   gorunen sayilar haritayi birebir verdi:
		       [2]  altin   → ekranda "20.02" (gumus/100 olarak ciziliyor)
		       [3]  XP      → "XP 2,003"
		       [4]  mantar  → "2,004 mantar found"
		       [21] TAS     → "+2,021 tas"
		       [22] ODUN    → "+2,022 odun"
		       [23] ONUR    → "2,023 honor won"
		       [24] ASKER   → "2,024 soldiers deployed"

		   ⚠️ ESKI KOD BU INDEKSLERDE HAKLIYDI. D-191'de "tip 6 alanli" diye
		      degerleri 0-5'e tasidim — YANLISTI. `fortresspillagerv1DataType`in
		      metadata'daki alan adlari (stone/wood/fortresshonor/...) tel
		      duzenini vermiyor; asil duzen yukaridaki gibi seyrek.
		   ⚠️ Bos odul kutusunun gercek sebebi indeks degil SIRAYDI (bkz. asagi):
		      ekran `fightresult` alanini okuyor ve son gelen paket kaziyor;
		      eskiden son gelen `battlereward` idi, yani YANLIS TIP.
		   ⚠️ Kale dovusu altin/XP/mantar VERMEZ — o uc alan 0 kaliyor. */
		$pillage     = array_fill(0, 25, 0);
		/* ★ [0] = KAZANDI BAYRAGI — ekranin WIN/LOSS afisini BU belirliyor.
		   Odul ekrani `fightresult` alanini okuyor ve son gelen paket
		   `fortresspillagerv1` oldugu icin bayrak da BU pakette olmali;
		   `battlereward[0]` yazmak yetmiyor, o kaziniyor.
		   Uc bagimsiz gozlem ayni yeri gosterdi:
		     · eski kod [0]=1 gonderiyordu → ekran WIN
		     · isaretli olcumde [0]=2000   → ekran WIN
		     · yeniden yazarken [0]'i atlamistim (0 kaldi) → ganimet/onur dogru
		       gelmesine ve dusman olmesine ragmen ekran **LOSS** yazdi
		       (kullanici bildirdi, ekran goruntusu: "0 / 11.250" olu duvar,
		        +138.960 odun, 100 onur, ama kirmizi LOSS afisi). */
		$pillage[0]  = $simulation->win ? 1 : 0;
		$pillage[21] = $pillageStone;
		$pillage[22] = $pillageWood;
		$pillage[23] = $pillageHonor;
		$pillage[24] = (int) $soldier;   // sahaya surulen asker (oldurulen degil)

		/* ⚠️ SIRA ONEMLI — IKI PAKET DE AYNI ALANA (`fightresult`) YAZIYOR.
		   Istemci yaniti "alan adi → deger" olarak isliyor; ayni ad iki kez
		   gelirse SONUNCUSU kaziyor. Eski kodda ikisinin ICERIGI ayni oldugu icin
		   bu hic fark etmiyordu, ama artik farklilar: `battlereward` yalniz
		   "kazandi" bayragini tasiyor, gercek yagma sayilari `fortresspillagerv1`de.
		   Onceki sirada (pillage → battlereward) yagma sayilari uzerine sifirlarla
		   dolu battlereward yaziliyor ve odul kutusu BOS kaliyordu.
		   ⇒ `battlereward` ONCE, `fortresspillagerv1` SON.
		   `req.php`'nin gunluk gorev tespiti (`battlereward:1` arama) etkilenmez —
		   o yanit METNINDE ariyor, sirasi onemli degil. */
		$__additionals = $simulation->getAdditionals();
		$ret[] = 'fightadditionalplayers.r:' . $__additionals;
		$ret[] = 'fightresult.battlereward:' . implode('/', $battleReward);
		$ret[] = 'fightresult.fortresspillagerv1:' . implode('/', $pillage);
		$ret[] = 'timestamp:' . $CURRTIME;

		/* ─── DOVUS GECMISINE YAZ — tip 8 / 9  (Bugs #35) ───────────────────────
		   ⚠️ Saklanan metin, ekrani AZ ONCE cizen paketlerin TA KENDISI
		      (`$fightLog` + `fightadditionalplayers`). Yeniden uretmiyoruz:
		      gecmisten acilan dovus, canli dovusun birebir ayni ekranini cizsin.
		   ⚠️ Kayit en SONA birakildi. Yukaridaki UPDATE'ler zaten islendi; buradaki
		      bir hata dovusu geri almaz, o yuzden `storeFightLog` istisnalari
		      yutuyor ve dovus sonucu her halukarda oyuncuya donuyor. */
		Fortress::storeFightLog($db, [
			'attacker'     => (int) $this->data['ID'],
			'defender'     => $__foughtEnemyId,
			'attackername' => (string) $this->data['name'],
			'defendername' => (string) $enemyName,
			'won'          => $simulation->win ? 1 : 0,
			'log'          => $fightLog . '&fightadditionalplayers.r:' . $__additionals,
			'att_stone'    => $pillageStone,
			'att_wood'     => $pillageWood,
			'att_honor'    => $pillageHonor,
			'att_units'    => (int) $soldier,
			'def_stone'    => $defStone,
			'def_wood'     => $defWood,
			'def_honor'    => $defHonor,
			// savunma sahaya asker + okcu + buyucu suruyor, saldiran yalniz asker
			'def_units'    => (int) ($defSoldier + $archer + $mage),
			'time'         => (int) $CURRTIME,
		]);

		return $ret;
	}

	public static function createWitch()
	{
		// Creates a witch if not exists (Greg)
		$GLOBALS["db"]->exec("INSERT INTO witch () VALUES ()");
	}
	function getCombatLog(){
		// By Greg (+ Arena ergänzt)
		// Format: COMBATID,ENEMYNAME,WIN/LOSS,TYPE,TIME,CHECKED;
		// Types
		// 0 - Arena
		// 1 - Quest
		// 2 - Guild fight
		// 3 - Guild raid
		// 4 - Dungeon
		// 5 - Tower
		// 6 - Portal
		// 7 - Guild portal
		// 8 - Fortress attack
		// 9 - Fortress defend
		// 10 - Shadow world
		/* ⚠️ YUKARIDAKI LISTE ISTEMCININ `FightType` ENUM'U DEGIL — sunucunun eski
		   notu. Istemcinin gercek enum'u (global-metadata.dat, 2026-08-10):
		     0 PVP · 1 Quest · 2 Battle · 3 Raid · 4 ClassicDungeon · 5 Tower ·
		     6 PlayerPortal · 7 GuildPortal · 8 FortAttack · 9 FortDefend ·
		     10 DungeonOfTerror · 11 (bos) · 12 Shadow · 13 PetsDungeon ·
		     14 PetsAttack · 15 PetsDefend · 16 Underworld · 17 GuildPet ·
		     **18 GuildTournament = HELLEVATOR**
		   Yani 10 "Shadow world" DEGIL, Legendary Dungeon; golge dunya 12.
		   (Dil paketi ikisine de "Shadow world" yaziyor, o yuzden fark
		   edilmemis: `lists_fight_type_10` = `lists_fight_type_12`.) */

		$times = [];
		$combats = [];

		// ============================
		// ARENA (Type 0) - playerfightlogs
		// endlog: 0/<winFlag>/<honorDelta>/<enemyId>
		// ============================
		try{
			$pid = (int)$this->data["ID"];

			$qry = $GLOBALS["db"]->query("
				SELECT pfl.ID, pfl.endlog, pfl.time, p.name AS enemyName
				FROM playerfightlogs pfl
				LEFT JOIN players p ON p.ID = pfl.defender
				WHERE pfl.attacker = $pid
			");

			foreach($qry->fetchAll(PDO::FETCH_ASSOC) as $row){
				$end = explode("/", (string)$row["endlog"]);
				$winFlag = isset($end[1]) ? (int)$end[1] : 0;

				$key = (int)($row["ID"] * 10) + 0; // Type 0 (Arena)
				$combats[$key] = [$key, ($row["enemyName"] ?? ""), $winFlag, 0, (int)$row["time"]];
				$times[$key] = (int)$row["time"];
			}
		}catch(Exception $e){
			// wenn Tabelle fehlt oder Fehler -> Arena Logs ignorieren
		}

		// ============================
		// Group battles (Guild fights) - Type 2
		// ============================
		$rows = [];

		// Group battles - as attacker
		$qry = $GLOBALS["db"]->query("SELECT guildfightlogs.ID, guildfightlogs.endLog, guildfightlogs.time, guilds.name AS gname FROM guildfightlogs LEFT JOIN guilds ON guilds.ID = guildfightlogs.guildDefender WHERE guildAttacker = {$this->data["guild"]} AND guildDefender <> 1000000");
		foreach($qry->fetchAll() as $row){
			$rows[] = $row;
		}

		// Group battles - as defender
		$qry = $GLOBALS["db"]->query("SELECT guildfightlogs.ID, guildfightlogs.endLog, guildfightlogs.time, guilds.name AS gname FROM guildfightlogs LEFT JOIN guilds ON guilds.ID = guildfightlogs.guildAttacker WHERE guildDefender = {$this->data["guild"]}");
		foreach($qry->fetchAll() as $row){
			$rows[] = $row;
		}

		foreach($rows as $row){
			$endLog = explode("/", (string)$row["endLog"]);
			$key = (int)($row["ID"] * 10) + 2; // Type 2 (Guild)
			$combats[$key] = [$key, $row["gname"], ($this->data["guild"] == ($endLog[1] ?? -1) ? 1 : 0), 2, (int)$row["time"]];
			$times[$key] = (int)$row["time"];
		}

		// ============================
		// Raids (Guild raid) - Type 3
		// ============================
		$qry = $GLOBALS["db"]->query("SELECT ID, endLog, time FROM guildfightlogs WHERE guildDefender = 1000000 AND guildAttacker = " . (int)$this->data["guild"]);
		foreach($qry->fetchAll() as $row){
			$endLog = explode("/", (string)$row["endLog"]);
			$key = (int)($row["ID"] * 10) + 3; // Type 3 (Raid)
			$combats[$key] = [$key, ($endLog[2] ?? "0"), (int)($endLog[1] ?? 0), 3, (int)$row["time"]];
			$times[$key] = (int)$row["time"];
		}

		// ============================
		// KALE SAVASLARI — Tip 8 (saldiri) / Tip 9 (savunma)
		// ============================
		/* ⛔ Bu blok ONCEDEN YOKTU: kale savaslari hicbir yere kaydedilmedigi icin
		   dovus gecmisinde HIC gorunmuyordu (Bugs #35). Artik `fortressfightlogs`
		   tablosundan besleniyor.

		   ⚠️ TEK satir iki tipe hizmet eder: oyuncu saldiran taraftaysa tip 8,
		      savunan taraftaysa tip 9. Anahtar `ID*10+tip` oldugu icin ayni
		      satirin iki gorunumu bile carpismaz.
		   ⚠️ `won` kolonu SALDIRANIN sonucu; savunan icin tersine ceviriliyor,
		      yoksa saldiriya ugrayip kazanan oyuncu gecmiste "kaybetti" gorurdu.
		   ⚠️ LIMIT var: kale kayitlari arenaya gore hizli birikir, `combatloglist`
		      paketi sinirsiz buyumesin. */
		try {
			$pid = (int) $this->data["ID"];
			Fortress::ensureFightLogSchema($GLOBALS["db"]);

			$qry = $GLOBALS["db"]->query("
				SELECT ID, attacker, defender, attackername, defendername, won, time
				FROM fortressfightlogs
				WHERE attacker = $pid OR defender = $pid
				ORDER BY time DESC
				LIMIT 100
			");

			foreach($qry->fetchAll(PDO::FETCH_ASSOC) as $row){
				$saldiran = ((int)$row["attacker"] === $pid);
				$tip      = $saldiran ? 8 : 9;
				$key      = ((int)$row["ID"] * 10) + $tip;
				$rakip    = $saldiran ? (string)$row["defendername"] : (string)$row["attackername"];
				$kazandi  = $saldiran ? (int)$row["won"] : (1 - (int)$row["won"]);

				$combats[$key] = [$key, $rakip, $kazandi, $tip, (int)$row["time"]];
				$times[$key] = (int)$row["time"];
			}
		}catch(Throwable $e){
			// tablo yoksa/erisilemezse kale kayitlari atlanir, gecmis yine calisir
		}

		// ============================
		// HELLEVATOR — gosterilen tip 18, ANAHTAR rakami 7
		// ============================
		/* Ayrintili gerekce `sf/misc.php` icindeki blokta. Ozet:
		   · Istemci tip 18'i "Hellevator" diye ciziyor (`event_name_gt`),
		   · ust satiri dusman alanini SAYI kabul edip `monster_name_<id>` ile
		     yerellestiriyor ⇒ oraya CANAVAR ID'si (6000..6077) yaziyoruz,
		   · anahtar `ID*10 + tip` semasi tek haneli oldugu icin 18 sigmaz;
		     anahtarda bos duran 7 kullaniliyor, GOSTERILEN tip yine 18. */
		try {
			if (function_exists('sf_hell_ensure_fightlog_schema')) {
				$pid = (int) $this->data["ID"];
				sf_hell_ensure_fightlog_schema($GLOBALS["db"]);

				$qry = $GLOBALS["db"]->query("
					SELECT ID, monster, won, time
					FROM hellevatorfightlogs
					WHERE player = $pid
					ORDER BY time DESC
					LIMIT 100
				");

				foreach($qry->fetchAll(PDO::FETCH_ASSOC) as $row){
					$key = ((int)$row["ID"] * 10) + 7;
					$combats[$key] = [$key, (int)$row["monster"], (int)$row["won"], 18, (int)$row["time"]];
					$times[$key] = (int)$row["time"];
				}
			}
		}catch(Throwable $e){
			// tablo yoksa/erisilemezse Hellevator kayitlari atlanir, gecmis yine calisir
		}

		// ============================
		// PET PvP — gosterilen tip 14 (PetsAttack), ANAHTAR rakami 4
		// ============================
		/* Kullanici bildirimi 2026-08-15: *"Pet savaslarinin battleloga islenmesi."*
		   Canli dovus zaten `fightheaderN.fighters:14/...` gonderiyordu ⇒ gecmiste
		   de tip 14. Anahtar rakami olarak bostaki 4 kullaniliyor (0/2/3/7/8/9
		   dolu); Hellevator'daki ayni desen — GOSTERILEN tip anahtardan bagimsiz.
		   ⚠️ Yalniz SAHIBININ satirlari (`player = $pid`). */
		try {
			if (function_exists('sf_pet_ensure_fightlog_schema')) {
				$pid = (int) $this->data["ID"];
				sf_pet_ensure_fightlog_schema($GLOBALS["db"]);

				$qry = $GLOBALS["db"]->query("
					SELECT ID, enemy, enemyname, ftype, won, time
					FROM petfightlogs
					WHERE player = $pid
					ORDER BY time DESC
					LIMIT 100
				");

				foreach($qry->fetchAll(PDO::FETCH_ASSOC) as $row){
					$key = ((int)$row["ID"] * 10) + 4;
					/* Gosterilen tip SATIRDAN gelir: 13 zindan · 14 arena · 17 Hydra.
					   Ucu de ayni tabloyu ve ayni anahtar rakamini paylasiyor. */
					$ft = (int)$row["ftype"];
					if ($ft !== 13 && $ft !== 14 && $ft !== 17) { $ft = 14; }
					/* ⚠️ DUSMAN ALANI TIPE GORE DEGISIR:
					   · 13 ZINDAN → rakip bir PET; istemci alani `Int32.TryParse` ile
					     sayiya cevirip `monster_name_<id>` ariyor ⇒ SAYI (799+petTipi)
					     gonderilir, yoksa `[monster_name_000]` cizilir.
					   · 17 HYDRA  → rakip lonca hydra'si ⇒ SAYI (1300..1319,
					     `sf_hydra_monster_id()`; "One-headed"…"Countless-headed").
					   · 14 ARENA → rakip gercek bir OYUNCU ⇒ adi gonderilir. */
					$rakip = ($ft === 13 || $ft === 17) ? (int)$row["enemy"] : (string)$row["enemyname"];
					$combats[$key] = [$key, $rakip, (int)$row["won"], $ft, (int)$row["time"]];
					$times[$key] = (int)$row["time"];
				}
			}
		}catch(Throwable $e){
			// tablo yoksa/erisilemezse pet kayitlari atlanir, gecmis yine calisir
		}

		// ============================
		// UNDERWORLD (lure hero) — gosterilen tip 16, ANAHTAR rakami 6
		// ============================
		/* ⚠️ Rakip GERCEK BIR OYUNCU ⇒ alan AD (sayi degil). Ayrintili gerekce
		   `sf/misc.php` icindeki blokta.
		   ⚠️ SELECT, asagida OKUNAN her kolonu icermeli — eksik kolon PHP'de
		      sessizce 0/'' donuyor ve ekranda bos/`[monster_name_000]` cikiyor
		      (D-223 EK-3'te tam bu yasandi). */
		try {
			if (function_exists('sf_uw_ensure_fightlog_schema')) {
				$pid = (int) $this->data["ID"];
				sf_uw_ensure_fightlog_schema($GLOBALS["db"]);

				$qry = $GLOBALS["db"]->query("
					SELECT ID, enemyname, won, time
					FROM underworldfightlogs
					WHERE player = $pid
					ORDER BY time DESC
					LIMIT 100
				");

				foreach($qry->fetchAll(PDO::FETCH_ASSOC) as $row){
					$key = ((int)$row["ID"] * 10) + 6;
					$combats[$key] = [$key, (string)$row["enemyname"], (int)$row["won"], 16, (int)$row["time"]];
					$times[$key] = (int)$row["time"];
				}
			}
		}catch(Throwable $e){
			// tablo yoksa/erisilemezse underworld kayitlari atlanir, gecmis yine calisir
		}

		// ============================
		// PORTAL — gosterilen tip 6 (Iblis) / 7 (Lonca), ANAHTAR rakami 1
		// ============================
		/* Kullanici bildirimi 2026-08-15: portal savaslari battleloga yansimiyordu.
		   Ayrintili gerekce `sf/misc.php` icindeki blokta. Ozet:
		   · Gosterilen tip SATIRDAN gelir (`ftype`): 6 iblis · 7 lonca — pet
		     tablosundaki desenin aynisi, tek anahtar rakami iki tipe hizmet eder.
		   · Rakip CANAVAR ⇒ alan SAYI (`monster`), ad degil. Istemci
		     `monster_name_<id>` ile yerellestiriyor; 500..600 araligi dogrulandi.
		   ⚠️ SELECT, asagida OKUNAN her kolonu icermeli — eksik kolon PHP'de
		      sessizce 0/'' donuyor ve ekranda bos/`[monster_name_000]` cikiyor
		      (D-223 EK-3'te tam bu yasandi).
		   ⚠️ Yalniz SAHIBININ satirlari (`player = $pid`) — lonca portalinda bile
		      dovusu yapan tek oyuncudur, satir onundur. */
		try {
			if (function_exists('sf_portal_ensure_fightlog_schema')) {
				$pid = (int) $this->data["ID"];
				sf_portal_ensure_fightlog_schema($GLOBALS["db"]);

				$qry = $GLOBALS["db"]->query("
					SELECT ID, monster, ftype, won, time
					FROM portalfightlogs
					WHERE player = $pid
					ORDER BY time DESC
					LIMIT 100
				");

				foreach($qry->fetchAll(PDO::FETCH_ASSOC) as $row){
					$key = ((int)$row["ID"] * 10) + 1;
					$ft = (int)$row["ftype"];
					if ($ft !== 6 && $ft !== 7) { $ft = 7; }
					$combats[$key] = [$key, (int)$row["monster"], (int)$row["won"], $ft, (int)$row["time"]];
					$times[$key] = (int)$row["time"];
				}
			}
		}catch(Throwable $e){
			// tablo yoksa/erisilemezse portal kayitlari atlanir, gecmis yine calisir
		}

		// ============================
		// Format output
		// ============================
		arsort($times);
		$format = [];
		foreach($times as $key => $val){
			$combat = $combats[$key];
			$format[] = implode(",", $combat) . ",0";
		}

		return implode(";", $format) . ";";
}

	public function getRealStats() {
		$ret = [];
		$ret["str"] = $this->data["str"];
		$ret["dex"] = $this->data["dex"];
		$ret["intel"] = $this->data["intel"];
		$ret["wit"] = $this->data["wit"];
		$ret["luck"] = $this->data["luck"];
		return $ret;
	}
	public static function addSecondWep($pid, $class) {
		if($class != 4)
			return;
		$weapon = Item::genItem(1000001, 1, $class);
		$weapon['value_silver'] = 0;
		$weapon['item_id'] = 1;
		// No stats
		for($i = 1; $i < 7; $i++)
			$weapon['a'.$i] = 0;
		$GLOBALS['db']->exec('INSERT INTO items(owner, slot, type, item_id, dmg_min, dmg_max, a1, a2, a3, a4, a5, a6, value_silver, value_mush) VALUES('.$pid.', 19, '.join(', ', $weapon).')');
	}
	// By Jack
	public static function getAccountID($name) {
		if($name == null || $name == "")
			return null;
		$db = $GLOBALS["db"];
		$qry = $db->prepare("SELECT ID FROM players WHERE name = ?");
		$qry->execute([$name]);
		if($qry->rowCount() == 0)
			return null;
		$id = $qry->fetch(PDO::FETCH_ASSOC)['ID'];
		return $id;
	}
	// By Jack
	public static function getAccountName($id) {
		if($id == null || $id == "" || $id < 0)
			return null;
		$db = $GLOBALS["db"];
		$qry = $db->prepare("SELECT name FROM players WHERE ID = ?");
		$qry->execute([$id]);
		if($qry->rowCount() == 0)
			return null;
		$name = $qry->fetch(PDO::FETCH_ASSOC)['name'];
		return $name;
	}
	//By Jack
	//Remove silver only return gold
	public static function getGold($gold, $limit) {
		$limit *= 100; // Limit in gold
		if($gold > $limit) {
			$gold = round($gold / 100);
			$gold *= 100;
		}	
		return $gold;
	}
	public function getDungeonResponse() {
		$ret = [];
		$ret[] = 'dungeonprogresslight(30):'.$this->getDungeonsLevel();
		$ret[] = 'dungeonprogressshadow(30):'.$this->getDungeonsLevel(true);
		$d_enemies = $this->dungeonEnemies();
		$ret[] = 'dungeonenemieslight('.$d_enemies['count'].'):'.$d_enemies['data'];
		$c_enemies = $this->currentDungeonEnemies();
		$ret[] = 'currentdungeonenemieslight('.$c_enemies['count'].'):'.$c_enemies['data'];
		$d_enemies = $this->dungeonEnemies(true);
		$ret[] = 'dungeonenemiesshadow('.$d_enemies['count'].'):'.$d_enemies['data'];
		$c_enemies = $this->currentDungeonEnemies(true);
		$ret[] = 'currentdungeonenemiesshadow('.$c_enemies['count'].'):'.$c_enemies['data'];
		$ret[] = 'portalprogress(3):'.$this->portalProgress();
		return join('&', $ret);
	}
	public function getDungeonsLevel($shadow = false) {
		global $db;
		$ret = array_fill(0, 30, 0);
		$qry = $db->query('SELECT lightdungeons, shadowdungeons, twister, tower, portal, idols, lvl FROM players WHERE ID = '.$this->data['ID']);
		$dungeon = $qry->fetch(PDO::FETCH_ASSOC);
		$dungeonLight = json_decode($dungeon['lightdungeons'], true);
		$dungeonShadow = json_decode($dungeon['shadowdungeons'], true);
		$specialStates = $this->getSanitizedSpecialDungeonStates($dungeon, is_array($dungeonLight) ? $dungeonLight : []);
		$ret[0] = ($shadow) ? $dungeonShadow[1] : $dungeonLight[1]; # 1. Desecrated catacombs
		$ret[1] = ($shadow) ? $dungeonShadow[2] : $dungeonLight[2]; # 2. The mines of gloria
		$ret[2] = ($shadow) ? $dungeonShadow[3] : $dungeonLight[3]; # 3. The ruins of gnark
		$ret[3] = ($shadow) ? $dungeonShadow[4] : $dungeonLight[4]; # 4. The cutthroat grotto
		$ret[4] = ($shadow) ? $dungeonShadow[5] : $dungeonLight[5]; # 5. The emerald scale altar
		$ret[5] = ($shadow) ? $dungeonShadow[6] : $dungeonLight[6]; # 6. The toxic tree
		$ret[6] = ($shadow) ? $dungeonShadow[7] : $dungeonLight[7]; # 7. The magma stream
		$ret[7] = ($shadow) ? $dungeonShadow[8] : $dungeonLight[8]; # 8. The frost blood temple
		$ret[8] = ($shadow) ? $dungeonShadow[9] : $dungeonLight[9]; # 9. The pyramids of madness
		$ret[9] = ($shadow) ? $dungeonShadow[10] : $dungeonLight[10]; # 10. Black skull fortress
		$ret[10] = ($shadow) ? $dungeonShadow[11] : $dungeonLight[11]; # 11. Circus of terror
		$ret[11] = ($shadow) ? $dungeonShadow[12] : $dungeonLight[12]; # 12. Hell
		$ret[12] = ($shadow) ? $dungeonShadow[15] : $dungeonLight[15]; # 15. 13th floor
		$ret[13] = ($shadow) ? $dungeonShadow[19] : $dungeonLight[19]; # 19. Easteros
		$ret[14] = ($shadow) ? $specialStates['twister'] : $specialStates['tower']; # Twister | Tower
		$ret[15] = ($shadow) ? $dungeonShadow[17] : $dungeonLight[17]; # 17. Time-honored school of magic
		$ret[16] = ($shadow) ? $dungeonShadow[18] : $dungeonLight[18]; # 18. Hemorridor
		$ret[17] = ($shadow) ? $specialStates['idols'] : $dungeon['portal']; # Continous loop of idols / Portal
		$ret[18] = ($shadow) ? $dungeonShadow[24] : $dungeonLight[24]; # Nordic gods
		$ret[19] = ($shadow) ? $dungeonShadow[27] : $dungeonLight[27]; # Mount olympus
		$ret[20] = ($shadow) ? $dungeonShadow[21] : $dungeonLight[21]; # Tavern of the dark doppelgangers
		$ret[21] = ($shadow) ? $dungeonShadow[13] : $dungeonLight[13]; # Dragon's hoard
		$ret[22] = ($shadow) ? $dungeonShadow[14] : $dungeonLight[14]; # House of horrors
		$ret[23] = ($shadow) ? $dungeonShadow[16] : $dungeonLight[16]; # The 3rd league of superheroses
		$ret[24] = ($shadow) ? $dungeonShadow[20] : $dungeonLight[20]; # Dojo of childhood heroes
		$ret[25] = ($shadow) ? $dungeonShadow[28] : $dungeonLight[28]; # Monster grotto
		$ret[26] = ($shadow) ? $dungeonShadow[22] : $dungeonLight[22]; # City of intrigues
		$ret[27] = ($shadow) ? $dungeonShadow[23] : $dungeonLight[23]; # School of magic express
		$ret[28] = ($shadow) ? $dungeonShadow[25] : $dungeonLight[25]; # Ash mountain
		$ret[29] = ($shadow) ? $dungeonShadow[26] : $dungeonLight[26]; # Playa HQ
		return join('/', $ret);
	}
	public function dungeonEnemies($shadow = false) {
		global $db;
		$qry = $db->query('SELECT lightdungeons, shadowdungeons, twister, tower, portal, idols, lvl FROM players WHERE ID = '.$this->data['ID']);
		$dungeon = $qry->fetch(PDO::FETCH_ASSOC);
		$dungeonLight = json_decode($dungeon['lightdungeons'], true);
		$dungeonShadow = json_decode($dungeon['shadowdungeons'], true);
		$specialStates = $this->getSanitizedSpecialDungeonStates($dungeon, is_array($dungeonLight) ? $dungeonLight : []);
		$response = ['count' => 0, 'data' => []];
		# Light | Shadow dungeons
		for ($i = 1; $i <= 30; $i++) 
		{
			$dungeonFloor = Misc::dungNumber($i);
			$dungeonLvl = ($shadow) ? $dungeonShadow[$dungeonFloor] : $dungeonLight[$dungeonFloor];
			if ($dungeonLvl < 0) continue;
			for ($m = 0; $m < 5; $m++)
			{
				$dungeonLvlSlider = $dungeonLvl + ($m - 1);				
				$monsterCls = ($shadow) ? Monster::getShadowMonster($dungeonFloor, $dungeonLvlSlider) : Monster::getDungeonMonster($dungeonFloor, $dungeonLvlSlider);
				if ($monsterCls === null) continue;
				if ($monsterCls->ID == -1) 
				{
					$monsterCls = clone($this);
					$monsterCls->ID = -1;
				}
				$response['data'][] = ($monsterCls->ID == -1) ? -1 : abs($monsterCls->ID);
				$d = $i;
				if($i == 15) $d = 13;
				if($i == 18) $d = 17;
				if($i == 15 && !$shadow) $d = 2;
				$response['data'][] = $d;
				$response['data'][] = (($shadow) || (!$shadow && ($dungeonLvlSlider == 5 || $dungeonLvlSlider == 10))) ? 2 : 0;
				$response['count']++;
			}
		}
		# Tower
		if (!$shadow)
		{
			if($specialStates['tower'] >= 0) 
			{
				for($m = 0; $m < 5; $m++) 
				{
					$dungeonLvl = $m;
					if($specialStates['tower'] == 1) $dungeonLvl -= 1;
					if($specialStates['tower'] >= 2) $dungeonLvl -= 2;
					$monsterCls = Monster::getTowerMonster($specialStates['tower'] + $dungeonLvl);
					if ($monsterCls === null) continue;
					$response['data'][] = abs($monsterCls->ID);
					$response['data'][] = 15;
					$response['data'][] = 2;
					$response['count']++;
				}
			}
		}
		# Twister
		if($shadow) 
		{
			if($specialStates['twister'] >= 0) 
			{
				for($m = 0; $m < 5; $m++) 
				{
					$dungeonLvl = $m;
					if($specialStates['twister'] == 0) $dungeonLvl += 1;
					if($specialStates['twister'] == 1) $dungeonLvl += 0;
					if($specialStates['twister'] >= 2) $dungeonLvl -= 1;
					$monsterCls = Monster::getTwisterMonster($specialStates['twister'] + $dungeonLvl);
					if ($monsterCls === null) continue;
					$response['data'][] = abs($monsterCls->ID);
					$response['data'][] = 15;
					$response['data'][] = 0;
					$response['count']++;
				}
			}
		}
		# Portal
		if(!$shadow) 
		{
			for($m = 0; $m < 5; $m++) 
			{
				$dungeonLvl = $m;
				if($dungeon['portal'] == 0) $dungeonLvl += 1;
				if($dungeon['portal'] == 1) $dungeonLvl += 0;
				if($dungeon['portal'] >= 2) $dungeonLvl -= 1;
				$monsterCls = Monster::getPortalMonster($dungeon['portal'] + $dungeonLvl);
				if ($monsterCls === null) continue;
				$response['data'][] = abs($monsterCls->ID);
				$response['data'][] = 18;
				$response['data'][] = 0;
			}
		}
		# Idols
		if ($shadow)
		{
			if($specialStates['idols'] >= 0) 
			{
				for($m = 0; $m < 5; $m++) 
				{
					$dungeonLvl = $m;
					if($specialStates['idols'] == 0) $dungeonLvl += 1;
					if($specialStates['idols'] == 1) $dungeonLvl += 0;
					if($specialStates['idols'] >= 2) $dungeonLvl -= 1;
					$monsterCls = Monster::getLoopMonsters($specialStates['idols'] + $dungeonLvl);
					if ($monsterCls === null) continue;
					$response['data'][] = abs($monsterCls->ID);
					$response['data'][] = 18;
					$response['data'][] = 2;
					$response['count']++;
				}
			}
		}
		$response['data'] = join('/', $response['data']);
		return $response;
	}
	public function currentDungeonEnemies($shadow = false) {
		global $db;
		$qry = $db->query('SELECT lightdungeons, shadowdungeons, twister, tower, portal, idols, lvl FROM players WHERE ID = '.$this->data['ID']);
		$dungeon = $qry->fetch(PDO::FETCH_ASSOC);
		$dungeonLight = json_decode($dungeon['lightdungeons'], true);
		$dungeonShadow = json_decode($dungeon['shadowdungeons'], true);
		$specialStates = $this->getSanitizedSpecialDungeonStates($dungeon, is_array($dungeonLight) ? $dungeonLight : []);
		$response = ['count' => 0, 'data' => []];
		# Light | Shadow dungeons
		for ($i = 1; $i <= 30; $i++)
		{
			$dungeonFloor = Misc::dungNumber($i);
			$dungeonLvl = ($shadow) ? $dungeonShadow[$dungeonFloor] : $dungeonLight[$dungeonFloor];
			if ($dungeonLvl < 0) continue;
			// Pyramid of Madness ends with the player's mirror image. Unlike regular
			// dungeon enemies it intentionally has no entity-table row, so expose the
			// same mirror sentinel that the battle handler uses for its tenth stage.
			if (!$shadow && $dungeonFloor === 9 && $dungeonLvl === 9) {
				$monsterCls = clone($this);
				$monsterCls->ID = -1;
			} else {
				$monsterCls = ($shadow)
					? Monster::getShadowMonster($dungeonFloor, $dungeonLvl + 1)
					: Monster::getDungeonMonster($dungeonFloor, $dungeonLvl + 1);
			}
			if($monsterCls == null) continue;
			if($monsterCls->ID == -1) 
			{
				$monsterCls = clone($this);
				$monsterCls->ID = -1;
			}
			$response['data'][] = ($monsterCls->ID == -1) ? -1 : abs($monsterCls->ID);
			if(!$shadow) {
				$response['data'][] = (($i == 15 && $dungeonLight[2] >= 10) ? 2 : ($i == 18 ? 17 : $i));
			} else {
				$response['data'][] = $i;
			}
			$response['data'][] = $monsterCls->lvl;
			$response['data'][] = $monsterCls->class;
			$response['data'][] = 0;
			$response['count']++;
		}
		if($shadow) {
			$monsterCls = ($specialStates['twister'] >= 0) ? Monster::getTwisterMonster($specialStates['twister'] + 1) : null;
			if ($monsterCls !== null) {
				$response['data'][] = abs($monsterCls->ID);
				$response['data'][] = 15;
				$response['data'][] = $monsterCls->lvl;
				$response['data'][] = $monsterCls->class;
				$response['data'][] = 0;
				$response['count']++;
			}
		}
		if (!$shadow) {
			$monsterCls = ($specialStates['tower'] >= 0) ? Monster::getTowerMonster($specialStates['tower']) : null;
			if ($monsterCls !== null) {
				$response['data'][] = abs($monsterCls->ID);
				$response['data'][] = 15;
				$response['data'][] = $monsterCls->lvl;
				$response['data'][] = $monsterCls->class;
				$response['data'][] = 0;
				$response['count']++;
			}
		}
		if ($shadow) {
			$monsterCls = ($specialStates['idols'] >= 0) ? Monster::getLoopMonsters($specialStates['idols'] + 1) : null;
			if ($monsterCls !== null) {
				$response['data'][] = abs($monsterCls->ID);
				$response['data'][] = 18;
				$response['data'][] = $monsterCls->lvl;
				$response['data'][] = $monsterCls->class;
				$response['data'][] = 0;
				$response['count']++;
			}
		}
		if (!$shadow) {
			$lvl = min($dungeon['portal'] + 1, 50);
			$monsterCls = Monster::getPortalMonster($lvl);
			if ($monsterCls !== null) {
				$response['data'][] = abs($monsterCls->ID);
				$response['data'][] = 18;
				$response['data'][] = $monsterCls->lvl;
				$response['data'][] = $monsterCls->class;
				$response['data'][] = 0;
				$response['count']++;
			}
		}
		$response['data'] = join('/', $response['data']);
		return $response;
	}
	public function portalProgress() {
		global $db;
		$qry = $db->query('SELECT portal, portal_hp, portal_time FROM players WHERE ID = '.$this->data['ID']);
		$dungeon = $qry->fetch(PDO::FETCH_ASSOC);
		$lvl = ($dungeon['portal'] + 1 > 50) ? 50 : $dungeon['portal'] + 1;
		$monster = Monster::getPortalMonster($lvl);
		$ret[] = $dungeon['portal'];
		$ret[] = intval(($dungeon['portal_hp'] / $monster->hp) * 100);
		// Cooldown logic: 23h (82800s)
		$isLocked = ($GLOBALS["CURRTIME"] < $dungeon['portal_time'] + 82800);
		$p_day_indicator = $isLocked ? date('z', $GLOBALS["CURRTIME"] + 86400) : date('z', $GLOBALS["CURRTIME"]);
		$ret[] = $p_day_indicator;
		return join('/', $ret);
	}

	public function checkPendingAchievements() {
		// Returns list of achievement IDs that are ready to show animation
		// IMPORTANT: Only process ONE achievement per call to ensure each gets animated separately
		if (!$this->achievments) return [];
		
		$pending = [];
		for ($i = 0; $i < 208; $i++) {
			// Achievement value of -2 means "pending animation"
			if (isset($this->achievments->data[$i]) && $this->achievments->data[$i] === "-2") {
				$pending[] = $i;
				// Set to "y" after triggering animation
				$this->achievments->data[$i] = "y";
				error_log("ACHIEVEMENT ANIMATION: Processing pending achievement $i for player " . $this->data['ID']);
				
				// ONLY process ONE achievement per call!
				// This ensures each achievement gets its own animation
				break;
			}
		}
		
		// Save updated achievement data
		if (count($pending) > 0) {
			$newData = implode("/", $this->achievments->data);
			$stmt = $GLOBALS['db']->prepare("UPDATE players SET achiData = ? WHERE ID = ?");
			$stmt->execute([$newData, $this->data['ID']]);
			error_log("ACHIEVEMENT ANIMATION: Saved achievement data after processing ID " . $pending[0]);
		}
		
		return $pending;
	}

	public function handleContextualUpdates($checkDungeons = false) {
		$ret = [];
		
		// 0. DO Ticks (Arena Manager)
		$merchant_items_raw = isset($this->data['arena_merchant_items']) ? (string)$this->data['arena_merchant_items'] : "0:0,0:0,0:0";
		$merchant_parts = explode(',', $merchant_items_raw);
		$merchant_parsed = [];
		for ($i = 0; $i < 3; $i++) {
			$pair = isset($merchant_parts[$i]) ? explode(':', $merchant_parts[$i]) : [0, 0];
			$merchant_parsed[$i] = [(int)($pair[0] ?? 0), (int)($pair[1] ?? 0)];
		}
		$merchant_empty = ($merchant_items_raw == "0:0,0:0,0:0" || $merchant_items_raw == "0,0,0,0,0,0" || $merchant_items_raw == "0,0,0" || $merchant_items_raw == "");
		$merchant_invalid = ($merchant_parsed[0][0] == 0 && $merchant_parsed[1][0] == 0 && $merchant_parsed[2][0] == 0);
		
		// If merchant is empty, we MUST call getIdleSave to generate items
		if ($this->tickArenaManager() || $merchant_empty || $merchant_invalid) {
			$ret[] = "&idle.idlesave:" . $this->getIdleSave();
		}

		// 1. Zuerst prüfen, ob neue Achievementsbedingungen erfüllt sind (setzt -2)
		$changed = $this->checkAchievements();
		
		// 2. Dann Animationen verarbeiten (setzt -2 auf y und gibt IDs zurück)
	// Album/Scrapbook ist freigeschaltet sobald album >= 0 (siehe Player::hasAlbum())
	$hasAlbum = $this->hasAlbum();
	$pending = [];
	if ($hasAlbum) {
			$pending = $this->checkPendingAchievements();
			foreach ($pending as $achId) {
				// ID + 1 da Client 1-basiert ist (Achievement 038 ist Index 37)
				$ret[] = "newachievement:" . ($achId + 1);
			}
		}

		// 3. Andere Unlocks prüfen
		// Safe Unlocks (Album, etc.) immer prüfen!
		// Dungeons nur, wenn $checkDungeons = true
		$unlockSignal = $this->unlockFeature($checkDungeons); 
		
		// Collect ALL unlock signals
		$allUnlockSignals = [];
		if (!empty($this->contextualResponseBuffer)) {
			foreach ($this->contextualResponseBuffer as $bufferedPacket) {
				$bufferedPacket = (string)$bufferedPacket;
				if (strncmp($bufferedPacket, 'unlockfeature:', 14) === 0) {
					$filteredSignal = self::filterUnlockFeatureSignalForPlayer((int)$this->data['ID'], substr($bufferedPacket, 14));
					if ($filteredSignal !== '') {
						$allUnlockSignals[] = 'unlockfeature:' . $filteredSignal;
					}
					continue;
				}

				$allUnlockSignals[] = $bufferedPacket;
			}
			$this->contextualResponseBuffer = [];
		}
		if ($unlockSignal) {
			$unlockSignal = self::filterUnlockFeatureSignalForPlayer((int)$this->data['ID'], $unlockSignal);
			if ($unlockSignal !== '') {
				$allUnlockSignals[] = 'unlockfeature:' . $unlockSignal;
			}
		}
		/* Multiple producers can discover the same pending animation during one
		   request (for example level-up + quest reward). WebGL must receive that
		   ACK prompt once, otherwise one physical egg/shard is animated twice. */
		$allUnlockSignals = array_values(array_unique($allUnlockSignals));

		// 4. Wenn sich irgendetwas geändert hat (neu erkannt oder animiert), Liste senden
		if ($changed || !empty($pending) || !empty($allUnlockSignals)) {
			$achievements = $this->achievments->getText();
			$ret[] = "achievement(208):" . implode("/", $achievements);
			
			// UnlockFeature am Ende anhängen
			foreach($allUnlockSignals as $sig) {
				$ret[] = $sig;
			}
		}
		
		return $ret;
	}


	public function checkAchievements() {
		if (!$this->achievments) {
			error_log("ACHIEVEMENT ERROR: achievments object is null for player " . $this->data['ID']);
			return false;
		}

		$changed = false;
		$playerId = (int)$this->data['ID'];
		error_log("ACHIEVEMENT DEBUG: Starting checkAchievements for player " . $playerId . " (Level: " . (int)$this->data['lvl'] . ")");

		$setPending = function(int $index, string $label = '') use (&$changed, $playerId) {
			$current = $this->achievments->data[$index] ?? "n";
			if ($current === "y" || $current === "-2") {
				return;
			}
			$this->achievments->data[$index] = "-2";
			$changed = true;
			$extra = $label !== '' ? " ($label)" : '';
			error_log("ACHIEVEMENT DEBUG: Set achievement $index$extra to pending for player " . $playerId);
		};

		$setProgress = function(int $achIndex, int $value) use (&$changed) {
			$slot = 103 + $achIndex;
			$value = max(0, $value);
			if (!isset($this->achievments->data[$slot]) || (int)$this->achievments->data[$slot] !== $value) {
				$this->achievments->data[$slot] = $value;
				$changed = true;
			}
		};

		$decodeLegacyMeta = function($raw): array {
			if (!is_string($raw) || strpos($raw, 'm:') !== 0) return [];
			$payload = substr($raw, 2);
			if ($payload === '') return [];
			$payload = strtr($payload, '-_', '+/');
			$padLen = strlen($payload) % 4;
			if ($padLen !== 0) {
				$payload = str_pad($payload, strlen($payload) + (4 - $padLen), '=', STR_PAD_RIGHT);
			}
			$json = base64_decode($payload, true);
			if ($json === false) return [];
			$meta = json_decode($json, true);
			return is_array($meta) ? $meta : [];
		};

		$decodeMetaJson = function($raw): array {
			if (!is_string($raw) || trim($raw) === '') return [];
			$meta = json_decode($raw, true);
			return is_array($meta) ? $meta : [];
		};

		$encodeMetaJson = function(array $meta): string {
			$json = json_encode($meta, JSON_UNESCAPED_SLASHES);
			return is_string($json) ? $json : '';
		};

		$meta = $decodeMetaJson((string)($this->data['achi_meta'] ?? ''));
		$metaFromLegacy = false;
		if (empty($meta)) {
			$meta = $decodeLegacyMeta((string)($this->achievments->data[207] ?? ''));
			$metaFromLegacy = !empty($meta);
		}
		if (isset($this->achievments->data[207]) && is_string($this->achievments->data[207]) && strpos($this->achievments->data[207], 'm:') === 0) {
			$this->achievments->data[207] = 0;
			$changed = true;
		}
		$metaChanged = $metaFromLegacy;
		$getMetaInt = function(string $key, int $default = 0) use (&$meta): int {
			return isset($meta[$key]) ? (int)$meta[$key] : $default;
		};
		$setMetaInt = function(string $key, int $value) use (&$meta, &$metaChanged) {
			$value = (int)$value;
			if (!isset($meta[$key]) || (int)$meta[$key] !== $value) {
				$meta[$key] = $value;
				$metaChanged = true;
			}
		};

		$normalizeBigInt = function($value): string {
			if (is_int($value)) return (string)max(0, $value);
			$raw = trim((string)$value);
			if ($raw === '') return '0';
			if (preg_match('/^(\d+)[eE]\+?(\d{1,3})$/', $raw, $m)) {
				$base = ltrim($m[1], '0');
				if ($base === '') return '0';
				$exp = (int)$m[2];
				return $base . str_repeat('0', $exp);
			}
			if (!preg_match('/^\d+$/', $raw)) return '0';
			$raw = ltrim($raw, '0');
			return ($raw === '') ? '0' : $raw;
		};

		$bigIntGte = function($left, $right) use ($normalizeBigInt): bool {
			$a = $normalizeBigInt($left);
			$b = $normalizeBigInt($right);
			$la = strlen($a);
			$lb = strlen($b);
			if ($la !== $lb) return $la > $lb;
			return strcmp($a, $b) >= 0;
		};

		$isLegendaryItem = function($item): bool {
			if (!($item instanceof Item)) return false;
			$type = (int)($item->type ?? 0);
			if ($type < 1 || $type > 10) return false;
			$pic = (int)($item->id ?? 0);
			return $pic >= 100 && $pic <= 107;
		};

		$isEpicOrBetter = function($item) use ($isLegendaryItem): bool {
			if (!($item instanceof Item)) return false;
			if ($isLegendaryItem($item)) return true;
			if (!empty($item->isEpic)) return true;
			return (int)($item->id ?? 0) >= 50;
		};

		$hasGem = function($item): bool {
			if (!($item instanceof Item)) return false;
			return !empty($item->gemSlot) && (int)($item->gem['val'] ?? 0) > 0;
		};

		$isAllStatGem = function($item) use ($hasGem): bool {
			if (!$hasGem($item)) return false;
			$gemType = (int)($item->gem['type'] ?? 0);
			return ($gemType > 1) && ((($gemType + 1) % 10) === 6);
		};

		$hasEnchant = function($item): bool {
			if (!($item instanceof Item)) return false;
			if (!empty($item->enchanted)) return true;
			return (int)($item->enchant['type'] ?? 0) > 0;
		};

		$equipItems = [];
		foreach (($this->equip ?? []) as $item) {
			if ($item instanceof Item && (int)$item->type >= 1 && (int)$item->type <= 10) {
				$equipItems[] = $item;
			}
		}
		$hasMeaningfulEquip = count($equipItems) >= 8;

		$armorItems = [];
		foreach ($equipItems as $item) {
			$type = (int)$item->type;
			if ($type >= 3 && $type <= 7) {
				$armorItems[] = $item;
			}
		}

		$allEquipEpicOrBetter = $hasMeaningfulEquip;
		$allEquipAllStatGemmed = $hasMeaningfulEquip;
		$allEquipEnchanted = $hasMeaningfulEquip;
		foreach ($equipItems as $item) {
			if (!$isEpicOrBetter($item)) $allEquipEpicOrBetter = false;
			if (!$isAllStatGem($item)) $allEquipAllStatGemmed = false;
			if (!$hasEnchant($item)) $allEquipEnchanted = false;
		}

		$allArmorGemmed = count($armorItems) >= 5;
		foreach ($armorItems as $item) {
			if (!$hasGem($item)) {
				$allArmorGemmed = false;
				break;
			}
		}

		$ownedItems = [];
		foreach ([$this->equip ?? [], $this->backpack ?? [], $this->fortressBackpack ?? []] as $bucket) {
			foreach ($bucket as $item) {
				if ($item instanceof Item) {
					$ownedItems[] = $item;
				}
			}
		}
		foreach (($this->copycatEquip ?? []) as $ccBucket) {
			if (!is_array($ccBucket)) continue;
			foreach ($ccBucket as $item) {
				if ($item instanceof Item) {
					$ownedItems[] = $item;
				}
			}
		}

		$legendaryOwnedCount = 0;
		foreach ($ownedItems as $item) {
			if ($isLegendaryItem($item)) {
				$legendaryOwnedCount++;
			}
		}
		$hasLegendaryOwned = $legendaryOwnedCount > 0;

		$legendaryAlbumCount = 0;
		$albumRaw = (string)($this->data['album_data'] ?? '');
		$albumBits = [];
		if ($albumRaw !== '') {
			$albumRawStd = strtr($albumRaw, '-_', '+/');
			$padLen = strlen($albumRawStd) % 4;
			if ($padLen !== 0) {
				$albumRawStd = str_pad($albumRawStd, strlen($albumRawStd) + (4 - $padLen), '=', STR_PAD_RIGHT);
			}
			$decodedAlbum = base64_decode($albumRawStd, true);
			if ($decodedAlbum !== false) {
				$albumBytes = unpack('C*', $decodedAlbum);
				if (is_array($albumBytes)) {
					foreach ($albumBytes as $byte) {
						for ($bit = 7; $bit >= 0; $bit--) {
							$albumBits[] = ((($byte >> $bit) & 1) === 1);
						}
					}
				}
			}
		}
		if (!empty($albumBits)) {
			$legendaryPicsByType = [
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
			];

			$albumLegendaryIndex = function(int $type, int $id, int $forClass): int {
				$index = -1;
				if ($forClass === 0) {
					switch ($type) {
						case 8: $index = 1010; break;
						case 9: $index = 1210; break;
						case 10: $index = 1324; break;
					}
				} else if ($forClass === 1) {
					switch ($type) {
						case 1: $index = 1364; break;
						case 2: $index = 1704; break;
						case 3: $index = 1844; break;
						case 4: $index = 1984; break;
						case 5: $index = 2124; break;
						case 6: $index = 2264; break;
						case 7: $index = 2404; break;
					}
				} else {
					switch ($type) {
						case 1: $index = 2544; break;
						case 3: $index = 2684; break;
						case 4: $index = 2824; break;
						case 5: $index = 2964; break;
						case 6: $index = 3104; break;
						case 7: $index = 3244; break;
					}
				}
				if ($index < 0) return -1;
				if ($forClass > 0) {
					$index += 100;
					if ($forClass === 1 && $type === 1) {
						$index += 200;
					}
				}
				if ($forClass === 3) {
					$index += 840;
				}
				return $index + ($id - 50);
			};

			$legendaryIndices = [];
			foreach ($legendaryPicsByType as $type => $pics) {
				$classCandidates = [];
				if ($type >= 8) {
					$classCandidates = [0];
				} else if ($type === 2) {
					$classCandidates = [1];
				} else {
					$classCandidates = [1, 2, 3, 4, 5, 6, 7, 8, 9];
				}
				foreach ($classCandidates as $forClass) {
					foreach ($pics as $pic) {
						$idx = $albumLegendaryIndex((int)$type, (int)$pic, (int)$forClass);
						if ($idx >= 0) {
							$legendaryIndices[$idx] = true;
						}
					}
				}
			}
			foreach (array_keys($legendaryIndices) as $idx) {
				if (!empty($albumBits[$idx])) {
					$legendaryAlbumCount++;
				}
			}
		}

		$copycatEpicReady = false;
		foreach (($this->copycatEquip ?? []) as $ccBucket) {
			if (!is_array($ccBucket)) continue;
			$ccItems = [];
			foreach ($ccBucket as $item) {
				if ($item instanceof Item && (int)$item->type >= 1 && (int)$item->type <= 10) {
					$ccItems[] = $item;
				}
			}
			if (count($ccItems) < 8) continue;
			$allEpic = true;
			foreach ($ccItems as $item) {
				if (!$isEpicOrBetter($item)) {
					$allEpic = false;
					break;
				}
			}
			if ($allEpic) {
				$copycatEpicReady = true;
				break;
			}
		}

		$petsRaw = (string)($this->data['pets'] ?? '');
		$petLevels = $petsRaw === '' ? [] : array_map('intval', explode('/', $petsRaw));
		if (count($petLevels) < 100) {
			$petLevels = array_pad($petLevels, 100, 0);
		}
		$unlockedPetCount = 0;
		$maxPetLevel = 0;
		foreach ($petLevels as $lvl) {
			if ($lvl > 0) $unlockedPetCount++;
			if ($lvl > $maxPetLevel) $maxPetLevel = $lvl;
		}

		$petsFedToday = 0;
		$today = Misc::getNow();
		$fedData = json_decode((string)($this->data['petsFed'] ?? ''), true);
		if (is_array($fedData)) {
			foreach ($fedData as $row) {
				if (!is_array($row) || !isset($row[0], $row[1])) continue;
				$count = max(0, (int)$row[0]);
				$day = (int)$row[1];
				if ($day === $today) {
					$petsFedToday += $count;
				}
			}
		}

		$shadowProgress = json_decode((string)($this->data['shadowdungeons'] ?? ''), true);
		$shadowFirstDungeon = -1;
		if (is_array($shadowProgress)) {
			$shadowFirstDungeon = (int)($shadowProgress[1] ?? -1);
		}
		$lightProgress = json_decode((string)($this->data['lightdungeons'] ?? ''), true);
		if (!is_array($lightProgress)) {
			$lightProgress = [];
		}
		if (!is_array($shadowProgress)) {
			$shadowProgress = [];
		}
		if (count($lightProgress) < 29) {
			$lightProgress = array_pad($lightProgress, 29, -1);
		}
		if (count($shadowProgress) < 29) {
			$shadowProgress = array_pad($shadowProgress, 29, -1);
		}
		$dungeonAt = function(array $progress, int $index): int {
			return isset($progress[$index]) ? (int)$progress[$index] : -1;
		};

		$uwData = [];
		$uwQry = $GLOBALS['db']->prepare("SELECT * FROM underworld WHERE owner = ?");
		if ($uwQry->execute([(int)$this->data['ID']])) {
			$tmpUw = $uwQry->fetch(PDO::FETCH_ASSOC);
			if (is_array($tmpUw)) {
				$uwData = $tmpUw;
			}
		}
		$uwGet = function(string $key) use (&$uwData): int {
			return isset($uwData[$key]) ? (int)$uwData[$key] : 0;
		};
		$uwAllAtLeast = function(int $min) use ($uwGet): bool {
			$keys = ['heart', 'gate', 'torture', 'keeper', 'extractor', 'goblin', 'gladiator', 'troll', 'gold', 'time'];
			foreach ($keys as $k) {
				if ($uwGet($k) < $min) {
					return false;
				}
			}
			return true;
		};

		$guildHonor = 0;
		$guildId = (int)($this->data['guild'] ?? 0);
		if ($guildId > 0) {
			$guildQry = $GLOBALS['db']->prepare("SELECT honor FROM guilds WHERE ID = ?");
			if ($guildQry->execute([$guildId])) {
				$guildHonor = (int)$guildQry->fetchColumn();
			}
		}

		$fortHonor = max((int)($this->data['forthonor'] ?? 0), (int)($this->fortress['forthonor'] ?? 0));
		$petHonor = (int)($this->data['pethonor'] ?? 0);
		$albumCount = (int)($this->data['album'] ?? -1);
		$spentMushGuild = (int)($this->data['spent_mush_guild'] ?? 0);
		$luckyCoinCurrent = (int)($this->data['luckycoin'] ?? 0);
		$wheelCounts = (int)($this->data['wheelcounts'] ?? 0);
		$arenaRuneRaw = $normalizeBigInt($this->data['arena_rune'] ?? 0);

		$blacksmithParts = array_map('intval', explode('/', (string)($this->data['blacksmith'] ?? '0/0/0/0')));
		$arcaneSplinters = (int)($blacksmithParts[1] ?? 0);

		$anyItemUpgraded10 = false;
		foreach ($ownedItems as $item) {
			if ((int)($item->upgrades ?? 0) >= 10) {
				$anyItemUpgraded10 = true;
				break;
			}
		}

		// Legacy compatibility block:
		// Keep all achievement checks from the source project (Desktop/sfgame) active.
		if ((int)($this->data['questsdone'] ?? 0) >= 21) {
			$setPending(0, "legacy_quests_done_21");
		}

		$fortress15 = true;
		$fortress20 = true;
		$req15 = [15, 15, 15, 15, 15, 15, 15, 15, 15, 15, 15, 15];
		$req20 = [20, 15, 20, 20, 20, 20, 15, 15, 15, 15, 20, 20];
		for ($i = 0; $i <= 11; $i++) {
			$lvl = (int)($this->data['b'.$i] ?? 0);
			if ($lvl < $req15[$i]) $fortress15 = false;
			if ($lvl < $req20[$i]) $fortress20 = false;
		}
		if ($fortress15) $setPending(1, "legacy_fortress_all_15");
		if ($fortress20) $setPending(2, "legacy_fortress_template_20");

		if ((int)($this->data['fortresswon'] ?? 0) >= 100) $setPending(3, "legacy_fortress_won_100");
		if ((int)($this->data['tower'] ?? -1) >= 100) $setPending(4, "legacy_tower_100");
		if ($dungeonAt($lightProgress, 22) >= 10) $setPending(5, "legacy_light_22_10");
		if ((int)($this->data['portal'] ?? 0) >= 50) $setPending(6, "legacy_portal_50");
		if ($dungeonAt($shadowProgress, 22) >= 10) $setPending(7, "legacy_shadow_22_10");
		if ((int)($this->data['twister'] ?? -1) >= 1000) $setPending(8, "legacy_twister_1000");
		if ((int)($this->data['donatemush'] ?? 0) >= 1) $setPending(9, "legacy_donate_mush_1");
		if (max((int)($this->data['mushfound'] ?? 0), (int)($this->data['mushrooms_found'] ?? 0)) >= 100) $setPending(10, "legacy_mush_found_100");
		if ((int)($this->data['gamblewon'] ?? 0) >= 3) $setPending(11, "legacy_gamble_won_3");
		if ((int)($this->data['arena_xp'] ?? 0) >= 10) $setPending(13, "legacy_arena_xp_10");

		if ((int)($this->data['pets'] ?? '') !== 0 && trim((string)($this->data['pets'] ?? '')) !== '') {
			$petsLegacy = array_map('intval', explode('/', (string)$this->data['pets']));
			$allPetsUnlockedLegacy = !empty($petsLegacy);
			$onePet100Legacy = false;
			foreach ($petsLegacy as $pLvl) {
				if ($pLvl <= 0) $allPetsUnlockedLegacy = false;
				if ($pLvl >= 100) $onePet100Legacy = true;
			}
			if ($allPetsUnlockedLegacy) $setPending(17, "legacy_all_pets_unlocked");
			if ($onePet100Legacy) $setPending(18, "legacy_one_pet_100");
			$setPending(36, "legacy_has_pets");
		}

		if ((int)($this->data['days'] ?? 0) >= 7) $setPending(28, "legacy_days_7");
		if ((int)($this->data['days'] ?? 0) >= 30) $setPending(29, "legacy_days_30");

		$registerTs = strtotime((string)($this->data['register_date'] ?? ''));
		if ((int)($this->data['accountsave'] ?? 0) !== 0 && $registerTs !== false && ((time() - $registerTs) >= 31556926)) {
			$setPending(35, "legacy_account_age_1y");
		}

		if ((int)($this->data['wcaura'] ?? 0) >= 1) $setPending(39, "legacy_wc_aura");
		if ((int)($this->data['workedhours'] ?? 0) >= 24) $setPending(41, "legacy_worked_24h");
		if ((int)($this->data['digitems'] ?? 0) >= 100) $setPending(44, "legacy_dig_items_100");

		$joinGuildTs = strtotime((string)($this->data['join_guild'] ?? ''));
		if ((int)$guildId !== 0 && $joinGuildTs !== false && ((time() - $joinGuildTs) >= 864000)) {
			$setPending(48, "legacy_guild_10_days");
		}

		if ($uwAllAtLeast(15)) $setPending(50, "legacy_uw_all_15");
		if ($uwAllAtLeast(10)) $setPending(51, "legacy_uw_all_10");
		if ($uwAllAtLeast(5)) $setPending(52, "legacy_uw_all_5");
		if ($uwGet('mined_gold') >= 25000000) $setPending(53, "legacy_uw_mined_gold_25m");
		if ($uwGet('mined_soul') >= 25000000) $setPending(54, "legacy_uw_mined_soul_25m");
		if ((int)($this->data['uw_claim_quest'] ?? 0) >= 25) $setPending(59, "legacy_uw_claim_quest_25");
		if ($dungeonAt($shadowProgress, 23) >= 10) $setPending(60, "legacy_shadow_23_10");
		if ($dungeonAt($shadowProgress, 25) >= 10) $setPending(61, "legacy_shadow_25_10");
		if ((int)($this->data['idols'] ?? -1) >= 10) $setPending(62, "legacy_idols_10");
		if ((int)($this->data['claim_dq'] ?? 0) >= 100) $setPending(65, "legacy_claim_dq_100");

		$nowTsLegacy = (int)($GLOBALS['CURRTIME'] ?? time());
		if ((int)date('j', $nowTsLegacy) === 6 && (int)date('n', $nowTsLegacy) === 12) {
			$setPending(66, "legacy_dec_6");
		}
		if ((int)($this->data['wheel'] ?? 0) === 1) $setPending(67, "legacy_wheel_unlocked");
		if (rand(1, 10) === 1) $setPending(68, "legacy_random_69");
		if (rand(1, 10) === 1) $setPending(69, "legacy_random_70");

		if ($dungeonAt($lightProgress, 24) >= 10) $setPending(78, "legacy_light_24_10");
		if ($dungeonAt($shadowProgress, 24) >= 10) $setPending(79, "legacy_shadow_24_10");
		if ($dungeonAt($lightProgress, 27) >= 10) $setPending(80, "legacy_light_27_10");
		if ($dungeonAt($shadowProgress, 27) >= 10) $setPending(81, "legacy_shadow_27_10");
		if ($dungeonAt($lightProgress, 21) >= 10) $setPending(90, "legacy_light_21_10");
		if ($dungeonAt($shadowProgress, 21) >= 10) $setPending(91, "legacy_shadow_21_10");
		if ($dungeonAt($lightProgress, 13) >= 10) $setPending(93, "legacy_light_13_10");
		if ($dungeonAt($shadowProgress, 13) >= 10) $setPending(94, "legacy_shadow_13_10");
		if ($dungeonAt($lightProgress, 14) >= 10) $setPending(95, "legacy_light_14_10");
		if ($dungeonAt($shadowProgress, 14) >= 10) $setPending(96, "legacy_shadow_14_10");
		if ($dungeonAt($lightProgress, 16) >= 10) $setPending(97, "legacy_light_16_10");
		if ($dungeonAt($shadowProgress, 16) >= 10) $setPending(98, "legacy_shadow_16_10");
		if ($dungeonAt($lightProgress, 20) >= 10) $setPending(99, "legacy_light_20_10");
		if ($dungeonAt($shadowProgress, 20) >= 10) $setPending(100, "legacy_shadow_20_10");
		if ($dungeonAt($lightProgress, 28) >= 10) $setPending(101, "legacy_light_28_10");
		if ($dungeonAt($shadowProgress, 28) >= 10) $setPending(102, "legacy_shadow_28_10");

		// Mirror full (user mapping: 40)
		if ((int)($this->data['mirror'] ?? 0) >= 13) {
			$setPending(40, "mirror_full");
		}

		// Pet nest unlocked
		if ((int)($this->data['petnest'] ?? 0) >= 1) {
			$setPending(36, "pet_nest");
		}

		// WC Key (Item ID 20, Type 11)
		$hasKey = false;
		foreach (($this->backpack ?? []) as $item) {
			if ($item instanceof Item && (int)$item->type === 11 && (int)($item->raw['item_id'] ?? 0) === 20) {
				$hasKey = true;
				break;
			}
		}
		if ($hasKey) {
			$setPending(39, "wc_key");
		}

		// Level milestones
		if ((int)$this->data['lvl'] >= 18) $setPending(37, "level_18");
		if ((int)$this->data['lvl'] >= 100) $setPending(21, "level_100");
		if ((int)$this->data['lvl'] >= 200) $setPending(22, "level_200");
		if ((int)$this->data['lvl'] >= 300) $setPending(23, "level_300");
		if ((int)$this->data['lvl'] >= 400) $setPending(24, "level_400");
		if ((int)$this->data['lvl'] >= 500) $setPending(25, "level_500");

		// Wheel 20x
		if ($wheelCounts >= 20) {
			$setPending(20, "wheel_20");
		}

		// 11: hutch/shell-game wins (tracked via req.php gamble actions)
		$hutchWins = max(0, $getMetaInt('hutch_wins', 0));
		$setProgress(11, min(3, $hutchWins));
		if ($hutchWins >= 3) {
			$setPending(11, "hutch_wins_3");
		}

		// 13: win 10 arena fights in one day
		$arenaWinDay = $getMetaInt('arena_win_day', -1);
		$arenaWinsToday = max(0, $getMetaInt('arena_wins_today', 0));
		if ($arenaWinDay !== $today) {
			$arenaWinDay = $today;
			$arenaWinsToday = 0;
			$setMetaInt('arena_win_day', $arenaWinDay);
			$setMetaInt('arena_wins_today', 0);
		}
		$setProgress(13, min(10, $arenaWinsToday));
		if ($arenaWinsToday >= 10) {
			$setPending(13, "arena_wins_10_today");
		}

		// 28/29: login streak (7 / 30 days)
		$streakLastDay = $getMetaInt('streak_last_day', 0);
		$streakDays = max(0, $getMetaInt('streak_days', 0));
		if ($streakLastDay <= 0) {
			$streakLastDay = $today;
			$streakDays = 1;
			$setMetaInt('streak_last_day', $streakLastDay);
			$setMetaInt('streak_days', $streakDays);
		} else if ($today > $streakLastDay) {
			if ($today === ($streakLastDay + 1)) {
				$streakDays++;
			} else {
				$streakDays = 1;
			}
			$streakLastDay = $today;
			$setMetaInt('streak_last_day', $streakLastDay);
			$setMetaInt('streak_days', $streakDays);
		}
		$setProgress(28, min(7, $streakDays));
		$setProgress(29, min(30, $streakDays));
		if ($streakDays >= 7) {
			$setPending(28, "streak_7_days");
		}
		if ($streakDays >= 30) {
			$setPending(29, "streak_30_days");
		}

		// 35: one year account age (tracked from first seen day in achievement meta)
		$firstSeenDay = $getMetaInt('first_seen_day', 0);
		if ($firstSeenDay <= 0) {
			$firstSeenDay = (int)($this->data['newday'] ?? $today);
			if ($firstSeenDay <= 0 || $firstSeenDay > $today) {
				$firstSeenDay = $today;
			}
			$setMetaInt('first_seen_day', $firstSeenDay);
		}
		$accountAgeDays = max(1, ($today - $firstSeenDay) + 1);
		$setProgress(35, min(365, $accountAgeDays));
		if ($accountAgeDays >= 365) {
			$setPending(35, "account_age_1_year");
		}

		// 41: keep the character 24h without armor (continuous)
		$nowTs = (int)($GLOBALS['CURRTIME'] ?? time());
		$hasAnyArmor = count($armorItems) > 0;
		$noArmorStartTs = $getMetaInt('no_armor_start_ts', 0);
		$noArmorSeconds = 0;
		if (!$hasAnyArmor) {
			if ($noArmorStartTs <= 0) {
				$noArmorStartTs = $nowTs;
				$setMetaInt('no_armor_start_ts', $noArmorStartTs);
			}
			$noArmorSeconds = max(0, $nowTs - $noArmorStartTs);
		} else {
			if ($noArmorStartTs !== 0) {
				$setMetaInt('no_armor_start_ts', 0);
			}
		}
		$setProgress(41, min(24, (int)floor($noArmorSeconds / 3600)));
		if ($noArmorSeconds >= 86400) {
			$setPending(41, "no_armor_24h");
		}

		// 44: collect 100 gems from mine (tracked in fortressgemstonefinished)
		$minedGems = max(0, $getMetaInt('mine_gems_collected', 0));
		$setProgress(44, min(100, $minedGems));
		if ($minedGems >= 100) {
			$setPending(44, "mine_gems_100");
		}

		// 48: active in guild for 10 days
		$guildActiveDays = max(0, $getMetaInt('guild_active_days', 0));
		$guildActiveLastDay = $getMetaInt('guild_active_last_day', 0);
		if ($guildId > 0 && $guildActiveLastDay !== $today) {
			$guildActiveDays++;
			$guildActiveLastDay = $today;
			$setMetaInt('guild_active_days', $guildActiveDays);
			$setMetaInt('guild_active_last_day', $guildActiveLastDay);
		}
		$setProgress(48, min(10, $guildActiveDays));
		if ($guildActiveDays >= 10) {
			$setPending(48, "guild_active_10_days");
		}

		// 65: complete 100 daily quests (tracked in playercollectdailyquest)
		$dailyQuestsDone = max(0, $getMetaInt('daily_quests_completed', 0));
		$setProgress(65, min(100, $dailyQuestsDone));
		if ($dailyQuestsDone >= 100) {
			$setPending(65, "daily_quests_100");
		}

		// 82: roll 5 identical symbols in dice game (tracked in rolldice)
		$diceFiveOfKind = $getMetaInt('dice_five_of_kind', 0);
		$setProgress(82, min(1, $diceFiveOfKind));
		if ($diceFiveOfKind >= 1) {
			$setPending(82, "dice_5_same");
		}

		// 12: all equipped slots epic/legendary
		if ($allEquipEpicOrBetter) {
			$setPending(12, "all_equipped_epic_or_better");
		}

		// 14: every worn armor piece has a gem
		if ($allArmorGemmed) {
			$setPending(14, "all_armor_gemmed");
		}

		// 17: all pets unlocked/found
		if ($unlockedPetCount >= 100) {
			$setPending(17, "all_pets_unlocked");
		}

		// 18: at least one pet level 100
		if ($maxPetLevel >= 100) {
			$setPending(18, "pet_level_100");
		}

		// 19: feed pets at least 15x in one day
		if ($petsFedToday >= 15) {
			$setPending(19, "pets_fed_15_today");
		}

		// 22: Found 100 Mushrooms in Adventures (status + progress slot handling)
		$mushFound = max(0, min(100, (int)($this->data['mushrooms_found'] ?? 0)));
		$mushStateIndex = 10;
		$mushProgressIndex = 103 + $mushStateIndex;
		if ($mushFound >= 100) {
			$setPending($mushStateIndex, "mushrooms_found_100");
		} else {
			if (($this->achievments->data[$mushStateIndex] ?? "n") !== "n") {
				$this->achievments->data[$mushStateIndex] = "n";
				$changed = true;
			}
		}
		if (!isset($this->achievments->data[$mushProgressIndex]) || (int)$this->achievments->data[$mushProgressIndex] !== $mushFound) {
			$this->achievments->data[$mushProgressIndex] = $mushFound;
			$changed = true;
		}
		$legacyWrongProgressIndex = $mushProgressIndex + 1;
		if (isset($this->achievments->data[$legacyWrongProgressIndex]) && is_numeric($this->achievments->data[$legacyWrongProgressIndex])) {
			$legacyWrongValue = (int)$this->achievments->data[$legacyWrongProgressIndex];
			if ($legacyWrongValue > 3) {
				$this->achievments->data[$legacyWrongProgressIndex] = 0;
				$changed = true;
			}
		}

		// 16: Mount 25 Mush
		if ((int)($this->data['mount'] ?? 0) === 4) {
			$setPending(16, "mount_25_mush");
		}

		// 26: album at least 90%
		if ($albumCount >= 1820) {
			$setPending(26, "album_90_percent");
		}

		// 27: spend 10 mushrooms on guild skills
		if ($spentMushGuild >= 10) {
			$setPending(27, "spent_10_mush_guild_skills");
		}

		// 30/31/32: honor milestones
		if ($fortHonor >= 5000) $setPending(30, "fortress_honor_5000");
		if ($guildHonor >= 5000) $setPending(31, "guild_honor_5000");
		if ($petHonor >= 5000) $setPending(32, "pet_honor_5000");

		// 33: arcane splinters
		if ($arcaneSplinters >= 10000) {
			$setPending(33, "arcane_splinters_10000");
		}

		// 34: one item upgraded at least 10x
		if ($anyItemUpgraded10) {
			$setPending(34, "item_upgraded_10");
		}

		// 38: first shadow dungeon enemy defeated
		if ($shadowFirstDungeon >= 1) {
			$setPending(38, "shadow_dungeon_first_enemy");
		}

		// 42: one copycat fully epic/legendary equipped
		if ($copycatEpicReady) {
			$setPending(42, "copycat_full_epic_or_legendary");
		}

		// 43: collect 1000 lucky coins (progress shown as 0..1000)
		$luckyCoinProgress = $luckyCoinCurrent;
		$setProgress(43, min(1000, $luckyCoinProgress));
		if ($luckyCoinProgress >= 1000) {
			$setPending(43, "luckycoin_1000");
		} else {
			// Keep testability: if below threshold and not cumulatively completed, reset state.
			if (($this->achievments->data[43] ?? "n") !== "n") {
				$this->achievments->data[43] = "n";
				$changed = true;
			}
		}

		// 46: all equipped items have all-stat (gray) gems
		if ($allEquipAllStatGemmed) {
			$setPending(46, "all_equipped_all_stat_gems");
		}

		// 47: all equipped items are enchanted
		if ($allEquipEnchanted) {
			$setPending(47, "all_equipped_enchanted");
		}

		// 49: already collected 48 achievements
		$completedCount = 0;
		for ($i = 0; $i < 103; $i++) {
			if ($i === 49) continue;
			$v = $this->achievments->data[$i] ?? "n";
			if ($v === "y" || $v === "-2") {
				$completedCount++;
			}
		}
		if ($completedCount >= 48) {
			$setPending(49, "collected_48_achievements");
		}

		// 66: login on 6th December without shoes
		$nowTs = (int)($GLOBALS['CURRTIME'] ?? time());
		$isNikolausDay = ((int)date('n', $nowTs) === 12) && ((int)date('j', $nowTs) === 6);
		$hasBoots = false;
		foreach ($equipItems as $item) {
			if ((int)$item->type === 4) {
				$hasBoots = true;
				break;
			}
		}
		if ($isNikolausDay && !$hasBoots) {
			$setPending(66, "december_6_no_boots");
		}

		// 70-74: arena rune milestones
		if ($bigIntGte($arenaRuneRaw, "1000000")) $setPending(70, "arena_rune_1e6");
		if ($bigIntGte($arenaRuneRaw, "1000000000000")) $setPending(71, "arena_rune_1e12");
		if ($bigIntGte($arenaRuneRaw, "1000000000000000000")) $setPending(72, "arena_rune_1e18");
		if ($bigIntGte($arenaRuneRaw, "1000000000000000000000000")) $setPending(73, "arena_rune_1e24");
		if ($bigIntGte($arenaRuneRaw, "1000000000000000000000000000000000")) $setPending(74, "arena_rune_1e33");

		// 75: all arena manager buildings reached at least level 25 once
		$allArenaManager25 = true;
		for ($i = 1; $i <= 10; $i++) {
			if ((int)($this->data['arena_manager_'.$i] ?? 0) < 25) {
				$allArenaManager25 = false;
				break;
			}
		}
		if ($allArenaManager25) {
			$setPending(75, "arena_manager_all_25");
		}

		// 77: holy grail unlocked
		if ((int)($this->data['holyGrail'] ?? 0) === 1) {
			$setPending(76, "holy_grail_unlocked");
		}

		// 84: first legendary item found/equipped
		// Only real ownership should unlock this achievement.
		if ($hasLegendaryOwned) {
			$setPending(84, "first_legendary_item");
		}

		// 85: ten legendary items
		// The current legendary album bit mapping can produce false positives,
		// so this achievement is gated by real owned legendary items.
		if ($legendaryOwnedCount >= 10) {
			$setPending(85, "legendary_items_10");
		}

		// 92: extremely high rune milestone
		if ($bigIntGte($arenaRuneRaw, "1" . str_repeat("0", 151))) {
			$setPending(92, "arena_rune_1e151");
		}

		// 87/88/89: max stat milestones
		$maxStat = 0;
		foreach (['str', 'dex', 'intel', 'wit', 'luck'] as $stat) {
			$v = (int)($this->data[$stat] ?? 0);
			if ($v > $maxStat) $maxStat = $v;
		}
		if ($maxStat >= 100) $setPending(87, "max_stat_100");
		if ($maxStat >= 1000) $setPending(88, "max_stat_1000");
		if ($maxStat >= 10000) $setPending(89, "max_stat_10000");

		if ($metaChanged) {
			$this->data['achi_meta'] = $encodeMetaJson($meta);
			$changed = true;
		}

		if ($changed) {
			$newData = implode("/", $this->achievments->data);
			error_log("ACHIEVEMENT DEBUG: Updating DB for player " . $this->data['ID'] . ". New data length: " . strlen($newData));
			
			$achiMetaJson = (string)($this->data['achi_meta'] ?? '');
			$result = false;
			try {
				$stmt = $GLOBALS['db']->prepare("UPDATE players SET achiData = ?, achi_meta = ? WHERE ID = ?");
				$result = $stmt->execute([$newData, $achiMetaJson, $this->data['ID']]);
			} catch (Throwable $e) {
				$stmt = $GLOBALS['db']->prepare("UPDATE players SET achiData = ? WHERE ID = ?");
				$result = $stmt->execute([$newData, $this->data['ID']]);
			}
			
			if ($result) {
				error_log("ACHIEVEMENT DEBUG: DB update successful for player " . $this->data['ID']);
				// Don't send achievement list here - it's sent in req.php after checkAchievements()
			} else {
				error_log("ACHIEVEMENT ERROR: DB update failed for player " . $this->data['ID']);
				$errorInfo = $stmt->errorInfo();
				error_log("ACHIEVEMENT ERROR: SQL Error: " . print_r($errorInfo, true));
			}
		}
		
		return $changed;
	}

	// ====================================================================
	// Faz 6 — Arena rakip-doldurma botu (sfgameold portu, YENİ ŞEMAYA UYARLI)
	// Arena rakip havuzu yetersizken meydan okuyan oyuncuya uygun seviye/güçte
	// GEÇİCİ bir bot rakip üretir. Bot, `players` tablosunda gerçek bir satırdır
	// (savaş motoru + playerlookat/getLookatSave ID/isim ile çözebilsin diye) ama
	// `arena_bot_owner` ile sahibine bağlıdır ve arena oturumu sonrası silinir.
	// Dönüş: yeni bot ID'si ya da başarısızlıkta null.
	//
	// ⚠️ NOT (D-12 dersi): Bu kaynağın `players` şeması sfgameold'unkinden FARKLI.
	// (a) `register_date`/`join_guild`/`server` YOK → INSERT'ten çıkarıldı.
	// (b) ssid/quest_start/pets/petsDung/petsFed/petsPvP/whisper/invites/friends/
	//     blacksmith/achiData/flag/food_* zorunlu (default'suz NOT NULL) → accountcreate
	//     referansıyla güvenli default veriliyor (blacksmith 4 parça: metal/arcane/daily/stamp).
	// (c) `register_date` yerine yaş için migration'da eklenen `arena_bot_created` (unix).
	// ====================================================================
	public static function createArenaBot($ownerId, $ownerData, $ownerProfile = null, $forceClass = null){
		$db = $GLOBALS['db'];
		$ownerId = (int)$ownerId;

		$ownerLvl   = max(1, (int)$ownerData['lvl']);
		$levelLimit = isset($GLOBALS['levelLimit']) ? (int)$GLOBALS['levelLimit'] : 2500;
		$lvl        = max(1, min($levelLimit, $ownerLvl + rand(-2, 2)));

		// Sınıf: TÜM roster (1 Warrior..9 Bard) → görsel/oynanış çeşitliliği.
		// Çağıran (playerarenaenemy) 3 bota FARKLI sınıf dağıtır ($forceClass ile).
		$class  = ($forceClass !== null && $forceClass >= 1 && $forceClass <= 9) ? (int)$forceClass : rand(1, 9);
		$race   = min(8, max(1, (int)($ownerData['race']   ?? 1)));
		$gender = min(2, max(1, (int)($ownerData['gender'] ?? 1)));
		$face   = (isset($ownerData['face']) && $ownerData['face'] !== '') ? $ownerData['face'] : '0,0,0,0,0,0,0,0,0';

		// --- DENGE: bot, meydan okuyanın EFEKTİF savaş profilinden (HP + hasar) GERİ-ÇÖZÜLÜR
		// → hangi sınıf olursa olsun "neredeyse eşit" dövüş. $ownerProfile anahtarları:
		// maxHp, dmgMin, dmgMax, str, dex, int, wit, luck. Verilmezse baz statlardan türetilir.
		$classMult = ($class == 1) ? 5 : (($class == 2) ? 2 : 4); // NewEntity HP çarpanı

		if(!is_array($ownerProfile)) $ownerProfile = [];
		$ownerProfile += [
			'str' => (int)$ownerData['str'], 'dex' => (int)$ownerData['dex'],
			'int' => (int)$ownerData['intel'], 'wit' => max(1, (int)$ownerData['wit']), 'luck' => (int)$ownerData['luck'],
		];
		if(!isset($ownerProfile['maxHp'])){
			$ocm = ($ownerData['class'] == 1) ? 5 : (($ownerData['class'] == 2) ? 2 : 4);
			$ownerProfile['maxHp'] = max(1, (int)$ownerProfile['wit']) * $ocm * ($ownerLvl + 1);
		}
		if(!isset($ownerProfile['dmgMin']) || !isset($ownerProfile['dmgMax'])){
			$m = max((int)$ownerProfile['str'], (int)$ownerProfile['dex'], (int)$ownerProfile['int']);
			$ownerProfile['dmgMin'] = max(1, $m);
			$ownerProfile['dmgMax'] = max(2, $m * 2);
		}

		$ownerMain = max((int)$ownerProfile['str'], (int)$ownerProfile['dex'], (int)$ownerProfile['int']);

		// ±%13 dalgalanma: çoğunlukla eşit, ara sıra biraz güçlü/zayıf
		$fHp   = rand(88, 113) / 100;
		$fMain = rand(88, 113) / 100;
		$fDmg  = rand(88, 113) / 100;

		$main = max(10, (int)round($ownerMain * $fMain));
		$side = max(5,  (int)round($ownerMain * 0.15));

		// wit'i HEDEF HP'ye göre geri-çöz → sınıf HP-çarpanından bağımsız HP ≈ oyuncu
		$targetHp = max((float)($classMult * ($lvl + 1)), (float)$ownerProfile['maxHp'] * $fHp);
		$con      = max(10, (int)round($targetHp / ($classMult * ($lvl + 1))));

		// Ana stat, savaş motorunun o sınıf için okuduğu statla HİZALI: class 1&6→str,
		// 3&4&7→dex, diğer→intel. wit = HP statı (NewEntity).
		$stats = [$side, $side, $side, $con, $side]; // [str, dex, intel, wit, luck]
		if     ($class == 1 || $class == 6)                 $stats[0] = $main;
		else if($class == 3 || $class == 4 || $class == 7)  $stats[1] = $main;
		else                                                $stats[2] = $main;

		// Silah ham hasarını geri-çöz: efektif hasar = silah.dmg × (1 + main/10) ≈ oyuncu × f
		$scale = 1 + $main / 10;
		$wMin  = max(1, (int)round(((float)$ownerProfile['dmgMin'] * $fDmg) / $scale));
		$wMax  = max($wMin + 1, (int)round(((float)$ownerProfile['dmgMax'] * $fDmg) / $scale));

		// Benzersiz, [A-Za-z0-9 ] uyumlu bot ismi (savaş isimle rakip arar)
		$name = 'AUTO BOT '.$ownerId.' '.rand(1000, 9999);
		$guard = 0; $exists = true;
		while($exists && $guard++ < 8){
			$chk = $db->prepare("SELECT 1 FROM players WHERE name = :n LIMIT 1");
			$chk->execute([':n' => $name]);
			$exists = (bool)$chk->fetchColumn();
			if($exists) $name = 'AUTO BOT '.$ownerId.' '.rand(1000, 9999);
		}

		$pass    = sha1(uniqid('bot', true));
		$mail    = 'bot_'.$ownerId.'_'.uniqid().'@bot.local';
		$ssid    = md5(uniqid('botssid', true)); // char(32) zorunlu; bot login olmaz
		$created = time();

		// honor = pethonor = -1 → oyunun honor>=0 konvansiyonuyla botu TÜM Hall of Fame /
		// sıralamalardan otomatik gizler. fortress.forthonor da -1.
		try {
			$qry = $db->prepare("INSERT INTO players
				(name, password, email, ssid, ip, face, description, exp, quest_start, race, gender, class,
				 str, dex, intel, wit, luck, lvl, honor, pethonor, silver, mush,
				 album_data, pets, petsDung, petsFed, petsPvP, whisper, invites, friends, blacksmith, achiData, flag,
				 food_black, food_orange, food_green, food_red, food_blue, arena_bot_owner, arena_bot_created)
				VALUES
				(:name, :pass, :mail, :ssid, '0.0.0.0', :face, '', '0', 0, :race, :gender, :class,
				 :str, :dex, :intel, :wit, :luck, :lvl, -1, -1, 0, 0,
				 '', '', '', '', '', '', '', '', '0/0/5/0', '', '',
				 0, 0, 0, 0, 0, :owner, :created)");
			$qry->execute([
				':name'=>$name, ':pass'=>$pass, ':mail'=>$mail, ':ssid'=>$ssid, ':face'=>$face,
				':race'=>$race, ':gender'=>$gender, ':class'=>$class,
				':str'=>$stats[0], ':dex'=>$stats[1], ':intel'=>$stats[2], ':wit'=>$stats[3], ':luck'=>$stats[4],
				':lvl'=>$lvl, ':owner'=>$ownerId, ':created'=>$created
			]);
		} catch (Exception $e) {
			error_log('createArenaBot INSERT failed: '.$e->getMessage());
			return null;
		}

		$botId = (int)$db->lastInsertId();
		if($botId <= 0) return null;

		// Fortress satırı (getLookatSave fortress u1-u3/b0-b11 okur). forthonor=-1 → HoF gizli.
		$db->exec("INSERT INTO fortress(owner, wood, stone, forthonor) VALUES($botId, 0, 0, -1)");

		// Silah (slot 18): tüm alanlar açıkça — öngörülebilir denge (güç baz stat + silah ham
		// hasarından; stat-bonusu/gem yok). type=1 → getWeapon type==1 arar. Zırh yok. genItem'e
		// bağımlı DEĞİL (çıktısının tamamı override edilecekti → doğrudan array, D-20 dersi).
		$weapon = [
			'type' => 1, 'item_id' => 1, 'dmg_min' => $wMin, 'dmg_max' => $wMax,
			'a1' => 0, 'a2' => 0, 'a3' => 0, 'a4' => 0, 'a5' => 0, 'a6' => 0,
			'value_silver' => 0, 'value_mush' => 0
		];
		$stmt = $db->prepare('INSERT INTO items(owner, slot, type, item_id, dmg_min, dmg_max, a1, a2, a3, a4, a5, a6, value_silver, value_mush) VALUES(:owner, 18, :type, :item_id, :dmg_min, :dmg_max, :a1, :a2, :a3, :a4, :a5, :a6, :value_silver, :value_mush)');
		$stmt->execute(array_merge([':owner'=>$botId], array_combine(
			[':type', ':item_id', ':dmg_min', ':dmg_max', ':a1', ':a2', ':a3', ':a4', ':a5', ':a6', ':value_silver', ':value_mush'],
			array_values($weapon)
		)));

		return $botId;
	}

	// Bir oyuncuya ait tüm geçici arena botlarını (satır + item + fortress) siler.
	// Savaş sonrası ve yeni rakip üretimi öncesi çağrılır → DB temiz kalır.
	public static function cleanupArenaBots($ownerId){
		$db = $GLOBALS['db'];
		$ownerId = (int)$ownerId;
		if($ownerId <= 0) return;

		$ids = $db->query("SELECT ID FROM players WHERE arena_bot_owner = $ownerId")->fetchAll(PDO::FETCH_COLUMN);
		if(!$ids) return;

		$idList = join(',', array_map('intval', $ids));
		$db->exec("DELETE FROM items WHERE owner IN ($idList)");
		$db->exec("DELETE FROM fortress WHERE owner IN ($idList)");
		$db->exec("DELETE FROM players WHERE ID IN ($idList)");
	}

	/* ═══ KALE SALDIRISI rakip-doldurma botu (arena botunun kale karşılığı) ═══
	 *
	 * NEDEN: genFortressEnemy() `b11 <> 0 AND b0 = <saldıranın b0>` arıyor. Küçük
	 * sunucuda böyle bir oyuncu yoksa en sondaki "rastgele HERHANGİ bir kale"
	 * fallback'ine düşüyor ve `players` kaydı olmayan ÖKSÜZ kale satırlarını
	 * (owner 1/2/3) hedef gösteriyordu → Bugs.txt "Search Enemy doğru hedef
	 * göstermiyor".
	 *
	 * Bot, saldıranın kale profilinden türetilir → dengeli dövüş.
	 * fortressAttack() rakipten SADECE şunları okur: b11, ul2, ul3, u2, u3, wood, stone.
	 * honor/pethonor/forthonor = -1 → sıralamalarda ve Hall of Fame'de görünmez.
	 */
	public static function createFortressBot($ownerId, $ownerData, $ownerFortress)
	{
		$db      = $GLOBALS['db'];
		$ownerId = (int) $ownerId;
		if ($ownerId <= 0) return null;

		$lvl   = max(1, (int) ($ownerData['lvl'] ?? 1));
		$b0    = max(0, (int) ($ownerFortress['b0']  ?? 0));
		$b11   = max(1, (int) ($ownerFortress['b11'] ?? 1)); // 0 OLAMAZ: arama filtresi b11<>0 istiyor
		$ul2   = max(1, (int) ($ownerFortress['ul2'] ?? 1));
		$ul3   = max(1, (int) ($ownerFortress['ul3'] ?? 1));
		// Savunucu birlik sayıları saldıranınkinden türetilir (±%20) → ne ezici ne bedava.
		$u2    = max(1, (int) round(max(1, (int) ($ownerFortress['u2'] ?? 1)) * (rand(80, 120) / 100)));
		$u3    = max(1, (int) round(max(1, (int) ($ownerFortress['u3'] ?? 1)) * (rand(80, 120) / 100)));
		// Yağmalanabilir kaynak: kale seviyesiyle ölçekli, mütevazı.
		$wood  = 1000 * max(1, $b0) * rand(1, 3);
		$stone = 400  * max(1, $b0) * rand(1, 3);

		$name    = 'FORT BOT ' . $ownerId . ' ' . rand(1000, 9999);
		$created = (int) ($GLOBALS['CURRTIME'] ?? time());

		try {
			$qry = $db->prepare("INSERT INTO players
				(name, password, email, ssid, ip, face, description, exp, quest_start, race, gender, class,
				 str, dex, intel, wit, luck, lvl, honor, pethonor, silver, mush,
				 album_data, pets, petsDung, petsFed, petsPvP, whisper, invites, friends, blacksmith, achiData, flag,
				 food_black, food_orange, food_green, food_red, food_blue, fortress_bot_owner, fortress_bot_created)
				VALUES
				(:name, :pass, :mail, :ssid, '0.0.0.0', :face, '', '0', 0, :race, :gender, :class,
				 :st, :st, :st, :st, :st, :lvl, -1, -1, 0, 0,
				 '', '', '', '', '', '', '', '', '0/0/5/0', '', '',
				 0, 0, 0, 0, 0, :owner, :created)");
			$qry->execute([
				':name'   => $name,
				// ⚠️ BOŞ ŞİFRE BIRAKMA: giriş doğrulaması saklanan hash üzerinden
				//    challenge-response yapıyor; boş hash tahmin edilebilir olurdu.
				//    Arena botuyla aynı yaklaşım (sf/account.php:6462).
				':pass'   => sha1(uniqid('fortbot', true)),
				':mail'   => strtolower(str_replace(' ', '', $name)) . '@bot.local',
				':ssid'   => md5($name . $created),
				':face'   => (isset($ownerData['face']) && $ownerData['face'] !== '') ? $ownerData['face'] : '0,0,0,0,0,0,0,0,0',
				':race'   => min(8, max(1, (int) ($ownerData['race']   ?? 1))),
				':gender' => min(2, max(1, (int) ($ownerData['gender'] ?? 1))),
				':class'  => rand(1, 9),
				':st'     => max(1, (int) round($lvl * 5)),
				':lvl'    => $lvl,
				':owner'  => $ownerId,
				':created' => $created,
			]);
		} catch (Exception $e) {
			error_log('createFortressBot INSERT failed: ' . $e->getMessage());
			return null;
		}

		$botId = (int) $db->lastInsertId();
		if ($botId <= 0) return null;

		// forthonor = -1 → kale sıralamasında görünmez (arena botundaki ile aynı numara).
		$fq = $db->prepare("INSERT INTO fortress
			(owner, wood, stone, b0, b11, u2, u3, ul2, ul3, forthonor)
			VALUES(:o, :w, :s, :b0, :b11, :u2, :u3, :ul2, :ul3, -1)");
		$fq->execute([
			':o' => $botId, ':w' => $wood, ':s' => $stone, ':b0' => $b0, ':b11' => $b11,
			':u2' => $u2, ':u3' => $u3, ':ul2' => $ul2, ':ul3' => $ul3,
		]);

		return $botId;
	}

	// Bir oyuncuya ait tüm geçici KALE botlarını siler (satır + item + fortress).
	public static function cleanupFortressBots($ownerId)
	{
		$db      = $GLOBALS['db'];
		$ownerId = (int) $ownerId;
		if ($ownerId <= 0) return;

		$ids = $db->query("SELECT ID FROM players WHERE fortress_bot_owner = $ownerId")->fetchAll(PDO::FETCH_COLUMN);
		if (!$ids) return;

		$idList = join(',', array_map('intval', $ids));
		$db->exec("DELETE FROM items WHERE owner IN ($idList)");
		$db->exec("DELETE FROM fortress WHERE owner IN ($idList)");
		$db->exec("DELETE FROM players WHERE ID IN ($idList)");
	}

	// TTL süpürme: belirtilen yaştan (varsayılan 15 dk) eski TÜM botları global temizler
	// (terk edilmiş oturumların botları da gider). Arena oturumu dakikalar sürer → 15 dk
	// aktif seti asla silmez; silinse bile dangling-ref koruması (playerarenaenemy) yeniden
	// üretir. Yaş `arena_bot_created` (unix) ile ölçülür (bu şemada register_date YOK).
	// PDO NULL_TO_STRING tuzağı: bot/oyuncu ayrımı PHP `=== null` ile DEĞİL, SQL IS NULL ile.
	public static function sweepStaleArenaBots($maxAgeSeconds = 900){
		$db = $GLOBALS['db'];
		$maxAge = max(60, (int)$maxAgeSeconds);
		$cutoff = time() - $maxAge;
		$ids = $db->query("SELECT ID FROM players WHERE arena_bot_owner IS NOT NULL AND arena_bot_created IS NOT NULL AND arena_bot_created < $cutoff")->fetchAll(PDO::FETCH_COLUMN);
		if(!$ids) return;

		$idList = join(',', array_map('intval', $ids));
		$db->exec("DELETE FROM items WHERE owner IN ($idList)");
		$db->exec("DELETE FROM fortress WHERE owner IN ($idList)");
		$db->exec("DELETE FROM players WHERE ID IN ($idList)");
	}
}
?>
