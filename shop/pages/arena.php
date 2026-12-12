<?php
/**
 * shop/pages/arena.php — ARENA BEKLEME SIFIRLAMA (ROADMAP F-9)
 *
 * ★ SAYFA SÖZLEŞMESİ: `shop/index.php` bu dosyayı HTML'den ÖNCE require eder,
 *   çıktıyı `sf_shop_render()` çağırarak alır (D-50 EK-3).
 *
 * ★ MEKANİK — koddan doğrulandı:
 *   · dövüş sonrası `arena_time = CURRTIME + 600`  (req.php:8985)
 *   · bekleme dolmadan yeni dövüş reddedilir       (req.php:8978)
 *   · client'a `playerSave[460]` ile gider          (sf/account.php:912)
 *   ⇒ Sıfırlama = `arena_time`'ı geçmişe çekmek. `renew = 1` şart, yoksa oyun
 *     eski bekleme değerini göstermeye devam eder.
 *
 * ⚠️ Yalnız GERÇEKTEN beklemedeyken satılır (`arena_time > now`). Aksi hâlde
 *    oyuncudan hiçbir şey karşılığı mantar alınmış olurdu.
 */

declare(strict_types=1);

/* ═══ POST — include zamanında, fonksiyonun DIŞINDA ═════════════════════ */

$pid = (int) $player['ID'];

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && ($_POST['action'] ?? '') === 'resetarena') {
    $price = (int) $SHOP['arena']['price_mush'];
    $now   = time();

    if ((int) ($player['arena_time'] ?? 0) <= $now) {
        $msg = ['type' => 'err', 'text' => 'You can already fight — nothing to reset.'];
    } elseif ((int) $player['mush'] < $price) {
        $msg = ['type' => 'err', 'text' => 'You need ' . nf($price - (int) $player['mush']) . ' more mushrooms.'];
    } else {
        /* Tek ATOMİK ifade: mantar VE "gerçekten beklemede" koşulu UPDATE'in içinde
           → çift tıklamada ikinci istek 0 satır etkiler, iki kez ücret alınmaz. */
        $st = $db->prepare('UPDATE players SET mush = mush - :p, arena_time = 0, renew = 1
                            WHERE ID = :id AND mush >= :p2 AND arena_time > :now');
        $st->execute([':p' => $price, ':p2' => $price, ':id' => $pid, ':now' => $now]);

        if ($st->rowCount() === 1) {
            $msg = ['type' => 'ok', 'text' => 'Arena cooldown cleared — you can fight again.'];
            $player['mush']       = (int) $player['mush'] - $price;
            $player['arena_time'] = 0;
        } else {
            $msg = ['type' => 'err', 'text' => 'Purchase failed, please try again.'];
        }
    }
}

/* ═══ Çıktı ═════════════════════════════════════════════════════════════ */
if (!function_exists('sf_shop_render')) {
function sf_shop_render(array $player, array $SHOP, ?array $msg): void
{
    $price   = (int) $SHOP['arena']['price_mush'];
    $now     = time();
    $until   = (int) ($player['arena_time'] ?? 0);
    $waiting = $until > $now;
    $left    = $waiting ? $until - $now : 0;
    $mush    = (int) ($player['mush'] ?? 0);
    $leftTxt = $waiting
        ? ((int) floor($left / 60)) . 'm ' . ($left % 60) . 's'
        : 'ready';
    ?>
    <div class="card">
      <h1>Arena</h1>
      <div class="sub">Skip the wait between fights</div>

      <?php if ($msg !== null): ?>
        <div class="msg <?= e($msg['type']) ?>" style="margin-top:12px"><?= e($msg['text']) ?></div>
      <?php endif; ?>

      <div class="grid" style="margin-top:12px">
        <div class="item">
          <img class="ico" src="img/arena.png" alt="">
          <div class="t">Next fight</div>
          <div class="p" style="color:<?= $waiting ? '#d98f8f' : '#7bbf6a' ?>"><?= e($leftTxt) ?></div>
          <div class="d"><?= $waiting ? 'on cooldown' : 'no wait' ?></div>
        </div>
        <div class="item">
          <img class="ico" src="img/honor.png" alt="">
          <div class="t">Your honor</div>
          <div class="p"><?= nf((int) ($player['honor'] ?? 0)) ?></div>
          <div class="d">won in the arena</div>
        </div>
        <div class="item">
          <img class="ico" src="img/mush.png" alt="">
          <div class="t">Reset price</div>
          <div class="p"><?= nf($price) ?> 🍄</div>
          <div class="d">you have <?= nf($mush) ?></div>
        </div>
      </div>
    </div>

    <h2 style="margin-top:18px">Clear cooldown</h2>
    <div class="card">
      <?php if (!$waiting): ?>
        <div class="d" style="text-align:center;padding:8px 0">
          You can fight right now — there is nothing to reset.
        </div>
      <?php elseif ($mush < $price): ?>
        <div class="d" style="text-align:center;padding:8px 0">
          You need <b><?= nf($price - $mush) ?></b> more mushrooms.
        </div>
      <?php else: ?>
        <form method="post" style="margin:0">
          <input type="hidden" name="action" value="resetarena">
          <div><button type="submit">Fight now for <?= nf($price) ?> mushrooms</button></div>
        </form>
      <?php endif; ?>
    </div>

    <div class="d" style="margin-top:14px;line-height:1.6">
      After each arena fight you normally wait 10 minutes. This clears that wait once,
      so you can attack again immediately. It does not change how much honor you win or lose.
    </div>
    <?php
}
}
