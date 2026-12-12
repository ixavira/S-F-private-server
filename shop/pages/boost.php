<?php
/**
 * shop/pages/boost.php — SÜRELİ XP / ALTIN BOOST (ROADMAP F-1)
 *
 * ★ SAYFA SÖZLEŞMESİ: `shop/index.php` bu dosyayı HTML'den ÖNCE require eder
 *   (POST mantığı orada çalışır), çıktıyı `sf_shop_render()` çağırarak alır.
 *   Doğrudan çıktı BASILMAZ (D-50 EK-3).
 *
 * ÇEKİRDEK BURADA DEĞİL: `sf/boost.php`. Satın alma ATOMİK, yenileme mevcut
 * bitişin ÜSTÜNE eklenir. Çarpanlar çekirdek oyun kodunda İKİ noktadan akar:
 *   · XP    → `Account::addExp()`  (TÜM XP kaynakları)
 *   · ALTIN → `gm_mult()`          (görev altını, arena parası, eşya satışı, kale kaynağı)
 *
 * ⚠️ DÜRÜSTLÜK: altın boost'u yalnız `gm_mult` kullanan ödül yollarını kapsar.
 *    Sayfa bunu kullanıcıya AÇIKÇA yazar — kapsamadığı yol varmış gibi göstermez.
 */

declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/sf/boost.php';

/* ═══ POST — include zamanında, fonksiyonun DIŞINDA ═════════════════════ */

sf_boost_ensure_schema($db);
$pid = (int) $player['ID'];

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && ($_POST['action'] ?? '') === 'buyboost') {
    $kind = (string) ($_POST['kind'] ?? '');
    if (!isset(SF_BOOST_KINDS[$kind])) {
        $msg = ['type' => 'err', 'text' => 'Unknown boost.'];
    } else {
        $r = sf_boost_purchase($db, $pid, $kind);
        $label = $kind === 'xp' ? 'XP' : 'Gold';
        $msg = $r['ok']
            ? ['type' => 'ok', 'text' => $label . ' boost active for ' . sf_boost_hours() . ' more hours.']
            : ['type' => 'err', 'text' => $r['error']];

        /* Satırı tazele: kalan süre ve mantar sayacı anında doğru görünsün. */
        $st = $db->prepare('SELECT mush, boost_xp_until, boost_gold_until FROM players WHERE ID = :id');
        $st->execute([':id' => $pid]);
        if ($fresh = $st->fetch(PDO::FETCH_ASSOC)) {
            $player = array_merge($player, $fresh);
        }
    }
}

/* ═══ Çıktı ═════════════════════════════════════════════════════════════ */
if (!function_exists('sf_shop_render')) {
function sf_shop_render(array $player, array $SHOP, ?array $msg): void
{
    $hours = sf_boost_hours();
    $mush  = (int) ($player['mush'] ?? 0);

    /* Tür tanımları — ikonlar havuzdan BİREBİR eşleşiyor (D-48 ikon kuralı):
       event_icon_xp = XP eventi, event_icon_gold = altın eventi. */
    $kinds = [
        'xp'   => ['label' => 'XP boost',   'icon' => 'events/event_icon_xp.png',
                   'desc'  => 'Every source of experience — quests, dungeons, daily quest, wheel.'],
        'gold' => ['label' => 'Gold boost', 'icon' => 'events/event_icon_gold.png',
                   'desc'  => 'Quest gold, arena money, item sales and fortress resources.'],
    ];
    /* Kapalı türleri (yüzde 0) hiç gösterme. */
    $kinds = array_filter($kinds, fn($k) => sf_boost_percent($k) > 0, ARRAY_FILTER_USE_KEY);
    ?>
    <div class="card">
      <h1>Boosts</h1>
      <div class="sub">Temporary multipliers · <?= (int) $hours ?> hours per purchase</div>

      <?php if ($msg !== null): ?>
        <div class="msg <?= e($msg['type']) ?>" style="margin-top:12px"><?= e($msg['text']) ?></div>
      <?php endif; ?>

      <?php if (!$kinds): ?>
        <div class="notice" style="margin-top:12px">Boosts are currently disabled.</div>
      <?php else: ?>
        <div class="grid" style="margin-top:12px">
          <?php foreach ($kinds as $kind => $k):
                $active = sf_boost_active($player, $kind); ?>
            <div class="item">
              <img class="ico" src="img/<?= e($k['icon']) ?>" alt="">
              <div class="t"><?= e($k['label']) ?></div>
              <div class="p" style="color:<?= $active ? '#7bbf6a' : '#9fbecb' ?>">
                +<?= (int) sf_boost_percent($kind) ?>%
              </div>
              <div class="d"><?= e(sf_boost_label($player, $kind)) ?></div>
            </div>
          <?php endforeach; ?>
          <div class="item">
            <img class="ico" src="img/mush.png" alt="">
            <div class="t">Your mushrooms</div>
            <div class="p"><?= nf($mush) ?></div>
            <div class="d">used to buy boosts</div>
          </div>
        </div>
      <?php endif; ?>
    </div>

    <?php foreach ($kinds as $kind => $k):
          $price  = sf_boost_price($kind);
          $active = sf_boost_active($player, $kind); ?>
      <h2 style="margin-top:18px"><?= e($k['label']) ?></h2>
      <div class="card">
        <div class="d" style="text-align:center;padding:8px 0">
          <?= e($k['desc']) ?>
          <?php if ($active): ?>
            <br><b><?= e(sf_boost_label($player, $kind)) ?></b> — buying again adds
            <?= (int) $hours ?> more hours on top.
          <?php endif; ?>
        </div>
        <?php if ($mush < $price): ?>
          <div class="d" style="text-align:center;padding:8px 0">
            You need <b><?= nf($price - $mush) ?></b> more mushrooms.
          </div>
        <?php else: ?>
          <form method="post" style="margin:0">
            <input type="hidden" name="action" value="buyboost">
            <input type="hidden" name="kind" value="<?= e($kind) ?>">
            <div>
              <button type="submit">
                <?= $active ? 'Extend' : 'Activate' ?> +<?= (int) sf_boost_percent($kind) ?>%
                for <?= nf($price) ?> mushrooms
              </button>
            </div>
          </form>
        <?php endif; ?>
      </div>
    <?php endforeach; ?>

    <div class="d" style="margin-top:14px;line-height:1.6">
      Boosts stack in time, not in strength — buying the same boost again extends it by
      <?= (int) $hours ?> hours instead of raising the percentage.
      <br><span style="opacity:.75">The gold boost applies to quest gold, arena money, item sales
      and fortress resources. Gold from other sources is not affected.</span>
    </div>
    <?php
}
}
