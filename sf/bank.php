<?php
/**
 * sf/bank.php — THE BANK OF ASHKAR (2026-12)
 *
 *  · Fixed deposits: lock gold for 3 / 7 / 14 days for interest. Big amounts
 *    earn less on the part above the tier cap, so the rich cannot grow without
 *    limit. Breaking a deposit early costs a fee and the interest.
 *  · Loans: borrow gold against an item (epic / legendary / set piece). The bank
 *    keeps the item until the loan is repaid; an unpaid loan forfeits the item,
 *    which goes to the Auction House.
 *  · Guild bonds: a guild leader raises gold for the Guild Camp treasury; members
 *    buy the bond; at maturity the treasury repays them with interest (or the
 *    guild defaults — its credit history is public).
 *  · Boss fund: bet on the World Boss. Killed in time → profit, fled → loss.
 *
 * Money the bank owes a player goes through the payouts inbox (Collect), so it
 * is never written into a row the game may be using at that moment.
 * Numbers: Game Settings → Bank.
 */

declare(strict_types=1);

require_once __DIR__ . '/economy_web.php';
require_once __DIR__ . '/item_sets.php';

if (!function_exists('sf_bank_schema')) {

function sf_bank_setting(string $k, $default) { return $GLOBALS[$k] ?? $default; }
function sf_bank_enabled(): bool { return (bool) sf_bank_setting('bankEnabled', true); }

function sf_bank_schema(PDO $db): void
{
    static $done = false;
    if ($done) return;
    sf_ew_schema($db);
    $db->exec("CREATE TABLE IF NOT EXISTS sf_bank_deposits (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY, player_id INT NOT NULL,
        amount BIGINT NOT NULL, interest BIGINT NOT NULL, days INT NOT NULL, created INT NOT NULL, matures INT NOT NULL,
        status VARCHAR(8) NOT NULL DEFAULT 'active', closed INT NOT NULL DEFAULT 0, KEY k_player (player_id, status)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $db->exec("CREATE TABLE IF NOT EXISTS sf_bank_loans (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY, player_id INT NOT NULL,
        principal BIGINT NOT NULL, interest BIGINT NOT NULL, created INT NOT NULL, due INT NOT NULL,
        item_json TEXT NOT NULL, item_name VARCHAR(120) NOT NULL DEFAULT '', status VARCHAR(10) NOT NULL DEFAULT 'active',
        closed INT NOT NULL DEFAULT 0, KEY k_player (player_id, status), KEY k_due (status, due)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $db->exec("CREATE TABLE IF NOT EXISTS sf_bank_bonds (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY, guild_id INT NOT NULL, issuer_id INT NOT NULL,
        target BIGINT NOT NULL, sold BIGINT NOT NULL DEFAULT 0, rate DOUBLE NOT NULL, days INT NOT NULL,
        created INT NOT NULL, sale_ends INT NOT NULL, matures INT NOT NULL DEFAULT 0,
        status VARCHAR(10) NOT NULL DEFAULT 'open', repaid BIGINT NOT NULL DEFAULT 0, KEY k_guild (guild_id, status)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $db->exec("CREATE TABLE IF NOT EXISTS sf_bank_bond_holds (
        bond_id BIGINT NOT NULL, player_id INT NOT NULL, amount BIGINT NOT NULL DEFAULT 0,
        PRIMARY KEY (bond_id, player_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $db->exec("CREATE TABLE IF NOT EXISTS sf_bank_fund (
        boss_id INT NOT NULL, player_id INT NOT NULL, amount BIGINT NOT NULL DEFAULT 0, result VARCHAR(8) NOT NULL DEFAULT '',
        paid BIGINT NOT NULL DEFAULT 0, PRIMARY KEY (boss_id, player_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $done = true;
}

/* ─────────────────────────────── Deposits ─────────────────────────────── */

/** Term in days => interest % for the whole term. */
function sf_bank_terms(): array
{
    return [
        3  => (float) sf_bank_setting('bankRate3', 2),
        7  => (float) sf_bank_setting('bankRate7', 6),
        14 => (float) sf_bank_setting('bankRate14', 15),
    ];
}

/** Interest: full rate up to the tier cap, a reduced rate above it. */
function sf_bank_interest(int $amount, float $rate): int
{
    $cap = max(1, (int) sf_bank_setting('bankTierCap', 100000000));
    $high = max(0.0, (float) sf_bank_setting('bankTierHighPct', 40)) / 100;
    $low = min($amount, $cap);
    $rest = max(0, $amount - $cap);
    return (int) floor($low * $rate / 100 + $rest * $rate / 100 * $high);
}

function sf_bank_deposit(PDO $db, array $player, int $amount, int $days): string
{
    if (!sf_bank_enabled()) return 'The bank is closed right now.';
    $pid = (int) $player['ID'];
    $terms = sf_bank_terms();
    if (!isset($terms[$days])) return 'Choose a term.';
    $min = max(1, (int) sf_bank_setting('bankMinDeposit', 1000000));
    if ($amount < $min) return 'The smallest deposit is ' . number_format($min) . ' gold.';
    $max = max($min, (int) sf_bank_setting('bankMaxDeposit', 50000000000));
    if ($amount > $max) return 'The largest deposit is ' . number_format($max) . ' gold.';
    $n = $db->prepare("SELECT COUNT(*) FROM sf_bank_deposits WHERE player_id = :p AND status = 'active'");
    $n->execute([':p' => $pid]);
    if ((int) $n->fetchColumn() >= max(1, (int) sf_bank_setting('bankMaxDeposits', 3))) return 'You already have the most deposits allowed.';
    $interest = sf_bank_interest($amount, $terms[$days]);
    $db->beginTransaction();
    try {
        if (!sf_ew_change($db, $pid, 'gold', -$amount)) { $db->rollBack(); return 'You do not have that much gold.'; }
        $db->prepare('INSERT INTO sf_bank_deposits (player_id, amount, interest, days, created, matures) VALUES (:p, :a, :i, :d, :c, :m)')
           ->execute([':p' => $pid, ':a' => $amount, ':i' => $interest, ':d' => $days, ':c' => time(), ':m' => time() + $days * 86400]);
        $db->commit();
    } catch (Throwable $e) { if ($db->inTransaction()) $db->rollBack(); throw $e; }
    return '';
}

/** Claim a matured deposit, or break it early. Returns [error, paid]. */
function sf_bank_withdraw(PDO $db, array $player, int $id): array
{
    $pid = (int) $player['ID'];
    $db->beginTransaction();
    try {
        $st = $db->prepare("SELECT * FROM sf_bank_deposits WHERE id = :i AND player_id = :p AND status = 'active' FOR UPDATE");
        $st->execute([':i' => $id, ':p' => $pid]);
        $d = $st->fetch(PDO::FETCH_ASSOC);
        if (!$d) { $db->rollBack(); return ['That deposit is not open.', 0]; }
        $matured = (int) $d['matures'] <= time();
        $pay = $matured ? (int) $d['amount'] + (int) $d['interest']
                        : (int) $d['amount'] - (int) floor((int) $d['amount'] * max(0.0, (float) sf_bank_setting('bankEarlyFeePct', 2)) / 100);
        sf_ew_change($db, $pid, 'gold', $pay);
        $db->prepare('UPDATE sf_bank_deposits SET status = :s, closed = :t WHERE id = :i')->execute([':s' => $matured ? 'claimed' : 'broken', ':t' => time(), ':i' => $id]);
        $db->commit();
        return ['', $pay];
    } catch (Throwable $e) { if ($db->inTransaction()) $db->rollBack(); throw $e; }
}

function sf_bank_my_deposits(PDO $db, int $pid): array
{
    $st = $db->prepare("SELECT * FROM sf_bank_deposits WHERE player_id = :p ORDER BY status = 'active' DESC, id DESC LIMIT 20");
    $st->execute([':p' => $pid]);
    return $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
}

/* ─────────────────────────────── Loans ─────────────────────────────── */

/** How much the bank lends against an item (0 = not accepted). */
function sf_bank_appraise(array $row, int $lvl): int
{
    $v = sf_ew_item_view($row);
    if ($v['type'] < 1 || $v['type'] > 10) return 0;
    $f = ['epic' => (float) sf_bank_setting('bankLoanEpic', 4), 'legendary' => (float) sf_bank_setting('bankLoanLegendary', 12),
          'set' => (float) sf_bank_setting('bankLoanSet', 30)][$v['rarity']] ?? 0.0;
    if ($f <= 0) return 0;
    /* The value of one tavern-quest gold unit at this level (middle of the game's
       random range, capped like the quest), so the price is stable. */
    $lv = max(1, $lvl);
    $mid = (int) floor((($lv * $lv * ($lv * 3 + 7) + $lv * $lv * ($lv * 2 + 7)) / 2 / 9) / 100);
    $cap = (int)($GLOBALS['economyGoldUnitCap'] ?? 2500000);
    $unit = max(1, min($mid, $cap));
    return (int) floor($unit * $f);
}

function sf_bank_my_loan(PDO $db, int $pid): ?array
{
    $st = $db->prepare("SELECT * FROM sf_bank_loans WHERE player_id = :p AND status = 'active' LIMIT 1");
    $st->execute([':p' => $pid]);
    return $st->fetch(PDO::FETCH_ASSOC) ?: null;
}

function sf_bank_take_loan(PDO $db, array $player, int $itemId): string
{
    if (!sf_bank_enabled()) return 'The bank is closed right now.';
    $pid = (int) $player['ID'];
    sf_bank_default_overdue($db);
    if (sf_bank_my_loan($db, $pid)) return 'You already have a loan. Repay it first.';
    $st = $db->prepare('SELECT * FROM items WHERE ID = :i AND owner = :p AND ((slot >= 0 AND slot < 5) OR (slot >= 100 AND slot < 1000))');
    $st->execute([':i' => $itemId, ':p' => $pid]);
    $row = $st->fetch(PDO::FETCH_ASSOC);
    if (!$row) return 'That item is not in your backpack.';
    $amount = sf_bank_appraise($row, (int) $player['lvl']);
    if ($amount <= 0) return 'The bank only accepts epic, legendary and set items.';
    $rate = max(0.0, (float) sf_bank_setting('bankLoanRate', 10));
    $days = max(1, (int) sf_bank_setting('bankLoanDays', 7));
    $keep = [];
    foreach (sf_ew_item_cols() as $c) $keep[$c] = (int) $row[$c];
    $name = sf_ew_item_view($row)['name'];
    $db->beginTransaction();
    try {
        $del = $db->prepare('DELETE FROM items WHERE ID = :i AND owner = :p');
        $del->execute([':i' => $itemId, ':p' => $pid]);
        if ($del->rowCount() !== 1) { $db->rollBack(); return 'That item is not in your backpack.'; }
        sf_ew_change($db, $pid, 'gold', $amount);
        $db->prepare('INSERT INTO sf_bank_loans (player_id, principal, interest, created, due, item_json, item_name) VALUES (:p, :a, :i, :c, :d, :j, :n)')
           ->execute([':p' => $pid, ':a' => $amount, ':i' => (int) floor($amount * $rate / 100), ':c' => time(), ':d' => time() + $days * 86400,
                      ':j' => json_encode($keep), ':n' => mb_substr($name, 0, 120)]);
        $db->commit();
    } catch (Throwable $e) { if ($db->inTransaction()) $db->rollBack(); throw $e; }
    return '';
}

function sf_bank_repay(PDO $db, array $player): array
{
    $pid = (int) $player['ID'];
    sf_bank_default_overdue($db);
    $db->beginTransaction();
    try {
        $st = $db->prepare("SELECT * FROM sf_bank_loans WHERE player_id = :p AND status = 'active' FOR UPDATE");
        $st->execute([':p' => $pid]);
        $l = $st->fetch(PDO::FETCH_ASSOC);
        if (!$l) { $db->rollBack(); return ['You have no open loan.', '']; }
        if ((int)$l['due'] <= time()) { $db->rollBack(); return ['This loan is overdue.', '']; }
        $due = (int) $l['principal'] + (int) $l['interest'];
        if (!sf_ew_change($db, $pid, 'gold', -$due)) { $db->rollBack(); return ['You need ' . number_format($due) . ' gold to repay.', '']; }
        $where = sf_ew_give_item($db, $pid, (array) json_decode((string) $l['item_json'], true), 'bank', 'Loan repaid: ' . $l['item_name']);
        $db->prepare("UPDATE sf_bank_loans SET status = 'repaid', closed = :t WHERE id = :i")->execute([':t' => time(), ':i' => (int) $l['id']]);
        $db->commit();
        return ['', $where];
    } catch (Throwable $e) { if ($db->inTransaction()) $db->rollBack(); throw $e; }
}

/** Overdue loans: the item is forfeited and goes to the Auction House. */
function sf_bank_default_overdue(PDO $db): void
{
    $ids = $db->query("SELECT id FROM sf_bank_loans WHERE status = 'active' AND due <= " . time())->fetchAll(PDO::FETCH_COLUMN);
    if (!$ids) return;
    require_once __DIR__ . '/auction.php';
    sf_auc_schema($db);
    foreach ($ids as $id) {
        $db->beginTransaction();
        try {
            $st = $db->prepare("SELECT * FROM sf_bank_loans WHERE id = ? AND status = 'active' AND due <= ? FOR UPDATE");
            $st->execute([$id, time()]);
            $l = $st->fetch(PDO::FETCH_ASSOC);
            if (!$l) { $db->rollBack(); continue; }
            $item = json_decode($l['item_json'], true, 512, JSON_THROW_ON_ERROR);
            if (empty($item['type'])) throw new RuntimeException('Invalid collateral');
            $lot = sf_auc_create_lot($db, 'english', $item, null,
                max(1, (int) floor((int) $l['principal'] * 0.5)), 24, 'Forfeited at the bank');
            if (!$lot) throw new RuntimeException('Listing failed');
            $db->prepare("UPDATE sf_bank_loans SET status = 'defaulted', closed = ? WHERE id = ?")->execute([time(), $id]);
            $db->commit();
        } catch (Throwable $e) {
            if ($db->inTransaction()) $db->rollBack();
            error_log('Bank listing failed for loan ' . (int)$id . ' - ' . $e->getMessage());
            continue;
        }
        sf_ew_mail($db, (int) $l['player_id'], 'Bank: loan not repaid', 'Your loan was not repaid in time. The bank listed ' . $l['item_name'] . ' at the Auction House.');
    }
}

/* ─────────────────────────────── Guild bonds ─────────────────────────────── */

function sf_bank_bond_settle(PDO $db): void
{
    require_once __DIR__ . '/guild_camp.php';
    sf_camp_schema($db); // Complete DDL before any settlement transaction.
    $now = time();
    /* Sale over → raised gold goes to the guild treasury (or the bond is cancelled). */
    foreach ($db->query("SELECT * FROM sf_bank_bonds WHERE status = 'open' AND (sale_ends <= $now OR sold >= target)")->fetchAll(PDO::FETCH_ASSOC) as $b) {
        $db->beginTransaction();
        try {
            $up = $db->prepare("UPDATE sf_bank_bonds SET status = :s, matures = :m WHERE id = :i AND status = 'open'");
            $locked = $db->prepare("SELECT sold FROM sf_bank_bonds WHERE id = ? AND status = 'open' FOR UPDATE");
            $locked->execute([$b['id']]);
            $sold = (int) $locked->fetchColumn();
            $up->execute([':s' => $sold > 0 ? 'active' : 'cancelled', ':m' => $now + (int) $b['days'] * 86400, ':i' => (int) $b['id']]);
            if ($up->rowCount() === 1 && $sold > 0) {
                $db->prepare('INSERT INTO guild_camp_treasury (guild_id, gold) VALUES (:g, :a) ON DUPLICATE KEY UPDATE gold = gold + :a2')
                   ->execute([':g' => (int) $b['guild_id'], ':a' => $sold, ':a2' => $sold]);
                sf_ew_mail_guild($db, (int) $b['guild_id'], 'Guild bond raised ' . number_format($sold) . ' gold',
                    'The guild bond sold ' . number_format($sold) . ' gold. It is now in the Guild Camp treasury. It must be repaid with '
                    . $b['rate'] . '% interest in ' . (int) $b['days'] . ' days from the treasury.');
            }
            $db->commit();
        } catch (Throwable $e) { if ($db->inTransaction()) $db->rollBack(); throw $e; }
    }
    /* Maturity → repay holders from the treasury (or default, paying what there is). */
    foreach ($db->query("SELECT * FROM sf_bank_bonds WHERE status = 'active' AND matures <= $now")->fetchAll(PDO::FETCH_ASSOC) as $b) {
        $db->beginTransaction();
        try {
            $lk = $db->prepare("UPDATE sf_bank_bonds SET status = 'paying' WHERE id = :i AND status = 'active'");
            $lk->execute([':i' => (int) $b['id']]);
            if ($lk->rowCount() !== 1) { $db->rollBack(); continue; }
            $owed = (int) floor((int) $b['sold'] * (1 + (float) $b['rate'] / 100));
            $t = $db->prepare('SELECT gold FROM guild_camp_treasury WHERE guild_id = :g FOR UPDATE');
            $t->execute([':g' => (int) $b['guild_id']]);
            $have = (int) $t->fetchColumn();
            $pay = min($owed, $have);
            $db->prepare('UPDATE guild_camp_treasury SET gold = gold - :a WHERE guild_id = :g')->execute([':a' => $pay, ':g' => (int) $b['guild_id']]);
            $h = $db->prepare('SELECT player_id, amount FROM sf_bank_bond_holds WHERE bond_id = :i');
            $h->execute([':i' => (int) $b['id']]);
            $holds = $h->fetchAll(PDO::FETCH_ASSOC);
            $ratio = $owed > 0 ? $pay / $owed : 0;
            foreach ($holds as $x) {
                $get = (int) floor((int) $x['amount'] * (1 + (float) $b['rate'] / 100) * $ratio);
                sf_ew_payout_add($db, (int) $x['player_id'], $get, 0, 'bond', 'Guild bond #' . $b['id'] . ($ratio < 1 ? ' (partly repaid)' : ' repaid with interest'));
            }
            $db->prepare('UPDATE sf_bank_bonds SET status = :s, repaid = :r WHERE id = :i')
               ->execute([':s' => $ratio >= 1 ? 'repaid' : 'defaulted', ':r' => $pay, ':i' => (int) $b['id']]);
            if ($ratio < 1) sf_ew_mail_guild($db, (int) $b['guild_id'], 'Guild bond DEFAULTED', 'The treasury could not repay bond #' . $b['id'] . ' in full. Holders got ' . round($ratio * 100) . '% of what they were owed. This stays in the guild\'s credit history.');
            $db->commit();
        } catch (Throwable $e) { if ($db->inTransaction()) $db->rollBack(); throw $e; }
    }
}

function sf_bank_issue_bond(PDO $db, array $player, int $target, float $rate, int $days): string
{
    if (!sf_bank_enabled()) return 'The bank is closed right now.';
    if (!sf_ew_is_leader($player)) return 'Only a guild leader can issue a guild bond.';
    $gid = (int) $player['guild'];
    $q = $db->prepare("SELECT COUNT(*) FROM sf_bank_bonds WHERE guild_id = :g AND status IN ('open','active')");
    $q->execute([':g' => $gid]);
    if ((int) $q->fetchColumn() > 0) return 'Your guild already has an open bond.';
    $min = max(1, (int) sf_bank_setting('bankBondMin', 10000000));
    $max = max($min, (int) sf_bank_setting('bankBondMax', 20000000000));
    if ($target < $min || $target > $max) return 'A bond raises between ' . number_format($min) . ' and ' . number_format($max) . ' gold.';
    if ($rate < 1 || $rate > (float) sf_bank_setting('bankBondMaxRate', 30)) return 'Interest must be between 1% and ' . (float) sf_bank_setting('bankBondMaxRate', 30) . '%.';
    if (!in_array($days, [7, 14, 28], true)) return 'Choose a term.';
    $db->prepare('INSERT INTO sf_bank_bonds (guild_id, issuer_id, target, rate, days, created, sale_ends) VALUES (:g, :p, :t, :r, :d, :c, :e)')
       ->execute([':g' => $gid, ':p' => (int) $player['ID'], ':t' => $target, ':r' => $rate, ':d' => $days, ':c' => time(),
                  ':e' => time() + max(1, (int) sf_bank_setting('bankBondSaleHours', 48)) * 3600]);
    sf_ew_mail_guild($db, $gid, 'New guild bond', $player['name'] . ' issued a guild bond: ' . number_format($target) . ' gold at ' . $rate . '% for ' . $days . ' days. Buy it in Menu - Bank.');
    return '';
}

function sf_bank_buy_bond(PDO $db, array $player, int $bondId, int $amount): string
{
    $pid = (int) $player['ID'];
    if ($amount < 1) return 'Enter an amount.';
    $db->beginTransaction();
    try {
        $st = $db->prepare("SELECT * FROM sf_bank_bonds WHERE id = :i AND status = 'open' AND sale_ends > :t FOR UPDATE");
        $st->execute([':i' => $bondId, ':t' => time()]);
        $b = $st->fetch(PDO::FETCH_ASSOC);
        if (!$b) { $db->rollBack(); return 'This bond is not for sale any more.'; }
        if ((int) $b['guild_id'] !== (int) $player['guild']) { $db->rollBack(); return 'Only members of that guild can buy its bond.'; }
        $amount = min($amount, (int) $b['target'] - (int) $b['sold']);
        if ($amount < 1) { $db->rollBack(); return 'This bond is sold out.'; }
        if (!sf_ew_change($db, $pid, 'gold', -$amount)) { $db->rollBack(); return 'You do not have that much gold.'; }
        $db->prepare('UPDATE sf_bank_bonds SET sold = sold + :a WHERE id = :i')->execute([':a' => $amount, ':i' => $bondId]);
        $db->prepare('INSERT INTO sf_bank_bond_holds (bond_id, player_id, amount) VALUES (:b, :p, :a) ON DUPLICATE KEY UPDATE amount = amount + :a2')
           ->execute([':b' => $bondId, ':p' => $pid, ':a' => $amount, ':a2' => $amount]);
        $db->commit();
    } catch (Throwable $e) { if ($db->inTransaction()) $db->rollBack(); throw $e; }
    return '';
}

/** Credit history of a guild: [repaid, defaulted]. */
function sf_bank_credit(PDO $db, int $gid): array
{
    $st = $db->prepare("SELECT SUM(status = 'repaid'), SUM(status = 'defaulted') FROM sf_bank_bonds WHERE guild_id = :g");
    $st->execute([':g' => $gid]);
    $r = $st->fetch(PDO::FETCH_NUM) ?: [0, 0];
    return [(int) $r[0], (int) $r[1]];
}

/* ─────────────────────────────── Boss fund ─────────────────────────────── */

function sf_bank_fund_invest(PDO $db, array $player, int $amount): string
{
    if (!sf_bank_enabled()) return 'The bank is closed right now.';
    if (!function_exists('sf_boss_current')) require_once __DIR__ . '/worldboss.php';
    sf_boss_schema($db);
    $boss = sf_boss_current($db);
    if (!$boss) return 'There is no boss to invest in right now.';
    $minHp = max(0.0, (float) sf_bank_setting('bankFundMinHpPct', 50));
    if ((int) $boss['hp'] * 100 < $minHp * (int) $boss['hp_max']) return 'The fund closes when the boss falls below ' . $minHp . '% HP.';
    $pid = (int) $player['ID'];
    $max = max(1, (int) sf_bank_setting('bankFundMax', 500000000));
    if ($amount < 1) return 'Enter an amount.';
    $db->beginTransaction();
    try {
        $current = $db->prepare("SELECT hp, hp_max, ends FROM sf_boss WHERE id = ? AND status = 'live' FOR UPDATE");
        $current->execute([$boss['id']]);
        $live = $current->fetch(PDO::FETCH_ASSOC);
        if (!$live || $live['ends'] <= time() || $live['hp'] * 100 < $minHp * $live['hp_max']) {
            $db->rollBack();
            return 'The fund is closed.';
        }
        $q = $db->prepare('SELECT amount FROM sf_bank_fund WHERE boss_id = ? AND player_id = ? FOR UPDATE');
        $q->execute([$boss['id'], $pid]);
        if ($amount > $max - (int) $q->fetchColumn()) {
            $db->rollBack();
            return 'You can invest at most ' . number_format($max) . ' gold per boss.';
        }
        if (!sf_ew_change($db, $pid, 'gold', -$amount)) { $db->rollBack(); return 'You do not have that much gold.'; }
        $db->prepare('INSERT INTO sf_bank_fund (boss_id, player_id, amount) VALUES (:b, :p, :a) ON DUPLICATE KEY UPDATE amount = amount + :a2')
           ->execute([':b' => (int) $boss['id'], ':p' => $pid, ':a' => $amount, ':a2' => $amount]);
        $db->commit();
    } catch (Throwable $e) { if ($db->inTransaction()) $db->rollBack(); throw $e; }
    return '';
}

/** Called when a boss dies or flees: pay the fund. */
function sf_bank_settle_fund(PDO $db, int $bossId): void
{
    sf_bank_schema($db);
    $st = $db->prepare('SELECT status FROM sf_boss WHERE id = :i');
    $st->execute([':i' => $bossId]);
    $status = (string) $st->fetchColumn();
    if ($status !== 'dead' && $status !== 'fled') return;
    $win = (float) sf_bank_setting('bankFundWinPct', 30);
    $lose = (float) sf_bank_setting('bankFundLosePct', 20);
    $db->beginTransaction();
    try {
        $rows = $db->prepare("SELECT player_id, amount FROM sf_bank_fund WHERE boss_id = ? AND result = '' FOR UPDATE");
        $rows->execute([$bossId]);
        $up = $db->prepare("UPDATE sf_bank_fund SET result = ?, paid = ? WHERE boss_id = ? AND player_id = ? AND result = ''");
        foreach ($rows->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $pay = (int) floor($r['amount'] * (1 + ($status === 'dead' ? $win : -$lose) / 100));
            $up->execute([$status === 'dead' ? 'won' : 'lost', $pay, $bossId, $r['player_id']]);
            if ($up->rowCount() !== 1) throw new RuntimeException('Fund changed during settlement.');
            sf_ew_payout_add($db, (int) $r['player_id'], $pay, 0, 'fund',
                'Boss fund: the boss ' . ($status === 'dead' ? 'died (+' . $win . '%)' : 'fled (−' . $lose . '%)'));
        }
        $db->commit();
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        throw $e;
    }
}

/** Run every lazy bank job (called on page loads). */
function sf_bank_tick(PDO $db): void
{
    sf_bank_default_overdue($db);
    sf_bank_bond_settle($db);
    sf_bank_retry_funds($db);
}

function sf_bank_retry_funds(PDO $db): void
{
    if (!$db->query("SHOW TABLES LIKE 'sf_boss'")->fetchColumn()) return;
    $ended = $db->query("SELECT DISTINCT f.boss_id FROM sf_bank_fund f JOIN sf_boss b ON b.id = f.boss_id
                         WHERE f.result = '' AND b.status IN ('dead','fled')");
    foreach ($ended->fetchAll(PDO::FETCH_COLUMN) as $bid) {
        sf_bank_settle_fund($db, (int) $bid);
    }
}

}
