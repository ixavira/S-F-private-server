<?php

declare(strict_types=1);

require_once __DIR__ . '/../sf/economy_integrity.php';

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

$files = array_values(array_filter(array_slice($argv, 1), static fn(string $path): bool => is_file($path)));
if (!$files) {
    fwrite(STDERR, "Usage: php tools/economy_integrity_scan_dumps.php dump1.sql [dump2.sql ...]\n");
    exit(2);
}

/** @return list<string>|null */
function sf_ei_dump_tuple(string $line): ?array
{
    $line = trim($line);
    if ($line === '' || $line[0] !== '(') return null;
    $line = rtrim($line, ",;");
    if (strlen($line) < 2 || $line[0] !== '(' || $line[strlen($line) - 1] !== ')') return null;
    $fields = str_getcsv(substr($line, 1, -1), ',', "'", '\\');
    return is_array($fields) ? array_map('trim', $fields) : null;
}

/** @return list<string> */
function sf_ei_dump_columns(string $header): array
{
    if (!preg_match('/INSERT INTO `[^`]+` \((.+)\) VALUES$/', trim($header), $match)) return [];
    preg_match_all('/`([^`]+)`/', $match[1], $columns);
    return $columns[1] ?? [];
}

$report = [];
$maxWager = 10;

foreach ($files as $file) {
    $ledger = [];
    $inLedger = false;
    $handle = fopen($file, 'rb');
    if ($handle === false) throw new RuntimeException('Cannot open ' . $file);

    while (($line = fgets($handle)) !== false) {
        if (str_starts_with($line, 'INSERT INTO `sf_anticheat_ledger`')) {
            $inLedger = true;
            continue;
        }
        if (!$inLedger) continue;
        if (!str_starts_with(ltrim($line), '(')) {
            $inLedger = false;
            continue;
        }
        $row = sf_ei_dump_tuple($line);
        if ($row === null || count($row) < 9) continue;
        if (trim($row[4], "' ") !== 'mush') continue;
        $playerId = (int) $row[2];
        $ledger[$playerId][] = [
            'id'=>(int)$row[0],
            'act'=>trim($row[3], "' "),
            'delta_value'=>(int)$row[7],
        ];
    }
    fclose($handle);

    $candidates = [];
    foreach ($ledger as $playerId => $rows) {
        $replay = sf_ei_replay_mushroom_ledger($rows, $maxWager);
        if ($replay['offending_wins'] <= 0) continue;
        $candidates[$playerId] = $replay;
    }

    $players = [];
    $balanceReviews = [];
    $playerRows = 0;
    $inPlayers = false;
    $playerColumns = [];
    $columnIndex = [];
    $handle = fopen($file, 'rb');
    if ($handle === false) throw new RuntimeException('Cannot reopen ' . $file);
    while (($line = fgets($handle)) !== false) {
        if (str_starts_with($line, 'INSERT INTO `players`')) {
            $inPlayers = true;
            $playerColumns = sf_ei_dump_columns($line);
            $columnIndex = array_flip($playerColumns);
            continue;
        }
        if (!$inPlayers) continue;
        $trimmed = ltrim($line);
        if (!str_starts_with($trimmed, '(')) {
            $inPlayers = false;
            continue;
        }
        if (!preg_match('/^\((\d+),/', $trimmed, $idMatch)) continue;
        $row = sf_ei_dump_tuple($line);
        if ($row === null) continue;
        $playerRows++;
        $value = static function (string $column) use ($row, $columnIndex): string {
            $index = $columnIndex[$column] ?? null;
            return $index === null ? '' : trim((string)($row[$index] ?? ''), "' ");
        };
        $playerId = (int) $idMatch[1];
        $player = [
            'name'=>$value('name'),
            'level'=>(int)$value('lvl'),
            'mushrooms'=>(int)$value('mush'),
            'silver'=>(int)$value('silver'),
            'permission'=>(int)$value('perm'),
            'banned'=>(int)$value('banned'),
            'quests'=>(int)$value('questsdone'),
        ];
        if (isset($candidates[$playerId])) $players[$playerId] = $player;

        $rules = [];
        if ($player['mushrooms'] < 0 || $player['silver'] < 0) $rules[] = 'negative_currency';
        if ($player['level'] < 0 || $player['level'] > 10000) $rules[] = 'level_outside_server_cap';
        if ($player['permission'] === 0 && $player['banned'] === 0) {
            if ($player['mushrooms'] >= 1000000) $rules[] = 'extreme_mushroom_balance_review';
            elseif ($player['level'] <= 50 && $player['mushrooms'] >= 50000) $rules[] = 'early_level_50k_mushroom_review';
            elseif ($player['level'] <= 10 && $player['mushrooms'] >= 10000) $rules[] = 'low_level_mushroom_review';
            if ($player['silver'] >= 100000000000 && $player['quests'] < 100) $rules[] = 'gold_activity_mismatch_review';
        }
        if ($rules) {
            $balanceReviews[] = [
                'player_id'=>$playerId,
                'name'=>$player['name'],
                'level'=>$player['level'],
                'mushrooms'=>$player['mushrooms'],
                'gold'=>$player['silver'] / 100,
                'quests'=>$player['quests'],
                'rules'=>$rules,
                'classification'=>'review_only_until_source_reconciliation',
            ];
        }
    }
    fclose($handle);

    $findings = [];
    foreach ($candidates as $playerId => $replay) {
        $player = $players[$playerId] ?? ['name'=>'','level'=>0,'mushrooms'=>0];
        $findings[] = [
            'player_id'=>$playerId,
            'name'=>$player['name'],
            'level'=>$player['level'],
            'current_mushrooms'=>$player['mushrooms'],
            'offending_wins'=>$replay['offending_wins'],
            'gross_excess'=>$replay['gross_excess'],
            'consumed_excess'=>$replay['consumed_excess'],
            'recoverable_now'=>min($player['mushrooms'], $replay['recoverable']),
            'after_correction'=>max(0, $player['mushrooms'] - min($player['mushrooms'], $replay['recoverable'])),
            'first_ledger_id'=>$replay['first_offending_ledger_id'],
            'last_ledger_id'=>$replay['last_ledger_id'],
        ];
    }
    usort($findings, static fn(array $a, array $b): int => $b['recoverable_now'] <=> $a['recoverable_now']);
    $report[] = [
        'file'=>$file,
        'world'=>preg_match('/_s(\d+)\.sql$/i', $file, $m) ? (int)$m[1] : 0,
        'ledger_players'=>count($ledger),
        'player_rows'=>$playerRows,
        'proven_gamble_findings'=>$findings,
        'balance_reviews'=>$balanceReviews,
    ];
}

echo json_encode([
    'policy_max_wager'=>$maxWager,
    'generated_at'=>date(DATE_ATOM),
    'worlds'=>$report,
], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . PHP_EOL;
