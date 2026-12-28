<?php

declare(strict_types=1);

namespace TrackingPlatform\Tests\Integration\Database;

use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use TrackingPlatform\Shared\Database\SqlScriptParser;

final class SqlScriptParserTest extends TestCase
{
    public function testSplitsStatementsWithoutSplittingQuotedSemicolons(): void
    {
        $parser = new SqlScriptParser();

        $statements = $parser->parse(
            "-- leading comment\n"
            . "CREATE TABLE demo (value VARCHAR(20) DEFAULT 'a;b');\n"
            . "/* block; comment */ INSERT INTO demo (value) VALUES ('x'';y');",
        );

        self::assertSame(
            [
                "CREATE TABLE demo (value VARCHAR(20) DEFAULT 'a;b')",
                "INSERT INTO demo (value) VALUES ('x'';y')",
            ],
            $statements,
        );
    }

    public function testIgnoresCommentOnlyStatements(): void
    {
        $parser = new SqlScriptParser();

        self::assertSame([], $parser->parse("# comment\n/* comment; */\n"));
    }

    public function testRejectsUnterminatedStringsAndUnsupportedDirectives(): void
    {
        $parser = new SqlScriptParser();

        $unterminatedStringRejected = false;
        try {
            $parser->parse("CREATE TABLE demo (value VARCHAR(20) DEFAULT 'unterminated);");
        } catch (InvalidArgumentException) {
            $unterminatedStringRejected = true;
        }

        self::assertTrue($unterminatedStringRejected);

        $this->expectException(InvalidArgumentException::class);
        $parser->parse("DELIMITER $$\nCREATE PROCEDURE demo() SELECT 1$$");
    }

    public function testRejectsExecutableCommentsInsteadOfSilentlyDroppingThem(): void
    {
        $this->expectException(InvalidArgumentException::class);
        (new SqlScriptParser())->parse('/*!40101 SET sql_mode = "STRICT_ALL_TABLES" */');
    }

    public function testLineCommentsMayEndAtEndOfFile(): void
    {
        $parser = new SqlScriptParser();
        self::assertSame(['SELECT 1'], $parser->parse('SELECT 1; -- finished'));
        self::assertSame([], $parser->parse('# finished'));
    }

    public function testCommentAndDirectiveMarkersInsideQuotedValuesAreData(): void
    {
        $sql = "SELECT '/*! text */'; SELECT '/*M! text */'; SELECT 'line\nDELIMITER value\nend';";
        self::assertSame(["SELECT '/*! text */'", "SELECT '/*M! text */'", "SELECT 'line\nDELIMITER value\nend'"], (new SqlScriptParser())->parse($sql));
    }

    public function testRejectsMariaDbExecutableCommentsInsteadOfSilentlyDroppingThem(): void
    {
        $this->expectException(InvalidArgumentException::class);
        (new SqlScriptParser())->parse('/*M!100100 SELECT 1 */');
    }
}
