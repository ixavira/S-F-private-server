<?php
require("../../settings.php");

function handleSQLError($query): void
{
    if (!$query) {
        die("Fehler bei der Ausfuehrung der SQL-Abfrage.");
    }
}

function fmt_int($value): string
{
    return number_format((int)$value, 0, ".", ".");
}

// Spieleranzahl
$qry = $db->query("SELECT ID FROM players");
handleSQLError($qry);
$accounts = $qry->rowCount();

// Gesperrte Konten
$qry = $db->query("SELECT ID FROM players WHERE banned > 0");
handleSQLError($qry);
$banned = $qry->rowCount();

// Online-Spieler (letzte X Minuten)
$onlineWindowMinutes = 30;
$time = time() - ($onlineWindowMinutes * 60);
$qry = $db->query("SELECT ID FROM players WHERE poll > $time");
handleSQLError($qry);
$online = $qry->rowCount();

// Online-Spieler (letzte 24h)
$time = time() - 86400;
$qry = $db->query("SELECT ID FROM players WHERE poll > $time");
handleSQLError($qry);
$online24 = $qry->rowCount();

// Records (nicht verfügbar ohne Historie)
$record30 = 0;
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
        padding: 7px 8px 8px;
    }

    .sf-stat {
        display: flex;
        align-items: center;
        justify-content: space-between;
        gap: 4px;
        padding: 5px 0;
        border-bottom: 1px solid rgba(215, 165, 58, 0.22);
    }

    .sf-stat:last-child {
        border-bottom: 0;
    }

    .sf-stat__label {
        flex: 1 1 auto;
        min-width: 0;
        font-size: 11px;
        font-weight: 900;
        letter-spacing: 0.01em;
        color: #ff4b8a;
        line-height: 1.15;
        white-space: nowrap;
        overflow: hidden;
        text-overflow: ellipsis;
    }

    .sf-stat__value {
        flex: 0 0 auto;
        font-size: 9px;
        font-weight: 900;
        letter-spacing: 0.01em;
        font-variant-numeric: tabular-nums;
        color: #ffd76a;
    }
</style>

<div class="sf-card">
    <div class="sf-card__title">INFORMATION</div>
    <div class="sf-card__body">
        <div class="sf-stat">
            <div class="sf-stat__label">Online(<?= (int)$onlineWindowMinutes ?>min)</div>
            <div class="sf-stat__value"><?= fmt_int($online) ?></div>
        </div>
        <div class="sf-stat">
            <div class="sf-stat__label">Record(<?= (int)$onlineWindowMinutes ?>min)</div>
            <div class="sf-stat__value"><?= fmt_int($record30) ?></div>
        </div>
        <div class="sf-stat">
            <div class="sf-stat__label">Online(24h)</div>
            <div class="sf-stat__value"><?= fmt_int($online24) ?></div>
        </div>
        <div class="sf-stat">
            <div class="sf-stat__label">Accounts</div>
            <div class="sf-stat__value"><?= fmt_int($accounts) ?></div>
        </div>
        <div class="sf-stat">
            <div class="sf-stat__label">Banned</div>
            <div class="sf-stat__value"><?= fmt_int($banned) ?></div>
        </div>
    </div>
</div>
