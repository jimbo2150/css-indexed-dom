<?php

declare(strict_types=1);

namespace Jimbo2150\CssIndexedDom;

use Dom\DocumentFragment;
use Dom\Element;
use Dom\HTMLDocument;
use Dom\Node;
use InvalidArgumentException;
use Jimbo2150\CssIndexedDom\Internal\IndexedTreeEngine;

/**
 * Facade over a `Dom\DocumentFragment` providing fast indexed CSS selector queries
 * and O(subtree) incremental mutation sync for standalone HTML fragments.
 */
final class IndexedDocumentFragment
{
    private readonly HTMLDocument $document;
    private readonly IndexedTreeEngine $engine;

    private function __construct(
        private readonly DocumentFragment $fragment,
        bool $lazyIndex = false,
    ) {
        $owner = $this->fragment->ownerDocument;
        if (!$owner instanceof HTMLDocument) {
            throw new InvalidArgumentException('DocumentFragment must be owned by a Dom\\HTMLDocument.');
        }

        $this->document = $owner;
        $this->engine = new IndexedTreeEngine($this->document, $this->fragment, $lazyIndex);
    }

    /**
     * Parses HTML markup in the context of `$contextTag` verbatim (no sanitization is applied).
     */
    public static function createFromString(
        string $html,
        ?HTMLDocument $ownerDocument = null,
        string $contextTag = 'div',
        bool $lazyIndex = false,
    ): self {
        $owner = $ownerDocument ?? HTMLDocument::createEmpty();
        $fragment = $owner->createDocumentFragment();
        $context = $owner->createElement($contextTag);

        if ($html !== '') {
            $context->innerHTML = $html;
            while ($context->firstChild !== null) {
                $fragment->appendChild($context->firstChild);
            }
        }

        return new self($fragment, $lazyIndex);
    }

    public static function fromFragment(DocumentFragment $fragment, bool $lazyIndex = false): self
    {
        return new self($fragment, $lazyIndex);
    }

    public function querySelectorAll(string $selectors, ?Element $scope = null): NodeList
    {
        return $this->engine->querySelectorAll($selectors, $scope);
    }

    public function querySelector(string $selectors, ?Element $scope = null): ?Element
    {
        return $this->engine->querySelector($selectors, $scope);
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

    public function fragment(): DocumentFragment
    {
        return $this->fragment;
    }

    public function document(): HTMLDocument
    {
        return $this->document;
    }

    public function saveHtml(): string
    {
        return $this->document->saveHtml($this->fragment);
    }
}
