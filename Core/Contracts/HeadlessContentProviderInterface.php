<?php

declare(strict_types=1);

namespace Core\Contracts;

use Core\Contracts\Content\ContentCollection;

/**
 * A plugin exposing its public content to headless consumers (P9-T8 / ADR-0012).
 *
 * Implementations return plain, JSON-serializable arrays and are responsible
 * for sanitizing author-provided HTML (ADR-0008) and for exposing only
 * published content.
 */
interface HeadlessContentProviderInterface
{
    /**
     * URL segment of the collection, e.g. "pages", "posts", "menus".
     */
    public function collection(): string;

    /**
     * Human label of the collection, e.g. "Pages".
     */
    public function collectionLabel(): string;

    /**
     * Paginated listing, or null when the collection cannot be listed
     * (only fetched by slug).
     *
     * @param  array<string, string>  $filters  Validated scalar query filters (e.g. "search", "category").
     */
    public function list(array $filters, int $page): ?ContentCollection;

    /**
     * A single published item by slug, or null when absent / unpublished.
     *
     * @return array<string, mixed>|null
     */
    public function find(string $slug): ?array;
}
