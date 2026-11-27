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

## Measured Comparison (PHP 8.5.13, OPcache On, Xdebug Off, 100% Parity Verified)

Compared **Bare DOM (`Dom\HTMLDocument`)** vs **Previous Version** (pre-optimization baseline `878cae5`) vs **Current Version** (with `max(4, 2%)` Tier 2 threshold, inlined `hasAttributes()` + single-class `build()`, `65_537` append/prepend step cap, and immutable single-bucket `NodeList` cache).

### Warm Queries (ms / batch on pre-parsed DOM — Bare / Prev → Curr)

| DOM Size | `1 (.cls)` Bare / Prev / Curr | `5` Bare / Prev / Curr | `10` Bare / Prev / Curr | `20` Bare / Prev / Curr | `30` Bare / Prev / Curr | `40` Bare / Prev / Curr | `50` Bare / Prev / Curr |
| ---: | :---: | :---: | :---: | :---: | :---: | :---: | :---: |
| **300** | `0.004 / 0.000 / 0.000` (**15.44x**) | `0.023 / 0.023 / 0.016` (**1.47x**) | `0.046 / 0.055 / 0.036` (**1.29x**) | `0.089 / 0.130 / 0.079` (**1.14x**) | `0.137 / 0.218 / 0.124` (**1.10x**) | `0.180 / 0.294 / 0.162` (**1.11x**) | `0.226 / 0.365 / 0.193` (**1.17x**) |
| **600** | `0.007 / 0.000 / 0.000` (**29.55x**) | `0.042 / 0.027 / 0.027` (**1.55x**) | `0.085 / 0.060 / 0.060` (**1.43x**) | `0.160 / 0.125 / 0.128` (**1.25x**) | `0.246 / 0.203 / 0.206` (**1.19x**) | `0.324 / 0.260 / 0.265` (**1.23x**) | `0.397 / 0.310 / 0.314` (**1.26x**) |
| **1200** | `0.013 / 0.000 / 0.000` (**53.94x**) | `0.079 / 0.048 / 0.050` (**1.57x**) | `0.162 / 0.105 / 0.107` (**1.51x**) | `0.302 / 0.220 / 0.225` (**1.34x**) | `0.465 / 0.362 / 0.368` (**1.26x**) | `0.613 / 0.461 / 0.466` (**1.31x**) | `0.750 / 0.542 / 0.550` (**1.36x**) |
| **2500** | `0.027 / 0.000 / 0.000` (**110.14x**) | `0.163 / 0.097 / 0.098` (**1.66x**) | `0.322 / 0.205 / 0.209` (**1.54x**) | `0.612 / 0.426 / 0.435` (**1.41x**) | `0.988 / 0.776 / 0.764` (**1.29x**) | `1.311 / 0.973 / 0.966` (**1.36x**) | `1.589 / 1.101 / 1.124` (**1.41x**) |
| **3300** | `0.037 / 0.000 / 0.000` (**149.58x**) | `0.239 / 0.130 / 0.129` (**1.84x**) | `0.468 / 0.274 / 0.270` (**1.74x**) | `0.869 / 0.551 / 0.598` (**1.45x**) | `1.278 / 0.986 / 0.988` (**1.29x**) | `1.692 / 1.219 / 1.240` (**1.36x**) | `2.095 / 1.431 / 1.455` (**1.44x**) |
| **4700** | `0.059 / 0.000 / 0.000` (**242.45x**) | `0.305 / 0.179 / 0.193` (**1.58x**) | `0.625 / 0.421 / 0.403` (**1.55x**) | `1.198 / 0.827 / 0.835` (**1.43x**) | `1.833 / 1.356 / 1.374` (**1.33x**) | `2.421 / 1.769 / 1.748` (**1.39x**) | `2.960 / 2.019 / 2.044` (**1.45x**) |

*(Speedup shown in parentheses is **Current vs Bare DOM**. At 300 nodes, Current is also **1.46x–1.89x faster** than Previous Version; single-class lookup improved **1.53x–1.62x** across all 6 sizes.)*

### End-to-End (Cold Parse + Index Build + N Queries, ms / run — Bare / Prev / Curr)

| DOM Size | `1 (.cls)` Bare / Prev / Curr | `5` Bare / Prev / Curr | `10` Bare / Prev / Curr | `20` Bare / Prev / Curr | `30` Bare / Prev / Curr | `40` Bare / Prev / Curr | `50` Bare / Prev / Curr |
| ---: | :---: | :---: | :---: | :---: | :---: | :---: | :---: |
| **300** | `0.094 / 0.190 / 0.186` (0.50x) | `0.116 / 0.221 / 0.208` (0.56x) | `0.145 / 0.258 / 0.241` (0.60x) | `0.189 / 0.338 / 0.276` (0.69x) | `0.239 / 0.428 / 0.327` (0.73x) | `0.287 / 0.507 / 0.369` (0.78x) | `0.330 / 0.573 / 0.405` (0.82x) |
| **600** | `0.174 / 0.360 / 0.342` (0.51x) | `0.210 / 0.395 / 0.377` (0.56x) | `0.257 / 0.431 / 0.417` (0.62x) | `0.334 / 0.507 / 0.488` (0.68x) | `0.423 / 0.588 / 0.578` (0.73x) | `0.506 / 0.651 / 0.638` (0.79x) | `0.584 / 0.703 / 0.695` (0.84x) |
| **1200** | `0.340 / 0.691 / 0.654` (0.52x) | `0.401 / 0.749 / 0.720` (0.56x) | `0.486 / 0.814 / 0.789` (0.62x) | `0.628 / 0.935 / 0.902` (0.70x) | `0.791 / 1.081 / 1.051` (0.75x) | `0.939 / 1.185 / 1.165` (0.81x) | `1.082 / 1.276 / 1.249` (0.87x) |
| **2500** | `0.677 / 1.443 / 1.580` (0.43x) | `0.938 / 1.541 / 1.641` (0.57x) | `1.098 / 1.682 / 1.789` (0.61x) | `1.560 / 1.888 / 2.029` (0.77x) | `1.723 / 2.168 / 2.294` (0.75x) | `2.126 / 2.631 / 2.567` (0.83x) | `2.389 / 2.778 / 2.721` (0.88x) |
| **3300** | `0.918 / 1.989 / 1.894` (0.48x) | `1.186 / 2.100 / 2.014` (0.59x) | `1.378 / 2.245 / 2.130` (0.65x) | `1.802 / 2.486 / 2.499` (0.72x) | `2.220 / 2.836 / 2.930` (0.76x) | `2.638 / 3.203 / 3.185` (0.83x) | `3.043 / 3.451 / 3.354` (0.91x) |
| **4700** | `1.492 / 3.052 / 2.877` (0.52x) | `1.727 / 3.236 / 3.124` (0.55x) | `2.063 / 3.439 / 3.347` (0.62x) | `2.635 / 3.840 / 3.764` (0.70x) | `3.242 / 4.375 / 4.321` (0.75x) | `3.916 / 4.759 / 4.721` (0.83x) | `4.438 / 5.083 / 5.016` (0.88x) |

### Incremental Mutation + Query (4,700-Node DOM, 200x Fragment Append + `.featured`)

- **Full Rebuild (`invalidate()` + query):** `275.91 ms`
- **Previous Incremental (15 gap rebalances):** `23.33 ms` (`13.38x`)
- **Current O(subtree) Incremental (1 initial build, **0** extra rebuilds via `65_537` step cap):** **`2.77 ms`** (**99.59x faster** than full rebuild; **8.42x faster** than Previous Version)

## Complexity Summary

- **Index build:** $O(N)$ single iterative pass over $N$ elements using an odd prime stride (`1_000_000_007`), `hasAttributes()` guards, and a zero-allocation single-class fast path.
- **ID & Tier 1 lookups:** $O(1)$ hash lookup (faster than PHP `Dom\HTMLDocument::getElementById()`, which scans linearly $O(N)$ in `ext-dom`), cached immutable single-bucket `NodeList`s, and $O(\min |B_i|)$ `array_intersect_key()`.
- **Tier 2 queries:** $O(|S|)$ Lexbor `$el->matches()` checks over small candidate sets ($\le \max(4, 2\% \text{ of elements})$), falling back to zero-copy native `querySelectorAll()` for broad subjects.
- **Class/attribute updates:** $O(1)$ incremental bucket diffing.
- **Structural insertions/removals:** $O(K)$ over the $K$ manipulated subtree elements, using conservative `65_537` right/left-edge caps to sustain thousands of sequential `append()`/`prepend()` operations without rebuilding.
