/* ═══════════════════════════════════════════════════════════════════════════
   clicksound.js — TIKLAMA SESİ (Faz 10 · N-6)
   ═══════════════════════════════════════════════════════════════════════════
   İSTEK: *"menüdeki her buton/tıklanabilir alan → click.mp3"*
   Ses dosyası: `res/ui/click.mp3` (`fixes/assets/pandorasf/click.mp3`, 1.8 KB).
   KULLANANLAR: menu/ · shop/ · payment/ (dragscroll.js ile aynı sayfalar).

   ⚠️⚠️ İLK SÜRÜM SESSİZDİ — kök neden ve çözümü (kullanıcı bildirdi 2026-07-27):
   *"webshopta hiçbir yerde click sesi yoktu, ödeme sisteminde de sadece
     bitcoin/litecoin/rewarble seçme ekranında vardı"*

   Sebep ÖLÇÜLDÜ: `new Audio(src)` oluşturulduğunda `readyState = 0`
   (HAVE_NOTHING) ve veri ancak **~62 ms** sonra hazır oluyor. İlk sürüm ses
   havuzunu **ilk tıklamada** kuruyordu ⇒ tıklama bir BAĞLANTIYSA tarayıcı o
   62 ms dolmadan sayfayı boşaltıyor ve ses HİÇ çalmıyordu.
   · Webshop'ta neredeyse her tık bir gezinme ⇒ **hiçbir yerde** duyulmadı.
   · Ödeme seçim ekranında POST saniyeler sürüyor (kur kilidi birkaç borsaya
     gidiyor) ⇒ 62 ms rahat yetişiyordu, orada duyuldu.

   ÇÖZÜM — iki katman:
   1. **Web Audio (birincil).** Dosya sayfa yüklenirken bir kez indirilip
      PCM'e çözülür; çalmak `AudioContext` üzerinde tampon oynatmaktır →
      **gecikme sıfır**, üst üste çalabilir, gezinmeden önce sesi başlatır.
      `AudioContext` tarayıcı politikası gereği `suspended` doğar; ilk
      kullanıcı jestinde `resume()` edilir (jest zaten tıklamanın kendisi).
   2. **HTMLAudio (yedek).** Web Audio yoksa/başarısızsa küçük bir havuz —
      ama artık **SAYFA YÜKLENİRKEN ÖNDEN** hazırlanır, ilk tıklamada değil.

   DİĞER TASARIM NOTLARI:
   • **Kapatılabilir** (menü → Settings → Interface). Tercih `localStorage`'da.
   • **Akışa karışmaz** — `capture`+`passive` dinleyici, `preventDefault` YOK.
   • **Tek belge dinleyicisi** (delegasyon) ⇒ sonradan eklenen düğmeler de çalar.
   • **Sessiz başarısızlık** — ses hiçbir koşulda sayfayı bozmaz.
   ═══════════════════════════════════════════════════════════════════════════ */
(function () {
	'use strict';

	var KEY = 'sfClickSound';
	var SRC = '/res/ui/click.mp3';
	var VOLUME = 0.35;        // tam ses yüksek geliyor; tıklama arka planda kalmalı
	var POOL_SIZE = 4;        // yalnız HTMLAudio yedeğinde kullanılır

	/* Tıklandığında ses çıkaracak öğeler. Boş alan/metin kapsam DIŞI. */
	var SELECTOR = [
		'button',
		'a[href]',
		'input[type=submit]',
		'input[type=button]',
		'input[type=checkbox]',
		'input[type=radio]',
		'select',
		'label[for]',
		'summary',
		'[role=button]',
		'[role=tab]',
		'[onclick]',
		'.btn', '.buy', '.coin', '.item', '.tile', '.card a', '.menu a', '.nav a'
	].join(',');

	function enabled() {
		try { return localStorage.getItem(KEY) !== '0'; } catch (e) { return true; }
	}

	/* ─── Katman 1: Web Audio (gecikmesiz) ─── */
	var ctx = null, buffer = null, waFailed = false;

	function initWebAudio() {
		var AC = window.AudioContext || window.webkitAudioContext;
		if (!AC) { waFailed = true; return; }
		try {
			ctx = new AC();
		} catch (e) { waFailed = true; return; }

		fetch(SRC, { cache: 'force-cache' })
			.then(function (r) { return r.arrayBuffer(); })
			.then(function (buf) {
				return new Promise(function (res, rej) {
					// Eski Safari geri çağırmalı imzayı ister → ikisi de desteklenir.
					var p = ctx.decodeAudioData(buf, res, rej);
					if (p && p.then) { p.then(res, rej); }
				});
			})
			.then(function (decoded) { buffer = decoded; })
			.catch(function () { waFailed = true; });
	}

	function playWebAudio() {
		if (!ctx || !buffer) { return false; }
		try {
			// İlk jestte bağlam uyandırılır (tarayıcı politikası).
			if (ctx.state === 'suspended') { ctx.resume(); }
			var src = ctx.createBufferSource();
			var gain = ctx.createGain();
			gain.gain.value = VOLUME;
			src.buffer = buffer;
			src.connect(gain).connect(ctx.destination);
			src.start(0);
			return true;
		} catch (e) { return false; }
	}

	/* ─── Katman 2: HTMLAudio yedeği (ÖNDEN yüklenir) ─── */
	var pool = null, idx = 0;

	function initPool() {
		pool = [];
		for (var i = 0; i < POOL_SIZE; i++) {
			var a = new Audio(SRC);
			a.preload = 'auto';
			a.volume = VOLUME;
			a.load();              // ★ ilk tıklamayı BEKLEMEDEN indir
			pool.push(a);
		}
	}

	function playPool() {
		if (!pool) { return; }
		var a = pool[idx];
		idx = (idx + 1) % POOL_SIZE;
		try {
			a.currentTime = 0;
			var p = a.play();
			if (p && typeof p.catch === 'function') { p.catch(function () {}); }
		} catch (e) { /* sessizce yut */ }
	}

	function play() {
		if (!enabled()) { return; }
		if (!waFailed && playWebAudio()) { return; }
		playPool();
	}

	/* ★ Sayfa yüklenirken HAZIRLA — ilk tıklamada değil. */
	initWebAudio();
	initPool();

	document.addEventListener('click', function (ev) {
		var t = ev.target;
		if (!t || !t.closest) { return; }
		if (t.closest(SELECTOR)) { play(); }
	}, { capture: true, passive: true });

	/* ═══════════════════════════════════════════════════════════════════════
	   GEZİNME GECİKMESİ — sesin KESİLMESİNİ önler
	   ═══════════════════════════════════════════════════════════════════════
	   ⚠️ Kullanıcı bildirdi: *"click soundları aşırı hızlı bittiğinden tam
	      oynatılmıyor, özellikle webshopun sol menülerinde ve ödeme sayfasında"*

	   ÖLÇÜM (tahmin değil):
	     · sesin gerçek içeriği            : 63 ms  (enerjinin %90'ı 31 ms'de)
	     · tıklamadan `pagehide`'a geçen süre: 24 ms  (yerel gezinme)
	   ⇒ Sayfa ses bitmeden ölüyor, ses ortasından KESİLİYOR.

	   ÇÖZÜM: gezinme `DELAY` kadar geciktirilir. 70 ms, "anında" algısının
	   eşiği olan ~100 ms'in altındadır — kullanıcı gecikmeyi fark etmez.

	   ⚠️ SES KAPALIYSA GECİKME DE YOK. Gecikme yalnızca sesi tamamlamak için
	      vardır; sesi istemeyen oyuncu hız kaybına da uğramaz.

	   ⚠️ ÖDEME AKIŞI KORUNUR — en kritik nokta:
	      Ödeme yöntemi karoları `<button name="coin" value="BTC">`. Formu
	      `form.submit()` ile göndermek **gönderen düğmenin name/value'sunu
	      DÜŞÜRÜR** ⇒ coin seçimi bozulurdu. Bu yüzden `requestSubmit(submitter)`
	      kullanılır (gönderen korunur). Tarayıcı desteklemiyorsa **HİÇ
	      araya girilmez** — ses kesilir ama ödeme ASLA bozulmaz.
	   ═══════════════════════════════════════════════════════════════════════ */
	var DELAY = 70;
	var passing = false;   // kendi tetiklediğimiz olayı tekrar yakalamayalım

	/** Bu bağlantı güvenle geciktirilebilir mi? */
	function delayableLink(a, ev) {
		if (!a || passing) { return false; }
		if (ev.button !== 0 || ev.ctrlKey || ev.metaKey || ev.shiftKey || ev.altKey) { return false; }
		if (ev.defaultPrevented) { return false; }          // başka kod zaten devraldı
		if (a.hasAttribute('download')) { return false; }
		var tgt = a.getAttribute('target');
		if (tgt && tgt !== '_self') { return false; }        // yeni sekme/çerçeve
		var href = a.getAttribute('href') || '';
		if (href === '' || href.charAt(0) === '#') { return false; }
		if (/^(javascript|mailto|tel|sms|data|blob):/i.test(href)) { return false; }
		// Yalnız AYNI KÖKEN — dış siteye giderken araya girmeye gerek yok.
		try {
			var u = new URL(a.href, location.href);
			if (u.origin !== location.origin) { return false; }
			// Yalnız hash değişiyorsa sayfa boşalmaz, geciktirme gereksiz.
			if (u.href.split('#')[0] === location.href.split('#')[0]) { return false; }
		} catch (e) { return false; }
		return true;
	}

	document.addEventListener('click', function (ev) {
		if (!enabled()) { return; }                          // ses kapalı → gecikme yok
		var a = ev.target && ev.target.closest ? ev.target.closest('a[href]') : null;
		if (!delayableLink(a, ev)) { return; }

		ev.preventDefault();
		var url = a.href;
		setTimeout(function () {
			passing = true;
			window.location.href = url;
		}, DELAY);
	}, false);   // capture DEĞİL: sayfanın kendi işleyicileri önce çalışsın

	document.addEventListener('submit', function (ev) {
		if (!enabled() || passing) { return; }
		if (ev.defaultPrevented) { return; }
		var form = ev.target;
		if (!form || form.tagName !== 'FORM') { return; }
		// ★ Gönderen düğme korunamıyorsa ARAYA GİRME (ödeme bozulmasın).
		if (typeof form.requestSubmit !== 'function') { return; }
		var submitter = ev.submitter;
		if (submitter === undefined) { return; }   // eski tarayıcı → dokunma

		ev.preventDefault();
		setTimeout(function () {
			passing = true;
			try {
				form.requestSubmit(submitter || undefined);
			} catch (e) {
				form.submit();   // son çare (gönderen kaybolur ama form gider)
			}
		}, DELAY);
	}, false);

	/* Ayar ekranının kullandığı küçük API */
	window.sfClickSound = {
		isOn: enabled,
		set: function (on) {
			try { localStorage.setItem(KEY, on ? '1' : '0'); } catch (e) {}
		},
		test: play,
		/** Teşhis: hangi katman kullanılıyor, ses hazır mı? */
		status: function () {
			return {
				webAudio: !!(ctx && buffer),
				ctxState: ctx ? ctx.state : null,
				webAudioFailed: waFailed,
				poolReady: pool ? pool.filter(function (a) { return a.readyState >= 3; }).length : 0,
				poolSize: pool ? pool.length : 0,
				enabled: enabled()
			};
		}
	};
})();
