<?php

declare(strict_types=1);

namespace Modules\Identity\Console;

use Illuminate\Console\Command;
use Modules\Identity\Actions\SyncRoleDefaults;

/**
 * V26: adds each role's missing code-default permissions (never removes; never re-adds one removed in the app).
 * Idempotent; run on every deploy (and once by a migration). --dry-run shows what would be added.
 */
final class SyncRoleDefaultsCommand extends Command
{
    protected $signature = 'identity:sync-role-defaults {--dry-run : Show what would be added, change nothing}';

    protected $description = 'Add missing default permissions to every role (never removes; respects removals made in the app)';

    public function handle(SyncRoleDefaults $action): int
    {
        $dryRun = (bool) $this->option('dry-run');
        $result = $action->handle($dryRun);
        $rows = [];

        foreach ($result as $role => $entry) {
            $rows[] = [$role, $entry['added'] === [] ? '-' : implode(', ', $entry['added']), $entry['skipped_removed'] === [] ? '-' : implode(', ', $entry['skipped_removed'])];
        }

        $this->table(['Role', $dryRun ? 'Would add' : 'Added', 'Skipped (removed in the app)'], $rows);

        foreach ($result as $role => $entry) {
            foreach ($entry['sensitive'] as $permission) {
                $this->warn('SENSITIVE '.($dryRun ? 'would be added' : 'added').": {$permission} → {$role}");
            }
        }

        $total = array_sum(array_map(fn (array $e): int => count($e['added']), $result));
        $this->info(($dryRun ? 'Dry run: ' : '')."{$total} permission(s) ".($dryRun ? 'would be added.' : 'added.'));

        return self::SUCCESS;
    }
}
