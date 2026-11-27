<?php

declare(strict_types=1);

namespace Jimbo2150\CssIndexedDom\Internal;

/**
 * Execution plan for a CSS selector list (Tier 1/2 indexed branches vs Tier 3 native fallback).
 *
 * @internal
 */
final readonly class SelectorPlan
{
    /**
     * @param list<CompoundSubject> $branches
     */
    private function __construct(
        public bool $nativeFallback,
        public array $branches,
    ) {}

    public static function nativeFallback(): self
    {
        return new self(true, []);
    }

    /**
     * @param list<CompoundSubject> $branches
     */
    public static function indexed(array $branches): self
    {
        return new self(false, $branches);
    }
}
