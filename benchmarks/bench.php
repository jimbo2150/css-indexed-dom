<?php

declare(strict_types=1);

require __DIR__ . '/../vendor/autoload.php';

use Dom\HTMLDocument;
use Jimbo2150\CssIndexedDom\IndexedHtmlDocument;
use Jimbo2150\CssIndexedDom\Internal\SelectorPlanner;

/** @var list<string> */
const MEDIA_TAGS = [
    'img',
    'picture',
    'source',
    'figure',
    'figcaption',
    'svg',
    'path',
    'rect',
    'lineargradient',
    'stop',
    'video',
    'audio',
    'iframe',
];

/**
 * Generates a realistic modern web page with exact `$targetElements` count and ~30-38% media elements.
 */
function buildModernWebsiteHtml(int $targetElements): string
{
    // Fixed chrome: html(1)+head(1)+meta(1)+title(1)+body(1) = 5
    // + header(12) + main/hero/feed(13) + aside(6) + footer(3) = 39 elements total
    $chromeCount = 39;
    $cardSize = 18;
    $remaining = max(0, $targetElements - $chromeCount);
    $cardCount = intdiv($remaining, $cardSize);
    $fillerCount = $remaining - ($cardCount * $cardSize);
    $midIdx = intdiv($cardCount, 2);

    $header = '<header id="site-header" class="site-header">'
        . '<nav class="main-nav">'
        . '<a class="brand" href="/">'
        . '<svg viewBox="0 0 120 32" class="icon brand-logo"><linearGradient id="brand-grad"><stop offset="0%"/></linearGradient><rect class="icon-box" width="10" height="10"/></svg>'
        . '</a>'
        . '<a class="nav-link" href="/articles">Articles</a>'
        . '<a class="nav-link" href="/media">Media</a>'
        . '<form class="search-form"><input type="search" name="q"><button type="submit">Go</button></form>'
        . '</nav>'
        . '</header>';

    $hero = '<section id="hero" class="hero featured">'
        . '<figure class="media"><picture><source type="image/webp" srcset="hero.webp"><img loading="eager" alt="Hero"></picture><figcaption>Featured</figcaption></figure>'
        . '<video poster="hero.jpg"><source src="hero.mp4" type="video/mp4"></video>'
        . '<h1>Modern Web Feed</h1>'
        . '<p class="lead" lang="en-US">Curated articles and rich media.</p>'
        . '<a class="cta" href="#feed">Explore</a>'
        . '</section>';

    $cards = [];
    for ($i = 0; $i < $cardCount; $i++) {
        $id = match (true) {
            $i === 0 => 'card-first',
            $i === $midIdx => 'card-mid',
            $i === $cardCount - 1 => 'card-last',
            default => 'card-' . $i,
        };
        $featured = ($i % 15 === 0) ? ' featured' : '';
        $kind = ($i % 8 === 0) ? 'Primary' : 'Secondary';
        $state = ($i % 6 === 0) ? 'open' : 'closed';
        $checked = ($i % 12 === 0) ? ' checked disabled' : '';
        $extraClass = ($i % 20 === 0) ? ' bg-red-500/50' : '';

        $cards[] = sprintf(
            '<article id="%s" class="card%s%s" data-state="%s">'
            . '<figure class="media"><picture><source type="image/avif" srcset="img-%d.avif"><img loading="lazy" width="640" height="360" alt="Media %d"></picture><figcaption>Caption %d</figcaption></figure>'
            . '<header class="card-hd"><h2 class="title">Story %d</h2></header>'
            . '<p class="body" lang="en-US" data-kind="%s">Article body text %d</p>'
            . '<ul class="list"><li class="item active">Primary</li><li class="item">Secondary</li></ul>'
            . '<input type="checkbox"%s>'
            . '<span class="badge empty-slot"></span>'
            . '<footer class="card-ft"><a href="https://example.com/%d">Read</a><svg viewBox="0 0 24 24" class="icon"><path d="M0 0h24v24H0z"/></svg></footer>'
            . '</article>',
            $id,
            $featured,
            $extraClass,
            $state,
            $i,
            $i,
            $i,
            $i,
            $kind,
            $i,
            $checked,
            $i,
        );
    }

    $fillers = [];
    for ($j = 0; $j < $fillerCount; $j++) {
        $fillers[] = ($j % 3 === 0)
            ? sprintf('<img loading="lazy" alt="Thumb %d">', $j)
            : sprintf('<span class="aside-tag">Tag %d</span>', $j);
    }

    return '<!DOCTYPE html><html lang="en"><head><meta charset="utf-8"><title>Modern Site Benchmark</title></head><body>'
        . $header
        . '<main id="app" class="shell container">'
        . $hero
        . '<div id="feed" class="feed">' . implode('', $cards) . '</div>'
        . '</main>'
        . '<aside id="sidebar" class="sidebar">'
        . '<figure class="media"><img loading="lazy" alt="Promo"></figure>'
        . '<form id="newsletter"><input type="email" name="email"><button type="submit">Subscribe</button></form>'
        . implode('', $fillers)
        . '</aside>'
        . '<footer id="site-footer" class="site-footer"><p class="copyright">2026</p><a class="footer-link" href="/about">About</a></footer>'
        . '</body></html>';
}

/**
 * Returns 50 verified Selectors Level 1-4 queries (simple, advanced, media-aware, and complex).
 *
 * @return list<array{0: string, 1: bool}> [selector, singleQuerySelector]
 */
function queryWorkload50(): array
{
    return [
        // 1..5
        ['.featured', false],
        ['#card-last', true],
        ['article.card.featured:has(> header.card-hd > h2.title)', false],
        ['article.card :is(h2.title, span.badge)', false],
        ['p[data-kind="primary" i]', false],

        // 6..10
        ['main :where(section, article).card.featured', false],
        ['li.item:not(.disabled, :last-child)', false],
        ['li:nth-child(1 of .item)', false],
        ['figure.media:has(> picture > img[loading="lazy"])', false],
        ['header.card-hd + p.body', true],

        // 11..20
        ['.bg-red-500\/50', false],
        ['p[lang|="en"]', false],
        ['input:checked:disabled', false],
        ['li:nth-last-child(1 of .item)', false],
        [':root > body > main#app', true],
        ['article.card.featured', false],
        ['span.empty-slot:empty', false],
        ['p[data-kind="Primary" s]', false],
        ['main:has(> #feed > article.featured) li.item.active', false],
        ['header.card-hd, article.featured > p.body, rect.icon-box', false],

        // 21..30
        ['article.card[data-state="open"]', false],
        ['#card-mid', true],
        ['ul.list > li.item:first-of-type', false],
        ['main#app #feed > article.featured ~ article.card', false],
        ['.card.bg-red-500\/50', false],
        ['article.card:not(.featured):has(input:disabled)', false],
        ['header.card-hd ~ ul.list > li.active', false],
        ['p.body[data-kind="primary" i]', false],
        ['svg.brand-logo > rect.icon-box', true],
        [':is(.featured, .bg-red-500\/50)', false],

        // 31..40
        ['.badge', false],
        ['#card-first', true],
        ['article.card.featured > figure.media > picture > source[type^="image/"]', false],
        ['main img[alt]:not([alt=""])', false],
        ['li.item:not(.active)', false],
        ['article.card:empty', false],
        ['p[data-kind="Secondary" s]', false],
        ['ul.list > li:nth-child(2 of .item)', false],
        ['div.missing div', true],
        ['h2.title, li.active, rect.icon-box', false],

        // 41..50
        ['.card-hd', false],
        ['#hero', true],
        ['main article.card > p.body[lang|="en"]', false],
        ['article.featured:has(span.badge:empty)', false],
        [':where(header.card-hd, footer.card-ft) a[href^="https://"]', false],
        ['input[type="checkbox"]:checked:disabled', false],
        ['svg[viewBox] > linearGradient#brand-grad', true],
        ['article.card.bg-red-500\/50:has(li.active)', false],
        ['main#app li.item.active:not(.disabled)', false],
        ['#card-first, #card-mid, section.hero:has(> video)', false],
    ];
}

function countMediaElements(HTMLDocument $doc): int
{
    return count($doc->querySelectorAll(implode(', ', MEDIA_TAGS)));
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
    gc_collect_cycles();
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

/**
 * @param ?array<mixed> $baseline
 */
function extractBaselineMs(?array $baseline, string $sizeKey, string $mode, string $queryKey): ?float
{
    if (!is_array($baseline)) {
        return null;
    }
    $sizes = $baseline['sizes'] ?? null;
    if (!is_array($sizes)) {
        return null;
    }
    $sizeEntry = $sizes[$sizeKey] ?? null;
    if (!is_array($sizeEntry)) {
        return null;
    }
    $modeEntry = $sizeEntry[$mode] ?? null;
    if (!is_array($modeEntry)) {
        return null;
    }
    $queryEntry = $modeEntry[$queryKey] ?? null;
    if (!is_array($queryEntry)) {
        return null;
    }
    $currMs = $queryEntry['curr_ms'] ?? null;

    return is_numeric($currMs) ? (float) $currMs : null;
}

$args = $argv ?? [];
$workload50 = queryWorkload50();

if (in_array('--list-queries', $args, true)) {
    $planner = SelectorPlanner::shared();
    foreach ($workload50 as $i => [$selector, $single]) {
        $plan = $planner->plan($selector);
        $tier = match (true) {
            $plan->nativeFallback => 'Tier 3 (Native)',
            $plan->nativeSelector !== null => 'Tier 2+3 (Hybrid Native)',
            array_all($plan->branches, static fn($b): bool => $b->isPureSimple) => 'Tier 1 (Pure Index)',
            default => 'Tier 2 (Hybrid)',
        };
        echo sprintf(
            "#%02d | %-16s | %-24s | %s\n",
            $i + 1,
            $single ? 'querySelector' : 'querySelectorAll',
            $tier,
            $selector,
        );
    }
    exit(0);
}

$targetSizes = [300, 600, 1200, 2500, 3300, 4700];
foreach ($args as $arg) {
    if (str_starts_with($arg, '--sizes=')) {
        $parsed = array_values(array_filter(array_map('intval', explode(',', substr($arg, 8))), static fn(int $n): bool => $n > 0));
        if ($parsed !== []) {
            $targetSizes = $parsed;
        }
    }
}

if (in_array('--hybrid-native', $args, true)) {
    /** @var list<array{0: string, 1: string, 2: bool}> $hybridCases [label, selector, single] */
    $hybridCases = [
        ['Rare :is() + attr', ':is(.featured, [data-state="open"])', false],
        ['Common :is() + attr', ':is(.item, [data-state])', false],
        ['Comma list + attr', '.featured, [data-state="open"]', false],
        ['5 classes + attr :is()', ':is(.featured, .cta, .brand, .nav-link, .badge, [data-state="open"])', false],
        ['Zero-match :is()', ':is(.nonexistent, [data-nonexistent])', false],
        ['High-cardinality [class]', ':is(.featured, [class])', false],
        ['querySelector() early hit', ':is(.brand, [data-nonexistent])', true],
    ];

    echo sprintf("PHP %s | Hybrid-Native Benchmark | Sizes: %s\n", PHP_VERSION, implode(', ', $targetSizes));

    $planner = SelectorPlanner::shared();
    foreach ($targetSizes as $size) {
        $html = buildModernWebsiteHtml($size);
        $nativeDoc = HTMLDocument::createFromString($html);
        $indexedDoc = IndexedHtmlDocument::createFromString($html);
        if ($indexedDoc->indexStats()->elementCount !== $size) {
            fwrite(STDERR, sprintf("Hybrid-native fixture size mismatch: expected %d elements, got %d\n", $size, $indexedDoc->indexStats()->elementCount));
            exit(1);
        }
        $iters = $size <= 1200 ? 400 : 200;

        echo "\n" . str_repeat('=', 96) . "\n";
        echo sprintf("DOM SIZE: %d elements (iterations: %d)\n", $size, $iters);
        echo str_repeat('-', 96) . "\n";
        echo sprintf("%-28s | %-10s | %-10s | %-10s | %-8s\n", 'Query', 'Bare DOM', 'Current', 'Speedup', 'Matches');

        foreach ($hybridCases as [$label, $selector, $single]) {
            $plan = $planner->plan($selector);
            if ($plan->nativeFallback || $plan->nativeSelector === null) {
                fwrite(STDERR, sprintf("Expected hybrid-native plan for %s (%s)\n", $label, $selector));
                exit(1);
            }
            if ($single) {
                $nPath = $nativeDoc->querySelector($selector)?->getNodePath();
                $iPath = $indexedDoc->querySelector($selector)?->getNodePath();
                if ($nPath !== $iPath) {
                    fwrite(STDERR, sprintf("Hybrid-native parity mismatch on %s (%s)\n", $label, $selector));
                    exit(1);
                }
                $matches = $nPath !== null ? 1 : 0;
                $bareUs = measureAvgMs(static fn() => $nativeDoc->querySelector($selector), $iters) * 1000.0;
                $currUs = measureAvgMs(static fn() => $indexedDoc->querySelector($selector), $iters) * 1000.0;
            } else {
                $nList = $nativeDoc->querySelectorAll($selector);
                $iList = $indexedDoc->querySelectorAll($selector);
                $nCount = count($nList);
                if ($nCount !== $iList->length) {
                    fwrite(STDERR, sprintf("Hybrid-native count mismatch on %s: native=%d indexed=%d\n", $label, $nCount, $iList->length));
                    exit(1);
                }
                for ($k = 0; $k < $nCount; $k++) {
                    if ($nList->item($k)?->getNodePath() !== $iList->item($k)?->getNodePath()) {
                        fwrite(STDERR, sprintf("Hybrid-native path mismatch on %s at %d\n", $label, $k));
                        exit(1);
                    }
                }
                $matches = $nCount;
                $bareUs = measureAvgMs(static fn() => $nativeDoc->querySelectorAll($selector), $iters) * 1000.0;
                $currUs = measureAvgMs(static fn() => $indexedDoc->querySelectorAll($selector), $iters) * 1000.0;
            }

            $ratio = $currUs > 0.0 ? $bareUs / $currUs : 0.0;
            echo sprintf("%-28s | %7.2f us | %7.2f us | %6.2fx | %d\n", $label, $bareUs, $currUs, $ratio, $matches);
        }
    }
    exit(0);
}

$record = in_array('--record', $args, true);
$baselinePath = __DIR__ . '/baseline.json';

/** @var ?array<string, mixed> $previous */
$previous = null;
if (is_file($baselinePath)) {
    $decoded = json_decode((string) file_get_contents($baselinePath), true);
    if (is_array($decoded)) {
        $previous = $decoded;
    }
}

$queryCounts = [1, 5, 10, 20, 30, 40, 50];
$recordedSizes = [];
$prevSha = is_array($previous) && isset($previous['git_sha']) && is_string($previous['git_sha']) ? $previous['git_sha'] : 'none';

echo sprintf("PHP %s | Prev Baseline: %s | Sizes: %s\n", PHP_VERSION, $prevSha, implode(', ', $targetSizes));

foreach ($targetSizes as $size) {
    $html = buildModernWebsiteHtml($size);
    $nativeDoc = HTMLDocument::createFromString($html);
    $indexedDoc = IndexedHtmlDocument::createFromString($html);
    $stats = $indexedDoc->indexStats();

    if ($stats->elementCount !== $size) {
        fwrite(STDERR, sprintf("Fixture size mismatch: expected %d elements, got %d\n", $size, $stats->elementCount));
        exit(1);
    }

    $mediaCount = countMediaElements($nativeDoc);
    $mediaPct = ($mediaCount / $stats->elementCount) * 100.0;

    // Parity pre-check across all 50 queries
    foreach ($workload50 as $idx => [$selector, $single]) {
        if ($single) {
            $nPath = $nativeDoc->querySelector($selector)?->getNodePath();
            $iPath = $indexedDoc->querySelector($selector)?->getNodePath();
            if ($nPath !== $iPath) {
                fwrite(STDERR, sprintf("Size %d parity mismatch on query #%d (%s): native=%s indexed=%s\n", $size, $idx + 1, $selector, $nPath ?? 'null', $iPath ?? 'null'));
                exit(1);
            }
        } else {
            $nList = $nativeDoc->querySelectorAll($selector);
            $iList = $indexedDoc->querySelectorAll($selector);
            $nCount = count($nList);
            $iCount = $iList->length;
            if ($nCount !== $iCount) {
                fwrite(STDERR, sprintf("Size %d count parity mismatch on query #%d (%s): native=%d indexed=%d\n", $size, $idx + 1, $selector, $nCount, $iCount));
                exit(1);
            }
            for ($k = 0; $k < $nCount; $k++) {
                $nPath = $nList->item($k)?->getNodePath();
                $iPath = $iList->item($k)?->getNodePath();
                if ($nPath !== $iPath) {
                    fwrite(STDERR, sprintf("Size %d path parity mismatch on query #%d (%s) at index %d: native=%s indexed=%s\n", $size, $idx + 1, $selector, $k, $nPath ?? 'null', $iPath ?? 'null'));
                    exit(1);
                }
            }
        }
    }

    $e2eResults = [];
    $warmResults = [];
    $e2eIters = $size <= 1200 ? 25 : 15;
    $warmIters = $size <= 1200 ? 60 : 40;

    foreach ($queryCounts as $count) {
        $batch = $count === 1 ? [['.featured', false]] : array_slice($workload50, 0, $count);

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

    echo "\n" . str_repeat('=', 96) . "\n";
    echo sprintf(
        "DOM SIZE: %d elements | Media: %d (%.1f%%) | Classes: %d | Tags: %d | IDs: %d\n",
        $stats->elementCount,
        $mediaCount,
        $mediaPct,
        $stats->classCount,
        $stats->tagCount,
        $stats->idCount,
    );
    echo str_repeat('-', 96) . "\n";
    echo "WARM QUERIES (ms / batch run on pre-parsed DOM)\n";
    echo sprintf("%-8s | %-12s | %-18s | %-12s | %-14s\n", 'Queries', 'Bare DOM', 'Prev Version', 'Current', 'vs Bare DOM');

    $sizeKey = (string) $size;
    foreach ($queryCounts as $count) {
        $k = (string) $count;
        $bare = $warmResults[$k]['bare_ms'];
        $curr = $warmResults[$k]['curr_ms'];
        $prevVal = extractBaselineMs($previous, $sizeKey, 'warm', $k);
        $speedup = $curr > 0.0 ? $bare / $curr : 0.0;
        echo sprintf("%-8s | %9.3f ms | %s | %9.3f ms | %6.2fx\n", $count === 1 ? '1 (.cls)' : (string) $count, $bare, formatPrev($prevVal, $curr), $curr, $speedup);
    }

    echo "\nEND-TO-END (cold parse + index build + N queries, ms / run)\n";
    echo sprintf("%-8s | %-12s | %-18s | %-12s | %-14s\n", 'Queries', 'Bare DOM', 'Prev Version', 'Current', 'vs Bare DOM');

    foreach ($queryCounts as $count) {
        $k = (string) $count;
        $bare = $e2eResults[$k]['bare_ms'];
        $curr = $e2eResults[$k]['curr_ms'];
        $prevVal = extractBaselineMs($previous, $sizeKey, 'e2e', $k);
        $speedup = $curr > 0.0 ? $bare / $curr : 0.0;
        echo sprintf("%-8s | %9.3f ms | %s | %9.3f ms | %6.2fx\n", $count === 1 ? '1 (.cls)' : (string) $count, $bare, formatPrev($prevVal, $curr), $curr, $speedup);
    }

    $recordedSizes[$sizeKey] = [
        'elements' => $stats->elementCount,
        'media_elements' => $mediaCount,
        'media_pct' => round($mediaPct, 2),
        'warm' => $warmResults,
        'e2e' => $e2eResults,
    ];
}

// 200x incremental fragment append + .featured query on the 4700-node DOM
$mutHtml = buildModernWebsiteHtml(4700);
$fragHtml = '<article class="card featured"><span class="badge">new</span></article>';

$mutIndexed = IndexedHtmlDocument::createFromString($mutHtml);
$feed = $mutIndexed->getElementById('feed');
assert($feed !== null);
gc_collect_cycles();
$incStart = hrtime(true);
for ($i = 0; $i < 200; $i++) {
    $frag = $mutIndexed->createFragment($fragHtml);
    $feed->append($frag);
    $mutIndexed->querySelectorAll('.featured');
}
$incMs = (hrtime(true) - $incStart) / 1_000_000.0;

$rebDoc = IndexedHtmlDocument::createFromString($mutHtml);
$rebFeed = $rebDoc->getElementById('feed');
assert($rebFeed !== null);
$rawOwner = $rebDoc->document();
gc_collect_cycles();
$rebStart = hrtime(true);
for ($i = 0; $i < 200; $i++) {
    $ctx = $rawOwner->createElement('div');
    $ctx->innerHTML = $fragHtml;
    $rawFrag = $rawOwner->createDocumentFragment();
    while ($ctx->firstChild !== null) {
        $rawFrag->appendChild($ctx->firstChild);
    }
    $rebFeed->append($rawFrag);
    $rebDoc->invalidate();
    $rebDoc->querySelectorAll('.featured');
}
$rebMs = (hrtime(true) - $rebStart) / 1_000_000.0;

if ($mutIndexed->querySelectorAll('.featured')->length !== $rebDoc->querySelectorAll('.featured')->length) {
    fwrite(STDERR, "Mutation benchmark .featured parity mismatch\n");
    exit(1);
}

echo "\n" . str_repeat('=', 96) . "\n";
echo sprintf(
    "MUTATION + QUERY (4700-node DOM, 200x fragment append + .featured): Rebuild %7.2f ms | O(subtree) Inc %7.2f ms | %6.2fx (rebuilds: %d)\n",
    $rebMs,
    $incMs,
    $incMs > 0.0 ? $rebMs / $incMs : 0.0,
    $mutIndexed->indexStats()->rebuildCount,
);

if ($record) {
    $sha = trim((string) @shell_exec('git rev-parse --short HEAD 2>/dev/null'));
    $payload = [
        'recorded_at' => gmdate('c'),
        'git_sha' => $sha !== '' ? $sha : 'unknown',
        'php_version' => PHP_VERSION,
        'sizes' => $recordedSizes,
        'mutation_200x_4700' => [
            'rebuild_ms' => $rebMs,
            'incremental_ms' => $incMs,
            'rebuilds' => $mutIndexed->indexStats()->rebuildCount,
        ],
    ];
    file_put_contents($baselinePath, json_encode($payload, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR) . "\n");
    echo "\nRecorded baseline to benchmarks/baseline.json\n";
}
