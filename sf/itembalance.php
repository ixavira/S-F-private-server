<?php
declare(strict_types=1);

/**
 * Safe rarity-stat audit/repair for wearable items.
 *
 * The generator now guarantees Normal < Epic < Legendary at the same level,
 * but historical rows have no item-level column. Existing items therefore
 * cannot safely be regenerated from the owner's current level. This repair
 * uses only comparisons that are provable inside one owner's same equipment
 * type: every Epic is raised above that owner's strongest Normal, and every
 * Legendary is raised at least 15% above the strongest Normal/Epic reference.
 * No stat is reduced, zero slots and rune values are never filled or changed.
 */

require_once __DIR__ . '/item.php';

const SF_ITEM_STAT_BALANCE_VERSION = 'rarity-v1-20260824';

function sf_item_stat_balance_schema(PDO $db): void
{
	$db->exec(
		"CREATE TABLE IF NOT EXISTS sf_item_stat_repair_runs (
			id INT AUTO_INCREMENT PRIMARY KEY,
			version VARCHAR(32) NOT NULL,
			admin_id INT NOT NULL DEFAULT 0,
			changed_items INT NOT NULL DEFAULT 0,
			changed_fields INT NOT NULL DEFAULT 0,
			status VARCHAR(24) NOT NULL DEFAULT 'applied',
			created_at BIGINT NOT NULL DEFAULT 0,
			rolled_back_at BIGINT NOT NULL DEFAULT 0,
			KEY idx_version_status (version, status),
			KEY idx_created (created_at)
		) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"
	);
	$db->exec(
		"CREATE TABLE IF NOT EXISTS sf_item_stat_repair_rows (
			run_id INT NOT NULL,
			item_id INT NOT NULL,
			owner_id INT NOT NULL,
			rarity TINYINT NOT NULL,
			before_a4 INT NOT NULL,
			before_a5 INT NOT NULL,
			before_a6 INT NOT NULL,
			after_a4 INT NOT NULL,
			after_a5 INT NOT NULL,
			after_a6 INT NOT NULL,
			PRIMARY KEY (run_id, item_id),
			KEY idx_item (item_id)
		) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4"
	);
}

/** 0=Normal, 1=Epic, 2=Legendary. */
function sf_item_stat_rarity(array $row): int
{
	if (Item::isLegendaryShopItemRaw($row)) return 2;
	$itemId = (int) ($row['item_id'] ?? 0);
	$wireId = (($itemId % 65536) + 65536) % 65536;
	return ($wireId % 1000) >= 50 ? 1 : 0;
}

/** @return list<string> Value columns that really contain attributes, never runes. */
function sf_item_stat_value_columns(array $row): array
{
	$columns = [];
	for ($i = 1; $i <= 3; $i++) {
		$attribute = (int) ($row['a' . $i] ?? 0);
		if ($attribute === 6) {
			// Client/Item::setStats reads the all-attributes value from a4.
			$columns['a4'] = true;
		} elseif ($attribute >= 1 && $attribute <= 5) {
			$columns['a' . ($i + 3)] = true;
		}
	}
	return array_keys($columns);
}

function sf_item_stat_peak(array $row): int
{
	$peak = 0;
	foreach (sf_item_stat_value_columns($row) as $column) {
		$peak = max($peak, (int) ($row[$column] ?? 0));
	}
	return $peak;
}

/**
 * @return array{changed_items:int,changed_fields:int,owners:int,scanned:int,changes:list<array<string,mixed>>}
 */
function sf_item_stat_balance_analyze(PDO $db, bool $forUpdate = false): array
{
	$sql = 'SELECT ID, owner, type, item_id, a1, a2, a3, a4, a5, a6
			FROM items
			WHERE MOD(type, 65536) BETWEEN 1 AND 10
			ORDER BY owner, ID' . ($forUpdate ? ' FOR UPDATE' : '');
	$rows = $db->query($sql)->fetchAll(PDO::FETCH_ASSOC) ?: [];

	$normalMax = [];
	$epicMax = [];
	foreach ($rows as $row) {
		$key = (int) $row['owner'] . ':' . (((int) $row['type']) % 65536);
		$peak = sf_item_stat_peak($row);
		if ($peak <= 0) continue;
		$rarity = sf_item_stat_rarity($row);
		if ($rarity === 0) $normalMax[$key] = max((int) ($normalMax[$key] ?? 0), $peak);
		elseif ($rarity === 1) $epicMax[$key] = max((int) ($epicMax[$key] ?? 0), $peak);
	}

	// Legendary comparisons use the Epic values after this same repair.
	$postRepairEpicMax = $epicMax;
	foreach ($normalMax as $key => $peak) {
		if (isset($epicMax[$key])) {
			$postRepairEpicMax[$key] = max((int) $epicMax[$key], (int) $peak + 1);
		}
	}

	$changes = [];
	$changedFields = 0;
	$owners = [];
	foreach ($rows as $row) {
		$rarity = sf_item_stat_rarity($row);
		if ($rarity === 0) continue;
		$columns = sf_item_stat_value_columns($row);
		if (!$columns) continue;

		$key = (int) $row['owner'] . ':' . (((int) $row['type']) % 65536);
		$normal = (int) ($normalMax[$key] ?? 0);
		if ($rarity === 1) {
			$target = $normal > 0 ? $normal + 1 : 0;
		} else {
			$reference = max($normal, (int) ($postRepairEpicMax[$key] ?? 0));
			$target = $reference > 0 ? (int) ceil($reference * 1.15) : 0;
		}
		if ($target <= 0) continue;

		$after = $row;
		$itemFields = 0;
		foreach ($columns as $column) {
			$current = (int) ($row[$column] ?? 0);
			if ($current > 0 && $current < $target) {
				$after[$column] = $target;
				$itemFields++;
			}
		}
		if ($itemFields === 0) continue;

		$changedFields += $itemFields;
		$owners[(int) $row['owner']] = true;
		$changes[] = [
			'item_id' => (int) $row['ID'],
			'owner_id' => (int) $row['owner'],
			'item_type' => ((int) $row['type']) % 65536,
			'rarity' => $rarity,
			'reference_normal' => $normal,
			'target' => $target,
			'before' => ['a4' => (int) $row['a4'], 'a5' => (int) $row['a5'], 'a6' => (int) $row['a6']],
			'after' => ['a4' => (int) $after['a4'], 'a5' => (int) $after['a5'], 'a6' => (int) $after['a6']],
		];
	}

	return [
		'changed_items' => count($changes),
		'changed_fields' => $changedFields,
		'owners' => count($owners),
		'scanned' => count($rows),
		'changes' => $changes,
	];
}

/** @return array{run_id:int,changed_items:int,changed_fields:int,owners:int} */
function sf_item_stat_balance_apply(PDO $db, int $adminId): array
{
	sf_item_stat_balance_schema($db);
	$db->beginTransaction();
	try {
		$report = sf_item_stat_balance_analyze($db, true);
		if ((int) $report['changed_items'] === 0) {
			$db->rollBack();
			return ['run_id' => 0, 'changed_items' => 0, 'changed_fields' => 0, 'owners' => 0];
		}

		$run = $db->prepare('INSERT INTO sf_item_stat_repair_runs
			(version, admin_id, changed_items, changed_fields, status, created_at)
			VALUES (?, ?, 0, 0, \'applied\', ?)');
		$run->execute([SF_ITEM_STAT_BALANCE_VERSION, $adminId, time()]);
		$runId = (int) $db->lastInsertId();
		$backup = $db->prepare('INSERT INTO sf_item_stat_repair_rows
			(run_id,item_id,owner_id,rarity,before_a4,before_a5,before_a6,after_a4,after_a5,after_a6)
			VALUES (?,?,?,?,?,?,?,?,?,?)');
		$update = $db->prepare('UPDATE items SET a4=?,a5=?,a6=?
			WHERE ID=? AND a4=? AND a5=? AND a6=?');

		$changedItems = 0;
		$changedFields = 0;
		foreach ($report['changes'] as $change) {
			$before = $change['before'];
			$after = $change['after'];
			$backup->execute([$runId, $change['item_id'], $change['owner_id'], $change['rarity'],
				$before['a4'], $before['a5'], $before['a6'], $after['a4'], $after['a5'], $after['a6']]);
			$update->execute([$after['a4'], $after['a5'], $after['a6'], $change['item_id'],
				$before['a4'], $before['a5'], $before['a6']]);
			if ($update->rowCount() !== 1) throw new RuntimeException('Item changed during repair: ' . $change['item_id']);
			$changedItems++;
			$changedFields += (int) ($before['a4'] !== $after['a4'])
				+ (int) ($before['a5'] !== $after['a5']) + (int) ($before['a6'] !== $after['a6']);
		}
		$db->prepare('UPDATE sf_item_stat_repair_runs SET changed_items=?,changed_fields=? WHERE id=?')
			->execute([$changedItems, $changedFields, $runId]);
		$db->commit();
		return ['run_id' => $runId, 'changed_items' => $changedItems,
			'changed_fields' => $changedFields, 'owners' => (int) $report['owners']];
	} catch (Throwable $e) {
		if ($db->inTransaction()) $db->rollBack();
		throw $e;
	}
}

/** @return array{id:int,changed_items:int,changed_fields:int,status:string,created_at:int}|null */
function sf_item_stat_balance_last_run(PDO $db): ?array
{
	try {
		$st = $db->prepare('SELECT id,changed_items,changed_fields,status,created_at
			FROM sf_item_stat_repair_runs WHERE version=? ORDER BY id DESC LIMIT 1');
		$st->execute([SF_ITEM_STAT_BALANCE_VERSION]);
		$row = $st->fetch(PDO::FETCH_ASSOC);
		if (!$row) return null;
		return ['id' => (int) $row['id'], 'changed_items' => (int) $row['changed_items'],
			'changed_fields' => (int) $row['changed_fields'], 'status' => (string) $row['status'],
			'created_at' => (int) $row['created_at']];
	} catch (Throwable $e) {
		return null;
	}
}

/** Restore the latest run only when an item still exactly matches our after-image. */
function sf_item_stat_balance_rollback(PDO $db): array
{
	sf_item_stat_balance_schema($db);
	$db->beginTransaction();
	try {
		$st = $db->prepare("SELECT id FROM sf_item_stat_repair_runs
			WHERE version=? AND status='applied' ORDER BY id DESC LIMIT 1 FOR UPDATE");
		$st->execute([SF_ITEM_STAT_BALANCE_VERSION]);
		$runId = (int) ($st->fetchColumn() ?: 0);
		if ($runId <= 0) {
			$db->rollBack();
			return ['run_id' => 0, 'restored' => 0, 'skipped' => 0];
		}
		$rows = $db->prepare('SELECT * FROM sf_item_stat_repair_rows WHERE run_id=? ORDER BY item_id FOR UPDATE');
		$rows->execute([$runId]);
		$restore = $db->prepare('UPDATE items SET a4=?,a5=?,a6=?
			WHERE ID=? AND a4=? AND a5=? AND a6=?');
		$restored = 0; $skipped = 0;
		foreach ($rows->fetchAll(PDO::FETCH_ASSOC) as $row) {
			$restore->execute([(int) $row['before_a4'], (int) $row['before_a5'], (int) $row['before_a6'],
				(int) $row['item_id'], (int) $row['after_a4'], (int) $row['after_a5'], (int) $row['after_a6']]);
			$restore->rowCount() === 1 ? $restored++ : $skipped++;
		}
		$status = $skipped > 0 ? 'rollback_partial' : 'rolled_back';
		$db->prepare('UPDATE sf_item_stat_repair_runs SET status=?,rolled_back_at=? WHERE id=?')
			->execute([$status, time(), $runId]);
		$db->commit();
		return ['run_id' => $runId, 'restored' => $restored, 'skipped' => $skipped];
	} catch (Throwable $e) {
		if ($db->inTransaction()) $db->rollBack();
		throw $e;
	}
}
