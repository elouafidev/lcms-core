<?php

declare(strict_types=1);

namespace Core\Http\Middleware;

use Closure;
use Core\Auth\Models\User;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Restricts code-executing operations (plugin/theme ZIP import, Core update)
 * to accounts holding the super_admin role (route alias: "super_admin").
 */
class EnsureUserIsSuperAdmin
{
    /**
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if (! $user instanceof User) {
            abort(401, 'Non authentifié.');
        }

        if (! $user->isSuperAdmin()) {
            abort(403, 'Accès refusé : cette opération est réservée au rôle Super Administrateur.');
        }

        return $next($request);
    }
}
