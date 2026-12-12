<?php
/* ── LANDING KAPISI (ROADMAP Faz 7 md.3: "oyun doğrudan açılmayacak") ──────────
   Çıplak domain → landing sayfası. Oyun yalnız `?play=1` ile açılır
   (landing'deki PLAY butonu oraya gider).

   ⚠️ NEDEN TAM EN ÜSTTE: bu dosyada HTTPS yönlendirmesi (satır ~141) çıktı
      başladıktan SONRA header() çağırıyor ve output_buffering=0. Buraya bir
      şey basılırsa o yönlendirme sessizce ölür (daha önce bir kez yaşandı).
      Bu blok settings.php'den bile ÖNCE ve hiçbir çıktı üretmiyor.
   ⚠️ Yalnız GET yönlendirilir; POST/HEAD ve `?req=` (client protokolü) dokunulmaz. */
/* ── HANGI ALAN ADI? ────────────────────────────────────────────────────────
   ⚠️ TEK KLASOR mimarisinde (D-131) `roadpvp.online` ve `s1.roadpvp.online`
      AYNI dosyalari calistiriyor. Ayrim yapilmazsa ikisi de ciplak adreste
      landing basar → ayni sayfa iki adreste cikar. (Kullanici yakaladi.)

   KURAL: `sN.` ile baslayan alan adi bir OYUN SUNUCUSUDUR → dogrudan oyun.
          Digerleri (kok alan adi, www) → landing.
   Ornek: s1.roadpvp.online → oyun · roadpvp.online → landing

   ⚠️ Desen `s` + RAKAM: `shop.` veya `static.` gibi adlar yanlislikla oyun
      sayilmasin diye rakam zorunlu. */
$__gameHost = (bool) preg_match('~^s\d+\.~i', (string) ($_SERVER['HTTP_HOST'] ?? ''));

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET'
    && !isset($_GET['play']) && !isset($_GET['req'])
    && !$__gameHost) {
    /* ⚠️ YONLENDIRME YOK ARTIK (D-131). Landing bu sunucuda, ayni kokte
       (`landing.php`) — dogrudan basiliyor.

       Onceki iki tasarim da CANLIDA KIRILDI:
         · `/landing/` → klasor kaldirilinca 404
         · `https://roadpvp.online/` → oyun ayri klasordeydi ve o klasore
           dosyalar inmedi; ustelik landing kokten oyunun `res/` varliklarina
           erisemedigi icin arkaplan da kayboldu.
       Tek klasor + dogrudan include ile ikisi de ortadan kalkti.

       ⚠️ `settings.php` BURADA yukleniyor: landing siralamalari icin `$db`
          gerekli. Yan etki: ciplak adrese ugrayan bir bot da gunluk olay
          rotasyonunu tetikler. Kabul edildi — oyun sayfasi zaten her yuklemede
          ayni seyi yapiyor, ve artik tek uygulamayiz. */
    require_once __DIR__ . '/settings.php';
    require __DIR__ . '/landing.php';
    exit;
}

// Einbinden der settings.php, die das Datum enthält
include('settings.php');

/* ═══ OYUN VARLIKLARININ HOST'U — SAYFANIN KENDI HOST'U  (D-252) ══════════════
 * ⛔ ONCEKI HAL: `loader.js`, `buildUrl` (wasm/data), `StreamingAssets`, splash
 *   gorselleri ve `res/js/*` hep sabit `$clientWeb`ten (`s1.roadpvp.online`)
 *   isteniyordu. Tek PLAY'de sayfa `roadpvp.online`da acildigi icin bu
 *   GEREKSIZ bir cross-origin yaratir: 73,7 MB'lik wasm ve 20,7 MB'lik data
 *   icin CORS + COEP/CORP baslikları devreye girer, biri eksikse oyun
 *   YUKLEME EKRANINDA KALIR. Ustelik ayni dosyalar iki host altinda iki kez
 *   onbelleklenir — D-247'nin "bir kez in" kazanci yariya duser.
 * ★ Butun alt alan adlari AYNI `public_html`e bakiyor (D-131) ⇒ dosyalar her
 *   host altinda ayni. Sayfa neredeyse varliklar da orada: ayni origin.
 * ⚠️ YALNIZ VARLIKLAR. Uc adresleri (`/payment/*`, `/shop/`) bu degiskeni
 *    KULLANMIYOR — onlarin dunyasi `serverid`den cozuluyor (D-250). */
$varlikHost = function_exists('sf_asset_host') ? sf_asset_host() : $clientWeb;
$servisHost = function_exists('sf_world_base') && sf_world_base() !== ''
    ? sf_world_base()
    : $clientWeb;

/* ─── BIZIM GERI SAYIM EKRANIMIZ — ACMA/KAPAMA ANAHTARI  (D-141) ────────────
   ⚠️ ONCEDEN: `$countdownDate` bossa `die()` ediliyordu. Yani bu ekrani
      KAPATMANIN TEMIZ BIR YOLU YOKTU — kapatmak icin gecmis bir tarih yazmak
      gerekiyordu (yerelde "2026-2-30", yani "30 Subat" saçmaligi; PHP onu
      2 Mart'a normalize ettigi icin "calisiyor" gorunuyordu).
      Bu bir anahtar degil, kacamakti; canlida tarih ileri alininca da
      istemeden bizim ekranimiz devreye girdi.

   ⚠️ IKI AYRI EKRAN VAR, KARISTIRILMAMALI:
     · BU ekran  → `index.php`in kendi HTML geri sayimi ("Server Start in:")
     · PREREGISTER → OYUNUN KENDI arayuzu (Unity). Sunucu yalnizca tarih
       araligini bildirir (`req.php` → "preregister:baslangic/bitis/tz").
       Yani preregister'i gormek icin oyunun YUKLENMESI sart; bizim geri
       sayim ekranimiz onunu keserse oyuncu ona hic ulasamaz.

   ⇒ KURAL: `$countdownDate` BOS ise bizim ekranimiz KAPALIDIR, oyun dogrudan
     acilir ve preregister'i oyunun kendisi yonetir. */
$targetTimestamp = 0;
if (!empty($countdownDate)) {
    $parsed = strtotime((string) $countdownDate);
    /* Gecersiz tarih SESSIZCE gecmis sayilmaz — yanlis yazim yuzunden sunucu
       kapali gorunmesin diye uyari loglanir, ekran ise ACILMAZ. */
    if ($parsed === false) {
        @error_log('[index] gecersiz $countdownDate: ' . $countdownDate);
    } else {
        $targetTimestamp = $parsed;
    }
}
$currentTimestamp = time();
?>
<!DOCTYPE html>
<html lang="de">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= htmlspecialchars($gameName) ?></title>
<?php if ($currentTimestamp < $targetTimestamp): /* stil YALNIZ geri sayım dalında ── bkz. aşağıdaki uyarı */ ?>
    <style>
        /* ── SUNUCU AÇILIŞ / PREREGISTER EKRANI ────────────────────────────────
           ★ 2026-08-01 — GÖRÜNÜM `sfgame2026`DAKİ HÂLİNE GERİ ALINDI.
             Kullanıcı (x.txt §8): *"PREREGISTER EKRANI sfgame2026 klasöründeki gibi
             olacak, bu hâli yanlış, OLDUĞU GİBİ sfgame2026'dan alalım."*
             Bir önceki sürümde paleti mavi-turkuaza çevirmiştim (menü/mağaza temasıyla
             hizalamak için); istenen o değildi. Referansın klasik altın/koyu görünümü
             birebir geri kondu: `#d4a017` çerçeve, `#ffcc00` rakamlar, altın parıltı.

           İKİ NOKTADA REFERANSTAN AYRILIYORUZ — ikisi de bilinçli:
           1) **CDN YAZI TİPİ ALINMADI.** Referans `fonts.googleapis.com`dan
              "Uncial Antiqua" çekiyor. **D-18: dış servis/CDN YOK** — bu projenin
              sabit kuralı; internet/CDN erişilemezse yazı tipi düşer ve eski web shop
              tam bu yüzden çökmüştü. Yerine sistem serif yığını. Yazı tipi dosyası
              elimizde olsaydı kendi sunucumuzdan servis edilebilirdi.
           2) **KAPSAMLANDI** (`.sf-countdown`). Referans kuralları doğrudan `body`ye
              yazıyor; bizde bu blok oyun sayfasıyla aynı dosyada olduğu için sızardı.
              `body` bu sınıfı YALNIZ geri sayım dalında alıyor → oyun istemcisine
              sıfır etki. Görünüm aynı, kapsam güvenli. ────────────────────────── */
        .sf-countdown {
            background: url('shop/img/background2.jpg') no-repeat center center fixed;
            background-size: cover;
            color: #f5e1a4;
            /* Referanstaki 'Uncial Antiqua' yerine sistem serif — bkz. yukarıdaki (1). */
            font-family: "Palatino Linotype", "Book Antiqua", Palatino, Georgia, "Times New Roman", serif;
            text-align: center;
            padding-top: 200px;
            margin: 0;
        }
        .sf-countdown .countdown-container {
            background: rgba(0, 0, 0, 0.6);
            padding: 40px;
            border: 5px solid #d4a017;
            border-radius: 20px;
            display: inline-block;
            box-shadow: 0 0 25px rgba(255, 223, 89, 0.8);
            text-shadow: 3px 3px 8px rgba(0, 0, 0, 0.7);
            font-size: 1.5em;
            min-width: 420px;
        }
        .sf-countdown .countdown-item {
            font-size: 3.2em;
            font-weight: bold;
            display: inline-block;
            margin: 12px;
            padding: 12px;
            background: linear-gradient(145deg, #1a1a1a, #333);
            border-radius: 10px;
            width: 110px;
            text-align: center;
            color: #ffcc00;
            border: 3px solid #aa8800;
            box-shadow: inset 0 0 10px rgba(255, 204, 0, 0.5);
        }
        .sf-countdown .event-container {
            background: rgba(0, 0, 0, 0.8);
            padding: 25px;
            border-radius: 12px;
            display: inline-block;
            margin-top: 60px;
            box-shadow: 0 0 25px rgba(255, 215, 0, 0.8);
            border: 4px solid #d4a017;
        }
        @media (max-width: 600px) {
            .sf-countdown .countdown-container { min-width: 300px; padding: 20px; }
            .sf-countdown .countdown-item { font-size: 2.5em; width: 80px; }
        }
    </style>
<?php endif; /* ⚠️⚠️ BU BLOK KOŞULLU OLMAK ZORUNDA — 2026-07-20'de canlıda yakalandı:
   Oyun dalındaki `header('Location: https://…')` (aşağıda) çıktı başladıktan SONRA
   çağrılıyor. `output_buffering = 0` olduğu için yönlendirme yalnızca ondan önceki
   çıktı SAPI arabelleğini (~4 KB) aşmadığı sürece çalışıyor. Stil bloğu koşulsuz
   bırakıldığında eşik aşıldı ve HTTPS yönlendirmesi SESSİZCE bozuldu (302 → 200).
   ⚠️ Buraya çıktı eklerken bu kırılganlığı hatırla. Kalıcı çözüm: yönlendirmeyi
   dosyanın EN BAŞINA (herhangi bir çıktıdan önce) taşımak — ancak o zaman geri
   sayım ekranı da https'e yönlenir, bu bir davranış değişikliğidir. */ ?>
</head>
<body<?= ($currentTimestamp < $targetTimestamp) ? ' class="sf-countdown"' : '' ?>>

<?php if ($currentTimestamp < $targetTimestamp): ?>
    <div class="countdown-container">
        <h2>Server Start in:</h2>
        <div id="countdown">
            <span id="days" class="countdown-item">00</span> T  
            <span id="hours" class="countdown-item">00</span> H  
            <span id="minutes" class="countdown-item">00</span> M  
            <span id="seconds" class="countdown-item">00</span> S  
        </div>
    </div>
    <script>
        const targetDate = new Date("<?php echo date('Y/m/d H:i:s', $targetTimestamp); ?>").getTime();
        const countdownInterval = setInterval(() => {
            const now = new Date().getTime();
            const distance = targetDate - now;
            if (distance < 0) {
                clearInterval(countdownInterval);
                location.reload();
            } else {
                const days = Math.floor(distance / (1000 * 60 * 60 * 24)).toString().padStart(2, '0');
                const hours = Math.floor((distance % (1000 * 60 * 60 * 24)) / (1000 * 60 * 60)).toString().padStart(2, '0');
                const minutes = Math.floor((distance % (1000 * 60 * 60)) / (1000 * 60)).toString().padStart(2, '0');
                const seconds = Math.floor((distance % (1000 * 60)) / 1000).toString().padStart(2, '0');
                document.getElementById("days").innerText = days;
                document.getElementById("hours").innerText = hours;
                document.getElementById("minutes").innerText = minutes;
                document.getElementById("seconds").innerText = seconds;
            }
        /* ⚠️ 250 ms — referansta `1` (yani saniyede 1000 güncelleme) yazıyordu.
           Ekranda saniye gösteriliyor; 1 ms'lik döngü hiçbir şey kazandırmayıp bir
           CPU çekirdeğini boşuna meşgul ediyor ve mobilde pili tüketiyor. Görünüm
           birebir aynı, tek fark gereksiz iş yapmaması. */
        }, 250);
    </script>
    <?php else: ?>
    <?php require_once 'settings.php';
require_once __DIR__ . '/sf/misc.php';   // Misc::isHttps (vekil-farkında)
/* ⚠️ CANLIDA OYUN EKRANINI BOŞ BIRAKAN HATA BUYDU (2026-08-02, D-130).
   Eski koşul yalnız `$_SERVER['HTTPS']`e bakıyordu. Cloudflare TLS'i KENDİ
   sonlandırdığı için origin'e gelen istek düz HTTP görünüyor → koşul doğru
   çıkıyor → yönlendirme tetikleniyor. Ama çıktı ZATEN başlamış (`<body>`
   yazılmış) ve `output_buffering=0`; `header()` sessizce başarısız oluyor,
   ardındaki `exit` sayfayı öldürüyor. Sonuç: `<head>` + boş `<body>`.
   `Misg::isHttps()` vekilin `X-Forwarded-Proto` / `CF-Visitor` başlığını
   (yalnız GÜVENİLİR vekilden) okuyup doğru cevabı veriyor. */
/* ⛔ `headers_sent()` KORUMASI HAYATI (D-132).
   Bu noktada `<head>` ZATEN basildi ve `output_buffering=0`. Basliklar
   gonderilmisken `header()` HICBIR SEY yapmaz; ardindaki `exit` ise sayfayi
   yarida keser → tarayicida BOS govde. Canlida bu iki kez yasandi.
   ⇒ Artik: basliklar gitmisse yonlendirmeden VAZGECILIR ve sayfa NORMAL
     sekilde cizilir. Zaten Cloudflare "Always Use HTTPS" ayari bu isi
     kenarda, PHP'ye hic gelmeden yapiyor — buradaki yonlendirme yalnizca
     yedek. Yedek bir mekanizma asla ana islevi olduremez. */
/* ⛔ `method_exists` KORUMASI (D-132): `sf/misc.php` ESKI surumdeyse
   (yarim FTP yuklemesi — canlida UC KEZ yasandi) `isHttpsLoose` bulunamaz ve
   PHP **fatal** verir → HTTP 500 → oyun ekrani tamamen bos. Bir YEDEK
   mekanizmanin eksikligi ana islevi olduremez: metot yoksa yonlendirmeden
   sessizce vazgecilir. Cloudflare "Always Use HTTPS" zaten kenarda yapiyor. */
if (method_exists('Misc', 'isHttpsLoose')
    && !Misc::isHttpsLoose() && !headers_sent()) {
    header('Location: https://' . $_SERVER['HTTP_HOST'] . $_SERVER['REQUEST_URI']);
    exit;
} ?>
<?php
$owner_ip = $owner ;
$allowed_ips = $gast ; 
$all_allowed_ips = array_merge($owner_ip, $allowed_ips);
/* ⚠️ HAM `REMOTE_ADDR` DEĞİL (D-125): Cloudflare proxy'si arkasında o değer CF
   kenar sunucusunun IP'si olur. `$browserRun` bakım kilidi açıkken SEN DE
   dışarıda kalırdın — `$owner` listendeki IP hiçbir zaman eşleşmezdi. */
require_once __DIR__ . '/sf/misc.php';   // Misc::getRegistrationIp (vekil-farkında)
$visitor_ip = Misc::getRegistrationIp();
if ($browserRun) {
    if (!in_array($visitor_ip, $all_allowed_ips)) {
        header('HTTP/1.1 403 Forbidden'); // Setzt den HTTP-Statuscode auf "403 Forbidden"
        header('Content-Type: text/html; charset=UTF-8'); // Definiert den Inhaltstyp als HTML
        echo <<<HTML
        <!DOCTYPE html>
        <html lang="en">
        <head>
            <meta charset="utf-8" />
            <meta name="viewport" content="width=device-width, initial-scale=1" />
            <title>Maintenance</title>
            <style>
                body {
                    background-color: #f5f5f5;
                    margin-top: 8%;
                    color: #5d5d5d;
                    font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, "Helvetica Neue", Arial,
                        "Noto Sans", sans-serif, "Apple Color Emoji", "Segoe UI Emoji", "Segoe UI Symbol",
                        "Noto Color Emoji";
                    text-shadow: 0px 1px 1px rgba(255, 255, 255, 0.75);
                    text-align: center;
                }
                h1 {
                    font-size: 2.45em;
                    font-weight: 700;
                    color: #5d5d5d;
                    letter-spacing: -0.02em;
                    margin-bottom: 30px;
                    margin-top: 30px;
                }
                .container {
                    width: 100%;
                    margin-right: auto;
                    margin-left: auto;
                }
                .animate__animated {
                    animation-duration: 1s;
                    animation-fill-mode: both;
                }
                .animate__fadeIn {
                    animation-name: fadeIn;
                }
                .info {
                    color: #5594cf;
                    fill: #5594cf;
                }
                .error {
                    color: #c92127;
                    fill: #c92127;
                }
                .warning {
                    color: #ffcc33;
                    fill: #ffcc33;
                }
                .success {
                    color: #5aba47;
                    fill: #5aba47;
                }
                .icon-large {
                    height: 132px;
                    width: 132px;
                }
                .description-text {
                    color: #707070;
                    letter-spacing: -0.01em;
                    font-size: 1.25em;
                    line-height: 20px;
                }
                .footer {
                    margin-top: 40px;
                    font-size: 0.7em;
                }
                .animate__delay-1s {
                    animation-delay: 1s;
                }
                @keyframes fadeIn {
                    from {
                        opacity: 0;
                    }
                    to {
                        opacity: 1;
                    }
                }
            </style>
        </head>
        <body>
            <div class="container">
                <div class="row">
                    <div class="col">
                        <div class="animate__animated animate__fadeIn">
                            <svg class="info icon-large fa-question-circle" xmlns="http://www.w3.org/2000/svg" viewBox="0 0 512 512">
                                <path d="M504 256c0 136.997-111.043 248-248 248S8 392.997 8 256C8 119.083 119.043 8 256 8s248 111.083 248 248zM262.655 90c-54.497 0-89.255 22.957-116.549 63.758-3.536 5.286-2.353 12.415 2.715 16.258l34.699 26.31c5.205 3.947 12.621 3.008 16.665-2.122 17.864-22.658 30.113-35.797 57.303-35.797 20.429 0 45.698 13.148 45.698 32.958 0 14.976-12.363 22.667-32.534 33.976C247.128 238.528 216 254.941 216 296v4c0 6.627 5.373 12 12 12h56c6.627 0 12-5.373 12-12v-1.333c0-28.462 83.186-29.647 83.186-106.667 0-58.002-60.165-102-116.531-102zM256 338c-25.365 0-46 20.635-46 46 0 25.364 20.635 46 46 46s46-20.636 46-46c0-25.365-20.635-46-46-46z"></path>
                            </svg>
                        </div>
                        <h1 class="animate__animated animate__fadeIn">Server maintenance</h1>
                        <div class="description-text animate__animated animate__fadeIn animate__delay-1s">
                            <p>The server is closed for maintenance right now.</p>
                            <p>Please try again a little later.</p>
                            <section class="footer"><strong>Error Code:</strong> 403</section>
                        </div>
                    </div>
                </div>
            </div>
        </body>
        </html>
        HTML;
        exit; // Beendet das Skript nach der Ausgabe der HTML-Seite
    }
}
/* ─── BAN KONTROLÜ ──────────────────────────────────────────────────────────
   ⛔ CANLIDA HTTP 500'ÜN SEBEBİ BURASIYDI (2026-08-02, D-133).
      Burada ÖNCEDEN ikinci bir veritabanı bağlantısı açılıyordu:

          $servername = "localhost"; $username = "root";
          $password   = "";          $dbname   = "sfgame";
          $conn = new mysqli($servername, $username, $password, $dbname);

      İki ayrı ölümcül kusur vardı:
        1) YEREL KİMLİK BİLGİLERİ GÖMÜLÜYDÜ (`root` / boş parola / `sfgame`).
           Canlıda o kullanıcı yok → bağlantı başarısız.
        2) `mysqli` KULLANIYORDU. Sunucu CloudLinux alt-PHP (`/opt/alt/php83`);
           orada `mysqli` eklentisi çoğu kurulumda KAPALI gelir (yalnız
           `pdo_mysql` açıktır) → `Class "mysqli" not found` → **FATAL**.
           Çıktı `<body>`den sonra kesiliyordu; görülen 222 baytlık boş gövde.
      Yerelde (Laragon) ikisi de sorun çıkarmıyordu: mysqli açık ve kimlik
      bilgileri gerçekten doğruydu. Klasik "bende çalışıyor" tuzağı.

   ⇒ ÇÖZÜM: `settings.php` ZATEN bir PDO bağlantısı (`$db`) kurmuş durumda.
      İkinci bağlantıya hiç gerek yok — o kullanılıyor. Gömülü kimlik bilgisi
      kalmadı, `mysqli` bağımlılığı kalmadı.

   ⚠️ HAM `REMOTE_ADDR` DEĞİL (D-125): sorgu `players.ip` ile karşılaştırıyor,
      o kolon giriş akışında `Misc::getRegistrationIp()` ile yazılıyor. Burada
      CF kenar IP'si okunsaydı hiçbir satır eşleşmez, ban SESSİZCE çalışmazdı. */
$user_ip = Misc::getRegistrationIp();
$banned  = 0;
if (($db ?? null) instanceof PDO && $user_ip !== '') {
    try {
        /* ★ 2026-12: the page is closed only when EVERY account on this IP is
           banned. Before, one random account decided (`LIMIT 1`): a banned player
           could slip through, and an innocent player sharing the IP (home or
           mobile network) could be locked out. Account bans inside the game are
           not affected by this. */
        $st = $db->prepare("SELECT MIN(banned) FROM players WHERE ip = ?");
        $st->execute([$user_ip]);
        $banned = (int) ($st->fetchColumn() ?: 0);
    } catch (Throwable $e) {
        /* ⚠️ Ban sorgusu patlarsa oyuna GİRİŞ ENGELLENMEZ. Bir kolon/şema
           sorunu yüzünden bütün oyuncuları dışarıda bırakmak, tek bir banlı
           oyuncunun girmesinden çok daha büyük hasar. */
        $banned = 0;
    }
}
if ($banned === 1) {
    echo "<div style='text-align: center; margin-top: 20%;'>";
    echo "<h1 style='color: red;'>Access denied</h1>";
    echo "<p>Your account is banned. If you think this is a mistake, contact support.</p>";
    echo "</div>";
    exit;
}
?>
<!doctype html>
<html lang="en-us">
<head>
<title><?=$gameName?></title>
<meta charset="utf-8">
<meta http-equiv="Content-Type" content="text/html; charset=utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0, maximum-scale=1.0, user-scalable=0">
<?php /* ★ 2026-12 (user decision): the official app's `apple-itunes-app` banner and
     the original site's `google-site-verification` tag were removed. They pointed
     players to the official app and tied this page to another company's accounts. */ ?>
<link rel="icon" type="image/x-icon" href="favicon.ico">
<meta name="apple-mobile-web-app-capableX" content="yes">
<meta name="description" content="The fun Privdo browser game">
<meta name="robots" content="index, follow">
<style>
    * {
        margin: 0;
        padding: 0;
        font-family: sans-serif;
    }
    #gameContainer {
        width: 100%;
        height: 100%;
    }
    #gameContainer canvas {
        width: 100%;
        height: 100%;
        position: absolute;
        display:block;
    }
    div#webgl-content {
        position: absolute;
        top: 50%;
        left: 50%;
        width: 100%;
        height: 100%;
        -webkit-transform: translate(-50%, -50%);
        transform: translate(-50%, -50%);
        background-color: #000;
        -webkit-user-select: none;
        -khtml-user-select: none;
        -moz-user-select: none;
        -o-user-select: none;
        user-select: none;
    }
    div#loadingBox {
        width: 100%;
        height: 0px;
        position: absolute;
        top: 50%;
        margin-top: 137px;
        text-align: center;
    }
    div#icon {
    width: 1024px;
    height: 256px;
    position: relative; /* "relative" war wahrscheinlich gemeint */
    top: 1%;
    left: 1%;
    margin-left: 0px;
    margin-top: 0px;
    background-image: url("https://<?=$varlikHost?>/res/sfgame3/splash/logo.png");
    background-repeat: no-repeat;
    background-size: 100% 100%; /* Hier die Größe des Hintergrundbildes anpassen */
}
    div#box {
        width: 1024px;
        height: 256px;
        position: absolute;
        top: 50%;
        left: 50%;
        margin-left: -512px;
        margin-top: -138px;
    }
    div#bgBar {
        display: none;
        position: absolute;
        width: 300px;
        margin-left: -150px;
        left: 50%;
        height: 18px;
        background-color: #15212E;
    }
    div#progressBar {
        display: none;
        left: 50%;
        position: absolute;
        margin-left: -150px;
        margin-top: -15px;
        width: 0px;
        height: 48px;
        background: #000 url("https://<?=$varlikHost?>/res/sfgame3/splash/progressbar.png") no-repeat right top;
    }
    p#loadingInfo {
        color: #fff;
        letter-spacing: 1px;
        position: absolute;
        width: 100%;
        font-family: sans-serif;
        text-align: center;
        top: 50%;
        font-size: 11px;
        font-weight: 500;
        margin-top: 140px;
        text-shadow: 0px 0px 5px #000;
    }
    div#spinner {
        position: absolute;
        height: 18px;
        left: 50%;
        margin-left: -150px;
        width: 300px;
        position: relative;
        overflow: hidden;
        background-color: #15212E;
        box-shadow: 1px 1px 5px #111;
    }
    div#spinner:before {
        display: block;
        position: absolute;
        content: "";
        width: 150%;
        margin-left: -10px;
        height: 10px;
        background-color: #0A84DD;
        transform: rotate(-5deg);
        animation: loading 1s linear infinite;
    }
    div#error {
        color: #F00;
    }
    #overlay {
        position: fixed;
        display: none;
        width: 100%;
        height: 100%;
        top: 0;
        left: 0;
        right: 0;
        bottom: 0;
        background-color: rgba(0,0,0,0.8);
        z-index: 2;
        text-align: center;
        color: #0A3B54;
        font-size: 20px;
        font-weight: bold;
    }
    #overlayc { width: 600px; height: 300px; position: absolute; left: 0; right: 0; top: 0; bottom: 0; margin:auto; }
    #overlay input,textarea,button { color: #FFF; background-color: #0A3B54; font-size: 20px; padding:5px; border:none; margin:auto; }
    #overlay button { color: #EFBF41; }
    @keyframes loading {
        from { top: -185% }
        to { top: 225% }
    }
    #ot-sdk-btn-floating {
      display:none;
    }
    /* Ad Video Player */
        /* The Modal (background) */
        .offerwall-modal,
        .video-modal {
            display: none; /* Hidden by default */
            position: fixed; /* Stay in place */
            z-index: 1; /* Sit on top */
            padding-top: 100px; /* Location of the box */
            left: 0;
            top: 0;
            width: 100%; /* Full width */
            height: 100%; /* Full height */
            overflow: auto; /* Enable scroll if needed */
            background-color: rgb(0, 0, 0); /* Fallback color */
            background-color: rgba(0, 0, 0, 0.4); /* Black w/ opacity */
        }
        /* Modal Content */
        .offerwall-modal-content,
        .video-modal-content {
            position: relative;
            display: flex;
            flex-direction: column;
            flex: 1 1 auto;
            background-color: #fefefe;
            margin: auto;
            padding: 0;
            border: 1px solid #888;
            width: 70%;
            height: 70%;
            box-shadow: 0 4px 8px 0 rgba(0, 0, 0, 0.2), 0 6px 20px 0 rgba(0, 0, 0, 0.19);
            -webkit-animation-name: animatetop;
            -webkit-animation-duration: 0.4s;
            animation-name: animatetop;
            animation-duration: 0.4s
        }
        /* Add Animation */
        @-webkit-keyframes animatetop {
            from {
                top: -300px;
                opacity: 0
            }
            to {
                top: 0;
                opacity: 1
            }
        }
        @keyframes animatetop {
            from {
                top: -300px;
                opacity: 0
            }
            to {
                top: 0;
                opacity: 1
            }
        }
        /* The Close Button */
        .offerwall-close,
        .video-close {
            color: #f0c240;
            float: right;
            font-size: 28px;
            font-weight: bold;
        }
        .offerwall-close:hover,
        .offerwall-close:focus, 
        .video-close:hover,
        .video-close:focus {
            color: #000;
            text-decoration: none;
            cursor: pointer;
        }
        .offerwall-modal-header, 
        .video-modal-header {
            padding: 2px 16px;
            background-color: #082b3f;
            color: #f0c240;
        }
        .offerwall-modal-body, 
        .video-modal-body {
            padding: 2px 16px;
            height: 100%;
            background-color: black;
        }
        .video-modal-footer {
            padding: 2px 16px;
            background-color: #082b3f;
            color: #f0c240;
        }
        .video-modal-footer h3 {
            min-height: 1em;
        }
		/* website sag-ok chat CSS kaldirildi (K-07) */
        #stats_1 {
            background: transparent;
            position: absolute;
            left: 8px;
            top: 12px;
            width: 125px;
            height: 220px;
            z-index: 1002;
            overflow: hidden;
            margin: 0;
        }
        #stats_2 {
            background: transparent;
            position: absolute;
            left: 8px;
            top: 230px;
            width: 125px;
            height: 140px;
            z-index: 1002;
            overflow: hidden;
            margin: 0;
        }
    #stats_3 {
        background-image: url("");
        font-size: 12px;
        color: #FFFFFF;
        font-family: Comic Sans MS, Arial, sans-serif;
        position: absolute;
        left: 1px;
        width: 135px;
        height: 184px;
        top: 47%;
        right: 94%;
        z-index: 1002;
        overflow: auto;
        margin: auto;
    }
</style>
<script type="text/javascript"> 
function LoadData(id,url) {
var pic = "res/img/loading.gif";
var req =(window.XMLHttpRequest) ? new XMLHttpRequest() :((window.ActiveXObject) ? new ActiveXObject("Microsoft.XMLHTTP"): false);
req.open("GET",url,true);
req.onreadystatechange = function() {
var d = document.getElementById(id);
if (req.readyState < 2) {
d.innerHTML = "<center style='margin-top:50px; margin-bottom:50px;'><img src='" + pic + "'></center>";
} else {
if (req.status == 200) {
d.innerHTML = req.responseText;
} else {
window.setTimeout("LoadData(url)", 20000);
d.innerHTML = "<center style='margin-top:50px'><img src='" + pic + "'></center>";
}
}
}
req.send(null);
}
// Faz 7: "Show Panels" panelleri kaldırıldı → yerine sağ üstteki MENÜ overlay'i (menu/).
// Eski hâlinde bu iki panel 2-4 saniyede bir sunucuya AJAX atıyordu; artık atmıyor.
// setInterval("LoadData('stats_1','res/stats/p1.php')", 4000);
// setInterval("LoadData('stats_2','res/stats/p2.php')", 2000);
//setInterval("LoadData('stats_3','res/stats/p3.php')", 4000);
function show(id) { 
var obiekt = document.getElementById(id); 
if(obiekt.style.display == 'none') { 
obiekt.style.display = 'block'; 
} else { 
obiekt.style.display = 'none'; 
} 
}    
// (Faz 7: ilk yükleme çağrıları da kaldırıldı — bkz. yukarıdaki not.)
//LoadData('stats_3','res/stats/p3.php')
</script>
<!-- website sag-ok chat kaldirildi (K-07): #toggler-chat + chatWindowUPDATED2.php iframe. Oyun-ici guild chat (sf/chat.php) etkilenmedi. -->
<!-- Faz 7: ayri Shop simgesi KALDIRILDI — Magaza artik MENU overlay'inin icinde.
     (Kullanici istegi: sag ustte tek buton, her sey tek yerde.) -->
<div id="shop-overlay" onclick="if(event.target===this)toggleShop();">
	<div id="shop-modal">
		<span id="shop-close" onclick="toggleShop()" title="Close">&times;</span>
		<iframe id="shop-frame" src="about:blank"></iframe>
	</div>
</div>
<style>
#shop-overlay{display:none;position:fixed;inset:0;background:rgba(0,0,0,.6);z-index:2000;}
#shop-modal{position:absolute;top:50%;left:50%;transform:translate(-50%,-50%);width:92%;max-width:1150px;height:88%;background:#0d2a33;border:2px solid #f0c040;border-radius:12px;box-shadow:0 12px 48px rgba(0,0,0,.7);overflow:hidden;}
#shop-close{position:absolute;top:4px;right:16px;font-size:30px;line-height:1;color:#f0c040;cursor:pointer;z-index:2;font-family:sans-serif;}
#shop-close:hover{color:#fff;}
#shop-frame{width:100%;height:100%;border:0;background:#0d2a33;}
</style>
<script>
function toggleShop(){
	var ov=document.getElementById('shop-overlay'), fr=document.getElementById('shop-frame');
	if(ov.style.display==='block'){ov.style.display='none';fr.src='about:blank';}
	else{fr.src=(typeof window.sfWorldUiUrl==='function'?window.sfWorldUiUrl('/shop/'):'/shop/');ov.style.display='block';}
}
document.addEventListener('keydown',function(e){if(e.key==='Escape'){var ov=document.getElementById('shop-overlay');if(ov&&ov.style.display==='block')toggleShop();}});
</script>
<!--<a style="position: absolute; z-index: 5; top: 125px; right: 0;" href="https://<?=$clientWeb?>/privdoPrivate.apk" target="_blank"><img title="AndroidAPK" width="75" src="https://<?=$clientWeb?>/res/apk.png"></a>
-->
<!-- SweetAlert2 einbinden -->
<?php
include 'info.php';
?>
<script>
// Workaround for old Unity version on Mac OS X 11
var userAgent = navigator.userAgent;
if (/Mac OS X 11/.test(userAgent)) {
    userAgent = userAgent.replace('Mac OS X 11', 'Mac OS X 10');
    navigator.__defineGetter__('userAgent', function(){
      return userAgent;
    });
}
var isIframe = false;
var flimmerkistePoll = 1;
var moshid = 'hash=68b18449f576df7c246a36b2bb6f6a49&time=1682705191';
var PlayaCookie = {}
var storage = {};
// Itemshop'taki offerwall butonu (client: offerwall(param) -> thegame.js -> playaOfferwall.show(offerwallUrl+param)).
// offerwallUrl tanimsizdi -> "undefined..." URL -> iframe hatasi. Manuel odeme/ticket ekranina yonlendiriliyor.
// param formati: <playerid>_<paymentid>_<serverid>_<gameid>
var offerwallUrl = 'https://<?=$servisHost?>/payment/manual.php?ref=';
</script>
<script>
/* Tek-PLAY world API tasimasi.
 *
 * Ana PLAY sayfasi `roadpvp.online`da kalirken client secili dunyanin
 * `sN.roadpvp.online/req.php` adresini uretir. Cross-origin istek CORS dogru
 * olsa bile reklam engelleyici/gizlilik korumasi/kurumsal tarayici tarafindan
 * "third-party request" diye kesilebiliyor; dogrudan sN acilinca calisip ana
 * domainde "Server cannot be reached" vermesinin nedeni buydu.
 *
 * ★ Ana domainde protokol adresi AYNI ORIGIN'e tasinir:
 *     https://s6.../req.php?req=...  ->  /req.php?req=...&sf_world=6
 *   req.php dunyayi kapali listedeki numarayla secer. Unity'nin kendi domain
 *   durumu degismez; kaydedilen karakter hala s6 olarak kalir.
 *
 * Dogrudan bir sN hostu ise acik bir dunya tercihidir. Config `server_domain`
 * ile o dunyayi baslangicta secer; bu katman da eski kayitli secimden kalan
 * baska sM protokol adresini sayfanin kendi /req.php ucuna sabitler. Kural tek
 * tek s3 icin degil, kapali listedeki butun sN hostlari icin turetilir.
 *
 * Savunma katmani olarak cross-origin dalinda credentials yine aciktir. */
(function () {
  var worldOrigins = Object.create(null);
  var configuredHosts = <?= json_encode(array_values(array_map(
      static fn(array $world): string => 'https://' . (string) ($world['d'] ?? ''),
      sf_client_server_list((string) $clientWeb, (string) $countryCode)
  )), JSON_UNESCAPED_SLASHES) ?>;
  for (var i = 0; i < configuredHosts.length; i++) {
    try { worldOrigins[new URL(configuredHosts[i]).origin] = i + 1; } catch (e) {}
  }

  var basePlayHost = <?= json_encode((string) (function_exists('sf_world_base') ? sf_world_base() : ''), JSON_UNESCAPED_SLASHES) ?>;
  var directWorldNo = <?= (function (): int {
      $host = strtolower((string) preg_replace('/:\d+$/', '', trim((string) ($_SERVER['HTTP_HOST'] ?? ''))));
      $no = (int) ($GLOBALS['sfServerNo'] ?? 0);
      $expected = function_exists('sf_world_host') ? sf_world_host($no) : '';
      return $expected !== '' && hash_equals(strtolower($expected), $host) ? $no : 0;
  })() ?>;

  window.sfWorldProtocolInfo = function (url) {
    try {
      var parsed = new URL(String(url || ''), window.location.href);
      var worldNo = worldOrigins[parsed.origin] || 0;
      if (!worldNo || !/\/req\.php$/i.test(parsed.pathname)) return null;
      return { url: parsed, worldNo: worldNo };
    } catch (e) {
      return null;
    }
  };

  window.sfIsWorldProtocolUrl = function (url) {
    return window.sfWorldProtocolInfo(url) !== null;
  };

  window.sfRouteWorldProtocolUrl = function (url) {
    var info = window.sfWorldProtocolInfo(url);
    if (!info || !basePlayHost) return null;
    var currentHost = window.location.hostname.toLowerCase();
    var isRootPlay = currentHost === basePlayHost.toLowerCase();
    if (!isRootPlay && !directWorldNo) return null;
    var routed = new URL('/req.php', window.location.origin);
    info.url.searchParams.forEach(function (value, key) {
      routed.searchParams.append(key, value);
    });
    if (isRootPlay) {
      routed.searchParams.set('sf_world', String(info.worldNo));
    } else {
      routed.searchParams.delete('sf_world');
    }
    return routed.href;
  };

  if (window.fetch) {
    var nativeFetch = window.fetch;
    window.fetch = function (input, init) {
      var rawUrl = (input && typeof input === 'object' && input.url) ? input.url : input;
      var routedUrl = window.sfRouteWorldProtocolUrl(rawUrl);
      if (!routedUrl && !window.sfIsWorldProtocolUrl(rawUrl)) {
        return nativeFetch.apply(this, arguments);
      }
      var options = {};
      if (init) {
        for (var key in init) {
          if (Object.prototype.hasOwnProperty.call(init, key)) options[key] = init[key];
        }
      }
      options.credentials = 'include';
      if (routedUrl) {
        if (typeof Request !== 'undefined' && input instanceof Request) {
          input = new Request(routedUrl, input);
        } else {
          input = routedUrl;
        }
      }
      return nativeFetch.call(this, input, options);
    };
  }

  if (window.XMLHttpRequest) {
    var nativeOpen = XMLHttpRequest.prototype.open;
    XMLHttpRequest.prototype.open = function (method, url) {
      var isWorldProtocol = window.sfIsWorldProtocolUrl(url);
      var routedUrl = window.sfRouteWorldProtocolUrl(url);
      var openArgs = Array.prototype.slice.call(arguments);
      if (routedUrl) openArgs[1] = routedUrl;
      var result = nativeOpen.apply(this, openArgs);
      if (isWorldProtocol) {
        try { this.withCredentials = true; } catch (e) {}
      }
      return result;
    };
  }
})();
</script>
<script>
/* Tavern Enter-spam signal.
 *
 * The encrypted game request does not contain the physical input source, so the
 * server cannot otherwise distinguish a quick mouse player from Enter key
 * automation. Install this before Unity: repeated/held Enter events are stopped
 * at the page boundary and only a same-origin req.php request immediately caused
 * by an allowed Enter press receives the short-lived input-source header.
 * Pointer/touch input clears the marker, therefore ordinary mouse play is never
 * routed through the Enter-only limiter. */
(function () {
  var lastAllowedEnterAt = -10000;
  var enterIntentAt = -10000;
  var minimumKeyGapMs = 350;
  var intentLifetimeMs = 900;

  function clock() {
    return (window.performance && typeof window.performance.now === 'function')
      ? window.performance.now() : Date.now();
  }
  function isEditable(target) {
    if (!target || target.nodeType !== 1) return false;
    var tag = String(target.tagName || '').toLowerCase();
    return tag === 'input' || tag === 'textarea' || tag === 'select' || target.isContentEditable;
  }
  function isGameRequest(url) {
    if (typeof window.sfIsWorldProtocolUrl === 'function' && window.sfIsWorldProtocolUrl(url)) {
      return true;
    }
    try {
      var resolved = new URL(String(url || ''), window.location.href);
      return resolved.origin === window.location.origin && /\/req\.php$/i.test(resolved.pathname);
    } catch (e) {
      return false;
    }
  }

  document.addEventListener('keydown', function (event) {
    if (event.key !== 'Enter' || isEditable(event.target)) return;
    var now = clock();
    if (event.repeat || now - lastAllowedEnterAt < minimumKeyGapMs) {
      event.preventDefault();
      event.stopImmediatePropagation();
      return;
    }
    lastAllowedEnterAt = now;
    enterIntentAt = now;
  }, true);

  document.addEventListener('pointerdown', function () {
    enterIntentAt = -10000;
  }, true);

  var originalOpen = XMLHttpRequest.prototype.open;
  var originalSend = XMLHttpRequest.prototype.send;
  XMLHttpRequest.prototype.open = function (method, url) {
    this.__sfGameRequest = isGameRequest(url);
    return originalOpen.apply(this, arguments);
  };
  XMLHttpRequest.prototype.send = function () {
    if (this.__sfGameRequest && clock() - enterIntentAt <= intentLifetimeMs) {
      try { this.setRequestHeader('X-SF-Input-Source', 'enter'); } catch (e) {}
    }
    return originalSend.apply(this, arguments);
  };
})();
</script>
<script crossorigin="anonymous" src="https://<?=$varlikHost?>/res/js/offerwall.js?version=1"></script>
<script crossorigin="anonymous" src="https://<?=$varlikHost?>/res/js/thegame.js?version=14"></script>
<?php /* ⚠️ OYUN İSTEMCİSİNE DOKUNULMAZ (kullanıcı kararı 2026-07-27):
     Marka/telif temizliği YALNIZCA bizim sayfalarımız içindir (landing, webshop).
     Bu satır oyun istemcisinin loader'ını yükler → ORİJİNAL DOSYA ADI KORUNUR. */ ?>
<script crossorigin="anonymous" src="https://<?=$varlikHost?>/res/sfgame3/Build/shakesandfidget.loader.js"></script>
<script crossorigin="anonymous" src="https://<?=$varlikHost?>/res/js/playa-pixel-queue.min.js?version=3"></script>
<script crossorigin="anonymous" src="https://<?=$varlikHost?>/2.0/storage_client.js"></script>
<script>
// website sag-ok chat toggleChat() kaldirildi (K-07)
function hasConsent(section) {
    switch (section) {
        case 'game_analytics':
            break;
    }   
    return true;
}
function initStorage() {
    if (typeof LocalStorageClient != 'function' ) {
      console.error('PLAYAWEBGL', 'LocalStorageClient not initialized. AdBlocker active?');
      return;
    }
    storage = new LocalStorageClient('https://<?=$varlikHost?>', 'ls');
    window.PlayaStorageInit = function() {
        console.log('PLAYAWEBGL', 'PlayaStorageInit invoked');
        return storage.Init();
    };
    window.PlayaStorageClear = function() { return storage.Clear(); };
    window.PlayaStorageGet = function(key) {
        console.log('PLAYAWEBGL', 'PlayaStorageGet', key, storage.Get(key));
        return storage.Get(key);
    };
    window.PlayaStorageUnset = function(key) { return storage.Unset(key); };
    window.PlayaStorageSet = function(key, value) { return storage.Set(key, value); };
    var ls = document.getElementById('ls');
    if (ls === null) {
        ls = document.createElement('div');
        ls.setAttribute('id', 'ls');
        ls.style.display = 'none';
        ls = document.getElementsByTagName('body')[0].appendChild(ls);
    }
    if (ls === null) {
        console.error('PLAYAWEBGL', 'Cannot create communication layer for LocalStorageClient');
        return;
    }
    ls.PlayaStorageInitCallback = function(e) {
        console.log('PLAYAWEBGL', 'PlayaStorageInitCallback invoked', e);
        if (game !== null) {
            game.SendMessage('JavaScriptCallbacks', 'OnLocalStorageInitialized');
        } else {
            console.error('PLAYAWEBGL', 'PlayaStorageInitCallback: game is null');
        }
    }
    ls.PlayaStorageDataCallback  = function(k,v) {
        console.log('PLAYAWEBGL', 'PlayaStorageDataCallback invoked', k, v);
        if (game === null) {
            console.error('PLAYAWEBGL', 'game is not initialized', k);
            return;
        }
        if (k && k == "sfgame_new/accounts") {
            console.log('PLAYAWEBGL', 'OnLocalStorageGet invoked', k, v);
            game.SendMessage('JavaScriptCallbacks', 'OnLocalStorageGet', JSON.stringify(v));
        }
    }
}
</script>
<script> // --- Unity Loader
    var game = null;
    try { window.indexedDB } catch (err) { ERROR = "'Indexed DB' is disabled in your browser! Please enable it to play the game!"; }
    function unityProgress(progress) {
        var container = document.getElementById('gameContainer');
        if (container) document.body.style.background = container.style.background;
        if (progress == 1) {
            document.getElementById("loadingInfo").innerHTML = "PROCESSING...";
            document.getElementById("spinner").style.display = "inherit";
            document.getElementById("bgBar").style.display = "none";
            document.getElementById("progressBar").style.display = "none";
        } else if (progress > 0) {
            document.getElementById("progressBar").style.width = (300 * (progress * 0.6) + 15) + "px"
            document.getElementById("loadingInfo").innerHTML = "";
            document.getElementById("spinner").style.display = "none";
            document.getElementById("bgBar").style.display = "block";
            document.getElementById("progressBar").style.display = "inherit";
        }
    }    
    function unityComplete(unityInstance) {
	game = unityInstance;
        document.getElementById("loadingBox").style.display = "none";
        document.getElementById("icon").style.display = "none";
        document.getElementById("loadingInfo").style.display = "none";
        document.getElementById("box").style.display = "none";
    }
    function onPageLoad() {
        if (typeof ERROR !== 'undefined') {
            document.getElementById("spinner").style.display = "none";
            document.getElementById("loadingBox").innerHTML = '<div id="error">' + ERROR + '</div>';
            document.getElementById("loadingBox").style.display = "block";
        } else {
            load();        
        }
    }; 
<?php
/* ═══ YAPI DOSYALARINA SURUM DAMGASI  (D-253) ══════════════════════════════════
 * ⛔ SESSIZ VE CIDDI BIR TUZAK VARDI. Bu adlar Unity'nin icerik-hash'leri ama
 *   `index.php` icinde ELLE YAZILI SABIT METIN — `loader.js` onlari uretmiyor
 *   (dogrulandi: loader.js'de hic hash yok). Ustelik `Build/.htaccess` bu
 *   dosyalara `immutable, max-age=31536000` veriyor (D-247).
 *
 *   ⇒ Dosyanin ICERIGI degisip ADI ayni kalirsa tarayici onu BIR YIL boyunca
 *     yeniden ISTEMEZ. Oyuncu eski wasm ile oynamaya devam eder.
 *
 *   Bu teorik degil: `49512...wasm.gz` 2026-08-16'da degisti (yedegi
 *   `.orig` 27 Temmuz'dan) ve ADI AYNI KALDI. Yani 27 Temmuz'da oyuna girmis
 *   bir oyuncu 16 Agustos'taki degisikligi HIC gormezdi.
 *
 * ★ COZUM: adresin sonuna dosyanin kendi degisiklik zamani ekleniyor.
 *   Dosya degisince `?v=` degisir ⇒ YENI ADRES ⇒ tarayici indirir.
 *   Dosya degismezse adres AYNI kalir ⇒ onbellekten okunur ⇒ D-247'nin
 *   "bir kez in" kazanci AYNEN korunur. Elle yapilacak hicbir sey yok.
 *
 * ⚠️ `immutable` KALDIRILMADI — kaldirmak her aciliste 73,7 MB icin fazladan
 *    tur demekti. Sorun onbellegin uzunlugu degil, ADRESIN degismemesiydi.
 * ⚠️ Sorgu dizesi dosya adini etkilemez ⇒ Apache yine `.gz` gorur ve
 *    `Content-Encoding` dogru kalir.
 * ⚠️ `streamingAssetsUrl` bir KLASOR ve varlik paketleri kendi surumunu adinda
 *    tasiyor (`sfprod15.200.956...`) — ona dokunulmuyor. */
$__yapiDizin = rtrim((string) ($_SERVER['DOCUMENT_ROOT'] ?? __DIR__), '/\\')
    . '/res/sfgame3/Build/';
$__yapiSurum = static function (string $ad) use ($__yapiDizin): string {
    /* Dosya okunamazsa `1` — adres kararli kalir, patlamaz. */
    return $ad . '?v=' . ((string) (@filemtime($__yapiDizin . $ad) ?: 1));
};
?>
    function load() {
        var buildUrl = "https://<?=$varlikHost?>/res/sfgame3/Build/";
        var container = document.querySelector("#canvas")
        var config = {
            dataUrl: buildUrl + "<?= $__yapiSurum('bd3dadb1d1d3b9c8685f8453238207a7.data.gz') ?>",
            frameworkUrl: buildUrl + "<?= $__yapiSurum('038158da4990ed35f7140519c7b6ea28.js.gz') ?>",
            codeUrl: buildUrl + "<?= $__yapiSurum('49512cbacaf9d9806d56a7c446b9cfd2.wasm.gz') ?>",
            streamingAssetsUrl: "https://<?=$varlikHost?>/res/sfgame3/StreamingAssets/WEBGL",
<?php /* ⚠️ OYUN İSTEMCİSİ AYARI — DEĞİŞTİRİLMEZ (kullanıcı kararı 2026-07-27).
     Bir ara `RoadPVP` yapılmıştı, GERİ ALINDI. İki sebep:
       1. Marka/telif temizliği YALNIZCA bizim sayfalarımız için istendi.
       2. Unity WebGL kalıcı veri yolunu (`/idbfs/<hash>`) companyName+productName'den
          türetir ⇒ bunları değiştirmek MEVCUT oyuncuların istemci önbelleğini
          geçersiz kılar ve varlıkların tamamı yeniden inerdi. */ ?>
            companyName: "Playa Games GmbH",
            productName: "Privdo",
            productVersion: "15.200.230406.1",
        // matchWebGLToCanvasSize: false, // Uncomment this to separately control WebGL canvas render size and DOM element size.
        // devicePixelRatio: 1, // Uncomment this to override low DPI rendering on high DPI displays.
        };
        createUnityInstance(container, config, unityProgress)
        .then(unityComplete)
        .catch((message) => {
            console.error('UNITY ERROR: ', message)}
        );
    }
    function showHelpshift(id, name, language, token, params)
    {
		return;
    }
    function closeHelpshift()
    {
		return;
    }
    if (window.addEventListener) {
        window.addEventListener("touchmove", function (e) { e.preventDefault (); }, false);
        window.addEventListener("message", function(e) { storage.displayMessage(e)}, false);
    } else {
        window.attachEvent("ontouchmove", function (e) { e.preventDefault (); });
        window.attachEvent("onmessage", function(e) { storage.displayMessage(e)});
    }
    document.addEventListener("DOMContentLoaded", function(){
        onPageLoad();
    });
    window.addEventListener("load", function(){
        initStorage();
    });
	flimmerkiste = (mode, player_id, g, b) => {
		return 0;
	}
</script>
</head>
<?php
// ─── Itemshop bilgi kutusu ───────────────────────────────────────────────────
// Client listede yalnizca content.amount gosterir ve 3000'i asamaz (client siniri).
// Gercek miktar = amount + bonus. Bu kutu oyuncuya farki acikca soyler.
// Paketler dogrudan sf/shop_catalog.json'dan okunur → katalog degisince kutu da guncellenir.
// Odeme yontemleri KODA GOMULU DEGIL: kutu eskiden "Payment is made in Bitcoin."
// diyordu, oysa Litecoin ve hediye karti da acik — ustelik yetkili bunlari
// panelden gizleyebiliyor (D-179). Yontemler tek kaynaktan okunur.
require_once __DIR__ . '/sf/payment.php';
$sfPayCoins = array_map(static fn(array $c): string => (string) $c['name'], sf_pay_offerable_coins());
$sfPayGift  = sf_pay_rewarble_available();

$sfShopInfo = [];
$sfCatalogFile = __DIR__ . '/sf/shop_catalog.json';
if (is_file($sfCatalogFile)) {
    $sfCat  = json_decode((string) file_get_contents($sfCatalogFile), true);
    $sfList = (isset($sfCat['packages']) && is_array($sfCat['packages'])) ? $sfCat['packages'] : (is_array($sfCat) ? $sfCat : []);
    foreach ($sfList as $sfP) {
        if (!is_array($sfP) || !isset($sfP['content'][0]) || !is_array($sfP['content'][0])) continue;
        $sfC     = $sfP['content'][0];
        $sfShown = (int) ($sfC['amount'] ?? 0);
        if ($sfShown <= 0) continue;
        $sfShopInfo[] = [
            'shown' => $sfShown,
            'total' => $sfShown + (int) ($sfC['bonus'] ?? 0),
            'price' => isset($sfP['price']['amount']) ? number_format(((int) $sfP['price']['amount']) / 100, 2) : '',
            'cur'   => (string) ($sfP['price']['currency'] ?? ''),
        ];
    }
}
?>
<body >
<div id="webgl-content">
    	<div id="gameContainer">
		<canvas id="canvas"></canvas>
	</div>
</div>

<?php if ($sfShopInfo): ?>
<?php /* ── ITEMSHOP BILGI KUTUSU — TEMA (D-241) ────────────────────────────────
     Oyuncu ItemShop'u acinca cikar (asagidaki ShopCatalog gozlemcisi gosterir).
     ⚠️ Stiller ONCEDEN satir ici idi; animasyon, dar ekran ve "hareketi azalt"
        kurallari satir ici yazilamaz. Bu yuzden `#sfShopInfo` ile SINIRLANMIS
        bir stil blogu kullaniliyor — sayfanin geri kalanina hic dokunmuyor.
     ⚠️ Icerik/metin ve gosterme mantigi AYNEN korundu; degisen yalniz gorunum. */ ?>
<style>
#sfShopInfo{display:none;position:fixed;inset:0;z-index:99999;
  align-items:center;justify-content:center;padding:16px;
  font-family:'Trebuchet MS',Verdana,sans-serif;
  background:radial-gradient(120% 90% at 50% 40%,rgba(4,12,20,.72),rgba(2,7,12,.9));
  -webkit-backdrop-filter:blur(3px);backdrop-filter:blur(3px);
  animation:sfsi-in .28s cubic-bezier(.22,.68,.32,1)}
@keyframes sfsi-in{from{opacity:0}to{opacity:1}}
/* Oyunun kendi suslu cercevesi KORUNUYOR (window4.png) — yeni arkaplan onun
   ICINE giriyor, boylece kutu oyunun diliyle tutarli kaliyor. */
#sfShopInfo .sfsi-box{position:relative;max-width:580px;width:100%;
  max-height:calc(100vh - 32px);overflow:hidden;color:#cfe0e8;
  border:26px solid transparent;
  border-image:url('/res/img/sfgame/window4.png') 32 fill stretch;
  animation:sfsi-pop .34s cubic-bezier(.22,.9,.3,1.02)}
@keyframes sfsi-pop{from{transform:translateY(14px) scale(.97);opacity:0}
                    to  {transform:none;opacity:1}}
/* Yeni arkaplan: tuccar mahzeni. Ortasi zaten bos tasarlanmis; ustune koyu
   perde koyuluyor ki tablo ve uyari metinleri her zaman okunur kalsin. */
#sfShopInfo .sfsi-bg{position:absolute;inset:0;z-index:0;pointer-events:none;
  background:url('/res/theme/itemshop-popup.webp') center/cover no-repeat}
#sfShopInfo .sfsi-bg::after{content:"";position:absolute;inset:0;
  background:
    radial-gradient(78% 62% at 50% 42%,rgba(6,17,26,.62),rgba(5,14,22,.88) 78%),
    linear-gradient(180deg,rgba(5,14,22,.72),rgba(4,11,18,.9))}
/* Fener isigi: cok yavas nefes alan sicak parilti (kaynak gorselde iki fener var) */
#sfShopInfo .sfsi-bg::before{content:"";position:absolute;inset:0;
  background:radial-gradient(22% 26% at 11% 27%,rgba(255,196,110,.16),transparent 70%),
             radial-gradient(20% 24% at 88% 55%,rgba(255,196,110,.13),transparent 72%);
  animation:sfsi-lantern 7s ease-in-out infinite}
@keyframes sfsi-lantern{50%{opacity:.55}}
#sfShopInfo .sfsi-in{position:relative;z-index:1;padding:12px 18px 18px;
  max-height:calc(100vh - 84px);overflow-y:auto;
  scrollbar-width:thin;scrollbar-color:rgba(232,196,106,.35) transparent}
#sfShopInfo .sfsi-in::-webkit-scrollbar{width:6px}
#sfShopInfo .sfsi-in::-webkit-scrollbar-thumb{background:rgba(232,196,106,.32);border-radius:9px}
#sfShopInfoX{position:absolute;top:6px;right:12px;z-index:2;font-size:26px;line-height:1;
  color:#e8c46a;cursor:pointer;user-select:none;transition:transform .16s,color .16s}
#sfShopInfoX:hover{color:#ffe9a8;transform:rotate(90deg)}
#sfShopInfo h2{margin:0 0 4px;text-align:center;color:#e8c46a;font-size:20px;
  letter-spacing:.6px;text-shadow:0 2px 14px rgba(232,196,106,.32),0 2px 3px #000}
#sfShopInfo .sfsi-sub{margin:0 0 14px;text-align:center;color:#7fa3b4;font-size:12px}
/* Ayirici: altin gradyan — landing ve manual.php ile ayni dil */
#sfShopInfo .sfsi-sub::after{content:"";display:block;width:120px;height:1px;margin:10px auto 0;
  background:linear-gradient(90deg,transparent,rgba(232,196,106,.55),transparent)}
#sfShopInfo .sfsi-note{font-size:13.5px;line-height:1.55;padding:10px 12px;border-radius:5px;
  background:rgba(232,196,106,.13);border:1px solid rgba(232,196,106,.45);color:#ffd96f;
  margin:0 0 14px;box-shadow:inset 0 0 18px rgba(232,196,106,.07)}
#sfShopInfo .sfsi-gift{font-size:13px;line-height:1.55;padding:10px 12px;border-radius:5px;
  background:rgba(132,230,168,.11);border:1px solid rgba(132,230,168,.42);color:#a8f0c4;
  margin:14px 0 0;box-shadow:inset 0 0 18px rgba(132,230,168,.06)}
#sfShopInfo table{width:100%;border-collapse:collapse;font-size:13.5px}
#sfShopInfo th{color:#8bb3c4;font-size:10.5px;text-transform:uppercase;letter-spacing:1.1px;
  padding:6px 0;font-weight:600}
#sfShopInfo tbody tr{transition:background .15s}
#sfShopInfo tbody tr:hover td{background:rgba(232,196,106,.07)}
#sfShopInfo td{padding:8px 4px;border-top:1px solid rgba(232,196,106,.14)}
#sfShopInfo .sfsi-get{text-align:center;color:#ffd96f;font-weight:bold;
  text-shadow:0 1px 8px rgba(255,217,111,.3)}
#sfShopInfo .sfsi-bonus{color:#84e6a8;font-size:11px}
#sfShopInfo .sfsi-price{text-align:right;font-variant-numeric:tabular-nums}
#sfShopInfo .sfsi-foot{margin:14px 0 0;font-size:11.5px;color:#7fa3b4;
  text-align:center;line-height:1.5}
@media (max-width:520px){
  #sfShopInfo .sfsi-box{border-width:18px}
  #sfShopInfo .sfsi-in{padding:10px 12px 14px}
  #sfShopInfo table{font-size:12.5px}
}
@media (prefers-reduced-motion:reduce){
  #sfShopInfo,#sfShopInfo *{animation:none !important;transition:none !important}
}
</style>
<div id="sfShopInfo">
  <div class="sfsi-box">
    <span class="sfsi-bg" aria-hidden="true"></span>
    <span id="sfShopInfoX" title="Close">&times;</span>
    <div class="sfsi-in">
    <h2>Mushroom Packages</h2>
    <p class="sfsi-sub">Please read before buying</p>
    <p class="sfsi-note">
      The shop can only display up to <b>3,000</b> mushrooms per package. The amount you
      <b>actually receive</b> is larger — it is shown on the purchase screen and credited in full.
    </p>
    <table>
      <thead><tr>
        <th style="text-align:left">Shown in shop</th>
        <th style="text-align:center">You receive</th>
        <th style="text-align:right">Price</th>
      </tr></thead>
      <tbody>
      <?php foreach ($sfShopInfo as $sfI): ?>
      <tr>
        <td><?= number_format($sfI['shown']) ?> 🍄</td>
        <td class="sfsi-get"><?= number_format($sfI['total']) ?> 🍄<?= $sfI['total'] > $sfI['shown'] ? ' <span class="sfsi-bonus">+bonus</span>' : '' ?></td>
        <td class="sfsi-price"><?= htmlspecialchars($sfI['price'], ENT_QUOTES) ?> <?= htmlspecialchars($sfI['cur'], ENT_QUOTES) ?></td>
      </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
    <?php if ($sfPayGift): ?>
    <p class="sfsi-gift">
      <b>Paying with a gift card?</b> Rewarble cards are sold in fixed values, so the card
      you can buy is often worth more than the package. <b>You do not lose that difference</b> —
      it is credited to you as extra mushrooms when your code is approved.
    </p>
    <?php endif; ?>
    <p class="sfsi-foot">
      <?php
        /* Yontem listesi kataloga degil, ACIK odeme yontemlerine bagli. Sabit
           "Bitcoin" yazisi yetkili BTC'yi gizlediginde yalan olurdu. */
        $sfPayNames = array_values($sfPayCoins);
        if ($sfPayGift) { $sfPayNames[] = 'Rewarble gift card'; }
        $sfPayLast  = array_pop($sfPayNames);
        $sfPayText  = $sfPayNames ? implode(', ', $sfPayNames) . ' or ' . $sfPayLast : (string) $sfPayLast;
      ?>
      <?php if ($sfPayText !== ''): ?>
        You can pay with <?= htmlspecialchars($sfPayText, ENT_QUOTES) ?>.
      <?php endif; ?>
      <?php if ($sfPayCoins): ?>
        For crypto, keep the payment window open until it confirms — if you close it
        after sending, open a support ticket with your order number.
      <?php endif; ?>
      <?php if ($sfPayGift): ?>
        Gift card codes are checked by an administrator, so they are not instant.
      <?php endif; ?>
    </p>
    </div><!-- .sfsi-in : kaydirilabilir govde -->
  </div><!-- .sfsi-box : suslu cerceve -->
</div>
<script>
// Client itemshop'u actiginda ShopCatalog yaniti gelir → bilgi kutusunu goster (oturumda bir kez).
// Client'a dokunulmaz; yalnizca yanit gozlemlenir (XHR ve fetch ikisi de yakalanir).
(function(){
  var box = document.getElementById('sfShopInfo');
  if (!box) return;

  function looksLikeCatalog(t){
    return typeof t === 'string' && t.indexOf('"catalog"') !== -1 && t.indexOf('"articles"') !== -1;
  }
  // Itemshop her acildiginda client ShopCatalog cagirir → kutu HER SEFERINDE gosterilir.
  function show(){ box.style.display = 'flex'; }
  function hide(){ box.style.display = 'none'; }

  // ─── ODEME PENCERESI KOPRUSU ────────────────────────────────────────────
  // Client 15.200, odeme URL'ini KENDI provider tablosundan uretir (provider/provider_mapping).
  // O tablo client icinde gomulu ve bizim provider'imizi (Bitcoin) tanimiyor → window.open("")
  // cagiriyor (about:blank). Cozum: ShopCheckout yanitindaki kendi odeme URL'imizi saklayip
  // bos window.open cagrisini onunla dolduruyoruz. Client'a hic dokunulmaz.
  var sfCheckoutUrl = null;

  var _open = window.open;
  window.open = function(u, n, f){
    var blank = (!u || u === '' || u === 'about:blank');
    console.log('%c[SF] window.open ->', 'color:#d9a441;font-weight:bold', JSON.stringify(u), '| hazir siparis:', sfCheckoutUrl || '(yok)');
    if (blank) {
      // Client odeme penceresini ACIP ardindan ShopCheckout istegini atiyor ve kisa sure
      // sonra kendi penceresini kapatiyor. Bu yuzden onun penceresini KULLANMIYORUZ:
      // client'a sahte bir pencere nesnesi veriyoruz, odemeyi kendi modal'imizda gosteriyoruz.
      sfOpenPaymentModal();
      return { closed: false, close: function(){}, focus: function(){}, blur: function(){}, location: { href: '' }, document: null };
    }
    return _open.apply(this, arguments);
  };

  // Yanit govdesini her turlu al: responseText erisilemezse (Unity arraybuffer kullanir) response'u decode et.
  function bodyOf(xhr){
    try {
      var rt = xhr.responseType;
      if (rt === '' || rt === 'text') return xhr.responseText;
      if (rt === 'json') return JSON.stringify(xhr.response);
      if (xhr.response instanceof ArrayBuffer) return new TextDecoder('utf-8').decode(xhr.response);
      if (typeof xhr.response === 'string') return xhr.response;
    } catch (e) {}
    return '';
  }

  // ShopCheckout yanitini yakala → odeme URL'ini sakla
  function grabCheckout(t){
    if (typeof t !== 'string' || t.indexOf('"checkoutPage"') === -1) return;
    try {
      var d = JSON.parse(t);
      if (d && d.checkoutPage) {
        sfCheckoutUrl = d.checkoutPage;
        console.log('%c[SF] odeme siparisi hazir', 'color:#d9a441;font-weight:bold', d.orderId || '', sfCheckoutUrl);
      }
    } catch (e) {}
  }

  document.getElementById('sfShopInfoX').addEventListener('click', hide);
  box.addEventListener('click', function(ev){ if (ev.target === box) hide(); });
  document.addEventListener('keydown', function(ev){ if (ev.key === 'Escape') hide(); });

  /* ★ 2026-12: only small responses that are not game files are inspected.
     Before, EVERY download was turned into text and searched — including the
     73.7 MB engine and 20.7 MB data files — which costs a lot of memory and
     time while the game loads (worst on phones). */
  var SF_MAX_INSPECT = 2 * 1024 * 1024;
  function sfSkipUrl(u){
    try { u = String(u || ''); } catch (e) { return true; }
    return /\/res\/|\.(wasm|data|unityweb|bundle|gz|br|png|jpe?g|webp|mp4|mp3|ogg|bin)(\?|$)/i.test(u);
  }
  var origOpen = XMLHttpRequest.prototype.open;
  XMLHttpRequest.prototype.open = function(method, url){
    if (sfSkipUrl(url)) { return origOpen.apply(this, arguments); }
    this.addEventListener('load', function(){
      try {
        var r = this.response;
        if (r && typeof r.byteLength === 'number' && r.byteLength > SF_MAX_INSPECT) return;
        var t = bodyOf(this);
        if (looksLikeCatalog(t)) show();
        grabCheckout(t);
      } catch(e){}
    });
    return origOpen.apply(this, arguments);
  };

  if (window.fetch) {
    var origFetch = window.fetch;
    window.fetch = function(input){
      var sfUrl = '';
      try { sfUrl = (input && typeof input === 'object' && input.url) ? input.url : String(input); } catch (e) {}
      if (sfSkipUrl(sfUrl)) { return origFetch.apply(this, arguments); }
      return origFetch.apply(this, arguments).then(function(res){
        try {
          var len = parseInt(res.headers.get('content-length') || '0', 10);
          if (len > SF_MAX_INSPECT) return res;
          res.clone().text().then(function(t){
            if (looksLikeCatalog(t)) show();
            grabCheckout(t); // fetch ile gelen ShopCheckout de yakalanir
          }).catch(function(){});
        } catch(e){}
        return res;
      });
    };
  }

  /* ⚠️ ARTIK SABIT ADRES DEGIL, YOL  (D-250). Eskiden `$clientWeb` gomuluyordu
     (`s1.roadpvp.online`) — bu ucun kimlik kaynagi `ssid` COREZI ve o cerez
     host'a ozel; World3 oyuncusunda cerez `s3`te olacagi icin s1'e yapilan
     cagri 401 doner, ustelik DB de s1 olurdu. Kok ISTEK ANINDA hesaplaniyor:
     bu satir sayfa yuklenirken kosuyor ve oyuncu HENUZ giris yapmamis olabilir
     (giris Unity'nin ICINDE) ⇒ o an hesaplanan bir adres bos cikardi.
     ⚠️ Cagri cross-origin olur; `payment/last.php` bunun icin DAR CORS veriyor. */
  window.sfFallbackOrderPath = '/payment/last.php';

  // ─── ODEME MODAL'I ───────────────────────────────────────────────────────
  // Client once pencereyi acip SONRA ShopCheckout atiyor → siparis URL'i gecikmeli gelir.
  // Modal hemen acilir ("hazirlaniyor"), URL gelince iframe'e yuklenir.
  var sfPayBox = null, sfPayFrame = null, sfPayNote = null, sfPayMsg = null, sfPayTimer = null;

  function sfBuildPayModal(){
    if (sfPayBox) return;
    sfPayBox = document.createElement('div');
    sfPayBox.style.cssText = 'display:none;position:fixed;inset:0;z-index:100000;background:rgba(0,0,0,.8);align-items:center;justify-content:center';
    sfPayBox.innerHTML =
      // ÇİFT ÇERÇEVE DÜZELTMESİ: modal da süslü çerçeve çiziyordu, içindeki
      // payment/pay.php de kendi çerçevesini çiziyor → iç içe iki çerçeve görünüyordu.
      // Modal artık yalnız ince kenar; süslü çerçeveyi içerideki sayfa çiziyor.
      '<div style="position:relative;width:96%;max-width:720px;height:90vh;max-height:860px;border:1px solid rgba(232,196,106,.55);border-radius:8px;background:#07171d;overflow:hidden">' +
        '<span id="sfPayX" title="Close" style="position:absolute;top:6px;right:14px;font-size:26px;line-height:1;color:#e8c46a;cursor:pointer;z-index:2;user-select:none">&times;</span>' +
        // "Preparing" ekrani (Faz 9 M1a): duz yazi yerine altin donen halka + baslik.
        // ⚠️ Metin AYRI bir <span id="sfPayMsg"> icinde: asagidaki JS eskiden
        //    sfPayNote.textContent atiyordu, spinner'i da silerdi. Artik yalniz
        //    sfPayMsg'in metni degisiyor, halka yerinde kaliyor.
        '<div id="sfPayNote" style="display:flex;flex-direction:column;align-items:center;justify-content:center;gap:16px;height:100%;color:#ffd96f;font-family:\'Trebuchet MS\',Verdana,sans-serif;text-shadow:0 1px 3px #000">' +
          '<div class="sfPaySpin"></div>' +
          '<div style="font-family:\'Palatino Linotype\',\'Book Antiqua\',Palatino,Georgia,serif;font-size:19px;letter-spacing:1px;color:#e8c46a">Bitcoin Payment</div>' +
          '<span id="sfPayMsg" style="font-size:14px;color:#9fc4d4">Preparing your payment…</span>' +
        '</div>' +
        '<iframe id="sfPayFrame" style="display:none;width:100%;height:100%;border:0" src="about:blank"></iframe>' +
      '</div>';
    document.body.appendChild(sfPayBox);
    // Spinner stili — SIKI kapsamli (#sfPayNote altinda), oyun client'ina sizmaz.
    if (!document.getElementById('sfPaySpinCss')) {
      var st = document.createElement('style');
      st.id = 'sfPaySpinCss';
      st.textContent =
        '#sfPayNote .sfPaySpin{width:46px;height:46px;border-radius:50%;' +
        'border:3px solid rgba(232,196,106,.18);border-top-color:#ffd96f;' +
        'box-shadow:0 0 18px rgba(232,196,106,.25);animation:sfPaySpinKf .9s linear infinite}' +
        '@keyframes sfPaySpinKf{to{transform:rotate(360deg)}}' +
        '@media (prefers-reduced-motion:reduce){#sfPayNote .sfPaySpin{animation:none}}';
      document.head.appendChild(st);
    }
    sfPayFrame = sfPayBox.querySelector('#sfPayFrame');
    sfPayNote  = sfPayBox.querySelector('#sfPayNote');
    sfPayMsg   = sfPayBox.querySelector('#sfPayMsg');
    sfPayBox.querySelector('#sfPayX').addEventListener('click', sfClosePayModal);
    sfPayBox.addEventListener('click', function(ev){ if (ev.target === sfPayBox) sfClosePayModal(); });
  }

  // Hata durumunda: donen halkayi durdur, mesaji kirmiziya cevir (Faz 9 M1a).
  function sfPaySetError(msg){
    if (sfPayMsg) { sfPayMsg.textContent = msg; sfPayMsg.style.color = "#ffb3b3"; }
    var sp = sfPayBox && sfPayBox.querySelector(".sfPaySpin");
    if (sp) { sp.style.display = "none"; }
  }

  function sfClosePayModal(){
    if (sfPayTimer) { clearInterval(sfPayTimer); sfPayTimer = null; }
    if (sfPayBox) { sfPayBox.style.display = 'none'; }
    if (sfPayFrame) { sfPayFrame.src = 'about:blank'; sfPayFrame.style.display = 'none'; }
    if (sfPayNote) { sfPayNote.style.display = 'flex'; }
    // Hata durumundan TAM sifirlama: metin + rengi + donen halka geri gelsin.
    // (Aksi halde bir kez hata alindiktan sonra modal hep kirmizi/halkasiz aciliyordu.)
    if (sfPayMsg)  { sfPayMsg.textContent = 'Preparing your payment…'; sfPayMsg.style.color = '#9fc4d4'; }
    var sfSp = sfPayBox && sfPayBox.querySelector('.sfPaySpin');
    if (sfSp) { sfSp.style.display = ''; }
    sfCheckoutUrl = null; // sonraki satin alma icin temizle
  }

  function sfLoadPay(url){
    sfPayNote.style.display = 'none';
    sfPayFrame.style.display = 'block';
    sfPayFrame.src = url;
    console.log('%c[SF] odeme ekrani yuklendi', 'color:#7bbf6a;font-weight:bold', url);
  }

  function sfOpenPaymentModal(){
    sfBuildPayModal();
    sfPayBox.style.display = 'flex';

    if (sfCheckoutUrl) { sfLoadPay(sfCheckoutUrl); return; }

    // ShopCheckout yaniti gelene kadar bekle (client istegi pencereden SONRA atiyor)
    var tries = 0;
    if (sfPayTimer) clearInterval(sfPayTimer);
    sfPayTimer = setInterval(function(){
      if (sfCheckoutUrl) {
        clearInterval(sfPayTimer); sfPayTimer = null;
        sfLoadPay(sfCheckoutUrl);
        return;
      }
      if (++tries > 100) { // ~10 sn: yanit yakalanamadi → sunucudan son siparisi sor
        clearInterval(sfPayTimer); sfPayTimer = null;
        // Kok ISTEK ANINDA hesaplanir — o an giris yapilmis ve dunya bellidir (D-250).
        var sfLastUrl = (typeof window.sfWorldUiUrl === 'function')
          ? window.sfWorldUiUrl(window.sfFallbackOrderPath)
          : window.sfFallbackOrderPath;
        fetch(sfLastUrl, { credentials: 'include', cache: 'no-store' })
          .then(function(r){ return r.json(); })
          .then(function(d){
            if (d && d.url) { sfLoadPay(d.url); }
            else { sfPaySetError('Could not start the payment. Please try again.'); }
          })
          .catch(function(){ sfPaySetError('Could not start the payment. Please try again.'); });
      }
    }, 100);
  }
})();
</script>
<?php endif; ?>
<div id="box">
    <div id="icon"></div>
</div>
<div id="loadingBox">
    <div id="spinner"></div>
    <div id="bgBar"></div>
    <div id="progressBar"></div>
</div>
<p id="loadingInfo"></p>

<?php /* ═══ KENDİ YÜKLEME EKRANI  (D-245) ═══════════════════════════════════════
   Kullanıcının sorusu (x.txt): *"oyunun kendi webgl loading ekranını gizleyerek
   kendi temamıza uygun bir loading ekranı üstüne yerleştirsek, arkada webgl
   aynı anda yüklense, oyunun kendi loading ekranı hiç gözükmese — mümkün mü?"*

   ★ ÖLÇÜLDÜ, iki ayrı faz var:
     FAZ 1  Unity motoru inerken (0→775 ms yerelde; canlıda 73,7 MB wasm)
            → ekran ZATEN BİZİM: `#loadingBox` · `#progressBar` · `#spinner`,
              `unityProgress(0..1)` sürüyor. Burayı istediğimiz gibi yaparız.
     FAZ 2  `unityComplete` sonrası oyun KENDİ yükleme ekranını CANVAS İÇİNE
            çiziyor. Ölçüm: ilk assetbundle 3,3 sn, ilk `req.php` **26,4 sn**
            ⇒ yerelde ~25 saniye boyunca oyunun kendi ekranı görünüyor.
            Bunu KALDIRMAK istemciye dokunmak demek (yapılmıyor) — ama
            ÜSTÜNÜ ÖRTMEK mümkün. Bu blok tam olarak onu yapıyor.

   ★ HAZIR SİNYALİ — üç kaynak ölçüldü, ikisi kullanılıyor:
     · ilk `req.php` isteği → istemci sunucuyla konuşmaya başladı (ANA sinyal)
     · sert zaman aşımı → sinyal hiç gelmezse oyuncu perde ARKASINDA KALMASIN
     · (canvas `readPixels` de çalışıyor ama renge bağlı olduğu için kırılgan;
        bilerek kullanılmadı.)

   ⚠️⚠️ ESKİ YÜKLEME DOM'U SİLİNMEZ, YALNIZ GİZLENİR. `unityProgress()` ve
      `unityComplete()` `#loadingBox`/`#spinner`/`#bgBar`/`#progressBar`/
      `#loadingInfo`/`#box`/`#icon` öğelerini id ile ARIYOR; biri silinse o
      fonksiyonlar hata atar ve OYUN HİÇ AÇILMAZ.

   ⚠️ Arkaplan `res/landing/bg.webp` — landing'in kullandığı DOSYANIN AYNISI
      (70 KB). Oyuncu landing'den PLAY'e basıp geldiyse tarayıcı önbelleğinden
      anında geliyor; ayrıca tema bütünlüğü kendiliğinden sağlanıyor. */ ?>
<style>
/* Oyunun/şablonun eski yükleme parçaları: GÖRÜNMEZ ama DOM'DA (yukarıdaki not) */
#loadingBox, #box, #loadingInfo { visibility: hidden !important; }

#sfLoad{
  position:fixed;inset:0;z-index:2500;
  display:flex;flex-direction:column;align-items:center;justify-content:center;gap:0;
  font-family:"Trebuchet MS",Verdana,sans-serif;
  background:#050e16 url("/res/landing/bg.webp") center top/cover no-repeat;
  opacity:1;transition:opacity .5s cubic-bezier(.22,.68,.32,1);
}
#sfLoad.is-out{opacity:0;pointer-events:none}
/* Perde: metnin okunurluğunu garantiler */
#sfLoad::before{content:"";position:absolute;inset:0;
  background:
    radial-gradient(110% 74% at 50% 44%,rgba(5,14,22,.42),rgba(4,11,18,.86) 78%),
    linear-gradient(180deg,rgba(4,12,20,.6),rgba(3,9,15,.9))}
/* Çok yavaş sis — tek katman, yalnız transform */
#sfLoad::after{content:"";position:absolute;inset:-10%;opacity:.45;
  background:
    radial-gradient(38% 30% at 26% 60%,rgba(79,216,208,.12),transparent 72%),
    radial-gradient(34% 28% at 76% 36%,rgba(110,160,235,.10),transparent 74%);
  animation:sfl-mist 40s cubic-bezier(.22,.68,.32,1) infinite alternate}
@keyframes sfl-mist{from{transform:translate3d(-2%,0,0)}to{transform:translate3d(2%,-1.5%,0)}}

#sfLoad .in{position:relative;z-index:1;width:min(520px,88vw);text-align:center}
#sfLoad .mark{margin:0;font-family:Palatino,"Book Antiqua",Georgia,serif;
  font-size:clamp(30px,6.4vw,54px);line-height:1.05;letter-spacing:.5px;color:#fff;
  text-shadow:0 2px 24px rgba(190,225,240,.22),0 3px 6px #000}
#sfLoad .mark .ext{color:#e8c46a;text-shadow:0 2px 24px rgba(232,196,106,.5),0 3px 6px #000}
#sfLoad .tag{margin-top:8px;font-size:10.5px;letter-spacing:2.6px;text-transform:uppercase;color:#9fbecb}
#sfLoad .tag::before,#sfLoad .tag::after{content:"";display:inline-block;width:clamp(20px,6vw,58px);
  height:1px;vertical-align:middle;margin:0 10px;
  background:linear-gradient(90deg,transparent,#e8c46a,transparent)}

/* İlerleme çubuğu: faz 1'de GERÇEK yüzde, faz 2'de belirsiz akış */
#sfLoad .bar{position:relative;margin:26px 0 0;height:6px;border-radius:99px;overflow:hidden;
  background:rgba(6,20,26,.85);border:1px solid rgba(120,165,185,.24);
  box-shadow:inset 0 0 12px rgba(0,0,0,.5)}
#sfLoad .fill{position:absolute;inset:0;width:0;border-radius:99px;
  background:linear-gradient(90deg,#4fd8d0,#e8c46a);
  box-shadow:0 0 12px rgba(232,196,106,.45);transition:width .3s ease}
/* Faz 2: yüzde bilinmiyor → soldan sağa kayan huzme (yanlış yüzde göstermek yok) */
#sfLoad.phase2 .fill{width:100% !important;
  background:linear-gradient(90deg,transparent 0,rgba(79,216,208,.15) 20%,#4fd8d0 45%,#e8c46a 55%,rgba(232,196,106,.15) 80%,transparent 100%);
  background-size:220% 100%;animation:sfl-flow 1.9s linear infinite}
@keyframes sfl-flow{from{background-position:140% 0}to{background-position:-40% 0}}

#sfLoad .st{margin-top:13px;font-size:12px;letter-spacing:.6px;color:#cfe4ee;min-height:16px}
#sfLoad .pc{font-variant-numeric:tabular-nums;color:#e8c46a;font-weight:700}
#sfLoad .hint{margin-top:22px;min-height:34px}
/* "Girmek için tıkla" — YALNIZ faz 2'de ve gecikmeyle görünür (aşağıdaki not) */
#sfLoad .enter{display:none;padding:9px 26px;font-size:12px;font-weight:700;letter-spacing:1px;
  color:#9fbecb;background:rgba(10,22,30,.7);border:1px solid rgba(232,196,106,.3);
  border-radius:6px;cursor:pointer;transition:.18s cubic-bezier(.22,.68,.32,1)}
#sfLoad .enter:hover{color:#e8c46a;border-color:#e8c46a;transform:translateY(-2px)}
#sfLoad.can-skip .enter{display:inline-block;animation:sfl-in .4s cubic-bezier(.22,.68,.32,1)}
@keyframes sfl-in{from{opacity:0;transform:translateY(6px)}to{opacity:1;transform:none}}

@media (prefers-reduced-motion:reduce){
  #sfLoad,#sfLoad *,#sfLoad::after{animation:none !important;transition:none !important}
}
</style>
<div id="sfLoad" role="status" aria-live="polite">
  <div class="in">
    <?php
      /* Marka landing ile AYNI biçimde ikiye ayrılıyor: ad + uzantı. */
      $sflBrand = (string) ($gameName ?? 'RoadPVP.ONLINE');
      $sflTag = '';
      if (preg_match('/^(.*?)\s*[-–—|]\s*(.+)$/u', $sflBrand, $bm)) {
          $sflBrand = trim($bm[1]); $sflTag = trim($bm[2]);
      }
      $sflExt = '';
      if (preg_match('/^(.+)(\.[A-Za-z]{2,})$/u', $sflBrand, $dm)) {
          $sflBrand = $dm[1]; $sflExt = $dm[2];
      }
      $sflE = static fn(string $s): string => htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
    ?>
    <h1 class="mark"><?= $sflE($sflBrand) ?><?php
      if ($sflExt !== ''): ?><span class="ext"><?= $sflE($sflExt) ?></span><?php endif; ?></h1>
    <?php if ($sflTag !== ''): ?><div class="tag"><?= $sflE($sflTag) ?></div><?php endif; ?>
    <div class="bar"><div class="fill" id="sfLoadFill"></div></div>
    <div class="st" id="sfLoadSt">Waking the realm…</div>
    <div class="hint"><button type="button" class="enter" id="sfLoadEnter">ENTER THE REALM</button></div>
  </div>
</div>
<script>
/* ── Yükleme perdesi denetimi ────────────────────────────────────────────────
   ⚠️ MEVCUT FONKSİYONLAR SARILIYOR, DEĞİŞTİRİLMİYOR: `unityProgress` ve
      `unityComplete` orijinal gövdeleriyle çağrılmaya devam ediyor (eski DOM
      gizli ama yerinde). Buradaki kod SADECE perdeyi yönetir. */
(function () {
  'use strict';
  var ov = document.getElementById('sfLoad');
  if (!ov) { return; }
  var fill = document.getElementById('sfLoadFill');
  var st   = document.getElementById('sfLoadSt');
  var ent  = document.getElementById('sfLoadEnter');
  var bitti = false, faz2 = false, faz2Ms = 0;

  /* Perdeyi kaldır. `remove()` ediliyor: perde DOM'da kalırsa canvas'ın
     üstünde şeffaf bir katman olarak tıklamaları yutabilir. */
  function kapat(neden) {
    if (bitti) { return; }
    bitti = true;
    ov.classList.add('is-out');
    setTimeout(function () { if (ov.parentNode) { ov.parentNode.removeChild(ov); } }, 560);
    try { console.log('%c[SF] yukleme perdesi kalkti:', 'color:#4fd8d0', neden); } catch (e) {}
  }

  /* ── FAZ 1: motor iniyor — GERÇEK yüzde ─────────────────────────────────── */
  var pOrig = window.unityProgress;
  window.unityProgress = function (p) {
    if (!bitti && !faz2) {
      var y = Math.max(0, Math.min(1, Number(p) || 0));
      fill.style.width = (y * 100).toFixed(1) + '%';
      st.innerHTML = 'Downloading game files… <span class="pc">' + Math.round(y * 100) + '%</span>';
    }
    return pOrig ? pOrig.apply(this, arguments) : undefined;
  };

  /* ── FAZ 2: motor hazır, oyun KENDİ yüklemesini yapıyor ─────────────────── */
  var cOrig = window.unityComplete;
  window.unityComplete = function (u) {
    var r = cOrig ? cOrig.apply(this, arguments) : undefined;
    if (!bitti) {
      faz2 = true; faz2Ms = Date.now();
      ov.classList.add('phase2');
      /* ⚠️ Yüzde GÖSTERİLMİYOR: bu fazın ilerlemesi ölçülemiyor, uydurma bir
         sayı göstermek oyuncuyu yanıltır. Belirsiz akış + metin. */
      st.textContent = 'Preparing the world…';
      /* Uzun sürerse metni yumuşakça değiştir — donmuş görünmesin. */
      setTimeout(function () { if (!bitti) { st.textContent = 'Loading assets…'; } }, 7000);
      setTimeout(function () { if (!bitti) { st.textContent = 'Almost there…'; } }, 15000);
      /* ★ ÇIKIŞ YOLU: 6 sn sonra elle girme düğmesi. Sinyal beklenmedik bir
         sebeple gelmezse oyuncu perdenin ARKASINDA MAHSUR KALMASIN. */
      setTimeout(function () { if (!bitti) { ov.classList.add('can-skip'); } }, 6000);
    }
    return r;
  };

  /* ── HAZIR SİNYALİ: ilk `req.php` ────────────────────────────────────────
     Ölçüldü: istemci kendi yüklemesini bitirince sunucuyla konuşuyor.
     Kısa bir bekleme payı bırakılıyor ki ilk kare çizilsin. */
  function hazir(kaynak) {
    if (bitti || !faz2) { return; }
    setTimeout(function () { kapat(kaynak); }, 700);
  }
  var xo = XMLHttpRequest.prototype.open;
  XMLHttpRequest.prototype.open = function (m, u) {
    try { if (String(u).indexOf('req.php') !== -1) { this.addEventListener('load', function () { hazir('req.php'); }); } } catch (e) {}
    return xo.apply(this, arguments);
  };
  if (window.fetch) {
    var fo = window.fetch;
    window.fetch = function (u) {
      var s = '';
      try { s = String(typeof u === 'object' && u ? u.url : u); } catch (e) {}
      var p = fo.apply(this, arguments);
      if (s.indexOf('req.php') !== -1) { p.then(function (r) { hazir('req.php(fetch)'); }, function () {}); }
      return p;
    };
  }

  /* ── EMNİYET KEMERLERİ ──────────────────────────────────────────────────── */
  ent.addEventListener('click', function () { kapat('oyuncu tikladi'); });
  /* Sert zaman aşımı: 45 sn. Sinyal hiç gelmese bile perde kalkar. */
  setTimeout(function () { kapat('zaman asimi 45s'); }, 45000);
  /* Motor hiç başlamazsa (wasm hatası) perde takılı kalmasın: `unityComplete`
     30 sn içinde çağrılmadıysa çıkış yolunu göster. */
  setTimeout(function () { if (!faz2 && !bitti) { ov.classList.add('phase2', 'can-skip'); st.textContent = 'Still loading…'; } }, 30000);
})();
</script>
<?php /* ★ 2026-12: the advertising/conversion pixels of the original publisher
     (Google Ads accounts) were removed. They reported this page's visits to
     another company's ad accounts. The empty queue object is kept because the
     game's own scripts may call `window.playapixelqueue`; it just sends nothing. */ ?>
<script type="text/javascript">
   try { window.playapixelqueue = new PlayaPixelQueue(1, 458, "", ""); } catch (e) {}
</script>
<!-- version: 15.200.230406.1, build date: 06.04.2023 11:21:15 -->

<!-- ═══ FAZ 7 — MENÜ ═══════════════════════════════════════════════════════════
     Eski "Show Panels" şeridi (#show + stats_1/stats_2 panelleri) ve ayrı Shop
     simgesi KALDIRILDI. Sebep (kullanıcı): o siyah alan ekran boyutuna göre kaybolup
     mantıksız duruyordu. Yerine sağ üstte tek MENÜ butonu → kompakt overlay.
     İçerik menu/ altında; ayrı sayfa AÇILMAZ, bölümler arası gezinirken menü kalır. -->
<div id="menu-overlay" onclick="if(event.target===this)toggleMenu();">
	<div id="menu-modal">
		<span id="menu-close" onclick="toggleMenu()" title="Close">&times;</span>
		<iframe id="menu-frame" src="about:blank" title="Menu"></iframe>
	</div>
</div>
<style>
#menu-overlay{display:none;position:fixed;inset:0;background:rgba(0,0,0,.62);z-index:2100;}
/* Menü penceresi: kullanıcı "biraz daha geniş ve büyük olsun, her şey sıkış sıkış"
   dedi → genişlik 980→1360, yükseklik %86→%94. Kenarlık ince tutuldu; asıl süslü
   çerçeveyi menünün KENDİSİ (window3.png) çiziyor, dıştan ikinci bir kalın çerçeve
   iç alanı gereksiz daraltıyordu. */
#menu-modal{position:absolute;top:50%;left:50%;transform:translate(-50%,-50%);
	width:96%;max-width:1360px;height:94%;background:#07171d;border:1px solid rgba(240,192,64,.55);
	border-radius:8px;box-shadow:0 12px 48px rgba(0,0,0,.7);overflow:hidden;}
#menu-close{position:absolute;top:2px;right:12px;font-size:28px;line-height:1;color:#f0c040;
	cursor:pointer;z-index:2;font-family:sans-serif;}
#menu-close:hover{color:#fff;}
#menu-frame{width:100%;height:100%;border:0;background:#07171d;}
</style>
<script>
/* ═══ OYUNCUNUN BULUNDUGU DUNYANIN KOKU  (D-250) ══════════════════════════════
 * ★ SORUN: tek PLAY mimarisinde sayfa `roadpvp.online`da acilir ama oyuncu
 *   dunya secince oyun isteklerini `s3.roadpvp.online`a atar. Oturum cerezi
 *   (`ssid`) HOST'A OZEL oldugu icin `s3`e yazilir. Menu/webshop penceresi
 *   GORELI yolla acilirsa (`/menu/`) `roadpvp.online`a gider:
 *     · cerez oraya GITMEZ           ⇒ "not logged in"
 *     · DB secimi HTTP_HOST'a bakar  ⇒ s1'e duser, YANLIS DUNYA
 *   Ikisi birden bozuk. Cozum pencereyi oyuncunun dunyasinda acmak; o zaman
 *   hem cerez gider hem DB kendiliginden dogru olur (`$sfServerNo`).
 *
 * ★ DUNYA NEREDEN BILINIYOR: `req.php` giriste `uiauth` bayragina dunya
 *   numarasini yaziyor ve alan adi genisliginde kuruyor (`.roadpvp.online`),
 *   yani `ssid` ile AYNI ISTEKTE. Baska bir isaret yok: `ssid` HttpOnly ve oyun
 *   istemcisi sayfaya haber vermiyor.
 *
 * ⚠️ BOS DONERSE GORELI YOL KULLANILIR — bu, degisiklikten ONCEKI davranisin
 *    ta kendisi. Uc durumda olur: (1) yerelde taban noktasiz, (2) oyuncu zaten
 *    o dunyanin host'undaysa (dogrudan `s3.` girisi / APK), (3) cerez yoksa.
 *    Yani hata halinde eski davranisa duser, bozulmaz. */
window.sfWorldBase = <?= json_encode(function_exists('sf_world_base') ? sf_world_base() : '') ?>;
window.sfAllowedUiWorlds = <?= json_encode(array_fill_keys(array_map(
	'intval',
	array_keys((array) ($sfServerPasswords ?? []))
), true)) ?>;
window.sfCurrentUiWorld = function () {
	var m = /(?:^|;\s*)uiauth=(\d+)(?:\s*;|$)/.exec(document.cookie);
	var no = m ? parseInt(m[1], 10) : 0;
	return no && window.sfAllowedUiWorlds[no] ? no : 0;
};
window.sfWorldRoot = function () {
	var no = window.sfCurrentUiWorld();
	var taban = window.sfWorldBase || '';
	if (!no || !taban) { return ''; }
	var h = 's' + no + '.' + taban;
	if (h === location.hostname) { return ''; }   // zaten oradayiz
	return location.protocol + '//' + h;
};
/* Menu, Webshop, bug report ve odeme yardimcilari ana PLAY'de ayni origin'de
 * kalir. `sf_world` yalniz kapali listedeki uiauth degerinden uretilir; settings
 * secilen DB'de ssid'yi tekrar dogrular. Dogrudan sN girislerinde eski host
 * davranisi korunur, baska bir world secilmisse o world hostuna gidilir. */
window.sfWorldUiUrl = function (path) {
	var no = window.sfCurrentUiWorld();
	var taban = window.sfWorldBase || '';
	var onRoot = !!taban && location.hostname.toLowerCase() === taban.toLowerCase();
	var kok = onRoot ? location.origin : (window.sfWorldRoot() || location.origin);
	var url = new URL(String(path || '/'), kok);
	if (onRoot && no) { url.searchParams.set('sf_world', String(no)); }
	return url.href;
};
function toggleMenu(){
	var ov=document.getElementById('menu-overlay'), fr=document.getElementById('menu-frame');
	if(ov.style.display==='block'){ov.style.display='none';fr.src='about:blank';}
	else{fr.src=window.sfWorldUiUrl('/menu/');ov.style.display='block';}
}
document.addEventListener('keydown',function(e){
	if(e.key==='Escape'){
		var ov=document.getElementById('menu-overlay');
		if(ov&&ov.style.display==='block')toggleMenu();
	}
});
</script>


<!-- (Faz 7: eski Show/Hide Panels JS bloğu kaldırıldı — yerine toggleMenu().) -->

<?php /* ═══ ALT ÇUBUK — WEBSHOP · BUG REPORT ═══════════════════════════════════
   ⛔ GENEL SOHBET KALDIRILDI (kullanıcı kararı). Çubukta eskiden üçüncü bir
      düğme (CHAT ▲/▼) ve yukarı kayan bir panel vardı; ikisi de gitti.
      Silinen dosyalar: `chat/index.php` · `sf/webchat.php` · `res/ui/webchat.js`
      · `res/ui/webchat.css` · `res/ui/chatbar.js`.
      ⚠️ Oyunun KENDİ lonca sohbetiyle (`sf/chat.php`) ilgisi YOK, o duruyor.

   ⚠️ Yalnız OTURUM AÇMIŞ oyuncuya çizilir: `ssid` çerezi yoksa bug ucu zaten
      401 döner, çubuğu göstermek boş yere kafa karıştırırdı.
   ⚠️ Tawk.to canlı destek betiği BİLEREK EKLENMEDİ — kullanıcı 2026-07-28'de
      vazgeçti (x.txt §5'in ilk maddesi). Yerine oyuncu, aynı çubuktaki
      BUG REPORT ile kendi hesabından destek talebi açıyor.
   ⚠️ `res/sfgame3/*` (oyun istemcisi) DEĞİŞTİRİLMEZ — bu katman tamamen
      istemcinin ÜSTÜNE bindirilen ayrı bir DOM.
   ⚠️ Hata bildirimi hâlâ iframe (`chat/bug.php`): Unity WebGL klavyeyi
      `document` seviyesinde yakalıyor, form doğrudan buraya basılsaydı yazı
      yazılamazdı (webshop da tam olarak bu yüzden iframe). */ ?>
<?php /* ⛔ D-155 — ONCEKI HAL: bu blok tumuyle `if (!empty($_COOKIE['ssid']))` icindeydi.
         Yani cubugun CSS/JS'i YALNIZ sayfa basilirken oturum varsa yukleniyordu.
         Giris/kayit Unity ICINDE oluyor ve sayfa YENILENMIYOR ⇒ yeni giren oyuncuda
         cubuk sayfayi elle yenileyene kadar HIC gelmiyordu (kullanici bildirimi:
         *"hesap yaratsa bile sayfayi yenilemeden ... yeni paneller gelmedi"*).

         YENI HAL: CSS her zaman yuklenir (cubuk DOM'u yokken tamamen etkisiz),
         JS ise girisli olundugunda — sayfa acilirken ya da SONRADAN — enjekte edilir.
         ⚠️ `bottombar.js` gec enjeksiyona UYGUN: dosyanin sonunda
            `readyState==='loading' ? DOMContentLoaded : build()` var, yani
            yuklendiginde kendini hemen kuruyor. */ ?>
<link rel="stylesheet" href="/res/ui/bottombar.css?v=<?= @filemtime($_SERVER['DOCUMENT_ROOT'] . '/res/ui/bottombar.css') ?: 1 ?>">
<script>
(function () {
	'use strict';
	var SRC = '/res/ui/bottombar.js?v=<?= @filemtime($_SERVER['DOCUMENT_ROOT'] . '/res/ui/bottombar.js') ?: 1 ?>';
	var injected = false;

	/* ⚠️ `ssid` OKUNAMAZ (HttpOnly, bilerek — admin CSRF jetonunu da uretiyor).
	   Bunun yerine `req.php` girisle birlikte sir tasimayan `uiauth` bayragini
	   kuruyor; burada YALNIZ o okunuyor. Ag istegi YOK — sadece document.cookie.
	   ⚠️ DEGER ARTIK DUNYA NUMARASI (D-250), sabit `1` DEGIL. Eski kalip
	      `uiauth=1` idi ve World2+ oyuncusunda ESLESMEZ ⇒ cubuk hic cizilmezdi.
	      `\d+` her dunyayi karsilar; `1` de hala eslesir (geriye uyumlu). */
	function girisli() {
		return typeof window.sfCurrentUiWorld === 'function' && window.sfCurrentUiWorld() > 0;
	}

	function cubuguYukle() {
		if (injected) { return; }
		injected = true;
		var s = document.createElement('script');
		s.src = SRC;
		(document.body || document.documentElement).appendChild(s);
	}

	function uygula() {
		var on = girisli();
		/* Cikista cubuk DOM'u kalabilir; gizlemeyi govde sinifiyla yapiyoruz ki
		   bottombar.js'in ic yapisina bagimli olmayalim. */
		document.body.classList.toggle('wc-logged-out', !on);
		if (on) { cubuguYukle(); }
	}

	/* Surekli izleniyor (ag maliyeti YOK): giris de cikis da yakalanir.
	   ⚠️ Eski "Show Panels" seridi 2-4 sn'de bir SUNUCUYA AJAX atiyordu ve bu
	      yuzden kaldirilmisti — buradaki kontrol yalniz yerel bir regex. */
	if (document.readyState === 'loading') {
		document.addEventListener('DOMContentLoaded', uygula);
	} else {
		uygula();
	}
	setInterval(uygula, 1000);
})();
</script>
<style>
/* Girisli degilken cubuk parcalarinin hicbiri gorunmez (DOM zaten kurulmus olsa bile). */
body.wc-logged-out #wc-bar,
body.wc-logged-out #wc-bugov { display: none !important; }
</style>

<?php /* ═══ SATIŞ DUYURUSU (2026-09-28) ═══════════════════════════════════════════
   Yükleme perdesi (#sfLoad) kalkınca "RoadPVP.online is for sale" kutusu açılır;
   oyuncu kapatıp devam eder. Kutu açıkken tuş/tıklama oyuna gitmez, kapanınca
   DOM'da iz bırakmaz. Ayrıntı: sf/sale_notice.php — KAPATMAK için o dosyayı
   silmek ya da adını değiştirmek yeter (yoksa burası tek bayt basmaz). */
$saleNoticeMode = 'game';
if (is_file(__DIR__ . '/sf/sale_notice.php')) { include __DIR__ . '/sf/sale_notice.php'; } ?>
  <!-- Alert Window Start part -->
  <!-- Alert window end part -->
</body>
</html>

<?php endif; ?>

</body>
</html>
