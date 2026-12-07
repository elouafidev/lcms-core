<?php

declare(strict_types=1);

namespace Tests\Feature;

use Core\Updater\Backup\DatabaseBackupService;
use Core\Updater\Backup\DatabaseSnapshot;
use Core\Updater\Exceptions\DatabaseBackupException;
use Core\Updater\Package\UpdatePackageVerifier;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Process\PendingProcess;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

/**
 * P9-T5 / ADR-0009 — database snapshots for every supported driver and the
 * release tooling (key generation, signed package building).
 */
class CoreUpdateToolingTest extends TestCase
{
    private string $tempDir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->tempDir = sys_get_temp_dir().DIRECTORY_SEPARATOR.'cms_update_tooling_'.bin2hex(random_bytes(6));
        mkdir($this->tempDir, 0777, true);
    }

    protected function tearDown(): void
    {
        DB::purge('snapshot_test');
        (new Filesystem)->deleteDirectory($this->tempDir);
        parent::tearDown();
    }

    public function test_sqlite_file_database_is_snapshotted_and_restored(): void
    {
        $database = $this->tempDir.DIRECTORY_SEPARATOR.'app.sqlite';
        touch($database);
        config(['database.connections.snapshot_test' => [
            'driver' => 'sqlite',
            'database' => $database,
            'prefix' => '',
            'foreign_key_constraints' => true,
        ]]);

        Schema::connection('snapshot_test')->create('items', function ($table): void {
            $table->id();
            $table->string('name');
        });
        DB::connection('snapshot_test')->table('items')->insert(['name' => 'before update']);

        $service = $this->app->make(DatabaseBackupService::class);
        $this->assertNull($service->unsupportedReason('snapshot_test'));

        $snapshot = $service->snapshot($this->tempDir.DIRECTORY_SEPARATOR.'backups', 'db-test', 'snapshot_test');
        $this->assertSame('sqlite', $snapshot->driver);
        $this->assertFileExists($snapshot->path);

        // A failed update damages the database...
        DB::connection('snapshot_test')->table('items')->insert(['name' => 'written by failed update']);
        Schema::connection('snapshot_test')->create('half_migrated', function ($table): void {
            $table->id();
        });

        $service->restore($snapshot);

        $this->assertSame(['before update'], DB::connection('snapshot_test')->table('items')->pluck('name')->all());
        $this->assertFalse(Schema::connection('snapshot_test')->hasTable('half_migrated'));
    }

    public function test_in_memory_sqlite_and_unknown_drivers_are_reported_as_unsupported(): void
    {
        $service = $this->app->make(DatabaseBackupService::class);

        // The test suite itself runs on SQLite :memory:.
        $this->assertNotNull($service->unsupportedReason());

        config(['database.connections.snapshot_test' => ['driver' => 'sqlsrv', 'database' => 'x']]);
        $this->assertStringContainsString('sqlsrv', (string) $service->unsupportedReason('snapshot_test'));

        $this->expectException(DatabaseBackupException::class);
        $service->snapshot($this->tempDir, 'nope', 'snapshot_test');
    }

    public function test_mysql_snapshot_uses_mysqldump_without_exposing_the_password(): void
    {
        Process::fake();
        config([
            'database.connections.snapshot_test' => [
                'driver' => 'mariadb',
                'host' => 'db.internal',
                'port' => '3307',
                'database' => 'lcms',
                'username' => 'lcms_user',
                'password' => 's3cr3t-pass',
            ],
            'cms.updates.binaries.mysqldump' => 'mariadb-dump',
        ]);

        $snapshot = $this->app->make(DatabaseBackupService::class)
            ->snapshot($this->tempDir, 'db-mysql', 'snapshot_test');

        $this->assertSame('mariadb', $snapshot->driver);
        $this->assertStringEndsWith('db-mysql.sql', $snapshot->path);

        Process::assertRan(function (PendingProcess $process) use ($snapshot): bool {
            $command = is_array($process->command) ? $process->command : [$process->command];

            return $command[0] === 'mariadb-dump'
                && in_array('--host=db.internal', $command, true)
                && in_array('--port=3307', $command, true)
                && in_array('--single-transaction', $command, true)
                && in_array('--result-file='.$snapshot->path, $command, true)
                && end($command) === 'lcms'
                && ! str_contains(implode(' ', $command), 's3cr3t-pass')
                && ($process->environment['MYSQL_PWD'] ?? null) === 's3cr3t-pass';
        });
    }

    public function test_pgsql_snapshot_and_restore_use_pg_tools(): void
    {
        Process::fake();
        config(['database.connections.snapshot_test' => [
            'driver' => 'pgsql',
            'host' => 'pg.internal',
            'port' => '5432',
            'database' => 'lcms',
            'username' => 'lcms_user',
            'password' => 'pg-secret',
        ]]);

        $service = $this->app->make(DatabaseBackupService::class);
        $snapshot = $service->snapshot($this->tempDir, 'db-pg', 'snapshot_test');
        file_put_contents($snapshot->path, 'dump');

        $service->restore(new DatabaseSnapshot('pgsql', 'snapshot_test', $snapshot->path));

        Process::assertRan(fn (PendingProcess $p): bool => is_array($p->command) && $p->command[0] === 'pg_dump'
            && in_array('--format=custom', $p->command, true)
            && ($p->environment['PGPASSWORD'] ?? null) === 'pg-secret'
            && ! str_contains(implode(' ', $p->command), 'pg-secret'));

        Process::assertRan(fn (PendingProcess $p): bool => is_array($p->command) && $p->command[0] === 'pg_restore'
            && in_array('--clean', $p->command, true)
            && in_array('--dbname=lcms', $p->command, true));
    }

    public function test_failed_dump_raises_a_backup_exception(): void
    {
        Process::fake(['*' => Process::result(errorOutput: 'Access denied', exitCode: 2)]);
        config(['database.connections.snapshot_test' => [
            'driver' => 'mysql', 'host' => 'h', 'port' => '3306', 'database' => 'd', 'username' => 'u', 'password' => 'p',
        ]]);

        $this->expectException(DatabaseBackupException::class);
        $this->expectExceptionMessage('Access denied');

        $this->app->make(DatabaseBackupService::class)->snapshot($this->tempDir, 'db-fail', 'snapshot_test');
    }

    public function test_keygen_and_package_commands_build_a_package_the_verifier_accepts(): void
    {
        $keyFile = $this->tempDir.DIRECTORY_SEPARATOR.'keys'.DIRECTORY_SEPARATOR.'release.key';

        $this->artisan('cms:update:keygen', ['--output' => $keyFile])
            ->expectsOutputToContain('CMS_UPDATE_PUBLIC_KEYS=')
            ->assertSuccessful();

        $this->assertFileExists($keyFile);

        // Refuses to overwrite an existing private key.
        $this->artisan('cms:update:keygen', ['--output' => $keyFile])->assertFailed();

        $secret = trim((string) file_get_contents($keyFile));
        $raw = base64_decode($secret, true);
        $this->assertIsString($raw);
        $publicKey = base64_encode(sodium_crypto_sign_publickey_from_secretkey($raw));

        $source = $this->tempDir.DIRECTORY_SEPARATOR.'release';
        mkdir($source.'/Core/Updater', 0777, true);
        mkdir($source.'/database/migrations', 0777, true);
        file_put_contents($source.'/Core/Updater/Marker.php', '<?php // v2.1.0');
        file_put_contents($source.'/database/migrations/2099_01_01_000000_noop.php', '<?php return null;');

        $output = $this->tempDir.DIRECTORY_SEPARATOR.'dist'.DIRECTORY_SEPARATOR.'lcms-core-2.1.0.zip';
        $this->artisan('cms:update:package', [
            'source' => $source,
            '--release' => '2.1.0',
            '--min-core' => '2.0.0',
            '--key' => $keyFile,
            '--output' => $output,
        ])->assertSuccessful();

        config(['cms.updates.public_keys' => [$publicKey]]);
        $package = $this->app->make(UpdatePackageVerifier::class)
            ->verifyAndExtract($output, '2.0.0', $this->tempDir.DIRECTORY_SEPARATOR.'sandbox');

        $this->assertSame('2.1.0', $package->version);
        $this->assertSame(['Core/Updater/Marker.php', 'database/migrations/2099_01_01_000000_noop.php'], $package->paths());
        $this->assertFileExists($package->sandboxDir.'/Core/Updater/Marker.php');
    }

    public function test_package_command_refuses_files_outside_the_core_scope(): void
    {
        $keyFile = $this->tempDir.DIRECTORY_SEPARATOR.'release.key';
        $this->artisan('cms:update:keygen', ['--output' => $keyFile])->assertSuccessful();

        $source = $this->tempDir.DIRECTORY_SEPARATOR.'bad_release';
        mkdir($source.'/Core', 0777, true);
        file_put_contents($source.'/Core/ok.php', '<?php');
        file_put_contents($source.'/.env', 'APP_KEY=x');

        $this->artisan('cms:update:package', [
            'source' => $source,
            '--release' => '2.1.0',
            '--key' => $keyFile,
            '--output' => $this->tempDir.DIRECTORY_SEPARATOR.'bad.zip',
        ])->expectsOutputToContain('Chemin non autorisé')->assertFailed();
    }
}
