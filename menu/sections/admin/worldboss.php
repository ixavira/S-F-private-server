<?php
/**
 * menu/sections/admin/worldboss.php — WORLD BOSS admin (2026-12)
 * Summon a boss now, change its HP, end it (killed → rewards, or fled).
 * Engine: sf/worldboss.php. Numbers: Game Settings → World Boss.
 */

declare(strict_types=1);

require_once dirname(__DIR__, 3) . '/sf/worldboss.php';

/** @var PDO $db @var array $player @var string $csrf @var bool $adminPost
 *  @var string $adminMsg @var string $adminErr */

sf_boss_schema($db);
$roster = sf_boss_roster();

if ($adminPost) {
    $act = (string) ($_POST['act'] ?? '');
    try {
        $live = $db->query("SELECT * FROM sf_boss WHERE status = 'live' ORDER BY id DESC LIMIT 1")->fetch(PDO::FETCH_ASSOC);
        if ($act === 'spawn') {
            if ($live) throw new RuntimeException('A boss is already alive. End it first.');
            $b = sf_boss_spawn($db, (string) ($_POST['bkey'] ?? ''));
            $hp = sf_ew_int($_POST['hp'] ?? '');
            if ($hp > 0) $db->prepare('UPDATE sf_boss SET hp = :h, hp_max = :h2 WHERE id = :i')->execute([':h' => $hp, ':h2' => $hp, ':i' => (int) $b['id']]);
            sf_admin_audit($db, $player, 'boss.spawn', (int) $b['id'], ['key' => $b['bkey'], 'hp' => $hp]);
            $adminMsg = $roster[$b['bkey']][0] . ' has appeared.';
        } elseif ($act === 'set_hp' && $live) {
            $hp = max(1, sf_ew_int($_POST['hp'] ?? ''));
            $db->prepare('UPDATE sf_boss SET hp = LEAST(:h, hp_max) WHERE id = :i')->execute([':h' => $hp, ':i' => (int) $live['id']]);
            sf_admin_audit($db, $player, 'boss.set_hp', (int) $live['id'], ['hp' => $hp]);
            $adminMsg = 'HP changed.';
        } elseif (($act === 'kill' || $act === 'flee') && $live) {
            $db->prepare("UPDATE sf_boss SET hp = :h, status = :s, finished = :t WHERE id = :i")
               ->execute([':h' => $act === 'kill' ? 0 : (int) $live['hp'], ':s' => $act === 'kill' ? 'dead' : 'fled', ':t' => time(), ':i' => (int) $live['id']]);
            sf_boss_pay($db, (int) $live['id']);
            sf_admin_audit($db, $player, 'boss.' . $act, (int) $live['id'], []);
            $adminMsg = $act === 'kill' ? 'The boss was killed and rewards were given.' : 'The boss fled (consolation chests given).';
        }
    } catch (Throwable $e) { $adminErr = $e->getMessage(); }
}

$e = static fn($v): string => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
$live = $db->query("SELECT * FROM sf_boss WHERE status = 'live' ORDER BY id DESC LIMIT 1")->fetch(PDO::FETCH_ASSOC);
$past = $db->query("SELECT * FROM sf_boss WHERE status <> 'live' ORDER BY id DESC LIMIT 10")->fetchAll(PDO::FETCH_ASSOC);
?>
<h2 style="text-align:left">World Boss</h2>
<p class="hint">HP, cooldown, rewards: <a href="?s=admin&amp;p=gamesettings">Game Settings → World Boss</a>. A new boss appears by itself after the last one (respawn delay).</p>
<?php if ($adminMsg !== ''): ?><div class="msg ok"><?= $e($adminMsg) ?></div><?php endif; ?>
<?php if ($adminErr !== ''): ?><div class="msg err"><?= $e($adminErr) ?></div><?php endif; ?>
<div class="panel">
<?php if ($live): $b = $roster[$live['bkey']]; ?>
  <h2 style="text-align:left"><?= $e($b[0] . ' ' . $b[1]) ?> <span class="hint">#<?= (int) $live['id'] ?> · <?= number_format((int) $live['hp']) ?> / <?= number_format((int) $live['hp_max']) ?> HP · ends <?= $e(date('Y-m-d H:i', (int) $live['ends'])) ?></span></h2>
  <form method="post" class="adm-form" style="max-width:520px"><input type="hidden" name="t" value="<?= $e($csrf) ?>">
    <div><label>HP</label><input type="text" name="hp" value="<?= (int) $live['hp'] ?>"></div>
    <div class="btnrow" style="display:flex;gap:8px;flex-wrap:wrap"><button type="submit" name="act" value="set_hp">Set HP</button>
      <button type="submit" class="ghost" name="act" value="kill" onclick="return confirm('Kill the boss now and give all rewards?')">Kill now (rewards)</button>
      <button type="submit" class="ghost" name="act" value="flee" onclick="return confirm('Let the boss flee?')">Flee now</button></div>
  </form>
  <table class="adm-tbl" style="margin-top:10px"><thead><tr><th>#</th><th>Player</th><th>Damage</th><th>Attacks</th></tr></thead><tbody>
    <?php foreach (sf_boss_ranking($db, (int) $live['id'], 20) as $i => $h): ?><tr><td><?= $i + 1 ?></td><td><?= $e($h['player_name']) ?></td><td><?= number_format((int) $h['damage']) ?></td><td><?= (int) $h['attacks'] ?></td></tr><?php endforeach; ?>
  </tbody></table>
<?php else: ?>
  <h2 style="text-align:left">Summon a boss</h2>
  <form method="post" class="adm-form" style="max-width:520px"><input type="hidden" name="t" value="<?= $e($csrf) ?>">
    <div><label>Boss</label><select name="bkey"><?php foreach ($roster as $k => $b): ?><option value="<?= $e($k) ?>"><?= $e($b[0] . ' ' . $b[1]) ?></option><?php endforeach; ?></select></div>
    <div><label>HP (empty = from Game Settings)</label><input type="text" name="hp"></div>
    <div><button type="submit" name="act" value="spawn">Summon now</button></div>
  </form>
<?php endif; ?>
</div>
<div class="panel"><h2 style="text-align:left">Past bosses</h2>
  <?php if (!$past): ?><div class="empty">None yet.</div><?php else: ?>
  <table class="adm-tbl"><thead><tr><th>#</th><th>Boss</th><th>Result</th><th>Killer</th><th>Ended</th></tr></thead><tbody>
    <?php foreach ($past as $p): ?><tr><td><?= (int) $p['id'] ?></td><td><?= $e($roster[$p['bkey']][0] ?? $p['bkey']) ?></td><td><?= $e($p['status']) ?></td><td><?= $e($p['killer_name']) ?></td><td><?= $e(date('Y-m-d H:i', (int) $p['finished'])) ?></td></tr><?php endforeach; ?>
  </tbody></table><?php endif; ?>
</div>
