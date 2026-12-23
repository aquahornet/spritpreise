<?php
/*
===============================================================================
  DATEI: vehicle_details.php (Tankverlauf eines einzelnen Fahrzeugs)
===============================================================================
  Zweck:
    Zeigt für ein per URL-Parameter übergebenes Fahrzeug (?name=<fahrzeug>)
    ein KPI-Dashboard (Betankungen, Strecke, Liter, Kosten, Ø Verbrauch) sowie
    eine sortierbare Tabelle aller einzelnen Tankvorgänge.

  Aufrufbeispiel:
    vehicle_details.php?name=Opel+Insignia+CT

  Verwendete Dateien & Datenbank-Tabellen:
    - .env                : Zugangsdaten für die MySQL-Datenbank
    - Tabelle `tankdaten` : Importierte Fuelio-Tankbelege (per sync_fuelio.py)

  Aufbau dieser Datei:
    1. .env-Konfiguration & Datenbankverbindung
    2. URL-Parameter prüfen (`name`)
    3. Tankvorgänge laden & Distanz/Verbrauch je Eintrag berechnen
    4. Gesamtstatistiken berechnen & Anzeige-Reihenfolge umkehren
    5. HTML-Kopfbereich & CSS-Styling
    6. HTML-Ausgabe (KPI-Karten & Tankverlauf-Tabelle)
    7. JavaScript: Clientseitige Tabellensortierung per Klick auf Spaltenköpfe
===============================================================================
*/

// ----------------------------------------------------------------------------
// 1. .env-DATEI LADEN & DATENBANKVERBINDUNG EINRICHTEN
// ----------------------------------------------------------------------------

// Liest die .env-Datei Zeile für Zeile ein und speichert SCHLUESSEL=WERT in $_ENV / putenv()
if (file_exists(__DIR__ . '/.env')) {
    foreach (file(__DIR__ . '/.env', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
        $line = trim($line);
        if ($line === '' || strpos($line, '#') === 0) continue; // Leerzeilen & Kommentare überspringen
        $pos = strpos($line, '=');
        if ($pos !== false) {
            $name = trim(substr($line, 0, $pos));
            $value = trim(substr($line, $pos + 1), " \t\n\r\0\x0B\"'");
            $_ENV[$name] = $value;
            putenv("$name=$value");
        }
    }
}
date_default_timezone_set('Europe/Berlin');

// Datenbank-Zugangsdaten aus den geladenen Umgebungsvariablen beziehen
$db_host = $_ENV['DB_HOST'] ?? getenv('DB_HOST') ?: 'localhost';
$db_user = $_ENV['DB_USER'] ?? getenv('DB_USER') ?: null;
$db_pass = $_ENV['DB_PASS'] ?? getenv('DB_PASS') ?: null;
$db_name = $_ENV['DB_NAME'] ?? getenv('DB_NAME') ?: null;

if ($db_user === null || $db_name === null) {
    die("Fehler: Datenbank-Konfiguration fehlt. Bitte stelle sicher, dass die .env-Datei auf dem Server existiert.");
}

$conn = new mysqli($db_host, $db_user, $db_pass, $db_name);
if ($conn->connect_error) {
    die("Verbindung fehlgeschlagen: " . $conn->connect_error);
}
// MySQL-Zeitzone an PHP angleichen (z.B. '+01:00' / '+02:00')
$conn->query("SET time_zone = '" . date('P') . "'");

// ----------------------------------------------------------------------------
// 2. EINGABEPRÜFUNG (URL-PARAMETER `name`)
// ----------------------------------------------------------------------------

// Ohne ?name=... wissen wir nicht, welches Fahrzeug angezeigt werden soll.
if (!isset($_GET['name']) || empty($_GET['name'])) {
    die("Fehler: Kein Fahrzeugname angegeben.");
}
$vehicle_name = $_GET['name'];

// ----------------------------------------------------------------------------
// 3. TANKDATEN LADEN & JE BETANKUNG DISTANZ + VERBRAUCH BERECHNEN
// ----------------------------------------------------------------------------

// Aufsteigend nach Kilometerstand laden (älteste/niedrigste zuerst), damit wir
// für jeden Eintrag die Differenz zum vorherigen Kilometerstand berechnen können.
// Prepared Statement schützt zuverlässig vor SQL-Injection durch den URL-Parameter.
$stmt = $conn->prepare("SELECT datum, km_stand, liter, preis, tankstelle FROM tankdaten WHERE fahrzeug = ? ORDER BY km_stand ASC");
$stmt->bind_param("s", $vehicle_name);
$stmt->execute();
$result = $stmt->get_result();

$entries = [];               // Aufbereitete Liste aller Tankvorgänge
$prev_km = null;             // Merkt sich den Kilometerstand des jeweils vorherigen Eintrags
$total_liters_all = 0;       // Summe aller getankten Liter (inkl. Startbetankung)
$total_cost_all = 0;         // Gesamtkosten in Euro
$liters_for_consumption = 0; // Liter ab der 2. Betankung (für exakten Gesamtverbrauch)

while ($row = $result->fetch_assoc()) {
    $km = (float)$row['km_stand'];
    $liter = (float)$row['liter'];
    $preis = (float)$row['preis'];
    
    $cost = $liter * $preis; // Kosten dieses Tankvorgangs
    $distance = 0;           // Gefahrene Kilometer seit letzter Betankung
    $consumption = 0;        // Verbrauch in l/100km für diesen Abschnitt
    
    $total_liters_all += $liter;
    $total_cost_all += $cost;
    
    // Ab dem zweiten Eintrag ($prev_km ist gesetzt) können Strecke und Verbrauch berechnet werden
    if ($prev_km !== null) {
        $distance = $km - $prev_km;
        if ($distance > 0) {
            $consumption = ($liter / $distance) * 100;
        }
        $liters_for_consumption += $liter;
    }
    
    $entries[] = [
        'datum' => $row['datum'],
        'km_stand' => $km,
        'liter' => $liter,
        'preis' => $preis,
        'cost' => $cost,
        'distance' => $distance,
        'consumption' => $consumption,
        'tankstelle' => $row['tankstelle']
    ];
    
    $prev_km = $km;
}
$stmt->close();

// ----------------------------------------------------------------------------
// 4. GESAMTSTATISTIKEN BERECHNEN & REIHENFOLGE FÜR DIE TABELLE UMKEHREN
// ----------------------------------------------------------------------------

$total_entries = count($entries);
$total_distance_tracked = 0;
$overall_avg_consumption = 0;

// Nur wenn mindestens 2 Einträge vorliegen, lässt sich eine Gesamtstrecke ermitteln
if ($total_entries > 1) {
    $first_km = $entries[0]['km_stand'];
    $last_km = $entries[$total_entries - 1]['km_stand'];
    $total_distance_tracked = $last_km - $first_km;
    
    if ($total_distance_tracked > 0) {
        $overall_avg_consumption = ($liters_for_consumption / $total_distance_tracked) * 100;
    }
}

// Für die Tabelle drehen wir das Array um, damit die neueste Betankung ganz oben steht
$display_entries = array_reverse($entries);
?>

<!DOCTYPE html>
<html lang="de">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Tankverlauf für <?php echo htmlspecialchars($vehicle_name); ?></title>

    <!-- ================================================================== -->
    <!-- 5. CSS-STYLING (Layout, KPI-Karten, Tabelle, Sortier-Pfeile)       -->
    <!-- ================================================================== -->
    <style>
        /* Grundlayout & zentrierte weiße Inhaltskarte */
        body { font-family: sans-serif; background-color: #f4f4f9; padding: 20px; }
        .container { max-width: 950px; margin: auto; background: white; padding: 20px; border-radius: 8px; box-shadow: 0 2px 10px rgba(0,0,0,0.1); }
        h1 { text-align: center; color: #333; margin-bottom: 20px; }
        
        /* Obere Navigationszeile (Zurück-Link links, Monatsstatistik-Link rechts) */
        .top-links {
            display: flex;
            flex-wrap: wrap;
            justify-content: space-between;
            align-items: center;
            gap: 10px;
            margin-bottom: 20px;
        }
        .back-link {
            display: inline-block;
            color: #28a745;
            text-decoration: none;
            font-weight: bold;
        }
        .back-link:hover { text-decoration: underline; }
        
        /* KPI-Karten-Raster (passt Spaltenzahl automatisch an die Bildschirmbreite an) */
        .stats-grid {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(170px, 1fr));
            gap: 15px;
            margin-bottom: 30px;
        }
        .stat-card {
            background: #f8f9fa;
            border-left: 4px solid #28a745;
            padding: 15px;
            border-radius: 4px;
            box-shadow: 0 2px 4px rgba(0,0,0,0.02);
        }
        .stat-card h3 {
            margin: 0;
            font-size: 0.85em;
            color: #666;
            text-transform: uppercase;
            letter-spacing: 0.5px;
        }
        .stat-card .stat-value {
            margin: 8px 0 0 0;
            font-size: 1.6em;
            font-weight: bold;
            color: #2b2b2b;
        }
        .stat-card .stat-value.highlight {
            color: #1b5e20;
        }
        
        /* Tankverlauf-Tabelle (grüner Kopf) */
        table { width: 100%; border-collapse: collapse; margin-top: 10px; }
        th, td { padding: 12px; border-bottom: 1px solid #ddd; text-align: left; }
        th { background-color: #28a745; color: white; }
        tr:hover { background-color: #f8f9fa; }
        
        /* Ermöglicht horizontales Scrollen der Tabelle auf schmalen Bildschirmen */
        .table-responsive {
            width: 100%;
            overflow-x: auto;
            -webkit-overflow-scrolling: touch;
            margin-top: 20px;
            border-radius: 6px;
        }

        /* Smartphone-Ansicht (Displaybreite <= 768px): 2 KPI-Karten pro Zeile, letzte volle Breite */
        @media (max-width: 768px) {
            body { padding: 10px; }
            .container { padding: 15px; }
            .stats-grid {
                grid-template-columns: repeat(2, 1fr);
                gap: 10px;
                margin-bottom: 20px;
            }
            .stats-grid .stat-card:last-child {
                grid-column: span 2;
            }
            .stat-card {
                padding: 10px;
            }
            .stat-card .stat-value {
                font-size: 1.3em;
            }
            th, td {
                padding: 10px 8px;
                font-size: 0.8em;
            }
        }
        
        /* Sortierbare Spaltenköpfe inkl. Sortier-Indikator (↕ / ▲ / ▼) per CSS ::after */
        th.sortable {
            cursor: pointer;
            user-select: none;
            position: relative;
            padding-right: 25px; /* Platz rechts für das Sortier-Symbol */
        }
        th.sortable:hover {
            background-color: #218838;
        }
        th.sortable::after {
            content: ' ↕';
            font-size: 0.85em;
            color: rgba(255, 255, 255, 0.5);
            position: absolute;
            right: 8px;
        }
        th.sortable.asc::after {
            content: ' ▲';
            color: white;
        }
        th.sortable.desc::after {
            content: ' ▼';
            color: white;
        }
        
        /* Badges und Text-Hilfsklassen */
        .badge-consumption {
            background-color: #e8f5e9;
            color: #1b5e20;
            padding: 4px 8px;
            border-radius: 4px;
            font-weight: bold;
            display: inline-block;
        }
        .text-muted { color: #888; font-style: italic; }
        .text-bold { font-weight: bold; }
    </style>
</head>
<body>

<!-- ====================================================================== -->
<!-- 6. HTML-AUSGABE                                                        -->
<!-- ====================================================================== -->
<div class="container">

    <!-- Obere Navigation -->
    <div class="top-links">
        <a href="index.php" class="back-link">&larr; Zurück zur Übersicht</a>
        <a href="monthly_stats.php?vehicle=<?php echo urlencode($vehicle_name); ?>#fahrzeuge" class="back-link">Monatliche Statistiken &rarr;</a>
    </div>
    
    <h1>Tankverlauf: <?php echo htmlspecialchars($vehicle_name); ?></h1>
    
    <!-- 6.1 KPI-Dashboard (5 Kennzahlen-Karten) -->
    <div class="stats-grid">
        <div class="stat-card">
            <h3>Betankungen</h3>
            <p class="stat-value"><?php echo $total_entries; ?></p>
        </div>
        <div class="stat-card">
            <h3>Strecke</h3>
            <p class="stat-value"><?php echo number_format($total_distance_tracked, 0, ',', '.') . ' km'; ?></p>
        </div>
        <div class="stat-card">
            <h3>Gesamtmenge</h3>
            <p class="stat-value"><?php echo number_format($total_liters_all, 1, ',', '.') . ' l'; ?></p>
        </div>
        <div class="stat-card">
            <h3>Gesamtkosten</h3>
            <p class="stat-value"><?php echo number_format($total_cost_all, 2, ',', '.') . ' €'; ?></p>
        </div>
        <div class="stat-card">
            <h3>Ø Verbrauch</h3>
            <p class="stat-value highlight"><?php echo $overall_avg_consumption > 0 ? number_format($overall_avg_consumption, 2, ',', '.') . ' l' : '-'; ?></p>
        </div>
    </div>
    
    <!-- 6.2 Detailtabelle aller Tankvorgänge (Spalten über data-sort-type sortierbar) -->
    <div class="table-responsive">
        <table id="detailsTable">
            <thead>
                <tr>
                <th class="sortable" data-sort-type="date">Datum</th>
                <th class="sortable" data-sort-type="number">Kilometerstand</th>
                <th class="sortable" data-sort-type="number">Menge</th>
                <th class="sortable" data-sort-type="number">Preis/l</th>
                <th class="sortable" data-sort-type="number">Kosten</th>
                <th class="sortable" data-sort-type="number">Distanz</th>
                <th class="sortable" data-sort-type="number">Verbrauch</th>
                <th class="sortable" data-sort-type="string">Tankstelle</th>
            </tr>
        </thead>
        <tbody>
            <?php if (!empty($display_entries)): ?>
                <?php foreach ($display_entries as $entry): ?>
                    <tr>
                        <td><?php echo date("d.m.Y H:i", strtotime($entry['datum'])); ?></td>
                        <td class="text-bold"><?php echo number_format($entry['km_stand'], 0, ',', '.') . ' km'; ?></td>
                        <td><?php echo number_format($entry['liter'], 2, ',', '.') . ' l'; ?></td>
                        <td><?php echo number_format($entry['preis'], 3, ',', '.') . ' €'; ?></td>
                        <td class="text-bold"><?php echo number_format($entry['cost'], 2, ',', '.') . ' €'; ?></td>
                        <td>
                            <!-- Der allererste Eintrag hat keine Vorgänger-Betankung -> "Startwert" -->
                            <?php echo $entry['distance'] > 0 ? '+' . number_format($entry['distance'], 0, ',', '.') . ' km' : '<span class="text-muted">Startwert</span>'; ?>
                        </td>
                        <td>
                            <?php if ($entry['consumption'] > 0): ?>
                                <span class="badge-consumption"><?php echo number_format($entry['consumption'], 2, ',', '.') . ' l/100km'; ?></span>
                            <?php else: ?>
                                <span class="text-muted">-</span>
                            <?php endif; ?>
                        </td>
                        <td><?php echo htmlspecialchars($entry['tankstelle'] ?? '-'); ?></td>
                    </tr>
                <?php endforeach; ?>
            <?php else: ?>
                <tr>
                    <td colspan="8" style="text-align: center; padding: 20px;" class="text-muted">
                        Keine Einträge für dieses Fahrzeug vorhanden.
                    </td>
                </tr>
            <?php endif; ?>
        </tbody>
    </table>
    </div>
</div>

<!-- ====================================================================== -->
<!-- 7. JAVASCRIPT: CLIENTSEITIGE TABELLENSORTIERUNG                        -->
<!-- ====================================================================== -->
<script>
/**
 * Liest den Text einer Tabellenzelle aus und wandelt ihn je nach Spaltentyp
 * in einen vergleichbaren Wert um:
 *   - 'number': Entfernt Einheiten (+, l, km, €, /), Tausenderpunkte und ersetzt ',' durch '.'
 *   - 'date'  : Zerlegt "TT.MM.JJJJ HH:MM" in einen Zeitstempel (Millisekunden)
 *   - 'string': Gibt kleingeschriebenen Text für alphabetischen Vergleich zurück
 */
function getCellValue(row, index, type) {
    const cell = row.cells[index];
    let text = cell.textContent || cell.innerText;
    text = text.trim();
    
    if (type === 'number') {
        let clean = text.replace(/[+lkm€/]/g, '').trim();
        clean = clean.replace(/\./g, '');
        clean = clean.replace(/,/g, '.');
        const num = parseFloat(clean);
        return isNaN(num) ? -1 : num;
    }
    
    if (type === 'date') {
        const parts = text.split(/[\s.:]+/);
        if (parts.length >= 5) {
            const day = parseInt(parts[0], 10);
            const month = parseInt(parts[1], 10) - 1; // Monate in JS sind 0-basiert (0 = Januar)
            const year = parseInt(parts[2], 10);
            const hour = parseInt(parts[3], 10);
            const minute = parseInt(parts[4], 10);
            return new Date(year, month, day, hour, minute).getTime();
        }
        return 0;
    }
    
    return text.toLowerCase();
}

// Nach dem Laden der Seite Klick-Listener an alle sortierbaren Spaltenköpfe hängen
document.addEventListener('DOMContentLoaded', () => {
    const table = document.getElementById('detailsTable');
    if (!table) return;
    
    const headers = table.querySelectorAll('th.sortable');
    const tbody = table.querySelector('tbody');
    
    headers.forEach((header, index) => {
        header.addEventListener('click', () => {
            const type = header.getAttribute('data-sort-type');
            const isAsc = header.classList.contains('asc');
            
            // Sortier-Klassen bei allen Köpfen zurücksetzen und beim geklickten Kopf umschalten
            headers.forEach(h => h.classList.remove('asc', 'desc'));
            
            if (isAsc) {
                header.classList.add('desc');
            } else {
                header.classList.add('asc');
            }
            
            const rows = Array.from(tbody.querySelectorAll('tr'));
            // Bei leerer Tabelle (eine einzelne colspan-Hinweiszeile) nicht sortieren
            if (rows.length <= 1 && rows[0] && rows[0].querySelector('td[colspan]')) {
                return;
            }
            
            // Zeilen anhand der konvertierten Zellenwerte sortieren
            rows.sort((rowA, rowB) => {
                const valA = getCellValue(rowA, index, type);
                const valB = getCellValue(rowB, index, type);
                
                if (valA === valB) return 0;
                
                if (isAsc) {
                    return valA < valB ? 1 : -1;
                } else {
                    return valA > valB ? 1 : -1;
                }
            });
            
            // Sortierte Zeilen in der neuen Reihenfolge wieder ins <tbody> einhängen
            rows.forEach(row => tbody.appendChild(row));
        });
    });
});
</script>

</body>
</html>
<?php
// Datenbankverbindung am Ende der Seite sauber schließen
$conn->close();
?>
