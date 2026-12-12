<?php

// ─── ERİŞİM ────────────────────────────────────────────────────────────────
// `$browserRun` açıkken index.php YALNIZ bu IP'lere sayfayı gösterir
// (bakım/geliştirme kilidi). `$gast` = ek izinli ziyaretçiler.
// ⚠️ İkisi de index.php:160'ta KULLANILIYOR — silinmez.
$owner = ['1.1.1.1'];
$gast = [''];

// ─── SİLİNEN ÖLÜ AYARLAR (2026-07-28, D-118) ───────────────────────────────
// Buradan üç ayar KALDIRILDI. Silmeden önce tüm proje tarandı; hiçbiri
// okunmuyordu (yalnız kendi tanımları ve bir açıklama satırı çıktı):
//
//   $AdminLogin    = 'd'   ⚠️ referans sunucunun AYRI admin girişi içindi.
//   $AdminPassword = 'd'   O giriş bizde HİÇ uygulanmadı (D-113: tek ölçüt
//                          `players.perm`). Ama değerler dosyada duruyordu ve
//                          "d/d" gibi bir şey ileride yanlışlıkla bir giriş
//                          ekranına bağlanırsa sunucu tek tahminle düşerdi.
//                          Kullanılmayan bir kimlik bilgisi, unutulmuş bir
//                          kimlik bilgisidir — o yüzden bırakılmadı.
//   $acpSalt               Eski admin panelinin tuzuydu; hiçbir yerde okunmuyor.
//
// ⛔ `$cpSalt` SİLİNMEDİ — `sf/payment.php:774` (`sf_pay_token`) HÂLÂ kullanıyor.
//    Ödeme bağlantılarındaki HMAC jetonu ondan türüyor: değiştirilirse açık
//    siparişlerin bağlantıları geçersiz olur.
$cpSalt = 'uW9KKm%a0o^x';

// Oyuncu şifresi tuzu. DB'de saklanan değer = sha1(düzMetinŞifre . $passSalt).
// ⚠️ DEĞİŞTİRME: mevcut tüm şifreler geçersiz olur.
// (2026-07-20'de req.php'den buraya taşındı — menü/şifre değiştirme ekranı da kullanıyor.)
$passSalt = 'ahHoj2woo1eeChiech6ohphoB7Aithoh';

// Server
// Marka (N-6): "RoadPVP.ONLINE". Landing bunu iki renge ayırır — `RoadPVP` beyaz,
// `.ONLINE` altın (bkz. landing/index.php `$brandName`/`$brandDot`).
// ⚠️ Ayraçtan (`-`) sonrası alt başlık olarak kullanılır; biçimi bozmayın.
$gameName = 'RoadPVP.ONLINE - Private Server';
$clientWeb = 's1.roadpvp.online';
$countryCode = 'eu';
$defLang = 'eu';
$gameVersion = 1988;
$serverCountryIso2 = 'DE';

// Time and scheduling
$timezone = 'Europe/Budapest';
// ─── BIZIM GERI SAYIM EKRANIMIZ  (index.php · D-141) ───────────────────────
// ⚠️ BU, OYUNUN PREREGISTER'I DEGILDIR. Ikisi ayri sey:
//     · BURASI  → `index.php`in kendi HTML sayfasi ("Server Start in:").
//                 Doluysa oyun HIC YUKLENMEZ, ziyaretci bu ekranda kalir.
//     · PREREGISTER → OYUNUN KENDI arayuzu (asagidaki iki tarih). Gorunmesi
//                 icin oyunun YUKLENMESI sart.
//
// ⛔ Kullanici karari: **oyunun kendi preregister'i kullanilacak, bizimki degil.**
//    Bu yuzden BOS. Doldurulursa oyun kapanir ve preregister'a ulasilamaz.
//    Yalnizca "sunucu henuz acilmadi" duvari koymak istersen doldur.
$countdownDate = '';

// ─── OYUNUN KENDI PREREGISTER PENCERESI ────────────────────────────────────
// `req.php` istemciye "preregister:baslangic/bitis/tz" olarak bildirir; ekrani
// oyun kendisi cizer (bu yuzden gorunum referansla birebir aynidir).
// Su an GECMISTE (30 Subat → 2 Mart'a normalize olur) = preregister KAPALI.
// Acmak icin su ani kapsayan bir aralik yaz.
$preregisterStart = '2026-02-02 12:00';
$preregisterEnd = '2026-02-20 20:00';
$preregisterTimezone = 'Europe/Istanbul';

// Logging
// Teşhis gerektiğinde true yap → log/{request,response,event}.log (istek+yanıt+act).
// itemshop "no package data" kök nedeni bununla bulundu (bkz DECISIONS D-11/D-12).
// 2026-07-19: Legendary Dungeon (DoT) act'lerini yakalamak için AÇIK — IADungeonStart /
// IADungeonInteract vb. gerçek parametrelerini öğrenmek gerekiyor (D-25). İş bitince false yap.
// 2026-07-26: Underworld LURE teşhisi için GEÇİCİ AÇIK (D-90). Client'ın gerçekte
// hangi act'i hangi argümanla gönderdiğini ve bizim ham yanıtımızı yakalamak için.
// ⚠️ İŞ BİTİNCE false YAP — log/ altındaki dosyalar hızla büyür.
// 2026-08-09: MANKEN (Alter Ego) teşhisi için GEÇİCİ AÇIK. Manken ekranındaki
// "swap equipped gear" ve eşya takma hiç çalışmıyor; sunucu tarafı doğru
// çalıştığı ÖLÇÜLDÜ (eşya slot 81'e yazıldı), yani şüphe client'ın gönderdiği
// act'te. Hangi act'in geldiğini TAHMİN ETMEDEN görmek için açıldı.
// ⚠️ SADECE `request` kanalı: `response` kanalı 22 MB'a çıkmıştı.
// ⚠️ İŞ BİTİNCE false YAP.
/* ─── ALTER EGO / MANKEN (Mannequin) ────────────────────────────────────────
 * Gercek WebGL ile dogrulanan tel sozlesmesi `dummies.item(10)` + 10 adet
 * itemDataType'tir. Eski `doll.companion(10)` companionDataType fabrikasina
 * dustugu icin Alter Ego acik hesaplari mantar yukleme ekraninda birakiyordu. */
$alterEgoEnabled = true;

/* 2026-08-09: BOZUK ESYA teshisi icin GECICI ACIK.
   Client tooltip'te `attribute_line_rune332321855` gosteriyor. Olculenler:
     · DB'de `a3 > 42` olan TEK BIR satir bile YOK (en yuksek 34),
     · `Item::getSave()` 12 alani dogru sirayla veriyor (alan alan karsilastirildi),
     · kodda `a3`'e yazan her yer SABIT (0, 5, ya da 30..42 rune id).
   ⇒ Deger komsu bir alandan okunuyor; ham yaniti gormeden ilerlemek tahmin olur.
   ⚠️ SADECE `response` kanali (digerleri dosyayi hizla sisiriyor).
   ⚠️ IS BITINCE false YAP. */
/* 2026-08-09: CARK DILIM HARITASI olcumu icin GECICI ACIK.
   Sunucu `wheelresult:<dilim>/<miktar>` yolluyor; odul turunu CLIENT kendi dilim
   tablosundan ciziyor. Oyuncunun carki v2 (`players.wheel = 1`) ve v2'de ruh +
   arcane dilimleri var — sunucu ise v1 varsayimiyla sabit numaralar gonderiyor.
   Hangi numaranin hangi dilime dustugu KANITLANMADAN odul eklemek D-145'in tekrari.
   ⚠️ SADECE `event` kanali acik: `wheel.spin` satirlari kucuktur.
      (`response` kanali gecmiste 22 MB'a cikmisti — acilmayacak.)
   ⚠️ HARITA CIKINCA false YAP. */
/* ─── DISCORD WEBHOOK BILDIRIMLERI (liste md.20) ─────────────────────────
   Gizli kanala "kim ne yapti" bildirimi: yeni kayit · mantar/premium alimi ·
   hediye karti gonderimi · destek talebi / bug report.
   ⚠️ Motor `sf/discord.php`. Bildirime ASLA kod/e-posta/IP/mesaj icerigi
      konmaz — gizlilik kurali o dosyanin basinda yazili.
   ⚠️ Bos birakilirsa ozellik komple KAPALI (hicbir istek gonderilmez).
   ⚠️ Bu adres bir SIRDIR: eline gecen herkes o kanala mesaj atabilir.
      Sizdigini dusunursen Discord'da webhook'u sil ve yenisini olustur.
   Olay bazli ac/kapa: admin panelinden (sf_settings → `discord_ev_*`). */
$discordWebhookUrl = '';

/* ✅ Olcum bitti, KAPATILDI. Iki sey oyun-ici dogrulandi (2026-08-10):
   · Ultimate ucreti calisiyor — mantar dusuyor (D-170)
   · Mod secim ekrani ve bedava mod girisi calisiyor; "otomatik IADungeonStart"
     suphesi ASILSIZ cikti, kosu yan hesapla elle baslatilmisti.
   Onceki not: CLAIM dugmesi olcumu (`FortressGatherTreasure`, D-197 EK). */
$sf_enable_logging = false;
$sf_log_dir = __DIR__ . DIRECTORY_SEPARATOR . 'log';
$sf_log_channels = ['request', 'response', 'event', 'error'];
$sf_log_max_string_length = 250000;

// ─── Ödeme: Bitcoin (kendi motorumuz — harici ödeme servisi/BTCPay Server YOK) ───
// Bkz. DECISIONS K-03 (zpub) ve D-16. sf/payment.php + sf/bitcoin.php
// Her siparişe zpub'dan AYRI bc1... adresi türetilir; private key sunucuda BULUNMAZ.
// Ödeme zincirden doğrulanır (çoklu blockchain API); onay yeterliyse içerik otomatik verilir.
// $btc_enabled=false iken gerçek-para paketlerinde satın alma REDDEDİLİR (içerik bedava verilmez).
$btc_enabled = true;
// K-03 — cüzdanın hesap seviyesi zpub'ı (BIP84). SADECE public key: adres üretir, para çekemez.
$btc_zpub = '';
// Onay eşiği: 3 confirmation ≈ 30 dk → para kesinleşmiş sayılır (reorg riski pratikte sıfır).
$btc_required_confirmations = 3;
// Fatura ömrü (dk): kur bu süre boyunca sabit tutulur.
$btc_invoice_minutes = 60;
// Eksik ödeme toleransı (%): ağ ücreti/kuruş farkları için.
$btc_tolerance_pct = 1.0;

// ─── Ödeme: Litecoin (LTC)  (Faz 10 · N1a) ──────────────────────────────────
// LTC de BIP84'tür: aynı türetme motoru (sf/bitcoin.php), tek farkı bech32 HRP
// `ltc` → adresler `ltc1…`. Kur ve zincir sorguları LTC kaynaklarından yapılır.
// ⚠️ ZPUB DOĞRULAMASI: aşağıdaki zpub'dan türeyen ilk adresin KENDİ Litecoin
//    cüzdanında göründüğünü MUTLAKA teyit et — yanlış zpub = paranın sana
//    ulaşmaması demektir. Kontrol: `php scratchpad/_ltc_zpub_check.php`
$ltc_enabled = true;
$ltc_zpub = '';
// LTC bloğu ~2,5 dk (BTC'nin 1/4'ü). BTC'de 3 onay ≈ 30 dk; aynı güvenlik
// süresini yakalamak için LTC'de 6 onay ≈ 15 dk (reorg riski pratikte sıfır).
$ltc_required_confirmations = 6;

// ─── Ödeme: Rewarble hediye kartı  (Faz 10 · N1b) ───────────────────────────
// Oyuncu bayiden (Eneba, G2A, Kinguin…) Rewarble kodu alır, web mağazadaki
// "Gift Card" sayfasından gönderir → kayıt PENDING olur → yetkili menüdeki
// "Gift Cards" bölümünde kodu doğrulayıp onaylayınca mantar ATOMİK yüklenir.
// ⚠️ Paket/fiyat listesi BURADA DEĞİL: `sf/shop_catalog.json` (kripto ödemesiyle
//    AYNI katalog — iki liste tutmak D-15'te fiyat uyuşmazlığı üretmişti).
$rewarble_enabled = true;
// Oyuncu başına aynı anda bekleyen gönderim sayısı (DB şişirme koruması).
$rewarble_max_pending = 3;
// İki gönderim arası en az bekleme (saniye). N1c captcha bunun üstüne gelecek.
$rewarble_cooldown_sec = 60;

// ─── ADMİN PANELİ  (Faz 10 · N-2) ───────────────────────────────────────────
// Panel menünün içinde yaşar: `?s=admin`. AYRI GİRİŞ YOKTUR — tek ölçüt
// `players.perm >= 1`. (Referans sunucu ayrı bir admin login kullanıyordu;
// alınmadı: ayrı parola = ayrı saldırı yüzeyi. Bkz. DECISIONS N-2.)
//
// ⚠️ BURADA AYAR YOK, BİLEREK. Eskiden `$adminAllowLocalhost` vardı ve yerel
//    istekleri otomatik yetkili sayıyordu; 2026-07-27'de kullanıcı kararıyla
//    TAMAMEN KALDIRILDI: *"Localhost'ta olsam da bu olay tamamen veritabanına
//    bağlı olacak."* Yetki yalnızca `players.perm` sütunundan okunur; hiçbir
//    dosya ayarı, IP ya da ortam bunu ezemez.
//    ⇒ Yayına çıkarken kapatılacak bir bayrak KALMADI. İlk admini işaretle:
//        php scratchpad/_grant_admin.php <oyuncuAdı|ID>

// ─── CAPTCHA  (Faz 10 · N1c) ────────────────────────────────────────────────
// Üç yerde çalışır: kripto ödeme yöntemi seçimi · Rewarble kod gönderimi ·
// oyun-içi destek talebi. Amaç: bot ile spam ve VERİTABANI ŞİŞİRME.
// ⚠️ D-18 gereği DIŞ SERVİS YOK (reCAPTCHA/hCaptcha = CDN bağımlılığı):
//    görsel GD ile burada üretilir, TTF font dosyasına da bağlı değildir.
$captcha_enabled = true;
$captcha_length = 5;          // karakter sayısı (4–8)
$captcha_ttl_sec = 600;       // meydan okuma ömrü (10 dk)
$captcha_max_attempts = 3;    // aynı görsel için en fazla deneme (kaba kuvvet)
// Yer bazlı kapatma — sorun çıkarsa tek tek kapatılabilir.
// Örn: $captcha_scopes = ['ticket' => false];
$captcha_scopes = [];

// ─── KAYIT — IP basina hesap siniri  (Faz 10 · N4e) ─────────────────────────
// Ayni IP'den en fazla su kadar hesap acilabilir. Asilinca client'a AYNEN su
// metin doner (client `&Error:` govdesini HAM gosterir, dil anahtari kullanmaz):
//     "More accounts cannot be created with this IP address."
// 0 yaparsan sinir TAMAMEN KAPANIR.
$maxAccountsPerIp = 2;
// Bu IP'ler sinirdan MUAF (yonetici / yerel gelistirme makinesi).
$accountsPerIpExempt = ['127.0.0.1', '::1'];

// ─── OTONOM OYUNCULAR — normal hesap/protokol, admin ayricaligi yok ──────────
// Worker site trafiginde otomatik baslar; elle komut veya cron gerekmez.
// `enabled=false` sert kill switch'tir; dosyalar yuklense bile hesap acilmaz,
// giris yapilmaz ve hicbir oyun aksiyonu gonderilmez.
$autoPlayers = [
    'enabled'                  => true,
    'dry_run'                  => false,

    // Alti dunyadaki TOPLAM anlik hedef 60..77 arasinda degisir; 77 ASLA asilmaz.
    'max_online'               => 23,
    'online_variance'          => 5,
    'pool_limit'               => 200,
    'historical_account_limit' => 10000,

    // Sayinin bir anda ziplamamasi ve yeni hesaplarin kontrollu gelmesi.
    'planner_interval_seconds' => 60,
    'max_transitions_per_run'  => 20,
    'max_actions_per_run'      => 600,
    'max_new_per_run'          => 1,
    'max_new_per_day'          => 77,
    'daily_new_min'            => 1,
    'daily_new_max'            => 4,

    // Her hesap toplam 7..30 gun yasar. Bu sure icinde rastgele aralarla geri
    // girer; omru dolunca kalici emekliye ayrilir ve bir daha kullanilmaz.
    'account_lifetime_min_days' => 7,
    'account_lifetime_max_days' => 30,
    'offline_min_seconds'       => 15 * 60,
    'offline_max_seconds'       => 4 * 86400,
    'active_progress_timeout_seconds' => 30,
    // Seviye/XP/gorev ilerlemesi 3 dakika durursa Tavern kurtarma modu;
    // tekrar eden kilitlenmede normal cikis-giris ile oturum yenilenir.
    'progress_sla_seconds'      => 180,
    'goal_refresh_seconds'      => 300,
    'webshop_retry_seconds'     => 300,

    // Worker web trafigiyle kendiliginden baslar; cron/SSH komutu gerekmez.
    // Poll 15 dakikalik Landing penceresinin epey altinda kalir.
    'poll_min_seconds'         => 90,
    'poll_max_seconds'         => 240,
    'action_min_seconds'       => 0,
    'action_max_seconds'       => 0,
    'play_speed'               => 6.0,
    'http_timeout_seconds'     => 12,

    // Hizli ama normal oyuncu akisi: Tavern surelerini sahip olunan kum saati/
    // mantarla atlar; gerekince normal Webshop formlarindan kaynak satin alir.
    'fast_tavern_progression'  => true,
    'allow_webshop'            => true,
    'webshop_mushroom_reserve' => 500,
    'tavern_hourglass_refill_at' => 20,
    'fast_actions_per_account_run' => 6,
    // Her 6 aksiyonun en fazla 2'si ekipman/lonca/arena/zindan vb. olur;
    // kalan en az 4 aksiyon Tavern baslat/bitir dongusune ayrilir.
    'fast_side_actions_per_account_run' => 2,
    'fast_cycle_pause_seconds' => 0,

    // Kompakt gelismis panel: dunya basina 15 dakikada tek sayac satiri ve
    // 5 dakikada tek worker ozeti. Ayrintili basari logu tutulmaz.
    'telemetry_bucket_seconds' => 900,
    'telemetry_retention_days' => 14,
    'event_retention_days'     => 7,
    'run_snapshot_seconds'     => 300,
    'max_world_errors_per_run' => 3,

    // Sunucunun KENDISINE giden istek. Host basligi world'e gore sN olur;
    // oyun DB secimini yine normal HTTP_HOST kuralindan yapar.
    'internal_http_url'        => 'http://127.0.0.1',
    'user_agent'               => 'RoadPVP Autonomous Player Worker/1.0',

    // Hizli profil Webshop/Tavern ilerlemesi icin mantar harcayabilir; yukaridaki
    // rezervin altina inmez ve satin almalari normal oyuncu formlarindan yapar.
    'allow_mushroom_spend'     => true,
    'allow_account_creation'   => true,
    'allow_guild_join'         => true,
    'allow_arena'              => true,
    'allow_dungeons'           => true,
    'allow_fortress'           => true,
    'allow_hellevator'         => true,
    'allow_shops_equipment'    => true,
    'allow_blacksmith'         => true,
    'allow_pets'               => true,
    'allow_underworld'         => true,
    'allow_wheel'              => true,
    'allow_toilet'             => true,
    'allow_guild_battles'      => true,
    'allow_portals_events'     => true,
    'allow_scrapbook'          => true,

];
// ⚠️ GUVENLIK: `Misc::getClientIp()` `HTTP_X_FORWARDED_FOR` gibi ISTEMCI
// KONTROLLU basliklari REMOTE_ADDR'dan ONCE okur → bir hesap siniri onunla
// tek basliklik istekle atlatilabilirdi. Bu yuzden kayit sayimi
// `Misc::getRegistrationIp()` kullanir: varsayilan olarak REMOTE_ADDR;
// yonlendirilmis basliga YALNIZCA istek GUVENILIR bir vekilden gelirse bakar.

// ─── VEKIL (Cloudflare vb.) — ✅ AYAR GEREKTIRMEZ ───────────────────────────
// 'auto'  : Cloudflare IP bloklari KODLA BIRLIKTE GELIR (`sf/cloudflare_ips.php`)
//           + asagidaki `$trustedProxyIps` varsa o da eklenir.  ← VARSAYILAN
// 'none'  : hicbir vekile guvenilmez (ham REMOTE_ADDR)
// 'custom': YALNIZ `$trustedProxyIps` (gomulu CF listesi kullanilmaz)
//
// ⚠️ 'auto' YERELI ETKILEMEZ: `127.0.0.1` hicbir CF blogunda degil → guvenilmez
//    sayilir → REMOTE_ADDR aynen doner. Varsayilan hem guvenli hem de yerelde
//    davranisi DEGISTIRMEZ.
//
// ⚠️ Liste eskirse (CF yeni blok eklerse) artik SESSIZ kalmiyor: `CF-Connecting-IP`
//    gelip de kaynak listede yoksa `log/error.log`a "PROXY" satiri yazilir.
//    Guncelleme (pratikte yillarca gerekmez): php scratchpad/_cf_ips_update.php
$trustProxy = 'auto';

// EK vekiller (kendi nginx/HAProxy'n varsa). Cloudflare icin BURAYA BIR SEY
// YAZMANA GEREK YOK. Bicim: tam IP (`10.0.0.1`) veya CIDR (`10.0.0.0/8`).
$trustedProxyIps = [];

// Modes and maintenance
$sandbox = false;
$serverMaintenance = false;

// GLOBAL Hall of Fame (HEROES/GUILDS) listelerindeki **WORLD** sutunu.
// (Faz 10 · N4b — D-79/D-82) Orijinal cok sunuculu oyunda oraya `f8.sfgame.net`
// gibi SUNUCU HOST'u yaziliyor. BOS birakilirsa istegin geldigi host OTOMATIK
// kullanilir (su an: localhost). Marka adiyla sabitlemek istersen buraya yaz.
$hallOfFameServerName = '';
$browserRun = false;
$shopRun = false;
$tutorial = false;

// Battle logs
$logRequests = false;
$saveBattleLogs = 1;
$clearBattleLogs = 20;
$maxBattleLogs = 20;

// ─── VERITABANI — ALT ALAN ADINA GORE SECILIR  (D-240) ──────────────────────
// ★ NEDEN: alti sunucu (s1..s6) AYNI dosyalari calistiriyor, yalniz veritabani
//   farkli. Eskiden DB adi burada SABITTI; ayni `public_html` alti alan adina
//   birden servis edilince s2..s6 de s1'in veritabanina baglanirdi — yani
//   "yeni sunucu" gercekte s1'in kopyasi olurdu.
//   Artik istek gelen host'a bakiliyor:  s3.roadpvp.online → roadpvpo76_s3
//
// ⚠️ ESLESME YOKSA s1'e duser. Landing (`roadpvp.online`, alt alan adi yok),
//    yerel gelistirme ve CLI hep s1 olur — eski davranisin AYNISI.
// ⚠️ Yerelde bu blok zaten `.claude/local/settings.local.php` tarafindan
//    eziliyor (o dosya en sonda okunuyor), dokunmaya gerek yok.
//
// Kullanici adi ile veritabani adi AYNI (hosting boyle acti); farkli olan
// yalniz parola.
$sfServerPasswords = [
    1 => '',
    2 => '',
    3 => '',
    4 => '',
    5 => '',
    6 => '',
];
$sfServerPrefix = 'roadpvpo76_s';

/** Istek hangi sunucuya geldi? `s4.roadpvp.online` → 4. Bulunamazsa 1. */
$sfServerNo = 1;
$__sfRequestHost = strtolower((string) preg_replace(
    '/:\d+$/',
    '',
    trim((string) ($_SERVER['HTTP_HOST'] ?? ''))
));
$__sfWorldBaseHost = strtolower((string) preg_replace('/^s\d+\./i', '', $clientWeb));
$__sfWorldFieldPresent = array_key_exists('sf_world', $_POST) || array_key_exists('sf_world', $_GET);
$__sfWorldFieldRaw = array_key_exists('sf_world', $_POST) ? $_POST['sf_world'] : ($_GET['sf_world'] ?? '');
$__sfWorldFieldNo = is_string($__sfWorldFieldRaw) && preg_match('/^\d{1,4}$/', $__sfWorldFieldRaw)
    ? (int) $__sfWorldFieldRaw
    : 0;
$__sfWorldConstantValid = defined('SF_WORLD_NO')
    && isset($sfServerPasswords[(int) SF_WORLD_NO]);
$sfRequestWorldInvalid = false;

if (preg_match('/^s([1-9]\d*)\./i', $__sfRequestHost, $__m)) {
    $__n = (int) $__m[1];
    if (isset($sfServerPasswords[$__n])) { $sfServerNo = $__n; }
} elseif ($__sfWorldConstantValid) {
    /* ═══ IKINCI YOL: ISTEK ALANINDAN DUNYA  (D-250) ══════════════════════════
     * ⛔ NEDEN GEREKLI: odeme/destek uclarini OYUN ISTEMCISI cagiriyor ve
     *   adreslerini `config1.php`ten aliyor. O adres sayfa acilirken yaziliyor —
     *   oyuncunun hangi dunyayi sececegi henuz bilinmiyor, dolayisiyla adres tek
     *   ve alt alan adi TASIMIYOR. Ama istemci `serverid`yi istegin ICINE
     *   koyuyor (`ref` / `paymentstring` = `<playerid>_<paymentid>_<serverid>_
     *   <gameid>`; olculdu). `sf/worldno.php` onu okuyup bu sabiti kuruyor.
     *
     * ⚠️ HOST DAIMA ONCE GELIR (bu yuzden `elseif`): alt alan adi bir dunya
     *    soyluyorsa oturum cerezleri de orada demektir; DB'yi istek alanina gore
     *    baska dunyaya cevirmek oturumla CELISIRDI. Sabit yalniz host bir dunya
     *    belirtmediginde (taban alan adi / yerel) devreye giriyor.
     * ⚠️ TABLOYLA DOGRULANIYOR: tanimsiz numara s1'de birakir, uydurma bir DB
     *    adina baglanma DENENMEZ.
     * ⚠️ Kimlik dogrulamasi DEGIL — uclarin kendi kontrolleri (odeme jetonu,
     *    `players` satiri) yerinde. Her dunya kendi alt alan adindan zaten
     *    erisilebilir oldugu icin bu alan yeni bir yetki acmiyor. */
    $sfServerNo = (int) SF_WORLD_NO;
} elseif ($__sfRequestHost === $__sfWorldBaseHost && $__sfWorldFieldPresent) {
    /* Tek-PLAY web arayuzu de oyun protokolu gibi ana domainde kalir.
     * `sf_world=N`, menu/shop/bug/payment zincirinin hangi DB'de calisacagini
     * tasir. Yalniz tam root hostunda ve kapali listedeki bir numara kabul edilir;
     * sN hostunda HTTP_HOST her zaman kazanir. Bu alan kimlik degildir: ssid yine
     * secilen DB'deki players satiriyla eslesmek zorundadir. */
    if ($__sfWorldFieldNo > 0 && isset($sfServerPasswords[$__sfWorldFieldNo])) {
        $sfServerNo = $__sfWorldFieldNo;
    } else {
        /* Uydurma/bozuk bir dunya s1 oturumuna sessizce dusmemeli. Kimlik
         * tuketicileri asagida bos ssid gorur ve "No session" ile guvenli kapanir. */
        $sfRequestWorldInvalid = true;
    }
}

/* Root uclarinin alt isteklerde koruyacagi dogrulanmis dunya baglami.
 * SF_WORLD_NO (ref/serverid veya oyun gateway'i) sorgudan daha guvenilir oldugu
 * icin varsa o kazanmistir; root olmayan hostlarda sorgu uretilmez. */
$sfRequestWorldNo = 0;
if ($__sfRequestHost === $__sfWorldBaseHost
    && !$sfRequestWorldInvalid
    && isset($sfServerPasswords[$sfServerNo])
    && ($__sfWorldConstantValid || $__sfWorldFieldPresent)) {
    $sfRequestWorldNo = $sfServerNo;
}
$sfRequestWorldQuery = $sfRequestWorldNo > 0 ? 'sf_world=' . $sfRequestWorldNo : '';

$database_host     = 'localhost';
$database_name     = $sfServerPrefix . $sfServerNo;
$database_user     = $sfServerPrefix . $sfServerNo;
$database_password = $sfServerPasswords[$sfServerNo];

/* Tek-PLAY root gateway oturum koprusu.
 * Root uzerinden giris yapan dunya N, `sfssid_N`/`sfusid_N` HttpOnly cerezlerini
 * domain geneline yazar. sN alt alanindaki menu/shop/support normalde host-ozel
 * `ssid` bulamazsa yalniz KENDI dunya-adli kopyasini kullanir. Boylece s1 ve s6
 * oturumlari birbirini ezmez; dogrudan subdomain girisleri de degismez. */
$__bridgeSsid = 'sfssid_' . $sfServerNo;
$__bridgeUsid = 'sfusid_' . $sfServerNo;
if ($sfRequestWorldInvalid) {
    unset($_COOKIE['ssid'], $_COOKIE['usid']);
}
if ((!isset($_COOKIE['ssid']) || (string) $_COOKIE['ssid'] === '') && isset($_COOKIE[$__bridgeSsid])) {
    $_COOKIE['ssid'] = (string) $_COOKIE[$__bridgeSsid];
}
if ((!isset($_COOKIE['usid']) || (string) $_COOKIE['usid'] === '') && isset($_COOKIE[$__bridgeUsid])) {
    $_COOKIE['usid'] = (string) $_COOKIE[$__bridgeUsid];
}

/**
 * OYUN ICI SUNUCU SECME LISTESI — `config1.php` bunu istemciye verir  (D-246)
 *
 * ★ TEK KAYNAK: sunucu SAYISI `$sfServerPasswords` tablosundan geliyor. Yeni
 *   sunucu acmak = oraya bir satir; ne burada ne `config1.php`de ikinci bir
 *   liste tutuluyor. (Landing'in `$sites` listesi de ayni tablodan turuyor.)
 *
 * ⚠️ `d` = ALT ALAN ADI. Istemci istegi dogrudan oraya atiyor
 *    (`https://<d>/req.php?req=...`). Yukaridaki HTTP_HOST secimi sayesinde her
 *    alt alan adi kendi veritabanina duser.
 *
 * ⚠️ `i` 1'DEN BASLAMALI ve ARALIKSIZ olmali — istemci bunu dizi indeksi gibi
 *    kullaniyor. `$sfServerPasswords`ta bosluk olursa (or. 1,2,4) burada yine
 *    1,2,3 diye sirali numara verilir; DB adi ise gercek numaradan turur.
 *
 * @param string $ana  bu kurulumun kendi alan adi (`$clientWeb`) — YEDEK olarak
 *                     kullanilir: tablo bos kalirsa liste bos donmesin.
 */
function sf_client_server_list(string $ana, string $ulke): array
{
    $parolalar = (array) ($GLOBALS['sfServerPasswords'] ?? []);
    $numaralar = array_map('intval', array_keys($parolalar));
    sort($numaralar);

    /* Alan adi kalibini kendi adresimizden turet: `s1.roadpvp.online` →
       `s%d.roadpvp.online`. Boylece alan adi degisirse burasi kendiliginden
       uyar; ad kodda ikinci kez yazilmiyor. */
    $kalip = preg_replace('/^s\d+\./i', 's%d.', $ana, 1);
    if ($kalip === null || !str_contains($kalip, '%d')) {
        $kalip = null;   // beklenmeyen bicim → yalniz kendi adresimizi ver
    }

    $liste = [];
    $sira  = 0;
    foreach ($numaralar as $no) {
        $sira++;
        $liste[] = [
            'i' => $sira,
            'd' => $kalip !== null ? sprintf($kalip, $no) : $ana,
            'c' => $ulke,
        ];
    }
    if ($liste === []) {
        $liste[] = ['i' => 1, 'd' => $ana, 'c' => $ulke];
    }
    return $liste;
}

/**
 * ═══ DUNYA ADRESLERI — TEK KAYNAK  (D-250) ═══════════════════════════════════
 *
 * ★ NEDEN VAR: `s3.roadpvp.online` → taban `roadpvp.online` cevirisi kodda dort
 *   ayri yerde ELLE yaziliydi (landing PLAY hedefi, `req.php` odeme host'u,
 *   `sf_client_server_list` alan adi kalibi, alt cubuk). Kalip bir kez burada.
 *
 * ⚠️ TABAN NOKTASIZ ISE (yerelde `$clientWeb` = `localhost`) COKLU DUNYA YOKTUR:
 *    alt alan adi turetilemez ve tarayici `localhost` icin `domain=` li cerezi
 *    REDDEDER. O yuzden bos donuyoruz; cagiran taraf GORELI yola dusmeli.
 *    ⛔ Ayri bir "yerelde soyle yap" dali EKLEMEYIN — kullanici 2026-08-17'de
 *       tam bunu eledi: yerel dal canlida yanlis davranisa yol aciyor.
 */
function sf_world_base(): string
{
    $taban = (string) preg_replace('/^s\d+\./i', '', (string) ($GLOBALS['clientWeb'] ?? ''));
    return str_contains($taban, '.') ? $taban : '';
}

/**
 * `3` → `s3.roadpvp.online`. Taban yoksa (yerel) BOS doner.
 * ⚠️ Numara `$sfServerPasswords`ta YOKSA da bos doner — uydurma alt alan adi
 *    uretip oyuncuyu var olmayan bir host'a yollamak istemiyoruz.
 */
function sf_world_host(int $no): string
{
    $taban = sf_world_base();
    if ($taban === '' || !isset(((array) ($GLOBALS['sfServerPasswords'] ?? []))[$no])) {
        return '';
    }
    return 's' . $no . '.' . $taban;
}

/**
 * Bu host BIZE mi ait? Taban (`roadpvp.online`) veya TANIMLI bir dunya
 * (`s3.roadpvp.online`) ise evet; baska her sey hayir.
 *
 * ★ NEDEN VAR: dis kaynaktan gelen host/origin degerleri (`?po=`, `HTTP_HOST`)
 *   DOGRUDAN kullanilamaz — kullanan taraf onlari yonlendirmede, `postMessage`
 *   hedefinde veya cerez alan adinda kullaniyor. Kapali liste tek yerde dursun.
 * ⚠️ `req.php`teki odeme host'u dogrulamasi (D-248) ayni kalibi ELLE yapiyor;
 *    o kod CALISIYOR ve odeme yoluna dokunmamak icin bilerek degistirilmedi.
 * ⚠️ Taban noktasizsa (yerel) HER ZAMAN false — yerelde coklu dunya yok, host
 *    dogrulamasina dayanan bir yol da acilmamali.
 */
function sf_world_host_ok(string $host): bool
{
    $taban = sf_world_base();
    if ($taban === '') { return false; }
    $host  = strtolower(trim($host));
    $taban = strtolower($taban);
    if ($host === $taban) { return true; }
    if (!preg_match('~^s(\d+)\.' . preg_quote($taban, '~') . '$~', $host, $m)) { return false; }
    return isset(((array) ($GLOBALS['sfServerPasswords'] ?? []))[(int) $m[1]]);
}

/**
 * ═══ OYUN VARLIKLARININ HOST'U — ISTEGIN KENDISI  (D-252) ═════════════════════
 *
 * ★ NEDEN: butun alt alan adlari AYNI `public_html`e bakiyor (D-131), yani
 *   `res/sfgame3/...` hem `roadpvp.online` hem `sN.roadpvp.online` altinda
 *   AYNI dosya. Buna ragmen varlik adresleri SABIT `$clientWeb`ten
 *   (`s1.roadpvp.online`) uretiliyordu.
 *
 * ⛔ TEK PLAY'DE BU BIR SORUN: sayfa `roadpvp.online`da acilirken varliklari
 *   `s1.roadpvp.online`dan istemek GEREKSIZ bir cross-origin yaratir —
 *   wasm/data icin CORS ve COEP/CORP basliklari devreye girer, biri eksikse
 *   oyun YUKLEME EKRANINDA KALIR. Ustelik ayni dosya iki host altinda iki kez
 *   onbelleklenir (73,7 MB wasm!).
 *
 * ★ COZUM: varliklar sayfanin KENDI host'undan gelir. Ayni origin ⇒ CORS yok,
 *   tek onbellek. Kok'ten girene kok, `s3`ten girene (APK / dogrudan giris) s3
 *   servis eder — dosyalar ayni oldugu icin ikisi de dogru.
 *
 * ⚠️ DUNYA LISTESINE KARISTIRILMAMALI: `sf_client_server_list()` alan adi
 *    kalibini (`s%d.roadpvp.online`) hala `$clientWeb`ten turetiyor ve OYLE
 *    KALMALI — orasi "hangi dunya hangi adreste", burasi "varliklar nereden".
 * ⚠️ Istek host'u KAPALI LISTEDEN geciyor; uydurma bir `Host:` basligi oyuncuyu
 *    baska bir alan adina yollayamaz. Eslesmezse `$clientWeb` yedegi kalir.
 * ⚠️ Yerelde `sf_world_host_ok('localhost')` false doner (taban noktasiz) ⇒
 *    `$clientWeb` = `localhost` kalir, yani davranis DEGISMEZ.
 */
function sf_asset_host(): string
{
    $istek = strtolower(trim((string) ($_SERVER['HTTP_HOST'] ?? '')));
    if ($istek !== '' && sf_world_host_ok($istek)) { return $istek; }
    return (string) ($GLOBALS['clientWeb'] ?? '');
}

/**
 * `https://s3.roadpvp.online` gibi bir origin'i DOGRULAYIP geri verir; tanidik
 * degilse BOS doner. Cagiran taraf bos degeri "eski davranisa dus" diye okur.
 * ⚠️ Yol/sorgu/kimlik iceren degerler REDDEDILIR — origin yalniz sema+host.
 */
function sf_world_origin_ok(string $origin): string
{
    if (!preg_match('~^https?://([a-z0-9.-]+)$~i', trim($origin), $m)) { return ''; }
    return sf_world_host_ok($m[1]) ? trim($origin) : '';
}

/**
 * Unity oyun protokolu icin dar cross-origin karari.
 *
 * Tek-PLAY duzeni:
 *   sayfa  = https://roadpvp.online
 *   API    = https://sN.roadpvp.online/req.php
 *
 * Ayni `public_html` tarayicida ayni origin demek degildir. Bu nedenle hem
 * taban sayfasi hem de tanimli bir sN sayfasi, oyun icinde secilen HER tanimli
 * world API'sine erisebilmelidir:
 *
 *   roadpvp.online -> s6 API   (tek PLAY)
 *   s1 sayfasi     -> s6 API   (dogrudan giris + oyun ici world secimi)
 *
 * Client son secilen world'u saklar ve bir sonraki acilista dogrudan o hosta
 * istek atar. Eski politika yalniz `origin == requestHost` kabul ettigi icin
 * s1 sayfasinda son world s6 ise preflight 403 oluyor, client da yalniz
 * "Server cannot be reached" gosteriyordu. Kapali liste korunur: kaynak origin
 * mutlaka taban veya `sfServerPasswords`ta tanimli bir sN olmak zorundadir;
 * hedef de bu fonksiyonun calistigi tanimli world hostudur.
 *
 * @return array{allowed:bool,origin:string,preflight:bool,status:int,headers:list<string>}
 */
function sf_game_protocol_cors_policy(array $server): array
{
    $method          = strtoupper(trim((string) ($server['REQUEST_METHOD'] ?? 'GET')));
    $rawOrigin       = trim((string) ($server['HTTP_ORIGIN'] ?? ''));
    $requestHost     = strtolower((string) preg_replace('/:\d+$/', '', trim((string) ($server['HTTP_HOST'] ?? ''))));
    $preflight       = ($method === 'OPTIONS');
    $requestedMethod = strtoupper(trim((string) ($server['HTTP_ACCESS_CONTROL_REQUEST_METHOD'] ?? '')));
    $requestedRaw    = trim((string) ($server['HTTP_ACCESS_CONTROL_REQUEST_HEADERS'] ?? ''));
    $allowedOrigin   = '';

    if ($rawOrigin !== '') {
        $normalized = sf_world_origin_ok($rawOrigin);
        $parts      = $normalized !== '' ? parse_url($normalized) : false;
        $originHost = is_array($parts) ? strtolower((string) ($parts['host'] ?? '')) : '';
        $originTls  = is_array($parts) && strtolower((string) ($parts['scheme'] ?? '')) === 'https';
        $baseHost   = strtolower(sf_world_base());

        $requestIsWorld = sf_world_host_ok($requestHost) && $requestHost !== $baseHost;

        if ($originTls && $originHost !== '' && $requestIsWorld
            && ($originHost === $baseHost || sf_world_host_ok($originHost))) {
            $allowedOrigin = $normalized;
        }
    }

    $allowedMethods = ['GET', 'POST'];
    $allowedHeaders = [
        'accept', 'accept-language', 'content-language', 'content-type',
        'x-sf-input-source', 'pg-player',
    ];
    $requestedHeaders = [];
    if ($requestedRaw !== '') {
        foreach (explode(',', strtolower($requestedRaw)) as $headerName) {
            $headerName = trim($headerName);
            if ($headerName !== '') { $requestedHeaders[] = $headerName; }
        }
    }

    $allowed = true;
    if ($rawOrigin !== '' && $allowedOrigin === '') {
        $allowed = false;
    }
    if ($preflight) {
        if ($allowedOrigin === '' || !in_array($requestedMethod, $allowedMethods, true)) {
            $allowed = false;
        }
        foreach ($requestedHeaders as $headerName) {
            if (!in_array($headerName, $allowedHeaders, true)) {
                $allowed = false;
                break;
            }
        }
    } elseif (!in_array($method, $allowedMethods, true)) {
        $allowed = false;
    }

    return [
        'allowed'   => $allowed,
        'origin'    => $allowedOrigin,
        'preflight' => $preflight,
        'status'    => $allowed ? ($preflight ? 204 : 200) : 403,
        'headers'   => $requestedHeaders,
    ];
}

/** Oyun protokolu CORS basliklarini PDO/dispatcher calismadan once uygular. */
function sf_apply_game_protocol_cors(): void
{
    $policy = sf_game_protocol_cors_policy($_SERVER);

    if ($policy['origin'] !== '') {
        header('Access-Control-Allow-Origin: ' . $policy['origin']);
        header('Access-Control-Allow-Credentials: true');
        header('Access-Control-Allow-Methods: GET, POST, OPTIONS');
        /* Unity WebGL her protokol istegine `PG-Player` ekliyor. Sayfa
           roadpvp.online'da, secilen dunya sN.roadpvp.online'da oldugu icin
           bu ozel baslik CORS preflight tetikler. Izin listesinde bulunmazsa
           tarayici gercek req.php istegini hic gondermez ve istemci yalniz
           "Server cannot be reached" gosterir. */
        header('Access-Control-Allow-Headers: Content-Type, X-SF-Input-Source, PG-Player');
        header('Access-Control-Max-Age: 600');
        header('Vary: Origin', false);
    }

    if (!$policy['allowed']) {
        http_response_code(403);
        exit('&Error:origin not allowed');
    }
    if ($policy['preflight']) {
        http_response_code(204);
        exit;
    }
}

// Starting resources
$startingGold = 1;
$startingMush = 5000;
$startingHourglass = 200;
$uwStartingSoul = 0;

// ─── UNDERWORLD — Lure (kahraman cekme) ruh odulu  (Faz 10 · N4d, D-85) ──────
// Client metni: "You'll get the most Souls if the lured hero is AT LEAST level %3"
// ⇒ odul kahramanin seviyesiyle artar ama DOYUMA ULASIR (esik = kendi seviyen).
//   ruh = (ekstraktor saatlik + varyans) × min(1, rakipLvl/kendiLvl) × carpan
// ⛔ Eski formul seviyeyle IKI KEZ carpiyordu ve tek dovuste tavani asiyordu.
$uwLureSoulMultiplier = 5.0;
// Tek dovuste depo tavaninin en fazla su orani kazanilabilir (0.10 = %10).
// Bu, "Souls aniden max cap'e firliyor" hatasinin ikinci emniyet kemeridir.
$uwLureSoulMaxPercentPerFight = 0.10;

// ─── UNDERWORLD — birim gucunun OYUNCU SEVIYESIYLE olceklenmesi  (D-97) ─────
// SORUN: vanilla birim formulleri yalniz BINA seviyelerine bakar, oyuncu
// seviyesine bakmaz. Bu sunucuda oyuncular lvl 1000+ ve ~320M HP'ye ulasiyor;
// TAMAMEN maksimum bir underworld ise toplam ~6.1M HP. Yani lure matematiksel
// olarak kazanilamaz hale geliyordu (olculdu: maks underworld = oyuncunun %2'si).
//
// COZUM: vanilla formulun sonucu, sahibin seviyesine gore olceklenir.
//   carpan = max(1, sahipSeviyesi / $uwUnitLevelBaseline) * $uwUnitPowerFactor
// Bina seviyeleri "KALITE carpani" olarak aynen kalir → underworld'unu
// gelistirmenin anlami korunur, yalniz olcek sunucunun seviye araligina tasinir.
//
// $uwUnitLevelBaseline: vanilla sayilarin oldugu gibi gecerli oldugu seviye.
//   0 yaparsan olcekleme TAMAMEN KAPANIR (birebir vanilla davranis).
$uwUnitLevelBaseline = 50;
// Uzerine genel carpan — ASAGIDAKI SAYILAR OLCULEREK kalibre edildi (lvl ~1000):
//   toplam underworld HP = vanillaHP × (lvl/baseline) × factor
//   ┌ bina 2/2/2  (kucuk)   :   41K × 100 =   4.1M  → zayif, olmasi gerektigi gibi
//   ├ bina 7/2/7  (orta)    :  235K × 100 =  23.5M  → ORTALAMA lvl-1000 oyuncuyla
//   │                                                 basa bas (bot ~25M HP)
//   └ bina 15/15/15 (maks)  : 6.11M × 100 = 611.0M  → en iyi techizatliyi bile yener
// ⇒ underworld'unu gelistirmek dogrudan "daha guclu kahraman lure edebilme"ye cevrilir.
// Daha zor isteyen kucultur, daha kolay isteyen buyutur. 0 = birimler etkisiz.
$uwUnitPowerFactor = 5.0;

// ─── ADVENTUROMAT (Time Machine) mantarla yukleme  (N4c, D-85) ──────────────
// Mantar makineyi DOGRUDAN doldurmaz; GUNUN KALAN BIRA HAKKINI satin alir.
// Bu iki deger birahanedeki (`playerbeerbuy`) davranisla AYNI olmali.
$dailyBeerLimit = 11;        // gunluk bira ust siniri (playerbeerbuy: beers >= 11 engeller)
$beerThirstSeconds = 1200;   // bir biranin verdigi susuzluk (saniye)
$fortStartingWood = 0;
$fortStartingStone = 0;

// ─── GUNLUK GOREV (daily quest) XP odulu  (Faz 10 · N4f) ────────────────────
// Odul = o seviyenin XP IHTIYACININ su yuzdesi (`Player::getExp($lvl) * bu`).
// ⛔ Eski formul `1000 × seviye` idi: seviyeyle DOGRUSAL artiyordu, oysa seviye
//    atlama maliyeti cok daha hizli buyuyor → lvl 1000'de odul bir seviyenin
//    ~%0,07'si kadar kaliyordu (anlamsiz). Yuzde tabanli olunca her seviyede
//    ayni oranda degerli. lvl 1000: 1.500.000.000 × 0,15 = 225.000.000 XP.
// Tek kaynak: `sf_daily_quest_reward()` (req.php) — atama ve odeme ayni fonksiyonu kullanir.
$dailyQuestExpPercent = 0.15;

// Core balance
$xpbonus = 2;
$goldbonus = 5;
$mushbonus = 1;
$epicbonus = 60;
$soulbonus = 5;

$statPlus = 1;
$levelLimit = 10000;
$sourceFilesSaleEnabled = true;
$sourceFilesPriceCents = 30000; // 350.00 EUR; landing ve siparis ayni kaynagi kullanir
$sourceFilesCurrency = 'EUR';
$hunterrevivechance = 44;
$weaponMultipliers = [2.3, 5.5, 2.8];
$xpGenVersion = 1;
$questMonsterBalanceMode = 'dynamic'; // actual combat simulation; no artificial loss percentage
$tavernQuestBaseGoldCap = 10000000;    // normal ceiling: 10M displayed gold / quest
$tavernQuestHardGoldCap = 20000000;    // perks may raise it, wire-safe hard ceiling: 20M
$tavernQuestClientValueMax = 2000000000; // signed-int-safe silver/XP packet value
$tavernQuestXpLevelFractionCap = 0.20; // one quest can grant at most 20% of next level
$tavernEnterCycleLimitPerMinute = 12; // applies only to requests triggered by the Enter key, never normal mouse play
$tavernEnterMinFinishIntervalMs = 350; // filters key-repeat/macro cadence without penalizing ordinary interaction
$tavernEnterCooldownStrikeThreshold = 5; // several confirmed rapid Enter finishes before the visible cooldown
$tavernEnterSpamCooldownSeconds = 120; // Tavern Enter actions only; login and every other game area remain usable
$tavernQuestHardActionLimitPerMinute = 120; // last-resort direct-request bot ceiling; far above human mouse play
$gameplayXpSingleGrantLevelCap = 1.00; // any one mutation: at most one level requirement
// AntiCheat fail-closed ceilings for one authenticated GAMEPLAY request.
// Trusted admin/webshop/premium/giveaway deliveries have their own ledger and bypass these.
$anticheatGameplaySilverGainHardCap = 2000000000; // 20M displayed gold
$anticheatGameplayMushGainHardCap = 100000;
$anticheatGameplayLevelGainHardCap = 1;
$anticheatGameplayExpGainHardCap = 2000000000;
$anticheatGameplayBaseStatGainHardCap = 10;
$anticheatGameplayMinorCurrencyGainHardCap = 10000;
$anticheatGameplayResourceGainHardCap = 100000000;
$mushroomGambleMaxWager = 10;
$mushroomGambleDailyGrossWinCap = 100;
$economyIntegrityAutoRemediate = true;
$economyIntegrityScanIntervalSeconds = 300;
$economyIntegrityPlayersPerRun = 25;
$economyIntegrityDailyRetentionDays = 90;
$economyIntegrityLowLevelReviewLevel = 10;
$economyIntegrityLowLevelReviewMushrooms = 10000;
// An eligible progression key is guaranteed in the designated Tavern reward
// slot / completed gem-mine run. Prerequisite matrices still decide eligibility,
// so this removes random progression deadlocks without skipping any dungeon rule.
$keychance = 100;
$fortResMultiplier = 1;
$battle_mage_comet_hp_cap_percent = 33;
$legendary_gem_chance = 10;
$legendary_perfect_chance = 10;
/* ═══ EFSANEVİ EŞYANIN TEK KAYNAĞI ARTIK LEGENDARY DUNGEON ═══════════════════════
   Kullanıcı kararı 2026-08-15: *"Legendary Dungeon tamamen fixlendiği için taverndeki
   questlerden, magic shoptan, weapon shoptan vb legendary item çıkma şansını
   kaldırmamız gerekmektedir."*

   Efsanevi EŞYA (getLegendaryShopPics görünümleri) üreten DÖRT yol vardı
   (`Item::genItem`, `$place` dalları):
     · 'legendary_dungeon' → GARANTİ    → ★ KALIYOR, tek kaynak bu
     · 'shop'              → aşağıdaki $legendary_shop_item_chance   → 0
     · 'other'             → tavern normal görev, $legendary_quest_chance → 0
     · 'special_quest'     → legendary görev, $legendary_quest_item_chance → 0
   Kod dalları SİLİNMEDİ, yalnız şansları 0'landı: geri açmak tek sayı değiştirmek.
   ⚠️ Bunlar 0 iken `genItem` o dallara girse bile efsanevi ÜRETMEZ (şans kontrolü
      `> 0` şartına bağlı) — davranış "hiç çıkmaz", "nadiren çıkar" değil.
   ⚠️ Gem mine'daki "legendary gem" AYRI bir şey (bir TAŞ, item_id 36) — efsanevi
      eşya değil, o yüzden $legendary_gem_chance'e DOKUNULMADI. */
$legendary_shop_item_chance = 0;   // ESKİ: 1  — magic/weapon shop efsanevi şansı (%)
$legendary_shop_unlock_at = 1000;
// ─── Legendary EŞYA — tavern görev ödülü (kullanıcı kuralı 2026-07-20) ───────
// "lvl 50'den itibaren tavernadaki görevde %2 şansla legendary item bulunur."
// Şans ondalıklı verilebilir (%0.5 gibi); kod 10.000'lik tabanda atar.
// ⚠️ Bu, DÜKKAN legendary'sinden AYRI bir yol — dükkan arena rünü koşuluna bağlı.
$legendary_quest_min_level = 50;
// 2026-07-20: %2 → %1 (kullanıcı "fazla fazla çıkıyor" dedi; ölçülen toplam %4.22 idi).
// 2026-08-15: %1 → 0 — efsanevi eşyanın tek kaynağı Legendary Dungeon (yukarıdaki blok).
// Bu değer NORMAL görev eşyaları içindir; legendary görev yolu aşağıda ayrı.
$legendary_quest_chance    = 0;   // ESKİ: 1
// ─── LEGENDARY QUEST — AYRI GÖREV TÜRÜ (Faz 9 · M1b, kullanıcı isteği 2026-07-20) ──
// Tavernada normal görevlerin YANINDA, ayırt edilebilir bir "legendary görev" çıkar.
// Görsel işaret (client'ın kendi mekaniği): konum 7 + canavar 139 (Gray Dragon).
// ⚠️ Yukarıdaki $legendary_quest_chance (%2) NORMAL görev eşyaları için GEÇERLİ KALIR;
//    bu blok onun ÜSTÜNE eklenen ayrı bir yoldur.
// ⚠️ Hangi yuvanın legendary olduğu quest_exp1'den DETERMİNİSTİK türetilir — poll'da
//    değişmemesi için şart (getPlayerSave her istekte çalışıyor).
// DENGE (kullanıcı kararı 2026-07-20 — "ORTA": ~45 görevde 1 legendary):
//    Oyuncu legendary görevi GÖRDÜĞÜ için hep onu seçer →
//    toplam ≈ (slot × item) + ((1−slot) × %50 eşya şansı × $legendary_quest_chance)
//           = (%12 × %14) + (%88 × %50 × %1) ≈ %2.1  → ÖLÇÜLEN: ~46 görevde 1
//    ⚠️ İlk sürüm %15/%20 idi ve ölçülen toplam %4.22'ydi (kullanıcı fazla buldu).
//    (Kaynak sunucu 100/100 kullanıyor = her sette garanti legendary — bilerek almadık.)
//    Oranı değiştirince ölçmeyi unutma: kâğıt üzerindeki çarpım normal-görev yolunu atlıyor.
/* 2026-08-15 — KAPATILDI (efsanevi eşyanın tek kaynağı Legendary Dungeon).
   ⚠️ Yalnız `$legendary_quest_item_chance = 0` yapmak YETMEZ: özel legendary görev
      tavernada GÖRÜNMEYE devam eder (konum 7 + Gray Dragon işaretiyle) ama ASLA
      efsanevi vermez — oyuncu için "bozuk görev" olur. Bu yüzden görev TÜRÜ de
      kapatılıyor: `getLegendaryQuestSlot()` `enabled` boşsa -1 döner ve hiçbir
      yuva legendary işaretlenmez.
   Geri açmak: enabled = true + item_chance'ı eski değerine (14) döndür. */
$legendary_quest_enabled     = false;  // ESKİ: true
$legendary_quest_slot_chance = 12;   // görev setlerinin yüzde kaçında legendary görev çıksın
$legendary_quest_item_chance = 0;    // ESKİ: 14 — legendary görev tamamlanınca eşya şansı (%)
// ─── Legendary GEM — gem mine düşme eğrisi (kullanıcı kuralı 2026-07-20) ─────
// şans% = amp × (1 − e^(−rate × n)),  n = toplanan BENZERSİZ legendary sayısı.
// Kontrol noktaları: n=1→%1.0 · 3→%2.9 · 10→%8.0 · 20→%12.7 · 30→%15.5 · 50→%18.1
// Ön koşul: en az 1 legendary (n=0 → %0). Uygulama: sf/legendary.php
$legendary_gem_curve_enabled = true;   // false → eski sabit $legendary_gem_chance
$legendary_gem_curve_amp     = 19.5;
$legendary_gem_curve_rate    = 0.0527;
// ─── `legendaries.r:` BİT HARİTASI PROBE'U (geçici teşhis) ───────────────────
// Boş = kapalı (normal koleksiyon gönderilir). Doluysa yalnız bu bit index'leri
// set edilir; oyuncunun scrapbook'ta hangi legendary hücrelerinin dolduğunu
// bildirmesiyle 384 bitin haritası çıkarılır. İzole paket → risk yok (D-28).
// Biçimler: '' (kapalı) · 'all' (384 bitin hepsi) · '0,1,8' · '64-71,104'
// TUR 1 (2026-07-20) SONUCU: 'all' gönderildi → client TÜM legendary'leri "bulundu"
// işaretledi. ⇒ paket adı, 48 baytlık boyut ve `-_` base64 alfabesi DOĞRU, mekanizma
// çalışıyor. Kapatıldı; artık oyuncunun GERÇEK koleksiyonu gönderiliyor.
// Kalan tek bilinmeyen: bit → eşya eşlemesi (aşağıdaki hipotez, sf/legendary.php).
// ✅ 4 PROBE TURUYLA ÇÖZÜLDÜ: bit = tür×16 + (resim−99)  → bkz. sf/legendary.php + D-31
//   tur1 'all' (mekanizma) · tur2 '0-7' (4 silah) · tur3 '52' (kalkan) · tur4 '0-15' (adım=16)
// Tekrar gerekirse: 'all' | '0-7' | '52' | '64-71,104'
$legendariesProbe = '';
$hourglass_100_chance = 1;
$druid_rage_trigger_chance = 35;
$druid_rage_max_crit_chance = 75;
$druid_rage_crit_damage_bonus = 360;

// Unlocks and limits
$defAllDungUnlocked = false;
$defToiletUnlocked = false;
$defUwUnlocked = false;
$uwMaxSoul = 10;
$dailyMushrooms = 500;
$maxDungeonsLight = 28;
$maxDungeonsShadow = 28;

// Arena manager
$arena = [
    1 => [5, 1, 72],
    2 => [100, 10, 360],
    3 => [2500, 40, 720],
    4 => [50000, 120, 1080],
    5 => [1000000, 320, 1440],
    6 => [25000000, 960, 2160],
    7 => [500000000, 2560, 2880],
    8 => [10000000000, 7680, 4320],
    9 => [250000000000, 30720, 8640],
    10 => [5000000000000, 153600, 21600],
];

$arena_calculator = [
    1 => [72, 57, 46, 36, 29, 23, 18, 15, 12, 9],
    2 => [360, 288, 230, 184, 147, 117, 94, 75, 60, 48],
    3 => [720, 576, 460, 368, 294, 235, 188, 150, 120, 96],
    4 => [1080, 864, 691, 552, 442, 353, 283, 226, 181, 144],
    5 => [1440, 1152, 921, 737, 589, 471, 377, 301, 241, 193],
    6 => [2160, 1728, 1382, 1105, 884, 707, 566, 452, 362, 249],
    7 => [2880, 2304, 1843, 1474, 1179, 943, 754, 603, 483, 386],
    8 => [4320, 3456, 2764, 2211, 1769, 1415, 1132, 905, 724, 579],
    9 => [8640, 6912, 5529, 4423, 3538, 2831, 2264, 1811, 1449, 1159],
    10 => [21600, 17280, 13824, 11059, 8427, 3537, 5662, 4529, 3623, 2899],
];

$sacrifice_multiply = 2;
$arena_multiply = 2;

// ─── ARENA MANAGER RÜN TAVANI ───────────────────────────────────────────────
// ⚠️ BU DEĞER ÖNCEDEN `sf/misc.php` İÇİNE GÖMÜLÜ SİHİRLİ SAYIYDI (1000) ve
//    kullanıcı "web shop'tan 2000 rün alıyorum ama arena manager 1000'i geçmiyor"
//    diye bildirdi. Diğer denge ayarları burada olduğu için buraya taşındı.
//
// NE YAPAR: `Misc::getArenaRuneForMath()` rünü bu değere kırpar. Kırpılmış değer
//   İKİ yerde birden kullanılır:
//     1) ÜRETİM BONUSU  → $sacrifice_bonus = round(rün / 100 * 5)
//        ve bu bonus üretimi DOĞRUDAN ÇARPAR:
//        $prodVal = (seviye × taban × $arena_multiply) × $sacrifice_bonus × boost
//     2) EKRANDA GÖSTERİLEN rün sayısı (idlesave alan 75)
//
// ⚠️ DENGE UYARISI: tavan = üretim çarpanının tavanı demek.
//     1.000 rün  → bonus  50 → üretim ×50   (şu anki)
//    10.000 rün  → bonus 500 → üretim ×500
//   Yükseltmeden önce arena manager ekonomisinin bunu kaldırdığından emin ol.
//
// ⚠️ SHOP TUTARLILIĞI: `shop/config.php` içindeki rün paketleri bu tavanı aşarsa
//    oyuncu kullanamayacağı rüne mantar öder. İkisi birlikte ayarlanmalı.
$arena_rune_math_cap = 1000;

// Rün TAKASI (istemci: "Choose an item to swap", act `playersmithswaprunes`).
$blacksmithMaxUpgradeLevel = 20;
// Eski sunucu 10. seviyeden sonraki geliştirmeleri sıfır maliyetle geçiriyordu.
// Ledger kaydı olmayan mevcut eşyalarda yalnız gerçekten ücretli olduğu kanıtlı
// 0..9 seviyeleri iade edilir; sonraki ücretli geliştirmeler bit maskesiyle izlenir.
$blacksmithLegacyPaidUpgradeLimit = 10;
// İki eşya arasında rünü yer değiştirir.
// ⚠️ 20 SABİT DEĞİL AMA DEĞİŞTİRMEDEN ÖNCE OKU: istemci düğmenin üstüne kendi
//    hesapladığı tutarı yazıyor ("OK (20 🍄)"). Buradaki değeri 20'den farklı
//    yaparsan ekranda yazan ile gerçekte alınan TUTMAZ. Değiştirilecekse istemci
//    tarafındaki sayı da ölçülüp eşitlenmeli.
$rune_swap_cost_mush = 20;

// Rune shop
$runes_enabled = true;
$rune_shop_unlock_at = 1000;
$rune_shop_max_items_per_shop = 1;
$rune_shop_chance_start = 100;
$rune_shop_chance_max = 100;
$rune_shop_chance_max_at = 50000;
$rune_shop_chance_curve = 1.3;
$rune_shop_value_start_min = 1;
$rune_shop_value_start_max = 2;
$rune_shop_value_max = 50;
$rune_shop_value_max_at = 250000;
$rune_shop_value_curve = 1.3;

// Events
$currEvent = 104;
$currSpecialSub = 41495;
$eventend = 1801242000;
$event_xpbonus = 2;
$event_goldbonus = 2;
$event_epicbonus = 50;
$event_mushbonus = 1;
$event_onlyWeekend = true;
$event_auto_rotate_daily = true;
$event_auto_rotate_last_date = '2026-12-12';
$oktoberfest = false;
$enable_mushroom_event = false;
$calenderset = 0;
$calendarShuffleOrder = '11,7,10,15,12,1,2,5,18,14,8,9,20,13,19,4,6,17,3,16';

// Hellevator
// DEAKTİF: başlangıç DA geçmişte olmalı. ⚠️ TUZAK: getHellevatorTiming içinde `if ($end <= $start)
// { $end = now + 365 gün; }` koruması var — bitişi geçmişe alıp başlangıcı gelecekte bırakırsan
// event KAPANMAZ, tam tersine 365 GÜNLÜĞÜNE AÇILIR. İkisi de geçmiş ve start < end olmalı.
// ★ BU İKİ SATIRI ELLE DÜZENLEME — araç kullan (üç tuzağı da kendisi halleder):
//     php scratchpad/hellevator_ctl.php durum
//     php scratchpad/hellevator_ctl.php ac 30        → 30 gün aç
//     php scratchpad/hellevator_ctl.php bitir 20     → bitişe 20 sn kalsın
//     php scratchpad/hellevator_ctl.php kapat        → tamamen kapat
//   Tuzaklar: (1) yukarıdaki 365 gün tuzağı, (2) elle hesapta yıl kayması (bir kez yaşandı),
//   (3) opcache dosyayı 2 sn geç görüyor. Araç üçünü de otomatik yönetir.
$hellevatorEventStart = 1784949825;   // AÇIK — 2026-07-25 03:23:45
// ⚠️ Test için event kapatıldı — UNIX ts (timezone-bağımsız).
// ⛔ D-153 DÜZELTMESİ: eski yorum "MySQL tz" diyordu, YANLIŞTI. Kodda hiç
// NOW()/UNIX_TIMESTAMP() yok; $CURRTIME saf PHP epoch. Gerçek sebep DST idi
// (Europe/Budapest), sf/eventcore.php içinde takvim tabanlı gün eklemeyle çözüldü.
// DEAKTİF: bitiş GEÇMİŞTE → döngü kapalıyken event kapalı kalır (Under Construction).
// Döngü açılınca ($hellevatorLoopEnabled=true) bu iki satır zaten YOK SAYILIR.
$hellevatorEventEnd = 1785036276;   // bitişe 15 sn — 2026-07-26 03:24:36
$hellevatorResetHours = 24;
// gttime alan 3 = ŞEHİR HARİTASINDAKİ PORTAL görünümü (oyun-içi kanıtlandı 2026-07-19:
// 4 yapılınca Under Construction yerine gri portal çıktı). SAVAŞ arka planıyla ilgisi YOK.
$hellevatorGttimeStyle = 1;
// ★★★ GUNLUK GERI ALMA — asansor her gece yarisi bu kadar kat GERI ALINIR.
//   Orijinal S&F mekanigi; Almanca dil paketi kesin: `gt_info_general_text` =
//   "Alle 24 Stunden wird der Hellevator 20 Etagen ZURUCKGESETZT, wodurch du die
//    Gegner auf diesen Etagen ERNEUT BESIEGEN kannst."
//   (EN/TR cevirisi "yukari cikar" diyor — YANLIS, ceviri hatasi. Bkz. `gt_delevel`.)
//   Amac ceza degil: ust seviye oyuncunun jeton farmlayabilmesi. Kat 500'u bitiren
//   oyuncunun baska yapacak isi kalmiyordu.
// ⚠️ 2026-08-15'e kadar bu ayar TANIMLIYDI ama HICBIR YERDEN OKUNMUYORDU — mekanik
//   hic yazilmamisti. Istemci sayaci ("20 kat geri alinmaya kalan sure") calisiyor,
//   sunucu hicbir sey yapmiyordu. `applyHellevatorDailyDelevel()` (req.php) ile bagli.
// ⚠️ BU AYAR **KAC KAT** DUSECEGIDIR — ZAMANLAMA DEGIL. Zamanlama asagidaki
//    `$hellevatorDelevelTestSeconds`. 0 yapmak mekanigi komple KAPATIR (sayac
//    ekranda donmeye devam eder, ama kat hic dusmez). Kullanici 2026-08-15'te
//    ikisini karistirdi; ayirt edici cumle: BU = kac kat, O = ne kadar sikligi.
$hellevatorResetFloors = 20;
// ⚠️⚠️ SADECE TEST — CANLIDA **0** OLMAK ZORUNDA.
//   0  = normal: geri alma her gece yarisi (yerel saat).
//   >0 = pencere bu kadar SANIYE olur. Hem sunucudaki dusus hem istemcideki geri
//        sayim (`gtsave[2]` = NextResetDate) AYNI anda hizlanir — ikisi tek kaynaktan
//        geliyor (`getHellevatorDelevelWindow()`), yoksa sayac biter ama kat dusmez.
//   ⚠️ 30 saniyede bir 20 kat: ekrani acik unutursan test hesabi hizla kat 1'e iner.
//   ⚠️ Yalniz DELEVEL hizlanir; gunluk jeton kovasi / sandik claim'i gercek takvim
//      gununde kalir (onlar `date('Ymd')` okumaya devam ediyor).
//   ⚠️ ZAMANLAMA ANAHTARI BU. Yukaridaki `$hellevatorResetFloors` KAC KAT dusecegi.
//      0'a cekince pencere ANINDA 24 saate doner ve mod degisimi yuzunden bedava bir
//      dusus YASANMAZ (isaret modu +/− ile tasiyor — bkz. getHellevatorDelevelWindow).
$hellevatorDelevelTestSeconds = 0;
$hellevatorMaxTickets = 10;
$hellevatorTicketRegenSeconds = 1800;
// ★★★ HELL TOKEN / KAT = 1  (2026-07-28 duzeltmesi — onceki deger 3'tu)
//   Kullanici bildirimi: *"Dogru versiyonu 1 2 3 4 5 6 diye artmasiymis."*
//   REFERANS SUNUCU KANITI (bu depoda saklanan PandoraSF loglari):
//       gtmonsterreward:1/1/2/...   -> 2 jeton  (kat 2)
//       gtreward:1/1/5/...          -> 5 jeton  (kat 5)
//   Ikisi de 3'un kati DEGIL; jeton = KAT. Dil paketi de dogruluyor
//   (`gt_tutorial_text_03`: "The number of Hell Tokens ... depends on the floor").
//   3 ile kat 1 = 3 jeton oluyordu; hem ilerleme yanlisti hem gunluk kampanya
//   (`hellevatorDailyCampaignGoal`) uc kat hizli doluyordu.
$hellevatorPointMultiplier = 1;
// ─── KAPANIŞ SONRASI ÖDÜL PENCERESİ (kullanıcı kararı 2026-07-21) ───────────
// Event bittikten sonra Hellevator ekranı bu kadar GÜN daha AÇIK kalır:
//   · oyuncu sıralama ödülünü ve biriken sandıklarını alabilir
//   · DÖVÜŞ YAPAMAZ — `grouptournamentbattle` kapanışta durum döndürüp çıkıyor (req.php)
// Süre dolunca ekran tamamen kapanır; döngü açıksa cooldown'a girer.
// Kullanıcı "7 veya 14, sen seç" dedi → 14 seçildi: oyuncu iki hafta boyunca
// oyuna hiç girmese bile ödülünü kaçırmaz (1 gün fazla risliydi).
$hellevatorClaimDays = 14;
// ─── Beelzebub günlük snack bonusu (gtbonus paketi) — PandoraSF logu 2026-07-26 ───
// `gtbonus:{tip}/{güç}` · tip 14 = "+%1% more weapon damage" (gt_snack_14).
// Event 1. günü 0, sonraki her gün +perDay, tavan cap. Logda 12 ve 18 görüldü (6'nın katları).
$hellevatorSnackBonusPerDay = 6;
$hellevatorSnackBonusCap = 60;
// ─── Hellevator DÖNGÜSÜ (kullanıcı kararı 2026-07-19) ───────────────────────────────────
// 25 gün AÇIK → 40 gün cooldown → tekrar açılır. Sonsuz döngü.
// Her yeni döngü başında TÜM oyuncuların Hellevator verisi SIFIRLANIR (puan/kat/sandık/snack).
// Kazanılmış portre ödülü (hellevator_reward_frame_end) sıfırlanmaz.
//
// Döngü AÇIKKEN aşağıdaki $hellevatorEventStart/$hellevatorEventEnd YOK SAYILIR; zamanlama
// DB'deki `sf_settings.hellevator_cycle_anchor` çapasından hesaplanır.
// Faz 4 admin paneli: döngüyü aç/kapat + "şimdi baştan başlat" (çapayı now yapar).
// DEAKTİF (kullanıcı kararı 2026-07-19): Hellevator şimdilik kapalı. Faz 4 admin panelinden
// açılacak → "başlat" butonu: sf_settings'e hellevator_loop_enabled='1' + hellevator_cycle_anchor=now
// yazar; döngü sıfırdan başlar ve event anında açılır. Kod tarafında başka değişiklik gerekmez.
$hellevatorLoopEnabled = false;
$hellevatorOpenDays = 25;
$hellevatorCooldownDays = 40;

// ─── LEGENDARY DUNGEON ("DoT" / IADungeon) ───────────────────────────────────────
// Client 15.200 bu özelliği TAM destekliyor; sunucu tarafı sıfırdan yazılıyor.
// ⚠️ unlockfeature ile AÇILMAZ — görünürlük yalnız `iadungeontime` penceresinden gelir.
// Alan düzeni orijinal sunucudan doğrulandı (.claude/30.701ALL.har):
//     iadungeontime:{tema}/{açılış}/{kapanış}/{kapanış+grace}
// Gerçek S&F penceresi 9 gün 4 saat açık + 1 gün grace idi.
// Üretim varsayılanı güvenli biçimde KAPALI. Yerel geliştirmede
// `.claude/local/settings.local.php` bunu true yapar; canlıda ise Admin Events
// `dot_enabled` anahtarıyla planlı olarak açar. Böylece kaynak dosyayı yüklemek
// etkinliği yanlışlıkla başlatmaz.
$dotEnabled = false;
// ★ IADungeonType — 2026-08-10'da DÜZELTİLDİ (eski tablo 2 kat büyüktü, bkz. D-168):
//   1 = Treat    "Diabolical Company Party"  (Cadılar Bayramı)
//   2 = Gloria   "Lord of the Things"        (Noel)
//   3 = Wizard   "Fantastic Legendaries…"    (Paskalya)
//   4 = Birthday "Shady Birthday Bash"       (yıldönümü, Haziran sonu)
// Değeri 4 bırakıyoruz: oyun-içi "SHADY BIRTHDAY BASH" göründüğü ÖLÇÜLDÜ — yani
// 4=Birthday eşlemesi zaten kanıtlı. (Eski yorum "4=Gloria" diyordu ve çelişki
// D-167'de açık soru olarak duruyordu; artık kapandı.)
// ⚠️ Tema değiştirirsen `dot/<tema>_rooms0N` asset'lerinin VAR olduğunu doğrula:
//    birthday'de `birthday_rooms04` YOK, onun yerine `04a`/`04b` var → $dotLook=4 riskli.
$dotType = 4;                // Birthday — oyun-içi doğrulandı
$dotMinLevel = 50;           // giriş için gereken seviye
// ★ Ultimate mod giriş bedeli (mantar). 2026-08-10'a kadar HİÇ ALINMIYORDU.
// ⚠️ 650 CLIENT'TA GÖMÜLÜ (`SetUltimateEnterButtonValues` → `i32.const 650`) ve
//    buton "ENTER (650 🍄)" yazıyor. Burayı değiştirirsen arayüz YALAN söyler ve
//    client butonu ≥650 mantara göre aktifleştirmeye devam eder. 0 = bedava.
$dotUltimateCost = 650;
$dotGraceHours = 24;         // kapanıştan sonra koşuyu bitirme/ödül alma süresi
// TEST PENCERESİ: şu an AÇIK (portalın şehir haritasında çıkması için).
// Kapatmak için $dotEnabled = false yeterli.
$dotEventStart = 1785715200; // 2026-08-03 00:00 UTC  (test penceresi AÇIK)
$dotEventEnd   = 1788220800; // 2026-09-01 00:00 UTC (yerel kabul/test penceresi)
// ⚠️ Pencere geçmişte kalırsa $dotEnabled=true olsa bile portal ÇIKMAZ —
// görünürlük yalnız `iadungeontime` penceresinden geliyor. Test etmeden önce bak.
// ── DoT: hangi paketler client'a gönderilsin? ────────────────────────────────────
// Geçerli anahtarlar: 'save','map','stats','cost','lists'. Deneysel bir paket
// bozuksa portal/mod-seçim ekranını ayakta tutmak için tek tek kapatılabilir.
//
// ★★★ 2026-08-04 — `save` ve `map` BİÇİMİ ARTIK TAHMİN DEĞİL, KANIT:
//   · `iadungeon.iadungeonsave` = 50 slot. Düzen `iadungeonsaveDataType` üzerindeki
//     [MessageOrder] özniteliklerinden okundu (scratchpad/il2cpp_attrs.php order).
//     Önceden 23 değer gidiyordu → client 49. slota kadar konumla okuduğu için
//     istisna atıyor ve YANITIN TAMAMI düşüyordu. "Save hiç uygulanmıyor"un kök nedeni.
//   · `iamap` = kat başına 3 değer (roomCount/bossFaceId/extraCount) + oda başına
//     TEK değer. Client'ın WASM gövdesinden okundu (scratchpad/wasmfn.js).
//     StartRoom/EndRoom kabloda YOK — client 1'den başlayıp kendisi topluyor.
$dotPackets = ['save', 'stats', 'cost', 'map', 'lists'];
// 🔬 `iadungeonsave` oyun-içi doğrulama probu: room=33 / rooms_total=77 gönderilir
// ve 1. blessing yuvasına (tip 1, güç 25, süre 5) ikon düşer.
// Ekranda "33/77" + ikon → save işleniyor. "0/0" kalırsa biçim hâlâ yanlış.
$dotSaveProbe = false;
// 🔬 iadungeon20cost self-index probe (görüntülenen sayı → probe çalışır)
$dotCostProbe = false; // 0/0'i beslemiyor - eleme yapildi
// Reconnect/POLL modeli de tam kurulmalıdır. `cost` olmadan ölüm ekranındaki
// "+20% HIT POINTS" fiyatı boş kalıyor; `map` olmadan doğrudan genel görünüme
// dönüldüğünde kat kartları siyah/boş açılabiliyor. İki paket de artık client
// WASM'i, harness ve gerçek WebGL akışıyla doğrulandı.
$dotVerified = ['save', 'stats', 'cost', 'map', 'lists'];
// 🔬 stats alan sırası ÇÖZÜLDÜ (0=items 1=epics 2=keys 3=gold[SILVER] 4=attempts) → probe kapalı.
$dotStatsProbe = false;

// Döngü modu (Hellevator ile aynı mimari; açıkken üstteki start/end YOK SAYILIR).
// Faz 4 admin paneli: sf_settings → dot_loop_enabled='1' + dot_cycle_anchor=now.
$dotLoopEnabled = false;
$dotOpenDays = 10;
$dotCooldownDays = 80;

// Beelzebub's Emporium: snack'ler MANTAR ile alınır (kullanıcı kararı 2026-07-19).
// Fiyat/güç/süre slot başına gtsave'de tutulur; bu ayar sadece "teklifleri yenile" bedelidir. 0 = bedava.
$hellevatorMerchantRerollCost = 1;

// Quality of life
$justBestPots = true;
$infiniteBeer = false;
$infiniteWheel = false;
$skipAdventureTravel = true;
$adventureMushSkip = 1;

// Messages and client
$showinfo = '0';
$androidversion = '2.000';

// ─── YEREL GELISTIRME OVERRIDE  (D-129) ────────────────────────────────────
// ─── LANDING: SUNUCU LISTESI  (D-131) ──────────────────────────────────────
// Ana sayfada (`landing.php`) gosterilir. Sirasi ekrandaki siradir; ILKI
// hero'daki "PLAY" dugmesinin hedefi.
//
// ⚠️ KONUM ONEMLI (D-135): asagidaki yerel override bloguyla ayni dosyada ve
//    ONDAN ONCE olmak ZORUNDA. Asagida tanimlansaydi override calistiginda
//    `$sites` henuz var olmaz, `isset()` false doner ve yerelde PLAY dugmesi
//    canli adrese giderdi. (Tam olarak bu yasandi.)
//
// ⚠️ TEK KLASOR MIMARISI: butun sunucular AYNI dosyalari kullanir, yalnizca
//    VERITABANI farklidir. Yeni sunucu acmak = yeni DB + buraya bir blok.
//    Ayri klasor/kurulum GEREKMEZ.
//
// db : BOS BIRAKILIRSA bu sunucunun kendi acik baglantisi kullanilir
//      (`$database_name`). Yani s1 icin doldurmaya gerek yok.
//      s2/s3 icin o veritabaninin bilgisi yazilir.
//      Erisilemezse sayfa COKMEZ — o kartin sayilari '—' gosterilir.
//
// ★ ETIKET (kullanici, 2026-08-17): "S1 yazma, Server1 Server2 gibisinden yaz."
// ★ opened : "NEW" rozeti bu tarihten sonraki BIR HAFTA gorunur, sonra
//            KENDILIGINDEN kalkar. Elle silmek gerekmez. Tarih bossa rozet hic
//            cizilmez. Yeni sunucu acarken buradaki tarihi guncelle.
// ★ db     : parolalar yukaridaki `$sfServerPasswords` tablosundan gelir —
//            ayni sirri iki yere yazmamak icin. Kullanici adi = DB adi.
$sites = [
    's1' => [
        /* ★ ETIKET "World" (kullanici karari 2026-08-17): oyunun KENDI dunya
           secme listesi de "World N" gosteriyor — ad config'ten DEGIL dil
           paketinden turuyor (`world` = "World", istemcide
           `GetLocalizedWorldName` / `WorldSelectLocaHelper`). Landing ile oyun
           ayni dili konussun diye burasi da World oldu.
           ⚠️ ALT ALAN ADI `sN.` OLARAK KALIR — o bir makine adi, oyuncuya
              gosterilmiyor. Degistirmek DNS + DB secimini kirar. */
        'label' => 'World1',
        // ⚠️ `note` EKRANA CIZILIYOR — buraya Turkce yazma. Site ingilizce.
        //    (Bir kez yasandi: kartlarda "Ana sunucu"/"Yeni sunucu" gorundu.)
        'note'  => '',
        // ⚠️ Oyun alt alan adina gonderiliyor: landing kok alan adinda, oyun
        //    `sN.` alt alan adinda yasar (index.php ust taraf). Boylece
        //    `roadpvp.online` ve `s1.roadpvp.online` AYNI sayfayi gostermez.
        //    (Yerelde `.claude/local/settings.local.php` bunu `/?play=1` yapar.)
        // ⚠️ 2026-08-09: burada YEREL deger (`localhost`) kalmisti. Bu dosya CANLI
        //    degerleri tutar; oyle yuklenirse landing'deki PLAY dugmesi oyuncuyu
        //    `localhost`a gonderirdi. Yerel deger zaten override'dan geliyor.
        'url'    => 'https://s1.roadpvp.online/?play=1',
        'opened' => '2026-01-01',   // eski sunucu — rozet cikmaz
        'db'     => [],             // bos = bu sunucunun kendi baglantisi
    ],
];

$sitesOpenedDefault = '2026-08-17';   // yeni dunya acilis tarihi → 1 hafta "NEW"

/**
 * Ikinci ve sonraki dunyalari `$sfServerPasswords`tan URETIR (landing listesi).
 *
 * ★★★ SINIR YOK: `$sfServerPasswords` ANAHTARLARI uzerinde gidilir.
 * ⚠️⚠️ ILK HAL: `for ($__i = 2; $__i <= 6; $__i++)` — **UST SINIR SABITTI.**
 *    `config1.php`in listesi (`sf_client_server_list`) tabloyu geziyordu ama
 *    `$sites` 6'da duruyordu ⇒ 7. dunya OYUN ICINDE gorunuyor, LANDING'DE
 *    gorunmuyordu. Test ile yakalandi.
 * ⚠️⚠️⚠️ IKINCI HAL DE BOZUKTU — kullanici gordu: *"Oyun icinde 7.localhost
 *    geldi ama landingde World 6 ya kadar var."* Sebep SIRALAMAYDI:
 *      · `$sites` bu dosyada BIR KEZ kuruluyordu (satir ~854'te DONUYORDU)
 *      · yerel override en SONDA (satir ~882) okunuyor
 *      · `config1.php` ise tabloyu CAGRI ANINDA okuyor
 *    ⇒ tabloya `$sites` kurulduktan SONRA dokunan her sey oyuna gelir,
 *      landing'e gelmez. Iki ayri gercek kaynak yine olusmus oluyordu.
 * ★ COZUM: uretim artik FONKSIYON. Override'dan SONRA yeniden cagriliyor
 *   (bu dosyanin en altinda), boylece tablo nerede degistirilirse degistirilsin
 *   landing ile oyun AYNI listeyi gorur.
 *
 * ⚠️ `db` DOLDURULUYOR (s1'in aksine): landing kok alan adinda calisir ve o
 *    anda acik olan baglanti s1'inkidir; diger dunyalarin sayilarini gormek
 *    icin ayri baglanti sart. Erisilemezse kart soluk cizilir, sayfa COKMEZ.
 *
 * @param array $elle  elle tanimli girdiler (s1) — oldugu gibi korunur
 */
function sf_build_world_sites(array $elle): array
{
    $parolalar = (array) ($GLOBALS['sfServerPasswords'] ?? []);
    $onek      = (string) ($GLOBALS['sfServerPrefix'] ?? '');
    $acilis    = (string) ($GLOBALS['sitesOpenedDefault'] ?? '');
    /* Alan adi tabani: `s1.roadpvp.online` → `roadpvp.online`. Onek yoksa
       deger oldugu gibi kalir (yerelde `localhost`). */
    $taban = (string) preg_replace('/^s\d+\./', '', (string) ($GLOBALS['clientWeb'] ?? ''));

    $nolar = array_map('intval', array_keys($parolalar));
    sort($nolar);
    foreach ($nolar as $no) {
        if ($no <= 1) { continue; }          // s1 elle tanimli (kendi DB'si)
        $elle['s' . $no] = [
            'label'  => 'World' . $no,       // bkz. s1 etiketindeki not
            'note'   => '',                  // ⚠️ ekrana cizilir — Turkce yazma
            'url'    => 'https://s' . $no . '.' . $taban . '/?play=1',
            'opened' => $acilis,
            'db'     => [
                'host' => 'localhost',
                'name' => $onek . $no,
                'user' => $onek . $no,
                'pass' => $parolalar[$no],
            ],
        ];
    }
    return $elle;
}

/* Ilk kurulum — yerel override bu listeyi (ozellikle s1'in `url`ini) yamalayabilsin
   diye burada bir kez cagriliyor; dosyanin EN ALTINDA tekrar cagrilacak. */
$sites = sf_build_world_sites($sites);

// APK indirme baglantisi. BOSSA landing'deki dugme "APK — SOON" olarak PASIF
// cizilir (calismayan bir baglanti vermektense sebebini soylemek daha durust).
// Dosya hazir olunca ornegin: 'https://roadpvp.online/dl/roadpvp.apk'
$apkDownloadUrl = 'https://files.catbox.moe/nn1m40.apk';

/* ── PC ISTEMCISI (.exe) — landing'deki DOWNLOAD CLIENT dugmesi  (D-251) ──────
 * ★ APK ILE AYNI MANTIK (kullanici karari 2026-08-18: *"download .exe dosyasini
 *   link olarak koyacagim apk download gibi yap"*): dosyayi bir dis barindiriciya
 *   yukleyip TAM ADRESI buraya yaz. Ornek:
 *       $clientDownloadUrl = 'https://files.catbox.moe/knk4ne.zip';
 *
 * ⚠️ NEDEN DIS BARINDIRICI MANTIKLI: istemci ~66 MB. Kendi sunucumuzdan servis
 *    etmek her indirmede o kadar bant genisligi demek; ustelik `.exe` dosyasi
 *    FTP ile her surumde yeniden yuklenmek zorunda kalir.
 *
 * ⚠️ BOS BIRAKILIRSA landing dosyayi KENDI ARAR (`download/RoadPvP.exe`) —
 *    yerel testte ve dosyayi kendi sunucumuza koymak istedigimizde bu yol
 *    calisir. Ikisi de yoksa dugme "CLIENT — SOON" olarak SOLUK durur; olu bir
 *    indirme baglantisi HIC dugme olmamasindan kotudur.
 * ⚠️ AYAR DOSYADAN ONCE GELIR: burasi doluysa `download/` klasorune bakilmaz. */
$clientDownloadUrl = 'https://files.catbox.moe/knk4ne.zip';

// `settings.local.php` VARSA yukaridaki ayarlari EZER.
//
// ★ NEDEN: bu dosya CANLI degerleri tutar (production DB, s1.roadpvp.online).
//   Yerelde test ederken ayni dosyayi ileri geri duzenlemek gerekiyordu ve
//   2026-08-02'de tam bu yuzden oyun yerelde acilmaz oldu: DB adi production'a
//   cevrildi ama host `localhost` kaldi → "Plugin 'mysql_native_password' is
//   not loaded". Artik canli degerler BURADA kalir, yerel farklar ayri dosyada.
//
// ⛔ `settings.local.php` SUNUCUYA YUKLENMEZ. Yuklenirse canli sunucu yerel
//    veritabanina bakmaya calisir ve oyun acilmaz.
//
// ⚠️ Runtime'dan (PDO'nun kuruldugu yer) ONCE cagrilmali — sonra cagrilirsa
//    baglanti zaten eski degerlerle kurulmus olur.
// ⚠️ YOL `.claude/local/` — kullanici FTP'ye yuklerken `.claude` klasorunu
//    komple haric tutuyor (D-131). Boylece "hangi dosyayi yuklemeyeyim?"
//    diye tek tek hatirlamasi gerekmiyor: TEK bir klasor disarida kaliyor.
// ⚠️ `SF_SKIP_LOCAL_OVERRIDE`: yalniz harness'lar icin. Coklu sunucu testi
//    CANLI davranisi olcuyor (hangi alt alan adi hangi DB'ye gider); yerel
//    override devrede olsaydi hepsi `sfgame`e duser, test hicbir sey olcmezdi.
if (!defined('SF_SKIP_LOCAL_OVERRIDE') && is_file(__DIR__ . '/.claude/local/settings.local.php')) {
    require __DIR__ . '/.claude/local/settings.local.php';
}

/* ★★★ DUNYA LISTESI YENIDEN URETILIYOR — override'dan SONRA  (D-249)
   Kullanici bildirdi: *"Oyun icinde 7.localhost geldi ama landingde World 6 ya
   kadar var."* Kok neden SIRALAMAYDI: `$sites` yukarida bir kez kurulup
   DONUYORDU, `config1.php` ise `$sfServerPasswords`i CAGRI ANINDA okuyor.
   Tabloya bu satirdan once dokunan her sey (ozellikle yerel override) oyuna
   geliyor, landing'e gelmiyordu.
   ⚠️ ONCEKI CAGRI SILINMEDI: override'in `$sites['s1']['url']`i yamalayabilmesi
      icin liste ondan ONCE de var olmali. Burada yalniz URETILEN kisim tazelenir;
      elle/override ile yamanmis girdiler oldugu gibi korunur. */
$sites = sf_build_world_sites($sites);

/* `req.php` bu sabiti include'dan once kurar. CORS/preflight burada, PDO'dan
   ONCE bitirilir: OPTIONS istegi DB baglantisi veya oyun dispatcher'i acmaz. */
if (defined('SF_GAME_PROTOCOL_REQUEST') && SF_GAME_PROTOCOL_REQUEST) {
    sf_apply_game_protocol_cors();
}

// Test surecinde PDO kurulmasin — canli parolalarla yerelden baglanti denemesi
// anlamsiz ve yavas olurdu (harness zaten yalniz secim mantigini olcuyor).
if (!defined('SF_SKIP_LOCAL_OVERRIDE')) {
    require __DIR__ . '/sf/settings.runtime.php';
}

// ── Premium üyelik + özel portre yükleme (Faz 9 · M1d / Faz 7 md.10) ──────────
$premiumPrice = 85000;   // Premium fiyatı (mantar)
$premiumDays  = 30;       // 0 = süresiz; >0 ise abonelik gün sayısı
// Günlük bonus (ROADMAP F-10). Günde bir kez, YALNIZ aktif premium alır.
// ⚠️ ARTIK KULLANILMIYOR — yerini aşağıdaki $premiumGifts['daily'] aldı.
//    Değerler eski `sf_premium_daily_*` fonksiyonları için duruyor.
$premiumDailyMush = 1500;    // mantar/gün
$premiumDailyGold = 250000;  // legacy fallback; current daily gift below is authoritative

/* ─── PREMIUM AYRICALIKLARI (liste md.21) ────────────────────────────────────
   Anahtarlar `gm_mult()` anahtarlarıyla AYNI olmak zorunda; motor onlarla
   eşleştiriyor (sf/premium.php → sf_premium_mult). Değer YÜZDE.
   0 yapılan ayrıcalık tamamen kapanır.
   ⚠️ `base_stats` gm anahtarı DEĞİL, ayrı yoldan uygulanıyor
      (Player::getTotalStats) — ödül değil karakter özelliği olduğu için.
   ⚠️ İstenip de yazılamayan iki madde ve sebepleri sf/premium.php'de. */
$premiumPerks = [
    'tavern_exp'  => 50,    // meyhane görevlerinden +%50 XP
    'tavern_gold' => 50,    // meyhane görevlerinden +%50 altın ve daha yüksek tavan
    'dungeon_exp' => 25,    // zindan dövüşlerinden +%25 XP
    'base_stats'  => 10,    // +%10 temel stat
];

/* ─── PREMIUM HEDİYELERİ — günlük · haftalık · aylık (liste md.21) ───────────
   Bir periyodun TÜM değerleri 0/boş olursa o hediye kapanır ve sayfada
   görünmez. Türler: mush · gold · hourglass · luckycoin · wood · stone ·
   souls · metal · arcane · petfood  (bkz. sf/rewards.php).
   ⚠️ `gold` ALTIN cinsinden (DB'ye ×100 silver yazılır). Ekonomi tavanlarıyla
      uyumlu tutulur; periyot hediyesi tek başına milyarlarca altın üretmez.
   ⚠️ `wood`/`stone` GİZLİ DEPOYA gider, taşan kısım ana depoya (D-198).
   ⚠️ `petfood` HER RENKTEN o kadar demektir (mağaza paketleriyle aynı kural). */
$premiumGifts = [
    'daily' => [
        'mush' => 1500,  'gold' => 250000, 'hourglass' => 5,  'luckycoin' => 2,
        'wood' => 250000, 'stone' => 250000,  'souls' => 50000,
        'metal' => 2500, 'arcane' => 2500,    'petfood' => 25,
    ],
    'weekly' => [
        'mush' => 7500,  'gold' => 1500000, 'hourglass' => 25, 'luckycoin' => 10,
        'wood' => 1500000, 'stone' => 1500000, 'souls' => 300000,
        'metal' => 15000, 'arcane' => 15000,   'petfood' => 150,
    ],
    'monthly' => [
        'mush' => 25000, 'gold' => 7500000, 'hourglass' => 100, 'luckycoin' => 40,
        'wood' => 5000000, 'stone' => 5000000, 'souls' => 1000000,
        'metal' => 50000, 'arcane' => 50000,   'petfood' => 500,
    ],
];

// ─── SÜRELİ BOOST (ROADMAP F-1, sf/boost.php) ───────────────────────────────
// Yüzde 0 yapılırsa o boost KAPANIR (satılmaz, sayfada bölüm görünmez).
// XP boost'u addExp()'te (tüm XP kaynakları), altın boost'u gm_mult()'ta uygulanır.
$boostXpPercent   = 50;     // +%50; merkezi XP tavanının içinde kalır
$boostGoldPercent = 50;     // +%50; Tavern ödülü ve tavanı birlikte yükselir
$boostHours       = 24;     // tek satın almanın süresi (saat)
$boostXpPrice     = 750;    // mantar
$boostGoldPrice   = 750;    // mantar

// ─── HONOR KALKANI (ROADMAP F-11, sf/honor_shield.php) ──────────────────────
// Arena YENİLGİSİNDE honor kaybını engeller. Rakibin kazancı korunur.
// Fiyat 0 yapılırsa özellik KAPANIR (satılmaz, sayfada bölüm görünmez).
$honorShieldPrice = 600;    // mantar
$honorShieldHours = 24;     // tek satın almanın süresi (saat)
$portraitUploadQuota    = 5;              // oyuncu başına saklanabilir özel portre
$portraitUploadPerHour  = 3;              // saatlik yükleme limiti (spam koruması)
$portraitUploadMaxBytes = 2097152;        // 2 MB
$portraitUploadMaxSide  = 2000;           // en/boy üst sınırı (piksel)
$portraitUploadMaxPixels = 4000000;       // toplam piksel (decompression bomb koruması)
$portraitUploadOutSide   = 600;           // çıktı kare boyutu (yerleşik portrelerle aynı)

// ══════════════════════════════════════════════════════════════════════════════
// ARENA — GUNLUK BEDAVA "XP DOVUSU" HAKKI  (Faz 10 · N4a, 2026-07-26)
// ══════════════════════════════════════════════════════════════════════════════
// x.txt: "Bedava 10 hak bitene kadar mantar istememeli, sayac dogru artmali."
// ONCEDEN: req.php `playerarenafight` yalnizca 10 dk cooldown uyguluyordu ve
// cooldown icindeki HER dovuste 1 mantar aliyordu → hak dolmamisken bile ucret.
$arenaFreeXpFightsPerDay = 10;

// Sayaci client'a gonder mi?  (Faz 10 · N4a → ÇÖZÜLDÜ 2026-07-26, D-78)
//
// ★ DOGRU YOL: sayac AYRI BIR ANAHTAR DEGIL, `ownplayersave.playerSave:` dizisinin
//   BIR PARCASI. Client'in playersaveDataType property'sindeki oznitelik:
//        [MessageOrder(30, 31, 1)]  →  bayt 30..31  →  playerSave[7] YUKSEK 16 bit
//   (level ayni slotun DUSUK 16 biti: [MessageOrder(28, 29, 1)])
//   Dizin = floor(baslangicBayti / 4). Cikarim araci: scratchpad/il2cpp_attrs.php
//   Uygulama yeri: sf/account.php → getPlayerSave() → $ret[7]
//
// ⛔ ELENEN FORMLAR (hepsi denendi, ikisi OYUNU BOZDU) — TEKRAR DENEMEYIN:
//    1) `ownplayersave:8/<sayi>`                        -> giris bozuldu (D-69)
//    2) `pvpbattlewithexpcount:` + `...Set:1` (ciplak)  -> cokme yok ama ETKI DE YOK
//    3) (2) + `ownplayersave.pvpbattlewithexpcount:`    -> giris tekrar bozuldu
//    Sebep artik biliniyor: DTO alanlari tel uzerinde AD ile TASINMIYOR; yalnizca
//    bayt-ofset tabanli playerSave dizisiyle geliyor.
//
// false yaparsan sayac 0 gonderilir (kill switch); level ve diger her sey aynen calisir.
$arenaSendXpFightCount = true;

// ── ARENA DOVUS ODULU (savas sonucu ekranindaki XP / LOOT satirlari) — D-81 ──
// Taban: gorev formulunun aynisi, TEK sure birimi, SALDIRANIN seviyesiyle
// (`Account::getArenaFightReward()`), ardindan asagidaki oranla carpilir.
// Etkinlik bonuslari gorevlerdeki yoldan gecer → "incl. 2x event bonus" dogru cikar.
// ⚠️ Odul YALNIZ gunluk bedava "XP dovusu" hakki icinde verilir (bkz. yukarisi).
//
// 0.0 yaparsan o satir ekranda hic gorunmez.
$arenaXpFightRewardFactor = 0.25;    // XP  = 1 birimlik gorev XP'sinin %25'i
// ⚠️ Orijinal sunucu HAR'inda arena galibiyetinde gold 0 idi; ganimet satirini
//    kullanici istedigi icin kucuk bir deger verildi. Istemezsen 0.0 yap.
$arenaGoldFightRewardFactor = 0.10;  // GOLD = 1 birimlik gorev altininin %10'u

// Gunluk bedava "XP dovusu" hakki (ekrandaki 10/10) DOLDUKTAN sonraki dovusler.
// Oyuncular mantar odeyip / cooldown bekleyip dovusmeye devam ediyor; bu carpan
// o dovuslerdeki XP+altin odulunu belirler (honor zaten her zaman veriliyor).
//   1.0 = bedava haktakiyle AYNI odul  (varsayilan — kullanici istegi, D-84)
//   0.5 = yarisi · 0.0 = kota sonrasi odul YOK (orijinal oyun davranisi)
// ⚠️ 1.0'da mantar → XP donusumu sinirsizdir; denge icin dusurmek istersen buradan.
$arenaRewardAfterFreeQuotaFactor = 1.0;

// KAYBEDINCE ganimet kaybi — ekranda "%1 lost" satiri (fight_result_gold_lost).
// Client ayni gold alanini NEGATIF gorunce "lost" yaziyor; yani satirin cikmasi
// icin altin GERCEKTEN dusulmeli. Oyuncunun o anki altininin ORANI kadar dusulur.
// ⚠️ Orijinal oyunda arena yenilgisinde altin kaybi YOKTUR — bu kullanici istegi.
//    0.0 yaparsan tamamen kapanir (ve "loot lost" satiri ekranda cikmaz).
// ⚠️ Honor kalkani aktifken ceza UYGULANMAZ.
$arenaGoldLossFactor = 0.01;   // kaybedince altinin %1'i

/* ⚠️ `$sites` / `$apkDownloadUrl` BURADAN YUKARI TASINDI (D-135).
   Sebep: yerel override (`.claude/local/settings.local.php`) dosyanin ORTASINDA
   yukleniyor. Buradaki tanimlar ondan SONRA geldigi icin override onlari
   goremiyordu → yerelde PLAY dugmesi canli adrese (`s1.roadpvp.online`)
   gidiyordu. Tanimlar artik override'dan ONCE. */

// Autonomous players require no cron or manual worker command. On web requests
// this bootstrap starts the single background supervisor (or performs a locked
// web fallback tick on hosting plans that disable detached processes).
if (PHP_SAPI !== 'cli') {
    require_once __DIR__ . '/sf/autoplayer_bootstrap.php';
    sf_ap_register_web_bootstrap(is_array($autoPlayers ?? null) ? $autoPlayers : []);
}
