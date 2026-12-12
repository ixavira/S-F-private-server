<?php
/**
 * shop/pages/giveaway.php — GIVEAWAY (liste md.22)
 *
 * Kullanıcı: *"Webshopa Giveaway kısmı eklemek istiyorum EN ÜSTTE, ama herhangi
 * bir giveaway olmadığında devredışı olacak."*
 *
 * İki bölüm var ve ikisi BAĞIMSIZ görünür:
 *   1. AÇIK GIVEAWAY — katılım ekranı (yoksa hiç çizilmez)
 *   2. ÖDÜL CÜZDANI  — kazanılmış ama çekilmemiş ödüller
 *
 * ⚠️ CÜZDAN, GIVEAWAY BİTTİKTEN SONRA DA ERİŞİLEBİLİR OLMALI. Menü öğesi bu
 *    yüzden "açık giveaway VAR **ya da** cüzdanda ödül var" koşuluyla çiziliyor
 *    (`menu/config.php` → `menu_giveaway_visible`). Yalnız "açık giveaway"e
 *    bağlansaydı çekiliş biter bitmez kazananlar ödülüne ulaşamazdı.
 *
 * ⚠️ ÇEKİRDEK BURADA DEĞİL: `sf/giveaway.php`. Katılım ve çekim ATOMİK, çekiliş
 *    tek sefer çalışır, ödül `sf/rewards.php` üzerinden verilir.
 *
 * ⚠️ SAYFA SÖZLEŞMESİ: çıktı DOĞRUDAN basılmaz, `sf_shop_render()` tanımlanır.
 *    POST işlemleri include zamanında, fonksiyonun DIŞINDA çalışır.
 */

declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/sf/giveaway.php';

$pid = (int) $player['ID'];

/* ─── Katılım ─────────────────────────────────────────────────────────── */
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && ($_POST['action'] ?? '') === 'gwjoin') {
    $r = sf_gw_join($db, (int) ($_POST['id'] ?? 0), $pid);
    $msg = $r['ok']
        ? ['type' => 'ok', 'text' => 'You are in! Winners are drawn when the giveaway ends.']
        : ['type' => 'err', 'text' => $r['error']];
    /* Mantar harcandıysa ekrandaki sayaç tazelensin. */
    $st = $db->prepare('SELECT mush FROM players WHERE ID = :id');
    $st->execute([':id' => $pid]);
    if (($m = $st->fetchColumn()) !== false) { $player['mush'] = (int) $m; }
}

/* ─── Cüzdandan çekme ─────────────────────────────────────────────────── */
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && ($_POST['action'] ?? '') === 'gwclaim') {
    /* Oyuncu tek tür seçtiyse (ör. "sadece Legendary Items") onu geçir; yoksa null. */
    $only = isset($_POST['type']) && $_POST['type'] !== '' ? (string) $_POST['type'] : null;
    $r = sf_gw_claim($db, (int) ($_POST['win'] ?? 0), $pid, null, $only);
    if ($r['ok']) {
        $text = 'Claimed: ' . implode(' · ', $r['given']) . '.';
        /* Kısmi çekimde kalanı açıkça söyle — oyuncu yer açıp tekrar gelsin. */
        if (!empty($r['partial']) && !empty($r['remaining'])) {
            $text .= ' Your inventory could not take everything — the rest is still in your'
                   . ' wallet, collect it after making room: ' . sf_reward_summary($r['remaining']) . '.';
        }
        $msg = ['type' => 'ok', 'text' => $text];
    } else {
        $msg = ['type' => 'err', 'text' => $r['error']];
    }
    $st = $db->prepare('SELECT mush, silver FROM players WHERE ID = :id');
    $st->execute([':id' => $pid]);
    if ($fresh = $st->fetch(PDO::FETCH_ASSOC)) { $player = array_merge($player, $fresh); }
}

/* ═══ Çıktı ════════════════════════════════════════════════════════════ */
if (!function_exists('sf_shop_render')) {
function sf_shop_render(array $player, array $SHOP, ?array $msg): void
{
    global $db;
    $pid    = (int) $player['ID'];
    $now    = time();
    $gw     = sf_gw_active($db, $now);
    $wallet = sf_gw_wallet($db, $pid);

    /** Kalan süreyi okunur yazar. */
    $kalan = static function (int $bitis) use ($now): string {
        $s = max(0, $bitis - $now);
        if ($s <= 0)      { return 'ending now'; }
        if ($s < 3600)    { return (int) ceil($s / 60) . ' min left'; }
        if ($s < 86400)   { return (int) floor($s / 3600) . ' h left'; }
        return (int) floor($s / 86400) . ' day' . ((int) floor($s / 86400) === 1 ? '' : 's') . ' left';
    };
    ?>
    <h1>Giveaway</h1>
    <div class="sub">Join, win, and collect your rewards whenever you like</div>

    <?php if ($msg !== null): ?>
      <div class="msg <?= e($msg['type']) ?>" style="margin-top:12px"><?= e($msg['text']) ?></div>
    <?php endif; ?>

    <?php if ($gw === null): ?>
      <div class="card" style="margin-top:14px;text-align:center">
        <div class="d" style="padding:14px 0">
          There is no giveaway running right now. Check back later!
        </div>
      </div>
    <?php else: ?>
      <?php
        $reward  = (array) json_decode((string) $gw['reward_json'], true);
        $mode    = (string) $gw['mode'];
        $winners = $mode === 'single' ? 1 : max(1, (int) $gw['winners']);
        $cost    = max(0, (int) $gw['entry_cost']);
        $joined  = sf_gw_has_joined($db, (int) $gw['id'], $pid);
        $entries = sf_gw_entry_count($db, (int) $gw['id']);
        $mush    = (int) ($player['mush'] ?? 0);
        /* `pool`da oyuncunun eline GERÇEKTE ne geçeceğini gösteriyoruz —
           toplam ödülü gösterip payını göstermemek yanıltıcı olurdu.
           ⚠️ Katılan sayısı kazanan sayısından azsa bölme gerçek kazanan
              sayısına göre yapılır; burada en kötü hâli (tam kadro) yazıyoruz. */
        $payGoster = $mode === 'pool' ? (sf_gw_split_reward($reward, $winners)[1] ?? []) : $reward;
      ?>
      <div class="card" style="margin-top:14px">
        <h2 style="margin-top:0"><?= e((string) $gw['title']) ?></h2>
        <?php if (trim((string) $gw['description']) !== ''): ?>
          <div class="d" style="margin-bottom:10px;line-height:1.6"><?= e((string) $gw['description']) ?></div>
        <?php endif; ?>

        <div class="grid">
          <div class="item">
            <img class="ico" src="img/oneclaim.png" alt="">
            <div class="t">Entry</div>
            <div class="p"><?= $cost > 0 ? nf($cost) . ' 🍄' : 'Free' ?></div>
            <div class="d"><?= $cost > 0 ? 'you have ' . nf($mush) : 'no cost' ?></div>
          </div>
          <div class="item">
            <img class="ico" src="img/gift_premium.png" alt="">
            <div class="t">Winners</div>
            <div class="p"><?= nf($winners) ?></div>
            <div class="d"><?= e(SF_GW_MODES[$mode] ?? $mode) ?></div>
          </div>
          <div class="item">
            <img class="ico" src="img/events/event_icon_luckyday.png" alt="">
            <div class="t">Ends</div>
            <div class="p"><?= e($kalan((int) $gw['ends_at'])) ?></div>
            <div class="d"><?= e(date('Y-m-d H:i', (int) $gw['ends_at'])) ?></div>
          </div>
          <div class="item">
            <img class="ico" src="img/mush.png" alt="">
            <div class="t">Entries</div>
            <div class="p"><?= nf($entries) ?></div>
            <div class="d"><?= $joined ? 'you are in' : 'not joined' ?></div>
          </div>
        </div>

        <h2 style="margin-top:18px"><?= $mode === 'pool' ? 'Your share if you win' : 'Prize' ?></h2>
        <div class="card" style="margin:0">
          <div style="line-height:1.9">
            <?php foreach ($payGoster as $t => $n): ?>
              <div><?= nf((int) $n) ?> &middot; <?= e(sf_reward_label((string) $t)) ?></div>
            <?php endforeach; ?>
          </div>
          <?php if ($mode === 'pool'): ?>
            <div class="d" style="margin-top:8px">
              Total prize is shared between <?= nf($winners) ?> winners. If fewer people join than
              there are winner slots, the prize is shared between the actual winners instead.
            </div>
          <?php endif; ?>
        </div>

        <div style="margin-top:14px;text-align:center">
          <?php if ($joined): ?>
            <div class="d" style="padding:8px 0">
              You joined this giveaway. Winners are drawn automatically when it ends —
              your reward will appear below.
            </div>
          <?php elseif ($cost > 0 && $mush < $cost): ?>
            <div class="d" style="padding:8px 0">
              You need <b><?= nf($cost - $mush) ?></b> more mushrooms to join.
            </div>
          <?php else: ?>
            <form method="post" style="margin:0">
              <input type="hidden" name="action" value="gwjoin">
              <input type="hidden" name="id" value="<?= (int) $gw['id'] ?>">
              <button type="submit">
                <?= $cost > 0 ? 'Join for ' . nf($cost) . ' mushrooms' : 'Join for free' ?>
              </button>
            </form>
          <?php endif; ?>
        </div>
      </div>
    <?php endif; ?>

    <h2 style="margin-top:20px">Reward wallet</h2>
    <?php if (!$wallet): ?>
      <div class="card" style="text-align:center">
        <div class="d" style="padding:10px 0">Nothing waiting for you here yet.</div>
      </div>
    <?php else: ?>
      <div class="grid">
        <?php foreach ($wallet as $w): ?>
          <?php $r = (array) json_decode((string) $w['reward_json'], true); ?>
          <div class="item">
            <img class="ico" src="img/gift_premium_open.png" alt="">
            <div class="t"><?= e((string) ($w['title'] ?? 'Giveaway')) ?></div>
            <div class="p" style="font-size:12px;line-height:1.5;text-align:left">
              <?php foreach ($r as $t => $n): ?>
                <?= nf((int) $n) ?> <?= e(sf_reward_label((string) $t)) ?><br>
              <?php endforeach; ?>
            </div>
            <div class="d">won <?= e(date('Y-m-d', (int) $w['won_at'])) ?></div>
            <form method="post" style="margin-top:auto">
              <input type="hidden" name="action" value="gwclaim">
              <input type="hidden" name="win" value="<?= (int) $w['id'] ?>">
              <button type="submit">Claim</button>
            </form>
            <?php
              /* Aynı ödülde birden fazla envanter-yuvası tüketen tür varsa
                 (legendary gem + legendary item) boş yuva azken hangisinin
                 çekileceğini OYUNCU seçsin — yoksa motor hep ilkini (gem) alır. */
              $slotTypesHere = [];
              foreach (sf_reward_slot_types() as $stype) {
                  if ((int) ($r[$stype] ?? 0) > 0) { $slotTypesHere[] = $stype; }
              }
              if (count($slotTypesHere) > 1):
            ?>
              <div class="d" style="margin-top:8px">Limited room? Claim only:</div>
              <?php foreach ($slotTypesHere as $stype): ?>
                <form method="post" style="margin-top:4px">
                  <input type="hidden" name="action" value="gwclaim">
                  <input type="hidden" name="win" value="<?= (int) $w['id'] ?>">
                  <input type="hidden" name="type" value="<?= e((string) $stype) ?>">
                  <button type="submit"><?= e(sf_reward_label((string) $stype)) ?></button>
                </form>
              <?php endforeach; ?>
            <?php endif; ?>
          </div>
        <?php endforeach; ?>
      </div>
      <div class="d" style="margin-top:12px;line-height:1.6">
        Rewards never expire — collect them whenever you have room. You get <b>as much as
        fits right now</b>; anything your inventory or storage cannot take stays in your
        wallet, so you can claim the rest after making space. Nothing is ever lost.
        Wood and stone go into your Secret Storage first and overflow into the normal depot.
      </div>
    <?php endif; ?>
    <?php
}
}
