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
        Schema::create('owner_business_profiles', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('owner_id');
            $table->string('entity_type', 48);
            $table->string('legal_business_name', 180)->nullable();
            $table->string('display_business_name', 180);
            $table->string('primary_contact_name', 150);
            $table->string('primary_contact_designation', 120)->nullable();
            $table->string('business_email')->nullable();
            $table->string('business_address_line_1');
            $table->string('business_address_line_2')->nullable();
            $table->string('locality', 120)->nullable();
            $table->string('postal_code', 20)->nullable();
            $table->string('city', 120);
            $table->string('state', 120);
            $table->string('country_code', 4)->default('IN');
            $table->string('website_url')->nullable();
            $table->text('description')->nullable();
            $table->timestamp('created_at')->nullable();
            $table->timestamp('updated_at')->nullable();

            $table->unique('owner_id', 'owner_business_profiles_owner_id_unique');

            $table->foreign('owner_id', 'owner_business_profiles_owner_id_foreign')->references('id')->on('owners')->cascadeOnDelete();
        });

        Schema::create('owner_operating_cities', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('owner_id');
            $table->unsignedBigInteger('city_id');
            $table->timestamp('created_at')->nullable();
            $table->timestamp('updated_at')->nullable();

            $table->unique(['owner_id', 'city_id'], 'ooc_owner_city_unique');

            $table->foreign('city_id', 'owner_operating_cities_city_id_foreign')->references('id')->on('cities')->cascadeOnDelete();
            $table->foreign('owner_id', 'owner_operating_cities_owner_id_foreign')->references('id')->on('owners')->cascadeOnDelete();
        });

        Schema::create('owner_verification_applications', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('owner_id');
            $table->unsignedBigInteger('active_owner_id')->nullable();
            $table->string('application_number', 32);
            $table->string('status', 32)->default('draft');
            $table->unsignedInteger('revision_number')->default(1);
            $table->string('declaration_version', 32)->nullable();
            $table->timestamp('declaration_accepted_at')->nullable();
            $table->timestamp('submitted_at')->nullable();
            $table->unsignedBigInteger('assigned_admin_id')->nullable();
            $table->unsignedBigInteger('reviewed_by_admin_id')->nullable();
            $table->timestamp('reviewed_at')->nullable();
            $table->text('requested_information')->nullable();
            $table->json('requested_changes')->nullable();
            $table->text('decision_reason')->nullable();
            $table->text('internal_reviewer_notes')->nullable();
            $table->timestamp('created_at')->nullable();
            $table->timestamp('updated_at')->nullable();

            $table->unique('active_owner_id', 'ova_active_owner_unique');
            $table->unique('application_number', 'ova_application_number_unique');
            $table->index(['owner_id', 'status'], 'ova_owner_status_idx');
            $table->index('status', 'owner_verification_applications_status_index');
            $table->index('submitted_at', 'owner_verification_applications_submitted_at_index');

            $table->foreign('assigned_admin_id', 'owner_verification_applications_assigned_admin_id_foreign')->references('id')->on('admins')->nullOnDelete();
            $table->foreign('owner_id', 'owner_verification_applications_owner_id_foreign')->references('id')->on('owners')->cascadeOnDelete();
            $table->foreign('reviewed_by_admin_id', 'owner_verification_applications_reviewed_by_admin_id_foreign')->references('id')->on('admins')->nullOnDelete();
        });

        Schema::create('owner_verification_documents', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('application_id');
            $table->string('document_type', 64);
            $table->string('original_filename');
            $table->string('storage_path');
            $table->string('mime_type', 128);
            $table->unsignedBigInteger('file_size');
            $table->string('checksum', 64);
            $table->string('status', 32)->default('uploaded');
            $table->text('reviewer_note')->nullable();
            $table->unsignedBigInteger('reviewed_by_admin_id')->nullable();
            $table->timestamp('reviewed_at')->nullable();
            $table->timestamp('created_at')->nullable();
            $table->timestamp('updated_at')->nullable();

            $table->index(['application_id', 'document_type', 'status'], 'ovd_app_type_status_idx');
            $table->unique('storage_path', 'ovd_storage_path_unique');
            $table->index('document_type', 'owner_verification_documents_document_type_index');
            $table->index('status', 'owner_verification_documents_status_index');

            $table->foreign('application_id', 'ovd_application_id_fk')->references('id')->on('owner_verification_applications')->cascadeOnDelete();
            $table->foreign('reviewed_by_admin_id', 'ovd_reviewed_by_admin_fk')->references('id')->on('admins')->nullOnDelete();
        });

        Schema::create('owner_verification_events', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('verification_application_id');
            $table->string('event_type', 64);
            $table->string('previous_status', 32)->nullable();
            $table->string('new_status', 32)->nullable();
            $table->string('actor_type', 32);
            $table->unsignedBigInteger('actor_id')->nullable();
            $table->string('actor_name', 150)->nullable();
            $table->text('notes')->nullable();
            $table->json('metadata')->nullable();
            $table->timestamp('created_at');

            $table->index(['verification_application_id', 'created_at'], 'ove_app_created_idx');
            $table->index('event_type', 'owner_verification_events_event_type_index');

            $table->foreign('verification_application_id', 'ove_application_id_fk')->references('id')->on('owner_verification_applications')->cascadeOnDelete();
        });

        Schema::create('owner_financial_profiles', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('owner_id');
            $table->string('legal_business_name')->nullable();
            $table->string('business_constitution', 32)->default('individual');
            $table->string('pan_number', 16)->nullable();
            $table->timestamp('pan_verified_at')->nullable();
            $table->boolean('gst_registered')->default(false);
            $table->string('gstin', 20)->nullable();
            $table->string('supplier_legal_classification', 32)->default('unregistered');
            $table->string('razorpay_account_id', 64)->nullable();
            $table->string('linked_account_status', 32)->default('uncreated');
            $table->string('cashfree_vendor_id', 64)->nullable();
            $table->string('cashfree_vendor_status', 32)->default('uncreated');
            $table->timestamp('cashfree_vendor_synced_at')->nullable();
            $table->unsignedTinyInteger('cashfree_settlement_schedule_option')->nullable();
            $table->json('cashfree_vendor_metadata')->nullable();
            $table->string('bank_beneficiary_name')->nullable();
            $table->string('bank_account_number_masked', 32)->nullable();
            $table->text('bank_account_number_encrypted')->nullable();
            $table->string('bank_ifsc', 16)->nullable();
            $table->string('bank_name')->nullable();
            $table->timestamp('beneficiary_verified_at')->nullable();
            $table->string('onboarding_status', 32)->default('not_started');
            $table->unsignedBigInteger('verified_by_admin_id')->nullable();
            $table->timestamp('verified_at')->nullable();
            $table->text('rejection_reason')->nullable();
            $table->timestamp('created_at')->nullable();
            $table->timestamp('updated_at')->nullable();

            $table->unique('cashfree_vendor_id', 'ofp_cashfree_vendor_id_unique');
            $table->index(['onboarding_status', 'linked_account_status'], 'ofp_status_idx');
            $table->unique('owner_id', 'owner_financial_profiles_owner_id_unique');
            $table->unique('razorpay_account_id', 'owner_financial_profiles_razorpay_account_id_unique');

            $table->foreign('owner_id', 'owner_financial_profiles_owner_id_foreign')->references('id')->on('owners')->cascadeOnDelete();
            $table->foreign('verified_by_admin_id', 'owner_financial_profiles_verified_by_admin_id_foreign')->references('id')->on('admins')->nullOnDelete();
        });
    }

    public function down(): void
    {
        DatabaseRollbackGuard::assertSafeToRollbackFinancial('partner_onboarding_and_financial_profiles', ['owner_business_profiles', 'owner_operating_cities', 'owner_verification_applications', 'owner_verification_documents', 'owner_verification_events', 'owner_financial_profiles']);

        Schema::dropIfExists('owner_financial_profiles');
        Schema::dropIfExists('owner_verification_events');
        Schema::dropIfExists('owner_verification_documents');
        Schema::dropIfExists('owner_verification_applications');
        Schema::dropIfExists('owner_operating_cities');
        Schema::dropIfExists('owner_business_profiles');
    }
};
