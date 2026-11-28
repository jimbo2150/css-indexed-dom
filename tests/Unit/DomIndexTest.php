<?php

declare(strict_types=1);

namespace Jimbo2150\CssIndexedDom\Tests\Unit;

use Dom\HTMLDocument;
use Jimbo2150\CssIndexedDom\Internal\ClassTokenParser;
use Jimbo2150\CssIndexedDom\Internal\DomIndex;
use PHPUnit\Framework\TestCase;

final class DomIndexTest extends TestCase
{
    public function testOnePassBuildPopulatesTagsClassesIdsAndEulerIntervals(): void
    {
        $doc = HTMLDocument::createFromString(
            '<!DOCTYPE html><html><body><main id="app"><section class="card primary"><span class="badge">1</span></section><svg><rect class="card"/></svg></main></body></html>',
        );

        $index = new DomIndex(quirksMode: false);
        $index->build($doc);

        self::assertSame(8, $index->elementCount());
        self::assertCount(2, $index->getClassBucket('card'));
        self::assertCount(1, $index->getClassBucket('primary'));
        self::assertCount(1, $index->getIdBucket('app'));

        self::assertCount(1, $index->getTagBucket('MAIN'));
        self::assertCount(1, $index->getTagBucket('SECTION'));
        self::assertCount(1, $index->getTagBucket('rect'));
        self::assertCount(0, $index->getTagBucket('RECT'));

        $main = $doc->getElementById('app');
        self::assertNotNull($main);
        $bounds = $index->scopeBounds($main);
        self::assertNotNull($bounds);

        $cardInMain = $index->filterToScope($index->getClassBucket('card'), $bounds[0], $bounds[1]);
        self::assertCount(2, $cardInMain);
    }

    public function testBucketIntersectionPreservesAscendingPreorder(): void
    {
        $doc = HTMLDocument::createFromString(
            '<!DOCTYPE html><div><p class="a b">1</p><span class="a b">2</span><p class="a">3</p><p class="a b">4</p></div>',
        );
        $index = new DomIndex(quirksMode: false);
        $index->build($doc);

        $result = $index->intersectBuckets([
            $index->getTagBucket('p'),
            $index->getClassBucket('a'),
            $index->getClassBucket('b'),
        ]);

        $texts = array_map(static fn($el): string => $el->textContent ?? '', array_values($result));
        self::assertSame(['1', '4'], $texts);
    }

    public function testIncrementalSubtreeInsertionAndGapExhaustion(): void
    {
        $doc = HTMLDocument::createFromString('<!DOCTYPE html><div id="root"><p class="a">1</p><p class="a">3</p></div>');
        $index = new DomIndex(quirksMode: false, stride: 8);
        $index->build($doc);

        $root = $doc->getElementById('root');
        self::assertNotNull($root);
        $first = $root->firstElementChild;
        $last = $root->lastElementChild;
        self::assertNotNull($first);
        self::assertNotNull($last);

        // Insert a subtree of 2 elements between $first and $last: gap is 8, needs 2*2=4 < 8 -> succeeds!
        $mid = $doc->createElement('p');
        $mid->className = 'a';
        $inner = $doc->createElement('span');
        $inner->className = 'b';
        $inner->textContent = '2';
        $mid->append($inner);
        $root->insertBefore($mid, $last);

        self::assertTrue($index->insertSubtreesBetween($root, $first, $last));
        self::assertSame(8, $index->elementCount());

        // Lazy sorting of out-of-order tag and class buckets preserves document order
        $ps = array_map(static fn($el): string => $el->textContent ?? '', array_values($index->getTagBucket('p')));
        self::assertSame(['1', '2', '3'], $ps);
        $as = array_map(static fn($el): string => $el->textContent ?? '', array_values($index->getClassBucket('a')));
        self::assertSame(['1', '2', '3'], $as);

        // Exhaust tiny remaining gap between $first and $mid -> returns false so caller can rebuild
        $x1 = $doc->createElement('p');
        $x2 = $doc->createElement('p');
        $root->insertBefore($x1, $mid);
        $root->insertBefore($x2, $mid);

        self::assertFalse($index->insertSubtreesBetween($root, $first, $mid));
    }

    public function testRemoveSubtreeStopsAtRootAndDoesNotTouchSiblings(): void
    {
        $doc = HTMLDocument::createFromString(
            '<!DOCTYPE html><div id="parent"><section id="victim" class="rem"><span class="child">x</span></section><aside id="survivor" class="rem">y</aside></div>',
        );
        $index = new DomIndex(quirksMode: false);
        $index->build($doc);

        $victim = $doc->getElementById('victim');
        self::assertNotNull($victim);
        $index->removeSubtree($victim);
        // Idempotent second call
        $index->removeSubtree($victim);

        self::assertSame(5, $index->elementCount());
        self::assertCount(0, $index->getIdBucket('victim'));
        self::assertCount(0, $index->getClassBucket('child'));
        self::assertCount(1, $index->getIdBucket('survivor'));
        self::assertCount(1, $index->getClassBucket('rem'));
    }

    public function testSyncClassTokensAndIdUpdatesBuckets(): void
    {
        $doc = HTMLDocument::createFromString('<html><body><div id="a" class="Foo foo"></div></body></html>', LIBXML_NOERROR);
        $index = new DomIndex(quirksMode: true);
        $index->build($doc);

        $div = $doc->getElementById('a');
        self::assertNotNull($div);

        // Removing 'Foo' while 'foo' remains in quirks mode keeps the element in bucket 'foo'
        $oldTokens = ClassTokenParser::parse($div->className);
        $div->classList->remove('Foo');
        $newTokens = ClassTokenParser::parse($div->className);
        $index->syncClassTokens($div, $oldTokens, $newTokens);
        self::assertCount(1, $index->getClassBucket('foo'));

        $div->classList->remove('foo');
        $index->syncClassTokens($div, $newTokens, ClassTokenParser::parse($div->className));
        self::assertCount(0, $index->getClassBucket('foo'));

        $index->syncId($div, 'a', 'B');
        self::assertCount(0, $index->getIdBucket('a'));
        self::assertCount(1, $index->getIdBucket('b'));
    }

    public function testDocumentFragmentRightEdgeAppendExtendsRootBoundsWithoutRebalance(): void
    {
        $doc = HTMLDocument::createEmpty();
        $frag = $doc->createDocumentFragment();
        $first = $doc->createElement('div');
        $first->className = 'item';
        $frag->append($first);

        $index = new DomIndex(quirksMode: false, stride: 4);
        $index->build($frag);

        // Even with tiny stride=4, sequential right-edge appends extend rootEnd cleanly
        for ($i = 0; $i < 10; $i++) {
            $anchorBefore = $frag->lastElementChild;
            $next = $doc->createElement('div');
            $next->className = 'item';
            $frag->append($next);
            self::assertTrue($index->insertSubtreesBetween($frag, $anchorBefore, null));
        }

        self::assertSame(11, $index->elementCount());
        self::assertCount(11, $index->getClassBucket('item'));
    }

    public function testNumericClassNamesDoNotCauseTypeErrorDuringSync(): void
    {
        $doc = HTMLDocument::createFromString('<!DOCTYPE html><div id="n" class="404">x</div>');
        $index = new DomIndex(quirksMode: false);
        $index->build($doc);

        $div = $doc->getElementById('n');
        self::assertNotNull($div);
        self::assertCount(1, $index->getClassBucket('404'));

        $index->syncClassTokens($div, ['404'], ['404', '123', '0']);
        self::assertCount(1, $index->getClassBucket('123'));
        self::assertCount(1, $index->getClassBucket('0'));

        $index->syncClassTokens($div, ['404', '123', '0'], ['123']);
        self::assertCount(0, $index->getClassBucket('404'));
        self::assertCount(0, $index->getClassBucket('0'));
        self::assertCount(1, $index->getClassBucket('123'));
    }

    public function testMultiLevelRemoveSubtreeInsertAndStatsCleanup(): void
    {
        $doc = HTMLDocument::createFromString(
            '<!DOCTYPE html><div id="parent"><section id="victim" class="rem"><div class="a"><p class="b">1</p><span class="c">2</span></div><aside class="d">3</aside></section><footer id="survivor" class="rem">4</footer></div>',
        );
        $index = new DomIndex(quirksMode: false);
        $index->build($doc);

        $victim = $doc->getElementById('victim');
        $survivor = $doc->getElementById('survivor');
        self::assertNotNull($victim);
        self::assertNotNull($survivor);

        self::assertTrue($index->isIndexed($victim));
        self::assertNotNull($index->preorderOf($victim));
        self::assertSame(10, $index->elementCount());

        $index->removeSubtree($victim);
        $victim->remove();

        self::assertFalse($index->isIndexed($victim));
        self::assertNull($index->preorderOf($victim));
        self::assertSame(5, $index->elementCount());
        // html, head, body, div, footer = 5 tags -> after remove: section, p, span, aside removed!
        self::assertSame(1, $index->classCount());
        self::assertSame(5, $index->tagCount());
        self::assertSame(2, $index->idCount());

        // Insert a multi-sibling, multi-level subtree back before $survivor
        $parent = $doc->getElementById('parent');
        self::assertNotNull($parent);
        $wrap = $doc->createElement('section');
        $wrap->className = 'added';
        $wrap->innerHTML = '<div class="nested"><span>a</span><em>b</em></div><p class="tail">c</p>';
        $parent->insertBefore($wrap, $survivor);

        self::assertTrue($index->insertSubtreesBetween($parent, null, $survivor));
        self::assertSame(10, $index->elementCount());
        self::assertTrue($index->isIndexed($wrap));
        self::assertLessThan($index->preorderOf($survivor), $index->preorderOf($wrap));
    }

    public function testSharedHtmlAndForeignTagsMergedCacheMathMlAndNormalizedTagNodeList(): void
    {
        $doc = HTMLDocument::createFromString(
            '<!DOCTYPE html><div class="host"><a class="h">html</a><title>DocTitle</title><svg><a class="s"><rect/></a><title>SvgTitle</title></svg><math><mi>x</mi></math></div>',
        );
        $index = new DomIndex(quirksMode: false);
        $index->build($doc);

        // `a` matches both HTML <a> and SVG <a> in ascending document order; `A` matches HTML <a> only
        $allA = $index->getTagBucket('a');
        self::assertCount(2, $allA);
        self::assertSame(['html', ''], array_map(static fn($el): string => $el->textContent ?? '', array_values($allA)));
        self::assertCount(2, $index->getTagBucket('a')); // hits $mergedTagCache
        self::assertCount(1, $index->getTagBucket('A'));

        // MathML foreign elements
        self::assertCount(1, $index->getTagBucket('math'));
        self::assertCount(1, $index->getTagBucket('mi'));
        self::assertCount(0, $index->getTagBucket('MI'));

        // HTML-only tag values cache normalizes case variants into one cached array
        self::assertSame($index->getTagValues('div'), $index->getTagValues('DIV'));
        self::assertSame($index->getTagValues('div'), $index->getTagValues('Div'));
        self::assertNotSame($index->getTagValues('a'), $index->getTagValues('A'));

        // Removing SVG <a> invalidates mergedTagCache cleanly
        $svgA = $doc->querySelector('svg a');
        self::assertNotNull($svgA);
        $index->removeSubtree($svgA);
        self::assertCount(1, $index->getTagBucket('a'));
    }

    public function testSingleBucketListCacheEvictionAndQuirksInvalidation(): void
    {
        $doc = HTMLDocument::createFromString(
            '<html><body><div id="MyId" class="Foo"><span class="x">1</span></div></body></html>',
            LIBXML_NOERROR,
        );
        $index = new DomIndex(quirksMode: true);
        $index->build($doc);

        $div = $doc->getElementById('MyId');
        self::assertNotNull($div);

        // Pre-cache empty ID + populated class/id snapshots in quirks mode
        self::assertCount(0, $index->getIdValues('missing'));
        self::assertCount(1, $index->getClassValues('foo'));
        self::assertCount(1, $index->getIdValues('myid'));

        $index->syncClassTokens($div, ['Foo'], []);
        self::assertCount(0, $index->getClassValues('FOO'));

        $index->syncId($div, 'MyId', 'Missing');
        self::assertCount(0, $index->getIdValues('MYID'));
        self::assertCount(1, $index->getIdValues('MISSING'));

        // Exceed MAX_LIST_CACHE_ENTRIES (128) FIFO eviction
        for ($i = 0; $i <= 130; $i++) {
            self::assertSame([], $index->getClassValues('miss-' . $i));
        }
        self::assertSame(128, $index->singleBucketCacheSize());
    }

    public function testBuildUsesWhatwgAsciiWhitespaceOnlyForClassTokens(): void
    {
        $doc = HTMLDocument::createFromString(
            "<!DOCTYPE html><div class=\"a\tb\nc\fd\re\vf\u{00A0}g\"></div>",
        );
        $index = new DomIndex(quirksMode: false);
        $index->build($doc);

        foreach (['a', 'b', 'c', 'd'] as $tok) {
            self::assertCount(1, $index->getClassBucket($tok), "Expected token '$tok'");
        }
        self::assertCount(0, $index->getClassBucket('e'));
        self::assertCount(1, $index->getClassBucket("e\x0bf\xc2\xa0g"));
    }

    public function testDocumentFragmentRightEdgeOverflowTriggersFalse(): void
    {
        $doc = HTMLDocument::createEmpty();
        $frag = $doc->createDocumentFragment();
        $first = $doc->createElement('div');
        $frag->append($first);

        $hugeStride = intdiv(PHP_INT_MAX, 4);
        $index = new DomIndex(quirksMode: false, stride: $hugeStride);
        $index->build($frag);

        // $lo = 2 * $hugeStride, availableSlots = 2 < needed (3) -> returns false
        $next = $doc->createElement('div');
        $frag->append($next);
        self::assertFalse($index->insertSubtreesBetween($frag, $first, null));
    }

    public function testBuildHandlesLargeWhitespaceClassAndSyncTagUpdatesBuckets(): void
    {
        $pad = str_repeat(' ', 20_000);
        $doc = HTMLDocument::createFromString('<!DOCTYPE html><div id="x" class="' . $pad . 'alpha' . $pad . 'beta' . $pad . '">x</div><svg><rect id="r"/></svg>');
        $index = new DomIndex(quirksMode: false);
        $index->build($doc);

        self::assertCount(1, $index->getClassValues('alpha'));
        self::assertCount(1, $index->getClassValues('beta'));

        $div = $doc->getElementById('x');
        self::assertNotNull($div);
        $oldNs = $div->namespaceURI;
        $oldLocal = $div->localName;
        $div->rename('http://www.w3.org/1999/xhtml', 'section');
        $index->syncTag($div, $oldNs, $oldLocal);

        self::assertCount(0, $index->getTagValues('div'));
        self::assertCount(1, $index->getTagValues('section'));

        $rect = $doc->getElementById('r');
        self::assertNotNull($rect);
        $oldRectNs = $rect->namespaceURI;
        $oldRectLocal = $rect->localName;
        $rect->rename(null, 'CustomNode');
        $index->syncTag($rect, $oldRectNs, $oldRectLocal);

        self::assertCount(0, $index->getTagValues('rect'));
        self::assertCount(1, $index->getTagValues('CustomNode'));
    }
}
