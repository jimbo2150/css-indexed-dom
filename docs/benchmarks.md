# Benchmarks

A reproducible CLI benchmark suite is included at [`benchmarks/bench.php`](../benchmarks/bench.php).

## Running Locally

```bash
composer bench
# List all 50 queries with their execution tier:
XDEBUG_MODE=off php -d opcache.enable_cli=1 benchmarks/bench.php --list-queries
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
| 4 | `querySelectorAll` | Tier 3 (Native) | `article.card :is(h2.title, span.badge)` |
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
| 30 | `querySelectorAll` | Tier 3 (Native) | `:is(.featured, .bg-red-500\/50)` |
| 31 | `querySelectorAll` | Tier 1 (Pure Index) | `.badge` |
| 32 | `querySelector` | Tier 1 (Pure Index) | `#card-first` |
| 33 | `querySelectorAll` | Tier 2 (Hybrid) | `article.card.featured > figure.media > picture > source[type^="image/"]` |
| 34 | `querySelectorAll` | Tier 2 (Hybrid) | `main img[alt]:not([alt=""])` |
| 35 | `querySelectorAll` | Tier 2 (Hybrid) | `li.item:not(.active)` |
| 36 | `querySelectorAll` | Tier 2 (Hybrid) | `article.card:empty` |
| 37 | `querySelectorAll` | Tier 2 (Hybrid) | `p[data-kind="Secondary" s]` |
| 38 | `querySelectorAll` | Tier 2 (Hybrid) | `ul.list > li:nth-child(2 of .item)` |
| 39 | `querySelector` | Tier 2 (Hybrid) | `div.missing div` |
| 40 | `querySelectorAll` | Tier 2 (Hybrid) | `h2.title, li.active, rect.icon-box` |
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

Compared **Bare DOM (`Dom\HTMLDocument`)** vs **Previous Version** (`878cae5` baseline) vs **Current Version** (with security/correctness hardening, `max(4, 2%)` Tier 2 threshold, inlined `hasAttributes()` + single-class `build()`, `65_537` append/prepend step cap, and immutable single-bucket `NodeList` cache).

> **Benchmark methodology note:** Full ordered `getNodePath()` parity is verified across all 50 `querySelector`/`querySelectorAll` calls on every DOM size before timing. Both `warm` and `end-to-end` loops run after warmup (`SelectorPlanner::shared()` holds cached plans across iterations, and repeated single-bucket queries in `warm` loops hit `DomIndex`'s immutable `NodeList` cache on an unmodified DOM).

### Warm Queries (ms / batch on pre-parsed DOM — Bare / Prev → Curr)

| DOM Size | `1 (.cls)` Bare / Prev / Curr | `5` Bare / Prev / Curr | `10` Bare / Prev / Curr | `20` Bare / Prev / Curr | `30` Bare / Prev / Curr | `40` Bare / Prev / Curr | `50` Bare / Prev / Curr |
| ---: | :---: | :---: | :---: | :---: | :---: | :---: | :---: |
| **300** | `0.004 / 0.000 / 0.000` (**14.09x**) | `0.022 / 0.016 / 0.015` (**1.49x**) | `0.046 / 0.035 / 0.036` (**1.27x**) | `0.087 / 0.079 / 0.080` (**1.10x**) | `0.134 / 0.126 / 0.126` (**1.06x**) | `0.177 / 0.164 / 0.159` (**1.11x**) | `0.221 / 0.196 / 0.192` (**1.15x**) |
| **600** | `0.006 / 0.000 / 0.000` (**26.07x**) | `0.044 / 0.027 / 0.027` (**1.64x**) | `0.084 / 0.062 / 0.061` (**1.39x**) | `0.161 / 0.129 / 0.128` (**1.26x**) | `0.242 / 0.207 / 0.206` (**1.18x**) | `0.318 / 0.265 / 0.264` (**1.21x**) | `0.390 / 0.317 / 0.311` (**1.25x**) |
| **1200** | `0.013 / 0.000 / 0.000` (**51.51x**) | `0.080 / 0.052 / 0.048` (**1.66x**) | `0.158 / 0.107 / 0.106` (**1.49x**) | `0.294 / 0.226 / 0.222` (**1.33x**) | `0.453 / 0.367 / 0.358` (**1.27x**) | `0.594 / 0.471 / 0.458` (**1.30x**) | `0.729 / 0.547 / 0.537` (**1.36x**) |
| **2500** | `0.026 / 0.000 / 0.000` (**102.74x**) | `0.158 / 0.097 / 0.097` (**1.63x**) | `0.316 / 0.208 / 0.204` (**1.54x**) | `0.592 / 0.435 / 0.422` (**1.40x**) | `0.908 / 0.712 / 0.693` (**1.31x**) | `1.220 / 0.903 / 0.894` (**1.36x**) | `1.493 / 1.054 / 1.030` (**1.45x**) |
| **3300** | `0.036 / 0.000 / 0.000` (**137.46x**) | `0.212 / 0.129 / 0.126` (**1.69x**) | `0.418 / 0.271 / 0.265` (**1.58x**) | `0.785 / 0.560 / 0.552` (**1.42x**) | `1.197 / 0.927 / 0.915` (**1.31x**) | `1.615 / 1.165 / 1.168` (**1.38x**) | `1.944 / 1.406 / 1.350` (**1.44x**) |
| **4700** | `0.057 / 0.000 / 0.000` (**220.05x**) | `0.303 / 0.191 / 0.179` (**1.69x**) | `0.599 / 0.404 / 0.377` (**1.59x**) | `1.119 / 0.837 / 0.773` (**1.45x**) | `1.719 / 1.378 / 1.322` (**1.30x**) | `2.295 / 1.787 / 1.647` (**1.39x**) | `2.773 / 2.054 / 1.906` (**1.46x**) |

*(Speedup shown in parentheses is **Current vs Bare DOM**.)*

### End-to-End (Cold Parse + Index Build + N Queries, ms / run — Bare / Prev / Curr)

| DOM Size | `1 (.cls)` Bare / Prev / Curr | `5` Bare / Prev / Curr | `10` Bare / Prev / Curr | `20` Bare / Prev / Curr | `30` Bare / Prev / Curr | `40` Bare / Prev / Curr | `50` Bare / Prev / Curr |
| ---: | :---: | :---: | :---: | :---: | :---: | :---: | :---: |
| **300** | `0.127 / 0.185 / 0.180` (0.70x) | `0.112 / 0.204 / 0.209` (0.54x) | `0.146 / 0.232 / 0.229` (0.64x) | `0.187 / 0.278 / 0.275` (0.68x) | `0.240 / 0.328 / 0.330` (0.73x) | `0.284 / 0.381 / 0.367` (0.77x) | `0.327 / 0.406 / 0.401` (0.82x) |
| **600** | `0.171 / 0.341 / 0.343` (0.50x) | `0.210 / 0.377 / 0.375` (0.56x) | `0.261 / 0.416 / 0.446` (0.58x) | `0.336 / 0.496 / 0.487` (0.69x) | `0.419 / 0.577 / 0.577` (0.73x) | `0.496 / 0.640 / 0.631` (0.79x) | `0.582 / 0.700 / 0.689` (0.84x) |
| **1200** | `0.344 / 0.656 / 0.650` (0.53x) | `0.392 / 0.714 / 0.712` (0.55x) | `0.476 / 0.776 / 0.776` (0.61x) | `0.619 / 0.904 / 0.901` (0.69x) | `0.784 / 1.047 / 1.053` (0.74x) | `0.931 / 1.156 / 1.151` (0.81x) | `1.071 / 1.242 / 1.243` (0.86x) |
| **2500** | `0.681 / 1.552 / 1.331` (0.51x) | `0.801 / 1.621 / 1.444` (0.55x) | `0.964 / 1.786 / 1.556` (0.62x) | `1.248 / 2.009 / 1.796` (0.69x) | `1.559 / 2.255 / 2.079` (0.75x) | `1.866 / 2.466 / 2.275` (0.82x) | `2.144 / 2.612 / 2.502` (0.86x) |
| **3300** | `0.895 / 1.757 / 1.741` (0.51x) | `1.054 / 1.909 / 1.886` (0.56x) | `1.264 / 2.058 / 2.031` (0.62x) | `1.642 / 2.362 / 2.334` (0.70x) | `2.052 / 2.754 / 2.704` (0.76x) | `2.542 / 2.979 / 3.084` (0.82x) | `2.788 / 3.181 / 3.172` (0.88x) |
| **4700** | `1.379 / 2.832 / 2.723` (0.51x) | `1.649 / 3.015 / 2.908` (0.57x) | `1.957 / 3.543 / 3.109` (0.63x) | `2.477 / 3.780 / 3.553` (0.70x) | `3.096 / 4.282 / 4.108` (0.75x) | `3.805 / 4.652 / 5.015` (0.76x) | `4.494 / 5.048 / 5.260` (0.85x) |

### Incremental Mutation + Query (4,700-Node DOM, 200x Fragment Append + `.featured`)

Both paths parse identical `<article class="card featured"><span class="badge">new</span></article>` fragments before appending:

- **Full Rebuild (`invalidate()` + query):** `268.48 ms`
- **O(subtree) Incremental (1 initial build, **0** extra rebuilds via `65_537` step cap):** **`3.00 ms`** (**89.57x faster** than full rebuild)

## Complexity Summary

- **Index build:** $O(N)$ single iterative pass over $N$ elements using an odd prime stride (`1_000_000_007`), `hasAttributes()` guards, and a zero-allocation single-class fast path.
- **ID & Tier 1 lookups:** $O(1)$ hash lookup (faster than PHP `Dom\HTMLDocument::getElementById()`, which scans linearly $O(N)$ in `ext-dom`), cached immutable single-bucket `NodeList`s, and $O(\min |B_i|)$ `array_intersect_key()`.
- **Tier 2 queries:** $O(|S|)$ Lexbor `$el->matches()` checks over small candidate sets ($\le \max(4, 2\% \text{ of elements})$), falling back to zero-copy native `querySelectorAll()` for broad subjects.
- **Class/attribute updates:** $O(1)$ incremental bucket diffing.
- **Structural insertions/removals:** $O(K)$ over the $K$ manipulated subtree elements, using conservative `65_537` right/left-edge caps to sustain thousands of sequential `append()`/`prepend()` operations without rebuilding.
