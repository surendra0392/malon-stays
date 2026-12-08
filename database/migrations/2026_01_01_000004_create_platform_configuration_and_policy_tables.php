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
        Schema::create('platform_settings', function (Blueprint $table): void {
            $table->id();
            $table->string('key', 128);
            $table->json('value')->nullable();
            $table->string('group', 64);
            $table->boolean('is_secret')->default(false);
            $table->boolean('is_public')->default(false);
            $table->string('data_type', 32)->default('string');
            $table->text('description')->nullable();
            $table->unsignedBigInteger('updated_by_admin_id')->nullable();
            $table->timestamp('created_at')->nullable();
            $table->timestamp('updated_at')->nullable();

            $table->index('group', 'platform_settings_group_index');
            $table->unique('key', 'platform_settings_key_unique');

            $table->foreign('updated_by_admin_id', 'platform_settings_updated_by_admin_id_foreign')->references('id')->on('admins')->nullOnDelete();
        });

        Schema::create('platform_setting_audit_logs', function (Blueprint $table): void {
            $table->id();
            $table->string('key', 128);
            $table->string('group', 64);
            $table->json('old_value')->nullable();
            $table->json('new_value')->nullable();
            $table->unsignedBigInteger('admin_id')->nullable();
            $table->string('ip_address', 45)->nullable();
            $table->text('user_agent')->nullable();
            $table->timestamp('created_at')->useCurrent();

            $table->index('group', 'platform_setting_audit_logs_group_index');
            $table->index('key', 'platform_setting_audit_logs_key_index');

            $table->foreign('admin_id', 'platform_setting_audit_logs_admin_id_foreign')->references('id')->on('admins')->nullOnDelete();
        });

        Schema::create('tax_configurations', function (Blueprint $table): void {
            $table->id();
            $table->string('code', 64);
            $table->string('name', 128);
            $table->string('legal_reference');
            $table->string('supplier_type', 64)->default('all');
            $table->unsignedInteger('rate_bps')->default(0);
            $table->string('calculation_base', 64)->default('gross_amount');
            $table->unsignedBigInteger('threshold_minor')->default(0);
            $table->boolean('is_exempt')->default(false);
            $table->date('effective_from');
            $table->date('effective_until')->nullable();
            $table->boolean('is_approved')->default(false);
            $table->unsignedBigInteger('approved_by_admin_id')->nullable();
            $table->string('ca_approval_reference', 128)->nullable();
            $table->text('notes')->nullable();
            $table->timestamp('created_at')->nullable();
            $table->timestamp('updated_at')->nullable();

            $table->index(['code', 'is_approved', 'effective_from'], 'tax_cfg_code_approved_idx');
            $table->unique('code', 'tax_configurations_code_unique');

            $table->foreign('approved_by_admin_id', 'tax_configurations_approved_by_admin_id_foreign')->references('id')->on('admins')->nullOnDelete();
        });

        Schema::create('cancellation_refund_policies', function (Blueprint $table): void {
            $table->id();
            $table->string('version', 32);
            $table->string('name');
            $table->timestamp('effective_from');
            $table->text('summary');
            $table->text('customer_explanation');
            $table->json('cancellation_terms');
            $table->boolean('is_published')->default(true);
            $table->unsignedBigInteger('published_by_admin_id')->nullable();
            $table->timestamp('created_at')->nullable();
            $table->timestamp('updated_at')->nullable();

            $table->index(['is_published', 'effective_from'], 'cancellation_refund_policies_is_published_effective_from_index');
            $table->unique('version', 'cancellation_refund_policies_version_unique');

            $table->foreign('published_by_admin_id', 'cancellation_refund_policies_published_by_admin_id_foreign')->references('id')->on('admins')->nullOnDelete();
        });

        Schema::create('rewards_settings', function (Blueprint $table): void {
            $table->id();
            $table->string('key');
            $table->json('value');
            $table->string('description')->nullable();
            $table->timestamp('created_at')->nullable();
            $table->timestamp('updated_at')->nullable();

            $table->unique('key', 'rewards_settings_key_unique');
        });
    }

    public function down(): void
    {
        DatabaseRollbackGuard::assertSafeToRollbackBaseline('platform_configuration', ['platform_settings', 'platform_setting_audit_logs', 'tax_configurations', 'cancellation_refund_policies', 'rewards_settings']);

        Schema::dropIfExists('rewards_settings');
        Schema::dropIfExists('cancellation_refund_policies');
        Schema::dropIfExists('tax_configurations');
        Schema::dropIfExists('platform_setting_audit_logs');
        Schema::dropIfExists('platform_settings');
    }
};
