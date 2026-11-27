<?php

declare(strict_types=1);

namespace Jimbo2150\CssIndexedDom\Internal;

use InvalidArgumentException;
use Jimbo2150\PhpCssTypedOm\CSSOM\CSSParserLimitException;
use Jimbo2150\PhpCssTypedOm\Parser\CSSSelectorList;
use Jimbo2150\PhpCssTypedOm\Parser\CSSToken;
use Jimbo2150\PhpCssTypedOm\Parser\CSSTokenizer;
use Jimbo2150\PhpCssTypedOm\Parser\CSSTokenType;

/**
 * Plans CSS selector execution using `jimbo2150/php-css-typed-om` for Selectors Level 4
 * parsing and CSS Syntax Level 3 tokenization.
 *
 * @internal
 */
final class SelectorPlanner
{
    public const int MAX_CACHE_ENTRIES = 256;
    public const int MAX_CACHED_SELECTOR_BYTES = 2048;
    public const int MAX_PLANNABLE_SELECTOR_BYTES = 4096;
    public const int MAX_PLANNABLE_BRANCHES = 64;

    private static ?self $shared = null;

    /** @var array<string, SelectorPlan> */
    private array $cache = [];

    public static function shared(): self
    {
        return self::$shared ??= new self();
    }

    public function plan(string $selectors): SelectorPlan
    {
        if (isset($this->cache[$selectors])) {
            return $this->cache[$selectors];
        }

        $plan = $this->compilePlan($selectors);

        if (strlen($selectors) <= self::MAX_CACHED_SELECTOR_BYTES) {
            if (count($this->cache) >= self::MAX_CACHE_ENTRIES) {
                unset($this->cache[array_key_first($this->cache)]);
            }
            $this->cache[$selectors] = $plan;
        }

        return $plan;
    }

    public function cacheSize(): int
    {
        return count($this->cache);
    }

    private function compilePlan(string $selectors): SelectorPlan
    {
        if (strlen($selectors) > self::MAX_PLANNABLE_SELECTOR_BYTES) {
            return SelectorPlan::nativeFallback();
        }

        try {
            $selectorList = CSSSelectorList::parse($selectors);
        } catch (InvalidArgumentException|CSSParserLimitException) {
            return SelectorPlan::nativeFallback();
        }

        if ($selectorList->hasLeadingCombinator()) {
            return SelectorPlan::nativeFallback();
        }

        $rawBranches = $selectorList->getSelectors();
        if ($rawBranches === [] || count($rawBranches) > self::MAX_PLANNABLE_BRANCHES) {
            return SelectorPlan::nativeFallback();
        }

        $isSingleBranch = count($rawBranches) === 1;
        $subjects = [];

        foreach ($rawBranches as $branch) {
            $matchSelector = $isSingleBranch ? $selectors : $branch;
            $subject = $this->analyzeBranch($branch, $matchSelector);
            if ($subject === null) {
                return SelectorPlan::nativeFallback();
            }
            $subjects[] = $subject;
        }

        return SelectorPlan::indexed($subjects);
    }

    private function analyzeBranch(string $canonicalBranch, string $matchSelector): ?CompoundSubject
    {
        try {
            $tokens = CSSTokenizer::tokenize($canonicalBranch, includeEof: false);
        } catch (InvalidArgumentException|CSSParserLimitException) {
            return null;
        }

        $tokens = $this->normalizeTokenRange($tokens);
        $count = count($tokens);
        if ($count === 0) {
            return null;
        }

        $parenDepth = 0;
        $bracketDepth = 0;
        $subjectStart = 0;
        $hasCombinators = false;

        for ($i = 0; $i < $count; $i++) {
            $tok = $tokens[$i];
            $type = $tok->type;

            if ($type === CSSTokenType::Function || $type === CSSTokenType::LeftParenthesis) {
                $parenDepth++;
                continue;
            }
            if ($type === CSSTokenType::RightParenthesis) {
                $parenDepth = max(0, $parenDepth - 1);
                continue;
            }
            if ($type === CSSTokenType::LeftSquareBracket) {
                $bracketDepth++;
                continue;
            }
            if ($type === CSSTokenType::RightSquareBracket) {
                $bracketDepth = max(0, $bracketDepth - 1);
                continue;
            }

            if ($type === CSSTokenType::Delim) {
                if ($tok->value === '|' && $bracketDepth === 0) {
                    return null;
                }
                if ($tok->value === '&') {
                    return null;
                }
                if (
                    $parenDepth === 0
                    && $bracketDepth === 0
                    && ($tok->value === '>' || $tok->value === '+' || $tok->value === '~')
                ) {
                    $hasCombinators = true;
                    $subjectStart = $i + 1;
                }
                continue;
            }

            if ($type === CSSTokenType::Colon) {
                $next = $tokens[$i + 1] ?? null;
                if ($next !== null && $next->type === CSSTokenType::Colon) {
                    return null;
                }
                if (
                    $next !== null
                    && $next->type === CSSTokenType::Ident
                    && strtolower($next->value) === 'scope'
                ) {
                    return null;
                }
                continue;
            }

            if ($type === CSSTokenType::Whitespace && $parenDepth === 0 && $bracketDepth === 0) {
                $hasCombinators = true;
                $subjectStart = $i + 1;
            }
        }

        while ($subjectStart < $count && $tokens[$subjectStart]->type === CSSTokenType::Whitespace) {
            $subjectStart++;
        }

        if ($subjectStart >= $count) {
            return null;
        }

        $tag = null;
        $classes = [];
        $ids = [];
        $hasNonSimple = false;
        $atStart = true;

        for ($i = $subjectStart; $i < $count;) {
            $tok = $tokens[$i];
            $type = $tok->type;

            if ($atStart) {
                $atStart = false;
                if ($type === CSSTokenType::Ident) {
                    $tag = $tok->value;
                    $i++;
                    continue;
                }
                if ($type === CSSTokenType::Delim && $tok->value === '*') {
                    $i++;
                    continue;
                }
            }

            if ($type === CSSTokenType::Delim && $tok->value === '.') {
                $next = $tokens[$i + 1] ?? null;
                if ($next !== null && $next->type === CSSTokenType::Ident) {
                    $classes[] = $next->value;
                    $i += 2;
                    continue;
                }

                return null;
            }

            if ($type === CSSTokenType::Hash) {
                if ($tok->isHashId()) {
                    $ids[] = $tok->value;
                    $i++;
                    continue;
                }

                return null;
            }

            if ($type === CSSTokenType::LeftSquareBracket) {
                $hasNonSimple = true;
                $depth = 1;
                $i++;
                while ($i < $count && $depth > 0) {
                    $innerType = $tokens[$i]->type;
                    if ($innerType === CSSTokenType::LeftSquareBracket) {
                        $depth++;
                    } elseif ($innerType === CSSTokenType::RightSquareBracket) {
                        $depth--;
                    }
                    $i++;
                }
                continue;
            }

            if ($type === CSSTokenType::Colon) {
                $hasNonSimple = true;
                $i++;
                if ($i < $count) {
                    $afterColon = $tokens[$i];
                    if ($afterColon->type === CSSTokenType::Function) {
                        $depth = 1;
                        $i++;
                        while ($i < $count && $depth > 0) {
                            $innerType = $tokens[$i]->type;
                            if ($innerType === CSSTokenType::Function || $innerType === CSSTokenType::LeftParenthesis) {
                                $depth++;
                            } elseif ($innerType === CSSTokenType::RightParenthesis) {
                                $depth--;
                            }
                            $i++;
                        }
                    } else {
                        $i++;
                    }
                }
                continue;
            }

            return null;
        }

        $classes = array_values(array_unique($classes));
        $ids = array_values(array_unique($ids));

        if ($tag === null && $classes === [] && $ids === []) {
            return null;
        }

        return new CompoundSubject(
            tag: $tag,
            classes: $classes,
            ids: $ids,
            isPureSimple: !$hasCombinators && !$hasNonSimple,
            matchSelector: $matchSelector,
        );
    }

    /**
     * @param list<CSSToken> $tokens
     * @return list<CSSToken>
     */
    private function normalizeTokenRange(array $tokens): array
    {
        $end = count($tokens);
        while ($end > 0 && $tokens[$end - 1]->type === CSSTokenType::Eof) {
            $end--;
        }

        $start = 0;
        while ($start < $end && $tokens[$start]->type === CSSTokenType::Whitespace) {
            $start++;
        }
        while ($end > $start && $tokens[$end - 1]->type === CSSTokenType::Whitespace) {
            $end--;
        }

        if ($start === 0 && $end === count($tokens)) {
            return $tokens;
        }

        return array_slice($tokens, $start, $end - $start);
    }
}
