<?php

namespace Tests;

use Database\Seeders\CitySeeder;
use Database\Seeders\PropertyCategorySeeder;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Laravel\Fortify\Features;

abstract class TestCase extends BaseTestCase
{
    /**
     * Seed canonical cities and property categories after RefreshDatabase so tests
     * have baseline reference lookup tables without embedding data in pure DDL migrations.
     */
    protected bool $seedCanonicalReference = true;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();
        $this->withoutMiddleware(PreventRequestForgery::class);
        Http::preventStrayRequests();

        if (
            $this->seedCanonicalReference
            && in_array(RefreshDatabase::class, class_uses_recursive(static::class), true)
            && Schema::hasTable('cities')
            && DB::table('cities')->count() === 0
        ) {
            $this->seed([
                CitySeeder::class,
                PropertyCategorySeeder::class,
            ]);
        }
    }

    protected function skipUnlessFortifyHas(string $feature, ?string $message = null): void
    {
        if (! Features::enabled($feature)) {
            $this->markTestSkipped($message ?? "Fortify feature [{$feature}] is not enabled.");
        }
    }
}
