<?php
/**
 * sf/admin.php — ADMİN PANELİ ÇEKİRDEĞİ (Faz 10 · N-2)
 *
 * Yetkilendirme · CSRF · denetim kaydı · sayfa kaydı. Panel sayfaları
 * `menu/sections/admin/*.php` altında; hepsi buradaki yardımcıları kullanır.
 *
 * ═══ YETKİ MODELİ — referanstan BİLEREK AYRILIYOR ═══
 * `sfgame2026/sf/serveradmin/` ayrı bir admin girişi kullanıyor:
 * `$AdminLogin`/`$AdminPassword` + `sessionAcp` çerezi. Bunu ALMIYORUZ, çünkü:
 * (⚠️ O iki ayar `settings.php`'de `'d'`/`'d'` olarak duruyordu; hiçbir yerde
 *  okunmadığı kanıtlandıktan sonra 2026-07-28'de SİLİNDİ — bkz. D-118.)
 *   · Ayrı giriş = ayrı parola = ayrı saldırı yüzeyi ve ayrı sızma noktası.
 *   · ROADMAP N-2 açıkça: *"Ayrı admin login YOK: `players` rolü Admin ise
 *     oyun ekranının sağında Admin butonu belirir."*
 *   · Oyuncu oturumu (`ssid`) zaten var ve doğrulanmış; ikinci bir kimlik
 *     katmanı hem gereksiz hem risk.
 * ⇒ TEK ölçüt: **`players.perm >= SF_ADMIN_PERM`**.
 *
 * ⚠️ LOCALHOST İSTİSNASI YOK — TAMAMEN KALDIRILDI (kullanıcı kararı 2026-07-27):
 *    *"Localhost'ta olsam da bu olay tamamen veritabanına bağlı olacak."*
 *    Önceden yerel istekler otomatik yetkili sayılıyordu. Bu, aynı makinedeki
 *    başka bir siteye ya da yanlış yapılandırılmış bir vekile tam yetki
 *    verebilirdi; üstelik geliştirmede "bende çalışıyor" yanılsaması üretip
 *    gerçek yetki hatalarını gizlerdi.
 *    ⇒ Tek gerçek kaynak `players.perm`. İlk admin CLI ile işaretlenir:
 *      `php scratchpad/_grant_admin.php <ad|ID>`
 *
 * ★ BU FONKSİYON TEK KAYNAKTIR. `menu_is_admin()`, `hvadmin`, `rwadmin` ve
 *   panelin tamamı buraya delege eder — "admin kimdir?" sorusunun tek bir
 *   tanımı olsun diye. (Önce üç ayrı kopya vardı ve üçü de farklı davranıyordu.)
 */

declare(strict_types=1);

require_once __DIR__ . '/trace.php'; // sf_log_game_event — motor kendi bağımlılığını taşır
require_once __DIR__ . '/misc.php';  // Misc::getRegistrationIp (vekil-farkında)

/**
 * Denetim kaydına yazılacak IP.  (D-125)
 *
 * ⚠️ HAM `REMOTE_ADDR` OKUNMAZ: Cloudflare proxy'si arkasında o değer CF kenar
 *    sunucusunun IP'sidir. Denetim kaydının tamamı tek bir CF IP'siyle dolar →
 *    "bu işlemi kim yaptı, nereden bağlandı" sorusu CEVAPSIZ kalır, yani
 *    denetim kaydı asıl işini yapamaz.
 */
function sf_admin_ip(): string
{
    return Misc::getRegistrationIp();
}

/** Panel için gereken en düşük `players.perm` değeri. */
const SF_ADMIN_PERM = 1;

/* ═══════════════════════════════ YETKİ ═══════════════════════════════ */

/**
 * Bu oyuncu paneli görebilir mi?
 *
 * @param array|null $player `players` satırı (menu/shop oturumundan gelir)
 */
function sf_admin_is(?array $player): bool
{
    // TEK ölçüt: veritabanındaki yetki. IP'ye, ortama, hiçbir şeye bakılmaz.
    return is_array($player) && (int) ($player['perm'] ?? 0) >= SF_ADMIN_PERM;
}

/**
 * Yetkisizse ekrana "erişim yok" basıp `false` döner (sayfa `return` etmeli).
 * Sebep loglanır — panele yetkisiz erişim denemesi görünmez kalmamalı.
 */
function sf_admin_guard(?array $player, string $where = ''): bool
{
    if (sf_admin_is($player)) {
        return true;
    }
    sf_log_game_event('admin.denied', [
        'player' => (int) ($player['ID'] ?? 0),
        'where'  => $where,
        'ip'     => sf_admin_ip(),
    ]);
    echo '<h1>Admin</h1><div class="panel"><div class="empty">Access denied.</div></div>';
    return false;
}

/* ═══════════════════════════════ CSRF ═══════════════════════════════ */

/**
 * Oturum çerezinden türetilen jeton. Ayrı bir oturum deposu kurmaya gerek yok:
 * `ssid` zaten kimliği kanıtlıyor, `passSalt` sunucuda kalıyor.
 * Kapsam (`$scope`) sayfa başına farklı jeton üretir — bir sayfadan alınan
 * jeton başka sayfada iş görmez.
 */
function sf_admin_csrf(string $scope = 'admin'): string
{
    return substr(hash('sha256',
        (string) ($_COOKIE['ssid'] ?? '') . '|' . $scope . '|' . (string) ($GLOBALS['passSalt'] ?? '')
    ), 0, 32);
}

function sf_admin_csrf_ok(string $scope = 'admin'): bool
{
    return hash_equals(sf_admin_csrf($scope), (string) ($_POST['t'] ?? ''));
}

/* ═══════════════════════════ DENETİM KAYDI ═══════════════════════════ */

/**
 * Panelden yapılan HER değişiklik buraya yazılır.
 *
 * ★ NEDEN AYRI TABLO: `sf_log_game_event` dosyaya yazıyor ve dosya döndürülüp
 *   siliniyor. Yetkili işlemleri kalıcı olmalı — "bu oyuncuya kim, ne zaman,
 *   ne kadar mantar verdi?" sorusunun cevabı aylar sonra da durmalı.
 *   Aynı zamanda yetki kötüye kullanımının tek kanıtı budur.
 */
function sf_admin_audit_schema(PDO $db): void
{
    static $done = false;
    if ($done) { return; }
    $done = true;
    try {
        $db->exec(
            "CREATE TABLE IF NOT EXISTS admin_audit (
                id INT AUTO_INCREMENT PRIMARY KEY,
                admin_id INT NOT NULL,
                admin_name VARCHAR(26) NOT NULL DEFAULT '',
                action VARCHAR(64) NOT NULL,
                target_id INT NOT NULL DEFAULT 0,
                detail TEXT NULL,
                ip VARCHAR(45) NULL,
                created_at BIGINT NOT NULL DEFAULT 0,
                KEY idx_admin (admin_id),
                KEY idx_action (action),
                KEY idx_created (created_at)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"
        );
    } catch (Throwable $e) {
        sf_log_game_event('admin.audit_schema_error', ['message' => $e->getMessage()]);
    }
}

function sf_admin_audit(PDO $db, array $admin, string $action, int $targetId = 0, array $detail = []): void
{
    try {
        sf_admin_audit_schema($db);
        $db->prepare(
            'INSERT INTO admin_audit (admin_id, admin_name, action, target_id, detail, ip, created_at)
             VALUES (:a,:an,:ac,:t,:d,:ip,:now)'
        )->execute([
            ':a'   => (int) ($admin['ID'] ?? 0),
            ':an'  => (string) ($admin['name'] ?? ''),
            ':ac'  => $action,
            ':t'   => $targetId,
            ':d'   => $detail ? json_encode($detail, JSON_UNESCAPED_UNICODE) : null,
            ':ip'  => sf_admin_ip(),
            ':now' => time(),
        ]);
    } catch (Throwable $e) {
        // Denetim yazılamazsa işlem yine de sürer; ama iz bırak.
        sf_log_game_event('admin.audit_failed', ['action' => $action, 'message' => $e->getMessage()]);
    }
}

/* ═══════════════════════════ SAYFA KAYDI ═══════════════════════════ */

/**
 * Panel sayfaları. Anahtar = `?s=admin&p=<anahtar>` ve dosya adı.
 * ⚠️ Bu liste AYNI ZAMANDA whitelist'tir — `include` yalnız buradan geçer,
 *    yani serbest girdiyle dosya yüklenemez (LFI koruması).
 */
function sf_admin_pages(): array
{
    return [
        'home'      => ['label' => 'Dashboard',  'icon' => 'sf_icon-taverne.png'],
        // Duyuru paylasimi (liste md.3). Overview + Events sayfalarina yazar.
        'announcements' => ['label' => 'Announcements', 'icon' => 'scrapbook.png'],
		'players'   => ['label' => 'Players',    'icon' => 'norank.png'],
        // Mystic Level (2026-12, eski God Mayhem): seviye ayarı, ücretsiz reset, sıralama.
        'mystic'    => ['label' => 'Mystic Level', 'icon' => 'mystic/mysticb_22.png'],
		'anticheat' => ['label' => 'Anti-Cheat', 'icon' => 'scrapbook.png'],
        'tickets'   => ['label' => 'Tickets',    'icon' => 'barkeeper_portrait.png'],
        'giftcards' => ['label' => 'Gift Cards', 'icon' => 'gift_premium.png'],
        // Itemshop "Cash Coupon" kodlari (w2-w11.png). Motor: sf/coupon.php
        'coupons'   => ['label' => 'Coupons',   'icon' => 'gift_premium_open.png'],
        // Giveaway olusturma/cekilis (liste md.22). Motor: sf/giveaway.php
        'giveaways' => ['label' => 'Giveaways', 'icon' => 'gift_premium_open.png'],
        'events'    => ['label' => 'Events',     'icon' => 'sf_icon-gluecksrad.png'],
        'liveops'   => ['label' => 'Live Ops',   'icon' => 'events/event_icon_luckyday.png'],
        'autoplayers' => ['label' => 'World Activity', 'icon' => 'norank.png'],
        'masspm'    => ['label' => 'Messages',   'icon' => 'scrapbook.png'],
        'shop'      => ['label' => 'Shop',       'icon' => 'mush.png'],
        'server'    => ['label' => 'Server',     'icon' => 'itm17_3_1.png'],
        // 2026-12: every game rule, shop price and Mystic value in one place (sf/live_settings.php).
        'gamesettings' => ['label' => 'Game Settings', 'icon' => 'itm17_3_1.png'],
        'guildcamp' => ['label' => 'Guild Camp', 'icon' => 'sf_icon-taverne.png'],
        'sets'      => ['label' => 'Legendary Sets', 'icon' => 'gem_legendary.png'],
        'chests'    => ['label' => 'Chests',     'icon' => 'ChestsOpenDaily.png'],
        'trade'     => ['label' => 'Marketplace', 'icon' => 'gold.png'],
        'territory' => ['label' => 'Territory War', 'icon' => 'sf_icon-taverne.png'],
        'worldboss' => ['label' => 'World Boss', 'icon' => 'events/event_icon_luckyday.png'],
        'auction'   => ['label' => 'Auction House', 'icon' => 'gold.png'],
        'bank'      => ['label' => 'Bank', 'icon' => 'gold.png'],
        // ⛔ `database` (SQL konsolu) 2026-07-28'de KALDIRILDI — kullanıcı kararı, D-121.
        //    Yedek indirme uçlarıyla aynı gerekçe: panelde SINIRSIZ yazma kaldıracı
        //    bulunmaması, onu korumaya çalışmaktan güvenlidir. Yedi kaza önleyicisi
        //    ve 31 senaryoluk testi vardı; yine de oturumu ele geçiren biri için
        //    tek adımda her şeye erişim demekti. SQL işi veritabanı aracıyla yapılır.
        //    ⚠️ Buraya TEKRAR EKLENMEYECEK. Dosya: scratchpad/_removed_backup_endpoints/
        'audit'     => ['label' => 'Audit Log',  'icon' => 'scrapbook.png'],
    ];
}

function sf_admin_resolve_page(string $raw): string
{
    return array_key_exists($raw, sf_admin_pages()) ? $raw : 'home';
}

/* ═════════════════════════════ YARDIMCILAR ═════════════════════════════ */

/* Sunucu ayarları `sf_settings` tablosunda (settings.php'ye DOKUNULMAZ):
   dosya düzenlemek/PHP yeniden başlatmak gerekmez, değişiklik anında etkili.
   ⚠️ Kolon adları `skey`/`svalue` — `key`/`value` MySQL'de ayrılmış sözcük.
   Zaten `sfSettingGet/Set` var (hvadmin kullanıyor); burada yalnız panelin
   ihtiyaç duyduğu ince sarmalayıcı tutuluyor. */
function sf_admin_setting(PDO $db, string $key, ?string $default = null): ?string
{
    try {
        $st = $db->prepare('SELECT svalue FROM sf_settings WHERE skey = :k LIMIT 1');
        $st->execute([':k' => $key]);
        $v = $st->fetchColumn();
        return $v === false ? $default : (string) $v;
    } catch (Throwable $e) {
        return $default;
    }
}

function sf_admin_setting_set(PDO $db, string $key, string $value): bool
{
    try {
        $db->prepare(
            'INSERT INTO sf_settings (skey, svalue, updated_at) VALUES (:k,:v,:t)
             ON DUPLICATE KEY UPDATE svalue = VALUES(svalue), updated_at = VALUES(updated_at)'
        )->execute([':k' => $key, ':v' => $value, ':t' => time()]);
        return true;
    } catch (Throwable $e) {
        sf_log_game_event('admin.setting_write_failed', ['key' => $key, 'message' => $e->getMessage()]);
        return false;
    }
}

/** Oyuncuyu ID veya isimle bulur (kısmi isim de kabul). */
function sf_admin_find_players(PDO $db, string $q, int $limit = 40): array
{
    $q = trim($q);
    if ($q === '') { return []; }
    try {
        if (ctype_digit($q)) {
            $st = $db->prepare('SELECT * FROM players WHERE ID = :id LIMIT 1');
            $st->execute([':id' => (int) $q]);
        } else {
            $st = $db->prepare('SELECT * FROM players WHERE name LIKE :n ORDER BY lvl DESC LIMIT ' . max(1, min(200, $limit)));
            $st->execute([':n' => '%' . $q . '%']);
        }
        return $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
    } catch (Throwable $e) {
        return [];
    }
}

/** Panelde gösterilen sayı biçimi. */
function sf_admin_n(int|float $n): string
{
    return number_format((float) $n, 0, '.', ',');
}

/**
 * Panel para/sayaç alanı: EKRAN biriminde girilen değeri DB birimine çevirir,
 * taşmadan sınırlar ve yeni DB değerini döndürür.
 *
 * ★ NEDEN AYRI (SAF) FONKSİYON: mantık üç ayrı tuzak taşıyor (ölçek çevirisi,
 *   göreli/mutlak ayrımı, iki ayrı taşma noktası). `players.php` içinde satır arası
 *   dururken test edilemiyordu; buraya alınınca harness ile sürülebiliyor.
 *   Fonksiyon PDO/oturum bilmiyor — bilerek: tek işi aritmetik.
 *
 * ⚠️ İKİ TAŞMA NOKTASI VAR, İKİSİ DE ÇARPMA/TOPLAMADAN **ÖNCE** ELENİYOR:
 *   1. `$units * $scale` — admin yeterince büyük bir sayı yazarsa çarpım 64-bit'i
 *      aşıp NEGATİFE döner; sonradan `max($min, …)` onu 0 sanır, yani "çok altın
 *      ver" komutu bakiyeyi SIFIRLAR. Önce ekran biriminde sınırlanıyor.
 *   2. `$old + $delta` — ikisi de sınır içindeyken bile toplamı aşabilir.
 *      Toplamadan önce "sınırı aşacak mı" diye sınanıyor; taşmış bir sayıyı
 *      sonradan sınırlamak imkânsızdır.
 *
 * @param int    $old   mevcut DB değeri
 * @param string $raw   admin girişi: `N` mutlak · `+N`/`-N` göreli (EKRAN birimi)
 * @param int    $min   DB birimi alt sınır
 * @param int    $max   DB birimi üst sınır
 * @param int    $scale 1 ekran birimi = kaç DB birimi (gold→silver için 100)
 * @return int|null     yeni DB değeri; giriş biçimi geçersizse null
 */
function sf_admin_scaled_value(int $old, string $raw, int $min, int $max, int $scale = 1): ?int
{
    $raw = trim($raw);
    if ($raw === '' || !preg_match('/^[+-]?\d+$/', $raw)) {
        return null;
    }
    $scale = max(1, $scale);

    // (1) ÇARPMA TAŞMASI: önce ekran biriminde sınırla.
    $capUnits = intdiv($max, $scale);
    $units = max(-$capUnits, min($capUnits, (int) $raw));
    $delta = $units * $scale;

    if ($raw[0] === '+' || $raw[0] === '-') {
        // (2) TOPLAMA TAŞMASI: toplamadan önce sına.
        if ($delta > 0)     { $new = ($old > $max - $delta) ? $max : $old + $delta; }
        elseif ($delta < 0) { $new = ($old < $min - $delta) ? $min : $old + $delta; }
        else                { $new = $old; }
    } else {
        $new = $delta;
    }
    return max($min, min($max, $new));
}

/**
 * Saniyeyi okunur süreye çevirir ("2d 5h", "14m").
 *
 * ★ NEDEN `menu_duration()` KULLANILMIYOR: o fonksiyon `menu/config.php`'de tanımlı.
 *   Panel sayfaları menünün içinde yaşadığı için ÇOĞU ZAMAN yüklü olur — ama
 *   "çoğu zaman" bir bağımlılık için yeterli değil: sayfayı kabuk dışında render
 *   eden her araç (sondalar, harness'lar) `Call to undefined function` ile patlıyordu.
 *   Panelin kendi yardımcısı olması bu bağı tamamen koparır.
 */
function sf_admin_ago(int $seconds): string
{
    $s = max(0, $seconds);
    if ($s < 60)    { return $s . 's'; }
    if ($s < 3600)  { return intdiv($s, 60) . 'm'; }
    if ($s < 86400) {
        $h = intdiv($s, 3600); $m = intdiv($s % 3600, 60);
        return $h . 'h' . ($m > 0 ? ' ' . $m . 'm' : '');
    }
    $d = intdiv($s, 86400); $h = intdiv($s % 86400, 3600);
    return $d . 'd' . ($h > 0 ? ' ' . $h . 'h' : '');
}
