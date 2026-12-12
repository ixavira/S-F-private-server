<?php
/**
 * sf/bugban.php — HATA BİLDİRİMİ YASAĞI (moderasyon)
 *
 * ═══ NEDEN VAR ═══
 * Web sohbeti kaldırıldı (kullanıcı kararı: *"chat sistemi komple kaldırılacak"*).
 * Sohbetin moderasyonundaki **susturma** anlamsız kaldı ve gitti; **yasak** ise
 * kaldı, çünkü hata bildirimi hâlâ herkese açık bir veritabanı yazma yolu ve
 * spam yapan bir oyuncuyu durdurmanın başka yolu yok (ticket silmek dışında).
 *
 * ⚠️ TABLO ADI BİLEREK `web_chat_mod` OLARAK BIRAKILDI. Yeniden adlandırmak
 *    canlıdaki mevcut yasakları taşımak için ayrı bir göç gerektirirdi; kazancı
 *    yalnızca isim güzelliği olurdu. Şema aynı kalıyor, `muted_until` sütunu
 *    okunmuyor (eski satırlarda durabilir, zararsız).
 *
 * ⚠️ `until` semantiği: **-1 süresiz**, `> now` geçici, `0` yasak yok.
 *    "0 = süresiz" seçilseydi "kayıt var ama yasak yok" hâli yazılamazdı.
 */

declare(strict_types=1);

/** `web_chat_mod` tablosunu yoksa oluşturur. */
function sf_bugban_schema(PDO $db): void
{
    static $yapildi = false;
    if ($yapildi) { return; }
    $yapildi = true;
    try {
        $db->exec("CREATE TABLE IF NOT EXISTS web_chat_mod (
            player_id INT NOT NULL PRIMARY KEY,
            muted_until INT NOT NULL DEFAULT 0,
            banned_until INT NOT NULL DEFAULT 0,
            reason VARCHAR(190) NOT NULL DEFAULT '',
            by_admin INT NOT NULL DEFAULT 0,
            updated_at INT NOT NULL DEFAULT 0
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    } catch (Throwable $e) {
        if (function_exists('sf_log_game_event')) {
            sf_log_game_event('bugban.schema_error', ['message' => $e->getMessage()]);
        }
    }
}

/**
 * Oyuncu hata bildirimi açmaktan yasaklı mı?
 *
 * @return array{banned:bool,until:int,reason:string}
 */
function sf_bugban_state(PDO $db, int $playerId, int $now): array
{
    $out = ['banned' => false, 'until' => 0, 'reason' => ''];
    if ($playerId <= 0) { return $out; }
    try {
        $st = $db->prepare('SELECT banned_until, reason FROM web_chat_mod WHERE player_id = :p LIMIT 1');
        $st->execute([':p' => $playerId]);
        $r = $st->fetch(PDO::FETCH_ASSOC);
        if (!$r) { return $out; }
        $bu = (int) $r['banned_until'];
        $out['banned'] = ($bu === -1) || ($bu > $now);
        $out['until']  = $bu;
        $out['reason'] = (string) $r['reason'];
    } catch (Throwable $e) {
        // tablo yoksa/okunamazsa yasak YOK sayilir — moderasyon hatasi oyuncuyu kilitlemesin
    }
    return $out;
}

/**
 * Yasak koyar/kaldırır.
 *
 * @param int $seconds -1 → süresiz · 0 → yasağı kaldır · >0 → o kadar saniye
 */
function sf_bugban_set(PDO $db, int $playerId, int $seconds, int $now,
                       int $byAdmin = 0, string $reason = ''): bool
{
    if ($playerId <= 0) { return false; }
    sf_bugban_schema($db);
    $val = ($seconds === -1) ? -1 : (($seconds <= 0) ? 0 : $now + $seconds);
    try {
        $db->prepare('INSERT INTO web_chat_mod (player_id, banned_until, reason, by_admin, updated_at)
                      VALUES (:p, :v, :r, :a, :t)
                      ON DUPLICATE KEY UPDATE banned_until = VALUES(banned_until),
                                              reason = VALUES(reason),
                                              by_admin = VALUES(by_admin),
                                              updated_at = VALUES(updated_at)')
           ->execute([':p' => $playerId, ':v' => $val, ':r' => mb_substr($reason, 0, 190),
                      ':a' => $byAdmin, ':t' => $now]);
        return true;
    } catch (Throwable $e) {
        if (function_exists('sf_log_game_event')) {
            sf_log_game_event('bugban.set_failed', ['player' => $playerId, 'message' => $e->getMessage()]);
        }
        return false;
    }
}
