<?php
/**
 * sf/shoplocal.php — RECONSTRUCTED itemshop "local" katmanı.
 *
 * Arka plan: Orijinal dosyayı kaynağı yapan kişi SİLMİŞ (bkz DECISIONS D-02). req.php'deki
 * `sf_shop_*` wrapper'ları bu `sf_local_shop_*` base fonksiyonlarına **guard'sız** delege ediyor;
 * dosya yoksa `Call to undefined function sf_local_shop_packages()` → "+" butonunda 500.
 *
 * Bu dosya 9 zorunlu base fonksiyonu implemente eder (5 opsiyonel override hook'u —
 * get_display_costs / get_catalog_bonus_settings / prepare_contents / is_package_bonus_enabled /
 * get_content_bonus_amount — req.php'de function_exists ile korunuyor, tanımlanmadıkça default'ları çalışır).
 *
 * KATALOG admin-düzenlenebilir: `sf/shop_catalog.json` (yoksa boş katalog → shop açılır, ürün yok).
 *   Format: [ {paket}, ... ]  VEYA  { "packages": [ {paket}, ... ] }
 *   Paket alanları (req.php sf_shop_* tarafından okunanlar): identifier, active, categoryIdentifier,
 *   categorySort, content|contents [{type,amount,bonus}], cost|costs [{type,amount}],
 *   price {amount,currency} | priceAmount+priceCurrency, sku, ruleset, purchaseLimit,
 *   purchaseExpiresAt|purchaseDurationSeconds ...
 * Satın-alma takibi: `shop_offer_purchases` tablosu.
 *
 * Not: Fonksiyonlar function_exists ile korunur (orijinal bir gün gelirse çakışma olmaz) ve
 * DB hatalarına karşı defensiftir (shop asla 500 üretmesin diye try/catch).
 */

/* ------------------------------------------------------------------ Katalog */

if (!function_exists('sf_local_shop_packages')) {
    function sf_local_shop_packages(): array
    {
        $file = __DIR__ . DIRECTORY_SEPARATOR . 'shop_catalog.json';
        if (is_file($file)) {
            $raw = @file_get_contents($file);
            if ($raw !== false && $raw !== '') {
                $data = json_decode($raw, true);
                if (is_array($data)) {
                    if (isset($data['packages']) && is_array($data['packages'])) {
                        return array_values($data['packages']);
                    }
                    return array_values($data);
                }
            }
        }
        return []; // ürün yapılandırılmamış → boş (geçerli) katalog
    }
}

/* ------------------------------------------------------- Paket görseli (N-6) */

if (!function_exists('sf_shop_package_image')) {
    /**
     * Bir paketin görsel yolunu döner (web kökünden itibaren) — yoksa ''.
     *
     * ★ Eşleme KODDA DEĞİL, `sf/shop_catalog.json` içinde `image` alanında:
     *   fiyat/içerik neredeyse görsel de orada olmalı (tek kaynak, D-15).
     *   İleride katalog editörü geldiğinde görsel de oradan düzenlenebilir.
     *
     * ⚠️ Güvenlik: katalog admin-düzenlenebilir bir dosya ⇒ değeri OLDUĞU GİBİ
     *    yola gömmek dizin geçişine (`../../`) açık olurdu. Bu yüzden yalnız
     *    `harf/rakam/._-` ve tek seviyeli `alt/dosya.uzanti` biçimi kabul edilir
     *    ve dosyanın gerçekten var olduğu doğrulanır.
     */
    function sf_shop_package_image(string $articleId): string
    {
        static $cache = null;
        if ($cache === null) {
            $cache = [];
            foreach (sf_local_shop_packages() as $p) {
                if (is_array($p) && isset($p['identifier'], $p['image'])) {
                    $cache[(string) $p['identifier']] = (string) $p['image'];
                }
            }
        }
        $rel = $cache[$articleId] ?? '';
        if ($rel === '' || !preg_match('~^[A-Za-z0-9_-]+(?:/[A-Za-z0-9_.-]+)?$~', $rel)) {
            return '';
        }
        $abs = dirname(__DIR__) . '/shop/img/' . $rel;
        return is_file($abs) ? '/shop/img/' . $rel : '';
    }
}

/* -------------------------------------------------- Satın-alma persistansı */

if (!function_exists('sf_local_shop_ensure_purchase_schema')) {
    function sf_local_shop_ensure_purchase_schema(PDO $db): void
    {
        try {
            $db->exec(
                "CREATE TABLE IF NOT EXISTS shop_offer_purchases (
                    player_id INT NOT NULL,
                    article_identifier VARCHAR(191) NOT NULL,
                    purchased_at BIGINT NOT NULL DEFAULT 0,
                    expires_at BIGINT NOT NULL DEFAULT 0,
                    purchase_count INT NOT NULL DEFAULT 0,
                    PRIMARY KEY (player_id, article_identifier),
                    KEY idx_shop_offer_purchases_expires (expires_at),
                    KEY idx_shop_offer_purchases_player_expires (player_id, expires_at)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"
            );
        } catch (Throwable $e) {
            /* şema zaten var / yetki — non-fatal */
        }
    }
}

if (!function_exists('sf_local_shop_get_purchase_records')) {
    function sf_local_shop_get_purchase_records(PDO $db, int $playerId): array
    {
        if ($playerId <= 0) {
            return [];
        }
        $now = isset($GLOBALS['CURRTIME']) ? (int) $GLOBALS['CURRTIME'] : time();
        try {
            $stmt = $db->prepare(
                'SELECT article_identifier, purchased_at, expires_at, purchase_count
                 FROM shop_offer_purchases WHERE player_id = :pid'
            );
            $stmt->execute([':pid' => $playerId]);
            $out = [];
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $expiresAt = (int) $row['expires_at'];
                if ($expiresAt > 0 && $expiresAt <= $now) {
                    continue; // süresi dolmuş → kayıt yokmuş gibi
                }
                $out[(string) $row['article_identifier']] = [
                    'purchaseCount' => (int) $row['purchase_count'],
                    'purchasedAt'   => (int) $row['purchased_at'],
                    'expiresAt'     => $expiresAt,
                ];
            }
            return $out;
        } catch (Throwable $e) {
            return [];
        }
    }
}

if (!function_exists('sf_local_shop_get_purchase_record')) {
    function sf_local_shop_get_purchase_record(PDO $db, int $playerId, string $articleIdentifier): array
    {
        if ($playerId <= 0 || $articleIdentifier === '') {
            return [];
        }
        $now = isset($GLOBALS['CURRTIME']) ? (int) $GLOBALS['CURRTIME'] : time();
        try {
            $stmt = $db->prepare(
                'SELECT purchased_at, expires_at, purchase_count
                 FROM shop_offer_purchases WHERE player_id = :pid AND article_identifier = :aid LIMIT 1'
            );
            $stmt->execute([':pid' => $playerId, ':aid' => $articleIdentifier]);
            $row = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$row) {
                return [];
            }
            $expiresAt = (int) $row['expires_at'];
            if ($expiresAt > 0 && $expiresAt <= $now) {
                return [];
            }
            return [
                'purchaseCount' => (int) $row['purchase_count'],
                'purchasedAt'   => (int) $row['purchased_at'],
                'expiresAt'     => $expiresAt,
            ];
        } catch (Throwable $e) {
            return [];
        }
    }
}

if (!function_exists('sf_local_shop_increment_purchase_record')) {
    function sf_local_shop_increment_purchase_record(PDO $db, int $playerId, string $articleIdentifier, int $now, int $expiresAt): void
    {
        if ($playerId <= 0 || $articleIdentifier === '') {
            return;
        }
        try {
            $stmt = $db->prepare(
                'INSERT INTO shop_offer_purchases (player_id, article_identifier, purchased_at, expires_at, purchase_count)
                 VALUES (:pid, :aid, :now, :exp, 1)
                 ON DUPLICATE KEY UPDATE purchase_count = purchase_count + 1, purchased_at = :now2, expires_at = :exp2'
            );
            $stmt->execute([
                ':pid'  => $playerId,
                ':aid'  => $articleIdentifier,
                ':now'  => $now,
                ':exp'  => $expiresAt,
                ':now2' => $now,
                ':exp2' => $expiresAt,
            ]);
        } catch (Throwable $e) {
            /* non-fatal */
        }
    }
}

/* ---------------------------------------------- Limit / expiry / refresh */

if (!function_exists('sf_local_shop_get_package_purchase_limit')) {
    function sf_local_shop_get_package_purchase_limit(array $article): ?int
    {
        if (array_key_exists('purchaseLimit', $article)) {
            if ($article['purchaseLimit'] === null) {
                return null;
            }
            return max(0, (int) $article['purchaseLimit']);
        }
        return null; // limitsiz
    }
}

if (!function_exists('sf_local_shop_get_package_purchase_expiry')) {
    function sf_local_shop_get_package_purchase_expiry(array $article, int $now): int
    {
        if (isset($article['purchaseExpiresAt'])) {
            return max(0, (int) $article['purchaseExpiresAt']); // mutlak timestamp
        }
        if (isset($article['purchaseDurationSeconds']) && (int) $article['purchaseDurationSeconds'] > 0) {
            return $now + (int) $article['purchaseDurationSeconds'];
        }
        return 0; // süre yok
    }
}

if (!function_exists('sf_local_shop_next_weekly_refresh_timestamp')) {
    function sf_local_shop_next_weekly_refresh_timestamp(int $now): int
    {
        try {
            $tzId = isset($GLOBALS['timezone']) && $GLOBALS['timezone'] !== '' ? (string) $GLOBALS['timezone'] : 'UTC';
            $tz = new DateTimeZone($tzId);
            $dt = new DateTime('@' . $now);
            $dt->setTimezone($tz);
            $dt->modify('next monday')->setTime(0, 0, 0);
            return $dt->getTimestamp();
        } catch (Throwable $e) {
            return $now + 7 * 24 * 3600; // fallback: +7 gün
        }
    }
}

/* ---------------------------------------------------------- Erişim durumu */

if (!function_exists('sf_local_shop_get_package_access_state')) {
    function sf_local_shop_get_package_access_state(array $article, array $player, array $purchaseRecord = []): array
    {
        $purchaseLimit = sf_local_shop_get_package_purchase_limit($article);
        $purchaseCount = max(0, (int) ($purchaseRecord['purchaseCount'] ?? 0));

        $visible = true;
        $purchasable = true;
        $error = '';
        $message = '';
        $removedArticles = [];

        // Pasif ürün
        if (array_key_exists('active', $article) && !$article['active']) {
            $visible = false;
            $purchasable = false;
        }

        // Satın-alma limiti dolduysa satın alınamaz (görünür kalır; req.php gerekirse gizler)
        if ($purchaseLimit !== null && $purchaseCount >= $purchaseLimit) {
            $purchasable = false;
            if ($error === '') {
                $error = 'shop_purchase_limit_reached';
                $message = 'Bu teklifin satın alma limitine ulaşıldı.';
            }
        }

        return [
            'visible'         => $visible,
            'purchasable'     => $purchasable,
            'purchaseLimit'   => $purchaseLimit,
            'error'           => $error,
            'message'         => $message,
            'removedArticles' => $removedArticles,
        ];
    }
}
