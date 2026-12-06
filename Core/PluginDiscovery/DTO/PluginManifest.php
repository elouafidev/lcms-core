<?php

declare(strict_types=1);

namespace Core\PluginDiscovery\DTO;

use Core\Contracts\PluginManifestInterface;

readonly class PluginManifest implements PluginManifestInterface
{
    /**
     * @param  array<string, string>  $author
     * @param  array<string, string>  $compatibility
     * @param  list<string>  $providers
     * @param  array<string, string>  $dependencies
     * @param  list<string>  $conflicts
     * @param  list<array{key: string, label: string, description?: ?string, group?: ?string}>  $permissions
     * @param  array{web?: ?string, api?: ?string}  $routes
     * @param array{psr-4?: array<string, string>} $autoload
     * @param  array<string, mixed>  $requirements
     * @param  array<string, mixed>  $rawAttributes
     */
    public function __construct(
        private string $id,
        private string $name,
        private string $version,
        private string $description = '',
        private array $author = [],
        private array $compatibility = [],
        private array $providers = [],
        private array $dependencies = [],
        private array $conflicts = [],
        private array $permissions = [],
        private array $routes = [],
        private array $autoload = [],
        private array $requirements = [],
        private array $rawAttributes = []
    ) {}

    /**
     * Hydrate a manifest from already-validated data (a stored snapshot or the
     * discovery cache). No validation happens here: callers must only pass
     * arrays produced by {@see toArray()} on a manifest that was validated.
     *
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data, string $fallbackId = '', string $fallbackName = '', string $fallbackVersion = ''): self
    {
        /** @var array<string, string> $author */
        $author = isset($data['author']) && is_array($data['author']) ? $data['author'] : [];

        /** @var array<string, string> $compatibility */
        $compatibility = isset($data['compatibility']) && is_array($data['compatibility']) ? $data['compatibility'] : [];

        /** @var list<string> $providers */
        $providers = isset($data['providers']) && is_array($data['providers']) ? array_values(array_filter($data['providers'], 'is_string')) : [];

        /** @var array<string, string> $dependencies */
        $dependencies = isset($data['dependencies']) && is_array($data['dependencies']) ? $data['dependencies'] : [];

        /** @var list<string> $conflicts */
        $conflicts = isset($data['conflicts']) && is_array($data['conflicts']) ? array_values(array_filter($data['conflicts'], 'is_string')) : [];

        /** @var list<array{key: string, label: string}> $permissions */
        $permissions = isset($data['permissions']) && is_array($data['permissions']) ? array_values($data['permissions']) : [];

        /** @var array{web?: ?string, api?: ?string} $routes */
        $routes = isset($data['routes']) && is_array($data['routes']) ? $data['routes'] : [];

        /** @var array{psr-4?: array<string, string>} $autoload */
        $autoload = isset($data['autoload']) && is_array($data['autoload']) ? $data['autoload'] : [];

        /** @var array<string, mixed> $requirements */
        $requirements = isset($data['requirements']) && is_array($data['requirements']) ? $data['requirements'] : [];

        return new self(
            id: isset($data['id']) && is_string($data['id']) ? $data['id'] : $fallbackId,
            name: isset($data['name']) && is_string($data['name']) ? $data['name'] : $fallbackName,
            version: isset($data['version']) && is_string($data['version']) ? $data['version'] : $fallbackVersion,
            description: isset($data['description']) && is_string($data['description']) ? $data['description'] : '',
            author: $author,
            compatibility: $compatibility,
            providers: $providers,
            dependencies: $dependencies,
            conflicts: $conflicts,
            permissions: $permissions,
            routes: $routes,
            autoload: $autoload,
            requirements: $requirements,
            rawAttributes: $data
        );
    }

    public function getId(): string
    {
        return $this->id;
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function getVersion(): string
    {
        return $this->version;
    }

    public function getDescription(): string
    {
        return $this->description;
    }

    /**
     * @return array<string, string>
     */
    public function getAuthor(): array
    {
        return $this->author;
    }

    /**
     * @return array<string, string>
     */
    public function getCompatibility(): array
    {
        return $this->compatibility;
    }

    /**
     * @return list<string>
     */
    public function getProviders(): array
    {
        return $this->providers;
    }

    /**
     * @return array<string, string>
     */
    public function getDependencies(): array
    {
        return $this->dependencies;
    }

    /**
     * @return list<string>
     */
    public function getConflicts(): array
    {
        return $this->conflicts;
    }

    /**
     * @return list<array{key: string, label: string, description?: ?string, group?: ?string}>
     */
    public function getPermissions(): array
    {
        return $this->permissions;
    }

    /**
     * @return array{web?: ?string, api?: ?string}
     */
    public function getRoutes(): array
    {
        return $this->routes;
    }

    /**
     * @return array{psr-4?: array<string, string>}
     */
    public function getAutoload(): array
    {
        return $this->autoload;
    }

    /**
     * @return array<string, mixed>
     */
    public function getRequirements(): array
    {
        return $this->requirements;
    }

    /**
     * @return array<string, string>
     */
    public function getComposerRequirements(): array
    {
        return isset($this->requirements['composer']) && is_array($this->requirements['composer'])
            ? $this->requirements['composer']
            : [];
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return array_merge($this->rawAttributes, [
            'id' => $this->id,
            'name' => $this->name,
            'version' => $this->version,
            'description' => $this->description,
            'author' => $this->author,
            'compatibility' => $this->compatibility,
            'providers' => $this->providers,
            'dependencies' => $this->dependencies,
            'conflicts' => $this->conflicts,
            'permissions' => $this->permissions,
            'routes' => $this->routes,
            'autoload' => $this->autoload,
            'requirements' => $this->requirements,
        ]);
    }
}
