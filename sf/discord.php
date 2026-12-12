<?php
/**
 * sf/discord.php — DISCORD WEBHOOK BILDIRIMLERI  (liste md.20)
 *
 * Kullanicinin istegi (Bildirilen buglar.txt):
 *   *"premium, mantar satin alimlari, ticket acmalar, bug reportlar, kayit
 *     olmalar ... o gizli kanala bildirim gelmesi. Bu bildirimlerde DETAY BILGI
 *     VERMEYECEK, NET BILGI verilecek — mesela rewarble'da gonderilen kod vb.
 *     gelmeyecek."*
 *
 * ⚠️⚠️ GIZLILIK KURALI — BU DOSYANIN VAR OLMA SEBEBI
 *   Bildirime **asla** su veriler konmaz:
 *     · hediye karti / Rewarble KODU        · e-posta adresi
 *     · sifre, oturum anahtari (ssid)       · IP adresi
 *     · odeme adresi / islem karmasi (txid) · ticket MESAJ ICERIGI
 *   Gonderilen: oyuncu ADI, olayin turu, paket ETIKETI ve tutar gibi
 *   "kim, ne yapti" duzeyinde net bilgi. Ayrinti icin admin paneli var.
 *   Yeni bir bildirim eklerken bu listeyi tekrar oku.
 *
 * ⚠️ OYUN AKISINI ASLA BOZMAZ: URL yoksa, cURL yoksa, Discord yavas ya da
 *    kapaliysa fonksiyon sessizce doner. Kayit olma / satin alma gibi akislar
 *    bir webhook yuzunden basarisiz OLAMAZ.
 */

declare(strict_types=1);

/** Webhook adresi (settings.php → `$discordWebhookUrl`). Bos = ozellik kapali. */
function sf_discord_url(): string
{
	$u = (string) ($GLOBALS['discordWebhookUrl'] ?? '');
	$u = trim($u);
	return (stripos($u, 'https://discord.com/api/webhooks/') === 0
		|| stripos($u, 'https://discordapp.com/api/webhooks/') === 0) ? $u : '';
}

/** Olay turleri: anahtar → ekranda gorunecek ad. */
function sf_discord_events(): array
{
	return [
		'register' => 'Yeni kayit',
		'purchase' => 'Satin alma (mantar/premium)',
		'giftcard' => 'Yeni hediye karti odemesi',
		'ticket'   => 'Destek talebi / bug report',
		'anticheat'=> 'Anti-Cheat alarmi',
	];
}

/** Bu olay turu acik mi? (sf_settings → `discord_ev_<tur>`; varsayilan ACIK) */
function sf_discord_event_enabled(string $event): bool
{
	$db = $GLOBALS['db'] ?? null;
	if (!$db instanceof PDO || !function_exists('sfSettingGet')) { return true; }
	return sfSettingGet($db, 'discord_ev_' . $event, '1') !== '0';
}

/**
 * Bildirimi gonderir. Basarisizlik SESSIZDIR — cagiran akis etkilenmez.
 *
 * @param string $event  sf_discord_events() anahtari
 * @param string $title  kisa baslik  (or. "Yeni oyuncu katildi")
 * @param array  $alan   ad => deger  (or. ['Oyuncu' => 'Bolabid'])
 * @param int    $renk   embed rengi
 */
/**
 * Metni Discord'a gonderilebilir hale getirir.
 * ⚠️ Alan degerleri KULLANICI GIRDISI olabilir (oyuncu adi, ticket basligi).
 *    `@everyone`/`@here` etkisizlestirilir (sifir genislikli bosluk),
 *    markdown isaretleri temizlenir, uzunluk kirpilir. Aksi halde bir oyuncu
 *    karakter adina `@everyone` yazip tum sunucuyu etiketletebilirdi.
 */
function sf_discord_clean($v): string
{
	$v = (string) $v;
	$v = str_replace(['@everyone', '@here'], ["@\u{200b}everyone", "@\u{200b}here"], $v);
	$v = preg_replace('/[`*_~|]/u', '', $v) ?? $v;
	$v = preg_replace('/\s+/u', ' ', trim($v)) ?? $v;
	return mb_substr($v, 0, 200);
}

/** Gonderilecek JSON govdesini kurar. AG'A CIKMAZ — test edilebilir olsun diye ayri. */
function sf_discord_payload(string $title, array $alan = [], int $renk = 0x5865F2): array
{
	$fields = [];
	foreach ($alan as $ad => $deger) {
		if ($deger === null || $deger === '') { continue; }
		$fields[] = [
			'name'   => sf_discord_clean($ad),
			'value'  => sf_discord_clean($deger),
			'inline' => true,
		];
		if (count($fields) >= 10) { break; }
	}
	return [
		// Discord'da webhook mesajlarinin gonderen adi — OYUNCUYA GORUNUR.
		// 2026-08-15: sunucu adi Wood-Walkers → RoadPVP olarak degistirildi.
		'username' => 'RoadPVP',
		'embeds'   => [[
			'title'     => sf_discord_clean($title),
			'color'     => $renk,
			'fields'    => $fields,
			'timestamp' => gmdate('c'),
		]],
		// Her ihtimale karsi: hicbir mention islenmesin.
		'allowed_mentions' => ['parse' => []],
	];
}

function sf_discord_notify(string $event, string $title, array $alan = [], int $renk = 0x5865F2): void
{
	$url = sf_discord_url();
	if ($url === '' || !function_exists('curl_init')) { return; }
	if (!sf_discord_event_enabled($event)) { return; }

	$payload = sf_discord_payload($title, $alan, $renk);

	try {
		$ch = curl_init($url);
		curl_setopt_array($ch, [
			CURLOPT_POST           => true,
			CURLOPT_POSTFIELDS     => json_encode($payload, JSON_UNESCAPED_UNICODE),
			CURLOPT_HTTPHEADER     => ['Content-Type: application/json'],
			CURLOPT_RETURNTRANSFER => true,
			CURLOPT_TIMEOUT        => 3,   // Discord yavassa oyun beklemesin
			CURLOPT_CONNECTTIMEOUT => 2,
			CURLOPT_NOSIGNAL       => true,
		]);
		curl_exec($ch);
		curl_close($ch);
	} catch (Throwable $e) {
		// sessiz: bildirim gonderilemezse oyun akisi etkilenmez
	}
}
