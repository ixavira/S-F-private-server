<?php
/**
 * shop/pages/calendar.php — EVENT CALENDAR (oyun-içi görünüme yakın)
 *
 * Kullanıcı isteği (liste md.25): *"Webshoptaki event calendar'da eventlerin
 * bilgileri yazıyor, halbuki oyun içindeki gibi o taverndeki adama
 * tıkladığımızda çıkan RESİMLER çıksa, aynı taverndeki gibi ÜSTÜNE
 * GELDİĞİMİZDE ÖZELLİKLERİ gözükse daha hoş olabilir."*
 *
 * ⛔ ÖNCEKİ HÂLİ: her gün için ham sunucu numarası ("Event 10") ve üç bonus.
 *    Oyuncu hangi event olduğunu numaradan anlayamıyordu.
 *
 * ★ ŞİMDİ — VE ÜÇÜ DE UYDURMA DEĞİL, ÖLÇÜLDÜ:
 *   · RESİM  → `shop/img/events/event_icon_*.png` (oyunun kendi ikonları)
 *   · AD     → dil paketi `event_name_*`   (res/sfgame3/lang/15.200/sfgame_en.bin)
 *   · ÖZELLİK→ dil paketi `event_description_*` — taverndeki maddelerin aynısı
 *   Eşleme `sf/eventcore.php` → `sf_event_display_map()`; kanıt durumu orada
 *   dürüstçe yazılı, bilinmeyen bitler "Special event" olarak çiziliyor.
 *
 * ⚠️ BİR GÜNDE BİRDEN FAZLA EVENT OLUR. `currSpecialSub` tek bir olay değil
 *    BİT MASKESİDİR (D-176). Eski ekran tek numara gösterdiği için bunu
 *    tamamen gizliyordu; artık o günün TÜM olayları ayrı ayrı çiziliyor.
 *
 * ⚠️ Açıklamalardaki `%1`, `%2` yer tutucuları oyunun satır-başına ayrı
 *    çarpanları; bizde tek `xpbonus`/`goldbonus` var. YANLIŞ SAYI göstermemek
 *    için yer tutucular "More/more" ile değiştiriliyor (bkz. sf/langpack.php)
 *    ve günün GERÇEK çarpanları kartın altında ayrıca yazılıyor.
 *
 * VERİ KAYNAĞI (sf/settings.helpers.php):
 *   `sf_get_event_presets()` · `sf_get_daily_event_rotation_order()` ·
 *   `sf_find_current_event_preset_key()`
 * ⚠️ Projeksiyon rotasyon AÇIKKEN geçerli; kapalıyken sayfa bunu açıkça yazar.
 */

declare(strict_types=1);

require_once __DIR__ . '/../../sf/settings.helpers.php';
require_once __DIR__ . '/../../sf/eventcore.php';   // sf_event_list_from_mask()

if (!function_exists('sf_cal_project')) {
/**
 * Bugünden başlayarak $days günlük event projeksiyonu.
 * @return array<int,array{date:string,preset:array,key:string,today:bool}>
 */
function sf_cal_project(int $days): array
{
    $presets  = sf_get_event_presets();
    $rotation = sf_get_daily_event_rotation_order();
    if (empty($rotation)) return [];

    if (!empty($GLOBALS['tavernManualEvents'])) {
        $rotation = ['manual'];
        $presets['manual'] = array_intersect_key($GLOBALS, $presets['set_event_0']);
    }
    $currentKey = sf_find_current_event_preset_key();
    $startIx    = $currentKey !== null ? array_search($currentKey, $rotation, true) : false;
    if ($startIx === false) $startIx = 0;

    try {
        $tz = new DateTimeZone((string) ($GLOBALS['timezone'] ?? 'UTC'));
    } catch (Exception $e) {
        $tz = new DateTimeZone('UTC');
    }
    $day = new DateTimeImmutable('today', $tz);

    $out = [];
    for ($i = 0; $i < $days; $i++) {
        $key = $rotation[($startIx + $i) % count($rotation)];
        if (!isset($presets[$key])) continue;
        $out[] = [
            'date'   => $day->modify("+$i day")->format('Y-m-d'),
            'preset' => $presets[$key],
            'key'    => $key,
            'today'  => ($i === 0),
        ];
    }
    return $out;
}

/** Bir preset'in SUNUCUDA GERÇEKTEN uygulanan çarpanları. @return array<int,string> */
function sf_cal_perks(array $p): array
{
    $perks = [];
    if ((int) $p['xpbonus']   > 1)  $perks[] = (int) $p['xpbonus'] . '&times; XP';
    if ((int) $p['goldbonus'] > 1)  $perks[] = (int) $p['goldbonus'] . '&times; gold';
    if ((int) $p['epicbonus'] > 30) $perks[] = (int) $p['epicbonus'] . '% epic';
    if (!empty($p['skipAdventureTravel'])) $perks[] = 'no travel time';
    return $perks;
}
}

/* ─── Görünüm (bu sayfa salt-okunur; satın alma yok) ──────────────────── */
if (!function_exists('sf_shop_render')) {
function sf_shop_render(array $player, array $SHOP, ?array $msg): void
{
    $rotationOn = empty($GLOBALS['tavernManualEvents']) && !empty($GLOBALS['event_auto_rotate_daily']);
    $days       = (int) ($SHOP['event_calendar']['days'] ?? 30);
    $plan       = sf_cal_project($days);
    $today      = $plan[0]['preset'] ?? null;
    $tzName     = (string) ($GLOBALS['timezone'] ?? 'UTC');
    $cycle      = !empty($GLOBALS['tavernManualEvents']) ? 1 : count(sf_get_daily_event_rotation_order());

    /** Bir olay rozeti (ikon + üstüne gelince ad/özellikler). */
    $rozet = static function (array $ev, bool $buyuk = false): void {
        $boy = $buyuk ? 44 : 30;
        ?>
        <span class="ev-chip" tabindex="0">
          <img src="img/events/<?= e($ev['icon']) ?>" alt="<?= e($ev['name']) ?>"
               width="<?= $boy ?>" height="<?= $boy ?>" loading="lazy">
          <span class="ev-tip">
            <b><?= e($ev['name']) ?></b>
            <?php if ($ev['desc']): ?>
              <ul><?php foreach ($ev['desc'] as $d): ?><li><?= e($d) ?></li><?php endforeach; ?></ul>
            <?php else: ?>
              <span class="ev-tip-none">The game does not describe this one.</span>
            <?php endif; ?>
          </span>
        </span>
        <?php
    };
    ?>
    <style>
    /* ── Olay rozeti + ipucu ─────────────────────────────────────────────
       ⚠️ `:focus-within` DE var: dokunmatik ekranda `:hover` çalışmaz,
          `tabindex="0"` + dokunma odağı ipucunu açar. Yoksa özellikler
          telefonda hiç görünmezdi — istek tam olarak "üstüne gelince
          özellikler görünsün" idi. */
    .ev-chip{position:relative;display:inline-block;line-height:0;margin:2px;cursor:help;outline:none}
    .ev-chip img{border-radius:6px;background:rgba(0,0,0,.25);
      border:1px solid rgba(232,196,106,.30);transition:border-color .15s,transform .15s}
    .ev-chip:hover img,.ev-chip:focus img{border-color:var(--gf-gold);transform:translateY(-1px)}
    /* ⚠️ BİLDİRİLEN BUG: ipucu kutusu ikonun ORTASINA hizalı (translateX(-50%)).
       Soldaki ikonlarda kutunun sol yarısı görünür alanın DIŞINA taşıyor, mağaza
       menü içinde IFRAME olarak açıldığı için çerçevenin dışı hiç çizilmiyordu →
       yazı yarıdan kesik görünüyordu. Kaydırma miktarını `--ev-dx` taşıyor, değeri
       aşağıdaki betik ölçerek veriyor (CSS tek başına yapamaz: elemanın EKRANDAKİ
       yerini yalnız JS bilir). Yukarıda yer kalmadığında `.below` ile ikonun altına
       geçiyor — sayfanın en üstündeki "Today" rozetlerinde üst kenar da kırpıyordu.
       `display:none` yerine `visibility` KULLANILIYOR: display:none olan kutunun
       ölçüsü alınamaz, alınamayınca kaydırma da hesaplanamaz. */
    .ev-tip{
      position:absolute;left:50%;bottom:calc(100% + 8px);
      transform:translateX(calc(-50% + var(--ev-dx,0px)));
      z-index:60;visibility:hidden;opacity:0;pointer-events:none;
      width:270px;max-width:78vw;padding:9px 11px;
      background:#08202a;border:1px solid rgba(232,196,106,.55);border-radius:7px;
      box-shadow:0 10px 26px rgba(0,0,0,.7);line-height:1.5;text-align:left;
      font-size:12px;color:#dbe9f1;white-space:normal;transition:opacity .12s}
    .ev-tip.below{bottom:auto;top:calc(100% + 8px)}
    .ev-chip:hover .ev-tip,.ev-chip:focus .ev-tip,.ev-chip:focus-within .ev-tip{
      visibility:visible;opacity:1}
    .ev-tip b{display:block;margin-bottom:5px;color:var(--gf-gold);font-size:12.5px}
    .ev-tip ul{margin:0;padding-left:16px}
    .ev-tip li{margin:2px 0}
    .ev-tip-none{color:var(--gf-dim)}
    /* Gün kartları
       ⚠️ YÜKSELTME YALNIZ ÜSTÜNDE DURULAN KARTA: kartlar boyama sırasında DOM
       sırasını izliyor, yani ipucu komşu kartın ALTINDA kalabiliyor. Kalıcı bir
       z-index vermek işi TERSİNE çeviriyor — "Today" kartı sabit yukarıdayken bu
       kez alttaki günlerin ipucunu O örtüyordu (kullanıcı geri bildirimi). Doğrusu:
       yalnız o an etkileşilen kart yükselsin, geri kalan her şey yerinde kalsın.
       Aynı değer + DOM sırası → aşağıdaki gün kartı "Today"in de üstüne çıkar. */
    .ev-day{border:1px solid var(--gf-line);border-radius:8px;padding:9px 10px;
      background:rgba(0,0,0,.18);position:relative}
    .ev-today{position:relative}
    .ev-day:hover,.ev-day:focus-within,
    .ev-today:hover,.ev-today:focus-within{z-index:20}
    .ev-day.today{border-color:var(--gf-gold);background:rgba(232,196,106,.09)}
    .ev-date{font-size:11.5px;color:var(--gf-dim);margin-bottom:6px}
    .ev-day.today .ev-date{color:var(--gf-gold)}
    .ev-icons{min-height:34px}
    .ev-bonus{margin-top:6px;font-size:11.5px;color:#a9c8d6}
    .ev-grid{display:grid;grid-template-columns:repeat(auto-fill,minmax(210px,1fr));gap:9px}
    /* ⚠️ Hiçbir kapta `overflow:hidden` YOK — ipucu kartın dışına taşabilmeli.
       Tek gerçek sınır mağazanın penceresi (iframe); onu betik gözetiyor. */
    </style>

    <h1>Event Calendar</h1>
    <div class="sub">
      What runs on which day &middot; next <?= count($plan) ?> days &middot; server time (<?= e($tzName) ?>)
    </div>

    <?php if ($msg !== null): ?>
      <div class="msg <?= e($msg['type']) ?>" style="margin-top:12px"><?= e($msg['text']) ?></div>
    <?php endif; ?>

    <?php if (!empty($GLOBALS['tavernManualEvents'])): ?>
      <div class="notice" style="margin-top:12px">The current Tavern selection stays active until an administrator changes it.</div>
    <?php elseif (!$rotationOn): ?>
      <div class="notice" style="margin-top:12px">
        Daily rotation is currently <b>off</b> — events are set manually, so the days below are
        only what <i>would</i> run if rotation were enabled. Today's entry is still accurate.
      </div>
    <?php endif; ?>

    <?php if ($today !== null): ?>
      <?php $bugun = sf_event_list_from_mask((int) ($today['currSpecialSub'] ?? 0)); ?>
      <h2 style="margin-top:16px">Today</h2>
      <div class="card ev-today">
        <?php if ($bugun): ?>
          <div style="margin-bottom:6px">
            <?php foreach ($bugun as $ev) { $rozet($ev, true); } ?>
          </div>
          <div class="d">
            <?= implode(' &middot; ', array_map(static fn($e) => e($e['name']), $bugun)) ?>
          </div>
        <?php else: ?>
          <div class="d">No special event today.</div>
        <?php endif; ?>
        <div class="d" style="margin-top:8px">
          <b>Applied right now:</b>
          <?= implode(' &middot; ', sf_cal_perks($today)) ?: 'no extra multipliers' ?>
          &middot; rotation <?= $rotationOn ? 'daily' : 'manual' ?>
          &middot; cycle <?= (int) $cycle ?> days
        </div>
        <div class="d" style="margin-top:6px;opacity:.8">
          Hover (or tap) an icon to see what it does &mdash; the same list the tavern shows.
        </div>
      </div>
    <?php endif; ?>

    <h2 style="margin-top:18px">Upcoming</h2>
    <div class="ev-grid">
      <?php foreach ($plan as $row): ?>
        <?php
          $p     = $row['preset'];
          $evs   = sf_event_list_from_mask((int) ($p['currSpecialSub'] ?? 0));
          $perks = sf_cal_perks($p);
          $dow   = date('D', strtotime($row['date']));
        ?>
        <div class="ev-day<?= $row['today'] ? ' today' : '' ?>">
          <div class="ev-date">
            <?= e($row['date']) ?> &middot; <?= e($dow) ?>
            <?= $row['today'] ? ' &mdash; <b>today</b>' : '' ?>
          </div>
          <div class="ev-icons">
            <?php if ($evs): ?>
              <?php foreach ($evs as $ev) { $rozet($ev); } ?>
            <?php else: ?>
              <span class="d">&mdash;</span>
            <?php endif; ?>
          </div>
          <div class="ev-bonus">
            <?= $perks ? implode(' &middot; ', $perks) : '<span style="color:var(--gf-dim)">no multipliers</span>' ?>
          </div>
        </div>
      <?php endforeach; ?>
    </div>

    <div class="d" style="margin-top:14px;line-height:1.6">
      Several events can run on the same day &mdash; every icon above is one of them.
      Names and descriptions come straight from the game client, so they match what the
      tavern tells you. The rotation advances once per day and loops after
      <?= (int) $cycle ?> days, so you can plan ahead: save your adventures for an XP day,
      your quests for a gold day.
      <br><span style="opacity:.75">Numbers inside a description are shown as
      &ldquo;more&rdquo; because the game varies them per line; the multipliers this server
      actually applies are the ones listed under each day.</span>
    </div>

    <script>
    /* ── İpucu konumlayıcı (bildirilen bug: soldaki ikonlarda yazı kesiliyordu) ──
       Kutu ikonun ortasına hizalı olduğu için görünür alanın soluna/sağına taşıyor,
       taşan kısım çizilmiyordu. Burada kutu ÖLÇÜLÜP sığacak kadar yatay kaydırılıyor;
       yukarıda yer yoksa ikonun altına alınıyor. Ölçüler `documentElement.client*`
       ile alınıyor — mağaza menüde IFRAME içinde açıldığı için görünür alan
       pencerenin değil ÇERÇEVENİN ölçüsüdür ve kırpan da odur. */
    (function () {
      var KENAR = 8;     // görünür kenar ile kutu arasında bırakılan pay
      var acik  = null;  // o an üstünde durulan rozet

      function rozet(hedef) {
        return (hedef && hedef.closest) ? hedef.closest('.ev-chip') : null;
      }

      function yerlestir(chip) {
        var tip = chip.querySelector('.ev-tip');
        if (!tip) return;

        /* Önce sıfırla: ölçüm KAYDIRMASIZ hâlin üzerinden yapılmalı. */
        tip.classList.remove('below');
        tip.style.setProperty('--ev-dx', '0px');

        var genislik = document.documentElement.clientWidth;
        var yukseklik = document.documentElement.clientHeight;
        var k = tip.getBoundingClientRect();
        var i = chip.getBoundingClientRect();

        var dx = 0;
        if (k.left < KENAR)                     dx = KENAR - k.left;
        else if (k.right > genislik - KENAR)    dx = (genislik - KENAR) - k.right;
        if (dx) tip.style.setProperty('--ev-dx', Math.round(dx) + 'px');

        /* Yukarıda yer yok ama aşağıda var → ikonun altına. */
        if (i.top - k.height - KENAR < 0 && i.bottom + k.height + KENAR <= yukseklik) {
          tip.classList.add('below');
        }
      }

      function ac(olay) {
        var chip = rozet(olay.target);
        if (!chip || chip === acik) return;   // aynı rozette gereksiz hesap yok
        acik = chip;
        yerlestir(chip);
      }

      document.addEventListener('mouseover', ac);
      document.addEventListener('focusin', ac);   // dokunmatik: tabindex ile odak
      document.addEventListener('mouseout', function (olay) {
        if (rozet(olay.target) === acik) acik = null;
      });
      /* Açık ipucu varken sayfa kayarsa/boyut değişirse hizalama bozulur. */
      window.addEventListener('scroll', function () { if (acik) yerlestir(acik); }, true);
      window.addEventListener('resize', function () { if (acik) yerlestir(acik); });
    })();
    </script>
    <?php
}
}
