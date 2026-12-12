<?php
/**
 * shop/pages/dungeons.php — Dungeon reset (Light / Shadow / Tower / Twister / Idols).
 * Fiyatlar: shop/config.php > dungeons
 *
 * Kural (oyun mantığı korundu): reset yalnız ilgili içerik TAMAMLANMIŞSA yapılabilir.
 */

if (!isset($index) || !$index) exit;

$DUNGEON_TEXT = [
    'light'   => ['Reset Light World',   'Resets dungeons 10+ in the light world',   'You have not completed all dungeons 10+ in the light world.'],
    'shadow'  => ['Reset Shadow World',  'Resets dungeons 10+ in the shadow world',  'You have not completed all dungeons 10+ in the shadow world.'],
    'tower'   => ['Reset Tower',         'Resets the tower',                          'You have not completed the tower.'],
    'twister' => ['Reset Twister',       'Resets the twister',                        'You have not completed the twister.'],
    'idols'   => ['Reset Idols Carousel','Resets the idols carousel',                 'You have not completed the idols carousel.'],
];

if (isset($_POST['buy'])) {
    $id  = (int) $_POST['buy'];
    $cfg = $SHOP['dungeons'][$id] ?? null;

    if ($cfg === null) {
        $msg = ['type' => 'err', 'text' => 'Unknown item.'];
    } else {
        $price = (int) $cfg['price'];
        $kind  = (string) $cfg['kind'];
        $pid   = (int) $player['ID'];
        $err   = null;

        if ((int) $player['mush'] < $price) {
            $err = 'You need ' . nf($price - (int) $player['mush']) . ' more mushrooms.';
        }

        // Tamamlanma kontrolü + reset verisi
        $set = [];
        if ($err === null) {
            switch ($kind) {
                case 'light':
                case 'shadow':
                    $col = $kind === 'light' ? 'lightdungeons' : 'shadowdungeons';
                    $max = $kind === 'light' ? (int) $maxDungeonsLight : (int) $maxDungeonsShadow;
                    $raw = (string) ($player[$col] ?? '');
                    $arr = $raw === '' ? [] : (json_decode($raw, true) ?: []);
                    $all = true;
                    for ($i = 10; $i <= $max; $i++) {
                        if ((int) ($arr[$i] ?? 0) !== 10) { $all = false; break; }
                        $arr[$i] = 0;
                    }
                    if (!$all) {
                        $err = $DUNGEON_TEXT[$kind][2];
                    } else {
                        $cnt = $kind === 'light' ? 'dungeonLightResetCount' : 'dungeonShadowResetCount';
                        $set = ['sql' => "{$col} = :val, {$cnt} = {$cnt} + 1", 'params' => [':val' => json_encode(array_values($arr))]];
                    }
                    break;

                case 'tower':
                    if ((int) $player['tower'] < 100) $err = $DUNGEON_TEXT['tower'][2];
                    else $set = ['sql' => 'tower = 0, towerResetCount = towerResetCount + 1', 'params' => []];
                    break;

                case 'twister':
                    if ((int) $player['twister'] < 1000) $err = $DUNGEON_TEXT['twister'][2];
                    else $set = ['sql' => 'twister = 0, twisterResetCount = twisterResetCount + 1', 'params' => []];
                    break;

                case 'idols':
                    if ((int) $player['idols'] < 21) $err = $DUNGEON_TEXT['idols'][2];
                    else $set = ['sql' => 'idols = 0, idolsResetCount = idolsResetCount + 1', 'params' => []];
                    break;
            }
        }

        if ($err !== null) {
            $msg = ['type' => 'err', 'text' => $err];
        } else {
            try {
                $db->beginTransaction();
                $sql = 'UPDATE players SET mush = mush - :p, ' . $set['sql'] . ', renew = 1 WHERE ID = :id AND mush >= :p2';
                $st  = $db->prepare($sql);
                $st->execute($set['params'] + [':p' => $price, ':id' => $pid, ':p2' => $price]);

                if ($st->rowCount() !== 1) {
                    $db->rollBack();
                    $msg = ['type' => 'err', 'text' => 'Not enough mushrooms.'];
                } else {
                    $db->commit();
                    $msg = ['type' => 'ok', 'text' => 'Reset successful.'];
                }
            } catch (Throwable $ex) {
                if ($db->inTransaction()) $db->rollBack();
                $msg = ['type' => 'err', 'text' => 'Reset failed. Please try again.'];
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
    global $DUNGEON_TEXT;
    ?>
    <div class="card">
      <h1>Dungeons</h1>
      <div class="sub">Each reset makes enemies stronger and increases experience gained (max +50%)</div>

      <?php if ($msg): ?>
        <div class="msg <?= e($msg['type']) ?>"><?= e($msg['text']) ?></div>
      <?php endif; ?>

      <div class="grid">
        <?php foreach ($SHOP['dungeons'] as $id => $cfg):
              [$title, $desc] = $DUNGEON_TEXT[$cfg['kind']] ?? [ucfirst($cfg['kind']), ''];
              $afford = (int) $player['mush'] >= (int) $cfg['price'];
        ?>
          <div class="item">
            <img class="ico" src="img/<?= e($cfg['icon']) ?>" alt="">
            <div class="t"><?= e($title) ?></div>
            <div class="d"><?= e($desc) ?></div>
            <div class="p"><img src="img/mush.png" alt=""><?= nf((int) $cfg['price']) ?></div>
            <form method="post">
              <button class="buy" type="submit" name="buy" value="<?= (int) $id ?>" <?= $afford ? '' : 'disabled' ?>>
                <?= $afford ? 'Reset' : 'Not enough' ?>
              </button>
            </form>
          </div>
        <?php endforeach; ?>
      </div>

      <div class="notice">
        A reset is only possible when you have completed the content. Your reset count increases the
        difficulty and the experience bonus.
      </div>
    </div>
    <?php
}
