<?php

declare(strict_types=1);

namespace Tests\Feature\Database;

use App\Services\Database\SchemaBaselineVerifier;
use Database\Seeders\CanonicalReferenceSeeder;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Tests\TestCase;

/**
 * Verifies all 13 baseline adoption, drift rejection, recovery, concurrency,
 * and post-adoption incremental migration scenarios (§17–§21).
 */
class DatabaseBaselineAdoptionTest extends TestCase
{
    use RefreshDatabase;

    private function prepareSupportedPreBaselineDatabase(): void
    {
        $this->seed(CanonicalReferenceSeeder::class);

        $manifest = app(SchemaBaselineVerifier::class)->loadManifest();
        Schema::dropIfExists('schema_baseline_adoptions');

        DB::table('migrations')->delete();
        $rows = array_map(
            static fn (string $m): array => ['migration' => $m, 'batch' => 1],
            (array) $manifest['supported_historical_migrations'],
        );
        DB::table('migrations')->insert($rows);
    }

    public function test_01_supported_existing_database_passes_dry_run_and_adopts_cleanly(): void
    {
        $this->prepareSupportedPreBaselineDatabase();

        $this->artisan('malon:database:adopt-baseline', ['--dry-run' => true])
            ->expectsOutputToContain('Baseline adoption outcome: dry_run_passed')
            ->assertSuccessful();

        // Dry run must not mutate migrations or create adoption table
        $this->assertSame(113, DB::table('migrations')->count());
        $this->assertFalse(Schema::hasTable('schema_baseline_adoptions'));

        // Without --backup-verified must reject safely
        $this->artisan('malon:database:adopt-baseline')
            ->expectsOutputToContain('verified database backup is required')
            ->assertFailed();
        $this->assertSame(113, DB::table('migrations')->count());

        // Real adoption with --backup-verified
        $this->artisan('malon:database:adopt-baseline', ['--backup-verified' => true])
            ->expectsOutputToContain('Baseline adoption outcome: adopted')
            ->assertSuccessful();

        $this->assertSame(21, DB::table('migrations')->count());
        $this->assertTrue(Schema::hasTable('schema_baseline_adoptions'));
        $this->assertDatabaseHas('schema_baseline_adoptions', [
            'baseline_version' => '2026.01.01-malon-06c-v1',
            'status' => 'adopted',
            'historical_migration_count' => 113,
            'baseline_migrations_count' => 21,
        ]);

        // Reference data completely preserved
        $this->assertSame(4, DB::table('cities')->count());
        $this->assertSame(3, DB::table('property_categories')->count());
    }

    public function test_02_fresh_empty_database_is_safely_rejected(): void
    {
        config(['database.connections.empty_fresh_sqlite' => [
            'driver' => 'sqlite',
            'database' => ':memory:',
            'prefix' => '',
        ]]);

        $this->artisan('malon:database:adopt-baseline', ['--connection' => 'empty_fresh_sqlite', '--dry-run' => true])
            ->expectsOutputToContain('no [migrations] table')
            ->assertFailed();
    }

    public function test_03_already_adopted_database_is_safe_and_idempotent(): void
    {
        $this->prepareSupportedPreBaselineDatabase();

        $this->artisan('malon:database:adopt-baseline', ['--backup-verified' => true])
            ->expectsOutputToContain('Baseline adoption outcome: adopted')
            ->assertSuccessful();

        // Repeated adoption must return already_adopted with zero duplicate rows
        $this->artisan('malon:database:adopt-baseline', ['--backup-verified' => true])
            ->expectsOutputToContain('Baseline adoption outcome: already_adopted')
            ->assertSuccessful();

        $this->assertSame(21, DB::table('migrations')->count());
        $this->assertSame(1, DB::table('schema_baseline_adoptions')->count());
    }

    public function test_04_missing_table_is_rejected_without_mutating_bookkeeping(): void
    {
        $this->prepareSupportedPreBaselineDatabase();
        Schema::drop('content_faqs');

        $this->artisan('malon:database:adopt-baseline', ['--backup-verified' => true])
            ->expectsOutputToContain('Missing table [content_faqs]')
            ->assertFailed();

        $this->assertSame(113, DB::table('migrations')->count());
        $this->assertFalse(Schema::hasTable('schema_baseline_adoptions'));
    }

    public function test_05_missing_index_is_rejected_without_mutating_bookkeeping(): void
    {
        $this->prepareSupportedPreBaselineDatabase();
        Schema::table('cities', function (Blueprint $table): void {
            $table->dropIndex('cities_is_active_index');
        });

        $this->artisan('malon:database:adopt-baseline', ['--backup-verified' => true])
            ->expectsOutputToContain('Missing index [cities.cities_is_active_index]')
            ->assertFailed();

        $this->assertSame(113, DB::table('migrations')->count());
    }

    public function test_06_incorrect_foreign_key_is_rejected_without_mutating_bookkeeping(): void
    {
        $this->prepareSupportedPreBaselineDatabase();
        Schema::table('passkeys', function (Blueprint $table): void {
            $table->dropForeign(['user_id']);
        });

        $this->artisan('malon:database:adopt-baseline', ['--backup-verified' => true])
            ->expectsOutputToContain('Missing or mismatched foreign key [passkeys.')
            ->assertFailed();

        $this->assertSame(113, DB::table('migrations')->count());
    }

    public function test_07_incorrect_column_type_is_rejected_without_mutating_bookkeeping(): void
    {
        $this->prepareSupportedPreBaselineDatabase();
        Schema::table('cities', function (Blueprint $table): void {
            $table->dropColumn('sort_order');
        });
        Schema::table('cities', function (Blueprint $table): void {
            $table->string('sort_order')->nullable();
        });

        $this->artisan('malon:database:adopt-baseline', ['--backup-verified' => true])
            ->expectsOutputToContain('Column type mismatch [cities.sort_order]')
            ->assertFailed();

        $this->assertSame(113, DB::table('migrations')->count());
    }

    public function test_08_unexpected_historical_migration_is_rejected(): void
    {
        $this->prepareSupportedPreBaselineDatabase();
        DB::table('migrations')->insert([
            'migration' => '2026_12_31_999999_untracked_custom_patch',
            'batch' => 99,
        ]);

        $this->artisan('malon:database:adopt-baseline', ['--backup-verified' => true])
            ->expectsOutputToContain('unexpected migration record(s)')
            ->assertFailed();

        $this->assertSame(114, DB::table('migrations')->count());
    }

    public function test_09_missing_canonical_reference_data_is_rejected(): void
    {
        $this->prepareSupportedPreBaselineDatabase();
        DB::table('cities')->where('slug', 'guntur')->delete();

        $this->artisan('malon:database:adopt-baseline', ['--backup-verified' => true])
            ->expectsOutputToContain('Missing canonical cities reference data: guntur')
            ->assertFailed();

        $this->assertSame(113, DB::table('migrations')->count());
    }

    public function test_10_interrupted_adoption_is_detected_and_recovers_cleanly(): void
    {
        $this->prepareSupportedPreBaselineDatabase();

        // Simulate interrupted previous adoption
        $adoptMigration = require database_path('migrations/2026_01_01_000021_create_schema_baseline_adoptions_table.php');
        $adoptMigration->up();
        DB::table('schema_baseline_adoptions')->insert([
            'baseline_version' => '2026.01.01-malon-06c-v1',
            'connection_name' => config('database.default'),
            'database_name' => (string) DB::connection()->getDatabaseName(),
            'schema_fingerprint_sha256' => str_repeat('0', 64),
            'status' => 'in_progress',
            'adopted_mode' => 'existing_adoption',
            'historical_migration_count' => 113,
            'baseline_migrations_count' => 21,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        // Normal adoption refuses without --recover-interrupted
        $this->artisan('malon:database:adopt-baseline', ['--backup-verified' => true])
            ->expectsOutputToContain('interrupted baseline adoption exists')
            ->assertFailed();

        // With --recover-interrupted recovers and completes cleanly
        $this->artisan('malon:database:adopt-baseline', ['--backup-verified' => true, '--recover-interrupted' => true])
            ->expectsOutputToContain('Baseline adoption outcome: recovered_and_adopted')
            ->assertSuccessful();

        $this->assertSame(21, DB::table('migrations')->count());
        $this->assertDatabaseHas('schema_baseline_adoptions', [
            'baseline_version' => '2026.01.01-malon-06c-v1',
            'status' => 'adopted',
        ]);
    }

    public function test_11_concurrent_adoption_attempt_is_rejected_by_atomic_lock(): void
    {
        $this->prepareSupportedPreBaselineDatabase();

        $conn = (string) config('database.default');
        $dbName = (string) DB::connection($conn)->getDatabaseName();
        $lock = Cache::lock("malon:database:adopt-baseline:{$conn}:{$dbName}", 120);
        $this->assertTrue($lock->get());

        try {
            $this->artisan('malon:database:adopt-baseline', ['--backup-verified' => true])
                ->expectsOutputToContain('Another baseline adoption process is currently running')
                ->assertFailed();

            $this->assertSame(113, DB::table('migrations')->count());
        } finally {
            $lock->release();
        }
    }

    public function test_12_incorrect_or_disallowed_database_connection_is_rejected(): void
    {
        $this->artisan('malon:database:adopt-baseline', ['--connection' => 'nonexistent_conn', '--dry-run' => true])
            ->expectsOutputToContain('not configured')
            ->assertFailed();

        config(['database.connections.forbidden_stays' => [
            'driver' => 'sqlite',
            'database' => 'malon_stays',
        ]]);

        $this->artisan('malon:database:adopt-baseline', ['--connection' => 'forbidden_stays', '--dry-run' => true])
            ->expectsOutputToContain('protected empty database [malon_stays]')
            ->assertFailed();
    }

    public function test_13_production_execution_requires_force_and_backup_verified(): void
    {
        $this->prepareSupportedPreBaselineDatabase();

        $originalEnv = $this->app['env'];
        $this->app['env'] = 'production';

        try {
            $this->artisan('malon:database:adopt-baseline', ['--backup-verified' => true])
                ->expectsOutputToContain('without --force')
                ->assertFailed();

            $this->assertSame(113, DB::table('migrations')->count());
        } finally {
            $this->app['env'] = $originalEnv;
        }
    }

    public function test_14_unadopted_populated_database_blocks_ordinary_baseline_migration_execution(): void
    {
        $this->prepareSupportedPreBaselineDatabase();

        $firstBaseline = require database_path('migrations/2026_01_01_000001_create_framework_infrastructure_tables.php');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Detected an existing unadopted MalonStays database schema');

        $firstBaseline->up();
    }

    public function test_15_future_incremental_migration_applies_cleanly_after_baseline_adoption(): void
    {
        $this->prepareSupportedPreBaselineDatabase();

        $this->artisan('malon:database:adopt-baseline', ['--backup-verified' => true])
            ->assertSuccessful();

        $tempDir = storage_path('framework/testing/future_incremental_mig_'.bin2hex(random_bytes(4)));
        mkdir($tempDir, 0777, true);
        $futureFile = $tempDir.DIRECTORY_SEPARATOR.'2026_12_31_000001_add_sample_future_column_to_cities_table.php';

        file_put_contents($futureFile, <<<'PHP'
<?php
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('cities', function (Blueprint $table): void {
            $table->string('future_test_tag', 32)->nullable();
        });
    }
    public function down(): void
    {
        Schema::table('cities', function (Blueprint $table): void {
            $table->dropColumn('future_test_tag');
        });
    }
};
PHP);

        try {
            $this->artisan('migrate', [
                '--realpath' => true,
                '--path' => $tempDir,
                '--force' => true,
            ])->assertSuccessful();

            $this->assertTrue(Schema::hasColumn('cities', 'future_test_tag'));
            $this->assertSame(22, DB::table('migrations')->count());
        } finally {
            @unlink($futureFile);
            @rmdir($tempDir);
        }
    }
}
