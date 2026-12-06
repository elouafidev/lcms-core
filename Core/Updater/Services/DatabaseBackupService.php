<?php

declare(strict_types=1);

namespace Core\Updater\Services;

use Core\Updater\Exceptions\DatabaseBackupException;
use Illuminate\Contracts\Config\Repository as ConfigRepository;
use Illuminate\Database\DatabaseManager;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Process\Factory as ProcessFactory;

/**
 * Database snapshots taken before a Core update (P9-T5, ADR-0009).
 *
 * - sqlite          : consistent copy with VACUUM INTO, restored by file swap;
 * - mysql / mariadb : mysqldump (or mariadb-dump) restored with the mysql client;
 * - pgsql           : pg_dump custom format restored with pg_restore --clean.
 *
 * Passwords are passed through the environment (MYSQL_PWD / PGPASSWORD),
 * never on the command line.
 */
class DatabaseBackupService
{
    private const TIMEOUT_SECONDS = 900;

    public function __construct(
        private readonly DatabaseManager $db,
        private readonly ConfigRepository $config,
        private readonly ProcessFactory $process,
        private readonly Filesystem $files,
    ) {}

    /**
     * Reason why the connection cannot be snapshotted, or null when it can.
     */
    public function unsupportedReason(?string $connection = null): ?string
    {
        $name = $this->connectionName($connection);
        $settings = $this->settings($name);
        $driver = (string) ($settings['driver'] ?? '');

        return match ($driver) {
            'sqlite' => $this->sqlitePath($settings) === null
                ? 'base SQLite en mémoire ou fichier introuvable'
                : null,
            'mysql', 'mariadb', 'pgsql' => null,
            default => "pilote de base de données non pris en charge pour la sauvegarde ({$driver})",
        };
    }

    /**
     * @throws DatabaseBackupException
     */
    public function snapshot(string $directory, string $label, ?string $connection = null): DatabaseSnapshot
    {
        $name = $this->connectionName($connection);
        $reason = $this->unsupportedReason($name);
        if ($reason !== null) {
            throw new DatabaseBackupException("Sauvegarde de la base impossible : {$reason}.");
        }

        $this->files->ensureDirectoryExists($directory, 0700);
        $settings = $this->settings($name);
        $driver = (string) $settings['driver'];
        $base = rtrim($directory, '/\\').DIRECTORY_SEPARATOR.$label;

        return match ($driver) {
            'sqlite' => $this->snapshotSqlite($name, $base.'.sqlite'),
            'mysql', 'mariadb' => $this->snapshotMysql($name, $settings, $base.'.sql'),
            default => $this->snapshotPgsql($name, $settings, $base.'.pgdump'),
        };
    }

    /**
     * @throws DatabaseBackupException
     */
    public function restore(DatabaseSnapshot $snapshot): void
    {
        if (! is_file($snapshot->path)) {
            throw new DatabaseBackupException("Instantané de base introuvable : {$snapshot->path}");
        }

        $settings = $this->settings($snapshot->connection);

        match ($snapshot->driver) {
            'sqlite' => $this->restoreSqlite($snapshot, $settings),
            'mysql', 'mariadb' => $this->restoreMysql($snapshot, $settings),
            'pgsql' => $this->restorePgsql($snapshot, $settings),
            default => throw new DatabaseBackupException("Pilote inconnu pour la restauration : {$snapshot->driver}"),
        };
    }

    private function snapshotSqlite(string $connection, string $target): DatabaseSnapshot
    {
        if (is_file($target)) {
            $this->files->delete($target);
        }

        $this->db->connection($connection)->statement('VACUUM INTO ?', [$target]);

        if (! is_file($target)) {
            throw new DatabaseBackupException('VACUUM INTO n\'a produit aucun instantané SQLite.');
        }

        return new DatabaseSnapshot('sqlite', $connection, $target);
    }

    /**
     * @param  array<string, mixed>  $settings
     */
    private function restoreSqlite(DatabaseSnapshot $snapshot, array $settings): void
    {
        $database = $this->sqlitePath($settings);
        if ($database === null) {
            throw new DatabaseBackupException('Fichier SQLite cible introuvable pour la restauration.');
        }

        $this->db->disconnect($snapshot->connection);

        if (! copy($snapshot->path, $database)) {
            throw new DatabaseBackupException("Impossible de restaurer le fichier SQLite {$database}.");
        }

        foreach (['-wal', '-shm', '-journal'] as $suffix) {
            if (is_file($database.$suffix)) {
                $this->files->delete($database.$suffix);
            }
        }
    }

    /**
     * @param  array<string, mixed>  $settings
     */
    private function snapshotMysql(string $connection, array $settings, string $target): DatabaseSnapshot
    {
        $command = array_merge(
            [(string) $this->config->get('cms.updates.binaries.mysqldump', 'mysqldump')],
            $this->mysqlConnectionArgs($settings),
            ['--single-transaction', '--routines', '--triggers', '--no-tablespaces', '--add-drop-table', '--result-file='.$target, (string) ($settings['database'] ?? '')]
        );

        $this->runOrFail($command, $this->mysqlEnv($settings), 'mysqldump');

        return new DatabaseSnapshot((string) $settings['driver'], $connection, $target);
    }

    /**
     * @param  array<string, mixed>  $settings
     */
    private function restoreMysql(DatabaseSnapshot $snapshot, array $settings): void
    {
        $input = fopen($snapshot->path, 'rb');
        if ($input === false) {
            throw new DatabaseBackupException("Lecture impossible : {$snapshot->path}");
        }

        try {
            $command = array_merge(
                [(string) $this->config->get('cms.updates.binaries.mysql', 'mysql')],
                $this->mysqlConnectionArgs($settings),
                [(string) ($settings['database'] ?? '')]
            );

            $this->runOrFail($command, $this->mysqlEnv($settings), 'mysql (restauration)', $input);
        } finally {
            fclose($input);
        }
    }

    /**
     * @param  array<string, mixed>  $settings
     */
    private function snapshotPgsql(string $connection, array $settings, string $target): DatabaseSnapshot
    {
        $command = array_merge(
            [(string) $this->config->get('cms.updates.binaries.pg_dump', 'pg_dump')],
            $this->pgsqlConnectionArgs($settings),
            ['--format=custom', '--file='.$target, (string) ($settings['database'] ?? '')]
        );

        $this->runOrFail($command, $this->pgsqlEnv($settings), 'pg_dump');

        return new DatabaseSnapshot('pgsql', $connection, $target);
    }

    /**
     * @param  array<string, mixed>  $settings
     */
    private function restorePgsql(DatabaseSnapshot $snapshot, array $settings): void
    {
        $command = array_merge(
            [(string) $this->config->get('cms.updates.binaries.pg_restore', 'pg_restore')],
            $this->pgsqlConnectionArgs($settings),
            ['--clean', '--if-exists', '--no-owner', '--single-transaction', '--dbname='.(string) ($settings['database'] ?? ''), $snapshot->path]
        );

        $this->runOrFail($command, $this->pgsqlEnv($settings), 'pg_restore');
    }

    /**
     * @param  list<string>  $command
     * @param  array<string, string>  $env
     * @param  resource|null  $input
     */
    private function runOrFail(array $command, array $env, string $label, $input = null): void
    {
        $pending = $this->process->newPendingProcess()->timeout(self::TIMEOUT_SECONDS)->env($env);
        if ($input !== null) {
            $pending = $pending->input($input);
        }

        $result = $pending->run($command);

        if (! $result->successful()) {
            $error = trim($result->errorOutput()) ?: trim($result->output());
            throw new DatabaseBackupException("{$label} a échoué (code {$result->exitCode()}) : ".mb_substr($error, 0, 500));
        }
    }

    /**
     * @param  array<string, mixed>  $settings
     * @return list<string>
     */
    private function mysqlConnectionArgs(array $settings): array
    {
        $args = ['--user='.(string) ($settings['username'] ?? '')];

        if (! empty($settings['unix_socket'])) {
            $args[] = '--socket='.(string) $settings['unix_socket'];
        } else {
            $args[] = '--host='.(string) ($settings['host'] ?? '127.0.0.1');
            $args[] = '--port='.(string) ($settings['port'] ?? '3306');
        }

        return $args;
    }

    /**
     * @param  array<string, mixed>  $settings
     * @return array<string, string>
     */
    private function mysqlEnv(array $settings): array
    {
        return ['MYSQL_PWD' => (string) ($settings['password'] ?? '')];
    }

    /**
     * @param  array<string, mixed>  $settings
     * @return list<string>
     */
    private function pgsqlConnectionArgs(array $settings): array
    {
        return [
            '--host='.(string) ($settings['host'] ?? '127.0.0.1'),
            '--port='.(string) ($settings['port'] ?? '5432'),
            '--username='.(string) ($settings['username'] ?? ''),
            '--no-password',
        ];
    }

    /**
     * @param  array<string, mixed>  $settings
     * @return array<string, string>
     */
    private function pgsqlEnv(array $settings): array
    {
        return ['PGPASSWORD' => (string) ($settings['password'] ?? '')];
    }

    /**
     * @param  array<string, mixed>  $settings
     */
    private function sqlitePath(array $settings): ?string
    {
        $database = (string) ($settings['database'] ?? '');
        if ($database === '' || $database === ':memory:' || str_contains($database, 'mode=memory')) {
            return null;
        }

        return is_file($database) ? $database : null;
    }

    private function connectionName(?string $connection): string
    {
        return $connection ?? (string) $this->config->get('database.default');
    }

    /**
     * @return array<string, mixed>
     */
    private function settings(string $connection): array
    {
        $settings = $this->config->get("database.connections.{$connection}");

        return is_array($settings) ? $settings : [];
    }
}
