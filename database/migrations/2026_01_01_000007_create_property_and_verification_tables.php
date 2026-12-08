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
        Schema::create('properties', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('owner_id');
            $table->unsignedBigInteger('property_category_id');
            $table->unsignedBigInteger('city_id');
            $table->string('property_reference', 32);
            $table->string('name', 180);
            $table->string('slug', 220);
            $table->text('description');
            $table->string('contact_person_name', 150);
            $table->string('contact_phone', 32);
            $table->string('contact_email')->nullable();
            $table->string('address_line_1');
            $table->string('address_line_2')->nullable();
            $table->string('locality', 120);
            $table->string('landmark', 160)->nullable();
            $table->string('postal_code', 20);
            $table->string('state', 120);
            $table->string('country_code', 4)->default('IN');
            $table->decimal('latitude', 10, 7)->nullable();
            $table->decimal('longitude', 10, 7)->nullable();
            $table->boolean('food_provided')->default(false);
            $table->boolean('breakfast_included')->default(false);
            $table->boolean('lunch_included')->default(false);
            $table->boolean('dinner_included')->default(false);
            $table->string('status', 32)->default('draft');
            $table->boolean('is_verified')->default(false);
            $table->boolean('booking_eligible')->default(false);
            $table->unsignedBigInteger('approved_by_admin_id')->nullable();
            $table->unsignedBigInteger('latest_approved_application_id')->nullable();
            $table->timestamp('approved_at')->nullable();
            $table->json('approved_snapshot')->nullable();
            $table->text('suspended_reason')->nullable();
            $table->timestamp('created_at')->nullable();
            $table->timestamp('updated_at')->nullable();

            $table->index('booking_eligible', 'prop_booking_eligible_idx');
            $table->index(['city_id', 'property_category_id'], 'prop_city_category_idx');
            $table->index('food_provided', 'prop_food_provided_idx');
            $table->index('is_verified', 'prop_is_verified_idx');
            $table->index(['owner_id', 'status'], 'prop_owner_status_idx');
            $table->unique('property_reference', 'prop_reference_unique');
            $table->unique('slug', 'prop_slug_unique');
            $table->index('status', 'prop_status_idx');

            $table->foreign('approved_by_admin_id', 'prop_approved_by_admin_fk')->references('id')->on('admins')->nullOnDelete();
            $table->foreign('property_category_id', 'prop_category_id_fk')->references('id')->on('property_categories');
            $table->foreign('city_id', 'prop_city_id_fk')->references('id')->on('cities');
            $table->foreign('owner_id', 'prop_owner_id_fk')->references('id')->on('owners')->cascadeOnDelete();
        });

        Schema::create('property_verification_applications', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('property_id');
            $table->unsignedBigInteger('active_property_id')->nullable();
            $table->string('application_number', 32);
            $table->string('status', 32)->default('draft');
            $table->unsignedInteger('revision_number')->default(1);
            $table->boolean('is_amendment')->default(false);
            $table->unsignedBigInteger('parent_application_id')->nullable();
            $table->string('ownership_arrangement', 64)->default('owner_operator');
            $table->json('proposed_property_data')->nullable();
            $table->json('baseline_snapshot')->nullable();
            $table->json('approved_snapshot')->nullable();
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

            $table->unique('active_property_id', 'pva_active_property_unique');
            $table->unique('application_number', 'pva_application_number_unique');
            $table->index(['property_id', 'status'], 'pva_prop_status_idx');
            $table->index('status', 'pva_status_idx');
            $table->index('submitted_at', 'pva_submitted_at_idx');

            $table->foreign('assigned_admin_id', 'pva_assigned_admin_fk')->references('id')->on('admins')->nullOnDelete();
            $table->foreign('parent_application_id', 'pva_parent_app_fk')->references('id')->on('property_verification_applications')->nullOnDelete();
            $table->foreign('property_id', 'pva_property_id_fk')->references('id')->on('properties')->cascadeOnDelete();
            $table->foreign('reviewed_by_admin_id', 'pva_reviewed_by_admin_fk')->references('id')->on('admins')->nullOnDelete();
        });

        Schema::create('property_verification_documents', function (Blueprint $table): void {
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

            $table->index(['application_id', 'document_type', 'status'], 'pvd_app_type_status_idx');
            $table->index('document_type', 'pvd_document_type_idx');
            $table->index('status', 'pvd_status_idx');
            $table->unique('storage_path', 'pvd_storage_path_unique');

            $table->foreign('application_id', 'pvd_application_id_fk')->references('id')->on('property_verification_applications')->cascadeOnDelete();
            $table->foreign('reviewed_by_admin_id', 'pvd_reviewed_by_admin_fk')->references('id')->on('admins')->nullOnDelete();
        });

        Schema::create('property_verification_events', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('property_id');
            $table->unsignedBigInteger('verification_application_id')->nullable();
            $table->string('event_type', 64);
            $table->string('previous_status', 32)->nullable();
            $table->string('new_status', 32)->nullable();
            $table->string('actor_type', 32);
            $table->unsignedBigInteger('actor_id')->nullable();
            $table->string('actor_name', 150)->nullable();
            $table->text('notes')->nullable();
            $table->json('metadata')->nullable();
            $table->timestamp('created_at');

            $table->index(['verification_application_id', 'created_at'], 'pve_app_created_idx');
            $table->index('event_type', 'pve_event_type_idx');
            $table->index(['property_id', 'created_at'], 'pve_prop_created_idx');

            $table->foreign('verification_application_id', 'pve_application_id_fk')->references('id')->on('property_verification_applications')->nullOnDelete();
            $table->foreign('property_id', 'pve_property_id_fk')->references('id')->on('properties')->cascadeOnDelete();
        });

        Schema::create('property_amenities', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('property_id');
            $table->unsignedBigInteger('amenity_id');
            $table->char('assignment_group_id', 26);
            $table->unsignedBigInteger('parent_property_amenity_id')->nullable();
            $table->unsignedBigInteger('superseded_by_property_amenity_id')->nullable();
            $table->string('assignment_reference', 32);
            $table->string('availability', 24);
            $table->string('status', 32)->default('draft');
            $table->unsignedSmallInteger('revision_number')->default(1);
            $table->boolean('is_current')->default(true);
            $table->boolean('is_customer_visible')->default(true);
            $table->text('details')->nullable();
            $table->string('declaration_version', 20)->nullable();
            $table->timestamp('declaration_accepted_at')->nullable();
            $table->timestamp('submitted_at')->nullable();
            $table->timestamp('under_review_at')->nullable();
            $table->timestamp('reviewed_at')->nullable();
            $table->timestamp('approved_at')->nullable();
            $table->unsignedBigInteger('assigned_admin_id')->nullable();
            $table->unsignedBigInteger('reviewed_by_admin_id')->nullable();
            $table->text('requested_information')->nullable();
            $table->text('decision_reason')->nullable();
            $table->text('internal_reviewer_notes')->nullable();
            $table->json('approved_snapshot')->nullable();
            $table->timestamp('created_at')->nullable();
            $table->timestamp('updated_at')->nullable();

            $table->index('assignment_group_id', 'pa_assignment_group_idx');
            $table->index('availability', 'pa_availability_idx');
            $table->unique(['assignment_group_id', 'revision_number'], 'pa_group_revision_unique');
            $table->index('is_current', 'pa_is_current_idx');
            $table->index('is_customer_visible', 'pa_is_customer_visible_idx');
            $table->index(['property_id', 'amenity_id', 'is_current'], 'pa_property_amenity_current_idx');
            $table->index(['property_id', 'is_current', 'status'], 'pa_property_current_status_idx');
            $table->unique(['property_id', 'id'], 'pa_property_id_id_unique');
            $table->index(['property_id', 'status'], 'pa_property_status_idx');
            $table->unique('assignment_reference', 'pa_reference_unique');
            $table->index('status', 'pa_status_idx');

            $table->foreign('amenity_id', 'pa_amenity_fk')->references('id')->on('amenities')->restrictOnDelete();
            $table->foreign('assigned_admin_id', 'pa_assigned_admin_fk')->references('id')->on('admins')->nullOnDelete();
            $table->foreign('parent_property_amenity_id', 'pa_parent_fk')->references('id')->on('property_amenities')->nullOnDelete();
            $table->foreign('property_id', 'pa_property_fk')->references('id')->on('properties')->cascadeOnDelete();
            $table->foreign('reviewed_by_admin_id', 'pa_reviewed_by_admin_fk')->references('id')->on('admins')->nullOnDelete();
            $table->foreign('superseded_by_property_amenity_id', 'pa_superseded_by_fk')->references('id')->on('property_amenities')->nullOnDelete();
        });

        Schema::create('customer_wishlists', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('user_id');
            $table->unsignedBigInteger('property_id');
            $table->timestamp('created_at')->nullable();
            $table->timestamp('updated_at')->nullable();

            $table->unique(['user_id', 'property_id'], 'customer_wishlists_user_id_property_id_unique');

            $table->foreign('property_id', 'customer_wishlists_property_id_foreign')->references('id')->on('properties')->cascadeOnDelete();
            $table->foreign('user_id', 'customer_wishlists_user_id_foreign')->references('id')->on('users')->cascadeOnDelete();
        });

        Schema::table('properties', function (Blueprint $table): void {
            $table->foreign('latest_approved_application_id', 'prop_latest_approved_app_fk')->references('id')->on('property_verification_applications')->nullOnDelete();
        });
    }

    public function down(): void
    {
        DatabaseRollbackGuard::assertSafeToRollbackBaseline('properties_and_verification', ['properties', 'property_verification_applications', 'property_verification_documents', 'property_verification_events', 'property_amenities', 'customer_wishlists']);

        if (Schema::hasTable('properties')) {
            Schema::table('properties', function (Blueprint $table): void {
                if (Schema::getConnection()->getDriverName() === 'sqlite') {
                    $table->dropForeign(['latest_approved_application_id']);
                } else {
                    $table->dropForeign('prop_latest_approved_app_fk');
                }
            });
        }

        Schema::dropIfExists('customer_wishlists');
        Schema::dropIfExists('property_amenities');
        Schema::dropIfExists('property_verification_events');
        Schema::dropIfExists('property_verification_documents');
        Schema::dropIfExists('property_verification_applications');
        Schema::dropIfExists('properties');
    }
};
