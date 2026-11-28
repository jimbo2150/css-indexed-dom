# Selector Execution & Parity

`SelectorPlanner` uses [`jimbo2150/php-css-typed-om`](https://github.com/jimbo2150/php-css-typed-om) (`^3.0`) — specifically `CSSSelectorList::parse()` (Selectors Level 4 parser) and `CSSTokenizer` (CSS Syntax Level 3 tokenizer) — to classify each selector into one of three execution tiers. Parsed plans are stored in a bounded 256-entry FIFO cache (selectors exceeding 2,048 bytes bypass the cache).

## 3-Tier Hybrid Routing

| Tier | Description | Examples | Execution Strategy |
| :--- | :--- | :--- | :--- |
| **Tier 1 (`PURE_INDEX`)** | Single compound selector or `:is()`/`:where()` branches with only tag, `.class`, and/or `#id` | `.card`, `div.card.active`, `#hero`, `div.bg-red-500\/50`, `:is(.a, .b)`, `:where(.a, p)` | Pure `DomIndex` bucket lookup + C-level `array_intersect_key()` (union + preorder sort for lists). Zero native DOM scan. |
| **Tier 2 (`HYBRID_SUBJECT`)** | Complex, attributed, pseudo, or anchored/complex `:is()`/`:where()` whose subjects have ≥1 indexable tag, `.class`, or `#id` | `main > section.card:has(> img)`, `article.card :is(h2.title, span.badge)`, `li.item:not(.disabled)`, `a[href^="https"]` | Narrow to subject candidates from `DomIndex`, then verify each candidate with native `$el->matches()`. |
| **Tier 3 (`NATIVE_FALLBACK`)** | Unindexable subjects, namespaces, nesting, `:scope`, invalid syntax, or pseudo-elements (error cases) | `*[data-x]`, `:is(.a, [data-x])`, `[href]`, `svg\|rect`, `:scope`, `.123`, `.btn::before`, `.btn:before` | Direct delegation to native `querySelectorAll()` / `querySelector()`, preserving exact Lexbor behavior and `DOMException` errors. |

### `:is()` and `:where()` Expansion Rules

- **Raw token expansion after strict top-level parse:** `CSSSelectorList::parse()` enforces top-level syntax and leading-combinator checks, while `SelectorPlanner` expands `:is()` and `:where()` from `CSSTokenizer` tokens (slicing multi-branch match strings from `$tokenizer->getPreprocessedSource()`). This avoids silent argument drops from `php-css-typed-om`'s forgiving parser on valid Lexbor selectors such as `a[lang|="en"]` inside `:is(.a, a[lang|="en"])`.
- **Tier 1 vs Tier 2:** Standalone pure-simple `:is(.a, .b)` / `:where(.a, .b)` / `div:is(.a, .b)` expand into Tier 1 branches deduplicated and sorted in document preorder. Any combinator, attribute, non-`:is`/`:where` pseudo-class, or tag conflict (`div:is(DIV.a, span.b)`, `linearGradient:is(lineargradient)`) keeps the expanded branches in Tier 2 so Lexbor `$el->matches()` decides HTML vs SVG/MathML case parity.
- **Bounded expansion & graceful fallback:** Nesting is bounded at depth `8` and total/Cartesian branches at `64`. If an inner argument is unindexable (`[data-x]`, `*`), malformed in a forgiving list (`.123`, `:bogus`, `> .b`, `.b:[x]`), or exceeds depth/branch ceilings, anchored forms (`div:is(.a, [data-x])`) gracefully degrade to Tier 2 on the outer subject (`div`), while unanchored forms (`:is(.a, [data-x])`) fall back to Tier 3.
- **Empty `:is()` / `:where()`:** Empty arguments (`:is()`, `:where()`, `div:is()`) throw `DOMException` in Lexbor and route directly to Tier 3.

### Error Cases & Pseudo-Elements

Pseudo-elements such as `.btn::before`, `.btn::after`, or legacy single-colon `.btn:before`, `.btn:after`, `.btn:first-line`, `.btn:first-letter` do **not** exist as nodes in the DOM tree (`NodeList` can only contain real `Dom\Element` instances). In PHP's native `Dom\HTMLDocument` (Lexbor), querying any pseudo-element is an **error case** that throws `DOMException` (`Invalid selector`). `SelectorPlanner` routes both `::` and legacy single-colon pseudo-elements at any depth to Tier 3 so `css-indexed-dom` throws the exact native `DOMException`.

### Special Fast Paths & Thresholds

- **O(1) `#id` lookup (`getElementById` & `querySelector('#id')`):** Native `Dom\HTMLDocument::getElementById()` is $O(N)$ linear in PHP `ext-dom`. Whenever the index is built, `IndexedHtmlDocument::getElementById()` and unscoped `#id` `querySelector()` serve directly from `$byId` in $O(1)$ (still preserving strict case-sensitivity for `getElementById()` in quirks mode), delegating to native `getElementById()` only when lazy/dirty.
- **Shared plan cache:** `SelectorPlanner::shared()` caches up to 256 parsed selector plans across document/fragment instances in the same process.
- **Selectivity fallback (`querySelectorAll`):** If a Tier 2 subject matches more than `min(256, max(4, 2% of indexed elements))`, execution switches to a single zero-copy native `querySelectorAll()` view (`NodeList::fromQueryResult()`) to avoid per-candidate PHP-to-C `$el->matches()` overhead.
- **Single-bucket packed value cache:** Unscoped Tier 1 single-class, single-tag, and single-ID queries reuse a bounded 128-entry packed `list<Element>` cache inside `DomIndex` (invalidated atomically on mutations), wrapped lazily by `NodeList` with zero strong reference cycles.
- **Empty candidate syntax probe:** Whenever 0 Tier 2 candidates reach `$el->matches()` (e.g., missing class on a pseudo-selector like `.missing:bad-pseudo` or empty `$scope`), the engine evaluates `$syntaxProbeElement->matches($branch)` in O(1) so invalid selectors always throw native `DOMException`.
- **Single-branch raw selector preservation:** Single-branch Tier 2 queries pass the original raw `$selectors` string to `$el->matches()` to avoid any canonicalization differences between `CSSSelectorList` and Lexbor.
- **Comma-separated selector lists:** `querySelectorAll()` unions preorder-keyed branch results and sorts via `ksort(..., SORT_NUMERIC)`. `querySelector()` tracks the lowest preorder across all branches, pruning later candidate loops at `$order >= $bestOrder` while still syntax-probing any Tier 2 branch whose `$el->matches()` was skipped.
