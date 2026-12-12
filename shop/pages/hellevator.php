<?php
/**
 * shop/pages/hellevator.php — HELLEVATOR BİLETİ (ALTIN ile)
 * ROADMAP "Web Shop genişletme" md.1.
 *
 * ⚠️⚠️ İKİ TUZAK — ikisi de koda gömüldü, değiştirmeden önce oku:
 *
 * 1) BİLET HAVUZU 10 İLE SINIRLI.
 *    `req.php` → `syncHellevatorTickets()` her istekte
 *      `if ($tickets > $maxTickets) { $tickets = $maxTickets; }`
 *    uyguluyor. Havuza 10'dan fazla yazarsak oyuncunun ALDIĞI BİLET SİLİNİR
 *    (ve altını gitmiş olur). Bu yüzden satın alma yalnız 10'a kadar doldurur.
 *    "Günlük 50" = gün içindeki TOPLAM alım hakkı, aynı anda tutulabilen değil.
 *
 * 2) ALTIN = SILVER × 100 (DECISIONS D-20 — daha önce 100 kat fazla kesilmişti).
 *    config'deki fiyatlar ALTIN cinsinden; DB'den keserken ×100 yapılır.
 *
 * Ayrıca: Hellevator KAPALIYKEN satış yapılmaz. Yeni döngü başında oyuncunun
 * `hellevator_tickets` alanı SIFIRLANIYOR (bkz. D-24 döngü sıfırlama listesi),
 * yani kapalıyken alınan bilet çöpe giderdi.
 */

declare(strict_types=1);

require_once __DIR__ . '/../../sf/eventcore.php';   // Hellevator zamanlaması (tek kaynak)

/** Altın → silver (DB birimi). Tek dönüşüm noktası. */
function sf_hv_gold_to_silver(int $gold): int { return $gold * 100; }

/** Bugün alınan bilet sayısı (günlük sayaç `shop_res_daily`'de paylaşılıyor). */
function sf_hv_bought_today(PDO $db, int $pid): int
{
    try {
        $db->exec("CREATE TABLE IF NOT EXISTS shop_res_daily (
            player_id INT UNSIGNED NOT NULL, resource VARCHAR(32) NOT NULL,
            day INT NOT NULL, total BIGINT NOT NULL DEFAULT 0,
            PRIMARY KEY (player_id, resource, day)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
        $q = $db->prepare('SELECT total FROM shop_res_daily WHERE player_id=:p AND resource="hv_ticket" AND day=:d');
        $q->execute([':p' => $pid, ':d' => (int) date('Ymd')]);
        $r = $q->fetch(PDO::FETCH_ASSOC);
        return $r ? (int) $r['total'] : 0;
    } catch (Throwable $e) {
        return 0;
    }
}

/** Kademeli fiyat: her `step_size` bilette `step_gold` kadar artar. */
function sf_hv_price(array $conf, int $boughtToday): int
{
    $tier = intdiv(max(0, $boughtToday), max(1, (int) $conf['step_size']));
    return (int) $conf['base_gold'] + ($tier * (int) $conf['step_gold']);
}

/** Oyunun bilet üst sınırı (settings.php ile aynı kaynak). */
function sf_hv_max_tickets(): int
{
    return max(1, (int) ($GLOBALS['hellevatorMaxTickets'] ?? 10));
}

/** Hellevator şu an açık mı? (kapalıyken satış yapılmaz) */
function sf_hv_is_open(PDO $db): bool
{
    try {
        $now = time();
        [$start, $end] = getHellevatorTiming($now, $db);
        return $start > 0 && $now >= $start && $now < $end;
    } catch (Throwable $e) {
        return false;
    }
}

/* ─── Satın alma ──────────────────────────────────────────────────────── */
$pid  = (int) $player['ID'];
$conf = $SHOP['hellevator_ticket'];

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'buyticket') {
    $want = max(1, min(10, (int) ($_POST['qty'] ?? 1)));

    $maxTickets  = sf_hv_max_tickets();
    $have        = (int) ($player['hellevator_tickets'] ?? 0);
    $room        = max(0, $maxTickets - $have);           // havuzda kalan yer
    $boughtToday = sf_hv_bought_today($db, $pid);
    $dailyLeft   = max(0, (int) $conf['daily_limit'] - $boughtToday);

    if (!sf_hv_is_open($db)) {
        $msg = ['type' => 'err', 'text' => 'The Hellevator is closed. Tickets would be reset when it reopens.'];
    } elseif ($room <= 0) {
        $msg = ['type' => 'err', 'text' => 'Your ticket pool is full (' . $have . '/' . $maxTickets . '). Use some first.'];
    } elseif ($dailyLeft <= 0) {
        $msg = ['type' => 'err', 'text' => 'Daily limit reached: ' . $boughtToday . ' / ' . (int) $conf['daily_limit'] . ' tickets bought today.'];
    } else {
        $qty = min($want, $room, $dailyLeft);

        // Fiyat kademe kademe hesaplanır: alım sırasında kademe atlanabilir,
        // bu yüzden her bilet AYRI fiyatlanır (ekranda yazan toplamla birebir).
        $totalGold = 0;
        for ($i = 0; $i < $qty; $i++) {
            $totalGold += sf_hv_price($conf, $boughtToday + $i);
        }
        $totalSilver = sf_hv_gold_to_silver($totalGold);

        if ((int) $player['silver'] < $totalSilver) {
            $need = intdiv($totalSilver - (int) $player['silver'], 100);
            $msg = ['type' => 'err', 'text' => 'You need ' . nf($need) . ' more gold.'];
        } else {
            try {
                $db->beginTransaction();

                // Altını KOŞULLU düş (yarış koşulu → çifte alım engeli)
                $st = $db->prepare('UPDATE players SET silver = silver - :s WHERE ID = :id AND silver >= :s2');
                $st->execute([':s' => $totalSilver, ':id' => $pid, ':s2' => $totalSilver]);

                if ($st->rowCount() !== 1) {
                    $db->rollBack();
                    $msg = ['type' => 'err', 'text' => 'Not enough gold.'];
                } else {
                    // ★ Havuz üst sınırı: LEAST(...) ile 10'u ASLA aşma.
                    // Aşarsak oyun motoru fazlasını kırpar ve oyuncu parasını kaybeder.
                    // ⚠️⚠️ TAVANI PARAMETRE OLARAK BAĞLAMA! PDO STRING bağlar, MySQL `LEAST()`
                    //   string karşılaştırır: LEAST('10', 2) → '10' < '2' → 10.
                    //   Yani 1 biletlik ödeme yapan oyuncu havuzu 10'a FIRLATIYORDU (exploit,
                    //   2026-07-20'de yakalandı). $maxTickets int, gömmek güvenli.
                    $db->prepare('UPDATE players SET hellevator_tickets = LEAST(' . (int) $maxTickets . ', hellevator_tickets + :q) WHERE ID = :id')
                       ->execute([':q' => $qty, ':id' => $pid]);

                    $db->prepare('INSERT INTO shop_res_daily (player_id, resource, day, total)
                                  VALUES (:p, "hv_ticket", :d, :a)
                                  ON DUPLICATE KEY UPDATE total = total + VALUES(total)')
                       ->execute([':p' => $pid, ':d' => (int) date('Ymd'), ':a' => $qty]);

                    $db->commit();

                    $player['silver'] = (int) $player['silver'] - $totalSilver;
                    $player['hellevator_tickets'] = min($maxTickets, $have + $qty);

                    $msg = ['type' => 'ok', 'text' =>
                        $qty . ' ticket' . ($qty > 1 ? 's' : '') . ' bought for ' . nf($totalGold) . ' gold.'];
                }
            } catch (Throwable $ex) {
                if ($db->inTransaction()) $db->rollBack();
                $msg = ['type' => 'err', 'text' => 'Purchase failed, please try again.'];
            }
        }
    }
}

/* ─── Görünüm — 2026-12 PRO event page ─────────────────────────────────────
   Faz zaman çizelgesi · geri sayım · bilet fiyat merdiveni · bilet havuzu ·
   adet seçici (toplam fiyat kademe kademe, sunucuyla AYNI formül). Satın alma
   formu AYNI: POST action=buyticket, qty. */
function sf_shop_render(array $player, array $SHOP, ?array $msg): void
{
    global $db;
    $pid  = (int) $player['ID'];
    $conf = $SHOP['hellevator_ticket'];

    $maxTickets  = sf_hv_max_tickets();
    $have        = (int) ($player['hellevator_tickets'] ?? 0);
    $room        = max(0, $maxTickets - $have);
    $boughtToday = sf_hv_bought_today($db, $pid);
    $dailyLimit  = (int) $conf['daily_limit'];
    $dailyLeft   = max(0, $dailyLimit - $boughtToday);
    $open        = sf_hv_is_open($db);
    $gold        = intdiv((int) $player['silver'], 100);
    $canMax      = $open ? min(10, $room, $dailyLeft) : 0;
    $stepSize    = max(1, (int) $conf['step_size']);
    $tiers       = (int) ceil($dailyLimit / $stepSize);
    $curTier     = intdiv($boughtToday, $stepSize);

    $now = time();
    $ph  = ['phase' => 'off', 'start' => 0, 'end' => 0, 'claimEnd' => 0, 'ends' => 0, 'nextStart' => 0];
    try { if (function_exists('getHellevatorPhase')) $ph = array_merge($ph, (array) getHellevatorPhase($now, $db)); } catch (Throwable $e) {}
    $openDays  = (int) ($GLOBALS['hellevatorOpenDays'] ?? 25);
    $claimDays = (int) ($GLOBALS['hellevatorClaimDays'] ?? 14);
    $restDays  = (int) ($GLOBALS['hellevatorCooldownDays'] ?? 40);
    $phase = (string) $ph['phase'];
    $pos = 0.0;
    if ($phase === 'open' && $ph['end'] > $ph['start']) $pos = ($now - $ph['start']) / ($ph['end'] - $ph['start']);
    $dayOf = $phase === 'open' && $ph['start'] > 0 ? (int) floor(($now - (int) $ph['start']) / 86400) + 1 : 0;
    $ends  = (int) $ph['ends'];
    $left  = max(0, $ends - $now);
    $clock = [[str_pad((string) intdiv($left, 86400), 2, '0', STR_PAD_LEFT), 'DAYS'], [str_pad((string) intdiv($left % 86400, 3600), 2, '0', STR_PAD_LEFT), 'HRS'], [str_pad((string) intdiv($left % 3600, 60), 2, '0', STR_PAD_LEFT), 'MIN']];
    $phaseLabel = ['open' => 'Open · day ' . $dayOf . ' of ' . $openDays, 'claim' => 'Claim rewards', 'cooldown' => 'Resting', 'off' => 'Closed'][$phase] ?? 'Closed';
    $short = static fn(int $g): string => $g >= 1000000000 ? rtrim(rtrim(number_format(floor($g / 1e8) / 10, 1, '.', ''), '0'), '.') . 'B' : rtrim(rtrim(number_format(floor($g / 1e5) / 10, 1, '.', ''), '0'), '.') . 'M';
    $topPrice = (int) $conf['base_gold'] + ($tiers - 1) * (int) $conf['step_gold'];
    ?>
<style>
.hv{display:flex;flex-direction:column;gap:20px}
.hv-hero{display:flex;gap:30px;align-items:center;flex-wrap:wrap;padding:30px;border-radius:24px;background:var(--ui-teal-bg);border:1px solid var(--ui-teal-border)}
.hv-hero.off{background:var(--ui-surface);border-color:var(--ui-border)}
.hv-hero h2.hv-t{margin:8px 0 0;font:400 56px/1 var(--ui-display);color:var(--ui-text-strong);text-transform:none;letter-spacing:0}
.hv-hero p{margin-top:12px;max-width:540px;font-size:15px;line-height:1.6;color:#a9c9c3}
.hv-tl{display:flex;height:12px;border-radius:6px;overflow:hidden;gap:3px;margin-top:22px}
.hv-tl div{position:relative}
.hv-lb{display:flex;gap:3px;margin-top:8px;font-size:12px;font-weight:700}
.hv-art{flex:0 1 320px;display:flex;flex-direction:column;align-items:center;gap:14px}
.hv-art img{width:210px;height:210px;object-fit:cover;border-radius:22px;border:1px solid var(--ui-teal-border)}
.hv-clock{display:flex;gap:8px}
.hv-clock div{min-width:64px;padding:8px 6px;border-radius:12px;background:#0a1314;border:1px solid var(--ui-teal-border);text-align:center}
.hv-clock b{display:block;font:800 24px var(--ui-font);color:var(--ui-text-strong);font-variant-numeric:tabular-nums}
.hv-clock small{font-size:10px;font-weight:700;letter-spacing:1px;color:#7fb8ae}
.hv-row{display:flex;flex-wrap:wrap;gap:20px;align-items:stretch}
.hv-lad{flex:999 1 520px;min-width:0;padding:24px;border-radius:22px;background:var(--ui-surface);border:1px solid var(--ui-border)}
.hv-bars{display:flex;align-items:flex-end;gap:8px;height:200px;margin-top:22px}
.hv-bars>div{flex:1;display:flex;flex-direction:column;align-items:center;gap:6px;height:100%;justify-content:flex-end;min-width:0}
.hv-bars i{display:block;width:100%;border-radius:8px 8px 3px 3px;background:#1f2638}
.hv-bars .cur i{background:var(--ui-gold)}
.hv-bars .done i{background:#4a3a17}
.hv-bars b{font-size:11.5px;color:var(--ui-text-dim);white-space:nowrap}
.hv-bars .cur b{color:var(--ui-gold)}
.hv-bars span{font-size:11px;color:var(--ui-text-off)}
.hv-leg{display:flex;gap:18px;margin-top:16px;font-size:12.5px;color:var(--ui-text-dim);flex-wrap:wrap}
.hv-leg i{display:inline-block;width:10px;height:10px;border-radius:3px;margin-right:6px;vertical-align:-1px}
.hv-buy{flex:1 1 320px;max-width:400px;padding:24px;border-radius:22px;background:var(--ui-surface);border:1px solid var(--ui-border);display:flex;flex-direction:column;gap:16px}
.hv-pool{display:grid;grid-template-columns:repeat(10,minmax(0,1fr));gap:5px}
.hv-pool i{height:34px;border-radius:7px;background:var(--ui-surface-2);border:1px solid var(--ui-border-2)}
.hv-pool i.have{background:var(--ui-teal);border-color:var(--ui-teal)}
.hv-pool i.add{background:rgba(61,214,195,.25);border-color:var(--ui-teal)}
.hv-step{display:flex;align-items:center;justify-content:space-between;gap:12px;padding:12px;border-radius:14px;background:var(--ui-well);border:1px solid var(--ui-border)}
.gf-page .hv-step button{width:44px;padding:0;background:var(--ui-surface-2);border:1px solid var(--ui-border-2);color:var(--ui-text-strong);font-size:20px;box-shadow:none}
.gf-page .hv-step button:hover{background:var(--ui-surface-3);box-shadow:none;color:var(--ui-text-strong)}
.hv-step output{display:block;text-align:center;font:800 32px var(--ui-font);color:var(--ui-text-strong)}
.hv-kv{display:flex;justify-content:space-between;font-size:14px}
.hv-kv span{color:var(--ui-text-dim)}
.gf-page .hv-buy button[type=submit]{width:100%;min-height:54px;font-size:16px}
</style>
<div class="hv">
<?php if ($msg !== null): ?><div class="msg <?= e($msg['type']) ?>" role="status"><?= e($msg['text']) ?></div><?php endif; ?>

<section class="hv-hero<?= $phase === 'open' ? '' : ' off' ?>">
  <div style="flex:1 1 420px;min-width:0">
    <span class="pro-pill <?= $phase === 'open' ? 'teal' : ($phase === 'claim' ? 'gold' : 'mute') ?>"><?php if ($phase === 'open'): ?><i class="pro-dot"></i><?php endif; ?><?= e($phaseLabel) ?></span>
    <h2 class="hv-t">Hellevator</h2>
    <p><?= $phase === 'open' ? 'Climb the floors before the doors close.' : ($phase === 'claim' ? 'The climb is over — collect your rewards before the window closes.' : 'The Hellevator is resting. Tickets can only be bought while it is open.') ?> After the event you have <?= $claimDays ?> days to claim rewards, then it rests for <?= $restDays ?> days.</p>
    <div class="hv-tl" aria-hidden="true">
      <div style="flex:<?= $openDays ?>;background:#1d4a45"><?php if ($phase === 'open'): ?><div style="position:absolute;inset:0;width:<?= (int) round($pos * 100) ?>%;background:var(--ui-teal)"></div><?php endif; ?></div>
      <div style="flex:<?= $claimDays ?>;background:<?= $phase === 'claim' ? 'var(--ui-gold)' : '#3a3216' ?>"></div>
      <div style="flex:<?= $restDays ?>;background:<?= $phase === 'cooldown' ? '#4a5470' : '#1d2434' ?>"></div>
    </div>
    <div class="hv-lb"><span style="flex:<?= $openDays ?>;color:var(--ui-teal)">Open · <?= $openDays ?> days</span><span style="flex:<?= $claimDays ?>;color:#d9b45a">Claim · <?= $claimDays ?> days</span><span style="flex:<?= $restDays ?>;color:var(--ui-text-off)">Rest · <?= $restDays ?> days</span></div>
  </div>
  <div class="hv-art">
    <img src="img/daemonenportal.png" alt="">
    <?php if ($ends > $now): ?>
    <div class="hv-clock" data-ends="<?= $ends ?>" aria-label="Time left in this phase"><?php foreach ($clock as [$vv, $uu]): ?><div><b><?= $vv ?></b><small><?= $uu ?></small></div><?php endforeach; ?></div>
    <?php endif; ?>
  </div>
</section>

<div class="hv-row">
  <section class="hv-lad">
    <div style="display:flex;justify-content:space-between;align-items:baseline;gap:12px;flex-wrap:wrap">
      <h3 style="margin:0;font-size:26px">Ticket price ladder</h3>
      <span style="font-size:13px;color:var(--ui-text-dim)">Price rises every <?= $stepSize ?> tickets you buy today</span>
    </div>
    <div class="hv-bars">
      <?php for ($t = 0; $t < $tiers; $t++): $pr = (int) $conf['base_gold'] + $t * (int) $conf['step_gold']; ?>
        <div class="<?= $t === $curTier ? 'cur' : ($t < $curTier ? 'done' : '') ?>"><b><?= e($short($pr)) ?></b><i style="height:<?= max(6, (int) round($pr / max(1, $topPrice) * 100)) ?>%"></i><span><?= $t * $stepSize + 1 ?>–<?= min($dailyLimit, ($t + 1) * $stepSize) ?></span></div>
      <?php endfor; ?>
    </div>
    <div class="hv-leg"><span><i style="background:var(--ui-gold)"></i>Your next ticket</span><span><i style="background:#4a3a17"></i>Bought today</span><span><?= nf($boughtToday) ?> / <?= nf($dailyLimit) ?> today · resets at midnight</span></div>
  </section>

  <form method="post" class="hv-buy" data-hv
        data-have="<?= $have ?>" data-max="<?= $canMax ?>" data-bought="<?= $boughtToday ?>" data-gold="<?= $gold ?>"
        data-base="<?= (int) $conf['base_gold'] ?>" data-stepgold="<?= (int) $conf['step_gold'] ?>" data-stepsize="<?= $stepSize ?>">
    <input type="hidden" name="action" value="buyticket">
    <input type="hidden" name="qty" value="<?= max(1, min(1, $canMax)) ?>" data-qty>
    <div class="pro-eyebrow">Ticket pool</div>
    <div class="hv-pool" aria-hidden="true"><?php for ($s = 0; $s < $maxTickets; $s++): ?><i class="<?= $s < $have ? 'have' : '' ?>"></i><?php endfor; ?></div>
    <div style="font-size:13px;color:var(--ui-text-muted)">You hold <b><?= $have ?> / <?= $maxTickets ?></b> tickets. Tickets above <?= $maxTickets ?> would be lost, so you can add up to <b><?= $room ?></b>.</div>
    <?php if ($canMax > 0): ?>
    <div class="hv-step">
      <button type="button" data-d="-1" aria-label="One ticket less">−</button>
      <div><output data-n>1</output><div style="font-size:11px;font-weight:700;letter-spacing:1px;color:var(--ui-text-off);text-align:center">TICKETS</div></div>
      <button type="button" data-d="1" aria-label="One ticket more">+</button>
    </div>
    <?php endif; ?>
    <div class="hv-kv"><span>Total</span><b style="display:inline-flex;align-items:center;gap:6px;color:var(--ui-gold)"><img src="img/gold.png" alt="gold" style="width:18px;height:18px"><span data-total><?= nf($canMax > 0 ? sf_hv_price($conf, $boughtToday) : 0) ?></span></b></div>
    <div class="hv-kv"><span>Your gold</span><b><?= nf($gold) ?></b></div>
    <?php if (!$open): ?>
      <button type="submit" disabled>Closed right now</button>
    <?php elseif ($room <= 0): ?>
      <button type="submit" disabled>Your pool is full</button>
    <?php elseif ($dailyLeft <= 0): ?>
      <button type="submit" disabled>Daily limit reached</button>
    <?php else: ?>
      <button type="submit" class="teal" data-go>Buy 1 ticket</button>
      <a href="?<?= (string) ($GLOBALS['sfShopWorldPrefix'] ?? '') ?><?= !empty($GLOBALS['sfEmbed']) ? 'embed=1&amp;' : '' ?>page=gold" data-gold-link hidden style="text-align:center;font-size:13px;font-weight:700">Get gold with mushrooms →</a>
    <?php endif; ?>
  </form>
</div>
</div>
<script>
(function () {
  var f = document.querySelector('[data-hv]');
  if (f) {
    var d = f.dataset, n = 1, max = Number(d.max);
    function price(i) { return Number(d.base) + Math.floor(i / Number(d.stepsize)) * Number(d.stepgold); }
    function nf(x) { return Math.trunc(x).toString().replace(/\B(?=(\d{3})+(?!\d))/g, ','); }
    function draw() {
      var total = 0; for (var k = 0; k < n; k++) total += price(Number(d.bought) + k);
      var out = f.querySelector('[data-n]'); if (out) out.textContent = n;
      f.querySelector('[data-qty]').value = n;
      f.querySelector('[data-total]').textContent = nf(total);
      f.querySelectorAll('.hv-pool i').forEach(function (c, i) { c.classList.toggle('add', i >= Number(d.have) && i < Number(d.have) + n); });
      var go = f.querySelector('[data-go]'), link = f.querySelector('[data-gold-link]');
      if (go) {
        var short = total > Number(d.gold);
        go.disabled = short;
        go.textContent = short ? 'Need ' + nf(total - Number(d.gold)) + ' more gold' : 'Buy ' + n + ' ticket' + (n === 1 ? '' : 's');
        if (link) link.hidden = !short;
      }
    }
    f.addEventListener('click', function (e) {
      var b = e.target.closest('[data-d]'); if (!b) return;
      n = Math.max(1, Math.min(max, n + Number(b.getAttribute('data-d')))); draw();
    });
    if (max > 0) draw();
  }
  var c = document.querySelector('[data-ends]');
  if (c) {
    var end = Number(c.getAttribute('data-ends'));
    var pad = function (v) { return (v < 10 ? '0' : '') + v; };
    var tick = function () { var l = Math.max(0, Math.floor(end - Date.now() / 1000)), b = c.querySelectorAll('b'); b[0].textContent = pad(Math.floor(l / 86400)); b[1].textContent = pad(Math.floor(l % 86400 / 3600)); b[2].textContent = pad(Math.floor(l % 3600 / 60)); };
    tick(); setInterval(tick, 30000);
  }
})();
</script>
    <?php
}
