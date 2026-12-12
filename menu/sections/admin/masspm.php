<?php
/**
 * menu/sections/admin/masspm.php — DUYURU / TOPLU MESAJ (N-2)
 *
 * ★ MANTIK BURADA DEĞİL: gönderim motoru `sf/news.php`. `tools/send_news.php`
 *   docblock'u zaten söz vermişti: *"Panel yazıldığında AYNI çekirdeği çağıracak —
 *   mantık kopyalanmayacak."* Bu sayfa o sözü tutuyor: yalnız EKRAN + doğrulama.
 *   CLI aracı çalışmaya devam eder, ikisi de aynı fonksiyonları çağırır.
 *
 * ★ BANNER SEÇİCİ: `res/sfgame3/news/` altındaki görseller ızgara hâlinde
 *   ÖNİZLEMELİ gösterilir. Kullanıcı isteği: *"tonlarca message fotoğrafı koymuştuk,
 *   onları seçip kullanabilmem lazım."* Dosya adını elle yazmak zorunda kalmamalı.
 *
 * ⚠️ GÜVENLİK
 *   · Banner adı `sf_news_is_banner()` ile TAM EŞLEŞME kontrolünden geçer →
 *     path traversal imkânsız. SVG bilerek desteklenmez (içine script gömülebilir).
 *   · Üç gönderim tipi de GERİ ALINAMAZ → her biri onay kutusu ister.
 *   · Her gönderim denetim kaydına yazılır (kim, kime, kaç kişiye).
 */

declare(strict_types=1);

require_once __DIR__ . '/../../../sf/news.php';

/** @var PDO $db @var array $player @var string $csrf @var bool $adminPost
 *  @var string $adminMsg @var string $adminErr */

$banners = sf_news_banners();

/**
 * Dosya adı kablo + URL yolculuğunu güvenle atlatır mı?
 *
 * ★ CLIENT DAVRANIŞI (wasm `SystemMessageImageHelper_GetImagePath`, funcIdx 10322):
 *     s = body.Substring(IndexOf("<link=image:") + len)
 *     s = CutOffAt(s, ">") . Trim() . **ToLowerInvariant()**
 *     → sonra taban yola eklenip URL kuruluyor.
 *   Yani istemci adı **KÜÇÜK HARFE ÇEVİRİYOR** ve doğrudan URL'e koyuyor.
 *   ⇒ Büyük harf içeren ad diskteki dosyayla eşleşmez (Linux'ta 404 → yanlış/boş görsel).
 *   ⇒ ASCII dışı karakter (ö, ü) URL kodlamasında sunucudan sunucuya farklı davranır.
 *   Bu iki durum sessizce "başka bir fotoğraf" olarak görünür; o yüzden İŞARETLENİYOR.
 */
$bannerRisk = static function (string $f): string {
    if ($f !== mb_strtolower($f))            { return 'uppercase'; }
    if (preg_match('~[^a-z0-9._-]~', $f))    { return 'non-ascii'; }
    return '';
};

/* Formu tekrar doldurmak için (hata olursa kullanıcı baştan yazmasın) */
$fTopic  = (string) ($_POST['topic'] ?? '');
$fText   = (string) ($_POST['text'] ?? '');
$fBanner = (string) ($_POST['banner'] ?? '');
$fMode   = (string) ($_POST['mode'] ?? 'global');
$fPid    = (string) ($_POST['pid'] ?? '');
$fSilent = !empty($_POST['silent']);

if ($adminPost && (string) ($_POST['act'] ?? '') === 'send') {
    $banner = ($fBanner !== '' && sf_news_is_banner($fBanner)) ? $fBanner : null;
    if ($fBanner !== '' && $banner === null) {
        $adminErr = 'Unknown banner image — nothing was sent.';
    } elseif ((string) ($_POST['confirm'] ?? '') !== 'SEND') {
        $adminErr = 'Type SEND in the confirmation box. Messages cannot be recalled.';
    } else {
        try {
            /* ⚠️ Doğrulama motorda (`sf_news_validate`) — burada tekrarlanmaz,
               yoksa iki farklı kural oluşur ve biri güncellenmeyi unutulur. */
            if ($fMode === 'pm') {
                $pid = (int) $fPid;
                $row = null;
                if ($pid > 0) {
                    $st = $db->prepare('SELECT name FROM players WHERE ID = :i LIMIT 1');
                    $st->execute([':i' => $pid]);
                    $row = $st->fetch(PDO::FETCH_ASSOC) ?: null;
                }
                if (!$row) {
                    $adminErr = 'Player not found.';
                } else {
                    $id = sf_news_send_pm($db, $pid, $fTopic, $fText, $banner);
                    sf_admin_audit($db, $player, 'news.pm', $pid,
                        ['topic' => $fTopic, 'banner' => $banner, 'message' => $id]);
                    $adminMsg = 'Sent to ' . $row['name'] . ' (#' . $pid . ').';
                    $fTopic = $fText = '';
                }
            } elseif ($fMode === 'pmall') {
                $n = sf_news_send_pm_all($db, $fTopic, $fText, $banner);
                sf_admin_audit($db, $player, 'news.pmall', 0,
                    ['topic' => $fTopic, 'banner' => $banner, 'players' => $n]);
                $adminMsg = 'Individual message sent to ' . sf_admin_n($n) . ' player(s).';
                $fTopic = $fText = '';
            } else {
                $id = sf_news_send_global($db, $fTopic, $fText, $banner, $fSilent);
                sf_admin_audit($db, $player, 'news.global', 0,
                    ['topic' => $fTopic, 'banner' => $banner, 'silent' => $fSilent, 'message' => $id]);
                $adminMsg = 'Global announcement sent'
                    . ($fSilent ? ' (silent — no popup).' : ' (players get a popup).');
                $fTopic = $fText = '';
            }
        } catch (InvalidArgumentException $e) {
            $adminErr = $e->getMessage();          // motorun kendi doğrulama mesajı
        } catch (Throwable $e) {
            $adminErr = 'Sending failed.';
            sf_log_game_event('admin.news_failed', ['message' => $e->getMessage()]);
        }
    }
}

/* Son gönderilenler — denetim kaydından (ayrı bir tablo tutmaya gerek yok) */
$recent = [];
try {
    $recent = $db->query("SELECT * FROM admin_audit WHERE action LIKE 'news.%'
                          ORDER BY id DESC LIMIT 10")->fetchAll(PDO::FETCH_ASSOC) ?: [];
} catch (Throwable $e) { }
?>
<style>
.pm-banners{display:grid;grid-template-columns:repeat(auto-fill,minmax(140px,1fr));gap:8px;
  max-height:340px;overflow-y:auto;padding:4px;border:1px solid rgba(120,165,185,.2);border-radius:8px}
.pm-b{position:relative;cursor:pointer;border-radius:6px;overflow:hidden;
  border:2px solid transparent;background:rgba(6,20,26,.6);transition:.12s}
.pm-b img{display:block;width:100%;height:62px;object-fit:cover}
.pm-b span{display:block;padding:3px 5px;font-size:9.5px;color:#8bb3c4;
  white-space:nowrap;overflow:hidden;text-overflow:ellipsis}
.pm-b:hover{border-color:rgba(232,196,106,.55)}
.pm-b input{position:absolute;opacity:0;pointer-events:none}
.pm-b.on{border-color:var(--gf-gold-bright);box-shadow:0 0 12px rgba(232,196,106,.3)}
.pm-b.on span{color:var(--gf-gold-bright)}
.pm-b.risky span{color:#e8b3a8}
.pm-none{grid-column:1/-1;padding:8px;font-size:12px;color:var(--gf-dim)}
@media (prefers-reduced-motion:reduce){.pm-b{transition:none}}
</style>

<?php if ($adminMsg !== ''): ?><div class="msg"><?= e($adminMsg) ?></div><?php endif; ?>
<?php if ($adminErr !== ''): ?><div class="msg err"><?= e($adminErr) ?></div><?php endif; ?>

<h2>Send a message</h2>
<form method="post" class="panel" id="pmform">
  <input type="hidden" name="t" value="<?= e($csrf) ?>">

  <div class="adm-form" style="margin-bottom:10px">
    <div>
      <label>Who receives it</label>
      <select name="mode" id="pmmode">
        <option value="global" <?= $fMode === 'global' ? 'selected' : '' ?>>Everyone — one global announcement</option>
        <option value="pmall"  <?= $fMode === 'pmall'  ? 'selected' : '' ?>>Everyone — a separate message each</option>
        <option value="pm"     <?= $fMode === 'pm'     ? 'selected' : '' ?>>One player</option>
      </select>
    </div>
    <div id="pmpidbox" style="<?= $fMode === 'pm' ? '' : 'display:none' ?>">
      <label>Player ID</label>
      <input type="number" name="pid" value="<?= e($fPid) ?>" min="1" placeholder="e.g. 4">
    </div>
    <div>
      <label>Subject</label>
      <input type="text" name="topic" value="<?= e($fTopic) ?>" maxlength="120" placeholder="Server maintenance">
    </div>
  </div>

  <label style="display:block;font-size:10.5px;color:#8bb3c4;text-transform:uppercase;letter-spacing:.5px;margin-bottom:3px">Message</label>
  <textarea name="text" rows="6" style="width:100%;padding:9px;font-size:13px"
            placeholder="We will be offline for 30 minutes."><?= e($fText) ?></textarea>

  <h2 style="margin-top:16px;font-size:15px">Banner image <span class="hint">(optional)</span></h2>
  <div class="pm-banners">
    <label class="pm-b<?= $fBanner === '' ? ' on' : '' ?>">
      <input type="radio" name="banner" value="" <?= $fBanner === '' ? 'checked' : '' ?>>
      <div style="height:62px;display:flex;align-items:center;justify-content:center;color:#8bb3c4;font-size:11px">no image</div>
      <span>— none —</span>
    </label>
    <?php if (!$banners): ?>
      <div class="pm-none">No images found in <code>res/sfgame3/news/</code>.</div>
    <?php endif; ?>
    <?php $riskCount = 0; foreach ($banners as $b):
        $risk = $bannerRisk($b);
        if ($risk !== '') { $riskCount++; }
    ?>
      <label class="pm-b<?= $fBanner === $b ? ' on' : '' ?><?= $risk !== '' ? ' risky' : '' ?>"
             title="<?= e($b) ?><?= $risk !== '' ? ' — ' . e($risk) . ': the client lowercases the name and may not find this file' : '' ?>">
        <input type="radio" name="banner" value="<?= e($b) ?>" <?= $fBanner === $b ? 'checked' : '' ?>>
        <img src="/res/sfgame3/news/<?= e(rawurlencode($b)) ?>" alt="" loading="lazy">
        <span><?= $risk !== '' ? '⚠ ' : '' ?><?= e($b) ?></span>
      </label>
    <?php endforeach; ?>
  </div>
  <p class="adm-note">
    <b><?= sf_admin_n(count($banners)) ?></b> images available. Click one to attach it.
    Only <code>.jpg</code> / <code>.png</code> are listed — SVG is deliberately excluded
    because script can be embedded in it.
    <?php if ($riskCount > 0): ?>
      <br>⚠️ <b><?= (int) $riskCount ?></b> file name(s) marked: the game client lowercases the
      image name and puts it straight into a URL
      (<code>SystemMessageImageHelper_GetImagePath</code>), so names with uppercase or
      non-ASCII characters can resolve to the wrong file — or to nothing. Rename those files
      to plain lowercase ASCII to make them safe.
    <?php endif; ?>
  </p>

  <?php /* ★ KABLOYA GİDEN HAM GÖVDE. Kullanıcı "seçtiğim fotoğraf gitmiyor" dediğinde
           tahmin etmek yerine BAKILACAK yer burası: sunucunun ürettiği tam dize. */ ?>
  <?php if ($fBanner !== '' && sf_news_is_banner($fBanner)): ?>
    <p class="adm-note">
      Wire body that will be stored:
      <code style="word-break:break-all"><?= e(sf_news_compose($fText !== '' ? $fText : '…', $fBanner)) ?></code>
    </p>
  <?php endif; ?>

  <div class="adm-form" style="margin-top:12px">
    <div id="pmsilentbox" style="<?= $fMode === 'global' ? '' : 'display:none' ?>">
      <label>Delivery</label>
      <select name="silent">
        <option value="" <?= !$fSilent ? 'selected' : '' ?>>Show a popup</option>
        <option value="1" <?= $fSilent ? 'selected' : '' ?>>Silent — mailbox only</option>
      </select>
    </div>
    <div>
      <label>Type SEND to confirm</label>
      <input type="text" name="confirm" placeholder="SEND" autocomplete="off">
    </div>
    <div>
      <button class="btn" type="submit" name="act" value="send"
              onclick="return confirm('Send this message? It cannot be recalled.')">Send</button>
    </div>
  </div>
  <p class="adm-note">
    ⚠️ Messages <b>cannot be recalled</b> once sent — hence the typed confirmation on top of
    the browser dialog. Every send is written to the audit log with the recipient count.
  </p>
</form>

<h2 style="margin-top:18px">Recently sent</h2>
<div class="panel">
  <?php if (!$recent): ?>
    <div class="empty">Nothing sent yet.</div>
  <?php else: ?>
    <div class="adm-scroll">
      <table class="adm-tbl">
        <thead><tr><th>When</th><th>Admin</th><th>Type</th><th>Details</th></tr></thead>
        <tbody>
        <?php foreach ($recent as $r): ?>
          <tr>
            <td class="hint" style="white-space:nowrap"><?= e(date('Y-m-d H:i', (int) $r['created_at'])) ?></td>
            <td><?= e((string) $r['admin_name']) ?></td>
            <td><b><?= e(str_replace('news.', '', (string) $r['action'])) ?></b></td>
            <td class="hint" style="word-break:break-word"><?= e((string) ($r['detail'] ?? '')) ?></td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table>
    </div>
  <?php endif; ?>
</div>

<p class="adm-note">
  The same engine powers the command line tool
  (<code>php tools/send_news.php</code>) — one implementation, two front ends, so the two
  can never behave differently.
</p>

<script>
/* Alıcı tipine göre alanları göster/gizle. Sunucu tarafı bu JS'e GÜVENMEZ:
   `mode` yine de sunucuda kontrol edilir (JS kapalıysa da doğru davranır). */
(function () {
	var m = document.getElementById('pmmode');
	if (!m) { return; }
	function sync() {
		var pid = document.getElementById('pmpidbox');
		var sil = document.getElementById('pmsilentbox');
		if (pid) { pid.style.display = (m.value === 'pm') ? '' : 'none'; }
		if (sil) { sil.style.display = (m.value === 'global') ? '' : 'none'; }
	}
	m.addEventListener('change', sync);
	sync();
	/* Banner seçimini görsel olarak işaretle */
	document.querySelectorAll('.pm-b input').forEach(function (i) {
		i.addEventListener('change', function () {
			document.querySelectorAll('.pm-b').forEach(function (l) { l.classList.remove('on'); });
			if (i.checked && i.parentElement) { i.parentElement.classList.add('on'); }
		});
	});
})();
</script>
