<?php
/**
 * menu/sections/admin/giveaways.php — GIVEAWAY YONETIMI (liste md.22)
 *
 * Kullanici: *"Admin panelden giveaway olusturuldugunda orada olacak, isteyen
 * playerlar katilabilecek; ucretsiz ve mushroom ile katilinabilir sekilde
 * ayarlanabilecek… Ortak bir havuz veya tek kisi veya belli sayida kisinin
 * kazanacagi sekilde ayarlanabilir."*
 *
 * ⚠️ MANTIK BURADA DEGIL: `sf/giveaway.php`. Bu dosya yalniz EKRAN.
 *    Cekilis tek sefer calisir, katilim atomik, odul cuzdana yazilir.
 *
 * ⚠️ CSRF jetonu ve `$adminPost` kabuktan (`menu/sections/admin.php`) gelir.
 */

declare(strict_types=1);

require_once dirname(__DIR__, 3) . '/sf/giveaway.php';

/** @var PDO $db @var array $player @var string $csrf @var bool $adminPost
 *  @var string $adminMsg @var string $adminErr */

$adminId = (int) ($player['ID'] ?? 0);
sf_gw_schema($db);

/* ═══════════════════════════ ISLEMLER ═══════════════════════════ */
if ($adminPost) {
    $act = (string) ($_POST['act'] ?? '');
    $id  = (int) ($_POST['id'] ?? 0);

    if ($act === 'create') {
        /* Odul alanlari `r[<tur>]` olarak geliyor — tur listesi sf/rewards.php'de,
           burada SABIT LISTE YOK ki yeni bir tur eklenince ekran kendiliginden alsin. */
        $reward = [];
        foreach (sf_reward_types() as $t => $_) {
            $reward[$t] = (int) ($_POST['r'][$t] ?? 0);
        }
        /* Tarih `datetime-local` alanindan: "2026-08-15T18:00". Sunucunun kendi
           saat diliminde yorumlaniyor (settings.php `$timezone`). */
        $endsRaw = trim((string) ($_POST['ends_at'] ?? ''));
        $endsAt  = $endsRaw !== '' ? (int) strtotime($endsRaw) : 0;

        $res = sf_gw_create($db, [
            'title'       => $_POST['title'] ?? '',
            'description' => $_POST['description'] ?? '',
            'entry_cost'  => (int) ($_POST['entry_cost'] ?? 0),
            'mode'        => (string) ($_POST['mode'] ?? 'single'),
            'winners'     => (int) ($_POST['winners'] ?? 1),
            'reward'      => $reward,
            'ends_at'     => $endsAt,
        ], $adminId);

        if ($res['ok']) {
            sf_admin_audit($db, $player, 'giveaway.create', $res['id'],
                ['title' => (string) ($_POST['title'] ?? ''), 'reward' => sf_reward_summary($reward)]);
            $adminMsg = 'Giveaway created and is now live.';
        } else {
            $adminErr = $res['error'];
        }

    } elseif ($act === 'draw') {
        $res = sf_gw_draw($db, $id);
        if ($res['ok']) {
            sf_admin_audit($db, $player, 'giveaway.draw', $id, ['winners' => $res['winners']]);
            $adminMsg = $res['error'] !== ''
                ? $res['error']
                : (count($res['winners']) . ' winner(s) drawn — rewards are in their wallets.');
        } else {
            $adminErr = $res['error'];
        }

    } elseif ($act === 'cancel') {
        $res = sf_gw_cancel($db, $id);
        if ($res['ok']) {
            sf_admin_audit($db, $player, 'giveaway.cancel', $id, ['refunded' => $res['refunded'] ?? 0]);
            $adminMsg = 'Cancelled. ' . (int) ($res['refunded'] ?? 0) . ' entry fee(s) refunded.';
        } else {
            $adminErr = $res['error'];
        }
    }
}

$list = sf_gw_list($db);
?>

<h2>Create a giveaway</h2>
<div class="panel">
  <form method="post">
    <input type="hidden" name="t" value="<?= e($csrf) ?>">
    <input type="hidden" name="act" value="create">

    <div class="adm-form">
      <div style="grid-column:1/-1">
        <label>Title</label>
        <input type="text" name="title" maxlength="120" placeholder="Weekend mushroom drop" required>
      </div>
      <div style="grid-column:1/-1">
        <label>Description <span style="text-transform:none;opacity:.7">(shown to players)</span></label>
        <input type="text" name="description" maxlength="500" placeholder="Thanks for playing — good luck!">
      </div>
      <div>
        <label>Entry cost <span style="text-transform:none;opacity:.7">(mushrooms, 0 = free)</span></label>
        <input type="number" name="entry_cost" min="0" value="0">
      </div>
      <div>
        <label>Mode</label>
        <select name="mode">
          <?php foreach (SF_GW_MODES as $k => $lbl): ?>
            <option value="<?= e($k) ?>"><?= e($lbl) ?></option>
          <?php endforeach; ?>
        </select>
      </div>
      <div>
        <label>Winners <span style="text-transform:none;opacity:.7">(ignored for "one winner")</span></label>
        <input type="number" name="winners" min="1" value="1">
      </div>
      <div>
        <label>Ends at</label>
        <input type="datetime-local" name="ends_at" required>
      </div>
    </div>

    <h3 style="margin:14px 0 6px;font-size:13px;color:#8bb3c4;text-transform:uppercase;letter-spacing:.6px">
      Reward — fill in what you want to give
    </h3>
    <div class="adm-form">
      <?php foreach (sf_reward_types() as $t => $lbl): ?>
        <div>
          <label><?= e($lbl) ?></label>
          <input type="number" name="r[<?= e($t) ?>]" min="0" value="0">
        </div>
      <?php endforeach; ?>
    </div>

    <div style="margin-top:12px"><button class="btn" type="submit">Create giveaway</button></div>
  </form>

  <p class="adm-note">
    <b>One winner takes all</b> — a single player gets the whole reward.<br>
    <b>Several winners, each gets the full prize</b> — every winner receives the amounts above,
    so the total you pay out is <b>winners × reward</b>.<br>
    <b>Several winners share one prize</b> — the amounts above are split between them
    (the remainder goes to the first winner). If fewer people join than there are winner slots,
    the prize is split between the actual winners instead.
    <br><br>
    Rewards land in the player's <b>reward wallet</b> and are delivered only when they claim —
    that way nothing is lost if their storage or inventory is full. Gold is in <b>gold</b>
    (not silver), wood and stone go through the Secret Storage, and pet food is
    <b>that many of each colour</b>. Legendary gems and items each need a free inventory slot.
  </p>
</div>

<h2 style="margin-top:18px">Giveaways</h2>
<div class="panel">
  <?php if (!$list): ?>
    <div class="empty">No giveaways yet.</div>
  <?php else: ?>
    <div class="adm-scroll">
      <table class="adm-tbl">
        <tr>
          <th>#</th><th>Title</th><th>Entry</th><th>Mode</th>
          <th>Entries</th><th>Reward</th><th>Ends</th><th>Status</th><th></th>
        </tr>
        <?php foreach ($list as $g): ?>
          <?php
            $reward = (array) json_decode((string) $g['reward_json'], true);
            $status = (string) $g['status'];
            $win    = (int) $g['winners'];
          ?>
          <tr>
            <td><?= (int) $g['id'] ?></td>
            <td><?= e((string) $g['title']) ?></td>
            <td><?= (int) $g['entry_cost'] > 0 ? nf((int) $g['entry_cost']) . ' 🍄' : 'free' ?></td>
            <td><?= e((string) $g['mode']) ?><?= $g['mode'] !== 'single' ? ' × ' . $win : '' ?></td>
            <td><?= nf(sf_gw_entry_count($db, (int) $g['id'])) ?></td>
            <td style="max-width:280px"><?= e(sf_reward_summary($reward)) ?></td>
            <td><?= e(date('Y-m-d H:i', (int) $g['ends_at'])) ?></td>
            <td>
              <?php if ($status === 'open'): ?><span class="badge b-on">open</span>
              <?php elseif ($status === 'drawn'): ?><span class="badge b-soon">drawn</span>
              <?php else: ?><span class="badge b-off"><?= e($status) ?></span><?php endif; ?>
            </td>
            <td>
              <?php if ($status === 'open'): ?>
                <form method="post" style="display:inline">
                  <input type="hidden" name="t" value="<?= e($csrf) ?>">
                  <input type="hidden" name="act" value="draw">
                  <input type="hidden" name="id" value="<?= (int) $g['id'] ?>">
                  <button class="btn" type="submit">Draw now</button>
                </form>
                <form method="post" style="display:inline"
                      onsubmit="return confirm('Cancel this giveaway? Entry fees will be refunded.')">
                  <input type="hidden" name="t" value="<?= e($csrf) ?>">
                  <input type="hidden" name="act" value="cancel">
                  <input type="hidden" name="id" value="<?= (int) $g['id'] ?>">
                  <button class="btn adm-danger" type="submit">Cancel</button>
                </form>
              <?php elseif ($status === 'drawn'): ?>
                <?php
                  $w = $db->prepare('SELECT COUNT(*) FROM sf_giveaway_wins WHERE giveaway_id = :g');
                  $w->execute([':g' => (int) $g['id']]);
                  $c = $db->prepare('SELECT COUNT(*) FROM sf_giveaway_wins WHERE giveaway_id = :g AND claimed_at > 0');
                  $c->execute([':g' => (int) $g['id']]);
                ?>
                <span class="hint"><?= (int) $c->fetchColumn() ?> / <?= (int) $w->fetchColumn() ?> claimed</span>
              <?php endif; ?>
            </td>
          </tr>
        <?php endforeach; ?>
      </table>
    </div>
  <?php endif; ?>

  <p class="adm-note">
    A giveaway is drawn <b>automatically</b> when its end date passes — "Draw now" only pulls
    that forward. Drawing twice is impossible: the second attempt does nothing.
    Cancelling refunds every entry fee.
    <br>Every action here is written to the audit log.
  </p>
</div>
