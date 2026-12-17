<?php
/**
 * sf/premium.php — PREMIUM ÜYELİK ÇEKİRDEĞİ (ROADMAP Faz 7 md.10 / web shop md.10)
 *
 * KAPSAM KARARI (kullanıcı, 2026-07-21): şimdilik ÇEKİRDEK + tek somut fayda
 * (özel portre yükleme). Günlük mantar/gold bonusu, PremiumTickets ve AutoFarmBot
 * bağlantısı Faz 7'ye kaldı — bu dosya o eklentiler ŞEMA DEĞİŞMEDEN takılabilsin
 * diye süre bazlı kuruldu.
 *
 * ŞEMA:
 *   players.premium        — ESKİDEN VARDI, hiç kullanılmıyordu. 0/1 bayrağı.
 *   players.premium_until  — YENİ. 0 = süresiz, >0 = bitiş zaman damgası.
 *   Bir oyuncu premium sayılır: premium = 1 VE (premium_until = 0 VEYA premium_until > now)
 *
 * NEDEN İKİ KOLON: `premium` mevcut kodla/şemayla uyumlu kalsın diye korundu;
 * abonelik (haftalık/aylık) `premium_until` ile geldi. Süresiz vermek istersek
 * premium_until = 0 bırakılır.
 */
declare(strict_types=1);

/* Hediye içerikleri (mantar/altın dışındaki her şey) buradan veriliyor.
   ⚠️ `require_once`: `req.php` de webshop da bu dosyayı yüklüyor, çift yükleme olmasın. */
require_once __DIR__ . '/rewards.php';

/** Şemayı garantiler — istek başına bir kez, tekrar çağrılması zararsız. */
function sf_premium_ensure_schema(PDO $db): void
{
    static $done = false;
    if ($done) {
        return;
    }
    $done = true;
    try {
        $has = $db->query("SHOW COLUMNS FROM players LIKE 'premium_until'")->fetch();
        if (!$has) {
            $db->exec("ALTER TABLE players ADD COLUMN `premium_until` BIGINT NOT NULL DEFAULT 0");
        }
        // Günlük bonusun son alınma zamanı (0 = hiç alınmadı)
        $hasDaily = $db->query("SHOW COLUMNS FROM players LIKE 'premium_daily_last'")->fetch();
        if (!$hasDaily) {
            $db->exec("ALTER TABLE players ADD COLUMN `premium_daily_last` BIGINT NOT NULL DEFAULT 0");
        }
        // premium kolonu eski şemada NULL olabiliyor → 0'a normalize et
        $db->exec("UPDATE players SET premium = 0 WHERE premium IS NULL");
    } catch (Throwable $e) {
        /* Şema işi yüzünden istek asla kırılmaz. */
    }
}

/**
 * Oyuncu şu anda premium mi?
 * @param array $p players satırı (premium / premium_until içermeli)
 */
function sf_premium_is_active(array $p, ?int $now = null): bool
{
    $now = $now ?? time();
    if ((int) ($p['premium'] ?? 0) !== 1) {
        return false;
    }
    $until = (int) ($p['premium_until'] ?? 0);
    return $until === 0 || $until > $now;
}

/** Kalan süre (saniye). Süresizse -1, premium değilse 0. */
function sf_premium_remaining(array $p, ?int $now = null): int
{
    if (!sf_premium_is_active($p, $now)) {
        return 0;
    }
    $until = (int) ($p['premium_until'] ?? 0);
    return $until === 0 ? -1 : max(0, $until - ($now ?? time()));
}

/** UI için okunabilir durum metni. */
function sf_premium_label(array $p, ?int $now = null): string
{
    $rem = sf_premium_remaining($p, $now);
    if ($rem === 0)  return 'Not active';
    if ($rem === -1) return 'Active (lifetime)';
    $days = (int) floor($rem / 86400);
    if ($days >= 1) return 'Active · ' . $days . ' day' . ($days === 1 ? '' : 's') . ' left';
    return 'Active · less than a day left';
}

/**
 * Premium verir/uzatır.
 * @param int $days 0 = süresiz. >0 ise MEVCUT bitişin üzerine eklenir (yenileme).
 * @return int Yeni premium_until (0 = süresiz)
 */
function sf_premium_grant(PDO $db, int $playerId, int $days = 0, ?int $now = null): int
{
    // Never run schema changes inside a payment transaction (implicit commit).
    if (!$db->inTransaction()) sf_premium_ensure_schema($db);
    $now = $now ?? time();
    $until = 0;

    if ($days > 0) {
        $st = $db->prepare('SELECT premium, premium_until FROM players WHERE ID = :id');
        $st->execute([':id' => $playerId]);
        $cur = $st->fetch(PDO::FETCH_ASSOC) ?: [];
        // Hâlâ geçerli bir abonelik varsa ÜSTÜNE ekle; yoksa şimdiden başlat.
        $base = sf_premium_is_active($cur, $now) && (int) ($cur['premium_until'] ?? 0) > 0
            ? (int) $cur['premium_until'] : $now;
        // Süresiz olanı süreliye ÇEVİRME (kullanıcı hak kaybetmesin)
        if (sf_premium_is_active($cur, $now) && (int) ($cur['premium_until'] ?? 0) === 0) {
            return 0;
        }
        $until = $base + ($days * 86400);
    }

    $up = $db->prepare('UPDATE players SET premium = 1, premium_until = :u WHERE ID = :id');
    $up->execute([':u' => $until, ':id' => $playerId]);
    return $until;
}

/**
 * Süresi dolmuş premiumları düşürür. Poll/istek başında çağrılabilir.
 * @return int etkilenen satır
 */
function sf_premium_expire_due(PDO $db, ?int $now = null): int
{
    sf_premium_ensure_schema($db);
    try {
        $st = $db->prepare('UPDATE players SET premium = 0
            WHERE premium = 1 AND premium_until > 0 AND premium_until <= :n');
        $st->execute([':n' => $now ?? time()]);
        return $st->rowCount();
    } catch (Throwable $e) {
        return 0;
    }
}

/* ─── GÜNLÜK BONUS (ROADMAP F-10: "günlük mantar/gold bonusu") ─────────────
   Premium'un ikinci somut faydası. Günde bir kez, YALNIZ aktif premium alır. */

function sf_premium_daily_mush(): int { return max(0, (int) ($GLOBALS['premiumDailyMush'] ?? 0)); }
function sf_premium_daily_gold(): int { return max(0, (int) ($GLOBALS['premiumDailyGold'] ?? 0)); }

/** Altın → silver (DB birimi). `shop/pages/gold.php` ile aynı kural: 1 altın = 100 silver. */
function sf_premium_gold_to_silver(int $gold): int { return $gold * 100; }

/** Bugünün 00:00'ı (PHP varsayılan tz). Gün sınırı TEK yerde tanımlı. */
function sf_premium_day_start(?int $now = null): int
{
    return (int) strtotime('today 00:00', $now ?? time());
}

/** Bugünkü bonus alınmış mı? */
function sf_premium_daily_claimed(array $p, ?int $now = null): bool
{
    return (int) ($p['premium_daily_last'] ?? 0) >= sf_premium_day_start($now);
}

/** Bonus şu an alınabilir mi? (premium olmayan alamaz) */
function sf_premium_daily_available(array $p, ?int $now = null): bool
{
    if (!sf_premium_is_active($p, $now)) {
        return false;
    }
    if (sf_premium_daily_mush() === 0 && sf_premium_daily_gold() === 0) {
        return false;                                  // bonus kapalı
    }
    return !sf_premium_daily_claimed($p, $now);
}

/**
 * Günlük bonusu verir. ATOMİK: koşul UPDATE'in İÇİNDE → çift tıklamada iki kez ödenmez.
 * @return array{ok:bool,error:string,mush:int,gold:int}
 */
function sf_premium_daily_claim(PDO $db, int $playerId, ?int $now = null): array
{
    sf_premium_ensure_schema($db);
    $fail = fn(string $e) => ['ok' => false, 'error' => $e, 'mush' => 0, 'gold' => 0];

    $st = $db->prepare('SELECT premium, premium_until, premium_daily_last FROM players WHERE ID = :id');
    $st->execute([':id' => $playerId]);
    $p = $st->fetch(PDO::FETCH_ASSOC);
    if (!$p)                                   return $fail('Player not found.');
    if (!sf_premium_is_active($p, $now))       return $fail('Premium required.');

    $mush = sf_premium_daily_mush();
    $gold = sf_premium_daily_gold();
    if ($mush === 0 && $gold === 0)            return $fail('Daily bonus is disabled.');
    if (sf_premium_daily_claimed($p, $now))    return $fail('Already claimed today.');

    /* Gün sınırı koşulu UPDATE'te → yarış koşulunda ikinci istek 0 satır etkiler.
       renew = 1: oyuncu oyundayken mantar/altın sayacı tazelensin. */
    $up = $db->prepare('UPDATE players
            SET mush = mush + :m, silver = silver + :s, premium_daily_last = :now, renew = 1
            WHERE ID = :id AND premium_daily_last < :dayStart');
    $up->execute([
        ':m'        => $mush,
        ':s'        => sf_premium_gold_to_silver($gold),
        ':now'      => $now ?? time(),
        ':id'       => $playerId,
        ':dayStart' => sf_premium_day_start($now),
    ]);
    if ($up->rowCount() < 1)                   return $fail('Already claimed today.');

    return ['ok' => true, 'error' => '', 'mush' => $mush, 'gold' => $gold];
}

/* ═══════════════════════════════════════════════════════════════════════════
   PREMIUM AYRICALIKLARI (liste md.21)
   ═══════════════════════════════════════════════════════════════════════════

   ★ SIFIRDAN MEKANİK UYDURULMADI — `sf/boost.php` ile BİREBİR aynı yol:
     Oyunda zaten oyuncu-bazlı çarpan altyapısı var, `gm_mult($player, $key)`
     (sf/godmayhem.php). 19 ödül noktasından çağrılıyor. Premium de oradan akar
     ⇒ çekirdek ödül kodlarına TEK SATIR bile eklenmiyor.

   ⚠️ XP NEDEN `addExp()`TE DEĞİL: boost oraya konmuştu çünkü TÜM XP kaynaklarını
      kapsaması isteniyordu. Premium ise KAYNAĞA GÖRE FARKLI oran istiyor
      (meyhane ayarlanabilir, zindan %25) — `addExp()` XP'nin nereden geldiğini bilmez.
      `gm_mult` anahtar bazlı olduğu için ikisini ayırabilen tek yer orası.
      Çifte çarpma YOK: boost `addExp`te, premium `gm_mult`ta, biri diğerinin
      sonucunu tekrar çarpmıyor.

   ⚠️ TEMEL STAT bonusu `gm_mult`tan geçemez (ödül değil, karakter özelliği) —
      `Player::getTotalStats()` içinde, iksirlerle aynı yerde uygulanıyor.

   ═══ İSTENİP DE BAĞLANACAK YERİ OLMAYAN İKİ MADDE ═══
   · *"+25% more gold in Dungeons"* — bu sunucuda zindan dövüşü ALTIN VERMİYOR
     (`req.php`: `$rewardLog[2]` satırı yorumda, ödül yalnız XP + eşya).
     Çarpılacak bir sayı yok; oran yazılsa hiçbir şey yapmazdı.
   · `Account::getTavernQuestReward()` içinde Premium hem altın ödülünü
     hem de yüzde bonuslarıyla ulaşılabilen tavanı yükseltir. */

/** Ayardan yüzdeler. Anahtarlar `gm_mult` anahtarlarıyla AYNI olmalı. */
function sf_premium_perks(): array
{
    $p = $GLOBALS['premiumPerks'] ?? [];
    return is_array($p) ? $p : [];
}

/**
 * `gm_mult()` için premium çarpanı. Premium değilse ya da anahtarın karşılığı
 * yoksa **tam olarak 1.0** döner → davranış birebir eskisi gibi kalır.
 */
function sf_premium_mult(array $p, string $gmKey): float
{
    $perks = sf_premium_perks();
    $pct = (float) ($perks[$gmKey] ?? 0);
    if ($pct <= 0 || !sf_premium_is_active($p)) {
        return 1.0;
    }
    return 1.0 + ($pct / 100.0);
}

/** Temel stat çarpanı (`Player::getTotalStats`). Premium yoksa 1.0. */
function sf_premium_stat_mult(array $p): float
{
    $pct = (float) (sf_premium_perks()['base_stats'] ?? 0);
    if ($pct <= 0 || !sf_premium_is_active($p)) {
        return 1.0;
    }
    return 1.0 + ($pct / 100.0);
}

/* ═══════════════════════════════════════════════════════════════════════════
   PREMIUM HEDİYELERİ — günlük · haftalık · aylık  (liste md.21)
   ═══════════════════════════════════════════════════════════════════════════
   Kullanıcı iki şey istedi ve ikisi AYNI mekanizmayla karşılanıyor:
     · *"claim'e Hourglass, LuckyPoint, Wood, Stone, Souls, Arcane, Metal,
        Pet food gibi şeyler de ekleyelim, gold'u epey artıralım"*
     · *"Premium kısmına Gifts olsun, günlük/haftalık/aylık claimlenebilsin"*
   ⇒ Eski tek "günlük bonus" üç PERİYODA çıktı; ödül içeriği `sf/rewards.php`
     üzerinden veriliyor (mantar/altın dışındaki her şey oradan geliyor).

   ⚠️ ESKİ `premium_daily_last` KOLONU KAYBOLMUYOR: şema ilk kurulduğunda günlük
      satırlar ONDAN TOHUMLANIYOR. Yapılmasaydı güncelleme günü herkes günlük
      hediyeyi bir kez FAZLADAN alırdı. */

const SF_PREMIUM_GIFT_PERIODS = ['daily', 'weekly', 'monthly'];

function sf_premium_gift_schema(PDO $db): void
{
    static $done = false;
    if ($done) { return; }
    $done = true;
    try {
        $yeni = $db->query("SHOW TABLES LIKE 'premium_gift_claims'")->rowCount() === 0;
        $db->exec("CREATE TABLE IF NOT EXISTS premium_gift_claims (
            player_id INT UNSIGNED NOT NULL,
            period VARCHAR(8) NOT NULL,
            claimed_at BIGINT NOT NULL DEFAULT 0,
            PRIMARY KEY (player_id, period)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

        /* ⚠️ TOHUMLAMA — yalnız tablo İLK KEZ oluşuyorsa. Eski sistemde bugünkü
           günlük bonusu almış oyuncular tekrar alamasın. */
        if ($yeni) {
            $db->exec("INSERT IGNORE INTO premium_gift_claims (player_id, period, claimed_at)
                       SELECT ID, 'daily', premium_daily_last FROM players WHERE premium_daily_last > 0");
        }
    } catch (Throwable $e) {
        /* Şema işi yüzünden istek asla kırılmaz. */
    }
}

/** Periyodun başlangıç zamanı — "aynı periyotta ikinci kez alınamaz" kuralı buna dayanır. */
function sf_premium_period_start(string $period, ?int $now = null): int
{
    $now = $now ?? time();
    switch ($period) {
        case 'weekly':  return (int) strtotime('monday this week 00:00', $now);
        case 'monthly': return (int) strtotime('first day of this month 00:00', $now);
        default:        return (int) strtotime('today 00:00', $now);
    }
}

/** Periyodun bir sonraki sıfırlanma anı — ekranda "ne zaman yenilenir" için. */
function sf_premium_period_next(string $period, ?int $now = null): int
{
    $now = $now ?? time();
    switch ($period) {
        case 'weekly':  return (int) strtotime('monday next week 00:00', $now);
        case 'monthly': return (int) strtotime('first day of next month 00:00', $now);
        default:        return (int) strtotime('tomorrow 00:00', $now);
    }
}

/** Ayardaki hediye içeriği. Boşsa o periyot KAPALI sayılır. */
function sf_premium_gift(string $period): array
{
    $g = $GLOBALS['premiumGifts'][$period] ?? [];
    return is_array($g) ? $g : [];
}

/** Oyuncunun periyot bazlı son alım zamanları. @return array<string,int> */
function sf_premium_gift_claims(PDO $db, int $playerId): array
{
    sf_premium_gift_schema($db);
    $out = array_fill_keys(SF_PREMIUM_GIFT_PERIODS, 0);
    try {
        $st = $db->prepare('SELECT period, claimed_at FROM premium_gift_claims WHERE player_id = :p');
        $st->execute([':p' => $playerId]);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $out[(string) $r['period']] = (int) $r['claimed_at'];
        }
    } catch (Throwable $e) { /* okunamazsa hepsi 0 → kilitli değil, alınabilir */ }
    return $out;
}

/**
 * Hediyeyi verir. ATOMİK: "bu periyotta alınmamış" koşulu UPDATE'in İÇİNDE —
 * çift tıklamada ikinci istek 0 satır etkiler ve ödül İKİNCİ KEZ VERİLMEZ.
 *
 * @return array{ok:bool,error:string,given:array<int,string>}
 */
function sf_premium_gift_claim(PDO $db, int $playerId, string $period, ?int $now = null): array
{
    $fail = static fn(string $e) => ['ok' => false, 'error' => $e, 'given' => []];

    if (!in_array($period, SF_PREMIUM_GIFT_PERIODS, true)) { return $fail('Unknown gift.'); }
    sf_premium_ensure_schema($db);
    sf_premium_gift_schema($db);
    $now = $now ?? time();

    $reward = sf_premium_gift($period);
    if (sf_reward_is_empty($reward)) { return $fail('This gift is currently disabled.'); }

    $st = $db->prepare('SELECT premium, premium_until FROM players WHERE ID = :id');
    $st->execute([':id' => $playerId]);
    $p = $st->fetch(PDO::FETCH_ASSOC);
    if (!$p)                              { return $fail('Player not found.'); }
    if (!sf_premium_is_active($p, $now))  { return $fail('Premium required.'); }

    $start = sf_premium_period_start($period, $now);

    $acExternal = function_exists('sf_ac_external_begin')
        ? sf_ac_external_begin($db, $playerId, 'premium.reward', ['period' => $period])
        : null;
    try {
        $db->beginTransaction();

        /* Satır yoksa aç (claimed_at = 0 → hemen alınabilir). */
        $db->prepare('INSERT IGNORE INTO premium_gift_claims (player_id, period, claimed_at)
                      VALUES (:p, :k, 0)')->execute([':p' => $playerId, ':k' => $period]);

        /* ★ YARIŞI BURASI KAZANIR. Koşul UPDATE'in içinde; ikinci istek 0 satır. */
        $up = $db->prepare('UPDATE premium_gift_claims SET claimed_at = :now
                            WHERE player_id = :p AND period = :k AND claimed_at < :start');
        $up->execute([':now' => $now, ':p' => $playerId, ':k' => $period, ':start' => $start]);
        if ($up->rowCount() < 1) {
            $db->rollBack();
            if (function_exists('sf_ac_external_finish')) { sf_ac_external_finish($db, $acExternal, 'skipped'); }
            return $fail('Already claimed for this period.');
        }

        $r = sf_reward_grant($db, $playerId, $reward, 'premium.reward');
        if (!$r['ok']) {
            $db->rollBack();
            if (function_exists('sf_ac_external_finish')) { sf_ac_external_finish($db, $acExternal, 'failed'); }
            return $fail($r['error']);
        }

        $db->commit();
        if (function_exists('sf_ac_external_finish')) { sf_ac_external_finish($db, $acExternal, 'ok'); }
        return ['ok' => true, 'error' => '', 'given' => $r['given']];
    } catch (Throwable $e) {
        if ($db->inTransaction()) { $db->rollBack(); }
        if (function_exists('sf_ac_external_finish')) { sf_ac_external_finish($db, $acExternal, 'failed'); }
        return $fail('Could not claim the gift.');
    }
}

/** Ayarlardan fiyat/süre — settings.php'de yoksa güvenli varsayılan. */
function sf_premium_price(): int
{
    return max(0, (int) ($GLOBALS['premiumPrice'] ?? 50000));
}
function sf_premium_days(): int
{
    return max(0, (int) ($GLOBALS['premiumDays'] ?? 0)); // 0 = süresiz
}

/**
 * Premium satın alma — mantarla, ATOMİK.
 * @return array{ok:bool,error:string}
 */
function sf_premium_purchase(PDO $db, int $playerId, ?int $now = null): array
{
    sf_premium_ensure_schema($db);
    $price = sf_premium_price();

    $st = $db->prepare('SELECT premium, premium_until, mush FROM players WHERE ID = :id');
    $st->execute([':id' => $playerId]);
    $p = $st->fetch(PDO::FETCH_ASSOC);
    if (!$p) {
        return ['ok' => false, 'error' => 'Player not found.'];
    }
    // Süresiz premium zaten varsa tekrar satmayalım
    if (sf_premium_is_active($p, $now) && (int) ($p['premium_until'] ?? 0) === 0) {
        return ['ok' => false, 'error' => 'You already have lifetime premium.'];
    }
    if ((int) ($p['mush'] ?? 0) < $price) {
        return ['ok' => false, 'error' => 'Not enough mushrooms.'];
    }

    // Yarış koşuluna karşı koşullu UPDATE (çift tıkla bedava alma engellenir)
    $pay = $db->prepare('UPDATE players SET mush = CAST(mush AS SIGNED) - :p
        WHERE ID = :id AND CAST(mush AS SIGNED) >= :p2');
    $pay->execute([':p' => $price, ':p2' => $price, ':id' => $playerId]);
    if ($pay->rowCount() < 1) {
        return ['ok' => false, 'error' => 'Not enough mushrooms.'];
    }

    sf_premium_grant($db, $playerId, sf_premium_days(), $now);
    return ['ok' => true, 'error' => ''];
}
