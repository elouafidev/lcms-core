<?php

declare(strict_types=1);

namespace Core\RBAC;

use Core\Auth\Models\User;
use Illuminate\Support\Facades\Gate;

/**
 * Global RBAC rule, checked before any ability or policy (ADR-0004).
 *
 * A super admin is granted every ability; any other user is granted the abilities
 * held through their roles. Otherwise the decision is left to the ability itself.
 */
final class PermissionGate
{
    public static function register(): void
    {
        Gate::before(static function (User $user, string $ability): ?bool {
            if ($user->isSuperAdmin()) {
                return true;
            }

            return $user->hasPermission($ability) ? true : null;
        });
    }
}
