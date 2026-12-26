<?php

declare(strict_types=1);

namespace Core\Http\Controllers\Auth;

use Core\Audit\AuditLogger;
use Core\Auth\Models\User;
use Core\Auth\TwoFactor\RecoveryCodeService;
use Core\Auth\TwoFactor\TotpService;
use Core\Auth\TwoFactor\TwoFactorPolicy;
use Core\Http\Controllers\Controller;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;

/**
 * Self-service two-factor enrolment (P9-T14, ADR-0019).
 *
 * The page an account is sent to when the site requires 2FA for it. It sits
 * outside /admin and needs no RBAC permission, so that any account concerned
 * can enrol, during maintenance mode too (login/* is exempt).
 */
class TwoFactorSetupController extends Controller
{
    /** Secret shown in the QR code, kept until the first code confirms it. */
    private const PENDING_SECRET = 'auth.2fa.setup_secret';

    public function __construct()
    {
        $this->middleware('auth');
    }

    /**
     * Show the QR code and the secret of a new TOTP key.
     */
    public function create(Request $request, TotpService $totpService, TwoFactorPolicy $policy): View|RedirectResponse
    {
        $user = $this->user($request);

        if ($user->hasTwoFactorEnabled()) {
            return redirect()->intended($this->defaultDestination($user));
        }

        $secret = $request->session()->get(self::PENDING_SECRET);
        if (! is_string($secret) || $secret === '') {
            $secret = $totpService->generateSecret();
            $request->session()->put(self::PENDING_SECRET, $secret);
        }

        return view('auth.two-factor-setup', [
            'secret' => $secret,
            'qrCodeSvg' => $totpService->getQrCodeSvg(
                company: (string) config('app.name', 'LCMS Core'),
                holder: (string) $user->email,
                secret: $secret,
                size: 190
            ),
            'required' => $policy->isRequiredFor($user),
        ]);
    }

    /**
     * Confirm the new key with a first code, then show the recovery codes once.
     */
    public function store(
        Request $request,
        TotpService $totpService,
        RecoveryCodeService $recoveryCodeService,
        AuditLogger $auditLogger
    ): View|RedirectResponse {
        $user = $this->user($request);

        if ($user->hasTwoFactorEnabled()) {
            return redirect()->intended($this->defaultDestination($user));
        }

        $request->validate([
            'code' => ['required', 'string'],
        ]);

        $secret = $request->session()->get(self::PENDING_SECRET);
        if (! is_string($secret) || $secret === '') {
            return redirect()->route('2fa.setup')->withErrors([
                'code' => 'La configuration a expiré : scannez le nouveau QR code puis saisissez le code affiché.',
            ]);
        }

        if (! $totpService->verify($secret, trim((string) $request->input('code')))) {
            return redirect()->route('2fa.setup')->withErrors([
                'code' => 'Le code saisi est incorrect ou a expiré.',
            ]);
        }

        $recoveryCodes = $recoveryCodeService->generate();

        $user->two_factor_secret = Crypt::encryptString($secret);
        $user->two_factor_recovery_codes = $recoveryCodeService->encryptCodes($recoveryCodes);
        $user->two_factor_confirmed_at = now();
        $user->save();

        $request->session()->forget(self::PENDING_SECRET);

        $auditLogger->log(
            action: 'security.2fa.enabled',
            resourceType: 'User',
            resourceId: (string) $user->id,
            user: $user
        );

        // Rendered rather than flashed, so the recovery codes are never stored in the session.
        $continueUrl = $request->session()->pull('url.intended');

        return view('auth.two-factor-setup', [
            'recoveryCodes' => $recoveryCodes,
            'continueUrl' => is_string($continueUrl) && $continueUrl !== '' ? $continueUrl : $this->defaultDestination($user),
        ]);
    }

    private function user(Request $request): User
    {
        /** @var User $user */
        $user = $request->user();

        return $user;
    }

    private function defaultDestination(User $user): string
    {
        return $user->canAccessAdmin() ? route('admin.dashboard') : url('/');
    }
}
