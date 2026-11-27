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
        for ($i = 0; $i < 300; $i++) {
            $plan = $this->planner->plan('.c' . $i);
            self::assertFalse($plan->nativeFallback);
        }

        self::assertLessThanOrEqual(256, $this->planner->cacheSize());

        $huge = '.' . str_repeat('a', 2500);
        $before = $this->planner->cacheSize();
        $hugePlan = $this->planner->plan($huge);
        self::assertFalse($hugePlan->nativeFallback);
        self::assertSame($before, $this->planner->cacheSize());
    }
}
