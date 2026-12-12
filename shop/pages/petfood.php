<?php
/**
 * shop/pages/petfood.php — PET YEMİ PAKETLERİ (ROADMAP F-4)
 *
 * ★ SAYFA SÖZLEŞMESİ: `shop/index.php` bu dosyayı HTML'den ÖNCE require eder
 *   (POST mantığı orada çalışır), çıktıyı `sf_shop_render()` çağırarak alır.
 *   Doğrudan çıktı BASILMAZ (D-50 EK-3).
 *
 * ★ MEKANİK — sıfırdan uydurulmadı: oyunun takvim ödülü zaten pet yemi veriyor
 *   (`req.php:3588` `grant_kind => 'pet_food'`, `grant_field` = `$fruitMap[...]`).
 *   Kolonlar: `food_black` `food_orange` `food_green` `food_red` `food_blue` (int).
 *   Burada aynı kolonlar artırılıyor — yeni mekanik YOK.
 *
 * ★ KARMA PAKET: havuzda TEK pet ikonu var; D-48 ikon kuralı gereği 5 element için
 *   ikon uydurmuyoruz. Paket her elemente `amount` kadar ekler (toplam amount × 5).
 *
 * ⚠️ `renew = 1`: oyuncu oyundayken yem sayaçları tazelensin.
 */

declare(strict_types=1);

/* Pet yemi kolonları — req.php:3574-3580'deki $fruitMap ile AYNI sıra/isimler.
   `const` yerine `define()`: sayfa birden çok kez include edilebiliyor (harness),
   `defined()` koruması olmadan "already defined" uyarısı çıkıyor — toiletkey.php'deki
   SF_TOILET_KEY_* ile aynı kalıp. */
defined('SF_PETFOOD_COLS')
    || define('SF_PETFOOD_COLS', ['food_black', 'food_orange', 'food_green', 'food_red', 'food_blue']);

/* ═══ POST — include zamanında, fonksiyonun DIŞINDA ═════════════════════ */

$pid = (int) $player['ID'];

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && ($_POST['action'] ?? '') === 'buypetfood') {
    $id  = (int) ($_POST['pack'] ?? 0);
    $cfg = $SHOP['petfood'][$id] ?? null;

    if ($cfg === null) {
        $msg = ['type' => 'err', 'text' => 'Unknown pack.'];
    } elseif ((int) $player['mush'] < (int) $cfg['price']) {
        $msg = ['type' => 'err', 'text' => 'You need ' . nf((int) $cfg['price'] - (int) $player['mush']) . ' more mushrooms.'];
    } else {
        $price = (int) $cfg['price'];
        $amt   = (int) $cfg['amount'];

        /* Tek ATOMİK ifade: mantar koşulu UPDATE'in İÇİNDE → çift tıklamada
           ikinci istek 0 satır etkiler, iki kez ücret alınmaz. */
        $sets = implode(', ', array_map(fn($c) => "`$c` = `$c` + :a", SF_PETFOOD_COLS));
        $st = $db->prepare("UPDATE players SET mush = mush - :p, $sets, renew = 1
                            WHERE ID = :id AND mush >= :p2");
        $st->execute([':p' => $price, ':p2' => $price, ':a' => $amt, ':id' => $pid]);

        if ($st->rowCount() === 1) {
            $msg = ['type' => 'ok', 'text' => '+' . nf($amt) . ' of each pet food added.'];
            $player['mush'] = (int) $player['mush'] - $price;
            foreach (SF_PETFOOD_COLS as $c) {
                $player[$c] = (int) ($player[$c] ?? 0) + $amt;
            }
        } else {
            $msg = ['type' => 'err', 'text' => 'Purchase failed, please try again.'];
        }
    }
}

/* ═══ Çıktı ═════════════════════════════════════════════════════════════ */
if (!function_exists('sf_shop_render')) {
function sf_shop_render(array $player, array $SHOP, ?array $msg): void
{
    $mush = (int) ($player['mush'] ?? 0);
    /* Element etiketleri — kolon adından türetiliyor, uydurma isim yok. */
    $labels = ['food_black' => 'Black', 'food_orange' => 'Orange', 'food_green' => 'Green',
               'food_red' => 'Red', 'food_blue' => 'Blue'];
    $total = 0;
    foreach (SF_PETFOOD_COLS as $c) {
        $total += (int) ($player[$c] ?? 0);
    }
    ?>
    <div class="card">
      <h1>Pet Food</h1>
      <div class="sub">Fruit for every pet element</div>

      <?php if ($msg !== null): ?>
        <div class="msg <?= e($msg['type']) ?>" style="margin-top:12px"><?= e($msg['text']) ?></div>
      <?php endif; ?>

      <div class="grid" style="margin-top:12px">
        <div class="item">
          <img class="ico" src="img/currency/food.gif" alt="">
          <div class="t">Food in stock</div>
          <div class="p"><?= nf($total) ?></div>
          <div class="d">across all elements</div>
        </div>
        <div class="item">
          <img class="ico" src="img/mush.png" alt="">
          <div class="t">Your mushrooms</div>
          <div class="p"><?= nf($mush) ?></div>
          <div class="d">used to buy packs</div>
        </div>
      </div>

      <h2 style="margin-top:18px">Per element</h2>
      <div class="grid" style="margin-top:10px">
        <?php foreach (SF_PETFOOD_COLS as $c): ?>
          <div class="item">
            <img class="ico" src="img/currency/food.gif" alt="">
            <div class="t"><?= e($labels[$c]) ?></div>
            <div class="p"><?= nf((int) ($player[$c] ?? 0)) ?></div>
            <div class="d">in stock</div>
          </div>
        <?php endforeach; ?>
      </div>
    </div>

    <h2 style="margin-top:18px">Packs</h2>
    <div class="card">
      <div class="d" style="text-align:center;padding:4px 0 10px">
        Every pack adds the same amount to <b>all five</b> elements.
      </div>
      <?php foreach ($SHOP['petfood'] as $id => $cfg):
            $price = (int) $cfg['price'];
            $amt   = (int) $cfg['amount']; ?>
        <form method="post" style="margin:0 0 10px">
          <input type="hidden" name="action" value="buypetfood">
          <input type="hidden" name="pack" value="<?= (int) $id ?>">
          <div>
            <button type="submit" <?= $mush >= $price ? '' : 'disabled' ?>>
              <?php if ($mush >= $price): ?>
                <?= nf($amt) ?> of each (<?= nf($amt * 5) ?> total) — <?= nf($price) ?> mushrooms
              <?php else: ?>
                <?= nf($amt) ?> of each — need <?= nf($price - $mush) ?> more mushrooms
              <?php endif; ?>
            </button>
          </div>
        </form>
      <?php endforeach; ?>
    </div>

    <div class="d" style="margin-top:14px;line-height:1.6">
      Pet food is used in the pet habitat to level up your pets. Each element has its own
      fruit, so packs fill all five at once — no need to pick.
    </div>
    <?php
}
}
