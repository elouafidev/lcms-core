<?php

declare(strict_types=1);

namespace Core\Content;

use Core\Contracts\ContentProviderRegistryInterface;
use Core\Contracts\HeadlessContentProviderInterface;
use Core\Contracts\SearchableProviderInterface;
use Core\PluginRegistry\PluginRegistry;
use Illuminate\Contracts\Container\Container;
use InvalidArgumentException;

/**
 * Core implementation of the content provider registry (P9-T8 / ADR-0012).
 */
class ContentProviderRegistry implements ContentProviderRegistryInterface
{
    /**
     * @var array<string, list<class-string<SearchableProviderInterface>|SearchableProviderInterface>>
     */
    private array $searchables = [];

    /**
     * @var array<string, list<class-string<HeadlessContentProviderInterface>|HeadlessContentProviderInterface>>
     */
    private array $headless = [];

    public function __construct(
        private readonly Container $container,
        private readonly PluginRegistry $pluginRegistry
    ) {}

    public function registerSearchable(string $pluginId, string|SearchableProviderInterface $provider): void
    {
        $this->searchables[$pluginId][] = $provider;
    }

    public function registerHeadless(string $pluginId, string|HeadlessContentProviderInterface $provider): void
    {
        $this->headless[$pluginId][] = $provider;
    }

    public function unregisterPlugin(string $pluginId): void
    {
        unset($this->searchables[$pluginId], $this->headless[$pluginId]);
    }

    public function searchables(): array
    {
        $resolved = [];
        foreach ($this->activeEntries($this->searchables) as $provider) {
            $instance = $this->resolve($provider, SearchableProviderInterface::class);
            $resolved[$instance->searchableType()] ??= $instance;
        }

        return $resolved;
    }

    public function headless(): array
    {
        $resolved = [];
        foreach ($this->activeEntries($this->headless) as $provider) {
            $instance = $this->resolve($provider, HeadlessContentProviderInterface::class);
            $resolved[$instance->collection()] ??= $instance;
        }

        return $resolved;
    }

    public function headlessFor(string $collection): ?HeadlessContentProviderInterface
    {
        return $this->headless()[$collection] ?? null;
    }

    /**
     * @template T
     *
     * @param  array<string, list<T>>  $entries
     * @return list<T>
     */
    private function activeEntries(array $entries): array
    {
        $active = [];
        foreach ($entries as $pluginId => $providers) {
            if (! $this->pluginRegistry->isActive($pluginId)) {
                continue;
            }
            foreach ($providers as $provider) {
                $active[] = $provider;
            }
        }

        return $active;
    }

    /**
     * @template T of object
     *
     * @param  class-string<T>  $contract
     * @return T
     */
    private function resolve(string|object $provider, string $contract): object
    {
        $instance = is_string($provider) ? $this->container->make($provider) : $provider;

        if (! $instance instanceof $contract) {
            throw new InvalidArgumentException(sprintf(
                'Content provider [%s] must implement [%s].',
                is_string($provider) ? $provider : $provider::class,
                $contract
            ));
        }

        return $instance;
    }
}
