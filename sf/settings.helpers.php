<?php

if (defined('SF_SETTINGS_HELPERS_INCLUDED')) {
    return;
}

define('SF_SETTINGS_HELPERS_INCLUDED', true);

function sf_parse_time_to_unix($value, string $timezoneId): int
{
    if ($value === null) {
        return 0;
    }

    if (is_int($value)) {
        return $value;
    }

    if (is_float($value)) {
        return (int)$value;
    }

    $raw = trim((string)$value);
    if ($raw === '' || $raw === '0') {
        return 0;
    }

    if (preg_match('/^-?\d+$/', $raw)) {
        return (int)$raw;
    }

    try {
        $tz = new DateTimeZone($timezoneId);
    } catch (Exception $e) {
        $tz = new DateTimeZone('UTC');
    }

    $raw = str_replace('T', ' ', $raw);

    foreach (['Y-m-d H:i:s', 'Y-m-d H:i', 'Y-m-d'] as $format) {
        $dt = DateTimeImmutable::createFromFormat($format, $raw, $tz);
        $errors = DateTimeImmutable::getLastErrors();
        if (
            $dt instanceof DateTimeImmutable &&
            (
                $errors === false ||
                (
                    ($errors['warning_count'] ?? 0) === 0 &&
                    ($errors['error_count'] ?? 0) === 0
                )
            )
        ) {
            return $dt->getTimestamp();
        }
    }

    try {
        return (new DateTimeImmutable($raw, $tz))->getTimestamp();
    } catch (Exception $e) {
        return 0;
    }
}

function sf_get_event_presets(): array
{
    return [
        'set_event_0' => ['currEvent' => 0, 'currSpecialSub' => 0, 'xpbonus' => 1, 'goldbonus' => 1, 'epicbonus' => 30, 'skipAdventureTravel' => false],
        'set_event_10' => ['currEvent' => 10, 'currSpecialSub' => 739, 'xpbonus' => 2, 'goldbonus' => 5, 'epicbonus' => 60, 'skipAdventureTravel' => false],
        'set_event_17' => ['currEvent' => 17, 'currSpecialSub' => 3671, 'xpbonus' => 2, 'goldbonus' => 5, 'epicbonus' => 60, 'skipAdventureTravel' => false],
        'set_event_22' => ['currEvent' => 22, 'currSpecialSub' => 85649, 'xpbonus' => 2, 'goldbonus' => 1, 'epicbonus' => 60, 'skipAdventureTravel' => false],
        'set_event_27' => ['currEvent' => 27, 'currSpecialSub' => 1663, 'xpbonus' => 2, 'goldbonus' => 1, 'epicbonus' => 30, 'skipAdventureTravel' => false],
        'set_event_31' => ['currEvent' => 31, 'currSpecialSub' => 1055, 'xpbonus' => 2, 'goldbonus' => 5, 'epicbonus' => 30, 'skipAdventureTravel' => false],
        'set_event_100' => ['currEvent' => 100, 'currSpecialSub' => 1, 'xpbonus' => 2, 'goldbonus' => 1, 'epicbonus' => 30, 'skipAdventureTravel' => false],
        'set_event_1001' => ['currEvent' => 100, 'currSpecialSub' => 1153, 'xpbonus' => 2, 'goldbonus' => 1, 'epicbonus' => 30, 'skipAdventureTravel' => false],
        'set_event_101' => ['currEvent' => 101, 'currSpecialSub' => 2820, 'xpbonus' => 1, 'goldbonus' => 1, 'epicbonus' => 60, 'skipAdventureTravel' => false],
        'set_event_102' => ['currEvent' => 102, 'currSpecialSub' => 42, 'xpbonus' => 1, 'goldbonus' => 5, 'epicbonus' => 30, 'skipAdventureTravel' => false],
        'set_event_103' => ['currEvent' => 103, 'currSpecialSub' => 33564, 'xpbonus' => 1, 'goldbonus' => 1, 'epicbonus' => 60, 'skipAdventureTravel' => false],
        'set_event_104' => ['currEvent' => 104, 'currSpecialSub' => 41495, 'xpbonus' => 2, 'goldbonus' => 5, 'epicbonus' => 60, 'skipAdventureTravel' => true],
        'set_event_105' => ['currEvent' => 105, 'currSpecialSub' => 17154, 'xpbonus' => 1, 'goldbonus' => 5, 'epicbonus' => 60, 'skipAdventureTravel' => false],
        'set_event_11' => ['currEvent' => 11, 'currSpecialSub' => 22786, 'xpbonus' => 1, 'goldbonus' => 5, 'epicbonus' => 60, 'skipAdventureTravel' => false],
        'set_event_12' => ['currEvent' => 12, 'currSpecialSub' => 41820, 'xpbonus' => 1, 'goldbonus' => 1, 'epicbonus' => 60, 'skipAdventureTravel' => true],
        'set_event_14' => ['currEvent' => 14, 'currSpecialSub' => 8711, 'xpbonus' => 2, 'goldbonus' => 5, 'epicbonus' => 60, 'skipAdventureTravel' => true],
        'set_event_15' => ['currEvent' => 15, 'currSpecialSub' => 131690, 'xpbonus' => 1, 'goldbonus' => 5, 'epicbonus' => 60, 'skipAdventureTravel' => false],
        'set_event_25' => ['currEvent' => 25, 'currSpecialSub' => 84245, 'xpbonus' => 2, 'goldbonus' => 1, 'epicbonus' => 30, 'skipAdventureTravel' => false],
        'set_event_26' => ['currEvent' => 8, 'currSpecialSub' => 33628, 'xpbonus' => 1, 'goldbonus' => 1, 'epicbonus' => 30, 'skipAdventureTravel' => false],
    ];
}

function sf_get_daily_event_rotation_order(): array
{
    return [
        'set_event_10',
        'set_event_17',
        'set_event_22',
        'set_event_27',
        'set_event_31',
        'set_event_100',
        'set_event_1001',
        'set_event_101',
        'set_event_102',
        'set_event_103',
        'set_event_104',
        'set_event_105',
        'set_event_11',
        'set_event_12',
        'set_event_14',
        'set_event_15',
        'set_event_25',
        'set_event_26',
    ];
}

function sf_apply_event_preset_runtime(array $preset): void
{
    global $currEvent, $currSpecialSub, $xpbonus, $goldbonus, $epicbonus, $skipAdventureTravel;

    $currEvent = (int)$preset['currEvent'];
    $currSpecialSub = (int)$preset['currSpecialSub'];
    $xpbonus = (int)$preset['xpbonus'];
    $goldbonus = (int)$preset['goldbonus'];
    $epicbonus = (int)$preset['epicbonus'];
    $skipAdventureTravel = !empty($preset['skipAdventureTravel']);
}

function sf_write_settings_values(array $updates, ?string $settingsFile = null): bool
{
    $settingsFile = $settingsFile ?: (defined('SF_SETTINGS_FILE') ? SF_SETTINGS_FILE : dirname(__DIR__) . DIRECTORY_SEPARATOR . 'settings.php');
    $settingsContent = @file_get_contents($settingsFile);
    if ($settingsContent === false) {
        return false;
    }

    $patterns = [];
    $replacements = [];

    foreach ($updates as $name => $value) {
        if (is_bool($value)) {
            $literal = $value ? 'true' : 'false';
        } elseif (is_int($value) || is_float($value)) {
            $literal = (string)$value;
        } else {
            $literal = "'" . str_replace(['\\', "'"], ['\\\\', "\\'"], (string)$value) . "'";
        }

        $patterns[] = '/\\$' . preg_quote((string)$name, '/') . '\\s*=\\s*(?:true|false|-?\\d+|\'(?:\\\\.|[^\'])*\'|"(?:\\\\.|[^"])*");/';
        $replacements[] = '$' . $name . ' = ' . $literal . ';';
    }

    $updatedContent = preg_replace($patterns, $replacements, $settingsContent);
    if (!is_string($updatedContent)) {
        return false;
    }

    return file_put_contents($settingsFile, $updatedContent, LOCK_EX) !== false;
}

function sf_find_current_event_preset_key(): ?string
{
    global $currEvent, $currSpecialSub, $xpbonus, $goldbonus, $epicbonus, $skipAdventureTravel;

    foreach (sf_get_event_presets() as $key => $preset) {
        if (
            (int)$currEvent === (int)$preset['currEvent'] &&
            (int)$currSpecialSub === (int)$preset['currSpecialSub'] &&
            (int)$xpbonus === (int)$preset['xpbonus'] &&
            (int)$goldbonus === (int)$preset['goldbonus'] &&
            (int)$epicbonus === (int)$preset['epicbonus'] &&
            (bool)$skipAdventureTravel === (bool)$preset['skipAdventureTravel']
        ) {
            return $key;
        }
    }

    return null;
}

function sf_get_next_daily_event_preset_key(?string $currentKey = null): ?string
{
    $rotation = sf_get_daily_event_rotation_order();
    if (empty($rotation)) {
        return null;
    }

    if ($currentKey === null) {
        return $rotation[0];
    }

    $currentIndex = array_search($currentKey, $rotation, true);
    if ($currentIndex === false) {
        return $rotation[0];
    }

    return $rotation[($currentIndex + 1) % count($rotation)];
}

function sf_maybe_rotate_daily_event(?string $settingsFile = null): void
{
    global $timezone, $event_auto_rotate_daily, $event_auto_rotate_last_date;

    if (!$event_auto_rotate_daily) {
        return;
    }

    try {
        $tz = new DateTimeZone((string)$timezone);
    } catch (Exception $e) {
        $tz = new DateTimeZone('UTC');
    }

    $today = (new DateTimeImmutable('now', $tz))->format('Y-m-d');
    if ((string)$event_auto_rotate_last_date === $today) {
        return;
    }

    $presets = sf_get_event_presets();
    $nextKey = sf_get_next_daily_event_preset_key(sf_find_current_event_preset_key());
    if ($nextKey === null || !isset($presets[$nextKey])) {
        return;
    }

    $preset = $presets[$nextKey];
    sf_apply_event_preset_runtime($preset);
    $event_auto_rotate_last_date = $today;

    $writeOk = sf_write_settings_values([
        'currEvent' => (int)$preset['currEvent'],
        'currSpecialSub' => (int)$preset['currSpecialSub'],
        'xpbonus' => (int)$preset['xpbonus'],
        'goldbonus' => (int)$preset['goldbonus'],
        'epicbonus' => (int)$preset['epicbonus'],
        'skipAdventureTravel' => !empty($preset['skipAdventureTravel']),
        'event_auto_rotate_last_date' => $event_auto_rotate_last_date,
    ], $settingsFile);

    if (!$writeOk) {
        error_log('Daily event rotation could not persist settings.php');
    }
}
