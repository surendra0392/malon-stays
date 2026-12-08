<?php

declare(strict_types=1);

namespace App\Services\Database;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;

/**
 * Performs atomic, lock-protected, schema-verified baseline adoption on an existing
 * MalonStays database without modifying any application tables or financial data.
 */
final class DatabaseBaselineAdopter
{
    public function __construct(
        private readonly SchemaBaselineVerifier $verifier,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function adopt(
        string $connectionName,
        bool $dryRun = false,
        bool $backupVerified = false,
        bool $recoverInterrupted = false,
        bool $force = false,
    ): array {
        if (! $dryRun && app()->environment('production') && ! $force) {
            return [
                'outcome' => 'rejected',
                'errors' => ['Refusing baseline adoption in production without --force and --backup-verified.'],
            ];
        }

        if (! $dryRun && ! $backupVerified) {
            return [
                'outcome' => 'rejected',
                'errors' => ['A verified database backup is required before adopting the baseline. Pass --backup-verified after verifying your backup (or use --dry-run).'],
            ];
        }

        $preflight = $this->verifier->preflight($connectionName);

        if ($preflight['status'] === 'rejected') {
            return [
                'outcome' => 'rejected',
                'preflight' => $preflight,
                'errors' => $preflight['errors'],
            ];
        }

        if ($preflight['status'] === 'already_adopted') {
            return [
                'outcome' => 'already_adopted',
                'preflight' => $preflight,
                'errors' => [],
            ];
        }

        if ($preflight['status'] === 'interrupted_adoption' && ! $recoverInterrupted) {
            return [
                'outcome' => 'rejected',
                'preflight' => $preflight,
                'errors' => ['An interrupted baseline adoption exists. Verify database state and rerun with --recover-interrupted.'],
            ];
        }

        if ($dryRun) {
            return [
                'outcome' => 'dry_run_passed',
                'preflight' => $preflight,
                'errors' => [],
            ];
        }

        $lockKey = sprintf('malon:database:adopt-baseline:%s:%s', $connectionName, $preflight['database_name']);
        $lock = Cache::lock($lockKey, 120);

        if (! $lock->get()) {
            return [
                'outcome' => 'rejected',
                'preflight' => $preflight,
                'errors' => ['Another baseline adoption process is currently running for this database.'],
            ];
        }

        $connection = DB::connection($connectionName);
        $mysqlLockAcquired = false;
        $mysqlLockName = substr('malon_adopt_'.md5($lockKey), 0, 60);

        try {
            if ($connection->getDriverName() === 'mysql') {
                $row = $connection->selectOne('SELECT GET_LOCK(?, 0) AS acquired', [$mysqlLockName]);
                if (((int) ($row->acquired ?? 0)) !== 1) {
                    return [
                        'outcome' => 'rejected',
                        'preflight' => $preflight,
                        'errors' => ['Unable to acquire MySQL advisory lock for concurrent baseline adoption protection.'],
                    ];
                }
                $mysqlLockAcquired = true;
            }

            // Re-run preflight inside lock to prevent TOCTOU races
            $lockedPreflight = $this->verifier->preflight($connectionName);
            if ($lockedPreflight['status'] === 'already_adopted') {
                return [
                    'outcome' => 'already_adopted',
                    'preflight' => $lockedPreflight,
                    'errors' => [],
                ];
            }
            if ($lockedPreflight['status'] === 'rejected' || ($lockedPreflight['status'] === 'interrupted_adoption' && ! $recoverInterrupted)) {
                return [
                    'outcome' => 'rejected',
                    'preflight' => $lockedPreflight,
                    'errors' => $lockedPreflight['errors'] !== [] ? $lockedPreflight['errors'] : ['Preflight state changed under lock.'],
                ];
            }

            // Create adoption audit table BEFORE opening DML transaction (MySQL DDL causes implicit commit)
            $this->ensureAdoptionTableExists($connectionName);

            $manifest = $this->verifier->loadManifest();
            $baselineVersion = (string) $manifest['baseline_version'];
            $baselineMigrations = array_map(
                static fn (array $m): string => (string) $m['migration'],
                (array) $manifest['baseline_migrations'],
            );

            $now = now();

            $connection->transaction(function () use ($connection, $lockedPreflight, $baselineVersion, $baselineMigrations, $now): void {
                $existingRows = $connection->table('migrations')->orderBy('id')->get()->map(static fn ($r): array => (array) $r)->all();
                $existingSnapshotJson = json_encode($existingRows, JSON_THROW_ON_ERROR);
                $existingSnapshotSha = hash('sha256', $existingSnapshotJson);

                $existingAudit = $connection->table('schema_baseline_adoptions')
                    ->where('baseline_version', $baselineVersion)
                    ->first();

                if ($existingAudit === null) {
                    $connection->table('schema_baseline_adoptions')->insert([
                        'baseline_version' => $baselineVersion,
                        'connection_name' => $lockedPreflight['connection_name'],
                        'database_name' => $lockedPreflight['database_name'],
                        'schema_fingerprint_sha256' => $lockedPreflight['schema_fingerprint_sha256'],
                        'status' => 'in_progress',
                        'adopted_mode' => 'existing_adoption',
                        'historical_migration_count' => count($existingRows),
                        'historical_migrations_sha256' => $existingSnapshotSha,
                        'historical_migrations_snapshot' => $existingSnapshotJson,
                        'baseline_migrations_count' => count($baselineMigrations),
                        'preflight_summary' => json_encode($lockedPreflight['checks'], JSON_THROW_ON_ERROR),
                        'adopted_at' => $now,
                        'completed_at' => null,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ]);
                } else {
                    // Preserve original historical snapshot if recovering from an interrupted attempt
                    $connection->table('schema_baseline_adoptions')
                        ->where('id', $existingAudit->id)
                        ->update([
                            'status' => 'in_progress',
                            'schema_fingerprint_sha256' => $lockedPreflight['schema_fingerprint_sha256'],
                            'preflight_summary' => json_encode($lockedPreflight['checks'], JSON_THROW_ON_ERROR),
                            'updated_at' => $now,
                        ]);
                }

                // Atomically replace historical migration bookkeeping rows with the verified 21 baseline records
                $connection->table('migrations')->delete();
                $insertRows = array_map(
                    static fn (string $migration): array => [
                        'migration' => $migration,
                        'batch' => 1,
                    ],
                    $baselineMigrations,
                );
                $connection->table('migrations')->insert($insertRows);

                $connection->table('schema_baseline_adoptions')
                    ->where('baseline_version', $baselineVersion)
                    ->update([
                        'status' => 'adopted',
                        'completed_at' => $now,
                        'updated_at' => $now,
                    ]);
            });

            return [
                'outcome' => $lockedPreflight['status'] === 'interrupted_adoption' ? 'recovered_and_adopted' : 'adopted',
                'baseline_version' => $baselineVersion,
                'baseline_migrations_recorded' => count($baselineMigrations),
                'schema_fingerprint_sha256' => $lockedPreflight['schema_fingerprint_sha256'],
                'preflight' => $lockedPreflight,
                'errors' => [],
            ];
        } catch (RuntimeException $exception) {
            throw $exception;
        } finally {
            if ($mysqlLockAcquired) {
                try {
                    $connection->selectOne('SELECT RELEASE_LOCK(?)', [$mysqlLockName]);
                } catch (\Throwable) {
                    // Best-effort advisory lock release
                }
            }
            $lock->release();
        }
    }

    private function ensureAdoptionTableExists(string $connectionName): void
    {
        $schema = Schema::connection($connectionName);

        if ($schema->hasTable('schema_baseline_adoptions')) {
            return;
        }

        $schema->create('schema_baseline_adoptions', function (Blueprint $table): void {
            $table->id();
            $table->string('baseline_version', 64)->unique('sba_baseline_version_unique');
            $table->string('connection_name', 64);
            $table->string('database_name', 128);
            $table->string('schema_fingerprint_sha256', 64);
            $table->string('status', 32)->default('in_progress');
            $table->string('adopted_mode', 32)->default('existing_adoption');
            $table->unsignedInteger('historical_migration_count')->default(0);
            $table->string('historical_migrations_sha256', 64)->nullable();
            $table->longText('historical_migrations_snapshot')->nullable();
            $table->unsignedInteger('baseline_migrations_count')->default(0);
            $table->json('preflight_summary')->nullable();
            $table->timestamp('adopted_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamps();

            $table->index(['connection_name', 'database_name', 'status'], 'sba_conn_db_status_idx');
        });
    }
}
