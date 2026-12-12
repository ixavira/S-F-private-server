<?php
/**
 * shop/pages/epicgear.php — GARANTİLİ EPİK EKİPMAN + LEGENDARY GEM (ROADMAP F-3)
 *
 * ★ SAYFA SÖZLEŞMESİ: `shop/index.php` bu dosyayı HTML'den ÖNCE require eder,
 *   çıktıyı `sf_shop_render()` çağırarak alır (D-50 EK-3).
 *
 * ★★ İSTATİSTİK UYDURULMAZ — eşyalar OYUNUN KENDİ ÜRETİCİSİYLE yapılır:
 *   · Ekipman: `Item::genItem($type, $lvl, $class, 0, 0, 'tower')`
 *     `place == 'tower'` iken üretici `epicChance = 100` yapıyor (sf/item.php:519-520).
 *     Yani "garantili epik" oyunun ZATEN VAROLAN yolu; biz yeni bir kural koymuyoruz.
 *   · Gem: `Item::genItem(15, $lvl, $class, $epicCa, $mineLvl)` +
 *     `$GLOBALS['__sf_leg_gem_chance'] = 100` → legendary gem (item_id 36) garanti
 *     (atış mantığı sf/item.php:905-912; gem madeninin kendi kullandığı global).
 *     ⚠️ Global çağrıdan HEMEN SONRA kaldırılır — aynı istekteki başka üretimleri
 *        etkilememesi için (gem madeni de aynı deseni kullanıyor, req.php:8670-8674).
 *
 * ★ Üretilen eşya ÇANTAYA (slot 0-4) konur. Boş yer yoksa satış YAPILMAZ —
 *   aksi hâlde oyuncu mantar öder ve eşya kaybolurdu.
 *
 * ⚠️ `renew = 1`: oyuncu oyundayken çanta tazelensin.
 */

declare(strict_types=1);

/* ⚠️ `Item::genItem()`'ın GİZLİ BAĞIMLILIK ZİNCİRİ — harness'te üç kez patlayarak bulundu:
     `Misc::getEvent()` (item.php:515) · `Account::getQuestGold()` (item.php:611) ·
     `Account extends Player` (account.php:14).
   Tek tek eklemek yerine OYUNUN KENDİ SIRASI izleniyor (req.php:23-34) — bu sıra
   `Player`, `Account`, `Item` arasındaki kalıtım/çağrı bağlarını doğru kuruyor.
   Hepsi yalnız SINIF TANIMLAR; yan etkileri yoktur. */
$sfLib = dirname(__DIR__, 2) . '/sf/';
foreach (['misc.php', 'album.php', 'legendary.php', 'entity.php', 'fortress.php',
          'player.php', 'achievments.php', 'account.php', 'item.php'] as $sfFile) {
    require_once $sfLib . $sfFile;
}

/** Çantada (slot 0-4) boş yuva — toiletkey.php'deki kuralla aynı. */
if (!function_exists('sf_gear_free_slot')) {
function sf_gear_free_slot(PDO $db, int $pid): ?int
{
    $q = $db->prepare('SELECT slot FROM items WHERE owner = :p AND slot < 5');
    $q->execute([':p' => $pid]);
    $used = array_map('intval', $q->fetchAll(PDO::FETCH_COLUMN));
    for ($i = 0; $i < 5; $i++) {
        if (!in_array($i, $used, true)) return $i;
    }
    return null;
}

/** Üretilen eşyayı çantaya yazar. Sütun sırası `Account::insertItem` ile AYNI. */
function sf_gear_insert(PDO $db, int $pid, int $slot, array $item): void
{
    $st = $db->prepare('INSERT INTO items(owner, slot, type, item_id, dmg_min, dmg_max,
                            a1, a2, a3, a4, a5, a6, value_silver, value_mush)
                        VALUES(:o,:s,:t,:i,:dmin,:dmax,:a1,:a2,:a3,:a4,:a5,:a6,:vs,:vm)');
    $st->execute([
        ':o' => $pid, ':s' => $slot,
        ':t' => (int) $item['type'], ':i' => (int) $item['item_id'],
        ':dmin' => (int) $item['dmg_min'], ':dmax' => (int) $item['dmg_max'],
        ':a1' => (int) $item['a1'], ':a2' => (int) $item['a2'], ':a3' => (int) $item['a3'],
        ':a4' => (int) $item['a4'], ':a5' => (int) $item['a5'], ':a6' => (int) ($item['a6'] ?? 0),
        ':vs' => (int) $item['value_silver'], ':vm' => (int) $item['value_mush'],
    ]);
}
}

/* ═══ POST — include zamanında, fonksiyonun DIŞINDA ═════════════════════ */

$pid   = (int) $player['ID'];
$lvl   = (int) ($player['lvl'] ?? 1);
$class = (int) ($player['class'] ?? 1);

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST'
    && in_array($_POST['action'] ?? '', ['buygear', 'buygem'], true)) {

    $isGem = ($_POST['action'] === 'buygem');
    $conf  = $isGem ? $SHOP['perfectgem'] : $SHOP['epicgear'];
    $price = (int) $conf['price_mush'];
    $slot  = sf_gear_free_slot($db, $pid);

    $type = 0;
    if (!$isGem) {
        $type = (int) ($_POST['type'] ?? 0);
        if (!isset($SHOP['epicgear']['types'][$type])) {
            $type = 0;
        }
    }

    if (!$isGem && $type === 0) {
        $msg = ['type' => 'err', 'text' => 'Pick an item slot first.'];
    } elseif ($slot === null) {
        $msg = ['type' => 'err', 'text' => 'Your backpack is full. Free a slot first.'];
    } elseif ((int) $player['mush'] < $price) {
        $msg = ['type' => 'err', 'text' => 'You need ' . nf($price - (int) $player['mush']) . ' more mushrooms.'];
    } else {
        /* Önce ÖDEME (koşullu) → sonra üretim. Ödeme başarısızsa hiçbir şey üretilmez;
           üretim başarısızsa mantar iade edilir. */
        $pay = $db->prepare('UPDATE players SET mush = mush - :p, renew = 1
                             WHERE ID = :id AND mush >= :p2');
        $pay->execute([':p' => $price, ':p2' => $price, ':id' => $pid]);

        if ($pay->rowCount() !== 1) {
            $msg = ['type' => 'err', 'text' => 'Not enough mushrooms.'];
        } else {
            try {
                if ($isGem) {
                    /* Legendary atışını GARANTİ yap; global çağrıdan hemen sonra kaldırılır. */
                    $GLOBALS['__sf_leg_gem_chance'] = 100.0;
                    try {
                        $item = Item::genItem(15, $lvl, $class,
                            (int) $conf['epic_ca'], (int) $conf['gem_mine_lvl']);
                    } finally {
                        unset($GLOBALS['__sf_leg_gem_chance']);
                    }
                    $what = 'legendary gem';
                } else {
                    /* place='tower' → üretici epicChance'i 100 yapar (oyunun kendi yolu). */
                    $item = Item::genItem($type, $lvl, $class, 0, 0, 'tower');
                    $what = 'epic ' . mb_strtolower($SHOP['epicgear']['types'][$type]);
                }

                sf_gear_insert($db, $pid, $slot, $item);
                $msg = ['type' => 'ok', 'text' => 'A ' . $what . ' was added to your backpack.'];
                $player['mush'] = (int) $player['mush'] - $price;
            } catch (Throwable $ex) {
                /* Üretim/yazma başarısız → ödemeyi GERİ AL, oyuncu mantar kaybetmesin. */
                $db->prepare('UPDATE players SET mush = mush + :p WHERE ID = :id')
                   ->execute([':p' => $price, ':id' => $pid]);
                $msg = ['type' => 'err', 'text' => 'Could not create the item, nothing was charged.'];
            }
        }
    }
}

/* ═══ Çıktı ═════════════════════════════════════════════════════════════ */
if (!function_exists('sf_shop_render')) {
function sf_shop_render(array $player, array $SHOP, ?array $msg): void
{
    global $db;
    $gearPrice = (int) $SHOP['epicgear']['price_mush'];
    $gemPrice  = (int) $SHOP['perfectgem']['price_mush'];
    $mush      = (int) ($player['mush'] ?? 0);
    $slot      = sf_gear_free_slot($db, (int) $player['ID']);
    $hasSlot   = $slot !== null;
    ?>
    <div class="card">
      <h1>Epic Gear &amp; Gems</h1>
      <div class="sub">Guaranteed quality, straight to your backpack</div>

      <?php if ($msg !== null): ?>
        <div class="msg <?= e($msg['type']) ?>" style="margin-top:12px"><?= e($msg['text']) ?></div>
      <?php endif; ?>

      <div class="grid" style="margin-top:12px">
        <div class="item">
          <img class="ico" src="img/events/event_icon_blacksmith.png" alt="">
          <div class="t">Epic item</div>
          <div class="p"><?= nf($gearPrice) ?> 🍄</div>
          <div class="d">always epic quality</div>
        </div>
        <div class="item">
          <img class="ico" src="img/gem_legendary.png" alt="">
          <div class="t">Legendary gem</div>
          <div class="p"><?= nf($gemPrice) ?> 🍄</div>
          <div class="d">top-tier mine roll</div>
        </div>
        <div class="item">
          <img class="ico" src="img/kammer.png" alt="">
          <div class="t">Backpack</div>
          <div class="p" style="color:<?= $hasSlot ? '#7bbf6a' : '#d98f8f' ?>">
            <?= $hasSlot ? 'Space free' : 'Full' ?>
          </div>
          <div class="d">you have <?= nf($mush) ?> 🍄</div>
        </div>
      </div>
    </div>

    <?php if (!$hasSlot): ?>
      <div class="notice" style="margin-top:14px">
        Your backpack is <b>full</b>. Free one of the five slots before buying.
      </div>
    <?php else: ?>
      <h2 style="margin-top:18px">Epic item</h2>
      <div class="card">
        <?php if ($mush < $gearPrice): ?>
          <div class="d" style="text-align:center;padding:8px 0">
            You need <b><?= nf($gearPrice - $mush) ?></b> more mushrooms.
          </div>
        <?php else: ?>
          <form method="post" style="margin:0;display:flex;gap:8px;flex-wrap:wrap;align-items:center">
            <input type="hidden" name="action" value="buygear">
            <select name="type" style="flex:1 1 160px;padding:8px;font-size:13px">
              <?php foreach ($SHOP['epicgear']['types'] as $t => $label): ?>
                <option value="<?= (int) $t ?>"><?= e($label) ?></option>
              <?php endforeach; ?>
            </select>
            <button type="submit" style="flex:0 0 auto;width:auto;padding:8px 18px">
              Buy for <?= nf($gearPrice) ?> 🍄
            </button>
          </form>
        <?php endif; ?>
      </div>

      <h2 style="margin-top:18px">Legendary gem</h2>
      <div class="card">
        <?php if ($mush < $gemPrice): ?>
          <div class="d" style="text-align:center;padding:8px 0">
            You need <b><?= nf($gemPrice - $mush) ?></b> more mushrooms.
          </div>
        <?php else: ?>
          <form method="post" style="margin:0">
            <input type="hidden" name="action" value="buygem">
            <div><button type="submit">Buy a legendary gem for <?= nf($gemPrice) ?> mushrooms</button></div>
          </form>
        <?php endif; ?>
      </div>
    <?php endif; ?>

    <div class="d" style="margin-top:14px;line-height:1.6">
      Items are rolled by the game itself, using the same generator as the tower and the gem mine —
      only the quality roll is fixed in your favour. Stats still scale with your level and class,
      so an item bought at a higher level is stronger.
    </div>
    <?php
}
}
