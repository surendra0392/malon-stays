<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Actions\Notifications\RecoverInterruptedNotificationDeliveries;
use Illuminate\Console\Command;
use Illuminate\Contracts\Console\Isolatable;

class RecoverNotificationDeliveriesCommand extends Command implements Isolatable
{
    protected $signature = 'malon:recover-notification-deliveries
        {--lease-seconds=300 : Maximum age in seconds before a Sending lease is considered stale}
        {--orphan-seconds=300 : Age in seconds before a Queued/Retrying delivery is considered orphaned}
        {--max-attempts=3 : Maximum delivery attempts before marking failed}';

    protected $description = 'Recover interrupted Sending notification leases and orphaned Queued deliveries safely.';

    /**
     * Get the isolation lock expiration in seconds.
     * Default Laravel isolation lock is 1 hour; we use 5 minutes so a crash
     * does not block recovery for an extended window.
     */
    public function isolationLockExpiresAt(): int
    {
        return 300;
    }

    public function handle(RecoverInterruptedNotificationDeliveries $recover): int
    {
        $leaseSeconds = max(60, (int) $this->option('lease-seconds'));
        $orphanSeconds = max(60, (int) $this->option('orphan-seconds'));
        $maxAttempts = max(1, (int) $this->option('max-attempts'));
        $result = $recover->execute(
            sendingLeaseSeconds: $leaseSeconds,
            orphanedQueueSeconds: $orphanSeconds,
            maxAttempts: $maxAttempts,
        );

        $this->info(sprintf(
            'Recovered notification deliveries: %d requeued, %d failed (max attempts), %d orphaned redispatched.',
            $result['requeued'],
            $result['failed'],
            $result['orphaned_redispatched'],
        ));

        return self::SUCCESS;
    }
}
