<?php

declare(strict_types=1);

namespace Database\Seeders;

use Illuminate\Database\Seeder;

/**
 * Orchestrates the synthetic demonstration ecosystem (demo admins, partners,
 * customers, properties, reservations, campaigns, and CMS content).
 *
 * Automatically authorized in local and testing environments, and fails closed
 * in staging/production unless explicitly opted in via `malon:seed-demo`.
 */
class DemoEcosystemSeeder extends Seeder
{
    private static bool $authorizedOptIn = false;

    public static function isAuthorized(): bool
    {
        return app()->environment(['local', 'testing']) || self::$authorizedOptIn;
    }

    /**
     * Authorize demo seeders within an explicit CLI opt-in execution scope.
     *
     * @template TReturn
     *
     * @param  callable(): TReturn  $callback
     * @return TReturn
     */
    public static function runAuthorized(callable $callback): mixed
    {
        $previous = self::$authorizedOptIn;
        self::$authorizedOptIn = true;

        try {
            return $callback();
        } finally {
            self::$authorizedOptIn = $previous;
        }
    }

    public function run(): void
    {
        if (! self::isAuthorized()) {
            $this->command?->warn(
                'DemoEcosystemSeeder: Skipped in non-local environment. Run "php artisan malon:seed-demo --allow-demo --force" to explicitly opt in on a preview server.'
            );

            return;
        }

        $this->call([
            CanonicalReferenceSeeder::class,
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
