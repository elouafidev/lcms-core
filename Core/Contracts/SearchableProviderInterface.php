<?php

declare(strict_types=1);

namespace Core\Contracts;

use Core\Contracts\Content\SearchableItem;

/**
 * A plugin exposing its public content to search engines (P9-T8 / ADR-0012).
 *
 * The owner plugin implements it and registers it through
 * {@see ContentProviderRegistryInterface}. Consumers (e.g. lcmscore.search)
 * never import the owner's models.
 */
interface SearchableProviderInterface
{
    /**
     * Stable machine type of the results, e.g. "page", "post". Used as filter value.
     */
    public function searchableType(): string;

    /**
     * Human label of the type, e.g. "Page", "Article".
     */
    public function searchableLabel(): string;

    /**
     * Published items matching the term (at most $limit).
     *
     * @return list<SearchableItem>
     */
    public function search(string $term, int $limit): array;
}
