<?php

declare(strict_types=1);

namespace Tests\Feature;

use Core\DependencyResolver\VersionConstraintChecker;
use Core\Lifecycle\PluginMigrationManager;
use Core\PluginDiscovery\Autoload\PluginClassLoader;
use Core\PluginDiscovery\Exceptions\InvalidManifestException;
use Core\PluginDiscovery\ManifestValidator;
use Core\PluginDiscovery\PluginDiscovery;
use Core\PluginManager\Exceptions\UnsatisfiedPluginRequirementsException;
use Core\PluginManager\PluginManager;
use Core\PluginRegistry\PluginRegistry;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * P9-T6 / ADR-0010 — SemVer constraints of dependencies, platform
 * compatibility (cms, php, laravel), Composer versions and conflicts.
 */
class PluginVersionConstraintsTest extends TestCase
{
    use RefreshDatabase;

    private string $pluginsDir;

    private PluginDiscovery $discovery;

    private PluginRegistry $registry;

    private PluginManager $manager;

    protected function setUp(): void
    {
        parent::setUp();

        $this->pluginsDir = sys_get_temp_dir().DIRECTORY_SEPARATOR.'cms_version_constraints_'.bin2hex(random_bytes(6));
        mkdir($this->pluginsDir, 0777, true);
        config(['cms.plugins.path' => $this->pluginsDir, 'cms.version' => '2.0.0']);

        $this->discovery = new PluginDiscovery(new ManifestValidator, new PluginClassLoader);
        $this->registry = new PluginRegistry($this->discovery);
        $this->manager = new PluginManager($this->registry, new PluginMigrationManager, $this->app);
    }

    protected function tearDown(): void
    {
        (new Filesystem)->deleteDirectory($this->pluginsDir);
        parent::tearDown();
    }

    /**
     * @param  array<string, mixed>  $extra
     */
    private function plugin(string $id, string $version = '1.0.0', array $extra = []): void
    {
        $dir = $this->pluginsDir.DIRECTORY_SEPARATOR.$id;
        mkdir($dir, 0777, true);
        $manifest = ['id' => $id, 'name' => 'Plugin '.$id, 'version' => $version] + $extra;
        file_put_contents($dir.'/plugin.json', json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
        $this->discovery->discover();
    }

    private function enable(string $id): void
    {
        $this->manager->install($id);
        $this->manager->activate($id);
    }

    // ---------------------------------------------------------------- checker

    /**
     * @return array<string, array{string, string, bool}>
     */
    public static function constraintCases(): array
    {
        return [
            'caret match' => ['2.3.1', '^2.0', true],
            'caret next major' => ['3.0.0', '^2.0', false],
            'caret previous major' => ['1.9.9', '^2.0', false],
            'tilde' => ['1.2.9', '~1.2.0', true],
            'tilde out' => ['1.3.0', '~1.2.0', false],
            'range' => ['1.5.0', '>=1.0 <2.0', true],
            'or' => ['3.1.0', '^2.0 || ^3.0', true],
            'single pipe or' => ['3.1.0', '^2.0|^3.0', true],
            'wildcard' => ['5.0.0', '*', true],
            'invalid constraint' => ['1.0.0', 'not a constraint', false],
            'invalid version' => ['banana', '^1.0', false],
        ];
    }

    #[DataProvider('constraintCases')]
    public function test_constraint_checker(string $version, string $constraint, bool $expected): void
    {
        $this->assertSame($expected, (new VersionConstraintChecker)->satisfies($version, $constraint));
    }

    // ------------------------------------------------------------- validation

    /**
     * @return array<string, array{array<string, mixed>, string}>
     */
    public static function invalidManifests(): array
    {
        return [
            'invalid compatibility constraint' => [['compatibility' => ['cms' => 'two point oh']], 'compatibility.cms'],
            'non string compatibility' => [['compatibility' => ['php' => 8]], 'compatibility.php'],
            'invalid dependency constraint' => [['dependencies' => ['vendor.other' => '>>1']], 'dependencies.vendor.other'],
            'invalid dependency id' => [['dependencies' => ['Not An Id' => '^1.0']], 'dependencies'],
            'self dependency' => [['dependencies' => ['vendor.self' => '^1.0']], 'dependencies'],
            'dependencies as list' => [['dependencies' => ['vendor.other']], 'dependencies'],
            'invalid conflict id' => [['conflicts' => ['../evil']], 'conflicts'],
            'self conflict' => [['conflicts' => ['vendor.self']], 'conflicts'],
            'conflicts as object' => [['conflicts' => ['vendor.other' => '^1.0']], 'conflicts'],
            'invalid composer constraint' => [['requirements' => ['composer' => ['vendor/pkg' => 'latest!']]], 'requirements.composer'],
            'invalid composer package' => [['requirements' => ['composer' => ['../../pkg' => '^1.0']]], 'requirements.composer'],
        ];
    }

    /**
     * @param  array<string, mixed>  $extra
     */
    #[DataProvider('invalidManifests')]
    public function test_manifest_with_invalid_relations_is_rejected(array $extra, string $field): void
    {
        $this->expectException(InvalidManifestException::class);
        $this->expectExceptionMessage($field);

        (new ManifestValidator)->validate(['id' => 'vendor.self', 'name' => 'Self', 'version' => '1.0.0'] + $extra);
    }

    public function test_manifest_with_valid_relations_is_accepted(): void
    {
        $manifest = (new ManifestValidator)->validate([
            'id' => 'vendor.self',
            'name' => 'Self',
            'version' => '1.0.0',
            'compatibility' => ['cms' => '^2.0', 'php' => '>=8.3', 'laravel' => '^12.0 || ^13.0'],
            'dependencies' => ['vendor.base' => '~1.2'],
            'conflicts' => ['vendor.legacy', 'vendor.legacy'],
            'requirements' => ['composer' => ['composer/semver' => '^3.0', 'ext-json' => '*']],
        ]);

        $this->assertSame(['vendor.base' => '~1.2'], $manifest->getDependencies());
        $this->assertSame(['vendor.legacy'], $manifest->getConflicts());
        $this->assertSame(['composer/semver' => '^3.0', 'ext-json' => '*'], $manifest->getComposerRequirements());
    }

    // ---------------------------------------------------------- compatibility

    /**
     * @return array<string, array{array<string, string>, string}>
     */
    public static function incompatiblePlatforms(): array
    {
        return [
            'cms major mismatch' => [['cms' => '^1.0'], 'cms ^1.0 (2.0.0)'],
            'php too old' => [['php' => '^7.4'], 'php ^7.4'],
            'laravel mismatch' => [['laravel' => '^10.0'], 'laravel ^10.0'],
        ];
    }

    /**
     * @param  array<string, string>  $compatibility
     */
    #[DataProvider('incompatiblePlatforms')]
    public function test_incompatible_plugin_is_neither_installed_nor_activated(array $compatibility, string $expected): void
    {
        $this->plugin('vendor.incompatible', '1.0.0', ['compatibility' => $compatibility]);

        try {
            $this->manager->install('vendor.incompatible');
            $this->fail('Installation of an incompatible plugin must be refused.');
        } catch (UnsatisfiedPluginRequirementsException $e) {
            $this->assertStringContainsString('Cannot install', $e->getMessage());
            $this->assertStringContainsString($expected, $e->getMessage());
            $this->assertTrue($e->getHealth()->hasCompatibilityIssues());
        }

        $this->assertFalse($this->registry->isInstalled('vendor.incompatible'));
    }

    public function test_compatible_plugin_installs_and_unknown_platform_keys_are_ignored(): void
    {
        $this->plugin('vendor.compatible', '1.0.0', ['compatibility' => [
            'cms' => '^2.0',
            'php' => '>='.PHP_MAJOR_VERSION.'.'.PHP_MINOR_VERSION,
            'laravel' => '>=11.0',
            'wordpress' => '^6.0',
        ]]);

        $this->enable('vendor.compatible');

        $this->assertTrue($this->registry->isActive('vendor.compatible'));
        $health = $this->manager->checkRequirementsHealth('vendor.compatible');
        $this->assertFalse($health->getCompatibility()['wordpress']['checked']);
        $this->assertTrue($health->getCompatibility()['cms']['satisfied']);
    }

    // ----------------------------------------------------------- dependencies

    public function test_dependency_in_an_incompatible_version_blocks_activation(): void
    {
        $this->plugin('vendor.base', '1.4.0');
        $this->plugin('vendor.needs-v2', '1.0.0', ['dependencies' => ['vendor.base' => '^2.0']]);
        $this->enable('vendor.base');
        $this->manager->install('vendor.needs-v2');

        try {
            $this->manager->activate('vendor.needs-v2');
            $this->fail('Activation with an incompatible dependency version must be refused.');
        } catch (UnsatisfiedPluginRequirementsException $e) {
            $this->assertStringContainsString('vendor.base ^2.0 (1.4.0)', $e->getMessage());
        }

        $dependency = $this->manager->checkRequirementsHealth('vendor.needs-v2')->getPluginDependencies()['vendor.base'];
        $this->assertSame('incompatible', $dependency['status']);
        $this->assertSame('1.4.0', $dependency['installed_version']);
        $this->assertFalse($this->registry->isActive('vendor.needs-v2'));
    }

    public function test_dependency_in_a_matching_version_allows_activation(): void
    {
        $this->plugin('vendor.base', '1.4.0');
        $this->plugin('vendor.needs-v1', '1.0.0', ['dependencies' => ['vendor.base' => '~1.2']]);
        $this->enable('vendor.base');
        $this->enable('vendor.needs-v1');

        $this->assertTrue($this->registry->isActive('vendor.needs-v1'));
    }

    // -------------------------------------------------------------- conflicts

    public function test_declared_conflict_with_an_active_plugin_blocks_activation(): void
    {
        $this->plugin('vendor.legacy');
        $this->plugin('vendor.modern', '1.0.0', ['conflicts' => ['vendor.legacy']]);
        $this->enable('vendor.legacy');
        $this->manager->install('vendor.modern');

        try {
            $this->manager->activate('vendor.modern');
            $this->fail('Activation next to a conflicting plugin must be refused.');
        } catch (UnsatisfiedPluginRequirementsException $e) {
            $this->assertStringContainsString('vendor.legacy', $e->getMessage());
            $this->assertTrue($e->getHealth()->hasConflicts());
        }

        $this->assertFalse($this->registry->isActive('vendor.modern'));
    }

    public function test_conflict_declared_by_an_active_plugin_is_enforced_in_reverse(): void
    {
        $this->plugin('vendor.modern', '1.0.0', ['conflicts' => ['vendor.legacy']]);
        $this->plugin('vendor.legacy');
        $this->enable('vendor.modern');
        $this->manager->install('vendor.legacy');

        $health = $this->manager->checkRequirementsHealth('vendor.legacy');
        $this->assertSame('vendor.modern', $health->getActiveConflicts()['vendor.modern']['declared_by']);

        $this->expectException(UnsatisfiedPluginRequirementsException::class);
        $this->manager->activate('vendor.legacy');
    }

    public function test_conflict_with_an_inactive_plugin_does_not_block(): void
    {
        $this->plugin('vendor.legacy');
        $this->plugin('vendor.modern', '1.0.0', ['conflicts' => ['vendor.legacy']]);
        $this->manager->install('vendor.legacy');

        $this->enable('vendor.modern');

        $this->assertTrue($this->registry->isActive('vendor.modern'));
        $this->assertFalse($this->manager->checkRequirementsHealth('vendor.modern')->getConflicts()['vendor.legacy']['is_active']);
    }

    // -------------------------------------------------------------- composer

    public function test_installed_composer_package_in_wrong_version_blocks_activation(): void
    {
        $this->plugin('vendor.old-semver', '1.0.0', ['requirements' => ['composer' => ['composer/semver' => '^1.0']]]);

        $health = $this->manager->checkRequirementsHealth('vendor.old-semver');
        $outdated = $health->getOutdatedComposerPackages();
        $this->assertArrayHasKey('composer/semver', $outdated);
        $this->assertNotNull($outdated['composer/semver']['installed']);
        $this->assertStringContainsString('incompatible version', $health->getSummaryMessage());

        $this->manager->install('vendor.old-semver');
        $this->expectException(UnsatisfiedPluginRequirementsException::class);
        $this->manager->activate('vendor.old-semver');
    }

    public function test_composer_package_and_php_extension_in_matching_versions_are_satisfied(): void
    {
        $this->plugin('vendor.good-deps', '1.0.0', ['requirements' => ['composer' => [
            'composer/semver' => '^3.0',
            'ext-json' => '*',
        ]]]);

        $this->enable('vendor.good-deps');

        $this->assertTrue($this->registry->isActive('vendor.good-deps'));
    }

    public function test_missing_php_extension_is_reported(): void
    {
        $this->plugin('vendor.needs-ext', '1.0.0', ['requirements' => ['composer' => ['ext-lcms_does_not_exist' => '*']]]);

        $this->assertArrayHasKey('ext-lcms_does_not_exist', $this->manager->checkRequirementsHealth('vendor.needs-ext')->getMissingComposerPackages());
    }

    // ------------------------------------------------- stale stored manifests

    public function test_plugin_installed_before_the_manifest_fix_can_still_be_reactivated(): void
    {
        $this->plugin('vendor.upgraded', '1.0.0', ['compatibility' => ['cms' => '^2.0']]);
        $this->enable('vendor.upgraded');
        $this->manager->deactivate('vendor.upgraded');

        // Simulate the copy stored at install time by an older release (cms ^1.0).
        $record = $this->registry->find('vendor.upgraded');
        $this->assertNotNull($record);
        $stale = $record->manifest;
        $stale['compatibility'] = ['cms' => '^1.0'];
        $record->manifest = $stale;
        $record->save();

        $this->assertFalse($this->manager->checkRequirementsHealth('vendor.upgraded')->hasCompatibilityIssues());

        $this->manager->activate('vendor.upgraded');

        $refreshed = $this->registry->find('vendor.upgraded');
        $this->assertNotNull($refreshed);
        $this->assertTrue($refreshed->is_active);
        $this->assertSame(['cms' => '^2.0'], $refreshed->manifest['compatibility']);
    }

    public function test_dependency_version_is_read_from_disk_not_from_the_install_snapshot(): void
    {
        $this->plugin('vendor.base', '1.0.0');
        $this->enable('vendor.base');

        // The base plugin files are updated to 2.0.0 on disk; the stored record still says 1.0.0.
        $manifestFile = $this->pluginsDir.'/vendor.base/plugin.json';
        file_put_contents($manifestFile, (string) json_encode(['id' => 'vendor.base', 'name' => 'Base', 'version' => '2.0.0']));
        $this->discovery->discover();

        $this->plugin('vendor.needs-v2', '1.0.0', ['dependencies' => ['vendor.base' => '^2.0']]);

        $this->enable('vendor.needs-v2');
        $this->assertTrue($this->registry->isActive('vendor.needs-v2'));
    }

    // ------------------------------------------------------ bundled plugins & UI

    public function test_every_bundled_plugin_is_compatible_with_the_current_platform(): void
    {
        // Use the version the application really ships with, not the test default.
        $cmsConfig = require base_path('config/cms.php');
        config(['cms.version' => (string) $cmsConfig['version']]);
        $validator = new ManifestValidator;
        $checker = new VersionConstraintChecker;
        $platform = $this->manager->platformVersions();

        $manifests = glob(base_path('Plugins/*/plugin.json')) ?: [];
        $this->assertNotEmpty($manifests);

        foreach ($manifests as $file) {
            $manifest = $validator->validateFile($file);
            foreach ($manifest->getCompatibility() as $key => $constraint) {
                if (isset($platform[$key])) {
                    $this->assertTrue(
                        $checker->satisfies($platform[$key], $constraint),
                        "{$manifest->getId()} declares {$key} {$constraint}, incompatible with {$platform[$key]}."
                    );
                }
            }
        }
    }

    public function test_plugin_detail_page_shows_incompatible_dependency_and_conflict(): void
    {
        $this->plugin('vendor.base', '1.4.0');
        $this->plugin('vendor.needs-v2', '1.0.0', [
            'dependencies' => ['vendor.base' => '^2.0'],
            'conflicts' => ['vendor.legacy'],
            'compatibility' => ['cms' => '^2.0'],
        ]);

        $this->actingAs($this->createSuperAdmin())
            ->get('/admin/plugins/vendor.needs-v2')
            ->assertOk()
            ->assertSee('Incompatible version')
            ->assertSee('installed 1.4.0', false)
            ->assertSee('vendor.legacy');
    }
}
