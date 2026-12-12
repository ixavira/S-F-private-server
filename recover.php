<?php
/**
 * recover.php — HESAP KURTARMA (kurtarma koduyla şifre sıfırlama)
 *
 * ROADMAP Web Shop md.9: "Şifre değiştirmek ve unutulan hesabı kurtarmak bu
 * kodlarla yapılır." Kodlar `menu/sections/settings.php` üzerinden üretilir.
 *
 * ⚠️ BU SAYFA GİRİŞ GEREKTİRMEZ — kilitlenen oyuncu için tek yol bu. Bu yüzden
 *    saldırı yüzeyi olarak ele alındı:
 *
 *  1) KULLANICI ADI SIZDIRMA YOK: yanlış isim de, yanlış kod da AYNI mesajı verir.
 *     Aksi halde sayfa bir "hesap var mı?" oracle'ına dönerdi.
 *  2) Kod DB'de `sha256(kod . $passSalt)` olarak aranır; açık kod hiç saklanmaz.
 *  3) TEK KULLANIMLIK: kod kullanılınca `used_at` işaretlenir. Şifre yalnız
 *     işaretleme BAŞARILI olursa değişir (koşullu UPDATE + rowCount kontrolü) →
 *     iki sekmeden aynı anda denense bile kod ikinci kez geçmez.
 *  4) IP başına saatlik deneme sınırı (kaba kuvvete karşı ek katman; kodun kendisi
 *     zaten ~120 bit entropiye sahip).
 *  5) Şifre saklama biçimi oyunla BİREBİR: `sha1(düzMetin . $passSalt)`.
 */

declare(strict_types=1);

ini_set('display_errors', '0');
require_once __DIR__ . '/settings.php';
require_once __DIR__ . '/sf/error_logging.php';
require_once __DIR__ . '/sf/misc.php';        // Misc::getRegistrationIp (vekil-farkında)

const RECOVER_PW_MIN = 4;
const RECOVER_PW_MAX = 64;
const RECOVER_MAX_TRIES_PER_HOUR = 10;

function rec_e(?string $s): string { return htmlspecialchars((string) $s, ENT_QUOTES, 'UTF-8'); }

/** Kod → hash. menu/sections/settings.php ile AYNI formül olmak ZORUNDA. */
function rec_hash(string $code, string $salt): string
{
	$norm = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $code) ?? '');
	return hash('sha256', $norm . $salt);
}

function rec_schema(PDO $db): void
{
	try {
		$db->exec("CREATE TABLE IF NOT EXISTS player_recovery_codes (
			player_id INT UNSIGNED NOT NULL,
			code_hash CHAR(64) NOT NULL,
			created_at BIGINT NOT NULL DEFAULT 0,
			used_at BIGINT NOT NULL DEFAULT 0,
			PRIMARY KEY (player_id, code_hash),
			KEY idx_hash (code_hash)
		) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
		$db->exec("CREATE TABLE IF NOT EXISTS recovery_attempts (
			ip VARCHAR(45) NOT NULL,
			hour_bucket INT NOT NULL,
			tries INT NOT NULL DEFAULT 0,
			PRIMARY KEY (ip, hour_bucket)
		) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
	} catch (Throwable $e) {
		// Zaten varsa sorun değil.
	}
}

/** Bu IP bu saat içinde çok mu denedi? (deneme sayacını da artırır) */
function rec_rate_limited(PDO $db, string $ip): bool
{
	$bucket = (int) floor(time() / 3600);
	try {
		$db->prepare('INSERT INTO recovery_attempts (ip, hour_bucket, tries) VALUES (:i, :b, 1)
		              ON DUPLICATE KEY UPDATE tries = tries + 1')
		   ->execute([':i' => $ip, ':b' => $bucket]);
		$q = $db->prepare('SELECT tries FROM recovery_attempts WHERE ip = :i AND hour_bucket = :b');
		$q->execute([':i' => $ip, ':b' => $bucket]);
		return ((int) ($q->fetch(PDO::FETCH_ASSOC)['tries'] ?? 0)) > RECOVER_MAX_TRIES_PER_HOUR;
	} catch (Throwable $e) {
		return false;   // sayaç çalışmıyorsa kurtarmayı tamamen engelleme
	}
}

$msg = null; $msgType = 'err';
$salt = (string) ($GLOBALS['passSalt'] ?? '');
/* ⚠️ HAM `REMOTE_ADDR` DEĞİL (D-125): Cloudflare proxy'si arkasında `REMOTE_ADDR`
   CF kenar sunucusunun IP'si olur → bu hız sınırı oyuncu başına değil TÜM
   SUNUCUYA uygulanır (ilk 3 denemeden sonra kimse şifre kurtaramaz).
   `getRegistrationIp()` yalnız `$trustedProxyIps` içindeki bir vekilden gelen
   `CF-Connecting-IP` başlığına bakar; onun dışında REMOTE_ADDR'da kalır. */
$ip   = Misc::getRegistrationIp();
if ($ip === '') { $ip = '0.0.0.0'; }

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
	$name = trim((string) ($_POST['name'] ?? ''));
	$code = (string) ($_POST['code'] ?? '');
	$new  = (string) ($_POST['new'] ?? '');
	$new2 = (string) ($_POST['new2'] ?? '');

	rec_schema($db);

	// Aynı jenerik mesaj: isim mi kod mu yanlış, DIŞARIYA BELLİ ETME.
	$generic = 'Character name or recovery code is not valid.';

	if ($salt === '') {
		$msg = 'Server configuration is incomplete.';
	} elseif ($name === '' || $code === '' || $new === '') {
		$msg = 'Please fill in all fields.';
	} elseif ($new !== $new2) {
		$msg = 'The new passwords do not match.';
	} elseif (mb_strlen($new) < RECOVER_PW_MIN || mb_strlen($new) > RECOVER_PW_MAX) {
		$msg = 'New password must be ' . RECOVER_PW_MIN . '-' . RECOVER_PW_MAX . ' characters long.';
	} elseif (rec_rate_limited($db, $ip)) {
		$msg = 'Too many attempts. Please try again later.';
	} else {
		try {
			$hash = rec_hash($code, $salt);

			// İsim + kod BİRLİKTE eşleşmeli; kod başka hesaba aitse geçmez.
			$q = $db->prepare('SELECT p.ID FROM players p
			                   INNER JOIN player_recovery_codes r ON r.player_id = p.ID
			                   WHERE p.name = :n AND r.code_hash = :h AND r.used_at = 0 LIMIT 1');
			$q->execute([':n' => $name, ':h' => $hash]);
			$row = $q->fetch(PDO::FETCH_ASSOC);

			if (!$row) {
				$msg = $generic;
			} else {
				$pid = (int) $row['ID'];
				$db->beginTransaction();

				// ★ ÖNCE kodu tüket (koşullu). rowCount 1 değilse başka bir istek
				//   aynı kodu kullanmış demektir → şifreye DOKUNMA.
				$use = $db->prepare('UPDATE player_recovery_codes SET used_at = :now
				                     WHERE player_id = :p AND code_hash = :h AND used_at = 0');
				$use->execute([':now' => time(), ':p' => $pid, ':h' => $hash]);

				if ($use->rowCount() !== 1) {
					$db->rollBack();
					$msg = $generic;
				} else {
					$db->prepare('UPDATE players SET password = :pw WHERE ID = :id')
					   ->execute([':pw' => sha1($new . $salt), ':id' => $pid]);
					$db->commit();
					$msg = 'Password reset. You can log in with your new password now. '
					     . 'That recovery code is used up.';
					$msgType = 'ok';
				}
			}
		} catch (Throwable $ex) {
			if ($db->inTransaction()) $db->rollBack();
			$msg = 'Recovery failed, please try again.';
		}
	}
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= rec_e($gameName) ?> — Account Recovery</title>
<link rel="shortcut icon" href="/shop/img/favicon.ico">
<link rel="stylesheet" href="/res/ui/gameframe.css">
<style>
.wrap{max-width:520px;margin:0 auto;padding:26px 12px}
.box{border:28px solid transparent;border-image:url("/res/img/sfgame/window3.png") 36 fill stretch;padding:18px 24px 24px}
h1{margin:0 0 4px;font-size:19px;color:var(--gf-gold-bright);text-shadow:0 1px 3px #000}
.sub{font-size:11.5px;color:var(--gf-dim);margin-bottom:14px}
label{display:block;font-size:11.5px;color:var(--gf-dim);margin:12px 0 4px}
input{width:100%;box-sizing:border-box;min-height:34px;padding:0 11px;border-radius:5px;
      background:rgba(0,0,0,.35);border:1px solid var(--gf-line);color:#e6f1f7;font-family:inherit;font-size:13px}
button{display:inline-flex;align-items:center;justify-content:center;width:100%;min-height:36px;
       margin-top:16px;border-radius:5px;cursor:pointer;font-weight:bold;font-size:12.5px;
       background:linear-gradient(180deg,#14414f,#0a222b);border:1px solid rgba(232,196,106,.55);
       color:var(--gf-gold-bright);text-shadow:0 1px 2px #000;font-family:inherit}
button:hover{background:linear-gradient(180deg,#1a5163,#0d2c37);border-color:var(--gf-gold)}
.msg{padding:10px 13px;border-radius:5px;margin-bottom:12px;font-size:12.5px}
.msg.err{background:rgba(220,80,80,.14);border:1px solid rgba(220,80,80,.45);color:var(--gf-err)}
.msg.ok{background:rgba(70,190,120,.14);border:1px solid rgba(70,190,120,.45);color:var(--gf-ok)}
.hint{font-size:11px;color:var(--gf-dim);line-height:1.6;margin-top:14px}
</style>
</head>
<body class="gf-page">
<div class="wrap">
  <div class="box">
    <h1>Account Recovery</h1>
    <div class="sub">Locked out? Use one of your recovery codes to set a new password.</div>

    <?php if ($msg !== null): ?>
      <div class="msg <?= rec_e($msgType) ?>"><?= rec_e($msg) ?></div>
    <?php endif; ?>

    <form method="post">
      <label for="name">Character name</label>
      <input id="name" name="name" maxlength="26" required>

      <label for="code">Recovery code</label>
      <input id="code" name="code" placeholder="XXXX-XXXX-XXXX-XXXX-XXXX-XXXX"
             style="font-family:monospace;letter-spacing:.5px" required>

      <label for="new">New password</label>
      <input id="new" type="password" name="new" minlength="<?= RECOVER_PW_MIN ?>" maxlength="<?= RECOVER_PW_MAX ?>" required>

      <label for="new2">New password (repeat)</label>
      <input id="new2" type="password" name="new2" minlength="<?= RECOVER_PW_MIN ?>" maxlength="<?= RECOVER_PW_MAX ?>" required>

      <button type="submit">Reset password</button>
    </form>

    <p class="hint">
      Each code works only once. Codes are generated from the in-game menu under
      <b>Settings &rarr; Recovery Codes</b> and are stored hashed &mdash; if you lose them and have
      no code left, the account cannot be recovered this way.
    </p>
  </div>
</div>
</body>
</html>
