<?php

declare(strict_types=1);

namespace Jimbo2150\CssIndexedDom\Tests\Unit;

use Jimbo2150\CssIndexedDom\Internal\SelectorPlanner;
use PHPUnit\Framework\TestCase;

final class SelectorPlannerTest extends TestCase
{
    private SelectorPlanner $planner;

    protected function setUp(): void
    {
        $this->planner = new SelectorPlanner();
    }

    public function testSimpleSelectorsRouteToPureIndexTier1(): void
    {
        $plan = $this->planner->plan('div.card.active#hero');

        self::assertFalse($plan->nativeFallback);
        self::assertCount(1, $plan->branches);
        $branch = $plan->branches[0];
        self::assertTrue($branch->isPureSimple);
        self::assertSame('div', $branch->tag);
        self::assertSame(['card', 'active'], $branch->classes);
        self::assertSame(['hero'], $branch->ids);
    }

    public function testUniversalWithClassRoutesToPureIndexWithoutTag(): void
    {
        $plan = $this->planner->plan('*.btn');

        self::assertFalse($plan->nativeFallback);
        self::assertCount(1, $plan->branches);
        $branch = $plan->branches[0];
        self::assertTrue($branch->isPureSimple);
        self::assertNull($branch->tag);
        self::assertSame(['btn'], $branch->classes);
        self::assertSame([], $branch->ids);
    }

    public function testTailwindAndCssEscapesAreDecodedInSubjectTokens(): void
    {
        $plan = $this->planner->plan('div.bg-red-500\/50.\31 23#\3a id');

        self::assertFalse($plan->nativeFallback);
        self::assertCount(1, $plan->branches);
        $branch = $plan->branches[0];
        self::assertTrue($branch->isPureSimple);
        self::assertSame('div', $branch->tag);
        self::assertSame(['bg-red-500/50', '123'], $branch->classes);
        self::assertSame([':id'], $branch->ids);
    }

    public function testEscapedHexFollowedByTwoSpacesPreservesDescendantCombinator(): void
    {
        $plan = $this->planner->plan('.\61  .b');

        self::assertFalse($plan->nativeFallback);
        self::assertCount(1, $plan->branches);
        $branch = $plan->branches[0];
        self::assertFalse($branch->isPureSimple);
        self::assertSame(['b'], $branch->classes);
    }

    public function testComplexSelectorsRouteToHybridSubjectTier2AndPreserveRawSingleSelector(): void
    {
        $raw = 'main > section.card:has(> img.thumb)[data-state="open"]';
        $plan = $this->planner->plan($raw);

        self::assertFalse($plan->nativeFallback);
        self::assertCount(1, $plan->branches);
        $branch = $plan->branches[0];
        self::assertFalse($branch->isPureSimple);
        self::assertSame('section', $branch->tag);
        self::assertSame(['card'], $branch->classes);
        self::assertSame([], $branch->ids);
        self::assertSame($raw, $branch->matchSelector);
    }

    public function testFunctionalPseudoClassesIsolateCombinatorsAndTokens(): void
    {
        $plan = $this->planner->plan('.item:not(.disabled):has(> .badge):nth-child(2n of .row)');

        self::assertFalse($plan->nativeFallback);
        self::assertCount(1, $plan->branches);
        $branch = $plan->branches[0];
        self::assertFalse($branch->isPureSimple);
        self::assertNull($branch->tag);
        self::assertSame(['item'], $branch->classes);

        $withIs = $this->planner->plan('.item:not(.disabled):is(li, div > span):has(> .badge):nth-child(2n of .row)');
        self::assertFalse($withIs->nativeFallback);
        self::assertCount(2, $withIs->branches);

        self::assertFalse($withIs->branches[0]->isPureSimple);
        self::assertSame('li', $withIs->branches[0]->tag);
        self::assertSame(['item'], $withIs->branches[0]->classes);

        self::assertFalse($withIs->branches[1]->isPureSimple);
        self::assertSame('span', $withIs->branches[1]->tag);
        self::assertSame(['item'], $withIs->branches[1]->classes);
    }

    public function testAttributeSelectorsRemainInTier2WhileNamespaceOrColumnFallbackToTier3(): void
    {
        $attrPrefix = $this->planner->plan('a[href^="https"]');
        self::assertFalse($attrPrefix->nativeFallback);
        self::assertSame('a', $attrPrefix->branches[0]->tag);

        // Pipe inside a quoted attribute value keeps Tier 2 ($bracketDepth > 0).
        $attrLiteralPipe = $this->planner->plan('a[data-x="a|b"]');
        self::assertFalse($attrLiteralPipe->nativeFallback);
        self::assertSame('a', $attrLiteralPipe->branches[0]->tag);

        // Upstream php-css-typed-om v3.0 CSSSelectorList::parseQualifiedName() rejects `lang|=` as an
        // invalid namespace prefix, so hyphen-matched `[attr|="val"]` selectors safely fall back to Tier 3.
        $attrHyphen = $this->planner->plan('a[lang|="en"]');
        self::assertTrue($attrHyphen->nativeFallback);

        $nsType = $this->planner->plan('svg|rect.box');
        self::assertTrue($nsType->nativeFallback);

        $anyNs = $this->planner->plan('*|div');
        self::assertTrue($anyNs->nativeFallback);

        $emptyNs = $this->planner->plan('|div');
        self::assertTrue($emptyNs->nativeFallback);

        $colCombinator = $this->planner->plan('col || td');
        self::assertTrue($colCombinator->nativeFallback);
    }

    public function testScopeNestingAndPseudoElementsFallbackToTier3(): void
    {
        self::assertTrue($this->planner->plan(':scope > .item')->nativeFallback);
        self::assertTrue($this->planner->plan('.item:SCOPE')->nativeFallback);
        self::assertTrue($this->planner->plan('.item:is(:scope > .item)')->nativeFallback);
        self::assertTrue($this->planner->plan('.card:has(:scope)')->nativeFallback);
        self::assertTrue($this->planner->plan('.btn::before')->nativeFallback);
        self::assertTrue($this->planner->plan('.btn:before')->nativeFallback);
        self::assertTrue($this->planner->plan('.btn:AFTER')->nativeFallback);
        self::assertTrue($this->planner->plan('.btn:first-line')->nativeFallback);
        self::assertTrue($this->planner->plan('.btn:first-letter')->nativeFallback);
        self::assertTrue($this->planner->plan(':is(.a, .b::before)')->nativeFallback);
        self::assertTrue($this->planner->plan(':is(.a, .b:before)')->nativeFallback);
        self::assertTrue($this->planner->plan('& .child')->nativeFallback);
        self::assertTrue($this->planner->plan('.card &')->nativeFallback);
    }

    public function testUnindexableSubjectsAndInvalidSelectorsFallbackToTier3(): void
    {
        self::assertTrue($this->planner->plan('*')->nativeFallback);
        self::assertTrue($this->planner->plan('*[data-x]')->nativeFallback);
        self::assertTrue($this->planner->plan(':is(.a, [data-x])')->nativeFallback);
        self::assertTrue($this->planner->plan(':is(*, .a)')->nativeFallback);
        self::assertTrue($this->planner->plan(':is()')->nativeFallback);
        self::assertTrue($this->planner->plan(':where()')->nativeFallback);
        self::assertTrue($this->planner->plan(':is(.a, )')->nativeFallback);
        self::assertTrue($this->planner->plan(':is(.a, .123)')->nativeFallback);
        self::assertTrue($this->planner->plan(':is(.a, :bogus)')->nativeFallback);
        self::assertTrue($this->planner->plan(':is(.a, > .b)')->nativeFallback);
        self::assertTrue($this->planner->plan(':is(.a, div > > .b)')->nativeFallback);
        self::assertTrue($this->planner->plan(':is(.a, .b:[x])')->nativeFallback);
        self::assertTrue($this->planner->plan(':is(.a, .b:.c)')->nativeFallback);
        self::assertTrue($this->planner->plan('[href]')->nativeFallback);
        self::assertTrue($this->planner->plan('.a, *[data-x]')->nativeFallback);

        self::assertTrue($this->planner->plan('')->nativeFallback);
        self::assertTrue($this->planner->plan('   ')->nativeFallback);
        self::assertTrue($this->planner->plan('.123')->nativeFallback);
        self::assertTrue($this->planner->plan('#123')->nativeFallback);
        self::assertTrue($this->planner->plan('div[[[')->nativeFallback);
        self::assertTrue($this->planner->plan(', .a')->nativeFallback);
        self::assertTrue($this->planner->plan('.a,')->nativeFallback);
        self::assertTrue($this->planner->plan('> .a')->nativeFallback);
        self::assertTrue($this->planner->plan("\xEF\xBB\xBF.card")->nativeFallback);
    }

    public function testIsAndWhereExpandSimpleNestedComplexAnchoredAndChainedSelectors(): void
    {
        // Standalone pure-simple Tier 1
        foreach ([':is(.a, .b)', ':where(.a, .b)', ':IS(.a, .b)', ':WHERE(.a, .b)', '*:is(.a, .b)'] as $sel) {
            $plan = $this->planner->plan($sel);
            self::assertFalse($plan->nativeFallback, $sel);
            self::assertCount(2, $plan->branches, $sel);
            self::assertTrue($plan->branches[0]->isPureSimple, $sel);
            self::assertSame(['a'], $plan->branches[0]->classes, $sel);
            self::assertTrue($plan->branches[1]->isPureSimple, $sel);
            self::assertSame(['b'], $plan->branches[1]->classes, $sel);
        }

        // Single-argument :is() stays Tier 1
        $single = $this->planner->plan(':is(.only)');
        self::assertFalse($single->nativeFallback);
        self::assertCount(1, $single->branches);
        self::assertTrue($single->branches[0]->isPureSimple);
        self::assertSame(['only'], $single->branches[0]->classes);

        // Nested :is(:where(...)) expands into 3 Tier 1 branches
        $nested = $this->planner->plan(':is(.a, :where(.b, p))');
        self::assertFalse($nested->nativeFallback);
        self::assertCount(3, $nested->branches);
        self::assertTrue($nested->branches[0]->isPureSimple);
        self::assertSame(['a'], $nested->branches[0]->classes);
        self::assertTrue($nested->branches[1]->isPureSimple);
        self::assertSame(['b'], $nested->branches[1]->classes);
        self::assertTrue($nested->branches[2]->isPureSimple);
        self::assertSame('p', $nested->branches[2]->tag);

        // Complex outer combinator + :is() keeps all branches Tier 2
        $complexOuter = $this->planner->plan('main > :is(.a, .b)');
        self::assertFalse($complexOuter->nativeFallback);
        self::assertCount(2, $complexOuter->branches);
        self::assertFalse($complexOuter->branches[0]->isPureSimple);
        self::assertSame(['a'], $complexOuter->branches[0]->classes);
        self::assertFalse($complexOuter->branches[1]->isPureSimple);
        self::assertSame(['b'], $complexOuter->branches[1]->classes);

        $descendant = $this->planner->plan('article.card :is(h2.title, span.badge)');
        self::assertFalse($descendant->nativeFallback);
        self::assertCount(2, $descendant->branches);
        self::assertFalse($descendant->branches[0]->isPureSimple);
        self::assertSame('h2', $descendant->branches[0]->tag);
        self::assertSame(['title'], $descendant->branches[0]->classes);
        self::assertFalse($descendant->branches[1]->isPureSimple);
        self::assertSame('span', $descendant->branches[1]->tag);
        self::assertSame(['badge'], $descendant->branches[1]->classes);

        // Mixed Tier 2 + Tier 1 inside :is()
        $mixed = $this->planner->plan(':is(main > .a, .b)');
        self::assertFalse($mixed->nativeFallback);
        self::assertCount(2, $mixed->branches);
        self::assertFalse($mixed->branches[0]->isPureSimple);
        self::assertSame(['a'], $mixed->branches[0]->classes);
        self::assertTrue($mixed->branches[1]->isPureSimple);
        self::assertSame(['b'], $mixed->branches[1]->classes);

        // With attributes / pseudos / combinator before another subject
        $withAttr = $this->planner->plan(':is(.a, .b)[data-x]');
        self::assertFalse($withAttr->nativeFallback);
        self::assertCount(2, $withAttr->branches);
        self::assertFalse($withAttr->branches[0]->isPureSimple);
        self::assertFalse($withAttr->branches[1]->isPureSimple);

        $withNot = $this->planner->plan(':is(.a, .b):not(.c)');
        self::assertFalse($withNot->nativeFallback);
        self::assertCount(2, $withNot->branches);
        self::assertFalse($withNot->branches[0]->isPureSimple);
        self::assertFalse($withNot->branches[1]->isPureSimple);

        $nonSubjectIs = $this->planner->plan(':is(.a, .b) > .c');
        self::assertFalse($nonSubjectIs->nativeFallback);
        self::assertCount(1, $nonSubjectIs->branches);
        self::assertFalse($nonSubjectIs->branches[0]->isPureSimple);
        self::assertSame(['c'], $nonSubjectIs->branches[0]->classes);

        // Anchored forms + tag conflicts + graceful Tier 2 retention
        $anchored = $this->planner->plan('div:is(.a, .b)');
        self::assertFalse($anchored->nativeFallback);
        self::assertCount(2, $anchored->branches);
        self::assertTrue($anchored->branches[0]->isPureSimple);
        self::assertSame('div', $anchored->branches[0]->tag);
        self::assertSame(['a'], $anchored->branches[0]->classes);
        self::assertTrue($anchored->branches[1]->isPureSimple);
        self::assertSame('div', $anchored->branches[1]->tag);
        self::assertSame(['b'], $anchored->branches[1]->classes);

        $tagConflict = $this->planner->plan('div:is(div.a, span.b)');
        self::assertFalse($tagConflict->nativeFallback);
        self::assertCount(2, $tagConflict->branches);
        self::assertTrue($tagConflict->branches[0]->isPureSimple);
        self::assertSame('div', $tagConflict->branches[0]->tag);
        self::assertFalse($tagConflict->branches[1]->isPureSimple);
        self::assertSame('div', $tagConflict->branches[1]->tag);
        self::assertSame(['b'], $tagConflict->branches[1]->classes);

        foreach (['div:is(.a, [data-x])', 'div:is(*, .a)', 'div:is(???)'] as $graceful) {
            $plan = $this->planner->plan($graceful);
            self::assertFalse($plan->nativeFallback, $graceful);
            self::assertCount(1, $plan->branches, $graceful);
            self::assertFalse($plan->branches[0]->isPureSimple, $graceful);
            self::assertSame('div', $plan->branches[0]->tag, $graceful);
        }

        // Empty :is() even when anchored falls back to Tier 3 for Lexbor DOMException
        self::assertTrue($this->planner->plan('div:is()')->nativeFallback);

        // Chained Cartesian expansion
        $chained = $this->planner->plan(':is(div, span):where(.a, .b)');
        self::assertFalse($chained->nativeFallback);
        self::assertCount(4, $chained->branches);
        foreach ($chained->branches as $b) {
            self::assertTrue($b->isPureSimple);
        }
        self::assertSame('div', $chained->branches[0]->tag);
        self::assertSame(['a'], $chained->branches[0]->classes);
        self::assertSame('span', $chained->branches[3]->tag);
        self::assertSame(['b'], $chained->branches[3]->classes);

        $mainWhere = $this->planner->plan('main :where(section, article).card.featured');
        self::assertFalse($mainWhere->nativeFallback);
        self::assertCount(2, $mainWhere->branches);
        self::assertFalse($mainWhere->branches[0]->isPureSimple);
        self::assertSame('section', $mainWhere->branches[0]->tag);
        self::assertSame(['card', 'featured'], $mainWhere->branches[0]->classes);
        self::assertSame('article', $mainWhere->branches[1]->tag);
        self::assertSame(['card', 'featured'], $mainWhere->branches[1]->classes);
    }

    public function testRawTokenScanningPreservesHyphenAttrInsideIsAndPreprocessedOffsets(): void
    {
        $withPipe = $this->planner->plan(':is(.a, a[lang|="en"])');
        self::assertFalse($withPipe->nativeFallback);
        self::assertCount(2, $withPipe->branches);
        self::assertTrue($withPipe->branches[0]->isPureSimple);
        self::assertSame(['a'], $withPipe->branches[0]->classes);
        self::assertFalse($withPipe->branches[1]->isPureSimple);
        self::assertSame('a', $withPipe->branches[1]->tag);
        self::assertSame(':is(.a, a[lang|="en"])', $withPipe->branches[1]->matchSelector);

        $singlePipe = $this->planner->plan(':is(a[lang|="en"])');
        self::assertFalse($singlePipe->nativeFallback);
        self::assertCount(1, $singlePipe->branches);
        self::assertFalse($singlePipe->branches[0]->isPureSimple);
        self::assertSame('a', $singlePipe->branches[0]->tag);

        // Multi-line CRLF multi-branch selector slices from preprocessed source without byte drift
        $crlf = "div.a,\r\nmain > :is(.b, .c)";
        $crlfPlan = $this->planner->plan($crlf);
        self::assertFalse($crlfPlan->nativeFallback);
        self::assertCount(3, $crlfPlan->branches);
        self::assertSame('div.a', $crlfPlan->branches[0]->matchSelector);
        self::assertSame('main > :is(.b, .c)', $crlfPlan->branches[1]->matchSelector);
        self::assertSame('main > :is(.b, .c)', $crlfPlan->branches[2]->matchSelector);
    }

    public function testIsWhereDepthAndBranchBudgetCeilings(): void
    {
        // Depth 8 succeeds, depth 9 degrades gracefully (anchored -> Tier 2, unanchored -> Tier 3)
        $depth8 = str_repeat(':is(', 8) . '.deep' . str_repeat(')', 8);
        $depth8Plan = $this->planner->plan($depth8);
        self::assertFalse($depth8Plan->nativeFallback);
        self::assertCount(1, $depth8Plan->branches);
        self::assertTrue($depth8Plan->branches[0]->isPureSimple);
        self::assertSame(['deep'], $depth8Plan->branches[0]->classes);

        $depth9 = str_repeat(':is(', 9) . '.deep' . str_repeat(')', 9);
        self::assertTrue($this->planner->plan($depth9)->nativeFallback);

        $anchoredDepth9 = 'div' . $depth9;
        $anchoredDepth9Plan = $this->planner->plan($anchoredDepth9);
        self::assertFalse($anchoredDepth9Plan->nativeFallback);
        self::assertCount(1, $anchoredDepth9Plan->branches);
        self::assertFalse($anchoredDepth9Plan->branches[0]->isPureSimple);
        self::assertSame('div', $anchoredDepth9Plan->branches[0]->tag);

        // Single :is() > 64 branches: unanchored -> Tier 3, anchored -> Tier 2 on outer subject
        $over64 = ':is(' . implode(', ', array_map(static fn(int $n): string => '.c' . $n, range(1, 65))) . ')';
        self::assertTrue($this->planner->plan($over64)->nativeFallback);

        $anchoredOver64 = 'div' . $over64;
        $anchoredOver64Plan = $this->planner->plan($anchoredOver64);
        self::assertFalse($anchoredOver64Plan->nativeFallback);
        self::assertCount(1, $anchoredOver64Plan->branches);
        self::assertFalse($anchoredOver64Plan->branches[0]->isPureSimple);
        self::assertSame('div', $anchoredOver64Plan->branches[0]->tag);

        // Chained Cartesian product > 64 degrades gracefully to the first group's Tier 2 branches
        $nine = ':is(' . implode(', ', array_map(static fn(int $n): string => '.c' . $n, range(1, 9))) . ')';
        $eight = ':is(' . implode(', ', array_map(static fn(int $n): string => '.d' . $n, range(1, 8))) . ')';
        $cartesianPlan = $this->planner->plan($nine . $eight);
        self::assertFalse($cartesianPlan->nativeFallback);
        self::assertCount(9, $cartesianPlan->branches);
        foreach ($cartesianPlan->branches as $b) {
            self::assertFalse($b->isPureSimple);
        }

        $anchoredOverPlan = $this->planner->plan('div' . $nine . $eight);
        self::assertFalse($anchoredOverPlan->nativeFallback);
        self::assertCount(9, $anchoredOverPlan->branches);
        foreach ($anchoredOverPlan->branches as $b) {
            self::assertFalse($b->isPureSimple);
            self::assertSame('div', $b->tag);
        }

        // Cumulative comma list exceeding 64 total expanded branches falls back to Tier 3
        $thirtyThree = ':is(' . implode(', ', array_map(static fn(int $n): string => '.m' . $n, range(1, 33))) . ')';
        $thirtyTwo = ':is(' . implode(', ', array_map(static fn(int $n): string => '.n' . $n, range(1, 32))) . ')';
        self::assertFalse($this->planner->plan($thirtyTwo . ', ' . $thirtyTwo)->nativeFallback);
        self::assertTrue($this->planner->plan($thirtyThree . ', ' . $thirtyTwo)->nativeFallback);
    }

    public function testMultiBranchCommaListPreservesEachBranch(): void
    {
        $plan = $this->planner->plan('div.alpha, main > span#beta.gamma');

        self::assertFalse($plan->nativeFallback);
        self::assertCount(2, $plan->branches);

        self::assertTrue($plan->branches[0]->isPureSimple);
        self::assertSame('div', $plan->branches[0]->tag);
        self::assertSame(['alpha'], $plan->branches[0]->classes);

        self::assertFalse($plan->branches[1]->isPureSimple);
        self::assertSame('span', $plan->branches[1]->tag);
        self::assertSame(['gamma'], $plan->branches[1]->classes);
        self::assertSame(['beta'], $plan->branches[1]->ids);
    }

    public function testLeadingAndTrailingCommentsOrWhitespaceAreHandled(): void
    {
        $plan = $this->planner->plan(' /* lead */ div.card /* tail */ ');

        self::assertFalse($plan->nativeFallback);
        self::assertCount(1, $plan->branches);
        self::assertTrue($plan->branches[0]->isPureSimple);
        self::assertSame('div', $plan->branches[0]->tag);
        self::assertSame(['card'], $plan->branches[0]->classes);
    }

    public function testBoundedCacheEvictionAndOversizedSelectorBypass(): void
    {
        $firstPlan = $this->planner->plan('.c0');
        $secondPlan = $this->planner->plan('.c1');
        self::assertSame($firstPlan, $this->planner->plan('.c0'));

        for ($i = 2; $i < SelectorPlanner::MAX_CACHE_ENTRIES - 1; $i++) {
            $plan = $this->planner->plan('.c' . $i);
            self::assertFalse($plan->nativeFallback);
        }

        self::assertSame(SelectorPlanner::MAX_CACHE_ENTRIES - 1, $this->planner->cacheSize());

        // Reach cap (256), then inserting entry 257 evicts .c0 (FIFO) while retaining .c1
        $this->planner->plan('.c255');
        $this->planner->plan('.c256');
        self::assertSame(SelectorPlanner::MAX_CACHE_ENTRIES, $this->planner->cacheSize());
        self::assertSame($secondPlan, $this->planner->plan('.c1'));
        self::assertNotSame($firstPlan, $this->planner->plan('.c0'));

        // Exact 2048-byte cache boundary vs 2049-byte uncached bypass (still plannable up to 4096 bytes)
        $exactCached = '.' . str_repeat('a', SelectorPlanner::MAX_CACHED_SELECTOR_BYTES - 1);
        $cachedPlan = $this->planner->plan($exactCached);
        self::assertFalse($cachedPlan->nativeFallback);
        self::assertSame($cachedPlan, $this->planner->plan($exactCached));

        $uncachedPlannable = '.' . str_repeat('b', SelectorPlanner::MAX_CACHED_SELECTOR_BYTES);
        $before = $this->planner->cacheSize();
        $uncachedPlan = $this->planner->plan($uncachedPlannable);
        self::assertFalse($uncachedPlan->nativeFallback);
        self::assertSame($before, $this->planner->cacheSize());
        self::assertNotSame($uncachedPlan, $this->planner->plan($uncachedPlannable));

        // 4096-byte plannable ceiling vs 4097-byte immediate native fallback
        $maxPlannable = '.' . str_repeat('c', SelectorPlanner::MAX_PLANNABLE_SELECTOR_BYTES - 1);
        self::assertFalse($this->planner->plan($maxPlannable)->nativeFallback);

        $tooLarge = '.' . str_repeat('d', SelectorPlanner::MAX_PLANNABLE_SELECTOR_BYTES);
        self::assertTrue($this->planner->plan($tooLarge)->nativeFallback);

        // 64-branch ceiling vs 65-branch immediate native fallback
        $branches64 = implode(', ', array_map(static fn(int $n): string => '.b' . $n, range(1, SelectorPlanner::MAX_PLANNABLE_BRANCHES)));
        self::assertFalse($this->planner->plan($branches64)->nativeFallback);

        $branches65 = implode(', ', array_map(static fn(int $n): string => '.b' . $n, range(1, SelectorPlanner::MAX_PLANNABLE_BRANCHES + 1)));
        self::assertTrue($this->planner->plan($branches65)->nativeFallback);
    }
}
