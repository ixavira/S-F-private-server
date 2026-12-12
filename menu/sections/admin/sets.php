<?php
/**
 * menu/sections/admin/sets.php — LEGENDARY SETS admin (2026-12)
 *
 * Give set pieces to a player (one piece, or every piece the player does not have yet). The piece is a
 * legendary item at the player's level with the set's picture; it goes into
 * the first free backpack slot (bag, then fortress chest).
 * Engine: sf/item_sets.php. Bonus values: Admin → Game Settings → Legendary sets.
 * ⚠️ CSRF and $adminPost come from the admin shell.
 */

declare(strict_types=1);

require_once dirname(__DIR__, 3) . '/sf/item_sets.php';

/** @var PDO $db @var array $player @var string $csrf @var bool $adminPost
 *  @var string $adminMsg @var string $adminErr */

$find = trim((string) ($_GET['q'] ?? $_POST['q'] ?? ''));
$target = null;
if ($find !== '') {
    $q = ctype_digit($find)
        ? $db->prepare('SELECT ID, name, lvl, class FROM players WHERE ID = :v LIMIT 1')
        : $db->prepare('SELECT ID, name, lvl, class FROM players WHERE name = :v LIMIT 1');
    $q->execute([':v' => ctype_digit($find) ? (int) $find : $find]);
    $target = $q->fetch(PDO::FETCH_ASSOC) ?: null;
    if (!$target) $adminErr = 'No player found for “' . $find . '”.';
}

$defs  = sf_sets_defs();
$types = sf_sets_type_names();

if ($adminPost && $target) {
    $pid = (int) $target['ID'];
    $act = (string) ($_POST['act'] ?? '');
    $key = (string) ($_POST['set'] ?? '');
    if (!isset($defs[$key])) {
        $adminErr = 'Unknown set.';
    } elseif ($act === 'give_piece' || $act === 'give_all') {
        if ($act === 'give_all') {
            /* Only the pieces the player does not have yet (worn or in the backpack). */
            $hq = $db->prepare('SELECT type, item_id FROM items WHERE owner = :p AND ((slot >= 0 AND slot < 20) OR (slot >= 100 AND slot < 1000))');
            $hq->execute([':p' => $pid]);
            $have = sf_sets_count($hq->fetchAll(PDO::FETCH_ASSOC) ?: [])[$key]['types'] ?? [];
            $want = array_values(array_diff(array_keys($defs[$key]['pieces']), array_keys($have)));
            if (!$want) $adminMsg = $target['name'] . ' already has every piece of this set.';
        } else {
            $want = [(int) ($_POST['type'] ?? 0)];
        }
        $given = []; $full = false;
        foreach ($want as $t) {
            if (!isset($defs[$key]['pieces'][$t])) continue;
            $slot = sf_sets_grant_piece($db, $pid, $key, $t);
            if ($slot === false) { $full = true; break; }
            $given[] = $types[$t] ?? (string) $t;
        }
        if ($given) {
            sf_admin_audit($db, $player, 'sets.give', $pid, ['set' => $key, 'pieces' => $given]);
            $adminMsg = 'Given to ' . $target['name'] . ': ' . implode(', ', $given) . '.';
        }
        if ($full) {
            $adminErr = 'The backpack is full' . ($given ? ' — the rest was not given.' : '.')
                . ' Free a bag or fortress-chest slot and try again.';
        }
    }
}

$e = static fn($v): string => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
$worn = $target ? sf_sets_count(sf_sets_worn_rows($db, (int) $target['ID'])) : [];
?>
<h2 style="text-align:left">Legendary sets</h2>
<p class="hint">Bonus values are in <a href="?s=admin&amp;p=gamesettings">Game Settings → Legendary sets</a>.
  A given piece is a legendary item at the player's level and goes into the first free bag slot.
  The player sees it after the next game refresh.</p>
<?php if ($adminMsg !== ''): ?><div class="msg ok"><?= $e($adminMsg) ?></div><?php endif; ?>
<?php if ($adminErr !== ''): ?><div class="msg err"><?= $e($adminErr) ?></div><?php endif; ?>

<div class="panel">
  <form method="get" class="adm-form" style="max-width:520px">
    <input type="hidden" name="s" value="admin"><input type="hidden" name="p" value="sets">
    <?php if (!empty($_GET['sf_world'])): ?><input type="hidden" name="sf_world" value="<?= (int) $_GET['sf_world'] ?>"><?php endif; ?>
    <div><label>Player name or ID</label><input type="text" name="q" value="<?= $e($find) ?>" required></div>
    <div><button type="submit">Open</button></div>
  </form>
</div>

<?php if ($target): ?>
  <?php foreach ($defs as $key => $set):
      $count = (int) ($worn[$key]['count'] ?? 0);
      $b = sf_sets_tier_bonus($key, $count);
      $wrongClass = (int) $target['class'] !== (int) $set['class']; ?>
  <div class="panel">
    <h2 style="text-align:left"><?= $e($set['icon'] . ' ' . $set['name']) ?>
      <span class="hint">— <?= $e($target['name']) ?> (level <?= (int) $target['lvl'] ?>) wears <?= $count ?>/<?= count($set['pieces']) ?>,
      bonus +<?= $e($b['stats']) ?>% attributes, +<?= $e($b['damage']) ?>% damage</span></h2>
    <?php if ($wrongClass): ?>
      <div class="msg err">This set is for warriors. This player's class cannot wear the weapon, shield and armor pieces.</div>
    <?php endif; ?>
    <div class="btnrow" style="display:flex;flex-wrap:wrap;gap:8px">
      <?php foreach ($set['pieces'] as $t => $pic): ?>
        <form method="post" style="display:inline">
          <input type="hidden" name="t" value="<?= $e($csrf) ?>"><input type="hidden" name="q" value="<?= (int) $target['ID'] ?>">
          <input type="hidden" name="set" value="<?= $e($key) ?>"><input type="hidden" name="type" value="<?= (int) $t ?>">
          <button type="submit" class="ghost" name="act" value="give_piece">Give <?= $e($types[$t] ?? $t) ?></button>
        </form>
      <?php endforeach; ?>
      <form method="post" style="display:inline">
        <input type="hidden" name="t" value="<?= $e($csrf) ?>"><input type="hidden" name="q" value="<?= (int) $target['ID'] ?>">
        <input type="hidden" name="set" value="<?= $e($key) ?>">
        <button type="submit" name="act" value="give_all" onclick="return confirm('Give every missing piece?')">Give missing pieces</button>
      </form>
    </div>
  </div>
  <?php endforeach; ?>
<?php endif; ?>
