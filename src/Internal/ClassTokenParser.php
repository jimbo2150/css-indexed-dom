<?php

declare(strict_types=1);

namespace Jimbo2150\CssIndexedDom\Internal;

/**
 * Splits a DOM `class` attribute value strictly on WHATWG ASCII whitespace.
 *
 * Per HTML/DOM Living Standard ("ordered set parser"), ASCII whitespace consists ONLY of
 * U+0020 (space), U+0009 (tab), U+000A (LF), U+000C (FF), and U+000D (CR).
 * Vertical tab (\v) and NBSP (\u{00A0}) are intentionally treated as token characters.
 *
 * @internal
 */
final class ClassTokenParser
{
    private const string OTHER_ASCII_WHITESPACE = "\t\n\f\r";

    /**
     * @return list<string>
     */
    public static function parse(string $className): array
    {
        if ($className === '') {
            return [];
        }

        // Fast path: most class attributes only use spaces (no \t, \n, \f, \r).
        if (strpbrk($className, self::OTHER_ASCII_WHITESPACE) !== false) {
            $className = strtr($className, self::OTHER_ASCII_WHITESPACE, '    ');
        }

        if (!str_contains($className, ' ')) {
            return [$className];
        }

        $tokens = [];
        foreach (explode(' ', $className) as $part) {
            if ($part !== '') {
                $tokens[] = $part;
            }
        }

        return $tokens;
    }
}
