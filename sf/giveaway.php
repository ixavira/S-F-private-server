<?php
/**
 * sf/giveaway.php — GIVEAWAY ÇEKİRDEĞİ (liste md.22)
 *
 * Kullanıcı isteği: *"Webshopa Giveaway kısmı eklemek istiyorum en üstte, ama
 * herhangi bir giveaway olmadığında devredışı olacak. Admin panelden giveaway
 * oluşturulduğunda orada olacak, isteyen playerlar katılabilecek; ücretsiz ve
 * mushroom ile katılınabilir şekilde ayarlanabilecek. Ortak bir havuz veya tek
 * kişi veya belli sayıda kişinin kazanacağı şekilde ayarlanabilir… Kişiler
 * ödülleri kazandıklarında Ödül Cüzdanlarına gelir ve istedikleri zaman teslim
 * edilir, ama buga girmemeli — maks woodu varsa woodu çekememeli."*
 *
 * ═══ ÜÇ KAZANMA MODU ═══
 *   single → 1 kişi, ödülün TAMAMINI alır
 *   multi  → N kişi, HER BİRİ ödülün tamamını alır
 *   pool   → N kişi, ödül ARALARINDA BÖLÜŞÜLÜR
 * ⚠️ `multi` ile `pool` karıştırılırsa yetkili N katı ödül dağıtır. Bu yüzden
 *    admin ekranında ikisi ayrı ayrı ve ne verecekleri yazılı.
 *
 * ═══ ÖDÜL CÜZDANI ═══
 * Çekiliş kazananı belirler ama ödülü VERMEZ — `sf_giveaway_wins` satırı açar.
 * Oyuncu istediği zaman çeker; çekim anında envanterine/deposuna SIĞAN KADARI
 * verilir, sığmayan kısım cüzdanda kalır ve sonra yer açınca tekrar çekilebilir
 * (bkz. `sf_gw_claim`). Böylece dolu envanter ödülü kaybettirmez.
 * ⚠️ Neden anında verilmiyor: kazanan o an oyunda olmayabilir, deposu dolu
 *    olabilir, envanteri dolu olabilir. Anında verseydik ödül sessizce buharlaşırdı.
 *
 * ⚠️ ÖDÜL MOTORU BURADA DEĞİL: `sf/rewards.php`. Aynı motor premium
 *    hediyelerini de veriyor — para birimi kuralları (altın ×100, odun/taş gizli
 *    depodan, pet food her renkten) tek yerde.
 */

declare(strict_types=1);

require_once __DIR__ . '/rewards.php';

const SF_GW_MODES = ['single' => 'One winner takes all',
                     'multi'  => 'Several winners, each gets the full prize',
                     'pool'   => 'Several winners share one prize'];

function sf_gw_schema(PDO $db): void
{
    static $done = false;
    if ($done) { return; }
    $done = true;
    try {
        $db->exec("CREATE TABLE IF NOT EXISTS sf_giveaways (
            id INT NOT NULL AUTO_INCREMENT,
            title VARCHAR(120) NOT NULL DEFAULT '',
            description VARCHAR(500) NOT NULL DEFAULT '',
            entry_cost INT NOT NULL DEFAULT 0,
            mode VARCHAR(8) NOT NULL DEFAULT 'single',
            winners INT NOT NULL DEFAULT 1,
            reward_json TEXT NOT NULL,
            ends_at BIGINT NOT NULL DEFAULT 0,
            status VARCHAR(12) NOT NULL DEFAULT 'open',
            drawn_at BIGINT NOT NULL DEFAULT 0,
            created_by INT NOT NULL DEFAULT 0,
            created_at BIGINT NOT NULL DEFAULT 0,
            PRIMARY KEY (id),
            KEY status_ends (status, ends_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

        /* ⚠️ PRIMARY KEY (giveaway_id, player_id): aynı oyuncu iki kez
           katılamaz — kontrol koda DEĞİL veritabanına bırakıldı, yarış olmaz. */
        $db->exec("CREATE TABLE IF NOT EXISTS sf_giveaway_entries (
            giveaway_id INT NOT NULL,
            player_id INT NOT NULL,
            joined_at BIGINT NOT NULL DEFAULT 0,
            PRIMARY KEY (giveaway_id, player_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

        $db->exec("CREATE TABLE IF NOT EXISTS sf_giveaway_wins (
            id INT NOT NULL AUTO_INCREMENT,
            giveaway_id INT NOT NULL,
            player_id INT NOT NULL,
            reward_json TEXT NOT NULL,
            won_at BIGINT NOT NULL DEFAULT 0,
            claimed_at BIGINT NOT NULL DEFAULT 0,
            PRIMARY KEY (id),
            KEY cuzdan (player_id, claimed_at)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    } catch (Throwable $e) {
        if (function_exists('sf_log_game_event')) {
            sf_log_game_event('giveaway.schema_error', ['message' => $e->getMessage()]);
        }
    }
}

/** Ödül dizisini yalnız TANINAN türlerle ve pozitif değerlerle süzer. */
function sf_gw_clean_reward(array $raw): array
{
    $out = [];
    foreach (sf_reward_types() as $t => $_) {
        $n = (int) ($raw[$t] ?? 0);
        if ($n > 0) { $out[$t] = $n; }
    }
    return $out;
}

/**
 * Ödülü N kazanan arasında böler (`pool` modu).
 *
 * ⚠️ ARTAN İLK KAZANANA gider. Aksi hâlde 10 mantar / 3 kişi = 3+3+3 olur ve
 *    1 mantar buharlaşırdı; yetkilinin koyduğu ödül eksik dağıtılmış olurdu.
 * ⚠️ Bölünce 0 kalan tür DÜŞER — "0 Legendary Item kazandın" demek anlamsız.
 *
 * @return array<int,array> her kazanan için ödül dizisi (0. eleman = ilk kazanan)
 */
function sf_gw_split_reward(array $reward, int $winners): array
{
    $winners = max(1, $winners);
    $paylar = array_fill(0, $winners, []);
    foreach ($reward as $t => $n) {
        $n = (int) $n;
        $pay = intdiv($n, $winners);
        $artan = $n - ($pay * $winners);
        for ($i = 0; $i < $winners; $i++) {
            $miktar = $pay + ($i === 0 ? $artan : 0);
            if ($miktar > 0) { $paylar[$i][$t] = $miktar; }
        }
    }
    return $paylar;
}

/** Oyunculara gösterilecek AÇIK giveaway (yoksa null → sayfa/menü gizlenir). */
function sf_gw_active(PDO $db, ?int $now = null): ?array
{
    sf_gw_schema($db);
    sf_gw_process_due($db, $now);
    try {
        $st = $db->query("SELECT * FROM sf_giveaways WHERE status = 'open' ORDER BY id DESC LIMIT 1");
        $r = $st->fetch(PDO::FETCH_ASSOC);
        return $r ?: null;
    } catch (Throwable $e) { return null; }
}

function sf_gw_get(PDO $db, int $id): ?array
{
    sf_gw_schema($db);
    try {
        $st = $db->prepare('SELECT * FROM sf_giveaways WHERE id = :id');
        $st->execute([':id' => $id]);
        return $st->fetch(PDO::FETCH_ASSOC) ?: null;
    } catch (Throwable $e) { return null; }
}

/** @return array<int,array> yetkili listesi (yeniden eskiye) */
function sf_gw_list(PDO $db, int $limit = 30): array
{
    sf_gw_schema($db);
    try {
        return $db->query('SELECT * FROM sf_giveaways ORDER BY id DESC LIMIT ' . max(1, $limit))
                  ->fetchAll(PDO::FETCH_ASSOC) ?: [];
    } catch (Throwable $e) { return []; }
}

function sf_gw_entry_count(PDO $db, int $gwId): int
{
    try {
        $st = $db->prepare('SELECT COUNT(*) FROM sf_giveaway_entries WHERE giveaway_id = :g');
        $st->execute([':g' => $gwId]);
        return (int) $st->fetchColumn();
    } catch (Throwable $e) { return 0; }
}

function sf_gw_has_joined(PDO $db, int $gwId, int $playerId): bool
{
    try {
        $st = $db->prepare('SELECT 1 FROM sf_giveaway_entries WHERE giveaway_id = :g AND player_id = :p');
        $st->execute([':g' => $gwId, ':p' => $playerId]);
        return (bool) $st->fetchColumn();
    } catch (Throwable $e) { return false; }
}

/**
 * Giveaway oluşturur.
 * @return array{ok:bool,error:string,id:int}
 */
function sf_gw_create(PDO $db, array $d, int $adminId): array
{
    sf_gw_schema($db);
    $fail = static fn(string $e) => ['ok' => false, 'error' => $e, 'id' => 0];

    $title = trim((string) ($d['title'] ?? ''));
    if ($title === '') { return $fail('Please give the giveaway a title.'); }

    $mode = (string) ($d['mode'] ?? 'single');
    if (!isset(SF_GW_MODES[$mode])) { return $fail('Unknown mode.'); }

    $winners = $mode === 'single' ? 1 : max(1, (int) ($d['winners'] ?? 1));
    $reward  = sf_gw_clean_reward((array) ($d['reward'] ?? []));
    if (!$reward) { return $fail('Add at least one reward.'); }

    $endsAt = (int) ($d['ends_at'] ?? 0);
    if ($endsAt <= time()) { return $fail('The end date must be in the future.'); }

    try {
        $db->prepare("INSERT INTO sf_giveaways
                      (title, description, entry_cost, mode, winners, reward_json,
                       ends_at, status, drawn_at, created_by, created_at)
                      VALUES (:t,:d,:c,:m,:w,:r,:e,'open',0,:a,:n)")
           ->execute([
               ':t' => mb_substr($title, 0, 120),
               ':d' => mb_substr(trim((string) ($d['description'] ?? '')), 0, 500),
               ':c' => max(0, (int) ($d['entry_cost'] ?? 0)),
               ':m' => $mode,
               ':w' => $winners,
               ':r' => json_encode($reward, JSON_UNESCAPED_UNICODE),
               ':e' => $endsAt,
               ':a' => $adminId,
               ':n' => time(),
           ]);
        return ['ok' => true, 'error' => '', 'id' => (int) $db->lastInsertId()];
    } catch (Throwable $e) {
        return $fail('Could not create the giveaway.');
    }
}

/**
 * İptal — katılım ücretleri GERİ VERİLİR.
 * ⚠️ İade olmadan iptal, mantar ödeyip hiçbir şey alamayan oyuncu bırakırdı.
 */
function sf_gw_cancel(PDO $db, int $gwId): array
{
    sf_gw_schema($db);
    try {
        $db->beginTransaction();
        $st = $db->prepare("SELECT * FROM sf_giveaways WHERE id = :id FOR UPDATE");
        $st->execute([':id' => $gwId]);
        $gw = $st->fetch(PDO::FETCH_ASSOC);
        if (!$gw || (string) $gw['status'] !== 'open') {
            $db->rollBack();
            return ['ok' => false, 'error' => 'Only an open giveaway can be cancelled.'];
        }
        $iade = 0;
        $ucret = (int) $gw['entry_cost'];
        if ($ucret > 0) {
            $st2 = $db->prepare('SELECT player_id FROM sf_giveaway_entries WHERE giveaway_id = :g');
            $st2->execute([':g' => $gwId]);
            $geri = $db->prepare('UPDATE players SET mush = mush + :m, renew = 1 WHERE ID = :p');
            foreach ($st2->fetchAll(PDO::FETCH_COLUMN) as $pid) {
                $geri->execute([':m' => $ucret, ':p' => (int) $pid]);
                $iade++;
            }
        }
        $db->prepare("UPDATE sf_giveaways SET status = 'cancelled' WHERE id = :id")->execute([':id' => $gwId]);
        $db->commit();
        return ['ok' => true, 'error' => '', 'refunded' => $iade];
    } catch (Throwable $e) {
        if ($db->inTransaction()) { $db->rollBack(); }
        return ['ok' => false, 'error' => 'Could not cancel the giveaway.'];
    }
}

/**
 * Katılım. ATOMİK: mantar koşulu UPDATE'in İÇİNDE, çift katılımı PRIMARY KEY eler.
 * @return array{ok:bool,error:string}
 */
function sf_gw_join(PDO $db, int $gwId, int $playerId, ?int $now = null): array
{
    sf_gw_schema($db);
    $now = $now ?? time();
    $fail = static fn(string $e) => ['ok' => false, 'error' => $e];

    $gw = sf_gw_get($db, $gwId);
    if (!$gw)                                   { return $fail('Giveaway not found.'); }
    if ((string) $gw['status'] !== 'open')       { return $fail('This giveaway is closed.'); }
    if ((int) $gw['ends_at'] <= $now)            { return $fail('This giveaway has ended.'); }
    if (sf_gw_has_joined($db, $gwId, $playerId)) { return $fail('You already joined.'); }

    $ucret = max(0, (int) $gw['entry_cost']);

    try {
        $db->beginTransaction();

        /* ★ ÖNCE KATILIM SATIRI: PRIMARY KEY çakışırsa ücret HİÇ alınmaz.
           Ters sıra (önce öde, sonra kaydet) çift tıklamada iki kez ücret alırdı. */
        $db->prepare('INSERT INTO sf_giveaway_entries (giveaway_id, player_id, joined_at)
                      VALUES (:g,:p,:n)')->execute([':g' => $gwId, ':p' => $playerId, ':n' => $now]);

        if ($ucret > 0) {
            $pay = $db->prepare('UPDATE players SET mush = CAST(mush AS SIGNED) - :c, renew = 1
                                 WHERE ID = :p AND CAST(mush AS SIGNED) >= :c2');
            $pay->execute([':c' => $ucret, ':c2' => $ucret, ':p' => $playerId]);
            if ($pay->rowCount() < 1) {
                $db->rollBack();
                return $fail('Not enough mushrooms.');
            }
        }

        $db->commit();
        return ['ok' => true, 'error' => ''];
    } catch (Throwable $e) {
        if ($db->inTransaction()) { $db->rollBack(); }
        // PRIMARY KEY çakışması = ikinci istek
        return $fail('You already joined.');
    }
}

/**
 * ★ ÇEKİLİŞ. Kazananları seçer ve CÜZDANA yazar — ödülü VERMEZ.
 *
 * ⚠️ Durum değişimi KOŞULLU ve önce yapılıyor: iki eşzamanlı çekiliş
 *    (otomatik + yetkilinin "Şimdi çek"i) aynı anda gelirse ikincisi 0 satır
 *    etkiler ve hiçbir şey yazmaz. Aksi hâlde ödüller İKİ KEZ dağıtılırdı.
 *
 * @return array{ok:bool,error:string,winners:array<int,int>}
 */
function sf_gw_draw(PDO $db, int $gwId, ?int $now = null): array
{
    sf_gw_schema($db);
    $now = $now ?? time();
    $fail = static fn(string $e) => ['ok' => false, 'error' => $e, 'winners' => []];

    try {
        $db->beginTransaction();

        $st = $db->prepare('SELECT * FROM sf_giveaways WHERE id = :id FOR UPDATE');
        $st->execute([':id' => $gwId]);
        $gw = $st->fetch(PDO::FETCH_ASSOC);
        if (!$gw)                              { $db->rollBack(); return $fail('Giveaway not found.'); }
        if ((string) $gw['status'] !== 'open') { $db->rollBack(); return $fail('Already drawn or cancelled.'); }

        $upd = $db->prepare("UPDATE sf_giveaways SET status = 'drawn', drawn_at = :n
                             WHERE id = :id AND status = 'open'");
        $upd->execute([':n' => $now, ':id' => $gwId]);
        if ($upd->rowCount() < 1) { $db->rollBack(); return $fail('Already drawn.'); }

        $st2 = $db->prepare('SELECT player_id FROM sf_giveaway_entries WHERE giveaway_id = :g');
        $st2->execute([':g' => $gwId]);
        $katilanlar = array_map('intval', $st2->fetchAll(PDO::FETCH_COLUMN));

        if (!$katilanlar) {
            $db->commit();   // katılan yok: giveaway kapanır, kimse kazanmaz
            return ['ok' => true, 'error' => 'No entries — nobody won.', 'winners' => []];
        }

        $mode   = (string) $gw['mode'];
        $reward = (array) json_decode((string) $gw['reward_json'], true);
        $hedef  = $mode === 'single' ? 1 : max(1, (int) $gw['winners']);
        /* ⚠️ Katılan sayısı hedeften azsa HERKES kazanır. `pool`da bölme de
           GERÇEK kazanan sayısına göre yapılır — yoksa ödülün bir kısmı
           kimseye gitmeden kaybolurdu. */
        $adet = min($hedef, count($katilanlar));

        shuffle($katilanlar);
        $kazananlar = array_slice($katilanlar, 0, $adet);

        $paylar = $mode === 'pool'
            ? sf_gw_split_reward($reward, $adet)
            : array_fill(0, $adet, $reward);

        $ins = $db->prepare('INSERT INTO sf_giveaway_wins
                             (giveaway_id, player_id, reward_json, won_at, claimed_at)
                             VALUES (:g,:p,:r,:n,0)');
        foreach ($kazananlar as $i => $pid) {
            $pay = $paylar[$i] ?? [];
            if (!$pay) { continue; }   // pool'da payı 0'a düşen kazanan
            $ins->execute([':g' => $gwId, ':p' => $pid, ':r' => json_encode($pay, JSON_UNESCAPED_UNICODE), ':n' => $now]);
        }

        $db->commit();
        if (function_exists('sf_log_game_event')) {
            sf_log_game_event('giveaway.drawn', ['id' => $gwId, 'winners' => $kazananlar]);
        }
        return ['ok' => true, 'error' => '', 'winners' => $kazananlar];
    } catch (Throwable $e) {
        if ($db->inTransaction()) { $db->rollBack(); }
        return $fail('Could not draw the giveaway.');
    }
}

/**
 * Süresi dolmuş giveaway'leri OTOMATİK çeker (kullanıcı kararı).
 * ⚠️ İstek başına bir kez; sayfa her açıldığında sorgu yığmasın.
 */
function sf_gw_process_due(PDO $db, ?int $now = null): void
{
    static $done = false;
    if ($done) { return; }
    $done = true;
    $now = $now ?? time();
    try {
        $st = $db->prepare("SELECT id FROM sf_giveaways WHERE status = 'open' AND ends_at > 0 AND ends_at <= :n");
        $st->execute([':n' => $now]);
        foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $id) {
            sf_gw_draw($db, (int) $id, $now);
        }
    } catch (Throwable $e) { /* cekilis basarisiz olsa da sayfa acilsin */ }
}

/** Oyuncunun ÖDÜL CÜZDANI — henüz çekilmemiş kazançlar. */
function sf_gw_wallet(PDO $db, int $playerId): array
{
    sf_gw_schema($db);
    try {
        $st = $db->prepare('SELECT w.*, g.title FROM sf_giveaway_wins w
                            LEFT JOIN sf_giveaways g ON g.id = w.giveaway_id
                            WHERE w.player_id = :p AND w.claimed_at = 0
                            ORDER BY w.id ASC');
        $st->execute([':p' => $playerId]);
        return $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
    } catch (Throwable $e) { return []; }
}

/**
 * ★ CÜZDANDAN ÇEKME — SIĞAN KADARINI VER, KALANI CÜZDANDA BIRAK.
 *
 * Kullanıcı isteği (güncelleme): oyuncu envanteri/deposu yetmiyorsa ödülü HİÇ
 * alamıyordu; artık envanteri ne kadarına izin veriyorsa o kadarını çeker,
 * çekemediği kısım cüzdanda KALIR ve sonra yer açınca tekrar claim edilir.
 *
 * NASIL ÇALIŞIR:
 *   1. Kazanç satırı `FOR UPDATE` ile KİLİTLENİR — eşzamanlı ikinci çekim bekler
 *      ve bitince GÜNCEL kalanı görür (çift ödül imkânsız).
 *   2. `sf_reward_grant` çağrılır. Motor zaten yalnız sığanı verir: odun/taş
 *      tavana kadar yatar, legendary boş yuva bitince durur, sayaçların tavanı yok.
 *   3. Motorun döndürdüğü `given_amounts` (GERÇEKTE verilen) ile kalan hesaplanır:
 *      kalan = istenen − verilen.
 *   4. Kalan varsa satırın `reward_json`'u kalanla güncellenir, `claimed_at = 0`
 *      kalır (cüzdanda durur). Hiç kalmadıysa `claimed_at` yazılır (kapanır).
 *
 * ⚠️ `sf_reward_check` ARTIK ÖN-KAPI DEĞİL: tamamı sığmasa da işleme devam edilir.
 *    Yalnızca "hiçbir şey sığmadı" durumunda, oyuncuya anlamlı bir mesaj üretmek
 *    için `check`in hata metni kullanılır.
 * ⚠️ Çift ödül koruması: eski "önce claimed_at yaz" deseni yerine satır kilidi +
 *    reward_json'un düşülmesi. Grant tek işlemde bir kez çağrılır; işlem ya tümüyle
 *    commit olur (kaynak + satır birlikte) ya da rollback olur (hiçbiri).
 *
 * ⚠️ `$only`: verilirse YALNIZ o ödül türü çekilir (örn. oyuncu legendary gem ile
 *    legendary item arasından birini seçsin — ikisi de aynı envanter yuvasını
 *    tüketiyor, boş yuva azsa hangisinin gideceğine oyuncu karar versin). Diğer
 *    türler cüzdanda olduğu gibi kalır. null ise sığan HER ŞEY verilir.
 *
 * @return array{ok:bool,error:string,given:array<int,string>,partial:bool,remaining:array<string,int>}
 */
function sf_gw_claim(PDO $db, int $winId, int $playerId, ?int $now = null, ?string $only = null): array
{
    sf_gw_schema($db);
    $now = $now ?? time();
    $fail = static fn(string $e) => ['ok' => false, 'error' => $e, 'given' => [], 'partial' => false, 'remaining' => []];

    /* Hızlı ön-kontrol (işlem/AC açmadan): yok ya da zaten çekilmiş. */
    try {
        $st = $db->prepare('SELECT claimed_at FROM sf_giveaway_wins WHERE id = :i AND player_id = :p');
        $st->execute([':i' => $winId, ':p' => $playerId]);
        $pre = $st->fetch(PDO::FETCH_ASSOC);
        if ($pre === false)               { return $fail('Reward not found.'); }
        if ((int) $pre['claimed_at'] > 0) { return $fail('Already claimed.'); }
    } catch (Throwable $e) {
        return $fail('Could not read the reward.');
    }

    $acExternal = function_exists('sf_ac_external_begin')
        ? sf_ac_external_begin($db, $playerId, 'giveaway.reward', ['win_id' => $winId])
        : null;

    try {
        $db->beginTransaction();

        /* Satırı KİLİTLE — güncel reward_json yetkili kaynak. */
        $st = $db->prepare('SELECT * FROM sf_giveaway_wins WHERE id = :i AND player_id = :p FOR UPDATE');
        $st->execute([':i' => $winId, ':p' => $playerId]);
        $win = $st->fetch(PDO::FETCH_ASSOC);
        if (!$win) {
            $db->rollBack();
            if (function_exists('sf_ac_external_finish')) { sf_ac_external_finish($db, $acExternal, 'skipped'); }
            return $fail('Reward not found.');
        }
        if ((int) $win['claimed_at'] > 0) {
            $db->rollBack();
            if (function_exists('sf_ac_external_finish')) { sf_ac_external_finish($db, $acExternal, 'skipped'); }
            return $fail('Already claimed.');
        }

        $reward = sf_gw_clean_reward((array) json_decode((string) $win['reward_json'], true));
        if (sf_reward_is_empty($reward)) {
            /* Kalan yok (bozuk/boş kayıt): kaydı kapat, cüzdanda asılı kalmasın. */
            $db->prepare('UPDATE sf_giveaway_wins SET claimed_at = :n WHERE id = :i AND claimed_at = 0')
               ->execute([':n' => $now, ':i' => $winId]);
            $db->commit();
            if (function_exists('sf_ac_external_finish')) { sf_ac_external_finish($db, $acExternal, 'ok'); }
            return $fail('This reward is empty.');
        }

        /* Oyuncu tek bir tür seçtiyse (örn. "sadece Legendary Items"), hedefi
           yalnız o türe daralt; diğerleri cüzdanda dokunulmadan kalır. */
        $target = $reward;
        if ($only !== null && $only !== '') {
            if (!isset(sf_reward_types()[$only])) {
                $db->rollBack();
                if (function_exists('sf_ac_external_finish')) { sf_ac_external_finish($db, $acExternal, 'skipped'); }
                return $fail('Unknown reward type.');
            }
            $adet = max(0, (int) ($reward[$only] ?? 0));
            if ($adet <= 0) {
                $db->rollBack();
                if (function_exists('sf_ac_external_finish')) { sf_ac_external_finish($db, $acExternal, 'skipped'); }
                return $fail('That reward is not in your wallet entry.');
            }
            $target = [$only => $adet];
        }

        /* Yalnız ŞU AN SIĞAN alt-kümeyi hesapla. Motora bunu veriyoruz ki o,
           kanıtlı "hepsi sığıyor" yolunda kalsın; taşma/kısmi üretim yoluna
           hiç girmesin. Kalan parça aşağıda cüzdanda bırakılır. */
        $fit = sf_reward_fit($db, $playerId, $target);

        /* Hiçbir şey sığmadı: hiçbir şeye dokunma, cüzdanda kalsın, nedenini söyle. */
        if (sf_reward_is_empty($fit)) {
            $db->rollBack();
            if (function_exists('sf_ac_external_finish')) { sf_ac_external_finish($db, $acExternal, 'skipped'); }
            $chk = sf_reward_check($db, $playerId, $target);
            return $fail(!$chk['ok'] && $chk['error'] !== ''
                ? $chk['error']
                : 'There was no room to claim anything. Make space and try again.');
        }

        $r = sf_reward_grant($db, $playerId, $fit, 'giveaway.reward');
        if (!$r['ok']) {
            $db->rollBack();
            if (function_exists('sf_ac_external_finish')) { sf_ac_external_finish($db, $acExternal, 'failed'); }
            return $fail($r['error']);
        }

        /* Gerçekte verilen (motor raporu); normalde $fit ile birebir aynı. */
        $verilen = sf_gw_clean_reward((array) ($r['given_amounts'] ?? $fit));

        /* Kalan = istenen − gerçekte verilen. */
        $remaining = [];
        foreach ($reward as $t => $n) {
            $kalan = (int) $n - (int) ($verilen[$t] ?? 0);
            if ($kalan > 0) { $remaining[$t] = $kalan; }
        }

        if ($remaining) {
            /* Kısmi teslim: satır GÜNCELLENMİŞ ödülle açık kalır. */
            $db->prepare('UPDATE sf_giveaway_wins SET reward_json = :r WHERE id = :i AND claimed_at = 0')
               ->execute([':r' => json_encode($remaining, JSON_UNESCAPED_UNICODE), ':i' => $winId]);
        } else {
            /* Tamamı verildi: kaydı kapat. */
            $db->prepare('UPDATE sf_giveaway_wins SET claimed_at = :n WHERE id = :i AND claimed_at = 0')
               ->execute([':n' => $now, ':i' => $winId]);
        }

        $db->commit();
        if (function_exists('sf_ac_external_finish')) { sf_ac_external_finish($db, $acExternal, 'ok'); }
        return [
            'ok'        => true,
            'error'     => '',
            'given'     => $r['given'],
            'partial'   => (bool) $remaining,
            'remaining' => $remaining,
        ];
    } catch (Throwable $e) {
        if ($db->inTransaction()) { $db->rollBack(); }
        if (function_exists('sf_ac_external_finish')) { sf_ac_external_finish($db, $acExternal, 'failed'); }
        return $fail('Could not claim the reward. [DEBUG: ' . $e->getMessage() . ']');
    }
}
