# Lokal ausgelieferte Bibliotheken

- `esptool-js-0.7.1.js`: lokale Fassung von `bundle.js` aus npm `esptool-js@0.7.1`, Apache-2.0. Für den Doppelklick auf `index.html` ist der Bundle-Inhalt in eine Funktion mit Strict Mode eingeschlossen. Der abschließende ES-Modul-Export ist durch die Rückgabe von `ESPLoader` und `Transport` als `globalThis.TrackingEspTool` ersetzt. SHA-256 des ursprünglichen npm-Bundles: `d6a4b0b7c9b747a7370cfa976164a962f56332d5faa7c3b45cdb95a2a8b1d456`.
- `spark-md5-3.0.2.js`: unveränderte `spark-md5.min.js` aus npm `spark-md5@3.0.2`, WTFPL (siehe Lizenzdatei).
- Das esptool-Bundle enthält seine Abhängigkeiten. Die Lizenztexte von pako (MIT/Zlib) und atob-lite (MIT) liegen bei.
- SHA-256 der ausgelieferten JavaScript-Dateien: `SHA256SUMS`.

Quellen:
https://registry.npmjs.org/esptool-js/-/esptool-js-0.7.1.tgz
https://registry.npmjs.org/spark-md5/-/spark-md5-3.0.2.tgz
https://registry.npmjs.org/pako/-/pako-2.1.0.tgz
https://registry.npmjs.org/atob-lite/-/atob-lite-2.0.0.tgz

Keine CDN-Aufrufe zur Laufzeit. Protokollanpassungen liegen im lokalen Adapter in
`flasher.js`, nicht als verdeckte Änderungen an den Vendor-Dateien.
