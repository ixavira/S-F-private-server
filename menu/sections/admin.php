<?php
/**
 * menu/sections/admin.php — ADMİN PANELİ KABUĞU (Faz 10 · N-2)
 *
 * ROADMAP N-2: *"Ayrı admin login YOK: `players` rolü Admin ise oyun ekranının
 * sağında 'Admin' butonu belirir."* Panel bu yüzden menünün İÇİNDE yaşıyor —
 * oturum, tema ve çerçeve zaten orada; yeni bir giriş yüzeyi açılmıyor.
 *
 * Yönlendirme: `?s=admin&p=<sayfa>` → `menu/sections/admin/<sayfa>.php`
 * ⚠️ `p` YALNIZ `sf_admin_pages()` beyaz listesinden geçer (LFI koruması).
 *
 * Her alt sayfa şunları hazır bulur:
 *   $db · $player (yetkili) · $ADM (sayfa anahtarı) · $csrf · $adminMsg/$adminErr
 */

declare(strict_types=1);

require_once __DIR__ . '/../../sf/admin.php';

/** @var PDO $db @var array|null $player */

if (!sf_admin_guard($player, 'panel')) {
    return;
}

sf_admin_audit_schema($db);

$ADM   = sf_admin_resolve_page((string) ($_GET['p'] ?? 'home'));
$pages = sf_admin_pages();
$csrf  = sf_admin_csrf('admin_' . $ADM);

$adminMsg = '';
$adminErr = '';

/* ⚠️ POST'ta CSRF BURADA doğrulanır — her alt sayfada ayrı ayrı unutulmasın diye
   tek noktada. Alt sayfa yalnız `$_SERVER['REQUEST_METHOD']==='POST'` ise iş
   yapar; jeton geçersizse `$adminErr` dolu gelir ve sayfa işlemi ATLAR. */
$adminPost = ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST';
if ($adminPost && !sf_admin_csrf_ok('admin_' . $ADM)) {
    $adminErr  = 'Invalid token — reload the page and try again.';
    $adminPost = false;
}
?>
<style>
/* ─── Admin paneli (2026-12 PRO tokens) ─── */
.adm-tabs{display:flex;flex-wrap:wrap;gap:6px;margin:0 0 16px}
.gf-page .adm-tabs a{display:inline-flex;align-items:center;gap:7px;min-height:38px;padding:0 12px 0 9px;border-radius:11px;
  text-decoration:none;font-size:13px;font-weight:700;background:var(--ui-surface);border:1px solid var(--ui-border);color:var(--ui-text);transition:.15s}
.gf-page .adm-tabs a:hover{border-color:#2c3550;color:var(--ui-text-strong)}
.gf-page .adm-tabs a.on{background:#1a1f2e;border-color:rgba(245,181,68,.55);color:var(--ui-text-strong);box-shadow:inset 0 -2px 0 var(--ui-gold)}
.adm-tabs img{width:18px;height:18px;object-fit:contain}
.adm-grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(170px,1fr));gap:10px;margin:10px 0}
.adm-kpi{padding:14px;border-radius:14px;background:var(--ui-surface-2);border:1px solid var(--ui-border)}
.adm-kpi b{display:block;font-size:24px;font-weight:800;color:var(--ui-gold);font-variant-numeric:tabular-nums}
.adm-kpi span{display:block;margin-top:4px;font-size:11px;font-weight:700;text-transform:uppercase;letter-spacing:.8px;color:var(--ui-text-dim)}
.adm-kpi.warn{border-color:rgba(245,181,68,.6)}
.adm-scroll{overflow-x:auto;-webkit-overflow-scrolling:touch}
.adm-tbl{width:100%;min-width:640px;border-collapse:collapse;font-size:13px}
.adm-tbl th{text-align:left;color:var(--ui-text-off);font-size:11px;font-weight:800;text-transform:uppercase;letter-spacing:1px;padding:9px 10px;border-bottom:1px solid var(--ui-border)}
.adm-tbl td{padding:9px 10px;border-bottom:1px solid var(--ui-divider);vertical-align:top}
.adm-tbl tr:hover td{background:rgba(255,255,255,.02)}
.adm-form{display:grid;grid-template-columns:repeat(auto-fit,minmax(160px,1fr));gap:10px;align-items:end}
.gf-page .adm-form label{margin:0 0 5px;font-size:11px}
.adm-form input,.adm-form select,.adm-form textarea{width:100%}
.adm-danger{background:rgba(255,122,89,.08);border-color:rgba(255,122,89,.4);color:#ffb3a3}
.adm-note{font-size:12px;color:var(--ui-text-dim);margin-top:6px;line-height:1.55}
.gf-page .gf-panel h2{margin-top:0}
@media (prefers-reduced-motion:reduce){.adm-tabs a{transition:none}}
</style>

<h1>Admin panel</h1>
<p class="hint">
  Signed in as <b><?= e((string) ($player['name'] ?? '?')) ?></b>
  (ID <?= (int) ($player['ID'] ?? 0) ?>, perm <?= (int) ($player['perm'] ?? 0) ?>).
  Every change you make here is written to the <b>audit log</b>.
</p>

<nav class="adm-tabs">
  <?php foreach ($pages as $key => $meta): ?>
    <a class="<?= $ADM === $key ? 'on' : '' ?>" href="?s=admin&amp;p=<?= e($key) ?>">
      <img src="/shop/img/<?= e($meta['icon']) ?>" alt="" loading="lazy"><?= e($meta['label']) ?>
    </a>
  <?php endforeach; ?>
</nav>

<?php
$file = __DIR__ . '/admin/' . $ADM . '.php';
if (is_file($file)) {
    require $file;   // ← $ADM whitelist'ten geçti, serbest girdi değil
} else {
    echo '<div class="panel"><div class="empty">This page is not built yet.</div></div>';
}
