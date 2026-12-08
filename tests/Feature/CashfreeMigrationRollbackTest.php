<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Enums\LedgerEntryCategory;
use App\Enums\PaymentStatus;
use App\Enums\ProviderTransferStatus;
use App\Enums\SettlementStatus;
use App\Models\FinancialLedgerEntry;
use App\Models\Owner;
use App\Models\OwnerFinancialProfile;
use App\Models\PartnerSettlement;
use App\Models\PaymentWebhookEvent;
use App\Models\ProviderTransfer;
use App\Models\Reservation;
use App\Models\ReservationPayment;
use App\Models\ReservationRefund;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Tests\Support\ReservationTestHelpers;
use Tests\TestCase;

/**
 * Verifies consolidated baseline rollback safeguards across all protected
 * Cashfree and financial dimensions (payment sessions, orders, provider payment IDs,
 * webhook audit records, refunds, vendor IDs, settlements, bank UTRs, transfers, and ledger).
 */
class CashfreeMigrationRollbackTest extends TestCase
{
    use RefreshDatabase;
    use ReservationTestHelpers;

    private const PAYMENTS_BASELINE = 'migrations/2026_01_01_000012_create_payments_and_webhooks_tables.php';

    private const REFUNDS_BASELINE = 'migrations/2026_01_01_000013_create_refunds_and_relocations_tables.php';

    private const SETTLEMENTS_BASELINE = 'migrations/2026_01_01_000014_create_settlements_and_financial_ledger_tables.php';

    private const PARTNER_PROFILES_BASELINE = 'migrations/2026_01_01_000006_create_partner_onboarding_and_verification_tables.php';

    public function test_empty_pre_transaction_financial_baseline_rollback_and_reapply_succeeds_cleanly(): void
    {
        $settlementsMigration = require database_path(self::SETTLEMENTS_BASELINE);
        $refundsMigration = require database_path(self::REFUNDS_BASELINE);
        $paymentsMigration = require database_path(self::PAYMENTS_BASELINE);

        $this->assertTrue(Schema::hasTable('reservation_payments'));
        $this->assertTrue(Schema::hasTable('reservation_refunds'));
        $this->assertTrue(Schema::hasTable('partner_settlements'));
        $this->assertTrue(Schema::hasTable('financial_ledger_entries'));

        $settlementsMigration->down();
        $refundsMigration->down();
        $paymentsMigration->down();

        $this->assertFalse(Schema::hasTable('reservation_payments'));
        $this->assertFalse(Schema::hasTable('reservation_refunds'));
        $this->assertFalse(Schema::hasTable('partner_settlements'));
        $this->assertFalse(Schema::hasTable('financial_ledger_entries'));

        $paymentsMigration->up();
        $refundsMigration->up();
        $settlementsMigration->up();

        $this->assertTrue(Schema::hasColumn('reservation_payments', 'payment_session_id'));
        $this->assertTrue(Schema::hasColumn('reservation_payments', 'provider_order_reference'));
        $this->assertTrue(Schema::hasColumn('reservation_refunds', 'provider_refund_reference'));
        $this->assertTrue(Schema::hasColumn('partner_settlements', 'provider_utr'));
        $this->assertTrue(Schema::hasColumn('provider_transfers', 'provider_settlement_id'));
    }

    public function test_rollback_blocks_when_cashfree_payment_sessions_or_order_references_exist(): void
    {
        [$reservation, $user] = $this->createReservationForFinancialGuard();

        ReservationPayment::create([
            'reservation_id' => $reservation->id,
            'user_id' => $user->id,
            'gateway' => 'cashfree',
            'gateway_mode' => 'sandbox',
            'gateway_order_id' => 'mln_ord_rollback_guard',
            'provider_order_reference' => 'cf_ord_900001',
            'payment_session_id' => 'session_rollback_guard',
            'idempotency_key' => 'idemp_rollback_guard',
            'amount_minor' => 150000,
            'currency' => 'INR',
            'status' => PaymentStatus::Created,
        ]);

        $migration = require database_path(self::PAYMENTS_BASELINE);

        $this->assertRollbackBlocked($migration, 'reservation_payments=1');
        $this->assertTrue(Schema::hasTable('reservation_payments'));
        $this->assertDatabaseHas('reservation_payments', [
            'gateway_order_id' => 'mln_ord_rollback_guard',
            'payment_session_id' => 'session_rollback_guard',
        ]);
    }

    public function test_rollback_blocks_when_cashfree_webhook_audit_records_exist(): void
    {
        PaymentWebhookEvent::query()->create([
            'gateway' => 'cashfree',
            'event_id' => 'evt_cf_guard_1',
            'event_type' => 'PAYMENT_SUCCESS_WEBHOOK',
            'gateway_order_id' => 'mln_ord_wh_1',
            'payload' => ['type' => 'PAYMENT_SUCCESS_WEBHOOK'],
            'payload_hash' => hash('sha256', 'guard'),
            'status' => 'received',
        ]);

        $migration = require database_path(self::PAYMENTS_BASELINE);

        $this->assertRollbackBlocked($migration, 'payment_webhook_events=1');
        $this->assertTrue(Schema::hasTable('payment_webhook_events'));
    }

    public function test_rollback_blocks_when_cashfree_refund_or_auto_refund_records_exist(): void
    {
        [$reservation, $user] = $this->createReservationForFinancialGuard();

        $payment = ReservationPayment::create([
            'reservation_id' => $reservation->id,
            'user_id' => $user->id,
            'gateway' => 'cashfree',
            'gateway_mode' => 'sandbox',
            'gateway_order_id' => 'mln_ord_ref_guard',
            'gateway_payment_id' => 'cf_pay_123456789012345',
            'idempotency_key' => 'idemp_ref_guard',
            'amount_minor' => 150000,
            'currency' => 'INR',
            'status' => PaymentStatus::Captured,
        ]);

        ReservationRefund::query()->create([
            'reservation_id' => $reservation->id,
            'reservation_payment_id' => $payment->id,
            'initiated_by_admin_id' => null,
            'gateway' => 'cashfree',
            'gateway_refund_id' => 'mln_ref_auto_01',
            'provider_refund_reference' => 'cf_ref_987654321012345',
            'refund_arn' => 'ARN9988776655',
            'idempotency_key' => 'ref_idemp_auto_01',
            'amount_minor' => 150000,
            'currency' => 'INR',
            'status' => 'processed',
            'reason' => 'Late payment auto-refund',
            'refund_source' => 'system_auto_late_payment',
        ]);

        $migration = require database_path(self::REFUNDS_BASELINE);

        $this->assertRollbackBlocked($migration, 'reservation_refunds=1');
        $this->assertTrue(Schema::hasTable('reservation_refunds'));
    }

    public function test_rollback_blocks_when_cashfree_vendor_id_exists(): void
    {
        $owner = $this->createActiveOwner();

        $profile = new OwnerFinancialProfile;
        $profile->forceFill([
            'owner_id' => $owner->id,
            'cashfree_vendor_id' => 'mln_vnd_guard_1',
            'cashfree_vendor_status' => 'active',
        ])->save();

        $migration = require database_path(self::PARTNER_PROFILES_BASELINE);

        $this->assertRollbackBlocked($migration, 'owner_financial_profiles=1');
        $this->assertTrue(Schema::hasTable('owner_financial_profiles'));
    }

    public function test_rollback_blocks_when_settlements_utrs_transfers_or_ledger_entries_exist(): void
    {
        [$reservation, $user, $owner] = $this->createReservationForFinancialGuard();

        $profile = new OwnerFinancialProfile;
        $profile->forceFill([
            'owner_id' => $owner->id,
            'cashfree_vendor_id' => 'mln_vnd_stl_1',
            'cashfree_vendor_status' => 'active',
        ])->save();

        $payment = ReservationPayment::create([
            'reservation_id' => $reservation->id,
            'user_id' => $user->id,
            'gateway' => 'cashfree',
            'gateway_mode' => 'sandbox',
            'gateway_order_id' => 'mln_ord_stl_guard',
            'gateway_payment_id' => 'cf_pay_stl_01',
            'idempotency_key' => 'idemp_stl_guard',
            'amount_minor' => 150000,
            'currency' => 'INR',
            'status' => PaymentStatus::Captured,
        ]);

        $settlement = new PartnerSettlement;
        $settlement->forceFill([
            'settlement_reference' => 'STL-2026-GUARD01',
            'owner_id' => $owner->id,
            'owner_financial_profile_id' => $profile->id,
            'period_start' => now()->subDays(7)->toDateString(),
            'period_end' => now()->toDateString(),
            'gateway' => 'cashfree',
            'provider_transfer_id' => 'cf_split_guard_01',
            'provider_utr' => 'UTR202612070001',
            'gross_booking_value_minor' => 150000,
            'commission_amount_minor' => 18000,
            'commission_tax_amount_minor' => 3240,
            'statutory_deductions_minor' => 150,
            'net_settlement_amount_minor' => 128610,
            'currency' => 'INR',
            'status' => SettlementStatus::Settled,
        ])->save();

        $transfer = new ProviderTransfer;
        $transfer->forceFill([
            'transfer_reference' => 'XFER-2026-GUARD01',
            'partner_settlement_id' => $settlement->id,
            'reservation_payment_id' => $payment->id,
            'gateway' => 'cashfree',
            'gateway_mode' => 'sandbox',
            'destination_account_id' => 'mln_vnd_stl_1',
            'gateway_transfer_id' => 'cf_split_guard_01',
            'provider_settlement_id' => 'cf_stl_99001122',
            'utr' => 'UTR202612070001',
            'amount_minor' => 128610,
            'currency' => 'INR',
            'status' => ProviderTransferStatus::Processed,
            'idempotency_key' => 'xfer_guard_01',
        ])->save();

        $ledger = new FinancialLedgerEntry;
        $ledger->forceFill([
            'entry_reference' => 'LED-2026-GUARD01',
            'journal_reference' => 'JRN-2026-GUARD01',
            'entry_category' => LedgerEntryCategory::TransferCompleted,
            'owner_id' => $owner->id,
            'entity_type' => 'partner_settlement',
            'entity_id' => $settlement->id,
            'debit_minor' => 128610,
            'credit_minor' => 0,
            'currency' => 'INR',
            'posted_at' => now(),
            'notes' => 'Guard test entry',
        ])->save();

        $migration = require database_path(self::SETTLEMENTS_BASELINE);

        $this->assertRollbackBlocked($migration, 'partner_settlements=1');
        $this->assertRollbackBlocked($migration, 'provider_transfers=1');
        $this->assertRollbackBlocked($migration, 'financial_ledger_entries=1');
        $this->assertTrue(Schema::hasTable('partner_settlements'));
        $this->assertTrue(Schema::hasTable('provider_transfers'));
        $this->assertTrue(Schema::hasTable('financial_ledger_entries'));
    }

    /**
     * @return array{0: Reservation, 1: User, 2: Owner}
     */
    private function createReservationForFinancialGuard(): array
    {
        $owner = $this->createActiveOwner();
        $property = $this->createBookableProperty($owner);
        $roomType = $this->createBookableRoomType($property, dailyRate: 150000);
        $this->createActiveRoom($property, $roomType);
        $user = $this->createCustomerUser();

        $payload = $this->validReservationPayload($property, $roomType);
        $this->submitReservation($user, $payload)->assertRedirect();
        $reservation = Reservation::query()->where('submission_token', $payload['submission_token'])->firstOrFail();

        return [$reservation, $user, $owner];
    }

    private function assertRollbackBlocked(object $migration, string $expectedToken): void
    {
        $blocked = false;
        $message = '';

        try {
            $migration->down();
        } catch (RuntimeException $exception) {
            $message = $exception->getMessage();
            $blocked = str_contains($message, 'Refusing destructive rollback')
                && str_contains($message, $expectedToken);
        }

        $this->assertTrue($blocked, "Expected rollback refusal containing [{$expectedToken}], got: {$message}");
    }
}
