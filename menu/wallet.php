<?php
/** Current player's safe, read-only compact header state. */

declare(strict_types=1);
require_once __DIR__ . '/config.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, max-age=0');

$player = menu_current_player($db);
if ($player === null || (int) ($player['banned'] ?? 0) !== 0) {
	http_response_code(401);
	echo json_encode(['ok' => false]);
	exit;
}

$wallet = menu_player_wallet($db, $player);
$formatted = [];
foreach ($wallet as $key => $value) $formatted[$key] = nf($value);

echo json_encode([
	'ok' => true,
	'name' => (string) ($player['name'] ?? ''),
	'premium' => sf_premium_is_active($player),
	'premium_label' => sf_premium_label($player),
	'wallet' => $formatted,
	// Raw integers for the redesigned shell (short "23.8M" text + full title).
	// `wallet` (formatted) is kept for backward compatibility.
	'raw' => array_map(static fn ($v): int => (int) $v, $wallet),
	// "Refresh server statistics" button in the menu sidebar asks for these.
	'stats' => isset($_GET['stats']) ? menu_server_stats($db) : null,
], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
