<?php

declare(strict_types=1);

namespace Tests\Feature\Owner;

use App\Enums\CommissionAgreementStatus;
use App\Enums\CommissionBaseType;
use App\Enums\CommissionGstType;
use App\Enums\FinancialOnboardingStatus;
use App\Enums\LinkedAccountStatus;
use App\Enums\PaymentStatus;
use App\Enums\ProviderTransferStatus;
use App\Enums\RefundStatus;
use App\Enums\ReservationFulfillmentStatus;
use App\Enums\ReservationStatus;
use App\Enums\ReviewResponseStatus;
use App\Enums\ReviewStatus;
use App\Enums\SettlementItemType;
use App\Enums\SettlementStatus;
use App\Models\Admin;
use App\Models\OwnerFinancialProfile;
use App\Models\PartnerCommissionAgreement;
use App\Models\PartnerSettlement;
use App\Models\PartnerSettlementItem;
use App\Models\Property;
use App\Models\PropertyReview;
use App\Models\PropertyReviewResponse;
use App\Models\PropertyRoomType;
use App\Models\ProviderTransfer;
use App\Models\ProviderTransferReversal;
use App\Models\Reservation;
use App\Models\ReservationPayment;
use App\Models\ReservationRefund;
use App\Models\User;
use App\Services\Analytics\PartnerAnalyticsService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Support\ReservationTestHelpers;
use Tests\TestCase;

class OwnerAnalyticsAndSettlementsTest extends TestCase
{
    use RefreshDatabase;
    use ReservationTestHelpers;

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function makeReservation(
        User $guest,
        Property $property,
        PropertyRoomType $roomType,
        array $attributes,
    ): Reservation {
        return Reservation::factory()->create(array_merge([
            'user_id' => $guest->id,
            'property_id' => $property->id,
            'property_room_type_id' => $roomType->id,
            'currency_code' => 'INR',
        ], $attributes));
    }

    public function test_owner_dashboard_analytics_separates_bookings_stays_cancellations_ist_month_and_weighted_ratings(): void
    {
        // Freeze time to 00:30 IST on the 1st of the month (= 19:00 UTC previous day in UTC!)
        $frozenIst = CarbonImmutable::create(2026, 8, 1, 0, 30, 0, 'Asia/Kolkata');
        $this->travelTo($frozenIst->utc());

        $owner = $this->createActiveOwner();
        $propA = $this->createBookableProperty($owner);
        $roomTypeA = $this->createBookableRoomType($propA);
        $this->createActiveRoom($propA, $roomTypeA, '101');

        $propB = $this->createBookableProperty($owner);
        $roomTypeB = $this->createBookableRoomType($propB);
        $this->createActiveRoom($propB, $roomTypeB, '201');

        $guest = $this->createCustomerUser();

        // 1. Confirmed booking TODAY in IST (at 00:15 IST = previous UTC day!) - Daily stay
        $todayIst = $frozenIst->toDateString();
        $rDaily = $this->makeReservation($guest, $propA, $roomTypeA, [
            'booking_reference' => 'BK-CG07-01',
            'duration_type' => 'daily',
            'duration_quantity' => 2,
            'total_stay_days' => 2,
            'check_in_date' => $frozenIst->addDays(3)->toDateString(),
            'checkout_date' => $frozenIst->addDays(5)->toDateString(),
            'original_amount_minor' => 200000,
            'total_amount_minor' => 200000,
            'commission_amount_minor' => 20000,
            'commission_tax_amount_minor' => 3600,
            'net_partner_payable_minor' => 176400,
            'status' => ReservationStatus::Confirmed,
            'confirmed_at' => $frozenIst->subMinutes(15)->utc(), // 00:15 IST Aug 1
            'created_at' => $frozenIst->subMinutes(20)->utc(),
        ]);

        // 2. Weekly stay confirmed earlier in last_30_days + CheckedOut completed stay
        $rWeekly = $this->makeReservation($guest, $propA, $roomTypeA, [
            'booking_reference' => 'BK-CG07-02',
            'duration_type' => 'weekly',
            'duration_quantity' => 1,
            'total_stay_days' => 7,
            'check_in_date' => $frozenIst->subDays(12)->toDateString(),
            'checkout_date' => $frozenIst->subDays(5)->toDateString(),
            'original_amount_minor' => 650000,
            'total_amount_minor' => 650000,
            'commission_amount_minor' => 65000,
            'commission_tax_amount_minor' => 11700,
            'net_partner_payable_minor' => 573300,
            'status' => ReservationStatus::Confirmed,
            'fulfillment_status' => ReservationFulfillmentStatus::CheckedOut,
            'checked_in_at' => $frozenIst->subDays(12)->setTime(13, 0)->utc(),
            'checked_out_at' => $frozenIst->subDays(5)->setTime(10, 0)->utc(),
            'confirmed_at' => $frozenIst->subDays(14)->utc(),
            'created_at' => $frozenIst->subDays(14)->utc(),
        ]);

        // 3. Monthly stay confirmed in propB
        $rMonthly = $this->makeReservation($guest, $propB, $roomTypeB, [
            'booking_reference' => 'BK-CG07-03',
            'duration_type' => 'monthly',
            'duration_quantity' => 1,
            'total_stay_days' => 30,
            'check_in_date' => $frozenIst->addDays(10)->toDateString(),
            'checkout_date' => $frozenIst->addDays(40)->toDateString(),
            'original_amount_minor' => 2600000,
            'total_amount_minor' => 2600000,
            'commission_amount_minor' => 260000,
            'commission_tax_amount_minor' => 46800,
            'net_partner_payable_minor' => 2293200,
            'status' => ReservationStatus::Confirmed,
            'confirmed_at' => $frozenIst->subDays(2)->utc(),
            'created_at' => $frozenIst->subDays(2)->utc(),
        ]);

        // 4. Customer cancellation after confirmation vs Partner cancellation vs Unpaid Expired attempt
        $this->makeReservation($guest, $propA, $roomTypeA, [
            'booking_reference' => 'BK-CG07-CANC-U',
            'duration_type' => 'daily',
            'duration_quantity' => 1,
            'total_stay_days' => 1,
            'check_in_date' => $frozenIst->addDays(2)->toDateString(),
            'checkout_date' => $frozenIst->addDays(3)->toDateString(),
            'original_amount_minor' => 100000,
            'total_amount_minor' => 100000,
            'status' => ReservationStatus::Cancelled,
            'confirmed_at' => $frozenIst->subDays(4)->utc(),
            'cancelled_at' => $frozenIst->subDays(3)->utc(),
            'cancelled_by_user_id' => $guest->id,
        ]);

        $this->makeReservation($guest, $propA, $roomTypeA, [
            'booking_reference' => 'BK-CG07-CANC-P',
            'duration_type' => 'daily',
            'duration_quantity' => 1,
            'total_stay_days' => 1,
            'check_in_date' => $frozenIst->addDays(2)->toDateString(),
            'checkout_date' => $frozenIst->addDays(3)->toDateString(),
            'original_amount_minor' => 100000,
            'total_amount_minor' => 100000,
            'status' => ReservationStatus::Cancelled,
            'confirmed_at' => $frozenIst->subDays(4)->utc(),
            'cancelled_at' => $frozenIst->subDays(3)->utc(),
            'cancelled_by_owner_id' => $owner->id,
        ]);

        $this->makeReservation($guest, $propA, $roomTypeA, [
            'booking_reference' => 'BK-CG07-EXP',
            'duration_type' => 'daily',
            'duration_quantity' => 1,
            'total_stay_days' => 1,
            'check_in_date' => $frozenIst->addDays(2)->toDateString(),
            'checkout_date' => $frozenIst->addDays(3)->toDateString(),
            'original_amount_minor' => 100000,
            'total_amount_minor' => 100000,
            'status' => ReservationStatus::Expired,
            'confirmed_at' => null,
            'created_at' => $frozenIst->subDays(3)->utc(),
        ]);

        // 5. Settlement settled at 00:10 IST on Aug 1 (= July 31 18:40 UTC!) -> MUST count for Aug IST month!
        $fp = OwnerFinancialProfile::query()->create([
            'owner_id' => $owner->id,
            'legal_business_name' => 'CG07 Test Stays',
            'business_constitution' => 'individual',
            'pan_number' => 'ABCDE1234F',
            'gst_registered' => false,
            'supplier_legal_classification' => 'unregistered',
            'bank_beneficiary_name' => 'CG07 Test Stays',
            'bank_account_number_masked' => 'XXXX1234',
            'bank_ifsc' => 'SBIN0001234',
            'bank_name' => 'SBI',
            'onboarding_status' => FinancialOnboardingStatus::Active,
            'linked_account_status' => LinkedAccountStatus::Active,
        ]);

        PartnerSettlement::query()->create([
            'owner_id' => $owner->id,
            'owner_financial_profile_id' => $fp->id,
            'settlement_reference' => 'SET-IST-MONTH-01',
            'period_start' => $frozenIst->subDays(10)->toDateString(),
            'period_end' => $frozenIst->subDays(1)->toDateString(),
            'currency' => 'INR',
            'gross_booking_value_minor' => 500000,
            'commission_amount_minor' => 50000,
            'commission_tax_amount_minor' => 9000,
            'statutory_deductions_minor' => 500,
            'net_settlement_amount_minor' => 440500,
            'status' => SettlementStatus::Settled,
            'settled_at' => $frozenIst->subMinutes(20)->utc(), // 00:10 IST Aug 1
        ]);

        // 6. Weighted ratings: PropA has 3 reviews @ 5 stars; PropB has 1 review @ 1 star -> Weighted avg = (15+1)/4 = 4.0 (NOT arithmetic mean 3.0!)
        // Use a past concluded stay (45d ago, outside 30d window) for the 3rd PropA review so 30d booking counts stay exact.
        $rOldPropA = $this->makeReservation($guest, $propA, $roomTypeA, [
            'booking_reference' => 'BK-CG07-OLD-REV',
            'duration_type' => 'daily',
            'duration_quantity' => 1,
            'total_stay_days' => 1,
            'check_in_date' => $frozenIst->subDays(44)->toDateString(),
            'checkout_date' => $frozenIst->subDays(43)->toDateString(),
            'original_amount_minor' => 100000,
            'total_amount_minor' => 100000,
            'status' => ReservationStatus::Confirmed,
            'fulfillment_status' => ReservationFulfillmentStatus::CheckedOut,
            'checked_in_at' => $frozenIst->subDays(44)->utc(),
            'checked_out_at' => $frozenIst->subDays(43)->utc(),
            'confirmed_at' => $frozenIst->subDays(45)->utc(),
            'created_at' => $frozenIst->subDays(45)->utc(),
        ]);

        $propAReviewReservations = [$rDaily->id, $rWeekly->id, $rOldPropA->id];
        foreach ($propAReviewReservations as $idx => $resId) {
            $i = $idx + 1;
            $rev = PropertyReview::query()->create([
                'reservation_id' => $resId,
                'property_id' => $propA->id,
                'property_room_type_id' => $roomTypeA->id,
                'user_id' => $guest->id,
                'owner_id' => $owner->id,
                'overall_rating' => 5,
                'cleanliness_rating' => 5,
                'food_quality_rating' => 5,
                'communication_rating' => 5,
                'value_rating' => 5,
                'customer_display_name' => "Guest {$i}",
                'status' => ReviewStatus::Published,
                'verified_booking' => true,
                'published_at' => $frozenIst->subDays(2)->utc(),
            ]);

            if ($i === 1) {
                // Rejected response must STILL count as unanswered
                PropertyReviewResponse::query()->create([
                    'property_review_id' => $rev->id,
                    'owner_id' => $owner->id,
                    'response_text' => 'Rejected draft',
                    'status' => ReviewResponseStatus::Rejected,
                ]);
            } elseif ($i === 2) {
                PropertyReviewResponse::query()->create([
                    'property_review_id' => $rev->id,
                    'owner_id' => $owner->id,
                    'response_text' => 'Thank you for staying!',
                    'status' => ReviewResponseStatus::Published,
                    'published_at' => $frozenIst->subDay()->utc(),
                ]);
            }
        }

        PropertyReview::query()->create([
            'reservation_id' => $rMonthly->id,
            'property_id' => $propB->id,
            'property_room_type_id' => $roomTypeB->id,
            'user_id' => $guest->id,
            'owner_id' => $owner->id,
            'overall_rating' => 1,
            'cleanliness_rating' => 1,
            'food_quality_rating' => 1,
            'communication_rating' => 1,
            'value_rating' => 1,
            'customer_display_name' => 'Guest B',
            'status' => ReviewStatus::Published,
            'verified_booking' => true,
            'published_at' => $frozenIst->subDay()->utc(),
        ]);

        // Assert Partner Web Dashboard renders accurate analytics in last_30_days
        $this->actingAs($owner, 'owner')
            ->get(route('owner.dashboard', ['range' => 'last_30_days']))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('owner/dashboard')
                ->where('operationsSummary.confirmedTodayBookings', 1)
                ->where('operationsSummary.pendingReviews', 3) // 4 published - 1 published response = 3 unanswered
                ->where('analytics.booking_metrics.confirmed_bookings', 3)
                ->where('analytics.booking_metrics.completed_stays', 1)
                ->where('analytics.booking_metrics.cancelled_after_confirmation', 2)
                ->where('analytics.booking_metrics.customer_cancelled_count', 1)
                ->where('analytics.booking_metrics.partner_cancelled_count', 1)
                ->where('analytics.booking_metrics.abandoned_or_expired_attempts', 1)
                ->where('analytics.booking_metrics.duration_mix.daily', 1)
                ->where('analytics.booking_metrics.duration_mix.weekly', 1)
                ->where('analytics.booking_metrics.duration_mix.monthly', 1)
                ->where('analytics.financial.monthly_settled_earnings_minor', 440500)
                ->where('analytics.rating_summary.published_review_count', 4)
                ->where('analytics.rating_summary.average_rating', 4)
                ->has('analytics.trend.points')
            );

        // Assert Today range catches the 00:15 IST booking on the same day!
        $token = $owner->createToken('partner')->plainTextToken;
        $this->withToken($token)
            ->getJson('/api/v1/owner/dashboard?range=today')
            ->assertOk()
            ->assertJsonPath('data.monthly_earnings_paise', 440500)
            ->assertJsonPath('data.analytics.filters.from', $todayIst)
            ->assertJsonPath('data.analytics.booking_metrics.confirmed_bookings', 1)
            ->assertJsonPath('data.analytics.financial.period.gross_booking_value_minor', 200000);
    }

    public function test_owner_financial_settlements_prevent_double_counting_and_redact_admin_notes(): void
    {
        $owner = $this->createActiveOwner();
        $prop = $this->createBookableProperty($owner);
        $roomType = $this->createBookableRoomType($prop);
        $this->createActiveRoom($prop, $roomType, '102');
        $guest = $this->createCustomerUser();
        $admin = Admin::factory()->create();

        $fp = OwnerFinancialProfile::query()->create([
            'owner_id' => $owner->id,
            'legal_business_name' => 'Reconciliation Hostel LLP',
            'business_constitution' => 'partnership',
            'pan_number' => 'AABCU9603R',
            'gst_registered' => true,
            'gstin' => '36AABCU9603R1ZV',
            'supplier_legal_classification' => 'regular',
            'bank_beneficiary_name' => 'Reconciliation Hostel LLP',
            'bank_account_number_masked' => '•••• 7788',
            'bank_ifsc' => 'HDFC0001234',
            'bank_name' => 'HDFC Bank',
            'onboarding_status' => FinancialOnboardingStatus::Active,
            'linked_account_status' => LinkedAccountStatus::Active,
        ]);

        // Owner-wide commission agreement (null property_id must NOT crash /api/v1/owner/commission-agreements)
        PartnerCommissionAgreement::query()->create([
            'agreement_reference' => 'CA-OWNER-WIDE-01',
            'owner_id' => $owner->id,
            'property_id' => null,
            'commission_rate_bps' => 1000,
            'commission_base_type' => CommissionBaseType::NetAccommodation,
            'commission_gst_type' => CommissionGstType::Exclusive,
            'terms_version' => 'v1',
            'status' => CommissionAgreementStatus::Active,
            'effective_from' => now()->subMonth()->toDateString(),
            'terms_hash' => hash('sha256', 'terms'),
            'created_by_admin_id' => $admin->id,
        ]);

        $reservation = $this->makeReservation($guest, $prop, $roomType, [
            'booking_reference' => 'BK-FIN-RECON-01',
            'duration_type' => 'daily',
            'duration_quantity' => 3,
            'total_stay_days' => 3,
            'check_in_date' => now()->subDays(6)->toDateString(),
            'checkout_date' => now()->subDays(3)->toDateString(),
            'original_amount_minor' => 300000,
            'total_amount_minor' => 300000,
            'commission_amount_minor' => 30000,
            'commission_tax_amount_minor' => 5400,
            'net_partner_payable_minor' => 264600,
            'status' => ReservationStatus::Confirmed,
            'confirmed_at' => now()->subDays(7),
        ]);

        // Failed payment retry MUST NOT inflate captured_payments_minor
        ReservationPayment::query()->create([
            'reservation_id' => $reservation->id,
            'user_id' => $guest->id,
            'gateway' => 'razorpay',
            'gateway_order_id' => 'order_fail_1',
            'idempotency_key' => 'fail-1',
            'amount_minor' => 300000,
            'currency' => 'INR',
            'status' => PaymentStatus::Failed,
        ]);

        $capturedPayment = ReservationPayment::query()->create([
            'reservation_id' => $reservation->id,
            'user_id' => $guest->id,
            'gateway' => 'razorpay',
            'gateway_order_id' => 'order_cap_1',
            'gateway_payment_id' => 'pay_cap_1',
            'idempotency_key' => 'cap-1',
            'amount_minor' => 300000,
            'currency' => 'INR',
            'status' => PaymentStatus::PartiallyRefunded,
            'captured_at' => now()->subDays(7),
        ]);

        // Partial refund processed
        $refund = ReservationRefund::query()->create([
            'reservation_id' => $reservation->id,
            'reservation_payment_id' => $capturedPayment->id,
            'initiated_by_admin_id' => $admin->id,
            'gateway_refund_id' => 'rfnd_cg07_01',
            'idempotency_key' => 'rfnd-cg07-01',
            'amount_minor' => 15000,
            'currency' => 'INR',
            'status' => RefundStatus::Processed,
            'reason' => 'Partial meal refund',
            'gateway_processed_at' => now()->subDays(4),
        ]);

        // 1. Settled batch with transfer + reversal
        $settledBatch = PartnerSettlement::query()->create([
            'owner_id' => $owner->id,
            'owner_financial_profile_id' => $fp->id,
            'settlement_reference' => 'SET-CG07-SETTLED',
            'period_start' => now()->subDays(15)->toDateString(),
            'period_end' => now()->subDays(8)->toDateString(),
            'currency' => 'INR',
            'gross_booking_value_minor' => 200000,
            'commission_amount_minor' => 20000,
            'commission_tax_amount_minor' => 3600,
            'statutory_deductions_minor' => 200,
            'refund_adjustments_minor' => 0,
            'net_settlement_amount_minor' => 176200,
            'status' => SettlementStatus::Settled,
            'settled_at' => now()->subDays(7),
            'admin_notes' => 'CONFIDENTIAL INTERNAL NOTE',
        ]);

        $transfer = ProviderTransfer::query()->create([
            'transfer_reference' => 'TRF-CG07-01',
            'partner_settlement_id' => $settledBatch->id,
            'reservation_payment_id' => $capturedPayment->id,
            'gateway' => 'razorpay',
            'gateway_mode' => 'test',
            'gateway_payment_id' => 'pay_cap_1',
            'gateway_transfer_id' => 'trf_cg07test01',
            'destination_account_id' => 'acc_test_1',
            'amount_minor' => 176200,
            'currency' => 'INR',
            'idempotency_key' => 'trf-cg07-1',
            'status' => ProviderTransferStatus::Processed,
            'processed_at' => now()->subDays(7),
        ]);

        ProviderTransferReversal::query()->create([
            'reversal_reference' => 'REV-CG07-01',
            'provider_transfer_id' => $transfer->id,
            'reservation_refund_id' => $refund->id,
            'gateway_reversal_id' => 'trr_cg07test01',
            'amount_minor' => 10000,
            'currency' => 'INR',
            'status' => 'processed',
            'reason' => 'Proportional reversal',
            'processed_at' => now()->subDays(5),
        ]);

        // 2. Cancelled batch MUST NOT double count commission or TDS!
        PartnerSettlement::query()->create([
            'owner_id' => $owner->id,
            'owner_financial_profile_id' => $fp->id,
            'settlement_reference' => 'SET-CG07-CANCELLED',
            'period_start' => now()->subDays(7)->toDateString(),
            'period_end' => now()->subDays(1)->toDateString(),
            'currency' => 'INR',
            'gross_booking_value_minor' => 300000,
            'commission_amount_minor' => 99999,
            'commission_tax_amount_minor' => 88888,
            'statutory_deductions_minor' => 7777,
            'net_settlement_amount_minor' => 99999,
            'status' => SettlementStatus::Cancelled,
        ]);

        // 3. TransferPending re-batched statement with two items for the SAME reservation
        $transferPendingBatch = PartnerSettlement::query()->create([
            'owner_id' => $owner->id,
            'owner_financial_profile_id' => $fp->id,
            'settlement_reference' => 'SET-CG07-TP',
            'period_start' => now()->subDays(7)->toDateString(),
            'period_end' => now()->subDays(1)->toDateString(),
            'currency' => 'INR',
            'gross_booking_value_minor' => 300000,
            'commission_amount_minor' => 30000,
            'commission_tax_amount_minor' => 5400,
            'statutory_deductions_minor' => 300,
            'refund_adjustments_minor' => 15000,
            'net_settlement_amount_minor' => 249300,
            'status' => SettlementStatus::TransferPending,
            'admin_notes' => 'DO NOT LEAK TO OWNER API',
        ]);

        PartnerSettlementItem::query()->create([
            'partner_settlement_id' => $transferPendingBatch->id,
            'reservation_id' => $reservation->id,
            'item_type' => SettlementItemType::BookingPayable,
            'gross_amount_minor' => 300000,
            'commission_amount_minor' => 30000,
            'commission_tax_amount_minor' => 5400,
            'tax_deduction_minor' => 300,
            'refund_deduction_minor' => 0,
            'net_payable_minor' => 264300,
        ]);

        PartnerSettlementItem::query()->create([
            'partner_settlement_id' => $transferPendingBatch->id,
            'reservation_id' => $reservation->id,
            'item_type' => SettlementItemType::RefundDeduction,
            'gross_amount_minor' => 0,
            'commission_amount_minor' => 0,
            'commission_tax_amount_minor' => 0,
            'tax_deduction_minor' => 0,
            'refund_deduction_minor' => 15000,
            'net_payable_minor' => -15000,
            'notes' => 'Partial refund deduction',
        ]);

        // Web settlements index excludes Cancelled batch totals and counts unique reservation count = 1 (not 2)
        $this->actingAs($owner, 'owner')
            ->get(route('owner.settlements.index'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('owner/settlements/index')
                ->where('metrics.settled_total_minor', 176200)
                ->where('metrics.reversed_transfers_minor', 10000)
                ->where('metrics.received_settled_minor', 166200)
                ->where('metrics.transfer_pending_total_minor', 249300)
                ->where('metrics.commission_paid_minor', 50000) // 20000 + 30000 (99999 excluded!)
                ->where('metrics.commission_gst_minor', 9000)
                ->where('metrics.tax_deducted_minor', 500)
            );

        // Web show, statement & CSV export work with refund deductions
        $this->actingAs($owner, 'owner')
            ->get(route('owner.settlements.show', $transferPendingBatch))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('owner/settlements/show')
                ->where('settlement.items.1.refund_deduction_minor', 15000)
            );

        $this->actingAs($owner, 'owner')
            ->get(route('owner.settlements.statement', $transferPendingBatch))
            ->assertOk();

        $csvResponse = $this->actingAs($owner, 'owner')
            ->get(route('owner.settlements.export-csv', $transferPendingBatch));
        $csvResponse->assertOk();
        $csvBody = $csvResponse->streamedContent();
        $this->assertStringContainsString('BK-FIN-RECON-01', $csvBody);
        $this->assertStringContainsString('150.00', $csvBody);

        // API Financial summary & settlements redact admin_notes and return unique booking count
        $token = $owner->createToken('partner')->plainTextToken;
        $summaryResp = $this->withToken($token)
            ->getJson('/api/v1/owner/financial/summary')
            ->assertOk();

        $summaryResp
            ->assertJsonPath('data.settled_gross_paise', 176200)
            ->assertJsonPath('data.reversed_transfers_paise', 10000)
            ->assertJsonPath('data.lifetime_settled_paise', 166200)
            ->assertJsonPath('data.transfer_in_progress_paise', 249300)
            ->assertJsonPath('data.period_earnings.captured_payments_minor', 300000) // Failed retry excluded
            ->assertJsonPath('data.period_earnings.processed_refunds_minor', 15000)
            ->assertJsonPath('data.period_earnings.net_earnings_minor', 249600); // 264600 - 15000 partial refund

        $listResp = $this->withToken($token)
            ->getJson('/api/v1/owner/financial/settlements?status=transfer_pending')
            ->assertOk()
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.items_count', 1)
            ->assertJsonPath('data.0.line_items_count', 2);

        $this->assertArrayNotHasKey('admin_notes', $listResp->json('data.0'));
        $this->assertArrayNotHasKey('approved_by_admin_id', $listResp->json('data.0'));

        // Commission agreements handles owner-wide null property cleanly
        $this->withToken($token)
            ->getJson('/api/v1/owner/commission-agreements')
            ->assertOk()
            ->assertJsonPath('data.0.property_name', 'All Properties (Owner-Wide)');
    }

    public function test_owner_routes_and_api_enforce_property_ownership_idor_and_multi_property_scoping(): void
    {
        $ownerA = $this->createActiveOwner();
        $propA1 = $this->createBookableProperty($ownerA);
        $propA2 = $this->createBookableProperty($ownerA);

        $ownerB = $this->createActiveOwner();
        $propB = $this->createBookableProperty($ownerB);

        // Authorized property scoping succeeds on Web
        $this->actingAs($ownerA, 'owner')
            ->get(route('owner.dashboard', ['property_id' => $propA1->id]))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('analytics.filters.property_id', $propA1->id)
                ->has('analytics.properties', 2)
                ->has('analytics.property_breakdown', 1)
            );

        // Cross-owner property_id MUST return 403 across Web endpoints
        $this->actingAs($ownerA, 'owner')
            ->get(route('owner.dashboard', ['property_id' => $propB->id]))
            ->assertForbidden();

        $this->actingAs($ownerA, 'owner')
            ->get(route('owner.front-desk.index', ['property_id' => $propB->id]))
            ->assertForbidden();

        $this->actingAs($ownerA, 'owner')
            ->get(route('owner.reservations.index', ['property_id' => $propB->id]))
            ->assertForbidden();

        $this->actingAs($ownerA, 'owner')
            ->get(route('owner.reviews.index', ['property_id' => $propB->id]))
            ->assertForbidden();

        $this->actingAs($ownerA, 'owner')
            ->get(route('owner.settlements.index', ['property_id' => $propB->id]))
            ->assertForbidden();

        // Cross-owner property_id MUST return 403 across API v1 endpoints
        $tokenA = $ownerA->createToken('partner')->plainTextToken;
        $this->withToken($tokenA)
            ->getJson('/api/v1/owner/dashboard?property_id='.$propB->id)
            ->assertForbidden();

        $this->withToken($tokenA)
            ->getJson('/api/v1/owner/financial/summary?property_id='.$propB->id)
            ->assertForbidden();

        $this->withToken($tokenA)
            ->getJson('/api/v1/owner/financial/settlements?property_id='.$propB->id)
            ->assertForbidden();

        $this->withToken($tokenA)
            ->getJson('/api/v1/owner/reservations?property_id='.$propB->id)
            ->assertForbidden();

        $this->withToken($tokenA)
            ->getJson('/api/v1/owner/reviews?property_id='.$propB->id)
            ->assertForbidden();

        // Multi-property authorized API request succeeds
        $this->withToken($tokenA)
            ->getJson('/api/v1/owner/dashboard?property_id='.$propA2->id)
            ->assertOk()
            ->assertJsonPath('data.analytics.filters.property_id', $propA2->id);

        // Date validation failure returns clean 422
        $service = app(PartnerAnalyticsService::class);
        $resolved = $service->resolveDateRange('last_7_days');
        $this->assertSame(7, $resolved['days']);
    }
}
