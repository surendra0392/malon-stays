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
        Schema::create('reservation_refunds', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('reservation_payment_id');
            $table->unsignedBigInteger('reservation_id');
            $table->unsignedBigInteger('customer_protection_case_id')->nullable();
            $table->unsignedBigInteger('initiated_by_admin_id')->nullable();
            $table->string('gateway', 32)->nullable();
            $table->string('gateway_refund_id', 100)->nullable();
            $table->string('provider_refund_reference', 100)->nullable();
            $table->string('refund_arn', 64)->nullable();
            $table->string('idempotency_key', 64);
            $table->unsignedBigInteger('amount_minor');
            $table->string('currency', 8)->default('INR');
            $table->string('status', 32);
            $table->text('reason');
            $table->string('refund_source', 32)->default('admin_initiated');
            $table->string('provider_refund_type', 64)->nullable();
            $table->timestamp('gateway_processed_at')->nullable();
            $table->text('failure_reason')->nullable();
            $table->json('metadata')->nullable();
            $table->timestamp('created_at')->nullable();
            $table->timestamp('updated_at')->nullable();

            $table->unique('gateway_refund_id', 'res_ref_gateway_refund_unique');
            $table->unique('idempotency_key', 'res_ref_idempotency_unique');
            $table->index(['reservation_payment_id', 'status'], 'res_ref_payment_status_idx');
            $table->index(['reservation_id', 'status'], 'res_ref_reservation_status_idx');
            $table->index('status', 'res_ref_status_idx');
            $table->index('customer_protection_case_id', 'reservation_refunds_customer_protection_case_id_index');
            $table->index('gateway', 'rr_gateway_idx');
            $table->index('provider_refund_reference', 'rr_provider_refund_ref_idx');

            $table->foreign('initiated_by_admin_id', 'res_ref_admin_fk')->references('id')->on('admins')->restrictOnDelete();
            $table->foreign('reservation_payment_id', 'res_ref_payment_fk')->references('id')->on('reservation_payments')->restrictOnDelete();
            $table->foreign('reservation_id', 'res_ref_reservation_fk')->references('id')->on('reservations')->restrictOnDelete();
            $table->foreign('customer_protection_case_id', 'res_refunds_case_id_fk')->references('id')->on('customer_protection_cases')->nullOnDelete();
        });

        Schema::create('reservation_relocations', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('customer_protection_case_id')->nullable();
            $table->unsignedBigInteger('source_reservation_id');
            $table->unsignedBigInteger('destination_property_id');
            $table->unsignedBigInteger('destination_room_type_id');
            $table->unsignedBigInteger('destination_owner_id');
            $table->unsignedBigInteger('replacement_reservation_id')->nullable();
            $table->string('status', 32)->default('draft');
            $table->string('fault_attribution', 32)->nullable();
            $table->unsignedInteger('offered_quantity');
            $table->date('offered_check_in_date');
            $table->date('offered_checkout_date');
            $table->unsignedBigInteger('original_amount_minor');
            $table->unsignedBigInteger('alternative_amount_minor');
            $table->bigInteger('price_difference_minor')->default(0);
            $table->unsignedBigInteger('difference_refund_id')->nullable();
            $table->timestamp('destination_owner_accepted_at')->nullable();
            $table->timestamp('customer_decision_at')->nullable();
            $table->string('customer_decision', 32)->nullable();
            $table->timestamp('offer_expires_at');
            $table->unsignedBigInteger('created_by_admin_id');
            $table->text('admin_notes')->nullable();
            $table->timestamp('created_at')->nullable();
            $table->timestamp('updated_at')->nullable();

            $table->index(['source_reservation_id', 'status'], 'reloc_source_status_idx');
            $table->index('customer_protection_case_id', 'res_reloc_case_id_idx');
            $table->index(['destination_owner_id', 'status'], 'res_reloc_dst_owner_status_idx');
            $table->index(['destination_property_id', 'status'], 'res_reloc_dst_prop_status_idx');
            $table->index(['source_reservation_id', 'status'], 'res_reloc_src_status_idx');

            $table->foreign('created_by_admin_id', 'res_reloc_admin_id_fk')->references('id')->on('admins')->restrictOnDelete();
            $table->foreign('customer_protection_case_id', 'res_reloc_case_id_fk')->references('id')->on('customer_protection_cases')->nullOnDelete();
            $table->foreign('difference_refund_id', 'res_reloc_diff_rfnd_id_fk')->references('id')->on('reservation_refunds')->nullOnDelete();
            $table->foreign('destination_owner_id', 'res_reloc_dst_owner_id_fk')->references('id')->on('owners')->restrictOnDelete();
            $table->foreign('destination_property_id', 'res_reloc_dst_prop_id_fk')->references('id')->on('properties')->restrictOnDelete();
            $table->foreign('destination_room_type_id', 'res_reloc_dst_rt_id_fk')->references('id')->on('property_room_types')->restrictOnDelete();
            $table->foreign('replacement_reservation_id', 'res_reloc_rep_res_id_fk')->references('id')->on('reservations')->nullOnDelete();
            $table->foreign('source_reservation_id', 'res_reloc_src_res_id_fk')->references('id')->on('reservations')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        DatabaseRollbackGuard::assertSafeToRollbackFinancial('refunds_and_relocations', ['reservation_refunds', 'reservation_relocations']);

        Schema::dropIfExists('reservation_relocations');
        Schema::dropIfExists('reservation_refunds');
    }
};
