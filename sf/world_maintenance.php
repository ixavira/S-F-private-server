<?php
declare(strict_types=1);

require_once __DIR__ . '/payment.php';
require_once __DIR__ . '/territory.php';
require_once __DIR__ . '/worldboss.php';
require_once __DIR__ . '/bank.php';

/** Run once per world. An unavailable provider must not block season settlement. */
function sf_world_maintenance(PDO $db): bool
{
    $jobs = [
        'territory' => static function () use ($db) {
            if (!sf_terr_enabled()) return;
            sf_terr_schema($db);
            sf_terr_maybe_end_season($db);
        },
        'boss' => static function () use ($db) {
            sf_boss_schema($db);
            sf_boss_finish_if_over($db);
        },
        'fund' => static function () use ($db) {
            sf_bank_schema($db);
            sf_bank_retry_funds($db);
        },
        'payments' => static function () use ($db) {
            if ($db->query("SHOW TABLES LIKE 'shop_orders'")->fetchColumn()) sf_pay_poll_pending($db);
        },
    ];
    $ok = true;
    foreach ($jobs as $name => $run) {
        try { $run(); }
        catch (Throwable $e) {
            if ($db->inTransaction()) $db->rollBack();
            error_log("World maintenance ($name): " . $e->getMessage());
            $ok = false;
        }
    }
    return $ok;
}
