<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Models\PlatformSetting;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

class ReadPlatformSettingsProbeJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    /**
     * @var list<array{label: string, cashfree_mode: string, instant_booking: bool, api_rate_limit: int}>
     */
    public static array $observations = [];

    public function __construct(public readonly string $label) {}

    public function handle(): void
    {
        self::$observations[] = [
            'label' => $this->label,
            'cashfree_mode' => (string) PlatformSetting::get('integrations.cashfree_mode', 'sandbox'),
            'instant_booking' => (bool) PlatformSetting::get('features.instant_booking_enabled', true),
            'api_rate_limit' => (int) PlatformSetting::get('security.api_rate_limit_per_minute', 60),
        ];
    }
}
