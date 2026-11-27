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
use Traversable;

/**
 * Static, read-only snapshot collection matching the WHATWG DOM / PHP Dom\NodeList contract.
 *
 * @implements IteratorAggregate<int, Element>
 * @implements ArrayAccess<int, Element|null>
 */
final class NodeList implements Countable, IteratorAggregate, ArrayAccess
{
    public readonly int $length;

    /** @var list<Element> */
    private readonly array $elements;

    /**
     * @param list<Element> $elements
     */
    public function __construct(array $elements = [])
    {
        $this->elements = $elements;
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

    public function item(int $index): ?Element
    {
        if ($index < 0) {
            return null;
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
        return $this->elements;
    }
}
