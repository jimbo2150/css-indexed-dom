<?php

declare(strict_types=1);

namespace Jimbo2150\CssIndexedDom\Tests\Integration;

use Dom\HTMLDocument;
use DOMException;
use Jimbo2150\CssIndexedDom\IndexedHtmlDocument;
use Jimbo2150\CssIndexedDom\NodeList;
use PHPUnit\Framework\TestCase;

final class IndexedHtmlDocumentTest extends TestCase
{
    public function testEagerIndexingByDefaultAndLazyIndexOption(): void
    {
        $eager = IndexedHtmlDocument::createFromString('<!DOCTYPE html><div class="card">Hello</div>');
        $eagerStats = $eager->indexStats();

        self::assertFalse($eager->isDirty());
        self::assertFalse($eagerStats->dirty);
        self::assertSame(1, $eagerStats->rebuildCount);
        self::assertSame(4, $eagerStats->elementCount);
        self::assertFalse($eagerStats->quirksMode);

        $lazy = IndexedHtmlDocument::createFromString(
            '<!DOCTYPE html><div class="card">Hello</div>',
            lazyIndex: true,
        );
        self::assertTrue($lazy->isDirty());
        self::assertTrue($lazy->indexStats()->dirty);
        self::assertSame(0, $lazy->indexStats()->rebuildCount);

        $found = $lazy->querySelectorAll('.card');
        self::assertInstanceOf(NodeList::class, $found);
        self::assertSame(1, $found->length);
        self::assertFalse($lazy->isDirty());
        self::assertSame(1, $lazy->indexStats()->rebuildCount);
    }

    public function testAllFactoryMethodsForwardOptionsAndSupportLazyIndex(): void
    {
        $empty = IndexedHtmlDocument::createEmpty('UTF-8', lazyIndex: true);
        self::assertTrue($empty->isDirty());
        self::assertSame('UTF-8', $empty->document()->characterSet);

        $native = HTMLDocument::createFromString('<!DOCTYPE html><p id="p1" class="lead">Hi</p>');
        $wrapped = IndexedHtmlDocument::fromDocument($native);
        self::assertFalse($wrapped->isDirty());
        self::assertSame($native, $wrapped->document());
        self::assertSame('Hi', $wrapped->getElementById('p1')?->textContent);

        $tmpFile = sys_get_temp_dir() . '/css_indexed_dom_' . bin2hex(random_bytes(6)) . '.html';
        file_put_contents($tmpFile, '<!DOCTYPE html><body><span class="badge">ok</span></body>');
        try {
            $fromFile = IndexedHtmlDocument::createFromFile($tmpFile, LIBXML_NOERROR);
            self::assertFalse($fromFile->isDirty());
            self::assertSame('ok', $fromFile->querySelector('.badge')?->textContent);
        } finally {
            @unlink($tmpFile);
        }
    }

    public function testZeroRebuildBypassPathsDoNotTriggerLazyRebuild(): void
    {
        $doc = IndexedHtmlDocument::createFromString(
            '<!DOCTYPE html><html><body><div id="hero" data-role="banner">Hi</div></body></html>',
            lazyIndex: true,
        );
        self::assertTrue($doc->isDirty());

        // Single #id querySelector() and getElementById() in standards mode do not trigger lazy rebuild
        $hero = $doc->querySelector('#hero');
        self::assertNotNull($hero);
        self::assertSame('Hi', $hero->textContent);
        self::assertSame($hero, $doc->getElementById('hero'));
        self::assertNull($doc->getElementById(''));
        self::assertTrue($doc->isDirty());
        self::assertSame(0, $doc->indexStats()->rebuildCount);

        // Tier 3 native fallback also bypasses index rebuild
        $banner = $doc->querySelectorAll('[data-role="banner"]');
        self::assertSame(1, $banner->length);
        self::assertTrue($doc->isDirty());
        self::assertSame(0, $doc->indexStats()->rebuildCount);
    }

    public function testIndexedGetElementByIdSyncsAcrossIdMutations(): void
    {
        $doc = IndexedHtmlDocument::createFromString(
            '<!DOCTYPE html><html><body><div id="hero" data-role="banner">Hi</div></body></html>',
        );
        $hero = $doc->getElementById('hero');
        self::assertNotNull($hero);
        self::assertSame(1, $doc->indexStats()->rebuildCount);

        $hero->setAttribute('id', 'hero-v2');
        self::assertNull($doc->getElementById('hero'));
        self::assertSame($hero, $doc->getElementById('hero-v2'));
        self::assertSame($hero, $doc->querySelector('#hero-v2'));

        $hero->remove();
        self::assertNull($doc->getElementById('hero-v2'));
        self::assertSame(1, $doc->indexStats()->rebuildCount);
    }

    public function testInvalidateClearsIndexAndRebuildsOnNextIndexedQuery(): void
    {
        $doc = IndexedHtmlDocument::createFromString('<!DOCTYPE html><div class="a">1</div>');
        self::assertSame(1, $doc->indexStats()->rebuildCount);

        // External mutation on raw Dom\HTMLDocument
        $extra = $doc->document()->createElement('div');
        $extra->className = 'a';
        $extra->textContent = '2';
        $doc->document()->body?->append($extra);

        $doc->invalidate();
        self::assertTrue($doc->isDirty());

        $results = $doc->querySelectorAll('.a');
        self::assertSame(2, $results->length);
        self::assertFalse($doc->isDirty());
        self::assertSame(2, $doc->indexStats()->rebuildCount);

        $html = $doc->saveHtml();
        self::assertStringContainsString('<div class="a">2</div>', $html);
    }

    public function testRebuildSaveHtmlNodeCreateFragmentOptionsAndOverrideEncoding(): void
    {
        $doc = IndexedHtmlDocument::createFromString(
            '<!DOCTYPE html><main id="m"><span class="x">hello</span></main>',
            overrideEncoding: 'UTF-8',
        );
        self::assertSame('UTF-8', $doc->document()->characterSet);

        $span = $doc->querySelector('.x');
        self::assertNotNull($span);
        self::assertSame('<span class="x">hello</span>', $doc->saveHtml($span));

        $before = $doc->indexStats()->rebuildCount;
        $doc->rebuild();
        self::assertSame($before + 1, $doc->indexStats()->rebuildCount);

        $emptyLazy = $doc->createFragment('', lazyIndex: true);
        self::assertTrue($emptyLazy->isDirty());
        self::assertSame('', $emptyLazy->saveHtml());

        $rowLazy = $doc->createFragment('<tr class="r"><td>c</td></tr>', 'tbody', lazyIndex: true);
        self::assertTrue($rowLazy->isDirty());
        self::assertSame(1, $rowLazy->querySelectorAll('tr.r > td')->length);

        $tmpFile = sys_get_temp_dir() . '/css_indexed_dom_enc_' . bin2hex(random_bytes(6)) . '.html';
        file_put_contents($tmpFile, '<!DOCTYPE html><p class="p">café</p>');
        try {
            $fromFile = IndexedHtmlDocument::createFromFile($tmpFile, overrideEncoding: 'UTF-8');
            self::assertSame('café', $fromFile->querySelector('.p')?->textContent);
        } finally {
            @unlink($tmpFile);
        }

        $this->expectException(DOMException::class);
        $doc->createFragment('', '123bad');
    }

    public function testDocumentRootMutationsCreateElementNsNavigationAndSaveHtml(): void
    {
        $doc = IndexedHtmlDocument::createEmpty();
        $html = $doc->createElement('html');
        $doc->appendChild($html);

        $head = $doc->createElement('head');
        $body = $doc->createElement('body');
        $html->append($head, $body);
        self::assertSame($head, $doc->head);
        self::assertSame($html, $doc->firstElementChild);
        self::assertSame($html, $doc->lastElementChild);

        $comment = $doc->document()->createComment('doctype-sibling');
        $doc->prepend($comment);
        $comment2 = $doc->document()->createComment('after-head');
        $doc->insertBefore($comment2, $html);
        self::assertSame(2, $doc->indexStats()->rebuildCount);

        // createElementNS across SVG, MathML, XHTML, and null namespaces
        $svg = $doc->createElementNS('http://www.w3.org/2000/svg', 'svg');
        $grad = $doc->createElementNS('http://www.w3.org/2000/svg', 'linearGradient');
        $grad->id = 'g1';
        $rect = $doc->createElementNS('http://www.w3.org/2000/svg', 'svg:rect');
        $svg->append($grad, $rect);

        $math = $doc->createElementNS('http://www.w3.org/1998/Math/MathML', 'mi');
        $xhtmlDiv = $doc->createElementNS('http://www.w3.org/1999/xhtml', 'DIV');
        $nullEl = $doc->createElementNS(null, 'CustomTag');
        $body->append($svg, $math, $xhtmlDiv, $nullEl);

        self::assertSame('http://www.w3.org/2000/svg', $rect->namespaceURI);
        self::assertSame('svg', $rect->prefix);
        self::assertSame('rect', $rect->localName);
        self::assertSame($grad, $doc->querySelector('linearGradient#g1'));
        self::assertNull($doc->querySelector('lineargradient'));
        self::assertSame($math, $doc->querySelector('mi'));
        self::assertSame($xhtmlDiv, $doc->querySelector('div'));
        self::assertSame($nullEl, $doc->querySelector('CustomTag'));
        self::assertNull($doc->querySelector('customtag'));

        $nullEl->remove();
        self::assertNull($doc->querySelector('CustomTag'));

        // saveHtml on IndexedDocumentFragment and raw Dom\Node
        $frag = $doc->createFragment('<p class="fp">f</p>');
        self::assertSame('<p class="fp">f</p>', $doc->saveHtml($frag));
        self::assertSame('<!--after-head-->', $doc->saveHtml($comment2));

        // Document root replaceChild, removeChild, replaceChildren
        $newHtml = $doc->createElement('html');
        $newHtml->innerHTML = '<body><p class="replaced-root">ok</p></body>';
        $oldRemoved = $doc->replaceChild($newHtml, $html);
        self::assertSame($html, $oldRemoved);
        self::assertSame(1, $doc->querySelectorAll('.replaced-root')->length);

        $removedRoot = $doc->removeChild($newHtml);
        self::assertSame($newHtml, $removedRoot);
        self::assertSame(0, $doc->querySelectorAll('.replaced-root')->length);

        $finalHtml = $doc->createElement('html');
        $finalHtml->innerHTML = '<body><span class="final">done</span></body>';
        $doc->replaceChildren($finalHtml);
        self::assertSame('done', $doc->querySelector('.final')?->textContent);

        $doc->replaceChildren();
        self::assertSame(0, $doc->querySelectorAll('*')->length);
    }
}
