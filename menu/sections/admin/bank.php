<?php
/**
 * menu/sections/admin/bank.php — BANK admin (2026-12)
 * What the bank holds and owes: deposits, loans, guild bonds, boss fund.
 * Engine: sf/bank.php. Numbers: Game Settings → Bank.
 */

declare(strict_types=1);

require_once dirname(__DIR__, 3) . '/sf/bank.php';

/** @var PDO $db @var array $player @var string $csrf @var bool $adminPost
 *  @var string $adminMsg @var string $adminErr */

sf_bank_schema($db);
if ($adminPost && ($_POST['act'] ?? '') === 'tick') {
    try { sf_bank_tick($db); $adminMsg = 'Overdue loans and finished bonds were processed.'; } catch (Throwable $e) { $adminErr = $e->getMessage(); }
}
$e = static fn($v): string => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
$q = static fn(string $sql) => $db->query($sql)->fetchColumn();
$dep = (int) $q("SELECT COALESCE(SUM(amount),0) FROM sf_bank_deposits WHERE status='active'");
$depI = (int) $q("SELECT COALESCE(SUM(interest),0) FROM sf_bank_deposits WHERE status='active'");
$loan = (int) $q("SELECT COALESCE(SUM(principal+interest),0) FROM sf_bank_loans WHERE status='active'");
$def = (int) $q("SELECT COUNT(*) FROM sf_bank_loans WHERE status='defaulted'");
$owed = (int) $q("SELECT COALESCE(SUM(gold),0) FROM sf_payouts");
$names = static function (array $ids) use ($db): array {
    $ids = array_values(array_filter(array_unique(array_map('intval', $ids))));
    if (!$ids) return [];
    $o = []; foreach ($db->query('SELECT ID, name FROM players WHERE ID IN (' . implode(',', $ids) . ')') as $r) $o[(int) $r['ID']] = $r['name'];
    return $o;
};
$deps = $db->query("SELECT * FROM sf_bank_deposits WHERE status='active' ORDER BY amount DESC LIMIT 50")->fetchAll(PDO::FETCH_ASSOC);
$loans = $db->query("SELECT * FROM sf_bank_loans ORDER BY id DESC LIMIT 50")->fetchAll(PDO::FETCH_ASSOC);
$bonds = $db->query("SELECT b.*, g.name gname FROM sf_bank_bonds b LEFT JOIN guilds g ON g.ID = b.guild_id ORDER BY b.id DESC LIMIT 30")->fetchAll(PDO::FETCH_ASSOC);
$pn = $names(array_merge(array_column($deps, 'player_id'), array_column($loans, 'player_id')));
?>
<h2 style="text-align:left">Bank</h2>
<p class="hint">Rates and limits: <a href="?s=admin&amp;p=gamesettings">Game Settings → Bank</a>.
  In deposits: <b><?= number_format($dep) ?></b> gold (interest due <?= number_format($depI) ?>) · loans open: <b><?= number_format($loan) ?></b> · loans defaulted: <b><?= $def ?></b> · waiting to be collected (all systems): <b><?= number_format($owed) ?></b> gold.</p>
<?php if ($adminMsg !== ''): ?><div class="msg ok"><?= $e($adminMsg) ?></div><?php endif; ?>
<?php if ($adminErr !== ''): ?><div class="msg err"><?= $e($adminErr) ?></div><?php endif; ?>
<form method="post" style="margin-bottom:12px"><input type="hidden" name="t" value="<?= $e($csrf) ?>"><button type="submit" class="ghost" name="act" value="tick">Process overdue loans &amp; bonds now</button></form>
<div class="panel"><h2 style="text-align:left">Open deposits</h2>
  <?php if (!$deps): ?><div class="empty">None.</div><?php else: ?><table class="adm-tbl"><thead><tr><th>Player</th><th>Amount</th><th>Interest</th><th>Matures</th></tr></thead><tbody>
  <?php foreach ($deps as $d): ?><tr><td><?= $e($pn[(int) $d['player_id']] ?? '#' . $d['player_id']) ?></td><td><?= number_format((int) $d['amount']) ?></td><td><?= number_format((int) $d['interest']) ?></td><td><?= $e(date('Y-m-d H:i', (int) $d['matures'])) ?></td></tr><?php endforeach; ?>
  </tbody></table><?php endif; ?></div>
<div class="panel"><h2 style="text-align:left">Loans</h2>
  <?php if (!$loans): ?><div class="empty">None.</div><?php else: ?><table class="adm-tbl"><thead><tr><th>Player</th><th>Borrowed</th><th>Repay</th><th>Security</th><th>Due</th><th>Status</th></tr></thead><tbody>
  <?php foreach ($loans as $l): ?><tr><td><?= $e($pn[(int) $l['player_id']] ?? '#' . $l['player_id']) ?></td><td><?= number_format((int) $l['principal']) ?></td><td><?= number_format((int) $l['principal'] + (int) $l['interest']) ?></td><td><?= $e($l['item_name']) ?></td><td><?= $e(date('Y-m-d H:i', (int) $l['due'])) ?></td><td><?= $e($l['status']) ?></td></tr><?php endforeach; ?>
  </tbody></table><?php endif; ?></div>
<div class="panel"><h2 style="text-align:left">Guild bonds</h2>
  <?php if (!$bonds): ?><div class="empty">None.</div><?php else: ?><table class="adm-tbl"><thead><tr><th>#</th><th>Guild</th><th>Raised / target</th><th>Rate</th><th>Status</th><th>Repaid</th></tr></thead><tbody>
  <?php foreach ($bonds as $b): ?><tr><td><?= (int) $b['id'] ?></td><td><?= $e($b['gname'] ?? '#' . $b['guild_id']) ?></td><td><?= number_format((int) $b['sold']) ?> / <?= number_format((int) $b['target']) ?></td><td><?= $e((string) $b['rate']) ?>%</td><td><?= $e($b['status']) ?></td><td><?= number_format((int) $b['repaid']) ?></td></tr><?php endforeach; ?>
  </tbody></table><?php endif; ?></div>
