<?php

declare(strict_types=1);

namespace Jimbo2150\CssIndexedDom\Tests\Integration;

use Dom\AdjacentPosition;
use Dom\HTMLDocument;
use Dom\Node;
use DOMException;
use Error;
use InvalidArgumentException;
use Jimbo2150\CssIndexedDom\IndexedElement;
use Jimbo2150\CssIndexedDom\IndexedHtmlDocument;
use Jimbo2150\CssIndexedDom\IndexedTokenList;
use Jimbo2150\CssIndexedDom\ParentNode;
use PHPUnit\Framework\TestCase;
use WeakReference;

use const Dom\NO_MODIFICATION_ALLOWED_ERR;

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
        $firstA = $s1->querySelector('.a');
        self::assertNotNull($firstA);
        self::assertSame('1', $firstA->textContent);
        self::assertSame('s1', $firstA->closest('section')?->id);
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
        $b->append($adopted);

        // $elA was originally owned by $docA, now adopted and connected in $docB -> must rebind to $docB!
        $elA->addClass('in-b');
        self::assertSame(1, $docB->querySelectorAll('#b > #a.from-a.in-b')->length);

        // Detached adoptNode() into indexed $docA also rebinds without needing append() first
        $detachedAdopt = $docA->document()->createElement('div');
        $detachedWrapped = $docA->wrap($detachedAdopt);
        $docB->document()->adoptNode($detachedAdopt);
        $detachedWrapped->addClass('detached-in-b');
        self::assertSame('detached-in-b', $detachedWrapped->className);
        self::assertSame(0, $docA->querySelectorAll('.detached-in-b')->length);

        // Adopting into unindexed native Dom\HTMLDocument must NOT leak foreign elements into $docA's WeakMap
        $unindexedNative = HTMLDocument::createFromString('<!DOCTYPE html><body><span class="nat">n</span></body>');
        $unindexedNative->adoptNode($detachedWrapped->element());
        $unindexedNative->body?->append($detachedWrapped->element());
        $parentInNative = $detachedWrapped->parentElement;
        self::assertNotNull($parentInNative);
        self::assertSame($unindexedNative, $parentInNative->ownerDocument);
        $parentInNative->setAttribute('id', 'nat-body');
        self::assertNull($docA->getElementById('nat-body'));
    }

    public function testTemporaryDuplicateFromDocumentGcDoesNotBreakLiveEngineRegistry(): void
    {
        $doc = IndexedHtmlDocument::createFromString('<!DOCTYPE html><main id="m"><div id="el" class="live">1</div></main>');
        $frag = $doc->createFragment('<span id="f" class="fcls">f</span>');
        $el = $doc->getElementById('el');
        self::assertNotNull($el);

        // Create and drop a temporary duplicate facade over $doc->document()
        $temp = IndexedHtmlDocument::fromDocument($doc->document());
        unset($temp);
        gc_collect_cycles();

        // Moving $el from $doc into $frag still cleans up $doc's index!
        $frag->append($el);
        self::assertSame(0, $doc->querySelectorAll('#el.live')->length);
        self::assertSame(1, $frag->querySelectorAll('#el.live')->length);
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

        // cloneNode, contains, isSameNode, isEqualNode, compareDocumentPosition, utility methods & __call/__get/__isset
        $clone = $rep->cloneNode(true);
        self::assertFalse($rep->isSameNode($clone));
        self::assertTrue($rep->isEqualNode($clone));
        self::assertNotSame(0, $pBefore->compareDocumentPosition($pAfter) & Node::DOCUMENT_POSITION_FOLLOWING);
        self::assertTrue($rep->hasAttribute('id'));
        self::assertTrue($rep->hasChildNodes());
        self::assertSame('ns-id', $rep->getAttribute('id'));
        self::assertTrue($rep->hasAttributes());
        self::assertContains('id', $rep->getAttributeNames());
        self::assertSame($rep->element()->getNodePath(), $rep->getNodePath());
        $rep->insertAdjacentText(AdjacentPosition::BeforeEnd, 'txt');
        $rep->normalize();
        self::assertTrue($rep->contains($rep->firstChild));
        self::assertFalse($rep->contains($doc));
        self::assertFalse($rep->contains(null));

        // Genuine __call / __get / __isset forwarding + __set Error guard
        self::assertSame(1, $body->getElementsByTagName('section')->length);
        self::assertSame($doc->document(), $rep->getRootNode());
        self::assertSame($body->element()->getLineNo(), $body->getLineNo());
        self::assertFalse(isset($rep->nonExistentMagicProp));
        self::assertSame('SECTION', $rep->__get('tagName'));
        self::assertSame('SECTION', $rep->tagName);

        // Non-null-namespace class/id does NOT overwrite HTML classList/id
        $rep->setAttributeNS('https://example.com/ns', 'x:class', 'ignored');
        $rep->setAttributeNS('https://example.com/ns', 'x:id', 'ignored-id');
        self::assertSame(0, $doc->querySelectorAll('.ignored')->length);
        self::assertNull($doc->getElementById('ignored-id'));
        self::assertSame('ignored', $rep->getAttributeNS('https://example.com/ns', 'class'));
        self::assertTrue($rep->hasAttributeNS('https://example.com/ns', 'class'));
        self::assertNotNull($rep->getAttributeNodeNS('https://example.com/ns', 'class'));
        $rep->removeAttributeNS('https://example.com/ns', 'class');

        // setAttributeNodeNS, removeAttributeNS(null, 'id'), id Attr add/remove
        $nsAttr = $doc->document()->createAttributeNS(null, 'class');
        $nsAttr->value = 'ns-attr-cls';
        $rep->setAttributeNodeNS($nsAttr);
        self::assertSame(1, $doc->querySelectorAll('.ns-attr-cls')->length);
        $rep->removeAttributeNS(null, 'id');
        self::assertNull($doc->getElementById('ns-id'));
        $idAttr = $doc->document()->createAttribute('id');
        $idAttr->value = 'id-node';
        $rep->setAttributeNode($idAttr);
        self::assertSame($rep, $doc->getElementById('id-node'));
        $rep->removeAttributeNode($idAttr);
        self::assertNull($doc->getElementById('id-node'));

        // Remaining navigation & DOM metadata hooks
        self::assertSame('section', $rep->localName);
        self::assertSame('http://www.w3.org/1999/xhtml', $rep->namespaceURI);
        self::assertNull($rep->prefix);
        self::assertSame('SECTION', $rep->nodeName);
        self::assertSame(XML_ELEMENT_NODE, $rep->nodeType);
        self::assertSame($rep->element()->attributes->length, $rep->attributes->length);
        self::assertSame('about:blank', $rep->baseURI);
        self::assertSame($doc->document(), $rep->ownerDocument);
        self::assertSame($body->element(), $rep->parentNode);
        self::assertNotNull($rep->lastChild);
        self::assertNotNull($pAfter->previousSibling);
        self::assertNotNull($pBefore->nextSibling);
        self::assertGreaterThan(0, $rep->childNodes->length);
        self::assertSame($pAfter, $rep->nextElementSibling?->nextElementSibling);
        self::assertSame($pBefore, $rep->previousElementSibling?->previousElementSibling);
        self::assertSame('ns-attr-cls', $rep->className);
        self::assertSame($rep->element()->innerHTML, $rep->innerHTML);
        self::assertSame($doc->saveHtml($rep), $rep->outerHTML);
        self::assertSame($rep->element()->substitutedNodeValue, $rep->substitutedNodeValue);
    }

    public function testRenameAndSetIdAttributeKeepIndexAndGetElementByIdSynchronized(): void
    {
        $doc = IndexedHtmlDocument::createFromString(
            '<!DOCTYPE html><body><div id="target" data-key="k1" class="box">hi</div><svg><rect id="r1"/></svg></body>',
        );
        $el = $doc->getElementById('target');
        $rect = $doc->getElementById('r1');
        self::assertNotNull($el);
        self::assertNotNull($rect);

        // HTML -> HTML rename updates tag buckets without ghost entries
        $el->rename('http://www.w3.org/1999/xhtml', 'section');
        self::assertSame(0, $doc->querySelectorAll('div')->length);
        self::assertSame($el, $doc->querySelector('section#target.box'));

        // Cross-namespace HTML -> SVG rename throws native DOMException atomically without corrupting index
        $threwNsMove = false;
        try {
            $el->rename('http://www.w3.org/2000/svg', 'g');
        } catch (DOMException) {
            $threwNsMove = true;
        }
        self::assertTrue($threwNsMove);
        self::assertSame($el, $doc->querySelector('section#target.box'));

        // SVG -> SVG rename (foreign case-sensitive) and SVG -> null namespace rename
        $rect->rename('http://www.w3.org/2000/svg', 'linearGradient');
        self::assertSame(0, $doc->querySelectorAll('rect')->length);
        self::assertSame($rect, $doc->querySelector('linearGradient#r1'));
        self::assertNull($doc->querySelector('lineargradient'));

        $rect->rename(null, 'CustomTag');
        self::assertSame(0, $doc->querySelectorAll('linearGradient')->length);
        self::assertSame($rect, $doc->querySelector('CustomTag#r1'));

        // Removing renamed elements leaves zero ghost entries
        $el->remove();
        self::assertNull($doc->querySelector('section'));
        self::assertNull($doc->querySelector('div'));

        // setIdAttribute / setIdAttributeNS / setIdAttributeNode each sync getElementById() independently (including lazy mode CSS #id parity)
        $docAttr = IndexedHtmlDocument::createFromString('<!DOCTYPE html><body><svg><rect data-alt="alt-1"/></svg></body>');
        $rectAttr = $docAttr->querySelector('rect');
        self::assertNotNull($rectAttr);
        $rectAttr->setIdAttribute('data-alt', true);
        self::assertSame($rectAttr, $docAttr->getElementById('alt-1'));
        self::assertNull($docAttr->querySelector('#alt-1'));
        $docAttr->invalidate();
        self::assertSame($rectAttr, $docAttr->getElementById('alt-1'));
        self::assertNull($docAttr->querySelector('#alt-1'));
        $rectAttr->setIdAttribute('data-alt', false);
        self::assertNull($docAttr->getElementById('alt-1'));

        $docNs = IndexedHtmlDocument::createFromString('<!DOCTYPE html><body><svg><rect/></svg></body>');
        $rectNs = $docNs->querySelector('rect');
        self::assertNotNull($rectNs);
        $rectNs->setAttributeNS('https://example.com/ns', 'x:data-ns', 'ns-1');
        $rectNs->setIdAttributeNS('https://example.com/ns', 'data-ns', true);
        self::assertSame($rectNs, $docNs->getElementById('ns-1'));
        self::assertNull($docNs->querySelector('#ns-1'));

        $docNode = IndexedHtmlDocument::createFromString('<!DOCTYPE html><body><svg><rect/></svg></body>');
        $rectNode = $docNode->querySelector('rect');
        self::assertNotNull($rectNode);
        $attr = $docNode->document()->createAttribute('data-node');
        $attr->value = 'node-1';
        $rectNode->setAttributeNode($attr);
        $rectNode->setIdAttributeNode($attr, true);
        self::assertSame($rectNode, $docNode->getElementById('node-1'));
        self::assertNull($docNode->querySelector('#node-1'));

        $rect->remove();
        self::assertNull($doc->querySelector('CustomTag'));
    }

    public function testIndexedTokenListFullContract(): void
    {
        $doc = IndexedHtmlDocument::createFromString('<!DOCTYPE html><div id="t" class="a b"></div>');
        $t = $doc->getElementById('t');
        self::assertNotNull($t);

        $list = $t->classList;
        self::assertSame(2, $list->length);
        self::assertCount(2, $list);
        self::assertSame('a b', $list->value);
        self::assertSame('a', $list->item(0));
        self::assertNull($list->item(9));
        self::assertTrue($list->contains('b'));
        self::assertFalse($list->contains('missing'));

        $list->remove('a');
        self::assertSame(0, $doc->querySelectorAll('.a')->length);
        self::assertTrue($list->toggle('c'));
        self::assertSame(1, $doc->querySelectorAll('.c')->length);
        self::assertFalse($list->toggle('c', false));
        self::assertSame(0, $doc->querySelectorAll('.c')->length);
        self::assertFalse($list->replace('missing', 'z'));
        self::assertTrue($list->replace('b', 'x'));
        self::assertSame(['x'], iterator_to_array($list));
        $threwSupports = false;
        try {
            $list->supports('any');
        } catch (\TypeError $e) {
            $threwSupports = true;
            self::assertStringContainsString('does not define any supported tokens', $e->getMessage());
        }
        self::assertTrue($threwSupports);
    }

    public function testOuterHtmlAndInsertAdjacentAdvancedEdgeCases(): void
    {
        $doc = IndexedHtmlDocument::createFromString('<!DOCTYPE html><body><main id="m"><p id="p1" class="c">1</p><p id="p2" class="c">2</p></main></body>');
        $main = $doc->getElementById('m');
        $p1 = $doc->getElementById('p1');
        $p2 = $doc->getElementById('p2');
        self::assertNotNull($main);
        self::assertNotNull($p1);
        self::assertNotNull($p2);

        // outerHTML detached no-op & documentElement DOMException
        $detached = $doc->createElement('div');
        $detached->outerHTML = '<span>ignored</span>';
        self::assertSame(0, $doc->querySelectorAll('span')->length);

        $docRootEl = $doc->documentElement;
        self::assertNotNull($docRootEl);
        $threwDocOuter = false;
        try {
            $docRootEl->outerHTML = '<html></html>';
        } catch (DOMException) {
            $threwDocOuter = true;
        }
        self::assertTrue($threwDocOuter);

        // outerHTML multi-sibling replacement & empty deletion
        $p1->outerHTML = '<span class="rep">a</span><span class="rep">b</span>';
        self::assertNull($doc->getElementById('p1'));
        self::assertSame(2, $doc->querySelectorAll('#m > span.rep')->length);
        $p2->outerHTML = '';
        self::assertNull($doc->getElementById('p2'));

        // insertAdjacentElement connected reorder, self-move, AfterBegin exception, and cross-tree fragment move
        $spans = $doc->querySelectorAll('#m > span.rep');
        $s0 = $spans->item(0);
        $s1 = $spans->item(1);
        self::assertNotNull($s0);
        self::assertNotNull($s1);
        self::assertSame($s0, $s0->insertAdjacentElement(AdjacentPosition::AfterEnd, $s0));
        self::assertSame($s0, $s0->insertAdjacentElement(AdjacentPosition::BeforeBegin, $s0));
        $s0->insertAdjacentElement(AdjacentPosition::BeforeBegin, $s1);
        self::assertSame([$s1, $s0], $main->children->toArray());

        // Fragment root outerHTML, insertAdjacentElement, and insertAdjacentHTML
        $frag = $doc->createFragment('<div id="f1" class="f">1</div><div id="f2" class="f">2</div>');
        $f1 = $frag->querySelector('#f1');
        $f2 = $frag->querySelector('#f2');
        self::assertNotNull($f1);
        self::assertNotNull($f2);

        $f1->insertAdjacentHTML(AdjacentPosition::BeforeBegin, '<em class="adj-f">pre</em>');
        $f2->insertAdjacentHTML(AdjacentPosition::AfterEnd, '<em class="adj-f">post</em>');
        self::assertSame(2, $frag->querySelectorAll('.adj-f')->length);

        $f1->outerHTML = '<section class="f-new">new</section>';
        self::assertNull($frag->querySelector('#f1'));
        self::assertSame(1, $frag->querySelectorAll('section.f-new')->length);

        // Cross-tree move via insertAdjacentElement ($frag -> $doc)
        $s0->insertAdjacentElement(AdjacentPosition::AfterEnd, $f2);
        self::assertNull($frag->querySelector('#f2'));
        self::assertSame(1, $doc->querySelectorAll('#m > #f2.f')->length);

        // Self-nested insertAdjacentElement throws DOMException
        $threwSelfInside = false;
        try {
            $s0->insertAdjacentElement(AdjacentPosition::AfterBegin, $s0);
        } catch (DOMException) {
            $threwSelfInside = true;
        }
        self::assertTrue($threwSelfInside);

        // Writing unknown property via __set throws Error
        $this->expectException(Error::class);
        $prop = 'unknownCustomProp';
        /** @phpstan-ignore property.notFound */
        $main->{$prop} = 123;
    }

    public function testUnknownPseudoInsideZeroCandidateIsStillThrowsDomExceptionOnce(): void
    {
        $doc = IndexedHtmlDocument::createFromString('<!DOCTYPE html><div class="exists">1</div>');

        $this->expectException(DOMException::class);
        $doc->querySelectorAll('.missing:is(.a:bad-pseudo, .b:bad-pseudo)');
    }

    public function testTier2MultiBranchDeduplicatesOverlappingCandidatesAndValidZeroCandidateProbes(): void
    {
        $doc = IndexedHtmlDocument::createFromString(
            '<!DOCTYPE html><main><div id="both" class="a b"></div><span id="only-b" class="b"></span></main>',
        );

        $overlap = $doc->querySelectorAll('main > :is(.a, .b)');
        $nativeOverlap = $doc->document()->querySelectorAll('main > :is(.a, .b)');
        self::assertSame(2, $overlap->length);
        self::assertCount($nativeOverlap->length, $overlap);
        self::assertSame('both', $overlap[0]?->id);
        self::assertSame('only-b', $overlap[1]?->id);

        $zeroCandidateShared = $doc->querySelectorAll('.missing-a[data-x], .missing-b[data-x], main > :is(.missing-a, .a)');
        self::assertSame(1, $zeroCandidateShared->length);
        self::assertSame('both', $zeroCandidateShared[0]?->id);
    }

    public function testDetachedAndDocumentParentInsertAdjacentEdgeCases(): void
    {
        $doc = IndexedHtmlDocument::createFromString('<!DOCTYPE html><div id="a">1</div>');
        $detached = $doc->createElement('div');
        $child = $doc->createElement('span');

        // insertAdjacentElement(BeforeBegin|AfterEnd) on detached element returns null (per DOM spec)
        self::assertNull($detached->insertAdjacentElement(AdjacentPosition::BeforeBegin, $child));
        self::assertNull($detached->insertAdjacentElement(AdjacentPosition::AfterEnd, $child));

        // insertAdjacentHTML(BeforeBegin|AfterEnd) on detached (even with empty string) throws NO_MODIFICATION_ALLOWED_ERR
        foreach (['<p>x</p>', ''] as $html) {
            $threwDetached = false;
            try {
                $detached->insertAdjacentHTML(AdjacentPosition::BeforeBegin, $html);
            } catch (DOMException $e) {
                $threwDetached = true;
                self::assertSame(NO_MODIFICATION_ALLOWED_ERR, $e->getCode());
            }
            self::assertTrue($threwDetached);
        }

        // Detached AfterBegin succeeds
        $detached->insertAdjacentHTML(AdjacentPosition::AfterBegin, '<p class="det-child">ok</p>');
        self::assertSame('ok', $detached->querySelector('.det-child')?->textContent);

        $htmlEl = $doc->documentElement;
        self::assertNotNull($htmlEl);
        $threwHtml = false;
        try {
            $htmlEl->insertAdjacentHTML(AdjacentPosition::AfterEnd, '<p>x</p>');
        } catch (DOMException $e) {
            $threwHtml = true;
            self::assertSame(NO_MODIFICATION_ALLOWED_ERR, $e->getCode());
        }
        self::assertTrue($threwHtml);
    }

    public function testInsertAdjacentHtmlContextParsingAndEmptyNoOp(): void
    {
        $doc = IndexedHtmlDocument::createFromString(
            '<!DOCTYPE html><table id="tb"><tbody><tr id="r"><td>1</td></tr></tbody></table>'
            . '<svg id="s"></svg><textarea id="ta"></textarea><template id="tpl"></template>',
        );

        $row = $doc->getElementById('r');
        $svg = $doc->getElementById('s');
        $textarea = $doc->getElementById('ta');
        $template = $doc->getElementById('tpl');
        $htmlEl = $doc->documentElement;
        self::assertNotNull($row);
        self::assertNotNull($svg);
        self::assertNotNull($textarea);
        self::assertNotNull($template);
        self::assertNotNull($htmlEl);

        // Table row sibling and child insertion preserve table structure and index
        $row->insertAdjacentHTML(AdjacentPosition::BeforeBegin, '<tr><td class="cell">0</td></tr>');
        $row->insertAdjacentHTML(AdjacentPosition::BeforeEnd, '<td class="cell">2</td>');
        self::assertSame(2, $doc->querySelectorAll('#tb .cell')->length);
        self::assertSame('0', $doc->querySelector('#tb tr:first-child > .cell')?->textContent);
        self::assertSame('2', $row->querySelector('.cell')?->textContent);

        // SVG context preserves SVG namespace and indexes foreign tag
        $svg->insertAdjacentHTML(AdjacentPosition::AfterBegin, '<rect class="shape" width="10"/>');
        $rect = $doc->querySelector('rect.shape');
        self::assertNotNull($rect);
        self::assertSame('http://www.w3.org/2000/svg', $rect->element()->namespaceURI);

        // Textarea parses markup as text rather than elements
        $textarea->insertAdjacentHTML(AdjacentPosition::BeforeEnd, '<b>raw</b>');
        self::assertNull($textarea->querySelector('b'));
        self::assertSame(0, $textarea->childElementCount);
        self::assertSame('<b>raw</b>', $textarea->textContent);

        // Template context uses body fallback on PHP 8.4+ so children are directly accessible
        $template->insertAdjacentHTML(AdjacentPosition::BeforeEnd, '<p class="tcell">x</p>');
        self::assertSame(1, $template->element()->childNodes->length);
        self::assertSame('p', $template->element()->firstElementChild?->localName);

        // Document element AfterBegin uses body context and indexes inserted element
        $htmlEl->insertAdjacentHTML(AdjacentPosition::AfterBegin, '<div class="in-html">top</div>');
        self::assertSame('top', $doc->querySelector('html > .in-html')?->textContent);

        // Empty string is a no-op preserving index counts
        $beforeCount = $doc->indexStats()->elementCount;
        $row->insertAdjacentHTML(AdjacentPosition::AfterEnd, '');
        self::assertSame($beforeCount, $doc->indexStats()->elementCount);

        // outerHTML on table row uses parent tbody context; 0-node markup removes element cleanly
        $row->outerHTML = '<tr id="r2"><td class="cell">replaced</td></tr>';
        self::assertNull($doc->getElementById('r'));
        self::assertSame('replaced', $doc->querySelector('#r2 > .cell')?->textContent);
        $r2 = $doc->getElementById('r2');
        self::assertNotNull($r2);
        $r2->outerHTML = '</div>';
        self::assertNull($doc->getElementById('r2'));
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
        $bForeign = $doc2->getElementById('b');
        self::assertNotNull($bForeign);
        try {
            $frag->wrap($bForeign->element());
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
        $bAttr = $doc2->getElementById('b');
        self::assertNotNull($bAttr);
        $bAttr->className = 'in-use';
        $inUseAttr = $bAttr->getAttributeNode('class');
        self::assertNotNull($inUseAttr);
        $this->expectException(DOMException::class);
        $a->setAttributeNode($inUseAttr);
    }
}
