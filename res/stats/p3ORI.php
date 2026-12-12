<?php 
require("../../settings.php");

// Aktuelles Zeitstempel minus 900 Sekunden (15 Minuten)
$time = time() - 900;

// Abfrage für die ersten 4 Top-Spieler von Honor
$qry = $db->query("SELECT * FROM players ORDER BY honor DESC LIMIT 4");

// Überprüfe, ob die Abfrage Ergebnisse liefert
if ($qry->rowCount() > 0) {
    // Ausgabe der Überschrift nur einmal
    echo "<br><center><b><font color=\"orange\">Top 4 Players</font></b></center>";

    // Schleife durch die Ergebnisse der Abfrage
    while ($row = $qry->fetch()) {
        // Überprüfe, ob der Spieler online ist (basierend auf dem Zeitstempel)
        if ($row["poll"] >= $time){
            $status = "<font color=\"lime\">Online</font>";
        } else {
            $status = "<font color=\"red\">Offline</font>";
        }
        // Ausgabe des Spielers und seines Status
        echo "<b>&nbsp;&nbsp;&nbsp;&nbsp;&nbsp;<font color=\"aqua\">" . $row["name"] . "</font>:</b> " . $status . "<br><br>";
    }
} else {
    // Ausgabe, wenn keine Spieler gefunden wurden
    echo "No top players found.";
}
?>
