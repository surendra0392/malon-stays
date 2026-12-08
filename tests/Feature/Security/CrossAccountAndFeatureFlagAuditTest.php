<?php

declare(strict_types=1);

namespace Tests\Feature\Security;

use App\Enums\AdminRole;
use App\Enums\OwnerStatus;
use App\Enums\PropertyOperationalStatus;
use App\Enums\ReservationStatus;
use App\Enums\SettlementStatus;
use App\Enums\SupportTicketPriority;
use App\Enums\SupportTicketStatus;
use App\Enums\SupportTicketType;
use App\Models\Admin;
use App\Models\City;
use App\Models\Owner;
use App\Models\OwnerFinancialProfile;
use App\Models\PartnerSettlement;
use App\Models\PlatformSetting;
use App\Models\Property;
use App\Models\PropertyCategory;
use App\Models\PropertyRoomType;
use App\Models\Reservation;
use App\Models\SupportTicket;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class CrossAccountAndFeatureFlagAuditTest extends TestCase
{
    use RefreshDatabase;

    public function test_customer_cross_account_isolation_blocks_reservations_support_and_owner_api(): void
    {
        $owner = Owner::factory()->create([
            'status' => OwnerStatus::Active,
            'email_verified_at' => now(),
        ]);
        [$property, $roomType] = $this->createPropertyAndRoomType($owner);

        $customerA = User::factory()->create(['email_verified_at' => now()]);
        $customerB = User::factory()->create(['email_verified_at' => now()]);

        $reservationA = $this->createReservation($customerA, $property, $roomType);
        $ticketA = SupportTicket::query()->create([
            'ticket_reference' => 'SUP-CUST-'.strtoupper(Str::random(6)),
            'ticket_type' => SupportTicketType::Customer,
            'user_id' => $customerA->id,
            'reservation_id' => $reservationA->id,
            'property_id' => $property->id,
            'subject' => 'Customer A Private Issue',
            'category' => 'booking',
            'status' => SupportTicketStatus::Open,
            'priority' => SupportTicketPriority::Standard,
            'message' => 'Private support issue for Customer A only.',
            'sla_due_at' => CarbonImmutable::now()->addHours(24),
        ]);

        // Web cross-account isolation
        $this->actingAs($customerB, 'web')
            ->get(route('reservations.show', $reservationA))
            ->assertNotFound();

        $this->actingAs($customerB, 'web')
            ->postJson(route('reservations.pay', $reservationA))
            ->assertForbidden();

        $this->actingAs($customerB, 'web')
            ->get(route('support.tickets.show', $ticketA->ticket_reference))
            ->assertNotFound();

        // API v1 cross-account isolation + cross-portal token isolation
        $tokenB = $customerB->createToken('customer-b')->plainTextToken;

        $this->withHeader('Authorization', 'Bearer '.$tokenB)
            ->getJson("/api/v1/customer/reservations/{$reservationA->booking_reference}")
            ->assertNotFound();

        $this->withHeader('Authorization', 'Bearer '.$tokenB)
            ->postJson("/api/v1/customer/reservations/{$reservationA->booking_reference}/payment/initiate")
            ->assertNotFound();

        $this->withHeader('Authorization', 'Bearer '.$tokenB)
            ->getJson("/api/v1/customer/support-tickets/{$ticketA->ticket_reference}")
            ->assertNotFound();

        $this->withHeader('Authorization', 'Bearer '.$tokenB)
            ->getJson('/api/v1/owner/dashboard')
            ->assertForbidden()
            ->assertJsonPath('error', 'INVALID_ACCOUNT_TYPE');
    }

    public function test_partner_cross_account_isolation_blocks_properties_settlements_and_customer_api(): void
    {
        $ownerA = Owner::factory()->create(['status' => OwnerStatus::Active, 'email_verified_at' => now()]);
        $ownerB = Owner::factory()->create(['status' => OwnerStatus::Active, 'email_verified_at' => now()]);

        [$propertyA] = $this->createPropertyAndRoomType($ownerA);
        $profileA = new OwnerFinancialProfile;
        $profileA->forceFill([
            'owner_id' => $ownerA->id,
            'legal_business_name' => 'Owner A Stays',
            'pan_number' => 'AAAAA1234A',
            'supplier_legal_classification' => 'registered',
        ])->save();

        $settlementA = PartnerSettlement::query()->create([
            'owner_id' => $ownerA->id,
            'owner_financial_profile_id' => $profileA->id,
            'settlement_reference' => 'STL-ISO-'.strtoupper(Str::random(6)),
            'period_start' => CarbonImmutable::today()->subDays(14),
            'period_end' => CarbonImmutable::today()->subDays(7),
            'currency' => 'INR',
            'gross_booking_value_minor' => 100000,
            'commission_amount_minor' => 12000,
            'commission_tax_amount_minor' => 2160,
            'statutory_deductions_minor' => 100,
            'refund_adjustments_minor' => 0,
            'relocation_adjustments_minor' => 0,
            'other_adjustments_minor' => 0,
            'net_settlement_amount_minor' => 85740,
            'status' => SettlementStatus::Settled,
            'settled_at' => now(),
        ]);

        // Web isolation
        $this->actingAs($ownerB, 'owner')
            ->get(route('owner.settlements.show', $settlementA->settlement_reference))
            ->assertForbidden();

        $this->actingAs($ownerB, 'owner')
            ->get(route('owner.settlements.export-csv', $settlementA->settlement_reference))
            ->assertForbidden();

        // API v1 isolation + cross-portal token isolation
        $tokenB = $ownerB->createToken('owner-b')->plainTextToken;

        $this->withHeader('Authorization', 'Bearer '.$tokenB)
            ->getJson("/api/v1/owner/properties/{$propertyA->id}/rooms")
            ->assertNotFound();

        $this->withHeader('Authorization', 'Bearer '.$tokenB)
            ->getJson("/api/v1/owner/settlements/{$settlementA->settlement_reference}")
            ->assertNotFound();

        $this->withHeader('Authorization', 'Bearer '.$tokenB)
            ->getJson('/api/v1/customer/reservations')
            ->assertForbidden()
            ->assertJsonPath('error', 'INVALID_ACCOUNT_TYPE');
    }

    public function test_admin_rbac_separates_roles_on_report_exports_and_settlements(): void
    {
        $supportAdmin = new Admin;
        $supportAdmin->forceFill([
            'name' => 'Support Staff',
            'email' => 'support_rbac_test@malon.test',
            'password' => bcrypt('SecretPass123!'),
            'role' => AdminRole::CustomerSupport,
            'is_active' => true,
            'two_factor_secret' => 'test-secret',
            'two_factor_confirmed_at' => now(),
        ])->save();

        // Support admin must NOT export financial payments or settlements CSVs or access platform settings
        $this->actingAs($supportAdmin, 'admin')
            ->get(route('admin.reports.export', ['report' => 'payments']))
            ->assertForbidden();

        $this->actingAs($supportAdmin, 'admin')
            ->get(route('admin.reports.export', ['report' => 'settlements']))
            ->assertForbidden();

        $this->actingAs($supportAdmin, 'admin')
            ->get(route('admin.system.settings.index'))
            ->assertForbidden();

        // Support admin CAN export reservations (has bookings.view)
        $this->actingAs($supportAdmin, 'admin')
            ->get(route('admin.reports.export', ['report' => 'reservations']))
            ->assertOk();
    }

    public function test_platform_feature_flags_enforce_maintenance_mode_and_registration_pauses_server_side(): void
    {
        // 1. Maintenance mode blocks public web + API with 503 while preserving admin & health routes
        PlatformSetting::set('features.maintenance_mode', true, 'features', isPublic: true, dataType: 'boolean');
        PlatformSetting::set('features.maintenance_message', 'Scheduled audit maintenance.', 'features', isPublic: true);

        $this->get('/')
            ->assertStatus(503)
            ->assertSee('Scheduled Maintenance')
            ->assertSee('/brand/malon/logos/logo-light.png')
            ->assertSee('Scheduled audit maintenance.');
        $this->getJson('/api/v1/public/cities')
            ->assertStatus(503)
            ->assertJsonPath('error_code', 'MAINTENANCE_MODE');
        $this->get('/admin/login')->assertOk();
        $this->get('/up')->assertOk();

        PlatformSetting::set('features.maintenance_mode', false, 'features', isPublic: true, dataType: 'boolean');

        // Branded 404 page renders MalonStays identity without stack traces
        $this->get('/nonexistent-malonstays-audit-route-404')
            ->assertNotFound()
            ->assertSee('Page Not Found')
            ->assertSee('/brand/malon/logos/logo-light.png')
            ->assertSee('MalonStays')
            ->assertDontSee('Symfony\\Component\\HttpKernel');

        // 2. Customer registration pause blocks both Web and API signup
        PlatformSetting::set('features.allow_customer_registration', false, 'features', isPublic: true, dataType: 'boolean');

        $this->postJson('/api/v1/auth/customer/register', [
            'name' => 'Paused Customer',
            'email' => 'paused_customer@malon.test',
            'phone' => '9876543211',
            'password' => 'StrongPass123!',
            'terms' => true,
        ])->assertForbidden()
            ->assertJsonPath('error_code', 'REGISTRATION_DISABLED');

        $this->post('/register', [
            'name' => 'Paused Customer Web',
            'email' => 'paused_customer_web@malon.test',
            'phone' => '9876543212',
            'password' => 'StrongPass123!',
            'password_confirmation' => 'StrongPass123!',
            'terms' => '1',
        ])->assertSessionHasErrors('email');

        // 3. Partner registration pause blocks both Web and API partner signup
        PlatformSetting::set('features.allow_partner_registration', false, 'features', isPublic: true, dataType: 'boolean');
        $city = City::query()->firstOrCreate(
            ['slug' => 'hyderabad-audit'],
            ['name' => 'Hyderabad', 'state' => 'Telangana', 'is_active' => true, 'sort_order' => 1]
        );
        $category = PropertyCategory::query()->firstOrCreate(
            ['slug' => 'hostels-pg'],
            ['name' => 'Hostels / PG', 'is_active' => true, 'sort_order' => 1]
        );

        $this->postJson('/api/v1/auth/owner/register', [
            'name' => 'Paused Partner',
            'email' => 'paused_partner@malon.test',
            'phone' => '9876543213',
            'password' => 'StrongPass123!',
            'password_confirmation' => 'StrongPass123!',
            'property_name' => 'Paused Stay',
            'property_category_id' => $category->id,
            'city_id' => $city->id,
            'locality' => 'Hitec City',
            'terms' => true,
        ])->assertForbidden()
            ->assertJsonPath('error_code', 'REGISTRATION_DISABLED');
    }

    public function test_untrusted_forwarded_headers_are_ignored_and_cors_allows_request_id_header(): void
    {
        $cors = config('cors');
        $this->assertContains('X-Request-ID', $cors['allowed_headers'] ?? []);

        // Without TRUSTED_PROXIES configured, spoofed X-Forwarded-For / X-Forwarded-Proto must not override client IP or scheme
        $response = $this->withHeaders([
            'X-Forwarded-For' => '203.0.113.99',
            'X-Forwarded-Proto' => 'https',
        ])->get('/up');

        $response->assertOk();
        $this->assertNotSame('203.0.113.99', request()->ip());
    }

    /**
     * @return array{Property, PropertyRoomType}
     */
    private function createPropertyAndRoomType(Owner $owner): array
    {
        $city = City::query()->firstOrCreate(
            ['slug' => 'hyderabad-audit'],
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
            'property_reference' => 'MLN-ISO-'.strtoupper(Str::random(6)),
            'name' => 'Isolation Test Stay',
            'slug' => 'isolation-test-stay-'.strtolower(Str::random(6)),
            'description' => 'Audit test property for cross-account isolation verification.',
            'contact_person_name' => $owner->name,
            'contact_phone' => '9876543210',
            'address_line_1' => '123 Road',
            'locality' => 'Hitec City',
            'postal_code' => '500081',
            'state' => 'Telangana',
            'country_code' => 'IN',
            'status' => PropertyOperationalStatus::Active,
            'is_verified' => true,
            'booking_eligible' => true,
        ]);

        $roomType = PropertyRoomType::query()->create([
            'property_id' => $property->id,
            'name' => 'Single Private',
            'slug' => 'single-private-'.strtolower(Str::random(4)),
            'accommodation_mode' => 'private',
            'gender_policy' => 'all_genders',
            'guest_composition_policy' => 'individuals',
            'max_guests_per_room' => 1,
            'daily_rate_minor' => 150000,
            'is_active' => true,
        ]);

        return [$property, $roomType];
    }

    private function createReservation(User $customer, Property $property, PropertyRoomType $roomType): Reservation
    {
        return Reservation::query()->create([
            'booking_reference' => 'MLN-RES-'.strtoupper(Str::random(6)),
            'user_id' => $customer->id,
            'property_id' => $property->id,
            'property_room_type_id' => $roomType->id,
            'status' => ReservationStatus::AwaitingPayment,
            'check_in_date' => CarbonImmutable::today()->addDays(2),
            'checkout_date' => CarbonImmutable::today()->addDays(4),
            'effective_checkout_date' => CarbonImmutable::today()->addDays(4),
            'duration_type' => 'daily',
            'duration_quantity' => 2,
            'total_stay_days' => 2,
            'quantity' => 1,
            'quantity_basis' => 'private_rooms',
            'guest_count' => 1,
            'guest_gender' => 'male',
            'guest_composition' => 'individuals',
            'currency_code' => 'INR',
            'unit_rate_minor' => 150000,
            'rate_unit' => 'per_private_room',
            'total_amount_minor' => 300000,
            'contact_name' => $customer->name,
            'contact_email' => $customer->email,
            'contact_phone' => '9876543210',
            'snapshot_property_name' => $property->name,
            'snapshot_room_type_name' => $roomType->name,
            'submitted_at' => CarbonImmutable::now(),
            'submission_token' => (string) Str::uuid(),
            'payment_deadline_at' => CarbonImmutable::now()->addMinutes(15),
        ]);
    }
}
