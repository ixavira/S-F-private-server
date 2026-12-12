<?php
/**
 * shop/pages/premium.php — PREMIUM ÜYELİK SAYFASI
 *
 * NEDEN AYRI SAYFA (kullanıcı, 2026-07-21): satın alma ve durum kutusu
 * `portraits.php` içine gömülüydü → *"premium kısmı neden portraits kısmında
 * gözüküyor ki, ismimizin yanında gözükmeli ve premium sayfasında süre vb
 * gözükmeli."* Bu sayfa o isteğin karşılığı; rozet `shop/index.php` topbar'ında.
 *
 * ★★★ SAYFA SÖZLEŞMESİ (bu dosya bir kez BUNU İHLAL ETTİ, kullanıcı ekran
 *     görüntüsüyle bildirdi: "premium sayfasının sonu bozuk gözüküyor"):
 *     `shop/index.php` sayfayı HTML GÖVDESİNDEN ÖNCE `require` eder (satır ~91),
 *     sonra `<main class="content">` içinde `sf_shop_render()`'ı ÇAĞIRIR (~satır 231).
 *     ⇒ Sayfa çıktıyı DOĞRUDAN BASMAZ; **`sf_shop_render()` tanımlar.**
 *     Doğrudan basılırsa içerik belgenin en başına düşer, `.content` boş kalır.
 *     POST işlemleri include zamanında, fonksiyonun DIŞINDA çalışır.
 *
 * ÇEKİRDEK BURADA DEĞİL: tüm mantık `sf/premium.php`'de — satın alma ve hediye
 * talebi ATOMİK, yenileme mevcut bitişin ÜSTÜNE eklenir, süresiz olan süreliye
 * DÜŞÜRÜLMEZ. Bu dosya yalnız sunum + POST yönlendirmesi yapar.
 *
 * ⚠️ DÜZEN KURALI: `.item` ve `.t` YALNIZ `.grid` İÇİNDE kullanılır.
 *    `res/ui/gameframe.css` `.gf-page .item`'a panel çerçevesi + `display:flex`
 *    veriyor → `.card` içine konunca panel-içinde-panel çıkar.
 *
 * ⛔ ESKİ "günlük bonus" bölümü KALDIRILDI: yerine üç periyotlu HEDİYE sistemi
 *    geldi (liste md.21 — günlük/haftalık/aylık). İçerik `settings.php` →
 *    `$premiumGifts`, ödül motoru `sf/rewards.php`.
 */

declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/sf/premium.php';
require_once dirname(__DIR__, 2) . '/sf/payment.php';   // gerçek-para siparişi (mantarla AYNI makine)

/* ═══ POST işlemleri — include zamanında, fonksiyonun DIŞINDA ═══════════ */

$pid = (int) $player['ID'];

/** Satırı tazele: durum kutusu ve sayaçlar anında doğru görünsün. */
$sfPremRefresh = static function () use ($db, $pid, &$player): void {
    $st = $db->prepare('SELECT premium, premium_until, mush, silver FROM players WHERE ID = :id');
    $st->execute([':id' => $pid]);
    if ($fresh = $st->fetch(PDO::FETCH_ASSOC)) {
        $player = array_merge($player, $fresh);
    }
};

/* ⛔ MANTARLA SATIN ALMA KALDIRILDI (kullanıcı kararı, 2026-08-10):
      *"mantarla renew edilmemeli, sadece gerçek parayla renewlenebilir."*
   Sebep açıktı: fiyat 85.000🍄/30 gün ve mağaza kuruyla (1.000🍄 ≈ 1,99 €) bu
   ~169 € ediyor — gerçek para fiyatının (4,99 €) 34 katı. Yan yana durunca
   anlamsız bir seçenekti.
   ⚠️ Motor (`sf_premium_purchase`) SİLİNMEDİ, yalnız bu sayfadan çağrılmıyor:
      yetkili gerekirse elle premium verebilsin diye duruyor. */

/* ─── GERÇEK PARAYLA ABONELİK (liste md.21) ───────────────────────────────
   Mantar satın alımıyla AYNI ödeme makinesi: `sf_pay_create_order()` bir
   `shop_orders` satırı açar, oyuncu `payment/pay.php`de yöntemi seçer
   (kripto ya da hediye kartı), ödeme onaylanınca içerik
   `sf_pay_deliver_content()` ile teslim edilir.

   ⚠️ BURADA PREMIUM VERİLMEZ. Sipariş açmak ödeme DEĞİLDİR; teslim yalnız
      ödeme doğrulandıktan sonra olur. (Aynı hata D-16'da yaşanmıştı: itemshop
      içeriği ödeme beklemeden veriyordu.)
   ⚠️ Yönlendirme YAPILMIYOR, bağlantı gösteriliyor: mağaza menünün İÇİNDE bir
      iframe'de açılıyor; `header('Location:')` ödeme ekranını o küçük çerçeveye
      hapsederdi. Bağlantı `target="_top"` ile üst pencerede açılır. */
$sfPremiumPayUrl = '';
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && ($_POST['action'] ?? '') === 'buypremiumcash') {
    $planId = (string) ($_POST['plan'] ?? '');
    $plan = null;
    foreach (($SHOP['premium_plans'] ?? []) as $p) {
        if ((string) $p['id'] === $planId) { $plan = $p; break; }
    }

    $curPrem = sf_premium_is_active($player) && (int) ($player['premium_until'] ?? 0) === 0;

    if ($plan === null) {
        $msg = ['type' => 'err', 'text' => 'Unknown plan.'];
    } elseif ($curPrem) {
        $msg = ['type' => 'err', 'text' => 'You already have lifetime premium.'];
    } elseif (!function_exists('sf_pay_create_order') || sf_pay_method_count() < 1) {
        $msg = ['type' => 'err', 'text' => 'No payment method is available right now.'];
    } else {
        $order = sf_pay_create_order(
            $db,
            $pid,
            ['identifier' => (string) $plan['id']],
            ['amount' => (int) $plan['price'], 'currency' => (string) ($SHOP['premium_currency'] ?? 'EUR')],
            [['type' => 'premium', 'days' => (int) $plan['days']]]
        );
        if ($order === null) {
            $msg = ['type' => 'err', 'text' => 'Could not start the payment. Please try again later.'];
        } else {
            $sfPremiumPayUrl = '/payment/pay.php?order=' . (int) $order['id'] . '&t=' . sf_pay_token($order);
            $sfPremiumWorld = (int) ($GLOBALS['sfRequestWorldNo'] ?? 0);
            if ($sfPremiumWorld > 0) {
                $sfPremiumPayUrl .= '&sf_world=' . $sfPremiumWorld;
            }
            $msg = ['type' => 'ok', 'text' => 'Opening the payment window…'];
        }
    }
}

/* ─── Hediye talebi (günlük · haftalık · aylık) ───────────────────────── */
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && ($_POST['action'] ?? '') === 'claimgift') {
    $period = (string) ($_POST['period'] ?? '');
    $r = sf_premium_gift_claim($db, $pid, $period);
    $msg = $r['ok']
        ? ['type' => 'ok', 'text' => ucfirst($period) . ' gift claimed: ' . implode(' · ', $r['given']) . '.']
        : ['type' => 'err', 'text' => $r['error']];
    $sfPremRefresh();
}

/* ═══ Çıktı — shop/index.php <main class="content"> içinde çağırır ══════ */
/* function_exists koruması: harness sayfayı birden çok kez include ediyor. */
if (!function_exists('sf_shop_render')) {
function sf_shop_render(array $player, array $SHOP, ?array $msg): void
{
    global $db;

    $pid       = (int) $player['ID'];
    $isPremium = sf_premium_is_active($player);
    $label     = sf_premium_label($player);
    $until     = (int) ($player['premium_until'] ?? 0);
    $lifetime  = $isPremium && $until === 0;   // süresiz olana tekrar satılmaz
    /* ⛔ `$price` / `$days` / `$canAfford` KALDIRILDI — premium artık mantarla
       satılmıyor (kullanıcı kararı). Bkz. dosyanın POST bölümündeki not. */

    $perks  = sf_premium_perks();
    $claims = sf_premium_gift_claims($db, $pid);
    $now    = time();

    /* Yalnız DOLU periyotlar çizilir — hepsi boşsa bölüm hiç görünmez. */
    $gifts = [];
    foreach (SF_PREMIUM_GIFT_PERIODS as $k) {
        $g = sf_premium_gift($k);
        if (!sf_reward_is_empty($g)) { $gifts[$k] = $g; }
    }

    /* Ekranda gösterilecek ayrıcalık listesi. Yüzdeler ayardan okunuyor —
       sayfada sabit metin YOK ki ayarı değiştirince ekran yalan söylemesin. */
    $perkRows = [];
    if (($perks['tavern_exp']  ?? 0) > 0) { $perkRows[] = '+' . (int) $perks['tavern_exp']  . '% experience from Tavern quests'; }
    if (($perks['tavern_gold'] ?? 0) > 0) { $perkRows[] = '+' . (int) $perks['tavern_gold'] . '% gold from Tavern quests'; }
    if (($perks['dungeon_exp'] ?? 0) > 0) { $perkRows[] = '+' . (int) $perks['dungeon_exp'] . '% experience in Dungeons'; }
    if (($perks['base_stats']  ?? 0) > 0) { $perkRows[] = '+' . (int) $perks['base_stats']  . '% to all your attributes'; }
    $perkRows[] = 'Custom character portraits';
    if ($gifts) { $perkRows[] = 'Premium gifts — ' . implode(' · ', array_keys($gifts)); }
    ?>
    <div class="card">
      <h1>Premium</h1>
      <div class="sub">Membership status and benefits</div>

      <?php if ($msg !== null): ?>
        <div class="msg <?= e($msg['type']) ?>" style="margin-top:12px"><?= e($msg['text']) ?></div>
      <?php endif; ?>

      <div class="grid" style="margin-top:12px">
        <div class="item">
          <img class="ico" src="img/gift_premium.png" alt="">
          <div class="t">Status</div>
          <div class="p" style="color:<?= $isPremium ? '#7bbf6a' : '#9fbecb' ?>">
            <?= $isPremium ? 'Premium' : 'Non-premium' ?>
          </div>
          <div class="d"><?= e($label) ?></div>
        </div>
        <div class="item">
          <img class="ico" src="img/events/event_icon_xp.png" alt="">
          <div class="t">Tavern &amp; Dungeons</div>
          <div class="p">
            +<?= (int) ($perks['tavern_exp'] ?? 0) ?>% XP<br>+<?= (int) ($perks['tavern_gold'] ?? 0) ?>% gold
          </div>
          <div class="d"><?= $isPremium ? 'active' : 'premium only' ?></div>
        </div>
        <div class="item">
          <img class="ico" src="img/CustomAvatar.png" alt="">
          <div class="t">Attributes</div>
          <div class="p">+<?= (int) ($perks['base_stats'] ?? 0) ?>%</div>
          <div class="d"><?= $isPremium ? 'applied in every fight' : 'premium only' ?></div>
        </div>
        <?php
        /* ⛔ Burada eskiden MANTAR FİYATI vardı (85.000🍄). Premium artık yalnız
           gerçek parayla satılıyor → kart en ucuz paketi gösteriyor. */
        $__cheap = null;
        foreach ((array) ($SHOP['premium_plans'] ?? []) as $__p) {
            if ($__cheap === null || (int) $__p['price'] < (int) $__cheap['price']) { $__cheap = $__p; }
        }
        $__cur = (string) ($SHOP['premium_currency'] ?? 'EUR');
        $__sym = $__cur === 'EUR' ? '€' : ($__cur === 'USD' ? '$' : $__cur . ' ');
        ?>
        <div class="item">
          <img class="ico" src="img/gold.png" alt="">
          <div class="t"><?= $lifetime ? 'Membership' : ($isPremium ? 'Extend' : 'Plans from') ?></div>
          <div class="p">
            <?= $lifetime ? 'Lifetime'
                : ($__cheap ? e($__sym) . number_format((int) $__cheap['price'] / 100, 2) : '—') ?>
          </div>
          <div class="d"><?= $lifetime ? 'never expires' : 'crypto or gift card' ?></div>
        </div>
      </div>
    </div>

    <?php if ($gifts): ?>
      <h2 style="margin-top:18px">Premium gifts</h2>
      <div class="grid">
        <?php foreach ($gifts as $period => $reward): ?>
          <?php
            $start = sf_premium_period_start($period, $now);
            $ready = $isPremium && (int) ($claims[$period] ?? 0) < $start;
            $next  = sf_premium_period_next($period, $now);
          ?>
          <div class="item" style="<?= $ready ? '' : 'opacity:.6' ?>">
            <img class="ico" src="img/gift_premium_open.png" alt="">
            <div class="t"><?= e(ucfirst($period)) ?> gift</div>
            <div class="p" style="font-size:12px;line-height:1.5;text-align:left">
              <?= e(str_replace(' · ', "\n", sf_reward_summary($reward))) ?>
            </div>
            <?php if (!$isPremium): ?>
              <div class="d">premium only</div>
            <?php elseif (!$ready): ?>
              <div class="d">next: <?= e(date('Y-m-d H:i', $next)) ?></div>
            <?php else: ?>
              <form method="post" style="margin-top:auto">
                <input type="hidden" name="action" value="claimgift">
                <input type="hidden" name="period" value="<?= e($period) ?>">
                <button type="submit">Claim</button>
              </form>
            <?php endif; ?>
          </div>
        <?php endforeach; ?>
      </div>
    <?php endif; ?>

    <h2 style="margin-top:18px">What Premium gives you</h2>
    <div class="card">
      <ul style="margin:0;padding-left:20px;line-height:1.9">
        <?php foreach ($perkRows as $row): ?>
          <li><?= e($row) ?></li>
        <?php endforeach; ?>
      </ul>
    </div>

    <?php
    /* ═══ GERÇEK PARAYLA ABONELİK ═══
       ⚠️ Sipariş açıldıysa ÖNCE o gösterilir: oyuncunun kaybetmemesi gereken
          tek şey ödeme bağlantısı. `target="_top"` — mağaza menünün içinde bir
          iframe'de; ödeme ekranı o çerçeveye sıkışmasın. */
    $payUrl = (string) ($GLOBALS['sfPremiumPayUrl'] ?? '');
    $plans  = $lifetime ? [] : (array) ($SHOP['premium_plans'] ?? []);
    $cur    = (string) ($SHOP['premium_currency'] ?? 'EUR');
    $sym    = $cur === 'EUR' ? '€' : ($cur === 'USD' ? '$' : $cur . ' ');
    $methods = function_exists('sf_pay_method_count') ? sf_pay_method_count() : 0;
    ?>
    <?php if ($payUrl !== ''): ?>
      <?php
      /* ★ ÖDEME EKRANI SAYFANIN ÜSTÜNDE AÇILIR — bağlantı DEĞİL.
         ⛔ İlk sürümde "Continue to payment →" diye bir bağlantı koymuştum ve
            kullanıcı haklı olarak reddetti: *"payment page falan yok, bizim
            ödeme sistemimiz öyle değildi, ekrana ödeme ekranı geliyordu."*
            Oyun içinde de böyle: `index.php` bir modal (`sfPayBox`) açıp
            `payment/pay.php`yi IFRAME'e yüklüyor. Burada aynı desen.
         ⚠️ iframe ŞART: `payment/pay.php` kendi tam sayfasını çiziyor ve adres/
            kur/geri sayım kendi içinde dönüyor. Parçalarını buraya kopyalamak
            aynı mantığı iki yerde tutmak olurdu.
         ⚠️ Çerçevenin kendi süslü kenarı var → kutu yalnız ince kenar çiziyor
            (index.php'de "çift çerçeve" hatası tam bundan çıkmıştı). */
      ?>
      <div id="sfPayOv" style="position:fixed;inset:0;z-index:9000;background:rgba(0,0,0,.8);
                               display:flex;align-items:center;justify-content:center;padding:14px">
        <div style="position:relative;width:100%;max-width:720px;height:90vh;max-height:860px;
                    border:1px solid rgba(232,196,106,.55);border-radius:8px;background:#07171d;overflow:hidden">
          <span id="sfPayX" title="Close" style="position:absolute;top:4px;right:12px;font-size:26px;
                line-height:1;color:#e8c46a;cursor:pointer;z-index:2;user-select:none">&times;</span>
          <iframe src="<?= e($payUrl) ?>" style="width:100%;height:100%;border:0" title="Payment"></iframe>
        </div>
      </div>
      <script>
      (function () {
        var ov = document.getElementById('sfPayOv');
        var x  = document.getElementById('sfPayX');
        function kapat() { if (ov) { ov.remove(); } }
        if (x) { x.addEventListener('click', kapat); }
        /* Dışarı tıklama kapatır; pencerenin İÇİNE tıklama kapatmaz. */
        if (ov) { ov.addEventListener('click', function (e) { if (e.target === ov) { kapat(); } }); }
        document.addEventListener('keydown', function (e) { if (e.key === 'Escape') { kapat(); } });
      })();
      </script>
      <h2 style="margin-top:18px">Your open order</h2>
      <div class="card" style="text-align:center">
        <div class="d" style="padding:6px 0 12px">
          Nothing is charged and no Premium is granted until the payment is confirmed.
          Closed the window by accident?
        </div>
        <a href="<?= e($payUrl) ?>" target="_top"><button type="button">Open payment again</button></a>
      </div>
    <?php endif; ?>

    <?php if ($plans && $methods > 0): ?>
      <h2 style="margin-top:18px">Buy Premium with real money</h2>
      <div class="grid">
        <?php foreach ($plans as $pl): ?>
          <?php
            $days  = (int) $pl['days'];
            $cents = (int) $pl['price'];
            /* Aylık karşılığı — indirimin gerçekten var olduğu görünsün.
               Süresizde anlamsız, o yüzden yalnız süreli paketlerde. */
            $perMonth = $days > 0 ? ($cents / max(1, $days / 30)) : 0;
          ?>
          <div class="item">
            <img class="ico" src="img/gift_premium.png" alt="">
            <div class="t"><?= e((string) $pl['label']) ?></div>
            <div class="p"><?= e($sym) ?><?= number_format($cents / 100, 2) ?></div>
            <div class="d">
              <?= $days > 0
                    ? e($sym) . number_format($perMonth / 100, 2) . ' / month'
                    : 'never expires' ?>
            </div>
            <form method="post" style="margin-top:auto">
              <input type="hidden" name="action" value="buypremiumcash">
              <input type="hidden" name="plan" value="<?= e((string) $pl['id']) ?>">
              <button type="submit">Buy</button>
            </form>
          </div>
        <?php endforeach; ?>
      </div>
      <div class="d" style="margin-top:10px;line-height:1.6">
        Paid with the same methods as mushrooms — crypto or a Rewarble gift card. Premium is
        activated automatically once the payment is confirmed. Renewing while active
        <b>adds</b> the new time on top of what you have left.
      </div>
    <?php elseif ($plans): ?>
      <h2 style="margin-top:18px">Buy Premium with real money</h2>
      <div class="card">
        <div class="d" style="text-align:center;padding:8px 0">
          No payment method is available right now. Please try again later.
        </div>
      </div>
    <?php endif; ?>

    <?php if ($lifetime): ?>
      <div class="card" style="margin-top:18px;text-align:center">
        <div class="d" style="padding:8px 0">
          Your Premium membership is <b>permanent</b> — there is nothing to renew.
        </div>
      </div>
    <?php elseif ($isPremium): ?>
      <div class="card" style="margin-top:18px;text-align:center">
        <div class="d" style="padding:8px 0">
          Active until <b><?= e(date('Y-m-d H:i', $until)) ?></b>. Buying another plan
          <b>adds</b> its time on top of what you have left — you never lose days by renewing early.
        </div>
      </div>
    <?php endif; ?>

    <div class="d" style="margin-top:14px;line-height:1.6">
      <b>Custom portraits.</b> Upload your own portrait and use it in game. Uploads are private —
      manage them on the Portraits page.
      <?php if ($gifts): ?>
        <br><b>Gifts.</b> Each gift can be claimed once per period while your membership is active.
        Wood and stone go into your Secret Storage first and overflow into the normal depot.
      <?php endif; ?>
      <br><b>Payment.</b> Premium is sold for real money only. The order uses the same
      machine as mushroom purchases — crypto or a Rewarble gift card — and Premium is granted
      only after the payment is confirmed.
    </div>
    <?php
}
}
