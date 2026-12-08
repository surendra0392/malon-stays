<?php

declare(strict_types=1);

use App\Support\DatabaseRollbackGuard;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('schema_baseline_adoptions', function (Blueprint $table): void {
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

    public function down(): void
    {
        DatabaseRollbackGuard::assertSafeToRollbackBaseline('schema_baseline_adoptions', ['schema_baseline_adoptions']);

        Schema::dropIfExists('schema_baseline_adoptions');
    }
};
