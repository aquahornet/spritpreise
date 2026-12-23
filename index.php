<?php
/*
===============================================================================
  DATEI: index.php (Startseite / Hauptübersicht)
===============================================================================
  Zweck:
    Zeigt die aktuelle Übersicht der Spritpreise (aus Tabelle `preise`) sowie
    eine Zusammenfassung der Fahrzeug-Tankstatistiken (aus Tabelle `tankdaten`).

  Verwendete Dateien & Datenbank-Tabellen:
    - .env               : Zugangsdaten für die MySQL-Datenbank
    - Tabelle `preise`   : Gespeicherte Tankerkönig-Preise (befüllt per fetch_prices.php)
    - Tabelle `tankdaten`: Importierte Fuelio-Tankbelege (befüllt per sync_fuelio.py)
    - last_sync.txt      : Zeitstempel des letzten Fuelio-Imports

  Verlinkte Unterseiten:
    - monthly_stats.php  : Monatliche Statistiken (Preise & Fahrzeuge)
    - details.php        : Detailansicht & Verlauf einer einzelnen Tankstelle
    - vehicle_details.php: Detaillierter Tankverlauf eines einzelnen Fahrzeugs

  Aufbau dieser Datei:
    1. Fehleranzeige & .env-Konfiguration laden
    2. Datenbankverbindung & Zeitzone einrichten
    3. Tankstellen-Namen zuordnen & aktuelle Spritpreise abfragen
    4. Fahrzeugdaten laden & Verbrauch/Kosten berechnen
    5. Letzten Sync-Zeitpunkt aus Datei lesen
    6. HTML-Kopfbereich & CSS-Styling
    7. HTML-Ausgabe (Spritpreistabelle & Fahrzeugtabelle)
===============================================================================
*/

// ----------------------------------------------------------------------------
// 1. FEHLERANZEIGE & .env-DATEI LADEN
// ----------------------------------------------------------------------------

// PHP-Fehler direkt im Browser anzeigen (hilfreich bei der Fehlersuche)
ini_set('display_errors', 1);
ini_set('display_startup_errors', 1);
error_reporting(E_ALL);

// Die .env-Datei enthält sensible Zugangsdaten im Format SCHLUESSEL=WERT.
// Wir lesen sie Zeile für Zeile ein und legen jeden Wert in $_ENV und putenv() ab.
if (file_exists(__DIR__ . '/.env')) {
    foreach (file(__DIR__ . '/.env', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
        $line = trim($line);

        // Leere Zeilen oder Kommentarzeilen (beginnen mit #) überspringen
        if ($line === '' || strpos($line, '#') === 0) continue;

        // Am ersten '='-Zeichen in Schlüssel (links) und Wert (rechts) aufteilen
        $pos = strpos($line, '=');
        if ($pos !== false) {
            $name = trim(substr($line, 0, $pos));
            // Eventuelle Leerzeichen und Anführungszeichen rund um den Wert entfernen
            $value = trim(substr($line, $pos + 1), " \t\n\r\0\x0B\"'");
            $_ENV[$name] = $value;
            putenv("$name=$value");
        }
    }
}

// Zeitzone für alle PHP-Datumsfunktionen auf deutsche Ortszeit setzen
date_default_timezone_set('Europe/Berlin');

// ----------------------------------------------------------------------------
// 2. DATENBANKVERBINDUNG EINRICHTEN
// ----------------------------------------------------------------------------

// Zugangsdaten aus $_ENV bzw. Umgebungsvariablen auslesen (Host fällt auf 'localhost' zurück)
$db_host = $_ENV['DB_HOST'] ?? getenv('DB_HOST') ?: 'localhost';
$db_user = $_ENV['DB_USER'] ?? getenv('DB_USER') ?: null;
$db_pass = $_ENV['DB_PASS'] ?? getenv('DB_PASS') ?: null;
$db_name = $_ENV['DB_NAME'] ?? getenv('DB_NAME') ?: null;

// Abbruch mit verständlicher Meldung, falls wichtige Zugangsdaten fehlen
if ($db_user === null || $db_name === null) {
    die("Fehler: Datenbank-Konfiguration fehlt. Bitte stelle sicher, dass die .env-Datei auf dem Server existiert (Hinweis: Dein rsync-Befehl schließt .env-Dateien aus).");
}

// Verbindung zur MySQL-/MariaDB-Datenbank aufbauen
$conn = new mysqli($db_host, $db_user, $db_pass, $db_name);
if ($conn->connect_error) {
    die("Verbindung fehlgeschlagen: " . $conn->connect_error);
}

// Zeitzone der Datenbank-Sitzung an PHP angleichen (z.B. '+01:00' oder '+02:00'),
// damit Zeitstempel aus der DB zur lokalen Zeit passen.
$conn->query("SET time_zone = '" . date('P') . "'");

// ----------------------------------------------------------------------------
// 3. TANKSTELLEN-MAPPING & AKTUELLE SPRITPREISE ABFRAGEN
// ----------------------------------------------------------------------------

// Ordnet die kryptischen Tankerkönig-IDs (UUIDs) lesbaren Namen und Adressen zu.
// Neue Tankstellen müssen hier manuell ergänzt werden; unbekannte IDs werden als ID angezeigt.
$stationNames = [
    'de4ab744-fb65-4998-8666-bbf110e42dcd' => 'ENI (Münchner Str. 121A/1, Unterhaching)',
    'e9e805ea-8f6d-4450-9fcb-bacad82e4c7a' => 'ELAN (Münchner Str. 92, Unterhaching)',
    '9826b023-5719-48c0-9571-e16641777879' => 'Bavaria Petrol (Grünwalder Weg 42, Unterhaching)',
    '1cf17a0c-0091-4ea4-a12d-3ccf944c1947' => 'Bavaria Petrol (Unterhachinger Str. 28a, Ottobrunn)',
    '0186b46d-eeba-4a5a-8982-76be5acf8dee' => 'Bavaria Petrol (Eugen-Sänger-Ring 1, Brunnthal)'
];

// SQL-Abfrage für die aktuellsten Daten je Tankstelle:
//   - Die äußere Abfrage holt alle eindeutigen station_id aus `preise`.
//   - `isOpen` und `timestamp` kommen vom allerneuesten Eintrag der jeweiligen Station.
//   - Bei `diesel`, `e5` und `e10` wird zusätzlich `IS NOT NULL` geprüft: Ist eine
//     Tankstelle aktuell geschlossen (Preise = NULL), wird trotzdem der letzte bekannte
//     Preis angezeigt (und im HTML weiter unten ausgegraut dargestellt).
//   - `ORDER BY diesel ASC` sortiert die günstigste Diesel-Tankstelle ganz nach oben.
$sql = "SELECT 
            s.station_id,
            (SELECT isOpen FROM preise WHERE station_id = s.station_id ORDER BY timestamp DESC LIMIT 1) as isOpen,
            (SELECT timestamp FROM preise WHERE station_id = s.station_id ORDER BY timestamp DESC LIMIT 1) as timestamp,
            (SELECT diesel FROM preise WHERE station_id = s.station_id AND diesel IS NOT NULL ORDER BY timestamp DESC LIMIT 1) as diesel,
            (SELECT e5 FROM preise WHERE station_id = s.station_id AND e5 IS NOT NULL ORDER BY timestamp DESC LIMIT 1) as e5,
            (SELECT e10 FROM preise WHERE station_id = s.station_id AND e10 IS NOT NULL ORDER BY timestamp DESC LIMIT 1) as e10
        FROM (SELECT DISTINCT station_id FROM preise) s
        ORDER BY diesel ASC";

$result = $conn->query($sql);

// ----------------------------------------------------------------------------
// 4. FAHRZEUGDATEN ABFRAGEN & STATISTIKEN BERECHNEN
// ----------------------------------------------------------------------------

$vehicles_stats = []; // Nimmt am Ende je Fahrzeug die berechneten Kennzahlen auf
$table_exists = false;

// Vorab prüfen, ob die Tabelle `tankdaten` überhaupt existiert, damit die Seite
// nicht mit einem SQL-Fehler abbricht, falls noch nie ein Sync gelaufen ist.
$check_table = $conn->query("SHOW TABLES LIKE 'tankdaten'");
if ($check_table && $check_table->num_rows > 0) {
    $table_exists = true;
}

if ($table_exists) {
    // Alle Tankvorgänge laden, sortiert nach Fahrzeug und aufsteigendem Kilometerstand
    $sql_tank = "SELECT fahrzeug, km_stand, liter, preis FROM tankdaten ORDER BY fahrzeug, km_stand ASC";
    if ($result_tank = $conn->query($sql_tank)) {

        // Schritt A: Zeilen nach Fahrzeugname gruppieren (z.B. $raw_data['Opel Insignia CT'] = [...])
        $raw_data = [];
        while ($row = $result_tank->fetch_assoc()) {
            $raw_data[$row['fahrzeug']][] = $row;
        }

        // Schritt B: Für jedes Fahrzeug Summen, Strecke und Durchschnittsverbrauch berechnen
        foreach ($raw_data as $vehicle => $entries) {
            $total_liters = 0;           // Gesamt getankte Liter (inkl. Startbetankung)
            $total_cost = 0;             // Gesamtkosten in Euro
            $min_km = null;              // Niedrigster erfasster Kilometerstand
            $max_km = null;              // Höchster erfasster Kilometerstand
            $liters_for_consumption = 0; // Liter für Verbrauchsrechnung (ohne Startbetankung)

            foreach ($entries as $index => $entry) {
                $liter = (float)$entry['liter'];
                $preis = (float)$entry['preis'];
                $km = (float)$entry['km_stand'];

                $total_liters += $liter;
                $total_cost += $liter * $preis;

                // Kleinsten und größten Kilometerstand mitführen
                if ($min_km === null || $km < $min_km) $min_km = $km;
                if ($max_km === null || $km > $max_km) $max_km = $km;

                // Erste Betankung ($index === 0) zählt nicht zum Verbrauch, weil dazu noch
                // keine vorherige gefahrene Strecke bekannt ist (reiner Start-Kilometerstand).
                if ($index > 0) {
                    $liters_for_consumption += $liter;
                }
            }

            // Gesamte erfasste Strecke = höchster minus niedrigster Kilometerstand
            $distance = ($max_km !== null && $min_km !== null) ? ($max_km - $min_km) : 0;

            // Durchschnittsverbrauch in Litern pro 100 km berechnen (Division durch 0 verhindern)
            $avg_consumption = 0;
            if ($distance > 0) {
                $avg_consumption = ($liters_for_consumption / $distance) * 100;
            }

            // Ergebnis für die spätere HTML-Ausgabe speichern
            $vehicles_stats[] = [
                'name' => $vehicle,
                'total_liters' => $total_liters,
                'total_cost' => $total_cost,
                'distance' => $distance,
                'avg_consumption' => $avg_consumption
            ];
        }
    }
}

// ----------------------------------------------------------------------------
// 5. LETZTEN SYNC-ZEITPUNKT AUSLESEN
// ----------------------------------------------------------------------------

// sync_fuelio.py schreibt nach jedem Durchlauf das Datum/Uhrzeit in last_sync.txt.
// Hier lesen wir diesen Zeitstempel aus und formatieren ihn deutsch (TT.MM.JJJJ HH:MM).
$last_sync_time = 'unbekannt';
$sync_file = __DIR__ . '/last_sync.txt';
if (file_exists($sync_file)) {
    $file_content = trim(file_get_contents($sync_file));
    if ($file_content) {
        $last_sync_time = date("d.m.Y H:i", strtotime($file_content));
    }
}
?>

<!DOCTYPE html>
<html lang="de">
<head>
    <meta charset="UTF-8">
    <!-- Sorgt auf Smartphones für korrekte Skalierung statt verkleinerter Desktop-Ansicht -->
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Spritpreise</title>

    <!-- ================================================================== -->
    <!-- 6. CSS-STYLING (Aussehen, Farben, Tabellen & Smartphone-Ansicht)   -->
    <!-- ================================================================== -->
    <style>
        /* Grundlayout der Seite: hellgrauer Hintergrund und zentrierte weiße Karte */
        body { font-family: sans-serif; background-color: #f4f4f9; padding: 20px; }
        .container { max-width: 800px; margin: auto; background: white; padding: 20px; border-radius: 8px; box-shadow: 0 2px 10px rgba(0,0,0,0.1); }
        h1 { text-align: center; color: #333; }

        /* Standard-Tabelle (verwendet für die Spritpreise, blauer Kopf) */
        table { width: 100%; border-collapse: collapse; margin-top: 20px; }
        th, td { padding: 12px; border-bottom: 1px solid #ddd; text-align: left; }
        th { background-color: #007bff; color: white; }
        tr:hover { background-color: #f1f1f1; }

        /* Preiszellen: regulär rot & fett; bei geschlossener Station (.stale) grau & kursiv */
        .price.stale {
            color: #999; /* Graut den Preis aus */
            font-style: italic;
        }
        .price { font-weight: bold; color: #d9534f; }
        .time { font-size: 0.8em; color: #666; }

        /* Abschnitt & Tabelle für Fahrzeug-Statistiken (grünes Farbschema) */
        .vehicle-section-title {
            margin-top: 40px;
            color: #333;
            border-bottom: 2px solid #28a745;
            padding-bottom: 8px;
            font-size: 1.5em;
        }
        .vehicle-table {
            width: 100%;
            border-collapse: collapse;
            margin-top: 15px;
            box-shadow: 0 2px 8px rgba(0,0,0,0.06);
            border-radius: 6px;
            overflow: hidden;
        }
        .vehicle-table th {
            background-color: #28a745;
            color: white;
            font-weight: bold;
            padding: 12px;
        }
        .vehicle-table td {
            padding: 12px;
            border-bottom: 1px solid #ddd;
            color: #444;
        }
        .vehicle-table tr:hover {
            background-color: #f9f9f9;
        }

        /* Grün hinterlegtes Etikett (Badge) für den Durchschnittsverbrauch */
        .badge-consumption {
            background-color: #e8f5e9;
            color: #1b5e20;
            padding: 4px 8px;
            border-radius: 4px;
            font-weight: bold;
            display: inline-block;
        }
        .vehicle-bold {
            font-weight: bold;
            color: #2b2b2b;
        }
        .vehicle-link {
            text-decoration: none;
            color: #28a745;
            font-weight: bold;
        }
        .vehicle-link:hover {
            text-decoration: underline;
        }

        /* Ermöglicht horizontales Scrollen der Tabellen auf schmalen Bildschirmen */
        .table-responsive {
            width: 100%;
            overflow-x: auto;
            -webkit-overflow-scrolling: touch;
            margin-top: 20px;
            border-radius: 6px;
        }

        /* Anpassungen für Smartphones und kleine Tablets (Displaybreite <= 768px) */
        @media (max-width: 768px) {
            body { padding: 10px; }
            .container { padding: 15px; }
            th, td { padding: 10px 8px; font-size: 0.85em; }
            .vehicle-table th, .vehicle-table td { padding: 10px 8px; font-size: 0.85em; }
        }
    </style>
    <style>
        /* Stile für klickbare Tankstellen-Links und den Navigations-Button */
        .station-link {
            text-decoration: none;
            color: #0056b3;
            font-weight: bold;
        }
        .station-link:hover { text-decoration: underline; }
        .nav-actions {
            display: flex;
            justify-content: center;
            margin: -6px 0 18px 0;
        }
        .nav-btn {
            display: inline-block;
            background-color: #007bff;
            color: white;
            text-decoration: none;
            padding: 9px 16px;
            border-radius: 6px;
            font-weight: bold;
            font-size: 0.92em;
            box-shadow: 0 2px 5px rgba(0, 123, 255, 0.25);
            transition: background-color 0.15s ease;
        }
        .nav-btn:hover {
            background-color: #0056b3;
        }
    </style>
</head>
<body>

<!-- ====================================================================== -->
<!-- 7. HTML-AUSGABE                                                        -->
<!-- ====================================================================== -->
<div class="container">

    <!-- Seitenüberschrift & Button zur Monatsstatistik-Unterseite -->
    <h1>Aktuelle Spritpreise</h1>
    <div class="nav-actions">
        <a href="monthly_stats.php" class="nav-btn">Monatliche Statistiken anzeigen &rarr;</a>
    </div>

    <!-- ------------------------------------------------------------------ -->
    <!-- 7.1 TABELLE: AKTUELLE SPRITPREISE JE TANKSTELLE                    -->
    <!-- ------------------------------------------------------------------ -->
    <div class="table-responsive">
        <table>
            <thead>
            <tr>
                <th>Station</th>
                <th>Diesel</th>
                <th>E5</th>
                <th>E10</th>
                <th>Stand</th>
                <th>Diesel (55l)</th>
            </tr>
        </thead>
        <tbody>
            <?php if ($result->num_rows > 0): ?>
                <?php // Jede gefundene Tankstelle als eigene Tabellenzeile ausgeben ?>
                <?php while($row = $result->fetch_assoc()): ?>
                    <?php
                        $stationId = $row['station_id'];
                        // Klartextnamen aus $stationNames nutzen; falls unbekannt, rohe ID anzeigen
                        $stationDisplayName = $stationNames[$stationId] ?? $stationId;
                    ?>
                    <tr>
                        <td>
                            <!-- Link zur Detailseite der Station (urlencode schützt die URL, htmlspecialchars das HTML) -->
                            <a href="details.php?id=<?php echo urlencode($stationId); ?>" class="station-link"><?php echo htmlspecialchars($stationDisplayName); ?></a>
                            <br>
                            <!-- Öffnungsstatus farbig hervorheben (grün = geöffnet, rot = geschlossen) -->
                            <small style="color: <?php echo $row['isOpen'] ? 'green' : 'red'; ?>;">
                                <?php echo $row['isOpen'] ? 'Geöffnet' : 'Geschlossen'; ?>
                            </small>
                        </td>

                        <?php
                            // Ist die Station geschlossen, erhalten die Preise die Klasse "price stale" (grau/kursiv)
                            $priceClass = $row['isOpen'] ? 'price' : 'price stale';
                        ?>

                        <!-- Preise mit 3 Nachkommastellen im deutschen Format (Komma als Dezimaltrennzeichen) -->
                        <td class="<?php echo $priceClass; ?>"><?php echo $row['diesel'] !== null ? number_format($row['diesel'], 3, ',', '.') . ' €' : '-'; ?></td>
                        <td class="<?php echo $priceClass; ?>"><?php echo $row['e5'] !== null ? number_format($row['e5'], 3, ',', '.') . ' €' : '-'; ?></td>
                        <td class="<?php echo $priceClass; ?>"><?php echo $row['e10'] !== null ? number_format($row['e10'], 3, ',', '.') . ' €' : '-'; ?></td>

                        <!-- Zeitstempel der letzten Preisabfrage (Uhrzeit + Tag.Monat.) -->
                        <td class="time"><?php echo date("H:i (d.m.)", strtotime($row['timestamp'])); ?></td>

                        <!-- Hochrechnung für eine typische 55-Liter-Diesel-Tankfüllung -->
                        <td class="<?php echo $priceClass; ?>">
                            <?php echo $row['diesel'] !== null ? number_format($row['diesel'] * 55, 2, ',', '.') . ' €' : '-'; ?>
                        </td>
                    </tr>
                <?php endwhile; ?>
            <?php else: ?>
                <!-- Fallback, falls die Tabelle `preise` noch leer ist -->
                <tr><td colspan="6">Noch keine Daten vorhanden. Starte erst das fetch-Skript!</td></tr>
            <?php endif; ?>
        </tbody>
    </table>
    </div>

    <!-- ------------------------------------------------------------------ -->
    <!-- 7.2 TABELLE: FAHRZEUG-STATISTIKEN (GESAMTÜBERSICHT)                -->
    <!-- ------------------------------------------------------------------ -->
    <h2 class="vehicle-section-title">Fahrzeug-Statistiken</h2>
    <div style="font-size: 0.85em; color: #666; margin-top: -10px; margin-bottom: 15px;">
        Letzter Import: <?php echo $last_sync_time; ?> Uhr
    </div>

    <div class="table-responsive">
        <table class="vehicle-table">
            <thead>
            <tr>
                <th>Fahrzeug</th>
                <th>Gesamt getankt</th>
                <th>Gesamtkosten</th>
                <th>Durchschnittsverbrauch</th>
            </tr>
        </thead>
        <tbody>
            <?php if (!empty($vehicles_stats)): ?>
                <?php // Je Fahrzeug eine Zeile mit Link zum ausführlichen Tankverlauf ausgeben ?>
                <?php foreach ($vehicles_stats as $stat): ?>
                    <tr>
                        <td class="vehicle-bold">
                            <a href="vehicle_details.php?name=<?php echo urlencode($stat['name']); ?>" class="vehicle-link"><?php echo htmlspecialchars($stat['name']); ?></a>
                        </td>
                        <td><?php echo number_format($stat['total_liters'], 2, ',', '.') . ' l'; ?></td>
                        <td><?php echo number_format($stat['total_cost'], 2, ',', '.') . ' €'; ?></td>
                        <td>
                            <?php if ($stat['avg_consumption'] > 0): ?>
                                <!-- Nur anzeigen, wenn mindestens 2 Einträge mit positiver Strecke vorhanden sind -->
                                <span class="badge-consumption"><?php echo number_format($stat['avg_consumption'], 2, ',', '.') . ' l/100km'; ?></span>
                            <?php else: ?>
                                <span style="color: #999; font-style: italic;">Nicht genügend Daten</span>
                            <?php endif; ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
            <?php else: ?>
                <!-- Fallback, falls noch keine Fuelio-Daten importiert wurden -->
                <tr>
                    <td colspan="4" style="text-align: center; color: #999; font-style: italic; padding: 20px;">
                        Keine Fahrzeugdaten gefunden. Bitte starte das Sync-Skript!
                    </td>
                </tr>
            <?php endif; ?>
        </tbody>
    </table>
    </div>
</div>

</body>
</html>

<?php
// Datenbankverbindung am Ende der Seite sauber schließen
$conn->close();
?>
