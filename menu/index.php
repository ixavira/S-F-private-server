<?php
/**
 * menu/index.php — Oyun içi MENÜ overlay'i (Faz 7 md.2)
 *
 * 2026-12 "Dashboard" layout (user request, modelled on reference screenshots):
 *   • Left sidebar: server statistics (+ refresh), live event box, click-sound toggle, support.
 *   • Header card: guild, "[Lv N] NAME", every resource in one abbreviated bar.
 *   • Navigation card: every page as a pill, all visible at once.
 *   • Content card: gradient title banner + content iframe (grows to its content).
 *   • Hidden extra: command palette on Ctrl K / "/".
 * Routing, the MENU_GROUPS whitelist (menu_resolve_*), sf_world propagation, history
 * and postMessage handling are unchanged (res/ui/menu-compact.js).
 */

declare(strict_types=1);
require_once __DIR__ . '/config.php';

$player  = menu_current_player($db);
$section = menu_resolve_section((string) ($_GET['s'] ?? 'overview'));
$menuWorldNo = (int) ($sfRequestWorldNo ?? 0);
$menuDisplayWorldNo = max(1, (int) ($sfServerNo ?? 1));
$menuWorldPrefix = $menuWorldNo > 0 ? 'sf_world=' . $menuWorldNo . '&amp;' : '';
$curShop = $section === 'shop' ? menu_resolve_shop_page((string) ($_GET['p'] ?? 'resources')) : '';
$compactGroups = menu_compact_groups($db, $player);
$wallet = $player ? menu_player_wallet($db, $player) : [
	'gold' => 0, 'mush' => 0, 'wood' => 0, 'stone' => 0, 'soul' => 0, 'metal' => 0, 'arcane' => 0,
];
$hell = menu_hellevator_info($db);
$hellLive = $hell['state'] === 'acik';

$routeHref = static function (array $item) use ($menuWorldPrefix): string {
	return isset($item['shop'])
		? '?' . $menuWorldPrefix . 's=shop&amp;p=' . e((string) $item['shop'])
		: '?' . $menuWorldPrefix . 's=' . e((string) $item['sec']);
};
$routeActive = static function (array $item) use ($section, $curShop): bool {
	return isset($item['shop'])
		? $section === 'shop' && $curShop === (string) $item['shop']
		: $section === (string) $item['sec'];
};
$activeCategory = 'home';
$activeTitle = 'Overview';
$activeLabel = 'Overview';
foreach ($compactGroups as $categoryKey => $group) {
	foreach ($group['items'] as $item) {
		if ($routeActive($item)) {
			$activeCategory = $categoryKey;
			$activeTitle = (string) $group['title'];
			$activeLabel = (string) $item['label'];
		}
	}
}

$frameQuery = $_GET;
if ($section === 'shop') {
	unset($frameQuery['s'], $frameQuery['p']);
	$frameQuery['embed'] = '1';
	$frameQuery['page'] = $curShop;
	$initialFrame = '/shop/?' . http_build_query($frameQuery, '', '&', PHP_QUERY_RFC3986);
} else {
	$frameQuery['s'] = $section;
	$initialFrame = '/menu/content.php?' . http_build_query($frameQuery, '', '&', PHP_QUERY_RFC3986);
}

$menuLogo = '';
foreach (['res/img/logo.svg', 'res/img/logo.png', 'res/img/logo.webp'] as $candidate) {
	if (is_file($_SERVER['DOCUMENT_ROOT'] . '/' . $candidate)) { $menuLogo = '/' . $candidate; break; }
}
$menuBrand = (string) ($gameName ?? 'Menu');
if (preg_match('/^(.*?)\s*[-–—|]\s*.+$/u', $menuBrand, $brandMatch)) $menuBrand = trim($brandMatch[1]);
$premiumActive = $player ? sf_premium_is_active($player) : false;
$premiumLabel = $player ? sf_premium_label($player) : 'Open the menu from inside the game.';
$playerName = (string) ($player['name'] ?? 'Guest');
$playerInitial = mb_strtoupper(mb_substr($playerName !== '' ? $playerName : '?', 0, 1));

$walletDefs = [
	'gold' => ['Gold', 'gold.png'], 'mush' => ['Mushrooms', 'mush.png'], 'wood' => ['Wood', 'wood.png'],
	'stone' => ['Stone', 'stone.png'], 'soul' => ['Souls', 'soul.png'], 'metal' => ['Metal', 'metal.png'],
	'arcane' => ['Arcane', 'arcane.png'],
];
/* Rail icons — one stroke path per section key (MENU_COMPACT_GROUPS keys). */
$railIcons = [
	'home'      => 'M3 11l9-8 9 8v9a1 1 0 0 1-1 1h-5v-6h-6v6H4a1 1 0 0 1-1-1z',
	'market'    => 'M5 8h14l-1 12H6L5 8zM9 8V6a3 3 0 0 1 6 0v2',
	'adventure' => 'M12 3a9 9 0 1 0 0 18 9 9 0 0 0 0-18zM15.5 8.5l-2 5-5 2 2-5z',
	'character' => 'M12 4a4 4 0 1 0 0 8 4 4 0 0 0 0-8zM4 21a8 8 0 0 1 16 0',
	'rewards'   => 'M4 5h16v15H4zM8 3v4M16 3v4M4 10h16',
	'account'   => 'M12 9a3 3 0 1 0 0 6 3 3 0 0 0 0-6zM12 2v3M12 19v3M4.2 4.2l2.1 2.1M17.7 17.7l2.1 2.1M2 12h3M19 12h3M4.2 19.8l2.1-2.1M17.7 6.3l2.1-2.1',
];
$railLabels = ['home' => 'Home', 'market' => 'Shop', 'adventure' => 'Adventure', 'character' => 'Character', 'rewards' => 'Events', 'account' => 'Account'];

/* Command palette data: every visible page + a few quick actions that route to pages. */
$paletteRoute = static function (array $item, string $cat): array {
	return isset($item['shop'])
		? ['s' => 'shop', 'p' => (string) $item['shop'], 'cat' => $cat]
		: ['s' => (string) $item['sec'], 'cat' => $cat];
};
$palette = ['pages' => [], 'actions' => []];
$have = [];
foreach ($compactGroups as $categoryKey => $group) {
	foreach ($group['items'] as $item) {
		$route = $paletteRoute($item, (string) $categoryKey);
		$have[$route['p'] ?? $route['s']] = $route;
		$palette['pages'][] = ['t' => (string) $item['label'], 'g' => (string) $group['title'],
			'img' => '/shop/img/' . (string) $item['icon'], 'r' => $route];
	}
}
foreach ([
	['Buy thirst & beer', 'Tavern', 'tavern', 'tavern/sobriety_elixir_strong.png'],
	['Spend Mystic points', 'Mystic Level', 'mystic', 'mystic/mysticb_22.png'],
	['Buy Hellevator tickets', 'Hellevator', 'hellevator', 'daemonenportal.png'],
	['Get gold with mushrooms', 'Gold', 'gold', 'gold.png'],
	['Upgrade to Premium', 'Premium', 'premium', 'gift_premium.png'],
	['Open a support ticket', 'Support', 'tickets', 'barkeeper_portrait.png'],
	['Change password', 'Settings', 'settings', 'itm17_3_1.png'],
] as [$t, $g, $key, $img]) {
	if (isset($have[$key])) $palette['actions'][] = ['t' => $t, 'g' => $g, 'img' => '/shop/img/' . $img, 'r' => $have[$key]];
}
$stats = menu_server_stats($db);
$guildName = '';
if ($player && (int) ($player['guild'] ?? 0) > 0) {
	try {
		$gq = $db->prepare('SELECT name FROM guilds WHERE ID = :g');
		$gq->execute([':g' => (int) $player['guild']]);
		$guildName = (string) ($gq->fetchColumn() ?: '');
	} catch (Throwable $e) {}
}
/* Page pills: order, emoji icon and label follow the reference layout the user chose.
   Pages not listed here are appended at the end in their group order. */
$navSpec = [
	'tavern' => ['🍹'], 'resources' => ['⏳'], 'stats' => ['📊', 'Statistics Upgrade'], 'portraits' => ['🪪'],
	'dungeons' => ['🚪'], 'epicgear' => ['🛠️'], 'mystic' => ['✨'], 'mysticrank' => ['📈'],
	'levelrewards' => ['🏆'], 'milestones' => ['👑'], 'guildcamp' => ['🏕️'], 'sets' => ['🐉'], 'chests' => ['🧰'], 'trade' => ['⚖️'], 'territory' => ['🗺️'], 'worldboss' => ['👹'], 'auction' => ['🔨'], 'bank' => ['🏦'], 'forge' => ['⚒️'], 'hellevator' => ['🔥'], 'gold' => ['💱'],
	'toiletkey' => ['💧', 'Toilet'], 'arena' => ['⚔️', 'Arena Manager'], 'rune' => ['🪨'], 'namechange' => ['✏️', 'Rename'],
	'changeclass' => ['🔄'], 'holygrail' => ['🏺'], 'honorshield' => ['🛡️'], 'mount' => ['🐉'],
	'petfood' => ['🥚', 'Pets'], 'overview' => ['ℹ️', 'Informations'], 'events' => ['🌐'], 'rewarble' => ['🎁'],
	'giveaway' => ['🎉'], 'calendar' => ['📅'], 'wheel' => ['🎡'], 'liveops' => ['🗺️'], 'boost' => ['🚀'],
	'tickets' => ['🎧'], 'premium' => ['💰'], 'settings' => ['⚙️'], 'admin' => ['🧰'],
];
$navItems = [];
foreach ($compactGroups as $categoryKey => $group) {
	foreach ($group['items'] as $item) {
		$key = (string) ($item['shop'] ?? $item['sec']);
		$spec = $navSpec[$key] ?? ['•'];
		if (isset($spec[1])) $item['label'] = $spec[1];
		$navItems[] = ['item' => $item, 'cat' => (string) $categoryKey, 'title' => (string) $group['title'], 'emo' => $spec[0],
			'ord' => array_key_exists($key, $navSpec) ? array_search($key, array_keys($navSpec), true) : 900 + count($navItems)];
		if ($routeActive($item)) $activeLabel = (string) $item['label'];
	}
}
usort($navItems, static fn (array $a, array $b): int => $a['ord'] <=> $b['ord']);
/* Pills that stand out, like the reference's highlighted offers. */
$pillTone = ['milestones' => 'gold', 'premium' => 'green'];
$walletOrder = ['mush', 'gold', 'wood', 'stone', 'soul', 'metal', 'arcane'];
$v = static fn (string $file): int => (int) (@filemtime($_SERVER['DOCUMENT_ROOT'] . $file) ?: 1);
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Menu</title>
<link rel="icon" href="/shop/img/favicon.ico">
<link rel="preload" href="/res/ui/fonts/inter-latin-wght-normal.woff2" as="font" type="font/woff2" crossorigin>
<link rel="stylesheet" href="/res/ui/gameframe.css?v=<?= $v('/res/ui/gameframe.css') ?>">
<link rel="stylesheet" href="/res/ui/menu-compact.css?v=<?= $v('/res/ui/menu-compact.css') ?>">
</head>
<body class="gf-page">
<div class="ds-shell" data-compact-menu data-world="<?= $menuWorldNo > 0 ? $menuWorldNo : '' ?>">

	<aside class="ds-side" aria-label="Server">
		<div class="ds-side-title">Server statistics</div>
		<div class="ds-stats">
			<div class="ds-stat"><span>Online players (30min)</span><b data-stat="online"><?= (int) $stats['online'] ?></b></div>
			<div class="ds-stat"><span>Online players (24h)</span><b data-stat="online24"><?= (int) $stats['online24'] ?></b></div>
			<div class="ds-stat"><span>Total accounts</span><b data-stat="total"><?= (int) $stats['total'] ?></b></div>
		</div>

		<?php if ($hell['state'] === 'acik'): ?>
			<div class="ds-event">Hellevator is open. It closes in <b data-countdown="<?= (int) $hell['phase_ends'] ?>"><?= e(menu_duration((int) $hell['phase_ends'] - time())) ?></b>.</div>
		<?php elseif ($hell['state'] === 'odul'): ?>
			<div class="ds-event">Hellevator has ended. Rewards can be claimed until <b><?= e(menu_datetime((int) $hell['claim_end'])) ?></b>.</div>
		<?php elseif ($hell['state'] === 'yakinda'): ?>
			<div class="ds-event is-soon">Next Hellevator starts <b><?= e(menu_datetime((int) $hell['next_start'])) ?></b>.</div>
		<?php endif; ?>

		<div class="ds-side-actions">
			<button type="button" class="ds-side-btn" data-stats-refresh><span class="ds-emo" aria-hidden="true">🔄</span> Refresh server statistics</button>
			<div class="ds-side-pair">
				<button type="button" class="ds-sq" data-sound-toggle aria-pressed="true">
					<span class="ds-emo" aria-hidden="true">🖱️</span><span data-sound-label>On click sounds</span>
				</button>
				<a class="ds-sq" href="?<?= $menuWorldPrefix ?>s=tickets" data-menu-route data-category="account" data-section="tickets" data-status-link>
					<span class="ds-emo" aria-hidden="true">🎧</span><span>Support</span>
				</a>
			</div>
			<a class="ds-side-cta" href="?<?= $menuWorldPrefix ?>s=shop&amp;p=premium" data-menu-route data-category="market" data-shop="premium" data-status-link data-premium-badge>
				<span aria-hidden="true">⚡</span><span data-premium-text><?= $premiumActive ? 'Premium active' : 'Get Premium' ?></span>
			</a>
		</div>
	</aside>

	<div class="ds-main">
		<header class="ds-card ds-head">
			<div class="ds-guild"><?= $guildName !== '' ? '[' . e(mb_strtoupper($guildName)) . ']' : e(mb_strtoupper($menuBrand)) . ' · WORLD ' . $menuDisplayWorldNo ?></div>
			<h1 class="ds-name">[Lv <?= (int) ($player['lvl'] ?? 0) ?>] <?= e($playerName) ?></h1>
			<div class="ds-wallet" aria-label="Resources">
				<?php foreach ($walletOrder as $walletKey): [$walletName, $walletIcon] = $walletDefs[$walletKey]; $amount = (int) $wallet[$walletKey]; ?>
					<span class="ds-coin<?= $amount === 0 ? ' is-zero' : '' ?>" data-wallet-item="<?= $walletKey ?>" data-wallet-name="<?= e($walletName) ?>" title="<?= e($walletName . ': ' . nf($amount)) ?>">
						<img src="/shop/img/<?= e($walletIcon) ?>" alt="<?= e($walletName) ?>"><b data-wallet-key="<?= $walletKey ?>"><?= e(menu_nf_short($amount)) ?></b>
					</span>
				<?php endforeach; ?>
			</div>
		</header>

		<nav class="ds-card ds-nav" aria-label="Pages">
			<ul>
			<?php foreach ($navItems as $nav): $item = $nav['item'];
				$isHell = ($item['shop'] ?? '') === 'hellevator';
				$tone = $pillTone[(string) ($item['shop'] ?? '')] ?? ''; ?>
				<li><a href="<?= $routeHref($item) ?>" class="ds-pill<?= $routeActive($item) ? ' on' : '' ?><?= $tone !== '' ? ' tone-' . $tone : '' ?>"
				   data-menu-route data-nav-item data-category="<?= e($nav['cat']) ?>"
				   data-group-title="<?= e($nav['title']) ?>" data-label="<?= e((string) $item['label']) ?>"
				   <?= isset($item['shop']) ? 'data-shop="' . e((string) $item['shop']) . '"' : 'data-section="' . e((string) $item['sec']) . '"' ?>
				   <?= $routeActive($item) ? 'aria-current="page"' : '' ?>>
					<span class="ds-emo" aria-hidden="true"><?= $nav['emo'] ?></span><span><?= e((string) $item['label']) ?></span>
					<?php if ($isHell && $hellLive): ?><em class="ds-live">Live</em><?php endif; ?>
				</a></li>
			<?php endforeach; ?>
			</ul>
		</nav>

		<main class="ds-card ds-stage menu-stage">
			<div class="ds-banner"><h2 data-crumb-page><?= e($activeLabel) ?></h2></div>
			<iframe id="menuContentFrame" src="<?= e($initialFrame) ?>" title="Menu content"></iframe>
		</main>
	</div>

	<div class="px-palette" data-palette hidden>
		<div class="px-palette-panel" role="dialog" aria-modal="true" aria-label="Search">
			<label class="px-palette-input">
				<svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="11" cy="11" r="7"/><path d="m20 20-3.5-3.5"/></svg>
				<input type="text" data-palette-input placeholder="Search pages…" aria-label="Search pages" autocomplete="off" role="combobox" aria-expanded="true" aria-controls="pxPaletteList">
				<kbd class="ds-kbd">Esc</kbd>
			</label>
			<div class="px-palette-list" id="pxPaletteList" role="listbox" data-palette-list></div>
			<div class="px-palette-foot"><span><kbd class="ds-kbd">↑ ↓</kbd> move</span><span><kbd class="ds-kbd">Enter</kbd> open</span><span class="px-palette-count" data-palette-count></span></div>
		</div>
	</div>
	<script type="application/json" data-palette-data><?= json_encode($palette, JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?></script>
</div>
<script src="/res/ui/clicksound.js?v=<?= $v('/res/ui/clicksound.js') ?>"></script>
<script src="/res/ui/menu-compact.js?v=<?= $v('/res/ui/menu-compact.js') ?>"></script>
</body>
</html>
