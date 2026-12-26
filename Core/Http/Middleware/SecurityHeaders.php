<?php

declare(strict_types=1);

namespace Core\Http\Middleware;

use Closure;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Adds the HTTP security headers to every response of the "web" group
 * (P9-T14, ADR-0018), configured under `cms.security.headers`.
 *
 * - X-Content-Type-Options: nosniff, always;
 * - X-Frame-Options (SAMEORIGIN by default) and Referrer-Policy;
 * - Strict-Transport-Security, only on a request received over HTTPS;
 * - a Content-Security-Policy, enforced or report-only. The default policy only
 *   restricts what cannot break a site (<base>, <object>/<embed>, framing by
 *   another site): scripts and styles stay unrestricted because the appearance
 *   customizer, the cms.head / cms.footer hooks and many views output inline code.
 *
 * A header the response already carries is left untouched: a controller or a
 * plugin that needs another policy sets its own.
 *
 * Being in the "web" group, it never sees a request that matches no route:
 * that 404 page, and the "api" group, get none of these headers.
 */
final class SecurityHeaders
{
    private const CONFIG = 'cms.security.headers';

    private const FRAME_OPTIONS = ['DENY', 'SAMEORIGIN'];

    /** Defaults used when a key is missing from the configuration; an empty value disables the header. */
    private const DEFAULT_FRAME_OPTIONS = 'SAMEORIGIN';

    private const DEFAULT_REFERRER_POLICY = 'strict-origin-when-cross-origin';

    private const DEFAULT_CSP = "base-uri 'self'; object-src 'none'; frame-ancestors 'self'";

    private const DEFAULT_HSTS_MAX_AGE = 31536000;

    public function __construct(
        private readonly Repository $config
    ) {}

    /**
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        if (! $this->flag('enabled', true)) {
            return $response;
        }

        foreach ($this->headersFor($request) as $name => $value) {
            if (! $response->headers->has($name)) {
                $response->headers->set($name, $value);
            }
        }

        return $response;
    }

    /**
     * @return array<string, string>
     */
    private function headersFor(Request $request): array
    {
        $headers = ['X-Content-Type-Options' => 'nosniff'];

        $frameOptions = $this->frameOptions();
        if ($frameOptions !== null) {
            $headers['X-Frame-Options'] = $frameOptions;
        }

        $referrerPolicy = $this->text('referrer_policy', self::DEFAULT_REFERRER_POLICY);
        if ($referrerPolicy !== null) {
            $headers['Referrer-Policy'] = $referrerPolicy;
        }

        if ($request->isSecure() && $this->flag('hsts.enabled', true)) {
            $headers['Strict-Transport-Security'] = $this->strictTransportSecurity();
        }

        $policy = $this->flag('csp.enabled', true) ? $this->text('csp.policy', self::DEFAULT_CSP) : null;
        if ($policy !== null) {
            $name = $this->flag('csp.report_only', false)
                ? 'Content-Security-Policy-Report-Only'
                : 'Content-Security-Policy';
            $headers[$name] = $policy;
        }

        return $headers;
    }

    /**
     * DENY or SAMEORIGIN; an empty value disables the header and any other
     * value falls back to SAMEORIGIN rather than leaving the site frameable.
     */
    private function frameOptions(): ?string
    {
        $value = $this->text('frame_options', self::DEFAULT_FRAME_OPTIONS);
        if ($value === null) {
            return null;
        }

        $value = strtoupper($value);

        return in_array($value, self::FRAME_OPTIONS, true) ? $value : 'SAMEORIGIN';
    }

    private function strictTransportSecurity(): string
    {
        $maxAge = $this->config->get(self::CONFIG.'.hsts.max_age', self::DEFAULT_HSTS_MAX_AGE);
        $value = 'max-age='.max(0, is_numeric($maxAge) ? (int) $maxAge : self::DEFAULT_HSTS_MAX_AGE);

        if ($this->flag('hsts.include_subdomains', false)) {
            $value .= '; includeSubDomains';
        }

        if ($this->flag('hsts.preload', false)) {
            $value .= '; preload';
        }

        return $value;
    }

    private function flag(string $key, bool $default): bool
    {
        $value = $this->config->get(self::CONFIG.'.'.$key, $default);

        if (is_bool($value)) {
            return $value;
        }

        if (is_string($value) || is_int($value)) {
            return filter_var($value, FILTER_VALIDATE_BOOL, FILTER_NULL_ON_FAILURE) ?? $default;
        }

        return $default;
    }

    /**
     * A non-empty header value on a single line, or null when the value is
     * empty or not a string (`false` from the environment, for instance).
     */
    private function text(string $key, string $default): ?string
    {
        $value = $this->config->get(self::CONFIG.'.'.$key, $default);
        if (! is_string($value)) {
            return null;
        }

        $value = trim((string) preg_replace('/\s+/', ' ', $value));

        return $value === '' ? null : $value;
    }
}
