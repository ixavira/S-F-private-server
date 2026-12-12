<?php
/**
 * shop/pages/bank.php — THE BANK OF ASHKAR (2026-12)
 * Tabs: Deposits · Loans · Guild bonds · Boss fund. Engine: sf/bank.php.
 * POST runs inside the shop's per-player lock and needs the page's form token.
 */

declare(strict_types=1);

if (!isset($index) || !$index) exit;

require_once __DIR__ . '/../../sf/bank.php';
require_once __DIR__ . '/../../sf/worldboss.php';

/** @var PDO $db @var array $player */

sf_bank_schema($db);
sf_boss_schema($db);
try { sf_bank_tick($db); } catch (Throwable $e) { error_log('bank tick: ' . $e->getMessage()); }

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' && isset($_POST['bk_act'])) {
    $act = (string) $_POST['bk_act'];
    $err = ''; $ok = '';
    try {
        if (!sf_ew_csrf_ok('bank')) $err = 'The page was out of date. Please try again.';
        elseif ($act === 'deposit') {
            $err = sf_bank_deposit($db, $player, sf_ew_int($_POST['amount'] ?? ''), (int) ($_POST['days'] ?? 0));
            if ($err === '') $ok = 'Deposit opened. Come back when it matures to collect it with interest.';
        } elseif ($act === 'withdraw') {
            [$err, $paid] = sf_bank_withdraw($db, $player, (int) ($_POST['id'] ?? 0));
            if ($err === '') $ok = number_format($paid) . ' gold paid to you.';
        } elseif ($act === 'loan') {
            $err = sf_bank_take_loan($db, $player, (int) ($_POST['iid'] ?? 0));
            if ($err === '') $ok = 'Loan paid out. The bank keeps your item until you repay.';
        } elseif ($act === 'repay') {
            [$err, $where] = sf_bank_repay($db, $player);
            if ($err === '') $ok = 'Loan repaid. Your item is back ' . ($where === 'storage' ? 'in Storage (backpack full).' : 'in your backpack.');
        } elseif ($act === 'issue') {
            $err = sf_bank_issue_bond($db, $player, sf_ew_int($_POST['target'] ?? ''), (float) ($_POST['rate'] ?? 0), (int) ($_POST['days'] ?? 0));
            if ($err === '') $ok = 'Bond issued. Your members can buy it now.';
        } elseif ($act === 'buybond') {
            $err = sf_bank_buy_bond($db, $player, (int) ($_POST['id'] ?? 0), sf_ew_int($_POST['amount'] ?? ''));
            if ($err === '') $ok = 'You bought part of the guild bond.';
        } elseif ($act === 'fund') {
            $err = sf_bank_fund_invest($db, $player, sf_ew_int($_POST['amount'] ?? ''));
            if ($err === '') $ok = 'Invested in the boss fund.';
        } elseif ($act === 'collect_all') {
            [$g, $m, $moved] = sf_ew_collect_all($db, (int) $player['ID']);
            $ok = 'Collected ' . number_format($g) . ' gold' . ($m ? ', ' . number_format($m) . ' mushrooms' : '') . ($moved ? ", $moved item(s)" : '') . '.';
        }
        sf_bank_tick($db);
    } catch (Throwable $e) {
        error_log('bank: ' . $e->getMessage());
        $err = 'Something went wrong. Nothing was changed.';
    }
    $msg = $err !== '' ? ['type' => 'err', 'text' => $err] : ['type' => 'ok', 'text' => $ok];
    $rq = $db->prepare('SELECT * FROM players WHERE ID = :id LIMIT 1');
    $rq->execute([':id' => (int) $player['ID']]);
    $player = $rq->fetch(PDO::FETCH_ASSOC) ?: $player;
}

if (!function_exists('sf_shop_render')) {
function sf_shop_render(array $player, array $SHOP, ?array $msg): void
{
    global $db;
    $pid = (int) $player['ID'];
    $tok = sf_ew_csrf('bank');
    $tab = in_array($_GET['tab'] ?? '', ['dep', 'loan', 'bond', 'fund'], true) ? $_GET['tab'] : 'dep';
    $gold = intdiv((int) $player['silver'], 100);
    $deps = sf_bank_my_deposits($db, $pid);
    $active = array_filter($deps, static fn($d) => $d['status'] === 'active');
    $locked = array_sum(array_map(static fn($d) => (int) $d['amount'], $active));
    $loan = sf_bank_my_loan($db, $pid);
    $url = static function (string $t): string {
        $q = ['page' => 'bank', 'tab' => $t];
        if (!empty($_GET['embed'])) $q['embed'] = 1;
        return '?' . http_build_query($q);
    };
    $hid = '<input type="hidden" name="tok" value="' . e($tok) . '">';
    ?>
<?= sf_ew_css() ?>
<?php if ($msg !== null): ?><div class="msg <?= e($msg['type']) ?>" role="status"><?= e($msg['text']) ?></div><?php endif; ?>
<?= sf_ew_inbox_bar($db, $pid, $tok, 'bk_act') ?>
  <div class="ew-head">
    <h2>🏦 Bank of Ashkar</h2>
    <div class="ew-sub">Grow your gold safely, borrow against your best items, back your guild — or bet on the World Boss.</div>
    <div class="ew-kpis">
      <div class="ew-kpi"><span>Your gold</span><b><?= e(sf_ew_short($gold)) ?></b></div>
      <div class="ew-kpi"><span>In deposits</span><b><?= e(sf_ew_short($locked)) ?></b></div>
      <div class="ew-kpi"><span>Loan</span><b><?= $loan ? e(sf_ew_short((int) $loan['principal'] + (int) $loan['interest'])) : '—' ?></b></div>
    </div>
  </div>
<?php if (!sf_bank_enabled()): ?><div class="msg err">The bank is closed right now. You can still collect what it owes you.</div><?php endif; ?>
  <nav class="ew-tabs">
    <?php foreach (['dep' => '💰 Deposits', 'loan' => '🤝 Loans', 'bond' => '📜 Guild bonds', 'fund' => '🐉 Boss fund'] as $k => $l): ?>
      <a class="<?= $tab === $k ? 'on' : '' ?>" href="<?= e($url($k)) ?>"><?= e($l) ?></a>
    <?php endforeach; ?>
  </nav>

<?php if ($tab === 'dep'): $terms = sf_bank_terms(); ?>
  <div class="ew-grid">
    <?php foreach ($terms as $d => $r):
        $ex = 100000000; ?>
      <div class="ew-card"><h4><?= $d ?>-day deposit</h4>
        <p><b style="color:var(--emerald400);font-size:22px"><?= rtrim(rtrim(number_format($r, 1), '0'), '.') ?>%</b> interest for the whole term.</p>
        <p class="ew-muted">Example: <?= e(sf_ew_short($ex)) ?> → +<?= e(sf_ew_short(sf_bank_interest($ex, $r))) ?> gold.</p>
        <form method="post"><?= $hid ?><input type="hidden" name="days" value="<?= $d ?>">
          <input type="text" inputmode="numeric" name="amount" placeholder="Gold to deposit" required>
          <button type="submit" name="bk_act" value="deposit">Deposit for <?= $d ?> days</button></form>
      </div>
    <?php endforeach; ?>
  </div>
  <p class="ew-muted" style="text-align:center;margin:10px 0 16px">Above <?= e(sf_ew_short((int) sf_bank_setting('bankTierCap', 100000000))) ?> gold the rate is <?= (int) sf_bank_setting('bankTierHighPct', 40) ?>% of the normal rate.
    Up to <?= (int) sf_bank_setting('bankMaxDeposits', 3) ?> deposits. Breaking a deposit early: no interest and a <?= rtrim(rtrim(number_format((float) sf_bank_setting('bankEarlyFeePct', 2), 1), '0'), '.') ?>% fee.</p>
  <div class="ew-box"><h3>My deposits</h3>
    <?php if (!$deps): ?><div class="ew-muted">No deposits yet.</div><?php else: ?>
    <table class="ew-tbl"><thead><tr><th>Amount</th><th class="n">Interest</th><th>Term</th><th>Status</th><th></th></tr></thead><tbody>
      <?php foreach ($deps as $d): $mat = (int) $d['matures'] <= time(); ?>
        <tr><td><?= number_format((int) $d['amount']) ?></td><td class="n">+<?= number_format((int) $d['interest']) ?></td><td><?= (int) $d['days'] ?> days</td>
          <td><?php if ($d['status'] === 'active'): ?><?= $mat ? '<span class="ew-pill ok">ready</span>' : '<span class="ew-pill">' . e(sf_ew_left((int) $d['matures'])) . ' left</span>' ?>
              <?php else: ?><span class="ew-pill <?= $d['status'] === 'claimed' ? 'ok' : 'warn' ?>"><?= e($d['status']) ?></span><?php endif; ?></td>
          <td><?php if ($d['status'] === 'active'): ?><form method="post"<?= $mat ? '' : ' onsubmit="return confirm(\'Break this deposit early? You lose the interest and pay the fee.\')"' ?>><?= $hid ?>
            <input type="hidden" name="id" value="<?= (int) $d['id'] ?>"><button type="submit" class="<?= $mat ? '' : 'ghost' ?>" name="bk_act" value="withdraw"><?= $mat ? 'Collect' : 'Break early' ?></button></form><?php endif; ?></td></tr>
      <?php endforeach; ?>
    </tbody></table><?php endif; ?>
  </div>

<?php elseif ($tab === 'loan'): ?>
  <?php if ($loan): $due = (int) $loan['principal'] + (int) $loan['interest']; $v = sf_ew_item_view((array) json_decode((string) $loan['item_json'], true)); ?>
  <div class="ew-box"><h3>Your loan</h3>
    <div class="ew-item"><?php if ($v['img']): ?><img src="..<?= e($v['img']) ?>" alt=""><?php endif; ?><div><b><?= e($v['name']) ?></b><small>held by the bank as security</small></div></div>
    <p style="margin:10px 0">Borrowed <b><?= number_format((int) $loan['principal']) ?></b> · repay <b><?= number_format($due) ?></b> gold · due in <b><?= e(sf_ew_left((int) $loan['due'])) ?></b>.
      <span class="ew-muted">If it is not repaid in time, the bank keeps the item and sells it at the Auction House.</span></p>
    <form method="post"><?= $hid ?><button type="submit" name="bk_act" value="repay">Repay <?= number_format($due) ?> gold</button></form>
  </div>
  <?php else:
      $st = $db->prepare('SELECT * FROM items WHERE owner = :p AND ((slot >= 0 AND slot < 5) OR (slot >= 100 AND slot < 1000)) ORDER BY slot');
      $st->execute([':p' => $pid]);
      $offers = [];
      foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $row) { $a = sf_bank_appraise($row, (int) $player['lvl']); if ($a > 0) $offers[] = [$row, $a]; } ?>
  <p class="ew-muted" style="text-align:center">Borrow gold against an epic, legendary or set item. Interest <?= rtrim(rtrim(number_format((float) sf_bank_setting('bankLoanRate', 10), 1), '0'), '.') ?>% · repay within <?= (int) sf_bank_setting('bankLoanDays', 7) ?> days · one loan at a time.</p>
  <?php if (!$offers): ?><div class="empty">No epic, legendary or set item in your backpack.</div><?php endif; ?>
  <div class="ew-grid">
    <?php foreach ($offers as [$row, $a]): $v = sf_ew_item_view($row); ?>
      <div class="ew-card"><div class="ew-item"><?php if ($v['img']): ?><img src="..<?= e($v['img']) ?>" alt=""><?php endif; ?><div><b><?= e($v['name']) ?></b><small><?= e(ucfirst($v['rarity'])) ?> · <?= e($v['type_name']) ?></small></div></div>
        <p>The bank lends <b style="color:var(--amber300)"><?= number_format($a) ?></b> gold.</p>
        <form method="post" onsubmit="return confirm('Give <?= e(addslashes($v['name'])) ?> to the bank as security and borrow <?= number_format($a) ?> gold?')"><?= $hid ?>
          <input type="hidden" name="iid" value="<?= (int) $row['ID'] ?>"><button type="submit" name="bk_act" value="loan">Borrow</button></form></div>
    <?php endforeach; ?>
  </div>
  <?php endif; ?>

<?php elseif ($tab === 'bond'):
    $gid = (int) ($player['guild'] ?? 0);
    $open = [];
    if ($gid > 0) { $q = $db->prepare("SELECT * FROM sf_bank_bonds WHERE guild_id = :g AND status IN ('open','active') ORDER BY id DESC"); $q->execute([':g' => $gid]); $open = $q->fetchAll(PDO::FETCH_ASSOC); }
    $mine = $db->prepare('SELECT h.amount, b.* FROM sf_bank_bond_holds h JOIN sf_bank_bonds b ON b.id = h.bond_id WHERE h.player_id = :p ORDER BY b.id DESC LIMIT 20');
    $mine->execute([':p' => $pid]);
    $holds = $mine->fetchAll(PDO::FETCH_ASSOC);
    [$okB, $badB] = $gid > 0 ? sf_bank_credit($db, $gid) : [0, 0]; ?>
  <p class="ew-muted" style="text-align:center">A guild leader raises gold for the Guild Camp treasury; members lend it and are repaid with interest from the treasury.
    <?php if ($gid > 0): ?>Your guild's record: <b style="color:var(--emerald400)"><?= $okB ?> repaid</b> · <b style="color:#fca5a5"><?= $badB ?> defaulted</b>.<?php endif; ?></p>
  <?php if ($gid <= 0): ?><div class="empty">Join a guild to use guild bonds.</div><?php endif; ?>
  <?php foreach ($open as $b): $pct = (int) $b['target'] > 0 ? 100 * (int) $b['sold'] / (int) $b['target'] : 0; ?>
    <div class="ew-box"><h3>Bond #<?= (int) $b['id'] ?> — <?= rtrim(rtrim(number_format((float) $b['rate'], 1), '0'), '.') ?>% for <?= (int) $b['days'] ?> days
      <span class="ew-pill <?= $b['status'] === 'open' ? '' : 'ok' ?>"><?= $b['status'] === 'open' ? 'on sale' : 'running' ?></span></h3>
      <div class="ew-bar"><i style="width:<?= round($pct, 1) ?>%;background:linear-gradient(90deg,#10b981,#a7f3d0)"></i></div>
      <p class="ew-muted" style="margin:6px 0"><?= number_format((int) $b['sold']) ?> / <?= number_format((int) $b['target']) ?> gold raised ·
        <?= $b['status'] === 'open' ? 'sale ends in ' . e(sf_ew_left((int) $b['sale_ends'])) : 'repaid in ' . e(sf_ew_left((int) $b['matures'])) ?></p>
      <?php if ($b['status'] === 'open'): ?><form method="post" class="ew-row" style="max-width:420px"><?= $hid ?><input type="hidden" name="id" value="<?= (int) $b['id'] ?>">
        <input type="text" inputmode="numeric" name="amount" placeholder="Gold to lend" required><button type="submit" name="bk_act" value="buybond">Buy</button></form><?php endif; ?>
    </div>
  <?php endforeach; ?>
  <?php if (sf_ew_is_leader($player) && !$open): ?>
    <div class="ew-box"><h3>Issue a guild bond (leader)</h3>
      <form method="post" class="ew-row" style="flex-wrap:wrap"><?= $hid ?>
        <input type="text" inputmode="numeric" name="target" placeholder="Gold to raise" required>
        <input type="number" name="rate" value="10" min="1" max="<?= (float) sf_bank_setting('bankBondMaxRate', 30) ?>" step="0.5" title="Interest %">
        <select name="days"><option value="7">7 days</option><option value="14" selected>14 days</option><option value="28">28 days</option></select>
        <button type="submit" name="bk_act" value="issue">Issue bond</button></form>
      <p class="ew-muted" style="margin-top:8px">Raised gold goes into the Guild Camp treasury after <?= (int) sf_bank_setting('bankBondSaleHours', 48) ?>h (or when sold out). At maturity the treasury must hold the money plus interest — otherwise the guild defaults.</p>
    </div>
  <?php endif; ?>
  <div class="ew-box"><h3>My bonds</h3>
    <?php if (!$holds): ?><div class="ew-muted">None.</div><?php else: ?>
    <table class="ew-tbl"><thead><tr><th>Bond</th><th class="n">Lent</th><th class="n">Interest</th><th>Status</th></tr></thead><tbody>
      <?php foreach ($holds as $h): ?><tr><td>#<?= (int) $h['id'] ?></td><td class="n"><?= number_format((int) $h['amount']) ?></td><td class="n"><?= e((string) $h['rate']) ?>%</td>
        <td><span class="ew-pill <?= $h['status'] === 'repaid' ? 'ok' : ($h['status'] === 'defaulted' ? 'bad' : '') ?>"><?= e($h['status']) ?></span></td></tr><?php endforeach; ?>
    </tbody></table><?php endif; ?>
  </div>

<?php else:
    $boss = sf_boss_current($db);
    $roster = sf_boss_roster(); ?>
  <div class="ew-box"><h3>🐉 Boss fund</h3>
    <p class="ew-muted">Invest gold on the World Boss. If the server kills it in time you get <b style="color:var(--emerald400)">+<?= (float) sf_bank_setting('bankFundWinPct', 30) ?>%</b>;
      if it flees you lose <b style="color:#fca5a5"><?= (float) sf_bank_setting('bankFundLosePct', 20) ?>%</b>. The fund closes when the boss falls below <?= (float) sf_bank_setting('bankFundMinHpPct', 50) ?>% HP.</p>
    <?php if (!$boss): ?><div class="empty" style="margin-top:10px">No boss right now.</div>
    <?php else:
        $pct = 100 * (int) $boss['hp'] / max(1, (int) $boss['hp_max']);
        $q = $db->prepare('SELECT amount FROM sf_bank_fund WHERE boss_id = :b AND player_id = :p'); $q->execute([':b' => (int) $boss['id'], ':p' => $pid]); $inv = (int) $q->fetchColumn();
        $tot = (int) $db->query('SELECT COALESCE(SUM(amount),0) FROM sf_bank_fund WHERE boss_id = ' . (int) $boss['id'])->fetchColumn(); ?>
      <p style="margin:10px 0"><b><?= e(($roster[$boss['bkey']][0] ?? '') . ' ' . ($roster[$boss['bkey']][1] ?? '')) ?></b> · <?= number_format($pct, 1) ?>% HP · flees in <?= e(sf_ew_left((int) $boss['ends'])) ?></p>
      <div class="ew-bar"><i style="width:<?= max(0.3, round($pct, 1)) ?>%"></i></div>
      <p class="ew-muted" style="margin:8px 0">Your investment: <b><?= number_format($inv) ?></b> · whole fund: <b><?= e(sf_ew_short($tot)) ?></b></p>
      <?php if ($pct >= (float) sf_bank_setting('bankFundMinHpPct', 50)): ?>
      <form method="post" class="ew-row" style="max-width:420px"><?= $hid ?><input type="text" inputmode="numeric" name="amount" placeholder="Gold to invest" required>
        <button type="submit" name="bk_act" value="fund">Invest</button></form>
      <?php else: ?><div class="ew-pill warn">Closed for this boss</div><?php endif; ?>
    <?php endif; ?>
  </div>
<?php endif; ?>
<script>try { if (history.replaceState && document.querySelector('.msg')) history.replaceState(null, '', location.href); } catch (e) {}</script>
<?php
}
}
