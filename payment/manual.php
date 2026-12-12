<?php
/**
 * Manuel ödeme / ticket bilgi ekranı.
 *
 * Itemshop'taki offerwall butonu ("DOESN'T WORK") buraya yönlendirilir:
 *   client -> offerwall(param) -> thegame.js -> playaOfferwall.show(offerwallUrl + param)
 *   offerwallUrl = /payment/manual.php?ref=   (index.php'de tanımlı)
 *   param formatı: <playerid>_<paymentid>_<serverid>_<gameid>
 *
 * Offerwall modal'ı bu sayfayı iframe içinde açar → sayfa self-contained (dış CDN yok).
 */
declare(strict_types=1);

ini_set('display_errors', '0');
/* ═══ DUNYA SECIMI — `settings.php`ten ONCE  (D-250) ══════════════════════════
 * `index.php`teki `offerwallUrl` SABIT bir adres (sayfa acilirken yaziliyor,
 * oyuncunun dunyasi henuz belli degil) ⇒ host'tan dunya cikmaz. Dunya bilgisi
 * istemcinin ekledigi `ref`in ucuncu parcasinda: `<pid>_<payid>_<serverid>_<gid>`.
 * ⚠️ Asagidaki `$playerId` AYNI `ref`ten okunuyor; dunya secilmeden once DB'ye
 *    dokunulmuyor, o yuzden sira dogru. */
require_once __DIR__ . '/../sf/worldno.php';
sf_world_no_define(sf_world_no_from_ref(sf_world_req('ref')));
require_once __DIR__ . '/../settings.php';
// Açık ödeme yöntemlerini sayfada isimlendirmek için (sf_pay_enabled_coins).
// DB'ye dokunmaz — yalnız ayarları okuyan saf fonksiyonlar kullanılır.
require_once __DIR__ . '/../sf/payment.php';

// ref: <playerid>_<paymentid>_<serverid>_<gameid> — yalnız rakam/alt çizgi kabul edilir (XSS/injection koruması)
$ref       = (string) ($_GET['ref'] ?? '');
$playerId  = 0;
$refClean  = '';
if (preg_match('/^(\d+)_(\d+)_(\d+)_(\d+)/', $ref, $m)) {
    $playerId = (int) $m[1];
    $refClean = $m[0];
}

$e = static fn(string $s): string => htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= $e($gameName) ?> — Manual Payment</title>
<link rel="stylesheet" href="/res/ui/gameframe.css?v=<?= @filemtime($_SERVER["DOCUMENT_ROOT"]."/res/ui/gameframe.css") ?: 1 ?>">
<style>
/* ══════════════════════════════════════════════════════════════════════════
   "DOESN'T WORK" EKRANI — TEMA (D-241)
   Itemshop'taki offerwall butonunun actigi sayfa. Kavram: ODEME TERMINALI
   DEGIL, **destek masasi** — otomatik odeme penceresinden daha SAKIN olmali
   (spec: "Adventurer Support Desk"). O yuzden burada sayac, nabiz, tarama
   animasyonu YOK; yalnizca cok yavas fener isigi ve hafif toz.

   ⚠️ Renk paleti ortak temadan (`/res/ui/gameframe.css`, --gf-*). Yeni renk
      tanimlanmiyor. Sinif adlari MEVCUT isaretlemeyle ayni — govde HTML'i
      degismedi, yalniz gorunum katmani yenilendi.
   ══════════════════════════════════════════════════════════════════════════ */
html{overflow-x:clip}
/* ⚠️ SECICI `body.gf-page` OLMAK ZORUNDA, duz `body` DEGIL: gameframe.css
   icinde `body.gf-page{background:… bg-dark.jpg …}` var (ozgulluk 0,1,1) ve
   duz `body` (0,0,1) kuralini siradan bagimsiz EZIYOR. Ilk denemede tam bu
   oldu — olculdu: arkaplan `manual-bg.webp` yerine `bg-dark.jpg` kaliyordu. */
body.gf-page{padding:18px 12px 26px;position:relative;min-height:100vh;
  background:#050e16 url("/res/theme/manual-bg.webp") center top/cover no-repeat}
/* Karartma perdesi: kaynak gorselin ortasi zaten bos, ustune bu geliyor ki
   metin kontrasti her ekran boyunda garanti olsun. */
body.gf-page::before{content:"";position:fixed;inset:0;z-index:0;pointer-events:none;
  background:
    radial-gradient(86% 62% at 50% 34%,rgba(5,14,22,.52),rgba(4,11,18,.88) 76%),
    linear-gradient(180deg,rgba(4,12,20,.62),rgba(3,9,15,.92))}
/* Cok yavas nefes alan sicak fener isigi (kaynak gorselde solda ve sagda
   mesaleler var) + hafif mavi sis. Tek katman, yalniz `opacity` oynuyor. */
body.gf-page::after{content:"";position:fixed;inset:0;z-index:0;pointer-events:none;opacity:.5;
  background:
    radial-gradient(20% 24% at 7% 62%,rgba(255,186,96,.16),transparent 72%),
    radial-gradient(18% 22% at 87% 70%,rgba(255,186,96,.13),transparent 74%),
    radial-gradient(46% 40% at 50% 20%,rgba(90,150,210,.10),transparent 76%);
  animation:mp-lantern 9s ease-in-out infinite}
@keyframes mp-lantern{50%{opacity:.28}}

/* Oyunun kendi parsomen cercevesi KORUNUYOR (window3.png). */
.scroll{width:100%;max-width:680px;margin:0 auto;border:34px solid transparent;
  border-image:url("/res/img/sfgame/window3.png") 38 fill stretch;
  padding:18px 22px 22px;position:relative;z-index:1;
  animation:mp-in .42s cubic-bezier(.22,.68,.32,1)}
@keyframes mp-in{from{opacity:0;transform:translateY(14px)}to{opacity:1;transform:none}}
.scroll h1{text-shadow:0 2px 16px rgba(232,196,106,.26),0 2px 4px #000}
.sub{color:var(--gf-dim);font-size:12px;margin-bottom:12px}
.notice{background:rgba(232,196,106,.14);border:1px solid rgba(232,196,106,.5);color:var(--gf-warn);
  padding:10px 12px;border-radius:5px;margin-bottom:12px;font-size:12.5px;
  box-shadow:inset 0 0 20px rgba(232,196,106,.07)}
/* Altın gradyan ayıraç — ortak temadaki .gf-sep ile aynı dil */
.divider{height:1px;margin:14px 0;background:linear-gradient(90deg,transparent,rgba(232,196,106,.45),transparent)}

/* ── Referans kodu: sayfanin MERKEZI ─────────────────────────────────────── */
.ref{position:relative;overflow:hidden;
  background:linear-gradient(180deg,var(--gf-glass),rgba(8,29,37,.72));
  -webkit-backdrop-filter:blur(9px) saturate(1.15);
  backdrop-filter:blur(9px) saturate(1.15);
  border:1px solid var(--gf-line);border-radius:var(--gf-radius);
  box-shadow:0 1px 0 var(--gf-glass-hi) inset,var(--gf-shadow);
  padding:12px 14px}
/* Cok belirsiz, cok yavas donen isik — "muhurlu belge" hissi. Dikkat dagitmasin
   diye hem yavas hem soluk. */
.ref::before{content:"";position:absolute;inset:-40%;pointer-events:none;opacity:.16;
  background:conic-gradient(from 0deg,transparent 0 78%,rgba(232,196,106,.9) 88%,transparent 100%);
  animation:mp-seal 14s linear infinite}
@keyframes mp-seal{to{transform:rotate(360deg)}}
.ref > *{position:relative}
.label{font-size:11px;color:#8bb3c4;text-transform:uppercase;letter-spacing:.5px;margin-bottom:4px}
/* Referans kodu: pay.php'deki Bitcoin adresiyle AYNI görünüm (tutarlılık) */
.code{font-family:Consolas,monospace;font-size:16px;color:var(--gf-gold-bright);word-break:break-all;
  text-shadow:0 1px 3px #000;
  background:rgba(6,20,26,.85);border:1px solid rgba(200,160,70,.4);border-radius:5px;
  padding:9px 10px;box-shadow:inset 0 0 12px rgba(232,196,106,.10)}
.hint{font-size:11.5px;color:var(--gf-dim);margin-top:6px}
.soon{margin-top:14px;color:var(--gf-dim);font-size:12px}
ol,ul{margin:8px 0 0 18px}
li{margin:4px 0}

/* ── Kopyala dugmesi ─────────────────────────────────────────────────────────
   Spec: "alert KULLANMA, dugmeyi 1.5 sn 'Copied ✓' yap". Mevcut akisa
   dokunmuyor — sayfa yalniz metin gosteriyor, form/POST yok. */
.copy{margin-top:10px;display:inline-flex;align-items:center;gap:7px;
  padding:8px 16px;font-size:12px;font-weight:700;letter-spacing:.5px;cursor:pointer;
  color:var(--gf-dim);background:rgba(10,22,30,.72);
  border:1px solid var(--gf-line);border-radius:5px;
  transition:color .16s,border-color .16s,background .16s,transform .16s}
.copy:hover{color:var(--gf-gold-bright);border-color:rgba(232,196,106,.5);
  background:rgba(20,45,58,.8);transform:translateY(-1px)}
.copy:active{transform:translateY(1px)}
.copy:focus-visible{outline:2px solid var(--gf-gold-bright);outline-offset:2px}
.copy.is-done{color:#a8f0c4;border-color:rgba(132,230,168,.55);
  background:rgba(20,58,40,.75);box-shadow:0 0 16px rgba(132,230,168,.22)}
.copy.is-done .ic{animation:mp-check .34s cubic-bezier(.2,1.3,.4,1)}
@keyframes mp-check{from{transform:scale(.4);opacity:0}to{transform:none;opacity:1}}
/* Kod yoksa kopyalanacak sey de yok — dugme cizilmez (asagida PHP kosulu). */

@media (max-width:520px){
  .scroll{border-width:20px;padding:14px 14px 18px}
  .code{font-size:14px}
}
@media (prefers-reduced-motion:reduce){
  *,*::before,*::after{animation:none !important;transition:none !important}
}
</style>
</head>
<body class="gf-page">
  <div class="scroll">
    <h1>Manual Payment</h1>
    <div class="sub"><?= $e($gameName) ?></div>

    <?php
      /* Açık ödeme yöntemleri settings.php'den okunur — sayfada sabit "Bitcoin"
         yazmaz; LTC tek başına açıksa metin ona göre değişir. (N1a) */
      $payNames = array_map(static fn(array $c): string => (string) $c['name'], sf_pay_offerable_coins());
      $payList  = $payNames ? implode(' or ', array_values($payNames)) : '';
    ?>
    <?php if ($payList !== ''): ?>
    <div class="notice">
      <b>You don't need this page to buy mushrooms.</b><br>
      Automatic <b><?= $e($payList) ?> payment</b> is available: close this window, pick a package in the shop
      and press <b>Buy</b>. You get your own payment address and the mushrooms are credited
      automatically once the payment is confirmed.
    </div>

    <p style="font-size:13.5px;line-height:1.55;margin:14px 0 0">
      Use manual payment only if you cannot pay with <?= $e($payList) ?>, or if something went wrong
      with an order (for example you paid but received nothing).
    </p>
    <?php else: ?>
    <p style="font-size:13.5px;line-height:1.55;margin:14px 0 0">
      Automatic payment is currently unavailable. Please contact support with the
      reference code below to arrange the payment manually.
    </p>
    <?php endif; ?>

    <ol>
      <li>Contact support with the reference code below.</li>
      <li>Write which package you want, or the order number that had the problem.</li>
      <li>An administrator will get back to you and arrange the payment.</li>
      <li>Once confirmed, the mushrooms are added to your account manually.</li>
    </ol>

    <div class="divider"></div>

    <div class="ref">
      <div class="label">Your reference code</div>
      <div class="code" id="refCode"><?= $refClean !== '' ? $e($refClean) : '—' ?></div>
      <?php if ($playerId > 0): ?>
        <div class="hint">Player ID: <?= $playerId ?> · include this code in your ticket</div>
      <?php else: ?>
        <div class="hint">Reference code unavailable — please state your character name in the ticket.</div>
      <?php endif; ?>
      <?php /* Kod yoksa dugme cizilmez — kopyalanacak bir sey olmadan dugme
               gostermek bozuk gorunur. */ ?>
      <?php if ($refClean !== ''): ?>
        <button type="button" class="copy" id="copyRef">
          <span class="ic" aria-hidden="true">⧉</span><span class="tx">Copy reference</span>
        </button>
      <?php endif; ?>
    </div>

    <?php if ($payList !== ''): ?>
    <div class="soon">
      Automatic <?= $e($payList) ?> payment is <b>already active</b> in the shop — this page is only for manual help.
    </div>
    <?php endif; ?>
  </div>
<?php if ($refClean !== ''): ?>
<script>
/* Referans kodunu kopyala. ⚠️ `alert` YOK (spec): dugme 1.5 sn "Copied ✓" olur.
   `navigator.clipboard` yalniz guvenli baglamda (https/localhost) var; iframe
   icinde reddedilebilir → `execCommand` yedegi. Ikisi de olmazsa kod SECILIR,
   boylece kullanici elle Ctrl+C yapabilir; sessizce basarisiz olmaz. */
(function () {
  'use strict';
  var d = document.getElementById('copyRef'), k = document.getElementById('refCode');
  if (!d || !k) { return; }
  var tx = d.querySelector('.tx'), ic = d.querySelector('.ic'), sifirla = null;

  function tamam() {
    d.classList.add('is-done');
    ic.textContent = '✓';
    tx.textContent = 'Copied';
    clearTimeout(sifirla);
    sifirla = setTimeout(function () {
      d.classList.remove('is-done');
      ic.textContent = '⧉';
      tx.textContent = 'Copy reference';
    }, 1500);
  }
  function sec() {
    try {
      var r = document.createRange(); r.selectNodeContents(k);
      var s = getSelection(); s.removeAllRanges(); s.addRange(r);
    } catch (e) {}
  }
  d.addEventListener('click', function () {
    var metin = (k.textContent || '').trim();
    if (!metin || metin === '—') { return; }
    if (navigator.clipboard && navigator.clipboard.writeText) {
      navigator.clipboard.writeText(metin).then(tamam, function () { sec(); tamam(); });
      return;
    }
    sec();
    try { document.execCommand('copy'); } catch (e) {}
    tamam();
  });
})();
</script>
<?php endif; ?>
<script src="/res/ui/dragscroll.js?v=<?= @filemtime($_SERVER["DOCUMENT_ROOT"]."/res/ui/dragscroll.js") ?: 1 ?>"></script>
<!-- N-6: tiklama sesi (kapatilabilir — menu > Settings) -->
<script src="/res/ui/clicksound.js?v=<?= @filemtime($_SERVER["DOCUMENT_ROOT"]."/res/ui/clicksound.js") ?: 1 ?>"></script>
</body>
</html>
