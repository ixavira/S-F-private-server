<?php
/**
 * shop/pages/tavern.php — Taverna: bira reset / susuzluk / şans parası / kum saati.
 * Fiyatlar: shop/config.php > tavern  (TEK MERKEZ — eski shop'taki kod↔ekran uyuşmazlığı yok)
 */

if (!isset($index) || !$index) exit;

$TAVERN_TEXT = [
    'beer'      => ['Reset Beer',    'Gives back %d consumed beer(s)'],
    'thirst'    => ['Thirst',        'Restores %d thirst for adventures'],
    'luckycoin' => ['Lucky Coins',   'Adds %d lucky coins'],
    'hourglass' => ['Hourglasses',   'Adds %d hourglasses'],
];

/** Highest thirst (in minutes) a player may reach by buying it here. */
if (!function_exists('sf_tavern_thirst_max')) {
    function sf_tavern_thirst_max(): int { return max(1, (int) ($GLOBALS['shopThirstMax'] ?? 1000)); }
}

if (isset($_POST['buy'])) {
    $id  = (int) $_POST['buy'];
    $cfg = $SHOP['tavern'][$id] ?? null;

    if ($cfg === null) {
        $msg = ['type' => 'err', 'text' => 'Unknown item.'];
    } else {
        $price = (int) $cfg['price'];
        $amt   = (int) $cfg['amount'];
        $pid   = (int) $player['ID'];

        if ((int) $player['mush'] < $price) {
            $msg = ['type' => 'err', 'text' => 'You need ' . nf($price - (int) $player['mush']) . ' more mushrooms.'];
        } elseif ($cfg['kind'] === 'thirst' && intdiv((int) $player['thirst'], 60) + $amt > sf_tavern_thirst_max()) {
            $msg = ['type' => 'err', 'text' => 'You can hold at most ' . nf(sf_tavern_thirst_max()) . ' thirst. You have ' . nf(intdiv((int) $player['thirst'], 60)) . '.'];
        } elseif ($cfg['kind'] === 'beer' && (int) $player['beers'] < $amt) {
            $msg = ['type' => 'err', 'text' => 'You have not consumed ' . $amt . ' beer(s) yet.'];
        } else {
            try {
                $db->beginTransaction();
                $st = $db->prepare('UPDATE players SET mush = mush - :p WHERE ID = :id AND mush >= :p2');
                $st->execute([':p' => $price, ':id' => $pid, ':p2' => $price]);

                if ($st->rowCount() !== 1) {
                    $db->rollBack();
                    $msg = ['type' => 'err', 'text' => 'Not enough mushrooms.'];
                } else {
                    switch ($cfg['kind']) {
                        case 'beer':
                            $db->prepare('UPDATE players SET beers = beers - :a, renew = 1 WHERE ID = :id')
                               ->execute([':a' => $amt, ':id' => $pid]);
                            break;
                        case 'thirst':
                            // Oyun susuzluğu saniye cinsinden tutar (dakika * 60)
                            /* ★ 2026-12: capped (Game Settings → shopThirstMax, in minutes).
                               The condition is inside the UPDATE so two quick purchases
                               cannot pass the cap together. */
                            $tq = $db->prepare('UPDATE players SET thirst = thirst + :a, renew = 1 WHERE ID = :id AND thirst + :a2 <= :mx');
                            $tq->execute([':a' => $amt * 60, ':a2' => $amt * 60, ':mx' => sf_tavern_thirst_max() * 60, ':id' => $pid]);
                            if ($tq->rowCount() !== 1) {
                                $db->rollBack();
                                $msg = ['type' => 'err', 'text' => 'You can hold at most ' . nf(sf_tavern_thirst_max()) . ' thirst.'];
                                $thirstBlocked = true;
                            }
                            break;
                        case 'luckycoin':
                            $db->prepare('UPDATE players SET luckycoin = luckycoin + :a, renew = 1 WHERE ID = :id')
                               ->execute([':a' => $amt, ':id' => $pid]);
                            break;
                        case 'hourglass':
                            $db->prepare('UPDATE players SET hourglass = hourglass + :a, renew = 1 WHERE ID = :id')
                               ->execute([':a' => $amt, ':id' => $pid]);
                            break;
                    }
                    if (empty($thirstBlocked)) {
                        $db->commit();
                        $msg = ['type' => 'ok', 'text' => 'Purchase successful.'];
                    }
                }
            } catch (Throwable $ex) {
                if ($db->inTransaction()) $db->rollBack();
                $msg = ['type' => 'err', 'text' => 'Purchase failed. Please try again.'];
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
    global $TAVERN_TEXT;
    // Türlere göre grupla
    $groups = [];
    foreach ($SHOP['tavern'] as $id => $cfg) {
        $groups[$cfg['kind']][$id] = $cfg;
    }
    ?>
    <div class="card">
      <h1>Tavern</h1>
      <div class="sub">Beer, thirst, lucky coins and hourglasses — paid with mushrooms</div>

      <?php if ($msg): ?>
        <div class="msg <?= e($msg['type']) ?>"><?= e($msg['text']) ?></div>
      <?php endif; ?>

      <?php foreach ($groups as $kind => $items):
            [$title, $descFmt] = $TAVERN_TEXT[$kind] ?? [ucfirst($kind), '%d'];
      ?>
        <div style="margin-top:18px">
          <div style="border-bottom:1px solid var(--ui-divider);padding-bottom:8px;margin-bottom:4px">
            <b style="color:var(--ui-text-strong);font-size:13px;text-transform:uppercase;letter-spacing:1.2px"><?= e($title) ?></b>
            <?php if ($kind === 'thirst'): ?>
              <span style="color:var(--muted);font-size:12px">you have <?= nf(intdiv((int) $player['thirst'], 60)) ?> / <?= nf(sf_tavern_thirst_max()) ?></span>
            <?php endif; ?>
            <?php if ($kind === 'beer'): ?>
              <span style="color:var(--muted);font-size:12px">you consumed <?= nf((int) $player['beers']) ?> beer(s)</span>
            <?php endif; ?>
          </div>
          <div class="grid">
            <?php foreach ($items as $id => $cfg):
                  $afford = (int) $player['mush'] >= (int) $cfg['price'];
                  $okBeer = $cfg['kind'] !== 'beer' || (int) $player['beers'] >= (int) $cfg['amount'];
                  $okThirst = $cfg['kind'] !== 'thirst' || intdiv((int) $player['thirst'], 60) + (int) $cfg['amount'] <= sf_tavern_thirst_max();
            ?>
              <div class="item">
                <img class="ico" src="img/<?= e($cfg['icon']) ?>" alt="">
                <div class="t"><?= e($title) ?> (<?= nf((int) $cfg['amount']) ?>)</div>
                <div class="d"><span class="ds-label">Description:</span> <?= e(sprintf($descFmt, (int) $cfg['amount'])) ?>.</div>
                <div class="p"><img src="img/mush.png" alt=""><?= nf((int) $cfg['price']) ?></div>
                <form method="post">
                  <button class="buy" type="submit" name="buy" value="<?= (int) $id ?>" <?= (!$afford || !$okBeer || !$okThirst) ? 'disabled' : '' ?>>
                    <?= !$afford ? 'Not enough' : (!$okBeer ? 'No beer used' : (!$okThirst ? 'Limit reached' : 'Buy')) ?>
                  </button>
                </form>
              </div>
            <?php endforeach; ?>
          </div>
        </div>
      <?php endforeach; ?>
    </div>
    <?php
}
