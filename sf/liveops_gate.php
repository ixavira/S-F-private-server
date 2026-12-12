<?php
declare(strict_types=1);

if (!function_exists('sf_liveops_gate_enabled')) {
function sf_liveops_gate_enabled(PDO $db): bool
{
    try {
        $q = $db->query("SELECT skey,svalue FROM sf_settings
            WHERE skey='liveops.enabled' OR (skey LIKE 'liveops.%' AND skey<>'liveops.enabled')");
        $master = false;
        $module = false;
        foreach ($q->fetchAll(PDO::FETCH_KEY_PAIR) ?: [] as $key => $value) {
            if ($key === 'liveops.enabled') $master = ((string) $value === '1');
            elseif ((string) $value === '1') $module = true;
        }
        return $master && $module;
    } catch (Throwable $e) {
        return false;
    }
}
}
