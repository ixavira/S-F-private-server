<?php
/**
 * info.php — oyun açılışında gösterilen DUYURU kutusu.
 *
 * `index.php` bunu koşulsuz include ediyordu ama dosya hiç yazılmamıştı →
 * her açılışta iki adet "Failed to open stream" uyarısı basılıyordu
 * (kullanıcı 2026-07-21 bildirdi: "index.php error veriyor").
 *
 * AÇMA/KAPAMA: settings.php > $showinfo  ('1' = göster, başka her şey = kapalı).
 * İÇERİK     : settings.php > $infoTitle / $infoHtml (yoksa güvenli varsayılan).
 *
 * ⚠️ CDN YOK (D-18): referans kaynak burada SweetAlert2'yi jsdelivr'dan çekiyordu;
 *    eski web shop tam bu yüzden internetsiz ortamda çöküyordu. Bu sürüm tamamen
 *    kendi kendine yeter — stil ortak temadan (res/ui/gameframe.css) gelir.
 *
 * ⚠️ ÇIKTI BOYUTU (D-?? / index.php kırılganlığı): index.php'de HTTPS yönlendirmesi
 *    header() ile yapılıyor ve output_buffering=0. $showinfo kapalıyken buradan
 *    TEK BAYT bile çıkmamalı, yoksa yönlendirme sessizce ölür.
 *
 * İLERİSİ (ROADMAP Faz 7 md.4): admin panelinden gönderilen duyurular buraya
 * $infoHtml olarak beslenecek; şimdilik settings.php'den elle yazılır.
 */

if (!isset($showinfo) || (string) $showinfo !== '1') {
    return; // kapalı → hiçbir çıktı yok (yönlendirmeyi bozmamak için şart)
}

$infoTitle = isset($infoTitle) && $infoTitle !== '' ? (string) $infoTitle : 'Server Information';
$infoHtml  = isset($infoHtml)  && $infoHtml  !== '' ? (string) $infoHtml  : '';

if ($infoHtml === '') {
    return; // gösterilecek içerik yoksa kutu da yok
}

/* ★ 2026-12: the text is cleaned by a real HTML parser (sf/html_sanitize.php).
   The old regex let `href=javascript:...` through when written without quotes,
   which matters once admins can edit this text from the panel. */
require_once __DIR__ . '/sf/html_sanitize.php';
$safeHtml = sf_sanitize_limited_html($infoHtml);
if (trim(strip_tags($safeHtml)) === '') {
    return;
}

$safeTitle = htmlspecialchars($infoTitle, ENT_QUOTES, 'UTF-8');
?>
<link rel="stylesheet" href="/res/ui/gameframe.css?v=<?= @filemtime(__DIR__ . '/res/ui/gameframe.css') ?: 1 ?>">
<style>
#sfInfoOverlay{position:fixed;inset:0;z-index:9999;display:flex;align-items:center;justify-content:center;
  background:rgba(3,12,16,.78);-webkit-backdrop-filter:blur(4px);backdrop-filter:blur(4px)}
#sfInfoBox{max-width:560px;width:calc(100% - 32px);max-height:80vh;overflow:auto;padding:22px 24px;
  border:30px solid transparent;border-image:url("/res/img/sfgame/window3.png") 34 fill stretch}
#sfInfoBox h2{margin:0 0 10px;font-size:19px;color:var(--gf-gold-bright,#e8c46a);text-shadow:0 1px 3px #000}
#sfInfoBox .sf-info-body{font-size:13.5px;line-height:1.6;color:var(--gf-text,#d7e7ee)}
#sfInfoClose{margin-top:16px;width:100%}
@media (prefers-reduced-motion:no-preference){#sfInfoBox{animation:sfInfoIn .18s ease-out}}
@keyframes sfInfoIn{from{opacity:0;transform:translateY(-8px)}to{opacity:1;transform:none}}
</style>
<div id="sfInfoOverlay" class="gf-page" role="dialog" aria-modal="true" aria-labelledby="sfInfoTitle">
  <div id="sfInfoBox">
    <h2 id="sfInfoTitle"><?= $safeTitle ?></h2>
    <div class="sf-info-body"><?= $safeHtml ?></div>
    <button type="button" id="sfInfoClose" class="gf-btn">OK</button>
  </div>
</div>
<script>
(function () {
  var ov = document.getElementById('sfInfoOverlay');
  var bt = document.getElementById('sfInfoClose');
  if (!ov || !bt) return;
  // Aynı duyuruyu her açılışta göstermemek için: metnin imzası saklanır.
  var key = 'sfInfoSeen';
  var sig = String(<?= json_encode(substr(md5($safeTitle . $safeHtml), 0, 12)) ?>);
  try { if (localStorage.getItem(key) === sig) { ov.remove(); return; } } catch (e) {}
  function close() {
    try { localStorage.setItem(key, sig); } catch (e) {}
    ov.remove();
  }
  bt.addEventListener('click', close);
  ov.addEventListener('click', function (e) { if (e.target === ov) close(); });
  document.addEventListener('keydown', function (e) { if (e.key === 'Escape') close(); });
})();
</script>
