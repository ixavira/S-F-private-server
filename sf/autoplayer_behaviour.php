<?php

declare(strict_types=1);

/** @return array<string,mixed>|null */
function sf_ap_load_player_state(PDO $db, int $playerId): ?array
{
    $sql = "SELECT p.ID,p.name,p.perm,p.banned,p.poll,p.lvl,p.class,p.silver,p.mush,p.hourglass,p.beers,p.questsdone,
            p.str,p.dex,p.intel,p.wit,p.luck,
            p.status,p.status_extra,p.status_time,p.thirst,p.mount,p.mount_time,
            p.quest_dur1,p.quest_dur2,p.quest_dur3,
            p.dq_type,p.dq_current,p.dq_outof,p.claim_dq,
            p.guild,p.guild_rank,p.guild_joined,p.guild_fight,
            p.arena_nme1,p.arena_nme2,p.arena_nme3,p.arena_time,
            p.arena_xp_fights_today,p.arena_xp_fights_day,
            p.lightdungeons,p.dungeon_time,
            p.hellevator_joined,p.hellevator_tickets,p.hellevator,
            p.album,p.wcaura,p.wcexp,p.wcdate,p.wheel,p.wheelcounts,p.newwheel,p.luckycoin,
            p.portal,p.portal_hp,p.portal_time,p.gportal_time,p.calenderNext,
            p.pets,p.petsDung,p.petsFed,p.petsPvP,p.petsBest1,p.petsBest2,p.petsBest3,p.petsunlock,
            p.food_black,p.food_orange,p.food_green,p.food_red,p.food_blue,p.blacksmith,
            f.owner AS fortress_owner,f.b0,f.b1,f.b2,f.b3,f.b4,f.b5,f.b6,f.b7,f.b8,f.b9,f.b10,f.b11,f.b12,f.b13,
            f.gather1,f.gather2,f.gather3,f.wood,f.stone,f.safe_wood,f.safe_stone,
            f.u1,f.u2,f.u3,f.ul1,f.ul2,f.ul3,f.ut1,f.ut2,f.ut3,f.uttime1,f.uttime2,f.uttime3,
            f.enemyid,f.enemytime,f.build_id,f.build_start,f.build_end,f.dig_start,f.dig_end,
            u.owner AS underworld_owner,u.soul,u.heart,u.gate,u.torture,u.keeper,u.extractor,
            u.goblin,u.gladiator,u.troll,u.gold,u.time,u.build_id AS uw_build_id,
            u.build_start AS uw_build_start,u.build_end AS uw_build_end,
            u.gather1 AS uw_gather1,u.gather2 AS uw_gather2,u.gather3 AS uw_gather3,
            u.claim_gold,u.lured,u.unit_goblins,u.unit_trolls,u.unit_keeper,u.battle_lvl,u.timeamount,u.uwhonor,
            g.attack_init AS guild_attack_init,g.dungeon AS guild_dungeon,
            g.portal AS guild_portal,g.portal_hp AS guild_portal_hp
        FROM players p
        LEFT JOIN fortress f ON f.owner=p.ID
        LEFT JOIN underworld u ON u.owner=p.ID
        LEFT JOIN guilds g ON g.ID=p.guild
        WHERE p.ID=:id LIMIT 1";
    $st = $db->prepare($sql);
    $st->execute([':id' => $playerId]);
    $row = $st->fetch(PDO::FETCH_ASSOC);
    if (!is_array($row) || !$row) {
        return null;
    }
    $items = $db->prepare('SELECT ID,slot,value_silver,value_mush,type,item_id,dmg_min,dmg_max,a1,a2,a3,a4,a5,a6
        FROM items WHERE owner=:id AND slot BETWEEN 0 AND 31 ORDER BY slot ASC');
    $items->execute([':id' => $playerId]);
    $row['_backpack'] = [];
    $row['_equipment'] = [];
    $row['_weapon_shop'] = [];
    $row['_magic_shop'] = [];
    foreach ($items->fetchAll(PDO::FETCH_ASSOC) ?: [] as $item) {
        $slot = (int) ($item['slot'] ?? -1);
        if ($slot >= 0 && $slot <= 4) $row['_backpack'][] = $item;
        elseif ($slot >= 10 && $slot <= 19) $row['_equipment'][] = $item;
        elseif ($slot >= 20 && $slot <= 25) $row['_weapon_shop'][] = $item;
        elseif ($slot >= 26 && $slot <= 31) $row['_magic_shop'][] = $item;
    }
    return $row;
}

/**
 * Produces one normal game action. Mandatory completions are chosen first;
 * discretionary actions use the account persona as weights.
 *
 * @param array<string,mixed> $state
 * @param array<string,mixed> $persona
 * @param array<string,mixed> $config
 * @return array{action:string,args:list<string|int>,reason:string,delay:int}
 */
function sf_ap_plan_action(PDO $db, array $state, array $persona, array $config, int $now, bool $hellevatorOpen): array
{
    $speed = max(0.5, min(6.0, (float) ($config['play_speed'] ?? 3.0)));
    $poll = static fn(string $why = 'idle'): array => [
        'action' => 'poll', 'args' => [], 'reason' => $why,
        'delay' => random_int(
            max(15, (int) round((int) ($config['poll_min_seconds'] ?? 90) / $speed)),
            max(15, (int) round((int) ($config['poll_max_seconds'] ?? 240) / $speed))
        ),
    ];
    $action = static function (string $name, array $args, string $reason, int $min = 35, int $max = 150) use ($config, $speed): array {
        $lo = max(0, (int) round((int) ($config['action_min_seconds'] ?? $min) / $speed));
        $hi = max($lo, (int) round((int) ($config['action_max_seconds'] ?? $max) / $speed));
        return ['action' => $name, 'args' => $args, 'reason' => $reason, 'delay' => random_int($lo, $hi)];
    };

    if ((int) ($state['perm'] ?? 0) !== 0 || (int) ($state['banned'] ?? 0) !== 0) {
        return $poll('safety guard: non-standard account');
    }
    $webshopReady = !empty($config['allow_webshop']) && empty($state['_webshop_blocked']);
    $preferSideActivity = !empty($state['_prefer_side_activity']);

    $status = (int) ($state['status'] ?? 0);
    $statusTime = (int) ($state['status_time'] ?? 0);
    if ($status === 2) {
        if ($statusTime > 0 && $statusTime <= $now) {
            return $action('playeradventurefinished', [0], 'finish completed adventure');
        }
        if (!empty($config['fast_tavern_progression'])) {
            if ((int) ($state['hourglass'] ?? 0) > 0) {
                return $action('playeradventurefinished', [2], 'finish adventure early with an owned hourglass');
            }
            $reserve = max(0, (int) ($config['webshop_mushroom_reserve'] ?? 500));
            if ($webshopReady && !empty($config['allow_mushroom_spend'])) {
                $pack = sf_ap_webshop_tavern_pack('hourglass', (int) ($state['mush'] ?? 0), $reserve);
                if ($pack !== null) {
                    return $action('webshoptavern', [$pack], 'buy hourglasses from the normal Webshop');
                }
            }
            if (!empty($config['allow_mushroom_spend']) && (int) ($state['mush'] ?? 0) > $reserve) {
                return $action('playeradventurefinished', [0], 'finish adventure early with one mushroom');
            }
        }
        return $poll('adventure in progress');
    }
    if ($status === 1) {
        return $statusTime > 0 && $statusTime <= $now
            ? $action('playerworkfinished', [], 'finish city guard shift')
            : $action('playerworkstop', [], 'stop city guard shift and resume active play');
    }
    if ($status !== 0) {
        return $poll('unknown busy state');
    }

    if ((int) ($state['dq_outof'] ?? 0) > 0
        && (int) ($state['dq_current'] ?? 0) >= (int) ($state['dq_outof'] ?? 0)
        && (int) ($state['claim_dq'] ?? 0) === 0) {
        return $action('playercollectdailyquest', [], 'claim completed daily quest');
    }

    $bag = is_array($state['_backpack'] ?? null) ? $state['_backpack'] : [];
    $freeBagSlot = sf_ap_free_backpack_slot($bag);

    if (!empty($config['allow_portals_events']) && array_key_exists('calenderNext', $state)
        && (int) ($state['calenderNext'] ?? -1) !== sf_ap_day_marker($now)) {
        return $action('playeropencalender', [], 'claim the normal daily calendar reward');
    }

    if (!empty($config['allow_fortress']) && (int) ($state['build_id'] ?? 0) > 0
        && (int) ($state['build_end'] ?? 0) > 0 && (int) $state['build_end'] <= $now) {
        return $action('fortressbuildfinished', [], 'finish completed fortress construction');
    }
    if (!empty($config['allow_fortress']) && (int) ($state['dig_start'] ?? 0) > 0
        && (int) ($state['dig_end'] ?? 0) > 0 && (int) $state['dig_end'] <= $now
        && $freeBagSlot !== null) {
        return $action('fortressgemstonefinished', [], 'collect completed fortress gem search');
    }
    if (!empty($config['allow_underworld']) && (int) ($state['uw_build_id'] ?? 0) > 0
        && (int) ($state['uw_build_end'] ?? 0) > 0 && (int) $state['uw_build_end'] <= $now) {
        return $action('underworldbuildfinished', [], 'finish completed underworld construction');
    }

    if (!empty($config['allow_toilet']) && (int) ($state['wcaura'] ?? 0) > 0
        && (int) ($state['wcexp'] ?? 0) >= (int) $state['wcaura'] * 50 && $freeBagSlot !== null) {
        return $action('playertoilettflush', [], 'flush a full toilet and collect its item');
    }

    if (!empty($config['allow_guild_battles']) && (int) ($state['guild'] ?? 0) > 0
        && (int) ($state['guild_joined'] ?? 0) <= $now - (function_exists('sf_guild_tenure_seconds') ? sf_guild_tenure_seconds() : 0)) {
        if (sf_ap_guild_battle_due($db, (int) $state['guild'], $now)) {
            return $action('groupgetbattle', [0], 'resolve a completed guild battle normally');
        }
        $fightFlags = (int) ($state['guild_fight'] ?? 0);
        if ((int) ($state['guild_attack_init'] ?? 0) > 0 && ($fightFlags & 1) === 0) {
            return $action('groupreadyattack', [], 'join the guild attack roster');
        }
        if (sf_ap_guild_has_incoming_fight($db, (int) $state['guild']) && ($fightFlags & 2) === 0) {
            return $action('groupreadydefense', [], 'join the guild defense roster');
        }
    }

    if (!empty($config['allow_toilet']) && sf_ap_toilet_can_load($state, $bag, $now)) {
        $item = sf_ap_lowest_ordinary_item($bag);
        if ($item !== null) {
            return $action('playertoilettload', [2, (int) $item['slot'] + 1, 12, 0],
                'place one ordinary item in the toilet');
        }
    }

    if (!empty($config['allow_blacksmith'])) {
        $gemPlan = sf_ap_gem_insert_plan($state);
        if ($gemPlan !== null) {
            return $action($gemPlan['action'], $gemPlan['args'], $gemPlan['reason']);
        }
    }

    if (count($bag) >= 5) {
        $discard = sf_ap_lowest_ordinary_item($bag) ?? ($bag[0] ?? null);
        $slot = (int) ($discard['slot'] ?? -1);
        if ($slot >= 0 && $slot <= 4) {
            if (!empty($config['allow_blacksmith']) && sf_ap_blacksmith_dismantles_available($state, $now)
                && (int) ($discard['type'] ?? 0) >= 1
                && (int) ($discard['type'] ?? 0) <= 10 && (int) ($discard['value_silver'] ?? 0) > 0) {
                return $action('playeritemmove', [2, $slot + 1, 201, 0],
                    'dismantle an unwanted full-backpack item at the blacksmith');
            }
            return $action('playeritemmove', [2, $slot + 1, 3, 1], 'sell lowest-value backpack item');
        }
    }

    $currentLevel = max(1, (int) ($state['lvl'] ?? 1));

    $fastTavernPlan = static function () use ($state, $persona, $config, $webshopReady, $action): ?array {
        if (empty($config['fast_tavern_progression'])) return null;
        $fastQuests = [];
        $fastThirst = max(0, (int) ($state['thirst'] ?? 0));
        for ($slot = 1; $slot <= 3; $slot++) {
            $duration = max(0, (int) ($state['quest_dur' . $slot] ?? 0));
            if ($duration > 0 && $duration <= $fastThirst) {
                $fastQuests[] = ['slot' => $slot, 'duration' => $duration];
            }
        }
        if ($fastQuests) {
            usort($fastQuests, static fn(array $a, array $b): int => $a['duration'] <=> $b['duration']);
            $quest = ((int) ($persona['patience'] ?? 5) >= 6)
                ? $fastQuests[array_key_last($fastQuests)] : $fastQuests[0];
            return $action('playeradventurestart', [(int) $quest['slot'], 0],
                'start mandatory fast-profile Tavern adventure');
        }
        if (!empty($config['allow_mushroom_spend'])) {
            $reserve = max(0, (int) ($config['webshop_mushroom_reserve'] ?? 500));
            if ($webshopReady) {
                $pack = sf_ap_webshop_tavern_pack('thirst', (int) ($state['mush'] ?? 0), $reserve);
                if ($pack !== null) {
                    return $action('webshoptavern', [$pack], 'buy adventure thirst from the normal Webshop');
                }
            }
            if ((int) ($state['beers'] ?? 0) < 11 && (int) ($state['mush'] ?? 0) > $reserve) {
                return $action('playerbeerbuy', [], 'buy a normal tavern beer for more adventure thirst');
            }
            if ($webshopReady && (int) ($state['beers'] ?? 0) > 0) {
                $pack = sf_ap_webshop_tavern_pack('beer', (int) ($state['mush'] ?? 0), $reserve);
                if ($pack !== null) {
                    return $action('webshoptavern', [$pack], 'reset consumed beers in the normal Webshop');
                }
            }
        }
        return null;
    };

    if (!empty($state['_force_fast_tavern'])) {
        $forcedTavern = $fastTavernPlan();
        if ($forcedTavern !== null) return $forcedTavern;
    }

    if (!empty($config['fast_tavern_progression']) && $webshopReady) {
        $webshopPlan = sf_ap_fast_webshop_plan($db, $state, $config, $now);
        if ($webshopPlan !== null) {
            return $action($webshopPlan['action'], $webshopPlan['args'], $webshopPlan['reason']);
        }
    }

    if (!empty($config['allow_shops_equipment'])) {
        $equipPlan = sf_ap_equipment_plan($state);
        if ($equipPlan !== null) {
            return $action($equipPlan['action'], $equipPlan['args'], $equipPlan['reason']);
        }
        /* Fresh accounts also need one affordable shop upgrade before their
           first quest win. Requiring questsdone>0 created a deadlock: an
           ungeared level-1 player could repeatedly lose, so it never became
           eligible to buy the item needed to start winning. */
        $shopDue = (int) ($state['lvl'] ?? 1) > (int) ($state['_last_shop_level'] ?? 0);
        if ($shopDue) {
            $shopPlan = sf_ap_shop_plan($state, !empty($config['allow_mushroom_spend']),
                max(0, (int) ($config['webshop_mushroom_reserve'] ?? 0)));
            if ($shopPlan !== null) {
                return $action($shopPlan['action'], $shopPlan['args'], $shopPlan['reason']);
            }
        }
    }

    /* A fast profile must still enter the social game. Equipment upgrades are
       handled first, then level-10 characters get one normal groupjoin action
       before the forced Tavern branch can otherwise starve social behavior. */
    if (!empty($config['allow_guild_join']) && $currentLevel >= 10
        && (int) ($state['guild'] ?? 0) === 0) {
        $guild = sf_ap_find_joinable_guild($db, $currentLevel);
        if ($guild !== null) {
            return $action('groupjoin', [$guild, 'int'], 'join an open guild slot');
        }
    }

    if (!$preferSideActivity) {
        $ordinaryFastTavern = $fastTavernPlan();
        if ($ordinaryFastTavern !== null) return $ordinaryFastTavern;
    }

    $choices = [];
    $add = static function (array &$list, int $weight, array $plan): void {
        if ($weight > 0) {
            $list[] = ['weight' => $weight, 'plan' => $plan];
        }
    };
    $questBias = max(1, min(10, (int) ($persona['quest'] ?? 6)));
    $combatBias = max(1, min(10, (int) ($persona['combat'] ?? 5)));
    $socialBias = max(1, min(10, (int) ($persona['social'] ?? 4)));
    $builderBias = max(1, min(10, (int) ($persona['builder'] ?? 4)));

    $thirst = max(0, (int) ($state['thirst'] ?? 0));
    $availableQuests = [];
    for ($slot = 1; $slot <= 3; $slot++) {
        $duration = max(0, (int) ($state['quest_dur' . $slot] ?? 0));
        if ($duration > 0 && $duration <= $thirst) {
            $availableQuests[] = ['slot' => $slot, 'duration' => $duration];
        }
    }
    if (!$preferSideActivity && $availableQuests && count($bag) < 5) {
        usort($availableQuests, static fn(array $a, array $b): int => $a['duration'] <=> $b['duration']);
        $q = ((int) ($persona['patience'] ?? 5) >= 6)
            ? $availableQuests[array_key_last($availableQuests)]
            : $availableQuests[0];
        $questWeight = !empty($config['fast_tavern_progression'])
            ? 80 + $questBias * 8 : 12 + $questBias * 4;
        $add($choices, $questWeight,
            $action('playeradventurestart', [(int) $q['slot'], 0], 'start ordinary adventure'));
    }

    $level = $currentLevel;

    if (!empty($config['allow_hellevator']) && $hellevatorOpen && $level >= 10) {
        if ((int) ($state['hellevator_joined'] ?? 0) !== 1) {
            $add($choices, $combatBias * 2, $action('grouptournamentjoin', [], 'enter active Hellevator event'));
        } elseif ((int) ($state['hellevator_tickets'] ?? 0) > 0) {
            $add($choices, $combatBias * 3, $action('grouptournamentbattle', [], 'fight Hellevator with an available ticket'));
        }
    }

    if (!empty($config['allow_arena']) && $level >= 10) {
        $today = (int) date('Ymd', $now);
        $used = ((int) ($state['arena_xp_fights_day'] ?? 0) === $today)
            ? max(0, (int) ($state['arena_xp_fights_today'] ?? 0)) : 0;
        $freeMax = max(0, (int) ($GLOBALS['arenaFreeXpFightsPerDay'] ?? 10));
        $cooldownFree = (int) ($state['arena_time'] ?? 0) <= $now;
        if ($used < $freeMax || $cooldownFree || !empty($config['allow_mushroom_spend'])) {
            $enemyName = sf_ap_find_arena_enemy_name($db, $state);
            if ($enemyName === null) {
                $add($choices, $combatBias * 2, $action('playerarenaenemy', [], 'refresh arena opponents'));
            } else {
                $add($choices, $combatBias * 3, $action('playerarenafight', [$enemyName], 'fight a normal arena opponent'));
            }
        }
    }

    if (!empty($config['allow_dungeons']) && $level >= 10
        && (int) ($state['dungeon_time'] ?? 0) <= $now && count($bag) < 5) {
        $dungeon = sf_ap_first_open_dungeon((string) ($state['lightdungeons'] ?? ''));
        if ($dungeon !== null) {
            $add($choices, $combatBias * 2, $action('playerdungeonbattle', [$dungeon], 'fight an available light dungeon'));
        }
    }

    if (!empty($config['allow_blacksmith'])) {
        $socketPlan = sf_ap_blacksmith_socket_plan($state);
        if ($socketPlan !== null) {
            $add($choices, 5 + $builderBias,
                $action($socketPlan['action'], $socketPlan['args'], $socketPlan['reason']));
        }
        $upgradePlan = sf_ap_blacksmith_upgrade_plan($state);
        if ($upgradePlan !== null) {
            $add($choices, 7 + $builderBias,
                $action($upgradePlan['action'], $upgradePlan['args'], $upgradePlan['reason']));
        }
    }

    if (!empty($config['allow_blacksmith']) && sf_ap_blacksmith_dismantles_available($state, $now)
        && $level >= 90 && count($bag) > 1) {
        $smithItem = sf_ap_lowest_ordinary_item($bag);
        if ($smithItem !== null && (int) ($smithItem['value_silver'] ?? 0) > 0) {
            $add($choices, 2 + $builderBias, $action('playeritemmove',
                [2, (int) $smithItem['slot'] + 1, 201, 0], 'dismantle an unwanted item for smith resources'));
        }
    }

    if (!empty($config['allow_pets'])) {
        $petFeed = sf_ap_pet_feed_plan($state);
        if ($petFeed !== null) {
            $add($choices, 3 + $combatBias, $action($petFeed['action'], $petFeed['args'], $petFeed['reason']));
        }
        if ((int) ($state['dungeon_time'] ?? 0) <= $now && $freeBagSlot !== null) {
            $petDungeon = sf_ap_pet_dungeon_plan($state);
            if ($petDungeon !== null) {
                $add($choices, 2 + $combatBias, $action($petDungeon['action'], $petDungeon['args'], $petDungeon['reason']));
            }
        }
        $petPvp = sf_ap_pet_pvp_plan($state, $now);
        if ($petPvp !== null) {
            $add($choices, 1 + $combatBias, $action($petPvp['action'], $petPvp['args'], $petPvp['reason']));
        }
    }

    if (!empty($config['allow_wheel']) && (int) ($state['wheelcounts'] ?? 0) < 40
        && ((int) ($state['newwheel'] ?? 0) <= $now || (int) ($state['luckycoin'] ?? 0) >= 10
            || !empty($config['allow_mushroom_spend']))) {
        $add($choices, 4, $action('wheeloffortune', [0], 'use an available normal wheel spin'));
    }

    if (!empty($config['allow_portals_events'])) {
        if ((int) ($state['portal'] ?? 50) >= 0 && (int) ($state['portal'] ?? 50) < 50
            && (int) ($state['portal_time'] ?? 0) + 82800 <= $now) {
            $add($choices, $combatBias, $action('playerportalbattle', [], 'fight the daily demon portal'));
        }
        if ((int) ($state['guild'] ?? 0) > 0 && (int) ($state['guild_portal'] ?? 50) < 50
            && (int) ($state['guild_joined'] ?? 0) <= $now - (function_exists('sf_guild_tenure_seconds') ? sf_guild_tenure_seconds() : 0)
            && date('Ymd', (int) ($state['gportal_time'] ?? 0)) !== date('Ymd', $now)) {
            $add($choices, $combatBias, $action('groupportalbattle', [], 'fight the daily guild portal'));
        }
    }

    if (!empty($config['allow_fortress']) && (int) ($state['fortress_owner'] ?? 0) > 0) {
        $fortressPlan = sf_ap_fortress_plan($state, $now, $freeBagSlot !== null);
        if ($fortressPlan !== null) {
            $add($choices, 4 + $builderBias * 2,
                $action($fortressPlan['action'], $fortressPlan['args'], $fortressPlan['reason']));
        }
    }

    if (!empty($config['allow_underworld']) && (int) ($state['underworld_owner'] ?? 0) > 0) {
        $underworldPlan = sf_ap_underworld_plan($db, $state, $now);
        if ($underworldPlan !== null) {
            $add($choices, 3 + $builderBias * 2,
                $action($underworldPlan['action'], $underworldPlan['args'], $underworldPlan['reason']));
        }
    }

    if (!empty($config['allow_guild_battles']) && (int) ($state['guild'] ?? 0) > 0
        && (int) ($state['guild_rank'] ?? 0) === 1
        && (int) ($state['guild_joined'] ?? 0) <= $now - (function_exists('sf_guild_tenure_seconds') ? sf_guild_tenure_seconds() : 0)
        && !sf_ap_guild_has_any_fight($db, (int) $state['guild'])) {
        $guildPlan = sf_ap_guild_declaration_plan($db, $state);
        if ($guildPlan !== null) {
            $add($choices, 1 + $socialBias,
                $action($guildPlan['action'], $guildPlan['args'], $guildPlan['reason']));
        }
    }

    if (!empty($config['allow_scrapbook']) && (int) ($state['album'] ?? -1) >= 0) {
        $add($choices, 1, $action('playerpollscrapbook', [], 'refresh scrapbook collection progress'));
    }

    $stat = sf_ap_choose_stat((int) ($state['class'] ?? 1), $persona);
    $statField = ['str', 'dex', 'intel', 'wit', 'luck'][$stat] ?? null;
    $statPrice = $statField === null ? null : sf_ap_stat_price(max(0, (int) ($state[$statField] ?? 10) - 10));
    if ($webshopReady && $statField !== null && $statPrice !== null) {
        $bulkPoints = 10;
        $bulkCost = 0;
        for ($i = 0; $i < $bulkPoints; $i++) {
            $price = sf_ap_stat_price(max(0, (int) ($state[$statField] ?? 10) - 10 + $i));
            if ($price === null) { $bulkCost = -1; break; }
            $bulkCost += $price;
        }
        if ($bulkCost > 0 && $bulkCost <= (int) ($state['silver'] ?? 0)) {
            $add($choices, 5 + $builderBias * 2,
                $action('webshopstats', [$stat, $bulkPoints], 'buy ten normal-price attribute points in the Webshop'));
        }
    }
    if ($statPrice !== null && $statPrice <= (int) ($state['silver'] ?? 0)) {
        $add($choices, 4 + $builderBias,
            $action('playerattributincrease', [$stat + 1], 'buy an affordable ordinary attribute point'));
    }

    if ($preferSideActivity) {
        if ($choices) {
            return sf_ap_weighted_plan($choices, $poll('no eligible side activity'));
        }
        /* Low-level players may not have an unlocked side system yet. Never
           waste their active slot on polling: fall straight back to Tavern. */
        $fallbackTavern = $fastTavernPlan();
        if ($fallbackTavern !== null) return $fallbackTavern;
    }

    $add($choices, 8, $poll('observe world state'));
    return sf_ap_weighted_plan($choices, $poll('no eligible activity'));
}

function sf_ap_day_marker(int $now): int
{
    $start = new DateTimeImmutable(date('Y-01-01', $now));
    $today = new DateTimeImmutable(date('Y-m-d', $now));
    $diff = $start->diff($today);
    return (int) $diff->m * 32 + (int) $diff->d;
}

/** Daily dismantles reset lazily inside the normal blacksmith handler. */
function sf_ap_blacksmith_dismantles_available(array $state, int $now): bool
{
    $raw = (string) ($state['blacksmith'] ?? '0');
    if ($raw === '' || $raw === '0') return true;
    $parts = array_pad(array_map('intval', explode('/', $raw)), 4, 0);
    return (int) $parts[3] !== sf_ap_day_marker($now) || (int) $parts[2] > 0;
}

/** @return array<string,mixed> */
function sf_ap_webshop_config(): array
{
    static $shop = null;
    if (is_array($shop)) return $shop;
    $path = dirname(__DIR__) . '/shop/config.php';
    if (!is_file($path)) return $shop = [];
    try {
        // ★ 2026-12: same prices as the web shop, including Admin → Game Settings changes.
        if (!function_exists('sf_shop_config')) require_once __DIR__ . '/live_settings.php';
        $loaded = sf_shop_config();
        return $shop = is_array($loaded) ? $loaded : [];
    } catch (Throwable $e) {
        return $shop = [];
    }
}

function sf_ap_webshop_tavern_pack(string $kind, int $mushrooms, int $reserve): ?int
{
    $shop = sf_ap_webshop_config();
    $packs = is_array($shop['tavern'] ?? null) ? $shop['tavern'] : [];
    $eligible = [];
    foreach ($packs as $id => $pack) {
        if (!is_array($pack) || (string) ($pack['kind'] ?? '') !== $kind) continue;
        $price = max(0, (int) ($pack['price'] ?? 0));
        if ($price <= 0 || $mushrooms - $price < $reserve) continue;
        $eligible[] = ['id' => (int) $id, 'amount' => max(0, (int) ($pack['amount'] ?? 0)), 'price' => $price];
    }
    if (!$eligible) return null;
    usort($eligible, static fn(array $a, array $b): int =>
        ($b['amount'] <=> $a['amount']) ?: ($a['price'] <=> $b['price']));
    return (int) $eligible[0]['id'];
}

function sf_ap_webshop_recent(PDO $db, int $playerId, string $action, int $since): bool
{
    try {
        $st = $db->prepare('SELECT 1 FROM sf_autoplayer_events e
            INNER JOIN sf_autoplayer_accounts a ON a.id=e.account_id
            WHERE a.player_id=:player AND e.action=:action AND e.outcome=\'success\'
              AND e.created_at>=:since LIMIT 1');
        $st->execute([':player' => $playerId, ':action' => $action, ':since' => $since]);
        return (bool) $st->fetchColumn();
    } catch (Throwable $e) {
        return false;
    }
}

/** @return array{action:string,args:array,reason:string}|null */
function sf_ap_fast_webshop_plan(PDO $db, array $state, array $config, int $now): ?array
{
    if (empty($config['allow_webshop']) || empty($config['allow_mushroom_spend'])) return null;
    $mush = max(0, (int) ($state['mush'] ?? 0));
    $reserve = max(0, (int) ($config['webshop_mushroom_reserve'] ?? 500));
    $spendable = max(0, $mush - $reserve);
    $playerId = (int) ($state['ID'] ?? 0);
    $level = max(1, (int) ($state['lvl'] ?? 1));
    if ($playerId <= 0 || $spendable <= 0) return null;
    if (!empty($state['_webshop_blocked'])) return null;

    $xpPrice = max(0, (int) ($GLOBALS['boostXpPrice'] ?? 750));
    if ($level < 200 && $xpPrice > 0 && $spendable >= $xpPrice
        && !sf_ap_webshop_recent($db, $playerId, 'webshopboostxp', $now - 20 * 3600)) {
        return ['action' => 'webshopboostxp', 'args' => [], 'reason' => 'activate the normal Webshop XP boost'];
    }

    $shop = sf_ap_webshop_config();
    $mountPack = is_array($shop['mount']['packs'][1] ?? null) ? $shop['mount']['packs'][1] : [];
    $mountPrice = max(0, (int) ($mountPack['price'] ?? 0));
    $hasDragon = (int) ($state['mount'] ?? 0) === 4 && (int) ($state['mount_time'] ?? 0) > $now + 86400;
    if (!$hasDragon && $mountPrice > 0 && $spendable >= $mountPrice
        && !sf_ap_webshop_recent($db, $playerId, 'webshopmount', $now - 6 * 86400)) {
        return ['action' => 'webshopmount', 'args' => [1], 'reason' => 'buy the normal Webshop dragon mount'];
    }

    $refillAt = max(0, (int) ($config['tavern_hourglass_refill_at'] ?? 20));
    if ((int) ($state['hourglass'] ?? 0) <= $refillAt) {
        $pack = sf_ap_webshop_tavern_pack('hourglass', $mush, $reserve);
        if ($pack !== null) {
            return ['action' => 'webshoptavern', 'args' => [$pack], 'reason' => 'refill hourglasses in the normal Webshop'];
        }
    }

    if ((int) ($state['silver'] ?? 0) < 50000000 && $spendable >= 50
        && !sf_ap_webshop_recent($db, $playerId, 'webshopgold', $now - 6 * 3600)) {
        return ['action' => 'webshopgold', 'args' => [3], 'reason' => 'buy progression gold from the normal Webshop'];
    }
    return null;
}

/** @param list<array<string,mixed>> $bag */
function sf_ap_free_backpack_slot(array $bag): ?int
{
    $used = [];
    foreach ($bag as $item) $used[(int) ($item['slot'] ?? -1)] = true;
    for ($slot = 0; $slot < 5; $slot++) {
        if (empty($used[$slot])) return $slot;
    }
    return null;
}

/** @param list<array<string,mixed>> $items @return array<string,mixed>|null */
function sf_ap_lowest_ordinary_item(array $items): ?array
{
    $eligible = array_values(array_filter($items, static fn(array $item): bool =>
        (int) ($item['type'] ?? 0) >= 1 && (int) ($item['type'] ?? 0) <= 10
        && (int) ($item['value_silver'] ?? 0) > 0));
    if (!$eligible) return null;
    usort($eligible, static fn(array $a, array $b): int =>
        sf_ap_item_score($a) <=> sf_ap_item_score($b));
    return $eligible[0];
}

/** @param array<string,mixed> $state @param list<array<string,mixed>> $bag */
function sf_ap_toilet_can_load(array $state, array $bag, int $now): bool
{
    if ((int) ($state['wcaura'] ?? 0) <= 0 || (int) ($state['wcexp'] ?? 0) >= (int) $state['wcaura'] * 50) {
        return false;
    }
    $last = (int) ($state['wcdate'] ?? 0);
    if ($last > 0 && date('Ymd', $last) === date('Ymd', $now) && $now - $last <= 86400) {
        return false;
    }
    return sf_ap_lowest_ordinary_item($bag) !== null;
}

function sf_ap_guild_battle_due(PDO $db, int $guildId, int $now): bool
{
    $st = $db->prepare('SELECT 1 FROM guildfights WHERE (guildAttacker=:g1 OR guildDefender=:g2) AND time<=:now LIMIT 1');
    $st->execute([':g1' => $guildId, ':g2' => $guildId, ':now' => $now]);
    return (bool) $st->fetchColumn();
}

function sf_ap_guild_has_incoming_fight(PDO $db, int $guildId): bool
{
    $st = $db->prepare('SELECT 1 FROM guildfights WHERE guildDefender=:guild LIMIT 1');
    $st->execute([':guild' => $guildId]);
    return (bool) $st->fetchColumn();
}

function sf_ap_guild_has_any_fight(PDO $db, int $guildId): bool
{
    $st = $db->prepare('SELECT 1 FROM guildfights WHERE guildAttacker=:g1 OR guildDefender=:g2 LIMIT 1');
    $st->execute([':g1' => $guildId, ':g2' => $guildId]);
    return (bool) $st->fetchColumn();
}

/** @param array<string,mixed> $item */
function sf_ap_item_score(array $item): int
{
    $damage = intdiv(max(0, (int) ($item['dmg_min'] ?? 0)) + max(0, (int) ($item['dmg_max'] ?? 0)), 2);
    return $damage + max(0, (int) ($item['a4'] ?? 0)) + max(0, (int) ($item['a5'] ?? 0))
        + max(0, (int) ($item['a6'] ?? 0));
}

/** @param array<string,mixed> $item */
function sf_ap_item_base_type(array $item): int
{
    return max(0, (int) ($item['type'] ?? 0)) % 65536;
}

function sf_ap_effective_item_class(int $playerClass, int $type): int
{
    return match ($playerClass) {
        4 => $type === 1 ? 1 : 3,
        5 => $type === 1 ? 1 : 2,
        6 => 1,
        7 => $type === 1 ? 3 : 1,
        8, 9 => $type === 1 ? 2 : 3,
        default => $playerClass,
    };
}

/** @param array<string,mixed> $item */
function sf_ap_item_is_compatible(array $item, int $playerClass): bool
{
    $type = sf_ap_item_base_type($item);
    if ($type < 1 || $type > 10) return false;
    if ($type === 2 && $playerClass !== 1) return false;
    if ($type > 7) return true;
    $itemClass = intdiv(((int) ($item['item_id'] ?? 0)) % 65536, 1000) + 1;
    return $itemClass === sf_ap_effective_item_class($playerClass, $type);
}

function sf_ap_equip_raw_slot(int $type): ?int
{
    $offset = match ($type) {
        1 => 8, 2 => 9, 3 => 1, 4 => 3, 5 => 2,
        6 => 0, 7 => 5, 8 => 4, 9 => 6, 10 => 7,
        default => null,
    };
    return $offset === null ? null : 10 + $offset;
}

/** @param array<string,mixed> $state @return array{action:string,args:array,reason:string}|null */
function sf_ap_equipment_plan(array $state): ?array
{
    $bag = is_array($state['_backpack'] ?? null) ? $state['_backpack'] : [];
    $equipment = is_array($state['_equipment'] ?? null) ? $state['_equipment'] : [];
    $equipped = [];
    foreach ($equipment as $item) $equipped[(int) ($item['slot'] ?? -1)] = $item;
    $candidates = [];
    foreach ($bag as $item) {
        if (!sf_ap_item_is_compatible($item, (int) ($state['class'] ?? 1))) continue;
        $rawTarget = sf_ap_equip_raw_slot(sf_ap_item_base_type($item));
        if ($rawTarget === null) continue;
        $current = $equipped[$rawTarget] ?? null;
        if ($current === null || sf_ap_item_score($item) > sf_ap_item_score($current)) {
            $candidates[] = ['item' => $item, 'gain' => sf_ap_item_score($item) - ($current ? sf_ap_item_score($current) : 0),
                'target' => $rawTarget - 9];
        }
    }
    if (!$candidates) return null;
    usort($candidates, static fn(array $a, array $b): int => $b['gain'] <=> $a['gain']);
    $best = $candidates[0];
    return ['action' => 'playeritemmove',
        'args' => [2, (int) $best['item']['slot'] + 1, 1, (int) $best['target']],
        'reason' => 'equip a compatible backpack upgrade'];
}

/** @param array<string,mixed> $state @return array{action:string,args:array,reason:string}|null */
function sf_ap_shop_plan(array $state, bool $allowMushrooms, int $mushroomReserve = 0): ?array
{
    $bag = is_array($state['_backpack'] ?? null) ? $state['_backpack'] : [];
    $free = sf_ap_free_backpack_slot($bag);
    if ($free === null) return null;
    $equipment = is_array($state['_equipment'] ?? null) ? $state['_equipment'] : [];
    $equipped = [];
    foreach ($equipment as $item) $equipped[(int) ($item['slot'] ?? -1)] = $item;
    $offers = [];
    foreach ([[3, '_weapon_shop', 19], [4, '_magic_shop', 25]] as [$container, $key, $base]) {
        foreach (is_array($state[$key] ?? null) ? $state[$key] : [] as $item) {
            $silver = max(0, (int) ($item['value_silver'] ?? 0));
            $mush = max(0, (int) ($item['value_mush'] ?? 0)) % 256;
            if ($silver > (int) ($state['silver'] ?? 0) || $mush > (int) ($state['mush'] ?? 0)
                || ($mush > 0 && (int) ($state['mush'] ?? 0) - $mush < max(0, $mushroomReserve))
                || (!$allowMushrooms && $mush > 0)) continue;
            $isAlbum = (int) ($state['album'] ?? -1) < 0 && $container === 4
                && in_array((int) ($item['type'] ?? 0), [11, 13], true) && (int) ($item['item_id'] ?? 0) === 1;
            if ($isAlbum) {
                return ['action' => 'playeritemmove', 'args' => [$container, (int) $item['slot'] - $base, 2, $free + 1],
                    'reason' => 'buy the scrapbook from the magic shop'];
            }
            if (!sf_ap_item_is_compatible($item, (int) ($state['class'] ?? 1))) continue;
            $target = sf_ap_equip_raw_slot(sf_ap_item_base_type($item));
            if ($target === null) continue;
            $gain = sf_ap_item_score($item) - (isset($equipped[$target]) ? sf_ap_item_score($equipped[$target]) : 0);
            if ($gain > 0) $offers[] = compact('container', 'base', 'item', 'gain');
        }
    }
    if (!$offers) return null;
    usort($offers, static fn(array $a, array $b): int => $b['gain'] <=> $a['gain']);
    $best = $offers[0];
    return ['action' => 'playeritemmove',
        'args' => [(int) $best['container'], (int) $best['item']['slot'] - (int) $best['base'], 2, $free + 1],
        'reason' => 'buy an affordable compatible equipment upgrade'];
}

/** @param array<string,mixed> $item @return array{container:int,slot:int}|null */
function sf_ap_item_protocol_source(array $item): ?array
{
    $slot = (int) ($item['slot'] ?? -1);
    if ($slot >= 0 && $slot <= 4) return ['container' => 2, 'slot' => $slot + 1];
    if ($slot >= 10 && $slot <= 19) return ['container' => 1, 'slot' => $slot - 9];
    return null;
}

function sf_ap_load_blacksmith_math(): bool
{
    if (!class_exists('Entity', false)) require_once __DIR__ . '/entity.php';
    if (!class_exists('Misc', false)) require_once __DIR__ . '/misc.php';
    if (!class_exists('Item', false)) require_once __DIR__ . '/item.php';
    if (!class_exists('blacksmith', false)) require_once __DIR__ . '/blacksmith.php';
    return class_exists('Item', false) && class_exists('blacksmith', false);
}

/** @param array<string,mixed> $state @return array{action:string,args:array,reason:string}|null */
function sf_ap_gem_insert_plan(array $state): ?array
{
    $gems = array_values(array_filter(
        is_array($state['_backpack'] ?? null) ? $state['_backpack'] : [],
        static fn(array $item): bool => sf_ap_item_base_type($item) === 15
            && (int) ($item['slot'] ?? -1) >= 0 && (int) ($item['slot'] ?? -1) <= 4
            && intdiv(max(0, (int) ($item['value_mush'] ?? 0)), 65536) > 0
    ));
    if (!$gems) return null;
    $targets = array_values(array_filter(
        is_array($state['_equipment'] ?? null) ? $state['_equipment'] : [],
        static function (array $item): bool {
            $type = max(0, (int) ($item['type'] ?? 0));
            $base = sf_ap_item_base_type($item);
            $socketCode = intdiv($type % 16777216, 65536);
            $gemValue = intdiv(max(0, (int) ($item['value_mush'] ?? 0)), 65536);
            return $base >= 1 && $base <= 10 && $base !== 2 && $socketCode > 0 && $gemValue === 0
                && (int) ($item['slot'] ?? -1) >= 10 && (int) ($item['slot'] ?? -1) <= 19;
        }
    ));
    if (!$targets) return null;
    usort($gems, static fn(array $a, array $b): int => (int) $b['value_mush'] <=> (int) $a['value_mush']);
    usort($targets, static fn(array $a, array $b): int => sf_ap_item_score($b) <=> sf_ap_item_score($a));
    return ['action' => 'playeritemmove',
        'args' => [2, (int) $gems[0]['slot'] + 1, 1, (int) $targets[0]['slot'] - 9],
        'reason' => 'socket the strongest available gem into equipped gear'];
}

/** @param array<string,mixed> $state @return array{action:string,args:array,reason:string}|null */
function sf_ap_blacksmith_socket_plan(array $state): ?array
{
    if ((int) ($state['lvl'] ?? 0) < 90 || !sf_ap_load_blacksmith_math()) return null;
    $hasGem = false;
    foreach (is_array($state['_backpack'] ?? null) ? $state['_backpack'] : [] as $item) {
        if (sf_ap_item_base_type($item) === 15
            && intdiv(max(0, (int) ($item['value_mush'] ?? 0)), 65536) > 0) {
            $hasGem = true;
            break;
        }
    }
    if (!$hasGem) return null;
    $resources = array_pad(array_map('intval', explode('/', (string) ($state['blacksmith'] ?? '0/0'))), 2, 0);
    $candidates = array_merge(
        is_array($state['_equipment'] ?? null) ? $state['_equipment'] : [],
        is_array($state['_backpack'] ?? null) ? $state['_backpack'] : []
    );
    $plans = [];
    foreach ($candidates as $item) {
        $base = sf_ap_item_base_type($item);
        $source = sf_ap_item_protocol_source($item);
        $type = max(0, (int) ($item['type'] ?? 0));
        if ($source === null || $base < 1 || $base > 10 || $base === 2 || $type % 16777216 > 65535) continue;
        try {
            $object = new Item($item, (int) ($state['class'] ?? 1));
            $price = (new blacksmith($object))->getData(0)['addsocket'] ?? [0, 0];
            $metal = (int) ceil((float) ($price[0] ?? 0));
            $arcane = (int) ceil((float) ($price[1] ?? 0));
            if ($metal <= 0 || $metal > $resources[0] || $arcane > $resources[1]) continue;
            $plans[] = ['item' => $item, 'source' => $source, 'score' => sf_ap_item_score($item)];
        } catch (Throwable $e) {
            continue;
        }
    }
    if (!$plans) return null;
    usort($plans, static fn(array $a, array $b): int => $b['score'] <=> $a['score']);
    $best = $plans[0];
    return ['action' => 'playeritemmove',
        'args' => [$best['source']['container'], $best['source']['slot'], 202, 0],
        'reason' => 'open a gem socket on valuable gear through the blacksmith'];
}

/** @param array<string,mixed> $state @return array{action:string,args:array,reason:string}|null */
function sf_ap_blacksmith_upgrade_plan(array $state): ?array
{
    if ((int) ($state['lvl'] ?? 0) < 90 || !sf_ap_load_blacksmith_math()) return null;
    $resources = array_pad(array_map('intval', explode('/', (string) ($state['blacksmith'] ?? '0/0'))), 2, 0);
    $candidates = array_merge(
        is_array($state['_equipment'] ?? null) ? $state['_equipment'] : [],
        is_array($state['_backpack'] ?? null) ? $state['_backpack'] : []
    );
    $plans = [];
    foreach ($candidates as $item) {
        $base = sf_ap_item_base_type($item);
        $source = sf_ap_item_protocol_source($item);
        if ($source === null || $base < 1 || $base > 10) continue;
        try {
            $current = blacksmith::getUpgradeLevelFromRaw($item);
            if ($current >= blacksmith::getMaxUpgradeLevel()) continue;
            $object = new Item($item, (int) ($state['class'] ?? 1));
            [$metal, $arcane] = (new blacksmith($object))->getUpgradePrice($item, $current);
            if ($metal <= 0 || $metal > $resources[0] || $arcane > $resources[1]) continue;
            $plans[] = ['item' => $item, 'source' => $source,
                'score' => sf_ap_item_score($item) + ((int) $item['slot'] >= 10 ? 1000000 : 0)];
        } catch (Throwable $e) {
            continue;
        }
    }
    if (!$plans) return null;
    usort($plans, static fn(array $a, array $b): int => $b['score'] <=> $a['score']);
    $best = $plans[0];
    return ['action' => 'playeritemmove',
        'args' => [$best['source']['container'], $best['source']['slot'], 204, 0],
        'reason' => 'upgrade valuable gear with earned blacksmith resources'];
}

/** @return list<int> */
function sf_ap_pet_levels(array $state): array
{
    $raw = trim((string) ($state['pets'] ?? ''));
    if ($raw === '') return array_fill(0, 100, 0);
    $levels = array_map('intval', explode('/', $raw));
    return array_pad(array_slice($levels, 0, 100), 100, 0);
}

/** @param array<string,mixed> $state @return array{action:string,args:array,reason:string}|null */
function sf_ap_pet_feed_plan(array $state): ?array
{
    $levels = sf_ap_pet_levels($state);
    $fed = json_decode((string) ($state['petsFed'] ?? ''), true);
    if (!is_array($fed)) $fed = [];
    $today = sf_ap_day_marker(time());
    $foods = [(int) ($state['food_black'] ?? 0), (int) ($state['food_orange'] ?? 0),
        (int) ($state['food_green'] ?? 0), (int) ($state['food_red'] ?? 0), (int) ($state['food_blue'] ?? 0)];
    $eligible = [];
    foreach ($levels as $index => $level) {
        $color = intdiv($index, 20);
        $history = is_array($fed[$index] ?? null) ? $fed[$index] : [0, -1];
        $used = (int) ($history[1] ?? -1) === $today ? (int) ($history[0] ?? 0) : 0;
        if ($level > 0 && $level < 100 && ($foods[$color] ?? 0) > 0 && $used < 3) $eligible[] = $index + 1;
    }
    if (!$eligible) return null;
    $pet = $eligible[array_rand($eligible)];
    return ['action' => 'playerpetfeed', 'args' => [$pet], 'reason' => 'feed an owned pet within its daily limit'];
}

/** @param array<string,mixed> $state @return array{action:string,args:array,reason:string}|null */
function sf_ap_pet_dungeon_plan(array $state): ?array
{
    $levels = sf_ap_pet_levels($state);
    $progress = array_map('intval', explode('/', (string) ($state['petsDung'] ?? '')));
    $progress = array_pad($progress, 5, 0);
    $plans = [];
    for ($place = 1; $place <= 5; $place++) {
        if ($progress[$place - 1] >= 20) continue;
        $bestPet = 0;
        $bestLevel = 0;
        for ($index = ($place - 1) * 20; $index < $place * 20; $index++) {
            if (($levels[$index] ?? 0) > $bestLevel) {
                $bestLevel = (int) $levels[$index];
                $bestPet = $index + 1;
            }
        }
        if ($bestPet > 0) $plans[] = [$place, $progress[$place - 1] + 1, $bestPet];
    }
    if (!$plans) return null;
    $pick = $plans[array_rand($plans)];
    return ['action' => 'petsdungeonfight', 'args' => [0, $pick[0], $pick[1], $pick[2]],
        'reason' => 'fight the next available pet dungeon opponent'];
}

/** @param array<string,mixed> $state @return array{action:string,args:array,reason:string}|null */
function sf_ap_pet_pvp_plan(array $state, int $now): ?array
{
    $pvp = json_decode((string) ($state['petsPvP'] ?? ''), true);
    if (!is_array($pvp) || !is_array($pvp[0] ?? null) || (int) ($pvp[0][0] ?? 0) <= 0) return null;
    $days = is_array($pvp[1] ?? null) ? $pvp[1] : [];
    $levels = sf_ap_pet_levels($state);
    $today = sf_ap_day_marker($now);
    $classes = [];
    for ($class = 1; $class <= 5; $class++) {
        $owned = array_sum(array_slice($levels, ($class - 1) * 20, 20)) > 0;
        if ($owned && (int) ($days[$class - 1] ?? -1) !== $today) $classes[] = $class;
    }
    if (!$classes) return null;
    return ['action' => 'petspvpfight', 'args' => [0, 0, $classes[array_rand($classes)]],
        'reason' => 'use an available daily pet pvp attack'];
}

function sf_ap_load_game_rules(): void
{
    if (!class_exists('Entity', false)) require_once __DIR__ . '/entity.php';
    if (!class_exists('Fortress', false)) require_once __DIR__ . '/fortress.php';
    if (!class_exists('Player', false)) require_once __DIR__ . '/player.php';
    if (!class_exists('Achievements', false)) require_once __DIR__ . '/achievments.php';
    if (!class_exists('Account', false)) require_once __DIR__ . '/account.php';
    if (!class_exists('Underworld', false)) require_once __DIR__ . '/underworld.php';
}

/** @param array<string,mixed> $state @return array{action:string,args:array,reason:string}|null */
function sf_ap_fortress_plan(array $state, int $now, bool $hasBagRoom): ?array
{
    sf_ap_load_game_rules();
    $plans = [];
    if ((int) ($state['safe_wood'] ?? 0) > 0 || (int) ($state['safe_stone'] ?? 0) > 0) {
        $plans[] = ['action' => 'fortressgathertreasure',
            'args' => [max(0, (int) ($state['safe_wood'] ?? 0)), max(0, (int) ($state['safe_stone'] ?? 0))],
            'reason' => 'move secret-depot resources into fortress storage'];
    }
    foreach ([[1, 'b2', 'gather1'], [2, 'b3', 'gather2'], [3, 'b5', 'gather3']] as [$kind, $building, $gather]) {
        if ((int) ($state[$building] ?? 0) > 0 && ((int) ($state[$gather] ?? 0) <= 0
            || (int) $state[$gather] <= $now - 900)) {
            $plans[] = ['action' => 'fortressgather', 'args' => [$kind], 'reason' => 'collect generated fortress resources'];
        }
    }
    if ((int) ($state['dig_start'] ?? 0) <= 0 && (int) ($state['b4'] ?? 0) > 0 && $hasBagRoom) {
        $price = Fortress::getSearchGemPrice((int) $state['b4']);
        if (is_array($price) && (int) $price[1] <= (int) ($state['silver'] ?? 0)
            && (int) $price[2] <= (int) ($state['wood'] ?? 0) && (int) $price[3] <= (int) ($state['stone'] ?? 0)) {
            $plans[] = ['action' => 'fortressgemstonestart', 'args' => [], 'reason' => 'start an affordable fortress gem search'];
        }
    }
    if ((int) ($state['build_id'] ?? 0) <= 0) {
        $builds = [];
        for ($id = 0; $id <= 13; $id++) {
            $level = max(0, (int) ($state['b' . $id] ?? 0));
            if ($level >= (int) Fortress::getMaxLevel($id)) continue;
            $price = Fortress::getUpgradePriceNew($id, $level);
            if (!is_array($price) || count($price) < 3) continue;
            if ((int) $price[0] <= (int) ($state['silver'] ?? 0) && (int) $price[1] <= (int) ($state['wood'] ?? 0)
                && (int) $price[2] <= (int) ($state['stone'] ?? 0)) {
                $builds[] = ['id' => $id, 'cost' => (int) $price[0] + (int) $price[1] + (int) $price[2]];
            }
        }
        if ($builds) {
            usort($builds, static fn(array $a, array $b): int => $a['cost'] <=> $b['cost']);
            $plans[] = ['action' => 'fortressbuildstart', 'args' => [$builds[0]['id'] + 1],
                'reason' => 'start an affordable fortress building upgrade'];
        }
    }
    if ((int) ($state['u1'] ?? 0) > 0) {
        if ((int) ($state['enemyid'] ?? 0) > 0) {
            $plans[] = ['action' => 'fortressattack', 'args' => [max(1, (int) $state['u1'])],
                'reason' => 'attack the selected fortress opponent with available soldiers'];
        } else {
            $plans[] = ['action' => 'fortressenemy', 'args' => [0], 'reason' => 'find a normal fortress opponent'];
        }
    }
    foreach ([1 => [1, 7], 2 => [3, 6], 3 => [2, 8]] as $clientUnit => [$dbUnit, $building]) {
        $capacity = max(0, (int) ($state['b' . $building] ?? 0)) * 3;
        $room = $capacity - (int) ($state['u' . $dbUnit] ?? 0) - (int) ($state['ut' . $dbUnit] ?? 0);
        $unitLevel = max(0, (int) ($state['ul' . $dbUnit] ?? 0));
        if ($room > 0 && $unitLevel > 0) {
            $qty = min(3, $room);
            $price = Fortress::getUnitTrainPrice($dbUnit, $unitLevel);
            if (is_array($price) && (int) $price[2] * $qty <= (int) ($state['wood'] ?? 0)
                && (int) $price[3] * $qty <= (int) ($state['stone'] ?? 0)) {
                $plans[] = ['action' => 'fortressbuildunitstart', 'args' => [$clientUnit, $qty, 0],
                    'reason' => 'train fortress units within army capacity'];
            }
        }
        if ($unitLevel > 0 && $unitLevel < 20) {
            $price = Fortress::getUnitUpgradePrice($dbUnit, $unitLevel);
            if (is_array($price) && (int) $price[0] <= (int) ($state['wood'] ?? 0)
                && (int) $price[1] <= (int) ($state['stone'] ?? 0)) {
                $plans[] = ['action' => 'fortressupgrade', 'args' => [$clientUnit],
                    'reason' => 'upgrade an affordable fortress unit type'];
            }
        }
    }
    return $plans ? $plans[array_rand($plans)] : null;
}

/** @param array<string,mixed> $state @return array{action:string,args:array,reason:string}|null */
function sf_ap_underworld_plan(PDO $db, array $state, int $now): ?array
{
    sf_ap_load_game_rules();
    $plans = [];
    foreach ([[1, 'gold', 'uw_gather1'], [2, 'extractor', 'uw_gather2'], [3, 'time', 'uw_gather3']] as [$kind, $building, $gather]) {
        if ((int) ($state[$building] ?? 0) > 0 && ((int) ($state[$gather] ?? 0) <= 0
            || (int) $state[$gather] <= $now - 900)) {
            $plans[] = ['action' => 'underworldgather', 'args' => [$kind], 'reason' => 'collect generated underworld resources'];
        }
    }
    if ((int) ($state['uw_build_id'] ?? 0) <= 0) {
        $reflection = new ReflectionClass(Underworld::class);
        /** @var Underworld $rules */
        $rules = $reflection->newInstanceWithoutConstructor();
        $builds = [];
        foreach ([1 => 'heart', 2 => 'gate', 3 => 'gold', 4 => 'extractor', 5 => 'goblin',
            6 => 'torture', 7 => 'gladiator', 8 => 'troll', 9 => 'time', 10 => 'keeper'] as $id => $field) {
            $level = max(0, (int) ($state[$field] ?? 0));
            if ($level >= 15) continue;
            $price = $rules->getBuildingPrice($id, $level + 1);
            if (is_array($price) && (int) $price[0] <= (int) ($state['silver'] ?? 0)
                && (int) $price[1] <= (int) ($state['soul'] ?? 0)) {
                $builds[] = ['id' => $id, 'cost' => (int) $price[0] + (int) $price[1]];
            }
        }
        if ($builds) {
            usort($builds, static fn(array $a, array $b): int => $a['cost'] <=> $b['cost']);
            $plans[] = ['action' => 'underworldbuildstart', 'args' => [$builds[0]['id']],
                'reason' => 'start an affordable underworld building upgrade'];
        }
    }
    if ((int) ($state['gate'] ?? 0) > 0 && (int) ($state['lured'] ?? 0) < (int) $state['gate']) {
        $enemy = sf_ap_find_underworld_enemy($db, (int) ($state['ID'] ?? 0), (int) ($state['lvl'] ?? 1));
        if ($enemy !== null) $plans[] = ['action' => 'underworldattack', 'args' => [$enemy],
            'reason' => 'lure and fight a normal underworld opponent'];
    }
    $reflection = new ReflectionClass(Underworld::class);
    /** @var Underworld $rules */
    $rules = $reflection->newInstanceWithoutConstructor();
    $rules->owner = (int) ($state['ID'] ?? 0);
    $rules->data = $state;
    foreach ([1 => 'goblin', 2 => 'troll', 3 => 'keeper'] as $unit => $building) {
        if ((int) ($state[$building] ?? 0) <= 0) continue;
        $price = $rules->getUnitUpgradePrice($unit);
        if (is_array($price) && (int) $price[0] <= (int) ($state['silver'] ?? 0)
            && (int) $price[1] <= (int) ($state['soul'] ?? 0)) {
            $plans[] = ['action' => 'underworldupgradeunit', 'args' => [$unit],
                'reason' => 'upgrade an affordable underworld unit'];
        }
    }
    return $plans ? $plans[array_rand($plans)] : null;
}

function sf_ap_find_underworld_enemy(PDO $db, int $playerId, int $level): ?int
{
    $low = max(1, $level - 25);
    $high = max($low, $level + 25);
    $st = $db->prepare('SELECT ID FROM players WHERE ID<>:id AND perm=0 AND banned=0 AND lvl BETWEEN :low AND :high ORDER BY RAND() LIMIT 1');
    $st->execute([':id' => $playerId, ':low' => $low, ':high' => $high]);
    $id = (int) $st->fetchColumn();
    if ($id <= 0) {
        $st = $db->prepare('SELECT ID FROM players WHERE ID<>:id AND perm=0 AND banned=0 ORDER BY ABS(lvl-:lvl),RAND() LIMIT 1');
        $st->execute([':id' => $playerId, ':lvl' => $level]);
        $id = (int) $st->fetchColumn();
    }
    return $id > 0 ? $id : null;
}

/** @param array<string,mixed> $state @return array{action:string,args:array,reason:string}|null */
function sf_ap_guild_declaration_plan(PDO $db, array $state): ?array
{
    $plans = [];
    if ((int) ($state['silver'] ?? 0) >= 1000000 && (int) ($state['guild_dungeon'] ?? 150) < 150) {
        $plans[] = ['action' => 'groupraiddeclare', 'args' => [1000000], 'reason' => 'declare an affordable guild raid as leader'];
    }
    if ((int) ($state['silver'] ?? 0) >= 50000) {
        $st = $db->prepare('SELECT g.ID FROM guilds g WHERE g.ID<>:guild
            AND EXISTS (SELECT 1 FROM players p WHERE p.guild=g.ID)
            AND NOT EXISTS (SELECT 1 FROM guildfights f WHERE f.guildDefender=g.ID)
            ORDER BY RAND() LIMIT 1');
        $st->execute([':guild' => (int) $state['guild']]);
        $target = (int) $st->fetchColumn();
        if ($target > 0) $plans[] = ['action' => 'groupattackdeclare', 'args' => [$target],
            'reason' => 'declare a normal guild war as leader'];
    }
    return $plans ? $plans[array_rand($plans)] : null;
}

function sf_ap_find_joinable_guild(PDO $db, int $level): ?string
{
    try {
        $st = $db->prepare("SELECT g.name FROM guildslots gs INNER JOIN guilds g ON g.ID=gs.guildID
            WHERE gs.country=0 AND gs.minLvl<=:lvl
              AND (SELECT COUNT(*) FROM players p WHERE p.guild=g.ID) < 50
            ORDER BY RAND() LIMIT 1");
        $st->execute([':lvl' => $level]);
        $name = trim((string) $st->fetchColumn());
        return $name !== '' && !str_contains($name, '/') && !str_contains($name, '|') ? $name : null;
    } catch (Throwable $e) {
        return null;
    }
}

/** @param array<string,mixed> $state */
function sf_ap_find_arena_enemy_name(PDO $db, array $state): ?string
{
    $ids = array_values(array_filter(array_map('intval', [
        $state['arena_nme1'] ?? 0, $state['arena_nme2'] ?? 0, $state['arena_nme3'] ?? 0,
    ]), static fn(int $id): bool => $id > 0 && $id !== (int) ($state['ID'] ?? 0)));
    if (!$ids) return null;
    shuffle($ids);
    $st = $db->prepare('SELECT name FROM players WHERE ID=:id AND banned=0 LIMIT 1');
    foreach ($ids as $id) {
        $st->execute([':id' => $id]);
        $name = trim((string) $st->fetchColumn());
        if ($name !== '' && !str_contains($name, '/') && !str_contains($name, '|')) return $name;
    }
    return null;
}

function sf_ap_first_open_dungeon(string $raw): ?int
{
    $list = json_decode($raw, true);
    if (!is_array($list)) return null;
    $open = [];
    foreach ($list as $idx => $progress) {
        $p = (int) $progress;
        if ($p >= 0 && $p < 10) $open[] = (int) $idx;
    }
    if (!$open) return null;
    return $open[array_rand($open)];
}

/** @param array<string,mixed> $persona */
function sf_ap_choose_stat(int $class, array $persona): int
{
    $main = match ($class) {
        2, 5, 8, 9 => 2,
        3, 7 => 1,
        default => 0,
    };
    $roll = random_int(1, 100);
    if ($roll <= 55) return $main;
    if ($roll <= 82) return 3;
    if ($roll <= 94) return 4;
    return random_int(0, 4);
}

function sf_ap_stat_price(int $stat): ?int
{
    try {
        if (!class_exists('Account', false)) {
            require_once __DIR__ . '/entity.php';
            require_once __DIR__ . '/fortress.php';
            require_once __DIR__ . '/player.php';
            require_once __DIR__ . '/achievments.php';
            require_once __DIR__ . '/account.php';
        }
        if (!class_exists('Account', false) || $stat > 3151) {
            return null;
        }
        return (int) Account::getStatPrice(max(0, $stat));
    } catch (Throwable $e) {
        return null;
    }
}

/** @param list<array{weight:int,plan:array}> $choices */
function sf_ap_weighted_plan(array $choices, array $fallback): array
{
    $total = 0;
    foreach ($choices as $choice) $total += max(0, (int) $choice['weight']);
    if ($total <= 0) return $fallback;
    $roll = random_int(1, $total);
    foreach ($choices as $choice) {
        $roll -= max(0, (int) $choice['weight']);
        if ($roll <= 0) return $choice['plan'];
    }
    return $fallback;
}
