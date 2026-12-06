<?php

declare(strict_types=1);

namespace Core\PluginManager;

use Core\Admin\NavigationRegistry;
use Core\Assets\PluginAssetManager;
use Core\Contracts\PluginInterface;
use Core\DependencyResolver\DependencyResolver;
use Core\DependencyResolver\Exceptions\MissingDependencyException;
use Core\DependencyResolver\VersionConstraintChecker;
use Core\Lifecycle\Exceptions\InvalidStateTransitionException;
use Core\Lifecycle\PluginMigrationManager;
use Core\Lifecycle\PluginState;
use Core\Permissions\PermissionRegistry;
use Core\Permissions\Services\PluginPermissionSynchronizer;
use Core\PluginManager\DTO\PluginRequirementsHealth;
use Core\PluginManager\Exceptions\PluginProviderException;
use Core\PluginManager\Exceptions\UnsatisfiedPluginRequirementsException;
use Core\PluginRegistry\Models\PluginRecord;
use Core\PluginRegistry\PluginRegistry;
use Core\Recovery\PluginQuarantineHandler;
use Core\Recovery\SafeModeManager;
use Core\Support\Filesystem\DirectoryRemover;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\ServiceProvider;
use InvalidArgumentException;
use PDOException;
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

    private VersionConstraintChecker $versionConstraints;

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
        ?PluginPermissionSynchronizer $permissionSynchronizer = null,
        ?VersionConstraintChecker $versionConstraints = null
    ) {
        $this->versionConstraints = $versionConstraints ?? new VersionConstraintChecker;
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
        // Lifecycle operations always read the disk, never the discovery cache.
        $this->registry->getDiscovery()->discover();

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

        // Never run the migrations of a plugin built for another Core/PHP/Laravel.
        $installHealth = $this->checkRequirementsHealth($discovered);
        if ($installHealth->hasCompatibilityIssues()) {
            throw UnsatisfiedPluginRequirementsException::forInstallation($pluginId, $installHealth);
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

        // Migrations run the plugin's own code.
        $this->registry->getDiscovery()->registerAutoload($discovered);

        try {
            // All-or-nothing: the migration manager reverts what it applied.
            $this->migrationManager->migrate($pluginId, $discovered->getPath());
        } catch (Throwable $e) {
            // Compensation (P9-T9 / ADR-0013): never leave a half-installed
            // plugin in INSTALLED state.
            $saved->delete();
            $this->registry->getDiscovery()->unregisterAutoload($discovered);
            $this->logger?->error("Installation of plugin '{$pluginId}' failed and was reverted: {$e->getMessage()}", [
                'plugin_id' => $pluginId,
                'exception' => $e,
            ]);

            throw new RuntimeException("Installation de l'extension '{$pluginId}' annulée : {$e->getMessage()}", 0, $e);
        }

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

        // Refresh the stored manifest from disk (persisted only if activation succeeds).
        $this->registry->getDiscovery()->discover();
        $onDisk = $this->registry->getDiscovered($pluginId);
        if ($onDisk !== null) {
            $record->manifest = $onDisk->getManifest()->toArray();
            $record->version = $onDisk->getManifest()->getVersion();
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

        // Preflight (P9-T9 / ADR-0013): every declared provider must be
        // loadable before the plugin is marked ACTIVE.
        $this->registerAutoload($pluginId);
        try {
            foreach ($record->getManifest()->getProviders() as $providerClass) {
                $this->assertProviderLoadable($pluginId, $providerClass);
            }
        } catch (PluginProviderException $e) {
            $this->unregisterAutoload($pluginId);

            throw $e;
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

        // The provider threw during register()/boot(): bootPlugin() quarantined
        // it. Undo what activation registered and report the exact cause.
        if ($record->state === PluginState::ERROR) {
            $this->navigationRegistry->unregisterByPlugin($pluginId);
            $this->permissionRegistry->unregisterByPlugin($pluginId);
            $this->permissionSynchronizer->revokePlugin($pluginId);
            $this->unregisterAutoload($pluginId);

            throw PluginProviderException::bootFailed($pluginId, (string) $record->error_message);
        }

        return $record;
    }

    /**
     * Check every requirement of a plugin (P8-T32, P9-T6 / ADR-0010):
     * platform compatibility (cms, php, laravel), plugin dependencies (presence,
     * activation and version), Composer packages (presence and version) and conflicts.
     */
    public function checkRequirementsHealth(string|PluginInterface $plugin): PluginRequirementsHealth
    {
        // The manifest on disk describes the code that will actually run; the copy
        // stored in the database at install time may be stale (ADR-0010).
        $pluginInstance = is_string($plugin)
            ? ($this->registry->getDiscovered($plugin) ?? $this->registry->getAll()->get($plugin))
            : ($this->registry->getDiscovered($plugin->getManifest()->getId()) ?? $plugin);

        if ($pluginInstance === null) {
            return new PluginRequirementsHealth($plugin);
        }

        $manifest = $pluginInstance->getManifest();
        $pluginId = $manifest->getId();

        return new PluginRequirementsHealth(
            pluginId: $pluginId,
            composerPackages: $this->composerRequirementsHealth($manifest->getComposerRequirements()),
            pluginDependencies: $this->pluginDependenciesHealth($manifest->getDependencies()),
            compatibility: $this->compatibilityHealth($manifest->getCompatibility()),
            conflicts: $this->conflictsHealth($pluginId, $manifest->getConflicts())
        );
    }

    /**
     * Current platform versions checked against `compatibility` constraints.
     *
     * @return array<string, string>
     */
    public function platformVersions(): array
    {
        $config = $this->app->make('config');

        return [
            'cms' => (string) $config->get('cms.version', '0.0.0'),
            'php' => PHP_MAJOR_VERSION.'.'.PHP_MINOR_VERSION.'.'.PHP_RELEASE_VERSION,
            'laravel' => $this->app->version(),
        ];
    }

    /**
     * @param  array<string, string>  $compatibility
     * @return array<string, array{constraint: string, current: ?string, checked: bool, satisfied: bool}>
     */
    private function compatibilityHealth(array $compatibility): array
    {
        $platforms = $this->platformVersions();
        $health = [];

        foreach ($compatibility as $platform => $constraint) {
            $current = $platforms[$platform] ?? null;
            $health[(string) $platform] = [
                'constraint' => (string) $constraint,
                'current' => $current,
                'checked' => $current !== null,
                'satisfied' => $current === null || $this->versionConstraints->satisfies($current, (string) $constraint),
            ];
        }

        return $health;
    }

    /**
     * @param  array<string, string>  $dependencies
     * @return array<string, array{id: string, constraint: string, plugin: ?PluginInterface, status: string, is_installed: bool, is_active: bool, installed_version: ?string}>
     */
    private function pluginDependenciesHealth(array $dependencies): array
    {
        $allPlugins = $this->registry->getAll();
        $health = [];

        foreach ($dependencies as $depId => $constraint) {
            $depId = (string) $depId;
            $constraint = (string) $constraint;
            $depPlugin = $this->registry->getDiscovered($depId) ?? $allPlugins->get($depId);
            $isInstalled = $this->registry->isInstalled($depId);
            $isActive = $this->registry->isActive($depId);
            $installedVersion = $depPlugin?->getManifest()->getVersion();

            $status = 'missing';
            if ($depPlugin !== null) {
                if (! $this->versionConstraints->satisfies((string) $installedVersion, $constraint)) {
                    $status = 'incompatible';
                } elseif ($isActive) {
                    $status = 'satisfied';
                } elseif ($isInstalled) {
                    $status = 'disabled';
                } else {
                    $status = 'available';
                }
            }

            $health[$depId] = [
                'id' => $depId,
                'constraint' => $constraint,
                'plugin' => $depPlugin,
                'status' => $status,
                'is_installed' => $isInstalled,
                'is_active' => $isActive,
                'installed_version' => $installedVersion,
            ];
        }

        return $health;
    }

    /**
     * @param  array<string, string>  $requirements
     * @return array<string, array{required_version: string, is_installed: bool, installed_version: ?string, version_satisfied: bool}>
     */
    private function composerRequirementsHealth(array $requirements): array
    {
        $health = [];

        foreach ($requirements as $package => $constraint) {
            $package = (string) $package;
            $constraint = (string) $constraint;

            if (str_starts_with($package, 'ext-')) {
                $extension = substr($package, 4);
                $isInstalled = extension_loaded($extension);
                $version = $isInstalled ? phpversion($extension) : false;
                $installedVersion = is_string($version) ? $version : null;
                $satisfied = $isInstalled && (trim($constraint) === '*'
                    || ($installedVersion !== null && $this->versionConstraints->satisfies($installedVersion, $constraint)));
            } else {
                $isInstalled = class_exists(\Composer\InstalledVersions::class) && \Composer\InstalledVersions::isInstalled($package);
                $installedVersion = $isInstalled ? \Composer\InstalledVersions::getPrettyVersion($package) : null;
                $satisfied = $isInstalled && $this->versionConstraints->isValidConstraint($constraint)
                    && \Composer\InstalledVersions::satisfies($this->versionConstraints->parser(), $package, $constraint);
            }

            $health[$package] = [
                'required_version' => $constraint,
                'is_installed' => $isInstalled,
                'installed_version' => $installedVersion,
                'version_satisfied' => $satisfied,
            ];
        }

        return $health;
    }

    /**
     * Conflicts declared by the plugin AND by active plugins against it.
     *
     * @param  list<string>  $declared
     * @return array<string, array{id: string, name: ?string, declared_by: string, is_active: bool}>
     */
    private function conflictsHealth(string $pluginId, array $declared): array
    {
        $all = $this->registry->getAll();
        $conflicts = [];

        foreach ($declared as $conflictId) {
            $conflicts[$conflictId] = [
                'id' => $conflictId,
                'name' => $all->get($conflictId)?->getManifest()->getName(),
                'declared_by' => $pluginId,
                'is_active' => $conflictId !== $pluginId && $this->registry->isActive($conflictId),
            ];
        }

        foreach ($this->registry->getActive() as $activeId => $active) {
            $activeId = (string) $activeId;
            if ($activeId === $pluginId || isset($conflicts[$activeId])) {
                continue;
            }

            $activeManifest = ($this->registry->getDiscovered($activeId) ?? $active)->getManifest();
            if (in_array($pluginId, $activeManifest->getConflicts(), true)) {
                $conflicts[$activeId] = [
                    'id' => $activeId,
                    'name' => $activeManifest->getName(),
                    'declared_by' => $activeId,
                    'is_active' => true,
                ];
            }
        }

        return $conflicts;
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

        // An inactive plugin's classes are no longer autoloadable (P9-T8 / ADR-0012).
        $this->unregisterAutoload($pluginId);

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

        // Exact diagnostics (P9-T9 / ADR-0013): an unreachable database is the
        // only case reported as such; any other failure is logged as an error
        // with its real class and message.
        try {
            if (! Schema::hasTable('cms_plugins')) {
                $this->logger?->info('PluginManager boot skipped: the cms_plugins table does not exist yet (run the migrations).');

                return;
            }
        } catch (QueryException|PDOException $e) {
            $this->logger?->warning('PluginManager boot skipped: database unreachable ('.$e->getMessage().').', ['exception' => $e]);

            return;
        }

        try {
            // Memoized / cached discovery: no disk scan per request (P9-T7).
            $this->registry->getDiscovery()->all();

            $activePlugins = $this->registry->getActive();
            $orderedPlugins = $this->dependencyResolver->resolve($activePlugins, checkMissing: false);

            foreach ($orderedPlugins as $plugin) {
                if ($plugin instanceof PluginRecord) {
                    $this->permissionRegistry->registerFromManifest($plugin->getManifest());
                    $this->bootPlugin($plugin);
                }
            }

            // Permissions are synchronized on lifecycle transitions; at boot only
            // when the active set or its declared permissions changed (P9-T7).
            $this->permissionSynchronizer->syncIfChanged($activePlugins);
        } catch (Throwable $e) {
            // Individual provider failures are quarantined in bootPlugin(); this
            // covers failures of the boot sequence itself (dependency graph,
            // registry queries, permission sync). The site keeps serving.
            $this->logger?->error(sprintf(
                'PluginManager boot aborted by %s: %s (%s:%d)',
                $e::class,
                $e->getMessage(),
                $e->getFile(),
                $e->getLine()
            ), ['exception' => $e]);
        }
    }

    /**
     * Boot a single plugin's ServiceProviders within an isolated quarantine boundary.
     */
    public function bootPlugin(PluginRecord $plugin): void
    {
        // Only booted (active) plugins get their classes autoloadable (P9-T8 / ADR-0012).
        $this->registerAutoload($plugin->id);

        $manifest = $plugin->getManifest();

        foreach ($manifest->getProviders() as $providerClass) {
            try {
                // A declared provider that cannot be loaded is an error, never
                // silently skipped (P9-T9 / ADR-0013).
                $this->assertProviderLoadable($plugin->id, $providerClass);
                $this->app->register($providerClass);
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

    /**
     * @throws PluginProviderException
     */
    private function assertProviderLoadable(string $pluginId, string $providerClass): void
    {
        if (! class_exists($providerClass)) {
            throw PluginProviderException::missing($pluginId, $providerClass);
        }

        if (! is_subclass_of($providerClass, ServiceProvider::class)) {
            throw PluginProviderException::notAServiceProvider($pluginId, $providerClass);
        }
    }

    /**
     * Make a plugin's classes autoloadable (active plugins at boot/activation,
     * and explicit operations running the plugin's own code: install, seeding).
     */
    public function registerAutoload(string $pluginId): void
    {
        $discovered = $this->registry->getDiscovered($pluginId);
        if ($discovered !== null) {
            $this->registry->getDiscovery()->registerAutoload($discovered);
        }
    }

    /**
     * Apply a new on-disk version of an installed plugin (ZIP import with
     * overwrite, P9-T9 / ADR-0013): run its pending migrations (all-or-nothing)
     * and, if it is active, refresh the stored manifest and its permissions.
     */
    public function refreshInstalled(string $pluginId): ?PluginRecord
    {
        $this->registry->getDiscovery()->discover();

        $record = $this->registry->find($pluginId);
        $discovered = $this->registry->getDiscovered($pluginId);
        if ($record === null || $discovered === null) {
            return $record;
        }

        $this->registry->getDiscovery()->registerAutoload($discovered);
        $this->migrationManager->migrate($pluginId, $discovered->getPath());

        $manifest = $discovered->getManifest();
        $record->manifest = $manifest->toArray();
        $record->version = $manifest->getVersion();
        $record->name = $manifest->getName();
        $record->save();

        if ($record->is_active) {
            $this->permissionRegistry->registerFromManifest($manifest);
            $this->permissionSynchronizer->syncPlugin($manifest);
        } else {
            $this->unregisterAutoload($pluginId);
        }

        return $record;
    }

    public function unregisterAutoload(string $pluginId): void
    {
        $discovered = $this->registry->getDiscovered($pluginId);
        if ($discovered !== null) {
            $this->registry->getDiscovery()->unregisterAutoload($discovered);
        }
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

        // Report locked / undeletable files instead of failing silently
        // (e.g. files held open on Windows) (P9-T9 / ADR-0013).
        $failures = (new DirectoryRemover)->remove($dir);
        if ($failures !== []) {
            throw new RuntimeException('Suppression incomplète du dossier de l\'extension : '.implode(', ', array_slice($failures, 0, 10)).(count($failures) > 10 ? '…' : '').'. Fermez les fichiers ouverts puis réessayez.');
        }
    }
}
