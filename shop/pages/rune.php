<?php
/**
 * shop/pages/rune.php — ARENA RÜN PAKETLERİ (ROADMAP F-8)
 *
 * ★ SAYFA SÖZLEŞMESİ: `shop/index.php` bu dosyayı HTML'den ÖNCE require eder,
 *   çıktıyı `sf_shop_render()` çağırarak alır (D-50 EK-3).
 *
 * ★★ BÜYÜK SAYI UYARISI: `players.arena_rune` VARCHAR'da büyük sayı tutar.
 *   `arena_rune = arena_rune + :n` gibi SQL toplaması YAZILMAZ — MySQL değeri
 *   DOUBLE'a çevirip hassasiyet kaybeder ve rünler sessizce bozulur. Toplama
 *   PHP'de oyunun kendi `Misc::addBigIntStrings()`'iyle yapılır.
 *
 * ★★ TAVAN (kullanıcı bildirdi 2026-07-21: "2000 alıyorum ama 1000'i geçmiyor"):
 *   Rünün İŞE YARAR sınırı `settings.php` → `$arena_rune_math_cap` (varsayılan 1000).
 *   `Misc::getArenaRuneForMath()` bu sınırın üstünü kırpar; kırpılmış değer HEM
 *   ekranda gösterilen sayı HEM üretim bonusudur:
 *       bonus = kırpılmış_rün / 100 × 5   →   üretim = ... × bonus
 *   Yani sınır üstü rün TAMAMEN işlevsizdir. Bu sayfa artık:
 *     · tavanı aşan paket SATMAZ (sunucu tarafında da engellenir)
 *     · kalan boşluğa sığmayan paketleri gizler
 *     · boşluk küçükse "tam doldur" seçeneği sunar
 *
 * ⚠️ `renew = 1`: oyuncu oyundayken rün sayacı tazelensin.
 */

declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/sf/misc.php';

/** İşe yarar rün tavanı — Misc::getArenaRuneForMath() ile AYNI kaynak. */
if (!function_exists('sf_rune_cap')) {
function sf_rune_cap(): int
{
    return max(1, (int) ($GLOBALS['arena_rune_math_cap'] ?? 1000));
}

/** Oyuncunun rünü (ham, büyük sayı olabilir) → tamsayı, tavana kırpılmadan. */
function sf_rune_owned(array $player): int
{
    $raw = Misc::normalizeUnsignedIntString((string) ($player['arena_rune'] ?? '0'));
    // Tavanın çok üstündeki değerler için bile güvenli: 10 hane üstünü tavan say.
    return (strlen($raw) > 10) ? PHP_INT_MAX : (int) $raw;
}

/** Tavana kadar kalan boşluk. */
function sf_rune_headroom(array $player): int
{
    return max(0, sf_rune_cap() - sf_rune_owned($player));
}

/** Tam doldurma fiyatı (kalan boşluk × birim fiyat, yukarı yuvarlanır). */
function sf_rune_fill_price(array $SHOP, int $headroom): int
{
    $unit = (float) ($SHOP['rune']['fill_price_per_rune'] ?? 0.4);
    return max(1, (int) ceil($headroom * $unit));
}
}

/* ═══ POST — include zamanında, fonksiyonun DIŞINDA ═════════════════════ */

$pid = (int) $player['ID'];

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST'
    && in_array($_POST['action'] ?? '', ['buyrune', 'fillrune'], true)) {

    $cap      = sf_rune_cap();
    $owned    = sf_rune_owned($player);
    $headroom = max(0, $cap - $owned);
    $isFill   = ($_POST['action'] === 'fillrune');

    if ($isFill) {
        $amount = $headroom;
        $price  = sf_rune_fill_price($SHOP, $headroom);
    } else {
        $pack   = $SHOP['rune']['packs'][(int) ($_POST['pack'] ?? 0)] ?? null;
        $amount = $pack ? (int) $pack['amount'] : 0;
        $price  = $pack ? (int) $pack['price'] : 0;
    }

    if (!$isFill && $amount <= 0) {
        $msg = ['type' => 'err', 'text' => 'Unknown pack.'];
    } elseif ($headroom <= 0) {
        $msg = ['type' => 'err', 'text' => 'You already have the maximum of ' . nf($cap) . ' runes.'];
    } elseif ($amount > $headroom) {
        /* ★ TAVAN KORUMASI: kullanılamayacak rün SATILMAZ. */
        $msg = ['type' => 'err', 'text' => 'That pack would go over the ' . nf($cap)
            . ' rune limit — you can only take ' . nf($headroom) . ' more.'];
    } elseif ((int) $player['mush'] < $price) {
        $msg = ['type' => 'err', 'text' => 'You need ' . nf($price - (int) $player['mush']) . ' more mushrooms.'];
    } else {
        /* Güncel değeri OKU → PHP'de büyük-sayı toplaması → sonucu YAZ.
           `arena_rune = :old` koşulu araya giren başka bir yazımı iptal eder. */
        $cur = $db->prepare('SELECT arena_rune FROM players WHERE ID = :id');
        $cur->execute([':id' => $pid]);
        $curRune = (string) ($cur->fetchColumn() ?: '0');
        $newRune = Misc::addBigIntStrings($curRune, (string) $amount);

        $st = $db->prepare('UPDATE players SET mush = mush - :p, arena_rune = :r, renew = 1
                            WHERE ID = :id AND mush >= :p2 AND arena_rune = :old');
        $st->execute([':p' => $price, ':p2' => $price, ':r' => $newRune,
                      ':old' => $curRune, ':id' => $pid]);

        if ($st->rowCount() === 1) {
            $msg = ['type' => 'ok', 'text' => '+' . nf($amount) . ' runes added.'];
            $player['mush']       = (int) $player['mush'] - $price;
            $player['arena_rune'] = $newRune;
        } else {
            $msg = ['type' => 'err', 'text' => 'Purchase failed, please try again.'];
        }
    }
}

/* ═══ Çıktı ═════════════════════════════════════════════════════════════ */
if (!function_exists('sf_shop_render')) {
function sf_shop_render(array $player, array $SHOP, ?array $msg): void
{
    $cap      = sf_rune_cap();
    $owned    = sf_rune_owned($player);
    $headroom = max(0, $cap - $owned);
    $mush     = (int) ($player['mush'] ?? 0);
    $full     = ($headroom <= 0);
    /* Bonus, oyunun kendi formülü: kırpılmış rün / 100 × 5 (sf/account.php:567) */
    $bonus    = max(1, (int) round((min($owned, $cap) / 100) * 5));

    /* Boşluğa SIĞAN paketler — sığmayan gösterilmez (oyuncu boşa tıklamasın). */
    $fitting = array_filter($SHOP['rune']['packs'], fn($p) => (int) $p['amount'] <= $headroom);
    /* Tam doldurma: boşluk var ama en küçük paket bile sığmıyorsa asıl işe yarayan seçenek. */
    $fillPrice = $full ? 0 : sf_rune_fill_price($SHOP, $headroom);
    ?>
    <div class="card">
      <h1>Arena Runes</h1>
      <div class="sub">Boosts your arena manager production</div>

      <?php if ($msg !== null): ?>
        <div class="msg <?= e($msg['type']) ?>" style="margin-top:12px"><?= e($msg['text']) ?></div>
      <?php endif; ?>

      <div class="grid" style="margin-top:12px">
        <div class="item">
          <img class="ico" src="img/rune.png" alt="">
          <div class="t">Your runes</div>
          <div class="p" style="color:<?= $full ? '#7bbf6a' : 'var(--gf-gold-bright)' ?>">
            <?= nf(min($owned, $cap)) ?> / <?= nf($cap) ?>
          </div>
          <div class="d"><?= $full ? 'at maximum' : nf($headroom) . ' more possible' ?></div>
        </div>
        <div class="item">
          <img class="ico" src="img/arena.png" alt="">
          <div class="t">Production bonus</div>
          <div class="p">&times;<?= nf($bonus) ?></div>
          <div class="d">max &times;<?= nf((int) round(($cap / 100) * 5)) ?> at the limit</div>
        </div>
        <div class="item">
          <img class="ico" src="img/mush.png" alt="">
          <div class="t">Your mushrooms</div>
          <div class="p"><?= nf($mush) ?></div>
          <div class="d">used to buy runes</div>
        </div>
      </div>
    </div>

    <?php /* N-6: rün TÜRLERİ görseli. `shop/img/runes/` altındaki dört ikon
             projede duruyordu ama hiçbir yerde kullanılmıyordu; oyuncuya
             "rünler ne işe yarar" sorusunun görsel cevabını veriyorlar. */ ?>
    <style>
    .runetypes{display:grid;grid-template-columns:repeat(auto-fit,minmax(96px,1fr));gap:10px;margin-top:10px}
    .rt{text-align:center;padding:10px 6px;border-radius:8px;
      background:linear-gradient(180deg,rgba(20,65,79,.42),rgba(10,34,43,.52));
      border:1px solid rgba(232,196,106,.20)}
    .rt img{width:44px;height:44px;object-fit:contain;display:block;margin:0 auto 6px;
      filter:drop-shadow(0 2px 6px rgba(0,0,0,.55))}
    .rt span{font-size:11px;color:var(--gf-dim);letter-spacing:.3px}
    </style>
    <h2 style="margin-top:18px">What runes boost</h2>
    <div class="card" style="max-width:none">
      <div class="runetypes">
        <?php foreach ([
            'exp.png'   => 'Experience',
            'gold.png'  => 'Gold',
            'honor.png' => 'Honor',
            'stats.png' => 'Attributes',
        ] as $f => $lbl): ?>
          <div class="rt">
            <img src="img/runes/<?= e($f) ?>" alt="" loading="lazy">
            <span><?= e($lbl) ?></span>
          </div>
        <?php endforeach; ?>
      </div>
    </div>

    <h2 style="margin-top:18px">Buy runes</h2>
    <div class="card">
      <?php if ($full): ?>
        <div class="d" style="text-align:center;padding:8px 0">
          You are at the maximum of <b><?= nf($cap) ?></b> runes. Anything above this limit
          would not count towards your production bonus, so there is nothing to buy.
        </div>
      <?php else: ?>
        <div class="d" style="text-align:center;padding:4px 0 10px">
          You can take <b><?= nf($headroom) ?></b> more rune<?= $headroom === 1 ? '' : 's' ?>
          before reaching the limit.
        </div>

        <?php foreach ($fitting as $id => $pack):
              $price = (int) $pack['price'];
              $amt   = (int) $pack['amount']; ?>
          <form method="post" style="margin:0 0 10px">
            <input type="hidden" name="action" value="buyrune">
            <input type="hidden" name="pack" value="<?= (int) $id ?>">
            <div>
              <button type="submit" <?= $mush >= $price ? '' : 'disabled' ?>>
                <?php if ($mush >= $price): ?>
                  <?= nf($amt) ?> runes — <?= nf($price) ?> mushrooms
                <?php else: ?>
                  <?= nf($amt) ?> runes — need <?= nf($price - $mush) ?> more mushrooms
                <?php endif; ?>
              </button>
            </div>
          </form>
        <?php endforeach; ?>

        <?php /* Kalan boşluk hiçbir pakete denk gelmiyorsa TAM DOLDUR seçeneği.
                 Ayrıca paketler sığsa bile tam doldurma her zaman kullanışlıdır. */ ?>
        <form method="post" style="margin:0">
          <input type="hidden" name="action" value="fillrune">
          <div>
            <button type="submit" <?= $mush >= $fillPrice ? '' : 'disabled' ?>>
              <?php if ($mush >= $fillPrice): ?>
                Fill to <?= nf($cap) ?> — <?= nf($headroom) ?> runes for <?= nf($fillPrice) ?> mushrooms
              <?php else: ?>
                Fill to <?= nf($cap) ?> — need <?= nf($fillPrice - $mush) ?> more mushrooms
              <?php endif; ?>
            </button>
          </div>
        </form>

        <?php if (!$fitting): ?>
          <div class="d" style="text-align:center;padding:10px 0 0">
            No pack fits in the remaining <b><?= nf($headroom) ?></b> runes — use
            <b>Fill to <?= nf($cap) ?></b> above.
          </div>
        <?php endif; ?>
      <?php endif; ?>
    </div>

    <div class="d" style="margin-top:14px;line-height:1.6">
      Runes raise your arena manager production. Only the first <b><?= nf($cap) ?></b> runes count —
      anything above that is ignored by the game, so the shop will never sell you more than you
      can use. Larger packs cost less per rune.
    </div>
    <?php
}
}
