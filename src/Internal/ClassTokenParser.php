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
    private const string ALL_ASCII_WHITESPACE = " \t\n\f\r";

    /**
     * @return list<string>
     */
    public static function parse(string $className): array
    {
        if ($className === '') {
            return [];
        }

        if (strpbrk($className, self::ALL_ASCII_WHITESPACE) === false) {
            return [$className];
        }

        $tokens = [];
        $len = strlen($className);
        $pos = strspn($className, self::ALL_ASCII_WHITESPACE);

        while ($pos < $len) {
            $tokLen = strcspn($className, self::ALL_ASCII_WHITESPACE, $pos);
            $tokens[] = substr($className, $pos, $tokLen);
            $pos += $tokLen;
            if ($pos >= $len) {
                break;
            }
            $pos += strspn($className, self::ALL_ASCII_WHITESPACE, $pos);
        }

        return $tokens;
    }
}
