# AGENTS.md — `jimbo2150/css-indexed-dom`

## Project Overview

`jimbo2150/css-indexed-dom` is an Apache-2.0 PHP 8.4+ library providing fast, indexed CSS selector queries over PHP's native `Dom\HTMLDocument` and `Dom\DocumentFragment` with strict Selectors Level 4 parity, eager-by-default indexing (`$lazyIndex = false` with optional `lazyIndex: true`), and O(subtree) incremental re-indexing for DOM manipulations.

CSS parsing and tokenization are delegated to [`jimbo2150/php-css-typed-om`](https://github.com/jimbo2150/php-css-typed-om) (`^3.0`).

## Architecture Map

- `src/IndexedHtmlDocument.php` — Public facade over `Dom\HTMLDocument` (factories, `querySelectorAll`, `querySelector`, `getElementById`, `createFragment`, mutation helpers, lifecycle).
- `src/IndexedDocumentFragment.php` — Public facade over `Dom\DocumentFragment` (standalone fragment creation, queries, mutations, lifecycle).
- `src/NodeList.php` — Spec-faithful immutable snapshot `NodeList` (`Countable`, `IteratorAggregate`, read-only `ArrayAccess`, `public readonly int $length`, `item()`, `toArray()`, `fromNative()`).
- `src/IndexStats.php` — Readonly diagnostic DTO (`elementCount`, `classCount`, `tagCount`, `idCount`, `dirty`, `quirksMode`, `rebuildCount`).
- `src/Internal/IndexedTreeEngine.php` — Shared query router, bypass fast paths, and O(subtree) mutation-sync engine composed by both public facades.
- `src/Internal/DomIndex.php` — Iterative zero-recursion Euler-tour `(enter, exit)` tree walker, tag/class/id buckets, C-level `array_intersect_key` intersection, lazy per-bucket sorting, and O(subtree) insert/remove/update.
- `src/Internal/SelectorPlanner.php`, `SelectorPlan.php`, `CompoundSubject.php` — Hybrid selector planner backed by `CSSSelectorList::parse()` + `CSSTokenizer::tokenize()`, with a bounded 256-entry FIFO cache (skipping selectors > 2048 bytes).
- `src/Internal/ClassTokenParser.php` — WHATWG HTML ASCII whitespace (`\x20`, `\x09`, `\x0A`, `\x0C`, `\x0D`) class tokenizer.
- `tests/Unit/` & `tests/Integration/` — PHPUnit unit, integration, fragment, mutation-sync, scoped-query, edge-case, and native differential parity tests.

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
   - Route `Delim('|')` when `$bracketDepth === 0`, `Delim('&')`, `::`, and `:scope` (at any depth) to Tier 3 (`NATIVE_FALLBACK`).
4. **Euler-Tour Gap Indexing & Mutation Sync Safety:**
   - Keep `build()`, `removeSubtree()`, and `insertSubtreesBetween()` strictly iterative (never recursive) to survive arbitrarily deep DOMs.
   - `removeSubtree()` MUST stop backtracking at `$root` and NEVER visit `$root->nextElementSibling`, and MUST clean all four `$unsorted*Buckets` flags (`class`, `id`, `htmlTag`, `foreignTag`) when buckets empty.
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
