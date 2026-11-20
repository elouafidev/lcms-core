<?php

declare(strict_types=1);

namespace Core\PluginManager\Exceptions;

use Core\PluginManager\DTO\PluginRequirementsHealth;
use RuntimeException;

class UnsatisfiedPluginRequirementsException extends RuntimeException
{
    public function __construct(
        private readonly string $pluginId,
        private readonly PluginRequirementsHealth $health,
        string $message = ''
    ) {
        if ($message === '') {
            $translated = __("Cannot activate plugin ':id': :summary", [
                'id' => $pluginId,
                'summary' => $health->getSummaryMessage(),
            ]);
            $message = is_string($translated)
                ? $translated
                : "Cannot activate plugin '{$pluginId}': {$health->getSummaryMessage()}";
        }

        parent::__construct($message);
    }

    public static function forPlugin(string $pluginId, PluginRequirementsHealth $health): self
    {
        return new self($pluginId, $health);
    }

    public function getPluginId(): string
    {
        return $this->pluginId;
    }

    public function getHealth(): PluginRequirementsHealth
    {
        return $this->health;
    }
}
