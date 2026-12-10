<?php

declare(strict_types=1);

namespace Core\Theme\Discovery;

use Core\Contracts\ThemeInterface;
use DirectoryIterator;
use InvalidArgumentException;
use JsonException;
use Psr\Log\LoggerInterface;
use SplFileInfo;

class ThemeDiscovery
{
    /**
     * Cache of discovered themes keyed by ID.
     *
     * @var array<string, ThemeInterface>
     */
    private array $discovered = [];

    public function __construct(
        private ?string $themesPath = null,
        private ?LoggerInterface $logger = null
    ) {
        $this->themesPath = $themesPath ?? (string) config('cms.themes.path', base_path('themes'));
    }

    /**
     * Scan the themes directory and discover all valid themes.
     *
     * Directories are read in name order rather than in the filesystem's
     * order, which is alphabetical on NTFS but not on ext4. When two
     * directories declare the same theme id, the first one in name order is
     * kept and the other one is reported, as for plugins (ADR-0013).
     *
     * @return array<string, ThemeInterface>
     */
    public function discover(): array
    {
        $this->discovered = [];

        if ($this->themesPath === null || ! is_dir($this->themesPath)) {
            return [];
        }

        foreach ($this->subdirectories($this->themesPath) as $directory) {
            $themeDirName = $directory->getFilename();
            $themeDir = $directory->getPathname();

            // Anti-traversal check
            if (str_contains($themeDirName, '..') || str_contains($themeDirName, '/') || str_contains($themeDirName, '\\')) {
                $this->logger?->warning("Skipping invalid theme directory name: {$themeDirName}");

                continue;
            }

            $manifestFile = $themeDir.DIRECTORY_SEPARATOR.'theme.json';

            if (! file_exists($manifestFile) || ! is_readable($manifestFile)) {
                continue;
            }

            try {
                $content = file_get_contents($manifestFile);
                if ($content === false) {
                    continue;
                }

                /** @var array<string, mixed> $data */
                $data = json_decode($content, true, 512, JSON_THROW_ON_ERROR);

                $manifest = ThemeManifest::fromArray($data);

                $existing = $this->discovered[$manifest->getId()] ?? null;
                if ($existing !== null) {
                    $this->logger?->error("Theme discovery: duplicate id '{$manifest->getId()}' declared in [{$themeDir}] ignored; already provided by [{$existing->getPath()}].");

                    continue;
                }

                $this->discovered[$manifest->getId()] = new DiscoveredTheme(
                    id: $manifest->getId(),
                    name: $manifest->getName(),
                    path: $themeDir,
                    manifest: $manifest,
                    active: false
                );
            } catch (JsonException|InvalidArgumentException $e) {
                $this->logger?->warning("Failed to parse theme in {$themeDirName}: {$e->getMessage()}");
            }
        }

        return $this->discovered;
    }

    /**
     * Direct subdirectories of a directory, sorted by name (byte order).
     *
     * @return list<SplFileInfo>
     */
    private function subdirectories(string $directory): array
    {
        $directories = [];

        foreach (new DirectoryIterator($directory) as $item) {
            if (! $item->isDot() && $item->isDir()) {
                $directories[] = $item->getFileInfo();
            }
        }

        usort($directories, static fn (SplFileInfo $a, SplFileInfo $b): int => strcmp($a->getFilename(), $b->getFilename()));

        return $directories;
    }

    /**
     * Get all discovered themes.
     *
     * @return array<string, ThemeInterface>
     */
    public function all(): array
    {
        if ($this->discovered === []) {
            $this->discover();
        }

        return $this->discovered;
    }

    /**
     * Find a discovered theme by ID.
     */
    public function get(string $id): ?ThemeInterface
    {
        return $this->all()[$id] ?? null;
    }

    /**
     * Check if a theme ID exists among discovered themes.
     */
    public function has(string $id): bool
    {
        return isset($this->all()[$id]);
    }

    /**
     * Set a custom themes path for runtime or testing.
     */
    public function setThemesPath(string $path): void
    {
        $this->themesPath = $path;
        $this->discovered = [];
    }

    /**
     * Get the active themes directory path.
     */
    public function getThemesPath(): ?string
    {
        return $this->themesPath;
    }
}
