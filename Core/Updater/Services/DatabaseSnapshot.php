<?php

declare(strict_types=1);

namespace Core\Updater\Services;

/**
 * A database snapshot file produced by DatabaseBackupService.
 */
final class DatabaseSnapshot
{
    public function __construct(
        public readonly string $driver,
        public readonly string $connection,
        public readonly string $path,
    ) {}
}
