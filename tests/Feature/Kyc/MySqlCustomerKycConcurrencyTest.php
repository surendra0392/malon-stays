<?php

declare(strict_types=1);

namespace Tests\Feature\Kyc;

use App\Actions\Payments\InitiatePaymentOrder;
use App\Actions\Reservations\CreateReservation;
use App\Enums\AdminRole;
use App\Enums\CustomerKycDocumentType;
use App\Enums\CustomerKycMethod;
use App\Enums\CustomerKycStatus;
use App\Models\Admin;
use App\Models\CustomerIdentityVerification;
use App\Models\CustomerKycWebhookEvent;
use App\Models\CustomerVerificationAttempt;
use App\Models\ReservationPayment;
use App\Services\Kyc\CustomerKycOrchestrator;
use App\Services\Kyc\Exceptions\CustomerKycRequiredException;
use App\Services\Kyc\Providers\SandboxTestIdentityVerificationProvider;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\ReservationTestHelpers;
use Tests\TestCase;

class MySqlCustomerKycConcurrencyTest extends TestCase
{
    use ReservationTestHelpers;

    protected function setUp(): void
    {
        parent::setUp();

        if (DB::getDriverName() !== 'mysql'
            || ! str_ends_with((string) DB::getDatabaseName(), '_test')) {
            $this->markTestSkipped('Requires an isolated MySQL database ending in _test.');
        }

        config([
            'malon.customer_kyc.enabled' => true,
            'malon.customer_kyc.required_for_booking' => true,
            'malon.customer_kyc.provider' => 'sandbox',
            'malon.customer_kyc.test_mode' => true,
        ]);
    }

    private function withLockConnection(): string
    {
        $lockConnectionName = 'mysql_kyc_lock_conn';
        Config::set(
            'database.connections.'.$lockConnectionName,
            Config::get('database.connections.'.DB::getDefaultConnection()),
        );

        return $lockConnectionName;
    }

    public function test_mysql_session_initiation_idempotency_and_single_active_attempt_invariant(): void
    {
        $user = $this->createCustomerUser();
        $orchestrator = app(CustomerKycOrchestrator::class);
        $idempotencyKey = (string) Str::uuid();

        $first = $orchestrator->initiateSession($user, [
            'verification_method' => CustomerKycMethod::DigiLocker->value,
            'document_type' => CustomerKycDocumentType::Aadhaar->value,
            'consent_accepted' => true,
            'idempotency_key' => $idempotencyKey,
        ]);

        $second = $orchestrator->initiateSession($user, [
            'verification_method' => CustomerKycMethod::DigiLocker->value,
            'document_type' => CustomerKycDocumentType::Aadhaar->value,
            'consent_accepted' => true,
            'idempotency_key' => $idempotencyKey,
        ]);

        $this->assertFalse($first['replayed']);
        $this->assertTrue($second['replayed']);
        $this->assertSame($first['attempt']->id, $second['attempt']->id);
        $this->assertSame(1, CustomerIdentityVerification::query()->where('user_id', $user->id)->count());
        $this->assertSame(1, CustomerVerificationAttempt::query()->where('user_id', $user->id)->count());
    }

    public function test_mysql_duplicate_webhook_event_is_deduplicated_by_unique_constraint(): void
    {
        $user = $this->createCustomerUser();
        $orchestrator = app(CustomerKycOrchestrator::class);
        $sandbox = app(SandboxTestIdentityVerificationProvider::class);

        $session = $orchestrator->initiateSession($user, [
            'verification_method' => CustomerKycMethod::DigiLocker->value,
            'document_type' => CustomerKycDocumentType::Aadhaar->value,
            'consent_accepted' => true,
            'idempotency_key' => (string) Str::uuid(),
        ]);

        $payload = json_encode([
            'event_id' => 'EVT-MYSQL-DUP-'.Str::upper(Str::random(8)),
            'event_type' => 'verification.completed',
            'attempt_reference' => $session['attempt']->attempt_reference,
            'status' => CustomerKycStatus::Verified->value,
            'document_type' => CustomerKycDocumentType::Aadhaar->value,
            'verified_name' => $user->name,
            'identifier' => 'XXXX1234',
            'event_timestamp' => CarbonImmutable::now()->toIso8601String(),
        ], JSON_THROW_ON_ERROR);

        $signature = $sandbox->signWebhookBody($payload);

        $req1 = Request::create('/webhooks/identity-verification/sandbox', 'POST', [], [], [], [
            'HTTP_X_SANDBOX_KYC_SIGNATURE' => $signature,
            'CONTENT_TYPE' => 'application/json',
        ], $payload);
        $res1 = $orchestrator->handleWebhook('sandbox', $req1);

        $req2 = Request::create('/webhooks/identity-verification/sandbox', 'POST', [], [], [], [
            'HTTP_X_SANDBOX_KYC_SIGNATURE' => $signature,
            'CONTENT_TYPE' => 'application/json',
        ], $payload);
        $res2 = $orchestrator->handleWebhook('sandbox', $req2);

        $this->assertSame('processed', $res1['status']);
        $this->assertFalse($res1['duplicate']);
        $this->assertSame('duplicate', $res2['status']);
        $this->assertTrue($res2['duplicate']);
        $eventId = json_decode($payload, true)['event_id'];
        $this->assertSame(
            1,
            CustomerKycWebhookEvent::query()
                ->where('provider', 'sandbox')
                ->where('provider_event_id', $eventId)
                ->count(),
        );
    }

    public function test_mysql_concurrent_verification_update_serializes_under_innodb_row_lock(): void
    {
        $user = $this->createCustomerUser();
        $admin = Admin::factory()->role(AdminRole::SuperAdmin)->withTwoFactor()->create();
        $orchestrator = app(CustomerKycOrchestrator::class);

        $orchestrator->initiateSession($user, [
            'verification_method' => CustomerKycMethod::AlternativeManualReview->value,
            'document_type' => CustomerKycDocumentType::DrivingLicence->value,
            'consent_accepted' => true,
        ]);

        $verification = CustomerIdentityVerification::query()->where('user_id', $user->id)->firstOrFail();

        $lockConnName = $this->withLockConnection();
        $lockConn = DB::connection($lockConnName);
        $lockConn->beginTransaction();
        $lockConn->table('customer_identity_verifications')
            ->where('id', $verification->id)
            ->lockForUpdate()
            ->firstOrFail();

        DB::statement('SET SESSION innodb_lock_wait_timeout = 1');

        $timedOut = false;
        try {
            $orchestrator->approveManualReview($admin, $verification, [
                'document_type' => CustomerKycDocumentType::DrivingLicence->value,
                'verified_name' => $user->name,
                'masked_identifier' => 'DL1234',
                'evidence_reference' => 'MYSQL-LOCK-EV-01',
                'reason' => 'Testing InnoDB lock wait timeout contention cleanly.',
            ]);
        } catch (QueryException $e) {
            $timedOut = str_contains($e->getMessage(), '1205') || str_contains($e->getMessage(), 'Lock wait timeout');
        } finally {
            $lockConn->rollBack();
            DB::purge($lockConnName);
            DB::statement('SET SESSION innodb_lock_wait_timeout = 50');
        }

        $this->assertTrue($timedOut, 'approveManualReview did not contend on locked customer_identity_verifications row.');

        $approved = $orchestrator->approveManualReview($admin, $verification, [
            'document_type' => CustomerKycDocumentType::DrivingLicence->value,
            'verified_name' => $user->name,
            'masked_identifier' => 'DL1234',
            'evidence_reference' => 'MYSQL-LOCK-EV-01',
            'reason' => 'Testing InnoDB lock wait timeout contention cleanly.',
        ]);

        $this->assertSame(CustomerKycStatus::Verified, $approved->status);
    }

    public function test_mysql_revocation_during_reservation_submission_blocks_commit_and_prevents_booking(): void
    {
        $owner = $this->createActiveOwner();
        $property = $this->createBookableProperty($owner);
        $roomType = $this->createBookableRoomType($property);
        $this->createActiveRoom($property, $roomType);
        $user = $this->createCustomerUser();

        $admin = Admin::factory()->role(AdminRole::SuperAdmin)->withTwoFactor()->create();
        $orchestrator = app(CustomerKycOrchestrator::class);
        $orchestrator->initiateSession($user, [
            'verification_method' => CustomerKycMethod::AlternativeManualReview->value,
            'document_type' => CustomerKycDocumentType::IndianPassport->value,
            'consent_accepted' => true,
        ]);
        $verification = CustomerIdentityVerification::query()->where('user_id', $user->id)->firstOrFail();
        $orchestrator->approveManualReview($admin, $verification, [
            'document_type' => CustomerKycDocumentType::IndianPassport->value,
            'verified_name' => $user->name,
            'masked_identifier' => 'P9988776',
            'evidence_reference' => 'MYSQL-RES-EV-01',
            'reason' => 'Initial verification before concurrent revocation check.',
        ]);

        // Revoke via a second MySQL connection committed before booking locks verification row
        $lockConnName = $this->withLockConnection();
        $lockConn = DB::connection($lockConnName);
        $lockConn->beginTransaction();
        $lockConn->table('customer_identity_verifications')
            ->where('id', $verification->id)
            ->lockForUpdate()
            ->firstOrFail();
        $lockConn->table('customer_identity_verifications')
            ->where('id', $verification->id)
            ->update([
                'status' => CustomerKycStatus::Revoked->value,
                'revoked_at' => CarbonImmutable::now(),
                'revocation_reason' => 'Concurrent admin revocation during checkout',
            ]);
        $lockConn->commit();
        DB::purge($lockConnName);

        $payload = $this->validReservationPayload($property, $roomType);
        $blocked = false;

        try {
            app(CreateReservation::class)->execute($user->fresh(), $payload);
        } catch (CustomerKycRequiredException) {
            $blocked = true;
        }

        $this->assertTrue($blocked, 'CreateReservation failed to block booking after concurrent verification revocation.');
        $this->assertDatabaseMissing('reservations', ['submission_token' => $payload['submission_token']]);
    }

    public function test_mysql_verification_expiry_before_payment_initiation_blocks_order_creation(): void
    {
        $owner = $this->createActiveOwner();
        $property = $this->createBookableProperty($owner);
        $roomType = $this->createBookableRoomType($property);
        $this->createActiveRoom($property, $roomType);
        $user = $this->createCustomerUser();

        $admin = Admin::factory()->role(AdminRole::SuperAdmin)->withTwoFactor()->create();
        $orchestrator = app(CustomerKycOrchestrator::class);
        $orchestrator->initiateSession($user, [
            'verification_method' => CustomerKycMethod::AlternativeManualReview->value,
            'document_type' => CustomerKycDocumentType::VoterId->value,
            'consent_accepted' => true,
        ]);
        $verification = CustomerIdentityVerification::query()->where('user_id', $user->id)->firstOrFail();
        $orchestrator->approveManualReview($admin, $verification, [
            'document_type' => CustomerKycDocumentType::VoterId->value,
            'verified_name' => $user->name,
            'masked_identifier' => 'VTR98765',
            'evidence_reference' => 'MYSQL-PAY-EV-01',
            'reason' => 'Verified prior to booking creation.',
        ]);

        $payload = $this->validReservationPayload($property, $roomType);
        $reservation = app(CreateReservation::class)->execute($user->fresh(), $payload);

        // Mark verification expired after booking creation, before payment initiation
        DB::table('customer_identity_verifications')
            ->where('id', $verification->id)
            ->update([
                'expires_at' => CarbonImmutable::now()->subMinute(),
            ]);

        $blocked = false;
        try {
            app(InitiatePaymentOrder::class)->execute($reservation->fresh(), $user->fresh(), (string) Str::uuid());
        } catch (CustomerKycRequiredException) {
            $blocked = true;
        }

        $this->assertTrue($blocked, 'InitiatePaymentOrder allowed payment after verification expired.');
        $this->assertSame(0, ReservationPayment::query()->where('reservation_id', $reservation->id)->count());
    }
}
