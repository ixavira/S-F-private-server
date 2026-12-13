<?php
/**
 * menu/sections/admin/events.php — ETKİNLİK KONTROLÜ (N-2)
 *
 * ★ 2026-07-28: `menu/sections/hvadmin.php` **BURAYA TAŞINDI** (kopyalanmadı — taşındı;
 *   eski dosya ve sol menüdeki "Hellevator" bağlantısı KALDIRILDI). Böylece:
 *     · yönetim tek yerde toplandı (kullanıcı isteği),
 *     · yazma noktası yine TEK — iki ekranın birbirinden ayrı düşmesi imkânsız,
 *     · her işlem artık **denetim kaydına** yazılıyor (hvadmin'de hiç yazmıyordu).
 *
 * ★ Motor burada DEĞİL: faz/çapa hesabı `sf/eventcore.php`, DoT `sf/dot.php`.
 *   Bu sayfa yalnız EKRAN + doğrulama.
 *
 * ⚠️ Hiçbir ayar `settings.php`'ye yazılmaz — hepsi `sf_settings` tablosunda,
 *    dosya düzenlemeden/PHP yeniden başlatmadan anında etkili.
 */

declare(strict_types=1);

require_once __DIR__ . '/../../../sf/eventcore.php';
require_once __DIR__ . '/../../../sf/dot.php';

/** @var PDO $db @var array $player @var string $csrf @var bool $adminPost
 *  @var string $adminMsg @var string $adminErr */

$now  = time();
$days = getHellevatorPhaseDays($db);
$dotLengths = getDotPhaseLengths($db);
$settingsStored = static function (PDO $db, array $expected): bool {
    sfSettingCacheClear();
    foreach ($expected as $key => $value) {
        if ((string) sfSettingGet($db, (string) $key, '') !== (string) $value) return false;
    }
    return true;
};

/* ═══════════════════════════ İŞLEMLER ═══════════════════════════
   CSRF kabukta (admin.php) TEK yerde doğrulanıyor; burada tekrar edilmez. */
if ($adminPost) {
    $act      = (string) ($_POST['act'] ?? '');
    $openLen  = $days['open'] * 86400;
    $claimLen = $days['claim'] * 86400;
    $dotOpenLen = $dotLengths['open'] * 86400;
    $dotGraceLen = $dotLengths['grace_hours'] * 3600;
    $dotCooldownLen = $dotLengths['cooldown'] * 86400;

    switch ($act) {
        case 'tavern_save':
        case 'tavern_auto':
            $bits = $_POST['tavern_bits'] ?? [];
            try {
                if (!is_array($bits)) throw new InvalidArgumentException('Invalid Tavern selection.');
                $value = $act === 'tavern_auto' ? 'auto' : (string) sf_tavern_event_bits($bits);
            } catch (InvalidArgumentException $err) {
                $adminErr = $err->getMessage();
                break;
            }
            $previous = sf_tavern_override($db);
            sfSettingSet($db, 'tavern_event_mask', $value);
            if (!$settingsStored($db, ['tavern_event_mask' => $value])) {
                $adminErr = 'Could not save Tavern events.';
                break;
            }
            sf_admin_audit($db, $player, 'event.tavern', 0, ['from' => $previous ?? 'auto', 'to' => $value]);
            $adminMsg = $value === 'auto' ? 'Tavern events follow the server schedule again.'
                : ($value === '0' ? 'All Tavern events are off.' : 'Tavern events updated for this world.');
            break;

        /* ─── Hellevator: döngü anahtarı ─── */
        case 'hv_loop_on':
            sfSettingSet($db, 'hellevator_loop_enabled', '1');
            sf_admin_audit($db, $player, 'event.hv_loop', 0, ['value' => 1]);
            $adminMsg = 'Hellevator cycle enabled.';
            break;
        case 'hv_loop_off':
            sfSettingSet($db, 'hellevator_loop_enabled', '0');
            sf_admin_audit($db, $player, 'event.hv_loop', 0, ['value' => 0]);
            $adminMsg = 'Hellevator cycle disabled (settings.php dates are used again).';
            break;

        /* ─── Hellevator: faza atla ───
           Çapayı geriye almak = o kadar süre geçmiş saymak. Tek kaldıraç bu. */
        case 'hv_start_now':
            sfSettingSet($db, 'hellevator_loop_enabled', '1');
            sfSettingSet($db, 'hellevator_cycle_anchor', (string) $now);
            sfSettingSet($db, 'hellevator_last_reset_cycle', '-1'); // yeni döngü sıfırlaması tetiklensin
            sf_admin_audit($db, $player, 'event.hv_start_now', 0, ['anchor' => $now]);
            $adminMsg = 'Hellevator opened now. Open phase started.';
            break;
        case 'hv_to_claim':
            sfSettingSet($db, 'hellevator_loop_enabled', '1');
            sfSettingSet($db, 'hellevator_cycle_anchor', (string) ($now - $openLen));
            sf_admin_audit($db, $player, 'event.hv_jump', 0, ['to' => 'claim']);
            $adminMsg = 'Jumped to the reward-claim phase (' . $days['claim'] . ' days).';
            break;
        case 'hv_to_cooldown':
            sfSettingSet($db, 'hellevator_loop_enabled', '1');
            sfSettingSet($db, 'hellevator_cycle_anchor', (string) ($now - $openLen - $claimLen));
            sf_admin_audit($db, $player, 'event.hv_jump', 0, ['to' => 'cooldown']);
            $adminMsg = 'Jumped to the cooldown phase (' . $days['cooldown'] . ' days).';
            break;
        case 'hv_end_phase':
            $ph        = getHellevatorPhase($now, $db);
            $shift     = max(0, (int) $ph['ends'] - $now - 60);
            $anchorRaw = sfSettingGet($db, 'hellevator_cycle_anchor', null);
            $anchor    = ($anchorRaw !== null) ? (int) $anchorRaw : $now;
            sfSettingSet($db, 'hellevator_cycle_anchor', (string) ($anchor - $shift));
            sf_admin_audit($db, $player, 'event.hv_jump', 0, ['to' => 'end_of_phase']);
            $adminMsg = 'Current phase now ends in 1 minute.';
            break;

        /* ─── Hellevator: faz uzunlukları ─── */
        case 'hv_set_days':
            foreach (['open' => 'hellevator_open_days', 'claim' => 'hellevator_claim_days',
                      'cooldown' => 'hellevator_cooldown_days'] as $k => $key) {
                $v   = (int) ($_POST[$k] ?? 0);
                $min = ($k === 'open') ? 1 : 0;   // açık faz 0 olamaz: event hiç açılmazdı
                sfSettingSet($db, $key, (string) max($min, min(365, $v)));
            }
            $days = getHellevatorPhaseDays($db);
            sf_admin_audit($db, $player, 'event.hv_days', 0, $days);
            $adminMsg = 'Phase lengths saved: ' . $days['open'] . ' / ' . $days['claim']
                . ' / ' . $days['cooldown'] . ' days.';
            break;

        /* ─── Hellevator: YALNIZ KENDİ karakterim (test) ─── */
        case 'hv_reset_me':
        case 'hv_unclaim_me':
        case 'hv_claim_me':
            $pid = (int) ($player['ID'] ?? 0);
            if ($pid <= 0) { $adminErr = 'No character.'; break; }
            if ($act === 'hv_reset_me') {
                $db->prepare("UPDATE players SET hellevator = 0, hellevator_best = 0,
                        hellevator_points = 0, hellevator_points_today = 0, hellevator_points_day = 0,
                        hellevator_last_fight = 0, hellevator_save = '',
                        hellevator_chests_yesterday = 0, hellevator_chests_collected = 0, hellevator_chests_day = 0,
                        hellevator_pending_from = 0, hellevator_pending_to = 0,
                        hellevator_daily_claim_day = 0, hellevator_daily_claim_count = 0
                    WHERE ID = :id")->execute([':id' => $pid]);
                $db->prepare('DELETE FROM hellevator_reward_claims WHERE player_id = :id')->execute([':id' => $pid]);
                $db->prepare('UPDATE players SET hellevator_reward_frame_end = 0 WHERE ID = :id')->execute([':id' => $pid]);
                /* Katılım bayrağı da sıfırlanır → giriş ekranları (i1/i2/i3) yeniden test edilebilir (D-115).
                   Kolon yeni olduğu için korumalı. */
                try { $db->prepare('UPDATE players SET hellevator_joined = 0 WHERE ID = :id')->execute([':id' => $pid]); }
                catch (Throwable $e) { }
                $adminMsg = 'Your Hellevator progress, reward records and join flag were reset.';
            } elseif ($act === 'hv_unclaim_me') {
                $db->prepare('UPDATE hellevator_reward_claims SET claimed_at = 0 WHERE player_id = :id')->execute([':id' => $pid]);
                $db->prepare('UPDATE players SET hellevator_reward_frame_end = 0 WHERE ID = :id')->execute([':id' => $pid]);
                $adminMsg = 'Your final reward is marked as UNCLAIMED again.';
            } else {
                $st = $db->prepare('UPDATE hellevator_reward_claims SET claimed_at = :t
                                    WHERE player_id = :id AND claimed_at = 0');
                $st->execute([':t' => $now, ':id' => $pid]);
                $adminMsg = 'Marked as CLAIMED (' . $st->rowCount() . ' row(s)) — no rewards were granted.';
            }
            sf_admin_audit($db, $player, 'event.hv_self', $pid, ['action' => $act]);
            break;

        /* ─── Legendary Dungeon ─── */
        case 'dot_on':
        case 'dot_off':
            $v = ($act === 'dot_on') ? '1' : '0';
            sfSettingSet($db, 'dot_enabled', $v);
            if (!$settingsStored($db, ['dot_enabled' => $v])) {
                $adminErr = 'Legendary Dungeon feature setting could not be saved.';
                break;
            }
            sf_admin_audit($db, $player, 'event.dot_enabled', 0, ['value' => $v]);
            $adminMsg = 'Legendary Dungeon ' . ($v === '1' ? 'enabled' : 'disabled') . '.';
            break;
        case 'dotloop_on':
        case 'dotloop_off':
            $v = ($act === 'dotloop_on') ? '1' : '0';
            sfSettingSet($db, 'dot_loop_enabled', $v);
            if (!$settingsStored($db, ['dot_loop_enabled' => $v])) {
                $adminErr = 'Legendary Dungeon cycle setting could not be saved.';
                break;
            }
            sf_admin_audit($db, $player, 'event.dot_loop', 0, ['value' => $v]);
            $adminMsg = 'Legendary Dungeon cycle ' . ($v === '1' ? 'enabled' : 'disabled') . '.';
            break;
        case 'dot_start_now':
            sfSettingSet($db, 'dot_enabled', '1');
            sfSettingSet($db, 'dot_loop_enabled', '1');
            sfSettingSet($db, 'dot_cycle_anchor', (string) $now);
            if (!$settingsStored($db, [
                'dot_enabled' => '1', 'dot_loop_enabled' => '1', 'dot_cycle_anchor' => (string) $now,
            ]) || (string) getDotPhase($now, $db)['phase'] !== 'open') {
                $adminErr = 'Fresh Legendary Dungeon event could not be started.';
                break;
            }
            sf_admin_audit($db, $player, 'event.dot_start_now', 0, ['anchor' => $now]);
            $adminMsg = 'A fresh Legendary Dungeon event opened now. Old runs belong to the previous event.';
            break;
        case 'dot_to_grace':
            if ($dotGraceLen <= 0) {
                $adminErr = 'Grace is configured as 0 hours. Increase it before starting the grace phase.';
                break;
            }
            $oldPhase = getDotPhase($now, $db);
            if (!in_array((string) $oldPhase['phase'], ['open', 'grace'], true)) {
                $adminErr = 'There is no open Legendary Dungeon event to move into grace.';
                break;
            }
            $newAnchor = $now - $dotOpenLen;
            sfSettingSet($db, 'dot_enabled', '1');
            sfSettingSet($db, 'dot_loop_enabled', '1');
            sfSettingSet($db, 'dot_cycle_anchor', (string) $newAnchor);
            if (!$settingsStored($db, [
                'dot_enabled' => '1', 'dot_loop_enabled' => '1', 'dot_cycle_anchor' => (string) $newAnchor,
            ])) {
                $adminErr = 'Legendary Dungeon grace phase could not be saved; active runs were not changed.';
                break;
            }
            $newPhase = getDotPhase($now, $db);
            if ((string) $newPhase['phase'] !== 'grace' || (int) $newPhase['start'] !== $newAnchor) {
                $adminErr = 'Legendary Dungeon did not enter grace; active runs were not changed.';
                break;
            }
            $retagged = dotRetagActiveEvent($db, (int) $oldPhase['start'], $newAnchor);
            sf_admin_audit($db, $player, 'event.dot_jump', 0,
                ['to' => 'grace', 'anchor' => $newAnchor, 'retagged_runs' => $retagged]);
            $adminMsg = 'Legendary Dungeon entry closed; grace started now. '
                . $retagged . ' active run(s) can still finish.';
            break;
        case 'dot_to_cooldown':
            if ($dotCooldownLen <= 0) {
                $adminErr = 'Cooldown is configured as 0 days. Increase it before starting cooldown.';
                break;
            }
            $oldPhase = getDotPhase($now, $db);
            if (!in_array((string) $oldPhase['phase'], ['open', 'grace'], true)) {
                $adminErr = 'There is no active Legendary Dungeon event to move into cooldown.';
                break;
            }
            $newAnchor = $now - $dotOpenLen - $dotGraceLen;
            sfSettingSet($db, 'dot_enabled', '1');
            sfSettingSet($db, 'dot_loop_enabled', '1');
            sfSettingSet($db, 'dot_cycle_anchor', (string) $newAnchor);
            if (!$settingsStored($db, [
                'dot_enabled' => '1', 'dot_loop_enabled' => '1', 'dot_cycle_anchor' => (string) $newAnchor,
            ]) || (string) getDotPhase($now, $db)['phase'] !== 'cooldown') {
                $adminErr = 'Legendary Dungeon cooldown phase could not be started.';
                break;
            }
            sf_admin_audit($db, $player, 'event.dot_jump', 0,
                ['to' => 'cooldown', 'anchor' => $newAnchor]);
            $adminMsg = 'Legendary Dungeon ended completely; cooldown started now.';
            break;
        case 'dot_end_phase':
            $oldPhase = getDotPhase($now, $db);
            $phaseName = (string) $oldPhase['phase'];
            if ($phaseName === 'open') {
                $newAnchor = $now + 60 - $dotOpenLen;
            } elseif ($phaseName === 'grace') {
                $newAnchor = $now + 60 - $dotOpenLen - $dotGraceLen;
            } elseif ($phaseName === 'cooldown') {
                $newAnchor = $now + 60;
            } else {
                $adminErr = 'Legendary Dungeon has no active phase to end.';
                break;
            }
            sfSettingSet($db, 'dot_enabled', '1');
            sfSettingSet($db, 'dot_loop_enabled', '1');
            sfSettingSet($db, 'dot_cycle_anchor', (string) $newAnchor);
            if (!$settingsStored($db, [
                'dot_enabled' => '1', 'dot_loop_enabled' => '1', 'dot_cycle_anchor' => (string) $newAnchor,
            ])) {
                $adminErr = 'Legendary Dungeon phase endpoint could not be saved; active runs were not changed.';
                break;
            }
            $movedPhase = getDotPhase($now, $db);
            if ((string) $movedPhase['phase'] !== $phaseName
                || abs((int) $movedPhase['ends'] - ($now + 60)) > 1) {
                $adminErr = 'Legendary Dungeon phase endpoint did not move to one minute; active runs were not changed.';
                break;
            }
            $retagged = in_array($phaseName, ['open', 'grace'], true)
                ? dotRetagActiveEvent($db, (int) $oldPhase['start'], $newAnchor)
                : 0;
            sf_admin_audit($db, $player, 'event.dot_jump', 0,
                ['to' => 'end_of_phase', 'from' => $phaseName, 'anchor' => $newAnchor,
                 'retagged_runs' => $retagged]);
            $adminMsg = 'Legendary Dungeon ' . strtoupper($phaseName) . ' phase now ends in 1 minute.';
            break;
        case 'dot_set_lengths':
            $open = max(1, min(365, (int) ($_POST['dot_open'] ?? 0)));
            $grace = max(0, min(8760, (int) ($_POST['dot_grace_hours'] ?? 0)));
            $cooldown = max(0, min(365, (int) ($_POST['dot_cooldown'] ?? 0)));
            sfSettingSet($db, 'dot_open_days', (string) $open);
            sfSettingSet($db, 'dot_grace_hours', (string) $grace);
            sfSettingSet($db, 'dot_cooldown_days', (string) $cooldown);
            if (!$settingsStored($db, [
                'dot_open_days' => (string) $open, 'dot_grace_hours' => (string) $grace,
                'dot_cooldown_days' => (string) $cooldown,
            ])) {
                $adminErr = 'Legendary Dungeon phase lengths could not be saved.';
                break;
            }
            $dotLengths = ['open' => $open, 'grace_hours' => $grace, 'cooldown' => $cooldown];
            sf_admin_audit($db, $player, 'event.dot_lengths', 0, $dotLengths);
            $adminMsg = 'Legendary Dungeon phase lengths saved.';
            break;
        case 'dot_reset_me':
            $pid = (int) ($player['ID'] ?? 0);
            if ($pid <= 0) { $adminErr = 'No character.'; break; }
            if ((string) ($_POST['confirm'] ?? '') !== 'RESET DOT') {
                $adminErr = 'Type RESET DOT to clear your Legendary Dungeon test data.';
                break;
            }
            try { $affected = dotResetPlayerData($db, $pid); }
            catch (Throwable $e) { $adminErr = 'Your Legendary Dungeon data could not be reset.'; break; }
            sf_admin_audit($db, $player, 'event.dot_self_reset', $pid, ['rows' => $affected]);
            $adminMsg = 'Your Legendary Dungeon run and career data were reset (' . $affected . ' row(s)).';
            break;

        /* ─── DoT teması (D-185) ───
           ⚠️ Geçerli tipler 1..4. Panel eklenmeden önce `getDotTiming` hâlâ
           D-168 öncesi 2× katlı listeyi ([2,4,6,8]) kabul ediyordu ve gerisini
           sessizce 4'e zorluyordu — yani treat(1)/wizard(3) seçilemezdi. */
        case 'dot_theme':
            $tip = (int) ($_POST['dot_type'] ?? 0);
            if (!in_array($tip, DOT_VALID_TYPES, true)) {
                $adminErr = 'Unknown Legendary Dungeon theme.';
                break;
            }
            sfSettingSet($db, 'dot_type', (string) $tip);
            if (!$settingsStored($db, ['dot_type' => (string) $tip])) {
                $adminErr = 'Legendary Dungeon theme could not be saved.';
                break;
            }
            sf_admin_audit($db, $player, 'event.dot_type', 0, ['type' => $tip]);
            $adminMsg = 'Legendary Dungeon theme: ' . DOT_TYPE_LABELS[$tip] . '.';
            break;

        /* ─── DoT sabit penceresi ───
           Yalnız DÖNGÜ KAPALIYKEN geçerli; döngü açıksa tarihleri çapa üretir. */
        case 'dot_window':
            $bas = strtotime((string) ($_POST['dot_start'] ?? '') . ' UTC');
            $bit = strtotime((string) ($_POST['dot_end'] ?? '') . ' UTC');
            if (!$bas || !$bit || $bit <= $bas) {
                $adminErr = 'End must be later than start.';
                break;
            }
            sfSettingSet($db, 'dot_start', (string) $bas);
            sfSettingSet($db, 'dot_end', (string) $bit);
            if (!$settingsStored($db, ['dot_start' => (string) $bas, 'dot_end' => (string) $bit])) {
                $adminErr = 'Legendary Dungeon fixed window could not be saved.';
                break;
            }
            sf_admin_audit($db, $player, 'event.dot_window', 0, ['start' => $bas, 'end' => $bit]);
            $adminMsg = 'Legendary Dungeon window updated.';
            break;

        /* ─── Aylık onur sıfırlama: OTOMATİK aç/kapat (G-2, 2026-08-02) ───
           Sıfırlamanın kendisi `sf_maybe_reset_monthly_honor()` (sf/eventcore.php)
           içinde; burada yalnız anahtar çevriliyor.
           ⚠️ Varsayılan KAPALI. Açıldığında o AY sıfırlama YAPILMAZ — fonksiyon
              `honor_last_reset` boşsa yalnız içinde bulunulan ayı işaretler,
              böylece açar açmaz herkesin onuru beklenmedik şekilde sıfırlanmaz. */
        case 'honor_auto':
            $yeni = ((string) ($_POST['enabled'] ?? '0') === '1') ? '1' : '0';
            sfSettingSet($db, 'honor_auto_reset', $yeni);
            sf_admin_audit($db, $player, 'event.honor_auto_reset', 0, ['enabled' => $yeni]);
            $adminMsg = 'Automatic monthly honor reset ' . ($yeni === '1' ? 'ENABLED' : 'DISABLED') . '.';
            break;

        /* ─── Aylık onur sıfırlama ─── */
        case 'honor_reset':
            if ((string) ($_POST['confirm'] ?? '') !== 'RESET') {
                $adminErr = 'Type RESET in the confirmation box to run the honor reset.';
                break;
            }
            try {
                $db->beginTransaction();
                $affected = (int) $db->query('SELECT COUNT(*) FROM players WHERE honor <> 1000')->fetchColumn();
                $db->exec('UPDATE players SET honor = 1000 WHERE honor <> 1000');
                sfSettingSet($db, 'honor_last_reset', (string) $now);
                $db->commit();
                sf_admin_audit($db, $player, 'event.honor_reset', 0, ['players' => $affected]);
                $adminMsg = 'Honor reset: ' . sf_admin_n($affected) . ' player(s) set back to 1000.';
            } catch (Throwable $e) {
                if ($db->inTransaction()) { $db->rollBack(); }
                $adminErr = 'Honor reset failed.';
                sf_log_game_event('admin.honor_reset_failed', ['message' => $e->getMessage()]);
            }
            break;
    }
    /* ⚠️ `sfSettingGet` istek-içi statik önbellek tutuyor; temizlenmezse aşağıdaki
       durum ESKİ değerleri gösterir ("kaydettim ama değişmedi" izlenimi). */
    sfSettingCacheClear();
    $days = getHellevatorPhaseDays($db);
    $dotLengths = getDotPhaseLengths($db);
}

/* ═══════════════════════════ DURUM ═══════════════════════════ */
$hvLoop  = isHellevatorLoopEnabled($db);
$ph      = getHellevatorPhase($now, $db);
[$gtStart, $gtEnd, $gtStyle, $gtClaimEnd] = getHellevatorTiming($now, $db);
$anchorRaw = sfSettingGet($db, 'hellevator_cycle_anchor', null);

$dotOn   = isDotEnabled($db);
$dotLoop = isDotLoopEnabled($db);
$dotOpen = isDotOpen($db, $now);
$dotTime = getDotTiming($now, $db);
$dotPhase = getDotPhase($now, $db);
$dotAnchorRaw = sfSettingGet($db, 'dot_cycle_anchor', null);

$honorLastRaw = sfSettingGet($db, 'honor_last_reset', null);
$honorLast    = ($honorLastRaw !== null) ? (int) $honorLastRaw : 0;
$honorAuto    = ((string) sfSettingGet($db, 'honor_auto_reset', '0') === '1');

$claimRows = [];
$pid = (int) ($player['ID'] ?? 0);
$dotSelf = null;
if ($pid > 0) {
    try {
        $q = $db->prepare('SELECT event_end, place, claimed_at FROM hellevator_reward_claims
                           WHERE player_id = :id ORDER BY event_end DESC LIMIT 5');
        $q->execute([':id' => $pid]);
        $claimRows = $q->fetchAll(PDO::FETCH_ASSOC) ?: [];
    } catch (Throwable $e) { }
    try {
        ensureDotSchema($db);
        $q = $db->prepare('SELECT event_start, dungeon_type, is_ultimate, status, floor, room,
                                  rooms_total, attempts, complete_runs, total_legendaries, updated_at
                           FROM dot_state WHERE player_id = :id LIMIT 1');
        $q->execute([':id' => $pid]);
        $row = $q->fetch(PDO::FETCH_ASSOC);
        if (is_array($row) && $row) $dotSelf = $row;
    } catch (Throwable $e) { }
}

$phaseLabel = ['open' => 'OPEN', 'claim' => 'REWARD CLAIM', 'cooldown' => 'COOLDOWN', 'off' => 'OFF'][$ph['phase']] ?? '?';
$badge = static fn(bool $on, string $y = 'enabled', string $n = 'disabled'): string =>
    '<span class="badge ' . ($on ? 'b-on' : 'b-off') . '">' . ($on ? $y : $n) . '</span>';
$fmt = static fn(int $t): string => $t > 0 ? date('Y-m-d H:i', $t) : '—';

$cycleLenDays  = (int) ($days['open'] + $days['claim'] + $days['cooldown']);
$anchorAgeDays = ($anchorRaw !== null) ? (int) floor(($now - (int) $anchorRaw) / 86400) : -1;
$dotCycleHours = ($dotLengths['open'] + $dotLengths['cooldown']) * 24 + $dotLengths['grace_hours'];
$dotPhaseLabel = [
    'open' => 'OPEN', 'grace' => 'GRACE', 'cooldown' => 'COOLDOWN',
    'disabled' => 'DISABLED', 'off' => 'OFF',
][(string) $dotPhase['phase']] ?? '?';
$dotStatusLabels = [
    DOT_STATUS_NONE => 'no active run', DOT_STATUS_DECISION => 'choosing a door',
    DOT_STATUS_STEP1 => 'room step 1', DOT_STATUS_STEP2 => 'room step 2',
    DOT_STATUS_STEP3 => 'room step 3', DOT_STATUS_ROOM_DONE => 'room completed',
    DOT_STATUS_DEAD => 'dead / recovering', DOT_STATUS_COMPLETED => 'run completed',
];
?>

<?php if ($adminMsg !== ''): ?><div class="msg"><?= e($adminMsg) ?></div><?php endif; ?>
<?php if ($adminErr !== ''): ?><div class="msg err"><?= e($adminErr) ?></div><?php endif; ?>

<?php
$manualMask = sf_tavern_override($db);
$activeMask = $manualMask ?? (int)($GLOBALS['scheduledTavernMask'] ?? sf_event_mask());
$availableEvents = sf_event_list_from_mask(sf_tavern_event_bits(array_keys(sf_event_display_map())));
?>
<h2>Tavern events</h2>
<form method="post" class="panel">
  <input type="hidden" name="t" value="<?= e($csrf) ?>">
  <div class="row"><span>World <?= (int)($GLOBALS['sfServerNo'] ?? 1) ?></span>
    <strong><?= $manualMask === null ? 'Server schedule' : ($manualMask === 0 ? 'Events off' : 'Manual selection') ?></strong>
  </div>
  <p class="adm-note">Select any combination. Saving with all boxes cleared turns events off.
    Your selection stays active until you restore the server schedule.</p>
  <div style="display:grid;grid-template-columns:repeat(auto-fit,minmax(min(100%,240px),1fr));gap:8px;margin:12px 0">
    <?php foreach ($availableEvents as $event): ?>
      <label style="display:flex;align-items:center;gap:9px;padding:8px;border:1px solid var(--ui-divider);border-radius:9px;cursor:pointer">
        <input type="checkbox" name="tavern_bits[]" value="<?= (int)$event['bit'] ?>" style="width:auto;margin:0"
          <?= ($activeMask & (1 << $event['bit'])) ? 'checked' : '' ?>>
        <img src="/shop/img/events/<?= e($event['icon']) ?>" width="28" height="28" alt="">
        <span><?= e($event['name']) ?></span>
      </label>
    <?php endforeach; ?>
  </div>
  <div class="btnrow" style="gap:8px;flex-wrap:wrap">
    <button class="btn" type="submit" name="act" value="tavern_save">Save Tavern events</button>
    <button class="btn" type="submit" name="act" value="tavern_auto">Restore server schedule</button>
  </div>
  <p class="adm-note">Players receive event updates on their next refresh. Quest multipliers apply to new offers.
    Daily allowances update on the next daily reset.</p>
</form>

<h2>Hellevator — state</h2>
<div class="panel">
  <div class="row"><span>Cycle</span><span><?= $badge($hvLoop) ?></span></div>
  <div class="row"><span>Phase</span><span><b><?= e($phaseLabel) ?></b></span></div>
  <div class="row"><span>Phase ends in</span><span><?= e((int) $ph['ends'] > $now ? sf_admin_ago((int) $ph['ends'] - $now) : '—') ?></span></div>
  <div class="row"><span>Open window</span><span><?= e($fmt((int) $ph['start'])) ?> → <?= e($fmt((int) $ph['end'])) ?></span></div>
  <div class="row"><span>Reward claim ends</span><span><?= e($fmt((int) $ph['claimEnd'])) ?></span></div>
  <div class="row"><span>Next opening</span><span><?= e($fmt((int) $ph['nextStart'])) ?></span></div>
  <div class="row"><span>Cycle length</span><span><?= $cycleLenDays ?> days
    (<?= (int) $days['open'] ?> open / <?= (int) $days['claim'] ?> claim / <?= (int) $days['cooldown'] ?> cooldown)</span></div>
  <div class="row"><span>Cycle anchor</span><span><?= $anchorRaw !== null ? e($fmt((int) $anchorRaw)) : 'not set' ?></span></div>
  <?php /* ⚠️ "31 gün diyor, 40 olmalıydı" şikâyetinin sebebi: döngüyü AÇMAK çapayı
           taşımaz, faz eski çapadan hesaplanır. Bu satır durumu açıkça söyler. */ ?>
  <?php if ($hvLoop && $anchorAgeDays > $cycleLenDays): ?>
    <div class="row"><span>⚠️ Note</span><span>
      Anchor is <?= (int) $anchorAgeDays ?> days old — the phase above is computed from it.
      Use <b>Open now</b> to restart the cycle from this moment.
    </span></div>
  <?php endif; ?>
  <div class="row"><span>gttime sent to client</span><span><code><?= (int) $gtStart ?>/<?= (int) $gtEnd ?>/<?= (int) $gtStyle ?>/<?= (int) $gtClaimEnd ?></code></span></div>
</div>
<p class="adm-note">
  Cycle order: <b>OPEN</b> (<?= (int) $days['open'] ?>d) → <b>REWARD CLAIM</b> (<?= (int) $days['claim'] ?>d)
  → <b>COOLDOWN</b> (<?= (int) $days['cooldown'] ?>d) → repeats.
</p>

<h2 style="margin-top:18px">Hellevator — controls</h2>
<div class="panel">
  <form method="post" class="btnrow" style="gap:8px;flex-wrap:wrap">
    <input type="hidden" name="t" value="<?= e($csrf) ?>">
    <?php /* ⚠️ 2026-08-09 — BLOKLAYAN `onclick="return confirm(...)"` KALDIRILDI.
             `confirm()` false dönerse form HİÇ gönderilmez ve düğme sessizce ölür.
             Tarayıcılar aynı sayfada üst üste diyalog görünce "bu sayfanın başka
             diyalog oluşturmasını engelle" seçeneği sunuyor; kullanıcı işaretlerse
             `confirm()` artık SORMADAN false döner ⇒ "tıklıyorum, sadece tık sesi
             geliyor, hiçbir şey olmuyor". Kullanıcı bunu birebir yaşadı.
             Bu işlem YIKICI DEĞİL (çapa geri alınabilir, diğer düğmelerle faza
             atlanabilir) ve her tıklama zaten denetim kaydına yazılıyor —
             onay diyaloğunun bedeli faydasından büyük. */ ?>
    <button class="btn" type="submit" name="act" value="hv_start_now">Open now</button>
    <button class="btn" type="submit" name="act" value="hv_to_claim">Jump to reward claim</button>
    <button class="btn" type="submit" name="act" value="hv_to_cooldown">Jump to cooldown</button>
    <button class="btn" type="submit" name="act" value="hv_end_phase">End phase in 1 min</button>
    <?php if ($hvLoop): ?>
      <button class="btn adm-danger" type="submit" name="act" value="hv_loop_off">Disable cycle</button>
    <?php else: ?>
      <button class="btn" type="submit" name="act" value="hv_loop_on">Enable cycle</button>
    <?php endif; ?>
  </form>
  <p class="adm-note">
    <b>Enable cycle</b> only turns the switch on — it does <b>not</b> move the anchor, so the
    current phase is whatever the old anchor produces. To start fresh use <b>Open now</b>.
  </p>
</div>

<h2 style="margin-top:18px">Hellevator — phase lengths (days)</h2>
<form method="post" class="panel">
  <input type="hidden" name="t" value="<?= e($csrf) ?>">
  <div class="adm-form">
    <div><label>Open</label><input name="open" type="number" min="1" max="365" value="<?= (int) $days['open'] ?>"></div>
    <div><label>Reward claim</label><input name="claim" type="number" min="0" max="365" value="<?= (int) $days['claim'] ?>"></div>
    <div><label>Cooldown</label><input name="cooldown" type="number" min="0" max="365" value="<?= (int) $days['cooldown'] ?>"></div>
    <div><button class="btn" type="submit" name="act" value="hv_set_days">Save</button></div>
  </div>
  <p class="adm-note">
    Open must be at least 1 day — 0 would mean the event never opens. Stored in
    <code>sf_settings</code>: no file edit, no restart.
  </p>
</form>

<h2 style="margin-top:18px">Hellevator — my own character <span class="hint">(testing)</span></h2>
<div class="panel">
  <?php if (!$claimRows): ?>
    <div class="empty">No final-reward records for your character.</div>
  <?php else: ?>
    <?php foreach ($claimRows as $r): ?>
      <div class="row">
        <span>Event ended <?= e($fmt((int) $r['event_end'])) ?></span>
        <span>rank <?= (int) $r['place'] ?> ·
          <?= ((int) $r['claimed_at'] > 0)
              ? '<span class="badge b-on">claimed</span>'
              : '<span class="badge b-soon">not claimed</span>' ?></span>
      </div>
    <?php endforeach; ?>
  <?php endif; ?>
  <form method="post" class="btnrow" style="margin-top:10px;gap:8px;flex-wrap:wrap">
    <input type="hidden" name="t" value="<?= e($csrf) ?>">
    <button class="btn" type="submit" name="act" value="hv_unclaim_me">Mark as NOT claimed</button>
    <button class="btn" type="submit" name="act" value="hv_claim_me">Mark as CLAIMED</button>
    <button class="btn adm-danger" type="submit" name="act" value="hv_reset_me"
            onclick="return confirm('Reset YOUR Hellevator progress, chests and reward records?')">Reset my data</button>
  </form>
  <p class="adm-note">
    These touch <b>only your own</b> character — never other players. "Reset my data" also clears
    the join flag, so the three intro screens (city reminder → portal → info) can be tested again.
    Server-wide progress reset happens automatically when a new cycle starts.
  </p>
</div>

<h2 style="margin-top:18px">Legendary Dungeon — state</h2>
<div class="panel">
  <div class="row"><span>Feature</span><span><?= $badge($dotOn) ?></span></div>
  <div class="row"><span>Cycle</span><span><?= $badge($dotLoop) ?></span></div>
  <div class="row"><span>Phase</span><span><b><?= e($dotPhaseLabel) ?></b></span></div>
  <div class="row"><span>Phase ends in</span><span><?= e((int) $dotPhase['ends'] > $now
      ? sf_admin_ago((int) $dotPhase['ends'] - $now) : '—') ?></span></div>
  <div class="row"><span>Entry window</span><span><?= e($fmt((int) $dotPhase['start'])) ?> → <?= e($fmt((int) $dotPhase['end'])) ?></span></div>
  <div class="row"><span>Grace ends</span><span><?= e($fmt((int) $dotPhase['graceEnd'])) ?></span></div>
  <div class="row"><span>Next opening</span><span><?= e($fmt((int) $dotPhase['nextStart'])) ?></span></div>
  <div class="row"><span>Cycle length</span><span><?= (int) $dotCycleHours ?> hours
    (<?= (int) $dotLengths['open'] ?>d open / <?= (int) $dotLengths['grace_hours'] ?>h grace /
     <?= (int) $dotLengths['cooldown'] ?>d cooldown)</span></div>
  <div class="row"><span>Cycle anchor</span><span><?= $dotAnchorRaw !== null ? e($fmt((int) $dotAnchorRaw)) : 'not set' ?></span></div>
  <div class="row"><span>Theme</span><span><?= e(DOT_TYPE_LABELS[(int) $dotPhase['type']] ?? '?') ?></span></div>
  <div class="row"><span>iadungeontime sent to client</span><span><code><?= implode('/', array_map('intval', $dotTime)) ?></code></span></div>
</div>
<p class="adm-note">
  Cycle order: <b>OPEN</b> (new runs may start) → <b>GRACE</b> (only existing runs may finish)
  → <b>COOLDOWN</b> (fully closed) → repeats.
</p>

<h2 style="margin-top:18px">Legendary Dungeon — controls</h2>
<div class="panel">
  <form method="post" class="btnrow" style="gap:8px;flex-wrap:wrap">
    <input type="hidden" name="t" value="<?= e($csrf) ?>">
    <button class="btn" type="submit" name="act" value="dot_start_now">Start fresh now</button>
    <button class="btn" type="submit" name="act" value="dot_to_grace">Start grace now</button>
    <button class="btn" type="submit" name="act" value="dot_to_cooldown">Start cooldown now</button>
    <button class="btn" type="submit" name="act" value="dot_end_phase">End phase in 1 min</button>
    <?php if ($dotLoop): ?>
      <button class="btn adm-danger" type="submit" name="act" value="dotloop_off">Disable cycle</button>
    <?php else: ?>
      <button class="btn" type="submit" name="act" value="dotloop_on">Enable cycle</button>
    <?php endif; ?>
    <?php if ($dotOn): ?>
      <button class="btn adm-danger" type="submit" name="act" value="dot_off">Disable feature</button>
    <?php else: ?>
      <button class="btn" type="submit" name="act" value="dot_on">Enable feature</button>
    <?php endif; ?>
  </form>
  <p class="adm-note">
    <b>Start fresh now</b> creates a new event identity for everyone. Old unfinished runs stop
    appearing and players enter a new dungeon on their next visit; career totals remain stored.
    <b>Start grace now</b> closes new entry but preserves currently active runs so they can finish.
    Phase controls do not use browser confirmation dialogs, so blocked dialogs cannot make a button
    silently do nothing; every action is still written to the admin audit log.
  </p>
</div>

<h2 style="margin-top:18px">Legendary Dungeon — phase lengths</h2>
<form method="post" class="panel">
  <input type="hidden" name="t" value="<?= e($csrf) ?>">
  <div class="adm-form">
    <div><label>Open (days)</label><input name="dot_open" type="number" min="1" max="365" value="<?= (int) $dotLengths['open'] ?>"></div>
    <div><label>Grace (hours)</label><input name="dot_grace_hours" type="number" min="0" max="8760" value="<?= (int) $dotLengths['grace_hours'] ?>"></div>
    <div><label>Cooldown (days)</label><input name="dot_cooldown" type="number" min="0" max="365" value="<?= (int) $dotLengths['cooldown'] ?>"></div>
    <div><button class="btn" type="submit" name="act" value="dot_set_lengths">Save</button></div>
  </div>
  <p class="adm-note">Stored in <code>sf_settings</code>; no file edit or PHP restart is required.</p>
</form>

<h2 style="margin-top:18px">Legendary Dungeon — my own character <span class="hint">(testing)</span></h2>
<div class="panel">
  <?php if (!$dotSelf): ?>
    <div class="empty">No Legendary Dungeon data for your character.</div>
  <?php else: ?>
    <?php $dotSelfCurrent = (int) $dotSelf['event_start'] === (int) $dotPhase['start']; ?>
    <div class="row"><span>Run</span><span><?= $badge($dotSelfCurrent, 'current event', 'previous event') ?></span></div>
    <div class="row"><span>Status</span><span><?= e($dotStatusLabels[(int) $dotSelf['status']] ?? ('unknown #' . (int) $dotSelf['status'])) ?></span></div>
    <div class="row"><span>Room</span><span><?= (int) $dotSelf['room'] ?>/<?= (int) $dotSelf['rooms_total'] ?> · floor <?= (int) $dotSelf['floor'] ?></span></div>
    <div class="row"><span>Mode / theme</span><span><?= (int) $dotSelf['is_ultimate'] === 1 ? 'Ultimate' : 'Normal' ?> ·
      <?= e(DOT_TYPE_LABELS[(int) $dotSelf['dungeon_type']] ?? ('type ' . (int) $dotSelf['dungeon_type'])) ?></span></div>
    <div class="row"><span>Event / updated</span><span><?= e($fmt((int) $dotSelf['event_start'])) ?> · <?= e($fmt((int) $dotSelf['updated_at'])) ?></span></div>
    <div class="row"><span>Career</span><span><?= (int) $dotSelf['attempts'] ?> attempt(s) this event ·
      <?= (int) $dotSelf['complete_runs'] ?> completed · <?= (int) $dotSelf['total_legendaries'] ?> legendary item(s)</span></div>
  <?php endif; ?>
  <form method="post" class="adm-form" style="margin-top:10px">
    <input type="hidden" name="t" value="<?= e($csrf) ?>">
    <div><label>Type RESET DOT to confirm</label>
      <input type="text" name="confirm" placeholder="RESET DOT" autocomplete="off"></div>
    <div><button class="btn adm-danger" type="submit" name="act" value="dot_reset_me">Reset my data</button></div>
  </form>
  <p class="adm-note">
    This deletes only <b>your own</b> <code>dot_state</code> row, including run and career counters.
    It never changes another player's data. Use it after <b>Start fresh now</b> when you want a
    completely clean first-entry test.
  </p>
</div>

<h2 style="margin-top:18px">Legendary Dungeon — theme</h2>
<form method="post" class="panel">
  <input type="hidden" name="t" value="<?= e($csrf) ?>">
  <div class="row">
    <span>Active</span>
    <span><b><?= e(DOT_TYPE_LABELS[(int) ($dotTime[0] ?? 4)] ?? '?') ?></b></span>
  </div>
  <div class="adm-form" style="margin-top:10px">
    <div>
      <label>Theme</label>
      <select name="dot_type">
        <?php foreach (DOT_TYPE_LABELS as $tid => $tlabel): ?>
          <option value="<?= (int) $tid ?>"<?= ((int) ($dotTime[0] ?? 4) === (int) $tid) ? ' selected' : '' ?>>
            <?= e($tlabel) ?>
          </option>
        <?php endforeach; ?>
      </select>
    </div>
    <div><button class="btn" type="submit" name="act" value="dot_theme">Save theme</button></div>
  </div>
  <p class="adm-note">
    Each theme has its own monsters, bosses and room art — all four were verified against the
    client's own <code>dot_monster_mapping_*</code> tables, so any of them can be opened.
    Players already inside a run keep their current map until it ends.
  </p>
</form>

<h2 style="margin-top:18px">Legendary Dungeon — fixed window <span class="hint">(cycle off only)</span></h2>
<form method="post" class="panel">
  <input type="hidden" name="t" value="<?= e($csrf) ?>">
  <div class="adm-form">
    <div><label>Start (UTC)</label>
      <input name="dot_start" type="datetime-local"
             value="<?= e(gmdate('Y-m-d\TH:i', max(0, (int) ($dotTime[1] ?? 0)) ?: $now)) ?>"></div>
    <div><label>End (UTC)</label>
      <input name="dot_end" type="datetime-local"
             value="<?= e(gmdate('Y-m-d\TH:i', max(0, (int) ($dotTime[2] ?? 0)) ?: $now + 864000)) ?>"></div>
    <div><button class="btn" type="submit" name="act" value="dot_window">Save window</button></div>
  </div>
  <p class="adm-note">
    Ignored while the cycle is enabled — then the dates come from the cycle anchor.
    Stored in <code>sf_settings</code>: no file edit, no restart.
  </p>
</form>

<h2 style="margin-top:18px">Monthly honor reset</h2>
<div class="panel">
  <div class="row"><span>Last reset</span><span><?= e($honorLast > 0 ? $fmt($honorLast) : 'never') ?></span></div>
  <div class="row"><span>Automatic monthly reset</span>
    <span><b style="color:<?= $honorAuto ? '#6c6' : '#c66' ?>"><?= $honorAuto ? 'ENABLED' : 'DISABLED' ?></b></span></div>
  <form method="post" style="margin-top:10px">
    <input type="hidden" name="t" value="<?= e($csrf) ?>">
    <input type="hidden" name="enabled" value="<?= $honorAuto ? '0' : '1' ?>">
    <button class="btn" type="submit" name="act" value="honor_auto"><?= $honorAuto ? 'Disable' : 'Enable' ?> automatic reset</button>
  </form>
  <p class="adm-note">
    Automatic reset fires on the <b>first request of a new month</b> (server timezone),
    not on a 30-day timer — so DST cannot shift it.
    ⚠️ Turning it on does <b>not</b> reset anything immediately: the current month is
    just marked as done, so nobody loses honor unexpectedly.
  </p>
  <form method="post" style="margin-top:10px">
    <input type="hidden" name="t" value="<?= e($csrf) ?>">
    <div class="adm-form">
      <div><label>Type RESET to confirm</label>
        <input type="text" name="confirm" placeholder="RESET" autocomplete="off"></div>
      <div><button class="btn adm-danger" type="submit" name="act" value="honor_reset"
            onclick="return confirm('Set honor back to 1000 for EVERY player?\n\nThis cannot be undone.')">Run honor reset</button></div>
    </div>
  </form>
  <p class="adm-note">
    ⚠️ Affects <b>every</b> player and <b>cannot be undone</b> — hence the typed confirmation on
    top of the browser dialog. The number of affected rows goes to the audit log.
  </p>
</div>
