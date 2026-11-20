<?php

declare(strict_types=1);

namespace Core\PluginManager;

use Core\Admin\NavigationRegistry;
use Core\Assets\PluginAssetManager;
use Core\Contracts\PluginInterface;
use Core\DependencyResolver\DependencyResolver;
use Core\DependencyResolver\Exceptions\MissingDependencyException;
use Core\Lifecycle\Exceptions\InvalidStateTransitionException;
use Core\Lifecycle\PluginMigrationManager;
use Core\Lifecycle\PluginState;
use Core\Permissions\PermissionRegistry;
use Core\Permissions\Services\PluginPermissionSynchronizer;
use Core\PluginManager\DTO\PluginRequirementsHealth;
use Core\PluginManager\Exceptions\UnsatisfiedPluginRequirementsException;
use Core\PluginRegistry\Models\PluginRecord;
use Core\PluginRegistry\PluginRegistry;
use Core\Recovery\PluginQuarantineHandler;
use Core\Recovery\SafeModeManager;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;
use Psr\Log\LoggerInterface;
use RuntimeException;
use Throwable;

class PluginManager
{
    private DependencyResolver $dependencyResolver;

    private SafeModeManager $safeModeManager;

    private PluginQuarantineHandler $quarantineHandler;

    private NavigationRegistry $navigationRegistry;

    private PermissionRegistry $permissionRegistry;

    private PluginPermissionSynchronizer $permissionSynchronizer;

    private PluginAssetManager $assetManager;

    public function __construct(
        private PluginRegistry $registry,
        private PluginMigrationManager $migrationManager,
        private Application $app,
        private ?LoggerInterface $logger = null,
        ?DependencyResolver $dependencyResolver = null,
        ?SafeModeManager $safeModeManager = null,
        ?PluginQuarantineHandler $quarantineHandler = null,
        ?NavigationRegistry $navigationRegistry = null,
        ?PermissionRegistry $permissionRegistry = null,
        ?PluginAssetManager $assetManager = null,
        ?PluginPermissionSynchronizer $permissionSynchronizer = null
    ) {
        $this->dependencyResolver = $dependencyResolver ?? new DependencyResolver;
        $this->safeModeManager = $safeModeManager ?? new SafeModeManager;
        $this->quarantineHandler = $quarantineHandler ?? new PluginQuarantineHandler($this->registry, $this->logger);
        $this->navigationRegistry = $navigationRegistry ?? new NavigationRegistry($this->registry);
        $this->permissionRegistry = $permissionRegistry ?? new PermissionRegistry;
        $this->permissionSynchronizer = $permissionSynchronizer ?? new PluginPermissionSynchronizer($this->registry, $this->logger);
        $this->assetManager = $assetManager ?? new PluginAssetManager;
    }

    /**
     * Install a discovered plugin and execute its isolated database migrations.
     */
    public function install(string $pluginId): PluginRecord
    {
        $existing = $this->registry->find($pluginId);
        $discovered = $this->registry->getDiscovered($pluginId);

        if ($existing !== null) {
            $path = $discovered !== null ? $discovered->getPath() : $existing->getPath();
            $this->migrationManager->migrate($pluginId, $path);

            return $existing;
        }

        if ($discovered === null) {
            throw new RuntimeException("Cannot install plugin '{$pluginId}': Not found on disk.");
        }

        $manifest = $discovered->getManifest();

        $record = new PluginRecord([
            'id' => $manifest->getId(),
            'name' => $manifest->getName(),
            'version' => $manifest->getVersion(),
            'state' => PluginState::INSTALLED,
            'is_active' => false,
            'manifest' => $manifest->toArray(),
            'error_message' => null,
        ]);

        $saved = $this->registry->save($record);

        // Execute plugin migrations
        $this->migrationManager->migrate($pluginId, $discovered->getPath());

        return $saved;
    }

    /**
     * Activate an installed or disabled plugin.
     */
    public function activate(string $pluginId): PluginRecord
    {
        $record = $this->registry->find($pluginId);
        if ($record === null) {
            throw new RuntimeException("Cannot activate plugin '{$pluginId}': Plugin is not installed.");
        }

        if (! $record->state->canTransitionTo(PluginState::ACTIVE)) {
            throw InvalidStateTransitionException::forbidden($pluginId, $record->state->value, PluginState::ACTIVE->value);
        }

        // Validate dependencies and verify absence of circular dependency loops
        $candidates = $this->registry->getActive()->all();
        $candidates[$pluginId] = $record;

        $toProcess = [$pluginId];
        $visited = [];

        while (! empty($toProcess)) {
            $currentId = array_shift($toProcess);
            if (isset($visited[$currentId])) {
                continue;
            }
            $visited[$currentId] = true;

            $currentPlugin = $candidates[$currentId] ?? $this->registry->find($currentId) ?? $this->registry->getDiscovered($currentId);
            if ($currentPlugin !== null) {
                $candidates[$currentId] = $currentPlugin;
                foreach (array_keys($currentPlugin->getManifest()->getDependencies()) as $depId) {
                    if (! isset($visited[$depId])) {
                        $toProcess[] = $depId;
                    }
                }
            }
        }

        try {
            $this->dependencyResolver->resolve($candidates, checkMissing: true);
        } catch (MissingDependencyException) {
            $health = $this->checkRequirementsHealth($record);
            throw UnsatisfiedPluginRequirementsException::forPlugin($pluginId, $health);
        }

        // Validate Composer packages and dependent plugins requirements
        $health = $this->checkRequirementsHealth($record);
        if (! $health->isSatisfied()) {
            throw UnsatisfiedPluginRequirementsException::forPlugin($pluginId, $health);
        }

        $record->state = PluginState::ACTIVE;
        $record->is_active = true;
        $record->error_message = null;
        $record->save();

        $this->permissionRegistry->registerFromManifest($record->getManifest());
        $this->permissionSynchronizer->syncPlugin($record->getManifest());

        $discovered = $this->registry->getDiscovered($pluginId);
        $pluginPath = $discovered !== null ? $discovered->getPath() : $record->getPath();
        $this->assetManager->publish($pluginId, $pluginPath);

        $this->registry->getDiscovery()->discover();
        $this->bootPlugin($record);

        return $record;
    }

    /**
     * Check whether all requirements (Composer packages and dependent plugins) for a plugin are satisfied.
     */
    public function checkRequirementsHealth(string|PluginInterface $plugin): PluginRequirementsHealth
    {
        $pluginInstance = is_string($plugin)
            ? ($this->registry->getAll()->get($plugin) ?? $this->registry->getDiscovered($plugin))
            : $plugin;

        if ($pluginInstance === null) {
            return new PluginRequirementsHealth($plugin);
        }

        $manifest = $pluginInstance->getManifest();
        $pluginId = $manifest->getId();

        // 1. Composer Requirements
        $composerPackages = [];
        $composerReqs = $manifest->getComposerRequirements();

        foreach ($composerReqs as $pkg => $constraint) {
            $isInstalled = false;
            if (class_exists(\Composer\InstalledVersions::class)) {
                $isInstalled = \Composer\InstalledVersions::isInstalled((string) $pkg);
            }

            $composerPackages[(string) $pkg] = [
                'required_version' => (string) $constraint,
                'is_installed' => $isInstalled,
            ];
        }

        // 2. Plugin Dependencies
        $allPlugins = $this->registry->getAll();
        $pluginDependencies = [];

        foreach ($manifest->getDependencies() as $depId => $constraint) {
            $depPlugin = $allPlugins->get($depId);
            $isInstalled = $this->registry->isInstalled($depId);
            $isActive = $this->registry->isActive($depId);

            $status = 'missing';
            if ($depPlugin !== null) {
                if ($isActive) {
                    $status = 'satisfied';
                } elseif ($isInstalled) {
                    $status = 'disabled';
                } else {
                    $status = 'available';
                }
            }

            $pluginDependencies[$depId] = [
                'id' => $depId,
                'constraint' => (string) $constraint,
                'plugin' => $depPlugin,
                'status' => $status,
                'is_installed' => $isInstalled,
                'is_active' => $isActive,
            ];
        }

        return new PluginRequirementsHealth(
            pluginId: $pluginId,
            composerPackages: $composerPackages,
            pluginDependencies: $pluginDependencies
        );
    }

    /**
     * Find plugins that declare a dependency on the given plugin ID.
     *
     * @return array<string, PluginInterface>
     */
    public function getDependents(string $pluginId, bool $onlyActive = true): array
    {
        $dependents = [];
        $candidates = $onlyActive ? $this->registry->getActive()->all() : $this->registry->getAll();

        foreach ($candidates as $candidate) {
            $manifest = $candidate->getManifest();
            if ($manifest->getId() === $pluginId) {
                continue;
            }

            $deps = $manifest->getDependencies();
            if (isset($deps[$pluginId])) {
                $dependents[$manifest->getId()] = $candidate;
            }
        }

        return $dependents;
    }

    /**
     * Deactivate an active plugin.
     */
    public function deactivate(string $pluginId, bool $force = false): PluginRecord
    {
        $record = $this->registry->find($pluginId);
        if ($record === null) {
            throw new RuntimeException("Cannot deactivate plugin '{$pluginId}': Plugin is not installed.");
        }

        if (! $force) {
            $activeDependents = $this->getDependents($pluginId, onlyActive: true);
            if (! empty($activeDependents)) {
                $names = implode(', ', array_map(fn ($p) => $p->getManifest()->getName()." ({$p->getManifest()->getId()})", $activeDependents));
                throw new InvalidArgumentException("Impossible de désactiver '{$pluginId}' : les extensions actives suivantes en dépendent : {$names}.");
            }
        }

        if (! $record->state->canTransitionTo(PluginState::DISABLED)) {
            throw InvalidStateTransitionException::forbidden($pluginId, $record->state->value, PluginState::DISABLED->value);
        }

        $record->state = PluginState::DISABLED;
        $record->is_active = false;
        $record->save();

        $this->navigationRegistry->unregisterByPlugin($pluginId);
        $this->permissionRegistry->unregisterByPlugin($pluginId);
        $this->permissionSynchronizer->revokePlugin($pluginId);

        return $record;
    }

    /**
     * Check whether Emergency Safe Mode is active (via file flag or configuration).
     */
    public function isSafeMode(): bool
    {
        return $this->safeModeManager->isEnabled();
    }

    public function getSafeModeManager(): SafeModeManager
    {
        return $this->safeModeManager;
    }

    public function getQuarantineHandler(): PluginQuarantineHandler
    {
        return $this->quarantineHandler;
    }

    public function getNavigationRegistry(): NavigationRegistry
    {
        return $this->navigationRegistry;
    }

    public function getPermissionRegistry(): PermissionRegistry
    {
        return $this->permissionRegistry;
    }

    public function getRegistry(): PluginRegistry
    {
        return $this->registry;
    }

    public function getDependencyResolver(): DependencyResolver
    {
        return $this->dependencyResolver;
    }

    public function getAssetManager(): PluginAssetManager
    {
        return $this->assetManager;
    }

    /**
     * Boot all active plugins at application startup.
     */
    public function boot(): void
    {
        // Emergency Safe Mode bypasses all plugins
        if ($this->safeModeManager->isEnabled()) {
            $this->logger?->info('Emergency Safe Mode active: Skipping third-party plugin boot.');

            return;
        }

        try {
            if (! Schema::hasTable('cms_plugins')) {
                return;
            }

            $this->registry->getDiscovery()->discover();

            $activePlugins = $this->registry->getActive();
            $orderedPlugins = $this->dependencyResolver->resolve($activePlugins, checkMissing: false);

            foreach ($orderedPlugins as $plugin) {
                if ($plugin instanceof PluginRecord) {
                    $this->permissionRegistry->registerFromManifest($plugin->getManifest());
                    $this->bootPlugin($plugin);
                }
            }

            $this->permissionSynchronizer->syncAllActive();
        } catch (Throwable $e) {
            $this->logger?->warning('PluginManager boot skipped: Database not ready or unreachable ('.$e->getMessage().').');
        }
    }

    /**
     * Boot a single plugin's ServiceProviders within an isolated quarantine boundary.
     */
    public function bootPlugin(PluginRecord $plugin): void
    {
        $manifest = $plugin->getManifest();

        foreach ($manifest->getProviders() as $providerClass) {
            try {
                if (class_exists($providerClass)) {
                    $this->app->register($providerClass);
                }
            } catch (Throwable $e) {
                $this->quarantineHandler->quarantine($plugin, $e, $providerClass);

                break;
            }
        }
    }

    /**
     * Uninstall a plugin, optionally purging its database tables.
     */
    public function uninstall(string $pluginId, bool $purgeData = false, bool $force = false): void
    {
        $record = $this->registry->find($pluginId);
        if ($record === null) {
            return;
        }

        if (! $force) {
            $activeDependents = $this->getDependents($pluginId, onlyActive: true);
            if (! empty($activeDependents)) {
                $names = implode(', ', array_map(fn ($p) => $p->getManifest()->getName()." ({$p->getManifest()->getId()})", $activeDependents));
                throw new InvalidArgumentException("Impossible de désinstaller '{$pluginId}' : les extensions actives suivantes en dépendent : {$names}.");
            }
        }

        if ($record->is_active) {
            $this->deactivate($pluginId, force: true);
        }

        $this->navigationRegistry->unregisterByPlugin($pluginId);
        $this->permissionRegistry->unregisterByPlugin($pluginId);
        $this->permissionSynchronizer->revokePlugin($pluginId);

        if ($purgeData) {
            $discovered = $this->registry->getDiscovered($pluginId);
            $path = $discovered !== null ? $discovered->getPath() : $record->getPath();
            $this->migrationManager->rollback($pluginId, $path);
            $this->assetManager->clean($pluginId);
        }

        $record->delete();
    }

    /**
     * Delete an uninstalled plugin completely from the filesystem.
     *
     * @throws InvalidArgumentException|RuntimeException
     */
    public function delete(string $pluginId): void
    {
        if ($this->registry->isInstalled($pluginId)) {
            throw new InvalidArgumentException("Impossible de supprimer l'extension '{$pluginId}' car elle est encore installée. Veuillez la désinstaller au préalable.");
        }

        $discovered = $this->registry->getDiscovered($pluginId);
        $path = $discovered !== null ? $discovered->getPath() : null;

        if ($path === null) {
            $pluginsBasePath = (string) config('cms.plugins.path', base_path('Plugins'));
            $candidatePath = $pluginsBasePath.DIRECTORY_SEPARATOR.$pluginId;
            if (is_dir($candidatePath)) {
                $path = $candidatePath;
            }
        }

        if ($path === null || ! is_dir($path)) {
            throw new RuntimeException("Dossier introuvable sur le disque pour l'extension '{$pluginId}'.");
        }

        $pluginsBasePath = realpath((string) config('cms.plugins.path', base_path('Plugins')));
        $realPath = realpath($path);

        if ($realPath === false || $pluginsBasePath === false || ! str_starts_with($realPath, $pluginsBasePath.DIRECTORY_SEPARATOR)) {
            throw new RuntimeException("Chemin non autorisé ou en dehors du répertoire des plugins pour '{$pluginId}'.");
        }

        $this->deleteDirectoryRecursively($realPath);
        $this->assetManager->clean($pluginId);
        $this->permissionSynchronizer->revokePlugin($pluginId);

        $this->registry->getDiscovery()->discover();

        $this->logger?->info("Plugin '{$pluginId}' supprimé définitivement du système de fichiers.");
    }

    public function getPermissionSynchronizer(): PluginPermissionSynchronizer
    {
        return $this->permissionSynchronizer;
    }

    private function deleteDirectoryRecursively(string $dir): void
    {
        if (! is_dir($dir)) {
            return;
        }

        $files = array_diff(scandir($dir) ?: [], ['.', '..']);
        foreach ($files as $file) {
            $path = $dir.DIRECTORY_SEPARATOR.$file;
            if (is_dir($path)) {
                $this->deleteDirectoryRecursively($path);
            } else {
                @chmod($path, 0777);
                unlink($path);
            }
        }

        @chmod($dir, 0777);
        rmdir($dir);
    }
}
