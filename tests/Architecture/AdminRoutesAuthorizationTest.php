<?php

declare(strict_types=1);

namespace Tests\Architecture;

use Core\PluginManager\PluginManager;
use Core\PluginRegistry\PluginRegistry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\Route as RouteFacade;
use Tests\TestCase;

/**
 * ADR-0007: every administration route must declare "auth", "admin.access"
 * and a fine-grained "permission:*" middleware, for the Core and for every
 * official plugin once activated.
 */
class AdminRoutesAuthorizationTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Admin routes allowed without a fine-grained permission (but still behind admin.access).
     *
     * @var list<string>
     */
    private const PERMISSION_EXEMPT_URIS = [
        'admin',                // dashboard: redirects to an area the user is allowed to see
        'admin/locale/{lang}',  // admin UI language switch (session only)
    ];

    /**
     * Admin routes that execute uploaded code and must be restricted to super_admin.
     *
     * @var list<string>
     */
    private const SUPER_ADMIN_ONLY_URIS = [
        'admin/plugins/upload',
        'admin/themes/upload',
        'admin/settings/update/upload',
    ];

    public function test_every_core_and_plugin_admin_route_requires_admin_access_and_permission(): void
    {
        config(['cms.plugins.path' => base_path('Plugins')]);

        $this->activateAllOfficialPlugins();

        $adminRoutes = collect(RouteFacade::getRoutes()->getRoutes())
            ->filter(fn (Route $route): bool => $route->uri() === 'admin' || str_starts_with($route->uri(), 'admin/'));

        // Core + at least one route per official plugin with an admin area.
        $this->assertGreaterThan(80, $adminRoutes->count(), 'Admin routes of activated plugins were not registered.');

        $violations = [];

        foreach ($adminRoutes as $route) {
            $uri = $route->uri();
            $label = implode('|', $route->methods()).' /'.$uri;
            $middleware = $route->gatherMiddleware();

            if ($uri === 'admin/locale/{lang}') {
                // Defined in web.php: covered by the ProtectAdminArea safety net of the "web" group.
                if (! in_array('web', $middleware, true)) {
                    $violations[] = "{$label}: missing [web] group (ProtectAdminArea safety net).";
                }

                continue;
            }

            foreach (['auth', 'admin.access'] as $required) {
                if (! in_array($required, $middleware, true)) {
                    $violations[] = "{$label}: missing [{$required}].";
                }
            }

            $hasPermission = collect($middleware)->contains(
                fn (mixed $m): bool => is_string($m) && str_starts_with($m, 'permission:')
            );

            if (! $hasPermission && ! in_array($uri, self::PERMISSION_EXEMPT_URIS, true)) {
                $violations[] = "{$label}: missing a [permission:*] middleware.";
            }

            if (in_array($uri, self::SUPER_ADMIN_ONLY_URIS, true) && ! in_array('super_admin', $middleware, true)) {
                $violations[] = "{$label}: code-executing route must require [super_admin].";
            }
        }

        $this->assertSame([], $violations, "Unprotected admin routes:\n".implode("\n", $violations));
    }

    private function activateAllOfficialPlugins(): void
    {
        /** @var PluginRegistry $registry */
        $registry = $this->app->make(PluginRegistry::class);
        /** @var PluginManager $manager */
        $manager = $this->app->make(PluginManager::class);

        $ids = $registry->getDiscovery()->discover()->keys()->all();
        $this->assertNotEmpty($ids);

        // Several passes so that plugins declaring dependencies get activated after them.
        for ($pass = 0; $pass < 3; $pass++) {
            foreach ($ids as $id) {
                if ($registry->isActive($id)) {
                    continue;
                }

                if (! $registry->isInstalled($id)) {
                    $manager->install($id);
                }

                if ($manager->checkRequirementsHealth($id)->isSatisfied()) {
                    $manager->activate($id);
                }
            }
        }

        foreach ($ids as $id) {
            $this->assertTrue($registry->isActive($id), "Plugin [{$id}] could not be activated for the route audit.");
        }

        RouteFacade::getRoutes()->refreshNameLookups();
    }
}
