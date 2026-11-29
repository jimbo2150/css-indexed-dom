<?php

declare(strict_types=1);

namespace Jimbo2150\CssIndexedDom\Tests\Integration;

use DOMException;
use Jimbo2150\CssIndexedDom\IndexedHtmlDocument;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class SelectorParityTest extends TestCase
{
    private const string FIXTURE_HTML = <<<'HTML'
<!DOCTYPE html>
<html lang="en">
<head><meta charset="utf-8"><title>Parity</title></head>
<body>
    <main id="app" class="container  theme-dark">
        <header id="dup" class="hdr hero">Header 1</header>
        <section id="dup" class="card featured">
            <h2 class="title bg-red-500/50 123">Title</h2>
            <p class="body" lang="en-US">First paragraph</p>
            <p class="body muted" data-role="Summary">Second paragraph</p>
            <ul class="list">
                <li class="item active">One</li>
                <li class="item">Two</li>
                <li class="item disabled">Three</li>
            </ul>
            <div class="__WS_CLASS__">WS</div>
        </section>
        <a class="shared-link" href="#doc">DocLink</a>
        <svg viewBox="0 0 100 100" class="icon">
            <title>SvgTitle</title>
            <a class="shared-link"><rect class="box card" width="10" height="10"/></a>
            <linearGradient id="grad1"><stop offset="0%"/></linearGradient>
        </svg>
        <math><mi>x</mi></math>
    </main>
</body>
</html>
HTML;

    /**
     * @return iterable<string, array{0: string}>
     */
    public static function selectorProvider(): iterable
    {
        $selectors = [
            'tag lower' => 'p',
            'tag upper html' => 'SECTION',
            'class single' => '.card',
            'class multi' => '.item.active',
            'tag + class' => 'li.item',
            'id duplicate' => '#dup',
            'tag + id + class' => 'section#dup.card',
            'escaped tailwind' => '.bg-red-500\/50',
            'escaped numeric class' => '.\31 23',
            'child combinator' => 'main#app > section.card > h2.title',
            'descendant combinator' => 'main .item',
            'adjacent sibling' => 'h2.title + p.body',
            'general sibling' => 'h2.title ~ p.muted',
            'has pseudo' => 'section.card:has(> ul.list > li.active)',
            'not pseudo' => 'li.item:not(.disabled)',
            'is forgiving' => ':is(.hero, .nonexistent, li.active)',
            'where forgiving' => ':where(.hdr, .title)',
            'is nested where' => ':is(.hero, :where(.title, li.active))',
            'is overlapping preorder' => ':is(.item, .active)',
            'is hyphen attr forgiving' => ':is(.hero, p[lang|="en"])',
            'is only hyphen attr' => ':is(p[lang|="en"])',
            'is descendant' => 'section.card :is(h2.title, li.active)',
            'is child' => 'main > :is(.hdr, section.card)',
            'is mixed complex and simple' => ':is(main > .hdr, .title)',
            'is anchored tag conflict' => 'p:is(P.body, div.muted)',
            'is anchored html upper' => 'a:is(A)',
            'is svg case mismatch' => 'linearGradient:is(lineargradient)',
            'is crlf multiline multibranch' => "header.hdr,\r\nmain > :is(.card, .shared-link)",
            'is forgiving unknown pseudo' => ':is(.hero, .title:unknown-pseudo)',
            'is forgiving leading combinator' => ':is(.hero, > .title)',
            'is forgiving consecutive combinator' => ':is(.hero, div > > .title)',
            'is forgiving trailing comma' => ':is(.hero,)',
            'is empty throws' => ':is()',
            'where empty throws' => ':where()',
            'anchored is empty throws' => 'div:is()',
            'pseudo-element double colon throws' => '.title::before',
            'attr hyphen' => 'p[lang|="en"]',
            'attr exact' => 'p[data-role="Summary"]',
            'attr case-insensitive' => 'p[data-role="summary" i]',
            'attr case-sensitive' => 'p[data-role="summary" s]',
            'nth-child of' => 'ul.list > li:nth-child(2n+1 of .item)',
            'nth-last-child of' => 'ul.list > li:nth-last-child(1 of .item)',
            'multi-arg not' => 'li.item:not(.active, .disabled)',
            'has adjacent sibling' => 'p.body:has(+ p.muted)',
            'has general sibling' => 'h2.title:has(~ ul.list)',
            'forgiving is invalid' => ':is(.hero, ???, li.active)',
            'forgiving where invalid' => ':where(123invalid, .title)',
            'overlapping comma list' => 'li.item, li.active, .item.disabled',
            'impossible double id' => '#app#dup',
            'shared html and svg tag lower' => 'a',
            'shared html and svg tag upper' => 'A',
            'shared html and svg title' => 'title',
            'mathml tags' => 'math mi',
            'class ws ascii vs v and nbsp' => '.ws-d',
            'class ws vertical tab not split' => '.ws-e',
            'svg exact camelCase' => 'svg[viewBox] linearGradient',
            'svg wrong case' => 'svg[viewbox] lineargradient',
            'svg tag + class' => 'rect.box',
            'svg upper tag no match' => 'RECT.box',
            'comma list mixed' => 'header.hdr, main > ul.list > li.item:not(.disabled), rect.box',
            'universal' => '*',
            'universal with attr' => '*[data-role]',
            'hybrid bare is' => ':is(.hero, [data-role])',
            'hybrid bare where' => ':where(.hdr, [data-role="Summary"])',
            'hybrid universal is' => '*:is(.card, [href="#doc"])',
            'tier3 descendant universal is' => '* :is(.card, [data-role])',
            'hybrid nested is where' => ':is(.hero, :where(.title, [data-role]))',
            'hybrid reverse multi-branch interleaved' => ':is(.body, .hero, [data-role])',
            'hybrid reverse comma overlap' => '.item, .hero, [data-role]',
            'hybrid reverse multi-branch empty native' => ':is(.title, .hero, [data-nonexistent])',
            'hybrid comma list' => '.hero, [data-role]',
            'hybrid id comma list' => '#app, [data-role]',
            'hybrid multi-native overlap' => ':is(.hero, [data-role], [href])',
            'hybrid tier2 and native' => ':is(main > .hdr, [data-role])',
            'hybrid overlapping tier2 dedup' => ':is(ul.list > .item, ul.list > .active, [data-role])',
            'tier2 overlapping dedup' => 'section.card :is(.item, .active)',
            'hybrid zero-candidate tier2 valid' => 'main > .nonexistent, [data-role]',
            'hybrid zero-candidate tier2 forgiving bogus' => ':is(.nonexistent:bogus, [data-role])',
            'hybrid zero-candidate tier2 strict bogus throws' => '[data-role]:bogus1, .nonexistent:bogus2',
            'hybrid forgiving bogus' => ':is(.hero, :bogus)',
            'hybrid forgiving mixed bogus' => ':is(.hero, [data-role], :bogus)',
            'hybrid strict comma bogus throws' => '.hero, :bogus',
            'hybrid strict ordered bogus throws' => '[data-role]:bogus1, .hero:bogus2',
            'hybrid svg and attr' => 'rect.box, [viewBox]',
            'hybrid empty indexed fast path' => '.nonexistent, [data-role]',
            'hybrid empty native fast path' => '.hero, [data-nonexistent]',
            'hybrid both empty' => ':is(.nonexistent, [data-nonexistent])',
            'comment inside compound' => 'div/*.a*/.body',
            'legacy pseudo-element' => '.title:before',
            'scope pseudo' => ':scope',
            'nested scope' => '.card:has(:scope)',
            'leading utf8 bom' => "\xEF\xBB\xBF.card",
        ];

        foreach ($selectors as $name => $selector) {
            yield $name => [$selector];
        }
    }

    #[DataProvider('selectorProvider')]
    public function testQuerySelectorAndAllMatchNativeHtmlDocumentExactly(string $selector): void
    {
        $html = str_replace(
            '__WS_CLASS__',
            "ws-a\tws-b\nws-c\fws-d\rws-e\vws-f\u{00A0}ws-g",
            self::FIXTURE_HTML,
        );
        $indexed = IndexedHtmlDocument::createFromString($html);
        $native = $indexed->document();

        try {
            $expectedAll = $native->querySelectorAll($selector);
        } catch (DOMException $nativeError) {
            try {
                $indexed->querySelectorAll($selector);
                self::fail('Expected DOMException for selector: ' . $selector);
            } catch (DOMException $actualError) {
                self::assertSame($nativeError->getMessage(), $actualError->getMessage());
            }

            try {
                $indexed->querySelector($selector);
                self::fail('Expected DOMException on querySelector for selector: ' . $selector);
            } catch (DOMException $actualSingleError) {
                self::assertSame($nativeError->getMessage(), $actualSingleError->getMessage());
            }

            return;
        }

        $actualAll = $indexed->querySelectorAll($selector);

        self::assertSame(count($expectedAll), $actualAll->length, 'Count mismatch for selector: ' . $selector);
        foreach ($expectedAll as $i => $expectedNode) {
            self::assertSame($expectedNode, $actualAll->item($i)?->element(), "Element mismatch at index $i for selector: $selector");
        }

        self::assertSame(
            $native->querySelector($selector),
            $indexed->querySelector($selector)?->element(),
            'querySelector mismatch for selector: ' . $selector,
        );
    }
}
