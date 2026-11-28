<?php

declare(strict_types=1);

namespace Jimbo2150\CssIndexedDom\Tests\Unit;

use Jimbo2150\CssIndexedDom\Internal\ClassTokenParser;
use PHPUnit\Framework\TestCase;

final class ClassTokenParserTest extends TestCase
{
    public function testEmptyAndWhitespaceOnlyStringsReturnEmptyList(): void
    {
        self::assertSame([], ClassTokenParser::parse(''));
        self::assertSame([], ClassTokenParser::parse(' '));
        self::assertSame([], ClassTokenParser::parse(" \t\n\f\r "));
    }

    public function testSplitsOnAllWhatwgAsciiWhitespaceCharacters(): void
    {
        $raw = "  alpha \t beta\ngamma\fdelta\repsilon  ";
        self::assertSame(
            ['alpha', 'beta', 'gamma', 'delta', 'epsilon'],
            ClassTokenParser::parse($raw),
        );
    }

    public function testPreservesVerticalTabAndNonBreakingSpaceAsPartOfTokens(): void
    {
        // WHATWG ordered set parser splits ONLY on ASCII whitespace (U+0020, U+0009, U+000A, U+000C, U+000D).
        // U+000B (\v) and U+00A0 (NBSP) are NOT ASCII whitespace and stay attached to tokens.
        $raw = "a\vb c\u{00A0}d";
        self::assertSame(
            ["a\vb", "c\u{00A0}d"],
            ClassTokenParser::parse($raw),
        );
    }

    public function testSingleAndSpaceSeparatedFastPath(): void
    {
        self::assertSame(['btn'], ClassTokenParser::parse('btn'));
        self::assertSame(['btn', 'btn-primary', 'btn'], ClassTokenParser::parse('btn  btn-primary   btn'));
        self::assertSame(
            ['lead', 'tail'],
            ClassTokenParser::parse(str_repeat(' ', 50_000) . 'lead' . str_repeat("\t\n ", 10_000) . 'tail' . str_repeat(' ', 50_000)),
        );
    }
}
