<?php
/**
 * menu/sections/admin/shop.php — MAĞAZA: SİPARİŞLER · GELİR · KATALOG (N-2)
 *
 * ★ FİYAT DÜZENLEME BİLEREK YOK — ve bu bir eksiklik değil, karar:
 *   `shop/config.php` docblock'u açıkça diyor ki *"TÜM ürünler ve fiyatlar SADECE
 *   burada tanımlıdır"*. Sebebi D-15: fiyat eskiden hem PHP'de hem HTML kartında
 *   ayrı yazılıydı, zamanla uyuştu-uyuşmadı ve **Bira III'te oyuncudan ekranda
 *   yazandan fazla mantar kesildi**. Panelden ikinci bir fiyat kaynağı açmak
 *   (DB override) tam olarak o hatayı geri getirirdi.
 *   Ayrıca fiyatları düzenlemek = web'den PHP dosyası yazmak; bir sözdizimi hatası
 *   mağazayı komple düşürür.
 *   ⇒ Katalog burada **salt okunur** listelenir: bütün fiyatlar tek tabloda görünür,
 *     tutarsızlık gözle yakalanır. Değiştirmek için `shop/config.php`.
 *
 * ★ ASIL DEĞER: sipariş kuyruğu ve gelir özeti. Ödeme motoru (`sf/payment.php`)
 *   çalışıyordu ama yetkilinin siparişleri görebileceği HİÇBİR ekran yoktu —
 *   "para geldi mi, mantar yüklendi mi?" sorusunun cevabı yalnız SQL ile alınabiliyordu.
 *
 * Salt okunur sayfa: burada sipariş durumu DEĞİŞTİRİLMEZ. Mantar yükleme tek
 * yerde (`sf/payment.php` / `sf/rewarble.php`) kalır — çift teslim mimari olarak imkânsız.
 */

declare(strict_types=1);

require_once dirname(__DIR__, 3) . '/sf/payment.php';

/** @var PDO $db @var array $player @var string $csrf @var bool $adminPost
 *  @var string $adminMsg @var string $adminErr */

$now = time();
sf_pay_ensure_schema($db);

if (($adminPost ?? false) && (string) ($_POST['act'] ?? '') === 'source_fulfilment') {
    $orderId = max(0, (int) ($_POST['order_id'] ?? 0));
    $next = (string) ($_POST['next'] ?? '');
    $note = mb_substr(trim((string) ($_POST['admin_note'] ?? '')), 0, 500);
    if ($orderId <= 0 || !in_array($next, ['contacted', 'paid_contact_pending'], true)) {
        $adminErr = 'Invalid source-files order action.';
    } else {
        try {
            $contactedAt = $next === 'contacted' ? $now : 0;
            $st = $db->prepare("UPDATE shop_orders
                SET fulfilment_status=:s, contacted_at=:c, admin_note=:note
                WHERE id=:id AND article_identifier='source-files' AND granted_at>0");
            $st->execute([':s' => $next, ':c' => $contactedAt, ':note' => $note, ':id' => $orderId]);
            if ($st->rowCount() !== 1) throw new RuntimeException('order not updated');
            sf_admin_audit($db, $player, 'shop.source_fulfilment', $orderId, ['status' => $next]);
            $adminMsg = $next === 'contacted'
                ? 'Source-files buyer marked as contacted.'
                : 'Source-files order returned to the contact queue.';
        } catch (Throwable $e) {
            $adminErr = 'Could not update the source-files contact status.';
        }
    }
}

/* ═══ ÖDEME YÖNTEMİ GÖRÜNÜRLÜĞÜ (liste md.18) ═══════════════════════════
   Kullanıcı isteği: *"bitcoin, litecoin, giftcard ödeme sistemlerini admin
   panelden istediğim zaman görünmeze alıp görünüre alabileceğim bir admin panel
   bölgesi"*.

   ⚠️ GİZLEMEK ≠ KAPATMAK. Gizlenen yöntem YENİ siparişte seçilemez, ama
      AÇILMIŞ siparişler arka planda izlenmeye ve teslim edilmeye devam eder.
      Aksi halde tam o anda ödeme yapmış oyuncu parasını verip mantarını alamazdı
      (bkz. sf/payment.php → sf_pay_enabled_coins vs sf_pay_offerable_coins).

   Anahtar adı bilerek `pay_hide_*`: satır yoksa yöntem GÖRÜNÜR, yani panele hiç
   dokunulmamış kurulum bugünkü davranışını sürdürür. */
const SF_PAY_METHODS = [
    'BTC'      => ['Bitcoin',   'coin'],
    'LTC'      => ['Litecoin',  'coin'],
    'giftcard' => ['Gift Card (Rewarble)', 'giftcard'],
];

if (($adminPost ?? false) && (string) ($_POST['act'] ?? '') === 'pay_visibility') {
    $m = (string) ($_POST['method'] ?? '');
    if (!array_key_exists($m, SF_PAY_METHODS)) {
        $adminErr = 'Unknown payment method — nothing was changed.';
    } else {
        $hide = ((string) ($_POST['hide'] ?? '0') === '1') ? '1' : '0';
        try {
            $db->prepare(
                'INSERT INTO sf_settings (skey, svalue, updated_at) VALUES (:k, :v, :n)
                 ON DUPLICATE KEY UPDATE svalue = VALUES(svalue), updated_at = VALUES(updated_at)'
            )->execute([':k' => 'pay_hide_' . strtolower($m), ':v' => $hide, ':n' => $now]);

            sf_admin_audit($db, $player, 'shop.pay_visibility', 0, ['method' => $m, 'hidden' => $hide]);
            $adminMsg = SF_PAY_METHODS[$m][0] . ($hide === '1'
                ? ' is now hidden — players can no longer choose it.'
                : ' is visible to players again.');
        } catch (Throwable $e) {
            $adminErr = 'Could not save — nothing was changed.';
        }
    }
}

$filter = (string) ($_GET['f'] ?? 'active');
if (!in_array($filter, ['active', 'granted', 'expired', 'all'], true)) {
    $filter = 'active';
}

/* ─── Sipariş listesi ─── */
$rows = [];
$sourceRows = [];
$err  = '';
try {
    $where = '1=1';
    $args  = [];
    if ($filter === 'active') {
        $where = 'granted_at = 0 AND expires_at > :n';
        $args[':n'] = $now;
    } elseif ($filter === 'granted') {
        $where = 'granted_at > 0';
    } elseif ($filter === 'expired') {
        $where = 'granted_at = 0 AND expires_at <= :n';
        $args[':n'] = $now;
    }
    $st = $db->prepare("SELECT o.*, p.name AS player_name
                        FROM shop_orders o LEFT JOIN players p ON p.ID = o.player_id
                        WHERE $where ORDER BY o.id DESC LIMIT 120");
    $st->execute($args);
    $rows = $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
	$sourceRows = $db->query("SELECT * FROM shop_orders
		WHERE article_identifier='source-files' ORDER BY id DESC LIMIT 100")
		->fetchAll(PDO::FETCH_ASSOC) ?: [];
} catch (Throwable $e) {
    $err = 'Could not load orders.';
}

/* ─── Gelir özeti (yalnız TESLİM EDİLMİŞ siparişler) ───────────────────────
   ⚠️ Bekleyen/süresi geçmiş siparişler ciroya SAYILMAZ: para gelmemiş olabilir.
      Aksi hâlde panel gerçekte olmayan bir gelir gösterirdi. */
$sum = ['orders' => 0, 'fiat' => [], 'coins' => []];
try {
    foreach ($db->query("SELECT coin, fiat_currency, COUNT(*) c, SUM(fiat_amount) f
                         FROM shop_orders WHERE granted_at > 0
                         GROUP BY coin, fiat_currency") as $r) {
        $sum['orders'] += (int) $r['c'];
        $cur = (string) ($r['fiat_currency'] ?: '?');
        $sum['fiat'][$cur] = ($sum['fiat'][$cur] ?? 0) + (float) $r['f'];
        $coin = strtoupper((string) ($r['coin'] ?: 'other'));
        $sum['coins'][$coin] = ($sum['coins'][$coin] ?? 0) + (int) $r['c'];
    }
} catch (Throwable $e) { /* özet yoksa sayfa yine çalışsın */ }

$openTickets = 0;
try { $openTickets = (int) $db->query("SELECT COUNT(*) FROM shop_tickets WHERE status='open'")->fetchColumn(); }
catch (Throwable $e) { }

/* ─── Katalog (salt okunur) ─── */
$catalog = [];
$catFile = dirname(__DIR__, 3) . '/shop/config.php';
if (is_file($catFile)) {
    // ★ 2026-12: shows the LIVE prices (shop/config.php + Admin → Game Settings changes).
    require_once dirname(__DIR__, 3) . '/sf/live_settings.php';
    $loaded = sf_shop_config();
    if (is_array($loaded)) { $catalog = $loaded; }
}
/** İç içe diziden `fiyat` taşıyan satırları düzleştirir (kategori yapıları farklı). */
$flatten = static function (array $node, string $path = '') use (&$flatten): array {
    $out = [];
    foreach ($node as $k => $v) {
        if (!is_array($v)) { continue; }
        $key = $path === '' ? (string) $k : $path . ' / ' . $k;
        if (isset($v['price'])) {
            $out[] = [$key, (int) $v['price'],
                (string) ($v['kind'] ?? ''), isset($v['amount']) ? (int) $v['amount'] : null];
        } else {
            $out = array_merge($out, $flatten($v, $key));
        }
    }
    return $out;
};
$catRows = $catalog ? $flatten($catalog) : [];
?>

<?php if ($err !== ''): ?><div class="msg err"><?= e($err) ?></div><?php endif; ?>
<?php if (($adminMsg ?? '') !== ''): ?><div class="msg"><?= e($adminMsg) ?></div><?php endif; ?>
<?php if (($adminErr ?? '') !== ''): ?><div class="msg err"><?= e($adminErr) ?></div><?php endif; ?>

<h2>Payment methods</h2>
<div class="panel">
  <?php foreach (SF_PAY_METHODS as $mKey => [$mLabel, $mType]):
      $hidden = sf_pay_method_hidden($mKey);
      /* "Kurulu mu?" ile "gizli mi?" AYRI iki soru — panelde de ayrı gösteriliyor.
         zpub'ı olmayan bir coin'i "görünür" yapmak hiçbir şeyi değiştirmez;
         yetkili bunu tahmin etmek zorunda kalmasın. */
      if ($mType === 'coin') {
          $cfg       = sf_pay_coin($mKey);
          $configured = $cfg !== null && $cfg['enabled'] && $cfg['zpub'] !== '';
          $why        = $cfg === null ? 'unknown coin'
                      : (!$cfg['enabled'] ? 'disabled in settings.php'
                      : ($cfg['zpub'] === '' ? 'no zpub configured' : ''));
      } else {
          $configured = sf_pay_rewarble_usable();
          $why        = $configured ? '' : 'disabled in settings.php';
      }
      $shown = $configured && !$hidden;
  ?>
    <div class="row">
      <span>
        <b><?= e($mLabel) ?></b>
        <?php if (!$configured): ?>
          <div class="hint">not usable — <?= e($why) ?></div>
        <?php endif; ?>
      </span>
      <span style="display:flex;gap:10px;align-items:center">
        <span class="badge <?= $shown ? 'b-on' : 'b-off' ?>">
          <?= $shown ? 'offered to players' : ($hidden ? 'hidden' : 'unavailable') ?>
        </span>
        <?php if ($configured): ?>
          <form method="post" style="margin:0">
            <input type="hidden" name="t" value="<?= e($csrf) ?>">
            <input type="hidden" name="method" value="<?= e($mKey) ?>">
            <input type="hidden" name="hide" value="<?= $hidden ? '0' : '1' ?>">
            <button class="btn<?= $hidden ? '' : ' adm-danger' ?>" type="submit"
                    name="act" value="pay_visibility"><?= $hidden ? 'Show' : 'Hide' ?></button>
          </form>
        <?php endif; ?>
      </span>
    </div>
  <?php endforeach; ?>
  <p class="adm-note">
    <b>Hiding is not switching off.</b> A hidden method disappears from the payment
    window for <b>new</b> purchases, but orders that already exist keep being watched
    and delivered — nobody who has already paid is left stranded. A player whose order
    is already on the gift-card path can still submit their code.
    <br>
    <b>not usable</b> means <code>settings.php</code> disables it or no zpub is set;
    showing it would change nothing. Fix that in the file, not here.
  </p>
</div>

<?php if (!empty($sourceRows) || !empty($GLOBALS['sourceFilesSaleEnabled'])): ?>
<h2 id="source-files-buyers" style="margin-top:18px">Source Files Buyers</h2>
<div class="panel">
<?php if (!$sourceRows): ?>
  <div class="empty">No source-files orders yet.</div>
<?php else: ?>
  <div class="adm-scroll">
    <table class="adm-tbl">
      <thead><tr><th>#</th><th>Buyer</th><th>Contact</th><th>Amount</th>
        <th>Payment</th><th>Delivery contact</th><th>Created</th><th>Action</th></tr></thead>
      <tbody>
      <?php foreach ($sourceRows as $r):
        $paid = (int) $r['granted_at'] > 0;
        $fulfilment = (string) ($r['fulfilment_status'] ?? '');
        if ($paid && $fulfilment === '') $fulfilment = 'paid_contact_pending';
      ?>
        <tr>
          <td><?= (int) $r['id'] ?></td>
          <td><b><?= e((string) ($r['buyer_name'] ?: '—')) ?></b>
            <div class="hint"><?= e((string) ($r['buyer_email'] ?: '—')) ?></div></td>
          <td><?= e((string) ($r['buyer_contact'] ?: 'Email')) ?></td>
          <td><?= e(number_format((float) $r['fiat_amount'], 2)) ?> <?= e((string) $r['fiat_currency']) ?>
            <div class="hint"><?= e(strtoupper((string) ($r['coin'] ?: '—'))) ?></div></td>
          <td><span class="badge <?= $paid ? 'b-on' : 'b-soon' ?>">
            <?= e($paid ? 'paid' : (string) $r['status']) ?></span></td>
          <td><span class="badge <?= $fulfilment === 'contacted' ? 'b-on' : 'b-soon' ?>">
            <?= e(str_replace('_', ' ', $fulfilment ?: 'awaiting payment')) ?></span>
            <?php if ((int) ($r['contacted_at'] ?? 0) > 0): ?>
              <div class="hint"><?= e(date('Y-m-d H:i', (int) $r['contacted_at'])) ?></div>
            <?php endif; ?></td>
          <td class="hint" style="white-space:nowrap"><?= e(date('Y-m-d H:i', (int) $r['created_at'])) ?></td>
          <td>
          <?php if ($paid): ?>
            <form method="post" style="min-width:190px;margin:0">
              <input type="hidden" name="t" value="<?= e($csrf) ?>">
              <input type="hidden" name="act" value="source_fulfilment">
              <input type="hidden" name="order_id" value="<?= (int) $r['id'] ?>">
              <input type="hidden" name="next" value="<?= $fulfilment === 'contacted' ? 'paid_contact_pending' : 'contacted' ?>">
              <input type="text" name="admin_note" maxlength="500" value="<?= e((string) ($r['admin_note'] ?? '')) ?>"
                     placeholder="Private admin note" style="width:100%;margin-bottom:6px">
              <button class="btn" type="submit"><?= $fulfilment === 'contacted' ? 'Return to queue' : 'Mark contacted' ?></button>
            </form>
          <?php else: ?>—<?php endif; ?>
          </td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </div>
  <p class="adm-note">Payment confirmation never exposes a download automatically. Contact details and notes stay in Server 1's admin database.</p>
<?php endif; ?>
</div>

<?php endif; ?>
<h2 style="margin-top:18px">Revenue (delivered orders only)</h2>
<div class="adm-grid">
  <div class="adm-kpi"><b><?= sf_admin_n($sum['orders']) ?></b><span>Delivered orders</span></div>
  <?php foreach ($sum['fiat'] as $cur => $amount): ?>
    <div class="adm-kpi"><b><?= e(number_format($amount, 2)) ?></b><span><?= e($cur) ?> total</span></div>
  <?php endforeach; ?>
  <?php foreach ($sum['coins'] as $coin => $c): ?>
    <div class="adm-kpi"><b><?= sf_admin_n($c) ?></b><span><?= e($coin) ?> orders</span></div>
  <?php endforeach; ?>
  <div class="adm-kpi<?= $openTickets > 0 ? ' warn' : '' ?>">
    <b><?= sf_admin_n($openTickets) ?></b><span>Open tickets</span>
  </div>
</div>
<p class="adm-note">
  Pending and expired orders are <b>excluded</b> — the money may never have arrived.
  Counting them would show revenue that does not exist.
</p>

<h2 style="margin-top:18px">Orders</h2>
<div class="adm-tabs" style="margin-bottom:10px">
  <?php foreach (['active' => 'In progress', 'granted' => 'Delivered', 'expired' => 'Expired', 'all' => 'All'] as $f => $lbl): ?>
    <a class="<?= $filter === $f ? 'on' : '' ?>" href="?s=admin&amp;p=shop&amp;f=<?= e($f) ?>"><?= e($lbl) ?></a>
  <?php endforeach; ?>
</div>

<div class="panel">
<?php if (!$rows): ?>
  <div class="empty">No orders here.</div>
<?php else: ?>
  <div class="adm-scroll">
    <table class="adm-tbl">
      <thead><tr><th>#</th><th>Player</th><th>Article</th><th>Amount</th><th>Coin</th>
        <th>Status</th><th>Created</th><th>Delivered</th></tr></thead>
      <tbody>
      <?php foreach ($rows as $r):
        $granted = (int) $r['granted_at'] > 0;
        $expired = !$granted && (int) $r['expires_at'] <= $now;
      ?>
        <tr>
          <td><?= (int) $r['id'] ?></td>
          <td>
            <?php if ((int) $r['player_id'] > 0): ?>
              <a href="?s=admin&amp;p=players&amp;q=<?= (int) $r['player_id'] ?>&amp;id=<?= (int) $r['player_id'] ?>">
                <?= e((string) ($r['player_name'] ?? '?')) ?></a>
              <div class="hint">#<?= (int) $r['player_id'] ?></div>
            <?php else: ?>External buyer<?php endif; ?>
          </td>
          <td><?= e((string) $r['article_identifier']) ?></td>
          <td>
            <?= e(number_format((float) $r['fiat_amount'], 2)) ?> <?= e((string) $r['fiat_currency']) ?>
            <?php if ((float) $r['btc_amount'] > 0): ?>
              <div class="hint"><?= e(rtrim(rtrim(number_format((float) $r['btc_amount'], 8, '.', ''), '0'), '.')) ?></div>
            <?php endif; ?>
          </td>
          <td><?= e(strtoupper((string) ($r['coin'] ?: '—'))) ?></td>
          <td>
            <span class="badge <?= $granted ? 'b-on' : ($expired ? 'b-off' : 'b-soon') ?>">
              <?= e($granted ? 'delivered' : (string) $r['status']) ?></span>
            <?php if (!$granted && (int) $r['confirmations'] > 0): ?>
              <div class="hint"><?= (int) $r['confirmations'] ?> conf.</div>
            <?php endif; ?>
          </td>
          <td class="hint" style="white-space:nowrap"><?= e(date('Y-m-d H:i', (int) $r['created_at'])) ?></td>
          <td class="hint" style="white-space:nowrap">
            <?= $granted ? e(date('Y-m-d H:i', (int) $r['granted_at'])) : '—' ?>
          </td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </div>
<?php endif; ?>
</div>
<p class="adm-note">
  Game-item delivery remains <b>read-only</b>. Crediting mushrooms stays in one place
  (<code>sf/payment.php</code> · <code>sf/rewarble.php</code>) so a double delivery is
  structurally impossible. Gift cards are approved on the
  <a href="?s=admin&amp;p=giftcards">Gift Cards</a> tab.
</p>

<h2 style="margin-top:18px">Catalog <span class="hint">(read-only)</span></h2>
<div class="panel">
<?php if (!$catRows): ?>
  <div class="empty">Could not read shop/config.php.</div>
<?php else: ?>
  <div class="adm-scroll">
    <table class="adm-tbl">
      <thead><tr><th>Item</th><th>Price 🍄</th><th>Kind</th><th>Amount</th></tr></thead>
      <tbody>
      <?php foreach ($catRows as [$path, $price, $kind, $amount]): ?>
        <tr>
          <td><?= e($path) ?></td>
          <td><b><?= sf_admin_n($price) ?></b></td>
          <td class="hint"><?= e($kind) ?></td>
          <td class="hint"><?= $amount !== null ? sf_admin_n($amount) : '—' ?></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </div>
  <p class="adm-note">
    <b><?= sf_admin_n(count($catRows)) ?></b> priced entries. Editing happens in
    <code>shop/config.php</code> — deliberately the single source of truth. A second
    price source in the database is exactly what caused players to be charged more than
    the screen showed (D-15).
  </p>
<?php endif; ?>
</div>
