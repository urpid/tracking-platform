<?php

declare(strict_types=1);

namespace TrackingPlatform\Tests\Unit\Web;

use PHPUnit\Framework\TestCase;
use TrackingPlatform\Shared\View\View;

final class LocalTimeViewTest extends TestCase
{
    public function testSqlAndOffsetDatesDescribeTheSameUtcInstant(): void
    {
        $view = new View(dirname(__DIR__, 3) . '/source/templates');
        $sql = $view->localTime('2026-07-01 16:25:30.123');
        $offset = $view->localTime(new \DateTimeImmutable('2026-07-01T18:25:30.123+02:00'));

        self::assertSame($sql, $offset);
        self::assertStringContainsString('datetime="2026-07-01T16:25:30.123Z"', $sql);
        self::assertStringContainsString('data-local-time="2026-07-01T16:25:30.123Z"', $sql);
        self::assertStringContainsString('2026-07-01 16:25:30.123 UTC</time>', $sql);
    }

    public function testMissingAndMalformedValuesAreEscapedAndNotInvented(): void
    {
        $view = new View(dirname(__DIR__, 3) . '/source/templates');
        self::assertSame('&lt;unknown&gt;', $view->localTime(null, 'second', '<unknown>'));
        self::assertSame('', $view->localTime(''));
        self::assertSame('&lt;script&gt;', $view->localTime('<script>'));
        self::assertSame('2026-02-31T12:00:00Z', $view->localTime('2026-02-31T12:00:00Z'));
    }

    public function testDisplayPrecisionDoesNotChangeTheMachineTimestamp(): void
    {
        $view = new View(dirname(__DIR__, 3) . '/source/templates');
        foreach (['short-minute' => '04.11., 16:25', 'minute' => '2026-11-04 16:25', 'second' => '2026-11-04 16:25:30'] as $precision => $text) {
            $html = $view->localTime('2026-11-04T16:25:30.123Z', $precision);
            self::assertStringContainsString('datetime="2026-11-04T16:25:30.123Z"', $html);
            self::assertStringContainsString('data-time-precision="' . $precision . '"', $html);
            self::assertStringContainsString('>' . $text . ' UTC</time>', $html);
        }
    }
}
