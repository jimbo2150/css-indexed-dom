<?php

declare(strict_types=1);

namespace Jimbo2150\CssIndexedDom;

use Dom\Node;

/**
 * Common ParentNode contract shared by `IndexedHtmlDocument`, `IndexedDocumentFragment`,
 * and `IndexedElement`, aligning with PHP's `Dom\ParentNode` with indexed CSS queries.
 */
interface ParentNode
{
    public ?IndexedElement $firstElementChild { get; }

    public ?IndexedElement $lastElementChild { get; }

    public int $childElementCount { get; }

    /**
     * Static snapshot of direct element children.
     */
    public NodeList $children { get; }

    public function querySelector(string $selectors): ?IndexedElement;

    public function querySelectorAll(string $selectors): NodeList;

    public function append(Node|IndexedElement|IndexedDocumentFragment|string ...$nodes): void;

    public function prepend(Node|IndexedElement|IndexedDocumentFragment|string ...$nodes): void;

    public function replaceChildren(Node|IndexedElement|IndexedDocumentFragment|string ...$nodes): void;
}
