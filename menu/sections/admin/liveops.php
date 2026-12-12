<?php
declare(strict_types=1);

/** @var PDO $db @var array $player @var string $csrf @var bool $adminPost */
require_once __DIR__ . '/../../../sf/liveops.php';
sf_lo_schema($db);

$defs = sf_lo_feature_defs();

if ($adminPost) {
    $action = (string) ($_POST['action'] ?? '');
    if ($action === 'save_flags') {
        $master = isset($_POST['master']) ? '1' : '0';
        sf_admin_setting_set($db, 'liveops.enabled', $master);
        $enabled = [];
        foreach ($defs as $key => $meta) {
            $value = isset($_POST['feature'][$key]) ? '1' : '0';
            sf_admin_setting_set($db, 'liveops.' . $key, $value);
            if ($value === '1') $enabled[] = $key;
        }
        sf_admin_audit($db, $player, 'liveops.flags', 0, ['master' => $master, 'features' => $enabled]);
        $adminMsg = 'Live-ops flags saved. Disabled systems immediately disappear from the player hub.';
    } elseif ($action === 'save_survey') {
        $key = strtolower(trim((string) ($_POST['survey_key'] ?? '')));
        $key = preg_replace('/[^a-z0-9_-]/', '', $key) ?? '';
        $question = trim((string) ($_POST['question'] ?? ''));
        $options = array_values(array_filter(array_map('trim', preg_split('/\R/', (string) ($_POST['options'] ?? '')) ?: []), static fn($v) => $v !== ''));
        $options = array_slice($options, 0, 6);
        $active = isset($_POST['active']) ? 1 : 0;
        if (strlen($key) < 3 || strlen($key) > 60 || mb_strlen($question) < 5 || mb_strlen($question) > 240 || count($options) < 2) {
            $adminErr = 'Survey needs a 3-60 character key, a question and 2-6 options.';
        } else {
            $db->prepare('INSERT INTO sf_liveops_surveys
                (survey_key,question_text,options_json,starts_at,ends_at,active,created_at)
                VALUES (:k,:q,:o,0,0,:a,:t)
                ON DUPLICATE KEY UPDATE question_text=VALUES(question_text),options_json=VALUES(options_json),active=VALUES(active)')
               ->execute([':k' => $key, ':q' => $question,
                   ':o' => json_encode($options, JSON_UNESCAPED_UNICODE), ':a' => $active, ':t' => time()]);
            sf_admin_audit($db, $player, 'liveops.survey', 0, ['key' => $key, 'active' => $active, 'options' => count($options)]);
            $adminMsg = 'Survey saved.';
        }
    } elseif ($action === 'set_supporter') {
        $target = max(0, (int) ($_POST['player_id'] ?? 0));
        $enabled = (string) ($_POST['supporter'] ?? '0') === '1';
        $q = $db->prepare('SELECT ID,name FROM players WHERE ID=:p LIMIT 1');
        $q->execute([':p' => $target]);
        $targetRow = $q->fetch(PDO::FETCH_ASSOC);
        if (!$targetRow) {
            $adminErr = 'Player not found.';
        } elseif (!sf_lo_pass_set_supporter($db, $target, $enabled)) {
            $adminErr = 'Could not update supporter entitlement.';
        } else {
            sf_admin_audit($db, $player, 'liveops.supporter', $target, ['enabled' => $enabled]);
            $adminMsg = 'Event Pass supporter entitlement updated for ' . (string) $targetRow['name'] . '.';
        }
    }
}

$flags = [];
foreach ($defs as $key => $meta) $flags[$key] = sf_lo_setting($db, 'liveops.' . $key) === '1';
$master = sf_lo_master_enabled($db);
$tableCount = (int) $db->query("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name LIKE 'sf_liveops_%'")->fetchColumn();
$eventCount = (int) $db->query('SELECT COUNT(*) FROM sf_liveops_events')->fetchColumn();
$claimCount = (int) $db->query('SELECT COUNT(*) FROM sf_liveops_claims')->fetchColumn();
$surveys = $db->query('SELECT survey_key,question_text,options_json,active,created_at FROM sf_liveops_surveys ORDER BY created_at DESC')->fetchAll(PDO::FETCH_ASSOC) ?: [];
?>
<?php if ($adminMsg !== ''): ?><div class="msg ok"><?= e($adminMsg) ?></div><?php endif; ?>
<?php if ($adminErr !== ''): ?><div class="msg err"><?= e($adminErr) ?></div><?php endif; ?>

<div class="adm-grid">
  <div class="adm-kpi<?= $master ? '' : ' warn' ?>"><b><?= $master ? 'ON' : 'OFF' ?></b><span>Master flag</span></div>
  <div class="adm-kpi"><b><?= array_sum(array_map('intval', $flags)) ?></b><span>Enabled modules</span></div>
  <div class="adm-kpi"><b><?= $tableCount ?></b><span>Isolated tables</span></div>
  <div class="adm-kpi"><b><?= number_format($claimCount) ?></b><span>Claims</span></div>
  <div class="adm-kpi"><b><?= number_format($eventCount) ?></b><span>Events</span></div>
</div>

<div class="panel">
  <h2>Feature flags</h2>
  <p class="adm-note">The master switch is a hard kill switch. Turning a module off hides its UI and makes its write functions reject requests; existing data is retained.</p>
  <form method="post">
    <input type="hidden" name="t" value="<?= e($csrf) ?>">
    <input type="hidden" name="action" value="save_flags">
    <label style="display:block;margin:12px 0"><input type="checkbox" name="master" value="1"<?= $master ? ' checked' : '' ?>> <b>Enable Adventure Hub master switch</b></label>
    <div class="adm-grid">
      <?php foreach ($defs as $key => $meta): ?>
        <label class="adm-kpi" style="text-align:left;cursor:pointer">
          <input type="checkbox" name="feature[<?= e($key) ?>]" value="1"<?= $flags[$key] ? ' checked' : '' ?>>
          <b style="display:inline;font-size:14px"><?= e($meta['label']) ?></b>
          <span style="text-transform:none;letter-spacing:0;line-height:1.4"><?= e($meta['description']) ?></span>
        </label>
      <?php endforeach; ?>
    </div>
    <button type="submit">Save flags</button>
  </form>
</div>

<div class="panel" style="margin-top:14px">
  <h2>Event Pass entitlement</h2>
  <p class="adm-note">This switch unlocks only the supporter cosmetic track. It grants no stats, currency or combat modifiers.</p>
  <form method="post" class="adm-form">
    <input type="hidden" name="t" value="<?= e($csrf) ?>">
    <input type="hidden" name="action" value="set_supporter">
    <div><label>Player ID</label><input type="number" min="1" name="player_id" required></div>
    <div><label>Entitlement</label><select name="supporter"><option value="1">Enabled</option><option value="0">Disabled</option></select></div>
    <button type="submit">Update entitlement</button>
  </form>
</div>

<div class="panel" style="margin-top:14px">
  <h2>Survey editor</h2>
  <form method="post" class="adm-form">
    <input type="hidden" name="t" value="<?= e($csrf) ?>">
    <input type="hidden" name="action" value="save_survey">
    <div><label>Key</label><input name="survey_key" maxlength="60" required placeholder="roadmap_2026_q4"></div>
    <div style="grid-column:span 2"><label>Question</label><input name="question" maxlength="240" required></div>
    <div style="grid-column:1/-1"><label>Options, one per line</label><textarea name="options" rows="5" required></textarea></div>
    <label><input type="checkbox" name="active" value="1"> Active now</label>
    <button type="submit">Save survey</button>
  </form>
</div>

<div class="panel" style="margin-top:14px">
  <h2>Surveys</h2>
  <div class="adm-scroll"><table class="adm-tbl"><thead><tr><th>Key</th><th>Question</th><th>Options</th><th>Status</th><th>Votes</th></tr></thead><tbody>
  <?php foreach ($surveys as $survey):
    $vc = $db->prepare('SELECT COUNT(*) FROM sf_liveops_votes WHERE survey_key=:k');
    $vc->execute([':k' => $survey['survey_key']]); ?>
    <tr><td><?= e($survey['survey_key']) ?></td><td><?= e($survey['question_text']) ?></td><td><?= count(sf_lo_json_array($survey['options_json'])) ?></td><td><?= (int) $survey['active'] === 1 ? 'Active' : 'Off' ?></td><td><?= number_format((int) $vc->fetchColumn()) ?></td></tr>
  <?php endforeach; ?>
  </tbody></table></div>
</div>
