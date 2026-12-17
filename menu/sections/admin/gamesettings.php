<?php
/**
 * menu/sections/admin/gamesettings.php — GAME SETTINGS (2026-12)
 *
 * Change server rules without editing files. One store for every world:
 * sf/data/live_settings.json (engine: sf/live_settings.php, list: sf/live_settings_registry.php).
 *
 * Tabs: Game settings · Shop prices · Mystic Level · Editors · History & backups
 * Every admin can look; only the editors (by "<world>:<player id>") can change.
 * While the editor list is empty every admin can change — the page asks the
 * owner to lock it to themselves.
 *
 * ⚠️ CSRF and $adminPost come from the admin shell (menu/sections/admin.php).
 */

declare(strict_types=1);

require_once dirname(__DIR__, 3) . '/sf/live_settings.php';
require_once dirname(__DIR__, 3) . '/sf/godmayhem.php';

/** @var PDO $db @var array $player @var string $csrf @var bool $adminPost
 *  @var string $adminMsg @var string $adminErr */

$reg     = sf_live_settings_registry();
$groups  = sf_live_settings_groups();
$store   = sf_live_settings_load(true);
$canEdit = sf_live_settings_can_edit($player);
$meTag   = sf_live_settings_editor_tag($player);
$by      = $meTag . ' ' . (string) ($player['name'] ?? '?');
$tab     = (string) ($_GET['tab'] ?? 'game');
if (!in_array($tab, ['game', 'shop', 'mystic', 'editors', 'history'], true)) $tab = 'game';
$tabUrl  = static fn(string $t): string => '?s=admin&amp;p=gamesettings&amp;tab=' . $t;

$shopBase   = (function () { sf_shop_config(); return $GLOBALS['__sf_shop_base'] ?? []; })();
$mysticBase = (function () { gm_config(); return $GLOBALS['__sf_mystic_base'] ?? []; })();
$dirOk = (is_dir(sf_live_settings_dir()) && is_writable(sf_live_settings_dir()))
      || (!is_dir(sf_live_settings_dir()) && is_writable(dirname(sf_live_settings_dir())));

$fmtVal = static function ($v): string {
    if (is_bool($v)) return $v ? 'on' : 'off';
    if (is_float($v)) return rtrim(rtrim(number_format($v, 4, '.', ''), '0'), '.');
    if (is_int($v)) return (string) $v;
    return (string) $v;
};
$same = static function ($a, $b): bool {
    if (is_bool($a) || is_bool($b)) return (bool) $a === (bool) $b;
    if (is_numeric($a) && is_numeric($b)) return abs((float) $a - (float) $b) < 1e-9;
    return (string) $a === (string) $b;
};

/* ═══════════════════════════ ACTIONS ═══════════════════════════ */
if ($adminPost) {
    $act = (string) ($_POST['act'] ?? '');
    if (!$canEdit) {
        $adminErr = 'You can view these settings, but only the editors can change them.';
    } elseif (!hash_equals(sf_live_settings_revision($store), (string) ($_POST['revision'] ?? ''))) {
        $adminErr = 'Settings changed since you opened this page. Review the current values and try again.';
    } elseif (!$dirOk) {
        $adminErr = 'The folder sf/data is not writable on the server. Create it and allow PHP to write to it.';
    } else {
        $new = $store;
        $changes = [];

        if ($act === 'save_game') {
            $errors = [];
            $resets = array_flip(array_map('strval', (array) ($_POST['reset'] ?? [])));
            foreach ((array) ($_POST['v'] ?? []) as $key => $raw) {
                $key = (string) $key;
                if (!isset($reg[$key])) continue;
                $def = $reg[$key];
                $base = sf_live_settings_base($key);
                $old = array_key_exists($key, $store['settings']) ? $store['settings'][$key] : null;
                if (isset($resets[$key])) {
                    if ($old !== null) { unset($new['settings'][$key]); $changes[] = ['game', $key, $old, null]; }
                    continue;
                }
                if ($def[1] === 'bool') $raw = ($raw === '1') ? '1' : '0';
                [$ok, $val] = sf_live_settings_cast($def, $raw);
                if (!$ok) {
                    $lim = ($def[4] !== null || $def[5] !== null) ? ' (allowed ' . ($def[4] ?? '…') . ' – ' . ($def[5] ?? '…') . ')' : '';
                    $errors[] = $def[2] . $lim;
                    continue;
                }
                if ($same($val, $base)) {
                    if ($old !== null) { unset($new['settings'][$key]); $changes[] = ['game', $key, $old, null]; }
                } elseif ($old === null || !$same($val, $old)) {
                    $new['settings'][$key] = $val;
                    $changes[] = ['game', $key, $old ?? $base, $val];
                }
            }
            if ($errors) $adminErr = 'Not saved — check these values: ' . implode('; ', $errors) . '.';
        } elseif ($act === 'save_shop' || $act === 'save_mystic') {
            $area = $act === 'save_shop' ? 'shop' : 'mystic';
            $baseFlat = $area === 'shop' ? sf_live_flatten($shopBase) : sf_mystic_editable_paths($mysticBase);
            $errors = [];
            foreach ((array) ($_POST['p'] ?? []) as $path => $raw) {
                $path = (string) $path;
                if (!array_key_exists($path, $baseFlat)) continue;
                $base = $baseFlat[$path];
                $old = $store[$area][$path] ?? null;
                if (is_bool($base)) { $val = ((string) $raw === '1'); }
                else {
                    $clean = str_replace([',', ' ', '_'], '', trim((string) $raw));
                    if (!is_numeric($clean) || (float) $clean < 0) { $errors[] = $path; continue; }
                    $val = is_int($base) ? (int) $clean : (float) $clean;
                    if (is_int($base) && (float) $clean != floor((float) $clean)) { $errors[] = $path; continue; }
                }
                if ($same($val, $base)) {
                    if ($old !== null) { unset($new[$area][$path]); $changes[] = [$area, $path, $old, null]; }
                } elseif ($old === null || !$same($val, $old)) {
                    $new[$area][$path] = $val;
                    $changes[] = [$area, $path, $old ?? $base, $val];
                }
            }
            if ($errors) $adminErr = 'Not saved — these need a whole number of 0 or more: ' . implode(', ', array_slice($errors, 0, 8)) . '.';
        } elseif ($act === 'editor_add' || $act === 'editor_lock_me') {
            $tag = $act === 'editor_lock_me' ? $meTag : trim((string) ($_POST['tag'] ?? ''));
            if ($act === 'editor_add' && preg_match('/^\d+$/', $tag)) $tag = sf_live_settings_world() . ':' . $tag;
            if (!preg_match('/^\d{1,4}:\d{1,10}$/', $tag)) {
                $adminErr = 'Write the editor as world:player-id (for example 1:15), or just the player ID for this world.';
            } else {
                $eds = $new['editors'];
                // First editor added by someone else? Add the current admin too, so nobody locks themselves out.
                if ($eds === [] && $tag !== $meTag) $eds[] = $meTag;
                if (!in_array($tag, $eds, true)) { $eds[] = $tag; $changes[] = ['editors', $tag, null, 'added']; }
                $new['editors'] = array_values(array_unique($eds));
            }
        } elseif ($act === 'editor_remove') {
            $tag = (string) ($_POST['tag'] ?? '');
            $eds = array_values(array_filter($new['editors'], static fn($t) => $t !== $tag));
            if ($eds !== [] && !in_array($meTag, $eds, true)) {
                $adminErr = 'You cannot remove yourself while other editors remain — ask another editor.';
            } elseif (count($eds) !== count($new['editors'])) {
                $new['editors'] = $eds;
                $changes[] = ['editors', $tag, 'editor', null];
            }
        } elseif ($act === 'restore_backup') {
            $name = basename((string) ($_POST['file'] ?? ''));
            $path = sf_live_settings_backup_dir() . '/' . $name;
            $raw  = (preg_match('/^live_settings_[\w]+\.json$/', $name) && is_file($path)) ? json_decode((string) file_get_contents($path), true) : null;
            if (!is_array($raw)) {
                $adminErr = 'Backup not found or unreadable.';
            } else {
                $raw['editors'] = $store['editors']; // a restore never changes who may edit
                $new = array_merge($new, array_intersect_key($raw, array_flip(['settings', 'shop', 'mystic'])));
                foreach (['settings', 'shop', 'mystic'] as $k) $new[$k] = is_array($new[$k]) ? $new[$k] : [];
                $changes[] = ['backup', $name, null, 'restored'];
            }
        } elseif ($act === 'import') {
            $raw = json_decode((string) ($_POST['json'] ?? ''), true);
            if (!is_array($raw)) {
                $adminErr = 'That is not valid JSON.';
            } else {
                $bad = 0;
                $imp = ['settings' => [], 'shop' => [], 'mystic' => []];
                foreach ((array) ($raw['settings'] ?? []) as $k => $v) {
                    if (!isset($reg[$k])) { $bad++; continue; }
                    [$ok, $val] = sf_live_settings_cast($reg[$k], is_bool($v) ? ($v ? '1' : '0') : $v);
                    $ok ? $imp['settings'][$k] = $val : $bad++;
                }
                $sf = sf_live_flatten($shopBase);
                foreach ((array) ($raw['shop'] ?? []) as $k => $v) { if (array_key_exists($k, $sf) && is_scalar($v)) $imp['shop'][$k] = $v; else $bad++; }
                $mf = sf_mystic_editable_paths($mysticBase);
                foreach ((array) ($raw['mystic'] ?? []) as $k => $v) { if (array_key_exists($k, $mf) && is_scalar($v)) $imp['mystic'][$k] = $v; else $bad++; }
                $new = array_merge($new, $imp);
                $changes[] = ['import', 'json', null, count($imp['settings']) + count($imp['shop']) + count($imp['mystic']) . ' values'];
                if ($bad) $adminMsg = $bad . ' unknown or invalid value(s) were skipped. ';
            }
        } elseif ($act === 'reset_all') {
            if ((string) ($_POST['confirm'] ?? '') !== 'RESET') {
                $adminErr = 'Type RESET to confirm.';
            } else {
                $new['settings'] = []; $new['shop'] = []; $new['mystic'] = [];
                $changes[] = ['reset', 'all', null, 'settings.php'];
            }
        }

        if ($adminErr === '' && $changes) {
            if (sf_live_settings_save($new, $by, sf_live_settings_revision($store))) {
                foreach ($changes as [$area, $key, $from, $to]) sf_live_settings_log($by, $area, (string) $key, $from, $to);
                sf_admin_audit($db, $player, 'settings.' . $act, 0, ['changes' => array_slice($changes, 0, 50)]);
                $adminMsg .= count($changes) . ' change(s) saved. They apply to every world on the next request.';
                $store = sf_live_settings_load(true);
                $canEdit = sf_live_settings_can_edit($player);
            } else {
                $adminErr = 'Save failed or another editor changed the settings. Reload and retry. Check sf/data write permissions if this continues.';
            }
        } elseif ($adminErr === '' && $adminMsg === '') {
            $adminMsg = 'Nothing changed.';
        }
    }
}

$revision = sf_live_settings_revision($store);
$changedCount = count($store['settings']) + count($store['shop']) + count($store['mystic']);
?>
<style>
.gs-top{display:flex;flex-wrap:wrap;gap:12px;align-items:center;justify-content:space-between;margin-bottom:16px}
.gs-tabs{display:flex;flex-wrap:wrap;gap:8px}
.gf-page .gs-tabs a{padding:6px 12px;border-radius:9999px;font-size:12px;font-weight:500;background:rgba(30,41,59,.8);border:1px solid rgba(51,65,85,.6);color:var(--s300)}
.gf-page .gs-tabs a.on,.gf-page .gs-tabs a:hover{background:rgba(88,28,135,.4);border-color:rgba(168,85,247,.6);color:var(--purple300)}
.gs-badge{display:inline-block;padding:1px 8px;border-radius:9999px;font-size:11px;font-weight:700;background:rgba(69,26,3,.4);border:1px solid rgba(245,158,11,.5);color:var(--amber400)}
.gs-badge.green{background:rgba(6,78,59,.4);border-color:rgba(16,185,129,.4);color:var(--emerald400)}
.gs-badge.grey{background:rgba(30,41,59,.8);border-color:rgba(71,85,105,.6);color:var(--s400)}
.gs-search{min-width:260px;max-width:360px}
.gs-group{margin-bottom:20px}
.gs-group>h2{text-align:left;margin:0 0 10px;letter-spacing:.1em;font-size:14px}
.gs-row{display:grid;grid-template-columns:minmax(0,1.3fr) minmax(170px,.8fr) minmax(0,.7fr);gap:14px;align-items:center;padding:10px 12px;border-radius:10px;border:1px solid transparent}
.gs-row:nth-child(odd){background:rgba(30,41,59,.3)}
.gs-row.changed{border-color:rgba(245,158,11,.35);background:rgba(69,26,3,.18)}
.gs-row b{font-size:14px;color:var(--s200)}
.gs-row code{font-size:11px;color:var(--s500)}
.gs-help{font-size:12px;color:var(--s400);line-height:1.5;margin-top:2px}
.gs-def{font-size:12px;color:var(--s400)}
.gs-def label{display:inline-flex;align-items:center;gap:6px;margin:6px 0 0;text-transform:none;font-size:12px;color:var(--s400)}
.gs-save{display:flex;justify-content:flex-end;gap:10px;margin-top:10px}
.gs-tbl td,.gs-tbl th{text-align:left}
.gs-tbl input{max-width:160px}
.gs-tbl tr.changed td{background:rgba(69,26,3,.18)}
.gs-note{padding:12px 16px;border-radius:12px;margin-bottom:16px;font-size:14px;background:rgba(30,41,59,.4);border:1px solid rgba(51,65,85,.5);color:var(--s300)}
.gs-note.warn{background:rgba(69,26,3,.3);border-color:rgba(245,158,11,.4);color:var(--amber300)}
.gs-ro input,.gs-ro select,.gs-ro button{pointer-events:none;opacity:.6}
@media(max-width:760px){.gs-row{grid-template-columns:1fr}}
</style>

<div class="gs-top">
  <nav class="gs-tabs">
    <a class="<?= $tab === 'game' ? 'on' : '' ?>" href="<?= $tabUrl('game') ?>">Game settings</a>
    <a class="<?= $tab === 'shop' ? 'on' : '' ?>" href="<?= $tabUrl('shop') ?>">Shop prices</a>
    <a class="<?= $tab === 'mystic' ? 'on' : '' ?>" href="<?= $tabUrl('mystic') ?>">Mystic Level</a>
    <a class="<?= $tab === 'editors' ? 'on' : '' ?>" href="<?= $tabUrl('editors') ?>">Editors</a>
    <a class="<?= $tab === 'history' ? 'on' : '' ?>" href="<?= $tabUrl('history') ?>">History &amp; backups</a>
  </nav>
  <div>
    <span class="gs-badge <?= $changedCount ? '' : 'grey' ?>"><?= (int) $changedCount ?> value(s) changed from settings.php</span>
    <span class="gs-badge <?= $canEdit ? 'green' : 'grey' ?>"><?= $canEdit ? 'You can edit' : 'View only' ?></span>
  </div>
</div>

<?php if ($adminMsg !== ''): ?><div class="msg ok" role="status"><?= e($adminMsg) ?></div><?php endif; ?>
<?php if ($adminErr !== ''): ?><div class="msg err" role="alert"><?= e($adminErr) ?></div><?php endif; ?>
<?php if (!$dirOk): ?><div class="gs-note warn">⚠️ PHP cannot write to <code>sf/data/</code>. Create the folder and give it write permission, otherwise nothing can be saved.</div><?php endif; ?>
<?php if ($store['editors'] === []): ?>
  <div class="gs-note warn">⚠️ <b>Every admin can change these settings right now.</b> Lock editing to yourself on the
    <a href="<?= $tabUrl('editors') ?>">Editors</a> tab. Other admins will still be able to look.</div>
<?php endif; ?>

<?php /* ═══════════════════════ GAME SETTINGS ═══════════════════════ */ ?>
<?php if ($tab === 'game'):
    $rotOn = !empty($GLOBALS['event_auto_rotate_daily']); ?>
  <p class="hint" style="margin-bottom:14px">Changes apply to <b>every world</b> on the next request — no file edit, no restart.
    Setting a value back to its default removes the change. Defaults come from <code>settings.php</code>.</p>
  <input type="search" class="gs-search" placeholder="Search settings…" data-gs-search aria-label="Search settings" style="margin-bottom:18px">
  <?php foreach ($groups as $gKey => $gLabel):
      $keys = array_keys(array_filter($reg, static fn($d) => $d[0] === $gKey));
      if (!$keys) continue; ?>
    <form method="post" class="panel gs-group<?= $canEdit ? '' : ' gs-ro' ?>" data-gs-group
          onsubmit="return gsConfirm(this)">
      <input type="hidden" name="t" value="<?= e($csrf) ?>"><input type="hidden" name="revision" value="<?= $revision ?>">
      <input type="hidden" name="act" value="save_game">
      <h2><?= e($gLabel) ?></h2>
      <?php foreach ($keys as $key):
          $d = $reg[$key];
          [, $type, $label, $help] = $d;
          $extra = $d[6] ?? [];
          $base = sf_live_settings_base($key);
          $isSet = array_key_exists($key, $store['settings']);
          $cur = $isSet ? $store['settings'][$key] : $base;
          $locked = !empty($extra['rotation']) && $rotOn; ?>
        <div class="gs-row<?= $isSet ? ' changed' : '' ?>" data-gs-row data-gs-text="<?= e(strtolower($label . ' ' . $key . ' ' . $help)) ?>">
          <div>
            <b><?= e($label) ?></b> <?= !empty($extra['warn']) ? '<span class="gs-badge" title="Big effect — asks for confirmation">!</span>' : '' ?>
            <div><code><?= e($key) ?></code></div>
            <?php if ($help !== ''): ?><div class="gs-help"><?= e($help) ?></div><?php endif; ?>
            <?php if ($locked): ?><div class="gs-help" style="color:var(--amber300)">Set by the daily event rotation. Turn off “Change the event every day” to set it by hand.</div><?php endif; ?>
          </div>
          <div>
            <?php if ($type === 'bool'): ?>
              <select name="v[<?= e($key) ?>]" data-orig="<?= $cur ? '1' : '0' ?>" <?= !empty($extra['warn']) ? 'data-warn' : '' ?> <?= $locked ? 'disabled' : '' ?>>
                <option value="1" <?= $cur ? 'selected' : '' ?>>On</option>
                <option value="0" <?= !$cur ? 'selected' : '' ?>>Off</option>
              </select>
            <?php else: ?>
              <input type="text" name="v[<?= e($key) ?>]" value="<?= e($fmtVal($cur)) ?>" data-orig="<?= e($fmtVal($cur)) ?>"
                     <?= in_array($type, ['int', 'float'], true) ? 'inputmode="decimal"' : '' ?> <?= !empty($extra['warn']) ? 'data-warn' : '' ?>
                     <?= $locked ? 'disabled' : '' ?> aria-label="<?= e($label) ?>">
            <?php endif; ?>
          </div>
          <div class="gs-def">
            Default: <b><?= e($fmtVal($base)) ?></b>
            <?php if ($d[4] !== null || $d[5] !== null): ?><br>Allowed: <?= e((string) ($d[4] ?? '…')) ?> – <?= e((string) ($d[5] ?? '…')) ?><?php endif; ?>
            <?php if ($isSet): ?><br><label><input type="checkbox" name="reset[]" value="<?= e($key) ?>"> back to default</label><?php endif; ?>
          </div>
        </div>
      <?php endforeach; ?>
      <?php if ($canEdit): ?><div class="gs-save"><button type="submit">Save <?= e($gLabel) ?></button></div><?php endif; ?>
    </form>
  <?php endforeach; ?>
<?php endif; ?>

<?php /* ═══════════════════════ SHOP / MYSTIC ═══════════════════════ */ ?>
<?php if ($tab === 'shop' || $tab === 'mystic'):
    $area = $tab;
    if ($area === 'shop') {
        $flat = sf_live_flatten($shopBase);
        $intro = 'Prices and amounts of the web shop (<code>shop/config.php</code>). Prices are in mushrooms unless the page says otherwise.';
        $ctx = static function (string $path) use ($shopBase): string {
            $parts = explode('.', $path);
            array_pop($parts);
            $node = $shopBase;
            foreach ($parts as $p) { $node = $node[$p] ?? null; if (!is_array($node)) return ''; }
            $bits = [];
            foreach (['label', 'kind', 'name', 'title', 'type'] as $f) if (isset($node[$f]) && is_string($node[$f])) $bits[] = $node[$f];
            return implode(' · ', $bits);
        };
    } else {
        $flat = sf_mystic_editable_paths($mysticBase);
        $intro = 'Mystic Level rules and the bonus table. <b>max</b> = highest bonus, <b>per_level</b> = bonus per upgrade, <b>cost</b> = points per upgrade.';
        $ctx = static function (string $path) use ($mysticBase): string {
            $p = explode('.', $path);
            if ($p[0] === 'upgrades') return (string) ($mysticBase['upgrades'][$p[1]]['label'] ?? $p[1]);
            return 'Mystic rules';
        };
    }
    $sections = [];
    foreach ($flat as $path => $v) $sections[explode('.', $path)[0] . ($area === 'mystic' && str_starts_with($path, 'upgrades.') ? '' : '')][$path] = $v;
?>
  <p class="hint" style="margin-bottom:14px"><?= $intro ?> A value equal to the default removes the change.</p>
  <input type="search" class="gs-search" placeholder="Search…" data-gs-search aria-label="Search" style="margin-bottom:18px">
  <?php foreach ($sections as $sec => $rows): ?>
    <form method="post" class="panel gs-group<?= $canEdit ? '' : ' gs-ro' ?>" data-gs-group onsubmit="return gsConfirm(this)">
      <input type="hidden" name="t" value="<?= e($csrf) ?>"><input type="hidden" name="revision" value="<?= $revision ?>">
      <input type="hidden" name="act" value="save_<?= e($area) ?>">
      <h2><?= e(ucwords(str_replace('_', ' ', (string) $sec))) ?></h2>
      <div class="adm-scroll">
      <table class="gs-tbl">
        <thead><tr><th>Item</th><th>Field</th><th>Value</th><th>Default</th></tr></thead>
        <tbody>
        <?php foreach ($rows as $path => $base):
            $isSet = array_key_exists($path, $store[$area]);
            $cur = $isSet ? $store[$area][$path] : $base;
            $field = substr($path, strrpos($path, '.') + 1); ?>
          <tr class="<?= $isSet ? 'changed' : '' ?>" data-gs-row data-gs-text="<?= e(strtolower($path . ' ' . $ctx($path))) ?>">
            <td><b style="color:var(--s200)"><?= e($ctx($path) ?: $path) ?></b><br><code style="font-size:11px;color:var(--s500)"><?= e($path) ?></code></td>
            <td><?= e($field) ?></td>
            <td>
              <?php if (is_bool($base)): ?>
                <select name="p[<?= e($path) ?>]" data-orig="<?= $cur ? '1' : '0' ?>"><option value="1" <?= $cur ? 'selected' : '' ?>>On</option><option value="0" <?= !$cur ? 'selected' : '' ?>>Off</option></select>
              <?php else: ?>
                <input type="text" inputmode="decimal" name="p[<?= e($path) ?>]" value="<?= e($fmtVal($cur)) ?>" data-orig="<?= e($fmtVal($cur)) ?>" aria-label="<?= e($path) ?>">
              <?php endif; ?>
            </td>
            <td><?= e($fmtVal($base)) ?></td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table>
      </div>
      <?php if ($canEdit): ?><div class="gs-save"><button type="submit">Save <?= e(str_replace('_', ' ', (string) $sec)) ?></button></div><?php endif; ?>
    </form>
  <?php endforeach; ?>
<?php endif; ?>

<?php /* ═══════════════════════ EDITORS ═══════════════════════ */ ?>
<?php if ($tab === 'editors'): ?>
  <div class="panel">
    <h2 style="text-align:left">Who can change settings</h2>
    <p class="hint">Editors are written as <b>world:player-id</b> because player IDs are different on each world.
      You are <b><?= e($meTag) ?></b> (world <?= sf_live_settings_world() ?>, ID <?= (int) $player['ID'] ?>).
      Every admin can always look at the settings.</p>
    <?php if ($store['editors'] === []): ?>
      <div class="gs-note warn" style="margin-top:12px">No editors yet — every admin can change settings.</div>
      <?php if ($canEdit): ?>
        <form method="post" style="margin-top:8px"><input type="hidden" name="t" value="<?= e($csrf) ?>"><input type="hidden" name="revision" value="<?= $revision ?>">
          <button type="submit" name="act" value="editor_lock_me">Only I can edit (<?= e($meTag) ?>)</button></form>
      <?php endif; ?>
    <?php else: ?>
      <table class="gs-tbl" style="margin-top:12px"><thead><tr><th>Editor</th><th></th></tr></thead><tbody>
      <?php foreach ($store['editors'] as $tag): ?>
        <tr><td><b><?= e($tag) ?></b> <?= $tag === $meTag ? '<span class="gs-badge green">you</span>' : '' ?></td>
          <td style="text-align:right"><?php if ($canEdit): ?>
            <form method="post" style="display:inline"><input type="hidden" name="t" value="<?= e($csrf) ?>"><input type="hidden" name="revision" value="<?= $revision ?>"><input type="hidden" name="tag" value="<?= e($tag) ?>">
              <button type="submit" class="ghost" name="act" value="editor_remove" onclick="return confirm('Remove <?= e($tag) ?> as editor?')">Remove</button></form>
          <?php endif; ?></td></tr>
      <?php endforeach; ?>
      </tbody></table>
    <?php endif; ?>
    <?php if ($canEdit): ?>
      <form method="post" class="adm-form" style="margin-top:16px;max-width:520px"><input type="hidden" name="t" value="<?= e($csrf) ?>"><input type="hidden" name="revision" value="<?= $revision ?>">
        <div><label>Add editor (world:id, or ID on this world)</label><input type="text" name="tag" placeholder="1:15" required></div>
        <div><button type="submit" name="act" value="editor_add">Add</button></div>
      </form>
    <?php endif; ?>
  </div>
<?php endif; ?>

<?php /* ═══════════════════════ HISTORY & BACKUPS ═══════════════════════ */ ?>
<?php if ($tab === 'history'):
    $hist = sf_live_settings_history(200);
    $baks = sf_live_settings_backups(); ?>
  <div class="panel">
    <h2 style="text-align:left">Recent changes (all worlds)</h2>
    <?php if (!$hist): ?><div class="empty">No changes yet.</div><?php else: ?>
    <div class="adm-scroll"><table class="gs-tbl"><thead><tr><th>When</th><th>Who</th><th>Area</th><th>Setting</th><th>From</th><th>To</th></tr></thead><tbody>
      <?php foreach ($hist as $h): ?>
        <tr><td><?= e(date('Y-m-d H:i', (int) ($h['t'] ?? 0))) ?></td><td><?= e((string) ($h['by'] ?? '')) ?></td><td><?= e((string) ($h['area'] ?? '')) ?></td>
          <td><code><?= e((string) ($h['key'] ?? '')) ?></code></td>
          <td><?= e($h['from'] === null ? '—' : $fmtVal($h['from'])) ?></td><td><?= e($h['to'] === null ? 'default' : $fmtVal($h['to'])) ?></td></tr>
      <?php endforeach; ?>
    </tbody></table></div>
    <?php endif; ?>
  </div>

  <div class="panel">
    <h2 style="text-align:left">Backups</h2>
    <p class="hint">A copy is saved before every change (newest 50 are kept). Restoring does not change the editor list.</p>
    <?php if (!$baks): ?><div class="empty">No backups yet.</div><?php else: ?>
      <table class="gs-tbl" style="margin-top:10px"><tbody>
      <?php foreach (array_slice($baks, 0, 20) as $b): $bn = basename($b); ?>
        <tr><td><code><?= e($bn) ?></code></td><td><?= e(date('Y-m-d H:i:s', (int) @filemtime($b))) ?></td>
          <td style="text-align:right"><?php if ($canEdit): ?><form method="post" style="display:inline"><input type="hidden" name="t" value="<?= e($csrf) ?>"><input type="hidden" name="revision" value="<?= $revision ?>"><input type="hidden" name="file" value="<?= e($bn) ?>">
            <button type="submit" class="ghost" name="act" value="restore_backup" onclick="return confirm('Restore this backup? Current values are backed up first.')">Restore</button></form><?php endif; ?></td></tr>
      <?php endforeach; ?>
      </tbody></table>
    <?php endif; ?>
  </div>

  <div class="panel">
    <h2 style="text-align:left">Export / import</h2>
    <p class="hint">Copy this to keep your changes, or paste a saved copy below to load it.</p>
    <textarea readonly rows="8" style="font-family:monospace;font-size:12px;margin-top:10px"><?= e((string) json_encode(['settings' => $store['settings'] ?: new stdClass(), 'shop' => $store['shop'] ?: new stdClass(), 'mystic' => $store['mystic'] ?: new stdClass()], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)) ?></textarea>
    <?php if ($canEdit): ?>
      <form method="post" style="margin-top:12px"><input type="hidden" name="t" value="<?= e($csrf) ?>"><input type="hidden" name="revision" value="<?= $revision ?>">
        <textarea name="json" rows="5" placeholder='{"settings":{...},"shop":{...},"mystic":{...}}' style="font-family:monospace;font-size:12px"></textarea>
        <div class="gs-save"><button type="submit" name="act" value="import" onclick="return confirm('Load these values? Values not in the paste stay as they are.')">Import</button></div>
      </form>
      <form method="post" class="adm-form" style="margin-top:18px;max-width:520px"><input type="hidden" name="t" value="<?= e($csrf) ?>"><input type="hidden" name="revision" value="<?= $revision ?>">
        <div><label>Type RESET to remove every change</label><input type="text" name="confirm" autocomplete="off"></div>
        <div><button type="submit" class="danger" name="act" value="reset_all">Back to settings.php</button></div>
      </form>
    <?php endif; ?>
  </div>
<?php endif; ?>

<script>
(function () {
  var box = document.querySelector('[data-gs-search]');
  if (box) box.addEventListener('input', function () {
    var q = box.value.trim().toLowerCase();
    document.querySelectorAll('[data-gs-group]').forEach(function (g) {
      var any = false;
      g.querySelectorAll('[data-gs-row]').forEach(function (r) {
        var hit = !q || (r.getAttribute('data-gs-text') || '').indexOf(q) !== -1;
        r.style.display = hit ? '' : 'none';
        if (hit) any = true;
      });
      g.style.display = any ? '' : 'none';
    });
  });
})();
function gsConfirm(form) {
  var warn = [];
  form.querySelectorAll('[data-warn]').forEach(function (el) {
    if (String(el.value) !== String(el.getAttribute('data-orig'))) {
      var row = el.closest('[data-gs-row]');
      warn.push(row ? row.querySelector('b').textContent : el.name);
    }
  });
  return !warn.length || confirm('These settings have a big effect:\n\n• ' + warn.join('\n• ') + '\n\nSave anyway?');
}
</script>
