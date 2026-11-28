<?php

declare(strict_types=1);

namespace Jimbo2150\CssIndexedDom;

use Dom\Element;
use Dom\HTMLDocument;
use Dom\Node;
use Jimbo2150\CssIndexedDom\Internal\IndexedTreeEngine;

/**
 * Facade over PHP's native `Dom\HTMLDocument` providing indexed CSS selector queries,
 * O(subtree) incremental mutation sync, and strict Selectors Level 4 parity.
 */
final class IndexedHtmlDocument implements ParentNode
{
    private readonly IndexedTreeEngine $engine;

    private function __construct(
        private readonly HTMLDocument $document,
        bool $lazyIndex = false,
    ) {
        $this->engine = new IndexedTreeEngine($this->document, $this->document, $lazyIndex);
    }

    public ?IndexedElement $documentElement {
        get {
            $el = $this->document->documentElement;

            return $el !== null ? $this->engine->wrapElement($el) : null;
        }
    }

    /**
     * Read-only property hook returning the `<body>` element (use `$doc->body?->replaceWith(...)` to replace).
     */
    public ?IndexedElement $body {
        get {
            $el = $this->document->body;

            return $el !== null ? $this->engine->wrapElement($el) : null;
        }
    }

    public ?IndexedElement $head {
        get {
            $el = $this->document->head;

            return $el !== null ? $this->engine->wrapElement($el) : null;
        }
    }

    public ?IndexedElement $firstElementChild {
        get {
            $el = $this->document->firstElementChild;

            return $el !== null ? $this->engine->wrapElement($el) : null;
        }
    }

    public ?IndexedElement $lastElementChild {
        get {
            $el = $this->document->lastElementChild;

            return $el !== null ? $this->engine->wrapElement($el) : null;
        }
    }

    public int $childElementCount {
        get => $this->document->childElementCount;
    }

    public NodeList $children {
        get => $this->engine->directElementChildren($this->document);
    }

    /**
     * Parses an HTML5 document string verbatim (no sanitization is applied).
     */
    public static function createFromString(
        string $source,
        int $options = 0,
        ?string $overrideEncoding = null,
        bool $lazyIndex = false,
    ): self {
        return new self(
            HTMLDocument::createFromString($source, $options, $overrideEncoding),
            $lazyIndex,
        );
    }

    /**
     * Loads and parses an HTML5 document from `$path` via `Dom\HTMLDocument::createFromFile()`.
     *
     * Note: PHP stream wrappers (`http://`, `php://`, `phar://`, local file paths, etc.) are honored by
     * `Dom\HTMLDocument::createFromFile()`. Never pass untrusted user input directly as `$path`. HTML is parsed verbatim without sanitization.
     */
    public static function createFromFile(
        string $path,
        int $options = 0,
        ?string $overrideEncoding = null,
        bool $lazyIndex = false,
    ): self {
        return new self(
            HTMLDocument::createFromFile($path, $options, $overrideEncoding),
            $lazyIndex,
        );
    }

    public static function createEmpty(
        string $encoding = 'UTF-8',
        bool $lazyIndex = false,
    ): self {
        return new self(HTMLDocument::createEmpty($encoding), $lazyIndex);
    }

    public static function fromDocument(HTMLDocument $document, bool $lazyIndex = false): self
    {
        return new self($document, $lazyIndex);
    }

    public function createElement(string $localName): IndexedElement
    {
        return $this->engine->wrapElement($this->document->createElement($localName));
    }

    public function createElementNS(?string $namespace, string $qualifiedName): IndexedElement
    {
        return $this->engine->wrapElement($this->document->createElementNS($namespace, $qualifiedName));
    }

    public function wrap(Element $element): IndexedElement
    {
        return $this->engine->assertOwnedAndWrap($element, 'Element');
    }

    /**
     * Parses HTML markup in the context of `$contextTag` verbatim (no sanitization is applied).
     * Never pass untrusted `$contextTag` values (restrict to a fixed allowlist such as `div` or `tbody`).
     */
    public function createFragment(
        ?string $html = null,
        string $contextTag = 'div',
        bool $lazyIndex = false,
    ): IndexedDocumentFragment {
        if ($html === null && $contextTag === 'div') {
            return IndexedDocumentFragment::fromFragment($this->document->createDocumentFragment(), $lazyIndex);
        }

        return IndexedDocumentFragment::createFromString($html ?? '', $this->document, $contextTag, $lazyIndex);
    }

    public function querySelectorAll(string $selectors, Element|IndexedElement|null $scope = null): NodeList
    {
        return $this->engine->querySelectorAll($selectors, $scope);
    }

    public function querySelector(string $selectors, Element|IndexedElement|null $scope = null): ?IndexedElement
    {
        return $this->engine->querySelector($selectors, $scope);
    }

    public function getElementById(string $elementId): ?IndexedElement
    {
        return $this->engine->getElementById($elementId);
    }

    public function append(Node|IndexedElement|IndexedDocumentFragment|string ...$nodes): void
    {
        $this->engine->append($this->document, ...$nodes);
    }

    public function prepend(Node|IndexedElement|IndexedDocumentFragment|string ...$nodes): void
    {
        $this->engine->prepend($this->document, ...$nodes);
    }

    public function replaceChildren(Node|IndexedElement|IndexedDocumentFragment|string ...$nodes): void
    {
        $this->engine->replaceChildren($this->document, ...$nodes);
    }

    public function appendChild(Node|IndexedElement|IndexedDocumentFragment $node): Node|IndexedElement
    {
        return $this->engine->appendChild($this->document, $node);
    }

    public function insertBefore(
        Node|IndexedElement|IndexedDocumentFragment $node,
        Node|IndexedElement|null $child = null,
    ): Node|IndexedElement {
        return $this->engine->insertBefore($this->document, $node, $child);
    }

    public function replaceChild(
        Node|IndexedElement|IndexedDocumentFragment $node,
        Node|IndexedElement $child,
    ): Node|IndexedElement {
        return $this->engine->replaceChild($this->document, $node, $child);
    }

    public function removeChild(Node|IndexedElement $child): Node|IndexedElement
    {
        return $this->engine->removeChild($this->document, $child);
    }

    public function invalidate(): void
    {
        $this->engine->invalidate();
    }

    public function rebuild(): void
    {
        $this->engine->rebuild();
    }

    public function isDirty(): bool
    {
        return $this->engine->isDirty();
    }

    public function indexStats(): IndexStats
    {
        return $this->engine->indexStats();
    }

    public function document(): HTMLDocument
    {
        return $this->document;
    }

    /**
     * @internal
     */
    public function engine(): IndexedTreeEngine
    {
        return $this->engine;
    }

    public function saveHtml(Node|IndexedElement|IndexedDocumentFragment|null $node = null): string
    {
        $native = match (true) {
            $node instanceof IndexedElement => $node->element(),
            $node instanceof IndexedDocumentFragment => $node->fragment(),
            default => $node,
        };

        return $this->document->saveHtml($native);
    }
}
