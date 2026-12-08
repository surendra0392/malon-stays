<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\Database\DatabaseBaselineAdopter;
use Illuminate\Console\Command;

class AdoptDatabaseBaselineCommand extends Command
{
    /**
     * @var string
     */
    protected $signature = 'malon:database:adopt-baseline
        {--connection= : Database connection to validate and adopt (defaults to database.default)}
        {--dry-run : Run complete schema, reference data, and financial preflight without modifying bookkeeping}
        {--backup-verified : Confirm a verified backup exists before updating migration bookkeeping}
        {--recover-interrupted : Recover a previously interrupted baseline adoption after re-verifying equivalence}
        {--force : Required to run non-dry-run adoption in production environment}
        {--json : Output machine-readable JSON result}';

    /**
     * @var string
     */
    protected $description = 'Verify full schema equivalence and safely adopt the consolidated MalonStays database migration baseline on an existing database.';

    public function handle(DatabaseBaselineAdopter $adopter): int
    {
        $connection = (string) ($this->option('connection') ?: config('database.default'));
        $dryRun = (bool) $this->option('dry-run');
        $backupVerified = (bool) $this->option('backup-verified');
        $recoverInterrupted = (bool) $this->option('recover-interrupted');
        $force = (bool) $this->option('force');
        $asJson = (bool) $this->option('json');

        $result = $adopter->adopt(
            connectionName: $connection,
            dryRun: $dryRun,
            backupVerified: $backupVerified,
            recoverInterrupted: $recoverInterrupted,
            force: $force,
        );

        if ($asJson) {
            $this->line(json_encode($result, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));
        } else {
            $outcome = (string) ($result['outcome'] ?? 'rejected');
            $this->info("Baseline adoption outcome: {$outcome}");

            if (isset($result['preflight'])) {
                $pf = $result['preflight'];
                $this->line(sprintf(
                    'Connection: %s (%s / %s) | Baseline: %s | Fingerprint: %s',
                    $pf['connection_name'],
                    $pf['driver'],
                    $pf['database_name'],
                    $pf['baseline_version'],
                    substr((string) $pf['schema_fingerprint_sha256'], 0, 16),
                ));
            }

            foreach ((array) ($result['errors'] ?? []) as $error) {
                $this->error(" - {$error}");
            }
        }

        return in_array($result['outcome'] ?? 'rejected', ['dry_run_passed', 'already_adopted', 'adopted', 'recovered_and_adopted'], true)
            ? self::SUCCESS
            : self::FAILURE;
    }
}
