# `jimbo2150/css-indexed-dom`

[![License](https://img.shields.io/badge/license-Apache--2.0-blue.svg)](LICENSE)

Fast, indexed CSS selector queries over PHP 8.4+'s native `Dom\HTMLDocument` and `Dom\DocumentFragment` via a clean facade + gap-spaced hybrid index architecture with strict Selectors Level 4 parity.

CSS selector parsing and tokenization are powered by [`jimbo2150/php-css-typed-om`](https://github.com/jimbo2150/php-css-typed-om) (`^3.0`).

## Requirements

- **PHP 8.4+** (tested on 8.4 & 8.5)
- **`ext-dom`**
- **`jimbo2150/php-css-typed-om: ^3.0`**

## Installation

```bash
composer require jimbo2150/css-indexed-dom
```

## Quick Start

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

// Tier 2: narrows candidates via index (.card / section), then verifies full Selectors L4 via Lexbor
$withImages = $doc->querySelectorAll('main > section.card:has(img)');

// Scoped queries evaluate against full document ancestor context, restricted to descendants of $scope
$app = $doc->getElementById('app');
$badges = $doc->querySelectorAll('main > section.card .badge', $app);

// O(1) class & attribute updates + O(subtree) incremental structural mutations
$firstCard = $cards->item(0);
if ($firstCard !== null) {
    $doc->addClass($firstCard, 'highlighted');
    $frag = $doc->createFragment('<span class="badge">Updated</span>');
    $doc->append($firstCard, $frag);
}
```

### Lazy Indexing

Indexing runs eagerly on construction by default (`$lazyIndex = false`). Pass `lazyIndex: true` to defer index construction until the first query that requires it:

```php
$doc = IndexedHtmlDocument::createFromString($html, lazyIndex: true);

// Single #id querySelector() in standards mode uses getElementById() directly without building the index
$app = $doc->querySelector('#app'); // $doc->isDirty() === true

// First class/tag/complex query builds the index lazily
$cards = $doc->querySelectorAll('.card'); // $doc->isDirty() === false
```

### Standalone & DOM-Inserted Fragments (`IndexedDocumentFragment`)

`IndexedDocumentFragment` wraps `Dom\DocumentFragment` with the exact same query, scope, and O(subtree) incremental mutation API:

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

## How Hybrid Execution Works

1. **Tier 1 (`PURE_INDEX`):** Simple/compound selectors (`div`, `.foo.bar`, `section#id.card`, escaped Tailwind classes like `.bg-red-500\/50`) resolve purely by intersecting preorder-keyed index buckets via `array_intersect_key()`.
2. **Tier 2 (`HYBRID_SUBJECT`):** Complex or attributed/pseudo selectors (`main > section.card:has(img)`, `li.item:not(.disabled)`) extract the rightmost subject compound via `jimbo2150/php-css-typed-om`, narrow to that small candidate subset in $O(1)$ bucket time, and filter via native `$el->matches()`.
3. **Tier 3 (`NATIVE_FALLBACK`):** Unindexable subjects (`*[data-x]`, `:is(.a, .b)`), namespaces (`svg|rect`), pseudo-elements (`::before`), `:scope`, or invalid selectors delegate straight to native `querySelectorAll()` / `querySelector()` for exact Lexbor Selectors Level 4 and `DOMException` parity.

## Mutation & Invalidation Model

- **Controlled wrappers** (`addClass`, `removeClass`, `toggleClass`, `setAttribute`, `removeAttribute`, `toggleAttribute`, `remove`, `append`, `prepend`, `replaceChildren`, `insertBefore`, `replaceChild`, `before`, `after`, `replaceWith`, `setInnerHtml`) keep the index synchronized incrementally in $O(1)$ or $O(\text{subtree})$, automatically rebalancing only if a local Euler-tour gap is exhausted.
- **External mutations:** If you mutate `$doc->document()` or `$frag->fragment()` directly, call `$doc->invalidate()` (to release the index and rebuild lazily on the next query) or `$doc->rebuild()`.

## Benchmarks

Measured on PHP 8.5.13 (`opcache.enable_cli=1`, Xdebug off) on a 7,210-element HTML5 document across Selectors Level 1–4 workloads (`1` simple `.class` query and `5`–`50` mixed simple/advanced/complex queries — see [`docs/benchmarks.md`](docs/benchmarks.md)):

- **Warm 1 simple `.class` query:** **291.86x faster** than Bare `Dom\HTMLDocument` (`0.000 ms` vs `0.124 ms`).
- **Warm 5–50 mixed Selectors L4 queries:** **1.26x–1.59x faster** than Bare `Dom\HTMLDocument` (`0.414 ms` vs `0.658 ms` at 5; `4.810 ms` vs `6.341 ms` at 50) and **2.29x–9.07x faster** than the pre-tuning baseline.
- **200x fragment append + query:** **14.94x faster** than invalidating and rebuilding (`35.65 ms` vs `532.48 ms`).

Run locally via `composer bench`.

## Documentation

- [Architecture & Gap-Spaced Euler Indexing](docs/architecture.md)
- [Selector Routing & Selectors Level 4 Parity](docs/selectors.md)
- [Benchmarks & Complexity](docs/benchmarks.md)
- [Agent & Contributor Architecture Guide](AGENTS.md)
- [Contributing](CONTRIBUTING.md)
- [Changelog](CHANGELOG.md)

## License

Licensed under the **Apache License, Version 2.0**. See [LICENSE](LICENSE).
