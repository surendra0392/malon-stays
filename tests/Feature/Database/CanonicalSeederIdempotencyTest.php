<?php

declare(strict_types=1);

namespace Tests\Feature\Database;

use App\Models\Admin;
use App\Models\Amenity;
use App\Models\BlogArticle;
use App\Models\City;
use App\Models\ContentFaq;
use App\Models\ContentPage;
use App\Models\MarketingBanner;
use App\Models\Owner;
use App\Models\PlatformSetting;
use App\Models\PromotionalCampaign;
use App\Models\Property;
use App\Models\PropertyCategory;
use App\Models\Reservation;
use App\Models\RewardsSetting;
use App\Models\SeoRedirect;
use App\Models\User;
use Database\Seeders\AdminSeeder;
use Database\Seeders\CanonicalReferenceSeeder;
use Database\Seeders\CustomerSeeder;
use Database\Seeders\DatabaseSeeder;
use Database\Seeders\DemoContentSeeder;
use Database\Seeders\DemoEcosystemSeeder;
use Database\Seeders\OwnerSeeder;
use Database\Seeders\PropertySeeder;
use Database\Seeders\ReservationSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CanonicalSeederIdempotencyTest extends TestCase
{
    use RefreshDatabase;

    protected bool $seedCanonicalReference = false;

    public function test_canonical_reference_seeder_populates_mandatory_reference_data_and_never_creates_demo_accounts(): void
    {
        $this->assertSame(0, City::query()->count(), 'Pure DDL migrations must not embed city reference rows.');
        $this->assertSame(0, PropertyCategory::query()->count(), 'Pure DDL migrations must not embed category reference rows.');

        $this->seed(CanonicalReferenceSeeder::class);

        $this->assertSame(4, City::query()->count());
        $this->assertSame(
            ['guntur', 'hyderabad', 'vijayawada', 'visakhapatnam'],
            City::query()->orderBy('slug')->pluck('slug')->all(),
        );
        $this->assertSame(3, PropertyCategory::query()->count());
        $this->assertSame(
            ['co-living', 'homestays', 'hostels-pg'],
            PropertyCategory::query()->orderBy('slug')->pluck('slug')->all(),
        );
        $this->assertGreaterThan(0, Amenity::query()->count());
        $this->assertGreaterThan(0, PlatformSetting::query()->count());
        $this->assertGreaterThan(0, RewardsSetting::query()->count());
        $this->assertGreaterThan(0, SeoRedirect::query()->count());

        // Zero demo or operator accounts/bookings/coupons
        $this->assertSame(0, Admin::query()->count());
        $this->assertSame(0, Owner::query()->count());
        $this->assertSame(0, User::query()->count());
        $this->assertSame(0, Property::query()->count());
        $this->assertSame(0, Reservation::query()->count());
        $this->assertSame(0, PromotionalCampaign::query()->count());
    }

    public function test_repeated_seeding_is_idempotent_and_preserves_operator_customizations(): void
    {
        $this->seed(CanonicalReferenceSeeder::class);

        $initialCounts = [
            'cities' => City::query()->count(),
            'categories' => PropertyCategory::query()->count(),
            'amenities' => Amenity::query()->count(),
            'settings' => PlatformSetting::query()->count(),
            'rewards' => RewardsSetting::query()->count(),
            'redirects' => SeoRedirect::query()->count(),
        ];

        // Customize operator-owned records across every reference table
        City::query()->where('slug', 'hyderabad')->update(['is_active' => false, 'sort_order' => 99]);
        PropertyCategory::query()->where('slug', 'hostels-pg')->update(['description' => 'Operator custom description']);
        Amenity::query()->where('code', 'WIFI')->update(['name' => 'High-Speed Fiber Wi-Fi']);
        PlatformSetting::set(
            key: 'general.support_email',
            value: 'custom-ops@malonstays.com',
            group: 'general',
            description: 'Custom',
            isPublic: true,
            dataType: 'string',
        );
        RewardsSetting::set('points_earning_rate_bps', 750, 'Custom earning rate');
        SeoRedirect::query()->where('source_path', '/hostels')->update(['is_active' => false]);

        // Re-run canonical seeder
        $this->seed(CanonicalReferenceSeeder::class);

        // Zero duplicates created
        $this->assertSame($initialCounts['cities'], City::query()->count());
        $this->assertSame($initialCounts['categories'], PropertyCategory::query()->count());
        $this->assertSame($initialCounts['amenities'], Amenity::query()->count());
        $this->assertSame($initialCounts['settings'], PlatformSetting::query()->count());
        $this->assertSame($initialCounts['rewards'], RewardsSetting::query()->count());
        $this->assertSame($initialCounts['redirects'], SeoRedirect::query()->count());

        // Operator customizations strictly preserved
        $hyd = City::query()->where('slug', 'hyderabad')->firstOrFail();
        $this->assertFalse((bool) $hyd->is_active);
        $this->assertSame(99, (int) $hyd->sort_order);

        $this->assertSame(
            'Operator custom description',
            PropertyCategory::query()->where('slug', 'hostels-pg')->value('description'),
        );
        $this->assertSame('High-Speed Fiber Wi-Fi', Amenity::query()->where('code', 'WIFI')->value('name'));
        $this->assertSame('custom-ops@malonstays.com', PlatformSetting::get('general.support_email'));
        $this->assertSame(750, (int) RewardsSetting::query()->where('key', 'points_earning_rate_bps')->value('value'));
        $this->assertFalse((bool) SeoRedirect::query()->where('source_path', '/hostels')->value('is_active'));
    }

    public function test_production_database_seeder_never_creates_demo_accounts_or_promo_campaigns(): void
    {
        $originalEnv = $this->app['env'];
        $this->app['env'] = 'production';

        try {
            $this->artisan('db:seed', ['--class' => DatabaseSeeder::class, '--force' => true])->assertSuccessful();
            $this->artisan('db:seed', ['--class' => DemoEcosystemSeeder::class, '--force' => true])->assertSuccessful();
            $this->artisan('db:seed', ['--class' => AdminSeeder::class, '--force' => true])->assertSuccessful();
            $this->artisan('db:seed', ['--class' => OwnerSeeder::class, '--force' => true])->assertSuccessful();
            $this->artisan('db:seed', ['--class' => CustomerSeeder::class, '--force' => true])->assertSuccessful();
            $this->artisan('db:seed', ['--class' => PropertySeeder::class, '--force' => true])->assertSuccessful();
            $this->artisan('db:seed', ['--class' => ReservationSeeder::class, '--force' => true])->assertSuccessful();
            $this->artisan('db:seed', ['--class' => DemoContentSeeder::class, '--force' => true])->assertSuccessful();

            $this->assertSame(4, City::query()->count());
            $this->assertSame(3, PropertyCategory::query()->count());
            $this->assertSame(0, Admin::query()->count());
            $this->assertSame(0, Owner::query()->count());
            $this->assertSame(0, User::query()->count());
            $this->assertSame(0, Property::query()->count());
            $this->assertSame(0, Reservation::query()->count());
            $this->assertSame(0, PromotionalCampaign::query()->count());
            $this->assertSame(0, BlogArticle::query()->count());
        } finally {
            $this->app['env'] = $originalEnv;
        }
    }

    public function test_malon_seed_demo_command_fails_closed_in_production_without_explicit_opt_in(): void
    {
        $originalEnv = $this->app['env'];
        $this->app['env'] = 'production';

        try {
            $this->artisan('malon:seed-demo')->assertFailed();
            $this->artisan('malon:seed-demo', ['--force' => true])->assertFailed();
            $this->artisan('malon:seed-demo', ['--allow-demo' => true])
                ->expectsConfirmation(
                    'Seed canonical reference data AND synthetic demo data (@malon.test accounts, sample listings, bookings, campaigns, CMS content) into [production]?',
                    'no',
                )
                ->assertFailed();

            $this->assertSame(0, Admin::query()->count());
            $this->assertSame(0, Owner::query()->count());
            $this->assertSame(0, User::query()->count());
            $this->assertSame(0, Property::query()->count());
            $this->assertSame(0, Reservation::query()->count());
            $this->assertSame(0, PromotionalCampaign::query()->count());
        } finally {
            $this->app['env'] = $originalEnv;
        }
    }

    public function test_malon_seed_demo_command_seeds_complete_ecosystem_in_production_when_explicitly_opted_in(): void
    {
        $originalEnv = $this->app['env'];
        $this->app['env'] = 'production';

        try {
            $this->artisan('malon:seed-demo', [
                '--allow-demo' => true,
                '--force' => true,
            ])->assertSuccessful();

            $this->assertFalse(DemoEcosystemSeeder::isAuthorized());
            $this->assertSame(4, City::query()->count());
            $this->assertSame(3, PropertyCategory::query()->count());
            $this->assertGreaterThan(0, Admin::query()->count());
            $this->assertGreaterThan(0, Owner::query()->count());
            $this->assertGreaterThan(0, User::query()->count());
            $this->assertGreaterThan(0, Property::query()->count());
            $this->assertGreaterThan(0, Reservation::query()->count());
            $this->assertGreaterThan(0, PromotionalCampaign::query()->count());
            $this->assertGreaterThan(0, BlogArticle::query()->count());
            $this->assertGreaterThan(0, ContentFaq::query()->count());
            $this->assertGreaterThan(0, ContentPage::query()->count());
            $this->assertGreaterThan(0, MarketingBanner::query()->count());
        } finally {
            $this->app['env'] = $originalEnv;
        }
    }
}
