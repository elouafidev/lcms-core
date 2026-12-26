<?php

declare(strict_types=1);

namespace Core\Console\Commands;

use Core\Audit\AuditLogger;
use Core\Auth\Models\User;
use Core\Auth\TwoFactor\TwoFactorPolicy;
use Illuminate\Console\Command;

class DisableTwoFactorCommand extends Command
{
    /**
     * @var string
     */
    protected $signature = 'cms:recovery:disable-2fa {email : The user email to disable 2FA for}';

    /**
     * @var string
     */
    protected $description = 'Emergency command to disable two-factor authentication for an account';

    public function handle(AuditLogger $auditLogger, TwoFactorPolicy $twoFactorPolicy): int
    {
        $rawEmail = $this->argument('email');
        $email = is_string($rawEmail) ? trim($rawEmail) : '';

        /** @var User|null $user */
        $user = User::where('email', $email)->first();

        if ($user === null) {
            $this->error("User not found with email: {$email}");

            return self::FAILURE;
        }

        if (! $user->hasTwoFactorEnabled()) {
            $this->warn("User {$email} does not have 2FA enabled.");

            return self::SUCCESS;
        }

        $user->two_factor_secret = null;
        $user->two_factor_recovery_codes = null;
        $user->two_factor_confirmed_at = null;
        $user->save();

        $auditLogger->log(
            action: 'security.2fa.disabled_cli_recovery',
            resourceType: 'User',
            resourceId: (string) $user->id,
            user: $user
        );

        $this->info("Two-Factor Authentication has been successfully DISABLED for {$email}.");

        // ADR-0019: the account still gets in, through the enrolment page.
        if ($twoFactorPolicy->isRequiredFor($user)) {
            $requirement = $twoFactorPolicy->requirement()->value;
            $this->warn("The site requires 2FA for this account (CMS_2FA_REQUIRED={$requirement}): after logging in, it must enrol a new authenticator at /login/2fa/setup before entering the administration.");
            $this->line('Without any authenticator at hand, set CMS_2FA_REQUIRED=none (then run php artisan config:clear if the configuration is cached).');
        }

        return self::SUCCESS;
    }
}
