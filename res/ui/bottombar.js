/**
 * res/ui/bottombar.js — OYUN SAYFASINDAKİ ALT ÇUBUK
 *
 * İki düğme: WEBSHOP · BUG REPORT
 *
 * ⛔ ESKİDEN ÜÇ DÜĞME VARDI (WEBSHOP · CHAT ▲/▼ · BUG REPORT) ve dosyanın adı
 *    `chatbar.js` idi. Web sohbeti kullanıcı kararıyla tamamen kaldırıldı:
 *    CHAT düğmesi, yukarı kayan panel, iframe, okunmamış rozeti ve uyarı
 *    animasyonu gitti. Silinen dosyalar: `chat/index.php` · `sf/webchat.php` ·
 *    `res/ui/webchat.js` · `res/ui/webchat.css` · `res/ui/chatbar.js`.
 *    ⚠️ Oyunun KENDİ lonca sohbeti (`sf/chat.php`, `guildchat`) BUNA DAHİL DEĞİL,
 *       ona dokunulmadı.
 *
 * ⚠️ NEDEN IFRAME (bug report için hâlâ geçerli): oyun bir Unity WebGL yapısı ve
 *    klavye olaylarını `document` seviyesinde kendine alıyor — form doğrudan bu
 *    sayfaya DOM olarak basılınca YAZI YAZILAMIYOR. iframe ayrı belge olduğu
 *    için Unity'nin dinleyicileri oraya ulaşmaz; webshop da tam olarak bu yüzden
 *    çalışıyor. ⇒ Oyun istemcisine (`res/sfgame3/*`) DOKUNULMUYOR.
 *
 * ⚠️ CSS sınıf öneki `wc-` olarak KALDI. Yeniden adlandırmak `chat/bug.php` ve
 *    `res/ui/bugreport.js` içindeki her seçiciyi de değiştirmek demekti; önek
 *    yalnızca bir ad alanı, işlevsel bir bağı yok.
 */
(function () {
	'use strict';

	function el(t, c, x) {
		var e = document.createElement(t);
		if (c) { e.className = c; }
		if (x !== undefined) { e.textContent = x; }
		return e;
	}
	function $(id) { return document.getElementById(id); }

	/* Düğme sesi — kullanıcı isteği: her düğmede click.mp3. */
	var snd = null;
	function click() {
		try {
			if (!snd) { snd = new Audio('/res/ui/click.mp3'); snd.volume = 0.5; snd.preload = 'auto'; }
			snd.currentTime = 0;
			snd.play().catch(function () { });
		} catch (e) { }
	}
	function btn(cls, label, title, fn) {
		var b = el('button', cls);
		b.type = 'button';
		b.title = title;
		b.appendChild(el('span', 'wc-label', label));
		b.addEventListener('click', function () { click(); fn(); });
		return b;
	}

	/* ═══ OYUNCUNUN DÜNYASI  (D-250) ══════════════════════════════════════════
	 * Tek PLAY mimarisinde sayfa `roadpvp.online`da, oyun oturumu ise
	 * `s3.roadpvp.online`da. Pencereleri göreli yolla açmak İKİ ŞEYİ birden
	 * bozuyor: oturum çerezi gitmez (host'a özel) ve DB `HTTP_HOST`tan s1'e
	 * düşer. Bu yüzden pencereler oyuncunun dünyasında açılıyor.
	 * Kökü `index.php` hesaplıyor (`uiauth` çerezindeki dünya numarası).
	 * ⚠️ BOŞ DÖNERSE göreli yol — değişiklikten önceki davranışın aynısı. */
	function kok() {
		return (typeof window.sfWorldRoot === 'function') ? window.sfWorldRoot() : '';
	}

	function uiUrl(path) {
		if (typeof window.sfWorldUiUrl === 'function') { return window.sfWorldUiUrl(path); }
		return new URL(path, kok() || location.origin).href;
	}

	/* ⚠️ `po` = ana pencerenin origin'i. Pencere BAŞKA host'ta açıldığında iframe
	   kendini kapatmak için `postMessage` atarken hedef origin'i bilmek zorunda;
	   cross-origin olduğu için onu KENDİSİ OKUYAMAZ (`parent.location` engelli).
	   `chat/bug.php` bu değeri DOĞRULUYOR — yalnız kendi alan adımız kabul. */
	function bugSrc() {
		var url = new URL(uiUrl('/chat/bug.php'));
		url.searchParams.set('po', location.origin);
		return url.href;
	}

	/**
	 * ★ HATA BİLDİRİMİ — kendi penceresi (`chat/bug.php`, iframe).
	 * ⚠️ Neden iframe: yukarıdaki dosya başı notu — Unity klavyeyi yutuyor.
	 */
	function openBug() {
		var ov = $('wc-bugov');
		if (!ov) {
			ov = el('div', 'wc-bugov');
			ov.id = 'wc-bugov';
			var fr = document.createElement('iframe');
			fr.id = 'wc-bugframe';
			fr.className = 'wc-bugframe';
			fr.title = 'Report a bug';
			fr.src = bugSrc();
			ov.appendChild(fr);
			/* Dışarı tıklayınca kapansın — pencere içine tıklama kapatmamalı. */
			ov.addEventListener('click', function (e) { if (e.target === ov) { closeBug(); } });
			document.body.appendChild(ov);
		} else {
			var f2 = $('wc-bugframe');
			if (f2) { f2.src = bugSrc(); }   // taze captcha kodu
		}
		document.body.classList.add('wc-bugopen');
	}

	function closeBug() {
		document.body.classList.remove('wc-bugopen');
		var f = $('wc-bugframe');
		/* Kapanınca boşalt: arka planda anket/istek kalmasın. */
		if (f) { f.src = 'about:blank'; }
	}

	function build() {
		var bar = el('div', 'wc-bar');
		bar.id = 'wc-bar';
		bar.appendChild(btn('wc-btn wc-shop', 'WEBSHOP', 'Open the webshop', function () {
			if (typeof window.toggleMenu === 'function') { window.toggleMenu(); }
		}));
		bar.appendChild(btn('wc-btn wc-bug', 'BUG REPORT', 'Report a bug', openBug));
		document.body.appendChild(bar);

		/* ⚠️ Eski kenar-çubuğu "panel" düğmesini GİZLE. Bu satır bir kez
		   taşınırken unutulmuştu ve düğme geri gelmişti (kullanıcı bildirdi).
		   build()'den SONRA veriliyor: JS patlarsa düğme görünür kalır ve
		   oyuncu menüsüz kalmaz — bilinçli yedek yol. */
		document.body.classList.add('wc-ready');
	}

	/* ⚠️ Kaynak DOĞRULANIYOR: yalnız kendi sayfalarımızdan gelen mesaj kabul edilir.
	   Sohbet gidince geriye tek mesaj kaldı: bug penceresi kendini kapatmak isteyince.
	   ⚠️ DÜNYA KÖKÜ DE KABUL EDİLİYOR (D-250): pencere `s3.roadpvp.online`da açılınca
	      origin sayfanınkiyle AYNI DEĞİL — eski hâlde mesaj sessizce düşer ve pencere
	      kendi kapat düğmesiyle KAPANMAZDI. Yine kapalı bir liste: sayfanın origin'i
	      veya `sfWorldRoot()`; üçüncü bir kaynak kabul edilmiyor. */
	window.addEventListener('message', function (ev) {
		if (ev.origin !== window.location.origin && ev.origin !== kok()) { return; }
		var d = ev.data;
		if (!d || typeof d !== 'object') { return; }
		if (d.wc === 'closebug') { closeBug(); }
	});

	document.addEventListener('keydown', function (e) {
		if (e.key === 'Escape' && document.body.classList.contains('wc-bugopen')) { closeBug(); }
	});

	if (document.readyState === 'loading') { document.addEventListener('DOMContentLoaded', build); }
	else { build(); }
})();
