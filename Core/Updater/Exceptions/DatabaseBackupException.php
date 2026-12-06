<?php

declare(strict_types=1);

namespace Core\Updater\Exceptions;

use RuntimeException;

/**
 * Thrown when a database snapshot cannot be taken or restored.
 */
class DatabaseBackupException extends RuntimeException {}
