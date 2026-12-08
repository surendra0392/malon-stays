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
        Schema::create('cities', function (Blueprint $table): void {
            $table->id();
            $table->string('name', 120);
            $table->string('slug', 120);
            $table->string('state', 120);
            $table->string('state_code', 16)->nullable();
            $table->string('country_code', 4)->default('IN');
            $table->boolean('is_active')->default(true);
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->timestamp('created_at')->nullable();
            $table->timestamp('updated_at')->nullable();

            $table->index('is_active', 'cities_is_active_index');
            $table->unique('slug', 'cities_slug_unique');
        });

        Schema::create('property_categories', function (Blueprint $table): void {
            $table->id();
            $table->string('name', 120);
            $table->string('slug', 120);
            $table->string('code', 64);
            $table->text('description')->nullable();
            $table->boolean('is_active')->default(true);
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->timestamp('created_at')->nullable();
            $table->timestamp('updated_at')->nullable();

            $table->unique('code', 'pc_code_unique');
            $table->index('is_active', 'pc_is_active_idx');
            $table->unique('slug', 'pc_slug_unique');
        });

        Schema::create('amenity_categories', function (Blueprint $table): void {
            $table->id();
            $table->string('code', 64);
            $table->string('name', 120);
            $table->string('slug', 140);
            $table->text('description')->nullable();
            $table->unsignedSmallInteger('display_order')->default(0);
            $table->boolean('is_active')->default(true);
            $table->timestamp('created_at')->nullable();
            $table->timestamp('updated_at')->nullable();

            $table->unique('code', 'amenity_categories_code_unique');
            $table->index('display_order', 'amenity_categories_display_order_idx');
            $table->index('is_active', 'amenity_categories_is_active_idx');
            $table->unique('slug', 'amenity_categories_slug_unique');
        });

        Schema::create('amenities', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('amenity_category_id');
            $table->string('code', 80);
            $table->string('name', 150);
            $table->string('slug', 180);
            $table->text('description')->nullable();
            $table->string('applicability_scope', 24);
            $table->string('icon_key', 80)->nullable();
            $table->boolean('is_customer_visible')->default(true);
            $table->boolean('requires_review')->default(true);
            $table->unsignedSmallInteger('display_order')->default(0);
            $table->boolean('is_active')->default(true);
            $table->timestamp('created_at')->nullable();
            $table->timestamp('updated_at')->nullable();

            $table->index('applicability_scope', 'amenities_applicability_scope_idx');
            $table->index(['amenity_category_id', 'is_active', 'display_order'], 'amenities_category_active_order_idx');
            $table->unique('code', 'amenities_code_unique');
            $table->index('display_order', 'amenities_display_order_idx');
            $table->index('icon_key', 'amenities_icon_key_idx');
            $table->index('is_active', 'amenities_is_active_idx');
            $table->index('is_customer_visible', 'amenities_is_customer_visible_idx');
            $table->index('requires_review', 'amenities_requires_review_idx');
            $table->index(['applicability_scope', 'is_active'], 'amenities_scope_active_idx');
            $table->unique('slug', 'amenities_slug_unique');

            $table->foreign('amenity_category_id', 'amenities_category_fk')->references('id')->on('amenity_categories')->restrictOnDelete();
        });
    }

    public function down(): void
    {
        DatabaseRollbackGuard::assertSafeToRollbackBaseline('geography_and_catalogue', ['cities', 'property_categories', 'amenity_categories', 'amenities']);

        Schema::dropIfExists('amenities');
        Schema::dropIfExists('amenity_categories');
        Schema::dropIfExists('property_categories');
        Schema::dropIfExists('cities');
    }
};
