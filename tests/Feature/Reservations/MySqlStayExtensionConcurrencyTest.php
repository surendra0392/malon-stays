<?php

declare(strict_types=1);

namespace Tests\Feature\Reservations;

use App\Actions\Financial\CreatePartnerSettlement;
use App\Actions\Payments\InitiateAdminRefund;
use App\Actions\Payments\InitiateExtensionPaymentOrder;
use App\Actions\Payments\ReconcileExpiredExtensions;
use App\Actions\Payments\VerifyExtensionCheckoutPayment;
use App\Actions\Reservations\ConfirmStayExtension;
use App\Actions\Reservations\CreateReservation;
use App\Actions\Reservations\CreateStayExtension;
use App\Actions\Reservations\SaveReservationAllocations;
use App\Contracts\PaymentGateway;
use App\Enums\AdminRole;
use App\Enums\CaseStatus;
use App\Enums\FinancialOnboardingStatus;
use App\Enums\LinkedAccountStatus;
use App\Enums\PaymentPurpose;
use App\Enums\PaymentStatus;
use App\Enums\PropertyRoomTypeMode;
use App\Enums\RefundStatus;
use App\Enums\ReservationExtensionStatus;
use App\Enums\ReservationFulfillmentStatus;
use App\Enums\ReservationStatus;
use App\Models\Admin;
use App\Models\CustomerProtectionCase;
use App\Models\OwnerFinancialProfile;
use App\Models\PartnerSettlementItem;
use App\Models\Reservation;
use App\Models\ReservationExtension;
use App\Models\ReservationPayment;
use App\Models\ReservationRoomAllocation;
use App\Services\Financial\FinancialLedgerService;
use App\Services\Payments\RazorpayGateway;
use App\Services\Reservations\ReservationFulfillmentService;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Http\Client\Request as HttpClientRequest;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use Tests\Support\ReservationTestHelpers;
use Tests\TestCase;

class MySqlStayExtensionConcurrencyTest extends TestCase
{
    use ReservationTestHelpers;

    private string $keySecret = 'secret_mysql_cg08';

    protected function setUp(): void
    {
        parent::setUp();

        if (DB::getDriverName() !== 'mysql'
            || ! str_ends_with((string) DB::getDatabaseName(), '_test')) {
            $this->markTestSkipped('Requires an isolated MySQL database ending in _test.');
        }

        $this->app->instance(
            PaymentGateway::class,
            new RazorpayGateway(
                keyId: 'rzp_test_mysql_cg08',
                keySecret: $this->keySecret,
                webhookSecret: 'whsec_mysql_cg08',
                liveEnabled: false,
            ),
        );
    }

    private function lockConnection(): string
    {
        $connName = 'mysql_cg08_lock_conn';
        Config::set(
            'database.connections.'.$connName,
            Config::get('database.connections.'.DB::getDefaultConnection()),
        );

        return $connName;
    }

    /**
     * Hold an InnoDB row lock on an independent second connection and prove $operation serializes (1205 on 1s wait).
     *
     * @param  callable(): void  $operation
     */
    private function assertContendsOnInnoDbRowLock(string $table, int $rowId, callable $operation): void
    {
        $connName = $this->lockConnection();
        $lockConn = DB::connection($connName);
        $lockConn->beginTransaction();
        $lockConn->table($table)->where('id', $rowId)->lockForUpdate()->first();
        DB::statement('SET SESSION innodb_lock_wait_timeout = 1');

        $timedOut = false;
        try {
            $operation();
        } catch (QueryException $e) {
            $timedOut = str_contains($e->getMessage(), '1205') || str_contains($e->getMessage(), 'Lock wait timeout');
        } finally {
            $lockConn->rollBack();
            DB::purge($connName);
            DB::statement('SET SESSION innodb_lock_wait_timeout = 50');
        }

        $this->assertTrue($timedOut, "Operation did not serialize on InnoDB {$table}#{$rowId} lock.");
    }

    public function test_c1_extension_hold_and_competing_new_reservation_never_overbook(): void
    {
        $owner = $this->createActiveOwner();
        $property = $this->createBookableProperty($owner);
        $roomType = $this->createBookableRoomType(
            $property,
            name: 'MySQL Single Suite '.uniqid(),
            mode: PropertyRoomTypeMode::Private,
            maxGuests: 1,
            dailyRate: 150000,
        );
        $room = $this->createActiveRoom($property, $roomType, 'E1-1');

        $guest1 = $this->createCustomerUser();
        $guest2 = $this->createCustomerUser();

        $tz = 'Asia/Kolkata';
        $checkIn = CarbonImmutable::now($tz)->addDays(3)->toDateString();
        $checkout = CarbonImmutable::now($tz)->addDays(4)->toDateString();

        $stay = Reservation::factory()->confirmed()->create([
            'property_id' => $property->id,
            'property_room_type_id' => $roomType->id,
            'user_id' => $guest1->id,
            'status' => ReservationStatus::Confirmed,
            'check_in_date' => $checkIn,
            'checkout_date' => $checkout,
            'quantity' => 1,
            'guest_count' => 1,
            'unit_rate_minor' => 150000,
            'original_amount_minor' => 150000,
            'total_amount_minor' => 150000,
        ]);
        $this->createCapturedPayment($stay);
        ReservationRoomAllocation::query()->create([
            'reservation_id' => $stay->id,
            'property_room_id' => $room->id,
            'allocated_quantity' => 1,
        ]);

        // Hold property row lock on a separate InnoDB connection -> CreateStayExtension must wait & time out cleanly
        $connName = $this->lockConnection();
        $lockConn = DB::connection($connName);
        $lockConn->beginTransaction();
        $lockConn->table('properties')->where('id', $property->id)->lockForUpdate()->first();
        DB::statement('SET SESSION innodb_lock_wait_timeout = 1');

        $timedOut = false;
        try {
            app(CreateStayExtension::class)->execute($stay, $guest1, [
                'duration_type' => 'daily',
                'submission_token' => (string) Str::uuid(),
            ]);
        } catch (QueryException $e) {
            $timedOut = str_contains($e->getMessage(), '1205') || str_contains($e->getMessage(), 'Lock wait timeout');
        } finally {
            $lockConn->rollBack();
            DB::purge($connName);
            DB::statement('SET SESSION innodb_lock_wait_timeout = 50');
        }
        $this->assertTrue($timedOut, 'CreateStayExtension did not contend on canonical Property lock.');

        // Guest1 places extension hold for $checkout -> $checkout+1
        $extHold = app(CreateStayExtension::class)->execute($stay, $guest1, [
            'duration_type' => 'daily',
            'submission_token' => (string) Str::uuid(),
        ]);
        $this->assertSame(ReservationExtensionStatus::AwaitingPayment, $extHold->status);

        // Guest2 tries creating a competing reservation on the exact extension window -> REJECTED!
        $competingRejected = false;
        try {
            app(CreateReservation::class)->execute(
                $guest2,
                $this->validReservationPayload($property, $roomType, $checkout, 'daily', 1, 1),
            );
        } catch (ValidationException $e) {
            $competingRejected = true;
            $this->assertArrayHasKey('reservation', $e->errors());
        }
        $this->assertTrue($competingRejected, 'Competing booking succeeded despite active stay extension hold.');
    }

    public function test_c2_concurrent_extension_creations_allow_only_one_active_hold(): void
    {
        $owner = $this->createActiveOwner();
        $property = $this->createBookableProperty($owner);
        $roomType = $this->createBookableRoomType($property, mode: PropertyRoomTypeMode::Private, maxGuests: 1);
        $room = $this->createActiveRoom($property, $roomType, 'E2-1');
        $customer = $this->createCustomerUser();

        $tz = 'Asia/Kolkata';
        $stay = Reservation::factory()->confirmed()->create([
            'property_id' => $property->id,
            'property_room_type_id' => $roomType->id,
            'user_id' => $customer->id,
            'status' => ReservationStatus::Confirmed,
            'check_in_date' => CarbonImmutable::now($tz)->addDays(2)->toDateString(),
            'checkout_date' => CarbonImmutable::now($tz)->addDays(4)->toDateString(),
            'quantity' => 1,
            'unit_rate_minor' => 100000,
            'total_amount_minor' => 200000,
        ]);
        $this->createCapturedPayment($stay);
        ReservationRoomAllocation::query()->create([
            'reservation_id' => $stay->id,
            'property_room_id' => $room->id,
            'allocated_quantity' => 1,
        ]);

        // Prove independent InnoDB connection row lock blocks competing concurrent CreateStayExtension
        $this->assertContendsOnInnoDbRowLock('reservations', $stay->id, function () use ($stay, $customer): void {
            app(CreateStayExtension::class)->execute($stay, $customer, [
                'duration_type' => 'daily',
                'submission_token' => (string) Str::uuid(),
            ]);
        });

        $first = app(CreateStayExtension::class)->execute($stay, $customer, [
            'duration_type' => 'daily',
            'submission_token' => (string) Str::uuid(),
        ]);

        // Second active hold creation must be blocked while first is awaiting payment
        $secondBlocked = false;
        try {
            app(CreateStayExtension::class)->execute($stay, $customer, [
                'duration_type' => 'weekly',
                'submission_token' => (string) Str::uuid(),
            ]);
        } catch (ValidationException|InvalidArgumentException $e) {
            $secondBlocked = true;
        }
        $this->assertTrue($secondBlocked);
        $this->assertSame(1, ReservationExtension::query()->where('reservation_id', $stay->id)->count());
        $this->assertSame($first->id, ReservationExtension::query()->where('reservation_id', $stay->id)->first()?->id);
    }

    public function test_c3_concurrent_payment_verification_and_webhook_confirm_extension_once(): void
    {
        $owner = $this->createActiveOwner();
        $property = $this->createBookableProperty($owner);
        $roomType = $this->createBookableRoomType($property, mode: PropertyRoomTypeMode::Private, maxGuests: 1, dailyRate: 110000);
        $room = $this->createActiveRoom($property, $roomType, 'E3-1');
        $customer = $this->createCustomerUser();

        $tz = 'Asia/Kolkata';
        $originalOut = CarbonImmutable::now($tz)->addDays(4)->toDateString();
        $stay = Reservation::factory()->confirmed()->create([
            'property_id' => $property->id,
            'property_room_type_id' => $roomType->id,
            'user_id' => $customer->id,
            'status' => ReservationStatus::Confirmed,
            'check_in_date' => CarbonImmutable::now($tz)->addDays(2)->toDateString(),
            'checkout_date' => $originalOut,
            'quantity' => 1,
            'unit_rate_minor' => 110000,
            'total_amount_minor' => 220000,
        ]);
        $this->createCapturedPayment($stay);
        ReservationRoomAllocation::query()->create([
            'reservation_id' => $stay->id,
            'property_room_id' => $room->id,
            'allocated_quantity' => 1,
        ]);

        $ext = app(CreateStayExtension::class)->execute($stay, $customer, [
            'duration_type' => 'daily',
            'submission_token' => (string) Str::uuid(),
        ]);

        $uniq3 = Str::lower(Str::random(8));
        $orderId3 = 'order_m3_'.$uniq3;
        $paymentId3 = 'pay_m3_'.$uniq3;

        Http::fake([
            'https://api.razorpay.com/v1/orders' => fn (HttpClientRequest $request) => Http::response([
                'id' => $orderId3,
                'receipt' => $request['receipt'],
                'amount' => $ext->total_amount_minor,
                'amount_paid' => 0,
                'currency' => 'INR',
                'status' => 'created',
            ], 200),
            'https://api.razorpay.com/v1/payments/'.$paymentId3 => fn () => Http::response([
                'id' => $paymentId3,
                'amount' => $ext->total_amount_minor,
                'currency' => 'INR',
                'status' => 'captured',
                'order_id' => $orderId3,
                'method' => 'upi',
                'created_at' => now()->timestamp,
            ], 200),
        ]);

        $order = app(InitiateExtensionPaymentOrder::class)->execute($ext, $customer);
        $sig = hash_hmac('sha256', $order['gateway_order_id'].'|'.$paymentId3, $this->keySecret);

        // Lock extension row from separate InnoDB connection during verify attempt -> serializes cleanly
        $connName = $this->lockConnection();
        $lockConn = DB::connection($connName);
        $lockConn->beginTransaction();
        $lockConn->table('reservations')->where('id', $stay->id)->lockForUpdate()->first();
        DB::statement('SET SESSION innodb_lock_wait_timeout = 1');

        $timedOut = false;
        try {
            app(VerifyExtensionCheckoutPayment::class)->execute($ext, $customer, $order['gateway_order_id'], $paymentId3, $sig);
        } catch (QueryException $e) {
            $timedOut = str_contains($e->getMessage(), '1205') || str_contains($e->getMessage(), 'Lock wait timeout');
        } finally {
            $lockConn->rollBack();
            DB::purge($connName);
            DB::statement('SET SESSION innodb_lock_wait_timeout = 50');
        }
        $this->assertTrue($timedOut, 'VerifyExtensionCheckoutPayment did not wait for Reservation row lock.');

        // Now verify & replay webhook capture -> both succeed idempotently, extension days remain 1!
        $res1 = app(VerifyExtensionCheckoutPayment::class)->execute($ext, $customer, $order['gateway_order_id'], $paymentId3, $sig);
        $res2 = app(VerifyExtensionCheckoutPayment::class)->execute($ext, $customer, $order['gateway_order_id'], $paymentId3, $sig);

        $this->assertSame(ReservationExtensionStatus::Confirmed, $res1->status);
        $this->assertSame(ReservationExtensionStatus::Confirmed, $res2->status);
        $stay->refresh();
        $this->assertSame(1, (int) $stay->confirmed_extension_days);
        $this->assertSame(1, (int) $stay->confirmed_extensions_count);
    }

    public function test_c4_extension_confirmation_vs_partner_checkout_race_protects_checked_out_stay(): void
    {
        $owner = $this->createActiveOwner();
        $property = $this->createBookableProperty($owner);
        $roomType = $this->createBookableRoomType($property, mode: PropertyRoomTypeMode::Private, maxGuests: 1);
        $room = $this->createActiveRoom($property, $roomType, 'E4-1');
        $customer = $this->createCustomerUser();

        $tz = 'Asia/Kolkata';
        $inDate = CarbonImmutable::now($tz)->subDays(2)->toDateString();
        $outDate = CarbonImmutable::now($tz)->toDateString();
        $stay = Reservation::factory()->confirmed()->create([
            'property_id' => $property->id,
            'property_room_type_id' => $roomType->id,
            'user_id' => $customer->id,
            'status' => ReservationStatus::Confirmed,
            'fulfillment_status' => ReservationFulfillmentStatus::CheckedIn,
            'checked_in_at' => CarbonImmutable::parse($inDate.' 10:00:00', $tz),
            'check_in_date' => $inDate,
            'checkout_date' => $outDate,
            'quantity' => 1,
            'unit_rate_minor' => 100000,
            'total_amount_minor' => 200000,
        ]);
        $this->createCapturedPayment($stay);
        ReservationRoomAllocation::query()->create([
            'reservation_id' => $stay->id,
            'property_room_id' => $room->id,
            'allocated_quantity' => 1,
        ]);

        $ext = app(CreateStayExtension::class)->execute($stay, $customer, [
            'duration_type' => 'daily',
            'submission_token' => (string) Str::uuid(),
        ]);

        // Pre-authorize a captured extension payment before checkout completes
        $uniq4 = Str::lower(Str::random(8));
        $extPayment = ReservationPayment::query()->create([
            'reservation_id' => $stay->id,
            'reservation_extension_id' => $ext->id,
            'payment_purpose' => PaymentPurpose::StayExtension->value,
            'user_id' => $customer->id,
            'gateway' => 'razorpay',
            'gateway_order_id' => 'order_r4_'.$uniq4,
            'gateway_payment_id' => 'pay_r4_'.$uniq4,
            'idempotency_key' => 'idem_r4_'.$uniq4,
            'amount_minor' => $ext->total_amount_minor,
            'currency' => 'INR',
            'status' => PaymentStatus::Captured,
            'captured_at' => now(),
        ]);

        // Lock reservation on second connection to prove confirmCheckOut serializes on InnoDB row lock
        $this->travelTo(CarbonImmutable::parse($outDate.' 09:00:00', $tz));
        $this->assertContendsOnInnoDbRowLock('reservations', $stay->id, function () use ($stay, $owner): void {
            app(ReservationFulfillmentService::class)->confirmCheckOut($stay, 'owner', $owner->id, 'Contention test');
        });

        // Partner checks out guest first (cancelling awaiting hold)
        app(ReservationFulfillmentService::class)->confirmCheckOut($stay, 'owner', $owner->id, 'Guest departed');

        // Captured late extension confirmation arrives after checkout -> routes to RequiresReconciliation safely!
        $outcome = DB::transaction(function () use ($stay, $ext, $extPayment): ReservationExtension {
            $lockedRes = Reservation::query()->whereKey($stay->id)->lockForUpdate()->firstOrFail();
            $lockedExt = ReservationExtension::query()->whereKey($ext->id)->lockForUpdate()->firstOrFail();
            $lockedPay = ReservationPayment::query()->whereKey($extPayment->id)->lockForUpdate()->firstOrFail();

            return app(ConfirmStayExtension::class)->confirmPaid($lockedRes, $lockedExt, $lockedPay);
        });

        $this->assertSame(ReservationExtensionStatus::RequiresReconciliation, $outcome->status);
        $this->assertTrue((bool) $outcome->requires_refund_review);
        $this->assertNotNull($stay->fresh()->checked_out_at);
        $this->assertSame(0, (int) $stay->fresh()->confirmed_extension_days);
    }

    public function test_c5_expiry_reconciliation_never_drops_captured_extension_payment(): void
    {
        $owner = $this->createActiveOwner();
        $property = $this->createBookableProperty($owner);
        $roomType = $this->createBookableRoomType($property, mode: PropertyRoomTypeMode::Private, maxGuests: 1);
        $room = $this->createActiveRoom($property, $roomType, 'E5-1');
        $customer = $this->createCustomerUser();

        $tz = 'Asia/Kolkata';
        $stay = Reservation::factory()->confirmed()->create([
            'property_id' => $property->id,
            'property_room_type_id' => $roomType->id,
            'user_id' => $customer->id,
            'status' => ReservationStatus::Confirmed,
            'check_in_date' => CarbonImmutable::now($tz)->addDays(1)->toDateString(),
            'checkout_date' => CarbonImmutable::now($tz)->addDays(3)->toDateString(),
            'quantity' => 1,
            'unit_rate_minor' => 100000,
            'total_amount_minor' => 200000,
        ]);
        $this->createCapturedPayment($stay);
        ReservationRoomAllocation::query()->create([
            'reservation_id' => $stay->id,
            'property_room_id' => $room->id,
            'allocated_quantity' => 1,
        ]);

        $ext = app(CreateStayExtension::class)->execute($stay, $customer, [
            'duration_type' => 'daily',
            'submission_token' => (string) Str::uuid(),
        ]);

        $uniq5 = Str::lower(Str::random(8));
        $orderId5 = 'order_e5_'.$uniq5;
        $paymentId5 = 'pay_e5_'.$uniq5;

        Http::fake([
            'https://api.razorpay.com/v1/orders' => fn (HttpClientRequest $request) => Http::response([
                'id' => $orderId5,
                'receipt' => $request['receipt'],
                'amount' => $ext->total_amount_minor,
                'amount_paid' => 0,
                'currency' => 'INR',
                'status' => 'created',
            ], 200),
            'https://api.razorpay.com/v1/orders/'.$orderId5 => fn () => Http::response([
                'id' => $orderId5,
                'amount' => $ext->total_amount_minor,
                'amount_paid' => $ext->total_amount_minor,
                'currency' => 'INR',
                'status' => 'paid',
            ], 200),
            'https://api.razorpay.com/v1/orders/'.$orderId5.'/payments' => fn () => Http::response([
                'items' => [[
                    'id' => $paymentId5,
                    'order_id' => $orderId5,
                    'amount' => $ext->total_amount_minor,
                    'currency' => 'INR',
                    'status' => 'captured',
                    'method' => 'upi',
                    'created_at' => now()->subMinutes(6)->timestamp,
                ]],
            ], 200),
        ]);

        app(InitiateExtensionPaymentOrder::class)->execute($ext, $customer);
        $ext->forceFill(['payment_deadline_at' => now()->subMinutes(5)])->save();

        // Simulate in-flight verification lock on extension row from second connection while expiry job runs
        $connName = $this->lockConnection();
        $lockConn = DB::connection($connName);
        $lockConn->beginTransaction();
        $lockConn->table('reservation_extensions')->where('id', $ext->id)->lockForUpdate()->first();
        DB::statement('SET SESSION innodb_lock_wait_timeout = 1');
        $summaryDuringLock = app(ReconcileExpiredExtensions::class)->execute();
        $lockConn->rollBack();
        DB::purge($connName);
        DB::statement('SET SESSION innodb_lock_wait_timeout = 50');

        // ReconcileExpiredExtensions recovers/confirms cleanly once lock releases!
        $summary = app(ReconcileExpiredExtensions::class)->execute();
        $this->assertSame(ReservationExtensionStatus::Confirmed, $ext->fresh()->status);
        $this->assertGreaterThanOrEqual(1, $summaryDuringLock['errors'] + $summary['confirmed']);
        $this->assertSame(1, (int) $stay->fresh()->confirmed_extension_days);
    }

    public function test_c6_extension_settlement_creation_under_innodb_lock_never_double_settles(): void
    {
        $owner = $this->createActiveOwner();
        $uniq6 = Str::upper(Str::random(6));
        OwnerFinancialProfile::create([
            'owner_id' => $owner->id,
            'legal_business_name' => 'MySQL C6 Stays LLP',
            'business_constitution' => 'llp',
            'pan_number' => 'MYSQL1234F',
            'pan_verified_at' => now(),
            'gst_registered' => false,
            'supplier_legal_classification' => 'unregistered',
            'onboarding_status' => FinancialOnboardingStatus::Active->value,
            'linked_account_status' => LinkedAccountStatus::Active->value,
            'razorpay_account_id' => 'acc_mysql_c6_'.strtolower($uniq6),
            'bank_beneficiary_name' => 'MySQL C6 Stays',
            'bank_account_number_masked' => '•••• •••• 1212',
            'bank_ifsc' => 'HDFC0001234',
            'bank_name' => 'HDFC Bank',
            'verified_at' => now(),
        ]);
        $property = $this->createBookableProperty($owner);
        $roomType = $this->createBookableRoomType($property, mode: PropertyRoomTypeMode::Private, maxGuests: 1, dailyRate: 100000);
        $room = $this->createActiveRoom($property, $roomType, 'E6-1');
        $customer = $this->createCustomerUser();

        $tz = 'Asia/Kolkata';
        $oldOut = CarbonImmutable::now($tz)->subDays(3)->toDateString();
        $stay = Reservation::factory()->confirmed()->create([
            'property_id' => $property->id,
            'property_room_type_id' => $roomType->id,
            'user_id' => $customer->id,
            'status' => ReservationStatus::Confirmed,
            'check_in_date' => CarbonImmutable::now($tz)->subDays(5)->toDateString(),
            'checkout_date' => $oldOut,
            'effective_checkout_date' => CarbonImmutable::now($tz)->subDays(2)->toDateString(),
            'confirmed_extension_days' => 1,
            'confirmed_extensions_count' => 1,
            'extended_total_amount_minor' => 100000,
            'quantity' => 1,
            'unit_rate_minor' => 100000,
            'original_amount_minor' => 200000,
            'total_amount_minor' => 200000,
            'commission_rate_bps' => 1000,
            'commission_amount_minor' => 20000,
            'commission_tax_amount_minor' => 3600,
            'net_partner_payable_minor' => 176400,
        ]);
        $this->createCapturedPayment($stay);
        ReservationRoomAllocation::query()->create([
            'reservation_id' => $stay->id,
            'property_room_id' => $room->id,
            'allocated_quantity' => 1,
        ]);

        $ext = ReservationExtension::query()->create([
            'extension_reference' => 'EXT-MYSQL-C6-'.$uniq6,
            'reservation_id' => $stay->id,
            'user_id' => $customer->id,
            'property_id' => $property->id,
            'property_room_type_id' => $roomType->id,
            'sequence_number' => 1,
            'submission_token' => (string) Str::uuid(),
            'status' => ReservationExtensionStatus::Confirmed,
            'previous_checkout_date' => $oldOut,
            'new_checkout_date' => CarbonImmutable::now($tz)->subDays(2)->toDateString(),
            'duration_type' => 'daily',
            'duration_quantity' => 1,
            'additional_days' => 1,
            'quantity' => 1,
            'guest_count' => 1,
            'quantity_basis' => $stay->quantity_basis->value,
            'rate_unit' => $stay->rate_unit->value,
            'unit_rate_minor' => 100000,
            'total_amount_minor' => 100000,
            'commission_rate_bps' => 1000,
            'commission_amount_minor' => 10000,
            'commission_tax_amount_minor' => 1800,
            'net_partner_payable_minor' => 88200,
            'allocated_room_snapshot' => [[
                'property_room_id' => $room->id,
                'room_number' => $room->room_number,
                'allocated_quantity' => 1,
            ]],
            'confirmed_at' => now()->subDays(2),
        ]);
        ReservationPayment::query()->create([
            'reservation_id' => $stay->id,
            'reservation_extension_id' => $ext->id,
            'payment_purpose' => PaymentPurpose::StayExtension->value,
            'user_id' => $customer->id,
            'gateway' => 'razorpay',
            'gateway_order_id' => 'order_c6_'.strtolower($uniq6),
            'gateway_payment_id' => 'pay_c6_'.strtolower($uniq6),
            'idempotency_key' => 'idem_c6_'.strtolower($uniq6),
            'amount_minor' => 100000,
            'currency' => 'INR',
            'status' => PaymentStatus::Captured,
            'captured_at' => now()->subDays(2),
        ]);

        $admin = Admin::factory()->create(['role' => AdminRole::SuperAdmin, 'is_active' => true]);

        // Prove CreatePartnerSettlement acquires InnoDB row lock on confirmed extension before generating items
        $this->assertContendsOnInnoDbRowLock('reservation_extensions', $ext->id, function () use ($owner, $admin, $stay): void {
            app(CreatePartnerSettlement::class)->execute($owner, $admin, [$stay->id]);
        });

        $settlement = app(CreatePartnerSettlement::class)->execute($owner, $admin, [$stay->id]);
        $this->assertSame(2, $settlement->items()->count());

        // Attempting a second settlement for the same reservation & extension must find 0 remaining unsettled items
        $duplicateBlocked = false;
        try {
            app(CreatePartnerSettlement::class)->execute($owner, $admin, [$stay->id]);
        } catch (ValidationException) {
            $duplicateBlocked = true;
        }
        $this->assertTrue($duplicateBlocked);
        $this->assertSame(2, PartnerSettlementItem::query()->where('reservation_id', $stay->id)->count());
    }

    public function test_c7_room_swap_during_active_hold_and_reconciliation_refund_resolution_under_mysql_locks(): void
    {
        $owner = $this->createActiveOwner();
        $property = $this->createBookableProperty($owner);
        $roomType = $this->createBookableRoomType($property, mode: PropertyRoomTypeMode::Private, maxGuests: 1, dailyRate: 120000);
        $room1 = $this->createActiveRoom($property, $roomType, 'E7-1');
        $room2 = $this->createActiveRoom($property, $roomType, 'E7-2');
        $customer = $this->createCustomerUser();

        $tz = 'Asia/Kolkata';
        $inDate = CarbonImmutable::now($tz)->addDays(1)->toDateString();
        $outDate = CarbonImmutable::now($tz)->addDays(3)->toDateString();

        $stay = Reservation::factory()->confirmed()->create([
            'property_id' => $property->id,
            'property_room_type_id' => $roomType->id,
            'user_id' => $customer->id,
            'status' => ReservationStatus::Confirmed,
            'check_in_date' => $inDate,
            'checkout_date' => $outDate,
            'quantity' => 1,
            'unit_rate_minor' => 120000,
            'total_amount_minor' => 240000,
        ]);
        $this->createCapturedPayment($stay);
        ReservationRoomAllocation::query()->create([
            'reservation_id' => $stay->id,
            'property_room_id' => $room1->id,
            'allocated_quantity' => 1,
        ]);

        // Create active awaiting_payment extension hold (+1d) holding E7-1
        $extHold = app(CreateStayExtension::class)->execute($stay, $customer, [
            'duration_type' => 'daily',
            'submission_token' => (string) Str::uuid(),
        ]);

        // Room swap contends on Property lock on second MySQL connection, then swaps E7-1 -> E7-2 cleanly & refreshes snapshot
        $this->assertContendsOnInnoDbRowLock('properties', $property->id, function () use ($owner, $stay, $room2): void {
            app(SaveReservationAllocations::class)->execute($owner, $stay, [
                'allocations' => [['property_room_id' => $room2->id, 'allocated_quantity' => 1]],
            ]);
        });
        app(SaveReservationAllocations::class)->execute($owner, $stay, [
            'allocations' => [['property_room_id' => $room2->id, 'allocated_quantity' => 1]],
        ]);
        $this->assertSame($room2->id, $extHold->fresh()->allocated_room_snapshot[0]['property_room_id']);

        // Late-captured extension routes to RequiresReconciliation -> full refund resolves reconciliation & unlocks stay!
        $uniq7 = Str::lower(Str::random(8));
        $extPayment = ReservationPayment::query()->create([
            'reservation_id' => $stay->id,
            'reservation_extension_id' => $extHold->id,
            'payment_purpose' => PaymentPurpose::StayExtension->value,
            'user_id' => $customer->id,
            'gateway' => 'razorpay',
            'gateway_order_id' => 'order_c7_'.$uniq7,
            'gateway_payment_id' => 'pay_c7_'.$uniq7,
            'idempotency_key' => 'idem_c7_'.$uniq7,
            'amount_minor' => $extHold->total_amount_minor,
            'currency' => 'INR',
            'status' => PaymentStatus::Captured,
            'captured_at' => now()->addMinutes(30),
        ]);
        app(FinancialLedgerService::class)->recordPaymentCaptured($extPayment);
        $extHold->forceFill(['payment_deadline_at' => now()->subMinutes(5)])->save();

        $flagged = DB::transaction(function () use ($stay, $extHold, $extPayment): ReservationExtension {
            $r = Reservation::query()->whereKey($stay->id)->lockForUpdate()->firstOrFail();
            $e = ReservationExtension::query()->whereKey($extHold->id)->lockForUpdate()->firstOrFail();
            $p = ReservationPayment::query()->whereKey($extPayment->id)->lockForUpdate()->firstOrFail();

            return app(ConfirmStayExtension::class)->confirmPaid($r, $e, $p);
        });
        $this->assertSame(ReservationExtensionStatus::RequiresReconciliation, $flagged->status);
        $this->assertTrue((bool) $stay->fresh()->requires_refund_review);

        Http::fake([
            'https://api.razorpay.com/v1/payments/*/refund' => fn (HttpClientRequest $request) => Http::response([
                'id' => 'rfnd_c7_'.$uniq7,
                'entity' => 'refund',
                'payment_id' => 'pay_c7_'.$uniq7,
                'receipt' => $request['receipt'] ?? null,
                'amount' => $extHold->total_amount_minor,
                'currency' => 'INR',
                'status' => 'processed',
                'created_at' => now()->timestamp,
            ], 200),
        ]);

        $admin = Admin::factory()->create(['role' => AdminRole::SuperAdmin, 'is_active' => true]);
        $refund = app(InitiateAdminRefund::class)->execute(
            $extPayment->fresh(),
            $admin,
            $extHold->total_amount_minor,
            'Full refund for unfulfillable late extension capture.',
            'refund_c7_'.$uniq7,
        );

        $this->assertSame(RefundStatus::Processed, $refund->status);
        $this->assertSame(ReservationExtensionStatus::Cancelled, $extHold->fresh()->status);
        $this->assertFalse((bool) $extHold->fresh()->requires_refund_review);
        $this->assertFalse((bool) $stay->fresh()->requires_refund_review);
        $this->assertSame(
            CaseStatus::Resolved,
            CustomerProtectionCase::query()->where('reservation_id', $stay->id)->latest('id')->first()?->status,
        );
    }
}
