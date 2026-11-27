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

        $ids = $doc->querySelectorAll('#MYID');
        self::assertSame(2, $ids->length);
        self::assertSame('1', $doc->querySelector('#MYID')?->textContent);

        // getElementById() remains strictly case-sensitive even in quirks mode
        self::assertSame('1', $doc->getElementById('MyId')?->textContent);
        self::assertSame('2', $doc->getElementById('myid')?->textContent);
        self::assertNull($doc->getElementById('MYID'));

        // Native DOM parity
        self::assertSame(count($doc->document()->querySelectorAll('.foo')), $foo->length);
        self::assertSame(count($doc->document()->querySelectorAll('#MYID')), $ids->length);
        self::assertSame($doc->document()->getElementById('myid'), $doc->getElementById('myid'));
        self::assertSame($doc->document()->getElementById('MYID'), $doc->getElementById('MYID'));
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
        ];

        foreach ($selectors as $sel) {
            $expected = $frag->fragment()->querySelectorAll($sel);
            $actual = $frag->querySelectorAll($sel);
            self::assertSame(count($expected), $actual->length, $sel);
            foreach ($expected as $i => $node) {
                self::assertSame($node, $actual->item($i), $sel);
            }
            self::assertSame($frag->fragment()->querySelector($sel), $frag->querySelector($sel), $sel);
        }
    }
}
