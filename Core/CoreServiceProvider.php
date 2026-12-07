<?php

declare(strict_types=1);

namespace Core;

use Core\Admin\NavigationRegistry;
use Core\Audit\AuditLogger;
use Core\Auth\TwoFactor\RecoveryCodeService;
use Core\Auth\TwoFactor\TotpService;
use Core\Console\Commands\DisableTwoFactorCommand;
use Core\Console\Commands\EnableTwoFactorCommand;
use Core\Console\Commands\PluginDisableCommand;
use Core\Console\Commands\PluginEnableCommand;
use Core\Console\Commands\PluginListCommand;
use Core\Console\Commands\PluginPublishAssetsCommand;
use Core\Console\Commands\PluginSeedCommand;
use Core\Console\Commands\SafeModeCommand;
use Core\Console\Commands\ThemeActivateCommand;
use Core\Console\Commands\ThemeListCommand;
use Core\Console\Commands\ThemePublishAssetsCommand;
use Core\Content\HtmlContentSanitizer;
use Core\Contracts\ContentSanitizerInterface;
use Core\Hooks\HookManager;
use Core\Plugin\Assets\PluginAssetManager;
use Core\Plugin\Autoload\PluginClassLoader;
use Core\Plugin\Database\PluginMigrationManager;
use Core\Plugin\Database\PluginSeederManager;
use Core\Plugin\Dependencies\DependencyResolver;
use Core\Plugin\Discovery\ManifestValidator;
use Core\Plugin\Discovery\PluginDiscovery;
use Core\Plugin\Installer\PluginZipInstaller;
use Core\Plugin\Permissions\PermissionRegistry;
use Core\Plugin\Permissions\PluginPermissionSynchronizer;
use Core\Plugin\PluginManager;
use Core\Plugin\PluginRegistry;
use Core\Plugin\Recovery\PluginQuarantineHandler;
use Core\Plugin\Recovery\SafeModeManager;
use Core\RBAC\PermissionGate;
use Core\RBAC\RbacManager;
use Core\Settings\SettingManager;
use Core\Support\Compat\LegacyClassAliases;
use Core\System\MailTesterService;
use Core\Theme\Assets\ThemeAssetManager;
use Core\Theme\Discovery\ThemeDiscovery;
use Core\Theme\Installer\ThemeZipInstaller;
use Core\Theme\ThemeManager;
use Core\Updater\Backup\BackupService;
use Core\Updater\CoreZipUpdater;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\ServiceProvider;

class CoreServiceProvider extends ServiceProvider
{
    /**
     * Register any core CMS services.
     */
    public function register(): void
    {
        $this->mergeConfigFrom(
            base_path('config/cms.php'),
            'cms'
        );

        LegacyClassAliases::register($this->app);

        $this->app->singleton(ManifestValidator::class);
        $this->app->singleton(PluginClassLoader::class);
        $this->app->singleton(PluginDiscovery::class);
        $this->app->singleton(PluginZipInstaller::class);
        $this->app->singleton(DependencyResolver::class);
        $this->app->singleton(HookManager::class);
        $this->app->singleton(PluginMigrationManager::class);
        $this->app->singleton(PluginSeederManager::class);
        $this->app->singleton(PluginRegistry::class);
        $this->app->singleton(PermissionRegistry::class);
        $this->app->singleton(PluginPermissionSynchronizer::class);
        $this->app->singleton(NavigationRegistry::class);
        $this->app->singleton(Contracts\ContentProviderRegistryInterface::class, Content\ContentProviderRegistry::class);
        $this->app->singleton(SafeModeManager::class);
        $this->app->singleton(PluginQuarantineHandler::class);
        $this->app->singleton(PluginAssetManager::class);
        $this->app->singleton(PluginManager::class);
        $this->app->singleton(ThemeDiscovery::class);
        $this->app->singleton(ThemeAssetManager::class);
        $this->app->singleton(ThemeManager::class);
        $this->app->singleton(ThemeZipInstaller::class);

        // Security & Settings & RBAC Services
        $this->app->singleton(SettingManager::class);
        $this->app->singleton(TotpService::class);
        $this->app->singleton(RecoveryCodeService::class);
        $this->app->singleton(AuditLogger::class);
        $this->app->singleton(RbacManager::class);
        $this->app->singleton(MailTesterService::class);

        // Public content sanitization contract (ADR-0008)
        $this->app->singleton(ContentSanitizerInterface::class, HtmlContentSanitizer::class);

        // Core Updater Services
        $this->app->singleton(BackupService::class);
        $this->app->singleton(CoreZipUpdater::class);
    }

    /**
     * Bootstrap any core CMS services.
     */
    public function boot(): void
    {
        $this->loadMigrationsFrom(base_path('database/migrations'));

        // Named limiters used by plugins via throttle:<name> (P9-T10 / ADR-0014).
        Http\RateLimiting\CmsRateLimiters::register();

        // Super admin bypass and role permissions, checked before any ability (RBAC).
        PermissionGate::register();

        $viewsPath = __DIR__.'/resources/views';
        if (is_dir($viewsPath)) {
            $this->loadViewsFrom($viewsPath, 'core');
            config(['view.paths' => array_values(array_unique(array_merge([$viewsPath], (array) config('view.paths', []))))]);
        }

        $adminRoutes = __DIR__.'/routes/admin.php';
        if (file_exists($adminRoutes)) {
            $this->loadRoutesFrom($adminRoutes);
        }

        if ($this->app->runningInConsole()) {
            $this->commands([
                PluginListCommand::class,
                PluginEnableCommand::class,
                PluginDisableCommand::class,
                SafeModeCommand::class,
                PluginPublishAssetsCommand::class,
                PluginSeedCommand::class,
                ThemePublishAssetsCommand::class,
                ThemeListCommand::class,
                ThemeActivateCommand::class,
                EnableTwoFactorCommand::class,
                DisableTwoFactorCommand::class,
                Console\Commands\UpdateKeygenCommand::class,
                Console\Commands\UpdatePackageCommand::class,
                Console\Commands\PluginCacheCommand::class,
                Console\Commands\PluginClearCommand::class,
            ]);
        }

        // `php artisan optimize` / `optimize:clear` also build / drop the plugin
        // discovery cache (P9-T7 / ADR-0011).
        $this->optimizes(optimize: 'cms:plugin:cache', clear: 'cms:plugin:clear', key: 'cms-plugins');

        $this->registerContentSanitizerDirectives();

        $this->app->make(SettingManager::class)->loadAndApplyConfigOverrides();

        $hookManager = $this->app->make(HookManager::class);

        $hookManager->addFilter('cms.head', function (string $content): string {
            $settings = app(SettingManager::class);
            $headTags = (string) $settings->get('appearance_custom_head_tags', '');
            $customCss = (string) $settings->get('appearance_custom_css', '');

            $injected = '';
            if (trim($headTags) !== '') {
                $injected .= "\n".$headTags;
            }
            if (trim($customCss) !== '') {
                $injected .= "\n<style type=\"text/css\" id=\"lcms-custom-css\">\n".$customCss."\n</style>";
            }

            return $content.$injected;
        }, priority: 100);

        $hookManager->addFilter('cms.footer', function (string $content): string {
            $settings = app(SettingManager::class);
            $customJs = (string) $settings->get('appearance_custom_js', '');

            if (trim($customJs) !== '') {
                return $content."\n<script id=\"lcms-custom-js\">\n".$customJs."\n</script>";
            }

            return $content;
        }, priority: 100);

        $this->app->booted(function (): void {
            $this->app->make(PluginManager::class)->boot();
            $this->app->make(ThemeManager::class)->boot();
        });
    }

    /**
     * Blade directives that render author-provided HTML through the sanitizer (ADR-0008):
     *   safeHtml(expr)        editorial rich text (pages, posts…)
     *   safeCustomHtml(expr)  "custom HTML" blocks (also allows style/class attributes)
     *   safeUrl(expr)         author-provided link / media URL, escaped
     */
    private function registerContentSanitizerDirectives(): void
    {
        $contract = '\\'.ContentSanitizerInterface::class;

        Blade::directive(
            'safeHtml',
            static fn (string $expression): string => '<?php echo app('.$contract.'::class)->sanitizeRichText((string) ('.$expression.')); ?>'
        );

        Blade::directive(
            'safeCustomHtml',
            static fn (string $expression): string => '<?php echo app('.$contract.'::class)->sanitizeCustomHtml((string) ('.$expression.')); ?>'
        );

        // safeUrl(expr): HTML-escaped URL with script-capable schemes replaced by "#".
        Blade::directive(
            'safeUrl',
            static fn (string $expression): string => '<?php echo e(app('.$contract.'::class)->sanitizeUrl((string) ('.$expression.'))); ?>'
        );
    }
}
