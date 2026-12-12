<?php

declare(strict_types=1);

require_once __DIR__ . '/../../../sf/autoplayers.php';

/** @var PDO $db @var array $player @var bool $adminPost @var string $csrf @var string $adminMsg @var string $adminErr */

try {
    sf_ap_schema($db);
    if ($adminPost) {
        $action = (string) ($_POST['action'] ?? '');
        if ($action === 'pause' || $action === 'resume') {
            $paused = $action === 'pause' ? 1 : 0;
            $change = sf_ap_set_world_paused($db, ['world_no' => (int) ($GLOBALS['sfServerNo'] ?? 1)],
                $paused === 1, (string) ($player['name'] ?? ''));
            sf_admin_audit($db, $player, 'autoplayers.' . $action, 0, ['world' => (int) ($GLOBALS['sfServerNo'] ?? 1)]);
            $adminMsg = $paused
                ? 'Autonomous world activity is paused for this world. ' . (int) $change['deactivated']
                    . ' managed session(s) were stopped and will age out naturally.'
                : 'Autonomous world activity is allowed for this world. The global settings kill switch still applies.';
        } elseif ($action === 'retry_errors') {
            $count = $db->exec("UPDATE sf_autoplayer_accounts
                SET state=IF(player_id IS NULL OR player_id=0,'provisioning','sleeping'),session_cipher=NULL,
                error_count=0,last_error='',next_action_at=" . time() . ",updated_at=" . time() . " WHERE state='error'");
            sf_admin_audit($db, $player, 'autoplayers.retry_errors', 0,
                ['world' => (int) ($GLOBALS['sfServerNo'] ?? 1), 'count' => (int) $count]);
            $adminMsg = (int) $count . ' failed account(s) queued for safe recovery.';
        }
    }

    $config = sf_ap_config();
    $worldNo = (int) ($GLOBALS['sfServerNo'] ?? 1);
    $worlds = sf_ap_worlds($config);
    $target = sf_ap_compute_target($config, time());
    $quotas = sf_ap_allocate_target($worlds, $target, time(), $config);
    $status = sf_ap_world_status($db, time());
    $accounts = $db->query("SELECT a.id,a.player_id,a.name,a.state,a.active_since,a.lifecycle_until,
        a.next_poll_at,a.next_action_at,a.last_action_at,a.last_progress_at,a.last_action,a.last_error,
        a.error_count,a.created_at,a.account_expires_at,
        p.lvl,p.poll,p.guild,p.perm,p.banned
        FROM sf_autoplayer_accounts a LEFT JOIN players p ON p.ID=a.player_id
        ORDER BY FIELD(a.state,'error','active','sleeping','provisioning','retired'),a.updated_at DESC LIMIT 80")
        ->fetchAll(PDO::FETCH_ASSOC);
    $events = $db->query('SELECT event_type,action,outcome,detail_json,created_at
        FROM sf_autoplayer_events ORDER BY id DESC LIMIT 30')->fetchAll(PDO::FETCH_ASSOC);
    $runs = $db->query('SELECT started_at,mode,target_online,world_quota,active_count,online_count,
        transitions_count,actions_count,errors_count FROM sf_autoplayer_runs ORDER BY id DESC LIMIT 12')
        ->fetchAll(PDO::FETCH_ASSOC);
    $activityStats = $db->query("SELECT
        SUM(event_type='gameplay' AND outcome='success' AND created_at>" . (time() - 900) . ") AS gameplay_15m,
        (SELECT COALESCE(SUM(p.lvl),0) FROM sf_autoplayer_accounts a
            INNER JOIN players p ON p.ID=a.player_id WHERE p.perm=0 AND p.banned=0) AS level_total
        FROM sf_autoplayer_events")->fetch(PDO::FETCH_ASSOC) ?: [];
    $heartbeatPath = dirname(__DIR__, 3) . '/tmp/autoplayers-daemon.heartbeat';
    $heartbeat = is_file($heartbeatPath)
        ? json_decode((string) @file_get_contents($heartbeatPath), true) : null;
    if (!is_array($heartbeat)) $heartbeat = [];
    $webResultPath = dirname(__DIR__, 3) . '/tmp/autoplayers-web-result.json';
    $webResult = is_file($webResultPath)
        ? json_decode((string) @file_get_contents($webResultPath), true) : null;
    if (!is_array($webResult)) $webResult = [];
} catch (Throwable $e) {
    $adminErr = 'World Activity could not be loaded: ' . $e->getMessage();
    $config = sf_ap_config();
    $worldNo = (int) ($GLOBALS['sfServerNo'] ?? 1);
    $target = 0; $quotas = []; $status = ['managed' => 0, 'active' => 0, 'sleeping' => 0,
        'retired' => 0, 'errors' => 0, 'online' => 0, 'paused' => true];
    $accounts = []; $events = []; $runs = []; $activityStats = [];
    $heartbeat = []; $webResult = [];
}

$supervisorText = 'web fallback / waiting for first run';
if ($heartbeat) {
    $supervisorText = (string) ($heartbeat['status'] ?? 'unknown') . ' · '
        . max(0, time() - (int) ($heartbeat['updated_at'] ?? 0)) . 's ago'
        . ((string) ($heartbeat['error'] ?? '') !== '' ? ' · ' . (string) $heartbeat['error'] : '');
} elseif ($webResult) {
    $supervisorText = 'web ' . (string) ($webResult['status'] ?? 'unknown') . ' · '
        . max(0, time() - (int) ($webResult['updated_at'] ?? 0)) . 's ago'
        . ' · target ' . (int) ($webResult['target'] ?? 0)
        . ' · active ' . (int) ($webResult['active'] ?? 0)
        . ' · new ' . (int) ($webResult['new_accounts'] ?? 0)
        . ' · actions ' . (int) ($webResult['actions'] ?? 0)
        . ((string) ($webResult['error'] ?? '') !== '' ? ' · ' . (string) $webResult['error'] : '');
}
$playSpeed = max(0.5, (float) ($config['play_speed'] ?? 3.0));
$effectiveActionMin = max(0, (int) round((int) ($config['action_min_seconds'] ?? 35) / $playSpeed));
$effectiveActionMax = max($effectiveActionMin,
    (int) round((int) ($config['action_max_seconds'] ?? 150) / $playSpeed));

if ($adminMsg !== ''): ?><div class="panel"><div class="ok"><?= e($adminMsg) ?></div></div><?php endif; ?>
<?php if ($adminErr !== ''): ?><div class="panel"><div class="error"><?= e($adminErr) ?></div></div><?php endif; ?>

<h2>Autonomous World Activity</h2>
<p class="hint">World <?= $worldNo ?> · normal player accounts · no admin permission, resource grant, cooldown bypass or direct gameplay-table progression.</p>

<div class="adm-grid">
  <div class="adm-kpi"><b><?= (int) $status['online'] ?></b><span>Managed online now</span></div>
  <div class="adm-kpi"><b><?= (int) $status['active'] ?></b><span>Active sessions</span></div>
  <div class="adm-kpi"><b><?= (int) ($quotas[$worldNo] ?? 0) ?></b><span>Current world quota</span></div>
  <div class="adm-kpi"><b><?= (int) $target ?></b><span>Global dynamic target</span></div>
  <div class="adm-kpi"><b><?= (int) $status['sleeping'] ?></b><span>Sleeping pool</span></div>
  <div class="adm-kpi<?= (int) $status['errors'] > 0 ? ' warn' : '' ?>"><b><?= (int) $status['errors'] ?></b><span>Needs attention</span></div>
  <div class="adm-kpi"><b><?= (int) ($activityStats['gameplay_15m'] ?? 0) ?></b><span>Gameplay success · 15 min</span></div>
  <div class="adm-kpi"><b><?= (int) ($activityStats['level_total'] ?? 0) ?></b><span>Combined managed levels</span></div>
</div>

<div class="panel">
  <h3>Safety state</h3>
  <div class="adm-scroll"><table class="adm-tbl"><tbody>
    <tr><th>Global switch</th><td><?= !empty($config['enabled']) ? 'ENABLED' : 'DISABLED' ?></td>
        <th>Execution mode</th><td><?= !empty($config['dry_run']) ? 'DRY RUN' : 'LIVE PROTOCOL' ?></td></tr>
    <tr><th>Hard maximum</th><td><?= (int) $config['max_online'] ?></td>
        <th>Dynamic range</th><td><?= max(0, (int) $config['max_online'] - (int) $config['online_variance']) ?>–<?= (int) $config['max_online'] ?></td></tr>
    <tr><th>This world</th><td><?= !empty($status['paused']) ? 'PAUSED' : 'READY' ?></td>
        <th>Mushroom spending</th><td><?= !empty($config['allow_mushroom_spend']) ? 'ALLOWED' : 'BLOCKED' ?></td></tr>
    <tr><th>Fast Tavern</th><td><?= !empty($config['fast_tavern_progression']) ? 'ENABLED' : 'DISABLED' ?></td>
        <th>Webshop use</th><td><?= !empty($config['allow_webshop']) ? 'ENABLED' : 'DISABLED' ?></td></tr>
    <tr><th>Play tempo</th><td><?= e(rtrim(rtrim(number_format($playSpeed, 2, '.', ''), '0'), '.')) ?>×</td>
        <th>Effective action interval</th><td><?= $effectiveActionMin ?>–<?= $effectiveActionMax ?> sec</td></tr>
    <tr><th>Account lifetime</th><td><?= (int) $config['account_lifetime_min_days'] ?>–<?= (int) $config['account_lifetime_max_days'] ?> days</td>
        <th>Daily new target</th><td><?= sf_ap_daily_new_target($config, time()) ?> (range <?= (int) $config['daily_new_min'] ?>–<?= (int) $config['daily_new_max'] ?>)</td></tr>
    <tr><th>Offline return window</th><td><?= (int) round((int) $config['offline_min_seconds'] / 60) ?> min–<?= e(rtrim(rtrim(number_format((int) $config['offline_max_seconds'] / 86400, 1, '.', ''), '0'), '.')) ?> days</td>
        <th>Active progress watchdog</th><td><?= (int) $config['active_progress_timeout_seconds'] ?> sec</td></tr>
    <tr><th>Worker build</th><td><?= e(defined('SF_AP_BUILD') ? SF_AP_BUILD : 'unknown') ?></td>
        <th>Supervisor</th><td><?= e($supervisorText) ?></td></tr>
  </tbody></table></div>
  <form method="post" class="adm-form" style="margin-top:12px">
    <input type="hidden" name="t" value="<?= e($csrf) ?>">
    <?php if (!empty($status['paused'])): ?>
      <button type="submit" name="action" value="resume">Resume this world</button>
    <?php else: ?>
      <button type="submit" name="action" value="pause" class="adm-danger">Pause this world</button>
    <?php endif; ?>
    <?php if ((int) $status['errors'] > 0): ?>
      <button type="submit" name="action" value="retry_errors">Retry failed accounts</button>
    <?php endif; ?>
  </form>
  <p class="adm-note">The worker starts automatically from normal site traffic when enabled and dry-run is off. Public managed-online counts only active managed sessions; sleeping and retired accounts disappear immediately.</p>
</div>

<div class="panel">
  <h3>Managed accounts</h3>
  <div class="adm-scroll"><table class="adm-tbl">
    <thead><tr><th>Name</th><th>State</th><th>Level</th><th>Online</th><th>Last action / progress</th><th>Next activity</th><th>Lifetime ends</th><th>Errors</th></tr></thead>
    <tbody>
    <?php if (!$accounts): ?><tr><td colspan="8" class="empty">No managed accounts in this world.</td></tr><?php endif; ?>
    <?php foreach ($accounts as $account):
      $online = (string) ($account['state'] ?? '') === 'active' && (int) ($account['poll'] ?? 0) > time() - 900;
      $next = min(array_filter([(int) $account['next_poll_at'], (int) $account['next_action_at']], static fn(int $v): bool => $v > 0) ?: [0]); ?>
      <tr>
        <td><b><?= e((string) $account['name']) ?></b><br><small>#<?= (int) ($account['player_id'] ?? 0) ?></small></td>
        <td><?= e((string) $account['state']) ?></td><td><?= (int) ($account['lvl'] ?? 0) ?></td>
        <td><?= $online ? 'yes' : 'no' ?></td>
        <td><?= e((string) ($account['last_action'] ?: '—')) ?><br><small>action <?= (int) $account['last_action_at'] > 0 ? e(date('Y-m-d H:i:s', (int) $account['last_action_at'])) : '—' ?><br>progress <?= (int) $account['last_progress_at'] > 0 ? e(date('Y-m-d H:i:s', (int) $account['last_progress_at'])) : '—' ?></small></td>
        <td><?= $next > 0 ? e(date('Y-m-d H:i:s', $next)) : '—' ?></td>
        <td><?= (int) $account['account_expires_at'] > 0 ? e(date('Y-m-d H:i:s', (int) $account['account_expires_at'])) : '—' ?></td>
        <td><?= (int) $account['error_count'] ?><?= $account['last_error'] !== '' ? '<br><small>' . e((string) $account['last_error']) . '</small>' : '' ?></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table></div>
</div>

<div class="panel">
  <h3>Recent worker runs</h3>
  <div class="adm-scroll"><table class="adm-tbl">
    <thead><tr><th>Time</th><th>Mode</th><th>Target / quota</th><th>Active / online</th><th>Transitions</th><th>Actions</th><th>Errors</th></tr></thead>
    <tbody>
    <?php if (!$runs): ?><tr><td colspan="7" class="empty">No worker run recorded yet.</td></tr><?php endif; ?>
    <?php foreach ($runs as $run): ?><tr>
      <td><?= e(date('Y-m-d H:i:s', (int) $run['started_at'])) ?></td><td><?= e((string) $run['mode']) ?></td>
      <td><?= (int) $run['target_online'] ?> / <?= (int) $run['world_quota'] ?></td>
      <td><?= (int) $run['active_count'] ?> / <?= (int) $run['online_count'] ?></td>
      <td><?= (int) $run['transitions_count'] ?></td><td><?= (int) $run['actions_count'] ?></td><td><?= (int) $run['errors_count'] ?></td>
    </tr><?php endforeach; ?>
    </tbody>
  </table></div>
</div>

<div class="panel">
  <h3>Safe event ledger</h3>
  <div class="adm-scroll"><table class="adm-tbl">
    <thead><tr><th>Time</th><th>Type</th><th>Action</th><th>Outcome</th><th>Detail</th></tr></thead>
    <tbody>
    <?php if (!$events): ?><tr><td colspan="5" class="empty">No events recorded yet.</td></tr><?php endif; ?>
    <?php foreach ($events as $event): ?><tr>
      <td><?= e(date('Y-m-d H:i:s', (int) $event['created_at'])) ?></td><td><?= e((string) $event['event_type']) ?></td>
      <td><?= e((string) ($event['action'] ?: '—')) ?></td><td><?= e((string) $event['outcome']) ?></td>
      <td><small><?= e((string) ($event['detail_json'] ?: '—')) ?></small></td>
    </tr><?php endforeach; ?>
    </tbody>
  </table></div>
</div>
