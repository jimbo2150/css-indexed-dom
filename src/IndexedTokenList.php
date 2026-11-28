<?php

declare(strict_types=1);

namespace Jimbo2150\CssIndexedDom;

use Countable;
use Dom\TokenList;
use IteratorAggregate;
use Traversable;

/**
 * Index-synchronized wrapper around an element's `Dom\TokenList` (`$element->classList`).
 *
 * Holds the owning `IndexedElement` (rather than capturing an engine) so mutations remain
 * synchronized even if the element is spliced from a fragment into a document.
 *
 * @implements IteratorAggregate<int, string>
 */
final class IndexedTokenList implements Countable, IteratorAggregate
{
    private readonly TokenList $native;

    /**
     * @internal
     */
    public function __construct(
        private readonly IndexedElement $owner,
    ) {
        $this->native = $owner->element()->classList;
    }

    public int $length {
        get => $this->native->length;
    }

    public string $value {
        get => $this->native->value;
        set {
            $this->owner->className = $value;
        }
    }

    public function item(int $index): ?string
    {
        return $this->native->item($index);
    }

    public function contains(string $token): bool
    {
        return $this->native->contains($token);
    }

    public function add(string ...$tokens): void
    {
        $this->owner->addClass(...$tokens);
    }

    public function remove(string ...$tokens): void
    {
        $this->owner->removeClass(...$tokens);
    }

    public function toggle(string $token, ?bool $force = null): bool
    {
        return $this->owner->toggleClass($token, $force);
    }

    public function replace(string $token, string $newToken): bool
    {
        return $this->owner->replaceClass($token, $newToken);
    }

    public function supports(string $token): bool
    {
        return $this->native->supports($token);
    }

    public function count(): int
    {
        return $this->native->count();
    }

    /**
     * @return Traversable<int, string>
     */
    public function getIterator(): Traversable
    {
        return $this->native->getIterator();
    }
}
