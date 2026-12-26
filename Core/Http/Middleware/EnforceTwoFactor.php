<?php

declare(strict_types=1);

namespace Core\Http\Middleware;

use Closure;
use Core\Auth\Models\User;
use Core\Auth\TwoFactor\TwoFactorPolicy;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Sends an account that must use two-factor authentication, but has not
 * enabled it yet, to the enrolment page before it enters the administration
 * area (P9-T14, ADR-0019). JSON requests receive a 403 instead.
 *
 * The enrolment page (/login/2fa/setup) and the logout route are outside
 * /admin, so they stay reachable; so does the maintenance-mode exemption of
 * login/*.
 */
final class EnforceTwoFactor
{
    public function __construct(
        private readonly TwoFactorPolicy $policy
    ) {}

    /**
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if (! $user instanceof User || ! $request->is('admin', 'admin/*') || ! $this->policy->mustEnroll($user)) {
            return $next($request);
        }

        if ($request->expectsJson()) {
            return response()->json([
                'message' => 'La double authentification (2FA) est obligatoire pour votre compte : activez-la pour accéder à l\'administration.',
                'two_factor_setup_url' => route('2fa.setup'),
            ], Response::HTTP_FORBIDDEN);
        }

        // Remembers the requested page, reached again once the account is enrolled.
        return redirect()->guest(route('2fa.setup'));
    }
}
