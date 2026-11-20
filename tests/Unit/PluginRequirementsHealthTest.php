<?php

declare(strict_types=1);

namespace Tests\Unit;

use Core\Lifecycle\PluginMigrationManager;
use Core\PluginDiscovery\Autoload\PluginClassLoader;
use Core\PluginDiscovery\ManifestValidator;
use Core\PluginDiscovery\PluginDiscovery;
use Core\PluginManager\Exceptions\UnsatisfiedPluginRequirementsException;
use Core\PluginManager\PluginManager;
use Core\PluginRegistry\PluginRegistry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PluginRequirementsHealthTest extends TestCase
{
    use RefreshDatabase;

    private string $tempPluginsDir;

    private PluginDiscovery $discovery;

    private PluginRegistry $registry;

    private PluginManager $manager;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tempPluginsDir = sys_get_temp_dir().'/cms_req_health_test_'.uniqid();
        mkdir($this->tempPluginsDir, 0777, true);

        $classLoader = new PluginClassLoader;
        $validator = new ManifestValidator;
        $migrationManager = new PluginMigrationManager;
        $this->discovery = new PluginDiscovery($validator, $classLoader);
        $this->registry = new PluginRegistry($this->discovery);
        $this->manager = new PluginManager($this->registry, $migrationManager, $this->app);

        config(['cms.plugins.path' => $this->tempPluginsDir]);
    }

    protected function tearDown(): void
    {
        $this->deleteDirectory($this->tempPluginsDir);
        parent::tearDown();
    }

    public function test_plugin_without_requirements_is_satisfied(): void
    {
        $this->createPlugin('lcmscore.simple-plugin', [
            'id' => 'lcmscore.simple-plugin',
            'name' => 'Simple Plugin',
            'version' => '1.0.0',
        ]);

        $health = $this->manager->checkRequirementsHealth('lcmscore.simple-plugin');

        $this->assertTrue($health->isSatisfied());
        $this->assertFalse($health->hasComposerIssues());
        $this->assertFalse($health->hasPluginIssues());
        $this->assertEmpty($health->getComposerPackages());
        $this->assertEmpty($health->getPluginDependencies());
    }

    public function test_plugin_with_missing_composer_package_fails_health_and_activation(): void
    {
        $this->createPlugin('lcmscore.composer-missing', [
            'id' => 'lcmscore.composer-missing',
            'name' => 'Composer Missing Plugin',
            'version' => '1.0.0',
            'requirements' => [
                'composer' => [
                    'dummy/fake-nonexistent-package' => '^2.0',
                ],
            ],
        ]);

        $health = $this->manager->checkRequirementsHealth('lcmscore.composer-missing');

        $this->assertFalse($health->isSatisfied());
        $this->assertTrue($health->hasComposerIssues());
        $this->assertArrayHasKey('dummy/fake-nonexistent-package', $health->getMissingComposerPackages());
        $this->assertStringContainsString('dummy/fake-nonexistent-package', $health->getSummaryMessage());

        $this->manager->install('lcmscore.composer-missing');

        $this->expectException(UnsatisfiedPluginRequirementsException::class);
        $this->manager->activate('lcmscore.composer-missing');
    }

    public function test_plugin_with_missing_plugin_dependency_fails_health_and_activation(): void
    {
        $this->createPlugin('lcmscore.plugin-missing-dep', [
            'id' => 'lcmscore.plugin-missing-dep',
            'name' => 'Plugin Missing Dep',
            'version' => '1.0.0',
            'dependencies' => [
                'lcmscore.uninstalled-package' => '^1.0',
            ],
        ]);

        $health = $this->manager->checkRequirementsHealth('lcmscore.plugin-missing-dep');

        $this->assertFalse($health->isSatisfied());
        $this->assertTrue($health->hasPluginIssues());
        $this->assertArrayHasKey('lcmscore.uninstalled-package', $health->getMissingPluginDependencies());

        $this->manager->install('lcmscore.plugin-missing-dep');

        $this->expectException(UnsatisfiedPluginRequirementsException::class);
        $this->manager->activate('lcmscore.plugin-missing-dep');
    }

    public function test_plugin_with_inactive_plugin_dependency_fails_health_until_dependency_is_activated(): void
    {
        // Create base plugin (will be installed but disabled)
        $this->createPlugin('lcmscore.prerequisite-dep', [
            'id' => 'lcmscore.prerequisite-dep',
            'name' => 'Prerequisite Dep',
            'version' => '1.0.0',
        ]);

        // Create consumer plugin
        $this->createPlugin('lcmscore.consumer-plugin', [
            'id' => 'lcmscore.consumer-plugin',
            'name' => 'Consumer Plugin',
            'version' => '1.0.0',
            'dependencies' => [
                'lcmscore.prerequisite-dep' => '^1.0',
            ],
        ]);

        $this->manager->install('lcmscore.prerequisite-dep');
        $this->manager->install('lcmscore.consumer-plugin');

        // Check health when prerequisite is NOT active
        $healthBefore = $this->manager->checkRequirementsHealth('lcmscore.consumer-plugin');
        $this->assertFalse($healthBefore->isSatisfied());
        $this->assertArrayHasKey('lcmscore.prerequisite-dep', $healthBefore->getInactivePluginDependencies());

        // Attempt activation should fail
        try {
            $this->manager->activate('lcmscore.consumer-plugin');
            $this->fail('Activation should have thrown UnsatisfiedPluginRequirementsException');
        } catch (UnsatisfiedPluginRequirementsException $e) {
            $this->assertSame('lcmscore.consumer-plugin', $e->getPluginId());
        }

        // Activate prerequisite
        $this->manager->activate('lcmscore.prerequisite-dep');

        // Now health should be satisfied
        $healthAfter = $this->manager->checkRequirementsHealth('lcmscore.consumer-plugin');
        $this->assertTrue($healthAfter->isSatisfied());

        // Activation should succeed
        $record = $this->manager->activate('lcmscore.consumer-plugin');
        $this->assertTrue($record->is_active);
    }

    /**
     * @param  array<string, mixed>  $manifest
     */
    private function createPlugin(string $id, array $manifest): void
    {
        $dir = $this->tempPluginsDir.'/'.$id;
        mkdir($dir, 0777, true);

        if (! isset($manifest['autoload'])) {
            $manifest['autoload'] = [
                'psr-4' => [
                    'TestPlugin\\'.str_replace(['.', '-'], '', $id).'\\' => 'src/',
                ],
            ];
        }

        file_put_contents(
            $dir.'/plugin.json',
            json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)
        );

        $this->discovery->discover();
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
