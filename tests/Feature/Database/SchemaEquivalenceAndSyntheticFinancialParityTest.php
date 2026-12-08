<?php

declare(strict_types=1);

namespace Tests\Feature\Database;

use App\Enums\LedgerEntryCategory;
use App\Enums\PaymentStatus;
use App\Enums\ProviderTransferStatus;
use App\Enums\SettlementStatus;
use App\Models\FinancialLedgerEntry;
use App\Models\OwnerFinancialProfile;
use App\Models\PartnerSettlement;
use App\Models\ProviderTransfer;
use App\Models\Reservation;
use App\Models\ReservationPayment;
use App\Models\ReservationRefund;
use App\Services\Database\SchemaBaselineVerifier;
use Database\Seeders\CanonicalReferenceSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Support\ReservationTestHelpers;
use Tests\TestCase;

/**
 * Verifies §24 & §25:
 *  - Schema equivalence against the committed canonical baseline manifest.
 *  - Row-level deterministic SHA-256 parity across synthetic populated Cashfree
 *    payments, auto-refunds, vendor IDs, settlements, transfers, and multi-journal
 *    balanced ledger entries across baseline adoption.
 */
class SchemaEquivalenceAndSyntheticFinancialParityTest extends TestCase
{
    use RefreshDatabase;
    use ReservationTestHelpers;

    public function test_fresh_consolidated_baseline_matches_canonical_schema_manifest_with_zero_diffs(): void
    {
        $this->seed(CanonicalReferenceSeeder::class);

        $verifier = app(SchemaBaselineVerifier::class);
        $result = $verifier->preflight((string) config('database.default'));

        $this->assertSame('already_adopted', $result['status'], implode('; ', $result['errors']));
        $this->assertSame(0, $result['checks']['schema_diffs_count']);
        $this->assertTrue($result['checks']['reference_data_ok']);
        $this->assertTrue($result['checks']['financial_invariants_ok']);
    }

    public function test_synthetic_cashfree_payments_refunds_settlements_and_multi_journal_ledgers_preserve_exact_row_checksums_across_adoption(): void
    {
        $this->seed(CanonicalReferenceSeeder::class);

        // Seed synthetic populated Cashfree financial ecosystem
        $owner = $this->createActiveOwner();
        $property = $this->createBookableProperty($owner);
        $roomType = $this->createBookableRoomType($property, dailyRate: 250000);
        $this->createActiveRoom($property, $roomType);
        $user = $this->createCustomerUser();

        $payload = $this->validReservationPayload($property, $roomType);
        $this->submitReservation($user, $payload)->assertRedirect();
        $reservation = Reservation::query()->where('submission_token', $payload['submission_token'])->firstOrFail();

        $profile = new OwnerFinancialProfile;
        $profile->forceFill([
            'owner_id' => $owner->id,
            'cashfree_vendor_id' => 'mln_vnd_parity_01',
            'cashfree_vendor_status' => 'active',
        ])->save();

        $payment = ReservationPayment::create([
            'reservation_id' => $reservation->id,
            'user_id' => $user->id,
            'gateway' => 'cashfree',
            'gateway_mode' => 'sandbox',
            'gateway_order_id' => 'mln_ord_parity_01',
            'provider_order_reference' => 'cf_ord_9000011223344',
            'gateway_payment_id' => '998877665544332211',
            'payment_session_id' => 'session_parity_01',
            'idempotency_key' => 'idemp_parity_01',
            'amount_minor' => 250000,
            'currency' => 'INR',
            'status' => PaymentStatus::Captured,
        ]);

        ReservationRefund::query()->create([
            'reservation_id' => $reservation->id,
            'reservation_payment_id' => $payment->id,
            'initiated_by_admin_id' => null,
            'gateway' => 'cashfree',
            'gateway_refund_id' => 'mln_ref_parity_01',
            'provider_refund_reference' => 'cf_ref_887766554433221',
            'refund_arn' => 'ARN20261207PARITY',
            'idempotency_key' => 'ref_idemp_parity_01',
            'amount_minor' => 50000,
            'currency' => 'INR',
            'status' => 'processed',
            'reason' => 'Partial synthetic auto-refund',
            'refund_source' => 'system_auto_late_payment',
        ]);

        $settlement = new PartnerSettlement;
        $settlement->forceFill([
            'settlement_reference' => 'STL-2026-PARITY01',
            'owner_id' => $owner->id,
            'owner_financial_profile_id' => $profile->id,
            'period_start' => now()->subDays(7)->toDateString(),
            'period_end' => now()->toDateString(),
            'gateway' => 'cashfree',
            'provider_transfer_id' => 'cf_split_parity_01',
            'provider_utr' => 'UTR2026PARITY001',
            'gross_booking_value_minor' => 200000,
            'commission_amount_minor' => 24000,
            'commission_tax_amount_minor' => 4320,
            'statutory_deductions_minor' => 200,
            'net_settlement_amount_minor' => 171480,
            'currency' => 'INR',
            'status' => SettlementStatus::Settled,
        ])->save();

        $transfer = new ProviderTransfer;
        $transfer->forceFill([
            'transfer_reference' => 'XFER-2026-PARITY01',
            'partner_settlement_id' => $settlement->id,
            'reservation_payment_id' => $payment->id,
            'gateway' => 'cashfree',
            'gateway_mode' => 'sandbox',
            'destination_account_id' => 'mln_vnd_parity_01',
            'gateway_transfer_id' => 'cf_split_parity_01',
            'provider_settlement_id' => 'cf_stl_1122334455',
            'utr' => 'UTR2026PARITY001',
            'amount_minor' => 171480,
            'currency' => 'INR',
            'status' => ProviderTransferStatus::Processed,
            'idempotency_key' => 'xfer_parity_01',
        ])->save();

        // Two balanced journal groups (Group A: payment capture, Group B: settlement transfer)
        $journals = [
            ['LED-PAR-01', 'JRN-PAR-A', 1, LedgerEntryCategory::PaymentCaptured, 250000, 0],
            ['LED-PAR-02', 'JRN-PAR-A', 2, LedgerEntryCategory::PartnerPayable, 0, 214350],
            ['LED-PAR-03', 'JRN-PAR-A', 3, LedgerEntryCategory::CommissionRevenue, 0, 30000],
            ['LED-PAR-04', 'JRN-PAR-A', 4, LedgerEntryCategory::CommissionGst, 0, 5400],
            ['LED-PAR-05', 'JRN-PAR-A', 5, LedgerEntryCategory::TdsWithheld, 0, 250],
            ['LED-PAR-06', 'JRN-PAR-B', 1, LedgerEntryCategory::TransferCompleted, 171480, 0],
            ['LED-PAR-07', 'JRN-PAR-B', 2, LedgerEntryCategory::PartnerPayable, 0, 171480],
        ];
        foreach ($journals as [$ref, $jrn, $line, $cat, $dr, $cr]) {
            $entry = new FinancialLedgerEntry;
            $entry->forceFill([
                'entry_reference' => $ref,
                'journal_reference' => $jrn,
                'line_number' => $line,
                'entry_category' => $cat,
                'owner_id' => $owner->id,
                'entity_type' => 'partner_settlement',
                'entity_id' => $settlement->id,
                'debit_minor' => $dr,
                'credit_minor' => $cr,
                'currency' => 'INR',
                'posted_at' => now(),
            ])->save();
        }

        // Convert migration bookkeeping to pre-adoption 113-row state & compute deterministic checksums
        $manifest = app(SchemaBaselineVerifier::class)->loadManifest();
        Schema::dropIfExists('schema_baseline_adoptions');
        DB::table('migrations')->delete();
        DB::table('migrations')->insert(array_map(
            static fn (string $m): array => ['migration' => $m, 'batch' => 1],
            (array) $manifest['supported_historical_migrations'],
        ));

        $protectedTables = [
            'reservations',
            'reservation_payments',
            'reservation_refunds',
            'owner_financial_profiles',
            'partner_settlements',
            'provider_transfers',
            'financial_ledger_entries',
        ];
        $beforeChecksums = $this->computeTableChecksums($protectedTables);

        // Adopt baseline
        $this->artisan('malon:database:adopt-baseline', ['--backup-verified' => true])
            ->expectsOutputToContain('Baseline adoption outcome: adopted')
            ->assertSuccessful();

        $afterChecksums = $this->computeTableChecksums($protectedTables);
        $this->assertSame($beforeChecksums, $afterChecksums);

        // Verify per-journal balance explicitly
        $unbalanced = DB::select(
            'SELECT journal_reference FROM financial_ledger_entries GROUP BY journal_reference HAVING SUM(debit_minor) != SUM(credit_minor)'
        );
        $this->assertSame([], $unbalanced);

        // Verify unbalanced ledger is rejected by preflight!
        $badEntry = new FinancialLedgerEntry;
        $badEntry->forceFill([
            'entry_reference' => 'LED-PAR-BAD',
            'journal_reference' => 'JRN-PAR-UNBALANCED',
            'line_number' => 1,
            'entry_category' => LedgerEntryCategory::PartnerPayable,
            'owner_id' => $owner->id,
            'entity_type' => 'partner_settlement',
            'entity_id' => $settlement->id,
            'debit_minor' => 5000,
            'credit_minor' => 0,
            'currency' => 'INR',
            'posted_at' => now(),
        ])->save();

        $check = app(SchemaBaselineVerifier::class)->preflight((string) config('database.default'));
        $this->assertSame('rejected', $check['status']);
        $this->assertFalse($check['checks']['financial_invariants_ok']);
    }

    /**
     * @param  list<string>  $tables
     * @return array<string, string>
     */
    private function computeTableChecksums(array $tables): array
    {
        $out = [];
        foreach ($tables as $t) {
            $rows = DB::table($t)->orderBy('id')->get();
            $hashes = [];
            foreach ($rows as $row) {
                $arr = (array) $row;
                ksort($arr);
                $hashes[] = hash('sha256', json_encode($arr, JSON_THROW_ON_ERROR));
            }
            $out[$t] = hash('sha256', implode('|', $hashes));
        }

        return $out;
    }
}
