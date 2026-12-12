<?php
/**
 * sf/boost.php — SÜRELİ XP / ALTIN BOOST ÇEKİRDEĞİ (ROADMAP F-1)
 *
 * ★ NEDEN BU TASARIM — sıfırdan mekanik UYDURULMADI:
 *   Oyunda zaten oyuncu-bazlı çarpan altyapısı var: God Mayhem'in
 *   `gm_mult($player, $key)` fonksiyonu (sf/godmayhem.php:202) 19 ödül noktasında
 *   çağrılıyor (`tavern_exp`, `tavern_gold`, `arena_money`, `item_sell_gold` …).
 *   Boost aynı yoldan akar → çekirdek oyun kodunda 2 küçük bağlantı yeter.
 *
 * ★ BAĞLANTI NOKTALARI (yalnız 2 satır, ikisi de boost yokken NO-OP):
 *   1. `Account::addExp()`  (sf/account.php) — XP'nin TEK merkezi girişi (7 çağrı
 *      buraya akıyor: görev, dungeon, God Mayhem, günlük görev, çark). XP boost'u
 *      burada uygulanır → TÜM XP kaynakları kapsanır.
 *   2. `gm_mult()` (sf/godmayhem.php) — ALTIN boost'u burada uygulanır.
 *
 * ⚠️ XP NEDEN gm_mult'ta DEĞİL: `tavern_exp` de gm_mult'tan geçiyor; hem orada hem
 *    addExp'te uygulansaydı görev XP'si İKİ KEZ çarpılırdı. XP yalnız addExp'te.
 *
 * ⚠️ ALTIN KAPSAMI DÜRÜSTÇE SINIRLI: yalnız `gm_mult` kullanan ödül yolları
 *    (görev altını, arena parası, eşya satışı, kale kaynağı) boost alır. Bu yolları
 *    kullanmayan altın kaynakları boost ALMAZ. Sayfa bunu açıkça yazar.
 *
 * ŞEMA: `boost_xp_until` / `boost_gold_until` (BIGINT, 0 = boost yok).
 *       Yenileme mevcut bitişin ÜSTÜNE eklenir (premium ile aynı kural, D-50).
 */

declare(strict_types=1);

/** Desteklenen boost türleri → kolon adı. */
const SF_BOOST_KINDS = ['xp' => 'boost_xp_until', 'gold' => 'boost_gold_until'];

/** Şemayı garantiler — istek başına bir kez, tekrar çağrılması zararsız. */
function sf_boost_ensure_schema(PDO $db): void
{
    static $done = false;
    if ($done) {
        return;
    }
    $done = true;
    try {
        foreach (SF_BOOST_KINDS as $col) {
            if (!$db->query("SHOW COLUMNS FROM players LIKE " . $db->quote($col))->fetch()) {
                $db->exec("ALTER TABLE players ADD COLUMN `$col` BIGINT NOT NULL DEFAULT 0");
            }
        }
    } catch (Throwable $e) {
        /* Şema işi yüzünden istek asla kırılmaz. */
    }
}

/** Ayarlar — settings.php'de yoksa güvenli varsayılan. */
function sf_boost_percent(string $kind): int
{
    $k = $kind === 'xp' ? 'boostXpPercent' : 'boostGoldPercent';
    return max(0, (int) ($GLOBALS[$k] ?? 0));
}
function sf_boost_hours(): int  { return max(1, (int) ($GLOBALS['boostHours'] ?? 24)); }
function sf_boost_price(string $kind): int
{
    $k = $kind === 'xp' ? 'boostXpPrice' : 'boostGoldPrice';
    return max(0, (int) ($GLOBALS[$k] ?? 0));
}

/** Bu tür şu an açık mı? */
function sf_boost_active(array $p, string $kind, ?int $now = null): bool
{
    $col = SF_BOOST_KINDS[$kind] ?? null;
    if ($col === null || sf_boost_percent($kind) <= 0) {
        return false;
    }
    return (int) ($p[$col] ?? 0) > ($now ?? time());
}

/** Kalan saniye (0 = kapalı). */
function sf_boost_remaining(array $p, string $kind, ?int $now = null): int
{
    if (!sf_boost_active($p, $kind, $now)) {
        return 0;
    }
    return (int) ($p[SF_BOOST_KINDS[$kind]] ?? 0) - ($now ?? time());
}

/** UI metni. */
function sf_boost_label(array $p, string $kind, ?int $now = null): string
{
    $rem = sf_boost_remaining($p, $kind, $now);
    if ($rem <= 0) {
        return 'Not active';
    }
    $h = (int) floor($rem / 3600);
    $m = (int) floor(($rem % 3600) / 60);
    return $h >= 1 ? "Active · {$h}h {$m}m left" : "Active · {$m}m left";
}

/**
 * ★ ÇARPAN — çekirdek oyun kodu bunu çağırır. Boost yoksa TAM 1.0 döner (no-op).
 */
function sf_boost_mult(array $p, string $kind, ?int $now = null): float
{
    return sf_boost_active($p, $kind, $now)
        ? 1.0 + (sf_boost_percent($kind) / 100.0)
        : 1.0;
}

/**
 * `gm_mult()` anahtarını boost türüne eşler. Bilinmeyen anahtar → boost yok.
 * XP anahtarları BİLEREK yok: XP boost'u addExp()'te uygulanıyor (çifte çarpma olmasın).
 */
function sf_boost_kind_for_gm_key(string $key): ?string
{
    return in_array($key, ['tavern_gold', 'arena_money', 'item_sell_gold', 'fort_res_amount'], true)
        ? 'gold' : null;
}

/**
 * Boost satın alır/uzatır — mantarla, ATOMİK.
 * @return array{ok:bool,error:string,until:int}
 */
function sf_boost_purchase(PDO $db, int $playerId, string $kind, ?int $now = null): array
{
    sf_boost_ensure_schema($db);
    $fail = fn(string $e) => ['ok' => false, 'error' => $e, 'until' => 0];

    $col = SF_BOOST_KINDS[$kind] ?? null;
    if ($col === null)                    return $fail('Unknown boost.');
    if (sf_boost_percent($kind) <= 0)     return $fail('This boost is disabled.');

    $price = sf_boost_price($kind);
    $now   = $now ?? time();

    $st = $db->prepare("SELECT mush, `$col` AS until FROM players WHERE ID = :id");
    $st->execute([':id' => $playerId]);
    $p = $st->fetch(PDO::FETCH_ASSOC);
    if (!$p)                              return $fail('Player not found.');
    if ((int) $p['mush'] < $price)        return $fail('Not enough mushrooms.');

    /* Hâlâ süresi varsa ÜSTÜNE ekle; yoksa şimdiden başlat (premium ile aynı kural). */
    $base  = max($now, (int) $p['until']);
    $until = $base + sf_boost_hours() * 3600;

    /* Koşullu UPDATE → çift tıklamada iki kez ücret alınmaz. */
    $up = $db->prepare("UPDATE players SET mush = mush - :p, `$col` = :u, renew = 1
                        WHERE ID = :id AND mush >= :p2");
    $up->execute([':p' => $price, ':p2' => $price, ':u' => $until, ':id' => $playerId]);
    if ($up->rowCount() < 1)              return $fail('Not enough mushrooms.');

    return ['ok' => true, 'error' => '', 'until' => $until];
}
