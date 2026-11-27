<?php

declare(strict_types=1);

namespace Jimbo2150\CssIndexedDom\Tests\Unit;

use BadMethodCallException;
use Dom\HTMLDocument;
use Jimbo2150\CssIndexedDom\NodeList;
use PHPUnit\Framework\TestCase;

final class NodeListTest extends TestCase
{
    public function testEmptyNodeListContract(): void
    {
        $list = new NodeList();

        self::assertSame(0, $list->length);
        self::assertCount(0, $list);
        self::assertSame([], $list->toArray());
        self::assertNull($list->item(0));
        self::assertNull($list->item(-1));
        self::assertFalse(isset($list[0]));
        self::assertNull($list[0]);
        self::assertSame([], iterator_to_array($list));
    }

    public function testPopulatedNodeListSupportsCountIterationItemAndArrayAccess(): void
    {
        $doc = HTMLDocument::createFromString('<!DOCTYPE html><div id="a">1</div><span id="b">2</span>');
        $div = $doc->getElementById('a');
        $span = $doc->getElementById('b');
        self::assertNotNull($div);
        self::assertNotNull($span);

        $list = new NodeList([$div, $span]);

        self::assertSame(2, $list->length);
        self::assertCount(2, $list);
        self::assertSame($div, $list->item(0));
        self::assertSame($span, $list->item(1));
        self::assertNull($list->item(2));
        self::assertNull($list->item(-1));

        self::assertTrue(isset($list[0]));
        self::assertTrue(isset($list[1]));
        self::assertFalse(isset($list[2]));
        self::assertFalse(isset($list[-1]));
        self::assertSame($div, $list[0]);
        self::assertSame($span, $list[1]);
        self::assertNull($list[2]);
        self::assertNull($list[-1]);

        self::assertSame([$div, $span], $list->toArray());
        self::assertSame([$div, $span], iterator_to_array($list));
    }

    public function testFromNativeCollectsElementsIntoSnapshot(): void
    {
        $doc = HTMLDocument::createFromString('<!DOCTYPE html><p class="x">1</p><p class="x">2</p>');
        $native = $doc->querySelectorAll('.x');

        $list = NodeList::fromNative($native);

        self::assertSame(2, $list->length);
        self::assertSame($native->item(0), $list->item(0));
        self::assertSame($native->item(1), $list->item(1));
    }

    public function testFromQueryResultWrapsStaticQueryResultLazily(): void
    {
        $doc = HTMLDocument::createFromString('<!DOCTYPE html><p class="x">1</p><p class="x">2</p>');
        $native = $doc->querySelectorAll('.x');

        $list = NodeList::fromQueryResult($native);

        self::assertSame(2, $list->length);
        self::assertSame($native->item(0), $list->item(0));
        self::assertSame($native->item(1), $list[1]);
        self::assertNull($list->item(2));
        self::assertNull($list->item(-1));
        self::assertCount(2, iterator_to_array($list));
        self::assertSame([$native->item(0), $native->item(1)], $list->toArray());
        // Subsequent item() after toArray() materialization still matches
        self::assertSame($native->item(0), $list->item(0));
    }

    public function testOffsetSetThrowsBadMethodCallException(): void
    {
        $doc = HTMLDocument::createEmpty();
        $div = $doc->createElement('div');
        $list = new NodeList([$div]);

        $this->expectException(BadMethodCallException::class);
        $list[0] = $div;
    }

    public function testOffsetUnsetThrowsBadMethodCallException(): void
    {
        $doc = HTMLDocument::createEmpty();
        $div = $doc->createElement('div');
        $list = new NodeList([$div]);

        $this->expectException(BadMethodCallException::class);
        unset($list[0]);
    }
}
