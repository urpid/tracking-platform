# Positionsvalidierung und JSON-Vertrag

Jeder Positionsupload hat die Form `{"current_position":null,"items":[…]}`.
Beide Felder sind erforderlich. Als Kartenstandort ist statt null ausschließlich ein Objekt mit
`latitude`, `longitude` und `measured_at` (UTC) zulässig. Nur `items` werden als Positionen
gespeichert und quittiert. Konfliktindizes beziehen sich auf diese Liste. Die Gerätesperre und
die bestehende Ingest-Transaktion schützen auch die Aktualisierung des Kartenstandorts.
Die Karte verwendet den jüngsten gültigen GNSS-Messzeitpunkt aus dem Standort und den
archivierten Positionen. Ein neuerer Standort kann schon vor der Aufarbeitung des Rückstaus
sichtbar sein. Ohne Historieneintrag ist seine Positions-ID null.

`CanonicalJson` unter `Shared/Json` liest JSON ohne `json_decode`, damit doppelte Objektschlüssel, ungültiges UTF-8, nicht unterstützte Surrogates, nicht endliche Zahlen und Ganzzahlen außerhalb des sicheren JSON-Bereichs `-9007199254740991` bis `9007199254740991` kontrolliert abgelehnt werden können. Höchstens 512 Objekt-/Arrayebenen einschließlich äußerstem Container sind zulässig; Schlüssel mit führendem U+0000 werden abgelehnt. `encode()` erzeugt RFC-8785-JCS-Bytes: Objektkeys einschließlich numerisch aussehender Schlüssel werden nach UTF-16-Codeunits sortiert, Arrayreihenfolge bleibt erhalten, negative Null wird zu `0` und Zahlen verwenden die JCS-Schwellen für Fest- beziehungsweise Exponentendarstellung.

`PositionValidator::validate(stdClass $item, int $batchIndex = 0, string|Closure|null $requestHash = null)` liefert ein unveränderliches `PositionValidationResult`. Der kanonische Elementpayload und sein binärer SHA-256-Payloadhash werden immer erzeugt. Fachlich fehlerhafte, technisch lesbare Felder werden in `validationCodes` markiert und als Rohpayload weitergegeben; die Methode wirft dafür keine 422-Ausnahme. Syntax-/Transportfehler gehören zum JSON-Decoder und werden als `CanonicalJsonException` an die HTTP-Schicht weitergegeben.

Das aktuelle Capture-Profil verlangt einen kanonischen Zeitstempel und `capture_uptime_ms` als kanonische vorzeichenlose Dezimalzeichenfolge bis `18446744073709551615`. Ohne gültigen Zeitstempel oder Uptime erhält der Datensatz nur eine Fallbackidentität, wird als ungültig markiert und ist keine nutzbare Position. `recording_id` und `sequence` sind im aktuellen Wireprofil nicht erlaubt.

Die Identitätshash-Bytes sind:

```text
tracking-position:v1\0time\0<canonical timestamp>
tracking-position:v1\0timestamp_uptime\0<canonical timestamp>\0<decimal capture uptime milliseconds>
```

Die Geräte-ID wird nicht in diese Bytes aufgenommen, weil die Datenbank den Hash innerhalb des Geräts eindeutig scoped. Defekte Identitätsfelder erhalten `identity_kind = fallback`; dafür wird der binäre SHA-256 der unveränderten JSON-Bytes der `items`-Liste mit einem echten NUL-Trenner und dem dezimalen Batchindex gehasht. Im produktiven Ingest muss der Requesthash übergeben werden; bei fehlender Angabe verwendet der Validator für isolierte Unit-Aufrufe den Elementhash als deterministischen Fallback-Provenienzanker.

## Ingest-Schnittstelle

`IngestService::ingest(string $deviceToken, string $rawBody, ?DateTimeImmutable $receivedAt = null): PositionIngestResult` authentifiziert das `dvt_`-Token, prüft das Rootobjekt und dessen `items`-Liste mit 1 bis 100 Objekten, berechnet den unveränderten Requesthash und delegiert die atomare Speicherung. Syntaktische JSON-Fehler liefern über `IngestException` die Klasse `400`, eine ungültige Requesthülle `422`, unbekannte Tokens `401` mit `Retry-After: 60` und eine gesperrte Eigentümer-Kontoverbindung `403` mit Fehler `account_suspended` und dem injizierten konfigurierten Sperrversuchabstand (Standard `900` Sekunden).

`PdoPositionRepository::authenticate(string $tokenHash): ?DeviceAuthentication` liest nur aktive Tokenreferenzen. `persist(DeviceAuthentication, string $tokenHash, string $requestHash, DateTimeImmutable $receivedAt, list<PositionValidationResult>, ?CurrentPosition): PositionIngestResult` sperrt Eigentümerkonto und Gerät, liest danach die unveränderlichen Positionsidentitäten im Gerätescope, reserviert das positionsbezogene Tokenbucket, speichert normale Datensätze atomar oder auditiert den vollständigen Konfliktbatch. Der Rückgabestatus ist `200`, `409` oder `429`; `PositionIngestResult::payload()` erzeugt für `409` exakt die vereinbarte Konfliktantwort. Der optionale Command-Hook hat die gemeinsame Commands-Schnittstelle `forIngest(int $deviceId, bool $needsTime): ?array`, wird nur im konfliktfreien Normalpfad und innerhalb derselben bereits gesperrten Gerätetransaktion aufgerufen.

Nach einem konfliktfreien Batch mit neuen brauchbaren Positionen wird `devices.last_valid_position_id` innerhalb derselben Gerätesperre aus der global neuesten gültigen Position nach `measured_at`/`id` neu bestimmt. Ein verspäteter Backlogpunkt darf den Pointer deshalb nicht zurücksetzen; seine Rohdaten werden neu gespeichert und die Kontaktzeit wird fortgeschrieben. Verspätet verarbeitete Anfragen setzen `last_contact_at` und die Token-Nutzungszeit nicht zurück. Auch der Nachfüllzeitstand des Tokenbuckets bleibt monoton, damit derselbe Zeitabschnitt nicht mehrfach Budget erzeugt. Reine Wiederholungen, Kontakte ohne brauchbare neue Position und Konflikte ändern den Pointer nicht. Registrierte Leseansichten und anonyme Ein-Gerät-Freigaben vergleichen den neuesten gültigen Historienpunkt zusätzlich mit dem separat gemeldeten Kartenstandort.

`PositionHistoryReducer::reduceStream()` verwendet für Kartenantworten eine deterministische Largest-Triangle-Three-Buckets-Reduktion mit zwei Durchläufen über eine wiederholbare Quelle. Im Speicher bleiben nur Bucketmittelwerte, ausgewählte Punkte und ausdrücklich übergebene Trackgrenzen. Der erste und letzte Rohpunkt sowie solche Trackgrenzen bleiben erhalten; ausgewählte Punkte bleiben in Messzeit-/ID-Reihenfolge und werden nicht künstlich erzeugt. `PdoPositionReadRepository::historyForMap()` zählt den vollständigen Zeitbereich und liest ihn per Keyset-Seiten, ohne eine Gesamtarraykopie anzulegen. Es gibt `sourceCount` sowie `reduced` mit aus. Dadurch wird kein beliebiger erster/letzter Teilbereich als vollständige Kartenhistorie ausgegeben.
`historyForMap()` führt diese drei Lesephasen in einer eigenen MariaDB-Transaktion mit `REPEATABLE READ` aus, sofern der Aufrufer noch keine Transaktion geöffnet hat. Eine vorhandene Aufrufertransaktion wird weder übernommen noch committed. Dadurch bleiben Count, beide Streams und der Reducer-Snapshot konsistent, während globale Ingest-Isolation unverändert bleibt.

Der Map-Read ist auf `maxMapSourcePoints` begrenzt (Default 100000, aus der Runtime-Limitsgruppe). Wird der vollständige Zeitbereich größer, liefert der Endpoint `history_range_too_large` und keine Teilantwort. Die Browseransicht fordert dann eine engere Auswahl an. Die Antwort enthält für den angefragten Zeitraum genau einen `track_start` (frühester überlappender Track-Start) und ein `track_end` (spätestes überlappendes Track-Ende), ohne angrenzende Tracks einzuschließen, die lediglich an der Intervallgrenze anstoßen.

Für den lokalen Kalendertag sendet die Kartenansicht `today=1` und eine IANA-Zeitzone. Das Backend berechnet daraus die UTC-Tagesgrenzen. Bei fehlender oder ungültiger Zone wird UTC verwendet und `timezone_valid=false` zurückgegeben; manuelle `from`-/`to`-Grenzen bleiben unverändert.

Ein zweiter optionaler Hook kann als `Closure(int $deviceId, list<PositionValidationResult>, DateTimeImmutable $receivedAt): void` für neue, nutzbare Positionsdaten injiziert werden. Er läuft ausschließlich innerhalb derselben Rohdaten-Transaktion und legt einen persistenten Neuberechnungsjob an; idempotente Wiederholungen und Konfliktbatches lösen ihn nicht aus. IngestService enthält keinen Nach-Commit-Verarbeitungshook mehr. Upload-, API- und Seitenaufrufe führen keine Trackberechnung aus. Ausschließlich der Cron ruft `PdoTrackRepository::processNextBatch()` auf. `TrackRecomputeProcessResult` meldet `pending`, `published`, `failed` oder `idle`; `pendingForUser()` liest den Warteschlangenstatus für die Oberfläche. Details zur inkrementellen und parallelen Cron-Verarbeitung stehen in der [Track-Dokumentation](../Tracking/README.md#automatische-berechnung).

Während des Aufbaus tragen neue Tracks und Bewegungsereignisse die interne Job-ID und werden von den Read-Models ausgeblendet. Erst nach vollständiger Verarbeitung werden alte automatische Ableitungen atomar ersetzt und der neue Build sichtbar; manuelle Tracks bleiben geschützt. Ein Fehler hinterlässt die Rohposition mit erfolgreichem Ingest-ACK und lässt das bisher sichtbare Read-Model unverändert. Der Job bleibt für einen späteren Retry als `failed` beziehungsweise `pending` erhalten.

Neue Tokenbuckets werden atomar angelegt und dann unter Zeilensperre belastet. Das vermeidet konkurrierende Lückensperren bei den ersten Requests. Die Positionsidentitätslesung benötigt wegen der bereits gehaltenen Gerätesperre keine eigene `FOR UPDATE`-Lückensperre; parallele Erstuploads fremder Geräte blockieren dadurch nicht mehr zyklisch beim Anlegen ihrer ersten Positionszeilen. Der normale Ingest öffnet seine Transaktion nach der Vorvalidierung und liest Positionen erst nach Erwerb der Geräte-/Kontosperre.

Seit Schema 0014 gehören die optionalen Felder `satellites` und `hdop` direkt
zum Positionsdatensatz. Validator, INSERT, private Positions-/Track-/Aktivitäts-
und Kartenlesewege erhalten die Werte derselben Messung; unbekannt bleibt NULL.
Details und Validierungsfehler stehen in
`POSITIONSVALIDIERUNG.md` (Abschnitt Positionswerte).
Die Trackzustandsmaschine verwendet weiterhin ausschließlich ihre bisherigen
Eingaben. Die Datenbankmigration befüllt keine Altdaten nach.
