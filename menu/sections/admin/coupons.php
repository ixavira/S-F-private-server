<?php
/**
 * menu/sections/admin/coupons.php — KUPON YONETIMI
 *
 * Kullanici istegi 2026-08-16: itemshop'taki "Coupon einlosen / Cash Coupon"
 * dugmesi calissin; admin panelden kupon uretilebilsin (w4.png).
 *
 * ⚠️ MANTIK BURADA DEGIL: `sf/coupon.php`. Bu dosya yalniz EKRAN.
 *    Kullanim atomik, kapasite kontrolu odul motorundan (`sf/rewards.php`).
 *
 * ⚠️ CSRF jetonu ve `$adminPost` kabuktan (`menu/sections/admin.php`) gelir —
 *    diger admin sayfalariyla ayni sozlesme.
 */

declare(strict_types=1);

require_once dirname(__DIR__, 3) . '/sf/coupon.php';

/** @var PDO $db @var array $player @var string $csrf @var bool $adminPost
 *  @var string $adminMsg @var string $adminErr */

$adminId = (int) ($player['ID'] ?? 0);
sf_coupon_schema($db);

/* ═══════════════════════════ ISLEMLER ═══════════════════════════ */
if ($adminPost) {
    $act = (string) ($_POST['act'] ?? '');
    $id  = (int) ($_POST['id'] ?? 0);

    if ($act === 'create') {
        /* Odul alanlari `r[<tur>]` — tur listesi `sf/rewards.php`'den geliyor,
           burada SABIT LISTE YOK ki yeni bir tur eklenince ekran kendiliginden alsin. */
        $reward = [];
        foreach (sf_coupon_types() as $t => $_) {
            $reward[$t] = (int) ($_POST['r'][$t] ?? 0);
        }
        $expRaw = trim((string) ($_POST['expires_at'] ?? ''));
        $expAt  = $expRaw !== '' ? (int) strtotime($expRaw) : 0;

        $res = sf_coupon_create($db, [
            'code'       => (string) ($_POST['code'] ?? ''),
            'reward'     => $reward,
            'max_uses'   => (int) ($_POST['max_uses'] ?? 1),
            'expires_at' => $expAt,
            'note'       => (string) ($_POST['note'] ?? ''),
        ], $adminId);

        if ($res['ok']) {
            sf_admin_audit($db, $player, 'coupon.create', (int) $res['id'],
                ['code' => (string) $res['code'], 'reward' => sf_reward_summary($reward),
                 'max_uses' => (int) ($_POST['max_uses'] ?? 1)]);
            $adminMsg = 'Coupon created: ' . $res['code'];
        } else {
            $adminErr = $res['error'];
        }

    } elseif ($act === 'delete') {
        $c   = null;
        foreach (sf_coupon_list($db, 500) as $row) {
            if ((int) $row['id'] === $id) { $c = $row; break; }
        }
        $res = sf_coupon_delete($db, $id);
        if ($res['ok']) {
            sf_admin_audit($db, $player, 'coupon.delete', $id,
                ['code' => (string) ($c['code'] ?? ''), 'used' => (int) ($c['used'] ?? 0)]);
            $adminMsg = 'Coupon deleted.';
        } else {
            $adminErr = $res['error'];
        }
    }
}

$coupons = sf_coupon_list($db, 200);
$e = static fn($v): string => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
$now = time();
?>

<div class="gf-panel">
  <h2>Create coupon</h2>
  <p class="muted">
    Players redeem these in the item shop via <b>Cash Coupon</b>. Leave the code empty
    to generate one automatically. A player can redeem the same coupon only once.
  </p>

  <form method="post">
    <input type="hidden" name="t" value="<?= $e($csrf) ?>">
    <input type="hidden" name="act" value="create">

    <div class="grid">
      <label>Code <span class="muted">(empty = generate)</span>
        <input type="text" name="code" maxlength="32" placeholder="auto">
      </label>
      <label>Total redemptions
        <input type="number" name="max_uses" value="1" min="1" step="1">
      </label>
      <label>Expires <span class="muted">(empty = never)</span>
        <input type="datetime-local" name="expires_at">
      </label>
      <label>Note <span class="muted">(admin only)</span>
        <input type="text" name="note" maxlength="160" placeholder="e.g. Discord event">
      </label>
    </div>

    <h3>Reward</h3>
    <div class="grid">
      <?php foreach (sf_coupon_types() as $t => $label): ?>
        <label><?= $e($label) ?>
          <input type="number" name="r[<?= $e($t) ?>]" value="0" min="0" step="1">
        </label>
      <?php endforeach; ?>
    </div>
    <p class="muted">
      Gold is entered as gold (the engine stores silver internally). Wood and stone go
      to the hidden depot and need a fortress. Random legendary gems/items are
      <b>not</b> offered here on purpose — a coupon should give exactly what it
      promises, and the client shows these counters directly.
    </p>

    <button type="submit" class="gf-btn">Create coupon</button>
  </form>
</div>

<div class="gf-panel">
  <h2>Existing coupons</h2>
  <?php if (!$coupons): ?>
    <div class="empty">No coupons yet.</div>
  <?php else: ?>
  <table class="gf-table">
    <thead>
      <tr>
        <th>Code</th><th>Reward</th><th class="num">Used</th>
        <th>Expires</th><th>Note</th><th></th>
      </tr>
    </thead>
    <tbody>
    <?php foreach ($coupons as $c): ?>
      <?php
        $reward  = (array) json_decode((string) $c['reward_json'], true);
        $expired = ((int) $c['expires_at'] !== 0 && (int) $c['expires_at'] <= $now);
        $full    = ((int) $c['used'] >= (int) $c['max_uses']);
      ?>
      <tr<?= ($expired || $full) ? ' class="is-down"' : '' ?>>
        <td><code><?= $e($c['code']) ?></code></td>
        <td><?= $e(sf_reward_summary($reward)) ?></td>
        <td class="num"><?= (int) $c['used'] ?> / <?= (int) $c['max_uses'] ?></td>
        <td><?= (int) $c['expires_at'] === 0 ? '<span class="muted">never</span>'
                 : $e(date('Y-m-d H:i', (int) $c['expires_at'])) . ($expired ? ' <b>(expired)</b>' : '') ?></td>
        <td><?= $e($c['note']) ?></td>
        <td>
          <form method="post" onsubmit="return confirm('Delete this coupon?');">
            <input type="hidden" name="t" value="<?= $e($csrf) ?>">
            <input type="hidden" name="act" value="delete">
            <input type="hidden" name="id" value="<?= (int) $c['id'] ?>">
            <button type="submit" class="gf-btn">Delete</button>
          </form>
        </td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  <?php endif; ?>
</div>
