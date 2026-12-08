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
        Schema::create('reservations', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('user_id');
            $table->unsignedBigInteger('property_id');
            $table->unsignedBigInteger('property_room_type_id');
            $table->string('booking_reference', 64);
            $table->char('submission_token', 36);
            $table->date('check_in_date');
            $table->date('checkout_date');
            $table->date('effective_checkout_date')->nullable();
            $table->string('duration_type', 32);
            $table->unsignedTinyInteger('duration_quantity');
            $table->unsignedSmallInteger('total_stay_days');
            $table->unsignedSmallInteger('confirmed_extension_days')->default(0);
            $table->unsignedSmallInteger('confirmed_extensions_count')->default(0);
            $table->unsignedSmallInteger('quantity');
            $table->unsignedSmallInteger('guest_count');
            $table->string('quantity_basis', 32);
            $table->string('guest_gender', 32);
            $table->string('guest_composition', 32);
            $table->string('contact_name', 100);
            $table->string('contact_email', 150);
            $table->string('contact_phone', 50);
            $table->boolean('early_check_in_requested')->default(false);
            $table->time('requested_arrival_time')->nullable();
            $table->timestamp('early_check_in_approved_at')->nullable();
            $table->string('early_check_in_approved_by_type', 32)->nullable();
            $table->unsignedBigInteger('early_check_in_approved_by_id')->nullable();
            $table->string('snapshot_property_name', 150);
            $table->string('snapshot_property_locality', 100)->nullable();
            $table->string('snapshot_property_city', 100)->nullable();
            $table->string('snapshot_property_state', 100)->nullable();
            $table->string('snapshot_property_country_code', 8)->nullable();
            $table->string('snapshot_category_name', 100)->nullable();
            $table->string('snapshot_room_type_name', 150);
            $table->boolean('snapshot_is_air_conditioned')->default(false);
            $table->string('snapshot_sharing_mode', 32)->nullable();
            $table->unsignedSmallInteger('snapshot_max_capacity')->nullable();
            $table->boolean('snapshot_food_provided')->default(false);
            $table->boolean('snapshot_breakfast_included')->default(false);
            $table->boolean('snapshot_lunch_included')->default(false);
            $table->boolean('snapshot_dinner_included')->default(false);
            $table->string('currency_code', 8)->default('INR');
            $table->string('cancellation_policy_version', 32)->nullable();
            $table->json('cancellation_policy_snapshot')->nullable();
            $table->unsignedBigInteger('unit_rate_minor');
            $table->string('rate_unit', 32);
            $table->unsignedBigInteger('total_amount_minor');
            $table->unsignedBigInteger('extended_total_amount_minor')->default(0);
            $table->unsignedBigInteger('original_amount_minor')->nullable();
            $table->unsignedBigInteger('coupon_code_id')->nullable();
            $table->string('coupon_code')->nullable();
            $table->unsignedBigInteger('coupon_discount_minor')->default(0);
            $table->string('coupon_funding_source')->nullable();
            $table->unsignedBigInteger('coupon_property_share_minor')->default(0);
            $table->unsignedInteger('points_redeemed')->default(0);
            $table->unsignedBigInteger('points_discount_minor')->default(0);
            $table->unsignedInteger('points_awarded_potential')->default(0);
            $table->unsignedInteger('points_awarded_credited')->default(0);
            $table->string('status', 32);
            $table->string('fulfillment_status', 32)->nullable();
            $table->timestamp('submitted_at');
            $table->timestamp('payment_deadline_at')->nullable();
            $table->unsignedBigInteger('commission_agreement_id')->nullable();
            $table->string('commission_agreement_version', 32)->nullable();
            $table->unsignedInteger('commission_rate_bps')->nullable();
            $table->string('commission_base_type', 32)->nullable();
            $table->unsignedBigInteger('commissionable_base_minor')->nullable();
            $table->unsignedBigInteger('commission_amount_minor')->nullable();
            $table->unsignedBigInteger('commission_tax_amount_minor')->nullable();
            $table->unsignedBigInteger('net_partner_payable_minor')->nullable();
            $table->string('commission_currency', 3)->default('INR');
            $table->string('commission_status', 32)->default('unassigned');
            $table->timestamp('confirmed_at')->nullable();
            $table->timestamp('cancelled_at')->nullable();
            $table->timestamp('expired_at')->nullable();
            $table->unsignedBigInteger('cancelled_by_user_id')->nullable();
            $table->unsignedBigInteger('cancelled_by_owner_id')->nullable();
            $table->text('cancellation_reason')->nullable();
            $table->boolean('requires_refund_review')->default(false);
            $table->boolean('is_relocated_replacement')->default(false);
            $table->unsignedBigInteger('original_reservation_id')->nullable();
            $table->timestamp('created_at')->nullable();
            $table->timestamp('updated_at')->nullable();
            $table->timestamp('checked_in_at')->nullable();
            $table->string('checked_in_by_type', 32)->nullable();
            $table->unsignedBigInteger('checked_in_by_id')->nullable();
            $table->text('check_in_notes')->nullable();
            $table->timestamp('checked_out_at')->nullable();
            $table->string('checked_out_by_type', 32)->nullable();
            $table->unsignedBigInteger('checked_out_by_id')->nullable();
            $table->text('checkout_notes')->nullable();
            $table->boolean('early_departure')->default(false);
            $table->string('departure_classification', 32)->nullable();
            $table->text('departure_reason')->nullable();
            $table->timestamp('no_show_reported_at')->nullable();
            $table->string('no_show_reported_by_type', 32)->nullable();
            $table->unsignedBigInteger('no_show_reported_by_id')->nullable();
            $table->text('no_show_reason')->nullable();
            $table->timestamp('no_show_confirmed_at')->nullable();
            $table->unsignedBigInteger('no_show_confirmed_by_admin_id')->nullable();
            $table->text('fulfillment_review_reason')->nullable();
            $table->timestamp('fulfillment_corrected_at')->nullable();
            $table->unsignedBigInteger('fulfillment_corrected_by_admin_id')->nullable();
            $table->json('room_allocation_history')->nullable();

            $table->index('check_in_date', 'res_check_in_date_idx');
            $table->index(['check_in_date', 'checked_in_at'], 'res_checkin_tracking_idx');
            $table->index('checkout_date', 'res_checkout_date_idx');
            $table->index(['checkout_date', 'checked_out_at'], 'res_checkout_tracking_idx');
            $table->index(['commission_status', 'checkout_date'], 'res_commission_status_idx');
            $table->index(['status', 'fulfillment_status', 'check_in_date', 'checkout_date'], 'res_fulfillment_status_dates_idx');
            $table->index('payment_deadline_at', 'res_payment_deadline_idx');
            $table->index(['property_id', 'property_room_type_id'], 'res_property_room_type_idx');
            $table->index(['property_id', 'status', 'check_in_date'], 'res_property_status_date_idx');
            $table->index(['property_room_type_id', 'status', 'check_in_date', 'checkout_date'], 'res_room_type_status_dates_idx');
            $table->index(['status', 'effective_checkout_date'], 'res_status_eff_checkout_idx');
            $table->index('submitted_at', 'res_submitted_at_idx');
            $table->index(['user_id', 'status', 'check_in_date'], 'res_user_status_date_idx');
            $table->unique('booking_reference', 'reservations_booking_reference_unique');
            $table->index('checked_in_at', 'reservations_checked_in_at_index');
            $table->index('checked_out_at', 'reservations_checked_out_at_index');
            $table->index('fulfillment_status', 'reservations_fulfillment_status_index');
            $table->index('is_relocated_replacement', 'reservations_is_relocated_replacement_index');
            $table->index('no_show_reported_at', 'reservations_no_show_reported_at_index');
            $table->index('original_reservation_id', 'reservations_original_reservation_id_index');
            $table->unique('submission_token', 'reservations_submission_token_unique');

            $table->foreign('cancelled_by_owner_id', 'res_cancelled_by_owner_fk')->references('id')->on('owners')->restrictOnDelete();
            $table->foreign('cancelled_by_user_id', 'res_cancelled_by_user_fk')->references('id')->on('users')->restrictOnDelete();
            $table->foreign('property_id', 'res_property_id_fk')->references('id')->on('properties')->restrictOnDelete();
            $table->foreign(['property_id', 'property_room_type_id'], 'res_property_room_type_fk')->references(['property_id', 'id'])->on('property_room_types')->restrictOnDelete();
            $table->foreign('user_id', 'res_user_id_fk')->references('id')->on('users')->restrictOnDelete();
            $table->foreign('commission_agreement_id', 'reservations_commission_agreement_id_foreign')->references('id')->on('partner_commission_agreements')->nullOnDelete();
            $table->foreign('coupon_code_id', 'reservations_coupon_code_id_foreign')->references('id')->on('coupon_codes')->nullOnDelete();
            $table->foreign('fulfillment_corrected_by_admin_id', 'reservations_fulfillment_corrected_by_admin_id_foreign')->references('id')->on('admins')->nullOnDelete();
            $table->foreign('no_show_confirmed_by_admin_id', 'reservations_no_show_confirmed_by_admin_id_foreign')->references('id')->on('admins')->nullOnDelete();
            $table->foreign('original_reservation_id', 'reservations_original_reservation_id_foreign')->references('id')->on('reservations')->nullOnDelete();
        });

        Schema::create('reservation_room_allocations', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('reservation_id');
            $table->unsignedBigInteger('property_room_id');
            $table->unsignedSmallInteger('allocated_quantity');
            $table->timestamp('created_at')->nullable();
            $table->timestamp('updated_at')->nullable();

            $table->index('property_room_id', 'rra_property_room_idx');
            $table->unique(['reservation_id', 'property_room_id'], 'rra_reservation_room_unique');

            $table->foreign('property_room_id', 'rra_property_room_id_fk')->references('id')->on('property_rooms')->restrictOnDelete();
            $table->foreign('reservation_id', 'rra_reservation_id_fk')->references('id')->on('reservations')->restrictOnDelete();
        });

        Schema::create('reservation_fulfillment_events', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('reservation_id');
            $table->string('event_type', 64);
            $table->string('previous_status', 32)->nullable();
            $table->string('new_status', 32)->nullable();
            $table->string('actor_type', 32);
            $table->unsignedBigInteger('actor_id')->nullable();
            $table->text('reason')->nullable();
            $table->json('metadata')->nullable();
            $table->string('idempotency_key', 128)->nullable();
            $table->timestamp('created_at');

            $table->unique(['reservation_id', 'idempotency_key'], 'res_fulfillment_events_idemp_unique');
            $table->index(['reservation_id', 'created_at'], 'res_fulfillment_events_res_created_idx');
            $table->index(['event_type', 'created_at'], 'res_fulfillment_events_type_created_idx');

            $table->foreign('reservation_id', 'reservation_fulfillment_events_reservation_id_foreign')->references('id')->on('reservations')->cascadeOnDelete();
        });

        Schema::create('reservation_extensions', function (Blueprint $table): void {
            $table->id();
            $table->string('extension_reference', 64);
            $table->unsignedBigInteger('reservation_id');
            $table->unsignedBigInteger('user_id');
            $table->unsignedBigInteger('property_id');
            $table->unsignedBigInteger('property_room_type_id');
            $table->unsignedSmallInteger('sequence_number');
            $table->char('submission_token', 36);
            $table->string('status', 32)->default('awaiting_payment');
            $table->date('previous_checkout_date');
            $table->date('new_checkout_date');
            $table->string('duration_type', 32);
            $table->unsignedTinyInteger('duration_quantity')->default(1);
            $table->unsignedSmallInteger('additional_days');
            $table->unsignedSmallInteger('quantity');
            $table->unsignedSmallInteger('guest_count');
            $table->string('quantity_basis', 32);
            $table->string('rate_unit', 32);
            $table->string('currency_code', 8)->default('INR');
            $table->unsignedBigInteger('unit_rate_minor');
            $table->unsignedBigInteger('total_amount_minor');
            $table->boolean('snapshot_food_provided')->default(false);
            $table->boolean('snapshot_breakfast_included')->default(false);
            $table->boolean('snapshot_lunch_included')->default(false);
            $table->boolean('snapshot_dinner_included')->default(false);
            $table->boolean('food_differs_from_original')->default(false);
            $table->string('cancellation_policy_version', 32)->nullable();
            $table->json('cancellation_policy_snapshot')->nullable();
            $table->unsignedBigInteger('commission_agreement_id')->nullable();
            $table->string('commission_agreement_version', 64)->nullable();
            $table->unsignedInteger('commission_rate_bps')->nullable();
            $table->string('commission_base_type', 32)->nullable();
            $table->unsignedBigInteger('commissionable_base_minor')->nullable();
            $table->unsignedBigInteger('commission_amount_minor')->nullable();
            $table->unsignedBigInteger('commission_tax_amount_minor')->nullable();
            $table->unsignedBigInteger('net_partner_payable_minor')->nullable();
            $table->string('commission_currency', 3)->default('INR');
            $table->string('commission_status', 32)->default('unassigned');
            $table->json('allocated_room_snapshot');
            $table->timestamp('payment_deadline_at')->nullable();
            $table->timestamp('confirmed_at')->nullable();
            $table->timestamp('expired_at')->nullable();
            $table->timestamp('cancelled_at')->nullable();
            $table->timestamp('failed_at')->nullable();
            $table->text('failure_reason')->nullable();
            $table->boolean('requires_refund_review')->default(false);
            $table->json('metadata')->nullable();
            $table->timestamp('created_at')->nullable();
            $table->timestamp('updated_at')->nullable();

            $table->index(['property_id', 'status', 'confirmed_at'], 're_prop_status_confirmed_idx');
            $table->unique(['reservation_id', 'sequence_number'], 're_res_seq_unique');
            $table->index(['reservation_id', 'status'], 're_res_status_idx');
            $table->index(['property_room_type_id', 'status', 'previous_checkout_date', 'new_checkout_date'], 're_roomtype_window_idx');
            $table->index(['status', 'payment_deadline_at'], 're_status_deadline_idx');
            $table->unique('extension_reference', 'reservation_extensions_extension_reference_unique');
            $table->unique('submission_token', 'reservation_extensions_submission_token_unique');

            $table->foreign('commission_agreement_id', 'reservation_extensions_commission_agreement_id_foreign')->references('id')->on('partner_commission_agreements')->nullOnDelete();
            $table->foreign('property_id', 'reservation_extensions_property_id_foreign')->references('id')->on('properties')->restrictOnDelete();
            $table->foreign('property_room_type_id', 'reservation_extensions_property_room_type_id_foreign')->references('id')->on('property_room_types')->restrictOnDelete();
            $table->foreign('reservation_id', 'reservation_extensions_reservation_id_foreign')->references('id')->on('reservations')->restrictOnDelete();
            $table->foreign('user_id', 'reservation_extensions_user_id_foreign')->references('id')->on('users')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        DatabaseRollbackGuard::assertSafeToRollbackBaseline('reservations_and_fulfillment', ['reservations', 'reservation_room_allocations', 'reservation_fulfillment_events', 'reservation_extensions']);

        Schema::dropIfExists('reservation_extensions');
        Schema::dropIfExists('reservation_fulfillment_events');
        Schema::dropIfExists('reservation_room_allocations');
        Schema::dropIfExists('reservations');
    }
};
