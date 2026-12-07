<?php

declare(strict_types=1);

namespace Core\Http\Middleware;

use Closure;
use Core\Auth\Models\User;
use Illuminate\Contracts\Auth\StatefulGuard;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * Gatekeeper of the administration area (route alias: "admin.access").
 *
 * Denies any authenticated account that is inactive or holds no RBAC
 * permission at all, regardless of the fine-grained "permission:*" checks
 * declared on each route. See ADR-0007.
 */
class EnsureAdminAccess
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

        return $this->authorize($request, $user) ?? $next($request);
    }

    /**
     * Return a denial response when the user may not enter the admin area, null otherwise.
     */
    public function authorize(Request $request, User $user): ?Response
    {
        if (! $user->isActiveAccount()) {
            $guard = Auth::guard('web');
            if ($guard instanceof StatefulGuard) {
                $guard->logout();
            }

            if ($request->hasSession()) {
                $request->session()->invalidate();
                $request->session()->regenerateToken();
            }

            if ($request->expectsJson()) {
                abort(403, 'Ce compte est inactif ou désactivé.');
            }

            return redirect()->route('login')->withErrors([
                'email' => 'Ce compte est inactif ou désactivé. Veuillez contacter un administrateur.',
            ]);
        }

        if (! $user->canAccessAdmin()) {
            abort(403, "Accès refusé : aucune permission d'administration n'est attribuée à ce compte.");
        }

        return null;
    }
}
