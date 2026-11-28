<?php

declare(strict_types=1);

namespace Jimbo2150\CssIndexedDom\Internal;

use Dom\DocumentFragment;
use Dom\Element;
use Dom\HTMLDocument;

/**
 * Gap-spaced Euler-tour index over a Dom\HTMLDocument or Dom\DocumentFragment.
 *
 * Assigns sparse strictly increasing `(enter, exit)` timestamps so both scoped descendant
 * checks and O(subtree) incremental insertions/removals preserve strict document order.
 *
 * @internal
 */
final class DomIndex
{
    private const string HTML_NAMESPACE = 'http://www.w3.org/1999/xhtml';
    private const string ALL_ASCII_WHITESPACE = " \t\n\f\r";
    private const int APPEND_STEP_CAP = 65_537;
    private const int MAX_LIST_CACHE_ENTRIES = 128;

    private readonly int $stride;
    private int $rootStart = 0;
    private int $rootEnd = 0;
    private int $elementCount = 0;

    /** @var array<int, int> */
    private array $preorder = [];

    /** @var array<int, int> */
    private array $subtreeEnd = [];

    /** @var array<string, array<int, Element>> */
    private array $byClass = [];

    /** @var array<string, true> */
    private array $unsortedClassBuckets = [];

    /** @var array<string, array<int, Element>> */
    private array $htmlByTag = [];

    /** @var array<string, true> */
    private array $unsortedHtmlTagBuckets = [];

    /** @var array<string, array<int, Element>> */
    private array $foreignByTag = [];

    /** @var array<string, true> */
    private array $unsortedForeignTagBuckets = [];

    /** @var array<string, array<int, Element>> */
    private array $byId = [];

    /** @var array<string, true> */
    private array $unsortedIdBuckets = [];

    /** @var array<string, list<Element>> */
    private array $singleBucketValuesCache = [];

    /** @var array<string, array<int, Element>> */
    private array $mergedTagCache = [];

    public function __construct(
        public readonly bool $quirksMode,
        ?int $stride = null,
    ) {
        // Odd prime stride prevents PHP zend_hash power-of-2 bucket collisions.
        $this->stride = $stride ?? (PHP_INT_SIZE >= 8 ? 1_000_000_007 : 257);
    }

    public function build(HTMLDocument|DocumentFragment $root): void
    {
        $this->preorder = [];
        $this->subtreeEnd = [];
        $this->byClass = [];
        $this->unsortedClassBuckets = [];
        $this->htmlByTag = [];
        $this->unsortedHtmlTagBuckets = [];
        $this->foreignByTag = [];
        $this->unsortedForeignTagBuckets = [];
        $this->byId = [];
        $this->unsortedIdBuckets = [];
        $this->singleBucketValuesCache = [];
        $this->mergedTagCache = [];
        $this->elementCount = 0;

        $step = 0;
        $this->rootStart = 0;
        $stride = $this->stride;
        $quirks = $this->quirksMode;
        $current = $root->firstElementChild;

        while ($current !== null) {
            $enter = ++$step * $stride;
            $oid = spl_object_id($current);
            $this->preorder[$oid] = $enter;
            $this->elementCount++;

            $localName = $current->localName;
            if ($current->namespaceURI === self::HTML_NAMESPACE) {
                $this->htmlByTag[strtolower($localName)][$enter] = $current;
            } else {
                $this->foreignByTag[$localName][$enter] = $current;
            }

            if ($current->hasAttributes()) {
                $id = $current->id;
                if ($id !== '') {
                    $idKey = $quirks ? strtolower($id) : $id;
                    $this->byId[$idKey][$enter] = $current;
                }

                $className = $current->className;
                if ($className !== '') {
                    if (strpbrk($className, self::ALL_ASCII_WHITESPACE) === false) {
                        $classKey = $quirks ? strtolower($className) : $className;
                        $this->byClass[$classKey][$enter] = $current;
                    } else {
                        $len = strlen($className);
                        $pos = strspn($className, self::ALL_ASCII_WHITESPACE);
                        while ($pos < $len) {
                            $tokLen = strcspn($className, self::ALL_ASCII_WHITESPACE, $pos);
                            $token = substr($className, $pos, $tokLen);
                            $classKey = $quirks ? strtolower($token) : $token;
                            $this->byClass[$classKey][$enter] = $current;
                            $pos += $tokLen;
                            if ($pos >= $len) {
                                break;
                            }
                            $pos += strspn($className, self::ALL_ASCII_WHITESPACE, $pos);
                        }
                    }
                }
            }

            $child = $current->firstElementChild;
            if ($child !== null) {
                $current = $child;
                continue;
            }

            $this->subtreeEnd[$oid] = ++$step * $stride;

            while (true) {
                $next = $current->nextElementSibling;
                if ($next !== null) {
                    $current = $next;
                    break;
                }

                $parent = $current->parentElement;
                if ($parent === null) {
                    $current = null;
                    break;
                }

                $this->subtreeEnd[spl_object_id($parent)] = ++$step * $stride;
                $current = $parent;
            }
        }

        $this->rootEnd = ++$step * $stride;
    }

    public function elementCount(): int
    {
        return $this->elementCount;
    }

    public function classCount(): int
    {
        return count($this->byClass);
    }

    public function tagCount(): int
    {
        return count($this->htmlByTag) + count($this->foreignByTag);
    }

    public function idCount(): int
    {
        return count($this->byId);
    }

    public function singleBucketCacheSize(): int
    {
        return count($this->singleBucketValuesCache);
    }

    public function isIndexed(Element $element): bool
    {
        return isset($this->preorder[spl_object_id($element)]);
    }

    public function preorderOf(Element $element): ?int
    {
        return $this->preorder[spl_object_id($element)] ?? null;
    }

    /**
     * @return ?array{0: int, 1: int}
     */
    public function scopeBounds(Element $scope): ?array
    {
        $oid = spl_object_id($scope);
        $start = $this->preorder[$oid] ?? null;
        $end = $this->subtreeEnd[$oid] ?? null;
        if ($start === null || $end === null) {
            return null;
        }

        return [$start, $end];
    }

    /**
     * @return array<int, Element>
     */
    public function getClassBucket(string $class): array
    {
        $key = $this->quirksMode ? strtolower($class) : $class;
        if (!isset($this->byClass[$key])) {
            return [];
        }

        if (isset($this->unsortedClassBuckets[$key])) {
            ksort($this->byClass[$key], SORT_NUMERIC);
            unset($this->unsortedClassBuckets[$key]);
        }

        return $this->byClass[$key];
    }

    /**
     * @return array<int, Element>
     */
    public function getIdBucket(string $id): array
    {
        $key = $this->quirksMode ? strtolower($id) : $id;
        if (!isset($this->byId[$key])) {
            return [];
        }

        if (isset($this->unsortedIdBuckets[$key])) {
            ksort($this->byId[$key], SORT_NUMERIC);
            unset($this->unsortedIdBuckets[$key]);
        }

        return $this->byId[$key];
    }

    /**
     * @return array<int, Element>
     */
    public function getTagBucket(string $tag): array
    {
        $lower = strtolower($tag);
        $hasHtml = isset($this->htmlByTag[$lower]);
        $hasForeign = isset($this->foreignByTag[$tag]);

        if (!$hasHtml && !$hasForeign) {
            return [];
        }

        if ($hasHtml && isset($this->unsortedHtmlTagBuckets[$lower])) {
            ksort($this->htmlByTag[$lower], SORT_NUMERIC);
            unset($this->unsortedHtmlTagBuckets[$lower]);
        }

        if ($hasForeign && isset($this->unsortedForeignTagBuckets[$tag])) {
            ksort($this->foreignByTag[$tag], SORT_NUMERIC);
            unset($this->unsortedForeignTagBuckets[$tag]);
        }

        if ($hasHtml && !$hasForeign) {
            return $this->htmlByTag[$lower];
        }

        if (!$hasHtml) {
            return $this->foreignByTag[$tag];
        }

        if (isset($this->mergedTagCache[$tag])) {
            return $this->mergedTagCache[$tag];
        }

        $merged = $this->htmlByTag[$lower] + $this->foreignByTag[$tag];
        ksort($merged, SORT_NUMERIC);

        return $this->mergedTagCache[$tag] = $merged;
    }

    /**
     * @return list<Element>
     */
    public function getClassValues(string $class): array
    {
        $key = 'c:' . ($this->quirksMode ? strtolower($class) : $class);
        if (isset($this->singleBucketValuesCache[$key])) {
            return $this->singleBucketValuesCache[$key];
        }

        $bucket = $this->getClassBucket($class);

        return $this->cacheSingleBucketValues($key, $bucket === [] ? [] : array_values($bucket));
    }

    /**
     * @return list<Element>
     */
    public function getTagValues(string $tag): array
    {
        $lower = strtolower($tag);
        $key = isset($this->foreignByTag[$tag]) ? 'tf:' . $tag : 'th:' . $lower;
        if (isset($this->singleBucketValuesCache[$key])) {
            return $this->singleBucketValuesCache[$key];
        }

        $bucket = $this->getTagBucket($tag);

        return $this->cacheSingleBucketValues($key, $bucket === [] ? [] : array_values($bucket));
    }

    /**
     * @return list<Element>
     */
    public function getIdValues(string $id): array
    {
        $key = 'i:' . ($this->quirksMode ? strtolower($id) : $id);
        if (isset($this->singleBucketValuesCache[$key])) {
            return $this->singleBucketValuesCache[$key];
        }

        $bucket = $this->getIdBucket($id);

        return $this->cacheSingleBucketValues($key, $bucket === [] ? [] : array_values($bucket));
    }

    /**
     * Intersects preorder-keyed element buckets in O(min bucket size) preserving document order.
     *
     * @param non-empty-list<array<int, Element>> $buckets
     * @return array<int, Element>
     */
    public function intersectBuckets(array $buckets): array
    {
        if (count($buckets) === 1) {
            return $buckets[0];
        }

        foreach ($buckets as $bucket) {
            if ($bucket === []) {
                return [];
            }
        }

        usort($buckets, static fn(array $a, array $b): int => count($a) <=> count($b));
        $smallest = array_shift($buckets);

        return array_intersect_key($smallest, ...$buckets);
    }

    /**
     * @param array<int, Element> $bucket
     * @return array<int, Element>
     */
    public function filterToScope(array $bucket, int $scopeStart, int $scopeEnd): array
    {
        if ($bucket === []) {
            return [];
        }

        $filtered = [];
        foreach ($bucket as $order => $element) {
            if ($order > $scopeStart && $order < $scopeEnd) {
                $filtered[$order] = $element;
            }
        }

        return $filtered;
    }

    /**
     * @param list<string> $oldTokens
     * @param list<string> $newTokens
     */
    public function syncClassTokens(Element $element, array $oldTokens, array $newTokens): void
    {
        $order = $this->preorder[spl_object_id($element)] ?? null;
        if ($order === null) {
            return;
        }

        /** @var array<array-key, string> $oldKeys */
        $oldKeys = [];
        foreach ($oldTokens as $token) {
            $key = $this->quirksMode ? strtolower($token) : $token;
            $oldKeys[$key] = $key;
        }

        /** @var array<array-key, string> $newKeys */
        $newKeys = [];
        foreach ($newTokens as $token) {
            $key = $this->quirksMode ? strtolower($token) : $token;
            $newKeys[$key] = $key;
        }

        foreach (array_diff_key($oldKeys, $newKeys) as $removedKey) {
            unset($this->byClass[$removedKey][$order], $this->singleBucketValuesCache['c:' . $removedKey]);
            if (($this->byClass[$removedKey] ?? []) === []) {
                unset($this->byClass[$removedKey], $this->unsortedClassBuckets[$removedKey]);
            }
        }

        foreach (array_diff_key($newKeys, $oldKeys) as $addedKey) {
            unset($this->singleBucketValuesCache['c:' . $addedKey]);
            $this->insertIntoBucket($this->byClass, $this->unsortedClassBuckets, $addedKey, $order, $element);
        }
    }

    public function syncId(Element $element, string $oldId, string $newId): void
    {
        $order = $this->preorder[spl_object_id($element)] ?? null;
        if ($order === null) {
            return;
        }

        $oldKey = $oldId !== '' ? ($this->quirksMode ? strtolower($oldId) : $oldId) : '';
        $newKey = $newId !== '' ? ($this->quirksMode ? strtolower($newId) : $newId) : '';

        if ($oldKey === $newKey) {
            return;
        }

        if ($oldKey !== '') {
            unset($this->byId[$oldKey][$order], $this->singleBucketValuesCache['i:' . $oldKey]);
            if (($this->byId[$oldKey] ?? []) === []) {
                unset($this->byId[$oldKey], $this->unsortedIdBuckets[$oldKey]);
            }
        }

        if ($newKey !== '') {
            unset($this->singleBucketValuesCache['i:' . $newKey]);
            $this->insertIntoBucket($this->byId, $this->unsortedIdBuckets, $newKey, $order, $element);
        }
    }

    public function syncTag(Element $element, ?string $oldNamespace, string $oldLocalName): void
    {
        $order = $this->preorder[spl_object_id($element)] ?? null;
        if ($order === null) {
            return;
        }

        $newNamespace = $element->namespaceURI;
        $newLocalName = $element->localName;
        if (
            $oldNamespace === $newNamespace
            && ($oldNamespace === self::HTML_NAMESPACE
                ? strtolower($oldLocalName) === strtolower($newLocalName)
                : $oldLocalName === $newLocalName)
        ) {
            return;
        }

        if ($oldNamespace === self::HTML_NAMESPACE) {
            $oldKey = strtolower($oldLocalName);
            unset($this->htmlByTag[$oldKey][$order]);
            if (($this->htmlByTag[$oldKey] ?? []) === []) {
                unset($this->htmlByTag[$oldKey], $this->unsortedHtmlTagBuckets[$oldKey]);
            }
        } else {
            unset($this->foreignByTag[$oldLocalName][$order]);
            if (($this->foreignByTag[$oldLocalName] ?? []) === []) {
                unset($this->foreignByTag[$oldLocalName], $this->unsortedForeignTagBuckets[$oldLocalName]);
            }
        }

        if ($newNamespace === self::HTML_NAMESPACE) {
            $this->insertIntoBucket(
                $this->htmlByTag,
                $this->unsortedHtmlTagBuckets,
                strtolower($newLocalName),
                $order,
                $element,
            );
        } else {
            $this->insertIntoBucket(
                $this->foreignByTag,
                $this->unsortedForeignTagBuckets,
                $newLocalName,
                $order,
                $element,
            );
        }

        $this->singleBucketValuesCache = [];
        $this->mergedTagCache = [];
    }

    public function removeSubtree(Element $root): void
    {
        if (!isset($this->preorder[spl_object_id($root)])) {
            return;
        }

        $this->singleBucketValuesCache = [];
        $this->mergedTagCache = [];

        $current = $root;
        while ($current !== null) {
            $oid = spl_object_id($current);
            if (isset($this->preorder[$oid])) {
                $this->deindexElement($current, $this->preorder[$oid], $oid);
                $this->elementCount--;
            }

            $child = $current->firstElementChild;
            if ($child !== null) {
                $current = $child;
                continue;
            }

            while (true) {
                if ($current === $root) {
                    $current = null;
                    break;
                }

                $next = $current->nextElementSibling;
                if ($next !== null) {
                    $current = $next;
                    break;
                }

                $parent = $current->parentElement;
                if ($parent === null || $parent === $root) {
                    $current = null;
                    break;
                }

                $current = $parent;
            }
        }
    }

    /**
     * Incrementally indexes newly inserted Element subtrees between `$anchorBefore` and `$anchorAfter`.
     *
     * Edge appends and prepends are amortized O(1) via `APPEND_STEP_CAP` and fragment root extension.
     * Repeated single-element insertions at the exact same interior midpoint bisect the gap and will
     * exhaust a 64-bit stride after ~19 consecutive inserts (~5 on 32-bit), returning `false` so the
     * caller triggers a full rebuild; callers doing bulk midpoint edits should batch via a
     * `DocumentFragment` or `invalidate()`.
     */
    public function insertSubtreesBetween(HTMLDocument|DocumentFragment|Element $parent, ?Element $anchorBefore, ?Element $anchorAfter): bool
    {
        $firstInserted = $anchorBefore !== null ? $anchorBefore->nextElementSibling : $parent->firstElementChild;
        $insertedCount = $this->countSubtreeElements($firstInserted, $anchorAfter);
        if ($insertedCount === 0) {
            return true;
        }

        if ($anchorBefore !== null) {
            $lo = $this->subtreeEnd[spl_object_id($anchorBefore)] ?? null;
        } elseif ($parent instanceof Element) {
            $lo = $this->preorder[spl_object_id($parent)] ?? null;
        } else {
            $lo = $this->rootStart;
        }

        if ($lo === null) {
            return false;
        }

        $extendFragmentRoot = $anchorAfter === null && $parent instanceof DocumentFragment;
        if ($extendFragmentRoot) {
            $availableSlots = intdiv(PHP_INT_MAX - $lo, $this->stride);
            if (2 * $insertedCount + 1 > $availableSlots) {
                return false;
            }
            $step = $this->stride;
            $baseLo = $lo;
        } else {
            if ($anchorAfter !== null) {
                $hi = $this->preorder[spl_object_id($anchorAfter)] ?? null;
            } elseif ($parent instanceof Element) {
                $hi = $this->subtreeEnd[spl_object_id($parent)] ?? null;
            } else {
                $hi = $this->rootEnd;
            }

            if ($hi === null) {
                return false;
            }

            $gap = $hi - $lo;
            if ($gap <= 2 * $insertedCount) {
                return false;
            }

            $needed = 2 * $insertedCount + 1;
            $step = intdiv($gap, $needed);
            $baseLo = $lo;

            if ($this->stride >= self::APPEND_STEP_CAP && $step >= self::APPEND_STEP_CAP) {
                if ($anchorBefore === null && $anchorAfter === null) {
                    $step = self::APPEND_STEP_CAP;
                    $baseLo = $lo + intdiv($gap - ($needed * $step), 2);
                } elseif ($anchorAfter === null) {
                    $step = self::APPEND_STEP_CAP;
                } elseif ($anchorBefore === null) {
                    $step = self::APPEND_STEP_CAP;
                    $baseLo = $hi - ($needed * $step);
                } elseif (($step & 1) === 0) {
                    $step--;
                }
            } elseif ($step > 1 && ($step & 1) === 0) {
                $step--;
            }
        }

        $this->singleBucketValuesCache = [];
        $this->mergedTagCache = [];

        $tick = 0;
        $top = $firstInserted;

        while ($top !== null && $top !== $anchorAfter) {
            $nextTop = $top->nextElementSibling;
            $current = $top;

            while ($current !== null) {
                $enter = $baseLo + (++$tick) * $step;
                $oid = spl_object_id($current);
                $this->preorder[$oid] = $enter;
                $this->indexElement($current, $enter);
                $this->elementCount++;

                $child = $current->firstElementChild;
                if ($child !== null) {
                    $current = $child;
                    continue;
                }

                $this->subtreeEnd[$oid] = $baseLo + (++$tick) * $step;

                while (true) {
                    if ($current === $top) {
                        $current = null;
                        break;
                    }

                    $next = $current->nextElementSibling;
                    if ($next !== null) {
                        $current = $next;
                        break;
                    }

                    $parentEl = $current->parentElement;
                    if ($parentEl === null) {
                        $current = null;
                        break;
                    }

                    $this->subtreeEnd[spl_object_id($parentEl)] = $baseLo + (++$tick) * $step;
                    if ($parentEl === $top) {
                        $current = null;
                        break;
                    }
                    $current = $parentEl;
                }
            }

            $top = $nextTop;
        }

        if ($extendFragmentRoot) {
            $this->rootEnd = $baseLo + ($tick + 1) * $this->stride;
        }

        return true;
    }

    private function countSubtreeElements(?Element $first, ?Element $stopAt): int
    {
        $count = 0;
        $top = $first;

        while ($top !== null && $top !== $stopAt) {
            $nextTop = $top->nextElementSibling;
            $current = $top;

            while ($current !== null) {
                $count++;
                $child = $current->firstElementChild;
                if ($child !== null) {
                    $current = $child;
                    continue;
                }

                while (true) {
                    if ($current === $top) {
                        $current = null;
                        break;
                    }

                    $next = $current->nextElementSibling;
                    if ($next !== null) {
                        $current = $next;
                        break;
                    }

                    $parentEl = $current->parentElement;
                    if ($parentEl === null || $parentEl === $top) {
                        $current = null;
                        break;
                    }

                    $current = $parentEl;
                }
            }

            $top = $nextTop;
        }

        return $count;
    }

    private function indexElement(Element $element, int $order): void
    {
        $localName = $element->localName;
        if ($element->namespaceURI === self::HTML_NAMESPACE) {
            $this->insertIntoBucket(
                $this->htmlByTag,
                $this->unsortedHtmlTagBuckets,
                strtolower($localName),
                $order,
                $element,
            );
        } else {
            $this->insertIntoBucket(
                $this->foreignByTag,
                $this->unsortedForeignTagBuckets,
                $localName,
                $order,
                $element,
            );
        }

        if (!$element->hasAttributes()) {
            return;
        }

        $id = $element->id;
        if ($id !== '') {
            $idKey = $this->quirksMode ? strtolower($id) : $id;
            $this->insertIntoBucket($this->byId, $this->unsortedIdBuckets, $idKey, $order, $element);
        }

        $className = $element->className;
        if ($className !== '') {
            if (strpbrk($className, self::ALL_ASCII_WHITESPACE) === false) {
                $classKey = $this->quirksMode ? strtolower($className) : $className;
                $this->insertIntoBucket($this->byClass, $this->unsortedClassBuckets, $classKey, $order, $element);
            } else {
                foreach (ClassTokenParser::parse($className) as $token) {
                    $classKey = $this->quirksMode ? strtolower($token) : $token;
                    $this->insertIntoBucket($this->byClass, $this->unsortedClassBuckets, $classKey, $order, $element);
                }
            }
        }
    }

    /**
     * @param list<Element> $values
     * @return list<Element>
     */
    private function cacheSingleBucketValues(string $key, array $values): array
    {
        if (count($this->singleBucketValuesCache) >= self::MAX_LIST_CACHE_ENTRIES) {
            unset($this->singleBucketValuesCache[array_key_first($this->singleBucketValuesCache)]);
        }

        return $this->singleBucketValuesCache[$key] = $values;
    }

    private function deindexElement(Element $element, int $order, int $oid): void
    {
        unset($this->preorder[$oid], $this->subtreeEnd[$oid]);

        $localName = $element->localName;
        if ($element->namespaceURI === self::HTML_NAMESPACE) {
            $tagKey = strtolower($localName);
            unset($this->htmlByTag[$tagKey][$order]);
            if (($this->htmlByTag[$tagKey] ?? []) === []) {
                unset($this->htmlByTag[$tagKey], $this->unsortedHtmlTagBuckets[$tagKey]);
            }
        } else {
            unset($this->foreignByTag[$localName][$order]);
            if (($this->foreignByTag[$localName] ?? []) === []) {
                unset($this->foreignByTag[$localName], $this->unsortedForeignTagBuckets[$localName]);
            }
        }

        $id = $element->id;
        if ($id !== '') {
            $idKey = $this->quirksMode ? strtolower($id) : $id;
            unset($this->byId[$idKey][$order]);
            if (($this->byId[$idKey] ?? []) === []) {
                unset($this->byId[$idKey], $this->unsortedIdBuckets[$idKey]);
            }
        }

        $className = $element->className;
        if ($className !== '') {
            foreach (ClassTokenParser::parse($className) as $token) {
                $classKey = $this->quirksMode ? strtolower($token) : $token;
                unset($this->byClass[$classKey][$order]);
                if (($this->byClass[$classKey] ?? []) === []) {
                    unset($this->byClass[$classKey], $this->unsortedClassBuckets[$classKey]);
                }
            }
        }
    }

    /**
     * @param array<string, array<int, Element>> $buckets
     * @param array<string, true> $unsorted
     */
    private function insertIntoBucket(
        array &$buckets,
        array &$unsorted,
        string $key,
        int $order,
        Element $element,
    ): void {
        if (!isset($buckets[$key])) {
            $buckets[$key] = [$order => $element];

            return;
        }

        $lastKey = array_key_last($buckets[$key]);
        if ($lastKey !== null && $order < $lastKey) {
            $unsorted[$key] = true;
        }

        $buckets[$key][$order] = $element;
    }
}
