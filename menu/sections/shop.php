<?php
/**
 * menu/sections/shop.php — Mağaza, MENÜNÜN İÇİNDE
 *
 * Önce sol menüdeki Shop bağlantısı `target="_top"` ile tüm pencereyi /shop/'a
 * götürüyordu → oyundan kopan "saçma sapan yeni ekran" (kullanıcı geri bildirimi).
 * Artık shop menünün içerik alanında iframe olarak açılıyor: sol bölüm menüsü
 * ekranda kalır, oyundan çıkılmaz.
 */

declare(strict_types=1);

/* TEK MENÜ (2026-07-21): mağaza sayfası artık SOL MENÜDEN seçiliyor (?s=shop&p=...).
   `embed=1` mağazanın KENDİ navigasyonunu gizler → iç içe iki menü yok.
   Sayfa adı whitelist'ten geçiyor (menu_resolve_shop_page) → serbest girdi yok. */
$shopPage  = menu_resolve_shop_page((string) ($_GET['p'] ?? ''));
$shopWorld = (int) ($GLOBALS['sfRequestWorldNo'] ?? 0);
$shopWorldQuery = $shopWorld > 0 ? '&amp;sf_world=' . $shopWorld : '';
$shopTitle = 'Shop';
foreach (MENU_GROUPS as $g) {
	foreach ($g['items'] as $it) {
		if (($it['shop'] ?? null) === $shopPage) { $shopTitle = $it['label']; break 2; }
	}
}
?>
<h1><?= e($shopTitle) ?></h1>
<div class="shopwrap">
	<iframe src="/shop/?embed=1<?= $shopWorldQuery ?>&amp;page=<?= e($shopPage) ?>" title="<?= e($shopTitle) ?>" loading="lazy"></iframe>
</div>
<style>
/* Mağaza kendi düzenine sahip; menünün içerik alanını tamamen kaplasın. */
.shopwrap{
	border:1px solid var(--gf-line);border-radius:6px;overflow:hidden;
	padding:0;height:calc(100vh - 130px);min-height:420px;
}
.shopwrap iframe{width:100%;height:100%;border:0;display:block;background:transparent}
</style>
