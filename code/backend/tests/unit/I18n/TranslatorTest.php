<?php

declare(strict_types=1);

namespace TrackingPlatform\Tests\Unit\I18n;

use PHPUnit\Framework\TestCase;
use TrackingPlatform\Activities\ActivityStatus;
use TrackingPlatform\Shared\Config\StaticPhpArrayParser;
use TrackingPlatform\Shared\I18n\Translator;
use TrackingPlatform\Shared\View\View;
use TrackingPlatform\Telemetry\Modules\GnssFixModule;

final class TranslatorTest extends TestCase
{
    public function testCatalogsHaveIdenticalKeysAndPlaceholderOccurrences(): void
    {
        $root = dirname(__DIR__, 3) . '/source/languages/';
        $catalogs = [];
        foreach (['de', 'en'] as $language) {
            // The strict parser also rejects duplicate keys that PHP would overwrite.
            $source = file_get_contents($root . $language . '.php');
            $catalogs[$language] = (new StaticPhpArrayParser())->parse('<?php declare(strict_types=1); return ' . substr($source, strpos($source, 'return [') + 7));
        }
        self::assertSame(array_keys($catalogs['de']), array_keys($catalogs['en']));
        foreach ($catalogs['de'] as $key => $text) {
            self::assertIsString($text, $key);
            self::assertIsString($catalogs['en'][$key], $key);
            self::assertTrue(mb_check_encoding($text, 'UTF-8'), $key);
            self::assertTrue(mb_check_encoding($catalogs['en'][$key], 'UTF-8'), $key);
            preg_match_all('/\{[a-z_]+\}/', $text, $de);
            preg_match_all('/\{[a-z_]+\}/', $catalogs['en'][$key], $en);
            sort($de[0]);
            sort($en[0]);
            self::assertSame($de[0], $en[0], $key);
        }
    }

    public function testTextSelectionAndSinglePassParameterReplacementPreservePlainText(): void
    {
        self::assertSame('Speichern', Translator::translate('common.save', 'de'));
        self::assertSame('Save', Translator::translate('common.save', 'en'));
        self::assertSame('Speichern', Translator::translate('common.save', 'unknown'));
        $reference = '<strong>{reference}</strong>';
        $text = Translator::translate('errors.server_failure', 'en', ['reference' => $reference]);
        self::assertSame('The server could not process the request. Please try again later. Reference: ' . $reference, $text);
        self::assertStringContainsString('&lt;strong&gt;{reference}&lt;/strong&gt;', (new View(''))->escape($text));
        self::assertSame('Hinweis: Dieser Link ist 1 Stunde gültig und kann nur einmal verwendet werden.', Translator::translate('mail.common.validity', 'de', ['duration' => '1 Stunde']));
        self::assertSame('Note: This link is valid for 1 hour and can only be used once.', Translator::translate('mail.common.validity', 'en', ['duration' => '1 hour']));
    }

    public function testViewStatusesAndModulesUseTheSameCatalog(): void
    {
        foreach (['de', 'en', 'unknown'] as $locale) {
            self::assertSame(Translator::translate('common.save', $locale), (new View('', $locale))->text('common.save'));
            self::assertSame($locale === 'en' ? 'Paused' : 'Pausiert', ActivityStatus::label('paused', $locale));
            self::assertSame($locale === 'en' ? 'GNSS fix' : 'GNSS-Fix', (new GnssFixModule())->displayMetadata($locale)['label']);
        }
    }

    public function testMissingKeyIsAnExplicitProgrammingError(): void
    {
        $this->expectException(\RuntimeException::class);
        Translator::translate('missing.translation', 'de');
    }

    public function testBrowserMessagesContainOnlyTheRequiredPublicSubset(): void
    {
        $json = Translator::browserMessages();
        self::assertStringNotContainsString('<', $json);
        $messages = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        self::assertSame(['de', 'en'], array_keys($messages));
        self::assertSame(array_keys($messages['de']), array_keys($messages['en']));
        self::assertArrayNotHasKey('mail.password_reset.intro', $messages['de']);
        foreach (['de', 'en'] as $locale) {
            self::assertSame(Translator::translate('common.yes', $locale), $messages[$locale]['common.yes']);
            self::assertSame(Translator::translate('client.form.network', $locale), $messages[$locale]['client.form.network']);
            foreach (glob(dirname(__DIR__, 3) . '/source/assets/*.js') as $file) {
                preg_match_all('/TrackingI18n\.text\(\s*[\'"]([a-z_][a-z0-9_.]*)[\'"]/', file_get_contents($file), $keys);
                foreach ($keys[1] as $key) {
                    self::assertArrayHasKey($key, $messages[$locale], basename($file) . ': ' . $key);
                }
            }
        }
    }

    public function testEveryLiteralTranslationReferenceHasBothTranslations(): void
    {
        $root = dirname(__DIR__, 3) . '/source';
        $references = 0;
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS)) as $file) {
            if (!$file->isFile() || !in_array($file->getExtension(), ['php', 'js'], true) || str_contains($file->getPathname(), '/vendor/')) {
                continue;
            }
            $source = file_get_contents($file->getPathname());
            preg_match_all('/(?:->text\(|Translator::translate\(|TrackingI18n\.text\()\s*[\'"]([a-z_][a-z0-9_.]*)[\'"]/', $source, $matches);
            foreach ($matches[1] as $key) {
                foreach (['de', 'en'] as $locale) {
                    self::assertNotSame('', Translator::translate($key, $locale), $file->getFilename() . ': ' . $key);
                }
                ++$references;
            }
        }
        self::assertGreaterThan(600, $references);
    }
}
