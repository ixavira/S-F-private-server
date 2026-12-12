/* ═══════════════════════════════════════════════════════════════════════════
   dragscroll.js — SOL TIK BASILI TUTARAK EKRANI KAYDIRMA
   ═══════════════════════════════════════════════════════════════════════════
   NEDEN: Kullanıcı "sadece fare orta tuşuyla kaydırmak pratik değil" dedi.
   Bu dosya sol tıkla sürükleyerek dikey/yatay kaydırma ekler.

   KULLANANLAR: menu/ · shop/ · payment/ (gameframe.css ile aynı sayfalar).

   TASARIM NOTLARI:
   • Etkileşimli öğelerde ÇALIŞMAZ (a, button, input, textarea, select, label,
     iframe ve [data-nodrag]) — yoksa bağlantıya tıklarken sayfa kayar,
     metin seçilemez, form kullanılamaz olurdu.
   • Metin seçimini bozmamak için: sürükleme ancak fare 4 pikselden fazla
     hareket ettiğinde başlar. Kısa tıklama = normal tıklama/seçim.
   • Sürükleme başladığında imleç "grabbing" olur ve tıklama olayı yutulur
     (yanlışlıkla bağlantı tetiklenmesin).
   • Kaydırılabilir en yakın atayı bulur; yoksa sayfanın kendisini kaydırır.
   ═══════════════════════════════════════════════════════════════════════════ */
(function () {
	'use strict';

	var NODRAG = 'a,button,input,textarea,select,label,iframe,[data-nodrag]';
	var THRESHOLD = 4; // px — bu kadar hareket etmeden sürükleme sayılmaz

	var active = false, moved = false;
	var startX = 0, startY = 0, startLeft = 0, startTop = 0;
	var target = null;

	/** Dikey ya da yatay kaydırılabilen en yakın ata (yoksa sayfa kökü). */
	function scrollableAncestor(el) {
		for (var n = el; n && n !== document.body && n !== document.documentElement; n = n.parentElement) {
			var s = getComputedStyle(n);
			var oy = s.overflowY, ox = s.overflowX;
			var canY = (oy === 'auto' || oy === 'scroll') && n.scrollHeight > n.clientHeight + 1;
			var canX = (ox === 'auto' || ox === 'scroll') && n.scrollWidth > n.clientWidth + 1;
			if (canY || canX) return n;
		}
		return document.scrollingElement || document.documentElement;
	}

	function scrollLeftOf(el) { return el === document.scrollingElement ? window.scrollX : el.scrollLeft; }
	function scrollTopOf(el) { return el === document.scrollingElement ? window.scrollY : el.scrollTop; }
	function scrollTo(el, x, y) {
		if (el === document.scrollingElement) window.scrollTo(x, y);
		else { el.scrollLeft = x; el.scrollTop = y; }
	}

	document.addEventListener('mousedown', function (e) {
		if (e.button !== 0) return;                 // yalnız SOL tuş
		if (e.target.closest && e.target.closest(NODRAG)) return; // etkileşimli öğe → dokunma
		target = scrollableAncestor(e.target);
		startX = e.clientX; startY = e.clientY;
		startLeft = scrollLeftOf(target); startTop = scrollTopOf(target);
		active = true; moved = false;
	});

	document.addEventListener('mousemove', function (e) {
		if (!active) return;
		var dx = e.clientX - startX, dy = e.clientY - startY;
		if (!moved && Math.abs(dx) < THRESHOLD && Math.abs(dy) < THRESHOLD) return;
		if (!moved) { moved = true; document.body.style.cursor = 'grabbing'; }
		e.preventDefault();                          // metin seçimini engelle
		scrollTo(target, startLeft - dx, startTop - dy);
	});

	function end() {
		if (!active) return;
		active = false;
		if (moved) document.body.style.cursor = '';
		// `moved` bilgisi click yutucusuna kalsın; bir sonraki tick'te sıfırlanır
		setTimeout(function () { moved = false; }, 0);
	}
	document.addEventListener('mouseup', end);
	document.addEventListener('mouseleave', end);

	// Sürükleme sonrası istemsiz tıklamayı yut (bağlantı açılmasın)
	document.addEventListener('click', function (e) {
		if (moved) { e.stopPropagation(); e.preventDefault(); }
	}, true);
})();
