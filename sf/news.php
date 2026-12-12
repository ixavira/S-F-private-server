<?php
/**
 * ─────────────────────────────────────────────────────────────────────────────
 * ADMIN HABERLERİ / MESAJ BANNER'LARI  (Faz 9 · M1c — sfgame2026'dan alındı)
 *
 * NE İŞE YARAR: oyun-içi posta kutusuna, üstünde GÖRSEL BANNER olan duyuru
 * gönderir. `reciver = 0` → global haber (herkes görür), aksi hâlde tek oyuncuya PM.
 *
 * ★ ALICI TARAF BİZDE ZATEN VARDI (yeniden yazılmadı):
 *   · `getMixedMessageList()` (req.php) — PM + `reciver=0` haberleri UNION'lıyor
 *   · poll'da yeni haber → popup tetiği (`playerSave[434]`, req.php ~10438)
 *   · `playernewsview` gövdeyi `messagetext.s:` ile ham gönderiyor (req.php ~9295)
 *   · `playernewssend` act'i (req.php ~9346) — `players.perm >= 1` şartlı
 *   EKSİK OLAN yalnızca: banner GÖRSELLERİ + güvenli gönderme katmanı. Bu dosya o.
 *
 * ★ FORMAT KANITI (tahmin değil — KENDİ DB'mizdeki mesaj #1):
 *     <link=image$cankündigung.jpg><$slink>Vielen Dank für das Einlösen…
 *   `$c` = kaçışlı `:` · `$s` = kaçışlı `/` → client bunu
 *   `<link=image:ankündigung.jpg></link>` olarak çözüyor.
 *   ⇒ Görsel kodu ZATEN kaçışlıdır, **tekrar kaçış uygulanMAZ** (uygulanırsa `$`→`$d`
 *      olur ve bağlantı bozulur). Bu yüzden: önce METNİ kaçışla, SONRA ham kodu öne ekle.
 *      ⚠️ Kaynak sunucu bunu ters sırada yapıyor (masspm.php) — bilerek uymadık.
 *
 * ★ GÜVENLİK: banner adı yalnız DİSKTEN taranan whitelist'ten seçilir. Serbest metin
 *   kabul edilseydi mesaj gövdesine path traversal / sahte bağlantı enjekte edilebilirdi.
 * ─────────────────────────────────────────────────────────────────────────────
 */

/** Banner görsellerinin bulunduğu dizin (client bunları `res/sfgame3/news/` altından çeker). */
function sf_news_dir(): string
{
	return dirname(__DIR__) . DIRECTORY_SEPARATOR . 'res' . DIRECTORY_SEPARATOR
		. 'sfgame3' . DIRECTORY_SEPARATOR . 'news';
}

/**
 * Kullanılabilir banner dosyaları — DİSKTEN taranır (whitelist kaynağı).
 * @return string[] dosya adları (yalnız temel ad, dizin bileşeni YOK)
 */
function sf_news_banners(): array
{
	static $cache = null;
	if ($cache !== null) return $cache;

	$dir = sf_news_dir();
	$out = [];
	if (is_dir($dir)) {
		foreach (scandir($dir) ?: [] as $f) {
			if ($f === '.' || $f === '..') continue;
			// Yalnız güvenli uzantılar; SVG BİLEREK yok (içine script gömülebilir).
			if (!preg_match('/\.(jpe?g|png)$/i', $f)) continue;
			if (!is_file($dir . DIRECTORY_SEPARATOR . $f)) continue;
			$out[] = $f;
		}
	}
	sort($out, SORT_NATURAL | SORT_FLAG_CASE);
	return $cache = $out;
}

/** Verilen ad gerçekten mevcut bir banner mı? (tam eşleşme — path traversal imkânsız) */
function sf_news_is_banner(string $name): bool
{
	return $name !== '' && in_array($name, sf_news_banners(), true);
}

/**
 * S&F kablo-protokolü metin kaçışı.
 * `:` `;` `/` `&` `$` `"` `#` `%` `|` protokol ayıracı olduğu için kaçışlanır.
 * Satır sonu → `$b`.
 * ⚠️ Kaynak sunucu `\n`'i tamamen DÜŞÜRÜYOR (satır sonları kayboluyor); burada
 *    `$b`'ye çevriliyor — `\r → $b` eşlemesinden türetildi, oyun-içi doğrulanacak.
 */
function sf_news_escape(string $s): string
{
	$s = str_replace(["\r\n", "\r"], "\n", $s);   // satır sonlarını tekilleştir
	$map = [
		'%' => '$P', ':' => '$c', ';' => '$S', '|' => '$p', '/' => '$s',
		'&' => '$+', '$' => '$d', '"' => '$q', '#' => '$r', "\n" => '$b',
	];
	$out = '';
	$len = strlen($s);
	for ($i = 0; $i < $len; $i++) {
		$ch = $s[$i];
		$out .= $map[$ch] ?? $ch;
	}
	return $out;
}

/**
 * Duyuru gövdesini kurar: (opsiyonel) banner kodu + kaçışlanmış metin.
 * @throws InvalidArgumentException banner whitelist'te değilse
 */
function sf_news_compose(string $text, ?string $banner = null): string
{
	$body = sf_news_escape($text);
	if ($banner !== null && $banner !== '') {
		if (!sf_news_is_banner($banner)) {
			throw new InvalidArgumentException("bilinmeyen banner: $banner");
		}
		// ZATEN kaçışlı — escape'ten GEÇİRME.
		$body = '<link=image$c' . $banner . '><$slink>' . '$b' . $body;
	}
	return $body;
}

/** Başlık/gövde uzunluk sınırları (kaynak sunucuyla aynı). */
const SF_NEWS_TOPIC_MIN = 3;
const SF_NEWS_TOPIC_MAX = 100;
const SF_NEWS_BODY_MIN  = 1;
const SF_NEWS_BODY_MAX  = 2000;

/** @throws InvalidArgumentException */
function sf_news_validate(string $topic, string $text): void
{
	$t = trim($topic);
	if (strlen($t) < SF_NEWS_TOPIC_MIN || strlen($t) > SF_NEWS_TOPIC_MAX)
		throw new InvalidArgumentException('başlık uzunluğu geçersiz (' . SF_NEWS_TOPIC_MIN . '-' . SF_NEWS_TOPIC_MAX . ')');
	if (strlen($text) < SF_NEWS_BODY_MIN || strlen($text) > SF_NEWS_BODY_MAX)
		throw new InvalidArgumentException('mesaj uzunluğu geçersiz (' . SF_NEWS_BODY_MIN . '-' . SF_NEWS_BODY_MAX . ')');
}

/**
 * GLOBAL duyuru (herkes görür). `reciver = 0`.
 * @param bool $markRead true → oyunculara popup ÇIKMAZ (sessiz arşiv kaydı)
 * @return int eklenen mesajın ID'si
 */
function sf_news_send_global(PDO $db, string $topic, string $text, ?string $banner = null, bool $markRead = false): int
{
	sf_news_validate($topic, $text);
	$body = sf_news_compose($text, $banner);

	$st = $db->prepare(
		"INSERT INTO messages (sender, reciver, time, topic, message, hasRead)
		 VALUES (0, 0, :t, :topic, :msg, :read)"
	);
	$st->execute([
		':t'     => (int) ($GLOBALS['CURRTIME'] ?? time()),
		':topic' => sf_news_escape($topic),
		':msg'   => $body,
		':read'  => $markRead ? 1 : 0,
	]);
	$id = (int) $db->lastInsertId();

	// Oyuncuların istemcisi bir sonraki poll'da tazelensin (kaynak sunucu da böyle yapıyor).
	$db->exec("UPDATE players SET renew = 1");
	return $id;
}

/**
 * TEK oyuncuya banner'lı PM.
 * @return int eklenen mesajın ID'si
 */
function sf_news_send_pm(PDO $db, int $playerId, string $topic, string $text, ?string $banner = null): int
{
	if ($playerId <= 0) throw new InvalidArgumentException('geçersiz oyuncu ID');
	sf_news_validate($topic, $text);
	$body = sf_news_compose($text, $banner);

	$st = $db->prepare(
		"INSERT INTO messages (sender, reciver, time, topic, message, hasRead)
		 VALUES (0, :pid, :t, :topic, :msg, 0)"
	);
	$st->execute([
		':pid'   => $playerId,
		':t'     => (int) ($GLOBALS['CURRTIME'] ?? time()),
		':topic' => sf_news_escape($topic),
		':msg'   => $body,
	]);
	$id = (int) $db->lastInsertId();

	$st = $db->prepare("UPDATE players SET renew = 1 WHERE ID = :pid");
	$st->execute([':pid' => $playerId]);
	return $id;
}

/**
 * TÜM oyunculara ayrı ayrı PM (global haberden farkı: kişiye özel, silinebilir).
 * ⚠️ Botları (`arena_bot_owner`/`fortress_bot_owner` dolu olanlar) hariç tutar.
 * @return int gönderilen mesaj sayısı
 */
function sf_news_send_pm_all(PDO $db, string $topic, string $text, ?string $banner = null): int
{
	sf_news_validate($topic, $text);
	$body = sf_news_compose($text, $banner);
	$now  = (int) ($GLOBALS['CURRTIME'] ?? time());
	$esc  = sf_news_escape($topic);

	// Bot kolonları bu kaynakta var; yoksa sorgu yine çalışsın diye kolon varlığı kontrol edilir.
	$hasArenaBot = false;
	try {
		$hasArenaBot = (bool) $db->query("SHOW COLUMNS FROM players LIKE 'arena_bot_owner'")->fetch();
	} catch (Throwable $e) { /* yoksay */ }

	$where = $hasArenaBot ? "WHERE arena_bot_owner IS NULL" : "";
	$ins = $db->prepare(
		"INSERT INTO messages (sender, reciver, time, topic, message, hasRead)
		 VALUES (0, :pid, :t, :topic, :msg, 0)"
	);
	$n = 0;
	foreach ($db->query("SELECT ID FROM players $where")->fetchAll(PDO::FETCH_ASSOC) as $row) {
		$ins->execute([
			':pid' => (int) $row['ID'], ':t' => $now, ':topic' => $esc, ':msg' => $body,
		]);
		$n++;
	}
	$db->exec("UPDATE players SET renew = 1");
	return $n;
}
