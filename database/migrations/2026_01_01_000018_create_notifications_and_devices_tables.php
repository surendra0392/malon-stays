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
        Schema::create('notifications', function (Blueprint $table): void {
            $table->char('id', 36);
            $table->string('type');
            $table->string('notifiable_type');
            $table->unsignedBigInteger('notifiable_id');
            $table->text('data');
            $table->timestamp('read_at')->nullable();
            $table->timestamp('created_at')->nullable();
            $table->timestamp('updated_at')->nullable();

            $table->primary('id');

            $table->index(['notifiable_type', 'notifiable_id'], 'notifications_notifiable_type_notifiable_id_index');
        });

        Schema::create('notification_preferences', function (Blueprint $table): void {
            $table->id();
            $table->string('notifiable_type');
            $table->unsignedBigInteger('notifiable_id');
            $table->string('channel', 32);
            $table->string('category', 32);
            $table->boolean('enabled')->default(true);
            $table->timestamp('created_at')->nullable();
            $table->timestamp('updated_at')->nullable();

            $table->unique(['notifiable_type', 'notifiable_id', 'channel', 'category'], 'notif_pref_user_channel_cat_unique');
            $table->index(['notifiable_type', 'notifiable_id'], 'notification_preferences_notifiable_type_notifiable_id_index');
        });

        Schema::create('notification_consent_records', function (Blueprint $table): void {
            $table->id();
            $table->string('notifiable_type');
            $table->unsignedBigInteger('notifiable_id');
            $table->string('channel', 32);
            $table->string('category', 32);
            $table->string('consent_status', 32);
            $table->string('consent_action', 32);
            $table->string('source', 64);
            $table->string('policy_version', 16)->default('2026.1');
            $table->string('ip_address', 45)->nullable();
            $table->text('user_agent')->nullable();
            $table->string('notes')->nullable();
            $table->timestamp('created_at')->useCurrent();

            $table->index('category', 'notification_consent_records_category_index');
            $table->index('channel', 'notification_consent_records_channel_index');
            $table->index('consent_status', 'notification_consent_records_consent_status_index');
            $table->index('created_at', 'notification_consent_records_created_at_index');
            $table->index(['notifiable_type', 'notifiable_id'], 'notification_consent_records_notifiable_type_notifiable_id_index');
        });

        Schema::create('notification_deliveries', function (Blueprint $table): void {
            $table->id();
            $table->string('event_id', 64);
            $table->string('idempotency_key', 100);
            $table->string('notifiable_type');
            $table->unsignedBigInteger('notifiable_id');
            $table->string('channel', 32);
            $table->string('category', 32);
            $table->string('template_code', 64);
            $table->string('template_version', 16)->default('1.0');
            $table->string('recipient_destination', 120)->nullable();
            $table->string('status', 32)->default('queued');
            $table->string('provider', 64)->nullable();
            $table->string('provider_message_id', 120)->nullable();
            $table->unsignedSmallInteger('attempts')->default(0);
            $table->timestamp('claimed_at')->nullable();
            $table->string('claim_token', 64)->nullable();
            $table->timestamp('next_retry_at')->nullable();
            $table->string('subject')->nullable();
            $table->json('payload')->nullable();
            $table->json('metadata')->nullable();
            $table->string('error_code', 64)->nullable();
            $table->text('error_description')->nullable();
            $table->string('related_type')->nullable();
            $table->unsignedBigInteger('related_id')->nullable();
            $table->string('related_reference', 64)->nullable();
            $table->timestamp('submitted_at')->nullable();
            $table->timestamp('delivered_at')->nullable();
            $table->timestamp('read_at')->nullable();
            $table->timestamp('failed_at')->nullable();
            $table->timestamp('created_at')->nullable();
            $table->timestamp('updated_at')->nullable();

            $table->index(['status', 'claimed_at'], 'nd_status_claimed_idx');
            $table->index(['status', 'next_retry_at'], 'nd_status_retry_idx');
            $table->index('category', 'notification_deliveries_category_index');
            $table->index('channel', 'notification_deliveries_channel_index');
            $table->index(['created_at', 'status'], 'notification_deliveries_created_at_status_index');
            $table->index('event_id', 'notification_deliveries_event_id_index');
            $table->unique('idempotency_key', 'notification_deliveries_idempotency_key_unique');
            $table->index(['notifiable_type', 'notifiable_id'], 'notification_deliveries_notifiable_type_notifiable_id_index');
            $table->index('provider', 'notification_deliveries_provider_index');
            $table->index('provider_message_id', 'notification_deliveries_provider_message_id_index');
            $table->index('related_reference', 'notification_deliveries_related_reference_index');
            $table->index(['related_type', 'related_id'], 'notification_deliveries_related_type_related_id_index');
            $table->index('status', 'notification_deliveries_status_index');
            $table->index('template_code', 'notification_deliveries_template_code_index');
        });

        Schema::create('notification_webhook_events', function (Blueprint $table): void {
            $table->id();
            $table->string('provider', 64);
            $table->string('provider_event_id', 120)->nullable();
            $table->string('provider_message_id', 120)->nullable();
            $table->string('event_type', 64);
            $table->json('payload');
            $table->boolean('processed')->default(false);
            $table->timestamp('processed_at')->nullable();
            $table->text('error_message')->nullable();
            $table->timestamp('created_at')->nullable();
            $table->timestamp('updated_at')->nullable();

            $table->index('event_type', 'notification_webhook_events_event_type_index');
            $table->index('processed', 'notification_webhook_events_processed_index');
            $table->index('provider', 'notification_webhook_events_provider_index');
            $table->index('provider_message_id', 'notification_webhook_events_provider_message_id_index');
            $table->index(['provider', 'provider_event_id'], 'notification_webhook_events_provider_provider_event_id_index');
            $table->unique(['provider', 'provider_event_id'], 'nwe_provider_event_unique');
        });

        Schema::create('mobile_devices', function (Blueprint $table): void {
            $table->id();
            $table->string('device_installation_id');
            $table->string('notifiable_type');
            $table->unsignedBigInteger('notifiable_id');
            $table->string('platform', 20);
            $table->text('push_token')->nullable();
            $table->string('push_token_hash', 64)->nullable();
            $table->string('app_version', 50)->nullable();
            $table->string('device_name', 100)->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamp('registered_at')->useCurrent();
            $table->timestamp('last_used_at')->nullable();
            $table->timestamp('revoked_at')->nullable();
            $table->timestamp('created_at')->nullable();
            $table->timestamp('updated_at')->nullable();
            $table->string('active_installation_key')->nullable()->virtualAs('CASE WHEN is_active = 1 THEN device_installation_id END');
            $table->string('active_push_token_hash', 64)->nullable()->virtualAs('CASE WHEN is_active = 1 THEN push_token_hash END');

            $table->unique('active_installation_key', 'mobile_devices_active_installation_unique');
            $table->unique('active_push_token_hash', 'mobile_devices_active_push_token_unique');
            $table->index('is_active', 'mobile_devices_is_active_index');
            $table->index(['device_installation_id', 'notifiable_type', 'notifiable_id'], 'mobile_devices_lookup_idx');
            $table->index(['notifiable_type', 'notifiable_id'], 'mobile_devices_notifiable_idx');
            $table->index('push_token_hash', 'mobile_devices_push_token_hash_index');
            $table->unique(['device_installation_id', 'notifiable_type', 'notifiable_id'], 'mobile_devices_unique_installation_account');
        });

        Schema::create('web_push_subscriptions', function (Blueprint $table): void {
            $table->id();
            $table->string('notifiable_type');
            $table->unsignedBigInteger('notifiable_id');
            $table->text('endpoint');
            $table->string('endpoint_hash', 64);
            $table->text('public_key');
            $table->text('auth_token');
            $table->string('content_encoding', 32)->default('aes128gcm');
            $table->string('user_agent')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamp('last_used_at')->nullable();
            $table->timestamp('revoked_at')->nullable();
            $table->timestamp('created_at')->nullable();
            $table->timestamp('updated_at')->nullable();

            $table->index(['notifiable_type', 'notifiable_id'], 'web_push_notifiable_idx');
            $table->unique('endpoint_hash', 'web_push_subscriptions_endpoint_hash_unique');
            $table->index('is_active', 'web_push_subscriptions_is_active_index');
        });
    }

    public function down(): void
    {
        DatabaseRollbackGuard::assertSafeToRollbackBaseline('notifications_and_devices', ['notifications', 'notification_preferences', 'notification_consent_records', 'notification_deliveries', 'notification_webhook_events', 'mobile_devices', 'web_push_subscriptions']);

        Schema::dropIfExists('web_push_subscriptions');
        Schema::dropIfExists('mobile_devices');
        Schema::dropIfExists('notification_webhook_events');
        Schema::dropIfExists('notification_deliveries');
        Schema::dropIfExists('notification_consent_records');
        Schema::dropIfExists('notification_preferences');
        Schema::dropIfExists('notifications');
    }
};
