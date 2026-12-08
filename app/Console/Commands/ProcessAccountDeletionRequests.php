<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\Accounts\AccountDeletionService;
use Illuminate\Console\Command;
use Illuminate\Contracts\Console\Isolatable;

class ProcessAccountDeletionRequests extends Command implements Isolatable
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'malon:process-account-deletion-requests';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Re-evaluate pending account deletion obligations and expire stale verification requests.';

    /**
     * Get the isolation lock expiration in seconds.
     */
    public function isolationLockExpiresAt(): int
    {
        return 300;
    }

    /**
     * Execute the console command.
     */
    public function handle(AccountDeletionService $accountDeletionService): int
    {
        $processed = $accountDeletionService->processPendingObligations();
        $expired = $accountDeletionService->expireStaleVerificationRequests();

        $this->info("Processed {$processed} pending obligation request(s) and expired {$expired} verification request(s).");

        return Command::SUCCESS;
    }
}
