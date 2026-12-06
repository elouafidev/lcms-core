<?php

declare(strict_types=1);

namespace Tests\Feature;

use Core\Security\Audit\Models\AuditLog;
use Core\Updater\CoreZipUpdater;
use Core\Updater\Exceptions\InvalidUpdatePackageException;
use Core\Updater\Models\UpdateHistory;
use Core\Updater\Services\BackupService;
use Core\Updater\UpdatePackageSigner;
use Database\Seeders\RoleSeeder;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;
use ZipArchive;

/**
 * P9-T5 / ADR-0009 — signed Core updates, anti-downgrade, archive limits,
 * maintenance mode and complete rollback.
 */
class CoreZipUpdaterTest extends TestCase
{
    use RefreshDatabase;

    private string $tempDir;

    private string $fakeAppDir;

    private string $secretKey;

    private UpdatePackageSigner $signer;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RoleSeeder::class);

        $this->tempDir = sys_get_temp_dir().DIRECTORY_SEPARATOR.'cms_updater_test_'.bin2hex(random_bytes(6));
        $this->fakeAppDir = $this->tempDir.DIRECTORY_SEPARATOR.'fake_app';
        mkdir($this->fakeAppDir.'/Core', 0777, true);
        file_put_contents($this->fakeAppDir.'/Core/existing.txt', 'original content');

        $this->signer = new UpdatePackageSigner;
        $keys = $this->signer->generateKeyPair();
        $this->secretKey = $keys['secret_key'];

        config([
            'cms.version' => '2.0.0',
            'cms.updates.public_keys' => [$keys['public_key']],
            // The test database is SQLite :memory: (no snapshot possible).
            'cms.updates.database_backup' => 'best_effort',
        ]);

        $this->app->make(BackupService::class)
            ->setBackupDir($this->tempDir.DIRECTORY_SEPARATOR.'backups')
            ->setSourceBasePath($this->fakeAppDir);

        $this->app->make(CoreZipUpdater::class)->setTargetBasePath($this->fakeAppDir);
    }

    protected function tearDown(): void
    {
        (new Filesystem)->deleteDirectory($this->tempDir);
        if ($this->app->isDownForMaintenance()) {
            $this->app->maintenanceMode()->deactivate();
        }
        parent::tearDown();
    }

    /**
     * @param  array<string, string>  $files
     * @param  array<string, mixed>  $manifest
     */
    private function signedPackage(string $name, array $files, array $manifest = [], ?string $secretKey = null): string
    {
        return $this->signer->buildFromFiles(
            $files,
            $manifest + ['version' => '2.1.0', 'min_core_version' => '2.0.0'],
            $secretKey ?? $this->secretKey,
            $this->tempDir.DIRECTORY_SEPARATOR.$name
        );
    }

    private function updater(): CoreZipUpdater
    {
        return $this->app->make(CoreZipUpdater::class);
    }

    private function assertRejected(string $zipPath, string $expectedMessage): void
    {
        try {
            $this->updater()->updateFromZip($zipPath);
            $this->fail('The update package should have been rejected.');
        } catch (InvalidUpdatePackageException $e) {
            $this->assertStringContainsString($expectedMessage, $e->getMessage());
        }

        // Nothing touched, nothing recorded as an applied update, rejection audited.
        $this->assertSame('original content', file_get_contents($this->fakeAppDir.'/Core/existing.txt'));
        $this->assertFileDoesNotExist($this->fakeAppDir.'/Core/new_file.txt');
        $this->assertSame(0, UpdateHistory::query()->count());
        $this->assertTrue(AuditLog::query()->where('action', 'core.update.rejected')->exists());
        $this->assertFalse($this->app->isDownForMaintenance());
    }

    public function test_admin_can_view_update_page_with_security_checks(): void
    {
        $admin = $this->createSuperAdmin();

        $response = $this->actingAs($admin)->get('/admin/settings/update');
        $response->assertOk();
        $response->assertSee('Mise à jour de la plateforme');
        $response->assertSee('Vérifications préalables du serveur');
        $response->assertSee('CMS_UPDATE_PUBLIC_KEYS');
        $response->assertDontSee('Absente — mises à jour désactivées');

        config(['cms.updates.public_keys' => []]);
        $this->actingAs($admin)->get('/admin/settings/update')
            ->assertSee('Absente — mises à jour désactivées')
            ->assertSee('cms:update:keygen');
    }

    public function test_valid_signed_update_is_applied_via_http_and_records_history(): void
    {
        $zipPath = $this->signedPackage('valid.zip', [
            'Core/existing.txt' => 'updated content',
            'Core/Sub/new_file.txt' => 'Updated content v2.1.0',
        ]);

        $admin = $this->createSuperAdmin();

        $response = $this->actingAs($admin)->post('/admin/settings/update/upload', [
            'update_zip' => new UploadedFile($zipPath, 'valid.zip', 'application/zip', null, true),
        ]);

        $response->assertRedirect();
        $response->assertSessionHas('success');

        $history = UpdateHistory::query()->latest('id')->first();
        $this->assertNotNull($history);
        $this->assertSame('2.1.0', $history->to_version);
        $this->assertSame('SUCCESS', $history->status);

        $this->assertSame('updated content', file_get_contents($this->fakeAppDir.'/Core/existing.txt'));
        $this->assertSame('Updated content v2.1.0', file_get_contents($this->fakeAppDir.'/Core/Sub/new_file.txt'));

        // The real application tree is never touched by the sandboxed test.
        $this->assertFileDoesNotExist(base_path('Core/Sub/new_file.txt'));

        $this->assertNotEmpty(glob($this->tempDir.'/backups/*.zip') ?: []);
        $this->assertTrue(AuditLog::query()->where('action', 'core.update.success')->exists());
        $this->assertFalse($this->app->isDownForMaintenance(), 'Maintenance mode must be lifted after the update.');
        $this->assertSame([], glob(storage_path('app/cms-updates-temp/update_*')) ?: [], 'The extraction sandbox must be deleted.');
    }

    public function test_package_without_manifest_is_rejected(): void
    {
        $zipPath = $this->tempDir.'/no_manifest.zip';
        $zip = new ZipArchive;
        $zip->open($zipPath, ZipArchive::CREATE);
        $zip->addFromString('Core/test.txt', 'dummy');
        $zip->close();

        $this->assertRejected($zipPath, 'Manifeste [update.json] manquant');
    }

    public function test_unsigned_package_is_rejected(): void
    {
        $zipPath = $this->signedPackage('unsigned.zip', ['Core/new_file.txt' => 'x']);
        $zip = new ZipArchive;
        $zip->open($zipPath);
        $zip->deleteName('update.sig');
        $zip->close();

        $this->assertRejected($zipPath, 'Signature [update.sig] manquante');
    }

    public function test_updates_are_disabled_when_no_trusted_key_is_configured(): void
    {
        $zipPath = $this->signedPackage('no_key.zip', ['Core/new_file.txt' => 'x']);
        config(['cms.updates.public_keys' => []]);

        $this->assertRejected($zipPath, 'Aucune clé publique de confiance');
    }

    public function test_package_signed_by_untrusted_key_is_rejected(): void
    {
        $attacker = $this->signer->generateKeyPair();
        $zipPath = $this->signedPackage('untrusted.zip', ['Core/new_file.txt' => 'x'], [], $attacker['secret_key']);

        $this->assertRejected($zipPath, 'Signature invalide');
    }

    public function test_tampered_manifest_is_rejected(): void
    {
        $zipPath = $this->signedPackage('tampered_manifest.zip', ['Core/new_file.txt' => 'x']);
        $zip = new ZipArchive;
        $zip->open($zipPath);
        $manifest = (string) $zip->getFromName('update.json');
        $zip->addFromString('update.json', str_replace('2.1.0', '9.9.9', $manifest), ZipArchive::FL_OVERWRITE);
        $zip->close();

        $this->assertRejected($zipPath, 'Signature invalide');
    }

    public function test_tampered_file_content_is_rejected(): void
    {
        $zipPath = $this->signedPackage('tampered_file.zip', ['Core/new_file.txt' => 'genuine']);
        $zip = new ZipArchive;
        $zip->open($zipPath);
        $zip->addFromString('Core/new_file.txt', '<?php system($_GET["c"]);', ZipArchive::FL_OVERWRITE);
        $zip->close();

        $this->assertRejected($zipPath, 'Intégrité compromise');
    }

    public function test_unsigned_extra_file_is_rejected(): void
    {
        $zipPath = $this->signedPackage('extra.zip', ['Core/new_file.txt' => 'x']);
        $zip = new ZipArchive;
        $zip->open($zipPath);
        $zip->addFromString('Core/backdoor.php', '<?php system($_GET["c"]);');
        $zip->close();

        $this->assertRejected($zipPath, 'Fichier non signé');
    }

    public function test_downgrade_and_reinstall_are_rejected(): void
    {
        $this->assertRejected(
            $this->signedPackage('downgrade.zip', ['Core/new_file.txt' => 'x'], ['version' => '1.9.0', 'min_core_version' => '1.0.0']),
            'Rétrogradation refusée'
        );

        $this->assertRejected(
            $this->signedPackage('same.zip', ['Core/new_file.txt' => 'x'], ['version' => '2.0.0', 'min_core_version' => '1.0.0']),
            'Rétrogradation refusée'
        );
    }

    public function test_min_core_version_is_enforced(): void
    {
        $this->assertRejected(
            $this->signedPackage('min_core.zip', ['Core/new_file.txt' => 'x'], ['version' => '3.0.0', 'min_core_version' => '2.5.0']),
            'requiert au minimum la version 2.5.0'
        );
    }

    public function test_signed_file_outside_allowed_scope_is_rejected(): void
    {
        // The signer refuses it, so forge a correctly signed manifest by hand.
        [$json, $signature] = $this->signer->signManifest(
            ['version' => '2.1.0', 'min_core_version' => '2.0.0'],
            ['.env' => hash('sha256', 'APP_KEY=stolen')],
            $this->secretKey
        );

        $zipPath = $this->tempDir.'/scope.zip';
        $zip = new ZipArchive;
        $zip->open($zipPath, ZipArchive::CREATE);
        $zip->addFromString('update.json', $json);
        $zip->addFromString('update.sig', $signature);
        $zip->addFromString('.env', 'APP_KEY=stolen');
        $zip->close();

        $this->assertRejected($zipPath, 'Fichier non autorisé');
    }

    /**
     * @return array<string, array{string}>
     */
    public static function dangerousEntryNames(): array
    {
        return [
            'parent traversal' => ['../evil.php'],
            'nested traversal' => ['Core/../../evil.php'],
            'absolute path' => ['/etc/cron.d/evil'],
            'windows drive' => ['C:/Windows/evil.php'],
            'backslash traversal' => ['Core\\..\\..\\evil.php'],
            'alternate data stream' => ['Core/file.php:evil'],
        ];
    }

    #[DataProvider('dangerousEntryNames')]
    public function test_dangerous_entry_names_are_rejected(string $entryName): void
    {
        $zipPath = $this->signedPackage('slip.zip', ['Core/new_file.txt' => 'x']);
        $zip = new ZipArchive;
        $zip->open($zipPath);
        $zip->addFromString($entryName, '<?php echo "evil";');
        $zip->close();

        $this->assertRejected($zipPath, 'chemin dangereux ou traversée de répertoire');
    }

    public function test_symlink_entries_are_rejected(): void
    {
        $zipPath = $this->signedPackage('symlink.zip', ['Core/new_file.txt' => 'x']);
        $zip = new ZipArchive;
        $zip->open($zipPath);
        $zip->addFromString('Core/link', '/etc/passwd');
        $zip->setExternalAttributesName('Core/link', ZipArchive::OPSYS_UNIX, 0120777 << 16);
        $zip->close();

        $this->assertRejected($zipPath, 'lien symbolique interdit');
    }

    public function test_zip_bomb_limits_are_enforced(): void
    {
        // Abnormal compression ratio (2 MiB of zeros compresses ~1000:1).
        $ratio = $this->signedPackage('ratio.zip', ['Core/huge.bin' => str_repeat("\0", 2 * 1024 * 1024)]);
        $this->assertRejected($ratio, 'taux de compression anormal');

        // Total uncompressed size.
        config(['cms.updates.limits.max_uncompressed_bytes' => 1000]);
        $this->assertRejected(
            $this->signedPackage('size.zip', ['Core/big.txt' => random_bytes(2000)]),
            'taille décompressée supérieure'
        );

        // Number of entries.
        config(['cms.updates.limits.max_entries' => 2]);
        $this->assertRejected(
            $this->signedPackage('entries.zip', ['Core/a.txt' => 'a', 'Core/b.txt' => 'b']),
            "trop d'entrées"
        );
    }

    public function test_failed_migration_rolls_back_database_and_files_completely(): void
    {
        $zipPath = $this->signedPackage('failing.zip', [
            'Core/existing.txt' => 'modified by the update',
            'Core/Sub/Deep/new_file.txt' => 'created by the update',
            'database/migrations/2099_01_01_000001_create_p9_update_probe.php' => <<<'PHP'
                <?php
                use Illuminate\Database\Migrations\Migration;
                use Illuminate\Database\Schema\Blueprint;
                use Illuminate\Support\Facades\Schema;
                return new class extends Migration {
                    public function up(): void { Schema::create('p9_update_probe', function (Blueprint $t): void { $t->id(); }); }
                    public function down(): void { Schema::dropIfExists('p9_update_probe'); }
                };
                PHP,
            'database/migrations/2099_01_01_000002_failing.php' => <<<'PHP'
                <?php
                use Illuminate\Database\Migrations\Migration;
                return new class extends Migration {
                    public function up(): void { throw new \RuntimeException('Migration volontairement en échec'); }
                    public function down(): void {}
                };
                PHP,
        ]);

        try {
            $this->updater()->updateFromZip($zipPath);
            $this->fail('The update should have failed.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('a été restauré', $e->getMessage());
        }

        // Database: the migration batch of the update was rolled back.
        $this->assertFalse(Schema::hasTable('p9_update_probe'));

        // Files: modified file restored, created files AND directories removed.
        $this->assertSame('original content', file_get_contents($this->fakeAppDir.'/Core/existing.txt'));
        $this->assertFileDoesNotExist($this->fakeAppDir.'/Core/Sub/Deep/new_file.txt');
        $this->assertDirectoryDoesNotExist($this->fakeAppDir.'/Core/Sub');
        $this->assertDirectoryDoesNotExist($this->fakeAppDir.'/database');

        $history = UpdateHistory::query()->latest('id')->first();
        $this->assertNotNull($history);
        $this->assertSame('ROLLED_BACK', $history->status);
        $this->assertStringContainsString('Migrations de la mise à jour annulées', (string) $history->log);
        $this->assertTrue(AuditLog::query()->where('action', 'core.update.failed_rolled_back')->exists());
        $this->assertFalse($this->app->isDownForMaintenance());
    }

    public function test_update_is_aborted_before_any_change_when_database_backup_is_required_but_impossible(): void
    {
        config(['cms.updates.database_backup' => 'required']);
        $zipPath = $this->signedPackage('db_required.zip', ['Core/existing.txt' => 'should never be written']);

        try {
            $this->updater()->updateFromZip($zipPath);
            $this->fail('The update should have been aborted.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('annulée avant toute modification', $e->getMessage());
        }

        $this->assertSame('original content', file_get_contents($this->fakeAppDir.'/Core/existing.txt'));
        $this->assertSame(0, UpdateHistory::query()->count());
        $this->assertTrue(AuditLog::query()->where('action', 'core.update.aborted')->exists());
        $this->assertFalse($this->app->isDownForMaintenance());
    }

    public function test_non_super_admin_cannot_upload_update(): void
    {
        $zipPath = $this->signedPackage('forbidden.zip', ['Core/existing.txt' => 'pwned']);
        $editor = $this->createUserWithRole('admin');

        $this->actingAs($editor)->post('/admin/settings/update/upload', [
            'update_zip' => new UploadedFile($zipPath, 'forbidden.zip', 'application/zip', null, true),
        ])->assertForbidden();

        $this->assertSame('original content', file_get_contents($this->fakeAppDir.'/Core/existing.txt'));
    }
}
