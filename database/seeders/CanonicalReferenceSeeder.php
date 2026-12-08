<?php

declare(strict_types=1);

namespace Database\Seeders;

use Illuminate\Database\Seeder;

/**
 * Seeds mandatory, production-safe MalonStays application reference data.
 *
 * Strictly idempotent: inserts missing canonical records without overwriting
 * operator-customized settings, cities, categories, amenities, or redirects,
 * and never creates demo accounts, administrative passwords, or sample bookings.
 */
class CanonicalReferenceSeeder extends Seeder
{
    public function run(): void
    {
        $this->call([
            PlatformSettingSeeder::class,
            PropertyCategorySeeder::class,
            CitySeeder::class,
            AmenityCatalogueSeeder::class,
            CategoryRedirectSeeder::class,
            RewardsSettingsSeeder::class,
        ]);
    }
}
