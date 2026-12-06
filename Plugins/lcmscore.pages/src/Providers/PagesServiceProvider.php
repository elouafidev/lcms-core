<?php

declare(strict_types=1);

namespace Plugins\Pages\Providers;

use Core\Admin\NavigationRegistry;
use Core\Contracts\ContentProviderRegistryInterface;
use Illuminate\Support\ServiceProvider;
use Plugins\Pages\Content\PagesContentProvider;

class PagesServiceProvider extends ServiceProvider
{
    /**
     * Register any plugin services in the container.
     */
    public function register(): void
    {
        // Container bindings for pages
    }

    /**
     * Bootstrap any plugin services.
     */
    public function boot(): void
    {
        $pluginRoot = dirname(__DIR__, 2);

        $viewsPath = $pluginRoot.'/resources/views';
        if (is_dir($viewsPath)) {
            $this->loadViewsFrom($viewsPath, 'pages');
        }

        $routesPath = $pluginRoot.'/routes/web.php';
        if (file_exists($routesPath)) {
            $this->loadRoutesFrom($routesPath);
        }

        if ($this->app->bound(NavigationRegistry::class)) {
            /** @var NavigationRegistry $navigation */
            $navigation = $this->app->make(NavigationRegistry::class);
            $navigation->registerItem(
                id: 'pages-management',
                label: 'Pages Statiques',
                url: '/admin/pages',
                icon: 'bi bi-file-text',
                priority: 25,
                permission: 'pages.manage',
                pluginId: 'lcmscore.pages'
            );
        }

        // Content providers for search / headless API (P9-T8 / ADR-0012).
        if ($this->app->bound(ContentProviderRegistryInterface::class)) {
            /** @var ContentProviderRegistryInterface $contentProviders */
            $contentProviders = $this->app->make(ContentProviderRegistryInterface::class);
            $contentProviders->registerSearchable('lcmscore.pages', PagesContentProvider::class);
            $contentProviders->registerHeadless('lcmscore.pages', PagesContentProvider::class);
        }
    }
}
