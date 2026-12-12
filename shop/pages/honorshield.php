<?php
/**
 * shop/pages/honorshield.php — HONOR KALKANI (ROADMAP F-11)
 *
 * ★ SAYFA SÖZLEŞMESİ: `shop/index.php` bu dosyayı HTML'den ÖNCE require eder
 *   (POST mantığı orada çalışır), çıktıyı `sf_shop_render()` çağırarak alır.
 *   Doğrudan çıktı BASILMAZ (D-50 EK-3).
 *
 * ÇEKİRDEK BURADA DEĞİL: `sf/honor_shield.php`. Çekirdeğe tek bağlantı
 * `req.php` arena YENİLGİ dalında (honor kaybı atlanır).
 *
 * ⚠️ DÜRÜSTLÜK: kalkan yalnız KENDİ kaybını engeller; rakibin kazandığı honor
 *    korunur. Sayfa bunu kullanıcıya açıkça yazar.
 */

declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/sf/honor_shield.php';

/* ═══ POST — include zamanında, fonksiyonun DIŞINDA ═════════════════════ */

sf_honor_shield_ensure_schema($db);
$pid = (int) $player['ID'];

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && ($_POST['action'] ?? '') === 'buyshield') {
    $r = sf_honor_shield_purchase($db, $pid);
    $msg = $r['ok']
        ? ['type' => 'ok', 'text' => 'Honor shield active for ' . sf_honor_shield_hours() . ' more hours.']
        : ['type' => 'err', 'text' => $r['error']];

    $st = $db->prepare('SELECT mush, honor, honor_shield_until FROM players WHERE ID = :id');
    $st->execute([':id' => $pid]);
    if ($fresh = $st->fetch(PDO::FETCH_ASSOC)) {
        $player = array_merge($player, $fresh);
    }
}

/* ═══ Çıktı ═════════════════════════════════════════════════════════════ */
if (!function_exists('sf_shop_render')) {
function sf_shop_render(array $player, array $SHOP, ?array $msg): void
{
    $price  = sf_honor_shield_price();
    $hours  = sf_honor_shield_hours();
    $mush   = (int) ($player['mush'] ?? 0);
    $honor  = (int) ($player['honor'] ?? 0);
    $active = sf_honor_shield_active($player);
    ?>
    <div class="card">
      <h1>Honor Shield</h1>
      <div class="sub">Keep your honor when you lose in the arena</div>

      <?php if ($msg !== null): ?>
        <div class="msg <?= e($msg['type']) ?>" style="margin-top:12px"><?= e($msg['text']) ?></div>
      <?php endif; ?>

      <?php if (!sf_honor_shield_enabled()): ?>
        <div class="notice" style="margin-top:12px">The honor shield is currently disabled.</div>
      <?php else: ?>
        <div class="grid" style="margin-top:12px">
          <div class="item">
            <img class="ico" src="img/honor.png" alt="">
            <div class="t">Shield</div>
            <div class="p" style="color:<?= $active ? '#7bbf6a' : '#9fbecb' ?>">
              <?= $active ? 'Active' : 'Inactive' ?>
            </div>
            <div class="d"><?= e(sf_honor_shield_label($player)) ?></div>
          </div>
          <div class="item">
            <img class="ico" src="img/norank.png" alt="">
            <div class="t">Your honor</div>
            <div class="p"><?= nf($honor) ?></div>
            <div class="d">protected while active</div>
          </div>
          <div class="item">
            <img class="ico" src="img/mush.png" alt="">
            <div class="t">Price</div>
            <div class="p"><?= nf($price) ?> 🍄</div>
            <div class="d">you have <?= nf($mush) ?></div>
          </div>
        </div>
      <?php endif; ?>
    </div>

    <?php if (sf_honor_shield_enabled()): ?>
      <h2 style="margin-top:18px"><?= $active ? 'Extend' : 'Activate' ?></h2>
      <div class="card">
        <div class="d" style="text-align:center;padding:8px 0">
          <?php if ($active): ?>
            <b><?= e(sf_honor_shield_label($player)) ?></b> — buying again adds
            <?= (int) $hours ?> more hours on top.
          <?php else: ?>
            Losing an arena fight normally costs you honor. With the shield active,
            you keep it for <?= (int) $hours ?> hours.
          <?php endif; ?>
        </div>
        <?php if ($mush < $price): ?>
          <div class="d" style="text-align:center;padding:8px 0">
            You need <b><?= nf($price - $mush) ?></b> more mushrooms.
          </div>
        <?php else: ?>
          <form method="post" style="margin:0">
            <input type="hidden" name="action" value="buyshield">
            <div>
              <button type="submit">
                <?= $active ? 'Extend' : 'Activate' ?> for <?= nf($price) ?> mushrooms
                (<?= (int) $hours ?>h)
              </button>
            </div>
          </form>
        <?php endif; ?>
      </div>
    <?php endif; ?>

    <div class="d" style="margin-top:14px;line-height:1.6">
      The shield only protects <b>your</b> honor. Your opponent still receives the honor they
      earned from the win — the shield does not take anything away from other players.
      Winning still gives you honor as usual.
    </div>
    <?php
}
}
