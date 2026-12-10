<?php

declare(strict_types=1);

namespace Core\Plugin\Discovery;

use Core\Contracts\PluginManifestInterface;
use Core\Plugin\Autoload\PluginClassLoader;
use DirectoryIterator;
use Illuminate\Support\Collection;
use Psr\Log\LoggerInterface;
use RuntimeException;
use Throwable;

/**
 * Plugin discovery (P9-T7 / ADR-0011).
 *
 * - discover(): always rescans the disk and validates every manifest. It
 *   refreshes the in-process memo and, when a discovery cache file exists for
 *   that directory, rewrites it so the cache never goes stale after a lifecycle
 *   operation (ZIP import, activation, deletion).
 * - all(): the hot path used at boot. Served from the in-process memo, then the
 *   discovery cache file (built by `cms:plugin:cache` / `php artisan optimize`),
 *   and only then from a full scan.
 */
class PluginDiscovery
{
    public const CACHE_FORMAT = 1;

    /**
     * @var array<string, Collection<string, DiscoveredPlugin>>
     */
    private array $memo = [];

    public function __construct(
        private ManifestValidator $validator,
        private PluginClassLoader $classLoader,
        private ?LoggerInterface $logger = null,
        private ?string $cachePath = null
    ) {}

    /**
     * Discovered plugins, memoized per request and served from the discovery
     * cache file when one exists.
     *
     * @return Collection<string, DiscoveredPlugin>
     */
    public function all(?string $basePath = null): Collection
    {
        $targetPath = $this->resolveBasePath($basePath);

        if (isset($this->memo[$targetPath])) {
            return $this->memo[$targetPath];
        }

        $cached = $this->loadFromCache($targetPath);
        if ($cached !== null) {
            return $this->memo[$targetPath] = $cached;
        }

        return $this->discover($basePath);
    }

    /**
     * Scan the plugins directory and return a collection of validated plugins.
     * Always hits the disk; refreshes the memo and an existing cache file.
     *
     * @return Collection<string, DiscoveredPlugin>
     */
    public function discover(?string $basePath = null): Collection
    {
        $targetPath = $this->resolveBasePath($basePath);
        $discovered = $this->scan($targetPath);
        $this->memo[$targetPath] = $discovered;

        if ($this->cacheExistsFor($targetPath)) {
            $this->writeCache($targetPath, $discovered);
        }

        return $discovered;
    }

    /**
     * Build the discovery cache file from a fresh scan.
     *
     * @return Collection<string, DiscoveredPlugin>
     */
    public function cache(?string $basePath = null): Collection
    {
        $targetPath = $this->resolveBasePath($basePath);
        $discovered = $this->scan($targetPath);
        $this->memo[$targetPath] = $discovered;
        $this->writeCache($targetPath, $discovered);

        return $discovered;
    }

    /**
     * Delete the discovery cache file and forget the in-process memo.
     */
    public function clearCache(): bool
    {
        $this->memo = [];
        $path = $this->getCachePath();

        if (! is_file($path)) {
            return false;
        }

        if (! @unlink($path)) {
            throw new RuntimeException("Impossible de supprimer le cache de découverte des plugins [{$path}].");
        }

        if (function_exists('opcache_invalidate')) {
            @opcache_invalidate($path, true);
        }

        return true;
    }

    /**
     * Forget the in-process memo (next all() call reads the cache or rescans).
     */
    public function forget(): void
    {
        $this->memo = [];
    }

    public function getCachePath(): string
    {
        $path = $this->cachePath ?? (string) config('cms.plugins.cache_path', storage_path('framework/cache/cms_plugins.php'));

        // Relative paths (e.g. from .env) are resolved against the project root.
        $isAbsolute = str_starts_with($path, '/')
            || str_starts_with($path, '\\')
            || preg_match('#^[a-zA-Z]:[/\\\\]#', $path) === 1;

        if (! $isAbsolute) {
            $path = base_path($path);
        }

        return $path;
    }

    public function isCached(?string $basePath = null): bool
    {
        return $this->cacheExistsFor($this->resolveBasePath($basePath));
    }

    private function resolveBasePath(?string $basePath): string
    {
        return $basePath ?? (string) config('cms.plugins.path', base_path('Plugins'));
    }

    private function normalizePath(string $path): string
    {
        return rtrim(str_replace('\\', '/', $path), '/');
    }

    /**
     * @return array{format: int, base_path: string, plugins: array<array-key, mixed>}|null
     */
    private function readCacheFile(): ?array
    {
        $path = $this->getCachePath();
        if (! is_file($path)) {
            return null;
        }

        try {
            $data = require $path;
        } catch (Throwable $e) {
            $this->logger?->warning("Plugin discovery cache [{$path}] is unreadable and was ignored: {$e->getMessage()}");

            return null;
        }

        if (! is_array($data)
            || ($data['format'] ?? null) !== self::CACHE_FORMAT
            || ! isset($data['base_path'], $data['plugins'])
            || ! is_string($data['base_path'])
            || ! is_array($data['plugins'])) {
            $this->logger?->warning("Plugin discovery cache [{$path}] has an unexpected format and was ignored.");

            return null;
        }

        /** @var array{format: int, base_path: string, plugins: array<array-key, mixed>} $data */
        return $data;
    }

    private function cacheExistsFor(string $targetPath): bool
    {
        $data = $this->readCacheFile();

        return $data !== null && $data['base_path'] === $this->normalizePath($targetPath);
    }

    /**
     * @return Collection<string, DiscoveredPlugin>|null
     */
    private function loadFromCache(string $targetPath): ?Collection
    {
        $data = $this->readCacheFile();
        if ($data === null || $data['base_path'] !== $this->normalizePath($targetPath)) {
            return null;
        }

        /** @var array<string, DiscoveredPlugin> $discovered */
        $discovered = [];

        foreach ($data['plugins'] as $id => $entry) {
            if (! is_array($entry) || ! isset($entry['path'], $entry['manifest']) || ! is_string($entry['path']) || ! is_array($entry['manifest'])) {
                $this->logger?->warning("Plugin discovery cache entry '{$id}' is malformed; the cache was ignored.");

                return null;
            }

            $manifest = PluginManifest::fromArray($entry['manifest'], (string) $id);
            $discovered[$manifest->getId()] = new DiscoveredPlugin($manifest, $entry['path'], 'AVAILABLE');
        }

        return collect($discovered);
    }

    /**
     * @param  Collection<string, DiscoveredPlugin>  $discovered
     */
    private function writeCache(string $targetPath, Collection $discovered): void
    {
        $plugins = [];
        foreach ($discovered as $id => $plugin) {
            $plugins[$id] = [
                'path' => $plugin->getPath(),
                'manifest' => $plugin->getManifest()->toArray(),
            ];
        }

        $payload = [
            'format' => self::CACHE_FORMAT,
            'base_path' => $this->normalizePath($targetPath),
            'plugins' => $plugins,
        ];

        $path = $this->getCachePath();
        $directory = dirname($path);
        if (! is_dir($directory) && ! @mkdir($directory, 0755, true) && ! is_dir($directory)) {
            throw new RuntimeException("Impossible de créer le répertoire du cache de découverte des plugins [{$directory}].");
        }

        $contents = '<?php'.PHP_EOL.PHP_EOL.'// Generated by cms:plugin:cache. Do not edit.'.PHP_EOL.PHP_EOL.'return '.var_export($payload, true).';'.PHP_EOL;

        // Atomic replace: a concurrent request reads either the old or the new file.
        $temporary = $path.'.'.bin2hex(random_bytes(6)).'.tmp';
        if (@file_put_contents($temporary, $contents, LOCK_EX) === false) {
            throw new RuntimeException("Impossible d'écrire le cache de découverte des plugins [{$temporary}].");
        }

        if (! @rename($temporary, $path)) {
            @unlink($temporary);
            throw new RuntimeException("Impossible de remplacer le cache de découverte des plugins [{$path}].");
        }

        if (function_exists('opcache_invalidate')) {
            @opcache_invalidate($path, true);
        }
    }

    /**
     * Scan the plugins directory in directory-name order.
     *
     * The order is sorted here rather than left to the filesystem, which lists
     * names alphabetically on NTFS but not on ext4: when two directories declare
     * the same id, the same one wins on every machine.
     *
     * @return Collection<string, DiscoveredPlugin>
     */
    private function scan(string $targetPath): Collection
    {
        if (! is_dir($targetPath) || ! is_readable($targetPath)) {
            return collect();
        }

        /** @var array<string, DiscoveredPlugin> $discovered */
        $discovered = [];

        foreach ($this->subdirectories($targetPath) as $pluginDir) {
            $manifestPath = $pluginDir.DIRECTORY_SEPARATOR.'plugin.json';

            if (file_exists($manifestPath)) {
                $this->processCandidate($manifestPath, $pluginDir, $discovered);

                continue;
            }

            // Check for nested vendor structure (e.g. Plugins/{vendor}/{plugin-slug})
            foreach ($this->subdirectories($pluginDir) as $nestedDir) {
                $nestedManifestPath = $nestedDir.DIRECTORY_SEPARATOR.'plugin.json';

                if (file_exists($nestedManifestPath)) {
                    $this->processCandidate($nestedManifestPath, $nestedDir, $discovered);
                }
            }
        }

        return collect($discovered);
    }

    /**
     * Paths of the direct subdirectories of a directory, sorted by name (byte order).
     *
     * @return list<string>
     */
    private function subdirectories(string $directory): array
    {
        $paths = [];

        foreach (new DirectoryIterator($directory) as $item) {
            if (! $item->isDot() && $item->isDir()) {
                $paths[$item->getFilename()] = $item->getPathname();
            }
        }

        ksort($paths, SORT_STRING);

        return array_values($paths);
    }

    /**
     * Process and register a candidate plugin.json file.
     *
     * @param  array<string, DiscoveredPlugin>  $discovered
     */
    private function processCandidate(string $manifestPath, string $pluginDir, array &$discovered): void
    {
        try {
            $manifest = $this->validator->validateFile($manifestPath);
            $normalizedPluginDir = str_replace('\\', '/', $pluginDir);

            $discoveredPlugin = new DiscoveredPlugin(
                manifest: $manifest,
                path: $normalizedPluginDir,
                state: 'AVAILABLE'
            );

            // Two directories declaring the same id: keep the first one in
            // directory-name order (see scan()) and report the conflict
            // (P9-T9 / ADR-0013).
            $existing = $discovered[$manifest->getId()] ?? null;
            if ($existing !== null) {
                $this->logger?->error("Plugin discovery: duplicate id '{$manifest->getId()}' declared in [{$normalizedPluginDir}] ignored; already provided by [{$existing->getPath()}].");

                return;
            }

            $discovered[$manifest->getId()] = $discoveredPlugin;
        } catch (Throwable $e) {
            $this->logger?->warning("Plugin discovery skipped invalid manifest at '{$manifestPath}': {$e->getMessage()}");
        }
    }

    /**
     * Register the plugin's PSR-4 prefixes (idempotent, see PluginClassLoader).
     *
     * Discovery itself never registers autoloading (P9-T8 / ADR-0012): only the
     * PluginManager does, for active plugins (boot, activation) and for the
     * lifecycle operations that run the plugin's own code (install).
     */
    public function registerAutoload(DiscoveredPlugin $plugin): void
    {
        foreach ($this->autoloadDirectories($plugin->getManifest(), $plugin->getPath()) as [$prefix, $directory]) {
            $this->classLoader->register($prefix, $directory);
        }
    }

    /**
     * Remove the plugin's PSR-4 prefixes (on deactivation). Classes already
     * loaded in this process stay loaded; new lookups fail.
     */
    public function unregisterAutoload(DiscoveredPlugin $plugin): void
    {
        foreach ($this->autoloadDirectories($plugin->getManifest(), $plugin->getPath()) as [$prefix, $directory]) {
            $this->classLoader->unregister($prefix, $directory);
        }
    }

    /**
     * @return list<array{0: string, 1: string}>
     */
    private function autoloadDirectories(PluginManifestInterface $manifest, string $pluginDir): array
    {
        $normalizedPluginDir = rtrim(str_replace('\\', '/', $pluginDir), '/');

        $directories = [];
        foreach ($manifest->getAutoload()['psr-4'] ?? [] as $prefix => $relativeDir) {
            $directories[] = [$prefix, $normalizedPluginDir.'/'.trim($relativeDir, '/\\')];
        }

        return $directories;
    }
}
