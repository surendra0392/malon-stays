<?php

declare(strict_types=1);

namespace Tests\Feature\Notifications;

use App\Actions\Admin\Security\ManageAdminTwoFactor;
use App\Actions\Financial\ApprovePartnerSettlement;
use App\Actions\Payments\InitiateAdminRefund;
use App\Actions\Payments\ProcessCashfreeWebhookEvent;
use App\Actions\Payments\ReconcilePaymentRefund;
use App\Actions\Protection\AddCaseMessage;
use App\Actions\Protection\CreateProtectionCase;
use App\Actions\Protection\UpdateCaseStatus;
use App\Actions\Reservations\ReservationLifecycle;
use App\Contracts\PaymentGateway;
use App\Enums\AdminRole;
use App\Enums\CaseCategory;
use App\Enums\CaseStatus;
use App\Enums\NotificationChannel;
use App\Enums\NotificationDeliveryStatus;
use App\Enums\PaymentStatus;
use App\Enums\PointsTransactionStatus;
use App\Enums\PointsTransactionType;
use App\Enums\ProviderTransferStatus;
use App\Enums\ReservationStatus;
use App\Enums\SettlementItemType;
use App\Enums\SettlementStatus;
use App\Jobs\SendNotificationDeliveryJob;
use App\Mail\MalonTransactionalMail;
use App\Models\CustomerPointsLedger;
use App\Models\MobileDevice;
use App\Models\NotificationDelivery;
use App\Models\OwnerFinancialProfile;
use App\Models\PartnerSettlement;
use App\Models\PointsReservationHold;
use App\Models\ProviderTransfer;
use App\Models\Reservation;
use App\Models\ReservationPayment;
use App\Models\ReservationRefund;
use App\Models\SupportTicket;
use App\Models\User;
use App\Services\Financial\FinancialLedgerService;
use App\Services\Notifications\Channels\EmailNotificationChannel;
use App\Services\Notifications\Channels\PushNotificationChannel;
use App\Services\Notifications\Channels\SmsGatewayManager;
use App\Services\Notifications\Channels\WhatsAppCloudApiChannel;
use App\Services\Notifications\NotificationDispatcher;
use App\Services\Notifications\NotificationEventCatalogue;
use App\Services\Notifications\Templates\NotificationTemplateRegistry;
use App\Services\Payments\CashfreeEasySplitService;
use App\Services\Payments\CashfreeGateway;
use App\Services\Rewards\LoyaltyPointsService;
use App\Services\Rewards\ReferralService;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpClientRequest;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Laravel\Sanctum\Sanctum;
use RuntimeException;
use Tests\Support\NotificationTestHelpers;
use Tests\TestCase;

class CompleteNotificationAuditAndIntegrationTest extends TestCase
{
    use NotificationTestHelpers, RefreshDatabase;

    /**
     * @return array<string, string>
     */
    private function completeSampleVariables(): array
    {
        return [
            'customer_name' => 'Rahul Sharma',
            'owner_name' => 'Sita Ram',
            'property_name' => 'Sri Sai Nilayam Homestay',
            'property_address' => '14-2-88 Temple Street, Tirupati, Andhra Pradesh',
            'room_type' => 'Standard Deluxe Double',
            'booking_reference' => 'TIJ-HYD-7829',
            'check_in_date' => '15 Nov 2026',
            'checkout_date' => '20 Nov 2026',
            'check_in_time' => '09:00 IST',
            'checkout_time' => '08:00 IST',
            'guest_count' => '2',
            'amount' => '₹4,500.00',
            'payment_deadline' => '15 minutes',
            'payment_reference' => 'pay_Px92LmN8Qp4Z',
            'payment_method' => 'UPI / Razorpay',
            'captured_at' => '12 Nov 2026, 14:22 IST',
            'expired_at' => '12 Nov 2026, 14:37 IST',
            'cancelled_at' => '13 Nov 2026, 09:10 IST',
            'cancellation_reason' => 'Travel schedule changed',
            'inventory_release_status' => 'Room inventory released',
            'refund_status' => 'Processing',
            'refund_reference' => 'rfnd_Qx81KpM2Zr7W',
            'initiated_at' => '13 Nov 2026, 09:12 IST',
            'completed_at' => '14 Nov 2026, 11:05 IST',
            'settlement_reference' => 'SET-202611-00042',
            'transfer_reference' => 'trf_Rz55MnL9Xp3T',
            'period_start' => '01 Nov 2026',
            'period_end' => '07 Nov 2026',
            'failure_reason' => 'Bank authorization timeout',
            'contact_information' => 'Sita Ram (+91 98480 12345)',
            'case_reference' => 'TPC-2026-90XJ7',
            'case_status' => 'Under Investigation',
            'escalation_status' => 'Escalated to Priority Desk',
            'expected_response_time' => 'Within 24 hours',
            'resolution_summary' => 'Verified with host and issued partial refund.',
            'resolved_at' => '16 Nov 2026, 16:40 IST',
            'ticket_reference' => 'TKT-2026-00419',
            'subject' => 'Early check-in clarification',
            'ticket_status' => 'In Progress',
            'latest_update' => 'Coordinated early arrival with host.',
            'coupon_code' => 'MALON250',
            'discount_description' => 'Flat ₹250 off on eligible stays',
            'expiry_date' => '31 Dec 2026',
            'referral_code' => 'RAHUL782',
            'referred_customer_display_name' => 'Ananya',
            'referral_reference' => 'RAHUL782',
            'points_credited' => '500',
            'points_redeemed' => '400',
            'points_balance' => '1,250',
            'expiring_points' => '300',
            'monetary_value' => '₹400.00',
            'otp_code' => '482910',
            'expires_at' => '10 minutes',
            'created_at' => '12 Nov 2026, 14:20 IST',
            'updated_at' => '12 Nov 2026, 16:45 IST',
            'submission_reference' => 'PVA-2026-00184',
            'submitted_at' => '12 Nov 2026, 10:15 IST',
            'approved_at' => '12 Nov 2026, 18:30 IST',
            'review_reason' => 'Updated ownership document required',
            'requested_changes' => 'Please upload a clearer utility bill.',
            'priority' => 'Urgent',
            'exception_type' => 'Late Payment After Expiry',
            'error_description' => 'Payment captured after expiry.',
            'channel' => 'Email',
            'provider' => 'SMTP',
            'delivery_reference' => 'DLV-10492',
            'admin_reference' => 'ops@malonstays.com',
            'severity' => 'High',
            'reason' => 'Password changed from Security Settings',
            'document_type' => 'Driving Licence',
            'verification_reference' => 'KYC-2026-AB12CD34',
            'actual_check_in_at' => '15 Nov 2026, 09:20 IST',
            'actual_checkout_at' => '20 Nov 2026, 07:45 IST',
            'departure_type' => 'Early Departure',
            'no_show_reason' => 'Guest did not arrive and did not respond to calls.',
            'correction_summary' => 'Reclassified fulfillment record after evidence review.',
            'overdue_type' => 'Overdue Arrival Confirmation',
            'overdue_since' => '15 Nov 2026, 09:00 IST',
            'extension_reference' => 'EXT-20261115-001',
            'extension_duration_label' => 'Weekly Stay (7 days)',
            'guest_name' => 'Aarav Sharma',
            'previous_checkout_date' => '21 Nov 2026',
            'new_checkout_date' => '28 Nov 2026',
            'additional_days' => '7',
            'confirmed_at' => '15 Nov 2026, 14:10 IST',
            'expired_at' => '15 Nov 2026, 14:25 IST',
            'review_url' => 'https://malonstays.com/reservations/TIJ-HYD-7829/reviews/create',
            'action_url' => 'https://malonstays.com/reservations/TIJ-HYD-7829',
        ];
    }

    private function assertDeliveryExists(
        Model $notifiable,
        string $templateCode,
        ?string $relatedReference = null
    ): void {
        $attributes = [
            'template_code' => $templateCode,
            'notifiable_id' => $notifiable->getKey(),
            'notifiable_type' => $notifiable->getMorphClass(),
        ];

        if ($relatedReference !== null) {
            $attributes['related_reference'] = $relatedReference;
        }

        $this->assertDatabaseHas('notification_deliveries', $attributes);
    }

    public function test_all_catalogue_events_and_enabled_channel_templates_render_without_unresolved_placeholders(): void
    {
        $this->assertFalse((bool) config('malon.notifications.channels.sms.enabled'));
        $this->assertFalse((bool) config('malon.notifications.channels.whatsapp.enabled'));
        $this->assertTrue((bool) config('malon.notifications.channels.email.enabled'));
        $this->assertTrue((bool) config('malon.notifications.channels.in_app.enabled'));

        $catalogue = app(NotificationEventCatalogue::class);
        $registry = app(NotificationTemplateRegistry::class);
        $events = $catalogue->all();
        $sampleVars = $this->completeSampleVariables();

        $this->assertCount(63, $events);
        foreach ([
            'kyc.initiated',
            'kyc.completed',
            'kyc.failed',
            'kyc.manual_review_required',
            'kyc.revoked',
            'kyc.reverification_requested',
            'reservation.early_check_in_approved',
            'reservation.checked_in',
            'reservation.checked_out',
            'reservation.no_show_reported',
            'reservation.fulfillment_corrected',
            'reservation.extension_confirmed',
            'partner.reservation_extension_confirmed',
            'reservation.extension_expired',
            'reservation.extension_reconciliation_required',
            'partner.fulfillment_overdue_alert',
            'admin.fulfillment_review_required',
        ] as $kycEvent) {
            $this->assertArrayHasKey($kycEvent, $events);
        }

        foreach ($events as $eventType => $meta) {
            /** @var list<NotificationChannel> $channels */
            $channels = $meta['channels'];

            foreach ($channels as $channel) {
                if (in_array($channel, [NotificationChannel::Sms, NotificationChannel::WhatsApp], true)) {
                    continue;
                }

                $template = $registry->findForEventAndChannel($eventType, $channel);

                $this->assertNotNull(
                    $template,
                    "Missing active template for event [{$eventType}] on channel [{$channel->value}]."
                );

                $rendered = $template->render($sampleVars);

                foreach (['subject', 'title', 'body'] as $part) {
                    $value = (string) ($rendered[$part] ?? '');
                    $this->assertDoesNotMatchRegularExpression(
                        '/\{[a-z0-9_]+\}/i',
                        $value,
                        "Unresolved placeholder found in [{$template->code}] {$part}: {$value}"
                    );
                }

                if ($channel === NotificationChannel::Email) {
                    $this->assertNotSame('', trim((string) ($rendered['subject'] ?? '')), "Blank email subject for [{$template->code}]");
                }
            }
        }

        // Verify rewards.points_redeemed regression fix ({points_redeemed} instead of {points_credited})
        $pointsRedeemedEmail = $registry->findForEventAndChannel('rewards.points_redeemed', NotificationChannel::Email);
        $this->assertNotNull($pointsRedeemedEmail);
        $this->assertContains('points_redeemed', $pointsRedeemedEmail->approvedVariables);
        $renderedPoints = $pointsRedeemedEmail->render($sampleVars);
        $this->assertStringContainsString('400', $renderedPoints['body']);
        $this->assertStringNotContainsString('{points_credited}', $renderedPoints['body']);

        // Verify instant-booking semantics on reservation.submitted and partner.reservation_received
        $submittedEmail = $registry->findForEventAndChannel('reservation.submitted', NotificationChannel::Email);
        $this->assertNotNull($submittedEmail);
        $this->assertStringNotContainsStringIgnoringCase('awaiting host approval', $submittedEmail->bodyTemplate);
        $this->assertStringContainsStringIgnoringCase('payment', $submittedEmail->bodyTemplate);

        // Verify Admin template preview endpoint renders every active registry template cleanly with zero unresolved variables
        $admin = $this->createAdminUser(AdminRole::SuperAdmin->value);
        $this->actingAs($admin, 'admin');

        foreach ($registry->all() as $template) {
            $previewResponse = $this->postJson(route('admin.notifications.templates.preview'), [
                'code' => $template->code,
            ]);
            $previewResponse->assertOk();
            $previewData = $previewResponse->json();

            $this->assertArrayHasKey('body', $previewData);
            foreach (['subject', 'title', 'body'] as $part) {
                $this->assertDoesNotMatchRegularExpression(
                    '/\{[a-z0-9_]+\}/i',
                    (string) ($previewData[$part] ?? ''),
                    "Admin preview unresolved placeholder in [{$template->code}] {$part}"
                );
            }
        }
    }

    public function test_otp_and_secret_protection_across_channels_and_admin_preview_and_html_escaping(): void
    {
        $catalogue = app(NotificationEventCatalogue::class);

        foreach (['auth.registration_otp', 'auth.login_otp'] as $otpEvent) {
            $meta = $catalogue->get($otpEvent);
            $this->assertNotNull($meta);
            $this->assertNotContains(NotificationChannel::Push, $meta['channels']);
            $this->assertNotContains(NotificationChannel::InApp, $meta['channels']);
        }

        // Verify PushNotificationChannel strips sensitive keys from Expo push data payload
        Http::fake(['https://exp.host/--/api/v2/push/send' => Http::response(['data' => [['status' => 'ok', 'id' => 'expo-msg-1']]], 200)]);

        $customer = $this->createCustomer();
        MobileDevice::create([
            'device_installation_id' => 'inst-audit-1',
            'notifiable_type' => $customer->getMorphClass(),
            'notifiable_id' => $customer->id,
            'platform' => 'android',
            'push_token' => 'ExponentPushToken[audit-device-token]',
            'push_token_hash' => hash('sha256', 'ExponentPushToken[audit-device-token]'),
            'is_active' => true,
            'registered_at' => now(),
        ]);

        $delivery = NotificationDelivery::create([
            'event_id' => 'evt_push_strip_audit_'.uniqid(),
            'notifiable_type' => $customer->getMorphClass(),
            'notifiable_id' => $customer->id,
            'category' => 'essential_transactional',
            'channel' => NotificationChannel::Push,
            'template_code' => 'customer.auth.security_alert.push',
            'recipient_destination' => 'ExponentPushToken[audit-device-token]',
            'payload' => [
                'customer_name' => $customer->name,
                'otp_code' => '998877',
                'password' => 'secret123',
                'token' => 'tok_abc',
                'secret' => 'sec_xyz',
                'action_url' => 'https://malonstays.com/settings/security',
            ],
            'status' => NotificationDeliveryStatus::Queued,
            'idempotency_key' => 'push_strip_audit_'.uniqid(),
        ]);

        app(PushNotificationChannel::class)->send($delivery, [
            'title' => 'Security Alert',
            'body' => 'Review account security.',
            'subject' => '',
        ]);

        Http::assertSent(function (HttpClientRequest $req): bool {
            $data = $req->data()[0]['data'] ?? [];

            return ! array_key_exists('otp_code', $data)
                && ! array_key_exists('password', $data)
                && ! array_key_exists('token', $data)
                && ! array_key_exists('secret', $data);
        });

        // Verify AdminNotificationController::show() masks otp_code and secrets
        $otpDelivery = NotificationDelivery::create([
            'event_id' => 'evt_otp_mask_audit_'.uniqid(),
            'notifiable_type' => $customer->getMorphClass(),
            'notifiable_id' => $customer->id,
            'category' => 'essential_transactional',
            'channel' => NotificationChannel::Email,
            'template_code' => 'customer.auth.login_otp.email',
            'recipient_destination' => $customer->email,
            'payload' => [
                'customer_name' => $customer->name,
                'otp_code' => '654321',
                'token' => 'raw_token_123',
                'expires_at' => '10 minutes',
            ],
            'status' => NotificationDeliveryStatus::Delivered,
            'idempotency_key' => 'otp_mask_audit_'.uniqid(),
        ]);

        $admin = $this->createAdminUser(AdminRole::SuperAdmin->value);
        $response = $this->actingAs($admin, 'admin')->get(route('admin.notifications.show', $otpDelivery->id));
        $response->assertOk();
        $response->assertDontSee('654321');
        $response->assertDontSee('raw_token_123');

        // Verify MalonTransactionalMail escapes HTML in body & detail values
        $mailable = new MalonTransactionalMail(
            mailSubject: 'Test Escaping',
            title: 'Hello <script>alert(1)</script>',
            bodyText: 'Reason: <img src=x onerror=alert(1)>',
            details: ['Note' => '<b>unsafe</b>'],
        );
        $html = $mailable->render();
        $this->assertStringNotContainsString('<script>alert(1)</script>', $html);
        $this->assertStringContainsString('&lt;script&gt;alert(1)&lt;/script&gt;', $html);
    }

    public function test_reservation_lifecycle_dispatches_payment_points_expiry_and_cancellation_notifications(): void
    {
        $providerTransactionLevels = [];
        Mail::shouldReceive('to')->andReturnUsing(function () use (&$providerTransactionLevels): never {
            $providerTransactionLevels[] = DB::transactionLevel();

            throw new RuntimeException('Synthetic SMTP rejection');
        });
        Config::set('malon.notifications.enabled', true);
        Config::set('malon.notifications.channels.email.enabled', true);
        Config::set('malon.notifications.channels.in_app.enabled', true);

        $owner = $this->createPartner('+919800000101');
        $customer = $this->createCustomer('+919800000102');
        $admin = $this->createAdminUser();
        $property = $this->createBookableProperty($owner);
        $roomType = $this->createBookableRoomType($property);
        $this->createActiveRoom($property, $roomType);

        $pointsService = app(LoyaltyPointsService::class);
        $pointsService->creditPoints($customer, 500, PointsTransactionType::AdminAdjustment, User::class, $customer->id, 'audit-seed-'.$customer->id);

        /** @var Reservation $reservation */
        $reservation = Reservation::factory()->create([
            'user_id' => $customer->id,
            'property_id' => $property->id,
            'property_room_type_id' => $roomType->id,
            'status' => ReservationStatus::AwaitingPayment,
            'check_in_date' => CarbonImmutable::now()->addDays(5),
            'checkout_date' => CarbonImmutable::now()->addDays(7),
            'total_amount_minor' => 240000,
            'points_redeemed' => 100,
            'points_discount_minor' => 10000,
            'points_awarded_potential' => 24,
        ]);

        PointsReservationHold::create([
            'user_id' => $customer->id,
            'reservation_id' => $reservation->id,
            'hold_reference' => 'HOLD-AUDIT-'.$reservation->id,
            'points_held' => 100,
            'inr_discount_minor' => 10000,
            'expires_at' => now()->addMinutes(15),
            'status' => 'active',
        ]);

        $payment = ReservationPayment::create([
            'reservation_id' => $reservation->id,
            'user_id' => $customer->id,
            'gateway' => 'razorpay',
            'gateway_order_id' => 'order_audit_'.$reservation->id,
            'gateway_payment_id' => 'pay_audit_'.$reservation->id,
            'idempotency_key' => 'idem_audit_'.$reservation->id,
            'amount_minor' => $reservation->total_amount_minor,
            'currency' => 'INR',
            'status' => PaymentStatus::Captured,
            'captured_at' => now(),
            'metadata' => ['method' => 'upi'],
        ]);

        $lifecycle = app(ReservationLifecycle::class);
        $confirmed = DB::transaction(function () use ($lifecycle, $reservation, $payment, $customer): Reservation {
            $confirmed = $lifecycle->confirmPaid($reservation, $payment);
            $this->assertDeliveryExists($customer, 'customer.payment.captured.email', $confirmed->booking_reference);

            return $confirmed;
        });
        $this->assertSame(ReservationStatus::Confirmed, $confirmed->status);
        $this->assertSame(PaymentStatus::Captured, $payment->refresh()->status);
        $this->assertNotEmpty($providerTransactionLevels);
        $this->assertSame([1], array_values(array_unique($providerTransactionLevels))); // RefreshDatabase's outer transaction.
        $this->assertDatabaseHas('notification_deliveries', [
            'template_code' => 'customer.payment.captured.email',
            'notifiable_id' => $customer->id,
            'related_reference' => $confirmed->booking_reference,
            'error_code' => 'MAIL_TRANSPORT_ERROR',
        ]);

        $this->assertDeliveryExists($customer, 'customer.reservation.confirmed.email', $confirmed->booking_reference);
        $this->assertDeliveryExists($customer, 'customer.payment.captured.email', $confirmed->booking_reference);
        $this->assertDeliveryExists($customer, 'customer.rewards.points_redeemed.email', $confirmed->booking_reference);
        $this->assertDeliveryExists($owner, 'partner.reservation_confirmed.email', $confirmed->booking_reference);
        $this->assertDeliveryExists($owner, 'partner.payment_confirmed.email', $confirmed->booking_reference);

        // Cancelling confirmed stay notifies BOTH customer and partner
        $lifecycle->cancel($customer, $confirmed, 'Change of travel plan');

        $this->assertDeliveryExists($customer, 'customer.reservation.cancelled.email', $confirmed->booking_reference);
        $this->assertDeliveryExists($owner, 'partner.reservation_cancelled.email', $confirmed->booking_reference);

        // Expiring awaiting payment stay sends reservation.payment_expired and late payment notifies admin
        $awaiting = Reservation::factory()->create([
            'user_id' => $customer->id,
            'property_id' => $property->id,
            'property_room_type_id' => $roomType->id,
            'status' => ReservationStatus::AwaitingPayment,
            'payment_deadline_at' => now()->subMinute(),
        ]);

        $expired = $lifecycle->expire($awaiting);
        $this->assertSame(ReservationStatus::Expired, $expired->status);

        $this->assertDeliveryExists($customer, 'customer.reservation.payment_expired.email', $expired->booking_reference);

        $latePayment = ReservationPayment::create([
            'reservation_id' => $expired->id,
            'user_id' => $customer->id,
            'gateway' => 'razorpay',
            'gateway_order_id' => 'order_late_'.$expired->id,
            'gateway_payment_id' => 'pay_late_'.$expired->id,
            'idempotency_key' => 'idem_late_'.$expired->id,
            'amount_minor' => $expired->total_amount_minor,
            'currency' => 'INR',
            'status' => PaymentStatus::Captured,
        ]);

        $lifecycle->confirmPaid($expired, $latePayment);

        $this->assertDeliveryExists($admin, 'admin.payment_exception.email', $expired->booking_reference);
    }

    public function test_refund_webhook_and_settlement_workflows_dispatch_proper_notifications(): void
    {
        Mail::fake();
        Config::set('malon.notifications.enabled', true);
        Config::set('malon.notifications.channels.email.enabled', true);
        Config::set('malon.notifications.channels.in_app.enabled', true);

        $clientSecret = 'cf_secret_notifications_test';
        Config::set('malon.payments.gateway', 'cashfree');
        Config::set('malon.payments.live_enabled', false);
        Config::set('malon.settlements.enabled', true);
        Config::set('malon.settlements.route_enabled', true);
        Config::set('cashfree.enabled', true);
        Config::set('cashfree.mode', 'sandbox');
        Config::set('cashfree.live_enabled', false);
        Config::set('cashfree.client_id', 'cf_test_notifications');
        Config::set('cashfree.client_secret', $clientSecret);
        Config::set('cashfree.webhook_secret', $clientSecret);
        Config::set('cashfree.api_version', '2026-01-01');
        Config::set('cashfree.webhook_tolerance_seconds', 300);
        Config::set('cashfree.easy_split.enabled', true);
        $this->app->forgetInstance(PaymentGateway::class);
        $this->app->forgetInstance(CashfreeGateway::class);
        $this->app->forgetInstance(CashfreeEasySplitService::class);

        $owner = $this->createPartner('+919800000201');
        $customer = $this->createCustomer('+919800000202');
        $admin = $this->createAdminUser(AdminRole::SuperAdmin->value);
        $property = $this->createBookableProperty($owner);
        $roomType = $this->createBookableRoomType($property);

        $reservation = Reservation::factory()->create([
            'user_id' => $customer->id,
            'property_id' => $property->id,
            'property_room_type_id' => $roomType->id,
            'status' => ReservationStatus::Confirmed,
            'total_amount_minor' => 150000,
        ]);

        $payment = ReservationPayment::create([
            'reservation_id' => $reservation->id,
            'user_id' => $customer->id,
            'gateway' => 'cashfree',
            'gateway_mode' => 'sandbox',
            'gateway_order_id' => 'mln_ord_ref_audit',
            'gateway_payment_id' => 'cf_pay_ref_audit',
            'idempotency_key' => 'idem_ref_audit',
            'amount_minor' => 150000,
            'currency' => 'INR',
            'status' => PaymentStatus::Captured,
            'captured_at' => now()->subHour(),
        ]);

        app(FinancialLedgerService::class)->recordPaymentCaptured($payment);

        $answers = [];
        Http::preventStrayRequests();
        Http::fake([
            'https://sandbox.cashfree.com/pg/orders/mln_ord_ref_audit/refunds' => function (HttpClientRequest $request) {
                return Http::response([
                    'refund_id' => (string) $request['refund_id'],
                    'cf_refund_id' => 'cf_rfnd_audit_001',
                    'order_id' => 'mln_ord_ref_audit',
                    'cf_payment_id' => 'cf_pay_ref_audit',
                    'refund_amount' => 100.00,
                    'refund_currency' => 'INR',
                    'refund_status' => 'PENDING',
                ]);
            },
            'https://sandbox.cashfree.com/pg/orders/mln_ord_ref_audit/refunds/*' => function (HttpClientRequest $request) use (&$answers) {
                $path = parse_url($request->url(), PHP_URL_PATH) ?: '';
                $segments = explode('/', trim((string) $path, '/'));
                $refundId = end($segments) ?: '';

                return Http::response($answers[$refundId] ?? [], $answers[$refundId] ? 200 : 404);
            },
        ]);

        $refund = app(InitiateAdminRefund::class)->execute($payment, $admin, 10000, 'Customer cancellation', 'notification-refund');
        $processingResponse = [
            'id' => $refund->metadata['request_receipt'],
            'cf_refund_id' => 'cf_rfnd_audit_001',
            'order_id' => 'mln_ord_ref_audit',
            'payment_id' => 'cf_pay_ref_audit',
            'amount' => 10000,
            'currency' => 'INR',
            'receipt' => $refund->metadata['request_receipt'],
            'status' => 'processing',
        ];
        $refund = app(ReconcilePaymentRefund::class)->apply($refund, $processingResponse);
        $this->assertDeliveryExists($customer, 'customer.refund.initiated.email', $reservation->booking_reference);

        $signCashfreeWebhook = static function (array $payload) use ($clientSecret): array {
            $ts = (string) now()->getTimestampMs();
            $raw = json_encode($payload, JSON_THROW_ON_ERROR);

            return [$raw, base64_encode(hash_hmac('sha256', $ts.$raw, $clientSecret, true)), $ts];
        };

        $answers[$refund->gateway_refund_id] = [
            'refund_id' => $refund->gateway_refund_id,
            'cf_refund_id' => 'cf_rfnd_audit_001',
            'order_id' => 'mln_ord_ref_audit',
            'cf_payment_id' => 'cf_pay_ref_audit',
            'refund_amount' => 100.00,
            'refund_currency' => 'INR',
            'refund_status' => 'SUCCESS',
            'refund_arn' => 'ARN_AUDIT_001',
        ];
        $webhookProcessor = app(ProcessCashfreeWebhookEvent::class);
        [$procRaw, $procSig, $procTs] = $signCashfreeWebhook([
            'type' => 'REFUND_STATUS_WEBHOOK',
            'event_time' => now()->toIso8601String(),
            'data' => [
                'refund' => $answers[$refund->gateway_refund_id],
            ],
        ]);
        $webhookProcessor->execute($procRaw, $procSig, $procTs, 'evt_ref_proc_1');
        $this->assertDeliveryExists($customer, 'customer.refund.completed.email', $reservation->booking_reference);

        ReservationRefund::create([
            'reservation_id' => $reservation->id,
            'reservation_payment_id' => $payment->id,
            'initiated_by_admin_id' => $admin->id,
            'gateway' => 'cashfree',
            'gateway_refund_id' => 'cf_rfnd_fail_audit',
            'idempotency_key' => 'idem_rf_fail',
            'amount_minor' => 5000,
            'currency' => 'INR',
            'reason' => 'Partial refund',
            'status' => 'processing',
        ]);

        $answers['cf_rfnd_fail_audit'] = [
            'refund_id' => 'cf_rfnd_fail_audit',
            'cf_refund_id' => 'cf_rfnd_fail_audit',
            'order_id' => 'mln_ord_ref_audit',
            'cf_payment_id' => 'cf_pay_ref_audit',
            'refund_amount' => 50.00,
            'refund_currency' => 'INR',
            'refund_status' => 'FAILED',
        ];
        [$failRaw, $failSig, $failTs] = $signCashfreeWebhook([
            'type' => 'REFUND_STATUS_WEBHOOK',
            'event_time' => now()->toIso8601String(),
            'data' => [
                'refund' => [
                    'refund_id' => 'cf_rfnd_fail_audit',
                    'order_id' => 'mln_ord_ref_audit',
                    'cf_payment_id' => 'cf_pay_ref_audit',
                    'refund_status' => 'FAILED',
                ],
            ],
        ]);
        $webhookProcessor->execute($failRaw, $failSig, $failTs, 'evt_ref_fail_1');
        $this->assertDeliveryExists($admin, 'admin.refund_exception.email', 'cf_rfnd_fail_audit');

        // 3. Payment failure webhook
        ReservationPayment::create([
            'reservation_id' => $reservation->id,
            'user_id' => $customer->id,
            'gateway' => 'cashfree',
            'gateway_mode' => 'sandbox',
            'gateway_order_id' => 'mln_ord_fail_audit',
            'gateway_payment_id' => 'cf_pay_fail_audit',
            'idempotency_key' => 'idem_fail_audit',
            'amount_minor' => 150000,
            'currency' => 'INR',
            'status' => PaymentStatus::Created,
        ]);

        [$payFailRaw, $payFailSig, $payFailTs] = $signCashfreeWebhook([
            'type' => 'PAYMENT_FAILED_WEBHOOK',
            'event_time' => now()->toIso8601String(),
            'data' => [
                'order' => ['order_id' => 'mln_ord_fail_audit', 'order_amount' => 1500.00, 'order_currency' => 'INR'],
                'payment' => [
                    'cf_payment_id' => 'cf_pay_fail_audit',
                    'payment_status' => 'FAILED',
                    'payment_message' => 'Insufficient funds',
                ],
            ],
        ]);
        $webhookProcessor->execute($payFailRaw, $payFailSig, $payFailTs, 'evt_pay_fail_1');

        $this->assertDeliveryExists($customer, 'customer.payment.failed.email', $reservation->booking_reference);

        // 4. Settlement approved & Cashfree Easy Split settlement webhooks (completed + failed)
        $financialProfile = OwnerFinancialProfile::create([
            'owner_id' => $owner->id,
            'legal_business_name' => 'Sri Sai Hospitality',
            'pan_number' => 'ABCDE1234F',
            'cashfree_vendor_id' => 'mln_vdr_audit_1',
        ]);

        $settlement = PartnerSettlement::create([
            'settlement_reference' => 'SET-AUDIT-0001',
            'owner_id' => $owner->id,
            'owner_financial_profile_id' => $financialProfile->id,
            'period_start' => now()->subDays(7)->toDateString(),
            'period_end' => now()->subDay()->toDateString(),
            'currency' => 'INR',
            'gross_booking_value_minor' => 150000,
            'commission_amount_minor' => 15000,
            'net_settlement_amount_minor' => 135000,
            'status' => SettlementStatus::PendingApproval,
        ]);

        $settlement->items()->create([
            'reservation_id' => $reservation->id,
            'reservation_payment_id' => $payment->id,
            'item_type' => SettlementItemType::BookingPayable,
            'gross_amount_minor' => 150000,
            'commission_amount_minor' => 15000,
            'net_payable_minor' => 135000,
        ]);

        app(ApprovePartnerSettlement::class)->execute($settlement, $admin);
        $this->assertDeliveryExists($owner, 'partner.settlement_available.email', 'SET-AUDIT-0001');

        foreach (['SETTLEMENT_SUCCESS' => 'completed', 'SETTLEMENT_FAILED' => 'failed'] as $cfEventType => $eventName) {
            $reference = 'TRN-AUDIT-'.$eventName;
            $providerId = 'cf_split_audit_'.$eventName;
            ProviderTransfer::create([
                'transfer_reference' => $reference,
                'partner_settlement_id' => $settlement->id,
                'reservation_payment_id' => $payment->id,
                'gateway' => 'cashfree',
                'gateway_mode' => 'sandbox',
                'gateway_payment_id' => 'cf_pay_ref_audit',
                'gateway_transfer_id' => $providerId,
                'destination_account_id' => 'mln_vdr_audit_1',
                'amount_minor' => 135000,
                'currency' => 'INR',
                'idempotency_key' => $reference,
                'status' => ProviderTransferStatus::Pending,
            ]);

            [$trfRaw, $trfSig, $trfTs] = $signCashfreeWebhook([
                'type' => $cfEventType,
                'event_time' => now()->toIso8601String(),
                'data' => [
                    'settlement' => [
                        'cf_split_id' => $providerId,
                        'order_id' => 'mln_ord_ref_audit',
                        'settlement_id' => 'cf_set_audit_'.$eventName,
                        'utr' => 'UTR_AUDIT_'.$eventName,
                        'reason' => $eventName === 'failed' ? 'Beneficiary bank rejected payout.' : null,
                    ],
                ],
            ]);
            $webhookProcessor->execute($trfRaw, $trfSig, $trfTs, 'evt_transfer_'.$eventName);
            $this->assertDeliveryExists($owner, 'partner.transfer_'.$eventName.'.email', 'SET-AUDIT-0001');
        }
    }

    public function test_protection_support_rewards_reminders_and_security_alerts_dispatch_correctly(): void
    {
        Mail::fake();
        Config::set('malon.notifications.enabled', true);
        Config::set('malon.notifications.channels.email.enabled', true);
        Config::set('malon.notifications.channels.in_app.enabled', true);

        $owner = $this->createPartner('+919800000301');
        $referrer = $this->createCustomer('+919800000302');
        $customer = $this->createCustomer('+919800000303');
        $admin = $this->createAdminUser(AdminRole::SuperAdmin->value);
        $property = $this->createBookableProperty($owner);
        $roomType = $this->createBookableRoomType($property);

        $reservation = Reservation::factory()->create([
            'user_id' => $customer->id,
            'property_id' => $property->id,
            'property_room_type_id' => $roomType->id,
            'status' => ReservationStatus::Confirmed,
            'check_in_date' => CarbonImmutable::now('Asia/Kolkata')->subDays(2),
            'checkout_date' => CarbonImmutable::now('Asia/Kolkata')->subDay(),
            'checked_in_at' => now()->subDays(2),
            'checked_out_at' => now()->subDay(),
            'total_amount_minor' => 250000,
            'points_awarded_potential' => 50,
        ]);

        // 1. Protection case lifecycle
        $case = app(CreateProtectionCase::class)->execute($reservation, $customer, [
            'category' => CaseCategory::SafetyConcern->value,
            'description' => 'Urgent safety and cleanliness issue upon arrival at property.',
        ]);

        $this->assertDeliveryExists($customer, 'customer.grievance.acknowledged.email', $case->case_reference);
        $this->assertDeliveryExists($admin, 'admin.urgent_case.email', $case->case_reference);

        app(AddCaseMessage::class)->execute($case, $admin, [
            'message' => 'We are coordinating immediate housekeeping resolution.',
            'is_internal_note' => false,
        ]);
        $this->assertDeliveryExists($customer, 'customer.grievance.status_updated.email', $case->case_reference);

        app(UpdateCaseStatus::class)->execute($case, $admin, [
            'status' => CaseStatus::Resolved->value,
            'resolution_summary' => 'Deep cleaning completed and guest satisfied.',
        ]);
        $this->assertDeliveryExists($customer, 'customer.grievance.resolved.email', $case->case_reference);

        // 2. Support ticket creation and admin response
        $this->actingAs($customer, 'web')
            ->post(route('support.tickets.store'), [
                'subject' => 'Need early check-in confirmation',
                'category' => 'checkin_arrival',
                'priority' => 'standard',
                'reservation_id' => $reservation->id,
                'message' => 'Can I arrive at 07:00 IST tomorrow?',
            ])->assertRedirect();

        /** @var SupportTicket $ticket */
        $ticket = SupportTicket::query()->where('user_id', $customer->id)->latest('id')->firstOrFail();

        $this->assertDeliveryExists($customer, 'customer.support.request_received.email', $ticket->ticket_reference);

        $this->actingAs($admin, 'admin')
            ->post(route('admin.support.customers.messages.store', $ticket), [
                'message' => 'Confirmed 07:00 IST early check-in with the host.',
                'is_internal_note' => false,
            ])->assertRedirect();

        $this->assertDeliveryExists($customer, 'customer.support.status_updated.email', $ticket->ticket_reference);

        // 3. Referral attribution, referral credit, pending booking points activation & expiring points reminder
        $referralService = app(ReferralService::class);
        $profile = $referralService->getOrCreateProfile($referrer);
        $referral = $referralService->attributeReferral($customer, $profile->referral_code);
        $this->assertNotNull($referral);

        $this->assertDeliveryExists($referrer, 'customer.rewards.referral_attributed.email');

        $this->createCapturedPayment($reservation);
        $referralService->qualifyReferralOnCompletedStay($reservation);
        $this->assertDeliveryExists($referrer, 'customer.rewards.referral_points_credited.email');

        $pointsService = app(LoyaltyPointsService::class);
        $pointsService->recordPendingBookingPoints($customer, $reservation, 50);
        $pointsService->activatePendingPoints($reservation);
        $this->assertDeliveryExists($customer, 'customer.rewards.points_credited.email', $reservation->booking_reference);

        CustomerPointsLedger::create([
            'user_id' => $referrer->id,
            'transaction_type' => PointsTransactionType::ReferralBonusReferrer,
            'status' => PointsTransactionStatus::Available,
            'points' => 250,
            'inr_equivalent_minor' => 25000,
            'running_balance_after' => 250,
            'reference_type' => User::class,
            'reference_id' => $referrer->id,
            'idempotency_key' => 'pts-exp-test-'.$referrer->id,
            'expires_at' => CarbonImmutable::now('Asia/Kolkata')->addDays(10),
            'points_remaining' => 250,
        ]);

        $upcoming = Reservation::factory()->create([
            'user_id' => $customer->id,
            'property_id' => $property->id,
            'property_room_type_id' => $roomType->id,
            'status' => ReservationStatus::Confirmed,
            'check_in_date' => CarbonImmutable::now('Asia/Kolkata')->addDay(),
            'checkout_date' => CarbonImmutable::now('Asia/Kolkata')->addDays(2),
        ]);

        $this->artisan('malon:send-notification-reminders')->assertSuccessful();

        $this->assertDeliveryExists($customer, 'customer.reservation.upcoming_stay.email', $upcoming->booking_reference);
        $this->assertDeliveryExists($owner, 'partner.upcoming_checkin.email', $upcoming->booking_reference);
        $this->assertDeliveryExists($referrer, 'customer.rewards.points_expiring.email');

        // 4. Customer password change security alert & Admin recovery code regeneration alert
        $this->actingAs($customer, 'web')
            ->put(route('user-password.update'), [
                'current_password' => 'password',
                'password' => 'NewSecurePass#2026',
                'password_confirmation' => 'NewSecurePass#2026',
            ])->assertRedirect();

        $this->assertDeliveryExists($customer, 'customer.auth.security_alert.email');

        app(ManageAdminTwoFactor::class)->regenerateRecoveryCodes($admin);
        $this->assertDeliveryExists($admin, 'admin.security_alert.email');
    }

    public function test_read_status_synchronizes_between_web_and_api_with_cross_portal_isolation(): void
    {
        Config::set('malon.notifications.enabled', true);
        Config::set('malon.notifications.channels.in_app.enabled', true);
        Config::set('malon.notifications.channels.email.enabled', false);

        $customer = $this->createCustomer('+919800000401');
        $owner = $this->createPartner('+919800000402');

        $dispatcher = app(NotificationDispatcher::class);
        $customerDeliveries = $dispatcher->dispatch(
            eventType: 'support.request_received',
            recipients: $customer,
            variables: [
                'customer_name' => $customer->name,
                'ticket_reference' => 'TKT-SYNC-001',
                'subject' => 'Sync test',
                'created_at' => '17 Nov 2026, 12:00 IST',
                'action_url' => 'https://malonstays.com/support/tickets/TKT-SYNC-001',
            ],
            idempotencySeed: 'sync_cust_1'
        );

        /** @var NotificationDelivery $custDelivery */
        $custDelivery = $customerDeliveries[0]->fresh();
        $this->assertNotNull($custDelivery->provider_message_id);

        // Cross-portal isolation: Owner cannot mark Customer delivery via Partner API
        Sanctum::actingAs($owner, ['partner']);
        $this->postJson(route('api.v1.owner.notifications.read', $custDelivery->id))
            ->assertNotFound();

        // Mark read via Web controller -> synchronizes NotificationDelivery::read_at
        $this->actingAs($customer, 'web')
            ->postJson(route('notifications.mark-read', $custDelivery->provider_message_id))
            ->assertOk();

        $this->assertNotNull($custDelivery->fresh()?->read_at);

        // Second customer notification marked read via API -> synchronizes notifications.read_at
        $customerDeliveries2 = $dispatcher->dispatch(
            eventType: 'support.request_received',
            recipients: $customer,
            variables: [
                'customer_name' => $customer->name,
                'ticket_reference' => 'TKT-SYNC-002',
                'subject' => 'Sync test 2',
                'created_at' => '17 Nov 2026, 12:05 IST',
                'action_url' => 'https://malonstays.com/support/tickets/TKT-SYNC-002',
            ],
            idempotencySeed: 'sync_cust_2'
        );

        /** @var NotificationDelivery $custDelivery2 */
        $custDelivery2 = $customerDeliveries2[0]->fresh();
        Sanctum::actingAs($customer, ['customer']);
        $this->postJson(route('api.v1.customer.notifications.read', $custDelivery2->id))
            ->assertOk();

        $this->assertNotNull(
            $customer->notifications()->where('id', $custDelivery2->provider_message_id)->first()?->read_at
        );
    }

    public function test_read_sync_never_affects_email_or_push_deliveries_and_preserves_original_timestamps(): void
    {
        Mail::fake();
        Config::set('malon.notifications.enabled', true);
        Config::set('malon.notifications.channels.in_app.enabled', true);
        Config::set('malon.notifications.channels.email.enabled', true);

        $customer = $this->createCustomer('+919800000501');
        $dispatcher = app(NotificationDispatcher::class);

        $deliveries = $dispatcher->dispatch(
            eventType: 'support.request_received',
            recipients: $customer,
            variables: [
                'customer_name' => $customer->name,
                'ticket_reference' => 'TKT-CHAN-ISO-1',
                'subject' => 'Channel isolation check',
                'created_at' => '17 Nov 2026, 12:15 IST',
                'action_url' => 'https://malonstays.com/support/tickets/TKT-CHAN-ISO-1',
            ],
            idempotencySeed: 'chan_iso_1'
        );

        /** @var NotificationDelivery $inApp */
        $inApp = collect($deliveries)->firstWhere('channel', NotificationChannel::InApp);
        /** @var NotificationDelivery $email */
        $email = collect($deliveries)->firstWhere('channel', NotificationChannel::Email);
        $this->assertNotNull($inApp);
        $this->assertNotNull($email);

        Sanctum::actingAs($customer, ['customer']);

        // Attempting to mark an Email delivery read via the In-App API endpoint must be rejected (404)
        $this->postJson(route('api.v1.customer.notifications.read', $email->id))->assertNotFound();
        $this->assertNull($email->fresh()?->read_at);

        // Marking the In-App notification read syncs DB notification without touching Email or Push rows
        $this->postJson(route('api.v1.customer.notifications.read', $inApp->id))->assertOk();

        $inApp->refresh();
        $firstReadAt = $inApp->read_at;
        $this->assertNotNull($firstReadAt);
        $this->assertNotNull($inApp->provider_message_id);
        $this->assertNull($email->fresh()?->read_at);

        // Re-marking read via Web preserves original timestamp without looping
        $this->travel(5)->minutes();
        $this->actingAs($customer, 'web')
            ->postJson(route('notifications.mark-read', $inApp->provider_message_id))
            ->assertOk();

        $this->assertSame($firstReadAt->toDateTimeString(), $inApp->fresh()?->read_at?->toDateTimeString());
        $this->assertNull($email->fresh()?->read_at);
    }

    public function test_template_render_validates_required_variables_uses_optional_fallbacks_and_enforces_semantic_aliases(): void
    {
        $registry = app(NotificationTemplateRegistry::class);

        // 1. Missing required variables are recorded as sanitized errors and NOT silently stripped
        $otpTemplate = $registry->get('customer.auth.login_otp.email');
        $this->assertNotNull($otpTemplate);
        $invalid = $otpTemplate->render([
            'customer_name' => 'Rahul Sharma',
            'expires_at' => '10 minutes',
            // otp_code intentionally omitted
        ]);

        $this->assertFalse($invalid['is_valid']);
        $this->assertSame(['otp_code'], $invalid['missing_variables']);
        $this->assertStringContainsString("Missing required template variable 'otp_code'", $invalid['validation_errors'][0]);
        $this->assertStringContainsString('{otp_code}', $invalid['body']);

        // 2. Job failure records sanitized validation error on delivery without sending broken email
        Mail::fake();
        Config::set('malon.notifications.enabled', true);
        Config::set('malon.notifications.channels.email.enabled', true);
        $customer = $this->createCustomer('+919800000502');

        $badDelivery = NotificationDelivery::create([
            'event_id' => 'evt_missing_vars_1',
            'idempotency_key' => 'missing_vars_'.uniqid(),
            'notifiable_type' => $customer->getMorphClass(),
            'notifiable_id' => $customer->id,
            'channel' => NotificationChannel::Email,
            'category' => 'essential_transactional',
            'template_code' => 'customer.auth.login_otp.email',
            'recipient_destination' => $customer->email,
            'status' => NotificationDeliveryStatus::Queued,
            'payload' => ['customer_name' => $customer->name, 'expires_at' => '10 minutes'],
        ]);

        app()->call([new SendNotificationDeliveryJob($badDelivery), 'handle']);
        Mail::assertNothingSent();
        $badDelivery->refresh();
        $this->assertSame(NotificationDeliveryStatus::Failed, $badDelivery->status);
        $this->assertSame('TEMPLATE_VARIABLE_MISSING', $badDelivery->error_code);
        $this->assertStringContainsString('otp_code', (string) $badDelivery->error_description);

        // 3. Optional variable uses explicit fallback cleanly
        $verifyTemplate = $registry->get('customer.auth.account_verification.email');
        $this->assertNotNull($verifyTemplate);
        $verifyRendered = $verifyTemplate->render([
            'customer_name' => 'Rahul Sharma',
            'action_url' => 'https://malonstays.com/verify/signed',
            // expires_at omitted -> optional fallback '60 minutes'
        ]);
        $this->assertTrue($verifyRendered['is_valid']);
        $this->assertStringContainsString('60 minutes', $verifyRendered['body']);

        // 4. Legacy aliases tested independently & semantically bounded
        $confirmedEmail = $registry->get('customer.reservation.confirmed.email');
        $this->assertNotNull($confirmedEmail);
        $bookingAliasRendered = $confirmedEmail->render([
            'customer_name' => 'Rahul',
            'reservation_code' => 'TIJ-ALIAS-1',
            'property_name' => 'Sai Nilayam',
            'room_type' => 'Deluxe',
            'check_in_date' => '10 Dec 2026',
            'check_out_date' => '12 Dec 2026',
            'check_in_time' => '09:00 IST',
            'checkout_time' => '08:00 IST',
            'total_price' => '₹3,000.00',
            'action_url' => 'https://malonstays.com/reservations/1',
        ]);
        $this->assertTrue($bookingAliasRendered['is_valid']);
        $this->assertSame('TIJ-ALIAS-1', $bookingAliasRendered['safe_variables']['booking_reference']);
        $this->assertStringContainsString('TIJ-ALIAS-1', (string) $bookingAliasRendered['subject']);
        $this->assertStringContainsString('12 Dec 2026', $bookingAliasRendered['body']);
        $this->assertStringContainsString('₹3,000.00', $bookingAliasRendered['body']);

        // Semantic guard: refund_amount must NOT alias to booking amount, and total_price must NOT alias to refund amount
        $refundEmail = $registry->get('customer.refund.completed.email');
        $this->assertNotNull($refundEmail);
        $semanticViolation = $refundEmail->render([
            'customer_name' => 'Rahul',
            'booking_reference' => 'TIJ-REF-SEM',
            'total_price' => '₹9,999.00', // wrong variable for refund!
            'refund_reference' => 'rfnd_sem_1',
            'completed_at' => '17 Nov 2026',
            'action_url' => 'https://malonstays.com/reservations/1',
        ]);
        $this->assertFalse($semanticViolation['is_valid']);
        $this->assertSame(['amount'], $semanticViolation['missing_variables']);

        $partnerEmail = $registry->get('partner.reservation_confirmed.email');
        $this->assertNotNull($partnerEmail);
        $partnerRendered = $partnerEmail->render([
            'partner_name' => 'Sita Ram',
            'reservation_code' => 'TIJ-PTR-ALIAS',
            'property_name' => 'Sri Home',
            'room_type' => 'AC Single',
            'check_in_date' => '10 Dec 2026',
            'check_out_date' => '11 Dec 2026',
            'guest_count' => '1',
            'total_price' => '₹1,200.00',
            'action_url' => 'https://malonstays.com/owner/reservations/1',
        ]);
        $this->assertTrue($partnerRendered['is_valid']);
        $this->assertStringContainsString('Sita Ram', $partnerRendered['body']);
    }

    public function test_failure_alert_recursion_is_prevented_and_deduplicated(): void
    {
        $admin = $this->createAdminUser(AdminRole::SuperAdmin->value);
        $customer = $this->createCustomer('+919800000503');
        Config::set('malon.notifications.enabled', true);
        Config::set('malon.notifications.channels.email.enabled', true);
        Config::set('malon.notifications.channels.in_app.enabled', true);

        Mail::shouldReceive('to')->andThrow(new RuntimeException('SMTP connection refused on port 465'));

        $delivery1 = NotificationDelivery::create([
            'event_id' => 'evt_fail_guard_1',
            'idempotency_key' => 'fail_guard_1_'.uniqid(),
            'notifiable_type' => $customer->getMorphClass(),
            'notifiable_id' => $customer->id,
            'channel' => NotificationChannel::Email,
            'category' => 'essential_transactional',
            'template_code' => 'customer.reservation.confirmed.email',
            'recipient_destination' => $customer->email,
            'status' => NotificationDeliveryStatus::Queued,
            'payload' => ['action_url' => 'https://malonstays.com'],
        ]);

        // Even under sync queue where the failure alert email itself attempts to send via broken Mail facade and fails,
        // recursion guard + hourly idempotency prevent secondary failure alerts
        app(EmailNotificationChannel::class)->send($delivery1, [
            'title' => 'Confirmed',
            'body' => 'Body',
            'subject' => 'Subject',
        ]);

        $failureAlerts = NotificationDelivery::query()
            ->where('template_code', 'admin.notification_provider_failure.email')
            ->get();

        $this->assertCount(1, $failureAlerts);
        $this->assertSame($admin->id, $failureAlerts->first()?->notifiable_id);
        $this->assertSame(NotificationDeliveryStatus::Failed, $failureAlerts->first()?->status);

        // Sending a second unrelated failing email in the same hour deduplicates and emits zero new failure alerts
        $delivery2 = NotificationDelivery::create([
            'event_id' => 'evt_fail_guard_2',
            'idempotency_key' => 'fail_guard_2_'.uniqid(),
            'notifiable_type' => $customer->getMorphClass(),
            'notifiable_id' => $customer->id,
            'channel' => NotificationChannel::Email,
            'category' => 'essential_transactional',
            'template_code' => 'customer.payment.captured.email',
            'recipient_destination' => $customer->email,
            'status' => NotificationDeliveryStatus::Queued,
            'payload' => ['action_url' => 'https://malonstays.com'],
        ]);

        app(EmailNotificationChannel::class)->send($delivery2, [
            'title' => 'Captured',
            'body' => 'Body',
            'subject' => 'Subject',
        ]);

        $this->assertSame(
            1,
            NotificationDelivery::query()->where('template_code', 'admin.notification_provider_failure.email')->count()
        );
    }

    public function test_queue_routing_assigns_high_priority_and_standard_queues_before_worker_execution(): void
    {
        Config::set('queue.default', 'database');
        Config::set('malon.notifications.enabled', true);
        Config::set('malon.notifications.channels.in_app.enabled', true);
        Config::set('malon.notifications.channels.email.enabled', true);

        $customer = $this->createCustomer('+919800000504');
        $dispatcher = app(NotificationDispatcher::class);
        $sampleVars = $this->completeSampleVariables();

        // High-priority event families: auth., security, payment, refund, urgent
        $highEvents = [
            'auth.security_alert',
            'payment.captured',
            'refund.completed',
            'admin.customer_protection_urgent',
        ];

        $admin = $this->createAdminUser(AdminRole::SuperAdmin->value);

        foreach ($highEvents as $ev) {
            if ($ev === 'admin.customer_protection_urgent') {
                $dispatcher->dispatchToAdmins($ev, $sampleVars, idempotencySeed: 'q_'.$ev);
            } else {
                $dispatcher->dispatch($ev, $customer, $sampleVars, idempotencySeed: 'q_'.$ev);
            }
        }

        // Standard operational event (should enter 'notifications')
        $dispatcher->dispatch('review.invitation', $customer, $sampleVars, idempotencySeed: 'q_review');

        $jobs = DB::table('jobs')->get(['queue', 'payload']);
        $highQueueName = (string) config('malon.notifications.high_priority_queue', 'notifications_high');
        $stdQueueName = (string) config('malon.notifications.queue', 'notifications');

        $this->assertGreaterThan(0, $jobs->where('queue', $highQueueName)->count());
        $this->assertGreaterThan(0, $jobs->where('queue', $stdQueueName)->count());

        foreach ($jobs as $jobRow) {
            if (str_contains((string) $jobRow->payload, 'review.invitation')) {
                $this->assertSame($stdQueueName, $jobRow->queue);
            }
            if (
                str_contains((string) $jobRow->payload, 'auth.security_alert')
                || str_contains((string) $jobRow->payload, 'payment.captured')
                || str_contains((string) $jobRow->payload, 'refund.completed')
                || str_contains((string) $jobRow->payload, 'admin.urgent_case')
            ) {
                $this->assertSame($highQueueName, $jobRow->queue);
            }
        }
    }

    public function test_points_redeemed_notification_only_fires_after_actual_points_ledger_commit(): void
    {
        Mail::fake();
        Config::set('malon.notifications.enabled', true);
        Config::set('malon.notifications.channels.email.enabled', true);
        Config::set('malon.notifications.channels.in_app.enabled', true);

        $owner = $this->createPartner('+919800000505');
        $customer = $this->createCustomer('+919800000506');
        $property = $this->createBookableProperty($owner);
        $roomType = $this->createBookableRoomType($property);
        $this->createActiveRoom($property, $roomType);

        $reservation = Reservation::factory()->create([
            'user_id' => $customer->id,
            'property_id' => $property->id,
            'property_room_type_id' => $roomType->id,
            'status' => ReservationStatus::AwaitingPayment,
            'total_amount_minor' => 200000,
            'points_redeemed' => 100,
            'points_discount_minor' => 10000,
        ]);

        // Hold exists WITHOUT reserved balance in wallet -> commitHold() throws inside confirmPaid()
        PointsReservationHold::create([
            'user_id' => $customer->id,
            'reservation_id' => $reservation->id,
            'hold_reference' => 'HOLD-FAIL-'.$reservation->id,
            'points_held' => 100,
            'inr_discount_minor' => 10000,
            'expires_at' => now()->addMinutes(15),
            'status' => 'active',
        ]);

        $payment = ReservationPayment::create([
            'reservation_id' => $reservation->id,
            'user_id' => $customer->id,
            'gateway' => 'razorpay',
            'gateway_order_id' => 'order_commit_chk',
            'gateway_payment_id' => 'pay_commit_chk',
            'idempotency_key' => 'idem_commit_chk',
            'amount_minor' => 200000,
            'currency' => 'INR',
            'status' => PaymentStatus::Captured,
            'captured_at' => now(),
        ]);

        app(ReservationLifecycle::class)->confirmPaid($reservation, $payment);

        // Reservation confirmed and payment captured notifications fired,
        // BUT rewards.points_redeemed MUST NOT fire when points ledger commit failed
        $this->assertDeliveryExists($customer, 'customer.reservation.confirmed.email', $reservation->booking_reference);
        $this->assertDatabaseMissing('notification_deliveries', [
            'template_code' => 'customer.rewards.points_redeemed.email',
            'related_reference' => $reservation->booking_reference,
        ]);
    }

    public function test_sms_and_whatsapp_are_enforced_disabled_at_config_dispatch_and_channel_levels(): void
    {
        Http::fake();
        Config::set('malon.notifications.enabled', true);
        Config::set('malon.notifications.channels.sms.enabled', false);
        Config::set('malon.notifications.channels.whatsapp.enabled', false);
        Config::set('malon.notifications.channels.email.enabled', true);
        Config::set('malon.notifications.channels.in_app.enabled', true);
        Mail::fake();

        $customer = $this->createCustomer('+919876543210');
        $this->optInWhatsApp($customer);

        // 1. Dispatch while disabled: Email & InApp succeed; SMS & WhatsApp suppressed and never block
        $sample = $this->completeSampleVariables();
        $deliveries = app(NotificationDispatcher::class)->dispatch(
            eventType: 'reservation.confirmed',
            recipients: $customer,
            variables: $sample,
            idempotencySeed: 'sms_wa_disabled_chk'
        );

        $smsDelivery = collect($deliveries)->firstWhere('channel', NotificationChannel::Sms);
        $waDelivery = collect($deliveries)->firstWhere('channel', NotificationChannel::WhatsApp);
        $emailDelivery = collect($deliveries)->firstWhere('channel', NotificationChannel::Email);

        $this->assertSame(NotificationDeliveryStatus::Suppressed, $smsDelivery?->status);
        $this->assertSame(NotificationDeliveryStatus::Suppressed, $waDelivery?->status);
        $this->assertSame(NotificationDeliveryStatus::Delivered, $emailDelivery?->fresh()?->status);

        // 2. Direct channel execution guard: SmsGatewayManager & WhatsAppCloudApiChannel refuse execution when disabled
        $registry = app(NotificationTemplateRegistry::class);
        $smsTpl = $registry->get('customer.reservation.submitted.sms');
        $waTpl = $registry->get('customer.reservation.submitted.whatsapp');
        $this->assertNotNull($smsTpl);
        $this->assertNotNull($waTpl);

        app(SmsGatewayManager::class)->send($smsDelivery, $smsTpl, [
            'title' => 'T', 'body' => 'B', 'subject' => null, 'safe_variables' => [],
        ]);
        app(WhatsAppCloudApiChannel::class)->send($waDelivery, $waTpl, [
            'title' => 'T', 'body' => 'B', 'subject' => null, 'safe_variables' => [],
        ]);

        $this->assertSame('CHANNEL_DISABLED', $smsDelivery->fresh()?->error_code);
        $this->assertSame('CHANNEL_DISABLED', $waDelivery->fresh()?->error_code);
        Http::assertNothingSent();
    }
}
