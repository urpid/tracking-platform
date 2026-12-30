<?php

declare(strict_types=1);

namespace TrackingPlatform\Tests\Unit\Shared\Legal;

use PHPUnit\Framework\TestCase;
use TrackingPlatform\Shared\Legal\LegalDocumentLoader;
use TrackingPlatform\Shared\Storage\ProtectedFileStore;

final class LegalDocumentLoaderTest extends TestCase
{
    private string $serverDirectory;
    private string $configDirectory;

    protected function setUp(): void
    {
        $this->serverDirectory = sys_get_temp_dir() . '/tracking-legal-loader-' . bin2hex(random_bytes(8));
        $this->configDirectory = $this->serverDirectory . '/config';
        mkdir($this->configDirectory, 0700, true);
    }

    protected function tearDown(): void
    {
        if (is_dir($this->serverDirectory)) {
            $files = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($this->serverDirectory, \FilesystemIterator::SKIP_DOTS),
                \RecursiveIteratorIterator::CHILD_FIRST,
            );
            foreach ($files as $file) {
                /** @var \SplFileInfo $file */
                $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname());
            }
            rmdir($this->serverDirectory);
        }
    }

    public function testVersionValidationRejectsTraversalAndInvalidCharacters(): void
    {
        self::assertTrue(LegalDocumentLoader::isValidVersion('v1'));
        self::assertTrue(LegalDocumentLoader::isValidVersion('2026-12-30.1_rc'));
        foreach (['', '.', '..', '../v1', 'v1/v2', 'v1\\v2', 'v 1', 'äöü', str_repeat('a', 65)] as $invalid) {
            self::assertFalse(LegalDocumentLoader::isValidVersion($invalid), 'Expected invalid version: ' . $invalid);
        }
    }

    public function testSeedDefaultsCreatesVersionedTermsAndPrivacyButLeavesImprintEmpty(): void
    {
        LegalDocumentLoader::seedDefaults($this->configDirectory, 'v1', 'v1');

        $store = new ProtectedFileStore($this->configDirectory);
        self::assertTrue($store->exists('legal/terms/v1.de.md.php'));
        self::assertTrue($store->exists('legal/terms/v1.en.md.php'));
        self::assertTrue($store->exists('legal/privacy/v1.de.md.php'));
        self::assertTrue($store->exists('legal/privacy/v1.en.md.php'));
        self::assertFalse(LegalDocumentLoader::hasImprint($this->configDirectory));
        self::assertSame([], LegalDocumentLoader::loadSections($this->serverDirectory, 'de', 'imprint'));
    }

    public function testVersionedDocumentsArchivePreviousVersion(): void
    {
        LegalDocumentLoader::saveDocument($this->configDirectory, 'de', 'terms', "## Alt\n\nText v1", 'v1');
        LegalDocumentLoader::saveDocument($this->configDirectory, 'de', 'terms', "## Neu\n\nText v2", 'v2');

        self::assertSame("## Alt\n\nText v1", LegalDocumentLoader::readEditableMarkdown($this->configDirectory, 'de', 'terms', 'v1'));
        self::assertSame("## Neu\n\nText v2", LegalDocumentLoader::readEditableMarkdown($this->configDirectory, 'de', 'terms', 'v2'));

        $v1Sections = LegalDocumentLoader::loadSections($this->serverDirectory, 'de', 'terms', 'v1');
        $v2Sections = LegalDocumentLoader::loadSections($this->serverDirectory, 'de', 'terms', 'v2');
        self::assertSame('Alt', $v1Sections[0]['text']);
        self::assertSame('Text v1', $v1Sections[1]['text']);
        self::assertSame('Neu', $v2Sections[0]['text']);
        self::assertSame('Text v2', $v2Sections[1]['text']);
    }

    public function testImprintSupportsFallbackLineBreaksAndDeletionWhenCleared(): void
    {
        LegalDocumentLoader::saveDocument($this->configDirectory, 'de', 'imprint', "## Anbieter\n\nMax Beispiel\nMusterweg 2\n12345 Ort\n<script>alert(1)</script>");
        self::assertTrue(LegalDocumentLoader::hasImprint($this->configDirectory));

        $deSections = LegalDocumentLoader::loadSections($this->serverDirectory, 'de', 'imprint');
        self::assertSame('heading', $deSections[0]['kind']);
        self::assertSame('Anbieter', $deSections[0]['text']);
        self::assertSame('paragraph', $deSections[1]['kind']);
        self::assertSame("Max Beispiel\nMusterweg 2\n12345 Ort\n<script>alert(1)</script>", $deSections[1]['text']);

        // EN falls back to DE when EN imprint is not populated.
        $enSections = LegalDocumentLoader::loadSections($this->serverDirectory, 'en', 'imprint');
        self::assertSame($deSections, $enSections);

        // Clearing removes the file and disables hasImprint().
        LegalDocumentLoader::saveDocument($this->configDirectory, 'de', 'imprint', "   \n  ");
        self::assertFalse(LegalDocumentLoader::hasImprint($this->configDirectory));
        self::assertSame([], LegalDocumentLoader::loadSections($this->serverDirectory, 'de', 'imprint'));
    }

    public function testDefaultDocumentsDoNotContainAuthorPersonalDetails(): void
    {
        foreach (['de', 'en'] as $locale) {
            foreach (['terms', 'privacy'] as $kind) {
                $default = LegalDocumentLoader::defaultMarkdown($locale, $kind);
                self::assertNotSame('', $default);
                self::assertStringNotContainsString('Manfred Kremser', $default);
                self::assertStringNotContainsString('app@justweird.one', $default);
            }
        }
    }
}
