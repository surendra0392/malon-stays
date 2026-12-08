<?php

declare(strict_types=1);

namespace Tests\Feature\Security;

use App\Models\PlatformSetting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Queue\Worker;
use Illuminate\Queue\WorkerOptions;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Tests\Support\ReadPlatformSettingsProbeJob;
use Tests\TestCase;

class PersistentWorkerPlatformSettingRefreshTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        ReadPlatformSettingsProbeJob::$observations = [];
        Config::set('queue.default', 'database');
        Config::set('cache.default', 'database');
        PlatformSetting::clearCache();
    }

    public function test_sequential_jobs_in_one_persistent_worker_observe_independent_payment_feature_and_security_updates(): void
    {
        PlatformSetting::set('integrations.cashfree_mode', 'sandbox', 'integrations');
        PlatformSetting::set('features.instant_booking_enabled', true, 'features', dataType: 'boolean');
        PlatformSetting::set('security.api_rate_limit_per_minute', 60, 'security', dataType: 'integer');

        ReadPlatformSettingsProbeJob::dispatch('job_a');
        ReadPlatformSettingsProbeJob::dispatch('job_b');

        /** @var Worker $worker */
        $worker = $this->app->make('queue.worker');
        $options = new WorkerOptions(sleep: 0, maxTries: 1, timeout: 30);

        // Execute Job A inside persistent worker process
        $worker->runNextJob('database', 'default', $options);

        $this->assertCount(1, ReadPlatformSettingsProbeJob::$observations);
        $this->assertSame('job_a', ReadPlatformSettingsProbeJob::$observations[0]['label']);
        $this->assertSame('sandbox', ReadPlatformSettingsProbeJob::$observations[0]['cashfree_mode']);
        $this->assertTrue(ReadPlatformSettingsProbeJob::$observations[0]['instant_booking']);
        $this->assertSame(60, ReadPlatformSettingsProbeJob::$observations[0]['api_rate_limit']);

        // Prime worker in-process memoization so we prove Queue::before clears it between jobs
        $this->assertSame('sandbox', PlatformSetting::get('integrations.cashfree_mode'));

        // Simulate an independent external process updating DB + invalidating shared cache WITHOUT clearing this worker's in-memory memo
        DB::table('platform_settings')
            ->where('key', 'integrations.cashfree_mode')
            ->update(['value' => json_encode(['v' => 'sandbox_v2'])]);
        DB::table('platform_settings')
            ->where('key', 'features.instant_booking_enabled')
            ->update(['value' => json_encode(['v' => false])]);
        DB::table('platform_settings')
            ->where('key', 'security.api_rate_limit_per_minute')
            ->update(['value' => json_encode(['v' => 25])]);
        Cache::forget('malon_platform_settings');

        // Prior to Job B starting, the in-process memo still holds the previous values
        $this->assertSame('sandbox', PlatformSetting::get('integrations.cashfree_mode'));

        // Execute Job B inside the SAME persistent worker instance — Queue::before must clear memoization
        $worker->runNextJob('database', 'default', $options);

        $this->assertCount(2, ReadPlatformSettingsProbeJob::$observations);
        $this->assertSame('job_b', ReadPlatformSettingsProbeJob::$observations[1]['label']);
        $this->assertSame('sandbox_v2', ReadPlatformSettingsProbeJob::$observations[1]['cashfree_mode']);
        $this->assertFalse(ReadPlatformSettingsProbeJob::$observations[1]['instant_booking']);
        $this->assertSame(25, ReadPlatformSettingsProbeJob::$observations[1]['api_rate_limit']);
    }

    public function test_rolled_back_platform_setting_transaction_does_not_leak_uncommitted_values_to_subsequent_jobs(): void
    {
        PlatformSetting::set('security.api_rate_limit_per_minute', 90, 'security', dataType: 'integer');
        PlatformSetting::set('features.instant_booking_enabled', true, 'features', dataType: 'boolean');

        // Start a DB transaction, mutate settings, verify uncommitted values inside the transaction, then roll back
        DB::beginTransaction();
        PlatformSetting::set('security.api_rate_limit_per_minute', 15, 'security', dataType: 'integer');
        PlatformSetting::set('features.instant_booking_enabled', false, 'features', dataType: 'boolean');
        $this->assertSame(15, (int) PlatformSetting::get('security.api_rate_limit_per_minute'));
        $this->assertFalse((bool) PlatformSetting::get('features.instant_booking_enabled'));
        DB::rollBack();

        // Dispatch and run a worker job after rollback — must observe only committed values
        ReadPlatformSettingsProbeJob::dispatch('job_after_rollback');

        /** @var Worker $worker */
        $worker = $this->app->make('queue.worker');
        $worker->runNextJob('database', 'default', new WorkerOptions(sleep: 0, maxTries: 1, timeout: 30));

        $this->assertCount(1, ReadPlatformSettingsProbeJob::$observations);
        $this->assertSame(90, ReadPlatformSettingsProbeJob::$observations[0]['api_rate_limit']);
        $this->assertTrue(ReadPlatformSettingsProbeJob::$observations[0]['instant_booking']);
    }
}
