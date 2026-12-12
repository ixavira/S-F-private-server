<?php
/**
 * shop/pages/namechange.php — İSİM DEĞİŞTİRME JETONU (ROADMAP F-6)
 *
 * ★ SAYFA SÖZLEŞMESİ: `shop/index.php` bu dosyayı HTML'den ÖNCE require eder,
 *   çıktıyı `sf_shop_render()` çağırarak alır (D-50 EK-3).
 *
 * ⚠️ OYUNDA BÖYLE BİR ÖZELLİK YOK — kullanıcı notu: *"oyunda isim değiştirme
 *    normalde yok zaten, biz ekliyoruz."* Bu yüzden taklit edilecek bir oyun
 *    mekaniği de yok; kurallar burada TANIMLANIYOR ve şemayla uyumlu tutuluyor.
 *
 * ★ KURALLAR (hepsi sunucu tarafında zorunlu):
 *   · uzunluk: config `min_len`..`max_len`; üst sınır `players.name` char(26) ile AYNI
 *     — daha uzun kabul edilirse MySQL sessizce KESER ve oyuncu istemediği bir isme düşer
 *   · izinli karakterler: harf, rakam, boşluk, `_`, `-`, `.` (kontrol/görünmez karakter yok)
 *   · benzersizlik: büyük/küçük harf duyarsız; kendi ismi hariç
 *   · `AUTO BOT` ön eki YASAK — arena dolgu botları bu adla ayrılıyor (landing sıralamaları
 *     ve bot mantığı bu ön eke bakıyor), oyuncu bot gibi görünmemeli
 *
 * ⚠️ `renew = 1`: oyuncu oyundayken isim tazelensin.
 */

declare(strict_types=1);

/* ═══ POST — include zamanında, fonksiyonun DIŞINDA ═════════════════════ */

$pid = (int) $player['ID'];

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && ($_POST['action'] ?? '') === 'changename') {
    $conf   = $SHOP['namechange'];
    $price  = (int) $conf['price_mush'];
    $minLen = (int) $conf['min_len'];
    $maxLen = (int) $conf['max_len'];

    /* Görünmez/kontrol karakterlerini at, kenar boşluklarını kırp. */
    $new = trim(preg_replace('/[\x00-\x1F\x7F]/u', '', (string) ($_POST['newname'] ?? '')));
    $len = mb_strlen($new, 'UTF-8');

    if ($len < $minLen || $len > $maxLen) {
        $msg = ['type' => 'err', 'text' => 'Name must be between ' . $minLen . ' and ' . $maxLen . ' characters.'];
    } elseif (!preg_match('/^[\p{L}\p{N} ._-]+$/u', $new)) {
        $msg = ['type' => 'err', 'text' => 'Only letters, numbers, spaces and . _ - are allowed.'];
    } elseif (stripos($new, 'AUTO BOT') === 0) {
        $msg = ['type' => 'err', 'text' => 'This name prefix is reserved.'];
    } elseif (mb_strtolower($new, 'UTF-8') === mb_strtolower((string) $player['name'], 'UTF-8')) {
        $msg = ['type' => 'err', 'text' => 'That is already your name.'];
    } elseif ((int) $player['mush'] < $price) {
        $msg = ['type' => 'err', 'text' => 'You need ' . nf($price - (int) $player['mush']) . ' more mushrooms.'];
    } else {
        /* Benzersizlik — büyük/küçük harf duyarsız, kendisi hariç. */
        $q = $db->prepare('SELECT ID FROM players WHERE LOWER(name) = LOWER(:n) AND ID <> :id LIMIT 1');
        $q->execute([':n' => $new, ':id' => $pid]);

        if ($q->fetchColumn()) {
            $msg = ['type' => 'err', 'text' => 'That name is already taken.'];
        } else {
            /* Mantar koşulu UPDATE'in İÇİNDE → çift tıklamada iki kez ücret alınmaz.
               Yarış koşulunda iki oyuncu aynı ismi alırsa UNIQUE indeks yoksa ikisi de
               geçebilir; bu yüzden yazımdan sonra tekrar doğrulanır. */
            $st = $db->prepare('UPDATE players SET mush = mush - :p, name = :n, renew = 1
                                WHERE ID = :id AND mush >= :p2');
            $st->execute([':p' => $price, ':p2' => $price, ':n' => $new, ':id' => $pid]);

            if ($st->rowCount() === 1) {
                $msg = ['type' => 'ok', 'text' => 'Your name is now "' . $new . '".'];
                $player['mush'] = (int) $player['mush'] - $price;
                $player['name'] = $new;
            } else {
                $msg = ['type' => 'err', 'text' => 'Purchase failed, please try again.'];
            }
        }
    }
}

/* ═══ Çıktı ═════════════════════════════════════════════════════════════ */
if (!function_exists('sf_shop_render')) {
function sf_shop_render(array $player, array $SHOP, ?array $msg): void
{
    $conf   = $SHOP['namechange'];
    $price  = (int) $conf['price_mush'];
    $minLen = (int) $conf['min_len'];
    $maxLen = (int) $conf['max_len'];
    $mush   = (int) ($player['mush'] ?? 0);
    ?>
    <div class="card">
      <h1>Change Name</h1>
      <div class="sub">Pick a new character name</div>

      <?php if ($msg !== null): ?>
        <div class="msg <?= e($msg['type']) ?>" style="margin-top:12px"><?= e($msg['text']) ?></div>
      <?php endif; ?>

      <div class="grid" style="margin-top:12px">
        <div class="item">
          <img class="ico" src="img/norank.png" alt="">
          <div class="t">Current name</div>
          <div class="p" style="font-size:13px"><?= e((string) $player['name']) ?></div>
          <div class="d">visible to everyone</div>
        </div>
        <div class="item">
          <img class="ico" src="img/mush.png" alt="">
          <div class="t">Price</div>
          <div class="p"><?= nf($price) ?> 🍄</div>
          <div class="d">you have <?= nf($mush) ?></div>
        </div>
      </div>
    </div>

    <h2 style="margin-top:18px">New name</h2>
    <div class="card">
      <?php if ($mush < $price): ?>
        <div class="d" style="text-align:center;padding:8px 0">
          You need <b><?= nf($price - $mush) ?></b> more mushrooms.
        </div>
      <?php else: ?>
        <form method="post" style="margin:0;display:flex;gap:8px;flex-wrap:wrap;align-items:center">
          <input type="hidden" name="action" value="changename">
          <input type="text" name="newname" required
                 minlength="<?= $minLen ?>" maxlength="<?= $maxLen ?>"
                 placeholder="<?= $minLen ?>–<?= $maxLen ?> characters"
                 style="flex:1 1 200px;padding:8px;font-size:13px">
          <button type="submit" style="flex:0 0 auto;width:auto;padding:8px 18px">
            Change for <?= nf($price) ?> 🍄
          </button>
        </form>
      <?php endif; ?>
    </div>

    <div class="d" style="margin-top:14px;line-height:1.6">
      Letters, numbers, spaces and <b>. _ -</b> are allowed, <?= $minLen ?>–<?= $maxLen ?> characters.
      Names are unique — if someone already uses it, pick another one.
      Your old name is released immediately and can be taken by someone else.
    </div>
    <?php
}
}
