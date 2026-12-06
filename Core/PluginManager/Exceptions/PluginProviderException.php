<?php

declare(strict_types=1);

namespace Core\PluginManager\Exceptions;

use RuntimeException;
use Throwable;

/**
 * A plugin ServiceProvider declared in plugin.json cannot be booted
 * (P9-T9 / ADR-0013): missing class, not a ServiceProvider, or boot failure.
 */
class PluginProviderException extends RuntimeException
{
    public static function missing(string $pluginId, string $providerClass): self
    {
        return new self("Le provider [{$providerClass}] déclaré par l'extension '{$pluginId}' est introuvable (classe absente ou hors de l'autoload PSR-4 du plugin).");
    }

    public static function notAServiceProvider(string $pluginId, string $providerClass): self
    {
        return new self("La classe [{$providerClass}] déclarée comme provider par l'extension '{$pluginId}' n'étend pas Illuminate\Support\ServiceProvider.");
    }

    public static function bootFailed(string $pluginId, string $reason, ?Throwable $previous = null): self
    {
        return new self("L'extension '{$pluginId}' a été mise en quarantaine pendant son activation : {$reason}", 0, $previous);
    }
}
