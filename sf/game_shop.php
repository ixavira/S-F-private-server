<?php

function sf_get_shop_catalog_packages(): array
{
	return sf_local_shop_packages();
}

/**
 * Returns the currently active shop event theme.
 * Possible values: default, christmas, blackfriday, newyear, summer, winter
 */
function sf_get_current_shop_event(): string
{
	// Change this value to switch your shop design!
	return 'blackfriday';
}

function sf_shop_copy_catalog_entries($entries): array
{
	if (!is_array($entries)) {
		return [];
	}

	$normalized = [];
	foreach ($entries as $entry) {
		if (!is_array($entry)) {
			continue;
		}

		$copy = $entry;
		$copy['type'] = (string) ($entry['type'] ?? '');
		$copy['amount'] = (int) ($entry['amount'] ?? 0);

		if ($copy['type'] === '') {
			continue;
		}

		$normalized[] = $copy;
	}

	return $normalized;
}

function sf_shop_extract_package_contents(array $package): array
{
	if (isset($package['content']) && is_array($package['content'])) {
		return sf_shop_copy_catalog_entries($package['content']);
	}

	if (isset($package['contents']) && is_array($package['contents'])) {
		return sf_shop_copy_catalog_entries($package['contents']);
	}

	if (isset($package['contentType'])) {
		return [
			[
				'type' => (string) ($package['contentType'] ?? ''),
				'amount' => (int) ($package['contentAmount'] ?? 0),
			]
		];
	}

	return [];
}

function sf_shop_extract_package_costs(array $package): array
{
	if (isset($package['cost']) && is_array($package['cost'])) {
		return sf_shop_copy_catalog_entries($package['cost']);
	}

	if (isset($package['costs']) && is_array($package['costs'])) {
		return sf_shop_copy_catalog_entries($package['costs']);
	}

	if (isset($package['costType'])) {
		return [
			[
				'type' => (string) ($package['costType'] ?? ''),
				'amount' => (int) ($package['costAmount'] ?? 0),
			]
		];
	}

	return [];
}

function sf_shop_extract_package_public_costs(array $package): array
{
	if (function_exists('sf_local_shop_get_display_costs')) {
		return sf_local_shop_get_display_costs($package);
	}

	return sf_shop_extract_package_costs($package);
}

function sf_shop_build_display_price(array $package, array $costs): ?array
{
	if (isset($package['price']) && is_array($package['price'])) {
		$price = [
			'amount' => (int) ($package['price']['amount'] ?? 0),
			'currency' => (string) ($package['price']['currency'] ?? ''),
		];

		if ($price['amount'] > 0 || $price['currency'] !== '') {
			return $price;
		}
	}

	if (array_key_exists('priceAmount', $package) || array_key_exists('priceCurrency', $package)) {
		$price = [
			'amount' => (int) ($package['priceAmount'] ?? 0),
			'currency' => (string) ($package['priceCurrency'] ?? ''),
		];

		if ($price['amount'] > 0 || $price['currency'] !== '') {
			return $price;
		}
	}

	if (!empty($costs)) {
		return [
			'amount' => (int) ($costs[0]['amount'] ?? 0),
			'currency' => (string) ($costs[0]['type'] ?? ''),
		];
	}

	return null;
}

function sf_shop_get_catalog_bonus_settings(): array
{
	if (function_exists('sf_local_shop_get_catalog_bonus_settings')) {
		return sf_local_shop_get_catalog_bonus_settings();
	}

	return [
		'enabled' => false,
		'factor' => 1.0,
		'applyOnPurchase' => false,
	];
}

function sf_shop_prepare_contents(array $package, array $contents): array
{
	if (function_exists('sf_local_shop_prepare_contents')) {
		return sf_local_shop_prepare_contents($package, $contents);
	}

	return $contents;
}

function sf_shop_is_package_bonus_enabled(array $package): bool
{
	if (function_exists('sf_local_shop_is_package_bonus_enabled')) {
		return sf_local_shop_is_package_bonus_enabled($package);
	}

	return false;
}

function sf_shop_get_content_effective_amount(array $article, array $content): int
{
	$amount = max(0, (int) ($content['amount'] ?? 0));
	$bonus = 0;

	if (function_exists('sf_local_shop_get_content_bonus_amount')) {
		$bonus = sf_local_shop_get_content_bonus_amount($article, $content);
	} else {
		$bonus = max(0, (int) ($content['bonus'] ?? 0));
	}

	return $amount + $bonus;
}

function sf_shop_get_article_category_config(array $article): array
{
	$identifier = (string) ($article['identifier'] ?? '');
	$internalIdentifier = (string) ($article['internalIdentifier'] ?? '');
	$categoryIdentifier = trim((string) ($article['categoryIdentifier'] ?? ''));

	if ($categoryIdentifier === '') {
		if (strpos($identifier, 'starterpacks_bonus_v2_') === 0 || strpos($internalIdentifier, 'starterpack_') === 0) {
			$categoryIdentifier = 'StarterPacksBonusV2';
		} elseif (strpos($identifier, 'blackmarketmixed_') === 0) {
			$categoryIdentifier = 'BlackMarketMixed';
		} else {
			$categoryIdentifier = 'MushroomDealer';
		}
	}

	$defaults = [
		'identifier' => $categoryIdentifier,
		'sort' => 0,
		'ruleset' => [],
		'isSpecialOffer' => 0,
		'payByResource' => false,
	];

	switch ($categoryIdentifier) {
		case 'StarterPacksBonusV2':
			$defaults['sort'] = 1;
			$defaults['isSpecialOffer'] = 1;
			break;

		case 'BlackMarketMixed':
			$defaults['sort'] = 2;
			$defaults['ruleset'] = [
				[
					'type' => 'passiveRefreshTimeWeek',
					'values' => ['1'],
					'status' => false,
				]
			];
			$defaults['isSpecialOffer'] = 1;
			$defaults['payByResource'] = true;
			break;
	}

	return [
		'identifier' => $categoryIdentifier,
		'sort' => (int) ($article['categorySort'] ?? $defaults['sort']),
		'ruleset' => (isset($article['categoryRuleset']) && is_array($article['categoryRuleset'])) ? $article['categoryRuleset'] : $defaults['ruleset'],
		'isSpecialOffer' => (int) ($article['categoryIsSpecialOffer'] ?? $defaults['isSpecialOffer']),
		'payByResource' => (bool) ($article['categoryPayByResource'] ?? $defaults['payByResource']),
	];
}

function sf_shop_collect_provider_data(array $articles): array
{
	$seen = [];
	$providerData = [];
	$position = 1;

	foreach ($articles as $article) {
		$providers = $article['providers'] ?? [];
		if (!is_array($providers)) {
			$providers = [$providers];
		}

		foreach ($providers as $providerId) {
			$providerId = (int) $providerId;
			if ($providerId <= 0 || isset($seen[$providerId])) {
				continue;
			}

			$seen[$providerId] = true;
			$providerData[] = [
				'id' => $providerId,
				'position' => $position++,
			];
		}
	}

	if (empty($providerData)) {
		$providerData[] = [
			'id' => 2,
			'position' => 1,
		];
	}

	return $providerData;
}

function sf_shop_filter_public_article(array $article): array
{
	unset(
		$article['categoryIdentifier'],
		$article['categorySort'],
		$article['categoryRuleset'],
		$article['categoryIsSpecialOffer'],
		$article['categoryPayByResource']
	);

	return $article;
}

function sf_shop_should_hide_article_after_purchase(array $article): bool
{
	$identifier = (string) ($article['identifier'] ?? '');
	if ($identifier === '') {
		return false;
	}

	static $alwaysVisibleIdentifiers = [
	'sms_item_23' => true,
	'sms_item_24' => true,
	'sms_item_25' => true,
	'sms_item_26' => true,
	'sms_item_27' => true,
	'sms_item_28' => true,
	];

	return !isset($alwaysVisibleIdentifiers[$identifier]);
}

function sf_shop_get_player_catalog_context(PDO $db, int $playerId): ?array
{
	if ($playerId <= 0) {
		return null;
	}

	$stmt = $db->prepare('SELECT ID, lvl FROM players WHERE ID = :id LIMIT 1');
	$stmt->execute([':id' => $playerId]);
	$player = $stmt->fetch(PDO::FETCH_ASSOC);

	return $player ?: null;
}

function sf_shop_get_article_access_state_for_player(array $article, array $player, array $purchaseRecord = []): array
{
	$state = sf_local_shop_get_package_access_state($article, $player, $purchaseRecord);
	if (!$state['visible']) {
		return $state;
	}

	$purchaseLimit = $state['purchaseLimit'];
	$purchaseCount = max(0, (int) ($purchaseRecord['purchaseCount'] ?? 0));
	$identifier = (string) ($article['identifier'] ?? '');

	if ($purchaseLimit === null && $purchaseCount > 0 && sf_shop_should_hide_article_after_purchase($article)) {
		$state['visible'] = false;
		$state['purchasable'] = false;
		$state['error'] = 'shop_already_purchased';
		$state['message'] = 'Dieses Angebot wurde bereits gekauft und aus dem Shop entfernt.';
		$state['removedArticles'] = $identifier !== '' ? [$identifier] : [];
	}

	return $state;
}

function sf_build_shop_catalog_articles(bool $includeResourceCost = false, int $playerId = 0): array
{
	$articles = [];
	$player = null;
	$purchaseRecords = [];

	if ($playerId > 0 && isset($GLOBALS['db']) && $GLOBALS['db'] instanceof PDO) {
		$player = sf_shop_get_player_catalog_context($GLOBALS['db'], $playerId);
		if ($player !== null) {
			$purchaseRecords = sf_local_shop_get_purchase_records($GLOBALS['db'], $playerId);
		}
	}

	foreach (sf_get_shop_catalog_packages() as $sort => $package) {
		$id = (string) ($package['identifier'] ?? '');
		if ($id === '') {
			continue;
		}

		if ($player !== null) {
			$accessState = sf_shop_get_article_access_state_for_player($package, $player, $purchaseRecords[$id] ?? []);
			if (!$accessState['visible']) {
				continue;
			}
		}

		// Keep the original package asset bundle and only suppress the event-specific override.
		// Old clients still need BlackMarketMixed to look like a valid blackmarket entry.
		$assetBundle = $package['assetBundle'] ?? '-';
		if (!is_string($assetBundle) || trim($assetBundle) === '') {
			$assetBundle = '-';
		}

		$contents = sf_shop_prepare_contents($package, sf_shop_extract_package_contents($package));
		$costs = $includeResourceCost ? sf_shop_extract_package_costs($package) : sf_shop_extract_package_public_costs($package);
		$providers = $package['providers'] ?? [2];
		if (!is_array($providers)) {
			$providers = [$providers];
		}

		$article = [
			'identifier' => $id,
			'internalIdentifier' => $package['internalIdentifier'] ?? $id,
			'localizeKeyTitle' => $package['localizeKeyTitle'] ?? '-',
			'sort' => $sort,
			'assetBundle' => $assetBundle,
			'trackingId' => $package['trackingId'] ?? 0,
			'ruleset' => $package['ruleset'] ?? [],
			'sku' => $package['sku'] ?? $id,
			'skuOriginal' => array_key_exists('skuOriginal', $package) ? $package['skuOriginal'] : ($package['sku'] ?? $id),
			'content' => $contents,
			'id' => array_key_exists('id', $package) ? $package['id'] : $id,
			'providers' => $providers,
			'metadata' => (isset($package['metadata']) && is_array($package['metadata'])) ? $package['metadata'] : [],
			'active' => array_key_exists('active', $package) ? (bool) $package['active'] : true,
			'categoryIdentifier' => $package['categoryIdentifier'] ?? null,
			'categorySort' => $package['categorySort'] ?? null,
			'categoryRuleset' => $package['categoryRuleset'] ?? null,
			'categoryIsSpecialOffer' => $package['categoryIsSpecialOffer'] ?? null,
			'categoryPayByResource' => $package['categoryPayByResource'] ?? null,
		];

		if (sf_shop_is_package_bonus_enabled($package) && array_key_exists('bonusFactor', $package)) {
			$article['bonusFactor'] = (float) $package['bonusFactor'];
		}
		if (sf_shop_is_package_bonus_enabled($package) && array_key_exists('ignore_bonus', $package)) {
			$article['ignore_bonus'] = (bool) $package['ignore_bonus'];
		}
		if (array_key_exists('priceStructure', $package)) {
			$article['priceStructure'] = $package['priceStructure'];
			$article['priceStructureOriginal'] = $package['priceStructureOriginal'] ?? $package['priceStructure'];
		} elseif (array_key_exists('priceStructureOriginal', $package)) {
			$article['priceStructureOriginal'] = $package['priceStructureOriginal'];
		}

		$price = sf_shop_build_display_price($package, $costs);
		if ($price !== null) {
			$article['price'] = $price;
		}

		$categoryConfig = sf_shop_get_article_category_config($article);
		$shouldExposeResourceCost = $includeResourceCost || (bool) $categoryConfig['payByResource'];
		if ($shouldExposeResourceCost && (!empty($costs) || $includeResourceCost)) {
			$article['cost'] = $costs;
		}

		$articles[] = $article;
	}
	return $articles;
}

function sf_shop_normalize_type(string $type): string
{
	$type = strtoupper(trim($type));
	$type = str_replace(['-', ' '], '_', $type);

	$aliases = [
		'COIN' => 'COINS',
		'MUSHROOM' => 'COINS',
		'MUSHROOMS' => 'COINS',
		'HOURGLASS' => 'HOURGLASSES',
		'LUCKY_COIN' => 'LUCKY_COINS',
		'SILVER' => 'GOLD',

		'SOUL' => 'SOULS',
		'UNDERWORLD_SOUL' => 'SOULS',
		'UNDERWORLD_SOULS' => 'SOULS',

		'WOOD' => 'FORTRESS_WOOD',
		'FORTRESSWOOD' => 'FORTRESS_WOOD',

		'STONE' => 'FORTRESS_STONE',
		'FORTRESSSTONE' => 'FORTRESS_STONE',

		'METAL' => 'SMITH_METAL',
		'BLACKSMITH_METAL' => 'SMITH_METAL',
		'SMITHMETAL' => 'SMITH_METAL',

		'ARCANE' => 'SMITH_ARCANE',
		'ARCANE_METAL' => 'SMITH_ARCANE',
		'BLACKSMITH_ARCANE' => 'SMITH_ARCANE',
		'SMITHARCANE' => 'SMITH_ARCANE',

		'LEVEL' => 'XP',
		'LEVELS' => 'XP',

		'WING_POTION' => 'LIFEPOTION',
		'WINGPOTION' => 'LIFEPOTION',
		'LIFE_POTION' => 'LIFEPOTION',
	];

	return $aliases[$type] ?? $type;
}

function sf_shop_get_resource_column(string $type): ?string
{
	switch (sf_shop_normalize_type($type)) {
		case 'COINS':
			return 'mush';
		case 'HOURGLASSES':
			return 'hourglass';
		case 'LUCKY_COINS':
			return 'luckycoin';
		case 'GOLD':
			return 'silver';
		default:
			return null;
	}
}

function sf_shop_get_resource_amount(string $type, int $amount): int
{
	$amount = max(0, $amount);

	switch (sf_shop_normalize_type($type)) {
		case 'GOLD':
			// Gold is stored internally in silver units.
			return $amount * 100;
		default:
			return $amount;
	}
}

function sf_shop_build_resource_snapshot(array $player): array
{
	$mush = (int) ($player['mush'] ?? 0);
	$silver = (int) ($player['silver'] ?? 0);
	$hourglass = (int) ($player['hourglass'] ?? 0);
	$luckycoin = (int) ($player['luckycoin'] ?? 0);

	return [
		'1' => $mush,
		'2' => $silver,
		'3' => $hourglass,
		'mushrooms' => $mush,
		'gold' => $silver,
		'silver' => $silver,
		'hourglasses' => $hourglass,
		'luckyCoins' => $luckycoin,
	];
}

function sf_shop_get_resource_label(string $type): string
{
	switch (sf_shop_normalize_type($type)) {
		case 'COINS':
			return 'Pilze';
		case 'HOURGLASSES':
			return 'Sanduhren';
		case 'LUCKY_COINS':
			return 'Lucky Coins';
		case 'GOLD':
			return 'Gold';
		case 'SOULS':
			return 'Seelen';
		case 'FORTRESS_WOOD':
			return 'Holz';
		case 'FORTRESS_STONE':
			return 'Steine';
		case 'SMITH_METAL':
			return 'Metall';
		case 'SMITH_ARCANE':
			return 'Arcane Metal';
		case 'XP':
			return 'Level';
		case 'LIFEPOTION':
			return 'Flügeltrank';
		default:
			if (preg_match('/^MOUNT_(\d+)$/', sf_shop_normalize_type($type), $matches)) {
				return 'Mount ' . $matches[1];
			}
			return $type;
	}
}

function sf_shop_find_article(array $args): ?array
{
	$articles = sf_build_shop_catalog_articles(true);
	$candidates = [];

	foreach ($args as $arg) {
		$value = strtolower(trim((string) $arg, " \t\n\r\0\x0B\"'"));
		if ($value === '') {
			continue;
		}
		$candidates[$value] = true;

		foreach (preg_split('/[=:&?,;\/]+/', $value) as $part) {
			$part = trim((string) $part);
			if ($part !== '') {
				$candidates[$part] = true;
			}
		}
	}

	$candidates = array_keys($candidates);

	foreach ($articles as $article) {
		foreach (['identifier', 'internalIdentifier', 'sku', 'skuOriginal', 'id'] as $key) {
			if (!isset($article[$key]))
				continue;
			$value = strtolower((string) $article[$key]);
			if ($value !== '' && in_array($value, $candidates, true)) {
				return $article;
			}
		}
	}

	foreach ($candidates as $candidate) {
		if (!ctype_digit($candidate)) {
			continue;
		}

		$index = (int) $candidate;
		if (isset($articles[$index])) {
			return $articles[$index];
		}
		if ($index > 0 && isset($articles[$index - 1])) {
			return $articles[$index - 1];
		}
	}

	return null;
}

function sf_emit_shop_json_response(array $payload, string $completedVia): void
{
	$json = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
	$status = 'ok';

	if ($json === false) {
		http_response_code(500);
		$json = '{"success":false,"error":"shopcatalog_encode_failed"}';
		$status = 'error';
	}

	if (ob_get_level() > 0) {
		ob_clean();
	}

	header('Content-Type: application/json; charset=utf-8');
	sf_finish_request_trace([
		'completed_via' => $completedVia,
		'status' => $status,
		'response' => $json,
	]);

	echo $json;
	exit;
}

function sf_shop_next_weekly_refresh_timestamp(int $now): int
{
	return sf_local_shop_next_weekly_refresh_timestamp($now);
}

function ensureShopPurchaseSchema(PDO $db): void
{
	sf_local_shop_ensure_purchase_schema($db);
}

function sf_shop_get_article_purchase_expiry(array $article, int $now): int
{
	$identifier = (string) ($article['identifier'] ?? '');
	$expiresAt = sf_local_shop_get_package_purchase_expiry($article, $now);
	if ($expiresAt > 0) {
		return $expiresAt;
	}

	if (strpos($identifier, 'blackmarketmixed_') === 0) {
		return sf_shop_next_weekly_refresh_timestamp($now);
	}

	return 0;
}

function sf_shop_get_hidden_article_identifiers(PDO $db, int $playerId): array
{
	$hidden = [];
	if ($playerId <= 0) {
		return $hidden;
	}

	foreach (sf_local_shop_get_purchase_records($db, $playerId) as $identifier => $record) {
		if ((int) ($record['purchaseCount'] ?? 0) > 0) {
			$hidden[(string) $identifier] = true;
		}
	}

	return $hidden;
}

function sf_shop_is_article_hidden_for_player(PDO $db, int $playerId, string $articleIdentifier): bool
{
	if ($playerId <= 0 || $articleIdentifier === '') {
		return false;
	}

	$record = sf_local_shop_get_purchase_record($db, $playerId, $articleIdentifier);
	return (int) ($record['purchaseCount'] ?? 0) > 0;
}

function sf_shop_mark_article_purchased(PDO $db, int $playerId, array $article, int $now): void
{
	$articleIdentifier = (string) ($article['identifier'] ?? '');
	if ($playerId <= 0 || $articleIdentifier === '') {
		return;
	}

	if (!sf_shop_should_hide_article_after_purchase($article)) {
		$purchaseLimit = sf_local_shop_get_package_purchase_limit($article);
		$expiresAt = sf_shop_get_article_purchase_expiry($article, $now);
		if ($purchaseLimit === null && $expiresAt <= 0) {
			return;
		}
	}

	$expiresAt = sf_shop_get_article_purchase_expiry($article, $now);
	sf_local_shop_increment_purchase_record($db, $playerId, $articleIdentifier, $now, $expiresAt);
}

function sf_build_shop_catalog_payload(int $playerId = 0): array
{
	$now = isset($GLOBALS['CURRTIME']) ? (int) $GLOBALS['CURRTIME'] : time();
	$refreshAtTs = sf_shop_next_weekly_refresh_timestamp($now);

	$articles = sf_build_shop_catalog_articles(false, $playerId);
	$providerData = sf_shop_collect_provider_data($articles);
	$publicArticles = [];
	$categoriesByIdentifier = [];
	$catalogBonusSettings = sf_shop_get_catalog_bonus_settings();
	$catalogBonusFactor = (float) ($catalogBonusSettings['factor'] ?? 1.0);

	foreach ($articles as $article) {
		$id = (string) ($article['identifier'] ?? '');
		if ($id === '') {
			continue;
		}

		$categoryConfig = sf_shop_get_article_category_config($article);
		$categoryIdentifier = (string) $categoryConfig['identifier'];
		if (!isset($categoriesByIdentifier[$categoryIdentifier])) {
			$categoriesByIdentifier[$categoryIdentifier] = [
				'identifier' => $categoryIdentifier,
				'sort' => (int) $categoryConfig['sort'],
				'ruleset' => $categoryConfig['ruleset'],
				'isSpecialOffer' => (int) $categoryConfig['isSpecialOffer'],
				'payByResource' => (bool) $categoryConfig['payByResource'],
				'articleList' => [],
			];
		}

		$categoriesByIdentifier[$categoryIdentifier]['articleList'][] = $id;
		$publicArticles[] = sf_shop_filter_public_article($article);
	}

	$categories = array_values($categoriesByIdentifier);
	usort($categories, static function (array $left, array $right): int {
		$sortCompare = ($left['sort'] ?? 0) <=> ($right['sort'] ?? 0);
		if ($sortCompare !== 0) {
			return $sortCompare;
		}

		return strcmp((string) ($left['identifier'] ?? ''), (string) ($right['identifier'] ?? ''));
	});

	foreach ($categories as &$category) {
		$category['refreshAt'] = date('Y-m-d H:i:s', $refreshAtTs);
		$category['refreshAtInSeconds'] = max(0, $refreshAtTs - $now);
	}
	unset($category);

	return [
		'success' => true,
		'refreshCatalog' => true,
		'catalog' => [
			'timestampLastUpdate' => $now,
			'timestampGenerated' => $now,
			'version' => 5,
			'clientReloadKey' => $now,
			'categories' => $categories,
			'articles' => $publicArticles,
			'affiliateCodes' => [
				'12' => [
					'id' => 12,
					'code' => 'zsombey',
				],
			],
			'cached_filename' => '/home/www/sfgame-server/src/Playa/SFServer/Helpers/../../../../web/assets/shop_dashboard_catalogue_2_2004_5.json',
			'providers' => $providerData,
			'bonusFactor' => $catalogBonusFactor,
		],
	];
}

function sf_emit_shop_catalog_response(int $playerId = 0): void
{
	if ($playerId > 0 && isset($GLOBALS['db']) && $GLOBALS['db'] instanceof PDO) {
		ensureShopPurchaseSchema($GLOBALS['db']);
	}
	$payload = sf_build_shop_catalog_payload($playerId);
	sf_emit_shop_json_response($payload, 'shopcatalog_json_exit');
}

function sf_shop_apply_blacksmith_reward(string $blacksmithRaw, int $metalGain, int $arcaneGain): string
{
	$parts = explode('/', trim($blacksmithRaw));
	while (count($parts) < 4) {
		$parts[] = '0';
	}

	$metal = max(0, (int) ($parts[0] ?? 0)) + max(0, $metalGain);
	$arcane = max(0, (int) ($parts[1] ?? 0)) + max(0, $arcaneGain);
	$daily = max(0, (int) ($parts[2] ?? 0));
	$stamp = max(0, (int) ($parts[3] ?? 0));

	return $metal . '/' . $arcane . '/' . $daily . '/' . $stamp;
}

function sf_shop_mount_weeks_from_amount(int $amount): int
{
	$amount = max(0, $amount);
	return max(1, (int) ceil($amount / 8));
}

function sf_shop_create_life_potion_item(): array
{
	return [
		'type' => 12,
		'item_id' => 16,
		'dmg_min' => 0,
		'dmg_max' => 0,
		'a1' => 11,
		'a2' => 12,
		'a3' => 0,
		'a4' => 168,
		'a5' => 25,
		'a6' => 0,
		'value_silver' => 0,
		'value_mush' => 15,
	];
}

function sf_shop_collect_inventory_slots(PDO $db, int $playerId): array
{
	$stmt = $db->prepare('SELECT slot FROM items WHERE owner = :owner AND slot < 1000');
	$stmt->execute([':owner' => $playerId]);

	$used = [];
	foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $slot) {
		$used[(int) $slot] = true;
	}

	return $used;
}

function sf_shop_find_free_inventory_slot(array &$usedSlots, int $fortressBackpackSize)
{
	for ($slot = 0; $slot < 5; $slot++) {
		if (!isset($usedSlots[$slot])) {
			$usedSlots[$slot] = true;
			return $slot;
		}
	}

	$fortressBackpackSize = max(0, $fortressBackpackSize);
	for ($slot = 100; $slot < 100 + $fortressBackpackSize; $slot++) {
		if (!isset($usedSlots[$slot])) {
			$usedSlots[$slot] = true;
			return $slot;
		}
	}

	return false;
}

function sf_shop_insert_inventory_item(PDO $db, int $playerId, int $slot, array $item): void
{
	$stmt = $db->prepare('
		INSERT INTO items(owner, slot, type, item_id, dmg_max, dmg_min, a1, a2, a3, a4, a5, a6, value_silver, value_mush)
		VALUES(:owner, :slot, :type, :item_id, :dmg_max, :dmg_min, :a1, :a2, :a3, :a4, :a5, :a6, :value_silver, :value_mush)
	');

	$stmt->execute([
		':owner' => $playerId,
		':slot' => $slot,
		':type' => (int) ($item['type'] ?? 0),
		':item_id' => (int) ($item['item_id'] ?? 0),
		':dmg_max' => (int) ($item['dmg_max'] ?? 0),
		':dmg_min' => (int) ($item['dmg_min'] ?? 0),
		':a1' => (int) ($item['a1'] ?? 0),
		':a2' => (int) ($item['a2'] ?? 0),
		':a3' => (int) ($item['a3'] ?? 0),
		':a4' => (int) ($item['a4'] ?? 0),
		':a5' => (int) ($item['a5'] ?? 0),
		':a6' => (int) ($item['a6'] ?? 0),
		':value_silver' => (int) ($item['value_silver'] ?? 0),
		':value_mush' => (int) ($item['value_mush'] ?? 0),
	]);
}

function sf_emit_shop_checkout_response(int $playerId, array $args): void
{
	global $db;

	if ($playerId <= 0) {
		sf_emit_shop_json_response([
			'success' => false,
			'error' => 'shop_player_missing',
		], 'shopcheckout_json_exit');
	}

	$article = sf_shop_find_article($args);
	if ($article === null) {
		sf_emit_shop_json_response([
			'success' => false,
			'error' => 'shop_article_not_found',
			'args' => array_values($args),
		], 'shopcheckout_json_exit');
	}

	// ─── ÖDEME KAPISI (gerçek-para paketleri) ────────────────────────────────
	// `price` + gerçek para birimi = gerçek-para paketi → ÖDEME DOĞRULANMADAN İÇERİK VERİLMEZ.
	// (`cost` ile alınan oyun-içi paketler bu kapıdan geçmez, aşağıdaki normal akışa devam eder.)
	// Bu kapı olmadan ShopCheckout içeriği bedava veriyordu (bkz DECISIONS D-16).
	$realMoneyPrice = sf_shop_build_display_price($article, []);
	$priceCurrency  = strtoupper((string) ($realMoneyPrice['currency'] ?? ''));
	$isRealMoney    = $realMoneyPrice !== null
		&& (int) ($realMoneyPrice['amount'] ?? 0) > 0
		&& in_array($priceCurrency, ['EUR', 'USD', 'GBP', 'CHF', 'TRY'], true);

	if ($isRealMoney) {
		$paidContents = sf_shop_prepare_contents($article, sf_shop_extract_package_contents($article));

		// N1a/N1b: BTC'ye özel bayrak yerine "açık YÖNTEM var mı" — LTC veya
		// yalnız Rewarble hediye kartı açıkken de ödeme çalışsın (aksi halde
		// satın alma reddedilirdi).
		if (sf_pay_method_count() > 0) {
			$order = sf_pay_create_order($db, $playerId, $article, $realMoneyPrice, $paidContents);
			if ($order !== null) {
				// Client `checkoutPage`'i ödeme penceresinde açar (thegame.js openPaymentWindow).
				// İçerik, ödeme zincirde onaylanınca payment/pay.php tarafından verilir.
				/* ⚠️⚠️ ISTEK HOST'U KULLANILIR, `$clientWeb` DEGIL  (D-248)
				   `$clientWeb` SABIT (`s1.roadpvp.online`). Coklu sunucuda bu
				   sessiz ama olumcul bir hata: s3'te oynayan oyuncunun siparisi
				   **s3'un veritabaninda** olusuyor (DB HTTP_HOST'tan secilir,
				   D-240), ama odeme sayfasi **s1'de** aciliyordu ⇒ pay.php
				   siparisi s1'in DB'sinde arayip bulamiyor ⇒ oyuncu para
				   gonderecekken *"Invalid or expired payment link"* goruyor.
				   ★ `req.php` ZATEN oyuncunun dunyasinda kosuyor: istek host'unu
				     kullanmak siparisi olusturan sunucu ile odeme sayfasini AYNI
				     yere baglar ⇒ ayni veritabani, sorun kokten biter.
				   ⚠️ Host DOGRULANIR: `Host` basligi istemciden gelir. Yalnizca
				     tanidigimiz kalibi kabul ediyoruz; eslesmezse `$clientWeb`e
				     duseriz. Aksi halde saldirgan odeme baglantisini kendi
				     alanina yonlendirebilirdi. */
				/* ⚠️ AYRI BIR `localhost` DALI YOK — bilerek. Yerelde `$clientWeb`
				   ZATEN `localhost` (`.claude/local/settings.local.php` oyle
				   eziyor), dolayisiyla asagidaki genel kural yereli kendiliginden
				   kabul ediyor. Ozel bir localhost dali eklemek CANLIDA zararli
				   olurdu: `Host: localhost` gonderen biri icin odeme baglantisi
				   localhost'a bakardi. (Ilk yazimda oyle yapilmisti, kaldirildi.) */
				$__payHost = (string) ($GLOBALS['clientWeb'] ?? '');
				$__reqHost = strtolower((string) ($_SERVER['HTTP_HOST'] ?? ''));
				/* Karakter kumesi: harf/rakam/nokta/tire + istege bagli port. */
				if ($__reqHost !== '' && preg_match('/^[a-z0-9.-]+(:\d{1,5})?$/', $__reqHost)) {
					/* Taban alan adi kendi ayarimizdan turer: canlida
					   `s1.roadpvp.online` → `roadpvp.online`, yerelde `localhost`. */
					$__base = (string) preg_replace('/^s\d+\./', '', $__payHost);
					/* ⚠️ `sN.` yalnizca GERCEKTEN TANIMLI sunucu numarasi icin kabul
					   edilir (`$sfServerPasswords` tek kaynak). `s99.` gibi tanimsiz
					   bir alt alan adi kendi alanimizda olsa da odeme baglantisina
					   yazilmaz — var olmayan sunucuya giden odeme sayfasi oyuncuyu
					   cikmaz sokaga sokar. */
					if ($__base !== '' && $__reqHost === $__base) {
						$__payHost = $__reqHost;                       // ana alan adi
					} elseif ($__base !== ''
						&& preg_match('/^s(\d+)\.' . preg_quote($__base, '/') . '$/', $__reqHost, $__sm)
						&& isset(((array) ($GLOBALS['sfServerPasswords'] ?? []))[(int) $__sm[1]])) {
						$__payHost = $__reqHost;                       // tanimli sunucu
					}
					/* Eslesmezse `$clientWeb` yedegi kalir — saldirgan host'u
					   odeme baglantisina asla yazilmaz. */
				}
				$checkoutUrl = 'https://' . $__payHost
					. '/payment/pay.php?order=' . (int) $order['id']
					// Jeton `sf_pay_token()` ile üretilir (TEK KAYNAK). Tabanı adres
					// DEĞİL `id|created_at`; çünkü coin seçilince adres değişir ve
					// adres tabanlı jeton tam o anda geçersizleşirdi. (N1a)
					. '&t=' . sf_pay_token($order);
				$__checkoutWorld = (int) ($GLOBALS['sfRequestWorldNo'] ?? 0);
				if ($__checkoutWorld > 0) {
					$checkoutUrl .= '&sf_world=' . $__checkoutWorld;
				}

				// Client 15.200'ün ShopCheckout yanıtında hangi URL alanını okuduğu belgeli değil
				// (`checkoutPage` 30.700 şeması; client data'sında o string YOK → about:blank açıyordu).
				// Client metadata'sında geçen alan adlarının TÜMÜ gönderilir; hangisini okursa okusun
				// aynı ödeme ekranına gider. (Fazla alanlar client'ta zararsızca yok sayılır.)
				$oid = (int) $order['id'];
				sf_emit_shop_json_response([
					'success'      => true,
					'completed'    => false,
					'id'           => $oid,
					'orderId'      => 'SF_' . $playerId . '_' . $oid,
					'checkoutId'   => $oid,
					'paymentId'    => $oid,
					'paymentActionType' => 'url',
					// URL alan adı adayları (client hangisini okursa okusun):
					'checkoutPage' => $checkoutUrl,
					'checkoutUrl'  => $checkoutUrl,
					'checkoutLink' => $checkoutUrl,
					'paymentUrl'   => $checkoutUrl,
					'paymentPage'  => $checkoutUrl,
					'targetUrl'    => $checkoutUrl,
					'redirectUrl'  => $checkoutUrl,
					'redirect'     => $checkoutUrl,
					'link'         => $checkoutUrl,
					'url'          => $checkoutUrl,
					'Url'          => $checkoutUrl,
					'URL'          => $checkoutUrl,
				], 'shopcheckout_json_exit');
			}
		}

		// Ödeme motoru kapalı veya sipariş açılamadı (ör. tüm kur API'leri yanıt vermedi)
		// → satın alma REDDEDİLİR, içerik VERİLMEZ.
		sf_log_game_event('shop.payment_unavailable', [
			'player_id' => $playerId,
			'article'   => (string) ($article['identifier'] ?? ''),
			'reason'    => !empty($GLOBALS['btc_enabled']) ? 'order_create_failed' : 'disabled',
		]);
		sf_emit_shop_json_response([
			'success' => false,
			'error'   => 'shop_payment_unavailable',
			'message' => 'Payment is temporarily unavailable. Please open a support ticket for manual payment.',
		], 'shopcheckout_json_exit');
	}

	ensureShopPurchaseSchema($db);

	try {
		$db->beginTransaction();

		$stmt = $db->prepare('
			SELECT players.ID, players.mush, players.silver, players.hourglass, players.luckycoin,
			       players.lvl, players.exp, players.expType, players.mount, players.mount_time, players.blacksmith,
			       COALESCE(fortress.b9, 0) AS fortress_backpack_size,
			       COALESCE(fortress.wood, 0) AS fortress_wood,
			       COALESCE(fortress.stone, 0) AS fortress_stone
			FROM players
			LEFT JOIN fortress ON fortress.owner = players.ID
			WHERE players.ID = :id
			FOR UPDATE
		');
		$stmt->execute([':id' => $playerId]);
		$player = $stmt->fetch(PDO::FETCH_ASSOC);

		if (!$player) {
			if ($db->inTransaction()) {
				$db->rollBack();
			}
			sf_emit_shop_json_response([
				'success' => false,
				'error' => 'shop_player_not_found',
			], 'shopcheckout_json_exit');
		}

		$now = isset($GLOBALS['CURRTIME']) ? (int) $GLOBALS['CURRTIME'] : time();
		$articleIdentifier = (string) ($article['identifier'] ?? '');
		$shouldHideAfterPurchase = sf_shop_should_hide_article_after_purchase($article);
		$purchaseRecord = sf_local_shop_get_purchase_record($db, $playerId, $articleIdentifier);
		$accessState = sf_shop_get_article_access_state_for_player($article, $player, $purchaseRecord);
		if (!$accessState['purchasable']) {
			if ($db->inTransaction()) {
				$db->rollBack();
			}
			$payload = sf_build_shop_catalog_payload($playerId);
			$payload['success'] = false;
			$payload['error'] = $accessState['error'] ?? 'shop_article_unavailable';
			$payload['checkout'] = [
				'article' => $articleIdentifier,
				'refreshCatalog' => true,
				'removedArticles' => $accessState['removedArticles'] ?? ($articleIdentifier !== '' ? [$articleIdentifier] : []),
				'message' => $accessState['message'] ?? 'Dieses Angebot ist derzeit nicht verfügbar.',
			];
			sf_emit_shop_json_response($payload, 'shopcheckout_json_exit');
		}

		$updates = [
			'mush' => (int) ($player['mush'] ?? 0),
			'silver' => (int) ($player['silver'] ?? 0),
			'hourglass' => (int) ($player['hourglass'] ?? 0),
			'luckycoin' => (int) ($player['luckycoin'] ?? 0),
			'lvl' => (int) ($player['lvl'] ?? 0),
			'exp' => (int) ($player['exp'] ?? 0),
			'expType' => (int) ($player['expType'] ?? 0),
			'mount' => (int) ($player['mount'] ?? 0),
			'mount_time' => (int) ($player['mount_time'] ?? 0),
			'blacksmith' => (string) ($player['blacksmith'] ?? '0/0/0/0'),
			'fortress_backpack_size' => (int) ($player['fortress_backpack_size'] ?? 0),
			'fortress_wood' => (int) ($player['fortress_wood'] ?? 0),
			'fortress_stone' => (int) ($player['fortress_stone'] ?? 0),
		];

		foreach (($article['cost'] ?? []) as $cost) {
			$type = (string) ($cost['type'] ?? '');
			$amount = sf_shop_get_resource_amount($type, (int) ($cost['amount'] ?? 0));
			$column = sf_shop_get_resource_column($type);

			if ($column === null) {
				if ($db->inTransaction()) {
					$db->rollBack();
				}
				sf_emit_shop_json_response([
					'success' => false,
					'error' => 'shop_unsupported_cost_type',
					'type' => $type,
				], 'shopcheckout_json_exit');
			}

			if ($updates[$column] < $amount) {
				if ($db->inTransaction()) {
					$db->rollBack();
				}
				sf_emit_shop_json_response([
					'success' => false,
					'error' => 'shop_not_enough_resource',
					'type' => $type,
					'needed' => $amount,
					'available' => $updates[$column],
					'resources' => sf_shop_build_resource_snapshot($updates),
				], 'shopcheckout_json_exit');
			}

			$updates[$column] -= $amount;
		}

		$receivedLabels = [];
		$pendingSoulGain = 0;
		$usedSlots = null;

		foreach (($article['content'] ?? []) as $content) {
			$typeRaw = (string) ($content['type'] ?? '');
			$type = sf_shop_normalize_type($typeRaw);
			$amount = sf_shop_get_content_effective_amount($article, $content);

			if ($amount <= 0) {
				continue;
			}

			$column = sf_shop_get_resource_column($type);
			if ($column !== null) {
				$updates[$column] += sf_shop_get_resource_amount($type, $amount);
				$receivedLabels[] = $amount . ' ' . sf_shop_get_resource_label($type);
				continue;
			}

			switch ($type) {
				case 'SOULS':
					$pendingSoulGain += $amount;
					$receivedLabels[] = $amount . ' ' . sf_shop_get_resource_label($type);
					break;

				case 'FORTRESS_WOOD':
					$updates['fortress_wood'] += $amount;
					$receivedLabels[] = $amount . ' ' . sf_shop_get_resource_label($type);
					break;

				case 'FORTRESS_STONE':
					$updates['fortress_stone'] += $amount;
					$receivedLabels[] = $amount . ' ' . sf_shop_get_resource_label($type);
					break;

				case 'SMITH_METAL':
					$updates['blacksmith'] = sf_shop_apply_blacksmith_reward($updates['blacksmith'], $amount, 0);
					$receivedLabels[] = $amount . ' ' . sf_shop_get_resource_label($type);
					break;

				case 'SMITH_ARCANE':
					$updates['blacksmith'] = sf_shop_apply_blacksmith_reward($updates['blacksmith'], 0, $amount);
					$receivedLabels[] = $amount . ' ' . sf_shop_get_resource_label($type);
					break;

				case 'XP':
					$updates['lvl'] += $amount;
					$receivedLabels[] = '+' . $amount . ' ' . sf_shop_get_resource_label($type);
					break;

				case 'LIFEPOTION':
					if ($usedSlots === null) {
						$usedSlots = sf_shop_collect_inventory_slots($db, $playerId);
					}

					for ($i = 0; $i < $amount; $i++) {
						$slot = sf_shop_find_free_inventory_slot($usedSlots, $updates['fortress_backpack_size']);
						if ($slot === false) {
							if ($db->inTransaction()) {
								$db->rollBack();
							}
							sf_emit_shop_json_response([
								'success' => false,
								'error' => 'shop_not_enough_inventory_space',
								'type' => $typeRaw,
								'message' => 'Nicht genug Inventarplatz für ' . $amount . ' ' . sf_shop_get_resource_label($type) . '.',
							], 'shopcheckout_json_exit');
						}
						sf_shop_insert_inventory_item($db, $playerId, (int) $slot, sf_shop_create_life_potion_item());
					}

					$receivedLabels[] = $amount . ' ' . sf_shop_get_resource_label($type);
					break;

				default:
					if (preg_match('/^MOUNT_(\d+)$/', $type, $matches)) {
						$mountId = max(1, (int) $matches[1]);
						$weeks = sf_shop_mount_weeks_from_amount($amount);
						$seconds = $weeks * 604800;

						if ($updates['mount'] === $mountId && $updates['mount_time'] > $now) {
							$updates['mount_time'] += $seconds;
						} else {
							$updates['mount'] = $mountId;
							$updates['mount_time'] = $now + $seconds;
						}

						$receivedLabels[] = $weeks . ' Wochen ' . sf_shop_get_resource_label($type);
						break;
					}

					if ($db->inTransaction()) {
						$db->rollBack();
					}
					sf_emit_shop_json_response([
						'success' => false,
						'error' => 'shop_unsupported_content_type',
						'type' => $typeRaw,
					], 'shopcheckout_json_exit');
			}
		}

		$updateStmt = $db->prepare('
			UPDATE players
			SET mush = :mush,
			    silver = :silver,
			    hourglass = :hourglass,
			    luckycoin = :luckycoin,
			    lvl = :lvl,
			    exp = :exp,
			    mount = :mount,
			    mount_time = :mount_time,
			    blacksmith = :blacksmith
			WHERE ID = :id
		');
		$updateStmt->execute([
			':mush' => $updates['mush'],
			':silver' => $updates['silver'],
			':hourglass' => $updates['hourglass'],
			':luckycoin' => $updates['luckycoin'],
			':lvl' => $updates['lvl'],
			':exp' => $updates['exp'],
			':mount' => $updates['mount'],
			':mount_time' => $updates['mount_time'],
			':blacksmith' => $updates['blacksmith'],
			':id' => $playerId,
		]);

		if ($updates['fortress_wood'] > (int) ($player['fortress_wood'] ?? 0) || $updates['fortress_stone'] > (int) ($player['fortress_stone'] ?? 0)) {
			$db->prepare("INSERT IGNORE INTO fortress (owner, b0, wood, stone) VALUES (:pid,0,0,0)")
				->execute([':pid' => $playerId]);

			$db->prepare('UPDATE fortress SET wood = :wood, stone = :stone WHERE owner = :owner')
				->execute([
					':wood' => $updates['fortress_wood'],
					':stone' => $updates['fortress_stone'],
					':owner' => $playerId,
				]);
		}

		if ($pendingSoulGain > 0) {
			$uwUpdate = $db->prepare('UPDATE underworld SET soul = soul + :soul WHERE owner = :owner');
			$uwUpdate->execute([
				':soul' => $pendingSoulGain,
				':owner' => $playerId,
			]);

			if ($uwUpdate->rowCount() === 0) {
				$db->prepare('INSERT INTO underworld(owner, soul) VALUES(:owner, :soul)')
					->execute([
						':owner' => $playerId,
						':soul' => $pendingSoulGain,
					]);
			}
		}

		sf_shop_mark_article_purchased($db, $playerId, $article, $now);
		$db->commit();

		$postPurchaseRecord = $purchaseRecord;
		$postPurchaseRecord['purchaseCount'] = max(0, (int) ($postPurchaseRecord['purchaseCount'] ?? 0));
		$purchaseWasRecorded = $shouldHideAfterPurchase
			|| $accessState['purchaseLimit'] !== null
			|| sf_shop_get_article_purchase_expiry($article, $now) > 0;
		if ($purchaseWasRecorded && $articleIdentifier !== '') {
			$postPurchaseRecord['purchaseCount']++;
		}
		$postPurchaseAccessState = sf_shop_get_article_access_state_for_player($article, $updates, $postPurchaseRecord);

		$payload = sf_build_shop_catalog_payload($playerId);
		$payload['success'] = true;
		$payload['checkout'] = [
			'article' => $articleIdentifier,
			'resources' => sf_shop_build_resource_snapshot($updates),
			'received' => $receivedLabels,
			'message' => (count($receivedLabels) > 0 ? implode(', ', $receivedLabels) : 'Belohnung') . ' erhalten.',
			'refreshCatalog' => true,
			'reloadShop' => true,
			'removedArticles' => $postPurchaseAccessState['removedArticles'] ?? [],
			'purchaseRecorded' => $purchaseWasRecorded,
		];

		sf_emit_shop_json_response($payload, 'shopcheckout_json_exit');
	} catch (Throwable $e) {
		if ($db->inTransaction()) {
			$db->rollBack();
		}

		sf_emit_shop_json_response([
			'success' => false,
			'error' => 'shop_purchase_exception',
			'message' => 'Der Shop-Kauf ist fehlgeschlagen.',
			'exception' => $e->getMessage(),
		], 'shopcheckout_json_exit');
	}
}
