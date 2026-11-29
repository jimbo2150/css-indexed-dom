<?php

declare(strict_types=1);

namespace Jimbo2150\CssIndexedDom\Tests\Integration;

use Dom\HTMLDocument;
use DOMException;
use InvalidArgumentException;
use Jimbo2150\CssIndexedDom\IndexedHtmlDocument;
use Jimbo2150\CssIndexedDom\Internal\IndexedTreeEngine;
use PHPUnit\Framework\TestCase;

final class MutationSyncTest extends TestCase
{
    public function testClassAndAttributeMutationsKeepIndexInSyncWithoutRebuilds(): void
    {
        $doc = IndexedHtmlDocument::createFromString(
            '<!DOCTYPE html><div><p id="p1" class="a b">1</p><svg><rect id="r1" class="s"></rect></svg></div>',
        );
        $p = $doc->getElementById('p1');
        $rect = $doc->getElementById('r1');
        self::assertNotNull($p);
        self::assertNotNull($rect);

        $p->addClass('c', 'd');
        $p->removeClass('a');
        self::assertTrue($p->toggleClass('active'));
        self::assertFalse($p->toggleClass('active'));

        self::assertSame(0, $doc->querySelectorAll('.a')->length);
        self::assertSame(1, $doc->querySelectorAll('p.b.c.d')->length);

        // HTML attribute case-folding vs SVG attribute case-sensitivity
        $p->setAttribute('CLASS', 'renamed');
        $p->setAttribute('ID', 'p2');
        self::assertSame(0, $doc->querySelectorAll('.b')->length);
        self::assertSame(1, $doc->querySelectorAll('#p2.renamed')->length);

        // On SVG <rect>, uppercase CLASS does NOT alter classList / .matches()
        $rect->setAttribute('CLASS', 'ignored');
        self::assertSame(1, $doc->querySelectorAll('rect.s')->length);
        self::assertSame(0, $doc->querySelectorAll('rect.ignored')->length);

        $p->removeAttribute('class');
        self::assertTrue($p->toggleAttribute('hidden'));
        self::assertSame(0, $doc->querySelectorAll('.renamed')->length);
        self::assertSame(1, $doc->indexStats()->rebuildCount);
    }

    public function testStructuralMutationsReindexIncrementallyAndPreserveOrder(): void
    {
        $doc = IndexedHtmlDocument::createFromString(
            '<!DOCTYPE html><main id="m"><p class="n">2</p><p class="n">4</p></main>',
        );
        $main = $doc->getElementById('m');
        self::assertNotNull($main);
        $p2 = $main->firstElementChild;
        $p4 = $main->lastElementChild;
        self::assertNotNull($p2);
        self::assertNotNull($p4);

        $p1 = $doc->createElement('p');
        $p1->className = 'n';
        $p1->textContent = '1';
        $main->prepend($p1);

        $p3 = $doc->createElement('p');
        $p3->className = 'n';
        $p3->textContent = '3';
        $main->insertBefore($p3, $p4);

        $p5 = $doc->createElement('p');
        $p5->className = 'n';
        $p5->textContent = '5';
        $main->append($p5);

        $p1b = $doc->createElement('p');
        $p1b->className = 'n';
        $p1b->textContent = '1b';
        $p1->after($p1b);

        $p0 = $doc->createElement('p');
        $p0->className = 'n';
        $p0->textContent = '0';
        $p1->before($p0);

        self::assertSame(
            ['0', '1', '1b', '2', '3', '4', '5'],
            array_map(static fn($el): string => $el->textContent ?? '', $doc->querySelectorAll('p.n')->toArray()),
        );
        self::assertSame(1, $doc->indexStats()->rebuildCount);

        // Remove, replaceWith, innerHTML, and replaceChildren
        $p1b->remove();
        $p2new = $doc->createElement('p');
        $p2new->className = 'n';
        $p2new->textContent = '2-new';
        $p2->replaceWith($p2new);

        self::assertSame(
            ['0', '1', '2-new', '3', '4', '5'],
            array_map(static fn($el): string => $el->textContent ?? '', $doc->querySelectorAll('p.n')->toArray()),
        );
        self::assertSame(1, $doc->indexStats()->rebuildCount);

        $p3->innerHTML = '<span class="in">3-inner</span>';
        self::assertSame('3-inner', $doc->querySelector('p.n > span.in')?->textContent);
        self::assertSame(1, $doc->indexStats()->rebuildCount);

        $main->replaceChildren($p0);
        self::assertSame(['0'], array_map(static fn($el): string => $el->textContent ?? '', $doc->querySelectorAll('p.n')->toArray()));
        self::assertSame(1, $doc->indexStats()->rebuildCount);
    }

    public function testMovingAndUnwrappingExistingElementsAndDetachedGuards(): void
    {
        $doc = IndexedHtmlDocument::createFromString(
            '<!DOCTYPE html><div id="wrap"><section id="old"><span id="keep" class="k">kept</span></section></div><div id="other"></div>',
        );
        $wrap = $doc->getElementById('wrap');
        $old = $doc->getElementById('old');
        $keep = $doc->getElementById('keep');
        $other = $doc->getElementById('other');
        self::assertNotNull($wrap);
        self::assertNotNull($old);
        self::assertNotNull($keep);
        self::assertNotNull($other);

        // Unwrapping child out of replaced parent
        $wrap->replaceChild($keep, $old);
        self::assertSame(0, $doc->querySelectorAll('#old')->length);
        self::assertSame(1, $doc->querySelectorAll('#wrap > #keep.k')->length);
        self::assertSame(1, $doc->indexStats()->rebuildCount);

        // Detached target no-op for before/after/replaceWith must NOT unlink connected $keep or clear $frag
        $detached = $doc->createElement('div');
        $frag = $doc->createFragment('<em class="stay">stay</em>');
        $detached->before($keep, $frag);
        $detached->after($keep, $frag);
        $detached->replaceWith($keep, $frag);

        self::assertTrue($keep->isConnected);
        self::assertSame(1, $doc->querySelectorAll('#keep.k')->length);
        self::assertFalse($frag->isDirty());
        self::assertSame(1, $frag->querySelectorAll('.stay')->length);

        // Appending connected element into detached container DOES unlink it from document
        $detached->append($keep);
        self::assertFalse($keep->isConnected);
        self::assertSame(0, $doc->querySelectorAll('#keep.k')->length);
        self::assertSame(1, $doc->indexStats()->rebuildCount);

        // Re-inserting back into document re-indexes it cleanly
        $other->append($keep);
        self::assertTrue($keep->isConnected);
        self::assertSame(1, $doc->querySelectorAll('#other > #keep.k')->length);
        self::assertSame(1, $doc->indexStats()->rebuildCount);
    }

    public function testExceptionAtomicityLeavesIndexAndFragmentsUntouched(): void
    {
        $doc = IndexedHtmlDocument::createFromString('<!DOCTYPE html><div id="a"><p class="x">1</p></div>');
        $a = $doc->getElementById('a');
        self::assertNotNull($a);
        $frag = $doc->createFragment('<span class="y">ok</span>');

        $rootEl = $doc->documentElement;
        self::assertNotNull($rootEl);

        $caught = false;
        try {
            // Attempting to insert an ancestor ($rootEl) into $a throws HierarchyRequestError
            $a->append($frag, $rootEl);
        } catch (DOMException) {
            $caught = true;
        }

        self::assertTrue($caught);
        self::assertFalse($frag->isDirty());
        self::assertSame(1, $frag->querySelectorAll('.y')->length);
        self::assertSame(1, $doc->querySelectorAll('.x')->length);
    }

    public function testForeignDocumentOwnershipIsRejected(): void
    {
        $doc1 = IndexedHtmlDocument::createFromString('<!DOCTYPE html><div id="a"></div>');
        $doc2 = IndexedHtmlDocument::createFromString('<!DOCTYPE html><div id="b"></div>');
        $b = $doc2->getElementById('b');
        self::assertNotNull($b);

        $this->expectException(InvalidArgumentException::class);
        $doc1->append($b);
    }

    public function testConsecutiveAppendsAndPrependsDoNotExhaustGapOrTriggerRebuilds(): void
    {
        $doc = IndexedHtmlDocument::createFromString('<!DOCTYPE html><main id="list"></main>');
        $list = $doc->getElementById('list');
        self::assertNotNull($list);

        for ($i = 0; $i < 200; $i++) {
            $frag = $doc->createFragment('<div class="row"><span class="a">a' . $i . '</span></div>');
            $list->append($frag);
        }
        self::assertSame(1, $doc->indexStats()->rebuildCount);
        self::assertSame(200, $doc->querySelectorAll('.row')->length);

        for ($i = 0; $i < 200; $i++) {
            $frag = $doc->createFragment('<div class="row"><span class="p">p' . $i . '</span></div>');
            $list->prepend($frag);
        }
        self::assertSame(1, $doc->indexStats()->rebuildCount);
        $actualRows = $doc->querySelectorAll('.row');
        $nativeRows = $doc->document()->querySelectorAll('.row');
        self::assertSame(400, $actualRows->length);
        self::assertSame($nativeRows->length, $actualRows->length);
        foreach ($nativeRows as $idx => $nativeEl) {
            self::assertSame($nativeEl, $actualRows->item($idx)?->element());
        }
        self::assertSame('p199', $doc->querySelector('main#list > .row:first-child span')?->textContent);
        self::assertSame('a199', $doc->querySelector('main#list > .row:last-child span')?->textContent);
    }

    public function testSingleBucketNodeListCacheInvalidatesOnAllMutationPaths(): void
    {
        $doc = IndexedHtmlDocument::createFromString('<!DOCTYPE html><div id="x" class="tag">1</div>');
        $x = $doc->getElementById('x');
        self::assertNotNull($x);

        $beforeClass = $doc->querySelectorAll('.tag');
        $beforeTag = $doc->querySelectorAll('div');
        $beforeId = $doc->querySelectorAll('#x');
        self::assertSame(1, $beforeClass->length);
        self::assertSame(1, $beforeTag->length);
        self::assertSame(1, $beforeId->length);

        // Class mutation invalidates .tag cache while leaving prior snapshot immutable
        $x->removeClass('tag');
        self::assertSame(0, $doc->querySelectorAll('.tag')->length);
        self::assertSame(1, $beforeClass->length);

        $x->addClass('tag');
        self::assertSame(1, $doc->querySelectorAll('.tag')->length);

        // ID mutation invalidates #x and #y caches
        $x->setAttribute('id', 'y');
        self::assertSame(0, $doc->querySelectorAll('#x')->length);
        self::assertSame(1, $doc->querySelectorAll('#y')->length);

        // Append & remove invalidate tag/class/id caches
        $newDiv = $doc->createElement('div');
        $newDiv->className = 'tag';
        $x->append($newDiv);
        self::assertSame(2, $doc->querySelectorAll('div')->length);
        self::assertSame(2, $doc->querySelectorAll('.tag')->length);

        $newDiv->remove();
        self::assertSame(1, $doc->querySelectorAll('div')->length);
        self::assertSame(1, $doc->querySelectorAll('.tag')->length);
    }

    public function testNumericClassesToggleForceAndIdAttributeRemovalSyncCleanly(): void
    {
        $doc = IndexedHtmlDocument::createFromString('<!DOCTYPE html><div id="p" class="404">x</div>');
        $p = $doc->getElementById('p');
        self::assertNotNull($p);

        $p->addClass('500');
        self::assertSame($p, $doc->querySelector('.\34 04'));
        self::assertSame($p, $doc->querySelector('.\35 00'));

        $p->removeClass('404');
        self::assertNull($doc->querySelector('.\34 04'));
        self::assertSame($p, $doc->querySelector('.\35 00'));

        $p->setAttribute('class', '123');
        self::assertNull($doc->querySelector('.\35 00'));
        self::assertSame($p, $doc->querySelector('.\31 23'));

        // Forced toggleClass(true / false)
        self::assertTrue($p->toggleClass('forced', true));
        self::assertTrue($p->toggleClass('forced', true));
        self::assertSame(1, $doc->querySelectorAll('.forced')->length);
        self::assertFalse($p->toggleClass('forced', false));
        self::assertFalse($p->toggleClass('forced', false));
        self::assertSame(0, $doc->querySelectorAll('.forced')->length);

        // removeAttribute('id') & toggleAttribute('class'|'id')
        $p->removeAttribute('id');
        self::assertNull($doc->getElementById('p'));
        self::assertNull($doc->querySelector('#p'));

        self::assertFalse($p->toggleAttribute('class', false));
        self::assertSame(0, $doc->querySelectorAll('.\31 23')->length);

        self::assertTrue($p->toggleAttribute('id', true));
        $p->setAttribute('id', 'restored');
        self::assertSame($p, $doc->getElementById('restored'));
        self::assertFalse($p->toggleAttribute('id'));
        self::assertNull($doc->getElementById('restored'));
    }

    public function testRawFragmentAppendedToDocumentInvalidatesFragmentWrapperCleanly(): void
    {
        $doc = IndexedHtmlDocument::createFromString('<!DOCTYPE html><div id="host"></div>');
        $host = $doc->getElementById('host');
        self::assertNotNull($host);

        $frag = $doc->createFragment('<p class="old">old</p>');
        self::assertFalse($frag->isDirty());
        self::assertSame(1, $frag->querySelectorAll('.old')->length);

        // Appending raw Dom\DocumentFragment via IndexedElement invalidates the IndexedDocumentFragment too
        $host->append($frag->fragment());
        self::assertTrue($frag->isDirty());
        self::assertSame(0, $frag->querySelectorAll('.old')->length);
        self::assertSame(1, $doc->querySelectorAll('#host > p.old')->length);

        // Exception atomicity: failed mutation leaves fragment clean
        $fragC = $doc->createFragment('<div class="safe">safe</div>');
        $safe = $fragC->querySelector('.safe');
        self::assertNotNull($safe);
        $caught = false;
        try {
            $fragC->append($fragC->fragment());
        } catch (DOMException) {
            $caught = true;
        }
        self::assertTrue($caught);
        self::assertFalse($fragC->isDirty());
        self::assertSame($safe, $fragC->querySelector('.safe'));
    }

    public function testSetInnerHtmlSelfAnchoredMovesAndTextCommentReferences(): void
    {
        $doc = IndexedHtmlDocument::createFromString(
            '<!DOCTYPE html><main id="m"><section id="s1" class="box"><p class="k">1</p></section><section id="s2" class="box"><p class="k">2</p></section><section id="s3" class="box"><p class="k">3</p></section></main>',
        );
        $main = $doc->getElementById('m');
        $s1 = $doc->getElementById('s1');
        $s2 = $doc->getElementById('s2');
        $s3 = $doc->getElementById('s3');
        self::assertNotNull($main);
        self::assertNotNull($s1);
        self::assertNotNull($s2);
        self::assertNotNull($s3);

        // Self-anchored no-op/reinsert moves preserve index order and scoped queries
        $s1->before($s1);
        $s2->after($s2);
        $main->insertBefore($s3, $s3);
        $s2->replaceWith($s2);

        // Reorder connected subtrees: move s3 before s1
        $s1->before($s3);
        self::assertSame(['3', '1', '2'], array_map(static fn($el): string => $el->textContent ?? '', $doc->querySelectorAll('#m > section > p.k')->toArray()));
        self::assertSame('3', $s3->querySelector('p.k')?->textContent);

        // Text/Comment/string args & reference nodes
        $comment = $doc->document()->createComment('marker');
        $text = $doc->document()->createTextNode('txt');
        $main->insertBefore($comment, $s1);
        $main->insertBefore($text, $comment);
        $main->append('plain-text');
        $inserted = $doc->createElement('section');
        $inserted->className = 'via-comment';
        $inserted->textContent = 'mid';
        $main->insertBefore($inserted, $comment);
        self::assertSame('mid', $doc->querySelector('.via-comment')?->textContent);
        $main->replaceChild($doc->document()->createComment('replaced'), $text);

        // innerHTML replacing existing nested element children, then clearing to '', then on detached element
        $s1->innerHTML = '<div class="fresh"><span class="inner">updated</span></div>';
        self::assertSame(1, $doc->querySelectorAll('#s1 .inner')->length);
        self::assertSame('updated', $s1->querySelector('span.inner')?->textContent);

        $s1->innerHTML = '';
        self::assertSame(0, $doc->querySelectorAll('#s1 *')->length);

        $detached = $doc->createElement('div');
        $detached->innerHTML = '<span class="detached">no-index</span>';
        self::assertSame(0, $doc->querySelectorAll('.detached')->length);
        self::assertSame(1, $doc->indexStats()->rebuildCount);
    }

    public function testDocumentRootCommentMutationSkipsRebuildWhileStrideExhaustionAndLazyStayAccurate(): void
    {
        $doc = IndexedHtmlDocument::createFromString('<!DOCTYPE html><main id="m"><p class="n">1</p><p class="n">9</p></main>');
        $comment = $doc->document()->createComment('top-level');
        $doc->append($comment);
        self::assertSame(1, $doc->indexStats()->rebuildCount);

        // End-to-end IndexedTreeEngine gap exhaustion triggers automatic rebuild cleanly
        $tinyDoc = HTMLDocument::createFromString('<!DOCTYPE html><div id="r"><p class="x">1</p><p class="x">9</p></div>');
        $engine = new IndexedTreeEngine($tinyDoc, $tinyDoc, lazyIndex: false, stride: 8);
        $rootDiv = $engine->getElementById('r');
        self::assertNotNull($rootDiv);
        $lastP = $rootDiv->lastElementChild;
        self::assertNotNull($lastP);

        for ($i = 0; $i < 6; $i++) {
            $p = $tinyDoc->createElement('p');
            $p->className = 'x';
            $p->textContent = (string) ($i + 2);
            $engine->insertBefore($rootDiv, $p, $lastP);
        }
        self::assertGreaterThan(1, $engine->indexStats()->rebuildCount);
        self::assertSame(8, $engine->querySelectorAll('.x')->length);

        // Lazy mode mutations do not trigger premature index builds
        $lazy = IndexedHtmlDocument::createFromString('<!DOCTYPE html><div id="l" class="a">1</div>', lazyIndex: true);
        $el = $lazy->getElementById('l');
        self::assertNotNull($el);
        $el->addClass('b');
        $el->setAttribute('id', 'l2');
        $el->append($lazy->createElement('span'));
        $el->innerHTML = '<em class="k">ok</em>';
        self::assertTrue($lazy->isDirty());
        self::assertSame(0, $lazy->indexStats()->rebuildCount);
        self::assertSame('ok', $lazy->querySelector('#l2.a.b > em.k')?->textContent);
        self::assertSame(1, $lazy->indexStats()->rebuildCount);
    }

    public function testForeignDocumentOwnershipIsRejectedAcrossMutationMethods(): void
    {
        $doc1 = IndexedHtmlDocument::createFromString('<!DOCTYPE html><div id="a"><span id="child"></span></div>');
        $doc2 = IndexedHtmlDocument::createFromString('<!DOCTYPE html><div id="b"><span id="fchild"></span></div>');

        $a = $doc1->getElementById('a');
        $child = $doc1->getElementById('child');
        $b = $doc2->getElementById('b');
        $fChild = $doc2->getElementById('fchild');
        self::assertNotNull($a);
        self::assertNotNull($child);
        self::assertNotNull($b);
        self::assertNotNull($fChild);
        $foreignFrag = $doc2->createFragment('<p>x</p>');

        $cases = [
            static fn() => $doc1->append($foreignFrag),
            static fn() => $doc1->append($b),
            static fn() => $doc1->wrap($b->element()),
            static fn() => $a->append($foreignFrag),
            static fn() => $a->insertBefore($doc1->createElement('i'), $fChild),
            static fn() => $a->replaceChild($foreignFrag, $child),
        ];

        foreach ($cases as $idx => $call) {
            $threw = false;
            try {
                $call();
            } catch (InvalidArgumentException) {
                $threw = true;
            }
            self::assertTrue($threw, "Expected InvalidArgumentException for case #$idx");
        }
    }

    public function testHybridNativeIncrementalMutationsPreserveOrderWithoutRebuild(): void
    {
        $doc = IndexedHtmlDocument::createFromString(
            '<!DOCTYPE html><body><main id="m"><div class="a">mid-a</div><p data-x="1">mid-x</p></main></body>',
        );
        $main = $doc->getElementById('m');
        self::assertNotNull($main);

        $preA = $doc->createElement('span');
        $preA->className = 'a';
        $preA->textContent = 'pre-a';
        $preX = $doc->createElement('b');
        $preX->setAttribute('data-x', '1');
        $preX->textContent = 'pre-x';
        $main->prepend($preX, $preA);

        $frag = $doc->createFragment('<em data-x="1">frag-x</em><i class="a">frag-a</i>');
        $main->append($frag);

        $mid = $doc->querySelector('div.a');
        self::assertNotNull($mid);
        $mid->addClass('b');
        $mid->remove();

        self::assertSame(1, $doc->indexStats()->rebuildCount);

        foreach ([':is(.a, [data-x])', '.a, [data-x]'] as $sel) {
            $expected = $doc->document()->querySelectorAll($sel);
            $actual = $doc->querySelectorAll($sel);
            self::assertSame(count($expected), $actual->length, $sel);
            foreach ($expected as $i => $el) {
                self::assertSame($el, $actual->item($i)?->element(), $sel);
            }
        }
    }
}
