<?php

declare(strict_types=1);

namespace Jimbo2150\CssIndexedDom\Tests\Integration;

use DOMException;
use InvalidArgumentException;
use Jimbo2150\CssIndexedDom\IndexedHtmlDocument;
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
}
