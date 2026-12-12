<?php
require("../../settings.php");

$admins = [
    ["name" => "DD", "role" => "OWNER"],
];

// Der Client schreibt poll nicht sekündlich; mit 4s flackert der Status.
// 120s passt zu den üblichen Poll-/Heartbeat-Intervallen.
$onlineGraceSeconds = 120;
$pollThreshold = time() - $onlineGraceSeconds;

$stmt = $db->prepare("SELECT poll FROM players WHERE name = :name LIMIT 1");
?>
<style>
    .sf-card {
        width: 100%;
        box-sizing: border-box;
        background: linear-gradient(180deg, rgba(18, 26, 33, 0.98), rgba(9, 14, 19, 0.98));
        border: 2px solid rgba(215, 165, 58, 0.95);
        border-radius: 10px;
        box-shadow: inset 0 0 0 1px rgba(0, 0, 0, 0.35), 0 10px 22px rgba(0, 0, 0, 0.45);
        color: #e6edf3;
        font-family: Comic Sans MS, Arial, sans-serif;
        text-align: left;
    }

    .sf-card__title {
        padding: 8px 10px;
        font-weight: 900;
        font-size: 12px;
        letter-spacing: 0.06em;
        text-transform: uppercase;
        color: #ffd76a;
        border-bottom: 2px solid rgba(215, 165, 58, 0.65);
        text-align: center;
    }

    .sf-card__body {
        padding: 10px;
    }

    .sf-support-panel {
        border: 1px solid rgba(215, 165, 58, 0.55);
        border-radius: 8px;
        padding: 8px;
        background: rgba(0, 0, 0, 0.12);
    }

    .sf-support-grid {
        display: grid;
        grid-template-columns: minmax(0, 1fr);
        align-items: center;
    }

    .sf-support-row {
        padding: 6px 0;
        border-bottom: 1px solid rgba(215, 165, 58, 0.18);
    }

    .sf-support-row:last-child {
        border-bottom: 0;
    }

    .sf-support-left {
        min-width: 0;
    }

    .sf-support-name {
        display: flex;
        align-items: center;
        gap: 6px;
        font-size: 12px;
        font-weight: 900;
        letter-spacing: 0.02em;
        line-height: 1.15;
        color: #ff4b8a;
        overflow: hidden;
        text-overflow: ellipsis;
        white-space: nowrap;
        text-transform: uppercase;
    }

    .sf-support-role {
        margin-top: 2px;
        font-size: 10px;
        font-weight: 900;
        letter-spacing: 0.08em;
        line-height: 1.1;
        color: #ffd76a;
        overflow: hidden;
        text-overflow: ellipsis;
        white-space: nowrap;
        text-transform: uppercase;
    }

    .sf-dot {
        width: 7px;
        height: 7px;
        border-radius: 999px;
        flex: 0 0 auto;
        box-shadow: 0 0 0 1px rgba(0, 0, 0, 0.4);
    }

    .sf-dot--online {
        background: #5bff88;
        box-shadow: 0 0 10px rgba(91, 255, 136, 0.45);
    }

    .sf-dot--offline {
        background: #ff4d4d;
        box-shadow: 0 0 10px rgba(255, 77, 77, 0.28);
    }
</style>

<div class="sf-card">
    <div class="sf-card__title">SUPPORT</div>
    <div class="sf-card__body">
        <div class="sf-support-panel">
            <?php foreach ($admins as $admin): ?>
                <?php
                $poll = 0;
                $stmt->execute([":name" => $admin["name"]]);
                $row = $stmt->fetch(PDO::FETCH_ASSOC);
                if ($row && isset($row["poll"])) {
                    $poll = (int)$row["poll"];
                }
                $isOnline = $poll >= $pollThreshold;
                $dotClass = $isOnline ? "sf-dot--online" : "sf-dot--offline";
                ?>
                <div class="sf-support-row">
                    <div class="sf-support-grid">
                        <div class="sf-support-left">
                            <div class="sf-support-name">
                                <span class="sf-dot <?= $dotClass ?>"></span>
                                <span><?= htmlspecialchars($admin["name"]) ?></span>
                            </div>
                            <div class="sf-support-role"><?= htmlspecialchars($admin["role"]) ?></div>
                        </div>
                    </div>
                </div>
            <?php endforeach; ?>
        </div>
    </div>
</div>
