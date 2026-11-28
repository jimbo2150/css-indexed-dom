# Architecture

`jimbo2150/css-indexed-dom` uses a **unified `ParentNode` facade + gap-spaced hybrid index** architecture over PHP 8.4+'s native Lexbor-backed `Dom\HTMLDocument`, `Dom\DocumentFragment`, and `Dom\Element`.

## Why Composition Instead of Subclassing `Dom\*`

1. **C Property Handlers (`Dom\NodeList`):** PHP's `Dom\NodeList::$length` is resolved by an internal C `read_property` handler reading `dom_nnodemap_object`. Subclassing `Dom\NodeList` leaves the C map empty, causing `$list->length` to return `0` regardless of PHP property hooks or `__get()`. `Jimbo2150\CssIndexedDom\NodeList` implements the exact `Countable`, `IteratorAggregate`, read-only `ArrayAccess`, `$length`, and `item()` contract as a lazy-wrapping value object yielding `IndexedElement` instances.
2. **Unified `ParentNode` Contract (`IndexedHtmlDocument`, `IndexedDocumentFragment`, `IndexedElement`):** All three container/element facades implement `Jimbo2150\CssIndexedDom\ParentNode`, exposing indexed `querySelector()`, `querySelectorAll()`, `append()`, `prepend()`, `replaceChildren()`, and PHP 8.4 read-only navigation hooks (`$firstElementChild`, `$lastElementChild`, `$childElementCount`, `$children` snapshot). Every element returned by a query or navigation property is wrapped in `IndexedElement` (paired with `IndexedTokenList` for `$el->classList`), so subsequent queries and mutations remain automatically indexed.
3. **Zero-Cycle Wrapper Identity & Dynamic Root Rebinding:**
   - Each `IndexedTreeEngine` maintains a `WeakMap<Element, WeakReference<IndexedElement>>` cache so repeated lookups in the same tree return identical `===` `IndexedElement` instances without preventing garbage collection.
   - A static `WeakMap<HTMLDocument|DocumentFragment, list<WeakReference<IndexedTreeEngine>>>` root registry allows `IndexedElement` and `IndexedTokenList` (which holds the owning `IndexedElement` rather than capturing a stale engine) to dynamically rebind across fragment-to-document splicing and cross-document `adoptNode()` transfers (with an O(1) fast path when `ownerDocument` and `isConnected` match).
   - `NodeList` stores raw `list<Element>` or native `Dom\NodeList` results alongside the engine and constructs `IndexedElement` wrappers lazily on `item()`, `getIterator()`, or `toArray()`. `DomIndex` caches packed `list<Element>` arrays (not `NodeList` objects), keeping the object graph completely free of strong reference cycles.
4. **Quirks Mode & Namespace Isolation:** Rather than maintaining fragile heuristics, `IndexedTreeEngine` probes the owner `Dom\HTMLDocument` once via a detached `div` (`$probe->className = 'A'; $probe->matches('.a')`) so quirks and limited-quirks doctypes match Lexbor 100%.

## One-Pass Iterative Gap-Spaced Euler-Tour Index (`DomIndex`)

During `DomIndex::build()`, the tree is walked iteratively (zero PHP call recursion, surviving thousands of nested elements) via `firstElementChild` / `nextElementSibling` / `parentElement`:

- Every element is assigned two strictly increasing timestamps spaced by an odd prime `$stride` (`1_000_000_007` on 64-bit PHP, avoiding PHP `zend_hash` power-of-2 bucket collisions):
  - `$enter = ++$step * $stride` (preorder key)
  - `$exit = ++$step * $stride` (subtree exit bound — even leaves consume an exit tick so every element has an interior gap of `$stride - 1`)
- The root container (`Dom\HTMLDocument` or `Dom\DocumentFragment`) holds virtual bounds `$rootStart = 0` and `$rootEnd = ++$step * $stride`.
- Four maps are populated keyed by `$enter => Dom\Element`:
  - `$byClass[$classKey][$enter]` (split strictly on WHATWG ASCII whitespace `\x20\t\n\f\r`; lowercased in quirks mode)
  - `$htmlByTag[strtolower($localName)][$enter]` (HTML namespace `http://www.w3.org/1999/xhtml`)
  - `$foreignByTag[$localName][$enter]` (case-sensitive SVG / MathML elements)
  - `$byId[$idKey][$enter]` (non-empty IDs; lowercased in quirks mode)

### Scoped Descendant Filtering in O(1)

Because `$enter` and `$exit` form a strict Euler-tour containment interval, an element `$e` is a strict descendant of `$scope` if and only if:

```text
$scopeEnter < $eEnter && $eEnter < $scopeExit
```

This preserves document ancestor context (such as `main.ctx .item` queried via `$section->querySelectorAll('main.ctx .item')` or `$doc->querySelectorAll('main.ctx .item', $section)`) identical to native `Dom\Element::querySelectorAll()`, without scanning `$scope`'s DOM subtree.

## O(subtree) Incremental Re-Indexing

All manipulation methods on `IndexedHtmlDocument`, `IndexedDocumentFragment`, `IndexedElement`, and `IndexedTokenList` execute the native DOM operation first (guaranteeing atomic exception safety if `DOMException` is thrown), then update only the affected subtrees:

- **Class / Attribute updates (`classList->add/remove/toggle/replace/$value`, `$el->className = ...`, `$el->id = ...`, `setAttribute*`, `removeAttribute*`, `toggleAttribute`, `*AttributeNode*`):** Snapshot pre-mutation `className`/`id`, execute native DOM call, and diff post-mutation values in O(1). Handles quirks-mode duplicate-case tokens and HTML vs SVG attribute case-folding automatically.
- **Subtree & content removals (`remove`, `removeChild`, `$el->textContent = ...`, `$el->substitutedNodeValue = ...`):** Bounded iterative DFS over ONLY the removed subtree (never crossing `nextElementSibling`), unsetting removed entries in O(subtree) while preserving ascending bucket order and ancestor Euler intervals.
- **Structural insertions, moves, replacements, `innerHTML`, `outerHTML`, `insertAdjacentElement`, `insertAdjacentHTML`, and cross-tree transfers:**
  1. Snapshot moved connected elements, cross-root moved elements (e.g., moving an element from an `IndexedDocumentFragment` into an `IndexedHtmlDocument` or vice versa), replaced children, emptied `IndexedDocumentFragment` / raw `Dom\DocumentFragment` arguments (via `forRoot()`), and stable `$anchorBefore`/`$anchorAfter` siblings.
  2. Execute native DOM mutation.
  3. Unlink moved/removed subtrees (across both destination and source engines) and invalidate emptied fragment engines.
  4. Walk ONLY the newly spliced top-level elements between `$anchorBefore` and `$anchorAfter` (`K` elements total), using a conservative `65_537` step cap on right-edge `append()` / left-edge `prepend()` inside elements (sustaining ~2,500 consecutive appends/prepends with 0 rebuilds), bisecting middle gaps via `$step = intdiv($hi - $lo, 2 * $K + 1)`, or extending `$rootEnd` forward by `$stride` on right-edge `DocumentFragment` appends. Out-of-order bucket insertions set a lazy `$unsorted*Buckets[$key] = true` flag sorted on demand via `ksort(..., SORT_NUMERIC)`.
  5. Only if a local gap is exhausted (`$hi - $lo <= 2 * $K`) or mutating the `HTMLDocument` root directly does the engine fall back to an amortized O(1) `rebuild()`.

## Eager vs Lazy Construction & External Mutations

- By default (`$lazyIndex = false`), `IndexedHtmlDocument` and `IndexedDocumentFragment` build the index immediately during construction.
- Passing `lazyIndex: true` defers indexing until the first query that requires the index (bypassing rebuilds entirely for Tier 3 queries or single `#id` `querySelector()` lookups).
- If you mutate the underlying `Dom\HTMLDocument`, `Dom\DocumentFragment`, `Dom\Element`, or live `Dom\Attr` / `NamedNodeMap` objects directly outside the wrapper (or insert repeatedly at the exact same interior midpoint, which triggers an amortized rebuild after exhausting a local gap), call `$doc->invalidate()` (which releases `$this->index = null` immediately for GC) or `$doc->rebuild()`.
