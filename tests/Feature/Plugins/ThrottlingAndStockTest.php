<?php

declare(strict_types=1);

namespace Tests\Feature\Plugins;

use Core\Http\RateLimiting\CmsRateLimiters;
use Core\PluginManager\PluginManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Plugins\ApiHeadless\Models\ApiToken;
use Plugins\CommerceLite\Models\Order;
use Plugins\CommerceLite\Models\Product;
use Plugins\CommerceLite\Services\CartService;
use Tests\TestCase;

/**
 * P9-T10 / ADR-0014: rate limiting of public endpoints and API, header-only
 * API tokens, stock locking at checkout.
 */
class ThrottlingAndStockTest extends TestCase
{
    use RefreshDatabase;

    private PluginManager $manager;

    protected function setUp(): void
    {
        parent::setUp();

        config(['cms.plugins.path' => base_path('Plugins')]);
        $this->manager = $this->app->make(PluginManager::class);
    }

    public function test_core_registers_the_named_limiters_from_configuration(): void
    {
        foreach ([CmsRateLimiters::API, CmsRateLimiters::SUBMIT, CmsRateLimiters::SEARCH, CmsRateLimiters::CHECKOUT] as $name) {
            $this->assertNotNull(RateLimiter::limiter($name), "Limiter {$name} must be registered by the Core.");
        }

        config(['cms.rate_limits.cms-submit' => 7]);
        $this->assertSame(7, CmsRateLimiters::limit(CmsRateLimiters::SUBMIT));

        config(['cms.rate_limits.cms-submit' => 0]);
        $this->assertSame(1, CmsRateLimiters::limit(CmsRateLimiters::SUBMIT), 'Never unlimited by misconfiguration.');
    }

    public function test_api_is_throttled_per_token_or_ip(): void
    {
        $this->activate('lcmscore.api-headless');
        config(['cms.rate_limits.cms-api' => 2]);

        $this->getJson('/api/v1/info')->assertOk();
        $this->getJson('/api/v1/info')->assertOk();
        $this->getJson('/api/v1/info')->assertStatus(429);

        // Another client (token) has its own bucket.
        $this->withToken('client-a')->getJson('/api/v1/info')->assertOk();
        $this->withToken('client-a')->getJson('/api/v1/info')->assertOk();
        $this->withToken('client-a')->getJson('/api/v1/info')->assertStatus(429);
        $this->withToken('client-b')->getJson('/api/v1/info')->assertOk();
    }

    public function test_public_search_is_throttled(): void
    {
        $this->activate('lcmscore.search');
        config(['cms.rate_limits.cms-search' => 2]);

        $this->get('/search?q=a')->assertOk();
        $this->getJson('/search/live?q=a')->assertOk();
        $this->get('/search?q=a')->assertStatus(429);
    }

    public function test_public_write_endpoints_use_the_core_limiters(): void
    {
        $this->activate('lcmscore.forms', 'lcmscore.newsletter', 'lcmscore.commerce-lite');

        $expected = [
            'forms.submit' => 'throttle:cms-submit',
            'newsletter.subscribe' => 'throttle:cms-submit',
            'newsletter.confirm' => 'throttle:cms-submit',
            'newsletter.unsubscribe' => 'throttle:cms-submit',
            'commerce.checkout.process' => 'throttle:cms-checkout',
        ];

        Route::getRoutes()->refreshNameLookups();

        foreach ($expected as $routeName => $middleware) {
            $route = Route::getRoutes()->getByName($routeName);
            $this->assertNotNull($route, "Route {$routeName} must exist.");
            $this->assertContains($middleware, $route->gatherMiddleware(), "{$routeName} must use {$middleware}.");
        }
    }

    public function test_newsletter_subscription_is_actually_limited(): void
    {
        $this->activate('lcmscore.newsletter');
        config(['cms.rate_limits.cms-submit' => 1]);

        $this->post('/newsletter/subscribe', ['email' => 'a@example.com'])->assertStatus(302);
        $this->post('/newsletter/subscribe', ['email' => 'b@example.com'])->assertStatus(429);
    }

    public function test_api_token_is_only_accepted_from_the_authorization_header(): void
    {
        $this->activate('lcmscore.api-headless');
        $plain = ApiToken::generate('Header only', ['*'], 30)['plainTextToken'];

        $this->getJson('/api/v1/auth/verify?api_token='.$plain)
            ->assertStatus(400)
            ->assertJsonPath('success', false);

        $this->withToken($plain)->getJson('/api/v1/auth/verify?api_token='.$plain)->assertStatus(400);

        $this->withToken($plain)->getJson('/api/v1/auth/verify')->assertOk();
        $this->flushHeaders()->getJson('/api/v1/auth/verify')->assertStatus(401)
            ->assertJsonPath('message', 'Authentification requise. Veuillez fournir un jeton API (en-tête Authorization: Bearer <token>).');
    }

    public function test_checkout_refuses_to_oversell_and_writes_nothing(): void
    {
        $this->activate('lcmscore.commerce-lite');
        $product = $this->product(stock: 1);

        $this->app->make(CartService::class)->add($product, 2);

        $this->post('/checkout', $this->customer())
            ->assertRedirect('/cart')
            ->assertSessionHas('commerce_error');

        $this->assertSame(0, Order::query()->count());
        $this->assertSame(1, $product->fresh()?->stock);
        $this->assertSame(2, $this->app->make(CartService::class)->count(), 'The cart is kept so the customer can adjust it.');
    }

    public function test_checkout_refuses_a_product_deactivated_after_it_was_added(): void
    {
        $this->activate('lcmscore.commerce-lite');
        $product = $this->product(stock: 5);
        $this->app->make(CartService::class)->add($product, 1);

        $product->update(['is_active' => false]);

        $this->post('/checkout', $this->customer())->assertRedirect('/cart')->assertSessionHas('commerce_error');
        $this->assertSame(0, Order::query()->count());
        $this->assertSame(5, $product->fresh()?->stock);
    }

    public function test_checkout_decrements_stock_and_uses_current_prices(): void
    {
        $this->activate('lcmscore.commerce-lite');
        $product = $this->product(stock: 3);
        $this->app->make(CartService::class)->add($product, 2);

        $product->update(['price' => 2000]);

        $this->post('/checkout', $this->customer())->assertRedirect();

        $order = Order::query()->firstOrFail();
        $this->assertSame(4000, $order->total_amount);
        $this->assertSame(1, $product->fresh()?->stock);
    }

    public function test_stock_decrement_is_conditional_under_concurrency(): void
    {
        $this->activate('lcmscore.commerce-lite');
        $product = $this->product(stock: 1);

        // Two requests loaded the same row before either wrote.
        $first = Product::query()->findOrFail($product->id);
        $second = Product::query()->findOrFail($product->id);

        $this->assertTrue($first->reduceStock(1));
        $this->assertFalse($second->reduceStock(1), 'The second buyer must not get the last unit.');
        $this->assertSame(0, $product->fresh()?->stock);
        $this->assertSame(0, $first->stock);
    }

    private function activate(string ...$pluginIds): void
    {
        foreach ($pluginIds as $pluginId) {
            $this->manager->install($pluginId);
            $this->manager->activate($pluginId);
        }
    }

    private function product(int $stock): Product
    {
        return Product::create([
            'name' => 'Vase en grès',
            'slug' => 'vase-gres-'.bin2hex(random_bytes(3)),
            'sku' => 'VASE-'.bin2hex(random_bytes(3)),
            'price' => 1500,
            'stock' => $stock,
            'is_active' => true,
        ]);
    }

    /**
     * @return array<string, string>
     */
    private function customer(): array
    {
        return [
            'customer_name' => 'Client Test',
            'customer_email' => 'client@example.com',
            'shipping_address' => '1 rue du Test, Paris',
        ];
    }
}
