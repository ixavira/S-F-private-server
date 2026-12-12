<?php
/**
 * shop/pages/portraits.php — Portre satın alma ve değiştirme (kozmetik).
 *
 * SAHİPLİK MANTIĞI (kullanıcı isteği, 2026-07-17):
 *   "Satın alınan portreler daha sonra da kullanılabilir olmalı; başka portre alınca
 *    öncekine tekrar BUY gelmemeli."
 *   → Oyunun `players.portrait` kolonu yalnız AKTİF portreyi tutar; satın alınanların
 *     kaydı yoktu, bu yüzden geri dönen oyuncu aynı portreyi tekrar satın alıyordu.
 *   → Satın alınanlar `shop_player_portraits` tablosunda saklanır:
 *       - sahip DEĞİLSE  → "Buy"  (mantar harcanır, sahiplenilir ve aktif olur)
 *       - sahipSE        → "Use"  (ÜCRETSİZ geçiş)
 *       - aktifse        → "In use"
 *   → Oyuncunun hâlihazırda kullandığı portre otomatik olarak sahip sayılır (karakter
 *     oluştururken seçtiği için tekrar satın aldırmak yanlış olur).
 *
 * Fiyat: shop/config.php > portrait_price
 */

if (!isset($index) || !$index) exit;

require_once dirname(__DIR__, 2) . '/sf/premium.php';
require_once dirname(__DIR__, 2) . '/sf/portrait_upload.php';

/** Sahiplik tablosu (idempotent) */
function sf_portraits_ensure_schema(PDO $db): void
{
    try {
        $db->exec(
            'CREATE TABLE IF NOT EXISTS shop_player_portraits (
                player_id INT NOT NULL,
                portrait_id INT NOT NULL,
                bought_at BIGINT NOT NULL DEFAULT 0,
                PRIMARY KEY (player_id, portrait_id),
                KEY idx_player (player_id)
             ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4'
        );
    } catch (Throwable $e) {
        // non-fatal
    }
}

/**
 * HERKESE AÇIK galeri portreleri (img/special/specialN.png).
 *
 * ⚠️ Oyuncu YÜKLEMELERİ de aynı klasöre yazılıyor (client oradan okuyor).
 *    Filtrelenmezse birinin yüklediği portre HERKESİN galerisinde çıkardı.
 *    Yükleme kimlikleri SF_PU_ID_MIN üstünde → burada eleniyor; kişinin kendi
 *    yüklemeleri ayrı bölümde, yalnız kendisine gösteriliyor.
 */
function sf_portrait_ids(): array
{
    static $ids = null;
    if ($ids !== null) return $ids;

    $ids = [];
    foreach (glob(__DIR__ . '/../img/special/special*.png') ?: [] as $f) {
        if (preg_match('/special(\d+)\.png$/', $f, $m)) {
            $id = (int) $m[1];
            if ($id >= SF_PU_ID_MIN) continue;   // oyuncu yüklemesi → genel galeride YOK
            $ids[] = $id;
        }
    }
    sort($ids, SORT_NUMERIC);
    return $ids;
}

/** Oyuncunun sahip olduğu portreler (aktif portre dahil) */
function sf_owned_portraits(PDO $db, int $playerId, int $current): array
{
    $owned = [];
    if ($current > 0) {
        $owned[$current] = true; // hâlihazırda kullandığı portre → sahip sayılır
    }
    try {
        $st = $db->prepare('SELECT portrait_id FROM shop_player_portraits WHERE player_id = :id');
        $st->execute([':id' => $playerId]);
        foreach ($st->fetchAll(PDO::FETCH_COLUMN) ?: [] as $pid) {
            $owned[(int) $pid] = true;
        }
    } catch (Throwable $e) {
        // tablo yoksa yalnız aktif portre sahip sayılır
    }
    return $owned;
}

sf_portraits_ensure_schema($db);

$pid     = (int) $player['ID'];
$current = (int) $player['portrait'];
$owned   = sf_owned_portraits($db, $pid, $current);

/* PREMIUM SATIN ALMA BURADAN KALDIRILDI (kullanıcı, 2026-07-21) → `pages/premium.php`.
   Burada yalnız KAPI kaldı: yükleme premium ister, satın alma kendi sayfasında. */

/* ─── Özel portre YÜKLEME (yalnız premium) ────────────────────────────── */
if (isset($_POST['upload_portrait'])) {
    $file = $_FILES['portrait_file'] ?? ['error' => UPLOAD_ERR_NO_FILE];
    $r = sf_pu_upload($db, $player, $file);
    if ($r['ok']) {
        // Yüklenen portre anında aktif olsun (renew = client'a tazeleme sinyali)
        try {
            $db->prepare('UPDATE players SET portrait = :po, renew = 1 WHERE ID = :id')
               ->execute([':po' => $r['portrait_id'], ':id' => $pid]);
        } catch (Throwable $ex) { /* portre yüklendi, aktifleştirme kritik değil */ }
        $msg = ['type' => 'ok', 'text' => 'Portrait uploaded and set as active.'];
    } else {
        $msg = ['type' => 'err', 'text' => $r['error']];
    }
}

/* ─── Kendi yüklediği portreyi SİLME ──────────────────────────────────── */
if (isset($_POST['delete_portrait'])) {
    $r = sf_pu_delete($db, $player, (int) $_POST['delete_portrait']);
    $msg = $r['ok']
        ? ['type' => 'ok',  'text' => 'Portrait deleted.']
        : ['type' => 'err', 'text' => $r['error']];
}

/* ─── Sahip olunan portreye ÜCRETSİZ geçiş ───────────────────────────── */
if (isset($_POST['use'])) {
    $item = (int) $_POST['use'];

    // Kendi yüklediği portreye de geçebilmeli (genel galeride listelenmiyor)
    $isMine = false;
    foreach (sf_pu_list($db, $pid) as $u) {
        if ((int) $u['portrait_id'] === $item) { $isMine = true; break; }
    }
    if ($isMine) {
        try {
            $db->prepare('UPDATE players SET portrait = :po, renew = 1 WHERE ID = :id')
               ->execute([':po' => $item, ':id' => $pid]);
            $msg = ['type' => 'ok', 'text' => 'Portrait changed.'];
        } catch (Throwable $ex) {
            $msg = ['type' => 'err', 'text' => 'Could not change portrait.'];
        }
    } elseif (!in_array($item, sf_portrait_ids(), true)) {
        $msg = ['type' => 'err', 'text' => 'Invalid portrait.'];
    } elseif (!isset($owned[$item])) {
        $msg = ['type' => 'err', 'text' => 'You do not own this portrait.'];
    } else {
        try {
            $db->prepare('UPDATE players SET portrait = :po, renew = 1 WHERE ID = :id')
               ->execute([':po' => $item, ':id' => $pid]);
            $msg = ['type' => 'ok', 'text' => 'Portrait changed — no mushrooms spent (you already own it).'];
        } catch (Throwable $ex) {
            $msg = ['type' => 'err', 'text' => 'Could not change portrait. Please try again.'];
        }
    }
}

/* ─── Yeni portre satın alma ─────────────────────────────────────────── */
if (isset($_POST['buy'])) {
    $item  = (int) $_POST['buy'];
    $price = (int) $SHOP['portrait_price'];

    if (!in_array($item, sf_portrait_ids(), true)) {
        $msg = ['type' => 'err', 'text' => 'Invalid portrait.'];
    } elseif (isset($owned[$item])) {
        // Zaten sahip → asla tekrar ücret alma, sadece kullan
        try {
            $db->prepare('UPDATE players SET portrait = :po, renew = 1 WHERE ID = :id')
               ->execute([':po' => $item, ':id' => $pid]);
            $msg = ['type' => 'ok', 'text' => 'You already own this portrait — it is now active (free).'];
        } catch (Throwable $ex) {
            $msg = ['type' => 'err', 'text' => 'Could not change portrait.'];
        }
    } elseif ((int) $player['mush'] < $price) {
        $msg = ['type' => 'err', 'text' => 'You need ' . nf($price - (int) $player['mush']) . ' more mushrooms.'];
    } else {
        try {
            $db->beginTransaction();

            $st = $db->prepare('UPDATE players SET mush = mush - :p, portrait = :po, renew = 1
                                WHERE ID = :id AND mush >= :p2');
            $st->execute([':p' => $price, ':po' => $item, ':id' => $pid, ':p2' => $price]);

            if ($st->rowCount() !== 1) {
                $db->rollBack();
                $msg = ['type' => 'err', 'text' => 'Not enough mushrooms.'];
            } else {
                // Kalıcı sahiplik (aynı portre iki kez satın alınamaz)
                $db->prepare('INSERT IGNORE INTO shop_player_portraits (player_id, portrait_id, bought_at)
                              VALUES (:pid, :po, :t)')
                   ->execute([':pid' => $pid, ':po' => $item, ':t' => time()]);

                $db->commit();
                $msg = ['type' => 'ok', 'text' => 'Portrait unlocked — it is yours forever, you can switch back to it any time for free.'];
            }
        } catch (Throwable $ex) {
            if ($db->inTransaction()) $db->rollBack();
            $msg = ['type' => 'err', 'text' => 'Purchase failed. Please try again.'];
        }
    }
}

/* Bakiye + sahiplik listesini tazele */
if (isset($_POST['buy']) || isset($_POST['use'])
    || isset($_POST['upload_portrait']) || isset($_POST['delete_portrait'])) {
    $rq = $db->prepare('SELECT players.*, fortress.wood, fortress.stone, fortress.b0 AS fort_level, underworld.soul
                        FROM players LEFT JOIN fortress ON fortress.owner = players.ID
                        LEFT JOIN underworld ON underworld.owner = players.ID
                        WHERE players.ID = :id LIMIT 1');
    $rq->execute([':id' => $pid]);
    $player  = $rq->fetch(PDO::FETCH_ASSOC) ?: $player;
    $current = (int) $player['portrait'];
    $owned   = sf_owned_portraits($db, $pid, $current);
}

$GLOBALS['sf_owned_portraits_cache'] = $owned;
$GLOBALS['sf_my_uploads_cache']      = sf_pu_list($db, $pid);

function sf_shop_render(array $player, array $SHOP, ?array $msg): void
{
    $price   = (int) $SHOP['portrait_price'];
    $current = (int) $player['portrait'];
    $afford  = (int) $player['mush'] >= $price;
    $owned   = $GLOBALS['sf_owned_portraits_cache'] ?? [$current => true];
    $ids     = sf_portrait_ids();
    $ownedN  = count($owned);

    $isPremium  = sf_premium_is_active($player);
    $premLabel  = sf_premium_label($player);
    $premPrice  = sf_premium_price();
    $premDays   = sf_premium_days();
    $myUploads  = $GLOBALS['sf_my_uploads_cache'] ?? [];
    $quota      = sf_pu_quota();
    ?>
    <div class="card">
      <h1>Custom Portrait</h1>
      <div class="sub">
        Premium members can upload their own portrait.
        Only you can see and use the portraits you upload — <b><?= nf(count($myUploads)) ?></b> of <?= nf($quota) ?> slots used.
      </div>

      <?php if ($msg): ?>
        <div class="msg <?= e($msg['type']) ?>"><?= e($msg['text']) ?></div>
      <?php endif; ?>

      <?php /* Satın alma ARTIK BURADA DEĞİL → Premium sayfası. Burada sadece durum + bağlantı. */ ?>
      <div class="item" style="padding:14px;margin-bottom:14px">
        <div style="display:flex;align-items:center;gap:10px;flex-wrap:wrap">
          <b style="color:var(--gold)">Premium</b>
          <span style="font-size:12px;color:<?= $isPremium ? '#7bbf6a' : '#9fbecb' ?>"><?= e($premLabel) ?></span>
          <?php if (!$isPremium): ?>
            <?php
            /* `.buy` buton için tasarlandı; <a> varsayılan display:inline olduğundan
               dikey dolgu düzeni itmez → inline-block şart.
               Adres: gömülüyken (iframe) üst çerçeveyi menüye götür, yoksa `?page=`. */
            $pHref   = !empty($sfEmbed) ? '/menu/?s=shop&amp;p=premium' : '?page=premium';
            $pTarget = !empty($sfEmbed) ? ' target="_top"' : '';
            ?>
            <a class="buy" href="<?= $pHref ?>"<?= $pTarget ?>
               style="display:inline-block;margin-left:auto;width:auto;padding:8px 18px;text-decoration:none;text-align:center">
              Get Premium
            </a>
          <?php endif; ?>
        </div>
      </div>

      <?php if ($isPremium): ?>
        <form method="post" enctype="multipart/form-data" style="display:flex;gap:8px;flex-wrap:wrap;align-items:center">
          <input type="file" name="portrait_file" accept="image/png,image/jpeg,image/gif,image/webp" required
                 style="flex:1 1 220px;font-size:12px;color:#cfe4ee">
          <button class="buy" type="submit" name="upload_portrait" value="1" style="flex:0 0 auto;width:auto;padding:8px 18px"
                  <?= count($myUploads) >= $quota ? 'disabled' : '' ?>>
            <?= count($myUploads) >= $quota ? 'Slots full' : 'Upload' ?>
          </button>
        </form>
        <div class="notice" style="margin-top:10px">
          PNG, JPEG, GIF or WebP · max <?= (int) round(sf_pu_max_bytes() / 1048576) ?> MB ·
          the image is re-encoded to <?= (int) sf_pu_out_side() ?>×<?= (int) sf_pu_out_side() ?> PNG on upload.
        </div>
      <?php else: ?>
        <div class="notice">Upload becomes available once Premium is active.</div>
      <?php endif; ?>

      <?php if ($myUploads): ?>
        <div style="margin-top:16px">
          <div class="sub" style="margin-bottom:8px">Your uploads</div>
          <div class="grid" style="grid-template-columns:repeat(auto-fill,minmax(130px,1fr))">
            <?php foreach ($myUploads as $u):
                  $uid = (int) $u['portrait_id'];
                  $isCur = $uid === $current; ?>
              <div class="item" style="padding:9px;<?= $isCur ? 'border-color:var(--gold);background:#0005' : '' ?>">
                <div style="width:100%;aspect-ratio:1;background:url('img/special_background.png') center/cover;border-radius:5px;overflow:hidden">
                  <img src="img/special/special<?= $uid ?>.png?v=<?= $uid ?>" alt=""
                       style="width:100%;height:100%;object-fit:cover" loading="lazy">
                </div>
                <?php if ($isCur): ?>
                  <button class="buy" type="button" disabled style="opacity:1;border-color:var(--gold);color:#fff">In use</button>
                <?php else: ?>
                  <form method="post">
                    <button class="buy" type="submit" name="use" value="<?= $uid ?>"
                            style="border-color:#4a7a3a;color:#a8d69a">Use</button>
                  </form>
                <?php endif; ?>
                <form method="post" onsubmit="return confirm('Delete this portrait?')">
                  <button class="buy" type="submit" name="delete_portrait" value="<?= $uid ?>"
                          style="border-color:#7a3a3a;color:#d69a9a;margin-top:5px">Delete</button>
                </form>
              </div>
            <?php endforeach; ?>
          </div>
        </div>
      <?php endif; ?>
    </div>

    <div class="card">
      <h1>Portraits</h1>
      <div class="sub">
        Unlock a portrait once — it stays yours and you can switch back any time for free.
        <?= nf($price) ?> mushrooms each · you own <b><?= nf($ownedN) ?></b> of <?= nf(count($ids)) ?>
      </div>

      <div class="grid" style="grid-template-columns:repeat(auto-fill,minmax(130px,1fr))">
        <?php foreach ($ids as $id):
              $isCurrent = $id === $current;
              $isOwned   = isset($owned[$id]);
        ?>
          <div class="item" style="padding:9px;<?= $isCurrent ? 'border-color:var(--gold);background:#0005' : ($isOwned ? 'border-color:#4a7a3a' : '') ?>">
            <div style="width:100%;aspect-ratio:1;background:url('img/special_background.png') center/cover;border-radius:5px;overflow:hidden;position:relative">
              <img src="img/special/special<?= (int) $id ?>.png" alt="" style="width:100%;height:100%;object-fit:cover" loading="lazy">
              <?php if ($isOwned && !$isCurrent): ?>
                <span style="position:absolute;top:4px;right:5px;background:#14330fcc;color:#7bbf6a;font-size:9.5px;
                             padding:1px 5px;border-radius:8px;border:1px solid #4a7a3a">OWNED</span>
              <?php endif; ?>
            </div>

            <?php if ($isCurrent): ?>
              <button class="buy" type="button" disabled style="opacity:1;border-color:var(--gold);color:#fff">In use</button>
            <?php elseif ($isOwned): ?>
              <form method="post">
                <button class="buy" type="submit" name="use" value="<?= (int) $id ?>"
                        style="border-color:#4a7a3a;color:#a8d69a">Use (free)</button>
              </form>
            <?php else: ?>
              <form method="post">
                <button class="buy" type="submit" name="buy" value="<?= (int) $id ?>" <?= $afford ? '' : 'disabled' ?>>
                  <?= $afford ? 'Buy' : 'Not enough' ?>
                </button>
              </form>
            <?php endif; ?>
          </div>
        <?php endforeach; ?>
      </div>

      <div class="notice">
        Portraits you unlock are permanent. Switching between portraits you already own is always free —
        you never pay twice for the same portrait.
      </div>
    </div>
    <?php
}
