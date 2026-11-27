<?php

declare(strict_types=1);

namespace Jimbo2150\CssIndexedDom\Tests\Integration;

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

        $doc->addClass($p, 'c', 'd');
        $doc->removeClass($p, 'a');
        self::assertTrue($doc->toggleClass($p, 'active'));
        self::assertFalse($doc->toggleClass($p, 'active'));

        self::assertSame(0, $doc->querySelectorAll('.a')->length);
        self::assertSame(1, $doc->querySelectorAll('p.b.c.d')->length);

        // HTML attribute case-folding vs SVG attribute case-sensitivity
        $doc->setAttribute($p, 'CLASS', 'renamed');
        $doc->setAttribute($p, 'ID', 'p2');
        self::assertSame(0, $doc->querySelectorAll('.b')->length);
        self::assertSame(1, $doc->querySelectorAll('#p2.renamed')->length);

        // On SVG <rect>, uppercase CLASS does NOT alter classList / .matches()
        $doc->setAttribute($rect, 'CLASS', 'ignored');
        self::assertSame(1, $doc->querySelectorAll('rect.s')->length);
        self::assertSame(0, $doc->querySelectorAll('rect.ignored')->length);

        $doc->removeAttribute($p, 'class');
        self::assertTrue($doc->toggleAttribute($p, 'hidden'));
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

        $p1 = $doc->document()->createElement('p');
        $p1->className = 'n';
        $p1->textContent = '1';
        $doc->prepend($main, $p1);

        $p3 = $doc->document()->createElement('p');
        $p3->className = 'n';
        $p3->textContent = '3';
        $doc->insertBefore($main, $p3, $p4);

        $p5 = $doc->document()->createElement('p');
        $p5->className = 'n';
        $p5->textContent = '5';
        $doc->append($main, $p5);

        $p1b = $doc->document()->createElement('p');
        $p1b->className = 'n';
        $p1b->textContent = '1b';
        $doc->after($p1, $p1b);

        $p0 = $doc->document()->createElement('p');
        $p0->className = 'n';
        $p0->textContent = '0';
        $doc->before($p1, $p0);

        self::assertSame(
            ['0', '1', '1b', '2', '3', '4', '5'],
            array_map(static fn($el): string => $el->textContent ?? '', $doc->querySelectorAll('p.n')->toArray()),
        );
        self::assertSame(1, $doc->indexStats()->rebuildCount);

        // Remove and replaceWith and setInnerHtml
        $doc->remove($p1b);
        $p2new = $doc->document()->createElement('p');
        $p2new->className = 'n';
        $p2new->textContent = '2-new';
        $doc->replaceWith($p2, $p2new);

        self::assertSame(
            ['0', '1', '2-new', '3', '4', '5'],
            array_map(static fn($el): string => $el->textContent ?? '', $doc->querySelectorAll('p.n')->toArray()),
        );
        self::assertSame(1, $doc->indexStats()->rebuildCount);

        $doc->setInnerHtml($p3, '<span class="in">3-inner</span>');
        self::assertSame('3-inner', $doc->querySelector('p.n > span.in')?->textContent);
        self::assertSame(1, $doc->indexStats()->rebuildCount);

        $doc->replaceChildren($main, $p0);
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
        $doc->replaceChild($wrap, $keep, $old);
        self::assertSame(0, $doc->querySelectorAll('#old')->length);
        self::assertSame(1, $doc->querySelectorAll('#wrap > #keep.k')->length);
        self::assertSame(1, $doc->indexStats()->rebuildCount);

        // Detached target no-op for before/after/replaceWith must NOT unlink connected $keep or clear $frag
        $detached = $doc->document()->createElement('div');
        $frag = $doc->createFragment('<em class="stay">stay</em>');
        $doc->before($detached, $keep, $frag);
        $doc->after($detached, $keep, $frag);
        $doc->replaceWith($detached, $keep, $frag);

        self::assertTrue($keep->isConnected);
        self::assertSame(1, $doc->querySelectorAll('#keep.k')->length);
        self::assertFalse($frag->isDirty());
        self::assertSame(1, $frag->querySelectorAll('.stay')->length);

        // Appending connected element into detached container DOES unlink it from document
        $doc->append($detached, $keep);
        self::assertFalse($keep->isConnected);
        self::assertSame(0, $doc->querySelectorAll('#keep.k')->length);
        self::assertSame(1, $doc->indexStats()->rebuildCount);

        // Re-inserting back into document re-indexes it cleanly
        $doc->append($other, $keep);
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

        $rootEl = $doc->document()->documentElement;
        self::assertNotNull($rootEl);

        $caught = false;
        try {
            // Attempting to insert an ancestor ($rootEl) into $a throws HierarchyRequestError
            $doc->append($a, $frag, $rootEl);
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
        $doc1->addClass($b, 'x');
    }

    public function testConsecutiveAppendsAndPrependsDoNotExhaustGapOrTriggerRebuilds(): void
    {
        $doc = IndexedHtmlDocument::createFromString('<!DOCTYPE html><main id="list"></main>');
        $list = $doc->getElementById('list');
        self::assertNotNull($list);

        for ($i = 0; $i < 200; $i++) {
            $frag = $doc->createFragment('<div class="row"><span class="a">a' . $i . '</span></div>');
            $doc->append($list, $frag);
        }
        self::assertSame(1, $doc->indexStats()->rebuildCount);
        self::assertSame(200, $doc->querySelectorAll('.row')->length);

        for ($i = 0; $i < 200; $i++) {
            $frag = $doc->createFragment('<div class="row"><span class="p">p' . $i . '</span></div>');
            $doc->prepend($list, $frag);
        }
        self::assertSame(1, $doc->indexStats()->rebuildCount);
        self::assertSame(400, $doc->querySelectorAll('.row')->length);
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
        $doc->removeClass($x, 'tag');
        self::assertSame(0, $doc->querySelectorAll('.tag')->length);
        self::assertSame(1, $beforeClass->length);

        $doc->addClass($x, 'tag');
        self::assertSame(1, $doc->querySelectorAll('.tag')->length);

        // ID mutation invalidates #x and #y caches
        $doc->setAttribute($x, 'id', 'y');
        self::assertSame(0, $doc->querySelectorAll('#x')->length);
        self::assertSame(1, $doc->querySelectorAll('#y')->length);

        // Append & remove invalidate tag/class/id caches
        $newDiv = $doc->document()->createElement('div');
        $newDiv->className = 'tag';
        $doc->append($x, $newDiv);
        self::assertSame(2, $doc->querySelectorAll('div')->length);
        self::assertSame(2, $doc->querySelectorAll('.tag')->length);

        $doc->remove($newDiv);
        self::assertSame(1, $doc->querySelectorAll('div')->length);
        self::assertSame(1, $doc->querySelectorAll('.tag')->length);
    }

    public function testNumericClassesToggleForceAndIdAttributeRemovalSyncCleanly(): void
    {
        $doc = IndexedHtmlDocument::createFromString('<!DOCTYPE html><div id="p" class="404">x</div>');
        $p = $doc->getElementById('p');
        self::assertNotNull($p);

        $doc->addClass($p, '500');
        self::assertSame($p, $doc->querySelector('.\34 04'));
        self::assertSame($p, $doc->querySelector('.\35 00'));

        $doc->removeClass($p, '404');
        self::assertNull($doc->querySelector('.\34 04'));
        self::assertSame($p, $doc->querySelector('.\35 00'));

        $doc->setAttribute($p, 'class', '123');
        self::assertNull($doc->querySelector('.\35 00'));
        self::assertSame($p, $doc->querySelector('.\31 23'));

        // Forced toggleClass(true / false)
        self::assertTrue($doc->toggleClass($p, 'forced', true));
        self::assertTrue($doc->toggleClass($p, 'forced', true));
        self::assertSame(1, $doc->querySelectorAll('.forced')->length);
        self::assertFalse($doc->toggleClass($p, 'forced', false));
        self::assertFalse($doc->toggleClass($p, 'forced', false));
        self::assertSame(0, $doc->querySelectorAll('.forced')->length);

        // removeAttribute('id') & toggleAttribute('class'|'id')
        $doc->removeAttribute($p, 'id');
        self::assertNull($doc->getElementById('p'));
        self::assertNull($doc->querySelector('#p'));

        self::assertFalse($doc->toggleAttribute($p, 'class', false));
        self::assertSame(0, $doc->querySelectorAll('.\31 23')->length);

        self::assertTrue($doc->toggleAttribute($p, 'id', true));
        $doc->setAttribute($p, 'id', 'restored');
        self::assertSame($p, $doc->getElementById('restored'));
        self::assertFalse($doc->toggleAttribute($p, 'id'));
        self::assertNull($doc->getElementById('restored'));
    }

    public function testExternalIndexedFragmentMutatedAsParentIsInvalidatedCleanly(): void
    {
        $doc = IndexedHtmlDocument::createFromString('<!DOCTYPE html><div id="host"></div>');

        $frag = $doc->createFragment('<p class="old">old</p>');
        self::assertFalse($frag->isDirty());
        self::assertSame(1, $frag->querySelectorAll('.old')->length);

        $added = $doc->document()->createElement('span');
        $added->className = 'added';
        $doc->append($frag, $added);
        self::assertTrue($frag->isDirty());
        self::assertSame(1, $frag->querySelectorAll('.added')->length);

        $doc->prepend($frag, 'text', $doc->document()->createElement('em'));
        self::assertTrue($frag->isDirty());
        self::assertSame(1, $frag->querySelectorAll('em')->length);

        $oldP = $frag->querySelector('.old');
        self::assertNotNull($oldP);
        $rep = $doc->document()->createElement('strong');
        $rep->className = 'rep';
        $doc->replaceChild($frag, $rep, $oldP);
        self::assertTrue($frag->isDirty());
        self::assertSame(0, $frag->querySelectorAll('.old')->length);
        self::assertSame(1, $frag->querySelectorAll('.rep')->length);

        $beforeNode = $doc->document()->createElement('b');
        $beforeNode->className = 'before';
        $doc->insertBefore($frag, $beforeNode, $rep);
        self::assertTrue($frag->isDirty());
        self::assertSame(1, $frag->querySelectorAll('.before')->length);

        $doc->replaceChildren($frag);
        self::assertTrue($frag->isDirty());
        self::assertSame(0, $frag->querySelectorAll('*')->length);

        // Same across two fragments owned by the same document
        $fragA = $doc->createFragment('<i class="src">i</i>');
        $fragB = $doc->createFragment('<u class="dst">u</u>');
        $fragA->append($fragB, $doc->document()->createElement('s'));
        self::assertTrue($fragB->isDirty());
        self::assertSame(1, $fragB->querySelectorAll('s')->length);

        // Exception atomicity: failed mutation leaves external fragment clean
        $fragC = $doc->createFragment('<div class="safe">safe</div>');
        $safe = $fragC->querySelector('.safe');
        self::assertNotNull($safe);
        $caught = false;
        try {
            $doc->append($fragC, $fragC->fragment());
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
        $doc->before($s1, $s1);
        $doc->after($s2, $s2);
        $doc->insertBefore($main, $s3, $s3);
        $doc->replaceWith($s2, $s2);

        // Reorder connected subtrees: move s3 before s1
        $doc->before($s1, $s3);
        self::assertSame(['3', '1', '2'], array_map(static fn($el): string => $el->textContent ?? '', $doc->querySelectorAll('#m > section > p.k')->toArray()));
        self::assertSame('3', $doc->querySelector('p.k', $s3)?->textContent);

        // Text/Comment/string args & reference nodes
        $comment = $doc->document()->createComment('marker');
        $text = $doc->document()->createTextNode('txt');
        $doc->insertBefore($main, $comment, $s1);
        $doc->insertBefore($main, $text, $comment);
        $doc->append($main, 'plain-text');
        $inserted = $doc->document()->createElement('section');
        $inserted->className = 'via-comment';
        $inserted->textContent = 'mid';
        $doc->insertBefore($main, $inserted, $comment);
        self::assertSame('mid', $doc->querySelector('.via-comment')?->textContent);
        $doc->replaceChild($main, $doc->document()->createComment('replaced'), $text);

        // setInnerHtml replacing existing nested element children, then clearing to '', then on detached element
        $doc->setInnerHtml($s1, '<div class="fresh"><span class="inner">updated</span></div>');
        self::assertSame(1, $doc->querySelectorAll('#s1 .inner')->length);
        self::assertSame('updated', $doc->querySelector('span.inner', $s1)?->textContent);

        $doc->setInnerHtml($s1, '');
        self::assertSame(0, $doc->querySelectorAll('#s1 *')->length);

        $detached = $doc->document()->createElement('div');
        $doc->setInnerHtml($detached, '<span class="detached">no-index</span>');
        self::assertSame(0, $doc->querySelectorAll('.detached')->length);
        self::assertSame(1, $doc->indexStats()->rebuildCount);
    }

    public function testDocumentRootCommentMutationSkipsRebuildWhileStrideExhaustionAndLazyStayAccurate(): void
    {
        $doc = IndexedHtmlDocument::createFromString('<!DOCTYPE html><main id="m"><p class="n">1</p><p class="n">9</p></main>');
        $comment = $doc->document()->createComment('top-level');
        $doc->append($doc->document(), $comment);
        self::assertSame(1, $doc->indexStats()->rebuildCount);

        // End-to-end IndexedTreeEngine gap exhaustion triggers automatic rebuild cleanly
        $tinyDoc = \Dom\HTMLDocument::createFromString('<!DOCTYPE html><div id="r"><p class="x">1</p><p class="x">9</p></div>');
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
        $el = $lazy->document()->getElementById('l');
        self::assertNotNull($el);
        $lazy->addClass($el, 'b');
        $lazy->setAttribute($el, 'id', 'l2');
        $lazy->append($el, $lazy->document()->createElement('span'));
        $lazy->setInnerHtml($el, '<em class="k">ok</em>');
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
            static fn() => $doc1->append($foreignFrag, 'x'),
            static fn() => $doc1->append($doc2->document(), 'x'),
            static fn() => $doc1->append($b, 'x'),
            static fn() => $doc1->append($a, $foreignFrag),
            static fn() => $doc1->insertBefore($a, $doc1->document()->createElement('i'), $fChild),
            static fn() => $doc1->replaceChild($a, $foreignFrag, $child),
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
}
