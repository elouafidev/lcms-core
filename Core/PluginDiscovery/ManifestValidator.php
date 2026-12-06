<?php

declare(strict_types=1);

namespace Core\PluginDiscovery;

use Core\DependencyResolver\VersionConstraintChecker;
use Core\PluginDiscovery\DTO\PluginManifest;
use Core\PluginDiscovery\Exceptions\InvalidManifestException;

class ManifestValidator
{
    private const ID_REGEX = '/^[a-z0-9_-]+\.[a-z0-9_-]+$/';

    /**
     * Composer package name (vendor/package) or platform extension (ext-name).
     */
    private const COMPOSER_PACKAGE_REGEX = '/^(?:[a-z0-9]([_.-]?[a-z0-9]+)*\/[a-z0-9](([_.]|-{1,2})?[a-z0-9]+)*|ext-[a-z0-9_]+)$/';

    private readonly VersionConstraintChecker $constraints;

    public function __construct(?VersionConstraintChecker $constraints = null)
    {
        $this->constraints = $constraints ?? new VersionConstraintChecker;
    }

    private const SEMVER_REGEX = '/^(0|[1-9]\d*)\.(0|[1-9]\d*)\.(0|[1-9]\d*)(?:-((?:0|[1-9]\d*|\d*[a-zA-Z-][0-9a-zA-Z-]*)(?:\.(?:0|[1-9]\d*|\d*[a-zA-Z-][0-9a-zA-Z-]*))*))?(?:\+([0-9a-zA-Z-]+(?:\.[0-9a-zA-Z-]+)*))?$/';

    /**
     * Validate a manifest JSON file from disk.
     */
    public function validateFile(string $filePath): PluginManifest
    {
        if (! file_exists($filePath) || ! is_readable($filePath)) {
            throw new InvalidManifestException("Cannot read manifest file at '{$filePath}'.");
        }

        $content = file_get_contents($filePath);
        if ($content === false) {
            throw new InvalidManifestException("Failed to read manifest file contents at '{$filePath}'.");
        }

        return $this->validate($content);
    }

    /**
     * Validate a raw JSON string or pre-parsed array.
     *
     * @param  string|array<string, mixed>  $data
     */
    public function validate(string|array $data): PluginManifest
    {
        if (is_string($data)) {
            /** @var array<string, mixed>|null $parsed */
            $parsed = json_decode($data, true);
            if (json_last_error() !== JSON_ERROR_NONE || ! is_array($parsed)) {
                throw InvalidManifestException::malformedJson(json_last_error_msg());
            }
            $data = $parsed;
        }

        $this->assertRequiredFields($data);

        $id = (string) $data['id'];
        $name = (string) $data['name'];
        $version = (string) $data['version'];

        $this->assertIdentifier($id);
        $this->assertVersion($version);

        $description = isset($data['description']) && is_string($data['description']) ? $data['description'] : '';

        /** @var array<string, string> $author */
        $author = isset($data['author']) && is_array($data['author']) ? $data['author'] : [];

        $compatibility = $this->constraintMap($data, 'compatibility');

        /** @var list<string> $providers */
        $providers = isset($data['providers']) && is_array($data['providers']) ? array_values(array_filter($data['providers'], 'is_string')) : [];

        $dependencies = $this->constraintMap($data, 'dependencies');
        foreach (array_keys($dependencies) as $dependencyId) {
            if ($dependencyId === $id || ! preg_match(self::ID_REGEX, $dependencyId)) {
                throw InvalidManifestException::invalidReference('dependencies', $dependencyId);
            }
        }

        $conflicts = $this->conflictList($data, $id);

        // Optional integrations (P9-T8 / ADR-0012): never enforced, only validated and displayed.
        $suggests = $this->constraintMap($data, 'suggests');
        foreach (array_keys($suggests) as $suggestedId) {
            if ($suggestedId === $id || ! preg_match(self::ID_REGEX, $suggestedId)) {
                throw InvalidManifestException::invalidReference('suggests', $suggestedId);
            }
        }
        if (array_key_exists('suggests', $data)) {
            $data['suggests'] = $suggests;
        }

        /** @var list<array{key: string, label: string, description?: ?string, group?: ?string}> $permissions */
        $permissions = isset($data['permissions']) && is_array($data['permissions']) ? array_values($data['permissions']) : [];

        /** @var array{web?: ?string, api?: ?string} $routes */
        $routes = isset($data['routes']) && is_array($data['routes']) ? $data['routes'] : [];

        /** @var array{psr-4?: array<string, string>} $autoload */
        $autoload = isset($data['autoload']) && is_array($data['autoload']) ? $data['autoload'] : [];

        /** @var array<string, mixed> $requirements */
        $requirements = isset($data['requirements']) && is_array($data['requirements']) ? $data['requirements'] : [];
        if (array_key_exists('composer', $requirements)) {
            $composer = $this->constraintMap($requirements, 'composer', 'requirements.composer');
            foreach (array_keys($composer) as $package) {
                if (! preg_match(self::COMPOSER_PACKAGE_REGEX, $package)) {
                    throw InvalidManifestException::invalidReference('requirements.composer', $package);
                }
            }
            $requirements['composer'] = $composer;
        }

        $this->assertSecurityPathIntegrity($routes, $autoload);
        $this->assertProvidersMatchAutoload($providers, $autoload);

        return new PluginManifest(
            id: $id,
            name: $name,
            version: $version,
            description: $description,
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

    /**
     * A plugin that declares PSR-4 autoloading must ship its providers under
     * one of those prefixes (P9-T9 / ADR-0013): a provider outside it could not
     * be loaded once autoloading is limited to active plugins.
     *
     * @param  list<string>  $providers
     * @param  array{psr-4?: array<string, string>}  $autoload
     */
    private function assertProvidersMatchAutoload(array $providers, array $autoload): void
    {
        $prefixes = array_map(
            static fn (string $prefix): string => trim($prefix, '\\').'\\',
            array_keys($autoload['psr-4'] ?? [])
        );

        if ($prefixes === []) {
            return;
        }

        foreach ($providers as $provider) {
            $normalized = ltrim($provider, '\\');
            $covered = false;
            foreach ($prefixes as $prefix) {
                if (str_starts_with($normalized, $prefix)) {
                    $covered = true;
                    break;
                }
            }

            if (! $covered) {
                throw InvalidManifestException::providerOutsideAutoload($provider);
            }
        }
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function assertRequiredFields(array $data): void
    {
        $required = ['id', 'name', 'version'];
        foreach ($required as $field) {
            if (! array_key_exists($field, $data) || ! is_string($data[$field]) || trim($data[$field]) === '') {
                throw InvalidManifestException::missingRequiredField($field);
            }
        }
    }

    /**
     * Read an optional "name => Composer constraint" object and validate every constraint.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, string>
     */
    private function constraintMap(array $data, string $field, ?string $label = null): array
    {
        $label ??= $field;

        if (! array_key_exists($field, $data) || $data[$field] === null || $data[$field] === []) {
            return [];
        }

        if (! is_array($data[$field]) || array_is_list($data[$field])) {
            throw InvalidManifestException::invalidFieldType($label, 'object');
        }

        $map = [];
        foreach ($data[$field] as $name => $constraint) {
            if (! is_string($constraint) || ! $this->constraints->isValidConstraint($constraint)) {
                throw InvalidManifestException::invalidConstraint("{$label}.{$name}", is_scalar($constraint) ? (string) $constraint : gettype($constraint));
            }

            $map[(string) $name] = $constraint;
        }

        return $map;
    }

    /**
     * @param  array<string, mixed>  $data
     * @return list<string>
     */
    private function conflictList(array $data, string $selfId): array
    {
        if (! array_key_exists('conflicts', $data) || $data['conflicts'] === null) {
            return [];
        }

        if (! is_array($data['conflicts']) || ! array_is_list($data['conflicts'])) {
            throw InvalidManifestException::invalidFieldType('conflicts', 'array of plugin identifiers');
        }

        $conflicts = [];
        foreach ($data['conflicts'] as $conflictId) {
            if (! is_string($conflictId) || $conflictId === $selfId || ! preg_match(self::ID_REGEX, $conflictId)) {
                throw InvalidManifestException::invalidReference('conflicts', is_scalar($conflictId) ? (string) $conflictId : gettype($conflictId));
            }

            $conflicts[] = $conflictId;
        }

        return array_values(array_unique($conflicts));
    }

    private function assertIdentifier(string $id): void
    {
        if (! preg_match(self::ID_REGEX, $id)) {
            throw InvalidManifestException::invalidIdentifier($id);
        }
    }

    private function assertVersion(string $version): void
    {
        if (! preg_match(self::SEMVER_REGEX, $version)) {
            throw InvalidManifestException::invalidVersion($version);
        }
    }

    /**
     * Ensure all declared file and directory paths do not attempt directory traversal or absolute path escape.
     *
     * @param  array{web?: ?string, api?: ?string}  $routes
     * @param array{psr-4?: array<string, string>} $autoload
     */
    private function assertSecurityPathIntegrity(array $routes, array $autoload): void
    {
        $pathsToCheck = [];

        foreach ($routes as $routePath) {
            if (is_string($routePath) && trim($routePath) !== '') {
                $pathsToCheck[] = $routePath;
            }
        }

        if (isset($autoload['psr-4'])) {
            foreach ($autoload['psr-4'] as $dirPath) {
                if (trim($dirPath) !== '') {
                    $pathsToCheck[] = $dirPath;
                }
            }
        }

        foreach ($pathsToCheck as $path) {
            $this->validateSafePath($path);
        }
    }

    private function validateSafePath(string $path): void
    {
        $normalized = str_replace('\\', '/', $path);

        // Check for directory traversal sequences
        if (str_contains($normalized, '..')) {
            throw InvalidManifestException::pathTraversalDetected($path);
        }

        // Check for absolute path (UNIX style /path or Windows style C:/path or //server)
        if (str_starts_with($normalized, '/') || preg_match('/^[a-zA-Z]:\//', $normalized)) {
            throw InvalidManifestException::absolutePathNotAllowed($path);
        }
    }
}
