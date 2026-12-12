<?php
/**
 * payment/last.php — "Bu oyuncunun son bekleyen ödeme siparişi hangisi?"
 *
 * Neden var: Client 15.200 ödeme URL'ini kendi gömülü provider tablosundan üretiyor ve
 * bizim Bitcoin sağlayıcımızı tanımadığı için boş pencere (about:blank) açıyor.
 * index.php'deki köprü o boş pencereyi yakalar; ShopCheckout yanıtını yakalayamadığı
 * durumda bu uç noktadan siparişi öğrenip pencereyi ödeme sayfasına yönlendirir.
 *
 * GÜVENLİK: Oyuncu kimliği ssid çerezinden doğrulanır (tahmin edilemez, 32 hex).
 * Yalnız o oyuncuya ait, süresi dolmamış, henüz ödenmemiş sipariş döner.
 */

declare(strict_types=1);

ini_set('display_errors', '0');
require_once __DIR__ . '/../settings.php';
require_once __DIR__ . '/../sf/error_logging.php';
require_once __DIR__ . '/../sf/trace.php';
require_once __DIR__ . '/../sf/payment.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

/* ═══ DAR CORS — TEK PLAY ICIN GEREKLI  (D-250) ═══════════════════════════════
 * ★ NEDEN: bu ucun kimlik kaynagi `ssid` COREZI ve o cerez HOST'A OZEL. Tek PLAY
 *   mimarisinde sayfa `roadpvp.online`da, oturum `s3.roadpvp.online`da. Sayfa
 *   goreli yolla cagirsa cerez GITMEZ (401) ve DB de s1'e duserdi; bu yuzden
 *   `index.php` istegi dunya host'una atiyor — yani CROSS-ORIGIN.
 *   `credentials: 'include'` ile cross-origin istekte tarayici, sunucu ACIKCA
 *   izin vermezse yaniti JS'e VERMEZ.
 *
 * ⚠️ `*` KULLANILAMAZ ve kullanilmamali: kimlik bilgili isteklerde tarayici
 *    joker degeri zaten reddeder. Origin `sf_world_origin_ok()` ile KAPALI
 *    LISTEDEN geciyor — yalniz kendi taban alan adimiz ve TANIMLI dunyalar.
 * ⚠️ `Vary: Origin` sart: yanit origin'e gore degisiyor, arada bir vekil/CDN
 *    tek yaniti tum origin'lere servis etmesin.
 * ⚠️ Eslesme yoksa HICBIR CORS basligi gonderilmez — ayni host'tan gelen normal
 *    cagri (APK / dogrudan `sN.` girisi) zaten basliksiz calisir. */
$__corsOrigin = function_exists('sf_world_origin_ok')
    ? sf_world_origin_ok((string) ($_SERVER['HTTP_ORIGIN'] ?? ''))
    : '';
if ($__corsOrigin !== '') {
    header('Access-Control-Allow-Origin: ' . $__corsOrigin);
    header('Access-Control-Allow-Credentials: true');
    header('Vary: Origin');
}

$ssid = (string) ($_COOKIE['ssid'] ?? '');
if (!preg_match('/^[a-f0-9]{32}$/i', $ssid)) {
    http_response_code(401);
    echo json_encode(['error' => 'no_session']);
    exit;
}

try {
    $stmt = $db->prepare('SELECT ID FROM players WHERE ssid = :s LIMIT 1');
    $stmt->execute([':s' => $ssid]);
    $player = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$player) {
        http_response_code(401);
        echo json_encode(['error' => 'invalid_session']);
        exit;
    }

    $playerId = (int) $player['ID'];

    // En son açılmış, henüz verilmemiş sipariş
    // `created_at` jeton tabanı olduğu için SELECT'e eklendi (N1a).
    $stmt = $db->prepare(
        "SELECT id, address, created_at FROM shop_orders
         WHERE player_id = :pid AND granted_at = 0 AND expires_at > :now
         ORDER BY id DESC LIMIT 1"
    );
    $stmt->execute([':pid' => $playerId, ':now' => time()]);
    $order = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$order) {
        echo json_encode(['error' => 'no_pending_order']);
        exit;
    }

    $token = sf_pay_token($order);
    /* ⚠️ ODEME EKRANI BU DUNYANIN HOST'UNDA ACILMALI  (D-250)
       `$clientWeb` SABIT (`s1.roadpvp.online`). Siparis hangi veritabaninda
       bulunduysa odeme ekrani da orada acilmali: `pay.php?order=` yolu siparisi
       kendi DB'sinde arar ve host'tan baska bir isaret yoktur ⇒ s1'e yollamak
       World2+ oyuncusunda "siparis bulunamadi" demekti.
       ⚠️ Istek host'u KAPALI LISTEDEN geciyor (`sf_world_host_ok`) — uydurma bir
          `Host:` basligi oyuncuyu baska bir alan adina yonlendiremez. Eslesmezse
          `$clientWeb` yedegi kalir (D-248'deki odeme host'u ile ayni duruş). */
    $__lastHost = (string) ($clientWeb ?? 'localhost');
    $__lastReq  = strtolower((string) ($_SERVER['HTTP_HOST'] ?? ''));
    if ($__lastReq !== '' && function_exists('sf_world_host_ok') && sf_world_host_ok($__lastReq)) {
        $__lastHost = $__lastReq;
    }
    $url   = 'https://' . $__lastHost . '/payment/pay.php?order=' . (int) $order['id'] . '&t=' . $token;
    $__lastWorld = (int) ($sfRequestWorldNo ?? 0);
    if ($__lastWorld > 0) {
        $url .= '&sf_world=' . $__lastWorld;
    }

    echo json_encode(['url' => $url, 'order' => (int) $order['id']], JSON_UNESCAPED_SLASHES);
} catch (Throwable $e) {
    http_response_code(500);
    echo json_encode(['error' => 'server_error']);
}
