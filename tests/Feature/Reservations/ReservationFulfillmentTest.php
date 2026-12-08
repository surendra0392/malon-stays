<?php

declare(strict_types=1);

namespace Tests\Feature\Reservations;

use App\Actions\Financial\ApprovePartnerSettlement;
use App\Actions\Financial\CreatePartnerSettlement;
use App\Actions\Protection\ProcessRelocationDecision;
use App\Actions\Reservations\SaveReservationAllocations;
use App\Enums\AdminRole;
use App\Enums\CaseCategory;
use App\Enums\FinancialOnboardingStatus;
use App\Enums\LinkedAccountStatus;
use App\Enums\PropertyRoomTypeMode;
use App\Enums\RelocationStatus;
use App\Enums\ReservationFulfillmentStatus;
use App\Enums\ReservationQuantityBasis;
use App\Enums\ReservationStatus;
use App\Enums\SettlementItemType;
use App\Enums\SettlementStatus;
use App\Models\Admin;
use App\Models\CustomerProtectionCase;
use App\Models\NotificationDelivery;
use App\Models\Owner;
use App\Models\OwnerFinancialProfile;
use App\Models\PartnerSettlement;
use App\Models\PartnerSettlementItem;
use App\Models\Property;
use App\Models\PropertyRoom;
use App\Models\PropertyRoomType;
use App\Models\Reservation;
use App\Models\ReservationFulfillmentEvent;
use App\Models\ReservationRelocation;
use App\Models\ReservationRoomAllocation;
use App\Models\User;
use App\Services\Financial\SettlementCalculationService;
use App\Services\ReservationAvailabilityService;
use App\Services\ReservationData;
use App\Services\Reservations\ReservationFulfillmentService;
use App\Services\Reviews\ReviewEligibilityService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia;
use LogicException;
use Tests\Support\ReservationTestHelpers;
use Tests\TestCase;

class ReservationFulfillmentTest extends TestCase
{
    use RefreshDatabase;
    use ReservationTestHelpers;

    private function createEligibleFinancialProfile(Owner $owner): OwnerFinancialProfile
    {
        return OwnerFinancialProfile::query()->create([
            'owner_id' => $owner->id,
            'legal_business_name' => 'CG03 Stays Pvt Ltd',
            'business_constitution' => 'private_limited',
            'pan_number' => 'CGTST1234F',
            'pan_verified_at' => now(),
            'gst_registered' => false,
            'supplier_legal_classification' => 'unregistered',
            'razorpay_account_id' => 'acc_cg03_'.Str::random(8),
            'linked_account_status' => LinkedAccountStatus::Active,
            'bank_beneficiary_name' => 'CG03 Stays',
            'bank_account_number_masked' => '•••• •••• 4321',
            'bank_ifsc' => 'HDFC0001234',
            'bank_name' => 'HDFC Bank',
            'onboarding_status' => FinancialOnboardingStatus::Active,
            'verified_at' => now(),
        ]);
    }

    /**
     * @return array{owner: Owner, property: Property, roomType: PropertyRoomType, room: PropertyRoom, customer: User, reservation: Reservation}
     */
    private function createAllocatedPaidStay(
        string $checkInDate,
        string $checkoutDate,
        bool $earlyRequested = false,
        ?string $requestedArrival = null,
        bool $earlyEnabled = false,
    ): array {
        $owner = $this->createActiveOwner();
        $property = $this->createBookableProperty($owner);
        $roomType = $this->createBookableRoomType($property, earlyCheckIn: $earlyEnabled);
        $room = $this->createActiveRoom($property, $roomType, 'F-101');
        $customer = $this->createCustomerUser();

        $reservation = Reservation::factory()->confirmed()->create([
            'property_id' => $property->id,
            'property_room_type_id' => $roomType->id,
            'user_id' => $customer->id,
            'status' => ReservationStatus::Confirmed,
            'check_in_date' => $checkInDate,
            'checkout_date' => $checkoutDate,
            'total_amount_minor' => 200000,
            'original_amount_minor' => 200000,
            'net_partner_payable_minor' => 170000,
            'early_check_in_requested' => $earlyRequested,
            'requested_arrival_time' => $requestedArrival,
            'quantity' => 1,
            'guest_count' => 1,
        ]);

        $this->createCapturedPayment($reservation);
        ReservationRoomAllocation::query()->create([
            'reservation_id' => $reservation->id,
            'property_room_id' => $room->id,
            'allocated_quantity' => 1,
        ]);

        return [
            'owner' => $owner,
            'property' => $property,
            'roomType' => $roomType,
            'room' => $room,
            'customer' => $customer,
            'reservation' => $reservation->fresh(),
        ];
    }

    public function test_check_in_enforces_payment_room_allocation_timing_early_approval_and_idempotency(): void
    {
        $tz = 'Asia/Kolkata';
        $today = CarbonImmutable::now($tz)->toDateString();
        $checkout = CarbonImmutable::now($tz)->addDays(3)->toDateString();

        $service = app(ReservationFulfillmentService::class);
        $owner = $this->createActiveOwner();
        $property = $this->createBookableProperty($owner);
        $roomType = $this->createBookableRoomType($property, earlyCheckIn: true);
        $room = $this->createActiveRoom($property, $roomType, 'C-101');
        $customer = $this->createCustomerUser();

        // 1. Rejects un-paid reservation
        $unpaid = Reservation::factory()->confirmed()->create([
            'property_id' => $property->id,
            'property_room_type_id' => $roomType->id,
            'user_id' => $customer->id,
            'check_in_date' => $today,
            'checkout_date' => $checkout,
            'early_check_in_requested' => true,
            'requested_arrival_time' => '07:30:00',
            'quantity' => 1,
        ]);

        $this->travelTo(CarbonImmutable::parse($today.' 10:00:00', $tz));

        try {
            $service->confirmCheckIn($unpaid, 'owner', $owner->id);
            $this->fail('Unpaid reservation must not be checked in.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('reservation', $e->errors());
        }

        // 2. Rejects paid but unallocated reservation
        $this->createCapturedPayment($unpaid);
        try {
            $service->confirmCheckIn($unpaid->fresh(), 'owner', $owner->id);
            $this->fail('Unallocated reservation must not be checked in.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('reservation', $e->errors());
        }

        // Allocate room
        ReservationRoomAllocation::query()->create([
            'reservation_id' => $unpaid->id,
            'property_room_id' => $room->id,
            'allocated_quantity' => 1,
        ]);

        // 3. Rejects check-in before 07:00 IST even if early arrival requested/approved
        $this->travelTo(CarbonImmutable::parse($today.' 06:30:00', $tz));
        $approved = $service->approveEarlyCheckIn($unpaid->fresh(), 'owner', $owner->id, 'Room ready from 07:30 IST.');
        $this->assertNotNull($approved->early_check_in_approved_at);
        $this->assertDatabaseHas('notification_deliveries', [
            'related_id' => $approved->id,
            'notifiable_id' => $approved->user_id,
            'template_code' => 'customer.reservation.early_check_in_approved.in_app',
        ]);
        $this->assertNull($approved->checked_in_at, 'Approving early check-in must NOT auto-check-in the guest.');

        try {
            $service->confirmCheckIn($approved, 'owner', $owner->id);
            $this->fail('Check-in before 07:00 IST must be rejected.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('reservation', $e->errors());
        }

        // 4. Rejects unapproved early check-in at 07:45 IST
        $unapprovedEarly = $this->createAllocatedPaidStay($today, $checkout, true, '07:30:00', true)['reservation'];
        $this->travelTo(CarbonImmutable::parse($today.' 07:45:00', $tz));
        try {
            $service->confirmCheckIn($unapprovedEarly, 'owner', $owner->id);
            $this->fail('Unapproved check-in before 09:00 IST must be rejected.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('reservation', $e->errors());
        }

        // 5. Permits approved early check-in at 07:45 IST with idempotency deduplication
        $result1 = DB::transaction(function () use ($service, $approved, $owner): array {
            $result = $service->confirmCheckIn($approved->fresh(), 'owner', $owner->id, 'ID verified at 07:45.', 'checkin-key-1');
            $this->assertDatabaseHas('notification_deliveries', [
                'related_id' => $approved->id,
                'notifiable_id' => $approved->user_id,
                'template_code' => 'customer.reservation.checked_in.in_app',
            ]);

            return $result;
        });
        $result2 = $service->confirmCheckIn($approved->fresh(), 'owner', $owner->id, 'Duplicate click', 'checkin-key-1');

        $this->assertFalse($result1['replayed']);
        $this->assertTrue($result2['replayed']);
        $this->assertSame(1, NotificationDelivery::query()->where('related_id', $approved->id)
            ->where('template_code', 'customer.reservation.checked_in.in_app')->count());
        $this->assertSame(ReservationFulfillmentStatus::CheckedIn, $result2['reservation']->fulfillment_status);
        $this->assertSame('ID verified at 07:45.', $result2['reservation']->check_in_notes);
        $this->assertSame(
            1,
            ReservationFulfillmentEvent::query()
                ->where('reservation_id', $approved->id)
                ->where('event_type', 'check_in_confirmed')
                ->count(),
        );
    }

    public function test_early_checkout_preserves_booking_dates_pricing_and_capacity(): void
    {
        $tz = 'Asia/Kolkata';
        $today = CarbonImmutable::now($tz)->toDateString();
        $checkout = CarbonImmutable::now($tz)->addDays(5)->toDateString();
        $setup = $this->createAllocatedPaidStay($today, $checkout);
        $reservation = $setup['reservation'];
        $owner = $setup['owner'];

        $this->travelTo(CarbonImmutable::parse($today.' 10:00:00', $tz));
        $service = app(ReservationFulfillmentService::class);
        $reservation = $service->confirmCheckIn($reservation, 'owner', $owner->id, 'Checked in')['reservation'];

        // Customer departs 3 days early
        $this->travelTo(CarbonImmutable::parse($today, $tz)->addDays(2)->setTime(11, 0));
        $checkedOut = $service->confirmCheckOut(
            $reservation,
            'owner',
            $owner->id,
            'Keycard returned at desk.',
            'Customer concluded project work early.',
            idempotencyKey: 'checkout-key-1',
        )['reservation'];

        $this->assertSame(ReservationFulfillmentStatus::CheckedOut, $checkedOut->fulfillment_status);
        $this->assertTrue((bool) $checkedOut->early_departure);
        $this->assertSame('early_departure', $checkedOut->departure_classification);
        $this->assertSame('Customer concluded project work early.', $checkedOut->departure_reason);
        $this->assertSame($today, $checkedOut->check_in_date->toDateString());
        $this->assertSame($checkout, $checkedOut->checkout_date->toDateString());
        $this->assertSame(200000, $checkedOut->total_amount_minor);
        $this->assertSame(1, $checkedOut->quantity);

        // Idempotency replay does not overwrite reason/timestamp
        $replayed = $service->confirmCheckOut(
            $checkedOut,
            'owner',
            $owner->id,
            'Second attempt',
            'Another reason',
            idempotencyKey: 'checkout-key-1',
        );
        $this->assertTrue($replayed['replayed']);
        $this->assertSame('Customer concluded project work early.', $replayed['reservation']->departure_reason);
    }

    public function test_cancellation_is_mutually_excluded_after_check_in_check_out_and_no_show(): void
    {
        $tz = 'Asia/Kolkata';
        $today = CarbonImmutable::now($tz)->toDateString();
        $checkout = CarbonImmutable::now($tz)->addDays(3)->toDateString();

        $setup = $this->createAllocatedPaidStay($today, $checkout);
        $reservation = $setup['reservation'];
        $customer = $setup['customer'];
        $owner = $setup['owner'];

        $this->travelTo(CarbonImmutable::parse($today.' 10:00:00', $tz));
        $service = app(ReservationFulfillmentService::class);
        $reservation = $service->confirmCheckIn($reservation, 'owner', $owner->id)['reservation'];

        // ReservationData and Resource report can_cancel = false
        $detail = app(ReservationData::class)->detail($reservation, 'customer');
        $this->assertFalse($detail['can_cancel']);

        $this->actingAs($customer)
            ->post(route('reservations.cancel', $reservation->booking_reference), ['reason' => 'Change of mind'])
            ->assertRedirect();
        $this->assertSame(ReservationStatus::Confirmed, $reservation->fresh()->status);

        // Owner cancellation also blocked
        $this->app['auth']->forgetGuards();
        $this->actingAs($owner, 'owner')
            ->post(route('owner.reservations.cancel', $reservation->booking_reference), ['reason' => 'Host request'])
            ->assertRedirect();
        $this->assertSame(ReservationStatus::Confirmed, $reservation->fresh()->status);

        // No-show booking cannot be cancelled either
        $noShowSetup = $this->createAllocatedPaidStay($today, $checkout);
        $service->reportNoShow($noShowSetup['reservation'], 'owner', $noShowSetup['owner']->id, 'Guest never showed up by noon.');
        $this->app['auth']->forgetGuards();
        $this->actingAs($noShowSetup['customer'])
            ->post(route('reservations.cancel', $noShowSetup['reservation']->booking_reference), ['reason' => 'Want refund'])
            ->assertRedirect();
        $this->assertSame(ReservationStatus::Confirmed, $noShowSetup['reservation']->fresh()->status);
    }

    public function test_no_show_protects_rooms_until_admin_confirmed_excludes_settlement_allows_dispute_and_gates_reviews(): void
    {
        $tz = 'Asia/Kolkata';
        $today = CarbonImmutable::now($tz)->subDays(3)->toDateString();
        $checkout = CarbonImmutable::now($tz)->subDay()->toDateString();

        $setup = $this->createAllocatedPaidStay($today, $checkout);
        $reservation = $setup['reservation'];
        $owner = $setup['owner'];
        $customer = $setup['customer'];
        $room = $setup['room'];
        $roomType = $setup['roomType'];
        $property = $setup['property'];
        $roomType->forceFill([
            'accommodation_mode' => PropertyRoomTypeMode::Private->value,
            'sharing_capacity' => 1,
            'max_guests_per_room' => 1,
        ])->save();
        $reservation->forceFill([
            'quantity_basis' => ReservationQuantityBasis::PrivateRooms->value,
            'snapshot_max_capacity' => 1,
            'snapshot_sharing_mode' => 'private',
        ])->save();
        $this->createEligibleFinancialProfile($owner);

        // Rejects reporting no-show BEFORE scheduled check-in time (when date is future/today morning)
        $futureSetup = $this->createAllocatedPaidStay(
            CarbonImmutable::now($tz)->addDay()->toDateString(),
            CarbonImmutable::now($tz)->addDays(3)->toDateString(),
        );
        try {
            app(ReservationFulfillmentService::class)->reportNoShow(
                $futureSetup['reservation'],
                'owner',
                $futureSetup['owner']->id,
                'Too early to declare no-show.',
            );
            $this->fail('No-show before scheduled check-in must fail.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('reservation', $e->errors());
        }

        // Seed initial room allocation history so we can verify it stays active pending admin review
        $reservation->forceFill([
            'room_allocation_history' => [[
                'property_room_id' => $room->id,
                'room_number' => $room->room_number,
                'floor_number' => $room->floor_number,
                'allocated_quantity' => 1,
                'status' => 'active',
                'action' => 'initial_allocation',
                'previous_rooms' => [],
                'replaced_by_rooms' => [],
                'allocated_at' => now()->subDays(4)->toISOString(),
                'released_at' => null,
            ]],
        ])->save();

        // Report no-show on past-due stay (unconfirmed partner report)
        $service = app(ReservationFulfillmentService::class);
        $noShowRes = $service->reportNoShow(
            $reservation,
            'owner',
            $owner->id,
            'Guest did not arrive and phone was unreachable.',
            'noshow-1',
        )['reservation'];

        $this->assertSame(ReservationFulfillmentStatus::NoShow, $noShowRes->fulfillment_status);
        $this->assertNull($noShowRes->no_show_confirmed_at);
        $this->assertNotNull($noShowRes->fulfillment_review_reason);

        // Unconfirmed no-show MUST preserve physical room allocation & keep stay capacity consumed
        $this->assertSame(1, ReservationRoomAllocation::query()->where('reservation_id', $noShowRes->id)->count());
        $availability = app(ReservationAvailabilityService::class)->stayCapacity($roomType, $today, $checkout, 1);
        $this->assertFalse($availability['available']);

        // Another confirmed reservation must NOT be allowed to claim that physical room while unconfirmed
        $otherCustomer = $this->createCustomerUser();
        $competingReservation = Reservation::factory()->confirmed()->create([
            'property_id' => $property->id,
            'property_room_type_id' => $roomType->id,
            'user_id' => $otherCustomer->id,
            'status' => ReservationStatus::Confirmed,
            'check_in_date' => $today,
            'checkout_date' => $checkout,
            'total_amount_minor' => 200000,
            'original_amount_minor' => 200000,
            'quantity' => 1,
            'quantity_basis' => ReservationQuantityBasis::PrivateRooms->value,
        ]);

        try {
            app(SaveReservationAllocations::class)->execute($owner, $competingReservation, [
                'allocations' => [['property_room_id' => $room->id, 'allocated_quantity' => 1]],
            ]);
            $this->fail('Competing reservation must not claim physical room held by unconfirmed no-show.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('allocations', $e->errors());
        }

        // Excluded from settlement calculation while pending admin resolution
        $eligible = app(SettlementCalculationService::class)->getEligibleReservations($owner);
        $this->assertFalse($eligible->contains('id', $noShowRes->id));

        // Admin overturn restores awaiting_arrival WITH the original physical room allocation still intact
        $admin = Admin::factory()->role(AdminRole::Operations)->withTwoFactor()->create();
        $overturned = $service->adminCorrectFulfillment(
            $noShowRes->fresh(),
            $admin,
            'overturn_no_show',
            'Guest called ahead regarding late train arrival.',
        );
        $this->assertSame(ReservationFulfillmentStatus::AwaitingArrival, $overturned->fulfillment_status);
        $this->assertNull($overturned->no_show_reported_at);
        $this->assertNull($overturned->fulfillment_review_reason);
        $this->assertSame(1, ReservationRoomAllocation::query()->where('reservation_id', $overturned->id)->count());

        // Re-report no-show to continue dispute, review gate, and admin confirmation checks
        $noShowRes = $service->reportNoShow(
            $overturned->fresh(),
            'owner',
            $owner->id,
            'Guest still did not arrive after extended late-arrival window.',
            'noshow-2',
        )['reservation'];
        $this->assertSame(1, ReservationRoomAllocation::query()->where('reservation_id', $noShowRes->id)->count());

        // Customer can file FulfillmentDispute case via web endpoint
        $this->actingAs($customer)
            ->post(route('reservations.report-problem', $noShowRes->booking_reference), [
                'category' => CaseCategory::FulfillmentDispute->value,
                'description' => 'I arrived at 11 AM and reception turned me away.',
            ])
            ->assertRedirect();

        $this->assertDatabaseHas('customer_protection_cases', [
            'reservation_id' => $noShowRes->id,
            'category' => CaseCategory::FulfillmentDispute->value,
        ]);

        // Close the open complaint temporarily to isolate review gate check
        CustomerProtectionCase::query()->where('reservation_id', $noShowRes->id)->delete();

        // While no_show_confirmed_at is null (partner-reported dispute open/unconfirmed), customer can STILL review past checkout
        $reviewService = app(ReviewEligibilityService::class);
        $beforeConfirm = $reviewService->checkEligibility($noShowRes->fresh(), $customer);
        $this->assertTrue($beforeConfirm->isEligible);

        // Once Admin confirms no-show, active room allocation is released while preserving history, and review eligibility is blocked
        $confirmedNoShow = $service->adminCorrectFulfillment(
            $noShowRes->fresh(),
            $admin,
            'confirm_no_show',
            'Call logs and CCTV confirmed guest never arrived.',
        );
        $this->assertNotNull($confirmedNoShow->no_show_confirmed_at);
        $this->assertNull($confirmedNoShow->fulfillment_review_reason);
        $this->assertSame(0, ReservationRoomAllocation::query()->where('reservation_id', $confirmedNoShow->id)->count());
        $history = $confirmedNoShow->resolvedRoomStayHistory();
        $this->assertNotEmpty($history);
        $this->assertSame($room->room_number, $history[0]['room_number']);
        $this->assertSame('released', $history[0]['status']);
        $this->assertNotNull($history[0]['released_at']);

        $afterConfirm = $reviewService->checkEligibility($confirmedNoShow, $customer);
        $this->assertFalse($afterConfirm->isEligible);
        $this->assertStringContainsString('no-show', strtolower($afterConfirm->reason));
    }

    public function test_admin_corrections_audit_immutability_and_settlement_reversal_guard(): void
    {
        $tz = 'Asia/Kolkata';
        $today = CarbonImmutable::now($tz)->subDays(5)->toDateString();
        $checkout = CarbonImmutable::now($tz)->subDays(3)->toDateString();

        $setup = $this->createAllocatedPaidStay($today, $checkout);
        $reservation = $setup['reservation'];
        $owner = $setup['owner'];
        $financialProfile = $this->createEligibleFinancialProfile($owner);

        $financeAdmin = Admin::factory()->role(AdminRole::Finance)->withTwoFactor()->create();
        $opsAdmin = Admin::factory()->role(AdminRole::Operations)->withTwoFactor()->create();
        $service = app(ReservationFulfillmentService::class);

        $this->travelTo(CarbonImmutable::parse($checkout.' 07:30:00', $tz));
        $reservation = $service->confirmCheckIn($reservation, 'admin', $opsAdmin->id, 'Verified arrival log', adminOverride: true, overrideReason: 'Backdated arrival entry')['reservation'];
        $reservation = $service->confirmCheckOut($reservation, 'owner', $owner->id)['reservation'];

        // Audit event model enforces append-only immutability
        $event = ReservationFulfillmentEvent::query()->where('reservation_id', $reservation->id)->firstOrFail();
        try {
            $event->forceFill(['notes' => 'Tampered'])->save();
            $this->fail('ReservationFulfillmentEvent update must throw LogicException.');
        } catch (LogicException) {
            $this->assertTrue(true);
        }

        // Advance past settlement hold window and create an active settlement
        $this->travelTo(CarbonImmutable::now($tz)->addDays(2));
        $settlement = app(CreatePartnerSettlement::class)->execute($owner, $financeAdmin, [$reservation->id]);
        $this->assertNotNull($settlement);

        // Reversing check-out must be BLOCKED once settlement exists
        try {
            $service->adminCorrectFulfillment(
                $reservation->fresh(),
                $opsAdmin,
                'reverse_check_out',
                'Attempting illegal reversal after settlement created.',
            );
            $this->fail('Checkout reversal must be blocked when settlement exists.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('settlement', $e->errors());
        }

        // Flag review required and ensure status is updated cleanly
        $flagged = $service->adminCorrectFulfillment(
            $reservation->fresh(),
            $opsAdmin,
            'flag_review_required',
            'Flagged for operational audit verification.',
        );
        $this->assertSame(ReservationFulfillmentStatus::ReviewRequired, $flagged->fulfillment_status);
        $this->assertSame(
            'Flagged for operational audit verification.',
            $flagged->fulfillment_review_reason,
        );
    }

    public function test_legacy_unrecorded_stays_remain_settleable_and_customer_never_sees_room_numbers(): void
    {
        $tz = 'Asia/Kolkata';
        $setup = $this->createAllocatedPaidStay(
            CarbonImmutable::now($tz)->subDays(6)->toDateString(),
            CarbonImmutable::now($tz)->subDays(3)->toDateString(),
        );
        $reservation = $setup['reservation'];
        $owner = $setup['owner'];
        $customer = $setup['customer'];
        $this->createEligibleFinancialProfile($owner);

        // Simulate historical reservation prior to CG-03: fulfillment_status = null, checked_in_at = null, checked_out_at = null
        $reservation->forceFill([
            'fulfillment_status' => null,
            'checked_in_at' => null,
            'checked_out_at' => null,
            'check_in_notes' => 'Internal desk note: VIP guest',
            'checkout_notes' => 'Internal checkout inspection note',
        ])->save();

        // Settlement eligibility preserves legacy null stays after hold period
        $eligible = app(SettlementCalculationService::class)->getEligibleReservations($owner);
        $this->assertTrue($eligible->contains('id', $reservation->id));

        // Customer web payload hides allocated physical rooms and internal desk notes
        $customerDetail = app(ReservationData::class)->detail($reservation->fresh(['allocations.room', 'property', 'roomType']), 'customer');
        $this->assertArrayNotHasKey('allocated_rooms', $customerDetail);
        $this->assertArrayNotHasKey('room_history', $customerDetail);
        $this->assertNull($customerDetail['check_in_notes']);
        $this->assertNull($customerDetail['checkout_notes']);
    }

    public function test_overdue_scheduled_command_alerts_partners_without_mutating_fulfillment_state(): void
    {
        $tz = 'Asia/Kolkata';
        $yesterday = CarbonImmutable::now($tz)->subDay()->toDateString();
        $tomorrow = CarbonImmutable::now($tz)->addDay()->toDateString();

        $overdueArrival = $this->createAllocatedPaidStay($yesterday, $tomorrow)['reservation'];

        $this->travelTo(CarbonImmutable::now($tz)->setTime(11, 0));
        $this->artisan('malon:send-notification-reminders')->assertSuccessful();

        $overdueArrival->refresh();
        $this->assertNull($overdueArrival->checked_in_at);
        $this->assertNull($overdueArrival->checked_out_at);
        $this->assertNull($overdueArrival->no_show_reported_at);
        $this->assertNotSame(ReservationFulfillmentStatus::NoShow, $overdueArrival->fulfillment_status);

        $this->assertTrue(
            NotificationDelivery::query()
                ->where('template_code', 'like', 'partner.fulfillment_overdue_alert.%')
                ->where('related_reference', $overdueArrival->booking_reference)
                ->exists(),
        );
    }

    public function test_currently_checked_in_overdue_checkout_is_held_from_settlement_until_checked_out_while_legacy_remains_eligible(): void
    {
        $tz = 'Asia/Kolkata';
        $checkIn = CarbonImmutable::now($tz)->subDays(5)->toDateString();
        $checkout = CarbonImmutable::now($tz)->subDays(2)->toDateString();

        $setup = $this->createAllocatedPaidStay($checkIn, $checkout);
        $reservation = $setup['reservation'];
        $owner = $setup['owner'];
        $financialProfile = $this->createEligibleFinancialProfile($owner);

        $opsAdmin = Admin::factory()->role(AdminRole::Operations)->withTwoFactor()->create();
        $financeAdmin = Admin::factory()->role(AdminRole::Finance)->withTwoFactor()->create();
        $service = app(ReservationFulfillmentService::class);

        // Guest checked in on time, but checkout is now overdue (> 24h past scheduled checkout 08:00 IST) with checked_out_at = null
        $this->travelTo(CarbonImmutable::parse($checkIn.' 10:00:00', $tz));
        $checkedIn = $service->confirmCheckIn($reservation, 'owner', $owner->id)['reservation'];

        $this->travelBack();
        $settlementService = app(SettlementCalculationService::class);

        // Held from settlement calculation until checkout is recorded
        $eligibleBeforeCheckout = $settlementService->getEligibleReservations($owner);
        $this->assertFalse($eligibleBeforeCheckout->contains('id', $checkedIn->id));

        // Even if a draft settlement references this checked-in-pending-checkout reservation, Approve & Release block it
        $payment = $checkedIn->payments()->firstOrFail();
        $draftSettlement = PartnerSettlement::query()->create([
            'settlement_reference' => 'SET-QA-'.Str::upper(Str::random(6)),
            'owner_id' => $owner->id,
            'owner_financial_profile_id' => $financialProfile->id,
            'period_start' => $checkIn,
            'period_end' => $checkout,
            'currency' => 'INR',
            'gross_booking_value_minor' => 200000,
            'commission_amount_minor' => 20000,
            'commission_tax_amount_minor' => 3600,
            'statutory_deductions_minor' => 2000,
            'refund_adjustments_minor' => 0,
            'relocation_adjustments_minor' => 0,
            'other_adjustments_minor' => 0,
            'net_settlement_amount_minor' => 170000,
            'status' => SettlementStatus::Draft,
        ]);
        PartnerSettlementItem::query()->create([
            'partner_settlement_id' => $draftSettlement->id,
            'reservation_id' => $checkedIn->id,
            'reservation_payment_id' => $payment->id,
            'item_type' => SettlementItemType::BookingPayable,
            'gross_amount_minor' => 200000,
            'commission_amount_minor' => 20000,
            'commission_tax_amount_minor' => 3600,
            'tax_deduction_minor' => 2000,
            'refund_deduction_minor' => 0,
            'net_payable_minor' => 170000,
        ]);

        try {
            app(ApprovePartnerSettlement::class)->execute($draftSettlement, $financeAdmin);
            $this->fail('ApprovePartnerSettlement must reject a checked-in reservation awaiting checkout.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('settlement', $e->errors());
        }

        // Remove temporary blocked settlement so eligibility check after resolution is isolated
        $draftSettlement->items()->delete();
        $draftSettlement->delete();

        // Resolving overdue checkout via admin override_check_out unlocks settlement eligibility
        $checkedOut = $service->adminCorrectFulfillment(
            $checkedIn->fresh(),
            $opsAdmin,
            'override_check_out',
            'Guest confirmed departure with reception and returned keys.',
        );
        $this->assertSame(ReservationFulfillmentStatus::CheckedOut, $checkedOut->fulfillment_status);
        $this->assertTrue($settlementService->getEligibleReservations($owner)->contains('id', $checkedOut->id));

        // ReviewRequired holds settlement and clear_review_required restores settleability
        $flagged = $service->adminCorrectFulfillment($checkedOut->fresh(), $opsAdmin, 'flag_review_required', 'Verify late key handover log.');
        $this->assertFalse($settlementService->getEligibleReservations($owner)->contains('id', $flagged->id));
        $cleared = $service->adminCorrectFulfillment($flagged->fresh(), $opsAdmin, 'clear_review_required', 'Key handover log verified clean.');
        $this->assertSame(ReservationFulfillmentStatus::CheckedOut, $cleared->fulfillment_status);
        $this->assertTrue($settlementService->getEligibleReservations($owner)->contains('id', $cleared->id));

        // Legacy unrecorded reservation (fulfillment_status = null, checked_in_at = null, checked_out_at = null) remains settleable
        $legacySetup = $this->createAllocatedPaidStay($checkIn, $checkout);
        $this->createEligibleFinancialProfile($legacySetup['owner']);
        $legacySetup['reservation']->forceFill([
            'fulfillment_status' => null,
            'checked_in_at' => null,
            'checked_out_at' => null,
        ])->save();
        $this->assertTrue($settlementService->getEligibleReservations($legacySetup['owner'])->contains('id', $legacySetup['reservation']->id));
    }

    public function test_customer_rights_remain_accessible_after_check_in_check_out_and_no_show(): void
    {
        $tz = 'Asia/Kolkata';
        $today = CarbonImmutable::now($tz)->subDays(2)->toDateString();
        $checkout = CarbonImmutable::now($tz)->addDays(2)->toDateString();

        $service = app(ReservationFulfillmentService::class);
        $dataService = app(ReservationData::class);

        // 1. Checked-in stay: cancellation disabled, refund request + protection case + support ticket + relocation remain open
        $checkedInSetup = $this->createAllocatedPaidStay($today, $checkout);
        $this->travelTo(CarbonImmutable::parse($today.' 10:00:00', $tz));
        $checkedInRes = $service->confirmCheckIn($checkedInSetup['reservation'], 'owner', $checkedInSetup['owner']->id)['reservation'];
        $checkedInCustomer = $checkedInSetup['customer'];

        $this->assertFalse($dataService->detail($checkedInRes, 'customer')['can_cancel']);
        $this->actingAs($checkedInCustomer)
            ->post(route('reservations.report-problem', $checkedInRes->booking_reference), [
                'category' => CaseCategory::RefundRequest->value,
                'description' => 'Need early departure refund assistance due to emergency.',
            ])
            ->assertRedirect();
        $this->assertDatabaseHas('customer_protection_cases', [
            'reservation_id' => $checkedInRes->id,
            'category' => CaseCategory::RefundRequest->value,
        ]);

        // Relocation offer remains acceptable on a checked-in confirmed stay
        $destOwner = $this->createActiveOwner();
        $destProperty = $this->createBookableProperty($destOwner, foodProvided: true);
        $destProperty->forceFill(['city_id' => $checkedInSetup['property']->city_id])->save();
        $destRoomType = $this->createBookableRoomType($destProperty);
        $this->createActiveRoom($destProperty, $destRoomType, 'D-101');
        $relocCase = CustomerProtectionCase::query()->where('reservation_id', $checkedInRes->id)->firstOrFail();
        $relocAdmin = Admin::factory()->role(AdminRole::Operations)->withTwoFactor()->create();

        $offer = ReservationRelocation::query()->create([
            'customer_protection_case_id' => $relocCase->id,
            'source_reservation_id' => $checkedInRes->id,
            'destination_owner_id' => $destOwner->id,
            'destination_property_id' => $destProperty->id,
            'destination_room_type_id' => $destRoomType->id,
            'status' => RelocationStatus::Offered,
            'offered_quantity' => 1,
            'offered_check_in_date' => $today,
            'offered_checkout_date' => $checkout,
            'original_amount_minor' => $checkedInRes->total_amount_minor,
            'alternative_amount_minor' => $checkedInRes->total_amount_minor,
            'price_difference_minor' => 0,
            'offer_expires_at' => now()->addHours(12),
            'destination_owner_accepted_at' => now(),
            'created_by_admin_id' => $relocAdmin->id,
        ]);
        $accepted = app(ProcessRelocationDecision::class)->execute($offer, $checkedInCustomer, 'accepted');
        $this->assertSame(RelocationStatus::Accepted, $accepted->status);
        $this->assertNotNull($accepted->replacement_reservation_id);

        // 2. Checked-out (early departure) stay: customer can file protection case (Web & API) + general support ticket
        $earlySetup = $this->createAllocatedPaidStay($today, $checkout);
        $earlyIn = $service->confirmCheckIn($earlySetup['reservation'], 'owner', $earlySetup['owner']->id)['reservation'];
        $this->travelTo(CarbonImmutable::now($tz)->addHours(4));
        $earlyOut = $service->confirmCheckOut($earlyIn, 'owner', $earlySetup['owner']->id, 'Keys returned', 'Departed early')['reservation'];

        $this->assertFalse($dataService->detail($earlyOut, 'customer')['can_cancel']);
        $this->app['auth']->forgetGuards();
        $this->actingAs($earlySetup['customer'], 'web')
            ->post(route('support.tickets.store'), [
                'subject' => 'Early departure support inquiry',
                'category' => 'booking_issue',
                'priority' => 'high',
                'message' => 'Requesting review of my early departure billing details.',
                'booking_reference' => $earlyOut->booking_reference,
            ])
            ->assertRedirect()
            ->assertSessionHasNoErrors();
        $this->assertDatabaseHas('support_tickets', [
            'reservation_id' => $earlyOut->id,
            'user_id' => $earlySetup['customer']->id,
        ]);

        $this->app['auth']->forgetGuards();
        $this->withToken($earlySetup['customer']->createToken('rights-test')->plainTextToken)
            ->postJson('/api/v1/customer/cases', [
                'booking_reference' => $earlyOut->booking_reference,
                'category' => CaseCategory::FoodNotProvided->value,
                'description' => 'Meals were unavailable prior to early departure from property.',
            ])
            ->assertCreated();
        $this->flushHeaders();
        $this->app['auth']->forgetGuards();

        // 3. Partner-reported no-show stay: fulfillment dispute & support ticket remain accessible
        $noShowSetup = $this->createAllocatedPaidStay($today, $checkout);
        $noShowRes = $service->reportNoShow($noShowSetup['reservation'], 'owner', $noShowSetup['owner']->id, 'Host reported guest missed scheduled arrival window.')['reservation'];
        $this->actingAs($noShowSetup['customer'], 'web')
            ->post(route('reservations.report-problem', $noShowRes->booking_reference), [
                'category' => CaseCategory::FulfillmentDispute->value,
                'description' => 'I arrived on time and informed host of transit delay.',
            ])
            ->assertRedirect()
            ->assertSessionHasNoErrors();
        $this->assertDatabaseHas('customer_protection_cases', [
            'reservation_id' => $noShowRes->id,
            'category' => CaseCategory::FulfillmentDispute->value,
        ]);
    }

    public function test_admin_fulfillment_correction_authorization_and_audit_metadata(): void
    {
        $tz = 'Asia/Kolkata';
        $today = CarbonImmutable::now($tz)->subDays(2)->toDateString();
        $checkout = CarbonImmutable::now($tz)->addDay()->toDateString();

        $setup = $this->createAllocatedPaidStay($today, $checkout);
        $reservation = $setup['reservation'];
        $service = app(ReservationFulfillmentService::class);
        $this->travelTo(CarbonImmutable::parse($today.' 12:00:00', $tz));
        $noShowRes = $service->reportNoShow($reservation, 'owner', $setup['owner']->id, 'Guest did not arrive at scheduled hour.')['reservation'];

        // Unauthorized CustomerSupport admin sees read-only oversight (canManageFulfillment = false) and gets 403 on POST
        $supportAdmin = Admin::factory()->role(AdminRole::CustomerSupport)->withTwoFactor()->create();
        $this->actingAs($supportAdmin, 'admin')
            ->get(route('admin.reservations.show', $noShowRes->booking_reference))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->where('canManageFulfillment', false));

        $this->actingAs($supportAdmin, 'admin')
            ->post(route('admin.reservations.fulfillment.correct', $noShowRes->booking_reference), [
                'action' => 'overturn_no_show',
                'reason' => 'Unauthorized support staff attempting override.',
            ])
            ->assertForbidden();

        // Finance admin also receives 403 on fulfillment correction endpoint
        $financeAdmin = Admin::factory()->role(AdminRole::Finance)->withTwoFactor()->create();
        $this->app['auth']->forgetGuards();
        $this->actingAs($financeAdmin, 'admin')
            ->post(route('admin.reservations.fulfillment.correct', $noShowRes->booking_reference), [
                'action' => 'overturn_no_show',
                'reason' => 'Unauthorized finance staff attempting override.',
            ])
            ->assertForbidden();

        // Authorized Operations admin must supply >=10 char reason; valid submission records previous & resulting metadata
        $opsAdmin = Admin::factory()->role(AdminRole::Operations)->withTwoFactor()->create();
        $this->app['auth']->forgetGuards();
        $this->actingAs($opsAdmin, 'admin')
            ->post(route('admin.reservations.fulfillment.correct', $noShowRes->booking_reference), [
                'action' => 'overturn_no_show',
                'reason' => 'short',
            ])
            ->assertSessionHasErrors('reason');

        $this->actingAs($opsAdmin, 'admin')
            ->post(route('admin.reservations.fulfillment.correct', $noShowRes->booking_reference), [
                'action' => 'overturn_no_show',
                'reason' => 'Verified guest check-in confirmation call with property.',
                'notes' => 'Ticket #QA-101 resolved',
            ])
            ->assertRedirect();

        $event = ReservationFulfillmentEvent::query()
            ->where('reservation_id', $noShowRes->id)
            ->where('event_type', 'admin_overturn_no_show')
            ->firstOrFail();

        $this->assertSame('no_show', $event->previous_status);
        $this->assertSame('awaiting_arrival', $event->new_status);
        $this->assertSame('no_show', $event->metadata['previous']['fulfillment_status'] ?? null);
        $this->assertSame('awaiting_arrival', $event->metadata['resulting']['fulfillment_status'] ?? null);
    }
}
