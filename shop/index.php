<?php
/**
 * shop/index.php — WEB SHOP (sıfırdan, 2026-07-17)
 *
 * Neden yeniden yazıldı (kullanıcı isteği):
 *  - Eski shop sfgameold'dan olduğu gibi alınmıştı, arayüzü bozuk çalışıyordu.
 *  - Bootstrap/SweetAlert'i CDN'den çekiyordu → CDN erişilemezse TÜM arayüz çöküyordu
 *    ("menüler görünmüyor" şikayeti). Yeni shop tamamen SELF-CONTAINED (dış istek yok).
 *  - Fiyatlar kod ve HTML'de ayrı yazılıydı → uyuşmazlık oluşuyordu (bkz DECISIONS D-15).
 *    Artık TEK MERKEZ: shop/config.php
 *
 * Kapsam (kullanıcı kararı):
 *  - Resources (YENİ: her kaynak mantarla) / Tavern / Dungeons / Portraits / Stats
 *  - Voucher KALDIRILDI · Player Profile KALDIRILDI (Faz 7'de Show Panels bölgesine taşınacak)
 *
 * Güvenlik: ssid çerezi ile kimlik, sayfa whitelist (LFI), tüm çıktı escape (XSS),
 *           tüm sorgular prepared statement.
 */

declare(strict_types=1);

ini_set('display_errors', '0');
require_once __DIR__ . '/../settings.php';
require_once __DIR__ . '/../sf/error_logging.php'; // hatalar log/error.log'a (sessiz boş sayfa/500 olmasın)
require_once __DIR__ . '/../sf/premium.php';       // topbar rozeti (sf_premium_is_active)

require_once __DIR__ . '/../sf/live_settings.php';
$SHOP = sf_shop_config(); // shop/config.php + prices changed in Admin → Game Settings

/* ─── Oyuncu kimliği (ssid çerezi) ─────────────────────────────────────── */
$ssid   = (string) ($_COOKIE['ssid'] ?? '');
$player = null;

if (preg_match('/^[a-f0-9]{32}$/i', $ssid)) {
    // fortress.b0 = kale seviyesi → odun/taş depo kapasitesi (Fortress::getGlobalMaxResources)
    $qry = $db->prepare(
        'SELECT players.*, fortress.wood, fortress.stone, fortress.b0 AS fort_level, underworld.soul
         FROM players
         LEFT JOIN fortress   ON fortress.owner   = players.ID
         LEFT JOIN underworld ON underworld.owner = players.ID
         WHERE players.ssid = :ssid LIMIT 1'
    );
    $qry->execute([':ssid' => $ssid]);
    $player = $qry->fetch(PDO::FETCH_ASSOC) ?: null;
}

/* ─── Sayfa seçimi (whitelist → LFI koruması) ──────────────────────────── */
/* ⚠️ İKİ KÜTÜK SENKRON KALMALI: burası VE menu/config.php MENU_GROUPS.
   Yalnız menüye eklemek YETMEZ — buraya eklenmeyen sayfa sessizce 'resources'a
   düşer (satır 66). Premium eklenirken tam bu hata yaşandı (D-50). */
$pages = [
    /* Giveaway (liste md.22). ⚠️ Menüde KOŞULLU görünüyor ama burada her zaman
       kayıtlı: doğrudan bağlantıyla gelen oyuncu 'resources'a düşmesin, sayfa
       kendisi "şu an giveaway yok" desin. Ödül cüzdanına da buradan ulaşılır. */
    'giveaway'  => 'Giveaway',
    'premium'   => 'Premium',
    'resources' => 'Resources',
    'gold'      => 'Gold',
    'hellevator' => 'Hellevator',
    'tavern'    => 'Tavern',
    'dungeons'  => 'Dungeons',
    'portraits' => 'Portraits',
    'stats'     => 'Attributes',
    'holygrail' => 'Holy Grail',
    'toiletkey'  => 'Toilet Key',
    'changeclass' => 'Change Class',
    'boost'       => 'Boosts',
    'petfood'     => 'Pet Food',
    'honorshield' => 'Honor Shield',
    'mount'       => 'Dragon Mount',
    'arena'       => 'Arena',
    'rune'        => 'Arena Runes',
    'epicgear'    => 'Epic Gear',
    'namechange'  => 'Change Name',
    'rewarble'    => 'Gift Card',
    'wheel'       => 'Wheel of Fortune',
    'calendar'    => 'Event Calendar',
    'milestones'  => 'Milestones',
    'guildcamp'   => 'Guild Camp',     // 2026-12 (sf/guild_camp.php)
    'sets'        => 'Legendary Sets', // 2026-12 (sf/item_sets.php)
    'chests'      => 'Chests',         // 2026-12 (sf/chests.php)
    'trade'       => 'Marketplace',    // 2026-12 (sf/market.php)
    'territory'   => 'Territory War',  // 2026-12 (sf/territory.php)
    'worldboss'   => 'World Boss',     // 2026-12 (sf/worldboss.php)
    'bank'        => 'Bank',           // 2026-12 (sf/bank.php)
    'auction'     => 'Auction House',  // 2026-12 (sf/auction.php)
    'forge'       => 'The Forge',      // 2026-12 (sf/crafting.php)
    /* ⚠️ `milestones` ile KARIŞTIRMA: o BAĞIŞ kademesi (harcanan para),
       bu SEVİYE kademesi (karakterin seviyesi). İkisi ayrı sayfa, ayrı tablo. */
    'levelrewards' => 'Level Rewards',
    'mystic'      => 'Mystic Level',   // 2026-12: eski 'godmayhem' (aşağıda yönlendirme)
    'mysticrank'  => 'Mystic Ranking',
];
try {
    require_once __DIR__ . '/../sf/liveops_gate.php';
    if (sf_liveops_gate_enabled($db)) {
        $pages['liveops'] = 'Adventure Hub';
    }
} catch (Throwable $e) {
    // Optional hub failure must not affect the existing shop.
}
/* GÖMÜLÜ MOD: menü mağazayı çerçevede açarken ?embed=1 gönderir → mağaza kendi
   navigasyonunu ve dış boşluklarını gizler, tek menü görüntüsü korunur. */
$sfEmbed = isset($_GET['embed']) && $_GET['embed'] === '1';
$sfShopWorldNo = (int) ($sfRequestWorldNo ?? 0);
$sfShopWorldPrefix = $sfShopWorldNo > 0 ? 'sf_world=' . $sfShopWorldNo . '&amp;' : '';
$page = (string) ($_GET['page'] ?? 'resources');
if ($page === 'godmayhem') {
    $page = 'mystic';   // God Mayhem → Mystic Level (eski bağlantılar)
}
if (!isset($pages[$page])) {
    $page = 'resources';
}

/* ─── Yardımcılar ──────────────────────────────────────────────────────── */
function e(?string $s): string { return htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8'); }
function nf(float|int $n, int $dec = 0): string { return number_format((float) $n, $dec, '.', ','); }

/** Blacksmith alanı "metal/arcane/..." biçiminde tutulur */
function sf_shop_blacksmith(array $player): array
{
    $raw = (string) ($player['blacksmith'] ?? '');
    if ($raw === '') return [0, 0];
    $p = array_map('intval', explode('/', $raw));
    return [$p[0] ?? 0, $p[1] ?? 0];
}

$msg = null; // ['type'=>'ok|err','text'=>'...']

/* ─── Sayfa mantığı (POST işlemleri burada çalışır) ────────────────────── */
$index = true; // sayfaların doğrudan çağrılmasını engelleyen bayrak
if ($player !== null && (int) ($player['banned'] ?? 0) === 0) {
    /* ★ 2026-12 fix: purchases take the SAME per-player lock as game requests
       (`sfac:p:<id>`, sf/anticheat.php). Without it, a game request that was
       already running could write an old gold/mushroom value back over a shop
       purchase. After the lock the player row is read again, fresh. */
    $sfShopLock = '';
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
        $sfShopLock = 'sfac:p:' . (int) $player['ID'];
        try {
            $lk = $db->prepare('SELECT GET_LOCK(:k, 10)');
            $lk->execute([':k' => $sfShopLock]);
            if ((int) $lk->fetchColumn() !== 1) { $sfShopLock = ''; }
        } catch (Throwable $e) { $sfShopLock = ''; }
        if ($sfShopLock === '') {
            $_POST = [];
            $msg = ['type' => 'err', 'text' => 'The server is busy with your account. Please try again.'];
        } else {
            $qry->execute([':ssid' => $ssid]);
            $player = $qry->fetch(PDO::FETCH_ASSOC) ?: $player;
        }
    }
    try {
        require __DIR__ . '/pages/' . $page . '.php';
    } finally {
        if ($sfShopLock !== '') {
            try { $db->prepare('SELECT RELEASE_LOCK(:k)')->execute([':k' => $sfShopLock]); } catch (Throwable $e) {}
        }
    }
}

[$metal, $arcane] = $player ? sf_shop_blacksmith($player) : [0, 0];

/* ─── TEMA: SAYFA BASINA ARKAPLAN  (D-243) ──────────────────────────────────
   Her mağaza sayfasının kendi "odası" var: `res/theme/shop/<slug>.webp`.
   Dosya adları `$pages` ANAHTARLARIYLA birebir aynı (üretici:
   `scratchpad/_theme_assets.php`, grup `webshop`).

   ⚠️ `is_file()` KONTROLÜ ŞART: yeni bir sayfa eklenip görseli hazırlanmazsa
      ekran kırık görsel değil, sade zemin gösterir — mağaza çalışmaya devam eder.
   ⚠️ `$page` whitelist'ten geçmiş bir anahtar (yukarıda `isset($pages[$page])`),
      yani yola serbest girdi GİRMİYOR. Yine de `rawurlencode` ile yazılıyor. */
$shopBg = is_file(__DIR__ . '/../res/theme/shop/' . $page . '.webp')
    ? '/res/theme/shop/' . rawurlencode($page) . '.webp'
    : '';
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= e($gameName) ?> — Shop</title>
<link rel="shortcut icon" href="img/favicon.ico">
<link rel="stylesheet" href="/res/ui/gameframe.css?v=<?= @filemtime($_SERVER["DOCUMENT_ROOT"]."/res/ui/gameframe.css") ?: 1 ?>">
<style>
/* 2026-12 REDESIGN — shop layer on top of res/ui/gameframe.css (flat dark theme).
   Only shop-specific layout lives here; colors/buttons/cards come from the shared
   file (D-15). ⚠️ Selectors that must beat gameframe use `body.gf-page …`. */
<?php if ($shopBg !== '' && !$sfEmbed): ?>
/* Standalone shop only: the per-page room art (D-243) stays as a subtle backdrop.
   Inside the menu (embed) the page is flat like the rest of the panel. */
body.gf-page::before{content:"";position:fixed;inset:0;z-index:0;pointer-events:none;
  background:var(--ui-bg) url("<?= e($shopBg) ?>") center top/cover no-repeat;
  filter:brightness(.55) saturate(.9)}
<?php endif; ?>

.container{max-width:1500px;margin:0 auto;padding:16px 14px 28px;position:relative;z-index:1}

/* Resource bar (standalone only — hidden in embed, the menu header shows it) */
.topbar{
	display:flex;flex-wrap:wrap;align-items:center;gap:8px 12px;margin-bottom:14px;padding:12px 16px;
	background:var(--ui-surface);border:1px solid var(--ui-border);border-radius:var(--ui-r-lg);
}
.pname{color:var(--ui-text-strong);font-weight:800;font-size:16px}
.pbadge{margin-right:auto;font-size:10px;font-weight:700;letter-spacing:.6px;text-transform:uppercase;
        padding:4px 9px;border-radius:20px;border:1px solid;white-space:nowrap}
.pbadge.on{color:#2a1d02;background:var(--ui-gold);border-color:#f0d68a}
.pbadge.off{color:var(--ui-text-muted);border-color:#3b4767}
.res{display:inline-flex;align-items:center;gap:6px;padding:5px 11px 5px 8px;border-radius:20px;
     background:var(--ui-surface-2);border:1px solid var(--ui-border);font-size:13px}
.res img{width:18px;height:18px;object-fit:contain}
.res b{color:var(--ui-text-strong);font-variant-numeric:tabular-nums}

/* Page nav (standalone only) */
.layout{display:block}
.menu{display:grid;grid-template-columns:repeat(auto-fill,minmax(150px,1fr));gap:8px;margin-bottom:14px;
      padding:14px;background:var(--ui-surface);border:1px solid var(--ui-border);border-radius:var(--ui-r-lg)}
.gf-page .menu a{
	display:flex;align-items:center;justify-content:center;height:40px;padding:0 10px;white-space:nowrap;
	border-radius:var(--ui-r-sm);font-weight:600;font-size:13px;
	background:var(--ui-surface-2);border:1px solid var(--ui-border-2);color:var(--ui-text);
	transition:border-color .15s,transform .15s;
}
.gf-page .menu a:hover{border-color:#5b6b90;color:var(--ui-text-strong);transform:translateY(-1px)}
.gf-page .menu a.on{background:var(--ui-accent);border-color:var(--ui-accent);color:#fff;box-shadow:var(--ui-accent-glow)}

.content{
	position:relative;background:var(--ui-surface);border:1px solid var(--ui-border);
	border-radius:var(--ui-r-lg);padding:20px;
}

/* ── Cards & item tiles ─────────────────────────────────────────────────── */
.card{max-width:none;margin:0 0 24px}
.card h1{font-size:18px;color:var(--ui-gold);margin-bottom:12px}
.grid{margin-top:16px}
.sub{font-size:12px;color:var(--s400)}

/* ── Embedded in the menu: no outer chrome, the shell provides it ──────── */
.layout.embed{grid-template-columns:1fr}
body.sfembed{background:transparent;background-image:none}
body.sfembed .container{max-width:none;padding:24px 24px 32px}
body.sfembed .topbar{display:none}
/* In the menu the banner already frames the page: the outer card wrapper becomes invisible. */
body.sfembed .content>.card{background:transparent;border:0;padding:0;border-radius:0;box-shadow:none;margin:0;-webkit-backdrop-filter:none;backdrop-filter:none}
body.sfembed .content>.card>h1:first-child{display:none}
body.sfembed .content{border:0;background:transparent;padding:0;border-radius:0}

@media (max-width:760px){
	.container,body.sfembed .container{padding:14px 12px 20px}
	.content{padding:14px}
	.menu{grid-template-columns:repeat(auto-fill,minmax(130px,1fr))}
}

/* Gentle page entrance */
.content{animation:shopIn .25s ease-out}
@keyframes shopIn{from{opacity:0;transform:translateY(6px)}to{opacity:1;transform:none}}

@media (prefers-reduced-motion:reduce){
  *,*::before,*::after{animation:none !important;transition:none !important}
  .gf-page .menu a:hover,.item:hover{transform:none}
}
</style>
</head>
<body class="gf-page<?= $sfEmbed ? ' sfembed' : '' ?>">
<div class="container">

<?php if ($player === null): ?>
  <div class="card">
    <h1>Shop</h1>
    <div class="msg err" style="margin-top:16px">You are not logged in. Please open the shop from inside the game.</div>
  </div>

<?php elseif ((int) ($player['banned'] ?? 0) !== 0): ?>
  <div class="card">
    <h1>Shop</h1>
    <div class="msg err" style="margin-top:16px">Your account is banned.</div>
  </div>

<?php else: ?>
  <div class="topbar">
    <span class="pname"><?= e((string) $player['name']) ?></span>
    <?php
    $sfIsPremium = sf_premium_is_active($player);
    /* ⚠️ Gömülü modda burası IFRAME içi. `?s=shop&p=` menünün adresi; iframe içinde
       kullanılırsa `page` parametresi kaybolup 'resources'a düşer. Gömülüyken üst
       çerçeveyi menüye götür (sol menü seçimi de senkron kalsın), tek başınayken
       mağazanın kendi `?page=` adresini kullan. */
    $sfBadgeHref   = $sfEmbed
        ? '/menu/?' . $sfShopWorldPrefix . 's=shop&amp;p=premium'
        : '?' . $sfShopWorldPrefix . 'page=premium';
    $sfBadgeTarget = $sfEmbed ? ' target="_top"' : '';
    ?>
    <a class="pbadge <?= $sfIsPremium ? 'on' : 'off' ?>" href="<?= $sfBadgeHref ?>"<?= $sfBadgeTarget ?>
       title="<?= e(sf_premium_label($player)) ?>"><?= $sfIsPremium ? 'Premium' : 'Non-premium' ?></a>
    <span class="res"><img src="img/gold.png" alt=""><b><?= nf(((int) $player['silver']) / 100) ?></b></span>
    <span class="res"><img src="img/mush.png" alt=""><b><?= nf((int) $player['mush']) ?></b></span>
    <span class="res"><img src="img/wood.png" alt=""><b><?= nf((int) ($player['wood'] ?? 0)) ?></b></span>
    <span class="res"><img src="img/stone.png" alt=""><b><?= nf((int) ($player['stone'] ?? 0)) ?></b></span>
    <span class="res"><img src="img/soul.png" alt=""><b><?= nf((int) ($player['soul'] ?? 0)) ?></b></span>
    <span class="res"><img src="img/metal.png" alt=""><b><?= nf($metal) ?></b></span>
    <span class="res"><img src="img/arcane.png" alt=""><b><?= nf($arcane) ?></b></span>
  </div>

  <div class="layout<?= $sfEmbed ? ' embed' : '' ?>">
    <?php if (!$sfEmbed): /* GÖMÜLÜ modda mağazanın kendi navigasyonu GİZLENİR —
         sayfa seçimi menünün sol tarafından yapılıyor (tek menü, 2026-07-21). */ ?>
    <nav class="menu">
      <?php foreach ($pages as $slug => $title): ?>
        <a href="?<?= $sfShopWorldPrefix ?>page=<?= e($slug) ?>" class="<?= $slug === $page ? 'on' : '' ?>"><?= e($title) ?></a>
      <?php endforeach; ?>
    </nav>
    <?php endif; ?>

    <main class="content">
      <?php
        // Sayfa çıktısı: pages/*.php içindeki render() fonksiyonu
        if (function_exists('sf_shop_render')) {
            sf_shop_render($player, $SHOP, $msg);
        }
      ?>
    </main>
  </div>
<?php endif; ?>

</div>
<script src="/res/ui/dragscroll.js?v=<?= @filemtime($_SERVER["DOCUMENT_ROOT"]."/res/ui/dragscroll.js") ?: 1 ?>"></script>
<!-- N-6: tiklama sesi (kapatilabilir — menu > Settings) -->
<script src="/res/ui/clicksound.js?v=<?= @filemtime($_SERVER["DOCUMENT_ROOT"]."/res/ui/clicksound.js") ?: 1 ?>"></script>
<?php if ($sfEmbed): ?>
<script>
if (window.parent !== window) {
	window.parent.postMessage({type: 'sf-menu-route', kind: 'shop', query: location.search}, location.origin);
}
</script>
<?php endif; ?>
<?php if ($sfShopWorldNo > 0): ?>
<script>
/* Gomme shop root PLAY'de ayni dunya DB'sinde kalir. Formlar sunucu tarafinda
 * tekrar ssid + CSRF ile dogrulanir; bu alan yalniz DB secimidir. */
(function (worldNo) {
	document.addEventListener('click', function (ev) {
		var a = ev.target && ev.target.closest ? ev.target.closest('a[href]') : null;
		if (!a) return;
		try {
			var u = new URL(a.href, location.href);
			if (u.origin === location.origin && (/^\/shop\//.test(u.pathname) || /^\/menu\//.test(u.pathname) || /^\/payment\//.test(u.pathname))) {
				u.searchParams.set('sf_world', String(worldNo));
				a.href = u.href;
			}
		} catch (e) {}
	}, true);
	Array.prototype.forEach.call(document.forms, function (form) {
		var input = document.createElement('input');
		input.type = 'hidden'; input.name = 'sf_world'; input.value = String(worldNo);
		form.appendChild(input);
	});
})(<?= $sfShopWorldNo ?>);
</script>
<?php endif; ?>
</body>
</html>
