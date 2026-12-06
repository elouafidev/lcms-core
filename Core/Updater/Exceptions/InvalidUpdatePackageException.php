<?php

declare(strict_types=1);

namespace Core\Updater\Exceptions;

use RuntimeException;
use Throwable;

/**
 * Thrown when a Core update package is rejected BEFORE any file or database
 * change happens (authenticity, integrity, version or archive-safety checks).
 */
class InvalidUpdatePackageException extends RuntimeException
{
    public static function because(string $reason, ?Throwable $previous = null): self
    {
        return new self($reason, 0, $previous);
    }
}
