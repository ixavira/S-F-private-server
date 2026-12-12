<?php
/**
 * menu/sections/admin/chests.php — CHESTS admin (2026-12)
 *
 * Give chests to a player or to every member of a guild, and see what the
 * server has opened. Engine: sf/chests.php. Odds: Game Settings → Chests.
 * ⚠️ CSRF and $adminPost come from the admin shell.
 */

declare(strict_types=1);

require_once dirname(__DIR__, 3) . '/sf/chests.php';

/** @var PDO $db @var array $player @var string $csrf @var bool $adminPost
 *  @var string $adminMsg @var string $adminErr */

sf_chest_schema($db);
$types = sf_chest_types();

if ($adminPost) {
    $act   = (string) ($_POST['act'] ?? '');
    $chest = (string) ($_POST['chest'] ?? '');
    $qty   = max(0, min(100000, (int) ($_POST['qty'] ?? 0)));
    $who   = trim((string) ($_POST['who'] ?? ''));
    if (!isset($types[$chest]) || $qty <= 0 || $who === '') {
        $adminErr = 'Choose a chest, an amount and a player or guild.';
    } elseif ($act === 'give_player') {
        $q = ctype_digit($who) ? $db->prepare('SELECT ID, name FROM players WHERE ID = :v') : $db->prepare('SELECT ID, name FROM players WHERE name = :v');
        $q->execute([':v' => ctype_digit($who) ? (int) $who : $who]);
        $t = $q->fetch(PDO::FETCH_ASSOC);
        if (!$t) { $adminErr = 'No player “' . $who . '”.'; }
        else {
            sf_chest_give($db, (int) $t['ID'], $chest, $qty, 'admin', 'p' . bin2hex(random_bytes(6)));
            sf_admin_audit($db, $player, 'chests.give_player', (int) $t['ID'], ['chest' => $chest, 'qty' => $qty]);
            $adminMsg = $qty . ' × ' . $types[$chest]['name'] . ' given to ' . $t['name'] . '.';
        }
    } elseif ($act === 'give_guild') {
        $q = ctype_digit($who) ? $db->prepare('SELECT ID, name FROM guilds WHERE ID = :v') : $db->prepare('SELECT ID, name FROM guilds WHERE name = :v');
        $q->execute([':v' => ctype_digit($who) ? (int) $who : $who]);
        $g = $q->fetch(PDO::FETCH_ASSOC);
        if (!$g) { $adminErr = 'No guild “' . $who . '”.'; }
        else {
            $m = $db->prepare('SELECT ID FROM players WHERE guild = :g');
            $m->execute([':g' => (int) $g['ID']]);
            $ref = 'g' . bin2hex(random_bytes(6)); $n = 0;
            foreach (sf_ew_real_players($db, $m->fetchAll(PDO::FETCH_COLUMN)) as $pid) {
                if (sf_chest_give($db, (int) $pid, $chest, $qty, 'admin', $ref)) $n++;
            }
            sf_admin_audit($db, $player, 'chests.give_guild', (int) $g['ID'], ['chest' => $chest, 'qty' => $qty, 'members' => $n]);
            $adminMsg = $qty . ' × ' . $types[$chest]['name'] . ' given to ' . $n . ' member(s) of ' . $g['name'] . '.';
        }
    }
}

$e = static fn($v): string => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
$stats = $db->query("SELECT chest, rarity, COUNT(*) n FROM sf_chest_opens GROUP BY chest, rarity")->fetchAll(PDO::FETCH_ASSOC);
$owned = $db->query("SELECT chest, SUM(qty) q, COUNT(*) p FROM sf_chest_inv WHERE qty > 0 GROUP BY chest")->fetchAll(PDO::FETCH_ASSOC);
$wars  = (int) $db->query("SELECT COUNT(DISTINCT ref) FROM sf_chest_grants WHERE source = 'guildwar'")->fetchColumn();
$recent = $db->query("SELECT player_name, chest, label, rarity, pity, created FROM sf_chest_opens ORDER BY id DESC LIMIT 25")->fetchAll(PDO::FETCH_ASSOC);
$rar = sf_chest_rarities();
?>
<h2 style="text-align:left">Chests</h2>
<p class="hint">Guild-war winners get War Chests automatically. Odds, pity and the number per win:
  <a href="?s=admin&amp;p=gamesettings">Game Settings → Chests</a>.</p>
<?php if ($adminMsg !== ''): ?><div class="msg ok"><?= $e($adminMsg) ?></div><?php endif; ?>
<?php if ($adminErr !== ''): ?><div class="msg err"><?= $e($adminErr) ?></div><?php endif; ?>

<div class="panel">
  <h2 style="text-align:left">Give chests</h2>
  <form method="post" class="adm-form" style="max-width:640px">
    <input type="hidden" name="t" value="<?= $e($csrf) ?>">
    <div><label>Player or guild (name or ID)</label><input type="text" name="who" required></div>
    <div><label>Chest</label><select name="chest"><?php foreach ($types as $k => $t): ?><option value="<?= $e($k) ?>"><?= $e($t['name']) ?></option><?php endforeach; ?></select></div>
    <div><label>Amount</label><input type="number" name="qty" value="20" min="1" max="100000"></div>
    <div class="btnrow" style="display:flex;gap:8px;flex-wrap:wrap">
      <button type="submit" name="act" value="give_player">Give to player</button>
      <button type="submit" class="ghost" name="act" value="give_guild" onclick="return confirm('Give to every member of this guild?')">Give to every guild member</button>
    </div>
  </form>
</div>

<div class="panel">
  <h2 style="text-align:left">Overview</h2>
  <p class="hint">Guild wars that gave chests: <b><?= $wars ?></b></p>
  <table class="adm-tbl"><thead><tr><th>Chest</th><th>Unopened</th><th>Players holding</th>
    <?php foreach ($rar as $r): ?><th><?= $e($r[1]) ?> opened</th><?php endforeach; ?></tr></thead><tbody>
  <?php foreach ($types as $k => $t):
      $o = array_values(array_filter($owned, static fn($x) => $x['chest'] === $k))[0] ?? ['q' => 0, 'p' => 0]; ?>
    <tr><td><?= $e($t['name']) ?></td><td><?= number_format((int) $o['q']) ?></td><td><?= (int) $o['p'] ?></td>
      <?php foreach ($rar as $rk => $r):
          $n = 0; foreach ($stats as $s) if ($s['chest'] === $k && $s['rarity'] === $rk) $n = (int) $s['n']; ?>
        <td><?= number_format($n) ?></td>
      <?php endforeach; ?></tr>
  <?php endforeach; ?>
  </tbody></table>
</div>

<div class="panel">
  <h2 style="text-align:left">Latest openings</h2>
  <?php if (!$recent): ?><div class="empty">Nothing opened yet.</div><?php else: ?>
  <table class="adm-tbl"><thead><tr><th>Player</th><th>Chest</th><th>Reward</th><th>Rarity</th><th>When</th></tr></thead><tbody>
    <?php foreach ($recent as $r): ?>
      <tr><td><?= $e($r['player_name']) ?></td><td><?= $e($types[$r['chest']]['name'] ?? $r['chest']) ?></td>
        <td><?= $e($r['label']) ?><?= (int) $r['pity'] ? ' <span class="hint">(pity)</span>' : '' ?></td>
        <td><?= $e($rar[$r['rarity']][1] ?? $r['rarity']) ?></td><td><?= $e(date('Y-m-d H:i', (int) $r['created'])) ?></td></tr>
    <?php endforeach; ?>
  </tbody></table>
  <?php endif; ?>
</div>
