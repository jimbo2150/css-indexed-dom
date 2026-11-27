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

        // Native parity on scoped queries
        self::assertSame(
            $s1->querySelectorAll('main.ctx .item')->length,
            $items->length,
        );
    }

    public function testEmptyScopeStillValidatesTier2Syntax(): void
    {
        $doc = IndexedHtmlDocument::createFromString('<!DOCTYPE html><div id="leaf"></div>');
        $leaf = $doc->getElementById('leaf');
        self::assertNotNull($leaf);

        self::assertSame(0, $doc->querySelectorAll('.missing', $leaf)->length);
        self::assertNull($doc->querySelector('div > .missing', $leaf));

        $this->expectException(DOMException::class);
        $doc->querySelectorAll('div:not-a-real-pseudo', $leaf);
    }

    public function testDetachedOwnedScopeDelegatesToNativeWithoutIndexRebuild(): void
    {
        $doc = IndexedHtmlDocument::createFromString('<!DOCTYPE html><div id="a"></div>', lazyIndex: true);
        $detached = $doc->document()->createElement('div');
        $detached->innerHTML = '<span class="in">detached</span>';

        self::assertSame('detached', $doc->querySelector('.in', $detached)?->textContent);
        self::assertSame(1, $doc->querySelectorAll('span.in', $detached)->length);
        self::assertTrue($doc->isDirty());
    }

    public function testForeignScopeThrowsInvalidArgumentException(): void
    {
        $doc1 = IndexedHtmlDocument::createFromString('<!DOCTYPE html><div></div>');
        $doc2 = IndexedHtmlDocument::createFromString('<!DOCTYPE html><div id="foreign"></div>');
        $foreign = $doc2->getElementById('foreign');
        self::assertNotNull($foreign);

        $this->expectException(InvalidArgumentException::class);
        $doc1->querySelectorAll('div', $foreign);
    }
}
