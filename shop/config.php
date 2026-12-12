<?php
/**
 * shop/config.php — WEB SHOP MERKEZİ YAPILANDIRMASI
 *
 * TÜM ürünler ve fiyatlar SADECE burada tanımlıdır. Sayfalar bu dosyadan okur;
 * fiyatı değiştirmek için tek yer burasıdır.
 *
 * NEDEN: Eski shop'ta fiyat hem PHP switch'inde hem HTML kartlarında ayrı yazılıydı ve
 * zamanla uyuşmazlık oluşmuştu (Bira III: kod 99 keserken ekranda 69 yazıyordu → oyuncudan
 * yazandan fazla mantar kesiliyordu). Bkz. DECISIONS D-15.
 *
 * EKONOMİ TEMELİ (2026-07-17):
 *   $dailyMushrooms = 10/gün + calendar 1-40 🍄  → oyuncu ~30 🍄/gün kazanıyor.
 *   İtemshop: 1.000 🍄 = 1.99€  (yaklaşık 500 🍄/€)
 *   Fiyatlar buna göre "kazanılabilir ama değerli" olacak şekilde ayarlandı.
 */

declare(strict_types=1);

return [

    /* ─── DUNGEON RESET (mantar) ─────────────────────────────────────────
       Eski: 1250/1250/1750/1750/1000 → oyuncunun ~2 aylık kazancıydı (çok pahalı). */
    'dungeons' => [
        /* ⚠️ N-6: beş zindanın BEŞİNE de aynı `dung.png` atanmıştı — mağazada
           beş ürün birbirinin AYNISI görünüyordu. Her zindanın kendi görseli
           zaten `shop/img/` altında duruyordu, kimse bağlamamıştı. */
        1 => ['price' => 300, 'kind' => 'light',   'icon' => 'd1.jpg'],
        2 => ['price' => 300, 'kind' => 'shadow',  'icon' => 'd2.png'],
        3 => ['price' => 400, 'kind' => 'tower',   'icon' => 'tower.jpg'],
        4 => ['price' => 400, 'kind' => 'twister', 'icon' => 'twister.jpg'],
        5 => ['price' => 250, 'kind' => 'idols',   'icon' => 'kammer.png'],
    ],

    /* ─── PORTRE (kozmetik → ucuz) ───────────────────────────────────── */
    'portrait_price' => 150,

    /* ─── TAVERNA (mantar) ───────────────────────────────────────────── */
    'tavern' => [
        // Bira reset — içilen birayı geri kazandırır (eski: 9/39/99)
        1  => ['price' => 5,   'kind' => 'beer',      'amount' => 1,     'icon' => 't1.png'],
        2  => ['price' => 20,  'kind' => 'beer',      'amount' => 5,     'icon' => 't2.png'],
        3  => ['price' => 50,  'kind' => 'beer',      'amount' => 10,    'icon' => 't3.png'],
        /* ⚠️ N-6: aşağıdaki üç grupta HER BOY aynı ikonu kullanıyordu
           (susuzluk 6×, şans parası 3×, kum saati 3×) → oyuncu küçük/orta/büyük
           paketi birbirinden ayıramıyordu. Artık boy büyüdükçe görsel de
           büyüyor/değişiyor; hepsi zaten arşivde vardı, kullanılmamıştı. */
        // Macera susuzluğu — ayıklık iksiri boyları (zayıf → normal → güçlü)
        4  => ['price' => 5,   'kind' => 'thirst',    'amount' => 20,    'icon' => 'tavern/sobriety_elixir_weak.png'],
        5  => ['price' => 10,  'kind' => 'thirst',    'amount' => 50,    'icon' => 'tavern/sobriety_elixir_weak.png'],
        6  => ['price' => 20,  'kind' => 'thirst',    'amount' => 100,   'icon' => 'tavern/sobriety_elixir_normal.png'],
        7  => ['price' => 35,  'kind' => 'thirst',    'amount' => 200,   'icon' => 'tavern/sobriety_elixir_normal.png'],
        8  => ['price' => 85,  'kind' => 'thirst',    'amount' => 500,   'icon' => 'tavern/sobriety_elixir_strong.png'],
        9  => ['price' => 165, 'kind' => 'thirst',    'amount' => 1000,  'icon' => 'tavern/sobriety_elixir_strong.png'],
        // Şans parası
        10 => ['price' => 1,   'kind' => 'luckycoin', 'amount' => 10,    'icon' => 'currency/luckycoin.png'],
        11 => ['price' => 8,   'kind' => 'luckycoin', 'amount' => 100,   'icon' => 'sf_icon_luckycoins.png'],
        12 => ['price' => 75,  'kind' => 'luckycoin', 'amount' => 1000,  'icon' => 'sf_icon-gluecksrad.png'],
        // Kum saati
        13 => ['price' => 3,   'kind' => 'hourglass', 'amount' => 10,    'icon' => 'itm17_3_1.png'],
        14 => ['price' => 25,  'kind' => 'hourglass', 'amount' => 100,   'icon' => 'hourglass.png'],
        15 => ['price' => 100, 'kind' => 'hourglass', 'amount' => 500,   'icon' => 'hourglasses.png'],
    ],

    /* ─── KAYNAKLAR (YENİ) — "oyundaki her para birimi mantarla alınabilmeli" ──
       Not: Odun/Taş kale deposuyla sınırlıdır; sayfa satın almadan önce kapasiteyi kontrol eder. */
    /* Fiyat LİNEER — ölçek indirimi YOK (kullanıcı 2026-07-18): fiyat = amount × birim,
       büyük paket orantılı (500K, 1000'in birim fiyatından ucuza gelmez). "Çok ucuz" taban:
       Wood/Stone 0.001🍄/adet · Metal ×2 · Souls ×3 · Arcane ×4. Tier 1K→100M.
       Günlük limit: oyuncu+kaynak başına günde max `resources_daily_limit` (aşağıda) → resources.php uygular. */
    'resources' => [
        'wood' => [
            'label' => 'Wood', 'icon' => 'wood.png', 'target' => 'fortress',
            'packs' => [ ['amount'=>1000,'price'=>1], ['amount'=>10000,'price'=>10], ['amount'=>100000,'price'=>100], ['amount'=>1000000,'price'=>1000], ['amount'=>10000000,'price'=>10000], ['amount'=>100000000,'price'=>100000] ],
        ],
        'stone' => [
            'label' => 'Stone', 'icon' => 'stone.png', 'target' => 'fortress',
            'packs' => [ ['amount'=>1000,'price'=>1], ['amount'=>10000,'price'=>10], ['amount'=>100000,'price'=>100], ['amount'=>1000000,'price'=>1000], ['amount'=>10000000,'price'=>10000], ['amount'=>100000000,'price'=>100000] ],
        ],
        'soul' => [
            'label' => 'Souls', 'icon' => 'soul.png', 'target' => 'underworld',
            'packs' => [ ['amount'=>1000,'price'=>3], ['amount'=>10000,'price'=>30], ['amount'=>100000,'price'=>300], ['amount'=>1000000,'price'=>3000], ['amount'=>10000000,'price'=>30000], ['amount'=>100000000,'price'=>300000] ],
        ],
        'metal' => [
            'label' => 'Metal', 'icon' => 'metal.png', 'target' => 'blacksmith',
            'packs' => [ ['amount'=>1000,'price'=>2], ['amount'=>10000,'price'=>20], ['amount'=>100000,'price'=>200], ['amount'=>1000000,'price'=>2000], ['amount'=>10000000,'price'=>20000], ['amount'=>100000000,'price'=>200000] ],
        ],
        'arcane' => [
            'label' => 'Arcane', 'icon' => 'arcane.png', 'target' => 'blacksmith',
            'packs' => [ ['amount'=>1000,'price'=>4], ['amount'=>10000,'price'=>40], ['amount'=>100000,'price'=>400], ['amount'=>1000000,'price'=>4000], ['amount'=>10000000,'price'=>40000], ['amount'=>100000000,'price'=>400000] ],
        ],
    ],
    'resources_daily_limit' => 100000000, // 100M / kaynak / gün (oyuncu başına) — resources.php uygular

    /* ─── STAT YÜKSELTME ──────────────────────────────────────────────────
       Eski: sabit 10.000.000 gold/puan → düşük seviyede imkânsız, yüksek seviyede bedava.
       Yeni: OYUNUN KENDİ FORMÜLÜ kullanılır (sf/entity.php getPriceForNextStat) →
       "Stat upgrade oyunla tamamiyle uyumlu olmalı" (kullanıcı isteği).
       Aşağıdaki çarpan 1.0 = oyunla birebir aynı fiyat. */
    'stats' => [
        'price_multiplier' => 1.0,
        'max_per_click'    => 100,   // tek seferde en fazla kaç puan
    ],

    /* ─── ALTIN SATIN ALMA (mantarla) — ROADMAP "Web Shop genişletme" md.2 ──
       Kullanıcı isteği: "Mantarla altın; 1 milyar altına kadar tier'lar, fiyat dengeli."

       FİYAT LİNEER (D-23 kararı — ölçek indirimi YOK):
           1 🍄 = 100.000 altın   →   1 milyar altın = 10.000 🍄
       Karşılaştırma: itemshop'ta 1.000 🍄 ≈ 1.99 € (D-14).

       ⚠️⚠️ BİRİM TUZAĞI (D-20'de 100 kat fazla kesim yaşandı):
       `players.silver` kolonu ALTINI 100 KATIYLA tutar (1 altın = 100 silver).
       Bu tablodaki `amount` değerleri ALTIN cinsindendir; DB'ye yazarken ×100 yapılır.
       Sayfa kodu bunu tek yerde yapar (gold.php), harness de doğrular. */
    /* ─── HELLEVATOR BİLETİ (ALTIN ile) — ROADMAP "Web Shop genişletme" md.1 ──
       Kullanıcı: "Hellevator fight'ına bilet gerekiyor, şu an 1🍄 ödeniyor. Onun
       yerine UYGUN bir GOLD fiyatıyla satılsın. Günlük 50 bilet hakkı. Her 5
       bilette fiyat artsın. Günlük hak sıfırlanınca fiyat da baştan başlasın."

       ⚠️⚠️ OYUN MOTORU KISITI (req.php:~1799 `syncHellevatorTickets`):
       Bilet havuzu `$hellevatorMaxTickets` (10) ile SINIRLI; fazlası bir sonraki
       istekte KIRPILIR. Bu yüzden satın alma havuzu yalnız **10'a kadar doldurur**.
       "Günlük 50" = gün içindeki TOPLAM alım hakkı (harcadıkça yeniden alınabilir),
       aynı anda elde tutulabilen bilet değil. Böylece req.php'ye dokunulmuyor.

       KADEMELİ FİYAT: kademe = floor(bugünAlınan / step_size)
                       fiyat  = base_gold + kademe × step_gold

       ★ 2026-08-09 FİYAT ARTIŞI (kullanıcı kararı): "bilet gold ile çok daha
         pahalı olsun, başlangıç 15 milyon". Eski değerler 25.000 / 15.000 idi —
         sunucudaki altın enflasyonunun yanında bedavaya yakındı.
         Eğri ŞEKLİ korunarak tamamı 600× ölçeklendi (25.000 → 15.000.000), böylece
         kademe artışının hissi aynı kaldı. 50 biletin günlük toplamı ≈ 2,775 milyar altın. */
    'hellevator_ticket' => [
        'base_gold'   => 15000000, // ilk kademe fiyatı (ALTIN — silver değil)
        'step_gold'   => 9000000,  // her kademede eklenen
        'step_size'   => 5,        // kaç bilette bir kademe artar
        'daily_limit' => 50,       // gün içinde alınabilecek TOPLAM bilet
    ],

    /* Holy Grail — scrapbook kilidi.
       Şartlar OYUNUN KENDİ ŞARTIYLA AYNI tutuldu (req.php:8646 / 11808):
       lvl>=85 + album>=1000. Kullanıcı kararı: shop bu şartı gevşetmez,
       yalnızca gem-mine koşusunu bekleme adımını atlatır. */
    'holygrail' => [
        'price_mush' => 5000,
        'min_level'  => 85,
        'min_album'  => 1000,
    ],

    /* Garantili epik ekipman + legendary gem (ROADMAP F-3).
       ★ İKİSİ DE OYUNUN KENDİ ÜRETİCİSİYLE yapılır — istatistik uydurulmaz:
         · ekipman: `Item::genItem($type, lvl, class, 0, 0, 'tower')`
           `place == 'tower'` iken üretici `epicChance = 100` yapıyor (sf/item.php:519-520)
           → oyunun kendi "garantili epik" yolu.
         · gem: `Item::genItem(15, lvl, class, $epicCa, $mineLvl)`
           legendary atışı `$GLOBALS['__sf_leg_gem_chance']` ile geçiliyor (sf/item.php:905-912);
           100 verilince legendary gem (item_id 36) GARANTİ olur.
           Değer formülü: (madenSeviyesi × 60) + epicCa + lvl/2 → `gem_mine_lvl` bunu belirler.
       ⚠️ Üretilen eşya ÇANTAYA (slot 0-4) konur; boş yer yoksa satış YAPILMAZ. */
    'epicgear' => [
        'price_mush'   => 900,
        'types'        => [1 => 'Weapon', 3 => 'Breastplate', 4 => 'Gloves',
                           5 => 'Boots', 6 => 'Amulet', 7 => 'Belt'],
    ],
    'perfectgem' => [
        'price_mush'   => 1200,
        'gem_mine_lvl' => 20,   // değer formülünde madenin seviyesi yerine geçer (en yüksek kademe)
        'epic_ca'      => 300,  // "hall of knights" karşılığı — gem istatistiğini yükseltir
    ],

    /* Dragon bineği (ROADMAP F-5). Kullanıcı kararı: yalnız DRAGON satılacak.
       Mekanik koddan doğrulandı:
         · `players.mount` (1-4) + `mount_time` (bitiş) — aktiflik: mount_time > now && mount > 0
         · hız çarpanı `[0.9, 0.8, 0.7, 0.5][mount-1]` → DRAGON = **4**, görev süresi ×0.5
         · in-game shop: aynı binekse `mount_time` UZATILIR, farklıysa DEĞİŞTİRİLİR (req.php:4798-4803)
       Sayfa bu davranışı BİREBİR izler. Süre HAFTA (604800 sn). */
    'mount' => [
        'id'      => 4,     // dragon — [0.9,0.8,0.7,0.5] dizisinde 4. sıra
        'packs'   => [
            1 => ['weeks' => 1,  'price' => 150],
            2 => ['weeks' => 4,  'price' => 500],
            3 => ['weeks' => 12, 'price' => 1300],
        ],
    ],

    /* Arena bekleme sıfırlama (ROADMAP F-9).
       Mekanik: dövüş sonrası `arena_time = CURRTIME + 600` (req.php:8985); bekleme
       bitene kadar yeni dövüş reddedilir (req.php:8978). Sıfırlama = arena_time'ı
       geçmişe çekmek. Client'a `playerSave[460]` ile gider → renew=1 şart. */
    'arena' => [
        'price_mush' => 15,
    ],

    /* Arena rün paketleri (ROADMAP F-8).
       `players.arena_rune` VARCHAR'da BÜYÜK SAYI olarak tutulur; toplama
       `sf_add_big_int_strings()` ile yapılır (req.php:12261 takvim ödülüyle aynı yol).
       ⚠️ Normal tamsayı toplaması KULLANILMAZ — taşma/hassasiyet kaybı olur.

       ★★ TAVAN (kullanıcı bildirdi 2026-07-21): rünün İŞE YARAR üst sınırı
       `settings.php` → `$arena_rune_math_cap` (varsayılan 1000). Bu sınırın ÜSTÜ
       ne ekranda görünür ne de üretim bonusuna girer (`Misc::getArenaRuneForMath`).
       Önceden 2000'lik paket satılıyordu → oyuncu KULLANAMAYACAĞI rüne mantar
       ödüyordu. Artık:
         · paketlerin hiçbiri tavanı aşmıyor
         · satın alma sunucu tarafında tavanı AŞAMIYOR
         · kalan boşluğa sığmayan paketler gösterilmiyor, "tam doldur" seçeneği çıkıyor
       Tavan settings.php'den okunuyor → tavan değişince paketler kendiliğinden uyum sağlar. */
    'rune' => [
        'packs' => [
            1 => ['amount' => 100,  'price' => 40],   // 0.40 mantar/rün
            2 => ['amount' => 250,  'price' => 90],   // 0.36
            3 => ['amount' => 500,  'price' => 170],  // 0.34
            4 => ['amount' => 1000, 'price' => 320],  // 0.32 — en iyi oran, yalnız sıfırdan alınabilir
        ],
        // "Tam doldur": kalan boşluk kadar rün, en küçük paketin birim fiyatından.
        // Toplu paketler böylece daha avantajlı kalır; bu seçenek kolaylık içindir.
        'fill_price_per_rune' => 0.40,
    ],

    /* İsim değiştirme jetonu (ROADMAP F-6).
       ⚠️ Oyunda böyle bir özellik YOK — bu tamamen bizim eklediğimiz bir şey
       (kullanıcı notu). `players.name` char(26); benzersizlik ELLE kontrol edilir. */
    'namechange' => [
        'price_mush' => 2000,
        'min_len'    => 3,
        'max_len'    => 26,   // kolon genişliği ile AYNI olmalı
    ],

    /* Pet yemi paketleri (ROADMAP F-4).
       Yem 5 element kolonunda tutulur: food_black/orange/green/red/blue (req.php:3574-3580,
       takvim ödülü `grant_kind => 'pet_food'` bunları kullanıyor).
       ★ KARMA PAKET tercih edildi: havuzda TEK pet ikonu var (`event_icon_pet.png`) ve
       D-48 ikon kuralı gereği 5 element için ikon UYDURULMAZ. Karma paket hem tek ikonla
       anlamına birebir uyuyor hem de oyuncuya her elementten veriyor.
       `amount` = HER BİR elemente eklenen miktar (toplam = amount × 5). */
    'petfood' => [
        1 => ['price' => 25,  'amount' => 20],
        2 => ['price' => 100, 'amount' => 100],
        3 => ['price' => 400, 'amount' => 500],
    ],

    /* Wheel of Fortune — GÜNLÜK ÇEVİRME HAKKINI GERİ VERİR (ROADMAP F-7).
       Mekanik koddan doğrulandı:
         · her çevirme  → `wheelcounts + 1`, `newwheel = strtotime('tomorrow')` (req.php:9170-9171)
         · `wheelcounts >= 40` → gün boyu TAMAMEN bloke (req.php:9153)
         · ertesi gün `newwheel <= now` olunca sayaç KENDİ sıfırlanır (sf/account.php:4295-4299)
         · aynı gün içindeki çevirmeler zaten ücretli: 10 luckycoin ya da 1 mantar (req.php:9157-9167)
       ⇒ Satılan şey ÜCRETSİZ ÇEVİRME DEĞİL, tükenen 40'lık HAKKIN geri gelmesi.
       `newwheel`e DOKUNULMAZ: dokunulsaydı getWheelData tam sıfırlama yapıp
       çevirmeleri de bedava hâle getirirdi (ekonomi bozulurdu). */
    'wheel' => [
        'price_mush' => 250,
        'max_spins'  => 40,   // req.php:9153 ile aynı olmalı
    ],

    /* Toilet anahtarı — ROADMAP Web Shop md.4 (seviye bypass, pahalı).
       Eşya: type 11 / item_id 20 ("The Tavern's Toilet Key"). Sayfa tuvaleti
       DOĞRUDAN AÇMAZ; anahtarı envantere koyar, açılışı oyun kendi akışında yapar. */
    'toilet_key' => [
        'price_mush' => 2500,
    ],

    /* Sınıf değiştirme — ROADMAP Web Shop md.8.
       ⚠️ GÜVENLİK: yalnız kuşanılmış eşya YOKKEN (slot 10-19 boş) izin verilir;
       aksi halde eşya/stat verisi bozuluyor (kullanıcı isteği). */
    'change_class' => [
        'price_mush' => 3000,
    ],

    /* Event Calendar — ROADMAP Web Shop md.5. Salt-okunur projeksiyon;
       veri sf/settings.helpers.php rotasyonundan türetilir. */
    'event_calendar' => [
        'days' => 30,
    ],

    /* Donation Milestones — ROADMAP Web Shop md.7.
       İlerleme: sf/contributions.php → onaylanmış kripto + hediye kartı ödemelerinin toplamı.
       Ödül dengesi: itemshop referansı 1.000🍄 ≈ 1.99 € (D-14) → kademe ödülleri
       harcamanın kabaca %10-12'si kadar BONUS. Altın değerleri ALTIN cinsinden (×100 silver). */
    'donation_milestones' => [
        'currency' => 'EUR',
        'tiers' => [
            ['eur' => 5,   'mush' => 250,   'gold' => 0],
            ['eur' => 10,  'mush' => 600,   'gold' => 0],
            ['eur' => 25,  'mush' => 1750,  'gold' => 10000000],
            ['eur' => 50,  'mush' => 4000,  'gold' => 50000000],
            ['eur' => 100, 'mush' => 10000, 'gold' => 150000000],
            ['eur' => 250, 'mush' => 30000, 'gold' => 500000000],
        ],
    ],

    /* ─── PREMIUM — GERÇEK PARAYLA ABONELİK (liste md.21) ────────────────────
       Kullanıcı: *"Gerçek parayla Aylık, 3 Aylık, 6 aylık, Yıllık ve Süresiz
       olarak alınsın… bu bir PvP server aşırı pahalı olmamalı, Süresiz hariç.
       Premium direkt webshoptaki premium sayfasından alınsın, mantar satın
       alımındaki ödeme sistemine entegre edilsin."*

       ⚠️ `price` **KURUŞ** cinsinden — `sf_pay_create_order()` 100'e bölüyor.
          499 = 4,99 €. Buraya 4.99 yazmak siparişi 0,04 €'ya açardı.
       ⚠️ `days = 0` SÜRESİZ demektir (`sf_premium_grant` kuralı). 365 "yıllık".
       ⚠️ `identifier` sipariş kaydına yazılır ve hediye kartı akışı da onunla
          eşleşir — DEĞİŞTİRİRSEN açık siparişler eşleşmez.

       FİYATLANDIRMA NOTU: premium'un OYUN İÇİ fiyatı 85.000🍄/30 gün. Mağaza
       kuruyla (1.000🍄 ≈ 1,99 €) bu ~169 €/ay eder — yani mantar fiyatı bir
       "emek" fiyatı, euro fiyatı DEĞİL. Bu yüzden euro fiyatları piyasa
       hissine göre kondu, iç değere göre değil; uzun paketlerde indirim artıyor. */
    'premium_plans' => [
        ['id' => 'premium_30',   'label' => '1 Month',    'days' => 30,  'price' => 499],
        ['id' => 'premium_90',   'label' => '3 Months',   'days' => 90,  'price' => 1299],
        ['id' => 'premium_180',  'label' => '6 Months',   'days' => 180, 'price' => 2299],
        ['id' => 'premium_365',  'label' => '12 Months',  'days' => 365, 'price' => 3999],
        ['id' => 'premium_life', 'label' => 'Lifetime',   'days' => 0,   'price' => 14999],
    ],
    'premium_currency' => 'EUR',

    /* Level Milestones — liste md.23: *"Level Milestone'ları olacak 1000 lvl'e
       kadar. Server ekonomisine uygun şekilde Mushroom claimlenebilecek TEK SEFERLİK."*

       ⚠️ `donation_milestones` İLE KARIŞTIRMA: o HARCANAN PARAYA, bu KARAKTERİN
          SEVİYESİNE bakar. Ayrı sayfa (`shop/pages/levelrewards.php`), ayrı tablo
          (`shop_level_claims`), ayrı claim.

       DENGE: itemshop referansı 1.000🍄 ≈ 1.99 € (D-14). Aşağıdaki liste toplamda
       **72.100🍄** veriyor ve bu 1→1000 seviyenin TAMAMINA yayılıyor. Yuvarlak
       eşiklerde (100 · 200 · 300 · 500 · 1000) bilerek sıçrama var — tırmanışın
       ritmini onlar veriyor.
       ⚠️ Rakamları değiştirmek serbest: yalnız bu dizi okunuyor, kod hiçbir yerde
          seviye/ödül varsaymıyor. Sıra ARTAN olmalı (ilerleme çubuğu ve "sıradaki
          kademe" hesabı buna dayanıyor). */
    'level_milestones' => [
        'tiers' => [
            ['lvl' => 10,   'mush' => 100],
            ['lvl' => 20,   'mush' => 150],
            ['lvl' => 30,   'mush' => 200],
            ['lvl' => 40,   'mush' => 250],
            ['lvl' => 50,   'mush' => 400],
            ['lvl' => 60,   'mush' => 450],
            ['lvl' => 70,   'mush' => 500],
            ['lvl' => 80,   'mush' => 550],
            ['lvl' => 90,   'mush' => 600],
            ['lvl' => 100,  'mush' => 1200],
            ['lvl' => 125,  'mush' => 800],
            ['lvl' => 150,  'mush' => 900],
            ['lvl' => 175,  'mush' => 1000],
            ['lvl' => 200,  'mush' => 2000],
            ['lvl' => 225,  'mush' => 1200],
            ['lvl' => 250,  'mush' => 1400],
            ['lvl' => 275,  'mush' => 1600],
            ['lvl' => 300,  'mush' => 3000],
            ['lvl' => 350,  'mush' => 2200],
            ['lvl' => 400,  'mush' => 2600],
            ['lvl' => 450,  'mush' => 3000],
            ['lvl' => 500,  'mush' => 6000],
            ['lvl' => 600,  'mush' => 4000],
            ['lvl' => 700,  'mush' => 5000],
            ['lvl' => 800,  'mush' => 6000],
            ['lvl' => 900,  'mush' => 7000],
            ['lvl' => 1000, 'mush' => 20000],
        ],
    ],

    'gold' => [
        'unit_price_mush' => 1 / 100000,   // 1 altının mantar cinsinden fiyatı (lineer)
        'daily_limit'     => 20000000,     // oyuncu başına günde en fazla 20 milyon altın
        'packs' => [
            ['amount' => 100000,     'price' => 1],
            ['amount' => 500000,     'price' => 5],
            ['amount' => 2000000,    'price' => 20],
            ['amount' => 5000000,    'price' => 50],
            ['amount' => 20000000,   'price' => 200],
        ],
    ],
];
