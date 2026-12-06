<?php

declare(strict_types=1);

namespace Core\Console\Commands;

use Core\Permissions\Services\PluginPermissionSynchronizer;
use Core\PluginDiscovery\PluginDiscovery;
use Illuminate\Console\Command;

/**
 * Remove the plugin discovery cache and force a permission resynchronization
 * on the next boot (P9-T7 / ADR-0011). Also run by `php artisan optimize:clear`.
 */
class PluginClearCommand extends Command
{
    /**
     * @var string
     */
    protected $signature = 'cms:plugin:clear';

    /**
     * @var string
     */
    protected $description = 'Remove the plugin discovery cache file';

    public function handle(PluginDiscovery $discovery, PluginPermissionSynchronizer $permissionSynchronizer): int
    {
        $removed = $discovery->clearCache();
        $permissionSynchronizer->forgetFingerprint();

        $this->components->info($removed
            ? 'Plugin discovery cache cleared.'
            : 'No plugin discovery cache to clear.');

        return self::SUCCESS;
    }
}
