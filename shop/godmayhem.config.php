<?php
/**
 * shop/godmayhem.config.php — GOD MAYHEM yapılandırması
 * (ROADMAP Web Shop md.6 — "BÜYÜK, kendi fazını hak ediyor")
 *
 * Ayrı dosya: upgrade tablosu 29 kalem, shop/config.php'yi şişirmesin.
 *
 * ─── PUAN ("Devotion") ──────────────────────────────────────────────────
 * Kullanıcı kararı (2026-07-20): "Ne kadar mantar satın aldığın, Web Shop'ta ne
 * kadar harcadığın, oyun içinde kaç görev yaptığın, kaç honor kazandığın vb.
 * oyun içinde yapılan her hareket etkileyecek ve geliştirmek KOLAY OLMAYACAK."
 *
 * ⚠️ Formül UYDURULMADI — yalnızca DB'de GERÇEKTEN tutulan ömür-boyu sayaçlar:
 *     players.questsdone · players.fightswon · players.fortresswon
 *     players.maxhonor   · players.lvl
 *     sf_contrib_total()            → onaylanmış gerçek bağış (kripto + hediye kartı, EUR)
 *     shop_res_daily                → web shop aktivitesi (gün gün birikir)
 *
 * Puan = KAZANILAN − HARCANAN. Kazanılan her istekte yeniden hesaplanır, yani
 * ayrı bir "puan bakiyesi" tutulmaz → sayaçla oynanmadıkça tutarsızlaşamaz.
 *
 * ⚠️ BİLİNEN EKSİK: "web shop'ta harcanan MANTAR" ömür boyu tutulmuyor (her sayfa
 *    kendi UPDATE'ini yapıyor). Şu an web shop katkısı `shop_res_daily` üzerinden
 *    ölçülüyor. Mantar harcaması da sayılacaksa players'a ömür-boyu bir sayaç
 *    eklenip her satın alma noktasında artırılmalı — ayrı iş olarak yapılmalı.
 */

declare(strict_types=1);

return [

    'min_level' => 500,   // kullanıcı: "Erişim: yalnızca lvl 500+"

    /* ─── MYSTIC LEVEL (2026-12, kullanıcı kararı) ───────────────────────────
       God Mayhem'in OYUNCUYA GÖRÜNEN adı artık "Mystic Level". Motor, tablolar
       (`god_mayhem*`) ve `gm_*` fonksiyonları AYNEN kaldı — oyun içi 26 bonus
       bağlantısı (`gm_mult`/`gm_bonus`) hiç değişmedi.
       `enabled` = true iken:
         · Puan kaynağı YALNIZ Mystic XP (bağış/görev/dövüş sayaçları sayılmaz).
         · Tanrı seçimi, sadakat düşüşü, en-güçlü-tanrı, kontrat/doctrine/relic/
           trial/sezon etkileri DEVRE DIŞI (tablolar silinmedi).
       Mystic XP: oyuncu `unlock_level`e ulaştıktan sonra kazandığı HER XP
       (seviye tavanında yanan XP dahil) `Account::addExp()` içinde buraya da yazılır.
       Mystic Level = floor(mystic_exp / xp_per_level); her seviye `points_per_level` puan.
       ⚠️ false yapılırsa eski God Mayhem davranışı birebir geri gelir. */
    'mystic' => [
        'enabled'          => true,
        'unlock_level'     => 393,
        'xp_per_level'     => 1500000000,
        'points_per_level' => 1,
        'reset_cost_mush'  => 500,
        'max_batch_levels' => 1000,   // tek istekte bir upgrade'e en fazla eklenebilecek seviye
    ],

    /* ─── Puan kazanım ağırlıkları ────────────────────────────────────────
       "1 puan için gereken miktar". Büyük sayı = daha zor.
       Kalibrasyon notu: lvl 1000 + 1 milyar alınmış altın olan bir oyuncu
       ~42 puanla başlar; tüm upgrade'lerin toplam maliyeti BİNLERCE puandır.
       Yani sistem bilerek uzun soluklu. Dengeyi buradan tek yerden ayarla. */
    'earn' => [
        'per_quest'        => 200,          // 1 puan / 200 tamamlanan görev
        'per_fight_won'    => 150,          // 1 puan / 150 kazanılan dövüş
        'per_fortress_won' => 50,           // 1 puan / 50 kale zaferi
        'per_maxhonor'     => 20000,        // 1 puan / 20.000 en yüksek honor
        'per_level'        => 25,           // 1 puan / 25 seviye
        'per_eur_donated'  => 0.5,          // 1 EUR = 2 puan (0.5 EUR başına 1)
        'per_shop_gold'    => 500000000,    // 1 puan / 500M web shop altını
    ],

    /* ─── 5 TANRI ─────────────────────────────────────────────────────────
       Kullanıcı: "Her tanrının kendi kişiliği olacak (diyalog/ton)."
       İsimler PLACEHOLDER — S&F evrenine ait değiller, istediğin gibi değiştir.
       `tone` alanı sadakat mesajlarında kullanılır (aşağıdaki `loyalty`). */
    'gods' => [
        1 => [
            'name'  => 'Vorlak the Unyielding',
            'title' => 'God of Iron Will',
            'tone'  => 'stern',
            'greet' => 'You kneel. Good. Strength is not given — it is taken, slowly.',
            'blurb' => 'Favours those who grind without complaint.',
        ],
        2 => [
            'name'  => 'Ysmea of the Quiet Coin',
            'title' => 'Goddess of Fortune',
            'tone'  => 'sly',
            'greet' => 'Ah, a new purse. Let us see how deep it runs, friend.',
            'blurb' => 'Smiles upon gold, trade and the well-timed bargain.',
        ],
        3 => [
            'name'  => 'Kaerun the Bloodlit',
            'title' => 'God of the Arena',
            'tone'  => 'fierce',
            'greet' => 'Another challenger. Bleed well and I may remember your name.',
            'blurb' => 'Rewards those who win, and forgets those who hide.',
        ],
        4 => [
            'name'  => 'Nyxaril the Patient',
            'title' => 'Keeper of the Deep',
            'tone'  => 'cryptic',
            'greet' => 'You came. They always come. Dig, and I shall watch.',
            'blurb' => 'Governs the underworld, the mines and what sleeps below.',
        ],
        5 => [
            'name'  => 'Thelune the Merry',
            'title' => 'Patron of the Tavern',
            'tone'  => 'warm',
            'greet' => 'Sit! Drink! Devotion tastes better with a full mug.',
            'blurb' => 'Blesses adventure, drink and the long road home.',
        ],
    ],

    /* ─── UPGRADE'LER (kullanıcı listesi BİREBİR) ──────────────────────────
       per_level : her seviyede eklenen değer
       max       : üst sınır (toplam)
       cost      : SEVİYE BAŞINA puan maliyeti
       unit      : '%' veya 'flat'
       max_level = max / per_level  (kodda hesaplanır)
       Bu tablodaki degerler oyuncuya VAAT'tir. Listede kalan 26 anahtarin oyun
       ici etkileri baglidir; etkisi baglanmadan yeni bir anahtar eklenmez. */
    /* Mystic sayfasındaki sekmeler (anahtar → başlık). Upgrade'in `cat` alanı buradan. */
    'mystic_categories' => [
        'tavern'     => 'Tavern',
        'combat'     => 'Combat',
        'arena'      => 'Arena & Dungeons',
        'fortress'   => 'Fortress',
        'underworld' => 'Underworld',
        'city'       => 'City & Trade',
        'companions' => 'Companions',
    ],

    'upgrades' => [
        'tavern_exp'        => ['label' => 'Tavern XP', 'cat' => 'tavern', 'icon' => 'mystic/tavern_xp.png', 'desc' => 'More base experience from tavern quests',              'per_level' => 2,   'max' => 100, 'cost' => 1,   'unit' => '%'],
        'tavern_gold'       => ['label' => 'Tavern gold', 'cat' => 'tavern', 'icon' => 'mystic/tavern_gold.png', 'desc' => 'More base gold from tavern quests',            'per_level' => 2,   'max' => 100, 'cost' => 1,   'unit' => '%'],
        'dungeon_exp'       => ['label' => 'Dungeon XP', 'cat' => 'arena', 'icon' => 'mystic/dungeon_xp.png', 'desc' => 'More experience from dungeon fights',             'per_level' => 1,   'max' => 100, 'cost' => 1,   'unit' => '%'],
        'arena_rune_speed'  => ['label' => 'Arena rune speed', 'cat' => 'arena', 'icon' => 'mystic/arena_manager_faster_rune.png', 'desc' => 'Faster rune gain from the Arena Manager',       'per_level' => 1,   'max' => 100, 'cost' => 1,   'unit' => '%'],
        'arena_money'       => ['label' => 'Arena money', 'cat' => 'arena', 'icon' => 'mystic/arena_manager_faster_money.png', 'desc' => 'More money from the Arena Manager',            'per_level' => 1,   'max' => 100, 'cost' => 1,   'unit' => '%'],
        'arena_money_time'  => ['label' => 'Arena money duration', 'cat' => 'arena', 'icon' => 'mystic/arena_manager_time_reducing.png', 'desc' => 'Less time until the Arena Manager pays out',   'per_level' => 0.5, 'max' => 50,  'cost' => 1,   'unit' => '%'],
        'base_stats'        => ['label' => 'Base attributes', 'cat' => 'combat', 'icon' => 'mystic/statistics.png', 'desc' => 'Higher base attributes for your character',        'per_level' => 1,   'max' => 100, 'cost' => 1,   'unit' => '%'],
        'resist_monster'    => ['label' => 'Resistance vs monsters', 'cat' => 'combat', 'icon' => 'mystic/resistance.png', 'desc' => 'Take less damage from monsters', 'per_level' => 0.5, 'max' => 50,  'cost' => 1,   'unit' => '%'],
        'resist_player'     => ['label' => 'Resistance vs players', 'cat' => 'combat', 'icon' => 'mystic/resistance.png', 'desc' => 'Take less damage from other players',  'per_level' => 0.5, 'max' => 50,  'cost' => 1,   'unit' => '%'],
        'damage'            => ['label' => 'Damage', 'cat' => 'combat', 'icon' => 'mystic/damage.png', 'desc' => 'Deal more damage in fights',                 'per_level' => 1,   'max' => 100, 'cost' => 1,   'unit' => '%',
                                'note' => 'Only visible in an actual fight, not in the preview.'],
        'fort_res_speed'    => ['label' => 'Fortress resource speed', 'cat' => 'fortress', 'icon' => 'mystic/mysticb_12.webp', 'desc' => 'Fortress buildings produce resources faster','per_level' => 1,   'max' => 100, 'cost' => 2,   'unit' => '%'],
        'fort_res_amount'   => ['label' => 'Fortress resource yield', 'cat' => 'fortress', 'icon' => 'mystic/mysticb_12.webp', 'desc' => 'Fortress buildings produce more resources','per_level' => 2,   'max' => 400, 'cost' => 1,   'unit' => '%'],
        'academy_exp'       => ['label' => 'Academy XP', 'cat' => 'fortress', 'icon' => 'mystic/mysticb_13.webp', 'desc' => 'More experience from the Fortress academy',             'per_level' => 1,   'max' => 300, 'cost' => 1,   'unit' => '%'],
        'academy_speed'     => ['label' => 'Academy speed', 'cat' => 'fortress', 'icon' => 'mystic/mysticb_13.webp', 'desc' => 'The Fortress academy produces experience faster',          'per_level' => 1,   'max' => 100, 'cost' => 2,   'unit' => '%'],
        'uw_extract_speed'  => ['label' => 'UW extractor speed', 'cat' => 'underworld', 'icon' => 'mystic/mysticb_11.webp', 'desc' => 'The Underworld soul extractor works faster',     'per_level' => 1,   'max' => 100, 'cost' => 2,   'unit' => '%'],
        'uw_extract_amount' => ['label' => 'UW extractor yield', 'cat' => 'underworld', 'icon' => 'mystic/mysticb_11.webp', 'desc' => 'The Underworld soul extractor yields more souls',     'per_level' => 2,   'max' => 400, 'cost' => 2,   'unit' => '%'],
        'goldpit_amount'    => ['label' => 'Gold Pit yield', 'cat' => 'underworld', 'icon' => 'mystic/mysticb_14.webp', 'desc' => 'More gold from the Underworld Gold Pit',         'per_level' => 1,   'max' => 400, 'cost' => 1,   'unit' => '%'],
        'goldpit_speed'     => ['label' => 'Gold Pit speed', 'cat' => 'underworld', 'icon' => 'mystic/mysticb_14.webp', 'desc' => 'The Underworld Gold Pit produces faster',         'per_level' => 1,   'max' => 100, 'cost' => 2,   'unit' => '%'],
        'tavern_honor'      => ['label' => 'Tavern honor', 'cat' => 'tavern', 'icon' => 'mystic/mysticb_15.webp', 'desc' => 'Extra honor from every tavern quest',           'per_level' => 1,   'max' => 5,   'cost' => 10,  'unit' => 'flat'],
        'cityguard_gold'    => ['label' => 'City Guard gold', 'cat' => 'city', 'icon' => 'mystic/mysticb_20.png', 'desc' => 'More gold from working as a City Guard',        'per_level' => 2.5, 'max' => 500, 'cost' => 1,   'unit' => '%'],
        'item_sell_gold'    => ['label' => 'Gold from sold items', 'cat' => 'city', 'icon' => 'mystic/mysticb_21.png', 'desc' => 'More gold from sold items (not potions or gems)',   'per_level' => 0.5, 'max' => 100, 'cost' => 1,   'unit' => '%'],
        'fort_fight_honor'  => ['label' => 'Fortress battle honor', 'cat' => 'fortress', 'icon' => 'mystic/mysticb_22.png', 'desc' => 'Extra honor from Fortress battles',  'per_level' => 1,   'max' => 9,   'cost' => 25,  'unit' => 'flat'],
        'quest_mushroom'    => ['label' => 'Tavern quest mushrooms', 'cat' => 'tavern', 'icon' => 'mystic/mysticb_23.png', 'desc' => 'Extra mushrooms from tavern quests', 'per_level' => 1,   'max' => 2,   'cost' => 200, 'unit' => 'flat'],
        'tavern_gold_cap'   => ['label' => 'Tavern gold cap', 'cat' => 'tavern', 'icon' => 'mystic/mysticb_24.png', 'desc' => 'Raises the gold limit of tavern quests',        'per_level' => 10000000, 'max' => 20000000, 'cost' => 200, 'unit' => 'flat'],
        /* ⛔ KALDIRILDI 2026-08-02 (kullanıcı kararı) — bu üç upgrade satın
           alınabiliyordu ama ETKİLERİ HİÇ BAĞLANMAMIŞTI. Yani oyuncu 2 mantar
           ödeyip karşılığında HİÇBİR ŞEY almıyordu — listede tutmak, kaldırmaktan
           daha zararlıydı.
             · advmatic_exp / advmatic_gold → Adventuromatic (Zaman Makinesi)
               ödül tarafı kodda YOK; bonus bağlanacak bir yer bulunmuyordu.
             · uw_unit_stats → `Underworld::getEntityStats()` çok çıkışlı switch
               döndürüyor; roadmap "şans hariç" diyor ama metot TEK birleşik
               `$stats` veriyor. Bu çelişki çözülmeden doğru bağlanamazdı.
           ⚠️ Kaldırmadan ÖNCE ölçüldü: `god_mayhem_upgrades` tablosunda üçü için
              de **0 oyuncu / 0 seviye** ⇒ kimsenin mantarı yanmadı, iade gerekmedi.
           ⚠️ Yeniden eklenecekse ÖNCE etkiyi bağla, sonra listeye koy. */
        'companion_damage'  => ['label' => 'Companion damage', 'cat' => 'companions', 'icon' => 'mystic/damage.png', 'desc' => 'Your companions deal more damage to monsters',       'per_level' => 0.5, 'max' => 50,  'cost' => 1,   'unit' => '%'],
        'companion_resist'  => ['label' => 'Companion resistance', 'cat' => 'companions', 'icon' => 'mystic/resistance.png', 'desc' => 'Your companions take less damage from monsters',   'per_level' => 0.5, 'max' => 50,  'cost' => 1,   'unit' => '%'],
    ],

    /* ─── SADAKAT ─────────────────────────────────────────────────────────
       Kullanıcı: "buff herkese değil, aktif upgrade yapanlara. Bir gün bile
       tapınmayı bırakan oyuncunun buff'ları YÜZDESEL DÜŞER ve tanrı tepki verir."

       `grace_days` gün boyunca tam güçte; sonra her gün `decay_per_day` kadar
       çarpan düşer, `floor_pct`'nin altına inmez. Yeni bir upgrade almak veya
       gunluk ibadeti yenilemek carpani aninda %100'e dondurur. */
    'loyalty' => [
        'grace_days'    => 1,     // upgrade almadan geçirilebilen gün
        'decay_per_day' => 10,    // sonraki her gün için -%10 çarpan
        'floor_pct'     => 40,    // en düşük çarpan
        'messages' => [           // tanrı tonu → terk edilme repliği
            'stern'   => 'You have not knelt today. Iron rusts, and so do you.',
            'sly'     => 'No offering? A shame. Favour is a coin like any other.',
            'fierce'  => 'You hid from the sand today. My blessing cools.',
            'cryptic' => 'The deep noticed your absence. It does not forget quickly.',
            'warm'    => 'You missed a round, friend. The mug is colder now.',
        ],
    ],

    /* ─── EN GÜÇLÜ TANRI ──────────────────────────────────────────────────
       Kullanıcı: "en çok upgrade alan tanrı 'En Güçlü Tanrı' olur ve onu
       seçenlere buff verir." Siralama ham level ile degil, takipcilerin yatirdigi
       Devotion ile yapilir; boylece farkli level maliyetleri esit agirlik sanilmaz.
       Buff config'deki gercek upgrade tavanini asamaz. */
    'strongest_god_bonus_pct' => 10,
];
