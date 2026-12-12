<?php
/**
 * menu/sections/admin/home.php — GÖSTERGE PANELİ (N-2)
 *
 * Amaç: yetkili panele girdiğinde "şu an ilgilenmem gereken bir şey var mı?"
 * sorusunun cevabını TEK BAKIŞTA görsün. Bu yüzden sayılar iki gruba ayrıldı:
 *   · BEKLEYEN İŞ (açık ticket, onay bekleyen hediye kartı) — vurgulanır
 *   · durum bilgisi (oyuncu, çevrimiçi, bakım)
 *
 * Salt okunur — burada hiçbir şey değiştirilmez.
 */

declare(strict_types=1);

/** @var PDO $db @var array $player @var string $csrf */

/** Sorgu patlarsa panel çökmesin; sayı yerine "?" göster. */
$q = static function (PDO $db, string $sql, array $args = []): ?int {
    try {
        $st = $db->prepare($sql);
        $st->execute($args);
        return (int) $st->fetchColumn();
    } catch (Throwable $e) {
        return null;
    }
};
$show = static fn(?int $v): string => $v === null ? '?' : sf_admin_n($v);

$now = time();

/* ─── Bekleyen iş ─── */
$openTickets = $q($db, "SELECT COUNT(*) FROM shop_tickets WHERE status = 'open'");
$pendingGift = $q($db, "SELECT COUNT(*) FROM rewarble_codes WHERE status = 'pending'");
$pendingPay  = $q($db, "SELECT COUNT(*) FROM shop_orders
                        WHERE granted_at = 0 AND status IN ('pending','confirming','unconfirmed','giftcard')
                          AND expires_at > :n", [':n' => $now]);
$openAc      = $q($db, "SELECT COUNT(*) FROM sf_anticheat_cases WHERE status IN ('open','reviewing','watched')");
$criticalAc  = $q($db, "SELECT COUNT(*) FROM sf_anticheat_cases WHERE status IN ('open','reviewing','watched') AND severity='critical'");

/* ─── Durum ───────────────────────────────────────────────────────────────
   ⚠️ Çevrimiçi ölçütü `poll` kolonudur (son istek zaman damgası) ve bot
   filtresi landing sayfasıyla AYNI tutulur — aksi halde panel ile herkese
   açık sayfa FARKLI sayı gösterir ve hangisinin doğru olduğu belirsiz kalır.
   `players` tablosunda "kayıt tarihi" kolonu YOK; "bugün yeni" bu yüzden
   hesaplanamıyor, uydurmak yerine gösterilmiyor. */
$notBot    = "banned = 0 AND name NOT LIKE 'AUTO BOT%'";
$players   = $q($db, "SELECT COUNT(*) FROM players WHERE $notBot");
$allRows   = $q($db, 'SELECT COUNT(*) FROM players');
$banned    = $q($db, 'SELECT COUNT(*) FROM players WHERE banned = 1');
$admins    = $q($db, 'SELECT COUNT(*) FROM players WHERE perm >= ' . SF_ADMIN_PERM);
$online15  = $q($db, "SELECT COUNT(*) FROM players WHERE $notBot AND poll > :t", [':t' => $now - 900]);
$online24  = $q($db, "SELECT COUNT(*) FROM players WHERE $notBot AND poll > :t", [':t' => $now - 86400]);
$guilds    = $q($db, 'SELECT COUNT(*) FROM guilds');

/* ─── Son yetkili işlemleri ─── */
$recent = [];
try {
    $recent = $db->query('SELECT * FROM admin_audit ORDER BY id DESC LIMIT 8')->fetchAll(PDO::FETCH_ASSOC) ?: [];
} catch (Throwable $e) { /* tablo yeni oluşmuş olabilir */ }
?>

<h2>Needs attention</h2>
<div class="adm-grid">
  <div class="adm-kpi<?= ($openTickets ?? 0) > 0 ? ' warn' : '' ?>">
    <b><?= $show($openTickets) ?></b><span>Open tickets</span>
  </div>
  <div class="adm-kpi<?= ($pendingGift ?? 0) > 0 ? ' warn' : '' ?>">
    <b><?= $show($pendingGift) ?></b><span>Gift cards to review</span>
  </div>
  <div class="adm-kpi">
    <b><?= $show($pendingPay) ?></b><span>Payments in progress</span>
  </div>
  <div class="adm-kpi<?= ($criticalAc ?? 0) > 0 ? ' warn' : '' ?>">
    <b><?= $show($openAc) ?></b><span>Anti-Cheat cases (<?= $show($criticalAc) ?> critical)</span>
  </div>
</div>
<?php if (($openTickets ?? 0) > 0 || ($pendingGift ?? 0) > 0): ?>
  <p class="adm-note">
    <?php if (($openTickets ?? 0) > 0): ?>
      <a href="?s=admin&amp;p=tickets">→ Answer tickets</a>
    <?php endif; ?>
    <?php if (($pendingGift ?? 0) > 0): ?>
      &nbsp; <a href="?s=admin&amp;p=giftcards">→ Review gift cards</a>
    <?php endif; ?>
  </p>
<?php endif; ?>
<?php if (($openAc ?? 0) > 0): ?>
  <p class="adm-note"><a href="?s=admin&amp;p=anticheat">Review Anti-Cheat evidence</a></p>
<?php endif; ?>

<h2 style="margin-top:18px">Server</h2>
<div class="adm-grid">
  <div class="adm-kpi"><b><?= $show($online15) ?></b><span>Online (15 min)</span></div>
  <div class="adm-kpi"><b><?= $show($online24) ?></b><span>Last 24 hours</span></div>
  <div class="adm-kpi"><b><?= $show($players) ?></b><span>Accounts</span></div>
  <div class="adm-kpi"><b><?= $show($guilds) ?></b><span>Guilds</span></div>
  <div class="adm-kpi"><b><?= $show($banned) ?></b><span>Banned</span></div>
  <div class="adm-kpi"><b><?= $show($admins) ?></b><span>Admins</span></div>
</div>
<p class="adm-note">
  "Accounts" excludes bots and banned accounts, exactly like the public landing
  page — so the two never disagree. Total rows in the table:
  <b><?= $show($allRows) ?></b>.
</p>

<?php
/* ⚠️ METİN D-114'TE GÜNCELLENDİ: localhost istisnası KALDIRILDI, artık tek ölçüt
   `players.perm`. Eski metin "bu paneli localhost istisnasıyla görüyorsunuz"
   diyordu — o yol kapandığı için yanlış bilgi olurdu.
   Sayı 0 ise mantıken buraya kimse gelemez (kendisi de admin olmalı); yine de
   savunma amaçlı duruyor: biri DB'den son admini düşürürse ekranda görünsün. */
if (($admins ?? 0) === 0):
?>
  <div class="msg" style="margin-top:10px">
    <b>No account is marked as admin.</b> Access is decided only by the
    <code>players.perm</code> column — there is no localhost or config bypass.
    If the last admin loses the flag, nobody can open this panel and the only way
    back is the command line:
    <code>php scratchpad/_grant_admin.php &lt;name|ID&gt;</code>
  </div>
<?php endif; ?>

<h2 style="margin-top:18px">Recent admin actions</h2>
<div class="panel">
  <?php if (!$recent): ?>
    <div class="empty">Nothing logged yet.</div>
  <?php else: ?>
    <div class="adm-scroll">
      <table class="adm-tbl">
        <thead><tr><th>When</th><th>Admin</th><th>Action</th><th>Target</th><th>Detail</th></tr></thead>
        <tbody>
        <?php foreach ($recent as $r): ?>
          <tr>
            <td class="hint"><?= e(date('Y-m-d H:i', (int) $r['created_at'])) ?></td>
            <td><?= e((string) $r['admin_name']) ?><div class="hint">#<?= (int) $r['admin_id'] ?></div></td>
            <td><b><?= e((string) $r['action']) ?></b></td>
            <td><?= (int) $r['target_id'] ?: '—' ?></td>
            <td class="hint"><?= e(mb_substr((string) ($r['detail'] ?? ''), 0, 90)) ?></td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table>
    </div>
    <p class="adm-note"><a href="?s=admin&amp;p=audit">→ Full audit log</a></p>
  <?php endif; ?>
</div>
