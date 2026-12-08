<?php

declare(strict_types=1);

namespace Tests\Feature\Reservations;

use App\Actions\Financial\CreatePartnerSettlement;
use App\Actions\Reservations\ReservationLifecycle;
use App\Actions\Reservations\SaveReservationAllocations;
use App\Enums\AdminRole;
use App\Enums\FinancialOnboardingStatus;
use App\Enums\LinkedAccountStatus;
use App\Enums\PropertyRoomTypeMode;
use App\Enums\ReservationFulfillmentStatus;
use App\Enums\ReservationQuantityBasis;
use App\Enums\ReservationStatus;
use App\Models\Admin;
use App\Models\Owner;
use App\Models\OwnerFinancialProfile;
use App\Models\Reservation;
use App\Models\ReservationFulfillmentEvent;
use App\Models\ReservationRoomAllocation;
use App\Services\Reservations\ReservationFulfillmentService;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Tests\Support\ReservationTestHelpers;
use Tests\TestCase;

class MySqlReservationFulfillmentConcurrencyTest extends TestCase
{
    use ReservationTestHelpers;

    protected function setUp(): void
    {
        parent::setUp();

        if (DB::getDriverName() !== 'mysql'
            || ! str_ends_with((string) DB::getDatabaseName(), '_test')) {
            $this->markTestSkipped('Requires an isolated MySQL database ending in _test.');
        }
    }

    private function lockConnection(): string
    {
        $connName = 'mysql_fulfillment_lock_conn';
        Config::set(
            'database.connections.'.$connName,
            Config::get('database.connections.'.DB::getDefaultConnection()),
        );

        return $connName;
    }

    /**
     * @return array{owner: Owner, reservation: Reservation}
     */
    private function createPaidAllocatedStay(string $checkIn, string $checkout): array
    {
        $owner = $this->createActiveOwner();
        $property = $this->createBookableProperty($owner);
        $roomType = $this->createBookableRoomType($property);
        $room = $this->createActiveRoom($property, $roomType, 'M-'.Str::upper(Str::random(4)));
        $customer = $this->createCustomerUser();

        $reservation = Reservation::factory()->confirmed()->create([
            'property_id' => $property->id,
            'property_room_type_id' => $roomType->id,
            'user_id' => $customer->id,
            'status' => ReservationStatus::Confirmed,
            'check_in_date' => $checkIn,
            'checkout_date' => $checkout,
            'total_amount_minor' => 250000,
            'original_amount_minor' => 250000,
            'net_partner_payable_minor' => 210000,
            'quantity' => 1,
        ]);

        $this->createCapturedPayment($reservation);
        ReservationRoomAllocation::query()->create([
            'reservation_id' => $reservation->id,
            'property_room_id' => $room->id,
            'allocated_quantity' => 1,
        ]);

        return ['owner' => $owner, 'reservation' => $reservation->fresh()];
    }

    public function test_mysql_check_in_acquires_pessimistic_lock_and_deduplicates_idempotency(): void
    {
        $tz = 'Asia/Kolkata';
        $today = CarbonImmutable::now($tz)->toDateString();
        $checkout = CarbonImmutable::now($tz)->addDays(3)->toDateString();
        ['owner' => $owner, 'reservation' => $reservation] = $this->createPaidAllocatedStay($today, $checkout);

        $this->travelTo(CarbonImmutable::parse($today.' 10:00:00', $tz));
        $service = app(ReservationFulfillmentService::class);

        $connName = $this->lockConnection();
        $lockConn = DB::connection($connName);
        $lockConn->beginTransaction();
        $lockConn->table('reservations')->where('id', $reservation->id)->lockForUpdate()->first();
        DB::statement('SET SESSION innodb_lock_wait_timeout = 1');

        $timedOut = false;
        try {
            $service->confirmCheckIn($reservation, 'owner', $owner->id, 'Blocked under lock', 'mysql-checkin-1');
        } catch (QueryException $e) {
            $timedOut = str_contains($e->getMessage(), '1205') || str_contains($e->getMessage(), 'Lock wait timeout');
        } finally {
            $lockConn->rollBack();
            DB::purge($connName);
            DB::statement('SET SESSION innodb_lock_wait_timeout = 50');
        }

        $this->assertTrue($timedOut, 'confirmCheckIn did not contend on MySQL row lock.');

        $first = $service->confirmCheckIn($reservation->fresh(), 'owner', $owner->id, 'ID checked', 'mysql-checkin-1');
        $second = $service->confirmCheckIn($reservation->fresh(), 'owner', $owner->id, 'Duplicate', 'mysql-checkin-1');

        $this->assertFalse($first['replayed']);
        $this->assertTrue($second['replayed']);
        $this->assertSame(
            1,
            ReservationFulfillmentEvent::query()
                ->where('reservation_id', $reservation->id)
                ->where('event_type', 'check_in_confirmed')
                ->count(),
        );
    }

    public function test_mysql_check_in_and_cancellation_are_mutually_exclusive(): void
    {
        $tz = 'Asia/Kolkata';
        $today = CarbonImmutable::now($tz)->toDateString();
        $checkout = CarbonImmutable::now($tz)->addDays(3)->toDateString();
        ['owner' => $owner, 'reservation' => $reservation] = $this->createPaidAllocatedStay($today, $checkout);

        $this->travelTo(CarbonImmutable::parse($today.' 10:00:00', $tz));
        $service = app(ReservationFulfillmentService::class);
        $checkedIn = $service->confirmCheckIn($reservation, 'owner', $owner->id)['reservation'];

        $this->expectException(ValidationException::class);
        app(ReservationLifecycle::class)->cancel($checkedIn->user, $checkedIn, 'Attempt cancel after check-in');
    }

    public function test_mysql_check_out_and_no_show_races_serialize_cleanly(): void
    {
        $tz = 'Asia/Kolkata';
        $past = CarbonImmutable::now($tz)->subDays(2)->toDateString();
        $future = CarbonImmutable::now($tz)->addDays(2)->toDateString();
        ['owner' => $owner, 'reservation' => $reservation] = $this->createPaidAllocatedStay($past, $future);

        $reservation->roomType()->update([
            'accommodation_mode' => PropertyRoomTypeMode::Private->value,
            'sharing_capacity' => 1,
            'max_guests_per_room' => 1,
        ]);
        $reservation->forceFill([
            'quantity_basis' => ReservationQuantityBasis::PrivateRooms->value,
            'snapshot_max_capacity' => 1,
            'snapshot_sharing_mode' => 'private',
        ])->save();

        $service = app(ReservationFulfillmentService::class);
        $this->travelTo(CarbonImmutable::now($tz)->setTime(11, 0));

        // 1. Report no-show first -> subsequent check-in must fail cleanly AND physical room allocation must stay protected
        $noShow = $service->reportNoShow($reservation->fresh(), 'owner', $owner->id, 'Guest did not arrive at property.', 'mysql-noshow-1')['reservation'];
        $this->assertSame(ReservationFulfillmentStatus::NoShow, $noShow->fulfillment_status);
        $this->assertSame(1, ReservationRoomAllocation::query()->where('reservation_id', $noShow->id)->count());

        $competingReservation = Reservation::factory()->confirmed()->create([
            'property_id' => $noShow->property_id,
            'property_room_type_id' => $noShow->property_room_type_id,
            'user_id' => $this->createCustomerUser()->id,
            'status' => ReservationStatus::Confirmed,
            'check_in_date' => $past,
            'checkout_date' => $future,
            'total_amount_minor' => 250000,
            'original_amount_minor' => 250000,
            'quantity' => 1,
            'quantity_basis' => ReservationQuantityBasis::PrivateRooms->value,
        ]);
        $allocationBlocked = false;
        try {
            app(SaveReservationAllocations::class)->execute($owner, $competingReservation, [
                'allocations' => [['property_room_id' => $noShow->property->rooms()->firstOrFail()->id, 'allocated_quantity' => 1]],
            ]);
        } catch (ValidationException) {
            $allocationBlocked = true;
        }
        $this->assertTrue($allocationBlocked);

        $checkInBlocked = false;
        try {
            $service->confirmCheckIn($noShow->fresh(), 'owner', $owner->id);
        } catch (ValidationException) {
            $checkInBlocked = true;
        }
        $this->assertTrue($checkInBlocked);

        // 2. Overturn via admin -> original allocation remains intact -> check in + check out idempotently
        $opsAdmin = Admin::factory()->role(AdminRole::Operations)->withTwoFactor()->create();
        $overturned = $service->adminCorrectFulfillment($noShow->fresh(), $opsAdmin, 'overturn_no_show', 'Guest presented reception slip.');
        $this->assertSame(1, ReservationRoomAllocation::query()->where('reservation_id', $overturned->id)->count());

        $checkedIn = $service->confirmCheckIn($overturned->fresh(), 'owner', $owner->id)['reservation'];
        $out1 = $service->confirmCheckOut($checkedIn, 'owner', $owner->id, 'Checked out', 'Normal', idempotencyKey: 'mysql-out-1');
        $out2 = $service->confirmCheckOut($out1['reservation']->fresh(), 'owner', $owner->id, 'Retry', 'Retry', idempotencyKey: 'mysql-out-1');

        $this->assertFalse($out1['replayed']);
        $this->assertTrue($out2['replayed']);
        $this->assertSame(
            1,
            ReservationFulfillmentEvent::query()
                ->where('reservation_id', $reservation->id)
                ->whereIn('event_type', ['check_out_confirmed', 'early_departure_recorded'])
                ->count(),
        );
    }

    public function test_mysql_checkout_reversal_blocked_when_active_settlement_exists(): void
    {
        $tz = 'Asia/Kolkata';
        $past = CarbonImmutable::now($tz)->subDays(5)->toDateString();
        $checkout = CarbonImmutable::now($tz)->subDays(3)->toDateString();
        ['owner' => $owner, 'reservation' => $reservation] = $this->createPaidAllocatedStay($past, $checkout);

        OwnerFinancialProfile::query()->create([
            'owner_id' => $owner->id,
            'legal_business_name' => 'MySQL Test Stays Pvt Ltd',
            'business_constitution' => 'private_limited',
            'pan_number' => 'MYSQL1234F',
            'pan_verified_at' => now(),
            'gst_registered' => false,
            'supplier_legal_classification' => 'unregistered',
            'razorpay_account_id' => 'acc_mysql_'.Str::random(8),
            'linked_account_status' => LinkedAccountStatus::Active,
            'bank_beneficiary_name' => 'MySQL Stays',
            'bank_account_number_masked' => '•••• •••• 1111',
            'bank_ifsc' => 'HDFC0001234',
            'bank_name' => 'HDFC Bank',
            'onboarding_status' => FinancialOnboardingStatus::Active,
            'verified_at' => now(),
        ]);

        $financeAdmin = Admin::factory()->role(AdminRole::Finance)->withTwoFactor()->create();
        $opsAdmin = Admin::factory()->role(AdminRole::Operations)->withTwoFactor()->create();
        $service = app(ReservationFulfillmentService::class);

        $this->travelTo(CarbonImmutable::parse($checkout.' 07:30:00', $tz));
        $checkedIn = $service->confirmCheckIn($reservation, 'admin', $opsAdmin->id, 'Verified historical entry', adminOverride: true, overrideReason: 'Historical backfill')['reservation'];
        $checkedOut = $service->confirmCheckOut($checkedIn, 'owner', $owner->id)['reservation'];

        $this->travelTo(CarbonImmutable::now($tz)->addDays(2));
        app(CreatePartnerSettlement::class)->execute($owner, $financeAdmin, [$checkedOut->id]);

        $this->expectException(ValidationException::class);
        $service->adminCorrectFulfillment(
            $checkedOut->fresh(),
            $opsAdmin,
            'reverse_check_out',
            'Testing MySQL reversal guard after settlement item creation.',
        );
    }

    public function test_mysql_admin_confirm_no_show_releases_room_allocation_and_preserves_history(): void
    {
        $tz = 'Asia/Kolkata';
        $past = CarbonImmutable::now($tz)->subDays(2)->toDateString();
        $future = CarbonImmutable::now($tz)->addDays(2)->toDateString();
        ['owner' => $owner, 'reservation' => $reservation] = $this->createPaidAllocatedStay($past, $future);

        $room = $reservation->property->rooms()->firstOrFail();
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
                'allocated_at' => now()->subDays(3)->toISOString(),
                'released_at' => null,
            ]],
        ])->save();

        $service = app(ReservationFulfillmentService::class);
        $this->travelTo(CarbonImmutable::now($tz)->setTime(11, 0));

        $reported = $service->reportNoShow($reservation->fresh(), 'owner', $owner->id, 'Guest absent past scheduled arrival window.', 'mysql-noshow-confirm-1')['reservation'];
        $this->assertSame(1, ReservationRoomAllocation::query()->where('reservation_id', $reported->id)->count());

        $opsAdmin = Admin::factory()->role(AdminRole::Operations)->withTwoFactor()->create();
        $confirmed = $service->adminCorrectFulfillment(
            $reported->fresh(),
            $opsAdmin,
            'confirm_no_show',
            'Verified non-arrival with reception and guest phone log.',
        );

        $this->assertNotNull($confirmed->no_show_confirmed_at);
        $this->assertSame(0, ReservationRoomAllocation::query()->where('reservation_id', $confirmed->id)->count());
        $history = $confirmed->resolvedRoomStayHistory();
        $this->assertNotEmpty($history);
        $this->assertSame('released', $history[0]['status']);
        $this->assertNotNull($history[0]['released_at']);
    }
}
