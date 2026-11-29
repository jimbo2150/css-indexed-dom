# Benchmarks

A reproducible CLI benchmark suite is included at [`benchmarks/bench.php`](../benchmarks/bench.php).

## Running Locally

```bash
composer bench
# List all 50 queries with their execution tier:
XDEBUG_MODE=off php -d opcache.enable_cli=1 benchmarks/bench.php --list-queries
# Run the dedicated Hybrid-Native mixed-selector benchmark across all 6 DOM sizes:
XDEBUG_MODE=off php -d opcache.enable_cli=1 benchmarks/bench.php --hybrid-native
# Run specific DOM sizes or persist a new baseline into benchmarks/baseline.json:
XDEBUG_MODE=off php -d opcache.enable_cli=1 benchmarks/bench.php --sizes=300,1200,4700
XDEBUG_MODE=off php -d opcache.enable_cli=1 benchmarks/bench.php --record
```

## Modern Website DOM Fixtures (300–4,700 Elements)

Each DOM size models a modern media-rich web page (`<header>` nav + inline SVG brand logo + search form, `<section id="hero">` with `<picture>`/`<video>`, `<article class="card">` feed items with `<figure>`/`<picture>`/`<source>`/`<img>`/`<figcaption>` + inline `<svg><path/></svg>`, `<aside id="sidebar">` with `<form>` + promo media, and `<footer>`):

| Target Elements | Exact Elements | Media Elements (`img`, `picture`, `source`, `figure`, `figcaption`, `svg`, `path`, `rect`, `linearGradient`, `stop`, `video`, `audio`, `iframe`) | Media Ratio | Classes | Tags | IDs |
| ---: | ---: | ---: | ---: | ---: | ---: | ---: |
| `300` | `300` | `113` | `37.7%` | `32` | `34` | `22` |
| `600` | `600` | `230` | `38.3%` | `32` | `34` | `39` |
| `1200` | `1200` | `463` | `38.6%` | `32` | `34` | `72` |
| `2500` | `2500` | `969` | `38.8%` | `32` | `34` | `144` |
| `3300` | `3300` | `1280` | `38.8%` | `32` | `34` | `189` |
| `4700` | `4700` | `1824` | `38.8%` | `32` | `34` | `266` |

## Complete 50-Query Workload (`1, 5, 10, 20, 30, 40, 50`)

- **1 query:** `#1` (`.featured` simple class lookup)
- **5, 10, 20, 30, 40, 50 queries:** prefixes `#1..#5`, `#1..#10`, `#1..#20`, `#1..#30`, `#1..#40`, and `#1..#50` below:

| # | Method | Tier | Selector |
| ---: | :--- | :--- | :--- |
| 1 | `querySelectorAll` | Tier 1 (Pure Index) | `.featured` |
| 2 | `querySelector` | Tier 1 (Pure Index) | `#card-last` |
| 3 | `querySelectorAll` | Tier 2 (Hybrid) | `article.card.featured:has(> header.card-hd > h2.title)` |
| 4 | `querySelectorAll` | Tier 2 (Hybrid) | `article.card :is(h2.title, span.badge)` |
| 5 | `querySelectorAll` | Tier 2 (Hybrid) | `p[data-kind="primary" i]` |
| 6 | `querySelectorAll` | Tier 2 (Hybrid) | `main :where(section, article).card.featured` |
| 7 | `querySelectorAll` | Tier 2 (Hybrid) | `li.item:not(.disabled, :last-child)` |
| 8 | `querySelectorAll` | Tier 2 (Hybrid) | `li:nth-child(1 of .item)` |
| 9 | `querySelectorAll` | Tier 2 (Hybrid) | `figure.media:has(> picture > img[loading="lazy"])` |
| 10 | `querySelector` | Tier 2 (Hybrid) | `header.card-hd + p.body` |
| 11 | `querySelectorAll` | Tier 1 (Pure Index) | `.bg-red-500\/50` |
| 12 | `querySelectorAll` | Tier 3 (Native) | `p[lang\|="en"]` |
| 13 | `querySelectorAll` | Tier 2 (Hybrid) | `input:checked:disabled` |
| 14 | `querySelectorAll` | Tier 2 (Hybrid) | `li:nth-last-child(1 of .item)` |
| 15 | `querySelector` | Tier 2 (Hybrid) | `:root > body > main#app` |
| 16 | `querySelectorAll` | Tier 1 (Pure Index) | `article.card.featured` |
| 17 | `querySelectorAll` | Tier 2 (Hybrid) | `span.empty-slot:empty` |
| 18 | `querySelectorAll` | Tier 2 (Hybrid) | `p[data-kind="Primary" s]` |
| 19 | `querySelectorAll` | Tier 2 (Hybrid) | `main:has(> #feed > article.featured) li.item.active` |
| 20 | `querySelectorAll` | Tier 2 (Hybrid) | `header.card-hd, article.featured > p.body, rect.icon-box` |
| 21 | `querySelectorAll` | Tier 2 (Hybrid) | `article.card[data-state="open"]` |
| 22 | `querySelector` | Tier 1 (Pure Index) | `#card-mid` |
| 23 | `querySelectorAll` | Tier 2 (Hybrid) | `ul.list > li.item:first-of-type` |
| 24 | `querySelectorAll` | Tier 2 (Hybrid) | `main#app #feed > article.featured ~ article.card` |
| 25 | `querySelectorAll` | Tier 1 (Pure Index) | `.card.bg-red-500\/50` |
| 26 | `querySelectorAll` | Tier 2 (Hybrid) | `article.card:not(.featured):has(input:disabled)` |
| 27 | `querySelectorAll` | Tier 2 (Hybrid) | `header.card-hd ~ ul.list > li.active` |
| 28 | `querySelectorAll` | Tier 2 (Hybrid) | `p.body[data-kind="primary" i]` |
| 29 | `querySelector` | Tier 2 (Hybrid) | `svg.brand-logo > rect.icon-box` |
| 30 | `querySelectorAll` | Tier 1 (Pure Index) | `:is(.featured, .bg-red-500\/50)` |
| 31 | `querySelectorAll` | Tier 1 (Pure Index) | `.badge` |
| 32 | `querySelector` | Tier 1 (Pure Index) | `#card-first` |
| 33 | `querySelectorAll` | Tier 2 (Hybrid) | `article.card.featured > figure.media > picture > source[type^="image/"]` |
| 34 | `querySelectorAll` | Tier 2 (Hybrid) | `main img[alt]:not([alt=""])` |
| 35 | `querySelectorAll` | Tier 2 (Hybrid) | `li.item:not(.active)` |
| 36 | `querySelectorAll` | Tier 2 (Hybrid) | `article.card:empty` |
| 37 | `querySelectorAll` | Tier 2 (Hybrid) | `p[data-kind="Secondary" s]` |
| 38 | `querySelectorAll` | Tier 2 (Hybrid) | `ul.list > li:nth-child(2 of .item)` |
| 39 | `querySelector` | Tier 2 (Hybrid) | `div.missing div` |
| 40 | `querySelectorAll` | Tier 1 (Pure Index) | `h2.title, li.active, rect.icon-box` |
| 41 | `querySelectorAll` | Tier 1 (Pure Index) | `.card-hd` |
| 42 | `querySelector` | Tier 1 (Pure Index) | `#hero` |
| 43 | `querySelectorAll` | Tier 3 (Native) | `main article.card > p.body[lang\|="en"]` |
| 44 | `querySelectorAll` | Tier 2 (Hybrid) | `article.featured:has(span.badge:empty)` |
| 45 | `querySelectorAll` | Tier 2 (Hybrid) | `:where(header.card-hd, footer.card-ft) a[href^="https://"]` |
| 46 | `querySelectorAll` | Tier 2 (Hybrid) | `input[type="checkbox"]:checked:disabled` |
| 47 | `querySelector` | Tier 2 (Hybrid) | `svg[viewBox] > linearGradient#brand-grad` |
| 48 | `querySelectorAll` | Tier 2 (Hybrid) | `article.card.bg-red-500\/50:has(li.active)` |
| 49 | `querySelectorAll` | Tier 2 (Hybrid) | `main#app li.item.active:not(.disabled)` |
| 50 | `querySelectorAll` | Tier 2 (Hybrid) | `#card-first, #card-mid, section.hero:has(> video)` |

## Measured Comparison (PHP 8.5.13, OPcache On, Xdebug Off, 100% Element-Path Parity Verified)

Compared **Bare DOM (`Dom\HTMLDocument`)** vs **Previous Version** (`ca77f30` baseline) vs **Current Version** (with indexed `:is()` / `:where()`, `ParentNode` + `IndexedElement` / `IndexedTokenList`, lazy-wrapping `NodeList`, zero-cycle packed `DomIndex` cache, and cross-tree incremental sync).

> **Benchmark methodology note:** Full ordered `getNodePath()` parity is verified across all 50 `querySelector`/`querySelectorAll` calls on every DOM size before timing. Both `warm` and `end-to-end` loops run after warmup (`SelectorPlanner::shared()` holds cached plans across iterations, repeated single-bucket queries hit `DomIndex`'s packed value cache, and `NodeList` wraps `IndexedElement` lazily on access).

### Warm Queries (ms / batch on pre-parsed DOM — Bare / Prev → Curr)

| DOM Size | `1 (.cls)` Bare / Prev / Curr | `5` Bare / Prev / Curr | `10` Bare / Prev / Curr | `20` Bare / Prev / Curr | `30` Bare / Prev / Curr | `40` Bare / Prev / Curr | `50` Bare / Prev / Curr |
| ---: | :---: | :---: | :---: | :---: | :---: | :---: | :---: |
| **300** | `0.004 / 0.000 / 0.000` (**9.61x**) | `0.022 / 0.015 / 0.016` (**1.37x**) | `0.046 / 0.035 / 0.039` (**1.17x**) | `0.088 / 0.077 / 0.083` (**1.06x**) | `0.133 / 0.123 / 0.123` (**1.08x**) | `0.178 / 0.158 / 0.160` (**1.12x**) | `0.225 / 0.191 / 0.194` (**1.16x**) |
| **600** | `0.006 / 0.000 / 0.000` (**17.99x**) | `0.042 / 0.026 / 0.029` (**1.44x**) | `0.085 / 0.060 / 0.065` (**1.30x**) | `0.160 / 0.127 / 0.135` (**1.18x**) | `0.243 / 0.208 / 0.200` (**1.22x**) | `0.325 / 0.260 / 0.256` (**1.27x**) | `0.399 / 0.309 / 0.308` (**1.29x**) |
| **1200** | `0.013 / 0.000 / 0.000` (**34.74x**) | `0.080 / 0.048 / 0.052` (**1.52x**) | `0.159 / 0.106 / 0.112` (**1.42x**) | `0.300 / 0.220 / 0.231` (**1.30x**) | `0.460 / 0.358 / 0.341` (**1.35x**) | `0.613 / 0.458 / 0.443` (**1.38x**) | `0.748 / 0.542 / 0.527` (**1.42x**) |
| **2500** | `0.028 / 0.000 / 0.000` (**70.43x**) | `0.162 / 0.096 / 0.101` (**1.61x**) | `0.321 / 0.204 / 0.216` (**1.49x**) | `0.606 / 0.429 / 0.446` (**1.36x**) | `0.926 / 0.711 / 0.657` (**1.41x**) | `1.237 / 0.886 / 0.849` (**1.46x**) | `1.499 / 1.039 / 1.007` (**1.49x**) |
| **3300** | `0.037 / 0.000 / 0.000` (**93.26x**) | `0.213 / 0.127 / 0.130` (**1.64x**) | `0.420 / 0.265 / 0.276` (**1.52x**) | `0.787 / 0.549 / 0.566` (**1.39x**) | `1.203 / 0.902 / 0.843` (**1.43x**) | `1.610 / 1.152 / 1.097` (**1.47x**) | `1.952 / 1.350 / 1.290` (**1.51x**) |
| **4700** | `0.055 / 0.000 / 0.000` (**134.22x**) | `0.308 / 0.181 / 0.184` (**1.68x**) | `0.607 / 0.373 / 0.394` (**1.54x**) | `1.197 / 0.777 / 0.842` (**1.42x**) | `1.824 / 1.311 / 1.276` (**1.43x**) | `2.424 / 1.636 / 1.630` (**1.49x**) | `2.936 / 1.902 / 1.897` (**1.55x**) |

*(Speedup shown in parentheses is **Current vs Bare DOM**.)*

### End-to-End (Cold Parse + Index Build + N Queries, ms / run — Bare / Prev / Curr)

| DOM Size | `1 (.cls)` Bare / Prev / Curr | `5` Bare / Prev / Curr | `10` Bare / Prev / Curr | `20` Bare / Prev / Curr | `30` Bare / Prev / Curr | `40` Bare / Prev / Curr | `50` Bare / Prev / Curr |
| ---: | :---: | :---: | :---: | :---: | :---: | :---: | :---: |
| **300** | `0.094 / 0.181 / 0.183` (0.51x) | `0.113 / 0.203 / 0.208` (0.54x) | `0.141 / 0.229 / 0.234` (0.60x) | `0.186 / 0.273 / 0.282` (0.66x) | `0.235 / 0.324 / 0.324` (0.73x) | `0.282 / 0.363 / 0.367` (0.77x) | `0.327 / 0.399 / 0.403` (0.81x) |
| **600** | `0.171 / 0.341 / 0.341` (0.50x) | `0.208 / 0.375 / 0.378` (0.55x) | `0.255 / 0.412 / 0.423` (0.60x) | `0.332 / 0.488 / 0.495` (0.67x) | `0.421 / 0.572 / 0.565` (0.75x) | `0.508 / 0.630 / 0.626` (0.81x) | `0.588 / 0.684 / 0.681` (0.86x) |
| **1200** | `0.336 / 0.650 / 0.659` (0.51x) | `0.398 / 0.708 / 0.724` (0.55x) | `0.485 / 0.770 / 0.790` (0.61x) | `0.626 / 0.896 / 0.916` (0.68x) | `0.794 / 1.039 / 1.029` (0.77x) | `0.946 / 1.150 / 1.142` (0.83x) | `1.084 / 1.241 / 1.225` (0.88x) |
| **2500** | `0.693 / 1.341 / 1.357` (0.51x) | `0.818 / 1.445 / 1.480` (0.55x) | `0.979 / 1.559 / 1.594` (0.61x) | `1.276 / 1.790 / 1.848` (0.69x) | `1.605 / 2.087 / 2.055` (0.78x) | `1.903 / 2.273 / 2.263` (0.84x) | `2.176 / 2.428 / 2.417` (0.90x) |
| **3300** | `0.887 / 1.750 / 1.799` (0.49x) | `1.071 / 1.883 / 1.939` (0.55x) | `1.308 / 2.039 / 2.085` (0.63x) | `1.665 / 2.334 / 2.390` (0.70x) | `2.093 / 2.696 / 2.695` (0.78x) | `2.481 / 2.945 / 2.935` (0.85x) | `2.831 / 3.144 / 3.156` (0.90x) |
| **4700** | `1.360 / 3.042 / 2.572` (0.53x) | `1.559 / 3.219 / 2.812` (0.55x) | `1.853 / 3.449 / 3.002` (0.62x) | `2.441 / 3.868 / 3.522` (0.69x) | `3.189 / 4.414 / 4.028` (0.79x) | `3.758 / 4.865 / 4.412` (0.85x) | `4.195 / 5.108 / 4.758` (0.88x) |

### Incremental Mutation + Query (4,700-Node DOM, 200x Fragment Append + `.featured`)

Both paths parse identical `<article class="card featured"><span class="badge">new</span></article>` fragments before appending:

- **Full Rebuild (`invalidate()` + query):** `285.97 ms`
- **O(subtree) Incremental (1 initial build, **0** extra rebuilds via `65_537` step cap):** **`2.72 ms`** (**105.14x faster** than full rebuild)

### Hybrid-Native Mixed Selectors (`--hybrid-native`, PHP 8.5.13, OPcache On, Xdebug Off)

Measures mixed queries combining indexable classes with unindexable attribute selectors (`Bare DOM` vs `Current` in **µs / query**, 100% element-path parity verified on all 6 DOM sizes):

| Query | `300` Bare → Curr | `600` Bare → Curr | `1200` Bare → Curr | `2500` Bare → Curr | `3300` Bare → Curr | `4700` Bare → Curr |
| :--- | :---: | :---: | :---: | :---: | :---: | :---: |
| **`:is(.featured, [data-state="open"])`** (`querySelectorAll`) | `10.24 → 5.77` (**1.78x**) | `15.22 → 6.74` (**2.26x**) | `29.94 → 11.80` (**2.54x**) | `60.46 → 23.02` (**2.63x**) | `80.57 → 29.94` (**2.69x**) | `116.06 → 44.55` (**2.61x**) |
| **`:is(.item, [data-state])`** (`querySelectorAll`) | `10.93 → 6.14` (**1.78x**) | `16.98 → 9.01` (**1.88x**) | `32.96 → 16.47` (**2.00x**) | `67.39 → 33.25` (**2.03x**) | `89.29 → 43.42` (**2.06x**) | `128.17 → 65.73` (**1.95x**) |
| **`.featured, [data-state="open"]`** (`querySelectorAll`) | `5.94 → 4.09` (**1.45x**) | `10.95 → 6.63` (**1.65x**) | `21.30 → 11.93` (**1.79x**) | `44.03 → 22.91` (**1.92x**) | `58.35 → 30.20` (**1.93x**) | `84.42 → 45.60` (**1.85x**) |
| **`:is(.featured, .cta, .brand, .nav-link, .badge, [data-state="open"])`** | `20.28 → 5.07` (**4.00x**) | `40.36 → 8.34` (**4.84x**) | `81.15 → 14.39` (**5.64x**) | `163.99 → 28.56` (**5.74x**) | `217.30 → 36.86` (**5.89x**) | `312.30 → 55.11` (**5.67x**) |
| **`:is(.nonexistent, [data-nonexistent])`** (`querySelectorAll`) | `8.14 → 3.43` (**2.37x**) | `14.94 → 5.67` (**2.64x**) | `29.46 → 10.16` (**2.90x**) | `60.07 → 20.43` (**2.94x**) | `79.04 → 26.23` (**3.01x**) | `114.30 → 37.65` (**3.04x**) |
| **`:is(.featured, [class])`** *(high-cardinality `[class]`)* | `9.75 → 12.64` (0.77x) | `18.37 → 26.30` (0.70x) | `36.24 → 51.36` (0.71x) | `74.25 → 107.30` (0.69x) | `98.08 → 141.63` (0.69x) | `143.41 → 209.17` (0.69x) |
| **`:is(.brand, [data-nonexistent])`** (`querySelector` early hit) | `0.90 → 1.21` (0.75x) | `0.91 → 1.28` (0.71x) | `0.88 → 1.24` (0.71x) | `0.94 → 1.34` (0.70x) | `0.93 → 1.26` (0.74x) | `0.91 → 1.22` (0.74x) |

> **Why:** Native Lexbor pays per-branch and `:is()` dispatch overhead on every visited element, so splitting indexable branches out of `querySelectorAll()` runs **1.45x–5.89x faster** on typical mixed queries. The trade-off is when the native remainder matches a large majority of the DOM (such as `[class]`, ~61% of elements), where merging in PHP costs more than native Lexbor; `querySelector()` stays on native fallback so early matches short-circuit in ~`1.2 µs`.

## Complexity Summary

- **Index build:** $O(N)$ single iterative pass over $N$ elements using an odd prime stride (`1_000_000_007`), `hasAttributes()` guards, and a zero-allocation single-class fast path.
- **ID & Tier 1 lookups:** $O(1)$ hash lookup (faster than PHP `Dom\HTMLDocument::getElementById()`, which scans linearly $O(N)$ in `ext-dom`), cached packed single-bucket arrays with lazy `NodeList` wrapping, and $O(\min |B_i|)$ `array_intersect_key()`.
- **Tier 2 queries:** $O(|S|)$ Lexbor `$el->matches()` checks over small candidate sets ($\le \max(4, 2\% \text{ of elements})$), falling back to zero-copy native `querySelectorAll()` for broad subjects.
- **Class/attribute updates:** $O(1)$ incremental bucket diffing.
- **Structural insertions/removals:** $O(K)$ over the $K$ manipulated subtree elements, using conservative `65_537` right/left-edge caps to sustain thousands of sequential `append()`/`prepend()` operations without rebuilding.
