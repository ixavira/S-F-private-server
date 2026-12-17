<?php
/**
 * sf/worldboss.php — WORLD RAID BOSS (2026-12)
 *
 * One giant boss for the whole server. Every player attacks it from
 * Menu → World Boss once per cooldown (extra attacks cost mushrooms). The
 * damage comes from the player's real attributes and weapon — including every
 * damage bonus of the game (Mystic, Guild Camp, sets, Territory War) — and the
 * boss's weak class takes extra damage.
 *
 * When the boss dies everybody who hit it is paid by damage rank: Dragon and
 * War Chests, a share of a gold pool (through the payouts inbox) and a bonus
 * for the killing blow. If the time runs out the boss flees (small consolation
 * prize). A new boss appears automatically. Numbers: Game Settings → World Boss.
 */

declare(strict_types=1);

require_once __DIR__ . '/economy_web.php';
require_once __DIR__ . '/item_sets.php';

if (!function_exists('sf_boss_roster')) {

function sf_boss_setting(string $k, $default) { return $GLOBALS[$k] ?? $default; }
function sf_boss_enabled(): bool { return (bool) sf_boss_setting('bossEnabled', true); }

/** The bosses of Ashkar, in rotation. key => [name, title, weak family, picture]. */
function sf_boss_roster(): array
{
    return [
        'vharak'   => ['Vharak', 'the Ashen Wyrm',            'scout',   'vharak.webp'],
        'ignaroth' => ['Ignaroth', 'Lord of the Furnace',     'mage',    'ignaroth.webp'],
        'rotking'  => ['Mossheart', 'the Rot King',           'warrior', 'rotking.webp'],
        'gulgoth'  => ['Gulgoth', 'the Bloated Horror',       'scout',   'gulgoth.webp'],
        'ironmaw'  => ['Ironmaw', 'Breaker of Walls',         'mage',    'ironmaw.webp'],
        'brood'    => ['The Brood', 'Many-Headed Mother',     'warrior', 'brood.webp'],
    ];
}

/** Class family for weaknesses. */
function sf_boss_family(int $class): string
{
    if (in_array($class, [2, 8, 9], true)) return 'mage';
    if (in_array($class, [3, 4, 7], true)) return 'scout';
    return 'warrior';
}

function sf_boss_schema(PDO $db): void
{
    static $done = false;
    if ($done) return;
    sf_ew_schema($db);
    $db->exec("CREATE TABLE IF NOT EXISTS sf_boss (
        id INT NOT NULL AUTO_INCREMENT PRIMARY KEY, bkey VARCHAR(20) NOT NULL,
        hp_max BIGINT NOT NULL, hp BIGINT NOT NULL, started INT NOT NULL, ends INT NOT NULL,
        status VARCHAR(8) NOT NULL DEFAULT 'live', finished INT NOT NULL DEFAULT 0,
        killer_id INT NOT NULL DEFAULT 0, killer_name VARCHAR(40) NOT NULL DEFAULT '', paid TINYINT NOT NULL DEFAULT 0
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $db->exec("CREATE TABLE IF NOT EXISTS sf_boss_hits (
        boss_id INT NOT NULL, player_id INT NOT NULL, player_name VARCHAR(40) NOT NULL DEFAULT '',
        damage BIGINT NOT NULL DEFAULT 0, attacks INT NOT NULL DEFAULT 0, best BIGINT NOT NULL DEFAULT 0, last_attack INT NOT NULL DEFAULT 0,
        PRIMARY KEY (boss_id, player_id), KEY k_rank (boss_id, damage)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $db->exec("CREATE TABLE IF NOT EXISTS sf_boss_feed (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY, boss_id INT NOT NULL, player_name VARCHAR(40) NOT NULL,
        damage BIGINT NOT NULL, crits INT NOT NULL DEFAULT 0, weak TINYINT NOT NULL DEFAULT 0, created INT NOT NULL,
        KEY k_boss (boss_id, id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $done = true;
}

/** Live boss (spawns the next one when none is live). */
function sf_boss_current(PDO $db): ?array
{
    sf_boss_finish_if_over($db);
    $b = $db->query("SELECT * FROM sf_boss WHERE status = 'live' ORDER BY id DESC LIMIT 1")->fetch(PDO::FETCH_ASSOC);
    if ($b) return $b;
    if (!sf_boss_enabled()) return null;
    return sf_boss_spawn($db, '', true);
}

function sf_boss_spawn(PDO $db, string $key = '', bool $automatic = false, int $overrideHp = 0): ?array
{
    return sf_ew_serial_create($db, 'boss', static function () use ($db, $key, $automatic, $overrideHp) {
        $live = $db->query("SELECT * FROM sf_boss WHERE status = 'live' ORDER BY id DESC LIMIT 1")->fetch(PDO::FETCH_ASSOC);
        if ($live) {
            if ($automatic) return $live;
            throw new RuntimeException('A boss is already alive.');
        }
        $last = $db->query('SELECT finished, bkey FROM sf_boss ORDER BY id DESC LIMIT 1')->fetch(PDO::FETCH_ASSOC);
        $gap = max(0, (int) sf_boss_setting('bossRespawnHours', 12)) * 3600;
        if ($automatic && $last && time() < (int) $last['finished'] + $gap) return null;
        $roster = sf_boss_roster();
        if (!isset($roster[$key])) {
            $prev = (string) ($last['bkey'] ?? '');
            $keys = array_keys($roster);
            $i = array_search($prev, $keys, true);
            $key = $keys[$i === false ? 0 : ($i + 1) % count($keys)];
        }
        $active = (int) $db->query('SELECT COUNT(*) FROM players WHERE poll > ' . (time() - 7 * 86400))->fetchColumn();
        $hp = $overrideHp > 0 ? $overrideHp : max(1, (int) sf_boss_setting('bossHpPerPlayer', 5000000000)) * max((int) sf_boss_setting('bossMinPlayers', 5), $active);
        $days = max(1, (int) sf_boss_setting('bossDays', 7));
        $db->prepare('INSERT INTO sf_boss (bkey, hp_max, hp, started, ends) VALUES (:k, :h, :h2, :s, :e)')
           ->execute([':k' => $key, ':h' => $hp, ':h2' => $hp, ':s' => time(), ':e' => time() + $days * 86400]);
        return $db->query('SELECT * FROM sf_boss WHERE id = LAST_INSERT_ID()')->fetch(PDO::FETCH_ASSOC);
    });
}

/** Seconds until this player may attack for free again. */
function sf_boss_cooldown_left(PDO $db, int $bossId, int $pid): int
{
    $st = $db->prepare('SELECT last_attack FROM sf_boss_hits WHERE boss_id = :b AND player_id = :p');
    $st->execute([':b' => $bossId, ':p' => $pid]);
    $last = (int) $st->fetchColumn();
    $cd = max(0, (int) sf_boss_setting('bossCooldownMinutes', 60)) * 60;
    return max(0, $last + $cd - time());
}

/**
 * Work out one attack (10 rounds) from the player's real attributes and weapon.
 * Returns ['damage','crits','hits','weak','per_hit'].
 */
function sf_boss_roll_damage(array $player, array $boss): array
{
    global $db;
    sf_sets_load_game_classes();
    $st = $db->prepare('SELECT * FROM items WHERE owner = :p');
    $st->execute([':p' => (int) $player['ID']]);
    $items = $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
    $pl = new Player($player, $items);
    $stats = $pl->getTotalStats();
    $class = (int) $player['class'];
    $main = (int) ($stats[Entity::getMainStatNameForClass($class)] ?? 10);
    $lvl = max(1, (int) $player['lvl']);
    $wMin = $wMax = 0;
    foreach ($items as $it) if ((int) $it['slot'] === 18 && ((int) $it['type'] % 65536) === 1) { $wMin = (int) $it['dmg_min']; $wMax = (int) $it['dmg_max']; }
    if ($wMax <= 0) { $wMin = $lvl; $wMax = $lvl * 2; }
    $avg = ($wMin + $wMax) / 2;
    $perHit = $avg * (1 + $main / 10);
    $critChance = min(0.5, max(0.0, ((int) ($stats['luck'] ?? 0)) * 5 / ($lvl * 2) / 100));
    $bonus = 1 + (function_exists('gm_bonus') ? (float) gm_bonus($player, 'damage') : 0.0) / 100;
    $weakFam = sf_boss_roster()[$boss['bkey']][2] ?? '';
    $weak = sf_boss_family($class) === $weakFam;
    $mult = $bonus * ($weak ? 1 + (float) sf_boss_setting('bossWeakPct', 50) / 100 : 1) * max(0.0, (float) sf_boss_setting('bossDamageMult', 1));
    $total = 0; $crits = 0; $hits = [];
    for ($i = 0; $i < 10; $i++) {
        $h = $perHit * (random_int(80, 120) / 100) * $mult;
        if (mt_rand() / mt_getrandmax() < $critChance) { $h *= 2; $crits++; }
        $h = (int) round($h);
        $hits[] = $h; $total += $h;
    }
    return ['damage' => $total, 'crits' => $crits, 'hits' => $hits, 'weak' => $weak, 'per_hit' => (int) $perHit, 'mult' => $mult];
}

/** Attack. $paid = use mushrooms to skip the cooldown. Returns ['ok','error','result','killed']. */
function sf_boss_attack(PDO $db, array $player, bool $paid): array
{
    if (!sf_boss_enabled()) return ['ok' => false, 'error' => 'The World Boss is resting.'];
    if ((int) $player['lvl'] < (int) sf_boss_setting('bossMinLevel', 10)) return ['ok' => false, 'error' => 'You can fight the boss from level ' . (int) sf_boss_setting('bossMinLevel', 10) . '.'];
    $boss = sf_boss_current($db);
    if (!$boss) return ['ok' => false, 'error' => 'No boss right now. The next one appears soon.'];
    $pid = (int) $player['ID'];
    $cdLeft = sf_boss_cooldown_left($db, (int) $boss['id'], $pid);
    $cost = max(0, (int) sf_boss_setting('bossExtraAttackMush', 5));
    if ($cdLeft > 0 && !$paid) return ['ok' => false, 'error' => 'Your next free attack is in ' . sf_ew_left(time() + $cdLeft) . '.'];
    $roll = sf_boss_roll_damage($player, $boss);

    $ac = ($cdLeft > 0 && $cost > 0 && function_exists('sf_ac_external_begin')) ? sf_ac_external_begin($db, $pid, 'webshop.boss', ['boss' => (int) $boss['id']]) : null;
    $killed = false;
    try {
        $db->beginTransaction();
        $b = $db->prepare("SELECT * FROM sf_boss WHERE id = :i AND status = 'live' FOR UPDATE");
        $b->execute([':i' => (int) $boss['id']]);
        $boss = $b->fetch(PDO::FETCH_ASSOC);
        if (!$boss || (int) $boss['ends'] <= time()) { $db->rollBack(); if ($ac) sf_ac_external_finish($db, $ac, 'skipped'); return ['ok' => false, 'error' => 'The boss is gone.']; }
        if ($cdLeft > 0 && $cost > 0 && !sf_ew_change($db, $pid, 'mush', -$cost)) {
            $db->rollBack(); if ($ac) sf_ac_external_finish($db, $ac, 'skipped');
            return ['ok' => false, 'error' => 'An extra attack costs ' . $cost . ' mushrooms.'];
        }
        $dmg = min((int) $boss['hp'], (int) $roll['damage']);
        $hpLeft = (int) $boss['hp'] - $dmg;
        $killed = $hpLeft <= 0;
        $db->prepare('UPDATE sf_boss SET hp = :h' . ($killed ? ", status = 'dead', finished = :f, killer_id = :k, killer_name = :kn" : '') . ' WHERE id = :i')
           ->execute(array_merge([':h' => max(0, $hpLeft), ':i' => (int) $boss['id']],
               $killed ? [':f' => time(), ':k' => $pid, ':kn' => mb_substr((string) $player['name'], 0, 40)] : []));
        $db->prepare('INSERT INTO sf_boss_hits (boss_id, player_id, player_name, damage, attacks, best, last_attack) VALUES (:b, :p, :n, :d, 1, :d2, :t)
                      ON DUPLICATE KEY UPDATE damage = damage + :d3, attacks = attacks + 1, best = GREATEST(best, :d4), player_name = :n2'
                      . ($cdLeft > 0 ? '' : ', last_attack = :t2'))
           ->execute(array_merge([':b' => (int) $boss['id'], ':p' => $pid, ':n' => mb_substr((string) $player['name'], 0, 40), ':n2' => mb_substr((string) $player['name'], 0, 40),
                      ':d' => $dmg, ':d2' => $dmg, ':d3' => $dmg, ':d4' => $dmg, ':t' => $cdLeft > 0 ? 0 : time()], $cdLeft > 0 ? [] : [':t2' => time()]));
        $db->prepare('INSERT INTO sf_boss_feed (boss_id, player_name, damage, crits, weak, created) VALUES (:b, :n, :d, :c, :w, :t)')
           ->execute([':b' => (int) $boss['id'], ':n' => mb_substr((string) $player['name'], 0, 40), ':d' => $dmg, ':c' => $roll['crits'], ':w' => $roll['weak'] ? 1 : 0, ':t' => time()]);
        $db->commit();
        if ($ac) sf_ac_external_finish($db, $ac, 'ok');
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        if ($ac) sf_ac_external_finish($db, $ac, 'failed');
        throw $e;
    }
    if ($killed) {
        try { sf_boss_pay($db, (int) $boss['id']); }
        catch (Throwable $e) { error_log('Boss payout deferred: ' . $e->getMessage()); }
    }
    $roll['damage'] = $dmg;
    return ['ok' => true, 'error' => '', 'result' => $roll, 'killed' => $killed, 'paid' => $cdLeft > 0];
}

/** Boss time over → it flees. */
function sf_boss_finish_if_over(PDO $db): void
{
    $st = $db->prepare("UPDATE sf_boss SET status = 'fled', finished = :t WHERE status = 'live' AND ends <= :t2");
    $st->execute([':t' => time(), ':t2' => time()]);
    // A previous request may have stopped between the killing blow and payout.
    $ids = $db->query("SELECT id FROM sf_boss WHERE status IN ('dead','fled') AND paid = 0 ORDER BY id")->fetchAll(PDO::FETCH_COLUMN);
    foreach ($ids as $id) {
        try { sf_boss_pay($db, (int) $id); }
        catch (Throwable $e) { error_log("Boss $id payout deferred: " . $e->getMessage()); }
    }
}

/** Reward tiers by damage rank: [from, to, dragon chests, war chests, label]. */
function sf_boss_tiers(): array
{
    return [
        [1, 1,   (int) sf_boss_setting('bossTop1Dragon', 3), (int) sf_boss_setting('bossTop1War', 10), 'Champion'],
        [2, 3,   (int) sf_boss_setting('bossTop3Dragon', 2), (int) sf_boss_setting('bossTop3War', 8), 'Top 3'],
        [4, 10,  (int) sf_boss_setting('bossTop10Dragon', 1), (int) sf_boss_setting('bossTop10War', 5), 'Top 10'],
        [11, PHP_INT_MAX, 0, (int) sf_boss_setting('bossJoinWar', 3), 'Everyone who fought'],
    ];
}

/** Pay everyone who hit the boss (once). */
function sf_boss_pay(PDO $db, int $bossId): void
{
    if (!function_exists('sf_chest_give')) require_once __DIR__ . '/chests.php';
    sf_chest_schema($db);
    $db->beginTransaction();
    try {
        $b = $db->prepare('SELECT * FROM sf_boss WHERE id = :i FOR UPDATE');
        $b->execute([':i' => $bossId]);
        $boss = $b->fetch(PDO::FETCH_ASSOC);
        if (!$boss || (int) $boss['paid'] === 1 || $boss['status'] === 'live') { $db->rollBack(); return; }
        $db->prepare('UPDATE sf_boss SET paid = 1 WHERE id = :i')->execute([':i' => $bossId]);
        $rows = $db->prepare('SELECT * FROM sf_boss_hits WHERE boss_id = :b ORDER BY damage DESC');
        $rows->execute([':b' => $bossId]);
        $hits = $rows->fetchAll(PDO::FETCH_ASSOC) ?: [];
        $dead = $boss['status'] === 'dead';
        $name = sf_boss_roster()[$boss['bkey']][0] ?? 'The boss';
        $total = max(1, array_sum(array_map(static fn($h) => (int) $h['damage'], $hits)));
        $pool = $dead ? max(0, (int) sf_boss_setting('bossGoldPool', 2000000000)) : 0;
        foreach ($hits as $i => $h) {
            $pid = (int) $h['player_id']; $rank = $i + 1;
            if ($dead) {
                foreach (sf_boss_tiers() as [$from, $to, $dragon, $war]) {
                    if ($rank < $from || $rank > $to) continue;
                    if ($dragon > 0) sf_chest_give($db, $pid, 'dragon', $dragon, 'boss', $bossId . ':d');
                    if ($war > 0) sf_chest_give($db, $pid, 'war', $war, 'boss', $bossId . ':w');
                    break;
                }
                if ($pid === (int) $boss['killer_id']) sf_chest_give($db, $pid, 'dragon', max(0, (int) sf_boss_setting('bossKillerDragon', 1)), 'boss', $bossId . ':k');
                $gold = (int) floor($pool * (int) $h['damage'] / $total);
                sf_ew_payout_add($db, $pid, $gold, 0, 'boss', $name . ': share of the gold pool (#' . $rank . ')');
                sf_ew_mail($db, $pid, $name . ' is dead!', "The server killed $name. You finished #$rank with " . number_format((int) $h['damage'])
                    . ' damage. Your chests are in Menu - Chests and your gold in Menu - World Boss (Collect).');
            } else {
                sf_chest_give($db, $pid, 'war', max(0, (int) sf_boss_setting('bossFledWar', 1)), 'boss', $bossId . ':f');
            }
        }
        $db->commit();
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        throw $e;
    }
    if (!function_exists('sf_bank_settle_fund') && is_file(__DIR__ . '/bank.php')) require_once __DIR__ . '/bank.php';
    if (function_exists('sf_bank_settle_fund')) sf_bank_settle_fund($db, $bossId);
}

function sf_boss_ranking(PDO $db, int $bossId, int $limit = 20): array
{
    $st = $db->prepare('SELECT * FROM sf_boss_hits WHERE boss_id = :b ORDER BY damage DESC LIMIT ' . max(1, $limit));
    $st->execute([':b' => $bossId]);
    return $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
}

function sf_boss_my_rank(PDO $db, int $bossId, int $pid): array
{
    $st = $db->prepare('SELECT damage, attacks, best FROM sf_boss_hits WHERE boss_id = :b AND player_id = :p');
    $st->execute([':b' => $bossId, ':p' => $pid]);
    $me = $st->fetch(PDO::FETCH_ASSOC);
    if (!$me) return ['rank' => 0, 'damage' => 0, 'attacks' => 0, 'best' => 0];
    $r = $db->prepare('SELECT COUNT(*) FROM sf_boss_hits WHERE boss_id = :b AND damage > :d');
    $r->execute([':b' => $bossId, ':d' => (int) $me['damage']]);
    return ['rank' => (int) $r->fetchColumn() + 1] + array_map('intval', $me);
}

function sf_boss_feed(PDO $db, int $bossId, int $limit = 15): array
{
    $st = $db->prepare('SELECT * FROM sf_boss_feed WHERE boss_id = :b ORDER BY id DESC LIMIT ' . max(1, $limit));
    $st->execute([':b' => $bossId]);
    return $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
}

}
