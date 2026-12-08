<?php

declare(strict_types=1);

namespace Tests\Feature\Api\V1;

use App\Notifications\Customer\ResetPasswordNotification as CustomerResetPasswordNotification;
use App\Notifications\Owner\ResetPasswordNotification as OwnerResetPasswordNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Notification;
use Tests\Support\ReservationTestHelpers;
use Tests\TestCase;

class AuthForgotPasswordApiTest extends TestCase
{
    use RefreshDatabase;
    use ReservationTestHelpers;

    public function test_customer_forgot_password_sends_reset_notification_for_valid_user(): void
    {
        Notification::fake();

        $user = $this->createCustomerUser([
            'email' => 'customer.reset@example.test',
        ]);

        $response = $this->postJson('/api/v1/auth/customer/forgot-password', [
            'email' => 'customer.reset@example.test',
        ]);

        $response->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.sent', true);

        Notification::assertSentTo($user, CustomerResetPasswordNotification::class);
    }

    public function test_customer_forgot_password_succeeds_without_notification_for_non_existent_email(): void
    {
        Notification::fake();

        $response = $this->postJson('/api/v1/auth/customer/forgot-password', [
            'email' => 'nobody@example.test',
        ]);

        $response->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.sent', true);

        Notification::assertNothingSent();
    }

    public function test_customer_forgot_password_validates_required_email(): void
    {
        $response = $this->postJson('/api/v1/auth/customer/forgot-password', [
            'email' => '',
        ]);

        $response->assertStatus(422)
            ->assertJsonValidationErrors(['email']);
    }

    public function test_owner_forgot_password_sends_reset_notification_for_valid_owner(): void
    {
        Notification::fake();

        $owner = $this->createActiveOwner([
            'email' => 'partner.reset@example.test',
        ]);

        $response = $this->postJson('/api/v1/auth/owner/forgot-password', [
            'email' => 'partner.reset@example.test',
        ]);

        $response->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.sent', true);

        Notification::assertSentTo($owner, OwnerResetPasswordNotification::class);
    }

    public function test_owner_forgot_password_succeeds_without_notification_for_non_existent_email(): void
    {
        Notification::fake();

        $response = $this->postJson('/api/v1/auth/owner/forgot-password', [
            'email' => 'unknown.host@example.test',
        ]);

        $response->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.sent', true);

        Notification::assertNothingSent();
    }

    public function test_owner_forgot_password_validates_required_email(): void
    {
        $response = $this->postJson('/api/v1/auth/owner/forgot-password', [
            'email' => '',
        ]);

        $response->assertStatus(422)
            ->assertJsonValidationErrors(['email']);
    }
}
