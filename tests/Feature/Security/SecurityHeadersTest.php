<?php

declare(strict_types=1);

namespace Tests\Feature\Security;

use Core\Settings\SettingManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/**
 * HTTP security headers of the "web" group (P9-T14, ADR-0018).
 */
class SecurityHeadersTest extends TestCase
{
    use RefreshDatabase;

    private const DEFAULT_CSP = "base-uri 'self'; object-src 'none'; frame-ancestors 'self'";

    public function test_web_responses_carry_the_default_headers(): void
    {
        $response = $this->get('/');

        $response->assertOk();
        $response->assertHeader('X-Content-Type-Options', 'nosniff');
        $response->assertHeader('X-Frame-Options', 'SAMEORIGIN');
        $response->assertHeader('Referrer-Policy', 'strict-origin-when-cross-origin');
        $response->assertHeader('Content-Security-Policy', self::DEFAULT_CSP);
        $response->assertHeaderMissing('Content-Security-Policy-Report-Only');
        $response->assertHeaderMissing('Strict-Transport-Security');
    }

    public function test_redirects_and_the_maintenance_page_carry_the_headers(): void
    {
        $this->get('/home')
            ->assertRedirect('/login')
            ->assertHeader('X-Content-Type-Options', 'nosniff')
            ->assertHeader('X-Frame-Options', 'SAMEORIGIN');

        app(SettingManager::class)->set('maintenance_mode', true, 'boolean', 'general');

        $this->get('/')
            ->assertStatus(503)
            ->assertHeader('X-Frame-Options', 'SAMEORIGIN')
            ->assertHeader('Content-Security-Policy', self::DEFAULT_CSP);
    }

    public function test_administration_pages_carry_the_headers(): void
    {
        $this->actingAs($this->createSuperAdmin())
            ->get('/admin/plugins')
            ->assertOk()
            ->assertHeader('X-Content-Type-Options', 'nosniff')
            ->assertHeader('X-Frame-Options', 'SAMEORIGIN')
            ->assertHeader('Content-Security-Policy', self::DEFAULT_CSP);
    }

    public function test_hsts_is_only_sent_over_https(): void
    {
        $this->get('https://localhost/')->assertHeader('Strict-Transport-Security', 'max-age=31536000');
        $this->get('http://localhost/')->assertHeaderMissing('Strict-Transport-Security');
    }

    public function test_hsts_is_configurable(): void
    {
        config([
            'cms.security.headers.hsts.max_age' => 600,
            'cms.security.headers.hsts.include_subdomains' => true,
            'cms.security.headers.hsts.preload' => true,
        ]);

        $this->get('https://localhost/')
            ->assertHeader('Strict-Transport-Security', 'max-age=600; includeSubDomains; preload');

        config(['cms.security.headers.hsts.enabled' => false]);

        $this->get('https://localhost/')->assertHeaderMissing('Strict-Transport-Security');
    }

    public function test_csp_can_be_customised_report_only_or_disabled(): void
    {
        config([
            'cms.security.headers.csp.report_only' => true,
            'cms.security.headers.csp.policy' => "default-src 'self';\n    img-src 'self' data:",
        ]);

        $this->get('/')
            ->assertHeader('Content-Security-Policy-Report-Only', "default-src 'self'; img-src 'self' data:")
            ->assertHeaderMissing('Content-Security-Policy');

        config(['cms.security.headers.csp.enabled' => false]);

        $this->get('/')
            ->assertHeaderMissing('Content-Security-Policy')
            ->assertHeaderMissing('Content-Security-Policy-Report-Only');
    }

    public function test_frame_options_accept_deny_fall_back_to_sameorigin_and_can_be_disabled(): void
    {
        config(['cms.security.headers.frame_options' => 'deny']);
        $this->get('/')->assertHeader('X-Frame-Options', 'DENY');

        config(['cms.security.headers.frame_options' => 'ALLOW-FROM https://example.com']);
        $this->get('/')->assertHeader('X-Frame-Options', 'SAMEORIGIN');

        config(['cms.security.headers.frame_options' => '']);
        $this->get('/')->assertHeaderMissing('X-Frame-Options');
    }

    public function test_headers_set_by_the_response_are_kept(): void
    {
        Route::middleware('web')->get('/_p9t14/own-headers', fn () => response('ok')
            ->header('X-Frame-Options', 'DENY')
            ->header('Content-Security-Policy', "frame-ancestors 'none'"));

        $this->get('/_p9t14/own-headers')
            ->assertOk()
            ->assertHeader('X-Frame-Options', 'DENY')
            ->assertHeader('Content-Security-Policy', "frame-ancestors 'none'")
            ->assertHeader('X-Content-Type-Options', 'nosniff');
    }

    public function test_headers_can_be_disabled_altogether(): void
    {
        config(['cms.security.headers.enabled' => false]);

        $response = $this->get('https://localhost/');

        $response->assertOk();
        foreach (['X-Content-Type-Options', 'X-Frame-Options', 'Referrer-Policy', 'Strict-Transport-Security', 'Content-Security-Policy'] as $header) {
            $response->assertHeaderMissing($header);
        }
    }

    public function test_a_missing_configuration_keeps_secure_defaults(): void
    {
        config(['cms.security' => []]);

        $this->get('https://localhost/')
            ->assertHeader('X-Frame-Options', 'SAMEORIGIN')
            ->assertHeader('Referrer-Policy', 'strict-origin-when-cross-origin')
            ->assertHeader('Strict-Transport-Security', 'max-age=31536000')
            ->assertHeader('Content-Security-Policy', self::DEFAULT_CSP);
    }
}
