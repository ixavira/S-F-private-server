<?php
	require_once 'settings.php';

	/* ═══ VARLIK HOST'U — SAYFANIN KENDI HOST'U  (D-252) ══════════════════════
	 * ⛔ ONCEKI HAL: varlik adresleri sabit `$clientWeb`ten (`s1.roadpvp.online`)
	 *   uretiliyordu. Tek PLAY'de sayfa `roadpvp.online`da acildigi icin bu
	 *   GEREKSIZ bir cross-origin yaratiyordu (wasm/data icin CORS + COEP/CORP;
	 *   biri eksikse oyun YUKLEME EKRANINDA KALIR) ve 73,7 MB'lik wasm iki host
	 *   altinda iki kez onbelleklenirdi.
	 * ★ Butun alt alan adlari AYNI `public_html`e bakiyor (D-131) ⇒ dosyalar her
	 *   host altinda ayni. Sayfa neredeyse varliklar da orada: ayni origin.
	 * ⚠️ `servers` listesi ETKILENMEZ — o hala `$clientWeb` kalibindan turuyor
	 *    (`sf_client_server_list`). Orasi "hangi dunya nerede", burasi
	 *    "varliklar nereden". */
	$varlikHost = function_exists('sf_asset_host') ? sf_asset_host() : $clientWeb;
	/* Oyun disi servisler tek PLAY rootunda kalir. Istemcinin doldurdugu serverid
	 * veya ref, settings.phpte kapali listeden gecerek dogru DB'yi secer. Sabit s1
	 * hostu kullanilsa HTTP_HOST kazanir ve World2+ s1 veritabanina duserdi. */
	$servisHost = function_exists('sf_world_base') && sf_world_base() !== ''
		? sf_world_base()
		: $clientWeb;
	/* A direct world hostname is an explicit user choice. The client model has a
	 * dedicated `server_domain` field; without it, its persisted last world can
	 * win during startup (for example s3 page opening with World 6 selected).
	 * The root PLAY host intentionally leaves this unset so its multi-world last
	 * selection behavior remains unchanged. */
	$istekHost = strtolower((string) preg_replace('/:\d+$/', '', trim((string)($_SERVER['HTTP_HOST'] ?? ''))));
	$dogrudanDunyaHost = function_exists('sf_world_host') ? sf_world_host((int)($sfServerNo ?? 0)) : '';
	$dogrudanDunya = $dogrudanDunyaHost !== '' && hash_equals(strtolower($dogrudanDunyaHost), $istekHost);

	$config = [
		// Oyun ICERIGI surumu (APK surumu DEGIL). Client 15.200.x → 15.000 sarti tutuyor.
		"required_client_version_min" => "15.000",

		/* ⚠️ IKISI DE `$androidversion` OLMALI (N-7 · D-140).
		   `recommended_app_version` ONCEDEN sabit "15.100" yaziliyordu. APK'nin
		   gercek surumu ise **2.000** (aapt2: versionName='2.000', code 2000).
		   Client "2.000 < 15.100" gorup oyun icinde GUNCELLEME UYARISI cikariyordu.
		   ⇒ Iki alan da ayni kaynaktan gelmeli; yoksa APK her acilista
		     "guncelleme var" der ve oyuncu guncelleyemez (yeni surum yok). */
		"required_app_version" => "$androidversion",
		"recommended_app_version" => "$androidversion",

		/* ⚠️ BU SAYIYI ONBELLEK KIRMAK ICIN KULLANMA — ise yaramaz (2026-08-09'da
		   denendi, 2 yapildi, hicbir sey degismedi; sonra geri alindi).
		   Erisim logu istemcinin GERCEK istegini gosteriyor:
		       /res/sfgame3/lang/15.200/sfgame_en.bin?date=20260809&v=15.200.230406.1
		   Yani dil paketini tazeleyen sey `date=YYYYMMDD` — paket GUNDE BIR kez
		   yenileniyor. Dil dosyasini degistirdiginde oyuncular en gec ERTESI GUN
		   goruyor. Hemen gormek gerekiyorsa tarayici onbellegi temizlenmeli.
		   `res/sfgame3/lang/.htaccess` bu yuzden `no-cache, must-revalidate`
		   gonderiyor: ayni gun icinde bile degisiklik yakalanabilsin diye. */
		"language_version" => 1,
		"language_path" => "https://{$varlikHost}/res/sfgame3/lang/",
		"allow_world_selection" => true,

		/* ⚠️ `https://` OLMAK ZORUNDA — ONCEDEN `http://` idi.
		   APK `targetSdkVersion=31`; Android 9'dan (API 28) beri sifresiz HTTP
		   VARSAYILAN OLARAK ENGELLI. Bu alan `http://` kalirsa Android istemci
		   varlik/kaynak dizinine hic ulasamaz — web tarayicisinda sorun
		   cikmadigi icin fark edilmesi zor bir hataydi. */
		"resource_directory" => "https://{$varlikHost}/res/sfgame3",
		"language_code" => "{$defLang}",
		// Itemshop'taki "Support" linki → kendi destek sayfamiz (client %...% yer tutucularini doldurur).
		"link_support" => "https://{$servisHost}/support/?playerid=%playerid%&serverid=%serverid%&lang=%language%",
		"link_forum" => "", #"https://s1.sfgame.de/link.php?game_id=1&lang=%language%&type=forum",
		"link_manual" => "", #"https://cfg.sfgame.de/link.php?game_id=1&lang=%language%&type=manual",
		"tv_poll_interval_short" => 60,
		"tv_poll_interval_long" => 5,
		"tv_function_name" => "flimmerkiste",
		"dungeon_video_url" => "https://{$varlikHost}/res/sfgame3/assets/video/dot_wizard/dot_wizard23_intro.mp4",
		"sso" => [
		  "domain" => "sso.playa-games.com"
		  ],
		"cookie" => [
		  "consent" => [
			"playa" => [
			  "name" => "playa-cookie-consent"
			  ]
			]
		  ],
		"tracking" => [
		  "signup" => [
			"url" => "", #"https://%server_domain%/marketing/map.php?a=signup&b=%cid%&c=%player_id%&d=1&e=%server_id%&is_mobile=1",
			"function" => "default_phandler",
			"adjust" => "33i4et",
			"adjust_ios" => "4rv53h",
			"adjust_android" => "33i4et"
			],
		  "email_validated" => [
			"url" => "", #"https://%server_domain%/marketing/map.php?a=email_validated&b=%cid%&c=%player_id%&d=1&e=%server_id%&is_mobile=1",
			"function" => "default_phandler",
			"adjust" => "oqz1c6",
			"adjust_ios" => "gqyw29",
			"adjust_android" => "oqz1c6"
			],
		  "188" => [
			"url" => "", #"https://%server_domain%/marketing/map.php?a=188&b=%cid%&c=%player_id%&d=1&e=%server_id%&is_mobile=1",
			"function" => "default_phandler",
			"adjust" => "6ywtoy",
			"adjust_ios" => "ftudil",
			"adjust_android" => "6ywtoy"
			],
		  "197" => [
			"url" => "", #"https://%server_domain%/marketing/map.php?a=197&b=%cid%&c=%player_id%&d=1&e=%server_id%&is_mobile=1",
			"function" => "default_phandler",
			"adjust" => "ix96nl",
			"adjust_ios" => "3gtzxo",
			"adjust_android" => "ix96nl"
			],
		  "payment_done" => [
			"url" => "", #"https://%server_domain%/marketing/map.php?a=payment_done&b=%cid%&c=%player_id%&d=1&e=%server_id%&is_mobile=1",
			"function" => "default_phandler"
			],
		  "payment_done_first" => [
			"url" => "", #"https://%server_domain%/marketing/map.php?a=payment_done_first&b=%cid%&c=%player_id%&d=1&e=%server_id%&is_mobile=1",
			"function" => "default_phandler"
			],
		  "accountlogin" => [
			"url" => "", #"https://%server_domain%/marketing/map.php?a=accountlogin&b=%cid%&c=%player_id%&d=1&e=%server_id%&is_mobile=1",
			"function" => "default_phandler"
			],
		  "appstart" => [
			"url_windows" => "", #"https://cfg.sfgame.net/marketing/map.php?a=appstart&b=%cid%&player_id=%player_id%&d=1&server_id=%server_id%&screen=%screen%&os=%os%&language=%language%&timezone=%timezone%&platform=steam"
			]
		  ],
		"payment" => [
		  "extras" => [
			"coupons" => [
			  // Client itemshop'ta "Buy" deyince BU URL'i açar ve <...> yer tutucularını doldurur.
			  // Boş bırakılırsa client about:blank açıp kapatır (bkz DECISIONS D-17).
			  // <paymentid> = ShopCheckout yanıtındaki `id` = shop_orders.id → Bitcoin ödeme ekranımız.
			  "url" => "https://{$servisHost}/payment/pay.php?ref=<playerid>_<paymentid>_<serverid>_<gameid>",
			  // Kupon kodu BURAYA POST ediliyor (istemci: UseVoucherCommand → WWWForm
			  // → CustomRequest.Send). Bos birakilirsa "Cash Coupon" hicbir sey yapmaz.
			  // Yanit JSON olmali: istemci ilk `{` karakterinden itibaren ayristiriyor
			  // (`VoucherDialog_OnSuccess` → String.IndexOf(metin, 123)).
			  "api" => "https://{$servisHost}/payment/coupon.php",
			  ],
			"offerwall" => [
			  "function" => "offerwall",
			  "parameters" => [
				"<playerid>_<paymentid>_<serverid>_<gameid>"
				]
			  ]
			],
		  "coupons" => [
			"api" => "", #"https://coins.playa-games.com"
			]
		  ],
		/* ─── SUNUCU LISTESI — oyun ICINDEKI sunucu secme ekrani  (D-246) ────────
		   Istemci bu listeyi okuyup giris ekranindaki sunucu secicisini kuruyor.
		   ⚠️ ONCEDEN TEK SATIRDI: liste yalniz s1'i tasidigi icin oyuncu APK'da
		      da web'de de baska sunucu GOREMIYORDU.
		   ⚠️ `d` alani ALT ALAN ADI: istemci istegi dogrudan oraya atar
		      (`https://<d>/req.php?req=...`). `settings.php` artik veritabanini
		      HTTP_HOST'tan sectigi icin (D-240) her alt alan adi kendi DB'sine
		      duser — burada ekstra bir sey yapmak gerekmiyor.
		   ⚠️ `$sfServerPasswords` (settings.php) sunucu SAYISININ tek kaynagi:
		      yeni sunucu acmak = oraya bir satir. Burasi ondan turuyor, iki yerde
		      ayri liste tutulmuyor. */
		"servers" => sf_client_server_list($clientWeb, $countryCode),
	];
	if ($dogrudanDunya) {
		$config['server_domain'] = $dogrudanDunyaHost;
	}
	echo json_encode($config, JSON_PRETTY_PRINT);
?>
