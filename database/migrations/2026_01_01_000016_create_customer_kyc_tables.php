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
        Schema::create('customer_identity_verifications', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('user_id');
            $table->string('verification_reference', 40);
            $table->string('provider', 40);
            $table->string('verification_method', 40);
            $table->string('document_type', 40)->nullable();
            $table->string('status', 32);
            $table->string('provider_reference', 120)->nullable();
            $table->text('verified_name_encrypted')->nullable();
            $table->string('masked_identifier', 32)->nullable();
            $table->string('identifier_hash', 64)->nullable();
            $table->string('issuer_name', 120)->nullable();
            $table->string('evidence_reference', 120)->nullable();
            $table->timestamp('verified_at')->nullable();
            $table->timestamp('expires_at')->nullable();
            $table->boolean('reverification_required')->default(false);
            $table->string('reverification_reason')->nullable();
            $table->timestamp('revoked_at')->nullable();
            $table->unsignedBigInteger('revoked_by_admin_id')->nullable();
            $table->text('revocation_reason')->nullable();
            $table->unsignedBigInteger('reviewed_by_admin_id')->nullable();
            $table->timestamp('reviewed_at')->nullable();
            $table->text('manual_review_notes')->nullable();
            $table->string('last_sanitized_error_code', 64)->nullable();
            $table->string('last_sanitized_error_message')->nullable();
            $table->timestamp('created_at')->nullable();
            $table->timestamp('updated_at')->nullable();

            $table->index('document_type', 'customer_identity_verifications_document_type_index');
            $table->index('expires_at', 'customer_identity_verifications_expires_at_index');
            $table->index('identifier_hash', 'customer_identity_verifications_identifier_hash_index');
            $table->index('provider', 'customer_identity_verifications_provider_index');
            $table->index('provider_reference', 'customer_identity_verifications_provider_reference_index');
            $table->index('reverification_required', 'customer_identity_verifications_reverification_required_index');
            $table->index('status', 'customer_identity_verifications_status_index');
            $table->unique('user_id', 'customer_identity_verifications_user_id_unique');
            $table->index('verification_method', 'customer_identity_verifications_verification_method_index');
            $table->unique('verification_reference', 'customer_identity_verifications_verification_reference_unique');
            $table->index('verified_at', 'customer_identity_verifications_verified_at_index');

            $table->foreign('reviewed_by_admin_id', 'customer_identity_verifications_reviewed_by_admin_id_foreign')->references('id')->on('admins')->nullOnDelete();
            $table->foreign('revoked_by_admin_id', 'customer_identity_verifications_revoked_by_admin_id_foreign')->references('id')->on('admins')->nullOnDelete();
            $table->foreign('user_id', 'customer_identity_verifications_user_id_foreign')->references('id')->on('users')->cascadeOnDelete();
        });

        Schema::create('customer_verification_attempts', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('verification_id');
            $table->unsignedBigInteger('user_id');
            $table->string('attempt_reference', 48);
            $table->string('idempotency_key', 100);
            $table->string('callback_state_hash', 64)->nullable();
            $table->string('provider', 40);
            $table->string('verification_method', 40);
            $table->string('document_type', 40);
            $table->string('provider_session_id', 120)->nullable();
            $table->text('hosted_url_encrypted')->nullable();
            $table->string('return_url', 500)->nullable();
            $table->string('status', 32);
            $table->string('sanitized_error_code', 64)->nullable();
            $table->string('sanitized_error_message')->nullable();
            $table->unsignedSmallInteger('retry_count')->default(0);
            $table->timestamp('initiated_at');
            $table->timestamp('completed_at')->nullable();
            $table->timestamp('expires_at');
            $table->timestamp('created_at')->nullable();
            $table->timestamp('updated_at')->nullable();

            $table->unique('attempt_reference', 'customer_verification_attempts_attempt_reference_unique');
            $table->unique('callback_state_hash', 'customer_verification_attempts_callback_state_hash_unique');
            $table->index('expires_at', 'customer_verification_attempts_expires_at_index');
            $table->unique('idempotency_key', 'customer_verification_attempts_idempotency_key_unique');
            $table->index('provider_session_id', 'customer_verification_attempts_provider_session_id_index');
            $table->index('status', 'customer_verification_attempts_status_index');
            $table->index(['user_id', 'status'], 'cva_user_status_idx');

            $table->foreign('user_id', 'customer_verification_attempts_user_id_foreign')->references('id')->on('users')->cascadeOnDelete();
            $table->foreign('verification_id', 'customer_verification_attempts_verification_id_foreign')->references('id')->on('customer_identity_verifications')->cascadeOnDelete();
        });

        Schema::create('customer_kyc_consents', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('user_id');
            $table->unsignedBigInteger('attempt_id')->nullable();
            $table->string('purpose', 120);
            $table->string('consent_version', 24);
            $table->string('privacy_notice_version', 24);
            $table->string('document_type', 40);
            $table->string('verification_method', 40);
            $table->boolean('accepted')->default(true);
            $table->string('ip_address', 45)->nullable();
            $table->text('user_agent')->nullable();
            $table->timestamp('consented_at');
            $table->timestamp('withdrawn_at')->nullable();
            $table->string('withdrawal_reason')->nullable();
            $table->timestamp('created_at')->nullable();
            $table->timestamp('updated_at')->nullable();

            $table->index(['user_id', 'consented_at'], 'ckc_user_consented_idx');

            $table->foreign('attempt_id', 'customer_kyc_consents_attempt_id_foreign')->references('id')->on('customer_verification_attempts')->nullOnDelete();
            $table->foreign('user_id', 'customer_kyc_consents_user_id_foreign')->references('id')->on('users')->cascadeOnDelete();
        });

        Schema::create('customer_kyc_events', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('verification_id');
            $table->unsignedBigInteger('attempt_id')->nullable();
            $table->string('event_type', 64);
            $table->string('previous_status', 32)->nullable();
            $table->string('new_status', 32)->nullable();
            $table->string('actor_type', 32);
            $table->unsignedBigInteger('actor_id')->nullable();
            $table->string('actor_name', 150)->nullable();
            $table->text('reason')->nullable();
            $table->json('metadata')->nullable();
            $table->timestamp('created_at')->useCurrent();

            $table->index(['verification_id', 'created_at'], 'cke_verif_created_idx');
            $table->index('event_type', 'customer_kyc_events_event_type_index');

            $table->foreign('attempt_id', 'customer_kyc_events_attempt_id_foreign')->references('id')->on('customer_verification_attempts')->nullOnDelete();
            $table->foreign('verification_id', 'customer_kyc_events_verification_id_foreign')->references('id')->on('customer_identity_verifications')->cascadeOnDelete();
        });

        Schema::create('customer_kyc_webhook_events', function (Blueprint $table): void {
            $table->id();
            $table->string('provider', 40);
            $table->string('provider_event_id', 120);
            $table->string('event_type', 80);
            $table->string('attempt_reference', 48)->nullable();
            $table->string('provider_session_id', 120)->nullable();
            $table->string('processing_status', 32)->default('received');
            $table->json('sanitized_metadata')->nullable();
            $table->string('sanitized_error')->nullable();
            $table->timestamp('provider_event_at')->nullable();
            $table->timestamp('processed_at')->nullable();
            $table->timestamp('created_at')->nullable();
            $table->timestamp('updated_at')->nullable();

            $table->unique(['provider', 'provider_event_id'], 'ckwe_provider_event_unique');
            $table->index('attempt_reference', 'customer_kyc_webhook_events_attempt_reference_index');
            $table->index('event_type', 'customer_kyc_webhook_events_event_type_index');
            $table->index('processing_status', 'customer_kyc_webhook_events_processing_status_index');
            $table->index('provider_session_id', 'customer_kyc_webhook_events_provider_session_id_index');
        });
    }

    public function down(): void
    {
        DatabaseRollbackGuard::assertSafeToRollbackBaseline('customer_kyc', ['customer_identity_verifications', 'customer_verification_attempts', 'customer_kyc_consents', 'customer_kyc_events', 'customer_kyc_webhook_events']);

        Schema::dropIfExists('customer_kyc_webhook_events');
        Schema::dropIfExists('customer_kyc_events');
        Schema::dropIfExists('customer_kyc_consents');
        Schema::dropIfExists('customer_verification_attempts');
        Schema::dropIfExists('customer_identity_verifications');
    }
};
