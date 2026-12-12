<?php
/**
 * menu/sections/admin/players.php — OYUNCU YÖNETİMİ (N-2)
 *
 * Ara → seç → düzenle. Yapılabilenler: para birimleri, seviye, ban/unban,
 * admin yetkisi, isim, oturum sonlandırma.
 *
 * ═══ TASARIM KURALLARI ═══
 * · **Beyaz liste ile yazma.** Hangi kolonun düzenlenebileceği `SF_ADM_FIELDS`
 *   ile SABİTTİR. Serbest kolon adı kabul edilseydi panel, `players` tablosunun
 *   260 kolonuna sınırsız yazma aracına dönerdi (ssid, şifre, perm dahil).
 * · **Göreli değişim (+/-) desteklenir** ama sonuç DAİMA sınırlanır: negatif
 *   bakiye ya da kolon taşması oluşamaz.
 * · **Her değişiklik denetim kaydına yazılır** — eski ve yeni değerle birlikte.
 * · **Kendi yetkini düşüremezsin.** Yanlışlıkla son admini kilitlemek, panele
 *   girişi tamamen kapatır (geri dönüş yalnız CLI ile olur).
 */

declare(strict_types=1);

/** @var PDO $db @var array $player @var string $csrf @var bool $adminPost
 *  @var string $adminMsg @var string $adminErr */

/**
 * Düzenlenebilir alanlar — anahtar: kolon, değer: [etiket, tip, min, max, ölçek].
 * ⚠️ BU LİSTE DIŞINDA HİÇBİR KOLONA YAZILMAZ.
 *
 * ★ ÖLÇEK (5. eleman, varsayılan 1) = "1 görünen birim kaç DB birimi eder".
 *   `min`/`max` DAİMA **DB birimindedir** (kolon sınırı odur); ölçek yalnız
 *   ekran ↔ giriş çevirisidir.
 *
 * ★ NEDEN `silver` alanı "Gold" oldu (kullanıcı bildirimi 2026-08-15):
 *   *"Admin panelde Silver ayarlayabiliyoruz, kafam karışıyor, silver farklı
 *   numaralandırılıyor."* — `players.silver` oyunun **gümüş** birimini tutar ve
 *   **1 gold = 100 silver**. Yani 3.606.232.373 silver aslında 36.062.323 gold.
 *   Admin oyun ekranında gördüğü sayıyı (gold) yazmak isterken kolonun ham
 *   değerini giriyordu; 100 kat sapma tek bir yazım hatasıyla oluşuyordu.
 *   ⇒ Panelin geri kalanı ZATEN gold gösteriyordu (`admin/anticheat.php`
 *     `silver/100` → "Gold" etiketi). Tutarsız olan tek yer burasıydı.
 *   ⚠️ Kolon adı ve DB birimi DEĞİŞMEDİ — yalnız bu formun giriş/çıkış birimi.
 */
const SF_ADM_FIELDS = [
    'mush'      => ['Mushrooms',  'int', 0, 2147483647],
    'silver'    => ['Gold',       'int', 0, 9223372036854775807, 100],
    'honor'     => ['Honor',      'int', 0, 9223372036854775807],
    'lvl'       => ['Level',      'int', 1, 9999],
    'hourglass' => ['Hourglasses','int', 0, 9223372036854775807],
    'luckycoin' => ['Lucky coins','int', 0, 2147483647],
    'thirst'    => ['Thirst',     'int', 0, 2147483647],
];

$targetId = (int) ($_GET['id'] ?? ($_POST['id'] ?? 0));
$search   = trim((string) ($_GET['q'] ?? ''));

/* ═══════════════════════════ İŞLEMLER ═══════════════════════════ */
if ($adminPost && $targetId > 0) {
    $act = (string) ($_POST['act'] ?? '');

    $st = $db->prepare('SELECT * FROM players WHERE ID = :id LIMIT 1');
    $st->execute([':id' => $targetId]);
    $tp = $st->fetch(PDO::FETCH_ASSOC);

    if (!$tp) {
        $adminErr = 'Player not found.';
    } elseif ($act === 'currency') {
        /* Alan başına: boş = dokunma · `+N`/`-N` = göreli · `N` = mutlak
           ⚠️ Girilen sayı EKRAN biriminde (Gold); DB birimine `$scale` ile çevrilir. */
        $changes = [];
        foreach (SF_ADM_FIELDS as $col => $meta) {
            [$label, , $min, $max] = $meta;
            $scale = max(1, (int) ($meta[4] ?? 1));
            $raw = trim((string) ($_POST['f_' . $col] ?? ''));
            if ($raw === '') { continue; }
            $old = (int) $tp[$col];
            /* Ölçek çevirisi + iki ayrı taşma koruması + sınırlama TEK YERDE
               (`sf/admin.php`). Burada satır arası dururken test edilemiyordu. */
            $new = sf_admin_scaled_value($old, $raw, $min, $max, $scale);
            if ($new === null) {
                $adminErr = "$label: only whole numbers (optionally +/-).";
                $changes = [];
                break;
            }
            if ($new !== $old) { $changes[$col] = [$old, $new]; }
        }

        if ($adminErr === '' && !$changes) {
            $adminMsg = 'Nothing to change.';
        } elseif ($adminErr === '') {
			$acExternal = sf_ac_external_begin($db, $targetId, 'admin.player_currency', [
				'admin_id' => (int) $player['ID'],
				'fields' => array_keys($changes),
			]);
            try {
                $sets = implode(', ', array_map(static fn($c) => "`$c` = :$c", array_keys($changes)));
                $args = [':id' => $targetId];
                foreach ($changes as $c => [$o, $n]) { $args[':' . $c] = $n; }
                $db->prepare("UPDATE players SET $sets, renew = 1 WHERE ID = :id")->execute($args);
                /* ⚠️ Denetim kaydı HAM DB DEĞERİNİ tutar (kolon adı + kolon birimi).
                   Kayıt DB ile birebir doğrulanabilir olmalı; ekran birimine
                   çevrilmiş bir sayı yazsaydık `silver` kolonuyla karşılaştırma
                   yapan biri 100 kat sapma görürdü. Ölçekli alanlar ayrıca
                   `_units` altında ekran birimiyle de yazılır. */
                $auditRows = $changes;
                foreach (SF_ADM_FIELDS as $c => $m) {
                    $sc = max(1, (int) ($m[4] ?? 1));
                    if ($sc > 1 && isset($changes[$c])) {
                        $auditRows['_units'][$c] = [
                            'label' => $m[0], 'per' => $sc,
                            'from' => intdiv($changes[$c][0], $sc), 'to' => intdiv($changes[$c][1], $sc),
                        ];
                    }
                }
                sf_admin_audit($db, $player, 'player.currency', $targetId, $auditRows);
				sf_ac_external_finish($db, $acExternal, 'ok');
                // Ekrandaki mesaj ADMIN'in yazdığı birimde olmalı (girdiğiyle aynı dilde).
                $adminMsg = 'Updated: ' . implode(', ', array_map(
                    static function ($c) use ($changes) {
                        $m = SF_ADM_FIELDS[$c];
                        $sc = max(1, (int) ($m[4] ?? 1));
                        return $m[0] . ' ' . sf_admin_n(intdiv($changes[$c][0], $sc))
                             . '→' . sf_admin_n(intdiv($changes[$c][1], $sc));
                    },
                    array_keys($changes)));
            } catch (Throwable $e) {
				sf_ac_external_finish($db, $acExternal, 'failed');
                $adminErr = 'Update failed.';
                sf_log_game_event('admin.player_update_failed', ['id' => $targetId, 'message' => $e->getMessage()]);
            }
        }
    } elseif ($act === 'ban' || $act === 'unban') {
        $to = $act === 'ban' ? 1 : 0;
        if ($targetId === (int) $player['ID'] && $to === 1) {
            $adminErr = 'You cannot ban your own account.';
        } else {
            $db->prepare('UPDATE players SET banned = :b WHERE ID = :id')
               ->execute([':b' => $to, ':id' => $targetId]);
            sf_admin_audit($db, $player, 'player.' . $act, $targetId, ['name' => $tp['name']]);
            $adminMsg = $act === 'ban' ? 'Player banned.' : 'Player unbanned.';
        }
    } elseif ($act === 'perm') {
        $to = (int) ($_POST['perm'] ?? 0) >= 1 ? 1 : 0;
        /* ⚠️ Kendi yetkini düşürmek panele girişi tamamen kapatabilir —
           geri dönüş yalnız CLI (`_grant_admin.php`) ile olur. Engelleniyor. */
        if ($targetId === (int) $player['ID'] && $to === 0) {
            $adminErr = 'You cannot remove your own admin rights here (use the CLI tool).';
        } else {
            $db->prepare('UPDATE players SET perm = :p WHERE ID = :id')
               ->execute([':p' => $to, ':id' => $targetId]);
            sf_admin_audit($db, $player, 'player.perm', $targetId,
                ['name' => $tp['name'], 'from' => (int) $tp['perm'], 'to' => $to]);
            $adminMsg = $to ? 'Player is now an admin.' : 'Admin rights removed.';
        }
    } elseif ($act === 'kick') {
        /* Oturumu geçersiz kıl — oyuncu bir sonraki istekte düşer. */
        $db->prepare("UPDATE players SET ssid = '' WHERE ID = :id")->execute([':id' => $targetId]);
        sf_admin_audit($db, $player, 'player.kick', $targetId, ['name' => $tp['name']]);
        $adminMsg = 'Session cleared — the player will be logged out.';

    } elseif ($act === 'chatmod') {
        /* ★ HATA BİLDİRİMİ YASAĞI — süre bazlı.
           ⛔ ESKİDEN "sohbet moderasyonu" idi ve iki eylemi vardı: `mute` + `ban`.
              Web sohbeti kaldırılınca susturmanın anlamı kalmadı; geriye yalnız
              YASAK kaldı, çünkü hata bildirimi hâlâ herkese açık bir yazma yolu.
           ⚠️ `act` değeri `chatmod` olarak BIRAKILDI: form ile buranın anlaşması,
              kimsenin görmediği bir dize. Değiştirmek yalnız iki yeri aynı anda
              güncellemeyi gerektirir, kazancı yok.
           ⚠️ Motor `sf/bugban.php`; burası yalnız EKRAN. Süre hesabı ve -1/0
              anlamları tek yerde kalsın diye kopyalanmadı. */
        $secs = (int) ($_POST['secs'] ?? 0);               // -1 süresiz, 0 kaldır
        $reason = trim((string) ($_POST['reason'] ?? ''));
        if ($targetId === (int) $player['ID']) {
            /* Kendini yasaklamak anlamsız ve geri dönüşü panelden zor. */
            $adminErr = 'You cannot moderate your own account.';
        } else {
            require_once dirname(__DIR__, 3) . '/sf/bugban.php';
            if (sf_bugban_set($db, $targetId, $secs, time(), (int) $player['ID'], $reason)) {
                sf_admin_audit($db, $player, 'bugreport.ban', $targetId,
                    ['name' => $tp['name'], 'seconds' => $secs, 'reason' => $reason]);
                $adminMsg = $secs === 0
                    ? 'Bug report ban removed for ' . $tp['name'] . '.'
                    : 'Bug report ban applied to ' . $tp['name']
                        . ($secs === -1 ? ' (permanent).' : ' for ' . sf_admin_ago($secs) . '.');
            } else {
                $adminErr = 'Could not apply the ban.';
            }
        }
    }
}

/* ═══════════════════════════ VERİ ═══════════════════════════
   ⚠️ 2026-07-28 DÜZELTME (kullanıcı bildirdi): burada yalnız
       $results = $search !== '' ? find(...) : [];
   yazıyordu. Yani arama kutusu BOŞKEN hiçbir şey listelenmiyordu →
   *"ID'sini bilmediğim oyuncuyu nasıl bulacağım?"* Haklı: panelin oyuncu
   listesini GEZİLEBİLİR sunması gerekiyor, arama sadece kısayol olmalı.

   Artık: arama boşsa SAYFALANMIŞ tam liste gelir; doluysa arama sonucu.
   Sıralama son aktifliğe göre — ilgilenilme olasılığı en yüksek oyuncu üstte.
   Ayrıca aşağıda anlık (istemci taraflı) süzme var: yazdıkça liste daralır. */
const SF_ADM_PER_PAGE = 60;

$page = max(1, (int) ($_GET['pg'] ?? 1));
$results = [];
$totalPlayers = 0;
$browse = ($search === '');

if ($browse) {
    try {
        $totalPlayers = (int) $db->query('SELECT COUNT(*) FROM players')->fetchColumn();
        $off = ($page - 1) * SF_ADM_PER_PAGE;
        /* `poll` = son istek zaman damgası (players'ta "kayıt tarihi" kolonu YOK).
           Botlar da listelenir — yetkilinin bir botu incelemesi gerekebilir; ama
           gerçek oyuncular üste gelsin diye önce aktifliğe göre sıralanıyor. */
        $results = $db->query('SELECT * FROM players
                               ORDER BY poll DESC, lvl DESC, ID ASC
                               LIMIT ' . SF_ADM_PER_PAGE . ' OFFSET ' . $off)
                      ->fetchAll(PDO::FETCH_ASSOC) ?: [];
    } catch (Throwable $e) {
        $results = [];
    }
} else {
    $results = sf_admin_find_players($db, $search, 200);
}
$totalPages = $browse ? max(1, (int) ceil($totalPlayers / SF_ADM_PER_PAGE)) : 1;

$target = null;
if ($targetId > 0) {
    $st = $db->prepare('SELECT * FROM players WHERE ID = :id LIMIT 1');
    $st->execute([':id' => $targetId]);
    $target = $st->fetch(PDO::FETCH_ASSOC) ?: null;
}
$now = time();
?>

<?php if ($adminMsg !== ''): ?><div class="msg"><?= e($adminMsg) ?></div><?php endif; ?>
<?php if ($adminErr !== ''): ?><div class="msg err"><?= e($adminErr) ?></div><?php endif; ?>

<style>
/* Anlık süzme kutusu — yazdıkça satırları gizler. Sunucuya istek atmaz. */
#plfilter{width:100%;padding:8px;font-size:13px}
.pl-hidden{display:none}
.pl-count{font-size:11.5px;color:var(--gf-dim);margin-top:6px}
</style>

<h2>Players</h2>
<div class="panel">
  <form method="get" class="adm-form" style="margin-bottom:8px">
    <input type="hidden" name="s" value="admin">
    <input type="hidden" name="p" value="players">
    <div style="grid-column:1/-1;display:flex;gap:8px;flex-wrap:wrap">
      <input type="text" name="q" value="<?= e($search) ?>"
             placeholder="search the whole server by name or exact ID"
             style="flex:1 1 240px;padding:8px">
      <button type="submit" style="width:auto;padding:8px 20px">Search</button>
      <?php if ($search !== ''): ?>
        <a class="btn" href="?s=admin&amp;p=players" style="align-self:center">Show all</a>
      <?php endif; ?>
    </div>
  </form>

  <?php /* Anlık süzme: sayfadaki satırlar arasında, tek tuşa bile tepki verir.
           Sunucu araması (yukarıdaki form) TÜM sunucuyu tarar; bu yalnız görünen
           listeyi daraltır. İkisi farklı iş yapar, o yüzden ikisi de duruyor. */ ?>
  <input type="text" id="plfilter" placeholder="filter the list below as you type…" autocomplete="off">
  <div class="pl-count" id="plcount"></div>

  <?php if (!$results): ?>
    <div class="empty" style="margin-top:10px">
      <?= $search !== '' ? 'No player matches “' . e($search) . '”.' : 'No players yet.' ?>
    </div>
  <?php else: ?>
    <div class="adm-scroll" style="margin-top:10px">
      <table class="adm-tbl" id="pltable">
        <thead><tr><th>ID</th><th>Name</th><th>Level</th><th>Mushrooms</th><th>Last seen</th><th>Status</th><th></th></tr></thead>
        <tbody>
        <?php foreach ($results as $r):
            $poll = (int) ($r['poll'] ?? 0);
            $ago  = $poll > 0 ? $now - $poll : -1;
        ?>
          <tr data-n="<?= e(mb_strtolower((string) $r['name'])) ?>" data-i="<?= (int) $r['ID'] ?>">
            <td><?= (int) $r['ID'] ?></td>
            <td><b><?= e((string) $r['name']) ?></b></td>
            <td><?= sf_admin_n((int) $r['lvl']) ?></td>
            <td><?= sf_admin_n((int) $r['mush']) ?></td>
            <td class="hint" style="white-space:nowrap">
              <?php if ($ago < 0): ?>—
              <?php elseif ($ago < 900): ?><span class="badge b-on">online</span>
              <?php else: ?><?= e(sf_admin_ago($ago)) ?> ago<?php endif; ?>
            </td>
            <td>
              <?php if ((int) $r['banned'] === 1): ?><span class="badge b-off">banned</span><?php endif; ?>
              <?php if ((int) $r['perm'] >= 1): ?><span class="badge b-on">admin</span><?php endif; ?>
            </td>
            <td><a class="btn" href="?s=admin&amp;p=players<?= $search !== '' ? '&amp;q=' . e(rawurlencode($search)) : '' ?>&amp;id=<?= (int) $r['ID'] ?>">Open</a></td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table>
    </div>

    <?php if ($browse && $totalPages > 1): ?>
      <div class="btnrow" style="margin-top:10px;gap:8px;flex-wrap:wrap">
        <?php if ($page > 1): ?>
          <a class="btn" href="?s=admin&amp;p=players&amp;pg=<?= $page - 1 ?>">← Previous</a>
        <?php endif; ?>
        <span class="hint" style="align-self:center">
          Page <?= $page ?> / <?= $totalPages ?> · <?= sf_admin_n($totalPlayers) ?> players
        </span>
        <?php if ($page < $totalPages): ?>
          <a class="btn" href="?s=admin&amp;p=players&amp;pg=<?= $page + 1 ?>">Next →</a>
        <?php endif; ?>
      </div>
    <?php endif; ?>

    <p class="adm-note">
      <?php if ($browse): ?>
        Showing <?= count($results) ?> of <?= sf_admin_n($totalPlayers) ?> players, most recently
        active first. The filter box narrows <b>this page</b> instantly; the search box above
        queries the <b>whole server</b>.
      <?php else: ?>
        <?= count($results) ?> result(s) for “<?= e($search) ?>”.
      <?php endif; ?>
    </p>
  <?php endif; ?>
</div>

<script>
/* Anlık süzme. Sunucuya hiç istek gitmez; ad VE ID üzerinde eşleşir.
   ⚠️ Bu yalnızca GÖRSEL bir kolaylık — yetki ya da veri sınırı DEĞİL.
   Sunucu tarafı her isteği kendi doğrular. */
(function () {
	var box = document.getElementById('plfilter');
	var tbl = document.getElementById('pltable');
	var out = document.getElementById('plcount');
	if (!box || !tbl) { return; }
	var rows = Array.prototype.slice.call(tbl.tBodies[0].rows);
	function apply() {
		var q = box.value.trim().toLowerCase();
		var n = 0;
		rows.forEach(function (tr) {
			var hit = q === '' ||
				(tr.getAttribute('data-n') || '').indexOf(q) !== -1 ||
				(tr.getAttribute('data-i') || '').indexOf(q) !== -1;
			tr.classList.toggle('pl-hidden', !hit);
			if (hit) { n++; }
		});
		if (out) {
			out.textContent = q === '' ? '' : (n + ' of ' + rows.length + ' shown on this page');
		}
	}
	box.addEventListener('input', apply);
	apply();
})();
</script>

<?php if ($target !== null): ?>
  <h2 style="margin-top:18px">
    <?= e((string) $target['name']) ?> <span class="hint">#<?= (int) $target['ID'] ?></span>
  </h2>

  <div class="panel">
    <div class="row"><span>Level</span><span><?= sf_admin_n((int) $target['lvl']) ?></span></div>
    <div class="row"><span>Class</span><span><?= (int) $target['class'] ?></span></div>
    <div class="row"><span>Honor</span><span><?= sf_admin_n((int) $target['honor']) ?></span></div>
    <div class="row"><span>E-mail</span><span><?= e((string) ($target['email'] ?? '—')) ?></span></div>
    <div class="row"><span>Registration IP</span><span><?= e((string) ($target['reg_ip'] ?? '—')) ?></span></div>
    <div class="row"><span>Status</span><span>
      <?= (int) $target['banned'] === 1 ? '<span class="badge b-off">banned</span>' : '<span class="badge b-on">active</span>' ?>
      <?= (int) $target['perm'] >= 1 ? ' <span class="badge b-on">admin</span>' : '' ?>
    </span></div>
  </div>

  <h2 style="margin-top:18px">Currencies &amp; level</h2>
  <form method="post" class="panel">
    <input type="hidden" name="t" value="<?= e($csrf) ?>">
    <input type="hidden" name="id" value="<?= (int) $target['ID'] ?>">
    <input type="hidden" name="act" value="currency">
    <div class="adm-form">
      <?php foreach (SF_ADM_FIELDS as $col => $meta):
          $label = $meta[0];
          $scale = max(1, (int) ($meta[4] ?? 1));
          $stored = (int) $target[$col];
          $shown  = intdiv($stored, $scale);
          // Ölçekli alanda gold'a bölünmeyen artık (ör. 73 silver) ekranda KAYBOLUR;
          // admin "sayı tutmuyor" sanmasın diye açıkça yazılıyor.
          $rest   = $scale > 1 ? $stored - ($shown * $scale) : 0;
      ?>
        <div>
          <label for="f_<?= e($col) ?>"><?= e($label) ?></label>
          <input id="f_<?= e($col) ?>" type="text" name="f_<?= e($col) ?>" autocomplete="off"
                 placeholder="<?= e(sf_admin_n($shown)) ?>">
          <?php if ($scale > 1): ?>
            <div class="hint">= <?= e(sf_admin_n($stored)) ?> silver<?= $rest > 0 ? ' (' . e(sf_admin_n($rest)) . ' artık)' : '' ?></div>
          <?php endif; ?>
        </div>
      <?php endforeach; ?>
    </div>
    <div class="btnrow" style="margin-top:10px"><button class="btn" type="submit">Apply changes</button></div>
    <p class="adm-note">
      Leave a field empty to keep it. Type an absolute value (<code>5000</code>) or a
      relative one (<code>+250</code>, <code>-100</code>). Results are always clamped —
      a balance can never go negative or overflow the column.
      <br><b>Gold</b> is entered and shown in gold, exactly like the game screen
      (the <code>silver</code> column stores 100&times; that — 1 gold = 100 silver).
      An absolute value sets whole gold and clears the sub-gold remainder;
      a relative <code>+/-</code> keeps it.
    </p>
  </form>

  <h2 style="margin-top:18px">Account actions</h2>
  <div class="panel">
    <div class="btnrow" style="flex-wrap:wrap;gap:8px">
      <form method="post" style="margin:0">
        <input type="hidden" name="t" value="<?= e($csrf) ?>">
        <input type="hidden" name="id" value="<?= (int) $target['ID'] ?>">
        <?php if ((int) $target['banned'] === 1): ?>
          <button class="btn" type="submit" name="act" value="unban">Unban</button>
        <?php else: ?>
          <button class="btn adm-danger" type="submit" name="act" value="ban"
                  onclick="return confirm('Ban <?= e((string) $target['name']) ?>?')">Ban</button>
        <?php endif; ?>
      </form>

      <form method="post" style="margin:0">
        <input type="hidden" name="t" value="<?= e($csrf) ?>">
        <input type="hidden" name="id" value="<?= (int) $target['ID'] ?>">
        <input type="hidden" name="act" value="kick">
        <button class="btn" type="submit">Force logout</button>
      </form>

      <form method="post" style="margin:0">
        <input type="hidden" name="t" value="<?= e($csrf) ?>">
        <input type="hidden" name="id" value="<?= (int) $target['ID'] ?>">
        <input type="hidden" name="act" value="perm">
        <input type="hidden" name="perm" value="<?= (int) $target['perm'] >= 1 ? 0 : 1 ?>">
        <button class="btn" type="submit"
                onclick="return confirm('<?= (int) $target['perm'] >= 1 ? 'Remove admin rights from' : 'Make admin:' ?> <?= e((string) $target['name']) ?>?')">
          <?= (int) $target['perm'] >= 1 ? 'Remove admin' : 'Make admin' ?>
        </button>
      </form>
    </div>
    <p class="adm-note">
      <b>Force logout</b> clears the session id; the player drops out on their next request.
      You cannot ban yourself or remove your own admin rights here — that could lock
      everyone out of this panel.
    </p>
  </div>

  <?php
  /* ═══ HATA BİLDİRİMİ YASAĞI ═══
     ⛔ Eskiden "Chat moderation" başlığıydı ve susturma seçeneği vardı; web
        sohbeti kaldırılınca susturma anlamsız kaldı, yalnız yasak sürüyor.
     Motor `sf/bugban.php`; burası ekran. Durum HER AÇILIŞTA taze okunur —
     süre dolmuşsa "banned" görünmesin. */
  require_once dirname(__DIR__, 3) . '/sf/bugban.php';
  sf_bugban_schema($db);
  $cmod = sf_bugban_state($db, (int) $target['ID'], time());
  $durations = [
      '300'   => '5 minutes',
      '3600'  => '1 hour',
      '86400' => '1 day',
      '604800'=> '7 days',
      '-1'    => 'permanent',
  ];
  ?>
  <h2 style="margin-top:18px">Bug report ban</h2>
  <div class="panel">
    <div class="row"><span>Status</span><span>
      <?php if ($cmod['banned']): ?><span class="badge b-off">banned from reporting</span>
      <?php else: ?><span class="badge b-on">clear</span><?php endif; ?>
      <?php if ($cmod['banned']): ?>
        <span class="hint">
          <?= $cmod['until'] === -1 ? 'permanent' : 'until ' . e(date('Y-m-d H:i', $cmod['until'])) ?>
          <?= $cmod['reason'] !== '' ? ' · ' . e($cmod['reason']) : '' ?>
        </span>
      <?php endif; ?>
    </span></div>

    <form method="post" style="margin-top:10px">
      <input type="hidden" name="t" value="<?= e($csrf) ?>">
      <input type="hidden" name="id" value="<?= (int) $target['ID'] ?>">
      <input type="hidden" name="act" value="chatmod">
      <div class="adm-form">
        <div>
          <label>Duration</label>
          <select name="secs">
            <?php foreach ($durations as $s => $lbl): ?>
              <option value="<?= e((string) $s) ?>"><?= e($lbl) ?></option>
            <?php endforeach; ?>
            <option value="0">— lift it (unban) —</option>
          </select>
        </div>
        <div>
          <label>Reason <span style="text-transform:none;opacity:.7">(shown in the audit log)</span></label>
          <input type="text" name="reason" maxlength="190" placeholder="spam, nonsense reports, …">
        </div>
        <div><button class="btn" type="submit">Apply</button></div>
      </div>
    </form>
    <p class="adm-note">
      The ban is <b>time based</b> — pick "lift it" to remove it early. A banned player can
      still play; they just cannot open new bug reports, so spam does not reach the ticket
      queue. This is separate from the account ban above.
      <br>Every change is written to the audit log with the duration and reason.
    </p>
  </div>
<?php endif; ?>
