<?php
/**
 * God Mayhem ileri sistemleri: Favor, contracts, doctrines, seasons, relics,
 * Divine Trials. Mevcut 26 temel upgrade'in config'i ayri dosyada kalir.
 */
declare(strict_types=1);

return [
    'season' => [
        'epoch'                  => '2026-08-24 00:00:00',
        'days'                   => 28,
        'player_influence_cap'   => 500,
        'winner_bonus_devotion'  => 10,
    ],

    'worship' => [
        'favor'     => 3,
        'influence' => 1,
    ],

    'respec' => [
        'first_free'            => true,
        'later_cost_favor'      => 25,
        'cooldown_days'         => 7,
        'god_change_grace_days' => 7,
        'god_change_cost_favor' => 100,
        'god_change_cooldown_days' => 30,
    ],

    /* Bir oyuncu her ISO haftasinda yalniz bir kontrat secer ve bir kez alir. */
    'contracts' => [
        1 => [
            'vorlak_ramparts' => ['label' => 'Raise the Ramparts', 'metric' => 'fortresswon', 'target' => 5,  'tier' => 'hard',   'favor' => 50, 'influence' => 35, 'devotion' => 6],
            'vorlak_vigil'    => ['label' => 'Unbroken Vigil',    'metric' => 'fightswon',    'target' => 30, 'tier' => 'medium', 'favor' => 35, 'influence' => 20, 'devotion' => 4],
            'vorlak_labor'    => ['label' => 'Iron Labour',       'metric' => 'questsdone',   'target' => 40, 'tier' => 'easy',   'favor' => 20, 'influence' => 10, 'devotion' => 2],
        ],
        2 => [
            'ysmea_bargains'  => ['label' => 'Forty Bargains',    'metric' => 'questsdone',   'target' => 40, 'tier' => 'easy',   'favor' => 20, 'influence' => 10, 'devotion' => 2],
            'ysmea_rivals'    => ['label' => 'Outbid the Rivals', 'metric' => 'fightswon',    'target' => 30, 'tier' => 'medium', 'favor' => 35, 'influence' => 20, 'devotion' => 4],
            'ysmea_estates'   => ['label' => 'Claim New Estates', 'metric' => 'fortresswon',  'target' => 5,  'tier' => 'hard',   'favor' => 50, 'influence' => 35, 'devotion' => 6],
        ],
        3 => [
            'kaerun_blood'    => ['label' => 'Blood on the Sand', 'metric' => 'fightswon',    'target' => 30, 'tier' => 'medium', 'favor' => 35, 'influence' => 20, 'devotion' => 4],
            'kaerun_challenge'=> ['label' => 'Answer the Challenge','metric'=> 'questsdone',   'target' => 40, 'tier' => 'easy',   'favor' => 20, 'influence' => 10, 'devotion' => 2],
            'kaerun_conquest' => ['label' => 'Conquest of Stone', 'metric' => 'fortresswon',  'target' => 5,  'tier' => 'hard',   'favor' => 50, 'influence' => 35, 'devotion' => 6],
        ],
        4 => [
            'nyxaril_depths'  => ['label' => 'Walk the Depths',    'metric' => 'questsdone',   'target' => 40, 'tier' => 'easy',   'favor' => 20, 'influence' => 10, 'devotion' => 2],
            'nyxaril_hunters' => ['label' => 'Silence the Hunters','metric' => 'fightswon',    'target' => 30, 'tier' => 'medium', 'favor' => 35, 'influence' => 20, 'devotion' => 4],
            'nyxaril_claims'  => ['label' => 'Claims Below',       'metric' => 'fortresswon',  'target' => 5,  'tier' => 'hard',   'favor' => 50, 'influence' => 35, 'devotion' => 6],
        ],
        5 => [
            'thelune_rounds'  => ['label' => 'Another Round',      'metric' => 'questsdone',   'target' => 40, 'tier' => 'easy',   'favor' => 20, 'influence' => 10, 'devotion' => 2],
            'thelune_tales'   => ['label' => 'Tales of Victory',   'metric' => 'fightswon',    'target' => 30, 'tier' => 'medium', 'favor' => 35, 'influence' => 20, 'devotion' => 4],
            'thelune_cellar'  => ['label' => 'Guard the Cellar',   'metric' => 'fortresswon',  'target' => 5,  'tier' => 'hard',   'favor' => 50, 'influence' => 35, 'devotion' => 6],
        ],
    ],

    /* Normal dugumler 3 seviye; iki normal dugum max olmadan capstone acilmaz. */
    'doctrines' => [
        'vorlak_iron_labor' => ['god_id'=>1,'label'=>'Iron Labour','branch'=>'Industry','max_level'=>3,'costs'=>[10,20,30],'bonuses'=>['fort_res_speed'=>2,'cityguard_gold'=>2]],
        'vorlak_stone_oath' => ['god_id'=>1,'label'=>'Stone Oath','branch'=>'Defence','max_level'=>3,'costs'=>[10,20,30],'bonuses'=>['fort_res_amount'=>3,'resist_monster'=>1]],
        'vorlak_unbroken'   => ['god_id'=>1,'label'=>'The Unbroken Wall','branch'=>'Capstone','max_level'=>1,'costs'=>[100],'bonuses'=>['base_stats'=>3,'resist_player'=>2],'requires'=>['vorlak_iron_labor'=>3,'vorlak_stone_oath'=>3],'exclusive_group'=>'vorlak_capstone'],
        'vorlak_foundry'    => ['god_id'=>1,'label'=>'The Eternal Foundry','branch'=>'Capstone','max_level'=>1,'costs'=>[100],'bonuses'=>['fort_res_amount'=>8,'goldpit_speed'=>4],'requires'=>['vorlak_iron_labor'=>3,'vorlak_stone_oath'=>3],'exclusive_group'=>'vorlak_capstone'],

        'ysmea_gilded_hand' => ['god_id'=>2,'label'=>'Gilded Hand','branch'=>'Trade','max_level'=>3,'costs'=>[10,20,30],'bonuses'=>['tavern_gold'=>2,'item_sell_gold'=>2]],
        'ysmea_interest'    => ['god_id'=>2,'label'=>'Quiet Interest','branch'=>'Fortune','max_level'=>3,'costs'=>[10,20,30],'bonuses'=>['goldpit_amount'=>4,'arena_money'=>2]],
        'ysmea_ledger'      => ['god_id'=>2,'label'=>'The Lucky Ledger','branch'=>'Capstone','max_level'=>1,'costs'=>[100],'bonuses'=>['cityguard_gold'=>6,'goldpit_speed'=>3],'requires'=>['ysmea_gilded_hand'=>3,'ysmea_interest'=>3],'exclusive_group'=>'ysmea_capstone'],
        'ysmea_golden_rule' => ['god_id'=>2,'label'=>'The Golden Rule','branch'=>'Capstone','max_level'=>1,'costs'=>[100],'bonuses'=>['tavern_gold'=>6,'item_sell_gold'=>4],'requires'=>['ysmea_gilded_hand'=>3,'ysmea_interest'=>3],'exclusive_group'=>'ysmea_capstone'],

        'kaerun_training'   => ['god_id'=>3,'label'=>'Blood Training','branch'=>'Might','max_level'=>3,'costs'=>[10,20,30],'bonuses'=>['damage'=>1,'base_stats'=>1]],
        'kaerun_tribute'    => ['god_id'=>3,'label'=>'Victor Tribute','branch'=>'Glory','max_level'=>3,'costs'=>[10,20,30],'bonuses'=>['arena_money'=>2,'fort_fight_honor'=>1]],
        'kaerun_crown'      => ['god_id'=>3,'label'=>'The Crimson Crown','branch'=>'Capstone','max_level'=>1,'costs'=>[100],'bonuses'=>['damage'=>3,'resist_player'=>2],'requires'=>['kaerun_training'=>3,'kaerun_tribute'=>3],'exclusive_group'=>'kaerun_capstone'],
        'kaerun_banner'     => ['god_id'=>3,'label'=>'Banner of Champions','branch'=>'Capstone','max_level'=>1,'costs'=>[100],'bonuses'=>['arena_rune_speed'=>6,'arena_money'=>6],'requires'=>['kaerun_training'=>3,'kaerun_tribute'=>3],'exclusive_group'=>'kaerun_capstone'],

        'nyxaril_extract'   => ['god_id'=>4,'label'=>'Deep Extraction','branch'=>'Depths','max_level'=>3,'costs'=>[10,20,30],'bonuses'=>['uw_extract_speed'=>2,'uw_extract_amount'=>3]],
        'nyxaril_delver'    => ['god_id'=>4,'label'=>'Patient Delver','branch'=>'Secrets','max_level'=>3,'costs'=>[10,20,30],'bonuses'=>['dungeon_exp'=>2,'goldpit_speed'=>2]],
        'nyxaril_bond'      => ['god_id'=>4,'label'=>'The Abyssal Bond','branch'=>'Capstone','max_level'=>1,'costs'=>[100],'bonuses'=>['companion_damage'=>3,'companion_resist'=>3],'requires'=>['nyxaril_extract'=>3,'nyxaril_delver'=>3],'exclusive_group'=>'nyxaril_capstone'],
        'nyxaril_vein'      => ['god_id'=>4,'label'=>'The Endless Vein','branch'=>'Capstone','max_level'=>1,'costs'=>[100],'bonuses'=>['uw_extract_amount'=>8,'goldpit_amount'=>8],'requires'=>['nyxaril_extract'=>3,'nyxaril_delver'=>3],'exclusive_group'=>'nyxaril_capstone'],

        'thelune_road'      => ['god_id'=>5,'label'=>'The Long Road','branch'=>'Adventure','max_level'=>3,'costs'=>[10,20,30],'bonuses'=>['tavern_exp'=>2,'dungeon_exp'=>1]],
        'thelune_mug'       => ['god_id'=>5,'label'=>'The Full Mug','branch'=>'Tavern','max_level'=>3,'costs'=>[10,20,30],'bonuses'=>['tavern_gold'=>2,'tavern_honor'=>1]],
        'thelune_fortune'   => ['god_id'=>5,'label'=>'Merry Fortune','branch'=>'Capstone','max_level'=>1,'costs'=>[100],'bonuses'=>['quest_mushroom'=>1],'requires'=>['thelune_road'=>3,'thelune_mug'=>3],'exclusive_group'=>'thelune_capstone'],
        'thelune_feast'     => ['god_id'=>5,'label'=>'The Endless Feast','branch'=>'Capstone','max_level'=>1,'costs'=>[100],'bonuses'=>['tavern_exp'=>5,'tavern_gold'=>5],'requires'=>['thelune_road'=>3,'thelune_mug'=>3],'exclusive_group'=>'thelune_capstone'],
    ],

    /* Etkiler rank basina uygulanir. Negatif degerler bilincli trade-off'tur. */
    'relics' => [
        'iron_sigil'       => ['label'=>'Iron Sigil','god_id'=>1,'bonuses'=>['resist_monster'=>3,'damage'=>-1]],
        'fortress_standard'=> ['label'=>'Fortress Standard','god_id'=>1,'bonuses'=>['fort_res_amount'=>5,'arena_money'=>-1]],
        'coin_idol'        => ['label'=>'Idol of Quiet Coin','god_id'=>2,'bonuses'=>['goldpit_amount'=>5,'base_stats'=>-1]],
        'gilded_dice'      => ['label'=>'Gilded Dice','god_id'=>2,'bonuses'=>['item_sell_gold'=>4,'resist_monster'=>-1]],
        'blood_charm'      => ['label'=>'Bloodlit Charm','god_id'=>3,'bonuses'=>['damage'=>3,'resist_player'=>-1]],
        'arena_chain'      => ['label'=>'Chain of Champions','god_id'=>3,'bonuses'=>['arena_money'=>4,'cityguard_gold'=>-1]],
        'abyss_lantern'    => ['label'=>'Abyss Lantern','god_id'=>4,'bonuses'=>['dungeon_exp'=>4,'tavern_gold'=>-1]],
        'companion_talisman'=>['label'=>'Talisman of the Deep','god_id'=>4,'bonuses'=>['companion_damage'=>4,'companion_resist'=>2,'base_stats'=>-1]],
        'tavern_stein'     => ['label'=>'Thelune\'s Stein','god_id'=>5,'bonuses'=>['tavern_exp'=>4,'dungeon_exp'=>-1]],
        'pilgrim_boots'    => ['label'=>'Pilgrim Boots','god_id'=>5,'bonuses'=>['tavern_gold'=>3,'fort_res_speed'=>-1]],
    ],

    'trials' => [
        'daily_attempts' => 3,
        'max_relic_rank' => 3,
        'stages' => [
            1 => ['name'=>'The Kneeling Gate', 'hp_scale'=>0.78, 'damage_scale'=>0.74, 'favor'=>5,  'influence'=>3],
            2 => ['name'=>'The Oathkeeper',    'hp_scale'=>0.92, 'damage_scale'=>0.88, 'favor'=>8,  'influence'=>5],
            3 => ['name'=>'The Gilded Judge',  'hp_scale'=>1.05, 'damage_scale'=>1.00, 'favor'=>12, 'influence'=>8],
            4 => ['name'=>'The Blood Oracle',  'hp_scale'=>1.20, 'damage_scale'=>1.12, 'favor'=>18, 'influence'=>12],
            5 => ['name'=>'The Empty Throne',  'hp_scale'=>1.38, 'damage_scale'=>1.25, 'favor'=>30, 'influence'=>20],
        ],
        'relic_rewards' => [
            1 => [3=>'iron_sigil',        5=>'fortress_standard'],
            2 => [3=>'coin_idol',         5=>'gilded_dice'],
            3 => [3=>'blood_charm',       5=>'arena_chain'],
            4 => [3=>'abyss_lantern',     5=>'companion_talisman'],
            5 => [3=>'tavern_stein',      5=>'pilgrim_boots'],
        ],
    ],
];
