<?php

declare(strict_types=1);

namespace Core\Support\Compat;

use Core\Admin\NavigationRegistry;
use Core\Auth\Models\User;
use Core\Hooks\Facades\Hook;
use Core\Hooks\HookManager;
use Core\Http\Controllers\Auth\ConfirmPasswordController;
use Core\Http\Controllers\Auth\ForgotPasswordController;
use Core\Http\Controllers\Auth\LoginController;
use Core\Http\Controllers\Auth\RegisterController;
use Core\Http\Controllers\Auth\ResetPasswordController;
use Core\Http\Controllers\Auth\VerificationController;
use Core\Http\Controllers\Controller;
use Core\Http\Middleware\CheckMaintenanceMode;
use Core\Http\Middleware\EnsureAdminAccess;
use Core\Http\Middleware\EnsureUserHasPermission;
use Core\Http\Middleware\EnsureUserIsSuperAdmin;
use Core\Http\Middleware\ProtectAdminArea;
use Core\Plugin\Assets\PluginAssetManager;
use Core\Plugin\PluginManager;
use Core\Plugin\PluginRegistry;
use Core\Plugin\Recovery\SafeModeManager;
use Core\Theme\Assets\ThemeAssetManager;
use Core\Theme\ThemeManager;
use Illuminate\Contracts\Container\Container;

/**
 * Former class names kept for backward compatibility.
 *
 * - `App\…` names predate ADR-0005 (app/ merged into Core/).
 * - `Core\…` names predate ADR-0016 (Core/ organised by module); they will be
 *   removed in 3.0. Only classes used outside the core have one.
 *
 * Each alias is registered twice: class_alias() for PHP, and Container::alias()
 * so that the former name resolves the very same (singleton) binding instead of
 * building a second instance. Aliases are declared eagerly at boot: `catch` and
 * `instanceof` never trigger autoloading, so a lazy alias would not match there.
 */
final class LegacyClassAliases
{
    /**
     * Former name => current class.
     *
     * @var array<string, class-string>
     */
    public const MAP = [
        // ADR-0005: names from before app/ was merged into Core/.
        'App\Models\User' => User::class,
        'App\Http\Controllers\Controller' => Controller::class,
        'App\Core\Hooks\Facades\Hook' => Hook::class,
        'App\Core\Hooks\HookManager' => HookManager::class,
        'App\Core\PluginRegistry\PluginRegistry' => PluginRegistry::class,
        'App\Core\Themes\ThemeAssetManager' => ThemeAssetManager::class,
        'App\Core\Recovery\SafeModeManager' => SafeModeManager::class,
        'App\Core\Admin\NavigationRegistry' => NavigationRegistry::class,
        // laravel/ui: Auth::routes() registers App\Http\Controllers\Auth\* when the
        // route group namespace has no matching controller (AuthRouteMethods).
        'App\Http\Controllers\Auth\LoginController' => LoginController::class,
        'App\Http\Controllers\Auth\RegisterController' => RegisterController::class,
        'App\Http\Controllers\Auth\ForgotPasswordController' => ForgotPasswordController::class,
        'App\Http\Controllers\Auth\ResetPasswordController' => ResetPasswordController::class,
        'App\Http\Controllers\Auth\ConfirmPasswordController' => ConfirmPasswordController::class,
        'App\Http\Controllers\Auth\VerificationController' => VerificationController::class,

        // ADR-0016: names from before Core/ was organised by module (removed in 3.0).
        'Core\PluginManager\PluginManager' => PluginManager::class,
        'Core\PluginRegistry\PluginRegistry' => PluginRegistry::class,
        'Core\Assets\PluginAssetManager' => PluginAssetManager::class,
        'Core\Recovery\SafeModeManager' => SafeModeManager::class,
        'Core\Themes\ThemeManager' => ThemeManager::class,
        'Core\Themes\ThemeAssetManager' => ThemeAssetManager::class,
        'Core\RBAC\Middleware\EnsureAdminAccess' => EnsureAdminAccess::class,
        'Core\RBAC\Middleware\EnsureUserHasPermission' => EnsureUserHasPermission::class,
        'Core\RBAC\Middleware\EnsureUserIsSuperAdmin' => EnsureUserIsSuperAdmin::class,
        'Core\RBAC\Middleware\ProtectAdminArea' => ProtectAdminArea::class,
        'Core\Settings\Middleware\CheckMaintenanceMode' => CheckMaintenanceMode::class,
        'Core\Models\User' => User::class,
    ];

    /**
     * PHP aliases live as long as the process, container aliases as long as the container.
     */
    private static bool $classAliasesDeclared = false;

    public static function register(Container $container): void
    {
        foreach (self::MAP as $legacy => $current) {
            $container->alias($current, $legacy);
        }

        // A process may build several applications (one per test, for instance): each new
        // container needs its aliases, but class_alias() cannot declare a name twice.
        if (self::$classAliasesDeclared) {
            return;
        }

        foreach (self::MAP as $legacy => $current) {
            class_alias($current, $legacy);
        }

        self::$classAliasesDeclared = true;
    }
}
