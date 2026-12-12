<?php
/**
 * payment/coupon.php — KUPON KULLANMA UCU (itemshop "Cash Coupon")
 *
 * ═══ NEDEN BURADA, `req.php`'DE DEGIL ═══
 * Istemci wasm'i olculdu (`UseVoucherCommand_DoExecute`): kupon kodu normal oyun
 * protokolunden GECMIYOR. Istemci bir `WWWForm` kurup `CustomRequest.Send()` ile
 * **ayri bir HTTP POST** atiyor; hedef `config1.php` icindeki
 * `payment.extras.coupons.api` URL'i. Kanit: `sf_anticheat_requests` icinde
 * voucher/coupon/redeem adli HICBIR act yok.
 *
 * ═══ YANIT BICIMI — OLCULDU ═══
 * `VoucherDialog_OnSuccess` yaniti `String.IndexOf(metin, 123)` ile tariyor.
 * **123 = `{`** ⇒ istemci ilk `{`ten itibaren **JSON** bekliyor. Bu yuzden
 * cikti JSON ve basina hicbir sey basilmiyor (uyari/BOM cikti JSON'u bozar).
 *
 * ⚠️ OTURUM COREZINE GUVENILEMEZ: istek oyun istemcisinden geliyor, tarayici
 *    oturumu yok. Kimlik POST/GET alanindan okunuyor ve `players` tablosuyla
 *    dogrulaniyor. Bu ucta oyuncu SECIMI yok — gonderilen kimlik neyse o.
 *
 * ═══ ALAN ADLARI — GERCEK ISTEKTEN OLCULDU (2026-08-16) ═══
 * Wasm'da 3 `WWWForm.AddField` cagrisi vardi ama adlari string literal oldugu
 * icin statik cozulemedi. Uca gecici sonda konup TEK bir oyun ici deneme yapildi:
 *
 *     coupon=ZWQtBvXtYC3j&paymentstring=4_1545570852_1_1&lang=en
 *     Content-Type: application/x-www-form-urlencoded
 *
 *   · `coupon`        → kupon kodu
 *   · `paymentstring` → `<playerid>_<...>_<serverid>_<gameid>`  ⇒ OYUNCU KIMLIGI
 *                       ILK parcada (itemshop `ref` kalibinin ayni yapisi)
 *   · `lang`          → istemci dili (su an kullanilmiyor)
 *
 * ⛔ ILK SURUMDE BU YUZDEN CALISMIYORDU: kodu dogru okuyordum ama oyuncu
 *    kimligini `playerid/pid/ref` altinda ariyordum; istemci onu `paymentstring`
 *    icinde gonderiyor ⇒ "Could not identify your character" ile dusuyordu.
 *    (Apache kaydi: POST 200 · `sf_coupons.used` 0'da kaliyordu.)
 *
 * ⚠️ Yedek adlar BILEREK korunuyor: farkli istemci surumu baska ad kullanirsa
 *    sessizce olmesin. Guvenlik acigi degil — kimlik yine `players` ile
 *    dogrulaniyor ve kupon oyuncu basina tek kullanimlik.
 */

declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

/* ═══ DUNYA SECIMI — `settings.php`ten ONCE  (D-250) ══════════════════════════
 * Istemci bu uca `config1.php`teki SABIT adresle POST atiyor
 * (`payment.extras.coupons.api`); adres sayfa acilirken yazildigi icin alt alan
 * adi TASIMIYOR ⇒ host'tan dunya cikmaz, DB s1'e duserdi. Dunya bilgisi ZATEN
 * geliyordu: olculen gercek istek `paymentstring=4_1545570852_1_1`, ucuncu parca
 * `serverid`. Eskiden yalniz ILK parca (playerid) okunuyordu ⇒ World2+ oyuncusu
 * kupon kullanamiyor ("Could not identify your character"), ya da s1'deki ayni
 * ID'li BASKA oyuncunun kuponu yaniyordu.
 * ⚠️ `sf_coupon_field()` bu noktada HENUZ TANIMLI DEGIL (asagida) — bu yuzden
 *    ayni yedek ad listesi `sf_world_req` ile tekrarlaniyor. */
require_once __DIR__ . '/../sf/worldno.php';
sf_world_no_define(sf_world_no_from_ref(sf_world_req('paymentstring', 'ref')));
require_once __DIR__ . '/../settings.php';
require_once __DIR__ . '/../sf/coupon.php';

/**
 * ═══ ISTEMCININ HATA SOZLESMESI — DIL PAKETINDEN OLCULDU ═══
 * Istemci hata kodunu alip basina `voucher_error_` ekleyerek diliyor.
 * `global-metadata.dat` icindeki KESIN liste (ofset 4909560):
 *   account_too_old · already_used · code_expired · code_invalid ·
 *   code_invalid_format · code_not_ready · internal · level_too_high ·
 *   only_one_code · player_id_invalid · service_unavailable · too_many_trials
 * Basari icin `voucher_success` ("The coupon has been successfully cashed.").
 *
 * ⚠️ Bu adlardan `already_used`, `only_one_code`, `level_too_high` dil paketinde
 *    YOKTU (uzun varyantlari vardi) — 21 dosyaya eklendi, yoksa ekranda ham
 *    anahtar cikardi.
 *
 * ⚠️ JSON ANAHTAR ADI OLCULEMEDI: yanit adlandirilmis bir DTO'ya cevrilmiyor
 *    (metadata'da VoucherResponse/CouponResponse yok), `IndexOf('{')` + genel
 *    JSON ayristirma yapiliyor. Bu yuzden kod BIRDEN COK makul anahtarda
 *    ayni anda veriliyor (`error`/`errorcode`/`code`/`status`). Fazladan anahtar
 *    zarar vermez; eksik anahtar dialogu sessizce kapatir (yasandi).
 */
/**
 * ⚠️ ANAHTAR ADI HENUZ KESINLESMEDI — neden bu kadar cok anahtar var:
 *
 * Oyun ici olcum (2026-08-16): GECERLI kodda basari ekrani geldi, GECERSIZ kodda
 * da BASARI ekrani geldi. Istemcinin karari:
 *     `if (alan == "") → basari ekrani; degilse → hata yolu`
 * Yani hatali durumda o alan bizde HALA BOS kaliyor ⇒ o turda kullandigim
 * `error/errorcode/code/status/message` anahtarlarindan HICBIRI dogru degil
 * (hepsi doluydu ama yine basari dali secildi).
 *
 * Yanit adlandirilmis bir DTO'ya cevrilmiyor (metadata'da VoucherResponse yok),
 * bu yuzden alan adi statik cozulemedi. Cozum: makul TUM adlar ayni degeri
 * tasiyor. Newtonsoft eslesmeyen anahtarlari yok sayar, fazlalik zararsizdir;
 * EKSIK anahtar ise hatayi basariya cevirir — kabul edilemez.
 *
 * ⇒ Dogru ad ogrenilince liste TEK ada indirilmeli (bu yorum da guncellenmeli).
 */
function sf_coupon_out(bool $ok, string $message, string $clientCode = '', array $extra = []): void
{
    /* ★★★ HATA = HTTP HATA DURUMU — ÖLÇÜLDÜ, tahmin değil.
       `CustomRequest.Send()` iki geri çağırma alıyor: başarı ve hata.
       `CustomRequest_Error` YALNIZCA taşıma/HTTP hatasında tetikleniyor
       (gövdesi: Debug.Log + hata delegesini çağır).
       `VoucherDialog_OnError` ile `_OnSuccess` **BİREBİR aynı yapıda**: ikisi de
       `IndexOf('{')` yapıp AYNI hedef tipe (4022768) ayrıştırıyor.
       ⇒ Başarı/hata ayrımı JSON İÇERİĞİNDE DEĞİL, **HTTP DURUM KODUNDA**.

       ⛔ İlk sürümler her şeye 200 dönüyordu; bu yüzden geçersiz kodda bile
          BAŞARI ekranı çıkıyordu (oyun içinde iki kez doğrulandı) ve JSON'a kaç
          farklı hata anahtarı koyarsak koyalım değişmedi. */
    if (!$ok) {
        http_response_code(400);
    }

    /* Hata halinde DOLU, basari halinde BOS olmasi gereken adaylar. */
    $hataAdlari = ['error', 'errorcode', 'errorCode', 'error_code', 'err',
                   'errormessage', 'errorMessage', 'errortext', 'errorText',
                   'errmsg', 'reason', 'failure', 'fault', 'result', 'detail'];

    $body = ['success' => $ok, 'ok' => $ok, 'status' => $ok ? 'ok' : 'error'];
    foreach ($hataAdlari as $ad) {
        $body[$ad] = $ok ? '' : $clientCode;
    }
    /* `message`/`code` ayri: basaridayken de anlamli deger tasiyabilirler, ama
       ayni mantiga uyuyorlar ki yanlislikla "hata" sanilmasin. */
    $body['code']    = $ok ? '' : $clientCode;
    $body['message'] = $ok ? '' : $message;

    echo json_encode(array_merge($body, $extra), JSON_UNESCAPED_UNICODE);
    exit;
}

/** POST ve GET icinde, verilen adlardan ILK dolu olani dondurur. */
function sf_coupon_field(array $names): string
{
    foreach ($names as $n) {
        foreach ([$_POST, $_GET] as $src) {
            if (isset($src[$n]) && trim((string) $src[$n]) !== '') {
                return trim((string) $src[$n]);
            }
        }
    }
    return '';
}

try {
    $db = new PDO(
        "mysql:host=$database_host;dbname=$database_name;charset=utf8mb4",
        $database_user, $database_password,
        [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
    );
} catch (Throwable $e) {
    sf_coupon_out(false, 'Server is busy, please try again.', 'service_unavailable');
}

/* ★ `coupon` gercek ad (olculdu); digerleri farkli surumler icin yedek. */
$code = sf_coupon_field(['coupon', 'code', 'couponcode', 'coupon_code',
                         'voucher', 'vouchercode', 'key', 'betaKey', 'c']);
if ($code === '') {
    sf_coupon_out(false, 'Please enter a coupon code.', 'code_invalid_format');
}

/* ★ OYUNCU KIMLIGI — istemci bunu `paymentstring` icinde yolluyor (olculdu):
   `4_1545570852_1_1` → ILK parca oyuncu kimligi. `ref` de ayni yapida
   (itemshop odeme ucu), ikisi de kabul ediliyor. */
$playerId = 0;
$ps = sf_coupon_field(['paymentstring', 'ref']);
if ($ps !== '' && preg_match('/^(\d+)_/', $ps, $m)) {
    $playerId = (int) $m[1];
}
if ($playerId <= 0) {
    /* Yedek: duz alan adlari (farkli istemci surumu). */
    $playerId = (int) sf_coupon_field(['playerid', 'player_id', 'pid', 'playerId', 'p']);
}
if ($playerId <= 0) {
    sf_coupon_out(false, 'Could not identify your character.', 'player_id_invalid');
}

/* Oyuncu gercekten var mi — uydurma kimlikle odul alinmasin. */
try {
    $st = $db->prepare('SELECT ID FROM players WHERE ID = :i LIMIT 1');
    $st->execute([':i' => $playerId]);
    if ($st->fetchColumn() === false) {
        sf_coupon_out(false, 'Could not identify your character.', 'player_id_invalid');
    }
} catch (Throwable $e) {
    sf_coupon_out(false, 'Server is busy, please try again.', 'service_unavailable');
}

$res = sf_coupon_redeem($db, $code, $playerId);
if (empty($res['ok'])) {
    sf_coupon_out(false, (string) ($res['error'] ?? 'This coupon code is not valid.'), (string) ($res['code'] ?? 'code_invalid'));
}

/* ⚠️ Odul ZATEN verildi (`sf_coupon_redeem` → `sf_reward_grant`). Istemci
   guncel degerleri bir sonraki `poll`/`playerSave` ile alir; burada oyun
   protokolu paketi URETILMEZ — bu uc oyun protokolunun disinda. */
sf_coupon_out(true, 'The coupon has been successfully cashed.', '', [
    'reward' => sf_reward_summary((array) ($res['reward'] ?? [])),
]);
