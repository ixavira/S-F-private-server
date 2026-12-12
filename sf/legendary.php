<?php
/**
 * ─────────────────────────────────────────────────────────────────────────────
 * LEGENDARY KOLEKSİYONU + LEGENDARY GEM ŞANSI
 *
 * Neden ayrı bir modül (God Mayhem'deki sf/godmayhem.php deseni):
 *   Legendary koleksiyonu hem gem şansını (bu dosya) hem scrapbook'un
 *   `legendaries.r:` paketini besliyor. Tek kaynak olsun diye burada toplandı
 *   (D-15 dersi: aynı değeri iki yere yazma).
 *
 * ★ NEDEN `players.album` KULLANILMIYOR (2026-07-20 araştırması):
 *   Client'ın legendary scrapbook'u AYRI bir bitfield (`legendaries.r:` = 48
 *   bayt/384 bit), normal `scrapbook.r`'ın (529 bayt) içinde DEĞİL.
 *   Album::getItemIndex() legendary'yi (pic 100..107, isEpic=true olduğu için
 *   `id-50` ile) epic bloğunun 50 slot ötesine koyuyordu → 129 index'in 124'ü
 *   BAŞKA eşyaların bitine düşüyor, 5'i 4232 bit kapasitesini taşıyordu.
 *   Semptom (kullanıcı oyun-içi bildirdi): "legendary çıktı ama scrapbook'taki
 *   yuvasına gelmedi" + hiç bulunmamış eşyalar alınmış görünüyor.
 *   Bu yüzden legendary'ler ARTIK bitfield'a yazılmıyor, burada tutuluyor.
 *
 * Kimlik: (type, forclass, pic). Oyunda legendary mage zırhı ile savaşçı zırhı
 * FARKLI eşyalar (sprite paylaşılsa da), o yüzden forclass anahtara dahil.
 * ─────────────────────────────────────────────────────────────────────────────
 */

/** Legendary resim (pic) numaraları — client asset'lerinden DOĞRULANDI.
 *  Kaynak: res/sfgame3/assets/sfprod15.200.956.<sürüm>/WebGL/items/legendarieshuge
 *  (69 sprite: itm1_100_1_1 .. itm10_107). Item::getLegendaryShopPics ile birebir aynı.
 *  ⚠️ Yorum içinde asset yolunu yazarken yıldız-eğik çizgi kullanma — bloğu kapatır. */
function sf_leg_pics(int $type): array
{
	static $map = [
		1  => [100, 101, 102, 103],
		2  => [100, 101, 102, 103],
		3  => [100, 101, 102, 103, 104, 105, 106],
		4  => [100, 101, 102, 103, 106, 107],
		5  => [100, 101, 102, 103, 104, 106],
		6  => [100, 101, 102, 103, 104, 105],
		7  => [100, 101, 102, 103, 105],
		8  => [100, 101, 102, 103, 104, 105, 106],
		9  => [100, 101, 102, 103, 104, 105, 106, 107],
		10 => [100, 101, 102, 103, 104, 105, 106, 107],
	];
	return $map[$type] ?? [];
}

/** Ham eşya dizisi legendary mi? (Item::isLegendaryShopItemRaw ile aynı ölçüt) */
function sf_leg_is_legendary_raw($item): bool
{
	if (!is_array($item) || !isset($item['type'], $item['item_id'])) return false;
	$type = ((int) $item['type']) & 65535;
	if ($type < 1 || $type > 10) return false;
	$pic = ((int) $item['item_id']) % 1000;
	return in_array($pic, sf_leg_pics($type), true);
}

/**
 * Ham eşyadan (type, forclass, pic) üçlüsü; legendary değilse null.
 *
 * ★ forclass YALNIZ TİP 1'DE (silah) anlamlı — client'ın legendary albümü zırhları
 *   SINIF-BAĞIMSIZ tek hücrede tutuyor (asset'lerde de öyle: `itm3_100` sınıf ekisiz,
 *   ama `itm1_100_1_1/2/3` sınıf başına ayrı). Oyun-içi probe bunu doğruladı (D-31).
 *   Bu yüzden tip 2..10'da forclass 0'a NORMALİZE ediliyor; aksi hâlde savaşçı ve
 *   büyücü zırhı iki ayrı satır olur, `n` şişer ve albümdeki 69 hücreyle tutmaz.
 */
function sf_leg_identity($item): ?array
{
	if (!sf_leg_is_legendary_raw($item)) return null;
	$type = ((int) $item['type']) & 65535;
	$rawId = ((int) $item['item_id']) % 65536;
	// Item::__construct ile AYNI mantık: tip <= 7 ise sınıf id'nin binler basamağında.
	$forclass = ($type <= 7) ? (int) floor($rawId / 1000) + 1 : 0;
	if ($type !== 1) $forclass = 0;   // yalnız silahta sınıf ayrımı var
	return ['type' => $type, 'forclass' => $forclass, 'pic' => $rawId % 1000];
}

/**
 * Albümdeki "sınıf" değeri. Dil dosyasındaki anahtar listesi (`item_type_XX_class_Y_pic_ZZZ`)
 * KESİN kaynak: legendary'lerde yalnız şu kombinasyonlar var (46 adet) —
 *   t01 → class 1,2,3 (resim 100-103)          … silah, sınıfa göre AYRI
 *   t02 → class 1     (resim 100-103)          … kalkan
 *   t03..t07 → class 1 SADECE                  … zırhlar SINIF-BAĞIMSIZ
 *   t08/t09/t10 → HİÇ YOK                      … aksesuarların albümde yeri yok
 * @return int 1..3 · albümde yeri yoksa 0
 */
function sf_leg_album_class(int $type, int $forclass): int
{
	if ($type === 1) return ($forclass >= 1 && $forclass <= 3) ? $forclass : 1;
	if ($type >= 2 && $type <= 7) return 1;     // kalkan + zırhlar: tek hücre
	return 0;                                    // t8/t9/t10 albümde yok
}

/** Tablo yoksa yarat (D-18/D-23: kullanıcı elle SQL çalıştırmaz). */
function sf_leg_ensure_schema(PDO $db): void
{
	static $done = false;
	if ($done) return;
	$db->exec(
		"CREATE TABLE IF NOT EXISTS player_legendary_album (
			player_id INT UNSIGNED NOT NULL,
			type      TINYINT UNSIGNED NOT NULL,
			forclass  TINYINT UNSIGNED NOT NULL,
			pic       SMALLINT UNSIGNED NOT NULL,
			found_at  INT UNSIGNED NOT NULL,
			PRIMARY KEY (player_id, type, forclass, pic),
			KEY idx_player (player_id)
		) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"
	);
	$done = true;
}

/**
 * Legendary eşyayı koleksiyona işle. Zaten varsa hiçbir şey yapmaz (idempotent).
 * @return bool YENİ bir legendary kaydedildiyse true
 */
function sf_leg_record(PDO $db, int $playerId, $item): bool
{
	if ($playerId <= 0) return false;
	$id = sf_leg_identity($item);
	if ($id === null) return false;

	sf_leg_ensure_schema($db);
	$st = $db->prepare(
		"INSERT IGNORE INTO player_legendary_album (player_id, type, forclass, pic, found_at)
		 VALUES (:p, :t, :c, :i, :ts)"
	);
	$st->execute([
		':p' => $playerId, ':t' => $id['type'], ':c' => $id['forclass'],
		':i' => $id['pic'], ':ts' => (int) ($GLOBALS['CURRTIME'] ?? time()),
	]);
	$isNew = $st->rowCount() > 0;
	if ($isNew) unset($GLOBALS['__sf_leg_count_cache'][$playerId]);
	return $isNew;
}

/**
 * ★★ KENDİ KENDİNİ ONARAN EŞİTLEME (2026-07-20, canlıda yakalanan eksik kayıt).
 *
 * NEDEN GEREKLİ: legendary eşya oyuncuya ÇOK farklı yollardan girebiliyor —
 * görev ödülü (ham `UPDATE items SET slot=…`), `insertItem()`, `Album::addItem`,
 * maden, tuvalet, çark, dükkan, admin/DB müdahalesi… Her yolu tek tek kancalamak
 * kırılgan: biri atlanınca eşya envanterde görünür ama scrapbook'ta AÇILMAZ
 * (kullanıcı tam olarak bunu yaşadı; ayrıca kancalardan ÖNCE alınmış eşyalar da vardı).
 *
 * Bu yüzden kancalara EK olarak: koleksiyon her okunduğunda oyuncunun ŞU AN sahip
 * olduğu eşyalar taranır ve eksikler tamamlanır. İstek başına oyuncu başına BİR KEZ
 * çalışır (items tablosu oyuncu başına küçük — tipik 20-40 satır).
 *
 * ⚠️ Satılmış/atılmış eşyalar geri gelmez (kaydı yok) — kancalar hâlâ birincil yol.
 * @return int yeni eklenen kayıt sayısı
 */
function sf_leg_sync_from_items(PDO $db, int $playerId): int
{
	if ($playerId <= 0) return 0;
	static $done = [];
	if (isset($done[$playerId])) return 0;      // istek başına bir kez
	$done[$playerId] = true;

	sf_leg_ensure_schema($db);
	// slot 20-49 = DÜKKAN vitrini (oyuncunun değil, satın alınmamış) → hariç.
	$st = $db->prepare("SELECT type, item_id FROM items WHERE owner = :p AND slot NOT BETWEEN 20 AND 49");
	$st->execute([':p' => $playerId]);
	$n = 0;
	foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $row) {
		if (sf_leg_record($db, $playerId, $row)) $n++;
	}
	return $n;
}

/** Oyuncunun topladığı BENZERSİZ legendary sayısı (istek başına önbellekli). */
function sf_leg_count(PDO $db, int $playerId): int
{
	if ($playerId <= 0) return 0;
	sf_leg_sync_from_items($db, $playerId);     // eksik kayıt varsa tamamla
	if (isset($GLOBALS['__sf_leg_count_cache'][$playerId]))
		return (int) $GLOBALS['__sf_leg_count_cache'][$playerId];

	sf_leg_ensure_schema($db);
	$st = $db->prepare("SELECT COUNT(*) AS c FROM player_legendary_album WHERE player_id = :p");
	$st->execute([':p' => $playerId]);
	$row = $st->fetch(PDO::FETCH_ASSOC);
	$n = (int) ($row['c'] ?? 0);
	$GLOBALS['__sf_leg_count_cache'][$playerId] = $n;
	return $n;
}

/**
 * LEGENDARY GEM ŞANSI (kullanıcı kuralı 2026-07-20, legendary-gems.webp eğrisi).
 *
 *     şans% = 19.5 × (1 − e^(−0.0527 × n))       n = toplanan legendary sayısı
 *
 * Ön koşul: en az 1 legendary → n = 0 ise şans 0 (özellik kapalı gibi davranır).
 * Eğrinin kontrol noktaları harness'te doğrulanıyor.
 */
function sf_leg_gem_chance(int $n): float
{
	if ($n <= 0) return 0.0;
	$amp  = isset($GLOBALS['legendary_gem_curve_amp'])  ? (float) $GLOBALS['legendary_gem_curve_amp']  : 19.5;
	$rate = isset($GLOBALS['legendary_gem_curve_rate']) ? (float) $GLOBALS['legendary_gem_curve_rate'] : 0.0527;
	$chance = $amp * (1.0 - exp(-$rate * $n));
	if ($chance < 0.0) $chance = 0.0;
	if ($chance > 100.0) $chance = 100.0;
	return $chance;
}

/* ═══════════════════════════════════════════════════════════════════════════
 * `legendaries.r:` PAKETİ — 48 bayt / 384 bit
 *
 * ★★ ÇÖZÜM KAYNAĞI: CLIENT'IN DİL DOSYASI (tahmin/probe değil).
 *    `res/sfgame3/lang/15.200/sfgame_en.bin` → parser `scratchpad/langdump.php` (7012 anahtar).
 *    Legendary eşyaların anahtar biçimi: **`item_type_XX_class_Y_pic_ZZZ`** → tip/sınıf/resim
 *    doğrudan yazıyor. Toplam **46** legendary (t01 c1-3 · t02 c1 · t03..t07 c1; resim 100-107).
 *    Doğrulanan örnekler: `item_type_02_class_1_pic_103` = "Fake Forest Shield" ·
 *    `item_type_03_class_1_pic_102` = "Versatile Coat" · `item_type_01_class_1_pic_100` = "Excalibur".
 *
 *        bit = (tip − 1) × 48 + (sınıf − 1) × 16 + (resim − 100)      + LSB-first bayt sırası
 *
 * DÖRT OYUN-İÇİ GÖZLEMİN HEPSİ TUTUYOR:
 *   1) '0-7'  → 4 SİLAH (t01c1 p100-103 = bit 0,1,2,3) ✓
 *   2) '0-15' → yine aynı 4; sınıf 2 bit 16'da başlıyor, 8-15 boş ✓
 *   3) bit 52 (=client 51) → t02c1 p103 "Fake Forest Shield" ✓
 *   4) bit 101 (=client 98) → t03c1 p102 "Versatile Coat" ✓
 *
 * ⚠️ Kullanılan alan: 7 tip × 48 = 336 bit (384'ün içinde). Aksesuar (t8/9/10) albümde YOK.
 *
 * D-28 PATLAMA YARIÇAPI KURALI: bu paket İZOLE — yanlış içerik normal
 * scrapbook'u (scrapbook.r) etkilemez. Bu yüzden probe güvenliydi.
 * ═══════════════════════════════════════════════════════════════════════════ */

const SF_LEG_ALBUM_BYTES = 48;

/** Bit index listesinden `legendaries.r:` gövdesini üretir (Album ile aynı base64 alfabesi). */
function sf_leg_encode_bits(array $bitIndexes): string
{
	$bytes = array_fill(0, SF_LEG_ALBUM_BYTES, 0);
	foreach ($bitIndexes as $bit) {
		$bit = (int) $bit;
		if ($bit < 0 || $bit >= SF_LEG_ALBUM_BYTES * 8) continue;
		// ★★ BAYT İÇİNDE LSB ÖNCE (bit 0 = 0x01).
		//    ⚠️ Normal scrapbook (Album::decode) MSB-first; legendary albümü TERS.
		//    Bu farkı görmeden formül aramak 2 probe turu kaybettirdi (D-31):
		//    gönderdiğim 52 client'ta 51, 101 ise 98 olarak okunuyordu.
		$bytes[intdiv($bit, 8)] |= (1 << ($bit % 8));
	}
	$raw = pack('C*', ...$bytes);
	return strtr(base64_encode($raw), '+/', '-_');
}

/** Probe desenini bit index listesine çevirir ("all" | "0,1,8" | "64-71,104"). */
function sf_leg_parse_probe(string $spec): array
{
	$spec = strtolower(trim($spec));
	if ($spec === 'all') return range(0, SF_LEG_ALBUM_BYTES * 8 - 1);

	$bits = [];
	foreach (explode(',', $spec) as $part) {
		$part = trim($part);
		if ($part === '') continue;
		if (strpos($part, '-') !== false) {
			[$a, $b] = array_map('intval', explode('-', $part, 2));
			if ($b < $a) [$a, $b] = [$b, $a];
			for ($i = $a; $i <= $b; $i++) $bits[] = $i;
		} else {
			$bits[] = (int) $part;
		}
	}
	return $bits;
}

/**
 * (forclass, type, pic) → `legendaries.r` bit index.
 *
 *     bit = (tip − 1) × 48 + (sınıf − 1) × 16 + (resim − 100)
 *
 * Tip bloğu 48 bit = 3 sınıf × 16; her sınıf bloğunun yalnız ilk 8 biti (resim 100-107)
 * kullanılıyor. En büyük index: t07 c3 p107 → 6×48 + 2×16 + 7 = 327 < 384 ✓
 *
 * @return int albümde yeri olmayan eşyada -1 (aksesuarlar)
 */
function sf_leg_bit_index(int $forclass, int $type, int $pic): int
{
	$class = sf_leg_album_class($type, $forclass);
	if ($class === 0) return -1;                 // aksesuar: albümde yuvası yok
	return ($type - 1) * 48 + ($class - 1) * 16 + ($pic - 100);
}

/**
 * Oyuncunun `legendaries.r:` gövdesi.
 * Probe açıksa ($legendariesProbe) koleksiyon yerine probe deseni gönderilir.
 */
function sf_leg_album_payload(PDO $db, int $playerId): string
{
	// ── Probe modu: settings.php'deki desen. Kabul edilen biçimler:
	//      "all"            → 384 bitin hepsi
	//      "0,1,8,16"       → tek tek bit index'leri
	//      "64-71,104"      → aralık + tekil karışık
	$probe = trim((string) ($GLOBALS['legendariesProbe'] ?? ''));
	if ($probe !== '') {
		return sf_leg_encode_bits(sf_leg_parse_probe($probe));
	}

	if ($playerId <= 0) return sf_leg_encode_bits([]);
	sf_leg_ensure_schema($db);
	// Kancalardan kaçan / kancalar eklenmeden önce alınmış legendary'leri tamamla.
	sf_leg_sync_from_items($db, $playerId);
	$st = $db->prepare("SELECT type, forclass, pic FROM player_legendary_album WHERE player_id = :p");
	$st->execute([':p' => $playerId]);
	$bits = [];
	foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
		$bits[] = sf_leg_bit_index((int) $r['forclass'], (int) $r['type'], (int) $r['pic']);
	}
	return sf_leg_encode_bits($bits);
}
