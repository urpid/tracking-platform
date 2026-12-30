<?php

declare(strict_types=1);

namespace TrackingPlatform\Tests\Unit\Web;

use PHPUnit\Framework\TestCase;
use TrackingPlatform\Shared\View\View;
use TrackingPlatform\Web\BrowserErrorCatalog;

final class BrowserErrorCatalogTest extends TestCase
{
    public function testKnownDomainReasonsHaveSpecificGermanAndEnglishMessages(): void
    {
        $de = new View(dirname(__DIR__, 3) . '/source/templates', 'de');
        $en = new View(dirname(__DIR__, 3) . '/source/templates', 'en');

        self::assertStringContainsString('Zeitraum', BrowserErrorCatalog::message($de, 'time_range'));
        self::assertStringContainsString('time range', BrowserErrorCatalog::message($en, 'time_range'));
        self::assertStringContainsString('Prüfsumme', BrowserErrorCatalog::message($de, 'hash_mismatch'));
        self::assertStringContainsString('checksum', BrowserErrorCatalog::message($en, 'hash_mismatch'));
        self::assertStringContainsString('Firmwareversion bereits vorhanden', BrowserErrorCatalog::message($de, 'release_duplicate'));
        self::assertStringContainsString('firmware version already exists', BrowserErrorCatalog::message($en, 'release_duplicate'));

        self::assertStringContainsString('inzwischen geändert', BrowserErrorCatalog::message($de, 'revision_conflict'));
        self::assertStringContainsString('changed meanwhile', BrowserErrorCatalog::message($en, 'revision_conflict'));
        self::assertStringContainsString('letzte Track', BrowserErrorCatalog::message($de, 'last_track_protected'));
        self::assertStringContainsString('last track', BrowserErrorCatalog::message($en, 'last_track_protected'));
        self::assertStringContainsString('nicht mehr unterstützt', BrowserErrorCatalog::message($de, 'adjustment_removed_visible'));
        self::assertStringContainsString('Trackdaten', BrowserErrorCatalog::message($de, 'adjustment_state'));
        self::assertStringContainsString('Datenbankzugriff', BrowserErrorCatalog::message($de, 'setup_database_access_denied'));
        self::assertStringContainsString('Database access', BrowserErrorCatalog::message($en, 'setup_database_access_denied'));
        self::assertStringContainsString('Basis-URL', BrowserErrorCatalog::message($de, 'setup_config_base_url'));
        self::assertStringContainsString('base URL', BrowserErrorCatalog::message($en, 'setup_config_base_url'));
        self::assertStringContainsString('8 bis 1024', BrowserErrorCatalog::message($de, 'setup_operator_password'));
        self::assertStringContainsString('8 to 1024', BrowserErrorCatalog::message($en, 'setup_operator_password'));
        self::assertStringContainsString('Betreiberpasswörter stimmen', BrowserErrorCatalog::message($de, 'setup_operator_password_confirmation'));
        self::assertStringContainsString('passwords do not match', BrowserErrorCatalog::message($en, 'setup_operator_password_confirmation'));
        self::assertStringContainsString('GTAP-v1-Header', BrowserErrorCatalog::message($de, 'apn_package_header'));
        self::assertStringContainsString('GTAP v1 header', BrowserErrorCatalog::message($en, 'apn_package_header'));
        self::assertStringContainsString('Logik- und Datenformat', BrowserErrorCatalog::message($de, 'apn_package_incompatible'));
        self::assertStringContainsString('tracker logic and data format', BrowserErrorCatalog::message($en, 'apn_package_incompatible'));
    }

    public function testUnknownReasonDoesNotExposeReasonOrInternalDetails(): void
    {
        $view = new View(dirname(__DIR__, 3) . '/source/templates', 'de');
        $message = BrowserErrorCatalog::message($view, 'SQLSTATE_秘密_password');

        self::assertSame('Die Aktion konnte nicht abgeschlossen werden. Bitte versuche es später erneut.', $message);
        self::assertStringNotContainsString('SQLSTATE', $message);
        self::assertStringNotContainsString('password', $message);
    }

    public function testServerFailureContainsOnlyTheSafeReference(): void
    {
        $de = new View(dirname(__DIR__, 3) . '/source/templates', 'de');
        $en = new View(dirname(__DIR__, 3) . '/source/templates', 'en');

        self::assertSame(
            'Der Server konnte die Anfrage nicht verarbeiten. Bitte versuche es später erneut. Referenz: req_1234',
            BrowserErrorCatalog::serverFailure($de, 'req_1234'),
        );
        self::assertSame(
            'The server could not process the request. Please try again later. Reference: req_1234',
            BrowserErrorCatalog::serverFailure($en, 'req_1234'),
        );
    }

    public function testKnownDatabaseFailureKeepsCategoryAndAddsReference(): void
    {
        $de = new View(dirname(__DIR__, 3) . '/source/templates', 'de');
        $en = new View(dirname(__DIR__, 3) . '/source/templates', 'en');

        self::assertStringContainsString('Zugriff auf die Datenbank wurde verweigert', BrowserErrorCatalog::databaseFailure($de, 'database_access_denied', 'req_db1'));
        self::assertStringContainsString('Referenz: req_db1', BrowserErrorCatalog::databaseFailure($de, 'database_access_denied', 'req_db1'));
        self::assertStringContainsString('database was not found', BrowserErrorCatalog::databaseFailure($en, 'database_missing', 'req_db2'));
        self::assertStringContainsString('Reference: req_db2', BrowserErrorCatalog::databaseFailure($en, 'database_missing', 'req_db2'));
    }

    public function testRuntimeAndReadModelReasonsDoNotBlameTheUserInput(): void
    {
        $view = new View(dirname(__DIR__, 3) . '/source/templates', 'de');
        foreach (['device_field', 'device_type_date', 'sharing_field', 'firmware_date', 'track_field', 'telemetry_field', 'hardware_date', 'activity_field', 'command_date', 'operator_action'] as $reason) {
            $message = BrowserErrorCatalog::message($view, $reason);
            self::assertStringNotContainsString('Eingaben', $message, $reason);
            self::assertStringNotContainsString('ungültig', $message, $reason);
        }
    }
}
