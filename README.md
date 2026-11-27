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

Measured on **PHP 8.5.13** (`opcache.enable_cli=1`, `XDEBUG_MODE=off`) across 6 realistic modern media-rich website DOMs (`300` to `4,700` elements, ~38% media elements such as `<picture>`, `<source>`, `<img>`, `<video>`, `<svg>`), with **100% element-path parity** verified against bare `Dom\HTMLDocument` across all 50 queries before timing.

> **Methodology note:** Selector planning uses `SelectorPlanner::shared()` across queries, and repeated single-bucket queries on an unmodified DOM hit `DomIndex`'s bounded immutable `NodeList` cache during warm loop iterations.

### Warm Query Speed (Pre-Parsed DOM, ms per Batch)

| DOM Size | 1 Simple `.class` (Bare → Indexed) | 10 Mixed L4 Queries (Bare → Indexed) | 50 Mixed L4 Queries (Bare → Indexed) |
| ---: | :---: | :---: | :---: |
| **300 nodes** | `0.004 ms` → `0.000 ms` (**14.09x**) | `0.046 ms` → `0.036 ms` (**1.27x**) | `0.221 ms` → `0.192 ms` (**1.15x**) |
| **600 nodes** | `0.006 ms` → `0.000 ms` (**26.07x**) | `0.084 ms` → `0.061 ms` (**1.39x**) | `0.390 ms` → `0.311 ms` (**1.25x**) |
| **1,200 nodes** | `0.013 ms` → `0.000 ms` (**51.51x**) | `0.158 ms` → `0.106 ms` (**1.49x**) | `0.729 ms` → `0.537 ms` (**1.36x**) |
| **2,500 nodes** | `0.026 ms` → `0.000 ms` (**102.74x**) | `0.316 ms` → `0.204 ms` (**1.54x**) | `1.493 ms` → `1.030 ms` (**1.45x**) |
| **3,300 nodes** | `0.036 ms` → `0.000 ms` (**137.46x**) | `0.418 ms` → `0.265 ms` (**1.58x**) | `1.944 ms` → `1.350 ms` (**1.44x**) |
| **4,700 nodes** | `0.057 ms` → `0.000 ms` (**220.05x**) | `0.599 ms` → `0.377 ms` (**1.59x**) | `2.773 ms` → `1.906 ms` (**1.46x**) |

### Cold Parse + Index Build + 50 Mixed Queries (End-to-End, ms per Run)

| DOM Size | Bare `Dom\HTMLDocument` | `IndexedHtmlDocument` (Cold) | Ratio |
| ---: | ---: | ---: | ---: |
| **300 nodes** | `0.327 ms` | `0.401 ms` | 0.82x |
| **600 nodes** | `0.582 ms` | `0.689 ms` | 0.84x |
| **1,200 nodes** | `1.071 ms` | `1.243 ms` | 0.86x |
| **2,500 nodes** | `2.144 ms` | `2.502 ms` | 0.86x |
| **3,300 nodes** | `2.788 ms` | `3.172 ms` | 0.88x |
| **4,700 nodes** | `4.494 ms` | `5.260 ms` | 0.85x |

> **Why:** Cold runs include a one-time $O(N)$ upfront index walk (`~0.1 ms` at 300 nodes to `~1.4 ms` at 4,700 nodes), so repeated warm queries (especially `.class`, `#id`, and selective `:has()`/`:not()` lookups) are where indexing pays back immediately.

### Incremental Mutations vs Full Rebuild (4,700-Node DOM, 200x Fragment Append + Query)

| Workload | Full Rebuild (`invalidate()`) | $O(\text{subtree})$ Incremental Sync | Speedup |
| :--- | ---: | ---: | :---: |
| **200x fragment append + `.featured` query** | `268.48 ms` | `3.00 ms` (**0** extra rebuilds) | **89.57x** |

Run locally via `composer bench`, inspect all 50 queries with `php benchmarks/bench.php --list-queries`, or see [`docs/benchmarks.md`](docs/benchmarks.md) for all 7 batch sizes (`1, 5, 10, 20, 30, 40, 50`) and the complete 50-query catalog.

## Security Boundaries

- **`createFromFile($path)`:** Delegates to PHP's `Dom\HTMLDocument::createFromFile()`, which honors enabled PHP stream wrappers (`http://`, `php://`, etc.). Never pass untrusted user input directly as `$path`.
- **No HTML Sanitization:** `createFromString()`, `createFragment()`, `setInnerHtml()`, and `saveHtml()` preserve HTML5 input verbatim without XSS filtering. Sanitize untrusted markup at your application boundary.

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
