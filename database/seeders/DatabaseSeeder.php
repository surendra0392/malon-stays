<?php

declare(strict_types=1);

namespace Database\Seeders;

use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    /**
     * Seed the application's database.
     */
    public function run(): void
    {
        // 1. Mandatory production-safe canonical reference data (strictly idempotent)
        $this->call([
            CanonicalReferenceSeeder::class,
        ]);

        // 2. Local & testing demonstration ecosystem (never seeded in staging/production)
        if (app()->environment(['local', 'testing'])) {
            $this->call([
                PromotionalCampaignSeeder::class,
                AdminSeeder::class,
                OwnerSeeder::class,
                CustomerSeeder::class,
                PropertySeeder::class,
                ReservationSeeder::class,
                DemoContentSeeder::class,
            ]);
        }
    }
}
