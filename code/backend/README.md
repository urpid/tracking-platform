# Backend

`source/` enthält die PHP-Anwendung, `openapi/` die HTTP-Schnittstelle und `tests/` die Tests.
Die Build-, Test- und Cron-Einstiege liegen im Projektstamm unter `tools/backend/`. Für ein neues Vollpaket zuerst die Zielversion in `code/backend/source/backend-release.json` setzen und mit den Änderungen committen. Ein vorhandener Versionsordner bleibt geschützt. Hilfsprogramme liegen unter `tools/`.

Vom Projektstamm aus aufrufen:

```sh
./tools/backend/build-full.sh
./tools/backend/build-update.sh 0.2.0 0.2.1
./tools/backend/update-cron.sh
```

Alle fertigen Pakete liegen ab dem Projektstamm unter `releases/backend/vZIEL/`. Das Vollpaket heißt `backend-vZIEL.zip`. Das Update heißt `backend-vQUELLE-auf-ZIEL-update.zip` und hat eine eigene SHA-256-Datei. Mehrere Ausgangsversionen teilen sich dasselbe Vollpaket. Bereits bestätigte Kanalstände liegen unter `releases/backend/pipeline/`. Die Dateien für GitHub kopierst du manuell.

Für die Entwicklung in `code/backend/` `composer install` und `npm ci` ausführen. Vom Projektstamm aus starten die PHP-Tests mit `./tools/backend/test.sh`. HTTP-Prüfungen und ihre Vorbereitung liegen unter `code/backend/tests/integration/http/`.
Die Paketbauer benötigen zusätzlich Git und die PHP-Erweiterung ZIP.
