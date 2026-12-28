# Shared-Konfiguration, Speicherung und Logging

Dieser Bereich enthält technische Bausteine, die von mehreren Backendmodulen verwendet werden. Die fachlichen Regeln stehen in der Konfigurationsdokumentation (`KONFIGURATION-UND-UMGEBUNGEN.md`); diese Datei beschreibt die konkrete Implementierungsschnittstelle.

## Laufzeitkonfiguration

`RuntimeConfigLoader::load(string $absolutePath, ?string $expectedEnvironment = null): RuntimeConfig` lädt nur `runtime.php` oder `runtime.test.php` über `ProtectedFileStore`. Die Dateiendung und die Umgebung werden gegeneinander geprüft; ungeschützte Klartextdateien werden abgelehnt. `runtime.example.php` ist keine Laufzeitquelle.

Die Datei wird nicht eingebunden. `StaticPhpArrayParser` verarbeitet den Tokenstrom von PHP und akzeptiert ausschließlich:

- den PHP-Öffnungstag;
- `declare(strict_types=1);`;
- ein statisches `return`-Array;
- literale Arrays, Zeichenketten, Ganzzahlen, endliche Gleitkommazahlen, `true`, `false` und `null`;
- Whitespace und Kommentare an den zulässigen Stellen.

Funktionen, Klassen, Variablen, Konstanten, Operatoren, Includes, Ausgaben und nachfolgender Code werden abgelehnt. Dadurch kann eine Konfigurationsdatei beim Validieren keinen Code ausführen. Die anschließende Schema-Validierung lehnt unbekannte Gruppen und Schlüssel ab. Fehlermeldungen enthalten nur technische Fehlercodes, keine Dateipfade, Werte oder Geheimnisse.

`RuntimeConfig` besteht aus unveränderlichen öffentlichen Value Objects:

```php
$config->app->environment;
$config->database->host;
$config->database->tablePrefix;
$config->session->cookieSecure;
$config->security->bcryptPepper;
$config->paths->storage;
$config->logging->minimumLevel;
```

Die erlaubten Gruppen sind `app`, `database`, `session`, `security`, `mail`, `legal`, `paths`, `logging` und `limits`. Es gibt keine Installer-Gruppe und kein Installations-Token. `security.bcrypt_pepper` ist eine vom Setup erzeugte, statische Installationseinstellung: `SecurityConfig::$bcryptPepper` enthält exakt 64 kleingeschriebene Hexzeichen, also die Darstellung von 32 zufälligen Bytes. Der Wert wird nicht vom Benutzer als zusätzliche Setupauthentifizierung eingegeben und niemals in Fehlermeldungen oder Logs ausgegeben. Die Loaderprüfung prüft keine Existenz oder Schreibbarkeit der konfigurierten Zielverzeichnisse; das gehört in das Bootstrap-/Setup-Preflight.

## Geschützte Dateien

`ProtectedFileStore` erhält einen bereits vorhandenen absoluten Root und nimmt nur relative Dateinamen mit der Endung `.php` an. `..`, absolute Pfade, Backslashes, NUL-Zeichen und Symlink-Komponenten werden abgelehnt. `readAbsolute()` ist die begrenzte Adapter-Schnittstelle für bereits innerhalb dieses Roots geprüfte physische Dateien, beispielsweise die von `MigrationCatalog` gelieferten Migrationspfade.

Der feste Dateianfang lautet:

```php
<?php
http_response_code(404);
exit;
__halt_compiler();
```

Es gibt bewusst kein schließendes PHP-Tag. Die ursprünglichen Bytes folgen erst danach und werden durch `__halt_compiler()` vom PHP-Parser abgeschnitten. `read()` entfernt ausschließlich diesen exakten Prefix und liefert die Originalbytes zurück; ein ungeschütztes oder beschädigtes Format wird abgelehnt. `write()` schreibt zuerst eine zufällige `.php`-Temporärdatei mit demselben Prefix, synchronisiert und schließt sie und ersetzt das Ziel anschließend mit `rename()` innerhalb desselben Verzeichnisses. Dadurch gibt es während des Schreibens keine private Zwischenversion ohne PHP-Schutz, auch wenn der Payload selbst PHP-Tags oder unvollständigen PHP-Text enthält.

`append()` serialisiert konkurrierende Schreibvorgänge über eine ebenfalls geschützte `.lock.php`-Datei und verwendet für den eigentlichen Inhalt weiterhin den atomaren Schreibpfad. Diese Klasse ist für private Blobs und Logdaten gedacht. Die Laufzeitkonfiguration bleibt wegen ihres statischen `return`-Formats eine eigene Datei; sie verwendet beim Schreiben und Lesen dieselbe PHP-Schutzhülle, während ihr Payload zusätzlich mit `StaticPhpArrayParser` statisch validiert wird.

## Logging

`FileLogger` implementiert `Logger` mit den Stufen `debug`, `info`, `warning`, `error` und `critical`. Jeder Eintrag wird als eine JSON-Zeile in `application-YYYY-MM-DD.php` geschrieben und enthält UTC-Zeit, Stufe, Bereich, Nachricht sowie Kontext. Die Mindeststufe wird beim Erzeugen des Loggers validiert.

`SensitiveDataRedactor` entfernt sensible Kontextschlüssel sowie Bearer-, Device- und Share-Token aus Nachrichten. Passwort-, Token-, Authorization-, Cookie-, Payload- und Schlüsselwerte gelangen nicht im Klartext in die Logdatei. Direkter PHP-Aufruf der Logdatei beendet sich vor dem Inhalt.

Die Klasse wirft bei einem Schreibfehler eine redigierte `LoggingException`; sie versucht nicht, den eigenen Fehler erneut zu protokollieren.

## Kanonisches JSON

`CanonicalJson::decode(string): mixed` verwendet einen eigenen, kontrollierten Parser. Er liefert JSON-Objekte als `stdClass` und Arrays als Listen. Doppelte Objektschlüssel, ungültiges UTF-8, unpaired Surrogates, nicht endliche Zahlen und Ganzzahlen außerhalb des sicheren JSON-Bereichs `[-9007199254740991, 9007199254740991]` führen zu `CanonicalJsonException` und gehören in der HTTP-Schicht zur `400`-Klasse.

`CanonicalJson::encode(mixed): string` erzeugt RFC-8785-JCS-Bytes. Objektkeys werden nach UTF-16-Codeunits sortiert; Arrayreihenfolge, Unicode und Zahlen werden deterministisch serialisiert. Negative Null wird als `0` ausgegeben. JSON-Ganzzahlen oberhalb der JavaScript-Safe-Integer-Grenze werden vor der Kanonisierung abgelehnt; die Implementierung enthält keine Node- oder sonstige Laufzeitabhängigkeit, Node wird nur für die vorhandenen Differentialtests verwendet.

Der API-Ingest erzeugt `new CanonicalJson(true)`. In diesem Eingangsmodus werden auch mathematisch ganzzahlige Dezimal- und Exponentformen oberhalb dieser Grenze abgelehnt, beispielsweise `9007199254740993.0` und `1e20`. Gewöhnliche RFC-Gleitkommazahlen bleiben zulässig, solange ihr Wert nicht als solche übergroße Ganzzahl vorliegt. Dadurch ist jede akzeptierte Requestzahl auch nach JCS-Kanonisierung erneut im gleichen API-Eingangsvertrag lesbar.

## Datenbank und Migrationen

`PdoConnectionFactory` erzeugt eine PDO-Verbindung mit Exceptions, nativen Prepared Statements und UTC. `TableNameResolver` validiert den konfigurierten Tabellenpräfix und ersetzt ausschließlich `{{table_prefix}}` in kanonischem SQL. `TransactionRunner` kapselt normale Anwendungstransaktionen.

`MigrationCatalog` akzeptiert im auslieferbaren Uploadbaum ausschließlich geschützte physische Dateien nach SemVer-Buildversion mit dem Muster `VERSION.sql.php` (zum Beispiel `0.2.0.sql.php` oder `0.2.1.sql.php`). Ein `MigrationSourceReader` entnimmt daraus den kanonischen logischen Inhalt `VERSION.sql`; die genaue PHP-Blobhülle gehört zum Storage-Vertrag. `SqlScriptParser` zerlegt diesen Inhalt ohne Semikolonfehler in Strings oder Kommentaren. `MigrationRunner` prüft Historie und SHA-256-Prüfsummen, verwendet einen begrenzten MariaDB-Advisory-Lock im Namespace aus Datenbankname und Präfix und ruft vor und nach jeder Migration ein verpflichtendes `SchemaPreflight` auf.

Der aktuelle vollständige Satz liegt unter `source/database/migrations/` und wird gegen die bekannte Versionsmenge geprüft; eine fehlende noch nicht angewandte Datei wird nicht stillschweigend als aktueller Stand akzeptiert. Für Wiederanläufe schreibt der Runner pro SQL-Anweisung in `schema_migration_steps` die Migrations- und Anweisungsprüfsumme sowie `started`/`done`-Checkpoints. Die ausgelieferten DDL-Anweisungen sind für CREATE-, COLUMN-, KEY- und Constraint-Schritte wiederanlauffähig. `MigrationRunnerFactory` verbindet den Satz mit `KnownSchemaExpectationProvider`, `SchemaInspector`, `source/database/known-schema.php` und `known-schema-steps.php`. Die beiden Metadatendateien enthalten abgeleitete End- und Zwischenfingerabdrücke der vollständigen Information-Schema-Struktur; sie sind keine zweite SQL-Definition. Der Vergleich enthält je Spalte auch Zeichensatz und Kollation und je Index Teilspaltenlängen, Sortierrichtungen, Typ und den Status `IGNORED`. Technische Migrationstabellen durchlaufen denselben Strukturvergleich einschließlich Engine und Checkbedingungen. Die Schrittzustände sind an die SQL-Dateiprüfsumme gebunden. Nur zu protokollierten Schritten passende bekannte Zwischenstände werden beim Wiederanlauf akzeptiert.

Die Vorprüfung ermittelt Tabellenoperationen aus den zerlegten SQL-Anweisungen; Textbeispiele in Kommentaren und Strings erzeugen keine Prüfziele. Ausführbare `/*!…*/`-/`/*M!…*/`-Kommentare und `DELIMITER`-Direktiven bleiben außerhalb zitierter Werte abgelehnt. Gewöhnliche Zeilenkommentare dürfen unmittelbar am Dateiende enden.
