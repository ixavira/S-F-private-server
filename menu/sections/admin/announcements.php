<?php
/**
 * menu/sections/admin/announcements.php — DUYURU PAYLASIMI
 *
 * Kullanici istegi (liste md.3): *"Webshoptaki Announcement kismina bir sey
 * paylasmak icin admin panelde paylasim yapma yeri yok."*
 *
 * Buradan yazilan duyuru ANINDA iki yerde gorunur:
 *   · web menu → Overview  (sabitlenmis/en yeni duyuru en ustte)
 *   · web menu → Events    ("Announcements" paneli — eskiden SABIT "yok" yaziyordu)
 *
 * ⚠️ CSRF jetonu ve `$adminPost` kabuktan (`menu/sections/admin.php`) gelir;
 *    burada tekrar dogrulanmaz, tek noktada yapiliyor.
 */

declare(strict_types=1);

require_once dirname(__DIR__, 3) . '/sf/announcements.php';

/** @var PDO $db @var array $player @var string $csrf @var bool $adminPost
 *  @var string $adminMsg @var string $adminErr */

$now   = time();
$adminId = (int) ($player['ID'] ?? 0);

/* Duzenleme kipi: `?e=<id>`. Kayit bulunamazsa sessizce yeni-duyuru formuna doner. */
$editId  = (int) ($_GET['e'] ?? 0);
$editRow = $editId > 0 ? sf_ann_get($db, $editId) : null;
if ($editRow === null) {
    $editId = 0;
}

/* ═══════════════════════════ ISLEMLER ═══════════════════════════ */
if ($adminPost) {
    $act = (string) ($_POST['act'] ?? '');
    $id  = (int) ($_POST['id'] ?? 0);

    if ($act === 'save') {
        $res = sf_ann_save($db, $id, [
            'title'     => $_POST['title']     ?? '',
            'body'      => $_POST['body']      ?? '',
            'kind'      => $_POST['kind']      ?? 'info',
            'pinned'    => $_POST['pinned']    ?? '',
            'published' => $_POST['published'] ?? '',
            'starts_at' => $_POST['starts_at'] ?? '',
            'ends_at'   => $_POST['ends_at']   ?? '',
        ], $adminId);

        if ($res['ok']) {
            sf_admin_audit($db, $player, $id > 0 ? 'announcement.update' : 'announcement.create',
                (int) $res['id'], ['title' => mb_substr((string) ($_POST['title'] ?? ''), 0, 120)]);
            $adminMsg = $id > 0 ? 'Announcement updated.' : 'Announcement published.';
            /* Kaydettikten sonra duzenleme kipinden CIK — aksi halde form eski
               satiri gostermeye devam eder ve yetkili "kaydolmadi mi?" diye tekrar basar. */
            $editId  = 0;
            $editRow = null;
        } else {
            $adminErr = (string) $res['error'];
            /* Hata: girilen metin KAYBOLMASIN, forma geri bas. */
            $editRow = [
                'id' => $id, 'title' => (string) ($_POST['title'] ?? ''),
                'body' => (string) ($_POST['body'] ?? ''), 'kind' => (string) ($_POST['kind'] ?? 'info'),
                'pinned' => !empty($_POST['pinned']) ? 1 : 0,
                'published' => !empty($_POST['published']) ? 1 : 0,
                'starts_at' => sf_ann_parse_time((string) ($_POST['starts_at'] ?? '')),
                'ends_at'   => sf_ann_parse_time((string) ($_POST['ends_at'] ?? '')),
            ];
            $editId = $id;
        }
    } elseif ($act === 'toggle') {
        $new = sf_ann_toggle($db, $id);
        if ($new === null) {
            $adminErr = 'Announcement not found.';
        } else {
            sf_admin_audit($db, $player, 'announcement.toggle', $id, ['published' => $new]);
            $adminMsg = $new === 1 ? 'Announcement is now visible to players.'
                                   : 'Announcement hidden — players no longer see it.';
        }
    } elseif ($act === 'delete') {
        if (sf_ann_delete($db, $id)) {
            sf_admin_audit($db, $player, 'announcement.delete', $id);
            $adminMsg = 'Announcement deleted.';
            if ($editId === $id) { $editId = 0; $editRow = null; }
        } else {
            $adminErr = 'Announcement not found — nothing was deleted.';
        }
    }
}

$rows  = sf_ann_all($db, 50);
$kinds = sf_ann_kinds();
$live  = 0;
foreach ($rows as $r) { if (sf_ann_state($r, $now) === 'live') { $live++; } }

/* Form varsayilanlari: duzenlemede kaydin kendisi, yeni duyuruda yayinda+sabitsiz. */
$f = $editRow ?? ['id' => 0, 'title' => '', 'body' => '', 'kind' => 'info',
                  'pinned' => 0, 'published' => 1, 'starts_at' => 0, 'ends_at' => 0];

$stateBadge = static function (string $s): string {
    $map = ['live'      => ['b-on',   'visible'],
            'draft'     => ['b-off',  'hidden'],
            'scheduled' => ['b-soon', 'scheduled'],
            'expired'   => ['b-off',  'expired']];
    [$cls, $txt] = $map[$s] ?? ['b-off', $s];
    return '<span class="badge ' . $cls . '">' . $txt . '</span>';
};
?>

<?php if ($adminMsg !== ''): ?><div class="msg"><?= e($adminMsg) ?></div><?php endif; ?>
<?php if ($adminErr !== ''): ?><div class="msg err"><?= e($adminErr) ?></div><?php endif; ?>

<div class="adm-grid">
  <div class="adm-kpi"><b><?= sf_admin_n(count($rows)) ?></b><span>Total</span></div>
  <div class="adm-kpi <?= $live > 0 ? '' : 'warn' ?>"><b><?= sf_admin_n($live) ?></b><span>Visible now</span></div>
  <div class="adm-kpi"><b><?= e(date('H:i', $now)) ?></b><span>Server time</span></div>
</div>

<h2><?= $editId > 0 ? 'Edit announcement' : 'New announcement' ?></h2>
<div class="panel">
  <form method="post">
    <input type="hidden" name="t" value="<?= e($csrf) ?>">
    <input type="hidden" name="id" value="<?= (int) $f['id'] ?>">

    <div class="adm-form">
      <div style="grid-column:span 2">
        <label>Title <span style="text-transform:none;opacity:.7">(optional)</span></label>
        <input type="text" name="title" maxlength="120" value="<?= e((string) $f['title']) ?>"
               placeholder="e.g. Hellevator opens on Friday">
      </div>
      <div>
        <label>Type</label>
        <select name="kind">
          <?php foreach ($kinds as $k => [$kLabel, $kColor]): ?>
            <option value="<?= e($k) ?>" <?= (string) $f['kind'] === $k ? 'selected' : '' ?>><?= e($kLabel) ?></option>
          <?php endforeach; ?>
        </select>
      </div>
    </div>

    <div style="margin-top:9px">
      <label style="display:block;font-size:10.5px;color:#8bb3c4;text-transform:uppercase;
                    letter-spacing:.5px;margin-bottom:3px">Text</label>
      <textarea name="body" rows="5" maxlength="4000" style="width:100%;padding:7px;font-size:12.5px"
                placeholder="What do you want to tell the players?"><?= e((string) $f['body']) ?></textarea>
    </div>

    <div class="adm-form" style="margin-top:9px">
      <div>
        <label>Show from <span style="text-transform:none;opacity:.7">(empty = now)</span></label>
        <input type="datetime-local" name="starts_at" value="<?= e(sf_ann_input_time((int) $f['starts_at'])) ?>">
      </div>
      <div>
        <label>Show until <span style="text-transform:none;opacity:.7">(empty = forever)</span></label>
        <input type="datetime-local" name="ends_at" value="<?= e(sf_ann_input_time((int) $f['ends_at'])) ?>">
      </div>
      <div>
        <label>Options</label>
        <div style="display:flex;gap:14px;align-items:center;padding-top:5px;font-size:12.5px">
          <label style="display:flex;gap:5px;align-items:center;text-transform:none;
                        font-size:12.5px;color:#c2d6e0;margin:0">
            <input type="checkbox" name="published" value="1" style="width:auto"
                   <?= (int) $f['published'] === 1 ? 'checked' : '' ?>> visible
          </label>
          <label style="display:flex;gap:5px;align-items:center;text-transform:none;
                        font-size:12.5px;color:#c2d6e0;margin:0">
            <input type="checkbox" name="pinned" value="1" style="width:auto"
                   <?= (int) $f['pinned'] === 1 ? 'checked' : '' ?>> pin to top
          </label>
        </div>
      </div>
      <div>
        <button class="btn" type="submit" name="act" value="save">
          <?= $editId > 0 ? 'Save changes' : 'Publish' ?>
        </button>
      </div>
    </div>
  </form>

  <?php if ($editId > 0): ?>
    <p class="adm-note"><a href="?s=admin&amp;p=announcements">Cancel editing and start a new one</a></p>
  <?php endif; ?>

  <p class="adm-note">
    Plain text only &mdash; line breaks are kept, HTML is not. Announcements appear on the
    <b>Overview</b> and <b>Events</b> pages for every player, right away.
    Unchecking <b>visible</b> keeps the text here as a draft without showing it.
  </p>
</div>

<h2 style="margin-top:18px">Published announcements</h2>
<div class="panel">
  <?php if (!$rows): ?>
    <div class="empty">Nothing posted yet.</div>
  <?php else: ?>
    <div class="adm-scroll">
      <table class="adm-tbl">
        <thead><tr>
          <th>State</th><th>Type</th><th>Announcement</th><th>Window</th><th>Actions</th>
        </tr></thead>
        <tbody>
        <?php foreach ($rows as $r):
            $st = sf_ann_state($r, $now);
            $kn = $kinds[(string) $r['kind']][0] ?? (string) $r['kind'];
        ?>
          <tr>
            <td>
              <?= $stateBadge($st) ?>
              <?php if ((int) $r['pinned'] === 1): ?><div class="hint">pinned</div><?php endif; ?>
            </td>
            <td class="hint"><?= e($kn) ?></td>
            <td>
              <?php if ((string) $r['title'] !== ''): ?>
                <b><?= e((string) $r['title']) ?></b><br>
              <?php endif; ?>
              <span class="hint"><?= e(mb_substr((string) $r['body'], 0, 140)) ?><?php
                  if (mb_strlen((string) $r['body']) > 140) echo '…'; ?></span>
            </td>
            <td class="hint">
              <?= (int) $r['starts_at'] > 0 ? e(date('Y-m-d H:i', (int) $r['starts_at'])) : 'immediately' ?>
              &rarr;
              <?= (int) $r['ends_at'] > 0 ? e(date('Y-m-d H:i', (int) $r['ends_at'])) : 'no end' ?>
              <div>posted <?= e(date('Y-m-d H:i', (int) $r['created_at'])) ?></div>
            </td>
            <td>
              <div style="display:flex;flex-wrap:wrap;gap:5px">
                <a class="btn" href="?s=admin&amp;p=announcements&amp;e=<?= (int) $r['id'] ?>">Edit</a>
                <form method="post" style="display:inline">
                  <input type="hidden" name="t" value="<?= e($csrf) ?>">
                  <input type="hidden" name="id" value="<?= (int) $r['id'] ?>">
                  <button class="btn" type="submit" name="act" value="toggle">
                    <?= (int) $r['published'] === 1 ? 'Hide' : 'Show' ?>
                  </button>
                </form>
                <form method="post" style="display:inline">
                  <input type="hidden" name="t" value="<?= e($csrf) ?>">
                  <input type="hidden" name="id" value="<?= (int) $r['id'] ?>">
                  <button class="btn adm-danger" type="submit" name="act" value="delete">Delete</button>
                </form>
              </div>
            </td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table>
    </div>
  <?php endif; ?>
  <p class="adm-note">
    <b>scheduled</b> = start time is in the future &middot; <b>expired</b> = end time has passed.
    Both are marked <i>visible</i> but players do not see them yet / any more &mdash; this is the
    usual reason an announcement seems to be missing.
  </p>
</div>
