<?php

declare(strict_types=1);

namespace Jimbo2150\CssIndexedDom\Tests\Integration;

use DOMException;
use InvalidArgumentException;
use Jimbo2150\CssIndexedDom\IndexedHtmlDocument;
use PHPUnit\Framework\TestCase;

final class ScopedQueryTest extends TestCase
{
    public function testScopedQueriesRestrictToStrictDescendantsAndPreserveAncestorContext(): void
    {
        $html = '<!DOCTYPE html><html><body>'
            . '<main class="ctx">'
            . '  <section id="s1" class="box"><p class="item">1</p><div class="nested"><p class="item">2</p></div></section>'
            . '  <section id="s2" class="box"><p class="item">3</p></section>'
            . '</main>'
            . '</body></html>';

        $doc = IndexedHtmlDocument::createFromString($html);
        $s1 = $doc->getElementById('s1');
        self::assertNotNull($s1);

        // Must NOT match $s1 itself (strict descendants only)
        self::assertSame(0, $doc->querySelectorAll('.box', $s1)->length);
        self::assertNull($doc->querySelector('.box', $s1));

        // Matches descendants while evaluating ancestor context (`main.ctx`) outside $s1
        $items = $doc->querySelectorAll('main.ctx .item', $s1);
        self::assertSame(['1', '2'], array_map(static fn($el): string => $el->textContent ?? '', $items->toArray()));
        self::assertSame('1', $doc->querySelector('main.ctx .item', $s1)?->textContent);

        // Native parity (element identity) on scoped queries and direct $s1->querySelector*()
        $nativeItems = $s1->element()->querySelectorAll('main.ctx .item');
        self::assertSame($nativeItems->length, $items->length);
        foreach ($nativeItems as $i => $el) {
            self::assertSame($el, $items->item($i)?->element());
        }
        $scopedMatch = $doc->querySelector('main.ctx .item', $s1);
        self::assertSame($s1->element()->querySelector('main.ctx .item'), $scopedMatch->element());
        self::assertSame($scopedMatch, $s1->querySelector('main.ctx .item'));
        self::assertSame($items->toArray(), $s1->querySelectorAll('main.ctx .item')->toArray());
    }

    public function testEmptyScopeStillValidatesTier2Syntax(): void
    {
        $doc = IndexedHtmlDocument::createFromString('<!DOCTYPE html><div id="leaf"></div>');
        $leaf = $doc->getElementById('leaf');
        self::assertNotNull($leaf);

        self::assertSame(0, $doc->querySelectorAll('.missing', $leaf)->length);
        self::assertNull($doc->querySelector('div > .missing', $leaf));

        $threwAll = false;
        try {
            $doc->querySelectorAll('div:not-a-real-pseudo', $leaf);
        } catch (DOMException) {
            $threwAll = true;
        }
        self::assertTrue($threwAll);

        $this->expectException(DOMException::class);
        $doc->querySelector('div:not-a-real-pseudo', $leaf);
    }

    public function testDetachedOwnedScopeDelegatesToNativeWithoutIndexRebuild(): void
    {
        $doc = IndexedHtmlDocument::createFromString('<!DOCTYPE html><div id="a"></div>', lazyIndex: true);
        $detached = $doc->createElement('div');
        $detached->innerHTML = '<span class="in">detached</span>';

        self::assertSame('detached', $doc->querySelector('.in', $detached)?->textContent);
        self::assertSame(1, $doc->querySelectorAll('span.in', $detached)->length);
        self::assertSame('detached', $detached->querySelector('.in')?->textContent);
        self::assertTrue($doc->isDirty());
    }

    public function testForeignScopeThrowsInvalidArgumentException(): void
    {
        $doc1 = IndexedHtmlDocument::createFromString('<!DOCTYPE html><div></div>');
        $doc2 = IndexedHtmlDocument::createFromString('<!DOCTYPE html><div id="foreign"></div>');
        $foreign = $doc2->getElementById('foreign');
        self::assertNotNull($foreign);

        $threwAll = false;
        try {
            $doc1->querySelectorAll('div', $foreign);
        } catch (InvalidArgumentException) {
            $threwAll = true;
        }
        self::assertTrue($threwAll);

        $this->expectException(InvalidArgumentException::class);
        $doc1->querySelector('div', $foreign);
    }

    public function testRawInsertedUnindexedScopeFallsBackToNativeSafely(): void
    {
        $doc = IndexedHtmlDocument::createFromString('<!DOCTYPE html><main id="m"></main>');
        $rawSection = $doc->document()->createElement('section');
        $rawSection->innerHTML = '<span class="raw">ok</span>';
        $doc->document()->getElementById('m')?->append($rawSection);

        // Index has not been invalidated, so $rawSection is connected but not in $index ($bounds === null)
        self::assertSame('ok', $doc->querySelector('.raw', $rawSection)?->textContent);
        self::assertSame(1, $doc->querySelectorAll('.raw', $rawSection)->length);
    }

    public function testScopedAndFragmentHybridNativeQueries(): void
    {
        $doc = IndexedHtmlDocument::createFromString(
            '<!DOCTYPE html><body>'
            . '<main class="ctx">'
            . '<div class="a">outside</div><span data-x="1">outside-x</span>'
            . '<section id="scope"><p data-x="2">in-x-1</p><em class="a">in-a</em><b data-x="3">in-x-2</b></section>'
            . '</main>'
            . '</body>',
        );
        $scope = $doc->getElementById('scope');
        self::assertNotNull($scope);

        foreach (['.a, [data-x]', ':is(.a, [data-x])', 'main.ctx #scope > .a, [data-x]'] as $sel) {
            $expected = $scope->element()->querySelectorAll($sel);
            $actualFromDoc = $doc->querySelectorAll($sel, $scope);
            $actualFromEl = $scope->querySelectorAll($sel);

            self::assertSame(count($expected), $actualFromDoc->length, $sel);
            self::assertSame(count($expected), $actualFromEl->length, $sel);
            foreach ($expected as $i => $el) {
                self::assertSame($el, $actualFromDoc->item($i)?->element(), $sel);
                self::assertSame($el, $actualFromEl->item($i)?->element(), $sel);
            }

            self::assertSame($scope->element()->querySelector($sel), $doc->querySelector($sel, $scope)?->element(), $sel);
            self::assertSame($scope->element()->querySelector($sel), $scope->querySelector($sel)?->element(), $sel);
        }

        $frag = $doc->createFragment('<p data-x="1">f1</p><span class="a">f2</span><b data-x="2" class="a">f3</b>');
        $expectedFrag = $frag->fragment()->querySelectorAll(':is(.a, [data-x])');
        $actualFrag = $frag->querySelectorAll(':is(.a, [data-x])');
        self::assertSame(count($expectedFrag), $actualFrag->length);
        foreach ($expectedFrag as $i => $el) {
            self::assertSame($el, $actualFrag->item($i)?->element());
        }
        self::assertSame($frag->fragment()->querySelector(':is(.a, [data-x])'), $frag->querySelector(':is(.a, [data-x])')?->element());
    }

    public function testEmptyScopeHybridNativeSyntaxValidation(): void
    {
        $doc = IndexedHtmlDocument::createFromString('<!DOCTYPE html><div id="leaf"></div>');
        $leaf = $doc->getElementById('leaf');
        self::assertNotNull($leaf);

        self::assertSame(0, $doc->querySelectorAll(':is(.a, [data-x])', $leaf)->length);
        self::assertSame(0, $leaf->querySelectorAll(':is(.a, :bogus)')->length);
        self::assertNull($leaf->querySelector(':is(.a, :bogus)'));

        $threwSingle = false;
        try {
            $leaf->querySelector('.a, :bogus');
        } catch (DOMException) {
            $threwSingle = true;
        }
        self::assertTrue($threwSingle);

        $this->expectException(DOMException::class);
        $doc->querySelectorAll('.a, :bogus', $leaf);
    }
}
