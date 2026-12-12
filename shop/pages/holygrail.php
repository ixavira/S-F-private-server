<?php
/**
 * shop/pages/holygrail.php — HOLY GRAIL (scrapbook kilidi)
 *
 * Kullanıcı kararı (2026-07-20): "webshoptan satın alınırken de 1000 album
 * zorunluluğu koyabiliriz." → Shop, oyunun kendi şartını GEVŞETMEZ; yalnızca
 * gem-mine koşusunu bekleme adımını atlatır.
 *
 * Oyundaki kilit şartı ile BİREBİR aynı (req.php:8646 ve req.php:11808):
 *     lvl >= 85  VE  album >= 1000  VE  holyGrail == 0
 *
 * ⚠️ İKİ TUZAK:
 * 1) `album` sütunu `album_data`'dan TÜRETİLİR (sf/account.php:1951 →
 *    `album = $this->album->count`). Yani elle yazılan değer, oyuncu scrapbook'a
 *    yeni giriş eklediğinde yeniden hesaplanır. Burada sadece OKUYORUZ.
 * 2) holyGrail client'a `playerSave[632]` ile gider (sf/account.php).
 *    Oraya yanlış alan yazılırsa oyuncu kilidi açsa bile oyunda görünmez —
 *    bu hata bir kez yaşandı (632'ye event_trigger_count yazılıyordu).
 *    Satın alma sonrası `renew = 1` set edilir ki oyun tarafı kendini tazelesin.
 */

declare(strict_types=1);

/* ─── Satın alma ──────────────────────────────────────────────────────── */
$pid   = (int) $player['ID'];
$conf  = $SHOP['holygrail'];
$price = (int) $conf['price_mush'];
$minLvl   = (int) $conf['min_level'];
$minAlbum = (int) $conf['min_album'];

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'buygrail') {
    $lvl   = (int) ($player['lvl'] ?? 0);
    $album = (int) ($player['album'] ?? 0);
    $owned = ((int) ($player['holyGrail'] ?? 0) === 1);

    if ($owned) {
        $msg = ['type' => 'err', 'text' => 'You already own the Holy Grail.'];
    } elseif ($lvl < $minLvl) {
        $msg = ['type' => 'err', 'text' => 'Level ' . $minLvl . ' required — you are level ' . $lvl . '.'];
    } elseif ($album < $minAlbum) {
        $msg = ['type' => 'err', 'text' => 'Scrapbook ' . nf($minAlbum) . ' required — you have ' . nf($album) . '.'];
    } elseif ((int) $player['mush'] < $price) {
        $msg = ['type' => 'err', 'text' => 'You need ' . nf($price - (int) $player['mush']) . ' more mushrooms.'];
    } else {
        try {
            // Koşullu + atomik: çifte tıklama / yarış koşulunda tek kez satılır,
            // ve şartlar SQL içinde de doğrulanır (istemciye güvenilmez).
            $st = $db->prepare(
                'UPDATE players SET mush = mush - :p, holyGrail = 1, renew = 1
                 WHERE ID = :id AND mush >= :p2 AND holyGrail = 0
                   AND lvl >= :lv AND album >= :al'
            );
            $st->execute([
                ':p'  => $price, ':id' => $pid, ':p2' => $price,
                ':lv' => $minLvl, ':al' => $minAlbum,
            ]);

            if ($st->rowCount() !== 1) {
                $msg = ['type' => 'err', 'text' => 'Purchase failed — requirements not met.'];
            } else {
                $player['mush']      = (int) $player['mush'] - $price;
                $player['holyGrail'] = 1;
                $msg = ['type' => 'ok', 'text' => 'Holy Grail unlocked! Reload the game to see it.'];
            }
        } catch (Throwable $ex) {
            $msg = ['type' => 'err', 'text' => 'Purchase failed, please try again.'];
        }
    }
}

/* ─── Görünüm ─────────────────────────────────────────────────────────── */
function sf_shop_render(array $player, array $SHOP, ?array $msg): void
{
    $conf     = $SHOP['holygrail'];
    $price    = (int) $conf['price_mush'];
    $minLvl   = (int) $conf['min_level'];
    $minAlbum = (int) $conf['min_album'];

    $lvl    = (int) ($player['lvl'] ?? 0);
    $album  = (int) ($player['album'] ?? 0);
    $mush   = (int) ($player['mush'] ?? 0);
    $owned  = ((int) ($player['holyGrail'] ?? 0) === 1);

    $lvlOk   = $lvl   >= $minLvl;
    $albumOk = $album >= $minAlbum;
    $mushOk  = $mush  >= $price;
    $canBuy  = !$owned && $lvlOk && $albumOk && $mushOk;
    ?>
    <h1>Holy Grail</h1>
    <div class="sub">Unlock the scrapbook Holy Grail &middot; same requirements as in-game</div>

    <?php if ($msg !== null): ?>
      <div class="msg <?= e($msg['type']) ?>" style="margin-top:12px"><?= e($msg['text']) ?></div>
    <?php endif; ?>

    <?php if ($owned): ?>
      <div class="notice" style="margin-top:12px">
        You already own the <b>Holy Grail</b>. Nothing to buy here.
      </div>
    <?php endif; ?>

    <div class="grid" style="margin-top:12px">
      <div class="item">
        <img class="ico" src="img/scrapbook.png" alt="">
        <div class="t">Scrapbook</div>
        <div class="p"><?= nf($album) ?> / <?= nf($minAlbum) ?></div>
        <div class="d"><?= $albumOk ? 'requirement met' : nf($minAlbum - $album) . ' entries missing' ?></div>
      </div>
      <div class="item">
        <img class="ico" src="img/honor.png" alt="">
        <div class="t">Level</div>
        <div class="p"><?= nf($lvl) ?> / <?= nf($minLvl) ?></div>
        <div class="d"><?= $lvlOk ? 'requirement met' : 'level too low' ?></div>
      </div>
      <div class="item">
        <img class="ico" src="img/mush.png" alt="">
        <div class="t">Price</div>
        <div class="p"><?= nf($price) ?></div>
        <div class="d">you have <?= nf($mush) ?></div>
      </div>
    </div>

    <h2 style="margin-top:18px">Unlock</h2>
    <div class="card">
      <?php if ($owned): ?>
        <div class="d" style="text-align:center;padding:8px 0">Already unlocked.</div>
      <?php elseif (!$albumOk): ?>
        <div class="d" style="text-align:center;padding:8px 0">
          Your scrapbook needs <b><?= nf($minAlbum) ?></b> entries. This requirement is
          intentional — the shop skips the gem mine run, not the collection itself.
        </div>
      <?php elseif (!$lvlOk): ?>
        <div class="d" style="text-align:center;padding:8px 0">Reach level <?= nf($minLvl) ?> first.</div>
      <?php elseif (!$mushOk): ?>
        <div class="d" style="text-align:center;padding:8px 0">
          You need <b><?= nf($price - $mush) ?></b> more mushrooms.
        </div>
      <?php else: ?>
        <form method="post" style="margin:0">
          <input type="hidden" name="action" value="buygrail">
          <div><button type="submit">Unlock for <?= nf($price) ?> mushrooms</button></div>
        </form>
      <?php endif; ?>
    </div>

    <div class="d" style="margin-top:14px;line-height:1.6">
      In game the Holy Grail unlocks by itself after a gem mine run once you are level
      <?= nf($minLvl) ?> with a <?= nf($minAlbum) ?>-entry scrapbook. Buying it here only
      skips the waiting — the requirements stay exactly the same.
    </div>
    <?php
}
