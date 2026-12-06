<?php

declare(strict_types=1);

namespace Tests\Feature\Plugins;

use Composer\Autoload\ClassLoader;
use Core\Models\User;
use Core\Permissions\Services\PluginPermissionSynchronizer;
use Core\PluginDiscovery\Autoload\PluginClassLoader;
use Core\PluginDiscovery\ManifestValidator;
use Core\PluginDiscovery\PluginDiscovery;
use Core\PluginManager\PluginManager;
use Core\RBAC\Models\Permission;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\ServiceProvider;
use Tests\TestCase;

/**
 * P9-T7 / ADR-0011: plugin discovery memo + cache file, permission sync limited
 * to transitions (and to fingerprint changes at boot).
 */
class PluginDiscoveryCacheTest extends TestCase
{
    use RefreshDatabase;

    private string $pluginsDir;

    private string $cacheFile;

    protected function setUp(): void
    {
        parent::setUp();

        $root = sys_get_temp_dir().'/cms_discovery_cache_'.uniqid();
        $this->pluginsDir = $root.'/plugins';
        $this->cacheFile = $root.'/cache/cms_plugins.php';
        mkdir($this->pluginsDir, 0777, true);

        config([
            'cms.plugins.path' => $this->pluginsDir,
            'cms.plugins.cache_path' => $this->cacheFile,
        ]);
        $this->discovery()->forget();
    }

    protected function tearDown(): void
    {
        $this->deleteDirectory(dirname($this->pluginsDir));
        parent::tearDown();
    }

    public function test_all_is_memoized_while_discover_always_rescans(): void
    {
        $this->createPlugin('acme.one');
        $discovery = $this->discovery();

        $this->assertSame(['acme.one'], $discovery->all()->keys()->all());

        $this->createPlugin('acme.two');
        $this->assertSame(['acme.one'], $discovery->all()->keys()->all(), 'all() must not rescan the disk.');

        $this->assertEqualsCanonicalizing(['acme.one', 'acme.two'], $discovery->discover()->keys()->all());
        $this->assertEqualsCanonicalizing(['acme.one', 'acme.two'], $discovery->all()->keys()->all(), 'discover() refreshes the memo.');
    }

    public function test_cache_file_is_served_without_scanning_the_disk(): void
    {
        $this->createPlugin('acme.cached', ['psr-4' => ['Acme\\Cached\\' => 'src/']]);
        $built = $this->discovery()->cache();

        $this->assertSame(['acme.cached'], $built->keys()->all());
        $this->assertFileExists($this->cacheFile);

        // The manifest disappears from disk: a new process still boots from the cache.
        unlink($this->pluginsDir.'/acme.cached/plugin.json');

        $loader = new PluginClassLoader(new ClassLoader);
        $fresh = new PluginDiscovery(app(ManifestValidator::class), $loader);
        $plugins = $fresh->all();

        $this->assertSame(['acme.cached'], $plugins->keys()->all());
        $this->assertSame('Acme cached', $plugins->get('acme.cached')?->getManifest()->getName());
        $this->assertSame(str_replace('\\', '/', $this->pluginsDir).'/acme.cached', $plugins->get('acme.cached')?->getPath());
        $this->assertArrayNotHasKey('Acme\\Cached\\', $loader->getRegisteredPrefixes(), 'Discovery never registers autoloading (P9-T8).');

        $cachedPlugin = $plugins->get('acme.cached');
        $this->assertNotNull($cachedPlugin);
        $fresh->registerAutoload($cachedPlugin);
        $this->assertArrayHasKey('Acme\\Cached\\', $loader->getRegisteredPrefixes(), 'Autoload can be registered from cached data.');
    }

    public function test_cache_built_for_another_plugins_directory_is_ignored(): void
    {
        $this->createPlugin('acme.one');
        $this->discovery()->cache();

        $otherDir = dirname($this->pluginsDir).'/other';
        mkdir($otherDir.'/acme.other', 0777, true);
        file_put_contents($otherDir.'/acme.other/plugin.json', (string) json_encode(['id' => 'acme.other', 'name' => 'Other', 'version' => '1.0.0']));

        $fresh = new PluginDiscovery(app(ManifestValidator::class), new PluginClassLoader(new ClassLoader));

        $this->assertSame(['acme.other'], $fresh->all($otherDir)->keys()->all());
        $this->assertFalse($fresh->isCached($otherDir));
        $this->assertTrue($fresh->isCached());
    }

    public function test_malformed_cache_file_is_ignored_and_the_disk_is_scanned(): void
    {
        $this->createPlugin('acme.one');
        mkdir(dirname($this->cacheFile), 0777, true);
        file_put_contents($this->cacheFile, '<?php return ["format" => 999, "base_path" => "x", "plugins" => []];');

        $fresh = new PluginDiscovery(app(ManifestValidator::class), new PluginClassLoader(new ClassLoader));
        $this->assertSame(['acme.one'], $fresh->all()->keys()->all());

        file_put_contents($this->cacheFile, '<?php return ["format" => '.PluginDiscovery::CACHE_FORMAT.', "base_path" => '.var_export(str_replace('\\', '/', $this->pluginsDir), true).', "plugins" => ["bad" => "entry"]];');
        $fresh2 = new PluginDiscovery(app(ManifestValidator::class), new PluginClassLoader(new ClassLoader));
        $this->assertSame(['acme.one'], $fresh2->all()->keys()->all());
    }

    public function test_discover_rewrites_an_existing_cache_but_never_creates_one(): void
    {
        $this->createPlugin('acme.one');
        $this->discovery()->discover();
        $this->assertFileDoesNotExist($this->cacheFile, 'A plain scan must not create the cache.');

        $this->discovery()->cache();
        $this->createPlugin('acme.two');
        $this->discovery()->discover();

        $fresh = new PluginDiscovery(app(ManifestValidator::class), new PluginClassLoader(new ClassLoader));
        $this->assertEqualsCanonicalizing(['acme.one', 'acme.two'], $fresh->all()->keys()->all());
    }

    public function test_clear_cache_removes_the_file_and_the_memo(): void
    {
        $this->createPlugin('acme.one');
        $discovery = $this->discovery();
        $discovery->cache();
        $this->createPlugin('acme.two');

        $this->assertTrue($discovery->clearCache());
        $this->assertFileDoesNotExist($this->cacheFile);
        $this->assertFalse($discovery->clearCache());
        $this->assertEqualsCanonicalizing(['acme.one', 'acme.two'], $discovery->all()->keys()->all());
    }

    public function test_relative_cache_path_is_resolved_against_the_project_root(): void
    {
        config(['cms.plugins.cache_path' => 'storage/framework/testing/cms_plugins_relative.php']);

        $this->assertSame(base_path('storage/framework/testing/cms_plugins_relative.php'), $this->discovery()->getCachePath());
    }

    public function test_cache_and_clear_commands_and_optimize_integration(): void
    {
        $this->createPlugin('acme.one');

        $this->artisan('cms:plugin:cache')->assertSuccessful();
        $this->assertFileExists($this->cacheFile);

        $this->artisan('cms:plugin:clear')->assertSuccessful();
        $this->assertFileDoesNotExist($this->cacheFile);

        $this->assertSame('cms:plugin:cache', ServiceProvider::$optimizeCommands['cms-plugins'] ?? null);
        $this->assertSame('cms:plugin:clear', ServiceProvider::$optimizeClearCommands['cms-plugins'] ?? null);
    }

    public function test_class_loader_registration_is_idempotent(): void
    {
        $composer = new ClassLoader;
        $loader = new PluginClassLoader($composer);

        $loader->register('Acme\\Blog', '/plugins/acme.blog/src');
        $loader->register('Acme\\Blog\\', '/plugins/acme.blog/src/');
        $loader->register('Acme\\Blog', '/plugins/acme.blog/other');

        $this->assertSame(
            ['Acme\\Blog\\' => ['/plugins/acme.blog/src/', '/plugins/acme.blog/other/']],
            $loader->getRegisteredPrefixes()
        );
        $this->assertSame(['/plugins/acme.blog/src/', '/plugins/acme.blog/other/'], $composer->getPrefixesPsr4()['Acme\\Blog\\']);
    }

    public function test_install_rescans_even_when_discovery_is_memoized(): void
    {
        $this->discovery()->all();
        $this->createPlugin('acme.late');

        $record = app(PluginManager::class)->install('acme.late');

        $this->assertSame('acme.late', $record->id);
    }

    public function test_admin_plugin_list_shows_a_plugin_copied_after_the_cache_was_built(): void
    {
        $this->seed(RoleSeeder::class);
        /** @var User $user */
        $user = $this->createSuperAdmin();

        $this->createPlugin('acme.one');
        $this->discovery()->cache();
        $this->createPlugin('acme.manual');

        $this->actingAs($user)->get('/admin/plugins')->assertOk()->assertSee('acme.manual');

        $fresh = new PluginDiscovery(app(ManifestValidator::class), new PluginClassLoader(new ClassLoader));
        $this->assertArrayHasKey('acme.manual', $fresh->all()->all(), 'The admin listing refreshed the cache file.');
    }

    public function test_boot_does_not_resync_permissions_while_the_fingerprint_is_unchanged(): void
    {
        $this->createPlugin('acme.perms', [], [['key' => 'acme.perms.manage', 'label' => 'Gérer']]);
        $manager = app(PluginManager::class);
        $manager->install('acme.perms');
        $manager->activate('acme.perms');

        $manager->boot(); // first boot after the transition stores the fingerprint

        Permission::create(['name' => 'Orphan', 'slug' => 'ghost.orphan', 'group' => 'Ghost', 'plugin_id' => 'acme.ghost']);

        $manager->boot();
        $this->assertDatabaseHas('permissions', ['slug' => 'ghost.orphan']); // no database write on a steady-state boot

        /** @var PluginPermissionSynchronizer $sync */
        $sync = app(PluginPermissionSynchronizer::class);
        $sync->forgetFingerprint();
        $manager->boot();

        $this->assertDatabaseMissing('permissions', ['slug' => 'ghost.orphan']);
        $this->assertDatabaseHas('permissions', ['slug' => 'acme.perms.manage']);
    }

    public function test_boot_resyncs_when_the_declared_permissions_change(): void
    {
        $this->createPlugin('acme.perms', [], [['key' => 'acme.perms.manage', 'label' => 'Gérer']]);
        $manager = app(PluginManager::class);
        $manager->install('acme.perms');
        $manager->activate('acme.perms');
        $manager->boot();

        // The stored manifest snapshot gains a permission (e.g. after an update + reactivation path).
        $record = $manager->getRegistry()->find('acme.perms');
        $this->assertNotNull($record);
        $manifest = $record->manifest;
        $manifest['permissions'][] = ['key' => 'acme.perms.export', 'label' => 'Exporter'];
        $record->manifest = $manifest;
        $record->save();

        $manager->boot();

        $this->assertDatabaseHas('permissions', ['slug' => 'acme.perms.export', 'plugin_id' => 'acme.perms']);
    }

    public function test_role_forms_do_not_write_to_the_database(): void
    {
        $this->seed(RoleSeeder::class);
        /** @var User $user */
        $user = $this->createSuperAdmin();
        Permission::create(['name' => 'Orphan', 'slug' => 'ghost.orphan', 'group' => 'Ghost', 'plugin_id' => 'acme.ghost']);

        $this->actingAs($user)->get('/admin/roles/create')->assertOk()->assertDontSee('ghost.orphan');

        $this->assertDatabaseHas('permissions', ['slug' => 'ghost.orphan']);
    }

    private function discovery(): PluginDiscovery
    {
        return app(PluginDiscovery::class);
    }

    /**
     * @param  array<string, mixed>  $autoload
     * @param  list<array{key: string, label: string}>  $permissions
     */
    private function createPlugin(string $id, array $autoload = [], array $permissions = []): void
    {
        $dir = $this->pluginsDir.'/'.$id;
        mkdir($dir, 0777, true);

        $manifest = [
            'id' => $id,
            'name' => ucfirst(str_replace('.', ' ', $id)),
            'version' => '1.0.0',
            'description' => 'Discovery cache test plugin',
            'permissions' => $permissions,
        ];
        if ($autoload !== []) {
            $manifest['autoload'] = $autoload;
        }

        file_put_contents($dir.'/plugin.json', (string) json_encode($manifest, JSON_PRETTY_PRINT));
    }

    private function deleteDirectory(string $dir): void
    {
        if (! is_dir($dir)) {
            return;
        }

        foreach (array_diff(scandir($dir) ?: [], ['.', '..']) as $file) {
            $path = $dir.'/'.$file;
            is_dir($path) ? $this->deleteDirectory($path) : unlink($path);
        }
        rmdir($dir);
    }
}
