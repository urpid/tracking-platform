# Trackableitungen

Positionsannahme, automatische Trackableitung und manuelle Trackänderungen sind getrennte Abläufe. Der Geräteupload speichert unveränderliche Rohpositionen und legt nur für brauchbare Positionen automatischen Rechenbedarf an. Lesezugriffe auf Karte, Trackliste und Detailseiten führen keine Berechnung aus.

## Automatische Berechnung

`cron.php` verarbeitet ausschließlich automatische `ingest`- und `repair`-Jobs. Bereits vor der synchronen Umstellung gespeicherte Adjustment-Altjobs werden mit `adjustment_removed` gemeldet und aus weiterer Verarbeitung ausgeschlossen; unpublizierte Stagingdaten werden gelöscht, nicht rekonstruiert. `--max-points=1..5000` begrenzt die fachliche Punktmenge eines Laufs. 500 und 5.000 Punkte verwenden denselben Algorithmus und dieselbe Cursorlogik.

Jeder gestartete automatische Job erhält eine feste `source_position_id`. Später eintreffende Positionen verändern den Snapshot nicht. Die Verarbeitung läuft streng nach `measured_at ASC, id ASC`; der dauerhafte Cursor besteht aus `cursor_measured_at` und `cursor_position_id`. Verspätete ältere Punkte erzeugen einen begrenzten Reparaturbereich und beginnen am letzten passenden veröffentlichten Stillstandscheckpoint oder am Anfang des festen Snapshots.

Die Zustandsmaschine `stopped → possibly_moving → moving → possibly_stopped → stopped`, ihre Abstands-, Lücken-, Bestätigungs- und Stillstandsregeln sowie die Checkpointauswahl sind unabhängig von der Batchgröße. Neue eingehende Positionen lesen ihre Grenzwerte (`stopped_seconds`, `stillness_radius_meters`, `minimum_movement_meters`) pro Gerät aus `device_track_configuration` (Standard: `600 s`, `50 m`, `100 m`) und schreiben den Vorwärtscursor auch bei Parameteränderungen ohne Neuberechnung bestehender Tracks fort; beim Start eines Tracks bleibt der Stillstandsanker samt Zwischenpunkten erhalten. Während eines Rechenschritts sammelt `PdoTrackRepository` Trackmitgliedschaften, Track-Endstände und Stillstandscheckpoints im Speicher. Danach schreibt es:

- Trackmitgliedschaften in Mehrfach-Inserts zu höchstens 500 Zeilen,
- jeden veränderten Track einmal mit endgültigem Ende und der exakten Revisionssteigerung,
- Checkpoints in Mehrfach-Upserts zu höchstens 100 Zeilen,
- Bewegungsereignisse nur an fachlichen Zustandsübergängen,
- Jobcursor und Zustands-JSON einmal pro bestätigtem Schritt.

Damit gibt es keine SQL-Abfrage oder Trackaktualisierung je gewöhnlichem Punkt mehr. Die manuelle Präfixsignatur wird einmal je Gerät geladen und für Checkpoints im Speicher ausgewertet. Zeitlich sortierte, überlappende manuelle Schutzbereiche werden zusammengeführt und mit einem vorwärts laufenden Index geprüft. Während des Pufferwachstums wird die PHP-Speichernutzung regelmäßig gegen die 15-Prozent-Reserve geprüft. Ein Fehler rollt die gesamte laufende Datenbanktransaktion zurück; Cursor und veröffentlichter Stand bleiben unverändert. Beschädigte oder unvollständige Zustände werden mit Grund terminal gemeldet, ihre jobgebundenen Ableitungen ausgeschlossen und nicht rekonstruiert.

`tracking_device_progress` hält den vollständigen Bewegungszustand, Rohpunktcursor, Bestätigungspunkte, Bewegungs-/Stillstandsanker, offene Track-/Start-Ereignis-ID, Distanz, Mitgliedsreihenfolge, Revision und Konfiguration. Ein offener Track wächst mit derselben öffentlichen ID. Ein bestätigter Stillstand beendet ihn; spätere Bewegung beginnt einen neuen Track. `provisional` allein beweist deshalb nicht, dass ein Track noch offen ist.

Verdeckte automatische Neubauten verwenden `build_job_id`. Erst die dauerhafte Publikationsphase schaltet die neue Generation sichtbar, setzt ersetzte automatische Tracks auf `superseded` und entfernt alte automatische Ereignisse und Checkpoints. Der bisher veröffentlichte Stand bleibt bis zum Gate sichtbar.

## Synchrone manuelle Aktionen

Neue manuelle Änderungen werden vollständig im HTTP-Request bestätigt. Es gibt nur:

- **Trennen**: Der gewählte innere Punkt bleibt im älteren linken Track; der Folgepunkt beginnt den rechten Track.
- **Zusammenführen**: Sichtbare Quellmitglieder werden dedupliziert und nach Messzeit und Positions-ID sortiert.
- **Löschen**: Der Track bleibt samt Mitgliedschaften und Audit erhalten, erhält `status=invalid` und verschwindet aus normalen Listen und Karten.

`confirm`, `change_start` und `change_end` werden abgelehnt. Historische Auditzeilen bleiben lesbar; alte unvollständige Jobs werden ausdrücklich ausgeschlossen.

Trennen und Zusammenführen verwenden serverseitige `INSERT … SELECT`-Anweisungen mit `ROW_NUMBER()` statt einer PHP-/SQL-Schleife je Position. Quelle, Ziel, Revisionen, Berechtigung, Audit und Veröffentlichung werden in einer Transaktion bestätigt. Die fertigen öffentlichen Ziel-IDs werden direkt an den Controller zurückgegeben; es gibt keine Adjustment-Warteseite für neue Aktionen.

Der in `tracking_device_progress` als offen referenzierte Track kann weder über die Oberfläche noch über einen direkten Request logisch gelöscht werden. Fehlt eine offene Referenz, gilt der sichtbare Track mit dem jüngsten Endzeitpunkt. Das Backend liefert `last_track_protected`. Wird der offene Track geteilt, übernimmt der rechte Track die offene Fortschrittsreferenz. Wird er zusammengeführt, übernimmt der neue Zieltrack diese Referenz. `tracking_device_progress.state_json`, Mitgliedsreihenfolge und manuelle Signatur werden in derselben Transaktion angepasst.

Ein logisch gelöschter Track ist `manually_edited` und bleibt mit seinen Mitgliedschaften als geschützter Zeitraum erhalten. Eine spätere automatische Reparatur erzeugt daraus keinen Ersatztrack.

## Sperren und Sichtbarkeit

Automatische und manuelle Schreibvorgänge sperren die Gerätezeile in derselben Reihenfolge. Automatische 5.000-Punkte-Schritte halten durch die gebündelten Datenbankzugriffe keine tausenden Einzeloperationen mehr. Manuelle Änderungen sehen entweder den davor bestätigten automatischen Stand oder werden zuerst bestätigt; gemischte Teilstände sind nicht sichtbar.

`GET_LOCK(name, 0)` verhindert parallele automatische Worker für dasselbe Gerät, blockiert andere Geräte aber nicht. `attempt_count` zählt begonnene automatische Daten-, Publikations- und Bereinigungsschritte. Fachlich abgelehnte Altjobs und beschädigte Zustände werden terminal gespeichert; vorübergehende Datenbank-, Sperr- und Verbindungsfehler bleiben wiederholbar.

## Lesen und Darstellung

Die bestehenden paginierten Schnittstellen `listPage()` und `positionsPage()` liefern höchstens 100 Tracks beziehungsweise 500 Trackpositionen. Die neue Tagesoberfläche verwendet die unten beschriebenen Tages- und Ausschnittsabfragen. Eine Funktion zum einzelnen Ein- oder Ausblenden von Punkten gehört nicht mehr zur Trackbearbeitung. Die Auswahl einer echten Position auf der Karte dient ausschließlich dem Trennen.

Nach einer synchron bestätigten Aktion schließt die Tagesoberfläche die Karte und aktualisiert die Liste. Ein Hinweis auf ausstehende Trackableitung bezeichnet nur automatische Rohpositionsarbeit oder vorhandene Adjustment-Altjobs.

## Tagesliste und interaktive Bearbeitung

Die Tracks-Seite und direkte Tracklinks verwenden dieselbe Oberfläche. Die Liste enthält ausschließlich Tracks, deren Startzeit auf den ausgewählten lokalen Kalendertag fällt. Die IANA-Zeitzone kommt aus dem Browser; ungültige Zeitzonen oder Datumswerte werden abgelehnt. Ein über Mitternacht laufender Track erscheint nur unter seinem Starttag. Der Kalender bietet nur belegte Tage und überspringt leere Monate; Tagpfeile überspringen leere Tage. Beim Einstieg wird der neueste vorhandene Tag gewählt. Entfällt ein ausgewählter Tag durch Bearbeitung, wird der vorherige belegte Tag, ersatzweise der nächste gewählt.

Die Liste ist auf höchstens 15 gleichzeitig sichtbare Zeilen begrenzt. Der Browser hält ein Fenster von höchstens 100 Trackeinträgen; Abstandshalter erhalten die Scrollposition für weitere Einträge. Unvollständige Trackzeitbereiche werden aus der Tagesauswahl ausgeschlossen und mit einem sichtbaren Fehlerhinweis gemeldet.

`GET /api/v1/web/devices/{id}/track-day` liefert Tagesauswahl, Nachbartage, Gesamtzahl und ein absteigend nach Startzeit sortiertes Fenster von höchstens 100 Tracks (neuester Track oben, ältester unten). `GET .../track-days` liefert höchstens 31 belegte Tage eines Monats und die benachbarten belegten Monate. Diese Abfragen führen keine Trackberechnung aus.

`POST .../tracks/{track}/map` ist ein authentifizierter, CSRF-geschützter Lesezugriff. Der Request nennt Trackrevision, Kartenausschnitt, Zielmenge, höchstens 5.000 bereits vorhandene Positions-IDs und optional die gewählte Trennposition. Die Zielmenge wird bei jedem beendeten Zoomen, Verschieben oder Größenwechsel erneut aus `Kartenbreite × 2`, mindestens 128, höchstens 5.000, gebildet. Die Zoomstufe ändert diesen Wert nicht. Die Datenquelle umfasst ausschließlich tatsächliche Trackmitgliedschaften innerhalb der bestätigten Start-/Endgrenzen. Ein SQL-Index auf `(track_id, position_order, position_id)` unterstützt die begrenzten Leseseiten und Nachbarabfragen; die Rohpositionen bleiben unverändert.

Das Backend liest Kandidaten für den sichtbaren Ausschnitt einschließlich der Übergänge am Rand in Seiten zu höchstens 512 Zeilen. Die Auswahl reduziert den Verlauf mit der vorhandenen LTTB-Reduktion, erhält Abschnittsgrenzen und die ausgewählte echte Position innerhalb des Gesamtbudgets und liefert höchstens die angeforderte Zielmenge. Getrennte sichtbare Abschnitte werden getrennt gezeichnet. Überschreiten schon die erforderlichen Abschnittsgrenzen das Budget, wird `track_view_too_complex` gemeldet; die Oberfläche fordert weiteres Hineinzoomen an. Fehlende oder beschädigte Mitgliedschaften werden mit `track_incomplete` ausgeschlossen, nicht ergänzt. Mehrere sequenzielle Durchläufe über die Ausschnittskandidaten können nötig sein; die Differenzübertragung spart Netzwerkdaten, nicht diese Auswahlberechnung.

Die Antwort enthält die vollständige gültige ID-Reihenfolge und Abschnittszuordnung, aber Koordinaten/Messzeit nur für noch nicht vorhandene IDs. Der Browser ersetzt seinen Punktbestand nach einer vollständig validierten Antwort, behält keinen dauerhaften Verlauf früherer Ansichten und startet höchstens eine Kartenanfrage gleichzeitig. Bei weiteren Bewegungen ist nur der zuletzt gewünschte Ausschnitt vorgemerkt. Veraltete Antworten werden verworfen; ein unveränderter Ausschnitt mit unveränderter Revision benötigt keine erneute Abfrage.

`POST .../tracks/{track}/edit` verarbeitet `split`, `merge` und `invalidate` synchron über die bestehende Transaktion. Die neue Oberfläche verbindet ausschließlich mit dem unmittelbar vorherigen sichtbaren Track desselben Geräts, auch über Tagesgrenzen. Der Vorgänger und beide Revisionen werden innerhalb der vorhandenen Gerätesperre geprüft. Der vereinigte Track erscheint unter dem früheren Starttag. Der geschützte letzte/offene Track bleibt nicht löschbar. Ein Punktklick zeigt die Messzeit und „Hier teilen“; bei deckungsgleichen Punkten wird die echte Positions-ID über die Messzeit gewählt.

Erst nach erfolgreicher Bearbeitung schließt sich die Karte und die Tagesliste wird aktualisiert. Fehler erhalten die Auswahl. Bei einem Revisionskonflikt werden weitere Aktionen bis zum ausdrücklichen Laden des aktuellen Stands gesperrt; danach muss erneut bestätigt werden. Die automatische Rohdatenableitung bleibt beim Cron.

Die interaktive Oberfläche benötigt JavaScript und meldet dessen Fehlen ausdrücklich. Ihre HTTP-Anfragen haben ein clientseitiges Zeitlimit von 30 Sekunden. Ein Zeitlimit oder Verbindungsabbruch beweist bei einer Bearbeitung nicht, dass die Servertransaktion zurückgerollt wurde; vor einer erneuten Bearbeitung kann der aktuelle Stand geladen werden. Die Revisionsprüfung verhindert das erneute Anwenden auf einen inzwischen veränderten Track. Kartenrequests sind auf 120.000 Byte, Bearbeitungsrequests auf 4.096 Byte begrenzt; größere oder ungültige Eingaben werden abgelehnt.

### Lokale Prüfung vom 14.11.2026

Code und Tests wurden zuerst geschrieben; danach wurden die Prüfungen ausgeführt und die gefundenen Fehler behoben. Die neuen Repository- und API-Tests prüfen Starttage einschließlich Zeitumstellung/Mitternacht, die 100-Einträge-Lesefenster, die 5.000-Punkte-Obergrenze, Differenzantworten, getrennte Ausschnitte, geschützte Tracks, Berechtigungen, CSRF, Revisionskonflikte und synchrones Zusammenführen über Tagesgrenzen. Eine zusätzliche Prüfung deckt einen Verlauf über die geografische Datumsgrenze ab. Die bisherigen synchronen Split-/Merge-/Löschprüfungen sowie die Trennung zwischen Lesezugriffen und Cron bestehen ebenfalls.

Die Browserprüfungen decken die Liste mit höchstens 15 sichtbaren Zeilen, Datumswahl, Verschieben/Zoomen bei gleichbleibender Budgetformel, Delta-Punktbestände, schnelle Folgeaktionen, Fehlererhalt und das Schließen der Karte nach erfolgreicher Bearbeitung ab. Bei identischen Koordinaten und identischen Messzeiten unterscheidet die Auswahl die Punkte zusätzlich durch ihre Positions-ID. Desktop- und Mobilansichten wurden anhand lokaler Screenshots geprüft; die Kartenkacheln sind in diesen Browserfixtures ersetzt.

Auch der vollständige lokale Setup-Flow über HTTP besteht: Einrichtung, Anmeldung, Geräteanlage, Trackauswahl, tatsächliches Teilen, sofortige Listenaktualisierung und Ablehnung einer ungültigen Revision. Der Lauf dauerte rund 1,3 Minuten. Die gezielten Prüfungen umfassen insgesamt 51 PHP-Testfälle und 36 Browser-Testfälle; PHPStan, PHP-Syntax, ESLint und die Formatprüfungen der geänderten Dateien bestehen. Dies ist keine Aussage über einen vollständigen Test aller Projektbestandteile. Testserver, private HTTP-Testkopie und isolierte Testtabellen wurden anschließend entfernt; das Onlinebackend wurde nicht verwendet.

Im isolierten lokalen Datenbanklauf mit 5.005 synthetischen Positionen dauerte die erste Auswahl von 5.000 Punkten rund 88 ms. Ein gezoomter Ausschnitt lieferte 2.502 Punkte in rund 106 ms, davon nur einen vollständigen neuen Punktdatensatz; eine identische Wiederholungsabfrage benötigte rund 105 ms und keine neuen Punktdatensätze. Die Oberfläche vermeidet diese identische Wiederholungsabfrage normalerweise bereits im Browser. Die Zeiten enthalten die Kartenabfrage, nicht Schemaaufbau oder Datenerzeugung, und sind keine Laufzeitzusage für das Onlinehosting.
