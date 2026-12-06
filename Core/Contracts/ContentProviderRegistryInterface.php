<?php

declare(strict_types=1);

namespace Core\Contracts;

/**
 * Registry of content providers contributed by plugins (P9-T8 / ADR-0012).
 *
 * Providers are registered by the owner plugin's ServiceProvider and are only
 * returned while that plugin is active, so a deactivated plugin's content is
 * never exposed by search or the headless API, even in a long-lived process.
 */
interface ContentProviderRegistryInterface
{
    /**
     * @param  class-string<SearchableProviderInterface>|SearchableProviderInterface  $provider
     */
    public function registerSearchable(string $pluginId, string|SearchableProviderInterface $provider): void;

    /**
     * @param  class-string<HeadlessContentProviderInterface>|HeadlessContentProviderInterface  $provider
     */
    public function registerHeadless(string $pluginId, string|HeadlessContentProviderInterface $provider): void;

    public function unregisterPlugin(string $pluginId): void;

    /**
     * Searchable providers of active plugins, keyed by searchable type.
     *
     * @return array<string, SearchableProviderInterface>
     */
    public function searchables(): array;

    /**
     * Headless providers of active plugins, keyed by collection.
     *
     * @return array<string, HeadlessContentProviderInterface>
     */
    public function headless(): array;

    public function headlessFor(string $collection): ?HeadlessContentProviderInterface;
}
