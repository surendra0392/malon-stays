<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\Enums\AdminRole;
use App\Enums\CaseCategory;
use App\Enums\CaseFaultAttribution;
use App\Enums\CasePriority;
use App\Enums\CaseStatus;
use App\Enums\RelocationStatus;
use App\Enums\RelocationSubsidyStatus;
use App\Enums\ReservationFulfillmentStatus;
use App\Enums\ReservationStatus;
use App\Models\Admin;
use App\Models\CustomerProtectionCase;
use App\Models\PlatformRelocationSubsidy;
use App\Models\Property;
use App\Models\PropertyRoomType;
use App\Models\Reservation;
use App\Models\ReservationRelocation;
use App\Models\User;
use App\Services\Analytics\PartnerReliabilityService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Support\ReservationTestHelpers;
use Tests\TestCase;

class AdminPartnerReliabilityMonitoringTest extends TestCase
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

    public function test_admin_can_assign_and_reset_case_fault_attribution_with_audit_trail(): void
    {
        $admin = Admin::factory()->role(AdminRole::Operations)->withTwoFactor()->create();
        $owner = $this->createActiveOwner();
        $property = $this->createBookableProperty($owner);
        $roomType = $this->createBookableRoomType($property);
        $guest = $this->createCustomerUser();

        $reservation = $this->makeReservation($guest, $property, $roomType, [
            'booking_reference' => 'BK-REL-CASE-01',
            'duration_type' => 'daily',
            'duration_quantity' => 1,
            'total_stay_days' => 1,
            'check_in_date' => now()->subDay()->toDateString(),
            'checkout_date' => now()->addDay()->toDateString(),
            'original_amount_minor' => 120000,
            'total_amount_minor' => 120000,
            'status' => ReservationStatus::Confirmed,
            'confirmed_at' => now()->subDays(2),
        ]);

        $case = CustomerProtectionCase::query()->create([
            'case_reference' => 'CPC-CG07-001',
            'reservation_id' => $reservation->id,
            'user_id' => $guest->id,
            'property_id' => $property->id,
            'owner_id' => $owner->id,
            'category' => CaseCategory::RoomMismatch,
            'priority' => CasePriority::High,
            'status' => CaseStatus::UnderReview,
            'description' => 'Assigned room lacked confirmed air conditioning.',
        ]);

        $this->assertSame(CaseFaultAttribution::Unassessed, $case->fresh()->fault_attribution);

        // Update fault_attribution via status endpoint
        $this->actingAs($admin, 'admin')
            ->patch(route('admin.customer-cases.status', $case), [
                'fault_attribution' => CaseFaultAttribution::PartnerConfirmed->value,
            ])
            ->assertRedirect();

        $case->refresh();
        $this->assertSame(CaseFaultAttribution::PartnerConfirmed, $case->fault_attribution);
        $this->assertSame($admin->id, $case->fault_verified_by_admin_id);
        $this->assertNotNull($case->fault_verified_at);

        // Resolve can also confirm/change attribution cleanly
        $this->actingAs($admin, 'admin')
            ->post(route('admin.customer-cases.resolve', $case), [
                'resolution_type' => 'Room Changed',
                'resolution_summary' => 'Verified mismatch was customer misunderstanding after inspection.',
                'fault_attribution' => CaseFaultAttribution::CustomerCaused->value,
            ])
            ->assertRedirect();

        $case->refresh();
        $this->assertSame(CaseStatus::Resolved, $case->status);
        $this->assertSame(CaseFaultAttribution::CustomerCaused, $case->fault_attribution);

        // Resetting to Unassessed clears audit verification fields
        $this->actingAs($admin, 'admin')
            ->patch(route('admin.customer-cases.status', $case), [
                'fault_attribution' => CaseFaultAttribution::Unassessed->value,
            ])
            ->assertRedirect();

        $case->refresh();
        $this->assertSame(CaseFaultAttribution::Unassessed, $case->fault_attribution);
        $this->assertNull($case->fault_verified_by_admin_id);
        $this->assertNull($case->fault_verified_at);
    }

    public function test_reliability_service_accurately_separates_outcomes_legacy_stays_and_weighted_rollups(): void
    {
        $nowIst = CarbonImmutable::now('Asia/Kolkata');
        $owner = $this->createActiveOwner();
        $propHeavy = $this->createBookableProperty($owner);
        $rtHeavy = $this->createBookableRoomType($propHeavy);

        $propSmall = $this->createBookableProperty($owner);
        $rtSmall = $this->createBookableRoomType($propSmall);

        $propZero = $this->createBookableProperty($owner);

        $guest = $this->createCustomerUser();

        // propHeavy: 2 verified checked-out stays, 1 legacy unrecorded stay, 1 confirmed no-show (excluded), 2 guest cancels (excluded), 1 partner cancel, 1 confirmed fault case, 1 open unassessed case
        for ($i = 1; $i <= 2; $i++) {
            $this->makeReservation($guest, $propHeavy, $rtHeavy, [
                'booking_reference' => "BK-HV-HON-{$i}",
                'duration_type' => 'daily',
                'duration_quantity' => 1,
                'total_stay_days' => 1,
                'check_in_date' => $nowIst->subDays(5)->toDateString(),
                'checkout_date' => $nowIst->subDays(4)->toDateString(),
                'original_amount_minor' => 100000,
                'total_amount_minor' => 100000,
                'status' => ReservationStatus::Confirmed,
                'fulfillment_status' => ReservationFulfillmentStatus::CheckedOut,
                'checked_in_at' => $nowIst->subDays(5)->utc(),
                'checked_out_at' => $nowIst->subDays(4)->utc(),
                'confirmed_at' => $nowIst->subDays(6)->utc(),
            ]);
        }

        // Legacy concluded stay with NULL fulfillment_status -> excluded from reliable denominator
        $this->makeReservation($guest, $propHeavy, $rtHeavy, [
            'booking_reference' => 'BK-HV-LEG-1',
            'duration_type' => 'daily',
            'duration_quantity' => 1,
            'total_stay_days' => 1,
            'check_in_date' => $nowIst->subDays(10)->toDateString(),
            'checkout_date' => $nowIst->subDays(9)->toDateString(),
            'original_amount_minor' => 100000,
            'total_amount_minor' => 100000,
            'status' => ReservationStatus::Confirmed,
            'confirmed_at' => $nowIst->subDays(11)->utc(),
        ]);

        // Confirmed customer No-Show (EXCLUDED from failures & denominator)
        $this->makeReservation($guest, $propHeavy, $rtHeavy, [
            'booking_reference' => 'BK-HV-NOSHOW-1',
            'duration_type' => 'daily',
            'duration_quantity' => 1,
            'total_stay_days' => 1,
            'check_in_date' => $nowIst->subDays(4)->toDateString(),
            'checkout_date' => $nowIst->subDays(3)->toDateString(),
            'original_amount_minor' => 100000,
            'total_amount_minor' => 100000,
            'status' => ReservationStatus::Confirmed,
            'fulfillment_status' => ReservationFulfillmentStatus::NoShow,
            'no_show_reported_at' => $nowIst->subDays(4)->utc(),
            'no_show_confirmed_at' => $nowIst->subDays(3)->utc(),
            'confirmed_at' => $nowIst->subDays(5)->utc(),
        ]);

        // 2 Customer Cancellations (EXCLUDED)
        for ($i = 1; $i <= 2; $i++) {
            $this->makeReservation($guest, $propHeavy, $rtHeavy, [
                'booking_reference' => "BK-HV-CUST-{$i}",
                'duration_type' => 'daily',
                'duration_quantity' => 1,
                'total_stay_days' => 1,
                'check_in_date' => $nowIst->addDays(2)->toDateString(),
                'checkout_date' => $nowIst->addDays(3)->toDateString(),
                'original_amount_minor' => 100000,
                'total_amount_minor' => 100000,
                'status' => ReservationStatus::Cancelled,
                'confirmed_at' => $nowIst->subDays(4)->utc(),
                'cancelled_at' => $nowIst->subDays(2)->utc(),
                'cancelled_by_user_id' => $guest->id,
            ]);
        }

        // 1 Partner Cancellation after confirmation + Partner Relocation + Subsidy
        $partnerCancelledStay = $this->makeReservation($guest, $propHeavy, $rtHeavy, [
            'booking_reference' => 'BK-HV-PARTNER-1',
            'duration_type' => 'daily',
            'duration_quantity' => 1,
            'total_stay_days' => 1,
            'check_in_date' => $nowIst->subDays(2)->toDateString(),
            'checkout_date' => $nowIst->subDay()->toDateString(),
            'original_amount_minor' => 100000,
            'total_amount_minor' => 100000,
            'status' => ReservationStatus::Cancelled,
            'confirmed_at' => $nowIst->subDays(4)->utc(),
            'cancelled_at' => $nowIst->subDays(2)->utc(),
            'cancelled_by_owner_id' => $owner->id,
        ]);

        // Cases on propHeavy: 1 open Unassessed case + 1 PartnerConfirmed FoodNotProvided + 1 CustomerCaused
        CustomerProtectionCase::query()->create([
            'case_reference' => 'CPC-OPEN-UNASSESSED',
            'reservation_id' => $partnerCancelledStay->id,
            'user_id' => $guest->id,
            'property_id' => $propHeavy->id,
            'owner_id' => $owner->id,
            'category' => CaseCategory::PropertyMismatch,
            'priority' => CasePriority::Medium,
            'status' => CaseStatus::Open,
            'fault_attribution' => CaseFaultAttribution::Unassessed,
            'description' => 'Unverified guest report.',
        ]);

        $confirmedFoodCase = CustomerProtectionCase::query()->create([
            'case_reference' => 'CPC-FOOD-CONFIRMED',
            'reservation_id' => Reservation::query()->where('booking_reference', 'BK-HV-HON-1')->firstOrFail()->id,
            'user_id' => $guest->id,
            'property_id' => $propHeavy->id,
            'owner_id' => $owner->id,
            'category' => CaseCategory::FoodNotProvided,
            'priority' => CasePriority::High,
            'status' => CaseStatus::Resolved,
            'fault_attribution' => CaseFaultAttribution::PartnerConfirmed,
            'description' => 'Included dinner skipped.',
        ]);

        CustomerProtectionCase::query()->create([
            'case_reference' => 'CPC-CUSTOMER-FAULT',
            'reservation_id' => Reservation::query()->where('booking_reference', 'BK-HV-HON-2')->firstOrFail()->id,
            'user_id' => $guest->id,
            'property_id' => $propHeavy->id,
            'owner_id' => $owner->id,
            'category' => CaseCategory::CustomerOther,
            'priority' => CasePriority::Low,
            'status' => CaseStatus::Closed,
            'fault_attribution' => CaseFaultAttribution::CustomerCaused,
            'description' => 'Guest caused noise violation.',
        ]);

        $replacementStay = $this->makeReservation($guest, $propSmall, $rtSmall, [
            'booking_reference' => 'BK-REL-DEST-1',
            'duration_type' => 'daily',
            'duration_quantity' => 1,
            'total_stay_days' => 1,
            'check_in_date' => $nowIst->subDays(2)->toDateString(),
            'checkout_date' => $nowIst->subDay()->toDateString(),
            'original_amount_minor' => 130000,
            'total_amount_minor' => 130000,
            'status' => ReservationStatus::Confirmed,
            'fulfillment_status' => ReservationFulfillmentStatus::CheckedOut,
            'checked_in_at' => $nowIst->subDays(2)->utc(),
            'checked_out_at' => $nowIst->subDay()->utc(),
            'confirmed_at' => $nowIst->subDays(3)->utc(),
        ]);

        $admin = Admin::factory()->role(AdminRole::Operations)->create();

        ReservationRelocation::query()->create([
            'customer_protection_case_id' => $confirmedFoodCase->id,
            'source_reservation_id' => $partnerCancelledStay->id,
            'destination_property_id' => $propSmall->id,
            'destination_owner_id' => $owner->id,
            'destination_room_type_id' => $rtSmall->id,
            'status' => RelocationStatus::Accepted,
            'fault_attribution' => CaseFaultAttribution::PartnerConfirmed,
            'offered_quantity' => 1,
            'offered_check_in_date' => $nowIst->subDays(2)->toDateString(),
            'offered_checkout_date' => $nowIst->subDay()->toDateString(),
            'original_amount_minor' => 100000,
            'alternative_amount_minor' => 130000,
            'price_difference_minor' => 30000,
            'replacement_reservation_id' => $replacementStay->id,
            'offer_expires_at' => $nowIst->subDay()->utc(),
            'created_by_admin_id' => $admin->id,
        ]);

        PlatformRelocationSubsidy::query()->create([
            'subsidy_reference' => 'SUB-CG07-01',
            'source_reservation_id' => $partnerCancelledStay->id,
            'replacement_reservation_id' => $replacementStay->id,
            'customer_protection_case_id' => $confirmedFoodCase->id,
            'source_amount_minor' => 100000,
            'destination_amount_minor' => 130000,
            'subsidy_amount_minor' => 30000,
            'currency' => 'INR',
            'status' => RelocationSubsidyStatus::Funded,
        ]);

        $service = app(PartnerReliabilityService::class);
        $overview = $service->buildAdminOverview('last_30_days');

        $rows = collect($overview['properties'])->keyBy('property_id');
        $heavyRow = $rows->get($propHeavy->id);
        $this->assertNotNull($heavyRow);
        $this->assertSame(2, $heavyRow['verified_honored_stays']);
        $this->assertSame(1, $heavyRow['legacy_unrecorded_stays']);
        $this->assertSame(3, $heavyRow['reliable_outcome_denominator']); // 2 honored + 1 partner cancel (excludes legacy, guest cancels, confirmed no-show)
        $this->assertEqualsWithDelta(66.7, $heavyRow['honored_rate_percent'], 0.2);
        $this->assertSame(1, $heavyRow['partner_cancelled_count']);
        $this->assertSame(1, $heavyRow['confirmed_partner_failure_cases']);
        $this->assertSame(1, $heavyRow['confirmed_food_complaints']);
        $this->assertSame(2, $heavyRow['confirmed_partner_failures']); // PartnerCancelled stay + Confirmed Food case stay
        $this->assertSame(1, $heavyRow['unresolved_cases']); // Only Open Unassessed case (CustomerCaused closed excluded!)
        $this->assertSame(2, $heavyRow['customer_cancellations']);
        $this->assertSame(1, $heavyRow['confirmed_customer_no_shows']);
        $this->assertSame(1, $heavyRow['partner_caused_relocations']);
        $this->assertSame(30000, $heavyRow['relocation_subsidy_minor']);

        // Owner weighted rollup across propHeavy (2/3) + propSmall (1/1) = 3/4 = 75.0% (NOT (66.7 + 100)/2 = 83.4%!)
        $ownerRollup = collect($overview['owners'])->firstWhere('owner_id', $owner->id);
        $this->assertNotNull($ownerRollup);
        $this->assertSame(3, $ownerRollup['verified_honored_stays']);
        $this->assertSame(4, $ownerRollup['reliable_outcome_denominator']);
        $this->assertEqualsWithDelta(75.0, $ownerRollup['honored_rate_percent'], 0.1);

        // Zero-denominator property explicitly reports 'Insufficient data'
        $zeroReport = $service->buildPropertyDetailReport($propZero, 'last_30_days');
        $this->assertSame('Insufficient data', $zeroReport['metrics']['honored_rate_display']);
        $this->assertNull($zeroReport['metrics']['honored_rate_percent']);
    }

    public function test_admin_reliability_routes_property_tab_dashboard_and_csv_export_enforce_rbac(): void
    {
        $owner = $this->createActiveOwner();
        $property = $this->createBookableProperty($owner);
        $customer = $this->createCustomerUser();

        $allowedRoles = [
            AdminRole::SuperAdmin,
            AdminRole::Operations,
            AdminRole::PropertyVerification,
            AdminRole::CustomerSupport,
        ];

        foreach ($allowedRoles as $role) {
            $admin = Admin::factory()->role($role)->withTwoFactor()->create();

            $this->actingAs($admin, 'admin')
                ->get(route('admin.reliability.index'))
                ->assertOk()
                ->assertInertia(fn (Assert $page) => $page
                    ->component('admin/properties/reliability')
                    ->has('platformTotals.honored_rate_display')
                    ->has('platformTotals.partner_cancelled_count')
                    ->has('platformTotals.relocation_subsidy_minor')
                    ->has('properties')
                    ->has('owners')
                );

            $csv = $this->actingAs($admin, 'admin')
                ->get(route('admin.reports.export', ['report' => 'partner-reliability']));
            $csv->assertOk();
            $this->assertStringContainsString('Property Reference', $csv->streamedContent());
        }

        // Finance admin cannot view operations reliability telemetry or export partner-reliability
        $financeAdmin = Admin::factory()->role(AdminRole::Finance)->withTwoFactor()->create();
        $this->actingAs($financeAdmin, 'admin')
            ->get(route('admin.reliability.index'))
            ->assertForbidden();
        $this->actingAs($financeAdmin, 'admin')
            ->get(route('admin.reports.export', ['report' => 'partner-reliability']))
            ->assertForbidden();

        // Owner and customer guards must not access Admin reliability routes
        $ownerResp = $this->actingAs($owner, 'owner')->get('/admin/reliability');
        $this->assertTrue(in_array($ownerResp->status(), [302, 401, 403], true));
        $custResp = $this->actingAs($customer, 'web')->get('/admin/reliability');
        $this->assertTrue(in_array($custResp->status(), [302, 401, 403], true));

        // Property Detail & Admin Dashboard expose reliability payloads
        $superAdmin = Admin::factory()->role(AdminRole::SuperAdmin)->withTwoFactor()->create();
        $this->actingAs($superAdmin, 'admin')
            ->get(route('admin.properties.show', $property))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('admin/properties/show')
                ->has('reliability.metrics')
                ->has('reliability.rating_summary')
            );

        $this->actingAs($superAdmin, 'admin')
            ->get(route('admin.dashboard'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('admin/dashboard')
                ->has('customerProtectionMetrics')
                ->has('reliabilitySummary')
            );
    }
}
