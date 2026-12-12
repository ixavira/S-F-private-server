<?php
/**
 * shop/pages/resources.php — Kaynakları mantarla satın alma (YENİ SAYFA).
 *
 * Kullanıcı isteği: "Oyun içerisindeki tüm para birimi sayılabilecek odun vb dahil
 * herşey mantar ile alınabilir olmalıdır." (voucher kaldırıldığı için buraya taşındı)
 *
 * Fiyatlar: shop/config.php > resources
 *
 * ÖNEMLİ: Odun/Taş kale deposuyla SINIRLIDIR (Fortress::getGlobalMaxResources).
 * Kapasiteyi aşacak alım REDDEDİLİR → oyuncu mantarı boşa harcamaz.
 */

if (!isset($index) || !$index) exit;

// Depo kapasitesi için oyunun KENDİ kodu kullanılır (duplikasyon yok).
// Fortress, Monster (entity.php) sınıfına bağımlı → zincir sırayla yüklenmeli (~10ms).
require_once __DIR__ . '/../../sf/misc.php';
require_once __DIR__ . '/../../sf/entity.php';
require_once __DIR__ . '/../../sf/fortress.php';

/** Odun/taş depo kapasitesi (kale seviyesi b0'a göre) */
function sf_res_capacity(string $key, array $player): ?int
{
    if ($key !== 'wood' && $key !== 'stone') {
        return null; // ruh/metal/arcane için depo sınırı uygulanmıyor
    }
    $lvl = max(1, (int) ($player['fort_level'] ?? 0));
    try {
        return (int) Fortress::getGlobalMaxResources($key === 'wood' ? 1 : 2, $lvl);
    } catch (Throwable $e) {
        return null;
    }
}

/** Günlük limit takip tablosunu garanti et (self-contained, D-18 — kullanıcı SQL çalıştırmaz). */
function sf_res_ensure_schema(PDO $db): void
{
    try {
        $db->exec("CREATE TABLE IF NOT EXISTS shop_res_daily (
            player_id INT NOT NULL, resource VARCHAR(16) NOT NULL, day DATE NOT NULL,
            total BIGINT NOT NULL DEFAULT 0, PRIMARY KEY (player_id, resource, day)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    } catch (Throwable $e) { /* non-fatal */ }
}

/** Oyuncunun BUGÜN bu kaynaktan aldığı toplam miktar (günlük limit için). */
function sf_res_bought_today(PDO $db, int $pid, string $key): int
{
    try {
        $st = $db->prepare('SELECT total FROM shop_res_daily WHERE player_id = :id AND resource = :r AND day = CURDATE()');
        $st->execute([':id' => $pid, ':r' => $key]);
        return (int) $st->fetchColumn();
    } catch (Throwable $e) {
        return 0;
    }
}

/**
 * Dinamik dolumda kullanılacak taban fiyatı mevcut paketlerden çıkarır.
 * Resources config'i lineer fiyatlıdır; en küçük paket taban oranı temsil eder.
 *
 * @return array{amount:int,price:int}|null
 */
function sf_res_fill_basis(array $cfg): ?array
{
    $basis = null;
    foreach (($cfg['packs'] ?? []) as $pack) {
        $amount = (int) ($pack['amount'] ?? 0);
        $price  = (int) ($pack['price'] ?? 0);
        if ($amount <= 0 || $price <= 0) {
            continue;
        }
        if ($basis === null || $amount < $basis['amount']) {
            $basis = ['amount' => $amount, 'price' => $price];
        }
    }
    return $basis;
}

/** Kalan miktarın mevcut lineer paket fiyatına göre yukarı yuvarlanmış bedeli. */
function sf_res_fill_price(array $cfg, int $amount): int
{
    if ($amount <= 0) {
        return 0;
    }
    $basis = sf_res_fill_basis($cfg);
    if ($basis === null) {
        return 0;
    }
    return max(1, intdiv(($amount * $basis['price']) + $basis['amount'] - 1, $basis['amount']));
}

/**
 * Arayüz ve transaction'ın kullandığı dolum teklifi.
 * Depo boşluğu ile bugünkü kalan satın alma limitinin küçük olanını fiyatlandırır.
 *
 * @return array{headroom:int,daily_remaining:int,amount:int,price:int,fills_storage:bool}
 */
function sf_res_fill_quote(array $cfg, int $cap, int $current, int $dailyLimit, int $boughtToday): array
{
    $headroom       = max(0, $cap - $current);
    $dailyRemaining = $dailyLimit > 0 ? max(0, $dailyLimit - $boughtToday) : $headroom;
    $amount         = min($headroom, $dailyRemaining);

    return [
        'headroom'        => $headroom,
        'daily_remaining' => $dailyRemaining,
        'amount'          => $amount,
        'price'           => sf_res_fill_price($cfg, $amount),
        'fills_storage'   => $amount > 0 && $amount === $headroom,
    ];
}

/**
 * Sabit paket ve dinamik depo dolumunun tek, atomik satın alma çekirdeği.
 * Oyuncu, günlük sayaç ve hedef kaynak transaction içinde yeniden okunup kilitlenir;
 * tarayıcıdan miktar/fiyat kabul edilmez.
 *
 * @return array{ok:bool,text:string,amount?:int,price?:int}
 */
function sf_res_execute_purchase(PDO $db, array $SHOP, int $pid, string $key, ?int $packIndex, bool $fill): array
{
    $cfg = $SHOP['resources'][$key] ?? null;
    if (!is_array($cfg)) {
        return ['ok' => false, 'text' => 'Unknown package.'];
    }
    if ($fill && (!in_array($key, ['wood', 'stone'], true) || ($cfg['target'] ?? '') !== 'fortress')) {
        return ['ok' => false, 'text' => 'Storage fill is only available for Wood and Stone.'];
    }

    $pack = null;
    if (!$fill) {
        $pack = $cfg['packs'][$packIndex ?? -1] ?? null;
        if (!is_array($pack) || (int) ($pack['amount'] ?? 0) <= 0 || (int) ($pack['price'] ?? 0) <= 0) {
            return ['ok' => false, 'text' => 'Unknown package.'];
        }
    }

    try {
        $db->beginTransaction();

        // Tüm kaynak türleri aynı oyuncu satırından başlar; eşzamanlı alımlar sıraya girer.
        $st = $db->prepare('SELECT mush, blacksmith FROM players WHERE ID = :id FOR UPDATE');
        $st->execute([':id' => $pid]);
        $lockedPlayer = $st->fetch(PDO::FETCH_ASSOC);
        if (!$lockedPlayer) {
            throw new RuntimeException('Player not found.');
        }

        $dailyLimit  = max(0, (int) ($SHOP['resources_daily_limit'] ?? 0));
        // Sabit paket ve Fill Storage aynı günlük kaynak limitini paylaşır.
        $usesDailyLimit = $dailyLimit > 0;
        $boughtToday = 0;
        if ($usesDailyLimit) {
            $st = $db->prepare('INSERT INTO shop_res_daily (player_id, resource, day, total)
                                VALUES (:id, :r, CURDATE(), 0)
                                ON DUPLICATE KEY UPDATE total = total');
            $st->execute([':id' => $pid, ':r' => $key]);

            $st = $db->prepare('SELECT total FROM shop_res_daily
                                WHERE player_id = :id AND resource = :r AND day = CURDATE()
                                FOR UPDATE');
            $st->execute([':id' => $pid, ':r' => $key]);
            $boughtToday = (int) $st->fetchColumn();
        }

        $amount = $fill ? 0 : (int) $pack['amount'];
        $price  = $fill ? 0 : (int) $pack['price'];
        $target = (string) ($cfg['target'] ?? '');
        $targetState = [];

        if ($target === 'fortress') {
            if (!in_array($key, ['wood', 'stone'], true)) {
                throw new RuntimeException('Invalid fortress resource.');
            }
            $st = $db->prepare('SELECT b0, wood, stone FROM fortress WHERE owner = :id FOR UPDATE');
            $st->execute([':id' => $pid]);
            $fortress = $st->fetch(PDO::FETCH_ASSOC);
            if (!$fortress) {
                $db->rollBack();
                return ['ok' => false, 'text' => 'Fortress storage is not available for this character.'];
            }

            $current = (int) $fortress[$key];
            $cap = (int) Fortress::getGlobalMaxResources($key === 'wood' ? 1 : 2, (int) $fortress['b0']);
            if ($fill) {
                $quote  = sf_res_fill_quote($cfg, $cap, $current, $dailyLimit, $boughtToday);
                $amount = $quote['amount'];
                $price  = $quote['price'];
                if ($quote['headroom'] <= 0) {
                    $db->rollBack();
                    return ['ok' => false, 'text' => $cfg['label'] . ' storage is already full.'];
                }
                if ($amount <= 0) {
                    $db->rollBack();
                    return ['ok' => false, 'text' => 'Daily limit reached for ' . $cfg['label'] . '. Come back tomorrow.'];
                }
                if ($price <= 0) {
                    throw new RuntimeException('Fill pricing is unavailable.');
                }
            } elseif ($current + $amount > $cap) {
                $db->rollBack();
                return ['ok' => false, 'text' =>
                    'Your fortress storage is too small: ' . nf($current) . ' / ' . nf($cap) .
                    '. Upgrade your storage before buying ' . nf($amount) . ' ' . $cfg['label'] . '.'];
            }
            $targetState = ['current' => $current, 'cap' => $cap];
        } elseif ($target === 'underworld') {
            if ($key !== 'soul') {
                throw new RuntimeException('Invalid underworld resource.');
            }
            $st = $db->prepare('SELECT soul FROM underworld WHERE owner = :id FOR UPDATE');
            $st->execute([':id' => $pid]);
            if ($st->fetchColumn() === false) {
                $db->rollBack();
                return ['ok' => false, 'text' => 'Underworld storage is not available for this character.'];
            }
        } elseif ($target !== 'blacksmith' || !in_array($key, ['metal', 'arcane'], true)) {
            throw new RuntimeException('Invalid resource target.');
        }

        if ($usesDailyLimit && $boughtToday + $amount > $dailyLimit) {
            $db->rollBack();
            return ['ok' => false, 'text' =>
                'Daily limit reached for ' . $cfg['label'] . ': ' . nf($boughtToday) . ' / ' . nf($dailyLimit) .
                ' bought today. Come back tomorrow.'];
        }
        if ((int) $lockedPlayer['mush'] < $price) {
            $db->rollBack();
            return ['ok' => false, 'text' => 'You need ' . nf($price - (int) $lockedPlayer['mush']) . ' more mushrooms.'];
        }

        if ($target === 'fortress') {
            // Kolon adı yalnız allowlist'ten gelir; eşzamanlı/stale yazımda tavan aşılamaz.
            $st = $db->prepare("UPDATE fortress SET {$key} = {$key} + :a
                                WHERE owner = :id AND {$key} = :cur AND {$key} + :a <= :cap");
            $st->execute([
                ':a' => $amount,
                ':id' => $pid,
                ':cur' => $targetState['current'],
                ':cap' => $targetState['cap'],
            ]);
            if ($st->rowCount() !== 1) {
                throw new RuntimeException('Fortress resource changed during purchase.');
            }
        } elseif ($target === 'underworld') {
            $st = $db->prepare('UPDATE underworld SET soul = soul + :a WHERE owner = :id');
            $st->execute([':a' => $amount, ':id' => $pid]);
            if ($st->rowCount() !== 1) {
                throw new RuntimeException('Underworld update failed.');
            }
        }

        $newBlacksmith = null;
        if ($target === 'blacksmith') {
            // blacksmith formatı daima metal/arcane/daily/stamp olarak 4 parçalı kalır.
            $raw = (string) $lockedPlayer['blacksmith'];
            if ($raw === '' || $raw === '0') {
                $raw = '0/0/5/0';
            }
            $parts = array_map('intval', explode('/', $raw));
            while (count($parts) < 4) { $parts[] = 0; }
            if ($key === 'metal')  { $parts[0] += $amount; }
            if ($key === 'arcane') { $parts[1] += $amount; }
            $newBlacksmith = implode('/', array_slice($parts, 0, 4));
        }

        if ($newBlacksmith !== null) {
            $st = $db->prepare('UPDATE players SET mush = mush - :p, blacksmith = :b, renew = 1
                                WHERE ID = :id AND mush >= :p2');
            $st->execute([':p' => $price, ':b' => $newBlacksmith, ':id' => $pid, ':p2' => $price]);
        } else {
            $st = $db->prepare('UPDATE players SET mush = mush - :p, renew = 1
                                WHERE ID = :id AND mush >= :p2');
            $st->execute([':p' => $price, ':id' => $pid, ':p2' => $price]);
        }
        if ($st->rowCount() !== 1) {
            throw new RuntimeException('Mushroom debit failed.');
        }

        if ($usesDailyLimit) {
            $st = $db->prepare('UPDATE shop_res_daily SET total = total + :a
                                WHERE player_id = :id AND resource = :r AND day = CURDATE()');
            $st->execute([':a' => $amount, ':id' => $pid, ':r' => $key]);
            if ($st->rowCount() !== 1) {
                throw new RuntimeException('Daily counter update failed.');
            }
        }

        $db->commit();
        return [
            'ok' => true,
            'text' => 'You received ' . nf($amount) . ' ' . $cfg['label'] . '.',
            'amount' => $amount,
            'price' => $price,
        ];
    } catch (Throwable $ex) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        return ['ok' => false, 'text' => 'Purchase failed. Please try again.'];
    }
}

sf_res_ensure_schema($db);

/* ─── Satın alma ─────────────────────────────────────────────────────── */
$isFillPost = (($_POST['action'] ?? '') === 'fill_storage');
$isPackPost = isset($_POST['res'], $_POST['pack']);
if (($isFillPost || $isPackPost) && isset($_POST['res'])) {
    $key = (string) $_POST['res'];
    $result = sf_res_execute_purchase(
        $db,
        $SHOP,
        (int) $player['ID'],
        $key,
        $isFillPost ? null : (int) $_POST['pack'],
        $isFillPost
    );
    $msg = ['type' => $result['ok'] ? 'ok' : 'err', 'text' => $result['text']];

    // Güncel bakiyeleri yeniden yükle.
    $rq = $db->prepare(
        'SELECT players.*, fortress.wood, fortress.stone, fortress.b0 AS fort_level, underworld.soul
         FROM players
         LEFT JOIN fortress   ON fortress.owner   = players.ID
         LEFT JOIN underworld ON underworld.owner = players.ID
         WHERE players.ID = :id LIMIT 1'
    );
    $rq->execute([':id' => (int) $player['ID']]);
    $player = $rq->fetch(PDO::FETCH_ASSOC) ?: $player;
}

// Render için günlük alım özetini $player'a iliştir (index.php sf_shop_render'a bu $player'ı geçer).
if (isset($player) && is_array($player) && isset($player['ID'])) {
    $__dlim = (int) ($SHOP['resources_daily_limit'] ?? 0);
    $player['_daily'] = [];
    if ($__dlim > 0) {
        foreach (array_keys($SHOP['resources']) as $__rk) {
            $player['_daily'][(string) $__rk] = sf_res_bought_today($db, (int) $player['ID'], (string) $__rk);
        }
    }
}

/* ─── Görünüm ────────────────────────────────────────────────────────── */
function sf_shop_render(array $player, array $SHOP, ?array $msg): void
{
    ?>
    <div class="card">
      <h1>Resources</h1>
      <div class="sub">Buy fortress, underworld and blacksmith resources with mushrooms</div>

      <?php if ($msg): ?>
        <div class="msg <?= e($msg['type']) ?>"><?= e($msg['text']) ?></div>
      <?php endif; ?>

      <?php foreach ($SHOP['resources'] as $key => $cfg):
            $cap = sf_res_capacity($key, $player);
            $cur = (int) ($player[$key] ?? 0);
            if ($key === 'metal' || $key === 'arcane') {
                [$m, $a] = sf_shop_blacksmith($player);
                $cur = $key === 'metal' ? $m : $a;
            }
      ?>
        <div style="margin-top:18px">
          <div style="display:flex;align-items:center;gap:9px;border-bottom:1px solid #0003;padding-bottom:7px">
            <img src="img/<?= e($cfg['icon']) ?>" alt="" style="width:26px;height:26px">
            <b style="color:var(--gold2);font-size:14.5px"><?= e($cfg['label']) ?></b>
            <span style="color:var(--muted);font-size:12px">
              you have <?= nf($cur) ?><?= $cap !== null ? ' / ' . nf($cap) . ' (storage)' : '' ?>
              <?php $dl = (int) ($SHOP['resources_daily_limit'] ?? 0); if ($dl > 0): $bt = (int) ($player['_daily'][$key] ?? 0); ?>
                &middot; today <?= nf($bt) ?> / <?= nf($dl) ?>
              <?php endif; ?>
            </span>
          </div>

          <div class="grid">
            <?php
                  $dl2 = (int) ($SHOP['resources_daily_limit'] ?? 0);
                  $bt2 = (int) ($player['_daily'][$key] ?? 0);
                  foreach ($cfg['packs'] as $i => $pack):
                  $afford = (int) $player['mush'] >= (int) $pack['price'];
                  $fits   = $cap === null || $cur + (int) $pack['amount'] <= $cap;
                  $dayOk  = $dl2 <= 0 || $bt2 + (int) $pack['amount'] <= $dl2;
            ?>
              <div class="item">
                <img class="ico" src="img/<?= e($cfg['icon']) ?>" alt="">
                <div class="t"><?= nf((int) $pack['amount']) ?> <?= e($cfg['label']) ?></div>
                <div class="p"><img src="img/mush.png" alt=""><?= nf((int) $pack['price']) ?></div>
                <form method="post">
                  <input type="hidden" name="res" value="<?= e($key) ?>">
                  <input type="hidden" name="pack" value="<?= (int) $i ?>">
                  <button class="buy" type="submit" <?= (!$afford || !$fits || !$dayOk) ? 'disabled' : '' ?>>
                    <?= !$afford ? 'Not enough' : (!$fits ? 'Storage full' : (!$dayOk ? 'Daily limit' : 'Buy')) ?>
                  </button>
                </form>
              </div>
            <?php endforeach; ?>

            <?php if ($cap !== null):
                  $fillQuote = sf_res_fill_quote($cfg, $cap, $cur, $dl2, $bt2);
                  $fillAmount = $fillQuote['amount'];
                  $fillPrice  = $fillQuote['price'];
                  $fillAfford = $fillPrice > 0 && (int) $player['mush'] >= $fillPrice;
                  $fillDisabled = $fillAmount <= 0 || $fillPrice <= 0 || !$fillAfford;
                  $fillTitle = $fillQuote['fills_storage'] ? 'Fill Storage' : "Today's Maximum";
                  $fillButton = $fillQuote['headroom'] <= 0
                      ? 'Storage full'
                      : ($fillAmount <= 0
                          ? 'Daily limit'
                          : ($fillPrice <= 0
                              ? 'Unavailable'
                              : (!$fillAfford
                                  ? 'Not enough'
                                  : ($fillQuote['fills_storage'] ? 'Fill Storage' : "Buy Today's Maximum"))));
            ?>
              <div class="item" style="border-color:rgba(232,196,106,.48)">
                <img class="ico" src="img/<?= e($cfg['icon']) ?>" alt="">
                <div class="t"><?= e($fillTitle) ?></div>
                <?php if ($fillAmount > 0): ?>
                  <div class="d">Add <?= nf($fillAmount) ?> <?= e($cfg['label']) ?></div>
                  <div class="p"><img src="img/mush.png" alt="" style="width:18px;height:18px;vertical-align:middle"> <?= nf($fillPrice) ?></div>
                  <div class="d">
                    <?= $fillQuote['fills_storage']
                        ? 'exactly fills the current ' . nf($cap) . ' storage cap'
                        : 'uses the remaining daily allowance; ' . nf($fillQuote['headroom'] - $fillAmount) . ' storage remains' ?>
                  </div>
                <?php else: ?>
                  <div class="p"><?= $fillQuote['headroom'] <= 0 ? nf($cap) . ' / ' . nf($cap) : '0 available today' ?></div>
                  <div class="d"><?= $fillQuote['headroom'] <= 0 ? 'your current storage is full' : 'the daily purchase limit is reached' ?></div>
                <?php endif; ?>
                <form method="post">
                  <input type="hidden" name="action" value="fill_storage">
                  <input type="hidden" name="res" value="<?= e($key) ?>">
                  <button class="buy" type="submit" <?= $fillDisabled ? 'disabled' : '' ?>><?= e($fillButton) ?></button>
                </form>
              </div>
            <?php endif; ?>
          </div>
        </div>
      <?php endforeach; ?>

      <div class="notice">
        Wood and Stone are limited by your fortress storage — upgrade the storage building to hold more.
        Souls, Metal and Arcane have no storage limit here.
      </div>
    </div>
    <?php
}
