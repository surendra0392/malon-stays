<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Public;

use App\Enums\PropertyGuestComposition;
use App\Http\Controllers\Api\V1\ApiController;
use App\Http\Resources\Api\V1\PropertyCategoryResource;
use App\Models\City;
use App\Models\PlatformSetting;
use App\Models\PropertyCategory;
use App\Services\StayTimingPolicy;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Cache;

class PublicConfigController extends ApiController
{
    public const string CATALOG_CACHE_KEY = 'malon_public_config_catalog_v1';

    public function __invoke(StayTimingPolicy $timingPolicy): JsonResponse
    {
        /** @var array{cities: list<array<string, mixed>>, categories: list<array<string, mixed>>} $catalog */
        $catalog = Cache::remember(self::CATALOG_CACHE_KEY, 300, static function (): array {
            $cities = City::query()
                ->where('is_active', true)
                ->get(['id', 'name', 'slug', 'state'])
                ->toArray();

            $categories = PropertyCategoryResource::collection(
                PropertyCategory::query()
                    ->active()
                    ->ordered()
                    ->get()
            )->resolve();

            return [
                'cities' => array_values($cities),
                'categories' => array_values($categories),
            ];
        });

        $platformConfig = PlatformSetting::getPublicConfig();

        $contactConfig = config('malon.contact', [
            'phone' => '',
            'whatsapp' => '',
            'whatsapp_raw' => '',
            'email' => 'support@malonstays.com',
            'partners_email' => 'partners@malonstays.com',
            'hours' => 'Monday – Saturday: 9:00 AM – 8:00 PM IST',
            'address' => 'Registered office address pending owner confirmation (India)',
        ]);

        $socialConfig = config('malon.social', [
            'facebook' => [
                'username' => 'malonstays',
                'url' => 'https://facebook.com/malonstays',
            ],
            'instagram' => [
                'username' => 'malonstays',
                'url' => 'https://instagram.com/malonstays',
            ],
            'whatsapp' => [
                'number' => '',
                'url' => '',
            ],
        ]);

        return $this->success(array_merge($platformConfig, [
            'currency' => [
                'code' => $platformConfig['currency'] ?? 'INR',
                'symbol' => $platformConfig['currency_symbol'] ?? '₹',
                'minor_unit' => 2,
            ],
            'launch_cities' => $catalog['cities'],
            'categories' => $catalog['categories'],
            'timing_policy' => $timingPolicy->timingSummary(),
            'stay_timing_policy' => [
                'check_in_time' => ($platformConfig['timings']['check_in'] ?? '09:00').':00',
                'check_out_time' => ($platformConfig['timings']['check_out'] ?? '08:00').':00',
                'description' => 'Check-in from '.($platformConfig['timings']['check_in'] ?? '09:00').' • Checkout by '.($platformConfig['timings']['check_out'] ?? '08:00'),
            ],
            'payment_gateways' => [
                'primary' => 'cashfree',
                'supported' => ['cashfree'],
                'mode' => (string) config('cashfree.mode', 'sandbox'),
                'enabled' => (bool) config('cashfree.enabled', false),
            ],
            'durations' => config('malon.pricing.durations', []),
            'booking_options' => [
                'guest_genders' => [
                    ['value' => 'male', 'label' => 'Male'],
                    ['value' => 'female', 'label' => 'Female'],
                    ['value' => 'mixed', 'label' => 'Both'],
                ],
                'guest_compositions' => [
                    [
                        'value' => PropertyGuestComposition::Individuals->value,
                        'label' => PropertyGuestComposition::Individuals->label(),
                    ],
                ],
                'default_guest_composition' => PropertyGuestComposition::Individuals->value,
                'booking_for_options' => [
                    ['value' => 'self', 'label' => 'Booking for myself'],
                    ['value' => 'other', 'label' => 'Booking for another person'],
                ],
                'contact_phone_rules' => [
                    'digits' => 10,
                    'pattern' => '^[6-9]\\d{9}$',
                    'description' => '10-digit Indian mobile number starting with 6, 7, 8, or 9.',
                ],
            ],
            'support' => [
                'email' => $platformConfig['support_email'] ?? ($contactConfig['email'] ?? 'support@malonstays.com'),
                'phone' => $platformConfig['support_phone'] ?? ($contactConfig['phone'] ?? ''),
                'whatsapp' => $contactConfig['whatsapp'] ?? '',
                'whatsapp_url' => $socialConfig['whatsapp']['url'] ?? '',
                'help_url' => url('/faqs'),
            ],
            'contact' => $contactConfig,
            'social' => $socialConfig,
        ]));
    }
}
