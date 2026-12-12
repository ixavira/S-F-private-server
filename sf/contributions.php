<?php
/**
 * sf/contributions.php — ONAYLANMIS GERCEK-PARA KATKILARININ TEK KAYNAGI
 *
 * NEDEN VAR (bildirilen bug): Bir oyuncu 10 EUR'luk alimini Rewarble koduyla yapti,
 * yetkili kodu onayladi, mantarlar hesabina gecti — ama landing'deki **Supporters**
 * listesinde gorunmedi ve **Donation Milestones** cubugu hic ilerlemedi.
 *
 * KOK NEDEN: Sunucuda iki ayri odeme yolu var ve ikisi AYRI tabloya yaziyor:
 *
 *     kripto (BTC/LTC) →  shop_orders.granted_at > 0     (`sf_pay_grant_order()`)
 *     hediye karti     →  rewarble_codes.status='approved' (`sf_rw_approve()`)
 *
 * Hediye karti siparisi `shop_orders`'ta **'giftcard' durumunda ve granted_at = 0**
 * olarak kalir; teslimi zincir degil yetkili yapar (`sf/payment.php:941` bu dali
 * bilerek atlar — ayni icerigin iki kez verilmesini boyle engelliyor). Ucu de
 * (Supporters, Milestones, God Mayhem) YALNIZCA `shop_orders`'a bakiyordu, yani
 * hediye kartiyla odenen her kurus gorunmez oluyordu.
 *
 * COZUM: Katki toplami tek bir yerden — burdan — okunur. Iki kaynak UNION'lanir.
 *
 * ⚠️ CIFT SAYIM KORUMASI (yapisal, yoruma birakilmadi): Rewarble tarafinda
 *    `order_id`'si ZATEN granted olan satirlar disarida birakilir. Bugun boyle bir
 *    satir olusamaz (giftcard siparisi grant edilmiyor), ama ileride odeme tarafi
 *    degisirse toplam yine de sismez.
 *
 * ⚠️ PARA BIRIMI: Toplam, tutarlari birimden bagimsiz toplar — kurulumda tek para
 *    birimi (EUR) kullaniliyor. Ikinci bir birim eklenirse burasi kur cevirisi
 *    isteyecek; oyle bir gun gelirse `sf_contrib_*` imzalari degismeden icerde
 *    cevrim yapilabilir, cagiranlarin haberi olmasi gerekmez.
 */

declare(strict_types=1);

if (!function_exists('sf_contrib_table_exists')) {

/**
 * Tablo bu semada var mi? (baglanti basina onbellekli)
 *
 * Neden gerekli: kaynaklardan biri henuz olusmamis olabilir (temiz kurulum, ya da
 * hediye karti hic kullanilmamis sunucu). Eksik tabloyu UNION'a koyarsak sorgunun
 * TAMAMI patlar ve calisan kaynak da kaybolurdu — yani bir bugu duzeltirken
 * digerini kirardik.
 */
function sf_contrib_table_exists(PDO $db, string $table): bool
{
    static $cache = [];
    $key = spl_object_id($db) . '|' . $table;
    if (array_key_exists($key, $cache)) {
        return $cache[$key];
    }
    try {
        $st = $db->prepare(
            'SELECT 1 FROM information_schema.TABLES
              WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = :t LIMIT 1'
        );
        $st->execute([':t' => $table]);
        return $cache[$key] = ($st->fetchColumn() !== false);
    } catch (Throwable $e) {
        return $cache[$key] = false;
    }
}

/**
 * Onaylanmis katkilarin turetilmis tablosu.
 *
 * Kolonlar: `player_id`, `fiat_amount`, `fiat_currency`, `paid_at`
 * Kullanim: `... FROM " . sf_contrib_source_sql($db) . " c ...`
 *
 * Hicbir kaynak yoksa SIFIR SATIR donduren gecerli bir alt sorgu doner; cagiran
 * tarafta ozel bir "tablo yok" dali gerekmez.
 */
function sf_contrib_source_sql(PDO $db): string
{
    $hasOrders   = sf_contrib_table_exists($db, 'shop_orders');
    $hasRewarble = sf_contrib_table_exists($db, 'rewarble_codes');
    $parts       = [];

    if ($hasOrders) {
        // Kripto: teslim edildiyse granted_at damgalanir. `status='granted'` yerine
        // granted_at kullaniliyor cunku durum metni sonradan degisebilir, damga degismez.
        $parts[] = "SELECT o.player_id AS player_id, o.fiat_amount AS fiat_amount,
                           o.fiat_currency AS fiat_currency, o.granted_at AS paid_at
                      FROM shop_orders o
                     WHERE o.granted_at > 0";
    }

    if ($hasRewarble) {
        // Hediye karti: yetkili onayi = odeme tamam. Siparise bagliysa ve o siparis
        // (ileride) grant edilmisse burada sayilmaz — bkz. dosya basindaki not.
        $parts[] = $hasOrders
            ? "SELECT r.player_id, r.fiat_amount, r.fiat_currency, r.reviewed_at
                 FROM rewarble_codes r
                 LEFT JOIN shop_orders og ON og.id = r.order_id AND og.granted_at > 0
                WHERE r.status = 'approved' AND og.id IS NULL"
            : "SELECT r.player_id, r.fiat_amount, r.fiat_currency, r.reviewed_at
                 FROM rewarble_codes r
                WHERE r.status = 'approved'";
    }

    if (!$parts) {
        // Sema yok: gecerli ama bos. (`WHERE 1=0` optimizer tarafindan aninda elenir.)
        $parts[] = "SELECT 0 AS player_id, 0 AS fiat_amount, '' AS fiat_currency, 0 AS paid_at
                    WHERE 1 = 0";
    }

    return '(' . implode(' UNION ALL ', $parts) . ')';
}

/**
 * Bir oyuncunun ONAYLANMIS toplam katkisi. Bekleyen/iptal siparis SAYILMAZ.
 * Sema erisilemezse 0.0 doner (sayfa cokmez).
 */
function sf_contrib_total(PDO $db, int $playerId): float
{
    if ($playerId <= 0) {
        return 0.0;
    }
    try {
        $st = $db->prepare(
            'SELECT COALESCE(SUM(c.fiat_amount), 0) AS total
               FROM ' . sf_contrib_source_sql($db) . ' c
              WHERE c.player_id = :p'
        );
        $st->execute([':p' => $playerId]);
        return (float) $st->fetchColumn();
    } catch (Throwable $e) {
        return 0.0;
    }
}

/**
 * Destekci siralamasi (landing "Supporters" bolumu).
 *
 * @param string $playerWhere `players p` icin ek filtre (banli/bot gizleme).
 *        ⚠️ Ham SQL — YALNIZ kod sabiti gecilir, kullanici girdisi ASLA.
 * @return array<int,array{name:string,total:string,cnt:int,cur:string}>
 */
function sf_contrib_top(PDO $db, int $limit = 10, string $playerWhere = ''): array
{
    $limit = max(1, min(100, $limit));
    $cond  = trim($playerWhere) !== '' ? ' AND (' . $playerWhere . ')' : '';
    try {
        $st = $db->prepare(
            'SELECT p.name AS name, SUM(c.fiat_amount) AS total, COUNT(*) AS cnt,
                    MAX(c.fiat_currency) AS cur
               FROM ' . sf_contrib_source_sql($db) . ' c
               INNER JOIN players p ON p.ID = c.player_id
              WHERE 1 = 1' . $cond . '
              GROUP BY p.ID, p.name
              ORDER BY total DESC
              LIMIT ' . $limit
        );
        $st->execute();
        return $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
    } catch (Throwable $e) {
        return [];
    }
}

}
