# AGENTS.md — `jimbo2150/css-indexed-dom` - CSS Selector-Indexed DOM

## Project Overview

`jimbo2150/css-indexed-dom` is an Apache-2.0 PHP 8.4+ library providing fast, indexed CSS selector queries over PHP's native `Dom\HTMLDocument` and `Dom\DocumentFragment` with strict Selectors Level 4 parity, eager-by-default indexing (`$lazyIndex = false` with optional `lazyIndex: true`), and O(subtree) incremental re-indexing for DOM manipulations.

CSS parsing and tokenization are delegated to [`jimbo2150/php-css-typed-om`](https://github.com/jimbo2150/php-css-typed-om) (`^3.0`).

## Architecture Map

- `src/ParentNode.php` — Public `ParentNode` interface shared across documents, fragments, and elements (`$firstElementChild`, `$lastElementChild`, `$childElementCount`, `$children`, `querySelector`, `querySelectorAll`, `append`, `prepend`, `replaceChildren`).
- `src/IndexedHtmlDocument.php` — Public `ParentNode` facade over `Dom\HTMLDocument` (factories, `createElement`, `createElementNS`, `wrap`, `querySelectorAll`, `querySelector`, `getElementById`, `createFragment`, document-level mutations, lifecycle).
- `src/IndexedDocumentFragment.php` — Public `ParentNode` facade over `Dom\DocumentFragment` (standalone fragment creation, `wrap`, queries, fragment-level mutations, lifecycle).
- `src/IndexedElement.php` — Public `ParentNode` & `Element` facade over `Dom\Element` with dynamic root-engine rebinding, auto-synced properties (`$className`, `$id`, `$classList`, `$innerHTML`, `$outerHTML`, `$textContent`, `$substitutedNodeValue`), and indexed queries/mutations.
- `src/IndexedTokenList.php` — Index-synchronized `Dom\TokenList` facade (`$element->classList`) holding the owning `IndexedElement`.
- `src/NodeList.php` — Spec-faithful immutable snapshot `NodeList` (`Countable`, `IteratorAggregate`, read-only `ArrayAccess`, `public readonly int $length`, `item(): ?IndexedElement`, `toArray()`, `fromNative()`), wrapping `IndexedElement` lazily on access.
- `src/IndexStats.php` — Readonly diagnostic DTO (`elementCount`, `classCount`, `tagCount`, `idCount`, `dirty`, `quirksMode`, `rebuildCount`).
- `src/Internal/IndexedTreeEngine.php` — Shared query router, `WeakMap`/`WeakReference` wrapper & root registry, cross-tree transfer sync, bypass fast paths, and O(subtree) mutation-sync engine composed by all public facades.
- `src/Internal/DomIndex.php` — Iterative zero-recursion Euler-tour `(enter, exit)` tree walker, tag/class/id buckets, C-level `array_intersect_key` intersection, lazy per-bucket sorting, packed single-bucket value cache, and O(subtree) insert/remove/update.
- `src/Internal/SelectorPlanner.php`, `SelectorPlan.php`, `CompoundSubject.php` — Hybrid selector planner backed by `CSSSelectorList::parse()` + `CSSTokenizer` (with `:is()`/`:where()` expansion bounded by depth `8` and branch count `64`, and a bounded 256-entry FIFO cache skipping selectors > 2048 bytes).
- `src/Internal/ClassTokenParser.php` — WHATWG HTML ASCII whitespace (`\x20`, `\x09`, `\x0A`, `\x0C`, `\x0D`) class tokenizer.
- `tests/Unit/` & `tests/Integration/` — PHPUnit unit, integration, fragment, `ParentNode`/`IndexedElement`, mutation-sync, scoped-query, edge-case, and native differential parity tests.

## Non-Negotiable Architectural Invariants

1. **Never Subclass `Dom\*` or `Dom\NodeList`:**
   - PHP's `Dom\NodeList::$length` is backed by a C property handler (`dom_nnodemap_object`); subclassing `Dom\NodeList` leaves `$length` permanently `0` and breaks `$list[$i]`. Always compose `Dom\HTMLDocument`/`Dom\DocumentFragment` and return `Jimbo2150\CssIndexedDom\NodeList`.
2. **Strict Selectors Level 4 / Lexbor Parity:**
   - **Quirks mode:** Probe once per document via detached `div` (`$probe->className = 'A'; $probe->matches('.a')`). In quirks mode, class and `#id` index keys are ASCII-lowercased (`strtolower()`).
   - **Foreign elements (SVG/MathML):** Only HTML namespace (`http://www.w3.org/1999/xhtml`) tag names are lowercased into `$htmlByTag`; non-HTML tags live case-sensitively in `$foreignByTag`.
   - **WHATWG ASCII whitespace:** `ClassTokenParser` splits ONLY on `\x20`, `\x09`, `\x0A`, `\x0C`, `\x0D` — never `\v` or NBSP.
   - **Native `DOMException` parity:** Any Tier 2 branch where 0 candidates are passed to `$el->matches()` (including empty scopes or pruned comma-list branches) MUST invoke `$syntaxProbeElement->matches($branch->matchSelector)`.
   - **Comma-list `querySelector()`:** Must select the match with the **lowest preorder** across all branches while still syntax-probing any unscanned Tier 2 branch.
   - **Single-branch Tier 2 match string:** Pass the original raw `$selectors` (not canonicalized text) to `$el->matches()` to avoid parser-vs-Lexbor canonicalization drift.
3. **`php-css-typed-om` Token Depth & Fallback Rules:**
   - Increment `$parenDepth` on **both `CSSTokenType::Function` and `CSSTokenType::LeftParenthesis`**, and decrement on `CSSTokenType::RightParenthesis`.
   - Trim leading/trailing `CSSTokenType::Whitespace` and ignore `CSSTokenType::Eof`.
   - Route `Delim('|')` when `$bracketDepth === 0`, `Delim('&')`, `::`, `:scope`, and legacy single-colon pseudo-elements (`:before`, `:after`, `:first-line`, `:first-letter`) at any depth to Tier 3 (`NATIVE_FALLBACK`).
4. **Euler-Tour Gap Indexing & Mutation Sync Safety:**
   - Keep `build()`, `removeSubtree()`, and `insertSubtreesBetween()` strictly iterative (never recursive) to survive arbitrarily deep DOMs.
   - `removeSubtree()` MUST stop backtracking at `$root` and NEVER visit `$root->nextElementSibling`, and MUST clean all four `$unsorted*Buckets` flags (`class`, `id`, `htmlTag`, `foreignTag`) when buckets empty.
   - Use **odd** strides (`1_000_000_007` on 64-bit, `257` on 32-bit, and odd bisection `$step` values) — NEVER power-of-2 strides (`1 << 30`), which cause PHP's `zend_hash` power-of-2 modulo hashing to collide every integer key into bucket 0.
   - `before` / `after` / `replaceWith` MUST return immediately when `$element->parentNode === null` (detached no-op guard) before unlinking moved nodes or invalidating fragments.
   - `IndexedDocumentFragment` arguments MUST only be invalidated *after* native DOM mutation succeeds.
   - Right-edge fragment root extension MUST check integer overflow with `intdiv(PHP_INT_MAX - $lo, $stride)` and MUST NOT trigger `rebuild()` on `Dom\DocumentFragment` roots.
   - `IndexedDocumentFragment::createFromString()` MUST transfer parsed nodes using `while ($context->firstChild !== null)` (never `foreach ($context->childNodes ...)`).
   - `invalidate()` sets `$this->index = null` so strong `Dom\Element` references are freed immediately.

## Development & Verification Commands

Follow a strict TDD workflow (write failing test -> implement -> refactor -> run full checks):

```bash
composer validate --strict
composer cs-check     # ./vendor/bin/php-cs-fixer fix --dry-run --diff
composer cs-fix       # ./vendor/bin/php-cs-fixer fix
composer stan         # ./vendor/bin/phpstan analyse --memory-limit=512M (level max)
composer test         # ./vendor/bin/phpunit
composer check        # Runs cs-check + stan + test
composer bench        # XDEBUG_MODE=off php -d opcache.enable_cli=1 benchmarks/bench.php
```

## Benchmarking & Performance Regression Protocol

Whenever changes are made and benchmarks are run, execute a full comparison against **Bare `Dom\HTMLDocument` (without indexing)**, the **Previous Version** (`benchmarks/baseline.json`), and the **Current Version** across **6 modern-website DOM sizes (`300`, `600`, `1200`, `2500`, `3300`, and `4700` elements with ~37–39% media elements)** for:

- **1 query** (simple `.class` lookup)
- **5, 10, 20, 30, 40, and 50 queries** using a balanced mix of simple, advanced, media-aware, and complex CSS selectors including Selectors Level 4 features (`:has()`, `:is()`, `:where()`, multi-argument `:not()`, `:nth-child(... of ...)`, `:nth-last-child(... of ...)`, `[attr="val" i]` / `[attr="val" s]`, `[lang|="en"]`, `:checked:disabled`, `:empty`, `:root`, Tailwind CSS escapes, case-sensitive SVG selectors, and comma-separated selector lists).

Requirements:
1. Run `composer bench` (with OPcache enabled and Xdebug disabled) after changes that affect parsing, indexing, querying, or mutations.
2. Verify 100% match-count/element-path parity between Bare DOM and Current Version across all 50 queries and all 6 DOM sizes before timing.
3. Compare and record both **End-to-End (cold parse + index build + N queries)** and **Warm (N queries on pre-parsed DOM)** timings in `docs/benchmarks.md` (and update the summary in `README.md`).
4. When establishing a new release or milestone baseline, persist updated numbers via `XDEBUG_MODE=off php -d opcache.enable_cli=1 benchmarks/bench.php --record`.
5. Note on `Dom\HTMLDocument::getElementById()` & planner caching: `Dom\HTMLDocument::getElementById()` is $O(N)$ linear in PHP `ext-dom`, so `IndexedTreeEngine::getElementById()` and unscoped `#id` `querySelector()` serve from `$byId` in $O(1)$ whenever the index is built (preserving case-sensitivity in quirks mode), delegating to native `getElementById()` only when lazy/dirty. `SelectorPlanner::shared()` caches selector plans across instances.

