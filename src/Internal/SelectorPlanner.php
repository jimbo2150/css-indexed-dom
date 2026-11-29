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
    public const int MAX_EXPANDED_PREDICATES = 512;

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
        /** @var list<string> $nativeSlices */
        $nativeSlices = [];

        foreach ($rawTokenBranches as $rawBranch) {
            $remainingBudget = self::MAX_PLANNABLE_BRANCHES - count($subjects) - count($nativeSlices);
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

            if (($bareInner = $this->extractBareIsWhereInnerTokens($branchTokens)) !== null) {
                $split = $this->trySplitBareIsWhereInner($bareInner, $preprocessed, $matchSelector, $remainingBudget, 0);
                if ($split === null) {
                    return SelectorPlan::nativeFallback();
                }
                foreach ($split[0] as $subject) {
                    $subjects[] = $subject;
                }
                foreach ($split[1] as $slice) {
                    $nativeSlices[] = $slice;
                }
            } elseif (($branchSubjects = $this->analyzeBranchTokens($branchTokens, $matchSelector, $remainingBudget, 0)) !== null && $branchSubjects !== []) {
                foreach ($branchSubjects as $subject) {
                    $subjects[] = $subject;
                }
            } elseif (($nativeSlice = $this->extractSafeNativeSlice($branchTokens, $preprocessed, false)) !== null) {
                $nativeSlices[] = $nativeSlice;
            } else {
                return SelectorPlan::nativeFallback();
            }

            if (count($subjects) + count($nativeSlices) > self::MAX_PLANNABLE_BRANCHES) {
                return SelectorPlan::nativeFallback();
            }
        }

        if ($this->countTotalPredicates($subjects) > self::MAX_EXPANDED_PREDICATES) {
            return SelectorPlan::nativeFallback();
        }

        if ($nativeSlices === []) {
            return SelectorPlan::indexed($subjects);
        }

        if ($subjects === []) {
            return SelectorPlan::nativeFallback();
        }

        return SelectorPlan::hybridNative($subjects, implode(', ', $nativeSlices));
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

        $scan = $this->scanTokensForTier3AndSubjectStart($tokens);
        if ($scan === null) {
            return null;
        }

        $subjectStart = $scan['subjectStart'];
        $hasCombinators = $scan['hasCombinators'];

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

        $classes = $this->uniqueStrings($classes);
        $ids = $this->uniqueStrings($ids);

        $acc = [
            new CompoundSubject(
                tag: $tag,
                classes: $classes,
                ids: $ids,
                isPureSimple: !$hasCombinators && !$hasNonSimple,
                matchSelector: $matchSelector,
            ),
        ];

        if ($this->countTotalPredicates($acc) > self::MAX_EXPANDED_PREDICATES) {
            return null;
        }

        foreach ($expandedGroups as $group) {
            if (count($acc) * count($group) > $branchBudget) {
                if (!$this->allSubjectsHaveIndexKey($acc)) {
                    return null;
                }
                $acc = $this->downgradeSubjectsToTier2($acc);
                continue;
            }

            $nextAcc = [];
            $nextPredicates = 0;
            $exceededPredicates = false;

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

                    $mergedClasses = $this->mergeUniqueStrings($left->classes, $right->classes);
                    $mergedIds = $this->mergeUniqueStrings($left->ids, $right->ids);
                    $nextPredicates += ($mergedTag !== null ? 1 : 0) + count($mergedClasses) + count($mergedIds);
                    if ($nextPredicates > self::MAX_EXPANDED_PREDICATES) {
                        $exceededPredicates = true;
                        break 2;
                    }

                    $nextAcc[] = new CompoundSubject(
                        tag: $mergedTag,
                        classes: $mergedClasses,
                        ids: $mergedIds,
                        isPureSimple: $left->isPureSimple && $right->isPureSimple && !$tagConflict,
                        matchSelector: $matchSelector,
                    );
                }
            }

            if ($exceededPredicates) {
                if (!$this->allSubjectsHaveIndexKey($acc)) {
                    return null;
                }
                $acc = $this->downgradeSubjectsToTier2($acc);
                continue;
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
     * Extracts inner normalized tokens if `$tokens` is a bare `:is(...)` / `:where(...)`
     * (optionally prefixed immediately by `*` with no intervening whitespace).
     *
     * @param list<CSSToken> $tokens
     * @return ?list<CSSToken>
     */
    private function extractBareIsWhereInnerTokens(array $tokens): ?array
    {
        $count = count($tokens);
        $pos = 0;
        if ($count >= 3 && $tokens[0]->type === CSSTokenType::Delim && $tokens[0]->value === '*') {
            $pos = 1;
        }

        if ($pos + 2 >= $count) {
            return null;
        }

        $colon = $tokens[$pos];
        $fn = $tokens[$pos + 1];
        if ($colon->type !== CSSTokenType::Colon || $fn->type !== CSSTokenType::Function) {
            return null;
        }

        $fnName = strtolower($fn->value);
        if ($fnName !== 'is' && $fnName !== 'where') {
            return null;
        }

        $innerStart = $pos + 2;
        $pDepth = 1;
        $i = $innerStart;
        while ($i < $count && $pDepth > 0) {
            $innerType = $tokens[$i]->type;
            if ($innerType === CSSTokenType::Function || $innerType === CSSTokenType::LeftParenthesis) {
                $pDepth++;
            } elseif ($innerType === CSSTokenType::RightParenthesis) {
                $pDepth--;
            }
            $i++;
        }

        if ($pDepth !== 0 || $i !== $count) {
            return null;
        }

        return $this->normalizeTokenRange(
            array_slice($tokens, $innerStart, $count - 1 - $innerStart),
        );
    }

    /**
     * Splits the inner tokens of a bare `:is(...)` / `:where(...)` into indexable
     * `CompoundSubject` branches and safe native selector slices.
     *
     * @param list<CSSToken> $innerTokens
     * @return ?array{0: list<CompoundSubject>, 1: list<string>}
     */
    private function trySplitBareIsWhereInner(
        array $innerTokens,
        string $preprocessed,
        string $matchSelector,
        int $branchBudget,
        int $depth,
    ): ?array {
        if ($depth >= self::MAX_IS_WHERE_DEPTH || $branchBudget <= 0 || $innerTokens === []) {
            return null;
        }

        $argSlices = $this->splitTopLevelComma($innerTokens);
        if ($argSlices === [] || count($argSlices) > $branchBudget) {
            return null;
        }

        $indexed = [];
        $native = [];

        foreach ($argSlices as $rawArgTokens) {
            $argTokens = $this->normalizeTokenRange($rawArgTokens);
            if ($argTokens === []) {
                return null;
            }

            $remaining = $branchBudget - count($indexed) - count($native);
            if ($remaining <= 0) {
                return null;
            }

            $nestedInner = $this->extractBareIsWhereInnerTokens($argTokens);
            if ($nestedInner !== null) {
                $nestedSplit = $this->trySplitBareIsWhereInner($nestedInner, $preprocessed, $matchSelector, $remaining, $depth + 1);
                if ($nestedSplit === null) {
                    return null;
                }
                foreach ($nestedSplit[0] as $subject) {
                    $indexed[] = $subject;
                }
                foreach ($nestedSplit[1] as $slice) {
                    $native[] = $slice;
                }
                continue;
            }

            $argSubjects = $this->analyzeBranchTokens($argTokens, $matchSelector, $remaining, $depth + 1);
            if ($argSubjects !== null && $argSubjects !== []) {
                foreach ($argSubjects as $subject) {
                    $indexed[] = $subject;
                }
                continue;
            }

            $nativeSlice = $this->extractSafeNativeSlice($argTokens, $preprocessed, true);
            if ($nativeSlice === null) {
                return null;
            }
            $native[] = $nativeSlice;
        }

        if ($indexed === [] && $native === []) {
            return null;
        }

        return [$indexed, $native];
    }

    /**
     * Validates and extracts a single native selector slice that does not violate Tier 3 routing rules
     * (no namespaces, `&`, `::`, `:scope`, legacy pseudo-elements, bare `*`, or invalid syntax).
     *
     * @param list<CSSToken> $tokens
     */
    private function extractSafeNativeSlice(array $tokens, string $preprocessed, bool $requireStrictParse): ?string
    {
        $count = count($tokens);
        if ($count === 0) {
            return null;
        }

        if ($count === 1 && $tokens[0]->type === CSSTokenType::Delim && $tokens[0]->value === '*') {
            return null;
        }

        if ($this->scanTokensForTier3AndSubjectStart($tokens) === null) {
            return null;
        }

        $slice = substr(
            $preprocessed,
            $tokens[0]->start,
            $tokens[$count - 1]->end - $tokens[0]->start,
        );

        if (!$requireStrictParse) {
            return $slice;
        }

        try {
            $parsed = CSSSelectorList::parse($slice);
        } catch (InvalidArgumentException|CSSParserLimitException) {
            return null;
        }

        if ($parsed->hasLeadingCombinator() || count($parsed->getSelectors()) !== 1) {
            return null;
        }

        return $slice;
    }

    /**
     * Scans a normalized branch token list for Tier 3 disqualifiers (`|`, `&`, `::`, `:scope`,
     * legacy pseudo-elements, unbalanced delimiters, invalid explicit combinators) and locates
     * the subject compound start index.
     *
     * @param list<CSSToken> $tokens
     * @return ?array{subjectStart: int, hasCombinators: bool}
     */
    private function scanTokensForTier3AndSubjectStart(array $tokens): ?array
    {
        $count = count($tokens);
        if ($count === 0) {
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
                if ($parenDepth === 0) {
                    return null;
                }
                $parenDepth--;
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
                if ($bracketDepth === 0) {
                    return null;
                }
                $bracketDepth--;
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

        if ($parenDepth !== 0 || $bracketDepth !== 0 || $prevWasExplicitCombinator) {
            return null;
        }

        while ($subjectStart < $count && $tokens[$subjectStart]->type === CSSTokenType::Whitespace) {
            $subjectStart++;
        }

        if ($subjectStart >= $count) {
            return null;
        }

        return ['subjectStart' => $subjectStart, 'hasCombinators' => $hasCombinators];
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
    private function countTotalPredicates(array $subjects): int
    {
        $total = 0;
        foreach ($subjects as $subject) {
            $total += ($subject->tag !== null ? 1 : 0) + count($subject->classes) + count($subject->ids);
        }

        return $total;
    }

    /**
     * @param list<string> $items
     * @return list<string>
     */
    private function uniqueStrings(array $items): array
    {
        if (count($items) <= 1) {
            return $items;
        }

        /** @var array<array-key, string> $map */
        $map = [];
        foreach ($items as $item) {
            $map[$item] = $item;
        }

        return array_values($map);
    }

    /**
     * @param list<string> $a
     * @param list<string> $b
     * @return list<string>
     */
    private function mergeUniqueStrings(array $a, array $b): array
    {
        if ($b === []) {
            return $a;
        }
        if ($a === []) {
            return $b;
        }

        /** @var array<array-key, string> $map */
        $map = [];
        foreach ($a as $item) {
            $map[$item] = $item;
        }
        foreach ($b as $item) {
            $map[$item] = $item;
        }

        return array_values($map);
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
