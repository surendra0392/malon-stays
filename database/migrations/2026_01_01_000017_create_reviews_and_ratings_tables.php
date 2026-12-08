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
        Schema::create('property_reviews', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('reservation_id');
            $table->unsignedBigInteger('property_id');
            $table->unsignedBigInteger('user_id');
            $table->unsignedBigInteger('property_room_type_id')->nullable();
            $table->unsignedBigInteger('owner_id');
            $table->unsignedTinyInteger('overall_rating');
            $table->unsignedTinyInteger('cleanliness_rating')->nullable();
            $table->unsignedTinyInteger('food_quality_rating')->nullable();
            $table->unsignedTinyInteger('communication_rating')->nullable();
            $table->unsignedTinyInteger('value_rating')->nullable();
            $table->string('title', 150)->nullable();
            $table->text('content')->nullable();
            $table->string('status', 32)->default('pending_moderation');
            $table->boolean('verified_booking')->default(true);
            $table->string('customer_display_name', 100);
            $table->timestamp('submitted_at')->nullable();
            $table->timestamp('published_at')->nullable();
            $table->timestamp('moderated_at')->nullable();
            $table->unsignedBigInteger('moderated_by_admin_id')->nullable();
            $table->text('moderation_reason')->nullable();
            $table->text('moderation_internal_notes')->nullable();
            $table->boolean('is_edited')->default(false);
            $table->timestamp('edited_at')->nullable();
            $table->timestamp('created_at')->nullable();
            $table->timestamp('updated_at')->nullable();

            $table->index(['owner_id', 'status'], 'property_reviews_owner_id_status_index');
            $table->index(['property_id', 'status', 'published_at'], 'property_reviews_property_id_status_published_at_index');
            $table->index('published_at', 'property_reviews_published_at_index');
            $table->unique('reservation_id', 'property_reviews_reservation_id_unique');
            $table->index('status', 'property_reviews_status_index');
            $table->index(['user_id', 'status'], 'property_reviews_user_id_status_index');

            $table->foreign('moderated_by_admin_id', 'property_reviews_moderated_by_admin_id_foreign')->references('id')->on('admins')->nullOnDelete();
            $table->foreign('owner_id', 'property_reviews_owner_id_foreign')->references('id')->on('owners')->restrictOnDelete();
            $table->foreign('property_id', 'property_reviews_property_id_foreign')->references('id')->on('properties')->restrictOnDelete();
            $table->foreign('property_room_type_id', 'property_reviews_property_room_type_id_foreign')->references('id')->on('property_room_types')->nullOnDelete();
            $table->foreign('reservation_id', 'property_reviews_reservation_id_foreign')->references('id')->on('reservations')->restrictOnDelete();
            $table->foreign('user_id', 'property_reviews_user_id_foreign')->references('id')->on('users')->restrictOnDelete();
        });

        Schema::create('property_review_responses', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('property_review_id');
            $table->unsignedBigInteger('owner_id');
            $table->text('response_text');
            $table->string('status', 32)->default('pending_moderation');
            $table->timestamp('submitted_at')->nullable();
            $table->timestamp('published_at')->nullable();
            $table->timestamp('moderated_at')->nullable();
            $table->unsignedBigInteger('moderated_by_admin_id')->nullable();
            $table->text('moderation_reason')->nullable();
            $table->boolean('is_edited')->default(false);
            $table->timestamp('edited_at')->nullable();
            $table->timestamp('created_at')->nullable();
            $table->timestamp('updated_at')->nullable();

            $table->unique('property_review_id', 'property_review_responses_property_review_id_unique');
            $table->index('published_at', 'property_review_responses_published_at_index');
            $table->index('status', 'property_review_responses_status_index');

            $table->foreign('moderated_by_admin_id', 'property_review_responses_moderated_by_admin_id_foreign')->references('id')->on('admins')->nullOnDelete();
            $table->foreign('owner_id', 'property_review_responses_owner_id_foreign')->references('id')->on('owners')->restrictOnDelete();
            $table->foreign('property_review_id', 'property_review_responses_property_review_id_foreign')->references('id')->on('property_reviews')->cascadeOnDelete();
        });

        Schema::create('property_review_revisions', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('property_review_id');
            $table->string('previous_title', 150)->nullable();
            $table->text('previous_content')->nullable();
            $table->unsignedTinyInteger('previous_overall_rating');
            $table->unsignedTinyInteger('previous_cleanliness_rating')->nullable();
            $table->unsignedTinyInteger('previous_food_quality_rating')->nullable();
            $table->unsignedTinyInteger('previous_communication_rating')->nullable();
            $table->unsignedTinyInteger('previous_value_rating')->nullable();
            $table->unsignedBigInteger('edited_by_user_id');
            $table->timestamp('created_at')->useCurrent();

            $table->foreign('edited_by_user_id', 'property_review_revisions_edited_by_user_id_foreign')->references('id')->on('users')->restrictOnDelete();
            $table->foreign('property_review_id', 'property_review_revisions_property_review_id_foreign')->references('id')->on('property_reviews')->cascadeOnDelete();
        });

        Schema::create('property_review_reports', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('property_review_id');
            $table->string('reporter_type', 32);
            $table->unsignedBigInteger('reporter_id');
            $table->string('reason_category', 64);
            $table->text('explanation')->nullable();
            $table->string('status', 32)->default('submitted');
            $table->unsignedBigInteger('assigned_admin_id')->nullable();
            $table->text('resolution_reason')->nullable();
            $table->text('resolution_notes')->nullable();
            $table->timestamp('resolved_at')->nullable();
            $table->unsignedBigInteger('resolved_by_admin_id')->nullable();
            $table->timestamp('created_at')->nullable();
            $table->timestamp('updated_at')->nullable();

            $table->index(['property_review_id', 'status'], 'property_review_reports_property_review_id_status_index');
            $table->index(['reporter_type', 'reporter_id'], 'property_review_reports_reporter_type_reporter_id_index');
            $table->index('status', 'property_review_reports_status_index');

            $table->foreign('assigned_admin_id', 'property_review_reports_assigned_admin_id_foreign')->references('id')->on('admins')->nullOnDelete();
            $table->foreign('property_review_id', 'property_review_reports_property_review_id_foreign')->references('id')->on('property_reviews')->cascadeOnDelete();
            $table->foreign('resolved_by_admin_id', 'property_review_reports_resolved_by_admin_id_foreign')->references('id')->on('admins')->nullOnDelete();
        });

        Schema::create('property_rating_summaries', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('property_id');
            $table->unsignedInteger('published_review_count')->default(0);
            $table->decimal('average_rating', 3, 2)->default(0.00);
            $table->decimal('cleanliness_average', 3, 2)->nullable();
            $table->decimal('food_average', 3, 2)->nullable();
            $table->decimal('communication_average', 3, 2)->nullable();
            $table->decimal('value_average', 3, 2)->nullable();
            $table->unsignedInteger('star_1_count')->default(0);
            $table->unsignedInteger('star_2_count')->default(0);
            $table->unsignedInteger('star_3_count')->default(0);
            $table->unsignedInteger('star_4_count')->default(0);
            $table->unsignedInteger('star_5_count')->default(0);
            $table->timestamp('last_recalculated_at')->nullable();
            $table->timestamp('created_at')->nullable();
            $table->timestamp('updated_at')->nullable();

            $table->index(['average_rating', 'published_review_count'], 'prop_rating_summary_idx');
            $table->unique('property_id', 'property_rating_summaries_property_id_unique');

            $table->foreign('property_id', 'property_rating_summaries_property_id_foreign')->references('id')->on('properties')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        DatabaseRollbackGuard::assertSafeToRollbackBaseline('reviews_and_ratings', ['property_reviews', 'property_review_responses', 'property_review_revisions', 'property_review_reports', 'property_rating_summaries']);

        Schema::dropIfExists('property_rating_summaries');
        Schema::dropIfExists('property_review_reports');
        Schema::dropIfExists('property_review_revisions');
        Schema::dropIfExists('property_review_responses');
        Schema::dropIfExists('property_reviews');
    }
};
