<?php

declare(strict_types=1);

namespace Tests\Feature\Plugins;

use Composer\Autoload\ClassLoader;
use Core\Lifecycle\PluginState;
use Core\PluginDiscovery\Autoload\PluginClassLoader;
use Core\PluginDiscovery\Exceptions\InvalidManifestException;
use Core\PluginDiscovery\Exceptions\InvalidPluginArchiveException;
use Core\PluginDiscovery\ManifestValidator;
use Core\PluginDiscovery\PluginDiscovery;
use Core\PluginDiscovery\PluginZipInstaller;
use Core\PluginManager\Exceptions\PluginProviderException;
use Core\PluginManager\PluginManager;
use Core\PluginRegistry\Models\PluginRecord;
use Core\Recovery\Models\PluginErrorRecord;
use Core\Support\Filesystem\DirectoryRemover;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Psr\Log\AbstractLogger;
use RuntimeException;
use Stringable;
use Tests\TestCase;
use ZipArchive;

/**
 * P9-T9 / ADR-0013: lifecycle robustness (install compensation, provider
 * quarantine, exact diagnostics, duplicate ids, ZIP limits, reported deletes).
 */
class PluginLifecycleRobustnessTest extends TestCase
{
    use RefreshDatabase;

    private string $root;

    private string $suffix;

    private PluginManager $manager;

    protected function setUp(): void
    {
        parent::setUp();

        $this->suffix = bin2hex(random_bytes(4));
        $this->root = sys_get_temp_dir().'/cms_lifecycle_'.$this->suffix;
        mkdir($this->root, 0777, true);
        config(['cms.plugins.path' => $this->root]);

        $this->manager = $this->app->make(PluginManager::class);
    }

    protected function tearDown(): void
    {
        (new DirectoryRemover)->remove($this->root);
        parent::tearDown();
    }

    public function test_failed_install_is_fully_reverted(): void
    {
        $id = $this->makePlugin('mig', migrations: [
            '2026_01_01_000001_create_t9_ok.php' => $this->createTableMigration("t9_ok_{$this->suffix}"),
            '2026_01_01_000002_broken.php' => "<?php\n\nuse Illuminate\\Database\\Migrations\\Migration;\n\nreturn new class extends Migration\n{\n    public function up(): void\n    {\n        throw new \\RuntimeException('boom');\n    }\n};\n",
        ]);

        try {
            $this->manager->install($id);
            $this->fail('Install must fail.');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('annulée', $e->getMessage());
            $this->assertStringContainsString('boom', $e->getMessage());
            $this->assertStringContainsString('rolled back: 2026_01_01_000001_create_t9_ok.php', $e->getMessage());
        }

        $this->assertNull(PluginRecord::query()->find($id), 'No half-installed record.');
        $this->assertFalse(Schema::hasTable("t9_ok_{$this->suffix}"), 'Applied migrations are reverted.');
        $this->assertSame(0, DB::table('cms_plugin_migrations')->where('plugin_id', $id)->count());
    }

    public function test_activation_refuses_a_missing_provider_and_keeps_the_previous_state(): void
    {
        $id = $this->makePlugin('noprov', providers: ['Missing']);
        $this->manager->install($id);

        try {
            $this->manager->activate($id);
            $this->fail('Activation must fail.');
        } catch (PluginProviderException $e) {
            $this->assertStringContainsString('introuvable', $e->getMessage());
        }

        $record = PluginRecord::query()->find($id);
        $this->assertNotNull($record);
        $this->assertSame(PluginState::INSTALLED, $record->state);
        $this->assertFalse($record->is_active);
        $this->assertArrayNotHasKey($this->namespace('noprov').'\\', $this->app->make(PluginClassLoader::class)->getRegisteredPrefixes());
    }

    public function test_a_missing_provider_at_boot_quarantines_the_plugin(): void
    {
        $id = $this->makePlugin('bootmiss', providers: ['Missing']);
        $this->manager->install($id);
        $record = PluginRecord::query()->findOrFail($id);
        $record->forceFill(['state' => PluginState::ACTIVE, 'is_active' => true])->save();

        $this->manager->bootPlugin($record);

        $fresh = $record->fresh();
        $this->assertNotNull($fresh);
        $this->assertSame(PluginState::ERROR, $fresh->state);
        $this->assertFalse($fresh->is_active);
        $this->assertStringContainsString('introuvable', (string) $fresh->error_message);
        $this->assertTrue(PluginErrorRecord::query()->where('plugin_id', $id)->exists());
    }

    public function test_a_provider_crashing_during_activation_is_quarantined_and_reported(): void
    {
        $id = $this->makePlugin('crash', providers: ['CrashProvider'], files: [
            'src/CrashProvider.php' => "<?php\n\ndeclare(strict_types=1);\n\nnamespace {$this->namespace('crash')};\n\nuse Illuminate\\Support\\ServiceProvider;\n\nclass CrashProvider extends ServiceProvider\n{\n    public function boot(): void\n    {\n        throw new \\LogicException('provider exploded');\n    }\n}\n",
        ], permissions: [['key' => "crash{$this->suffix}.manage", 'label' => 'Crash']]);
        $this->manager->install($id);

        try {
            $this->manager->activate($id);
            $this->fail('Activation must fail.');
        } catch (PluginProviderException $e) {
            $this->assertStringContainsString('quarantaine', $e->getMessage());
            $this->assertStringContainsString('provider exploded', $e->getMessage());
        }

        $record = PluginRecord::query()->findOrFail($id);
        $this->assertSame(PluginState::ERROR, $record->state);
        $this->assertDatabaseMissing('permissions', ['slug' => "crash{$this->suffix}.manage"]);
    }

    public function test_boot_logs_the_exact_failure_instead_of_database_not_ready(): void
    {
        foreach (['a' => 'b', 'b' => 'a'] as $self => $other) {
            PluginRecord::query()->create([
                'id' => "cycle.{$self}",
                'name' => $self,
                'version' => '1.0.0',
                'state' => PluginState::ACTIVE,
                'is_active' => true,
                'manifest' => ['id' => "cycle.{$self}", 'name' => $self, 'version' => '1.0.0', 'dependencies' => ["cycle.{$other}" => '*']],
            ]);
        }

        Log::spy();
        $this->app->forgetInstance(PluginManager::class);
        $this->app->make(PluginManager::class)->boot();

        Log::shouldHaveReceived('error')->withArgs(
            fn (string $message): bool => str_contains($message, 'PluginManager boot aborted by')
                && str_contains($message, 'CircularDependencyException')
        )->once();
        Log::shouldNotHaveReceived('warning', [\Mockery::pattern('/Database not ready/')]);
    }

    public function test_duplicate_plugin_ids_keep_the_first_directory_and_are_reported(): void
    {
        foreach (['a-first', 'b-second'] as $dir) {
            mkdir("{$this->root}/{$dir}", 0777, true);
            file_put_contents("{$this->root}/{$dir}/plugin.json", (string) json_encode(['id' => 'dup.plugin', 'name' => $dir, 'version' => '1.0.0']));
        }

        $logger = new class extends AbstractLogger
        {
            /** @var list<string> */
            public array $errors = [];

            public function log($level, string|Stringable $message, array $context = []): void
            {
                if ($level === 'error') {
                    $this->errors[] = (string) $message;
                }
            }
        };

        $discovery = new PluginDiscovery(new ManifestValidator, new PluginClassLoader(new ClassLoader), $logger);
        $plugins = $discovery->discover($this->root);

        $this->assertCount(1, $plugins);
        $this->assertSame('a-first', $plugins->get('dup.plugin')?->getManifest()->getName());
        $this->assertCount(1, $logger->errors);
        $this->assertStringContainsString("duplicate id 'dup.plugin'", $logger->errors[0]);
    }

    public function test_providers_must_live_under_the_declared_autoload_prefix(): void
    {
        $validator = new ManifestValidator;

        $this->expectException(InvalidManifestException::class);
        $validator->validate([
            'id' => 'acme.thing',
            'name' => 'Thing',
            'version' => '1.0.0',
            'autoload' => ['psr-4' => ['Plugins\\Thing\\' => 'src/']],
            'providers' => ['Plugins\\Other\\Providers\\ThingServiceProvider'],
        ]);
    }

    public function test_providers_without_autoload_and_matching_prefixes_are_accepted(): void
    {
        $validator = new ManifestValidator;

        $validator->validate(['id' => 'acme.free', 'name' => 'F', 'version' => '1.0.0', 'providers' => ['Vendor\\Free\\Provider']]);
        $manifest = $validator->validate([
            'id' => 'acme.thing',
            'name' => 'Thing',
            'version' => '1.0.0',
            'autoload' => ['psr-4' => ['Plugins\\Thing\\' => 'src/']],
            'providers' => ['\\Plugins\\Thing\\Providers\\ThingServiceProvider'],
        ]);

        $this->assertSame('acme.thing', $manifest->getId());
    }

    public function test_zip_import_enforces_entry_and_size_limits(): void
    {
        $installer = $this->app->make(PluginZipInstaller::class);

        config(['cms.plugins.zip.max_entries' => 3]);
        $tooMany = $this->makeZip(['plugin.json' => '{}', 'a.txt' => 'a', 'b.txt' => 'b', 'c.txt' => 'c']);
        try {
            $installer->installArchive($tooMany);
            $this->fail('Entry limit not enforced.');
        } catch (InvalidPluginArchiveException $e) {
            $this->assertStringContainsString('maximum autorisé : 3', $e->getMessage());
        }

        config(['cms.plugins.zip.max_entries' => 100, 'cms.plugins.zip.max_uncompressed_bytes' => 1000]);
        $tooBig = $this->makeZip(['plugin.json' => '{}', 'big.txt' => str_repeat('A', 5000)]);
        try {
            $installer->installArchive($tooBig);
            $this->fail('Size limit not enforced.');
        } catch (InvalidPluginArchiveException $e) {
            $this->assertStringContainsString('taille décompressée maximale', $e->getMessage());
        }

        $this->assertSame([], glob($this->root.'/*') ?: [], 'Nothing was installed.');
    }

    public function test_refresh_installed_applies_new_migrations_and_manifest(): void
    {
        $id = $this->makePlugin('upgrade', migrations: [
            '2026_01_01_000001_create_v1.php' => $this->createTableMigration("t9_v1_{$this->suffix}"),
        ], permissions: [['key' => "upgrade{$this->suffix}.v1", 'label' => 'v1']]);
        $this->manager->install($id);
        $this->manager->activate($id);

        // New version dropped on disk (what a ZIP import with overwrite does).
        $dir = "{$this->root}/{$id}";
        file_put_contents("{$dir}/database/migrations/2026_01_02_000001_create_v2.php", $this->createTableMigration("t9_v2_{$this->suffix}"));
        $manifest = json_decode((string) file_get_contents("{$dir}/plugin.json"), true);
        $manifest['version'] = '1.1.0';
        $manifest['permissions'][] = ['key' => "upgrade{$this->suffix}.v2", 'label' => 'v2'];
        file_put_contents("{$dir}/plugin.json", (string) json_encode($manifest));

        $record = $this->manager->refreshInstalled($id);

        $this->assertNotNull($record);
        $this->assertSame('1.1.0', $record->version);
        $this->assertTrue(Schema::hasTable("t9_v2_{$this->suffix}"));
        $this->assertDatabaseHas('permissions', ['slug' => "upgrade{$this->suffix}.v2", 'plugin_id' => $id]);
    }

    public function test_directory_remover_deletes_trees_and_reports_locked_files(): void
    {
        $tree = "{$this->root}/tree/sub";
        mkdir($tree, 0777, true);
        file_put_contents("{$tree}/file.txt", 'x');
        chmod("{$tree}/file.txt", 0444);

        $this->assertSame([], (new DirectoryRemover)->remove("{$this->root}/tree"));
        $this->assertDirectoryDoesNotExist("{$this->root}/tree");

        if (PHP_OS_FAMILY !== 'Windows') {
            return; // An open handle only blocks deletion on Windows.
        }

        mkdir("{$this->root}/locked", 0777, true);
        $handle = fopen("{$this->root}/locked/open.txt", 'w');
        $this->assertNotFalse($handle);

        try {
            $failures = (new DirectoryRemover)->remove("{$this->root}/locked");
            $this->assertNotSame([], $failures);
            // PHP opens files with FILE_SHARE_DELETE: the unlink is deferred and
            // the directory removal is what fails. Either way it is reported.
            $this->assertStringContainsString('locked', implode(',', $failures));
        } finally {
            fclose($handle);
        }
    }

    private function namespace(string $name): string
    {
        return 'Plugins\\T9'.ucfirst($name).$this->suffix;
    }

    /**
     * @param  list<string>  $providers  class names relative to the plugin namespace
     * @param  array<string, string>  $migrations
     * @param  array<string, string>  $files
     * @param  list<array{key: string, label: string}>  $permissions
     */
    private function makePlugin(string $name, array $providers = [], array $migrations = [], array $files = [], array $permissions = []): string
    {
        $id = "t9.{$name}-{$this->suffix}";
        $dir = "{$this->root}/{$id}";
        mkdir("{$dir}/src", 0777, true);
        mkdir("{$dir}/database/migrations", 0777, true);

        $namespace = $this->namespace($name);
        file_put_contents("{$dir}/plugin.json", (string) json_encode([
            'id' => $id,
            'name' => "T9 {$name}",
            'version' => '1.0.0',
            'autoload' => ['psr-4' => [$namespace.'\\' => 'src/']],
            'providers' => array_map(fn (string $class): string => $namespace.'\\'.$class, $providers),
            'permissions' => $permissions,
        ]));

        foreach ($migrations as $file => $code) {
            file_put_contents("{$dir}/database/migrations/{$file}", $code);
        }
        foreach ($files as $file => $code) {
            file_put_contents("{$dir}/{$file}", $code);
        }

        $this->manager->getRegistry()->getDiscovery()->discover();

        return $id;
    }

    private function createTableMigration(string $table): string
    {
        return "<?php\n\nuse Illuminate\\Database\\Migrations\\Migration;\nuse Illuminate\\Database\\Schema\\Blueprint;\nuse Illuminate\\Support\\Facades\\Schema;\n\nreturn new class extends Migration\n{\n    public function up(): void\n    {\n        Schema::create('{$table}', function (Blueprint \$table): void {\n            \$table->id();\n        });\n    }\n\n    public function down(): void\n    {\n        Schema::dropIfExists('{$table}');\n    }\n};\n";
    }

    /**
     * @param  array<string, string>  $entries
     */
    private function makeZip(array $entries): string
    {
        $path = sys_get_temp_dir().'/cms_t9_'.bin2hex(random_bytes(4)).'.zip';
        $zip = new ZipArchive;
        $zip->open($path, ZipArchive::CREATE);
        foreach ($entries as $name => $content) {
            $zip->addFromString($name, $content);
        }
        $zip->close();

        return $path;
    }
}
