<?php

declare(strict_types=1);

namespace Tests\Feature\Security;

use Core\Contracts\ContentSanitizerInterface;
use Core\PluginManager\PluginManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\Storage;
use Plugins\Blocks\Models\Block;
use Plugins\Blog\Models\Post;
use Plugins\Menus\Models\Menu;
use Plugins\Menus\Models\MenuItem;
use Plugins\Menus\Services\MenuRenderer;
use Plugins\Pages\Models\Page;
use Tests\TestCase;

/**
 * P9-T4 / ADR-0008 — stored XSS through CMS content must be neutralised
 * both when content is saved (admin) and when it is rendered (public/API).
 */
class ContentSanitizationTest extends TestCase
{
    use RefreshDatabase;

    private const PAYLOAD = '<p>Texte sûr</p><script>alert("xss")</script><img src="/a.png" onerror="alert(1)">'
        .'<a href="javascript:alert(2)">piège</a>';

    private PluginManager $pluginManager;

    protected function setUp(): void
    {
        parent::setUp();

        config(['cms.plugins.path' => base_path('Plugins')]);
        $this->pluginManager = $this->app->make(PluginManager::class);
    }

    private function enable(string ...$plugins): void
    {
        foreach ($plugins as $plugin) {
            $this->pluginManager->install($plugin);
            $this->pluginManager->activate($plugin);
        }

        // Plugin routes registered after boot: rebuild the router's name index
        // so controllers can redirect()->route(...) like in a real request.
        $this->app['router']->getRoutes()->refreshNameLookups();
    }

    private function assertNoActiveXss(string $html): void
    {
        $this->assertStringNotContainsString('alert("xss")', $html);
        $this->assertStringNotContainsString('onerror', $html);
        $this->assertStringNotContainsString('javascript:alert', $html);
    }

    public function test_sanitizer_contract_is_bound_in_the_container(): void
    {
        $this->assertInstanceOf(ContentSanitizerInterface::class, $this->app->make(ContentSanitizerInterface::class));
        $this->assertSame($this->app->make(ContentSanitizerInterface::class), $this->app->make(ContentSanitizerInterface::class));
    }

    public function test_blade_directives_sanitize_output(): void
    {
        $this->assertNoActiveXss(Blade::render('@safeHtml($html)', ['html' => self::PAYLOAD]));
        $this->assertNoActiveXss(Blade::render('@safeCustomHtml($html)', ['html' => self::PAYLOAD]));
        $this->assertSame('#', Blade::render('@safeUrl($url)', ['url' => 'javascript:alert(1)']));
        $this->assertSame('/a?b=1&amp;c=2', Blade::render('@safeUrl($url)', ['url' => '/a?b=1&c=2']));
    }

    public function test_legacy_unsafe_page_content_is_neutralised_at_render(): void
    {
        $this->enable('lcmscore.pages');

        // Simulates content written before P9-T4 (raw in database).
        Page::query()->create([
            'title' => 'Page héritée',
            'slug' => 'page-heritee',
            'content' => self::PAYLOAD,
            'status' => 'published',
            'is_published' => true,
        ]);

        $response = $this->get('/page/page-heritee');

        $response->assertOk();
        $response->assertSee('Texte sûr', false);
        $this->assertNoActiveXss((string) $response->getContent());
    }

    public function test_page_content_is_sanitized_when_saved_by_admin(): void
    {
        $this->enable('lcmscore.pages');
        $admin = $this->createSuperAdmin();

        $this->actingAs($admin)->post('/admin/pages', [
            'title' => 'Page admin',
            'slug' => 'page-admin',
            'content' => self::PAYLOAD,
            'status' => 'published',
        ])->assertRedirect();

        $page = Page::query()->where('slug', 'page-admin')->firstOrFail();
        $this->assertStringContainsString('Texte sûr', (string) $page->content);
        $this->assertNoActiveXss((string) $page->content);
    }

    public function test_blog_post_is_sanitized_when_saved_and_rendered(): void
    {
        $this->enable('lcmscore.blog');
        $admin = $this->createSuperAdmin();

        $this->actingAs($admin)->post('/admin/blog/posts', [
            'title' => 'Article piégé',
            'slug' => 'article-piege',
            'author_id' => $admin->id,
            'content' => self::PAYLOAD,
            'status' => 'published',
        ])->assertRedirect('/admin/blog/posts');

        $post = Post::query()->where('slug', 'article-piege')->firstOrFail();
        $this->assertNoActiveXss((string) $post->content);

        // Legacy raw content is still neutralised by the public view.
        $post->forceFill(['content' => self::PAYLOAD, 'published_at' => now()->subMinute()])->save();

        $response = $this->get('/blog/article-piege');
        $response->assertOk();
        $this->assertNoActiveXss((string) $response->getContent());
    }

    public function test_custom_html_block_is_sanitized_when_saved_and_rendered(): void
    {
        $this->enable('lcmscore.blocks');
        $admin = $this->createSuperAdmin();

        $this->actingAs($admin)->post('/admin/blocks', [
            'name' => 'HTML libre',
            'slug' => 'html-libre',
            'type' => 'custom_html',
            'is_active' => true,
            'content' => ['html' => self::PAYLOAD.'<div style="color: red">stylé</div>'],
        ])->assertRedirect('/admin/blocks');

        $block = Block::query()->where('slug', 'html-libre')->firstOrFail();
        $stored = (string) json_encode($block->content);
        $this->assertNoActiveXss($stored);
        $this->assertStringContainsString('color: red', $stored);

        $block->forceFill(['content' => ['html' => self::PAYLOAD]])->save();

        $rendered = Blade::render("@renderBlock('html-libre')");
        $this->assertStringContainsString('Texte sûr', $rendered);
        $this->assertNoActiveXss($rendered);
    }

    public function test_block_templates_neutralise_dangerous_urls(): void
    {
        $this->enable('lcmscore.blocks');

        Block::query()->create([
            'name' => 'Hero piégé',
            'slug' => 'hero-piege',
            'type' => 'hero',
            'is_active' => true,
            'content' => [
                'title' => 'Hero',
                'primary_btn_text' => 'Cliquez',
                'primary_btn_url' => 'javascript:alert(1)',
                'secondary_btn_text' => 'Contact',
                'secondary_btn_url' => '/contact',
                'background_image' => 'javascript:alert(3)',
            ],
        ]);

        Block::query()->create([
            'name' => 'CTA piégé',
            'slug' => 'cta-piege',
            'type' => 'cta',
            'is_active' => true,
            'content' => [
                'title' => 'CTA',
                'button_text' => 'Go',
                'button_url' => 'data:text/html,<script>alert(1)</script>',
                'background_color' => 'red;background-image:url(javascript:alert(4))',
            ],
        ]);

        $hero = Blade::render("@renderBlock('hero-piege')");
        $this->assertStringNotContainsString('javascript:', $hero);
        $this->assertStringContainsString('href="#"', $hero);
        $this->assertStringContainsString('href="/contact"', $hero);

        $cta = Blade::render("@renderBlock('cta-piege')");
        $this->assertStringNotContainsString('data:text/html', $cta);
        $this->assertStringNotContainsString('javascript:', $cta);
    }

    public function test_menu_rejects_dangerous_urls_and_renderer_neutralises_legacy_rows(): void
    {
        $this->enable('lcmscore.menus');
        $admin = $this->createSuperAdmin();

        $menu = Menu::query()->create(['name' => 'Principal', 'slug' => 'principal', 'is_active' => true]);

        foreach (['javascript:alert(1)', ' JavaScript:alert(1)', 'data:text/html,x', 'vbscript:x'] as $url) {
            $this->actingAs($admin)->postJson('/admin/menus/'.$menu->id.'/items', [
                'title' => 'Piège',
                'url' => $url,
                'is_active' => true,
            ])->assertStatus(422)->assertJsonValidationErrors('url');
        }

        foreach (['/contact', 'https://example.com', '#ancre', 'mailto:a@example.com', 'page.html'] as $url) {
            $this->actingAs($admin)->postJson('/admin/menus/'.$menu->id.'/items', [
                'title' => 'Valide',
                'url' => $url,
                'is_active' => true,
            ])->assertCreated();
        }

        MenuItem::query()->create([
            'menu_id' => $menu->id,
            'title' => 'Héritage',
            'url' => 'javascript:alert(1)',
            'order' => 99,
            'is_active' => true,
        ]);

        $html = $this->app->make(MenuRenderer::class)->render('principal');
        $this->assertStringNotContainsString('javascript:', $html);
        $this->assertStringContainsString('<a href="#" target="_self">Héritage</a>', $html);
    }

    public function test_svg_upload_is_rejected_by_media_library(): void
    {
        Storage::fake('public');
        $this->enable('lcmscore.media-library');
        $admin = $this->createSuperAdmin();

        $svg = UploadedFile::fake()->createWithContent(
            'logo.svg',
            '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>'
        );

        $this->actingAs($admin)->postJson('/admin/media/upload', ['file' => $svg])
            ->assertStatus(422)
            ->assertJsonValidationErrors('file');

        // A disguised SVG (wrong extension) is rejected on its real content as well
        // (a real file is used: fake uploads report a MIME type derived from the name).
        $path = tempnam(sys_get_temp_dir(), 'svg');
        $this->assertIsString($path);
        file_put_contents($path, '<?xml version="1.0"?><svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>');
        $disguised = new UploadedFile($path, 'logo.png', 'image/png', null, true);

        $this->actingAs($admin)->postJson('/admin/media/upload', ['file' => $disguised])
            ->assertStatus(422);

        $this->assertDatabaseCount('plugin_media_items', 0);
    }

    public function test_headless_api_sanitizes_content_and_hides_author_private_fields(): void
    {
        $this->enable('lcmscore.pages', 'lcmscore.blog', 'lcmscore.blocks', 'lcmscore.api-headless');
        $author = $this->createSuperAdmin(['email' => 'author-private@example.com']);

        Page::query()->create([
            'title' => 'Page API',
            'slug' => 'page-api',
            'content' => self::PAYLOAD,
            'status' => 'published',
            'is_published' => true,
        ]);

        Post::query()->create([
            'title' => 'Post API',
            'slug' => 'post-api',
            'content' => self::PAYLOAD,
            'status' => 'published',
            'author_id' => $author->id,
            'published_at' => now()->subMinute(),
        ]);

        Block::query()->create([
            'name' => 'Bloc API',
            'slug' => 'bloc-api',
            'type' => 'custom_html',
            'is_active' => true,
            'content' => ['html' => self::PAYLOAD],
        ]);

        $page = $this->getJson('/api/v1/pages/page-api')->assertOk();
        $this->assertNoActiveXss((string) $page->json('data.content'));

        $pages = $this->getJson('/api/v1/pages')->assertOk();
        $this->assertNoActiveXss((string) json_encode($pages->json()));

        $post = $this->getJson('/api/v1/posts/post-api')->assertOk();
        $this->assertNoActiveXss((string) $post->json('data.content'));
        $this->assertSame(['id', 'name'], array_keys((array) $post->json('data.author')));
        $this->assertStringNotContainsString('author-private@example.com', (string) $post->getContent());

        $posts = $this->getJson('/api/v1/posts')->assertOk();
        $this->assertNoActiveXss((string) json_encode($posts->json()));

        $block = $this->getJson('/api/v1/blocks/bloc-api')->assertOk();
        $this->assertNoActiveXss((string) json_encode($block->json()));

        // Sanitizing the API output never rewrites stored content.
        $this->assertSame(self::PAYLOAD, Page::query()->where('slug', 'page-api')->value('content'));
    }

    public function test_search_snippets_are_escaped(): void
    {
        $this->enable('lcmscore.pages', 'lcmscore.search');

        Page::query()->create([
            'title' => 'Recherche piégée',
            'slug' => 'recherche-piegee',
            // Entity-encoded markup survives strip_tags(): it must stay inert text.
            'content' => '<p>Le mot cléunique &lt;img src=x onerror=alert(1)&gt; suit.</p>',
            'status' => 'published',
            'is_published' => true,
            'published_at' => now()->subMinute(),
        ]);

        $live = $this->getJson('/search/live?q=cléunique')->assertOk();
        $snippet = (string) $live->json('results.0.snippet');

        $this->assertStringContainsString('<mark class="bg-warning-subtle text-dark px-1 rounded">cléunique</mark>', $snippet);
        $this->assertStringNotContainsString('<img', $snippet);
        $this->assertStringContainsString('&lt;img src=x onerror=alert(1)&gt;', $snippet);

        $page = $this->get('/search?q=cléunique')->assertOk();
        $this->assertStringNotContainsString('<img src=x', (string) $page->getContent());
    }
}
