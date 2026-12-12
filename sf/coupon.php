<?php
/**
 * sf/coupon.php — KUPON (VOUCHER) ÇEKİRDEĞİ
 *
 * Kullanıcı isteği 2026-08-16: itemshop'taki **"Coupon einlösen / Cash Coupon"**
 * düğmesi çalışsın; admin panelden kupon üretilebilsin, oyuncu kodu girince ödül
 * alsın (w2–w11.png).
 *
 * ═══ İSTEMCİ MİMARİSİ — ÖLÇÜLDÜ, TAHMİN DEĞİL ═══
 * `UseVoucherCommand_DoExecute` (istemci wasm'ı) şunu yapıyor:
 *     WWWForm oluştur → 3 alan ekle → `CustomRequest.Send(...)`
 * Yani kupon **`req.php`'ye GİTMİYOR**; `config1.php` içindeki
 * `payment.extras.coupons.api` URL'ine ayrı bir **HTTP POST** atıyor.
 * Kanıt: `sf_anticheat_requests` içinde voucher/coupon/redeem adlı HİÇBİR act yok.
 * Yanıt METİN olarak dönüyor; `VoucherDialog_OnSuccess` onu `String.IndexOf` ile
 * ayrıştırıyor.
 *
 * ⚠️ Bu yüzden uç nokta `payment/coupon.php`'dir ve **oturum çerezine güvenemez**
 *    (istek oyun istemcisinden, tarayıcı oturumu olmadan gelir). Kimlik POST'taki
 *    oyuncu kimliğinden gelir ve `players` tablosuyla doğrulanır.
 *
 * ⚠️ ÖDÜL MOTORU BURADA DEĞİL: `sf/rewards.php`. Giveaway ve premium hediyeleriyle
 *    AYNI motor — para birimi kuralları (altın ×100, odun/taş gizli depodan,
 *    pet food her renkten) tek yerde. Kapasite kontrolü `sf_reward_check()`.
 *
 * ⚠️ İKİ AYRI SAYAÇ:
 *      · `max_uses`  — kuponun TOPLAM kullanım hakkı (biterse kimse kullanamaz)
 *      · `sf_coupon_claims` — HANGİ oyuncu kullandı (aynı oyuncu ikinci kez alamaz)
 *    İkisi de veritabanı kısıtıyla korunuyor, kodla değil: PRIMARY KEY (coupon_id,
 *    player_id) yarış durumunda ikinci kaydı reddeder.
 */

declare(strict_types=1);

require_once __DIR__ . '/rewards.php';

/**
 * ★ KUPONUN VEREBİLECEĞİ TÜRLER — ödül motorunun TAMAMI DEĞİL.
 *
 * Kullanıcı kararı 2026-08-16: *"Sadece istemcinin gerçekten ekrana getirdiği ve
 * kabul ettiği şeyleri coupona ekle, rastgele giveawaydaki gibi değil."*
 *
 * ⛔ `legendary_gem` ve `legendary_item` BİLEREK DIŞARIDA:
 *    · İkisi de **rastgele** eşya üretiyor (`Item::genItem`) — kuponun vaat ettiği
 *      şeyle aldığı şey tutmaz; referans panelde (w4.png) böyle bir alan yok.
 *    · Envanter yuvası tüketiyorlar; yer yoksa kupon yarım kalıyor.
 *    · Ayrıca web bağlamında ÇÖKÜYORLAR (bkz. `sf_reward_load_item` notu).
 *
 * Buradaki türlerin hepsi bir SAYACI artırıyor ve istemci bir sonraki
 * `playerSave` ile hepsini gösteriyor — w7/w8/w10/w11'de görülen mantar, altın,
 * kum saati, anahtar kartı bunlar.
 *
 * @return array<string,string> tür => ekran adı (ad `sf/rewards.php`'den gelir)
 */
function sf_coupon_types(): array
{
    $izinli = ['mush', 'gold', 'hourglass', 'luckycoin',
               'wood', 'stone', 'souls', 'metal', 'arcane', 'petfood'];
    $out = [];
    foreach (sf_reward_types() as $t => $label) {
        if (in_array($t, $izinli, true)) { $out[$t] = $label; }
    }
    return $out;
}

/** Kod uzunluğu — okunabilirlik ile tahmin edilemezlik arasında. */
const SF_COUPON_CODE_LEN = 12;

/** Karışan karakterler ÇIKARILDI (0/O, 1/I/l): kullanıcı kodu elle yazıyor. */
const SF_COUPON_ALPHABET = 'ABCDEFGHJKLMNPQRSTUVWXYZabcdefghijkmnpqrstuvwxyz23456789';

function sf_coupon_schema(PDO $db): void
{
    static $done = false;
    if ($done) { return; }
    $done = true;
    try {
        $db->exec("CREATE TABLE IF NOT EXISTS sf_coupons (
            id INT NOT NULL AUTO_INCREMENT,
            code VARCHAR(32) NOT NULL,
            reward_json TEXT NOT NULL,
            max_uses INT NOT NULL DEFAULT 1,
            used INT NOT NULL DEFAULT 0,
            expires_at BIGINT NOT NULL DEFAULT 0,
            note VARCHAR(160) NOT NULL DEFAULT '',
            created_by INT NOT NULL DEFAULT 0,
            created_at BIGINT NOT NULL DEFAULT 0,
            PRIMARY KEY (id),
            UNIQUE KEY code (code)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

        /* ⚠️ PRIMARY KEY (coupon_id, player_id): aynı oyuncu aynı kuponu iki kez
           kullanamaz. Kontrol koda DEĞİL veritabanına bırakıldı — eşzamanlı iki
           istek gelirse ikincisi kısıta takılır, yarış durumu oluşmaz. */
        $db->exec("CREATE TABLE IF NOT EXISTS sf_coupon_claims (
            coupon_id INT NOT NULL,
            player_id INT NOT NULL,
            claimed_at BIGINT NOT NULL DEFAULT 0,
            PRIMARY KEY (coupon_id, player_id),
            KEY player (player_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    } catch (Throwable $e) {
        if (function_exists('sf_log_game_event')) {
            sf_log_game_event('coupon.schema_error', ['message' => $e->getMessage()]);
        }
    }
}

/**
 * Ödül dizisini yalnız KUPONA İZİNLİ türlerle ve pozitif değerlerle süzer.
 * ⚠️ `sf_reward_types()` DEĞİL `sf_coupon_types()` — eski bir kuponda kalmış
 *    `legendary_*` değeri olsa bile burada elenir, sessizce verilmez.
 */
function sf_coupon_clean_reward(array $raw): array
{
    $out = [];
    foreach (sf_coupon_types() as $t => $_) {
        $n = (int) ($raw[$t] ?? 0);
        if ($n > 0) { $out[$t] = $n; }
    }
    return $out;
}

/**
 * Kodu normalleştirir.
 * ⚠️ Oyuncu kodu elle yazıyor: boşluk/tire temizlenir, BÜYÜK-küçük harf duyarlı
 *    kalır (alfabe hem büyük hem küçük içeriyor, aksi hâlde çakışma olurdu).
 */
function sf_coupon_normalize(string $code): string
{
    return preg_replace('~[^A-Za-z0-9]~', '', $code) ?? '';
}

function sf_coupon_generate_code(): string
{
    $a = SF_COUPON_ALPHABET;
    $max = strlen($a) - 1;
    $out = '';
    for ($i = 0; $i < SF_COUPON_CODE_LEN; $i++) {
        $out .= $a[random_int(0, $max)];
    }
    return $out;
}

function sf_coupon_get(PDO $db, string $code): ?array
{
    sf_coupon_schema($db);
    $code = sf_coupon_normalize($code);
    if ($code === '') { return null; }
    try {
        /* ⚠️ BINARY: MySQL varsayılan harmanlaması büyük/küçük harf duyarsızdır;
           onsuz "abc" ile "ABC" aynı kupon sayılırdı ve alfabemiz ikisini de
           kullandığı için farklı kuponlar çakışırdı. */
        $st = $db->prepare('SELECT * FROM sf_coupons WHERE BINARY code = :c LIMIT 1');
        $st->execute([':c' => $code]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    } catch (Throwable $e) {
        return null;
    }
}

function sf_coupon_list(PDO $db, int $limit = 100): array
{
    sf_coupon_schema($db);
    try {
        $limit = max(1, min(500, $limit));
        return $db->query("SELECT * FROM sf_coupons ORDER BY id DESC LIMIT $limit")
                  ->fetchAll(PDO::FETCH_ASSOC) ?: [];
    } catch (Throwable $e) {
        return [];
    }
}

/**
 * Kupon oluşturur.
 *
 * @param array $d code (boşsa üretilir) · reward · max_uses · expires_at · note
 * @return array{ok:bool,error?:string,id?:int,code?:string}
 */
function sf_coupon_create(PDO $db, array $d, int $adminId): array
{
    sf_coupon_schema($db);

    $reward = sf_coupon_clean_reward((array) ($d['reward'] ?? []));
    if (sf_reward_is_empty($reward)) {
        return ['ok' => false, 'error' => 'Coupon has no reward — set at least one amount.'];
    }

    $code = sf_coupon_normalize((string) ($d['code'] ?? ''));
    if ($code === '') { $code = sf_coupon_generate_code(); }
    if (strlen($code) > 32) {
        return ['ok' => false, 'error' => 'Code is too long (max 32 characters).'];
    }

    $maxUses = (int) ($d['max_uses'] ?? 1);
    if ($maxUses < 1) { $maxUses = 1; }

    $expires = (int) ($d['expires_at'] ?? 0);
    $now = time();
    if ($expires !== 0 && $expires <= $now) {
        return ['ok' => false, 'error' => 'Expiry date is already in the past.'];
    }

    try {
        $st = $db->prepare(
            'INSERT INTO sf_coupons (code, reward_json, max_uses, used, expires_at, note, created_by, created_at)
             VALUES (:c, :r, :m, 0, :e, :n, :a, :t)'
        );
        $st->execute([
            ':c' => $code,
            ':r' => json_encode($reward, JSON_UNESCAPED_UNICODE),
            ':m' => $maxUses,
            ':e' => $expires,
            ':n' => mb_substr((string) ($d['note'] ?? ''), 0, 160),
            ':a' => $adminId,
            ':t' => $now,
        ]);
        return ['ok' => true, 'id' => (int) $db->lastInsertId(), 'code' => $code];
    } catch (Throwable $e) {
        /* UNIQUE kısıtı: aynı kod ikinci kez giremez. */
        return ['ok' => false, 'error' => 'That code already exists — pick another one.'];
    }
}

function sf_coupon_delete(PDO $db, int $id): array
{
    sf_coupon_schema($db);
    try {
        $st = $db->prepare('DELETE FROM sf_coupons WHERE id = :i');
        $st->execute([':i' => $id]);
        if ($st->rowCount() === 0) {
            return ['ok' => false, 'error' => 'Coupon not found.'];
        }
        /* Kullanım kayıtları da gider — kupon yoksa kaydın anlamı kalmaz. */
        $db->prepare('DELETE FROM sf_coupon_claims WHERE coupon_id = :i')->execute([':i' => $id]);
        return ['ok' => true];
    } catch (Throwable $e) {
        return ['ok' => false, 'error' => 'Could not delete the coupon.'];
    }
}

/**
 * ★★ KUPONU KULLAN — tüm doğrulama ve ödül burada.
 *
 * SIRA ÖNEMLİ ve bilinçli:
 *   1. Kupon var mı · süresi dolmuş mu · hakkı bitmiş mi
 *   2. Bu oyuncu daha önce kullanmış mı
 *   3. **Kapasite kontrolü** (`sf_reward_check`) — envanter/depo sığmıyorsa
 *      HİÇBİR ŞEY verilmez ve kupon hakkı YANMAZ
 *   4. Hak rezervasyonu: `UPDATE … SET used = used + 1 WHERE used < max_uses`
 *      → `rowCount()` 1 değilse başkası son hakkı kapmış demektir (atomik)
 *   5. Kullanım kaydı (PRIMARY KEY çift kullanımı engeller)
 *   6. Ödül ver
 *
 * ⚠️ Neden önce rezervasyon, sonra ödül: tersi olsaydı eşzamanlı iki istek
 *    tek haklı kuponu iki kez ödüllendirebilirdi. Ödül verilemezse rezervasyon
 *    geri alınır (`used = used - 1`).
 *
 * @return array{ok:bool,error?:string,reward?:array,given?:array}
 */
function sf_coupon_redeem(PDO $db, string $code, int $playerId, ?int $now = null): array
{
    sf_coupon_schema($db);
    $now = $now ?? time();
    $playerId = (int) $playerId;
    if ($playerId <= 0) {
        return ['ok' => false, 'error' => 'Unknown player.', 'code' => 'player_id_invalid'];
    }

    $c = sf_coupon_get($db, $code);
    if (!$c) {
        return ['ok' => false, 'error' => 'This coupon code is not valid.', 'code' => 'code_invalid'];
    }
    if ((int) $c['expires_at'] !== 0 && (int) $c['expires_at'] <= $now) {
        return ['ok' => false, 'error' => 'This coupon has expired.', 'code' => 'code_expired'];
    }
    if ((int) $c['used'] >= (int) $c['max_uses']) {
        return ['ok' => false, 'error' => 'This coupon has already been fully redeemed.', 'code' => 'already_used'];
    }

    $cid = (int) $c['id'];
    try {
        $st = $db->prepare('SELECT 1 FROM sf_coupon_claims WHERE coupon_id = :c AND player_id = :p LIMIT 1');
        $st->execute([':c' => $cid, ':p' => $playerId]);
        if ($st->fetchColumn() !== false) {
            return ['ok' => false, 'error' => 'You have already redeemed this coupon.', 'code' => 'only_one_code'];
        }
    } catch (Throwable $e) {
        return ['ok' => false, 'error' => 'Could not check the coupon right now.', 'code' => 'service_unavailable'];
    }

    $reward = sf_coupon_clean_reward((array) json_decode((string) $c['reward_json'], true));
    if (sf_reward_is_empty($reward)) {
        return ['ok' => false, 'error' => 'This coupon has no reward.', 'code' => 'internal'];
    }

    /* 3 — kapasite. Sığmıyorsa kupon hakkı HARCANMAZ; oyuncu yer açıp tekrar dener. */
    $check = sf_reward_check($db, $playerId, $reward);
    if (empty($check['ok'])) {
        return ['ok' => false, 'error' => (string) ($check['error'] ?? 'Not enough space for the reward.'), 'code' => 'internal'];
    }

    /* 4 — atomik hak rezervasyonu. */
    try {
        $res = $db->prepare('UPDATE sf_coupons SET used = used + 1 WHERE id = :i AND used < max_uses');
        $res->execute([':i' => $cid]);
        if ($res->rowCount() !== 1) {
            return ['ok' => false, 'error' => 'This coupon has already been fully redeemed.', 'code' => 'already_used'];
        }
    } catch (Throwable $e) {
        return ['ok' => false, 'error' => 'Could not redeem the coupon right now.', 'code' => 'service_unavailable'];
    }

    /* 5 — kullanım kaydı. Kısıta takılırsa (aynı anda ikinci istek) rezervasyonu geri al. */
    try {
        $db->prepare('INSERT INTO sf_coupon_claims (coupon_id, player_id, claimed_at) VALUES (:c,:p,:t)')
           ->execute([':c' => $cid, ':p' => $playerId, ':t' => $now]);
    } catch (Throwable $e) {
        $db->prepare('UPDATE sf_coupons SET used = GREATEST(0, used - 1) WHERE id = :i')->execute([':i' => $cid]);
        return ['ok' => false, 'error' => 'You have already redeemed this coupon.', 'code' => 'only_one_code'];
    }

    /* 6 — ödül.
       ⚠️⚠️ GERİ ALMA YALNIZ **HİÇBİR ŞEY VERİLMEDİYSE**. `sf_reward_grant()`
       kısmen başarılı olabiliyor: para birimlerini yazıp sonraki adımda
       patlarsa `ok=false` ama `given` DOLU döner. O durumda rezervasyonu geri
       alırsak oyuncu hem ödülü alır hem kuponu tekrar kullanabilir — ölçüldü,
       gerçek bir senaryo (100 mantar verildi, kupon `used=0` kaldı).
       Kısmi başarıda kupon YANAR ve hata değil BAŞARI dönülür; verilenler
       kaydedilir, eksik kalan varsa yetkili denetim kaydından görür. */
    $grant = sf_reward_grant($db, $playerId, $reward, 'coupon.redeem');
    $verilen = (array) ($grant['given'] ?? []);
    if (empty($grant['ok']) && $verilen === []) {
        $db->prepare('UPDATE sf_coupons SET used = GREATEST(0, used - 1) WHERE id = :i')->execute([':i' => $cid]);
        $db->prepare('DELETE FROM sf_coupon_claims WHERE coupon_id = :c AND player_id = :p')
           ->execute([':c' => $cid, ':p' => $playerId]);
        return ['ok' => false, 'error' => (string) ($grant['error'] ?? 'Could not grant the reward.'), 'code' => 'internal'];
    }
    if (empty($grant['ok'])) {
        /* Kısmi: kupon harcandı, verilenler duruyor — sessiz kalmıyoruz. */
        if (function_exists('sf_log_game_event')) {
            sf_log_game_event('coupon.partial_grant', [
                'coupon_id' => $cid, 'player_id' => $playerId,
                'given' => implode(', ', $verilen), 'error' => (string) ($grant['error'] ?? ''),
            ]);
        }
    }

    if (function_exists('sf_log_game_event')) {
        sf_log_game_event('coupon.redeem', [
            'coupon_id' => $cid, 'player_id' => $playerId,
            'code' => $c['code'], 'reward' => sf_reward_summary($reward),
        ]);
    }

    return ['ok' => true, 'reward' => $reward, 'given' => $verilen];
}
