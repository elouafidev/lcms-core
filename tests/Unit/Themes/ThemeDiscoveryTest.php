<?php

declare(strict_types=1);

namespace Tests\Unit\Themes;

use Core\Contracts\ThemeInterface;
use Core\Contracts\ThemeManifestInterface;
use Core\Theme\Discovery\DiscoveredTheme;
use Core\Theme\Discovery\ThemeDiscovery;
use Core\Theme\Discovery\ThemeManifest;
use Illuminate\Support\Facades\File;
use InvalidArgumentException;
use Psr\Log\AbstractLogger;
use Stringable;
use Tests\TestCase;

class ThemeDiscoveryTest extends TestCase
{
    private string $tempThemesDir;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tempThemesDir = sys_get_temp_dir().DIRECTORY_SEPARATOR.'cms_test_themes_'.bin2hex(random_bytes(6));
        File::makeDirectory($this->tempThemesDir, 0755, true, true);
    }

    protected function tearDown(): void
    {
        if (File::isDirectory($this->tempThemesDir)) {
            File::deleteDirectory($this->tempThemesDir);
        }

        parent::tearDown();
    }

    public function test_theme_manifest_instantiation_with_valid_data(): void
    {
        $manifest = ThemeManifest::fromArray([
            'id' => 'my-custom-theme',
            'name' => 'My Custom Theme',
            'version' => '1.2.0',
            'description' => 'A clean and elegant theme.',
            'author' => [
                'name' => 'Theme Artisan',
                'email' => 'artisan@example.com',
            ],
            'parent' => 'default-modern',
            'assets' => [
                'css' => 'assets/css/theme.css',
            ],
            'settings' => [
                'primary_color' => '#3b82f6',
            ],
        ]);

        $this->assertSame('my-custom-theme', $manifest->getId());
        $this->assertSame('My Custom Theme', $manifest->getName());
        $this->assertSame('1.2.0', $manifest->getVersion());
        $this->assertSame('A clean and elegant theme.', $manifest->getDescription());
        $this->assertSame('Theme Artisan', $manifest->getAuthor()['name']);
        $this->assertSame('default-modern', $manifest->getParentTheme());
        $this->assertSame('assets/css/theme.css', $manifest->getAssets()['css']);
        $this->assertSame('#3b82f6', $manifest->getSettings()['primary_color']);
    }

    public function test_theme_manifest_throws_on_invalid_or_missing_id(): void
    {
        $this->expectException(InvalidArgumentException::class);
        ThemeManifest::fromArray([
            'name' => 'No ID Theme',
            'version' => '1.0.0',
        ]);
    }

    public function test_theme_manifest_rejects_path_traversal_in_id(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('illegal path traversal characters');

        ThemeManifest::fromArray([
            'id' => '../../malicious-theme',
            'name' => 'Exploit Theme',
            'version' => '1.0.0',
        ]);
    }

    public function test_theme_manifest_rejects_path_traversal_in_parent(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('illegal path traversal characters');

        ThemeManifest::fromArray([
            'id' => 'valid-theme',
            'name' => 'Valid Theme',
            'version' => '1.0.0',
            'parent' => '../parent-traversal',
        ]);
    }

    public function test_discovered_theme_implements_theme_interface_and_exposes_paths(): void
    {
        $manifest = new ThemeManifest(
            id: 'retro-theme',
            name: 'Retro Theme',
            version: '1.0.0'
        );

        $path = $this->tempThemesDir.DIRECTORY_SEPARATOR.'retro-theme';
        $theme = new DiscoveredTheme(
            id: 'retro-theme',
            name: 'Retro Theme',
            path: $path,
            manifest: $manifest,
            active: false
        );

        $this->assertInstanceOf(ThemeInterface::class, $theme);
        $this->assertInstanceOf(ThemeManifestInterface::class, $theme->getManifest());
        $this->assertSame('retro-theme', $theme->getId());
        $this->assertSame('Retro Theme', $theme->getName());
        $this->assertSame($path, $theme->getPath());
        $this->assertFalse($theme->isActive());

        $theme->setActive(true);
        $this->assertTrue($theme->isActive());

        $this->assertSame($path.'/resources/views', $theme->getViewPath());
        $this->assertSame($path.'/resources/assets', $theme->getAssetPath());
    }

    public function test_theme_discovery_discovers_valid_themes_in_directory(): void
    {
        $theme1Dir = $this->tempThemesDir.DIRECTORY_SEPARATOR.'theme-one';
        File::makeDirectory($theme1Dir);
        File::put($theme1Dir.DIRECTORY_SEPARATOR.'theme.json', (string) json_encode([
            'id' => 'theme-one',
            'name' => 'Theme One',
            'version' => '1.0.0',
            'description' => 'First test theme',
        ]));

        $theme2Dir = $this->tempThemesDir.DIRECTORY_SEPARATOR.'theme-two';
        File::makeDirectory($theme2Dir);
        File::put($theme2Dir.DIRECTORY_SEPARATOR.'theme.json', (string) json_encode([
            'id' => 'theme-two',
            'name' => 'Theme Two',
            'version' => '2.0.0',
        ]));

        // Invalid directory without theme.json
        $emptyDir = $this->tempThemesDir.DIRECTORY_SEPARATOR.'empty-theme';
        File::makeDirectory($emptyDir);

        $discovery = new ThemeDiscovery($this->tempThemesDir);
        $themes = $discovery->discover();

        $this->assertCount(2, $themes);
        $this->assertTrue($discovery->has('theme-one'));
        $this->assertTrue($discovery->has('theme-two'));
        $this->assertFalse($discovery->has('empty-theme'));

        $themeOne = $discovery->get('theme-one');
        $this->assertNotNull($themeOne);
        $this->assertSame('Theme One', $themeOne->getName());
        $this->assertSame('1.0.0', $themeOne->getManifest()->getVersion());
    }

    public function test_theme_discovery_returns_empty_when_directory_does_not_exist(): void
    {
        $discovery = new ThemeDiscovery('/non/existent/path/for/themes');
        $themes = $discovery->discover();

        $this->assertSame([], $themes);
        $this->assertFalse($discovery->has('any-theme'));
    }

    public function test_theme_discovery_skips_malformed_theme_json(): void
    {
        $corruptDir = $this->tempThemesDir.DIRECTORY_SEPARATOR.'corrupt-theme';
        File::makeDirectory($corruptDir);
        File::put($corruptDir.DIRECTORY_SEPARATOR.'theme.json', '{ corrupt json syntax ...');

        $discovery = new ThemeDiscovery($this->tempThemesDir);
        $themes = $discovery->discover();

        $this->assertSame([], $themes);
    }

    public function test_theme_discovery_reads_directories_in_name_order(): void
    {
        // Created out of order. The filesystem may list them in any order
        // (alphabetical on NTFS, hash order on ext4): discovery sorts the names.
        foreach (['echo', 'alpha', 'delta', 'charlie', 'bravo'] as $name) {
            $this->makeTheme($name, "theme-{$name}");
        }

        $discovery = new ThemeDiscovery($this->tempThemesDir);

        $this->assertSame(
            ['theme-alpha', 'theme-bravo', 'theme-charlie', 'theme-delta', 'theme-echo'],
            array_keys($discovery->discover())
        );
    }

    public function test_duplicate_theme_ids_keep_the_first_directory_and_are_reported(): void
    {
        $this->makeTheme('b-second', 'dup-theme');
        $this->makeTheme('a-first', 'dup-theme');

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

        $themes = (new ThemeDiscovery($this->tempThemesDir, $logger))->discover();

        $this->assertCount(1, $themes);
        $theme = $themes['dup-theme'] ?? null;
        $this->assertNotNull($theme);
        $this->assertSame($this->tempThemesDir.DIRECTORY_SEPARATOR.'a-first', $theme->getPath());
        $this->assertCount(1, $logger->errors);
        $this->assertStringContainsString("duplicate id 'dup-theme'", $logger->errors[0]);
        $this->assertStringContainsString('b-second', $logger->errors[0]);
    }

    private function makeTheme(string $directory, string $id): void
    {
        $path = $this->tempThemesDir.DIRECTORY_SEPARATOR.$directory;
        File::makeDirectory($path);
        File::put($path.DIRECTORY_SEPARATOR.'theme.json', (string) json_encode([
            'id' => $id,
            'name' => $directory,
            'version' => '1.0.0',
        ]));
    }
}
