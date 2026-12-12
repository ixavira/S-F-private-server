<?php
/**
 * sf/captcha.php — KENDİ ÜRETTİĞİMİZ CAPTCHA (Faz 10 · N1c)
 *
 * Amaç (x.txt md.2): spam ve **veritabanı şişirme** saldırılarını üç yerde durdurmak —
 * kripto ödeme adımı · Rewarble kod gönderimi · oyun-içi destek talebi.
 *
 * ═══ NEDEN BÖYLE YAZILDI ═══
 *
 * · **Dış servis YOK (D-18).** reCAPTCHA/hCaptcha bir CDN'e ve Google'a bağımlılık
 *   demek; bu proje self-contained olmak zorunda (CDN erişilemeyince tüm arayüzün
 *   çöktüğü daha önce yaşandı). Görsel burada, GD ile üretilir.
 *
 * · **PHP oturumu YOK.** Bu kod tabanında `session_start()` HİÇ kullanılmıyor;
 *   kimlik `ssid` çerezi + DB üzerinden yürüyor. Captcha için oturum açmak
 *   mimariye yabancı bir durum katmanı eklerdi ⇒ meydan okumalar DB'de tutulur.
 *
 * · **TTF font dosyası YOK.** FreeType var ama projede font dosyası yok ve
 *   `C:\Windows\Fonts`'a bağlanmak TAŞINABİLİR DEĞİL (oyun Linux hosting'e
 *   çıkacak — ROADMAP N-2). Bu yüzden harfler GD'nin GÖMÜLÜ bitmap fontundan
 *   çizilip **büyütülür ve tek tek döndürülür**; hiçbir dosyaya bağımlılık yok.
 *
 * · **Karışan karakterler elendi.** 0/O, 1/I/l, 5/S, 2/Z, 8/B okunamıyor ve
 *   captcha'yı oyuncuya işkenceye çevirir → alfabe bilerek dar tutuldu.
 *
 * · **FAIL CLOSED.** Doğrulama sırasında herhangi bir hata olursa `false` döner.
 *   Aksi halde DB hatası captcha'yı sessizce devre dışı bırakırdı.
 *
 * ⚠️ ERİŞİLEBİLİRLİK: Görsel captcha ekran okuyucu kullanan oyuncular için
 *    engeldir. Bu yüzden zorluk düşük tutuldu (kısa, yüksek kontrast, ambigü
 *    karakter yok) ve `aria-label` ile ne yapılacağı yazılı olarak veriliyor.
 *    Sesli alternatif ileride eklenebilir (ROADMAP N1c notu).
 */

declare(strict_types=1);

require_once __DIR__ . '/trace.php'; // sf_log_game_event — motor kendi bağımlılığını taşır

/* ═════════════════════════════ AYARLAR ═════════════════════════════ */

function sf_captcha_config(): array
{
    return [
        'enabled'      => (bool) ($GLOBALS['captcha_enabled'] ?? true),
        'length'       => max(4, min(8, (int) ($GLOBALS['captcha_length'] ?? 5))),
        'ttl'          => max(60, (int) ($GLOBALS['captcha_ttl_sec'] ?? 600)),   // 10 dk
        'max_attempts' => max(1, (int) ($GLOBALS['captcha_max_attempts'] ?? 3)),
        'width'        => 200,
        'height'       => 62,
        // Karışan karakterler ELENDİ: 0 O 1 I L 5 S 2 Z 8 B
        'alphabet'     => 'ACDEFGHJKMNPQRTUVWXY34679',
    ];
}

/** Captcha bu noktada isteniyor mu? (yer bazlı kapatma için) */
function sf_captcha_required(string $scope): bool
{
    $cfg = sf_captcha_config();
    if (!$cfg['enabled']) {
        return false;
    }
    // Yer bazlı kapatma: $captcha_scopes = ['ticket' => false] gibi.
    $scopes = (array) ($GLOBALS['captcha_scopes'] ?? []);
    return !array_key_exists($scope, $scopes) || (bool) $scopes[$scope];
}

/* ═══════════════════════════════ ŞEMA ═══════════════════════════════ */

function sf_captcha_ensure_schema(PDO $db): void
{
    try {
        $db->exec(
            "CREATE TABLE IF NOT EXISTS captcha_challenges (
                token CHAR(32) NOT NULL PRIMARY KEY,
                answer_hash CHAR(64) NOT NULL,
                scope VARCHAR(32) NOT NULL DEFAULT '',
                attempts INT NOT NULL DEFAULT 0,
                issue_ip VARCHAR(45) NULL,
                created_at BIGINT NOT NULL DEFAULT 0,
                used_at BIGINT NOT NULL DEFAULT 0,
                KEY idx_created (created_at)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"
        );
    } catch (Throwable $e) {
        sf_log_game_event('captcha.schema_error', ['message' => $e->getMessage()]);
    }
}

/** Süresi geçmiş meydan okumaları siler (tablo sonsuza kadar büyümesin). */
function sf_captcha_gc(PDO $db): void
{
    try {
        $cfg = sf_captcha_config();
        // Kullanılmış veya süresi dolmuş kayıtlar; biraz pay bırakılır.
        $db->prepare('DELETE FROM captcha_challenges WHERE created_at < :cut')
           ->execute([':cut' => time() - ($cfg['ttl'] * 2)]);
    } catch (Throwable $e) {
        // temizlik başarısız olsa da akış bozulmaz
    }
}

/* ═══════════════════════════ MEYDAN OKUMA ═══════════════════════════ */

/** Cevabı sakla-ve-karşılaştır biçimine çevirir (büyük harf, salt'lı hash). */
function sf_captcha_hash(string $answer): string
{
    return hash('sha256', strtoupper(trim($answer)) . '|captcha|' . (string) ($GLOBALS['passSalt'] ?? 'sf'));
}

/**
 * Yeni meydan okuma üretir ve jetonunu döner.
 *
 * ⚠️ Cevap DB'de HASH'li tutulur: veritabanı sızsa bile yayında olan
 *    captcha'ların cevapları okunamaz.
 */
function sf_captcha_issue(PDO $db, string $scope, string $ip = ''): string
{
    $cfg = sf_captcha_config();
    sf_captcha_ensure_schema($db);

    // Her ~20 üretimde bir temizlik (her seferinde DELETE atmaya gerek yok).
    if (random_int(1, 20) === 1) {
        sf_captcha_gc($db);
    }

    $alpha = $cfg['alphabet'];
    $max   = strlen($alpha) - 1;
    $code  = '';
    for ($i = 0; $i < $cfg['length']; $i++) {
        $code .= $alpha[random_int(0, $max)];
    }

    $token = bin2hex(random_bytes(16)); // 32 hex karakter
    try {
        $db->prepare(
            'INSERT INTO captcha_challenges (token, answer_hash, scope, issue_ip, created_at)
             VALUES (:t,:h,:s,:ip,:now)'
        )->execute([
            ':t'   => $token,
            ':h'   => sf_captcha_hash($code),
            ':s'   => $scope,
            ':ip'  => $ip !== '' ? $ip : null,
            ':now' => time(),
        ]);
    } catch (Throwable $e) {
        sf_log_game_event('captcha.issue_failed', ['message' => $e->getMessage()]);
        return '';
    }

    // Görseli çizebilmek için kod istek boyunca hatırlanır (DB'ye açık yazılmaz).
    $GLOBALS['__captcha_codes'][$token] = $code;
    return $token;
}

/**
 * Cevabı doğrular ve meydan okumayı TÜKETİR.
 *
 * Kurallar:
 *  · tek kullanımlık (`used_at`) — doğru cevap tekrar oynatılamaz
 *  · süre sınırı (`ttl`)
 *  · deneme sınırı — yanlış cevapla kaba kuvvet denenemez
 *  · `scope` eşleşmeli — destek formu için alınan captcha ödeme formunda geçmez
 *
 * @return bool Hatada DAİMA false (fail closed).
 */
function sf_captcha_verify(PDO $db, string $token, string $answer, string $scope): bool
{
    if (!sf_captcha_required($scope)) {
        return true; // bu noktada captcha kapalı
    }
    if ($token === '' || $answer === '' || !preg_match('/^[a-f0-9]{32}$/', $token)) {
        return false;
    }

    $cfg = sf_captcha_config();

    try {
        sf_captcha_ensure_schema($db);
        $db->beginTransaction();

        $st = $db->prepare('SELECT * FROM captcha_challenges WHERE token = :t FOR UPDATE');
        $st->execute([':t' => $token]);
        $row = $st->fetch(PDO::FETCH_ASSOC);

        if (!$row) {
            $db->rollBack();
            return false;
        }

        $now     = time();
        $expired = ($now - (int) $row['created_at']) > $cfg['ttl'];
        $used    = (int) $row['used_at'] > 0;
        $burned  = (int) $row['attempts'] >= $cfg['max_attempts'];
        $scopeOk = (string) $row['scope'] === $scope;

        if ($used || $expired || $burned || !$scopeOk) {
            // Tükenmiş/geçersiz kayıt: temizle ki tekrar denenmesin.
            $db->prepare('DELETE FROM captcha_challenges WHERE token = :t')->execute([':t' => $token]);
            $db->commit();
            return false;
        }

        $ok = hash_equals((string) $row['answer_hash'], sf_captcha_hash($answer));

        if ($ok) {
            // Doğru → TÜKET (tekrar oynatılamaz).
            $db->prepare('UPDATE captcha_challenges SET used_at = :n WHERE token = :t')
               ->execute([':n' => $now, ':t' => $token]);
        } else {
            $db->prepare('UPDATE captcha_challenges SET attempts = attempts + 1 WHERE token = :t')
               ->execute([':t' => $token]);
        }

        $db->commit();
        return $ok;
    } catch (Throwable $e) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
        sf_log_game_event('captcha.verify_error', ['message' => $e->getMessage()]);
        return false; // ★ FAIL CLOSED
    }
}

/* ═══════════════════════════════ GÖRSEL ═══════════════════════════════ */

/**
 * Jetona ait görseli PNG olarak basar (`/captcha.php` uç noktası çağırır).
 *
 * Kod DB'de HASH'li olduğu için geri okunamaz ⇒ görsel, kodun üretildiği
 * İSTEK içinde çizilir. Sayfa formu basarken `sf_captcha_field()` görseli
 * `data:` URI olarak gömer; ayrı bir HTTP isteği YOKTUR.
 * Bunun yan faydası: görsel önbelleğe düşmez, referer sızmaz, tek istek.
 */
function sf_captcha_png(string $code): string
{
    $cfg = sf_captcha_config();
    $w   = $cfg['width'];
    $h   = $cfg['height'];

    $img = imagecreatetruecolor($w, $h);
    imageantialias($img, true);

    // Oyunun koyu temasına uyan zemin
    $bg   = imagecolorallocate($img, 8, 26, 33);
    $fg   = imagecolorallocate($img, 240, 214, 138);   // altın (yüksek kontrast)
    $dim  = imagecolorallocate($img, 40, 80, 95);
    imagefilledrectangle($img, 0, 0, $w, $h, $bg);

    // Arka plan gürültüsü — OCR'ı zorlaştırır, insanı zorlamaz
    for ($i = 0; $i < 6; $i++) {
        imageline($img, random_int(0, $w), random_int(0, $h), random_int(0, $w), random_int(0, $h), $dim);
    }
    for ($i = 0; $i < 260; $i++) {
        imagesetpixel($img, random_int(0, $w - 1), random_int(0, $h - 1), $dim);
    }

    /* Harfler: GÖMÜLÜ bitmap font (font dosyası bağımlılığı YOK) küçük bir
       karoya çizilir → büyütülür → döndürülür → ana görsele yapıştırılır. */
    $len   = strlen($code);
    $slotW = (int) floor(($w - 20) / max(1, $len));

    for ($i = 0; $i < $len; $i++) {
        $tile = imagecreatetruecolor(10, 16);
        $tbg  = imagecolorallocate($tile, 8, 26, 33);
        $tfg  = imagecolorallocate($tile, 240, 214, 138);
        imagefilledrectangle($tile, 0, 0, 10, 16, $tbg);
        imagestring($tile, 5, 1, 0, $code[$i], $tfg);

        $scale = random_int(28, 36) / 10;
        $bw    = (int) (10 * $scale);
        $bh    = (int) (16 * $scale);
        $big   = imagecreatetruecolor($bw, $bh);
        imagefilledrectangle($big, 0, 0, $bw, $bh, $tbg);
        imagecopyresampled($big, $tile, 0, 0, 0, 0, $bw, $bh, 10, 16);
        imagedestroy($tile);

        $rot = imagerotate($big, random_int(-26, 26), $tbg);
        imagedestroy($big);

        // Döndürmede oluşan zemin rengi saydam sayılır → karolar üst üste binmez
        imagecolortransparent($rot, imagecolorexact($rot, 8, 26, 33));

        $x = 10 + $i * $slotW + random_int(-3, 3);
        $y = (int) (($h - imagesy($rot)) / 2) + random_int(-4, 4);
        imagecopy($img, $rot, $x, $y, 0, 0, imagesx($rot), imagesy($rot));
        imagedestroy($rot);
    }

    // Üstten geçen dalga — karakter kesme (segmentation) saldırısını zorlaştırır
    $wave = imagecolorallocate($img, 200, 170, 90);
    $off  = random_int(0, 100);
    for ($x = 0; $x < $w; $x++) {
        $y = (int) ($h / 2 + sin(($x + $off) / 18) * 9);
        imagesetpixel($img, $x, $y, $wave);
        imagesetpixel($img, $x, $y + 1, $wave);
    }

    imagerectangle($img, 0, 0, $w - 1, $h - 1, $dim);

    ob_start();
    imagepng($img);
    $png = (string) ob_get_clean();
    imagedestroy($img);

    return $png;
}

/* ═══════════════════════════ FORM PARÇASI ═══════════════════════════ */

/**
 * Forma gömülecek HTML'i döner: gizli jeton + görsel + cevap alanı.
 * Sayfaların tek yapması gereken bunu çağırmak; doğrulama `sf_captcha_verify()`.
 *
 * ⚠️ Görsel `data:` URI olarak GÖMÜLÜR — ayrı bir uç nokta/HTTP isteği yok.
 *    Sebep: cevap DB'de hash'li; görseli sonradan çizebilmek için cevabı açık
 *    saklamak gerekirdi. Gömerek hem bunu hem de önbellek/referer sorunlarını
 *    tamamen ortadan kaldırıyoruz.
 */
function sf_captcha_field(PDO $db, string $scope, string $ip = ''): string
{
    if (!sf_captcha_required($scope)) {
        return '';
    }

    $token = sf_captcha_issue($db, $scope, $ip);
    $code  = (string) ($GLOBALS['__captcha_codes'][$token] ?? '');
    if ($token === '' || $code === '') {
        return ''; // üretilemedi → form captcha'sız çıkar, doğrulama yine de FAIL CLOSED
    }

    $png = base64_encode(sf_captcha_png($code));
    $e   = static fn(string $s): string => htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
    $len = sf_captcha_config()['length'];

    return '<div class="sfcap">'
        . '<input type="hidden" name="captcha_token" value="' . $e($token) . '">'
        . '<label for="sfcap_' . $e(substr($token, 0, 8)) . '">Type the ' . (int) $len . ' characters you see</label>'
        . '<div class="sfcap-row">'
        . '<img src="data:image/png;base64,' . $png . '" width="' . (int) sf_captcha_config()['width'] . '"'
        . ' height="' . (int) sf_captcha_config()['height'] . '" alt="Security check image">'
        . '<input id="sfcap_' . $e(substr($token, 0, 8)) . '" type="text" name="captcha_answer" required'
        . ' autocomplete="off" spellcheck="false" maxlength="' . (int) $len . '"'
        . ' aria-label="Type the ' . (int) $len . ' characters shown in the image"'
        . ' placeholder="' . str_repeat('•', (int) $len) . '">'
        . '</div></div>';
}

/** Formlara gömülecek ortak stil (her sayfa kendi <style>'ına ekler). */
function sf_captcha_css(): string
{
    return <<<'CSS'
.sfcap{margin:12px 0}
.sfcap label{display:block;font-size:11px;color:#8bb3c4;text-transform:uppercase;
  letter-spacing:.5px;margin-bottom:5px}
.sfcap-row{display:flex;gap:10px;align-items:center;flex-wrap:wrap}
.sfcap img{border:1px solid rgba(232,196,106,.35);border-radius:5px;display:block;flex:0 0 auto}
.sfcap input[type=text]{flex:1 1 120px;min-width:110px;padding:9px;font-size:15px;
  font-family:Consolas,monospace;letter-spacing:3px;text-transform:uppercase}
CSS;
}
