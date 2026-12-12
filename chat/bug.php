<?php
/**
 * chat/bug.php — HATA BİLDİRİMİ EKRANI
 *
 * ★ Alt çubuktaki BUG REPORT düğmesi doğrudan burayı açar.
 *   ⛔ Web sohbeti KALDIRILDI; alt çubukta yalnız WEBSHOP ve BUG REPORT var.
 *      Bu ekranın sohbetle bağı kalmadı (eskiden CSS/şema oradan geliyordu).
 *
 * ⚠️ NEDEN IFRAME SAYFASI: oyun bir Unity WebGL yapısı ve klavye olaylarını
 *    `document` seviyesinde kendine alıyor — form doğrudan oyun sayfasına
 *    basılsaydı YAZI YAZILAMAZDI. iframe ayrı belge olduğu için Unity'nin
 *    dinleyicileri oraya ulaşmıyor (webshop da tam olarak bu yüzden çalışıyor).
 *    Oyun istemcisine (`res/sfgame3/*`) DOKUNULMUYOR.
 *
 * ⚠️ CAPTCHA ZORUNLU (kullanıcı isteği): bu ekran doğrudan ticket açıyor, yani
 *    herkese açık bir veritabanı yazma yolu. Korumasız bırakılsaydı bir betik
 *    dakikada yüzlerce kayıt üretebilirdi. Motor `sf/captcha.php` (N1c) —
 *    doğrulama TEK yerde, burada tekrarlanmıyor; sunucu tarafı `chat/api.php`
 *    içinde ayrıca denetleniyor.
 *
 * ⚠️ Gönderim `chat/api.php?a=bug` üzerinden: ticket açma mantığı orada, tek yerde.
 *    Bu dosya yalnız EKRAN.
 */

declare(strict_types=1);

require_once __DIR__ . '/../menu/config.php';
require_once __DIR__ . '/../sf/bugban.php';
require_once __DIR__ . '/../sf/captcha.php';
require_once __DIR__ . '/../sf/misc.php';     // Misc::getRegistrationIp (vekil-farkında)

$player = menu_current_player($db);
sf_bugban_schema($db);

if (!function_exists('e')) {
    function e(?string $s): string { return htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8'); }
}

$signedIn = is_array($player);
$csrf     = $signedIn ? sf_admin_csrf('bugreport') : '';

/* Oyuncunun açık hata bildirimleri — "gönderdim mi?" sorusunu ekranda cevapla. */
$open = [];
if ($signedIn) {
    try {
        $st = $db->prepare("SELECT id, subject, status, updated_at FROM shop_tickets
                            WHERE player_id = :p AND subject LIKE '[BUG]%'
                            ORDER BY id DESC LIMIT 5");
        $st->execute([':p' => (int) $player['ID']]);
        $open = $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
    } catch (Throwable $ex) { }
}
?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title>Report a bug</title>
<link rel="stylesheet" href="/res/ui/bottombar.css?v=<?= @filemtime(__DIR__ . '/../res/ui/bottombar.css') ?: 1 ?>">
<style><?= sf_captcha_css() ?></style>
</head>
<body class="wc-body wc-bugpage">

<?php if (!$signedIn): ?>
	<div class="wc-empty" style="padding:40px 16px">
		No session found. Please open this from inside the game.
	</div>
<?php else: ?>

<?php /* Başlık simgesi: parşömen + böcek. Satır içi SVG — dış istek yok, ek
         dosya yok (bu ekran için görsel verilmedi, tema CSS/SVG ile kuruldu). */ ?>
<div class="wc-bughead">
	<span>
		<svg class="wc-ic" viewBox="0 0 24 24" fill="none" stroke="currentColor"
		     stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
			<path d="M6 3h9l3 3v15H6z"/>
			<ellipse cx="12" cy="13" rx="2.6" ry="3.4"/>
			<path d="M12 9.6V8M9.4 11.4 7.6 10.4M14.6 11.4l1.8-1M9.2 14.6l-1.8.9M14.8 14.6l1.8.9"/>
		</svg>
		Report a bug
	</span>
	<button type="button" class="wc-bugclose" id="wc-bug-close" title="Close">&times;</button>
</div>

<form class="wc-bugform" id="wc-form-bug" autocomplete="off">
	<input type="hidden" name="t" value="<?= e($csrf) ?>">

	<div class="wc-field">
		<label for="wc-bug-subject">Title</label>
		<input type="text" class="wc-input" id="wc-bug-subject" name="subject" maxlength="120"
		       placeholder="Arena counter stuck at 0/10">
	</div>

	<div class="wc-field">
		<label for="wc-bug-body">What happened?</label>
		<textarea class="wc-textarea" id="wc-bug-body" name="body" maxlength="4000"
		          placeholder="What did you do, what happened, and what did you expect instead?&#10;Steps to reproduce help a lot."></textarea>
	</div>

	<div class="wc-field wc-seal">
		<?php /* Captcha "güvenlik mührü" kabının İÇİNDE. ⚠️ Sarmalayıcı YALNIZ
		         görsel: doğrulama `chat/api.php` içinde ve buradaki hiçbir şey
		         ona dokunmuyor. `sf_captcha_field()` çağrısı DEĞİŞMEDİ. */ ?>
		<span class="wc-seal-t">
			<svg viewBox="0 0 24 24" fill="none" stroke="#7fc9c3" stroke-width="2"
			     stroke-linecap="round" aria-hidden="true">
				<path d="M12 3 4 6v6c0 4.4 3.4 7.7 8 9 4.6-1.3 8-4.6 8-9V6l-8-3Z"/>
			</svg>Security seal
		</span>
		<?php /* ⚠️ IP yalnız captcha'nın hız sınırı için.
		         Eskiden ham `REMOTE_ADDR` okunuyordu; sebebi `menu/config.php`in
		         `sf/misc.php`'yi yüklememesi ve sayfanın "Class Misc not found"
		         ile tam burada ölmesiydi. ⇒ Çözüm yukarıda: dosyanın başında
		         `sf/misc.php` açıkça require ediliyor.
		         Neden gerekli (D-125): Cloudflare proxy'si arkasında `REMOTE_ADDR`
		         CF kenar IP'si olur → captcha hız sınırı oyuncu başına değil TÜM
		         SUNUCUYA uygulanırdı. */ ?>
		<?= sf_captcha_field($db, 'bugreport', Misc::getRegistrationIp()) ?>
	</div>

	<div class="wc-bugfoot">
		<div class="wc-note" id="wc-note-bug">
			This opens a support ticket on your account. Read replies in the menu under Support.
		</div>
		<button type="submit" class="wc-send" id="wc-bug-send">Send report</button>
	</div>
</form>

<?php if ($open): ?>
	<div class="wc-buglist">
		<div class="wc-buglist-title">Your recent reports</div>
		<?php foreach ($open as $t): ?>
			<div class="wc-bugrow">
				<span class="wc-tag <?= $t['status'] === 'open' ? 'pm' : '' ?>"><?= e((string) $t['status']) ?></span>
				<span class="wc-bugsub">#<?= (int) $t['id'] ?> · <?= e(preg_replace('~^\[BUG\]\s*~', '', (string) $t['subject'])) ?></span>
			</div>
		<?php endforeach; ?>
	</div>
<?php endif; ?>

<?php
/* ═══ ANA PENCERENIN ORIGIN'I — DOGRULANARAK ALINIR  (D-250) ═══════════════════
 * ★ NEDEN: tek PLAY mimarisinde bu pencere oyuncunun dunyasinda acilir
 *   (`s3.roadpvp.online`) ama sayfa `roadpvp.online`dadir. `postMessage`in
 *   hedef origin'i ANA PENCERENIN origin'i olmali; cross-origin oldugu icin
 *   iframe onu kendisi OKUYAMAZ (`parent.location` engelli). Alt cubuk bu yuzden
 *   `?po=` ile bildiriyor.
 * ⚠️ DOGRULANIYOR — gelen deger DOGRUDAN kullanilmaz. Yalniz kendi alan
 *    adimiz kabul: `https://roadpvp.online` veya `https://sN.roadpvp.online`
 *    (N tanimli bir dunya). Eslesmezse kendi origin'imize duser, yani mesaj
 *    yalniz ayni host'a gider — eski davranis. Boylece `po` bir saldirgana
 *    mesaji kendi alan adina yollatma imkani VERMEZ.
 * ⚠️ `postMessage` yuku sir tasimiyor (`{wc:'closebug'}`) ama `'*'` yazmak
 *    aliskanlik olarak yanlis; kapali liste tutuluyor. */
$__poIzinli = function_exists('sf_world_origin_ok')
    ? sf_world_origin_ok((string) ($_GET['po'] ?? ''))
    : '';
?>
<script>window.WC_TOKEN = <?= json_encode($csrf) ?>;
window.WC_PARENT_ORIGIN = <?= json_encode($__poIzinli) ?>;</script>
<script src="/res/ui/bugreport.js?v=<?= @filemtime(__DIR__ . '/../res/ui/bugreport.js') ?: 1 ?>"></script>
<?php endif; ?>
</body>
</html>
