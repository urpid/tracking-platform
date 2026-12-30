<?php

declare(strict_types=1);

namespace TrackingPlatform\Shared\Legal;

if (PHP_SAPI !== 'cli') {
    $scriptFilename = $_SERVER['SCRIPT_FILENAME'] ?? null;
    if (is_string($scriptFilename) && realpath($scriptFilename) === realpath(__FILE__)) {
        http_response_code(404);
        exit;
    }
}

use TrackingPlatform\Shared\Storage\ProtectedFileStore;
use TrackingPlatform\Shared\Storage\StorageException;

final class LegalDocumentLoader
{
    public const MAX_DOCUMENT_BYTES = 100000;

    private function __construct() {}

    public static function isValidVersion(string $version): bool
    {
        return $version !== '.'
            && $version !== '..'
            && preg_match('/\A[A-Za-z0-9._-]{1,64}\z/D', $version) === 1;
    }

    public static function defaultMarkdown(string $locale, string $kind): string
    {
        $isEnglish = $locale === 'en';
        if ($kind === 'imprint') {
            return '';
        }
        if ($kind === 'terms') {
            return $isEnglish
                ? <<<'MD'
## 1. Scope

These Terms of Use govern the use of this Tracking Platform server installation and the user accounts provided on it.

## 2. Permitted Use

You may use this platform only with an active account and exclusively for devices and location tracking that you are legally authorized to operate. Tracking other persons secretly or without their valid consent is prohibited.

## 3. Account Security and Abuse

Keep your login credentials and device tokens confidential. The operator may suspend or remove accounts in the event of misuse, unauthorized tracking, security risks, or violations of applicable law.

## 4. Availability and Liability

For free-of-charge operation, no guarantee is given for continuous availability, specific positioning accuracy, uninterrupted recording, or real-time transmission. Mandatory statutory liability rules remain unaffected.

## 5. Termination and Deletion

You may permanently delete your user account at any time via your account settings. The operator reserves the right to modify or discontinue this installation.
MD
                : <<<'MD'
## 1. Geltungsbereich

Diese Nutzungsbedingungen regeln die Nutzung dieser Tracking-Platform-Serverinstallation sowie der darauf bereitgestellten Benutzerkonten.

## 2. Zulässige Nutzung

Du darfst diese Plattform nur mit einem aktiven Benutzerkonto und ausschließlich für Geräte und Standortaufzeichnungen nutzen, zu deren Betrieb du rechtlich befugt bist. Das heimliche Orten anderer Personen ohne deren wirksame Einwilligung ist untersagt.

## 3. Kontosicherheit und Missbrauch

Halte deine Zugangsdaten und Geräte-Tokens vertraulich. Der Betreiber kann Konten bei Missbrauch, unzulässiger Ortung, Sicherheitsrisiken oder Verstößen gegen geltendes Recht sperren oder löschen.

## 4. Verfügbarkeit und Haftung

Bei unentgeltlicher Bereitstellung wird keine Garantie für eine ununterbrochene Verfügbarkeit, eine bestimmte Ortungsgenauigkeit, eine lückenlose Aufzeichnung oder eine Übertragung in Echtzeit übernommen. Zwingende gesetzliche Haftungsregeln bleiben unberührt.

## 5. Beendigung und Löschung

Du kannst dein Benutzerkonto jederzeit in den Kontoeinstellungen dauerhaft löschen. Der Betreiber behält sich vor, diese Installation anzupassen oder einzustellen.
MD;
        }

        return $isEnglish
            ? <<<'MD'
## 1. Data Controller

The operator of this server installation is responsible for data processing within this platform. Contact details are published in the imprint (where provided) or supplied directly by the operator.

## 2. Processed Data

To provide the tracking functionality, this platform processes account data (email address, password hash, language preference, legal consents), device and configuration data (device names, operation modes, hashed device tokens), location and telemetry data (coordinates, timestamps, speed, accuracy, battery and signal values), optional share links, and technically necessary server logs.

## 3. Cookies and Tracking

This platform uses only technically necessary cookies (session cookie, activity cookie, CSRF protection cookie, and language preference cookie). No advertising cookies, marketing profiles, or third-party analytics trackers are used.

## 4. External Map Tiles

When you open map views in the browser, your browser loads map tiles from the configured map tile provider (for example OpenStreetMap). During that request, technically required connection data such as your IP address is transmitted to that provider.

## 5. Retention and Deletion

Account, device, and location data remain stored until you delete them or the configured retention period for deleted tracks and obsolete records expires. You can permanently delete your account, devices, tokens, and active sessions at any time in your account settings.

## 6. Your Rights

Depending on applicable law (in particular GDPR Articles 15 to 21 and 77), you have the right to access, rectify, erase, restrict, or export your personal data, to object to processing, and to lodge a complaint with a competent supervisory authority.
MD
            : <<<'MD'
## 1. Verantwortliche Stelle

Verantwortlich für die Datenverarbeitung innerhalb dieser Plattform ist der jeweilige Betreiber dieser Serverinstallation. Kontaktdaten findest du – sofern hinterlegt – im Impressum oder erhältst sie direkt beim Betreiber.

## 2. Verarbeitete Daten

Zur Bereitstellung der Tracking-Funktionen verarbeitet diese Plattform Kontodaten (E-Mail-Adresse, Passwort-Hash, Spracheinstellung, erteilte Einwilligungen), Geräte- und Konfigurationsdaten (Gerätenamen, Betriebsmodi, gehashte Geräte-Tokens), Standort- und Telemetriedaten (Koordinaten, Zeitstempel, Geschwindigkeit, Genauigkeit, Akku- und Signalwerte), optional angelegte Freigabelinks sowie technisch notwendige Server-Logs.

## 3. Cookies und Tracking

Diese Plattform setzt ausschließlich technisch notwendige Cookies ein (Sitzungs-Cookie, Aktivitäts-Cookie, CSRF-Schutz-Cookie und Sprach-Cookie). Es werden keine Werbe-Cookies, Marketingprofile oder Analyse-Tracker von Drittanbietern eingesetzt.

## 4. Externe Kartenkacheln

Beim Öffnen von Kartenansichten lädt dein Browser Kartenkacheln vom eingebundenen Kartenanbieter (z. B. OpenStreetMap). Dabei werden technisch erforderliche Verbindungsdaten wie deine IP-Adresse an diesen Anbieter übermittelt.

## 5. Speicherdauer und Löschung

Konto-, Geräte- und Standortdaten bleiben gespeichert, bis du sie löschst oder die konfigurierte Aufbewahrungsfrist für gelöschte Tracks und Altlasten abläuft. Du kannst dein Konto samt zugehörigen Geräten, Tokens und Sitzungen jederzeit in den Kontoeinstellungen dauerhaft löschen.

## 6. Deine Rechte

Nach geltendem Datenschutzrecht (insbesondere Art. 15 bis 21 sowie Art. 77 DSGVO) hast du das Recht auf Auskunft, Berichtigung, Löschung, Einschränkung der Verarbeitung, Datenübertragbarkeit, Widerspruch sowie auf Beschwerde bei einer zuständigen Datenschutz-Aufsichtsbehörde.
MD;
    }

    public static function normalizeMarkdown(string $markdown): string
    {
        $normalized = str_replace(["\r\n", "\r"], "\n", $markdown);

        return trim($normalized);
    }

    public static function relativePath(string $locale, string $kind, string $version = ''): string
    {
        $lang = $locale === 'en' ? 'en' : 'de';
        if ($kind === 'imprint') {
            return 'legal/imprint.' . $lang . '.md.php';
        }
        if ($kind !== 'terms' && $kind !== 'privacy') {
            throw new \InvalidArgumentException('Unsupported legal document kind.');
        }
        if (!self::isValidVersion($version)) {
            throw new \InvalidArgumentException('Invalid legal document version.');
        }

        return 'legal/' . $kind . '/' . $version . '.' . $lang . '.md.php';
    }

    public static function readEditableMarkdown(string $configDirectory, string $locale, string $kind, string $version = ''): string
    {
        $stored = self::readStoredMarkdown($configDirectory, $locale, $kind, $version);
        if ($stored !== null) {
            return $stored;
        }

        return self::defaultMarkdown($locale, $kind);
    }

    public static function hasImprint(string $configDirectory): bool
    {
        foreach (['de', 'en'] as $locale) {
            $stored = self::readStoredMarkdown($configDirectory, $locale, 'imprint');
            if ($stored !== null && $stored !== '') {
                return true;
            }
        }

        return false;
    }

    public static function saveDocument(string $configDirectory, string $locale, string $kind, string $markdown, string $version = ''): void
    {
        $relative = self::relativePath($locale, $kind, $version);
        $normalized = self::normalizeMarkdown($markdown);
        $store = new ProtectedFileStore($configDirectory);
        if ($kind === 'imprint' && $normalized === '') {
            try {
                if ($store->exists($relative)) {
                    $store->delete($relative);
                }
            } catch (StorageException) {
                // Nothing to delete when the legal directory does not exist yet.
            }

            return;
        }
        $store->write($relative, $normalized);
        $target = rtrim($configDirectory, '/') . '/' . $relative;
        if (is_file($target)) {
            @chmod($target, 0600);
        }
    }

    public static function seedDefaults(string $configDirectory, string $termsVersion, string $privacyVersion): void
    {
        foreach (['terms' => $termsVersion, 'privacy' => $privacyVersion] as $kind => $version) {
            if (!self::isValidVersion($version)) {
                continue;
            }
            foreach (['de', 'en'] as $locale) {
                if (self::readStoredMarkdown($configDirectory, $locale, $kind, $version) === null) {
                    self::saveDocument($configDirectory, $locale, $kind, self::defaultMarkdown($locale, $kind), $version);
                }
            }
        }
    }

    /** @return list<array{kind: 'heading'|'paragraph', text: string}> */
    public static function loadSections(string $serverDirectory, string $locale, string $kind, string $version = ''): array
    {
        $configDirectory = $serverDirectory . '/config';
        if ($kind === 'imprint') {
            $primary = self::readStoredMarkdown($configDirectory, $locale, 'imprint');
            if ($primary !== null && $primary !== '') {
                return self::parseMarkdown($primary);
            }
            $fallbackLocale = $locale === 'en' ? 'de' : 'en';
            $fallback = self::readStoredMarkdown($configDirectory, $fallbackLocale, 'imprint');
            if ($fallback !== null && $fallback !== '') {
                return self::parseMarkdown($fallback);
            }

            return [];
        }

        if ($kind !== 'terms' && $kind !== 'privacy') {
            return [];
        }

        if ($version !== '' && self::isValidVersion($version)) {
            $stored = self::readStoredMarkdown($configDirectory, $locale, $kind, $version);
            if ($stored !== null && $stored !== '') {
                return self::parseMarkdown($stored);
            }
        }

        $isTerms = $kind === 'terms';
        $filename = ($isTerms ? 'AGB.' : 'Datenschutz.') . ($locale === 'en' ? 'en' : 'de') . '.md';
        $legacyPath = $serverDirectory . '/assets/licenses/1.0/' . $filename;
        $legacySections = is_file($legacyPath) && !is_link($legacyPath)
            ? self::parseMarkdown((string) file_get_contents($legacyPath))
            : [];
        if ($legacySections !== []) {
            return $legacySections;
        }

        return self::parseMarkdown(self::defaultMarkdown($locale, $kind));
    }

    private static function readStoredMarkdown(string $configDirectory, string $locale, string $kind, string $version = ''): ?string
    {
        if (!is_dir($configDirectory) || is_link($configDirectory)) {
            return null;
        }
        if ($kind !== 'imprint' && ($version === '' || !self::isValidVersion($version))) {
            return null;
        }
        $relative = self::relativePath($locale, $kind, $version);
        try {
            $store = new ProtectedFileStore($configDirectory);
            if (!$store->exists($relative)) {
                return null;
            }

            return self::normalizeMarkdown($store->read($relative));
        } catch (StorageException) {
            return null;
        }
    }

    /** @return list<array{kind: 'heading'|'paragraph', text: string}> */
    private static function parseMarkdown(string $markdown): array
    {
        $normalized = self::normalizeMarkdown($markdown);
        if ($normalized === '') {
            return [];
        }
        $blocks = preg_split('/\n{2,}/', $normalized) ?: [];
        $sections = [];
        foreach ($blocks as $index => $block) {
            $rawLines = explode("\n", trim($block));
            $lines = [];
            foreach ($rawLines as $rawLine) {
                $trimmedLine = trim($rawLine);
                if ($trimmedLine !== '') {
                    $lines[] = $trimmedLine;
                }
            }
            if ($lines === []) {
                continue;
            }
            $joinedSingleLine = implode(' ', $lines);
            if (preg_match('/^\[[^\]]+\]\([^)]+\.md\)$/', $joinedSingleLine) === 1) {
                continue;
            }
            if ($index === 0 && count($lines) === 1 && str_starts_with($lines[0], '# ')) {
                continue;
            }
            if (count($lines) === 1 && str_starts_with($lines[0], '#')) {
                $headingText = preg_replace('/\[([^\]]+)\]\([^)]+\)/', '$1', $lines[0]) ?? $lines[0];
                $headingText = str_replace('**', '', $headingText);
                $sections[] = ['kind' => 'heading', 'text' => ltrim($headingText, "# \t")];
                continue;
            }
            $formattedLines = [];
            foreach ($lines as $line) {
                $text = preg_replace('/\[([^\]]+)\]\([^)]+\)/', '$1', $line) ?? $line;
                $text = str_replace('**', '', $text);
                $formattedLines[] = $text;
            }
            $sections[] = ['kind' => 'paragraph', 'text' => implode("\n", $formattedLines)];
        }

        return $sections;
    }
}
