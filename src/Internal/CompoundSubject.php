<?php

declare(strict_types=1);

namespace Jimbo2150\CssIndexedDom\Internal;

/**
 * Indexable subject compound extracted from a single complex selector branch.
 *
 * @internal
 */
final readonly class CompoundSubject
{
    /**
     * @param list<string> $classes
     * @param list<string> $ids
     */
    public function __construct(
        public ?string $tag,
        public array $classes,
        public array $ids,
        public bool $isPureSimple,
        public string $matchSelector,
    ) {}
}
