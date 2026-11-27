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
        $plan = $this->planner->plan('.item:not(.disabled):is(li, div > span):has(> .badge):nth-child(2n of .row)');

        self::assertFalse($plan->nativeFallback);
        self::assertCount(1, $plan->branches);
        $branch = $plan->branches[0];
        self::assertFalse($branch->isPureSimple);
        self::assertNull($branch->tag);
        self::assertSame(['item'], $branch->classes);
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
        self::assertTrue($this->planner->plan('& .child')->nativeFallback);
        self::assertTrue($this->planner->plan('.card &')->nativeFallback);
    }

    public function testUnindexableSubjectsAndInvalidSelectorsFallbackToTier3(): void
    {
        self::assertTrue($this->planner->plan('*')->nativeFallback);
        self::assertTrue($this->planner->plan('*[data-x]')->nativeFallback);
        self::assertTrue($this->planner->plan(':is(.a, .b)')->nativeFallback);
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
