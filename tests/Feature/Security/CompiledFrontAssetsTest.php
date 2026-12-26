<?php

declare(strict_types=1);

namespace Tests\Feature\Security;

use Core\Settings\SettingManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Symfony\Component\Finder\Finder;
use Tests\TestCase;

/**
 * P9-T14: the pages no longer run the Tailwind Play CDN, a third-party script
 * loaded on every page, the login form included. They link the CSS compiled by
 * Vite (`npm run build:css`), which is committed and served locally.
 */
class CompiledFrontAssetsTest extends TestCase
{
    use RefreshDatabase;

    private const COMPILED_STYLESHEETS = [
        'public/css/lcms-core.css',
        'themes/default-modern/resources/assets/css/tailwind.css',
    ];

    public function test_no_view_loads_the_tailwind_cdn(): void
    {
        $directories = array_values(array_filter([
            base_path('Core/resources/views'),
            base_path('themes'),
            base_path('Plugins'),
            base_path('resources/views'),
        ], 'is_dir'));

        $offenders = [];
        foreach (Finder::create()->files()->name('*.php')->in($directories) as $file) {
            if (str_contains($file->getContents(), 'cdn.tailwindcss.com')) {
                $offenders[] = $file->getPathname();
            }
        }

        $this->assertSame([], $offenders, 'Link the compiled CSS (npm run build:css) instead of the Tailwind CDN.');
    }

    public function test_compiled_stylesheets_are_committed(): void
    {
        foreach (self::COMPILED_STYLESHEETS as $path) {
            $this->assertFileExists(base_path($path));
            $this->assertStringContainsString('tailwindcss v3.4.17', (string) file_get_contents(base_path($path)));
        }
    }

    public function test_core_pages_link_the_compiled_stylesheet(): void
    {
        foreach (['/', '/login', '/password/reset'] as $uri) {
            $response = $this->get($uri);

            $response->assertOk();
            $response->assertSee('css/lcms-core.css', false);
            $response->assertDontSee('cdn.tailwindcss.com', false);
        }
    }

    public function test_maintenance_page_links_the_compiled_stylesheet(): void
    {
        app(SettingManager::class)->set('maintenance_mode', true, 'boolean', 'general');

        $response = $this->get('/');

        $response->assertStatus(503);
        $response->assertSee('css/lcms-core.css', false);
        $response->assertDontSee('cdn.tailwindcss.com', false);
    }
}
