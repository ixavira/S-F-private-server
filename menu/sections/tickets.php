<?php
/**
 * menu/sections/tickets.php — Destek talepleri (Faz 7 md.2)
 *
 * Tablolar `shop_tickets` / `shop_ticket_messages` ZATEN VARDI (itemshop altyapısıyla
 * gelmiş, hiç kullanılmamış — 0 kayıt). Yeniden tablo uydurmak yerine mevcut şema kullanıldı.
 *   shop_tickets:         id, player_id, subject, status(open|closed), created_at, updated_at
 *   shop_ticket_messages: id, ticket_id, sender_id, is_admin, message, created_at
 *
 * Güvenlik: tüm sorgular prepared; talep sahipliği HER işlemde player_id ile doğrulanır
 * (başkasının talebini okuma/yazma engellenir); çıktı escape'lidir.
 */

declare(strict_types=1);

require_once __DIR__ . '/../../sf/captcha.php'; // N1c — kendi ürettiğimiz captcha (dış servis yok)
require_once __DIR__ . '/../../sf/misc.php';    // Misc::getRegistrationIp (vekil-farkında)

/** @var array $player @var PDO $db */
$playerId = (int) $player['ID'];
$msg = null;
$msgType = 'ok';

const MENU_TICKET_MAX_OPEN = 5;      // aynı anda açık talep sınırı (spam koruması)
const MENU_TICKET_SUBJECT_MAX = 120;
const MENU_TICKET_BODY_MAX = 2000;

/* ─── İşlemler ────────────────────────────────────────────────────────── */
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
	$action = (string) ($_POST['action'] ?? '');

	if ($action === 'create') {
		$subject = trim((string) ($_POST['subject'] ?? ''));
		$body    = trim((string) ($_POST['body'] ?? ''));
		// N1c: captcha EN BAŞTA — geçmezse hiçbir DB yazımı olmaz. Amaç: bot ile
		// talep kuyruğunu (ve `shop_tickets`/`shop_ticket_messages` tablolarını)
		// şişirmeyi engellemek. Yanıt yazmak captcha istemez: talep zaten
		// oyuncunun kendi açtığı ve sınırlı sayıda olan bir kayıt.
		if (!sf_captcha_verify($db, (string) ($_POST['captcha_token'] ?? ''),
		                            (string) ($_POST['captcha_answer'] ?? ''), 'ticket')) {
			$msg = 'Security check failed — please try again.'; $msgType = 'err';
		} elseif ($subject === '' || $body === '') {
			$msg = 'Subject and message cannot be empty.'; $msgType = 'err';
		} elseif (mb_strlen($subject) > MENU_TICKET_SUBJECT_MAX || mb_strlen($body) > MENU_TICKET_BODY_MAX) {
			$msg = 'Subject or message is too long.'; $msgType = 'err';
		} else {
			$c = $db->prepare("SELECT COUNT(*) c FROM shop_tickets WHERE player_id = :p AND status = 'open'");
			$c->execute([':p' => $playerId]);
			if ((int) $c->fetch(PDO::FETCH_ASSOC)['c'] >= MENU_TICKET_MAX_OPEN) {
				$msg = 'You can have at most ' . MENU_TICKET_MAX_OPEN . ' open tickets.'; $msgType = 'err';
			} else {
				try {
					$db->beginTransaction();
					$t = $db->prepare("INSERT INTO shop_tickets (player_id, subject, status) VALUES (:p, :s, 'open')");
					$t->execute([':p' => $playerId, ':s' => $subject]);
					$tid = (int) $db->lastInsertId();
					$m = $db->prepare('INSERT INTO shop_ticket_messages (ticket_id, sender_id, is_admin, message) VALUES (:t, :s, 0, :m)');
					$m->execute([':t' => $tid, ':s' => $playerId, ':m' => $body]);
					$db->commit();
					/* ★ DISCORD BILDIRIMI (liste md.20) — commit'ten SONRA.
					   ⚠️ MESAJ ICERIGI (`$body`) GONDERILMEZ; yalniz kim, hangi
					      baslikla, hangi numarayla actı. Gizlilik kurali:
					      sf/discord.php basi. */
					if (function_exists('sf_discord_notify')) {
						$__ad = '';
						try {
							$__q = $db->prepare('SELECT name FROM players WHERE ID = :p');
							$__q->execute([':p' => $playerId]);
							$__ad = (string) $__q->fetchColumn();
						} catch (Throwable $ex2) { /* ad okunamazsa bos gecer */ }
						sf_discord_notify('ticket', 'Yeni destek talebi', [
							'Oyuncu' => $__ad !== '' ? $__ad : ('#' . $playerId),
							'Konu'   => $subject,
							'Talep'  => '#' . $tid,
						], 0xE67E22);
					}
					$msg = 'Your ticket has been created (#' . $tid . ').';
				} catch (Throwable $ex) {
					if ($db->inTransaction()) $db->rollBack();
					$msg = 'Could not create the ticket, please try again.'; $msgType = 'err';
				}
			}
		}
	} elseif ($action === 'reply') {
		$tid  = (int) ($_POST['ticket_id'] ?? 0);
		$body = trim((string) ($_POST['body'] ?? ''));
		// SAHİPLİK KONTROLÜ: talep gerçekten bu oyuncunun mu ve açık mı?
		$o = $db->prepare("SELECT id FROM shop_tickets WHERE id = :t AND player_id = :p AND status = 'open' LIMIT 1");
		$o->execute([':t' => $tid, ':p' => $playerId]);
		if (!$o->fetch(PDO::FETCH_ASSOC)) {
			$msg = 'Ticket not found or already closed.'; $msgType = 'err';
		} elseif ($body === '' || mb_strlen($body) > MENU_TICKET_BODY_MAX) {
			$msg = 'Message is empty or too long.'; $msgType = 'err';
		} else {
			$m = $db->prepare('INSERT INTO shop_ticket_messages (ticket_id, sender_id, is_admin, message) VALUES (:t, :s, 0, :m)');
			$m->execute([':t' => $tid, ':s' => $playerId, ':m' => $body]);
			$db->prepare('UPDATE shop_tickets SET updated_at = NOW() WHERE id = :t')->execute([':t' => $tid]);
			$msg = 'Your message was added.';
		}
	} elseif ($action === 'close') {
		$tid = (int) ($_POST['ticket_id'] ?? 0);
		$u = $db->prepare("UPDATE shop_tickets SET status = 'closed' WHERE id = :t AND player_id = :p");
		$u->execute([':t' => $tid, ':p' => $playerId]);
		$msg = $u->rowCount() > 0 ? 'Ticket closed.' : 'Ticket not found.';
		if ($u->rowCount() === 0) $msgType = 'err';
	}
}

/* ─── Görüntüleme ─────────────────────────────────────────────────────── */
$openId = (int) ($_GET['t'] ?? 0);
$detail = null;
if ($openId > 0) {
	$q = $db->prepare('SELECT * FROM shop_tickets WHERE id = :t AND player_id = :p LIMIT 1');
	$q->execute([':t' => $openId, ':p' => $playerId]);
	$detail = $q->fetch(PDO::FETCH_ASSOC) ?: null;
}

$list = $db->prepare('SELECT * FROM shop_tickets WHERE player_id = :p ORDER BY (status = "open") DESC, updated_at DESC LIMIT 50');
$list->execute([':p' => $playerId]);
$tickets = $list->fetchAll(PDO::FETCH_ASSOC);
?>
<h1>Support</h1>

<?php if ($msg !== null): ?>
	<div class="msg <?= e($msgType) ?>"><?= e($msg) ?></div>
<?php endif; ?>

<?php if ($detail !== null): ?>
	<?php
	$mq = $db->prepare('SELECT * FROM shop_ticket_messages WHERE ticket_id = :t ORDER BY id ASC');
	$mq->execute([':t' => (int) $detail['id']]);
	$messages = $mq->fetchAll(PDO::FETCH_ASSOC);
	?>
	<h2>#<?= (int) $detail['id'] ?> — <?= e((string) $detail['subject']) ?></h2>
	<div class="panel">
		<?php foreach ($messages as $m): ?>
			<div class="row" style="flex-direction:column;align-items:flex-start;gap:3px">
				<span style="color:<?= ((int) $m['is_admin'] === 1) ? '#ffd86b' : '#8fb8c8' ?>">
					<?= ((int) $m['is_admin'] === 1) ? 'Staff' : 'You' ?>
					· <?= e((string) $m['created_at']) ?>
				</span>
				<span style="text-align:left;font-weight:normal;white-space:pre-wrap"><?= e((string) $m['message']) ?></span>
			</div>
		<?php endforeach; ?>
	</div>

	<?php if ((string) $detail['status'] === 'open'): ?>
		<form method="post">
			<input type="hidden" name="action" value="reply">
			<input type="hidden" name="ticket_id" value="<?= (int) $detail['id'] ?>">
			<label for="body">Your reply</label>
			<textarea id="body" name="body" rows="4" maxlength="<?= MENU_TICKET_BODY_MAX ?>" required></textarea>
			<div class="btnrow">
				<button class="btn" type="submit">Send</button>
				<a class="btn" href="?s=tickets">Back</a>
			</div>
		</form>
		<form method="post" class="btnrow">
			<input type="hidden" name="action" value="close">
			<input type="hidden" name="ticket_id" value="<?= (int) $detail['id'] ?>">
			<button class="btn" type="submit">Close ticket</button>
		</form>
	<?php else: ?>
		<p class="hint">This ticket has been closed.</p>
		<div class="btnrow"><a class="btn" href="?s=tickets">Back</a></div>
	<?php endif; ?>

<?php else: ?>

	<h2>Your Tickets</h2>
	<div class="panel">
		<?php if (!$tickets): ?>
			<div class="empty">You have no tickets yet.</div>
		<?php else: ?>
			<?php foreach ($tickets as $t): ?>
				<div class="row">
					<span>
						<a href="?s=tickets&amp;t=<?= (int) $t['id'] ?>" style="color:#8fd0e8;text-decoration:none">
							#<?= (int) $t['id'] ?> — <?= e((string) $t['subject']) ?>
						</a>
					</span>
					<span>
						<?php if ((string) $t['status'] === 'open'): ?>
							<span class="badge b-on">Open</span>
						<?php else: ?>
							<span class="badge b-off">Closed</span>
						<?php endif; ?>
					</span>
				</div>
			<?php endforeach; ?>
		<?php endif; ?>
	</div>

	<h2>New ticket</h2>
	<form method="post" class="panel">
		<input type="hidden" name="action" value="create">
		<label for="subject">Subject</label>
		<input id="subject" name="subject" maxlength="<?= MENU_TICKET_SUBJECT_MAX ?>" required>
		<label for="nbody">Message</label>
		<textarea id="nbody" name="body" rows="5" maxlength="<?= MENU_TICKET_BODY_MAX ?>" required></textarea>
		<style><?= sf_captcha_css() ?></style>
		<?= sf_captcha_field($db, 'ticket', Misc::getRegistrationIp()) ?>
		<div class="btnrow"><button class="btn" type="submit">Submit ticket</button></div>
		<p class="hint">You can have at most <?= MENU_TICKET_MAX_OPEN ?> open tickets at a time.</p>
	</form>

<?php endif; ?>
