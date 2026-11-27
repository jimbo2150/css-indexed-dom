# `jimbo2150/css-indexed-dom`

[![License](https://img.shields.io/badge/license-Apache--2.0-blue.svg)](LICENSE)
[![PHP](https://img.shields.io/badge/php-%5E8.4-777bb4.svg)](https://www.php.net/)

Fast, indexed CSS selector queries over PHP 8.4+'s native `Dom\HTMLDocument` and `Dom\DocumentFragment` via a clean facade + hybrid index architecture with strict Selectors Level 4 parity.

CSS selector parsing and tokenization are powered by [`jimbo2150/php-css-typed-om`](https://github.com/jimbo2150/php-css-typed-om) (`^3.0`).

## Why Use `css-indexed-dom`?

- **$O(1)$ class, tag, and ID lookups:** Simple selectors (`.card`, `section.featured`, `#hero`) and `getElementById()` resolve directly from in-memory hash buckets instead of scanning the DOM tree linearly (including `Dom\HTMLDocument::getElementById()`, which is $O(N)$ in PHP `ext-dom`).
- **Full Selectors Level 4 accuracy:** Complex selectors (`:has()`, `:is()`, `:where()`, multi-argument `:not()`, `:nth-child(... of ...)`, `[attr="val" i]`, SVG case-sensitivity, quirks mode, Tailwind CSS escapes) narrow to a small candidate subset via the index and verify against Lexbor via `$el->matches()`.
- **$O(1)$ scoped descendant queries:** Pass an optional `$scope` element to restrict results to descendants while preserving full document ancestor context via Euler-tour intervals.
- **Standalone & spliced HTML fragments:** `IndexedDocumentFragment` wraps `Dom\DocumentFragment` with the exact same query and mutation API, and inserting fragments into a DOM updates the index incrementally.
- **$O(\text{subtree})$ incremental mutations:** Wrapper helpers keep the index synchronized without full rebuilds.
- **Honest trade-off:** Eager indexing takes a small upfront pass on construction (`~0.1 ms` for 300 elements up to `~1.6 ms` for 4,700 elements), which pays off whenever you run repeated queries, `#id`/`.class` lookups, scoped queries, or incremental edits. Pass `lazyIndex: true` when you only want indexing triggered on demand.

## Requirements & Installation

- **PHP 8.4+** (tested on PHP 8.4 & 8.5)
- **`ext-dom`**
- **`jimbo2150/php-css-typed-om: ^3.0`**

```bash
composer require jimbo2150/css-indexed-dom
```

## Quick Start

### 1. Basic & Complex Queries

```php
<?php

declare(strict_types=1);

use Jimbo2150\CssIndexedDom\IndexedHtmlDocument;

// Eagerly indexed by default on construction
$doc = IndexedHtmlDocument::createFromString(<<<'HTML'
<!DOCTYPE html>
<html>
<body>
    <main id="app">
        <section class="card featured">
            <img src="hero.png" alt="Hero">
            <span class="badge">New</span>
        </section>
        <section class="card">
            <span class="badge">Standard</span>
        </section>
    </main>
</body>
</html>
HTML);

// Tier 1: pure index lookup + C-level bucket intersection
$cards = $doc->querySelectorAll('section.card.featured'); // Jimbo2150\CssIndexedDom\NodeList
echo $cards->length; // 1

// Tier 2: narrows candidates via index (.card / section), then verifies Selectors L4 via Lexbor
$withImages = $doc->querySelectorAll('main > section.card:has(img)');

// Scoped queries evaluate against full document ancestor context, restricted to descendants of $scope
$app = $doc->getElementById('app'); // O(1) indexed lookup
$badges = $doc->querySelectorAll('main > section.card .badge', $app);

// NodeList works just like native Dom\NodeList (Countable, foreach, item(), $length, ArrayAccess)
foreach ($badges as $badge) {
    echo $badge->textContent;
}
```

### 2. Lazy Indexing (`lazyIndex: true`)

Indexing runs eagerly by default (`$lazyIndex = false`). Pass `lazyIndex: true` to defer index construction until the first query that needs it:

```php
$doc = IndexedHtmlDocument::createFromString($html, lazyIndex: true);

// Single #id querySelector() / getElementById() delegates directly without building the index
$app = $doc->querySelector('#app'); // $doc->isDirty() === true

// First class, tag, or complex query builds the index lazily
$cards = $doc->querySelectorAll('.card'); // $doc->isDirty() === false
```

### 3. Standalone & DOM-Inserted Fragments (`IndexedDocumentFragment`)

```php
use Jimbo2150\CssIndexedDom\IndexedDocumentFragment;

$frag = IndexedDocumentFragment::createFromString(
    '<tr class="row"><td>Alpha</td></tr><tr class="row active"><td>Beta</td></tr>',
    contextTag: 'tbody',
);

$active = $frag->querySelector('tr.row.active');

// Splicing an IndexedDocumentFragment (or raw Dom\DocumentFragment) into a document
// transfers all children, indexes them incrementally in O(K), and invalidates the emptied fragment:
$doc->append($app, $frag);
```

### 4. Incremental Mutations vs External DOM Edits

```php
$firstCard = $cards->item(0);
if ($firstCard !== null) {
    // O(1) class & attribute updates
    $doc->addClass($firstCard, 'highlighted');
    $doc->setAttribute($firstCard, 'id', 'lead-card');

    // O(subtree) structural insertions & removals
    $newBadge = $doc->createFragment('<span class="badge">Updated</span>');
    $doc->append($firstCard, $newBadge);
}

// If you mutate $doc->document() directly outside the wrapper, call invalidate() or rebuild():
$doc->document()->body?->append($doc->document()->createElement('hr'));
$doc->invalidate(); // Frees index; next indexed query rebuilds lazily
```

## How It Works (3-Tier Hybrid Engine)

| Tier | Description | Examples | Execution Strategy |
| :--- | :--- | :--- | :--- |
| **Tier 1 (`PURE_INDEX`)** | Single compound selector with only tag, `.class`, and/or `#id` | `.card`, `div.card.active`, `#hero`, `.bg-red-500\/50` | Pure `DomIndex` bucket lookup + C-level `array_intersect_key()`. Zero DOM scan. |
| **Tier 2 (`HYBRID_SUBJECT`)** | Complex or attributed/pseudo selector whose subject has a tag, `.class`, or `#id` | `main > section.card:has(img)`, `li.item:not(.disabled)` | Intersect subject buckets in $O(1)$, then verify small candidate sets ($\le \max(4, 2\%)$) via `$el->matches()`. |
| **Tier 3 (`NATIVE_FALLBACK`)** | Unindexable subjects, namespaces, pseudo-elements, `:scope`, or invalid syntax | `*[data-x]`, `:is(.a, .b)`, `svg\|rect`, `.btn::before`, `.123` | Direct delegation to native `querySelectorAll()` / `querySelector()` for exact Lexbor and `DOMException` parity. |

## API Overview

| Type | Key Methods & Properties |
| :--- | :--- |
| `IndexedHtmlDocument` | `createFromString()`, `createFromFile()`, `createEmpty()`, `fromDocument()`, `createFragment()`, `querySelectorAll()`, `querySelector()`, `getElementById()`, `addClass()`, `removeClass()`, `toggleClass()`, `setAttribute()`, `removeAttribute()`, `toggleAttribute()`, `remove()`, `append()`, `prepend()`, `replaceChildren()`, `insertBefore()`, `replaceChild()`, `before()`, `after()`, `replaceWith()`, `setInnerHtml()`, `invalidate()`, `rebuild()`, `isDirty()`, `indexStats()`, `document()`, `saveHtml()` |
| `IndexedDocumentFragment` | `createFromString()`, `fromFragment()`, `querySelectorAll()`, `querySelector()`, all class/attribute/structural mutation helpers, `invalidate()`, `rebuild()`, `isDirty()`, `indexStats()`, `fragment()`, `document()`, `saveHtml()` |
| `NodeList` | `public readonly int $length`, `item(int $index)`, `count()`, `getIterator()`, read-only `$list[$i]`, `toArray()`, `fromNative()` |
| `IndexStats` | `elementCount`, `classCount`, `tagCount`, `idCount`, `dirty`, `quirksMode`, `rebuildCount` |

## Benchmarks

Measured on **PHP 8.5.13** (`opcache.enable_cli=1`, `XDEBUG_MODE=off`) across 6 realistic modern media-rich website DOMs (`300` to `4,700` elements, ~38% media elements such as `<picture>`, `<source>`, `<img>`, `<video>`, `<svg>`), with **100% parity** verified against bare `Dom\HTMLDocument` before timing.

### Warm Query Speed (Pre-Parsed DOM, ms per Batch)

| DOM Size | 1 Simple `.class` (Bare → Indexed) | 10 Mixed L4 Queries (Bare → Indexed) | 50 Mixed L4 Queries (Bare → Indexed) |
| ---: | :---: | :---: | :---: |
| **300 nodes** | `0.004 ms` → `0.000 ms` (**15.44x**) | `0.046 ms` → `0.036 ms` (**1.29x**) | `0.226 ms` → `0.193 ms` (**1.17x**) |
| **600 nodes** | `0.007 ms` → `0.000 ms` (**29.55x**) | `0.085 ms` → `0.060 ms` (**1.43x**) | `0.397 ms` → `0.314 ms` (**1.26x**) |
| **1,200 nodes** | `0.013 ms` → `0.000 ms` (**53.94x**) | `0.162 ms` → `0.107 ms` (**1.51x**) | `0.750 ms` → `0.550 ms` (**1.36x**) |
| **2,500 nodes** | `0.027 ms` → `0.000 ms` (**110.14x**) | `0.322 ms` → `0.209 ms` (**1.54x**) | `1.589 ms` → `1.124 ms` (**1.41x**) |
| **3,300 nodes** | `0.037 ms` → `0.000 ms` (**149.58x**) | `0.468 ms` → `0.270 ms` (**1.74x**) | `2.095 ms` → `1.455 ms` (**1.44x**) |
| **4,700 nodes** | `0.059 ms` → `0.000 ms` (**242.45x**) | `0.625 ms` → `0.403 ms` (**1.55x**) | `2.960 ms` → `2.044 ms` (**1.45x**) |

### Cold Parse + Index Build + 50 Mixed Queries (End-to-End, ms per Run)

| DOM Size | Bare `Dom\HTMLDocument` | `IndexedHtmlDocument` (Cold) | Ratio |
| ---: | ---: | ---: | ---: |
| **300 nodes** | `0.330 ms` | `0.405 ms` | 0.82x |
| **600 nodes** | `0.584 ms` | `0.695 ms` | 0.84x |
| **1,200 nodes** | `1.082 ms` | `1.249 ms` | 0.87x |
| **2,500 nodes** | `2.389 ms` | `2.721 ms` | 0.88x |
| **3,300 nodes** | `3.043 ms` | `3.354 ms` | 0.91x |
| **4,700 nodes** | `4.438 ms` | `5.016 ms` | 0.88x |

> **Why:** Cold runs include a one-time $O(N)$ upfront index walk (`~0.09 ms` at 300 nodes to `~1.0–1.4 ms` at 4,700 nodes), so repeated warm queries (especially `.class`, `#id`, and selective `:has()`/`:not()` lookups) are where indexing pays back immediately.

### Incremental Mutations vs Full Rebuild (4,700-Node DOM, 200x Fragment Append + Query)

| Workload | Full Rebuild (`invalidate()`) | $O(\text{subtree})$ Incremental Sync | Speedup |
| :--- | ---: | ---: | :---: |
| **200x fragment append + `.featured` query** | `275.91 ms` | `2.77 ms` (**0** extra rebuilds) | **99.59x** |

Run locally via `composer bench`, inspect all 50 queries with `php benchmarks/bench.php --list-queries`, or see [`docs/benchmarks.md`](docs/benchmarks.md) for all 7 batch sizes (`1, 5, 10, 20, 30, 40, 50`) and the complete 50-query catalog.

## Documentation & Development

- [Architecture & Gap-Spaced Euler Indexing](docs/architecture.md)
- [Selector Routing & Selectors Level 4 Parity](docs/selectors.md)
- [Benchmarks & 50-Query Catalog](docs/benchmarks.md)
- [Agent & Contributor Architecture Guide](AGENTS.md)
- [Contributing](CONTRIBUTING.md)
- [Changelog](CHANGELOG.md)

```bash
composer check   # Runs code-style check, PHPStan (level max), and PHPUnit
```

## License

Licensed under the **Apache License, Version 2.0**. See [LICENSE](LICENSE).
