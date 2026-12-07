<?php

declare(strict_types=1);

namespace Core\Http\RateLimiting;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;

/**
 * Named rate limiters offered by the Core to plugins (P9-T10 / ADR-0014).
 *
 * Plugins reference them with `throttle:<name>` and never define their own
 * global limiters. Limits come from `cms.rate_limits` (per minute).
 */
final class CmsRateLimiters
{
    /**
     * Headless/REST API, keyed by bearer token (hashed) or client IP.
     */
    public const API = 'cms-api';

    /**
     * Public write endpoints (form submissions, newsletter subscription).
     */
    public const SUBMIT = 'cms-submit';

    /**
     * Public search (full page and live suggestions).
     */
    public const SEARCH = 'cms-search';

    /**
     * Order placement.
     */
    public const CHECKOUT = 'cms-checkout';

    private const DEFAULTS = [
        self::API => 60,
        self::SUBMIT => 10,
        self::SEARCH => 60,
        self::CHECKOUT => 10,
    ];

    public static function register(): void
    {
        RateLimiter::for(self::API, static function (Request $request): Limit {
            $token = $request->bearerToken();
            $key = is_string($token) && $token !== ''
                ? 'token:'.hash('sha256', $token)
                : 'ip:'.$request->ip();

            return Limit::perMinute(self::limit(self::API))->by(self::API.'|'.$key);
        });

        foreach ([self::SUBMIT, self::SEARCH, self::CHECKOUT] as $name) {
            RateLimiter::for($name, static fn (Request $request): Limit => Limit::perMinute(self::limit($name))
                ->by($name.'|ip:'.$request->ip()));
        }
    }

    public static function limit(string $name): int
    {
        $configured = config('cms.rate_limits.'.$name);

        return max(1, is_numeric($configured) ? (int) $configured : self::DEFAULTS[$name] ?? 60);
    }
}
