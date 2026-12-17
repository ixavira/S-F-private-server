<?php
/**
 * sf/payment.php — Bitcoin ödeme motoru (harici ödeme servisi YOK, source'un parçası).
 *
 * Akış:
 *   1. Oyuncu itemshop'ta pakete tıklar → req.php ShopCheckout
 *   2. sf_pay_create_order(): zpub'dan siparişe özel bc1... adres + anlık kurdan BTC tutarı
 *   3. Oyuncu payment/pay.php ekranında adrese öder (ekranı kapatmaması söylenir)
 *   4. Ekran periyodik sorar → sf_pay_check_order(): blockchain'den ödeme + onay sayısı
 *   5. Yeterli onay → içerik hesaba yatar (idempotent)
 *
 * DAYANIKLILIK (kullanıcı isteği): kur ve blockchain sorguları ÇOKLU API üzerinden yapılır.
 *   - Kur: birden fazla borsadan alınır, MEDYAN kullanılır (tek API yanılırsa/manipüle olursa korunur)
 *   - Blockchain: sırayla denenir, ilk sağlıklı yanıt kullanılır (biri çökerse diğeri devreye girer)
 *
 * GÜVENLİK: private key yok (zpub); içerik yalnız zincirde onaylanmış ödemeyle verilir.
 */

declare(strict_types=1);

require_once __DIR__ . '/bitcoin.php';
/* ⛔ BU SATIR EKSİKTİ ve webshop premium sayfası ödeme siparişi açarken
   *"Call to undefined function sf_log_game_event()"* ile ÖLÜYORDU (boş sayfa,
   ama sipariş satırı DB'ye düşmüş oluyordu — yani yetim kayıt).
   Sebep: bu dosya `sf_log_game_event()`i onlarca yerde kullanıyor ama bağımlılığı
   hiç bildirmemiş; bugüne kadar `req.php` / `payment/pay.php` trace.php'yi ÖNCE
   yüklediği için sorun görünmüyordu. Yeni bir çağıran (webshop) gelince patladı.
   ⚠️ `sf/announcements.php` ve `sf/rewarble.php` başında AYNI hatanın notu var —
      bu kod tabanında tekrar eden bir tuzak. */
require_once __DIR__ . '/trace.php';
require_once __DIR__ . '/anticheat.php';
/* Premium abonelik teslimi (`sf_pay_deliver_content` → type: premium).
   ⚠️ `function_exists` kontrolüne GÜVENİLMEZ: dosya yüklenmemişse premium
      SESSİZCE verilmez ve oyuncu parasını ödeyip hiçbir şey almaz. Açıkça
      yükleniyor. `premium.php` yalnız `rewards.php`ye bağlı, o da kaleyi
      TEMBEL yüklüyor (D-203) — zincir güvenli. */
require_once __DIR__ . '/premium.php';

/** Ödeme ayarları (settings.php ile override edilebilir) */
function sf_pay_config(): array
{
    return [
        // Onay eşiği: 3 confirmation ≈ 30 dk → para kesinleşmiş sayılır (reorg riski pratikte sıfır).
        'confirmations'    => (int) ($GLOBALS['btc_required_confirmations'] ?? 3),
        // Fatura ömrü: kur bu süre boyunca sabit kalır.
        'invoice_minutes'  => (int) ($GLOBALS['btc_invoice_minutes'] ?? 60),
        // Eksik ödeme toleransı (ağ ücreti/kuruş farkı): %1
        'tolerance_pct'    => (float) ($GLOBALS['btc_tolerance_pct'] ?? 1.0),
        'zpub'             => (string) ($GLOBALS['btc_zpub'] ?? ''),
        'http_timeout'     => 8,
    ];
}

/* ═══════════════════════════ COIN KAYIT DEFTERI (N1a) ═══════════════════════════
 * BTC ve LTC'nin TEK farkı: bech32 HRP · zpub · kur kaynaklari · zincir API'leri.
 * Ikisi de BIP84 (P2WPKH) ve ikisinin de en kucuk birimi 1e-8 → tutar kolonlari
 * (`btc_amount`, `satoshi`, `received_satoshi`) COIN-BAGIMSIZ kullanilir.
 * Yeni bir coin eklemek = buraya bir satir.
 * ══════════════════════════════════════════════════════════════════════════════ */

/** Desteklenen coin'ler ve ayarlari. Anahtar = DB'deki `coin` degeri. */
function sf_pay_coins(): array
{
    return [
        'BTC' => [
            'name'          => 'Bitcoin',
            'hrp'           => 'bc',
            'zpub'          => (string) ($GLOBALS['btc_zpub'] ?? ''),
            'enabled'       => !empty($GLOBALS['btc_enabled']),
            'confirmations' => (int) ($GLOBALS['btc_required_confirmations'] ?? 3),
            'uri_scheme'    => 'bitcoin',
        ],
        'LTC' => [
            'name'          => 'Litecoin',
            'hrp'           => 'ltc',
            'zpub'          => (string) ($GLOBALS['ltc_zpub'] ?? ''),
            'enabled'       => !empty($GLOBALS['ltc_enabled']),
            // LTC blogu ~2.5 dk (BTC'nin 1/4'u) → ayni sureyi yakalamak icin daha fazla onay.
            'confirmations' => (int) ($GLOBALS['ltc_required_confirmations'] ?? 6),
            'uri_scheme'    => 'litecoin',
        ],
    ];
}

/** Tek bir coin'in ayari; bilinmeyen/kapali coin icin null. */
function sf_pay_coin(string $coin): ?array
{
    $coin = strtoupper(trim($coin));
    $all  = sf_pay_coins();
    if (!isset($all[$coin])) {
        return null;
    }
    $cfg = $all[$coin];
    $cfg['coin'] = $coin;
    return $cfg;
}

/**
 * Odeme icin KULLANILABILIR coin'ler (acik + zpub tanimli).
 *
 * ⚠️ "KULLANILABILIR" ≠ "OYUNCUYA SUNULAN". Yetkili bir yontemi panelden gizlese
 *    bile burasi onu DONDURMEYE DEVAM EDER — cunku bu kume, ODENMIS ama henuz
 *    onaylanmamis siparislerin arka planda takip edilip teslim edilmesi icin
 *    kullaniliyor (`sf_pay_poll_pending`). Gizleme bu kumeyi de
 *    daraltsaydi, tam o sirada odeme yapmis oyuncu parasini verip mantarini
 *    ALAMAZDI. Yeni siparis icin `sf_pay_offerable_coins()` kullanilir.
 */
function sf_pay_enabled_coins(): array
{
    $out = [];
    foreach (sf_pay_coins() as $code => $cfg) {
        if ($cfg['enabled'] && $cfg['zpub'] !== '') {
            $cfg['coin'] = $code;
            $out[$code] = $cfg;
        }
    }
    return $out;
}

/**
 * Bir odeme yontemi yetkili tarafindan GIZLENDI mi? (liste md.18)
 *
 * Kaynak: `sf_settings` → `pay_hide_btc` · `pay_hide_ltc` · `pay_hide_giftcard`.
 * ⚠️ Anahtarin ADI "hide" — yani SATIR YOKSA yontem GORUNUR. Boylece panele hic
 *    dokunmamis bir kurulum bugunku davranisini aynen surdurur; "enable" adiyla
 *    saklasaydik eksik satir yontemi sessizce kapatirdi.
 *
 * Istek basina onbelleklenir: odeme ekrani bu soruyu bir istekte birkac kez sorar.
 */
function sf_pay_method_hidden(string $method): bool
{
    static $cache = null;
    if ($cache === null) {
        $cache = [];
        $db = $GLOBALS['db'] ?? null;
        if ($db instanceof PDO) {
            try {
                $st = $db->query("SELECT skey, svalue FROM sf_settings WHERE skey LIKE 'pay_hide_%'");
                foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
                    $cache[substr((string) $r['skey'], 9)] = ((string) $r['svalue'] === '1');
                }
            } catch (Throwable $e) {
                // Ayar tablosu yoksa hicbir sey gizli degil — mevcut davranis.
            }
        }
    }
    return !empty($cache[strtolower($method)]);
}

/** Yetkili gizlemediyse ve kullanilabilirse: OYUNCUYA SUNULAN coin'ler. */
function sf_pay_offerable_coins(): array
{
    $out = [];
    /* ★ 2026-12: wallet addresses are derived with the PHP `gmp` extension
       (sf/bitcoin.php). Without it every crypto checkout ended in a fatal error.
       Offer no coin at all then; the admin Shop page shows the reason. */
    if (!extension_loaded('gmp')) {
        return [];
    }
    foreach (sf_pay_enabled_coins() as $code => $cfg) {
        if (!sf_pay_method_hidden($code)) {
            $out[$code] = $cfg;
        }
    }
    return $out;
}

/** Varsayilan coin (sunulanlarin ilki). Hicbiri sunulmuyorsa ''. */
function sf_pay_default_coin(): string
{
    $en = sf_pay_offerable_coins();
    return $en ? (string) array_key_first($en) : '';
}

/**
 * KRIPTO DISI odeme yontemi acik mi? (Rewarble hediye karti — N1b)
 *
 * Neden burada: odeme ekranindaki "Choose payment method" seciminin KAC secenek
 * oldugunu bilmesi gerekiyor. Ilk surumde yalnizca coin'ler sayiliyordu →
 * oyuncu paketi alirken hediye kartini HIC GORMUYORDU, ayri menuden bulmasi
 * gerekiyordu (kullanici bildirdi 2026-07-27).
 *
 * ⚠️ Bilerek `sf/rewarble.php` require EDILMIYOR: burada gereken tek sey bayrak.
 *    Motoru yuklemek odeme yolunu gereksiz yere agirlastirirdi.
 */
function sf_pay_rewarble_available(): bool
{
    return sf_pay_rewarble_usable() && !sf_pay_method_hidden('giftcard');
}

/**
 * Hediye karti motoru KURULU mu? (yetkilinin gizleme anahtarina BAKMAZ)
 *
 * ⚠️ `sf_pay_rewarble_available()` ile farki, coin'lerdeki "kullanilabilir /
 *    sunulan" ayriminin aynisi: yetkili yontemi gizledigi anda, hediye kartini
 *    ZATEN SATIN ALMIS ve siparisi `giftcard` yoluna girmis oyuncunun kodunu
 *    gonderebilmesi gerekir. Yoksa eli para dolu, teslim alamayan bir oyuncu kalir.
 */
function sf_pay_rewarble_usable(): bool
{
    return (bool) ($GLOBALS['rewarble_enabled'] ?? false);
}

/** Oyuncuya sunulan TOPLAM odeme yontemi sayisi (coin'ler + hediye karti). */
function sf_pay_method_count(): int
{
    return count(sf_pay_offerable_coins()) + (sf_pay_rewarble_available() ? 1 : 0);
}

/** Basit HTTP GET — ham gövde (tüm dış istekler buradan geçer). */
function sf_pay_http_raw(string $url): ?string
{
    $cfg = sf_pay_config();
    $ch  = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => $cfg['http_timeout'],
        CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_USERAGENT      => 'SFServer/1.0',
        CURLOPT_HTTPHEADER     => ['Accept: application/json'],
    ]);
    $raw    = curl_exec($ch);
    $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    if ($raw === false || $status < 200 || $status >= 300) {
        return null;
    }
    return (string) $raw;
}

/** HTTP GET → JSON NESNE/DİZİ. Skaler yanıt (ör. `959861`) için null döner. */
function sf_pay_http_json(string $url): ?array
{
    $raw = sf_pay_http_raw($url);
    if ($raw === null) {
        return null;
    }
    $data = json_decode($raw, true);
    return is_array($data) ? $data : null;
}

/**
 * HTTP GET → DÜZ SAYI yanıtı.
 *
 * ⚠️ NEDEN AYRI FONKSİYON (2026-07-27'de yakalandı, BTC'de de vardı):
 *    `…/blocks/tip/height` uçları gövdede yalnız `959861` döner. Bu JSON'da
 *    geçerli ama DİZİ DEĞİL → `sf_pay_http_json()` her zaman null veriyordu.
 *    Sonuç: `$tip` hep null ⇒ onay sayısı mempool.space'te 1'e sabitleniyor,
 *    blockstream'de 0 kalıyordu. `btc_required_confirmations = 3` olduğu için
 *    ÖDENMİŞ bir sipariş 3 onaya ASLA ulaşamıyor, mantar otomatik verilmiyordu.
 *    (Canlı ölçüm: mempool.space · blockstream.info · litecoinspace.org →
 *     üçü de HTTP 200 + `json_type=integer`.)
 */
function sf_pay_http_num(string $url): ?int
{
    $raw = sf_pay_http_raw($url);
    if ($raw === null) {
        return null;
    }
    $raw = trim($raw);
    // Bazı sağlayıcılar `{"height":123}` döndürebilir → o biçim de kabul.
    $data = json_decode($raw, true);
    if (is_int($data) || (is_string($data) && is_numeric($data)) || is_float($data)) {
        return (int) $data;
    }
    if (is_array($data) && isset($data['height']) && is_numeric($data['height'])) {
        return (int) $data['height'];
    }
    return is_numeric($raw) ? (int) $raw : null;
}

/* ───────────────────────────── KUR (çoklu borsa + medyan) ───────────────────────────── */

/**
 * 1 BTC kaç <currency>? Birden fazla borsadan alır, MEDYAN döner.
 * Tek bir borsa çökse/saçmalasa bile fiyat doğru kalır.
 *
 * @return array{rate:float, sources:array<string,float>}|null
 */
function sf_pay_get_btc_rate(string $currency = 'EUR'): ?array
{
    return sf_pay_get_rate('BTC', $currency);
}

/**
 * 1 <coin> kaç <currency>? Birden fazla borsadan alır, MEDYAN döner.  (N1a)
 * Tek bir borsa çökse/saçmalasa bile fiyat doğru kalır.
 *
 * @return array{rate:float, sources:array<string,float>}|null
 */
function sf_pay_get_rate(string $coin, string $currency = 'EUR'): ?array
{
    $coin = strtoupper($coin);
    $cur  = strtoupper($currency);
    $lc   = strtolower($currency);

    // Borsa/servis başına coin kimlikleri — yeni coin eklerken tek yer burası.
    $ids = [
        'BTC' => ['gecko' => 'bitcoin',  'sym' => 'BTC', 'kraken' => 'XBT', 'cap' => 'bitcoin',  'stamp' => 'btc'],
        'LTC' => ['gecko' => 'litecoin', 'sym' => 'LTC', 'kraken' => 'LTC', 'cap' => 'litecoin', 'stamp' => 'ltc'],
    ];
    if (!isset($ids[$coin])) {
        return null;
    }
    $id = $ids[$coin];

    $sources = [
        'coingecko' => function () use ($lc, $id) {
            $d = sf_pay_http_json("https://api.coingecko.com/api/v3/simple/price?ids={$id['gecko']}&vs_currencies={$lc}");
            return isset($d[$id['gecko']][$lc]) ? (float) $d[$id['gecko']][$lc] : null;
        },
        'binance' => function () use ($cur, $id) {
            $d = sf_pay_http_json("https://api.binance.com/api/v3/ticker/price?symbol={$id['sym']}{$cur}");
            return isset($d['price']) ? (float) $d['price'] : null;
        },
        'kraken' => function () use ($cur, $id) {
            $d = sf_pay_http_json("https://api.kraken.com/0/public/Ticker?pair={$id['kraken']}{$cur}");
            if (!isset($d['result']) || !is_array($d['result'])) return null;
            $first = reset($d['result']);
            return isset($first['c'][0]) ? (float) $first['c'][0] : null;
        },
        'coinbase' => function () use ($cur, $id) {
            $d = sf_pay_http_json("https://api.coinbase.com/v2/exchange-rates?currency={$id['sym']}");
            return isset($d['data']['rates'][$cur]) ? (float) $d['data']['rates'][$cur] : null;
        },
        'bitstamp' => function () use ($lc, $id) {
            $d = sf_pay_http_json("https://www.bitstamp.net/api/v2/ticker/{$id['stamp']}{$lc}/");
            return isset($d['last']) ? (float) $d['last'] : null;
        },
        'coincap' => function () use ($cur, $id) {
            $d = sf_pay_http_json("https://api.coincap.io/v2/assets/{$id['cap']}");
            if (!isset($d['data']['priceUsd'])) return null;
            $usd = (float) $d['data']['priceUsd'];
            if ($cur === 'USD') return $usd;
            $fx = sf_pay_http_json("https://api.coincap.io/v2/rates/{$cur}"); // USD → cur
            return isset($fx['data']['rateUsd']) && (float) $fx['data']['rateUsd'] > 0
                ? $usd / (float) $fx['data']['rateUsd']
                : null;
        },
    ];

    $rates = [];
    foreach ($sources as $name => $fn) {
        try {
            $v = $fn();
            if (is_float($v) && $v > 0) {
                $rates[$name] = $v;
            }
        } catch (Throwable $e) {
            // kaynak atlanır
        }
    }

    if (!$rates) {
        sf_log_game_event('btc.rate_all_failed', ['coin' => $coin, 'currency' => $cur]);
        return null;
    }

    // Aykırı değer koruması: medyan
    $vals = array_values($rates);
    sort($vals);
    $n   = count($vals);
    $mid = intdiv($n, 2);
    $median = ($n % 2 === 0) ? ($vals[$mid - 1] + $vals[$mid]) / 2 : $vals[$mid];

    return ['rate' => $median, 'sources' => $rates];
}

/* ─────────────────────── BLOCKCHAIN (çoklu sağlayıcı, sırayla) ─────────────────────── */

/**
 * Adrese gelen toplam tutarı (satoshi) ve onay sayısını döner.
 * Sağlayıcılar sırayla denenir; ilk sağlıklı yanıt kullanılır.
 *
 * @return array{received:int, confirmations:int, provider:string}|null
 */
function sf_pay_check_address(string $address, string $coin = 'BTC'): ?array
{
    if (strtoupper($coin) === 'LTC') {
        return sf_pay_check_address_ltc($address);
    }

    $providers = [
        // mempool.space
        'mempool.space' => function () use ($address) {
            $d = sf_pay_http_json("https://mempool.space/api/address/{$address}");
            if (!isset($d['chain_stats'], $d['mempool_stats'])) return null;
            $confirmed = (int) $d['chain_stats']['funded_txo_sum'];
            $pending   = (int) $d['mempool_stats']['funded_txo_sum'];
            if ($confirmed <= 0) {
                return ['received' => $pending, 'confirmations' => 0];
            }
            $txs = sf_pay_http_json("https://mempool.space/api/address/{$address}/txs");
            $tip = sf_pay_http_num('https://mempool.space/api/blocks/tip/height');
            $conf = 0;
            if (is_array($txs) && isset($txs[0]['status']['block_height']) && $tip !== null) {
                $conf = max(0, $tip - ((int) $txs[0]['status']['block_height']) + 1);
            } elseif (is_array($txs) && !empty($txs[0]['status']['confirmed'])) {
                $conf = 1; // tip alınamadı → en az 1 onay olduğu kesin
            }
            return ['received' => $confirmed + $pending, 'confirmations' => $conf];
        },
        // blockstream.info (mempool ile aynı API şeması)
        'blockstream.info' => function () use ($address) {
            $d = sf_pay_http_json("https://blockstream.info/api/address/{$address}");
            if (!isset($d['chain_stats'], $d['mempool_stats'])) return null;
            $confirmed = (int) $d['chain_stats']['funded_txo_sum'];
            $pending   = (int) $d['mempool_stats']['funded_txo_sum'];
            if ($confirmed <= 0) {
                return ['received' => $pending, 'confirmations' => 0];
            }
            $txs = sf_pay_http_json("https://blockstream.info/api/address/{$address}/txs");
            $tip = sf_pay_http_num('https://blockstream.info/api/blocks/tip/height');
            $conf = 0;
            if (is_array($txs) && isset($txs[0]['status']['block_height']) && $tip !== null) {
                $conf = max(0, $tip - ((int) $txs[0]['status']['block_height']) + 1);
            } elseif (is_array($txs) && !empty($txs[0]['status']['confirmed'])) {
                $conf = 1; // tip alınamadı → en az 1 onay olduğu kesin
            }
            return ['received' => $confirmed + $pending, 'confirmations' => $conf];
        },
        // blockchain.info
        'blockchain.info' => function () use ($address) {
            $d = sf_pay_http_json("https://blockchain.info/rawaddr/{$address}?limit=1");
            if (!isset($d['total_received'])) return null;
            $conf = 0;
            if (!empty($d['txs'][0]['block_height']) && !empty($d['n_tx'])) {
                $tipData = sf_pay_http_json('https://blockchain.info/latestblock');
                if (isset($tipData['height'])) {
                    $conf = max(0, ((int) $tipData['height']) - ((int) $d['txs'][0]['block_height']) + 1);
                }
            }
            return ['received' => (int) $d['total_received'], 'confirmations' => $conf];
        },
        // blockcypher
        'blockcypher' => function () use ($address) {
            $d = sf_pay_http_json("https://api.blockcypher.com/v1/btc/main/addrs/{$address}/balance");
            if (!isset($d['total_received'])) return null;
            $conf = ((int) ($d['unconfirmed_balance'] ?? 0)) > 0 ? 0 : 1;
            if (isset($d['final_n_tx'], $d['n_tx']) && (int) $d['n_tx'] > 0) {
                $full = sf_pay_http_json("https://api.blockcypher.com/v1/btc/main/addrs/{$address}?limit=1");
                if (isset($full['txrefs'][0]['confirmations'])) {
                    $conf = (int) $full['txrefs'][0]['confirmations'];
                }
            }
            return ['received' => (int) $d['total_received'], 'confirmations' => $conf];
        },
        // bitaps
        'bitaps' => function () use ($address) {
            $d = sf_pay_http_json("https://api.bitaps.com/btc/v1/blockchain/address/state/{$address}");
            if (!isset($d['data']['receivedAmount'])) return null;
            return ['received' => (int) $d['data']['receivedAmount'], 'confirmations' => 1];
        },
    ];

    foreach ($providers as $name => $fn) {
        try {
            $r = $fn();
            if (is_array($r) && isset($r['received'])) {
                $r['provider'] = $name;
                return $r;
            }
        } catch (Throwable $e) {
            // sıradaki sağlayıcı
        }
        sf_log_game_event('btc.provider_failed', ['provider' => $name, 'address' => $address]);
    }

    return null;
}

/**
 * LITECOIN zincir sorgusu — çoklu sağlayıcı, sırayla.  (N1a)
 *
 * ⚠️ BTC sağlayıcıları (mempool.space, blockstream, blockchain.info) LTC
 *    BİLMEZ; bu yüzden ayrı liste. Aşağıdakiler CANLI ölçüldü (2026-07-27):
 *      litecoinspace.org → HTTP 200, mempool.space ile AYNI JSON şeması ✅
 *      blockcypher/ltc   → HTTP 200, farklı şema ✅
 *      blockchair        → 430 (IP rate-limit) — yine de son çare olarak dursun
 *      cryptoid          → 403 (Cloudflare)  ✗ eklenmedi
 *      sochain           → 404 (API emekli)  ✗ eklenmedi
 */
function sf_pay_check_address_ltc(string $address): ?array
{
    $providers = [
        // litecoinspace.org — mempool.space çatallaması, şema BİREBİR aynı.
        'litecoinspace' => function () use ($address) {
            $d = sf_pay_http_json("https://litecoinspace.org/api/address/{$address}");
            if (!isset($d['chain_stats'], $d['mempool_stats'])) return null;
            $confirmed = (int) $d['chain_stats']['funded_txo_sum'];
            $pending   = (int) $d['mempool_stats']['funded_txo_sum'];
            if ($confirmed <= 0) {
                return ['received' => $pending, 'confirmations' => 0];
            }
            $txs = sf_pay_http_json("https://litecoinspace.org/api/address/{$address}/txs");
            $tip = sf_pay_http_num('https://litecoinspace.org/api/blocks/tip/height');
            $conf = 0;
            if (is_array($txs) && isset($txs[0]['status']['block_height']) && $tip !== null) {
                $conf = max(0, $tip - ((int) $txs[0]['status']['block_height']) + 1);
            } elseif (is_array($txs) && !empty($txs[0]['status']['confirmed'])) {
                $conf = 1; // tip alınamadı → en az 1 onay olduğu kesin
            }
            return ['received' => $confirmed + $pending, 'confirmations' => $conf];
        },
        // blockcypher (ltc/main)
        'blockcypher' => function () use ($address) {
            $d = sf_pay_http_json("https://api.blockcypher.com/v1/ltc/main/addrs/{$address}/balance");
            if (!isset($d['total_received'])) return null;
            $conf = ((int) ($d['unconfirmed_balance'] ?? 0)) > 0 ? 0 : 1;
            if (isset($d['n_tx']) && (int) $d['n_tx'] > 0) {
                $full = sf_pay_http_json("https://api.blockcypher.com/v1/ltc/main/addrs/{$address}?limit=1");
                if (isset($full['txrefs'][0]['confirmations'])) {
                    $conf = (int) $full['txrefs'][0]['confirmations'];
                }
            }
            return ['received' => (int) $d['total_received'], 'confirmations' => $conf];
        },
        // blockchair (kota sınırlı — yalnız son çare)
        'blockchair' => function () use ($address) {
            $d = sf_pay_http_json("https://api.blockchair.com/litecoin/dashboards/address/{$address}");
            $a = $d['data'][$address]['address'] ?? null;
            if (!is_array($a) || !isset($a['received'])) return null;
            $unconf = (int) ($a['unspent_output_count'] ?? 0);
            return ['received' => (int) $a['received'], 'confirmations' => $unconf >= 0 ? 1 : 0];
        },
    ];

    foreach ($providers as $name => $fn) {
        try {
            $r = $fn();
            if (is_array($r) && isset($r['received'])) {
                $r['provider'] = $name;
                return $r;
            }
        } catch (Throwable $e) {
            // sıradaki sağlayıcı
        }
        sf_log_game_event('ltc.provider_failed', ['provider' => $name, 'address' => $address]);
    }

    return null;
}

/* ───────────────────────────── SİPARİŞ YÖNETİMİ ───────────────────────────── */

function sf_pay_ensure_schema(PDO $db): void
{
    try {
        $db->exec(
            "CREATE TABLE IF NOT EXISTS shop_orders (
                id INT AUTO_INCREMENT PRIMARY KEY,
                player_id INT NOT NULL,
                article_identifier VARCHAR(191) NOT NULL,
                address VARCHAR(128) NOT NULL,
                addr_index INT NOT NULL,
                fiat_amount DECIMAL(12,2) NOT NULL DEFAULT 0,
                fiat_currency VARCHAR(8) NOT NULL DEFAULT 'EUR',
                btc_amount DECIMAL(16,8) NOT NULL DEFAULT 0,
                satoshi BIGINT NOT NULL DEFAULT 0,
                rate DECIMAL(16,2) NOT NULL DEFAULT 0,
                content_json TEXT NOT NULL,
                status VARCHAR(32) NOT NULL DEFAULT 'pending',
                confirmations INT NOT NULL DEFAULT 0,
                received_satoshi BIGINT NOT NULL DEFAULT 0,
                created_at BIGINT NOT NULL DEFAULT 0,
                expires_at BIGINT NOT NULL DEFAULT 0,
                granted_at BIGINT NOT NULL DEFAULT 0,
                last_checked BIGINT NOT NULL DEFAULT 0,
                buyer_name VARCHAR(120) NOT NULL DEFAULT '',
                buyer_email VARCHAR(191) NOT NULL DEFAULT '',
                buyer_contact VARCHAR(191) NOT NULL DEFAULT '',
                fulfilment_status VARCHAR(32) NOT NULL DEFAULT '',
                admin_note VARCHAR(500) NOT NULL DEFAULT '',
                contacted_at BIGINT NOT NULL DEFAULT 0,
                UNIQUE KEY uniq_address (address),
                KEY idx_player (player_id),
                KEY idx_status (status)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"
        );
        // Eski kurulumlar için (tablo zaten varsa) kolonu ekle — hata verirse zaten vardır.
        try { $db->exec("ALTER TABLE shop_orders ADD COLUMN last_checked BIGINT NOT NULL DEFAULT 0"); } catch (Throwable $e) {}
        // ── N1a: coin desteği ────────────────────────────────────────────────
        // `coin` = BTC | LTC. Tutar kolonları (btc_amount/satoshi/received_satoshi)
        // COIN-BAĞIMSIZ kullanılır: ikisinin de en küçük birimi 1e-8.
        try { $db->exec("ALTER TABLE shop_orders ADD COLUMN coin VARCHAR(8) NOT NULL DEFAULT 'BTC'"); } catch (Throwable $e) {}
        try { $db->exec("ALTER TABLE shop_orders ADD INDEX idx_coin (coin)"); } catch (Throwable $e) {}
        try { $db->exec("ALTER TABLE shop_orders ADD COLUMN buyer_name VARCHAR(120) NOT NULL DEFAULT ''"); } catch (Throwable $e) {}
        try { $db->exec("ALTER TABLE shop_orders ADD COLUMN buyer_email VARCHAR(191) NOT NULL DEFAULT ''"); } catch (Throwable $e) {}
        try { $db->exec("ALTER TABLE shop_orders ADD COLUMN buyer_contact VARCHAR(191) NOT NULL DEFAULT ''"); } catch (Throwable $e) {}
        try { $db->exec("ALTER TABLE shop_orders ADD COLUMN fulfilment_status VARCHAR(32) NOT NULL DEFAULT ''"); } catch (Throwable $e) {}
        try { $db->exec("ALTER TABLE shop_orders ADD COLUMN admin_note VARCHAR(500) NOT NULL DEFAULT ''"); } catch (Throwable $e) {}
        try { $db->exec("ALTER TABLE shop_orders ADD COLUMN contacted_at BIGINT NOT NULL DEFAULT 0"); } catch (Throwable $e) {}

        // ── N1a: adres index sayacı (HD cüzdan "gap limit" koruması) ─────────
        // ⚠️ SORUN: adres index'i sipariş ID'sine (AUTO_INCREMENT) bağlıydı. Bu,
        //    adres tekrarını önlüyordu ama index'leri SEYREK yapıyordu (canlı:
        //    42 sipariş, en büyük ID 126 → 84 boşluk). HD cüzdanlar ardışık ~20
        //    boş adres görünce taramayı durdurur (gap limit) ⇒ index 107'ye gelen
        //    GERÇEK ÖDEME cüzdanda GÖRÜNMEZ (para kaybolmaz, türetilebilir; ama
        //    sahibi göremez). Coin başına YOĞUN ve MONOTON sayaç bunu çözer:
        //    boşluk yok (gap limit güvenli) + asla tekrar yok (adres gizliliği).
        $db->exec(
            "CREATE TABLE IF NOT EXISTS shop_addr_seq (
                coin VARCHAR(8) NOT NULL PRIMARY KEY,
                next_index INT NOT NULL DEFAULT 0
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"
        );
    } catch (Throwable $e) {
        sf_log_game_event('btc.schema_error', ['message' => $e->getMessage()]);
    }
}

/**
 * Coin için SIRADAKI adres index'ini atomik olarak ayırır.
 *
 * Garantiler:
 *  · YOĞUN — boşluk bırakmaz (cüzdanın gap limit'ini aşmaz).
 *  · MONOTON — daha önce kullanılmış hiçbir index'i tekrar vermez
 *    (ilk çağrıda o coin'in mevcut MAX(addr_index)+1'inden başlatılır; böylece
 *     ID tabanlı eski siparişlerin adresleri ASLA tekrar kullanılmaz).
 */
function sf_pay_next_addr_index(PDO $db, string $coin): int
{
    $coin = strtoupper($coin);

    // Sayaç yoksa: o coin'in bugüne kadarki en büyük index'inin BİR fazlasından başlat.
    $seed = $db->prepare("SELECT COALESCE(MAX(addr_index), -1) + 1 FROM shop_orders WHERE coin = :c");
    $seed->execute([':c' => $coin]);
    $start = (int) $seed->fetchColumn();

    $db->prepare("INSERT IGNORE INTO shop_addr_seq (coin, next_index) VALUES (:c, :n)")
       ->execute([':c' => $coin, ':n' => $start]);

    // Atomik artır ve ayrılan değeri geri oku (LAST_INSERT_ID hilesi: tek sorguda kilit).
    $db->prepare("UPDATE shop_addr_seq SET next_index = LAST_INSERT_ID(next_index) + 1 WHERE coin = :c")
       ->execute([':c' => $coin]);
    $index = (int) $db->query("SELECT LAST_INSERT_ID()")->fetchColumn();

    // Emniyet: sayaç bir şekilde geride kaldıysa (elle müdahale, eski kayıt) ileri sar.
    if ($index < $start) {
        $db->prepare("UPDATE shop_addr_seq SET next_index = :n WHERE coin = :c")
           ->execute([':n' => $start + 1, ':c' => $coin]);
        $index = $start;
    }
    return $index;
}

// Called by the per-world CLI worker. Never query external providers under a gameplay lock.
function sf_pay_poll_pending(PDO $db): void
{
    if (!sf_pay_enabled_coins()) return;
    foreach (sf_pay_claim_due_orders($db) as $id) {
        try { sf_pay_check_order($db, $id); }
        catch (Throwable $e) { error_log("Order $id check deferred: " . $e->getMessage()); }
    }
}

function sf_pay_claim_due_orders(PDO $db): Generator
{
    $pending = $db->prepare("SELECT id FROM shop_orders WHERE granted_at = 0
        AND status IN ('pending','unconfirmed','confirming','underpaid')
        AND satoshi > 0 AND LEFT(address, 8) <> 'pending_'
        AND (expires_at > ? OR status IN ('unconfirmed','confirming')) AND last_checked < ?
        ORDER BY last_checked, id LIMIT 20");
    $pending->execute([time(), time() - 60]);
    $claim = $db->prepare('UPDATE shop_orders SET last_checked = ? WHERE id = ? AND granted_at = 0 AND last_checked < ?');
    foreach ($pending->fetchAll(PDO::FETCH_COLUMN) as $id) {
        $claim->execute([time(), $id, time() - 60]);
        if ($claim->rowCount() === 1) yield (int) $id;
    }
}

/**
 * ADRES INDEX'İ — üç kuşaklık kısa tarihçe (aynı hatayı tekrarlamamak için):
 *  1. `MAX(addr_index)+1` → sipariş silinince index tekrar kullanılıyordu; AYNI adres
 *     iki siparişe düşebiliyordu (yanlış siparişe ödeme + adres tekrarı = gizlilik).
 *  2. `index = sipariş ID` → tekrar riski bitti ama index'ler SEYREK kaldı
 *     (canlıda 42 sipariş / en büyük ID 126). HD cüzdanlar ardışık ~20 kullanılmamış
 *     adresten sonra taramayı durdurur (gap limit) ⇒ gelen gerçek ödeme cüzdanda
 *     GÖRÜNMEZ olurdu.
 *  3. ŞİMDİ: coin başına atomik, yoğun ve monoton sayaç — `sf_pay_next_addr_index()`.
 *     Ne boşluk bırakır ne de tekrar eder.
 */

/**
 * Yeni ödeme siparişi: adres üretir, kuru sabitler, DB'ye yazar.
 * @return array|null Sipariş satırı
 */
function sf_pay_create_order(PDO $db, int $playerId, array $article, array $price, array $content, string $coin = '', array $buyer = []): ?array
{
    $cfg = sf_pay_config();
	$identifier = strtolower(trim((string) ($article['identifier'] ?? '')));
	$isSourceFiles = $identifier === 'source-files';
	if ($isSourceFiles) {
		$isSourceFiles = false;
		foreach ($content as $row) {
			if (is_array($row) && strtolower((string) ($row['type'] ?? '')) === 'source_files') {
				$isSourceFiles = true;
				break;
			}
		}
	}

    if ($playerId <= 0 && !$isSourceFiles) {
        return null;
    }
	$buyerName = trim((string) ($buyer['name'] ?? ''));
	$buyerEmail = trim((string) ($buyer['email'] ?? ''));
	$buyerContact = trim((string) ($buyer['contact'] ?? ''));
	if ($isSourceFiles && (
		mb_strlen($buyerName) < 2 || mb_strlen($buyerName) > 120
		|| mb_strlen($buyerEmail) > 191 || !filter_var($buyerEmail, FILTER_VALIDATE_EMAIL)
		|| mb_strlen($buyerContact) > 191
	)) return null;

    $fiat = round(((int) ($price['amount'] ?? 0)) / 100, 2);
    $cur  = strtoupper((string) ($price['currency'] ?? 'EUR'));
    if ($fiat <= 0) {
        return null;
    }

    // ── N1a/N1b: hangi ödeme yöntemi? ─────────────────────────────────────────
    // Coin AÇIKÇA verilmişse o kullanılır. Verilmemişse yöntem SAYISINA bakılır:
    //   · tek yöntem ve o bir coin → hemen atanır (BTC-only davranışı AYNEN korunur)
    //   · birden çok yöntem       → sipariş 'choosing' durumunda açılır; adres/kur/
    //     tutar HENÜZ YOK. Oyuncu ödeme ekranında seçer → sf_pay_assign_coin()
    //     (veya hediye kartı sayfasına gider). Seçim ekranında terk edilen sipariş
    //     HD index HARCAMAZ.
    //   · hiç coin yok ama hediye kartı açık → yine 'choosing' (ekran yalnız
    //     hediye kartı karosunu gösterir). Aksi halde satın alma REDDEDİLİRDİ.
    // ⚠️ YENİ SİPARİŞ → `offerable`: yetkilinin panelden gizlediği yöntem burada
    //    seçilemez. (Zaten açılmış siparişlerin takibi `enabled` kümesiyle sürer.)
    $enabled = sf_pay_offerable_coins();
    $methods = sf_pay_method_count();
    if ($methods === 0) {
        return null; // hiçbir ödeme yöntemi açık değil
    }

    if ($coin === '' && ($methods > 1 || !$enabled)) {
        $deferred = true;
        $coin     = '';
        $coinCfg  = null;
        $rate     = null;
        $btc      = 0.0;
        $satoshi  = 0;
    } else {
        $deferred = false;
        $coin     = $coin !== '' ? strtoupper($coin) : (string) array_key_first($enabled);
        $coinCfg  = sf_pay_coin($coin);
        if ($coinCfg === null || !$coinCfg['enabled'] || $coinCfg['zpub'] === ''
            || sf_pay_method_hidden($coin)) {
            return null;
        }

        $rate = sf_pay_get_rate($coin, $cur);
        if ($rate === null) {
            return null; // hiçbir kur kaynağı yanıt vermedi → sipariş açma
        }

        $btc     = round($fiat / $rate['rate'], 8);
        $satoshi = (int) round($btc * 100000000);
        if ($satoshi <= 0) {
            return null;
        }
    }

    sf_pay_ensure_schema($db);
    foreach ($content as $item) {
        if (strtolower((string) ($item['type'] ?? '')) === 'premium') {
            sf_premium_ensure_schema($db);
            break;
        }
    }

    try {
        $now = time();

        // 1) Önce siparişi geçici adresle aç → benzersiz ID al.
        //    Geçici adres rastgele: `address` UNIQUE olduğu için iki eşzamanlı
        //    sipariş çakışmasın.
        $tmpAddr = 'pending_' . bin2hex(random_bytes(12));
        $stmt = $db->prepare(
            'INSERT INTO shop_orders
             (player_id, article_identifier, coin, address, addr_index, fiat_amount, fiat_currency,
              btc_amount, satoshi, rate, content_json, status, created_at, expires_at,
              buyer_name, buyer_email, buyer_contact, fulfilment_status)
             VALUES (:pid,:aid,:coin,:addr,:idx,:fiat,:cur,:btc,:sat,:rate,:content,:st,:now,:exp,
                     :buyer_name,:buyer_email,:buyer_contact,:fulfilment_status)'
        );
        $stmt->execute([
            ':pid'     => $playerId,
            ':aid'     => (string) ($article['identifier'] ?? ''),
            ':coin'    => $coin,
            ':addr'    => $tmpAddr,
            ':idx'     => -1,
            ':fiat'    => $fiat,
            ':cur'     => $cur,
            ':btc'     => $btc,
            ':sat'     => $satoshi,
            ':rate'    => $deferred ? 0 : $rate['rate'],
            ':content' => json_encode($content, JSON_UNESCAPED_UNICODE),
            ':st'      => $deferred ? 'choosing' : 'pending',
            ':now'     => $now,
            // Seçim bekleyen siparişte fatura saati HENÜZ başlamaz; kur da
            // kilitlenmediği için erken sayaç yanlış olurdu. Seçim ekranının
            // kendi ömrü: bol bir tavan (assign anında gerçek süreye çekilir).
            ':exp'     => $now + (($deferred ? max(120, $cfg['invoice_minutes']) : $cfg['invoice_minutes']) * 60),
			':buyer_name' => mb_substr($buyerName, 0, 120),
			':buyer_email' => mb_substr($buyerEmail, 0, 191),
			':buyer_contact' => mb_substr($buyerContact, 0, 191),
			':fulfilment_status' => $isSourceFiles ? 'awaiting_payment' : '',
        ]);

        $id = (int) $db->lastInsertId();

        if ($deferred) {
            sf_log_game_event('pay.order_created', [
                'order'   => $id,
                'player'  => $playerId,
                'coin'    => '(choosing)',
                'article' => $article['identifier'] ?? '',
                'fiat'    => $fiat . ' ' . $cur,
                'options' => implode(',', array_keys($enabled)),
            ]);
            return sf_pay_get_order($db, $id);
        }

        // 2) Alıcı adresini türet ve siparişe yaz.
        //    ⚠️ Index artık sipariş ID'si DEĞİL, coin başına YOĞUN sayaç
        //    (`sf_pay_next_addr_index`) — bkz. aşağıdaki tarihçe notu.
        $index   = sf_pay_next_addr_index($db, $coin);
        $address = sf_btc_address_from_zpub($coinCfg['zpub'], $index, 0, $coinCfg['hrp']);
        $db->prepare('UPDATE shop_orders SET address = :a, addr_index = :i WHERE id = :id')
           ->execute([':a' => $address, ':i' => $index, ':id' => $id]);
        sf_log_game_event('pay.order_created', [
            'order'   => $id,
            'player'  => $playerId,
            'coin'    => $coin,
            'article' => $article['identifier'] ?? '',
            'address' => $address,
            'index'   => $index,
            'fiat'    => $fiat . ' ' . $cur,
            'amount'  => $btc,
            'rate'    => $rate['rate'],
            'rate_sources' => $rate['sources'],
        ]);

        return sf_pay_get_order($db, $id);
    } catch (Throwable $e) {
        sf_log_game_event('btc.order_create_failed', ['message' => $e->getMessage()]);
        return null;
    }
}

function sf_pay_get_order(PDO $db, int $orderId): ?array
{
    try {
        $stmt = $db->prepare('SELECT * FROM shop_orders WHERE id = :id LIMIT 1');
        $stmt->execute([':id' => $orderId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    } catch (Throwable $e) {
        return null;
    }
}

/**
 * Sipariş bağlantı/istek jetonu (HMAC) — TEK KAYNAK.
 *
 * ⚠️ Taban `id|created_at`, `id.address` DEĞİL (N1a). Sebep: coin seçimi
 *    yapılınca adres DEĞİŞİYOR; adres tabanlı jeton o anda geçersizleşir ve
 *    açık ödeme ekranı 403 alırdı. `created_at` sipariş boyunca sabittir.
 *    req.php · pay.php · status.php · cancel.php hepsi bu fonksiyonu kullanır.
 */
function sf_pay_token(array $order): string
{
    return substr(
        hash_hmac(
            'sha256',
            (string) ($order['id'] ?? 0) . '|' . (string) ($order['created_at'] ?? 0),
            (string) ($GLOBALS['cpSalt'] ?? 'sf')
        ),
        0,
        16
    );
}

/** Jeton doğrulama (sabit zamanlı). */
function sf_pay_check_token(array $order, string $token): bool
{
    return $token !== '' && hash_equals(sf_pay_token($order), $token);
}

/**
 * Sipariş henüz coin seçimi bekliyor mu? (birden çok coin açıkken)
 * Bu durumda adres/kur/tutar HENÜZ YOK — ekran seçim sunar.
 */
function sf_pay_order_needs_coin(array $order): bool
{
    return (string) ($order['status'] ?? '') === 'choosing';
}

/** Public landing product: paid first, then fulfilled by private admin contact. */
function sf_pay_order_is_source_files(array $order): bool
{
	if (strtolower((string) ($order['article_identifier'] ?? '')) !== 'source-files') return false;
	$content = json_decode((string) ($order['content_json'] ?? ''), true);
	foreach (is_array($content) ? $content : [] as $row) {
		if (is_array($row) && strtolower((string) ($row['type'] ?? '')) === 'source_files') return true;
	}
	return false;
}

/**
 * Sipariş HEDİYE KARTI yoluna girdi mi? (N1b)
 *
 * Bu durumda zincire hiç bakılmaz: ödeme kripto ile değil, yetkilinin
 * doğruladığı Rewarble koduyla yapılır. İçeriği `sf_rw_approve()` verir —
 * `sf_pay_grant_order()` DEĞİL. Bu ayrım ÇİFT TESLİMİ imkânsız kılar.
 */
function sf_pay_order_is_giftcard(array $order): bool
{
    return (string) ($order['status'] ?? '') === 'giftcard';
}

/**
 * Siparişi hediye kartı yoluna alır (adres/kur türetilmez, HD index harcanmaz).
 * `choosing` durumundan geri dönülebilir olsun diye yalnızca oradan geçilir.
 */
function sf_pay_mark_giftcard(PDO $db, int $orderId): bool
{
    try {
        $st = $db->prepare(
            "UPDATE shop_orders SET status = 'giftcard'
              WHERE id = :id AND status IN ('choosing', 'giftcard')"
        );
        $st->execute([':id' => $orderId]);
        return $st->rowCount() > 0
            || sf_pay_order_is_giftcard((array) (sf_pay_get_order($db, $orderId) ?? []));
    } catch (Throwable $e) {
        return false;
    }
}

/**
 * Coin seçimini uygular: kuru kilitler, adresi türetir, faturayı başlatır.
 *
 * Neden ayrı adım: adres YALNIZCA coin seçildikten sonra türetilir. Sipariş
 * seçim ekranında terk edilirse hiçbir HD index harcanmaz → cüzdanın gap
 * limit'i gereksiz yere zorlanmaz.
 *
 * @return array|null Güncellenmiş sipariş; geçersiz coin/durumda null.
 */
function sf_pay_assign_coin(PDO $db, int $orderId, string $coin): ?array
{
    $order = sf_pay_get_order($db, $orderId);
    if ($order === null) {
        return null;
    }

    // Zaten atanmışsa: aynı coin ise mevcut siparişi döndür (idempotent, çift
    // tıklama zararsız); farklı coin isteniyorsa REDDET — adres değişirse
    // oyuncunun o an gönderdiği para yanlış adrese gidebilir.
    if (!sf_pay_order_needs_coin($order)) {
        return strtoupper((string) $order['coin']) === strtoupper($coin) ? $order : null;
    }

    $coin    = strtoupper(trim($coin));
    $coinCfg = sf_pay_coin($coin);
    // Gizlenmis yontem SECILEMEZ. Bu dal yalniz HENUZ coin atanmamis siparise
    // ulasir (ustteki erken donus) → odemesi baslamis siparis etkilenmez.
    if ($coinCfg === null || !$coinCfg['enabled'] || $coinCfg['zpub'] === ''
        || sf_pay_method_hidden($coin)) {
        return null;
    }

    $cfg  = sf_pay_config();
    $fiat = (float) $order['fiat_amount'];
    $cur  = strtoupper((string) $order['fiat_currency']);

    $rate = sf_pay_get_rate($coin, $cur);
    if ($rate === null) {
        return null; // kur alınamadı → seçimi uygulama, oyuncu tekrar deneyebilir
    }

    $amount  = round($fiat / $rate['rate'], 8);
    $satoshi = (int) round($amount * 100000000);
    if ($satoshi <= 0) {
        return null;
    }

    try {
        $now     = time();
        $index   = sf_pay_next_addr_index($db, $coin);
        $address = sf_btc_address_from_zpub($coinCfg['zpub'], $index, 0, $coinCfg['hrp']);

        $db->prepare(
            'UPDATE shop_orders
                SET coin = :coin, address = :addr, addr_index = :idx,
                    btc_amount = :amt, satoshi = :sat, rate = :rate,
                    status = :st, expires_at = :exp
              WHERE id = :id AND status = :cur'
        )->execute([
            ':coin' => $coin,
            ':addr' => $address,
            ':idx'  => $index,
            ':amt'  => $amount,
            ':sat'  => $satoshi,
            ':rate' => $rate['rate'],
            ':st'   => 'pending',
            // Fatura ömrü SEÇİMDEN itibaren başlar: kur da bu anda kilitlendi.
            ':exp'  => $now + ($cfg['invoice_minutes'] * 60),
            ':id'   => $orderId,
            ':cur'  => 'choosing',
        ]);

        sf_log_game_event('pay.coin_assigned', [
            'order'   => $orderId,
            'coin'    => $coin,
            'address' => $address,
            'index'   => $index,
            'amount'  => $amount,
            'rate'    => $rate['rate'],
            'rate_sources' => $rate['sources'],
        ]);

        return sf_pay_get_order($db, $orderId);
    } catch (Throwable $e) {
        sf_log_game_event('pay.coin_assign_failed', ['order' => $orderId, 'coin' => $coin, 'message' => $e->getMessage()]);
        return null;
    }
}

/**
 * Siparişi zincirden doğrular; yeterli onay varsa içeriği verir (idempotent).
 * @return array{status:string, confirmations:int, received:int, required:int, granted:bool}
 */
function sf_pay_check_order(PDO $db, int $orderId): array
{
    $cfg   = sf_pay_config();
    $order = sf_pay_get_order($db, $orderId);

    if ($order === null) {
        return ['status' => 'not_found', 'confirmations' => 0, 'received' => 0, 'required' => $cfg['confirmations'], 'granted' => false, 'coin' => ''];
    }

    // ── N1a: siparişin KENDİ coin'i esas alınır ────────────────────────────────
    // Eski (coin kolonu öncesi) kayıtlar 'BTC' varsayılır — DEFAULT 'BTC' zaten
    // ALTER TABLE ile geriye dönük atandı, bu yalnızca ekstra güvence.
    $coin = strtoupper((string) ($order['coin'] ?? '')) ?: 'BTC';
    // Onay eşiği coin'e özel: LTC blogu ~2,5 dk olduğu için daha fazla onay ister.
    $required = (int) (sf_pay_coin($coin)['confirmations'] ?? $cfg['confirmations']);

    if ((int) $order['granted_at'] > 0) {
        return ['status' => 'granted', 'confirmations' => (int) $order['confirmations'], 'received' => (int) $order['received_satoshi'], 'required' => $required, 'granted' => true, 'coin' => $coin];
    }

    // Coin seçilmemişse gerçek adres YOK (`pending_…` yer tutucu) → zincire
    // sorulacak bir şey yok. Sormak, sağlayıcıda anlamsız 404/hata üretirdi.
    // Hediye kartı yolunda da adres yoktur; durumu `status.php` Rewarble
    // kaydından okur (teslimi `sf_rw_approve()` yapar, burası DEĞİL).
    if ($order['status'] === 'cancelled') {
        return ['status' => 'cancelled', 'confirmations' => 0, 'received' => 0, 'required' => $required, 'granted' => false, 'coin' => $coin];
    }
    if (sf_pay_order_needs_coin($order) || sf_pay_order_is_giftcard($order)) {
        $s = sf_pay_order_is_giftcard($order) ? 'giftcard' : 'choosing';
        return ['status' => $s, 'confirmations' => 0, 'received' => 0, 'required' => $required, 'granted' => false, 'coin' => ''];
    }

    $chain = sf_pay_check_address((string) $order['address'], $coin);
    if ($chain === null) {
        // Tüm sağlayıcılar başarısız → durum korunur (para kaybolmaz, tekrar denenir)
        return ['status' => (string) $order['status'], 'confirmations' => (int) $order['confirmations'], 'received' => (int) $order['received_satoshi'], 'required' => $required, 'granted' => false, 'coin' => $coin];
    }

    $received = (int) $chain['received'];
    $conf     = (int) $chain['confirmations'];
    $needed   = (int) $order['satoshi'];
    $minOk    = max(1, (int) floor($needed * (1 - $cfg['tolerance_pct'] / 100)));

    $status = 'pending';
    if ($received > 0) {
        $status = ($received >= $minOk) ? ($conf > 0 ? 'confirming' : 'unconfirmed') : 'underpaid';
    }
    if ((int) $order['expires_at'] > 0 && time() > (int) $order['expires_at'] && $received <= 0) {
        $status = 'expired';
    }

    $granted = false;
    if ($needed > 0 && $received >= $minOk && $conf >= $required) {
        $granted = sf_pay_grant_order($db, $orderId);
        if ($granted) {
            $status = 'granted';
        }
    }

    try {
        $db->prepare("UPDATE shop_orders SET status = IF(granted_at > 0, 'granted', :s),
                confirmations = :c, received_satoshi = :r
                WHERE id = :id AND status <> 'cancelled' AND (granted_at = 0 OR :paid = 1)")
           ->execute([':s' => $status, ':c' => $conf, ':r' => $received, ':id' => $orderId, ':paid' => (int) $granted]);
    } catch (Throwable $e) {
        // non-fatal
    }

    return ['status' => $status, 'confirmations' => $conf, 'received' => $received, 'required' => $required, 'granted' => $granted, 'coin' => $coin];
}

/**
 * Bir siparişin İÇERİĞİNİ oyuncuya teslim eder.
 *
 * ★ AYRI FONKSİYON OLMASININ SEBEBİ: aynı içeriği İKİ yol teslim ediyor —
 *   kripto (`sf_pay_grant_order`) ve **hediye kartı** (`sf_rw_approve`).
 *   Premium eklenirken mantık tek yerde kalsın diye buraya çıkarıldı; aksi
 *   hâlde hediye kartıyla alınan premium sessizce verilmezdi.
 *
 * ⚠️ İŞLEM (transaction) AÇMAZ ve "zaten verildi mi" BAKMAZ — çağıran taraf
 *    ikisini de yapmak zorunda.
 * ⚠️ `$skipMush = true`: hediye kartı akışı mantarı ZATEN kendi dondurduğu
 *    tutardan veriyor; burada tekrar verilirse ÇİFT ÖDEME olur.
 *
 * @return array<int,string> teslim edilenlerin okunur listesi
 */
function sf_pay_deliver_content(PDO $db, int $playerId, array $content, bool $skipMush = false, int $orderId = 0): array
{
    if (!$db->inTransaction() || !$content) throw new RuntimeException('Invalid payment delivery.');
    if ($playerId > 0) {
        $recipient = $db->prepare('SELECT ID FROM players WHERE ID = ? FOR UPDATE');
        $recipient->execute([$playerId]);
        if (!$recipient->fetchColumn()) throw new RuntimeException('Payment recipient no longer exists.');
    }
    $granted = [];
    $mushTypes = ['coins', 'mushroom', 'mushrooms'];

    foreach ($content as $c) {
        if (!is_array($c)) throw new RuntimeException('Invalid order item.');
        $type = strtolower((string) ($c['type'] ?? ''));
        if ($playerId <= 0 && $type !== 'source_files') throw new RuntimeException('Missing recipient.');

        /* ★ PREMIUM — miktar DEĞİL SÜRE taşır (`days`), ve 0 = SÜRESİZ.
           Bu yüzden aşağıdaki "amount <= 0 ise atla" kuralından ÖNCE ele
           alınıyor; sonra ele alınsaydı süresiz premium hiç verilmezdi. */
        if ($type === 'premium') {
            $days = max(0, (int) ($c['days'] ?? $c['amount'] ?? 0));
            sf_premium_grant($db, $playerId, $days);
            $granted[] = $days > 0 ? ('Premium ' . $days . ' days') : 'Premium (lifetime)';
            continue;
        }

        $amount = max(0, (int) ($c['amount'] ?? 0)) + max(0, (int) ($c['bonus'] ?? 0));
        if ($amount <= 0) throw new RuntimeException('Invalid order quantity.');
        if ($skipMush && in_array($type, $mushTypes, true)) { continue; }

        if ($type === 'source_files') {
            $granted[] = 'source files (manual contact pending)';
            continue;
        }
        [$column, $units, $label] = match ($type) {
            'coins', 'mushroom', 'mushrooms' => ['mush', $amount, 'mushrooms'],
            'gold', 'silver' => ['silver', $amount * 100, 'gold'],
            'hourglasses', 'hourglass' => ['hourglass', $amount, 'hourglasses'],
            'lucky_coins', 'luckycoin' => ['luckycoin', $amount, 'lucky coins'],
            default => throw new RuntimeException('Unsupported order item.'),
        };
        $credit = $db->prepare("UPDATE players SET $column = $column + ?, renew = 1 WHERE ID = ?");
        $credit->execute([$units, $playerId]);
        if ($credit->rowCount() !== 1) throw new RuntimeException('Payment credit failed.');
        $granted[] = "$amount $label";
    }
    return $granted;
}

// The caller holds the order row lock. Delivery and the receipt commit together.
function sf_pay_fulfil_locked(PDO $db, array $order, bool $skipMush = false): array
{
    $id = (int) $order['id'];
    $source = sf_pay_order_is_source_files($order);
    if ((int) $order['player_id'] <= 0 && !$source) throw new RuntimeException('Invalid order recipient.');
    $content = json_decode((string) $order['content_json'], true, 512, JSON_THROW_ON_ERROR);
    $granted = sf_pay_deliver_content($db, (int) $order['player_id'], $content, $skipMush, $id);
    $receipt = $db->prepare("UPDATE shop_orders SET status = 'granted', granted_at = ?, fulfilment_status = ?
                             WHERE id = ? AND granted_at = 0");
    $receipt->execute([time(), $source ? 'paid_contact_pending' : '', $id]);
    if ($receipt->rowCount() !== 1) throw new RuntimeException('Order already processed.');
    return $granted;
}

function sf_pay_grant_order(PDO $db, int $orderId): bool
{
	$acExternal = null;
    try {
		// Read only the target before locking the order row. This keeps lock order consistent:
		// player serialization lock first, order transaction second.
		$peek = $db->prepare('SELECT player_id,granted_at FROM shop_orders WHERE id=:id');
		$peek->execute([':id'=>$orderId]);
		$peekOrder = $peek->fetch(PDO::FETCH_ASSOC);
		if (!$peekOrder || (int) $peekOrder['granted_at'] > 0) return false;
		$acExternal = sf_ac_external_begin($db, (int) $peekOrder['player_id'], 'webshop.crypto_grant', ['order_id'=>$orderId]);
        if ((int) $peekOrder['player_id'] > 0 && !$acExternal) return false;
        $db->beginTransaction();

        $stmt = $db->prepare('SELECT * FROM shop_orders WHERE id = :id FOR UPDATE');
        $stmt->execute([':id' => $orderId]);
        $order = $stmt->fetch(PDO::FETCH_ASSOC);

        if (!$order || (int) $order['granted_at'] > 0 || (int) $order['player_id'] !== (int) $peekOrder['player_id']
            || in_array($order['status'], ['giftcard', 'choosing', 'cancelled'], true)) {
            $db->rollBack();
			sf_ac_external_finish($db, $acExternal, 'skipped');
            return false;
        }

        $playerId = (int) $order['player_id'];
        $granted = sf_pay_fulfil_locked($db, $order);
        $db->commit();
		sf_ac_external_finish($db, $acExternal, 'ok');

        sf_log_game_event('btc.order_granted', [
            'order'   => $orderId,
            'player'  => $playerId,
            'address' => $order['address'],
            'granted' => implode(' + ', $granted),
        ]);

        /* ★ DISCORD BILDIRIMI (liste md.20) — commit'ten SONRA.
           ⚠️ Odeme adresi, islem karmasi (txid) ve siparis kimligi GONDERILMEZ;
              yalniz "kim ne aldi". Gizlilik kurali: sf/discord.php basi.
           ⚠️ Fonksiyon her turlu sessiz doner; teslimat bildirime bagli DEGIL. */
        if (function_exists('sf_discord_notify')) {
            $__oyuncu = '';
            try {
                $__q = $db->prepare('SELECT name FROM players WHERE ID = :p');
                $__q->execute([':p' => $playerId]);
                $__oyuncu = (string) $__q->fetchColumn();
            } catch (Throwable $e) { /* ad okunamazsa bos gecer */ }
            sf_discord_notify('purchase', 'Satin alma tamamlandi', [
                'Oyuncu'  => $__oyuncu !== '' ? $__oyuncu : ('#' . $playerId),
                'Icerik'  => implode(' + ', $granted),
                'Yontem'  => strtoupper((string) ($order['coin'] ?? 'kripto')),
            ], 0x2ECC71);
        }
        return true;
    } catch (Throwable $e) {
        if ($db->inTransaction()) {
            $db->rollBack();
        }
		sf_ac_external_finish($db, $acExternal, 'failed');
        sf_log_game_event('btc.grant_failed', ['order' => $orderId, 'message' => $e->getMessage()]);
        return false;
    }
}
