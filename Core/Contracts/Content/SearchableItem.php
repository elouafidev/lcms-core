<?php

declare(strict_types=1);

namespace Core\Contracts\Content;

use DateTimeInterface;

/**
 * A search hit returned by a {@see \Core\Contracts\SearchableProviderInterface}.
 *
 * $text is the raw source text (it may contain HTML): consumers must strip and
 * escape it before display (ADR-0008).
 */
final readonly class SearchableItem
{
    public function __construct(
        public string $title,
        public string $url,
        public string $text,
        public ?DateTimeInterface $date = null
    ) {}
}
