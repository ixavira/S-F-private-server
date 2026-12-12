<?php
/**
 * sf/honor_shield.php — HONOR KALKANI (ROADMAP F-11)
 *
 * ★ NE YAPAR: arena YENİLGİSİNDE oyuncunun honor KAYBINI engeller.
 *   Mekanik koddan doğrulandı (req.php:9038-9046): yenilgide
 *       $honor = 200 - $honor;
 *       honor = GREATEST(0, honor - :honor_lost)
 *   Kalkan açıkken bu düşüş UYGULANMAZ.
 *
 * ★ RAKİBİN KAZANCI KORUNUR (req.php:9048): kalkan kendi kaybını engeller,
 *   rakibin hak ettiği honor'u ÇALMAZ. Aksi hâlde kalkan diğer oyuncuları
 *   cezalandıran bir silaha dönerdi — bilinçli tasarım kararı.
 *
 * ★ NEDEN sf/boost.php'DE DEĞİL: boost bir ÇARPAN (sf_boost_mult → float).
 *   Kalkan bir KORUMA (açık/kapalı). Aynı dosyaya sıkıştırmak `sf_boost_mult`'ın
 *   anlamını bozardı. Süreli satın alma kalıbı aynı, sorumluluk ayrı.
 *
 * ŞEMA: `honor_shield_until` (BIGINT, 0 = kalkan yok).
 */

declare(strict_types=1);

/** Şemayı garantiler — istek başına bir kez, tekrar çağrılması zararsız. */
function sf_honor_shield_ensure_schema(PDO $db): void
{
    static $done = false;
    if ($done) {
        return;
    }
    $done = true;
    try {
        if (!$db->query("SHOW COLUMNS FROM players LIKE 'honor_shield_until'")->fetch()) {
            $db->exec("ALTER TABLE players ADD COLUMN `honor_shield_until` BIGINT NOT NULL DEFAULT 0");
        }
    } catch (Throwable $e) {
        /* Şema işi yüzünden istek asla kırılmaz. */
    }
}

function sf_honor_shield_hours(): int { return max(1, (int) ($GLOBALS['honorShieldHours'] ?? 24)); }
function sf_honor_shield_price(): int { return max(0, (int) ($GLOBALS['honorShieldPrice'] ?? 0)); }

/** Özellik açık mı? (fiyat 0 → satılmaz, sayfada bölüm görünmez) */
function sf_honor_shield_enabled(): bool { return sf_honor_shield_price() > 0; }

/** ★ Çekirdek oyun kodu bunu çağırır. Kalkan yoksa false → davranış birebir eskisi gibi. */
function sf_honor_shield_active(array $p, ?int $now = null): bool
{
    return (int) ($p['honor_shield_until'] ?? 0) > ($now ?? time());
}

/** Kalan saniye (0 = kapalı). */
function sf_honor_shield_remaining(array $p, ?int $now = null): int
{
    $until = (int) ($p['honor_shield_until'] ?? 0);
    $now   = $now ?? time();
    return $until > $now ? $until - $now : 0;
}

/** UI metni. */
function sf_honor_shield_label(array $p, ?int $now = null): string
{
    $rem = sf_honor_shield_remaining($p, $now);
    if ($rem <= 0) {
        return 'Not active';
    }
    $h = (int) floor($rem / 3600);
    $m = (int) floor(($rem % 3600) / 60);
    return $h >= 1 ? "Active · {$h}h {$m}m left" : "Active · {$m}m left";
}

/**
 * Kalkan satın alır/uzatır — mantarla, ATOMİK.
 * @return array{ok:bool,error:string,until:int}
 */
function sf_honor_shield_purchase(PDO $db, int $playerId, ?int $now = null): array
{
    sf_honor_shield_ensure_schema($db);
    $fail = fn(string $e) => ['ok' => false, 'error' => $e, 'until' => 0];

    if (!sf_honor_shield_enabled()) {
        return $fail('The honor shield is disabled.');
    }
    $price = sf_honor_shield_price();
    $now   = $now ?? time();

    $st = $db->prepare('SELECT mush, honor_shield_until FROM players WHERE ID = :id');
    $st->execute([':id' => $playerId]);
    $p = $st->fetch(PDO::FETCH_ASSOC);
    if (!$p)                       return $fail('Player not found.');
    if ((int) $p['mush'] < $price) return $fail('Not enough mushrooms.');

    /* Süresi varsa ÜSTÜNE ekle; yoksa şimdiden başlat (boost/premium ile aynı kural). */
    $until = max($now, (int) $p['honor_shield_until']) + sf_honor_shield_hours() * 3600;

    /* Koşullu UPDATE → çift tıklamada iki kez ücret alınmaz. */
    $up = $db->prepare('UPDATE players SET mush = mush - :p, honor_shield_until = :u, renew = 1
                        WHERE ID = :id AND mush >= :p2');
    $up->execute([':p' => $price, ':p2' => $price, ':u' => $until, ':id' => $playerId]);
    if ($up->rowCount() < 1)       return $fail('Not enough mushrooms.');

    return ['ok' => true, 'error' => '', 'until' => $until];
}
