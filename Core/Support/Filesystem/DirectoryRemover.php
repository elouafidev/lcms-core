<?php

declare(strict_types=1);

namespace Core\Support\Filesystem;

/**
 * Recursive directory removal that reports what it could not delete
 * (P9-T9 / ADR-0013) instead of silencing errors with "@".
 *
 * Symbolic links are removed as links, never followed.
 */
final class DirectoryRemover
{
    /**
     * @return list<string> paths that could not be removed (empty on success)
     */
    public function remove(string $directory): array
    {
        if (! is_dir($directory) || is_link($directory)) {
            return is_link($directory) && ! $this->unlinkPath($directory) ? [$directory] : [];
        }

        $failures = [];
        $entries = scandir($directory);
        if ($entries === false) {
            return [$directory];
        }

        foreach ($entries as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }

            $path = $directory.DIRECTORY_SEPARATOR.$entry;
            if (is_dir($path) && ! is_link($path)) {
                array_push($failures, ...$this->remove($path));

                continue;
            }

            if (! $this->unlinkPath($path)) {
                $failures[] = $path;
            }
        }

        if ($failures === [] && ! $this->removeDirectory($directory)) {
            $failures[] = $directory;
        }

        return $failures;
    }

    private function unlinkPath(string $path): bool
    {
        if ($this->attempt(static fn (): bool => unlink($path))) {
            return true;
        }

        // Read-only files (common on Windows): make writable, then retry once.
        $this->attempt(static fn (): bool => chmod($path, 0600));

        $this->attempt(static fn (): bool => unlink($path));

        return ! file_exists($path) && ! is_link($path);
    }

    private function removeDirectory(string $directory): bool
    {
        if ($this->attempt(static fn (): bool => rmdir($directory))) {
            return true;
        }

        $this->attempt(static fn (): bool => chmod($directory, 0700));

        $this->attempt(static fn (): bool => rmdir($directory));

        return ! is_dir($directory);
    }

    /**
     * Run a filesystem call, turning its PHP warning into a boolean result:
     * failures are reported by the caller, never swallowed silently.
     *
     * @param  callable(): bool  $operation
     */
    private function attempt(callable $operation): bool
    {
        set_error_handler(static fn (): bool => true);

        try {
            return $operation();
        } finally {
            restore_error_handler();
        }
    }
}
