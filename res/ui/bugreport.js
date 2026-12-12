/**
 * res/ui/bugreport.js — HATA BİLDİRİMİ EKRANI MANTIĞI (Faz 10 · N-5)
 *
 * `chat/bug.php` içinde, yani **iframe'in içinde** çalışır (Unity klavye
 * yakalaması yüzünden — ayrıntı o dosyanın başında).
 *
 * ⚠️ Ticket açma mantığı BURADA DEĞİL: `chat/api.php?a=bug`. Bu dosya yalnız
 *    formu gönderiyor ve sonucu gösteriyor. Captcha da sunucuda doğrulanıyor.
 */
(function () {
	'use strict';

	var API = '/chat/api.php';
	var world = new URLSearchParams(window.location.search).get('sf_world') || '';
	if (/^\d{1,4}$/.test(world)) {
		API += '?sf_world=' + encodeURIComponent(world) + '&a=bug';
	} else {
		API += '?a=bug';
	}

	function $(id) { return document.getElementById(id); }

	var snd = null;
	function click() {
		try {
			if (!snd) { snd = new Audio('/res/ui/click.mp3'); snd.volume = 0.5; snd.preload = 'auto'; }
			snd.currentTime = 0;
			snd.play().catch(function () { });
		} catch (e) { }
	}

	function note(text, err) {
		var n = $('wc-note-bug');
		if (!n) { return; }
		n.textContent = text;
		n.className = 'wc-note' + (err ? ' err' : '');
	}

	/** Üst pencereye "kapat" de — çubuk bindirmeyi kaldırsın.
	 * ⚠️ HEDEF ORIGIN ANA PENCERENİNKİ OLMALI, kendimizin değil (D-250). Tek PLAY
	 *    mimarisinde bu pencere `s3.roadpvp.online`da açılıp sayfa
	 *    `roadpvp.online`da olabiliyor; eski hâlde hedef kendi origin'imizdi ⇒
	 *    tarayıcı mesajı SESSİZCE DÜŞÜRÜYOR ve pencere kendi kapat düğmesiyle
	 *    kapanmıyordu. Değeri `bug.php` `?po=`den DOĞRULAYARAK veriyor; boşsa
	 *    kendi origin'imize düşüyoruz (aynı host durumu = eski davranış). */
	function closeMe() {
		try {
			if (window.parent && window.parent !== window) {
				var hedef = window.WC_PARENT_ORIGIN || window.location.origin;
				window.parent.postMessage({ wc: 'closebug' }, hedef);
			}
		} catch (e) { }
	}

	function submit(e) {
		e.preventDefault();
		click();

		var f = $('wc-form-bug');
		var subject = $('wc-bug-subject').value.trim();
		var body = $('wc-bug-body').value.trim();
		if (!subject || !body) { note('Please fill in both fields.', true); return; }

		var tokEl = f.querySelector('[name="captcha_token"]');
		var ansEl = f.querySelector('[name="captcha_answer"]');
		if (ansEl && !ansEl.value.trim()) { note('Please type the code from the image.', true); return; }

		var btn = $('wc-bug-send');
		btn.disabled = true;
		note('Sending…', false);

		var p = new URLSearchParams();
		p.set('t', window.WC_TOKEN || '');
		p.set('subject', subject);
		p.set('body', body);
		if (tokEl) { p.set('captcha_token', tokEl.value); }
		if (ansEl) { p.set('captcha_answer', ansEl.value); }

		fetch(API, {
			method: 'POST',
			credentials: 'same-origin',
			headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
			body: p.toString()
		})
			.then(function (r) { return r.json(); })
			.then(function (d) {
				if (d.ok) {
					note('Thanks — ticket #' + d.ticket + ' created. You can read replies in the menu under Support.', false);
					$('wc-bug-subject').value = '';
					$('wc-bug-body').value = '';
					/* ⚠️ Captcha jetonu TEK KULLANIMLIK. Yeni bir kod için sayfayı
					   tazeliyoruz; aksi hâlde ikinci gönderim hep başarısız olurdu
					   ve kullanıcı sebebini anlamazdı. */
					setTimeout(function () { window.location.reload(); }, 2200);
				} else {
					note((d.error || 'Could not send.') + ' A new code is loading…', true);
					btn.disabled = false;
					setTimeout(function () { window.location.reload(); }, 2200);
				}
			})
			.catch(function () {
				note('Network error — please try again.', true);
				btn.disabled = false;
			});
	}

	function start() {
		var f = $('wc-form-bug');
		if (f) { f.addEventListener('submit', submit); }
		var x = $('wc-bug-close');
		if (x) { x.addEventListener('click', function () { click(); closeMe(); }); }
		var s = $('wc-bug-subject');
		if (s) { s.focus(); }
		document.addEventListener('keydown', function (e) {
			if (e.key === 'Escape') { closeMe(); }
		});
	}

	if (document.readyState === 'loading') { document.addEventListener('DOMContentLoaded', start); }
	else { start(); }
})();
