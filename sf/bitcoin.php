<?php
/**
 * sf/bitcoin.php — Bitcoin adres türetme (BIP32 / BIP84 / Bech32).
 *
 * Amaç: zpub'dan (K-03) her sipariş için AYRI alıcı adresi üretmek.
 * Harici servise/kütüphaneye bağımlılık YOK; sadece PHP + GMP.
 *
 * GÜVENLİK: Yalnız PUBLIC key (zpub) kullanılır → sunucuda private key HİÇ bulunmaz.
 * Sunucu ele geçse bile paralar çekilemez; sadece adres üretilebilir.
 *
 * Doğrulama: BIP84 resmî test vector'ü ile test edilir (sf_btc_selftest()).
 */

declare(strict_types=1);

/** secp256k1 eğri parametreleri */
function sf_btc_curve(): array
{
    static $c = null;
    if ($c === null) {
        $c = [
            'p'  => gmp_init('FFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFEFFFFFC2F', 16),
            'n'  => gmp_init('FFFFFFFFFFFFFFFFFFFFFFFFFFFFFFFEBAAEDCE6AF48A03BBFD25E8CD0364141', 16),
            'Gx' => gmp_init('79BE667EF9DCBBAC55A06295CE870B07029BFCDB2DCE28D959F2815B16F81798', 16),
            'Gy' => gmp_init('483ADA7726A3C4655DA4FBFC0E1108A8FD17B448A68554199C47D08FFB10D4B8', 16),
        ];
    }
    return $c;
}

/** Eğri üzerinde nokta toplama (affine). null = sonsuzdaki nokta */
function sf_btc_point_add(?array $P, ?array $Q): ?array
{
    if ($P === null) return $Q;
    if ($Q === null) return $P;

    $c = sf_btc_curve();
    $p = $c['p'];

    if (gmp_cmp($P[0], $Q[0]) === 0) {
        if (gmp_cmp(gmp_mod(gmp_add($P[1], $Q[1]), $p), 0) === 0) {
            return null; // P + (-P) = sonsuz
        }
        // ikiye katlama: s = 3x² / 2y
        $num = gmp_mul(3, gmp_powm($P[0], 2, $p));
        $den = gmp_mul(2, $P[1]);
    } else {
        // s = (y2-y1) / (x2-x1)
        $num = gmp_sub($Q[1], $P[1]);
        $den = gmp_sub($Q[0], $P[0]);
    }

    $s  = gmp_mod(gmp_mul($num, gmp_invert(gmp_mod($den, $p), $p)), $p);
    $x3 = gmp_mod(gmp_sub(gmp_sub(gmp_powm($s, 2, $p), $P[0]), $Q[0]), $p);
    $y3 = gmp_mod(gmp_sub(gmp_mul($s, gmp_sub($P[0], $x3)), $P[1]), $p);

    return [$x3, $y3];
}

/** Skaler çarpım (double-and-add) */
function sf_btc_point_mul(GMP $k, array $P): ?array
{
    $R = null;
    $Q = $P;
    $k = gmp_init(gmp_strval($k), 10);

    while (gmp_cmp($k, 0) > 0) {
        if (gmp_testbit($k, 0)) {
            $R = sf_btc_point_add($R, $Q);
        }
        $Q = sf_btc_point_add($Q, $Q);
        $k = gmp_div_q($k, 2);
    }
    return $R;
}

/** Sıkıştırılmış pubkey (33 byte) → [x, y] */
function sf_btc_decompress(string $pub): array
{
    $c      = sf_btc_curve();
    $p      = $c['p'];
    $prefix = ord($pub[0]);
    $x      = gmp_init(bin2hex(substr($pub, 1, 32)), 16);

    // y² = x³ + 7
    $ySq = gmp_mod(gmp_add(gmp_powm($x, 3, $p), 7), $p);
    // p ≡ 3 (mod 4) → y = ySq^((p+1)/4)
    $y = gmp_powm($ySq, gmp_div_q(gmp_add($p, 1), 4), $p);

    $isOdd = gmp_testbit($y, 0);
    if (($prefix === 0x03) !== $isOdd) {
        $y = gmp_sub($p, $y);
    }
    return [$x, $y];
}

/** [x, y] → sıkıştırılmış pubkey (33 byte) */
function sf_btc_compress(array $point): string
{
    $x      = str_pad(gmp_strval($point[0], 16), 64, '0', STR_PAD_LEFT);
    $prefix = gmp_testbit($point[1], 0) ? '03' : '02';
    return hex2bin($prefix . $x);
}

/** Base58 decode */
function sf_btc_base58_decode(string $s): string
{
    $alphabet = '123456789ABCDEFGHJKLMNPQRSTUVWXYZabcdefghijkmnopqrstuvwxyz';
    $num      = gmp_init(0);

    for ($i = 0, $len = strlen($s); $i < $len; $i++) {
        $pos = strpos($alphabet, $s[$i]);
        if ($pos === false) {
            throw new InvalidArgumentException('gecersiz base58 karakteri');
        }
        $num = gmp_add(gmp_mul($num, 58), $pos);
    }

    $hex = gmp_strval($num, 16);
    if (strlen($hex) % 2 !== 0) {
        $hex = '0' . $hex;
    }
    $bin = $hex === '0' ? '' : hex2bin($hex);

    // baştaki '1'ler = 0x00 byte
    for ($i = 0; $i < strlen($s) && $s[$i] === '1'; $i++) {
        $bin = "\x00" . $bin;
    }
    return $bin;
}

/** Extended public key (zpub/xpub) çöz → ['chain' => , 'key' => ] */
function sf_btc_parse_xpub(string $xpub): array
{
    $data = sf_btc_base58_decode(trim($xpub));
    if (strlen($data) !== 82) {
        throw new InvalidArgumentException('gecersiz zpub uzunlugu: ' . strlen($data));
    }

    $payload  = substr($data, 0, 78);
    $checksum = substr($data, 78, 4);
    $calc     = substr(hash('sha256', hash('sha256', $payload, true), true), 0, 4);
    if (!hash_equals($calc, $checksum)) {
        throw new InvalidArgumentException('zpub checksum hatali');
    }

    return [
        'chain' => substr($payload, 13, 32), // chain code
        'key'   => substr($payload, 45, 33), // sıkıştırılmış pubkey
    ];
}

/** BIP32 non-hardened public child derivation */
function sf_btc_derive_child(string $pubKey, string $chainCode, int $index): array
{
    if ($index < 0 || $index >= 0x80000000) {
        throw new InvalidArgumentException('yalnizca non-hardened index');
    }

    $c    = sf_btc_curve();
    $data = $pubKey . pack('N', $index);
    $I    = hash_hmac('sha512', $data, $chainCode, true);
    $IL   = gmp_init(bin2hex(substr($I, 0, 32)), 16);
    $IR   = substr($I, 32, 32);

    if (gmp_cmp($IL, $c['n']) >= 0) {
        throw new RuntimeException('gecersiz child key (IL >= n)');
    }

    // K_i = IL*G + K_par
    $G     = [$c['Gx'], $c['Gy']];
    $point = sf_btc_point_add(sf_btc_point_mul($IL, $G), sf_btc_decompress($pubKey));
    if ($point === null) {
        throw new RuntimeException('gecersiz child key (sonsuz nokta)');
    }

    return ['key' => sf_btc_compress($point), 'chain' => $IR];
}

/** Bech32 checksum yardımcıları (BIP173) */
function sf_btc_bech32_polymod(array $values): int
{
    $gen = [0x3b6a57b2, 0x26508e6d, 0x1ea119fa, 0x3d4233dd, 0x2a1462b3];
    $chk = 1;
    foreach ($values as $v) {
        $b = $chk >> 25;
        $chk = (($chk & 0x1ffffff) << 5) ^ $v;
        for ($i = 0; $i < 5; $i++) {
            if (($b >> $i) & 1) {
                $chk ^= $gen[$i];
            }
        }
    }
    return $chk;
}

function sf_btc_bech32_hrp_expand(string $hrp): array
{
    $out = [];
    for ($i = 0; $i < strlen($hrp); $i++) $out[] = ord($hrp[$i]) >> 5;
    $out[] = 0;
    for ($i = 0; $i < strlen($hrp); $i++) $out[] = ord($hrp[$i]) & 31;
    return $out;
}

function sf_btc_convert_bits(array $data, int $from, int $to, bool $pad = true): array
{
    $acc = 0; $bits = 0; $ret = []; $maxv = (1 << $to) - 1;
    foreach ($data as $value) {
        $acc = ($acc << $from) | $value;
        $bits += $from;
        while ($bits >= $to) {
            $bits -= $to;
            $ret[] = ($acc >> $bits) & $maxv;
        }
    }
    if ($pad && $bits > 0) {
        $ret[] = ($acc << ($to - $bits)) & $maxv;
    }
    return $ret;
}

/** hash160 + witness v0 → bc1... (P2WPKH) */
function sf_btc_encode_p2wpkh(string $pubKey, string $hrp = 'bc'): string
{
    $hash160 = hash('ripemd160', hash('sha256', $pubKey, true), true);
    $data    = array_merge([0], sf_btc_convert_bits(array_values(unpack('C*', $hash160)), 8, 5));

    $values = array_merge(sf_btc_bech32_hrp_expand($hrp), $data, [0, 0, 0, 0, 0, 0]);
    $polymod = sf_btc_bech32_polymod($values) ^ 1;

    $charset = 'qpzry9x8gf2tvdw0s3jn54khce6mua7l';
    $out = $hrp . '1';
    foreach ($data as $d) {
        $out .= $charset[$d];
    }
    for ($i = 0; $i < 6; $i++) {
        $out .= $charset[($polymod >> 5 * (5 - $i)) & 31];
    }
    return $out;
}

/**
 * zpub'dan alıcı adresi üretir: m/<change>/<index> (account-level zpub varsayılır).
 * BIP84 → native segwit.
 *
 * @param string $hrp bech32 insan-okunur ön ek: `bc` = Bitcoin (bc1…),
 *                    `ltc` = Litecoin (ltc1…). LTC de BIP84 olduğu için
 *                    türetme birebir aynıdır; DEĞİŞEN TEK ŞEY budur (N1a).
 */
function sf_btc_address_from_zpub(string $zpub, int $index, int $change = 0, string $hrp = 'bc'): string
{
    if (!extension_loaded('gmp')) {
        // ★ 2026-12: a clear, catchable error instead of "Call to undefined function gmp_init()".
        throw new RuntimeException('PHP extension gmp is not enabled; crypto payments are unavailable.');
    }
    $node  = sf_btc_parse_xpub($zpub);
    $lvl1  = sf_btc_derive_child($node['key'], $node['chain'], $change);
    $lvl2  = sf_btc_derive_child($lvl1['key'], $lvl1['chain'], $index);
    return sf_btc_encode_p2wpkh($lvl2['key'], $hrp);
}

/**
 * BIP84 resmî test vector ile kendini doğrular.
 * mnemonic: "abandon abandon ... about" → account 0
 * Beklenen: m/84'/0'/0'/0/0 = bc1qcr8te4kr609gcawutmrza0j4xv80jy8z306fyu
 */
function sf_btc_selftest(): array
{
    $zpub = 'zpub6rFR7y4Q2AijBEqTUquhVz398htDFrtymD9xYYfG1m4wAcvPhXNfE3EfH1r1ADqtfSdVCToUG868RvUUkgDKf31mGDtKsAYz2oz2AGutZYs';
    $expect = [
        0 => 'bc1qcr8te4kr609gcawutmrza0j4xv80jy8z306fyu',
        1 => 'bc1qnjg0jd8228aq7egyzacy8cys3knf9xvrerkf9g',
    ];

    $results = [];
    $ok = true;
    foreach ($expect as $i => $want) {
        try {
            $got = sf_btc_address_from_zpub($zpub, $i, 0);
        } catch (Throwable $e) {
            $got = 'HATA: ' . $e->getMessage();
        }
        $pass = ($got === $want);
        $ok = $ok && $pass;
        $results[] = ['index' => $i, 'expected' => $want, 'got' => $got, 'pass' => $pass];
    }

    return ['ok' => $ok, 'results' => $results];
}
