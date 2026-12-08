<?php

declare(strict_types=1);

namespace Tests\Feature\Financial;

use App\Actions\Reservations\CreateReservation;
use App\Enums\AdminRole;
use App\Enums\CommissionAgreementStatus;
use App\Enums\CommissionBaseType;
use App\Enums\CommissionGstType;
use App\Enums\LedgerEntryCategory;
use App\Enums\OwnerStatus;
use App\Enums\PointsTransactionType;
use App\Enums\PropertyOperationalStatus;
use App\Enums\PropertyRoomStatus;
use App\Models\Admin;
use App\Models\City;
use App\Models\Owner;
use App\Models\OwnerFinancialProfile;
use App\Models\PartnerCommissionAgreement;
use App\Models\PlatformSetting;
use App\Models\Property;
use App\Models\PropertyCategory;
use App\Models\PropertyRoom;
use App\Models\PropertyRoomType;
use App\Models\PropertyVerificationApplication;
use App\Models\User;
use App\Services\Financial\CommissionCalculationService;
use App\Services\Financial\FinancialLedgerService;
use App\Services\Financial\TaxCalculationService;
use App\Services\Promotions\CentralPromotionEngine;
use App\Services\ReservationPricingService;
use App\Services\Rewards\LoyaltyPointsService;
use App\Services\Rewards\ReferralService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use Tests\TestCase;

class FinancialInvariantsAuditTest extends TestCase
{
    use RefreshDatabase;

    public function test_independent_expected_value_pricing_commission_gst_and_tds_arithmetic(): void
    {
        $owner = Owner::factory()->create(['status' => OwnerStatus::Active, 'email_verified_at' => now()]);
        [$property, $roomType] = $this->createBookableStay($owner, dailyRateMinor: 123456); // ₹1,234.56/day

        // 1. Reservation pricing: 3 days * 2 rooms * 123456 paise = 740736 paise (exact integer arithmetic)
        $quote = app(ReservationPricingService::class)->quote(
            roomType: $roomType,
            checkInDate: CarbonImmutable::today('Asia/Kolkata')->addDays(5)->toDateString(),
            durationType: 'daily',
            durationQuantity: 3,
            quantity: 2,
        );
        $this->assertSame(740736, $quote['total_amount_minor']);
        $this->assertSame(123456, $quote['unit_rate_minor']);
        $this->assertSame(3, $quote['total_stay_days']);

        // 2. Commission (12.50% = 1250 bps) + 18% GST Exclusive:
        //    commission = round(740736 * 1250 / 10000) = round(92592.0) = 92592
        //    gst = round(92592 * 1800 / 10000) = round(16666.56) = 16667
        //    net_partner_payable = 740736 - 92592 - 16667 = 631477
        $admin = $this->createAdmin();

        $agreement = new PartnerCommissionAgreement;
        $agreement->forceFill([
            'owner_id' => $owner->id,
            'created_by_admin_id' => $admin->id,
            'agreement_reference' => 'AGR-INV-01',
            'commission_rate_bps' => 1250,
            'commission_base_type' => CommissionBaseType::GrossBooking,
            'commission_gst_type' => CommissionGstType::Exclusive,
            'status' => CommissionAgreementStatus::Active,
            'effective_from' => CarbonImmutable::today()->subDay(),
            'terms_version' => '2026.1',
        ])->save();

        $calc = app(CommissionCalculationService::class)->calculate(740736, $agreement, 1800);
        $this->assertSame(92592, $calc['commission_amount_minor']);
        $this->assertSame(16667, $calc['commission_tax_amount_minor']);
        $this->assertSame(631477, $calc['net_partner_payable_minor']);
        $this->assertSame(
            $calc['commissionable_base_minor'],
            $calc['commission_amount_minor'] + $calc['commission_tax_amount_minor'] + $calc['net_partner_payable_minor']
        );

        // 3. TDS under Income-tax Act 2025 Sec 393(1) (10 bps = 0.10%) for non-individual entity:
        //    round(740736 * 10 / 10000) = round(740.736) = 741 paise
        $profile = new OwnerFinancialProfile;
        $profile->forceFill([
            'owner_id' => $owner->id,
            'legal_business_name' => 'Audit Hospitality LLP',
            'business_constitution' => 'llp',
            'pan_number' => 'AAAAA1234A',
            'pan_verified_at' => now(),
            'supplier_legal_classification' => 'registered',
            'gst_registered' => true,
            'gstin' => '36AAAAA1234A1Z5',
        ])->save();

        $tax = app(TaxCalculationService::class)->evaluateTaxes($owner, $profile, 740736, CarbonImmutable::today('Asia/Kolkata'));
        $this->assertSame(10, $tax['tds_rate_bps']);
        $this->assertSame(741, $tax['tds_amount_minor']);
        $this->assertFalse($tax['is_tax_review_required']);
    }

    public function test_reservation_pricing_snapshot_is_immutable_after_room_rate_and_commission_changes(): void
    {
        $owner = Owner::factory()->create(['status' => OwnerStatus::Active, 'email_verified_at' => now()]);
        [$property, $roomType] = $this->createBookableStay($owner, dailyRateMinor: 200000);
        $customer = User::factory()->create(['email_verified_at' => now()]);

        $admin = $this->createAdmin();

        $agreement = new PartnerCommissionAgreement;
        $agreement->forceFill([
            'owner_id' => $owner->id,
            'created_by_admin_id' => $admin->id,
            'agreement_reference' => 'AGR-SNAP-01',
            'commission_rate_bps' => 1000,
            'commission_base_type' => CommissionBaseType::GrossBooking,
            'commission_gst_type' => CommissionGstType::Exclusive,
            'status' => CommissionAgreementStatus::Active,
            'effective_from' => CarbonImmutable::today()->subDay(),
            'terms_version' => '2026.1',
        ])->save();

        $reservation = app(CreateReservation::class)->execute($customer, [
            'property_id' => $property->id,
            'property_room_type_id' => $roomType->id,
            'check_in_date' => CarbonImmutable::today('Asia/Kolkata')->addDays(3)->toDateString(),
            'duration_type' => 'daily',
            'duration_quantity' => 2,
            'quantity' => 1,
            'submission_token' => (string) Str::uuid(),
            'contact_name' => $customer->name,
            'contact_email' => $customer->email,
            'contact_phone' => '9876543210',
            'guest_gender' => 'male',
            'guest_composition' => 'individuals',
        ]);

        // Mutate room rate and commission agreement AFTER booking creation
        $roomType->forceFill(['daily_rate_minor' => 500000])->save();
        $agreement->forceFill(['commission_rate_bps' => 2500])->save();

        $fresh = $reservation->fresh();
        $this->assertSame(400000, $fresh->total_amount_minor);
        $this->assertSame(200000, $fresh->unit_rate_minor);
        $this->assertSame(1000, $fresh->commission_rate_bps);
        $this->assertSame(40000, $fresh->commission_amount_minor);
        $this->assertSame(7200, $fresh->commission_tax_amount_minor);
        $this->assertSame(352800, $fresh->net_partner_payable_minor);
    }

    public function test_unbalanced_financial_ledger_journal_is_rejected(): void
    {
        $owner = Owner::factory()->create(['status' => OwnerStatus::Active, 'email_verified_at' => now()]);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Unbalanced financial journal');

        app(FinancialLedgerService::class)->postJournal(
            entity: $owner,
            owner: $owner,
            entries: [
                ['category' => LedgerEntryCategory::PaymentCaptured, 'debit_minor' => 100000, 'credit_minor' => 0],
                ['category' => LedgerEntryCategory::PartnerPayable, 'debit_minor' => 0, 'credit_minor' => 99999],
            ],
            idempotencyKey: 'unbalanced-test-'.Str::random(6),
        );
    }

    public function test_instant_booking_rewards_and_referral_feature_flags_are_enforced_server_side(): void
    {
        $owner = Owner::factory()->create(['status' => OwnerStatus::Active, 'email_verified_at' => now()]);
        [$property, $roomType] = $this->createBookableStay($owner, dailyRateMinor: 200000);
        $customer = User::factory()->create(['email_verified_at' => now()]);
        $referrer = User::factory()->create(['email_verified_at' => now()]);

        // 1. Rewards program disabled blocks redemption & potential earning
        $pointsService = app(LoyaltyPointsService::class);
        $pointsService->creditPoints($customer, 500, PointsTransactionType::AdminAdjustment, idempotencyKey: 'audit-seed-pts');
        PlatformSetting::set('features.rewards_program_enabled', false, 'features', isPublic: true, dataType: 'boolean');

        $promo = app(CentralPromotionEngine::class)->calculate(
            user: $customer,
            property: $property,
            subtotalMinor: 200000,
            pointsToRedeem: 200,
        );
        $this->assertSame(0, $promo['points_max_redeemable']);
        $this->assertSame(0, $promo['points_redeemed']);
        $this->assertSame(0, $promo['points_discount_minor']);
        $this->assertSame(0, $promo['points_potential_earned']);
        $this->assertSame(200000, $promo['total_payable_minor']);

        // 2. Referral program disabled skips referral attribution
        $refProfile = app(ReferralService::class)->getOrCreateProfile($referrer);
        PlatformSetting::set('features.referral_program_enabled', false, 'features', isPublic: true, dataType: 'boolean');
        $this->assertNull(app(ReferralService::class)->attributeReferral($customer, $refProfile->referral_code));

        // 3. Instant booking disabled blocks new reservation creation
        PlatformSetting::set('features.instant_booking_enabled', false, 'features', isPublic: true, dataType: 'boolean');
        $this->expectException(ValidationException::class);

        app(CreateReservation::class)->execute($customer, [
            'property_id' => $property->id,
            'property_room_type_id' => $roomType->id,
            'check_in_date' => CarbonImmutable::today('Asia/Kolkata')->addDays(3)->toDateString(),
            'duration_type' => 'daily',
            'duration_quantity' => 1,
            'quantity' => 1,
            'submission_token' => (string) Str::uuid(),
            'contact_name' => $customer->name,
            'contact_email' => $customer->email,
            'contact_phone' => '9876543210',
            'guest_gender' => 'male',
            'guest_composition' => 'individuals',
        ]);
    }

    /**
     * @return array{Property, PropertyRoomType}
     */
    private function createBookableStay(Owner $owner, int $dailyRateMinor): array
    {
        $city = City::query()->firstOrCreate(
            ['slug' => 'hyderabad-fin'],
            ['name' => 'Hyderabad', 'state' => 'Telangana', 'is_active' => true, 'sort_order' => 1]
        );
        $category = PropertyCategory::query()->firstOrCreate(
            ['slug' => 'hostels-pg'],
            ['name' => 'Hostels / PG', 'is_active' => true, 'sort_order' => 1]
        );

        $property = Property::query()->create([
            'owner_id' => $owner->id,
            'city_id' => $city->id,
            'property_category_id' => $category->id,
            'property_reference' => 'MLN-FIN-'.strtoupper(Str::random(6)),
            'name' => 'Financial Invariant Stay',
            'slug' => 'financial-invariant-stay-'.strtolower(Str::random(6)),
            'description' => 'Property for financial invariant verification.',
            'contact_person_name' => $owner->name,
            'contact_phone' => '9876543210',
            'address_line_1' => '100 Audit Lane',
            'locality' => 'Gachibowli',
            'postal_code' => '500032',
            'state' => 'Telangana',
            'country_code' => 'IN',
            'status' => PropertyOperationalStatus::Active,
            'is_verified' => true,
            'booking_eligible' => true,
            'food_provided' => true,
            'breakfast_included' => true,
        ]);

        $appRecord = new PropertyVerificationApplication;
        $appRecord->forceFill([
            'property_id' => $property->id,
            'application_number' => 'PVA-FIN-'.strtoupper(Str::random(6)),
            'status' => 'approved',
            'declaration_version' => '2026.1',
            'declaration_accepted_at' => now(),
            'submitted_at' => now(),
            'reviewed_at' => now(),
        ])->save();

        $property->forceFill([
            'latest_approved_application_id' => $appRecord->id,
            'approved_at' => now(),
        ])->save();

        $roomType = PropertyRoomType::query()->create([
            'property_id' => $property->id,
            'name' => 'Single Suite',
            'slug' => 'single-suite-'.strtolower(Str::random(4)),
            'accommodation_mode' => 'private',
            'gender_policy' => 'all_genders',
            'guest_composition_policy' => 'individuals',
            'max_guests_per_room' => 1,
            'daily_rate_minor' => $dailyRateMinor,
            'is_active' => true,
            'is_approved_version' => true,
        ]);

        for ($i = 1; $i <= 3; $i++) {
            PropertyRoom::query()->create([
                'property_id' => $property->id,
                'property_room_type_id' => $roomType->id,
                'room_number' => '10'.$i,
                'operational_status' => PropertyRoomStatus::Active,
                'is_approved_version' => true,
            ]);
        }

        return [$property, $roomType];
    }

    private function createAdmin(): Admin
    {
        $admin = new Admin;
        $admin->forceFill([
            'name' => 'Financial Audit Admin',
            'email' => 'fin_admin_'.strtolower(Str::random(6)).'@malon.test',
            'password' => bcrypt('StrongPass123!'),
            'role' => AdminRole::SuperAdmin,
            'is_active' => true,
            'two_factor_secret' => 'test-secret',
            'two_factor_confirmed_at' => now(),
        ])->save();

        return $admin;
    }
}
