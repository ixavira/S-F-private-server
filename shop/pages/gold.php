<?php
/**
 * shop/pages/gold.php — MANTARLA ALTIN SATIN ALMA
 * ROADMAP "Web Shop genişletme" md.2: "Mantarla altın; 1 milyar altına kadar tier'lar."
 *
 * ⚠️⚠️ BİRİM TUZAĞI — DECISIONS D-20 (oyuncudan 100 kat fazla kesilmişti):
 *   `players.silver` kolonu ALTINI 100 KATIYLA tutar → 1 altın = 100 silver.
 *   config.php'deki `amount` ALTIN cinsindendir; DB'ye yazarken ×100 yapılır.
 *   Bu dönüşüm SADECE burada, tek satırda yapılır (sf_gold_to_silver).
 *
 * Güvenlik/tutarlılık deseni resources.php ile aynı (D-23):
 *   • Fiyat SADECE config.php'den okunur (ekranda yazan = kesilen).
 *   • Mantar kesimi KOŞULLU UPDATE ile (yarış koşulu → çifte satın alma engeli).
 *   • Günlük limit `shop_res_daily` tablosunda ayrı bir "kaynak" satırı olarak tutulur.
 *   • Hepsi tek transaction içinde.
 */

declare(strict_types=1);

/** Altın → silver (DB birimi). Tek dönüşüm noktası. */
function sf_gold_to_silver(int $gold): int { return $gold * 100; }

/** Günlük limit tablosu resources.php ile ORTAK; burada 'gold' anahtarı kullanılır. */
function sf_gold_ensure_schema(PDO $db): void
{
    static $done = false;
    if ($done) return;
    $done = true;
    try {
        $db->exec("CREATE TABLE IF NOT EXISTS shop_res_daily (
            player_id INT UNSIGNED NOT NULL,
            resource VARCHAR(32) NOT NULL,
            day INT NOT NULL,
            total BIGINT NOT NULL DEFAULT 0,
            PRIMARY KEY (player_id, resource, day)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    } catch (Throwable $e) {
    }
}

function sf_gold_bought_today(PDO $db, int $pid): int
{
    sf_gold_ensure_schema($db);
    try {
        $q = $db->prepare('SELECT total FROM shop_res_daily WHERE player_id = :p AND resource = "gold" AND day = :d');
        $q->execute([':p' => $pid, ':d' => (int) date('Ymd')]);
        $r = $q->fetch(PDO::FETCH_ASSOC);
        return $r ? (int) $r['total'] : 0;
    } catch (Throwable $e) {
        return 0;
    }
}

/* ─── Satın alma ──────────────────────────────────────────────────────── */
$pid  = (int) $player['ID'];
$conf = $SHOP['gold'];
$dailyLimit = (int) $conf['daily_limit'];

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'buygold') {
    $idx = (int) ($_POST['pack'] ?? -1);
    $pack = $conf['packs'][$idx] ?? null;

    if ($pack === null) {
        $msg = ['type' => 'err', 'text' => 'Unknown package.'];
    } else {
        $amount = (int) $pack['amount'];   // ALTIN
        $price  = (int) $pack['price'];    // MANTAR
        $boughtToday = sf_gold_bought_today($db, $pid);

        if ((int) $player['mush'] < $price) {
            $msg = ['type' => 'err', 'text' => 'You need ' . nf($price - (int) $player['mush']) . ' more mushrooms.'];
        } elseif ($boughtToday + $amount > $dailyLimit) {
            $msg = ['type' => 'err', 'text' =>
                'Daily gold limit reached: ' . nf($boughtToday) . ' / ' . nf($dailyLimit) .
                ' bought today. Come back tomorrow.'];
        } else {
            try {
                $db->beginTransaction();

                // Mantarı KOŞULLU düş — iki sekmeden aynı anda alma girişimini engeller
                $st = $db->prepare('UPDATE players SET mush = mush - :p WHERE ID = :id AND mush >= :p2');
                $st->execute([':p' => $price, ':id' => $pid, ':p2' => $price]);

                if ($st->rowCount() !== 1) {
                    $db->rollBack();
                    $msg = ['type' => 'err', 'text' => 'Not enough mushrooms.'];
                } else {
                    // ★ D-20: altın DB'de silver olarak tutulur → ×100
                    $db->prepare('UPDATE players SET silver = silver + :s WHERE ID = :id')
                       ->execute([':s' => sf_gold_to_silver($amount), ':id' => $pid]);

                    $db->prepare('INSERT INTO shop_res_daily (player_id, resource, day, total)
                                  VALUES (:p, "gold", :d, :a)
                                  ON DUPLICATE KEY UPDATE total = total + VALUES(total)')
                       ->execute([':p' => $pid, ':d' => (int) date('Ymd'), ':a' => $amount]);

                    $db->commit();

                    // Ekrandaki değerleri tazele
                    $player['mush']   = (int) $player['mush'] - $price;
                    $player['silver'] = (int) $player['silver'] + sf_gold_to_silver($amount);

                    $msg = ['type' => 'ok', 'text' => nf($amount) . ' gold added for ' . nf($price) . ' mushrooms.'];
                }
            } catch (Throwable $ex) {
                if ($db->inTransaction()) $db->rollBack();
                $msg = ['type' => 'err', 'text' => 'Purchase failed, please try again.'];
            }
        }
    }
}

/* ─── Görünüm ─────────────────────────────────────────────────────────── */
function sf_shop_render(array $player, array $SHOP, ?array $msg): void
{
    global $db;
    $pid  = (int) $player['ID'];
    $conf = $SHOP['gold'];
    $dailyLimit  = (int) $conf['daily_limit'];
    $boughtToday = sf_gold_bought_today($db, $pid);
    $left = max(0, $dailyLimit - $boughtToday);
    ?>
    <h1>Gold</h1>
    <div class="sub">Buy gold with mushrooms &middot; price is linear, no bulk discount</div>

    <?php if ($msg !== null): ?>
      <div class="msg <?= e($msg['type']) ?>" style="margin-top:12px"><?= e($msg['text']) ?></div>
    <?php endif; ?>

    <div class="notice" style="margin-top:12px">
      Today: <b><?= nf($boughtToday) ?></b> / <?= nf($dailyLimit) ?> gold bought
      &middot; <b><?= nf($left) ?></b> left today
    </div>

    <div class="grid">
      <?php foreach ($conf['packs'] as $i => $pack):
          $amount = (int) $pack['amount'];
          $price  = (int) $pack['price'];
          $afford = (int) $player['mush'] >= $price;
          $fits   = ($boughtToday + $amount) <= $dailyLimit;
      ?>
        <?php
          /* N-6: beş paketin beşi de aynı `gold.png`'yi kullanıyordu — oyuncu
             100 bin ile 1 milyarı görsel olarak ayıramıyordu. Paket büyüdükçe
             görsel de "ağırlaşır". Hepsi zaten arşivde vardı, kullanılmamıştı. */
          /* ⚠️ `woodcoin.png` BURADAN CIKARILDI (2026-08-09): o dosya aslinda
             **USDC kripto logosu** (mavi daire, $ isareti) — altin paketinin
             yaninda tamamen alakasiz duruyordu. Yerine `runes/gold.png`
             (altin yigini) kondu, en buyuk paket de `mystic/tavern_gold.png`
             (altin kulceler) aldi; boylece kucukten buyuge gorsel siralama korunuyor. */
          $goldIcons = ['currency/gold.png', 'gold.png', 'runes/gold.png',
                        'mystic/tavern_gold.png', 'events/event_icon_gold.png'];
          $gIco = $goldIcons[$i] ?? 'gold.png';
        ?>
        <div class="item">
          <img class="ico" src="img/<?= e($gIco) ?>" alt="">
          <div class="t"><?= nf($amount) ?> Gold</div>
          <div class="p"><img src="img/mush.png" alt="" style="width:15px;height:15px;vertical-align:-2px"> <?= nf($price) ?></div>
          <?php if (!$fits): ?>
            <button type="button" disabled>Daily limit</button>
          <?php elseif (!$afford): ?>
            <button type="button" disabled>Not enough 🍄</button>
          <?php else: ?>
            <form method="post" style="margin:0">
              <input type="hidden" name="action" value="buygold">
              <input type="hidden" name="pack" value="<?= (int) $i ?>">
              <button type="submit">Buy</button>
            </form>
          <?php endif; ?>
        </div>
      <?php endforeach; ?>
    </div>
    <?php
}
