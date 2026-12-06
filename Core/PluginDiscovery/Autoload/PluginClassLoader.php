<?php

declare(strict_types=1);

namespace Core\PluginDiscovery\Autoload;

use Composer\Autoload\ClassLoader;

class PluginClassLoader
{
    /**
     * @var array<string, list<string>>
     */
    private array $registeredPrefixes = [];

    private ?ClassLoader $composerLoader;

    public function __construct(?ClassLoader $composerLoader = null)
    {
        $this->composerLoader = $composerLoader ?? $this->findComposerLoader();
    }

    /**
     * Register a PSR-4 namespace prefix mapped to a directory path.
     */
    public function register(string $prefix, string $path): void
    {
        $normalizedPrefix = trim($prefix, '\\').'\\';
        $normalizedPath = rtrim(str_replace('\\', '/', $path), '/').'/';

        // Idempotent: discovery runs more than once per process (boot, lifecycle
        // operations); never stack the same prefix/path pair (P9-T7).
        if (in_array($normalizedPath, $this->registeredPrefixes[$normalizedPrefix] ?? [], true)) {
            return;
        }

        $this->registeredPrefixes[$normalizedPrefix][] = $normalizedPath;

        if ($this->composerLoader !== null) {
            $this->composerLoader->addPsr4($normalizedPrefix, $normalizedPath);
        }
    }

    /**
     * Remove a PSR-4 prefix/path pair previously registered (P9-T8): an
     * inactive plugin's classes must not be loadable any more.
     */
    public function unregister(string $prefix, string $path): void
    {
        $normalizedPrefix = trim($prefix, '\\').'\\';
        $normalizedPath = rtrim(str_replace('\\', '/', $path), '/').'/';

        $remaining = array_values(array_filter(
            $this->registeredPrefixes[$normalizedPrefix] ?? [],
            static fn (string $registered): bool => $registered !== $normalizedPath
        ));

        if ($remaining === []) {
            unset($this->registeredPrefixes[$normalizedPrefix]);
        } else {
            $this->registeredPrefixes[$normalizedPrefix] = $remaining;
        }

        if ($this->composerLoader !== null) {
            $kept = array_values(array_filter(
                $this->composerLoader->getPrefixesPsr4()[$normalizedPrefix] ?? [],
                static fn (string $registered): bool => rtrim(str_replace('\\', '/', $registered), '/').'/' !== $normalizedPath
            ));
            $this->composerLoader->setPsr4($normalizedPrefix, $kept);
        }
    }

    /**
     * Get all prefixes registered during execution.
     *
     * @return array<string, list<string>>
     */
    public function getRegisteredPrefixes(): array
    {
        return $this->registeredPrefixes;
    }

    public function getComposerLoader(): ?ClassLoader
    {
        return $this->composerLoader;
    }

    private function findComposerLoader(): ?ClassLoader
    {
        foreach (spl_autoload_functions() as $autoloader) {
            if (is_array($autoloader) && $autoloader[0] instanceof ClassLoader) {
                return $autoloader[0];
            }
        }

        return null;
    }
}
