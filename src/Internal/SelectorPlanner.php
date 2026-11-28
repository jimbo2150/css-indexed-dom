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

    private const int MAX_IS_WHERE_DEPTH = 8;

    /** @var array<string, true> */
    private const array LEGACY_PSEUDO_ELEMENTS = [
        'before' => true,
        'after' => true,
        'first-line' => true,
        'first-letter' => true,
    ];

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
        if (strlen($selectors) > self::MAX_PLANNABLE_SELECTOR_BYTES || str_starts_with($selectors, "\xEF\xBB\xBF")) {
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

        $canonicalBranches = $selectorList->getSelectors();
        if ($canonicalBranches === [] || count($canonicalBranches) > self::MAX_PLANNABLE_BRANCHES) {
            return SelectorPlan::nativeFallback();
        }

        try {
            $tokenizer = new CSSTokenizer($selectors);
            $tokens = [];
            while (true) {
                $token = $tokenizer->nextToken();
                if ($token->type === CSSTokenType::Eof) {
                    break;
                }
                $tokens[] = $token;
            }
            $preprocessed = $tokenizer->getPreprocessedSource();
        } catch (InvalidArgumentException|CSSParserLimitException) {
            return SelectorPlan::nativeFallback();
        }

        $rawTokenBranches = $this->splitTopLevelComma($tokens);
        if (count($rawTokenBranches) !== count($canonicalBranches)) {
            return SelectorPlan::nativeFallback();
        }

        $isSingleBranch = count($rawTokenBranches) === 1;
        $subjects = [];

        foreach ($rawTokenBranches as $rawBranch) {
            $remainingBudget = self::MAX_PLANNABLE_BRANCHES - count($subjects);
            if ($remainingBudget <= 0) {
                return SelectorPlan::nativeFallback();
            }

            $branchTokens = $this->normalizeTokenRange($rawBranch);
            $branchCount = count($branchTokens);
            if ($branchCount === 0) {
                return SelectorPlan::nativeFallback();
            }

            $matchSelector = $isSingleBranch
                ? $selectors
                : substr(
                    $preprocessed,
                    $branchTokens[0]->start,
                    $branchTokens[$branchCount - 1]->end - $branchTokens[0]->start,
                );

            $branchSubjects = $this->analyzeBranchTokens($branchTokens, $matchSelector, $remainingBudget, 0);
            if ($branchSubjects === null || $branchSubjects === []) {
                return SelectorPlan::nativeFallback();
            }

            foreach ($branchSubjects as $subject) {
                $subjects[] = $subject;
            }
            if (count($subjects) > self::MAX_PLANNABLE_BRANCHES) {
                return SelectorPlan::nativeFallback();
            }
        }

        return SelectorPlan::indexed($subjects);
    }

    /**
     * @param list<CSSToken> $tokens
     * @return ?list<CompoundSubject>
     */
    private function analyzeBranchTokens(array $tokens, string $matchSelector, int $branchBudget, int $depth): ?array
    {
        $tokens = $this->normalizeTokenRange($tokens);
        $count = count($tokens);
        if ($count === 0 || $branchBudget <= 0) {
            return null;
        }

        if ($tokens[0]->type === CSSTokenType::Delim && $this->isExplicitCombinator($tokens[0]->value)) {
            return null;
        }

        $parenDepth = 0;
        $bracketDepth = 0;
        $subjectStart = 0;
        $hasCombinators = false;
        $prevWasExplicitCombinator = false;

        for ($i = 0; $i < $count; $i++) {
            $tok = $tokens[$i];
            $type = $tok->type;

            if ($type === CSSTokenType::Function || $type === CSSTokenType::LeftParenthesis) {
                if ($parenDepth === 0 && $bracketDepth === 0) {
                    $prevWasExplicitCombinator = false;
                }
                $parenDepth++;
                continue;
            }
            if ($type === CSSTokenType::RightParenthesis) {
                $parenDepth = max(0, $parenDepth - 1);
                if ($parenDepth === 0 && $bracketDepth === 0) {
                    $prevWasExplicitCombinator = false;
                }
                continue;
            }
            if ($type === CSSTokenType::LeftSquareBracket) {
                if ($parenDepth === 0 && $bracketDepth === 0) {
                    $prevWasExplicitCombinator = false;
                }
                $bracketDepth++;
                continue;
            }
            if ($type === CSSTokenType::RightSquareBracket) {
                $bracketDepth = max(0, $bracketDepth - 1);
                if ($parenDepth === 0 && $bracketDepth === 0) {
                    $prevWasExplicitCombinator = false;
                }
                continue;
            }

            if ($type === CSSTokenType::Delim) {
                if ($tok->value === '|' && $bracketDepth === 0) {
                    return null;
                }
                if ($tok->value === '&') {
                    return null;
                }
                if ($parenDepth === 0 && $bracketDepth === 0) {
                    if ($this->isExplicitCombinator($tok->value)) {
                        if ($prevWasExplicitCombinator) {
                            return null;
                        }
                        $prevWasExplicitCombinator = true;
                        $hasCombinators = true;
                        $subjectStart = $i + 1;
                        continue;
                    }
                    $prevWasExplicitCombinator = false;
                }
                continue;
            }

            if ($type === CSSTokenType::Colon) {
                $next = $tokens[$i + 1] ?? null;
                if ($next !== null && $next->type === CSSTokenType::Colon) {
                    return null;
                }
                if ($next !== null && $next->type === CSSTokenType::Ident) {
                    $lowerNext = strtolower($next->value);
                    if ($lowerNext === 'scope' || isset(self::LEGACY_PSEUDO_ELEMENTS[$lowerNext])) {
                        return null;
                    }
                }
                if ($parenDepth === 0 && $bracketDepth === 0) {
                    $prevWasExplicitCombinator = false;
                }
                continue;
            }

            if ($type === CSSTokenType::Whitespace && $parenDepth === 0 && $bracketDepth === 0) {
                $hasCombinators = true;
                $subjectStart = $i + 1;
                continue;
            }

            if ($parenDepth === 0 && $bracketDepth === 0) {
                $prevWasExplicitCombinator = false;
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

        /** @var list<list<CompoundSubject>> $expandedGroups */
        $expandedGroups = [];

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
                $bDepth = 1;
                $i++;
                while ($i < $count && $bDepth > 0) {
                    $innerType = $tokens[$i]->type;
                    if ($innerType === CSSTokenType::LeftSquareBracket) {
                        $bDepth++;
                    } elseif ($innerType === CSSTokenType::RightSquareBracket) {
                        $bDepth--;
                    }
                    $i++;
                }
                if ($bDepth !== 0) {
                    return null;
                }
                continue;
            }

            if ($type === CSSTokenType::Colon) {
                $i++;
                if ($i >= $count) {
                    return null;
                }

                $afterColon = $tokens[$i];
                if ($afterColon->type === CSSTokenType::Function) {
                    $fnName = strtolower($afterColon->value);
                    $pDepth = 1;
                    $i++;
                    $innerStart = $i;
                    while ($i < $count && $pDepth > 0) {
                        $innerType = $tokens[$i]->type;
                        if ($innerType === CSSTokenType::Function || $innerType === CSSTokenType::LeftParenthesis) {
                            $pDepth++;
                        } elseif ($innerType === CSSTokenType::RightParenthesis) {
                            $pDepth--;
                        }
                        $i++;
                    }
                    if ($pDepth !== 0) {
                        return null;
                    }

                    if ($fnName === 'is' || $fnName === 'where') {
                        $innerEnd = $i - 1;
                        $innerTokens = $this->normalizeTokenRange(
                            array_slice($tokens, $innerStart, $innerEnd - $innerStart),
                        );
                        if ($innerTokens === []) {
                            return null;
                        }

                        $expanded = $depth < self::MAX_IS_WHERE_DEPTH
                            ? $this->expandIsWhere($innerTokens, $matchSelector, $branchBudget, $depth + 1)
                            : null;
                        if ($expanded !== null && $expanded !== []) {
                            $expandedGroups[] = $expanded;
                        } else {
                            $hasNonSimple = true;
                        }
                    } else {
                        $hasNonSimple = true;
                    }
                    continue;
                }

                if ($afterColon->type === CSSTokenType::Ident) {
                    $hasNonSimple = true;
                    $i++;
                    continue;
                }

                return null;
            }

            return null;
        }

        $classes = array_values(array_unique($classes));
        $ids = array_values(array_unique($ids));

        $acc = [
            new CompoundSubject(
                tag: $tag,
                classes: $classes,
                ids: $ids,
                isPureSimple: !$hasCombinators && !$hasNonSimple,
                matchSelector: $matchSelector,
            ),
        ];

        foreach ($expandedGroups as $group) {
            if (count($acc) * count($group) > $branchBudget) {
                if (!$this->allSubjectsHaveIndexKey($acc)) {
                    return null;
                }
                $acc = $this->downgradeSubjectsToTier2($acc);
                continue;
            }

            $nextAcc = [];
            foreach ($acc as $left) {
                foreach ($group as $right) {
                    $tagConflict = false;
                    if ($left->tag === null) {
                        $mergedTag = $right->tag;
                    } elseif ($right->tag === null || $left->tag === $right->tag) {
                        $mergedTag = $left->tag;
                    } else {
                        // Keep outer tag as a superset bucket and force Tier 2 verification.
                        $mergedTag = $left->tag;
                        $tagConflict = true;
                    }

                    $nextAcc[] = new CompoundSubject(
                        tag: $mergedTag,
                        classes: array_values(array_unique([...$left->classes, ...$right->classes])),
                        ids: array_values(array_unique([...$left->ids, ...$right->ids])),
                        isPureSimple: $left->isPureSimple && $right->isPureSimple && !$tagConflict,
                        matchSelector: $matchSelector,
                    );
                }
            }
            $acc = $nextAcc;
        }

        if (!$this->allSubjectsHaveIndexKey($acc)) {
            return null;
        }

        return $acc;
    }

    /**
     * @param list<CSSToken> $innerTokens
     * @return ?list<CompoundSubject>
     */
    private function expandIsWhere(array $innerTokens, string $matchSelector, int $branchBudget, int $depth): ?array
    {
        $argSlices = $this->splitTopLevelComma($innerTokens);
        if ($argSlices === [] || count($argSlices) > $branchBudget) {
            return null;
        }

        $expanded = [];
        foreach ($argSlices as $argTokens) {
            $remainingBudget = $branchBudget - count($expanded);
            if ($remainingBudget <= 0) {
                return null;
            }

            $argSubjects = $this->analyzeBranchTokens($argTokens, $matchSelector, $remainingBudget, $depth);
            if ($argSubjects === null || $argSubjects === []) {
                return null;
            }

            foreach ($argSubjects as $subject) {
                $expanded[] = $subject;
            }
            if (count($expanded) > $branchBudget) {
                return null;
            }
        }

        return $expanded;
    }

    /**
     * @param list<CSSToken> $tokens
     * @return list<list<CSSToken>>
     */
    private function splitTopLevelComma(array $tokens): array
    {
        $slices = [];
        $current = [];
        $parenDepth = 0;
        $bracketDepth = 0;

        foreach ($tokens as $tok) {
            $type = $tok->type;
            if ($type === CSSTokenType::Function || $type === CSSTokenType::LeftParenthesis) {
                $parenDepth++;
            } elseif ($type === CSSTokenType::RightParenthesis) {
                $parenDepth = max(0, $parenDepth - 1);
            } elseif ($type === CSSTokenType::LeftSquareBracket) {
                $bracketDepth++;
            } elseif ($type === CSSTokenType::RightSquareBracket) {
                $bracketDepth = max(0, $bracketDepth - 1);
            } elseif ($type === CSSTokenType::Comma && $parenDepth === 0 && $bracketDepth === 0) {
                $slices[] = $current;
                $current = [];
                continue;
            }

            $current[] = $tok;
        }

        $slices[] = $current;

        return $slices;
    }

    private function isExplicitCombinator(string $delim): bool
    {
        return $delim === '>' || $delim === '+' || $delim === '~';
    }

    /**
     * @param list<CompoundSubject> $subjects
     */
    private function allSubjectsHaveIndexKey(array $subjects): bool
    {
        foreach ($subjects as $subject) {
            if ($subject->tag === null && $subject->classes === [] && $subject->ids === []) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param list<CompoundSubject> $subjects
     * @return list<CompoundSubject>
     */
    private function downgradeSubjectsToTier2(array $subjects): array
    {
        $out = [];
        foreach ($subjects as $subject) {
            $out[] = $subject->isPureSimple
                ? new CompoundSubject(
                    tag: $subject->tag,
                    classes: $subject->classes,
                    ids: $subject->ids,
                    isPureSimple: false,
                    matchSelector: $subject->matchSelector,
                )
                : $subject;
        }

        return $out;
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
