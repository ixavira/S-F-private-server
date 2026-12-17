<?php

function sf_get_account_achi_meta(Account $acc): array
{
	$meta = sf_decode_achi_meta_json((string) ($acc->data['achi_meta'] ?? ''));
	if (!empty($meta))
		return $meta;
	if (!isset($acc->achievments) || !is_object($acc->achievments) || !isset($acc->achievments->data) || !is_array($acc->achievments->data)) {
		return [];
	}
	return sf_decode_legacy_achi_meta_slot((string) ($acc->achievments->data[207] ?? ''));
}

function sf_set_account_achi_meta(Account $acc, array $meta): void
{
	if (!isset($acc->achievments) || !is_object($acc->achievments) || !isset($acc->achievments->data) || !is_array($acc->achievments->data)) {
		return;
	}
	if (count($acc->achievments->data) < 208) {
		$acc->achievments->generate();
	}
	if (isset($acc->achievments->data[207]) && is_string($acc->achievments->data[207]) && strpos($acc->achievments->data[207], 'm:') === 0) {
		$acc->achievments->data[207] = 0;
	}
	$acc->data['achi_meta'] = sf_encode_achi_meta_json($meta);
}

function sf_save_account_achi_data(Account $acc): void
{
	if (!isset($acc->achievments) || !is_object($acc->achievments) || !isset($acc->achievments->data) || !is_array($acc->achievments->data)) {
		return;
	}
	if (isset($acc->achievments->data[207]) && is_string($acc->achievments->data[207]) && strpos($acc->achievments->data[207], 'm:') === 0) {
		$acc->achievments->data[207] = 0;
	}
	$newData = implode('/', $acc->achievments->data);
	$achiMeta = (string) ($acc->data['achi_meta'] ?? '');
	try {
		$stmt = $GLOBALS['db']->prepare("UPDATE players SET achiData = ?, achi_meta = ? WHERE ID = ?");
		$stmt->execute([$newData, $achiMeta, (int) $acc->data['ID']]);
	} catch (Throwable $e) {
		$stmt = $GLOBALS['db']->prepare("UPDATE players SET achiData = ? WHERE ID = ?");
		$stmt->execute([$newData, (int) $acc->data['ID']]);
	}
}
