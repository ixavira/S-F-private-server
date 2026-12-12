<?php
/**
 * sf/langpack.php — İSTEMCİ DİL PAKETİNDEN OLAY ADLARI/AÇIKLAMALARI (salt-okunur)
 *
 * Kaynak: `res/sfgame3/lang/15.200/sfgame_<dil>.bin` — oyunun KENDİ metinleri.
 *
 * ═══ NEDEN DOSYADAN OKUNUYOR, KODA GÖMÜLMÜYOR ═══
 * Gömseydik istemci güncellenince metinler sessizce eskir ve ekranda oyunun
 * söylediğinden farklı bir şey yazardı. Ayrıştırma **3 ms** sürüyor (ölçüldü)
 * ve istek başına bir kez yapılıyor — gömmeyi haklı çıkaracak bir maliyet yok.
 *
 * ⚠️ YALNIZ `event_name_*` / `event_description_*` toplanıyor. Tam ayrıştırma
 *    7012 anahtar ve ~4 MB tepe bellek demek; burada gereken 26 olay.
 *
 * FORMAT (scratchpad/_lang_bin.php'de çözüldü, 2026-07-27):
 *   Düz akış, başlık YOK, indeks YOK:
 *     [uzunluk][anahtar][uzunluk][değer] …
 *   Uzunluk = .NET `BinaryWriter` 7-bit encoded int (LEB128 benzeri).
 *
 * ⚠️ SALT OKUNUR. Yazma işi scratchpad'deki araçta; oyun sunucusunun dil
 *    dosyasına yazması için hiçbir sebep yok.
 */

declare(strict_types=1);

/** Dil dosyasının yolu. Yoksa boş dizi döneriz, ekran metinsiz ama çalışır. */
function sf_lang_file(string $lang = 'en'): string
{
    return dirname(__DIR__) . '/res/sfgame3/lang/15.200/sfgame_' . preg_replace('~[^a-z]~', '', $lang) . '.bin';
}

/**
 * Olay metinleri.
 *
 * @return array<string,array{name:string,desc:array<int,string>}>
 *         anahtar: `xp`, `gold`, `witch` … (dil dosyasındaki ekin kendisi)
 */
function sf_lang_events(string $lang = 'en'): array
{
    static $cache = [];
    if (isset($cache[$lang])) { return $cache[$lang]; }

    $out  = [];
    $file = sf_lang_file($lang);
    $raw  = is_file($file) ? (string) @file_get_contents($file) : '';
    $len  = strlen($raw);
    $pos  = 0;

    /* .NET 7-bit encoded int. Bozuk veri sonsuz döngü yapmasın diye kaydırma
       sınırlı ve her adımda dosya sonu kontrol ediliyor. */
    $okuLen = static function (string $s, int &$p) use ($len): int {
        $val = 0; $shift = 0;
        do {
            if ($p >= $len) { throw new RuntimeException('eof'); }
            $b = ord($s[$p++]);
            $val |= ($b & 0x7F) << $shift;
            $shift += 7;
            if ($shift > 35) { throw new RuntimeException('bozuk uzunluk'); }
        } while ($b & 0x80);
        return $val;
    };

    try {
        while ($pos < $len) {
            $kl  = $okuLen($raw, $pos);
            $key = substr($raw, $pos, $kl); $pos += $kl;
            $vl  = $okuLen($raw, $pos);
            $val = substr($raw, $pos, $vl); $pos += $vl;

            if (strncmp($key, 'event_name_', 11) === 0) {
                $out[substr($key, 11)]['name'] = $val;
            } elseif (strncmp($key, 'event_description_', 18) === 0) {
                $ek = substr($key, 18);
                if (substr($ek, -6) === '_short') { continue; }   // kısa varyantı atla
                $out[$ek]['desc'] = sf_lang_desc_lines($val);
            }
        }
    } catch (Throwable $e) {
        // Bozuk/eksik dosya: elde ne varsa onunla devam — ekran metinsiz kalır, çökmez.
    }

    foreach ($out as $k => $v) {
        $out[$k] = ['name' => (string) ($v['name'] ?? ''), 'desc' => (array) ($v['desc'] ?? [])];
    }
    $cache[$lang] = $out;
    return $out;
}

/**
 * `<li>…</li><li>…</li>` biçimindeki açıklamayı satırlara böler ve okunur hâle getirir.
 *
 * ⚠️ SAYI YER TUTUCULARI (`%1`, `%2` …) OYUNUN KENDİ ÇARPANLARI ve bizde o
 *    değerlerin hangi yer tutucuya karşılık geldiği BİLİNMİYOR — sunucumuz
 *    tek bir `xpbonus`/`goldbonus` tutuyor, oyun ise satır başına ayrı çarpan
 *    gösteriyor. Uydurmak yerine yer tutucu "more/More" ile değiştiriliyor:
 *    "%1x XP in adventures" → "More XP in adventures". Cümle bozulmuyor ve
 *    YANLIŞ SAYI göstermiyoruz. Günün gerçek çarpanları kartın altında ayrıca
 *    yazılı.
 * ⚠️ `<metal>` `<arcane>` `<wood>` `<stone>` `<mushroom>` istemcide SİMGE;
 *    burada kelimeye çevriliyor, yoksa ekranda ham etiket görünürdü.
 *
 * @return array<int,string>
 */
function sf_lang_desc_lines(string $raw): array
{
    $raw = str_replace(['|', "\r", "\n"], ' ', $raw);

    // Simge etiketleri → kelime
    $raw = str_ireplace(
        ['<metal>', '<arcane>', '<wood>', '<stone>', '<mushroom>', '<silver>', '<soul>'],
        ['metal', 'arcane', 'wood', 'stone', 'mushrooms', 'gold', 'souls'],
        $raw
    );

    preg_match_all('~<li>(.*?)</li>~is', $raw, $m);
    $parts = $m[1] ?: [$raw];

    $out = [];
    foreach ($parts as $line) {
        // "%1x " → "More " · kalan "%1" → "more"
        $line = preg_replace('~%\d+\s*x\s*~i', 'More ', (string) $line) ?? $line;
        $line = preg_replace('~%\d+%~', 'more', $line) ?? $line;
        $line = preg_replace('~%\d+~', 'more', $line) ?? $line;
        $line = trim(strip_tags($line));
        $line = trim(preg_replace('~\s{2,}~', ' ', $line) ?? $line);
        if ($line === '') { continue; }
        // Cümlenin ortasında kalan "More" küçülür ("Up to More %" gibi durumlar)
        $out[] = mb_strtoupper(mb_substr($line, 0, 1)) . mb_substr($line, 1);
    }
    return $out;
}
