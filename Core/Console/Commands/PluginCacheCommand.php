<?php

declare(strict_types=1);

namespace Core\Console\Commands;

use Core\Plugin\Discovery\PluginDiscovery;
use Illuminate\Console\Command;

/**
 * Build the plugin discovery cache (P9-T7 / ADR-0011). Also run by `php artisan optimize`.
 */
class PluginCacheCommand extends Command
{
    /**
     * @var string
     */
    protected $signature = 'cms:plugin:cache';

    /**
     * @var string
     */
    protected $description = 'Scan the plugins directory and cache the validated manifests for faster boot';

    public function handle(PluginDiscovery $discovery): int
    {
        $plugins = $discovery->cache();

        $this->components->info(sprintf(
            'Plugin discovery cached: %d plugin(s) in [%s].',
            $plugins->count(),
            $discovery->getCachePath()
        ));

        return self::SUCCESS;
    }
}
