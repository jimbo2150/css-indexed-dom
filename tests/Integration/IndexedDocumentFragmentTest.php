<?php

declare(strict_types=1);

namespace Jimbo2150\CssIndexedDom\Tests\Integration;

use Dom\HTMLDocument;
use Dom\XMLDocument;
use DOMException;
use InvalidArgumentException;
use Jimbo2150\CssIndexedDom\IndexedDocumentFragment;
use Jimbo2150\CssIndexedDom\IndexedHtmlDocument;
use PHPUnit\Framework\TestCase;

final class IndexedDocumentFragmentTest extends TestCase
{
    public function testStandaloneFragmentCreateFromStringSupportsEagerAndLazyModes(): void
    {
        $eager = IndexedDocumentFragment::createFromString(
            '<section class="card"><span class="title">One</span></section><p class="card">Two</p>',
        );

        self::assertFalse($eager->isDirty());
        self::assertSame(1, $eager->indexStats()->rebuildCount);
        self::assertSame(3, $eager->indexStats()->elementCount);
        self::assertSame(2, $eager->querySelectorAll('.card')->length);
        self::assertSame('One', $eager->querySelector('section.card > .title')?->textContent);

        $lazy = IndexedDocumentFragment::createFromString('<div class="x">A</div>', lazyIndex: true);
        self::assertTrue($lazy->isDirty());
        self::assertSame(0, $lazy->indexStats()->rebuildCount);
        self::assertSame('A', $lazy->querySelector('.x')?->textContent);
        self::assertFalse($lazy->isDirty());
        self::assertSame(1, $lazy->indexStats()->rebuildCount);
    }

    public function testFragmentContextTagHandlesTableRowsCorrectly(): void
    {
        $frag = IndexedDocumentFragment::createFromString(
            '<tr class="row"><td>Cell</td></tr><tr class="row"><td>Cell 2</td></tr>',
            contextTag: 'tbody',
        );

        self::assertSame(2, $frag->querySelectorAll('tr.row')->length);
        self::assertSame(2, $frag->querySelectorAll('tr > td')->length);
        self::assertStringContainsString('<tr class="row"><td>Cell</td></tr>', $frag->saveHtml());
    }

    public function testSequentialFragmentRootAppendsDoNotTriggerRebuilds(): void
    {
        $doc = IndexedHtmlDocument::createEmpty();
        $frag = $doc->createFragment();

        for ($i = 0; $i < 25; $i++) {
            $el = $frag->document()->createElement('div');
            $el->className = 'item';
            $el->id = 'item-' . $i;
            $el->textContent = (string) $i;
            $frag->append($frag, $el);
        }

        self::assertSame(1, $frag->indexStats()->rebuildCount);
        self::assertSame(25, $frag->indexStats()->elementCount);
        self::assertSame(25, $frag->querySelectorAll('.item')->length);
        self::assertSame('14', $frag->querySelector('#item-14')?->textContent);
    }

    public function testInsertingIndexedAndNativeFragmentsIntoDocumentReindexesIncrementally(): void
    {
        $doc = IndexedHtmlDocument::createFromString('<!DOCTYPE html><main id="list"><p class="row">0</p><p class="row">3</p></main>');
        $list = $doc->getElementById('list');
        self::assertNotNull($list);
        $second = $list->lastElementChild;
        self::assertNotNull($second);

        $frag1 = $doc->createFragment('<p class="row">1</p><div class="wrap"><span class="badge">hi</span></div>');
        $doc->insertBefore($list, $frag1, $second);

        // Emptied IndexedDocumentFragment is invalidated and holds 0 elements
        self::assertTrue($frag1->isDirty());
        self::assertSame(0, $frag1->querySelectorAll('*')->length);

        // Target document re-indexed incrementally with rebuildCount still 1!
        self::assertSame(1, $doc->indexStats()->rebuildCount);
        $rows = $doc->querySelectorAll('#list > .row');
        self::assertSame(['0', '1', '3'], array_map(static fn($el): string => $el->textContent ?? '', $rows->toArray()));
        self::assertSame('hi', $doc->querySelector('main > .wrap > .badge')?->textContent);

        // Also inserting raw Dom\DocumentFragment works identically
        $rawFrag = $doc->document()->createDocumentFragment();
        $rawP = $doc->document()->createElement('p');
        $rawP->className = 'row';
        $rawP->textContent = '2';
        $rawFrag->append($rawP);
        $doc->insertBefore($list, $rawFrag, $second);

        self::assertSame(1, $doc->indexStats()->rebuildCount);
        $rowsAfter = $doc->querySelectorAll('#list > .row');
        self::assertSame(['0', '1', '2', '3'], array_map(static fn($el): string => $el->textContent ?? '', $rowsAfter->toArray()));
    }

    public function testInsertingOneFragmentIntoAnotherFragment(): void
    {
        $doc = IndexedHtmlDocument::createEmpty();
        $target = $doc->createFragment('<div class="a">1</div>');
        $source = $doc->createFragment('<div class="a">2</div><div class="b">3</div>');

        $target->append($target, $source);

        self::assertTrue($source->isDirty());
        self::assertSame(0, $source->querySelectorAll('div')->length);
        self::assertSame(1, $target->indexStats()->rebuildCount);
        self::assertSame(2, $target->querySelectorAll('.a')->length);
        self::assertSame(1, $target->querySelectorAll('.b')->length);
    }

    public function testFragmentInheritsQuirksModeAndRejectsNonHtmlOwner(): void
    {
        $quirksDoc = HTMLDocument::createFromString('<html><body></body></html>', LIBXML_NOERROR);
        $frag = IndexedDocumentFragment::createFromString('<div id="MyId" class="Foo">ok</div>', $quirksDoc);

        self::assertTrue($frag->indexStats()->quirksMode);
        self::assertSame(1, $frag->querySelectorAll('.foo')->length);
        self::assertSame(1, $frag->querySelectorAll('#myid')->length);

        $xml = XMLDocument::createEmpty();
        $xmlFrag = $xml->createDocumentFragment();

        $this->expectException(InvalidArgumentException::class);
        IndexedDocumentFragment::fromFragment($xmlFrag);
    }

    public function testSaveHtmlWorksOnEmptyTextAndMultiElementFragments(): void
    {
        $doc = IndexedHtmlDocument::createEmpty();
        $empty = $doc->createFragment();
        self::assertSame('', $empty->saveHtml());

        $textOnly = $doc->createFragment('hello world');
        self::assertSame('hello world', $textOnly->saveHtml());

        $multi = $doc->createFragment('<span>a</span><em>b</em>');
        self::assertSame('<span>a</span><em>b</em>', $multi->saveHtml());
    }

    public function testAllFragmentMutationLifecycleAndScopedMethodsWorkIncrementally(): void
    {
        $doc = IndexedHtmlDocument::createFromString('<!DOCTYPE html><div id="outside"><span class="out">o</span></div>');
        $frag = $doc->createFragment('<section id="wrap" class="box"><p class="item">1</p></section>');
        $wrap = $frag->querySelector('#wrap');
        $item = $frag->querySelector('.item');
        self::assertNotNull($wrap);
        self::assertNotNull($item);

        // Class and attribute helpers on IndexedDocumentFragment
        $frag->addClass($item, 'active', 'lead');
        self::assertSame(1, $frag->querySelectorAll('.item.active.lead')->length);
        $frag->removeClass($item, 'lead');
        self::assertSame(0, $frag->querySelectorAll('.lead')->length);
        self::assertTrue($frag->toggleClass($item, 'pinned'));
        self::assertFalse($frag->toggleClass($item, 'pinned'));

        $frag->setAttribute($item, 'id', 'p-one');
        self::assertSame($item, $frag->querySelector('#p-one'));
        $frag->removeAttribute($item, 'id');
        self::assertNull($frag->querySelector('#p-one'));
        self::assertTrue($frag->toggleAttribute($item, 'data-flag', true));
        self::assertSame(1, $frag->querySelectorAll('[data-flag]')->length);

        // Structural helpers on IndexedDocumentFragment
        $p0 = $frag->document()->createElement('p');
        $p0->className = 'item';
        $p0->textContent = '0';
        $frag->prepend($wrap, $p0);

        $p0b = $frag->document()->createElement('p');
        $p0b->className = 'item';
        $p0b->textContent = '0b';
        $frag->insertBefore($wrap, $p0b, $item);

        $p2 = $frag->document()->createElement('p');
        $p2->className = 'item';
        $p2->textContent = '2';
        $frag->after($item, $p2);

        $pPre = $frag->document()->createElement('p');
        $pPre->className = 'item';
        $pPre->textContent = 'pre';
        $frag->before($p0, $pPre);

        self::assertSame(['pre', '0', '0b', '1', '2'], array_map(static fn($el): string => $el->textContent ?? '', $frag->querySelectorAll('.item', $wrap)->toArray()));

        $rep = $frag->document()->createElement('p');
        $rep->className = 'item';
        $rep->textContent = '2r';
        $frag->replaceChild($wrap, $rep, $p2);

        $rep2 = $frag->document()->createElement('p');
        $rep2->className = 'item';
        $rep2->textContent = '0r';
        $frag->replaceWith($p0b, $rep2);
        $frag->remove($pPre);

        $frag->setInnerHtml($rep2, '<span class="in">inner</span>');
        self::assertSame('inner', $frag->querySelector('.in', $wrap)?->textContent);

        self::assertSame(1, $frag->indexStats()->rebuildCount);

        // Scoped query with an element attached to owner document (not the fragment) delegates cleanly
        $outside = $doc->getElementById('outside');
        self::assertNotNull($outside);
        self::assertSame('o', $frag->querySelector('.out', $outside)?->textContent);

        // replaceChildren, invalidate, rebuild
        $fresh = $frag->document()->createElement('div');
        $fresh->className = 'done';
        $frag->replaceChildren($wrap, $fresh);
        self::assertSame(1, $frag->querySelectorAll('.done')->length);

        $frag->invalidate();
        self::assertTrue($frag->isDirty());
        $frag->rebuild();
        self::assertFalse($frag->isDirty());
        self::assertSame(2, $frag->indexStats()->rebuildCount);
    }

    public function testEmptyFragmentStillValidatesContextTagConsistently(): void
    {
        $this->expectException(DOMException::class);
        IndexedDocumentFragment::createFromString('', contextTag: '123-invalid');
    }
}
