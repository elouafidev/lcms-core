<?php

declare(strict_types=1);

namespace Core\Contracts\Content;

/**
 * One page of a headless collection returned by a
 * {@see \Core\Contracts\HeadlessContentProviderInterface}.
 */
final readonly class ContentCollection
{
    /**
     * @param  list<array<string, mixed>>  $items  JSON-serializable, already sanitized.
     */
    public function __construct(
        public array $items,
        public int $currentPage,
        public int $lastPage,
        public int $total
    ) {}
}
