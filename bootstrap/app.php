<?php

declare(strict_types=1);

use Core\CoreServiceProvider;
use Core\Http\Middleware\CheckMaintenanceMode;
use Core\Http\Middleware\EnforceTwoFactor;
use Core\Http\Middleware\EnsureAdminAccess;
use Core\Http\Middleware\EnsureUserHasPermission;
use Core\Http\Middleware\EnsureUserIsSuperAdmin;
use Core\Http\Middleware\ProtectAdminArea;
use Core\Http\Middleware\SecurityHeaders;
use Core\Http\Middleware\SetLocale;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;

$app = Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../Core/routes/web.php',
        commands: __DIR__.'/../Core/routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->web(prepend: [
            // First in the group, so redirects, the maintenance page and the error pages of matched routes get the headers too.
            // A URL that matches no route fails before this group: its 404 page has none (ADR-0018).
            SecurityHeaders::class,
        ], append: [
            SetLocale::class,
            CheckMaintenanceMode::class,
            // Safety net: every /admin* request by an authenticated user requires admin access (ADR-0007).
            ProtectAdminArea::class,
            // An account the site requires 2FA for enrols before entering /admin* (ADR-0019).
            EnforceTwoFactor::class,
        ]);

        $middleware->alias([
            'permission' => EnsureUserHasPermission::class,
            'admin.access' => EnsureAdminAccess::class,
            'super_admin' => EnsureUserIsSuperAdmin::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );

        $exceptions->render(function (Illuminate\Http\Exceptions\PostTooLargeException $e, Request $request) {
            if ($request->is('api/*') || $request->expectsJson()) {
                return response()->json([
                    'message' => 'La taille des données transmises dépasse la limite autorisée par le serveur (post_max_size).',
                ], 413);
            }

            $postMax = ini_get('post_max_size') ?: '8M';

            return redirect()->back()->with('error', "Le fichier ou les données transmises dépassent la limite autorisée par le serveur PHP (post_max_size = {$postMax}).");
        });
    })
    ->withProviders([
        CoreServiceProvider::class,
    ])->create();

$app->useAppPath($app->basePath('Core'));

return $app;
