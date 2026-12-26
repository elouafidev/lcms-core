<?php

declare(strict_types=1);

namespace Tests\Feature\Security;

use Core\Audit\Models\AuditLog;
use Core\Auth\Models\User;
use Core\Auth\TwoFactor\RecoveryCodeService;
use Core\Auth\TwoFactor\TwoFactorRequirement;
use Core\Settings\SettingManager;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Hash;
use PragmaRX\Google2FA\Google2FA;
use Tests\TestCase;

/**
 * Optional mandatory two-factor authentication (P9-T14, ADR-0019).
 */
class TwoFactorEnforcementTest extends TestCase
{
    use RefreshDatabase;

    private const SECRET = 'JBSWY3DPEHPK3PXP';

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RoleSeeder::class);
    }

    public function test_nothing_is_enforced_by_default(): void
    {
        $this->assertSame(TwoFactorRequirement::None, TwoFactorRequirement::fromConfig(config('cms.auth.two_factor.required')));

        $this->actingAs($this->createSuperAdmin())
            ->get('/admin/settings/general')
            ->assertOk();
    }

    public function test_configured_value_is_read_fail_closed(): void
    {
        $this->assertSame(TwoFactorRequirement::None, TwoFactorRequirement::fromConfig(null));
        $this->assertSame(TwoFactorRequirement::None, TwoFactorRequirement::fromConfig(false));
        $this->assertSame(TwoFactorRequirement::None, TwoFactorRequirement::fromConfig(' '));
        $this->assertSame(TwoFactorRequirement::None, TwoFactorRequirement::fromConfig('none'));
        $this->assertSame(TwoFactorRequirement::SuperAdmin, TwoFactorRequirement::fromConfig(' SUPER_ADMIN '));
        $this->assertSame(TwoFactorRequirement::Admin, TwoFactorRequirement::fromConfig('admin'));
        $this->assertSame(TwoFactorRequirement::All, TwoFactorRequirement::fromConfig('all'));

        // Unknown values enforce the strictest level instead of nothing.
        $this->assertSame(TwoFactorRequirement::All, TwoFactorRequirement::fromConfig('superadmin'));
        $this->assertSame(TwoFactorRequirement::All, TwoFactorRequirement::fromConfig(true));
        $this->assertSame(TwoFactorRequirement::All, TwoFactorRequirement::fromConfig(1));
    }

    public function test_super_admin_level_sends_a_super_admin_without_2fa_to_enrolment(): void
    {
        $this->requireTwoFactor('super_admin');

        $this->actingAs($this->createSuperAdmin())
            ->get('/admin/settings/general')
            ->assertRedirect(route('2fa.setup'));

        $this->assertSame(url('/admin/settings/general'), session('url.intended'));
    }

    public function test_each_level_covers_its_own_accounts(): void
    {
        $superAdmin = $this->createSuperAdmin();
        $admin = $this->createUserWithRole('admin');
        $editor = $this->createUserWithRole('editor');

        $expectations = [
            'super_admin' => [true, false, false],
            'admin' => [true, true, false],
            'all' => [true, true, true],
            'none' => [false, false, false],
        ];

        foreach ($expectations as $level => [$superAdminForced, $adminForced, $editorForced]) {
            $this->requireTwoFactor($level);

            foreach ([[$superAdmin, $superAdminForced], [$admin, $adminForced], [$editor, $editorForced]] as [$user, $forced]) {
                $response = $this->actingAs($user)->get('/admin/settings/general');

                if ($forced) {
                    $response->assertRedirect(route('2fa.setup'));
                } else {
                    $response->assertOk();
                }
            }
        }
    }

    public function test_an_account_with_2fa_enters_the_administration(): void
    {
        $this->requireTwoFactor('all');

        $this->actingAs($this->createSuperAdmin($this->twoFactorAttributes()))
            ->get('/admin/settings/general')
            ->assertOk();
    }

    public function test_an_account_without_admin_access_is_still_refused_by_rbac(): void
    {
        $this->requireTwoFactor('all');

        /** @var User $member */
        $member = User::factory()->create();

        $this->actingAs($member)->get('/admin')->assertForbidden();
        $this->actingAs($member)->get('/')->assertOk();
    }

    public function test_json_requests_receive_a_403_with_the_enrolment_url(): void
    {
        $this->requireTwoFactor('super_admin');

        $this->actingAs($this->createSuperAdmin())
            ->getJson('/admin/settings/general')
            ->assertForbidden()
            ->assertJsonPath('two_factor_setup_url', route('2fa.setup'));
    }

    public function test_public_pages_stay_reachable_without_2fa(): void
    {
        $this->requireTwoFactor('all');

        $this->actingAs($this->createSuperAdmin())->get('/')->assertOk();
    }

    public function test_enrolment_page_requires_a_logged_in_account(): void
    {
        $this->get('/login/2fa/setup')->assertRedirect('/login');
        $this->post('/login/2fa/setup', ['code' => '123456'])->assertRedirect('/login');
    }

    public function test_enrolment_page_keeps_the_same_key_until_it_is_confirmed(): void
    {
        $this->requireTwoFactor('super_admin');
        $user = $this->createSuperAdmin();

        $this->actingAs($user)
            ->get('/login/2fa/setup')
            ->assertOk()
            ->assertSee('Activer la double authentification')
            ->assertSee('La politique de sécurité du site impose la double authentification', false);

        $secret = session('auth.2fa.setup_secret');
        $this->assertIsString($secret);

        $this->actingAs($user)->get('/login/2fa/setup')->assertOk()->assertSee($secret);
        $this->assertSame($secret, session('auth.2fa.setup_secret'));
    }

    public function test_enrolment_with_a_valid_code_enables_2fa_and_continues_to_the_requested_page(): void
    {
        $this->requireTwoFactor('super_admin');
        $user = $this->createSuperAdmin();

        $this->actingAs($user)->get('/admin/settings/general')->assertRedirect(route('2fa.setup'));
        $this->actingAs($user)->get('/login/2fa/setup')->assertOk();

        $secret = session('auth.2fa.setup_secret');
        $this->assertIsString($secret);

        $response = $this->actingAs($user)->post('/login/2fa/setup', [
            'code' => (new Google2FA)->getCurrentOtp($secret),
        ]);

        $response->assertOk();
        $response->assertSee('Double authentification activée');
        $response->assertSee(url('/admin/settings/general'));
        $response->assertSessionMissing('auth.2fa.setup_secret');

        $user->refresh();
        $this->assertTrue($user->hasTwoFactorEnabled());
        $this->assertSame($secret, Crypt::decryptString((string) $user->two_factor_secret));

        // The recovery codes shown are the ones stored, and they never went through the session.
        $codes = app(RecoveryCodeService::class)->decryptCodes($user->two_factor_recovery_codes);
        $this->assertCount(8, $codes);
        foreach ($codes as $code) {
            $response->assertSee($code);
        }
        $this->assertStringNotContainsString($codes[0], serialize(session()->all()));

        $this->assertTrue(AuditLog::query()->where('action', 'security.2fa.enabled')->where('resource_id', (string) $user->id)->exists());

        $this->actingAs($user)->get('/admin/settings/general')->assertOk();
    }

    public function test_enrolment_with_a_wrong_code_is_refused(): void
    {
        $this->requireTwoFactor('super_admin');
        $user = $this->createSuperAdmin();

        $this->actingAs($user)->get('/login/2fa/setup')->assertOk();

        $this->actingAs($user)
            ->post('/login/2fa/setup', ['code' => '000000'])
            ->assertRedirect(route('2fa.setup'))
            ->assertSessionHasErrors('code');

        $this->assertFalse($user->refresh()->hasTwoFactorEnabled());
        $this->actingAs($user)->get('/admin/settings/general')->assertRedirect(route('2fa.setup'));
    }

    public function test_enrolment_without_a_pending_key_is_refused(): void
    {
        $user = $this->createSuperAdmin();

        $this->actingAs($user)
            ->post('/login/2fa/setup', ['code' => '123456'])
            ->assertRedirect(route('2fa.setup'))
            ->assertSessionHasErrors('code');

        $this->assertFalse($user->refresh()->hasTwoFactorEnabled());
    }

    public function test_an_enrolled_account_is_sent_on_from_the_enrolment_page(): void
    {
        $this->actingAs($this->createSuperAdmin($this->twoFactorAttributes()))
            ->get('/login/2fa/setup')
            ->assertRedirect(route('admin.dashboard'));
    }

    public function test_enrolment_page_stays_reachable_in_maintenance_mode(): void
    {
        $this->requireTwoFactor('all');
        app(SettingManager::class)->set('maintenance_mode', true, 'boolean', 'general');

        // An editor may not browse the site during maintenance, but may still enrol.
        $this->actingAs($this->createUserWithRole('editor'))
            ->get('/login/2fa/setup')
            ->assertOk();
    }

    public function test_a_required_2fa_cannot_be_disabled_by_its_owner(): void
    {
        $this->requireTwoFactor('super_admin');
        $user = $this->createSuperAdmin($this->twoFactorAttributes(['password' => Hash::make('Secret123!')]));

        $this->actingAs($user)
            ->get('/admin/settings/general')
            ->assertOk()
            ->assertSee('two-factor-required-notice', false)
            ->assertDontSee('data-bs-target="#modalDisable2fa"', false);

        $this->actingAs($user)
            ->from('/admin/settings/general')
            ->post(route('admin.settings.general.2fa.disable'), ['confirm_password' => 'Secret123!'])
            ->assertRedirect('/admin/settings/general')
            ->assertSessionHas('error');

        $this->assertTrue($user->refresh()->hasTwoFactorEnabled());
    }

    public function test_a_2fa_that_is_not_required_can_still_be_disabled(): void
    {
        $this->requireTwoFactor('super_admin');
        $editor = $this->createUserWithRole('editor', $this->twoFactorAttributes(['password' => Hash::make('Secret123!')]));

        $this->actingAs($editor)
            ->post(route('admin.settings.general.2fa.disable'), ['confirm_password' => 'Secret123!'])
            ->assertSessionHas('success');

        $this->assertFalse($editor->refresh()->hasTwoFactorEnabled());
    }

    public function test_login_of_a_required_account_without_2fa_ends_on_the_enrolment_page(): void
    {
        $this->requireTwoFactor('super_admin');
        $user = $this->createSuperAdmin(['password' => Hash::make('Secret123!')]);

        $this->post('/login', ['email' => $user->email, 'password' => 'Secret123!'])
            ->assertRedirect('/admin');

        $this->assertAuthenticatedAs($user);
        $this->get('/admin')->assertRedirect(route('2fa.setup'));
        $this->get('/login/2fa/setup')->assertOk();
    }

    public function test_recovery_cli_restores_access_through_enrolment(): void
    {
        $this->requireTwoFactor('super_admin');
        $user = $this->createSuperAdmin($this->twoFactorAttributes([
            'email' => 'lost-device@lcms.local',
            'password' => Hash::make('Secret123!'),
        ]));

        $this->artisan('cms:recovery:disable-2fa', ['email' => 'lost-device@lcms.local'])
            ->expectsOutputToContain('successfully DISABLED')
            ->expectsOutputToContain('/login/2fa/setup')
            ->assertSuccessful();

        $this->assertFalse($user->refresh()->hasTwoFactorEnabled());

        // The password alone opens the session again; the administration asks for a new enrolment.
        $this->post('/login', ['email' => 'lost-device@lcms.local', 'password' => 'Secret123!'])
            ->assertRedirect('/admin');
        $this->get('/admin')->assertRedirect(route('2fa.setup'));
        $this->get('/login/2fa/setup')->assertOk();

        // Last resort without any authenticator: lifting the requirement.
        $this->requireTwoFactor('none');
        $this->get('/admin/settings/general')->assertOk();
    }

    private function requireTwoFactor(string $level): void
    {
        config(['cms.auth.two_factor.required' => $level]);
    }

    /**
     * @param  array<string, mixed>  $attributes
     * @return array<string, mixed>
     */
    private function twoFactorAttributes(array $attributes = []): array
    {
        return $attributes + [
            'two_factor_secret' => Crypt::encryptString(self::SECRET),
            'two_factor_recovery_codes' => app(RecoveryCodeService::class)->encryptCodes(['RECOVERY-ONE', 'RECOVERY-TWO']),
            'two_factor_confirmed_at' => now(),
        ];
    }
}
