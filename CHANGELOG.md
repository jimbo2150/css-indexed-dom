# Changelog

All notable changes to `jimbo2150/css-indexed-dom` will be documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [Unreleased]

### Added
- `ParentNode` interface (`$firstElementChild`, `$lastElementChild`, `$childElementCount`, `$children`, `querySelector()`, `querySelectorAll()`, `append()`, `prepend()`, `replaceChildren()`) implemented across `IndexedHtmlDocument`, `IndexedDocumentFragment`, and `IndexedElement`.
- `IndexedElement` and `IndexedTokenList` facades over `Dom\Element` and `Dom\TokenList` with per-engine `WeakMap` identity, dynamic root-engine rebinding across fragment splicing and `adoptNode()`, automatic index synchronization for all property writes (`$className`, `$id`, `$innerHTML`, `$outerHTML`, `$textContent`, `$substitutedNodeValue`), `classList`, `insertAdjacentElement()`, `insertAdjacentHTML()`, `*AttributeNS()`, `*AttributeNode()`, `appendChild()`, `removeChild()`, and cross-tree element transfer sync.
- `IndexedHtmlDocument::createElement()`, `createElementNS()`, `wrap()`, `$documentElement`, `$body`, `$head`, and `IndexedDocumentFragment::wrap()`.
- Indexed `:is()` and `:where()` selector planning in `SelectorPlanner` (Tier 1 for pure-simple branches, Tier 2 for complex/anchored/tag-conflicting branches, raw token slicing via `CSSTokenizer::getPreprocessedSource()` preserving `a[lang|="en"]` inside forgiving lists, bounded at depth `8` and `64` branches).
- Explicit documentation that pseudo-elements (`.btn::before`, `.btn:before`, etc.) do not exist in the DOM and are error cases throwing `DOMException` in native Lexbor.

### Changed (**Breaking — v2.0.0**)
- `querySelector()`, `getElementById()`, `NodeList`, and element-navigation properties now return `IndexedElement` instead of raw `Dom\Element` (use `$el->element()` when the underlying `Dom\Element` is needed).
- `IndexedHtmlDocument` and `IndexedDocumentFragment` mutation methods (`append()`, `prepend()`, `replaceChildren()`, `appendChild()`, `insertBefore()`, `replaceChild()`, `removeChild()`) now operate on `$this` to match `Dom\ParentNode` / `Dom\Node`, replacing the v1.0 2-argument element helper methods on `IndexedHtmlDocument`/`IndexedDocumentFragment` (call `addClass()`, `setAttribute()`, `remove()`, etc. directly on `IndexedElement`).
- `DomIndex` now caches packed `list<Element>` arrays (`getClassValues()`, `getTagValues()`, `getIdValues()`) rather than `NodeList` objects, eliminating cyclic references while preserving lazy `NodeList` wrapping.

## [2.0.1] - 2026-11-28

### Fixed
- Replaced PHP 8.5-only `Dom\Element::insertAdjacentHTML()` and `Dom\Element::$outerHTML` usages in `IndexedElement` and `IndexedTreeEngine` with PHP 8.4+ compatible implementations using `saveHtml()`, `innerHTML` context parsing (`<table>`, `<svg>`, `<textarea>`, `<html>`, `<template>` fallback), and `DOMException` parity (`NO_MODIFICATION_ALLOWED_ERR` / `INVALID_MODIFICATION_ERR`).
- Pinned `phpVersion: 80400` in `phpstan.neon.dist` so static analysis enforces PHP 8.4 compatibility even when run on PHP 8.5.

## [1.0.0] - 2026-11-27

### Added
- `IndexedHtmlDocument` facade over PHP 8.4+ `Dom\HTMLDocument` with eager indexing by default and optional `lazyIndex: true`.
- `IndexedDocumentFragment` facade over `Dom\DocumentFragment` supporting standalone fragments (`createFromString`, `fromFragment`, `IndexedHtmlDocument::createFragment` with consistent `$contextTag` validation) as well as splicing raw or indexed fragments into documents or other fragments.
- Spec-faithful immutable `NodeList` (`Countable`, `IteratorAggregate`, read-only `ArrayAccess`, `length`, `item()`, `toArray()`, `fromNative()`) and `IndexStats`.
- 3-tier hybrid selector execution backed by `jimbo2150/php-css-typed-om` (`^3.0`) and native Lexbor (`$el->matches()` / `querySelectorAll()`), including planner size/branch ceilings (`4096` bytes / `64` branches), cumulative Tier 2 fallback budgets, and bounded planner/single-bucket caches.
- Gap-spaced Euler-tour `(enter, exit)` index (`DomIndex`) using odd prime strides, supporting $O(1)$ scoped descendant queries, $O(1)$ `getElementById()`/`#id` lookups, namespace-aware HTML/SVG/MathML tag indexing, quirks-mode case folding, and $O(\text{subtree})$ incremental re-indexing for class, attribute, removal, insertion, replacement, move, and `innerHTML` mutations (including external `IndexedDocumentFragment` parent invalidation).
- Comprehensive unit, integration, and differential Lexbor parity test suite (124 tests / 1,004 assertions), PHPStan level `max` config (`src`, `tests`, `benchmarks`), PER-CS2.0 code-style config, GitHub Actions CI (`8.4` lowest/highest and `8.5`), `.gitattributes` `export-ignore` rules, security boundary docs, and 6-size CLI benchmark suite (`300`–`4,700` elements).

[Unreleased]: https://github.com/jimbo2150/css-indexed-dom/compare/v2.0.1...HEAD
[2.0.1]: https://github.com/jimbo2150/css-indexed-dom/compare/v2.0.0...v2.0.1
[1.0.0]: https://github.com/jimbo2150/css-indexed-dom/releases/tag/v1.0.0
