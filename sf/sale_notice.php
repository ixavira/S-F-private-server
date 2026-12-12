<?php
/* ═══ SATIŞ DUYURUSU — "RoadPVP.online is for sale"  (2026-09-28) ═════════════
   Kullanıcı isteği: landing açılınca ve oyunda yükleme bitince AYNI İngilizce
   uyarı çıksın; oyuncu kapatıp oyununa devam etsin, oyuna hiçbir etkisi olmasın.

   KULLANIM: çağıran `$saleNoticeMode` verip include eder.
     · 'landing' → landing.php, sayfa açılınca gösterir
     · 'game'    → index.php, yükleme perdesi (#sfLoad) kalkınca gösterir
   KAPATMAK: bu dosyayı silmek ya da adını değiştirmek yeter. Çağıranlar
     `is_file()` ile bakıyor; dosya yoksa tek bayt basılmaz, sayfa aynen çalışır.

   ⚠️ OYUNA ETKİ YOK — bilinçli kararlar:
     · Kutu açıkken tuşlar ve tıklamalar `window` capture aşamasında durduruluyor:
       Unity bir tuşa/tıklamaya, görmediği bir ekranın arkasından tepki vermesin.
       Yutulan bir tuşun BIRAKILIŞI da yutuluyor, kutu açılmadan önce basılmış
       tuşunki ise oyuna geçiyor ⇒ oyunda "takılı kalan tuş" olmaz.
     · Kapanınca kutu DOM'dan silinir, dinleyiciler kaldırılır: canvas'ın
       üstünde tıklama yutan şeffaf bir katman ya da iz kalmaz.
     · backdrop-filter / sonsuz animasyon YOK: WebGL karesi her karede yeniden
       bulanıklaştırılmasın, düşük donanımda FPS düşmesin.
     · Oyunda e-posta bağlantısı yeni sekmede açılır: tarayıcıda web tabanlı bir
       mailto işleyicisi (ör. Gmail) kayıtlıysa aynı sekme oyundan çıkmasın.
   2026-10-04 GÜNCELLEME: fiyat €400 → €150, sahibin İngilizce mesajı eklendi,
     liste: domain + 1 yıl hosting + sunucu dosyaları + Cloudflare hesabı.
     Kapatma 5 sn KİLİTLİ: X, düğme, Escape/Enter ve boş alana tıklama ilk 5 sn
     hiçbir şey yapmaz (hide() içinde unlockAt kontrolü), düğmede geri sayım var.
   ⚠️ sf/ web'e kapalı (sf/.htaccess) → bu dosya yalnız include ile çalışır. */

if (!isset($saleNoticeMode)) {
    return;
}
$rpsGame = $saleNoticeMode === 'game';
?>
<style>
#rpSale{
  --rps-txt:#f3effa;--rps-txt2:#c9c2d6;--rps-txt3:#9a93aa;
  --rps-g1:#f6e2a4;--rps-g2:#d4ab5e;--rps-g3:#8a642a;
  --rps-metal:linear-gradient(140deg,#f6e2a4 0%,#d4ab5e 18%,#8a642a 44%,#d4ab5e 66%,#f6e2a4 80%,#8a642a 100%);
  --rps-title:"Almendra","Palatino Linotype","Book Antiqua",Palatino,Georgia,serif;
  --rps-ui:"Rubik","Trebuchet MS",system-ui,-apple-system,"Segoe UI",Roboto,sans-serif;
  position:fixed;inset:0;z-index:3000;display:none;
  overflow-y:auto;overscroll-behavior:contain;-webkit-overflow-scrolling:touch;
  padding:max(16px,env(safe-area-inset-top)) 16px max(16px,env(safe-area-inset-bottom));
  background:radial-gradient(120% 90% at 50% 40%,rgba(10,9,17,.68),rgba(6,5,11,.92));
  -webkit-tap-highlight-color:transparent;text-align:center}
#rpSale.is-open{display:flex}
#rpSale.is-closing{opacity:0;pointer-events:none;transition:opacity .18s ease}
#rpSale *,#rpSale *::before,#rpSale *::after{box-sizing:border-box;margin:0;padding:0;font-family:var(--rps-ui)}
#rpSale :focus{outline:none}
#rpSale :focus-visible{outline:2px solid var(--rps-g1);outline-offset:3px}
#rpSale .rps-card{position:relative;margin:auto;width:100%;max-width:460px;padding:7px;border-radius:18px;background:var(--rps-metal);
  box-shadow:0 1px 0 rgba(255,255,255,.5) inset,0 0 0 1px rgba(0,0,0,.55),0 40px 80px -28px rgba(0,0,0,.95);
  animation:rps-in .42s cubic-bezier(.22,.61,.36,1) both}
@keyframes rps-in{from{opacity:0;transform:translateY(14px) scale(.98)}to{opacity:1;transform:none}}
#rpSale .rps-in{position:relative;border-radius:12px;padding:30px 28px 24px;color:var(--rps-txt);
  background:radial-gradient(90% 60% at 50% 0%,rgba(246,226,164,.13),transparent 64%),linear-gradient(180deg,#1b1826,#0f0d16);
  box-shadow:0 0 0 1px rgba(0,0,0,.6) inset}
#rpSale .rps-x{position:absolute;top:10px;right:10px;display:grid;place-items:center;width:36px;height:36px;border:0;border-radius:50%;
  background:transparent;color:var(--rps-txt3);cursor:pointer;transition:color .2s,background-color .2s}
#rpSale .rps-x:hover{color:var(--rps-txt);background:rgba(243,239,250,.08)}
#rpSale .rps-x svg{width:14px;height:14px;display:block}
#rpSale .rps-eye{display:flex;align-items:center;justify-content:center;gap:12px;
  font:600 11px/1 var(--rps-ui);letter-spacing:.3em;text-transform:uppercase;color:var(--rps-g2)}
#rpSale .rps-eye::before,#rpSale .rps-eye::after{content:"";width:34px;height:1px;background:linear-gradient(90deg,transparent,var(--rps-g2),transparent)}
#rpSale h2{margin-top:14px;font:700 clamp(28px,7.4vw,36px)/1.05 var(--rps-title);color:var(--rps-txt);text-wrap:balance}
#rpSale h2 span{display:block;font-family:var(--rps-title);color:var(--rps-g1)}
#rpSale .rps-price{margin-top:18px;font:700 46px/1 var(--rps-ui);font-variant-numeric:tabular-nums;color:var(--rps-g1);
  text-shadow:0 2px 18px rgba(246,226,164,.2)}
#rpSale .rps-lead{margin-top:8px;font:400 15px/1.5 var(--rps-ui);color:var(--rps-txt2)}
#rpSale .rps-msg{margin:16px auto 0;max-width:380px;display:grid;gap:9px;text-align:left;font:400 14px/1.55 var(--rps-ui);color:var(--rps-txt2)}
#rpSale .rps-msg b{font-weight:600;color:var(--rps-txt)}
#rpSale .rps-msg .rps-thx{color:var(--rps-g1);font-weight:500}
#rpSale .rps-b .rps-lead{margin-top:18px}
#rpSale .rps-x.is-locked,#rpSale .rps-go.is-locked{opacity:.45;cursor:not-allowed}
#rpSale .rps-go.is-locked:hover{background-position:0 0;transform:none}
#rpSale .rps-list{list-style:none;margin:12px auto 0;max-width:340px;display:grid;gap:10px;text-align:left}
#rpSale .rps-list li{position:relative;padding-left:24px;font:400 15px/1.45 var(--rps-ui);color:var(--rps-txt2)}
#rpSale .rps-list b{font-weight:600;color:var(--rps-txt)}
#rpSale .rps-list li::before{content:"";position:absolute;left:3px;top:.52em;width:9px;height:9px;border-radius:2px;transform:rotate(45deg);
  background:linear-gradient(135deg,#fff 0%,var(--rps-g2) 45%,var(--rps-g3) 100%);box-shadow:0 0 0 2px rgba(0,0,0,.45)}
#rpSale .rps-rule{height:1px;margin:22px 0 18px;background:linear-gradient(90deg,transparent,rgba(246,226,164,.35),transparent)}
#rpSale .rps-ask{font:400 14px/1.4 var(--rps-ui);color:var(--rps-txt2)}
#rpSale .rps-mail{margin-top:10px;display:flex;flex-wrap:wrap;justify-content:center;gap:8px}
#rpSale .rps-mail a{display:inline-flex;align-items:center;min-height:44px;padding:0 16px;border-radius:12px;
  border:1px solid rgba(246,226,164,.45);background:rgba(246,226,164,.06);color:var(--rps-g1);text-decoration:none;
  font:600 16px/1.2 var(--rps-ui);letter-spacing:.02em;overflow-wrap:anywhere;-webkit-user-select:text;user-select:text;
  transition:background-color .2s,border-color .2s}
#rpSale .rps-mail a:hover{background:rgba(246,226,164,.12);border-color:var(--rps-g1)}
#rpSale .rps-copy{min-height:44px;padding:0 14px;border-radius:12px;border:1px solid rgba(243,239,250,.18);background:rgba(243,239,250,.05);
  color:var(--rps-txt2);font:500 13px/1 var(--rps-ui);letter-spacing:.06em;cursor:pointer;transition:color .2s,border-color .2s}
#rpSale .rps-copy:hover{color:var(--rps-txt);border-color:rgba(243,239,250,.34)}
#rpSale .rps-copy.is-done{color:#8fe3b0;border-color:rgba(143,227,176,.5)}
#rpSale .rps-go{display:flex;align-items:center;justify-content:center;width:100%;height:52px;margin-top:22px;border:0;border-radius:13px;cursor:pointer;
  background:var(--rps-metal);background-size:200% 100%;color:#1d1406;
  font:700 14px/1 var(--rps-ui);letter-spacing:.2em;text-transform:uppercase;
  box-shadow:0 1px 0 rgba(255,255,255,.55) inset,0 -2px 0 rgba(0,0,0,.25) inset,0 14px 30px -14px rgba(0,0,0,.9);
  transition:background-position .6s cubic-bezier(.22,.61,.36,1),transform .2s cubic-bezier(.22,.61,.36,1)}
#rpSale .rps-go:hover{background-position:100% 0;transform:translateY(-1px)}
#rpSale .rps-go:active{transform:none}
@media (max-width:420px){
  #rpSale .rps-in{padding:26px 18px 20px}
  #rpSale .rps-price{font-size:40px}
}
/* Yatay telefon / alçak pencere (oyun yatay oynanıyor): iki sütun, kaydırmadan sığsın. */
@media (max-height:640px) and (min-width:600px){
  #rpSale{padding:max(10px,env(safe-area-inset-top)) 16px max(10px,env(safe-area-inset-bottom))}
  #rpSale .rps-card{max-width:720px}
  #rpSale .rps-in{display:grid;grid-template-columns:minmax(0,1fr) minmax(0,1.3fr);align-items:center;gap:0 30px;padding:22px 26px 20px}
  #rpSale .rps-b{text-align:left}
  #rpSale .rps-price{margin-top:14px;font-size:40px}
  #rpSale .rps-msg{margin-top:12px;max-width:none;font-size:13px;gap:7px}
  #rpSale .rps-b .rps-lead{margin-top:0}
  #rpSale .rps-list{margin:8px 0 0;max-width:none;gap:7px}
  #rpSale .rps-in{align-items:start}
  #rpSale .rps-rule{margin:14px 0 12px}
  #rpSale .rps-mail{justify-content:flex-start}
  #rpSale .rps-go{height:46px;margin-top:14px}
}
@media (prefers-reduced-motion:reduce){
  #rpSale .rps-card{animation:none}
  #rpSale,#rpSale *{transition:none !important}
}
</style>
<div id="rpSale" data-mode="<?= $rpsGame ? 'game' : 'landing' ?>" role="dialog" aria-modal="true" aria-labelledby="rpSaleTitle" aria-describedby="rpSalePrice rpSaleMsg rpSaleLead rpSaleList">
  <div class="rps-card">
    <div class="rps-in">
      <button type="button" class="rps-x is-locked" data-rps="close" aria-label="Close" aria-disabled="true"><svg viewBox="0 0 14 14" aria-hidden="true" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round"><path d="M3 3l8 8M11 3l-8 8"/></svg></button>
      <div class="rps-a">
        <p class="rps-eye">Notice</p>
        <h2 id="rpSaleTitle">RoadPVP.online <span>is for sale</span></h2>
        <p class="rps-price" id="rpSalePrice">&euro;150</p>
        <div class="rps-msg" id="rpSaleMsg">
          <p>I don&rsquo;t have enough time to manage the server anymore. Even though it feels like all the work I put into this project might go to waste, I&rsquo;ve decided to sell it for a low price of <b>&euro;150</b>, handing over <b>full ownership</b> of everything as it is.</p>
          <p>The new owner can keep RoadPVP.online running just as it is, earn money from it, and keep this great community going and growing even bigger.</p>
          <p>The server will stay online until someone buys it. During the handover it will not be shut down &mdash; it keeps running as it is, but the buyer becomes the real owner of everything, and whether to continue is entirely up to them.</p>
          <p class="rps-thx">Thank you all for supporting me all this time.</p>
        </div>
      </div>
      <div class="rps-b">
        <p class="rps-lead" id="rpSaleLead">The buyer gets full ownership of everything:</p>
        <ul class="rps-list" id="rpSaleList">
          <li>The <b>roadpvp.online</b> domain</li>
          <li><b>1 year</b> of hosting</li>
          <li><b>All server files</b></li>
          <li>The <b>Cloudflare account</b></li>
        </ul>
        <div class="rps-rule" aria-hidden="true"></div>
        <p class="rps-ask">Interested? Send an email to</p>
        <div class="rps-mail">
          <a href="mailto:roadpvp@proton.me?subject=RoadPVP.online%20purchase" data-rps="mail"<?= $rpsGame ? ' target="_blank" rel="noopener"' : '' ?>>roadpvp@proton.me</a>
          <button type="button" class="rps-copy" data-rps="copy">Copy</button>
        </div>
        <button type="button" class="rps-go is-locked" data-rps="close" aria-disabled="true" data-label="<?= $rpsGame ? 'Continue to game' : 'Close' ?>"><?= $rpsGame ? 'Continue to game' : 'Close' ?> (5)</button>
      </div>
    </div>
  </div>
</div>
<script>
(function () {
  'use strict';
  var box = document.getElementById('rpSale');
  if (!box) { return; }
  var game = box.getAttribute('data-mode') === 'game';
  var MAIL = 'roadpvp@proton.me';
  var LOCK_MS = 5000, unlockAt = 0, tick = 0;
  var open = false, done = false, lastFocus = null, downOnBack = false, held = {};
  var KEYS = ['keydown', 'keypress', 'keyup'];
  var PTRS = ['pointerdown', 'pointerup', 'pointermove', 'pointercancel', 'mousedown', 'mouseup', 'mousemove',
              'click', 'dblclick', 'auxclick', 'contextmenu', 'touchstart', 'touchmove', 'touchend', 'touchcancel', 'wheel'];

  function each(list, fn) { for (var i = 0; i < list.length; i++) { fn(list[i]); } }
  function focusEl(el) {
    if (!el || !el.focus) { return; }
    try { el.focus({ preventScroll: true }); } catch (e) { try { el.focus(); } catch (e2) {} }
  }
  function heldEmpty() {
    for (var k in held) { if (Object.prototype.hasOwnProperty.call(held, k)) { return false; } }
    return true;
  }
  /* Dinleyiciler yalnız kutu KAPANDIKTAN sonra ve bekleyen bırakılış kalmayınca
     sökülür; kutu açılmadan önceki bir odak kaybı onları söküp atmamalı. */
  function onBlur() { if (done) { held = {}; unlistenKeys(); } }
  function unlistenKeys() {
    if (!done || open || !heldEmpty()) { return; }
    each(KEYS, function (t) { window.removeEventListener(t, onKey, true); });
    window.removeEventListener('blur', onBlur);
  }

  /* ── Klavye: capture aşamasında, oyundan ÖNCE ─────────────────────────────
     Bu betik sayfa ayrıştırılırken çalışır; Unity dinleyicilerini ancak
     DOMContentLoaded'da kurar ⇒ bu dinleyici her zaman ilk sıradadır. */
  function onKey(ev) {
    var code = ev.code || ev.key || '?';
    if (open) {
      if (ev.type === 'keyup' && !held[code]) { return; }   // basılışını oyun görmüştü
      ev.stopImmediatePropagation();
      if (ev.type === 'keydown') {
        if (!ev.repeat) { held[code] = true; }
        keyAction(ev);
      } else if (ev.type === 'keyup') {
        delete held[code];
      }
      return;
    }
    if (!held[code]) { return; }
    if (ev.type === 'keydown' && !ev.repeat) {                 // yeni basış → artık oyunun
      delete held[code];
      unlistenKeys();
      return;
    }
    ev.stopImmediatePropagation();                             // kutuyu kapatan tuşun bırakılışı
    if (ev.type === 'keyup') { delete held[code]; unlistenKeys(); }
  }
  function keyAction(ev) {
    var k = ev.key;
    if (k === 'Escape' || k === 'Esc') {
      ev.preventDefault();
      if (!ev.repeat) { hide(); }
    } else if (k === 'Tab') {
      var f = box.querySelectorAll('a[href],button');
      var first = f[0], last = f[f.length - 1], a = document.activeElement;
      if (ev.shiftKey ? (a === first || !box.contains(a)) : (a === last || !box.contains(a))) {
        ev.preventDefault();
        focusEl(ev.shiftKey ? last : first);
      }
    } else if ((k === 'Enter' || k === ' ' || k === 'Spacebar') && !box.contains(document.activeElement)) {
      ev.preventDefault();
      if (!ev.repeat) { hide(); }
    }
  }

  /* ── Fare/dokunma: kutunun içindeki olaylar oyuna ve sayfaya hiç ulaşmaz ──
     Bu dinleyiciler de ayrıştırma sırasında kurulur (Unity'den önce); kutu
     açılana kadar ilk satırda geri döner, kapanınca sökülür. */
  function onPtr(ev) {
    var t = ev.target;
    if (!open || !t || !box.contains(t)) { return; }
    ev.stopImmediatePropagation();                             // window'daki sonraki dinleyiciler dahil
    if (ev.type === 'pointerdown' || ev.type === 'mousedown' || ev.type === 'touchstart') {
      downOnBack = t === box;
      return;
    }
    if (ev.type !== 'click') { return; }
    var el = t.closest ? t.closest('[data-rps]') : null;
    var act = el ? el.getAttribute('data-rps') : (t === box && downOnBack ? 'close' : '');
    if (act === 'close') { ev.preventDefault(); hide(); }
    else if (act === 'copy') { ev.preventDefault(); copy(el); }
  }
  function listenPtrs(on) {
    each(PTRS, function (t) {
      var passive = t.indexOf('touch') === 0 || t === 'wheel';
      if (on) { window.addEventListener(t, onPtr, passive ? { capture: true, passive: true } : true); }
      else { window.removeEventListener(t, onPtr, true); }
    });
  }

  function copy(btn) {
    function ok() {
      btn.textContent = 'Copied';
      btn.classList.add('is-done');
      setTimeout(function () { btn.textContent = 'Copy'; btn.classList.remove('is-done'); }, 1800);
    }
    function legacy() {
      /* Pano API'si yoksa adresi seçili bırak: en kötü ihtimalle oyuncu Ctrl+C yapar. */
      try {
        var r = document.createRange(), s = window.getSelection();
        r.selectNodeContents(box.querySelector('[data-rps="mail"]'));
        s.removeAllRanges();
        s.addRange(r);
        if (document.execCommand('copy')) { ok(); return; }
      } catch (e) {}
      btn.textContent = 'Selected';
      setTimeout(function () { btn.textContent = 'Copy'; }, 1800);
    }
    try {
      if (navigator.clipboard && navigator.clipboard.writeText) {
        navigator.clipboard.writeText(MAIL).then(ok, legacy);
        return;
      }
    } catch (e) {}
    legacy();
  }

  /* 5 sn zorunlu bekleme: kilit bitene kadar hide() hiçbir yoldan çalışmaz. */
  function lockUi() {
    var goBtn = box.querySelector('.rps-go'), xBtn = box.querySelector('.rps-x');
    var label = goBtn.getAttribute('data-label');
    function upd() {
      var left = Math.ceil((unlockAt - Date.now()) / 1000);
      if (left > 0) { goBtn.textContent = label + ' (' + left + ')'; return; }
      clearInterval(tick);
      goBtn.textContent = label;
      each([goBtn, xBtn], function (b) { b.classList.remove('is-locked'); b.removeAttribute('aria-disabled'); });
    }
    unlockAt = Date.now() + LOCK_MS;
    upd();
    tick = setInterval(upd, 250);
  }
  function show() {
    if (open || done) { return; }
    open = true;
    lastFocus = document.activeElement;
    box.classList.add('is-open');
    lockUi();
    focusEl(box.querySelector('.rps-go'));
  }
  function hide() {
    if (!open || Date.now() < unlockAt) { return; }
    open = false;
    done = true;
    listenPtrs(false);
    box.classList.add('is-closing');
    if (box.contains(document.activeElement) && document.activeElement.blur) { document.activeElement.blur(); }
    if (lastFocus && lastFocus !== document.body && document.documentElement.contains(lastFocus)) { focusEl(lastFocus); }
    setTimeout(function () { if (box.parentNode) { box.parentNode.removeChild(box); } }, 200);
    unlistenKeys();
  }

  each(KEYS, function (t) { window.addEventListener(t, onKey, true); });
  window.addEventListener('blur', onBlur);
  listenPtrs(true);

  if (!game) {
    /* Landing: sayfa açılınca. */
    var go = function () { setTimeout(show, 450); };
    if (document.readyState === 'loading') { document.addEventListener('DOMContentLoaded', go); } else { go(); }
    return;
  }

  /* Oyun: bizim yükleme perdemiz (#sfLoad, index.php) kalkınca — oyuncunun
     "yükleme bitti" diye gördüğü an tam budur. Perde `is-out` alıp 560 ms
     sonra DOM'dan siliniyor; kutu solma bittikten sonra açılır. */
  var cur = document.getElementById('sfLoad');
  if (!cur) {
    /* Perde bir gün kaldırılırsa: motor hazır olunca göster. */
    var prev = window.unityComplete;
    if (typeof prev === 'function') {
      window.unityComplete = function () {
        var r = prev.apply(this, arguments);
        setTimeout(show, 1500);
        return r;
      };
    }
    return;
  }
  var fired = false, mo = null, iv = 0;
  function check() {
    if (fired || (cur.parentNode && !cur.classList.contains('is-out'))) { return; }
    fired = true;
    if (mo) { mo.disconnect(); }
    if (iv) { clearInterval(iv); }
    setTimeout(show, 650);
  }
  if (window.MutationObserver) {
    mo = new MutationObserver(check);
    mo.observe(cur, { attributes: true, attributeFilter: ['class'] });
    if (cur.parentNode) { mo.observe(cur.parentNode, { childList: true }); }
  } else {
    iv = setInterval(check, 500);
  }
})();
</script>
