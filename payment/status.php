<?php
/**
 * payment/status.php — Ödeme durumu API'si (pay.php ekranı periyodik sorar).
 *
 * Zincirden doğrular (çoklu blockchain sağlayıcı) ve yeterli onayda içeriği verir.
 * Token doğrulaması: sipariş kimliği tahmin edilerek başkasının siparişi sorgulanamaz.
 */

declare(strict_types=1);

ini_set('display_errors', '0');
require_once __DIR__ . '/../settings.php';
require_once __DIR__ . '/../sf/error_logging.php';
require_once __DIR__ . '/../sf/trace.php';
require_once __DIR__ . '/../sf/payment.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

$orderId = (int) ($_GET['order'] ?? 0);
$token   = (string) ($_GET['t'] ?? '');

if ($orderId <= 0 || $token === '') {
    http_response_code(400);
    echo json_encode(['error' => 'bad_request']);
    exit;
}

$order = sf_pay_get_order($db, $orderId);
if ($order === null) {
    http_response_code(404);
    echo json_encode(['error' => 'not_found']);
    exit;
}

if (!sf_pay_check_token($order, $token)) {
    http_response_code(403);
    echo json_encode(['error' => 'forbidden']);
    exit;
}

$state = sf_pay_check_order($db, $orderId);
$fresh = sf_pay_get_order($db, $orderId) ?? $order;

/* ─── N1b: hediye kartı siparişi ────────────────────────────────────────────
   Zincir yok; durum Rewarble gönderiminden okunur. Teslimi `sf_rw_approve()`
   yapar — burası YALNIZ RAPORLAR, hiçbir şey vermez (çift teslim imkânsız).
   `sf/rewarble.php` sadece bu dalda yüklenir: kripto yolunu ağırlaştırmasın. */
if (sf_pay_order_is_giftcard($fresh)) {
    require_once __DIR__ . '/../sf/rewarble.php';
    $entry = sf_rw_get_for_order($db, $orderId);
    $rwSt  = is_array($entry) ? (string) $entry['status'] : 'awaiting_code';

    echo json_encode([
        'status'        => $rwSt === 'approved' ? 'granted' : $rwSt,
        'granted'       => $rwSt === 'approved',
        'method'        => 'giftcard',
        'confirmations' => 0,
        'required'      => 0,
        'received_btc'  => 0,
        'expected_btc'  => 0,
        'expires_in'    => 0, // yetkili onayı beklenirken sipariş zaman aşımına uğramaz
    ], JSON_UNESCAPED_SLASHES);
    exit;
}

echo json_encode([
    'status'        => $state['status'],
    'granted'       => $state['granted'] || (int) $fresh['granted_at'] > 0,
    'confirmations' => $state['confirmations'],
    'required'      => $state['required'],
    // `*_btc` adları GERİYE DÖNÜK korunuyor (eski ekran bunları okuyor);
    // gerçekte siparişin coin'i cinsindendir → `coin` alanı da gönderilir.
    'coin'          => $state['coin'],
    'received_btc'  => round($state['received'] / 100000000, 8),
    'expected_btc'  => (float) $fresh['btc_amount'],
    'expires_in'    => max(0, (int) $fresh['expires_at'] - time()),
], JSON_UNESCAPED_SLASHES);
