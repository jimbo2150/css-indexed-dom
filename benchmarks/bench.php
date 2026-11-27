<?php

declare(strict_types=1);

require __DIR__ . '/../vendor/autoload.php';

use Dom\HTMLDocument;
use Jimbo2150\CssIndexedDom\IndexedHtmlDocument;

/**
 * Generates a synthetic HTML5 document with ~5,000 elements.
 */
function buildFixtureHtml(int $cards = 1000): string
{
    $chunks = ['<!DOCTYPE html><html lang="en"><head><meta charset="utf-8"><title>Bench</title></head><body><main id="app" class="shell">'];
    for ($i = 0; $i < $cards; $i++) {
        $featured = ($i % 25 === 0) ? ' featured' : '';
        $state = ($i % 10 === 0) ? 'open' : 'closed';
        $chunks[] = sprintf(
            '<section id="card-%d" class="card%s" data-state="%s"><header class="card-hd"><h2 class="title">Item %d</h2></header><div class="card-bd"><span class="badge">tag</span></div></section>',
            $i,
            $featured,
            $state,
            $i,
        );
    }
    $chunks[] = '</main></body></html>';

    return implode('', $chunks);
}

function measureMs(callable $fn, int $iterations): float
{
    $start = hrtime(true);
    for ($i = 0; $i < $iterations; $i++) {
        $fn();
    }
    $elapsedNs = hrtime(true) - $start;

    return $elapsedNs / 1_000_000.0;
}

$html = buildFixtureHtml(1000);

// 1. Parse + Eager Index build cost
$parseNativeMs = measureMs(static function () use ($html): void {
    HTMLDocument::createFromString($html);
}, 20);
$parseIndexedMs = measureMs(static function () use ($html): void {
    IndexedHtmlDocument::createFromString($html);
}, 20);

$native = HTMLDocument::createFromString($html);
$indexed = IndexedHtmlDocument::createFromString($html);
$stats = $indexed->indexStats();

echo sprintf("PHP %s | Elements: %d | Classes: %d | Tags: %d | IDs: %d\n", PHP_VERSION, $stats->elementCount, $stats->classCount, $stats->tagCount, $stats->idCount);
echo str_repeat('-', 78) . "\n";
echo sprintf("Cold parse (20x)   Native: %7.2f ms | Eager Indexed: %7.2f ms (overhead: %+.2f ms/doc)\n", $parseNativeMs, $parseIndexedMs, ($parseIndexedMs - $parseNativeMs) / 20);

$scenarios = [
    'Tier 1: .featured (40 hits, 500x)' => ['.featured', 500, false],
    'Tier 1: section.card.featured (40 hits, 500x)' => ['section.card.featured', 500, false],
    'Tier 1: querySelector(#card-750) (500x)' => ['#card-750', 500, true],
    'Tier 2: main > section.featured:has(span.badge) (500x)' => ['main > section.featured:has(span.badge)', 500, false],
    'Tier 2: worst-case no-match querySelector(div.missing div) (500x)' => ['div.missing div', 500, true],
    'Tier 3: [data-state="open"] fallback (200x)' => ['[data-state="open"]', 200, false],
];

foreach ($scenarios as $label => [$selector, $iters, $single]) {
    $nativeMs = measureMs(static function () use ($native, $selector, $single): void {
        if ($single) {
            $native->querySelector($selector);
        } else {
            $native->querySelectorAll($selector);
        }
    }, $iters);

    $indexedMs = measureMs(static function () use ($indexed, $selector, $single): void {
        if ($single) {
            $indexed->querySelector($selector);
        } else {
            $indexed->querySelectorAll($selector);
        }
    }, $iters);

    $speedup = $indexedMs > 0.0 ? $nativeMs / $indexedMs : 0.0;
    echo sprintf("%-62s Native: %7.2f ms | Indexed: %7.2f ms | %6.2fx\n", $label, $nativeMs, $indexedMs, $speedup);
}

// Incremental mutation + query loop vs full rebuild
$mutIndexed = IndexedHtmlDocument::createFromString($html);
$main = $mutIndexed->getElementById('app');
assert($main !== null);
$incStart = hrtime(true);
for ($i = 0; $i < 200; $i++) {
    $frag = $mutIndexed->createFragment('<section class="card featured"><span class="badge">new</span></section>');
    $mutIndexed->append($main, $frag);
    $mutIndexed->querySelectorAll('.featured');
}
$incMs = (hrtime(true) - $incStart) / 1_000_000.0;

$rebDoc = IndexedHtmlDocument::createFromString($html);
$rebMain = $rebDoc->getElementById('app');
assert($rebMain !== null);
$rebStart = hrtime(true);
for ($i = 0; $i < 200; $i++) {
    $frag = $rebDoc->document()->createDocumentFragment();
    $sec = $rebDoc->document()->createElement('section');
    $sec->className = 'card featured';
    $rebMain->append($sec);
    $rebDoc->invalidate();
    $rebDoc->querySelectorAll('.featured');
}
$rebMs = (hrtime(true) - $rebStart) / 1_000_000.0;

echo sprintf(
    "%-62s Rebuild: %6.2f ms | O(subtree) Inc: %6.2f ms | %6.2fx (rebuilds: %d)\n",
    '200x fragment append + .featured query',
    $rebMs,
    $incMs,
    $incMs > 0.0 ? $rebMs / $incMs : 0.0,
    $mutIndexed->indexStats()->rebuildCount,
);
