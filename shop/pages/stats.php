<?php
/**
 * shop/pages/stats.php — Nitelik (stat) yükseltme.
 *
 * KULLANICI İSTEĞİ: "Stat upgrade ise oyunla tamamiyle uyumlu olmalıdır."
 * → Fiyat OYUNUN KENDİ FORMÜLÜNDEN gelir: Account::getStatPrice($mevcutDeger)
 *   (sf/account.php:4166 — her puan bir öncekinden pahalı; 3151'de ~998M, üstü sabit 1 milyar)
 *
 * Eski web shop sabit 10.000.000 gold alıyordu → yüksek seviyede oyunun 1 milyarlık statını
 * 10M'e satıyordu (100x ucuz, ekonomi kırıcı). Bu sayfa o hatayı düzeltir.
 *
 * Web shop'un sağladığı kolaylık: oyunda tek tek tıklamak yerine TOPLU alım (1/10/100).
 * Çarpan: shop/config.php > stats.price_multiplier (1.0 = oyunla birebir).
 */

if (!isset($index) || !$index) exit;

// Oyunun stat fiyat tablosu Account sınıfında → bağımlılık zinciri (~20ms)
foreach (['misc', 'chat', 'album', 'entity', 'fortress', 'player', 'achievments', 'account'] as $f) {
    require_once __DIR__ . '/../../sf/' . $f . '.php';
}

/** players tablosundaki stat kolonu => ekran adı */
const SF_STATS = [
    'str'   => 'Strength',
    'dex'   => 'Dexterity',
    'intel' => 'Intelligence',
    'wit'   => 'Constitution',
    'luck'  => 'Luck',
];

/**
 * Özellik ikonları (N-6 görsel yenileme). Bu sayfa mağazadaki TEK ikonsuz
 * sayfaydı; oyunun kendi özellik ikonları `shop/img/trank/` altında zaten
 * duruyordu ama hiç kullanılmıyordu.
 * ⚠️ İki dosya adı ASCII DEĞİL (`stärke`, `glück`) — HTML'e gömerken
 *    `rawurlencode` gerekir, yoksa bazı sunucularda 404 olur (doğrulandı: 200).
 */
const SF_STAT_ICONS = [
    'str'   => 'staerke.png',
    'dex'   => 'geschik.png',
    'intel' => 'inti.png',
    'wit'   => 'leben.png',
    'luck'  => 'glueck.png',
];

/**
 * N puanın toplam maliyeti — OYUNLA BİREBİR (req.php:7678).
 *
 * Oyunun kodu:
 *   $price = Account::getStatPrice($playerData[$stat] - 10);   ← statlar 10'dan başladığı için -10 offset
 *   UPDATE players SET silver = silver - :price                ← değer doğrudan SILVER'dan düşülür
 *
 * Yani getStatPrice() SILVER döndürür ve tabloya (stat - 10) ile girilir.
 * (Önceki sürümde offset atlanmış ve değer ayrıca 100 ile çarpılmıştı → fazla kesim. Düzeltildi.)
 *
 * @return int SILVER cinsinden toplam (1 gold = 100 silver)
 */
function sf_stat_cost(int $current, int $points, float $mult): int
{
    $total = 0;
    for ($i = 0; $i < $points; $i++) {
        $idx = max(0, $current + $i - 10); // oyunun offset'i
        $total += (int) Account::getStatPrice($idx);
    }
    return (int) round($total * $mult);
}

if (isset($_POST['stat'], $_POST['points'])) {
    $stat   = (string) $_POST['stat'];
    $points = (int) $_POST['points'];
    $mult   = (float) ($SHOP['stats']['price_multiplier'] ?? 1.0);
    $maxPts = (int) ($SHOP['stats']['max_per_click'] ?? 100);
    $pid    = (int) $player['ID'];

    if (!isset(SF_STATS[$stat])) {
        $msg = ['type' => 'err', 'text' => 'Unknown attribute.'];
    } elseif ($points < 1 || $points > $maxPts) {
        $msg = ['type' => 'err', 'text' => 'You can buy between 1 and ' . $maxPts . ' points at once.'];
    } else {
        $current = (int) ($player[$stat] ?? 0);
        $cost    = sf_stat_cost($current, $points, $mult); // SILVER cinsinden (oyunla birebir)
        $silver  = (int) $player['silver'];

        if ($silver < $cost) {
            $msg = ['type' => 'err', 'text' => 'You need ' . nf(($cost - $silver) / 100, 2) . ' more gold.'];
        } else {
            try {
                $st = $db->prepare(
                    "UPDATE players SET silver = silver - :c, {$stat} = {$stat} + :p, renew = 1
                     WHERE ID = :id AND silver >= :c2"
                );
                $st->execute([':c' => $cost, ':p' => $points, ':id' => $pid, ':c2' => $cost]);

                $msg = $st->rowCount() === 1
                    ? ['type' => 'ok', 'text' => '+' . nf($points) . ' ' . SF_STATS[$stat] . ' for ' . nf($cost / 100, 2) . ' gold.']
                    : ['type' => 'err', 'text' => 'Not enough gold.'];
            } catch (Throwable $ex) {
                $msg = ['type' => 'err', 'text' => 'Upgrade failed. Please try again.'];
            }
        }

        $rq = $db->prepare('SELECT players.*, fortress.wood, fortress.stone, fortress.b0 AS fort_level, underworld.soul
                            FROM players LEFT JOIN fortress ON fortress.owner = players.ID
                            LEFT JOIN underworld ON underworld.owner = players.ID
                            WHERE players.ID = :id LIMIT 1');
        $rq->execute([':id' => (int) $player['ID']]);
        $player = $rq->fetch(PDO::FETCH_ASSOC) ?: $player;
    }
}

function sf_shop_render(array $player, array $SHOP, ?array $msg): void
{
    $mult   = (float) ($SHOP['stats']['price_multiplier'] ?? 1.0);
    $silver = (int) $player['silver'];
    $gold   = $silver / 100;
    $steps  = [1, 10, 100];
    ?>
    <style>
    /* Özellik ikonu — ad ile aynı satırda, dikey ortalı (N-6) */
    .statico{vertical-align:middle;margin-right:8px;object-fit:contain;
      filter:drop-shadow(0 1px 3px rgba(0,0,0,.6))}
    </style>
    <div class="card">
      <h1>Attributes</h1>
      <div class="sub">Buy attribute points in bulk — same price as in the game</div>

      <?php if ($msg): ?>
        <div class="msg <?= e($msg['type']) ?>"><?= e($msg['text']) ?></div>
      <?php endif; ?>

      <table>
        <tr>
          <th>Attribute</th>
          <th style="text-align:center">Current</th>
          <?php foreach ($steps as $s): ?>
            <th style="text-align:center">+<?= (int) $s ?></th>
          <?php endforeach; ?>
        </tr>
        <?php foreach (SF_STATS as $key => $label):
              $cur = (int) ($player[$key] ?? 0);
        ?>
          <tr>
            <td>
              <?php $ico = SF_STAT_ICONS[$key] ?? ''; if ($ico !== ''): ?>
                <img class="statico" src="img/trank/<?= e(rawurlencode($ico)) ?>" alt="" width="26" height="26" loading="lazy">
              <?php endif; ?>
              <b style="color:var(--gold2)"><?= e($label) ?></b>
            </td>
            <td style="text-align:center"><?= nf($cur) ?></td>
            <?php foreach ($steps as $s):
                  $cost   = sf_stat_cost($cur, (int) $s, $mult); // SILVER
                  $afford = $silver >= $cost;
                  $costG  = $cost / 100;                          // ekranda gold
            ?>
              <td style="text-align:center">
                <form method="post" style="margin:0">
                  <input type="hidden" name="stat" value="<?= e($key) ?>">
                  <input type="hidden" name="points" value="<?= (int) $s ?>">
                  <button class="buy" type="submit" <?= $afford ? '' : 'disabled' ?>
                          title="<?= nf($costG, 2) ?> gold" style="padding:6px 4px;font-size:11px">
                    <?= $costG >= 1 ? nf($costG) : nf($costG, 2) ?>
                  </button>
                </form>
              </td>
            <?php endforeach; ?>
          </tr>
        <?php endforeach; ?>
      </table>

      <div class="notice">
        Prices come directly from the game's own attribute formula, so upgrading here costs exactly the
        same as upgrading in the game — you only save the clicking. Each point makes the next one more
        expensive. Buttons show the total gold price; you have <b><?= nf($gold, 2) ?></b> gold.
      </div>
    </div>
    <?php
}
