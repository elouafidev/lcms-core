<?php

declare(strict_types=1);

namespace Core\Auth\TwoFactor;

use Core\Auth\Models\User;

/**
 * Accounts that must use two-factor authentication (P9-T14, ADR-0019), set by
 * `cms.auth.two_factor.required` (CMS_2FA_REQUIRED).
 */
enum TwoFactorRequirement: string
{
    /** No account is forced to use 2FA (default). */
    case None = 'none';

    /** Accounts holding the super_admin role. */
    case SuperAdmin = 'super_admin';

    /** Accounts holding the super_admin or the admin role. */
    case Admin = 'admin';

    /** Every account allowed into the administration area (at least one permission). */
    case All = 'all';

    /**
     * Reads the configured value. An empty value means no requirement; an
     * unknown one falls back to the strictest level rather than silently
     * dropping the requirement (fail closed). Nobody is locked out by it: an
     * account without 2FA is sent to the enrolment page.
     */
    public static function fromConfig(mixed $value): self
    {
        if ($value === null || $value === false) {
            return self::None;
        }

        if (! is_string($value)) {
            return self::All;
        }

        $value = strtolower(trim($value));

        return $value === '' ? self::None : (self::tryFrom($value) ?? self::All);
    }

    public function appliesTo(User $user): bool
    {
        return match ($this) {
            self::None => false,
            self::SuperAdmin => $user->isSuperAdmin(),
            self::Admin => $user->hasRole(['super_admin', 'admin']),
            self::All => $user->canAccessAdmin(),
        };
    }
}
