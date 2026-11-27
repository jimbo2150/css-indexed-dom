<?php

declare(strict_types=1);

namespace Jimbo2150\CssIndexedDom\Tests\Integration;

use Dom\HTMLDocument;
use Dom\XMLDocument;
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
}
