<?php
/**
 * shop/pages/changeclass.php — SINIF DEĞİŞTİRME (güvenlik kurallı)
 *
 * Kullanıcı isteği (ROADMAP Web Shop md.8): "Sınıf değiştirmeden önce karakterdeki
 * tüm item'lar envantere çıkarılmış olmalı; değilse işlem reddedilir (aksi halde
 * item/stat bug'ı oluşuyor)."
 *
 * ⚠️ SLOT HARİTASI (sf/player.php `setPlayerData` — koddan doğrulandı):
 *      0-9    çanta (pratikte 0-4)
 *      10-19  ★ OYUNCUNUN KUŞANDIĞI EKİPMAN  ← burası BOŞ olmalı
 *      20-49  dükkanlar
 *      50-79  copycat (kule) ekipmanı
 *      80-89  doll ekipmanı
 *      100+   kale sandığı
 *      >1000  özel (yok sayılır)
 *
 * NEDEN kuşanılmış eşya sorun: eşyalar SINIFA GÖRE tiplenir (Item, $this->class ile
 * kurulur; silah tip 1/2 ayrımı sınıfa bakar). Sınıf değişince üzerindeki eşya yeni
 * sınıfla uyumsuz kalıyor ve stat hesabı bozuluyor. Bu yüzden 10-19 boşken izin veriyoruz.
 *
 * Sınıf numaraları (dil: class_name_N_pl):
 *   1 Warrior · 2 Mage · 3 Scout · 4 Assassin · 5 Battle Mage
 *   6 Berserker · 7 Demon Hunter · 8 Druid · 9 Bard
 */

declare(strict_types=1);

if (!function_exists('sf_class_names')) {
/** @return array<int,string> */
function sf_class_names(): array
{
    return [
        1 => 'Warrior', 2 => 'Mage', 3 => 'Scout', 4 => 'Assassin', 5 => 'Battle Mage',
        6 => 'Berserker', 7 => 'Demon Hunter', 8 => 'Druid', 9 => 'Bard',
    ];
}

/** Kuşanılmış eşyalar (slot 10-19). Boş dizi = sınıf değiştirilebilir. */
function sf_equipped_items(PDO $db, int $pid): array
{
    $q = $db->prepare('SELECT slot, type, item_id FROM items WHERE owner = :p AND slot >= 10 AND slot < 20 ORDER BY slot');
    $q->execute([':p' => $pid]);
    return $q->fetchAll(PDO::FETCH_ASSOC);
}
}

/* ─── Satın alma ──────────────────────────────────────────────────────── */
$pid   = (int) $player['ID'];
$conf  = $SHOP['change_class'];
$price = (int) $conf['price_mush'];

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'changeclass') {
    $want     = (int) ($_POST['class'] ?? 0);
    $current  = (int) ($player['class'] ?? 0);
    $equipped = sf_equipped_items($db, $pid);
    $names    = sf_class_names();

    if (!isset($names[$want])) {
        $msg = ['type' => 'err', 'text' => 'Pick a valid class.'];
    } elseif ($want === $current) {
        $msg = ['type' => 'err', 'text' => 'You are already a ' . $names[$current] . '.'];
    } elseif (!empty($equipped)) {
        // ★ GÜVENLİK KURALI — kullanıcının açık isteği.
        $msg = ['type' => 'err', 'text' =>
            'Unequip everything first — you still wear ' . count($equipped) . ' item(s). '
            . 'Changing class while equipped corrupts item and stat data.'];
    } elseif ((int) $player['mush'] < $price) {
        $msg = ['type' => 'err', 'text' => 'You need ' . nf($price - (int) $player['mush']) . ' more mushrooms.'];
    } else {
        try {
            $db->beginTransaction();

            // Koşullu + atomik. `slot BETWEEN 10 AND 19` kontrolü SQL'e de konur:
            // istemciye güvenilmez, ayrıca iki sekmeden aynı anda denenirse ikisi de geçmez.
            $st = $db->prepare(
                'UPDATE players SET mush = mush - :p, class = :c, renew = 1
                 WHERE ID = :id AND mush >= :p2 AND class <> :c2
                   AND NOT EXISTS (SELECT 1 FROM (SELECT 1 FROM items
                                                  WHERE owner = :id2 AND slot >= 10 AND slot < 20 LIMIT 1) AS eq)'
            );
            $st->execute([
                ':p' => $price, ':c' => $want, ':id' => $pid, ':p2' => $price,
                ':c2' => $want, ':id2' => $pid,
            ]);

            if ($st->rowCount() !== 1) {
                $db->rollBack();
                $msg = ['type' => 'err', 'text' => 'Change failed — requirements not met.'];
            } else {
                $db->commit();
                $player['mush']  = (int) $player['mush'] - $price;
                $player['class'] = $want;
                $msg = ['type' => 'ok', 'text' =>
                    'You are now a ' . $names[$want] . '. Reload the game to see it.'];
            }
        } catch (Throwable $ex) {
            if ($db->inTransaction()) $db->rollBack();
            $msg = ['type' => 'err', 'text' => 'Change failed, please try again.'];
        }
    }
}

/* ─── Görünüm ─────────────────────────────────────────────────────────── */
if (!function_exists('sf_shop_render')) {
function sf_shop_render(array $player, array $SHOP, ?array $msg): void
{
    global $db;
    $pid   = (int) $player['ID'];
    $conf  = $SHOP['change_class'];
    $price = (int) $conf['price_mush'];

    $names    = sf_class_names();
    $current  = (int) ($player['class'] ?? 0);
    $mush     = (int) ($player['mush'] ?? 0);
    $equipped = sf_equipped_items($db, $pid);
    $canBuy   = empty($equipped) && $mush >= $price;
    ?>
    <h1>Change Class</h1>
    <div class="sub">Switch to another class &middot; everything must be unequipped first</div>

    <?php if ($msg !== null): ?>
      <div class="msg <?= e($msg['type']) ?>" style="margin-top:12px"><?= e($msg['text']) ?></div>
    <?php endif; ?>

    <?php if (!empty($equipped)): ?>
      <div class="notice" style="margin-top:12px">
        You are still wearing <b><?= count($equipped) ?></b> item(s). Move every equipped item into
        your backpack (or fortress chest) first — changing class while equipped corrupts item and
        stat data, so the shop blocks it.
      </div>
    <?php endif; ?>

    <div class="grid" style="margin-top:12px">
      <div class="item">
        <img class="ico" src="img/class/class<?= (int) $current ?>.png" alt=""
             onerror="this.style.visibility='hidden'">
        <div class="t">Current class</div>
        <div class="p"><?= e($names[$current] ?? '?') ?></div>
        <div class="d">class <?= (int) $current ?></div>
      </div>
      <div class="item">
        <img class="ico" src="img/itm17_3_1.png" alt="">
        <div class="t">Equipped items</div>
        <div class="p"><?= count($equipped) ?></div>
        <div class="d"><?= empty($equipped) ? 'ready to switch' : 'must be 0' ?></div>
      </div>
      <div class="item">
        <img class="ico" src="img/mush.png" alt="">
        <div class="t">Price</div>
        <div class="p"><?= nf($price) ?></div>
        <div class="d">you have <?= nf($mush) ?></div>
      </div>
    </div>

    <h2 style="margin-top:18px">Pick a new class</h2>
    <div class="card">
      <?php if (!empty($equipped)): ?>
        <div class="d" style="text-align:center;padding:8px 0">
          Unequip your gear first, then this form appears.
        </div>
      <?php elseif ($mush < $price): ?>
        <div class="d" style="text-align:center;padding:8px 0">
          You need <b><?= nf($price - $mush) ?></b> more mushrooms.
        </div>
      <?php else: ?>
        <form method="post" style="margin:0">
          <input type="hidden" name="action" value="changeclass">
          <label>New class</label>
          <?php /* İKONLU IZGARA: eskiden düz <select> vardı, sınıf görselleri hiç
             görünmüyordu (kullanıcı 2026-07-21). Radyo + etiket ile erişilebilir kaldı. */ ?>
          <div class="clsgrid">
            <?php foreach ($names as $id => $label): ?>
              <?php if ($id === $current) continue; ?>
              <label class="cls">
                <input type="radio" name="class" value="<?= (int) $id ?>" required>
                <img src="img/class/class<?= (int) $id ?>.png" alt="" loading="lazy">
                <span><?= e($label) ?></span>
              </label>
            <?php endforeach; ?>
          </div>
          <div style="margin-top:12px">
            <button type="submit">Change for <?= nf($price) ?> mushrooms</button>
          </div>
        </form>
      <?php endif; ?>
    </div>

    <div class="d" style="margin-top:14px;line-height:1.6">
      Your attributes, level and inventory stay as they are — only the class changes. Gear is typed
      per class, so re-check what you can wear afterwards: a weapon your old class used may not fit
      the new one.
    </div>
    <?php
}
}
