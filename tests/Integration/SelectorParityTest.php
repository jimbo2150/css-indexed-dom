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
            <p class="body muted" data-role="summary">Second paragraph</p>
            <ul class="list">
                <li class="item active">One</li>
                <li class="item">Two</li>
                <li class="item disabled">Three</li>
            </ul>
        </section>
        <svg viewBox="0 0 100 100" class="icon">
            <linearGradient id="grad1"><stop offset="0%"/></linearGradient>
            <rect class="box card" width="10" height="10"/>
        </svg>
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
            'attr hyphen' => 'p[lang|="en"]',
            'attr exact' => 'p[data-role="summary"]',
            'svg exact camelCase' => 'svg[viewBox] linearGradient',
            'svg wrong case' => 'svg[viewbox] lineargradient',
            'svg tag + class' => 'rect.box',
            'svg upper tag no match' => 'RECT.box',
            'comma list mixed' => 'header.hdr, main > ul.list > li.item:not(.disabled), rect.box',
            'universal' => '*',
            'universal with attr' => '*[data-role]',
            'comment inside compound' => 'div/*.a*/.body',
            'legacy pseudo-element' => '.title:before',
            'scope pseudo' => ':scope',
            'nested scope' => '.card:has(:scope)',
        ];

        foreach ($selectors as $name => $selector) {
            yield $name => [$selector];
        }
    }

    #[DataProvider('selectorProvider')]
    public function testQuerySelectorAndAllMatchNativeHtmlDocumentExactly(string $selector): void
    {
        $indexed = IndexedHtmlDocument::createFromString(self::FIXTURE_HTML);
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
            self::assertSame($expectedNode, $actualAll->item($i), "Element mismatch at index $i for selector: $selector");
        }

        self::assertSame(
            $native->querySelector($selector),
            $indexed->querySelector($selector),
            'querySelector mismatch for selector: ' . $selector,
        );
    }
}
