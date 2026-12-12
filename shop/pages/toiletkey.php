<?php
/**
 * shop/pages/toiletkey.php — TAVERN'S TOILET KEY (seviye bypass)
 *
 * Kullanıcı isteği (ROADMAP Web Shop md.4): "Normalde Toilet 150+ lvl olup görevden
 * düşünce açılıyor. Bunun yerine anahtar doğrudan satın alınıp envantere getirilerek
 * seviye sınırı bypass edilecek. Pahalı ürün."
 *
 * MEKANİK (koddan doğrulandı):
 *   - Anahtar eşyası = `type 11 / item_id 20` (dil: item_type_11_pic_020
 *     "The Tavern's Toilet Key").
 *   - Oyunda kullanılınca (`playertoilettopenwithkey`) anahtar TÜKETİLİR,
 *     `wcaura = 1` olur ve `unlockfeature:3/1` açılış animasyonu oynar.
 *   - `wcaura == 0` iken tuvalet kapalı ("you need the toilet key").
 *
 * ⚠️ Bu sayfa tuvaleti DOĞRUDAN AÇMAZ — sadece anahtarı envantere koyar.
 *    Açılış animasyonu ve `wcaura` güncellemesi oyunun kendi akışında olur ki
 *    client durumu tutarlı görsün (aksi halde animasyon hiç oynamaz).
 */

declare(strict_types=1);

defined("SF_TOILET_KEY_TYPE")    || define("SF_TOILET_KEY_TYPE", 11);
defined("SF_TOILET_KEY_ITEM_ID") || define("SF_TOILET_KEY_ITEM_ID", 20);

// function_exists koruması: sayfa aynı istekte birden çok kez yüklenirse (harness) fatal olmasın.
if (!function_exists("sf_toilet_free_slot")) {
/** Oyuncunun çantasında (slot 0-4) boş yer var mı? Yoksa null. */
function sf_toilet_free_slot(PDO $db, int $pid): ?int
{
    $q = $db->prepare('SELECT slot FROM items WHERE owner = :p AND slot < 5');
    $q->execute([':p' => $pid]);
    $used = array_map('intval', $q->fetchAll(PDO::FETCH_COLUMN));
    for ($i = 0; $i < 5; $i++) {
        if (!in_array($i, $used, true)) return $i;
    }
    return null;
}

/** Anahtar zaten envanterde mi? (ikinci kez satmayalım) */
function sf_toilet_has_key(PDO $db, int $pid): bool
{
    $q = $db->prepare('SELECT ID FROM items WHERE owner = :p AND type = :t AND item_id = :i LIMIT 1');
    $q->execute([':p' => $pid, ':t' => SF_TOILET_KEY_TYPE, ':i' => SF_TOILET_KEY_ITEM_ID]);
    return (bool) $q->fetch(PDO::FETCH_ASSOC);
}
}

/* ─── Satın alma ──────────────────────────────────────────────────────── */
$pid   = (int) $player['ID'];
$conf  = $SHOP['toilet_key'];
$price = (int) $conf['price_mush'];

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'buykey') {
    $unlocked = ((int) ($player['wcaura'] ?? 0) > 0);
    $hasKey   = sf_toilet_has_key($db, $pid);
    $slot     = sf_toilet_free_slot($db, $pid);

    if ($unlocked) {
        $msg = ['type' => 'err', 'text' => 'Your toilet is already unlocked.'];
    } elseif ($hasKey) {
        $msg = ['type' => 'err', 'text' => 'You already carry a toilet key — use it in the tavern first.'];
    } elseif ($slot === null) {
        $msg = ['type' => 'err', 'text' => 'Your backpack is full. Free a slot first.'];
    } elseif ((int) $player['mush'] < $price) {
        $msg = ['type' => 'err', 'text' => 'You need ' . nf($price - (int) $player['mush']) . ' more mushrooms.'];
    } else {
        try {
            $db->beginTransaction();

            // Mantarı KOŞULLU düş → çifte tıklama/yarış koşulunda iki kez satılmaz.
            // toilet_key_bought = 1 → oyundaki seviye kapısı YALNIZCA bu oyuncuda atlanır
            // (req.php `playertoilettopenwithkey`). Anahtar kullanılınca bayrak sıfırlanır.
            $st = $db->prepare('UPDATE players SET mush = mush - :p, toilet_key_bought = 1, renew = 1
                                 WHERE ID = :id AND mush >= :p2');
            $st->execute([':p' => $price, ':id' => $pid, ':p2' => $price]);

            if ($st->rowCount() !== 1) {
                $db->rollBack();
                $msg = ['type' => 'err', 'text' => 'Not enough mushrooms.'];
            } else {
                $db->prepare(
                    'INSERT INTO items(owner, slot, type, item_id, dmg_min, dmg_max,
                                       a1, a2, a3, a4, a5, a6, value_silver, value_mush)
                     VALUES(:o, :s, :t, :i, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0)'
                )->execute([
                    ':o' => $pid, ':s' => $slot,
                    ':t' => SF_TOILET_KEY_TYPE, ':i' => SF_TOILET_KEY_ITEM_ID,
                ]);
                $db->commit();

                $player['mush'] = (int) $player['mush'] - $price;
                $msg = ['type' => 'ok', 'text' =>
                    'Toilet key added to your backpack. Open the tavern and use it to unlock the toilet.'];
            }
        } catch (Throwable $ex) {
            if ($db->inTransaction()) $db->rollBack();
            $msg = ['type' => 'err', 'text' => 'Purchase failed, please try again.'];
        }
    }
}

/* ─── Görünüm ─────────────────────────────────────────────────────────── */
if (!function_exists("sf_shop_render")) {
function sf_shop_render(array $player, array $SHOP, ?array $msg): void
{
    global $db;
    $pid   = (int) $player['ID'];
    $conf  = $SHOP['toilet_key'];
    $price = (int) $conf['price_mush'];

    $mush     = (int) ($player['mush'] ?? 0);
    $lvl      = (int) ($player['lvl'] ?? 0);
    $unlocked = ((int) ($player['wcaura'] ?? 0) > 0);
    $hasKey   = sf_toilet_has_key($db, $pid);
    $slot     = sf_toilet_free_slot($db, $pid);
    $canBuy   = !$unlocked && !$hasKey && $slot !== null && $mush >= $price;
    ?>
    <h1>Toilet Key</h1>
    <div class="sub">Unlock the tavern toilet without grinding for it &middot; no level requirement</div>

    <?php if ($msg !== null): ?>
      <div class="msg <?= e($msg['type']) ?>" style="margin-top:12px"><?= e($msg['text']) ?></div>
    <?php endif; ?>

    <?php if ($unlocked): ?>
      <div class="notice" style="margin-top:12px">Your toilet is already unlocked — nothing to buy here.</div>
    <?php elseif ($hasKey): ?>
      <div class="notice" style="margin-top:12px">
        You already carry a <b>toilet key</b>. Open the tavern and use it to unlock the toilet.
      </div>
    <?php endif; ?>

    <div class="grid" style="margin-top:12px">
      <div class="item">
        <img class="ico" src="img/toilet.png" alt="">
        <div class="t">Toilet</div>
        <div class="p"><?= $unlocked ? 'Unlocked' : 'Locked' ?></div>
        <div class="d"><?= $unlocked ? 'aura ' . (int) $player['wcaura'] : 'needs a key' ?></div>
      </div>
      <div class="item">
        <img class="ico" src="img/honor.png" alt="">
        <div class="t">Your level</div>
        <div class="p"><?= nf($lvl) ?></div>
        <div class="d">not required here</div>
      </div>
      <div class="item">
        <img class="ico" src="img/mush.png" alt="">
        <div class="t">Price</div>
        <div class="p"><?= nf($price) ?></div>
        <div class="d">you have <?= nf($mush) ?></div>
      </div>
    </div>

    <h2 style="margin-top:18px">Buy key</h2>
    <div class="card">
      <?php if ($unlocked || $hasKey): ?>
        <div class="d" style="text-align:center;padding:8px 0">Nothing to buy right now.</div>
      <?php elseif ($slot === null): ?>
        <div class="d" style="text-align:center;padding:8px 0">
          Your backpack is <b>full</b>. Free one of the five slots, then come back.
        </div>
      <?php elseif ($mush < $price): ?>
        <div class="d" style="text-align:center;padding:8px 0">
          You need <b><?= nf($price - $mush) ?></b> more mushrooms.
        </div>
      <?php else: ?>
        <form method="post" style="margin:0">
          <input type="hidden" name="action" value="buykey">
          <div><button type="submit">Buy for <?= nf($price) ?> mushrooms</button></div>
        </form>
      <?php endif; ?>
    </div>

    <div class="d" style="margin-top:14px;line-height:1.6">
      The key lands in your backpack. Use it in the tavern to unlock the toilet — the normal
      unlock animation plays and the key is consumed, exactly like the one that drops from quests.
    </div>
    <?php
}
}
