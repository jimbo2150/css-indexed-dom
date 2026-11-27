# Selector Execution & Parity

`SelectorPlanner` uses [`jimbo2150/php-css-typed-om`](https://github.com/jimbo2150/php-css-typed-om) (`^3.0`) — specifically `CSSSelectorList::parse()` (Selectors Level 4 parser) and `CSSTokenizer::tokenize()` (CSS Syntax Level 3 tokenizer) — to classify each selector into one of three execution tiers. Parsed plans are stored in a bounded 256-entry FIFO cache (selectors exceeding 2,048 bytes bypass the cache).

## 3-Tier Hybrid Routing

| Tier | Description | Examples | Execution Strategy |
| :--- | :--- | :--- | :--- |
| **Tier 1 (`PURE_INDEX`)** | Single compound selector with only tag, `.class`, and/or `#id` | `.card`, `div.card.active`, `#hero`, `div.bg-red-500\/50` | Pure `DomIndex` bucket lookup + C-level `array_intersect_key()`. Zero native DOM scan. |
| **Tier 2 (`HYBRID_SUBJECT`)** | Complex or attributed/pseudo selector whose rightmost subject has ≥1 indexable tag, `.class`, or `#id` | `main > section.card:has(> img)`, `li.item:not(.disabled)`, `a[href^="https"]` | Narrow to subject candidates from `DomIndex`, then verify each candidate with native `$el->matches()`. |
| **Tier 3 (`NATIVE_FALLBACK`)** | Unindexable subject, namespaces, nesting, pseudo-elements, `:scope`, or invalid syntax | `*[data-x]`, `:is(.a, .b)`, `[href]`, `svg\|rect`, `.btn::before`, `:scope`, `.123` | Direct delegation to native `querySelectorAll()` / `querySelector()`, preserving exact Lexbor behavior and `DOMException` errors. |

### Special Fast Paths & Thresholds

- **O(1) `#id` lookup (`getElementById` & `querySelector('#id')`):** Native `Dom\HTMLDocument::getElementById()` is $O(N)$ linear in PHP `ext-dom`. Whenever the index is built, `IndexedHtmlDocument::getElementById()` and unscoped `#id` `querySelector()` serve directly from `$byId` in $O(1)$ (still preserving strict case-sensitivity for `getElementById()` in quirks mode), delegating to native `getElementById()` only when lazy/dirty.
- **Shared plan cache:** `SelectorPlanner::shared()` caches up to 256 parsed selector plans across document/fragment instances in the same process.
- **Selectivity fallback (`querySelectorAll`):** If a Tier 2 subject matches more than `max(4, 2% of indexed elements)`, execution switches to a single zero-copy native `querySelectorAll()` pass (`NodeList::fromQueryResult()`) to avoid per-candidate PHP-to-C `$el->matches()` overhead.
- **Single-bucket `NodeList` cache:** Unscoped Tier 1 single-class, single-tag, and single-ID queries reuse a bounded 128-entry immutable `NodeList` cache (invalidated atomically on mutations).
- **Empty candidate syntax probe:** Whenever 0 Tier 2 candidates reach `$el->matches()` (e.g., missing class on a pseudo-selector like `.missing:bad-pseudo` or empty `$scope`), the engine evaluates `$syntaxProbeElement->matches($branch)` in O(1) so invalid selectors always throw native `DOMException`.
- **Single-branch raw selector preservation:** Single-branch Tier 2 queries pass the original raw `$selectors` string to `$el->matches()` to avoid any canonicalization differences between `CSSSelectorList` and Lexbor.
- **Comma-separated selector lists:** `querySelectorAll()` unions preorder-keyed branch results and sorts via `ksort(..., SORT_NUMERIC)`. `querySelector()` tracks the lowest preorder across all branches, pruning later candidate loops at `$order >= $bestOrder` while still syntax-probing any Tier 2 branch whose `$el->matches()` was skipped.
