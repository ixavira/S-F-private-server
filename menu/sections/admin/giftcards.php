<?php
/**
 * menu/sections/admin/giftcards.php — REWARBLE ONAY KUYRUĞU (N-2)
 *
 * ⚠️ İŞ MANTIĞI BURADA DEĞİL: onay/red `sf/rewarble.php` içindeki
 *    `sf_rw_approve()` / `sf_rw_reject()`'tedir. Bu sayfa yalnız EKRANDIR.
 *    Sebep (D-101): mantar yükleme kodu TEK yerde kalsın — panel, CLI ve
 *    ileride bir API aynı fonksiyonu çağırsın, çift teslim mimari olarak
 *    imkânsız kalsın.
 *
 * `menu/sections/rwadmin.php` hâlâ duruyor (eski bağlantılar bozulmasın);
 * ikisi de aynı motoru çağırır, davranış birebir aynıdır.
 */

declare(strict_types=1);

require_once __DIR__ . '/../../../sf/rewarble.php';

/** @var PDO $db @var array $player @var string $csrf @var bool $adminPost
 *  @var string $adminMsg @var string $adminErr */

if ($adminPost) {
    $id   = (int) ($_POST['id'] ?? 0);
    $note = trim((string) ($_POST['note'] ?? ''));
    $act  = (string) ($_POST['act'] ?? '');

    if ($id <= 0) {
        $adminErr = 'Missing submission id.';
    } elseif ($act === 'approve' || $act === 'reject') {
        /* Kart değeri paketten büyükse fark ekstra mantar olarak verilir (md.24).
           Bu, oyun-içi itemshop bilgi kutusunda oyuncuya SÖZ VERİLEN davranış. */
        $bonus = max(0, (int) ($_POST['bonus'] ?? 0));

        $r = $act === 'approve'
            ? sf_rw_approve($db, $id, (int) $player['ID'], $note, $bonus)
            : sf_rw_reject($db, $id, (int) $player['ID'], $note);

        if ($r['ok']) {
            $adminMsg = '#' . $id . ' ' . $act . 'd — ' . (string) ($r['message'] ?? '');
            /* Denetim kaydı: mantar veren bir işlem, izsiz kalmamalı. */
            sf_admin_audit($db, $player, 'giftcard.' . $act, $id,
                ['note' => $note] + ($act === 'approve' ? ['bonus' => (int) ($r['bonus'] ?? 0)] : []));
        } else {
            $adminErr = '#' . $id . ': ' . (string) ($r['message'] ?? 'failed');
        }
    }
}

$filter = (string) ($_GET['f'] ?? 'pending');
if (!in_array($filter, ['pending', 'approved', 'rejected', 'all'], true)) {
    $filter = 'pending';
}
$rows    = sf_rw_list($db, $filter === 'all' ? '' : $filter, 200);
$pending = sf_rw_pending_count($db);
?>
<style>
.gc-code{font-family:Consolas,monospace;color:var(--gf-gold-bright);word-break:break-all;
  background:rgba(6,20,26,.85);border:1px solid rgba(200,160,70,.35);border-radius:4px;
  padding:3px 6px;display:inline-block}
</style>

<?php if ($adminMsg !== ''): ?><div class="msg"><?= e($adminMsg) ?></div><?php endif; ?>
<?php if ($adminErr !== ''): ?><div class="msg err"><?= e($adminErr) ?></div><?php endif; ?>

<h2>Gift card queue</h2>
<p class="hint">
  Verify each Rewarble code in the vendor's own system <b>before</b> approving.
  Game packages are credited immediately; source-files payments enter the buyer contact queue.
  Approval <b>cannot be undone here</b>.
  <?php if ($pending > 0): ?><br><b><?= (int) $pending ?></b> submission(s) waiting.<?php endif; ?>
</p>

<div class="adm-tabs" style="margin-bottom:10px">
  <?php foreach (['pending' => 'Pending', 'approved' => 'Approved', 'rejected' => 'Rejected', 'all' => 'All'] as $f => $lbl): ?>
    <a class="<?= $filter === $f ? 'on' : '' ?>" href="?s=admin&amp;p=giftcards&amp;f=<?= e($f) ?>"><?= e($lbl) ?></a>
  <?php endforeach; ?>
</div>

<div class="panel">
<?php if (!$rows): ?>
  <div class="empty">Nothing here.</div>
<?php else: ?>
  <div class="adm-scroll">
    <table class="adm-tbl">
      <thead><tr><th>#</th><th>Player</th><th>Code</th><th>Package</th><th>Status</th><th>Submitted</th><th>Action</th></tr></thead>
      <tbody>
      <?php foreach ($rows as $r): ?>
        <?php $isSourceGift = (int) $r['player_id'] === 0
            && (string) $r['article_identifier'] === 'source-files'
            && (int) ($r['order_id'] ?? 0) > 0; ?>
        <tr>
          <td><?= (int) $r['id'] ?></td>
          <td>
            <?php if ($isSourceGift): ?>
              <a href="?s=admin&amp;p=shop#source-files-buyers">Source buyer</a>
              <div class="hint">Order #<?= (int) $r['order_id'] ?><?php if (!empty($r['submit_ip'])): ?> · <?= e((string) $r['submit_ip']) ?><?php endif; ?></div>
            <?php else: ?>
            <a href="?s=admin&amp;p=players&amp;q=<?= (int) $r['player_id'] ?>&amp;id=<?= (int) $r['player_id'] ?>">
              <?= e((string) ($r['player_name'] ?? '?')) ?></a>
            <div class="hint">#<?= (int) $r['player_id'] ?><?php if (!empty($r['submit_ip'])): ?> · <?= e((string) $r['submit_ip']) ?><?php endif; ?></div>
            <?php endif; ?>
          </td>
          <?php /* ⚠️ TAM KOD yalnız yetkili ekranında — doğrulamak için şart.
                   Oyuncu tarafında ve oyun log'unda MASKELİ (D-101). */ ?>
          <td><span class="gc-code"><?= e((string) $r['code']) ?></span></td>
          <td>
            <?= $isSourceGift ? 'Source files' : (e(sf_admin_n((int) $r['mush'])) . ' 🍄') ?>
            <div class="hint"><?= e(number_format((float) $r['fiat_amount'], 2)) ?> <?= e((string) $r['fiat_currency']) ?>
              · <?= e((string) $r['article_identifier']) ?></div>
          </td>
          <td>
            <span class="badge <?= $r['status'] === 'pending' ? 'b-soon' : ($r['status'] === 'approved' ? 'b-on' : 'b-off') ?>">
              <?= e((string) $r['status']) ?></span>
            <?php if ((string) $r['admin_note'] !== ''): ?>
              <div class="hint"><?= e((string) $r['admin_note']) ?></div>
            <?php endif; ?>
          </td>
          <td class="hint" style="white-space:nowrap">
            <?= e(date('Y-m-d H:i', (int) $r['created_at'])) ?>
            <?php if ((int) $r['reviewed_at'] > 0): ?>
              <br>→ <?= e(date('Y-m-d H:i', (int) $r['reviewed_at'])) ?>
            <?php endif; ?>
          </td>
          <td>
            <?php if ((string) $r['status'] === 'pending'): ?>
              <form method="post" style="margin:0;display:flex;gap:6px;flex-wrap:wrap;align-items:center">
                <input type="hidden" name="t" value="<?= e($csrf) ?>">
                <input type="hidden" name="id" value="<?= (int) $r['id'] ?>">
                <input type="text" name="note" placeholder="note" maxlength="255"
                       style="flex:1 1 110px;min-width:90px;padding:5px;font-size:12px">
                <?php /* Kart paketten pahalıysa fark (md.24). Boş/0 = yalnız paket tutarı. */ ?>
                <?php if (!$isSourceGift): ?>
                  <input type="number" name="bonus" placeholder="+extra 🍄" min="0" step="1"
                         title="Extra mushrooms for the gift-card price difference. Leave empty for none."
                         style="flex:0 0 96px;padding:5px;font-size:12px">
                <?php else: ?>
                  <input type="hidden" name="bonus" value="0">
                <?php endif; ?>
                <?php /* ⚠️ Onay sorusu KALDI: mantar veren ve geri alinamayan bir islem.
                        (Admin "Open now" dugmesindeki dersi buraya tasima — orada
                        confirm() bloklayiciydi ve dugmeyi oldururdu; burada islem
                        gercekten yikici, sormak DOGRU.) Ekstra tutar da soruluyor. */ ?>
                <button class="btn" type="submit" name="act" value="approve"
                        onclick="<?php if ($isSourceGift): ?>return confirm('Approve source-files payment #<?= (int) $r['id'] ?>?');<?php else: ?>var b=parseInt(this.form.bonus.value||'0',10)||0;
                                 return confirm('Approve #<?= (int) $r['id'] ?> and grant '
                                   + (<?= (int) $r['mush'] ?> + b).toLocaleString()
                                   + ' mushrooms?' + (b > 0 ? ' (' + (<?= (int) $r['mush'] ?>).toLocaleString()
                                   + ' + ' + b.toLocaleString() + ' extra)' : '')
                                   + '\n\nThis cannot be undone here.');<?php endif; ?>">Approve</button>
                <button class="btn adm-danger" type="submit" name="act" value="reject">Reject</button>
              </form>
            <?php else: ?><span class="hint">—</span><?php endif; ?>
          </td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </div>
<?php endif; ?>
</div>
