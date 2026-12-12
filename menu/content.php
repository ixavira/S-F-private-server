<?php
/**
 * Persistent compact menu shell's isolated content surface.
 * Existing section files execute in their own request, so forms and admin pages
 * keep their original behavior and cannot collide with shop render functions.
 */

declare(strict_types=1);
require_once __DIR__ . '/config.php';

$player = menu_current_player($db);
$section = menu_resolve_section((string) ($_GET['s'] ?? 'overview'));
$stats = menu_server_stats($db);
$menuWorldNo = (int) ($sfRequestWorldNo ?? 0);

if ($section === 'shop') {
	$page = menu_resolve_shop_page((string) ($_GET['p'] ?? 'resources'));
	$query = $_GET;
	unset($query['s'], $query['p']);
	$query['embed'] = '1';
	$query['page'] = $page;
	header('Location: /shop/?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986));
	exit;
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= e(MENU_SECTIONS[$section]['label'] ?? 'Menu') ?></title>
<link rel="icon" href="/shop/img/favicon.ico">
<link rel="stylesheet" href="/res/ui/gameframe.css?v=<?= @filemtime($_SERVER['DOCUMENT_ROOT'] . '/res/ui/gameframe.css') ?: 1 ?>">
<style>
html,body{min-height:100%;background:transparent!important}
body.menu-content::before{display:none}
.menu-content-main{position:relative;z-index:1;padding:24px 24px 32px;min-height:100vh}
.menu-content-main>.card{min-height:112px}
.menu-content-main>.card .sub .btn{width:100%}
@media(max-width:700px){.menu-content-main{padding:14px 12px 18px}}
</style>
</head>
<body class="gf-page menu-content">
<main class="menu-content-main">
<?php
if ($player === null) {
	echo '<h1>Menu</h1><div class="panel"><div class="empty">'
		. 'No session found. Please open the menu from inside the game.</div></div>';
} else {
	require __DIR__ . '/sections/' . $section . '.php';
}
?>
</main>
<script src="/res/ui/dragscroll.js?v=<?= @filemtime($_SERVER['DOCUMENT_ROOT'] . '/res/ui/dragscroll.js') ?: 1 ?>"></script>
<script src="/res/ui/clicksound.js?v=<?= @filemtime($_SERVER['DOCUMENT_ROOT'] . '/res/ui/clicksound.js') ?: 1 ?>"></script>
<script>
(function (worldNo, section) {
	function preserve(url) {
		try {
			var u = new URL(url, location.href);
			if (u.origin === location.origin && (/^\/menu\//.test(u.pathname) || /^\/shop\//.test(u.pathname) || /^\/payment\//.test(u.pathname))) {
				if (worldNo > 0) u.searchParams.set('sf_world', String(worldNo));
				return u.href;
			}
		} catch (e) {}
		return url;
	}
	document.addEventListener('click', function (event) {
		var link = event.target && event.target.closest ? event.target.closest('a[href]') : null;
		if (link) link.href = preserve(link.href);
	}, true);
	Array.prototype.forEach.call(document.forms, function (form) {
		if (worldNo <= 0 || form.querySelector('input[name="sf_world"]')) return;
		var input = document.createElement('input');
		input.type = 'hidden'; input.name = 'sf_world'; input.value = String(worldNo);
		form.appendChild(input);
	});
	if (window.parent !== window) {
		window.parent.postMessage({type: 'sf-menu-route', kind: 'menu', query: location.search}, location.origin);
	}
})(<?= $menuWorldNo ?>, <?= json_encode($section) ?>);
</script>
</body>
</html>
