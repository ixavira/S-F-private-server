<?php
/**
 * sf/worldno.php — DUNYA NUMARASINI ISTEK ALANINDAN OKU  (D-250)
 *
 * ═══ NEDEN VAR ═══════════════════════════════════════════════════════════════
 * Veritabani secimi normalde `HTTP_HOST`tan yapiliyor (`s3.roadpvp.online` →
 * `roadpvpo76_s3`). Bu, TARAYICIDAN gelen sayfalar icin dogru calisiyor: oyuncu
 * hangi dunyadaysa pencere de o host'ta aciliyor ve cerezi de orada.
 *
 * ⛔ AMA ODEME VE DESTEK UCLARI OYUN ISTEMCISINDEN cagriliyor ve istemci onlarin
 *    adresini `config1.php`ten aliyor. O adres SAYFA ACILIRKEN yaziliyor — yani
 *    oyuncunun hangi dunyayi sececegi HENUZ BILINMIYOR. Adres tek olmak zorunda:
 *
 *      "link_support"           → .../support/?playerid=%playerid%&serverid=%serverid%
 *      "payment.paypal.url"     → .../payment/pay.php?ref=<playerid>_<paymentid>_<serverid>_<gameid>
 *      "payment.extras.coupons" → .../payment/coupon.php   (POST: paymentstring)
 *      offerwallUrl             → .../payment/manual.php?ref=<...>
 *
 *    Istemci bu adreslere `serverid`yi KENDISI dolduruyor (olculdu: gercek kupon
 *    istegi `paymentstring=4_1545570852_1_1`). Yani dunya bilgisi ISTEKTE VAR,
 *    yalniz okunmuyordu — `coupon.php` `$m[1]`i (playerid) aliyor, `pay.php`
 *    serverid'yi `$m[3]`te yakaliyor ama HIC KULLANMIYORDU.
 *
 * ═══ NASIL CALISIR ═══════════════════════════════════════════════════════════
 * Bu dosya `settings.php`ten ONCE yuklenir (bu yuzden hicbir seye bagimli
 * olamaz — ne `$db` ne ayarlar). `SF_WORLD_NO` sabitini kurar; `settings.php`
 * onu gorup veritabanini ona gore secer.
 *
 * ⚠️ HOST DAIMA KAZANIR. `s3.roadpvp.online`a gelen bir istekte host bir dunya
 *    soyluyorsa `SF_WORLD_NO` YOK SAYILIR — cunku oturum cerezleri host'a bagli,
 *    DB'yi baska dunyaya cevirmek oturumla celisirdi.
 * ⚠️ NUMARA `settings.php`TE DOGRULANIYOR (`$sfServerPasswords`). Tanimsiz bir
 *    numara gonderilirse s1'e duser; uydurma bir DB adina baglanma DENENMEZ.
 * ⚠️ Bu, yeni bir yetki acmiyor: her dunya kendi alt alan adindan ZATEN
 *    erisilebilir (`s5.roadpvp.online/payment/pay.php?ref=...`). Buradaki alan
 *    yalnizca "hangi dunya" sorusunu cevapliyor, kimlik dogrulamasi DEGIL —
 *    uclarin kendi dogrulamasi (token · players satiri) yerinde duruyor.
 */
declare(strict_types=1);

/**
 * Istekten ILK DOLU alani string olarak verir; POST once, sonra GET.
 * ⚠️ `is_string` SART: `?ref[]=x` gonderilirse deger DIZI olur ve `(string)`
 *    cast'i once "Array to string conversion" uyarisi, sonra tipli parametreye
 *    gecerken TypeError uretirdi. Dizi geldiginde alan YOK sayilir.
 */
function sf_world_req(string ...$anahtarlar): string
{
    foreach ($anahtarlar as $a) {
        foreach ([$_POST, $_GET] as $kaynak) {
            if (isset($kaynak[$a]) && is_string($kaynak[$a]) && trim($kaynak[$a]) !== '') {
                return $kaynak[$a];
            }
        }
    }
    return '';
}

/**
 * `4_1545570852_3_1` → 3.
 * Bicim: `<playerid>_<paymentid>_<serverid>_<gameid>` (istemci uretiyor).
 * ⚠️ Dorduncu parca ZORUNLU tutulmuyor (`_` ile bitmesi yeterli): olculen
 *    istekte dordu de vardi ama farkli istemci surumu daha az alan yollarsa
 *    sessizce 0 dondurup s1'e dusmek, yanlis dunyaya baglanmaktan iyidir.
 */
function sf_world_no_from_ref(string $ref): int
{
    return preg_match('/^\d+_\d+_(\d+)_/', trim($ref), $m) ? (int) $m[1] : 0;
}

/**
 * Dogrudan verilen bir `serverid` alanini okur (`support/` boyle cagriliyor).
 * ⚠️ Yalniz rakam kabul; uzunluk sinirli — `settings.php` zaten tabloyla
 *    dogruluyor ama buraya sinirsiz uzunlukta bir sayi gelmesinin anlami yok.
 */
function sf_world_no_from_field(string $deger): int
{
    return preg_match('/^\d{1,4}$/', trim($deger)) ? (int) $deger : 0;
}

/**
 * Adayi `SF_WORLD_NO` olarak sabitler. 0/negatif/asiri deger YOK SAYILIR.
 * ⚠️ Bir kez tanimlanir; ikinci cagri sessizce gecer (ayni istekte iki kaynak
 *    varsa ILKI kazanir — cagiran taraf siralamayi bilerek seciyor).
 */
function sf_world_no_define(int $no): void
{
    if ($no >= 1 && $no <= 9999 && !defined('SF_WORLD_NO')) {
        define('SF_WORLD_NO', $no);
    }
}
