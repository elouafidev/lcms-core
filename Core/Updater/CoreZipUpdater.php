<?php

declare(strict_types=1);

namespace Core\Updater;

use Core\Audit\AuditLogger;
use Core\Auth\Models\User;
use Core\Updater\Backup\BackupService;
use Core\Updater\Backup\DatabaseBackupService;
use Core\Updater\Backup\DatabaseSnapshot;
use Core\Updater\Exceptions\DatabaseBackupException;
use Core\Updater\Exceptions\InvalidUpdatePackageException;
use Core\Updater\Models\UpdateHistory;
use Core\Updater\Package\UpdatePackage;
use Core\Updater\Package\UpdatePackageVerifier;
use Illuminate\Contracts\Config\Repository as ConfigRepository;
use Illuminate\Contracts\Console\Kernel as ConsoleKernel;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Database\DatabaseManager;
use Illuminate\Filesystem\Filesystem;
use Psr\Log\LoggerInterface;
use RuntimeException;
use Throwable;

/**
 * Applies signed Core update packages (P9-T5, ADR-0009).
 *
 * Phases:
 *  1. verify   — signature, hashes, versions, archive safety (no change made);
 *  2. prepare  — maintenance mode, database snapshot, file pre-images (no change made);
 *  3. apply    — copy files, run migrations, clear caches;
 *  4. on error — restore the database (snapshot, else roll back the update's
 *                migration batches), then restore files and remove created ones.
 */
class CoreZipUpdater
{
    public const STATUS_PENDING = 'PENDING';

    public const STATUS_SUCCESS = 'SUCCESS';

    public const STATUS_ROLLED_BACK = 'ROLLED_BACK';

    public const STATUS_ROLLBACK_FAILED = 'ROLLBACK_FAILED';

    private string $targetBasePath;

    public function __construct(
        private readonly BackupService $backupService,
        private readonly AuditLogger $auditLogger,
        private readonly UpdatePackageVerifier $verifier,
        private readonly DatabaseBackupService $databaseBackup,
        private readonly ConsoleKernel $artisan,
        private readonly Application $app,
        private readonly ConfigRepository $config,
        private readonly DatabaseManager $db,
        private readonly Filesystem $files,
        private readonly LoggerInterface $logger,
        ?string $targetBasePath = null
    ) {
        $this->targetBasePath = $targetBasePath ?? base_path();
    }

    public function setTargetBasePath(string $path): self
    {
        $this->targetBasePath = $path;

        return $this;
    }

    public function getTargetBasePath(): string
    {
        return $this->targetBasePath;
    }

    /**
     * Whether at least one trusted signing key is configured.
     */
    public function hasTrustedKeys(): bool
    {
        $keys = $this->config->get('cms.updates.public_keys', []);

        return is_array($keys) && $keys !== [];
    }

    /**
     * Apply a signed update package.
     *
     * @return array{success: bool, from_version: string, to_version: string, backup_path: string}
     */
    public function updateFromZip(string $zipFilePath, ?User $user = null): array
    {
        $currentVersion = (string) $this->config->get('cms.version', '2.1.0');

        // 1. Verify (nothing is modified on failure).
        try {
            $package = $this->verifier->verifyAndExtract($zipFilePath, $currentVersion, storage_path('app/cms-updates-temp'));
        } catch (InvalidUpdatePackageException $e) {
            $this->audit('core.update.rejected', null, ['version' => $currentVersion], ['reason' => $e->getMessage()], $user);

            throw $e;
        }

        $maintenance = $this->app->maintenanceMode();
        $enabledMaintenance = false;

        try {
            // 2. Prepare (still nothing modified).
            if (! $maintenance->active()) {
                $maintenance->activate([
                    'except' => [],
                    'redirect' => null,
                    'retry' => 60,
                    'refresh' => null,
                    'secret' => null,
                    'status' => 503,
                    'template' => null,
                ]);
                $enabledMaintenance = true;
            }

            try {
                [$dbSnapshot, $dbNote] = $this->snapshotDatabase($currentVersion);
                $backupPath = $this->backupService->createBackup($currentVersion, $package->paths());
                $batchBefore = $this->currentMigrationBatch();
            } catch (Throwable $e) {
                $this->audit('core.update.aborted', null, ['version' => $currentVersion], [
                    'version' => $package->version,
                    'reason' => $e->getMessage(),
                ], $user);

                throw $e;
            }

            /** @var UpdateHistory $history */
            $history = UpdateHistory::create([
                'from_version' => $currentVersion,
                'to_version' => $package->version,
                'status' => self::STATUS_PENDING,
                'log' => "Début de la mise à jour de {$currentVersion} vers {$package->version} (clé {$package->signingKeyFingerprint}).\n{$dbNote}",
                'backup_path' => $backupPath,
                'user_id' => $user?->id,
                'created_at' => now(),
            ]);

            // 3. Apply.
            try {
                $this->copyPackageFiles($package);
                $migrationLog = $this->runArtisan('migrate', ['--force' => true] + $this->migrationPathOptions());
                $cacheLog = $this->runArtisan('optimize:clear');
            } catch (Throwable $e) {
                $this->rollback($e, $history, $package, $backupPath, $dbSnapshot, $batchBefore, $currentVersion, $user);
            }

            $history->status = self::STATUS_SUCCESS;
            $history->log .= "\nMise à jour appliquée avec succès.\nMigrations:\n{$migrationLog}\nOptimisations:\n{$cacheLog}";
            $history->save();

            $this->audit('core.update.success', (string) $history->id, ['version' => $currentVersion], [
                'version' => $package->version,
                'signing_key' => $package->signingKeyFingerprint,
            ], $user);

            return [
                'success' => true,
                'from_version' => $currentVersion,
                'to_version' => $package->version,
                'backup_path' => $backupPath,
            ];
        } finally {
            $this->files->deleteDirectory($package->sandboxDir);

            if ($enabledMaintenance) {
                $maintenance->deactivate();
            }
        }
    }

    /**
     * @return array{0: ?DatabaseSnapshot, 1: string}
     */
    private function snapshotDatabase(string $currentVersion): array
    {
        $policy = (string) $this->config->get('cms.updates.database_backup', 'required');

        try {
            $snapshot = $this->databaseBackup->snapshot(
                $this->backupService->getBackupDir(),
                'backup-db-'.(preg_replace('/[^0-9A-Za-z.+-]/', '_', $currentVersion) ?? 'unknown').'-'.date('Ymd_His')
            );

            return [$snapshot, "Instantané de la base ({$snapshot->driver}) : {$snapshot->path}"];
        } catch (DatabaseBackupException $e) {
            if ($policy !== 'best_effort') {
                throw new RuntimeException("Mise à jour annulée avant toute modification : {$e->getMessage()} Configurez la sauvegarde de la base ou CMS_UPDATE_DATABASE_BACKUP=best_effort.", 0, $e);
            }

            $this->logger->warning('Core update without database snapshot (best_effort policy).', ['reason' => $e->getMessage()]);

            return [null, "Aucun instantané de base ({$e->getMessage()}) : politique best_effort, seul le rollback des migrations est disponible."];
        }
    }

    /**
     * Restore the previous state, record the outcome and re-throw.
     */
    private function rollback(
        Throwable $cause,
        UpdateHistory $history,
        UpdatePackage $package,
        string $backupPath,
        ?DatabaseSnapshot $dbSnapshot,
        ?int $batchBefore,
        string $currentVersion,
        ?User $user
    ): never {
        $steps = [];
        $failures = [];

        // Database first: migration rollback needs the update's migration files still in place.
        try {
            if ($dbSnapshot !== null) {
                $this->databaseBackup->restore($dbSnapshot);
                $steps[] = "Base restaurée depuis l'instantané {$dbSnapshot->path}.";
            } else {
                $steps[] = $this->rollbackMigrations($batchBefore);
            }
        } catch (Throwable $e) {
            $failures[] = "base de données : {$e->getMessage()}";
        }

        try {
            $this->backupService->rollback($backupPath);
            $steps[] = "Fichiers restaurés depuis {$backupPath} (fichiers ajoutés supprimés).";
        } catch (Throwable $e) {
            $failures[] = "fichiers : {$e->getMessage()}";
        }

        $failed = $failures !== [];
        $history->status = $failed ? self::STATUS_ROLLBACK_FAILED : self::STATUS_ROLLED_BACK;
        $history->log .= "\nÉchec : {$cause->getMessage()}\n".implode("\n", $steps)
            .($failed ? "\nRESTAURATION INCOMPLÈTE — intervention manuelle requise : ".implode(' ; ', $failures) : '')
            ."\nTrace:\n{$cause->getTraceAsString()}";
        $history->save();

        $this->audit($failed ? 'core.update.rollback_failed' : 'core.update.failed_rolled_back', (string) $history->id, ['version' => $currentVersion], [
            'version' => $package->version,
            'error' => $cause->getMessage(),
            'rollback_failures' => $failures,
        ], $user);

        $context = ['history_id' => $history->id, 'error' => $cause->getMessage(), 'rollback_failures' => $failures];
        $failed
            ? $this->logger->critical('Core update failed and rollback is incomplete.', $context)
            : $this->logger->error('Core update failed and was rolled back.', $context);

        throw new RuntimeException(
            $failed
                ? "Échec de la mise à jour : {$cause->getMessage()}. ATTENTION : la restauration est incomplète (".implode(' ; ', $failures).'). Consultez l\'historique des mises à jour.'
                : "Échec de la mise à jour : {$cause->getMessage()}. L'état précédent (fichiers et base de données) a été restauré.",
            0,
            $cause
        );
    }

    private function rollbackMigrations(?int $batchBefore): string
    {
        $batchAfter = $this->currentMigrationBatch();
        if ($batchBefore === null || $batchAfter === null || $batchAfter <= $batchBefore) {
            return 'Aucun lot de migrations à annuler.';
        }

        for ($batch = $batchAfter; $batch > $batchBefore; $batch--) {
            $this->runArtisan('migrate:rollback', ['--force' => true, '--batch' => $batch] + $this->migrationPathOptions());
        }

        return 'Migrations de la mise à jour annulées (lots '.($batchBefore + 1)." à {$batchAfter}).";
    }

    private function currentMigrationBatch(): ?int
    {
        $table = $this->config->get('database.migrations');
        $table = is_array($table) ? (string) ($table['table'] ?? 'migrations') : (string) ($table ?? 'migrations');

        if (! $this->db->connection()->getSchemaBuilder()->hasTable($table)) {
            return null;
        }

        return (int) $this->db->connection()->table($table)->max('batch');
    }

    private function copyPackageFiles(UpdatePackage $package): void
    {
        foreach ($package->paths() as $path) {
            $source = $package->sandboxDir.DIRECTORY_SEPARATOR.str_replace('/', DIRECTORY_SEPARATOR, $path);
            $destination = rtrim($this->targetBasePath, '/\\').DIRECTORY_SEPARATOR.str_replace('/', DIRECTORY_SEPARATOR, $path);

            $this->files->ensureDirectoryExists(dirname($destination), 0755);

            if (! copy($source, $destination)) {
                throw new RuntimeException("Copie impossible vers {$path}.");
            }
        }
    }

    /**
     * Migrations of the target tree; the default paths apply when updating the live application.
     *
     * @return array<string, mixed>
     */
    private function migrationPathOptions(): array
    {
        if (realpath($this->targetBasePath) === realpath(base_path())) {
            return [];
        }

        return [
            '--path' => [rtrim($this->targetBasePath, '/\\').DIRECTORY_SEPARATOR.'database'.DIRECTORY_SEPARATOR.'migrations'],
            '--realpath' => true,
        ];
    }

    /**
     * @param  array<string, mixed>  $parameters
     */
    private function runArtisan(string $command, array $parameters = []): string
    {
        $exitCode = $this->artisan->call($command, $parameters);
        $output = $this->artisan->output();

        if ($exitCode !== 0) {
            throw new RuntimeException("La commande [{$command}] a échoué (code {$exitCode}) : ".trim($output));
        }

        return $output;
    }

    /**
     * @param  array<string, mixed>|null  $oldValues
     * @param  array<string, mixed>|null  $newValues
     */
    private function audit(string $action, ?string $resourceId, ?array $oldValues, ?array $newValues, ?User $user): void
    {
        try {
            $this->auditLogger->log(
                action: $action,
                resourceType: 'CoreUpdate',
                resourceId: $resourceId,
                oldValues: $oldValues,
                newValues: $newValues,
                user: $user
            );
        } catch (Throwable $e) {
            // Auditing must never mask the update outcome, but its failure is reported.
            $this->logger->error('Unable to write Core update audit entry.', ['action' => $action, 'error' => $e->getMessage()]);
        }
    }
}
