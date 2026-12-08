<?php

declare(strict_types=1);

namespace Tests\Feature\Financial;

use App\Actions\Financial\ApprovePartnerSettlement;
use App\Actions\Financial\RecordRelocationSubsidy;
use App\Actions\Financial\ReleasePartnerSettlement;
use App\Actions\Payments\ProcessCashfreeWebhookEvent;
use App\Actions\Protection\CreateProtectionCase;
use App\Enums\AdminRole;
use App\Enums\CaseCategory;
use App\Enums\CommissionSnapshotStatus;
use App\Enums\FinancialOnboardingStatus;
use App\Enums\LinkedAccountStatus;
use App\Enums\PaymentStatus;
use App\Enums\ProviderTransferStatus;
use App\Enums\RefundStatus;
use App\Enums\RelocationSubsidyStatus;
use App\Enums\ReservationStatus;
use App\Enums\SettlementItemType;
use App\Enums\SettlementStatus;
use App\Models\Admin;
use App\Models\OwnerFinancialProfile;
use App\Models\PartnerSettlement;
use App\Models\PartnerSettlementItem;
use App\Models\PlatformRelocationSubsidy;
use App\Models\ProviderTransfer;
use App\Models\Reservation;
use App\Models\ReservationPayment;
use App\Models\ReservationRefund;
use App\Services\Financial\FinancialLedgerService;
use App\Services\Payments\CashfreeEasySplitService;
use App\Services\Payments\CashfreeGateway;
use Carbon\CarbonImmutable;
use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\ReservationTestHelpers;
use Tests\TestCase;

class PartnerSettlementTransferTest extends TestCase
{
    use ReservationTestHelpers;

    /** @var array<string, array<string, mixed>> */
    private array $providerTransfers = [];

    private ?\Closure $orderGetInterceptor = null;

    protected function setUp(): void
    {
        parent::setUp();

        $this->assertSame('sqlite', DB::getDriverName());
        $this->assertSame(':memory:', DB::getDatabaseName());
        $this->artisan('migrate', ['--force' => true])->assertSuccessful();

        config([
            'malon.settlements.enabled' => true,
            'malon.payments.live_enabled' => false,
            'cashfree.enabled' => true,
            'cashfree.mode' => 'sandbox',
            'cashfree.live_enabled' => false,
            'cashfree.client_id' => 'cf_test_settlements',
            'cashfree.client_secret' => 'cf_test_settlements_secret',
            'cashfree.api_version' => '2026-01-01',
            'cashfree.easy_split.enabled' => true,
            'cashfree.easy_split.deferred_hold_enabled' => true,
            'cashfree.easy_split.schedule_option' => 1,
        ]);

        $this->app->forgetInstance(CashfreeEasySplitService::class);
        $this->app->forgetInstance(CashfreeGateway::class);
    }

    private function createFinanceAdmin(): Admin
    {
        return Admin::factory()->create([
            'role' => AdminRole::Finance,
            'is_active' => true,
            'two_factor_confirmed_at' => now(),
            'two_factor_secret' => 'test-secret',
        ]);
    }

    /** @return array{Admin, PartnerSettlement, ReservationPayment, PartnerSettlementItem} */
    private function setupApprovedSettlement(int $refundMinor = 0): array
    {
        $admin = $this->createFinanceAdmin();
        $owner = $this->createActiveOwner();

        $profile = OwnerFinancialProfile::create([
            'owner_id' => $owner->id,
            'legal_business_name' => 'Vizag Coastal Homestay',
            'business_constitution' => 'individual',
            'pan_number' => 'VIZAG1234F',
            'pan_verified_at' => now(),
            'gst_registered' => false,
            'supplier_legal_classification' => 'unregistered',
            'cashfree_vendor_id' => 'mln_vnd_vizag_001',
            'cashfree_vendor_status' => 'ACTIVE',
            'linked_account_status' => LinkedAccountStatus::Active,
            'bank_beneficiary_name' => 'K. Rama Rao',
            'bank_account_number_masked' => '•••• •••• 4321',
            'bank_ifsc' => 'SBIN0000888',
            'bank_name' => 'State Bank of India',
            'onboarding_status' => FinancialOnboardingStatus::Active,
            'verified_at' => now(),
        ]);

        $property = $this->createBookableProperty($owner);
        $roomType = $this->createBookableRoomType($property, dailyRate: 100000);
        $this->createActiveRoom($property, $roomType);
        $user = $this->createCustomerUser();

        $checkIn = CarbonImmutable::now('Asia/Kolkata')->addDays(1)->toDateString();
        $payload = $this->validReservationPayload($property, $roomType, $checkIn, durationQuantity: 1);
        $this->submitReservation($user, $payload)->assertRedirect();
        $reservation = Reservation::query()->where('submission_token', $payload['submission_token'])->firstOrFail();

        $reservation->forceFill([
            'status' => ReservationStatus::Confirmed,
            'commission_status' => CommissionSnapshotStatus::SettlementPending,
            'check_in_date' => CarbonImmutable::now('Asia/Kolkata')->subDays(4)->toDateString(),
            'checkout_date' => CarbonImmutable::now('Asia/Kolkata')->subDays(2)->toDateString(),
        ])->save();

        $payment = ReservationPayment::create([
            'reservation_id' => $reservation->id,
            'user_id' => $user->id,
            'gateway' => 'cashfree',
            'gateway_mode' => 'sandbox',
            'gateway_order_id' => 'mln_ord_vizag_001',
            'gateway_payment_id' => 'cf_pay_vizag_001',
            'idempotency_key' => 'idemp_vizag_001',
            'amount_minor' => 100000,
            'currency' => 'INR',
            'status' => $refundMinor > 0 ? PaymentStatus::PartiallyRefunded : PaymentStatus::Captured,
            'captured_at' => now()->subDays(4),
        ]);

        $netPayable = 88100 - $refundMinor;

        $settlement = PartnerSettlement::create([
            'settlement_reference' => 'TPS-2026-VIZAG001',
            'owner_id' => $owner->id,
            'owner_financial_profile_id' => $profile->id,
            'period_start' => now()->subDays(4)->toDateString(),
            'period_end' => now()->subDays(2)->toDateString(),
            'currency' => 'INR',
            'gross_booking_value_minor' => 100000,
            'commission_amount_minor' => 10000,
            'commission_tax_amount_minor' => 1800,
            'statutory_deductions_minor' => 100,
            'refund_adjustments_minor' => $refundMinor,
            'relocation_adjustments_minor' => 0,
            'other_adjustments_minor' => 0,
            'net_settlement_amount_minor' => $netPayable,
            'status' => SettlementStatus::Approved,
            'approved_by_admin_id' => $admin->id,
            'approved_at' => now(),
        ]);

        $item = PartnerSettlementItem::create([
            'partner_settlement_id' => $settlement->id,
            'reservation_id' => $reservation->id,
            'reservation_payment_id' => $payment->id,
            'item_type' => SettlementItemType::BookingPayable,
            'gross_amount_minor' => 100000,
            'commission_amount_minor' => 10000,
            'commission_tax_amount_minor' => 1800,
            'tax_deduction_minor' => 100,
            'refund_deduction_minor' => $refundMinor,
            'net_payable_minor' => $netPayable,
        ]);

        if ($refundMinor > 0) {
            ReservationRefund::create([
                'reservation_payment_id' => $payment->id,
                'reservation_id' => $reservation->id,
                'initiated_by_admin_id' => $admin->id,
                'gateway_refund_id' => 'rfnd_vizag_001',
                'idempotency_key' => 'refund_idemp_vizag_001',
                'amount_minor' => $refundMinor,
                'currency' => 'INR',
                'status' => RefundStatus::Processed,
                'reason' => 'Partial cancellation adjustment',
                'gateway_processed_at' => now()->subDay(),
            ]);
        }

        return [$admin, $settlement, $payment, $item];
    }

    public function test_underfunded_relocation_subsidy_is_blocked_from_automated_easy_split_for_manual_disbursement(): void
    {
        [$admin, $settlement, $subsidy] = $this->setupUnderfundedRelocation();
        app(ApprovePartnerSettlement::class)->execute($settlement, $admin);
        $this->fakeTransfer('cf_split_relocation_payment');

        try {
            app(ReleasePartnerSettlement::class)->execute($settlement, $admin);
            $this->fail('Expected automated Easy Split release to block non-order-linked relocation subsidies.');
        } catch (ValidationException $exception) {
            $this->assertArrayHasKey('settlement', $exception->errors());
            $this->assertStringContainsString('manual Finance disbursement', (string) ($exception->errors()['settlement'][0] ?? ''));
        }

        Http::assertNothingSent();
        $this->assertSame(RelocationSubsidyStatus::Approved, $subsidy->refresh()->status);
        $this->assertSame(SettlementStatus::Approved, $settlement->refresh()->status);
        $this->assertDatabaseCount('provider_transfers', 0);
    }

    public function test_fully_funded_relocation_settlement_splits_against_original_captured_cashfree_order(): void
    {
        [$admin, $settlement, $payment, $item] = $this->setupApprovedSettlement();
        $replacement = $item->reservation;
        $source = Reservation::factory()->create([
            'status' => ReservationStatus::Cancelled,
            'user_id' => $replacement->user_id,
        ]);
        $replacement->update(['is_relocated_replacement' => true, 'original_reservation_id' => $source->id]);
        $payment->update(['reservation_id' => $source->id]);

        $this->fakeTransfer('cf_split_relocation_capture');
        $released = app(ReleasePartnerSettlement::class)->execute($settlement, $admin);

        $this->assertSame(SettlementStatus::Settled, $released->status);
        $this->assertDatabaseHas('provider_transfers', [
            'partner_settlement_id' => $settlement->id,
            'reservation_payment_id' => $payment->id,
            'gateway' => 'cashfree',
            'gateway_transfer_id' => 'cf_split_relocation_capture',
            'amount_minor' => 88100,
            'status' => ProviderTransferStatus::Processed->value,
        ]);
    }

    public function test_historical_razorpay_route_transfers_cannot_be_released_or_completed_via_cashfree_easy_split(): void
    {
        [$admin, $settlement, $payment] = $this->setupApprovedSettlement();
        $payment->update([
            'gateway' => 'razorpay',
            'gateway_mode' => 'test',
            'gateway_order_id' => 'order_hist_rzp_001',
            'gateway_payment_id' => 'pay_hist_rzp_001',
        ]);
        $this->fakeTransfer('cf_split_blocked_hist');

        $this->actingAs($admin, 'admin')
            ->post(route('admin.settlements.release', $settlement))
            ->assertSessionHasErrors('settlement');

        Http::assertNothingSent();
        $this->assertNoPayoutRecorded($settlement);
    }

    /** @return array{Admin, PartnerSettlement, PlatformRelocationSubsidy} */
    private function setupUnderfundedRelocation(): array
    {
        [$admin, $settlement, $payment, $item] = $this->setupApprovedSettlement();
        $replacement = $item->reservation;
        $source = Reservation::factory()->create([
            'status' => ReservationStatus::Cancelled,
            'user_id' => $replacement->user_id,
        ]);
        $replacement->update(['is_relocated_replacement' => true, 'original_reservation_id' => $source->id]);
        $payment->update(['reservation_id' => $source->id, 'amount_minor' => 60000]);
        $subsidy = app(RecordRelocationSubsidy::class)->execute($source, $replacement, 60000, 100000, admin: $admin);
        $settlement->update(['status' => SettlementStatus::Draft, 'approved_at' => null, 'approved_by_admin_id' => null]);

        return [$admin, $settlement, $subsidy];
    }

    public function test_transfer_to_linked_account_succeeds_and_transitions_settlement(): void
    {
        [$admin, $settlement, $payment] = $this->setupApprovedSettlement();
        $this->fakeTransfer('cf_split_vizag_001');

        $this->actingAs($admin, 'admin')
            ->from(route('admin.settlements.show', $settlement))
            ->post(route('admin.settlements.release', $settlement))
            ->assertRedirect(route('admin.settlements.show', $settlement))
            ->assertSessionHasNoErrors();

        $this->assertSame(SettlementStatus::Settled, $settlement->fresh()->status);
        Http::assertSentCount(1);
        $this->assertDatabaseHas('provider_transfers', [
            'partner_settlement_id' => $settlement->id,
            'reservation_payment_id' => $payment->id,
            'gateway' => 'cashfree',
            'gateway_transfer_id' => 'cf_split_vizag_001',
            'destination_account_id' => 'mln_vnd_vizag_001',
            'amount_minor' => 88100,
            'status' => ProviderTransferStatus::Processed->value,
        ]);
    }

    public function test_partially_refunded_payment_releases_net_of_refund(): void
    {
        [$admin, $settlement, $payment] = $this->setupApprovedSettlement(refundMinor: 50000);
        $this->fakeTransfer('cf_split_vizag_partial');

        $result = app(ReleasePartnerSettlement::class)->execute($settlement, $admin);

        $this->assertSame(SettlementStatus::Settled, $result->status);
        $this->assertDatabaseHas('provider_transfers', [
            'partner_settlement_id' => $settlement->id,
            'reservation_payment_id' => $payment->id,
            'gateway' => 'cashfree',
            'amount_minor' => 38100,
            'status' => ProviderTransferStatus::Processed->value,
        ]);
    }

    public function test_pending_transfer_retains_the_payable_and_is_not_resent(): void
    {
        [$admin, $settlement, $payment] = $this->setupApprovedSettlement();
        $this->fakeTransfer('cf_split_vizag_001', status: 'pending');

        $release = app(ReleasePartnerSettlement::class);
        $release->execute($settlement, $admin);
        $result = $release->execute($settlement->fresh(), $admin);

        $this->assertSame(SettlementStatus::TransferPending, $result->status);
        $this->assertSame('pending', $result->provider_status);
        $this->assertNotNull($result->transfer_initiated_at);
        $this->assertNull($result->settled_at);
        $this->assertSame(CommissionSnapshotStatus::SettlementPending, $payment->reservation->commission_status);
        $this->assertDatabaseHas('provider_transfers', ['status' => ProviderTransferStatus::Pending->value, 'processed_at' => null]);
        $this->assertDatabaseCount('financial_ledger_entries', 0);
        Http::assertSentCount(1);
    }

    public function test_batch_settles_only_after_every_transfer_is_processed(): void
    {
        [$admin, $settlement, $payment, $item] = $this->setupApprovedSettlement();
        $this->addSecondPayableItem($settlement, $payment, $item);
        Http::fake([
            'https://sandbox.cashfree.com/pg/easy-split/orders/mln_ord_vizag_001/split' => fn (Request $request) => $this->routeResponse($request, 'cf_split_vizag_001', 'pending'),
            'https://sandbox.cashfree.com/pg/easy-split/orders/mln_ord_vizag_002/split' => fn (Request $request) => $this->routeResponse($request, 'cf_split_vizag_002', 'created'),
        ]);
        app(ReleasePartnerSettlement::class)->execute($settlement, $admin);

        $this->sendTransferWebhook('SETTLEMENT_SUCCESS', 'cf_split_vizag_001', 'evt_first');
        $this->assertSame(SettlementStatus::TransferPending, $settlement->fresh()->status);
        $this->assertNull($settlement->fresh()->settled_at);
        $this->assertDatabaseCount('financial_ledger_entries', 2);

        $this->sendTransferWebhook('SETTLEMENT_SUCCESS', 'cf_split_vizag_002', 'evt_second');
        $this->assertSame(SettlementStatus::Settled, $settlement->fresh()->status);
        $this->assertNotNull($settlement->fresh()->settled_at);
        $this->assertSame([CommissionSnapshotStatus::Settled, CommissionSnapshotStatus::Settled], $settlement->items()->with('reservation')->get()->map(fn (PartnerSettlementItem $item) => $item->reservation->commission_status)->all());
        $this->assertDatabaseCount('financial_ledger_entries', 4);
    }

    public function test_provider_events_cannot_repost_or_regress_a_completed_transfer(): void
    {
        [$admin, $settlement] = $this->setupApprovedSettlement();
        $this->fakeTransfer('cf_split_vizag_001');
        app(ReleasePartnerSettlement::class)->execute($settlement, $admin);

        $this->sendTransferWebhook('SETTLEMENT_SUCCESS', 'cf_split_vizag_001', 'evt_repeat');
        $this->sendTransferWebhook('SETTLEMENT_FAILED', 'cf_split_vizag_001', 'evt_late_failure');

        $this->assertDatabaseCount('financial_ledger_entries', 2);
        $this->assertDatabaseHas('provider_transfers', ['gateway_transfer_id' => 'cf_split_vizag_001', 'status' => ProviderTransferStatus::Processed->value]);
        $this->assertSame(SettlementStatus::Settled, $settlement->fresh()->status);
    }

    public function test_provider_failure_is_recorded_and_a_confirmed_failed_attempt_can_be_retried(): void
    {
        [$admin, $settlement] = $this->setupApprovedSettlement();
        $posts = 0;
        Http::fake([
            'https://sandbox.cashfree.com/pg/easy-split/orders/mln_ord_vizag_001/split' => function (Request $request) use (&$posts): PromiseInterface {
                return ++$posts === 1
                    ? $this->routeResponse($request, 'cf_split_failed_001', 'failed')
                    : $this->routeResponse($request, 'cf_split_retry_001');
            },
        ]);

        $this->actingAs($admin, 'admin')->post(route('admin.settlements.release', $settlement))
            ->assertSessionHasErrors('settlement');

        $this->assertSame(SettlementStatus::Failed, $settlement->fresh()->status);
        $this->assertNull($settlement->fresh()->settled_at);
        $this->assertDatabaseHas('provider_transfers', [
            'gateway_transfer_id' => 'cf_split_failed_001',
            'status' => ProviderTransferStatus::Failed->value,
            'error_description' => 'Rejected by provider',
        ]);
        $this->assertDatabaseCount('financial_ledger_entries', 0);

        $this->post(route('admin.settlements.release', $settlement))->assertSessionHasNoErrors();

        $this->assertSame(SettlementStatus::Settled, $settlement->fresh()->status);
        $this->assertDatabaseCount('provider_transfers', 2);
        $this->assertDatabaseCount('financial_ledger_entries', 2);
        Http::assertSentCount(2);
    }

    public function test_a_pending_transfer_can_fail_without_posting_a_completion_journal(): void
    {
        [$admin, $settlement] = $this->setupApprovedSettlement();
        $this->fakeTransfer('cf_split_vizag_001', status: 'pending');
        app(ReleasePartnerSettlement::class)->execute($settlement, $admin);

        $this->sendTransferWebhook('SETTLEMENT_FAILED', 'cf_split_vizag_001', 'evt_failure');

        $this->assertDatabaseHas('provider_transfers', ['gateway_transfer_id' => 'cf_split_vizag_001', 'status' => ProviderTransferStatus::Failed->value]);
        $this->assertSame(SettlementStatus::Failed, $settlement->fresh()->status);
        $this->assertNull($settlement->fresh()->settled_at);
        $this->assertDatabaseCount('financial_ledger_entries', 0);
    }

    public function test_a_simulated_transfer_cannot_be_completed_by_the_webhook(): void
    {
        [$admin, $settlement] = $this->setupApprovedSettlement();
        $this->fakeTransfer('cf_split_vizag_001', status: 'pending');
        app(ReleasePartnerSettlement::class)->execute($settlement, $admin);
        $settlement->update(['status' => SettlementStatus::TransferPending, 'settled_at' => null]);
        $settlement->providerTransfers()->update(['gateway_transfer_id' => 'trf_mock_vizag']);

        $this->sendTransferWebhook('SETTLEMENT_SUCCESS', 'trf_mock_vizag', 'evt_simulated');

        $this->assertSame(SettlementStatus::TransferPending, $settlement->fresh()->status);
        $this->assertDatabaseCount('financial_ledger_entries', 0);
    }

    public function test_unapproved_settlement_cannot_be_released(): void
    {
        [$admin, $settlement] = $this->setupApprovedSettlement();

        $settlement->forceFill(['status' => SettlementStatus::Draft])->save();

        $this->expectException(ValidationException::class);

        $action = app(ReleasePartnerSettlement::class);
        $action->execute($settlement, $admin);
    }

    public function test_double_transfer_is_prevented_when_balance_insufficient(): void
    {
        [$admin, $settlement, $payment] = $this->setupApprovedSettlement();

        // Simulate that payment of ₹1,000 has already had ₹900 transferred
        ProviderTransfer::create([
            'transfer_reference' => 'TRN-PRIOR-001',
            'partner_settlement_id' => null,
            'reservation_payment_id' => $payment->id,
            'gateway' => 'cashfree',
            'gateway_mode' => 'sandbox',
            'destination_account_id' => 'mln_vnd_vizag_001',
            'amount_minor' => 90000,
            'currency' => 'INR',
            'idempotency_key' => 'idemp_prior_001',
            'status' => ProviderTransferStatus::Processed->value,
        ]);

        // Item asks for 88100 (₹881), but only ₹100 is left on the payment!
        $this->expectException(ValidationException::class);

        $action = app(ReleasePartnerSettlement::class);
        $action->execute($settlement, $admin);
    }

    #[DataProvider('unavailablePayoutConfigurations')]
    public function test_finance_cannot_release_when_payouts_are_unavailable(string $setting, bool|string $value): void
    {
        [$admin, $settlement] = $this->setupApprovedSettlement();
        config([$setting => $value]);
        $this->app->forgetInstance(CashfreeEasySplitService::class);
        $this->fakeTransfer('cf_split_vizag_001');

        $this->actingAs($admin, 'admin')
            ->post(route('admin.settlements.release', $settlement))
            ->assertSessionHasErrors('settlement');

        Http::assertNothingSent();
        $this->assertNoPayoutRecorded($settlement);
    }

    /** @return array<string, array{string, bool|string}> */
    public static function unavailablePayoutConfigurations(): array
    {
        return [
            'settlements disabled' => ['malon.settlements.enabled', false],
            'Easy Split disabled' => ['cashfree.easy_split.enabled', false],
            'missing client id' => ['cashfree.client_id', ''],
            'placeholder client id' => ['cashfree.client_id', 'cf_placeholder_id'],
            'missing secret' => ['cashfree.client_secret', ''],
            'production mode in testing' => ['cashfree.mode', 'production'],
            'live mode outside production' => ['malon.payments.live_enabled', true],
        ];
    }

    public function test_operations_cannot_release_settlements(): void
    {
        [$admin, $settlement] = $this->setupApprovedSettlement();
        $admin->update(['role' => AdminRole::Operations]);
        $this->fakeTransfer('cf_split_vizag_001');

        $this->actingAs($admin, 'admin')
            ->post(route('admin.settlements.release', $settlement))
            ->assertForbidden();

        Http::assertNothingSent();
        $this->assertNoPayoutRecorded($settlement);
    }

    public function test_production_cannot_record_a_sandbox_payout_as_paid(): void
    {
        [$admin, $settlement] = $this->setupApprovedSettlement();
        app()->detectEnvironment(fn (): string => 'production');
        $this->app->forgetInstance(CashfreeEasySplitService::class);
        $this->fakeTransfer('cf_split_vizag_001');

        $this->actingAs($admin, 'admin')
            ->post(route('admin.settlements.release', $settlement))
            ->assertSessionHasErrors('settlement');

        Http::assertNothingSent();
        $this->assertNoPayoutRecorded($settlement);
    }

    public function test_production_can_release_with_live_mode_and_live_credentials(): void
    {
        [$admin, $settlement] = $this->setupApprovedSettlement();
        app()->detectEnvironment(fn (): string => 'production');
        config([
            'malon.payments.live_enabled' => true,
            'cashfree.live_enabled' => true,
            'cashfree.mode' => 'production',
            'cashfree.client_id' => 'cf_live_TEST_ONLY',
            'cashfree.client_secret' => 'cf_live_SECRET_ONLY',
        ]);
        $this->app->forgetInstance(CashfreeEasySplitService::class);
        Http::fake([
            'https://api.cashfree.com/pg/easy-split/orders/mln_ord_vizag_001/split' => fn (Request $request) => $this->routeResponse($request, 'cf_split_vizag_live_001'),
        ]);

        $this->actingAs($admin, 'admin')
            ->post(route('admin.settlements.release', $settlement))
            ->assertSessionHasNoErrors();

        Http::assertSentCount(1);
        $this->assertSame(SettlementStatus::Settled, $settlement->fresh()->status);
    }

    public function test_super_admin_retains_settlement_release_permission(): void
    {
        [$admin, $settlement] = $this->setupApprovedSettlement();
        $admin->update(['role' => AdminRole::SuperAdmin]);
        $this->fakeTransfer('cf_split_vizag_001');

        $this->actingAs($admin, 'admin')
            ->post(route('admin.settlements.release', $settlement))
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        Http::assertSentCount(1);
        $this->assertSame(SettlementStatus::Settled, $settlement->fresh()->status);
    }

    #[DataProvider('invalidTransferIdentifiers')]
    public function test_release_rejects_simulated_or_missing_provider_transfer_identifiers(?string $transferId): void
    {
        [$admin, $settlement] = $this->setupApprovedSettlement();
        $this->fakeTransfer($transferId);

        $this->actingAs($admin, 'admin')
            ->post(route('admin.settlements.release', $settlement))
            ->assertSessionHasErrors('settlement');

        $this->assertSame(SettlementStatus::TransferPending, $settlement->fresh()->status);
        $this->assertDatabaseHas('provider_transfers', ['status' => 'uncertain', 'gateway_transfer_id' => null]);
        $this->assertDatabaseCount('financial_ledger_entries', 0);
    }

    /** @return array<string, array{?string}> */
    public static function invalidTransferIdentifiers(): array
    {
        return [
            'simulated' => ['trf_mock_vizag'],
            'missing' => [null],
        ];
    }

    public function test_release_rejects_a_simulated_linked_account(): void
    {
        [$admin, $settlement] = $this->setupApprovedSettlement();
        $settlement->financialProfile->update(['cashfree_vendor_id' => 'acc_mock_vizag']);
        $this->fakeTransfer('cf_split_vizag_001');

        $this->actingAs($admin, 'admin')
            ->post(route('admin.settlements.release', $settlement))
            ->assertSessionHasErrors('settlement');

        Http::assertNothingSent();
        $this->assertNoPayoutRecorded($settlement);
    }

    public function test_release_does_not_count_an_existing_simulated_transfer(): void
    {
        [$admin, $settlement, $payment] = $this->setupApprovedSettlement();
        $settlement->providerTransfers()->create([
            'transfer_reference' => 'TRN-SIMULATED-001',
            'reservation_payment_id' => $payment->id,
            'gateway' => 'cashfree',
            'gateway_mode' => 'sandbox',
            'gateway_transfer_id' => 'trf_mock_vizag',
            'destination_account_id' => 'mln_vnd_vizag_001',
            'amount_minor' => 88100,
            'currency' => 'INR',
            'idempotency_key' => 'idemp_simulated_001',
            'status' => ProviderTransferStatus::Processed,
        ]);
        $this->fakeTransfer('cf_split_vizag_001');

        $this->actingAs($admin, 'admin')
            ->post(route('admin.settlements.release', $settlement))
            ->assertSessionHasErrors('settlement');

        Http::assertNothingSent();
        $this->assertSame(SettlementStatus::Approved, $settlement->fresh()->status);
        $this->assertDatabaseCount('provider_transfers', 1);
        $this->assertDatabaseCount('financial_ledger_entries', 0);
    }

    public function test_release_requires_a_provider_payment_identifier(): void
    {
        [$admin, $settlement, $payment] = $this->setupApprovedSettlement();
        $payment->update(['gateway_payment_id' => null]);
        $this->fakeTransfer('cf_split_vizag_001', 'mln_ord_vizag_001');

        $this->actingAs($admin, 'admin')
            ->post(route('admin.settlements.release', $settlement))
            ->assertSessionHasErrors('settlement');

        Http::assertNothingSent();
        $this->assertNoPayoutRecorded($settlement);
    }

    public function test_accepted_transfer_with_lost_response_is_claimed_durably_and_never_resent(): void
    {
        [$admin, $settlement] = $this->setupApprovedSettlement();
        $posts = 0;
        $claimedBeforeSend = false;
        $providerVisible = false;
        Http::fake(function (Request $request) use (&$posts, &$claimedBeforeSend, &$providerVisible) {
            if ($request->method() === 'POST' && str_ends_with($request->url(), '/recon/vendor')) {
                return Http::response(['data' => []]);
            }

            if ($request->method() === 'GET') {
                $orderId = rawurldecode(basename($request->url()));

                return $providerVisible && isset($this->providerTransfers[$orderId])
                    ? Http::response($this->providerTransfers[$orderId])
                    : Http::response(['vendors' => [], 'status' => 'PENDING']);
            }

            $posts++;
            $claimedBeforeSend = DB::transactionLevel() === 0
                && ProviderTransfer::query()->where('status', 'uncertain')->exists();
            $this->routeResponse($request, 'cf_split_lost_response');

            throw new ConnectionException('Provider accepted the split but the response was lost.');
        });

        $this->actingAs($admin, 'admin');
        $this->post(route('admin.settlements.release', $settlement))->assertSessionHasErrors('settlement');
        $this->post(route('admin.settlements.release', $settlement))->assertSessionHasErrors('settlement');

        $this->assertTrue($claimedBeforeSend);
        $this->assertSame(1, $posts);
        $this->assertDatabaseHas('provider_transfers', ['status' => 'uncertain', 'gateway_transfer_id' => null]);
        $this->assertDatabaseCount('financial_ledger_entries', 0);

        $this->artisan('malon:reconcile-settlements')->assertFailed();
        $this->post(route('admin.settlements.release', $settlement))->assertSessionHasErrors('settlement');
        $this->assertDatabaseHas('provider_transfers', ['status' => 'uncertain']);
        $this->assertSame(1, $posts);

        $providerVisible = true;
        $this->artisan('malon:reconcile-settlements')->assertSuccessful();

        $this->assertSame(SettlementStatus::Settled, $settlement->fresh()->status);
        $this->assertDatabaseHas('provider_transfers', ['status' => 'processed', 'gateway_transfer_id' => 'cf_split_lost_response']);
        $this->assertDatabaseCount('financial_ledger_entries', 2);
        $this->assertSame(1, $posts);
    }

    public function test_release_cannot_send_a_claim_that_an_outer_transaction_could_roll_back(): void
    {
        [$admin, $settlement] = $this->setupApprovedSettlement();
        $this->fakeTransfer('cf_split_vizag_001');

        DB::beginTransaction();
        try {
            app(ReleasePartnerSettlement::class)->execute($settlement, $admin);
            $this->fail('Release must refuse to dispatch from another database transaction.');
        } catch (\LogicException $exception) {
            $this->assertStringContainsString('durable transfer claim', $exception->getMessage());
        } finally {
            DB::rollBack();
        }

        Http::assertNothingSent();
        $this->assertNoPayoutRecorded($settlement);
    }

    public function test_later_transfer_failure_preserves_the_first_transfer_and_its_journal(): void
    {
        [$admin, $settlement, $payment, $item] = $this->setupApprovedSettlement();
        $this->addSecondPayableItem($settlement, $payment, $item);
        Http::fake(fn (Request $request) => str_contains($request->url(), 'mln_ord_vizag_002')
            ? Http::response([], 503)
            : $this->routeResponse($request, 'cf_split_vizag_001'));

        $this->actingAs($admin, 'admin')->post(route('admin.settlements.release', $settlement))
            ->assertSessionHasErrors('settlement');

        $this->assertDatabaseHas('provider_transfers', ['gateway_transfer_id' => 'cf_split_vizag_001', 'status' => 'processed']);
        $this->assertDatabaseHas('provider_transfers', ['status' => 'uncertain']);
        $this->assertDatabaseCount('financial_ledger_entries', 2);
        $this->assertSame(SettlementStatus::TransferPending, $settlement->fresh()->status);
        Http::assertSentCount(2);
    }

    public function test_database_failure_after_acceptance_preserves_the_claim(): void
    {
        [$admin, $settlement] = $this->setupApprovedSettlement();
        Http::fake(function (Request $request) {
            if ($request->method() === 'POST' && str_ends_with($request->url(), '/recon/vendor')) {
                return Http::response(['data' => []]);
            }

            if ($request->method() === 'GET') {
                $orderId = rawurldecode(basename($request->url()));

                return Http::response($this->providerTransfers[$orderId] ?? []);
            }

            return $this->routeResponse($request, 'cf_split_vizag_001');
        });
        $ledger = app(FinancialLedgerService::class);
        $this->mock(FinancialLedgerService::class)->shouldReceive('recordTransferCompleted')
            ->once()->andThrow(new \RuntimeException('Database unavailable.'));
        $this->actingAs($admin, 'admin')->post(route('admin.settlements.release', $settlement))
            ->assertSessionHasErrors('settlement');

        $this->assertDatabaseHas('provider_transfers', ['status' => 'uncertain']);
        $this->assertDatabaseCount('financial_ledger_entries', 0);
        Http::assertSentCount(1);
        $this->post(route('admin.settlements.release', $settlement))->assertSessionHasErrors('settlement');
        Http::assertSentCount(1);

        $this->instance(FinancialLedgerService::class, $ledger);
        $this->artisan('malon:reconcile-settlements')->assertSuccessful();

        $this->assertSame(SettlementStatus::Settled, $settlement->fresh()->status);
        $this->assertDatabaseCount('financial_ledger_entries', 2);
    }

    public function test_second_release_cannot_dispatch_during_the_first_provider_call(): void
    {
        [$admin, $settlement] = $this->setupApprovedSettlement();
        $posts = 0;
        Http::fake(function (Request $request) use ($admin, $settlement, &$posts) {
            if (++$posts === 1) {
                try {
                    app(ReleasePartnerSettlement::class)->execute($settlement->fresh(), $admin);
                } catch (ValidationException) {
                    // The in-flight claim blocks the second release.
                }
            }

            return $this->routeResponse($request, 'cf_split_vizag_001');
        });

        app(ReleasePartnerSettlement::class)->execute($settlement, $admin);

        $this->assertSame(1, $posts);
        $this->assertDatabaseCount('financial_ledger_entries', 2);
    }

    public function test_approved_total_mismatch_blocks_every_provider_call(): void
    {
        [$admin, $settlement, $payment, $item] = $this->setupApprovedSettlement();
        $this->addSecondPayableItem($settlement, $payment, $item);
        $settlement->update(['net_settlement_amount_minor' => 81200]);
        $item->update(['net_payable_minor' => 0, 'refund_deduction_minor' => 95000]);
        Http::fake(fn (Request $request) => $this->routeResponse($request, 'cf_split_vizag_002'));

        $this->actingAs($admin, 'admin')->post(route('admin.settlements.release', $settlement))
            ->assertSessionHasErrors('settlement');

        Http::assertNothingSent();
        $this->assertNoPayoutRecorded($settlement);
    }

    public function test_unmatched_delivery_stays_recoverable(): void
    {
        $this->sendTransferWebhook('SETTLEMENT_SUCCESS', 'cf_split_early', 'evt_early');

        $this->assertDatabaseHas('payment_webhook_events', [
            'event_type' => 'SETTLEMENT_SUCCESS', 'header_idempotency_key' => 'evt_early', 'status' => 'unresolved', 'processed_at' => null,
        ]);
    }

    public function test_early_webhook_replays_after_provider_state_is_visible_without_double_posting(): void
    {
        $this->freezeTime();
        [$admin, $settlement] = $this->setupApprovedSettlement();
        Http::fake([
            'https://sandbox.cashfree.com/pg/easy-split/orders/mln_ord_vizag_001/split' => function (Request $request): PromiseInterface {
                $response = $this->routeResponse($request, 'cf_split_early', 'pending');
                $this->assertDatabaseHas('provider_transfers', ['status' => 'uncertain', 'gateway_transfer_id' => null]);
                $this->sendTransferWebhook('SETTLEMENT_SUCCESS', 'cf_split_early', 'evt_early', updateProviderState: false);
                $this->assertDatabaseHas('payment_webhook_events', ['event_type' => 'SETTLEMENT_SUCCESS', 'header_idempotency_key' => 'evt_early', 'status' => 'unresolved', 'processed_at' => null]);

                return $response;
            },
        ]);

        app(ReleasePartnerSettlement::class)->execute($settlement, $admin);
        $this->assertDatabaseHas('provider_transfers', ['status' => 'pending', 'gateway_transfer_id' => 'cf_split_early']);
        $this->assertDatabaseCount('financial_ledger_entries', 0);

        $this->sendTransferWebhook('SETTLEMENT_SUCCESS', 'cf_split_early', 'evt_early');
        $this->sendTransferWebhook('SETTLEMENT_SUCCESS', 'cf_split_early', 'evt_early');
        $this->sendTransferWebhook('SETTLEMENT_FAILED', 'cf_split_early', 'evt_older_failure');

        $this->assertDatabaseHas('payment_webhook_events', ['event_type' => 'SETTLEMENT_SUCCESS', 'header_idempotency_key' => 'evt_early', 'status' => 'processed']);
        $this->assertDatabaseCount('payment_webhook_events', 2);
        $this->assertSame(SettlementStatus::Settled, $settlement->fresh()->status);
        $this->assertDatabaseCount('financial_ledger_entries', 2);
    }

    public function test_failed_transfer_webhook_can_be_delivered_again(): void
    {
        [$admin, $settlement] = $this->setupApprovedSettlement();
        $this->fakeTransfer('cf_split_vizag_001', status: 'pending');
        app(ReleasePartnerSettlement::class)->execute($settlement, $admin);
        $ledger = app(FinancialLedgerService::class);
        $this->mock(FinancialLedgerService::class)->shouldReceive('recordTransferCompleted')
            ->once()->andThrow(new \RuntimeException('Database temporarily unavailable.'));

        $ts = (string) now()->getTimestampMs();
        $payload = json_encode([
            'type' => 'SETTLEMENT_SUCCESS',
            'event_time' => now()->toIso8601String(),
            'data' => [
                'settlement' => [
                    'cf_split_id' => 'cf_split_vizag_001',
                    'order_id' => 'mln_ord_vizag_001',
                    'settlement_id' => 'cf_setl_replay_01',
                    'utr' => 'UTRREPLAY001',
                ],
            ],
        ], JSON_THROW_ON_ERROR);
        $signature = base64_encode(hash_hmac('sha256', $ts.$payload, 'cf_test_settlements_secret', true));
        $action = app(ProcessCashfreeWebhookEvent::class);

        try {
            $action->execute($payload, $signature, $ts, 'evt_replay');
            $this->fail('Expected the webhook to fail before retry.');
        } catch (\RuntimeException $exception) {
            $this->assertSame('Database temporarily unavailable.', $exception->getMessage());
        }
        $this->instance(FinancialLedgerService::class, $ledger);

        $action->execute($payload, $signature, $ts, 'evt_replay');

        $this->assertDatabaseHas('payment_webhook_events', ['event_type' => 'SETTLEMENT_SUCCESS', 'header_idempotency_key' => 'evt_replay', 'status' => 'processed']);
        $this->assertDatabaseCount('financial_ledger_entries', 2);
    }

    public function test_production_callback_cannot_promote_a_historical_sandbox_transfer(): void
    {
        [$admin, $settlement] = $this->setupApprovedSettlement();
        $this->fakeTransfer('cf_split_historical_sandbox', status: 'pending');
        app(ReleasePartnerSettlement::class)->execute($settlement, $admin);
        $settlement->providerTransfers()->update(['gateway_mode' => 'sandbox', 'gateway_payment_id' => null]);
        app()->instance('env', 'production');
        config([
            'malon.payments.live_enabled' => true,
            'cashfree.live_enabled' => true,
            'cashfree.mode' => 'production',
            'cashfree.client_id' => 'cf_live_settlements',
            'cashfree.client_secret' => 'cf_test_settlements_secret',
        ]);
        $this->app->forgetInstance(CashfreeEasySplitService::class);
        $this->app->forgetInstance(CashfreeGateway::class);

        $this->sendTransferWebhook('SETTLEMENT_SUCCESS', 'cf_split_historical_sandbox', 'evt_sandbox');

        $this->assertSame(SettlementStatus::TransferPending, $settlement->fresh()->status);
        $this->assertDatabaseCount('financial_ledger_entries', 0);
        $this->assertDatabaseHas('payment_webhook_events', ['event_type' => 'SETTLEMENT_SUCCESS', 'header_idempotency_key' => 'evt_sandbox', 'status' => 'unresolved']);
        Http::assertSentCount(1);
    }

    #[DataProvider('eligibleSettlementHolds')]
    public function test_financial_admin_can_hold_a_pre_dispatch_settlement(AdminRole $role, SettlementStatus $status): void
    {
        [$admin, $settlement] = $this->setupApprovedSettlement();
        $admin->update(['role' => $role]);
        $settlement->update(['status' => $status]);

        $this->actingAs($admin, 'admin')
            ->post(route('admin.settlements.hold', $settlement), ['reason' => 'Finance review'])
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $this->assertSame(SettlementStatus::OnHold, $settlement->fresh()->status);
        $this->assertStringContainsString('Finance review', $settlement->fresh()->admin_notes);
        $this->post(route('admin.settlements.release', $settlement))->assertSessionHasErrors('settlement');
        Http::assertNothingSent();
    }

    /** @return array<string, array{AdminRole, SettlementStatus}> */
    public static function eligibleSettlementHolds(): array
    {
        return [
            'Finance draft' => [AdminRole::Finance, SettlementStatus::Draft],
            'Finance pending approval' => [AdminRole::Finance, SettlementStatus::PendingApproval],
            'Finance approved' => [AdminRole::Finance, SettlementStatus::Approved],
            'Super Admin approved' => [AdminRole::SuperAdmin, SettlementStatus::Approved],
        ];
    }

    public function test_operations_cannot_hold_a_settlement(): void
    {
        [$admin, $settlement] = $this->setupApprovedSettlement();
        $admin->update(['role' => AdminRole::Operations]);

        $this->actingAs($admin, 'admin')
            ->post(route('admin.settlements.hold', $settlement), ['reason' => 'Operations request'])
            ->assertForbidden();

        $this->assertSame(SettlementStatus::Approved, $settlement->fresh()->status);
        Http::assertNothingSent();
    }

    public function test_approval_cannot_overwrite_a_hold_using_stale_settlement_state(): void
    {
        [$admin, $settlement] = $this->setupApprovedSettlement();
        $settlement->update(['status' => SettlementStatus::Draft]);
        $staleDraft = $settlement->fresh();

        $this->actingAs($admin, 'admin')
            ->post(route('admin.settlements.hold', $settlement), ['reason' => 'Finance review'])
            ->assertSessionHasNoErrors();

        $this->expectException(ValidationException::class);

        try {
            app(ApprovePartnerSettlement::class)->execute($staleDraft, $admin);
        } finally {
            $this->assertSame(SettlementStatus::OnHold, $settlement->fresh()->status);
            $this->assertDatabaseCount('financial_ledger_entries', 0);
        }
    }

    #[DataProvider('invalidSettlementHolds')]
    public function test_finance_cannot_hold_terminal_settlements(SettlementStatus $status): void
    {
        [$admin, $settlement] = $this->setupApprovedSettlement();
        $settlement->update(['status' => $status]);

        $this->actingAs($admin, 'admin')
            ->post(route('admin.settlements.hold', $settlement), ['reason' => 'Finance review'])
            ->assertSessionHasErrors('settlement');

        $this->assertSame($status, $settlement->fresh()->status);
        Http::assertNothingSent();
    }

    /** @return array<string, array{SettlementStatus}> */
    public static function invalidSettlementHolds(): array
    {
        return [
            'settled' => [SettlementStatus::Settled],
            'cancelled' => [SettlementStatus::Cancelled],
            'reversed' => [SettlementStatus::Reversed],
            'failed' => [SettlementStatus::Failed],
        ];
    }

    public function test_pending_transfer_and_its_attempt_cannot_be_put_on_hold(): void
    {
        [$admin, $settlement] = $this->setupApprovedSettlement();
        $this->fakeTransfer('cf_split_vizag_hold', status: 'pending');
        app(ReleasePartnerSettlement::class)->execute($settlement, $admin);

        $this->actingAs($admin, 'admin')
            ->post(route('admin.settlements.hold', $settlement), ['reason' => 'Finance review'])
            ->assertSessionHasErrors('settlement');
        $this->assertSame(SettlementStatus::TransferPending, $settlement->fresh()->status);

        $settlement->update(['status' => SettlementStatus::Approved, 'transfer_initiated_at' => null]);
        $this->post(route('admin.settlements.hold', $settlement), ['reason' => 'Finance review'])
            ->assertSessionHasErrors('settlement');
        $this->assertSame(SettlementStatus::Approved, $settlement->fresh()->status);
        $this->assertDatabaseHas('provider_transfers', ['gateway_transfer_id' => 'cf_split_vizag_hold', 'status' => 'pending']);
        Http::assertSentCount(1);
    }

    public function test_callback_can_complete_a_historically_held_batch_without_duplicate_journals(): void
    {
        [$admin, $settlement, $payment] = $this->setupApprovedSettlement();
        $this->fakeTransfer('cf_split_vizag_held', status: 'pending');
        app(ReleasePartnerSettlement::class)->execute($settlement, $admin);
        $settlement->update(['status' => SettlementStatus::OnHold]);

        $this->sendTransferWebhook('SETTLEMENT_SUCCESS', 'cf_split_vizag_held', 'evt_held');
        $this->sendTransferWebhook('SETTLEMENT_SUCCESS', 'cf_split_vizag_held', 'evt_held_again');

        $this->assertSame(SettlementStatus::Settled, $settlement->fresh()->status);
        $this->assertNotNull($settlement->fresh()->settled_at);
        $this->assertSame(CommissionSnapshotStatus::Settled, $payment->reservation->fresh()->commission_status);
        $this->assertDatabaseCount('financial_ledger_entries', 2);
    }

    public function test_hold_requested_during_completion_callback_is_rejected(): void
    {
        [$admin, $settlement] = $this->setupApprovedSettlement();
        $this->fakeTransfer('cf_split_completing', status: 'pending');
        app(ReleasePartnerSettlement::class)->execute($settlement, $admin);
        $providerOrderSplit = $this->providerTransfers['mln_ord_vizag_001'];

        $this->orderGetInterceptor = function () use ($admin, $settlement, $providerOrderSplit): PromiseInterface {
            $this->actingAs($admin, 'admin')
                ->post(route('admin.settlements.hold', $settlement), ['reason' => 'Concurrent finance request'])
                ->assertSessionHasErrors('settlement');

            $completed = $providerOrderSplit;
            $completed['status'] = 'SUCCESS';
            $completed['vendors'][0]['status'] = 'SUCCESS';

            return Http::response($completed);
        };

        $this->artisan('malon:reconcile-settlements')->assertSuccessful();

        $this->assertSame(SettlementStatus::Settled, $settlement->fresh()->status);
        $this->assertDatabaseCount('financial_ledger_entries', 2);
    }

    public function test_partially_paid_historical_hold_keeps_the_remaining_batch_on_hold(): void
    {
        [$admin, $settlement, $payment, $item] = $this->setupApprovedSettlement();
        $this->addSecondPayableItem($settlement, $payment, $item);
        Http::fake([
            'https://sandbox.cashfree.com/pg/easy-split/orders/mln_ord_vizag_001/split' => fn (Request $request) => $this->routeResponse($request, 'cf_split_held_first', 'pending'),
            'https://sandbox.cashfree.com/pg/easy-split/orders/mln_ord_vizag_002/split' => fn (Request $request) => $this->routeResponse($request, 'cf_split_held_second', 'pending'),
        ]);
        app(ReleasePartnerSettlement::class)->execute($settlement, $admin);
        $settlement->update(['status' => SettlementStatus::OnHold]);

        $this->sendTransferWebhook('SETTLEMENT_SUCCESS', 'cf_split_held_first', 'evt_held_partial');
        $this->sendTransferWebhook('SETTLEMENT_SUCCESS', 'cf_split_held_first', 'evt_held_partial_again');

        $settlement->refresh();
        $this->assertSame(SettlementStatus::OnHold, $settlement->status);
        $this->assertSame('partially_processed', $settlement->provider_status);
        $this->assertNull($settlement->settled_at);
        $this->assertSame(CommissionSnapshotStatus::SettlementPending, $payment->reservation->fresh()->commission_status);
        $this->assertDatabaseCount('financial_ledger_entries', 2);
        $this->assertDatabaseHas('provider_transfers', ['gateway_transfer_id' => 'cf_split_held_second', 'status' => 'pending']);
        Http::assertSentCount(2);
    }

    public function test_reconciliation_repairs_a_paid_historical_hold_without_redispatching_or_reposting(): void
    {
        [$admin, $settlement, $payment] = $this->setupApprovedSettlement();
        $this->fakeTransfer('cf_split_already_paid', status: 'pending');
        app(ReleasePartnerSettlement::class)->execute($settlement, $admin);
        $this->sendTransferWebhook('SETTLEMENT_SUCCESS', 'cf_split_already_paid', 'evt_already_paid');
        $processedAt = $settlement->providerTransfers()->sole()->processed_at;
        $settlement->update(['status' => SettlementStatus::OnHold, 'settled_at' => null]);
        $payment->reservation->update(['commission_status' => CommissionSnapshotStatus::SettlementPending]);

        $this->providerTransfers['mln_ord_vizag_001']['status'] = 'SUCCESS';
        $this->providerTransfers['mln_ord_vizag_001']['vendors'][0]['status'] = 'SUCCESS';

        $this->artisan('malon:reconcile-settlements')->assertSuccessful();
        $this->artisan('malon:reconcile-settlements')->assertSuccessful();

        $settlement->refresh();
        $this->assertSame(SettlementStatus::Settled, $settlement->status);
        $this->assertEquals($processedAt, $settlement->settled_at);
        $this->assertSame(CommissionSnapshotStatus::Settled, $payment->reservation->fresh()->commission_status);
        $this->assertDatabaseCount('financial_ledger_entries', 2);
    }

    public function test_unresolved_grievance_blocks_settlement_approval(): void
    {
        [$admin, $settlement, $payment] = $this->setupApprovedSettlement();
        $settlement->update([
            'status' => SettlementStatus::Draft,
            'approved_by_admin_id' => null,
            'approved_at' => null,
        ]);

        app(CreateProtectionCase::class)->execute(
            $payment->reservation,
            $payment->reservation->user,
            [
                'category' => CaseCategory::PropertyUnavailable->value,
                'description' => 'Host denied entry at arrival; requesting emergency relocation or refund.',
            ],
        );

        try {
            app(ApprovePartnerSettlement::class)->execute($settlement->fresh(), $admin);
            $this->fail('Expected ValidationException when approving settlement with an unresolved protection case.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('settlement', $e->errors());
        }

        $this->assertSame(SettlementStatus::Draft, $settlement->fresh()->status);
    }

    public function test_unresolved_grievance_raised_after_approval_blocks_payout_release(): void
    {
        [$admin, $settlement, $payment] = $this->setupApprovedSettlement();
        $this->fakeTransfer('cf_split_should_not_send');

        // Customer submits a qualifying grievance AFTER the settlement was approved
        app(CreateProtectionCase::class)->execute(
            $payment->reservation,
            $payment->reservation->user,
            [
                'category' => CaseCategory::FoodNotProvided->value,
                'description' => 'Disclosed meals were not provided during stay.',
            ],
        );

        try {
            app(ReleasePartnerSettlement::class)->execute($settlement->fresh(), $admin);
            $this->fail('Expected ValidationException when releasing payout for reservation with unresolved grievance.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('settlement', $e->errors());
        }

        $this->assertNoPayoutRecorded($settlement);
        Http::assertNothingSent();
    }

    public function test_grievance_on_second_item_blocks_remaining_payout_while_preserving_already_dispatched_first_transfer(): void
    {
        [$admin, $settlement, $payment, $item] = $this->setupApprovedSettlement();
        $this->addSecondPayableItem($settlement, $payment, $item);

        $secondItem = $settlement->items()->where('id', '!=', $item->id)->firstOrFail();
        $secondReservation = $secondItem->reservation;

        // When first transfer is dispatched, customer concurrently files a grievance on the second reservation
        Http::fake([
            'https://sandbox.cashfree.com/pg/easy-split/orders/mln_ord_vizag_001/split' => function (Request $request) use ($secondReservation): PromiseInterface {
                app(CreateProtectionCase::class)->execute(
                    $secondReservation,
                    $secondReservation->user,
                    [
                        'category' => CaseCategory::SafetyConcern->value,
                        'description' => 'Urgent safety issue raised before second item payout claim.',
                    ],
                );

                return $this->routeResponse($request, 'cf_split_vizag_item1_ok', 'processed');
            },
            'https://sandbox.cashfree.com/pg/easy-split/orders/mln_ord_vizag_002/split' => fn (Request $request) => $this->routeResponse($request, 'cf_split_vizag_item2_blocked', 'processed'),
        ]);

        try {
            app(ReleasePartnerSettlement::class)->execute($settlement->fresh(), $admin);
            $this->fail('Expected ValidationException when second reservation has an unresolved grievance before its payout claim.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('settlement', $e->errors());
        }

        // First transfer MUST remain preserved as Processed (never marked unpaid or deleted)
        $this->assertDatabaseHas('provider_transfers', [
            'partner_settlement_id' => $settlement->id,
            'reservation_payment_id' => $payment->id,
            'gateway_transfer_id' => 'cf_split_vizag_item1_ok',
            'status' => ProviderTransferStatus::Processed->value,
        ]);
        // Second transfer MUST NOT have been created or dispatched
        $this->assertDatabaseMissing('provider_transfers', [
            'partner_settlement_id' => $settlement->id,
            'reservation_payment_id' => $secondItem->reservation_payment_id,
        ]);
        $this->assertSame(1, ProviderTransfer::query()->where('partner_settlement_id', $settlement->id)->count());
        Http::assertSentCount(1);
    }

    public function test_transfer_reversed_webhook_updates_processed_transfer_and_settled_batch(): void
    {
        [$admin, $settlement] = $this->setupApprovedSettlement();
        $this->fakeTransfer('cf_split_vizag_rev_01', status: 'processed');

        app(ReleasePartnerSettlement::class)->execute($settlement, $admin);
        $this->assertSame(SettlementStatus::Settled, $settlement->fresh()->status);

        $this->sendTransferWebhook('SETTLEMENT_REVERSED', 'cf_split_vizag_rev_01', 'evt_trf_reversed_01', updateProviderState: false);

        $this->assertSame(ProviderTransferStatus::Reversed, $settlement->providerTransfers()->sole()->status);
        $this->assertSame(SettlementStatus::Reversed, $settlement->fresh()->status);
        $this->assertSame('reversed', $settlement->fresh()->provider_status);
    }

    public function test_partial_reversal_and_single_transfer_reversal_keep_batch_off_fully_reversed_until_all_reversed(): void
    {
        // 1. Single-transfer partial reversal + duplicate webhook protection + completing partial reversal
        [$admin, $settlement] = $this->setupApprovedSettlement();
        $this->fakeTransfer('cf_split_vizag_part_01', status: 'processed');
        app(ReleasePartnerSettlement::class)->execute($settlement, $admin);
        $this->assertSame(SettlementStatus::Settled, $settlement->fresh()->status);

        $ts = (string) now()->getTimestampMs();
        $partialRaw = json_encode([
            'type' => 'SETTLEMENT_REVERSED',
            'event_time' => now()->toIso8601String(),
            'data' => [
                'reversal' => [
                    'reversal_id' => 'cf_rvsl_part_001',
                    'cf_split_id' => 'cf_split_vizag_part_01',
                    'order_id' => 'mln_ord_vizag_001',
                    'amount' => 300.0,
                    'currency' => 'INR',
                ],
            ],
        ], JSON_THROW_ON_ERROR);
        $partialSig = base64_encode(hash_hmac('sha256', $ts.$partialRaw, 'cf_test_settlements_secret', true));

        $this->call('POST', route('webhooks.cashfree'), server: [
            'HTTP_X_WEBHOOK_SIGNATURE' => $partialSig,
            'HTTP_X_WEBHOOK_TIMESTAMP' => $ts,
            'HTTP_X_IDEMPOTENCY_KEY' => 'evt_part_rev_1',
            'CONTENT_TYPE' => 'application/json',
        ], content: $partialRaw)->assertOk();

        // Duplicate delivery with new event ID but same reversal_id must be idempotent
        $this->call('POST', route('webhooks.cashfree'), server: [
            'HTTP_X_WEBHOOK_SIGNATURE' => $partialSig,
            'HTTP_X_WEBHOOK_TIMESTAMP' => $ts,
            'HTTP_X_IDEMPOTENCY_KEY' => 'evt_part_rev_1_dup',
            'CONTENT_TYPE' => 'application/json',
        ], content: $partialRaw)->assertOk();

        $transfer = $settlement->providerTransfers()->sole();
        $this->assertSame(ProviderTransferStatus::Processed, $transfer->status);
        $this->assertSame(SettlementStatus::OnHold, $settlement->fresh()->status);
        $this->assertSame('partially_reversed', $settlement->fresh()->provider_status);
        $this->assertSame(1, $transfer->reversals()->count());

        // Complete the remaining reversal (58100 + 30000 = 88100)
        $remainingRaw = json_encode([
            'type' => 'SETTLEMENT_REVERSED',
            'event_time' => now()->toIso8601String(),
            'data' => [
                'reversal' => [
                    'reversal_id' => 'cf_rvsl_part_002',
                    'cf_split_id' => 'cf_split_vizag_part_01',
                    'order_id' => 'mln_ord_vizag_001',
                    'amount' => 581.0,
                    'currency' => 'INR',
                ],
            ],
        ], JSON_THROW_ON_ERROR);
        $this->call('POST', route('webhooks.cashfree'), server: [
            'HTTP_X_WEBHOOK_SIGNATURE' => base64_encode(hash_hmac('sha256', $ts.$remainingRaw, 'cf_test_settlements_secret', true)),
            'HTTP_X_WEBHOOK_TIMESTAMP' => $ts,
            'HTTP_X_IDEMPOTENCY_KEY' => 'evt_part_rev_2',
            'CONTENT_TYPE' => 'application/json',
        ], content: $remainingRaw)->assertOk();

        $this->assertSame(2, $transfer->fresh()->reversals()->count());
        $this->assertSame(ProviderTransferStatus::Reversed, $transfer->fresh()->status);
        $this->assertSame(SettlementStatus::Reversed, $settlement->fresh()->status);
        $this->assertSame('reversed', $settlement->fresh()->provider_status);
    }

    public function test_multi_transfer_settlement_partial_reversal_holds_batch_until_all_transfers_reversed(): void
    {
        [$admin2, $batch2, $payment2, $item2] = $this->setupApprovedSettlement();
        $this->addSecondPayableItem($batch2, $payment2, $item2);

        Http::fake([
            'https://sandbox.cashfree.com/pg/easy-split/orders/mln_ord_vizag_001/split' => fn (Request $r) => $this->routeResponse($r, 'cf_split_multi_1', 'processed'),
            'https://sandbox.cashfree.com/pg/easy-split/orders/mln_ord_vizag_002/split' => fn (Request $r) => $this->routeResponse($r, 'cf_split_multi_2', 'processed'),
            'https://sandbox.cashfree.com/pg/easy-split/orders/*' => fn (Request $r) => Http::response($this->providerTransfers[rawurldecode(basename($r->url()))] ?? []),
        ]);

        app(ReleasePartnerSettlement::class)->execute($batch2, $admin2);
        $this->assertSame(SettlementStatus::Settled, $batch2->fresh()->status);

        $this->sendTransferWebhook('SETTLEMENT_REVERSED', 'cf_split_multi_1', 'evt_multi_rev_1', updateProviderState: false);

        $this->assertSame(SettlementStatus::OnHold, $batch2->fresh()->status);
        $this->assertSame('partially_reversed', $batch2->fresh()->provider_status);

        $this->sendTransferWebhook('SETTLEMENT_REVERSED', 'cf_split_multi_2', 'evt_multi_rev_2', updateProviderState: false);

        $this->assertSame(SettlementStatus::Reversed, $batch2->fresh()->status);
        $this->assertSame('reversed', $batch2->fresh()->provider_status);
    }

    private function routeResponse(Request $request, ?string $transferId, string $status = 'processed'): PromiseInterface
    {
        $splitItem = $request['split'][0];
        $orderId = rawurldecode(basename(dirname($request->url())));
        $cfStatus = match (strtolower($status)) {
            'processed', 'success' => 'SUCCESS',
            'failed' => 'FAILED',
            'reversed' => 'REVERSED',
            default => 'PENDING',
        };

        $vendorEntry = [
            'vendor_id' => $splitItem['vendor_id'],
            'cf_split_id' => $transferId,
            'amount' => $splitItem['amount'],
            'status' => $cfStatus,
        ];

        $entity = [
            'cf_split_id' => $transferId,
            'order_id' => $orderId,
            'status' => $cfStatus,
            'vendors' => [$vendorEntry],
            'message' => $cfStatus === 'FAILED' ? 'Rejected by provider' : null,
        ];
        if ($transferId !== null) {
            $this->providerTransfers[$orderId] = $entity;
            $this->providerTransfers[$transferId] = $entity;
        }

        return Http::response($entity);
    }

    private function fakeTransfer(?string $transferId, string $orderId = 'mln_ord_vizag_001', string $status = 'processed'): void
    {
        Http::fake([
            "https://sandbox.cashfree.com/pg/easy-split/orders/{$orderId}/split" => fn (Request $request) => $this->routeResponse($request, $transferId, $status),
            "https://sandbox.cashfree.com/pg/easy-split/orders/{$orderId}" => function () use ($orderId) {
                if ($this->orderGetInterceptor !== null) {
                    return ($this->orderGetInterceptor)();
                }

                return Http::response(
                    $this->providerTransfers[$orderId] ?? ['message' => 'Not found'],
                    isset($this->providerTransfers[$orderId]) ? 200 : 404,
                );
            },
            'https://sandbox.cashfree.com/pg/recon/vendor' => Http::response(['data' => []]),
        ]);
    }

    private function addSecondPayableItem(PartnerSettlement $settlement, ReservationPayment $payment, PartnerSettlementItem $item): void
    {
        $reservation = $payment->reservation->replicate();
        $reservation->forceFill(['booking_reference' => 'RES-VIZAG-SECOND', 'submission_token' => (string) Str::uuid()])->save();

        $secondPayment = $payment->replicate();
        $secondPayment->forceFill([
            'reservation_id' => $reservation->id,
            'gateway_order_id' => 'mln_ord_vizag_002',
            'gateway_payment_id' => 'cf_pay_vizag_002',
            'idempotency_key' => 'idemp_vizag_002',
        ])->save();

        $item->replicate()->forceFill([
            'reservation_id' => $reservation->id,
            'reservation_payment_id' => $secondPayment->id,
        ])->save();
        $settlement->update(['net_settlement_amount_minor' => $item->net_payable_minor * 2]);
    }

    private function sendTransferWebhook(string $type, string $transferId, string $eventId, bool $updateProviderState = true): void
    {
        $ts = (string) now()->getTimestampMs();
        $orderId = $this->providerTransfers[$transferId]['order_id'] ?? 'mln_ord_vizag_001';
        if ($type === 'SETTLEMENT_REVERSED') {
            $payload = json_encode([
                'type' => 'SETTLEMENT_REVERSED',
                'event_time' => now()->toIso8601String(),
                'data' => [
                    'reversal' => [
                        'reversal_id' => 'cf_rvsl_'.$eventId,
                        'cf_split_id' => $transferId,
                        'order_id' => $orderId,
                        'currency' => 'INR',
                    ],
                ],
            ], JSON_THROW_ON_ERROR);
        } else {
            $payload = json_encode([
                'type' => $type,
                'event_time' => now()->toIso8601String(),
                'data' => [
                    'settlement' => [
                        'cf_split_id' => $transferId,
                        'order_id' => $orderId,
                        'settlement_id' => 'cf_setl_'.$eventId,
                        'utr' => 'UTR_'.$eventId,
                    ],
                ],
            ], JSON_THROW_ON_ERROR);
        }

        $this->call('POST', route('webhooks.cashfree'), server: [
            'HTTP_X_WEBHOOK_SIGNATURE' => base64_encode(hash_hmac('sha256', $ts.$payload, 'cf_test_settlements_secret', true)),
            'HTTP_X_WEBHOOK_TIMESTAMP' => $ts,
            'HTTP_X_IDEMPOTENCY_KEY' => $eventId,
            'CONTENT_TYPE' => 'application/json',
        ], content: $payload)->assertOk();
    }

    private function assertNoPayoutRecorded(PartnerSettlement $settlement): void
    {
        $settlement->refresh();

        $this->assertSame(SettlementStatus::Approved, $settlement->status);
        $this->assertNull($settlement->settled_at);
        $this->assertDatabaseCount('provider_transfers', 0);
        $this->assertDatabaseCount('financial_ledger_entries', 0);
    }
}
