# Changelog

All notable changes to `jimbo2150/css-indexed-dom` will be documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [Unreleased]

### Added
- `IndexedHtmlDocument` facade over PHP 8.4+ `Dom\HTMLDocument` with eager indexing by default and optional `lazyIndex: true`.
- `IndexedDocumentFragment` facade over `Dom\DocumentFragment` supporting standalone fragments (`createFromString`, `fromFragment`, `IndexedHtmlDocument::createFragment`) as well as splicing raw or indexed fragments into documents or other fragments.
- Spec-faithful immutable `NodeList` (`Countable`, `IteratorAggregate`, read-only `ArrayAccess`, `length`, `item()`, `toArray()`, `fromNative()`) and `IndexStats`.
- 3-tier hybrid selector execution backed by `jimbo2150/php-css-typed-om` (`^3.0`) and native Lexbor (`$el->matches()` / `querySelectorAll()`).
- Gap-spaced Euler-tour `(enter, exit)` index (`DomIndex`) supporting O(1) scoped descendant queries and O(subtree) incremental re-indexing for class, attribute, removal, insertion, replacement, move, and `innerHTML` mutations.
- Differential parity test suite, unit/integration tests, PHPStan level `max` config, PER-CS2.0 code-style config, GitHub Actions CI, and CLI benchmark suite.
