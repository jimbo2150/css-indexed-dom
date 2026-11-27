<?php

declare(strict_types=1);

require __DIR__ . '/../vendor/autoload.php';

use Dom\HTMLDocument;
use Jimbo2150\CssIndexedDom\IndexedHtmlDocument;

/**
 * Generates a realistic ~5,000+ element HTML5 document with cards, lists, inputs,
 * Tailwind-escaped classes, attribute flags, and inline case-sensitive SVG.
 */
function buildFixtureHtml(int $cards = 800): string
{
    $chunks = [
        '<!DOCTYPE html><html lang="en"><head><meta charset="utf-8"><title>Bench</title></head><body>',
        '<main id="app" class="shell container">',
        '<svg viewBox="0 0 100 100" class="icon"><linearGradient id="grad-1"><stop offset="0%"/></linearGradient><rect class="icon-box" width="10" height="10"/></svg>',
    ];

    for ($i = 0; $i < $cards; $i++) {
        $featured = ($i % 25 === 0) ? ' featured' : '';
        $kind = ($i % 10 === 0) ? 'Primary' : 'Secondary';
        $state = ($i % 8 === 0) ? 'open' : 'closed';
        $checked = ($i % 20 === 0) ? ' checked disabled' : '';
        $extraClass = ($i % 30 === 0) ? ' bg-red-500/50' : '';

        $chunks[] = sprintf(
            '<section id="card-%d" class="card%s%s" data-state="%s">'
            . '<header class="card-hd"><h2 class="title">Item %d</h2></header>'
            . '<p class="body" lang="en-US" data-kind="%s">Summary</p>'
            . '<ul class="list"><li class="item active">A</li><li class="item">B</li></ul>'
            . '<input type="checkbox"%s>'
            . '<span class="badge empty-slot"></span>'
            . '</section>',
            $i,
            $featured,
            $extraClass,
            $state,
            $i,
            $kind,
            $checked,
        );
    }

    $chunks[] = '</main></body></html>';

    return implode('', $chunks);
}

/**
 * Returns 50 verified Selectors Level 1-4 queries (simple, advanced, and complex).
 * Every prefix of 5, 10, 20, 30, 40, and 50 includes a balanced mix of tiers and L4 features.
 *
 * @return list<array{0: string, 1: bool}> [selector, singleQuerySelector]
 */
function queryWorkload50(): array
{
    return [
        // 1..5: initial 5-query mix (simple, #id, :has, :is, attr L4 i)
        ['.featured', false],
        ['#card-750', true],
        ['section.card.featured:has(> header.card-hd > h2.title)', false],
        ['section.card :is(h2.title, span.badge)', false],
        ['p[data-kind="primary" i]', false],

        // 6..10: expands to 10-query mix (:where, :not L4, :nth-child of, SVG, sibling)
        ['main :where(article, section).card.featured', false],
        ['li.item:not(.disabled, :last-child)', false],
        ['li:nth-child(1 of .item)', false],
        ['svg[viewBox] linearGradient', false],
        ['h2.title + p.body', true],

        // 11..20: expands to 20-query mix (Tailwind, [lang|=], :checked:disabled, :nth-last-child of, :root, comma)
        ['.bg-red-500\/50', false],
        ['p[lang|="en"]', false],
        ['input:checked:disabled', false],
        ['li:nth-last-child(1 of .item)', false],
        [':root > body > main#app', true],
        ['section.card.featured', false],
        ['span.empty-slot:empty', false],
        ['p[data-kind="Primary" s]', false],
        ['main:has(> section.featured) li.item.active', false],
        ['header.card-hd, section.featured > p.body, rect.icon-box', false],

        // 21..30: expands to 30-query mix
        ['section.card[data-state="open"]', false],
        ['#card-200', true],
        ['ul.list > li.item:first-of-type', false],
        ['main#app > section.featured ~ section.card', false],
        ['.card.bg-red-500\/50', false],
        ['section.card:not(.featured):has(input:disabled)', false],
        ['header.card-hd ~ ul.list > li.active', false],
        ['p.body[data-kind="primary" i]', false],
        ['svg.icon > rect.icon-box', true],
        [':is(.featured, .bg-red-500\/50)', false],

        // 31..40: expands to 40-query mix
        ['.badge', false],
        ['#card-500', true],
        ['section#card-100.card.featured', true],
        ['main > section:has(> input:checked)', false],
        ['li.item:not(.active)', false],
        ['section.card:empty', false],
        ['p[data-kind="Secondary" s]', false],
        ['ul.list > li:nth-child(2 of .item)', false],
        ['div.missing div', true],
        ['h2.title, li.active, rect.icon-box', false],

        // 41..50: expands to 50-query mix
        ['.card-hd', false],
        ['#card-0', true],
        ['main > section.card > p.body[lang|="en"]', false],
        ['section.featured:has(span.badge:empty)', false],
        [':where(header.card-hd, p.body).title', false],
        ['input[type="checkbox"]:checked:disabled', false],
        ['svg[viewBox] > linearGradient#grad-1', true],
        ['section.card.bg-red-500\/50:has(li.active)', false],
        ['main#app li.item.active:not(.disabled)', false],
        ['#card-10, #card-20, section.featured > header.card-hd', false],
    ];
}

/**
 * @param list<array{0: string, 1: bool}> $queries
 */
function runQueriesNative(HTMLDocument $doc, array $queries): void
{
    foreach ($queries as [$selector, $single]) {
        if ($single) {
            $doc->querySelector($selector);
        } else {
            $doc->querySelectorAll($selector);
        }
    }
}

/**
 * @param list<array{0: string, 1: bool}> $queries
 */
function runQueriesIndexed(IndexedHtmlDocument $doc, array $queries): void
{
    foreach ($queries as [$selector, $single]) {
        if ($single) {
            $doc->querySelector($selector);
        } else {
            $doc->querySelectorAll($selector);
        }
    }
}

function measureAvgMs(callable $fn, int $iterations): float
{
    $fn(); // warmup
    $start = hrtime(true);
    for ($i = 0; $i < $iterations; $i++) {
        $fn();
    }

    return (hrtime(true) - $start) / 1_000_000.0 / $iterations;
}

function formatPrev(?float $prev, float $curr): string
{
    if ($prev === null) {
        return '       n/a       ';
    }
    $ratio = $curr > 0.0 ? $prev / $curr : 0.0;

    return sprintf('%6.3f ms (%5.2fx)', $prev, $ratio);
}

$record = in_array('--record', $argv ?? [], true);
$baselinePath = __DIR__ . '/baseline.json';

/** @var ?array<string, mixed> $previous */
$previous = null;
if (is_file($baselinePath)) {
    $decoded = json_decode((string) file_get_contents($baselinePath), true);
    if (is_array($decoded)) {
        $previous = $decoded;
    }
}

$html = buildFixtureHtml(800);
$workload50 = queryWorkload50();
$nativeDoc = HTMLDocument::createFromString($html);
$indexedDoc = IndexedHtmlDocument::createFromString($html);
$stats = $indexedDoc->indexStats();

// Parity pre-check across all 50 queries
foreach ($workload50 as $idx => [$selector, $single]) {
    if ($single) {
        $nPath = $nativeDoc->querySelector($selector)?->getNodePath();
        $iPath = $indexedDoc->querySelector($selector)?->getNodePath();
        if ($nPath !== $iPath) {
            fwrite(STDERR, sprintf("Parity mismatch on query #%d (%s): native=%s indexed=%s\n", $idx + 1, $selector, $nPath ?? 'null', $iPath ?? 'null'));
            exit(1);
        }
    } else {
        $nCount = count($nativeDoc->querySelectorAll($selector));
        $iCount = $indexedDoc->querySelectorAll($selector)->length;
        if ($nCount !== $iCount) {
            fwrite(STDERR, sprintf("Count parity mismatch on query #%d (%s): native=%d indexed=%d\n", $idx + 1, $selector, $nCount, $iCount));
            exit(1);
        }
    }
}

$queryCounts = [1, 5, 10, 20, 30, 40, 50];
$e2eResults = [];
$warmResults = [];

foreach ($queryCounts as $count) {
    $batch = $count === 1 ? [['.featured', false]] : array_slice($workload50, 0, $count);
    $e2eIters = 15;
    $warmIters = 40;

    $bareE2e = measureAvgMs(static function () use ($html, $batch): void {
        $d = HTMLDocument::createFromString($html);
        runQueriesNative($d, $batch);
    }, $e2eIters);

    $currE2e = measureAvgMs(static function () use ($html, $batch): void {
        $d = IndexedHtmlDocument::createFromString($html);
        runQueriesIndexed($d, $batch);
    }, $e2eIters);

    $bareWarm = measureAvgMs(static function () use ($nativeDoc, $batch): void {
        runQueriesNative($nativeDoc, $batch);
    }, $warmIters);

    $currWarm = measureAvgMs(static function () use ($indexedDoc, $batch): void {
        runQueriesIndexed($indexedDoc, $batch);
    }, $warmIters);

    $e2eResults[(string) $count] = ['bare_ms' => $bareE2e, 'curr_ms' => $currE2e];
    $warmResults[(string) $count] = ['bare_ms' => $bareWarm, 'curr_ms' => $currWarm];
}

// 200x incremental fragment append + .featured query vs rebuild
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
    $sec = $rebDoc->document()->createElement('section');
    $sec->className = 'card featured';
    $rebMain->append($sec);
    $rebDoc->invalidate();
    $rebDoc->querySelectorAll('.featured');
}
$rebMs = (hrtime(true) - $rebStart) / 1_000_000.0;

echo sprintf(
    "PHP %s | Elements: %d | Classes: %d | Tags: %d | IDs: %d | Prev Baseline: %s\n",
    PHP_VERSION,
    $stats->elementCount,
    $stats->classCount,
    $stats->tagCount,
    $stats->idCount,
    is_array($previous) && isset($previous['git_sha']) && is_string($previous['git_sha']) ? $previous['git_sha'] : 'none',
);
echo str_repeat('=', 96) . "\n";
echo "WARM QUERIES (ms / batch run on pre-parsed DOM)\n";
echo sprintf("%-8s | %-12s | %-18s | %-12s | %-14s\n", 'Queries', 'Bare DOM', 'Prev Version', 'Current', 'vs Bare DOM');
echo str_repeat('-', 96) . "\n";

foreach ($queryCounts as $count) {
    $k = (string) $count;
    $bare = $warmResults[$k]['bare_ms'];
    $curr = $warmResults[$k]['curr_ms'];
    /** @var ?float $prevVal */
    $prevVal = is_array($previous) && isset($previous['warm'][$k]['curr_ms']) && is_numeric($previous['warm'][$k]['curr_ms'])
        ? (float) $previous['warm'][$k]['curr_ms']
        : null;
    $speedup = $curr > 0.0 ? $bare / $curr : 0.0;
    echo sprintf("%-8s | %9.3f ms | %s | %9.3f ms | %6.2fx\n", $count === 1 ? '1 (.cls)' : (string) $count, $bare, formatPrev($prevVal, $curr), $curr, $speedup);
}

echo "\nEND-TO-END (cold parse + index build + N queries, ms / run)\n";
echo sprintf("%-8s | %-12s | %-18s | %-12s | %-14s\n", 'Queries', 'Bare DOM', 'Prev Version', 'Current', 'vs Bare DOM');
echo str_repeat('-', 96) . "\n";

foreach ($queryCounts as $count) {
    $k = (string) $count;
    $bare = $e2eResults[$k]['bare_ms'];
    $curr = $e2eResults[$k]['curr_ms'];
    /** @var ?float $prevVal */
    $prevVal = is_array($previous) && isset($previous['e2e'][$k]['curr_ms']) && is_numeric($previous['e2e'][$k]['curr_ms'])
        ? (float) $previous['e2e'][$k]['curr_ms']
        : null;
    $speedup = $curr > 0.0 ? $bare / $curr : 0.0;
    echo sprintf("%-8s | %9.3f ms | %s | %9.3f ms | %6.2fx\n", $count === 1 ? '1 (.cls)' : (string) $count, $bare, formatPrev($prevVal, $curr), $curr, $speedup);
}

echo "\nMUTATION + QUERY (200x fragment append + .featured query)\n";
echo sprintf("Full rebuild: %7.2f ms | O(subtree) Incremental: %7.2f ms | %6.2fx (rebuilds: %d)\n", $rebMs, $incMs, $incMs > 0.0 ? $rebMs / $incMs : 0.0, $mutIndexed->indexStats()->rebuildCount);

if ($record) {
    $sha = trim((string) @shell_exec('git rev-parse --short HEAD 2>/dev/null'));
    $payload = [
        'recorded_at' => gmdate('c'),
        'git_sha' => $sha !== '' ? $sha : 'unknown',
        'php_version' => PHP_VERSION,
        'elements' => $stats->elementCount,
        'warm' => $warmResults,
        'e2e' => $e2eResults,
        'mutation_200x' => [
            'rebuild_ms' => $rebMs,
            'incremental_ms' => $incMs,
            'rebuilds' => $mutIndexed->indexStats()->rebuildCount,
        ],
    ];
    file_put_contents($baselinePath, json_encode($payload, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR) . "\n");
    echo "\nRecorded baseline to benchmarks/baseline.json\n";
}
