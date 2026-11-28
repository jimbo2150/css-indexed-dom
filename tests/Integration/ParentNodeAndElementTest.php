<?php

declare(strict_types=1);

namespace Jimbo2150\CssIndexedDom\Tests\Integration;

use Dom\AdjacentPosition;
use DOMException;
use InvalidArgumentException;
use Jimbo2150\CssIndexedDom\IndexedElement;
use Jimbo2150\CssIndexedDom\IndexedHtmlDocument;
use Jimbo2150\CssIndexedDom\IndexedTokenList;
use Jimbo2150\CssIndexedDom\ParentNode;
use PHPUnit\Framework\TestCase;
use WeakReference;

final class ParentNodeAndElementTest extends TestCase
{
    public function testParentNodePolymorphismWorksAcrossDocumentFragmentAndElement(): void
    {
        $doc = IndexedHtmlDocument::createFromString(
            '<!DOCTYPE html><body><section id="sec"><p class="row">doc</p></section></body>',
        );
        $frag = $doc->createFragment('<div class="wrap"><p class="row">frag</p></div>');
        $sec = $doc->getElementById('sec');
        self::assertNotNull($sec);

        $collectRows = static function (ParentNode $root): array {
            $added = $root->querySelector('.row');
            self::assertNotNull($added);

            return [
                'count' => $root->querySelectorAll('.row')->length,
                'firstText' => $added->textContent,
                'childCount' => $root->childElementCount,
                'snapshotCount' => $root->children->length,
            ];
        };

        self::assertSame(['count' => 1, 'firstText' => 'doc', 'childCount' => 1, 'snapshotCount' => 1], $collectRows($doc));
        self::assertSame(['count' => 1, 'firstText' => 'frag', 'childCount' => 1, 'snapshotCount' => 1], $collectRows($frag));
        self::assertSame(['count' => 1, 'firstText' => 'doc', 'childCount' => 1, 'snapshotCount' => 1], $collectRows($sec));

        // Polymorphic append/prepend/replaceChildren via ParentNode
        $appendRow = static function (ParentNode $root, IndexedHtmlDocument $owner, string $label): void {
            $p = $owner->createElement('p');
            $p->className = 'row';
            $p->textContent = $label;
            $root->append($p);
        };

        $appendRow($sec, $doc, 'sec-2');
        self::assertSame(2, $sec->querySelectorAll('.row')->length);
        self::assertSame(2, $doc->querySelectorAll('.row')->length);
        self::assertSame(1, $doc->indexStats()->rebuildCount);

        $appendRow($frag, $doc, 'frag-2');
        self::assertSame(2, $frag->querySelectorAll('.row')->length);
        self::assertSame(1, $frag->indexStats()->rebuildCount);
    }

    public function testElementQueriesAreIndexedAndMatchNativeElementQueries(): void
    {
        $doc = IndexedHtmlDocument::createFromString(
            '<!DOCTYPE html><html><body><main class="ctx"><section id="s1"><span class="a">1</span><em class="b">2</em></section><section id="s2"><span class="a">3</span></section></main></body></html>',
        );
        $s1 = $doc->getElementById('s1');
        self::assertNotNull($s1);

        // Tier 1 & :is() queries through IndexedElement stay indexed (0 extra rebuilds) and match native
        $matches = $s1->querySelectorAll(':is(.a, .b)');
        self::assertSame(['1', '2'], array_map(static fn(IndexedElement $el): string => $el->textContent ?? '', $matches->toArray()));
        self::assertSame('1', $s1->querySelector('.a')?->textContent);
        self::assertSame('s1', $s1->querySelector('.a')->closest('section')?->id);
        self::assertTrue($s1->matches('main.ctx > section#s1'));
        self::assertSame(1, $doc->indexStats()->rebuildCount);
    }

    public function testWeakMapWrapperIdentityAndZeroCycleGarbageCollection(): void
    {
        $doc = IndexedHtmlDocument::createFromString('<!DOCTYPE html><div id="target" class="box"><span>hi</span></div>');
        $byId = $doc->getElementById('target');
        $byQuery = $doc->querySelector('.box');
        $fromList = $doc->querySelectorAll('.box')->item(0);
        $fromChild = $byId?->firstElementChild?->parentElement;

        self::assertNotNull($byId);
        self::assertSame($byId, $byQuery);
        self::assertSame($byId, $fromList);
        self::assertSame($byId, $fromChild);

        // Verify no strong reference cycles keep DomIndex/IndexedHtmlDocument alive after unset
        $weakDoc = WeakReference::create($doc);
        $weakEl = WeakReference::create($byId);
        unset($byId, $byQuery, $fromList, $fromChild, $doc);
        gc_collect_cycles();

        self::assertNull($weakEl->get());
        self::assertNull($weakDoc->get());
    }

    public function testCrossTreeTransfersAndDynamicEngineAndTokenListRebinding(): void
    {
        $doc = IndexedHtmlDocument::createFromString('<!DOCTYPE html><main id="host"></main>');
        $host = $doc->getElementById('host');
        self::assertNotNull($host);

        $frag = $doc->createFragment('<div id="card" class="item"><span class="label">x</span></div>');
        $fragCard = $frag->querySelector('#card');
        self::assertNotNull($fragCard);
        $savedClassList = $fragCard->classList;
        self::assertInstanceOf(IndexedTokenList::class, $savedClassList);

        // 1. Move single element from $frag -> $doc: updates BOTH indexes!
        $host->append($fragCard);
        self::assertSame(0, $frag->querySelectorAll('#card')->length);
        self::assertSame(0, $frag->querySelectorAll('.label')->length);
        self::assertSame(1, $doc->querySelectorAll('#host > #card.item')->length);
        self::assertSame(1, $doc->querySelectorAll('#host .label')->length);

        // Dynamic engine rebinding: mutating $fragCard and saved $savedClassList syncs $doc's index!
        $savedClassList->add('promoted');
        self::assertSame(1, $doc->querySelectorAll('.item.promoted')->length);
        $savedClassList->replace('promoted', 'live');
        self::assertSame(0, $doc->querySelectorAll('.promoted')->length);
        self::assertSame(1, $doc->querySelectorAll('.item.live')->length);
        $savedClassList->value = 'rebound';
        self::assertSame(1, $doc->querySelectorAll('.rebound')->length);

        // Per-engine identity vs isSameNode() across root transfer
        $docCard = $doc->querySelector('#card');
        self::assertNotNull($docCard);
        self::assertTrue($fragCard->isSameNode($docCard));
        self::assertTrue($host->contains($fragCard));

        // 2. Move element back from $doc -> $frag: updates BOTH indexes!
        $frag->append($docCard);
        self::assertSame(0, $doc->querySelectorAll('#card')->length);
        self::assertSame(0, $doc->querySelectorAll('.rebound')->length);
        self::assertSame(1, $frag->querySelectorAll('#card.rebound')->length);
        self::assertSame(1, $frag->querySelectorAll('.label')->length);
    }

    public function testCrossDocumentAdoptNodeRebindsActiveEngine(): void
    {
        $docA = IndexedHtmlDocument::createFromString('<!DOCTYPE html><div id="a" class="from-a">A</div>');
        $docB = IndexedHtmlDocument::createFromString('<!DOCTYPE html><main id="b"></main>');
        $elA = $docA->getElementById('a');
        $b = $docB->getElementById('b');
        self::assertNotNull($elA);
        self::assertNotNull($b);

        $adopted = $docB->document()->adoptNode($elA->element());
        self::assertSame($elA->element(), $adopted);
        $docB->wrap($elA->element()); // ensure $docB engine exists
        $b->append($adopted);

        // $elA was originally owned by $docA, now adopted and connected in $docB -> must rebind to $docB!
        $elA->addClass('in-b');
        self::assertSame(1, $docB->querySelectorAll('#b > #a.from-a.in-b')->length);
    }

    public function testAllPropertyHooksAndExtendedMutationApisStayIndexed(): void
    {
        $doc = IndexedHtmlDocument::createFromString(
            '<!DOCTYPE html><body><div id="box" class="one"><p class="old">old</p></div></body>',
        );
        $body = $doc->body;
        $box = $doc->getElementById('box');
        self::assertNotNull($body);
        self::assertNotNull($box);
        self::assertSame($doc->documentElement, $body->parentElement);

        // className & id setters
        $box->className = 'alpha beta';
        $box->id = 'box-2';
        self::assertSame(0, $doc->querySelectorAll('.one')->length);
        self::assertSame($box, $doc->querySelector('#box-2.alpha.beta'));

        // textContent & substitutedNodeValue clear child element index entries
        $box->textContent = 'plain';
        self::assertSame(0, $doc->querySelectorAll('.old')->length);
        $box->innerHTML = '<span class="tmp">t</span>';
        self::assertSame(1, $doc->querySelectorAll('.tmp')->length);
        $box->substitutedNodeValue = 'cleared';
        self::assertSame(0, $doc->querySelectorAll('.tmp')->length);

        // nodeValue on Element is null and read-only in PHP Dom\Element
        self::assertNull($box->nodeValue);
        self::assertSame('cleared', $box->textContent);

        // outerHTML replaces element and reindexes new subtree
        $box->outerHTML = '<section id="rep" class="new-sec"><em class="k">k</em></section>';
        self::assertNull($doc->getElementById('box-2'));
        $rep = $doc->getElementById('rep');
        self::assertNotNull($rep);
        self::assertSame(1, $doc->querySelectorAll('section#rep.new-sec > em.k')->length);

        // insertAdjacentElement across all 4 positions
        $pBefore = $doc->createElement('p');
        $pBefore->className = 'adj';
        $pAfter = $doc->createElement('p');
        $pAfter->className = 'adj';
        $pInFirst = $doc->createElement('i');
        $pInFirst->className = 'in';
        $pInLast = $doc->createElement('b');
        $pInLast->className = 'in';

        self::assertSame($pBefore, $rep->insertAdjacentElement(AdjacentPosition::BeforeBegin, $pBefore));
        self::assertSame($pAfter, $rep->insertAdjacentElement(AdjacentPosition::AfterEnd, $pAfter));
        self::assertSame($pInFirst, $rep->insertAdjacentElement(AdjacentPosition::AfterBegin, $pInFirst));
        self::assertSame($pInLast, $rep->insertAdjacentElement(AdjacentPosition::BeforeEnd, $pInLast));
        self::assertSame(2, $doc->querySelectorAll('p.adj')->length);
        self::assertSame(['i', 'em', 'b'], array_map(static fn(IndexedElement $e): string => $e->localName, $rep->children->toArray()));

        // insertAdjacentHTML across all 4 positions
        $rep->insertAdjacentHTML(AdjacentPosition::BeforeBegin, '<span class="h">h1</span>');
        $rep->insertAdjacentHTML(AdjacentPosition::AfterEnd, '<span class="h">h2</span>');
        $rep->insertAdjacentHTML(AdjacentPosition::AfterBegin, '<u class="h">h3</u>');
        $rep->insertAdjacentHTML(AdjacentPosition::BeforeEnd, '<u class="h">h4</u>');
        self::assertSame(4, $doc->querySelectorAll('.h')->length);

        // appendChild & removeChild
        $tail = $doc->createElement('div');
        $tail->className = 'tail';
        self::assertSame($tail, $body->appendChild($tail));
        self::assertSame(1, $doc->querySelectorAll('.tail')->length);
        self::assertSame($tail, $body->removeChild($tail));
        self::assertSame(0, $doc->querySelectorAll('.tail')->length);

        // setAttributeNS / removeAttributeNS / setAttributeNode / removeAttributeNode
        $rep->setAttributeNS(null, 'class', 'ns-cls');
        $rep->setAttributeNS(null, 'id', 'ns-id');
        self::assertSame($rep, $doc->querySelector('#ns-id.ns-cls'));
        $rep->removeAttributeNS(null, 'class');
        self::assertSame(0, $doc->querySelectorAll('.ns-cls')->length);

        $attr = $doc->document()->createAttribute('class');
        $attr->value = 'node-cls';
        $rep->setAttributeNode($attr);
        self::assertSame(1, $doc->querySelectorAll('.node-cls')->length);
        $rep->removeAttributeNode($attr);
        self::assertSame(0, $doc->querySelectorAll('.node-cls')->length);

        // cloneNode, contains, isSameNode, isEqualNode, compareDocumentPosition, __call forwarding
        $clone = $rep->cloneNode(true);
        self::assertFalse($rep->isSameNode($clone));
        self::assertTrue($rep->isEqualNode($clone));
        self::assertGreaterThan(0, $pBefore->compareDocumentPosition($pAfter));
        self::assertTrue($rep->hasAttribute('id'));
        self::assertFalse($rep->hasChildNodes() === false);

        // Non-null-namespace class does NOT overwrite HTML classList/className
        $rep->setAttributeNS('https://example.com/ns', 'x:class', 'ignored');
        self::assertSame(0, $doc->querySelectorAll('.ignored')->length);
    }

    public function testDetachedAndDocumentParentInsertAdjacentEdgeCases(): void
    {
        $doc = IndexedHtmlDocument::createFromString('<!DOCTYPE html><div id="a">1</div>');
        $detached = $doc->createElement('div');
        $child = $doc->createElement('span');

        // insertAdjacentElement(BeforeBegin|AfterEnd) on detached element returns null (per DOM spec)
        self::assertNull($detached->insertAdjacentElement(AdjacentPosition::BeforeBegin, $child));
        self::assertNull($detached->insertAdjacentElement(AdjacentPosition::AfterEnd, $child));

        // insertAdjacentHTML(BeforeBegin|AfterEnd) on detached or document-parent throws DOMException
        $threwDetached = false;
        try {
            $detached->insertAdjacentHTML(AdjacentPosition::BeforeBegin, '<p>x</p>');
        } catch (DOMException) {
            $threwDetached = true;
        }
        self::assertTrue($threwDetached);

        $htmlEl = $doc->documentElement;
        self::assertNotNull($htmlEl);
        $this->expectException(DOMException::class);
        $htmlEl->insertAdjacentHTML(AdjacentPosition::AfterEnd, '<p>x</p>');
    }

    public function testFragmentWrapAndDocumentAttrWrongDocumentThrowsDomException(): void
    {
        $doc1 = IndexedHtmlDocument::createFromString('<!DOCTYPE html><div id="a"></div>');
        $doc2 = IndexedHtmlDocument::createFromString('<!DOCTYPE html><div id="b"></div>');
        $frag = $doc1->createFragment('<p class="p">1</p>');
        $a = $doc1->getElementById('a');
        self::assertNotNull($a);

        // Fragment::wrap rejects foreign-document elements
        $foreignCaught = false;
        try {
            $frag->wrap($doc2->document()->getElementById('b') ?? $doc2->createElement('div')->element());
        } catch (InvalidArgumentException) {
            $foreignCaught = true;
        }
        self::assertTrue($foreignCaught);

        // setAttributeNode with unattached foreign Attr auto-adopts and syncs index (per WHATWG DOM)
        $foreignAttr = $doc2->document()->createAttribute('class');
        $foreignAttr->value = 'adopted-cls';
        $a->setAttributeNode($foreignAttr);
        self::assertSame(1, $doc1->querySelectorAll('.adopted-cls')->length);

        // setAttributeNode with in-use Attr from another element throws native DOMException
        $b = $doc2->getElementById('b');
        self::assertNotNull($b);
        $b->className = 'in-use';
        $inUseAttr = $b->getAttributeNode('class');
        self::assertNotNull($inUseAttr);
        $this->expectException(DOMException::class);
        $a->setAttributeNode($inUseAttr);
    }
}
