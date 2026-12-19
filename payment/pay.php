<?php
/**
 * payment/pay.php — Kripto ödeme ekranı (itemshop). BTC · LTC (N1a).
 *
 * req.php ShopCheckout → checkoutPage = bu sayfa → client openPaymentWindow ile açar.
 * Ekran periyodik olarak payment/status.php sorar; ödeme zincirde onaylanınca
 * içerik otomatik hesaba geçer ve ekran "tamamlandı"ya döner.
 *
 * Self-contained (dış CDN yok) — S&F dark fantasy teması.
 */

declare(strict_types=1);

ini_set('display_errors', '0');
/* ═══ DUNYA SECIMI — `settings.php`ten ONCE  (D-250) ══════════════════════════
 * Istemci bu sayfayi `config1.php`teki SABIT adresle aciyor
 * (`.../payment/pay.php?ref=<playerid>_<paymentid>_<serverid>_<gameid>`); adres
 * sayfa acilirken yazildigi icin alt alan adi TASIMIYOR ⇒ host'tan dunya
 * cikmiyor, DB s1'e duserdi. Dunya bilgisi `ref`in UCUNCU parcasinda.
 * ⚠️ `?order=&t=` yolu ETKILENMIYOR: onu `req.php` uretiyor ve D-248'den beri
 *    dogru alt alan adini yaziyor ⇒ host kazanir, bu satirlar devreye girmez. */
require_once __DIR__ . '/../sf/worldno.php';
sf_world_no_define(sf_world_no_from_ref(sf_world_req('ref')));
require_once __DIR__ . '/../settings.php';
require_once __DIR__ . '/../sf/error_logging.php'; // hatalar log/error.log'a (sessiz boş sayfa olmasın)
require_once __DIR__ . '/../sf/trace.php';
require_once __DIR__ . '/../sf/payment.php';
require_once __DIR__ . '/../sf/captcha.php';   // N1c — kendi ürettiğimiz captcha (dış servis yok)
require_once __DIR__ . '/../sf/misc.php';      // Misc::getRegistrationIp (vekil-farkında)
require_once __DIR__ . '/../sf/shoplocal.php'; // N-6 — sf_shop_package_image (paket görseli)

$clientIp = Misc::getRegistrationIp();

/* ─── PUBLIC SOURCE-FILES CHECKOUT (SERVER 1) ─────────────────────────────
   Landing'de form yoktur. `?source=1` once iletisim bilgisini alir, siparisi
   coin secmeden `choosing` durumunda acar; sonraki standart ekran kripto ve
   Rewarble yontemlerini birlikte sunar. Bu istekte world/ref olmadigi icin
   settings.php'nin kok baglantisi olan Server 1 kullanilir. */
$sourceCheckout = (string) ($_GET['source'] ?? '') === '1'
    && (int) ($_GET['order'] ?? 0) <= 0
    && (string) ($_GET['ref'] ?? '') === '';
$sourceCheckoutError = '';
$sourceSaleEnabled = !empty($GLOBALS['sourceFilesSaleEnabled']);
if ($sourceCheckout && !$sourceSaleEnabled) {
    http_response_code(410);
    exit('This offer is no longer available.');
}
$sourcePriceCents = max(0, (int) ($GLOBALS['sourceFilesPriceCents'] ?? 35000));
$sourceCurrency = strtoupper((string) ($GLOBALS['sourceFilesCurrency'] ?? 'EUR'));
$sourceValues = [
    'name' => trim((string) ($_POST['buyer_name'] ?? '')),
    'email' => trim((string) ($_POST['buyer_email'] ?? '')),
    'contact' => trim((string) ($_POST['buyer_contact'] ?? '')),
];

if ($sourceCheckout
    && ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST'
    && (string) ($_POST['action'] ?? '') === 'source_files_checkout') {
    if (!$sourceSaleEnabled || $sourcePriceCents <= 0) {
        $sourceCheckoutError = 'Source files are not available for purchase right now.';
    } elseif (sf_pay_method_count() <= 0) {
        $sourceCheckoutError = 'The payment system is temporarily unavailable. Please try again later.';
    } elseif (!sf_captcha_verify($db, (string) ($_POST['captcha_token'] ?? ''),
        (string) ($_POST['captcha_answer'] ?? ''), 'source_files')) {
        $sourceCheckoutError = 'Security check failed. Please try again.';
    } elseif (mb_strlen($sourceValues['name']) < 2 || mb_strlen($sourceValues['name']) > 120) {
        $sourceCheckoutError = 'Please enter your full name.';
    } elseif (mb_strlen($sourceValues['email']) > 191
        || !filter_var($sourceValues['email'], FILTER_VALIDATE_EMAIL)) {
        $sourceCheckoutError = 'Please enter a valid email address.';
    } elseif (mb_strlen($sourceValues['contact']) > 191) {
        $sourceCheckoutError = 'The additional contact field is too long.';
    } else {
        $sourceOrder = sf_pay_create_order(
            $db,
            0,
            ['identifier' => 'source-files'],
            ['amount' => $sourcePriceCents, 'currency' => $sourceCurrency],
            [['type' => 'source_files', 'amount' => 1]],
            '',
            $sourceValues
        );
        if ($sourceOrder === null) {
            $sourceCheckoutError = 'The payment could not be started. Please try again.';
        } else {
            header('Location: /payment/pay.php?order=' . (int) $sourceOrder['id']
                . '&t=' . rawurlencode(sf_pay_token($sourceOrder)));
            exit;
        }
    }
}

/**
 * İki giriş biçimi desteklenir:
 *  1) ref=<playerid>_<paymentid>_<serverid>_<gameid>  ← CLIENT böyle çağırır
 *     (config1.php payment.extras.coupons.url; <paymentid> = shop_orders.id)
 *     Doğrulama: siparişin sahibi gerçekten <playerid> mi?
 *  2) order=<id>&t=<token>  ← doğrudan/manuel link (HMAC doğrulamalı)
 */
$order = null;
$valid = false;
$token = (string) ($_GET['t'] ?? '');
$sfPayWorldNo = (int) ($sfRequestWorldNo ?? 0);
$sfPayWorldSuffix = $sfPayWorldNo > 0 ? '&sf_world=' . $sfPayWorldNo : '';

$ref = (string) ($_GET['ref'] ?? '');
if ($ref !== '' && preg_match('/^(\d+)_(\d+)_(\d+)_(\d+)/', $ref, $m)) {
    $refPlayerId = (int) $m[1];
    $order       = sf_pay_get_order($db, (int) $m[2]);
    // Sipariş bu oyuncuya ait değilse gösterme (başkasının siparişi açılamaz).
    $valid       = $order !== null && (int) $order['player_id'] === $refPlayerId;
} else {
    $orderId = (int) ($_GET['order'] ?? 0);
    $order   = $orderId > 0 ? sf_pay_get_order($db, $orderId) : null;
    $valid   = $order !== null && sf_pay_check_token($order, $token);
}

// Durum sorgusu (status.php) her iki girişte de HMAC token ile korunur.
if ($valid && $order !== null && $token === '') {
    $token = sf_pay_token($order);
}

$isPost = ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST';

/* ─── N1a/N1c: ÖDEME YÖNTEMİ SEÇİMİ ─────────────────────────────────────────
   Birden çok yöntem açıkken sipariş `choosing` durumunda açılır (adres/kur YOK).
   Oyuncu seçer → bu blok adresi türetir, kuru kilitler, fatura saatini başlatır.

   ⚠️ N1c — NEDEN GET DEĞİL POST + CAPTCHA:
      Coin seçimi ÜCRETSİZ bir tık değil; **HD adres index'i ayırır** ve dış kur
      API'lerini çağırır. Düz bağlantı olduğu sürece bir bot (veya kaza eseri
      sayfa yenilemesi) bunu tekrar tekrar tetikleyip index'leri yakabilirdi —
      ve seyrek/boşluklu index tam olarak D-100'deki **gap limit** felaketini
      geri getirirdi. Artık: form + captcha, tek kullanımlık jeton. */
$chooseError = '';
$method      = (string) ($_GET['method'] ?? '');

if ($valid && $order !== null && sf_pay_order_needs_coin($order) && $isPost) {
    if (!sf_captcha_verify($db, (string) ($_POST['captcha_token'] ?? ''),
                                (string) ($_POST['captcha_answer'] ?? ''), 'payment')) {
        $chooseError = 'Security check failed — please try again.';
    } elseif ((string) ($_POST['method'] ?? '') === 'rewarble') {
        $method = 'rewarble';   // aşağıdaki hediye kartı bloğu devralır
    } else {
        $pick = strtoupper(trim((string) ($_POST['coin'] ?? '')));
        if ($pick !== '') {
            $assigned = sf_pay_assign_coin($db, (int) $order['id'], $pick);
            if ($assigned !== null) {
                $order = $assigned;
            } else {
                // En olası sebep: tüm kur kaynakları yanıt vermedi. Sipariş
                // bozulmadı, oyuncu tekrar deneyebilir.
                $chooseError = 'Could not lock the exchange rate right now. Please try again.';
            }
        }
    }
}

/* ─── N1b: HEDİYE KARTI ADIMI — AYNI PENCEREDE ───────────────────────────────
   ⚠️ İlk sürümde "Gift Card" karosu oyuncuyu mağazaya (`/shop/…`) atıyordu:
      ödeme penceresinden çıkıyor, paketi ikinci kez seçmesi gerekiyordu
      (kullanıcı bildirdi 2026-07-27). Artık Bitcoin/Litecoin ile AYNI ekranda:
      paket zaten siparişte yazılı, oyuncu yalnız kodu giriyor. */

/* "← Other payment methods": hediye kartı yolundan kripto seçimine dönüş.
   ⚠️ YALNIZ kod GÖNDERİLMEMİŞKEN: gönderim varsa geri dönüş sunulmaz (aşağıda),
      böylece oyuncu aynı sipariş için iki yoldan ödeme yapmaya çalışamaz. */
if ($valid && $order !== null && $method === 'back' && sf_pay_order_is_giftcard($order)) {
    require_once __DIR__ . '/../sf/rewarble.php';
    if (sf_rw_get_for_order($db, (int) $order['id']) === null) {
        $db->prepare("UPDATE shop_orders SET status = 'choosing' WHERE id = :id AND status = 'giftcard'")
           ->execute([':id' => (int) $order['id']]);
        $order  = sf_pay_get_order($db, (int) $order['id']) ?? $order;
        $method = '';
    }
}

/* ⚠️ İKİ AYRI KOŞUL, bilerek:
   · YENİ seçim (`?method=rewarble`) → yöntem oyuncuya SUNULUYOR olmalı.
   · Sipariş ZATEN hediye kartı yolunda → motor kurulu olması YETER. Yetkili
     yöntemi panelden gizlediğinde, kartı çoktan satın almış oyuncunun kodunu
     gönderebilmesi gerekir; yoksa parası gitmiş, teslim alamayan biri kalır. */
$rwMode  = $valid && $order !== null
    && ( ($method === 'rewarble' && sf_pay_rewarble_available())
      || (sf_pay_order_is_giftcard($order) && sf_pay_rewarble_usable()) );
$rwMsg   = null;   // ['type'=>'ok|err','text'=>…]
$rwEntry = null;   // siparişe bağlı gönderim kaydı (varsa)

if ($rwMode) {
    require_once __DIR__ . '/../sf/rewarble.php';

    // Siparişi hediye kartı yoluna al → artık zincire sorulmaz, HD index harcanmaz.
    sf_pay_mark_giftcard($db, (int) $order['id']);
    $order = sf_pay_get_order($db, (int) $order['id']) ?? $order;

    if ($isPost && ($_POST['action'] ?? '') === 'rewarble_submit'
        && !sf_captcha_verify($db, (string) ($_POST['captcha_token'] ?? ''),
                                   (string) ($_POST['captcha_answer'] ?? ''), 'rewarble')) {
        // N1c: kod gönderimi de captcha ister — yetkilinin inceleme kuyruğunu
        // botla doldurmak (DB şişirme) tam olarak engellenmek istenen şey.
        $rwMsg = ['type' => 'err', 'text' => 'Security check failed — please try again.'];
    } elseif ($isPost && ($_POST['action'] ?? '') === 'rewarble_submit') {
        // ★ Verilecek mantar SİPARİŞTEN okunur, katalogdan DEĞİL: ekranda
        //   "You receive N Mushrooms" yazan sayı da buradan geliyor. Katalog
        //   sipariş açıldıktan sonra düzenlenirse gösterilen ile verilen
        //   ayrışırdı (D-15'in aynısı) — sipariş oyuncuya verilmiş sözdür.
        $rwMush = 0;
        foreach ((array) json_decode((string) $order['content_json'], true) as $c) {
            if (in_array(strtolower((string) ($c['type'] ?? '')), ['coins', 'mushroom', 'mushrooms'], true)) {
                $rwMush += max(0, (int) ($c['amount'] ?? 0)) + max(0, (int) ($c['bonus'] ?? 0));
            }
        }

        $res = sf_rw_submit(
            $db,
            (int) $order['player_id'],
            (string) ($_POST['code'] ?? ''),
            (string) $order['article_identifier'],   // ★ paket SİPARİŞTEN — oyuncu tekrar seçmez
            Misc::getRegistrationIp(),
            (int) $order['id'],
            $rwMush > 0 ? $rwMush : null
        );
        $rwMsg = ['type' => $res['ok'] ? 'ok' : 'err', 'text' => (string) ($res['message'] ?? '')];
    }

    $rwEntry = sf_rw_get_for_order($db, (int) $order['id']);
}

$needsCoin = $valid && $order !== null && !$rwMode && sf_pay_order_needs_coin($order);
$coinCode  = $valid && $order !== null ? (strtoupper((string) $order['coin']) ?: 'BTC') : 'BTC';
$coinCfg   = sf_pay_coin($coinCode) ?? ['name' => $coinCode, 'uri_scheme' => 'bitcoin', 'confirmations' => 3];
// Seçim ekranı → yalnız SUNULAN yöntemler (yetkilinin gizledikleri çıkar).
$payOpts   = $needsCoin ? sf_pay_offerable_coins() : [];

$e = static fn(string $s): string => htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
/** Tutarı sondaki sıfırlar olmadan yazar (cüzdanlar 0.00120000 yerine 0.0012 ister). */
$amt = static fn(float $v): string => rtrim(rtrim(number_format($v, 8, '.', ''), '0'), '.');

// Ödenecek içerik özeti
$contentLabel = '';
if ($valid) {
    $content = json_decode((string) $order['content_json'], true);
    $parts   = [];
    foreach (is_array($content) ? $content : [] as $c) {
        $type = strtolower((string) ($c['type'] ?? ''));

        /* ⛔ PREMIUM "0 PREMIUM" GÖRÜNÜYORDU (kullanıcı bildirdi).
           Sebep: bu satır her içeriği "miktar + tür" diye yazıyor, premium ise
           miktar TAŞIMIYOR — süre taşıyor (`days`) ve `days = 0` SÜRESİZ demek.
           Dolayısıyla hem sayı 0 çıkıyordu hem de süresiz paket en anlamsız
           şekilde görünüyordu. Süre bazlı içerik ayrı yazılıyor. */
        if ($type === 'premium') {
            $d = max(0, (int) ($c['days'] ?? 0));
            if ($d === 0) {
                $parts[] = 'Premium — lifetime';
            } elseif ($d === 365) {
                $parts[] = 'Premium — 12 months';   // yıllık paket 365 gün, 30'a bölünmüyor
            } elseif ($d >= 30 && $d % 30 === 0) {
                $parts[] = 'Premium — ' . ($d / 30) . ' month' . ($d === 30 ? '' : 's');
            } else {
                $parts[] = 'Premium — ' . $d . ' day' . ($d === 1 ? '' : 's');
            }
            continue;
        }

        $total = (int) ($c['amount'] ?? 0) + (int) ($c['bonus'] ?? 0);
        $label = in_array($type, ['coins', 'mushroom', 'mushrooms'], true) ? 'Mushrooms' : strtoupper($type);
        $parts[] = number_format($total) . ' ' . $label;
    }
    $contentLabel = implode(' + ', $parts);
}
$isSourceFiles = $valid && $order !== null && sf_pay_order_is_source_files($order);
if ($isSourceFiles) $contentLabel = 'Complete Source Files Package';

/* N-6 görsel yenileme: satın alınan paketin görseli. Eşleme KODDA DEĞİL,
   `sf/shop_catalog.json` içindeki `image` alanında (fiyat/içerikle aynı yerde).
   Görsel tanımlı değilse '' döner ve ekran eskisi gibi yalnız metin gösterir. */
$pkgImg = $valid && $order !== null
    ? sf_shop_package_image((string) $order['article_identifier'])
    : '';
/* ═══════════════════════════════════════════════════════════════════════════
   ★ ÖDEME EKRANI TEMASI — "THE ARCANE PAYMENT VAULT"  (D-242)

   Kaynak: masaüstü `xxx/Payment System/Prompt.txt`.
   ⚠️ SPEC'İN İLK KURALI: **yeni görsel ÜRETİLMEZ.** Bütün atmosfer CSS
      (gradyan, pseudo-element, gölge, blur), satır içi SVG ve MEVCUT oyun
      varlıklarıyla kuruluyor. Bu yüzden bu ekran için `res/theme/` altına
      hiçbir dosya eklenmedi.
   ⚠️ SPEC'İN İKİNCİ KURALI: **backend'e dokunulmaz.** Bu dosyanın 1-208.
      satırları (sipariş doğrulama, coin atama, captcha, Rewarble, HMAC jeton)
      HİÇ DEĞİŞMEDİ. Aşağıdakiler yalnız sunum + animasyon.
   ⚠️ `status.php` TEK GERÇEK KAYNAK: hiçbir animasyon `d.granted === true`
      olmadan "tamamlandı" göstermez. Ön yüz durum UYDURMAZ.

   Korunan sözleşmeler (harness bunları tek tek denetliyor):
     · form alanları: captcha_token · captcha_answer · method · coin · action · code
     · uçlar: status.php?order=&t=   cancel.php?order=&t=
     · 15 sn yoklama · iptalde `confirm()` · `beforeunload` uyarısı
     · JS durumları: error · granted · unconfirmed · confirming · underpaid ·
       expired · default(geri sayım) · catch(ağ hatası) · rejected(hediye kartı)
   ═══════════════════════════════════════════════════════════════════════════ */

/* Adım göstergesi (SELECT METHOD → SEND PAYMENT → CONFIRMATION → REWARD) ilk
   değerini HER DALIN KENDİSİNDEN alır — aşağıdaki `$pvSteps(...)` çağrılarına
   bak. Ortak bir başlangıç değişkeni bilerek YOK: hediye kartı yolunda adım
   `$rwEntry`nin durumuna bağlı ve o veri ancak o dalda hesaplanıyor. */
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= $e($gameName) ?> — <?= $sourceCheckout ? 'Buy Source Files' : ($needsCoin ? 'Payment' : $e((string) $coinCfg['name']) . ' Payment') ?></title>
<link rel="stylesheet" href="/res/ui/gameframe.css?v=<?= @filemtime($_SERVER["DOCUMENT_ROOT"]."/res/ui/gameframe.css") ?: 1 ?>">
<style>
/* ══════════════════════════════════════════════════════════════════════════
   Renk paleti ORTAK temadan (`/res/ui/gameframe.css`, --gf-*). Spec'in istediği
   kimlik zaten o dosyada: derin lacivert zemin, antik altın, teal enerji.
   Yeni marka rengi tanımlanmıyor; yalnız spec'te adı geçen üç durum rengi
   (emerald/crimson/amber) değişkene bağlanıyor.

   ⚠️ SEÇİCİ TUZAĞI (D-240/D-241'de İKİ KEZ yaşandı): `gameframe.css` içinde
      `body.gf-page{...}` ve `.gf-page .card{...}` var. Düz `body` / `.card`
      yazmak yetmez — özgüllük 0,1,1 karşısında 0,0,1 / 0,1,0 KAYBEDER.
      Bu dosyada zaten `.card` sıfırlaması vardı; korunuyor ve genişletiliyor.
   ══════════════════════════════════════════════════════════════════════════ */
:root{
  --pv-gold:var(--gf-gold-bright,#e8c46a);
  --pv-teal:#4fd8d0;
  --pv-emerald:#5fd08a;
  --pv-crimson:#c9564a;
  --pv-amber:#e8a94f;
  --pv-dim:var(--gf-dim,#9fbecb);
  --pv-line:rgba(232,196,106,.18);
  --pv-ease:cubic-bezier(.22,.68,.32,1);
}
*{box-sizing:border-box}
html{overflow-x:clip}

/* ── Mahzen atmosferi: dört katman, hepsi CSS ──────────────────────────────
   Bilerek KARANLIK. Ödeme bilgisi öncelikli; süsleme onu bastırmaz. */
body.gf-page{padding:16px 12px 26px;position:relative;min-height:100vh}
/* 1) çok koyu radyal zemin + 4) kenarlara doğru vinyet */
body.gf-page::before{content:"";position:fixed;inset:0;z-index:0;pointer-events:none;
  background:
    radial-gradient(120% 80% at 50% 0%,rgba(10,30,44,.30),transparent 60%),
    radial-gradient(90% 70% at 50% 50%,transparent 40%,rgba(2,7,12,.55) 100%)}
/* 2) çok belirsiz gezinen mavi/teal sis  +  3) yavaş ışık süpürmesi */
body.gf-page::after{content:"";position:fixed;inset:-10%;z-index:0;pointer-events:none;opacity:.5;
  background:
    radial-gradient(38% 30% at 24% 62%,rgba(79,216,208,.11),transparent 72%),
    radial-gradient(34% 28% at 78% 34%,rgba(110,160,235,.09),transparent 74%);
  animation:pv-mist 52s var(--pv-ease) infinite alternate}
@keyframes pv-mist{from{transform:translate3d(-2%,0,0)}to{transform:translate3d(2%,-1.5%,0)}}

/* Yukarı süzülen minik parçacıklar — spec: EN FAZLA 6-12 element, DOM şişmesin.
   Konum/süre CSS değişkeniyle, `transform`+`opacity` dışında hiçbir şey animasyonlu değil. */
.pv-dust{position:fixed;inset:0;z-index:0;pointer-events:none;overflow:hidden}
.pv-dust i{position:absolute;bottom:-12px;width:3px;height:3px;border-radius:50%;
  background:rgba(232,196,106,.7);box-shadow:0 0 6px rgba(232,196,106,.5);
  left:var(--x);opacity:0;animation:pv-rise var(--d) linear var(--t) infinite}
.pv-dust i:nth-child(even){background:rgba(79,216,208,.65);box-shadow:0 0 6px rgba(79,216,208,.45)}
@keyframes pv-rise{
  0%{transform:translateY(0);opacity:0}
  12%{opacity:.55}
  85%{opacity:.25}
  100%{transform:translateY(-102vh);opacity:0}}

/* ── Ana pencere ───────────────────────────────────────────────────────────
   ⚠️ Ortak `gameframe.css` `.gf-page .card`ı KÜÇÜK CAM PANEL sayıyor
   (flex + backdrop-filter + hover yükselme). Burada `.card` ANA PENCERE
   ÇERÇEVESİ — miras alınan davranış tüm ekranı hover'da zıplatır. Açıkça
   sıfırlanıyor (bu sıfırlama zaten vardı, korundu). */
/* ⚠️⚠️ ÖZGÜLLÜK — ÖLÇÜLDÜ, TAHMİN DEĞİL (2026-08-17):
   `gameframe.css:101` şöyle diyor:
       .gf-page .panel, .gf-page .card, .gf-page .item { border:1px solid …; }
   Bu 0,2,0; buradaki düz `.card` ise 0,1,0 → KAYBEDİYOR. Üstelik `border`
   KISAYOLU `border-image`ı da `none`a sıfırlıyor. Sonuç: **pencere çerçevesi
   hiç çizilmiyordu** (`getComputedStyle(.card).borderImageSource === "none"`,
   `borderTopWidth === "1px"`).
   ⛔ Bu benim eklediğim bir hata DEĞİL — eski sürümde de aynı düz `.card`
      seçicisi vardı (bkz. `scratchpad/pay.php.pre-theme:229`), yani çerçeve
      baştan beri kayıptı. Tema turunda ölçülüp düzeltildi.
   Çözüm: `.gf-page .card` (0,2,0) — tema kuralıyla eşit özgüllük, bu blok
   ondan SONRA yüklendiği için kazanıyor. */
.gf-page .card{
  width:100%;max-width:660px;margin:0 auto;
  border:34px solid transparent;
  border-image:url("/res/img/sfgame/window3.png") 38 fill stretch;
  padding:18px 22px 22px;position:relative;z-index:1;
  /* ↓ ortak `.card` davranışını bu sayfada geçersiz kıl: burada `.card`
       ANA PENCERE ÇERÇEVESİ, küçük cam panel değil. */
  display:block;background:none;border-radius:0;box-shadow:none;transition:none;
  -webkit-backdrop-filter:none;backdrop-filter:none;
  animation:pv-in .42s var(--pv-ease)}
.gf-page .card:hover{transform:none;box-shadow:none;border-color:transparent}
@keyframes pv-in{from{opacity:0;transform:translateY(12px)}to{opacity:1;transform:none}}
/* Çerçevenin ARKASINDA soluk mavi aura + içeride çok kısık altın ışık.
   Spec: çerçevenin KENDİSİ agresif animasyonlanmaz. */
.card::before{content:"";position:absolute;inset:-30px;z-index:-1;pointer-events:none;
  background:radial-gradient(60% 46% at 50% 42%,rgba(60,120,170,.16),transparent 72%);
  animation:pv-aura 11s ease-in-out infinite}
@keyframes pv-aura{50%{opacity:.55}}
.card h1{text-shadow:0 2px 16px rgba(232,196,106,.26),0 2px 4px #000}

.sub,.sub2{color:var(--pv-dim);font-size:12px}
.sub2{margin-bottom:10px}
.row{padding:7px 0;border-bottom:1px dashed rgba(120,165,185,.22);
  display:flex;justify-content:space-between;align-items:baseline;gap:12px}
.k,.lbl{color:#8bb3c4;font-size:11.5px;text-transform:uppercase;letter-spacing:.5px}
.v,.txt{color:#e6f1f7;font-weight:bold;word-break:break-all}
.btns{display:flex;gap:8px;flex-wrap:wrap;margin-top:12px}
.warn{background:rgba(232,196,106,.13);border:1px solid rgba(232,196,106,.48);color:var(--gf-warn);
  padding:9px 12px;border-radius:5px;margin:10px 0;font-size:12.5px;
  box-shadow:inset 0 0 20px rgba(232,196,106,.06)}
.err{padding:8px 11px;margin:10px 0;font-size:12.5px}
.foot{margin-top:14px;color:var(--pv-dim);font-size:11.5px}

/* ══ ADIM GÖSTERGESİ ══════════════════════════════════════════════════════
   Spec: modern SaaS stepper DEĞİL — dört küçük rün madalyonu, aralarında ince
   büyülü çizgi. Durumlar: inactive(çelik) · current(altın, nabız) ·
   completed(teal/emerald ışıma) · error(kısık crimson). */
.pv-steps{display:flex;align-items:flex-start;gap:0;margin:4px 0 16px}
.pv-step{flex:1 1 0;text-align:center;position:relative;min-width:0}
.pv-step .md{width:26px;height:26px;margin:0 auto;border-radius:50%;position:relative;
  display:grid;place-items:center;font-size:10px;font-weight:800;
  color:#7d8b93;background:linear-gradient(180deg,#1b2b34,#101c23);
  border:1px solid rgba(140,170,185,.3);transition:.3s var(--pv-ease)}
.pv-step .lb{display:block;margin-top:7px;font-size:8.5px;letter-spacing:.8px;
  text-transform:uppercase;color:#6b8492;line-height:1.25}
/* Bağlayıcı enerji çizgisi — madalyonlar arası, sağa doğru dolar. */
.pv-step + .pv-step::before{content:"";position:absolute;left:-50%;right:50%;top:13px;height:1px;
  background:rgba(140,170,185,.22)}
.pv-step + .pv-step::after{content:"";position:absolute;left:-50%;right:50%;top:13px;height:1px;
  background:linear-gradient(90deg,var(--pv-teal),rgba(79,216,208,0));
  transform:scaleX(0);transform-origin:left;transition:transform .6s var(--pv-ease)}
.pv-step.done + .pv-step::after,.pv-step.now::after{transform:scaleX(1)}
.pv-step.done .md{color:#06202a;border-color:transparent;
  background:linear-gradient(180deg,#8ff3ea,var(--pv-teal));
  box-shadow:0 0 12px rgba(79,216,208,.45)}
.pv-step.done .lb{color:#8fd6cf}
.pv-step.now .md{color:#06202a;border-color:transparent;
  background:linear-gradient(180deg,#f4dc9b,var(--pv-gold));
  box-shadow:0 0 14px rgba(232,196,106,.45);animation:pv-mdpulse 2.4s ease-in-out infinite}
.pv-step.now .lb{color:var(--pv-gold)}
@keyframes pv-mdpulse{50%{box-shadow:0 0 20px rgba(232,196,106,.7)}}
.pv-step.bad .md{color:#f3c9c3;border-color:rgba(201,86,74,.7);
  background:linear-gradient(180deg,#3a1a16,#26100e);box-shadow:0 0 12px rgba(201,86,74,.3);animation:none}
.pv-step.bad .lb{color:#d99b91}

/* ══ PAKET SEHPASI ════════════════════════════════════════════════════════
   Spec: mevcut paket görseli DEĞİŞTİRİLMEZ; "ödül sehpası" içine konur —
   antik altın halka, koyu cam plaka, teal arka ışık, 3-5px süzülme,
   çok yumuşak ışıma nefesi, çevresinde minik toz. */
.pkgart{display:flex;justify-content:center;margin:12px 0 8px}
.pv-ped{position:relative;width:112px;height:112px;display:grid;place-items:center;
  animation:pv-float 5.5s ease-in-out infinite}
@keyframes pv-float{50%{transform:translateY(-4px)}}
.pv-ped::before{content:"";position:absolute;inset:0;border-radius:50%;
  background:radial-gradient(circle,rgba(79,216,208,.28),transparent 68%);
  animation:pv-breathe 4.4s ease-in-out infinite}
@keyframes pv-breathe{50%{opacity:.45;transform:scale(1.06)}}
/* Halka: iki katman — dış altın, iç koyu cam plaka. */
.pv-ped::after{content:"";position:absolute;inset:4px;border-radius:50%;
  border:2px solid rgba(232,196,106,.6);
  background:radial-gradient(circle at 50% 35%,rgba(14,36,48,.9),rgba(5,15,22,.96));
  box-shadow:0 0 20px rgba(232,196,106,.2),inset 0 0 22px rgba(79,216,208,.14),
             0 6px 18px rgba(0,0,0,.55)}
.pkgart img{position:relative;z-index:1;width:74px;height:74px;border-radius:8px;
  object-fit:cover;display:block;filter:drop-shadow(0 4px 10px rgba(0,0,0,.6))}
/* Ödeme tamamlanınca sehpa kalıcı ışıma kazanır (spec: opsiyonel, uygulandı). */
.is-complete .pv-ped::after{border-color:rgba(95,208,138,.75);
  box-shadow:0 0 26px rgba(95,208,138,.35),inset 0 0 22px rgba(95,208,138,.16)}

/* ══ ÖDEME YÖNTEMİ KAROLARI ═══════════════════════════════════════════════
   ⚠️ Karolar `<a>` DEĞİL `<button>` (captcha'lı form). Tarayıcının varsayılan
   buton görünümü AÇIKÇA sıfırlanır, yoksa ortak `button` kuralları ezer.
   (Bu not zaten vardı — korundu.) */
.coins{display:grid;grid-template-columns:repeat(auto-fit,minmax(168px,1fr));gap:10px;margin:14px 0 4px}
.coin{
  position:relative;overflow:hidden;display:block;text-align:center;text-decoration:none;
  padding:15px 12px;border-radius:7px;
  background:linear-gradient(180deg,rgba(13,34,45,.9),rgba(6,18,25,.95));
  border:1px solid rgba(200,160,70,.38);
  box-shadow:inset 0 1px 0 rgba(255,255,255,.05),inset 0 0 16px rgba(232,196,106,.07);
  font:inherit;color:inherit;cursor:pointer;width:auto;min-height:0;
  appearance:none;-webkit-appearance:none;text-shadow:none;
  transition:transform .2s var(--pv-ease),border-color .2s,box-shadow .2s}
/* Kazınmış kenar hissi: iç çizgi */
.coin::after{content:"";position:absolute;inset:3px;border-radius:5px;pointer-events:none;
  border:1px solid rgba(232,196,106,.10)}
/* Üzerinden geçen ışık huzmesi — YALNIZ hover'da (spec: sürekli oynamasın) */
.coin::before{content:"";position:absolute;inset:0;pointer-events:none;transform:translateX(-130%)}
.coin:hover::before{transition:transform .7s var(--pv-ease);transform:translateX(130%);
  background:linear-gradient(100deg,transparent,rgba(255,255,255,.14),transparent)}
.coin:hover{transform:translateY(-3px);border-color:var(--pv-gold);
  box-shadow:inset 0 0 20px rgba(232,196,106,.18),0 8px 22px rgba(0,0,0,.45)}
.coin:active{transform:translateY(1px)}
.coin:focus-visible{outline:2px solid var(--pv-gold);outline-offset:2px}
.coin .ci{display:block;margin:0 auto 8px;width:30px;height:30px;transition:transform .5s var(--pv-ease)}
.coin:hover .ci{transform:translateY(-2px) rotate(-6deg)}
.coin .cn{display:block;color:var(--pv-gold);font-weight:bold;font-size:15px}
.coin .cs{display:block;color:var(--pv-dim);font-size:11px;margin-top:3px;
  text-transform:uppercase;letter-spacing:.5px}
/* Coin'e göre enerji rengi (spec): BTC sıcak altın · LTC gümüş-mavi · kart teal */
.coin[data-coin="LTC"]{border-color:rgba(168,190,205,.42)}
.coin[data-coin="LTC"] .cn{color:#cfe0ea}
.coin[data-coin="LTC"]:hover{border-color:#cfe0ea;box-shadow:inset 0 0 20px rgba(190,215,230,.16),0 8px 22px rgba(0,0,0,.45)}
.coin.alt{border-color:rgba(79,216,208,.42)}
.coin.alt .cn{color:#8ff3ea}
.coin.alt:hover{border-color:#8ff3ea;box-shadow:inset 0 0 20px rgba(79,216,208,.18),0 8px 22px rgba(0,0,0,.45)}
/* Tıklama: seçilen karo ~320ms canlanır, diğerleri soluklaşır (spec). */
.coin.picked{border-color:var(--pv-gold);box-shadow:inset 0 0 26px rgba(232,196,106,.34),0 0 24px rgba(232,196,106,.28)}
.coin.picked .ring{position:absolute;inset:0;border-radius:7px;pointer-events:none;
  border:1px solid var(--pv-gold);animation:pv-ring .38s var(--pv-ease) forwards}
@keyframes pv-ring{from{transform:scale(.94);opacity:.9}to{transform:scale(1.06);opacity:0}}
.coins.busy .coin:not(.picked){opacity:.42}
.coin.busy{opacity:.55;pointer-events:none}

/* ══ GÜVENLİK MÜHRÜ (captcha) ═════════════════════════════════════════════
   Spec: captcha GÜVENLİK KRİTİĞİ — kaldırılmaz, doğrulaması değişmez, yalnız
   görsel olarak "Security Seal" panelinin içine alınır. Okunabilirlik önemli
   olduğu için ETRAFINDA aşırı animasyon YOK. */
.pv-seal{position:relative;margin:14px 0 4px;padding:11px 12px 12px;border-radius:6px;
  background:linear-gradient(180deg,rgba(8,24,32,.86),rgba(5,15,21,.92));
  border:1px solid rgba(79,216,208,.28);
  box-shadow:inset 0 0 20px rgba(79,216,208,.06)}
.pv-seal > .sl{display:flex;align-items:center;gap:7px;margin-bottom:8px;
  font-size:10px;letter-spacing:1.1px;text-transform:uppercase;color:#7fc9c3}
.pv-seal > .sl svg{width:13px;height:13px;flex:0 0 13px}

/* ══ FATURA: GÖNDERİLECEK TUTAR ═══════════════════════════════════════════
   Spec: ekrandaki EN GÜÇLÜ bilgi. Büyük okunur monospace, altın, çok koyu
   gömme zemin. */
.pv-amt{margin:12px 0 10px;padding:12px 14px;border-radius:7px;
  background:rgba(4,13,19,.9);border:1px solid rgba(200,160,70,.42);
  box-shadow:inset 0 0 22px rgba(232,196,106,.09)}
.pv-amt .lbl{display:block;margin-bottom:5px}
.pv-amt .big{font-family:Consolas,ui-monospace,monospace;font-weight:700;
  font-size:clamp(19px,4.6vw,26px);line-height:1.15;color:var(--pv-gold);
  word-break:break-all;text-shadow:0 2px 12px rgba(232,196,106,.3),0 1px 3px #000}

/* ── Adres: "Arcane Transfer Seal" ─────────────────────────────────────────
   Kenarında ÇOK belirsiz, yavaşça çevreyi dolaşan rün çizgisi.
   ⚠️ Adres okunurluğu fantezi süse KURBAN EDİLMEZ (spec): monospace, altın,
      yüksek kontrast, seçilebilir. */
.addr{position:relative;overflow:hidden;border-radius:6px;padding:10px 11px;
  background:rgba(6,20,26,.88);border:1px solid rgba(200,160,70,.4);
  box-shadow:inset 0 0 14px rgba(232,196,106,.10)}
.addr::before{content:"";position:absolute;inset:-60%;pointer-events:none;opacity:.13;
  background:conic-gradient(from 0deg,transparent 0 76%,rgba(232,196,106,.95) 86%,transparent 100%);
  animation:pv-seal-spin 16s linear infinite}
@keyframes pv-seal-spin{to{transform:rotate(360deg)}}
.addr > *{position:relative}
.addr code{display:block;font-family:Consolas,ui-monospace,monospace;font-size:13px;
  color:var(--pv-gold);word-break:break-all;user-select:all;
  text-shadow:0 1px 3px #000;margin:4px 0 2px}
/* Kopyala düğmeleri — spec: `alert` YOK, düğme 1.5 sn "Copied ✓" olur. */
.addr .btns button.ok,.addr .btns a.ok{color:#a8f0c4;border-color:rgba(132,230,168,.55);
  background:rgba(20,58,40,.75);box-shadow:0 0 14px rgba(132,230,168,.2)}
.addr .btns .ic{animation:pv-check .34s cubic-bezier(.2,1.3,.4,1)}
@keyframes pv-check{from{transform:scale(.4);opacity:0}to{transform:none;opacity:1}}

/* ══ GERİ SAYIM ═══════════════════════════════════════════════════════════
   Yatay büyülü enerji çubuğu. Renk ilerlemesi: teal/altın → son %25 amber →
   bitmeye yakın kısık crimson. Spec: panik yaratan YANIP SÖNME YOK. */
.pv-timer{margin:10px 0 2px}
.pv-timer .tl{display:flex;justify-content:space-between;align-items:baseline;
  font-size:10px;letter-spacing:1px;text-transform:uppercase;color:#8bb3c4;margin-bottom:5px}
.pv-timer .tv{font-family:Consolas,monospace;font-size:12.5px;color:#cfe4ee;
  font-variant-numeric:tabular-nums;letter-spacing:0}
.pv-timer .bar{height:5px;border-radius:99px;overflow:hidden;
  background:rgba(6,20,26,.9);border:1px solid rgba(120,165,185,.2)}
.pv-timer .fill{height:100%;width:100%;transform-origin:left;
  background:linear-gradient(90deg,var(--pv-teal),var(--pv-gold));
  transition:transform .9s linear,background .8s ease}
.pv-timer.low .fill{background:linear-gradient(90deg,var(--pv-amber),#f0c574)}
.pv-timer.crit .fill{background:linear-gradient(90deg,#8f3a32,var(--pv-crimson))}

/* ══ DURUM ALANI ══════════════════════════════════════════════════════════
   Spec: `status.php` durum değiştirince sayfa ZIPLAMASIN — yalnız içerik
   yumuşakça değişir. Bu yüzden alanın yüksekliği içeriğe göre büyür, metin
   değişimi ayrı bir katmanda solar. */
.status{display:flex;align-items:flex-start;gap:10px;margin:12px 0;font-weight:bold;
  padding:11px 12px;border-radius:7px;
  background:linear-gradient(180deg,rgba(10,28,38,.7),rgba(5,15,22,.8));
  border:1px solid var(--pv-line);transition:border-color .3s,box-shadow .3s,background .3s}
.status .sbody{min-width:0;flex:1}
.status.ok{border-color:rgba(95,208,138,.55);box-shadow:0 0 22px rgba(95,208,138,.16);
  background:linear-gradient(180deg,rgba(12,42,30,.7),rgba(6,22,16,.82))}
.status.err{border-color:rgba(201,86,74,.55);
  background:linear-gradient(180deg,rgba(46,18,15,.7),rgba(26,10,9,.82))}
.status.wait{border-color:rgba(232,169,79,.45)}
.status .txt{display:block}
.status .sub2{margin:4px 0 0;font-weight:normal}
.state-swap{animation:pv-swap .26s var(--pv-ease)}
@keyframes pv-swap{from{opacity:0;transform:translateY(5px)}to{opacity:1;transform:none}}
/* Tek seferlik kibar dürtme — spec: SAYFAYI SARSMA, sadece durum kartını. */
.status.nudge{animation:pv-nudge .32s ease-in-out}
@keyframes pv-nudge{0%,100%{transform:translateX(0)}30%{transform:translateX(-4px)}70%{transform:translateX(3px)}}

/* ── Blockchain tarayıcı ────────────────────────────────────────────────────
   Spec: GENEL DÖNEN YÜKLEME ÇARKI DEĞİL. Üç ince eşmerkezli rün halkası,
   TERS yönlerde ÇOK yavaş; ortada ışıyan sikke; çevresinde minik parçacıklar. */
.pv-scan{position:relative;width:44px;height:44px;flex:0 0 44px}
.pv-scan i{position:absolute;inset:0;border-radius:50%;border:1px solid transparent}
.pv-scan i:nth-child(1){border-top-color:rgba(232,196,106,.75);border-right-color:rgba(232,196,106,.2);
  animation:pv-spin 5.5s linear infinite}
.pv-scan i:nth-child(2){inset:6px;border-bottom-color:rgba(79,216,208,.7);border-left-color:rgba(79,216,208,.18);
  animation:pv-spin 7.5s linear infinite reverse}
.pv-scan i:nth-child(3){inset:12px;border-top-color:rgba(160,200,225,.5);
  animation:pv-spin 10s linear infinite}
@keyframes pv-spin{to{transform:rotate(360deg)}}
.pv-scan b{position:absolute;inset:17px;border-radius:3px;transform:rotate(45deg);
  background:linear-gradient(180deg,#f4dc9b,var(--pv-gold));
  box-shadow:0 0 12px rgba(232,196,106,.6);animation:pv-coin 3.4s ease-in-out infinite}
@keyframes pv-coin{50%{box-shadow:0 0 18px rgba(232,196,106,.95)}}
/* Ödeme görüldüğünde tarayıcı kısaca teal çakar (spec). */
.pv-scan.flash i{border-top-color:var(--pv-teal) !important;border-bottom-color:var(--pv-teal) !important;
  animation-duration:1.6s}
/* Süre dolduğunda: yavaşça durur, ışıması kısık crimson/griye söner. */
.pv-scan.dead i{animation-play-state:paused;border-color:rgba(120,80,76,.4) !important}
.pv-scan.dead b{background:linear-gradient(180deg,#5a3a36,#3a2422);box-shadow:none;animation:none}
/* Tamamlandığında halkalar durur, dış halka altın çakar. */
.pv-scan.done i{animation-play-state:paused;border-color:rgba(95,208,138,.5) !important}
.pv-scan.done b{background:linear-gradient(180deg,#b8f5cf,var(--pv-emerald));
  box-shadow:0 0 20px rgba(95,208,138,.8);animation:none}

/* ── Onay rünleri ◇/◆ ──────────────────────────────────────────────────────
   Sayılar GERÇEK backend değerlerinden (`d.confirmations` / `d.required`).
   Uydurma ilerleme YOK. */
.pv-runes{display:flex;gap:6px;margin:7px 0 0;flex-wrap:wrap}
.pv-runes s{width:12px;height:12px;text-decoration:none;transform:rotate(45deg);
  border:1px solid rgba(140,170,185,.4);border-radius:2px;background:rgba(6,20,26,.7);
  transition:background .35s var(--pv-ease),border-color .35s,box-shadow .35s}
.pv-runes s.on{border-color:transparent;background:linear-gradient(180deg,#8ff3ea,var(--pv-teal));
  box-shadow:0 0 10px rgba(79,216,208,.6)}
/* Onaylanırken adresten pakete akan enerji — hafif, DOM'a yük bindirmez. */
.pv-flow{position:relative;height:16px;margin:6px 0 0;overflow:hidden;display:none}
.status.confirming .pv-flow{display:block}
.pv-flow i{position:absolute;top:7px;width:3px;height:3px;border-radius:50%;
  background:var(--pv-teal);box-shadow:0 0 6px rgba(79,216,208,.7);
  animation:pv-travel 2.4s linear infinite}
@keyframes pv-travel{from{left:-4px;opacity:0}12%{opacity:1}88%{opacity:1}to{left:100%;opacity:0}}

/* ── Tamamlandı: tek seferlik altın/emerald enerji patlaması ────────────────
   Spec: HAVAİ FİŞEK YOK, KONFETİ YOK, kumarhane hissi YOK — MMORPG görev
   ödülü gibi. Toplam ~1.1 sn. */
.pv-burst{position:absolute;inset:0;pointer-events:none;border-radius:7px;overflow:hidden}
.pv-burst::before{content:"";position:absolute;left:50%;top:50%;width:16px;height:16px;
  margin:-8px 0 0 -8px;border-radius:50%;
  box-shadow:0 0 0 0 rgba(232,196,106,.55);animation:pv-shock 1.1s var(--pv-ease) forwards}
@keyframes pv-shock{to{box-shadow:0 0 0 220px rgba(232,196,106,0)}}
.pv-tick{display:inline-grid;place-items:center;width:19px;height:19px;border-radius:50%;
  margin-right:6px;vertical-align:-3px;color:#06251a;font-size:12px;font-weight:900;
  background:linear-gradient(180deg,#b8f5cf,var(--pv-emerald));
  box-shadow:0 0 14px rgba(95,208,138,.6);animation:pv-check .42s cubic-bezier(.2,1.4,.4,1)}

/* ══ İPTAL ════════════════════════════════════════════════════════════════
   Spec: açıkça İKİNCİL ve yıkıcı — ödeme düğmeleriyle görsel olarak
   KIYASLANABİLİR OLMAMALI. Kısık crimson, ince kenar, küçük uyarı ikonu. */
#cancelWrap{margin-top:14px}
#cancelBtn{flex:1;display:inline-flex;align-items:center;justify-content:center;gap:7px;
  font-size:12px;font-weight:600;letter-spacing:.4px;
  background:rgba(40,17,14,.72);border:1px solid rgba(138,63,51,.6);color:#d6a49c;
  box-shadow:none;transition:.18s var(--pv-ease)}
#cancelBtn:hover{background:rgba(58,26,18,.85);border-color:#a8564a;color:#f0c4bb}
#cancelBtn[disabled]{opacity:.7;cursor:progress}
/* "Cancelling…" içindeki küçük dönen halka */
#cancelBtn .spin{width:12px;height:12px;border-radius:50%;
  border:1.5px solid rgba(214,164,156,.35);border-top-color:#f0c4bb;
  animation:pv-spin .8s linear infinite;display:none}
#cancelBtn.working .spin{display:block}

/* ══ HEDİYE KARTI: "Merchant Voucher Verification" ════════════════════════ */
.rwv{display:grid;grid-template-columns:repeat(auto-fill,minmax(104px,1fr));gap:8px;margin:12px 0}
.rwv a{display:flex;align-items:center;justify-content:center;height:52px;padding:7px;
  background:rgba(6,20,26,.75);border:1px solid rgba(232,196,106,.22);border-radius:6px;
  transition:.18s var(--pv-ease)}
.rwv a:hover{border-color:var(--gf-gold);background:rgba(10,34,43,.9);transform:translateY(-2px)}
.rwv img{max-width:100%;max-height:100%;object-fit:contain;display:block}
.rwform{margin:12px 0 0}
.rwform label{display:block;font-size:11px;color:#8bb3c4;text-transform:uppercase;
  letter-spacing:.5px;margin-bottom:5px}
/* Kod alanı: "büyülü kupon yuvası" — odakta çok kısık altın/teal ışıma. */
.rwform input{width:100%;padding:10px;font-size:13px;font-family:Consolas,monospace;
  letter-spacing:1px;background:rgba(4,13,19,.9);color:var(--pv-gold);
  border:1px solid rgba(200,160,70,.35);border-radius:6px;
  transition:border-color .2s,box-shadow .2s}
.rwform input:focus{outline:none;border-color:var(--pv-gold);
  box-shadow:0 0 0 1px rgba(232,196,106,.35),inset 0 0 18px rgba(232,196,106,.1)}
.rwform button{margin-top:10px;width:100%}
.rwform button.sealing{pointer-events:none;opacity:.8}
.source-entry{margin:12px 0 0}
.source-entry .field{display:block;margin:0 0 11px}
.source-entry .field > span{display:block;font-size:11px;color:#8bb3c4;text-transform:uppercase;
  letter-spacing:.5px;margin-bottom:5px}
.source-entry input[type="text"],.source-entry input[type="email"]{width:100%;padding:10px;font-size:13px;
  background:rgba(4,13,19,.9);color:#e6f1f7;border:1px solid rgba(200,160,70,.35);
  border-radius:6px;transition:border-color .2s,box-shadow .2s}
.source-entry input[type="text"]:focus,.source-entry input[type="email"]:focus{outline:none;
  border-color:var(--pv-gold);box-shadow:0 0 0 1px rgba(232,196,106,.35)}
.source-entry button{width:100%;margin-top:8px}
/* Mühür bekleme: hızlı yükleyici DEĞİL — ~3 sn'de bir tek yumuşak nabız. */
.pv-wax{position:relative;width:44px;height:44px;flex:0 0 44px;display:grid;place-items:center}
.pv-wax i{position:absolute;inset:0;border-radius:50%;
  background:radial-gradient(circle at 40% 35%,#8f3f36,#5c241e);
  box-shadow:0 3px 10px rgba(0,0,0,.5),inset 0 0 14px rgba(0,0,0,.4);
  animation:pv-waxpulse 3s ease-in-out infinite}
@keyframes pv-waxpulse{50%{transform:scale(1.05);box-shadow:0 3px 14px rgba(201,86,74,.35),inset 0 0 14px rgba(0,0,0,.4)}}
.pv-wax b{position:relative;z-index:1;font-size:15px;color:rgba(255,220,205,.85)}
/* Reddedildi: mühür çatlar/söner — şiddetli animasyon YOK. */
.pv-wax.broken i{background:radial-gradient(circle at 40% 35%,#4a2b27,#2a1512);animation:none;opacity:.75}
.pv-wax.broken b{color:rgba(214,164,156,.6)}

/* ── Geçersiz bağlantı: kırık mühür, ortam animasyonu YOK (spec) ─────────── */
.pv-broken{display:inline-grid;place-items:center;width:34px;height:34px;flex:0 0 34px;
  border-radius:50%;background:rgba(30,14,12,.8);border:1px solid rgba(120,70,64,.5)}
.pv-broken svg{width:17px;height:17px}

/* ══ DAR EKRAN (spec: ≤600px) ═════════════════════════════════════════════ */
@media (max-width:600px){
  /* Ozgulluk `.gf-page .card` olmali — bkz. yukaridaki uzun not. */
  .gf-page .card{border-width:20px;padding:14px 13px 18px;max-width:none}
  .coins{grid-template-columns:1fr}
  .addr .btns button,.addr .btns a.btn{flex:1 1 100%}
  .pv-ped{width:92px;height:92px}
  .pkgart img{width:60px;height:60px}
  .pv-step .lb{font-size:7.5px;letter-spacing:.4px}
  .pv-dust{display:none}          /* dar ekranda süsleme azalır */
  .row{flex-direction:column;gap:2px}
  .row .v{text-align:left}
}

/* ══ HAREKET AZALTMA (spec: 19. madde) ════════════════════════════════════
   Parçacık, süzülme, dönen rün, ışık süpürmesi, nabız KAPANIR.
   Arayüz TAM İŞLEVSEL kalır. */
@media (prefers-reduced-motion:reduce){
  *,*::before,*::after{animation:none !important;transition:none !important}
  .pv-dust{display:none}
  .pv-timer .fill{transition:none}
}

/* ─── Captcha (N1c) — ortak stil, sf/captcha.php'den ─── */
<?= sf_captcha_css() ?>
</style>
</head>
<body class="gf-page">
<?php /* Toz: 10 element. Spec en fazla 6-12 diyor ve YÜZLERCE DOM DÜĞÜMÜ YASAK.
         Konum/süre CSS değişkeniyle dağıtılıyor (JS gerekmez). */ ?>
<div class="pv-dust" aria-hidden="true">
  <?php foreach ([[6,17,0],[18,22,3],[31,15,7],[44,20,1],[57,25,5],[68,18,9],[79,21,2],[88,16,6],[95,23,4],[12,19,8]] as [$x,$d,$t]): ?>
    <i style="--x:<?= $x ?>%;--d:<?= $d ?>s;--t:<?= $t ?>s"></i>
  <?php endforeach; ?>
</div>
<div class="card">
<?php
/* ── Adım göstergesi yardımcıları ───────────────────────────────────────────
   `$stepNow` = şu anki adım (1..4), `$stepErr` = o adım hatalı mı.
   İstemci tarafı `data-step` ile bunu günceller; ilk boyama sunucudan gelir. */
$pvSteps = static function (int $now, bool $bad = false): string {
    $adlar = ['Select<br>method', 'Send<br>payment', 'Confirm<br>ation', 'Reward'];
    $out = '<div class="pv-steps" id="pvSteps" data-step="' . $now . '">';
    foreach ($adlar as $i => $ad) {
        $no  = $i + 1;
        $cls = $no < $now ? 'done' : ($no === $now ? ($bad ? 'bad' : 'now') : '');
        $out .= '<div class="pv-step ' . $cls . '"><span class="md">' . $no . '</span>'
              . '<span class="lb">' . $ad . '</span></div>';
    }
    return $out . '</div>';
};
?>
<?php if (!$valid && $sourceCheckout): ?>
  <h1>Buy Source Files</h1>
  <div class="sub"><?= $e($gameName) ?> · <?= number_format($sourcePriceCents / 100, 2) ?> <?= $e($sourceCurrency) ?></div>
  <div class="row"><span class="k">Package</span><span class="v">Complete Source Files</span></div>
  <div class="sub2" style="margin-top:10px">We will contact you after payment confirmation.</div>

  <?php if ($sourceCheckoutError !== ''): ?>
    <div class="status err" role="alert"><span class="sbody"><span class="txt"><?= $e($sourceCheckoutError) ?></span></span></div>
  <?php endif; ?>

  <?php if ($sourceSaleEnabled && $sourcePriceCents > 0 && sf_pay_method_count() > 0): ?>
  <form class="source-entry" method="post" action="?source=1">
    <input type="hidden" name="action" value="source_files_checkout">
    <label class="field"><span>Full name</span>
      <input type="text" name="buyer_name" value="<?= $e($sourceValues['name']) ?>"
             minlength="2" maxlength="120" autocomplete="name" required>
    </label>
    <label class="field"><span>Email address</span>
      <input type="email" name="buyer_email" value="<?= $e($sourceValues['email']) ?>"
             maxlength="191" autocomplete="email" required>
    </label>
    <label class="field"><span>Discord / Telegram <small>(optional)</small></span>
      <input type="text" name="buyer_contact" value="<?= $e($sourceValues['contact']) ?>"
             maxlength="191" autocomplete="off" placeholder="Username or handle">
    </label>
    <div class="pv-seal">
      <span class="sl">
        <svg viewBox="0 0 24 24" fill="none" stroke="#7fc9c3" stroke-width="2" stroke-linecap="round">
          <path d="M12 3 4 6v6c0 4.4 3.4 7.7 8 9 4.6-1.3 8-4.6 8-9V6l-8-3Z"/>
        </svg>Security seal
      </span>
      <?= sf_captcha_field($db, 'source_files', $clientIp) ?>
    </div>
    <button type="submit">CONTINUE</button>
  </form>
  <?php else: ?>
    <div class="status err"><span class="sbody"><span class="txt">Purchasing is temporarily unavailable.</span></span></div>
  <?php endif; ?>

<?php elseif (!$valid): ?>
  <?php /* Spec 12: bu durum SADE kalır — ortam işlem animasyonları çalışmaz. */ ?>
  <h1>Payment</h1>
  <div class="status err">
    <span class="pv-broken" aria-hidden="true">
      <svg viewBox="0 0 24 24" fill="none" stroke="#d99b91" stroke-width="2" stroke-linecap="round">
        <path d="M7 4h10l-1.5 5.5L17 12l-5 8-5-8 1.5-2.5L7 4Z"/><path d="M9.5 9.5h5"/>
      </svg>
    </span>
    <span class="sbody">
      <span class="txt">Invalid or expired payment link</span>
      <div class="sub2">Please return to the shop and start the purchase again.</div>
    </span>
  </div>

<?php elseif ($rwMode): ?>
  <?php
    /* ─── HEDİYE KARTI ADIMI (N1b) — ödeme penceresinin İÇİNDE ────────────────
       Kripto adımıyla aynı iskelet: aynı kart çerçevesi, aynı durum satırı,
       aynı 15 sn'lik yoklama. Fark: zincir yerine yetkili onayı beklenir. */
    $rwPending  = is_array($rwEntry) && (string) $rwEntry['status'] === 'pending';
    $rwApproved = is_array($rwEntry) && (string) $rwEntry['status'] === 'approved';
    $rwRejected = is_array($rwEntry) && (string) $rwEntry['status'] === 'rejected';
    $rwCfg      = sf_rw_config();
    /* Adım: kod bekleniyor → 2 · onay bekleniyor → 3 · onaylandı → 4 · red → 3 hata */
    $rwStep = $rwApproved ? 4 : ($rwPending ? 3 : 2);
  ?>
  <h1>Gift Card Payment</h1>
  <div class="sub"><?= $e($gameName) ?> · Order #<?= (int) $order['id'] ?></div>
  <?= $pvSteps($rwStep, $rwRejected) ?>

  <?php if ($pkgImg !== ''): ?>
    <div class="pkgart<?= $rwApproved ? ' is-complete' : '' ?>">
      <span class="pv-ped"><img src="<?= $e($pkgImg) ?>" alt="" width="96" height="96" loading="lazy"></span>
    </div>
  <?php endif; ?>
  <div class="row"><span class="k">You receive</span><span class="v"><?= $e($contentLabel) ?></span></div>
  <div class="row"><span class="k">Price</span><span class="v"><?= number_format((float) $order['fiat_amount'], 2) ?> <?= $e($order['fiat_currency']) ?></span></div>

  <?php if ($rwMsg !== null && $rwMsg['text'] !== ''): ?>
    <div class="status <?= $rwMsg['type'] === 'ok' ? 'ok' : 'err' ?>">
      <span class="sbody"><span class="txt"><?= $e($rwMsg['text']) ?></span></span>
    </div>
  <?php endif; ?>

  <?php if ($rwApproved): ?>
    <div class="status ok">
      <span class="pv-burst" aria-hidden="true"></span>
      <span class="sbody">
        <span class="txt"><span class="pv-tick" aria-hidden="true">✓</span>PAYMENT COMPLETE</span>
        <div class="sub2"><?= $isSourceFiles
          ? 'Payment confirmed. We will contact you shortly.'
          : 'Your mushrooms have been added. You can close this window and return to the game.' ?></div>
      </span>
    </div>

  <?php elseif ($rwPending): ?>
    <?php /* Kod gönderildi → yetkili onayı bekleniyor. Ekran yoklamaya devam
             eder; onaylandığı anda yukarıdaki "tamamlandı" görünümüne döner. */ ?>
    <div class="warn">
      <b>Code received — waiting for approval.</b><br>
      An administrator verifies every gift card manually, so this is not instant
      (usually a few hours). You can close this window safely.
      <?= $isSourceFiles
        ? 'We will contact you after the code is approved.'
        : 'Your mushrooms are added to your account as soon as the code is approved.' ?>
    </div>
    <div class="row"><span class="k">Your code</span><span class="v"><?= $e(sf_rw_mask_code((string) $rwEntry['code'])) ?></span></div>
    <div class="row"><span class="k">Submitted</span><span class="v"><?= $e(date('Y-m-d H:i', (int) $rwEntry['created_at'])) ?></span></div>

    <?php /* Spec: uzun sürebilir → HIZLI YÜKLEYİCİ DEĞİL, sakin mühür nabzı. */ ?>
    <div class="status" id="st">
      <span class="pv-wax" id="wax" aria-hidden="true"><i></i><b>✦</b></span>
      <span class="sbody">
        <span class="txt" id="stTxt">Waiting for administrator approval…</span>
        <div class="sub2" id="stSub">This screen updates automatically. You can close it safely.</div>
      </span>
    </div>

  <?php else: ?>
    <?php if ($rwRejected): ?>
      <div class="status err">
        <span class="pv-wax broken" aria-hidden="true"><i></i><b>✕</b></span>
        <span class="sbody">
          <span class="txt">Your last code was rejected</span>
          <div class="sub2"><?= $e((string) $rwEntry['admin_note'] ?: 'Please check the code and try again, or open a support ticket.') ?></div>
        </span>
      </div>
    <?php endif; ?>

    <div class="warn">
      Buy a <b>Rewarble</b> gift card from one of the shops below (card, PayPal and
      local methods are accepted), then paste the code here. Pick a card that matches
      <b><?= number_format((float) $order['fiat_amount'], 2) ?> <?= $e($order['fiat_currency']) ?></b>.
    </div>

    <div class="rwv">
      <?php foreach (sf_rw_vendors() as $v): ?>
        <a href="<?= $e($v['url']) ?>" target="_blank" rel="noopener noreferrer" title="<?= $e($v['name']) ?>">
          <img src="/shop/img/rewarble/<?= $e($v['logo']) ?>" alt="<?= $e($v['name']) ?>" loading="lazy">
        </a>
      <?php endforeach; ?>
    </div>

    <form method="post" class="rwform" id="rwForm">
      <input type="hidden" name="action" value="rewarble_submit">
      <label for="rwcode">Your Rewarble code</label>
      <input id="rwcode" type="text" name="code" required autocomplete="off" spellcheck="false"
             minlength="<?= (int) $rwCfg['code_min_len'] ?>" maxlength="<?= (int) $rwCfg['code_max_len'] ?>"
             placeholder="paste the code from your gift card">
      <div class="pv-seal">
        <span class="sl">
          <svg viewBox="0 0 24 24" fill="none" stroke="#7fc9c3" stroke-width="2" stroke-linecap="round">
            <path d="M12 3 4 6v6c0 4.4 3.4 7.7 8 9 4.6-1.3 8-4.6 8-9V6l-8-3Z"/>
          </svg>Security seal
        </span>
        <?= sf_captcha_field($db, 'rewarble', $clientIp) ?>
      </div>
      <button type="submit" id="rwSubmit">SUBMIT CODE</button>
    </form>
    <div class="sub2">Each code can only be submitted once. The package above is already
      locked to this order — you do not need to choose it again.</div>
  <?php endif; ?>

  <div class="btns">
    <?php /* Fikir değiştirirse kripto seçimine dönebilsin — sipariş `choosing`
             durumuna geri alınır. Kod GÖNDERİLDİYSE dönüş sunulmaz: iki yoldan
             birden ödeme yapılmasını engeller. */ ?>
    <?php if (!$rwPending && !$rwApproved): ?>
      <a class="btn" href="?order=<?= (int) $order['id'] ?>&amp;t=<?= $e($token) ?>&amp;method=back<?= $e($sfPayWorldSuffix) ?>">← Other payment methods</a>
    <?php endif; ?>
  </div>

  <div class="foot">Order #<?= (int) $order['id'] ?> · keep this number for support.</div>

  <?php if ($rwPending): ?>
  <script>
  (function(){
    var order = <?= (int) $order['id'] ?>, token = <?= json_encode($token) ?>;
    var st = document.getElementById('st'), txt = document.getElementById('stTxt'), sub = document.getElementById('stSub');
    var wax = document.getElementById('wax'), steps = document.getElementById('pvSteps');
    var done = false;

    /* Adım göstergesini güncelle — `data-step` tek gerçek kaynak. */
    function setStep(n, bad){
      if (!steps) return;
      steps.setAttribute('data-step', n);
      Array.prototype.forEach.call(steps.children, function(el, i){
        var no = i + 1;
        el.className = 'pv-step ' + (no < n ? 'done' : (no === n ? (bad ? 'bad' : 'now') : ''));
      });
    }
    function swap(el){ el.classList.remove('state-swap'); void el.offsetWidth; el.classList.add('state-swap'); }

    function poll(){
      if (done) return;
      fetch('status.php?order=' + order + '&t=' + encodeURIComponent(token) + <?= json_encode($sfPayWorldSuffix) ?>, {cache:'no-store'})
        .then(function(r){ return r.json(); })
        .then(function(d){
          if (d.granted) {
            done = true;
            st.className = 'status ok';
            /* Spec 6: tamamlanma en tatmin edici an — tek seferlik enerji patlaması,
               emerald+altın, konfeti YOK. */
            if (!st.querySelector('.pv-burst')) {
              var b = document.createElement('span'); b.className = 'pv-burst'; st.insertBefore(b, st.firstChild);
            }
            if (wax) wax.style.display = 'none';
            txt.innerHTML = '<span class="pv-tick" aria-hidden="true">✓</span>PAYMENT COMPLETE';
            sub.textContent = <?= json_encode($isSourceFiles
              ? 'Payment confirmed. We will contact you shortly.'
              : 'Your mushrooms have been added. You can close this window and return to the game.') ?>;
            var art = document.querySelector('.pkgart'); if (art) art.classList.add('is-complete');
            swap(txt); setStep(4, false);
          } else if (d.status === 'rejected') {
            done = true;
            st.className = 'status err';
            if (wax) wax.classList.add('broken');
            txt.textContent = 'Code rejected';
            sub.textContent = 'Please reload this page to try another code, or open a support ticket.';
            swap(txt); setStep(3, true);
          }
        })
        .catch(function(){});
    }
    poll();
    setInterval(poll, 15000);
  })();
  </script>
  <?php endif; ?>

<?php elseif ($needsCoin): ?>
  <?php /* ─── Coin seçim ekranı (yalnız birden çok yöntem açıkken) ───────────
       Adres ve kur BU AŞAMADA HENÜZ YOK: seçim yapılmadan HD adres türetilmez,
       böylece burada terk edilen sipariş cüzdanın adres sırasında boşluk açmaz. */ ?>
  <h1>Choose payment method</h1>
  <div class="sub"><?= $e($gameName) ?> · Order #<?= (int) $order['id'] ?></div>
  <?= $pvSteps(1, $chooseError !== '') ?>

  <?php if ($pkgImg !== ''): ?>
    <div class="pkgart">
      <span class="pv-ped"><img src="<?= $e($pkgImg) ?>" alt="" width="96" height="96" loading="lazy"></span>
    </div>
  <?php endif; ?>
  <div class="row"><span class="k">You receive</span><span class="v"><?= $e($contentLabel) ?></span></div>
  <div class="row"><span class="k">Price</span><span class="v"><?= number_format((float) $order['fiat_amount'], 2) ?> <?= $e($order['fiat_currency']) ?></span></div>

  <?php if ($chooseError !== ''): ?>
    <div class="status err"><span class="sbody"><span class="txt"><?= $e($chooseError) ?></span></span></div>
  <?php endif; ?>

  <?php /* N1c: seçim artık FORM — coin ataması HD index ayırdığı için captcha ile
           korunuyor (bkz. dosya başındaki gerekçe). JS kapalıyken de çalışır. */ ?>
  <form method="post" action="?order=<?= (int) $order['id'] ?>&amp;t=<?= $e($token) ?><?= $e($sfPayWorldSuffix) ?>">
  <div class="pv-seal">
    <span class="sl">
      <svg viewBox="0 0 24 24" fill="none" stroke="#7fc9c3" stroke-width="2" stroke-linecap="round">
        <path d="M12 3 4 6v6c0 4.4 3.4 7.7 8 9 4.6-1.3 8-4.6 8-9V6l-8-3Z"/>
      </svg>Security seal
    </span>
    <?= sf_captcha_field($db, 'payment', $clientIp) ?>
  </div>
  <div class="coins" id="coins">
    <?php foreach ($payOpts as $code => $c): ?>
      <?php /* Spec: DIŞ SERVİS LOGOSU İNDİRİLMEZ — satır içi SVG sembol. */ ?>
      <button type="submit" class="coin" name="coin" value="<?= $e($code) ?>" data-coin="<?= $e($code) ?>">
        <svg class="ci" viewBox="0 0 32 32" fill="none" aria-hidden="true">
          <circle cx="16" cy="16" r="13" stroke="<?= $code === 'LTC' ? '#cfe0ea' : 'rgba(232,196,106,.85)' ?>" stroke-width="1.6"/>
          <?php if ($code === 'LTC'): ?>
            <path d="M13.5 9h4l-2 8.4 6-.9-.5 2.4-6 .9-.4 1.7h7l-.5 2.5H10l1.1-4.6-2.6.4.5-2.4 2.7-.4L13.5 9Z" fill="#cfe0ea"/>
          <?php else: ?>
            <path d="M12 8.5h5.2c2.6 0 4 1.3 4 3.3 0 1.4-.7 2.4-2 2.9 1.7.4 2.7 1.6 2.7 3.3 0 2.3-1.7 3.8-4.6 3.8H12V8.5Zm2.6 5.4h2.3c1.1 0 1.7-.5 1.7-1.4 0-.9-.6-1.4-1.7-1.4h-2.3v2.8Zm0 5.4h2.6c1.2 0 1.9-.6 1.9-1.5 0-1-.7-1.5-1.9-1.5h-2.6v3Z" fill="rgba(232,196,106,.9)"/>
            <path d="M15 6.6h1.5v2H15zM17.8 6.6h1.5v2h-1.5zM15 23.4h1.5v2H15zM17.8 23.4h1.5v2h-1.5z" fill="rgba(232,196,106,.9)"/>
          <?php endif; ?>
        </svg>
        <span class="cn"><?= $e((string) $c['name']) ?></span>
        <span class="cs"><?= $e($code) ?> · <?= (int) $c['confirmations'] ?> confirmations</span>
      </button>
    <?php endforeach; ?>

    <?php if (sf_pay_rewarble_available()): ?>
      <?php /* ─── Hediye kartı (N1b) — coin'lerle AYNI kalıp, AYNI pencere ────
           ⚠️ İki tur düzeltildi (kullanıcı bildirdi 2026-07-27):
             1. Karo hiç YOKTU → oyuncu Rewarble'ı ayrı menüden bulmak zorundaydı.
             2. Karo mağazaya (`/shop/…`) atıyordu → ödeme penceresinden ÇIKIYOR
                ve paketi İKİNCİ KEZ seçtiriyordu.
           Artık `method=rewarble` adımı BU ekranın içinde açılır; paket zaten
           siparişte yazılı. Adres/kur türetilmez ⇒ HD index HARCANMAZ. */ ?>
      <button type="submit" class="coin alt" name="method" value="rewarble" data-coin="GIFT">
        <svg class="ci" viewBox="0 0 32 32" fill="none" aria-hidden="true">
          <rect x="4.5" y="10.5" width="23" height="15" rx="2" stroke="#8ff3ea" stroke-width="1.6"/>
          <path d="M4.5 16h23M16 10.5v15" stroke="#8ff3ea" stroke-width="1.4"/>
          <path d="M16 10.5c-1.6-3.4-6.6-3.2-6 .1M16 10.5c1.6-3.4 6.6-3.2 6 .1" stroke="#8ff3ea" stroke-width="1.4"/>
        </svg>
        <span class="cn">Gift Card</span>
        <span class="cs">Rewarble · card or PayPal</span>
      </button>
    <?php endif; ?>
  </div>
  </form>

  <div class="sub2">
    <?php if ($payOpts): ?>
      For crypto the exchange rate is locked the moment you choose — you then have
      <?= (int) (sf_pay_config()['invoice_minutes']) ?> minutes to send the payment.
    <?php endif; ?>
    <?php if (sf_pay_rewarble_available()): ?>
      Gift cards are checked by an administrator, so they are not instant.
    <?php endif; ?>
  </div>

  <div class="foot">Order #<?= (int) $order['id'] ?> · keep this number for support.</div>

<script>
/* Kur birden çok borsadan alınıp medyanı hesaplanıyor → birkaç saniye sürebilir.
   Çift tıklamayı engelle ve ne olduğunu göster.

   ⚠️ ESKİ SÜRÜMDE ÖLÜ KODDU: seçici `a.coin` arıyordu, oysa karolar `<button>`
      (captcha'lı forma geçince değişmiş). Yani "Preparing…" HİÇ ÇALIŞMIYORDU.
      Artık `button.coin` + spec'in istediği ~320ms seçim animasyonu.
   ⚠️ Hediye kartı karosu (.alt) HARİÇ: orada kur kilitlenmiyor, sayfa değişiyor.
   ⚠️ Formu ENGELLEMİYOR — `preventDefault` yok, gönderim normal akışında gider. */
document.getElementById('coins').addEventListener('click', function(ev){
  var b = ev.target.closest('button.coin');
  if (!b) return;
  b.classList.add('picked');
  var ring = document.createElement('span'); ring.className = 'ring'; b.appendChild(ring);
  if (b.classList.contains('alt')) return;          // kart yolunda kur kilitlenmez
  this.classList.add('busy');
  Array.prototype.forEach.call(this.querySelectorAll('button.coin:not(.picked)'), function(x){
    x.classList.add('busy');
  });
  var cs = b.querySelector('.cs');
  if (cs) cs.textContent = 'Locking the rate…';
});
</script>

<?php else: ?>
  <h1><?= $e((string) $coinCfg['name']) ?> Payment</h1>
  <div class="sub"><?= $e($gameName) ?> · Order #<?= (int) $order['id'] ?></div>
  <?= $pvSteps(2) ?>

  <div class="warn">
    <b>⚠ Do not close this window!</b><br>
    <?php if ($isSourceFiles): ?>
    Keep this screen open until the payment is confirmed. We will contact you after confirmation.
    <?php else: ?>
    Keep this screen open until the payment is confirmed — your mushrooms are added automatically.
    <?php endif; ?>
    If you close it and your payment does not arrive, <b>open a support ticket</b> with the order number
    and your transaction ID. Your coins are never lost — an administrator will complete it manually.
  </div>

  <?php if ($pkgImg !== ''): ?>
    <div class="pkgart">
      <span class="pv-ped"><img src="<?= $e($pkgImg) ?>" alt="" width="96" height="96" loading="lazy"></span>
    </div>
  <?php endif; ?>
  <div class="row"><span class="k">You receive</span><span class="v"><?= $e($contentLabel) ?></span></div>
  <div class="row"><span class="k">Price</span><span class="v"><?= number_format((float) $order['fiat_amount'], 2) ?> <?= $e($order['fiat_currency']) ?></span></div>

  <?php /* Spec: GÖNDERİLECEK TUTAR ekrandaki en güçlü bilgi olmalı → kendi
           panelinde, büyük monospace, altın. Değer aynı yerden geliyor. */ ?>
  <div class="pv-amt">
    <span class="lbl">Amount to send</span>
    <span class="big" id="btcAmt"><?= $amt((float) $order['btc_amount']) ?> <?= $e($coinCode) ?></span>
  </div>

  <div class="row"><span class="k">Rate (locked)</span><span class="v">1 <?= $e($coinCode) ?> = <?= number_format((float) $order['rate'], 2) ?> <?= $e($order['fiat_currency']) ?></span></div>
  <div class="row"><span class="k">Confirmations needed</span><span class="v"><?= (int) $coinCfg['confirmations'] ?></span></div>

  <div class="addr">
    <div class="lbl">Send exactly this amount to</div>
    <code id="addr"><?= $e($order['address']) ?></code>
    <div class="btns">
      <button type="button" id="cpAddr" data-tx="Copy address"><span class="ic" aria-hidden="true">⧉</span> <span class="lb">Copy address</span></button>
      <button type="button" id="cpAmt" data-tx="Copy amount"><span class="ic" aria-hidden="true">⧉</span> <span class="lb">Copy amount</span></button>
      <?php /* BIP21 URI şeması coin'e göre: bitcoin: / litecoin: */ ?>
      <a class="btn" href="<?= $e((string) $coinCfg['uri_scheme']) ?>:<?= $e($order['address']) ?>?amount=<?= $amt((float) $order['btc_amount']) ?>">Open in wallet</a>
    </div>
  </div>

  <?php /* Geri sayım `status.php`in `expires_in` değeriyle sürülüyor; aradaki
           saniyeler yerel olarak azalır, her yoklamada yeniden eşitlenir. */ ?>
  <div class="pv-timer" id="tmr">
    <div class="tl"><span>Time remaining</span><span class="tv" id="tmrV">—</span></div>
    <div class="bar"><div class="fill" id="tmrF"></div></div>
  </div>

  <div class="status" id="st">
    <span class="pv-scan" id="scan" aria-hidden="true"><i></i><i></i><i></i><b></b></span>
    <span class="sbody">
      <span class="txt" id="stTxt">Waiting for payment…</span>
      <div class="sub2" id="stSub">Checking the <?= $e((string) $coinCfg['name']) ?> network automatically.</div>
      <div class="pv-runes" id="runes"></div>
      <div class="pv-flow" aria-hidden="true"><i style="animation-delay:0s"></i><i style="animation-delay:.8s"></i><i style="animation-delay:1.6s"></i></div>
    </span>
  </div>

  <div class="btns" id="cancelWrap">
    <button type="button" id="cancelBtn">
      <span class="spin" aria-hidden="true"></span>
      <span aria-hidden="true">⚠</span><span class="lb">Cancel this order</span>
    </button>
  </div>

  <div class="foot">
    Payment is verified directly on the <?= $e((string) $coinCfg['name']) ?> blockchain.<br>
    Order #<?= (int) $order['id'] ?> · keep this number for support.
  </div>

<script>
(function(){
  var order = <?= (int) $order['id'] ?>, token = <?= json_encode($token) ?>;
  var COIN = <?= json_encode($coinCode) ?>; // BTC | LTC — ekran metinleri için
  var SOURCE_FILES = <?= $isSourceFiles ? 'true' : 'false' ?>;
  var REQ  = <?= (int) $coinCfg['confirmations'] ?>;
  var TOTAL = <?= (int) (sf_pay_config()['invoice_minutes']) ?> * 60;
  var st = document.getElementById('st'), txt = document.getElementById('stTxt'), sub = document.getElementById('stSub');
  var scan = document.getElementById('scan'), runes = document.getElementById('runes');
  var steps = document.getElementById('pvSteps'), tmr = document.getElementById('tmr');
  var tmrV = document.getElementById('tmrV'), tmrF = document.getElementById('tmrF');
  var done = false, kalan = null, sonDurum = '';

  /* ── Yardımcılar ────────────────────────────────────────────────────────── */
  function setStep(n, bad){
    if (!steps) return;
    steps.setAttribute('data-step', n);
    Array.prototype.forEach.call(steps.children, function(el, i){
      var no = i + 1;
      el.className = 'pv-step ' + (no < n ? 'done' : (no === n ? (bad ? 'bad' : 'now') : ''));
    });
  }
  function swap(el){ el.classList.remove('state-swap'); void el.offsetWidth; el.classList.add('state-swap'); }

  /* Durumu yaz. ⚠️ Aynı durum tekrar gelirse metin YENİDEN OYNATILMAZ —
     15 sn'de bir aynı animasyonu tekrarlamak dikkat dağıtır (spec). */
  function set(cls, t, s, anahtar){
    var yeni = (anahtar || (cls + '|' + t));
    st.className = 'status' + (cls ? ' ' + cls : '');
    txt.textContent = t;
    sub.textContent = s;
    if (yeni !== sonDurum) { swap(txt); sonDurum = yeni; }
  }
  /* Onay rünleri — GERÇEK sayılardan. `required` 0 ise hiç çizilmez. */
  function setRunes(c, r){
    r = r || 0;
    if (!r) { runes.innerHTML = ''; return; }
    if (runes.children.length !== r) {
      runes.innerHTML = '';
      for (var i = 0; i < r; i++) { runes.appendChild(document.createElement('s')); }
    }
    Array.prototype.forEach.call(runes.children, function(el, i){
      el.className = i < c ? 'on' : '';
    });
  }
  function fmt(sec){
    if (sec <= 0) return 'expired';
    var m = Math.floor(sec/60), s = sec%60;
    return m + 'm ' + (s<10?'0':'') + s + 's';
  }
  /* Geri sayım çubuğu. Spec: normal teal/altın · son %25 amber · bitmeye yakın
     kısık crimson. YANIP SÖNME YOK. */
  function drawTimer(){
    if (kalan === null) return;
    tmrV.textContent = fmt(kalan);
    var oran = Math.max(0, Math.min(1, kalan / TOTAL));
    tmrF.style.transform = 'scaleX(' + oran.toFixed(4) + ')';
    tmr.classList.toggle('low', oran <= 0.25 && oran > 0.08);
    tmr.classList.toggle('crit', oran <= 0.08);
  }
  setInterval(function(){
    if (done || kalan === null) return;
    if (kalan > 0) { kalan--; drawTimer(); }
  }, 1000);

  function tamamla(){
    done = true;
    scan.classList.remove('flash'); scan.classList.add('done');
    st.className = 'status ok';
    if (!st.querySelector('.pv-burst')) {
      var b = document.createElement('span'); b.className = 'pv-burst';
      st.insertBefore(b, st.firstChild);
    }
    txt.innerHTML = '<span class="pv-tick" aria-hidden="true">✓</span>PAYMENT COMPLETE';
    sub.textContent = SOURCE_FILES
      ? 'Payment confirmed. We will contact you shortly.'
      : 'Your mushrooms have been added. You can close this window and return to the game.';
    setRunes(REQ, REQ);
    var art = document.querySelector('.pkgart'); if (art) art.classList.add('is-complete');
    tmr.style.display = 'none';
    var cw = document.getElementById('cancelWrap'); if (cw) cw.style.display = 'none';
    swap(txt); setStep(4, false);
  }

  function poll(){
    if (done) return;
    fetch('status.php?order=' + order + '&t=' + encodeURIComponent(token) + <?= json_encode($sfPayWorldSuffix) ?>, {cache:'no-store'})
      .then(function(r){ return r.json(); })
      .then(function(d){
        /* Spec 10: geçici yoklama hatası ÖDEME HATASI gibi görünmesin —
           kısık amber, aktif durum bozulmaz. */
        if (d.error) {
          st.classList.add('wait');
          sub.textContent = 'Network check interrupted — retrying automatically…';
          return;
        }
        st.classList.remove('wait');
        if (typeof d.expires_in === 'number' && d.expires_in > 0) { kalan = d.expires_in; drawTimer(); }

        if (d.granted) { tamamla(); return; }

        switch (d.status) {
          case 'unconfirmed':
            scan.classList.add('flash');
            set('', 'Payment detected — waiting for confirmations',
                'Your transaction is in the network. ' + d.confirmations + '/' + d.required +
                ' confirmations. Please keep this window open.', 'unconf');
            setRunes(d.confirmations, d.required);
            setStep(3, false);
            break;
          case 'confirming':
            scan.classList.add('flash');
            set('confirming', 'Confirming transaction — ' + d.confirmations + ' / ' + d.required + ' confirmations',
                SOURCE_FILES
                  ? 'Almost done. We will contact you after confirmation.'
                  : 'Almost done. Mushrooms are added automatically at ' + d.required + ' confirmations.',
                'confirming:' + d.confirmations);
            setRunes(d.confirmations, d.required);
            setStep(3, false);
            break;
          case 'underpaid':
            /* Spec 7: SAYFAYI SARSMA — yalnız durum kartına TEK kısa dürtme.
               ⚠️ Dürtme duruma GİRİŞTE olur, tekrarında DEĞİL: 15 sn'de bir
                  sarsılan bir kart panik yaratır, spec bunu açıkça yasaklıyor.
                  (İlk sürümde koşul tersti — ölçümde yakalandı.) */
            var yeniUnder = (sonDurum !== 'underpaid');
            set('err', 'Amount too low',
                'Received ' + d.received_btc + ' ' + COIN + ' of ' + d.expected_btc + ' ' + COIN +
                '. Please open a support ticket with order #' + order + '.', 'underpaid');
            if (yeniUnder) {
              st.classList.remove('nudge'); void st.offsetWidth; st.classList.add('nudge');
            }
            setRunes(0, 0); setStep(3, true);
            break;
          case 'expired':
            /* Spec 8: tarayıcı yavaşça durur, ışıması kısık crimson/griye söner.
               "Paranız kesin gitti" imasında BULUNMAZ. */
            done = true;
            scan.classList.remove('flash'); scan.classList.add('dead');
            kalan = 0; drawTimer(); tmr.classList.add('crit');
            set('err', 'Payment window expired',
                'No payment received in time. Start a new purchase, or open a ticket if you already sent coins — nothing is lost.', 'expired');
            setRunes(0, 0); setStep(2, true);
            /* ⚠️ İptal düğmesi KALDIRILIR: `done` olduğu için tıklama zaten
               erken dönüyordu → görünür ama hiçbir şey yapmayan ÖLÜ KONTROL
               kalıyordu (ölçümde yakalandı). Süresi dolmuş siparişte iptalin
               anlamı da yok. */
            var cwx = document.getElementById('cancelWrap'); if (cwx) { cwx.style.display = 'none'; }
            break;
          default:
            set('', 'Waiting for payment…',
                'Checking the blockchain automatically.', 'waiting');
            setRunes(0, d.required || REQ);
            setStep(2, false);
        }
      })
      .catch(function(){
        /* Ağ hatası: aktif durum KORUNUR, yalnız alt satır uyarır. */
        st.classList.add('wait');
        sub.textContent = 'Network check interrupted — retrying automatically…';
      });
  }

  poll();
  setInterval(poll, 15000); // 15 sn'de bir zincir kontrolü

  /* ── Kopyala düğmeleri — spec: `alert` YOK, 1.5 sn "Copied ✓" ───────────── */
  function kopyala(btn, metin){
    function tamam(){
      btn.classList.add('ok');
      btn.querySelector('.ic').textContent = '✓';
      btn.querySelector('.lb').textContent = 'Copied';
      clearTimeout(btn._t);
      btn._t = setTimeout(function(){
        btn.classList.remove('ok');
        btn.querySelector('.ic').textContent = '⧉';
        btn.querySelector('.lb').textContent = btn.getAttribute('data-tx');
      }, 1500);
    }
    if (navigator.clipboard && navigator.clipboard.writeText) {
      navigator.clipboard.writeText(metin).then(tamam, tamam);
    } else {
      /* Yedek: gizli alan üzerinden. Sessizce başarısız olmaz. */
      var ta = document.createElement('textarea');
      ta.value = metin; ta.setAttribute('readonly','');
      ta.style.position = 'fixed'; ta.style.left = '-9999px';
      document.body.appendChild(ta); ta.select();
      try { document.execCommand('copy'); } catch (e) {}
      document.body.removeChild(ta);
      tamam();
    }
  }
  document.getElementById('cpAddr').addEventListener('click', function(){
    kopyala(this, document.getElementById('addr').textContent.trim());
  });
  document.getElementById('cpAmt').addEventListener('click', function(){
    kopyala(this, document.getElementById('btcAmt').textContent.replace(/\s+[A-Z]{3,4}$/,'').trim());
  });

  /* ── Siparişi iptal et ───────────────────────────────────────────────────
     ⚠️ GÜVENLİK MANTIĞI AYNEN KORUNDU: onay sorusu duruyor, karar SUNUCUDA
        veriliyor. Zincire para geldiyse sunucu `payment_detected` döner ve
        düğme eski hâline gelir — ön yüz iptali asla kendi başına "başarılı"
        saymaz. */
  var cancelBtn = document.getElementById('cancelBtn');
  if (cancelBtn) {
    var cLb = cancelBtn.querySelector('.lb');
    cancelBtn.addEventListener('click', function(){
      if (done) return;
      if (!confirm('Cancel this order?\n\nOnly do this if you have NOT sent any coins.\nIf you already sent the payment, keep waiting or open a support ticket.')) return;

      cancelBtn.disabled = true;
      cancelBtn.classList.add('working');
      cLb.textContent = 'Cancelling…';
      fetch('cancel.php?order=' + order + '&t=' + encodeURIComponent(token) + <?= json_encode($sfPayWorldSuffix) ?>, {cache:'no-store'})
        .then(function(r){ return r.json(); })
        .then(function(d){
          if (d && d.ok) {
            done = true;
            scan.classList.add('dead');
            tmr.style.display = 'none';
            set('err','ORDER CANCELLED','You can close this window and start a new purchase whenever you like.','cancelled');
            document.getElementById('cancelWrap').style.display = 'none';
            setStep(1, false);
          } else {
            cancelBtn.disabled = false;
            cancelBtn.classList.remove('working');
            cLb.textContent = 'Cancel this order';
            set('err', d && d.error === 'payment_detected' ? 'Payment already detected' : 'Could not cancel',
                (d && d.message) ? d.message : 'Please try again or open a support ticket.', 'cancelfail');
            st.classList.remove('nudge'); void st.offsetWidth; st.classList.add('nudge');
          }
        })
        .catch(function(){
          cancelBtn.disabled = false;
          cancelBtn.classList.remove('working');
          cLb.textContent = 'Cancel this order';
        });
    });
  }

  window.addEventListener('beforeunload', function(ev){
    if (!done) { ev.preventDefault(); ev.returnValue = ''; }
  });
})();

/* ⚠️ GERİYE DÖNÜK UYUM: eski sürümde bu iki fonksiyon satır içi `onclick`ten
   çağrılıyordu. İşaretleme artık `addEventListener` kullanıyor ama fonksiyonlar
   duruyor — dışarıdan (ör. bir yer imi/otomasyon) çağıran bir şey varsa kırılmasın. */
function copyAddr(){ var b = document.getElementById('cpAddr'); if (b) b.click(); }
function copyAmt(){ var b = document.getElementById('cpAmt'); if (b) b.click(); }
</script>
<?php endif; ?>
</div>
<script src="/res/ui/dragscroll.js?v=<?= @filemtime($_SERVER["DOCUMENT_ROOT"]."/res/ui/dragscroll.js") ?: 1 ?>"></script>
<!-- N-6: tiklama sesi (kapatilabilir — menu > Settings) -->
<script src="/res/ui/clicksound.js?v=<?= @filemtime($_SERVER["DOCUMENT_ROOT"]."/res/ui/clicksound.js") ?: 1 ?>"></script>
</body>
</html>
