<?php

declare(strict_types=1);

namespace TrackingPlatform\Tests\Unit\System;

use PHPUnit\Framework\TestCase;
use TrackingPlatform\Shared\View\View;
use TrackingPlatform\System\UpdatePlan;

final class UpdateTemplateTest extends TestCase
{
    private string $templateDirectory;

    protected function setUp(): void
    {
        $this->templateDirectory = dirname(__DIR__, 3) . '/source/templates';
    }

    public function testUploadFormAndRequestedBackupWarningAreRenderedInGerman(): void
    {
        $html = $this->render('de', [
            'version' => '0.1.0',
            'staged' => null,
            'active' => false,
            'phase' => null,
            'error' => null,
        ]);

        self::assertStringContainsString('enctype="multipart/form-data"', $html);
        self::assertStringContainsString('name="package" type="file" accept=".zip,application/zip"', $html);
        self::assertStringContainsString('Betreiber können ein Backend-Update-ZIP hochladen.', $html);
        self::assertStringNotContainsString('Falls beim Update etwas schiefgeht', $html);
        self::assertStringNotContainsString('Datenbankaktualisierung', $html);
    }

    public function testStagedPackageDisplaysExactPredecessorAndBackupWarning(): void
    {
        $html = $this->render('de', [
            'version' => '0.1.0',
            'staged' => [
                'from_version' => '0.1.0',
                'to_version' => '0.1.1',
                'code_files' => 3,
                'sql_files' => 1,
                'package_sha256' => str_repeat('a', 64),
            ],
            'active' => false,
            'phase' => null,
            'error' => null,
        ]);

        self::assertStringContainsString('<code>0.1.0</code>', $html);
        self::assertStringContainsString('<code>0.1.1</code>', $html);
        self::assertStringContainsString('>3</dd>', $html);
        self::assertStringContainsString('>1</dd>', $html);
        self::assertStringContainsString(
            '<strong>Backup empfohlen:</strong> Erstelle vor dem Update über die Verwaltungsoberfläche deines Hosters eine vollständige Sicherung der Datenbank und der Website-Dateien einschließlich Konfiguration.',
            $html,
        );
        self::assertStringContainsString('name="package_sha256"', $html);
        self::assertStringContainsString('name="confirm_update"', $html);
        self::assertStringNotContainsString('name="package" type="file"', $html);
        self::assertStringNotContainsString('Falls beim Update etwas schiefgeht', $html);
    }

    public function testActiveUpdateShowsItsPhaseAndContinueActionInEnglish(): void
    {
        $html = $this->render('en', [
            'version' => '0.1.0',
            'staged' => null,
            'active' => true,
            'phase' => 'migrations',
            'error' => null,
        ]);

        self::assertStringContainsString('Backend update in progress', $html);
        self::assertStringContainsString('Current step: <strong>Run database migrations</strong>', $html);
        self::assertStringContainsString('name="action" value="continue"', $html);
        self::assertStringContainsString('Continue update', $html);
        self::assertStringNotContainsString('name="package" type="file"', $html);
    }

    public function testCompletedPackageShowsOnePlainRowAfterAnInterruption(): void
    {
        $view = new View($this->templateDirectory, 'en');
        $html = $view->render('system/migrations', [
            'plan' => new UpdatePlan([], []), 'package_status' => null, 'csrf' => 'token',
            'notice' => '', 'errors' => [], 'apply_action' => '/update',
            'history' => [[
                'at' => '2026-11-18 12:00:00.123', 'from' => '0.1.7', 'version' => '0.1.8',
                'kind' => 'mixed', 'status' => 'complete', 'code_changes' => null, 'commit' => str_repeat('c', 40),
                'checksum' => str_repeat('a', 64), 'code_files' => 8, 'sql_files' => 5,
                'migration_count' => 2,
                'error_phase' => 'migrations', 'error_code' => 'update_failed', 'error_message' => 'Update failed.',
            ]],
        ]);
        self::assertSame(1, substr_count($html, '<table>'));
        self::assertStringContainsString('<td>0.1.7 → 0.1.8</td>', $html);
        self::assertStringContainsString('2026-11-18T12:00:00.123Z', $html);
        self::assertStringNotContainsString('<details', $html);
        self::assertStringNotContainsString('<summary', $html);
        self::assertSame(6, substr_count($html, '<td>'));
        self::assertStringContainsString('<td>—</td>', $html);
        self::assertStringNotContainsString('0025_second.sql', $html);
        self::assertStringContainsString('>Successful</td>', $html);
    }

    public function testGermanHistoryShowsTheAgreedColumnsAndReleaseRows(): void
    {
        $common = [
            'status' => 'complete', 'commit' => str_repeat('c', 40), 'checksum' => str_repeat('a', 64),
            'code_files' => 8, 'error_phase' => null, 'error_code' => null,
        ];
        $html = (new View($this->templateDirectory, 'de'))->render('system/migrations', [
            'plan' => new UpdatePlan([], []), 'package_status' => null, 'csrf' => 'token',
            'notice' => '', 'errors' => [], 'apply_action' => '/update',
            'history' => [
                $common + ['at' => '2026-11-18 13:32:00.000', 'from' => '0.1.2', 'version' => '0.1.3',
                    'kind' => 'code', 'code_changes' => [1, 0, 9], 'sql_files' => 0, 'migration_count' => 0],
                $common + ['at' => '2026-11-17 08:15:00.000', 'from' => '0.1.1', 'version' => '0.1.2',
                    'kind' => 'mixed', 'code_changes' => [2, 1, 0], 'sql_files' => 3, 'migration_count' => 2],
                ['at' => '2026-11-16 08:00:00.000', 'from' => '0022', 'version' => '0023', 'kind' => 'migration', 'migration_count' => 1, 'status' => 'complete', 'code_changes' => [0, 0, 0]],
                ['at' => '2026-11-01 00:02:00.000', 'from' => null, 'version' => '0001', 'kind' => 'migration', 'migration_count' => 1, 'status' => 'complete', 'code_changes' => [0, 0, 0]],
            ],
        ]);

        self::assertMatchesRegularExpression('~<td>0022 → 0023</td>\s*<td>Nur SQL</td>\s*<td>1</td>\s*<td>0/0/0</td>\s*<td>Erfolgreich</td>~', $html);
        self::assertStringContainsString('<td>0001</td>', $html);
        self::assertStringNotContainsString('<details', $html);
        self::assertSame(24, substr_count($html, '<td>'));
        preg_match_all('~<th>([^<]+)</th>~u', $html, $headers);
        self::assertSame(['Installiert am', 'Von → Auf', 'Inhalt', 'SQL-Migrationen', 'Code-Migrationen (+/−/~)', 'Status'], $headers[1]);
        self::assertSame(4, substr_count($html, 'data-time-precision="short-minute"'));
        self::assertMatchesRegularExpression('~<td>0\.1\.2 → 0\.1\.3</td>\s*<td>Nur Code</td>\s*<td>0</td>\s*<td>1/0/9</td>\s*<td>Erfolgreich</td>~s', $html);
        self::assertMatchesRegularExpression('~<td>0\.1\.1 → 0\.1\.2</td>\s*<td>Code \+ SQL</td>\s*<td>2</td>\s*<td>2/1/0</td>\s*<td>Erfolgreich</td>~s', $html);
    }

    /** @param array{version:string,staged:?array{from_version:string,to_version:string,code_files:int,sql_files:int,package_sha256:string},active:bool,phase:?string,error:?string} $status */
    private function render(string $locale, array $status): string
    {
        $view = new View($this->templateDirectory, $locale);

        return $view->render('system/migrations', [
            'csrf' => 'csrf-token',
            'plan' => new UpdatePlan([], []),
            'package_status' => $status,
            'notice' => '',
            'errors' => [],
            'apply_action' => $view->route($locale === 'en' ? 'en/system/update' : 'de/system/aktualisierung'),
        ]);
    }
}
