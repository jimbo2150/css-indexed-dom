<?php

declare(strict_types=1);

namespace Jimbo2150\CssIndexedDom\Tests\Unit;

use BadMethodCallException;
use Dom\HTMLDocument;
use Dom\XMLDocument;
use InvalidArgumentException;
use Jimbo2150\CssIndexedDom\IndexedDocumentFragment;
use Jimbo2150\CssIndexedDom\IndexedElement;
use Jimbo2150\CssIndexedDom\IndexedHtmlDocument;
use Jimbo2150\CssIndexedDom\Internal\IndexedTreeEngine;
use Jimbo2150\CssIndexedDom\NodeList;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use WeakReference;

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
        $doc = IndexedHtmlDocument::createFromString('<!DOCTYPE html><div id="a">1</div><span id="b">2</span>');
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

    public function testFromNativeCollectsElementsIntoSnapshotAndReusesLiveEngine(): void
    {
        $indexed = IndexedHtmlDocument::createFromString('<!DOCTYPE html><p class="x">1</p><p class="x">2</p>');
        $native = $indexed->document()->querySelectorAll('.x');

        $list = NodeList::fromNative($native);
        self::assertSame(2, $list->length);
        self::assertInstanceOf(IndexedElement::class, $list->item(0));
        self::assertSame($indexed->querySelector('.x'), $list->item(0));
        self::assertSame($native->item(0), $list->item(0)->element());
        self::assertSame($native->item(1), $list->item(1)?->element());

        $explicit = NodeList::fromNative($native, $indexed);
        self::assertSame($indexed->querySelector('.x'), $explicit->item(0));
    }

    public function testFromNativeEdgeCasesEmptyXmlAndMixedDocuments(): void
    {
        $emptyDoc = HTMLDocument::createEmpty();
        self::assertSame(0, NodeList::fromNative($emptyDoc->querySelectorAll('div'))->length);

        $xml = XMLDocument::createFromString('<root><item/></root>');
        $caughtXml = false;
        try {
            NodeList::fromNative($xml->querySelectorAll('item'));
        } catch (InvalidArgumentException) {
            $caughtXml = true;
        }
        self::assertTrue($caughtXml);

        $doc1 = IndexedHtmlDocument::createFromString('<!DOCTYPE html><div>1</div>');
        $doc2 = IndexedHtmlDocument::createFromString('<!DOCTYPE html><div>2</div>');
        $caughtExplicitMismatch = false;
        try {
            NodeList::fromNative($doc2->document()->querySelectorAll('div'), $doc1);
        } catch (InvalidArgumentException) {
            $caughtExplicitMismatch = true;
        }
        self::assertTrue($caughtExplicitMismatch);

        // Fragment root engine reuse and explicit fragment $owner
        $frag = IndexedDocumentFragment::createFromString('<p class="fp">1</p>', $doc1->document());
        $fromFragRoot = NodeList::fromNative($frag->fragment()->querySelectorAll('.fp'));
        self::assertSame($frag->querySelector('.fp'), $fromFragRoot->item(0));
        $fromExplicitFrag = NodeList::fromNative($frag->fragment()->querySelectorAll('.fp'), $frag);
        self::assertSame($frag->querySelector('.fp'), $fromExplicitFrag->item(0));

        // Detached element falls back to IndexedTreeEngine::forRoot($ownerDoc)
        $detached = $doc1->document()->createElement('span');
        $detachedHost = $doc1->document()->createElement('div');
        $detachedHost->append($detached);
        $detachedList = NodeList::fromNative($detachedHost->childNodes);
        self::assertSame($doc1->wrap($detached), $detachedList->item(0));

        // Mixed-document native NodeList when $owner === null throws InvalidArgumentException
        $twoDivs = IndexedHtmlDocument::createFromString('<!DOCTYPE html><div class="m">1</div><div class="m">2</div>');
        $staticList = $twoDivs->document()->querySelectorAll('.m');
        $secondRaw = $staticList->item(1);
        self::assertNotNull($secondRaw);
        $doc2->document()->adoptNode($secondRaw);

        $this->expectException(InvalidArgumentException::class);
        NodeList::fromNative($staticList);
    }

    public function testFromIndexedElementsIterationAndMaterialization(): void
    {
        $doc = IndexedHtmlDocument::createFromString('<!DOCTYPE html><p class="y">1</p><p class="y">2</p>');
        $list = $doc->querySelectorAll('.y');

        $iterated = [];
        foreach ($list as $idx => $el) {
            $iterated[$idx] = $el;
        }
        self::assertCount(2, $iterated);
        self::assertSame($list->toArray(), $iterated);
        self::assertSame($iterated[0], $list->item(0));
    }

    public function testFromQueryResultWrapsStaticQueryResultLazily(): void
    {
        $doc = HTMLDocument::createFromString('<!DOCTYPE html><p class="x">1</p><p class="x">2</p>');
        $engine = new IndexedTreeEngine($doc, $doc, lazyIndex: true, registerRoot: false);
        $native = $doc->querySelectorAll('.x');

        $list = NodeList::fromQueryResult($native, $engine);

        self::assertSame(2, $list->length);
        self::assertSame($native->item(0), $list->item(0)?->element());
        self::assertSame($native->item(1), $list[1]?->element());
        self::assertNull($list->item(2));
        self::assertNull($list->item(-1));
        self::assertCount(2, iterator_to_array($list));
        $arr = $list->toArray();
        self::assertCount(2, $arr);
        self::assertSame($native->item(0), $arr[0]->element());
        self::assertSame($native->item(1), $arr[1]->element());
        // Subsequent item() after toArray() materialization still returns identical wrapper
        self::assertSame($arr[0], $list->item(0));
    }

    public function testOffsetSetThrowsBadMethodCallException(): void
    {
        $doc = IndexedHtmlDocument::createEmpty();
        $div = $doc->createElement('div');
        $list = new NodeList([$div]);

        $this->expectException(BadMethodCallException::class);
        $list[0] = $div;
    }

    public function testFromNativeFiltersNonElementsAndTakesImmutableSnapshotOfLiveChildNodes(): void
    {
        $doc = HTMLDocument::createFromString('<!DOCTYPE html><body>text<!-- comment --><p>1</p><span>2</span></body>');
        $body = $doc->body;
        self::assertNotNull($body);

        $list = NodeList::fromNative($body->childNodes);
        self::assertSame(2, $list->length);
        self::assertSame('P', $list->item(0)?->tagName);
        self::assertSame('SPAN', $list->item(1)?->tagName);

        // Mutating the underlying DOM after snapshot does not change the NodeList
        $body->append($doc->createElement('div'));
        self::assertSame(2, $list->length);
        self::assertNull($list->item(2));
    }

    public function testNonIntArrayAccessOffsetsReturnFalseAndNullAndPublicConstructorHasOneParam(): void
    {
        $doc = IndexedHtmlDocument::createFromString('<!DOCTYPE html><div id="a">1</div>');
        $div = $doc->getElementById('a');
        self::assertNotNull($div);
        $list = new NodeList([$div]);

        /** @var mixed $strOffset */
        $strOffset = '0';
        /** @var mixed $floatOffset */
        $floatOffset = 0.5;
        self::assertFalse(isset($list[$strOffset]));
        self::assertNull($list[$strOffset]);
        self::assertFalse(isset($list[$floatOffset]));
        self::assertNull($list[$floatOffset]);

        $ctor = new ReflectionMethod(NodeList::class, '__construct');
        self::assertSame(1, $ctor->getNumberOfParameters());
    }

    public function testOffsetUnsetThrowsBadMethodCallException(): void
    {
        $doc = IndexedHtmlDocument::createEmpty();
        $div = $doc->createElement('div');
        $list = new NodeList([$div]);

        $this->expectException(BadMethodCallException::class);
        unset($list[0]);
    }

    public function testEmptyInternalFactoriesDoNotRetainDocumentEngine(): void
    {
        $doc = IndexedHtmlDocument::createFromString('<!DOCTYPE html><div>1</div>');
        $rawDocRef = WeakReference::create($doc->document());
        $engineRef = WeakReference::create($doc->engine());

        $emptyIndexed = $doc->querySelectorAll('.missing');
        $emptyNative = $doc->querySelectorAll('[data-missing]');
        self::assertSame(0, $emptyIndexed->length);
        self::assertSame(0, $emptyNative->length);

        unset($doc);
        gc_collect_cycles();

        self::assertNull($engineRef->get());
        self::assertNull($rawDocRef->get());
    }
}
