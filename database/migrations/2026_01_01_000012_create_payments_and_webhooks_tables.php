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
        Schema::create('reservation_payments', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('reservation_id');
            $table->unsignedBigInteger('user_id');
            $table->string('payment_purpose', 32)->default('initial_booking');
            $table->unsignedBigInteger('reservation_extension_id')->nullable();
            $table->string('gateway', 32)->default('razorpay');
            $table->string('gateway_mode', 16)->nullable();
            $table->string('gateway_order_id', 100);
            $table->string('provider_order_reference', 100)->nullable();
            $table->string('payment_session_id')->nullable();
            $table->string('gateway_payment_id', 100)->nullable();
            $table->string('idempotency_key', 64);
            $table->unsignedBigInteger('amount_minor');
            $table->string('currency', 8)->default('INR');
            $table->string('status', 32);
            $table->string('failure_code', 64)->nullable();
            $table->text('failure_description')->nullable();
            $table->timestamp('gateway_order_created_at')->nullable();
            $table->timestamp('captured_at')->nullable();
            $table->json('metadata')->nullable();
            $table->timestamp('created_at')->nullable();
            $table->timestamp('updated_at')->nullable();

            $table->index('captured_at', 'res_pay_captured_at_idx');
            $table->unique('idempotency_key', 'res_pay_idempotency_unique');
            $table->unique('gateway_order_id', 'res_pay_order_id_unique');
            $table->unique('gateway_payment_id', 'res_pay_payment_id_unique');
            $table->index(['reservation_id', 'status'], 'res_pay_reservation_status_idx');
            $table->index('status', 'res_pay_status_idx');
            $table->index(['user_id', 'status'], 'res_pay_user_status_idx');
            $table->index(['reservation_extension_id', 'status'], 'rp_ext_status_idx');
            $table->index('provider_order_reference', 'rp_provider_order_ref_idx');
            $table->index(['reservation_id', 'payment_purpose', 'status'], 'rp_res_purpose_status_idx');

            $table->foreign('reservation_id', 'res_pay_reservation_fk')->references('id')->on('reservations')->restrictOnDelete();
            $table->foreign('user_id', 'res_pay_user_fk')->references('id')->on('users')->restrictOnDelete();
            $table->foreign('reservation_extension_id', 'reservation_payments_reservation_extension_id_foreign')->references('id')->on('reservation_extensions')->restrictOnDelete();
        });

        Schema::create('payment_webhook_events', function (Blueprint $table): void {
            $table->id();
            $table->string('gateway', 32)->default('razorpay');
            $table->string('event_id', 120);
            $table->string('event_type', 100);
            $table->string('gateway_order_id', 100)->nullable();
            $table->string('gateway_payment_id', 100)->nullable();
            $table->string('gateway_refund_id', 100)->nullable();
            $table->json('payload');
            $table->string('payload_hash', 64)->nullable();
            $table->string('header_idempotency_key', 128)->nullable();
            $table->string('status', 32)->default('received');
            $table->timestamp('processed_at')->nullable();
            $table->text('error_message')->nullable();
            $table->timestamp('created_at')->nullable();
            $table->timestamp('updated_at')->nullable();

            $table->unique('event_id', 'pwe_event_id_unique');
            $table->index('event_type', 'pwe_event_type_idx');
            $table->index(['gateway', 'event_type'], 'pwe_gateway_event_idx');
            $table->index('gateway_order_id', 'pwe_order_id_idx');
            $table->index('payload_hash', 'pwe_payload_hash_idx');
            $table->index('gateway_payment_id', 'pwe_payment_id_idx');
            $table->index('gateway_refund_id', 'pwe_refund_id_idx');
            $table->index('status', 'pwe_status_idx');
        });
    }

    public function down(): void
    {
        DatabaseRollbackGuard::assertSafeToRollbackFinancial('payments_and_webhooks', ['reservation_payments', 'payment_webhook_events']);

        Schema::dropIfExists('payment_webhook_events');
        Schema::dropIfExists('reservation_payments');
    }
};
