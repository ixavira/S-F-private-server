<?php
/**
 * chat/api.php — HATA BİLDİRİMİ JSON UCU
 *
 * ⛔ WEB SOHBETİ KALDIRILDI (kullanıcı kararı: *"chat sistemi komple
 *    kaldırılacak, alt menüde sadece webshop ve bug report olacak"*).
 *    Bu dosya eskiden dört işe bakıyordu: `poll` · `send` · `pm` · `bug`.
 *    İlk üçü ve motorları (`sf/webchat.php`, `chat/index.php`,
 *    `res/ui/webchat.js`) silindi. Geriye YALNIZ `bug` kaldı.
 *
 * ⚠️ DOSYA YOLU BİLEREK DEĞİŞMEDİ (`/chat/api.php`). Adı artık yanıltıcı ama
 *    genel bir URL: değiştirmek istemci tarafını (`res/ui/bugreport.js`),
 *    sunucudaki yönlendirmeleri ve olası WAF kurallarını aynı anda ilgilendirir.
 *    Kazancı yalnız isim güzelliği olurdu; klasör zaten `bug.php`yi barındırıyor.
 *
 * ═══ KİMLİK ═══
 * `menu/config.php` üzerinden `ssid` çerezi — panelle ve mağazayla AYNI oturum.
 * Ayrı bir kimlik yolu açılmadı: ikinci bir giriş yüzeyi ikinci bir açık demek.
 *
 * ⚠️ CSRF: gönderim jeton ister (`sf_admin_csrf('bugreport')`). Jeton menü/panelle
 *    aynı üreticiden gelir — oyuncu için de çalışır, çünkü fonksiyon yalnız
 *    ssid+salt kullanıyor, yetkiye bakmıyor.
 */

declare(strict_types=1);

require_once __DIR__ . '/../menu/config.php';   // $db + oturum + sf/admin.php
require_once __DIR__ . '/../sf/bugban.php';     // spam yapani engelleme (sohbetten kalan tek parca)
require_once __DIR__ . '/../sf/captcha.php';    // hata bildiriminde zorunlu (N1c motoru)

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');

/** JSON basıp çıkar. */
function sf_bug_out(array $data, int $code = 200): never
{
    http_response_code($code);
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

$player = menu_current_player($db);
if (!is_array($player)) {
    sf_bug_out(['ok' => false, 'error' => 'not_signed_in'], 401);
}

$pid = (int) $player['ID'];
$now = (int) time();
sf_bugban_schema($db);

/* Tek iş var; başka bir `a` değeri gelirse kabul etme. Eskiden `poll` varsayılandı
   ve boş istek sohbet çeker gibi davranırdı — o yol kapandı. */
$action = (string) ($_GET['a'] ?? $_POST['a'] ?? '');
if ($action !== 'bug') {
    sf_bug_out(['ok' => false, 'error' => 'unknown_action'], 404);
}
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    sf_bug_out(['ok' => false, 'error' => 'post_required'], 405);
}
if (!hash_equals(sf_admin_csrf('bugreport'), (string) ($_POST['t'] ?? ''))) {
    sf_bug_out(['ok' => false, 'error' => 'bad_token'], 400);
}

/* ★ AYRI BİR "BUG" TABLOSU YOK — mevcut destek talebi sistemi kullanılıyor
   (`shop_tickets` + `shop_ticket_messages`). Böylece hata bildirimleri
   yetkilinin ZATEN baktığı kuyruğa düşüyor; ikinci bir kuyruk açsaydık
   biri kaçınılmaz olarak okunmadan kalırdı. Konu "[BUG]" ile işaretleniyor. */
$subject = trim((string) ($_POST['subject'] ?? ''));
$body    = trim((string) ($_POST['body'] ?? ''));
if ($subject === '' || $body === '') {
    sf_bug_out(['ok' => false, 'error' => 'Please fill in both fields.']);
}
if (mb_strlen($subject) > 120) { $subject = mb_substr($subject, 0, 120); }
if (mb_strlen($body) > 4000)   { $body = mb_substr($body, 0, 4000); }

/* Yasaklı oyuncu bildirim açamaz. */
if (sf_bugban_state($db, $pid, $now)['banned']) {
    sf_bug_out(['ok' => false, 'error' => 'You are banned from submitting reports.']);
}

/* ★★★ CAPTCHA ZORUNLU (kullanıcı isteği 2026-07-28).
   Hata bildirimi ticket AÇIYOR — yani doğrudan veritabanına yazan, herkese
   açık bir yol. Captcha olmadan bir betik dakikada yüzlerce ticket üretip
   kuyruğu ve tabloyu şişirebilirdi. Destek talebi ekranı zaten korunuyordu
   (N1c); burası korunmasız kalsaydı koruma anlamsız olurdu — saldırgan
   korunmayan kapıyı kullanırdı.
   ⚠️ Motor `sf/captcha.php`; doğrulama TEK yerde. Kapsam `bugreport` →
      başka ekranda çözülmüş jeton burada geçmez. Jeton tek kullanımlık. */
if (!sf_captcha_verify($db,
        (string) ($_POST['captcha_token'] ?? ''),
        (string) ($_POST['captcha_answer'] ?? ''),
        'bugreport')) {
    sf_bug_out(['ok' => false, 'error' => 'Security check failed — please try the code again.']);
}

try {
    $db->beginTransaction();
    /* Aynı oyuncunun AÇIK bug talebi sayısını sınırla — kuyruk şişmesin. */
    $st = $db->prepare("SELECT COUNT(*) FROM shop_tickets
                        WHERE player_id = :p AND status = 'open' AND subject LIKE '[BUG]%'");
    $st->execute([':p' => $pid]);
    if ((int) $st->fetchColumn() >= 5) {
        $db->rollBack();
        sf_bug_out(['ok' => false, 'error' => 'You already have 5 open bug reports.']);
    }
    $db->prepare("INSERT INTO shop_tickets (player_id, subject, status, created_at, updated_at)
                  VALUES (:p, :s, 'open', NOW(), NOW())")
       ->execute([':p' => $pid, ':s' => '[BUG] ' . $subject]);
    $tid = (int) $db->lastInsertId();
    $db->prepare('INSERT INTO shop_ticket_messages (ticket_id, sender_id, is_admin, message)
                  VALUES (:t, :s, 0, :m)')
       ->execute([':t' => $tid, ':s' => $pid, ':m' => $body]);
    $db->commit();
    sf_log_game_event('bugreport.created', ['player' => $pid, 'ticket' => $tid]);

    /* ★ DISCORD BILDIRIMI (liste md.20) — commit'ten SONRA.
       ⚠️ MESAJ ICERIGI (`$body`) GONDERILMEZ; yalniz kim, hangi baslikla,
          hangi numarayla actı. Icerigi okumak icin admin paneli var.
          Gizlilik kurali: sf/discord.php basi. */
    if (function_exists('sf_discord_notify')) {
        $__ad = '';
        try {
            $__q = $db->prepare('SELECT name FROM players WHERE ID = :p');
            $__q->execute([':p' => $pid]);
            $__ad = (string) $__q->fetchColumn();
        } catch (Throwable $e) { /* ad okunamazsa bos gecer */ }
        sf_discord_notify('ticket', 'Yeni bug report', [
            'Oyuncu' => $__ad !== '' ? $__ad : ('#' . $pid),
            'Konu'   => $subject,
            'Talep'  => '#' . $tid,
        ], 0xE67E22);
    }
    sf_bug_out(['ok' => true, 'error' => '', 'ticket' => $tid]);
} catch (Throwable $e) {
    if ($db->inTransaction()) { $db->rollBack(); }
    sf_log_game_event('bugreport.failed', ['player' => $pid, 'message' => $e->getMessage()]);
    sf_bug_out(['ok' => false, 'error' => 'Could not submit the report.']);
}
