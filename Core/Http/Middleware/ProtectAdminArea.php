<?php

declare(strict_types=1);

namespace Core\Http\Middleware;

use Closure;
use Core\Auth\Models\User;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Defense-in-depth safety net appended to the "web" middleware group.
 *
 * Any request whose path lives under /admin (Core or third-party plugin
 * routes alike) made by an authenticated user is checked with the same
 * rules as the "admin.access" route middleware. Guests are left to the
 * route's own "auth" middleware so that they are redirected to the login page.
 */
class ProtectAdminArea
{
    public function __construct(
        private readonly EnsureAdminAccess $adminAccess
    ) {}

    /**
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        if (! $request->is('admin', 'admin/*')) {
            return $next($request);
        }

        $user = $request->user();
        if (! $user instanceof User) {
            return $next($request);
        }

        return $this->adminAccess->authorize($request, $user) ?? $next($request);
    }
}
