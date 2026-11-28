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
final class IndexedDocumentFragment implements ParentNode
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

    public ?IndexedElement $firstElementChild {
        get {
            $el = $this->fragment->firstElementChild;

            return $el !== null ? $this->engine->wrapElement($el) : null;
        }
    }

    public ?IndexedElement $lastElementChild {
        get {
            $el = $this->fragment->lastElementChild;

            return $el !== null ? $this->engine->wrapElement($el) : null;
        }
    }

    public int $childElementCount {
        get => $this->fragment->childElementCount;
    }

    public NodeList $children {
        get => $this->engine->directElementChildren($this->fragment);
    }

    /**
     * Parses HTML markup in the context of `$contextTag` verbatim (no sanitization is applied).
     * Never pass untrusted `$contextTag` values (restrict to a fixed allowlist such as `div` or `tbody`).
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

    public function wrap(Element $element): IndexedElement
    {
        return $this->engine->assertOwnedAndWrap($element, 'Element');
    }

    public function querySelectorAll(string $selectors, Element|IndexedElement|null $scope = null): NodeList
    {
        return $this->engine->querySelectorAll($selectors, $scope);
    }

    public function querySelector(string $selectors, Element|IndexedElement|null $scope = null): ?IndexedElement
    {
        return $this->engine->querySelector($selectors, $scope);
    }

    public function append(Node|IndexedElement|IndexedDocumentFragment|string ...$nodes): void
    {
        $this->engine->append($this->fragment, ...$nodes);
    }

    public function prepend(Node|IndexedElement|IndexedDocumentFragment|string ...$nodes): void
    {
        $this->engine->prepend($this->fragment, ...$nodes);
    }

    public function replaceChildren(Node|IndexedElement|IndexedDocumentFragment|string ...$nodes): void
    {
        $this->engine->replaceChildren($this->fragment, ...$nodes);
    }

    public function appendChild(Node|IndexedElement|IndexedDocumentFragment $node): Node|IndexedElement
    {
        return $this->engine->appendChild($this->fragment, $node);
    }

    public function insertBefore(
        Node|IndexedElement|IndexedDocumentFragment $node,
        Node|IndexedElement|null $child = null,
    ): Node|IndexedElement {
        return $this->engine->insertBefore($this->fragment, $node, $child);
    }

    public function replaceChild(
        Node|IndexedElement|IndexedDocumentFragment $node,
        Node|IndexedElement $child,
    ): Node|IndexedElement {
        return $this->engine->replaceChild($this->fragment, $node, $child);
    }

    public function removeChild(Node|IndexedElement $child): Node|IndexedElement
    {
        return $this->engine->removeChild($this->fragment, $child);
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

    /**
     * @internal
     */
    public function engine(): IndexedTreeEngine
    {
        return $this->engine;
    }

    public function saveHtml(): string
    {
        return $this->document->saveHtml($this->fragment);
    }
}
