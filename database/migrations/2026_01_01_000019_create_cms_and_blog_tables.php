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
        Schema::create('content_authors', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->string('slug');
            $table->string('designation')->nullable();
            $table->text('bio')->nullable();
            $table->string('avatar_url')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamp('created_at')->nullable();
            $table->timestamp('updated_at')->nullable();

            $table->index('is_active', 'content_authors_is_active_index');
            $table->unique('slug', 'content_authors_slug_unique');
        });

        Schema::create('blog_categories', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->string('slug');
            $table->text('description')->nullable();
            $table->string('seo_title')->nullable();
            $table->text('seo_description')->nullable();
            $table->integer('display_order')->default(0);
            $table->boolean('is_active')->default(true);
            $table->timestamp('created_at')->nullable();
            $table->timestamp('updated_at')->nullable();

            $table->index(['is_active', 'display_order'], 'blog_categories_is_active_display_order_index');
            $table->unique('slug', 'blog_categories_slug_unique');
        });

        Schema::create('blog_tags', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->string('slug');
            $table->timestamp('created_at')->nullable();
            $table->timestamp('updated_at')->nullable();

            $table->unique('slug', 'blog_tags_slug_unique');
        });

        Schema::create('blog_articles', function (Blueprint $table): void {
            $table->id();
            $table->string('title');
            $table->string('slug');
            $table->text('excerpt');
            $table->longText('content');
            $table->string('featured_image')->nullable();
            $table->unsignedBigInteger('author_id')->nullable();
            $table->unsignedBigInteger('category_id')->nullable();
            $table->unsignedSmallInteger('reading_time_minutes')->default(5);
            $table->string('status', 32)->default('draft');
            $table->timestamp('published_at')->nullable();
            $table->timestamp('scheduled_for')->nullable();
            $table->unsignedBigInteger('admin_id')->nullable();
            $table->string('seo_title')->nullable();
            $table->text('seo_description')->nullable();
            $table->string('canonical_override')->nullable();
            $table->string('og_image')->nullable();
            $table->unsignedBigInteger('view_count')->default(0);
            $table->timestamp('created_at')->nullable();
            $table->timestamp('updated_at')->nullable();

            $table->index('author_id', 'blog_articles_author_id_index');
            $table->index('category_id', 'blog_articles_category_id_index');
            $table->unique('slug', 'blog_articles_slug_unique');
            $table->index(['status', 'published_at'], 'blog_articles_status_published_at_index');

            $table->foreign('admin_id', 'blog_articles_admin_id_foreign')->references('id')->on('admins')->nullOnDelete();
            $table->foreign('author_id', 'blog_articles_author_id_foreign')->references('id')->on('content_authors')->nullOnDelete();
            $table->foreign('category_id', 'blog_articles_category_id_foreign')->references('id')->on('blog_categories')->nullOnDelete();
        });

        Schema::create('blog_article_tag', function (Blueprint $table): void {
            $table->unsignedBigInteger('blog_article_id');
            $table->unsignedBigInteger('blog_tag_id');

            $table->primary(['blog_article_id', 'blog_tag_id']);

            $table->foreign('blog_article_id', 'blog_article_tag_blog_article_id_foreign')->references('id')->on('blog_articles')->cascadeOnDelete();
            $table->foreign('blog_tag_id', 'blog_article_tag_blog_tag_id_foreign')->references('id')->on('blog_tags')->cascadeOnDelete();
        });

        Schema::create('content_pages', function (Blueprint $table): void {
            $table->id();
            $table->string('slug');
            $table->string('title');
            $table->string('internal_name');
            $table->text('summary')->nullable();
            $table->json('content_blocks')->nullable();
            $table->string('featured_image')->nullable();
            $table->string('status', 32)->default('draft');
            $table->timestamp('published_at')->nullable();
            $table->timestamp('scheduled_for')->nullable();
            $table->unsignedBigInteger('author_admin_id')->nullable();
            $table->string('seo_title')->nullable();
            $table->text('seo_description')->nullable();
            $table->string('canonical_override')->nullable();
            $table->string('robots_directive', 64)->default('index, follow');
            $table->string('og_image')->nullable();
            $table->unsignedBigInteger('view_count')->default(0);
            $table->timestamp('created_at')->nullable();
            $table->timestamp('updated_at')->nullable();

            $table->unique('slug', 'content_pages_slug_unique');
            $table->index(['status', 'published_at'], 'content_pages_status_published_at_index');

            $table->foreign('author_admin_id', 'content_pages_author_admin_id_foreign')->references('id')->on('admins')->nullOnDelete();
        });

        Schema::create('content_page_revisions', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('content_page_id');
            $table->unsignedBigInteger('admin_id')->nullable();
            $table->unsignedInteger('version');
            $table->string('title');
            $table->json('content_blocks')->nullable();
            $table->json('seo_payload')->nullable();
            $table->string('change_notes')->nullable();
            $table->timestamp('created_at')->useCurrent();

            $table->index(['content_page_id', 'version'], 'content_page_revisions_content_page_id_version_index');

            $table->foreign('admin_id', 'content_page_revisions_admin_id_foreign')->references('id')->on('admins')->nullOnDelete();
            $table->foreign('content_page_id', 'content_page_revisions_content_page_id_foreign')->references('id')->on('content_pages')->cascadeOnDelete();
        });

        Schema::create('content_faqs', function (Blueprint $table): void {
            $table->id();
            $table->string('question');
            $table->text('answer');
            $table->string('category', 64)->default('general');
            $table->integer('display_order')->default(0);
            $table->boolean('is_published')->default(true);
            $table->timestamp('created_at')->nullable();
            $table->timestamp('updated_at')->nullable();

            $table->index(['is_published', 'category', 'display_order'], 'content_faqs_is_published_category_display_order_index');
        });

        Schema::create('media_assets', function (Blueprint $table): void {
            $table->id();
            $table->string('filename');
            $table->string('original_name');
            $table->string('disk', 32)->default('public');
            $table->string('path');
            $table->string('mime_type', 64);
            $table->unsignedBigInteger('file_size_bytes');
            $table->unsignedSmallInteger('width')->nullable();
            $table->unsignedSmallInteger('height')->nullable();
            $table->string('title')->nullable();
            $table->string('alt_text')->nullable();
            $table->string('caption')->nullable();
            $table->unsignedBigInteger('admin_id')->nullable();
            $table->timestamp('created_at')->nullable();
            $table->timestamp('updated_at')->nullable();

            $table->index('created_at', 'media_assets_created_at_index');
            $table->index('mime_type', 'media_assets_mime_type_index');

            $table->foreign('admin_id', 'media_assets_admin_id_foreign')->references('id')->on('admins')->nullOnDelete();
        });
    }

    public function down(): void
    {
        DatabaseRollbackGuard::assertSafeToRollbackBaseline('cms_and_blog', ['content_authors', 'blog_categories', 'blog_tags', 'blog_articles', 'blog_article_tag', 'content_pages', 'content_page_revisions', 'content_faqs', 'media_assets']);

        Schema::dropIfExists('media_assets');
        Schema::dropIfExists('content_faqs');
        Schema::dropIfExists('content_page_revisions');
        Schema::dropIfExists('content_pages');
        Schema::dropIfExists('blog_article_tag');
        Schema::dropIfExists('blog_articles');
        Schema::dropIfExists('blog_tags');
        Schema::dropIfExists('blog_categories');
        Schema::dropIfExists('content_authors');
    }
};
