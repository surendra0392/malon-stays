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
        Schema::create('partner_settlements', function (Blueprint $table): void {
            $table->id();
            $table->string('settlement_reference', 64);
            $table->unsignedBigInteger('owner_id');
            $table->unsignedBigInteger('owner_financial_profile_id');
            $table->string('gateway', 32)->nullable();
            $table->date('period_start');
            $table->date('period_end');
            $table->string('currency', 3)->default('INR');
            $table->unsignedBigInteger('gross_booking_value_minor')->default(0);
            $table->unsignedBigInteger('commission_amount_minor')->default(0);
            $table->unsignedBigInteger('commission_tax_amount_minor')->default(0);
            $table->unsignedBigInteger('statutory_deductions_minor')->default(0);
            $table->unsignedBigInteger('refund_adjustments_minor')->default(0);
            $table->unsignedBigInteger('relocation_adjustments_minor')->default(0);
            $table->unsignedBigInteger('other_adjustments_minor')->default(0);
            $table->unsignedBigInteger('net_settlement_amount_minor')->default(0);
            $table->string('status', 32)->default('draft');
            $table->unsignedBigInteger('approved_by_admin_id')->nullable();
            $table->timestamp('approved_at')->nullable();
            $table->timestamp('transfer_initiated_at')->nullable();
            $table->timestamp('settled_at')->nullable();
            $table->string('provider_transfer_id', 64)->nullable();
            $table->string('provider_utr', 64)->nullable();
            $table->string('provider_status', 32)->nullable();
            $table->text('failure_reason')->nullable();
            $table->text('admin_notes')->nullable();
            $table->timestamp('reconciled_at')->nullable();
            $table->timestamp('created_at')->nullable();
            $table->timestamp('updated_at')->nullable();

            $table->unique('settlement_reference', 'partner_settlements_settlement_reference_unique');
            $table->index('gateway', 'ps_gateway_idx');
            $table->index(['owner_id', 'status'], 'ps_owner_status_idx');
            $table->index(['status', 'created_at'], 'ps_status_created_idx');

            $table->foreign('approved_by_admin_id', 'partner_settlements_approved_by_admin_id_foreign')->references('id')->on('admins')->nullOnDelete();
            $table->foreign('owner_financial_profile_id', 'partner_settlements_owner_financial_profile_id_foreign')->references('id')->on('owner_financial_profiles')->cascadeOnDelete();
            $table->foreign('owner_id', 'partner_settlements_owner_id_foreign')->references('id')->on('owners')->cascadeOnDelete();
        });

        Schema::create('partner_settlement_items', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('partner_settlement_id');
            $table->unsignedBigInteger('reservation_id');
            $table->unsignedBigInteger('reservation_payment_id')->nullable();
            $table->unsignedBigInteger('reservation_extension_id')->nullable();
            $table->string('item_type', 32)->default('booking_payable');
            $table->string('settlement_scope_key', 64)->default('base');
            $table->bigInteger('gross_amount_minor')->default(0);
            $table->bigInteger('commission_amount_minor')->default(0);
            $table->bigInteger('commission_tax_amount_minor')->default(0);
            $table->bigInteger('tax_deduction_minor')->default(0);
            $table->unsignedBigInteger('refund_deduction_minor')->default(0);
            $table->bigInteger('net_payable_minor')->default(0);
            $table->text('notes')->nullable();
            $table->timestamp('created_at')->nullable();
            $table->timestamp('updated_at')->nullable();
            $table->unsignedBigInteger('platform_relocation_subsidy_id')->nullable();

            $table->index(['reservation_id', 'item_type'], 'partner_settlement_items_reservation_id_item_type_index');
            $table->unique(['partner_settlement_id', 'reservation_id', 'item_type', 'settlement_scope_key'], 'settlement_item_scope_unique');

            $table->foreign('partner_settlement_id', 'partner_settlement_items_partner_settlement_id_foreign')->references('id')->on('partner_settlements')->cascadeOnDelete();
            $table->foreign('reservation_extension_id', 'partner_settlement_items_reservation_extension_id_foreign')->references('id')->on('reservation_extensions')->restrictOnDelete();
            $table->foreign('reservation_id', 'partner_settlement_items_reservation_id_foreign')->references('id')->on('reservations')->cascadeOnDelete();
            $table->foreign('reservation_payment_id', 'partner_settlement_items_reservation_payment_id_foreign')->references('id')->on('reservation_payments')->nullOnDelete();
            $table->foreign('platform_relocation_subsidy_id', 'psi_relocation_subsidy_fk')->references('id')->on('platform_relocation_subsidies')->restrictOnDelete();
        });

        Schema::create('provider_transfers', function (Blueprint $table): void {
            $table->id();
            $table->string('transfer_reference', 64);
            $table->unsignedBigInteger('partner_settlement_id')->nullable();
            $table->unsignedBigInteger('reservation_payment_id')->nullable();
            $table->string('gateway', 32)->default('razorpay');
            $table->string('gateway_transfer_id', 64)->nullable();
            $table->string('provider_settlement_id', 64)->nullable();
            $table->string('utr', 64)->nullable();
            $table->string('destination_account_id', 64);
            $table->unsignedBigInteger('amount_minor');
            $table->unsignedBigInteger('provider_fee_minor')->nullable();
            $table->unsignedBigInteger('provider_tax_minor')->nullable();
            $table->string('currency', 3)->default('INR');
            $table->string('idempotency_key', 128);
            $table->string('status', 32)->default('pending');
            $table->timestamp('processed_at')->nullable();
            $table->string('error_code', 64)->nullable();
            $table->text('error_description')->nullable();
            $table->json('raw_response')->nullable();
            $table->timestamp('created_at')->nullable();
            $table->timestamp('updated_at')->nullable();
            $table->string('gateway_mode', 16)->nullable();
            $table->string('gateway_payment_id', 100)->nullable();
            $table->unsignedBigInteger('platform_relocation_subsidy_id')->nullable();
            $table->string('gateway_source_account_id', 64)->nullable();

            $table->unique('gateway_transfer_id', 'provider_transfers_gateway_transfer_id_unique');
            $table->unique('idempotency_key', 'provider_transfers_idempotency_key_unique');
            $table->unique('transfer_reference', 'provider_transfers_transfer_reference_unique');
            $table->index(['destination_account_id', 'status'], 'pt_dest_status_idx');
            $table->index('provider_settlement_id', 'pt_provider_settlement_id_idx');
            $table->index(['partner_settlement_id', 'status'], 'pt_settlement_status_idx');
            $table->index('utr', 'pt_utr_idx');

            $table->foreign('partner_settlement_id', 'provider_transfers_partner_settlement_id_foreign')->references('id')->on('partner_settlements')->nullOnDelete();
            $table->foreign('reservation_payment_id', 'provider_transfers_reservation_payment_id_foreign')->references('id')->on('reservation_payments')->cascadeOnDelete();
            $table->foreign('platform_relocation_subsidy_id', 'pt_relocation_subsidy_fk')->references('id')->on('platform_relocation_subsidies')->restrictOnDelete();
        });

        Schema::create('provider_transfer_reversals', function (Blueprint $table): void {
            $table->id();
            $table->string('reversal_reference', 64);
            $table->unsignedBigInteger('provider_transfer_id');
            $table->unsignedBigInteger('reservation_refund_id')->nullable();
            $table->string('gateway_reversal_id', 64)->nullable();
            $table->unsignedBigInteger('amount_minor');
            $table->string('currency', 3)->default('INR');
            $table->string('status', 32)->default('pending');
            $table->text('reason')->nullable();
            $table->timestamp('processed_at')->nullable();
            $table->timestamp('created_at')->nullable();
            $table->timestamp('updated_at')->nullable();

            $table->unique('gateway_reversal_id', 'provider_transfer_reversals_gateway_reversal_id_unique');
            $table->unique('reversal_reference', 'provider_transfer_reversals_reversal_reference_unique');
            $table->index(['provider_transfer_id', 'status'], 'ptr_transfer_status_idx');

            $table->foreign('provider_transfer_id', 'provider_transfer_reversals_provider_transfer_id_foreign')->references('id')->on('provider_transfers')->cascadeOnDelete();
            $table->foreign('reservation_refund_id', 'provider_transfer_reversals_reservation_refund_id_foreign')->references('id')->on('reservation_refunds')->nullOnDelete();
        });

        Schema::create('financial_ledger_entries', function (Blueprint $table): void {
            $table->id();
            $table->string('entry_reference', 64);
            $table->string('journal_reference', 64);
            $table->string('idempotency_key', 128)->nullable();
            $table->unsignedSmallInteger('line_number')->nullable();
            $table->string('entry_category', 64);
            $table->unsignedBigInteger('debit_minor')->default(0);
            $table->unsignedBigInteger('credit_minor')->default(0);
            $table->string('currency', 3)->default('INR');
            $table->string('entity_type', 128);
            $table->unsignedBigInteger('entity_id');
            $table->unsignedBigInteger('owner_id')->nullable();
            $table->text('notes')->nullable();
            $table->timestamp('posted_at');
            $table->timestamp('effective_at')->nullable();
            $table->boolean('is_corrective')->default(false);
            $table->timestamp('created_at')->nullable();
            $table->timestamp('updated_at')->nullable();

            $table->unique('entry_reference', 'financial_ledger_entries_entry_reference_unique');
            $table->index(['entity_type', 'entity_id', 'entry_category'], 'fle_entity_category_idx');
            $table->index(['entity_type', 'entity_id'], 'fle_entity_idx');
            $table->index('entry_category', 'fle_entry_category_idx');
            $table->unique(['idempotency_key', 'line_number'], 'fle_idempotency_line_unique');
            $table->index('journal_reference', 'fle_journal_ref_idx');
            $table->index(['owner_id', 'posted_at'], 'fle_owner_posted_idx');

            $table->foreign('owner_id', 'financial_ledger_entries_owner_id_foreign')->references('id')->on('owners')->nullOnDelete();
        });
    }

    public function down(): void
    {
        DatabaseRollbackGuard::assertSafeToRollbackFinancial('settlements_and_financial_ledger', ['partner_settlements', 'partner_settlement_items', 'provider_transfers', 'provider_transfer_reversals', 'financial_ledger_entries']);

        Schema::dropIfExists('financial_ledger_entries');
        Schema::dropIfExists('provider_transfer_reversals');
        Schema::dropIfExists('provider_transfers');
        Schema::dropIfExists('partner_settlement_items');
        Schema::dropIfExists('partner_settlements');
    }
};
