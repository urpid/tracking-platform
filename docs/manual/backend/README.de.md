# Backend

[English](README.md) · **Deutsch**

Selbst gehostetes Backend der **JustWeird Tracking Platform** für handelsüblichen Webspace (kein Composer, Node.js oder SSH nötig). Das System befindet sich in der Entwicklungsphase und ist auf geringe Hardware-Anforderungen ausgelegt.

## Voraussetzungen

- **PHP:** 64-Bit, Version `>= 8.2` und `< 9.0` (Erweiterungen: `pdo_mysql`, `json`, `mbstring`, `fileinfo`, `tokenizer`, `ctype`; für Online-Updates zusätzlich `zip`)
- **Datenbank:** MySQL / MariaDB
- **Cronjob:** PHP-CLI-Aufgabe beim Hoster (für die automatische Track-Ableitung und Bereinigung)

## Installation & Ersteinrichtung

1. `backend-vVERSION.zip` aus den Releases entpacken und vollständig (inkl. `.htaccess` und `BUILD.json`, im FTP-**Binär-Modus**) in das Webverzeichnis hochladen.
2. Die URL des Webverzeichnisses im Browser öffnen — der Installer startet automatisch.
3. **Installation** ausfüllen: Umgebung (`Produktion` oder `Entwicklung`), öffentliche Basis-URL (ohne `index.php`) und Absender-E-Mail.
4. **Datenbank** eintragen: Server (aus der Basis-URL vorbelegt), Port (`3306`), Datenbankname, Benutzer, Passwort, Tabellenpräfix (`tp_`) und optional *„Tabellen falls vorhanden löschen“*.
5. **Erstes Betreiberkonto** anlegen (Passwort mindestens 12 Zeichen), AGB und Datenschutz bestätigen und absenden. Der Installer sperrt sich danach automatisch.

## Cronjob (Track-Ableitung & Bereinigung)

Uploads speichern Rohpositionen sofort. Tracks werden ausschließlich per **PHP-CLI** über `cron.php` abgeleitet — ein Aufruf per URL liefert absichtlich `404`.

- **Webspace-Panel (z. B. Plesk):** Aufgabentyp **„PHP-Skript ausführen“**, Skriptpfad `<webroot>/cron.php`, PHP `8.2`–`8.5`, Intervall `* * * * *` (jede Minute) oder `*/5 * * * *` (alle 5 Minuten). Argumente sind optional.
- **Crontab-Beispiel:**
  ```cron
  */5 * * * * /usr/bin/php /pfad/zum/backend/cron.php --max-points=5000
  ```
- **Optionen (optional):** `--max-points=1..5000` (Standard: `5000`), `--locale=de|en` (Standard: `de`, nur Ausgabesprache), `--db-host=HOST` (sonst aus `config/runtime.php`).
- **Hinweise:** Max. 30 Sekunden pro Lauf; parallele Aufrufe sind per DB-Lock sicher. Logs immer außerhalb des Webverzeichnisses ablegen.
- **Automatische Bereinigung:** Im Leerlauf entfernt `cron.php` standardmäßig nach **90 Tagen** gelöschte Tracks (`invalid`, inkl. ihrer verwaisten Rohpositionen), ersetzte Alt-Tracks (`superseded`) sowie technische Altlasten (abgelaufene Sitzungen, Tokens, Rate-Limits, Konflikte, erledigte Commands und abgeschlossene Jobs) endgültig. Einstellbar unter **System → Konfiguration** (`0` deaktiviert die Bereinigung); aktive Tracks und Positionen bleiben erhalten.
- **Exit-Codes:**
  - `0` — OK (Restarbeit ggf. im nächsten Lauf)
  - `1` — Fehler bei PHP-Version, `config/runtime.php`, DB-Verbindung oder offenen Migrationen
  - `2` — mindestens ein Job fehlgeschlagen oder wegen beschädigter Daten ausgeschlossen
  - `3` — Backend-Update aktiv (Wartungslock)

## Update

1. Im Betreiberbereich **Systemupdate** öffnen.
2. Das passende Update-ZIP (`backend-vQUELLE-auf-ZIEL-update.zip`) hochladen.
3. Update starten und alle angezeigten Schritte bis zum Abschluss durchlaufen.

## Geräte & USB-Flasher

- Geräte lassen sich im Backend direkt mit optionalem Device-Token (`dvt_...`) anlegen oder später in den Geräteeinstellungen verwalten.
- Der Link **USB-Flasher** in der Kopfzeile (`assets/flasher/`) öffnet den [Browser-/USB-Flasher](../flasher/README.de.md) in einem neuen Tab.

## Screenshots

![Track-Ansicht im Backend](screenshot-tracks.png)
