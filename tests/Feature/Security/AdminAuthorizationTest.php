<?php

declare(strict_types=1);

namespace Tests\Feature\Security;

use Core\Auth\Models\User;
use Core\RBAC\Models\Role;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Route;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * ADR-0007 — Mandatory authorization of the administration area.
 */
class AdminAuthorizationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RoleSeeder::class);
    }

    public function test_public_registration_is_disabled_by_default(): void
    {
        $this->get('/register')->assertNotFound();

        $this->post('/register', [
            'name' => 'Visitor',
            'email' => 'visitor@example.test',
            'password' => 'secret-pass-1',
            'password_confirmation' => 'secret-pass-1',
        ]);

        $this->assertDatabaseMissing('users', ['email' => 'visitor@example.test']);
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function coreAdminEndpoints(): array
    {
        return [
            'dashboard' => ['GET', '/admin'],
            'plugins index' => ['GET', '/admin/plugins'],
            'plugin upload' => ['POST', '/admin/plugins/upload'],
            'plugin enable' => ['POST', '/admin/plugins/lcmscore.demo-hello/enable'],
            'themes index' => ['GET', '/admin/themes'],
            'theme upload' => ['POST', '/admin/themes/upload'],
            'appearance' => ['GET', '/admin/appearance/customize'],
            'general settings' => ['GET', '/admin/settings/general'],
            'site settings' => ['GET', '/admin/settings/site'],
            'smtp update' => ['POST', '/admin/settings/site/smtp'],
            'roles index' => ['GET', '/admin/roles'],
            'roles store' => ['POST', '/admin/roles'],
            'users index' => ['GET', '/admin/users'],
            'users store' => ['POST', '/admin/users'],
            'core update' => ['GET', '/admin/settings/update'],
            'core update upload' => ['POST', '/admin/settings/update/upload'],
            'admin locale' => ['GET', '/admin/locale/en'],
        ];
    }

    #[DataProvider('coreAdminEndpoints')]
    public function test_account_without_any_role_is_forbidden_everywhere_in_admin(string $method, string $uri): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)->call($method, $uri)->assertForbidden();
    }

    public function test_guest_is_redirected_to_login(): void
    {
        $this->get('/admin/plugins')->assertRedirect('/login');
        $this->post('/admin/plugins/upload')->assertRedirect('/login');
    }

    public function test_safety_net_protects_admin_routes_declared_without_admin_access(): void
    {
        // Simulates a third-party plugin that forgot "admin.access" / "permission:*" on its admin route.
        Route::middleware(['web', 'auth'])->get('/admin/zz-careless-plugin', fn (): string => 'secret');
        Route::getRoutes()->refreshNameLookups();

        $this->actingAs(User::factory()->create())->get('/admin/zz-careless-plugin')->assertForbidden();
        $this->actingAs($this->createSuperAdmin())->get('/admin/zz-careless-plugin')->assertOk()->assertSee('secret');
    }

    public function test_user_role_only_reaches_its_own_account_settings(): void
    {
        $user = $this->createUserWithRole('user');

        $this->actingAs($user)->get('/admin')->assertRedirect(route('admin.settings.general'));
        $this->actingAs($user)->get('/admin/settings/general')->assertOk();
        $this->actingAs($user)->get('/admin/plugins')->assertForbidden();
        $this->actingAs($user)->get('/admin/users')->assertForbidden();
        $this->actingAs($user)->get('/admin/settings/update')->assertForbidden();
    }

    public function test_admin_role_cannot_run_code_executing_operations(): void
    {
        $admin = $this->createUserWithRole('admin');
        $zip = UploadedFile::fake()->create('plugin.zip', 10, 'application/zip');

        $this->actingAs($admin)->get('/admin/plugins')->assertOk();
        $this->actingAs($admin)->post('/admin/plugins/upload', ['plugin_archive' => $zip])->assertForbidden();
        $this->actingAs($admin)->post('/admin/themes/upload', ['theme_archive' => $zip])->assertForbidden();
        $this->actingAs($admin)->get('/admin/settings/update')->assertOk();
        $this->actingAs($admin)->post('/admin/settings/update/upload', ['update_zip' => $zip])->assertForbidden();
    }

    public function test_admin_role_cannot_grant_super_admin_role(): void
    {
        $admin = $this->createUserWithRole('admin');
        $superAdminRole = Role::where('slug', 'super_admin')->firstOrFail();

        $this->actingAs($admin)->post('/admin/users', [
            'name' => 'Escalated',
            'email' => 'escalated@example.test',
            'password' => 'secret-pass-1',
            'password_confirmation' => 'secret-pass-1',
            'roles' => [$superAdminRole->id],
        ])->assertSessionHas('error');

        $this->assertDatabaseMissing('users', ['email' => 'escalated@example.test']);

        // Nor promote an existing account (including its own).
        $this->actingAs($admin)->put("/admin/users/{$admin->id}", [
            'name' => $admin->name,
            'email' => $admin->email,
            'roles' => [$superAdminRole->id],
            'is_active' => 1,
        ])->assertSessionHas('error');

        $this->assertFalse($admin->fresh()?->isSuperAdmin());
    }

    public function test_admin_role_cannot_modify_a_super_admin_account(): void
    {
        $admin = $this->createUserWithRole('admin');
        $root = $this->createSuperAdmin(['email' => 'root@example.test']);

        $this->actingAs($admin)->put("/admin/users/{$root->id}", [
            'name' => 'Hijacked',
            'email' => 'root@example.test',
            'password' => 'new-secret-123',
            'password_confirmation' => 'new-secret-123',
            'roles' => [],
        ])->assertSessionHas('error');
        $this->assertSame('root@example.test', $root->fresh()?->email);
        $this->assertNotSame('Hijacked', $root->fresh()?->name);

        $this->actingAs($admin)->post("/admin/users/{$root->id}/toggle")->assertSessionHas('error');
        $this->assertTrue((bool) $root->fresh()?->is_active);

        $this->actingAs($admin)->post("/admin/users/{$root->id}/reset-2fa")->assertSessionHas('error');
    }

    public function test_last_super_admin_cannot_lose_the_role(): void
    {
        $root = $this->createSuperAdmin();

        $this->actingAs($root)->put("/admin/users/{$root->id}", [
            'name' => $root->name,
            'email' => $root->email,
            'roles' => [],
            'is_active' => 1,
        ])->assertSessionHas('error');

        $this->assertTrue((bool) $root->fresh()?->isSuperAdmin());
    }

    public function test_deactivated_account_is_logged_out_of_admin(): void
    {
        $admin = $this->createUserWithRole('admin', ['is_active' => false]);

        $this->actingAs($admin)->get('/admin/plugins')->assertRedirect(route('login'));
        $this->assertGuest();
    }
}
