<?php
/**
 * sf/announcements.php — DUYURULARIN TEK KAYNAGI
 *
 * NEDEN VAR (bildirilen istek md.3): *"Webshoptaki Announcement kismina bir sey
 * paylasmak icin admin panelde paylasim yapma yeri yok."*
 *
 * ONCEKI DURUM — iki yarim mekanizma yan yana duruyordu:
 *   1. `sf_settings.server_motd` — TEK SATIRLIK metin, admin panelinde Hellevator
 *      gun sayaclarinin arasina sikismis bir `<input type=text>`. Baslik yok,
 *      tarih yok, birden fazla duyuru yok, yayindan kaldirma yok.
 *   2. `menu/sections/events.php` → "Announcements" paneli, icinde SABIT YAZI:
 *      *"No announcements right now."* Hicbir veri kaynagina bagli degildi.
 *
 * Bu dosya ikisinin yerine gecer. Yazan (admin paneli) ve okuyan (Overview,
 * Events) ayni fonksiyonlari kullanir — D-177'deki dersin aynisi: ayni veriyi iki
 * yerde ayri sorguyla okursan er ya da gec biri otekinden sapar.
 *
 * ⚠️ ESKI `server_motd` KAYBOLMAZ: sema ilk kez olusurken doluysa duyuruya
 *    cevrilir (bkz. sf_ann_ensure_schema). Bir kez calisir, tekrarlamaz.
 *
 * ⚠️ GOVDE HTML DEGIL: metin ekrana `htmlspecialchars` ile basilir, yalniz satir
 *    sonlari `<br>`e cevrilir. Panele HTML girisi acmak, yetkili hesabi ele
 *    gecirildiginde her oyuncunun tarayicisinda kod calistirmak demektir.
 */

declare(strict_types=1);

/**
 * ⚠️ `sf_log_game_event()` bagimliligi BURADA yuklenir, cagirana birakilmaz.
 *    `menu/index.php` trace.php'yi require ETMIYOR (dogrulandi). Motor bunu
 *    cagirana birakirsa, `server_motd` dolu bir sunucuda Overview sayfasi
 *    "Call to undefined function sf_log_game_event()" ile **fatal** verirdi —
 *    tam olarak `sf/rewarble.php`'nin basinda anlatilan tuzak.
 *    (trace.php tum tanimlarini `function_exists` ile korur → tekrar yukleme zararsiz.)
 */
require_once __DIR__ . '/trace.php';

if (!function_exists('sf_ann_kinds')) {

/** Duyuru turleri: anahtar => [etiket, vurgu rengi]. Beyaz liste — baskasi yazilamaz. */
function sf_ann_kinds(): array
{
    return [
        'info'    => ['News',        'rgba(232,196,106,.55)'],
        'event'   => ['Event',       'rgba(120,205,150,.55)'],
        'warning' => ['Maintenance', 'rgba(224,138,102,.65)'],
    ];
}

function sf_ann_ensure_schema(PDO $db): void
{
    static $done = [];
    $k = spl_object_id($db);
    if (isset($done[$k])) {
        return;
    }
    $done[$k] = true;

    try {
        $fresh = !sf_ann_table_exists($db);

        $db->exec(
            "CREATE TABLE IF NOT EXISTS sf_announcements (
                id INT AUTO_INCREMENT PRIMARY KEY,
                title VARCHAR(120) NOT NULL DEFAULT '',
                body TEXT NOT NULL,
                kind VARCHAR(16) NOT NULL DEFAULT 'info',
                pinned TINYINT(1) NOT NULL DEFAULT 0,
                published TINYINT(1) NOT NULL DEFAULT 1,
                starts_at BIGINT NOT NULL DEFAULT 0,
                ends_at BIGINT NOT NULL DEFAULT 0,
                created_by INT NOT NULL DEFAULT 0,
                created_at BIGINT NOT NULL DEFAULT 0,
                updated_at BIGINT NOT NULL DEFAULT 0,
                KEY idx_live (published, starts_at, ends_at),
                KEY idx_order (pinned, created_at)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"
        );

        /* Tek seferlik gecis: eski `server_motd` bos degilse duyuruya cevrilir.
           Yalniz tablo BU CAGRIDA olustuysa calisir — sonradan silinen bir duyuru
           bir daha geri gelmez. */
        if ($fresh) {
            $motd = trim((string) (sf_ann_legacy_motd($db) ?? ''));
            if ($motd !== '') {
                $now = time();
                $db->prepare(
                    'INSERT INTO sf_announcements
                     (title, body, kind, pinned, published, created_at, updated_at)
                     VALUES (:t, :b, :k, 1, 1, :n, :n2)'
                )->execute([
                    ':t' => 'Announcement', ':b' => $motd, ':k' => 'info',
                    ':n' => $now, ':n2' => $now,
                ]);
                sf_log_game_event('announcement.motd_migrated', ['length' => strlen($motd)]);
            }
        }
    } catch (Throwable $e) {
        sf_log_game_event('announcement.schema_error', ['message' => $e->getMessage()]);
    }
}

function sf_ann_table_exists(PDO $db): bool
{
    try {
        $st = $db->prepare(
            'SELECT 1 FROM information_schema.TABLES
              WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :t LIMIT 1'
        );
        $st->execute([':t' => 'sf_announcements']);
        return $st->fetchColumn() !== false;
    } catch (Throwable $e) {
        return false;
    }
}

/** Eski tek satirlik duyuru. Ayar tablosu yoksa null. */
function sf_ann_legacy_motd(PDO $db): ?string
{
    try {
        $st = $db->prepare("SELECT svalue FROM sf_settings WHERE skey = 'server_motd' LIMIT 1");
        $st->execute();
        $v = $st->fetchColumn();
        return $v === false ? null : (string) $v;
    } catch (Throwable $e) {
        return null;
    }
}

/* ═══════════════════════════ OKUMA ═══════════════════════════ */

/**
 * Oyuncuya GORUNEN duyurular: yayinda + zaman penceresi icinde.
 * Sabitlenmisler once, sonra en yeni.
 *
 * @return array<int,array<string,mixed>>
 */
function sf_ann_active(PDO $db, int $limit = 10, bool $ensureSchema = true): array
{
    if ($ensureSchema) sf_ann_ensure_schema($db);
    try {
        $st = $db->prepare(
            'SELECT * FROM sf_announcements
              WHERE published = 1
                AND (starts_at = 0 OR starts_at <= :n1)
                AND (ends_at   = 0 OR ends_at   >  :n2)
              ORDER BY pinned DESC, created_at DESC
              LIMIT ' . max(1, min(50, $limit))
        );
        $st->execute([':n1' => time(), ':n2' => time()]);
        return $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
    } catch (Throwable $e) {
        return [];
    }
}

/** Panel listesi: taslak ve suresi gecmisler DAHIL. */
function sf_ann_all(PDO $db, int $limit = 50): array
{
    sf_ann_ensure_schema($db);
    try {
        $st = $db->query(
            'SELECT * FROM sf_announcements
              ORDER BY pinned DESC, created_at DESC
              LIMIT ' . max(1, min(200, $limit))
        );
        return $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
    } catch (Throwable $e) {
        return [];
    }
}

function sf_ann_get(PDO $db, int $id): ?array
{
    sf_ann_ensure_schema($db);
    try {
        $st = $db->prepare('SELECT * FROM sf_announcements WHERE id = :i LIMIT 1');
        $st->execute([':i' => $id]);
        return $st->fetch(PDO::FETCH_ASSOC) ?: null;
    } catch (Throwable $e) {
        return null;
    }
}

/**
 * Bir duyurunun EKRANDAKI durumu. Yetkili "yayinda" isaretledigi halde tarih
 * penceresi yuzunden gorunmeyen duyuruyu fark edebilsin diye ayri hesaplanir —
 * bu tam olarak "neden gorunmuyor?" sorusunu doguran durum.
 *
 * @return string live | draft | scheduled | expired
 */
function sf_ann_state(array $row, ?int $now = null): string
{
    $now = $now ?? time();
    if ((int) $row['published'] !== 1)                             return 'draft';
    if ((int) $row['starts_at'] > 0 && (int) $row['starts_at'] > $now) return 'scheduled';
    if ((int) $row['ends_at']   > 0 && (int) $row['ends_at']  <= $now) return 'expired';
    return 'live';
}

/* ═══════════════════════════ YAZMA ═══════════════════════════ */

/**
 * Duyuru olusturur/gunceller.
 *
 * @param int $id 0 = yeni kayit.
 * @return array{ok:bool, id?:int, error?:string}
 */
function sf_ann_save(PDO $db, int $id, array $in, int $adminId): array
{
    sf_ann_ensure_schema($db);

    $title = trim((string) ($in['title'] ?? ''));
    $body  = trim((string) ($in['body'] ?? ''));
    $kind  = (string) ($in['kind'] ?? 'info');

    if ($body === '') {
        return ['ok' => false, 'error' => 'The announcement text cannot be empty.'];
    }
    if (!array_key_exists($kind, sf_ann_kinds())) {
        return ['ok' => false, 'error' => 'Unknown announcement type.'];
    }

    $title = mb_substr($title, 0, 120);
    $body  = mb_substr($body, 0, 4000);

    $starts = sf_ann_parse_time((string) ($in['starts_at'] ?? ''));
    $ends   = sf_ann_parse_time((string) ($in['ends_at'] ?? ''));
    if ($starts > 0 && $ends > 0 && $ends <= $starts) {
        return ['ok' => false, 'error' => 'The end time must be after the start time.'];
    }

    $pinned    = !empty($in['pinned']) ? 1 : 0;
    $published = !empty($in['published']) ? 1 : 0;
    $now       = time();

    try {
        if ($id > 0) {
            $st = $db->prepare(
                'UPDATE sf_announcements
                    SET title = :t, body = :b, kind = :k, pinned = :p, published = :pub,
                        starts_at = :s, ends_at = :e, updated_at = :u
                  WHERE id = :i'
            );
            $st->execute([':t' => $title, ':b' => $body, ':k' => $kind, ':p' => $pinned,
                          ':pub' => $published, ':s' => $starts, ':e' => $ends,
                          ':u' => $now, ':i' => $id]);
            return ['ok' => true, 'id' => $id];
        }

        $st = $db->prepare(
            'INSERT INTO sf_announcements
             (title, body, kind, pinned, published, starts_at, ends_at, created_by, created_at, updated_at)
             VALUES (:t,:b,:k,:p,:pub,:s,:e,:by,:c,:u)'
        );
        $st->execute([':t' => $title, ':b' => $body, ':k' => $kind, ':p' => $pinned,
                      ':pub' => $published, ':s' => $starts, ':e' => $ends,
                      ':by' => $adminId, ':c' => $now, ':u' => $now]);
        return ['ok' => true, 'id' => (int) $db->lastInsertId()];
    } catch (Throwable $e) {
        sf_log_game_event('announcement.save_failed', ['id' => $id, 'message' => $e->getMessage()]);
        return ['ok' => false, 'error' => 'Could not save — nothing was changed.'];
    }
}

function sf_ann_delete(PDO $db, int $id): bool
{
    sf_ann_ensure_schema($db);
    try {
        $st = $db->prepare('DELETE FROM sf_announcements WHERE id = :i');
        $st->execute([':i' => $id]);
        return $st->rowCount() > 0;
    } catch (Throwable $e) {
        return false;
    }
}

/** Yayin durumunu tersine cevirir. @return int|null yeni deger */
function sf_ann_toggle(PDO $db, int $id): ?int
{
    $row = sf_ann_get($db, $id);
    if ($row === null) {
        return null;
    }
    $new = (int) $row['published'] === 1 ? 0 : 1;
    try {
        $db->prepare('UPDATE sf_announcements SET published = :p, updated_at = :u WHERE id = :i')
           ->execute([':p' => $new, ':u' => time(), ':i' => $id]);
        return $new;
    } catch (Throwable $e) {
        return null;
    }
}

/* ═══════════════════════════ BICIMLEME ═══════════════════════════ */

/**
 * `datetime-local` girdisini zaman damgasina cevirir. Bos/gecersiz → 0 (sinirsiz).
 * ⚠️ Sunucu saat dilimi kullanilir — panelde de sunucu saati yaziyor, ikisi ayni.
 */
function sf_ann_parse_time(string $raw): int
{
    $raw = trim($raw);
    if ($raw === '') {
        return 0;
    }
    $ts = strtotime($raw);
    return $ts === false ? 0 : (int) $ts;
}

/** Zaman damgasi → `datetime-local` girdi degeri. 0 → bos. */
function sf_ann_input_time(int $ts): string
{
    return $ts > 0 ? date('Y-m-d\TH:i', $ts) : '';
}

/**
 * Govdeyi ekrana GUVENLE basar: once escape, sonra satir sonlari `<br>`.
 * ⚠️ Sira onemli — once escape edilmezse duyuruya yazilan HTML calisirdi.
 */
function sf_ann_body_html(string $body): string
{
    return nl2br(htmlspecialchars($body, ENT_QUOTES, 'UTF-8'), false);
}

}
