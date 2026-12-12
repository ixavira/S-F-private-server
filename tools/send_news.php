<?php
/**
 * ─────────────────────────────────────────────────────────────────────────────
 * DUYURU GÖNDERME ARACI (CLI)  — Faz 9 · M1c
 *
 * Faz 4 masaüstü admin paneli gelene kadar duyuruları buradan gönderiyoruz.
 * Panel yazıldığında AYNI çekirdeği (`sf/news.php`) çağıracak — mantık kopyalanmayacak.
 *
 * ⚠️ SADECE KOMUT SATIRI. Web'den çağrılırsa hemen çıkar (dosya www altında olduğu
 *    için tarayıcıdan erişilebilir; bu guard olmadan herkes duyuru gönderebilirdi).
 *
 * KULLANIM
 *   php tools/send_news.php banners
 *       → kullanılabilir banner görsellerini listeler
 *
 *   php tools/send_news.php global "<başlık>" "<mesaj>" [banner] [--silent]
 *       → TÜM oyunculara global duyuru (posta kutusunda "admin_news" olarak görünür)
 *         --silent : popup çıkarmaz (hasRead=1), yalnız arşive düşer
 *
 *   php tools/send_news.php pm <oyuncuID> "<başlık>" "<mesaj>" [banner]
 *       → tek oyuncuya banner'lı mesaj
 *
 *   php tools/send_news.php pmall "<başlık>" "<mesaj>" [banner]
 *       → her oyuncuya AYRI mesaj (botlar hariç)
 *
 *   php tools/send_news.php preview "<mesaj>" [banner]
 *       → hiçbir şey göndermeden, kabloya gidecek ham gövdeyi gösterir
 *
 * ÖRNEK
 *   php tools/send_news.php global "Server Maintenance" "We will be offline for 30 minutes." an.jpg
 * ─────────────────────────────────────────────────────────────────────────────
 */

if (PHP_SAPI !== 'cli') {
	header('HTTP/1.1 404 Not Found');
	exit;
}

chdir(dirname(__DIR__));
require 'settings.php';
require 'sf/settings.runtime.php';
require_once 'sf/news.php';

$argvv = $argv;
array_shift($argvv);
$cmd = strtolower($argvv[0] ?? '');

/** --silent bayrağını ayıkla */
$silent = false;
foreach ($argvv as $k => $v) {
	if ($v === '--silent') { $silent = true; unset($argvv[$k]); }
}
$argvv = array_values($argvv);

function usage(): void
{
	echo "kullanım:\n";
	echo "  php tools/send_news.php banners\n";
	echo "  php tools/send_news.php global \"başlık\" \"mesaj\" [banner] [--silent]\n";
	echo "  php tools/send_news.php pm <oyuncuID> \"başlık\" \"mesaj\" [banner]\n";
	echo "  php tools/send_news.php pmall \"başlık\" \"mesaj\" [banner]\n";
	echo "  php tools/send_news.php preview \"mesaj\" [banner]\n";
	exit(1);
}

try {
	switch ($cmd) {
		case 'banners':
			$b = sf_news_banners();
			echo "banner dizini : " . sf_news_dir() . "\n";
			echo "kullanılabilir: " . count($b) . " görsel\n\n";
			foreach ($b as $i => $f) printf("  %2d) %s\n", $i + 1, $f);
			break;

		case 'preview':
			$text   = $argvv[1] ?? '';
			$banner = $argvv[2] ?? null;
			if ($text === '') usage();
			$body = sf_news_compose($text, $banner);
			echo "kabloya gidecek ham gövde:\n---\n$body\n---\n";
			echo "uzunluk: " . strlen($body) . " bayt\n";
			break;

		case 'global':
			$topic  = $argvv[1] ?? '';
			$text   = $argvv[2] ?? '';
			$banner = $argvv[3] ?? null;
			if ($topic === '' || $text === '') usage();
			$id = sf_news_send_global($db, $topic, $text, $banner, $silent);
			echo "✔ global duyuru gönderildi (mesaj ID $id)"
				. ($banner ? ", banner: $banner" : ", banner yok")
				. ($silent ? " [sessiz — popup çıkmaz]" : " [popup çıkar]") . "\n";
			break;

		case 'pm':
			$pid    = (int) ($argvv[1] ?? 0);
			$topic  = $argvv[2] ?? '';
			$text   = $argvv[3] ?? '';
			$banner = $argvv[4] ?? null;
			if ($pid <= 0 || $topic === '' || $text === '') usage();
			$row = $db->query("SELECT name FROM players WHERE ID = " . $pid)->fetch(PDO::FETCH_ASSOC);
			if (!$row) { fwrite(STDERR, "oyuncu bulunamadı: $pid\n"); exit(1); }
			$id = sf_news_send_pm($db, $pid, $topic, $text, $banner);
			echo "✔ mesaj gönderildi → {$row['name']} (#$pid), mesaj ID $id\n";
			break;

		case 'pmall':
			$topic  = $argvv[1] ?? '';
			$text   = $argvv[2] ?? '';
			$banner = $argvv[3] ?? null;
			if ($topic === '' || $text === '') usage();
			$n = sf_news_send_pm_all($db, $topic, $text, $banner);
			echo "✔ $n oyuncuya ayrı mesaj gönderildi (botlar hariç)\n";
			break;

		default:
			usage();
	}
} catch (InvalidArgumentException $e) {
	fwrite(STDERR, "HATA: " . $e->getMessage() . "\n");
	exit(1);
} catch (Throwable $e) {
	fwrite(STDERR, "BEKLENMEYEN HATA: " . $e->getMessage() . "\n");
	exit(2);
}
