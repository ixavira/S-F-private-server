<?php
/**
 * sf/rewarble.php — REWARBLE HEDİYE KARTI ÖDEMESİ (Faz 10 · N1b)
 *
 * Akış (x.txt md.2 / GENERAL.md):
 *   1. Oyuncu bayilerden (Eneba, G2A, Kinguin…) Rewarble kodu satın alır.
 *   2. Web mağazada paketi seçip kodu girer  → `sf_rw_submit()`  → kayıt **pending**.
 *   3. Yetkili kodu HARİCİ sistemde doğrular → `sf_rw_approve()` → mantar **atomik** yüklenir.
 *
 * ★ TASARIM KARARLARI (ve nedenleri)
 *
 * · **Katalog TEK KAYNAK.** Paketler `sf/shop_catalog.json`'dan okunur — kripto ödemesiyle
 *   AYNI katalog. İki ayrı fiyat listesi tutmak D-15'te bire bir yaşandı: kod 99 keserken
 *   ekran 69 yazıyordu. Burada aynısı "1.99€ kod 1000 mantar vermeli ama 5000 verdi"
 *   olurdu ⇒ tek dosya, tek gerçek.
 *
 * · **Tutar GÖNDERİM anında dondurulur** (`mush` kolonu). Katalog sonradan değişirse
 *   oyuncuya söz verilen miktar değişmez; yetkili de onaylarken ne vereceğini görür.
 *
 * · **Kod tekilliği hash üzerinden.** `code_hash` UNIQUE ⇒ aynı kod ikinci kez
 *   gönderilemez (aynı oyuncu da olsa, başkası da olsa). Hash'lenmesinin sebebi:
 *   normalleştirilmiş biçim üzerinden karşılaştırma (boşluk/tire/harf farkı sömürülemesin).
 *   Kodun KENDİSİ de saklanır — yetkilinin doğrulaması için şart.
 *
 * · **Kod GİZLİ veridir.** Hediye kartı kodu = paradır. Bu yüzden: oyun log'una ASLA tam
 *   kod yazılmaz (yalnız maskeli), oyuncu yalnız KENDİ gönderimlerini görür, listelerde
 *   maskeli gösterilir, tam kod yalnız yetkili ekranında açılır.
 *
 * · **Onay atomik ve idempotent.** `UPDATE … WHERE status='pending'` + `rowCount()` kilidi
 *   işlemin İÇİNDE ⇒ çift tıklama/iki yetkili aynı anda onaylarsa mantar İKİ KEZ verilmez.
 *   Bu, `sf_pay_grant_order()` ile aynı kalıptır.
 *
 * · **DB şişirme koruması.** Oyuncu başına aynı anda en fazla `max_pending` bekleyen
 *   gönderim + gönderimler arası bekleme süresi. (N1c captcha bunun üstüne gelecek.)
 */

declare(strict_types=1);

require_once __DIR__ . '/shoplocal.php'; // sf_local_shop_packages() — katalog tek kaynak
/* Siparişe bağlı içerik teslimi (premium aboneliği hediye kartıyla almak).
   ⚠️ Ters yön YOK: `sf/payment.php` bilerek rewarble.php'yi require etmiyor
      (orada yalnız bir bayrak gerekiyor) → döngü oluşmaz.
   ⚠️ `function_exists` kontrolüne bırakılmadı: dosya yüklenmezse oyuncu
      hediye kartını harcar, premium'u ALMAZ. */
require_once __DIR__ . '/payment.php';   // sf_pay_get_order · sf_pay_deliver_content
/**
 * ⚠️ `sf_log_game_event()` bağımlılığı BURADA yüklenir, çağıranda değil.
 *    Sebep (render testinde yakalandı): `payment/*.php` uçları trace.php'yi kendileri
 *    require ediyor, ama `shop/index.php` ve `menu/index.php` ETMİYOR. Motor bunu
 *    çağırana bırakırsa, oyuncu mağazadan kod gönderdiği anda
 *    "Call to undefined function sf_log_game_event()" ile **500** alırdı.
 *    Motor kendi bağımlılığını taşır ⇒ hangi bağlamdan çağrılırsa çağrılsın çalışır.
 *    (trace.php tüm tanımlarını `function_exists` ile korur → tekrar yükleme zararsız.)
 */
require_once __DIR__ . '/trace.php';
/* Submission notifications must also work from payment/pay.php and the
   standalone Webshop page, neither of which loads menu/config.php. Keep the
   dependency here so the pending row and its operator alert are one flow. */
if (!function_exists('sf_discord_notify')) {
    require_once __DIR__ . '/discord.php';
}

/* ═════════════════════════════ AYARLAR ═════════════════════════════ */

function sf_rw_config(): array
{
    return [
        'enabled'      => (bool) ($GLOBALS['rewarble_enabled'] ?? true),
        // Oyuncu başına aynı anda bekleyen gönderim sayısı (DB şişirme koruması)
        'max_pending'  => (int) ($GLOBALS['rewarble_max_pending'] ?? 3),
        // İki gönderim arası en az bekleme (saniye)
        'cooldown'     => (int) ($GLOBALS['rewarble_cooldown_sec'] ?? 60),
        'code_min_len' => 8,
        'code_max_len' => 64,
    ];
}

/**
 * Rewarble kodu satılan bayiler — ekrandaki logo matrisi bundan üretilir.
 * Kaynak: x.txt md.2 / .claude/GENERAL.md · logolar `fixes/logo/*.webp`.
 *
 * ⚠️ `url` alanları x.txt'de GEÇEN alan adlarıdır. Yeni bayi eklerken logoyu
 *    `shop/img/rewarble/` altına koy ve buraya bir satır ekle — başka yer yok.
 */
function sf_rw_vendors(): array
{
    return [
        ['id' => 'skine',           'name' => 'Skine',            'logo' => 'skine.webp',           'url' => 'https://skine.com/'],
        ['id' => 'eneba',           'name' => 'Eneba',            'logo' => 'eneba.webp',           'url' => 'https://www.eneba.com/'],
        ['id' => 'g2a',             'name' => 'G2A',              'logo' => 'g2a.webp',             'url' => 'https://www.g2a.com/'],
        ['id' => 'kinguin',         'name' => 'Kinguin',          'logo' => 'kinguin.webp',         'url' => 'https://www.kinguin.net/'],
        ['id' => 'seagm',           'name' => 'SEAGM',            'logo' => 'seagm.webp',           'url' => 'https://www.seagm.com/'],
        ['id' => 'offgamers',       'name' => 'OffGamers',        'logo' => 'offgamers.webp',       'url' => 'https://www.offgamers.com/'],
        ['id' => 'vidaplayer',      'name' => 'VidaPlayer',       'logo' => 'vidaplayer.webp',      'url' => 'https://www.vidaplayer.com/'],
        ['id' => 'driffle',         'name' => 'Driffle',          'logo' => 'driffle.webp',         'url' => 'https://driffle.com/'],
        ['id' => 'gamecardsdirect', 'name' => 'GameCardsDirect',  'logo' => 'gamecardsdirect.webp', 'url' => 'https://www.gamecardsdirect.com/'],
        ['id' => 'tokenstore',      'name' => 'TokenStore',       'logo' => 'tokenstore.webp',      'url' => 'https://tokenstore.io/'],
        ['id' => 'k4g',             'name' => 'K4G',              'logo' => 'k4g-1.webp',           'url' => 'https://k4g.com/'],
        ['id' => 'gamingty',        'name' => 'Gamingty',         'logo' => 'gamingty.webp',        'url' => 'https://gamingty.com/'],
        ['id' => 'gifq',            'name' => 'GifQ',             'logo' => 'gifq.webp',            'url' => 'https://gifq.com/'],
        ['id' => 'gueez',           'name' => 'Gueez',            'logo' => 'gueez.webp',           'url' => 'https://gueez.com/'],
        ['id' => 'becharge',        'name' => 'BeCharge',         'logo' => 'becharge.webp',        'url' => 'https://becharge.be/'],
        // ── Kripto ile ödeyip Rewarble kodu alınabilen iki kaynak (x.txt md.2) ──
        ['id' => 'coingate',        'name' => 'CoinGate',         'logo' => 'coingate.webp',        'url' => 'https://coingate.com/gift-cards'],
        // ⚠️ Logo dosyası `rewarzio.webp` ADINDA ama KRYPTOMATE'in logosudur
        //    (kullanıcı teyidi 2026-07-27). Dosya adına bakıp "rewarzio.com" diye
        //    ayrı bir bayi uydurmak YANLIŞTI — oyuncuyu yanlış siteye götürürdü.
        //    Sayı da bunu doğruluyor: 15 bayi + coingate + kryptomate = 17 logo.
        //    Dosya adı KASTEN değiştirilmedi (logo klasörü kaynakla birebir kalsın).
        ['id' => 'kryptomate',      'name' => 'Kryptomate',       'logo' => 'rewarzio.webp',        'url' => 'https://kryptomate.com/search?q=rewarble'],
    ];
}

/**
 * Logosu olmayan, yalnız metin bağlantısı olarak sunulacak kaynaklar.
 * Şu an BOŞ: 17 kaynağın 17'sinin de logosu var.
 */
function sf_rw_extra_links(): array
{
    return [];
}

/**
 * Rewarble ile alınabilen paketler — **itemshop kataloğunun ta kendisi**.
 *
 * @return array<string,array{identifier:string,label:string,mush:int,fiat:float,currency:string}>
 */
function sf_rw_packages(): array
{
    $out = [];
    foreach (sf_local_shop_packages() as $p) {
        if (!is_array($p) || empty($p['active'])) {
            continue;
        }
        $id  = (string) ($p['identifier'] ?? '');
        $cur = strtoupper((string) ($p['price']['currency'] ?? ''));
        $amt = (int) ($p['price']['amount'] ?? 0);
        if ($id === '' || $amt <= 0 || !in_array($cur, ['EUR', 'USD', 'GBP', 'CHF', 'TRY'], true)) {
            continue; // gerçek-para paketi değil
        }

        // Mantar toplamı: content[].amount + bonus (kripto akışıyla AYNI hesap)
        $mush = 0;
        foreach ((array) ($p['content'] ?? $p['contents'] ?? []) as $c) {
            $type = strtolower((string) ($c['type'] ?? ''));
            if (in_array($type, ['coins', 'mushroom', 'mushrooms'], true)) {
                $mush += max(0, (int) ($c['amount'] ?? 0)) + max(0, (int) ($c['bonus'] ?? 0));
            }
        }
        if ($mush <= 0) {
            continue; // mantar vermeyen paket bu akışta anlamsız
        }

        $fiat = round($amt / 100, 2);
        $out[$id] = [
            'identifier' => $id,
            'label'      => number_format($mush) . ' Mushrooms',
            'mush'       => $mush,
            'fiat'       => $fiat,
            'currency'   => $cur,
        ];
    }
    return $out;
}

/* ═══════════════════════════════ ŞEMA ═══════════════════════════════ */

function sf_rw_ensure_schema(PDO $db): void
{
    try {
        $db->exec(
            "CREATE TABLE IF NOT EXISTS rewarble_codes (
                id INT AUTO_INCREMENT PRIMARY KEY,
                player_id INT NOT NULL,
                code VARCHAR(191) NOT NULL,
                code_hash CHAR(64) NOT NULL,
                article_identifier VARCHAR(191) NOT NULL,
                mush INT NOT NULL DEFAULT 0,
                fiat_amount DECIMAL(12,2) NOT NULL DEFAULT 0,
                fiat_currency VARCHAR(8) NOT NULL DEFAULT 'EUR',
                status VARCHAR(16) NOT NULL DEFAULT 'pending',
                submit_ip VARCHAR(45) NULL,
                admin_note VARCHAR(255) NOT NULL DEFAULT '',
                reviewed_by INT NOT NULL DEFAULT 0,
                created_at BIGINT NOT NULL DEFAULT 0,
                reviewed_at BIGINT NOT NULL DEFAULT 0,
                order_id INT NOT NULL DEFAULT 0,
                UNIQUE KEY uniq_code_hash (code_hash),
                KEY idx_player (player_id),
                KEY idx_status (status),
                KEY idx_order (order_id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"
        );
        // Eski kurulum için (tablo zaten varsa) — hata verirse kolon zaten vardır.
        try { $db->exec('ALTER TABLE rewarble_codes ADD COLUMN order_id INT NOT NULL DEFAULT 0'); } catch (Throwable $e) {}
        try { $db->exec('ALTER TABLE rewarble_codes ADD INDEX idx_order (order_id)'); } catch (Throwable $e) {}
    } catch (Throwable $e) {
        sf_log_game_event('rewarble.schema_error', ['message' => $e->getMessage()]);
    }
}

/* ═══════════════════════════ YARDIMCILAR ═══════════════════════════ */

/**
 * Kodu karşılaştırma için normalleştirir: büyük harf, yalnız harf+rakam.
 * Neden: "abcd-1234", "ABCD 1234" ve "abcd1234" AYNI koddur; normalleştirmezsek
 * aynı kod üç kez gönderilip üç kez onaylanabilirdi.
 */
function sf_rw_normalize_code(string $code): string
{
    return strtoupper((string) preg_replace('/[^A-Za-z0-9]/', '', $code));
}

function sf_rw_hash_code(string $code): string
{
    // Salt'lı: DB sızarsa kodlar kaba kuvvetle geri üretilemesin.
    return hash('sha256', sf_rw_normalize_code($code) . '|' . (string) ($GLOBALS['passSalt'] ?? 'sf'));
}

/** Log ve listeler için maskeli gösterim: `ABCD…4321` (kod = paradır, açık yazılmaz). */
function sf_rw_mask_code(string $code): string
{
    $n = sf_rw_normalize_code($code);
    $len = strlen($n);
    if ($len <= 8) {
        return str_repeat('•', max(0, $len - 2)) . substr($n, -2);
    }
    return substr($n, 0, 4) . '…' . substr($n, -4);
}

/* ═════════════════════════════ GÖNDERİM ═════════════════════════════ */

/**
 * Oyuncu kod gönderir → `pending` kaydı.
 *
 * @return array{ok:bool, error?:string, message?:string, id?:int}
 */
/**
 * @param int|null $mushOverride Ödeme penceresinden gelindiğinde SİPARİŞİN dondurduğu
 *   mantar miktarı. Neden gerekli: ekran "You receive N Mushrooms" derken siparişin
 *   `content_json`'ını okur; teslim ise katalogdan okusaydı, sipariş açıldıktan sonra
 *   katalog düzenlenirse **gösterilen ile verilen farklı olurdu** (D-15'in aynısı).
 *   Sipariş = oyuncuya verilmiş söz ⇒ o kazanır. Sipariş yoksa (mağaza sayfası)
 *   katalog tek kaynaktır.
 */
function sf_rw_submit(PDO $db, int $playerId, string $code, string $articleId, string $ip = '', int $orderId = 0, ?int $mushOverride = null): array
{
    $cfg = sf_rw_config();
    if (!$cfg['enabled']) {
        return ['ok' => false, 'error' => 'disabled', 'message' => 'Rewarble payment is currently unavailable.'];
    }

    /* Public source-files siparisinin oyun hesabi yoktur (`player_id = 0`).
       Bu tek istisna yalniz HMAC-korumali odeme ekraninin bagladigi, teslim
       edilmemis ve gercekten source_files icerigi tasiyan siparis icin acilir. */
    $externalSourceOrder = null;
    if ($playerId <= 0 && $orderId > 0) {
        $candidate = sf_pay_get_order($db, $orderId);
        if (is_array($candidate)
            && (int) ($candidate['player_id'] ?? -1) === 0
            && (int) ($candidate['granted_at'] ?? 0) === 0
            && (string) ($candidate['article_identifier'] ?? '') === $articleId
            && sf_pay_order_is_source_files($candidate)) {
            $externalSourceOrder = $candidate;
        }
    }
    if ($playerId <= 0 && $externalSourceOrder === null) {
        return ['ok' => false, 'error' => 'no_player', 'message' => 'Please log in again.'];
    }

    $norm = sf_rw_normalize_code($code);
    if (strlen($norm) < $cfg['code_min_len'] || strlen($norm) > $cfg['code_max_len']) {
        return ['ok' => false, 'error' => 'bad_code',
                'message' => 'That does not look like a valid Rewarble code.'];
    }

    $packages = sf_rw_packages();
    $pkg = $packages[$articleId] ?? null;

    /* ★ MANTAR PAKETİ OLMAYAN SİPARİŞLER (premium abonelik) — liste md.21.
       `sf_rw_packages()` yalnız MANTAR veren katalog paketlerini döner; premium
       orada yok ve eskiden burası 'bad_package' ile kapanıyordu. Yani ödeme
       ekranındaki hediye kartı karosu premium için ÇIKMAZ SOKAKTI.

       ⚠️ Katalog yerine SİPARİŞ kaynak alınıyor ve sipariş DOĞRULANIYOR:
          aynı oyuncuya ait olmalı, henüz teslim edilmemiş olmalı ve makale
          kimliği eşleşmeli. Aksi hâlde biri başkasının siparişine kod
          gönderebilirdi.
       ⚠️ `mush = 0`: premium siparişi mantar vermez. Asıl içerik onay anında
          siparişin `content_json`'ından teslim edilir (`sf_rw_approve`). */
    if ($pkg === null) {
        $ord = $externalSourceOrder ?? ($orderId > 0 ? sf_pay_get_order($db, $orderId) : null);
        if ($ord === null
            || (int) $ord['player_id'] !== $playerId
            || (int) $ord['granted_at'] > 0
            || (string) $ord['article_identifier'] !== $articleId) {
            return ['ok' => false, 'error' => 'bad_package', 'message' => 'Please choose a package.'];
        }
        $pkg = [
            'identifier' => $articleId,
            'mush'       => 0,
            'fiat'       => (float) $ord['fiat_amount'],
            'currency'   => (string) $ord['fiat_currency'],
        ];
    } elseif ($mushOverride !== null && $mushOverride > 0) {
        // Sipariş bir miktar dondurmuşsa O geçerlidir (bkz. yukarıdaki @param notu).
        $pkg['mush'] = $mushOverride;
    }

    sf_rw_ensure_schema($db);

    try {
        $now = time();

        // Dış kaynak-alıcılarda bütün siparişler player_id=0 taşır; birbirini
        // bloke etmemeleri için sınır/cooldown oyuncu yerine siparişe uygulanır.
        $limitColumn = $externalSourceOrder !== null ? 'order_id' : 'player_id';
        $limitValue = $externalSourceOrder !== null ? $orderId : $playerId;
        $q = $db->prepare("SELECT COUNT(*) FROM rewarble_codes WHERE {$limitColumn} = :v AND status = 'pending'");
        $q->execute([':v' => $limitValue]);
        if ((int) $q->fetchColumn() >= $cfg['max_pending']) {
            return ['ok' => false, 'error' => 'too_many_pending',
                    'message' => 'You already have ' . $cfg['max_pending'] . ' codes waiting for review. Please wait until they are processed.'];
        }

        // Bekleme süresi
        $q = $db->prepare("SELECT MAX(created_at) FROM rewarble_codes WHERE {$limitColumn} = :v");
        $q->execute([':v' => $limitValue]);
        $last = (int) $q->fetchColumn();
        if ($last > 0 && $now - $last < $cfg['cooldown']) {
            return ['ok' => false, 'error' => 'cooldown',
                    'message' => 'Please wait ' . ($cfg['cooldown'] - ($now - $last)) . ' seconds before submitting another code.'];
        }

        $st = $db->prepare(
            'INSERT INTO rewarble_codes
             (player_id, code, code_hash, article_identifier, mush, fiat_amount, fiat_currency,
              status, submit_ip, created_at, order_id)
             VALUES (:pid,:code,:hash,:aid,:mush,:fiat,:cur,:st,:ip,:now,:oid)'
        );
        $st->execute([
            ':pid'  => $playerId,
            ':code' => $code,          // yetkilinin doğrulaması için ham kod
            ':hash' => sf_rw_hash_code($code),
            ':aid'  => $pkg['identifier'],
            ':mush' => $pkg['mush'],   // ★ tutar GÖNDERİM anında dondurulur
            ':fiat' => $pkg['fiat'],
            ':cur'  => $pkg['currency'],
            ':st'   => 'pending',
            ':ip'   => $ip !== '' ? $ip : null,
            ':now'  => $now,
            // Ödeme penceresinden gelindiyse siparişe bağlanır → o ekran
            // durumu izleyebilsin (onaylanınca "tamamlandı"ya dönsün).
            ':oid'  => max(0, $orderId),
        ]);

        $id = (int) $db->lastInsertId();
        // ⚠️ Log'a TAM KOD yazılmaz — hediye kartı kodu paradır.
        sf_log_game_event('rewarble.submitted', [
            'id'      => $id,
            'player'  => $playerId,
            'package' => $pkg['identifier'],
            'mush'    => $pkg['mush'],
            'code'    => sf_rw_mask_code($code),
        ]);

        /* Notify at PAYMENT SUBMISSION time, not after manual approval. The
           operator needs to see the pending payment in order to review it.
           Gift-card code, e-mail and IP are deliberately excluded. */
        if (function_exists('sf_discord_notify')) {
            $playerName = '';
            if ($externalSourceOrder === null) {
                try {
                    $nameQuery = $db->prepare('SELECT name FROM players WHERE ID = :p');
                    $nameQuery->execute([':p' => $playerId]);
                    $playerName = (string) $nameQuery->fetchColumn();
                } catch (Throwable $e) { /* notification remains best-effort */ }
            }
            sf_discord_notify('giftcard', 'Yeni hediye karti odemesi', [
                'Talep'   => '#' . $id,
                'Oyuncu'  => $externalSourceOrder !== null ? 'Source files buyer'
                    : ($playerName !== '' ? $playerName : ('#' . $playerId)),
                'Paket'   => (string) $pkg['identifier'],
                'Tutar'   => number_format((float) $pkg['fiat'], 2) . ' ' . (string) $pkg['currency'],
                'Mantar'  => (int) $pkg['mush'] > 0 ? number_format((int) $pkg['mush']) : null,
                'Durum'   => 'Onay bekliyor',
            ], 0xF1C40F);
        }

        return ['ok' => true, 'id' => $id,
                /* ⚠️ Metin PAKETE göre: premium siparişinde mantar VERİLMEZ
                   (`mush = 0`), "mantarların eklenecek" demek yalan olurdu. */
                'message' => 'Code received. An administrator will verify it and your '
                    . ((int) $pkg['mush'] > 0 ? 'mushrooms' : 'purchase')
                    . ' will be added — usually within a few hours.'];
    } catch (PDOException $e) {
        // UNIQUE(code_hash) ihlali = kod daha önce gönderilmiş
        if ((string) $e->getCode() === '23000') {
            return ['ok' => false, 'error' => 'duplicate',
                    'message' => 'This code has already been submitted. If it was not you, please open a support ticket.'];
        }
        sf_log_game_event('rewarble.submit_failed', ['player' => $playerId, 'message' => $e->getMessage()]);
        return ['ok' => false, 'error' => 'server_error', 'message' => 'Something went wrong. Please try again.'];
    } catch (Throwable $e) {
        sf_log_game_event('rewarble.submit_failed', ['player' => $playerId, 'message' => $e->getMessage()]);
        return ['ok' => false, 'error' => 'server_error', 'message' => 'Something went wrong. Please try again.'];
    }
}

/* ══════════════════════════ YETKİLİ İŞLEMLERİ ══════════════════════════ */

/**
 * Kodu onaylar ve mantarı **atomik** yükler.
 *
 * Idempotent: `UPDATE … WHERE status='pending'` işlemin İÇİNDE kilit görevi görür.
 * İki yetkili aynı anda onaylasa bile `rowCount()` yalnız birinde 1 döner ⇒
 * mantar İKİ KEZ verilemez.
 *
 * @return array{ok:bool, error?:string, message?:string}
 */
/**
 * @param int $bonusMush Pakete EK olarak verilecek mantar (liste md.24).
 *   Neden var: Rewarble kartlari SABIT degerlerde satiliyor, oyuncunun alabildigi
 *   kart cogu zaman paketten pahali. Fark oyuncuda kalmasin diye ekstra mantar
 *   veriliyor — bu, oyun-ici itemshop bilgi kutusunda oyuncuya SOZ VERILEN sey
 *   (`index.php`). Once bu alan yoktu ve fark ancak elle DB duzenleyerek
 *   verilebiliyordu; yani soz veriliyor ama izi kalmiyordu. Artik denetim
 *   kaydina da giriyor.
 */
function sf_rw_approve(PDO $db, int $id, int $adminId, string $note = '', int $bonusMush = 0): array
{
    sf_rw_ensure_schema($db);
	$acExternal = null;

    try {
		// Account serialization must be acquired before the order row lock. Peeking
		// is safe: the authoritative pending check still happens FOR UPDATE below.
		$peek = $db->prepare('SELECT player_id, order_id FROM rewarble_codes WHERE id = :id');
		$peek->execute([':id' => $id]);
		$peekRow = $peek->fetch(PDO::FETCH_ASSOC);
		if (!$peekRow) {
			return ['ok' => false, 'error' => 'not_found', 'message' => 'Submission not found.'];
		}
		$peekPlayerId = (int) $peekRow['player_id'];
		$sourceOrder = null;
		if ($peekPlayerId <= 0 && (int) $peekRow['order_id'] > 0) {
			$candidate = sf_pay_get_order($db, (int) $peekRow['order_id']);
			if (is_array($candidate) && (int) ($candidate['player_id'] ?? -1) === 0
				&& sf_pay_order_is_source_files($candidate)) {
				$sourceOrder = $candidate;
			}
		}
		if ($peekPlayerId <= 0 && $sourceOrder === null) {
			return ['ok' => false, 'error' => 'not_found', 'message' => 'Submission not found.'];
		}
		if ($peekPlayerId > 0) {
			$acExternal = sf_ac_external_begin($db, $peekPlayerId, 'webshop.giftcard_grant', ['submission_id' => $id, 'admin_id' => $adminId]);
		}
        $db->beginTransaction();

        $st = $db->prepare('SELECT * FROM rewarble_codes WHERE id = :id FOR UPDATE');
        $st->execute([':id' => $id]);
        $row = $st->fetch(PDO::FETCH_ASSOC);

        if (!$row) {
            $db->rollBack();
			sf_ac_external_finish($db, $acExternal, 'skipped');
            return ['ok' => false, 'error' => 'not_found', 'message' => 'Submission not found.'];
        }
        if ((string) $row['status'] !== 'pending') {
            $db->rollBack();
			sf_ac_external_finish($db, $acExternal, 'skipped');
            return ['ok' => false, 'error' => 'not_pending',
                    'message' => 'Already ' . (string) $row['status'] . '.'];
        }

        // ★ Durum değişimi ÖNCE ve KOŞULLU — ikinci bir onay buradan geçemez.
        $upd = $db->prepare(
            "UPDATE rewarble_codes
                SET status = 'approved', reviewed_by = :by, reviewed_at = :at, admin_note = :note
              WHERE id = :id AND status = 'pending'"
        );
        $upd->execute([':by' => $adminId, ':at' => time(), ':note' => mb_substr($note, 0, 255), ':id' => $id]);

        if ($upd->rowCount() !== 1) {
            $db->rollBack();
			sf_ac_external_finish($db, $acExternal, 'rejected');
            return ['ok' => false, 'error' => 'race', 'message' => 'Already processed by someone else.'];
        }

        // Paket tutari SABIT (gonderim aninda donduruldu) + yetkilinin ekledigi fark.
        // Ust sinir: pakete gore makul kalsin diye 10 kat — yanlislikla fazladan
        // bir sifir yazmak sunucu ekonomisini tek tikla bozardi.
        $base  = max(0, (int) $row['mush']);
        $bonus = max(0, min($bonusMush, $base > 0 ? $base * 10 : 1000000));
        $mush  = $base + $bonus;
        if ($mush > 0) {
            $g = $db->prepare('UPDATE players SET mush = mush + :m WHERE ID = :id');
            $g->execute([':m' => $mush, ':id' => (int) $row['player_id']]);
            if ($g->rowCount() !== 1) {
                // Oyuncu silinmiş/yok → onayı geri al, kayıt pending kalsın
                $db->rollBack();
				sf_ac_external_finish($db, $acExternal, 'failed');
                return ['ok' => false, 'error' => 'no_player', 'message' => 'Player account not found.'];
            }
        }

        /* ★ SİPARİŞE BAĞLI MANTAR-DIŞI İÇERİK (premium abonelik) — liste md.21.
           ⛔ ÖNCEDEN YOKTU: bu fonksiyon yalnız `rewarble_codes.mush` veriyordu.
              Hediye kartıyla premium alan oyuncu parasını öder, premium ALMAZDI.

           ⚠️ `skipMush = true`: mantar YUKARIDA dondurulmuş tutardan zaten
              verildi; siparişin içeriğinden tekrar verilirse ÇİFT ÖDEME olur.
           ⚠️ Sipariş `granted` işaretleniyor ki kripto tarafı (`sf_pay_check_order`)
              aynı içeriği ikinci kez teslim etmeye kalkmasın.
           ⚠️ Teslim başarısız olsa bile onay geri alınmaz: mantar verilmiş
              durumda ve kod harcandı; hata log'a düşer, yetkili elle tamamlar. */
        $__oid = (int) ($row['order_id'] ?? 0);
        if ($__oid > 0 && function_exists('sf_pay_deliver_content')) {
            try {
                $__o = $db->prepare('SELECT player_id, article_identifier, content_json, granted_at FROM shop_orders WHERE id = :id FOR UPDATE');
                $__o->execute([':id' => $__oid]);
                $__ord = $__o->fetch(PDO::FETCH_ASSOC);
                if ($__ord && (int) $__ord['granted_at'] === 0) {
                    $__c = json_decode((string) $__ord['content_json'], true);
                    $__extra = sf_pay_deliver_content($db, (int) $row['player_id'], is_array($__c) ? $__c : [], true, $__oid);
                    $__source = sf_pay_order_is_source_files($__ord);
                    $db->prepare("UPDATE shop_orders SET status = 'granted', granted_at = :g,
                            fulfilment_status = CASE WHEN :f <> '' THEN :f ELSE fulfilment_status END
                          WHERE id = :id")
                       ->execute([':g' => time(), ':f' => $__source ? 'paid_contact_pending' : '', ':id' => $__oid]);
                    if ($__extra) {
                        sf_log_game_event('rewarble.order_content_granted',
                            ['id' => $id, 'order' => $__oid, 'granted' => implode(' + ', $__extra)]);
                    }
                }
            } catch (Throwable $__e) {
                sf_log_game_event('rewarble.order_content_failed',
                    ['id' => $id, 'order' => $__oid, 'message' => $__e->getMessage()]);
            }
        }

        $db->commit();
		sf_ac_external_finish($db, $acExternal, 'ok');

        sf_log_game_event('rewarble.approved', [
            'id'      => $id,
            'player'  => (int) $row['player_id'],
            'admin'   => $adminId,
            'mush'    => $mush,
            'base'    => $base,
            'bonus'   => $bonus,
            'package' => (string) $row['article_identifier'],
            'code'    => sf_rw_mask_code((string) $row['code']),
        ]);

        return ['ok' => true, 'bonus' => $bonus,
                'message' => $sourceOrder !== null
                    ? 'Source-files payment approved.'
                    : (number_format($mush) . ' mushrooms granted'
                        . ($bonus > 0 ? ' (' . number_format($base) . ' + ' . number_format($bonus) . ' extra)' : '') . '.')];
    } catch (Throwable $e) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
		sf_ac_external_finish($db, $acExternal, 'failed');
        sf_log_game_event('rewarble.approve_failed', ['id' => $id, 'message' => $e->getMessage()]);
        return ['ok' => false, 'error' => 'server_error', 'message' => 'Grant failed — nothing was changed.'];
    }
}

/** Kodu reddeder (mantar verilmez). Onaylanmış kayıt reddedilemez. */
function sf_rw_reject(PDO $db, int $id, int $adminId, string $note = ''): array
{
    sf_rw_ensure_schema($db);

    try {
        $upd = $db->prepare(
            "UPDATE rewarble_codes
                SET status = 'rejected', reviewed_by = :by, reviewed_at = :at, admin_note = :note
              WHERE id = :id AND status = 'pending'"
        );
        $upd->execute([':by' => $adminId, ':at' => time(), ':note' => mb_substr($note, 0, 255), ':id' => $id]);

        if ($upd->rowCount() !== 1) {
            return ['ok' => false, 'error' => 'not_pending', 'message' => 'Already processed.'];
        }

        sf_log_game_event('rewarble.rejected', ['id' => $id, 'admin' => $adminId, 'note' => $note]);
        return ['ok' => true, 'message' => 'Submission rejected.'];
    } catch (Throwable $e) {
        sf_log_game_event('rewarble.reject_failed', ['id' => $id, 'message' => $e->getMessage()]);
        return ['ok' => false, 'error' => 'server_error', 'message' => 'Could not reject.'];
    }
}

/* ═══════════════════════════════ LİSTELER ═══════════════════════════════ */

/** Yetkili kuyruğu. `$status = ''` → hepsi. Oyuncu adı da getirilir. */
function sf_rw_list(PDO $db, string $status = 'pending', int $limit = 100): array
{
    sf_rw_ensure_schema($db);
    try {
        $limit = max(1, min(500, $limit));
        $sql = 'SELECT r.*, p.name AS player_name
                  FROM rewarble_codes r
             LEFT JOIN players p ON p.ID = r.player_id';
        $args = [];
        if ($status !== '') {
            $sql .= ' WHERE r.status = :st';
            $args[':st'] = $status;
        }
        $sql .= ' ORDER BY r.id DESC LIMIT ' . $limit;

        $st = $db->prepare($sql);
        $st->execute($args);
        return $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
    } catch (Throwable $e) {
        return [];
    }
}

/** Oyuncunun KENDİ gönderimleri (başkasınınki asla görünmez). */
function sf_rw_list_for_player(PDO $db, int $playerId, int $limit = 20): array
{
    sf_rw_ensure_schema($db);
    try {
        $limit = max(1, min(100, $limit));
        $st = $db->prepare(
            'SELECT id, article_identifier, mush, fiat_amount, fiat_currency, status,
                    admin_note, created_at, reviewed_at, code
               FROM rewarble_codes
              WHERE player_id = :p
              ORDER BY id DESC LIMIT ' . $limit
        );
        $st->execute([':p' => $playerId]);
        return $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
    } catch (Throwable $e) {
        return [];
    }
}

/**
 * Bir ÖDEME SİPARİŞİNE bağlı gönderim (ödeme penceresinden gelen akış).
 * Ekran bununla "beklemede / onaylandı / reddedildi" durumunu izler.
 */
function sf_rw_get_for_order(PDO $db, int $orderId): ?array
{
    if ($orderId <= 0) {
        return null;
    }
    try {
        sf_rw_ensure_schema($db);
        $st = $db->prepare('SELECT * FROM rewarble_codes WHERE order_id = :o ORDER BY id DESC LIMIT 1');
        $st->execute([':o' => $orderId]);
        return $st->fetch(PDO::FETCH_ASSOC) ?: null;
    } catch (Throwable $e) {
        return null;
    }
}

/** Bekleyen gönderim sayısı — yetkili menüsündeki rozet için. */
function sf_rw_pending_count(PDO $db): int
{
    try {
        sf_rw_ensure_schema($db);
        return (int) $db->query("SELECT COUNT(*) FROM rewarble_codes WHERE status = 'pending'")->fetchColumn();
    } catch (Throwable $e) {
        return 0;
    }
}
