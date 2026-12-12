<?php
declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/sf/misc.php';

require_once dirname(__DIR__, 2) . '/sf/ArenaHelper.php';

$pid = (int) $player['ID'];
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && ($_POST['action'] ?? '') === 'buyrune') {
    $pack = $SHOP['rune']['packs'][(int) ($_POST['pack'] ?? 0)] ?? null;
    $amount = (int) ($pack['amount'] ?? 0);
    $price = (int) ($pack['price'] ?? 0);
    if ($amount <= 0 || $price <= 0) {
        $msg = ['type' => 'err', 'text' => 'Unknown pack.'];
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
    $owned = Misc::getArenaRuneForMath($player['arena_rune'] ?? '0');
    $mush = (int) ($player['mush'] ?? 0);
    $bonus = ArenaHelper::runeMultiplier($owned);
    $format = static fn(string $digits): string => preg_replace('/(?<=\d)(?=(\d{3})+$)/', ',', $digits);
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
          <div class="p" style="overflow-wrap:anywhere"><?= $format($owned) ?></div>
        </div>
        <div class="item">
          <img class="ico" src="img/arena.png" alt="">
          <div class="t">Production bonus</div>
          <div class="p" style="overflow-wrap:anywhere">&times;<?= $format($bonus) ?></div>
          <div class="d">+1 to the multiplier for every 20 runes</div>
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
        <?php foreach ($SHOP['rune']['packs'] as $id => $pack):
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

    </div>
    <div class="sub">All runes count toward production. Larger packs cost less per rune.</div>
    <?php
}
}
