<?php

declare(strict_types=1);

namespace Plugins\CommerceLite\Exceptions;

use RuntimeException;

/**
 * A cart line can no longer be fulfilled at checkout time (P9-T10 / ADR-0014).
 */
class InsufficientStockException extends RuntimeException
{
    public static function forProduct(string $productName, int $requested, int $available): self
    {
        return new self($available <= 0
            ? "Le produit « {$productName} » n'est plus disponible."
            : "Stock insuffisant pour « {$productName} » : {$requested} demandé(s), {$available} disponible(s).");
    }

    public static function unavailable(): self
    {
        return new self('Un produit de votre panier n\'est plus disponible.');
    }
}
