<?php

namespace OfflineAgency\FilamentMongoDB\Commands;

use Illuminate\Console\Command;
use OfflineAgency\FilamentMongoDB\AutoSync\MongoAutoSyncDriver;
use OfflineAgency\FilamentMongoDB\AutoSync\PendingDeletion;
use OfflineAgency\MongoAutoSync\Context\SyncContext;
use Stringable;
use Throwable;

/**
 * Lists the synchronised deletions that did not finish and finishes them (see PendingDeletion).
 */
final class ResumeDeletionsCommand extends Command
{
    protected $signature = 'filament-mongodb:resume-deletions
        {--connection= : The MongoDB connection of the journal (default: the default connection)}
        {--tenant=* : With an Auto Sync context_resolver, the tenants whose databases hold journals (repeatable)}
        {--dry-run : List the pending deletions without finishing them}
        {--forget-not-deleted : Drop the entries of records that are still stored, instead of keeping them as "not deleted" (only when no deletion of them may still be paused)}';

    protected $description = 'Finish the synchronised deletions whose cleanup of children or target copies did not complete';

    public function handle(): int
    {
        if (! MongoAutoSyncDriver::isInstalled()) {
            $this->components->info('Auto Sync is not installed: there are no synchronised deletions.');

            return self::SUCCESS;
        }

        // after dispatch, a background removal that fails is recovered by queue:retry, from the failed jobs
        if (config('laravel-mongo-auto-sync.use_background_sync') && in_array(config('queue.failed.driver'), [null, 'null'], true)) {
            $this->components->warn('Background sync is on and queue.failed.driver is null: a SyncTargetJob that fails after dispatch is not kept and cannot be retried.');
        }

        $connection = $this->option('connection');
        $connection = is_string($connection) && $connection !== '' ? $connection : null;
        /** @var list<string> $tenants */
        $tenants = array_values(array_filter((array) $this->option('tenant'), is_string(...)));
        $resolver = SyncContext::resolver();

        if ($tenants === []) {
            if ($resolver !== null) {
                $this->components->warn('An Auto Sync context_resolver is configured: only the current database is read. Pass --tenant for each tenant.');
            }

            return $this->resumeEntries($connection);
        }

        if ($resolver === null) {
            $this->components->error('--tenant needs an Auto Sync context_resolver.');

            return self::FAILURE;
        }

        $result = self::SUCCESS;
        foreach ($tenants as $tenant) {
            $this->components->info("Tenant {$tenant}");
            $result = max($result, $resolver->run($tenant, fn (): int => $this->resumeEntries($connection)));
        }

        return $result;
    }

    private function resumeEntries(?string $connection): int
    {
        $entries = PendingDeletion::pending($connection);

        if ($entries === []) {
            $this->components->info('No pending deletion.');

            return self::SUCCESS;
        }

        $failed = 0;

        foreach ($entries as $entry) {
            $label = sprintf('%s [%s] (%s, attempts: %d)', self::text($entry['model'] ?? null), self::text($entry['key'] ?? null), self::text($entry['status'] ?? null), is_int($entry['attempts'] ?? null) ? $entry['attempts'] : 0);

            if ($this->option('dry-run')) {
                $this->line($label.(isset($entry['error']) ? ' — '.self::text($entry['error']) : ''));

                continue;
            }

            try {
                $this->components->twoColumnDetail($label, PendingDeletion::resume($entry, forget: (bool) $this->option('forget-not-deleted')));
            } catch (Throwable $exception) {
                $failed++;
                $this->components->twoColumnDetail($label, '<fg=red>failed</>: '.$exception->getMessage());
            }
        }

        return $failed === 0 ? self::SUCCESS : self::FAILURE;
    }

    private static function text(mixed $value): string
    {
        return is_scalar($value) || $value instanceof Stringable ? (string) $value : '';
    }
}
