<?php

declare(strict_types=1);

namespace Tests\Feature\Owner;

use App\Models\Owner;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class OwnerPasswordUpdateTest extends TestCase
{
    use RefreshDatabase;

    private const string CURRENT_PASSWORD = 'Current-Pass-2026!';

    private const string NEW_PASSWORD = 'Brand-New-Pass-2026!';

    private function createOwner(): Owner
    {
        return Owner::factory()->active()->create([
            'password' => self::CURRENT_PASSWORD,
        ]);
    }

    public function test_guest_cannot_update_owner_password(): void
    {
        $response = $this->put(route('owner.profile.password.update'), [
            'current_password' => self::CURRENT_PASSWORD,
            'password' => self::NEW_PASSWORD,
            'password_confirmation' => self::NEW_PASSWORD,
        ]);

        $response->assertRedirect(route('owner.login'));
    }

    public function test_owner_can_update_password(): void
    {
        $owner = $this->createOwner();

        $response = $this->actingAs($owner, 'owner')
            ->from(route('owner.profile.edit'))
            ->put(route('owner.profile.password.update'), [
                'current_password' => self::CURRENT_PASSWORD,
                'password' => self::NEW_PASSWORD,
                'password_confirmation' => self::NEW_PASSWORD,
            ]);

        $response->assertSessionHasNoErrors();
        $response->assertRedirect(route('owner.profile.edit'));
        $response->assertSessionHas('status', 'password-updated');
        $this->assertTrue(Hash::check(self::NEW_PASSWORD, $owner->refresh()->password));
    }

    public function test_owner_must_provide_correct_current_password(): void
    {
        $owner = $this->createOwner();

        $response = $this->actingAs($owner, 'owner')
            ->from(route('owner.profile.edit'))
            ->put(route('owner.profile.password.update'), [
                'current_password' => 'wrong-password',
                'password' => self::NEW_PASSWORD,
                'password_confirmation' => self::NEW_PASSWORD,
            ]);

        $response->assertSessionHasErrors('current_password');
        $response->assertRedirect(route('owner.profile.edit'));
        $this->assertTrue(Hash::check(self::CURRENT_PASSWORD, $owner->refresh()->password));
    }

    public function test_owner_new_password_must_be_confirmed(): void
    {
        $owner = $this->createOwner();

        $response = $this->actingAs($owner, 'owner')
            ->from(route('owner.profile.edit'))
            ->put(route('owner.profile.password.update'), [
                'current_password' => self::CURRENT_PASSWORD,
                'password' => self::NEW_PASSWORD,
                'password_confirmation' => 'Different-Pass-2026!',
            ]);

        $response->assertSessionHasErrors('password');
        $this->assertTrue(Hash::check(self::CURRENT_PASSWORD, $owner->refresh()->password));
    }
}
