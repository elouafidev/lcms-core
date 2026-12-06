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

    'version' => env('CMS_VERSION', '2.0.0'),

    'table_prefix' => env('CMS_TABLE_PREFIX', 'cms_'),
];
