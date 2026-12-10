<?php

declare(strict_types=1);

namespace Tests\Unit;

use Core\Plugin\Autoload\PluginClassLoader;
use Core\Plugin\Discovery\DiscoveredPlugin;
use Core\Plugin\Discovery\ManifestValidator;
use Core\Plugin\Discovery\PluginDiscovery;
use Illuminate\Support\Collection;
use Tests\TestCase;

class PluginDiscoveryTest extends TestCase
{
    private string $tempPluginsDir;

    private PluginClassLoader $classLoader;

    private PluginDiscovery $discovery;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tempPluginsDir = sys_get_temp_dir().'/cms_test_plugins_'.uniqid();
        mkdir($this->tempPluginsDir, 0777, true);

        $this->classLoader = new PluginClassLoader;
        $validator = new ManifestValidator;
        $this->discovery = new PluginDiscovery($validator, $this->classLoader);
    }

    protected function tearDown(): void
    {
        $this->deleteDirectory($this->tempPluginsDir);
        parent::tearDown();
    }

    public function test_returns_empty_collection_when_directory_does_not_exist(): void
    {
        $result = $this->discovery->discover($this->tempPluginsDir.'/non_existent');

        $this->assertInstanceOf(Collection::class, $result);
        $this->assertTrue($result->isEmpty());
    }

    public function test_discovers_valid_plugin_and_registers_psr4_mapping(): void
    {
        $pluginDir = $this->tempPluginsDir.'/demo-hello';
        mkdir($pluginDir.'/src', 0777, true);

        file_put_contents($pluginDir.'/plugin.json', json_encode([
            'id' => 'lcmscore.demo-hello',
            'name' => 'LCMS Core Demo Hello',
            'version' => '1.0.0',
            'autoload' => [
                'psr-4' => [
                    'Plugins\\DemoHello\\' => 'src/',
                ],
            ],
        ]));

        $discovered = $this->discovery->discover($this->tempPluginsDir);

        $this->assertTrue($discovered->has('lcmscore.demo-hello'));

        /** @var DiscoveredPlugin $plugin */
        $plugin = $discovered->get('lcmscore.demo-hello');
        $this->assertInstanceOf(DiscoveredPlugin::class, $plugin);
        $this->assertEquals('lcmscore.demo-hello', $plugin->getManifest()->getId());
        $this->assertEquals('AVAILABLE', $plugin->getState());
        $this->assertFalse($plugin->isActive());
        $this->assertEquals(str_replace('\\', '/', $pluginDir), $plugin->getPath());

        // P9-T8: discovery alone never makes a plugin's classes autoloadable.
        $this->assertArrayNotHasKey('Plugins\\DemoHello\\', $this->classLoader->getRegisteredPrefixes());

        // Explicit registration (done by PluginManager for active plugins).
        $this->discovery->registerAutoload($plugin);
        $registered = $this->classLoader->getRegisteredPrefixes();
        $this->assertArrayHasKey('Plugins\\DemoHello\\', $registered);
        $this->assertStringContainsString('/src/', $registered['Plugins\\DemoHello\\'][0]);
    }

    public function test_skips_invalid_plugin_manifests_without_crashing(): void
    {
        // 1. Valid plugin
        $validDir = $this->tempPluginsDir.'/valid-plugin';
        mkdir($validDir, 0777, true);
        file_put_contents($validDir.'/plugin.json', json_encode([
            'id' => 'lcmscore.valid-plugin',
            'name' => 'Valid Plugin',
            'version' => '1.0.0',
        ]));

        // 2. Corrupted JSON plugin
        $corruptDir = $this->tempPluginsDir.'/corrupt-plugin';
        mkdir($corruptDir, 0777, true);
        file_put_contents($corruptDir.'/plugin.json', '{invalid json syntax}');

        // 3. Path traversal attempt plugin
        $traversalDir = $this->tempPluginsDir.'/traversal-plugin';
        mkdir($traversalDir, 0777, true);
        file_put_contents($traversalDir.'/plugin.json', json_encode([
            'id' => 'lcmscore.traversal-plugin',
            'name' => 'Traversal Plugin',
            'version' => '1.0.0',
            'routes' => [
                'web' => '../sensitive.php',
            ],
        ]));

        $discovered = $this->discovery->discover($this->tempPluginsDir);

        $this->assertCount(1, $discovered);
        $this->assertTrue($discovered->has('lcmscore.valid-plugin'));
        $this->assertFalse($discovered->has('lcmscore.traversal-plugin'));
    }

    public function test_discovers_nested_vendor_structure_and_skips_empty_folders(): void
    {
        // Empty folder
        mkdir($this->tempPluginsDir.'/empty-folder', 0777, true);

        // Nested vendor folder: Plugins/lcmscore/nested-tool/plugin.json
        $nestedPluginDir = $this->tempPluginsDir.'/lcmscore/nested-tool';
        mkdir($nestedPluginDir, 0777, true);
        file_put_contents($nestedPluginDir.'/plugin.json', json_encode([
            'id' => 'lcmscore.nested-tool',
            'name' => 'LCMS Core Nested Tool',
            'version' => '2.0.0',
        ]));

        $discovered = $this->discovery->discover($this->tempPluginsDir);

        $this->assertCount(1, $discovered);
        $this->assertTrue($discovered->has('lcmscore.nested-tool'));
    }

    public function test_discovers_plugins_in_directory_name_order_whatever_the_filesystem(): void
    {
        // Created out of order. The filesystem may list them in any order
        // (alphabetical on NTFS, hash order on ext4): discovery sorts the names,
        // at the top level and inside vendor folders.
        $layout = [
            'echo' => 'test.echo',
            'alpha' => 'test.alpha',
            'vendor-b/bravo' => 'test.bravo',
            'delta' => 'test.delta',
            'vendor-a/zulu' => 'test.zulu',
            'charlie' => 'test.charlie',
            'vendor-a/yankee' => 'test.yankee',
        ];

        foreach ($layout as $relativeDir => $id) {
            mkdir("{$this->tempPluginsDir}/{$relativeDir}", 0777, true);
            file_put_contents("{$this->tempPluginsDir}/{$relativeDir}/plugin.json", (string) json_encode([
                'id' => $id,
                'name' => $id,
                'version' => '1.0.0',
            ]));
        }

        $discovered = $this->discovery->discover($this->tempPluginsDir);

        $this->assertSame(
            ['test.alpha', 'test.charlie', 'test.delta', 'test.echo', 'test.yankee', 'test.zulu', 'test.bravo'],
            $discovered->keys()->all()
        );
    }

    public function test_dynamic_autoloading_instantiates_class_from_discovered_plugin(): void
    {
        $pluginDir = $this->tempPluginsDir.'/autoload-test';
        mkdir($pluginDir.'/src', 0777, true);

        file_put_contents($pluginDir.'/plugin.json', json_encode([
            'id' => 'test.autoload-sample',
            'name' => 'Autoload Sample',
            'version' => '1.0.0',
            'autoload' => [
                'psr-4' => [
                    'Plugins\\TestAutoloadSample\\' => 'src/',
                ],
            ],
        ]));

        // Create a dummy PHP class inside the plugin's src folder
        $classContent = <<<'PHP'
<?php

declare(strict_types=1);

namespace Plugins\TestAutoloadSample;

class Greeter
{
    public function greet(): string
    {
        return 'Hello from discovered plugin!';
    }
}
PHP;
        file_put_contents($pluginDir.'/src/Greeter.php', $classContent);

        $plugin = $this->discovery->discover($this->tempPluginsDir)->get('test.autoload-sample');
        $this->assertNotNull($plugin);
        $this->discovery->registerAutoload($plugin);

        // Instantiate dynamically via autoloading
        $className = 'Plugins\\TestAutoloadSample\\Greeter';
        $this->assertTrue(class_exists($className), "Expected class {$className} to be autoloadable.");

        $instance = new $className;
        $this->assertEquals('Hello from discovered plugin!', $instance->greet());
    }

    private function deleteDirectory(string $dir): void
    {
        if (! is_dir($dir)) {
            return;
        }

        $files = array_diff(scandir($dir) ?: [], ['.', '..']);
        foreach ($files as $file) {
            $path = $dir.DIRECTORY_SEPARATOR.$file;
            is_dir($path) ? $this->deleteDirectory($path) : unlink($path);
        }
        rmdir($dir);
    }
}
