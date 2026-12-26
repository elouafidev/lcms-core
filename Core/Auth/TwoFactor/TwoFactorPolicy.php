<?php

declare(strict_types=1);

namespace Core\Auth\TwoFactor;

use Core\Auth\Models\User;
use Illuminate\Contracts\Config\Repository;

/**
 * Applies the site's two-factor requirement (P9-T14, ADR-0019).
 *
 * The EnforceTwoFactor middleware of the HTTP layer applies it to the
 * administration area; an account concerned cannot disable its own 2FA
 * while the requirement holds.
 */
final class TwoFactorPolicy
{
    public function __construct(
        private readonly Repository $config
    ) {}

    public function requirement(): TwoFactorRequirement
    {
        return TwoFactorRequirement::fromConfig($this->config->get('cms.auth.two_factor.required', 'none'));
    }

    /**
     * Whether the site requires two-factor authentication for this account.
     */
    public function isRequiredFor(User $user): bool
    {
        return $this->requirement()->appliesTo($user);
    }

    /**
     * Whether the account must enrol before entering the administration area.
     */
    public function mustEnroll(User $user): bool
    {
        return ! $user->hasTwoFactorEnabled() && $this->isRequiredFor($user);
    }
}
