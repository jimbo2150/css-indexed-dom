<?php

declare(strict_types=1);

namespace Jimbo2150\CssIndexedDom;

/**
 * Immutable diagnostic snapshot of an indexed DOM tree's current state.
 */
final readonly class IndexStats
{
    public function __construct(
        public int $elementCount,
        public int $classCount,
        public int $tagCount,
        public int $idCount,
        public bool $dirty,
        public bool $quirksMode,
        public int $rebuildCount,
    ) {}
}
