<?php
/**
 * shop/pages/wheel.php — WHEEL OF FORTUNE: günlük çevirme hakkını geri al (ROADMAP F-7)
 *
 * ★ SAYFA SÖZLEŞMESİ: `shop/index.php` bu dosyayı HTML'den ÖNCE require eder
 *   (POST mantığı orada çalışır), çıktıyı `sf_shop_render()` çağırarak alır.
 *   Doğrudan çıktı BASILMAZ — basılırsa içerik belgenin başına düşer (D-50 EK-3).
 *
 * ★ MEKANİK (req.php / sf/account.php'den doğrulandı, tahmin YOK):
 *   · çevirme      → `wheelcounts + 1`, `newwheel = strtotime('tomorrow')`  (req.php:9170)
 *   · 40 tavanı    → `wheelcounts >= 40` ise çevirme reddedilir             (req.php:9153)
 *   · günlük sıfır → `newwheel <= now && wheelcounts != 0` olunca sayaç ve
 *                    newwheel KENDİLİĞİNDEN sıfırlanır         (sf/account.php:4295-4299)
 *   · gün içi ücret→ 10 luckycoin, yoksa 1 mantar               (req.php:9157-9167)
 *
 * ⚠️ `newwheel`e DOKUNMUYORUZ. Sıfırlansaydı getWheelData tam sıfırlama yapar ve
 *    gün içi çevirmeler de BEDAVA olurdu — satılan şey bu değil. Yalnız `wheelcounts`
 *    sıfırlanır: oyuncu tükenen 40'lık hakkını geri alır, çevirme ücreti aynı kalır.
 *
 * ⚠️ `renew = 1`: oyuncu oyundayken çark sayacı tazelensin.
 */

declare(strict_types=1);

/* ═══ POST — include zamanında, fonksiyonun DIŞINDA ═════════════════════ */

$pid  = (int) $player['ID'];
$conf = $SHOP['wheel'];

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && ($_POST['action'] ?? '') === 'resetwheel') {
    $price = (int) $conf['price_mush'];
    $used  = (int) ($player['wheelcounts'] ?? 0);

    if ($used <= 0) {
        $msg = ['type' => 'err', 'text' => 'Your spins are already available — nothing to restore.'];
    } elseif ((int) $player['mush'] < $price) {
        $msg = ['type' => 'err', 'text' => 'You need ' . nf($price - (int) $player['mush']) . ' more mushrooms.'];
    } else {
        /* Tek ATOMİK ifade: mantar yeterliyse VE gerçekten harcanmış çevirme varsa öde.
           Çift tıklamada ikinci istek 0 satır etkiler → iki kez ücret alınmaz. */
        $st = $db->prepare('UPDATE players
                SET mush = mush - :p, wheelcounts = 0, renew = 1
                WHERE ID = :id AND mush >= :p2 AND wheelcounts > 0');
        $st->execute([':p' => $price, ':p2' => $price, ':id' => $pid]);

        if ($st->rowCount() === 1) {
            $msg = ['type' => 'ok', 'text' => 'Your daily spins are available again.'];
            $player['mush']        = (int) $player['mush'] - $price;
            $player['wheelcounts'] = 0;
        } else {
            $msg = ['type' => 'err', 'text' => 'Purchase failed, please try again.'];
        }
    }
}

/* ═══ Çıktı ═════════════════════════════════════════════════════════════ */
if (!function_exists('sf_shop_render')) {
function sf_shop_render(array $player, array $SHOP, ?array $msg): void
{
    $conf     = $SHOP['wheel'];
    $price    = (int) $conf['price_mush'];
    $maxSpins = (int) $conf['max_spins'];
    $used     = (int) ($player['wheelcounts'] ?? 0);
    $left     = max(0, $maxSpins - $used);
    $mush     = (int) ($player['mush'] ?? 0);
    $blocked  = $used >= $maxSpins;
    $canBuy   = $used > 0 && $mush >= $price;
    ?>
    <div class="card">
      <h1>Wheel of Fortune</h1>
      <div class="sub">Restore your daily spins</div>

      <?php if ($msg !== null): ?>
        <div class="msg <?= e($msg['type']) ?>" style="margin-top:12px"><?= e($msg['text']) ?></div>
      <?php endif; ?>

      <div class="grid" style="margin-top:12px">
        <div class="item">
          <img class="ico" src="img/sf_icon-gluecksrad.png" alt="">
          <div class="t">Spins left today</div>
          <div class="p" style="color:<?= $blocked ? '#d98f8f' : 'var(--gf-gold-bright)' ?>">
            <?= nf($left) ?> / <?= nf($maxSpins) ?>
          </div>
          <div class="d"><?= $blocked ? 'wheel is blocked' : nf($used) . ' used' ?></div>
        </div>
        <div class="item">
          <img class="ico" src="img/sf_icon_luckycoins.png" alt="">
          <div class="t">Spin cost</div>
          <div class="p">10 or 1 🍄</div>
          <div class="d">lucky coins first</div>
        </div>
        <div class="item">
          <img class="ico" src="img/mush.png" alt="">
          <div class="t">Restore price</div>
          <div class="p"><?= nf($price) ?> 🍄</div>
          <div class="d">you have <?= nf($mush) ?></div>
        </div>
      </div>
    </div>

    <h2 style="margin-top:18px">Restore spins</h2>
    <div class="card">
      <?php if ($used <= 0): ?>
        <div class="d" style="text-align:center;padding:8px 0">
          All <b><?= nf($maxSpins) ?></b> spins are already available — nothing to restore.
        </div>
      <?php elseif ($mush < $price): ?>
        <div class="d" style="text-align:center;padding:8px 0">
          You need <b><?= nf($price - $mush) ?></b> more mushrooms.
        </div>
      <?php else: ?>
        <form method="post" style="margin:0">
          <input type="hidden" name="action" value="resetwheel">
          <div><button type="submit">Restore <?= nf($maxSpins) ?> spins for <?= nf($price) ?> mushrooms</button></div>
        </form>
      <?php endif; ?>
    </div>

    <div class="d" style="margin-top:14px;line-height:1.6">
      The wheel allows <b><?= nf($maxSpins) ?></b> spins per day and resets by itself at midnight.
      This restores the counter so you can keep spinning today — it does <b>not</b> make spins free:
      each spin still costs 10 lucky coins, or 1 mushroom when you have none.
    </div>
    <?php
}
}
