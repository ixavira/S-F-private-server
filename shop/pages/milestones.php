<?php
/**
 * shop/pages/milestones.php — DONATION MILESTONES
 *
 * Kullanıcı isteği (ROADMAP Web Shop md.7): "Oyuncu mantar satın aldıkça ilerleyen
 * milestone çubuğu; kilitli ödüller açılıp talep edilir (claim). Ödül miktarları
 * server ekonomisine göre ayarlanacak."
 *
 * İLERLEME KAYNAĞI: `sf/contributions.php` → sf_contrib_total()
 *   İki ödeme yolu vardır ve AYRI tablolara yazarlar:
 *     kripto       → shop_orders.granted_at > 0
 *     hediye kartı → rewarble_codes.status = 'approved'
 *   ⚠️ 'pending' siparişler SAYILMAZ — ödenmemiş sipariş ödül kazandırmamalı.
 *
 * ÖDÜL VERME GÜVENLİĞİ:
 *   Claim kaydı `shop_donation_claims` tablosunda; PRIMARY KEY (player_id, tier).
 *   Aynı kademe iki kez talep edilirse INSERT çakışır → ödül İKİ KEZ VERİLMEZ.
 *   Bu yüzden önce claim satırı yazılır, sonra ödül eklenir (ters sıra çift ödül riski taşır).
 *
 * ⚠️ ALTIN BİRİM TUZAĞI (D-20): `players.silver` altını 100 KATIYLA tutar.
 *    Config'deki `gold` değerleri ALTIN cinsinden; DB'ye yazarken ×100 yapılır.
 */

declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/sf/contributions.php';

if (!function_exists('sf_ms_ensure_schema')) {
function sf_ms_ensure_schema(PDO $db): void
{
    try {
        $db->exec("CREATE TABLE IF NOT EXISTS shop_donation_claims (
            player_id INT UNSIGNED NOT NULL,
            tier INT NOT NULL,
            claimed_at BIGINT NOT NULL DEFAULT 0,
            PRIMARY KEY (player_id, tier)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    } catch (Throwable $e) {
        // Şema zaten varsa sorun değil.
    }
}

/**
 * Onaylanmış (teslim edilmiş) toplam bağış.
 *
 * ⚠️ Eskiden burada `shop_orders … status='granted'` sorgusu vardı ve HEDİYE KARTI
 *    ödemelerini kaçırıyordu: Rewarble siparişi `giftcard` durumunda kalır, teslimi
 *    `sf_rw_approve()` yapar. 10 EUR'luk onaylı bir alım çubuğu hiç oynatmıyordu.
 *    Toplam artık tek kaynaktan okunur (kripto + hediye kartı): sf/contributions.php
 */
function sf_ms_donated(PDO $db, int $pid): float
{
    return sf_contrib_total($db, $pid);
}

/** Talep edilmiş kademe indeksleri. @return array<int,bool> */
function sf_ms_claimed(PDO $db, int $pid): array
{
    sf_ms_ensure_schema($db);
    $out = [];
    try {
        $q = $db->prepare('SELECT tier FROM shop_donation_claims WHERE player_id = :p');
        $q->execute([':p' => $pid]);
        foreach ($q->fetchAll(PDO::FETCH_COLUMN) as $t) $out[(int) $t] = true;
    } catch (Throwable $e) {
        // yoksay
    }
    return $out;
}

/** Altın → silver (DB birimi). D-20: silver = altın × 100. */
function sf_ms_gold_to_silver(int $gold): int { return $gold * 100; }
}

/* ─── Talep (claim) ───────────────────────────────────────────────────── */
$pid   = (int) $player['ID'];
$conf  = $SHOP['donation_milestones'];
$tiers = $conf['tiers'];

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'claim') {
    $tier = (int) ($_POST['tier'] ?? -1);

    sf_ms_ensure_schema($db);
    $donated = sf_ms_donated($db, $pid);
    $claimed = sf_ms_claimed($db, $pid);

    if (!isset($tiers[$tier])) {
        $msg = ['type' => 'err', 'text' => 'Unknown milestone.'];
    } elseif (isset($claimed[$tier])) {
        $msg = ['type' => 'err', 'text' => 'You already claimed this milestone.'];
    } elseif ($donated + 0.001 < (float) $tiers[$tier]['eur']) {
        $msg = ['type' => 'err', 'text' => 'Not reached yet.'];
    } else {
        $t = $tiers[$tier];
        try {
            $db->beginTransaction();

            // ★ ÖNCE claim kaydı: PRIMARY KEY çakışırsa ödül HİÇ verilmez.
            //   (Ödülü önce verip sonra kaydetmek çift ödül riski taşır.)
            $ins = $db->prepare('INSERT INTO shop_donation_claims (player_id, tier, claimed_at)
                                 VALUES (:p, :t, :now)');
            $ins->execute([':p' => $pid, ':t' => $tier, ':now' => time()]);

            $addMush = max(0, (int) ($t['mush'] ?? 0));
            $addGold = max(0, (int) ($t['gold'] ?? 0));
            $db->prepare('UPDATE players SET mush = mush + :m, silver = silver + :s, renew = 1 WHERE ID = :id')
               ->execute([':m' => $addMush, ':s' => sf_ms_gold_to_silver($addGold), ':id' => $pid]);

            $db->commit();

            $player['mush']   = (int) $player['mush'] + $addMush;
            $player['silver'] = (int) $player['silver'] + sf_ms_gold_to_silver($addGold);

            $parts = [];
            if ($addMush) $parts[] = nf($addMush) . ' mushrooms';
            if ($addGold) $parts[] = nf($addGold) . ' gold';
            $msg = ['type' => 'ok', 'text' => 'Claimed: ' . (implode(' + ', $parts) ?: 'nothing') . '.'];
        } catch (Throwable $ex) {
            if ($db->inTransaction()) $db->rollBack();
            // Çakışma = başka bir istek aynı kademeyi zaten aldı.
            $msg = ['type' => 'err', 'text' => 'Already claimed (or claim failed).'];
        }
    }
}

/* ─── Görünüm ─────────────────────────────────────────────────────────── */
if (!function_exists('sf_shop_render')) {
function sf_shop_render(array $player, array $SHOP, ?array $msg): void
{
    global $db;
    $pid   = (int) $player['ID'];
    $conf  = $SHOP['donation_milestones'];
    $tiers = $conf['tiers'];
    $cur   = (string) ($conf['currency'] ?? 'EUR');

    $donated = sf_ms_donated($db, $pid);
    $claimed = sf_ms_claimed($db, $pid);

    $maxEur  = (float) end($tiers)['eur'];
    $pct     = $maxEur > 0 ? min(100, ($donated / $maxEur) * 100) : 0;
    $reached = 0;
    foreach ($tiers as $t) if ($donated + 0.001 >= (float) $t['eur']) $reached++;
    ?>
    <h1>Donation Milestones</h1>
    <div class="sub">Every confirmed purchase counts toward the next reward</div>

    <?php if ($msg !== null): ?>
      <div class="msg <?= e($msg['type']) ?>" style="margin-top:12px"><?= e($msg['text']) ?></div>
    <?php endif; ?>

    <div class="grid" style="margin-top:12px">
      <div class="item">
        <img class="ico" src="img/mush.png" alt="">
        <div class="t">Total donated</div>
        <div class="p"><?= nf($donated, 2) ?> <?= e($cur) ?></div>
        <div class="d">confirmed payments only</div>
      </div>
      <div class="item">
        <img class="ico" src="img/oneclaim.png" alt="">
        <div class="t">Milestones reached</div>
        <div class="p"><?= $reached ?> / <?= count($tiers) ?></div>
        <div class="d"><?= count($claimed) ?> claimed</div>
      </div>
      <div class="item">
        <img class="ico" src="img/gift_premium.png" alt="">
        <div class="t">Next milestone</div>
        <?php $next = $tiers[$reached] ?? null; ?>
        <div class="p"><?= $next ? nf((float) $next['eur'], 2) . ' ' . e($cur) : 'all done' ?></div>
        <div class="d"><?= $next ? nf(max(0, (float) $next['eur'] - $donated), 2) . ' ' . e($cur) . ' to go' : 'nothing left' ?></div>
      </div>
    </div>

    <!-- İlerleme çubuğu -->
    <div style="margin-top:16px;height:14px;border:1px solid var(--gf-line);border-radius:7px;
                background:rgba(0,0,0,.35);overflow:hidden">
      <div style="height:100%;width:<?= number_format($pct, 2, '.', '') ?>%;
                  background:linear-gradient(90deg,#1a5163,var(--gf-gold));"></div>
    </div>
    <div class="d" style="margin-top:5px;text-align:right">
      <?= nf($donated, 2) ?> / <?= nf($maxEur, 2) ?> <?= e($cur) ?>
    </div>

    <h2 style="margin-top:18px">Rewards</h2>
    <div class="grid">
      <?php foreach ($tiers as $ix => $t): ?>
        <?php
          $isReached = $donated + 0.001 >= (float) $t['eur'];
          $isClaimed = isset($claimed[$ix]);
          $parts = [];
          if (!empty($t['mush'])) $parts[] = nf((int) $t['mush']) . ' 🍄';
          if (!empty($t['gold'])) $parts[] = nf((int) $t['gold']) . ' gold';
        ?>
        <div class="item" style="<?= $isReached ? '' : 'opacity:.55' ?>">
          <img class="ico" src="img/<?= !empty($t['gold']) ? 'gold.png' : 'mush.png' ?>" alt="">
          <div class="t"><?= nf((float) $t['eur'], 2) ?> <?= e($cur) ?></div>
          <div class="p"><?= implode('<br>', $parts) ?: '&mdash;' ?></div>
          <?php if ($isClaimed): ?>
            <div class="d" style="color:var(--gf-ok)">claimed</div>
          <?php elseif (!$isReached): ?>
            <div class="d">locked</div>
          <?php else: ?>
            <form method="post" style="margin-top:auto">
              <input type="hidden" name="action" value="claim">
              <input type="hidden" name="tier" value="<?= (int) $ix ?>">
              <button type="submit">Claim</button>
            </form>
          <?php endif; ?>
        </div>
      <?php endforeach; ?>
    </div>

    <div class="d" style="margin-top:14px;line-height:1.6">
      Only payments that finished and were delivered count &mdash; a pending invoice does not move
      the bar. Milestones are permanent: once claimed they stay claimed, and your total never resets.
    </div>
    <?php
}
}
