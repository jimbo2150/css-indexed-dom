<?php

declare(strict_types=1);

namespace Jimbo2150\CssIndexedDom;

use ArrayAccess;
use ArrayIterator;
use BadMethodCallException;
use Countable;
use Dom\Element;
use Dom\Node;
use Dom\NodeList as NativeNodeList;
use IteratorAggregate;
use ReflectionClass;
use Traversable;

/**
 * Static, read-only snapshot collection matching the WHATWG DOM / PHP Dom\NodeList contract.
 *
 * @implements IteratorAggregate<int, Element>
 * @implements ArrayAccess<int, Element|null>
 */
final class NodeList implements Countable, IteratorAggregate, ArrayAccess
{
    /** @var int<0, max> */
    public readonly int $length;

    /** @var list<Element> */
    private array $elements;

    /** @var ?NativeNodeList<Element> */
    private ?NativeNodeList $nativeQueryResult;

    /** @var ?ReflectionClass<self> */
    private static ?ReflectionClass $reflection = null;

    /**
     * @param list<Element> $elements
     */
    public function __construct(array $elements = [])
    {
        $this->elements = $elements;
        $this->nativeQueryResult = null;
        $this->length = count($elements);
    }

    /**
     * Captures a native Dom\NodeList into an immutable Element snapshot.
     *
     * @template TNode of Node
     * @param NativeNodeList<TNode> $list
     */
    public static function fromNative(NativeNodeList $list): self
    {
        $elements = [];
        foreach ($list as $node) {
            if ($node instanceof Element) {
                $elements[] = $node;
            }
        }

        return new self($elements);
    }

    /**
     * Zero-copy wrapper around a static `querySelectorAll()` `Dom\NodeList<Element>`.
     *
     * @internal
     * @param NativeNodeList<Element> $list
     */
    public static function fromQueryResult(NativeNodeList $list): self
    {
        $reflection = self::$reflection ??= new ReflectionClass(self::class);
        $instance = $reflection->newInstanceWithoutConstructor();
        $instance->elements = [];
        $instance->nativeQueryResult = $list;
        // @phpstan-ignore property.readOnlyAssignNotInConstructor
        $instance->length = max(0, $list->length);

        return $instance;
    }

    public function item(int $index): ?Element
    {
        if ($index < 0 || $index >= $this->length) {
            return null;
        }

        if ($this->nativeQueryResult !== null) {
            return $this->nativeQueryResult->item($index);
        }

        return $this->elements[$index] ?? null;
    }

    public function count(): int
    {
        return $this->length;
    }

    /**
     * @return Traversable<int, Element>
     */
    public function getIterator(): Traversable
    {
        if ($this->nativeQueryResult !== null) {
            return $this->nativeQueryResult->getIterator();
        }

        return new ArrayIterator($this->elements);
    }

    public function offsetExists(mixed $offset): bool
    {
        /** @phpstan-ignore function.alreadyNarrowedType */
        return is_int($offset) && $offset >= 0 && $offset < $this->length;
    }

    public function offsetGet(mixed $offset): ?Element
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
     * @return list<Element>
     */
    public function toArray(): array
    {
        if ($this->nativeQueryResult !== null) {
            $this->elements = iterator_to_array($this->nativeQueryResult, false);
            $this->nativeQueryResult = null;
        }

        return $this->elements;
    }
}
