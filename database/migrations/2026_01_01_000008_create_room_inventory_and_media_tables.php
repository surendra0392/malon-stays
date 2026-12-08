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
        Schema::create('property_room_types', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('property_id');
            $table->unsignedBigInteger('amendment_application_id')->nullable();
            $table->unsignedBigInteger('pending_changes_application_id')->nullable();
            $table->string('name', 150);
            $table->string('slug', 180);
            $table->string('accommodation_mode', 32);
            $table->unsignedTinyInteger('sharing_capacity')->nullable();
            $table->unsignedTinyInteger('max_guests_per_room');
            $table->boolean('is_air_conditioned')->default(false);
            $table->string('gender_policy', 32);
            $table->json('guest_composition_policy');
            $table->boolean('early_check_in_enabled')->default(false);
            $table->text('description')->nullable();
            $table->boolean('is_active')->default(true);
            $table->boolean('is_approved_version')->default(false);
            $table->json('pending_amendment_data')->nullable();
            $table->unsignedSmallInteger('display_order')->default(0);
            $table->unsignedBigInteger('daily_rate_minor')->nullable();
            $table->unsignedBigInteger('weekly_rate_minor')->nullable();
            $table->unsignedBigInteger('monthly_rate_minor')->nullable();
            $table->timestamp('created_at')->nullable();
            $table->timestamp('updated_at')->nullable();

            $table->index('is_active', 'prt_is_active_idx');
            $table->index(['property_id', 'accommodation_mode', 'is_air_conditioned'], 'prt_prop_mode_ac_idx');
            $table->unique(['property_id', 'id'], 'prt_property_id_id_unique');
            $table->unique(['property_id', 'name'], 'prt_property_name_unique');
            $table->unique(['property_id', 'slug'], 'prt_property_slug_unique');

            $table->foreign('amendment_application_id', 'prt_amendment_app_fk')->references('id')->on('property_verification_applications')->nullOnDelete();
            $table->foreign('pending_changes_application_id', 'prt_pending_changes_app_fk')->references('id')->on('property_verification_applications')->nullOnDelete();
            $table->foreign('property_id', 'prt_property_id_fk')->references('id')->on('properties')->cascadeOnDelete();
        });

        Schema::create('property_rooms', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('property_id');
            $table->unsignedBigInteger('property_room_type_id');
            $table->unsignedBigInteger('amendment_application_id')->nullable();
            $table->boolean('is_approved_version')->default(false);
            $table->string('room_number', 64);
            $table->string('floor_number', 32)->nullable();
            $table->string('wing_name', 80)->nullable();
            $table->string('building_name', 120)->nullable();
            $table->text('description')->nullable();
            $table->string('operational_status', 32)->default('active');
            $table->timestamp('created_at')->nullable();
            $table->timestamp('updated_at')->nullable();

            $table->index('operational_status', 'pr_operational_status_idx');
            $table->index(['property_id', 'property_room_type_id'], 'pr_prop_room_type_idx');
            $table->unique(['property_id', 'id'], 'pr_property_id_id_unique');
            $table->unique(['property_id', 'room_number'], 'pr_property_room_number_unique');

            $table->foreign('amendment_application_id', 'pr_amendment_app_fk')->references('id')->on('property_verification_applications')->nullOnDelete();
            $table->foreign('property_id', 'pr_property_id_fk')->references('id')->on('properties')->cascadeOnDelete();
            $table->foreign(['property_id', 'property_room_type_id'], 'pr_property_room_type_fk')->references(['property_id', 'id'])->on('property_room_types');
        });

        Schema::create('property_room_type_amenities', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('property_id');
            $table->unsignedBigInteger('property_room_type_id');
            $table->unsignedBigInteger('amenity_id');
            $table->char('assignment_group_id', 26);
            $table->unsignedBigInteger('parent_property_room_type_amenity_id')->nullable();
            $table->unsignedBigInteger('superseded_by_property_room_type_amenity_id')->nullable();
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

            $table->index('assignment_group_id', 'prta_assignment_group_idx');
            $table->index('availability', 'prta_availability_idx');
            $table->unique(['assignment_group_id', 'revision_number'], 'prta_group_revision_unique');
            $table->index('is_current', 'prta_is_current_idx');
            $table->index('is_customer_visible', 'prta_is_customer_visible_idx');
            $table->unique(['property_id', 'property_room_type_id', 'id'], 'prta_property_room_type_id_unique');
            $table->index(['property_id', 'status'], 'prta_property_status_idx');
            $table->unique('assignment_reference', 'prta_reference_unique');
            $table->index(['property_room_type_id', 'amenity_id', 'is_current'], 'prta_room_type_amenity_current_idx');
            $table->index(['property_room_type_id', 'is_current', 'status'], 'prta_room_type_current_status_idx');
            $table->index('status', 'prta_status_idx');

            $table->foreign('amenity_id', 'prta_amenity_fk')->references('id')->on('amenities')->restrictOnDelete();
            $table->foreign('assigned_admin_id', 'prta_assigned_admin_fk')->references('id')->on('admins')->nullOnDelete();
            $table->foreign('parent_property_room_type_amenity_id', 'prta_parent_fk')->references('id')->on('property_room_type_amenities')->nullOnDelete();
            $table->foreign('property_id', 'prta_property_fk')->references('id')->on('properties')->cascadeOnDelete();
            $table->foreign(['property_id', 'property_room_type_id'], 'prta_property_room_type_fk')->references(['property_id', 'id'])->on('property_room_types')->cascadeOnDelete();
            $table->foreign('reviewed_by_admin_id', 'prta_reviewed_by_admin_fk')->references('id')->on('admins')->nullOnDelete();
            $table->foreign('property_room_type_id', 'prta_room_type_fk')->references('id')->on('property_room_types')->cascadeOnDelete();
            $table->foreign('superseded_by_property_room_type_amenity_id', 'prta_superseded_by_fk')->references('id')->on('property_room_type_amenities')->nullOnDelete();
        });

        Schema::create('amenity_assignment_events', function (Blueprint $table): void {
            $table->id();
            $table->string('assignable_type', 32);
            $table->unsignedBigInteger('assignable_id');
            $table->unsignedBigInteger('property_id');
            $table->unsignedBigInteger('property_room_type_id')->nullable();
            $table->unsignedBigInteger('amenity_id');
            $table->string('event_type', 48);
            $table->string('previous_status', 32)->nullable();
            $table->string('new_status', 32)->nullable();
            $table->string('actor_type', 24);
            $table->unsignedBigInteger('actor_id')->nullable();
            $table->string('actor_name', 150)->nullable();
            $table->text('notes')->nullable();
            $table->json('metadata')->nullable();
            $table->timestamp('created_at')->nullable();

            $table->index('assignable_id', 'aae_assignable_id_idx');
            $table->index(['assignable_type', 'assignable_id'], 'aae_assignable_idx');
            $table->index('assignable_type', 'aae_assignable_type_idx');
            $table->index('created_at', 'aae_created_at_idx');
            $table->index('event_type', 'aae_event_type_idx');
            $table->index(['property_id', 'created_at'], 'aae_property_created_idx');

            $table->foreign('amenity_id', 'aae_amenity_fk')->references('id')->on('amenities')->restrictOnDelete();
            $table->foreign('property_id', 'aae_property_fk')->references('id')->on('properties')->cascadeOnDelete();
            $table->foreign('property_room_type_id', 'aae_room_type_fk')->references('id')->on('property_room_types')->nullOnDelete();
        });

        Schema::create('property_media', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('property_id');
            $table->unsignedBigInteger('property_room_type_id')->nullable();
            $table->unsignedBigInteger('property_room_id')->nullable();
            $table->unsignedBigInteger('property_verification_application_id')->nullable();
            $table->unsignedBigInteger('replaces_media_id')->nullable();
            $table->unsignedBigInteger('pending_removal_in_application_id')->nullable();
            $table->string('media_type', 48);
            $table->string('original_filename');
            $table->string('storage_path');
            $table->string('optimized_private_path');
            $table->string('thumbnail_path');
            $table->string('public_optimized_path')->nullable();
            $table->string('public_thumbnail_path')->nullable();
            $table->string('mime_type', 64);
            $table->unsignedBigInteger('file_size');
            $table->unsignedInteger('width');
            $table->unsignedInteger('height');
            $table->string('alt_text');
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->boolean('is_cover')->default(false);
            $table->string('moderation_status', 32)->default('pending');
            $table->text('moderation_note')->nullable();
            $table->unsignedBigInteger('moderated_by_admin_id')->nullable();
            $table->timestamp('moderated_at')->nullable();
            $table->string('publication_status', 32)->default('private');
            $table->timestamp('published_at')->nullable();
            $table->boolean('is_archived')->default(false);
            $table->timestamp('created_at')->nullable();
            $table->timestamp('updated_at')->nullable();

            $table->index('is_archived', 'pm_is_archived_idx');
            $table->index('media_type', 'pm_media_type_idx');
            $table->index('moderation_status', 'pm_moderation_status_idx');
            $table->unique('optimized_private_path', 'pm_opt_priv_path_unique');
            $table->index(['property_id', 'property_room_id'], 'pm_prop_room_idx');
            $table->index(['property_id', 'property_room_type_id'], 'pm_prop_room_type_idx');
            $table->index(['property_id', 'sort_order'], 'pm_prop_sort_idx');
            $table->unique('public_optimized_path', 'pm_pub_opt_path_unique');
            $table->unique('public_thumbnail_path', 'pm_pub_thumb_path_unique');
            $table->index('publication_status', 'pm_publication_status_idx');
            $table->unique('storage_path', 'pm_storage_path_unique');
            $table->unique('thumbnail_path', 'pm_thumb_priv_path_unique');

            $table->foreign('property_verification_application_id', 'pm_application_id_fk')->references('id')->on('property_verification_applications')->nullOnDelete();
            $table->foreign('moderated_by_admin_id', 'pm_moderated_by_admin_fk')->references('id')->on('admins')->nullOnDelete();
            $table->foreign('pending_removal_in_application_id', 'pm_pending_removal_app_fk')->references('id')->on('property_verification_applications')->nullOnDelete();
            $table->foreign('property_id', 'pm_property_id_fk')->references('id')->on('properties')->cascadeOnDelete();
            $table->foreign(['property_id', 'property_room_id'], 'pm_property_room_fk')->references(['property_id', 'id'])->on('property_rooms');
            $table->foreign(['property_id', 'property_room_type_id'], 'pm_property_room_type_fk')->references(['property_id', 'id'])->on('property_room_types');
            $table->foreign('replaces_media_id', 'pm_replaces_media_fk')->references('id')->on('property_media')->nullOnDelete();
        });

        Schema::create('property_availability_blocks', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('property_id');
            $table->string('scope', 24)->default('property');
            $table->unsignedBigInteger('property_room_type_id')->nullable();
            $table->unsignedBigInteger('property_room_id')->nullable();
            $table->date('start_date');
            $table->date('end_date');
            $table->string('block_type', 24)->default('closure');
            $table->text('reason')->nullable();
            $table->string('status', 24)->default('active');
            $table->unsignedBigInteger('created_by_owner_id')->nullable();
            $table->unsignedBigInteger('created_by_admin_id')->nullable();
            $table->unsignedBigInteger('cancelled_by_owner_id')->nullable();
            $table->unsignedBigInteger('cancelled_by_admin_id')->nullable();
            $table->timestamp('cancelled_at')->nullable();
            $table->text('cancellation_reason')->nullable();
            $table->boolean('is_admin_restriction')->default(false);
            $table->timestamp('created_at')->nullable();
            $table->timestamp('updated_at')->nullable();

            $table->index(['property_id', 'start_date', 'end_date'], 'pab_property_dates_idx');
            $table->index(['property_room_id', 'start_date', 'end_date'], 'pab_room_dates_idx');
            $table->index(['property_room_type_id', 'start_date', 'end_date'], 'pab_room_type_dates_idx');
            $table->index('is_admin_restriction', 'property_availability_blocks_is_admin_restriction_index');
            $table->index('scope', 'property_availability_blocks_scope_index');
            $table->index('status', 'property_availability_blocks_status_index');

            $table->foreign('cancelled_by_admin_id', 'property_availability_blocks_cancelled_by_admin_id_foreign')->references('id')->on('admins')->nullOnDelete();
            $table->foreign('cancelled_by_owner_id', 'property_availability_blocks_cancelled_by_owner_id_foreign')->references('id')->on('owners')->nullOnDelete();
            $table->foreign('created_by_admin_id', 'property_availability_blocks_created_by_admin_id_foreign')->references('id')->on('admins')->nullOnDelete();
            $table->foreign('created_by_owner_id', 'property_availability_blocks_created_by_owner_id_foreign')->references('id')->on('owners')->nullOnDelete();
            $table->foreign('property_id', 'property_availability_blocks_property_id_foreign')->references('id')->on('properties')->cascadeOnDelete();
            $table->foreign('property_room_id', 'property_availability_blocks_property_room_id_foreign')->references('id')->on('property_rooms')->cascadeOnDelete();
            $table->foreign('property_room_type_id', 'property_availability_blocks_property_room_type_id_foreign')->references('id')->on('property_room_types')->cascadeOnDelete();
        });

        Schema::create('property_availability_block_events', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('property_availability_block_id');
            $table->unsignedBigInteger('property_id');
            $table->string('event_type', 64);
            $table->string('actor_type', 32);
            $table->unsignedBigInteger('actor_id')->nullable();
            $table->string('actor_name')->nullable();
            $table->json('previous_snapshot')->nullable();
            $table->json('new_snapshot')->nullable();
            $table->text('notes')->nullable();
            $table->json('metadata')->nullable();
            $table->timestamp('created_at')->nullable();

            $table->index(['property_id', 'created_at'], 'pabe_property_created_idx');
            $table->index('created_at', 'property_availability_block_events_created_at_index');

            $table->foreign('property_availability_block_id', 'pabe_block_fk')->references('id')->on('property_availability_blocks')->cascadeOnDelete();
            $table->foreign('property_id', 'property_availability_block_events_property_id_foreign')->references('id')->on('properties')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        DatabaseRollbackGuard::assertSafeToRollbackBaseline('room_inventory_and_media', ['property_room_types', 'property_rooms', 'property_room_type_amenities', 'amenity_assignment_events', 'property_media', 'property_availability_blocks', 'property_availability_block_events']);

        Schema::dropIfExists('property_availability_block_events');
        Schema::dropIfExists('property_availability_blocks');
        Schema::dropIfExists('property_media');
        Schema::dropIfExists('amenity_assignment_events');
        Schema::dropIfExists('property_room_type_amenities');
        Schema::dropIfExists('property_rooms');
        Schema::dropIfExists('property_room_types');
    }
};
