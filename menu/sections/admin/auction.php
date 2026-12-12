<?php
/**
 * menu/sections/admin/auction.php — AUCTION HOUSE admin (2026-12)
 * Put a lot up (set piece, legendary item, chest bundle), cancel a lot, see results.
 * Engine: sf/auction.php. Automatic lots and rules: Game Settings → Auction House.
 */

declare(strict_types=1);

require_once dirname(__DIR__, 3) . '/sf/auction.php';
require_once dirname(__DIR__, 3) . '/sf/chests.php';

/** @var PDO $db @var array $player @var string $csrf @var bool $adminPost
 *  @var string $adminMsg @var string $adminErr */

sf_auc_schema($db);
sf_chest_schema($db);
$tn = sf_ew_type_names();

if ($adminPost) {
    $act = (string) ($_POST['act'] ?? '');
    try {
        if ($act === 'create') {
            $what = (string) ($_POST['what'] ?? '');
            $lvl = max(1, (int) ($_POST['lvl'] ?? sf_auc_avg_level($db)));
            $type = max(1, min(10, (int) ($_POST['type'] ?? 1)));
            $qty = max(1, (int) ($_POST['qty'] ?? 1));
            $price = max(1, sf_ew_int($_POST['price'] ?? ''));
            $hours = max(1, min(24 * 14, (int) ($_POST['hours'] ?? 24)));
            $kind = ($_POST['kind'] ?? '') === 'dutch' ? 'dutch' : 'english';
            $tag = !empty($_POST['grand']) ? 'grand' : '';
            sf_sets_load_game_classes();
            $item = null; $chest = null;
            if ($what === 'set') {
                $defs = sf_sets_defs(); $key = (string) array_key_first($defs);
                if (!isset($defs[$key]['pieces'][$type])) throw new RuntimeException('The set has no ' . ($tn[$type] ?? 'such') . ' piece.');
                $item = sf_sets_make_piece($key, $type, $lvl);
            } elseif ($what === 'legendary') {
                $item = Item::genLegendaryItem($type, $lvl, max(1, min(3, (int) ($_POST['cls'] ?? 1))));
            } elseif ($what === 'dragon' || $what === 'war') {
                $chest = [$what, $qty];
            } else throw new RuntimeException('Choose what to sell.');
            $id = sf_auc_create_lot($db, $kind, $item, $chest, $price, $hours, (string) ($_POST['note'] ?? 'Special lot'), $tag);
            sf_admin_audit($db, $player, 'auction.create', $id, ['what' => $what, 'kind' => $kind, 'price' => $price]);
            $adminMsg = 'Lot #' . $id . ' is up.';
        } elseif ($act === 'cancel') {
            $id = (int) ($_POST['lot'] ?? 0);
            if (sf_auc_cancel($db, $id)) { sf_admin_audit($db, $player, 'auction.cancel', $id, []); $adminMsg = 'Lot #' . $id . ' cancelled (the leader got his gold back).'; }
            else $adminErr = 'That lot is not live.';
        } elseif ($act === 'settle') {
            sf_auc_tick($db); $adminMsg = 'Finished auctions were settled and automatic lots refilled.';
        }
    } catch (Throwable $ex) { $adminErr = $ex->getMessage(); }
}

$e = static fn($v): string => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
$lots = $db->query("SELECT * FROM sf_auc_lots ORDER BY status = 'live' DESC, id DESC LIMIT 60")->fetchAll(PDO::FETCH_ASSOC);
$burn = (int) $db->query("SELECT COALESCE(SUM(price),0) FROM sf_auc_lots WHERE status = 'sold'")->fetchColumn();
?>
<h2 style="text-align:left">Auction House</h2>
<p class="hint">Automatic lots, bid step, Dutch price drop, anti-sniping: <a href="?s=admin&amp;p=gamesettings">Game Settings → Auction House</a>.
  Gold removed from the game by auctions: <b><?= number_format($burn) ?></b>. One quest unit right now ≈ <?= number_format(sf_auc_unit($db)) ?> gold (automatic prices use it).</p>
<?php if ($adminMsg !== ''): ?><div class="msg ok"><?= $e($adminMsg) ?></div><?php endif; ?>
<?php if ($adminErr !== ''): ?><div class="msg err"><?= $e($adminErr) ?></div><?php endif; ?>
<div class="panel"><h2 style="text-align:left">Put up a lot</h2>
  <form method="post" class="adm-form" style="max-width:720px"><input type="hidden" name="t" value="<?= $e($csrf) ?>">
    <div><label>What</label><select name="what"><option value="set">Infernal Dragon set piece</option><option value="legendary">Legendary item</option><option value="dragon">Dragon Chests</option><option value="war">War Chests</option></select></div>
    <div><label>Item type (set / legendary)</label><select name="type"><?php foreach ($tn as $k => $n) if ($k <= 10): ?><option value="<?= $k ?>"><?= $e($n) ?></option><?php endif; ?></select></div>
    <div><label>Class (legendary)</label><select name="cls"><option value="1">Warrior</option><option value="2">Mage</option><option value="3">Scout</option></select></div>
    <div><label>Item level</label><input type="number" name="lvl" value="<?= sf_auc_avg_level($db) ?>" min="1"></div>
    <div><label>Chests in the bundle</label><input type="number" name="qty" value="3" min="1"></div>
    <div><label>Kind</label><select name="kind"><option value="english">English (bids)</option><option value="dutch">Dutch (price drops)</option></select></div>
    <div><label>Starting / top price (gold)</label><input type="text" name="price" value="<?= sf_auc_unit($db) * 20 ?>"></div>
    <div><label>Hours</label><input type="number" name="hours" value="24" min="1"></div>
    <div><label>Note</label><input type="text" name="note" value="Special lot"></div>
    <div><label><input type="checkbox" name="grand" value="1"> Show as Grand Auction</label></div>
    <div class="btnrow" style="display:flex;gap:8px"><button type="submit" name="act" value="create">Put up</button><button type="submit" class="ghost" name="act" value="settle">Settle &amp; refill now</button></div>
  </form></div>
<div class="panel"><h2 style="text-align:left">Lots</h2>
  <?php if (!$lots): ?><div class="empty">None yet.</div><?php else: ?>
  <div class="adm-scroll"><table class="adm-tbl"><thead><tr><th>#</th><th>Lot</th><th>Kind</th><th>Price</th><th>Leader / winner</th><th>Bids</th><th>Ends</th><th>Status</th><th></th></tr></thead><tbody>
  <?php foreach ($lots as $l): ?><tr><td><?= (int) $l['id'] ?></td><td><?= $e($l['title']) ?><?= $l['tag'] === 'grand' ? ' 👑' : '' ?></td><td><?= $e($l['kind']) ?></td>
    <td><?= number_format($l['kind'] === 'dutch' && $l['status'] === 'live' ? sf_auc_dutch_price($l) : (int) $l['price']) ?></td><td><?= $e($l['leader_name']) ?></td><td><?= (int) $l['bids'] ?></td>
    <td><?= $e(date('m-d H:i', (int) $l['ends'])) ?></td><td><?= $e($l['status']) ?></td>
    <td><?php if ($l['status'] === 'live'): ?><form method="post"><input type="hidden" name="t" value="<?= $e($csrf) ?>"><input type="hidden" name="lot" value="<?= (int) $l['id'] ?>">
      <button type="submit" class="ghost" name="act" value="cancel" onclick="return confirm('Cancel this lot?')">Cancel</button></form><?php endif; ?></td></tr><?php endforeach; ?>
  </tbody></table></div><?php endif; ?></div>
