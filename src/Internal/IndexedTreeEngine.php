<?php

declare(strict_types=1);

namespace Jimbo2150\CssIndexedDom\Internal;

use Dom\DocumentFragment;
use Dom\Element;
use Dom\HTMLDocument;
use Dom\Node;
use InvalidArgumentException;
use Jimbo2150\CssIndexedDom\IndexedDocumentFragment;
use Jimbo2150\CssIndexedDom\IndexStats;
use Jimbo2150\CssIndexedDom\NodeList;

/**
 * Shared query, planning, and O(subtree) incremental mutation engine for
 * `IndexedHtmlDocument` and `IndexedDocumentFragment`.
 *
 * @internal
 */
final class IndexedTreeEngine
{
    private const float TIER2_FALLBACK_RATIO = 0.02;
    private const int TIER2_FALLBACK_MAX_FLOOR = 4;
    private const int TIER2_QUERY_SELECTOR_MATCH_BUDGET = 32;

    private ?DomIndex $index = null;
    private readonly bool $quirksMode;
    private readonly Element $syntaxProbeElement;
    private readonly SelectorPlanner $planner;
    private int $rebuildCount = 0;

    public function __construct(
        public readonly HTMLDocument $document,
        public readonly HTMLDocument|DocumentFragment $root,
        bool $lazyIndex = false,
        ?SelectorPlanner $planner = null,
        private readonly ?int $stride = null,
    ) {
        $probe = $this->document->createElement('div');
        $probe->className = 'A';
        $this->quirksMode = $probe->matches('.a');
        $probe->className = '';
        $this->syntaxProbeElement = $probe;
        $this->planner = $planner ?? SelectorPlanner::shared();

        if (!$lazyIndex) {
            $this->rebuild();
        }
    }

    public function invalidate(): void
    {
        $this->index = null;
    }

    public function rebuild(): void
    {
        $index = new DomIndex($this->quirksMode, $this->stride);
        $index->build($this->root);
        $this->index = $index;
        $this->rebuildCount++;
    }

    public function isDirty(): bool
    {
        return $this->index === null;
    }

    public function indexStats(): IndexStats
    {
        if ($this->index === null) {
            return new IndexStats(
                elementCount: 0,
                classCount: 0,
                tagCount: 0,
                idCount: 0,
                dirty: true,
                quirksMode: $this->quirksMode,
                rebuildCount: $this->rebuildCount,
            );
        }

        return new IndexStats(
            elementCount: $this->index->elementCount(),
            classCount: $this->index->classCount(),
            tagCount: $this->index->tagCount(),
            idCount: $this->index->idCount(),
            dirty: false,
            quirksMode: $this->quirksMode,
            rebuildCount: $this->rebuildCount,
        );
    }

    public function querySelectorAll(string $selectors, ?Element $scope = null): NodeList
    {
        if ($scope !== null) {
            $this->assertOwnedNode($scope, 'Scope element');
            if ($scope->getRootNode() !== $this->root) {
                return NodeList::fromQueryResult($scope->querySelectorAll($selectors));
            }
        }

        $plan = $this->planner->plan($selectors);
        if ($plan->nativeFallback) {
            return NodeList::fromQueryResult(($scope ?? $this->root)->querySelectorAll($selectors));
        }

        $index = $this->ensureIndex();

        $bounds = null;
        if ($scope !== null) {
            $bounds = $index->scopeBounds($scope);
            if ($bounds === null) {
                return NodeList::fromQueryResult($scope->querySelectorAll($selectors));
            }

            if ($scope->firstElementChild === null) {
                $this->probeAllTier2Branches($plan->branches);

                return new NodeList();
            }
        }

        $isMultiBranch = count($plan->branches) > 1;
        $merged = [];
        $fallbackLimit = max(
            self::TIER2_FALLBACK_MAX_FLOOR,
            (int) ($index->elementCount() * self::TIER2_FALLBACK_RATIO),
        );
        $totalTier2Candidates = 0;

        foreach ($plan->branches as $branch) {
            if ($scope === null && !$isMultiBranch && $branch->isPureSimple) {
                if ($branch->tag === null && count($branch->classes) === 1 && $branch->ids === []) {
                    return $index->getClassNodeList($branch->classes[0]);
                }
                if ($branch->tag !== null && $branch->classes === [] && $branch->ids === []) {
                    return $index->getTagNodeList($branch->tag);
                }
                if ($branch->tag === null && $branch->classes === [] && count($branch->ids) === 1) {
                    return $index->getIdNodeList($branch->ids[0]);
                }
            }

            $candidates = $this->resolveSubjectCandidates($index, $branch, $bounds);

            if ($branch->isPureSimple) {
                if (!$isMultiBranch) {
                    return new NodeList(array_values($candidates));
                }
                $merged += $candidates;
                continue;
            }

            $candidateCount = count($candidates);
            $totalTier2Candidates += $candidateCount;
            if ($totalTier2Candidates > $fallbackLimit) {
                return NodeList::fromQueryResult(($scope ?? $this->root)->querySelectorAll($selectors));
            }

            if ($candidateCount === 0) {
                $this->syntaxProbeElement->matches($branch->matchSelector);
                continue;
            }

            $matched = [];
            foreach ($candidates as $order => $element) {
                if ($element->matches($branch->matchSelector)) {
                    $matched[$order] = $element;
                }
            }

            if (!$isMultiBranch) {
                return new NodeList(array_values($matched));
            }
            $merged += $matched;
        }

        if ($merged === []) {
            return new NodeList();
        }

        ksort($merged, SORT_NUMERIC);

        return new NodeList(array_values($merged));
    }

    public function getElementById(string $elementId): ?Element
    {
        if ($elementId === '') {
            return null;
        }

        if ($this->index === null) {
            return $this->document->getElementById($elementId);
        }

        $bucket = $this->index->getIdBucket($elementId);
        if ($bucket === []) {
            return null;
        }

        if (!$this->quirksMode) {
            return $bucket[array_key_first($bucket)];
        }

        foreach ($bucket as $element) {
            if ($element->id === $elementId) {
                return $element;
            }
        }

        return null;
    }

    public function querySelector(string $selectors, ?Element $scope = null): ?Element
    {
        if ($scope !== null) {
            $this->assertOwnedNode($scope, 'Scope element');
            if ($scope->getRootNode() !== $this->root) {
                return $scope->querySelector($selectors);
            }
        }

        $plan = $this->planner->plan($selectors);

        if (
            $this->root instanceof HTMLDocument
            && $scope === null
            && !$this->quirksMode
            && !$plan->nativeFallback
            && count($plan->branches) === 1
        ) {
            $only = $plan->branches[0];
            if ($only->isPureSimple && $only->tag === null && $only->classes === [] && count($only->ids) === 1) {
                if ($this->index !== null) {
                    $bucket = $this->index->getIdBucket($only->ids[0]);

                    return $bucket === [] ? null : $bucket[array_key_first($bucket)];
                }

                return $this->document->getElementById($only->ids[0]);
            }
        }

        if ($plan->nativeFallback) {
            return ($scope ?? $this->root)->querySelector($selectors);
        }

        $index = $this->ensureIndex();

        $bounds = null;
        if ($scope !== null) {
            $bounds = $index->scopeBounds($scope);
            if ($bounds === null) {
                return $scope->querySelector($selectors);
            }

            if ($scope->firstElementChild === null) {
                $this->probeAllTier2Branches($plan->branches);

                return null;
            }
        }

        $bestOrder = null;
        $bestElement = null;
        $missCount = 0;

        foreach ($plan->branches as $branch) {
            $candidates = $this->resolveSubjectCandidates($index, $branch, $bounds);

            if ($branch->isPureSimple) {
                foreach ($candidates as $order => $element) {
                    if ($bestOrder !== null && $order >= $bestOrder) {
                        break;
                    }
                    $bestOrder = $order;
                    $bestElement = $element;
                    break;
                }
                continue;
            }

            $calledMatches = false;
            foreach ($candidates as $order => $element) {
                if ($bestOrder !== null && $order >= $bestOrder) {
                    break;
                }
                $calledMatches = true;
                if ($element->matches($branch->matchSelector)) {
                    $bestOrder = $order;
                    $bestElement = $element;
                    break;
                }
                if (++$missCount >= self::TIER2_QUERY_SELECTOR_MATCH_BUDGET) {
                    return ($scope ?? $this->root)->querySelector($selectors);
                }
            }

            if (!$calledMatches) {
                $this->syntaxProbeElement->matches($branch->matchSelector);
            }
        }

        return $bestElement;
    }

    public function addClass(Element $element, string ...$tokens): void
    {
        $this->assertOwnedNode($element, 'Target element');
        $oldClassName = $this->index !== null ? $element->className : '';
        $element->classList->add(...$tokens);
        $this->syncElementClass($element, $oldClassName);
    }

    public function removeClass(Element $element, string ...$tokens): void
    {
        $this->assertOwnedNode($element, 'Target element');
        $oldClassName = $this->index !== null ? $element->className : '';
        $element->classList->remove(...$tokens);
        $this->syncElementClass($element, $oldClassName);
    }

    public function toggleClass(Element $element, string $token, ?bool $force = null): bool
    {
        $this->assertOwnedNode($element, 'Target element');
        $oldClassName = $this->index !== null ? $element->className : '';
        $result = $element->classList->toggle($token, $force);
        $this->syncElementClass($element, $oldClassName);

        return $result;
    }

    public function setAttribute(Element $element, string $qualifiedName, string $value): void
    {
        $this->assertOwnedNode($element, 'Target element');
        $attrLower = strtolower($qualifiedName);
        $trackClass = $this->index !== null && $attrLower === 'class';
        $trackId = $this->index !== null && $attrLower === 'id';

        $oldClass = $trackClass ? $element->className : '';
        $oldId = $trackId ? $element->id : '';

        $element->setAttribute($qualifiedName, $value);

        if ($trackClass) {
            $this->syncElementClass($element, $oldClass);
        } elseif ($trackId) {
            $this->syncElementId($element, $oldId);
        }
    }

    public function removeAttribute(Element $element, string $qualifiedName): void
    {
        $this->assertOwnedNode($element, 'Target element');
        $attrLower = strtolower($qualifiedName);
        $trackClass = $this->index !== null && $attrLower === 'class';
        $trackId = $this->index !== null && $attrLower === 'id';

        $oldClass = $trackClass ? $element->className : '';
        $oldId = $trackId ? $element->id : '';

        $element->removeAttribute($qualifiedName);

        if ($trackClass) {
            $this->syncElementClass($element, $oldClass);
        } elseif ($trackId) {
            $this->syncElementId($element, $oldId);
        }
    }

    public function toggleAttribute(Element $element, string $qualifiedName, ?bool $force = null): bool
    {
        $this->assertOwnedNode($element, 'Target element');
        $attrLower = strtolower($qualifiedName);
        $trackClass = $this->index !== null && $attrLower === 'class';
        $trackId = $this->index !== null && $attrLower === 'id';

        $oldClass = $trackClass ? $element->className : '';
        $oldId = $trackId ? $element->id : '';

        $result = $element->toggleAttribute($qualifiedName, $force);

        if ($trackClass) {
            $this->syncElementClass($element, $oldClass);
        } elseif ($trackId) {
            $this->syncElementId($element, $oldId);
        }

        return $result;
    }

    public function remove(Element $element): void
    {
        $this->assertOwnedNode($element, 'Target element');
        $element->remove();

        if ($this->index !== null && $this->index->isIndexed($element)) {
            $this->index->removeSubtree($element);
        }
    }

    public function append(
        HTMLDocument|DocumentFragment|Element|IndexedDocumentFragment $parent,
        Node|IndexedDocumentFragment|string ...$nodes,
    ): void {
        $invalidatedFragments = [];
        $parentNode = $this->unwrapParent($parent, $invalidatedFragments);
        $nativeNodes = $this->unwrapNodes($nodes, $invalidatedFragments);
        $moved = $this->collectMovedElements($nativeNodes);
        $excluded = $this->buildExcludedOidMap($moved, []);

        $anchorBefore = $this->lastElementOutside($parentNode, $excluded);

        $parentNode->append(...$nativeNodes);

        $this->finalizeStructuralMutation($parentNode, $anchorBefore, null, [], $moved, $invalidatedFragments);
    }

    public function prepend(
        HTMLDocument|DocumentFragment|Element|IndexedDocumentFragment $parent,
        Node|IndexedDocumentFragment|string ...$nodes,
    ): void {
        $invalidatedFragments = [];
        $parentNode = $this->unwrapParent($parent, $invalidatedFragments);
        $nativeNodes = $this->unwrapNodes($nodes, $invalidatedFragments);
        $moved = $this->collectMovedElements($nativeNodes);
        $excluded = $this->buildExcludedOidMap($moved, []);

        $anchorAfter = $this->firstElementOutside($parentNode, $excluded);

        $parentNode->prepend(...$nativeNodes);

        $this->finalizeStructuralMutation($parentNode, null, $anchorAfter, [], $moved, $invalidatedFragments);
    }

    public function replaceChildren(
        HTMLDocument|DocumentFragment|Element|IndexedDocumentFragment $parent,
        Node|IndexedDocumentFragment|string ...$nodes,
    ): void {
        $invalidatedFragments = [];
        $parentNode = $this->unwrapParent($parent, $invalidatedFragments);
        $nativeNodes = $this->unwrapNodes($nodes, $invalidatedFragments);
        $moved = $this->collectMovedElements($nativeNodes);
        $oldChildren = $this->collectDirectElementChildren($parentNode);

        $parentNode->replaceChildren(...$nativeNodes);

        $this->finalizeStructuralMutation($parentNode, null, null, $oldChildren, $moved, $invalidatedFragments);
    }

    public function insertBefore(
        HTMLDocument|DocumentFragment|Element|IndexedDocumentFragment $parent,
        Node|IndexedDocumentFragment $node,
        ?Node $child = null,
    ): Node {
        $invalidatedFragments = [];
        $parentNode = $this->unwrapParent($parent, $invalidatedFragments);
        if ($child !== null) {
            $this->assertOwnedNode($child, 'Reference node');
        }

        $nativeNode = $this->unwrapSingleNode($node, $invalidatedFragments);
        $moved = $nativeNode instanceof Element && $this->index?->isIndexed($nativeNode) === true
            ? [$nativeNode]
            : [];
        $excluded = $this->buildExcludedOidMap($moved, []);

        $anchorBefore = null;
        $anchorAfter = null;
        if ($child === null) {
            $anchorBefore = $this->lastElementOutside($parentNode, $excluded);
        } elseif ($child->parentNode === $parentNode) {
            $anchorBefore = $this->previousElementOutside($child, $excluded);
            $anchorAfter = $child instanceof Element && !isset($excluded[spl_object_id($child)])
                ? $child
                : $this->nextElementOutside($child, $excluded);
        }

        $result = $parentNode->insertBefore($nativeNode, $child);

        $this->finalizeStructuralMutation($parentNode, $anchorBefore, $anchorAfter, [], $moved, $invalidatedFragments);

        return $result;
    }

    public function replaceChild(
        HTMLDocument|DocumentFragment|Element|IndexedDocumentFragment $parent,
        Node|IndexedDocumentFragment $node,
        Node $child,
    ): Node {
        $invalidatedFragments = [];
        $parentNode = $this->unwrapParent($parent, $invalidatedFragments);
        $this->assertOwnedNode($child, 'Replaced child node');

        $nativeNode = $this->unwrapSingleNode($node, $invalidatedFragments);
        $moved = $nativeNode instanceof Element && $this->index?->isIndexed($nativeNode) === true
            ? [$nativeNode]
            : [];
        $oldRemoved = $child instanceof Element ? [$child] : [];
        $excluded = $this->buildExcludedOidMap($moved, $oldRemoved);

        $anchorBefore = null;
        $anchorAfter = null;
        if ($child->parentNode === $parentNode) {
            $anchorBefore = $this->previousElementOutside($child, $excluded);
            $anchorAfter = $this->nextElementOutside($child, $excluded);
        }

        $result = $parentNode->replaceChild($nativeNode, $child);

        $this->finalizeStructuralMutation($parentNode, $anchorBefore, $anchorAfter, $oldRemoved, $moved, $invalidatedFragments);

        return $result;
    }

    public function before(Element $element, Node|IndexedDocumentFragment|string ...$nodes): void
    {
        $this->assertOwnedNode($element, 'Target element');
        $emptiedFragments = [];
        $nativeNodes = $this->unwrapNodes($nodes, $emptiedFragments);

        $parent = $element->parentNode;
        if ($parent === null) {
            return;
        }
        $parentNode = $this->assertParentNode($parent);

        $moved = $this->collectMovedElements($nativeNodes);
        $excluded = $this->buildExcludedOidMap($moved, []);

        $anchorBefore = $this->previousElementOutside($element, $excluded);
        $anchorAfter = !isset($excluded[spl_object_id($element)])
            ? $element
            : $this->nextElementOutside($element, $excluded);

        $element->before(...$nativeNodes);

        $this->finalizeStructuralMutation($parentNode, $anchorBefore, $anchorAfter, [], $moved, $emptiedFragments);
    }

    public function after(Element $element, Node|IndexedDocumentFragment|string ...$nodes): void
    {
        $this->assertOwnedNode($element, 'Target element');
        $emptiedFragments = [];
        $nativeNodes = $this->unwrapNodes($nodes, $emptiedFragments);

        $parent = $element->parentNode;
        if ($parent === null) {
            return;
        }
        $parentNode = $this->assertParentNode($parent);

        $moved = $this->collectMovedElements($nativeNodes);
        $excluded = $this->buildExcludedOidMap($moved, []);

        $anchorBefore = !isset($excluded[spl_object_id($element)])
            ? $element
            : $this->previousElementOutside($element, $excluded);
        $anchorAfter = $this->nextElementOutside($element, $excluded);

        $element->after(...$nativeNodes);

        $this->finalizeStructuralMutation($parentNode, $anchorBefore, $anchorAfter, [], $moved, $emptiedFragments);
    }

    public function replaceWith(Element $element, Node|IndexedDocumentFragment|string ...$nodes): void
    {
        $this->assertOwnedNode($element, 'Target element');
        $emptiedFragments = [];
        $nativeNodes = $this->unwrapNodes($nodes, $emptiedFragments);

        $parent = $element->parentNode;
        if ($parent === null) {
            return;
        }
        $parentNode = $this->assertParentNode($parent);

        $moved = $this->collectMovedElements($nativeNodes);
        $oldRemoved = [$element];
        $excluded = $this->buildExcludedOidMap($moved, $oldRemoved);

        $anchorBefore = $this->previousElementOutside($element, $excluded);
        $anchorAfter = $this->nextElementOutside($element, $excluded);

        $element->replaceWith(...$nativeNodes);

        $this->finalizeStructuralMutation($parentNode, $anchorBefore, $anchorAfter, $oldRemoved, $moved, $emptiedFragments);
    }

    public function setInnerHtml(Element $element, string $html): void
    {
        $this->assertOwnedNode($element, 'Target element');
        $oldChildren = $this->index !== null ? $this->collectDirectElementChildren($element) : [];

        $element->innerHTML = $html;

        if ($this->index === null) {
            return;
        }

        foreach ($oldChildren as $oldChild) {
            $this->index->removeSubtree($oldChild);
        }

        if ($element->getRootNode() !== $this->root || !$this->index->isIndexed($element)) {
            return;
        }

        if (!$this->index->insertSubtreesBetween($element, null, null)) {
            $this->rebuild();
        }
    }

    private function ensureIndex(): DomIndex
    {
        if ($this->index === null) {
            $this->rebuild();
        }

        assert($this->index !== null);

        return $this->index;
    }

    /**
     * @param list<CompoundSubject> $branches
     */
    private function probeAllTier2Branches(array $branches): void
    {
        foreach ($branches as $branch) {
            if (!$branch->isPureSimple) {
                $this->syntaxProbeElement->matches($branch->matchSelector);
            }
        }
    }

    /**
     * @param ?array{0: int, 1: int} $bounds
     * @return array<int, Element>
     */
    private function resolveSubjectCandidates(DomIndex $index, CompoundSubject $branch, ?array $bounds): array
    {
        $buckets = [];
        if ($branch->tag !== null) {
            $buckets[] = $index->getTagBucket($branch->tag);
        }
        foreach ($branch->classes as $class) {
            $buckets[] = $index->getClassBucket($class);
        }
        foreach ($branch->ids as $id) {
            $buckets[] = $index->getIdBucket($id);
        }

        if ($buckets === []) {
            return [];
        }

        $candidates = $index->intersectBuckets($buckets);
        if ($bounds !== null && $candidates !== []) {
            $candidates = $index->filterToScope($candidates, $bounds[0], $bounds[1]);
        }

        return $candidates;
    }

    private function syncElementClass(Element $element, string $oldClassName): void
    {
        if ($this->index === null || !$this->index->isIndexed($element)) {
            return;
        }

        $newClassName = $element->className;
        if ($oldClassName === $newClassName) {
            return;
        }

        $this->index->syncClassTokens(
            $element,
            ClassTokenParser::parse($oldClassName),
            ClassTokenParser::parse($newClassName),
        );
    }

    private function syncElementId(Element $element, string $oldId): void
    {
        if ($this->index === null || !$this->index->isIndexed($element)) {
            return;
        }

        $this->index->syncId($element, $oldId, $element->id);
    }

    /**
     * @param list<Element> $oldRemovedRoots
     * @param list<Element> $moved
     * @param list<IndexedDocumentFragment> $emptiedFragments
     */
    private function finalizeStructuralMutation(
        HTMLDocument|DocumentFragment|Element $parentNode,
        ?Element $anchorBefore,
        ?Element $anchorAfter,
        array $oldRemovedRoots,
        array $moved,
        array $emptiedFragments,
    ): void {
        foreach ($emptiedFragments as $fragment) {
            $fragment->invalidate();
        }

        if ($this->index === null) {
            return;
        }

        foreach ($oldRemovedRoots as $oldRoot) {
            $this->index->removeSubtree($oldRoot);
        }
        foreach ($moved as $movedElement) {
            $this->index->removeSubtree($movedElement);
        }

        if ($parentNode->getRootNode() !== $this->root) {
            return;
        }

        if ($parentNode === $this->root && $this->root instanceof HTMLDocument) {
            $documentElement = $this->root->documentElement;
            if (
                $oldRemovedRoots === []
                && $moved === []
                && ($documentElement === null || $this->index->isIndexed($documentElement))
            ) {
                return;
            }

            $this->rebuild();

            return;
        }

        if (!$this->index->insertSubtreesBetween($parentNode, $anchorBefore, $anchorAfter)) {
            $this->rebuild();
        }
    }

    private function assertOwnedNode(Node $node, string $label): void
    {
        if ($node !== $this->document && $node->ownerDocument !== $this->document) {
            throw new InvalidArgumentException(sprintf('%s does not belong to this document.', $label));
        }
    }

    private function assertParentNode(Node $parent): HTMLDocument|DocumentFragment|Element
    {
        if ($parent instanceof HTMLDocument || $parent instanceof DocumentFragment || $parent instanceof Element) {
            return $parent;
        }

        throw new InvalidArgumentException('Parent node must be a document, fragment, or element.');
    }

    /**
     * @param list<IndexedDocumentFragment> $invalidatedFragments
     */
    private function unwrapParent(
        HTMLDocument|DocumentFragment|Element|IndexedDocumentFragment $parent,
        array &$invalidatedFragments,
    ): HTMLDocument|DocumentFragment|Element {
        if ($parent instanceof IndexedDocumentFragment) {
            if ($parent->document() !== $this->document) {
                throw new InvalidArgumentException('Parent fragment does not belong to this document.');
            }
            if ($parent->fragment() !== $this->root) {
                $invalidatedFragments[] = $parent;
            }

            return $parent->fragment();
        }

        if ($parent instanceof HTMLDocument) {
            if ($parent !== $this->document) {
                throw new InvalidArgumentException('Parent document does not match this document.');
            }

            return $parent;
        }

        if ($parent->ownerDocument !== $this->document) {
            throw new InvalidArgumentException('Parent node does not belong to this document.');
        }

        return $parent;
    }

    /**
     * @param list<IndexedDocumentFragment> $emptiedFragments
     */
    private function unwrapSingleNode(
        Node|IndexedDocumentFragment $node,
        array &$emptiedFragments,
    ): Node {
        if ($node instanceof IndexedDocumentFragment) {
            if ($node->document() !== $this->document) {
                throw new InvalidArgumentException('Fragment argument does not belong to this document.');
            }
            $emptiedFragments[] = $node;

            return $node->fragment();
        }

        $this->assertOwnedNode($node, 'Node argument');

        return $node;
    }

    /**
     * @param array<int|string, Node|IndexedDocumentFragment|string> $nodes
     * @param list<IndexedDocumentFragment> $emptiedFragments
     * @return list<Node|string>
     */
    private function unwrapNodes(array $nodes, array &$emptiedFragments): array
    {
        $unwrapped = [];
        foreach ($nodes as $node) {
            if (is_string($node)) {
                $unwrapped[] = $node;
                continue;
            }
            $unwrapped[] = $this->unwrapSingleNode($node, $emptiedFragments);
        }

        return $unwrapped;
    }

    /**
     * @param list<Node|string> $nativeNodes
     * @return list<Element>
     */
    private function collectMovedElements(array $nativeNodes): array
    {
        if ($this->index === null) {
            return [];
        }

        $moved = [];
        foreach ($nativeNodes as $node) {
            if ($node instanceof Element && $this->index->isIndexed($node)) {
                $moved[] = $node;
            }
        }

        return $moved;
    }

    /**
     * @param list<Element> $moved
     * @param list<Element> $oldRemoved
     * @return array<int, true>
     */
    private function buildExcludedOidMap(array $moved, array $oldRemoved): array
    {
        $excluded = [];
        foreach ($moved as $el) {
            $excluded[spl_object_id($el)] = true;
        }
        foreach ($oldRemoved as $el) {
            $excluded[spl_object_id($el)] = true;
        }

        return $excluded;
    }

    /**
     * @return list<Element>
     */
    private function collectDirectElementChildren(HTMLDocument|DocumentFragment|Element $parent): array
    {
        $children = [];
        $child = $parent->firstElementChild;
        while ($child !== null) {
            $children[] = $child;
            $child = $child->nextElementSibling;
        }

        return $children;
    }

    /**
     * @param array<int, true> $excludedOids
     */
    private function firstElementOutside(HTMLDocument|DocumentFragment|Element $parent, array $excludedOids): ?Element
    {
        $cur = $parent->firstChild;
        while ($cur !== null) {
            if ($cur instanceof Element && !isset($excludedOids[spl_object_id($cur)])) {
                return $cur;
            }
            $cur = $cur->nextSibling;
        }

        return null;
    }

    /**
     * @param array<int, true> $excludedOids
     */
    private function lastElementOutside(HTMLDocument|DocumentFragment|Element $parent, array $excludedOids): ?Element
    {
        $cur = $parent->lastChild;
        while ($cur !== null) {
            if ($cur instanceof Element && !isset($excludedOids[spl_object_id($cur)])) {
                return $cur;
            }
            $cur = $cur->previousSibling;
        }

        return null;
    }

    /**
     * @param array<int, true> $excludedOids
     */
    private function previousElementOutside(Node $reference, array $excludedOids): ?Element
    {
        $cur = $reference->previousSibling;
        while ($cur !== null) {
            if ($cur instanceof Element && !isset($excludedOids[spl_object_id($cur)])) {
                return $cur;
            }
            $cur = $cur->previousSibling;
        }

        return null;
    }

    /**
     * @param array<int, true> $excludedOids
     */
    private function nextElementOutside(Node $reference, array $excludedOids): ?Element
    {
        $cur = $reference->nextSibling;
        while ($cur !== null) {
            if ($cur instanceof Element && !isset($excludedOids[spl_object_id($cur)])) {
                return $cur;
            }
            $cur = $cur->nextSibling;
        }

        return null;
    }
}
