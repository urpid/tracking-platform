<?php

declare(strict_types=1);

namespace TrackingPlatform\Tests\Unit\Http;

use PHPUnit\Framework\TestCase;
use TrackingPlatform\Shared\Http\LocaleNegotiator;
use TrackingPlatform\Shared\Http\Request;

final class LocaleNegotiatorTest extends TestCase
{
    public function testBrowserPreferenceUsesQualityAndRegionalVariants(): void
    {
        $locales = new LocaleNegotiator();
        self::assertSame('en', $locales->choose(new Request('GET', '', ['accept-language' => 'fr, de-DE;q=0.7, en-GB;q=0.9'])));
        self::assertSame('de', $locales->choose(new Request('GET', '', ['accept-language' => 'de-DE, en;q=0.7'])));
        self::assertSame('en', $locales->choose(new Request('GET', '', ['accept-language' => 'fr,es'])));
        self::assertSame('en', $locales->choose(new Request('GET', '')));
        self::assertSame('en', $locales->choose(new Request('GET', '', ['accept-language' => 'fr,es']), 'fr'));
        self::assertSame('de', $locales->choose(new Request('GET', '', ['accept-language' => 'fr,es']), 'de'));
    }

    public function testManualSelectionAndAccountPreferenceOverrideBrowserLanguage(): void
    {
        $locales = new LocaleNegotiator();
        self::assertSame('en', $locales->choose(new Request('GET', '', ['accept-language' => 'de'], cookies: ['tracking_locale' => 'en'])));
        self::assertSame('en', $locales->choose(new Request('GET', '', ['accept-language' => 'de']), 'de', 'en'));
        self::assertSame('de', $locales->choose(new Request('GET', 'de/konto', cookies: ['tracking_locale' => 'en']), 'de', 'en'));
        self::assertSame('en', $locales->choose(new Request('GET', 'installer', query: ['lang' => 'en'])));
    }
}
