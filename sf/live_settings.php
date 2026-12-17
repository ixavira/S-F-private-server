<?php
/**
 * sf/live_settings.php — values changed from the admin "Game Settings" page.
 *
 * One file for ALL worlds: sf/data/live_settings.json (the sf/ folder is closed to
 * the browser by sf/.htaccess). settings.php keeps the defaults; this file only
 * holds what an admin changed. Delete the JSON file and every value goes back to
 * settings.php.
 *
 *   {
 *     "version": 1,
 *     "settings": { "dailyBeerLimit": 15, ... },      game settings (registry keys)
 *     "shop":     { "tavern.4.price": 6, ... },        web shop prices/amounts
 *     "mystic":   { "mystic.unlock_level": 393, ... }, Mystic Level config
 *     "editors":  ["1:1"],                             "<world>:<player id>" allowed to edit
 *     "updated_at": 0, "updated_by": ""
 *   }
 *
 * Hooks:
 *   · sf/settings.runtime.php  → sf_live_settings_apply()  (before the daily event rotation)
 *   · sf/autoplayer_bootstrap.php → sf_live_settings_apply() (end of settings.php, for the
 *     values settings.php defines after the runtime include, e.g. premium and arena)
 *   · shop/index.php → sf_shop_config()        · sf/godmayhem.php gm_config() → mystic
 */

require_once __DIR__ . '/live_settings_registry.php';

if (!function_exists('sf_live_settings_file')) {

function sf_live_settings_dir(): string { return __DIR__ . '/data'; }
function sf_live_settings_file(): string { return sf_live_settings_dir() . '/live_settings.json'; }
function sf_live_settings_audit_file(): string { return sf_live_settings_dir() . '/live_settings_audit.jsonl'; }
function sf_live_settings_backup_dir(): string { return sf_live_settings_dir() . '/backups'; }

/** Current stored overrides (cached per request; $fresh re-reads the file). */
function sf_live_settings_load(bool $fresh = false): array
{
    static $cache = null;
    if ($cache !== null && !$fresh) return $cache;
    $empty = ['version' => 1, 'settings' => [], 'shop' => [], 'mystic' => [], 'editors' => [], 'updated_at' => 0, 'updated_by' => ''];
    $file = sf_live_settings_file();
    $data = null;
    if (is_file($file)) {
        $raw = @file_get_contents($file);
        $data = is_string($raw) ? json_decode($raw, true) : null;
        if (!is_array($data)) {
            // A broken file must never break the game: log once, use defaults.
            if (function_exists('sf_log_game_event')) sf_log_game_event('live_settings.unreadable', ['file' => $file]);
            $data = null;
        }
    }
    $cache = is_array($data) ? array_merge($empty, $data) : $empty;
    foreach (['settings', 'shop', 'mystic'] as $k) if (!is_array($cache[$k])) $cache[$k] = [];
    if (!is_array($cache['editors'])) $cache['editors'] = [];
    return $cache;
}

/** Cast and clamp one value to its registry type. Returns [ok, value]. */
function sf_live_settings_cast(array $def, $value): array
{
    [, $type, , , $min, $max] = $def + [null, 'string', '', '', null, null];
    switch ($type) {
        case 'bool':
            if (is_bool($value)) return [true, $value];
            $v = strtolower(trim((string) $value));
            if (in_array($v, ['1', 'true', 'on', 'yes'], true)) return [true, true];
            if (in_array($v, ['0', 'false', 'off', 'no', ''], true)) return [true, false];
            return [false, null];
        case 'int':
            $v = is_string($value) ? str_replace([',', ' ', '_'], '', trim($value)) : $value;
            if (!is_numeric($v) || (float) $v != floor((float) $v)) return [false, null];
            $v = (int) $v;
            if ($min !== null && $v < $min) return [false, null];
            if ($max !== null && $v > $max) return [false, null];
            return [true, $v];
        case 'float':
            $v = is_string($value) ? str_replace([',', ' ', '_'], ['.', '', ''], trim($value)) : $value;
            if (!is_numeric($v)) return [false, null];
            $v = (float) $v;
            if ($min !== null && $v < $min) return [false, null];
            if ($max !== null && $v > $max) return [false, null];
            return [true, $v];
        case 'csv':
            $parts = array_values(array_filter(array_map('trim', explode(',', (string) $value)), 'strlen'));
            foreach ($parts as $p) if (!preg_match('/^-?\d+$/', $p)) return [false, null];
            return [true, implode(',', $parts)];
        default:
            $v = (string) $value;
            if (strlen($v) > 2000) return [false, null];
            return [true, $v];
    }
}

/**
 * Apply stored game-setting overrides to the globals.
 * Called twice per request (see header); each key is captured and set once,
 * at the first call where settings.php has already defined it.
 */
function sf_live_settings_apply(): void
{
    $reg = sf_live_settings_registry();
    $data = sf_live_settings_load();
    if (!isset($GLOBALS['__sf_live_base']) || !is_array($GLOBALS['__sf_live_base'])) $GLOBALS['__sf_live_base'] = [];
    if (!isset($GLOBALS['__sf_live_done']) || !is_array($GLOBALS['__sf_live_done'])) $GLOBALS['__sf_live_done'] = [];

    // Rotation flag first: it decides whether the rotation-controlled keys may be set.
    $order = array_keys($reg);
    usort($order, static fn($a, $b) => ($b === 'event_auto_rotate_daily') <=> ($a === 'event_auto_rotate_daily'));

    foreach ($order as $key) {
        if (isset($GLOBALS['__sf_live_done'][$key])) continue;
        $def = $reg[$key];
        $extra = $def[6] ?? [];
        $hasDefault = is_array($extra) && array_key_exists('default', $extra);
        if (!$hasDefault && !array_key_exists($key, $GLOBALS)) continue; // settings.php defines it later
        $GLOBALS['__sf_live_done'][$key] = true;
        $GLOBALS['__sf_live_base'][$key] = array_key_exists($key, $GLOBALS) ? $GLOBALS[$key] : $extra['default'];
        if ($hasDefault && !array_key_exists($key, $GLOBALS)) $GLOBALS[$key] = $extra['default'];

        if (!array_key_exists($key, $data['settings'])) continue;
        if (!empty($extra['rotation']) && !empty($GLOBALS['event_auto_rotate_daily'])) continue;
        [$ok, $val] = sf_live_settings_cast($def, $data['settings'][$key]);
        if ($ok) $GLOBALS[$key] = $val;
    }
}

/** Default value (settings.php / built-in) of a registry key. */
function sf_live_settings_base(string $key)
{
    if (isset($GLOBALS['__sf_live_base']) && array_key_exists($key, $GLOBALS['__sf_live_base'])) return $GLOBALS['__sf_live_base'][$key];
    $def = sf_live_settings_registry()[$key] ?? null;
    if ($def && isset($def[6]['default'])) return $def[6]['default'];
    return $GLOBALS[$key] ?? null;
}

/* ─── Nested arrays (shop prices, Mystic config) ─────────────────────────── */

/** Flatten numeric/bool leaves to "a.b.c" => value. */
function sf_live_flatten(array $a, string $prefix = ''): array
{
    $out = [];
    foreach ($a as $k => $v) {
        $p = $prefix === '' ? (string) $k : $prefix . '.' . $k;
        if (is_array($v)) $out += sf_live_flatten($v, $p);
        elseif (is_int($v) || is_float($v) || is_bool($v)) $out[$p] = $v;
    }
    return $out;
}

/** Apply "a.b.c" => value overrides to an array, only where that numeric/bool leaf exists. */
function sf_live_apply_paths(array $base, array $over): array
{
    foreach ($over as $path => $val) {
        $keys = explode('.', (string) $path);
        $ref = &$base;
        $ok = true;
        foreach ($keys as $k) {
            if (!is_array($ref) || !array_key_exists($k, $ref)) { $ok = false; break; }
            $ref = &$ref[$k];
        }
        if ($ok && !is_array($ref)) {
            if (is_bool($ref)) $ref = (bool) $val;
            elseif (is_int($ref) && is_numeric($val)) $ref = (int) $val;
            elseif (is_float($ref) && is_numeric($val)) $ref = (float) $val;
        }
        unset($ref);
    }
    return $base;
}

/** shop/config.php with admin overrides. */
function sf_shop_config(): array
{
    static $c = null;
    if ($c !== null) return $c;
    $base = require dirname(__DIR__) . '/shop/config.php';
    $GLOBALS['__sf_shop_base'] = $base;
    $c = sf_live_apply_paths($base, sf_live_settings_load()['shop']);
    return $c;
}

/** shop/godmayhem.config.php with admin overrides for the Mystic parts. */
function sf_mystic_config_apply(array $conf): array
{
    $GLOBALS['__sf_mystic_base'] = $conf;
    return sf_live_apply_paths($conf, sf_live_settings_load()['mystic']);
}

/** Which nested paths of the Mystic config are editable. */
function sf_mystic_editable_paths(array $conf): array
{
    $out = [];
    foreach (sf_live_flatten(['mystic' => $conf['mystic'] ?? []]) as $p => $v) $out[$p] = $v;
    foreach (($conf['upgrades'] ?? []) as $k => $u) {
        foreach (['per_level', 'max', 'cost'] as $f) {
            if (isset($u[$f]) && (is_int($u[$f]) || is_float($u[$f]))) $out["upgrades.$k.$f"] = $u[$f];
        }
    }
    return $out;
}

/* ─── Editors ────────────────────────────────────────────────────────────── */

function sf_live_settings_world(): int
{
    return max(1, (int) ($GLOBALS['sfServerNo'] ?? 1));
}

/** "<world>:<id>" of a player on this world. */
function sf_live_settings_editor_tag(array $player): string
{
    return sf_live_settings_world() . ':' . (int) ($player['ID'] ?? 0);
}

/** May this admin change settings? Empty editor list = every admin (until the owner adds IDs). */
function sf_live_settings_can_edit(?array $player): bool
{
    if (!$player || !function_exists('sf_admin_is') || !sf_admin_is($player)) return false;
    $ed = sf_live_settings_load()['editors'];
    return $ed === [] || in_array(sf_live_settings_editor_tag($player), $ed, true);
}

/* ─── Saving ─────────────────────────────────────────────────────────────── */

function sf_live_settings_revision(array $store): string
{
    return hash('sha256', serialize($store));
}

/**
 * Write the whole store atomically (temp file + rename, under a lock), after
 * saving a timestamped backup of the previous file. Keeps the newest 50 backups.
 */
function sf_live_settings_save(array $data, string $by, string $expectedRevision): bool
{
    $dir = sf_live_settings_dir();
    if (!is_dir($dir) && !@mkdir($dir, 0775, true)) return false;
    $bdir = sf_live_settings_backup_dir();
    if (!is_dir($bdir)) @mkdir($bdir, 0775, true);

    $lock = @fopen($dir . '/.lock', 'c');
    if (!$lock) return false;
    if (!flock($lock, LOCK_EX)) { fclose($lock); return false; }
    try {
        // Compare under the write lock, including edits made while the form was open.
        if (!hash_equals(sf_live_settings_revision(sf_live_settings_load(true)), $expectedRevision)) return false;
        $file = sf_live_settings_file();
        if (is_file($file)) {
            @copy($file, $bdir . '/live_settings_' . date('Ymd_His') . '_' . substr(bin2hex(random_bytes(3)), 0, 6) . '.json');
            $all = glob($bdir . '/live_settings_*.json') ?: [];
            sort($all);
            foreach (array_slice($all, 0, max(0, count($all) - 50)) as $old) @unlink($old);
        }
        $data['version'] = 1;
        $data['updated_at'] = time();
        $data['updated_by'] = $by;
        foreach (['settings', 'shop', 'mystic'] as $k) {
            if (!isset($data[$k]) || !is_array($data[$k])) $data[$k] = [];
            ksort($data[$k]);
            if ($data[$k] === []) $data[$k] = new stdClass(); // keep "{}" in JSON
        }
        $json = json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($json === false) return false;
        $tmp = $file . '.tmp' . getmypid();
        if (@file_put_contents($tmp, $json . "\n") === false) return false;
        if (!@rename($tmp, $file)) { @unlink($tmp); return false; }
        sf_live_settings_load(true);
        return true;
    } finally {
        if ($lock) { flock($lock, LOCK_UN); fclose($lock); }
    }
}

/** One line per change, shared by all worlds. */
function sf_live_settings_log(string $by, string $area, string $key, $from, $to): void
{
    $line = json_encode(['t' => time(), 'by' => $by, 'area' => $area, 'key' => $key, 'from' => $from, 'to' => $to], JSON_UNESCAPED_UNICODE);
    @file_put_contents(sf_live_settings_audit_file(), $line . "\n", FILE_APPEND | LOCK_EX);
}

/** Newest log entries first. */
function sf_live_settings_history(int $limit = 200): array
{
    $file = sf_live_settings_audit_file();
    if (!is_file($file)) return [];
    $lines = @file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [];
    $out = [];
    foreach (array_reverse(array_slice($lines, -$limit)) as $l) {
        $r = json_decode($l, true);
        if (is_array($r)) $out[] = $r;
    }
    return $out;
}

function sf_live_settings_backups(): array
{
    $all = glob(sf_live_settings_backup_dir() . '/live_settings_*.json') ?: [];
    rsort($all);
    return $all;
}

}
