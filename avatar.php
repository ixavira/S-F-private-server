<?php
/**
 * avatar.php — özel (oyuncu yüklemesi) portre SERVİSİ.
 *
 * ⚠️ ŞU AN YALNIZ OKUMA/SERVİS. Yükleme buraya EKLENMEYECEK — yükleme
 *    oturum doğrulaması gerektirir ve web shop tarafında yapılacak.
 *    (Referans kaynakta yükleme buradaydı ve oturumu `$_COOKIE['usid']`'den
 *     okuyordu → herkes başkasının avatarını değiştirebiliyordu.)
 *
 * NEDEN VAR: Unity client, `playerSave` içindeki portre alanı NEGATİF geldiğinde
 * (bkz. sf/account.php `$ret[26] = portrait * -1`) portreyi asset paketinden değil
 * HTTP üzerinden ister. Referans sunucuda çağıran tek şey client'tı.
 *
 * İstek biçimi: avatar.php?image=<önek><specialN.png>
 *   Önek client tarafından eklenen sabit uzunlukta bir hash olabilir; bu yüzden
 *   dosya adı basename + regex ile ayrıştırılır, ASLA yola doğrudan konmaz.
 */
declare(strict_types=1);

ini_set('display_errors', '0');

/**
 * Portrelerin diskteki kökleri — İLK BULUNAN kazanır.
 *
 *   shop/img/special/  → ASIL KAYNAK. Hem 184 yerleşik portre PNG'si hem oyuncu
 *                        yüklemeleri burada (sf/portrait_upload.php buraya yazıyor).
 *   000.../portraits(2)/ → referans kaynaktan gelen eski düzen; varsa yedek olarak
 *                        okunur, yoksa sorun değil.
 */
function sf_avatar_dirs(): array
{
    $root = __DIR__ . DIRECTORY_SEPARATOR;
    $legacy = $root . '000000000000000000000000000' . DIRECTORY_SEPARATOR;
    return [
        $root . 'shop' . DIRECTORY_SEPARATOR . 'img' . DIRECTORY_SEPARATOR . 'special' . DIRECTORY_SEPARATOR,
        $legacy . 'portraits' . DIRECTORY_SEPARATOR,
        $legacy . 'portraits2' . DIRECTORY_SEPARATOR,
    ];
}

/**
 * Kullanıcı girdisinden SADECE tam sayı portre kimliği çıkarır.
 * Dosya adı bu tam sayıdan yeniden kurulur → path traversal imkânsız.
 */
function sf_avatar_id_from_request(string $raw): int
{
    if (preg_match('/special(-?\d{1,12})(?:\.png)?$/i', $raw, $m)) {
        return abs((int) $m[1]);
    }
    if (preg_match('/(-?\d{1,12})$/', $raw, $m)) {
        return abs((int) $m[1]);
    }
    return 0;
}

/** Kimlikten dosya yolu — girdi asla birleştirilmez, yalnız (int) kullanılır. */
function sf_avatar_path(int $id): ?string
{
    if ($id <= 0) {
        return null;
    }
    foreach (sf_avatar_dirs() as $dir) {
        $p = $dir . 'special' . $id . '.png';
        if (is_file($p)) {
            return $p;
        }
    }
    return null;
}

function sf_avatar_send(string $path): void
{
    header('Content-Type: image/png');
    header('X-Content-Type-Options: nosniff');
    header('Cache-Control: public, max-age=3600');
    $size = @filesize($path);
    if ($size !== false) {
        header('Content-Length: ' . $size);
    }
    readfile($path);
    exit;
}

function sf_avatar_404(): void
{
    header('HTTP/1.1 404 Not Found');
    header('Content-Type: image/png');
    exit;
}

$image = isset($_GET['image']) ? trim((string) $_GET['image']) : '';
if ($image === '') {
    sf_avatar_404();
}

$path = sf_avatar_path(sf_avatar_id_from_request($image));
if ($path === null) {
    sf_avatar_404();
}

sf_avatar_send($path);
