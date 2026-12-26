<?php

declare(strict_types=1);

return [
    /*
    |--------------------------------------------------------------------------
    | CMS Core Configuration
    |--------------------------------------------------------------------------
    |
    | Defines configuration parameters for plugin directories, discovery,
    | emergency safe mode and registry behavior.
    |
    */

    'plugins' => [
        'path' => env('CMS_PLUGINS_PATH', base_path('Plugins')),
        'cache_path' => env('CMS_PLUGINS_CACHE', storage_path('framework/cache/cms_plugins.php')),
        'autoload' => env('CMS_PLUGINS_AUTOLOAD', true),

        // ZIP import limits (P9-T9 / ADR-0013): zip-bomb protection.
        'zip' => [
            'max_entries' => (int) env('CMS_PLUGINS_ZIP_MAX_ENTRIES', 5000),
            'max_uncompressed_bytes' => (int) env('CMS_PLUGINS_ZIP_MAX_BYTES', 104857600), // 100 MiB
        ],
    ],

    // Named rate limiters offered to plugins (requests per minute, P9-T10 / ADR-0014).
    'rate_limits' => [
        'cms-api' => (int) env('CMS_RATE_LIMIT_API', 60),
        'cms-submit' => (int) env('CMS_RATE_LIMIT_SUBMIT', 10),
        'cms-search' => (int) env('CMS_RATE_LIMIT_SEARCH', 60),
        'cms-checkout' => (int) env('CMS_RATE_LIMIT_CHECKOUT', 10),
    ],

    'themes' => [
        'path' => env('CMS_THEMES_PATH', base_path('themes')),

        // ZIP import limits, the same as for plugins (P9-T14): zip-bomb protection.
        'zip' => [
            'max_entries' => (int) env('CMS_THEMES_ZIP_MAX_ENTRIES', 5000),
            'max_uncompressed_bytes' => (int) env('CMS_THEMES_ZIP_MAX_BYTES', 104857600), // 100 MiB
        ],
    ],

    'safe_mode' => [
        'enabled' => env('CMS_SAFE_MODE', false),
    ],

    /*
    |--------------------------------------------------------------------------
    | Authentication & Administration Access
    |--------------------------------------------------------------------------
    |
    | Public self-registration is disabled by default: a self-registered
    | account never receives any role, and administration access always
    | requires at least one RBAC permission (see ADR-0007).
    |
    */
    'auth' => [
        'registration_enabled' => (bool) env('CMS_REGISTRATION_ENABLED', false),

        /*
        | Mandatory two-factor authentication (P9-T14, ADR-0019):
        |   none         nobody is forced (default)
        |   super_admin  accounts holding the super_admin role
        |   admin        accounts holding the super_admin or admin role
        |   all          every account allowed into the administration
        |                (at least one permission, seeded "editor" and
        |                "user" roles included)
        | An unknown value enforces the strictest level. An account concerned
        | without 2FA is sent to /login/2fa/setup before entering /admin and
        | cannot disable its 2FA. Lost device: `php artisan
        | cms:recovery:disable-2fa <email>`, then enrol again at the next
        | login, or set CMS_2FA_REQUIRED=none.
        */
        'two_factor' => [
            'required' => env('CMS_2FA_REQUIRED', 'none'),
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | HTTP Security Headers (P9-T14, ADR-0018)
    |--------------------------------------------------------------------------
    |
    | Sent on every response of the "web" group by
    | Core\Http\Middleware\SecurityHeaders, unless the response already carries
    | the header. An empty value disables a header.
    |
    | HSTS is only sent on a request received over HTTPS. Behind a reverse
    | proxy that terminates TLS, configure the trusted proxies first.
    |
    | The default CSP only restricts what cannot break a site: <base>,
    | <object>/<embed> and framing by another site. Scripts and styles stay
    | unrestricted because the appearance customizer, the cms.head and
    | cms.footer hooks and many views output inline code. Try a stricter
    | policy with CMS_CSP_REPORT_ONLY=true before enforcing it.
    |
    */
    'security' => [
        'headers' => [
            'enabled' => (bool) env('CMS_SECURITY_HEADERS', true),
            'frame_options' => env('CMS_FRAME_OPTIONS', 'SAMEORIGIN'), // DENY, SAMEORIGIN or empty
            'referrer_policy' => env('CMS_REFERRER_POLICY', 'strict-origin-when-cross-origin'),
            'hsts' => [
                'enabled' => (bool) env('CMS_HSTS_ENABLED', true),
                'max_age' => (int) env('CMS_HSTS_MAX_AGE', 31536000), // one year
                'include_subdomains' => (bool) env('CMS_HSTS_INCLUDE_SUBDOMAINS', false),
                'preload' => (bool) env('CMS_HSTS_PRELOAD', false),
            ],
            'csp' => [
                'enabled' => (bool) env('CMS_CSP_ENABLED', true),
                'report_only' => (bool) env('CMS_CSP_REPORT_ONLY', false),
                'policy' => env('CMS_CSP_POLICY', "base-uri 'self'; object-src 'none'; frame-ancestors 'self'"),
            ],
        ],
    ],

    'version' => env('CMS_VERSION', '2.1.0'),

    'table_prefix' => env('CMS_TABLE_PREFIX', 'cms_'),

    /*
    |--------------------------------------------------------------------------
    | Core Updates (P9-T5, ADR-0009)
    |--------------------------------------------------------------------------
    |
    | Core update packages must be signed (Ed25519) by a trusted key. Only the
    | PUBLIC keys live here (base64, comma separated). Generate a key pair with
    | `php artisan cms:update:keygen` and build packages with
    | `php artisan cms:update:package`. Without any trusted key, every Core
    | update is refused (fail closed).
    |
    | database_backup: "required" refuses an update when the database cannot be
    | snapshotted (sqlite file, mysqldump/mariadb-dump, pg_dump); "best_effort"
    | continues and relies on rolling back the update's migration batch.
    |
    */
    'updates' => [
        'public_keys' => array_values(array_filter(array_map(
            'trim',
            explode(',', (string) env('CMS_UPDATE_PUBLIC_KEYS', ''))
        ))),
        'database_backup' => env('CMS_UPDATE_DATABASE_BACKUP', 'required'),
        'limits' => [
            'max_entries' => (int) env('CMS_UPDATE_MAX_ENTRIES', 10000),
            'max_uncompressed_bytes' => (int) env('CMS_UPDATE_MAX_UNCOMPRESSED_BYTES', 268435456), // 256 MiB
            'max_compression_ratio' => (int) env('CMS_UPDATE_MAX_COMPRESSION_RATIO', 100),
        ],
        'binaries' => [
            'mysqldump' => env('CMS_UPDATE_MYSQLDUMP_PATH', 'mysqldump'),
            'mysql' => env('CMS_UPDATE_MYSQL_PATH', 'mysql'),
            'pg_dump' => env('CMS_UPDATE_PG_DUMP_PATH', 'pg_dump'),
            'pg_restore' => env('CMS_UPDATE_PG_RESTORE_PATH', 'pg_restore'),
        ],
    ],
];
