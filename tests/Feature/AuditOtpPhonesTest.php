<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Owner;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AuditOtpPhonesTest extends TestCase
{
    use RefreshDatabase;

    private const HEADERS = ['Role', 'Closed', 'Missing', 'Invalid', 'Different format', 'Duplicate groups', 'Verified valid', 'Unverified valid'];

    public function test_preflight_reports_conflicts_for_both_roles_without_altering_accounts(): void
    {
        foreach ([User::factory(), Owner::factory()] as $factory) {
            $factory->create(['phone' => '9876501234', 'phone_verified_at' => now()]);
            $factory->create(['phone' => '+91 98765-01234', 'phone_verified_at' => null]);
            $factory->create(['phone' => 'invalid-legacy', 'phone_verified_at' => null]);
            $factory->create(['phone' => null, 'phone_verified_at' => null]);
            $factory->create(['phone' => '+919876501234', 'account_closed_at' => now()]);
            $factory->create(['phone' => null, 'account_closed_at' => now()]);
        }

        $before = [User::query()->get()->map->getAttributes()->all(), Owner::query()->get()->map->getAttributes()->all()];

        $this->artisan('auth:otp-phone-preflight')->expectsTable(self::HEADERS, [
            ['Customer', 2, 1, 1, 1, 1, 1, 1],
            ['Partner', 2, 1, 1, 1, 1, 1, 1],
        ])->assertFailed();

        $this->assertSame($before, [User::query()->get()->map->getAttributes()->all(), Owner::query()->get()->map->getAttributes()->all()]);
    }

    public function test_missing_or_unverified_numbers_alone_do_not_fail_the_preflight(): void
    {
        User::factory()->create(['phone' => null, 'phone_verified_at' => null]);
        Owner::factory()->create(['phone' => '+91 98765-01234', 'phone_verified_at' => null]);

        $this->artisan('auth:otp-phone-preflight')->expectsTable(self::HEADERS, [
            ['Customer', 0, 1, 0, 0, 0, 0, 0],
            ['Partner', 0, 0, 0, 1, 0, 0, 1],
        ])->assertSuccessful();
    }

    public function test_preflight_fails_for_isolated_customer_duplicate_partner_duplicate_and_leading_zero_invalid(): void
    {
        User::factory()->create(['phone' => '9876501111', 'phone_verified_at' => now()]);
        User::factory()->create(['phone' => '+91 98765 01111', 'phone_verified_at' => null]);

        $this->artisan('auth:otp-phone-preflight')->expectsTable(self::HEADERS, [
            ['Customer', 0, 0, 0, 1, 1, 1, 1],
            ['Partner', 0, 0, 0, 0, 0, 0, 0],
        ])->assertFailed();

        User::query()->delete();
        Owner::factory()->create(['phone' => '9876502222', 'phone_verified_at' => now()]);
        Owner::factory()->create(['phone' => '919876502222', 'phone_verified_at' => now()]);

        $this->artisan('auth:otp-phone-preflight')->expectsTable(self::HEADERS, [
            ['Customer', 0, 0, 0, 0, 0, 0, 0],
            ['Partner', 0, 0, 0, 1, 1, 2, 0],
        ])->assertFailed();

        Owner::query()->delete();
        User::factory()->create(['phone' => '09876543210', 'phone_verified_at' => null]);

        $this->artisan('auth:otp-phone-preflight')->expectsTable(self::HEADERS, [
            ['Customer', 0, 0, 1, 0, 0, 0, 0],
            ['Partner', 0, 0, 0, 0, 0, 0, 0],
        ])->assertFailed();
    }
}
