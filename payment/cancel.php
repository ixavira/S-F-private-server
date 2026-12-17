<?php
/**
 * payment/cancel.php — Oyuncu bekleyen ödeme siparişini iptal eder.
 *
 * Kural: yalnız HENÜZ ÖDENMEMİŞ ve verilmemiş sipariş iptal edilebilir.
 * Zincire para gelmişse iptal edilmez (aksi halde ödenen para karşılıksız kalırdı) —
 * bu durumda oyuncu ticket açar, admin manuel tamamlar.
 */

declare(strict_types=1);

ini_set('display_errors', '0');
require_once __DIR__ . '/../settings.php';
require_once __DIR__ . '/../sf/error_logging.php';
require_once __DIR__ . '/../sf/trace.php';
require_once __DIR__ . '/../sf/payment.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

$orderId = (int) ($_GET['order'] ?? $_POST['order'] ?? 0);
$token   = (string) ($_GET['t'] ?? $_POST['t'] ?? '');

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

if ((int) $order['granted_at'] > 0) {
    echo json_encode(['error' => 'already_completed', 'message' => 'This order is already completed.']);
    exit;
}

// Zincirde para var mı? Varsa iptal ETME (ödenmiş parayı yok saymayalım).
// Coin seçilmemişse gerçek adres yok → zincir sorgusu atlanır (N1a).
$hasAddress = !sf_pay_order_needs_coin($order) && !sf_pay_order_is_giftcard($order);
$chain = !$hasAddress
    ? null
    : sf_pay_check_address((string) $order['address'], (string) $order['coin']);
if ($chain === null && $hasAddress) {
    echo json_encode(['error' => 'lookup_failed', 'message' => 'Payment verification is unavailable. Please try again later.']);
    exit;
}
if ((int)$order['received_satoshi'] > 0 || (int)($chain['received'] ?? 0) > 0) {
    echo json_encode([
        'error'   => 'payment_detected',
        'message' => 'A payment was already detected for this order. It cannot be cancelled. If it does not complete, please open a support ticket with order #' . (int) $order['id'] . '.',
    ]);
    exit;
}

try {
    $stmt = $db->prepare("UPDATE shop_orders SET status = 'cancelled', expires_at = :now WHERE id = :id AND granted_at = 0 AND received_satoshi = 0 AND status = :previous");
    $stmt->execute([':now' => time(), ':id' => $orderId, ':previous' => $order['status']]);
    if ($stmt->rowCount() !== 1) {
        echo json_encode(['error' => 'order_changed', 'message' => 'Order updated. Refresh before trying again.']);
        exit;
    }

    sf_log_game_event('btc.order_cancelled', [
        'order'     => $orderId,
        'player_id' => (int) $order['player_id'],
        'address'   => $order['address'],
    ]);

    echo json_encode(['ok' => true, 'status' => 'cancelled']);
} catch (Throwable $e) {
    http_response_code(500);
    echo json_encode(['error' => 'server_error']);
}
