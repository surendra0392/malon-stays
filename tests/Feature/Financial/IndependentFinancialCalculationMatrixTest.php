<?php

declare(strict_types=1);

namespace Tests\Feature\Financial;

use App\Actions\Financial\ApprovePartnerSettlement;
use App\Actions\Financial\CreatePartnerSettlement;
use App\Actions\Financial\ReleasePartnerSettlement;
use App\Actions\Payments\InitiateAdminRefund;
use App\Actions\Payments\ProcessCashfreeWebhookEvent;
use App\Actions\Payments\RecordCapturedPayment;
use App\Actions\Reservations\CreateReservation;
use App\Contracts\PaymentGateway;
use App\Enums\AdminRole;
use App\Enums\CampaignStatus;
use App\Enums\CampaignType;
use App\Enums\CommissionAgreementStatus;
use App\Enums\CommissionBaseType;
use App\Enums\CommissionGstType;
use App\Enums\CouponFundingSource;
use App\Enums\CouponOfferType;
use App\Enums\FinancialOnboardingStatus;
use App\Enums\LinkedAccountStatus;
use App\Enums\PaymentStatus;
use App\Enums\PropertyRoomTypeMode;
use App\Enums\RefundStatus;
use App\Enums\ReservationStatus;
use App\Enums\SettlementStatus;
use App\Models\Admin;
use App\Models\CouponCode;
use App\Models\OwnerFinancialProfile;
use App\Models\PartnerCommissionAgreement;
use App\Models\PromotionalCampaign;
use App\Models\Reservation;
use App\Models\ReservationPayment;
use App\Models\ReservationRoomAllocation;
use App\Models\TaxConfiguration;
use App\Services\Financial\CommissionCalculationService;
use App\Services\Financial\SettlementCalculationService;
use App\Services\Financial\TaxCalculationService;
use App\Services\Payments\CashfreeEasySplitService;
use App\Services\Promotions\CentralPromotionEngine;
use App\Services\ReservationPricingService;
use App\Services\Reservations\StayExtensionQuoteService;
use App\Services\Rewards\LoyaltyPointsService;
use App\Services\StayTimingPolicy;
use App\Support\MoneyConverter;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use Tests\Support\ReservationTestHelpers;
use Tests\TestCase;

class IndependentFinancialCalculationMatrixTest extends TestCase
{
    use ReservationTestHelpers;

    private string $clientSecret = 'cf_test_matrix_secret_001';

    protected function setUp(): void
    {
        parent::setUp();

        $this->assertSame('sqlite', DB::getDriverName());
        $this->assertSame(':memory:', DB::getDatabaseName());
        $this->artisan('migrate', ['--force' => true])->assertSuccessful();

        config([
            'malon.payments.gateway' => 'cashfree',
            'malon.payments.live_enabled' => false,
            'malon.settlements.enabled' => true,
            'malon.settlements.hold_interval_hours' => 0,
            'malon.settlements.commission_gst_rate_bps' => 1800,
            'malon.settlements.default_tds_rate_bps' => 10,
            'malon.settlements.tds_individual_huf_threshold_minor' => 50000000,
            'cashfree.enabled' => true,
            'cashfree.mode' => 'sandbox',
            'cashfree.live_enabled' => false,
            'cashfree.client_id' => 'cf_test_matrix',
            'cashfree.client_secret' => $this->clientSecret,
            'cashfree.api_version' => '2026-01-01',
            'cashfree.easy_split.enabled' => true,
            'cashfree.easy_split.deferred_hold_enabled' => true,
        ]);

        $this->app->forgetInstance(CashfreeEasySplitService::class);
    }

    public function test_independent_stay_pricing_and_paise_rupees_zero_drift_matrix(): void
    {
        $owner = $this->createActiveOwner();
        $property = $this->createBookableProperty($owner);
        $sharedType = $this->createBookableRoomType(
            $property,
            name: 'Shared Pod',
            mode: PropertyRoomTypeMode::Shared,
            maxGuests: 6,
            dailyRate: 12345, // INR 123.45
            weeklyRate: 78915, // INR 789.15
            monthlyRate: 315075, // INR 3150.75
        );
        $privateType = $this->createBookableRoomType(
            $property,
            name: 'Private Suite',
            mode: PropertyRoomTypeMode::Private,
            maxGuests: 1,
            dailyRate: 24599,
            weeklyRate: 150025,
            monthlyRate: 599995,
        );

        $pricing = app(ReservationPricingService::class);
        $checkIn = CarbonImmutable::now('Asia/Kolkata')->addDays(7)->toDateString();

        $cases = [
            [$sharedType, 'daily', 3, 2, 12345 * 2 * 3, 3],
            [$sharedType, 'weekly', 2, 3, 78915 * 3 * 2, 14],
            [$privateType, 'monthly', 1, 1, 599995 * 1 * 1, 30],
        ];

        foreach ($cases as [$roomType, $durationType, $durationQty, $qty, $expectedMinor, $expectedDays]) {
            $quote = $pricing->quote($roomType, $checkIn, $durationType, $durationQty, $qty);
            $this->assertSame($expectedMinor, $quote['total_amount_minor']);
            $this->assertSame($expectedDays, $quote['total_stay_days']);
            $this->assertSame($expectedMinor, MoneyConverter::rupeesToPaise(MoneyConverter::paiseToRupeesString($expectedMinor)));
            $this->assertSame($expectedMinor, MoneyConverter::rupeesToPaise(MoneyConverter::paiseToRupeesFloat($expectedMinor)));
        }

        foreach ([0, 1, 99, 100, 12345, 9999999, 10000055] as $paise) {
            $this->assertSame($paise, MoneyConverter::rupeesToPaise(MoneyConverter::paiseToRupeesString($paise)));
            $this->assertSame($paise, MoneyConverter::rupeesToPaise(MoneyConverter::paiseToRupeesFloat($paise)));
        }
    }

    public function test_independent_coupon_funding_splits_and_loyalty_cap_matrix(): void
    {
        $admin = Admin::factory()->create(['role' => AdminRole::SuperAdmin, 'is_active' => true]);
        $owner = $this->createActiveOwner();
        $property = $this->createBookableProperty($owner);
        $roomType = $this->createBookableRoomType($property, dailyRate: 100000); // INR 1,000
        $this->createActiveRoom($property, $roomType);
        $user = $this->createCustomerUser();

        $wallet = app(LoyaltyPointsService::class)->getOrCreateWallet($user);
        $wallet->forceFill(['available_points' => 600])->save();

        $campaign = PromotionalCampaign::create([
            'campaign_reference' => 'CMP-MAT-01',
            'name' => 'Matrix Promo',
            'slug' => 'matrix-promo',
            'type' => CampaignType::Standard,
            'status' => CampaignStatus::Active,
            'starts_at' => now()->subDay(),
            'ends_at' => now()->addDays(10),
            'created_by_admin_id' => $admin->id,
        ]);

        // Co-funded percentage coupon: 20% off, 25% borne by property
        CouponCode::create([
            'campaign_id' => $campaign->id,
            'code' => 'MATCOFUND20',
            'offer_type' => CouponOfferType::Percentage,
            'discount_amount_minor' => 0,
            'discount_percentage' => 20.0,
            'max_discount_amount_minor' => 50000,
            'bonus_points' => 0,
            'funding_source' => CouponFundingSource::Split,
            'property_funding_percentage' => 25.0,
            'min_booking_amount_minor' => 50000,
            'is_active' => true,
            'starts_at' => now()->subDay(),
            'expires_at' => now()->addDays(5),
            'total_usage_limit' => 50,
            'per_user_limit' => 5,
            'min_stay_days' => 1,
        ]);

        // Platform-funded fixed discount bringing subtotal to ₹0.50 (50 paise) -> must fail Cashfree min ₹1 guard
        CouponCode::create([
            'campaign_id' => $campaign->id,
            'code' => 'MATSUBONE',
            'offer_type' => CouponOfferType::FixedAmount,
            'discount_amount_minor' => 99950,
            'discount_percentage' => 0,
            'bonus_points' => 0,
            'funding_source' => CouponFundingSource::Platform,
            'property_funding_percentage' => 0.0,
            'min_booking_amount_minor' => 10000,
            'is_active' => true,
            'starts_at' => now()->subDay(),
            'expires_at' => now()->addDays(5),
            'total_usage_limit' => 50,
            'per_user_limit' => 5,
            'min_stay_days' => 1,
        ]);

        $promoEngine = app(CentralPromotionEngine::class);
        $calc = $promoEngine->calculate(
            user: $user,
            property: $property,
            subtotalMinor: 100000,
            taxMinor: 0,
            couponCode: 'MATCOFUND20',
            pointsToRedeem: 600, // Above 50% cap
            stayDays: 1,
        );

        // Reference math: 20% of 100000 = 20000; 25% property share = 5000; platform = 15000.
        // Remaining subtotal after coupon = 80000; max loyalty 50% = 40000 (400 pts); final = 40000.
        $this->assertSame(20000, $calc['coupon_discount_minor']);
        $this->assertSame(5000, $calc['coupon_property_share_minor']);
        $this->assertSame(15000, $calc['coupon_platform_share_minor']);
        $this->assertSame(400, $calc['points_redeemed']);
        $this->assertSame(40000, $calc['points_discount_minor']);
        $this->assertSame(40000, $calc['total_payable_minor']);

        // Reject sub-rupee non-zero payable (₹0.50 = 50 paise) in CreateReservation
        $subRupeeBlocked = false;
        try {
            app(CreateReservation::class)->execute($user, $this->validReservationPayload($property, $roomType, overrides: [
                'coupon_code' => 'MATSUBONE',
            ]));
        } catch (ValidationException $e) {
            $subRupeeBlocked = array_key_exists('coupon_code', $e->errors());
        }
        $this->assertTrue($subRupeeBlocked);
    }

    public function test_independent_commission_gst_tds_threshold_tcs_and_double_entry_settlement_matrix(): void
    {
        $admin = Admin::factory()->create([
            'role' => AdminRole::Finance,
            'is_active' => true,
            'two_factor_confirmed_at' => now(),
            'two_factor_secret' => 'test-secret',
        ]);
        $owner = $this->createActiveOwner();
        $profile = OwnerFinancialProfile::create([
            'owner_id' => $owner->id,
            'legal_business_name' => 'Kochi Harbour Retreats',
            'business_constitution' => 'individual',
            'pan_number' => 'KOCHI1234F',
            'pan_verified_at' => now(),
            'gst_registered' => false,
            'supplier_legal_classification' => 'unregistered',
            'cashfree_vendor_id' => 'mln_vnd_kochi_01',
            'cashfree_vendor_status' => 'ACTIVE',
            'linked_account_status' => LinkedAccountStatus::Active,
            'bank_beneficiary_name' => 'Kochi Harbour',
            'bank_account_number_masked' => '•••• •••• 5555',
            'bank_ifsc' => 'HDFC0001234',
            'bank_name' => 'HDFC Bank',
            'onboarding_status' => FinancialOnboardingStatus::Active,
            'verified_at' => now(),
        ]);

        // Commission agreement: 12.50% (1250 bps), Exclusive GST (18%)
        $exclAgreement = PartnerCommissionAgreement::create([
            'agreement_reference' => 'AGR-MAT-EXCL-01',
            'owner_id' => $owner->id,
            'commission_rate_bps' => 1250,
            'commission_base_type' => CommissionBaseType::GrossBooking,
            'commission_gst_type' => CommissionGstType::Exclusive,
            'terms_version' => 'v1',
            'status' => CommissionAgreementStatus::Active,
            'effective_from' => now()->subMonth()->toDateString(),
            'terms_hash' => str_repeat('a', 64),
            'created_by_admin_id' => $admin->id,
            'approved_by_admin_id' => $admin->id,
            'accepted_by_owner_id' => $owner->id,
            'accepted_at' => now()->subMonth(),
        ]);

        $inclAgreement = PartnerCommissionAgreement::create([
            'agreement_reference' => 'AGR-MAT-INCL-01',
            'owner_id' => $owner->id,
            'commission_rate_bps' => 1250,
            'commission_base_type' => CommissionBaseType::GrossBooking,
            'commission_gst_type' => CommissionGstType::Inclusive,
            'terms_version' => 'v1',
            'status' => CommissionAgreementStatus::Draft,
            'effective_from' => now()->subMonth()->toDateString(),
            'terms_hash' => str_repeat('b', 64),
            'created_by_admin_id' => $admin->id,
        ]);

        $commissionSvc = app(CommissionCalculationService::class);
        $taxSvc = app(TaxCalculationService::class);

        // Odd gross amount INR 1,234.55 (123455 paise)
        $gross = 123455;
        $expectedComm = (int) round(($gross * 1250) / 10000); // 15432
        $expectedGst = (int) round(($expectedComm * 1800) / 10000); // 2778
        $exclCalc = $commissionSvc->calculate($gross, $exclAgreement, 1800);
        $this->assertSame($expectedComm, $exclCalc['commission_amount_minor']);
        $this->assertSame($expectedGst, $exclCalc['commission_tax_amount_minor']);
        $this->assertSame($gross - $expectedComm - $expectedGst, $exclCalc['net_partner_payable_minor']);

        $inclCalc = $commissionSvc->calculate($gross, $inclAgreement, 1800);
        $this->assertSame($expectedComm, $inclCalc['commission_amount_minor']);
        $this->assertSame(0, $inclCalc['commission_tax_amount_minor']);
        $this->assertSame($gross - $expectedComm, $inclCalc['net_partner_payable_minor']);

        // TDS u/s 393(1) threshold for PAN-verified Individual vs GST TCS Sec 52 for GST-registered partner
        $date = CarbonImmutable::now('Asia/Kolkata');
        $belowThresholdTax = $taxSvc->evaluateTaxes($owner, $profile, 40000000, $date); // INR 4L < 5L
        $this->assertSame(0, $belowThresholdTax['tds_amount_minor']);
        $this->assertTrue($belowThresholdTax['is_section_9_5_applicable']);
        $this->assertSame(0, $belowThresholdTax['tcs_amount_minor']);

        $aboveThresholdTax = $taxSvc->evaluateTaxes($owner, $profile, 60000000, $date); // INR 6L > 5L
        $this->assertSame(10, $aboveThresholdTax['tds_rate_bps']);
        $this->assertSame(60000, $aboveThresholdTax['tds_amount_minor']); // 0.1% of 60M = 60k paise

        TaxConfiguration::create([
            'code' => 'GST_TCS_SEC_52',
            'name' => 'GST TCS u/s 52',
            'legal_reference' => 'Sec 52 CGST Act',
            'supplier_type' => 'regular_gst',
            'rate_bps' => 50,
            'calculation_base' => 'net_taxable_supplies',
            'threshold_minor' => 0,
            'is_exempt' => false,
            'effective_from' => now()->subMonth()->toDateString(),
            'is_approved' => true,
            'approved_by_admin_id' => $admin->id,
        ]);
        $gstRegisteredCompany = new OwnerFinancialProfile([
            'business_constitution' => 'private_limited',
            'pan_number' => 'COMPX1234F',
            'pan_verified_at' => now(),
            'gst_registered' => true,
            'gstin' => '32AACCC1234F1Z5',
            'supplier_legal_classification' => 'regular_gst',
        ]);
        $companyTax = $taxSvc->evaluateTaxes($owner, $gstRegisteredCompany, 123455, $date);
        $this->assertFalse($companyTax['is_section_9_5_applicable']);
        $this->assertSame((int) round((123455 * 10) / 10000), $companyTax['tds_amount_minor']);
        $this->assertSame((int) round((123455 * 50) / 10000), $companyTax['tcs_amount_minor']);

        // End-to-end settlement + Cashfree Easy Split + reversal conservation and balanced ledger check
        $property = $this->createBookableProperty($owner);
        $roomType = $this->createBookableRoomType($property, dailyRate: 123455);
        $this->createActiveRoom($property, $roomType);
        $guest = $this->createCustomerUser();

        $resPayload = $this->validReservationPayload($property, $roomType);
        $this->submitReservation($guest, $resPayload)->assertRedirect();
        $reservation = Reservation::query()->where('submission_token', $resPayload['submission_token'])->firstOrFail();
        $reservation->forceFill([
            'status' => ReservationStatus::AwaitingPayment,
            'check_in_date' => $date->subDays(3)->toDateString(),
            'checkout_date' => $date->subDay()->toDateString(),
        ])->save();

        $orderId = 'mln_ord_matrix_full_01';
        $paymentId = 'cf_pay_matrix_full_01';
        $payment = ReservationPayment::query()->create([
            'reservation_id' => $reservation->id,
            'user_id' => $guest->id,
            'gateway' => 'cashfree',
            'gateway_mode' => 'sandbox',
            'gateway_order_id' => $orderId,
            'gateway_payment_id' => $paymentId,
            'idempotency_key' => 'idemp_matrix_full_01',
            'amount_minor' => 123455,
            'currency' => 'INR',
            'status' => PaymentStatus::Created,
        ]);

        app(RecordCapturedPayment::class)->execute($payment, [
            'id' => $paymentId,
            'order_id' => $orderId,
            'amount' => 123455,
            'currency' => 'INR',
            'status' => 'captured',
            'method' => 'upi',
        ], $paymentId);

        $reservation->refresh();
        $summary = app(SettlementCalculationService::class)->calculateSettlementSummary($owner, collect([$reservation]), $date);
        $expectedNet = $gross - $expectedComm - $expectedGst; // Individual < 5L => 0 TDS
        $this->assertSame($gross, $summary['gross_booking_value_minor']);
        $this->assertSame($expectedComm, $summary['commission_amount_minor']);
        $this->assertSame($expectedGst, $summary['commission_tax_amount_minor']);
        $this->assertSame(0, $summary['statutory_deductions_minor']);
        $this->assertSame($expectedNet, $summary['net_settlement_amount_minor']);

        $settlement = app(CreatePartnerSettlement::class)->execute($owner, $admin, [$reservation->id]);
        app(ApprovePartnerSettlement::class)->execute($settlement, $admin);

        Http::preventStrayRequests();
        Http::fake([
            "https://sandbox.cashfree.com/pg/easy-split/orders/{$orderId}/split" => function (Request $request) use ($orderId, $expectedNet) {
                $splitItem = $request['split'][0];
                $this->assertSame(MoneyConverter::paiseToRupeesFloat($expectedNet), (float) $splitItem['amount']);

                return Http::response([
                    'cf_split_id' => 'cf_split_matrix_01',
                    'order_id' => $orderId,
                    'status' => 'SUCCESS',
                    'vendors' => [[
                        'vendor_id' => $splitItem['vendor_id'],
                        'cf_split_id' => 'cf_split_matrix_01',
                        'amount' => $splitItem['amount'],
                        'status' => 'SUCCESS',
                    ]],
                ]);
            },
        ]);

        $settled = app(ReleasePartnerSettlement::class)->execute($settlement->fresh(), $admin);
        $this->assertSame(SettlementStatus::Settled, $settled->status);

        // Reverse split via webhook and confirm global & per-transaction debit == credit balance
        $revTs = (string) now()->getTimestampMs();
        $revBody = json_encode([
            'type' => 'SETTLEMENT_REVERSED',
            'event_time' => now()->toIso8601String(),
            'data' => [
                'reversal' => [
                    'reversal_id' => 'cf_rvsl_matrix_01',
                    'cf_split_id' => 'cf_split_matrix_01',
                    'order_id' => $orderId,
                    'currency' => 'INR',
                ],
            ],
        ], JSON_THROW_ON_ERROR);
        $revSig = base64_encode(hash_hmac('sha256', $revTs.$revBody, $this->clientSecret, true));
        app(ProcessCashfreeWebhookEvent::class)->execute($revBody, $revSig, $revTs, 'evt_matrix_rev_01');

        $totalDebits = (int) DB::table('financial_ledger_entries')->sum('debit_minor');
        $totalCredits = (int) DB::table('financial_ledger_entries')->sum('credit_minor');
        $this->assertGreaterThan(0, $totalDebits);
        $this->assertSame($totalDebits, $totalCredits);

        $unbalancedRefs = DB::table('financial_ledger_entries')
            ->selectRaw('journal_reference, SUM(debit_minor) as debits, SUM(credit_minor) as credits')
            ->groupBy('journal_reference')
            ->get()
            ->filter(static fn (object $row): bool => (int) $row->debits !== (int) $row->credits);
        $this->assertCount(0, $unbalancedRefs);
    }

    public function test_fin01_extended_dates_meals_extensions_relocations_partial_refunds_promotions_and_boundary_precision(): void
    {
        $timing = app(StayTimingPolicy::class);
        $pricing = app(ReservationPricingService::class);

        // 1. Month-end, non-leap Feb 28, and leap-year Feb 29 date boundary precision (30-day fixed monthly policy)
        $this->assertSame('2026-03-02', $timing->calculateCheckoutDate('2026-01-31', 'monthly', 1)->toDateString());
        $this->assertSame('2026-02-07', $timing->calculateCheckoutDate('2026-01-31', 'weekly', 1)->toDateString());
        $this->assertSame('2026-03-30', $timing->calculateCheckoutDate('2026-02-28', 'monthly', 1)->toDateString());
        $this->assertSame('2028-03-30', $timing->calculateCheckoutDate('2028-02-29', 'monthly', 1)->toDateString());

        // 2. Meal inclusion parity (breakfast-only property preserves exact room pricing & food flags on extensions)
        $owner = $this->createActiveOwner();
        $mealProperty = $this->createBookableProperty($owner);
        $mealProperty->forceFill([
            'food_provided' => true,
            'breakfast_included' => true,
            'lunch_included' => false,
            'dinner_included' => false,
        ])->save();
        $roomType = $this->createBookableRoomType($mealProperty, dailyRate: 150000, weeklyRate: 900000, monthlyRate: 3500000);
        $room = $this->createActiveRoom($mealProperty, $roomType);
        $guest = $this->createCustomerUser();

        $mealQuote = $pricing->quote($roomType, CarbonImmutable::now('Asia/Kolkata')->addDays(10)->toDateString(), 'daily', 3, 2);
        $this->assertSame(900000, $mealQuote['total_amount_minor']); // Pure 3d * 2qty * 1500.00 INR without hidden food fees

        $resPayload = $this->validReservationPayload($mealProperty, $roomType);
        $this->submitReservation($guest, $resPayload)->assertRedirect();
        $reservation = Reservation::query()->where('submission_token', $resPayload['submission_token'])->firstOrFail();
        $this->assertTrue((bool) $reservation->snapshot_breakfast_included);
        $this->assertFalse((bool) $reservation->snapshot_lunch_included);
        $this->assertFalse((bool) $reservation->snapshot_dinner_included);

        $reservation->forceFill(['status' => ReservationStatus::AwaitingPayment])->save();
        $payment = ReservationPayment::create([
            'reservation_id' => $reservation->id,
            'user_id' => $guest->id,
            'gateway' => 'cashfree',
            'gateway_mode' => 'sandbox',
            'gateway_order_id' => 'mln_ord_fin01_ext',
            'gateway_payment_id' => 'cf_pay_fin01_ext',
            'idempotency_key' => 'idemp_fin01_ext',
            'amount_minor' => 150000,
            'currency' => 'INR',
            'status' => PaymentStatus::Created,
        ]);
        app(RecordCapturedPayment::class)->execute($payment, [
            'id' => 'cf_pay_fin01_ext',
            'order_id' => 'mln_ord_fin01_ext',
            'amount' => 150000,
            'currency' => 'INR',
            'status' => 'captured',
            'method' => 'upi',
        ]);
        ReservationRoomAllocation::query()->create([
            'reservation_id' => $reservation->id,
            'property_room_id' => $room->id,
            'allocated_quantity' => 1,
        ]);
        $extQuoteSvc = app(StayExtensionQuoteService::class);
        $pkg = $extQuoteSvc->quotePackage($reservation->fresh(), 'weekly', $guest);
        $this->assertSame(900000, $pkg['total_amount_minor']);
        $this->assertTrue((bool) $pkg['food_inclusions']['breakfast_included']);
        $this->assertFalse((bool) $pkg['food_inclusions']['dinner_included']);

        // 3. Multiple partial refunds until exact captured ceiling, then block ₹100 over-refund
        $admin = Admin::factory()->create([
            'role' => AdminRole::SuperAdmin,
            'is_active' => true,
            'two_factor_confirmed_at' => now(),
            'two_factor_secret' => 'fin-sec',
        ]);
        $this->app->forgetInstance(PaymentGateway::class);
        Http::preventStrayRequests();
        Http::fake([
            'https://sandbox.cashfree.com/pg/orders/mln_ord_fin01_ext/refunds' => function ($request) {
                return Http::response([
                    'refund_id' => (string) $request['refund_id'],
                    'cf_refund_id' => 'cf_rfnd_'.substr((string) $request['refund_id'], -8),
                    'order_id' => 'mln_ord_fin01_ext',
                    'cf_payment_id' => 'cf_pay_fin01_ext',
                    'refund_amount' => (float) $request['refund_amount'],
                    'refund_currency' => 'INR',
                    'refund_status' => 'SUCCESS',
                ]);
            },
        ]);

        $refundAction = app(InitiateAdminRefund::class);
        $r1 = $refundAction->execute($payment->fresh(), $admin, 50000, 'Partial meal refund #1', 'fin01-part-1');
        $this->assertSame(RefundStatus::Processed, $r1->status);
        $this->assertSame(PaymentStatus::PartiallyRefunded, $payment->fresh()->status);

        $r2 = $refundAction->execute($payment->fresh(), $admin, 70000, 'Partial room refund #2', 'fin01-part-2');
        $this->assertSame(RefundStatus::Processed, $r2->status);
        $this->assertSame(PaymentStatus::PartiallyRefunded, $payment->fresh()->status);

        $overRefundBlocked = false;
        try {
            $refundAction->execute($payment->fresh(), $admin, 40000, 'Exceeding remaining 300', 'fin01-over');
        } catch (ValidationException $e) {
            $overRefundBlocked = true;
        }
        $this->assertTrue($overRefundBlocked);

        $r3 = $refundAction->execute($payment->fresh(), $admin, 30000, 'Final remaining balance', 'fin01-part-3');
        $this->assertSame(RefundStatus::Processed, $r3->status);
        $this->assertSame(PaymentStatus::Refunded, $payment->fresh()->status);

        // 4. Exact ₹5,00,000 Individual TDS threshold boundary (50,000,000 exact -> 0 vs 50,000,001 -> triggered)
        $profile = OwnerFinancialProfile::create([
            'owner_id' => $owner->id,
            'legal_business_name' => 'Boundary Host',
            'business_constitution' => 'individual',
            'pan_number' => 'BOUND1234F',
            'pan_verified_at' => now(),
            'gst_registered' => false,
            'supplier_legal_classification' => 'unregistered',
            'onboarding_status' => FinancialOnboardingStatus::Active,
            'linked_account_status' => LinkedAccountStatus::Active,
            'verified_at' => now(),
        ]);
        $taxSvc = app(TaxCalculationService::class);
        $exactThreshold = $taxSvc->evaluateTaxes($owner, $profile, 50000000, CarbonImmutable::now('Asia/Kolkata'));
        $aboveThreshold = $taxSvc->evaluateTaxes($owner, $profile, 50000001, CarbonImmutable::now('Asia/Kolkata'));
        $this->assertSame(0, $exactThreshold['tds_amount_minor']);
        $this->assertSame((int) round((50000001 * 10) / 10000), $aboveThreshold['tds_amount_minor']);

        // 5. MoneyConverter boundary precision, JS MAX_SAFE_INTEGER paise exactness & malformed input failures
        $this->assertSame('0.00', MoneyConverter::paiseToRupeesString(0));
        $this->assertSame('0.01', MoneyConverter::paiseToRupeesString(1));
        $this->assertSame('90071992547409.91', MoneyConverter::paiseToRupeesString(9007199254740991));
        $this->assertSame('92233720368547758.07', MoneyConverter::paiseToRupeesString(PHP_INT_MAX));
        $this->assertSame(0, MoneyConverter::rupeesToPaise('0.00'));
        $this->assertSame(99, MoneyConverter::rupeesToPaise('0.99'));
        $this->assertSame(100, MoneyConverter::rupeesToPaise('1.00'));

        foreach (['', 'abc', '12.345', '-10.00', '1,000.00'] as $malformed) {
            $threw = false;
            try {
                MoneyConverter::rupeesToPaise($malformed);
            } catch (InvalidArgumentException) {
                $threw = true;
            }
            $this->assertTrue($threw, "Malformed INR string '{$malformed}' must throw InvalidArgumentException.");
        }

        foreach ([-1, -500] as $neg) {
            $threw = false;
            try {
                MoneyConverter::paiseToRupeesString($neg);
            } catch (InvalidArgumentException) {
                $threw = true;
            }
            $this->assertTrue($threw);
        }

        // Verify double-entry conservation across all journals in FIN-01 run
        $this->assertSame(
            (int) DB::table('financial_ledger_entries')->sum('debit_minor'),
            (int) DB::table('financial_ledger_entries')->sum('credit_minor'),
        );
    }
}
