<?php
/**
 * shop/pages/sets.php — LEGENDARY SETS (2026-12)
 *
 * Shows each legendary set: which pieces the player wears, which tier is
 * active and exactly what that tier adds (in % and in attribute points).
 * The bonus itself is applied by the game (sf/item_sets.php →
 * Player::getPercentStatMultiplier and gm_bonus('damage')); this page only reads.
 */

declare(strict_types=1);

if (!isset($index) || !$index) exit;

require_once __DIR__ . '/../../sf/item_sets.php';

/** @var PDO $db @var array $player */

if (!function_exists('sf_shop_render')) {
function sf_shop_render(array $player, array $SHOP, ?array $msg): void
{
    global $db;
    $pid   = (int) $player['ID'];
    $defs  = sf_sets_defs();
    $types = sf_sets_type_names();
    $pc = static fn($v): string => rtrim(rtrim(number_format((float) $v, 1, '.', ','), '0'), '.');

    $all = [];
    try {
        $q = $db->prepare('SELECT * FROM items WHERE owner = :p');
        $q->execute([':p' => $pid]);
        $all = $q->fetchAll(PDO::FETCH_ASSOC) ?: [];
    } catch (Throwable $e) {}
    $wornRows = array_values(array_filter($all, static fn($r) => (int) $r['slot'] >= 10 && (int) $r['slot'] < 20));
    $bagRows  = array_values(array_filter($all, static fn($r) => ((int) $r['slot'] >= 0 && (int) $r['slot'] < 5) || ((int) $r['slot'] >= 100 && (int) $r['slot'] < 1000)));
    $worn = sf_sets_count($wornRows);
    $owned = sf_sets_count($bagRows);

    /* Attribute points the sets add right now: total with sets minus total with
       sets switched off for this one calculation. */
    $gain = null;
    if (sf_sets_enabled() && $worn) {
        try {
            sf_sets_load_game_classes();
            $pl = new Player($player, $all);
            $with = $pl->getTotalStats();
            $prev = $GLOBALS['setsEnabled'] ?? null;
            $GLOBALS['setsEnabled'] = false;
            $without = $pl->getTotalStats();
            if ($prev === null) unset($GLOBALS['setsEnabled']); else $GLOBALS['setsEnabled'] = $prev;
            $gain = [];
            foreach (['str' => 'Strength', 'dex' => 'Dexterity', 'int' => 'Intelligence', 'wit' => 'Constitution', 'luck' => 'Luck'] as $k => $label) {
                $gain[$label] = max(0, (int) $with[$k] - (int) $without[$k]);
            }
        } catch (Throwable $e) { $gain = null; }
    }
    ?>
<style>
.st-head{text-align:center;display:flex;flex-direction:column;align-items:center;gap:6px;padding-bottom:18px}
.st-head h2{margin:0}
.st-sub{font-size:14px;color:var(--s400);max-width:620px}
.st-set{margin-bottom:26px;padding:20px;border-radius:14px;background:rgba(30,41,59,.4);border:1px solid rgba(249,115,22,.35);
  box-shadow:0 0 22px rgba(249,115,22,.12)}
.st-title{display:flex;flex-wrap:wrap;align-items:center;justify-content:space-between;gap:10px;margin-bottom:14px}
.st-title h3{margin:0;font-size:20px;color:#fdba74}
.st-badge{font-size:12px;font-weight:700;letter-spacing:.06em;text-transform:uppercase;padding:4px 10px;border-radius:9999px;
  color:#fed7aa;background:rgba(234,88,12,.25);border:1px solid rgba(249,115,22,.5)}
.st-kpis{display:flex;flex-wrap:wrap;gap:12px;margin-bottom:16px}
.st-kpi{flex:1 1 150px;padding:12px 16px;border-radius:12px;text-align:center;background:rgba(15,23,42,.5);border:1px solid var(--ui-border)}
.st-kpi span{display:block;font-size:12px;text-transform:uppercase;letter-spacing:.05em;color:var(--s400)}
.st-kpi b{display:block;font-size:22px;color:var(--amber400);font-variant-numeric:tabular-nums}
.st-now{padding:12px 16px;border-radius:12px;margin-bottom:16px;font-size:14px;line-height:1.6;
  background:rgba(234,88,12,.12);border:1px solid rgba(249,115,22,.35);color:var(--s200)}
.st-now b{color:#fdba74}
.st-now.off{background:rgba(15,23,42,.5);border-color:var(--ui-border);color:var(--s400)}
.st-gain{display:flex;flex-wrap:wrap;gap:6px 14px;margin-top:6px;font-size:13px;color:var(--s300)}
.st-gain b{color:var(--emerald400);font-variant-numeric:tabular-nums}
.st-pieces{display:grid;grid-template-columns:repeat(auto-fill,minmax(130px,1fr));gap:12px;margin-bottom:16px}
.st-p{position:relative;padding:10px 8px 12px;border-radius:12px;text-align:center;background:rgba(15,23,42,.55);border:1px solid var(--ui-border)}
.st-p img{display:block;width:96px;height:96px;margin:0 auto 6px;object-fit:contain;filter:grayscale(1) brightness(.45)}
.st-p.worn{border-color:rgba(249,115,22,.6);box-shadow:inset 0 0 18px rgba(249,115,22,.18)}
.st-p.worn img{filter:none}
.st-p.bag img{filter:grayscale(.4) brightness(.8)}
.st-p span{display:block;font-size:13px;color:var(--s200);font-weight:600}
.st-p i{display:block;font-style:normal;font-size:11px;margin-top:2px;color:var(--s400)}
.st-p.worn i{color:var(--emerald400)}
.st-p.bag i{color:var(--amber300)}
.st-tiers{display:flex;flex-direction:column;gap:8px}
.st-t{display:flex;align-items:center;gap:12px;padding:10px 14px;border-radius:10px;background:rgba(15,23,42,.5);border:1px solid var(--ui-border);font-size:14px;color:var(--s400)}
.st-t .n{min-width:74px;font-weight:700;color:var(--s300)}
.st-t.on{border-color:rgba(16,185,129,.55);background:rgba(16,185,129,.1);color:var(--s200)}
.st-t.on .n{color:var(--emerald400)}
.st-t.done{color:var(--s500)}
.st-t .tag{margin-left:auto;font-size:11px;font-weight:700;text-transform:uppercase;letter-spacing:.05em}
.st-t.on .tag{color:var(--emerald400)}
</style>
<?php if ($msg !== null): ?><div class="msg <?= e($msg['type']) ?>" role="status"><?= e($msg['text']) ?></div><?php endif; ?>
  <div class="st-head">
    <h2>Legendary Sets</h2>
    <div class="st-sub">Wear several pieces of the same set to get its bonus. The more pieces you wear,
      the higher the tier. The bonus is already counted on your character screen and in every fight.</div>
  </div>
<?php if (!sf_sets_enabled()): ?>
  <div class="empty">Legendary sets are switched off right now.</div>
<?php else: foreach ($defs as $key => $set):
    $count = (int) ($worn[$key]['count'] ?? 0);
    $total = count($set['pieces']);
    $b = sf_sets_tier_bonus($key, $count);
    $next = null;
    foreach ($set['tiers'] as $need => $_) if ($need > $count) { $next = $need; break; }
    $classOk = (int) $player['class'] === (int) $set['class'];
    $dir = '../res/ui/sets/' . $key . '/';
    $file = [1 => 'weapon', 2 => 'shield', 3 => 'armor', 4 => 'boots', 5 => 'gloves', 6 => 'helmet',
             7 => 'belt', 8 => 'necklace', 9 => 'ring', 10 => 'talisman']; ?>
  <section class="st-set">
    <div class="st-title">
      <h3><?= e($set['icon'] . ' ' . $set['name']) ?></h3>
      <span class="st-badge"><?= e($set['rarity']) ?> · Warrior</span>
    </div>
    <div class="st-kpis">
      <div class="st-kpi"><span>Pieces worn</span><b><?= $count ?> / <?= $total ?></b></div>
      <div class="st-kpi"><span>Attributes</span><b>+<?= $pc($b['stats']) ?>%</b></div>
      <div class="st-kpi"><span>Damage</span><b>+<?= $pc($b['damage']) ?>%</b></div>
    </div>
    <?php if ($b['tier'] > 0): ?>
      <div class="st-now">You wear <b><?= $count ?> legendary <?= e($set['name']) ?> piece<?= $count === 1 ? '' : 's' ?></b>,
        so you get <b>+<?= $pc($b['stats']) ?>% to all attributes</b><?= $b['damage'] > 0 ? ' and <b>+' . $pc($b['damage']) . '% damage</b>' : '' ?>.
        <?php if ($gain): ?>
          <div class="st-gain">That is right now:
            <?php foreach ($gain as $label => $v): ?><span><?= e($label) ?> <b>+<?= nf($v) ?></b></span><?php endforeach; ?>
          </div>
        <?php endif; ?>
        <?php if ($next !== null): ?><div class="st-gain">Wear <?= $next - $count ?> more for the next tier.</div><?php endif; ?>
      </div>
    <?php else: ?>
      <div class="st-now off"><?= $count === 0 ? 'You wear no piece of this set.' : 'You wear ' . $count . ' piece.' ?>
        Wear <?= (int) array_key_first($set['tiers']) ?> pieces to get the first bonus.
        <?= $classOk ? '' : ' This set is for warriors.' ?></div>
    <?php endif; ?>

    <div class="st-pieces">
      <?php foreach ($set['pieces'] as $t => $pic):
          $isWorn = isset($worn[$key]['types'][$t]);
          $inBag  = !$isWorn && isset($owned[$key]['types'][$t]); ?>
        <div class="st-p<?= $isWorn ? ' worn' : ($inBag ? ' bag' : '') ?>">
          <img src="<?= e($dir . ($file[$t] ?? 'weapon') . '.png') ?>" alt="" loading="lazy">
          <span><?= e($types[$t] ?? (string) $t) ?></span>
          <i><?= $isWorn ? 'Worn' : ($inBag ? 'In your backpack' : 'Missing') ?></i>
        </div>
      <?php endforeach; ?>
    </div>

    <div class="st-tiers">
      <?php foreach ($set['tiers'] as $need => [$sk, $sd, $dk, $dd]):
          $st = max(0.0, (float) sf_sets_setting($sk, $sd));
          $dm = max(0.0, (float) sf_sets_setting($dk, $dd));
          $cls = $need === $b['tier'] ? ' on' : ($need < $b['tier'] ? ' done' : ''); ?>
        <div class="st-t<?= $cls ?>">
          <span class="n"><?= (int) $need ?> pieces</span>
          <span>+<?= $pc($st) ?>% all attributes<?= $dm > 0 ? ', +' . $pc($dm) . '% damage' : '' ?></span>
          <span class="tag"><?= $need === $b['tier'] ? 'Active' : ($need < $b['tier'] ? 'Replaced' : '') ?></span>
        </div>
      <?php endforeach; ?>
    </div>
  </section>
<?php endforeach; endif;
}
}
