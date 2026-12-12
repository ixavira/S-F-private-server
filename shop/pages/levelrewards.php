<?php
/**
 * shop/pages/levelrewards.php — LEVEL MILESTONES (seviye ödülleri)
 *
 * Liste md.23: *"Level Milestone'ları olacak 1000 lvl'e kadar. Server ekonomisine
 * uygun şekilde Mushroom claimlenebilecek TEK SEFERLİK."*
 *
 * ⚠️ `milestones.php` İLE KARIŞTIRMA. O sayfa BAĞIŞ kademesidir (oyuncunun
 *    harcadığı para); burası KARAKTERİN SEVİYESİ. İkisi ayrı tablo kullanır ve
 *    birbirinin claim'ini görmez. Adlarının benzemesi tek ortak yanları.
 *
 * ═══ SEVİYE NEREDEN OKUNUYOR ═══
 * ⚠️ `$player['lvl']` DEĞİL, her istekte DB'den TAZE. Sayfa açıkken oyuncu
 *    seviye atlayabilir; dizi o anın fotoğrafı. Aynı hata lonca 24-saat
 *    kapısında da yaşanmıştı (D-197): değer `$playerData`dan okununca bayat
 *    kalıyordu. Ekstra sorgu seyrek bir sayfada önemsiz.
 *
 * ═══ ÇİFT ÖDÜL KORUMASI ═══
 * `shop_level_claims` → PRIMARY KEY (player_id, lvl). Önce claim satırı yazılır,
 * SONRA ödül eklenir; ters sıra çift ödül riski taşır (iki eşzamanlı istek).
 *
 * ⚠️ Anahtar KADEME İNDEKSİ DEĞİL SEVİYE. `milestones.php` indeks kullanıyor;
 *    burada bilerek farklı: ayarlardaki listenin ortasına yeni bir kademe
 *    eklenirse indeksler kayar ve alınmış ödüller yeniden alınabilir hâle
 *    gelirdi. Seviye sabit bir kimlik.
 */

declare(strict_types=1);

if (!function_exists('sf_lvlms_ensure_schema')) {
function sf_lvlms_ensure_schema(PDO $db): void
{
    static $yapildi = false;
    if ($yapildi) { return; }
    $yapildi = true;
    try {
        $db->exec("CREATE TABLE IF NOT EXISTS shop_level_claims (
            player_id INT UNSIGNED NOT NULL,
            lvl INT NOT NULL,
            claimed_at BIGINT NOT NULL DEFAULT 0,
            PRIMARY KEY (player_id, lvl)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    } catch (Throwable $e) {
        // Şema zaten varsa sorun değil.
    }
}

/** Oyuncunun GÜNCEL seviyesi — diziden değil DB'den (bkz. dosya başı). */
function sf_lvlms_level(PDO $db, int $pid): int
{
    try {
        $st = $db->prepare('SELECT lvl FROM players WHERE ID = :p');
        $st->execute([':p' => $pid]);
        return (int) $st->fetchColumn();
    } catch (Throwable $e) {
        return 0;
    }
}

/** Talep edilmiş seviyeler. @return array<int,bool> */
function sf_lvlms_claimed(PDO $db, int $pid): array
{
    sf_lvlms_ensure_schema($db);
    $out = [];
    try {
        $q = $db->prepare('SELECT lvl FROM shop_level_claims WHERE player_id = :p');
        $q->execute([':p' => $pid]);
        foreach ($q->fetchAll(PDO::FETCH_COLUMN) as $l) { $out[(int) $l] = true; }
    } catch (Throwable $e) {
        // yoksay — kademeler kilitli görünür, ödül İKİ KEZ verilmez (PK korur)
    }
    return $out;
}

/** Seviyeye karşılık gelen kademeyi bulur, yoksa null. */
function sf_lvlms_tier(array $tiers, int $lvl): ?array
{
    foreach ($tiers as $t) {
        if ((int) $t['lvl'] === $lvl) { return $t; }
    }
    return null;
}
}

/* ─── Talep (claim) ───────────────────────────────────────────────────── */
$pid   = (int) $player['ID'];
$tiers = $SHOP['level_milestones']['tiers'];

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'claim') {
    $wantLvl = (int) ($_POST['lvl'] ?? -1);

    sf_lvlms_ensure_schema($db);
    $myLvl   = sf_lvlms_level($db, $pid);
    $claimed = sf_lvlms_claimed($db, $pid);
    $tier    = sf_lvlms_tier($tiers, $wantLvl);

    if ($tier === null) {
        $msg = ['type' => 'err', 'text' => 'Unknown milestone.'];
    } elseif (isset($claimed[$wantLvl])) {
        $msg = ['type' => 'err', 'text' => 'You already claimed this milestone.'];
    } elseif ($myLvl < $wantLvl) {
        $msg = ['type' => 'err', 'text' => 'You have not reached level ' . nf($wantLvl) . ' yet.'];
    } else {
        try {
            $db->beginTransaction();

            // ★ ÖNCE claim kaydı: PRIMARY KEY çakışırsa ödül HİÇ verilmez.
            $db->prepare('INSERT INTO shop_level_claims (player_id, lvl, claimed_at)
                          VALUES (:p, :l, :now)')
               ->execute([':p' => $pid, ':l' => $wantLvl, ':now' => time()]);

            $addMush = max(0, (int) ($tier['mush'] ?? 0));
            /* `renew = 1`: oyun istemcisi mantar sayısını bir sonraki istekte
               tazelesin — yoksa oyuncu ödülü aldığı hâlde eski sayıyı görür. */
            $db->prepare('UPDATE players SET mush = mush + :m, renew = 1 WHERE ID = :id')
               ->execute([':m' => $addMush, ':id' => $pid]);

            $db->commit();

            $player['mush'] = (int) $player['mush'] + $addMush;
            $msg = ['type' => 'ok', 'text' => 'Claimed: ' . nf($addMush) . ' mushrooms for level ' . nf($wantLvl) . '.'];
        } catch (Throwable $ex) {
            if ($db->inTransaction()) { $db->rollBack(); }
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
    $tiers = $SHOP['level_milestones']['tiers'];

    $myLvl   = sf_lvlms_level($db, $pid);
    $claimed = sf_lvlms_claimed($db, $pid);

    $maxLvl  = (int) end($tiers)['lvl'];
    $pct     = $maxLvl > 0 ? min(100, ($myLvl / $maxLvl) * 100) : 0;

    $reached = 0;
    $hazir   = 0;   // ulaşıldı ama HENÜZ ALINMADI — sayfanın asıl bilgisi bu
    $toplam  = 0;
    foreach ($tiers as $t) {
        $toplam += (int) $t['mush'];
        if ($myLvl >= (int) $t['lvl']) {
            $reached++;
            if (!isset($claimed[(int) $t['lvl']])) { $hazir++; }
        }
    }
    $next = null;
    foreach ($tiers as $t) {
        if ($myLvl < (int) $t['lvl']) { $next = $t; break; }
    }
    ?>
    <h1>Level Rewards</h1>
    <div class="sub">One-time mushroom rewards for reaching a level &mdash; all the way to 1000</div>

    <?php if ($msg !== null): ?>
      <div class="msg <?= e($msg['type']) ?>" style="margin-top:12px"><?= e($msg['text']) ?></div>
    <?php endif; ?>

    <div class="grid" style="margin-top:12px">
      <div class="item">
        <img class="ico" src="img/events/event_icon_xp.png" alt="">
        <div class="t">Your level</div>
        <div class="p"><?= nf($myLvl) ?></div>
        <div class="d"><?= $reached ?> / <?= count($tiers) ?> milestones reached</div>
      </div>
      <div class="item">
        <img class="ico" src="img/oneclaim.png" alt="">
        <div class="t">Ready to claim</div>
        <div class="p"><?= nf($hazir) ?></div>
        <div class="d"><?= count($claimed) ?> already claimed</div>
      </div>
      <div class="item">
        <img class="ico" src="img/mush.png" alt="">
        <div class="t">Next milestone</div>
        <div class="p"><?= $next ? 'Level ' . nf((int) $next['lvl']) : 'all done' ?></div>
        <div class="d"><?= $next
            ? nf(max(0, (int) $next['lvl'] - $myLvl)) . ' levels to go &middot; ' . nf((int) $next['mush']) . ' 🍄'
            : 'nothing left' ?></div>
      </div>
    </div>

    <!-- İlerleme çubuğu -->
    <div style="margin-top:16px;height:14px;border:1px solid var(--gf-line);border-radius:7px;
                background:rgba(0,0,0,.35);overflow:hidden">
      <div style="height:100%;width:<?= number_format($pct, 2, '.', '') ?>%;
                  background:linear-gradient(90deg,#1a5163,var(--gf-gold));"></div>
    </div>
    <div class="d" style="margin-top:5px;text-align:right">
      Level <?= nf($myLvl) ?> / <?= nf($maxLvl) ?>
    </div>

    <h2 style="margin-top:18px">Milestones</h2>
    <div class="grid">
      <?php foreach ($tiers as $t): ?>
        <?php
          $lvl       = (int) $t['lvl'];
          $isReached = $myLvl >= $lvl;
          $isClaimed = isset($claimed[$lvl]);
        ?>
        <div class="item" style="<?= $isReached ? '' : 'opacity:.55' ?>">
          <img class="ico" src="img/mush.png" alt="">
          <div class="t">Level <?= nf($lvl) ?></div>
          <div class="p"><?= nf((int) $t['mush']) ?> 🍄</div>
          <?php if ($isClaimed): ?>
            <div class="d" style="color:var(--gf-ok)">claimed</div>
          <?php elseif (!$isReached): ?>
            <div class="d"><?= nf($lvl - $myLvl) ?> levels to go</div>
          <?php else: ?>
            <form method="post" style="margin-top:auto">
              <input type="hidden" name="action" value="claim">
              <input type="hidden" name="lvl" value="<?= $lvl ?>">
              <button type="submit">Claim</button>
            </form>
          <?php endif; ?>
        </div>
      <?php endforeach; ?>
    </div>

    <div class="d" style="margin-top:14px;line-height:1.6">
      Each milestone can be claimed <b>once per character</b> and never expires &mdash; if you pass
      several at once they all stay waiting for you here. Reaching level <?= nf($maxLvl) ?> pays out
      <?= nf($toplam) ?> 🍄 in total.
    </div>
    <?php
}
}
