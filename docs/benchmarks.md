# Benchmarks

A reproducible CLI benchmark is included at [`benchmarks/bench.php`](../benchmarks/bench.php).

## Running Locally

```bash
composer bench
# or:
XDEBUG_MODE=off php -d opcache.enable_cli=1 benchmarks/bench.php
```

## Measured Results (PHP 8.5.13, 5,006 Elements, 1,000 Cards)

| Workload | Native / Rebuild | Indexed (`IndexedHtmlDocument`) | Ratio / Speedup |
| :--- | ---: | ---: | ---: |
| Cold parse (20x) | 29.93 ms | 215.21 ms | +9.26 ms/doc eager index |
| Tier 1: `.featured` (40 hits, 500x) | 30.00 ms | 9.88 ms | **3.04x** |
| Tier 1: `section.card.featured` (40 hits, 500x) | 31.13 ms | 24.97 ms | **1.25x** |
| Tier 1: `querySelector('#card-750')` (500x) | 14.16 ms | 11.77 ms | **1.20x** |
| Tier 2: `main > section.featured:has(span.badge)` (500x) | 25.95 ms | 32.54 ms | 0.80x |
| Tier 2: worst-case no-match `querySelector('div.missing div')` (500x) | 28.51 ms | 39.83 ms | 0.72x (bounded via 32-miss budget) |
| Tier 3: `[data-state="open"]` fallback (200x) | 10.65 ms | 10.52 ms | 1.01x |
| 200x fragment append + `.featured` query | 1,773.42 ms (full rebuild) | 128.79 ms (O(subtree), 15 gap rebalances) | **13.77x** |

## Complexity Summary

- **Index build:** $O(N)$ single iterative pass over $N$ elements (zero recursion).
- **Tier 1 queries:** $O(\min |B_i|)$ bucket lookup and C-level `array_intersect_key()`, independent of total document size $N$.
- **Tier 2 queries:** $O(|S|)$ Lexbor `$el->matches()` checks over the subject candidate set $S$ (bounded by selectivity and 32-miss `querySelector()` fallbacks).
- **Class/attribute updates:** $O(1)$ incremental bucket diffing.
- **Structural insertions/removals:** $O(K)$ over the $K$ manipulated subtree elements, with amortized $O(1)$ gap rebalancing.
