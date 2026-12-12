<?php
declare(strict_types=1);

if (!isset($index)) exit;
require_once __DIR__ . '/../../sf/liveops.php';
sf_lo_schema($db);

$loPid = (int) ($player['ID'] ?? 0);
$loViews = ['operations', 'weekly', 'orders', 'surveys', 'hellevator', 'worldboss',
    'guild', 'arena', 'wardrobe', 'returnee', 'mentor', 'pass', 'tower', 'community', 'godwar'];
$loView = (string) ($_GET['view'] ?? 'operations');
if (!in_array($loView, $loViews, true)) $loView = 'operations';
$loViewFeatures = [
    'operations' => 'operations', 'orders' => 'operations', 'weekly' => 'weekly', 'surveys' => 'surveys',
    'hellevator' => 'hellevator_board', 'worldboss' => 'world_boss', 'guild' => 'guild_projects',
    'arena' => 'arena_seasons', 'wardrobe' => 'profile_or_wardrobe', 'returnee' => 'returnee',
    'mentor' => 'mentorship', 'pass' => 'event_pass', 'tower' => 'endless_tower',
    'community' => 'community_goals', 'godwar' => 'god_war',
];
$loViewEnabled = static function (string $view) use ($db, $loViewFeatures): bool {
    $feature = $loViewFeatures[$view] ?? '';
    return $feature === 'profile_or_wardrobe'
        ? (sf_lo_feature_enabled($db, 'profiles') || sf_lo_feature_enabled($db, 'wardrobe'))
        : sf_lo_feature_enabled($db, $feature);
};
if (!$loViewEnabled($loView)) {
    foreach ($loViews as $candidate) {
        if ($loViewEnabled($candidate)) { $loView = $candidate; break; }
    }
}

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    $action = (string) ($_POST['action'] ?? '');
    $token = (string) ($_POST['t'] ?? '');
    if (!sf_lo_csrf_ok($loPid, $action, $token)) {
        $msg = ['type' => 'err', 'text' => 'Invalid token. Reload the page and try again.'];
    } elseif ($action === 'weekly_claim') {
        $r = sf_lo_weekly_claim($db, $loPid, (string) ($_POST['task'] ?? ''));
        $msg = $r['ok']
            ? ['type' => 'ok', 'text' => 'Weekly objective claimed: cosmetic badge and 20 Event Pass XP unlocked.']
            : ['type' => 'err', 'text' => ['claimed' => 'Already claimed.', 'progress' => 'Objective is not complete.', 'disabled' => 'Weekly Board is disabled.'][$r['code']] ?? 'Claim failed.'];
        $player = sf_lo_load_player($db, $loPid);
    } elseif ($action === 'vote') {
        $r = sf_lo_vote($db, $loPid, (string) ($_POST['survey'] ?? ''), (int) ($_POST['choice'] ?? -1));
        $msg = $r['ok'] ? ['type' => 'ok', 'text' => 'Your vote was saved. You can change it while the survey is open.']
            : ['type' => 'err', 'text' => 'Vote was not accepted.'];
    } elseif ($action === 'hellevator_signup') {
        $r = sf_lo_hellevator_signup($db, $loPid, (string) ($_POST['role'] ?? ''), (string) ($_POST['note'] ?? ''));
        $errors = ['guild' => 'Join a guild first.', 'role' => 'Invalid role.', 'full' => 'Your guild board is full.', 'disabled' => 'Hellevator Board is disabled.'];
        $msg = $r['ok'] ? ['type' => 'ok', 'text' => 'Guild Hellevator role saved.']
            : ['type' => 'err', 'text' => $errors[$r['code']] ?? 'Signup failed.'];
    } elseif ($action === 'world_boss_attack') {
        $r = sf_lo_world_boss_attack($db, $loPid);
        $msg = $r['ok'] ? ['type' => 'ok', 'text' => 'Hit for ' . number_format((int) $r['damage']) . ' damage. ' . (int) $r['attempts_left'] . ' attempts left today.']
            : ['type' => 'err', 'text' => ['attempts' => 'No World Boss attempts left today.', 'defeated' => 'The World Boss is already defeated.', 'closed' => 'The encounter is closed.'][$r['code']] ?? 'Attack failed.'];
    } elseif ($action === 'world_boss_claim') {
        $r = sf_lo_world_boss_claim($db, $loPid);
        $msg = $r['ok'] ? ['type' => 'ok', 'text' => 'World Boss participant frame unlocked.']
            : ['type' => 'err', 'text' => 'The reward is unavailable or already claimed.'];
    } elseif ($action === 'guild_contribute') {
        $r = sf_lo_guild_contribute($db, $loPid, (string) ($_POST['resource'] ?? ''), (int) ($_POST['amount'] ?? 0));
        $err = ['guild' => 'Join a guild first.', 'daily' => 'That exceeds your remaining daily contribution limit.', 'balance' => 'Not enough resource in the main storage.', 'complete' => 'This project is already complete.'];
        $msg = $r['ok'] ? ['type' => 'ok', 'text' => 'Contribution accepted for ' . number_format((int) $r['points']) . ' project points.']
            : ['type' => 'err', 'text' => $err[$r['code']] ?? 'Contribution failed.'];
        $player = sf_lo_load_player($db, $loPid);
    } elseif ($action === 'guild_project_claim') {
        $r = sf_lo_guild_project_claim($db, $loPid);
        $msg = $r['ok'] ? ['type' => 'ok', 'text' => 'Guild project banner unlocked.']
            : ['type' => 'err', 'text' => 'The guild reward is unavailable or already claimed.'];
    } elseif ($action === 'arena_claim') {
        $r = sf_lo_arena_claim($db, $loPid, (int) ($_POST['tier'] ?? -1));
        $msg = $r['ok'] ? ['type' => 'ok', 'text' => 'Arena Season cosmetic unlocked.']
            : ['type' => 'err', 'text' => 'Arena tier is locked or already claimed.'];
    } elseif ($action === 'profile_save') {
        $r = sf_lo_profile_save($db, $loPid, [
            'frame_key' => (string) ($_POST['frame_key'] ?? ''), 'banner_key' => (string) ($_POST['banner_key'] ?? ''),
            'title_key' => (string) ($_POST['title_key'] ?? ''), 'showcase' => $_POST['showcase'] ?? [],
            'planner' => $_POST['planner'] ?? [],
        ]);
        $msg = $r['ok'] ? ['type' => 'ok', 'text' => 'Profile showcase and build plan saved.']
            : ['type' => 'err', 'text' => 'Profile selection was not accepted.'];
    } elseif ($action === 'returnee_claim') {
        $r = sf_lo_returnee_claim($db, $loPid, (int) ($_POST['step'] ?? -1));
        $msg = $r['ok'] ? ['type' => 'ok', 'text' => 'Returnee Journey cosmetic unlocked.']
            : ['type' => 'err', 'text' => 'Journey step is locked, expired or already claimed.'];
    } elseif ($action === 'mentorship_join') {
        $r = sf_lo_mentorship_join($db, $loPid, (string) ($_POST['code'] ?? ''));
        $msg = $r['ok'] ? ['type' => 'ok', 'text' => 'Mentorship joined. Reach level 100 to complete it.']
            : ['type' => 'err', 'text' => 'Mentor code, level requirements or capacity did not pass.'];
    } elseif ($action === 'mentorship_complete') {
        $r = sf_lo_mentorship_complete($db, $loPid);
        $msg = $r['ok'] ? ['type' => 'ok', 'text' => 'Mentorship completed; both players received a title.']
            : ['type' => 'err', 'text' => 'The active mentorship is not ready for completion.'];
    } elseif ($action === 'pass_claim') {
        $r = sf_lo_pass_claim($db, $loPid, (int) ($_POST['tier'] ?? -1), (string) ($_POST['track'] ?? 'free') === 'support');
        $msg = $r['ok'] ? ['type' => 'ok', 'text' => 'Event Pass cosmetic unlocked.']
            : ['type' => 'err', 'text' => 'This tier is locked, unavailable or already claimed.'];
    } elseif ($action === 'tower_fight') {
        $r = sf_lo_tower_fight($db, $loPid);
        $msg = $r['ok'] ? ['type' => $r['code'] === 'won' ? 'ok' : 'err',
            'text' => 'Floor ' . (int) $r['floor'] . ': ' . ($r['code'] === 'won' ? 'victory' : 'defeat') . '. ' . (int) $r['attempts_left'] . ' attempts left today.']
            : ['type' => 'err', 'text' => 'Tower attempt is unavailable.'];
    } elseif ($action === 'tower_claim') {
        $r = sf_lo_tower_claim($db, $loPid, (int) ($_POST['floor'] ?? 0));
        $msg = $r['ok'] ? ['type' => 'ok', 'text' => 'Tower milestone cosmetic unlocked.']
            : ['type' => 'err', 'text' => 'Tower milestone is locked or already claimed.'];
    } elseif ($action === 'community_claim') {
        $r = sf_lo_community_claim($db, $loPid);
        $msg = $r['ok'] ? ['type' => 'ok', 'text' => 'Community banner unlocked.']
            : ['type' => 'err', 'text' => 'The community goal is incomplete, you did not participate, or it was already claimed.'];
    }
}

function sf_lo_page_href(string $view): string
{
    $q = ['page' => 'liveops', 'view' => $view];
    if (($_GET['embed'] ?? '') === '1') $q['embed'] = '1';
    if (isset($_GET['sf_world']) && ctype_digit((string) $_GET['sf_world'])) $q['sf_world'] = (string) $_GET['sf_world'];
    return '?' . http_build_query($q, '', '&amp;');
}

function sf_shop_render(array $player, array $SHOP, ?array $msg): void
{
    global $db, $loView;
    $pid = (int) $player['ID'];
    $tabs = [
        'operations' => ['Operations', 'operations'],
        'weekly' => ['Weekly Board', 'weekly'],
        'orders' => ['Orders', 'operations'],
        'surveys' => ['Surveys', 'surveys'],
        'hellevator' => ['Hellevator Board', 'hellevator_board'],
        'worldboss' => ['World Boss', 'world_boss'],
        'guild' => ['Guild Projects', 'guild_projects'],
        'arena' => ['Arena Seasons', 'arena_seasons'],
        'wardrobe' => ['Profile & Wardrobe', 'profile_or_wardrobe'],
        'returnee' => ['Returnee', 'returnee'],
        'mentor' => ['Mentorship', 'mentorship'],
        'pass' => ['Event Pass', 'event_pass'],
        'tower' => ['Endless Tower', 'endless_tower'],
        'community' => ['Community Goal', 'community_goals'],
        // 2026-12: God Mayhem → Mystic Level; tanrı savaşı Mystic modunda gizlenir.
        'godwar' => ['War of Gods', (function_exists('mystic_enabled') && mystic_enabled()) ? '__disabled__' : 'god_war'],
    ];
    ?>
    <style>
    .lo-tabs{display:flex;flex-wrap:wrap;gap:8px;margin-bottom:16px}.gf-page .lo-tabs a{display:inline-flex;align-items:center;min-height:40px;padding:0 14px;border:1px solid var(--ui-border);border-radius:12px;background:var(--ui-surface);color:var(--ui-text);font-weight:700;text-decoration:none}.gf-page .lo-tabs a.on{border-color:rgba(245,181,68,.55);background:#1a1f2e;color:var(--ui-text-strong);box-shadow:inset 0 -2px 0 var(--ui-gold)}
    .lo-kpis{display:grid;grid-template-columns:repeat(auto-fit,minmax(150px,1fr));gap:10px}.lo-kpi{padding:14px;border:1px solid var(--ui-border);border-radius:14px;background:var(--ui-surface-2)}.lo-kpi b{display:block;color:var(--ui-gold);font-size:20px;font-weight:800}.lo-kpi span{font-size:11.5px;color:var(--ui-text-dim)}
    .lo-progress{height:8px;border-radius:8px;background:var(--ui-border);overflow:hidden;margin:7px 0}.lo-progress i{display:block;height:100%;background:var(--ui-gold)}
    .lo-table{width:100%;border-collapse:collapse;font-size:13px}.lo-table th,.lo-table td{padding:9px;border-bottom:1px solid var(--ui-divider);text-align:left}.lo-scroll{overflow-x:auto}.lo-form{display:flex;flex-wrap:wrap;gap:8px;align-items:end}.lo-form input,.lo-form select{min-height:40px}
    .lo-planner{margin-top:14px;padding:12px 14px;border:1px solid var(--ui-border);border-radius:14px;background:var(--ui-well)}.lo-planner summary{cursor:pointer;color:var(--ui-text);font-weight:700}.lo-planner[open] summary{margin-bottom:8px;color:var(--ui-gold)}
    </style>
    <h1>Adventure Hub</h1>
    <p class="hint">World-local progress and cosmetics. This hub never changes packed player-save fields or the core combat simulator.</p>
    <?php if ($msg): ?><div class="msg <?= $msg['type'] === 'ok' ? 'ok' : 'err' ?>"><?= e($msg['text']) ?></div><?php endif; ?>
    <nav class="lo-tabs">
      <?php foreach ($tabs as $key => [$label, $feature]):
        $visible = $feature === 'profile_or_wardrobe'
            ? (sf_lo_feature_enabled($db, 'profiles') || sf_lo_feature_enabled($db, 'wardrobe'))
            : sf_lo_feature_enabled($db, $feature);
        if (!$visible) continue; ?>
        <a class="<?= $loView === $key ? 'on' : '' ?>" href="<?= sf_lo_page_href($key) ?>"><?= e($label) ?></a>
      <?php endforeach; ?>
    </nav>
    <?php
    if ($loView === 'weekly' && sf_lo_feature_enabled($db, 'weekly')) {
        $state = sf_lo_weekly_state($db, $player, true);
        $progress = sf_lo_weekly_progress($player, $state); ?>
        <div class="grid">
        <?php foreach ($progress as $key => $task): $pct = min(100, (int) floor(100 * $task['progress'] / max(1, $task['target']))); ?>
          <div class="item"><div class="t"><?= e($task['label']) ?></div><div class="p"><?= number_format($task['progress']) ?> / <?= number_format($task['target']) ?></div><div class="lo-progress"><i style="width:<?= $pct ?>%"></i></div>
          <?php if ($task['claimed']): ?><div class="d">Claimed</div><?php elseif ($task['progress'] >= $task['target']): ?><form method="post"><input type="hidden" name="action" value="weekly_claim"><input type="hidden" name="task" value="<?= e($key) ?>"><input type="hidden" name="t" value="<?= e(sf_lo_csrf_token($pid, 'weekly_claim')) ?>"><button>Claim</button></form><?php else: ?><div class="d">Progress is read from existing game counters.</div><?php endif; ?></div>
        <?php endforeach; ?></div>
    <?php } elseif ($loView === 'orders' && sf_lo_feature_enabled($db, 'operations')) {
        $orders = sf_lo_order_history($db, $pid); ?>
        <div class="card" style="max-width:none"><h2>Recent orders</h2><p class="sub">Payment addresses, contact details and codes are intentionally never shown here.</p><div class="lo-scroll"><table class="lo-table"><thead><tr><th>#</th><th>Contents</th><th>Price</th><th>Method</th><th>Status</th><th>Date</th></tr></thead><tbody>
        <?php foreach ($orders as $o): ?><tr><td><?= (int) $o['id'] ?></td><td><?= e($o['content_summary'] ?: $o['article_identifier']) ?></td><td><?= e(number_format((float) $o['fiat_amount'], 2) . ' ' . $o['fiat_currency']) ?></td><td><?= e($o['coin'] ?: 'Gift card') ?></td><td><?= e($o['status']) ?></td><td><?= (int) $o['created_at'] > 0 ? e(date('Y-m-d H:i', (int) $o['created_at'])) : '—' ?></td></tr><?php endforeach; ?>
        <?php if (!$orders): ?><tr><td colspan="6">No orders found in this world.</td></tr><?php endif; ?></tbody></table></div></div>
    <?php } elseif ($loView === 'surveys' && sf_lo_feature_enabled($db, 'surveys')) {
        $surveys = sf_lo_active_surveys($db, $pid); ?>
        <div class="grid"><?php foreach ($surveys as $s): ?><div class="item" style="text-align:left"><div class="t"><?= e($s['question_text']) ?></div><form method="post"><input type="hidden" name="action" value="vote"><input type="hidden" name="survey" value="<?= e($s['survey_key']) ?>"><input type="hidden" name="t" value="<?= e(sf_lo_csrf_token($pid, 'vote')) ?>"><?php foreach ($s['options'] as $i => $option): ?><label style="display:block;margin:8px 0"><input type="radio" name="choice" value="<?= (int) $i ?>"<?= (string) $s['choice_no'] !== '' && (int) $s['choice_no'] === (int) $i ? ' checked' : '' ?> required> <?= e($option) ?></label><?php endforeach; ?><button>Save vote</button></form></div><?php endforeach; ?><?php if (!$surveys): ?><div class="card">No active survey.</div><?php endif; ?></div>
    <?php } elseif ($loView === 'hellevator' && sf_lo_feature_enabled($db, 'hellevator_board')) {
        $cycle = sf_lo_hellevator_cycle($db);
        $board = sf_lo_hellevator_board($db, (int) ($player['guild'] ?? 0)); ?>
        <div class="card" style="max-width:none"><h2>Guild coordination</h2><p class="sub">Phase: <?= e($cycle['phase']) ?>. Signups organize players only; they do not alter floors, points, tickets or rewards.</p>
        <form method="post" class="lo-form"><input type="hidden" name="action" value="hellevator_signup"><input type="hidden" name="t" value="<?= e(sf_lo_csrf_token($pid, 'hellevator_signup')) ?>"><div><label>Role</label><select name="role"><option value="push">Push</option><option value="support">Support</option><option value="late">Late run</option></select></div><div style="flex:1"><label>Note</label><input name="note" maxlength="120" style="width:100%"></div><button style="width:auto">Save role</button></form>
        <div class="lo-scroll"><table class="lo-table"><thead><tr><th>Player</th><th>Level</th><th>Role</th><th>Points</th><th>Note</th></tr></thead><tbody><?php foreach ($board as $r): ?><tr><td><?= e($r['name']) ?></td><td><?= (int) $r['lvl'] ?></td><td><?= e($r['role_key']) ?></td><td><?= number_format((int) $r['hellevator_points']) ?></td><td><?= e($r['note_text']) ?></td></tr><?php endforeach; ?><?php if (!$board): ?><tr><td colspan="5">No guild signups for this cycle.</td></tr><?php endif; ?></tbody></table></div></div>
    <?php } elseif ($loView === 'worldboss' && sf_lo_feature_enabled($db, 'world_boss')) {
        $boss = sf_lo_world_boss_state($db);
        $bq = $db->prepare('SELECT damage,attempt_day,attempts_today,best_hit FROM sf_liveops_world_boss_players WHERE event_key=:e AND player_id=:p');
        $bq->execute([':e' => (int) $boss['event_key'], ':p' => $pid]);
        $mine = $bq->fetch(PDO::FETCH_ASSOC) ?: ['damage' => 0, 'attempt_day' => 0, 'attempts_today' => 0, 'best_hit' => 0];
        $used = (int) $mine['attempt_day'] === sf_lo_day_key() ? (int) $mine['attempts_today'] : 0;
        $limit = (int) sf_lo_config()['world_boss']['daily_attempts'];
        $hpPct = (int) floor(100 * (int) $boss['boss_hp'] / max(1, (int) $boss['boss_max_hp']));
        $board = sf_lo_world_boss_board($db, (int) $boss['event_key']); ?>
        <div class="card" style="max-width:none"><h2>World Boss</h2><p class="sub">Weak point: <b><?= e(strtoupper((string) $boss['weakpoint'])) ?></b>. This deterministic encounter is isolated from arena, dungeon and battle logs.</p>
        <div class="p"><?= number_format((int) $boss['boss_hp']) ?> / <?= number_format((int) $boss['boss_max_hp']) ?> HP</div><div class="lo-progress"><i style="width:<?= $hpPct ?>%"></i></div>
        <div class="lo-kpis"><div class="lo-kpi"><b><?= number_format((int) $mine['damage']) ?></b><span>Your damage</span></div><div class="lo-kpi"><b><?= number_format((int) $mine['best_hit']) ?></b><span>Best hit</span></div><div class="lo-kpi"><b><?= max(0, $limit - $used) ?></b><span>Attempts today</span></div></div>
        <?php if ((int) $boss['boss_hp'] > 0): ?><form method="post" style="margin-top:12px"><input type="hidden" name="action" value="world_boss_attack"><input type="hidden" name="t" value="<?= e(sf_lo_csrf_token($pid, 'world_boss_attack')) ?>"><button>Attack World Boss</button></form><?php elseif ((int) $mine['damage'] > 0): ?><form method="post" style="margin-top:12px"><input type="hidden" name="action" value="world_boss_claim"><input type="hidden" name="t" value="<?= e(sf_lo_csrf_token($pid, 'world_boss_claim')) ?>"><button>Claim participant frame</button></form><?php endif; ?>
        <div class="lo-scroll"><table class="lo-table"><thead><tr><th>#</th><th>Player</th><th>Level</th><th>Damage</th><th>Best hit</th></tr></thead><tbody><?php foreach ($board as $i => $r): ?><tr><td><?= $i + 1 ?></td><td><?= e($r['name']) ?></td><td><?= (int) $r['lvl'] ?></td><td><?= number_format((int) $r['damage']) ?></td><td><?= number_format((int) $r['best_hit']) ?></td></tr><?php endforeach; ?></tbody></table></div></div>
    <?php } elseif ($loView === 'guild' && sf_lo_feature_enabled($db, 'guild_projects')) {
        $guildId = (int) ($player['guild'] ?? 0);
        $project = sf_lo_guild_project_state($db, $guildId);
        $target = (int) ($project['target_points'] ?? sf_lo_config()['guild_project']['target_points']);
        $points = (int) ($project['points'] ?? 0);
        $pct = min(100, (int) floor(100 * $points / max(1, $target))); ?>
        <div class="card" style="max-width:none"><h2>Guild Project</h2>
        <?php if ($guildId <= 0): ?><div class="msg err">Join a guild to participate.</div><?php else: ?>
        <p class="sub">Optional seasonal resource sink. Contributions use only your main fortress storage or gold balance; all rewards are cosmetic.</p><div class="p"><?= number_format($points) ?> / <?= number_format($target) ?> points</div><div class="lo-progress"><i style="width:<?= $pct ?>%"></i></div>
        <?php if ((int) ($project['completed_at'] ?? 0) <= 0): ?><form method="post" class="lo-form"><input type="hidden" name="action" value="guild_contribute"><input type="hidden" name="t" value="<?= e(sf_lo_csrf_token($pid, 'guild_contribute')) ?>"><div><label>Resource</label><select name="resource"><option value="wood">Wood</option><option value="stone">Stone</option><option value="gold">Gold</option></select></div><div><label>Amount</label><input type="number" name="amount" min="1" max="5000000" required></div><button style="width:auto">Contribute</button></form><?php else: ?><form method="post"><input type="hidden" name="action" value="guild_project_claim"><input type="hidden" name="t" value="<?= e(sf_lo_csrf_token($pid, 'guild_project_claim')) ?>"><button>Claim contributor banner</button></form><?php endif; ?>
        <div class="lo-kpis" style="margin-top:12px"><div class="lo-kpi"><b><?= number_format((int) ($project['wood'] ?? 0)) ?></b><span>Wood donated</span></div><div class="lo-kpi"><b><?= number_format((int) ($project['stone'] ?? 0)) ?></b><span>Stone donated</span></div><div class="lo-kpi"><b><?= number_format((int) ($project['gold'] ?? 0)) ?></b><span>Gold donated</span></div></div><?php endif; ?></div>
    <?php } elseif ($loView === 'arena' && sf_lo_feature_enabled($db, 'arena_seasons')) {
        $arena = sf_lo_arena_sync($db, $player);
        $thresholds = [5000, 25000, 100000];
        $board = sf_lo_arena_board($db, (int) $arena['season_key'], (int) $arena['level_band']); ?>
        <div class="card" style="max-width:none"><h2>Arena Season</h2><p class="sub">Band <?= (int) $arena['level_band'] ?>–<?= (int) $arena['level_band'] + 99 ?>. Score mirrors existing honor and league counters; no fight logic is changed.</p>
        <div class="lo-kpis"><div class="lo-kpi"><b><?= number_format((int) $arena['score']) ?></b><span>Season score</span></div><div class="lo-kpi"><b><?= number_format((int) $arena['honor_snapshot']) ?></b><span>Honor snapshot</span></div><div class="lo-kpi"><b><?= number_format((int) $arena['wins_snapshot']) ?></b><span>League wins</span></div></div>
        <div class="grid"><?php foreach ($thresholds as $tier => $need): ?><div class="item"><div class="t">Tier <?= $tier + 1 ?></div><div class="p"><?= number_format($need) ?> score</div><?php if ((int) $arena['score'] >= $need): ?><form method="post"><input type="hidden" name="action" value="arena_claim"><input type="hidden" name="tier" value="<?= $tier ?>"><input type="hidden" name="t" value="<?= e(sf_lo_csrf_token($pid, 'arena_claim')) ?>"><button>Claim cosmetic</button></form><?php else: ?><div class="d">Locked</div><?php endif; ?></div><?php endforeach; ?></div>
        <div class="lo-scroll"><table class="lo-table"><thead><tr><th>#</th><th>Player</th><th>Level</th><th>Score</th></tr></thead><tbody><?php foreach ($board as $i => $r): ?><tr><td><?= $i + 1 ?></td><td><?= e($r['name']) ?></td><td><?= (int) $r['lvl'] ?></td><td><?= number_format((int) $r['score']) ?></td></tr><?php endforeach; ?></tbody></table></div></div>
    <?php } elseif ($loView === 'wardrobe' && (sf_lo_feature_enabled($db, 'profiles') || sf_lo_feature_enabled($db, 'wardrobe'))) {
        $publicId = isset($_GET['profile']) && ctype_digit((string) $_GET['profile']) ? (int) $_GET['profile'] : 0;
        if ($publicId > 0 && $publicId !== $pid): $pub = sf_lo_public_profile($db, $publicId); ?>
          <div class="card" style="max-width:none"><h2>Public profile</h2><?php if (!$pub): ?><div class="msg err">Profile not found.</div><?php else: ?><div class="lo-kpis"><div class="lo-kpi"><b><?= e($pub['player']['name']) ?></b><span>Player</span></div><div class="lo-kpi"><b><?= (int) $pub['player']['lvl'] ?></b><span>Level</span></div><div class="lo-kpi"><b><?= number_format((int) $pub['player']['honor']) ?></b><span>Honor</span></div><div class="lo-kpi"><b><?= e($pub['guild_name'] ?: '—') ?></b><span>Guild</span></div></div><p class="sub">Selected title: <?= e((string) ($pub['profile']['title_key'] ?? '—')) ?> · frame: <?= e((string) ($pub['profile']['frame_key'] ?? '—')) ?> · banner: <?= e((string) ($pub['profile']['banner_key'] ?? '—')) ?></p><?php endif; ?></div>
        <?php else:
        $profile = sf_lo_profile_state($db, $pid, true); $cosmetics = sf_lo_cosmetics($db, $pid); $byKind = [];
        foreach ($cosmetics as $c) $byKind[$c['cosmetic_kind']][] = $c; ?>
        <div class="card" style="max-width:none"><h2>Profile & Wardrobe</h2><p class="sub">These selections exist only on the web profile and never add combat power.</p>
        <form method="get" class="lo-form"><input type="hidden" name="page" value="liveops"><input type="hidden" name="view" value="wardrobe"><?php if (($_GET['embed'] ?? '') === '1'): ?><input type="hidden" name="embed" value="1"><?php endif; ?><div><label>Open player ID</label><input type="number" name="profile" min="1"></div><button style="width:auto">Open public profile</button></form>
        <form method="post" style="margin-top:14px"><input type="hidden" name="action" value="profile_save"><input type="hidden" name="t" value="<?= e(sf_lo_csrf_token($pid, 'profile_save')) ?>"><div class="lo-form">
        <?php foreach (['frame' => 'frame_key', 'banner' => 'banner_key', 'title' => 'title_key'] as $kind => $field): ?><div><label><?= e(ucfirst($kind)) ?></label><select name="<?= e($field) ?>"><option value="">None</option><?php foreach ($byKind[$kind] ?? [] as $c): ?><option value="<?= e($c['cosmetic_key']) ?>"<?= (string) ($profile[$field] ?? '') === (string) $c['cosmetic_key'] ? ' selected' : '' ?>><?= e($c['cosmetic_key']) ?></option><?php endforeach; ?></select></div><?php endforeach; ?></div>
        <h3>Showcase</h3><div class="grid"><?php foreach ($cosmetics as $c): ?><label class="item" style="text-align:left"><input type="checkbox" name="showcase[]" value="<?= e($c['cosmetic_key']) ?>"<?= in_array($c['cosmetic_key'], $profile['showcase'] ?? [], true) ? ' checked' : '' ?>> <?= e($c['cosmetic_key']) ?><div class="d"><?= e($c['cosmetic_kind']) ?></div></label><?php endforeach; ?><?php if (!$cosmetics): ?><div class="item">No cosmetics unlocked yet.</div><?php endif; ?></div>
        <details class="lo-planner"><summary>Optional build goal planner — visual only</summary><p class="sub">These values are personal notes stored on your web profile. They do not add attributes, change combat power or modify your in-game character.</p><div class="lo-form"><?php foreach (['str','dex','intel','wit','luck'] as $stat): ?><div><label><?= e(strtoupper($stat)) ?> goal</label><input type="number" min="0" max="1000000" name="planner[<?= e($stat) ?>]" value="<?= (int) ($profile['planner'][$stat] ?? 0) ?>"></div><?php endforeach; ?></div></details><button style="margin-top:12px">Save profile and wardrobe</button></form></div><?php endif; ?>
    <?php } elseif ($loView === 'returnee' && sf_lo_feature_enabled($db, 'returnee')) {
        $journey = sf_lo_returnee_state($db, $player, true); ?>
        <div class="card" style="max-width:none"><h2>Returnee Journey</h2><?php if (!$journey || (int) ($journey['expires_at'] ?? 0) <= time()): ?><p class="sub">A journey starts after this hub has not been visited for at least fourteen days. New accounts do not receive an instant reward.</p><?php else: $base = $journey['baseline']; $mask = (int) $journey['claimed_mask']; $steps = [['Return to the hub', true], ['Complete 3 quests', (int)$player['questsdone']-(int)($base['questsdone']??0)>=3], ['Win 5 fights', (int)$player['fightswon']-(int)($base['fightswon']??0)>=5]]; ?><p class="sub">Expires <?= e(date('Y-m-d H:i', (int) $journey['expires_at'])) ?>.</p><div class="grid"><?php foreach ($steps as $i => [$label,$ready]): $claimed=(($mask&(1<<$i))!==0); ?><div class="item"><div class="t"><?= e($label) ?></div><?php if($claimed): ?><div class="d">Claimed</div><?php elseif($ready): ?><form method="post"><input type="hidden" name="action" value="returnee_claim"><input type="hidden" name="step" value="<?= $i ?>"><input type="hidden" name="t" value="<?= e(sf_lo_csrf_token($pid,'returnee_claim')) ?>"><button>Claim</button></form><?php else: ?><div class="d">In progress</div><?php endif; ?></div><?php endforeach; ?></div><?php endif; ?></div>
    <?php } elseif ($loView === 'mentor' && sf_lo_feature_enabled($db, 'mentorship')) {
        $relations = sf_lo_mentorship_state($db, $pid); ?>
        <div class="card" style="max-width:none"><h2>Mentorship</h2><p class="sub">Mentors must be level 200+, mentees level 50 or below. Completion at mentee level 100 grants titles only.</p><div class="notice">Your mentor code: <b><?= e(sf_lo_mentor_code($pid)) ?></b></div>
        <form method="post" class="lo-form"><input type="hidden" name="action" value="mentorship_join"><input type="hidden" name="t" value="<?= e(sf_lo_csrf_token($pid,'mentorship_join')) ?>"><div><label>Mentor code</label><input name="code" maxlength="15" required></div><button style="width:auto">Join mentor</button></form>
        <div class="lo-scroll"><table class="lo-table"><thead><tr><th>Mentor</th><th>Mentee</th><th>Mentee level</th><th>Status</th><th></th></tr></thead><tbody><?php foreach ($relations as $r): ?><tr><td><?= e($r['mentor_name']) ?></td><td><?= e($r['mentee_name']) ?></td><td><?= (int)$r['mentee_level'] ?></td><td><?= e($r['status']) ?></td><td><?php if((int)$r['mentee_id']===$pid&&$r['status']==='active'&&(int)$r['mentee_level']>=100): ?><form method="post"><input type="hidden" name="action" value="mentorship_complete"><input type="hidden" name="t" value="<?= e(sf_lo_csrf_token($pid,'mentorship_complete')) ?>"><button>Complete</button></form><?php endif; ?></td></tr><?php endforeach; ?><?php if(!$relations): ?><tr><td colspan="5">No mentorship yet.</td></tr><?php endif; ?></tbody></table></div></div>
    <?php } elseif ($loView === 'pass' && sf_lo_feature_enabled($db, 'event_pass')) {
        $state = sf_lo_pass_state($db, $pid, true); $cfg = sf_lo_config()['event_pass']; ?>
        <div class="card" style="max-width:none"><h2>Event Pass</h2><p class="sub">XP comes from capped Adventure Hub actions. Both tracks contain cosmetics only; supporter never increases stats.</p><div class="lo-kpis"><div class="lo-kpi"><b><?= (int)$state['pass_xp'] ?> XP</b><span>Progress</span></div><div class="lo-kpi"><b><?= (int)$state['supporter']===1?'Active':'Off' ?></b><span>Supporter track</span></div></div><div class="grid"><?php foreach($cfg['tiers'] as $tier=>$need): $freeDone=((int)$state['free_claim_mask']&(1<<$tier))!==0;$supportDone=((int)$state['support_claim_mask']&(1<<$tier))!==0; ?><div class="item"><div class="t">Tier <?= $tier+1 ?></div><div class="p"><?= (int)$need ?> XP</div><div class="d">Free: <?= e($cfg['free_cosmetics'][$tier]) ?><br>Support: <?= e($cfg['support_cosmetics'][$tier]) ?></div><?php if((int)$state['pass_xp'] >= (int)$need && !$freeDone): ?><form method="post"><input type="hidden" name="action" value="pass_claim"><input type="hidden" name="tier" value="<?= $tier ?>"><input type="hidden" name="track" value="free"><input type="hidden" name="t" value="<?= e(sf_lo_csrf_token($pid,'pass_claim')) ?>"><button>Claim free</button></form><?php endif; ?><?php if((int)$state['supporter']===1&&(int)$state['pass_xp'] >= (int)$need&&!$supportDone): ?><form method="post"><input type="hidden" name="action" value="pass_claim"><input type="hidden" name="tier" value="<?= $tier ?>"><input type="hidden" name="track" value="support"><input type="hidden" name="t" value="<?= e(sf_lo_csrf_token($pid,'pass_claim')) ?>"><button>Claim supporter</button></form><?php endif; ?></div><?php endforeach; ?></div></div>
    <?php } elseif ($loView === 'tower' && sf_lo_feature_enabled($db, 'endless_tower')) {
        $state=sf_lo_tower_state($db,$pid,true);$season=sf_lo_season_info();$board=sf_lo_tower_board($db,$season['key']);$attempts=(int)$state['attempt_day']===sf_lo_day_key()?(int)$state['attempts_today']:0;$left=max(0,(int)sf_lo_config()['tower']['daily_attempts']-$attempts); ?>
        <div class="card" style="max-width:none"><h2>Endless Tower</h2><p class="sub">Deterministic web encounter; it creates no core combat log and changes no arena/dungeon state.</p><div class="lo-kpis"><div class="lo-kpi"><b><?= (int)$state['floor_no'] ?></b><span>Current floor</span></div><div class="lo-kpi"><b><?= (int)$state['best_floor'] ?></b><span>Best floor</span></div><div class="lo-kpi"><b><?= $left ?></b><span>Attempts today</span></div></div><form method="post" style="margin-top:12px"><input type="hidden" name="action" value="tower_fight"><input type="hidden" name="t" value="<?= e(sf_lo_csrf_token($pid,'tower_fight')) ?>"><button>Enter current floor</button></form><div class="grid"><?php foreach([10,25,50,100,250] as $floor): ?><div class="item"><div class="t">Floor <?= $floor ?></div><?php if((int)$state['best_floor'] >= $floor): ?><form method="post"><input type="hidden" name="action" value="tower_claim"><input type="hidden" name="floor" value="<?= $floor ?>"><input type="hidden" name="t" value="<?= e(sf_lo_csrf_token($pid,'tower_claim')) ?>"><button>Claim cosmetic</button></form><?php else: ?><div class="d">Locked</div><?php endif; ?></div><?php endforeach; ?></div><div class="lo-scroll"><table class="lo-table"><thead><tr><th>#</th><th>Player</th><th>Level</th><th>Best floor</th></tr></thead><tbody><?php foreach($board as $i=>$r): ?><tr><td><?= $i+1 ?></td><td><?= e($r['name']) ?></td><td><?= (int)$r['lvl'] ?></td><td><?= (int)$r['best_floor'] ?></td></tr><?php endforeach; ?></tbody></table></div></div>
    <?php } elseif ($loView === 'community' && sf_lo_feature_enabled($db, 'community_goals')) {
        $state=sf_lo_community_state($db);$pct=min(100,(int)floor(100*$state['points']/max(1,$state['target']))); ?>
        <div class="card" style="max-width:none"><h2>Community Goal</h2><p class="sub">Only activity inside this world's Adventure Hub contributes. Damage and resource amounts are not used directly, preventing oversized values from filling the goal.</p><div class="p"><?= number_format($state['points']) ?> / <?= number_format($state['target']) ?> points</div><div class="lo-progress"><i style="width:<?= $pct ?>%"></i></div><?php if($state['points'] >= $state['target']): ?><form method="post"><input type="hidden" name="action" value="community_claim"><input type="hidden" name="t" value="<?= e(sf_lo_csrf_token($pid,'community_claim')) ?>"><button>Claim participant banner</button></form><?php endif; ?></div>
    <?php } elseif ($loView === 'godwar' && !(function_exists('mystic_enabled') && mystic_enabled()) && sf_lo_feature_enabled($db, 'god_war')) {
        $war=sf_lo_god_war($db,$pid); ?>
        <div class="card" style="max-width:none"><h2>War of Gods</h2><p class="sub">This is a read-only view of the existing normalized God Mayhem Influence season. Devotion, Favor, doctrines and relics remain in the God Mayhem page.</p><?php if(!$war): ?><div class="msg err">God Mayhem season data is unavailable.</div><?php else: $gm=gm_config(); ?><div class="lo-scroll"><table class="lo-table"><thead><tr><th>#</th><th>God</th><th>Normalized score</th><th>Raw Influence</th><th>Active followers</th></tr></thead><tbody><?php foreach($war['leaderboard'] as $i=>$r): ?><tr><td><?= $i+1 ?></td><td><?= e((string)($gm['gods'][(int)$r['god_id']]['name']??('God '.$r['god_id']))) ?></td><td><?= e(number_format((float)$r['score'],2)) ?></td><td><?= number_format((int)$r['raw']) ?></td><td><?= (int)$r['active'] ?></td></tr><?php endforeach; ?></tbody></table></div></div><?php endif; ?>
    <?php } elseif (sf_lo_feature_enabled($db, 'operations')) {
        $ops = sf_lo_operations($db, $player);
        $weeklyDone = count(array_filter($ops['weekly'], static fn($t) => $t['claimed'])); ?>
        <div class="lo-kpis"><div class="lo-kpi"><b><?= $ops['premium_active'] ? 'Active' : 'Off' ?></b><span>Premium</span></div><div class="lo-kpi"><b><?= (int) $ops['hellevator_tickets'] ?></b><span>Hellevator tickets</span></div><div class="lo-kpi"><b><?= (int) ($ops['pass']['pass_xp'] ?? 0) ?> XP</b><span>Event Pass</span></div><div class="lo-kpi"><b><?= $weeklyDone ?> / <?= count($ops['weekly']) ?></b><span>Weekly claims</span></div><div class="lo-kpi"><b><?= count($ops['orders']) ?></b><span>Recent orders</span></div><div class="lo-kpi"><b><?= count($ops['cosmetics']) ?></b><span>Cosmetics</span></div></div>
        <div class="grid" style="margin-top:14px"><div class="item"><div class="t">XP Boost</div><div class="p"><?= (int) $ops['boost_xp_until'] > time() ? e(date('Y-m-d H:i', (int) $ops['boost_xp_until'])) : 'Inactive' ?></div></div><div class="item"><div class="t">Gold Boost</div><div class="p"><?= (int) $ops['boost_gold_until'] > time() ? e(date('Y-m-d H:i', (int) $ops['boost_gold_until'])) : 'Inactive' ?></div></div></div>
    <?php } else { ?><div class="card"><div class="msg err">This Adventure Hub section is disabled.</div></div><?php }
}
