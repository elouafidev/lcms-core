<?php

declare(strict_types=1);

namespace Tests\Feature\Plugins;

use Core\Contracts\Content\ContentCollection;
use Core\Contracts\Content\SearchableItem;
use Core\Contracts\ContentProviderRegistryInterface;
use Core\Contracts\HeadlessContentProviderInterface;
use Core\Contracts\SearchableProviderInterface;
use Core\Lifecycle\PluginState;
use Core\PluginDiscovery\Autoload\PluginClassLoader;
use Core\PluginDiscovery\Exceptions\InvalidManifestException;
use Core\PluginDiscovery\ManifestValidator;
use Core\PluginManager\PluginManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use InvalidArgumentException;
use Plugins\Pages\Models\Page;
use Plugins\Search\Services\SearchEngine;
use Tests\TestCase;

/**
 * P9-T8 / ADR-0012: autoload limited to active plugins, content provider
 * contracts for search / headless API, optional integrations (suggests).
 */
class ContentProvidersTest extends TestCase
{
    use RefreshDatabase;

    private PluginManager $manager;

    protected function setUp(): void
    {
        parent::setUp();

        config(['cms.plugins.path' => base_path('Plugins')]);
        $this->manager = $this->app->make(PluginManager::class);
    }

    public function test_discovered_but_inactive_plugin_classes_are_not_autoloadable(): void
    {
        $suffix = 's'.bin2hex(random_bytes(4));
        $root = $this->makeTempPlugin($suffix);
        config(['cms.plugins.path' => $root]);
        $this->manager->getRegistry()->getDiscovery()->discover();

        $prefix = "Plugins\\Autoload{$suffix}\\";
        $loader = $this->app->make(PluginClassLoader::class);

        $this->assertArrayNotHasKey($prefix, $loader->getRegisteredPrefixes());
        // Composer memoizes misses: each step probes a different class.
        $this->assertFalse(class_exists($prefix.'Before'), 'Discovery must not make an inactive plugin loadable.');

        $this->manager->install("test.autoload-{$suffix}");
        $this->manager->activate("test.autoload-{$suffix}");

        $this->assertArrayHasKey($prefix, $loader->getRegisteredPrefixes());
        $this->assertTrue(class_exists($prefix.'Probe'));

        $this->manager->deactivate("test.autoload-{$suffix}");

        $this->assertArrayNotHasKey($prefix, $loader->getRegisteredPrefixes());
        $this->assertFalse(class_exists($prefix.'Other'), 'A deactivated plugin\'s classes are no longer resolvable.');
        $this->assertSame([], $loader->getComposerLoader()?->getPrefixesPsr4()[$prefix] ?? [], 'Composer no longer maps the prefix.');

        $this->deleteDirectory($root);
    }

    public function test_boot_registers_autoload_only_for_active_plugins(): void
    {
        $suffix = 'b'.bin2hex(random_bytes(4));
        $root = $this->makeTempPlugin($suffix);
        config(['cms.plugins.path' => $root]);

        $this->manager->getRegistry()->getDiscovery()->discover();
        $this->manager->boot();
        $this->assertFalse(class_exists("Plugins\\Autoload{$suffix}\\Before"));

        $this->manager->install("test.autoload-{$suffix}");
        $this->manager->getRegistry()->find("test.autoload-{$suffix}")?->forceFill(['is_active' => true, 'state' => PluginState::ACTIVE])->save();
        $this->app->make(PluginClassLoader::class)->unregister("Plugins\\Autoload{$suffix}\\", $root."/test.autoload-{$suffix}/src");

        $this->manager->boot();
        $this->assertTrue(class_exists("Plugins\\Autoload{$suffix}\\Probe"));

        $this->deleteDirectory($root);
    }

    public function test_registry_only_exposes_providers_of_active_plugins(): void
    {
        $registry = $this->app->make(ContentProviderRegistryInterface::class);
        $provider = $this->fakeProvider('fake');

        $registry->registerSearchable('lcmscore.pages', $provider);
        $registry->registerHeadless('lcmscore.pages', $provider);

        $this->assertArrayNotHasKey('fake', $registry->searchables(), 'Plugin not installed: hidden.');
        $this->assertNull($registry->headlessFor('fakes'));

        $this->manager->install('lcmscore.pages');
        $this->manager->activate('lcmscore.pages');

        $this->assertSame($provider, $registry->searchables()['fake'] ?? null);
        $this->assertSame($provider, $registry->headlessFor('fakes'));
        $this->assertArrayHasKey('page', $registry->searchables(), 'The pages plugin registers its own provider.');
        $this->assertArrayHasKey('pages', $registry->headless());

        $this->manager->deactivate('lcmscore.pages');

        $this->assertSame([], $registry->searchables());
        $this->assertSame([], $registry->headless());

        $this->manager->activate('lcmscore.pages');
        $registry->unregisterPlugin('lcmscore.pages');
        $this->assertSame([], $registry->searchables());
    }

    public function test_registry_rejects_a_class_that_does_not_implement_the_contract(): void
    {
        $this->manager->install('lcmscore.pages');
        $this->manager->activate('lcmscore.pages');

        $registry = $this->app->make(ContentProviderRegistryInterface::class);
        $registry->registerSearchable('lcmscore.pages', \stdClass::class);

        $this->expectException(InvalidArgumentException::class);
        $registry->searchables();
    }

    public function test_search_no_longer_returns_content_of_a_deactivated_plugin(): void
    {
        $this->activate('lcmscore.pages', 'lcmscore.search');

        Page::query()->create([
            'title' => 'Atelier céramique',
            'slug' => 'atelier-ceramique',
            'content' => 'Un atelier de céramique artisanale.',
            'status' => 'published',
            'published_at' => now(),
        ]);

        $engine = $this->app->make(SearchEngine::class);
        $this->assertCount(1, $engine->search('céramique', recordLog: false));
        $this->assertSame(['page' => 'Page'], $engine->availableTypes());

        // Audit §3.5 bug: the model class stays loaded and the table stays,
        // but the content must disappear once the owner plugin is inactive.
        $this->manager->deactivate('lcmscore.pages');

        $this->assertTrue(class_exists(Page::class));
        $this->assertSame([], $engine->search('céramique', recordLog: false));
        $this->assertSame([], $engine->availableTypes());
    }

    public function test_headless_api_stops_exposing_a_deactivated_collection(): void
    {
        $this->activate('lcmscore.pages', 'lcmscore.api-headless');

        Page::query()->create([
            'title' => 'Page publique',
            'slug' => 'page-publique',
            'content' => '<p>Bonjour</p><script>alert(1)</script>',
            'status' => 'published',
            'published_at' => now(),
        ]);

        $this->getJson('/api/v1/info')->assertOk()
            ->assertJsonPath('data.features.pages', true)
            ->assertJsonPath('data.features.blog', false)
            ->assertJsonPath('data.collections.pages', 'Pages');

        $this->getJson('/api/v1/pages')->assertOk()->assertJsonFragment(['slug' => 'page-publique']);
        $this->getJson('/api/v1/content/pages')->assertOk()->assertJsonPath('meta.total', 1);

        $show = $this->getJson('/api/v1/content/pages/page-publique')->assertOk();
        $this->assertStringNotContainsString('<script', (string) $show->json('data.content'));

        $this->getJson('/api/v1/content/unknown')->assertNotFound()->assertJsonPath('success', false);
        $this->getJson('/api/v1/content/pages/absent')->assertNotFound()
            ->assertJsonPath('message', 'Page introuvable ou non publiée.');

        $this->manager->deactivate('lcmscore.pages');

        $this->getJson('/api/v1/pages')->assertNotFound()
            ->assertJsonPath('message', 'Module Pages non disponible.');
        $this->getJson('/api/v1/pages/page-publique')->assertNotFound();
        $this->getJson('/api/v1/info')->assertJsonPath('data.features.pages', false);
    }

    public function test_slug_only_collections_cannot_be_listed(): void
    {
        $this->activate('lcmscore.menus', 'lcmscore.api-headless');

        $this->getJson('/api/v1/content/menus')->assertNotFound()
            ->assertJsonPath('message', 'Cette collection ne peut pas être listée.');
    }

    public function test_no_plugin_imports_another_plugins_namespace(): void
    {
        $namespaces = [];
        foreach (glob(base_path('Plugins/*/plugin.json')) ?: [] as $manifestFile) {
            /** @var array{id: string, autoload?: array{psr-4?: array<string, string>}} $manifest */
            $manifest = json_decode((string) file_get_contents($manifestFile), true);
            foreach (array_keys($manifest['autoload']['psr-4'] ?? []) as $namespace) {
                $namespaces[trim($namespace, '\\')] = $manifest['id'];
            }
        }

        $violations = [];
        foreach (glob(base_path('Plugins/*'), GLOB_ONLYDIR) ?: [] as $pluginDir) {
            $owner = basename($pluginDir);
            $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($pluginDir, \FilesystemIterator::SKIP_DOTS));
            foreach ($files as $file) {
                if (! str_ends_with((string) $file, '.php')) {
                    continue;
                }
                $code = (string) file_get_contents((string) $file);
                foreach ($namespaces as $namespace => $pluginId) {
                    if ($pluginId !== $owner && str_contains($code, $namespace.'\\')) {
                        $violations[] = "{$owner} -> {$pluginId} in ".basename((string) $file);
                    }
                }
            }
        }

        $this->assertSame([], $violations, 'Plugins must go through Core contracts, never another plugin\'s classes.');
    }

    public function test_suggests_are_validated_and_declared_by_consumers(): void
    {
        $validator = new ManifestValidator;

        $manifest = $validator->validate(['id' => 'acme.consumer', 'name' => 'C', 'version' => '1.0.0', 'suggests' => ['lcmscore.pages' => '^1.0']]);
        $this->assertSame(['lcmscore.pages' => '^1.0'], $manifest->toArray()['suggests']);

        foreach ([['acme.consumer' => '^1.0'], ['Bad Id' => '^1.0'], ['lcmscore.pages' => 'not-a-constraint']] as $suggests) {
            try {
                $validator->validate(['id' => 'acme.consumer', 'name' => 'C', 'version' => '1.0.0', 'suggests' => $suggests]);
                $this->fail('Invalid suggests accepted: '.json_encode($suggests));
            } catch (InvalidManifestException) {
                $this->addToAssertionCount(1);
            }
        }

        $search = $validator->validateFile(base_path('Plugins/lcmscore.search/plugin.json'));
        $this->assertArrayHasKey('lcmscore.pages', $search->toArray()['suggests']);
        $this->assertSame([], $search->getDependencies(), 'Suggested integrations are never hard dependencies.');

        $api = $validator->validateFile(base_path('Plugins/lcmscore.api-headless/plugin.json'));
        $this->assertArrayHasKey('lcmscore.menus', $api->toArray()['suggests']);
    }

    private function activate(string ...$pluginIds): void
    {
        foreach ($pluginIds as $pluginId) {
            $this->manager->install($pluginId);
            $this->manager->activate($pluginId);
        }
    }

    private function fakeProvider(string $type): SearchableProviderInterface&HeadlessContentProviderInterface
    {
        return new class($type) implements HeadlessContentProviderInterface, SearchableProviderInterface
        {
            public function __construct(private readonly string $type) {}

            public function searchableType(): string
            {
                return $this->type;
            }

            public function searchableLabel(): string
            {
                return 'Fake';
            }

            public function search(string $term, int $limit): array
            {
                return [new SearchableItem('Fake', '/fake', 'fake text')];
            }

            public function collection(): string
            {
                return $this->type.'s';
            }

            public function collectionLabel(): string
            {
                return 'Fakes';
            }

            public function list(array $filters, int $page): ?ContentCollection
            {
                return null;
            }

            public function find(string $slug): ?array
            {
                return null;
            }
        };
    }

    private function makeTempPlugin(string $suffix): string
    {
        $root = sys_get_temp_dir().'/cms_autoload_'.$suffix;
        $dir = $root."/test.autoload-{$suffix}";
        mkdir($dir.'/src', 0777, true);

        file_put_contents($dir.'/plugin.json', (string) json_encode([
            'id' => "test.autoload-{$suffix}",
            'name' => 'Autoload probe',
            'version' => '1.0.0',
            'autoload' => ['psr-4' => ["Plugins\\Autoload{$suffix}\\" => 'src/']],
        ]));

        foreach (['Before', 'Probe', 'Other'] as $class) {
            file_put_contents($dir."/src/{$class}.php", "<?php\n\ndeclare(strict_types=1);\n\nnamespace Plugins\\Autoload{$suffix};\n\nclass {$class} {}\n");
        }

        return $root;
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
