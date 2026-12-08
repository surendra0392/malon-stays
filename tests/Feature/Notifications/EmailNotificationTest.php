<?php

declare(strict_types=1);

namespace Tests\Feature\Notifications;

use App\Enums\NotificationChannel;
use App\Enums\NotificationDeliveryStatus;
use App\Mail\MalonTransactionalMail;
use App\Services\Notifications\Channels\EmailNotificationChannel;
use App\Services\Notifications\NotificationDispatcher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Mail;
use Tests\Support\NotificationTestHelpers;
use Tests\TestCase;

class EmailNotificationTest extends TestCase
{
    use NotificationTestHelpers, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Config::set('malon.notifications.enabled', true);
        Config::set('malon.notifications.channels.email.enabled', true);
    }

    public function test_email_mailable_renders_html_and_text_with_brand_palette(): void
    {
        $mailable = new MalonTransactionalMail(
            mailSubject: 'Booking Confirmed: TIJ-HYD-1234',
            title: 'Your Reservation is Confirmed',
            bodyText: "Your booking for Green Valley PG is confirmed.\nCheck-in time is 09:00 AM.",
            actionUrl: 'https://malonstays.com/reservations/TIJ-HYD-1234',
            actionText: 'View Reservation'
        );

        $renderedHtml = $mailable->render();

        $this->assertStringContainsString('Your Reservation is Confirmed', $renderedHtml);
        $this->assertStringContainsString('TIJ-HYD-1234', $renderedHtml);
        $this->assertStringContainsString('#F9F6F1', $renderedHtml); // Warm Ivory
        $this->assertStringContainsString('#2E2A26', $renderedHtml); // Charcoal
        $this->assertStringContainsString('#7A8166', $renderedHtml); // Sage Accent
        $this->assertStringContainsString('#E6D8C9', $renderedHtml); // Sand Beige
    }

    public function test_email_sanitizes_html_injection_in_variables(): void
    {
        $mailable = new MalonTransactionalMail(
            mailSubject: 'Test',
            title: 'Welcome',
            bodyText: 'Hello <script>alert("xss")</script> <b>World</b>'
        );

        $renderedHtml = $mailable->render();

        $this->assertStringNotContainsString('<script>', $renderedHtml);
    }

    public function test_email_channel_sends_via_mail_facade(): void
    {
        Mail::fake();

        $customer = $this->createCustomer();
        $dispatcher = app(NotificationDispatcher::class);

        $deliveries = $dispatcher->dispatch(
            eventType: 'reservation.submitted',
            notifiable: $customer,
            variables: ['reservation_code' => 'TIJ-MAIL-1'],
            idempotencyKey: 'mail_send_test'
        );

        $delivery = collect($deliveries)->firstWhere('channel', NotificationChannel::Email);
        $this->assertNotNull($delivery);

        // Run the channel send
        app(EmailNotificationChannel::class)->send($delivery, [
            'title' => 'Reservation Submitted',
            'body' => 'Your reservation TIJ-MAIL-1 was submitted.',
            'subject' => 'Reservation Submitted: TIJ-MAIL-1',
        ]);

        Mail::assertSent(MalonTransactionalMail::class, function (MalonTransactionalMail $mail) use ($customer) {
            return $mail->hasTo($customer->email);
        });

        $this->assertSame(NotificationDeliveryStatus::Delivered, $delivery->fresh()->status);
    }

    public function test_email_channel_fails_closed_for_log_or_array_mailer_in_production(): void
    {
        Mail::fake();

        $customer = $this->createCustomer();
        $dispatcher = app(NotificationDispatcher::class);

        $deliveries = $dispatcher->dispatch(
            eventType: 'reservation.submitted',
            notifiable: $customer,
            variables: ['reservation_code' => 'MLN-MAIL-PROD'],
            idempotencyKey: 'mail_prod_guard'
        );

        $delivery = collect($deliveries)->firstWhere('channel', NotificationChannel::Email);
        $this->assertNotNull($delivery);

        try {
            app()->detectEnvironment(static fn (): string => 'production');
            Config::set('mail.default', 'log');

            app(EmailNotificationChannel::class)->send($delivery, [
                'title' => 'Production Guard',
                'body' => 'Should fail closed when log mailer is active in production.',
                'subject' => 'Production Guard',
                'safe_variables' => [],
            ]);
        } finally {
            app()->detectEnvironment(static fn (): string => 'testing');
        }

        Mail::assertNothingSent();
        $this->assertSame(NotificationDeliveryStatus::Failed, $delivery->fresh()->status);
        $this->assertSame('MAILER_MISCONFIGURED', $delivery->fresh()->error_code);
    }
}
