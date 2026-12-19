<?php

/**
 * Istegi bir HATA ile bitirir.
 *
 * ⛔ BU FONKSIYON HIC TANIMLI DEGILDI. `req.php` yedi yerden cagiriyordu ve her
 *    biri "Call to undefined function exit_fixed()" ile FATAL veriyordu — istemci
 *    BOS yanit aliyor, ekran sonsuza kadar yukleniyordu. Etkilenen eylemler:
 *      groupraiddeclare · groupattackdeclare · groupreadyattack ·
 *      groupreadydefense · playerpotionkill · rolldice
 *    (log/error.log 2026-08-10 02:13'e kadar uc kez kaydetmis; lonca saldiri/
 *     savunma butonlarinin "calismiyor" gorunmesinin sebebi buydu.)
 *
 * ⚠️ Metin dogrudan EKRANA yazilmaz: `&Error:<anahtar>` istemcinin kendi dil
 *    paketinde `error_<anahtar>_title/_text` olarak aranir (bosluklar alt
 *    cizgiye donusur). Bu yuzden buraya duz cumle degil, dil paketinde
 *    KARSILIGI OLAN bir anahtar verilmeli.
 */
function exit_fixed(string $mesaj = ''): void
{
	if ($mesaj === '') {
		$mesaj = 'Error:';
	}
	if ($mesaj[0] === '&') {
		$mesaj = substr($mesaj, 1);
	}
	exit('&' . $mesaj);
}

/* ═══ HELLEVATOR DOVUS GECMISI ═══════════════════════════════════════════════
   Kale savaslariyla (D-199) AYNI desen: dovus bitince ekrani cizen paketler
   oldugu gibi saklanir, gecmisten acilinca yeniden URETILMEDEN geri verilir.

   ── ISTEMCI TARAFI (wasm + global-metadata.dat'tan okundu, tahmin YOK) ──
   `FightType` enum'unda Hellevator'un adi **GuildTournament = 18** (dil
   paketindeki `gt_` oneki de bundan). `FightLocaHelper_GetFightTypeTextID`
   20 girisli bir tablodan okuyor; 18 → `event_name_gt` = **"Hellevator"**
   (listedeki alt satir). Ust satiri `MailLocaHelper_GetOpponentText` uretiyor:
   tip 18 icin dusman alanini SAYIYA cevirip `QuestLocaHelper_MonsterTextID`
   ile `monster_name_<id>` anahtarini ariyor.
   ⇒ Dusman alanina **canavarin ID'si** yazilir (Hellevator canavarlari
     6000..6077, `Monster::getHellevatorMonster`). Boylece ad oyuncunun KENDI
     dilinde cikar. Sayiya cevrilemeyen bir metin gonderilseydi istemci onu
     oldugu gibi basardi — o zaman da tek dile cakilirdik.

   ⚠️ GECMIS ANAHTARI `ID*10 + tip` ve `playercombatlogview` tipi `% 10` ile
      okuyor ⇒ **18 bu semaya SIGMAZ.** Bu yuzden anahtarda **7** kullaniliyor
      (sunucunun urettigi hicbir kayit 7 kullanmiyor: 0 arena · 2 lonca ·
      3 akin · 8/9 kale), listede GOSTERILEN tip ise 18. Anahtar rakami ile
      gosterilen tip AYNI OLMAK ZORUNDA DEGIL — anahtar tamamen sunucu ici.
      Ileride "lonca portali" (7) kayitlari eklenirse burasi degistirilmeli. */

/** Tablo yoksa yaratir. Kurulamazsa ozellik sessizce kapali kalir. */
function sf_hell_ensure_fightlog_schema(PDO $db): void
{
	static $yapildi = false;
	if ($yapildi) { return; }
	$yapildi = true;
	try {
		$db->exec(
			"CREATE TABLE IF NOT EXISTS hellevatorfightlogs (
				ID INT NOT NULL AUTO_INCREMENT,
				player INT NOT NULL DEFAULT 0,
				floor INT NOT NULL DEFAULT 0,
				monster INT NOT NULL DEFAULT 0,
				won TINYINT(1) NOT NULL DEFAULT 0,
				log MEDIUMTEXT NOT NULL,
				reward VARCHAR(255) NOT NULL DEFAULT '',
				time INT NOT NULL DEFAULT 0,
				PRIMARY KEY (ID),
				KEY player (player),
				KEY time (time)
			) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"
		);
	} catch (Throwable $e) {
		// tablo kurulamadi — gecmis yazilmaz, dovus akisi bozulmaz
	}
}

/** Oyuncu basina saklanan en fazla kayit. Istemci listeyi zaten 100'de kesiyor. */
if (!defined('SF_HELL_FIGHTLOG_KEEP')) { define('SF_HELL_FIGHTLOG_KEEP', 100); }

/**
 * Biten bir Hellevator dovusunu gecmise yazar.
 *
 * ⚠️ Basarisizlik dovusu IPTAL ETMEZ — oduller bu noktada zaten islenmis
 *    durumda. Kayit kaybolur, oyun akisi devam eder (kale kaydindaki kural).
 * ⚠️ Kale kaydinin tersine BUDAMA VAR: Hellevator'da gunde yuzlerce dovus
 *    yapilabiliyor, kale savasi gunde birkac tane. Budamasak tablo tek
 *    oyuncuyla bile MB'larca buyurdu ve fazlasi hicbir zaman GORUNMUYOR.
 *
 * @param array $k player, floor, monster, won, log, reward, time
 */
function sf_hell_store_fightlog(PDO $db, array $k): void
{
	sf_hell_ensure_fightlog_schema($db);
	try {
		$pid = (int) ($k['player'] ?? 0);
		if ($pid <= 0) { return; }

		$st = $db->prepare(
			"INSERT INTO hellevatorfightlogs (player, floor, monster, won, log, reward, time)
			 VALUES (:p, :f, :m, :w, :l, :r, :t)"
		);
		$st->execute([
			':p' => $pid,
			':f' => (int) ($k['floor'] ?? 0),
			':m' => (int) ($k['monster'] ?? 0),
			':w' => (int) ($k['won'] ?? 0),
			':l' => (string) ($k['log'] ?? ''),
			':r' => mb_substr((string) ($k['reward'] ?? ''), 0, 255),
			':t' => (int) ($k['time'] ?? 0),
		]);

		/* Budama: en yeni SF_HELL_FIGHTLOG_KEEP kayit kalir.
		   `DELETE ... IN (SELECT ... FROM ayni tablo)` MySQL'de yasak; bu yuzden
		   once esik ID okunuyor, sonra tek bir aralik silmesi yapiliyor. */
		$cut = $db->prepare(
			"SELECT ID FROM hellevatorfightlogs WHERE player = :p
			 ORDER BY ID DESC LIMIT 1 OFFSET " . (int) SF_HELL_FIGHTLOG_KEEP
		);
		$cut->execute([':p' => $pid]);
		$cutId = $cut->fetchColumn();
		if ($cutId !== false) {
			$db->prepare("DELETE FROM hellevatorfightlogs WHERE player = :p AND ID <= :id")
				->execute([':p' => $pid, ':id' => (int) $cutId]);
		}
	} catch (Throwable $e) {
		// gecmis kaydi kayboldu; dovus sonucu oyuncuya zaten donuyor
	}
}

/* ═══ PET DOVUS GECMISI (ZINDAN + ARENA) ═════════════════════════════════════
   Kullanici bildirimi 2026-08-15: *"Pet savaslarinin battleloga islenmesi."*

   ── DURUM (olculdu) ──
   Iki pet dovus handler'i da dovus paketlerini URETIYOR ama HICBIR YERE
   SAKLAMIYORDU ⇒ dovus ekranda oynuyor, gecmiste hic gorunmuyordu.

   ── ISTEMCI TIPI — IKI AYRI PET DOVUSU VAR ──
   Gercek `FightType` enum'u (global-metadata.dat, 2026-08-10 olcumu):
     … **13 PetsDungeon** · **14 PetsAttack** · 15 PetsDefend · 16 Underworld · 17 GuildPet …
   Handler'lar farkli tip gonderiyor:
     `petsdungeonfight` → `fightheader.fighters:13/...`   (pet zindani, TEKIL paket)
     `petspvpfight`     → `fightheaderN.fighters:14/...`  (pet areni, NUMARALI paket)

   ⛔ ILK SURUMDE YALNIZ 14 (arena) BAGLANMISTI ve kullanici *"pet battleloglari
      gelmiyor"* dedi. Olculdu: istek kaydinda `petsdungeonfight` 6 kez cagrilmis,
      `petspvpfight` HIC. Yani oynanan sey ZINDAN'di.
      **DERS: hangi act'in kullanildigini VARSAYMA — `sf_anticheat_requests`ten OLC.**

   ⇒ Tablo `ftype` kolonunda GOSTERILEN tipi saklar (13 zindan · 14 arena).

   ⚠️ ANAHTAR RAKAMI 4 — `ID*10 + rakam` semasi TEK HANE aliyor. Doluydu:
      0 arena · 2 lonca · 3 raid · 7 Hellevator(gosterim 18) · 8/9 kale.
      Bos olanlar 1,4,5,6 idi → pet dovusleri icin **4**.
      ⚠️ IKI TIP DE AYNI TABLOYU ve AYNI anahtar rakamini paylasir; gosterilen tip
         `ftype`den gelir. Boylece kit olan rakamlardan yalniz BIRI harcanir.
      (Hellevator'daki ayni desen: anahtar 7, gosterim 18.)

   ⚠️ Kale kaydinin tersine BUDAMA VAR — Hellevator'daki gerekcenin aynisi:
      pet zindani/areni gunde cok kez oynanabiliyor. */

/** Tablo yoksa yaratir. Kurulamazsa ozellik sessizce kapali kalir. */
function sf_pet_ensure_fightlog_schema(PDO $db): void
{
	static $yapildi = false;
	if ($yapildi) { return; }
	$yapildi = true;
	try {
		$db->exec(
			"CREATE TABLE IF NOT EXISTS petfightlogs (
				ID INT NOT NULL AUTO_INCREMENT,
				player INT NOT NULL DEFAULT 0,
				enemy INT NOT NULL DEFAULT 0,
				enemyname VARCHAR(32) NOT NULL DEFAULT '',
				ftype TINYINT NOT NULL DEFAULT 14,
				won TINYINT(1) NOT NULL DEFAULT 0,
				log MEDIUMTEXT NOT NULL,
				reward VARCHAR(255) NOT NULL DEFAULT '',
				time INT NOT NULL DEFAULT 0,
				PRIMARY KEY (ID),
				KEY player (player),
				KEY time (time)
			) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"
		);
		/* Tablo ONCEKI surumde `ftype` KOLONSUZ olusmus olabilir (ilk surum yalniz
		   arenayi bagliyordu). `CREATE TABLE IF NOT EXISTS` mevcut tabloyu
		   degistirmez, o yuzden kolon ayrica ve KORUMALI ekleniyor. */
		try {
			$db->exec("ALTER TABLE petfightlogs ADD COLUMN ftype TINYINT NOT NULL DEFAULT 14");
		} catch (Throwable $e) {
			// kolon zaten var — normal
		}
	} catch (Throwable $e) {
		// tablo kurulamadi — gecmis yazilmaz, dovus akisi bozulmaz
	}
}

/** Oyuncu basina saklanan en fazla kayit (Hellevator ile ayni gerekce). */
if (!defined('SF_PET_FIGHTLOG_KEEP')) { define('SF_PET_FIGHTLOG_KEEP', 100); }

/**
 * Biten bir pet PvP dovusunu gecmise yazar.
 *
 * ⚠️ Basarisizlik dovusu IPTAL ETMEZ — oduller bu noktada zaten islenmis
 *    durumda. Kayit kaybolur, oyun akisi devam eder.
 *
 * @param array $k player, enemy, enemyname, ftype, won, log, reward, time
 *               ftype: 13 = pet zindani · 14 = pet areni (varsayilan 14)
 */
function sf_pet_store_fightlog(PDO $db, array $k): void
{
	sf_pet_ensure_fightlog_schema($db);
	try {
		$pid = (int) ($k['player'] ?? 0);
		if ($pid <= 0) { return; }

		/* Bilinmeyen bir tip gelirse arenaya dus — istemci en azindan cizebilsin.
		   ★ 17 (GuildPet = Hydra) 2026-08-16'da eklendi: Hydra da bir pet dovusu,
		     ayni tabloyu ve ayni anahtar rakamini (4) paylasiyor. Boylece kit olan
		     tek haneli anahtarlardan YENI BIR TANE HARCANMIYOR. */
		$ftype = (int) ($k['ftype'] ?? 14);
		if ($ftype !== 13 && $ftype !== 14 && $ftype !== 17) { $ftype = 14; }

		$st = $db->prepare(
			"INSERT INTO petfightlogs (player, enemy, enemyname, ftype, won, log, reward, time)
			 VALUES (:p, :e, :n, :ft, :w, :l, :r, :t)"
		);
		$st->execute([
			':p' => $pid,
			':e' => (int) ($k['enemy'] ?? 0),
			':n' => mb_substr((string) ($k['enemyname'] ?? ''), 0, 32),
			':ft' => $ftype,
			':w' => (int) ($k['won'] ?? 0),
			':l' => (string) ($k['log'] ?? ''),
			':r' => mb_substr((string) ($k['reward'] ?? ''), 0, 255),
			':t' => (int) ($k['time'] ?? 0),
		]);

		/* Budama: `DELETE ... IN (SELECT ... FROM ayni tablo)` MySQL'de yasak;
		   once esik ID okunur, sonra tek aralik silmesi yapilir. */
		$cut = $db->prepare(
			"SELECT ID FROM petfightlogs WHERE player = :p
			 ORDER BY ID DESC LIMIT 1 OFFSET " . (int) SF_PET_FIGHTLOG_KEEP
		);
		$cut->execute([':p' => $pid]);
		$cutId = $cut->fetchColumn();
		if ($cutId !== false) {
			$db->prepare("DELETE FROM petfightlogs WHERE player = :p AND ID <= :id")
				->execute([':p' => $pid, ':id' => (int) $cutId]);
		}
	} catch (Throwable $e) {
		// gecmis kaydi kayboldu; dovus sonucu oyuncuya zaten donuyor
	}
}

/* ═══ UNDERWORLD (LURE HERO) DOVUS GECMISI ═══════════════════════════════════
   Kullanici bildirimi 2026-08-15: *"Underworld Lure Hero ile yapilan savaslarin
   battlelog'a yansimamasi."*

   ── ISTEMCI TIPI ──
   `underworldattack` canliya `fightheaderN.fighters:16/...` gonderiyor ⇒ **16 Underworld**
   (gercek `FightType` enum'u, `sf/account.php` icinde belgeli).

   ⚠️ ANAHTAR RAKAMI 6. Dolu olanlar: 0 arena · 2 lonca · 3 raid · 4 pet(13/14) ·
      7 Hellevator(gosterim 18) · 8/9 kale. Bosta 1,5,6 kaldi → 16'nin son hanesi.

   ⚠️ DUSMAN ALANI **AD** (sayi degil). Underworld rakibi GERCEK BIR OYUNCU
      (`SELECT players.* … WHERE players.ID = :ID`). Mevcut alti veri noktasi net
      bir kural veriyor:
        oyuncu/lonca rakip → AD   (0 arena · 2/3 lonca · 8/9 kale · 14 pet areni)
        canavar rakip      → SAYI (18 Hellevator · 13 pet zindani)
      Pet zindaninda bu ayrimi kacirip `[monster_name_000]` cikmisti (D-223 EK-2).

   ⚠️ ODUL PAKETI FARKLI: underworld `fightresult.underworldpillage:` kullaniyor,
      digerlerindeki `battlereward` DEGIL. Tekrar oynatmada da o anahtar gider.

   ⚠️ SIRA ONEMLI: `fightadditionalplayers.r` savas basliklarindaki NEGATIF id'leri
      tanimliyor ve basliklardan ONCE gelmeli (D-87). Saklanan log bu sirayi
      korur — canliya giden dizelerin KOPYASIDIR, yeniden uretilmez (D-223 EK-2 dersi). */

/** Tablo yoksa yaratir. Kurulamazsa ozellik sessizce kapali kalir. */
function sf_uw_ensure_fightlog_schema(PDO $db): void
{
	static $yapildi = false;
	if ($yapildi) { return; }
	$yapildi = true;
	try {
		$db->exec(
			"CREATE TABLE IF NOT EXISTS underworldfightlogs (
				ID INT NOT NULL AUTO_INCREMENT,
				player INT NOT NULL DEFAULT 0,
				enemy INT NOT NULL DEFAULT 0,
				enemyname VARCHAR(32) NOT NULL DEFAULT '',
				won TINYINT(1) NOT NULL DEFAULT 0,
				log MEDIUMTEXT NOT NULL,
				reward VARCHAR(255) NOT NULL DEFAULT '',
				time INT NOT NULL DEFAULT 0,
				PRIMARY KEY (ID),
				KEY player (player),
				KEY time (time)
			) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"
		);
	} catch (Throwable $e) {
		// tablo kurulamadi — gecmis yazilmaz, dovus akisi bozulmaz
	}
}

/** Oyuncu basina saklanan en fazla kayit (lure gunluk sinirli ama yine budaniyor). */
if (!defined('SF_UW_FIGHTLOG_KEEP')) { define('SF_UW_FIGHTLOG_KEEP', 100); }

/**
 * Biten bir Underworld (lure hero) dovusunu gecmise yazar.
 *
 * ⚠️ Basarisizlik dovusu IPTAL ETMEZ — ruh/odul bu noktada zaten islenmis durumda.
 *
 * @param array $k player, enemy, enemyname, won, log, reward, time
 */
function sf_uw_store_fightlog(PDO $db, array $k): void
{
	sf_uw_ensure_fightlog_schema($db);
	try {
		$pid = (int) ($k['player'] ?? 0);
		if ($pid <= 0) { return; }

		$st = $db->prepare(
			"INSERT INTO underworldfightlogs (player, enemy, enemyname, won, log, reward, time)
			 VALUES (:p, :e, :n, :w, :l, :r, :t)"
		);
		$st->execute([
			':p' => $pid,
			':e' => (int) ($k['enemy'] ?? 0),
			':n' => mb_substr((string) ($k['enemyname'] ?? ''), 0, 32),
			':w' => (int) ($k['won'] ?? 0),
			':l' => (string) ($k['log'] ?? ''),
			':r' => mb_substr((string) ($k['reward'] ?? ''), 0, 255),
			':t' => (int) ($k['time'] ?? 0),
		]);

		$cut = $db->prepare(
			"SELECT ID FROM underworldfightlogs WHERE player = :p
			 ORDER BY ID DESC LIMIT 1 OFFSET " . (int) SF_UW_FIGHTLOG_KEEP
		);
		$cut->execute([':p' => $pid]);
		$cutId = $cut->fetchColumn();
		if ($cutId !== false) {
			$db->prepare("DELETE FROM underworldfightlogs WHERE player = :p AND ID <= :id")
				->execute([':p' => $pid, ':id' => (int) $cutId]);
		}
	} catch (Throwable $e) {
		// gecmis kaydi kayboldu; dovus sonucu oyuncuya zaten donuyor
	}
}

/* ═══ PORTAL DOVUS GECMISI — IBLIS (tekil) + LONCA portali ═══════════════════
   Kullanici bildirimi 2026-08-15: *"Guildlerin Raidlerinin, PORTAL SAVASININ ve
   Hydra Savaslarinin battleloga yansiyip yansimadiginin bilgisi."*
   Olculdu: raid (tip 3) zaten dusuyordu, portal HICBIR YERE kaydedilmiyordu.

   ── ISTEMCI TIPLERI — IKI AYRI PORTAL VAR ──
   `playerportalbattle` → `fightheader.fighters:6/...`  **6 PlayerPortal** (Iblis)
   `groupportalbattle`  → `fightheader.fighters:7/...`  **7 GuildPortal**  (Lonca)
   Ikisinin de dil paketinde ETIKETI VAR (olculdu, sfgame_tr.bin):
     `lists_fight_type_6` = "Iblis kapisi" · `lists_fight_type_7` = "Klan kapisi"
   (Kiyas: Hydra'nin `lists_fight_type_17` anahtari YOK — o baglanirsa once dil
    paketine eklenmeli, yoksa listede ham anahtar cikar.)

   ⚠️ ANAHTAR RAKAMI 1 — `ID*10 + rakam` semasi TEK HANE aliyor ve 7 zaten
      Hellevator'da (gosterim 18). Dolu olanlar: 0 arena · 2 lonca · 3 raid ·
      4 pet(13/14) · 6 yeralti(16) · 7 Hellevator(18) · 8/9 kale.
      Bosta 1 ve 5 kalmisti → portal **1**'i alir, **5 Hydra'ya saklanir**.
      Pet tablosundaki desenin aynisi: IKI TIP DE ayni tabloyu ve ayni anahtar
      rakamini paylasir, GOSTERILEN tip `ftype` kolonundan gelir. Boylece kit
      olan rakamlardan yalniz BIRI harcanir.

   ⚠️ DUSMAN ALANI **SAYI** (ad degil). Portal rakibi CANAVAR:
        oyuncu/lonca rakip → AD   (0 arena · 2/3 lonca · 8/9 kale · 14 pet areni)
        canavar rakip      → SAYI (18 Hellevator · 13 pet zindani · 6/7 portal)
      Istemci alani `Int32.TryParse` ile cevirip `monster_name_<id>` ariyor.
      `Monster::__construct` id'yi NEGATIFE ceviriyor (`if($id>0) $this->ID *= -1`)
      ⇒ kayda `abs($monster->ID)` yazilir; Hellevator'da da boyle.
      Olculdu: lonca portali 500..549, iblis portali 550..600 — 1090 anahtarlik
      `monster_name_*` kumesinde HEPSI VAR, hicbiri `[monster_name_000]` cikmaz. */

/** Tablo yoksa yaratir. Kurulamazsa ozellik sessizce kapali kalir. */
function sf_portal_ensure_fightlog_schema(PDO $db): void
{
	static $yapildi = false;
	if ($yapildi) { return; }
	$yapildi = true;
	try {
		$db->exec(
			"CREATE TABLE IF NOT EXISTS portalfightlogs (
				ID INT NOT NULL AUTO_INCREMENT,
				player INT NOT NULL DEFAULT 0,
				guild INT NOT NULL DEFAULT 0,
				monster INT NOT NULL DEFAULT 0,
				ftype TINYINT NOT NULL DEFAULT 7,
				won TINYINT(1) NOT NULL DEFAULT 0,
				log MEDIUMTEXT NOT NULL,
				reward VARCHAR(255) NOT NULL DEFAULT '',
				time INT NOT NULL DEFAULT 0,
				PRIMARY KEY (ID),
				KEY player (player),
				KEY time (time)
			) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"
		);
	} catch (Throwable $e) {
		// tablo kurulamadi — gecmis yazilmaz, dovus akisi bozulmaz
	}
}

/** Oyuncu basina saklanan en fazla kayit. */
if (!defined('SF_PORTAL_FIGHTLOG_KEEP')) { define('SF_PORTAL_FIGHTLOG_KEEP', 100); }

/**
 * Biten bir portal dovusunu gecmise yazar.
 *
 * ⚠️ Basarisizlik dovusu IPTAL ETMEZ — kademe/HP guncellemeleri bu noktada zaten
 *    islenmis durumda. Kayit kaybolur, oyun akisi devam eder.
 *
 * @param array $k player, guild, monster, ftype, won, log, reward, time
 *               ftype: 6 = iblis portali (tekil) · 7 = lonca portali (varsayilan 7)
 */
function sf_portal_store_fightlog(PDO $db, array $k): void
{
	sf_portal_ensure_fightlog_schema($db);
	try {
		$pid = (int) ($k['player'] ?? 0);
		if ($pid <= 0) { return; }

		// Bilinmeyen bir tip gelirse lonca portalina dus — istemci en azindan cizebilsin.
		$ftype = (int) ($k['ftype'] ?? 7);
		if ($ftype !== 6 && $ftype !== 7) { $ftype = 7; }

		$st = $db->prepare(
			"INSERT INTO portalfightlogs (player, guild, monster, ftype, won, log, reward, time)
			 VALUES (:p, :g, :m, :ft, :w, :l, :r, :t)"
		);
		$st->execute([
			':p' => $pid,
			':g' => (int) ($k['guild'] ?? 0),
			':m' => abs((int) ($k['monster'] ?? 0)),
			':ft' => $ftype,
			':w' => (int) ($k['won'] ?? 0),
			':l' => (string) ($k['log'] ?? ''),
			':r' => mb_substr((string) ($k['reward'] ?? ''), 0, 255),
			':t' => (int) ($k['time'] ?? 0),
		]);

		/* Budama: `DELETE ... IN (SELECT ... FROM ayni tablo)` MySQL'de yasak;
		   once esik ID okunur, sonra tek aralik silmesi yapilir. */
		$cut = $db->prepare(
			"SELECT ID FROM portalfightlogs WHERE player = :p
			 ORDER BY ID DESC LIMIT 1 OFFSET " . (int) SF_PORTAL_FIGHTLOG_KEEP
		);
		$cut->execute([':p' => $pid]);
		$cutId = $cut->fetchColumn();
		if ($cutId !== false) {
			$db->prepare("DELETE FROM portalfightlogs WHERE player = :p AND ID <= :id")
				->execute([':p' => $pid, ':id' => (int) $cutId]);
		}
	} catch (Throwable $e) {
		// gecmis kaydi kayboldu; dovus sonucu oyuncuya zaten donuyor
	}
}

/* ═══ SEVIYE TAVANI ONARIMI ═══════════════════════════════════════════════════
   Kullanici bildirimi 2026-08-16: *"Oyuna 1000 lvl siniri koymus olmamiza ragmen
   1033 levele falan ulasanlar var canli oyunda."*

   Sinirin DELINME sebebi `Account::addExp()` icinde duzeltildi (dongude tavan
   kontrolu yoktu). Ama zaten asmis olan hesaplar kendiliginden duzelmez —
   burasi onlari onariyor.

   ⚠️ YALNIZ `lvl` ve `exp` duzeltilir. Fazla seviyelerde kazanilmis NITELIK
      PUANLARI geri ALINMAZ: geri almak yikici bir islem ve hangi puanin hangi
      seviyeden geldigi kayitli degil. Yani oyuncu tavana ceker ama biraz fazla
      nitelikle kalir. Bunu geri almak istenirse ayri ve bilincli bir karar olmali.
   ⚠️ `exp = 0`: tavandaki davranisin aynisi (bkz. addExp). */

function sf_normal_level_limit(): int
{
	return max(1, min(999, (int) ($GLOBALS['levelLimit'] ?? 999)));
}

/** Tek oyuncuyu tavana ceker. Degisiklik yapildiysa true. */
function sf_enforce_level_cap(PDO $db, array &$playerData): bool
{
	$cap = sf_normal_level_limit();
	if ($cap <= 0 || !isset($playerData['lvl'])) { return false; }
	if ((int)$playerData['lvl'] < $cap || ((int)$playerData['lvl'] === $cap && empty($playerData['exp']))) return false;

	$playerData['lvl'] = $cap;
	$playerData['exp'] = 0;
	try {
		$db->prepare('UPDATE players SET lvl = :l, exp = 0 WHERE ID = :i AND lvl >= :l2')
			->execute([':l' => $cap, ':i' => (int) $playerData['ID'], ':l2' => $cap]);
	} catch (Throwable $e) {
		// yazilamadi — bellekteki deger yine de dogru, bir sonraki giriste tekrar denenir
	}
	return true;
}

/**
 * TUM tabloyu tarar (tek seferlik / periyodik onarim).
 * @return int duzeltilen satir sayisi
 */
function sf_enforce_level_cap_all(PDO $db): int
{
	$cap = sf_normal_level_limit();
	if ($cap <= 0) { return 0; }
	try {
		$st = $db->prepare('UPDATE players SET lvl = :l, exp = 0 WHERE lvl > :l2 OR (lvl = :atCap AND exp > 0)');
		$st->execute([':l' => $cap, ':l2' => $cap, ':atCap' => $cap]);
		return $st->rowCount();
	} catch (Throwable $e) {
		return 0;
	}
}

// By Greg 100%

class Misc
{
	public static function getEvent() {
		$ce = &$GLOBALS['currEvent'];
		
		if ($ce == -1)
		{
			$year = date('Y');
			$month = date('n');
			
			$count = 0;
			$day_count = cal_days_in_month(CAL_GREGORIAN, $month, $year);

			for ($i = 1; $i <= $day_count; $i++)
			{
				$date = $year . '/' . $month . '/'. $i;
				$get_name = date('l', strtotime($date));
				$day_name = substr($get_name, 0, 3);
				
				if($day_name == 'Sat')
				{
					$count++;
				}
			}
			
			$ce = $count % 5;
			if ($ce == 0)
				$ce = 1;
		}
		
		/* ⚠️ 2026-08-09 — BU FONKSIYON FIILEN OLUYDU, YENIDEN BAGLANDI.

		   ESKI HAL: bayraklar `$ce` (currEvent) SAYISINA gore veriliyordu:
		       if ($ce > 4 && $ce < 10) { hepsi 1 }
		       else switch($ce) { case 1..4 }
		   Ama `sf_get_event_presets()` tablosundaki currEvent degerleri
		   0, 8, 10, 11, 12, 14, 15, 17, 22, 25, 27, 31, 100..105.
		   Bu araliklardan SADECE 8 eslesiyor ⇒ diger 18 preset'in HEPSINDE
		   dort bayrak da 0 donuyordu. Yani "event aktif ama hicbir bonus yok".
		   Kullanicinin "eventler soylediklerini vermiyor" sikayetinin bir yarisi buydu.

		   ⚠️ IKINCI SORUN — bayrak tetiklendiginde bonus DUSUYORDU:
		       $goldbonus = 5  ama  $event_goldbonus = 2
		       $epicbonus  = 60 ama  $event_epicbonus  = 50
		   Yani tek eslesen event (8) altin ve epic sansini AZALTIYORDU.
		   ⇒ Cagiranlar artik yalnizca event degeri temelden BUYUKSE degistiriyor
		     (bkz. generateQuest / genItem'daki `max(...)`).

		   YENI HAL: bayraklar `$currSpecialSub` BIT MASKESINDEN okunuyor — client
		   hangi olayi ilan ediyorsa sunucu da onu uyguluyor. Bit haritasi
		   sf/eventcore.php'de, bes ayri koddan bagimsiz olarak dogrulandi. */
		$b1 = 0; // XP Bonus
		$b2 = 0; // Gold Bonus
		$b3 = 0; // Mush Bonus
		$b4 = 0; // Epic Bonus

		$wd = date('D');
		// Hafta ici kapaliysa: bayraklar verilmez ama `$ce` KORUNUR.
		// (Eskiden `return array(0,0,0,0,0)` deniyordu; bu, `getEvent()[0]` ile
		//  event numarasina bakan cagiranlari da bozuyordu.)
		if ($wd != 'Sat' && $wd != 'Sun' && !empty($GLOBALS["event_onlyWeekend"])) {
			return array($ce, 0, 0, 0, 0);
		}

		if (function_exists('sf_event_on')) {
			$b1 = sf_event_on('xp')             ? 1 : 0;
			$b2 = sf_event_on('gold')           ? 1 : 0;
			$b3 = sf_event_on('luckyday')       ? 1 : 0;  // "Crazy Mushroom Harvest"/Lucky Day dilimi
			$b4 = sf_event_on('epic_adventure') ? 1 : 0;
		}

		return array($ce, $b1, $b2, $b3, $b4);
	}
	
	public static function getNow($time = null)
	{
		$time = $time ?? $GLOBALS["CURRTIME"];

		$datetime1 = new DateTime("2010-01-01");
		$datetime2 = new DateTime(date("Y-m-d", $time));

		$difference = $datetime1->diff($datetime2);

		$now = $difference->m * 32 + $difference->d;

		return $now;
	}
	
	public static function biggest($nums)
	{
		if(!is_array($nums))
			return $nums;
		
		$ret = 0;
		
		for($i = 0; $i < count($nums); $i++)
		{
			if ($nums[$i] > $ret)
				$ret = $nums[$i];
		}
		
		return $ret;
	}
	
	public static function isIpBlocked($ip)
	{
		// By Greg
		
		$qry = $GLOBALS["db"]->prepare("SELECT Count(id) AS c FROM ipbans WHERE ip = :ip");
		
		$qry->bindParam(":ip", $ip);
		
		$qry->execute();
		
		return $qry->fetchAll()[0]["c"] > 0;
	}
	
	/**
	 * KAYIT sayimi icin guvenilir istemci IP'si  (Faz 10 · N4e)
	 *
	 * ⚠️ NEDEN AYRI BIR FONKSIYON: `getClientIp()` `HTTP_CLIENT_IP` /
	 * `HTTP_X_FORWARDED_FOR` gibi **ISTEMCI KONTROLLU** basliklari
	 * `REMOTE_ADDR`'dan ONCE okur. Bir hesap sinirini oraya dayamak, siniri
	 * "istege bir baslik ekle" kadar kolay atlatilabilir kilardi.
	 *
	 * Burada varsayilan DAIMA `REMOTE_ADDR`'dir; yonlendirilmis basliklara
	 * yalnizca istek `$trustedProxyIps` listesindeki bir vekilden geliyorsa
	 * bakilir (Cloudflare/nginx senaryosu).
	 *
	 * ⚠️ `getClientIp()`in aksine ozel/yerel araliklar ELENMEZ — yerel
	 * gelistirmede de gercek bir deger doner (muafiyet listesi bunun icindir).
	 */
	/**
	 * `$trustedProxyIps` girdisi bu IP'yi kapsiyor mu?  (N-7 · D-125)
	 *
	 * ⚠️ NEDEN GEREKLI: eskiden eslesme `in_array(..., true)` yani TAM METIN
	 * karsilastirmasiydi. Tek bir vekil (nginx `10.0.0.1`) icin yeterliydi ama
	 * **Cloudflare icin CALISMAZ**: CF kenar sunucularini tek tek degil, CIDR
	 * bloklari halinde yayinliyor (`173.245.48.0/20` gibi ~15 IPv4 + IPv6 blogu,
	 * on binlerce adres). Tam metin eslesmesiyle hicbiri tutmaz → `REMOTE_ADDR`
	 * guvenilmez sayilir → her oyuncu ayni CF kenar IP'siyle gorunur →
	 * `$maxAccountsPerIp` sinirini N kisiden sonra HERKES icin kilitler.
	 *
	 * ⚠️ Test edilebilir olsun diye `public`: guvenlik acisindan kritik bir
	 *    karsilastirma, dogrudan birim testi kapsulleme temizliginden degerli.
	 *    Bkz. `scratchpad/ip_limit_harness.php`.
	 *
	 * Girdi bicimleri: tam IP (`10.0.0.1`) VEYA CIDR (`173.245.48.0/20`,
	 * `2400:cb00::/32`). Bozuk girdi = eslesme YOK (asla "guven" tarafina dusme).
	 */
	public static function ipMatchesTrusted(string $ip, string $entry): bool
	{
		$entry = trim($entry);
		if ($ip === '' || $entry === '') { return false; }
		if (!str_contains($entry, '/')) { return $ip === $entry; }

		[$net, $bitsRaw] = explode('/', $entry, 2);
		if (!ctype_digit($bitsRaw)) { return false; }
		$bits = (int) $bitsRaw;

		$binIp  = @inet_pton($ip);
		$binNet = @inet_pton(trim($net));
		if ($binIp === false || $binNet === false) { return false; }
		// IPv4 (4 bayt) ile IPv6 (16 bayt) karsilastirilmaz
		if (strlen($binIp) !== strlen($binNet)) { return false; }

		// ⚠️ `/0` HERKESI kapsar — yani "her istemciye guven" demek olurdu.
		//    Yanlislikla yazilirsa butun IP korumasini sessizce kapatir; reddediyoruz.
		if ($bits <= 0 || $bits > strlen($binNet) * 8) { return false; }

		$whole = intdiv($bits, 8);
		$rem   = $bits % 8;

		if ($whole > 0 && substr($binIp, 0, $whole) !== substr($binNet, 0, $whole)) {
			return false;
		}
		if ($rem === 0) { return true; }

		$mask = (~((1 << (8 - $rem)) - 1)) & 0xFF;
		return (ord($binIp[$whole]) & $mask) === (ord($binNet[$whole]) & $mask);
	}

	/**
	 * Guvenilir vekil listesi.  (D-128)
	 *
	 * ★ SIFIR AYAR: Cloudflare bloklari `sf/cloudflare_ips.php` icinde KODLA
	 *   BIRLIKTE GELIR. Kurulumda elle yapistirilacak bir liste YOK.
	 *   Once `settings.php`e 22 satir CIDR yazdirilacakti; kullanici hakli
	 *   olarak "ne kadar sacma" dedi — angarya ve unutulunca sessizce bozuluyor.
	 *
	 * `$trustProxy` (settings.php):
	 *   'auto' (varsayilan) → gomulu CF listesi + `$trustedProxyIps`teki EKLER
	 *   'none'              → hicbir vekile guvenilmez (ham REMOTE_ADDR)
	 *   'custom'            → YALNIZ `$trustedProxyIps` (CF listesi kullanilmaz)
	 *
	 * ⚠️ 'auto' YEREL GELISTIRMEYI ETKILEMEZ: `127.0.0.1` hicbir CF blogunda
	 *    degil → guvenilmez sayilir → `REMOTE_ADDR` aynen doner. Yani varsayilan
	 *    guvenli ve yerelde davranis DEGISMEZ.
	 *
	 * @return string[] CIDR ve/veya tam IP girdileri
	 */
	public static function trustedProxyList(): array
	{
		static $cache = null;

		$mode   = strtolower(trim((string) ($GLOBALS['trustProxy'] ?? 'auto')));
		$custom = array_values(array_filter(array_map(
			static fn($v): string => trim((string) $v),
			(array) ($GLOBALS['trustedProxyIps'] ?? [])
		), static fn(string $v): bool => $v !== ''));

		if ($mode === 'none')   { return []; }
		if ($mode === 'custom') { return $custom; }

		/* 'auto' — gomulu CF listesi bir kez okunur ve statik olarak tutulur.
		   ⚠️ Dosya yoksa/bozuksa SESSIZCE bos gecilir ve yalniz `$custom`
		      kullanilir: eksik bir veri dosyasi sunucuyu dusurmemeli. */
		if ($cache === null) {
			$cache = [];
			$f = __DIR__ . '/cloudflare_ips.php';
			if (is_file($f)) {
				$list = @include $f;
				if (is_array($list)) { $cache = $list; }
			}
		}

		return array_merge($cache, $custom);
	}

	public static function getRegistrationIp(): string
	{
		$remote = trim((string) ($_SERVER['REMOTE_ADDR'] ?? ''));
		$trusted = self::trustedProxyList();

		$isTrusted = false;
		foreach ($trusted as $entry) {
			if (self::ipMatchesTrusted($remote, (string) $entry)) { $isTrusted = true; break; }
		}

		/**
		 * ⚠️ SESSIZ ARIZA ALARMI  (D-128)
		 *
		 * Istek `CF-Connecting-IP` tasiyorsa Cloudflare'den GECMIS demektir.
		 * Ama gonderen adresi guvenilir listemizde YOKSA iki ihtimal var:
		 *   1) gomulu CF listesi ESKIMIS (CF yeni blok eklemis), YA DA
		 *   2) biri origin IP'sine DOGRUDAN baglanip basligi TAKLIT ediyor
		 * Ikisi de bilinmesi gereken seyler. Eskiden bu durum hicbir iz
		 * birakmadan gecerdi ve tek belirtisi "kimse hesap acamiyor" olurdu.
		 * ⇒ Artik hata loguna yaziliyor. Basligi YINE DE kullanmiyoruz
		 *    (taklit ihtimali) — sadece haber veriyoruz.
		 */
		if (!$isTrusted && !empty($_SERVER['HTTP_CF_CONNECTING_IP'])
		    && function_exists('sf_errlog_write')) {
			static $warned = false;
			if (!$warned) {
				$warned = true;   // istek basina TEK satir — log sismesin
				sf_errlog_write(
					'PROXY',
					'CF-Connecting-IP geldi ama kaynak guvenilir vekil listesinde YOK. '
					. 'Gomulu Cloudflare listesi eskimis olabilir (php scratchpad/_cf_ips_update.php) '
					. 'ya da biri origin IP\'sine dogrudan baglanip basligi taklit ediyor. '
					. 'kaynak=' . $remote
				);
			}
		}

		if ($remote !== '' && $isTrusted) {
			foreach (['HTTP_CF_CONNECTING_IP', 'HTTP_X_REAL_IP', 'HTTP_X_FORWARDED_FOR'] as $h) {
				if (empty($_SERVER[$h])) { continue; }
				// X-Forwarded-For: "istemci, vekil1, vekil2" → EN SOLDAKI istemcidir
				foreach (explode(',', (string) $_SERVER[$h]) as $cand) {
					$cand = trim($cand);
					if ($cand !== '' && filter_var($cand, FILTER_VALIDATE_IP) !== false) {
						return $cand;
					}
				}
			}
		}

		return $remote;
	}

	/**
	 * Istek gercekten HTTPS uzerinden mi geldi?  (D-130)
	 *
	 * ★ NEDEN GEREKLI: Cloudflare (ve her ters vekil) TLS'i KENDI sonlandirir.
	 *   Tarayici `https://s1.roadpvp.online` gorse bile origin sunucuya gelen
	 *   baglanti duz HTTP olabilir → `$_SERVER['HTTPS']` BOS gelir.
	 *
	 * ⚠️ BU BIR TEORI DEGIL, CANLIDA YASANDI (2026-08-02): `index.php`teki
	 *    HTTP→HTTPS yonlendirmesi bu yuzden tetiklendi. Ama cikti zaten
	 *    baslamisti (`<body>` yazilmisti) → `header()` sessizce basarisiz oldu,
	 *    ardindaki `exit` sayfayi oldurdu. Sonuc: oyun ekrani BOS geldi,
	 *    kaynak kodda yalniz `<head>` + bos `<body>` vardi.
	 *
	 * ⚠️ GUVENLIK: yonlendirilmis basliklar (`X-Forwarded-Proto`, `CF-Visitor`)
	 *    ISTEMCI KONTROLLUDUR. Yalnizca istek GUVENILIR bir vekilden geliyorsa
	 *    okunur — `getRegistrationIp()` ile ayni ilke. Aksi halde biri
	 *    `X-Forwarded-Proto: https` gonderip HTTPS zorlamasini atlatabilirdi.
	 */
	public static function isHttps(): bool
	{
		/* 1) Dogrudan TLS */
		$h = strtolower(trim((string) ($_SERVER['HTTPS'] ?? '')));
		if ($h !== '' && $h !== 'off') { return true; }

		/* ⚠️ Gevsek karsilastirma BILEREK: `SERVER_PORT` PHP'de DIZEDIR ('443').
		   Orijinal kod `!== 443` (int) yaziyordu; bu kosul HER ZAMAN dogru
		   donuyordu, yani port kontrolu hicbir zaman islemiyordu. */
		if ((string) ($_SERVER['SERVER_PORT'] ?? '') === '443') { return true; }

		/* 2) Guvenilir vekil arkasi */
		$remote = trim((string) ($_SERVER['REMOTE_ADDR'] ?? ''));
		$trusted = false;
		foreach (self::trustedProxyList() as $entry) {
			if (self::ipMatchesTrusted($remote, (string) $entry)) { $trusted = true; break; }
		}
		if (!$trusted) { return false; }

		if (strtolower(trim((string) ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? ''))) === 'https') {
			return true;
		}
		/* Cloudflare: CF-Visitor: {"scheme":"https"} */
		if (str_contains((string) ($_SERVER['HTTP_CF_VISITOR'] ?? ''), '"scheme":"https"')) {
			return true;
		}

		return false;
	}

	/**
	 * HTTPS mi? — GEVSEK surum, YALNIZ yonlendirme karari icin.  (D-132)
	 *
	 * ⛔ CANLIDA OYUN EKRANINI IKINCI KEZ BOSALTAN SEY BUYDU. Ders:
	 *
	 *   `isHttps()` (kati surum) yonlendirilmis basliga ancak `REMOTE_ADDR`
	 *   guvenilir vekil listesindeyse bakar. AMA DirectAdmin/LiteSpeed'de
	 *   `mod_remoteip` etkin: `REMOTE_ADDR` ZATEN GERCEK ZIYARETCI IP'sine
	 *   cevrilmis oluyor (kullanicinin `ipcheck.php` testi bunu gosterdi).
	 *   ⇒ Gercek IP hicbir Cloudflare blogunda degil → "guvenilmez" sayiliyor
	 *     → `CF-Visitor` okunmuyor → HTTPS yok saniliyor → yonlendirme
	 *     tetikleniyor → cikti zaten basladigi icin `header()` sessizce
	 *     basarisiz oluyor → `exit` sayfayi olduruyor. **415 baytlik bos govde.**
	 *   Yani IP'yi DOGRU yapan mekanizma, HTTPS tespitini BOZUYORDU.
	 *
	 * ⚠️ Burada basliga KOSULSUZ guveniliyor. Guvenlik acisi YOK: bu bilginin
	 *    tek etkisi "HTTP→HTTPS yonlendirmesi yapilsin mi". Birisi duz HTTP
	 *    uzerinden `X-Forwarded-Proto: https` uydurursa yalnizca KENDISI
	 *    yonlendirilmemis olur — baskasina zarari yok, yetki kazanmaz.
	 *    Kimlik/limit kararlari HALA kati `isHttps()` ve `getRegistrationIp()`
	 *    uzerinden yurur.
	 */
	public static function isHttpsLoose(): bool
	{
		if (self::isHttps()) { return true; }
		if (strtolower(trim((string) ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? ''))) === 'https') {
			return true;
		}
		if (str_contains((string) ($_SERVER['HTTP_CF_VISITOR'] ?? ''), '"scheme":"https"')) {
			return true;
		}
		return false;
	}

	/**
	 * Bu IP'den kac hesap ACILMIS? (`$maxAccountsPerIp` denetimi icin)
	 * Muaf IP'lerde ve IP bilinemiyorsa -1 doner → sinir UYGULANMAZ.
	 *
	 * ⚠️ `players.ip` DEGIL, `players.reg_ip` sayilir. Sebep: giris akisi
	 * (`accountlogin`) `ip`'yi her giriste UZERINE YAZAR ve oradaki
	 * `Misc::getClientIp()` ozel/yerel araliklari eledigi icin yerel/vekil
	 * arkasi girislerde `ip`'yi BOSALTIR. Yani `ip` = "son giris IP'si";
	 * kayit sayimi icin guvenilmez. `reg_ip` yalnizca kayitta yazilir, degismez.
	 */
	public static function countAccountsForIp(string $ip): int
	{
		if ($ip === '') { return -1; }
		if (in_array($ip, (array) ($GLOBALS['accountsPerIpExempt'] ?? []), true)) { return -1; }

		$qry = $GLOBALS['db']->prepare("SELECT COUNT(*) FROM players WHERE reg_ip = :ip");
		$qry->bindValue(':ip', $ip);
		$qry->execute();
		return (int) $qry->fetchColumn();
	}

	public static function getClientIp() {
		$headers = ['HTTP_CLIENT_IP', 'HTTP_X_FORWARDED_FOR', 'HTTP_X_FORWARDED', 'HTTP_X_CLUSTER_CLIENT_IP', 'HTTP_FORWARDED_FOR', 'HTTP_FORWARDED', 'REMOTE_ADDR'];
		foreach ($headers as $key) {
			if (array_key_exists($key, $_SERVER) === true) {
				foreach (explode(',', $_SERVER[$key]) as $ip) {
					$ip = trim($ip);

					if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) !== false) {
						return $ip;
					}
				}
			}
		}
	}
	
	public static function getCountryID($countryCode, $all = false) {
		$countryIDMap = [
			"ru" => 20, "fi" => 8, "ar" => 1, "tr" => 23, "nl" => 16,
			""   => 0, "ja" => 14, "it" => 13, "sk" => 21, "fr" => 9,
			"ko" => 15, "pl" => 17, "cs" => 2, "el" => 5, "da" => 3,
			"en" => 6, "hr" => 10, "de" => 4, "zh" => 24, "sv" => 22,
			"hu" => 11, "pt" => 12, "es" => 7, "pt-br" => 18, "ro" => 19
		];

		if($all) {
			$formatted = [];
			foreach ($countryIDMap as $countryCode => $id) {
				$formatted[] = "$countryCode,$id";
			}
			return implode(";", $formatted);
		} elseif(isset($countryIDMap[$countryCode])) {
			return $countryIDMap[$countryCode];
		} else {
			return 0;
		}
	}
	
	public static function dungNumber($i) {
		$i--;
		if($i == 15) return 17;
		if($i == 12) return 15;
		if($i == 13) return 19;
		if($i == 16) return 18;
		if($i == 18) return 24;
		if($i == 19) return 27;
		if($i == 20) return 21;
		if($i == 21) return 13;
		if($i == 22) return 14;
		if($i == 23) return 16;
		if($i == 24) return 20;
		if($i == 25) return 28;
		if($i == 26) return 22;
		if($i == 27) return 23;
		if($i == 28) return 25;
		if($i == 29) return 26;
			
		return $i + 1;
	}
	
	public static function dungNumberBattle($dung) {
		
		if($dung == 22) return 13;
		if($dung == 23) return 14;
		if($dung == 13) return 15;
		if($dung == 24) return 16;
		if($dung == 16) return 17;
		if($dung == 17) return 18;
		if($dung == 14) return 19;
		if($dung == 25) return 20;
		if($dung == 27) return 22;
		if($dung == 28) return 23;
		if($dung == 19) return 24;
		if($dung == 29) return 25;
		if($dung == 30) return 26;
		if($dung == 20) return 27;
		if($dung == 26) return 28;
		
		
		return $dung;
	}

	public static function dungInternalToClient($index) {
		$index = (int)$index;
		for ($candidate = 1; $candidate <= 30; $candidate++) {
			if ((int)self::dungNumberBattle($candidate) === $index) {
				return $candidate;
			}
		}

		return $index;
	}
	
	public static function dungBackground($dung) {
		if($dung == 26) return 50 + 13;
		if($dung == 22) return 50 + 14;
		if($dung == 23) return 50 + 16;
		if($dung == 25) return 50 + 17;
		
		return $dung + 50;
	}

	public static function dungKey($id) {
		// id is the dungeon feature index (1-28)
		// Return the item_id for the key
		if ($id == 11) return 14;
		if ($id == 12) return 12;
		if ($id == 13) return 24;
		if ($id == 14) return 25;
		if ($id == 15) return 13;
		if ($id == 16) return 26;
		if ($id == 17) return 16;
		if ($id == 18) return 17;
		if ($id == 19) return 11;
		if ($id == 20) return 27;
		if ($id == 21) return 23;
		if ($id == 22) return 29;
		if ($id == 23) return 43;
		if ($id == 24) return 19;
		if ($id == 25) return 44;
		if ($id == 26) return 45;
		if ($id == 27) return 22;
		if ($id == 28) return 28;

		return $id;
	}

	public static function shadowDungKey($id) {
		// Only confirmed shadow-dungeon key item IDs are mapped here.
		static $map = [
			2 => 52,
			3 => 53,
			4 => 54,
			5 => 55,
			6 => 56,
			7 => 57,
			8 => 58,
			9 => 59,
			10 => 60,
			11 => 61,
			12 => 62,
			13 => 72,
			14 => 73,
			15 => 63,
			16 => 74,
			17 => 66,
			18 => 67,
			19 => 64,
			20 => 75,
			21 => 71,
			22 => 77,
			23 => 78,
			24 => 69,
			25 => 79,
			26 => 80,
			27 => 70,
			28 => 76
		];

		$id = (int)$id;
		return isset($map[$id]) ? (int)$map[$id] : 0;
	}

	public static function dungKeyRestore($id) {
		// $id is the item_id of the key
		// Return the dungeon feature index (1-28)
		if ($id == 14) return 11;
		if ($id == 12) return 12;
		if ($id == 24) return 13;
		if ($id == 25) return 14;
		if ($id == 13) return 15;
		if ($id == 26) return 16;
		if ($id == 16) return 17;
		if ($id == 17) return 18;
		if ($id == 11) return 19;
		if ($id == 27) return 20;
		if ($id == 23) return 21;
		if ($id == 29) return 22;
		if ($id == 43) return 23;
		if ($id == 19) return 24;
		if ($id == 44) return 25;
		if ($id == 45) return 26;
		if ($id == 22) return 27;
		if ($id == 28) return 28;

		return $id;
	}

	public static function shadowDungKeyRestore($id) {
		// Only confirmed shadow-dungeon key item IDs are mapped here.
		static $map = [
			52 => 2,
			53 => 3,
			54 => 4,
			55 => 5,
			56 => 6,
			57 => 7,
			58 => 8,
			59 => 9,
			60 => 10,
			61 => 11,
			62 => 12,
			72 => 13,
			73 => 14,
			63 => 15,
			74 => 16,
			66 => 17,
			67 => 18,
			64 => 19,
			75 => 20,
			71 => 21,
			77 => 22,
			78 => 23,
			69 => 24,
			79 => 25,
			80 => 26,
			70 => 27,
			76 => 28
		];

		$id = (int)$id;
		return isset($map[$id]) ? (int)$map[$id] : 0;
	}

	public static function normalizeUnsignedIntString($value): string {
		if (is_int($value)) return (string)max(0, $value);
		if (is_float($value)) {
			if (!is_finite($value) || $value <= 0) return "0";
			return (string)(int)floor($value);
		}
		$raw = trim((string)$value);
		if ($raw === '') return '0';
		if (preg_match('/^(\d+)[eE]\+?(\d{1,3})$/', $raw, $m)) {
			$base = ltrim($m[1], '0');
			if ($base === '') return '0';
			$exp = (int)$m[2];
			return $base . str_repeat('0', $exp);
		}
		if (strpos($raw, '.') !== false) {
			$raw = strtok($raw, '.');
		}
		if (!preg_match('/^\d+$/', $raw)) return '0';
		$raw = ltrim($raw, '0');
		return ($raw === '') ? '0' : $raw;
	}

	public static function clampUnsignedIntStringToInt($value, int $cap): int {
		$cap = max(0, min($cap, PHP_INT_MAX));
		$raw = self::normalizeUnsignedIntString($value);
		$capStr = (string)$cap;
		if (strlen($raw) > strlen($capStr) || (strlen($raw) === strlen($capStr) && strcmp($raw, $capStr) > 0)) {
			return $cap;
		}
		return (int)$raw;
	}

	public static function addBigIntStrings($left, $right): string {
		$a = strrev(self::normalizeUnsignedIntString($left));
		$b = strrev(self::normalizeUnsignedIntString($right));
		$len = max(strlen($a), strlen($b));
		$carry = 0;
		$out = '';
		for ($i = 0; $i < $len; $i++) {
			$da = ($i < strlen($a)) ? ((int)$a[$i]) : 0;
			$db = ($i < strlen($b)) ? ((int)$b[$i]) : 0;
			$sum = $da + $db + $carry;
			$out .= (string)($sum % 10);
			$carry = (int)floor($sum / 10);
		}
		if ($carry > 0) $out .= (string)$carry;
		$out = strrev($out);
		$out = ltrim($out, '0');
		return ($out === '') ? '0' : $out;
	}

	public static function getArenaRuneForMath($value): string {
		return self::normalizeUnsignedIntString($value);
	}
}
