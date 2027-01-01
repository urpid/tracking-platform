# Mobile App

[English](README.md) · **Deutsch**

Kurzanleitung für die **JustWeird Tracking Platform**-App (Android ab 7.0 / API 24; iOS vorbereitet). Das System befindet sich in der Entwicklungsphase und ist auf geringe Hardware-Anforderungen ausgelegt.

## Zwei Möglichkeiten

- **a) Gehostete Plattform:** Direkt `https://tp.justweird.one` nutzen.
- **b) Eigenes Backend (Self-Hosting):** Eigenes Backend auf handelsüblichem Webspace betreiben ([Backend-Anleitung](../backend/README.de.md)).

## Installation & Einrichtung

1. Die signierte Android-APK (`app-android-vVERSION.apk`) aus den Releases installieren. *(Vor dem ersten Wechsel von einer Debug- auf eine Release-Version die alte App einmalig deinstallieren.)*
2. Auf der Startseite eine der beiden Einrichtungsarten wählen:
   - **1-Click-Setup (empfohlen):** Standardmäßig ist `https://tp.justweird.one` vorausgewählt (für ein eigenes Backend über **Server ändern** anpassen und mit **Server laden** übernehmen). E-Mail-Adresse und Passwort eingeben, AGB und Datenschutzerklärung bestätigen und auf **Speichern** tippen — Konto, Gerät und Device-Token (`dvt_...`) werden automatisch angelegt. Bei neuer Registrierung erscheint vor dem Schließen ein Hinweis zur E-Mail-Bestätigung (**Verstanden**); anschließend öffnet die App direkt die **Einstellungen** zur Vergabe der Berechtigungen. Nach dem Öffnen des Bestätigungslinks in der E-Mail ist man im Reiter **Backend** automatisch angemeldet.
   - **Manuelles Setup (*Setup starten*):** Server-URL eintragen, ein Device-Token (`dvt_...`) erzeugen, in die Zwischenablage kopieren und speichern; anschließend auf dem Server manuell registrieren/anmelden, ein Gerät anlegen und das kopierte Device-Token dort eintragen.

## Bedienung & Berechtigungen

- **3 Tabs:**
  - *Backend:* Eingebettete Weboberfläche des konfigurierten Servers.
  - *GPS-Tracker:* Start/Stopp, Live-Status inkl. Signalstärke, Offline-Puffer (bis 60.000 Positionen) und *Jetzt senden*.
  - *Einstellungen:* Server-URL, Sprache (`System` / `English` / `Deutsch`), Erfassungsintervall (Standard: 2 s), Upload-Parameter, Berechtigungen und erneuter Aufruf der Startseite.
- **Hintergrundbetrieb:** Standortberechtigung (**Immer zulassen**), Benachrichtigungen und Ausnahme von der Akku-Optimierung erlauben.
- **Datenschutz:** Standortdaten gehen ausschließlich an das gewählte Backend — keine Werbung, keine Analyse-SDKs.

## Screenshots

| GPS-Tracker | Backend (Track-Ansicht) |
| --- | --- |
| <img src="02-gps-tracker.png" alt="GPS-Tracker-Tab" width="320"> | <img src="03-backend-track.png" alt="Eingebettete Backend-Track-Ansicht" width="320"> |
