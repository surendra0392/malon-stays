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
        Schema::create('coupon_holds', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('coupon_code_id');
            $table->unsignedBigInteger('user_id');
            $table->unsignedBigInteger('reservation_id')->nullable();
            $table->string('hold_reference');
            $table->unsignedBigInteger('discount_amount_minor');
            $table->timestamp('expires_at');
            $table->string('status')->default('active');
            $table->timestamp('created_at')->nullable();
            $table->timestamp('updated_at')->nullable();

            $table->index('expires_at', 'coupon_holds_expires_at_index');
            $table->unique('hold_reference', 'coupon_holds_hold_reference_unique');
            $table->index('status', 'coupon_holds_status_index');

            $table->foreign('coupon_code_id', 'coupon_holds_coupon_code_id_foreign')->references('id')->on('coupon_codes')->cascadeOnDelete();
            $table->foreign('reservation_id', 'coupon_holds_reservation_id_foreign')->references('id')->on('reservations')->nullOnDelete();
            $table->foreign('user_id', 'coupon_holds_user_id_foreign')->references('id')->on('users')->cascadeOnDelete();
        });

        Schema::create('coupon_redemptions', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('coupon_code_id');
            $table->unsignedBigInteger('user_id');
            $table->unsignedBigInteger('reservation_id');
            $table->unsignedBigInteger('discount_amount_minor');
            $table->unsignedBigInteger('platform_funded_amount_minor')->default(0);
            $table->unsignedBigInteger('property_funded_amount_minor')->default(0);
            $table->unsignedInteger('bonus_points_awarded')->default(0);
            $table->timestamp('redeemed_at');
            $table->boolean('is_reverted')->default(false);
            $table->timestamp('reverted_at')->nullable();
            $table->string('reversion_reason')->nullable();
            $table->timestamp('created_at')->nullable();
            $table->timestamp('updated_at')->nullable();

            $table->foreign('coupon_code_id', 'coupon_redemptions_coupon_code_id_foreign')->references('id')->on('coupon_codes')->restrictOnDelete();
            $table->foreign('reservation_id', 'coupon_redemptions_reservation_id_foreign')->references('id')->on('reservations')->cascadeOnDelete();
            $table->foreign('user_id', 'coupon_redemptions_user_id_foreign')->references('id')->on('users')->cascadeOnDelete();
        });

        Schema::create('customer_points_wallets', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('user_id');
            $table->unsignedInteger('available_points')->default(0);
            $table->unsignedInteger('pending_points')->default(0);
            $table->unsignedInteger('reserved_points')->default(0);
            $table->unsignedInteger('redeemed_points')->default(0);
            $table->unsignedInteger('expired_points')->default(0);
            $table->unsignedInteger('total_points_earned')->default(0);
            $table->timestamp('created_at')->nullable();
            $table->timestamp('updated_at')->nullable();

            $table->unique('user_id', 'customer_points_wallets_user_id_unique');

            $table->foreign('user_id', 'customer_points_wallets_user_id_foreign')->references('id')->on('users')->cascadeOnDelete();
        });

        Schema::create('customer_points_ledger', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('user_id');
            $table->string('transaction_type');
            $table->string('status');
            $table->integer('points');
            $table->unsignedBigInteger('inr_equivalent_minor')->default(0);
            $table->unsignedInteger('running_balance_after');
            $table->string('reference_type')->nullable();
            $table->unsignedBigInteger('reference_id')->nullable();
            $table->string('idempotency_key');
            $table->timestamp('expires_at')->nullable();
            $table->unsignedInteger('points_remaining')->default(0);
            $table->json('consumed_from_entry_ids')->nullable();
            $table->unsignedBigInteger('admin_id')->nullable();
            $table->string('notes')->nullable();
            $table->timestamp('created_at')->nullable();
            $table->timestamp('updated_at')->nullable();

            $table->index('expires_at', 'customer_points_ledger_expires_at_index');
            $table->unique('idempotency_key', 'customer_points_ledger_idempotency_key_unique');
            $table->index('status', 'customer_points_ledger_status_index');
            $table->index('transaction_type', 'customer_points_ledger_transaction_type_index');

            $table->foreign('admin_id', 'customer_points_ledger_admin_id_foreign')->references('id')->on('admins')->nullOnDelete();
            $table->foreign('user_id', 'customer_points_ledger_user_id_foreign')->references('id')->on('users')->cascadeOnDelete();
        });

        Schema::create('points_reservation_holds', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('user_id');
            $table->unsignedBigInteger('reservation_id')->nullable();
            $table->string('hold_reference');
            $table->unsignedInteger('points_held');
            $table->unsignedBigInteger('inr_discount_minor');
            $table->timestamp('expires_at');
            $table->string('status')->default('active');
            $table->timestamp('created_at')->nullable();
            $table->timestamp('updated_at')->nullable();

            $table->index('expires_at', 'points_reservation_holds_expires_at_index');
            $table->unique('hold_reference', 'points_reservation_holds_hold_reference_unique');
            $table->index('status', 'points_reservation_holds_status_index');

            $table->foreign('reservation_id', 'points_reservation_holds_reservation_id_foreign')->references('id')->on('reservations')->nullOnDelete();
            $table->foreign('user_id', 'points_reservation_holds_user_id_foreign')->references('id')->on('users')->cascadeOnDelete();
        });

        Schema::create('customer_referral_profiles', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('user_id');
            $table->string('referral_code');
            $table->unsignedInteger('total_referrals_count')->default(0);
            $table->unsignedInteger('successful_referrals_count')->default(0);
            $table->unsignedInteger('total_points_earned')->default(0);
            $table->boolean('is_blocked')->default(false);
            $table->timestamp('created_at')->nullable();
            $table->timestamp('updated_at')->nullable();

            $table->unique('referral_code', 'customer_referral_profiles_referral_code_unique');
            $table->unique('user_id', 'customer_referral_profiles_user_id_unique');

            $table->foreign('user_id', 'customer_referral_profiles_user_id_foreign')->references('id')->on('users')->cascadeOnDelete();
        });

        Schema::create('customer_referrals', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('referrer_user_id');
            $table->unsignedBigInteger('referred_user_id');
            $table->string('referral_code_used');
            $table->string('status')->default('registered');
            $table->unsignedBigInteger('qualifying_reservation_id')->nullable();
            $table->string('attribution_ip')->nullable();
            $table->text('attribution_user_agent')->nullable();
            $table->string('attribution_device_fingerprint')->nullable();
            $table->unsignedInteger('referrer_reward_points')->default(0);
            $table->unsignedInteger('referred_reward_points')->default(0);
            $table->timestamp('reward_points_credited_at')->nullable();
            $table->string('disqualification_reason')->nullable();
            $table->timestamp('created_at')->nullable();
            $table->timestamp('updated_at')->nullable();

            $table->unique('referred_user_id', 'customer_referrals_referred_user_id_unique');
            $table->index('status', 'customer_referrals_status_index');

            $table->foreign('qualifying_reservation_id', 'customer_referrals_qualifying_reservation_id_foreign')->references('id')->on('reservations')->nullOnDelete();
            $table->foreign('referred_user_id', 'customer_referrals_referred_user_id_foreign')->references('id')->on('users')->cascadeOnDelete();
            $table->foreign('referrer_user_id', 'customer_referrals_referrer_user_id_foreign')->references('id')->on('users')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        DatabaseRollbackGuard::assertSafeToRollbackBaseline('coupons_and_loyalty_rewards', ['coupon_holds', 'coupon_redemptions', 'customer_points_wallets', 'customer_points_ledger', 'points_reservation_holds', 'customer_referral_profiles', 'customer_referrals']);

        Schema::dropIfExists('customer_referrals');
        Schema::dropIfExists('customer_referral_profiles');
        Schema::dropIfExists('points_reservation_holds');
        Schema::dropIfExists('customer_points_ledger');
        Schema::dropIfExists('customer_points_wallets');
        Schema::dropIfExists('coupon_redemptions');
        Schema::dropIfExists('coupon_holds');
    }
};
