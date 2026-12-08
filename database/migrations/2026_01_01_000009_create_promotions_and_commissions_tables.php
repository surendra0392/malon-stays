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
        Schema::create('promotional_campaigns', function (Blueprint $table): void {
            $table->id();
            $table->string('campaign_reference');
            $table->string('name');
            $table->string('slug');
            $table->text('description')->nullable();
            $table->string('type');
            $table->string('status');
            $table->timestamp('starts_at')->nullable();
            $table->timestamp('ends_at')->nullable();
            $table->unsignedBigInteger('budget_minor')->nullable();
            $table->unsignedBigInteger('spent_minor')->default(0);
            $table->unsignedBigInteger('created_by_admin_id')->nullable();
            $table->json('metadata')->nullable();
            $table->timestamp('created_at')->nullable();
            $table->timestamp('updated_at')->nullable();

            $table->unique('campaign_reference', 'promotional_campaigns_campaign_reference_unique');
            $table->unique('slug', 'promotional_campaigns_slug_unique');
            $table->index('status', 'promotional_campaigns_status_index');

            $table->foreign('created_by_admin_id', 'promotional_campaigns_created_by_admin_id_foreign')->references('id')->on('admins')->nullOnDelete();
        });

        Schema::create('coupon_codes', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('campaign_id');
            $table->string('code');
            $table->string('description')->nullable();
            $table->string('offer_type');
            $table->unsignedBigInteger('discount_amount_minor')->default(0);
            $table->decimal('discount_percentage', 5, 2)->default(0.00);
            $table->unsignedBigInteger('max_discount_amount_minor')->nullable();
            $table->unsignedInteger('bonus_points')->default(0);
            $table->string('funding_source')->default('platform');
            $table->decimal('property_funding_percentage', 5, 2)->default(0.00);
            $table->unsignedBigInteger('min_booking_amount_minor')->default(0);
            $table->boolean('is_active')->default(true);
            $table->timestamp('starts_at')->nullable();
            $table->timestamp('expires_at')->nullable();
            $table->unsignedInteger('total_usage_limit')->nullable();
            $table->unsignedInteger('per_user_limit')->default(1);
            $table->unsignedInteger('total_used_count')->default(0);
            $table->json('applies_to_category_ids')->nullable();
            $table->json('applies_to_city_ids')->nullable();
            $table->json('applies_to_property_ids')->nullable();
            $table->boolean('first_booking_only')->default(false);
            $table->unsignedInteger('min_stay_days')->default(1);
            $table->json('metadata')->nullable();
            $table->timestamp('created_at')->nullable();
            $table->timestamp('updated_at')->nullable();

            $table->unique('code', 'coupon_codes_code_unique');
            $table->index('expires_at', 'coupon_codes_expires_at_index');
            $table->index('is_active', 'coupon_codes_is_active_index');

            $table->foreign('campaign_id', 'coupon_codes_campaign_id_foreign')->references('id')->on('promotional_campaigns')->cascadeOnDelete();
        });

        Schema::create('partner_commission_agreements', function (Blueprint $table): void {
            $table->id();
            $table->string('agreement_reference', 64);
            $table->unsignedBigInteger('owner_id');
            $table->unsignedBigInteger('property_id')->nullable();
            $table->unsignedInteger('commission_rate_bps');
            $table->string('commission_base_type', 32)->default('gross_booking_amount');
            $table->string('commission_gst_type', 32)->default('exclusive');
            $table->string('terms_version', 32)->default('1.0');
            $table->string('status', 32)->default('draft');
            $table->date('effective_from');
            $table->date('effective_until')->nullable();
            $table->string('terms_hash', 64)->nullable();
            $table->text('admin_notes')->nullable();
            $table->unsignedBigInteger('created_by_admin_id');
            $table->unsignedBigInteger('approved_by_admin_id')->nullable();
            $table->unsignedBigInteger('accepted_by_owner_id')->nullable();
            $table->timestamp('accepted_at')->nullable();
            $table->timestamp('created_at')->nullable();
            $table->timestamp('updated_at')->nullable();

            $table->unique('agreement_reference', 'partner_commission_agreements_agreement_reference_unique');
            $table->index(['owner_id', 'status'], 'pca_owner_status_idx');
            $table->index(['status', 'effective_from', 'effective_until'], 'pca_status_dates_idx');

            $table->foreign('accepted_by_owner_id', 'partner_commission_agreements_accepted_by_owner_id_foreign')->references('id')->on('owners')->nullOnDelete();
            $table->foreign('approved_by_admin_id', 'partner_commission_agreements_approved_by_admin_id_foreign')->references('id')->on('admins')->nullOnDelete();
            $table->foreign('created_by_admin_id', 'partner_commission_agreements_created_by_admin_id_foreign')->references('id')->on('admins');
            $table->foreign('owner_id', 'partner_commission_agreements_owner_id_foreign')->references('id')->on('owners')->cascadeOnDelete();
            $table->foreign('property_id', 'partner_commission_agreements_property_id_foreign')->references('id')->on('properties')->nullOnDelete();
        });
    }

    public function down(): void
    {
        DatabaseRollbackGuard::assertSafeToRollbackBaseline('promotions_and_commissions', ['promotional_campaigns', 'coupon_codes', 'partner_commission_agreements']);

        Schema::dropIfExists('partner_commission_agreements');
        Schema::dropIfExists('coupon_codes');
        Schema::dropIfExists('promotional_campaigns');
    }
};
