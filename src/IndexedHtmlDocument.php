<?php

declare(strict_types=1);

namespace Jimbo2150\CssIndexedDom;

use Dom\DocumentFragment;
use Dom\Element;
use Dom\HTMLDocument;
use Dom\Node;
use Jimbo2150\CssIndexedDom\Internal\IndexedTreeEngine;

/**
 * Facade over PHP's native `Dom\HTMLDocument` providing indexed CSS selector queries,
 * O(subtree) incremental mutation sync, and strict Selectors Level 4 parity.
 */
final class IndexedHtmlDocument
{
    private readonly IndexedTreeEngine $engine;

    private function __construct(
        private readonly HTMLDocument $document,
        bool $lazyIndex = false,
    ) {
        $this->engine = new IndexedTreeEngine($this->document, $this->document, $lazyIndex);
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
     * Note: PHP stream wrappers (`http://`, `php://`, etc.) are honored by `Dom\HTMLDocument::createFromFile()`.
     * Never pass untrusted user input directly as `$path`. HTML is parsed verbatim without sanitization.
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

    public function querySelectorAll(string $selectors, ?Element $scope = null): NodeList
    {
        return $this->engine->querySelectorAll($selectors, $scope);
    }

    public function querySelector(string $selectors, ?Element $scope = null): ?Element
    {
        return $this->engine->querySelector($selectors, $scope);
    }

    public function getElementById(string $elementId): ?Element
    {
        return $this->engine->getElementById($elementId);
    }

    public function addClass(Element $element, string ...$tokens): void
    {
        $this->engine->addClass($element, ...$tokens);
    }

    public function removeClass(Element $element, string ...$tokens): void
    {
        $this->engine->removeClass($element, ...$tokens);
    }

    public function toggleClass(Element $element, string $token, ?bool $force = null): bool
    {
        return $this->engine->toggleClass($element, $token, $force);
    }

    public function setAttribute(Element $element, string $qualifiedName, string $value): void
    {
        $this->engine->setAttribute($element, $qualifiedName, $value);
    }

    public function removeAttribute(Element $element, string $qualifiedName): void
    {
        $this->engine->removeAttribute($element, $qualifiedName);
    }

    public function toggleAttribute(Element $element, string $qualifiedName, ?bool $force = null): bool
    {
        return $this->engine->toggleAttribute($element, $qualifiedName, $force);
    }

    public function remove(Element $element): void
    {
        $this->engine->remove($element);
    }

    public function append(
        HTMLDocument|DocumentFragment|Element|IndexedDocumentFragment $parent,
        Node|IndexedDocumentFragment|string ...$nodes,
    ): void {
        $this->engine->append($parent, ...$nodes);
    }

    public function prepend(
        HTMLDocument|DocumentFragment|Element|IndexedDocumentFragment $parent,
        Node|IndexedDocumentFragment|string ...$nodes,
    ): void {
        $this->engine->prepend($parent, ...$nodes);
    }

    public function replaceChildren(
        HTMLDocument|DocumentFragment|Element|IndexedDocumentFragment $parent,
        Node|IndexedDocumentFragment|string ...$nodes,
    ): void {
        $this->engine->replaceChildren($parent, ...$nodes);
    }

    public function insertBefore(
        HTMLDocument|DocumentFragment|Element|IndexedDocumentFragment $parent,
        Node|IndexedDocumentFragment $node,
        ?Node $child = null,
    ): Node {
        return $this->engine->insertBefore($parent, $node, $child);
    }

    public function replaceChild(
        HTMLDocument|DocumentFragment|Element|IndexedDocumentFragment $parent,
        Node|IndexedDocumentFragment $node,
        Node $child,
    ): Node {
        return $this->engine->replaceChild($parent, $node, $child);
    }

    public function before(Element $element, Node|IndexedDocumentFragment|string ...$nodes): void
    {
        $this->engine->before($element, ...$nodes);
    }

    public function after(Element $element, Node|IndexedDocumentFragment|string ...$nodes): void
    {
        $this->engine->after($element, ...$nodes);
    }

    public function replaceWith(Element $element, Node|IndexedDocumentFragment|string ...$nodes): void
    {
        $this->engine->replaceWith($element, ...$nodes);
    }

    /**
     * Replaces the element's HTML markup verbatim (no sanitization is applied).
     */
    public function setInnerHtml(Element $element, string $html): void
    {
        $this->engine->setInnerHtml($element, $html);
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

    public function saveHtml(?Node $node = null): string
    {
        return $this->document->saveHtml($node);
    }
}
