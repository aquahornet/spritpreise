<?php
/*
===============================================================================
  DATEI: fetch_prices.php (Hintergrund-Skript / Cronjob für Spritpreise)
===============================================================================
  Zweck:
    Ruft die aktuellen Kraftstoffpreise (Diesel, E5, E10) sowie den
    Öffnungsstatus für alle konfigurierten Tankstellen von der Tankerkönig-API
    ab und speichert sie als neuen Zeitreihen-Eintrag in der Tabelle `preise`.

  Ausführung:
    Wird typischerweise automatisch per Cronjob gestartet (z.B. alle 15 Min.):
      php /var/www/html/fetch_prices.php >> /var/www/html/cron_log.txt

  Benötigte Variablen in `.env`:
    - DB_HOST, DB_USER, DB_PASS, DB_NAME : Zugangsdaten zur MySQL-Datenbank
    - STATION_IDS                        : Kommagetrennte Liste der Tankstellen-IDs
    - TANKERKOENIG_API_KEY               : Persönlicher API-Key von Tankerkönig

  Aufbau dieser Datei:
    1. .env-Konfiguration & Zeitzone laden
    2. Datenbankverbindung aufbauen
    3. Tankerkönig-API abfragen & JSON auswerten
    4. Preise je Station in Tabelle `preise` speichern & Status loggen
===============================================================================
*/

// ----------------------------------------------------------------------------
// 1. .env-DATEI LADEN & ZEITZONE SETZEN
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
    // PHP_EOL sorgt im Cron-Log auf Linux für einen sauberen Zeilenumbruch
    die("Fehler: Datenbank-Konfiguration fehlt. Bitte stelle sicher, dass die .env-Datei auf dem Server existiert (Hinweis: Dein rsync-Befehl schließt .env-Dateien aus)." . PHP_EOL);
}

// ----------------------------------------------------------------------------
// 2. VERBINDUNG ZUR DATENBANK HERSTELLEN
// ----------------------------------------------------------------------------

$conn = new mysqli($db_host, $db_user, $db_pass, $db_name);
if ($conn->connect_error) {
    die("Verbindung fehlgeschlagen: " . $conn->connect_error . PHP_EOL);
}
// MySQL-Zeitzone an PHP angleichen, damit der automatische `timestamp`-Wert stimmt
$conn->query("SET time_zone = '" . date('P') . "'");

// ----------------------------------------------------------------------------
// 3. DATEN VON DER TANKERKÖNIG-API ABRUFEN
// ----------------------------------------------------------------------------

// API-URL aus den .env-Variablen zusammensetzen (urlencode sichert Sonderzeichen ab)
$url = "https://creativecommons.tankerkoenig.de/json/prices.php?ids=" . urlencode($_ENV['STATION_IDS'] ?? '') . "&apikey=" . urlencode($_ENV['TANKERKOENIG_API_KEY'] ?? '');

// HTTP-GET-Abfrage an die API senden und JSON-Antwort in ein PHP-Array umwandeln
$response = file_get_contents($url);
$data = json_decode($response, true);

// ----------------------------------------------------------------------------
// 4. PREISE IN TABELLE `preise` SPEICHERN
// ----------------------------------------------------------------------------

if ($data && $data['ok']) {
    // Die API liefert unter $data['prices'] ein Array im Format: [station_id => [...]]
    foreach ($data['prices'] as $id => $prices) {
        $status = $prices['status'];

        if ($status == "open") {
            // Geöffnete Station: gemeldete Preise übernehmen
            $isOpen = 1;
            $e5 = $prices['e5'];
            $e10 = $prices['e10'];
            $diesel = $prices['diesel'];
        } else {
            // Geschlossene Station (oder kein Preis gemeldet): Preise als NULL ablegen,
            // damit sie Durchschnitte und Statistiken nicht verfälschen.
            $isOpen = 0;
            $e5 = null;
            $e10 = null;
            $diesel = null;
        }

        // Neuen Messpunkt per Prepared Statement in die Tabelle `preise` einfügen
        // (die Spalte `timestamp` wird in der Datenbank automatisch per DEFAULT CURRENT_TIMESTAMP gesetzt)
        $stmt = $conn->prepare("INSERT INTO preise (station_id, diesel, e5, e10, isOpen) VALUES (?, ?, ?, ?, ?)");
        $stmt->bind_param("sdddi", $id, $diesel, $e5, $e10, $isOpen);
        $stmt->execute();
        $stmt->close();
    }
    
    // Erfolgsmeldung mit Zeitstempel für cron_log.txt ausgeben
    echo "Daten erfolgreich aktualisiert: " . date("d.m.Y H:i:s") . PHP_EOL;

} else {
    // Fehlermeldung loggen, falls die API nicht erreichbar war oder ok=false geliefert hat
    echo "Fehler beim Abrufen der API-Daten am " . date("d.m.Y H:i:s") . PHP_EOL;
}

// Datenbankverbindung sauber schließen
$conn->close();
?>
