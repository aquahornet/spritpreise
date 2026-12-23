<?php
/*
===============================================================================
  DATEI: monthly_stats.php (Monatliche Statistiken: Spritpreise & Fahrzeuge)
===============================================================================
  Zweck:
    Zeigt den monatlichen Verlauf für beide Datenbereiche des Projekts:
      1. Spritpreise (Ø / Min / Max für Diesel, E5, E10 pro Monat)
      2. Fahrzeug- & Tankdaten (Kosten, Liter, Strecke, Ø Preis/l, Ø Verbrauch)
    Alle Auswertungen lassen sich über GET-Filter nach Jahr, Tankstelle und
    Fahrzeug eingrenzen.

  Optionale URL-Parameter:
    - ?year=2026 | all        : Zeitraum-Filter (Standard: aktuelles/neuestes Jahr)
    - ?station=<station_id>   : Filtert die Spritpreis-Auswertung auf eine Station
    - ?vehicle=<fahrzeugname> : Filtert die Tankdaten auf ein einzelnes Fahrzeug

  Verwendete Dateien & Datenbank-Tabellen:
    - .env                : Zugangsdaten für die MySQL-Datenbank
    - Tabelle `preise`    : Historische Tankerkönig-Preisdaten
    - Tabelle `tankdaten` : Importierte Fuelio-Tankbelege
    - last_sync.txt       : Zeitstempel des letzten Fuelio-Imports

  Externe Bibliotheken:
    - Chart.js (per CDN) für Linien-, Balken- und Kombi-Diagramme

  Aufbau dieser Datei:
    1. Fehleranzeige, .env-Konfiguration & Datenbankverbindung
    2. Tankstellen-Mapping & Hilfsfunktionen (Formatierung & Escaping)
    3. Tabellen-Prüfung, Filteroptionen laden & GET-Parameter validieren
    4. Datenabfrage Bereich 1: Monatliche & gesamte Spritpreise
    5. Datenabfrage Bereich 2: Monatliche Fahrzeug- & Tankstatistiken
    6. Daten für Chart.js & Tabellen aufbereiten
    7. HTML-Kopfbereich & CSS-Styling
    8. HTML-Ausgabe (Filterleiste, Spritpreise, Fahrzeuge)
    9. JavaScript (Chart.js-Diagramme & Tabellensortierung)
===============================================================================
*/

// ----------------------------------------------------------------------------
// 1. FEHLERANZEIGE, .env-DATEI & DATENBANKVERBINDUNG
// ----------------------------------------------------------------------------

ini_set('display_errors', 1);
ini_set('display_startup_errors', 1);
error_reporting(E_ALL);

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
// 2. TANKSTELLEN-MAPPING & HILFSFUNKTIONEN
// ----------------------------------------------------------------------------

// Zuordnung von Tankerkönig-Station-ID zu lesbarem Namen (identisch zu index.php)
$stationNames = [
    'de4ab744-fb65-4998-8666-bbf110e42dcd' => 'ENI (Münchner Str. 121A/1, Unterhaching)',
    'e9e805ea-8f6d-4450-9fcb-bacad82e4c7a' => 'ELAN (Münchner Str. 92, Unterhaching)',
    '9826b023-5719-48c0-9571-e16641777879' => 'Bavaria Petrol (Grünwalder Weg 42, Unterhaching)',
    '1cf17a0c-0091-4ea4-a12d-3ccf944c1947' => 'Bavaria Petrol (Unterhachinger Str. 28a, Ottobrunn)',
    '0186b46d-eeba-4a5a-8982-76be5acf8dee' => 'Bavaria Petrol (Eugen-Sänger-Ring 1, Brunnthal)'
];

// Formatiert einen Spritpreis mit 3 Nachkommastellen (z.B. "1,629 €") oder '-' bei null
function fmtPrice($val) {
    return $val !== null ? number_format((float)$val, 3, ',', '.') . ' €' : '-';
}

// Formatiert einen Euro-Betrag mit 2 Nachkommastellen (z.B. "89,50 €") oder '-' bei null
function fmtEuro($val) {
    return $val !== null ? number_format((float)$val, 2, ',', '.') . ' €' : '-';
}

// Wandelt "2026-06" in den vollen deutschen Monatsnamen um (z.B. "Juni 2026" oder "Juni")
function fmtMonthFull($ym, $includeYear = true) {
    static $months = [
        1 => 'Januar', 2 => 'Februar', 3 => 'März', 4 => 'April',
        5 => 'Mai', 6 => 'Juni', 7 => 'Juli', 8 => 'August',
        9 => 'September', 10 => 'Oktober', 11 => 'November', 12 => 'Dezember'
    ];
    $parts = explode('-', $ym);
    if (count($parts) !== 2) return $ym;
    $year = $parts[0];
    $monthNum = (int)$parts[1];
    $name = $months[$monthNum] ?? $ym;
    return $includeYear ? ($name . ' ' . $year) : $name;
}

// Wandelt "2026-06" in ein kurzes Diagramm-Label um (z.B. "Jun 26" oder "Jun")
function fmtMonthShort($ym, $includeYear = true) {
    static $months = [
        1 => 'Jan', 2 => 'Feb', 3 => 'Mär', 4 => 'Apr',
        5 => 'Mai', 6 => 'Jun', 7 => 'Jul', 8 => 'Aug',
        9 => 'Sep', 10 => 'Okt', 11 => 'Nov', 12 => 'Dez'
    ];
    $parts = explode('-', $ym);
    if (count($parts) !== 2) return $ym;
    $year = $parts[0];
    $monthNum = (int)$parts[1];
    $name = $months[$monthNum] ?? $ym;
    return $includeYear ? ($name . ' ' . substr($year, 2)) : $name;
}

// Kurzform für sicheres HTML-Escaping (schützt vor XSS bei Textausgaben)
function e($str) {
    return htmlspecialchars((string)$str, ENT_QUOTES, 'UTF-8');
}

// ----------------------------------------------------------------------------
// 3. TABELLEN PRÜFEN, FILTEROPTIONEN LADEN & GET-PARAMETER VALIDIEREN
// ----------------------------------------------------------------------------

// Prüfen, ob beide Tabellen existieren – falls eine noch fehlt, bleibt die Seite funktionsfähig
$has_preise = false;
$check_preise = $conn->query("SHOW TABLES LIKE 'preise'");
if ($check_preise && $check_preise->num_rows > 0) {
    $has_preise = true;
}

$has_tankdaten = false;
$check_tankdaten = $conn->query("SHOW TABLES LIKE 'tankdaten'");
if ($check_tankdaten && $check_tankdaten->num_rows > 0) {
    $has_tankdaten = true;
}

// Alle verfügbaren Jahre (aus beiden Tabellen kombiniert), Stationen und Fahrzeuge sammeln
$available_years_map = [];
$available_stations = [];
$available_vehicles = [];

if ($has_preise) {
    if ($res = $conn->query("SELECT DISTINCT YEAR(timestamp) AS y FROM preise WHERE timestamp IS NOT NULL")) {
        while ($row = $res->fetch_assoc()) {
            if (!empty($row['y'])) $available_years_map[(int)$row['y']] = true;
        }
    }
    if ($res = $conn->query("SELECT DISTINCT station_id FROM preise ORDER BY station_id ASC")) {
        while ($row = $res->fetch_assoc()) {
            $sid = $row['station_id'];
            $available_stations[$sid] = $stationNames[$sid] ?? $sid;
        }
        asort($available_stations, SORT_NATURAL | SORT_FLAG_CASE);
    }
}

if ($has_tankdaten) {
    if ($res = $conn->query("SELECT DISTINCT YEAR(datum) AS y FROM tankdaten WHERE datum IS NOT NULL")) {
        while ($row = $res->fetch_assoc()) {
            if (!empty($row['y'])) $available_years_map[(int)$row['y']] = true;
        }
    }
    if ($res = $conn->query("SELECT DISTINCT fahrzeug FROM tankdaten ORDER BY fahrzeug ASC")) {
        while ($row = $res->fetch_assoc()) {
            if ($row['fahrzeug'] !== null && $row['fahrzeug'] !== '') {
                $available_vehicles[] = $row['fahrzeug'];
            }
        }
    }
}

$available_years = array_keys($available_years_map);
rsort($available_years);

// Filterparameter aus der URL (?year=..., ?station=..., ?vehicle=...) prüfen.
// Ungültige Werte fallen sicher auf die Standardauswahl zurück.
$current_year = (int)date('Y');
$default_year = in_array($current_year, $available_years, true)
    ? (string)$current_year
    : (!empty($available_years) ? (string)$available_years[0] : 'all');

$selected_year = $default_year;
if (isset($_GET['year'])) {
    $raw_year = trim($_GET['year']);
    if ($raw_year === 'all') {
        $selected_year = 'all';
    } elseif (preg_match('/^\d{4}$/', $raw_year)) {
        $selected_year = $raw_year;
    }
}

$selected_station = 'all';
if (isset($_GET['station']) && $_GET['station'] !== '' && $_GET['station'] !== 'all') {
    if (array_key_exists($_GET['station'], $available_stations)) {
        $selected_station = $_GET['station'];
    }
}

$selected_vehicle = 'all';
if (isset($_GET['vehicle']) && $_GET['vehicle'] !== '' && $_GET['vehicle'] !== 'all') {
    if (in_array($_GET['vehicle'], $available_vehicles, true)) {
        $selected_vehicle = $_GET['vehicle'];
    }
}

$include_year_in_chart = ($selected_year === 'all');
$is_filtered_custom = ($selected_year !== $default_year || $selected_station !== 'all' || $selected_vehicle !== 'all');

// ----------------------------------------------------------------------------
// 4. DATENABFRAGE BEREICH 1: MONATLICHE SPRITPREISE
// ----------------------------------------------------------------------------
// Gruppiert alle Messungen geöffneter Stationen (isOpen = 1) nach 'JJJJ-MM'
// und berechnet je Monat Durchschnitt, Minimum und Maximum für Diesel, E5 und E10.
$price_months = [];
$price_overall = [
    'avg_diesel' => null, 'min_diesel' => null, 'max_diesel' => null,
    'avg_e5' => null,     'min_e5' => null,     'max_e5' => null,
    'avg_e10' => null,    'min_e10' => null,    'max_e10' => null,
    'total_points' => 0
];
$cheapest_diesel_month = null;
$priciest_diesel_month = null;

if ($has_preise) {
    $where_parts = ["isOpen = 1"];
    $param_types = "";
    $param_values = [];

    if ($selected_year !== 'all') {
        $where_parts[] = "YEAR(timestamp) = ?";
        $param_types .= "i";
        $param_values[] = (int)$selected_year;
    }
    if ($selected_station !== 'all') {
        $where_parts[] = "station_id = ?";
        $param_types .= "s";
        $param_values[] = $selected_station;
    }

    $where_sql = implode(" AND ", $where_parts);

    $sql_monthly_prices = "
        SELECT
            DATE_FORMAT(timestamp, '%Y-%m') AS ym,
            AVG(diesel) AS avg_diesel,
            MIN(diesel) AS min_diesel,
            MAX(diesel) AS max_diesel,
            AVG(e5) AS avg_e5,
            MIN(e5) AS min_e5,
            MAX(e5) AS max_e5,
            AVG(e10) AS avg_e10,
            MIN(e10) AS min_e10,
            MAX(e10) AS max_e10,
            COUNT(*) AS data_points
        FROM preise
        WHERE $where_sql
        GROUP BY DATE_FORMAT(timestamp, '%Y-%m')
        ORDER BY ym ASC
    ";

    $stmt = $conn->prepare($sql_monthly_prices);
    if ($param_types !== '') {
        $stmt->bind_param($param_types, ...$param_values);
    }
    $stmt->execute();
    $res = $stmt->get_result();

    while ($row = $res->fetch_assoc()) {
        $ym = $row['ym'];
        $entry = [
            'ym' => $ym,
            'avg_diesel' => $row['avg_diesel'] !== null ? round((float)$row['avg_diesel'], 3) : null,
            'min_diesel' => $row['min_diesel'] !== null ? round((float)$row['min_diesel'], 3) : null,
            'max_diesel' => $row['max_diesel'] !== null ? round((float)$row['max_diesel'], 3) : null,
            'avg_e5'     => $row['avg_e5'] !== null ? round((float)$row['avg_e5'], 3) : null,
            'min_e5'     => $row['min_e5'] !== null ? round((float)$row['min_e5'], 3) : null,
            'max_e5'     => $row['max_e5'] !== null ? round((float)$row['max_e5'], 3) : null,
            'avg_e10'    => $row['avg_e10'] !== null ? round((float)$row['avg_e10'], 3) : null,
            'min_e10'    => $row['min_e10'] !== null ? round((float)$row['min_e10'], 3) : null,
            'max_e10'    => $row['max_e10'] !== null ? round((float)$row['max_e10'], 3) : null,
            'data_points' => (int)$row['data_points']
        ];
        $price_months[$ym] = $entry;

        if ($entry['avg_diesel'] !== null) {
            if ($cheapest_diesel_month === null || $entry['avg_diesel'] < $cheapest_diesel_month['avg_diesel']) {
                $cheapest_diesel_month = $entry;
            }
            if ($priciest_diesel_month === null || $entry['avg_diesel'] > $priciest_diesel_month['avg_diesel']) {
                $priciest_diesel_month = $entry;
            }
        }
    }
    $stmt->close();

    // Exakter Gesamtdurchschnitt über den gewählten Zeitraum
    $sql_overall_prices = "
        SELECT
            AVG(diesel) AS avg_diesel, MIN(diesel) AS min_diesel, MAX(diesel) AS max_diesel,
            AVG(e5) AS avg_e5,         MIN(e5) AS min_e5,         MAX(e5) AS max_e5,
            AVG(e10) AS avg_e10,       MIN(e10) AS min_e10,       MAX(e10) AS max_e10,
            COUNT(*) AS total_points
        FROM preise
        WHERE $where_sql
    ";
    $stmt_ov = $conn->prepare($sql_overall_prices);
    if ($param_types !== '') {
        $stmt_ov->bind_param($param_types, ...$param_values);
    }
    $stmt_ov->execute();
    $ov_row = $stmt_ov->get_result()->fetch_assoc();
    $stmt_ov->close();

    if ($ov_row && (int)$ov_row['total_points'] > 0) {
        $price_overall = [
            'avg_diesel' => $ov_row['avg_diesel'] !== null ? round((float)$ov_row['avg_diesel'], 3) : null,
            'min_diesel' => $ov_row['min_diesel'] !== null ? round((float)$ov_row['min_diesel'], 3) : null,
            'max_diesel' => $ov_row['max_diesel'] !== null ? round((float)$ov_row['max_diesel'], 3) : null,
            'avg_e5'     => $ov_row['avg_e5'] !== null ? round((float)$ov_row['avg_e5'], 3) : null,
            'min_e5'     => $ov_row['min_e5'] !== null ? round((float)$ov_row['min_e5'], 3) : null,
            'max_e5'     => $ov_row['max_e5'] !== null ? round((float)$ov_row['max_e5'], 3) : null,
            'avg_e10'    => $ov_row['avg_e10'] !== null ? round((float)$ov_row['avg_e10'], 3) : null,
            'min_e10'    => $ov_row['min_e10'] !== null ? round((float)$ov_row['min_e10'], 3) : null,
            'max_e10'    => $ov_row['max_e10'] !== null ? round((float)$ov_row['max_e10'], 3) : null,
            'total_points' => (int)$ov_row['total_points']
        ];
    }
}

// ----------------------------------------------------------------------------
// 5. DATENABFRAGE BEREICH 2: MONATLICHE FAHRZEUG- & TANKSTATISTIKEN
// ----------------------------------------------------------------------------
// Wichtig: Wir laden bewusst ALLE Tankvorgänge (ohne Jahresfilter im SQL),
// sortiert nach Fahrzeug und Kilometerstand. So ist beim ersten Tanken im Januar
// der vorherige Kilometerstand aus dem Dezember bekannt und Strecke/Verbrauch
// bleiben auch über Jahresgrenzen hinweg exakt. Gefiltert wird erst beim Summieren.
$tank_months = [];
$vehicle_breakdown = [];
$vehicles_in_period = [];
$tank_totals = [
    'refuels' => 0,
    'liters' => 0.0,
    'cost' => 0.0,
    'distance' => 0.0,
    'liters_for_consumption' => 0.0
];

if ($has_tankdaten) {
    if ($selected_vehicle !== 'all') {
        $stmt_tank = $conn->prepare("SELECT fahrzeug, datum, km_stand, liter, preis FROM tankdaten WHERE fahrzeug = ? ORDER BY fahrzeug ASC, km_stand ASC, datum ASC");
        $stmt_tank->bind_param("s", $selected_vehicle);
    } else {
        $stmt_tank = $conn->prepare("SELECT fahrzeug, datum, km_stand, liter, preis FROM tankdaten ORDER BY fahrzeug ASC, km_stand ASC, datum ASC");
    }

    $stmt_tank->execute();
    $res_tank = $stmt_tank->get_result();

    $prev_km_by_vehicle = [];

    while ($row = $res_tank->fetch_assoc()) {
        $veh = $row['fahrzeug'];
        $datum = $row['datum'];
        $km = (float)$row['km_stand'];
        $liter = (float)$row['liter'];
        $preis = (float)$row['preis'];
        $cost = $liter * $preis;

        $distance = 0.0;
        $has_distance = false;
        if (isset($prev_km_by_vehicle[$veh])) {
            $diff = $km - $prev_km_by_vehicle[$veh];
            if ($diff > 0) {
                $distance = $diff;
                $has_distance = true;
            }
        }
        $prev_km_by_vehicle[$veh] = $km;

        if (empty($datum)) continue;
        $ts = strtotime($datum);
        if ($ts === false) continue;
        $row_year = date('Y', $ts);
        $ym = date('Y-m', $ts);

        if ($selected_year !== 'all' && $row_year !== $selected_year) {
            continue;
        }

        if (!isset($tank_months[$ym])) {
            $tank_months[$ym] = [
                'ym' => $ym,
                'refuels' => 0,
                'liters' => 0.0,
                'cost' => 0.0,
                'distance' => 0.0,
                'liters_for_consumption' => 0.0,
                'cost_by_vehicle' => []
            ];
        }

        $tank_months[$ym]['refuels']++;
        $tank_months[$ym]['liters'] += $liter;
        $tank_months[$ym]['cost'] += $cost;
        if ($has_distance) {
            $tank_months[$ym]['distance'] += $distance;
            $tank_months[$ym]['liters_for_consumption'] += $liter;
        }
        $tank_months[$ym]['cost_by_vehicle'][$veh] = ($tank_months[$ym]['cost_by_vehicle'][$veh] ?? 0.0) + $cost;
        $vehicles_in_period[$veh] = true;

        if (!isset($vehicle_breakdown[$veh])) {
            $vehicle_breakdown[$veh] = [
                'name' => $veh,
                'refuels' => 0,
                'liters' => 0.0,
                'cost' => 0.0,
                'distance' => 0.0,
                'liters_for_consumption' => 0.0,
                'months' => []
            ];
        }
        $vehicle_breakdown[$veh]['refuels']++;
        $vehicle_breakdown[$veh]['liters'] += $liter;
        $vehicle_breakdown[$veh]['cost'] += $cost;
        if ($has_distance) {
            $vehicle_breakdown[$veh]['distance'] += $distance;
            $vehicle_breakdown[$veh]['liters_for_consumption'] += $liter;
        }
        $vehicle_breakdown[$veh]['months'][$ym] = true;

        $tank_totals['refuels']++;
        $tank_totals['liters'] += $liter;
        $tank_totals['cost'] += $cost;
        if ($has_distance) {
            $tank_totals['distance'] += $distance;
            $tank_totals['liters_for_consumption'] += $liter;
        }
    }
    $stmt_tank->close();

    ksort($tank_months);
    ksort($vehicle_breakdown);
}

$active_tank_months = count($tank_months);
$tank_avg_price = $tank_totals['liters'] > 0 ? ($tank_totals['cost'] / $tank_totals['liters']) : null;
$tank_avg_consumption = $tank_totals['distance'] > 0 ? (($tank_totals['liters_for_consumption'] / $tank_totals['distance']) * 100) : null;
$tank_avg_cost_month = $active_tank_months > 0 ? ($tank_totals['cost'] / $active_tank_months) : null;
$tank_avg_liters_month = $active_tank_months > 0 ? ($tank_totals['liters'] / $active_tank_months) : null;
$tank_avg_dist_month = $active_tank_months > 0 ? ($tank_totals['distance'] / $active_tank_months) : null;

// --- LAST SYNC ZEIT AUSLESEN ---
$last_sync_time = 'unbekannt';
$sync_file = __DIR__ . '/last_sync.txt';
if (file_exists($sync_file)) {
    $file_content = trim(file_get_contents($sync_file));
    if ($file_content) {
        $last_sync_time = date("d.m.Y H:i", strtotime($file_content));
    }
}

$conn->close();

// ----------------------------------------------------------------------------
// 6. DATEN FÜR CHART.JS & TABELLEN AUFBEREITEN
// ----------------------------------------------------------------------------
// Diagramme laufen chronologisch von links (ältester Monat) nach rechts (neuester).
// Tabellen werden anschließend umgedreht, sodass der aktuellste Monat ganz oben steht.

// 6.1 Spritpreise (Arrays für X-Achse, Linien & Tooltip-Zusatzdaten Min/Max)
$price_chart_labels = [];
$price_chart_diesel = [];
$price_chart_e5 = [];
$price_chart_e10 = [];
$price_chart_meta = [];

foreach ($price_months as $ym => $m) {
    $price_chart_labels[] = fmtMonthShort($ym, $include_year_in_chart);
    $price_chart_diesel[] = $m['avg_diesel'];
    $price_chart_e5[] = $m['avg_e5'];
    $price_chart_e10[] = $m['avg_e10'];
    $price_chart_meta[] = [
        'title' => fmtMonthFull($ym, true),
        'min_diesel' => $m['min_diesel'], 'max_diesel' => $m['max_diesel'],
        'min_e5' => $m['min_e5'],         'max_e5' => $m['max_e5'],
        'min_e10' => $m['min_e10'],       'max_e10' => $m['max_e10'],
        'points' => $m['data_points']
    ];
}

// 6.2 Fahrzeugdaten (Kosten, Liter, Strecke, Verbrauch + ggf. Stapel je Fahrzeug)
$tank_chart_labels = [];
$tank_chart_titles = [];
$tank_chart_cost = [];
$tank_chart_liters = [];
$tank_chart_distance = [];
$tank_chart_consumption = [];

$period_vehicle_list = array_keys($vehicles_in_period);
sort($period_vehicle_list);
$use_stacked_vehicles = ($selected_vehicle === 'all' && count($period_vehicle_list) > 1);
$tank_cost_datasets_by_vehicle = [];
foreach ($period_vehicle_list as $veh) {
    $tank_cost_datasets_by_vehicle[$veh] = [];
}

foreach ($tank_months as $ym => $m) {
    $tank_chart_labels[] = fmtMonthShort($ym, $include_year_in_chart);
    $tank_chart_titles[] = fmtMonthFull($ym, true);
    $tank_chart_cost[] = round($m['cost'], 2);
    $tank_chart_liters[] = round($m['liters'], 2);
    $tank_chart_distance[] = round($m['distance'], 0);
    $cons = $m['distance'] > 0 ? round(($m['liters_for_consumption'] / $m['distance']) * 100, 2) : null;
    $tank_chart_consumption[] = $cons;

    if ($use_stacked_vehicles) {
        foreach ($period_vehicle_list as $veh) {
            $tank_cost_datasets_by_vehicle[$veh][] = round($m['cost_by_vehicle'][$veh] ?? 0.0, 2);
        }
    }
}

// Neueste Monate zuerst für die Tabellen
$price_months_display = array_reverse($price_months, true);
$tank_months_display = array_reverse($tank_months, true);

// Filter-Untertitel
$year_label = ($selected_year === 'all') ? 'Alle Jahre' : $selected_year;
$station_label = ($selected_station === 'all') ? 'Alle Stationen' : ($available_stations[$selected_station] ?? $selected_station);
$vehicle_label = ($selected_vehicle === 'all') ? 'Alle Fahrzeuge' : $selected_vehicle;

$json_flags = JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT;
?>
<!DOCTYPE html>
<html lang="de">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Monatliche Statistiken – Spritpreise & Fahrzeuge</title>
    <script src="https://cdn.jsdelivr.net/npm/chart.js"></script>
    <!-- ================================================================== -->
    <!-- 7. CSS-STYLING (Layout, Filter, KPI-Karten, Diagramme, Tabellen)   -->
    <!-- ================================================================== -->
    <style>
        * { box-sizing: border-box; }
        body {
            font-family: sans-serif;
            background-color: #f4f4f9;
            padding: 20px;
            margin: 0;
            color: #333;
        }
        .container {
            max-width: 1000px;
            margin: auto;
            background: white;
            padding: 24px;
            border-radius: 8px;
            box-shadow: 0 2px 10px rgba(0,0,0,0.1);
        }
        .top-bar {
            display: flex;
            flex-wrap: wrap;
            justify-content: space-between;
            align-items: center;
            gap: 10px;
            margin-bottom: 16px;
        }
        .back-link {
            color: #007bff;
            text-decoration: none;
            font-weight: bold;
        }
        .back-link:hover { text-decoration: underline; }
        .jump-links {
            display: flex;
            gap: 10px;
            flex-wrap: wrap;
        }
        .jump-link {
            display: inline-block;
            padding: 6px 12px;
            border-radius: 20px;
            font-size: 0.85em;
            font-weight: bold;
            text-decoration: none;
            transition: background-color 0.15s ease;
        }
        .jump-link.blue {
            background-color: #e7f1ff;
            color: #0056b3;
        }
        .jump-link.blue:hover { background-color: #cfe2ff; }
        .jump-link.green {
            background-color: #e8f5e9;
            color: #1b5e20;
        }
        .jump-link.green:hover { background-color: #c8e6c9; }

        h1 {
            text-align: center;
            color: #333;
            margin: 6px 0 6px 0;
        }
        .page-subtitle {
            text-align: center;
            color: #666;
            font-size: 0.92em;
            margin: 0 0 20px 0;
        }

        /* Filterleiste */
        .filter-card {
            background: #f8f9fa;
            border: 1px solid #e2e6ea;
            border-radius: 8px;
            padding: 16px;
            margin-bottom: 28px;
        }
        .filter-form {
            display: flex;
            flex-wrap: wrap;
            gap: 14px;
            align-items: flex-end;
        }
        .filter-group {
            display: flex;
            flex-direction: column;
            flex: 1 1 180px;
            min-width: 150px;
        }
        .filter-group label {
            font-size: 0.8em;
            font-weight: bold;
            color: #555;
            text-transform: uppercase;
            letter-spacing: 0.4px;
            margin-bottom: 5px;
        }
        .filter-group select {
            padding: 8px 10px;
            border: 1px solid #ced4da;
            border-radius: 5px;
            background-color: white;
            font-size: 0.92em;
            color: #333;
        }
        .filter-actions {
            display: flex;
            gap: 8px;
            align-items: center;
        }
        .btn {
            padding: 8px 14px;
            border-radius: 5px;
            border: none;
            font-size: 0.9em;
            font-weight: bold;
            cursor: pointer;
            text-decoration: none;
            display: inline-block;
        }
        .btn-primary {
            background-color: #007bff;
            color: white;
        }
        .btn-primary:hover { background-color: #0056b3; }
        .btn-reset {
            background-color: #e9ecef;
            color: #495057;
        }
        .btn-reset:hover { background-color: #dee2e6; }

        /* Abschnittsüberschriften */
        .section-title {
            margin-top: 34px;
            margin-bottom: 6px;
            padding-bottom: 8px;
            font-size: 1.45em;
            color: #333;
        }
        .section-title.blue { border-bottom: 2px solid #007bff; }
        .section-title.green { border-bottom: 2px solid #28a745; }
        .section-meta {
            font-size: 0.85em;
            color: #666;
            margin-bottom: 18px;
        }
        h3.subsection-title {
            color: #444;
            margin: 26px 0 10px 0;
            font-size: 1.1em;
        }

        /* KPI-Karten */
        .stats-grid {
            display: grid;
            grid-template-columns: repeat(auto-fit, minmax(165px, 1fr));
            gap: 14px;
            margin-bottom: 24px;
        }
        .stat-card {
            background: #f8f9fa;
            border-left: 4px solid #007bff;
            padding: 14px;
            border-radius: 5px;
            box-shadow: 0 2px 4px rgba(0,0,0,0.03);
        }
        .stat-card.green { border-left-color: #28a745; }
        .stat-card.highlight-low {
            background: #e8f5e9;
            border-left-color: #2e7d32;
        }
        .stat-card.highlight-high {
            background: #fdecea;
            border-left-color: #d9534f;
        }
        .stat-card h4 {
            margin: 0;
            font-size: 0.78em;
            color: #666;
            text-transform: uppercase;
            letter-spacing: 0.5px;
        }
        .stat-card .stat-value {
            margin: 7px 0 3px 0;
            font-size: 1.45em;
            font-weight: bold;
            color: #2b2b2b;
        }
        .stat-card.highlight-low .stat-value { color: #1b5e20; }
        .stat-card.highlight-high .stat-value { color: #b71c1c; }
        .stat-card .stat-sub {
            font-size: 0.8em;
            color: #666;
        }

        /* Diagramme */
        .chart-card {
            background: #fff;
            border: 1px solid #eceef2;
            border-radius: 6px;
            padding: 16px;
            margin-bottom: 22px;
        }
        .chart-card h3 {
            margin: 0 0 12px 0;
            font-size: 1.05em;
            color: #444;
        }
        .chart-canvas-wrap {
            position: relative;
            width: 100%;
            height: 320px;
        }

        /* Tabellen */
        .table-responsive {
            width: 100%;
            overflow-x: auto;
            -webkit-overflow-scrolling: touch;
            margin-top: 12px;
            margin-bottom: 24px;
            border-radius: 6px;
            box-shadow: 0 2px 8px rgba(0,0,0,0.05);
        }
        table {
            width: 100%;
            border-collapse: collapse;
        }
        th, td {
            padding: 11px 12px;
            border-bottom: 1px solid #ddd;
            text-align: left;
            white-space: nowrap;
        }
        table.price-table th {
            background-color: #007bff;
            color: white;
        }
        table.vehicle-table th {
            background-color: #28a745;
            color: white;
        }
        tbody tr:hover { background-color: #f8f9fa; }
        tfoot tr {
            background-color: #eef2f7;
            font-weight: bold;
            border-top: 2px solid #adb5bd;
        }
        table.vehicle-table tfoot tr {
            background-color: #edf7ee;
            border-top: 2px solid #81c784;
        }
        .sub-range {
            display: block;
            font-size: 0.78em;
            color: #777;
            margin-top: 2px;
            font-weight: normal;
        }
        .badge-consumption {
            background-color: #e8f5e9;
            color: #1b5e20;
            padding: 3px 8px;
            border-radius: 4px;
            font-weight: bold;
            display: inline-block;
        }
        .badge-low {
            background-color: #e8f5e9;
            color: #1b5e20;
            padding: 2px 6px;
            border-radius: 4px;
            font-size: 0.75em;
            font-weight: bold;
            margin-left: 6px;
        }
        .badge-high {
            background-color: #fdecea;
            color: #b71c1c;
            padding: 2px 6px;
            border-radius: 4px;
            font-size: 0.75em;
            font-weight: bold;
            margin-left: 6px;
        }
        .vehicle-link {
            text-decoration: none;
            color: #28a745;
            font-weight: bold;
        }
        .vehicle-link:hover { text-decoration: underline; }
        .text-muted { color: #888; font-style: italic; }
        .text-bold { font-weight: bold; }
        .empty-state {
            text-align: center;
            color: #777;
            font-style: italic;
            padding: 24px 16px;
            background: #fafafa;
            border: 1px dashed #ddd;
            border-radius: 6px;
            margin-bottom: 24px;
        }

        /* Sortierbare Tabellenköpfe */
        th.sortable {
            cursor: pointer;
            user-select: none;
            position: relative;
            padding-right: 24px;
        }
        table.price-table th.sortable:hover { background-color: #0069d9; }
        table.vehicle-table th.sortable:hover { background-color: #218838; }
        th.sortable::after {
            content: ' ↕';
            font-size: 0.8em;
            color: rgba(255, 255, 255, 0.55);
            position: absolute;
            right: 8px;
        }
        th.sortable.asc::after { content: ' ▲'; color: white; }
        th.sortable.desc::after { content: ' ▼'; color: white; }

        hr.divider {
            border: 0;
            border-top: 1px solid #e2e6ea;
            margin: 36px 0 12px 0;
        }
        .footer-nav {
            text-align: center;
            margin-top: 28px;
        }

        @media (max-width: 768px) {
            body { padding: 10px; }
            .container { padding: 15px; }
            .stats-grid {
                grid-template-columns: repeat(2, 1fr);
                gap: 10px;
            }
            .stat-card { padding: 11px; }
            .stat-card .stat-value { font-size: 1.22em; }
            .chart-canvas-wrap { height: 250px; }
            th, td { padding: 9px 8px; font-size: 0.83em; }
        }
    </style>
</head>
<body>

<!-- ====================================================================== -->
<!-- 8. HTML-AUSGABE                                                        -->
<!-- ====================================================================== -->
<div class="container">
    <div class="top-bar">
        <a href="index.php" class="back-link">&larr; Zurück zur Übersicht</a>
        <div class="jump-links">
            <a href="#spritpreise" class="jump-link blue">Spritpreise</a>
            <a href="#fahrzeuge" class="jump-link green">Fahrzeug-Statistiken</a>
        </div>
    </div>

    <h1>Monatliche Statistiken</h1>
    <p class="page-subtitle">
        Zeitraum: <strong><?php echo e($year_label); ?></strong>
        &middot; Station: <strong><?php echo e($station_label); ?></strong>
        &middot; Fahrzeug: <strong><?php echo e($vehicle_label); ?></strong>
    </p>

    <!-- Filterleiste -->
    <div class="filter-card">
        <form method="GET" action="monthly_stats.php" class="filter-form">
            <div class="filter-group">
                <label for="filter-year">Jahr</label>
                <select name="year" id="filter-year" onchange="this.form.submit()">
                    <option value="all" <?php echo $selected_year === 'all' ? 'selected' : ''; ?>>Alle Jahre</option>
                    <?php foreach ($available_years as $y): ?>
                        <option value="<?php echo $y; ?>" <?php echo (string)$y === $selected_year ? 'selected' : ''; ?>>
                            <?php echo $y; ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>

            <div class="filter-group">
                <label for="filter-station">Tankstelle (Spritpreise)</label>
                <select name="station" id="filter-station" onchange="this.form.submit()">
                    <option value="all" <?php echo $selected_station === 'all' ? 'selected' : ''; ?>>Alle Stationen (Ø)</option>
                    <?php foreach ($available_stations as $sid => $sname): ?>
                        <option value="<?php echo e($sid); ?>" <?php echo $sid === $selected_station ? 'selected' : ''; ?>>
                            <?php echo e($sname); ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>

            <div class="filter-group">
                <label for="filter-vehicle">Fahrzeug (Tankdaten)</label>
                <select name="vehicle" id="filter-vehicle" onchange="this.form.submit()">
                    <option value="all" <?php echo $selected_vehicle === 'all' ? 'selected' : ''; ?>>Alle Fahrzeuge</option>
                    <?php foreach ($available_vehicles as $veh): ?>
                        <option value="<?php echo e($veh); ?>" <?php echo $veh === $selected_vehicle ? 'selected' : ''; ?>>
                            <?php echo e($veh); ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>

            <div class="filter-actions">
                <button type="submit" class="btn btn-primary">Anwenden</button>
                <?php if ($is_filtered_custom): ?>
                    <a href="monthly_stats.php" class="btn btn-reset">Zurücksetzen</a>
                <?php endif; ?>
            </div>
        </form>
    </div>

    <!-- ========================================================== -->
    <!-- BEREICH 1: MONATLICHE SPRITPREISE                          -->
    <!-- ========================================================== -->
    <h2 id="spritpreise" class="section-title blue">Monatliche Spritpreise</h2>
    <div class="section-meta">
        Auswertung geöffneter Tankstellen &middot; <?php echo e($station_label); ?> (<?php echo e($year_label); ?>)
        <?php if ($price_overall['total_points'] > 0): ?>
            &middot; <?php echo number_format($price_overall['total_points'], 0, ',', '.'); ?> Messwerte
        <?php endif; ?>
    </div>

    <?php if (!empty($price_months)): ?>
        <!-- KPI-Karten Spritpreise -->
        <div class="stats-grid">
            <div class="stat-card">
                <h4>Ø Diesel</h4>
                <div class="stat-value"><?php echo fmtPrice($price_overall['avg_diesel']); ?></div>
                <div class="stat-sub">Min <?php echo fmtPrice($price_overall['min_diesel']); ?> &middot; Max <?php echo fmtPrice($price_overall['max_diesel']); ?></div>
            </div>
            <div class="stat-card">
                <h4>Ø E5</h4>
                <div class="stat-value"><?php echo fmtPrice($price_overall['avg_e5']); ?></div>
                <div class="stat-sub">Min <?php echo fmtPrice($price_overall['min_e5']); ?> &middot; Max <?php echo fmtPrice($price_overall['max_e5']); ?></div>
            </div>
            <div class="stat-card">
                <h4>Ø E10</h4>
                <div class="stat-value"><?php echo fmtPrice($price_overall['avg_e10']); ?></div>
                <div class="stat-sub">Min <?php echo fmtPrice($price_overall['min_e10']); ?> &middot; Max <?php echo fmtPrice($price_overall['max_e10']); ?></div>
            </div>
            <?php if ($cheapest_diesel_month !== null): ?>
                <div class="stat-card highlight-low">
                    <h4>Günstigster Monat (Diesel)</h4>
                    <div class="stat-value"><?php echo fmtPrice($cheapest_diesel_month['avg_diesel']); ?></div>
                    <div class="stat-sub"><?php echo e(fmtMonthFull($cheapest_diesel_month['ym'], true)); ?></div>
                </div>
            <?php endif; ?>
            <?php if ($priciest_diesel_month !== null && count($price_months) > 1): ?>
                <div class="stat-card highlight-high">
                    <h4>Teuerster Monat (Diesel)</h4>
                    <div class="stat-value"><?php echo fmtPrice($priciest_diesel_month['avg_diesel']); ?></div>
                    <div class="stat-sub"><?php echo e(fmtMonthFull($priciest_diesel_month['ym'], true)); ?></div>
                </div>
            <?php endif; ?>
        </div>

        <!-- Diagramm: Monatliche Spritpreise -->
        <div class="chart-card">
            <h3>Verlauf der monatlichen Durchschnittspreise</h3>
            <div class="chart-canvas-wrap">
                <canvas id="monthlyPriceChart"></canvas>
            </div>
        </div>

        <!-- Tabelle: Monatliche Spritpreise -->
        <div class="table-responsive">
            <table class="price-table sortable-table">
                <thead>
                    <tr>
                        <th class="sortable" data-sort-type="ym">Monat</th>
                        <th class="sortable" data-sort-type="number">Ø Diesel (Min / Max)</th>
                        <th class="sortable" data-sort-type="number">Ø E5 (Min / Max)</th>
                        <th class="sortable" data-sort-type="number">Ø E10 (Min / Max)</th>
                        <th class="sortable" data-sort-type="number">Messungen</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($price_months_display as $ym => $m): ?>
                        <?php
                            $is_cheapest = ($cheapest_diesel_month && count($price_months) > 1 && $cheapest_diesel_month['ym'] === $ym);
                            $is_priciest = ($priciest_diesel_month && count($price_months) > 1 && $priciest_diesel_month['ym'] === $ym);
                        ?>
                        <tr>
                            <td class="text-bold" data-sort-value="<?php echo e($ym); ?>">
                                <?php echo e(fmtMonthFull($ym, true)); ?>
                                <?php if ($is_cheapest): ?><span class="badge-low">Tief</span><?php endif; ?>
                                <?php if ($is_priciest): ?><span class="badge-high">Hoch</span><?php endif; ?>
                            </td>
                            <td data-sort-value="<?php echo $m['avg_diesel'] !== null ? $m['avg_diesel'] : -1; ?>">
                                <span class="text-bold"><?php echo fmtPrice($m['avg_diesel']); ?></span>
                                <span class="sub-range"><?php echo fmtPrice($m['min_diesel']); ?> – <?php echo fmtPrice($m['max_diesel']); ?></span>
                            </td>
                            <td data-sort-value="<?php echo $m['avg_e5'] !== null ? $m['avg_e5'] : -1; ?>">
                                <span class="text-bold"><?php echo fmtPrice($m['avg_e5']); ?></span>
                                <span class="sub-range"><?php echo fmtPrice($m['min_e5']); ?> – <?php echo fmtPrice($m['max_e5']); ?></span>
                            </td>
                            <td data-sort-value="<?php echo $m['avg_e10'] !== null ? $m['avg_e10'] : -1; ?>">
                                <span class="text-bold"><?php echo fmtPrice($m['avg_e10']); ?></span>
                                <span class="sub-range"><?php echo fmtPrice($m['min_e10']); ?> – <?php echo fmtPrice($m['max_e10']); ?></span>
                            </td>
                            <td data-sort-value="<?php echo $m['data_points']; ?>">
                                <?php echo number_format($m['data_points'], 0, ',', '.'); ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
                <tfoot>
                    <tr>
                        <td>Gesamt / Ø (<?php echo count($price_months); ?> <?php echo count($price_months) === 1 ? 'Monat' : 'Monate'; ?>)</td>
                        <td>
                            <?php echo fmtPrice($price_overall['avg_diesel']); ?>
                            <span class="sub-range"><?php echo fmtPrice($price_overall['min_diesel']); ?> – <?php echo fmtPrice($price_overall['max_diesel']); ?></span>
                        </td>
                        <td>
                            <?php echo fmtPrice($price_overall['avg_e5']); ?>
                            <span class="sub-range"><?php echo fmtPrice($price_overall['min_e5']); ?> – <?php echo fmtPrice($price_overall['max_e5']); ?></span>
                        </td>
                        <td>
                            <?php echo fmtPrice($price_overall['avg_e10']); ?>
                            <span class="sub-range"><?php echo fmtPrice($price_overall['min_e10']); ?> – <?php echo fmtPrice($price_overall['max_e10']); ?></span>
                        </td>
                        <td><?php echo number_format($price_overall['total_points'], 0, ',', '.'); ?></td>
                    </tr>
                </tfoot>
            </table>
        </div>
    <?php else: ?>
        <div class="empty-state">
            Keine Spritpreis-Daten für die gewählte Auswahl (<?php echo e($year_label); ?>, <?php echo e($station_label); ?>) vorhanden.
        </div>
    <?php endif; ?>

    <hr class="divider">

    <!-- ========================================================== -->
    <!-- BEREICH 2: MONATLICHE FAHRZEUG- & TANKSTATISTIKEN          -->
    <!-- ========================================================== -->
    <h2 id="fahrzeuge" class="section-title green">Monatliche Fahrzeug-Statistiken</h2>
    <div class="section-meta">
        <?php echo e($vehicle_label); ?> (<?php echo e($year_label); ?>) &middot; Letzter Import: <?php echo e($last_sync_time); ?> Uhr
    </div>

    <?php if (!empty($tank_months)): ?>
        <!-- KPI-Karten Fahrzeuge -->
        <div class="stats-grid">
            <div class="stat-card green">
                <h4>Gesamtkosten</h4>
                <div class="stat-value"><?php echo fmtEuro($tank_totals['cost']); ?></div>
                <div class="stat-sub">Ø <?php echo fmtEuro($tank_avg_cost_month); ?> / Monat</div>
            </div>
            <div class="stat-card green">
                <h4>Gesamtmenge</h4>
                <div class="stat-value"><?php echo number_format($tank_totals['liters'], 1, ',', '.') . ' l'; ?></div>
                <div class="stat-sub">Ø <?php echo number_format((float)$tank_avg_liters_month, 1, ',', '.') . ' l'; ?> / Monat</div>
            </div>
            <div class="stat-card green">
                <h4>Gefahrene Strecke</h4>
                <div class="stat-value"><?php echo number_format($tank_totals['distance'], 0, ',', '.') . ' km'; ?></div>
                <div class="stat-sub">Ø <?php echo number_format((float)$tank_avg_dist_month, 0, ',', '.') . ' km'; ?> / Monat</div>
            </div>
            <div class="stat-card green">
                <h4>Betankungen</h4>
                <div class="stat-value"><?php echo $tank_totals['refuels']; ?></div>
                <div class="stat-sub">Ø <?php echo fmtPrice($tank_avg_price); ?> / Liter</div>
            </div>
            <div class="stat-card highlight-low">
                <h4>Ø Verbrauch</h4>
                <div class="stat-value">
                    <?php echo $tank_avg_consumption !== null ? number_format($tank_avg_consumption, 2, ',', '.') . ' l' : '-'; ?>
                </div>
                <div class="stat-sub">pro 100 km</div>
            </div>
        </div>

        <!-- Diagramm 2a: Kosten & Liter pro Monat -->
        <div class="chart-card">
            <h3>Monatliche Tankkosten (€) &amp; getankte Menge (l)</h3>
            <div class="chart-canvas-wrap">
                <canvas id="monthlyCostChart"></canvas>
            </div>
        </div>

        <!-- Diagramm 2b: Strecke & Verbrauch pro Monat -->
        <div class="chart-card">
            <h3>Monatliche Strecke (km) &amp; Ø Verbrauch (l/100km)</h3>
            <div class="chart-canvas-wrap">
                <canvas id="monthlyConsumptionChart"></canvas>
            </div>
        </div>

        <!-- Tabelle: Monatliche Fahrzeug-Statistiken -->
        <div class="table-responsive">
            <table class="vehicle-table sortable-table">
                <thead>
                    <tr>
                        <th class="sortable" data-sort-type="ym">Monat</th>
                        <th class="sortable" data-sort-type="number">Betankungen</th>
                        <th class="sortable" data-sort-type="number">Strecke</th>
                        <th class="sortable" data-sort-type="number">Menge</th>
                        <th class="sortable" data-sort-type="number">Ø Preis/l</th>
                        <th class="sortable" data-sort-type="number">Kosten</th>
                        <th class="sortable" data-sort-type="number">Ø Verbrauch</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($tank_months_display as $ym => $m): ?>
                        <?php
                            $m_avg_price = $m['liters'] > 0 ? ($m['cost'] / $m['liters']) : null;
                            $m_avg_cons = $m['distance'] > 0 ? (($m['liters_for_consumption'] / $m['distance']) * 100) : null;
                        ?>
                        <tr>
                            <td class="text-bold" data-sort-value="<?php echo e($ym); ?>">
                                <?php echo e(fmtMonthFull($ym, true)); ?>
                            </td>
                            <td data-sort-value="<?php echo $m['refuels']; ?>">
                                <?php echo $m['refuels']; ?>
                            </td>
                            <td data-sort-value="<?php echo round($m['distance'], 2); ?>">
                                <?php echo $m['distance'] > 0 ? number_format($m['distance'], 0, ',', '.') . ' km' : '<span class="text-muted">-</span>'; ?>
                            </td>
                            <td data-sort-value="<?php echo round($m['liters'], 2); ?>">
                                <?php echo number_format($m['liters'], 2, ',', '.') . ' l'; ?>
                            </td>
                            <td data-sort-value="<?php echo $m_avg_price !== null ? round($m_avg_price, 4) : -1; ?>">
                                <?php echo fmtPrice($m_avg_price); ?>
                            </td>
                            <td class="text-bold" data-sort-value="<?php echo round($m['cost'], 2); ?>">
                                <?php echo fmtEuro($m['cost']); ?>
                            </td>
                            <td data-sort-value="<?php echo $m_avg_cons !== null ? round($m_avg_cons, 2) : -1; ?>">
                                <?php if ($m_avg_cons !== null): ?>
                                    <span class="badge-consumption"><?php echo number_format($m_avg_cons, 2, ',', '.') . ' l/100km'; ?></span>
                                <?php else: ?>
                                    <span class="text-muted">-</span>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
                <tfoot>
                    <tr>
                        <td>Gesamt / Ø (<?php echo $active_tank_months; ?> <?php echo $active_tank_months === 1 ? 'Monat' : 'Monate'; ?>)</td>
                        <td><?php echo $tank_totals['refuels']; ?></td>
                        <td><?php echo $tank_totals['distance'] > 0 ? number_format($tank_totals['distance'], 0, ',', '.') . ' km' : '-'; ?></td>
                        <td><?php echo number_format($tank_totals['liters'], 2, ',', '.') . ' l'; ?></td>
                        <td><?php echo fmtPrice($tank_avg_price); ?></td>
                        <td><?php echo fmtEuro($tank_totals['cost']); ?></td>
                        <td>
                            <?php echo $tank_avg_consumption !== null ? number_format($tank_avg_consumption, 2, ',', '.') . ' l/100km' : '-'; ?>
                        </td>
                    </tr>
                </tfoot>
            </table>
        </div>

        <!-- Aufschlüsselung nach Fahrzeug (wenn mehrere Fahrzeuge im Zeitraum) -->
        <?php if ($selected_vehicle === 'all' && count($vehicle_breakdown) > 1): ?>
            <h3 class="subsection-title">Aufschlüsselung nach Fahrzeug (<?php echo e($year_label); ?>)</h3>
            <div class="table-responsive">
                <table class="vehicle-table">
                    <thead>
                        <tr>
                            <th>Fahrzeug</th>
                            <th>Betankungen</th>
                            <th>Strecke</th>
                            <th>Menge</th>
                            <th>Kosten</th>
                            <th>Ø Kosten/Monat</th>
                            <th>Ø Verbrauch</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($vehicle_breakdown as $vb): ?>
                            <?php
                                $vb_months = count($vb['months']);
                                $vb_cons = $vb['distance'] > 0 ? (($vb['liters_for_consumption'] / $vb['distance']) * 100) : null;
                                $vb_cost_per_month = $vb_months > 0 ? ($vb['cost'] / $vb_months) : 0;
                            ?>
                            <tr>
                                <td class="text-bold">
                                    <a href="monthly_stats.php?year=<?php echo urlencode($selected_year); ?>&station=<?php echo urlencode($selected_station); ?>&vehicle=<?php echo urlencode($vb['name']); ?>#fahrzeuge" class="vehicle-link">
                                        <?php echo e($vb['name']); ?>
                                    </a>
                                    <span class="sub-range">
                                        <a href="vehicle_details.php?name=<?php echo urlencode($vb['name']); ?>" style="color: #666; text-decoration: none;">Tankverlauf &rarr;</a>
                                    </span>
                                </td>
                                <td><?php echo $vb['refuels']; ?></td>
                                <td><?php echo $vb['distance'] > 0 ? number_format($vb['distance'], 0, ',', '.') . ' km' : '<span class="text-muted">-</span>'; ?></td>
                                <td><?php echo number_format($vb['liters'], 2, ',', '.') . ' l'; ?></td>
                                <td class="text-bold"><?php echo fmtEuro($vb['cost']); ?></td>
                                <td><?php echo fmtEuro($vb_cost_per_month); ?></td>
                                <td>
                                    <?php if ($vb_cons !== null): ?>
                                        <span class="badge-consumption"><?php echo number_format($vb_cons, 2, ',', '.') . ' l/100km'; ?></span>
                                    <?php else: ?>
                                        <span class="text-muted">-</span>
                                    <?php endif; ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    <?php else: ?>
        <div class="empty-state">
            Keine Fahrzeug- oder Tankdaten für die gewählte Auswahl (<?php echo e($year_label); ?>, <?php echo e($vehicle_label); ?>) vorhanden.
        </div>
    <?php endif; ?>

    <div class="footer-nav">
        <a href="index.php" class="back-link">&larr; Zurück zur Übersicht</a>
    </div>
</div>

<!-- ====================================================================== -->
<!-- 9. JAVASCRIPT: CHART.JS-DIAGRAMME & CLIENTSEITIGE TABELLENSORTIERUNG   -->
<!-- ====================================================================== -->
<script>
// Zahlen- und Währungsformatierer im deutschen Format (Komma als Dezimaltrennzeichen)
const formatEur3 = (val) => new Intl.NumberFormat('de-DE', {
    style: 'currency', currency: 'EUR', minimumFractionDigits: 3, maximumFractionDigits: 3
}).format(val);

const formatEur2 = (val) => new Intl.NumberFormat('de-DE', {
    style: 'currency', currency: 'EUR', minimumFractionDigits: 2, maximumFractionDigits: 2
}).format(val);

const formatNum = (val, decimals = 1) => new Intl.NumberFormat('de-DE', {
    minimumFractionDigits: decimals, maximumFractionDigits: decimals
}).format(val);

// ----------------------------------------------------------------------------
// 9.1 Liniendiagramm: Monatliche Durchschnittspreise (Diesel, E5, E10)
// ----------------------------------------------------------------------------
const priceLabels = <?php echo json_encode($price_chart_labels, $json_flags); ?>;
const priceMeta = <?php echo json_encode($price_chart_meta, $json_flags); ?>;

if (priceLabels.length > 0 && document.getElementById('monthlyPriceChart')) {
    const ctxPrice = document.getElementById('monthlyPriceChart').getContext('2d');
    new Chart(ctxPrice, {
        type: 'line',
        data: {
            labels: priceLabels,
            datasets: [
                {
                    label: 'Ø Diesel',
                    data: <?php echo json_encode($price_chart_diesel, $json_flags); ?>,
                    borderColor: 'rgba(255, 99, 132, 1)',
                    backgroundColor: 'rgba(255, 99, 132, 0.12)',
                    tension: 0.2,
                    pointRadius: 4,
                    pointHoverRadius: 6,
                    spanGaps: true
                },
                {
                    label: 'Ø E5',
                    data: <?php echo json_encode($price_chart_e5, $json_flags); ?>,
                    borderColor: 'rgba(54, 162, 235, 1)',
                    backgroundColor: 'rgba(54, 162, 235, 0.12)',
                    tension: 0.2,
                    pointRadius: 4,
                    pointHoverRadius: 6,
                    spanGaps: true
                },
                {
                    label: 'Ø E10',
                    data: <?php echo json_encode($price_chart_e10, $json_flags); ?>,
                    borderColor: 'rgba(75, 192, 192, 1)',
                    backgroundColor: 'rgba(75, 192, 192, 0.12)',
                    tension: 0.2,
                    pointRadius: 4,
                    pointHoverRadius: 6,
                    spanGaps: true
                }
            ]
        },
        options: {
            responsive: true,
            maintainAspectRatio: false,
            interaction: { mode: 'index', intersect: false },
            scales: {
                y: {
                    beginAtZero: false,
                    ticks: {
                        callback: (value) => formatEur3(value)
                    }
                }
            },
            plugins: {
                tooltip: {
                    callbacks: {
                        title: (items) => {
                            const idx = items[0].dataIndex;
                            return priceMeta[idx] ? priceMeta[idx].title : items[0].label;
                        },
                        label: (ctx) => {
                            if (ctx.parsed.y === null) return null;
                            const meta = priceMeta[ctx.dataIndex];
                            let line = `${ctx.dataset.label}: ${formatEur3(ctx.parsed.y)}`;
                            if (meta) {
                                if (ctx.datasetIndex === 0 && meta.min_diesel !== null) {
                                    line += ` (Min ${formatEur3(meta.min_diesel)} / Max ${formatEur3(meta.max_diesel)})`;
                                } else if (ctx.datasetIndex === 1 && meta.min_e5 !== null) {
                                    line += ` (Min ${formatEur3(meta.min_e5)} / Max ${formatEur3(meta.max_e5)})`;
                                } else if (ctx.datasetIndex === 2 && meta.min_e10 !== null) {
                                    line += ` (Min ${formatEur3(meta.min_e10)} / Max ${formatEur3(meta.max_e10)})`;
                                }
                            }
                            return line;
                        }
                    }
                }
            }
        }
    });
}

// ----------------------------------------------------------------------------
// 9.2 Kombi-Diagramme: Monatliche Tankkosten/Menge & Strecke/Verbrauch
// ----------------------------------------------------------------------------
// Linke Y-Achse = Balken (Kosten bzw. Strecke), rechte Y-Achse = Linie (Liter bzw. Verbrauch).
// Bei "Alle Fahrzeuge" mit >1 Fahrzeug werden die Kosten-Balken pro Fahrzeug gestapelt.
const tankLabels = <?php echo json_encode($tank_chart_labels, $json_flags); ?>;
const tankTitles = <?php echo json_encode($tank_chart_titles, $json_flags); ?>;
const useStackedVehicles = <?php echo json_encode($use_stacked_vehicles, $json_flags); ?>;

if (tankLabels.length > 0 && document.getElementById('monthlyCostChart')) {
    const vehiclePalette = [
        { bg: 'rgba(40, 167, 69, 0.72)', border: 'rgba(40, 167, 69, 1)' },
        { bg: 'rgba(23, 162, 184, 0.72)', border: 'rgba(23, 162, 184, 1)' },
        { bg: 'rgba(255, 193, 7, 0.72)', border: 'rgba(211, 158, 0, 1)' },
        { bg: 'rgba(111, 66, 193, 0.72)', border: 'rgba(111, 66, 193, 1)' },
        { bg: 'rgba(253, 126, 20, 0.72)', border: 'rgba(253, 126, 20, 1)' }
    ];

    const costDatasets = [];
    if (useStackedVehicles) {
        const byVehicle = <?php echo json_encode($tank_cost_datasets_by_vehicle, $json_flags); ?>;
        Object.keys(byVehicle).forEach((vehName, i) => {
            const col = vehiclePalette[i % vehiclePalette.length];
            costDatasets.push({
                type: 'bar',
                label: `Kosten: ${vehName}`,
                data: byVehicle[vehName],
                backgroundColor: col.bg,
                borderColor: col.border,
                borderWidth: 1,
                yAxisID: 'y',
                stack: 'costs',
                order: 2
            });
        });
    } else {
        costDatasets.push({
            type: 'bar',
            label: 'Tankkosten (€)',
            data: <?php echo json_encode($tank_chart_cost, $json_flags); ?>,
            backgroundColor: 'rgba(40, 167, 69, 0.65)',
            borderColor: 'rgba(40, 167, 69, 1)',
            borderWidth: 1,
            yAxisID: 'y',
            order: 2
        });
    }

    costDatasets.push({
        type: 'line',
        label: 'Menge (Liter)',
        data: <?php echo json_encode($tank_chart_liters, $json_flags); ?>,
        borderColor: 'rgba(0, 123, 255, 1)',
        backgroundColor: 'rgba(0, 123, 255, 0.15)',
        borderWidth: 2,
        tension: 0.2,
        pointRadius: 4,
        yAxisID: 'y1',
        order: 1
    });

    new Chart(document.getElementById('monthlyCostChart').getContext('2d'), {
        data: {
            labels: tankLabels,
            datasets: costDatasets
        },
        options: {
            responsive: true,
            maintainAspectRatio: false,
            interaction: { mode: 'index', intersect: false },
            scales: {
                x: { stacked: useStackedVehicles },
                y: {
                    type: 'linear',
                    position: 'left',
                    stacked: useStackedVehicles,
                    beginAtZero: true,
                    title: { display: true, text: 'Kosten (€)' },
                    ticks: { callback: (v) => formatEur2(v) }
                },
                y1: {
                    type: 'linear',
                    position: 'right',
                    beginAtZero: true,
                    grid: { drawOnChartArea: false },
                    title: { display: true, text: 'Menge (l)' },
                    ticks: { callback: (v) => `${formatNum(v, 0)} l` }
                }
            },
            plugins: {
                tooltip: {
                    callbacks: {
                        title: (items) => tankTitles[items[0].dataIndex] || items[0].label,
                        label: (ctx) => {
                            if (ctx.parsed.y === null) return null;
                            if (ctx.dataset.yAxisID === 'y1') {
                                return `${ctx.dataset.label}: ${formatNum(ctx.parsed.y, 2)} l`;
                            }
                            return `${ctx.dataset.label}: ${formatEur2(ctx.parsed.y)}`;
                        }
                    }
                }
            }
        }
    });
}

if (tankLabels.length > 0 && document.getElementById('monthlyConsumptionChart')) {
    new Chart(document.getElementById('monthlyConsumptionChart').getContext('2d'), {
        data: {
            labels: tankLabels,
            datasets: [
                {
                    type: 'bar',
                    label: 'Strecke (km)',
                    data: <?php echo json_encode($tank_chart_distance, $json_flags); ?>,
                    backgroundColor: 'rgba(54, 162, 235, 0.5)',
                    borderColor: 'rgba(54, 162, 235, 1)',
                    borderWidth: 1,
                    yAxisID: 'y',
                    order: 2
                },
                {
                    type: 'line',
                    label: 'Ø Verbrauch (l/100km)',
                    data: <?php echo json_encode($tank_chart_consumption, $json_flags); ?>,
                    borderColor: 'rgba(217, 83, 79, 1)',
                    backgroundColor: 'rgba(217, 83, 79, 0.15)',
                    borderWidth: 2,
                    tension: 0.2,
                    pointRadius: 4,
                    spanGaps: true,
                    yAxisID: 'y1',
                    order: 1
                }
            ]
        },
        options: {
            responsive: true,
            maintainAspectRatio: false,
            interaction: { mode: 'index', intersect: false },
            scales: {
                y: {
                    type: 'linear',
                    position: 'left',
                    beginAtZero: true,
                    title: { display: true, text: 'Strecke (km)' },
                    ticks: { callback: (v) => `${formatNum(v, 0)} km` }
                },
                y1: {
                    type: 'linear',
                    position: 'right',
                    beginAtZero: false,
                    grid: { drawOnChartArea: false },
                    title: { display: true, text: 'Verbrauch (l/100km)' },
                    ticks: { callback: (v) => `${formatNum(v, 1)} l` }
                }
            },
            plugins: {
                tooltip: {
                    callbacks: {
                        title: (items) => tankTitles[items[0].dataIndex] || items[0].label,
                        label: (ctx) => {
                            if (ctx.parsed.y === null) return null;
                            if (ctx.dataset.yAxisID === 'y1') {
                                return `${ctx.dataset.label}: ${formatNum(ctx.parsed.y, 2)} l/100km`;
                            }
                            return `${ctx.dataset.label}: ${formatNum(ctx.parsed.y, 0)} km`;
                        }
                    }
                }
            }
        }
    });
}

// ----------------------------------------------------------------------------
// 9.3 Clientseitige Tabellensortierung (sortiert nur <tbody>, <tfoot> bleibt fix)
// ----------------------------------------------------------------------------
// Jede Zelle trägt ein rohes `data-sort-value`-Attribut (z.B. "2026-12" oder 1.629),
// sodass ohne aufwändiges Text-Parsing exakt nach Datum oder Zahl sortiert werden kann.
document.addEventListener('DOMContentLoaded', () => {
    document.querySelectorAll('table.sortable-table').forEach((table) => {
        const headers = table.querySelectorAll('thead th.sortable');
        const tbody = table.querySelector('tbody');
        if (!tbody) return;

        headers.forEach((header, index) => {
            header.addEventListener('click', () => {
                const type = header.getAttribute('data-sort-type');
                const isAsc = header.classList.contains('asc');

                headers.forEach((h) => h.classList.remove('asc', 'desc'));
                header.classList.add(isAsc ? 'desc' : 'asc');

                const rows = Array.from(tbody.querySelectorAll('tr'));
                rows.sort((rowA, rowB) => {
                    const cellA = rowA.cells[index];
                    const cellB = rowB.cells[index];
                    const rawA = cellA.getAttribute('data-sort-value') ?? cellA.textContent.trim();
                    const rawB = cellB.getAttribute('data-sort-value') ?? cellB.textContent.trim();

                    let valA = rawA;
                    let valB = rawB;
                    if (type === 'number') {
                        valA = parseFloat(rawA);
                        valB = parseFloat(rawB);
                        if (isNaN(valA)) valA = -1;
                        if (isNaN(valB)) valB = -1;
                    }

                    if (valA === valB) return 0;
                    return isAsc ? (valA < valB ? 1 : -1) : (valA > valB ? 1 : -1);
                });

                rows.forEach((row) => tbody.appendChild(row));
            });
        });
    });
});
</script>

</body>
</html>
