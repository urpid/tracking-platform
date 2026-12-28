<?php

declare(strict_types=1);

namespace TrackingPlatform\Tests\Integration\Database;

use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use TrackingPlatform\Shared\Database\TableNameResolver;

final class TableNameResolverTest extends TestCase
{
    public function testResolvesValidatedLogicalNamesAndPlaceholders(): void
    {
        $resolver = new TableNameResolver('tp_');

        self::assertSame('tp_users', $resolver->resolve('users'));
        self::assertSame(
            'CREATE TABLE tp_users (id INT)',
            $resolver->replacePlaceholder('CREATE TABLE {{table_prefix}}users (id INT)'),
        );
    }

    public function testRejectsInvalidPrefixAndLogicalName(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new TableNameResolver('TP_');
    }

    public function testRejectsUnresolvedPlaceholders(): void
    {
        $resolver = new TableNameResolver('tp_');

        $this->expectException(InvalidArgumentException::class);
        $resolver->replacePlaceholder('SELECT * FROM {{other}}users');
    }
}
