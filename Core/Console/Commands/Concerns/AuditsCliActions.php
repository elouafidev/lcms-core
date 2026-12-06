<?php

declare(strict_types=1);

namespace Core\Console\Commands\Concerns;

use Core\Security\Audit\AuditLogger;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Records CLI administrative actions in the audit trail.
 *
 * Recovery commands must keep working when the database is unreachable
 * (Safe Mode during an incident): a failed audit write never aborts the
 * command, but it is reported on the console and in the application log.
 *
 * @mixin Command
 */
trait AuditsCliActions
{
    /**
     * @param  array<string, mixed>  $context
     */
    protected function auditCliAction(string $action, string $resourceType, string $resourceId, array $context = []): void
    {
        $context['channel'] = 'cli';

        try {
            app(AuditLogger::class)->log(
                action: $action,
                resourceType: $resourceType,
                resourceId: $resourceId,
                newValues: $context
            );
        } catch (Throwable $e) {
            Log::warning("Audit log write failed for CLI action [{$action}] on [{$resourceType}:{$resourceId}]: {$e->getMessage()}");
            $this->warn("Avertissement : l'action n'a pas pu être consignée dans le journal d'audit ({$e->getMessage()}).");
        }
    }
}
