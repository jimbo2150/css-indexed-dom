<?php

declare(strict_types=1);

namespace Jimbo2150\CssIndexedDom;

use ArrayAccess;
use BadMethodCallException;
use Countable;
use Dom\DocumentFragment;
use Dom\Element;
use Dom\HTMLDocument;
use Dom\Node;
use Dom\NodeList as NativeNodeList;
use InvalidArgumentException;
use IteratorAggregate;
use Jimbo2150\CssIndexedDom\Internal\IndexedTreeEngine;
use ReflectionClass;
use Traversable;

/**
 * Static, read-only snapshot collection matching the WHATWG DOM / PHP `Dom\NodeList` contract,
 * lazily wrapping `Dom\Element` instances into `IndexedElement` objects on access.
 *
 * @implements IteratorAggregate<int, IndexedElement>
 * @implements ArrayAccess<int, IndexedElement|null>
 */
final class NodeList implements Countable, IteratorAggregate, ArrayAccess
{
    /** @var int<0, max> */
    public readonly int $length;

    /** @var list<IndexedElement> */
    private array $elements;

    /** @var ?list<Element> */
    private ?array $rawElements;

    /** @var ?NativeNodeList<Element> */
    private ?NativeNodeList $nativeQueryResult;

    private ?IndexedTreeEngine $engine;

    /** @var ?ReflectionClass<self> */
    private static ?ReflectionClass $reflection = null;

    /**
     * @param list<IndexedElement> $elements
     */
    public function __construct(array $elements = [])
    {
        $this->elements = $elements;
        $this->rawElements = null;
        $this->nativeQueryResult = null;
        $this->engine = null;
        $this->length = count($elements);
    }

    /**
     * Captures a native `Dom\NodeList` into an immutable `IndexedElement` snapshot.
     *
     * @template TNode of Node
     * @param NativeNodeList<TNode> $list
     */
    public static function fromNative(
        NativeNodeList $list,
        IndexedHtmlDocument|IndexedDocumentFragment|null $owner = null,
    ): self {
        $rawElements = [];
        foreach ($list as $node) {
            if ($node instanceof Element) {
                $rawElements[] = $node;
            }
        }

        if ($rawElements === []) {
            return new self([]);
        }

        if ($owner !== null) {
            $expectedDoc = $owner->document();
            foreach ($rawElements as $element) {
                if ($element->ownerDocument !== $expectedDoc) {
                    throw new InvalidArgumentException('All elements in NodeList must belong to the provided owner document.');
                }
            }

            return self::fromIndexedElements($rawElements, $owner->engine());
        }

        $ownerDoc = $rawElements[0]->ownerDocument;
        if (!$ownerDoc instanceof HTMLDocument) {
            throw new InvalidArgumentException('NodeList::fromNative() requires elements owned by a Dom\\HTMLDocument.');
        }

        foreach ($rawElements as $element) {
            if ($element->ownerDocument !== $ownerDoc) {
                throw new InvalidArgumentException('All elements in NodeList must share the same owner Dom\\HTMLDocument.');
            }
        }

        $root = $rawElements[0]->getRootNode();
        $engine = (($root instanceof HTMLDocument || $root instanceof DocumentFragment)
            ? IndexedTreeEngine::forRoot($root)
            : null)
            ?? IndexedTreeEngine::forRoot($ownerDoc)
            ?? new IndexedTreeEngine($ownerDoc, $ownerDoc, lazyIndex: true, registerRoot: false);

        return self::fromIndexedElements($rawElements, $engine);
    }

    /**
     * Zero-eager-wrapper snapshot over a packed list of `Dom\Element` instances.
     *
     * @internal
     * @param list<Element> $rawElements
     */
    public static function fromIndexedElements(array $rawElements, IndexedTreeEngine $engine): self
    {
        if ($rawElements === []) {
            return new self([]);
        }

        $reflection = self::$reflection ??= new ReflectionClass(self::class);
        $instance = $reflection->newInstanceWithoutConstructor();
        $instance->elements = [];
        $instance->rawElements = $rawElements;
        $instance->nativeQueryResult = null;
        $instance->engine = $engine;
        // @phpstan-ignore property.readOnlyAssignNotInConstructor
        $instance->length = count($rawElements);

        return $instance;
    }

    /**
     * Zero-copy, zero-eager-wrapper view over a static `querySelectorAll()` `Dom\NodeList<Element>`.
     *
     * @internal
     * @param NativeNodeList<Element> $list
     */
    public static function fromQueryResult(NativeNodeList $list, IndexedTreeEngine $engine): self
    {
        $length = $list->length;
        if ($length <= 0) {
            return new self([]);
        }

        $reflection = self::$reflection ??= new ReflectionClass(self::class);
        $instance = $reflection->newInstanceWithoutConstructor();
        $instance->elements = [];
        $instance->rawElements = null;
        $instance->nativeQueryResult = $list;
        $instance->engine = $engine;
        // @phpstan-ignore property.readOnlyAssignNotInConstructor
        $instance->length = $length;

        return $instance;
    }

    public function item(int $index): ?IndexedElement
    {
        if ($index < 0 || $index >= $this->length) {
            return null;
        }

        if ($this->elements !== []) {
            return $this->elements[$index] ?? null;
        }

        if ($this->rawElements !== null) {
            $raw = $this->rawElements[$index] ?? null;

            return ($raw !== null && $this->engine !== null) ? $this->engine->wrapElement($raw) : null;
        }

        if ($this->nativeQueryResult !== null) {
            $raw = $this->nativeQueryResult->item($index);

            return ($raw !== null && $this->engine !== null) ? $this->engine->wrapElement($raw) : null;
        }

        return null;
    }

    public function count(): int
    {
        return $this->length;
    }

    /**
     * @return Traversable<int, IndexedElement>
     */
    public function getIterator(): Traversable
    {
        if ($this->rawElements !== null && $this->engine !== null) {
            $engine = $this->engine;
            foreach ($this->rawElements as $raw) {
                yield $engine->wrapElement($raw);
            }

            return;
        }

        if ($this->nativeQueryResult !== null && $this->engine !== null) {
            $engine = $this->engine;
            foreach ($this->nativeQueryResult as $raw) {
                yield $engine->wrapElement($raw);
            }

            return;
        }

        yield from $this->elements;
    }

    public function offsetExists(mixed $offset): bool
    {
        /** @phpstan-ignore function.alreadyNarrowedType */
        return is_int($offset) && $offset >= 0 && $offset < $this->length;
    }

    public function offsetGet(mixed $offset): ?IndexedElement
    {
        /** @phpstan-ignore function.alreadyNarrowedType */
        if (!is_int($offset)) {
            return null;
        }

        return $this->item($offset);
    }

    public function offsetSet(mixed $offset, mixed $value): never
    {
        throw new BadMethodCallException('NodeList is read-only.');
    }

    public function offsetUnset(mixed $offset): never
    {
        throw new BadMethodCallException('NodeList is read-only.');
    }

    /**
     * @return list<IndexedElement>
     */
    public function toArray(): array
    {
        if ($this->rawElements !== null && $this->engine !== null) {
            $wrapped = [];
            foreach ($this->rawElements as $raw) {
                $wrapped[] = $this->engine->wrapElement($raw);
            }
            $this->elements = $wrapped;
            $this->rawElements = null;
            $this->engine = null;
        } elseif ($this->nativeQueryResult !== null && $this->engine !== null) {
            $wrapped = [];
            foreach ($this->nativeQueryResult as $raw) {
                $wrapped[] = $this->engine->wrapElement($raw);
            }
            $this->elements = $wrapped;
            $this->nativeQueryResult = null;
            $this->engine = null;
        }

        return $this->elements;
    }
}
