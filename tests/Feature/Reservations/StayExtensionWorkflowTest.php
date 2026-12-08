<?php

declare(strict_types=1);

namespace Tests\Feature\Reservations;

use App\Actions\Financial\ApprovePartnerSettlement;
use App\Actions\Financial\CreatePartnerSettlement;
use App\Actions\Financial\ReleasePartnerSettlement;
use App\Actions\Owner\Properties\DeleteOrDeactivateRoomType;
use App\Actions\Owner\Properties\SavePropertyRoomType;
use App\Actions\Owner\Properties\TogglePropertyOperationalStatus;
use App\Actions\Payments\InitiateAdminRefund;
use App\Actions\Payments\InitiateExtensionPaymentOrder;
use App\Actions\Payments\ReconcileExpiredExtensions;
use App\Actions\Payments\VerifyExtensionCheckoutPayment;
use App\Actions\Protection\CreateRelocationOffer;
use App\Actions\Protection\ProcessRelocationDecision;
use App\Actions\Reservations\CreateStayExtension;
use App\Actions\Reservations\ReservationLifecycle;
use App\Contracts\PaymentGateway;
use App\Enums\AdminRole;
use App\Enums\FinancialOnboardingStatus;
use App\Enums\LinkedAccountStatus;
use App\Enums\PaymentPurpose;
use App\Enums\PaymentStatus;
use App\Enums\PropertyAvailabilityBlockScope;
use App\Enums\PropertyAvailabilityBlockStatus;
use App\Enums\PropertyOperationalStatus;
use App\Enums\PropertyRoomTypeMode;
use App\Enums\RefundStatus;
use App\Enums\ReservationExtensionStatus;
use App\Enums\ReservationFulfillmentStatus;
use App\Enums\ReservationQuantityBasis;
use App\Enums\ReservationRateUnit;
use App\Enums\ReservationStatus;
use App\Enums\SettlementItemType;
use App\Enums\SettlementStatus;
use App\Models\Admin;
use App\Models\CustomerProtectionCase;
use App\Models\Owner;
use App\Models\OwnerFinancialProfile;
use App\Models\Property;
use App\Models\PropertyAvailabilityBlock;
use App\Models\PropertyRoom;
use App\Models\PropertyRoomType;
use App\Models\Reservation;
use App\Models\ReservationPayment;
use App\Models\ReservationRoomAllocation;
use App\Models\User;
use App\Services\Admin\AdminDashboardMetricsService;
use App\Services\Admin\AdminOperationsQueueService;
use App\Services\Analytics\PartnerAnalyticsService;
use App\Services\Payments\CashfreeEasySplitService;
use App\Services\Payments\CashfreeGateway;
use App\Services\Protection\RelocationMatchingService;
use App\Services\ReservationAvailabilityService;
use App\Services\Reservations\ReservationFulfillmentService;
use App\Services\Reservations\StayExtensionEligibilityService;
use App\Services\Reservations\StayExtensionQuoteService;
use App\Services\Reviews\ReviewEligibilityService;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Request as HttpClientRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use Tests\Support\ReservationTestHelpers;
use Tests\TestCase;

class StayExtensionWorkflowTest extends TestCase
{
    use ReservationTestHelpers;

    private bool $cashfreeHttpFakeRegistered = false;

    private string $mockPaymentIdHint = '';

    private int $mockAmountMinorHint = 0;

    private string $mockCurrencyHint = 'INR';

    private bool $mockRejectFirstOrder = false;

    /** @var array<string, string> */
    private array $mockPaymentIdsByOrder = [];

    private string $keyId = 'cf_test_cg08_key';

    private string $keySecret = 'cf_secret_cg08_key_123';

    private string $webhookSecret = 'cf_secret_cg08_key_123';

    protected function setUp(): void
    {
        parent::setUp();

        $this->assertSame('sqlite', DB::getDriverName());
        $this->assertSame(':memory:', DB::getDatabaseName());
        $this->artisan('migrate', ['--force' => true])->assertSuccessful();

        config([
            'cashfree.enabled' => true,
            'cashfree.mode' => 'sandbox',
            'cashfree.live_enabled' => false,
            'cashfree.client_id' => $this->keyId,
            'cashfree.client_secret' => $this->keySecret,
            'cashfree.api_version' => '2026-01-01',
            'cashfree.easy_split.enabled' => true,
            'malon.payments.live_enabled' => false,
            'malon.settlements.enabled' => false,
        ]);

        $this->app->forgetInstance(PaymentGateway::class);
        $this->app->forgetInstance(CashfreeGateway::class);
        $this->app->forgetInstance(CashfreeEasySplitService::class);
    }

    /**
     * @return array{owner: Owner, property: Property, roomType: PropertyRoomType, room: PropertyRoom, customer: User, reservation: Reservation}
     */
    private function createExtendedCandidateStay(
        string $checkInOffsetDays = '+1',
        string $durationType = 'daily',
        int $durationQty = 2,
        bool $allocated = true,
        PropertyRoomTypeMode $mode = PropertyRoomTypeMode::Private,
        int $maxGuests = 1,
        int $quantity = 1,
    ): array {
        $owner = $this->createActiveOwner();
        $property = $this->createBookableProperty($owner);
        $roomType = $this->createBookableRoomType(
            $property,
            name: $mode === PropertyRoomTypeMode::Shared ? 'Twin Sharing Dorm' : 'Private Comfort Room',
            mode: $mode,
            maxGuests: $maxGuests,
            dailyRate: 120000,
            weeklyRate: 770000,
            monthlyRate: 3000000,
        );
        $room = $this->createActiveRoom($property, $roomType, '201');
        $customer = $this->createCustomerUser();

        $tz = 'Asia/Kolkata';
        $daysDelta = (int) $checkInOffsetDays;
        $checkIn = $daysDelta >= 0
            ? CarbonImmutable::now($tz)->addDays($daysDelta)->toDateString()
            : CarbonImmutable::now($tz)->subDays(abs($daysDelta))->toDateString();

        $nights = match ($durationType) {
            'weekly' => 7 * $durationQty,
            'monthly' => 30 * $durationQty,
            default => $durationQty,
        };
        $checkout = CarbonImmutable::parse($checkIn, $tz)->addDays($nights)->toDateString();

        $reservation = Reservation::factory()->confirmed()->create([
            'property_id' => $property->id,
            'property_room_type_id' => $roomType->id,
            'user_id' => $customer->id,
            'status' => ReservationStatus::Confirmed,
            'fulfillment_status' => ReservationFulfillmentStatus::AwaitingArrival,
            'check_in_date' => $checkIn,
            'checkout_date' => $checkout,
            'effective_checkout_date' => null,
            'duration_type' => $durationType,
            'duration_quantity' => $durationQty,
            'total_stay_days' => $nights,
            'quantity' => $quantity,
            'guest_count' => $quantity,
            'unit_rate_minor' => 120000,
            'original_amount_minor' => 240000,
            'total_amount_minor' => 240000,
            'commission_rate_bps' => 1000,
            'commission_amount_minor' => 24000,
            'commission_tax_amount_minor' => 4320,
            'net_partner_payable_minor' => 211680,
            'snapshot_food_provided' => true,
            'snapshot_breakfast_included' => true,
            'snapshot_lunch_included' => true,
            'snapshot_dinner_included' => true,
        ]);

        $this->createCapturedPayment($reservation);

        if ($allocated) {
            ReservationRoomAllocation::query()->create([
                'reservation_id' => $reservation->id,
                'property_room_id' => $room->id,
                'allocated_quantity' => $quantity,
            ]);
        }

        return [
            'owner' => $owner,
            'property' => $property,
            'roomType' => $roomType,
            'room' => $room,
            'customer' => $customer,
            'reservation' => $reservation->fresh(),
        ];
    }

    private function fakeRazorpayCheckout(
        string $orderId = '',
        string $paymentId = '',
        int $amountMinor = 0,
        string $currency = 'INR',
        bool $rejectFirstOrder = false,
    ): void {
        $this->mockPaymentIdHint = $paymentId;
        $this->mockAmountMinorHint = $amountMinor;
        $this->mockCurrencyHint = $currency;
        $this->mockRejectFirstOrder = $rejectFirstOrder;

        if ($orderId !== '' && $paymentId !== '') {
            $this->mockPaymentIdsByOrder[$orderId] = $paymentId;
        }

        if ($this->cashfreeHttpFakeRegistered) {
            return;
        }

        $this->cashfreeHttpFakeRegistered = true;

        Http::fake([
            'https://sandbox.cashfree.com/pg/orders' => function (HttpClientRequest $request) {
                if ($this->mockRejectFirstOrder) {
                    $this->mockRejectFirstOrder = false;

                    return Http::response(['message' => 'Authentication rejected'], 401);
                }

                return Http::response([
                    'order_id' => $request['order_id'],
                    'cf_order_id' => 'cf_ord_'.Str::lower(Str::random(10)),
                    'payment_session_id' => 'session_'.Str::random(10),
                    'order_amount' => $request['order_amount'],
                    'order_currency' => $this->mockCurrencyHint,
                    'order_status' => 'ACTIVE',
                ]);
            },
            'https://sandbox.cashfree.com/pg/easy-split/orders/*/split' => function (HttpClientRequest $request) {
                $orderIdFromUrl = rawurldecode(basename(dirname($request->url())));
                $splitId = 'cf_split_'.Str::random(10);
                $vendorId = $request['split'][0]['vendor_id'] ?? 'mln_vnd_cg08_test';
                $amount = $request['split'][0]['amount'] ?? 0;

                return Http::response([
                    'cf_split_id' => $splitId,
                    'order_id' => $orderIdFromUrl,
                    'status' => 'SUCCESS',
                    'vendors' => [[
                        'vendor_id' => $vendorId,
                        'cf_split_id' => $splitId,
                        'amount' => $amount,
                        'status' => 'SUCCESS',
                    ]],
                ], 200);
            },
            'https://sandbox.cashfree.com/pg/orders/*/refunds' => function (HttpClientRequest $request) {
                $orderIdFromUrl = rawurldecode(basename(dirname($request->url())));
                $record = ReservationPayment::query()
                    ->where('gateway_order_id', $orderIdFromUrl)
                    ->first();

                return Http::response([
                    'refund_id' => $request['refund_id'],
                    'cf_refund_id' => 'cf_rfnd_'.Str::lower(Str::random(10)),
                    'order_id' => $orderIdFromUrl,
                    'cf_payment_id' => $record?->gateway_payment_id ?? 'cf_pay_rec_fix',
                    'refund_amount' => $request['refund_amount'] ?? round(($this->mockAmountMinorHint ?: 120000) / 100, 2),
                    'refund_currency' => $this->mockCurrencyHint,
                    'refund_status' => 'SUCCESS',
                ], 200);
            },
            'https://sandbox.cashfree.com/pg/orders/*/payments' => function (HttpClientRequest $request) {
                $orderIdFromUrl = rawurldecode(basename(dirname($request->url())));
                $record = ReservationPayment::query()
                    ->where('gateway_order_id', $orderIdFromUrl)
                    ->first()
                    ?? ReservationPayment::query()
                        ->where('payment_purpose', PaymentPurpose::StayExtension->value)
                        ->latest('id')
                        ->first();

                if ($record !== null && filled($record->gateway_payment_id)) {
                    $resolvedPaymentId = (string) $record->gateway_payment_id;
                } elseif (isset($this->mockPaymentIdsByOrder[$orderIdFromUrl])) {
                    $resolvedPaymentId = $this->mockPaymentIdsByOrder[$orderIdFromUrl];
                } elseif ($this->mockPaymentIdHint !== '' && ! in_array($this->mockPaymentIdHint, $this->mockPaymentIdsByOrder, true)) {
                    $resolvedPaymentId = $this->mockPaymentIdHint;
                    $this->mockPaymentIdsByOrder[$orderIdFromUrl] = $resolvedPaymentId;
                } else {
                    $resolvedPaymentId = 'cf_pay_'.substr(hash('sha256', $orderIdFromUrl.'|'.count($this->mockPaymentIdsByOrder)), 0, 12);
                    $this->mockPaymentIdsByOrder[$orderIdFromUrl] = $resolvedPaymentId;
                }

                $resolvedAmount = $record?->amount_minor ?? ($this->mockAmountMinorHint ?: 120000);

                return Http::response([[
                    'cf_payment_id' => $resolvedPaymentId,
                    'order_id' => $orderIdFromUrl,
                    'payment_amount' => round($resolvedAmount / 100, 2),
                    'payment_currency' => $this->mockCurrencyHint,
                    'payment_status' => 'SUCCESS',
                    'payment_group' => 'upi',
                ]], 200);
            },
            'https://sandbox.cashfree.com/pg/orders/*' => function (HttpClientRequest $request) {
                $orderIdFromUrl = rawurldecode(basename($request->url()));
                $record = ReservationPayment::query()
                    ->where('gateway_order_id', $orderIdFromUrl)
                    ->first()
                    ?? ReservationPayment::query()
                        ->where('payment_purpose', PaymentPurpose::StayExtension->value)
                        ->latest('id')
                        ->first();
                $resolvedAmount = $record?->amount_minor ?? ($this->mockAmountMinorHint ?: 120000);

                return Http::response([
                    'order_id' => $orderIdFromUrl,
                    'cf_order_id' => 'cf_ord_'.$orderIdFromUrl,
                    'order_amount' => round($resolvedAmount / 100, 2),
                    'order_currency' => $this->mockCurrencyHint,
                    'order_status' => 'PAID',
                ], 200);
            },
        ]);
    }

    public function test_eligibility_matrix_permits_confirmed_active_stays_and_blocks_ineligible_states(): void
    {
        $eligibility = app(StayExtensionEligibilityService::class);
        ['customer' => $customer, 'reservation' => $stay, 'roomType' => $roomType, 'property' => $property] = $this->createExtendedCandidateStay('+1');

        $ok = $eligibility->evaluate($stay, $customer);
        $this->assertTrue($ok['eligible']);
        $this->assertNull($ok['reason_code']);

        // Other customer blocked
        $otherUser = $this->createCustomerUser();
        $wrongOwner = $eligibility->evaluate($stay, $otherUser);
        $this->assertFalse($wrongOwner['eligible']);
        $this->assertSame('unauthorized', $wrongOwner['reason_code']);

        // Awaiting payment blocked
        $awaiting = Reservation::factory()->create([
            'property_id' => $property->id,
            'property_room_type_id' => $roomType->id,
            'user_id' => $customer->id,
            'status' => ReservationStatus::AwaitingPayment,
        ]);
        $this->assertSame('reservation_not_confirmed', $eligibility->evaluate($awaiting, $customer)['reason_code']);

        // Cancelled blocked
        $cancelled = Reservation::factory()->cancelled()->create([
            'property_id' => $property->id,
            'property_room_type_id' => $roomType->id,
            'user_id' => $customer->id,
        ]);
        $this->assertSame('reservation_not_confirmed', $eligibility->evaluate($cancelled, $customer)['reason_code']);

        // Checked out blocked
        $stay->forceFill([
            'checked_in_at' => now()->subDay(),
            'checked_out_at' => now(),
            'fulfillment_status' => ReservationFulfillmentStatus::CheckedOut,
        ])->save();
        $this->assertSame('already_checked_out', $eligibility->evaluate($stay->fresh(), $customer)['reason_code']);

        // Reset checked out -> test NoShow & ReviewRequired
        $stay->forceFill([
            'checked_in_at' => null,
            'checked_out_at' => null,
            'fulfillment_status' => ReservationFulfillmentStatus::NoShow,
            'no_show_reported_at' => now(),
        ])->save();
        $this->assertSame('fulfillment_review_pending', $eligibility->evaluate($stay->fresh(), $customer)['reason_code']);

        // Reset fulfillment -> test Deactivated room type
        $stay->forceFill([
            'fulfillment_status' => ReservationFulfillmentStatus::AwaitingArrival,
            'no_show_reported_at' => null,
        ])->save();
        $roomType->forceFill(['is_active' => false])->save();
        $this->assertFalse($eligibility->evaluate($stay->fresh(), $customer)['eligible']);
    }

    public function test_authoritative_quotes_rejects_client_tampering_and_confirms_chained_extensions_instantly(): void
    {
        ['customer' => $customer, 'reservation' => $stay] = $this->createExtendedCandidateStay('+1');
        $originalCheckout = $stay->checkout_date->toDateString();

        $quoteService = app(StayExtensionQuoteService::class);
        $options = $quoteService->getOptions($stay, $customer);

        $this->assertTrue($options['eligible']);
        $this->assertCount(3, $options['packages']);
        $this->assertSame(120000, $options['packages'][0]['total_amount_minor']); // daily
        $this->assertSame(770000, $options['packages'][1]['total_amount_minor']); // weekly
        $this->assertSame(3000000, $options['packages'][2]['total_amount_minor']); // monthly

        // Client price tampering must fail loudly
        $dailyPkg = $options['packages'][0];
        $tamperRejected = false;
        try {
            app(CreateStayExtension::class)->execute($stay, $customer, [
                'duration_type' => 'daily',
                'submission_token' => (string) Str::uuid(),
                'expected_total_amount_minor' => 1000,
                'quote_hash' => $dailyPkg['quote_hash'],
            ]);
        } catch (ValidationException $e) {
            $tamperRejected = true;
            $this->assertArrayHasKey('expected_total_amount_minor', $e->errors());
        }
        $this->assertTrue($tamperRejected);

        // Tampered hash must also fail
        $hashRejected = false;
        try {
            app(CreateStayExtension::class)->execute($stay, $customer, [
                'duration_type' => 'daily',
                'submission_token' => (string) Str::uuid(),
                'expected_total_amount_minor' => $dailyPkg['total_amount_minor'],
                'quote_hash' => 'forged-hash',
            ]);
        } catch (ValidationException $e) {
            $hashRejected = true;
            $this->assertArrayHasKey('quote_hash', $e->errors());
        }
        $this->assertTrue($hashRejected);

        // 1st instant extension: Daily (+1 day)
        $ext1 = app(CreateStayExtension::class)->execute($stay, $customer, [
            'duration_type' => 'daily',
            'submission_token' => (string) Str::uuid(),
            'expected_total_amount_minor' => $dailyPkg['total_amount_minor'],
            'quote_hash' => $dailyPkg['quote_hash'],
        ]);

        $this->assertSame(ReservationExtensionStatus::AwaitingPayment, $ext1->status);
        $this->assertSame($originalCheckout, $ext1->previous_checkout_date->toDateString());
        $expectedNew1 = CarbonImmutable::parse($originalCheckout, 'Asia/Kolkata')->addDays(1)->toDateString();
        $this->assertSame($expectedNew1, $ext1->new_checkout_date->toDateString());

        // Pay & verify extension #1 -> confirms automatically without partner approval
        $this->fakeRazorpayCheckout('mln_ord_ext_1', 'cf_pay_ext_1', $ext1->total_amount_minor);
        $order1 = app(InitiateExtensionPaymentOrder::class)->execute($ext1, $customer);
        $confirmed1 = app(VerifyExtensionCheckoutPayment::class)->execute($ext1, $customer, $order1['gateway_order_id']);

        $this->assertSame(ReservationExtensionStatus::Confirmed, $confirmed1->status);
        $this->assertDatabaseHas('notification_deliveries', [
            'related_reference' => $ext1->extension_reference,
            'notifiable_id' => $customer->id,
            'template_code' => 'customer.reservation.extension_confirmed.in_app',
        ]);

        $stay->refresh();
        $this->assertSame($originalCheckout, $stay->checkout_date->toDateString()); // original immutable!
        $this->assertSame($expectedNew1, $stay->effectiveCheckoutDate()->toDateString());
        $this->assertSame(1, (int) $stay->confirmed_extension_days);
        $this->assertSame(1, (int) $stay->confirmed_extensions_count);
        $this->assertSame(120000, (int) $stay->extended_total_amount_minor);
        $this->assertSame(360000, $stay->combinedTotalAmountMinor());

        // Chained 2nd extension: Weekly (+7 days) anchored off effective checkout date
        $options2 = $quoteService->getOptions($stay, $customer);
        $weeklyPkg = $options2['packages'][1];
        $this->assertSame($expectedNew1, $weeklyPkg['previous_checkout_date']);

        $ext2 = app(CreateStayExtension::class)->execute($stay, $customer, [
            'duration_type' => 'weekly',
            'submission_token' => (string) Str::uuid(),
            'expected_total_amount_minor' => $weeklyPkg['total_amount_minor'],
            'quote_hash' => $weeklyPkg['quote_hash'],
        ]);

        $this->fakeRazorpayCheckout('mln_ord_ext_2', 'cf_pay_ext_2', $ext2->total_amount_minor);
        $order2 = app(InitiateExtensionPaymentOrder::class)->execute($ext2, $customer);
        $confirmed2 = app(VerifyExtensionCheckoutPayment::class)->execute($ext2, $customer, $order2['gateway_order_id']);

        $stay->refresh();
        $expectedNew2 = CarbonImmutable::parse($expectedNew1, 'Asia/Kolkata')->addDays(7)->toDateString();
        $this->assertSame(ReservationExtensionStatus::Confirmed, $confirmed2->status);
        $this->assertSame(2, (int) $confirmed2->sequence_number);
        $this->assertSame($originalCheckout, $stay->checkout_date->toDateString());
        $this->assertSame($expectedNew2, $stay->effectiveCheckoutDate()->toDateString());
        $this->assertSame(8, (int) $stay->confirmed_extension_days);
        $this->assertSame(2, (int) $stay->confirmed_extensions_count);
        $this->assertSame(1130000, $stay->combinedTotalAmountMinor());

    }

    public function test_same_room_continuity_blocks_overlap_conflicts_and_preserves_original_stay(): void
    {
        ['customer' => $customer, 'reservation' => $stay, 'property' => $property, 'roomType' => $roomType, 'room' => $room] = $this->createExtendedCandidateStay('+1');
        $extStart = $stay->checkout_date->toDateString();

        // Add a second physical room in same category so category-level count is 2, BUT $room (Room 201) gets booked by a future guest starting on $extStart!
        $room202 = $this->createActiveRoom($property, $roomType, '202');
        $competingGuest = $this->createCustomerUser();
        $futureRes = Reservation::factory()->confirmed()->create([
            'property_id' => $property->id,
            'property_room_type_id' => $roomType->id,
            'user_id' => $competingGuest->id,
            'status' => ReservationStatus::Confirmed,
            'check_in_date' => $extStart,
            'checkout_date' => CarbonImmutable::parse($extStart, 'Asia/Kolkata')->addDays(3)->toDateString(),
            'quantity' => 1,
        ]);
        ReservationRoomAllocation::query()->create([
            'reservation_id' => $futureRes->id,
            'property_room_id' => $room->id,
            'allocated_quantity' => 1,
        ]);

        // Even though Room 202 is free, Guest's allotted Room 201 is booked on extension dates -> must reject!
        $options = app(StayExtensionQuoteService::class)->getOptions($stay, $customer);
        $this->assertFalse($options['packages'][0]['available']);
        $this->assertStringContainsString(
            'Your current accommodation is not available for the selected extension period. Your existing booking remains unchanged.',
            (string) $options['packages'][0]['unavailable_reason'],
        );

        // Remove competing room allocation & test room maintenance block
        $futureRes->allocations()->delete();
        $futureRes->forceFill(['status' => ReservationStatus::Cancelled, 'cancelled_at' => now()])->save();

        (new PropertyAvailabilityBlock)->forceFill([
            'property_id' => $property->id,
            'property_room_type_id' => $roomType->id,
            'property_room_id' => $room->id,
            'scope' => PropertyAvailabilityBlockScope::Room->value,
            'status' => PropertyAvailabilityBlockStatus::Active->value,
            'start_date' => $extStart,
            'end_date' => CarbonImmutable::parse($extStart, 'Asia/Kolkata')->addDays(2)->toDateString(),
            'reason' => 'Scheduled plumbing work',
        ])->save();

        $blockedOptions = app(StayExtensionQuoteService::class)->getOptions($stay, $customer);
        $this->assertFalse($blockedOptions['packages'][0]['available']);

        $rejected = false;
        try {
            app(CreateStayExtension::class)->execute($stay, $customer, [
                'duration_type' => 'daily',
                'submission_token' => (string) Str::uuid(),
            ]);
        } catch (ValidationException|InvalidArgumentException) {
            $rejected = true;
        }
        $this->assertTrue($rejected);

        // Confirm original stay dates are completely unchanged
        $stay->refresh();
        $this->assertSame($extStart, $stay->effectiveCheckoutDate()->toDateString());
        $this->assertNotNull($room202);
    }

    public function test_shared_room_partial_capacity_continuity_allows_within_bed_limit_and_blocks_exceeding(): void
    {
        // Shared room with max_guests=2; guest holds 1 bed; another guest holds 2nd bed during extension dates -> rejected!
        ['customer' => $customer, 'reservation' => $stay, 'property' => $property, 'roomType' => $roomType, 'room' => $room] = $this->createExtendedCandidateStay(
            '+1',
            mode: PropertyRoomTypeMode::Shared,
            maxGuests: 2,
            quantity: 1,
        );

        $extStart = $stay->checkout_date->toDateString();
        $otherGuest = $this->createCustomerUser();
        $coOccupant = Reservation::factory()->confirmed()->create([
            'property_id' => $property->id,
            'property_room_type_id' => $roomType->id,
            'user_id' => $otherGuest->id,
            'status' => ReservationStatus::Confirmed,
            'check_in_date' => $extStart,
            'checkout_date' => CarbonImmutable::parse($extStart, 'Asia/Kolkata')->addDays(5)->toDateString(),
            'quantity' => 1,
        ]);
        ReservationRoomAllocation::query()->create([
            'reservation_id' => $coOccupant->id,
            'property_room_id' => $room->id,
            'allocated_quantity' => 1,
        ]);

        // 1 + 1 = 2 <= max 2 -> STILL AVAILABLE for 1 bed!
        $options1BedFree = app(StayExtensionQuoteService::class)->getOptions($stay, $customer);
        $this->assertTrue($options1BedFree['packages'][0]['available']);

        // Second guest books remaining bed in that same shared room -> 1 + 1 + 1 > 2 -> BLOCKED!
        $thirdGuest = $this->createCustomerUser();
        $secondCoOccupant = Reservation::factory()->confirmed()->create([
            'property_id' => $property->id,
            'property_room_type_id' => $roomType->id,
            'user_id' => $thirdGuest->id,
            'status' => ReservationStatus::Confirmed,
            'check_in_date' => $extStart,
            'checkout_date' => CarbonImmutable::parse($extStart, 'Asia/Kolkata')->addDays(3)->toDateString(),
            'quantity' => 1,
        ]);
        ReservationRoomAllocation::query()->create([
            'reservation_id' => $secondCoOccupant->id,
            'property_room_id' => $room->id,
            'allocated_quantity' => 1,
        ]);

        $optionsFull = app(StayExtensionQuoteService::class)->getOptions($stay, $customer);
        $this->assertFalse($optionsFull['packages'][0]['available']);
    }

    public function test_extension_expiry_job_expires_unpaid_hold_and_preserves_original_stay(): void
    {
        ['customer' => $customer, 'reservation' => $stay] = $this->createExtendedCandidateStay('+2');

        $extExpired = app(CreateStayExtension::class)->execute($stay, $customer, [
            'duration_type' => 'daily',
            'submission_token' => (string) Str::uuid(),
        ]);
        $extExpired->forceFill(['payment_deadline_at' => now()->subMinutes(5)])->save();

        Http::fake(['https://sandbox.cashfree.com/*' => Http::response([], 404)]);
        $reconciled = app(ReconcileExpiredExtensions::class)->execute();
        $this->assertSame(1, $reconciled['expired']);
        $this->assertSame(ReservationExtensionStatus::Expired, $extExpired->fresh()->status);

        // Original stay untouched and new extension hold allowed immediately after expiry
        $ext2 = app(CreateStayExtension::class)->execute($stay->fresh(), $customer, [
            'duration_type' => 'daily',
            'submission_token' => (string) Str::uuid(),
        ]);
        $this->assertSame(ReservationExtensionStatus::AwaitingPayment, $ext2->status);
    }

    public function test_extension_webhook_idempotency_and_late_capture_reconciliation(): void
    {
        ['customer' => $customer, 'reservation' => $stay] = $this->createExtendedCandidateStay('+2');

        $ext2 = app(CreateStayExtension::class)->execute($stay->fresh(), $customer, [
            'duration_type' => 'daily',
            'submission_token' => (string) Str::uuid(),
        ]);
        $this->fakeRazorpayCheckout('mln_ord_wh_1', 'cf_pay_wh_1', $ext2->total_amount_minor);
        $order = app(InitiateExtensionPaymentOrder::class)->execute($ext2, $customer);

        // 2. Capture via Cashfree webhook twice -> second is idempotent replay
        $ts = (string) now()->getTimestampMs();
        $amountMajor = round($ext2->total_amount_minor / 100, 2);
        $webhookPayload = json_encode([
            'type' => 'PAYMENT_SUCCESS_WEBHOOK',
            'event_time' => now()->toIso8601String(),
            'data' => [
                'order' => [
                    'order_id' => $order['gateway_order_id'],
                    'order_amount' => $amountMajor,
                    'order_currency' => 'INR',
                ],
                'payment' => [
                    'cf_payment_id' => 'cf_pay_wh_1',
                    'payment_amount' => $amountMajor,
                    'payment_currency' => 'INR',
                    'payment_status' => 'SUCCESS',
                    'payment_group' => 'card',
                ],
            ],
        ], JSON_THROW_ON_ERROR);
        $whSig = base64_encode(hash_hmac('sha256', $ts.$webhookPayload, $this->webhookSecret, true));

        $this->withHeaders([
            'x-webhook-signature' => $whSig,
            'x-webhook-timestamp' => $ts,
            'x-idempotency-key' => 'evt_cg08_1',
        ])->postJson('/webhooks/cashfree', json_decode($webhookPayload, true))->assertOk();

        $this->assertSame(ReservationExtensionStatus::Confirmed, $ext2->fresh()->status);
        $stay->refresh();
        $this->assertSame(1, (int) $stay->confirmed_extension_days);

        // Duplicate webhook event
        $this->withHeaders([
            'x-webhook-signature' => $whSig,
            'x-webhook-timestamp' => $ts,
            'x-idempotency-key' => 'evt_cg08_1',
        ])->postJson('/webhooks/cashfree', json_decode($webhookPayload, true))->assertOk();
        $this->assertSame(1, (int) $stay->fresh()->confirmed_extension_days);

        // 3. Late capture on checked-out stay routes safely into RequiresReconciliation
        $extLate = app(CreateStayExtension::class)->execute($stay, $customer, [
            'duration_type' => 'daily',
            'submission_token' => (string) Str::uuid(),
        ]);
        $this->fakeRazorpayCheckout('mln_ord_late_1', 'cf_pay_late_1', $extLate->total_amount_minor);
        $lateOrder = app(InitiateExtensionPaymentOrder::class)->execute($extLate, $customer);

        // Mark guest checked in & checked out in the meantime (which normally cancels awaiting extensions; simulate concurrent status expiry/checkout)
        $extLate->forceFill(['status' => ReservationExtensionStatus::Expired, 'expired_at' => now()])->save();

        $lateAmountMajor = round($extLate->total_amount_minor / 100, 2);
        $latePayload = json_encode([
            'type' => 'PAYMENT_SUCCESS_WEBHOOK',
            'event_time' => now()->toIso8601String(),
            'data' => [
                'order' => [
                    'order_id' => $lateOrder['gateway_order_id'],
                    'order_amount' => $lateAmountMajor,
                    'order_currency' => 'INR',
                ],
                'payment' => [
                    'cf_payment_id' => 'cf_pay_late_1',
                    'payment_amount' => $lateAmountMajor,
                    'payment_currency' => 'INR',
                    'payment_status' => 'SUCCESS',
                    'payment_group' => 'upi',
                ],
            ],
        ], JSON_THROW_ON_ERROR);
        $lateSig = base64_encode(hash_hmac('sha256', $ts.$latePayload, $this->webhookSecret, true));

        $this->withHeaders([
            'x-webhook-signature' => $lateSig,
            'x-webhook-timestamp' => $ts,
            'x-idempotency-key' => 'evt_cg08_late',
        ])->postJson('/webhooks/cashfree', json_decode($latePayload, true))->assertOk();

        $extLate->refresh();
        $this->assertSame(ReservationExtensionStatus::RequiresReconciliation, $extLate->status);
        $this->assertTrue((bool) $extLate->requires_refund_review);
        // Stay checkout days MUST NOT increment on reconciliation
        $this->assertSame(1, (int) $stay->fresh()->confirmed_extension_days);
    }

    public function test_downstream_fulfillment_reviews_settlements_route_transfers_and_cg07_analytics(): void
    {
        $tz = 'Asia/Kolkata';
        $pastCheckIn = CarbonImmutable::now($tz)->subDays(3)->toDateString();
        $stayCheckOut = CarbonImmutable::now($tz)->subDays(1)->toDateString();

        $owner = $this->createActiveOwner();
        OwnerFinancialProfile::create([
            'owner_id' => $owner->id,
            'legal_business_name' => 'CG08 Test Stays LLP',
            'business_constitution' => 'llp',
            'pan_number' => 'ABCDE1234F',
            'pan_verified_at' => now(),
            'gst_registered' => false,
            'supplier_legal_classification' => 'unregistered',
            'onboarding_status' => FinancialOnboardingStatus::Active->value,
            'linked_account_status' => LinkedAccountStatus::Active->value,
            'cashfree_vendor_id' => 'mln_vnd_cg08_test',
            'cashfree_vendor_status' => 'ACTIVE',
            'bank_beneficiary_name' => 'CG08 Test Stays',
            'bank_account_number_masked' => '•••• •••• 1212',
            'bank_ifsc' => 'HDFC0001234',
            'bank_name' => 'HDFC Bank',
            'verified_at' => now(),
        ]);
        $property = $this->createBookableProperty($owner);
        $roomType = $this->createBookableRoomType($property, mode: PropertyRoomTypeMode::Private, maxGuests: 1, dailyRate: 100000);
        $room = $this->createActiveRoom($property, $roomType, '301');
        $customer = $this->createCustomerUser();

        $stay = Reservation::factory()->confirmed()->create([
            'property_id' => $property->id,
            'property_room_type_id' => $roomType->id,
            'user_id' => $customer->id,
            'status' => ReservationStatus::Confirmed,
            'fulfillment_status' => ReservationFulfillmentStatus::CheckedIn,
            'checked_in_at' => CarbonImmutable::parse($pastCheckIn.' 10:00:00', $tz),
            'check_in_date' => $pastCheckIn,
            'checkout_date' => $stayCheckOut,
            'duration_type' => 'daily',
            'duration_quantity' => 2,
            'total_stay_days' => 2,
            'quantity' => 1,
            'guest_count' => 1,
            'unit_rate_minor' => 100000,
            'original_amount_minor' => 200000,
            'total_amount_minor' => 200000,
            'commission_rate_bps' => 1000,
            'commission_amount_minor' => 20000,
            'commission_tax_amount_minor' => 3600,
            'net_partner_payable_minor' => 176400,
            'confirmed_at' => CarbonImmutable::parse($pastCheckIn, $tz)->subDay(),
        ]);
        $this->createCapturedPayment($stay);
        ReservationRoomAllocation::query()->create([
            'reservation_id' => $stay->id,
            'property_room_id' => $room->id,
            'allocated_quantity' => 1,
        ]);

        // Extend stay while original checkout is still upcoming, pushing effective_checkout_date to $today
        $today = CarbonImmutable::now($tz)->toDateString();
        $this->travelTo(CarbonImmutable::parse($stayCheckOut, $tz)->subDay()->setTime(14, 0));
        $ext = app(CreateStayExtension::class)->execute($stay, $customer, [
            'duration_type' => 'daily',
            'submission_token' => (string) Str::uuid(),
        ]);
        $this->fakeRazorpayCheckout('mln_ord_fin_1', 'cf_pay_fin_1', $ext->total_amount_minor);
        $order = app(InitiateExtensionPaymentOrder::class)->execute($ext, $customer);
        app(VerifyExtensionCheckoutPayment::class)->execute($ext, $customer, $order['gateway_order_id']);

        $stay->refresh();
        $this->assertSame($today, $stay->effectiveCheckoutDate()->toDateString());

        // Review eligibility must WAIT until effective_checkout_date 08:00 IST passes!
        $this->travelTo(CarbonImmutable::parse($today.' 07:30:00', $tz));
        $beforeOut = app(ReviewEligibilityService::class)->checkEligibility($stay, $customer);
        $this->assertFalse($beforeOut->isEligible);

        // Travel past 08:00 IST on $today + checkout guest (leaving another pending ext hold to verify checkout cancels unpaid hold)
        $pendingExt = app(CreateStayExtension::class)->execute($stay, $customer, [
            'duration_type' => 'daily',
            'submission_token' => (string) Str::uuid(),
        ]);
        $this->assertSame(ReservationExtensionStatus::AwaitingPayment, $pendingExt->status);

        $this->travelTo(CarbonImmutable::parse($today.' 09:00:00', $tz));
        app(ReservationFulfillmentService::class)->confirmCheckOut($stay, 'owner', $owner->id, 'Completed extended stay');

        $this->assertSame(ReservationExtensionStatus::Cancelled, $pendingExt->fresh()->status);

        $afterOut = app(ReviewEligibilityService::class)->checkEligibility($stay->fresh(), $customer);
        $this->assertTrue($afterOut->isEligible);

        // Advance past 24h post-effective-checkout settlement hold
        $this->travelTo(CarbonImmutable::parse($today.' 10:00:00', $tz)->addDays(2));

        $admin = Admin::factory()->create([
            'role' => AdminRole::SuperAdmin,
            'is_active' => true,
        ]);

        $settlement = app(CreatePartnerSettlement::class)->execute($owner, $admin, [$stay->id]);
        $this->assertSame(2, $settlement->items()->count());
        $this->assertDatabaseHas('partner_settlement_items', [
            'partner_settlement_id' => $settlement->id,
            'reservation_id' => $stay->id,
            'item_type' => SettlementItemType::BookingPayable->value,
            'settlement_scope_key' => 'base',
        ]);
        $this->assertDatabaseHas('partner_settlement_items', [
            'partner_settlement_id' => $settlement->id,
            'reservation_id' => $stay->id,
            'item_type' => SettlementItemType::StayExtensionPayable->value,
            'reservation_extension_id' => $ext->id,
            'settlement_scope_key' => 'ext:'.$ext->id,
        ]);

        // Approve & Release settlement -> Cashfree Easy Split creates 2 distinct order splits (base payment + extension payment)
        config()->set('malon.settlements.enabled', true);
        config()->set('cashfree.easy_split.enabled', true);
        config()->set('cashfree.easy_split.deferred_hold_enabled', true);
        config()->set('malon.payments.live_enabled', false);
        $this->app->forgetInstance(CashfreeEasySplitService::class);

        app(ApprovePartnerSettlement::class)->execute($settlement, $admin);

        $this->fakeRazorpayCheckout();
        $released = app()->make(ReleasePartnerSettlement::class)->execute($settlement->fresh(), $admin);
        $this->assertSame(SettlementStatus::Settled, $released->status);
        $this->assertSame(2, $released->providerTransfers()->count());

        // CG-07 Partner Analytics includes confirmed extension revenue without inflating confirmed bookings count
        $analytics = app(PartnerAnalyticsService::class)->buildDashboardAnalytics(
            $owner,
            'custom',
            $property->id,
            CarbonImmutable::parse($pastCheckIn, $tz)->subDays(2)->toDateString(),
            $today,
        );
        $this->assertSame(1, $analytics['booking_metrics']['confirmed_bookings']);
        $this->assertSame(300000, $analytics['financial']['period']['gross_booking_value_minor']);

        // Admin dashboard metrics remain healthy
        $adminMetrics = app(AdminDashboardMetricsService::class)->getPaymentMetrics(
            CarbonImmutable::now($tz)->subDays(7),
            CarbonImmutable::now($tz)->addDay(),
        );
        $this->assertGreaterThanOrEqual(300000, $adminMetrics['captured_amount_minor']);

        // Suppress unused variable warning for RelocationMatchingService reference
        $this->assertInstanceOf(RelocationMatchingService::class, app(RelocationMatchingService::class));
    }

    public function test_web_and_api_v1_stay_extension_endpoints_and_authorization(): void
    {
        ['customer' => $customer, 'reservation' => $stay] = $this->createExtendedCandidateStay('+1', allocated: true);
        $otherUser = $this->createCustomerUser();

        // API v1 customer isolation
        $this->actingAs($otherUser, 'sanctum')
            ->getJson('/api/v1/customer/reservations/'.$stay->booking_reference.'/extensions/options')
            ->assertNotFound();

        // API v1 options quote never leaks physical room numbers
        $optRes = $this->actingAs($customer, 'sanctum')
            ->getJson('/api/v1/customer/reservations/'.$stay->booking_reference.'/extensions/options')
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.eligible', true);

        $this->assertStringNotContainsString('allocated_rooms', json_encode($optRes->json()));
        $dailyPkg = $optRes->json('data.packages.0');

        // API v1 create extension hold + initiate + verify + cancel test
        $storeRes = $this->actingAs($customer, 'sanctum')
            ->postJson('/api/v1/customer/reservations/'.$stay->booking_reference.'/extensions', [
                'duration_type' => 'daily',
                'submission_token' => (string) Str::uuid(),
                'expected_total_amount_minor' => $dailyPkg['total_amount_minor'],
                'quote_hash' => $dailyPkg['quote_hash'],
            ])
            ->assertCreated();

        $extRef = (string) $storeRes->json('data.extension_reference');

        $this->actingAs($customer, 'sanctum')
            ->postJson('/api/v1/customer/reservations/'.$stay->booking_reference.'/extensions/'.$extRef.'/cancel')
            ->assertOk()
            ->assertJsonPath('data.extension.status', 'cancelled');

        // Web endpoint full flow: create hold -> initiate -> verify -> receipt
        $webOpt = $this->actingAs($customer, 'web')
            ->getJson(route('reservations.extensions.options', $stay))
            ->assertOk();
        $webDaily = $webOpt->json('packages.0');

        $webStore = $this->actingAs($customer, 'web')
            ->postJson(route('reservations.extensions.store', $stay), [
                'duration_type' => 'daily',
                'submission_token' => (string) Str::uuid(),
                'expected_total_amount_minor' => $webDaily['total_amount_minor'],
                'quote_hash' => $webDaily['quote_hash'],
            ])
            ->assertCreated();
        $webExtRef = (string) $webStore->json('extension.extension_reference');

        $this->fakeRazorpayCheckout('mln_ord_web_1', 'cf_pay_web_1', $webDaily['total_amount_minor']);
        $initWeb = $this->actingAs($customer, 'web')
            ->postJson(route('reservations.extensions.pay', [$stay, $webExtRef]))
            ->assertOk();

        $this->actingAs($customer, 'web')
            ->postJson(route('reservations.extensions.verify-payment', [$stay, $webExtRef]), [
                'cashfree_order_id' => $initWeb->json('gateway_order_id'),
            ])
            ->assertOk()
            ->assertJsonPath('extension.status', 'confirmed');

        $this->actingAs($customer, 'web')
            ->get(route('reservations.receipt', $stay))
            ->assertOk();
    }

    public function test_repeated_extensions_continuity_across_checkout_boundary_and_inventory_guards(): void
    {
        $tz = 'Asia/Kolkata';
        $this->travelTo(CarbonImmutable::parse('2026-12-10 11:00:00', $tz));

        $owner = $this->createActiveOwner();
        $property = $this->createBookableProperty($owner);
        $roomType = $this->createBookableRoomType(
            $property,
            name: 'Continuity Suite',
            mode: PropertyRoomTypeMode::Private,
            maxGuests: 1,
            dailyRate: 120000,
            weeklyRate: 700000,
            monthlyRate: 2800000,
        );
        $room101 = $this->createActiveRoom($property, $roomType, 'C-101');
        $this->createActiveRoom($property, $roomType, 'C-102');
        $customer = $this->createCustomerUser();

        // Exact prompt scenario: Original stay 2026-12-05 -> 2026-12-12
        $stay = Reservation::factory()->confirmed()->create([
            'property_id' => $property->id,
            'property_room_type_id' => $roomType->id,
            'user_id' => $customer->id,
            'status' => ReservationStatus::Confirmed,
            'fulfillment_status' => ReservationFulfillmentStatus::CheckedIn,
            'checked_in_at' => CarbonImmutable::parse('2026-12-05 12:30:00', $tz),
            'check_in_date' => '2026-12-05',
            'checkout_date' => '2026-12-12',
            'effective_checkout_date' => null,
            'duration_type' => 'weekly',
            'duration_quantity' => 1,
            'total_stay_days' => 7,
            'quantity' => 1,
            'guest_count' => 1,
            'quantity_basis' => ReservationQuantityBasis::PrivateRooms->value,
            'rate_unit' => ReservationRateUnit::PerPrivateRoom->value,
            'unit_rate_minor' => 700000,
            'original_amount_minor' => 700000,
            'total_amount_minor' => 700000,
        ]);
        $this->createCapturedPayment($stay);
        ReservationRoomAllocation::query()->create([
            'reservation_id' => $stay->id,
            'property_room_id' => $room101->id,
            'allocated_quantity' => 1,
        ]);

        // 1st Extension: Weekly 2026-12-12 -> 2026-12-19
        $ext1 = app(CreateStayExtension::class)->execute($stay, $customer, [
            'duration_type' => 'weekly',
            'submission_token' => (string) Str::uuid(),
        ]);
        $this->fakeRazorpayCheckout('mln_ord_rep_1', 'cf_pay_rep_1', $ext1->total_amount_minor, rejectFirstOrder: true);
        $retryKey = 'cg09-extension-retry';
        try {
            app(InitiateExtensionPaymentOrder::class)->execute($ext1, $customer, $retryKey);
            $this->fail('The gateway authentication rejection should be returned.');
        } catch (\RuntimeException $exception) {
            $this->assertSame(401, $exception->getCode());
        }

        $rejected = $ext1->payments()->sole();
        $this->assertSame('ORDER_AUTH_REJECTED', $rejected->failure_code);
        $init1 = app(InitiateExtensionPaymentOrder::class)->execute($ext1, $customer, $retryKey);
        $this->assertSame($rejected->id, $ext1->payments()->sole()->id);
        app(VerifyExtensionCheckoutPayment::class)->execute(
            $ext1,
            $customer,
            $init1['gateway_order_id'],
        );

        // 2nd Extension: Monthly 2026-12-19 -> 2027-01-18
        $ext2 = app(CreateStayExtension::class)->execute($stay->fresh(), $customer, [
            'duration_type' => 'monthly',
            'submission_token' => (string) Str::uuid(),
        ]);
        $this->fakeRazorpayCheckout('mln_ord_rep_2', 'cf_pay_rep_2', $ext2->total_amount_minor);
        $init2 = app(InitiateExtensionPaymentOrder::class)->execute($ext2, $customer);
        app(VerifyExtensionCheckoutPayment::class)->execute(
            $ext2,
            $customer,
            $init2['gateway_order_id'],
        );

        $stay->refresh();
        $this->assertSame('2026-12-12', $stay->checkout_date->toDateString());
        $this->assertSame('2027-01-18', $stay->effectiveCheckoutDate()->toDateString());
        $this->assertSame(2, (int) $stay->confirmed_extensions_count);
        $this->assertSame(37, (int) $stay->confirmed_extension_days);

        // Continuity across 08:00 AM -> 09:00 AM boundary: zero 1-hour gap on 2026-12-12 or 2026-12-19
        $avail = app(ReservationAvailabilityService::class);
        $midStayCheck = $avail->stayCapacity($roomType->fresh(), '2026-12-12', '2026-12-13', 2);
        $this->assertFalse($midStayCheck['available']);
        $postExtensionCheck = $avail->stayCapacity($roomType->fresh(), '2027-01-18', '2027-01-19', 2);
        $this->assertTrue($postExtensionCheck['available']);

        // Inventory deactivation guard with active checkout-day extension hold
        $this->travelTo(CarbonImmutable::parse('2027-01-18 07:30:00', $tz));
        $ext3Hold = app(CreateStayExtension::class)->execute($stay->fresh(), $customer, [
            'duration_type' => 'daily',
            'submission_token' => (string) Str::uuid(),
        ]);
        $this->assertSame('2027-01-19', $ext3Hold->new_checkout_date->toDateString());

        $this->expectException(ValidationException::class);
        app(DeleteOrDeactivateRoomType::class)->execute($owner, $property, $roomType, deactivateOnly: true);
    }

    public function test_extension_inventory_destruction_and_room_type_toggle_guards_respect_active_hold(): void
    {
        $tz = 'Asia/Kolkata';
        $this->travelTo(CarbonImmutable::parse('2026-12-12 07:30:00', $tz));

        ['owner' => $owner, 'property' => $property, 'roomType' => $roomType, 'customer' => $customer, 'reservation' => $stay] = $this->createExtendedCandidateStay('+0');
        $stay->forceFill([
            'check_in_date' => '2026-12-10',
            'checkout_date' => '2026-12-12',
            'fulfillment_status' => ReservationFulfillmentStatus::CheckedIn,
            'checked_in_at' => CarbonImmutable::parse('2026-12-10 12:00:00', $tz),
        ])->save();

        $spareRoom = $this->createActiveRoom($property, $roomType, 'SPARE-202');
        Reservation::factory()->confirmed()->create([
            'property_id' => $property->id,
            'property_room_type_id' => $roomType->id,
            'user_id' => $this->createCustomerUser()->id,
            'status' => ReservationStatus::Confirmed,
            'check_in_date' => '2026-12-12',
            'checkout_date' => '2026-12-14',
            'quantity' => 1,
            'total_amount_minor' => 240000,
        ]);

        app(CreateStayExtension::class)->execute($stay->fresh(), $customer, [
            'duration_type' => 'daily',
            'submission_token' => (string) Str::uuid(),
        ]);

        $propertyBlocked = false;
        try {
            app(TogglePropertyOperationalStatus::class)->execute($owner, $property, PropertyOperationalStatus::TemporarilyClosed);
        } catch (ValidationException) {
            $propertyBlocked = true;
        }
        $this->assertTrue($propertyBlocked, 'Property closure must be blocked by active checkout-day extension hold.');

        $roomTypeToggleBlocked = false;
        try {
            app(SavePropertyRoomType::class)->execute($owner, $property, [
                'name' => $roomType->name,
                'accommodation_mode' => $roomType->accommodation_mode->value,
                'sharing_capacity' => $roomType->sharing_capacity,
                'max_guests_per_room' => $roomType->max_guests_per_room,
                'gender_policy' => $roomType->gender_policy->value,
                'guest_composition_policy' => $roomType->guest_composition_policy,
                'is_active' => false,
            ], $roomType);
        } catch (ValidationException) {
            $roomTypeToggleBlocked = true;
        }
        $this->assertTrue($roomTypeToggleBlocked, 'SavePropertyRoomType deactivation must block during active occupancy/extension hold.');

        // Unallocated spareRoom must also be protected against owner destroy() when capacity is needed by future unallocated stay
        $this->actingAs($owner, 'owner')
            ->from('/owner/properties/'.$property->id.'/rooms')
            ->delete(route('owner.properties.rooms.destroy', [$property, $spareRoom]))
            ->assertSessionHasErrors('room');
    }

    public function test_reconciliation_refund_resolves_hold_without_false_quarantine_and_settled_refunded_base_allows_extension_settlement(): void
    {
        $tz = 'Asia/Kolkata';
        $this->travelTo(CarbonImmutable::now($tz)->startOfDay()->addHours(10));

        ['owner' => $owner, 'customer' => $customer, 'reservation' => $stay] = $this->createExtendedCandidateStay('-4', 'daily', 2);
        $admin = Admin::factory()->create(['role' => AdminRole::SuperAdmin, 'is_active' => true]);
        OwnerFinancialProfile::create([
            'owner_id' => $owner->id,
            'legal_business_name' => 'Recon Fix Hostels LLP',
            'business_constitution' => 'llp',
            'pan_number' => 'RECON1234F',
            'pan_verified_at' => now(),
            'gst_registered' => false,
            'supplier_legal_classification' => 'unregistered',
            'onboarding_status' => FinancialOnboardingStatus::Active->value,
            'linked_account_status' => LinkedAccountStatus::Active->value,
            'cashfree_vendor_id' => 'mln_vnd_recon_fix_1',
            'cashfree_vendor_status' => 'ACTIVE',
            'bank_beneficiary_name' => 'Recon Fix Hostels',
            'bank_account_number_masked' => '•••• •••• 7777',
            'bank_ifsc' => 'HDFC0001234',
            'bank_name' => 'HDFC Bank',
            'verified_at' => now(),
        ]);

        $stay->forceFill([
            'checked_in_at' => now()->subDays(4),
            'checked_out_at' => now()->subDays(2),
            'fulfillment_status' => ReservationFulfillmentStatus::CheckedOut,
        ])->save();

        // Settle initial booking cleanly first
        $baseSettlement = app(CreatePartnerSettlement::class)->execute($owner, $admin, [$stay->id]);
        app(ApprovePartnerSettlement::class)->execute($baseSettlement, $admin);

        // Attach a late/unfulfillable RequiresReconciliation extension + captured payment
        $stay->forceFill([
            'checked_out_at' => null,
            'fulfillment_status' => ReservationFulfillmentStatus::CheckedIn,
            'check_in_date' => CarbonImmutable::now($tz)->subDays(1)->toDateString(),
            'checkout_date' => CarbonImmutable::now($tz)->addDays(1)->toDateString(),
        ])->save();
        $ext = app(CreateStayExtension::class)->execute($stay->fresh(), $customer, [
            'duration_type' => 'daily',
            'submission_token' => (string) Str::uuid(),
        ]);
        $this->fakeRazorpayCheckout('mln_ord_rec_fix', 'cf_pay_rec_fix', $ext->total_amount_minor);
        $init = app(InitiateExtensionPaymentOrder::class)->execute($ext, $customer);
        $extPayment = ReservationPayment::query()->where('reservation_extension_id', $ext->id)->firstOrFail();
        $extPayment->forceFill([
            'gateway_payment_id' => 'cf_pay_rec_fix',
            'status' => PaymentStatus::Captured,
            'captured_at' => now()->addMinutes(30),
        ])->save();
        $ext->forceFill(['payment_deadline_at' => now()->subMinutes(5)])->save();

        $reconciledExt = app(VerifyExtensionCheckoutPayment::class)->execute($ext->fresh(), $customer, $init['gateway_order_id']);
        $this->assertSame(ReservationExtensionStatus::RequiresReconciliation, $reconciledExt->status);
        $this->assertTrue((bool) $stay->fresh()->requires_refund_review);

        // AdminOperationsQueueService surfaces unresolved extension payment
        $queue = app(AdminOperationsQueueService::class)->getPaymentOperationsQueue();
        $this->assertTrue(collect($queue)->contains(fn (array $row): bool => $row['type'] === 'extension_reconciliation' && (int) $row['id'] === $extPayment->id));

        // Issue full refund via Admin -> must NOT falsely quarantine as post_settlement_refund even though base stay is settled!
        // Uses existing fakeRazorpayCheckout() stub for /payments/*/refund.
        $refund = app(InitiateAdminRefund::class)->execute(
            $extPayment->fresh(),
            $admin,
            $ext->total_amount_minor,
            'Full refund for late extension capture',
            'idem_rec_fix_refund',
        );

        $this->assertSame(RefundStatus::Processed, $refund->status);
        $this->assertArrayNotHasKey('accounting_quarantine', $refund->fresh()->metadata ?? []);
        $this->assertSame(ReservationExtensionStatus::Cancelled, $ext->fresh()->status);
        $this->assertFalse((bool) $ext->fresh()->requires_refund_review);
        $this->assertFalse((bool) $stay->fresh()->requires_refund_review);

        // Queue clears & customer can immediately create a fresh extension again!
        $queueAfter = app(AdminOperationsQueueService::class)->getPaymentOperationsQueue();
        $this->assertFalse(collect($queueAfter)->contains(fn (array $row): bool => $row['type'] === 'extension_reconciliation' && (int) $row['id'] === $extPayment->id));
        $eval = app(StayExtensionEligibilityService::class)->evaluate($stay->fresh(), $customer);
        $this->assertTrue($eval['eligible']);

        // Part 2: Fully refunded unsettled base stay + confirmed extension settles cleanly without negative BookingPayable deadlock!
        ['owner' => $owner2, 'customer' => $cust2, 'reservation' => $stay2] = $this->createExtendedCandidateStay('-1', 'daily', 2);
        $stay2->forceFill([
            'fulfillment_status' => ReservationFulfillmentStatus::CheckedIn,
            'checked_in_at' => now()->subDay(),
        ])->save();
        OwnerFinancialProfile::create([
            'owner_id' => $owner2->id,
            'legal_business_name' => 'Base Refund Ext Settle LLP',
            'business_constitution' => 'llp',
            'pan_number' => 'BASRF1234F',
            'pan_verified_at' => now(),
            'gst_registered' => false,
            'supplier_legal_classification' => 'unregistered',
            'onboarding_status' => FinancialOnboardingStatus::Active->value,
            'linked_account_status' => LinkedAccountStatus::Active->value,
            'cashfree_vendor_id' => 'mln_vnd_basrf_1',
            'cashfree_vendor_status' => 'ACTIVE',
            'bank_beneficiary_name' => 'Base Refund',
            'bank_account_number_masked' => '•••• •••• 8888',
            'bank_ifsc' => 'HDFC0001234',
            'bank_name' => 'HDFC Bank',
            'verified_at' => now(),
        ]);

        $extStay2 = app(CreateStayExtension::class)->execute($stay2, $cust2, [
            'duration_type' => 'daily',
            'submission_token' => (string) Str::uuid(),
        ]);
        $this->fakeRazorpayCheckout('mln_ord_b2', 'cf_pay_b2', $extStay2->total_amount_minor);
        $initB2 = app(InitiateExtensionPaymentOrder::class)->execute($extStay2, $cust2);
        app(VerifyExtensionCheckoutPayment::class)->execute(
            $extStay2,
            $cust2,
            $initB2['gateway_order_id'],
        );

        $basePayment2 = $stay2->payments()->where('payment_purpose', PaymentPurpose::InitialBooking->value)->firstOrFail();
        $basePayment2->forceFill(['status' => PaymentStatus::Refunded])->save();
        $stay2->refunds()->create([
            'reservation_payment_id' => $basePayment2->id,
            'initiated_by_admin_id' => $admin->id,
            'idempotency_key' => 'full_base_ref_b2',
            'amount_minor' => $basePayment2->amount_minor,
            'currency' => 'INR',
            'status' => RefundStatus::Processed,
            'gateway_refund_id' => 'rfnd_base_b2',
            'gateway_processed_at' => now()->subDays(2),
            'reason' => 'Base refund before settlement',
        ]);

        $stay2->forceFill([
            'checked_out_at' => now()->addDays(2),
            'fulfillment_status' => ReservationFulfillmentStatus::CheckedOut,
        ])->save();
        $this->travelTo(now()->addDays(4));

        $settlement2 = app(CreatePartnerSettlement::class)->execute($owner2, $admin, [$stay2->id]);
        $this->assertSame(1, $settlement2->items()->count());
        $this->assertSame(SettlementItemType::StayExtensionPayable, $settlement2->items()->first()->item_type);
        $approved2 = app(ApprovePartnerSettlement::class)->execute($settlement2, $admin);
        $this->assertSame(SettlementStatus::Approved, $approved2->status);
    }

    public function test_owner_cancelled_extended_stay_relocation_prices_full_nights_and_funds_across_base_and_extension_payments(): void
    {
        config()->set('malon.settlements.route_enabled', true);
        $tz = 'Asia/Kolkata';
        $this->travelTo(CarbonImmutable::now($tz)->startOfDay()->addHours(10));

        ['owner' => $srcOwner, 'property' => $srcProp, 'customer' => $customer, 'reservation' => $srcStay] = $this->createExtendedCandidateStay('+1', 'daily', 2);
        $srcStay->forceFill([
            'quantity_basis' => ReservationQuantityBasis::PrivateRooms->value,
            'rate_unit' => ReservationRateUnit::PerPrivateRoom->value,
        ])->save();

        $srcExt = app(CreateStayExtension::class)->execute($srcStay->fresh(), $customer, [
            'duration_type' => 'weekly',
            'submission_token' => (string) Str::uuid(),
        ]);
        $this->fakeRazorpayCheckout('mln_ord_rel_ext', 'cf_pay_rel_ext', $srcExt->total_amount_minor);
        $initExt = app(InitiateExtensionPaymentOrder::class)->execute($srcExt, $customer);
        app(VerifyExtensionCheckoutPayment::class)->execute(
            $srcExt,
            $customer,
            $initExt['gateway_order_id'],
        );

        // Host cancels source extended stay (2d daily + 7d weekly = ₹10,100 paid)
        app(ReservationLifecycle::class)->cancel($srcOwner, $srcStay->fresh(), 'Property water pipeline issue');
        $srcStay->refresh();
        $case = CustomerProtectionCase::query()->where('reservation_id', $srcStay->id)->latest('id')->firstOrFail();

        // Destination property (same city, private room, ₹1200 daily / ₹7700 weekly = exact ₹10,100 for combined nights)
        $destOwner = $this->createActiveOwner();
        OwnerFinancialProfile::create([
            'owner_id' => $destOwner->id,
            'legal_business_name' => 'Dest Relocation Partner LLP',
            'business_constitution' => 'llp',
            'pan_number' => 'DESTP1234F',
            'pan_verified_at' => now(),
            'gst_registered' => false,
            'supplier_legal_classification' => 'unregistered',
            'onboarding_status' => FinancialOnboardingStatus::Active->value,
            'linked_account_status' => LinkedAccountStatus::Active->value,
            'cashfree_vendor_id' => 'mln_vnd_dest_reloc_1',
            'cashfree_vendor_status' => 'ACTIVE',
            'bank_beneficiary_name' => 'Dest Relocation Partner',
            'bank_account_number_masked' => '•••• •••• 9999',
            'bank_ifsc' => 'HDFC0001234',
            'bank_name' => 'HDFC Bank',
            'verified_at' => now(),
        ]);
        $destProp = $this->createBookableProperty($destOwner);
        $destProp->forceFill(['city_id' => $srcProp->city_id])->save();
        $destType = $this->createBookableRoomType(
            $destProp,
            name: 'Dest Relocation Suite',
            mode: PropertyRoomTypeMode::Private,
            maxGuests: 1,
            dailyRate: 120000,
            weeklyRate: 770000,
            monthlyRate: 3000000,
        );
        $this->createActiveRoom($destProp, $destType, 'D-101');

        // Verify findAlternatives prices FULL combined stay (10,100 INR = 1010000 minor), NOT base-only 240000 minor!
        $matching = app(RelocationMatchingService::class);
        $alternatives = $matching->findAlternatives($srcStay);
        $this->assertNotEmpty($alternatives);
        $this->assertSame(1010000, (int) $alternatives[0]['alternative_amount_minor']);
        $this->assertSame(0, (int) $alternatives[0]['price_difference_minor']);

        $admin = Admin::factory()->create(['role' => AdminRole::SuperAdmin, 'is_active' => true]);
        $offer = app(CreateRelocationOffer::class)->execute($srcStay, $admin, [
            'destination_property_id' => $destProp->id,
            'destination_room_type_id' => $destType->id,
            'destination_owner_accepted' => true,
        ], $case);
        $this->assertSame(1010000, (int) $offer->alternative_amount_minor);

        // Customer accepts relocation -> destination replacement stay completes
        $accepted = app(ProcessRelocationDecision::class)->execute($offer, $customer, 'accepted');
        $replacement = Reservation::query()->findOrFail($accepted->replacement_reservation_id);
        $this->assertSame(9, (int) $replacement->total_stay_days);
        $this->assertSame($srcStay->effectiveCheckoutDate()->toDateString(), $replacement->checkout_date->toDateString());

        $srcStay->forceFill(['requires_refund_review' => false])->save();
        $replacement->forceFill([
            'checked_in_at' => now()->subDays(12),
            'checked_out_at' => now()->subDays(2),
            'fulfillment_status' => ReservationFulfillmentStatus::CheckedOut,
        ])->save();
        $this->travelTo(now()->addDays(13));

        // Settlement across source InitialBooking (₹2,400) + StayExtension (₹7,700) succeeds cleanly with 2 Route transfers!
        $relocSettlement = app(CreatePartnerSettlement::class)->execute($destOwner, $admin, [$replacement->id]);
        $this->assertSame(2, $relocSettlement->items()->count());
        $approvedReloc = app(ApprovePartnerSettlement::class)->execute($relocSettlement, $admin);
        $this->assertSame(SettlementStatus::Approved, $approvedReloc->status);

        config()->set('malon.settlements.enabled', true);
        config()->set('cashfree.easy_split.enabled', true);
        config()->set('cashfree.easy_split.deferred_hold_enabled', true);
        config()->set('malon.payments.live_enabled', false);
        $this->app->forgetInstance(CashfreeEasySplitService::class);

        $this->fakeRazorpayCheckout();
        $releasedReloc = app(ReleasePartnerSettlement::class)->execute($approvedReloc, $admin);
        $this->assertSame(2, $releasedReloc->providerTransfers()->count());
        $this->assertSame(SettlementStatus::Settled, $releasedReloc->fresh()->status);
    }
}
