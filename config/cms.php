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
