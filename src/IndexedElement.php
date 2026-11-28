<?php

declare(strict_types=1);

namespace Jimbo2150\CssIndexedDom;

use Dom\AdjacentPosition;
use Dom\Attr;
use Dom\Document;
use Dom\DocumentFragment;
use Dom\Element;
use Dom\HTMLDocument;
use Dom\NamedNodeMap;
use Dom\Node;
use Dom\NodeList as NativeNodeList;
use Error;
use InvalidArgumentException;
use Jimbo2150\CssIndexedDom\Internal\IndexedTreeEngine;

/**
 * Index-synchronized `ParentNode` & `Element` facade over PHP's native `Dom\Element`.
 *
 * Automatically executes `querySelector()` / `querySelectorAll()` via the active tree index
 * and keeps all class, attribute, property, and structural DOM mutations synchronized.
 *
 * Note on identity: wrapper identity (`===`) is guaranteed per-engine (`WeakMap`-backed).
 * After transferring an element between a fragment and document, use `$a->isSameNode($b)`
 * to compare underlying DOM node identity across wrappers.
 *
 * @mixin Element
 */
final class IndexedElement implements ParentNode
{
    /**
     * @internal
     */
    public function __construct(
        private readonly Element $element,
        private IndexedTreeEngine $engine,
    ) {}

    public string $className {
        get => $this->element->className;
        set {
            $this->activeEngine()->setClassName($this->element, $value);
        }
    }

    public string $id {
        get => $this->element->id;
        set {
            $this->activeEngine()->setId($this->element, $value);
        }
    }

    public IndexedTokenList $classList {
        get => new IndexedTokenList($this);
    }

    /**
     * Parses and replaces inner HTML markup verbatim (no sanitization is applied).
     */
    public string $innerHTML {
        get => $this->element->innerHTML;
        set {
            $this->activeEngine()->setInnerHtml($this->element, $value);
        }
    }

    /**
     * Parses and replaces outer HTML markup verbatim (no sanitization is applied).
     */
    public string $outerHTML {
        get => $this->activeEngine()->getOuterHtml($this->element);
        set {
            $this->activeEngine()->setOuterHtml($this->element, $value);
        }
    }

    public ?string $textContent {
        get => $this->element->textContent;
        set {
            $this->activeEngine()->setTextContent($this->element, $value);
        }
    }

    public string $substitutedNodeValue {
        get => $this->element->substitutedNodeValue;
        set {
            $this->activeEngine()->setSubstitutedNodeValue($this->element, $value);
        }
    }

    public ?string $nodeValue {
        get => $this->element->nodeValue;
    }

    public ?IndexedElement $parentElement {
        get {
            $parent = $this->element->parentElement;

            return $parent !== null ? $this->activeEngine()->wrapElement($parent) : null;
        }
    }

    public ?IndexedElement $firstElementChild {
        get {
            $child = $this->element->firstElementChild;

            return $child !== null ? $this->activeEngine()->wrapElement($child) : null;
        }
    }

    public ?IndexedElement $lastElementChild {
        get {
            $child = $this->element->lastElementChild;

            return $child !== null ? $this->activeEngine()->wrapElement($child) : null;
        }
    }

    public ?IndexedElement $previousElementSibling {
        get {
            $sibling = $this->element->previousElementSibling;

            return $sibling !== null ? $this->activeEngine()->wrapElement($sibling) : null;
        }
    }

    public ?IndexedElement $nextElementSibling {
        get {
            $sibling = $this->element->nextElementSibling;

            return $sibling !== null ? $this->activeEngine()->wrapElement($sibling) : null;
        }
    }

    public int $childElementCount {
        get => $this->element->childElementCount;
    }

    public NodeList $children {
        get => $this->activeEngine()->directElementChildren($this->element);
    }

    public string $tagName {
        get => $this->element->tagName;
    }

    public string $localName {
        get => $this->element->localName;
    }

    public ?string $namespaceURI {
        get => $this->element->namespaceURI;
    }

    public ?string $prefix {
        get => $this->element->prefix;
    }

    public string $nodeName {
        get => $this->element->nodeName;
    }

    public int $nodeType {
        get => $this->element->nodeType;
    }

    public bool $isConnected {
        get => $this->element->isConnected;
    }

    /** @var NamedNodeMap<Attr> */
    public NamedNodeMap $attributes {
        get => $this->element->attributes;
    }

    public string $baseURI {
        get => $this->element->baseURI;
    }

    public ?Document $ownerDocument {
        get => $this->element->ownerDocument;
    }

    public ?Node $parentNode {
        get => $this->element->parentNode;
    }

    public ?Node $firstChild {
        get => $this->element->firstChild;
    }

    public ?Node $lastChild {
        get => $this->element->lastChild;
    }

    public ?Node $previousSibling {
        get => $this->element->previousSibling;
    }

    public ?Node $nextSibling {
        get => $this->element->nextSibling;
    }

    /** @var NativeNodeList<Node> */
    public NativeNodeList $childNodes {
        get => $this->element->childNodes;
    }

    public function querySelector(string $selectors): ?IndexedElement
    {
        return $this->activeEngine()->querySelector($selectors, $this->element);
    }

    public function querySelectorAll(string $selectors): NodeList
    {
        return $this->activeEngine()->querySelectorAll($selectors, $this->element);
    }

    public function matches(string $selectors): bool
    {
        return $this->element->matches($selectors);
    }

    public function closest(string $selectors): ?self
    {
        $found = $this->element->closest($selectors);

        return $found !== null ? $this->activeEngine()->wrapElement($found) : null;
    }

    public function append(Node|self|IndexedDocumentFragment|string ...$nodes): void
    {
        $this->activeEngine()->append($this->element, ...$nodes);
    }

    public function prepend(Node|self|IndexedDocumentFragment|string ...$nodes): void
    {
        $this->activeEngine()->prepend($this->element, ...$nodes);
    }

    public function replaceChildren(Node|self|IndexedDocumentFragment|string ...$nodes): void
    {
        $this->activeEngine()->replaceChildren($this->element, ...$nodes);
    }

    public function remove(): void
    {
        $this->activeEngine()->remove($this->element);
    }

    public function before(Node|self|IndexedDocumentFragment|string ...$nodes): void
    {
        $this->activeEngine()->before($this->element, ...$nodes);
    }

    public function after(Node|self|IndexedDocumentFragment|string ...$nodes): void
    {
        $this->activeEngine()->after($this->element, ...$nodes);
    }

    public function replaceWith(Node|self|IndexedDocumentFragment|string ...$nodes): void
    {
        $this->activeEngine()->replaceWith($this->element, ...$nodes);
    }

    public function appendChild(Node|self|IndexedDocumentFragment $node): Node|self
    {
        return $this->activeEngine()->appendChild($this->element, $node);
    }

    public function insertBefore(Node|self|IndexedDocumentFragment $node, Node|self|null $child = null): Node|self
    {
        return $this->activeEngine()->insertBefore($this->element, $node, $child);
    }

    public function replaceChild(Node|self|IndexedDocumentFragment $node, Node|self $child): Node|self
    {
        return $this->activeEngine()->replaceChild($this->element, $node, $child);
    }

    public function removeChild(Node|self $child): Node|self
    {
        return $this->activeEngine()->removeChild($this->element, $child);
    }

    public function insertAdjacentElement(AdjacentPosition $where, Element|self $element): ?self
    {
        return $this->activeEngine()->insertAdjacentElement($this->element, $where, $element);
    }

    /**
     * Parses and inserts HTML markup verbatim (no sanitization is applied).
     */
    public function insertAdjacentHTML(AdjacentPosition $where, string $string): void
    {
        $this->activeEngine()->insertAdjacentHTML($this->element, $where, $string);
    }

    public function insertAdjacentText(AdjacentPosition $where, string $data): void
    {
        $this->element->insertAdjacentText($where, $data);
    }

    public function addClass(string ...$tokens): void
    {
        $this->activeEngine()->addClass($this->element, ...$tokens);
    }

    public function removeClass(string ...$tokens): void
    {
        $this->activeEngine()->removeClass($this->element, ...$tokens);
    }

    public function toggleClass(string $token, ?bool $force = null): bool
    {
        return $this->activeEngine()->toggleClass($this->element, $token, $force);
    }

    public function replaceClass(string $token, string $newToken): bool
    {
        return $this->activeEngine()->replaceClass($this->element, $token, $newToken);
    }

    public function setAttribute(string $qualifiedName, string $value): void
    {
        $this->activeEngine()->setAttribute($this->element, $qualifiedName, $value);
    }

    public function setAttributeNS(?string $namespace, string $qualifiedName, string $value): void
    {
        $this->activeEngine()->setAttributeNS($this->element, $namespace, $qualifiedName, $value);
    }

    public function removeAttribute(string $qualifiedName): void
    {
        $this->activeEngine()->removeAttribute($this->element, $qualifiedName);
    }

    public function removeAttributeNS(?string $namespace, string $localName): void
    {
        $this->activeEngine()->removeAttributeNS($this->element, $namespace, $localName);
    }

    public function toggleAttribute(string $qualifiedName, ?bool $force = null): bool
    {
        return $this->activeEngine()->toggleAttribute($this->element, $qualifiedName, $force);
    }

    public function setAttributeNode(Attr $attr): ?Attr
    {
        return $this->activeEngine()->setAttributeNode($this->element, $attr);
    }

    public function setAttributeNodeNS(Attr $attr): ?Attr
    {
        return $this->activeEngine()->setAttributeNodeNS($this->element, $attr);
    }

    public function removeAttributeNode(Attr $attr): Attr
    {
        return $this->activeEngine()->removeAttributeNode($this->element, $attr);
    }

    public function rename(?string $namespaceURI, string $qualifiedName): void
    {
        $this->activeEngine()->renameElement($this->element, $namespaceURI, $qualifiedName);
    }

    public function setIdAttribute(string $qualifiedName, bool $isId): void
    {
        $this->activeEngine()->setIdAttribute($this->element, $qualifiedName, $isId);
    }

    public function setIdAttributeNS(?string $namespace, string $qualifiedName, bool $isId): void
    {
        $this->activeEngine()->setIdAttributeNS($this->element, $namespace, $qualifiedName, $isId);
    }

    public function setIdAttributeNode(Attr $attr, bool $isId): void
    {
        $this->activeEngine()->setIdAttributeNode($this->element, $attr, $isId);
    }

    public function getAttribute(string $qualifiedName): ?string
    {
        return $this->element->getAttribute($qualifiedName);
    }

    public function getAttributeNS(?string $namespace, string $localName): ?string
    {
        return $this->element->getAttributeNS($namespace, $localName);
    }

    public function hasAttribute(string $qualifiedName): bool
    {
        return $this->element->hasAttribute($qualifiedName);
    }

    public function hasAttributeNS(?string $namespace, string $localName): bool
    {
        return $this->element->hasAttributeNS($namespace, $localName);
    }

    public function hasAttributes(): bool
    {
        return $this->element->hasAttributes();
    }

    /**
     * @return list<string>
     */
    public function getAttributeNames(): array
    {
        /** @var list<string> */
        return $this->element->getAttributeNames();
    }

    public function getAttributeNode(string $qualifiedName): ?Attr
    {
        return $this->element->getAttributeNode($qualifiedName);
    }

    public function getAttributeNodeNS(?string $namespace, string $localName): ?Attr
    {
        return $this->element->getAttributeNodeNS($namespace, $localName);
    }

    public function cloneNode(bool $deep = false): self
    {
        $clone = $this->element->cloneNode($deep);
        assert($clone instanceof Element);

        return $this->activeEngine()->wrapElement($clone);
    }

    public function contains(Node|self|IndexedDocumentFragment|IndexedHtmlDocument|null $other): bool
    {
        return $this->element->contains($this->unwrapComparable($other));
    }

    public function isSameNode(Node|self|IndexedDocumentFragment|IndexedHtmlDocument|null $otherNode): bool
    {
        return $this->element->isSameNode($this->unwrapComparable($otherNode));
    }

    public function isEqualNode(Node|self|IndexedDocumentFragment|IndexedHtmlDocument|null $otherNode): bool
    {
        return $this->element->isEqualNode($this->unwrapComparable($otherNode));
    }

    public function compareDocumentPosition(Node|self|IndexedDocumentFragment|IndexedHtmlDocument $other): int
    {
        $native = $this->unwrapComparable($other);
        assert($native !== null);

        return $this->element->compareDocumentPosition($native);
    }

    public function getNodePath(): string
    {
        return $this->element->getNodePath();
    }

    public function hasChildNodes(): bool
    {
        return $this->element->hasChildNodes();
    }

    public function normalize(): void
    {
        $this->element->normalize();
    }

    public function element(): Element
    {
        return $this->element;
    }

    public function __get(string $name): mixed
    {
        return $this->element->{$name};
    }

    public function __set(string $name, mixed $value): void
    {
        throw new Error(sprintf('Cannot write unknown or read-only property %s::$%s.', self::class, $name));
    }

    public function __isset(string $name): bool
    {
        return isset($this->element->{$name});
    }

    /**
     * @param list<mixed> $arguments
     */
    public function __call(string $name, array $arguments): mixed
    {
        foreach ($arguments as $idx => $arg) {
            if ($arg instanceof self) {
                $arguments[$idx] = $arg->element;
            } elseif ($arg instanceof IndexedDocumentFragment) {
                $arguments[$idx] = $arg->fragment();
            } elseif ($arg instanceof IndexedHtmlDocument) {
                $arguments[$idx] = $arg->document();
            }
        }

        return $this->element->{$name}(...$arguments);
    }

    private function activeEngine(): IndexedTreeEngine
    {
        if (
            $this->engine->root instanceof HTMLDocument
            && $this->element->ownerDocument === $this->engine->document
            && $this->element->isConnected
        ) {
            return $this->engine;
        }

        $root = $this->element->getRootNode();
        if ($root === $this->engine->root && $this->element->ownerDocument === $this->engine->document) {
            return $this->engine;
        }

        if ($root instanceof HTMLDocument || $root instanceof DocumentFragment) {
            $resolved = IndexedTreeEngine::forRoot($root);
            if ($resolved !== null) {
                return $this->engine = $resolved;
            }
        }

        $ownerDoc = $this->element->ownerDocument;
        if ($ownerDoc !== $this->engine->document) {
            if (!$ownerDoc instanceof HTMLDocument) {
                throw new InvalidArgumentException('Element is no longer owned by a Dom\\HTMLDocument.');
            }

            return $this->engine = IndexedTreeEngine::forRoot($ownerDoc)
                ?? new IndexedTreeEngine($ownerDoc, $ownerDoc, lazyIndex: true, registerRoot: false);
        }

        return $this->engine;
    }

    private function unwrapComparable(Node|self|IndexedDocumentFragment|IndexedHtmlDocument|null $node): ?Node
    {
        return match (true) {
            $node instanceof self => $node->element,
            $node instanceof IndexedDocumentFragment => $node->fragment(),
            $node instanceof IndexedHtmlDocument => $node->document(),
            default => $node,
        };
    }
}
