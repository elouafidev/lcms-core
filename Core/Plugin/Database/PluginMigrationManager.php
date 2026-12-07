<?php

declare(strict_types=1);

namespace Core\Plugin\Database;

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Psr\Log\LoggerInterface;
use RuntimeException;
use Throwable;

class PluginMigrationManager
{
    private const TABLE_NAME = 'cms_plugin_migrations';

    /**
     * @var array<string, Migration>
     */
    private array $instances = [];

    public function __construct(
        private readonly ?LoggerInterface $logger = null
    ) {}

    /**
     * Run all pending migrations for a given plugin.
     *
     * @return list<string> Applied migration filenames
     */
    public function migrate(string $pluginId, string $pluginPath): array
    {
        $this->ensureTrackingTableExists();

        $migrationsDir = rtrim(str_replace('\\', '/', $pluginPath), '/').'/database/migrations';
        if (! is_dir($migrationsDir)) {
            return [];
        }

        $allFiles = glob($migrationsDir.'/*.php') ?: [];
        sort($allFiles);

        $ran = $this->getRanMigrations($pluginId);
        $nextBatch = $this->getNextBatchNumber($pluginId);
        $applied = [];

        foreach ($allFiles as $file) {
            $filename = basename($file);
            if (in_array($filename, $ran, true)) {
                continue;
            }

            $migration = $this->resolveMigrationInstance($file);
            if (! method_exists($migration, 'up')) {
                throw new RuntimeException("Migration file '{$filename}' in plugin '{$pluginId}' does not define an up() method.");
            }

            try {
                $migration->up();

                DB::table(self::TABLE_NAME)->insert([
                    'plugin_id' => $pluginId,
                    'migration' => $filename,
                    'batch' => $nextBatch,
                    'created_at' => now(),
                ]);

                $applied[] = $filename;
            } catch (Throwable $e) {
                // All-or-nothing per call (P9-T9 / ADR-0013): undo the migrations
                // this call already applied, newest first. DDL is not
                // transactional on every driver, so this is a compensation.
                $notReverted = $this->compensate($pluginId, $migrationsDir, $applied);

                $message = "Failed executing migration '{$filename}' for plugin '{$pluginId}': ".$e->getMessage();
                if ($applied !== []) {
                    $message .= $notReverted === []
                        ? ' (rolled back: '.implode(', ', array_reverse($applied)).')'
                        : ' (could NOT roll back: '.implode(', ', $notReverted).'; manual check required)';
                }

                throw new RuntimeException($message, (int) $e->getCode(), $e);
            }
        }

        return $applied;
    }

    /**
     * Revert the given migrations (applied by the current call), newest first.
     *
     * @param  list<string>  $applied
     * @return list<string> migrations that could not be reverted
     */
    private function compensate(string $pluginId, string $migrationsDir, array $applied): array
    {
        $notReverted = [];

        foreach (array_reverse($applied) as $filename) {
            try {
                $migration = $this->resolveMigrationInstance($migrationsDir.'/'.$filename);
                if (method_exists($migration, 'down')) {
                    $migration->down();
                }

                DB::table(self::TABLE_NAME)
                    ->where('plugin_id', $pluginId)
                    ->where('migration', $filename)
                    ->delete();
            } catch (Throwable $rollbackError) {
                $notReverted[] = $filename;
                $this->logger?->critical("Plugin [{$pluginId}] migration [{$filename}] could not be rolled back after a failed install: {$rollbackError->getMessage()}", [
                    'plugin_id' => $pluginId,
                    'migration' => $filename,
                    'exception' => $rollbackError,
                ]);
            }
        }

        return $notReverted;
    }

    /**
     * Rollback migrations for a given plugin (used during full uninstallation with data purge).
     *
     * @return list<string> Rolled back migration filenames
     */
    public function rollback(string $pluginId, string $pluginPath): array
    {
        $this->ensureTrackingTableExists();

        $migrationsDir = rtrim(str_replace('\\', '/', $pluginPath), '/').'/database/migrations';

        /** @var list<object{id: int, migration: string, batch: int}> $records */
        $records = DB::table(self::TABLE_NAME)
            ->where('plugin_id', $pluginId)
            ->orderBy('batch', 'desc')
            ->orderBy('id', 'desc')
            ->get(['id', 'migration', 'batch'])
            ->all();

        $rolledBack = [];

        foreach ($records as $record) {
            $filePath = $migrationsDir.'/'.$record->migration;

            if (file_exists($filePath)) {
                $migration = $this->resolveMigrationInstance($filePath);
                if (method_exists($migration, 'down')) {
                    $migration->down();
                }
            }

            DB::table(self::TABLE_NAME)->where('id', $record->id)->delete();
            $rolledBack[] = $record->migration;
        }

        return $rolledBack;
    }

    /**
     * Get all migration filenames already executed for a plugin.
     *
     * @return list<string>
     */
    public function getRanMigrations(string $pluginId): array
    {
        if (! Schema::hasTable(self::TABLE_NAME)) {
            return [];
        }

        /** @var list<string> $migrations */
        $migrations = DB::table(self::TABLE_NAME)
            ->where('plugin_id', $pluginId)
            ->pluck('migration')
            ->all();

        return $migrations;
    }

    private function getNextBatchNumber(string $pluginId): int
    {
        $max = DB::table(self::TABLE_NAME)
            ->where('plugin_id', $pluginId)
            ->max('batch');

        return $max !== null ? ((int) $max) + 1 : 1;
    }

    private function ensureTrackingTableExists(): void
    {
        if (! Schema::hasTable(self::TABLE_NAME)) {
            Schema::create(self::TABLE_NAME, function ($table): void {
                $table->id();
                $table->string('plugin_id')->index();
                $table->string('migration');
                $table->integer('batch');
                $table->timestamp('created_at')->useCurrent();
                $table->unique(['plugin_id', 'migration']);
            });
        }
    }

    private function resolveMigrationInstance(string $filePath): Migration
    {
        // A file declaring a named class cannot be required twice in one
        // process (e.g. migrate then compensate): reuse the first instance.
        $key = str_replace('\\', '/', $filePath);
        if (isset($this->instances[$key])) {
            return $this->instances[$key];
        }

        return $this->instances[$key] = $this->loadMigrationInstance($filePath);
    }

    private function loadMigrationInstance(string $filePath): Migration
    {
        $declaredClassesBefore = get_declared_classes();

        /** @var mixed $instance */
        $instance = require $filePath;

        if ($instance instanceof Migration) {
            return $instance;
        }

        $declaredClassesAfter = get_declared_classes();
        $diff = array_diff($declaredClassesAfter, $declaredClassesBefore);

        foreach ($diff as $className) {
            if (is_subclass_of($className, Migration::class)) {
                return new $className;
            }
        }

        throw new RuntimeException("Could not resolve Migration instance from file '{$filePath}'.");
    }
}
