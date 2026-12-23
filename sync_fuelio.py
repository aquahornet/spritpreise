"""
===============================================================================
  DATEI: sync_fuelio.py (Synchronisations-Skript für Fuelio-Tankdaten)
===============================================================================
  Zweck:
    Lädt die jeweils neueste Fuelio-Backup-ZIP-Datei je Fahrzeug aus einem
    Google-Drive-Ordner herunter, liest die darin enthaltene CSV-Datei im
    Arbeitsspeicher aus und trägt noch nicht vorhandene Tankvorgänge in die
    MySQL-Tabelle `tankdaten` ein.

  Ausführung:
    Wird manuell oder per Cronjob gestartet:
      python3 /var/www/html/sync_fuelio.py

  Benötigte Dateien & Variablen:
    - .env            : DB_HOST, DB_USER, DB_PASS, DB_NAME
    - google_key.json : Google-Service-Account-Schlüssel (Lesezugriff auf Drive)
    - last_sync.txt   : Wird am Ende mit dem aktuellen Zeitstempel überschrieben

  Aufbau dieser Datei:
    1. Pfade, .env-Datei & Datenbank-Konfiguration laden
    2. Google-Drive-Ordner & Fahrzeug-Zuordnung (VEHICLES) festlegen
    3. Verbindung zur Google Drive API und MySQL-Datenbank aufbauen
    4. Schleife je Fahrzeug:
       a) Neueste ZIP-Datei im Google-Drive-Ordner suchen
       b) ZIP-Datei direkt in den Arbeitsspeicher herunterladen
       c) Erste enthaltene CSV-Datei aus dem ZIP entpacken
       d) Abschnitt `## Log` aus der Fuelio-CSV herausfiltern
       e) Einträge chronologisch prüfen (Duplikat-Schutz per fuelio_guid)
          und neue Tankvorgänge in `tankdaten` einfügen
    5. Verbindung schließen & Sync-Zeitstempel in `last_sync.txt` speichern
===============================================================================
"""

import os
import io
import zipfile
import csv
from datetime import datetime
import mysql.connector
from google.oauth2.service_account import Credentials
from googleapiclient.discovery import build
from googleapiclient.http import MediaIoBaseDownload
from dotenv import load_dotenv

# ----------------------------------------------------------------------------
# 1. PFADE & .env-KONFIGURATION LADEN
# ----------------------------------------------------------------------------

# Absoluten Ordnerpfad dieses Skripts ermitteln, damit relative Dateien (.env,
# google_key.json, last_sync.txt) auch bei Ausführung über Cron zuverlässig
# gefunden werden – unabhängig vom aktuellen Arbeitsverzeichnis.
SCRIPT_DIR = os.path.dirname(os.path.abspath(__file__))
ENV_PATH = os.path.join(SCRIPT_DIR, '.env')

if os.path.exists(ENV_PATH):
    load_dotenv(ENV_PATH)
else:
    print(f"Warnung: .env Datei wurde unter {ENV_PATH} nicht gefunden!")

# Zugangsdaten für mysql.connector aus den geladenen Umgebungsvariablen übernehmen
DB_CONFIG = {
    'host': os.getenv('DB_HOST', 'localhost'),
    'user': os.getenv('DB_USER'),
    'password': os.getenv('DB_PASS'),
    'database': os.getenv('DB_NAME')
}

# ----------------------------------------------------------------------------
# 2. GOOGLE-DRIVE-ORDNER & FAHRZEUG-KONFIGURATION
# ----------------------------------------------------------------------------

# ID des Google-Drive-Ordners, in den die Fuelio-App ihre Sync-ZIPs hochlädt
FOLDER_ID = '1ocfUPOgds7OaWG4Cjm7H9hUtbBbO2v-S'

# Zuordnung: Fuelio-Fahrzeug-ID (aus Dateiname `vehicle-<ID>-sync...`) -> Anzeigename in der DB.
# Neue Fahrzeuge einfach hier mit ihrer Fuelio-ID ergänzen.
VEHICLES = {
    '2': 'Opel Insignia CT',
    '5': 'Honda CB1000R'  # Falls die Honda eine andere ID hat (4 oder 5), hier anpassen!
}

# ----------------------------------------------------------------------------
# 3. VERBINDUNG ZU GOOGLE DRIVE & MYSQL HERSTELLEN
# ----------------------------------------------------------------------------

# Nur Leserechte auf Google Drive anfordern (mehr wird für den Download nicht benötigt)
SCOPES = ['https://www.googleapis.com/auth/drive.readonly']
KEY_FILE = os.path.join(SCRIPT_DIR, 'google_key.json')

if not os.path.exists(KEY_FILE):
    print(f"Fehler: {KEY_FILE} wurde im Ordner nicht gefunden!")
    exit(1)

creds = Credentials.from_service_account_file(KEY_FILE, scopes=SCOPES)
service = build('drive', 'v3', credentials=creds)

# Verbindung zur MySQL-Datenbank aufbauen
try:
    conn = mysql.connector.connect(**DB_CONFIG)
    cursor = conn.cursor()
    print("Erfolgreich mit der MySQL-Datenbank verbunden.\n")
except mysql.connector.Error as err:
    print(f"Datenbankverbindungsfehler: {err}")
    exit(1)

# ----------------------------------------------------------------------------
# 4. SYNCHRONISATION JE FAHRZEUG DURCHLAUFEN
# ----------------------------------------------------------------------------

for vehicle_id, vehicle_name in VEHICLES.items():
    print(f"=== Starte Synchronisation für: {vehicle_name} (ID: {vehicle_id}) ===")
    
    # 4a) Nach der zuletzt geänderten ZIP-Datei für dieses Fahrzeug im Ordner suchen
    query = f"'{FOLDER_ID}' in parents and name contains 'vehicle-{vehicle_id}-sync' and mimeType = 'application/zip'"
    
    try:
        results = service.files().list(
            q=query,
            orderBy="modifiedTime desc",  # Neueste Datei zuerst
            pageSize=1,                   # Nur die aktuellste Datei wird benötigt
            fields="files(id, name)"
        ).execute()
    except Exception as e:
        print(f"Fehler beim Aufruf der Google API für {vehicle_name}: {e}")
        continue

    items = results.get('files', [])

    if not items:
        print(f"Keine ZIP-Datei für 'vehicle-{vehicle_id}-sync' ({vehicle_name}) im Ordner gefunden! Überspringe...\n")
        continue

    file_id = items[0]['id']
    file_name = items[0]['name']
    print(f"Gefunden: {file_name} (ID: {file_id})")

    # 4b) ZIP-Datei in einen In-Memory-Puffer (io.BytesIO) herunterladen,
    #     sodass keine temporären Dateien auf der Festplatte liegen bleiben.
    print("Lade Datei von Google Drive herunter...")
    request = service.files().get_media(fileId=file_id)
    fh = io.BytesIO()
    downloader = MediaIoBaseDownload(fh, request)
    done = False
    while done is False:
        status, done = downloader.next_chunk()

    # 4c) Lesezeiger zurück an den Anfang setzen, ZIP öffnen und erste CSV auslesen
    fh.seek(0)
    try:
        with zipfile.ZipFile(fh) as z:
            csv_files = [f for f in z.namelist() if f.endswith('.csv')]
            if not csv_files:
                print(f"Fehler: Keine CSV-Datei in der ZIP für {vehicle_name} gefunden.\n")
                continue
            
            with z.open(csv_files[0]) as csv_file:
                file_content = csv_file.read().decode('utf-8').splitlines()
    except Exception as e:
        print(f"Fehler beim Entpacken der ZIP für {vehicle_name}: {e}\n")
        continue

    # 4d) Fuelio-CSV ist in mehrere Abschnitte unterteilt (z.B. `## Vehicle`, `## Log`, `## Costs`).
    #     Hier sammeln wir ausschließlich die Datenzeilen aus dem Abschnitt `## Log`.
    reader = csv.reader(file_content)
    in_log_section = False
    log_header = None
    log_rows = []

    for row in reader:
        if not row:
            continue
        if row[0].startswith('## Log'):
            in_log_section = True
            continue
        if in_log_section and row[0].startswith('##'):
            # Nächster Abschnitt beginnt -> Log-Bereich ist vollständig eingelesen
            break
        if in_log_section:
            if log_header is None:
                log_header = row  # Erste Zeile nach `## Log` enthält die Spaltennamen
            else:
                log_rows.append(row)

    print(f"Verarbeitung von {len(log_rows)} CSV-Einträgen gestartet...")

    inserted_count = 0
    skipped_count = 0

    # 4e) Einträge rückwärts durchgehen (in Fuelio stehen die neuesten oben -> so werden
    #     älteste Einträge zuerst eingefügt).
    #     Spaltenindizes in der Fuelio-CSV:
    #       row[0]  = Datum & Uhrzeit ('YYYY-MM-DD HH:MM')
    #       row[1]  = Kilometerstand (km)
    #       row[2]  = Getankte Menge (Liter)
    #       row[8]  = Name der Tankstelle (optional)
    #       row[13] = Preis pro Liter (€)
    #       row[19] = Eindeutige Fuelio-GUID (verhindert doppelte Importe)
    for row in reversed(log_rows):
        guid = row[19]

        # Prüfen, ob genau dieser Tankvorgang anhand der GUID bereits importiert wurde
        cursor.execute("SELECT 1 FROM tankdaten WHERE fuelio_guid = %s", (guid,))
        if cursor.fetchone():
            skipped_count += 1
            continue

        # Rohwerte in passende Datentypen für MySQL umwandeln
        raw_date = row[0]  # Beispiel: '2026-06-19 17:54'
        formatted_date = datetime.strptime(raw_date, '%Y-%m-%d %H:%M').strftime('%Y-%m-%d %H:%M:%S')

        km_stand = float(row[1])
        liter = float(row[2])
        tankstelle = row[8] if row[8] else None
        preis_pro_liter = float(row[13])

        # Neuen Tankvorgang per parametrisiertem INSERT in `tankdaten` speichern
        sql = """
            INSERT INTO tankdaten (fahrzeug, datum, km_stand, liter, preis, tankstelle, fuelio_guid) 
            VALUES (%s, %s, %s, %s, %s, %s, %s)
        """
        values = (vehicle_name, formatted_date, km_stand, liter, preis_pro_liter, tankstelle, guid)
        
        try:
            cursor.execute(sql, values)
            inserted_count += 1
        except mysql.connector.Error as err:
            print(f"Fehler bei Eintrag für {vehicle_name} am {raw_date}: {err}")

    # Alle neuen Einträge dieses Fahrzeugs dauerhaft in die Datenbank schreiben
    conn.commit()
    print(f"Ergebnis für {vehicle_name}: {inserted_count} importiert, {skipped_count} übersprungen.\n")

# ----------------------------------------------------------------------------
# 5. AUFRÄUMEN & LETZTEN SYNC-ZEITPUNKT SPEICHERN
# ----------------------------------------------------------------------------

if 'conn' in locals() and conn.is_connected():
    cursor.close()
    conn.close()
    print("Alle Fahrzeuge verarbeitet. Datenbankverbindung sauber geschlossen.")

# Zeitstempel in last_sync.txt schreiben (wird von index.php & monthly_stats.php angezeigt)
try:
    with open(os.path.join(SCRIPT_DIR, 'last_sync.txt'), 'w') as f:
        f.write(datetime.now().strftime('%Y-%m-%d %H:%M:%S'))
except Exception as e:
    print(f"Fehler beim Schreiben des Sync-Zeitpunkts: {e}")
