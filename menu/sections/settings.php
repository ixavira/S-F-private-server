<?php
/**
 * menu/sections/settings.php — Oyuncu ayarları (Faz 7 md.2)
 *
 * Şifre değiştirme + hesap özeti + KURTARMA KODLARI (ROADMAP Web Shop md.9).
 *
 * Şifre şeması oyunla BİREBİR: DB'de `sha1(düzMetin . $passSalt)` saklanır
 * (req.php accountcreate ile aynı; salt artık settings.php'de tek kaynak).
 * Giriş doğrulaması challenge-response olduğundan (req.php:5560
 * `sha1(storedHash . nonce)`), burada saklama biçimini bozmamak KRİTİK.
 *
 * ─── KURTARMA KODLARI ───────────────────────────────────────────────────
 * Kullanıcı isteği: "kripto cüzdanı tarzı kurtarma kodları; kodlar hash'lenerek
 * saklanmalı, tek kullanımlık, gösterim bir kez."
 *
 * ⚠️ TASARIM KARARLARI:
 *  - Kodlar DB'de AÇIK saklanmaz: `sha256(kod . $passSalt)`. DB sızsa bile kodlar
 *    kullanılamaz; sunucu da kodu geri gösteremez (bir kez gösterilir, o kadar).
 *  - Entropi: 24 karakter × 32'lik alfabe ≈ 120 bit → kaba kuvvet pratikte imkânsız.
 *    Karışan karakterler (0/O, 1/I/L) alfabeden ÇIKARILDI (elle yazılabilsin).
 *  - Yeni set üretilince ESKİ SET SİLİNİR — yoksa eski kodlar sonsuza dek geçerli kalırdı.
 *  - Kullanım (şifre sıfırlama) giriş GEREKTİRMEZ → ayrı, herkese açık `recover.php`.
 */

declare(strict_types=1);

/** @var array $player @var PDO $db */
$playerId = (int) $player['ID'];
$msg = null;
$msgType = 'ok';
$freshCodes = null;   // yalnız üretildiği istekte doludur — BİR KEZ gösterilir

const MENU_PW_MIN = 4;
const MENU_PW_MAX = 64;
const MENU_RECOVERY_CODE_COUNT = 8;

/** Kurtarma kodu tablosu (yoksa oluştur). */
function menu_recovery_schema(PDO $db): void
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
	} catch (Throwable $e) {
		// Zaten varsa sorun değil.
	}
}

/** Okunabilir, yüksek entropili kod: XXXX-XXXX-XXXX-XXXX-XXXX-XXXX */
function menu_make_recovery_code(): string
{
	$alphabet = 'ABCDEFGHJKMNPQRSTUVWXYZ23456789'; // 0/O ve 1/I/L yok
	$len = strlen($alphabet);
	$groups = [];
	for ($g = 0; $g < 6; $g++) {
		$s = '';
		for ($i = 0; $i < 4; $i++) $s .= $alphabet[random_int(0, $len - 1)];
		$groups[] = $s;
	}
	return implode('-', $groups);
}

/** Kod → DB'de saklanan hash. Tek dönüşüm noktası (recover.php da bunu kullanır). */
function menu_recovery_hash(string $code, string $salt): string
{
	// Normalize: kullanıcı küçük harf/boşlukla yazabilir.
	$norm = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $code) ?? '');
	return hash('sha256', $norm . $salt);
}

/** Kullanılmamış kod sayısı. */
function menu_recovery_unused(PDO $db, int $pid): int
{
	menu_recovery_schema($db);
	try {
		$q = $db->prepare('SELECT COUNT(*) c FROM player_recovery_codes WHERE player_id = :p AND used_at = 0');
		$q->execute([':p' => $pid]);
		return (int) $q->fetch(PDO::FETCH_ASSOC)['c'];
	} catch (Throwable $e) {
		return 0;
	}
}

$salt = (string) ($GLOBALS['passSalt'] ?? '');

/* ─── Şifre değiştirme ────────────────────────────────────────────────── */
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'password') {
	$cur  = (string) ($_POST['current'] ?? '');
	$new  = (string) ($_POST['new'] ?? '');
	$new2 = (string) ($_POST['new2'] ?? '');

	if ($salt === '') {
		// Salt yoksa yanlış hash yazıp oyuncuyu hesabından kilitlemektense HİÇBİR ŞEY yapma.
		$msg = 'Server configuration is incomplete, password cannot be changed.'; $msgType = 'err';
	} elseif ($cur === '' || $new === '' || $new2 === '') {
		$msg = 'Please fill in all fields.'; $msgType = 'err';
	} elseif (sha1($cur . $salt) !== (string) $player['password']) {
		$msg = 'Your current password is incorrect.'; $msgType = 'err';
	} elseif ($new !== $new2) {
		$msg = 'The new passwords do not match.'; $msgType = 'err';
	} elseif (mb_strlen($new) < MENU_PW_MIN || mb_strlen($new) > MENU_PW_MAX) {
		$msg = 'New password must be ' . MENU_PW_MIN . '-' . MENU_PW_MAX . ' characters long.'; $msgType = 'err';
	} elseif ($new === $cur) {
		$msg = 'The new password cannot be the same as the old one.'; $msgType = 'err';
	} else {
		try {
			$u = $db->prepare('UPDATE players SET password = :p WHERE ID = :id');
			$u->execute([':p' => sha1($new . $salt), ':id' => $playerId]);
			$msg = 'Your password has been changed. Use the new one at your next login.';
		} catch (Throwable $ex) {
			$msg = 'Could not change the password, please try again.'; $msgType = 'err';
		}
	}
}

/* ─── Kurtarma kodu üretimi ───────────────────────────────────────────── */
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'gencodes') {
	$confirm = (string) ($_POST['current'] ?? '');

	if ($salt === '') {
		$msg = 'Server configuration is incomplete.'; $msgType = 'err';
	} elseif (sha1($confirm . $salt) !== (string) $player['password']) {
		// Şifre onayı ŞART: oturumu ele geçiren biri sessizce kod üretemesin.
		$msg = 'Your password is incorrect.'; $msgType = 'err';
	} else {
		menu_recovery_schema($db);
		try {
			$db->beginTransaction();
			// Eski set geçersizleşir — aksi halde eski kodlar sonsuza dek geçerli kalırdı.
			$db->prepare('DELETE FROM player_recovery_codes WHERE player_id = :p')->execute([':p' => $playerId]);

			$now  = time();
			$ins  = $db->prepare('INSERT INTO player_recovery_codes (player_id, code_hash, created_at, used_at)
			                      VALUES (:p, :h, :c, 0)');
			$made = [];
			for ($i = 0; $i < MENU_RECOVERY_CODE_COUNT; $i++) {
				$code = menu_make_recovery_code();
				$ins->execute([':p' => $playerId, ':h' => menu_recovery_hash($code, $salt), ':c' => $now]);
				$made[] = $code;
			}
			$db->commit();

			$freshCodes = $made;   // SADECE bu istekte gösterilir
			$msg = 'New recovery codes generated. Save them now — they are shown only once.';
		} catch (Throwable $ex) {
			if ($db->inTransaction()) $db->rollBack();
			$msg = 'Could not generate recovery codes, please try again.'; $msgType = 'err';
		}
	}
}

$unused = menu_recovery_unused($db, $playerId);
?>
<h1>Settings</h1>

<?php if ($msg !== null): ?>
	<div class="msg <?= e($msgType) ?>"><?= e($msg) ?></div>
<?php endif; ?>

<h2>Account</h2>
<div class="panel">
	<div class="row"><span>Character</span><span><?= e((string) $player['name']) ?></span></div>
	<div class="row"><span>Level</span><span><?= nf((int) ($player['lvl'] ?? 0)) ?></span></div>
	<div class="row"><span>E-mail</span><span><?= e((string) ($player['email'] ?? '—')) ?></span></div>
</div>

<?php /* ─── N-6: arayüz sesi ────────────────────────────────────────────────
     Menüdeki tıklanabilir alanlar `click.mp3` çalar. Sürekli ses çıkaran bir
     arayüz KAPATILAMIYORSA rahatsız edicidir → anahtar burada.
     Tercih TARAYICIDA (`localStorage`) tutulur; sunucuya yazmak için ne bir
     kolon ne de bir istek gerekir, cihaz başına ayarlanır (birinin masaüstünde
     açık, telefonunda kapalı olması makul). */ ?>
<h2>Interface</h2>
<div class="panel">
	<div class="row">
		<span>Click sound</span>
		<span>
			<button type="button" class="btn" id="sndBtn" data-nodrag>…</button>
		</span>
	</div>
	<p class="hint">Plays a short click when you press buttons in the menu and shop.
		The setting is stored in this browser only.</p>
</div>
<script>
(function () {
	var btn = document.getElementById('sndBtn');
	if (!btn) { return; }
	// clicksound.js yüklenmemişse (ör. dosya engellendi) düğme yanıltmasın.
	if (!window.sfClickSound) { btn.textContent = 'Unavailable'; btn.disabled = true; return; }
	function paint() { btn.textContent = window.sfClickSound.isOn() ? 'On' : 'Off'; }
	btn.addEventListener('click', function () {
		var next = !window.sfClickSound.isOn();
		window.sfClickSound.set(next);
		paint();
		if (next) { window.sfClickSound.test(); }   // açınca hemen duyulsun
	});
	paint();
})();
</script>

<h2>Change Password</h2>
<form method="post" class="panel">
	<input type="hidden" name="action" value="password">
	<label for="cur">Current password</label>
	<input id="cur" type="password" name="current" autocomplete="current-password" required>
	<label for="new">New password</label>
	<input id="new" type="password" name="new" minlength="<?= MENU_PW_MIN ?>" maxlength="<?= MENU_PW_MAX ?>" autocomplete="new-password" required>
	<label for="new2">New password (repeat)</label>
	<input id="new2" type="password" name="new2" minlength="<?= MENU_PW_MIN ?>" maxlength="<?= MENU_PW_MAX ?>" autocomplete="new-password" required>
	<div class="btnrow"><button class="btn" type="submit">Change password</button></div>
</form>

<h2>Recovery Codes</h2>

<?php if ($freshCodes !== null): ?>
	<div class="panel">
		<div class="msg ok" style="margin-bottom:10px">
			Write these down now. They are <b>not stored in readable form</b> — nobody, not even the
			server, can show them to you again.
		</div>
		<div style="display:grid;grid-template-columns:repeat(auto-fill,minmax(230px,1fr));gap:8px">
			<?php foreach ($freshCodes as $c): ?>
				<div style="font-family:monospace;font-size:14px;letter-spacing:.5px;
				            padding:9px 11px;border:1px solid var(--gf-line);border-radius:5px;
				            background:rgba(0,0,0,.35);color:var(--gf-gold-bright);text-align:center">
					<?= e($c) ?>
				</div>
			<?php endforeach; ?>
		</div>
	</div>
<?php else: ?>
	<div class="panel">
		<div class="row">
			<span>Unused codes</span>
			<span><?= (int) $unused ?><?= $unused === 0 ? ' — none yet' : '' ?></span>
		</div>
	</div>
<?php endif; ?>

<form method="post" class="panel">
	<input type="hidden" name="action" value="gencodes">
	<label for="pwc">Confirm with your password</label>
	<input id="pwc" type="password" name="current" autocomplete="current-password" required>
	<div class="btnrow">
		<button class="btn" type="submit">
			<?= $unused > 0 ? 'Generate new codes (replaces the old ones)' : 'Generate recovery codes' ?>
		</button>
	</div>
</form>

<p class="hint">
	Each code works <b>once</b> and lets you set a new password without knowing the old one —
	use them at <b>/recover.php</b> if you ever get locked out. Generating a new set immediately
	invalidates every previous code, so only the newest list is valid.
</p>
