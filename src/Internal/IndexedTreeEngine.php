<?php

declare(strict_types=1);

namespace Jimbo2150\CssIndexedDom\Internal;

use Dom\AdjacentPosition;
use Dom\Attr;
use Dom\DocumentFragment;
use Dom\Element;
use Dom\HTMLDocument;
use Dom\Node;
use Dom\NodeList as NativeNodeList;
use DOMException;
use InvalidArgumentException;
use Jimbo2150\CssIndexedDom\IndexedDocumentFragment;
use Jimbo2150\CssIndexedDom\IndexedElement;
use Jimbo2150\CssIndexedDom\IndexStats;
use Jimbo2150\CssIndexedDom\NodeList;
use WeakMap;
use WeakReference;

use const Dom\INVALID_MODIFICATION_ERR;
use const Dom\NO_MODIFICATION_ALLOWED_ERR;

/**
 * Shared query, wrapper identity, planning, and O(subtree) incremental mutation engine
 * for `IndexedHtmlDocument`, `IndexedDocumentFragment`, and `IndexedElement`.
 *
 * @internal
 */
final class IndexedTreeEngine
{
    private const float TIER2_FALLBACK_RATIO = 0.02;
    private const int TIER2_FALLBACK_MAX_FLOOR = 4;
    private const int TIER2_FALLBACK_MAX_CEILING = 256;
    private const int TIER2_QUERY_SELECTOR_MATCH_BUDGET = 32;

    /** @var ?WeakMap<HTMLDocument|DocumentFragment, list<WeakReference<self>>> */
    private static ?WeakMap $enginesByRoot = null;

    private ?DomIndex $index = null;
    private readonly bool $quirksMode;
    private readonly Element $syntaxProbeElement;
    private readonly SelectorPlanner $planner;
    private int $rebuildCount = 0;
    private bool $hasCustomIdAttributes = false;

    /** @var WeakMap<Element, WeakReference<IndexedElement>> */
    private WeakMap $elementWrappers;

    public function __construct(
        public readonly HTMLDocument $document,
        public readonly HTMLDocument|DocumentFragment $root,
        bool $lazyIndex = false,
        ?SelectorPlanner $planner = null,
        private readonly ?int $stride = null,
        bool $registerRoot = true,
    ) {
        $probe = $this->document->createElement('div');
        $probe->className = 'A';
        $this->quirksMode = $probe->matches('.a');
        $probe->className = '';
        $this->syntaxProbeElement = $probe;
        $this->planner = $planner ?? SelectorPlanner::shared();
        $this->elementWrappers = new WeakMap();

        if ($registerRoot) {
            self::$enginesByRoot ??= new WeakMap();
            $live = [];
            if (isset(self::$enginesByRoot[$this->root])) {
                foreach (self::$enginesByRoot[$this->root] as $ref) {
                    if ($ref->get() !== null) {
                        $live[] = $ref;
                    }
                }
            }
            $live[] = WeakReference::create($this);
            self::$enginesByRoot[$this->root] = $live;
        }

        if (!$lazyIndex) {
            $this->rebuild();
        }
    }

    /**
     * @return list<self>
     */
    public static function allForRoot(HTMLDocument|DocumentFragment $root): array
    {
        if (self::$enginesByRoot === null || !isset(self::$enginesByRoot[$root])) {
            return [];
        }

        $engines = [];
        $liveRefs = [];
        $pruned = false;
        foreach (self::$enginesByRoot[$root] as $ref) {
            $engine = $ref->get();
            if ($engine !== null) {
                $engines[] = $engine;
                $liveRefs[] = $ref;
            } else {
                $pruned = true;
            }
        }

        if ($pruned) {
            if ($liveRefs === []) {
                unset(self::$enginesByRoot[$root]);
            } else {
                self::$enginesByRoot[$root] = $liveRefs;
            }
        }

        return $engines;
    }

    public static function forRoot(HTMLDocument|DocumentFragment $root): ?self
    {
        return self::allForRoot($root)[0] ?? null;
    }

    public function wrapElement(Element $element): IndexedElement
    {
        $existing = isset($this->elementWrappers[$element]) ? $this->elementWrappers[$element]->get() : null;
        if ($existing !== null) {
            return $existing;
        }

        $wrapper = new IndexedElement($element, $this);
        $this->elementWrappers[$element] = WeakReference::create($wrapper);

        return $wrapper;
    }

    public function assertOwnedAndWrap(Element $element, string $label = 'Element'): IndexedElement
    {
        $this->assertOwnedNode($element, $label);

        return $this->wrapElement($element);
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

    public function directElementChildren(HTMLDocument|DocumentFragment|Element $parent): NodeList
    {
        return NodeList::fromIndexedElements($this->collectDirectElementChildren($parent), $this);
    }

    public function querySelectorAll(string $selectors, Element|IndexedElement|null $scope = null): NodeList
    {
        $scopeEl = $this->unwrapOptionalElement($scope);
        if ($scopeEl !== null) {
            $this->assertOwnedNode($scopeEl, 'Scope element');
            if ($scopeEl->getRootNode() !== $this->root) {
                return NodeList::fromQueryResult($scopeEl->querySelectorAll($selectors), $this);
            }
        }

        $plan = $this->planner->plan($selectors);
        if ($plan->nativeFallback || ($plan->nativeSelector !== null && $this->index === null)) {
            return NodeList::fromQueryResult(($scopeEl ?? $this->root)->querySelectorAll($selectors), $this);
        }

        $index = $this->ensureIndex();

        $bounds = null;
        if ($scopeEl !== null) {
            $bounds = $index->scopeBounds($scopeEl);
            if ($bounds === null) {
                return NodeList::fromQueryResult($scopeEl->querySelectorAll($selectors), $this);
            }

            if ($scopeEl->firstElementChild === null) {
                if ($plan->nativeSelector !== null) {
                    return NodeList::fromQueryResult($scopeEl->querySelectorAll($selectors), $this);
                }

                $this->probeAllTier2Branches($plan->branches);

                return new NodeList();
            }
        }

        $nativeSelector = $plan->nativeSelector;
        $hasMultipleIndexedBranches = count($plan->branches) > 1;
        $isMultiBranch = $hasMultipleIndexedBranches || $nativeSelector !== null;
        $merged = [];
        $fallbackLimit = min(
            self::TIER2_FALLBACK_MAX_CEILING,
            max(
                self::TIER2_FALLBACK_MAX_FLOOR,
                (int) ($index->elementCount() * self::TIER2_FALLBACK_RATIO),
            ),
        );
        $totalTier2Candidates = 0;
        /** @var array<string, true> $probedSelectors */
        $probedSelectors = [];
        /** @var array<string, array<int, true>> $testedBySelector */
        $testedBySelector = [];

        foreach ($plan->branches as $branch) {
            if ($scopeEl === null && !$isMultiBranch && $branch->isPureSimple) {
                if ($branch->tag === null && count($branch->classes) === 1 && $branch->ids === []) {
                    return NodeList::fromIndexedElements($index->getClassValues($branch->classes[0]), $this);
                }
                if ($branch->tag !== null && $branch->classes === [] && $branch->ids === []) {
                    return NodeList::fromIndexedElements($index->getTagValues($branch->tag), $this);
                }
                if ($branch->tag === null && $branch->classes === [] && count($branch->ids) === 1) {
                    return NodeList::fromIndexedElements($index->getIdValues($branch->ids[0]), $this);
                }
            }

            $candidates = $this->resolveSubjectCandidates($index, $branch, $bounds);

            if ($branch->isPureSimple) {
                if (!$isMultiBranch) {
                    return NodeList::fromIndexedElements(array_values($candidates), $this);
                }
                $merged += $candidates;
                continue;
            }

            $candidateCount = count($candidates);
            $totalTier2Candidates += $candidateCount;
            if ($totalTier2Candidates > $fallbackLimit) {
                return NodeList::fromQueryResult(($scopeEl ?? $this->root)->querySelectorAll($selectors), $this);
            }

            if ($candidateCount === 0) {
                if (!isset($probedSelectors[$branch->matchSelector])) {
                    try {
                        $this->syntaxProbeElement->matches($branch->matchSelector);
                    } catch (DOMException $e) {
                        if ($nativeSelector !== null) {
                            return NodeList::fromQueryResult(($scopeEl ?? $this->root)->querySelectorAll($selectors), $this);
                        }
                        throw $e;
                    }
                    $probedSelectors[$branch->matchSelector] = true;
                }
                continue;
            }

            $matched = [];
            $calledMatches = false;
            foreach ($candidates as $order => $element) {
                if ($hasMultipleIndexedBranches) {
                    if (isset($testedBySelector[$branch->matchSelector][$order])) {
                        continue;
                    }
                    $testedBySelector[$branch->matchSelector][$order] = true;
                }
                $calledMatches = true;
                try {
                    $isMatch = $element->matches($branch->matchSelector);
                } catch (DOMException $e) {
                    if ($nativeSelector !== null) {
                        return NodeList::fromQueryResult(($scopeEl ?? $this->root)->querySelectorAll($selectors), $this);
                    }
                    throw $e;
                }
                $probedSelectors[$branch->matchSelector] = true;
                if ($isMatch) {
                    $matched[$order] = $element;
                }
            }

            if (!$calledMatches && !isset($probedSelectors[$branch->matchSelector])) {
                try {
                    $this->syntaxProbeElement->matches($branch->matchSelector);
                } catch (DOMException $e) {
                    if ($nativeSelector !== null) {
                        return NodeList::fromQueryResult(($scopeEl ?? $this->root)->querySelectorAll($selectors), $this);
                    }
                    throw $e;
                }
                $probedSelectors[$branch->matchSelector] = true;
            }

            if (!$isMultiBranch) {
                return NodeList::fromIndexedElements(array_values($matched), $this);
            }
            $merged += $matched;
        }

        if ($nativeSelector !== null) {
            $target = $scopeEl ?? $this->root;
            try {
                $nativeList = $target->querySelectorAll($nativeSelector);
            } catch (DOMException) {
                return NodeList::fromQueryResult($target->querySelectorAll($selectors), $this);
            }

            if ($merged === []) {
                return $nativeList->length === 0
                    ? new NodeList()
                    : NodeList::fromQueryResult($nativeList, $this);
            }

            if ($hasMultipleIndexedBranches) {
                ksort($merged, SORT_NUMERIC);
            }

            if ($nativeList->length === 0) {
                return NodeList::fromIndexedElements(array_values($merged), $this);
            }

            $combined = $this->mergeIndexedAndNative($merged, $nativeList, $index);
            if ($combined === null) {
                return NodeList::fromQueryResult($target->querySelectorAll($selectors), $this);
            }

            return NodeList::fromIndexedElements($combined, $this);
        }

        if ($merged === []) {
            return new NodeList();
        }

        ksort($merged, SORT_NUMERIC);

        return NodeList::fromIndexedElements(array_values($merged), $this);
    }

    public function getElementById(string $elementId): ?IndexedElement
    {
        if ($elementId === '') {
            return null;
        }

        if ($this->index === null || $this->hasCustomIdAttributes) {
            $native = $this->document->getElementById($elementId);

            return $native !== null ? $this->wrapElement($native) : null;
        }

        $bucket = $this->index->getIdBucket($elementId);
        if ($bucket === []) {
            return null;
        }

        if (!$this->quirksMode) {
            return $this->wrapElement($bucket[array_key_first($bucket)]);
        }

        foreach ($bucket as $element) {
            if ($element->id === $elementId) {
                return $this->wrapElement($element);
            }
        }

        return null;
    }

    public function querySelector(string $selectors, Element|IndexedElement|null $scope = null): ?IndexedElement
    {
        $scopeEl = $this->unwrapOptionalElement($scope);
        if ($scopeEl !== null) {
            $this->assertOwnedNode($scopeEl, 'Scope element');
            if ($scopeEl->getRootNode() !== $this->root) {
                $native = $scopeEl->querySelector($selectors);

                return $native !== null ? $this->wrapElement($native) : null;
            }
        }

        $plan = $this->planner->plan($selectors);

        if (
            $this->root instanceof HTMLDocument
            && $scopeEl === null
            && !$this->quirksMode
            && !$this->hasCustomIdAttributes
            && !$plan->nativeFallback
            && $plan->nativeSelector === null
            && count($plan->branches) === 1
        ) {
            $only = $plan->branches[0];
            if ($only->isPureSimple && $only->tag === null && $only->classes === [] && count($only->ids) === 1) {
                if ($this->index !== null) {
                    $bucket = $this->index->getIdBucket($only->ids[0]);

                    return $bucket === [] ? null : $this->wrapElement($bucket[array_key_first($bucket)]);
                }

                $native = $this->document->getElementById($only->ids[0]);

                return $native !== null ? $this->wrapElement($native) : null;
            }
        }

        if ($plan->nativeFallback || $plan->nativeSelector !== null) {
            $native = ($scopeEl ?? $this->root)->querySelector($selectors);

            return $native !== null ? $this->wrapElement($native) : null;
        }

        $index = $this->ensureIndex();

        $bounds = null;
        if ($scopeEl !== null) {
            $bounds = $index->scopeBounds($scopeEl);
            if ($bounds === null) {
                $native = $scopeEl->querySelector($selectors);

                return $native !== null ? $this->wrapElement($native) : null;
            }

            if ($scopeEl->firstElementChild === null) {
                $this->probeAllTier2Branches($plan->branches);

                return null;
            }
        }

        $bestOrder = null;
        $bestElement = null;
        $missCount = 0;
        /** @var array<string, true> $probedSelectors */
        $probedSelectors = [];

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
                    $native = ($scopeEl ?? $this->root)->querySelector($selectors);

                    return $native !== null ? $this->wrapElement($native) : null;
                }
            }

            if (!$calledMatches && !isset($probedSelectors[$branch->matchSelector])) {
                $this->syntaxProbeElement->matches($branch->matchSelector);
                $probedSelectors[$branch->matchSelector] = true;
            }
        }

        return $bestElement !== null ? $this->wrapElement($bestElement) : null;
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

    public function replaceClass(Element $element, string $token, string $newToken): bool
    {
        $this->assertOwnedNode($element, 'Target element');
        $oldClassName = $this->index !== null ? $element->className : '';
        $result = $element->classList->replace($token, $newToken);
        $this->syncElementClass($element, $oldClassName);

        return $result;
    }

    public function setClassName(Element $element, string $value): void
    {
        $this->assertOwnedNode($element, 'Target element');
        $oldClassName = $this->index !== null ? $element->className : '';
        $element->className = $value;
        $this->syncElementClass($element, $oldClassName);
    }

    public function setId(Element $element, string $value): void
    {
        $this->assertOwnedNode($element, 'Target element');
        $oldId = $this->index !== null ? $element->id : '';
        $element->id = $value;
        $this->syncElementId($element, $oldId);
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

    public function setAttributeNS(Element $element, ?string $namespace, string $qualifiedName, string $value): void
    {
        $this->assertOwnedNode($element, 'Target element');
        $track = $this->index !== null;
        $oldClass = $track ? $element->className : '';
        $oldId = $track ? $element->id : '';

        $element->setAttributeNS($namespace, $qualifiedName, $value);

        if ($track) {
            $this->syncElementClass($element, $oldClass);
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

    public function removeAttributeNS(Element $element, ?string $namespace, string $localName): void
    {
        $this->assertOwnedNode($element, 'Target element');
        $track = $this->index !== null;
        $oldClass = $track ? $element->className : '';
        $oldId = $track ? $element->id : '';

        $element->removeAttributeNS($namespace, $localName);

        if ($track) {
            $this->syncElementClass($element, $oldClass);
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

    public function setAttributeNode(Element $element, Attr $attr): ?Attr
    {
        $this->assertOwnedNode($element, 'Target element');
        $track = $this->index !== null;
        $oldClass = $track ? $element->className : '';
        $oldId = $track ? $element->id : '';

        $result = $element->setAttributeNode($attr);

        if ($track) {
            $this->syncElementClass($element, $oldClass);
            $this->syncElementId($element, $oldId);
        }

        return $result;
    }

    public function setAttributeNodeNS(Element $element, Attr $attr): ?Attr
    {
        $this->assertOwnedNode($element, 'Target element');
        $track = $this->index !== null;
        $oldClass = $track ? $element->className : '';
        $oldId = $track ? $element->id : '';

        $result = $element->setAttributeNodeNS($attr);

        if ($track) {
            $this->syncElementClass($element, $oldClass);
            $this->syncElementId($element, $oldId);
        }

        return $result;
    }

    public function removeAttributeNode(Element $element, Attr $attr): Attr
    {
        $this->assertOwnedNode($element, 'Target element');
        $track = $this->index !== null;
        $oldClass = $track ? $element->className : '';
        $oldId = $track ? $element->id : '';

        $result = $element->removeAttributeNode($attr);

        if ($track) {
            $this->syncElementClass($element, $oldClass);
            $this->syncElementId($element, $oldId);
        }

        return $result;
    }

    public function renameElement(Element $element, ?string $namespaceURI, string $qualifiedName): void
    {
        $this->assertOwnedNode($element, 'Target element');
        $track = $this->index !== null && $this->index->isIndexed($element);
        $oldNamespace = $track ? $element->namespaceURI : null;
        $oldLocalName = $track ? $element->localName : '';

        $element->rename($namespaceURI, $qualifiedName);

        if ($track) {
            $this->index->syncTag($element, $oldNamespace, $oldLocalName);
        }
    }

    public function setIdAttribute(Element $element, string $qualifiedName, bool $isId): void
    {
        $this->assertOwnedNode($element, 'Target element');
        $element->setIdAttribute($qualifiedName, $isId);
        $this->hasCustomIdAttributes = true;
    }

    public function setIdAttributeNS(Element $element, ?string $namespace, string $qualifiedName, bool $isId): void
    {
        $this->assertOwnedNode($element, 'Target element');
        $element->setIdAttributeNS($namespace, $qualifiedName, $isId);
        $this->hasCustomIdAttributes = true;
    }

    public function setIdAttributeNode(Element $element, Attr $attr, bool $isId): void
    {
        $this->assertOwnedNode($element, 'Target element');
        $element->setIdAttributeNode($attr, $isId);
        $this->hasCustomIdAttributes = true;
    }

    public function remove(Element $element): void
    {
        $this->assertOwnedNode($element, 'Target element');
        $element->remove();

        $this->removeSubtreeIfIndexed($element);
    }

    public function removeSubtreeIfIndexed(Element $element): void
    {
        if ($this->index !== null && $this->index->isIndexed($element)) {
            $this->index->removeSubtree($element);
        }
    }

    public function append(
        HTMLDocument|DocumentFragment|Element|IndexedElement|IndexedDocumentFragment $parent,
        Node|IndexedElement|IndexedDocumentFragment|string ...$nodes,
    ): void {
        $invalidatedFragments = [];
        $emptiedEngines = [];
        $parentNode = $this->unwrapParent($parent, $invalidatedFragments);
        $nativeNodes = $this->unwrapNodes($nodes, $invalidatedFragments);
        $moved = $this->collectMovedElements($nativeNodes);
        $crossMoved = $this->collectCrossTreeMoves($nativeNodes, $emptiedEngines);
        $excluded = $this->buildExcludedOidMap($moved, []);

        $anchorBefore = $this->lastElementOutside($parentNode, $excluded);

        $parentNode->append(...$nativeNodes);

        $this->finalizeStructuralMutation(
            $parentNode,
            $anchorBefore,
            null,
            [],
            $moved,
            $invalidatedFragments,
            $emptiedEngines,
            $crossMoved,
        );
    }

    public function prepend(
        HTMLDocument|DocumentFragment|Element|IndexedElement|IndexedDocumentFragment $parent,
        Node|IndexedElement|IndexedDocumentFragment|string ...$nodes,
    ): void {
        $invalidatedFragments = [];
        $emptiedEngines = [];
        $parentNode = $this->unwrapParent($parent, $invalidatedFragments);
        $nativeNodes = $this->unwrapNodes($nodes, $invalidatedFragments);
        $moved = $this->collectMovedElements($nativeNodes);
        $crossMoved = $this->collectCrossTreeMoves($nativeNodes, $emptiedEngines);
        $excluded = $this->buildExcludedOidMap($moved, []);

        $anchorAfter = $this->firstElementOutside($parentNode, $excluded);

        $parentNode->prepend(...$nativeNodes);

        $this->finalizeStructuralMutation(
            $parentNode,
            null,
            $anchorAfter,
            [],
            $moved,
            $invalidatedFragments,
            $emptiedEngines,
            $crossMoved,
        );
    }

    public function replaceChildren(
        HTMLDocument|DocumentFragment|Element|IndexedElement|IndexedDocumentFragment $parent,
        Node|IndexedElement|IndexedDocumentFragment|string ...$nodes,
    ): void {
        $invalidatedFragments = [];
        $emptiedEngines = [];
        $parentNode = $this->unwrapParent($parent, $invalidatedFragments);
        $nativeNodes = $this->unwrapNodes($nodes, $invalidatedFragments);
        $moved = $this->collectMovedElements($nativeNodes);
        $crossMoved = $this->collectCrossTreeMoves($nativeNodes, $emptiedEngines);
        $oldChildren = $this->collectDirectElementChildren($parentNode);

        $parentNode->replaceChildren(...$nativeNodes);

        $this->finalizeStructuralMutation(
            $parentNode,
            null,
            null,
            $oldChildren,
            $moved,
            $invalidatedFragments,
            $emptiedEngines,
            $crossMoved,
        );
    }

    public function appendChild(
        HTMLDocument|DocumentFragment|Element|IndexedElement|IndexedDocumentFragment $parent,
        Node|IndexedElement|IndexedDocumentFragment $node,
    ): Node|IndexedElement {
        $invalidatedFragments = [];
        $emptiedEngines = [];
        $parentNode = $this->unwrapParent($parent, $invalidatedFragments);
        $nativeNode = $this->unwrapSingleNode($node, $invalidatedFragments);
        $moved = $nativeNode instanceof Element && $this->index?->isIndexed($nativeNode) === true
            ? [$nativeNode]
            : [];
        $crossMoved = $this->collectCrossTreeMoves([$nativeNode], $emptiedEngines);
        $excluded = $this->buildExcludedOidMap($moved, []);

        $anchorBefore = $this->lastElementOutside($parentNode, $excluded);

        $result = $parentNode->appendChild($nativeNode);

        $this->finalizeStructuralMutation(
            $parentNode,
            $anchorBefore,
            null,
            [],
            $moved,
            $invalidatedFragments,
            $emptiedEngines,
            $crossMoved,
        );

        return $result instanceof Element ? $this->wrapElement($result) : $result;
    }

    public function insertBefore(
        HTMLDocument|DocumentFragment|Element|IndexedElement|IndexedDocumentFragment $parent,
        Node|IndexedElement|IndexedDocumentFragment $node,
        Node|IndexedElement|null $child = null,
    ): Node|IndexedElement {
        $invalidatedFragments = [];
        $emptiedEngines = [];
        $parentNode = $this->unwrapParent($parent, $invalidatedFragments);
        $nativeChild = $child instanceof IndexedElement ? $child->element() : $child;
        if ($nativeChild !== null) {
            $this->assertOwnedNode($nativeChild, 'Reference node');
        }

        $nativeNode = $this->unwrapSingleNode($node, $invalidatedFragments);
        $moved = $nativeNode instanceof Element && $this->index?->isIndexed($nativeNode) === true
            ? [$nativeNode]
            : [];
        $crossMoved = $this->collectCrossTreeMoves([$nativeNode], $emptiedEngines);
        $excluded = $this->buildExcludedOidMap($moved, []);

        $anchorBefore = null;
        $anchorAfter = null;
        if ($nativeChild === null) {
            $anchorBefore = $this->lastElementOutside($parentNode, $excluded);
        } elseif ($nativeChild->parentNode === $parentNode) {
            $anchorBefore = $this->previousElementOutside($nativeChild, $excluded);
            $anchorAfter = $nativeChild instanceof Element && !isset($excluded[spl_object_id($nativeChild)])
                ? $nativeChild
                : $this->nextElementOutside($nativeChild, $excluded);
        }

        $result = $parentNode->insertBefore($nativeNode, $nativeChild);

        $this->finalizeStructuralMutation(
            $parentNode,
            $anchorBefore,
            $anchorAfter,
            [],
            $moved,
            $invalidatedFragments,
            $emptiedEngines,
            $crossMoved,
        );

        return $result instanceof Element ? $this->wrapElement($result) : $result;
    }

    public function replaceChild(
        HTMLDocument|DocumentFragment|Element|IndexedElement|IndexedDocumentFragment $parent,
        Node|IndexedElement|IndexedDocumentFragment $node,
        Node|IndexedElement $child,
    ): Node|IndexedElement {
        $invalidatedFragments = [];
        $emptiedEngines = [];
        $parentNode = $this->unwrapParent($parent, $invalidatedFragments);
        $nativeChild = $child instanceof IndexedElement ? $child->element() : $child;
        $this->assertOwnedNode($nativeChild, 'Replaced child node');

        $nativeNode = $this->unwrapSingleNode($node, $invalidatedFragments);
        $moved = $nativeNode instanceof Element && $this->index?->isIndexed($nativeNode) === true
            ? [$nativeNode]
            : [];
        $crossMoved = $this->collectCrossTreeMoves([$nativeNode], $emptiedEngines);
        $oldRemoved = $nativeChild instanceof Element ? [$nativeChild] : [];
        $excluded = $this->buildExcludedOidMap($moved, $oldRemoved);

        $anchorBefore = null;
        $anchorAfter = null;
        if ($nativeChild->parentNode === $parentNode) {
            $anchorBefore = $this->previousElementOutside($nativeChild, $excluded);
            $anchorAfter = $this->nextElementOutside($nativeChild, $excluded);
        }

        $result = $parentNode->replaceChild($nativeNode, $nativeChild);

        $this->finalizeStructuralMutation(
            $parentNode,
            $anchorBefore,
            $anchorAfter,
            $oldRemoved,
            $moved,
            $invalidatedFragments,
            $emptiedEngines,
            $crossMoved,
        );

        return $result instanceof Element ? $this->wrapElement($result) : $result;
    }

    public function removeChild(
        HTMLDocument|DocumentFragment|Element|IndexedElement|IndexedDocumentFragment $parent,
        Node|IndexedElement $child,
    ): Node|IndexedElement {
        $invalidatedFragments = [];
        $parentNode = $this->unwrapParent($parent, $invalidatedFragments);
        $nativeChild = $child instanceof IndexedElement ? $child->element() : $child;
        $this->assertOwnedNode($nativeChild, 'Child node');

        $result = $parentNode->removeChild($nativeChild);

        foreach ($invalidatedFragments as $fragment) {
            $fragment->invalidate();
        }

        if ($result instanceof Element) {
            $this->removeSubtreeIfIndexed($result);

            return $this->wrapElement($result);
        }

        return $result;
    }

    public function before(Element $element, Node|IndexedElement|IndexedDocumentFragment|string ...$nodes): void
    {
        $this->assertOwnedNode($element, 'Target element');
        $emptiedFragments = [];
        $emptiedEngines = [];
        $nativeNodes = $this->unwrapNodes($nodes, $emptiedFragments);

        $parent = $element->parentNode;
        if ($parent === null) {
            return;
        }
        $parentNode = $this->assertParentNode($parent);

        $moved = $this->collectMovedElements($nativeNodes);
        $crossMoved = $this->collectCrossTreeMoves($nativeNodes, $emptiedEngines);
        $excluded = $this->buildExcludedOidMap($moved, []);

        $anchorBefore = $this->previousElementOutside($element, $excluded);
        $anchorAfter = !isset($excluded[spl_object_id($element)])
            ? $element
            : $this->nextElementOutside($element, $excluded);

        $element->before(...$nativeNodes);

        $this->finalizeStructuralMutation(
            $parentNode,
            $anchorBefore,
            $anchorAfter,
            [],
            $moved,
            $emptiedFragments,
            $emptiedEngines,
            $crossMoved,
        );
    }

    public function after(Element $element, Node|IndexedElement|IndexedDocumentFragment|string ...$nodes): void
    {
        $this->assertOwnedNode($element, 'Target element');
        $emptiedFragments = [];
        $emptiedEngines = [];
        $nativeNodes = $this->unwrapNodes($nodes, $emptiedFragments);

        $parent = $element->parentNode;
        if ($parent === null) {
            return;
        }
        $parentNode = $this->assertParentNode($parent);

        $moved = $this->collectMovedElements($nativeNodes);
        $crossMoved = $this->collectCrossTreeMoves($nativeNodes, $emptiedEngines);
        $excluded = $this->buildExcludedOidMap($moved, []);

        $anchorBefore = !isset($excluded[spl_object_id($element)])
            ? $element
            : $this->previousElementOutside($element, $excluded);
        $anchorAfter = $this->nextElementOutside($element, $excluded);

        $element->after(...$nativeNodes);

        $this->finalizeStructuralMutation(
            $parentNode,
            $anchorBefore,
            $anchorAfter,
            [],
            $moved,
            $emptiedFragments,
            $emptiedEngines,
            $crossMoved,
        );
    }

    public function replaceWith(Element $element, Node|IndexedElement|IndexedDocumentFragment|string ...$nodes): void
    {
        $this->assertOwnedNode($element, 'Target element');
        $emptiedFragments = [];
        $emptiedEngines = [];
        $nativeNodes = $this->unwrapNodes($nodes, $emptiedFragments);

        $parent = $element->parentNode;
        if ($parent === null) {
            return;
        }
        $parentNode = $this->assertParentNode($parent);

        $moved = $this->collectMovedElements($nativeNodes);
        $crossMoved = $this->collectCrossTreeMoves($nativeNodes, $emptiedEngines);
        $oldRemoved = [$element];
        $excluded = $this->buildExcludedOidMap($moved, $oldRemoved);

        $anchorBefore = $this->previousElementOutside($element, $excluded);
        $anchorAfter = $this->nextElementOutside($element, $excluded);

        $element->replaceWith(...$nativeNodes);

        $this->finalizeStructuralMutation(
            $parentNode,
            $anchorBefore,
            $anchorAfter,
            $oldRemoved,
            $moved,
            $emptiedFragments,
            $emptiedEngines,
            $crossMoved,
        );
    }

    public function insertAdjacentElement(
        Element $element,
        AdjacentPosition $where,
        Element|IndexedElement $inserted,
    ): ?IndexedElement {
        $this->assertOwnedNode($element, 'Target element');
        $nativeInserted = $inserted instanceof IndexedElement ? $inserted->element() : $inserted;
        $this->assertOwnedNode($nativeInserted, 'Inserted element');

        $isSiblingPosition = $where === AdjacentPosition::BeforeBegin || $where === AdjacentPosition::AfterEnd;
        if ($isSiblingPosition && $element->parentNode === null) {
            return null;
        }
        if ($isSiblingPosition && $nativeInserted === $element) {
            return $this->wrapElement($element);
        }

        $parentNode = $isSiblingPosition
            ? $this->assertParentNode($element->parentNode)
            : $element;

        $moved = $this->index?->isIndexed($nativeInserted) === true ? [$nativeInserted] : [];
        $emptiedEngines = [];
        $crossMoved = $this->collectCrossTreeMoves([$nativeInserted], $emptiedEngines);
        $excluded = $this->buildExcludedOidMap($moved, []);

        [$anchorBefore, $anchorAfter] = match ($where) {
            AdjacentPosition::BeforeBegin => [
                $this->previousElementOutside($element, $excluded),
                !isset($excluded[spl_object_id($element)])
                    ? $element
                    : $this->nextElementOutside($element, $excluded),
            ],
            AdjacentPosition::AfterEnd => [
                !isset($excluded[spl_object_id($element)])
                    ? $element
                    : $this->previousElementOutside($element, $excluded),
                $this->nextElementOutside($element, $excluded),
            ],
            AdjacentPosition::AfterBegin => [null, $this->firstElementOutside($element, $excluded)],
            AdjacentPosition::BeforeEnd => [$this->lastElementOutside($element, $excluded), null],
        };

        $result = $element->insertAdjacentElement($where, $nativeInserted);
        if ($result === null) {
            return null;
        }

        $this->finalizeStructuralMutation(
            $parentNode,
            $anchorBefore,
            $anchorAfter,
            [],
            $moved,
            [],
            $emptiedEngines,
            $crossMoved,
        );

        return $this->wrapElement($result);
    }

    public function insertAdjacentHTML(Element $element, AdjacentPosition $where, string $html): void
    {
        $this->assertOwnedNode($element, 'Target element');

        $isSiblingPosition = $where === AdjacentPosition::BeforeBegin || $where === AdjacentPosition::AfterEnd;
        if ($isSiblingPosition) {
            $rawParent = $element->parentNode;
            if (!$rawParent instanceof Element && !$rawParent instanceof DocumentFragment) {
                throw new DOMException('No Modification Allowed Error', NO_MODIFICATION_ALLOWED_ERR);
            }
            $parentNode = $rawParent;
            $contextNode = $rawParent;
        } else {
            $parentNode = $element;
            $contextNode = $element;
        }

        if ($html === '') {
            return;
        }

        [$anchorBefore, $anchorAfter] = match ($where) {
            AdjacentPosition::BeforeBegin => [$this->previousElementOutside($element, []), $element],
            AdjacentPosition::AfterEnd => [$element, $this->nextElementOutside($element, [])],
            AdjacentPosition::AfterBegin => [null, $this->firstElementOutside($element, [])],
            AdjacentPosition::BeforeEnd => [$this->lastElementOutside($element, []), null],
        };

        $fragment = $this->parseHtmlFragment($contextNode, $html);
        if ($fragment->firstChild === null) {
            return;
        }

        match ($where) {
            AdjacentPosition::BeforeBegin => $parentNode->insertBefore($fragment, $element),
            AdjacentPosition::AfterBegin => $element->insertBefore($fragment, $element->firstChild),
            AdjacentPosition::BeforeEnd => $element->appendChild($fragment),
            AdjacentPosition::AfterEnd => $parentNode->insertBefore($fragment, $element->nextSibling),
        };

        $this->finalizeStructuralMutation($parentNode, $anchorBefore, $anchorAfter, [], [], []);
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

    public function getOuterHtml(Element $element): string
    {
        $this->assertOwnedNode($element, 'Target element');

        return $this->document->saveHtml($element);
    }

    public function setOuterHtml(Element $element, string $html): void
    {
        $this->assertOwnedNode($element, 'Target element');
        $rawParent = $element->parentNode;
        if ($rawParent === null) {
            return;
        }
        if ($rawParent instanceof HTMLDocument) {
            throw new DOMException('Invalid Modification Error', INVALID_MODIFICATION_ERR);
        }
        if (!$rawParent instanceof DocumentFragment && !$rawParent instanceof Element) {
            throw new DOMException('No Modification Allowed Error', NO_MODIFICATION_ALLOWED_ERR);
        }

        $excluded = [spl_object_id($element) => true];
        $anchorBefore = $this->previousElementOutside($element, $excluded);
        $anchorAfter = $this->nextElementOutside($element, $excluded);

        $fragment = $html !== '' ? $this->parseHtmlFragment($rawParent, $html) : null;
        if ($fragment !== null && $fragment->firstChild !== null) {
            $rawParent->replaceChild($fragment, $element);
        } else {
            $rawParent->removeChild($element);
        }

        $this->finalizeStructuralMutation($rawParent, $anchorBefore, $anchorAfter, [$element], [], []);
    }

    public function setTextContent(Element $element, ?string $value): void
    {
        $this->assertOwnedNode($element, 'Target element');
        $oldChildren = $this->index !== null ? $this->collectDirectElementChildren($element) : [];

        $element->textContent = $value;

        if ($this->index === null) {
            return;
        }

        foreach ($oldChildren as $oldChild) {
            $this->index->removeSubtree($oldChild);
        }
    }

    public function setSubstitutedNodeValue(Element $element, string $value): void
    {
        $this->assertOwnedNode($element, 'Target element');
        $oldChildren = $this->index !== null ? $this->collectDirectElementChildren($element) : [];

        $element->substitutedNodeValue = $value;

        if ($this->index === null) {
            return;
        }

        foreach ($oldChildren as $oldChild) {
            $this->index->removeSubtree($oldChild);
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
        /** @var array<string, true> $probed */
        $probed = [];
        foreach ($branches as $branch) {
            if (!$branch->isPureSimple && !isset($probed[$branch->matchSelector])) {
                $this->syntaxProbeElement->matches($branch->matchSelector);
                $probed[$branch->matchSelector] = true;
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

    /**
     * Merges preorder-sorted indexed elements with a document-order native `Dom\NodeList` in O(|M| + |N|).
     *
     * @param array<int, Element> $sortedIndexed
     * @param NativeNodeList<Element> $nativeList
     * @return ?list<Element> Returns null if any native element lacks an index preorder entry.
     */
    private function mergeIndexedAndNative(array $sortedIndexed, NativeNodeList $nativeList, DomIndex $index): ?array
    {
        $idxOrders = array_keys($sortedIndexed);
        $idxElements = array_values($sortedIndexed);
        $idxCount = count($idxOrders);
        $idxPos = 0;
        $combined = [];

        foreach ($nativeList as $nativeElement) {
            $nativeOrder = $index->preorderOf($nativeElement);
            if ($nativeOrder === null) {
                return null;
            }

            while ($idxPos < $idxCount && $idxOrders[$idxPos] < $nativeOrder) {
                $combined[] = $idxElements[$idxPos++];
            }

            if ($idxPos < $idxCount && $idxOrders[$idxPos] === $nativeOrder) {
                $idxPos++;
            }

            $combined[] = $nativeElement;
        }

        while ($idxPos < $idxCount) {
            $combined[] = $idxElements[$idxPos++];
        }

        return $combined;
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
     * @param list<self> $emptiedEngines
     * @param list<array{0: self, 1: Element}> $crossEngineMoved
     */
    private function finalizeStructuralMutation(
        HTMLDocument|DocumentFragment|Element $parentNode,
        ?Element $anchorBefore,
        ?Element $anchorAfter,
        array $oldRemovedRoots,
        array $moved,
        array $emptiedFragments,
        array $emptiedEngines = [],
        array $crossEngineMoved = [],
    ): void {
        foreach ($emptiedFragments as $fragment) {
            $fragment->invalidate();
        }
        foreach ($emptiedEngines as $srcEngine) {
            $srcEngine->invalidate();
        }
        foreach ($crossEngineMoved as [$srcEngine, $movedElement]) {
            $srcEngine->removeSubtreeIfIndexed($movedElement);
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

    private function unwrapOptionalElement(Element|IndexedElement|null $element): ?Element
    {
        return $element instanceof IndexedElement ? $element->element() : $element;
    }

    private function assertOwnedNode(Node $node, string $label): void
    {
        if ($node !== $this->document && $node->ownerDocument !== $this->document) {
            throw new InvalidArgumentException(sprintf('%s does not belong to this document.', $label));
        }
    }

    private function assertParentNode(?Node $parent): HTMLDocument|DocumentFragment|Element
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
        HTMLDocument|DocumentFragment|Element|IndexedElement|IndexedDocumentFragment $parent,
        array &$invalidatedFragments,
    ): HTMLDocument|DocumentFragment|Element {
        if ($parent instanceof IndexedElement) {
            $el = $parent->element();
            $this->assertOwnedNode($el, 'Parent element');

            return $el;
        }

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
        Node|IndexedElement|IndexedDocumentFragment $node,
        array &$emptiedFragments,
    ): Node {
        if ($node instanceof IndexedDocumentFragment) {
            if ($node->document() !== $this->document) {
                throw new InvalidArgumentException('Fragment argument does not belong to this document.');
            }
            $emptiedFragments[] = $node;

            return $node->fragment();
        }

        $native = $node instanceof IndexedElement ? $node->element() : $node;
        $this->assertOwnedNode($native, 'Node argument');

        return $native;
    }

    /**
     * @param array<int|string, Node|IndexedElement|IndexedDocumentFragment|string> $nodes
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
     * @param list<Node|string> $nativeNodes
     * @param list<self> $emptiedEngines
     * @return list<array{0: self, 1: Element}>
     */
    private function collectCrossTreeMoves(array $nativeNodes, array &$emptiedEngines): array
    {
        $crossMoved = [];
        foreach ($nativeNodes as $node) {
            if ($node instanceof DocumentFragment) {
                foreach (self::allForRoot($node) as $srcEngine) {
                    if ($srcEngine !== $this) {
                        $emptiedEngines[] = $srcEngine;
                    }
                }
                continue;
            }

            if ($node instanceof Element) {
                $oldRoot = $node->getRootNode();
                if ($oldRoot !== $this->root && ($oldRoot instanceof HTMLDocument || $oldRoot instanceof DocumentFragment)) {
                    foreach (self::allForRoot($oldRoot) as $srcEngine) {
                        if ($srcEngine !== $this) {
                            $crossMoved[] = [$srcEngine, $node];
                        }
                    }
                }
            }
        }

        return $crossMoved;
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
     * Parses an HTML fragment in `$contextNode`'s element/namespace context via Lexbor on PHP 8.4+.
     */
    private function parseHtmlFragment(Element|DocumentFragment $contextNode, string $html): DocumentFragment
    {
        if (
            $contextNode instanceof Element
            && !($contextNode->namespaceURI === DomIndex::HTML_NAMESPACE
                && ($contextNode->localName === 'html' || $contextNode->localName === 'template'))
        ) {
            $cloned = $contextNode->cloneNode(false);
            $parseContext = $cloned instanceof Element ? $cloned : $this->document->createElement('body');
        } else {
            $parseContext = $this->document->createElement('body');
        }

        $parseContext->innerHTML = $html;

        $fragment = $this->document->createDocumentFragment();
        while ($parseContext->firstChild !== null) {
            $fragment->appendChild($parseContext->firstChild);
        }

        return $fragment;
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
