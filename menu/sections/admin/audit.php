<?php
/**
 * menu/sections/admin/audit.php — DENETİM KAYDI (N-2)
 *
 * Panelden yapılan HER değişikliğin kalıcı kaydı: kim, ne zaman, kime, ne yaptı,
 * eski ve yeni değer.
 *
 * ★ NEDEN AYRI TABLO (dosya log'u değil): `log/*.log` döndürülüp siliniyor ve
 *   artık web'den de erişilemiyor (D-112). Yetkili işlemleri ise KALICI olmalı —
 *   "bu oyuncuya kim 10 milyon mantar verdi?" sorusunun cevabı aylar sonra da
 *   durmalı. Yetkinin kötüye kullanıldığını gösterebilecek tek kayıt budur.
 *
 * ⚠️ SALT OKUNUR. Panelden silme/düzenleme YOKTUR — silinebilen bir denetim
 *    kaydı denetim kaydı değildir.
 */

declare(strict_types=1);

/** @var PDO $db @var array $player */

$fAction = trim((string) ($_GET['a'] ?? ''));
$fAdmin  = (int) ($_GET['adm'] ?? 0);
$page    = max(1, (int) ($_GET['pg'] ?? 1));
$per     = 50;

$actions = [];
$rows    = [];
$total   = 0;

try {
    sf_admin_audit_schema($db);

    foreach ($db->query('SELECT action, COUNT(*) c FROM admin_audit GROUP BY action ORDER BY c DESC') as $r) {
        $actions[(string) $r['action']] = (int) $r['c'];
    }

    $where = [];
    $args  = [];
    if ($fAction !== '' && isset($actions[$fAction])) {
        $where[] = 'action = :a';
        $args[':a'] = $fAction;
    }
    if ($fAdmin > 0) {
        $where[] = 'admin_id = :adm';
        $args[':adm'] = $fAdmin;
    }
    $w = $where ? ' WHERE ' . implode(' AND ', $where) : '';

    $st = $db->prepare("SELECT COUNT(*) FROM admin_audit$w");
    $st->execute($args);
    $total = (int) $st->fetchColumn();

    $st = $db->prepare("SELECT * FROM admin_audit$w ORDER BY id DESC LIMIT $per OFFSET " . (($page - 1) * $per));
    $st->execute($args);
    $rows = $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
} catch (Throwable $e) {
    $rows = [];
}

$pages = max(1, (int) ceil($total / $per));
$qs = static function (array $over) use ($fAction, $fAdmin, $page): string {
    $q = array_merge(['s' => 'admin', 'p' => 'audit', 'a' => $fAction, 'adm' => $fAdmin ?: '', 'pg' => $page], $over);
    return '?' . http_build_query(array_filter($q, static fn($v) => $v !== '' && $v !== 0));
};
?>

<h2>Audit log</h2>
<p class="hint">
  Every change made through this panel is recorded here permanently.
  This page is <b>read-only</b> — entries cannot be edited or deleted, by design.
</p>

<?php if ($actions): ?>
  <div class="adm-tabs" style="margin-bottom:10px">
    <a class="<?= $fAction === '' ? 'on' : '' ?>" href="<?= e($qs(['a' => '', 'pg' => 1])) ?>">All (<?= sf_admin_n($total ?: array_sum($actions)) ?>)</a>
    <?php foreach ($actions as $a => $c): ?>
      <a class="<?= $fAction === $a ? 'on' : '' ?>" href="<?= e($qs(['a' => $a, 'pg' => 1])) ?>"><?= e($a) ?> (<?= (int) $c ?>)</a>
    <?php endforeach; ?>
  </div>
<?php endif; ?>

<div class="panel">
<?php if (!$rows): ?>
  <div class="empty">Nothing recorded yet.</div>
<?php else: ?>
  <div class="adm-scroll">
    <table class="adm-tbl">
      <thead><tr><th>When</th><th>Admin</th><th>Action</th><th>Target</th><th>Detail</th><th>IP</th></tr></thead>
      <tbody>
      <?php foreach ($rows as $r): ?>
        <tr>
          <td class="hint" style="white-space:nowrap"><?= e(date('Y-m-d H:i:s', (int) $r['created_at'])) ?></td>
          <td>
            <a href="?s=admin&amp;p=players&amp;q=<?= (int) $r['admin_id'] ?>&amp;id=<?= (int) $r['admin_id'] ?>">
              <?= e((string) $r['admin_name']) ?></a>
            <div class="hint">#<?= (int) $r['admin_id'] ?></div>
          </td>
          <td><b><?= e((string) $r['action']) ?></b></td>
          <td>
            <?php if ((int) $r['target_id'] > 0): ?>
              <a href="?s=admin&amp;p=players&amp;q=<?= (int) $r['target_id'] ?>&amp;id=<?= (int) $r['target_id'] ?>">#<?= (int) $r['target_id'] ?></a>
            <?php else: ?>—<?php endif; ?>
          </td>
          <td class="hint" style="word-break:break-word;max-width:320px"><?= e((string) ($r['detail'] ?? '')) ?></td>
          <td class="hint"><?= e((string) ($r['ip'] ?? '')) ?></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </div>

  <?php if ($pages > 1): ?>
    <div class="btnrow" style="margin-top:10px;gap:8px;flex-wrap:wrap">
      <?php if ($page > 1): ?><a class="btn" href="<?= e($qs(['pg' => $page - 1])) ?>">← Newer</a><?php endif; ?>
      <span class="hint" style="align-self:center">Page <?= $page ?> / <?= $pages ?> · <?= sf_admin_n($total) ?> entries</span>
      <?php if ($page < $pages): ?><a class="btn" href="<?= e($qs(['pg' => $page + 1])) ?>">Older →</a><?php endif; ?>
    </div>
  <?php endif; ?>
<?php endif; ?>
</div>
