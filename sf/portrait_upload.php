<?php
/**
 * sf/portrait_upload.php — ÖZEL PORTRE YÜKLEME (ROADMAP Faz 9 · M1d)
 *
 * ★ ÇALIŞMA MEKANİZMASI (2026-07-21'de deneyerek çözüldü):
 *   Unity client portreleri şu klasörden okur:
 *       res/sfgame3/assets/<sürüm>/WebGL/portraits/special/special<ID>   (UZANTISIZ)
 *   Buradaki 183 yerleşik dosya `UnityFS` paketidir AMA client HAM PNG/JPEG/GIF de
 *   kabul eder — kaynakta zaten 11 tane ham resim duruyor (special1000..1004 ve
 *   zaman damgası ID'liler). Yani özel avatar = o klasöre ham resim yazmak.
 *   Ayrıca `players.renew = 1` yazılmazsa client eski portreyi göstermeye devam eder.
 *
 * ⚠️ REFERANS KAYNAKTAKİ (sfgame2026) AÇIKLAR — HİÇBİRİ BURAYA ALINMADI:
 *   1. Kimlik `$_COOKIE['usid']`'den okunuyordu → herkes BAŞKASININ avatarını
 *      değiştirebiliyordu. Burada oturum çağıran taraftan doğrulanmış gelir.
 *   2. MIME `image/png` ise dosya `move_uploaded_file` ile OLDUĞU GİBİ yazılıyordu
 *      → PNG imzalı polyglot dosya diske düşerdi. Burada HER dosya koşulsuz
 *      GD ile yeniden kodlanır; orijinal baytların hiçbiri diske yazılmaz.
 *   3. Boyut/çözünürlük limiti yoktu (decompression bomb). Burada üçü de var.
 *   4. Dosya adı zaman damgasından üretiliyordu (tahmin edilebilir) → random_bytes.
 *   5. Kota/rate-limit yoktu → burada oyuncu başına adet + saatlik limit var.
 */
declare(strict_types=1);

require_once __DIR__ . '/premium.php';

/* ── Limitler (settings.php'den ezilebilir) ─────────────────────────────────── */
function sf_pu_max_bytes(): int   { return max(1, (int) ($GLOBALS['portraitUploadMaxBytes']  ?? 2 * 1024 * 1024)); }
function sf_pu_max_side(): int    { return max(64, (int) ($GLOBALS['portraitUploadMaxSide']  ?? 2000)); }
function sf_pu_max_pixels(): int  { return max(4096, (int) ($GLOBALS['portraitUploadMaxPixels'] ?? 4000000)); }
function sf_pu_out_side(): int    { return max(64, (int) ($GLOBALS['portraitUploadOutSide']  ?? 600)); }
function sf_pu_quota(): int       { return max(1, (int) ($GLOBALS['portraitUploadQuota']     ?? 5)); }
function sf_pu_per_hour(): int    { return max(1, (int) ($GLOBALS['portraitUploadPerHour']   ?? 3)); }

/** Yüklenen portrelerin ID aralığı — yerleşiklerle ASLA çakışmasın. */
const SF_PU_ID_MIN = 2000000;
const SF_PU_ID_MAX = 2147000000;

/** Client'ın portreleri okuduğu asset klasörü (sürüm klasörü değişebilir → glob). */
function sf_pu_asset_dirs(): array
{
    $root = dirname(__DIR__) . '/res/sfgame3/assets';
    $hits = glob($root . '/*/WebGL/portraits/special', GLOB_ONLYDIR) ?: [];
    return array_map(static fn(string $d): string => rtrim($d, '\\/') . DIRECTORY_SEPARATOR, $hits);
}

/** Web shop'un küçük resim klasörü (specialN.png). */
function sf_pu_shop_dir(): string
{
    return dirname(__DIR__) . '/shop/img/special/';
}

function sf_pu_ensure_schema(PDO $db): void
{
    static $done = false;
    if ($done) return;
    $done = true;
    try {
        $db->exec("CREATE TABLE IF NOT EXISTS uploaded_portraits (
            id INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
            player_id INT NOT NULL,
            portrait_path VARCHAR(255) NOT NULL,
            portrait_id INT NOT NULL,
            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            KEY idx_player (player_id),
            UNIQUE KEY uniq_portrait (portrait_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    } catch (Throwable $e) { /* yut */ }
}

/** Oyuncunun yüklediği portreler (yalnız KENDİSİ görür). */
function sf_pu_list(PDO $db, int $playerId): array
{
    sf_pu_ensure_schema($db);
    try {
        $st = $db->prepare('SELECT portrait_id, created_at FROM uploaded_portraits
            WHERE player_id = :p ORDER BY id DESC');
        $st->execute([':p' => $playerId]);
        return $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
    } catch (Throwable $e) {
        return [];
    }
}

/** Son 1 saatteki yükleme sayısı (rate-limit). */
function sf_pu_recent_count(PDO $db, int $playerId): int
{
    try {
        $st = $db->prepare('SELECT COUNT(*) FROM uploaded_portraits
            WHERE player_id = :p AND created_at > (NOW() - INTERVAL 1 HOUR)');
        $st->execute([':p' => $playerId]);
        return (int) $st->fetchColumn();
    } catch (Throwable $e) {
        return 0;
    }
}

/** Çakışmayan rastgele portre kimliği (tahmin edilemez — zaman damgası DEĞİL). */
function sf_pu_new_id(PDO $db): int
{
    for ($i = 0; $i < 40; $i++) {
        $id = random_int(SF_PU_ID_MIN, SF_PU_ID_MAX);
        // DB'de ve diskte serbest mi
        $st = $db->prepare('SELECT 1 FROM uploaded_portraits WHERE portrait_id = :i');
        $st->execute([':i' => $id]);
        if ($st->fetchColumn()) continue;
        $busy = is_file(sf_pu_shop_dir() . 'special' . $id . '.png');
        foreach (sf_pu_asset_dirs() as $d) {
            if (is_file($d . 'special' . $id)) { $busy = true; break; }
        }
        if (!$busy) return $id;
    }
    return 0;
}

/**
 * Yüklenen dosyayı DOĞRULA ve GD ile YENİDEN KODLA.
 * Orijinal baytların hiçbiri diske yazılmaz → polyglot/EXIF/gömülü yük ölür.
 * @return array{ok:bool,error:string,png:string}
 */
function sf_pu_sanitize(string $tmpPath, int $declaredSize, bool $requireUploaded = true): array
{
    $fail = static fn(string $m): array => ['ok' => false, 'error' => $m, 'png' => ''];

    // $requireUploaded YALNIZ harness için false yapılır; üretim yolunda hep true.
    if ($requireUploaded && !is_uploaded_file($tmpPath)) {
        return $fail('Invalid upload.');
    }
    if (!is_file($tmpPath)) {
        return $fail('Invalid upload.');
    }
    $bytes = (int) @filesize($tmpPath);
    if ($bytes <= 0 || $bytes > sf_pu_max_bytes() || $declaredSize > sf_pu_max_bytes()) {
        return $fail('File too large (max ' . round(sf_pu_max_bytes() / 1048576, 1) . ' MB).');
    }

    /* 1) Sihirli baytlar — uzantıya/istemci MIME'ına GÜVENİLMEZ. SVG kabul edilmez. */
    $head = (string) @file_get_contents($tmpPath, false, null, 0, 12);
    $isPng  = str_starts_with($head, "\x89PNG\r\n\x1a\n");
    $isJpg  = str_starts_with($head, "\xFF\xD8\xFF");
    $isGif  = str_starts_with($head, 'GIF87a') || str_starts_with($head, 'GIF89a');
    $isWebp = str_starts_with($head, 'RIFF') && substr($head, 8, 4) === 'WEBP';
    if (!$isPng && !$isJpg && !$isGif && !$isWebp) {
        return $fail('Only PNG, JPEG, GIF or WebP images are allowed.');
    }

    /* 2) Gerçekten çözülebilen bir resim mi + boyut sınırları */
    $info = @getimagesize($tmpPath);
    if (!is_array($info) || empty($info[0]) || empty($info[1])) {
        return $fail('File is not a readable image.');
    }
    [$w, $h] = [(int) $info[0], (int) $info[1]];
    if ($w > sf_pu_max_side() || $h > sf_pu_max_side()) {
        return $fail('Image too large (max ' . sf_pu_max_side() . 'x' . sf_pu_max_side() . ').');
    }
    if ($w * $h > sf_pu_max_pixels()) {
        return $fail('Image has too many pixels.');   // decompression bomb
    }

    /* 3) KOŞULSUZ yeniden kodlama — PNG dahil. Referans kaynağın açığı buradaydı. */
    if (!function_exists('imagecreatefromstring')) {
        return $fail('Server image support unavailable.');
    }
    $raw = (string) @file_get_contents($tmpPath);
    $src = @imagecreatefromstring($raw);
    unset($raw);
    if ($src === false) {
        return $fail('Image could not be decoded.');
    }

    /* 4) Kareye sığdır + küçült (portre 600x600 yeterli, disk/bant tasarrufu) */
    $side = sf_pu_out_side();
    $dst  = imagecreatetruecolor($side, $side);
    imagealphablending($dst, false);
    imagesavealpha($dst, true);
    imagefill($dst, 0, 0, imagecolorallocatealpha($dst, 0, 0, 0, 127));

    $scale = min($side / max(1, $w), $side / max(1, $h));
    $nw = max(1, (int) round($w * $scale));
    $nh = max(1, (int) round($h * $scale));
    imagealphablending($dst, true);
    imagecopyresampled($dst, $src, (int) (($side - $nw) / 2), (int) (($side - $nh) / 2), 0, 0, $nw, $nh, $w, $h);
    imagedestroy($src);

    ob_start();
    $ok = imagepng($dst, null, 6);
    $png = (string) ob_get_clean();
    imagedestroy($dst);

    if (!$ok || $png === '' || !str_starts_with($png, "\x89PNG")) {
        return $fail('Image could not be processed.');
    }
    return ['ok' => true, 'error' => '', 'png' => $png];
}

/**
 * Tam yükleme akışı. Oturum/kimlik ÇAĞIRAN tarafta doğrulanmış olmalı.
 * @param array $player players satırı (ID, premium, premium_until)
 * @return array{ok:bool,error:string,portrait_id:int}
 */
function sf_pu_upload(PDO $db, array $player, array $file): array
{
    $fail = static fn(string $m): array => ['ok' => false, 'error' => $m, 'portrait_id' => 0];
    sf_pu_ensure_schema($db);
    sf_premium_ensure_schema($db);

    $playerId = (int) ($player['ID'] ?? 0);
    if ($playerId <= 0) {
        return $fail('Not logged in.');
    }
    /* ── KAPI: yalnız premium (kullanıcı kararı 2026-07-21) ── */
    if (!sf_premium_is_active($player)) {
        return $fail('Custom portraits are a premium feature.');
    }
    if ((int) ($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
        return $fail('Upload failed.');
    }

    /* ── Kota + rate-limit ── */
    $mine = sf_pu_list($db, $playerId);
    if (count($mine) >= sf_pu_quota()) {
        return $fail('Upload limit reached (' . sf_pu_quota() . '). Delete one first.');
    }
    if (sf_pu_recent_count($db, $playerId) >= sf_pu_per_hour()) {
        return $fail('Too many uploads. Try again later.');
    }

    /* ── Doğrula + temizle ── */
    $s = sf_pu_sanitize((string) ($file['tmp_name'] ?? ''), (int) ($file['size'] ?? 0));
    if (!$s['ok']) {
        return $fail($s['error']);
    }

    $id = sf_pu_new_id($db);
    if ($id <= 0) {
        return $fail('Could not allocate a portrait slot.');
    }

    /* ── Diske yaz: client asset klasörü (uzantısız) + shop küçük resmi ── */
    $written = [];
    foreach (sf_pu_asset_dirs() as $dir) {
        if (!is_dir($dir)) continue;
        $p = $dir . 'special' . $id;                    // UZANTISIZ — client böyle okuyor
        if (@file_put_contents($p, $s['png']) !== false) $written[] = $p;
    }
    if (!$written) {
        return $fail('Portrait directory is not writable.');
    }
    $shop = sf_pu_shop_dir();
    if (is_dir($shop)) {
        @file_put_contents($shop . 'special' . $id . '.png', $s['png']);
    }

    /* ── Kayıt: kime ait + shop sahipliği (mevcut "Use" akışı çalışsın) ── */
    try {
        $db->prepare('INSERT INTO uploaded_portraits (player_id, portrait_path, portrait_id)
            VALUES (:p, :path, :i)')->execute([
            ':p' => $playerId, ':path' => 'special' . $id, ':i' => $id,
        ]);
        $db->prepare('INSERT IGNORE INTO shop_player_portraits (player_id, portrait_id, bought_at)
            VALUES (:p, :i, :t)')->execute([
            ':p' => $playerId, ':i' => $id, ':t' => time(),
        ]);
    } catch (Throwable $e) {
        foreach ($written as $p) @unlink($p);
        @unlink($shop . 'special' . $id . '.png');
        return $fail('Could not save the portrait.');
    }

    return ['ok' => true, 'error' => '', 'portrait_id' => $id];
}

/**
 * Kendi yüklediği portreyi siler. BAŞKASININKİNE dokunamaz (player_id şartı).
 * @return array{ok:bool,error:string}
 */
function sf_pu_delete(PDO $db, array $player, int $portraitId): array
{
    sf_pu_ensure_schema($db);
    $playerId = (int) ($player['ID'] ?? 0);
    if ($playerId <= 0 || $portraitId <= 0) {
        return ['ok' => false, 'error' => 'Invalid request.'];
    }

    $st = $db->prepare('SELECT id FROM uploaded_portraits WHERE player_id = :p AND portrait_id = :i');
    $st->execute([':p' => $playerId, ':i' => $portraitId]);
    if (!$st->fetchColumn()) {
        return ['ok' => false, 'error' => 'Portrait not found.'];   // başkasınınkini silemez
    }

    foreach (sf_pu_asset_dirs() as $dir) {
        @unlink($dir . 'special' . $portraitId);
    }
    @unlink(sf_pu_shop_dir() . 'special' . $portraitId . '.png');

    try {
        $db->prepare('DELETE FROM uploaded_portraits WHERE player_id = :p AND portrait_id = :i')
           ->execute([':p' => $playerId, ':i' => $portraitId]);
        $db->prepare('DELETE FROM shop_player_portraits WHERE player_id = :p AND portrait_id = :i')
           ->execute([':p' => $playerId, ':i' => $portraitId]);
        // Aktif portresiyse varsayılana dön
        $db->prepare('UPDATE players SET portrait = 0, renew = 1 WHERE ID = :p AND portrait = :i')
           ->execute([':p' => $playerId, ':i' => $portraitId]);
    } catch (Throwable $e) {
        return ['ok' => false, 'error' => 'Could not delete the portrait.'];
    }
    return ['ok' => true, 'error' => ''];
}
