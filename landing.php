<?php
/**
 * landing.php — ANA SAYFA (oyunun ONUNDEKI tanitim ekrani)
 *
 * ★ MIMARI (kullanici karari 2026-08-02, D-131 — ONCEKI BOLUNMUS YAPININ YERINE)
 *   TEK KLASOR. Oyun ve landing ayni belge kokunde (`public_html/`) yasar:
 *       roadpvp.online/           → BU SAYFA   (index.php ciplak adreste cagirir)
 *       roadpvp.online/?play=1    → oyun
 *   `main/` ve `s1/` alt klasorleri KALDIRILDI.
 *
 * ⚠️ NEDEN BOLUNMUS YAPI BIRAKILDI: landing `public_html/`, oyun
 *    `public_html/s1/` iken iki ayri sorun cikti —
 *      · `s1/` klasorune dosyalar inmedi → LiteSpeed **403 Forbidden**
 *      · landing kokte oldugu icin oyunun `res/` klasoru ERISILEMEZ hale geldi;
 *        temanin `url("/res/img/ui/bg-dark.jpg")` yolu 404 verdi → arkaplan yok.
 *    Tek klasorde iki sorun da KENDILIGINDEN yok oluyor.
 *
 * ⚠️ VARLIK YOLLARI ARTIK MUTLAK (`/res/...`): oyunun KENDI dosyalarini
 *    kullaniyoruz. Kopya CSS/gorsel YOK → kopyanin orijinalden sapmasi da yok.
 *
 * ⚠️ `$db` ve ayarlar `index.php` tarafindan ZATEN yuklendi (settings.php).
 *    Bu dosya kendi baglantisini ACMAZ.
 *
 * ★ TEMA YENILEME (D-240, 2026-08-17)
 *   Gorseller: `res/landing/*.webp` — masaustundeki `xxx/landing` PNG'lerinden
 *   uretildi (31 MB → 1 MB; uretici `scratchpad/_landing_assets.php`).
 *   ⚠️ BACKEND'E DOKUNULMADI: butun sorgular, filtreler ve `sf_contrib_top()`
 *   kullanimi aynen duruyor. Degisen yalnizca SUNUM katmani + coklu sunucu
 *   dongusu (eklendi, mevcut hicbir davranisi degistirmiyor).
 */
declare(strict_types=1);

$e = static fn(?string $s): string => htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8');

$sites          = (array) ($GLOBALS['sites'] ?? []);
$apkDownloadUrl = trim((string) ($GLOBALS['apkDownloadUrl'] ?? ''));

/* ── PC ISTEMCISI — AYAR once, dosya yedek  (D-251) ──────────────────────────
 * ★ IKI YOL, APK ILE AYNI MANTIK: `$clientDownloadUrl` doluysa (dis
 *   barindiricidaki adres — kullanici karari 2026-08-18) O kullanilir. Bossa
 *   landing `download/RoadPvP.exe`i KENDI arar; yani dosyayi kendi sunucumuza
 *   koymak da calisir. Ikisi de yoksa dugme "SOON" olarak soluk durur — olu bir
 *   indirme baglantisi, hic dugme olmamasindan KOTUDUR.
 * ⛔ BOYUT GOSTERILMIYOR (kullanici karari 2026-08-18: *"landingdeki client
 *    butonu mb gostermesin"*). Onceki hal dosyadan okuyup "70 MB" basiyordu.
 *    ⚠️ `filesize()` cagrisi da KALKTI, yalniz yazi degil: dugmenin acilmasi
 *       icin dosyanin VAR olmasi yeterli, boyutunu okumanin baska bir isi yoktu. */
$clientDownloadUrl = trim((string) ($GLOBALS['clientDownloadUrl'] ?? ''));
if ($clientDownloadUrl === '') {
    $lpKok = rtrim((string) ($_SERVER['DOCUMENT_ROOT'] ?? __DIR__), '/\\');
    if (is_file($lpKok . '/download/RoadPvP.exe')) {
        $clientDownloadUrl = '/download/RoadPvP.exe';
    }
}
$brandFull      = (string) ($GLOBALS['gameName'] ?? 'RoadPVP.ONLINE');

/**
 * Siralamalardan gizlenecekler: banli hesaplar + arena doldurma botlari.
 * ⚠️ JOIN'li sorgularda kolon adlari BELIRSIZ olur (guilds'te de `name` var) →
 *    tablo takma adi zorunlu parametre. (Bu hata bir kez yasandi: oyuncu
 *    siralamasi "Column 'name' is ambiguous" yuzunden bos gorunuyordu.)
 */
function lp_rank_filter(string $alias): string
{
    $a = $alias === '' ? '' : rtrim($alias, '.') . '.';
    return "{$a}banned = 0 AND {$a}name NOT LIKE 'AUTO BOT%'";
}

/**
 * Sunucunun veritabanina baglanir. ⚠️ BASARISIZSA `null` doner, SAYFA COKMEZ.
 * Landing'in tek isi tanitim — bir sunucunun DB'si kapali diye ana sayfa
 * olmemeli. (`die()` kullanan oyun tarafinin aksine.)
 */
function lp_db(array $cfg): ?PDO
{
    $h = (string) ($cfg['host'] ?? '');
    $n = (string) ($cfg['name'] ?? '');
    if ($h === '' || $n === '') { return null; }
    try {
        $db = new PDO(
            "mysql:host={$h};dbname={$n};charset=utf8",
            (string) ($cfg['user'] ?? ''),
            (string) ($cfg['pass'] ?? ''),
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_TIMEOUT => 3]
        );
        $db->exec("SET sql_mode=''");
        return $db;
    } catch (Throwable $x) {
        return null;
    }
}

/** Sorguyu guvenle calistirir; sema/tablo eksikse bos dizi doner. */
function lp_rows(?PDO $db, string $sql, array $args = []): array
{
    if (!$db instanceof PDO) { return []; }
    try {
        $st = $db->prepare($sql);
        $st->execute($args);
        return $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
    } catch (Throwable $x) {
        return [];
    }
}

/** Tek sayi dondurur; erisilemezse `null` (ekranda "—" cizilir, 0 DEGIL —
 *  "sifir oyuncu" ile "bilinmiyor" ayni sey degil). */
function lp_num(?PDO $db, string $sql, array $args = []): ?int
{
    $r = lp_rows($db, $sql, $args);
    return $r ? (int) ($r[0]['v'] ?? 0) : null;
}

/**
 * Managed accounts that are sleeping/retired must disappear from the public
 * current-online number immediately. Real players keep the normal 15-minute
 * poll window, and installations without the optional table keep working.
 */
function lp_managed_online_filter(?PDO $db, string $playerAlias): string
{
    if (!$db instanceof PDO) { return ''; }
    static $available = [];
    $key = spl_object_id($db);
    if (!array_key_exists($key, $available)) {
        try {
            $db->query('SELECT 1 FROM sf_autoplayer_accounts LIMIT 1');
            $available[$key] = true;
        } catch (Throwable $x) {
            $available[$key] = false;
        }
    }
    if (!$available[$key]) { return ''; }
    $alias = rtrim($playerAlias, '.');
    if (!preg_match('/^[a-z][a-z0-9_]*$/i', $alias)) { return ''; }
    return " AND NOT EXISTS (SELECT 1 FROM sf_autoplayer_accounts ap"
        . " WHERE ap.player_id={$alias}.ID AND ap.state<>'active')";
}

$now = time();

/* ── "NEW" rozeti: sunucu acilisindan sonraki BIR HAFTA ─────────────────────
   Kullanici istegi: rozet kendiliginden kalksin, elle silmeye gerek kalmasin.
   Kaynak `$sites[...]['opened']` (YYYY-MM-DD). Tarih yoksa rozet HIC cizilmez —
   "bilmiyorum"u "yeni" diye gostermek yanlis olurdu. */
const LP_NEW_DAYS = 7;
function lp_is_new(array $s, int $now): bool
{
    $t = strtotime((string) ($s['opened'] ?? ''));
    return $t !== false && $t > 0 && ($now - $t) < LP_NEW_DAYS * 86400 && $t <= $now;
}

/* ── Her sunucunun verisi ───────────────────────────────────────────────────
   ⚠️ BU SUNUCUNUN baglantisi ZATEN ACIK (`settings.php` kurdu). Tekrar
   acmiyoruz. Yalnizca DIGER sunucular (s2, s3...) icin `$s['db']` varsa ayri
   baglanti kurulur; erisilemezse o sunucunun sekmesi "—" gosterir, sayfa yasar.

   ★ Siralamalar da SUNUCU BASINA cekiliyor (yeni): sekmeler sunucu degistirince
     yeni istek atmasin diye hepsi tek seferde sunucu tarafinda cizilir. */
$sharedDb  = ($GLOBALS['db'] ?? null) instanceof PDO ? $GLOBALS['db'] : null;
$primaryDb = null;
$contribOk = is_file(__DIR__ . '/sf/contributions.php');
if ($contribOk) { require_once __DIR__ . '/sf/contributions.php'; }

$srv = [];
$i   = 0;
foreach ($sites as $key => $s) {
    $i++;
    $cfg = (array) ($s['db'] ?? []);
    $db  = $cfg ? lp_db($cfg) : $sharedDb;
    if ($primaryDb === null && $db instanceof PDO) { $primaryDb = $db; }

    $srv[$key] = [
        'key'      => (string) $key,
        'label'    => (string) ($s['label'] ?? strtoupper((string) $key)),
        'note'     => (string) ($s['note'] ?? ''),
        'url'      => trim((string) ($s['url'] ?? '')),
        'up'       => $db instanceof PDO,
        'new'      => lp_is_new((array) $s, $now),
        /* Kart gorseli: `res/landing/server-N.webp`. Alti sunucudan fazlasi
           olursa bastan doner — bos kart gostermektense tekrar daha iyi. */
        'art'      => '/res/landing/server-' . ((($i - 1) % 6) + 1) . '.webp',
        'online'   => lp_num($db, "SELECT COUNT(*) AS v FROM players p WHERE " . lp_rank_filter('p')
            . " AND p.poll > :t" . lp_managed_online_filter($db, 'p'), [':t' => $now - 900]),
        'accounts' => lp_num($db, "SELECT COUNT(*) AS v FROM players WHERE " . lp_rank_filter('')),
        'players'  => lp_rows($db, "SELECT p.name, p.lvl, p.honor, p.class, g.name AS gname
            FROM players p LEFT JOIN guilds g ON g.ID = p.guild
            WHERE " . lp_rank_filter('p') . "
            ORDER BY p.honor DESC, p.lvl DESC LIMIT 10"),
        'guilds'   => lp_rows($db, "SELECT g.name, g.honor, (SELECT COUNT(*) FROM players m WHERE m.guild = g.ID) AS members
            FROM guilds g ORDER BY g.honor DESC LIMIT 10"),
        /* Bagis siralamasi: yalniz GERCEKTEN odenmis siparisler.
           ⚠️ Sorgu BURADA YAZILMAZ: hediye karti (Rewarble) odemeleri
              `shop_orders`'ta granted_at = 0 kalir, teslimi yetkili yapar.
              Yalniz o tabloya bakan eski sorgu, kod onaylanmis oyuncuyu
              Supporters'ta HIC gostermiyordu. Tek kaynak `sf/contributions.php`. */
        'donors'   => ($contribOk && $db instanceof PDO)
            ? sf_contrib_top($db, 10, lp_rank_filter('p')) : [],
    ];
}
if ($primaryDb === null) { $primaryDb = $sharedDb; }

/* ── SOURCE FILES SALE ─────────────────────────────────────────────────────
   Landing yalniz urunu tanitir. Iletisim ve odeme alanlari bu sayfada DEGIL;
   buton Server 1'e bagli ayri payment/pay.php akisini acar. */
$sourceSaleEnabled = !empty($GLOBALS['sourceFilesSaleEnabled']);
$sourcePriceCents = max(0, (int) ($GLOBALS['sourceFilesPriceCents'] ?? 35000));
$sourceCurrency = strtoupper((string) ($GLOBALS['sourceFilesCurrency'] ?? 'EUR'));
if (!$srv) {
    /* Hic sunucu tanimli degilse bile sayfa cizilsin — bos ekran yerine
       bu sunucunun kendi sayilari. */
    $srv['s1'] = ['key' => 's1', 'label' => 'Server1', 'note' => '', 'url' => '',
        'up' => $primaryDb instanceof PDO, 'new' => false, 'art' => '/res/landing/server-1.webp',
        'online' => null, 'accounts' => null,
        'players' => [], 'guilds' => [], 'donors' => []];
}

$first    = reset($srv);
$firstKey = (string) $first['key'];
$multi    = count($srv) > 1;

/* ★★★ TEK PLAY  (kullanici karari 2026-08-17, D-248) ────────────────────────
   ⛔ ONCEKI HAL (D-240): iki ve uzeri sunucuda hero'daki PLAY KALKIYOR, oyuncu
      her sunucunun KARTINDAN giriyordu. Kullanici bunu degistirdi:
      *"Tek PLAY olacak. Her server kendi databasesini kullanacak."*

   ★ NEDEN DAHA IYI — olculdu:
     · Oyunun KENDI dunya secimi zaten var (`allow_world_selection` config'de
       `true`, istemcide `WorldSelectScreen`/`SetCurrentServerDomain` mevcut).
       Karakter olusturulurken dunya seciliyor ⇒ bizim ayri bir ekrana
       ihtiyacimiz YOK.
     · Dunya secimi istemcinin ISTEK HOST'unu degistiriyor
       (`SetCurrentServerDomain`) ⇒ `req.php` sN'e gider ⇒ her sunucu KENDI
       veritabanini kullanir (DB secimi HTTP_HOST'tan, D-240).
     · ★ ONBELLEK: tek alan adindan girilince 73,7 MB'lik wasm **bir kez** iner
       ve alti dunya onu paylasir. Alt alan adi basina PLAY ile her dunya kendi
       onbellegini kurar — ayni dosya 6 kez inebilir. (Build dosyalarina
       `immutable` verildi, D-247 — kazanc ancak tek origin ile gercek olur.)

   ⚠️ PLAY ANA ALAN ADINA gider, `sN.`ye DEGIL. Hedef `$clientWeb`in tabanindan
      turer (`s1.roadpvp.online` → `roadpvp.online`), boylece alan adi degisirse
      burasi kendiliginden uyar ve ad ikinci kez yazilmaz.
   ⚠️ Alt alan adlari CALISMAYA DEVAM EDER: dogrudan girmek isteyen ve APK icin
      gerekli (APK dunya secimini kendi listesinden yapiyor). */
$sfBase   = (string) preg_replace('/^s\d+\./', '', (string) ($GLOBALS['clientWeb'] ?? ''));
$heroPlay = $sfBase !== '' ? 'https://' . $sfBase . '/?play=1' : (string) $first['url'];
/* Yerelde `$clientWeb` = `localhost` → `https://localhost/?play=1` olurdu ama
   yerel Apache'de sertifika yok; yerel override `$sites['s1']['url']`i `/?play=1`
   yapiyor, onu kullan. Kosul: taban bir NOKTA icermiyorsa yerel sayilir. */
if (!str_contains($sfBase, '.')) {
    $heroPlay = (string) ($first['url'] ?: '/?play=1');
}

/** Sayiyi ekrana yaz; bilinmiyorsa (DB kapali) "—". */
$n = static fn(?int $v): string => $v === null ? '—' : number_format($v);

/* ── HONOUR MIKRO-BARI ──────────────────────────────────────────────────────
   Sayilar `tabular-nums` ile hizali ama BUYUKLUK farki okunmuyor: 1.240.000
   ile 980.000 goz icin ayni uzunlukta. 2 px'lik bir bar farki BAKMADAN
   gosteriyor. Olcek O TABLONUN kendi en yuksegine gore — sunucular arasi
   karsilastirma degil, listenin ic dagilimi.
   ⚠️ Sifir honour'da bar HIC cizilmez (0%); sifir olmayan en kucuk deger ise
      en az %4 alir, yoksa gorunmez bir cizgi olurdu. */
$lpBar = static function (array $satirlar, string $alan): array {
    $en = 0;
    foreach ($satirlar as $r) { $en = max($en, (int) ($r[$alan] ?? 0)); }
    $out = [];
    foreach ($satirlar as $k => $r) {
        $v = max(0, (int) ($r[$alan] ?? 0));
        $out[$k] = ($en > 0 && $v > 0) ? max(4, (int) round($v / $en * 100)) : 0;
    }
    return $out;
};

/* Indirme ikonu — tek yerde tanimli, iki dugmede kullaniliyor.
   ⚠️ ONCEDEN `⬇` KARAKTERIYDI: Windows'ta bu kod noktasi EMOJI olarak
      cizilir (mavi kutu icinde beyaz ok) — temanin altin/serif dilinin
      ortasinda tek basina duran bir emoji, sayfayi ucuz gosteriyordu.
      Inline SVG `currentColor` kullanir, hover'da yaziyla birlikte doner. */
$dlIcon = '<svg class="dlicon" viewBox="0 0 12 12" fill="none" stroke="currentColor"'
        . ' stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round"'
        . ' aria-hidden="true"><path d="M6 1.2v6M3.4 4.9 6 7.5l2.6-2.6M1.7 10.4h8.6"/></svg>';

/* Sira `sf/account.php:getDollCompanionClass()` ile AYNI (1..9).
   ⚠️ Sinif SERIDI kaldirildi (kullanici istegi) ama bu tablo DURUYOR:
      siralamada oyuncunun sinif adini yazmak icin hala gerekli. */
$classNames = [1 => 'Warrior', 2 => 'Mage', 3 => 'Scout', 4 => 'Assassin', 5 => 'Battle Mage',
               6 => 'Berserker', 7 => 'Demon Hunter', 8 => 'Druid', 9 => 'Bard'];

$cssVer = @filemtime(__DIR__ . '/res/ui/gameframe.css') ?: 1;

/* Marka: "RoadPVP.ONLINE - Private Server" → buyuk ad + kucuk etiket.
   Ayrac yoksa ad oldugu gibi kullanilir. */
$brandName = $brandFull;
$brandTag  = '';
if (preg_match('/^(.*?)\s*[-–—|]\s*(.+)$/u', $brandFull, $bm)) {
    $brandName = trim($bm[1]);
    $brandTag  = trim($bm[2]);
}
/* Iki renkli marka: uzanti (".ONLINE") AYRI renkte. Nokta yoksa tek parca kalir. */
$brandDot = '';
if (preg_match('/^(.+)(\.[A-Za-z]{2,})$/u', $brandName, $dm)) {
    $brandName = $dm[1];
    $brandDot  = $dm[2];
}
?>
<?php
/* ══════════════════════════════════════════════════════════════════════════
   SUNUM KATMANI — "KOLEKSIYON" (kart seti yonu)
   MotionSites kaynaklari: 3D Collectible Hero (ms-000005) · [Superdesign]
   Coverflow, dark aurora (ms-000730) · Card Swap (ms-000702) · Spotlight
   Card (ms-000590).
   ★ TEMA YENILEME 2026-09-27 (kullanici secimi: "Koleksiyon Kartlari", "Private Server"
     etiketi kaldirildi). Onceki sunumun yedegi: ~/backups/landing-2026-09-27/landing.php
     (public_html DISINDA). Yazi tipleri kendi sunucumuzda: /res/landing/fonts/ (D-18).
   ⚠️ Veri katmani (landing.php 1–305) DEGISMEDI. Asagidakiler yalniz
      gorunum yardimcilari: dunya renkleri, etiket bolme, baslangic karti.
   ══════════════════════════════════════════════════════════════════════════ */
/* Her dunyanin rengi KENDI GORSELINDEN alindi (server-N.webp): mavi kale,
   turkuaz sehir, cehennem, buz, orman, mor bosluk. Alti sunucudan fazlasi
   olursa renkler de gorsellerle ayni sirada doner. */
$clHues  = ['#4d7fe6', '#23b9ab', '#e5642f', '#98c9f0', '#47c271', '#a468f4'];
$clWorld = static function (string $label): array {
    return preg_match('/^(.*?)\s*(\d+)$/u', $label, $m) && trim($m[1]) !== ''
        ? [trim($m[1]), $m[2]] : [$label, ''];
};
/* Acilista one cikan kart: SU AN en kalabalik dunya (esitlikte hesap sayisi).
   Oyuncunun "nerede hareket var" sorusunun cevabi ilk bakista gorunsun. */
$clActive = (string) $firstKey;
$clBest   = -1;
foreach ($srv as $k => $s) {
    if (!$s['up']) { continue; }
    $clScore = (int) ($s['online'] ?? 0) * 1000000 + (int) ($s['accounts'] ?? 0);
    if ($clScore > $clBest) { $clBest = $clScore; $clActive = (string) $k; }
}
$clKeys  = array_map('strval', array_keys($srv));
$clTotal = count($srv);
$clHueOf = static function (string $key) use ($clKeys, $clHues): string {
    $i = array_search($key, $clKeys, true);
    return $clHues[((int) $i) % count($clHues)];
};
$clCls = static function (int $ci, int $px = 22) use ($classNames, $e): string {
    return isset($classNames[$ci])
        ? '<img class="cls" src="/res/landing/class/' . $ci . '.webp" alt="' . $e($classNames[$ci]) . '" title="'
          . $e($classNames[$ci]) . '" width="' . $px . '" height="' . $px . '" loading="lazy" decoding="async">'
        : '';
};
$clIcoDl = '<svg viewBox="0 0 16 16" aria-hidden="true" fill="none" stroke="currentColor" stroke-width="1.6"'
         . ' stroke-linecap="round" stroke-linejoin="round"><path d="M8 2.2v8M4.6 7.2 8 10.6l3.4-3.4M2.6 13.6h10.8"/></svg>';
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
<title><?= $e($brandFull) ?></title>
<meta name="description" content="A free fantasy RPG private server. Level at your own pace, build your guild and climb the Hellevator.">
<meta name="theme-color" content="#0a0911">
<link rel="icon" href="/favicon.ico">
<link rel="preload" as="font" type="font/woff2" href="/res/landing/fonts/almendra/almendra-normal-700-latin.woff2" crossorigin>
<link rel="stylesheet" href="/res/landing/fonts/collection.css">
<script>document.documentElement.classList.add('js')</script>
<style>
:root{
  --ink:#0a0911;--ink-2:#12101b;--ink-3:#1b1826;
  --txt:#f3effa;--txt-2:#bdb6cc;--txt-3:#8e879d;
  --gold-1:#f6e2a4;--gold-2:#d4ab5e;--gold-3:#8a642a;--gold-4:#4c3717;
  --line:rgba(243,239,250,.1);
  --ease:cubic-bezier(.4,0,.2,1);
  --glide:cubic-bezier(.22,.61,.36,1);
  --title:"Almendra","Palatino Linotype","Book Antiqua",Georgia,serif;
  --ui:"Rubik",system-ui,-apple-system,"Segoe UI",sans-serif;
  --grain:url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' width='120' height='120'%3E%3Cfilter id='g'%3E%3CfeTurbulence type='fractalNoise' baseFrequency='.8' numOctaves='3' stitchTiles='stitch'/%3E%3CfeColorMatrix values='0 0 0 0 .5 0 0 0 0 .5 0 0 0 0 .5 0 0 0 1 0'/%3E%3C/filter%3E%3Crect width='100%25' height='100%25' filter='url(%23g)'/%3E%3C/svg%3E");
  --metal:linear-gradient(140deg,var(--gold-1) 0%,var(--gold-2) 18%,var(--gold-3) 44%,var(--gold-2) 66%,var(--gold-1) 80%,var(--gold-3) 100%);
}
*,*::before,*::after{box-sizing:border-box}
html{background:var(--ink);color:var(--txt);overflow-x:clip;scroll-behavior:smooth;
  scrollbar-color:#3a3350 var(--ink);-webkit-text-size-adjust:100%;text-size-adjust:100%}
body{margin:0;font:400 16px/1.6 var(--ui);-webkit-font-smoothing:antialiased;caret-color:var(--hue)}
::selection{background:var(--hue,#a468f4);color:#0a0911}
::-webkit-scrollbar{width:11px;height:11px}
::-webkit-scrollbar-track{background:var(--ink)}
::-webkit-scrollbar-thumb{background:#3a3350;border:3px solid var(--ink);border-radius:11px}
a{color:inherit;text-underline-offset:.22em}
:focus-visible{outline:2px solid var(--gold-1);outline-offset:4px}
img{display:block;max-width:100%}
h1,h2,h3,h4,p,ol,ul,dl,dd,figure{margin:0;padding:0}
button{font:inherit;color:inherit}
.sr{position:absolute;width:1px;height:1px;overflow:hidden;clip:rect(0 0 0 0);white-space:nowrap}
.wrap{max-width:1360px;margin:0 auto;padding:0 clamp(16px,3.4vw,48px)}

/* ══ VITRIN (hero) ═══════════════════════════════════════════════════════
   Arka plan = one cikan kartin KENDI gorseli, bulaniklastirilmis. Kart
   degisince sahnenin isigi da degisir (TOONHUB'daki renk gecisi). */
.showcase{position:relative;min-height:100svh;display:grid;align-items:center;overflow:hidden;isolation:isolate;
  padding:clamp(88px,11svh,120px) 0 clamp(40px,6svh,70px)}
.ambient{position:absolute;inset:0;z-index:-2;pointer-events:none}
.amb{position:absolute;inset:-12%;background:center/cover no-repeat;opacity:0;
  filter:blur(46px) saturate(1.4) brightness(.8);transform:scale(1.05);transition:opacity 1.1s var(--ease)}
.amb.on{opacity:1}
.ambient::after{content:"";position:absolute;inset:0;background:
  radial-gradient(62% 72% at 68% 50%,transparent,rgba(10,9,17,.45) 72%),
  linear-gradient(90deg,rgba(10,9,17,.72),rgba(10,9,17,.18) 46%,transparent),
  linear-gradient(180deg,rgba(10,9,17,.3),transparent 34%,rgba(10,9,17,.7) 84%,var(--ink))}
.grain{position:absolute;inset:0;z-index:-1;pointer-events:none;opacity:.06;
  background:url("data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' width='160' height='160'%3E%3Cfilter id='n'%3E%3CfeTurbulence type='fractalNoise' baseFrequency='.9' numOctaves='4' stitchTiles='stitch'/%3E%3C/filter%3E%3Crect width='100%25' height='100%25' filter='url(%23n)' opacity='.9'/%3E%3C/svg%3E")}

.topline{position:absolute;top:0;left:0;right:0;z-index:5}
.topline .wrap{display:flex;align-items:center;justify-content:space-between;gap:16px;height:72px}
.mark{text-decoration:none;font:700 21px/1 var(--title);letter-spacing:.01em}
.mark span{margin-left:.08em;font:600 .64em/1 var(--ui);letter-spacing:.14em;color:var(--gold-2)}
.jump{display:flex;gap:6px}
.jump a{padding:10px 14px;border-radius:999px;font:500 13px/1 var(--ui);letter-spacing:.06em;color:var(--txt-2);text-decoration:none;transition:color .25s,background .25s}
.jump a:hover{color:var(--txt);background:rgba(243,239,250,.07)}

.stagegrid{display:grid;grid-template-columns:minmax(0,5fr) minmax(0,7fr);align-items:center;gap:clamp(24px,4vw,64px)}
.pitch{position:relative;z-index:3;max-width:560px}
.brand{font:700 clamp(52px,6.4vw,96px)/.92 var(--title);letter-spacing:-.01em;text-shadow:0 4px 40px rgba(0,0,0,.5)}
.brand .ext{display:block;margin-top:.14em;font:600 .34em/1 var(--ui);letter-spacing:.34em;color:var(--gold-2);text-shadow:none}
/* "Private Server" etiketi kaldirildi (kullanici karari 2026-09-27); marka alti dogrudan tanitim cumlesi. */
.log{margin-top:26px;max-width:46ch;color:var(--txt-2);font-size:17px;line-height:1.65}
.actions{display:flex;flex-wrap:wrap;align-items:center;gap:12px;margin-top:32px}
.play{position:relative;overflow:hidden;display:inline-flex;align-items:center;gap:14px;height:62px;padding:0 34px 0 26px;border-radius:14px;
  background:var(--metal);background-size:200% 100%;color:#1d1406;text-decoration:none;
  font:800 18px/1 var(--ui);letter-spacing:.2em;text-transform:uppercase;
  box-shadow:0 1px 0 rgba(255,255,255,.55) inset,0 -2px 0 rgba(0,0,0,.25) inset,0 18px 36px -16px rgba(0,0,0,.85),0 4px 12px rgba(0,0,0,.4);
  transition:background-position .8s var(--glide),transform .3s var(--glide),box-shadow .3s var(--glide)}
.play svg{width:18px;height:18px}
.play span{margin-right:-.2em}
.play:hover{background-position:100% 0;transform:translateY(-2px);box-shadow:0 1px 0 rgba(255,255,255,.55) inset,0 -2px 0 rgba(0,0,0,.25) inset,0 26px 44px -16px rgba(0,0,0,.9),0 4px 12px rgba(0,0,0,.4)}
.play:active{transform:translateY(0)}
.dlbtn{display:inline-flex;align-items:center;gap:10px;height:62px;padding:0 20px;border-radius:14px;text-decoration:none;
  border:1px solid rgba(243,239,250,.16);background:rgba(10,9,17,.35);color:var(--txt);font:500 15px/1 var(--ui);letter-spacing:.04em;
  transition:border-color .25s,background .25s}
.dlbtn svg{width:16px;height:16px;color:var(--gold-2)}
a.dlbtn:hover{border-color:rgba(246,226,164,.55);background:rgba(246,226,164,.07)}
.dlbtn.soon{opacity:.5;cursor:not-allowed}
.dlbtn small{font-size:12px;color:var(--txt-3)}
.alt{margin-top:22px;font-size:14px;color:var(--txt-3)}
.alt a{color:var(--txt-2);text-decoration:underline;text-decoration-color:rgba(212,171,94,.5);transition:color .25s}
.alt a:hover{color:var(--gold-1)}

/* ── Koleksiyon rafi: coverflow ─────────────────────────────────────────── */
.table{position:relative;min-width:0}
.table::before{content:"";position:absolute;left:50%;top:44%;z-index:0;width:115%;aspect-ratio:1;translate:-50% -50%;pointer-events:none;
  background:radial-gradient(circle,color-mix(in srgb,var(--hue) 30%,transparent),transparent 60%);transition:background .9s var(--ease)}
.deck{--cw:clamp(236px,21vw,318px);position:relative;z-index:1;height:calc(var(--cw) * 1.4 + 70px);perspective:1600px;outline:none}
.deck:focus-visible{outline:2px dashed rgba(246,226,164,.5);outline-offset:8px;border-radius:24px}
.card{--hue:#a468f4;--rx:0deg;--ry:0deg;--fx:50%;--fy:50%;--gx:50%;--gy:30%;
  position:absolute;left:50%;top:50%;width:var(--cw);aspect-ratio:5/7;margin:calc(var(--cw) * -.7) 0 0 calc(var(--cw) * -.5);
  transform-style:preserve-3d;transition:transform .7s var(--glide),opacity .7s var(--glide),filter .7s var(--glide);cursor:pointer}
.card-in{position:absolute;inset:0;border-radius:16px;padding:9px;background:var(--metal);
  transform:rotateX(var(--ry)) rotateY(var(--rx));transition:transform .5s var(--glide);
  box-shadow:0 1px 0 rgba(255,255,255,.5) inset,0 0 0 1px rgba(0,0,0,.55),0 40px 70px -26px rgba(0,0,0,.9)}
/* Altin cercevede ince metal greni: duz gradyan degil, dokulu metal. Yalniz cerceve halkasinda gorunur
   (ic govde ustunu ortuyor). */
.card-in::before,.champ::before,.relic-card::before{content:"";position:absolute;inset:0;border-radius:inherit;pointer-events:none;
  background:var(--grain);background-size:120px 120px;mix-blend-mode:overlay;opacity:.95}
.card.is-active .card-in{animation:float 6s ease-in-out infinite}
.card.is-tilting .card-in{animation:none;transition:transform .12s linear}
@keyframes float{50%{translate:0 -7px}}
.body{position:relative;height:100%;border-radius:10px;overflow:hidden;display:flex;flex-direction:column;
  background:radial-gradient(120% 60% at 50% 0%,color-mix(in srgb,var(--hue) 26%,transparent),transparent 62%),linear-gradient(180deg,#191625,#100e17);
  box-shadow:0 0 0 1px color-mix(in srgb,var(--hue) 55%,#000) inset}
.c-top{display:flex;align-items:center;justify-content:space-between;gap:8px;padding:12px 14px 10px}
.c-name{font:700 clamp(21px,1.8vw,25px)/1 var(--title);color:var(--txt)}
.c-name b{color:var(--hue);font-weight:700;filter:brightness(1.25)}
.gem{flex:0 0 auto;width:15px;height:15px;rotate:45deg;border-radius:3px;
  background:linear-gradient(135deg,#fff 0%,var(--hue) 38%,color-mix(in srgb,var(--hue) 60%,#000) 100%);
  box-shadow:0 0 0 2px rgba(0,0,0,.5),0 1px 3px rgba(0,0,0,.6)}
.c-art{position:relative;margin:0 10px;aspect-ratio:4/3.05;border-radius:6px;overflow:hidden;box-shadow:0 0 0 1px rgba(0,0,0,.7),0 8px 18px -6px rgba(0,0,0,.8)}
.c-art img{width:100%;height:100%;object-fit:cover;object-position:50% 40%;transition:scale 1s var(--glide)}
.card.is-active:hover .c-art img{scale:1.06}
.c-stats{display:grid;grid-template-columns:1fr 1fr;gap:8px;margin:12px 12px 0;padding:10px 4px;border-top:1px solid var(--line);border-bottom:1px solid var(--line)}
.c-stats div{display:grid;gap:4px;justify-items:center}
.c-stats div + div{border-left:1px solid var(--line)}
.c-stats dt{font:500 10px/1 var(--ui);letter-spacing:.2em;text-transform:uppercase;color:var(--txt-3)}
.c-stats dd{display:inline-flex;align-items:center;gap:7px;font:700 clamp(22px,2vw,28px)/1 var(--ui);font-variant-numeric:tabular-nums;color:var(--txt)}
.live{flex:0 0 auto;width:8px;height:8px;border-radius:50%;background:#58e08f;animation:live 2.4s var(--ease) infinite}
@keyframes live{0%{box-shadow:0 0 0 0 rgba(88,224,143,.6)}70%{box-shadow:0 0 0 8px rgba(88,224,143,0)}100%{box-shadow:0 0 0 0 rgba(88,224,143,0)}}
.c-foot{margin-top:auto;display:flex;align-items:center;justify-content:space-between;gap:8px;padding:10px 14px 12px;
  font:500 10px/1 var(--ui);letter-spacing:.2em;text-transform:uppercase;color:var(--txt-3)}
.stamp{padding:5px 9px;border-radius:999px;background:var(--hue);color:#0a0911;font-weight:700;letter-spacing:.16em}
.card.is-down .c-art img{filter:grayscale(1) brightness(.55)}
.card.is-down .live{background:#77727f;animation:none}
.card.is-down .c-note{color:var(--txt-2)}
.foil,.glare{position:absolute;inset:0;border-radius:16px;pointer-events:none;opacity:0;transition:opacity .5s var(--ease);
  transform:rotateX(var(--ry)) rotateY(var(--rx))}
.foil{mix-blend-mode:color-dodge;background:
  linear-gradient(115deg,transparent 18%,rgba(255,214,140,.5) 32%,rgba(120,232,255,.42) 43%,rgba(214,150,255,.44) 54%,rgba(255,214,140,.3) 64%,transparent 78%);
  background-size:260% 260%;background-position:var(--fx) var(--fy)}
.glare{mix-blend-mode:overlay;background:radial-gradient(circle at var(--gx) var(--gy),rgba(255,255,255,.55),transparent 46%)}
.card.is-active .foil{opacity:.42}
.card.is-active .glare{opacity:.7}
.card.is-tilting .foil,.card.is-tilting .glare{transition:none}
.ctl{position:relative;z-index:2;display:flex;align-items:center;justify-content:center;gap:18px;margin-top:6px}
.nav{display:grid;place-items:center;width:52px;height:52px;border-radius:50%;cursor:pointer;
  border:1px solid rgba(243,239,250,.22);background:rgba(10,9,17,.5);transition:transform .2s var(--glide),background .2s,border-color .2s}
.nav:hover{transform:scale(1.08);background:rgba(243,239,250,.1);border-color:rgba(246,226,164,.6)}
.nav svg{width:20px;height:20px}
.dots{display:flex;gap:8px}
.dots button{width:10px;height:10px;padding:0;border:0;border-radius:999px;cursor:pointer;background:rgba(243,239,250,.25);
  transition:background .5s var(--glide)}
.dots button[aria-current="true"]{width:34px;background:var(--hue)}
html:not(.js) .ctl{display:none}
/* JS yoksa raf yatay kaydirilan duz bir sira olur. */
html:not(.js) .deck{display:flex;gap:18px;height:auto;overflow-x:auto;padding:10px 4px 20px;scroll-snap-type:x mandatory;perspective:none}
html:not(.js) .card{position:relative;left:auto;top:auto;margin:0;flex:0 0 var(--cw);scroll-snap-align:center}

/* ══ BOLUMLER ═════════════════════════════════════════════════════════════ */
.sec{position:relative;padding:clamp(80px,10vw,140px) 0}
.sec-h{max-width:720px;margin:0 auto clamp(34px,5vw,56px);text-align:center}
.sec-h h2{font:700 clamp(40px,5.4vw,72px)/1 var(--title);text-wrap:balance}
.sec-h p{max-width:54ch;margin:16px auto 0;color:var(--txt-2);font-size:17px;text-wrap:balance}
html.js .rv{opacity:0;translate:0 22px;transition:opacity .8s var(--glide),translate .8s var(--glide);transition-delay:var(--d,0s)}
html.js .rv.in{opacity:1;translate:0 0}

.hall{background:radial-gradient(60% 32% at 50% 24%,color-mix(in srgb,var(--hue) 12%,transparent),transparent 74%),var(--ink);
  transition:background .9s var(--ease)}
.tabin{position:absolute;opacity:0;width:1px;height:1px;pointer-events:none}
.chips{display:flex;flex-wrap:wrap;justify-content:center;gap:10px;margin:0 auto clamp(40px,5vw,64px)}
.chips label{--hue:#a468f4;display:inline-flex;align-items:center;gap:10px;height:44px;padding:0 18px 0 14px;border-radius:12px;cursor:pointer;
  border:1px solid var(--line);background:var(--ink-2);font:500 14px/1 var(--ui);letter-spacing:.04em;color:var(--txt-2);
  transition:border-color .25s,color .25s,background .25s,transform .25s var(--glide)}
.chips label:hover{color:var(--txt);border-color:rgba(243,239,250,.26);transform:translateY(-2px)}
.chips .gem{width:11px;height:11px;box-shadow:0 0 0 2px rgba(0,0,0,.5)}
.chips .tnew{padding:3px 7px;border-radius:999px;background:var(--hue);color:#0a0911;font-size:10px;font-weight:700;letter-spacing:.12em;text-transform:uppercase}
.pane{display:none}
<?php foreach ($clKeys as $k): $kk = $e($k); ?>
#tab-<?= $kk ?>:checked ~ .panes .pane-<?= $kk ?>{display:block;animation:pane .6s var(--glide)}
#tab-<?= $kk ?>:checked ~ .chips label[for="tab-<?= $kk ?>"]{color:var(--txt);border-color:color-mix(in srgb,var(--hue) 70%,#fff);
  background:color-mix(in srgb,var(--hue) 18%,var(--ink-2));box-shadow:0 10px 24px -14px rgba(0,0,0,.9)}
#tab-<?= $kk ?>:focus-visible ~ .chips label[for="tab-<?= $kk ?>"]{outline:2px solid var(--gold-1);outline-offset:3px}
<?php endforeach; ?>
@keyframes pane{from{opacity:0;translate:0 14px}to{opacity:1;translate:0 0}}
.pane-h{text-align:center;font:700 clamp(26px,3vw,36px)/1.1 var(--title);margin-bottom:clamp(30px,4vw,48px)}
.pane-h b{color:var(--hue);font-weight:700;filter:brightness(1.2)}

/* Sampiyonlar: elde tutulan uc kart — 2 solda, 1 ortada yukarida, 3 sagda. */
.hand{display:flex;justify-content:center;align-items:flex-end;gap:clamp(8px,2vw,26px);margin:0 auto clamp(56px,7vw,90px);padding-top:26px}
.champ{--m1:var(--gold-1);--m2:var(--gold-2);--m3:var(--gold-3);position:relative;width:clamp(200px,18vw,250px);aspect-ratio:5/7;
  border-radius:16px;padding:8px;background:linear-gradient(140deg,var(--m1),var(--m2) 22%,var(--m3) 48%,var(--m2) 70%,var(--m1) 84%,var(--m3));
  box-shadow:0 1px 0 rgba(255,255,255,.45) inset,0 30px 60px -24px rgba(0,0,0,.9);transition:transform .6s var(--glide),rotate .6s var(--glide),translate .6s var(--glide)}
.champ.r1{order:2;translate:0 -18px;z-index:2}
.champ.r2{order:1;rotate:-6deg;--m1:#f4f6f9;--m2:#b9c2cd;--m3:#5f6874}
.champ.r3{order:3;rotate:6deg;--m1:#f6c7a0;--m2:#c07c49;--m3:#6a3d1d}
.champ:hover{rotate:0deg;translate:0 -26px;z-index:3}
html.js .hand:not(.in) .champ{translate:0 40px;rotate:0deg;opacity:0}
html.js .hand .champ{transition:transform .6s var(--glide),rotate .9s var(--glide),translate .9s var(--glide),opacity .6s var(--glide)}
html.js .hand.in .champ.r2{transition-delay:.1s}
html.js .hand.in .champ.r3{transition-delay:.2s}
.champ-in{position:relative;height:100%;border-radius:10px;overflow:hidden;display:flex;flex-direction:column;align-items:center;text-align:center;
  padding:18px 14px 14px;background:radial-gradient(90% 55% at 50% 30%,color-mix(in srgb,var(--hue) 22%,transparent),transparent 70%),linear-gradient(180deg,#1a1726,#0f0d16)}
.champ-in::before{content:"";position:absolute;inset:auto 0 0;height:60%;background:url("/res/landing/crest-players.webp") 50% 110%/80% no-repeat;opacity:.07}
.medal{display:grid;place-items:center;width:40px;height:40px;border-radius:50%;background:linear-gradient(140deg,var(--m1),var(--m3));
  color:#16100a;font:800 18px/1 var(--ui);box-shadow:0 0 0 3px rgba(0,0,0,.45),0 6px 14px rgba(0,0,0,.6)}
.socket{display:grid;place-items:center;width:84px;height:84px;margin-top:14px;border-radius:50%;
  background:radial-gradient(circle,color-mix(in srgb,var(--hue) 30%,#0b0a10),#0b0a10 70%);box-shadow:0 0 0 1px rgba(243,239,250,.12),0 6px 14px -6px rgba(0,0,0,.8)}
.socket .cls{width:48px;height:48px;filter:drop-shadow(0 2px 4px rgba(0,0,0,.8))}
.champ-name{margin-top:14px;font:700 clamp(20px,1.8vw,25px)/1.05 var(--title);overflow-wrap:anywhere}
.champ-sub{margin-top:6px;font-size:13px;color:var(--txt-3)}
.champ-stats{position:relative;margin-top:auto;width:100%;display:grid;grid-template-columns:1fr 1fr;padding-top:10px;border-top:1px solid var(--line)}
.champ-stats div{display:grid;gap:4px}
.champ-stats div + div{border-left:1px solid var(--line)}
.champ-stats dt{font:500 9.5px/1 var(--ui);letter-spacing:.2em;text-transform:uppercase;color:var(--txt-3)}
.champ-stats dd{font:700 17px/1 var(--ui);font-variant-numeric:tabular-nums}
.champ.r1 .champ-stats dd:last-child{color:var(--gold-1)}
/* Yalniz 1. kartta folyo parlamasi — digerleri sade kalsin, sira okunsun. */
.champ.r1::after{content:"";position:absolute;inset:0;border-radius:16px;pointer-events:none;mix-blend-mode:color-dodge;opacity:.35;
  background:linear-gradient(115deg,transparent 25%,rgba(255,214,140,.55) 40%,rgba(120,232,255,.4) 50%,rgba(214,150,255,.4) 58%,transparent 72%);
  background-size:250% 250%;animation:foil 6s linear infinite}
@keyframes foil{from{background-position:120% 0}to{background-position:-120% 0}}

.lists{display:grid;grid-template-columns:minmax(0,5fr) minmax(0,4fr) minmax(0,3fr);gap:clamp(14px,1.8vw,24px);align-items:start}
.panel{min-width:0;overflow-x:auto;border-radius:18px;padding:20px 18px 18px;background:linear-gradient(180deg,var(--ink-3),var(--ink-2));
  box-shadow:0 0 0 1px var(--line) inset,0 24px 50px -30px rgba(0,0,0,.9)}
.panel-h{display:flex;align-items:center;gap:12px;margin-bottom:12px}
.panel-h img{width:46px;height:46px;flex:0 0 auto;filter:drop-shadow(0 4px 10px rgba(0,0,0,.6))}
.panel-h h3{font:700 22px/1 var(--title)}
.tbl{width:100%;border-collapse:collapse;font-size:14.5px}
.tbl th{padding:0 8px 10px;font:500 10px/1 var(--ui);letter-spacing:.18em;text-transform:uppercase;color:var(--txt-3);text-align:left}
.tbl td{padding:9px 8px;border-top:1px solid var(--line);vertical-align:middle}
.tbl tbody tr{transition:background .2s}
.tbl tbody tr:hover{background:rgba(243,239,250,.035)}
.tbl .r{width:34px;color:var(--txt-3);font-weight:600;font-variant-numeric:tabular-nums}
.tbl .who{font-weight:500}
.tbl .who .in{display:flex;align-items:center;gap:9px;min-width:0}
.tbl .who small{display:block;font-size:12px;color:var(--txt-3);font-weight:400}
.tbl .cls{width:22px;height:22px;flex:0 0 auto}
.tbl .num,.tbl th.num{text-align:right;font-variant-numeric:tabular-nums;white-space:nowrap}
.tbl .hon{position:relative}
.tbl .hon::after{content:"";position:absolute;right:8px;bottom:3px;height:2px;border-radius:2px;width:calc(var(--b,0%) * .7);
  background:linear-gradient(90deg,transparent,var(--hue))}
.tokens{display:flex;flex-wrap:wrap;gap:8px;list-style:none}
.tokens li{display:inline-flex;align-items:center;gap:8px;height:36px;padding:0 14px 0 8px;border-radius:999px;
  background:rgba(243,239,250,.05);box-shadow:0 0 0 1px var(--line) inset;font-size:14px;font-weight:500}
.tokens li b{display:grid;place-items:center;width:22px;height:22px;border-radius:50%;background:var(--metal);color:#16100a;font-size:11px;font-weight:800}
.none{padding:18px 6px;color:var(--txt-3);font-size:14.5px}

/* ── Kaynak dosyalar: yatay "efsanevi" kart ─────────────────────────────── */
.relic{padding:clamp(20px,4vw,40px) 0 clamp(80px,10vw,130px)}
.relic-card{position:relative;border-radius:22px;padding:9px;background:var(--metal);box-shadow:0 1px 0 rgba(255,255,255,.5) inset,0 40px 80px -40px rgba(0,0,0,.9)}
.relic-in{position:relative;display:grid;grid-template-columns:minmax(0,1fr) auto;align-items:center;gap:24px 48px;border-radius:15px;
  padding:clamp(24px,3.6vw,44px);background:radial-gradient(80% 120% at 100% 0%,rgba(246,226,164,.1),transparent 60%),linear-gradient(180deg,#1a1726,#0f0d16)}
.relic h2{font:700 clamp(30px,3.6vw,46px)/1 var(--title)}
.relic p{margin-top:12px;max-width:60ch;color:var(--txt-2)}
.cost{display:flex;align-items:baseline;gap:10px;justify-content:flex-end;font:700 clamp(34px,3.6vw,46px)/1 var(--ui);font-variant-numeric:tabular-nums;color:var(--gold-1)}
.cost small{font-size:14px;letter-spacing:.2em;color:var(--txt-3);font-weight:500}
.buy{display:grid;justify-items:end;gap:16px}
.btn-o{display:inline-flex;align-items:center;gap:10px;height:52px;padding:0 24px;border-radius:14px;text-decoration:none;
  border:1px solid rgba(246,226,164,.5);color:var(--gold-1);font:600 15px/1 var(--ui);letter-spacing:.06em;transition:background .25s,border-color .25s}
.btn-o:hover{background:rgba(246,226,164,.1);border-color:var(--gold-1)}
.btn-o svg{width:15px;height:15px}

/* ── Son ─────────────────────────────────────────────────────────────────── */
.foot{position:relative;min-height:clamp(380px,44vw,560px);display:grid;align-content:end;justify-items:center;text-align:center;
  padding:0 16px max(40px,env(safe-area-inset-bottom));overflow:hidden}
.foot::before{content:"";position:absolute;inset:0;background:url("/res/landing/footer.webp") 50% 100%/cover no-repeat;
  -webkit-mask-image:linear-gradient(180deg,transparent,#000 50%);mask-image:linear-gradient(180deg,transparent,#000 50%)}
.foot::after{content:"";position:absolute;inset:0;background:linear-gradient(180deg,var(--ink),transparent 45%,rgba(10,9,17,.85))}
.foot > *{position:relative;z-index:1}
.foot .mark{font-size:32px}
.foot p{margin-top:10px;font-size:13px;color:var(--txt-3)}

/* ══ DAR EKRAN ════════════════════════════════════════════════════════════ */
@media (max-width:1100px){
  .lists{grid-template-columns:repeat(2,minmax(0,1fr))}
  .lists .panel:last-child{grid-column:1 / -1}
}
@media (max-width:900px){
  .stagegrid{grid-template-columns:1fr;text-align:center}
  .pitch{margin:0 auto}
  .log{margin-inline:auto}
  .actions{justify-content:center}
  .jump{display:none}
  .deck{--cw:clamp(210px,58vw,270px)}
  .relic-in{grid-template-columns:1fr}
  .buy,.cost{justify-items:start;justify-content:flex-start}
}
@media (max-width:640px){
  .showcase{padding-top:84px}
  .brand{font-size:clamp(48px,14vw,64px)}
  .play{height:58px;flex:1 1 100%;justify-content:center}
  .dlbtn{height:50px;flex:1 1 calc(50% - 6px);justify-content:center;padding:0 12px}
  .lists{grid-template-columns:minmax(0,1fr)}
  /* Dar ekranda el acilmaz: uc kart duz yan yana, bilgiler okunur kalsin. */
  .hand{gap:8px;padding-top:14px}
  .champ,.champ.r2,.champ.r3{width:calc((100% - 16px) / 3);aspect-ratio:auto;min-height:228px;padding:5px;rotate:0deg;translate:0 0}
  .champ.r1{translate:0 -10px}
  .champ:hover{translate:0 -4px}
  .champ-in{padding:10px 6px 9px}
  .socket{width:50px;height:50px;margin-top:8px}
  .socket .cls{width:32px;height:32px}
  .medal{width:28px;height:28px;font-size:13px}
  .champ-name{margin-top:10px;font-size:15px}
  .champ-sub{display:none}
  .champ-stats{grid-template-columns:1fr;gap:7px;padding-top:8px}
  .champ-stats div + div{border-left:0}
  .champ-stats dd{font-size:13px}
  .tbl .who small{display:none}
}
@media (prefers-reduced-motion:reduce){
  *,*::before,*::after{animation:none !important;transition:none !important}
  html{scroll-behavior:auto}
  html.js .rv{opacity:1;translate:0 0}
  html.js .hand:not(.in) .champ{opacity:1}
  html.js .hand:not(.in) .champ.r1{translate:0 -18px}
  html.js .hand:not(.in) .champ.r2{rotate:-6deg;translate:0 0}
  html.js .hand:not(.in) .champ.r3{rotate:6deg;translate:0 0}
}
</style>
</head>
<body style="--hue:<?= $e($clHueOf($clActive)) ?>">
<!--
THESIS: RoadPVP as a collectible card set: every world is a foil card you turn in your hand, every champion a card in a fanned hand. It refuses the hero banner plus glass-panel grid.
OWN-WORLD: Velvet night ground lit by the active world's own art, antique-gold card frames, holographic foil that follows the pointer, a gem and set code on every card; Almendra card titles, Rubik stats.
STORY: The visitor meets the busiest world first, turns the deck to compare six worlds' live counts, presses Play; below, that world's champions are dealt as three cards, the rest read as a deck list, guilds and supporters as tokens.
FIRST VIEWPORT: Left: name, logline, gold Play and two download buttons. Right: 3D coverflow of six world cards dealt from a stacked deck on load, the busiest landing in front, arrows and dots below; the page light takes the card's colour.
FORM: Collectible card set, #5 on my ordered list (the assigned roll), seed c441bc56.
FINISH: unreviewed and undocumented is unfinished; this build ends with the finish review, the verdict, DESIGN.md, and every shipping raster carrying its provenance
-->
<header class="showcase" id="top">
  <div class="ambient" aria-hidden="true">
    <?php foreach ($srv as $k => $s): ?>
      <div class="amb<?= (string) $k === $clActive ? ' on' : '' ?>" data-key="<?= $e((string) $k) ?>" style="background-image:url('<?= $e($s['art']) ?>')"></div>
    <?php endforeach; ?>
  </div>
  <div class="grain" aria-hidden="true"></div>

  <div class="topline">
    <div class="wrap">
      <a class="mark" href="#top"><?= $e($brandName) ?><?php if ($brandDot !== ''): ?><span><?= $e($brandDot) ?></span><?php endif; ?></a>
      <nav class="jump" aria-label="Sections">
        <a href="#hall-of-fame">Hall of Fame</a>
        <?php if ($sourceSaleEnabled): ?><a href="#source-files">Source files</a><?php endif; ?>
      </nav>
    </div>
  </div>

  <div class="wrap stagegrid">
    <div class="pitch">
      <h1 class="brand"><?= $e($brandName) ?><?php if ($brandDot !== ''): ?><span class="ext"><?= $e($brandDot) ?></span><?php endif; ?></h1>
      <p class="log">A free fantasy RPG private server. Level at your own pace, build your guild,
        climb the Hellevator and collect the legendaries.</p>
      <div class="actions">
        <?php if ($heroPlay !== ''): ?>
          <a class="play" href="<?= $e($heroPlay) ?>"><svg viewBox="0 0 24 24" aria-hidden="true"><path d="M8 5.2v13.6L18.9 12z" fill="currentColor"/></svg><span>Play</span></a>
        <?php endif; ?>
        <?php if ($clientDownloadUrl !== ''): ?>
          <a class="dlbtn" href="<?= $e($clientDownloadUrl) ?>" rel="noopener"><?= $clIcoDl ?>Windows</a>
        <?php else: ?>
          <span class="dlbtn soon" aria-disabled="true" title="The desktop client is not published yet."><?= $clIcoDl ?>Windows <small>soon</small></span>
        <?php endif; ?>
        <?php if ($apkDownloadUrl !== ''): ?>
          <a class="dlbtn" href="<?= $e($apkDownloadUrl) ?>" rel="noopener"><?= $clIcoDl ?>Android</a>
        <?php else: ?>
          <span class="dlbtn soon" aria-disabled="true" title="The Android app is not published yet."><?= $clIcoDl ?>Android <small>soon</small></span>
        <?php endif; ?>
      </div>
      <?php if ($sourceSaleEnabled): ?><p class="alt"><a href="#source-files">Source files for sale</a></p><?php endif; ?>
    </div>

    <?php if ($multi): ?>
    <div class="table">
      <div class="deck" tabindex="0" role="region" aria-roledescription="carousel" aria-label="Worlds — use the arrow keys to turn the cards">
        <?php $i = 0; foreach ($srv as $k => $s): [$clW, $clNo] = $clWorld($s['label']); ?>
        <article class="card<?= (string) $k === $clActive ? ' is-active' : '' ?><?= $s['up'] ? '' : ' is-down' ?>"
                 data-key="<?= $e((string) $k) ?>" data-label="<?= $e($s['label']) ?>"
                 style="--hue:<?= $e($clHues[$i % count($clHues)]) ?>" aria-roledescription="slide"
                 aria-label="<?= $e($s['label']) ?>, <?= $i + 1 ?> of <?= $clTotal ?>">
          <div class="card-in">
            <div class="body">
              <div class="c-top">
                <h2 class="c-name"><?= $e($clW) ?><?php if ($clNo !== ''): ?> <b><?= $e($clNo) ?></b><?php endif; ?></h2>
                <span class="gem" aria-hidden="true"></span>
              </div>
              <div class="c-art"><img src="<?= $e($s['art']) ?>" alt="" width="900" height="413" decoding="async"<?= (string) $k === $clActive ? ' fetchpriority="high"' : ' loading="lazy"' ?>></div>
              <dl class="c-stats">
                <div><dt>Online</dt><dd><i class="live" aria-hidden="true"></i><?= $n($s['online']) ?></dd></div>
                <div><dt>Accounts</dt><dd><?= $n($s['accounts']) ?></dd></div>
              </dl>
              <div class="c-foot">
                <span>RPV · <?= sprintf('%02d/%02d', $i + 1, $clTotal) ?></span>
                <?php if ($s['new']): ?><span class="stamp">New</span>
                <?php elseif (!$s['up']): ?><span class="c-note">Numbers unavailable</span><?php endif; ?>
              </div>
            </div>
          </div>
          <span class="foil" aria-hidden="true"></span>
          <span class="glare" aria-hidden="true"></span>
        </article>
        <?php $i++; endforeach; ?>
      </div>
      <div class="ctl">
        <button class="nav" type="button" data-step="-1" aria-label="Previous world"><svg viewBox="0 0 20 20" aria-hidden="true" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M12.5 4.5 7 10l5.5 5.5"/></svg></button>
        <div class="dots">
          <?php $i = 0; foreach ($srv as $k => $s): ?>
            <button type="button" data-go="<?= $i ?>" aria-label="Show <?= $e($s['label']) ?>"<?= (string) $k === $clActive ? ' aria-current="true"' : '' ?>></button>
          <?php $i++; endforeach; ?>
        </div>
        <button class="nav" type="button" data-step="1" aria-label="Next world"><svg viewBox="0 0 20 20" aria-hidden="true" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"><path d="M7.5 4.5 13 10l-5.5 5.5"/></svg></button>
      </div>
    </div>
    <?php endif; ?>
  </div>
</header>

<main>
  <section class="sec hall" id="hall-of-fame" aria-labelledby="hof-h">
    <div class="wrap">
      <?php foreach ($srv as $k => $s): ?>
        <input type="radio" name="lp-srv" id="tab-<?= $e((string) $k) ?>" class="tabin" <?= (string) $k === $clActive ? 'checked' : '' ?>
               aria-label="<?= $e($s['label']) ?>">
      <?php endforeach; ?>
      <div class="sec-h rv">
        <h2 id="hof-h">Hall of Fame</h2>
        <p>Every world keeps its own champions, guilds and supporters, drawn live from its database.</p>
      </div>
      <?php if ($multi): ?>
      <div class="chips rv">
        <?php foreach ($srv as $k => $s): ?>
          <label for="tab-<?= $e((string) $k) ?>" style="--hue:<?= $e($clHueOf((string) $k)) ?>"><span class="gem" aria-hidden="true"></span><?= $e($s['label']) ?><?php if ($s['new']): ?><span class="tnew">New</span><?php endif; ?></label>
        <?php endforeach; ?>
      </div>
      <?php endif; ?>

      <div class="panes">
        <?php foreach ($srv as $k => $s):
          [$clW, $clNo] = $clWorld($s['label']);
          $clTop  = array_slice($s['players'], 0, 3);
          $clRest = array_slice($s['players'], 3, null, true);
          $pBar   = $lpBar($s['players'], 'honor');
          $gBar   = $lpBar($s['guilds'], 'honor'); ?>
        <div class="pane pane-<?= $e((string) $k) ?>" style="--hue:<?= $e($clHueOf((string) $k)) ?>">
          <h3 class="pane-h">Champions of <?= $e($clW) ?><?php if ($clNo !== ''): ?> <b><?= $e($clNo) ?></b><?php endif; ?></h3>

          <?php if ($clTop): ?>
          <div class="hand">
            <?php foreach ($clTop as $i => $p): $ci = (int) $p['class']; ?>
            <article class="champ r<?= $i + 1 ?>" aria-label="Rank <?= $i + 1 ?>: <?= $e($p['name']) ?>">
              <div class="champ-in">
                <span class="medal" aria-hidden="true"><?= $i + 1 ?></span>
                <span class="socket"><?= $clCls($ci, 48) ?></span>
                <h4 class="champ-name"><?= $e($p['name']) ?></h4>
                <p class="champ-sub"><?= $e(!empty($p['gname']) ? $p['gname'] : ($classNames[$ci] ?? '—')) ?></p>
                <dl class="champ-stats">
                  <div><dt>Level</dt><dd><?= number_format((int) $p['lvl']) ?></dd></div>
                  <div><dt>Honour</dt><dd><?= number_format((int) $p['honor']) ?></dd></div>
                </dl>
              </div>
            </article>
            <?php endforeach; ?>
          </div>
          <?php endif; ?>

          <div class="lists">
            <section class="panel rv" aria-label="Top players">
              <div class="panel-h"><img src="/res/landing/crest-players.webp" alt="" width="46" height="46" loading="lazy" decoding="async"><h3>Top Players</h3></div>
              <?php if (!$s['players']): ?>
                <p class="none"><?= $s['up'] ? 'No rankings yet.' : 'Server unreachable.' ?></p>
              <?php elseif (!$clRest): ?>
                <p class="none">Only the champions above so far.</p>
              <?php else: ?>
              <table class="tbl">
                <thead><tr><th class="sr">Rank</th><th>Player</th><th class="num">Level</th><th class="num">Honour</th></tr></thead>
                <tbody>
                <?php foreach ($clRest as $i => $p): $ci = (int) $p['class']; ?>
                  <tr>
                    <td class="r"><?= $i + 1 ?></td>
                    <td class="who"><span class="in"><?= $clCls($ci) ?><span><?= $e($p['name']) ?><small><?= $e(!empty($p['gname']) ? $p['gname'] : ($classNames[$ci] ?? '—')) ?></small></span></span></td>
                    <td class="num"><?= number_format((int) $p['lvl']) ?></td>
                    <td class="num hon" style="--b:<?= (int) ($pBar[$i] ?? 0) ?>%"><?= number_format((int) $p['honor']) ?></td>
                  </tr>
                <?php endforeach; ?>
                </tbody>
              </table>
              <?php endif; ?>
            </section>

            <section class="panel rv" style="--d:.08s" aria-label="Top guilds">
              <div class="panel-h"><img src="/res/landing/crest-guilds.webp" alt="" width="46" height="46" loading="lazy" decoding="async"><h3>Top Guilds</h3></div>
              <?php if (!$s['guilds']): ?>
                <p class="none"><?= $s['up'] ? 'No guilds yet.' : 'Server unreachable.' ?></p>
              <?php else: ?>
              <table class="tbl">
                <thead><tr><th class="sr">Rank</th><th>Guild</th><th class="num">Members</th><th class="num">Honour</th></tr></thead>
                <tbody>
                <?php foreach ($s['guilds'] as $i => $g): ?>
                  <tr>
                    <td class="r"><?= $i + 1 ?></td>
                    <td class="who"><?= $e($g['name']) ?></td>
                    <td class="num"><?= number_format((int) $g['members']) ?></td>
                    <td class="num hon" style="--b:<?= (int) ($gBar[$i] ?? 0) ?>%"><?= number_format((int) $g['honor']) ?></td>
                  </tr>
                <?php endforeach; ?>
                </tbody>
              </table>
              <?php endif; ?>
            </section>

            <section class="panel rv" style="--d:.16s" aria-label="Supporters">
              <div class="panel-h"><img src="/res/landing/crest-donors.webp" alt="" width="46" height="46" loading="lazy" decoding="async"><h3>Supporters</h3></div>
              <?php if (!$s['donors']): ?>
                <p class="none"><?= $s['up'] ? 'No completed contributions yet.' : 'Server unreachable.' ?></p>
              <?php else: ?>
                <?php /* ⚠️ TUTAR YOK — yalniz sira ve ad (kullanici karari 2026-08-16). */ ?>
                <ol class="tokens">
                  <?php foreach ($s['donors'] as $i => $dd): ?><li><b><?= $i + 1 ?></b><?= $e($dd['name']) ?></li><?php endforeach; ?>
                </ol>
              <?php endif; ?>
            </section>
          </div>
        </div>
        <?php endforeach; ?>
      </div>
    </div>
  </section>

  <?php if ($sourceSaleEnabled): ?>
  <section class="relic" id="source-files" aria-labelledby="src-h">
    <div class="wrap">
      <div class="relic-card rv">
        <div class="relic-in">
          <div>
            <h2 id="src-h">Buy Source Files</h2>
            <p>Purchase the complete source-files package using crypto or Rewarble. We will contact you after payment confirmation.</p>
          </div>
          <div class="buy">
            <div class="cost"><?= $e(number_format($sourcePriceCents / 100, 2)) ?><small><?= $e($sourceCurrency) ?></small></div>
            <a class="btn-o" href="/payment/pay.php?source=1">Open payment screen<svg viewBox="0 0 14 14" aria-hidden="true" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round"><path d="M2 7h10M8 3l4 4-4 4"/></svg></a>
          </div>
        </div>
      </div>
    </div>
  </section>
  <?php endif; ?>
</main>

<?php /* ⛔ Hukuki sayfa baglantisi bilerek yok: sablonlar doldurulmadi. */ ?>
<footer class="foot">
  <a class="mark" href="#top"><?= $e($brandName) ?><?php if ($brandDot !== ''): ?><span><?= $e($brandDot) ?></span><?php endif; ?></a>
  <p>© <?= date('Y') ?> <?= $e($brandName . $brandDot) ?></p>
</footer>

<script>
/* Ilerleyici gelistirme: kartlar ve sekmeler JS'siz de okunur (raf yatay
   kayar, sekmeler radio ile calisir). Burada 3B raf, egim/folyo, sekme
   senkronu ve kaydirinca belirme var. */
(function () {
  'use strict';
  var d = document;
  var calm = matchMedia('(prefers-reduced-motion: reduce)').matches;
  var fine = matchMedia('(pointer:fine)').matches;
  var deck = d.querySelector('.deck');
  var cards = deck ? [].slice.call(deck.querySelectorAll('.card')) : [];
  var dots = [].slice.call(d.querySelectorAll('.dots button'));
  var ambs = [].slice.call(d.querySelectorAll('.amb'));
  var n = cards.length, active = 0;
  cards.forEach(function (c, i) { if (c.classList.contains('is-active')) { active = i; } });

  /* Coverflow yerlesimi: dairesel uzaklik (-3..2), yakinlar yana doner ve geri itilir. */
  function place(c, dd) {
    var a = Math.abs(dd), s = dd < 0 ? -1 : 1;
    var wide = innerWidth > 900 ? 1 : .82;
    var t = a === 0 ? 'translate3d(0,0,0) rotateY(0deg) scale(1)'
      : a === 1 ? 'translate3d(' + (s * 60 * wide) + '%,0,-170px) rotateY(' + (-s * 36) + 'deg) scale(.9)'
      : a === 2 ? 'translate3d(' + (s * 102 * wide) + '%,0,-330px) rotateY(' + (-s * 46) + 'deg) scale(.8)'
      : 'translate3d(0,0,-520px) scale(.7)';
    c.style.transform = t;
    c.style.opacity = a === 0 ? 1 : a === 1 ? .92 : a === 2 ? .5 : 0;
    c.style.filter = a === 0 ? 'none' : 'brightness(' + (a === 1 ? .62 : .42) + ') saturate(.85)';
    c.style.zIndex = String(10 - a);
    c.style.pointerEvents = a > 2 ? 'none' : 'auto';
    c.setAttribute('aria-hidden', a === 0 ? 'false' : 'true');
  }
  function layout() {
    cards.forEach(function (c, i) {
      var dd = ((i - active) % n + n) % n; if (dd > n / 2) { dd -= n; }
      if (n === 6 && dd === 3) { dd = -3; }
      place(c, dd);
      c.classList.toggle('is-active', i === active);
    });
  }
  function go(i, fromTab) {
    if (!n) { return; }
    active = (i % n + n) % n;
    layout();
    var c = cards[active], key = c.getAttribute('data-key'), hue = getComputedStyle(c).getPropertyValue('--hue').trim();
    d.body.style.setProperty('--hue', hue);
    dots.forEach(function (b, j) { if (j === active) { b.setAttribute('aria-current', 'true'); } else { b.removeAttribute('aria-current'); } });
    ambs.forEach(function (a) { a.classList.toggle('on', a.getAttribute('data-key') === key); });
    if (!fromTab) { var r = d.getElementById('tab-' + key); if (r) { r.checked = true; } }
  }
  if (n) {
    /* Ilk ekranin hareketi: alti kart ustuste bir desteden dagitilir; en uzaktakiler once,
       one cikan kart en son ve en uste iner. Hareket azaltmada dogrudan yerlesir. */
    if (!calm) {
      cards.forEach(function (c) {
        c.style.transition = 'none';
        c.style.transform = 'translate3d(0,46px,-460px) rotateY(0deg) scale(.72)';
        c.style.opacity = '0';
      });
      void deck.offsetWidth;
      requestAnimationFrame(function () {
        cards.forEach(function (c, i) {
          var dd = ((i - active) % n + n) % n; if (dd > n / 2) { dd -= n; }
          c.style.transition = 'transform 1s var(--glide), opacity .8s var(--glide), filter 1s var(--glide)';
          c.style.transitionDelay = (Math.max(0, 3 - Math.abs(dd)) * 110 + 120) + 'ms';
        });
        layout();
        setTimeout(function () { cards.forEach(function (c) { c.style.transition = ''; c.style.transitionDelay = ''; }); }, 1700);
      });
    } else {
      layout();
    }
    d.querySelectorAll('.nav').forEach(function (b) { b.addEventListener('click', function () { go(active + (+b.getAttribute('data-step'))); }); });
    dots.forEach(function (b) { b.addEventListener('click', function () { go(+b.getAttribute('data-go')); }); });
    cards.forEach(function (c, i) { c.addEventListener('click', function () { if (i !== active) { go(i); } }); });
    deck.addEventListener('keydown', function (ev) {
      if (ev.key === 'ArrowRight') { ev.preventDefault(); go(active + 1); }
      if (ev.key === 'ArrowLeft') { ev.preventDefault(); go(active - 1); }
    });
    /* Dokunmatik kaydirma */
    var sx = null;
    deck.addEventListener('pointerdown', function (ev) { sx = ev.clientX; }, { passive: true });
    deck.addEventListener('pointerup', function (ev) {
      if (sx === null) { return; } var dx = ev.clientX - sx; sx = null;
      if (Math.abs(dx) > 40) { go(active + (dx < 0 ? 1 : -1)); }
    }, { passive: true });
    addEventListener('resize', layout);
    /* Sekme → raf senkronu (raf sekmeyi zaten isaretliyor). */
    d.querySelectorAll('.tabin').forEach(function (r) {
      r.addEventListener('change', function () {
        var key = r.id.replace(/^tab-/, '');
        cards.forEach(function (c, i) { if (c.getAttribute('data-key') === key) { go(i, true); } });
      });
    });

    /* Egim + folyo: yalniz one cikan kart, yalniz ince isaretcide. */
    if (fine && !calm) {
      var raf = 0, px = 0, py = 0;
      deck.addEventListener('pointermove', function (ev) {
        var c = cards[active], r = c.getBoundingClientRect();
        px = (ev.clientX - r.left) / r.width; py = (ev.clientY - r.top) / r.height;
        if (px < -0.1 || px > 1.1 || py < -0.1 || py > 1.1) { return; }
        if (raf) { return; }
        raf = requestAnimationFrame(function () {
          raf = 0;
          c.classList.add('is-tilting');
          c.style.setProperty('--rx', ((px - .5) * 16).toFixed(2) + 'deg');
          c.style.setProperty('--ry', ((.5 - py) * 14).toFixed(2) + 'deg');
          c.style.setProperty('--fx', (px * 100).toFixed(1) + '%');
          c.style.setProperty('--fy', (py * 100).toFixed(1) + '%');
          c.style.setProperty('--gx', (px * 100).toFixed(1) + '%');
          c.style.setProperty('--gy', (py * 100).toFixed(1) + '%');
        });
      });
      deck.addEventListener('pointerleave', function () {
        cards.forEach(function (c) {
          c.classList.remove('is-tilting');
          ['--rx', '--ry'].forEach(function (p) { c.style.setProperty(p, '0deg'); });
          c.style.setProperty('--fx', '50%'); c.style.setProperty('--fy', '50%');
        });
      });
    }
  }

  /* Kaydirinca belirme + sampiyon elinin dagitilmasi. */
  var rv = [].slice.call(d.querySelectorAll('.rv, .hand'));
  var show = function (el) { el.classList.add('in'); };
  if (calm || !('IntersectionObserver' in window)) { rv.forEach(show); }
  else {
    var alive = false;
    var io = new IntersectionObserver(function (en) {
      alive = true;
      en.forEach(function (x) { if (x.isIntersecting) { show(x.target); io.unobserve(x.target); } });
    }, { rootMargin: '0px 0px -8% 0px', threshold: .15 });
    rv.forEach(function (el) { io.observe(el); });
    setTimeout(function () { if (!alive) { rv.forEach(show); } }, 2500);
    /* Sekme degisince yeni panedaki el de yeniden dagitilsin. */
    d.querySelectorAll('.tabin').forEach(function (r) {
      r.addEventListener('change', function () {
        var h = d.querySelector('.pane-' + r.id.replace(/^tab-/, '') + ' .hand');
        if (h) { h.classList.remove('in'); void h.offsetWidth; requestAnimationFrame(function () { show(h); }); }
      });
    });
  }
})();
</script>
<?php /* Satış duyurusu (2026-09-28) — sayfa açılınca gösterilir. Ayrıntı ve kapatma:
   sf/sale_notice.php (dosya silinirse burası tek bayt basmaz). */
$saleNoticeMode = 'landing';
if (is_file(__DIR__ . '/sf/sale_notice.php')) { include __DIR__ . '/sf/sale_notice.php'; } ?>
</body>
</html>
