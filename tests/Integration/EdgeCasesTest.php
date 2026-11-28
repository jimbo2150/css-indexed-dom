<?php

declare(strict_types=1);

namespace Jimbo2150\CssIndexedDom\Tests\Integration;

use DOMException;
use Jimbo2150\CssIndexedDom\IndexedHtmlDocument;
use PHPUnit\Framework\TestCase;

final class EdgeCasesTest extends TestCase
{
    public function testQuirksModeCaseInsensitivityAndDuplicateIds(): void
    {
        $doc = IndexedHtmlDocument::createFromString(
            '<html><body><div id="MyId" class="Foo BAR">1</div><div id="myid" class="foo">2</div></body></html>',
            LIBXML_NOERROR,
        );

        self::assertTrue($doc->indexStats()->quirksMode);

        $foo = $doc->querySelectorAll('.foo');
        self::assertSame(2, $foo->length);
        self::assertSame(['1', '2'], array_map(static fn($el): string => $el->textContent ?? '', $foo->toArray()));

        $quirksIs = $doc->querySelectorAll(':is(.FOO, #MYID)');
        $nativeQuirksIs = $doc->document()->querySelectorAll(':is(.FOO, #MYID)');
        self::assertSame(count($nativeQuirksIs), $quirksIs->length);
        foreach ($nativeQuirksIs as $i => $el) {
            self::assertSame($el, $quirksIs->item($i)?->element());
        }

        $ids = $doc->querySelectorAll('#MYID');
        self::assertSame(2, $ids->length);
        self::assertSame('1', $doc->querySelector('#MYID')?->textContent);

        // getElementById() remains strictly case-sensitive even in quirks mode
        self::assertSame('1', $doc->getElementById('MyId')?->textContent);
        self::assertSame('2', $doc->getElementById('myid')?->textContent);
        self::assertNull($doc->getElementById('MYID'));

        // Native DOM parity (element identity and order)
        $nativeFoo = $doc->document()->querySelectorAll('.foo');
        self::assertSame(count($nativeFoo), $foo->length);
        foreach ($nativeFoo as $i => $el) {
            self::assertSame($el, $foo->item($i)?->element());
        }

        $nativeIds = $doc->document()->querySelectorAll('#MYID');
        self::assertSame(count($nativeIds), $ids->length);
        foreach ($nativeIds as $i => $el) {
            self::assertSame($el, $ids->item($i)?->element());
        }

        self::assertSame($doc->document()->getElementById('myid'), $doc->getElementById('myid')->element());
    }

    public function testLazyQuirksModeIdNonAsciiClassAndSvgParity(): void
    {
        $doc = IndexedHtmlDocument::createFromString(
            '<html><body><div id="MyId" class="Ä">1</div><div class="ä">2</div><svg><rect class="Box"/></svg></body></html>',
            LIBXML_NOERROR,
            lazyIndex: true,
        );

        // Lazy quirks-mode #id querySelector and getElementById parity
        self::assertSame('1', $doc->querySelector('#MYID')?->textContent);
        self::assertFalse($doc->isDirty());
        $lazyAgain = IndexedHtmlDocument::createFromString(
            '<html><body><div id="MyId">1</div><div id="myid">2</div></body></html>',
            LIBXML_NOERROR,
            lazyIndex: true,
        );
        self::assertSame('1', $lazyAgain->getElementById('MyId')?->textContent);
        self::assertNull($lazyAgain->getElementById('MYID'));
        self::assertTrue($lazyAgain->isDirty());

        // Non-ASCII class uses ASCII-only case folding in quirks mode (`\c4 ` matches `Ä`, not `ä`)
        $nativeÄ = $doc->document()->querySelectorAll('.\c4 ');
        $actualÄ = $doc->querySelectorAll('.\c4 ');
        self::assertSame(1, $actualÄ->length);
        self::assertSame(count($nativeÄ), $actualÄ->length);
        foreach ($nativeÄ as $i => $el) {
            self::assertSame($el, $actualÄ->item($i)?->element());
        }

        // SVG element in quirks mode
        $nativeBox = $doc->document()->querySelectorAll('rect.box');
        $actualBox = $doc->querySelectorAll('rect.box');
        self::assertSame(count($nativeBox), $actualBox->length);
        foreach ($nativeBox as $i => $el) {
            self::assertSame($el, $actualBox->item($i)?->element());
        }
    }

    public function testCommaListQuerySelectorReturnsLowestPreorderAcrossBranches(): void
    {
        $doc = IndexedHtmlDocument::createFromString(
            '<!DOCTYPE html><main><span class="second">2</span><div class="first">1</div></main>',
        );

        // .first is branch 1 (order later), .second is branch 2 (order earlier)
        self::assertSame('2', $doc->querySelector('.first, .second')?->textContent);
        self::assertSame('2', $doc->querySelector('main > .first, main > .second')?->textContent);
    }

    public function testCommaListQuerySelectorValidatesUnscannedTier2Branches(): void
    {
        $doc = IndexedHtmlDocument::createFromString('<!DOCTYPE html><div class="exists">1</div>');

        $this->expectException(DOMException::class);
        $doc->querySelector('.exists, .missing:not-a-valid-pseudo');
    }

    public function testZeroCandidateTier2ThrowsNativeDomException(): void
    {
        $doc = IndexedHtmlDocument::createFromString('<!DOCTYPE html><div class="exists">1</div>');

        $this->expectException(DOMException::class);
        $doc->querySelectorAll('.missing:unknown-pseudo');
    }

    public function testInvalidIdentifiersFallbackAndThrowNativeDomException(): void
    {
        $doc = IndexedHtmlDocument::createFromString('<!DOCTYPE html><div id="123" class="123">1</div>');

        $this->expectException(DOMException::class);
        $doc->querySelectorAll('.123');
    }

    public function testDeeplyNestedTreeDoesNotOverflowStack(): void
    {
        $depth = 1500;
        $html = '<!DOCTYPE html>' . str_repeat('<div>', $depth) . '<span class="deep">leaf</span>' . str_repeat('</div>', $depth);
        $doc = IndexedHtmlDocument::createFromString($html);

        self::assertSame('leaf', $doc->querySelector('.deep')?->textContent);
        self::assertSame($depth + 4, $doc->indexStats()->elementCount);
    }

    public function testTier2QuerySelectorMatchBudgetFallbackPreservesExactMatchAndNull(): void
    {
        $items = str_repeat('<div class="c"><span class="m">miss</span></div>', 50);
        $html = '<!DOCTYPE html><body><main>' . $items . '<div class="c hit-parent"><span class="m">found</span></div></main></body>';
        $doc = IndexedHtmlDocument::createFromString($html);

        // > 32 misses before match: still returns exact match via native fallback
        $found = $doc->querySelector('.hit-parent > span.m');
        self::assertNotNull($found);
        self::assertSame('found', $found->textContent);

        // > 32 misses with no match: returns null
        self::assertNull($doc->querySelector('div.does-not-exist span.m'));

        // > 32 cumulative misses across multiple branches (20 + 20 >= 32, neither branch alone exceeds 32)
        $cumulHtml = '<!DOCTYPE html><body><main>'
            . str_repeat('<div class="c"><span class="a">miss</span></div>', 20)
            . str_repeat('<div class="c"><span class="b">miss</span></div>', 20)
            . '<div class="c hit-parent"><span class="b">found</span></div>'
            . '</main></body>';
        $cumulDoc = IndexedHtmlDocument::createFromString($cumulHtml);
        self::assertSame(
            'found',
            $cumulDoc->querySelector('div.miss-a span.a, div.miss-b span.b, .hit-parent > span.b')?->textContent,
        );
    }

    public function testQuerySelectorAllTier2CandidateCapFallbackAndSkippedBranchValidation(): void
    {
        $items = str_repeat('<div class="row"><span class="cell">ok</span></div>', 20);
        $doc = IndexedHtmlDocument::createFromString('<!DOCTYPE html><main class="wrap">' . $items . '</main>');

        // Single branch > max(4, 2% of 44) candidates falls back to native querySelectorAll
        $single = $doc->querySelectorAll('main.wrap > div.row');
        $nativeSingle = $doc->document()->querySelectorAll('main.wrap > div.row');
        self::assertSame(20, $single->length);
        foreach ($nativeSingle as $i => $el) {
            self::assertSame($el, $single->item($i)?->element());
        }

        // Cumulative multi-branch Tier 2 > limit (3 + 3 = 6 > 4, while each branch has 3 <= 4) falls back cleanly
        $cumulDoc = IndexedHtmlDocument::createFromString(
            '<!DOCTYPE html><main class="wrap">'
            . str_repeat('<p class="g1">1</p>', 3)
            . str_repeat('<p class="g2">2</p>', 3)
            . '</main>',
        );
        $cumulSelector = 'main.wrap > .g1:not(.x), main.wrap > .g2:not(.x)';
        $nativeMulti = $cumulDoc->document()->querySelectorAll($cumulSelector);
        $multi = $cumulDoc->querySelectorAll($cumulSelector);
        self::assertSame(count($nativeMulti), $multi->length);
        foreach ($nativeMulti as $i => $el) {
            self::assertSame($el, $multi->item($i)?->element());
        }

        // Branch 2 has non-empty candidates all with order >= bestOrder -> must still probe invalid syntax
        $this->expectException(DOMException::class);
        $doc->querySelector('main.wrap, span.cell:not-a-valid-pseudo');
    }

    public function testIsBranchFollowedByInvalidTier2BranchStillThrowsNativeDomException(): void
    {
        $doc = IndexedHtmlDocument::createFromString('<!DOCTYPE html><header class="hdr hero"></header>');

        $this->expectException(DOMException::class);
        $doc->querySelector('.hdr:is(.hero), .missing:bad-pseudo');
    }

    public function testDocumentFragmentParityWithNativeFragmentQueries(): void
    {
        $doc = IndexedHtmlDocument::createFromString('<!DOCTYPE html><p>doc</p>');
        $frag = $doc->createFragment(
            '<section class="card"><span class="label">A</span></section><div class="card"><span class="label muted">B</span></div>',
        );

        $selectors = [
            '.card',
            'section.card > .label',
            '.label:not(.muted)',
            'section.card, div.card > span.muted',
            ':is(.card, .label)',
            ':is(.muted, .label)',
        ];

        foreach ($selectors as $sel) {
            $expected = $frag->fragment()->querySelectorAll($sel);
            $actual = $frag->querySelectorAll($sel);
            self::assertSame(count($expected), $actual->length, $sel);
            foreach ($expected as $i => $node) {
                self::assertSame($node, $actual->item($i)?->element(), $sel);
            }
            self::assertSame($frag->fragment()->querySelector($sel), $frag->querySelector($sel)?->element(), $sel);
        }

        // Scoped :is() querySelector where branch 2 precedes branch 1 in document order
        $docWithScope = IndexedHtmlDocument::createFromString(
            '<!DOCTYPE html><section id="s"><span class="second">2</span><em class="first">1</em></section>',
        );
        $s = $docWithScope->getElementById('s');
        self::assertNotNull($s);
        self::assertSame('2', $s->querySelector(':is(.first, .second)')?->textContent);
        self::assertSame('2', $docWithScope->querySelector(':is(.first, .second)', $s)?->textContent);
    }

    public function testPrependingDuplicateIdSortsLazyIdBucketInDocumentOrder(): void
    {
        $doc = IndexedHtmlDocument::createFromString('<!DOCTYPE html><main id="m"><div id="dup">second</div></main>');
        $main = $doc->getElementById('m');
        self::assertNotNull($main);

        $first = $doc->createElement('div');
        $first->id = 'dup';
        $first->textContent = 'first';
        $main->prepend($first);

        self::assertSame($first, $doc->getElementById('dup'));
        self::assertSame($first, $doc->querySelector('#dup'));
        self::assertSame(['first', 'second'], array_map(static fn($e): string => $e->textContent ?? '', $doc->querySelectorAll('#dup')->toArray()));
    }
}
