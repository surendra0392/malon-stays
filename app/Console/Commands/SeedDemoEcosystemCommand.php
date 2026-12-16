<?php

declare(strict_types=1);

namespace App\Console\Commands;

use Database\Seeders\DemoEcosystemSeeder;
use Illuminate\Console\Command;
use Symfony\Component\Console\Attribute\AsCommand;

#[AsCommand(name: 'malon:seed-demo')]
class SeedDemoEcosystemCommand extends Command
{
    /**
     * @var string
     */
    protected $signature = 'malon:seed-demo
        {--allow-demo : Acknowledge seeding synthetic @malon.test accounts, sample properties, bookings, campaigns, and demo CMS content outside local/testing}
        {--force : Skip the interactive confirmation prompt outside local/testing}';

    /**
     * @var string
     */
    protected $description = 'Seed canonical reference data plus the synthetic MalonStays demo ecosystem with explicit non-local opt-in.';

    public function handle(): int
    {
        $environment = (string) app()->environment();
        $isLocalOrTesting = app()->environment(['local', 'testing']);

        if (! $isLocalOrTesting && ! (bool) $this->option('allow-demo')) {
            $this->error("Refusing to seed demo ecosystem in [{$environment}] without --allow-demo.");
            $this->line('This command creates synthetic @malon.test accounts with development credentials alongside sample properties, reservations, campaigns, and CMS content.');
            $this->line('To opt in on an isolated preview/staging server: php artisan malon:seed-demo --allow-demo --force');
            $this->line('For production setup without demo data: php artisan db:seed --class=CanonicalReferenceSeeder --force && php artisan app:create-admin');

            return self::FAILURE;
        }

        if (! $isLocalOrTesting && ! (bool) $this->option('force')) {
            $confirmed = $this->confirm(
                "Seed canonical reference data AND synthetic demo data (@malon.test accounts, sample listings, bookings, campaigns, CMS content) into [{$environment}]?",
                false,
            );

            if (! $confirmed) {
                $this->warn('Demo seeding cancelled.');

                return self::FAILURE;
            }
        }

        $exitCode = DemoEcosystemSeeder::runAuthorized(
            fn (): int => $this->call('db:seed', [
                '--class' => DemoEcosystemSeeder::class,
                '--force' => true,
            ]),
        );

        if ($exitCode === self::SUCCESS && ! $isLocalOrTesting) {
            $this->warn(
                "Demo ecosystem seeded in [{$environment}]. Reminder: @malon.test accounts carry development credentials and sample data must be cleaned before public production launch."
            );
        }

        return $exitCode;
    }
}
