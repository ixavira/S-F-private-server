<?php
/**
 * menu/sections/admin/tickets.php — DESTEK TALEBİ KUYRUĞU (N-2)
 *
 * ★ NEDEN ÖNCELİKLİ: `menu/sections/tickets.php` oyuncunun talep açmasını
 *   sağlıyordu ama yetkilinin CEVAP VEREBİLECEĞİ HİÇBİR EKRAN YOKTU. Yani
 *   oyuncular boşluğa yazıyordu — açılan talep kimseye ulaşmıyordu.
 *   Bu sayfa o boşluğu kapatır.
 *
 * Şema ZATEN vardı (itemshop altyapısından): `shop_tickets` +
 * `shop_ticket_messages` (`is_admin` bayrağı dahil). Yeni tablo uydurulmadı.
 */

declare(strict_types=1);

/** @var PDO $db @var array $player @var string $csrf @var bool $adminPost
 *  @var string $adminMsg @var string $adminErr */

const SF_ADM_TICKET_REPLY_MAX = 4000;

$openId = (int) ($_GET['id'] ?? ($_POST['id'] ?? 0));
$filter = (string) ($_GET['f'] ?? 'open');
if (!in_array($filter, ['open', 'closed', 'all'], true)) {
    $filter = 'open';
}

/* ═══════════════════════════ İŞLEMLER ═══════════════════════════ */
if ($adminPost && $openId > 0) {
    $act = (string) ($_POST['act'] ?? '');

    $st = $db->prepare('SELECT * FROM shop_tickets WHERE id = :id LIMIT 1');
    $st->execute([':id' => $openId]);
    $tk = $st->fetch(PDO::FETCH_ASSOC);

    if (!$tk) {
        $adminErr = 'Ticket not found.';
    } elseif ($act === 'reply') {
        $body = trim((string) ($_POST['body'] ?? ''));
        if ($body === '') {
            $adminErr = 'The reply cannot be empty.';
        } elseif (mb_strlen($body) > SF_ADM_TICKET_REPLY_MAX) {
            $adminErr = 'Reply is too long (max ' . SF_ADM_TICKET_REPLY_MAX . ' characters).';
        } else {
            try {
                $db->beginTransaction();
                /* `is_admin = 1` → oyuncu ekranında yetkili cevabı olarak ayrışır. */
                $db->prepare('INSERT INTO shop_ticket_messages (ticket_id, sender_id, is_admin, message)
                              VALUES (:t,:s,1,:m)')
                   ->execute([':t' => $openId, ':s' => (int) $player['ID'], ':m' => $body]);
                /* Cevap verilince talep AÇIK kalır (oyuncu okuyup devam edebilsin);
                   kapatma ayrı ve bilinçli bir eylemdir. `updated_at` tazelenir ki
                   kuyruk sıralaması doğru olsun. */
                $db->prepare('UPDATE shop_tickets SET updated_at = NOW() WHERE id = :id')
                   ->execute([':id' => $openId]);
                $db->commit();
                sf_admin_audit($db, $player, 'ticket.reply', $openId,
                    ['player' => (int) $tk['player_id'], 'len' => mb_strlen($body)]);
                $adminMsg = 'Reply sent.';
            } catch (Throwable $e) {
                if ($db->inTransaction()) { $db->rollBack(); }
                $adminErr = 'Could not send the reply.';
                sf_log_game_event('admin.ticket_reply_failed', ['id' => $openId, 'message' => $e->getMessage()]);
            }
        }
    } elseif ($act === 'close' || $act === 'reopen') {
        $to = $act === 'close' ? 'closed' : 'open';
        $db->prepare('UPDATE shop_tickets SET status = :s, updated_at = NOW() WHERE id = :id')
           ->execute([':s' => $to, ':id' => $openId]);
        sf_admin_audit($db, $player, 'ticket.' . $act, $openId, ['player' => (int) $tk['player_id']]);
        $adminMsg = $act === 'close' ? 'Ticket closed.' : 'Ticket reopened.';
    }
}

/* ═══════════════════════════ VERİ ═══════════════════════════ */
$rows = [];
try {
    $sql = 'SELECT t.*, p.name AS player_name,
                   (SELECT COUNT(*) FROM shop_ticket_messages m WHERE m.ticket_id = t.id) AS msgs,
                   (SELECT MAX(m2.is_admin) FROM shop_ticket_messages m2
                     WHERE m2.ticket_id = t.id
                       AND m2.created_at = (SELECT MAX(m3.created_at) FROM shop_ticket_messages m3
                                             WHERE m3.ticket_id = t.id)) AS last_is_admin
              FROM shop_tickets t
         LEFT JOIN players p ON p.ID = t.player_id';
    $args = [];
    if ($filter !== 'all') {
        $sql .= ' WHERE t.status = :st';
        $args[':st'] = $filter;
    }
    $sql .= ' ORDER BY t.updated_at DESC, t.id DESC LIMIT 100';
    $st = $db->prepare($sql);
    $st->execute($args);
    $rows = $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
} catch (Throwable $e) {
    $adminErr = $adminErr ?: 'Could not load tickets.';
}

$thread = [];
$openTk = null;
if ($openId > 0) {
    try {
        $st = $db->prepare('SELECT t.*, p.name AS player_name FROM shop_tickets t
                            LEFT JOIN players p ON p.ID = t.player_id WHERE t.id = :id LIMIT 1');
        $st->execute([':id' => $openId]);
        $openTk = $st->fetch(PDO::FETCH_ASSOC) ?: null;

        $st = $db->prepare('SELECT m.*, p.name AS sender_name FROM shop_ticket_messages m
                            LEFT JOIN players p ON p.ID = m.sender_id
                            WHERE m.ticket_id = :id ORDER BY m.id ASC');
        $st->execute([':id' => $openId]);
        $thread = $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
    } catch (Throwable $e) { /* boş kalır */ }
}
?>
<style>
.tk-msg{padding:10px 12px;border-radius:8px;margin-bottom:8px;
  background:linear-gradient(180deg,rgba(20,65,79,.4),rgba(10,34,43,.5));
  border:1px solid rgba(120,165,185,.22)}
.tk-msg.adm{border-color:rgba(232,196,106,.45);
  background:linear-gradient(180deg,rgba(45,60,40,.35),rgba(20,34,24,.5))}
.tk-msg .who{font-size:11px;text-transform:uppercase;letter-spacing:.5px;
  color:#8bb3c4;margin-bottom:5px}
.tk-msg.adm .who{color:var(--gf-gold-bright)}
.tk-msg .body{font-size:13px;line-height:1.55;white-space:pre-wrap;word-break:break-word}
</style>

<?php if ($adminMsg !== ''): ?><div class="msg"><?= e($adminMsg) ?></div><?php endif; ?>
<?php if ($adminErr !== ''): ?><div class="msg err"><?= e($adminErr) ?></div><?php endif; ?>

<div class="adm-tabs" style="margin-bottom:10px">
  <?php foreach (['open' => 'Open', 'closed' => 'Closed', 'all' => 'All'] as $f => $lbl): ?>
    <a class="<?= $filter === $f ? 'on' : '' ?>" href="?s=admin&amp;p=tickets&amp;f=<?= e($f) ?>"><?= e($lbl) ?></a>
  <?php endforeach; ?>
</div>

<div class="panel">
<?php if (!$rows): ?>
  <div class="empty">No tickets here.</div>
<?php else: ?>
  <div class="adm-scroll">
    <table class="adm-tbl">
      <thead><tr><th>#</th><th>Player</th><th>Subject</th><th>Msgs</th><th>Status</th><th>Updated</th><th></th></tr></thead>
      <tbody>
      <?php foreach ($rows as $r): ?>
        <tr>
          <td><?= (int) $r['id'] ?></td>
          <td><?= e((string) ($r['player_name'] ?? '?')) ?><div class="hint">#<?= (int) $r['player_id'] ?></div></td>
          <td><?= e((string) $r['subject']) ?></td>
          <td><?= (int) $r['msgs'] ?></td>
          <td>
            <span class="badge <?= $r['status'] === 'open' ? 'b-on' : 'b-off' ?>"><?= e((string) $r['status']) ?></span>
            <?php /* Son mesaj oyuncudan geldiyse SIRA BİZDE — kuyrukta öne çıksın. */ ?>
            <?php if ($r['status'] === 'open' && (int) $r['last_is_admin'] === 0): ?>
              <div class="hint" style="color:var(--gf-gold-bright)">waiting for reply</div>
            <?php endif; ?>
          </td>
          <td class="hint"><?= e((string) $r['updated_at']) ?></td>
          <td><a class="btn" href="?s=admin&amp;p=tickets&amp;f=<?= e($filter) ?>&amp;id=<?= (int) $r['id'] ?>">Open</a></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </div>
<?php endif; ?>
</div>

<?php if ($openTk !== null): ?>
  <h2 style="margin-top:18px">
    #<?= (int) $openTk['id'] ?> · <?= e((string) $openTk['subject']) ?>
  </h2>
  <p class="hint">
    From <b><?= e((string) ($openTk['player_name'] ?? '?')) ?></b>
    (#<?= (int) $openTk['player_id'] ?>) ·
    opened <?= e((string) $openTk['created_at']) ?> ·
    <a href="?s=admin&amp;p=players&amp;q=<?= (int) $openTk['player_id'] ?>&amp;id=<?= (int) $openTk['player_id'] ?>">open player</a>
  </p>

  <div class="panel">
    <?php if (!$thread): ?>
      <div class="empty">No messages.</div>
    <?php else: ?>
      <?php foreach ($thread as $m): ?>
        <div class="tk-msg<?= (int) $m['is_admin'] === 1 ? ' adm' : '' ?>">
          <div class="who">
            <?= (int) $m['is_admin'] === 1 ? 'Support' : e((string) ($m['sender_name'] ?? 'Player')) ?>
            · <?= e((string) $m['created_at']) ?>
          </div>
          <div class="body"><?= e((string) $m['message']) ?></div>
        </div>
      <?php endforeach; ?>
    <?php endif; ?>
  </div>

  <h2 style="margin-top:16px">Reply</h2>
  <form method="post" class="panel">
    <input type="hidden" name="t" value="<?= e($csrf) ?>">
    <input type="hidden" name="id" value="<?= (int) $openTk['id'] ?>">
    <textarea name="body" rows="5" maxlength="<?= SF_ADM_TICKET_REPLY_MAX ?>"
              placeholder="Your answer to the player…" style="width:100%;padding:9px;font-size:13px"></textarea>
    <div class="btnrow" style="margin-top:10px;flex-wrap:wrap;gap:8px">
      <button class="btn" type="submit" name="act" value="reply">Send reply</button>
      <?php if ($openTk['status'] === 'open'): ?>
        <button class="btn adm-danger" type="submit" name="act" value="close">Close ticket</button>
      <?php else: ?>
        <button class="btn" type="submit" name="act" value="reopen">Reopen</button>
      <?php endif; ?>
    </div>
    <p class="adm-note">
      Your reply is marked as <b>Support</b> in the player's ticket view.
      Replying does <b>not</b> close the ticket — closing is a separate, deliberate action.
    </p>
  </form>
<?php endif; ?>
