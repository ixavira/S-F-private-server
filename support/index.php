<?php
/**
 * support/index.php — Destek sayfası.
 *
 * Client itemshop'taki "Support" linki config1.php > link_support üzerinden buraya gelir:
 *   /support/?playerid=%playerid%&serverid=%serverid%&lang=%language%
 * (client yer tutucuları kendisi doldurur)
 *
 * NOT: Gerçek ticket sistemi Faz 7'de yapılacak (ROADMAP). Bu sayfa o zamana kadar
 * oyuncuya ne yapması gerektiğini ve referans bilgilerini gösterir.
 */

declare(strict_types=1);

ini_set('display_errors', '0');
/* ═══ DUNYA SECIMI — `settings.php`ten ONCE  (D-250) ══════════════════════════
 * `config1.php`teki `link_support` SABIT bir adres ama istemci `serverid`yi
 * KENDISI dolduruyor (`?playerid=%playerid%&serverid=%serverid%`). Eskiden bu
 * alan yalnizca EKRANDA gosteriliyordu; DB s1'e dusuyor ve World2+ oyuncusunun
 * siparis gecmisi BULUNAMIYORDU (ya da s1'deki ayni ID'li BASKA oyuncunun
 * kaydi gorunuyordu). Artik veritabani secimini de o alan belirliyor. */
require_once __DIR__ . '/../sf/worldno.php';
sf_world_no_define(sf_world_no_from_field(sf_world_req('serverid')));
require_once __DIR__ . '/../settings.php';

$e = static fn(string $s): string => htmlspecialchars($s, ENT_QUOTES, 'UTF-8');

// Client'tan gelen parametreler — yalnız güvenli karakterler
$playerId = preg_match('/^\d{1,10}$/', (string) ($_GET['playerid'] ?? '')) ? (string) $_GET['playerid'] : '';
$serverId = preg_match('/^\d{1,10}$/', (string) ($_GET['serverid'] ?? '')) ? (string) $_GET['serverid'] : '';

// Bu oyuncunun son siparişleri (varsa) — destek talebinde referans olsun
$orders = [];
if ($playerId !== '' && isset($db) && $db instanceof PDO) {
    try {
        $stmt = $db->prepare(
            'SELECT id, fiat_amount, fiat_currency, status, created_at
             FROM shop_orders WHERE player_id = :pid ORDER BY id DESC LIMIT 5'
        );
        $stmt->execute([':pid' => (int) $playerId]);
        $orders = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
    } catch (Throwable $ex) {
        $orders = [];
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= $e($gameName) ?> — Support</title>
<link rel="stylesheet" href="/res/sfgame3/legal/unity/_style.css">
<style>
  table{width:100%;border-collapse:collapse;font-size:13px;margin-top:8px}
  th{color:#b79a6b;font-size:11px;text-transform:uppercase;letter-spacing:1px;text-align:left;padding:5px 0}
  td{padding:6px 0;border-top:1px solid #0003}
  .st{font-size:11px;padding:2px 7px;border-radius:9px;background:#0004;color:#b79a6b}
  .st.granted{color:#7bbf6a} .st.pending{color:#e0a83a} .st.cancelled{color:#d05a4a}
  code{background:#0004;padding:1px 6px;border-radius:3px;color:#f0cd82}
</style>
</head>
<body>
<div class="wrap">
  <h1>Support</h1>
  <p class="updated"><?= $e($gameName) ?><?= $playerId !== '' ? ' · Player ID ' . $e($playerId) : '' ?></p>

  <div class="box">
    Need help? Please contact us by e-mail at <b>[CONTACT E-MAIL]</b> and include your
    <b>character name</b> and, if your question is about a purchase, the <b>order number</b>.
  </div>

  <h2>Payment problems</h2>
  <p>If you paid but did not receive your mushrooms:</p>
  <ul>
    <li>Payments need <b><?= (int) ($btc_required_confirmations ?? 3) ?> confirmations</b> on the Bitcoin network (usually ~30 minutes). Your mushrooms are credited automatically — even if you closed the payment window.</li>
    <li>If it has been much longer, contact us with your <b>order number</b> and the <b>transaction ID (TXID)</b> from your wallet.</li>
    <li>If you sent a wrong amount, or paid after the order expired, contact us with the same details — we will sort it out manually.</li>
  </ul>

  <?php if ($orders): ?>
  <h2>Your recent orders</h2>
  <table>
    <tr><th>Order</th><th>Amount</th><th>Status</th><th>Date</th></tr>
    <?php foreach ($orders as $o): ?>
    <tr>
      <td><code>#<?= (int) $o['id'] ?></code></td>
      <td><?= number_format((float) $o['fiat_amount'], 2) ?> <?= $e((string) $o['fiat_currency']) ?></td>
      <td><span class="st <?= $e((string) $o['status']) ?>"><?= $e((string) $o['status']) ?></span></td>
      <td><?= $e(date('Y-m-d H:i', (int) $o['created_at'])) ?></td>
    </tr>
    <?php endforeach; ?>
  </table>
  <p style="font-size:12px;color:#b79a6b">Please include the order number when contacting support.</p>
  <?php endif; ?>

  <h2>Account issues</h2>
  <ul>
    <li><b>Lost password:</b> use the password recovery in the game login screen (only works if you saved an e-mail address).</li>
    <li><b>Banned account:</b> contact us by e-mail explaining your case.</li>
    <li><b>Bug reports:</b> please describe what you did, what you expected and what happened.</li>
  </ul>

  <div class="foot">
    <a href="/res/sfgame3/legal/unity/terms_en.html">Terms of Service</a> ·
    <a href="/res/sfgame3/legal/unity/cancellation_en.html">Cancellation Policy</a> ·
    <a href="/res/sfgame3/legal/unity/privacy_en.html">Privacy Policy</a> ·
    <a href="/res/sfgame3/legal/unity/imprint_en.html">Imprint</a>
  </div>
</div>
</body>
</html>
