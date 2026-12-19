(function () {
	'use strict';

	const actions = document.querySelector('.wc-actions');
	const links = Array.from(actions.querySelectorAll('a'), link => ({
		link, path: link.getAttribute('href')
	}));
	let world;
	let sound;

	// Login, logout and world changes happen inside Unity without navigation.
	function syncLinks() {
		const current = window.sfCurrentUiWorld();
		if (current === world) return;
		world = current;
		actions.hidden = !world;
		if (world) {
			for (const { link, path } of links) link.href = window.sfWorldUiUrl(path);
		}
	}

	actions.addEventListener('click', event => {
		syncLinks();
		if (actions.hidden) {
			event.preventDefault();
			return;
		}
		if (!sound) {
			sound = new Audio('/res/ui/click.mp3');
			sound.volume = 0.5;
		}
		sound.currentTime = 0;
		sound.play().catch(() => {});
	});
	actions.addEventListener('pointerdown', syncLinks);
	window.addEventListener('focus', syncLinks);
	syncLinks();
	setInterval(syncLinks, 1000);
})();
