<?php
/**
 * menu/sections/admin/server.php — SUNUCU DURUMU VE CANLI AYARLAR (N-2)
 *
 * Üç bölüm:
 *   1. Ortam bilgisi (PHP, veritabanı, disk, şema önbelleği) — salt okunur teşhis
 *   2. `sf_settings` düzenleyici — sunucunun CANLI ayarları (dosya değil)
 *   3. Bakım araçları (şema önbelleğini boşalt)
 *
 * ★ NEDEN `settings.php` DÜZENLENMİYOR: web'den PHP dosyası yazmak demek, tek bir
 *   sözdizimi hatasının sunucuyu komple düşürmesi demek. Bu tam olarak 2026-07-28'de
 *   yaşandı (D-115: SQL yorumundaki çift tırnak `req.php`'yi parse edilemez yaptı,
 *   giriş çöktü). `sf_settings` satırları ise en kötü ihtimalle YANLIŞ DEĞER taşır;
 *   sunucu ayakta kalır ve geri alınabilir.
 *
 * ⚠️ `sf_settings` düzenleyici serbest anahtar KABUL ETMEZ. Bilinen anahtarlar beyaz
 *    listede; sebebi `players.php`'deki ile aynı: serbest anahtar = sınırsız yazma aracı.
 *    Bilinmeyen anahtarlar listelenir ama SALT OKUNUR gösterilir.
 */

declare(strict_types=1);

require_once __DIR__ . '/../../../sf/eventcore.php';
require_once __DIR__ . '/../../../sf/itembalance.php';

/** @var PDO $db @var array $player @var string $csrf @var bool $adminPost
 *  @var string $adminMsg @var string $adminErr */

/**
 * Panelden değiştirilebilen ayarlar.
 * anahtar => [etiket, tip, açıklama]  · tip: bool | int | text
 * ⚠️ Buraya EKLEMEDEN hiçbir anahtar yazılamaz (beyaz liste = güvenlik sınırı).
 */
const SF_ADM_SETTINGS = [
    'hellevator_loop_enabled' => ['Hellevator cycle', 'bool',
        'When off, the fixed dates in settings.php are used instead.'],
    'dot_enabled'             => ['Legendary Dungeon enabled', 'bool',
        'Master switch for the whole feature.'],
    'dot_loop_enabled'        => ['Legendary Dungeon cycle', 'bool',
        'When off, the fixed dates in settings.php are used instead.'],
    'hellevator_open_days'    => ['Hellevator: open days', 'int', ''],
    'hellevator_claim_days'   => ['Hellevator: reward-claim days', 'int', ''],
    'hellevator_cooldown_days'=> ['Hellevator: cooldown days', 'int', ''],
    /* ⛔ `server_motd` 2026-08-09'da BURADAN KALDIRILDI (liste md.3).
       Tek satırlık bir metin kutusuydu: başlık, tarih penceresi, birden fazla
       duyuru ve yayından kaldırma yoktu. Yerini **Announcements** sekmesi aldı
       (`?s=admin&p=announcements`). Eski değer silinmedi — `sf_announcements`
       tablosu ilk oluşurken duyuruya çevrildi, `sf_settings`'te de duruyor
       (aşağıdaki "Other stored values" listesinde salt okunur görünür).
       ⚠️ Buraya geri eklenmeyecek: iki ayrı duyuru mekanizması yan yana durursa
          hangisinin ekrana çıktığı belirsizleşir. */

    /* ── Discord bildirimleri (liste md.20, D-198) ────────────────────────
       ⚠️ Buraya YALNIZ aç/kapa anahtarları konuyor. Webhook ADRESİ bilerek
          panele açılmadı: adres bir SIRDIR ve panelden düzenlenebilir olması,
          oturumu ele geçiren birinin bildirimleri kendi kanalına yönlendirip
          oyuncu adlarını/satın almaları sızdırması demekti. Adres yalnız
          `settings.php` içinde (`$discordWebhookUrl`) — dosya erişimi olan
          değiştirir. Aynı gerekçe D-121'de SQL konsolunu kaldırırken kullanıldı.
       ⚠️ Anahtar yoksa varsayılan AÇIK (`sf_discord_event_enabled`). */
    'discord_ev_register' => ['Discord: new registrations', 'bool',
        'Character name and class only — no e-mail, no IP.'],
    'discord_ev_purchase' => ['Discord: purchases (mushrooms/premium)', 'bool',
        'Player, contents and payment method — no address, no txid.'],
    'discord_ev_giftcard' => ['Discord: new gift-card payments', 'bool',
        'Sent as soon as a code enters the review queue; player, amount and package only — the code is never sent.'],
    'discord_ev_anticheat'=> ['Discord: high / critical Anti-Cheat alerts', 'bool',
        'Player, severity, rule and case number only - no IP, device hash or raw request data.'],
    'discord_ev_ticket'   => ['Discord: tickets & bug reports', 'bool',
        'Player, subject and ticket number — the message body is never sent.'],
];

$now = time();

/* ═══════════════════════════ İŞLEMLER ═══════════════════════════ */
if ($adminPost) {
    $act = (string) ($_POST['act'] ?? '');

    if ($act === 'save_setting') {
        $key = (string) ($_POST['key'] ?? '');
        if (!array_key_exists($key, SF_ADM_SETTINGS)) {
            /* Beyaz liste dışı → yaz. Bu dal sessizce geçilmez, LOGLANIR:
               panelden gelmeyen bir anahtar denemesi bilinmesi gereken bir olaydır. */
            $adminErr = 'Unknown setting key — nothing was changed.';
            sf_log_game_event('admin.setting_key_rejected', [
                'key' => mb_substr($key, 0, 64), 'admin' => (int) ($player['ID'] ?? 0),
            ]);
        } else {
            [$label, $type] = SF_ADM_SETTINGS[$key];
            $raw = (string) ($_POST['value'] ?? '');
            $val = $raw;
            if ($type === 'bool') {
                $val = ($raw === '1' || $raw === 'on' || $raw === 'true') ? '1' : '0';
            } elseif ($type === 'int') {
                if (!preg_match('~^-?\d+$~', trim($raw))) {
                    $adminErr = $label . ': whole numbers only.';
                    $val = null;
                } else {
                    $val = (string) max(0, min(3650, (int) trim($raw)));
                }
            } else {
                $val = mb_substr(trim($raw), 0, 500);
            }
            if ($val !== null && $adminErr === '') {
                $old = sfSettingGet($db, $key, null);
                sfSettingSet($db, $key, $val);
                sfSettingCacheClear();
                sf_admin_audit($db, $player, 'setting.change', 0,
                    [$key => [$old, $val]]);
                $adminMsg = $label . ' saved.';
            }
        }
    } elseif ($act === 'item_stat_repair') {
        try {
            $result = sf_item_stat_balance_apply($db, (int) ($player['ID'] ?? 0));
            sf_admin_audit($db, $player, 'server.item_stat_repair', (int) $result['run_id'], $result);
            $adminMsg = (int) $result['changed_items'] > 0
                ? 'Item stat repair done — ' . (int) $result['changed_items'] . ' item(s), '
                    . (int) $result['changed_fields'] . ' stat value(s) raised. Backup run #'
                    . (int) $result['run_id'] . ' can be rolled back.'
                : 'Item stat hierarchy is already clean — nothing was changed.';
        } catch (Throwable $e) {
            $adminErr = 'Item stat repair failed, nothing was changed: ' . $e->getMessage();
        }
    } elseif ($act === 'item_stat_rollback') {
        try {
            $result = sf_item_stat_balance_rollback($db);
            sf_admin_audit($db, $player, 'server.item_stat_rollback', (int) $result['run_id'], $result);
            $adminMsg = (int) $result['run_id'] > 0
                ? 'Item stat repair run #' . (int) $result['run_id'] . ' rolled back — '
                    . (int) $result['restored'] . ' item(s) restored, '
                    . (int) $result['skipped'] . ' item(s) safely skipped because they changed afterward.'
                : 'There is no applied item stat repair to roll back.';
        } catch (Throwable $e) {
            $adminErr = 'Item stat rollback failed, nothing was changed: ' . $e->getMessage();
        }
    } elseif ($act === 'rune_repair') {
        /* ★ RÜN ONARIMI (2026-08-09) — bkz. sf/item.php `getRuneValueCap()`.
           Kod düzeltmesi yalnız YENİ üretilen eşyaları etkiler; oyuncuların
           ÇANTASINDA duran eski eşyalar sınırı aşmaya devam eder. Bir oyuncu
           karakter ekranında +1.326% ateş hasarı bildirdi — o değer `items`
           tablosunda duruyor ve dosya güncellemesiyle kendiliğinden düzelmez.
           Bu düğme veriyi tek seferde hizaya çeker.
           ⚠️ Yıkıcı: değerleri KIRPAR ve silah dışındaki element-hasarı rünlerini
              SİLER. Bu yüzden rapor (dry-run) her zaman üstte gösteriliyor. */
        require_once dirname(__DIR__, 3) . '/sf/item.php';
        $fixedClamp = 0; $fixedRemove = 0;
        try {
            $db->beginTransaction();
            // 1) Tür başına tavanı aşan değerleri kırp.
            foreach ([35 => 15, 36 => 75, 37 => 75, 38 => 75, 39 => 25,
                      40 => 60, 41 => 60, 42 => 60] as $rid => $cap) {
                $st = $db->prepare('UPDATE items SET a6 = :cap WHERE a3 = :rid AND a6 > :cap2');
                $st->execute([':cap' => $cap, ':rid' => $rid, ':cap2' => $cap]);
                $fixedClamp += $st->rowCount();
            }
            /* 2) Element hasarı rünü (40-42) silah OLMAYAN eşyalarda → kaldır.
                  `type` kolonu üst bitlerde ek veri taşıyabildiği için alt 16 bit
                  ile karşılaştırılıyor (silah = 1). */
            $st = $db->prepare('UPDATE items SET a3 = 0, a6 = 0
                                 WHERE a3 BETWEEN 40 AND 42 AND MOD(type, 65536) <> 1');
            $st->execute();
            $fixedRemove = $st->rowCount();
            $db->commit();
            sf_admin_audit($db, $player, 'server.rune_repair', 0,
                ['clamped' => $fixedClamp, 'removed' => $fixedRemove]);
            $adminMsg = 'Rune repair done — ' . $fixedClamp . ' value(s) clamped, '
                . $fixedRemove . ' misplaced element-damage rune(s) removed.';
        } catch (Throwable $e) {
            if ($db->inTransaction()) { $db->rollBack(); }
            $adminErr = 'Rune repair failed, nothing was changed: ' . $e->getMessage();
        }
    } elseif ($act === 'clear_schema_cache') {
        /* ★ Bu düğme 2026-07-28'de gerçek bir ihtiyaçtan doğdu: şema kontrolü
           `tmp/schema_check_v3.txt` ile SAATTE BİR çalışıyor, bu yüzden yeni bir
           kolon eklendiğinde bir saate kadar oluşmuyor. Dosyayı elle silmek
           gerekiyordu; artık panelden yapılabiliyor. */
        $f = dirname(__DIR__, 3) . '/tmp/schema_check_v3.txt';
        if (is_file($f) && @unlink($f)) {
            sf_admin_audit($db, $player, 'server.schema_cache_clear');
            $adminMsg = 'Schema cache cleared — the next request re-checks all columns.';
        } else {
            $adminMsg = 'Schema cache was already empty.';
        }
    }
}

/* ═══════════════════════════ DURUM ═══════════════════════════ */
$dbInfo = ['version' => '?', 'name' => '?', 'size' => null, 'tables' => null];
try {
    $dbInfo['version'] = (string) $db->query('SELECT VERSION()')->fetchColumn();
    $dbInfo['name']    = (string) $db->query('SELECT DATABASE()')->fetchColumn();
    $st = $db->query("SELECT COUNT(*) t, COALESCE(SUM(data_length + index_length),0) s
                      FROM information_schema.TABLES WHERE table_schema = DATABASE()");
    if ($r = $st->fetch(PDO::FETCH_ASSOC)) {
        $dbInfo['tables'] = (int) $r['t'];
        $dbInfo['size']   = (int) $r['s'];
    }
} catch (Throwable $e) { /* teşhis bilgisi; yoksa sayfa yine çalışır */ }

/* Rün ihlali raporu (SALT OKUMA). Düğmeye basılmadan önce gerçek veri görünsün —
   onarım yıkıcı olduğu için "önce bak, sonra bas" sırası bilinçli. */
$runeBad = ['clamp' => 0, 'misplaced' => 0, 'worst' => []];
try {
    $caps = [35 => 15, 36 => 75, 37 => 75, 38 => 75, 39 => 25, 40 => 60, 41 => 60, 42 => 60];
    $names = [35 => 'Hit points', 36 => 'Fire resist', 37 => 'Cold resist', 38 => 'Lightning resist',
              39 => 'Total resist', 40 => 'Fire damage', 41 => 'Cold damage', 42 => 'Lightning damage'];
    foreach ($caps as $rid => $cap) {
        $st = $db->prepare('SELECT COUNT(*) c, COALESCE(MAX(a6),0) m FROM items WHERE a3 = ? AND a6 > ?');
        $st->execute([$rid, $cap]);
        $r = $st->fetch(PDO::FETCH_ASSOC);
        if ((int) $r['c'] > 0) {
            $runeBad['clamp'] += (int) $r['c'];
            $runeBad['worst'][] = $names[$rid] . ': ' . (int) $r['c'] . ' item(s), max '
                . (int) $r['m'] . '% (cap ' . $cap . '%)';
        }
    }
    $st = $db->query('SELECT COUNT(*) FROM items WHERE a3 BETWEEN 40 AND 42 AND MOD(type, 65536) <> 1');
    $runeBad['misplaced'] = (int) $st->fetchColumn();
} catch (Throwable $e) { /* teşhis; başarısız olursa sayfa yine çalışır */ }

/* Rarity stat hierarchy dry-run. This is intentionally separate from runes:
   it never reduces a stat and its apply action stores an exact rollback image. */
$itemStatReport = ['changed_items' => 0, 'changed_fields' => 0, 'owners' => 0, 'scanned' => 0, 'changes' => []];
$itemStatLastRun = null;
try {
    $itemStatReport = sf_item_stat_balance_analyze($db);
    $itemStatLastRun = sf_item_stat_balance_last_run($db);
} catch (Throwable $e) { /* read-only diagnostics; keep the server page available */ }

$schemaFile = dirname(__DIR__, 3) . '/tmp/schema_check_v3.txt';
$schemaAge  = is_file($schemaFile) ? ($now - (int) @file_get_contents($schemaFile)) : null;

$bytes = static function (?int $b): string {
    if ($b === null) { return '?'; }
    $u = ['B', 'KB', 'MB', 'GB']; $i = 0;
    $v = (float) $b;
    while ($v >= 1024 && $i < 3) { $v /= 1024; $i++; }
    return number_format($v, $i === 0 ? 0 : 1) . ' ' . $u[$i];
};

/* Kayıtlı ayarlar: beyaz liste + tabloda olup listede olmayanlar (salt okunur). */
$stored = [];
try {
    foreach ($db->query('SELECT skey, svalue, updated_at FROM sf_settings ORDER BY skey') as $r) {
        $stored[(string) $r['skey']] = [(string) $r['svalue'], (int) $r['updated_at']];
    }
} catch (Throwable $e) { }
$extra = array_diff_key($stored, SF_ADM_SETTINGS);
?>

<?php if ($adminMsg !== ''): ?><div class="msg"><?= e($adminMsg) ?></div><?php endif; ?>
<?php if ($adminErr !== ''): ?><div class="msg err"><?= e($adminErr) ?></div><?php endif; ?>

<h2>Environment</h2>
<div class="adm-grid">
  <div class="adm-kpi"><b><?= e(PHP_VERSION) ?></b><span>PHP</span></div>
  <div class="adm-kpi"><b><?= e($dbInfo['version']) ?></b><span>Database</span></div>
  <div class="adm-kpi"><b><?= $dbInfo['tables'] !== null ? sf_admin_n($dbInfo['tables']) : '?' ?></b><span>Tables</span></div>
  <div class="adm-kpi"><b><?= e($bytes($dbInfo['size'])) ?></b><span>DB size</span></div>
</div>
<div class="panel">
  <div class="row"><span>Database name</span><span><code><?= e($dbInfo['name']) ?></code></span></div>
  <div class="row"><span>Server time</span><span><?= e(date('Y-m-d H:i:s', $now)) ?> (<?= e(date_default_timezone_get()) ?>)</span></div>
  <div class="row"><span>Maintenance mode</span><span>
    <span class="badge <?= !empty($GLOBALS['serverMaintenance']) ? 'b-off' : 'b-on' ?>">
      <?= !empty($GLOBALS['serverMaintenance']) ? 'ON — players locked out' : 'off' ?></span>
  </span></div>
  <div class="row"><span>Schema check</span><span>
    <?php if ($schemaAge === null): ?>
      <span class="badge b-soon">will run on next request</span>
    <?php else: ?>
      <?= e(sf_admin_n(intdiv($schemaAge, 60))) ?> min ago
    <?php endif; ?>
  </span></div>
</div>
<p class="adm-note">
  Maintenance mode is <code>$serverMaintenance</code> in <code>settings.php</code> and is
  <b>not editable here</b> on purpose: writing PHP files from the web means one syntax error
  can take the whole server down. That exact failure happened on 2026-07-28 (D-115).
</p>

<h2 style="margin-top:18px">Live settings</h2>
<p class="hint">
  Stored in the <code>sf_settings</code> table, applied immediately — no file edit, no restart.
</p>
<div class="panel">
  <?php foreach (SF_ADM_SETTINGS as $key => [$label, $type, $desc]):
      $cur = $stored[$key][0] ?? '';
      $upd = $stored[$key][1] ?? 0;
  ?>
    <form method="post" style="padding:9px 0;border-bottom:1px dashed rgba(120,165,185,.18)">
      <input type="hidden" name="t" value="<?= e($csrf) ?>">
      <input type="hidden" name="key" value="<?= e($key) ?>">
      <div class="adm-form">
        <div style="grid-column:span 2">
          <label><?= e($label) ?> <span style="text-transform:none;opacity:.7">(<?= e($key) ?>)</span></label>
          <?php if ($type === 'bool'): ?>
            <select name="value">
              <option value="1" <?= $cur === '1' ? 'selected' : '' ?>>enabled</option>
              <option value="0" <?= $cur !== '1' ? 'selected' : '' ?>>disabled</option>
            </select>
          <?php elseif ($type === 'int'): ?>
            <input type="number" name="value" value="<?= e($cur) ?>" min="0" max="3650" step="1">
          <?php else: ?>
            <input type="text" name="value" value="<?= e($cur) ?>" maxlength="500">
          <?php endif; ?>
        </div>
        <div>
          <button class="btn" type="submit" name="act" value="save_setting">Save</button>
        </div>
      </div>
      <p class="adm-note">
        <?= $desc !== '' ? e($desc) . ' · ' : '' ?>
        <?= $upd > 0 ? 'last changed ' . e(date('Y-m-d H:i', $upd)) : 'never set — using the built-in default' ?>
      </p>
    </form>
  <?php endforeach; ?>
</div>

<?php if ($extra): ?>
  <h2 style="margin-top:18px">Other stored values <span class="hint">(read-only)</span></h2>
  <div class="panel">
    <div class="adm-scroll">
      <table class="adm-tbl">
        <thead><tr><th>Key</th><th>Value</th><th>Updated</th></tr></thead>
        <tbody>
        <?php foreach ($extra as $k => [$v, $u]): ?>
          <tr>
            <td><code><?= e($k) ?></code></td>
            <td class="hint" style="word-break:break-all"><?= e(mb_substr($v, 0, 120)) ?></td>
            <td class="hint"><?= $u > 0 ? e(date('Y-m-d H:i', $u)) : '—' ?></td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table>
    </div>
    <p class="adm-note">
      These are written by the game engine (cycle anchors, reset markers). They are shown for
      diagnosis but <b>not editable</b> — hand-editing an anchor can desync an running event.
    </p>
  </div>
<?php endif; ?>

<h2 style="margin-top:18px">Backups</h2>
<div class="panel">
  <div class="row"><span>Database size</span><span>
    <?= $dbInfo['tables'] !== null ? sf_admin_n($dbInfo['tables']) . ' tables' : '?' ?> ·
    <?= e($bytes($dbInfo['size'])) ?>
  </span></div>
  <p class="adm-note">
    <?php /* ⚠️ 2026-07-28 — SQL DÖKÜMÜ VE DOSYA ZIP'İ İNDİRME UÇLARI KALDIRILDI
             (kullanıcı kararı). Gerekçe doğruydu: iki uç da tek istekte sunucunun
             tamamını dışarı taşıyabiliyordu — dosya ZIP'i `settings.php` ile DB
             parolasını ve bütün tuzları içeriyordu, yani DB dökümünden bile hassastı.
             Yedek yolu artık panelden GEÇMİYOR: DB için veritabanı aracı, dosyalar
             için FTP. Panelin saldırı yüzeyi bu kadar küçülüyor.
             Kaldırılan dosyalar: `menu/backup.php` · `menu/filebackup.php`
             (yedek: `scratchpad/_removed_backup_endpoints/`). */ ?>
    Backups are <b>deliberately not downloadable from this panel</b>. A single request here
    could otherwise carry the whole server out: the file archive contained
    <code>settings.php</code> — database password, salts and payment keys — which is even
    more sensitive than the data itself.
    <br>Use your database tool for SQL dumps and FTP for the files. Keeping those paths
    outside the web panel removes the largest single-request exposure it had.
  </p>
</div>

<h2 style="margin-top:18px">Maintenance</h2>
<div class="panel">
  <form method="post">
    <input type="hidden" name="t" value="<?= e($csrf) ?>">
    <button class="btn" type="submit" name="act" value="clear_schema_cache">Clear schema cache</button>
  </form>
  <p class="adm-note">
    The column check runs at most <b>once per hour</b> (<code>tmp/schema_check_v3.txt</code>).
    After a code update that adds a database column, the column may not exist yet — which
    breaks every request that touches it. This button forces the check on the next request.
  </p>
</div>

<h2 style="margin-top:18px">Item stat hierarchy</h2>
<div class="panel">
  <div class="row"><span>Wearable items scanned</span><span><?= sf_admin_n((int) $itemStatReport['scanned']) ?></span></div>
  <div class="row"><span>Epic / Legendary items below their rarity</span><span>
    <span class="badge <?= (int) $itemStatReport['changed_items'] > 0 ? 'b-off' : 'b-on' ?>">
      <?= sf_admin_n((int) $itemStatReport['changed_items']) ?> item(s)</span>
  </span></div>
  <div class="row"><span>Stat values that would be raised</span><span>
    <?= sf_admin_n((int) $itemStatReport['changed_fields']) ?> across
    <?= sf_admin_n((int) $itemStatReport['owners']) ?> owner(s)
  </span></div>

  <?php foreach (array_slice($itemStatReport['changes'], 0, 8) as $change): ?>
    <div class="row"><span>&nbsp;&nbsp;↳ item #<?= sf_admin_n((int) $change['item_id']) ?></span><span><code>
      owner <?= sf_admin_n((int) $change['owner_id']) ?> · type <?= (int) $change['item_type'] ?> ·
      <?= (int) $change['rarity'] === 2 ? 'Legendary' : 'Epic' ?> · target <?= sf_admin_n((int) $change['target']) ?>
    </code></span></div>
  <?php endforeach; ?>

  <?php if ((int) $itemStatReport['changed_items'] > 0): ?>
    <form method="post" style="margin-top:10px">
      <input type="hidden" name="t" value="<?= e($csrf) ?>">
      <button class="btn" type="submit" name="act" value="item_stat_repair">Repair item stat hierarchy</button>
    </form>
  <?php else: ?>
    <p class="adm-note" style="margin-top:10px">Nothing to repair — existing items respect the measurable rarity hierarchy.</p>
  <?php endif; ?>

  <?php if (is_array($itemStatLastRun) && ($itemStatLastRun['status'] ?? '') === 'applied'): ?>
    <form method="post" style="margin-top:10px">
      <input type="hidden" name="t" value="<?= e($csrf) ?>">
      <button class="btn" type="submit" name="act" value="item_stat_rollback">Roll back repair #<?= (int) $itemStatLastRun['id'] ?></button>
    </form>
  <?php endif; ?>

  <p class="adm-note">
    This report always uses the database connection of the world whose admin panel is open;
    it does not contain any hard-coded local player, item or database identifiers.<br>
    New items use an explicit <b>Normal &lt; Epic &lt; Legendary</b> attribute curve;
    Legendary attributes are at least <b>15% above Epic</b> at the same level.
    The repair never lowers Normal items: it raises only provably weaker Epic/Legendary
    values for the same owner and equipment type. Zero stat slots, runes, gems, damage,
    armor and blacksmith data are untouched. Every changed row is backed up in the database;
    rollback restores it only if the item has not changed since the repair.
  </p>
</div>

<h2 style="margin-top:18px">Rune limits</h2>
<div class="panel">
  <div class="row"><span>Values above their cap</span><span>
    <span class="badge <?= $runeBad['clamp'] > 0 ? 'b-off' : 'b-on' ?>">
      <?= sf_admin_n($runeBad['clamp']) ?> item(s)</span>
  </span></div>
  <div class="row"><span>Element damage on non-weapons</span><span>
    <span class="badge <?= $runeBad['misplaced'] > 0 ? 'b-off' : 'b-on' ?>">
      <?= sf_admin_n($runeBad['misplaced']) ?> item(s)</span>
  </span></div>
  <?php foreach ($runeBad['worst'] as $line): ?>
    <div class="row"><span>&nbsp;&nbsp;↳</span><span><code><?= e($line) ?></code></span></div>
  <?php endforeach; ?>

  <?php if ($runeBad['clamp'] > 0 || $runeBad['misplaced'] > 0): ?>
    <form method="post" style="margin-top:10px"
          onsubmit="return confirm('This rewrites item data and cannot be undone. Continue?');">
      <input type="hidden" name="t" value="<?= e($csrf) ?>">
      <button class="btn" type="submit" name="act" value="rune_repair">Repair rune values</button>
    </form>
  <?php else: ?>
    <p class="adm-note" style="margin-top:10px">Nothing to repair — all rune values are within their caps.</p>
  <?php endif; ?>

  <p class="adm-note">
    A player reported <b>+1,326% fire damage</b>. The code fix in <code>sf/item.php</code> only
    affects <b>newly generated</b> items — rows already sitting in players' inventories keep
    their old values, so uploading the files does <b>not</b> clean them up by itself. This
    button does.
    <br>Caps: element damage <b>60%</b> (weapons only) · element resistance <b>75%</b> ·
    hit points <b>15%</b> · total resistance <b>25%</b> per item.
    <br><b>Destructive:</b> over-cap values are clamped and element-damage runes sitting on
    non-weapons are removed. The counts above are a dry run — read them first.
  </p>
</div>
