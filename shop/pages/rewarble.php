<?php
/**
 * shop/pages/rewarble.php — REWARBLE HEDİYE KARTI ÖDEMESİ (Faz 10 · N1b)
 *
 * ★ SAYFA SÖZLEŞMESİ: `shop/index.php` bu dosyayı HTML'den ÖNCE require eder ve
 *   çıktıyı `sf_shop_render()` çağırarak alır (D-50 EK-3).
 *
 * Akış: oyuncu bayiden Rewarble kodu alır → burada paketi seçip kodu girer →
 * kayıt **pending** olur → yetkili doğrulayıp onaylayınca mantar yüklenir.
 * Tüm mantık `sf/rewarble.php`'de; bu dosya yalnız ekran + POST yönlendirmesi.
 *
 * ⚠️ FİYAT/MANTAR BURADA YAZILI DEĞİL — `sf/shop_catalog.json`'dan (kripto
 *    ödemesiyle AYNI katalog) gelir. İki liste tutmak D-15'te fiyat uyuşmazlığı
 *    üretmişti; burada da "1.99€ kod 5000 mantar verdi" olurdu.
 *
 * ⚠️ KOD = PARADIR. Ekranda geçmiş listesinde MASKELİ gösterilir; tam kodu
 *    yalnız yetkili paneli açar.
 */

declare(strict_types=1);

require_once __DIR__ . '/../../sf/rewarble.php';
require_once __DIR__ . '/../../sf/misc.php';    // Misc::getRegistrationIp (vekil-farkında)
require_once __DIR__ . '/../../sf/captcha.php'; // N1c — kendi ürettiğimiz captcha
require_once __DIR__ . '/../../sf/payment.php'; // sf_pay_rewarble_available (admin gizleme)

/* ═══ POST — include zamanında, fonksiyonun DIŞINDA ═════════════════════ */

$pid = (int) $player['ID'];

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && ($_POST['action'] ?? '') === 'rewarble_submit') {
    /* ⚠️ Yetkili hediye kartını panelden gizlemişse YENİ gönderim kabul edilmez.
       Kontrol POST'un başında: ekranı gizleyip POST'u açık bırakmak, formu
       kaydetmiş birinin gönderimine devam etmesi demekti.
       (Ödeme penceresindeki `payment/pay.php` AYRI yoldur ve bilerek engellenmez:
        orada oyuncu kartı ZATEN almıştır — bkz. sf_pay_rewarble_usable().) */
    if (!sf_pay_rewarble_available()) {
        $msg = ['type' => 'err', 'text' => 'Gift card payment is currently unavailable.'];
    } elseif (!sf_captcha_verify($db, (string) ($_POST['captcha_token'] ?? ''),
                                (string) ($_POST['captcha_answer'] ?? ''), 'rewarble')) {
        $msg = ['type' => 'err', 'text' => 'Security check failed — please try again.'];
    } else {
        $res = sf_rw_submit(
            $db,
            $pid,
            (string) ($_POST['code'] ?? ''),
            (string) ($_POST['package'] ?? ''),
            Misc::getRegistrationIp()
        );
        $msg = ['type' => $res['ok'] ? 'ok' : 'err', 'text' => (string) ($res['message'] ?? '')];
    }
}

/* ═══ Çıktı ═════════════════════════════════════════════════════════════ */
if (!function_exists('sf_shop_render')) {
function sf_shop_render(array $player, array $SHOP, ?array $msg): void
{
    /** @var PDO $db */
    $db  = $GLOBALS['db'];
    $pid = (int) $player['ID'];

    $cfg      = sf_rw_config();
    $packages = sf_rw_packages();
    $vendors  = sf_rw_vendors();
    $extras   = sf_rw_extra_links();
    $mine     = sf_rw_list_for_player($db, $pid);

    /* Bu sayfa BAĞIMSIZ giriş noktasıdır (menü → Shop → Gift Card): oyun içinden
       paket seçmeden gelen oyuncular için. Oyun içi akış artık ödeme penceresinin
       İÇİNDE (payment/pay.php · `method=rewarble`) — orada paket zaten siparişte
       yazılı olduğu için tekrar sorulmaz.
       `?pkg=` isteğe bağlı önseçim sağlar (bir yerden paket bilgisiyle gelinirse).
       ⚠️ Serbest girdi: katalogda YOKSA yok sayılır (whitelist). */
    $preselect = (string) ($_GET['pkg'] ?? '');
    if (!isset($packages[$preselect])) {
        $preselect = '';
    }
    ?>
    <style>
    /* Bayi logo matrisi — logolar farklı en/boy oranlarında, kutu içinde ortalanır */
    .rwv{display:grid;grid-template-columns:repeat(auto-fill,minmax(132px,1fr));gap:10px;margin-top:10px}
    .rwv a{
      display:flex;align-items:center;justify-content:center;height:62px;padding:8px;
      background:rgba(6,20,26,.75);border:1px solid rgba(232,196,106,.22);border-radius:6px;
      transition:.15s ease;text-decoration:none;
    }
    .rwv a:hover{border-color:var(--gf-gold);background:rgba(10,34,43,.9);transform:translateY(-1px)}
    .rwv img{max-width:100%;max-height:100%;object-fit:contain;display:block}
    .rwlinks{margin-top:10px;font-size:12px}
    .rwlinks a{color:var(--gf-gold-bright)}
    /* Gönderim geçmişi.
       ⚠️ MOBİL (N-6): 6 sütunlu tablo 360px ekranda 47px TAŞIYORDU (ölçüldü).
          Sayfanın yatay kaymasi yasak → tablo KENDİ kabında kayar. */
    .rwscroll{overflow-x:auto;-webkit-overflow-scrolling:touch;margin-top:10px}
    .rwtbl{width:100%;min-width:520px;border-collapse:collapse;font-size:12.5px}
    .rwtbl th{text-align:left;color:#8bb3c4;font-size:11px;text-transform:uppercase;
              letter-spacing:.5px;padding:6px 8px;border-bottom:1px solid rgba(120,165,185,.25)}
    .rwtbl td{padding:7px 8px;border-bottom:1px dashed rgba(120,165,185,.18);color:#e6f1f7}
    .rwtbl code{font-family:Consolas,monospace;color:var(--gf-gold-bright)}
    .rwst{font-weight:bold;font-size:11px;text-transform:uppercase;letter-spacing:.5px;
          padding:2px 8px;border-radius:10px;border:1px solid;white-space:nowrap}
    .rwst.pending {color:#f0d68a;border-color:rgba(232,196,106,.55);background:rgba(232,196,106,.12)}
    .rwst.approved{color:#9be6a8;border-color:rgba(120,220,140,.5); background:rgba(120,220,140,.12)}
    .rwst.rejected{color:#e8b3a8;border-color:rgba(200,90,70,.55);  background:rgba(200,90,70,.14)}
    .rwform{display:grid;grid-template-columns:1fr;gap:10px;margin-top:12px}

    /* ─── Paket karoları (N-6 görsel yenileme) ────────────────────────────────
       Açılır liste yerine görselli seçim. Radyo düğmesi ERİŞİLEBİLİRLİK için
       duruyor (klavye + ekran okuyucu) ama görsel olarak gizli; seçili durum
       `:has()` ile boyanır, desteklemeyen tarayıcıda `.on` sınıfı devreye girer. */
    .pkgs{display:grid;grid-template-columns:repeat(auto-fit,minmax(132px,1fr));gap:10px;margin-top:12px}
    .pkg{
      display:flex;flex-direction:column;align-items:center;gap:5px;cursor:pointer;
      padding:12px 8px;border-radius:8px;text-align:center;
      background:linear-gradient(180deg,rgba(20,65,79,.55),rgba(10,34,43,.65));
      border:1px solid rgba(232,196,106,.26);transition:.15s ease;
    }
    .pkg:hover{border-color:rgba(232,196,106,.6);transform:translateY(-2px)}
    .pkg input{position:absolute;opacity:0;width:0;height:0}
    .pkg img{width:88px;height:88px;object-fit:cover;border-radius:8px;display:block;
      box-shadow:0 3px 12px rgba(0,0,0,.5)}
    .pkg .pn{font-size:12.5px;font-weight:bold;color:#e6f1f7}
    .pkg .pp{font-size:14px;font-weight:bold;color:var(--gf-gold-bright)}
    .pkg:has(input:checked),.pkg.on{
      border-color:var(--gf-gold);
      background:linear-gradient(180deg,#1a5163,#0d2c37);
      box-shadow:0 0 16px rgba(232,196,106,.25)
    }
    .pkg:has(input:focus-visible){outline:2px solid var(--gf-gold-bright);outline-offset:2px}
    @media (prefers-reduced-motion:reduce){.pkg{transition:none}.pkg:hover{transform:none}}
    .rwform label{display:block;font-size:11px;color:#8bb3c4;text-transform:uppercase;
                  letter-spacing:.5px;margin-bottom:4px}
    .rwform select,.rwform input{width:100%;padding:8px;font-size:13px}
    @media (prefers-reduced-motion:reduce){.rwv a{transition:none}.rwv a:hover{transform:none}}
    /* Captcha (N1c) — ortak stil, sf/captcha.php'den */
    <?= sf_captcha_css() ?>
    </style>

    <div class="card">
      <h1>Rewarble Gift Card</h1>
      <div class="sub">Pay with a gift card instead of crypto</div>

      <?php if ($msg !== null && $msg['text'] !== ''): ?>
        <div class="msg <?= e($msg['type']) ?>" style="margin-top:12px"><?= e($msg['text']) ?></div>
      <?php endif; ?>

      <div class="d" style="margin-top:12px;line-height:1.65">
        Buy a <b>Rewarble</b> gift card from any of the shops below (most accept credit card,
        PayPal and local payment methods), then paste the code here and pick your package.
        An administrator verifies the code manually — your mushrooms are added after approval,
        usually within a few hours.
      </div>
    </div>

    <h2 style="margin-top:18px">1 · Where to buy a code</h2>
    <div class="card" style="max-width:none">
      <div class="rwv">
        <?php foreach ($vendors as $v): ?>
          <a href="<?= e($v['url']) ?>" target="_blank" rel="noopener noreferrer" title="<?= e($v['name']) ?>">
            <img src="img/rewarble/<?= e($v['logo']) ?>" alt="<?= e($v['name']) ?>" loading="lazy">
          </a>
        <?php endforeach; ?>
      </div>
      <?php if ($extras): ?>
        <div class="rwlinks">
          Also available:
          <?php foreach ($extras as $i => $x): ?>
            <?= $i > 0 ? ' · ' : '' ?><a href="<?= e($x['url']) ?>" target="_blank" rel="noopener noreferrer"><?= e($x['name']) ?></a>
          <?php endforeach; ?>
        </div>
      <?php endif; ?>
    </div>

    <h2 style="margin-top:18px">2 · Submit your code</h2>
    <div class="card" style="max-width:none">
      <?php if (!$cfg['enabled'] || !sf_pay_rewarble_available()): ?>
        <div class="d" style="text-align:center;padding:10px 0">
          Rewarble payment is temporarily unavailable. Please use the in-game shop
          (crypto payment) or open a support ticket.
        </div>
      <?php elseif (!$packages): ?>
        <div class="d" style="text-align:center;padding:10px 0">
          No packages are configured right now. Please open a support ticket.
        </div>
      <?php else: ?>
        <form method="post" style="margin:0">
          <input type="hidden" name="action" value="rewarble_submit">
          <?php /* N-6: paketler artık GÖRSELLİ karolar. Açılır liste erişilebilirlik
                   için duruyor ama görsel olarak gizli; karolar onu sürüyor.
                   Görsel eşlemesi katalogda (`image` alanı) — kodda sabit yok. */ ?>
          <div class="pkgs" id="pkgs">
            <?php foreach ($packages as $p): $img = sf_shop_package_image($p['identifier']); ?>
              <label class="pkg<?= $preselect === $p['identifier'] ? ' on' : '' ?>">
                <input type="radio" name="package" value="<?= e($p['identifier']) ?>"
                       <?= $preselect === $p['identifier'] ? 'checked' : '' ?> required>
                <?php if ($img !== ''): ?>
                  <img src="<?= e($img) ?>" alt="" width="88" height="88" loading="lazy">
                <?php endif; ?>
                <span class="pn"><?= e($p['label']) ?></span>
                <span class="pp"><?= e(number_format($p['fiat'], 2)) ?> <?= e($p['currency']) ?></span>
              </label>
            <?php endforeach; ?>
          </div>
          <div class="rwform">
            <div>
              <label for="rwcode">Rewarble code</label>
              <input id="rwcode" type="text" name="code" required autocomplete="off" spellcheck="false"
                     minlength="<?= (int) $cfg['code_min_len'] ?>" maxlength="<?= (int) $cfg['code_max_len'] ?>"
                     placeholder="paste the code from your gift card">
            </div>
          </div>
          <?= sf_captcha_field($db, 'rewarble', Misc::getRegistrationIp()) ?>
          <button type="submit" style="margin-top:12px">Submit code for review</button>
        </form>
        <div class="d" style="margin-top:10px;line-height:1.6">
          Pick the package that matches the value of the card you bought. If they do not match,
          the administrator will contact you instead of approving it.
          Each code can only be submitted once.
        </div>
      <?php endif; ?>
    </div>

    <?php if ($mine): ?>
      <h2 style="margin-top:18px">Your submissions</h2>
      <div class="card" style="max-width:none">
        <div class="rwscroll">
        <table class="rwtbl">
          <thead>
            <tr><th>#</th><th>Code</th><th>Package</th><th>Status</th><th>Submitted</th><th>Note</th></tr>
          </thead>
          <tbody>
          <?php foreach ($mine as $r): ?>
            <tr>
              <td><?= (int) $r['id'] ?></td>
              <?php /* MASKELİ — tam kod yalnız yetkili panelinde görünür */ ?>
              <td><code><?= e(sf_rw_mask_code((string) $r['code'])) ?></code></td>
              <td><?= e(number_format((int) $r['mush'])) ?> 🍄<br>
                  <span class="sub"><?= e(number_format((float) $r['fiat_amount'], 2)) ?> <?= e((string) $r['fiat_currency']) ?></span></td>
              <td><span class="rwst <?= e((string) $r['status']) ?>"><?= e((string) $r['status']) ?></span></td>
              <td class="sub"><?= e(date('Y-m-d H:i', (int) $r['created_at'])) ?></td>
              <td class="sub"><?= e((string) $r['admin_note']) ?></td>
            </tr>
          <?php endforeach; ?>
          </tbody>
        </table>
        </div>
      </div>
    <?php endif; ?>
    <?php
}
}
