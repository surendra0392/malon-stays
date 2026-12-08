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
        Schema::create('seo_settings', function (Blueprint $table): void {
            $table->id();
            $table->string('site_name')->default('MalonStays');
            $table->string('title_template')->default('%s | MalonStays');
            $table->text('default_meta_description')->nullable();
            $table->string('default_og_image')->nullable();
            $table->string('default_robots', 64)->default('index, follow');
            $table->string('google_site_verification')->nullable();
            $table->string('bing_site_verification')->nullable();
            $table->unsignedBigInteger('updated_by_admin_id')->nullable();
            $table->timestamp('created_at')->nullable();
            $table->timestamp('updated_at')->nullable();

            $table->foreign('updated_by_admin_id', 'seo_settings_updated_by_admin_id_foreign')->references('id')->on('admins')->nullOnDelete();
        });

        Schema::create('seo_redirects', function (Blueprint $table): void {
            $table->id();
            $table->string('source_path');
            $table->string('destination_url');
            $table->unsignedSmallInteger('http_status')->default(301);
            $table->boolean('is_active')->default(true);
            $table->unsignedBigInteger('hits_count')->default(0);
            $table->timestamp('last_hit_at')->nullable();
            $table->unsignedBigInteger('admin_id')->nullable();
            $table->timestamp('created_at')->nullable();
            $table->timestamp('updated_at')->nullable();

            $table->index(['is_active', 'source_path'], 'seo_redirects_is_active_source_path_index');
            $table->unique('source_path', 'seo_redirects_source_path_unique');

            $table->foreign('admin_id', 'seo_redirects_admin_id_foreign')->references('id')->on('admins')->nullOnDelete();
        });

        Schema::create('marketing_campaigns', function (Blueprint $table): void {
            $table->id();
            $table->string('name');
            $table->string('slug');
            $table->text('description')->nullable();
            $table->string('objective', 64)->default('awareness');
            $table->string('utm_source', 64)->default('malon_marketing');
            $table->string('utm_medium', 64)->default('onsite');
            $table->string('utm_campaign', 64);
            $table->string('utm_content', 64)->nullable();
            $table->string('target_landing_url')->default('/');
            $table->string('status', 32)->default('draft');
            $table->timestamp('starts_at')->nullable();
            $table->timestamp('ends_at')->nullable();
            $table->unsignedBigInteger('admin_id')->nullable();
            $table->timestamp('created_at')->nullable();
            $table->timestamp('updated_at')->nullable();

            $table->unique('slug', 'marketing_campaigns_slug_unique');
            $table->index(['status', 'starts_at', 'ends_at'], 'marketing_campaigns_status_starts_at_ends_at_index');

            $table->foreign('admin_id', 'marketing_campaigns_admin_id_foreign')->references('id')->on('admins')->nullOnDelete();
        });

        Schema::create('marketing_banners', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('campaign_id')->nullable();
            $table->string('name');
            $table->string('headline');
            $table->text('description')->nullable();
            $table->string('image_url')->nullable();
            $table->string('cta_text');
            $table->string('cta_url');
            $table->string('placement', 64)->default('homepage_strip');
            $table->integer('display_order')->default(0);
            $table->string('status', 32)->default('draft');
            $table->timestamp('starts_at')->nullable();
            $table->timestamp('ends_at')->nullable();
            $table->unsignedBigInteger('impression_count')->default(0);
            $table->unsignedBigInteger('click_count')->default(0);
            $table->unsignedBigInteger('admin_id')->nullable();
            $table->timestamp('created_at')->nullable();
            $table->timestamp('updated_at')->nullable();

            $table->index(['placement', 'status', 'starts_at', 'ends_at'], 'marketing_banners_placement_status_starts_at_ends_at_index');

            $table->foreign('admin_id', 'marketing_banners_admin_id_foreign')->references('id')->on('admins')->nullOnDelete();
            $table->foreign('campaign_id', 'marketing_banners_campaign_id_foreign')->references('id')->on('marketing_campaigns')->nullOnDelete();
        });

        Schema::create('marketing_subscribers', function (Blueprint $table): void {
            $table->id();
            $table->string('email');
            $table->string('name')->nullable();
            $table->string('status', 32)->default('pending_confirmation');
            $table->string('confirmation_token', 64)->nullable();
            $table->timestamp('confirmed_at')->nullable();
            $table->string('unsubscribe_token', 64);
            $table->timestamp('unsubscribed_at')->nullable();
            $table->string('source', 64)->default('footer_newsletter');
            $table->string('ip_address', 45)->nullable();
            $table->text('user_agent')->nullable();
            $table->timestamp('created_at')->nullable();
            $table->timestamp('updated_at')->nullable();

            $table->unique('confirmation_token', 'marketing_subscribers_confirmation_token_unique');
            $table->unique('email', 'marketing_subscribers_email_unique');
            $table->index(['status', 'created_at'], 'marketing_subscribers_status_created_at_index');
            $table->unique('unsubscribe_token', 'marketing_subscribers_unsubscribe_token_unique');
        });

        Schema::create('marketing_consent_records', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('marketing_subscriber_id');
            $table->string('action', 32);
            $table->string('channel', 32)->default('email');
            $table->string('source', 64);
            $table->string('ip_address', 45)->nullable();
            $table->text('user_agent')->nullable();
            $table->timestamp('created_at')->useCurrent();

            $table->index(['marketing_subscriber_id', 'action'], 'marketing_consent_records_marketing_subscriber_id_action_index');

            $table->foreign('marketing_subscriber_id', 'marketing_consent_records_marketing_subscriber_id_foreign')->references('id')->on('marketing_subscribers')->cascadeOnDelete();
        });

        Schema::create('marketing_email_campaigns', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('campaign_id')->nullable();
            $table->string('title');
            $table->string('subject');
            $table->string('preview_text')->nullable();
            $table->longText('content_html');
            $table->longText('content_text')->nullable();
            $table->string('target_segment', 64)->default('all_confirmed');
            $table->string('status', 32)->default('draft');
            $table->timestamp('scheduled_for')->nullable();
            $table->timestamp('sent_at')->nullable();
            $table->unsignedInteger('total_recipients')->default(0);
            $table->unsignedInteger('delivered_count')->default(0);
            $table->unsignedInteger('failed_count')->default(0);
            $table->unsignedBigInteger('admin_id')->nullable();
            $table->timestamp('created_at')->nullable();
            $table->timestamp('updated_at')->nullable();

            $table->index(['status', 'scheduled_for'], 'marketing_email_campaigns_status_scheduled_for_index');

            $table->foreign('admin_id', 'marketing_email_campaigns_admin_id_foreign')->references('id')->on('admins')->nullOnDelete();
            $table->foreign('campaign_id', 'marketing_email_campaigns_campaign_id_foreign')->references('id')->on('marketing_campaigns')->nullOnDelete();
        });

        Schema::create('marketing_campaign_deliveries', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('email_campaign_id');
            $table->unsignedBigInteger('subscriber_id');
            $table->string('email');
            $table->string('status', 32)->default('queued');
            $table->timestamp('sent_at')->nullable();
            $table->text('error_message')->nullable();
            $table->timestamp('created_at')->nullable();
            $table->timestamp('updated_at')->nullable();

            $table->unique(['email_campaign_id', 'subscriber_id'], 'campaign_subscriber_unique');
            $table->index(['email_campaign_id', 'status'], 'marketing_campaign_deliveries_email_campaign_id_status_index');

            $table->foreign('email_campaign_id', 'marketing_campaign_deliveries_email_campaign_id_foreign')->references('id')->on('marketing_email_campaigns')->cascadeOnDelete();
            $table->foreign('subscriber_id', 'marketing_campaign_deliveries_subscriber_id_foreign')->references('id')->on('marketing_subscribers')->cascadeOnDelete();
        });

        Schema::create('marketing_tracking_events', function (Blueprint $table): void {
            $table->id();
            $table->string('event_type', 64);
            $table->string('event_key', 128)->nullable();
            $table->string('page_url');
            $table->string('utm_source', 64)->nullable();
            $table->string('utm_medium', 64)->nullable();
            $table->string('utm_campaign', 64)->nullable();
            $table->string('utm_content', 64)->nullable();
            $table->unsignedBigInteger('campaign_id')->nullable();
            $table->string('ip_hash', 64)->nullable();
            $table->text('user_agent')->nullable();
            $table->timestamp('created_at')->useCurrent();

            $table->index(['event_type', 'created_at'], 'marketing_tracking_events_event_type_created_at_index');
            $table->index(['utm_campaign', 'created_at'], 'marketing_tracking_events_utm_campaign_created_at_index');

            $table->foreign('campaign_id', 'marketing_tracking_events_campaign_id_foreign')->references('id')->on('marketing_campaigns')->nullOnDelete();
        });
    }

    public function down(): void
    {
        DatabaseRollbackGuard::assertSafeToRollbackBaseline('seo_and_marketing', ['seo_settings', 'seo_redirects', 'marketing_campaigns', 'marketing_banners', 'marketing_subscribers', 'marketing_consent_records', 'marketing_email_campaigns', 'marketing_campaign_deliveries', 'marketing_tracking_events']);

        Schema::dropIfExists('marketing_tracking_events');
        Schema::dropIfExists('marketing_campaign_deliveries');
        Schema::dropIfExists('marketing_email_campaigns');
        Schema::dropIfExists('marketing_consent_records');
        Schema::dropIfExists('marketing_subscribers');
        Schema::dropIfExists('marketing_banners');
        Schema::dropIfExists('marketing_campaigns');
        Schema::dropIfExists('seo_redirects');
        Schema::dropIfExists('seo_settings');
    }
};
