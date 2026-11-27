# Benchmarks

A reproducible CLI benchmark suite is included at [`benchmarks/bench.php`](../benchmarks/bench.php).

## Running Locally

```bash
composer bench
# or to persist a new baseline into benchmarks/baseline.json:
XDEBUG_MODE=off php -d opcache.enable_cli=1 benchmarks/bench.php --record
```

## Methodology

- **Fixture:** 7,210 HTML5 elements (800 structured cards, headers, paragraphs, nested lists, disabled/checked inputs, Tailwind-escaped `.bg-red-500/50` classes, `lang="en-US"`, `data-kind`/`data-state` attributes, and inline case-sensitive `<svg viewBox="..."><linearGradient/><rect/></svg>`).
- **Workloads:**
  - `1 (.cls)`: Simple `.featured` class lookup.
  - `5, 10, 20, 30, 40, 50`: Balanced prefixes of a 50-query suite mixing Tier 1 simple/compound/Tailwind/`#id` lookups, Tier 2 Selectors Level 4 queries (`:has()`, `:is()`, `:where()`, multi-arg `:not()`, `:nth-child(... of ...)`, `:nth-last-child(... of ...)`, `[attr="val" i]` / `[attr="val" s]`, `:checked:disabled`, `:empty`, `:root`, sibling/child combinators, case-sensitive SVG, comma lists), and Tier 3 fallbacks (`[lang|="en"]`).
  - **100% parity pre-check** verified against Bare `Dom\HTMLDocument` across all 50 queries before timing.
- **Environment:** PHP 8.5.13 (`opcache.enable_cli=1`, `XDEBUG_MODE=off`).

## Warm Query Results (ms / batch on pre-parsed DOM)

| Queries | Bare DOM (`Dom\HTMLDocument`) | Previous Version (Pre-Tuning) | Current Version | Current vs Bare DOM | Current vs Previous |
| :--- | ---: | ---: | ---: | ---: | ---: |
| `1 (.cls)` | 0.124 ms | 0.000 ms | 0.000 ms | **291.86x** | 0.98x |
| `5` | 0.658 ms | 0.949 ms | 0.414 ms | **1.59x** | **2.29x** |
| `10` | 1.284 ms | 6.474 ms | 0.874 ms | **1.47x** | **7.41x** |
| `20` | 2.421 ms | 15.262 ms | 1.774 ms | **1.37x** | **8.61x** |
| `30` | 3.796 ms | 25.254 ms | 3.011 ms | **1.26x** | **8.39x** |
| `40` | 5.091 ms | 35.607 ms | 3.928 ms | **1.30x** | **9.07x** |
| `50` | 6.341 ms | 40.917 ms | 4.810 ms | **1.32x** | **8.51x** |

## End-to-End Results (Cold Parse + Index Build + N Queries, ms / run)

| Queries | Bare DOM (`Dom\HTMLDocument`) | Previous Version (Pre-Tuning) | Current Version | Current vs Bare DOM | Current vs Previous |
| :--- | ---: | ---: | ---: | ---: | ---: |
| `1 (.cls)` | 2.162 ms | 14.876 ms | 4.688 ms | 0.46x | **3.17x** |
| `5` | 2.762 ms | 16.003 ms | 5.410 ms | 0.51x | **2.96x** |
| `10` | 3.497 ms | 22.118 ms | 6.035 ms | 0.58x | **3.67x** |
| `20` | 4.622 ms | 31.104 ms | 7.310 ms | 0.63x | **4.26x** |
| `30` | 6.103 ms | 41.780 ms | 8.785 ms | 0.69x | **4.76x** |
| `40` | 7.233 ms | 52.341 ms | 10.211 ms | 0.71x | **5.13x** |
| `50` | 8.897 ms | 57.865 ms | 11.383 ms | 0.78x | **5.08x** |

## Incremental Mutation + Query (200x Fragment Append + `.featured` Query)

- **Full Rebuild (`invalidate()` + query):** `532.48 ms`
- **O(subtree) Incremental Sync (15 amortized gap rebalances):** `35.65 ms` (**14.94x faster** than full rebuild; **5.1x faster** than the pre-tuning `182.04 ms` baseline)

## Complexity Summary

- **Index build:** $O(N)$ single iterative pass over $N$ elements (~2.5 ms for 7,210 elements using odd prime stride to prevent `zend_hash` power-of-2 bucket collisions).
- **Tier 1 queries:** $O(\min |B_i|)$ bucket lookup and C-level `array_intersect_key()`, independent of total document size $N$.
- **Tier 2 queries:** $O(|S|)$ Lexbor `$el->matches()` checks over small subject candidate sets ($\le \max(24, 2\% \text{ of elements})$), seamlessly falling back to zero-copy native `querySelectorAll()` for broad subjects.
- **Class/attribute updates:** $O(1)$ incremental bucket diffing.
- **Structural insertions/removals:** $O(K)$ over the $K$ manipulated subtree elements, with amortized $O(1)$ gap rebalancing.
