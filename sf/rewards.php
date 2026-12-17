<?php
/**
 * sf/rewards.php — ORTAK ÖDÜL VERME MOTORU
 *
 * ═══ NEDEN AYRI BİR MODÜL ═══
 * Oyun içi itemshop'un (`req.php` → `shopcheckout`) zaten bir kaynak-verme yolu
 * var, ama tamamı `req.php` İÇİNDE tanımlı (`sf_shop_get_resource_column`,
 * `sf_shop_apply_blacksmith_reward` …) ve webshop oradan hiçbir şey çağıramaz.
 * Aynı mantığı üçüncü kez kopyalamak yerine tek yere toplandı.
 *
 * KULLANANLAR:
 *   · Premium hediyeleri  (liste md.21 — günlük/haftalık/aylık claim)
 *   · Giveaway ödül cüzdanı (liste md.22) — aynı para birimleri isteniyor
 *
 * ⚠️ ALTIN BİRİM TUZAĞI (D-20): `players.silver` altını **100 KATIYLA** tutar.
 *    Buradaki `gold` ALTIN cinsindendir; DB'ye yazarken ×100 yapılır. Bunu
 *    unutmak oyuncuya 100 kat az altın verir (ya da 100 kat fazla).
 *
 * ⚠️ ODUN/TAŞ GİZLİ DEPODAN GEÇER (D-198): kale DIŞINDAN gelen kaynaklar önce
 *    gizli depoya yazılır, taşan kısım ana depoya akar. Doğrudan
 *    `fortress.wood = wood + n` yazmak hem oyunun kuralını hem depo tavanını
 *    çiğnerdi. Motor: `Fortress::addOutsideResources()`.
 *
 * ⚠️ PET FOOD "HER RENKTEN N" demektir — mağazadaki paketlerle aynı kural
 *    (`shop/pages/petfood.php`: *"+N of each pet food"*). Tek bir renge yazmak
 *    oyuncunun beklentisini bozardı.
 */

declare(strict_types=1);

/**
 * ⛔ BURADA `require_once fortress.php` YAZMA — 2026-08-10'da yazdım ve **TÜM
 *    WEBSHOP SAYFALARINI DÜŞÜRDÜM.** Sebep: `sf/fortress.php` TEK BAŞINA
 *    YÜKLENEMİYOR; dosya gövdesinde `Monster` sınıfını (sf/entity.php)
 *    kullanıyor. `req.php` sırayı doğru kuruyor (entity → fortress), ama
 *    `shop/index.php` yalnız `sf/premium.php`yi çekiyor ve zincir buradan
 *    fortress.php'ye inince *"Class Monster not found"* ile ölüyordu.
 *
 *    ⇒ Kale bağımlılığı TEMBEL: yalnız gerçekten odun/taş verilirken ve
 *      yalnız sınıf henüz yoksa yükleniyor (aşağıda `sf_reward_load_fortress`).
 */
function sf_reward_load_fortress(): bool
{
    if (class_exists('Fortress', false)) { return true; }
    try {
        require_once __DIR__ . '/entity.php';     // Monster — fortress.php'nin ön koşulu
        require_once __DIR__ . '/fortress.php';
        return class_exists('Fortress', false);
    } catch (Throwable $e) {
        return false;
    }
}

/**
 * `sf/item.php`i (ve ön koşullarını) TEMBEL yükler.
 *
 * ⚠️ Dosya başındaki kale notuyla aynı gerekçe: `sf/*.php` tek başına
 *    yüklenemiyor. `Item::genItem()` `Misc::getEvent()`e dokunuyor, o da
 *    `sf/misc.php`de. Üstte require etmek webshop'u yine düşürürdü.
 */
function sf_reward_load_item(): bool
{
    if (class_exists('Item', false) && class_exists('Account', false)
        && class_exists('Misc', false) && class_exists('Player', false)
        && class_exists('Entity', false)) {
        return true;
    }
    try {
        /* ⚠️ SINIF ZİNCİRİ SIRAYLA. `Item::genItem` legendary yolunda
           `Account::getQuestGold()`, `Misc::getEvent()`, `Entity::...` kullanıyor
           (teşhis: *"Class Account not found"*). Account extends Player extends
           Entity olduğundan üst sınıflar ÖNCE yüklenmeli; yoksa account.php tanımı
           "Class Player not found" ile patlar ve legendary sessizce atlanırdı.
           `req.php` oyun-içinde aynı sırayı kuruyor; webshop yalnız premium.php'yi
           çektiği için burada TEMBEL yüklüyoruz. account.php kendi bağımlılıklarını
           (godmayhem/boost/honor_shield/eventcore) require_once ile kendi çekiyor.
           settings.php — dolayısıyla epicbonus/goldbonus/weaponMultipliers
           global'leri — webshop'un DB bağlantısı için zaten yüklü.
           Yüklenemezse fatal atmak yerine false döner, çağıran legendary'yi atlar
           (ödül cüzdanda kalır, sayfa çökmez). */
        if (!class_exists('Entity', false)) { require_once __DIR__ . '/entity.php'; }
        if (!class_exists('Player', false)) { require_once __DIR__ . '/player.php'; }
        if (!class_exists('Account', false)) { require_once __DIR__ . '/account.php'; }
        if (!class_exists('Misc', false))    { require_once __DIR__ . '/misc.php'; }
        if (!class_exists('Item', false))    { require_once __DIR__ . '/item.php'; }
        return class_exists('Item', false) && class_exists('Account', false)
            && class_exists('Misc', false);
    } catch (Throwable $e) {
        return false;
    }
}

/** Desteklenen ödül türleri → ekranda görünen ad. */
function sf_reward_types(): array
{
    return [
        'mush'           => 'Mushrooms',
        'gold'           => 'Gold',
        'hourglass'      => 'Hourglasses',
        'luckycoin'      => 'Lucky Coins',
        'wood'           => 'Wood',
        'stone'          => 'Stone',
        'souls'          => 'Souls',
        'metal'          => 'Metal',
        'arcane'         => 'Arcane',
        'petfood'        => 'Pet Food (each colour)',
        /* ⚠️ AŞAĞIDAKİ İKİSİ ENVANTER YUVASI TÜKETİR. Diğerleri bir sayacı
           artırıyor; bunlar `items` tablosuna satır yazıyor ve boş yuva yoksa
           VERİLEMEZ. `sf_reward_check()` bu yüzden var. */
        'legendary_gem'  => 'Legendary Gems',
        'legendary_item' => 'Legendary Items',
    ];
}

/** Envanter yuvası tüketen türler — kapasite kontrolü bunlara bakar. */
function sf_reward_slot_types(): array
{
    return ['legendary_gem', 'legendary_item'];
}

function sf_reward_label(string $type): string
{
    return sf_reward_types()[$type] ?? $type;
}

/** Ödül dizisinde verilecek bir şey var mı? */
function sf_reward_is_empty(array $reward): bool
{
    foreach (sf_reward_types() as $t => $_) {
        if ((int) ($reward[$t] ?? 0) > 0) { return false; }
    }
    return true;
}

/** "1,500 Mushrooms · 50,000,000 Gold" — ekranda gösterilecek özet. */
function sf_reward_summary(array $reward): string
{
    $parts = [];
    foreach (sf_reward_types() as $t => $label) {
        $n = (int) ($reward[$t] ?? 0);
        if ($n > 0) { $parts[] = number_format($n) . ' ' . $label; }
    }
    return implode(' · ', $parts);
}

/** Üretilmiş bir eşyayı envantere yazar — `req.php`deki kolon listesinin aynısı. */
function sf_reward_insert_item(PDO $db, int $playerId, int $slot, array $item): void
{
    $db->prepare('INSERT INTO items(owner, slot, type, item_id, dmg_max, dmg_min,
                                    a1, a2, a3, a4, a5, a6, value_silver, value_mush)
                  VALUES(:owner,:slot,:type,:item_id,:dmg_max,:dmg_min,
                         :a1,:a2,:a3,:a4,:a5,:a6,:vs,:vm)')
       ->execute([
           ':owner' => $playerId, ':slot' => $slot,
           ':type' => (int) ($item['type'] ?? 0), ':item_id' => (int) ($item['item_id'] ?? 0),
           ':dmg_max' => (int) ($item['dmg_max'] ?? 0), ':dmg_min' => (int) ($item['dmg_min'] ?? 0),
           ':a1' => (int) ($item['a1'] ?? 0), ':a2' => (int) ($item['a2'] ?? 0),
           ':a3' => (int) ($item['a3'] ?? 0), ':a4' => (int) ($item['a4'] ?? 0),
           ':a5' => (int) ($item['a5'] ?? 0), ':a6' => (int) ($item['a6'] ?? 0),
           ':vs' => (int) ($item['value_silver'] ?? 0), ':vm' => (int) ($item['value_mush'] ?? 0),
       ]);
}

/** Demirci dizesi `metal/arcane/gunluk/damga` — req.php'deki kuralın aynısı. */
function sf_reward_apply_blacksmith(string $raw, int $metal, int $arcane): string
{
    $parts = explode('/', trim($raw));
    while (count($parts) < 4) { $parts[] = '0'; }
    return (max(0, (int) $parts[0]) + max(0, $metal)) . '/'
         . (max(0, (int) $parts[1]) + max(0, $arcane)) . '/'
         . max(0, (int) $parts[2]) . '/'
         . max(0, (int) $parts[3]);
}

/* ═══ ENVANTER YUVALARI ═══════════════════════════════════════════════════
   ⚠️ `req.php` içinde aynı işi yapan yardımcılar var (`sf_shop_find_free_inventory_slot`
      vb.) ama oradan çağrılamıyor — webshop `req.php`yi yüklemiyor. Kural
      KOPYALANMADI, birebir aynı: sırt çantası 0-4, kale sandığı 100..100+b9.  */

/** Oyuncunun DOLU yuvaları. @return array<int,bool> */
function sf_reward_used_slots(PDO $db, int $playerId): array
{
    $used = [];
    try {
        $st = $db->prepare('SELECT slot FROM items WHERE owner = :o AND slot < 1000');
        $st->execute([':o' => $playerId]);
        foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $s) { $used[(int) $s] = true; }
    } catch (Throwable $e) { /* okunamazsa "hepsi dolu" sayilir, odul verilmez */ }
    return $used;
}

/** Kale sandığı boyutu (`fortress.b9`). Kalesi yoksa 0. */
function sf_reward_chest_size(PDO $db, int $playerId): int
{
    try {
        $st = $db->prepare('SELECT b9 FROM fortress WHERE owner = :o');
        $st->execute([':o' => $playerId]);
        return max(0, (int) $st->fetchColumn());
    } catch (Throwable $e) { return 0; }
}

/** Boş yuva bulur ve DOLU işaretler. Yoksa false. */
function sf_reward_free_slot(array &$used, int $chestSize)
{
    for ($s = 0; $s < 5; $s++) {
        if (!isset($used[$s])) { $used[$s] = true; return $s; }
    }
    for ($s = 100; $s < 100 + max(0, $chestSize); $s++) {
        if (!isset($used[$s])) { $used[$s] = true; return $s; }
    }
    return false;
}

/**
 * ★ ÖDÜL ALINABİLİR Mİ? — HEPSİ YA DA HİÇBİRİ.
 *
 * Kullanıcı isteği (liste md.22): *"buga girmemeli, mesela maks woodu var
 * woodu çekememeli, bu tüm ödüller için geçerli, envanteri doluysa legendary
 * gemi alamaması gibisinden."*
 *
 * ⚠️ BU FONKSİYON "ya hep ya hiç" KAPISIDIR: bir parça sığmıyorsa ok=false döner.
 *    Premium hediyeleri hâlâ bunu ön-kapı olarak kullanır (tamamı sığmazsa hiç
 *    vermez). GIVEAWAY cüzdanı ise artık bu kapıyı GATE olarak KULLANMIYOR:
 *    `sf_gw_claim` doğrudan `sf_reward_grant`'i çağırır, motor yalnız sığanı verir
 *    (odun/taş tavana, legendary boş yuvaya kadar), ve SIĞMAYAN kısım cüzdanda
 *    güncellenmiş hâliyle BEKLER — oyuncu yer açınca tekrar çeker. Kayıp yok,
 *    çünkü teslim edilmeyen parça kayıtta kalır. Bu dosyadaki `check` ise yine
 *    sadece "tamamı sığar mı" sorusuna cevap verir; davranışı değişmedi.
 * ⚠️ Odun/taş için ana depo + GİZLİ DEPO birlikte sayılır (D-198): kale dışı
 *    kaynak önce gizli depoya gider, o yüzden ana depo dolu olsa bile yer olabilir.
 *
 * @return array{ok:bool,error:string}
 */
function sf_reward_check(PDO $db, int $playerId, array $reward): array
{
    $ok = ['ok' => true, 'error' => ''];
    if ($playerId <= 0) { return ['ok' => false, 'error' => 'Invalid player.']; }

    /* ── envanter yuvası isteyenler ── */
    $slotNeed = 0;
    foreach (sf_reward_slot_types() as $t) { $slotNeed += max(0, (int) ($reward[$t] ?? 0)); }
    if ($slotNeed > 0) {
        $used  = sf_reward_used_slots($db, $playerId);
        $chest = sf_reward_chest_size($db, $playerId);
        $free  = 0;
        for ($s = 0; $s < 5; $s++)                       { if (!isset($used[$s])) { $free++; } }
        for ($s = 100; $s < 100 + $chest; $s++)          { if (!isset($used[$s])) { $free++; } }
        if ($free < $slotNeed) {
            return ['ok' => false, 'error' => 'You need ' . $slotNeed . ' free inventory slot'
                . ($slotNeed === 1 ? '' : 's') . ' (you have ' . $free . '). Make room and try again.'];
        }
    }

    /* ── odun/taş: ana depo + gizli depo birlikte ── */
    $wood  = max(0, (int) ($reward['wood'] ?? 0));
    $stone = max(0, (int) ($reward['stone'] ?? 0));
    if (($wood > 0 || $stone > 0) && sf_reward_load_fortress()) {
        try {
            $st = $db->prepare('SELECT wood, stone, safe_wood, safe_stone, b0 FROM fortress WHERE owner = :o'
                . ($db->inTransaction() ? ' FOR UPDATE' : ''));
            $st->execute([':o' => $playerId]);
            $f = $st->fetch(PDO::FETCH_ASSOC);
            if (!$f) {
                return ['ok' => false, 'error' => 'You need a fortress to receive wood or stone.'];
            }
            $b0 = (int) $f['b0'];
            foreach ([['wood', 1, $wood], ['stone', 2, $stone]] as [$ad, $resId, $miktar]) {
                if ($miktar <= 0) { continue; }
                $anaTavan  = (int) Fortress::getGlobalMaxResources($resId, $b0);
                $gizliTavan = (int) Fortress::getSafeDepotLimit($resId, $b0);
                $bosAna   = max(0, $anaTavan  - (int) $f[$ad]);
                $bosGizli = max(0, $gizliTavan - (int) $f['safe_' . $ad]);
                if ($bosAna + $bosGizli < $miktar) {
                    return ['ok' => false, 'error' => 'Your ' . $ad . ' storage is too full for this reward ('
                        . number_format($bosAna + $bosGizli) . ' space, ' . number_format($miktar) . ' needed).'];
                }
            }
        } catch (Throwable $e) {
            return ['ok' => false, 'error' => 'Could not check your storage.'];
        }
    }

    return $ok;
}

/**
 * ★ ÖDÜLÜN ŞU AN SIĞAN KISMI — kısmi claim için.
 *
 * `sf_reward_check` ile AYNI kapasite kurallarını kullanır ama "sığar/sığmaz"
 * yerine "ne kadarı sığar" döndürür. Amaç: çağıran taraf grant'e YALNIZ tam
 * sığan bir alt-küme versin; böylece motor hiçbir zaman taşma/kısmi üretim
 * yoluna girmez, her zaman kanıtlı "hepsi sığıyor" yolunda çalışır.
 *
 * ⚠️ Yuva sırası grant ile AYNI: önce legendary_gem, sonra legendary_item.
 * ⚠️ Sayaç türlerinin tavanı yok → tamamı sığar.
 *
 * @return array<string,int> sığan alt-küme (tür → adet); boşsa hiçbir şey sığmıyor
 */
function sf_reward_fit(PDO $db, int $playerId, array $reward): array
{
    $fit = [];
    if ($playerId <= 0) { return $fit; }

    /* ── sayaçlar: tavan yok, tamamı girer ── */
    foreach (['mush', 'gold', 'hourglass', 'luckycoin', 'souls', 'metal', 'arcane', 'petfood'] as $t) {
        $n = max(0, (int) ($reward[$t] ?? 0));
        if ($n > 0) { $fit[$t] = $n; }
    }

    /* ── odun/taş: ana depo + gizli depo boşluğu (check ile aynı hesap) ── */
    $needRes = (max(0, (int) ($reward['wood'] ?? 0)) > 0) || (max(0, (int) ($reward['stone'] ?? 0)) > 0);
    if ($needRes && sf_reward_load_fortress()) {
        try {
            $st = $db->prepare('SELECT wood, stone, safe_wood, safe_stone, b0 FROM fortress WHERE owner = :o');
            $st->execute([':o' => $playerId]);
            $f = $st->fetch(PDO::FETCH_ASSOC);
            if ($f) {
                $b0 = (int) $f['b0'];
                foreach ([['wood', 1], ['stone', 2]] as [$ad, $resId]) {
                    $miktar = max(0, (int) ($reward[$ad] ?? 0));
                    if ($miktar <= 0) { continue; }
                    $anaTavan   = (int) Fortress::getGlobalMaxResources($resId, $b0);
                    $gizliTavan = (int) Fortress::getSafeDepotLimit($resId, $b0);
                    $bosAna     = max(0, $anaTavan   - (int) $f[$ad]);
                    $bosGizli   = max(0, $gizliTavan - (int) $f['safe_' . $ad]);
                    $konan = min($miktar, $bosAna + $bosGizli);
                    if ($konan > 0) { $fit[$ad] = $konan; }
                }
            }
        } catch (Throwable $e) { /* depo okunamadı: odun/taş bu sefer verilmez, cüzdanda kalır */ }
    }

    /* ── legendary gem + item: ORTAK boş yuva havuzu ── */
    $legGem  = max(0, (int) ($reward['legendary_gem'] ?? 0));
    $legItem = max(0, (int) ($reward['legendary_item'] ?? 0));
    if ($legGem > 0 || $legItem > 0) {
        $used  = sf_reward_used_slots($db, $playerId);
        $chest = sf_reward_chest_size($db, $playerId);
        $free  = 0;
        for ($s = 0; $s < 5; $s++)              { if (!isset($used[$s])) { $free++; } }
        for ($s = 100; $s < 100 + $chest; $s++) { if (!isset($used[$s])) { $free++; } }
        $gem = min($legGem, $free);
        $free -= $gem;
        $item = min($legItem, $free);
        if ($gem > 0)  { $fit['legendary_gem']  = $gem; }
        if ($item > 0) { $fit['legendary_item'] = $item; }
    }

    return $fit;
}

/**
 * Ödülü oyuncuya verir.
 *
 * ⚠️ ÇAĞIRAN TARAF İŞLEM (transaction) AÇMIŞ OLMALI ve "bu ödül daha önce
 *    verildi mi" kaydını ÖNCE yazmalıdır. Bu fonksiyon tekrar koruması
 *    İÇERMEZ — iki kez çağrılırsa iki kez verir. Aynı kural premium
 *    hediyelerinde ve giveaway cüzdanında ayrı ayrı uygulanıyor.
 *
 * ⚠️ `renew = 1`: oyuncu oyundayken sayaçlar tazelensin, yoksa ödülü aldığı
 *    hâlde eski değerleri görür.
 *
 * @param array $reward sf_reward_types() anahtarları → adet
 * @return array{ok:bool,error:string,given:array<int,string>}
 */
function sf_reward_grant(PDO $db, int $playerId, array $reward, string $source = 'reward.grant'): array
{
    $given = [];
    /* ⚠️ `given_amounts`: GERÇEKTE verilen miktarlar (tür → adet). `given` sadece
       ekran metni; kısmi teslimde çağıranın "ne kadarı girdi" bilgisine ihtiyacı var
       (giveaway cüzdanı kalanı buradan hesaplıyor). Odun/taş ve legendary için bu,
       istenen değil YATAN/ÜRETİLEN miktardır. Eklemeli alan — eski çağıranlar (premium)
       görmezden gelir, davranış değişmez. */
    $amt   = [];
    if ($playerId <= 0) {
        return ['ok' => false, 'error' => 'Invalid player.', 'given' => [], 'given_amounts' => []];
    }

    $mush      = max(0, (int) ($reward['mush'] ?? 0));
    $gold      = max(0, (int) ($reward['gold'] ?? 0));
    $hourglass = max(0, (int) ($reward['hourglass'] ?? 0));
    $luckycoin = max(0, (int) ($reward['luckycoin'] ?? 0));
    $wood      = max(0, (int) ($reward['wood'] ?? 0));
    $stone     = max(0, (int) ($reward['stone'] ?? 0));
    $souls     = max(0, (int) ($reward['souls'] ?? 0));
    $metal     = max(0, (int) ($reward['metal'] ?? 0));
    $arcane    = max(0, (int) ($reward['arcane'] ?? 0));
    $petfood   = max(0, (int) ($reward['petfood'] ?? 0));

    /*
     * The caller owns the AntiCheat request boundary. Premium/giveaway/webshop
     * entry points open it before their SQL transaction and close it only after
     * commit. In-game callers already run inside req.php's authenticated
     * boundary. Opening/releasing a named lock here would release it before the
     * caller commits and create a short double-grant race window.
     */
    $ownTransaction = false;
    try {
        if ($wood > 0 || $stone > 0) {
            if (!sf_reward_load_fortress()) throw new RuntimeException('Fortress storage unavailable.');
            if (!$db->inTransaction()) {
                Fortress::ensureSafeDepotSchema($db);
                $db->beginTransaction();
                $ownTransaction = true;
            }
            // Recheck the amount under lock before spending a claim or crediting other rewards.
            $db->prepare('SELECT ID FROM players WHERE ID = ? FOR UPDATE')->execute([$playerId]);
            $capacity = sf_reward_check($db, $playerId, ['wood' => $wood, 'stone' => $stone]);
            if (!$capacity['ok']) {
                if ($ownTransaction) $db->rollBack();
                return $capacity + ['given' => [], 'given_amounts' => []];
            }
        }
        /* ── players tablosu: tek UPDATE ── */
        $set = ['renew = 1'];
        $par = [':id' => $playerId];
        if ($mush > 0)      { $set[] = 'mush = mush + :mush';         $par[':mush'] = $mush; }
        if ($gold > 0)      { $set[] = 'silver = silver + :silver';   $par[':silver'] = $gold * 100; } // D-20
        if ($hourglass > 0) { $set[] = 'hourglass = hourglass + :hg'; $par[':hg'] = $hourglass; }
        if ($luckycoin > 0) { $set[] = 'luckycoin = luckycoin + :lc'; $par[':lc'] = $luckycoin; }
        if ($petfood > 0) {
            foreach (['food_black', 'food_orange', 'food_green', 'food_red', 'food_blue'] as $c) {
                $set[] = "$c = $c + :pf";
            }
            $par[':pf'] = $petfood;
        }
        if (count($set) > 1) {
            $db->prepare('UPDATE players SET ' . implode(', ', $set) . ' WHERE ID = :id')->execute($par);
        }
        if ($mush > 0)      { $given[] = number_format($mush) . ' ' . sf_reward_label('mush');           $amt['mush'] = $mush; }
        if ($gold > 0)      { $given[] = number_format($gold) . ' ' . sf_reward_label('gold');           $amt['gold'] = $gold; }
        if ($hourglass > 0) { $given[] = number_format($hourglass) . ' ' . sf_reward_label('hourglass'); $amt['hourglass'] = $hourglass; }
        if ($luckycoin > 0) { $given[] = number_format($luckycoin) . ' ' . sf_reward_label('luckycoin'); $amt['luckycoin'] = $luckycoin; }
        if ($petfood > 0)   { $given[] = number_format($petfood) . ' ' . sf_reward_label('petfood');     $amt['petfood'] = $petfood; }

        /* ── demirci: metin kolonu, önce oku sonra yaz ── */
        if ($metal > 0 || $arcane > 0) {
            $st = $db->prepare('SELECT blacksmith FROM players WHERE ID = :id');
            $st->execute([':id' => $playerId]);
            $raw = (string) ($st->fetchColumn() ?: '0/0/0/0');
            $db->prepare('UPDATE players SET blacksmith = :b WHERE ID = :id')
               ->execute([':b' => sf_reward_apply_blacksmith($raw, $metal, $arcane), ':id' => $playerId]);
            if ($metal > 0)  { $given[] = number_format($metal) . ' ' . sf_reward_label('metal');   $amt['metal'] = $metal; }
            if ($arcane > 0) { $given[] = number_format($arcane) . ' ' . sf_reward_label('arcane'); $amt['arcane'] = $arcane; }
        }

        /* ── ruhlar: yeraltı satırı yoksa oluştur (itemshop ile aynı desen) ── */
        if ($souls > 0) {
            $up = $db->prepare('UPDATE underworld SET soul = soul + :s WHERE owner = :o');
            $up->execute([':s' => $souls, ':o' => $playerId]);
            if ($up->rowCount() === 0) {
                $db->prepare('INSERT INTO underworld(owner, soul) VALUES(:o, :s)')
                   ->execute([':o' => $playerId, ':s' => $souls]);
            }
            $given[] = number_format($souls) . ' ' . sf_reward_label('souls');
            $amt['souls'] = $souls;
        }

        /* ── odun/taş: GİZLİ DEPO üzerinden (bkz. dosya başı) ──
           ⚠️ Gerçekten yatan miktar tavan yüzünden daha az olabilir; ekrana
              istenen değil YATAN miktar yazılır, yoksa "verildi" yalanı olur. */
        if (($wood > 0 || $stone > 0) && sf_reward_load_fortress()) {
            $r = Fortress::addOutsideResources($db, $playerId, $wood, $stone);
            $realWood  = (int) ($r['safe_wood'] ?? 0)  + (int) ($r['main_wood'] ?? 0);
            $realStone = (int) ($r['safe_stone'] ?? 0) + (int) ($r['main_stone'] ?? 0);
            if ($realWood > 0)  { $given[] = number_format($realWood) . ' ' . sf_reward_label('wood');   $amt['wood'] = $realWood; }
            if ($realStone > 0) { $given[] = number_format($realStone) . ' ' . sf_reward_label('stone'); $amt['stone'] = $realStone; }
        }

        /* ── LEGENDARY TAŞ / EŞYA — envanter yuvası tüketir ──────────────────
           ⚠️ Eşya ŞEKLİ UYDURULMADI: her ikisi de oyunun kendi üreticisinden
              (`Item::genItem`) çıkıyor. Elle "legendary görünümlü" bir satır
              yazmak D-145'te yaşanan hatanın aynısı olurdu.
           ⚠️ `genItem` legendary'yi ŞANSA bağlı veriyor; burada garanti isteniyor,
              o yüzden ilgili şans ayarları GEÇİCİ olarak %100'e çekilip sonra
              eski değerine döndürülüyor (`finally`). Global sızdırmak, aynı
              istekteki başka eşya üretimlerini de legendary yapardı. */
        $legGem  = max(0, (int) ($reward['legendary_gem'] ?? 0));
        $legItem = max(0, (int) ($reward['legendary_item'] ?? 0));
        if (($legGem > 0 || $legItem > 0) && sf_reward_load_item()) {
            $st = $db->prepare('SELECT lvl, class FROM players WHERE ID = :id');
            $st->execute([':id' => $playerId]);
            $p = $st->fetch(PDO::FETCH_ASSOC) ?: ['lvl' => 1, 'class' => 1];
            $lvl   = max(1, (int) $p['lvl']);
            $class = max(1, (int) $p['class']);

            $used  = sf_reward_used_slots($db, $playerId);
            $chest = sf_reward_chest_size($db, $playerId);

            $eski = [
                'legendary_gem_chance'      => $GLOBALS['legendary_gem_chance'] ?? null,
                'legendary_quest_chance'    => $GLOBALS['legendary_quest_chance'] ?? null,
                'legendary_quest_min_level' => $GLOBALS['legendary_quest_min_level'] ?? null,
            ];
            $curve = array_key_exists('__sf_leg_gem_chance', $GLOBALS) ? $GLOBALS['__sf_leg_gem_chance'] : null;
            try {
                // ⚠️ Eğri modu KAPATILIYOR: açık kalırsa taş şansını o belirler ve %100 tutmaz.
                unset($GLOBALS['__sf_leg_gem_chance']);
                $GLOBALS['legendary_gem_chance']      = 100;
                $GLOBALS['legendary_quest_chance']    = 100;
                $GLOBALS['legendary_quest_min_level'] = 1;

                $verilenGem = 0;
                for ($i = 0; $i < $legGem; $i++) {
                    $slot = sf_reward_free_slot($used, $chest);
                    if ($slot === false) { break; }          // yer bitti: kalanı VERME
                    $it = Item::genItem(15, $lvl, $class, 100, 20, 'shop');
                    sf_reward_insert_item($db, $playerId, (int) $slot, is_array($it) ? $it : []);
                    $verilenGem++;
                }
                $verilenItem = 0;
                for ($i = 0; $i < $legItem; $i++) {
                    $slot = sf_reward_free_slot($used, $chest);
                    if ($slot === false) { break; }
                    /* Rastgele parça (2 = kalkan; büyücü/suikastçıda uygun değil,
                       `genItem` zaten yeniden atıyor ama baştan elemek daha temiz). */
                    do { $tip = mt_rand(1, 10); } while ($tip === 2 && $class !== 1);
                    // 1000000 öneki → `genItem` içinde `place = 'other'` (legendary yolu)
                    $it = Item::genItem(1000000 + $tip, $lvl, $class, 100, 0, 'other');
                    sf_reward_insert_item($db, $playerId, (int) $slot, is_array($it) ? $it : []);
                    $verilenItem++;
                }
                if ($verilenGem > 0)  { $given[] = $verilenGem . ' ' . sf_reward_label('legendary_gem');   $amt['legendary_gem'] = $verilenGem; }
                if ($verilenItem > 0) { $given[] = $verilenItem . ' ' . sf_reward_label('legendary_item'); $amt['legendary_item'] = $verilenItem; }
            } finally {
                foreach ($eski as $k => $v) {
                    if ($v === null) { unset($GLOBALS[$k]); } else { $GLOBALS[$k] = $v; }
                }
                if ($curve !== null) { $GLOBALS['__sf_leg_gem_chance'] = $curve; }
            }
        }

        if ($ownTransaction) $db->commit();
        return ['ok' => true, 'error' => '', 'given' => $given, 'given_amounts' => $amt];
    } catch (Throwable $e) {
        if ($ownTransaction && $db->inTransaction()) {
            $db->rollBack();
            $given = $amt = [];
        }
        if (function_exists('sf_log_game_event')) {
            sf_log_game_event('reward.grant_failed', ['player' => $playerId, 'message' => $e->getMessage()]);
        }
        return ['ok' => false, 'error' => 'Could not grant the reward.', 'given' => $given, 'given_amounts' => $amt];
    }
}
