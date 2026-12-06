<?php

declare(strict_types=1);

namespace Tests\Feature\Security;

use Core\Recovery\SafeModeManager;
use Core\Security\Audit\Models\AuditLog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Plugin, theme and recovery actions must leave an audit trail (SECURITY.md §5, ADR-0007).
 */
class AdminActionsAuditTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['cms.plugins.path' => base_path('Plugins')]);
    }

    public function test_plugin_lifecycle_actions_are_audited_with_actor(): void
    {
        $admin = $this->createSuperAdmin();

        $this->actingAs($admin)->post('/admin/plugins/lcmscore.demo-hello/enable')->assertSessionHas('success');
        $this->actingAs($admin)->post('/admin/plugins/lcmscore.demo-hello/disable')->assertSessionHas('success');
        $this->actingAs($admin)->post('/admin/plugins/lcmscore.demo-hello/uninstall', ['purge_data' => 1])->assertSessionHas('success');

        foreach (['plugin.installed', 'plugin.activated', 'plugin.deactivated', 'plugin.uninstalled'] as $action) {
            $this->assertDatabaseHas('cms_audit_logs', [
                'action' => $action,
                'resource_type' => 'Plugin',
                'resource_id' => 'lcmscore.demo-hello',
                'user_id' => $admin->id,
            ]);
        }
    }

    public function test_failed_plugin_action_is_audited_as_failure(): void
    {
        $admin = $this->createSuperAdmin();

        $this->actingAs($admin)->post('/admin/plugins/vendor.missing/install')->assertSessionHas('error');

        $log = AuditLog::query()->where('action', 'plugin.installed.failed')->first();
        $this->assertNotNull($log);
        $this->assertSame('vendor.missing', $log->resource_id);
        $this->assertArrayHasKey('error', (array) $log->new_values);
    }

    public function test_failed_theme_action_is_audited_as_failure(): void
    {
        $admin = $this->createSuperAdmin();

        $this->actingAs($admin)->post('/admin/themes/vendor-missing-theme/delete')->assertSessionHas('error');

        $this->assertDatabaseHas('cms_audit_logs', [
            'action' => 'theme.deleted.failed',
            'resource_type' => 'Theme',
            'resource_id' => 'vendor-missing-theme',
            'user_id' => $admin->id,
        ]);
    }

    public function test_cli_plugin_and_safe_mode_actions_are_audited(): void
    {
        $sentinel = storage_path('framework/cms_safe_mode_audit_test');
        $this->app->instance(SafeModeManager::class, new SafeModeManager($sentinel));

        try {
            $this->artisan('cms:plugin:enable', ['id' => 'lcmscore.demo-hello'])->assertSuccessful();
            $this->artisan('cms:plugin:disable', ['id' => 'lcmscore.demo-hello'])->assertSuccessful();
            $this->artisan('cms:recovery:safe-mode', ['--on' => true])->assertSuccessful();
            $this->artisan('cms:recovery:safe-mode', ['--off' => true])->assertSuccessful();
        } finally {
            @unlink($sentinel);
        }

        foreach (['plugin.activated', 'plugin.deactivated', 'recovery.safe_mode.enabled', 'recovery.safe_mode.disabled'] as $action) {
            $log = AuditLog::query()->where('action', $action)->first();
            $this->assertNotNull($log, "Missing audit entry [{$action}].");
            $this->assertSame('cli', ((array) $log->new_values)['channel'] ?? null);
        }
    }
}
