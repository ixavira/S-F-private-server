<?php
/**
 * shop/pages/mount.php — DRAGON BİNEĞİ (ROADMAP F-5)
 *
 * ★ SAYFA SÖZLEŞMESİ: `shop/index.php` bu dosyayı HTML'den ÖNCE require eder
 *   (POST mantığı orada çalışır), çıktıyı `sf_shop_render()` çağırarak alır (D-50 EK-3).
 *
 * ★ MEKANİK — req.php:4793-4803'ten BİREBİR alındı, uydurma yok:
 *     if ($mount === $mountId && $mount_time > $now) $mount_time += $seconds;
 *     else { $mount = $mountId; $mount_time = $now + $seconds; }
 *   Yani AYNI binekse süre UZATILIR; FARKLI/süresi geçmiş binekse DEĞİŞTİRİLİR.
 *   Bu ayrım önemli: daha iyi bir binek alan oyuncu kalan süresini kaybetmemeli,
 *   ama farklı binek alınca da iki binek aynı anda aktif olamaz (tek kolon).
 *
 * ★ Aktiflik şartı: `mount_time > now && mount > 0` (sf/account.php:949).
 *   Hız çarpanı `[0.9, 0.8, 0.7, 0.5][mount-1]` → DRAGON (4) görev süresini YARIYA indirir.
 *
 * ⚠️ `renew = 1`: oyuncu oyundayken binek ve görev süreleri tazelensin.
 */

declare(strict_types=1);

/* ═══ POST — include zamanında, fonksiyonun DIŞINDA ═════════════════════ */

$pid = (int) $player['ID'];

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && ($_POST['action'] ?? '') === 'buymount') {
    $packId = (int) ($_POST['pack'] ?? 0);
    $conf   = $SHOP['mount'];
    $pack   = $conf['packs'][$packId] ?? null;

    if ($pack === null) {
        $msg = ['type' => 'err', 'text' => 'Unknown pack.'];
    } elseif ((int) $player['mush'] < (int) $pack['price']) {
        $msg = ['type' => 'err', 'text' => 'You need ' . nf((int) $pack['price'] - (int) $player['mush']) . ' more mushrooms.'];
    } else {
        $price   = (int) $pack['price'];
        $seconds = (int) $pack['weeks'] * 604800;
        $mountId = (int) $conf['id'];
        $now     = time();

        $cur     = (int) ($player['mount'] ?? 0);
        $curTime = (int) ($player['mount_time'] ?? 0);

        /* req.php ile AYNI kural: aynı binek + hâlâ geçerli → uzat, yoksa baştan başlat. */
        $newTime = ($cur === $mountId && $curTime > $now) ? $curTime + $seconds : $now + $seconds;

        /* Mantar koşulu UPDATE'in İÇİNDE → çift tıklamada iki kez ücret alınmaz. */
        $st = $db->prepare('UPDATE players SET mush = mush - :p, mount = :m, mount_time = :t, renew = 1
                            WHERE ID = :id AND mush >= :p2');
        $st->execute([':p' => $price, ':p2' => $price, ':m' => $mountId, ':t' => $newTime, ':id' => $pid]);

        if ($st->rowCount() === 1) {
            $msg = ['type' => 'ok', 'text' => 'Dragon mount active for ' . (int) $pack['weeks']
                . ' more week' . ((int) $pack['weeks'] === 1 ? '' : 's') . '.'];
            $player['mush']       = (int) $player['mush'] - $price;
            $player['mount']      = $mountId;
            $player['mount_time'] = $newTime;
        } else {
            $msg = ['type' => 'err', 'text' => 'Purchase failed, please try again.'];
        }
    }
}

/* ═══ Çıktı ═════════════════════════════════════════════════════════════ */
if (!function_exists('sf_shop_render')) {
function sf_shop_render(array $player, array $SHOP, ?array $msg): void
{
    $conf    = $SHOP['mount'];
    $mountId = (int) $conf['id'];
    $now     = time();
    $cur     = (int) ($player['mount'] ?? 0);
    $curTime = (int) ($player['mount_time'] ?? 0);
    $mush    = (int) ($player['mush'] ?? 0);

    $active    = $curTime > $now && $cur > 0;
    $isDragon  = $active && $cur === $mountId;
    $daysLeft  = $active ? (int) ceil(($curTime - $now) / 86400) : 0;
    /* sf/account.php:952 ile aynı dizi — görev süresi çarpanı */
    $speedTxt  = $active ? (int) round((1 - [0.9, 0.8, 0.7, 0.5][$cur - 1]) * 100) . '% faster' : '—';
    ?>
    <div class="card">
      <h1>Dragon Mount</h1>
      <div class="sub">Halves your quest times</div>

      <?php if ($msg !== null): ?>
        <div class="msg <?= e($msg['type']) ?>" style="margin-top:12px"><?= e($msg['text']) ?></div>
      <?php endif; ?>

      <div class="grid" style="margin-top:12px">
        <div class="item">
          <img class="ico" src="img/mount_dragon.png" alt="">
          <div class="t">Your mount</div>
          <div class="p" style="color:<?= $isDragon ? '#7bbf6a' : '#9fbecb' ?>">
            <?= $isDragon ? 'Dragon' : ($active ? 'Mount ' . $cur : 'None') ?>
          </div>
          <div class="d"><?= $active ? nf($daysLeft) . ' day' . ($daysLeft === 1 ? '' : 's') . ' left' : 'no mount active' ?></div>
        </div>
        <div class="item">
          <img class="ico" src="img/hourglass.png" alt="">
          <div class="t">Quest speed</div>
          <div class="p"><?= e($speedTxt) ?></div>
          <div class="d"><?= $isDragon ? 'dragon bonus' : 'buy to speed up' ?></div>
        </div>
        <div class="item">
          <img class="ico" src="img/mush.png" alt="">
          <div class="t">Your mushrooms</div>
          <div class="p"><?= nf($mush) ?></div>
          <div class="d">used to buy time</div>
        </div>
      </div>
    </div>

    <h2 style="margin-top:18px"><?= $isDragon ? 'Extend' : 'Buy' ?></h2>
    <div class="card">
      <div class="d" style="text-align:center;padding:4px 0 10px">
        <?php if ($isDragon): ?>
          Buying more time <b>adds</b> to the days you already have.
        <?php elseif ($active): ?>
          You currently ride another mount. Buying the dragon <b>replaces</b> it —
          the remaining time of the old mount is lost.
        <?php else: ?>
          The dragon is the fastest mount: quests take <b>half</b> the time.
        <?php endif; ?>
      </div>
      <?php foreach ($conf['packs'] as $id => $pack):
            $price = (int) $pack['price'];
            $weeks = (int) $pack['weeks']; ?>
        <form method="post" style="margin:0 0 10px">
          <input type="hidden" name="action" value="buymount">
          <input type="hidden" name="pack" value="<?= (int) $id ?>">
          <div>
            <button type="submit" <?= $mush >= $price ? '' : 'disabled' ?>>
              <?php if ($mush >= $price): ?>
                <?= $weeks ?> week<?= $weeks === 1 ? '' : 's' ?> — <?= nf($price) ?> mushrooms
              <?php else: ?>
                <?= $weeks ?> week<?= $weeks === 1 ? '' : 's' ?> — need <?= nf($price - $mush) ?> more mushrooms
              <?php endif; ?>
            </button>
          </div>
        </form>
      <?php endforeach; ?>
    </div>

    <div class="d" style="margin-top:14px;line-height:1.6">
      Mounts shorten every quest. The dragon is the strongest one — it cuts quest times in half
      for as long as it is active. Only one mount can be active at a time.
    </div>
    <?php
}
}
