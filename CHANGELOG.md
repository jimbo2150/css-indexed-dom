# Changelog

All notable changes to `jimbo2150/css-indexed-dom` will be documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [Unreleased]

## [1.0.0] - 2026-11-27

### Added
- `IndexedHtmlDocument` facade over PHP 8.4+ `Dom\HTMLDocument` with eager indexing by default and optional `lazyIndex: true`.
- `IndexedDocumentFragment` facade over `Dom\DocumentFragment` supporting standalone fragments (`createFromString`, `fromFragment`, `IndexedHtmlDocument::createFragment` with consistent `$contextTag` validation) as well as splicing raw or indexed fragments into documents or other fragments.
- Spec-faithful immutable `NodeList` (`Countable`, `IteratorAggregate`, read-only `ArrayAccess`, `length`, `item()`, `toArray()`, `fromNative()`) and `IndexStats`.
- 3-tier hybrid selector execution backed by `jimbo2150/php-css-typed-om` (`^3.0`) and native Lexbor (`$el->matches()` / `querySelectorAll()`), including planner size/branch ceilings (`4096` bytes / `64` branches), cumulative Tier 2 fallback budgets, and bounded planner/single-bucket caches.
- Gap-spaced Euler-tour `(enter, exit)` index (`DomIndex`) using odd prime strides, supporting $O(1)$ scoped descendant queries, $O(1)$ `getElementById()`/`#id` lookups, namespace-aware HTML/SVG/MathML tag indexing, quirks-mode case folding, and $O(\text{subtree})$ incremental re-indexing for class, attribute, removal, insertion, replacement, move, and `innerHTML` mutations (including external `IndexedDocumentFragment` parent invalidation).
- Comprehensive unit, integration, and differential Lexbor parity test suite (124 tests / 1,004 assertions), PHPStan level `max` config (`src`, `tests`, `benchmarks`), PER-CS2.0 code-style config, GitHub Actions CI (`8.4` lowest/highest and `8.5`), `.gitattributes` `export-ignore` rules, security boundary docs, and 6-size CLI benchmark suite (`300`–`4,700` elements).

[Unreleased]: https://github.com/jimbo2150/css-indexed-dom/compare/v1.0.0...HEAD
[1.0.0]: https://github.com/jimbo2150/css-indexed-dom/releases/tag/v1.0.0
