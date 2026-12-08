<?php

declare(strict_types=1);

namespace Tests\Feature\Security;

use App\Enums\AdminRole;
use App\Enums\FinancialOnboardingStatus;
use App\Enums\PaymentStatus;
use App\Enums\RefundStatus;
use App\Enums\SettlementStatus;
use App\Models\Admin;
use App\Models\Owner;
use App\Models\OwnerFinancialProfile;
use App\Models\PartnerSettlement;
use App\Models\Reservation;
use App\Models\ReservationPayment;
use App\Models\ReservationRefund;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\Support\ReservationTestHelpers;
use Tests\TestCase;

class FinancialEndpointAuthorizationTest extends TestCase
{
    use RefreshDatabase;
    use ReservationTestHelpers;

    /**
     * @return array{
     *     ownerA: Owner,
     *     ownerB: Owner,
     *     payment: ReservationPayment,
     *     refund: ReservationRefund,
     *     settlement: PartnerSettlement
     * }
     */
    private function seedFinancialFixtures(): array
    {
        $ownerA = $this->createActiveOwner();
        $ownerB = $this->createActiveOwner();
        $customer = $this->createCustomerUser();

        $profileA = OwnerFinancialProfile::create([
            'owner_id' => $ownerA->id,
            'legal_business_name' => 'Alpha Residency Ventures',
            'business_constitution' => 'individual',
            'pan_number' => 'ABCDE1234F',
            'gst_registered' => false,
            'supplier_legal_classification' => 'unregistered',
            'bank_beneficiary_name' => 'Alpha Host',
            'bank_account_number_masked' => '•••• •••• 7890',
            'bank_ifsc' => 'HDFC0001234',
            'bank_name' => 'HDFC Bank',
            'onboarding_status' => FinancialOnboardingStatus::UnderReview,
        ]);

        $property = $this->createBookableProperty($ownerA);
        $roomType = $this->createBookableRoomType($property, dailyRate: 120000);
        $this->createActiveRoom($property, $roomType);

        $payload = $this->validReservationPayload($property, $roomType);
        $this->submitReservation($customer, $payload)->assertRedirect();
        $reservation = Reservation::query()
            ->where('submission_token', $payload['submission_token'])
            ->firstOrFail();

        $payment = ReservationPayment::create([
            'reservation_id' => $reservation->id,
            'user_id' => $customer->id,
            'gateway' => 'cashfree',
            'gateway_mode' => 'sandbox',
            'gateway_order_id' => 'mln_ord_authz_'.Str::lower(Str::random(10)),
            'gateway_payment_id' => 'cf_pay_authz_001',
            'payment_session_id' => 'session_authz_001',
            'idempotency_key' => 'idemp_authz_'.Str::random(8),
            'amount_minor' => 120000,
            'currency' => 'INR',
            'status' => PaymentStatus::Captured,
            'captured_at' => now(),
        ]);

        $refund = ReservationRefund::create([
            'reservation_id' => $reservation->id,
            'reservation_payment_id' => $payment->id,
            'idempotency_key' => 'rfd_authz_'.Str::random(8),
            'gateway' => 'cashfree',
            'gateway_refund_id' => 'cf_rfd_authz_001',
            'amount_minor' => 20000,
            'currency' => 'INR',
            'status' => RefundStatus::Pending,
            'reason' => 'Authorization boundary fixture',
            'refund_source' => 'manual_admin',
        ]);

        $settlement = PartnerSettlement::create([
            'owner_id' => $ownerA->id,
            'owner_financial_profile_id' => $profileA->id,
            'settlement_reference' => 'STL-AUTHZ-'.strtoupper(Str::random(6)),
            'period_start' => CarbonImmutable::today()->subDays(14),
            'period_end' => CarbonImmutable::today()->subDays(7),
            'currency' => 'INR',
            'gross_booking_value_minor' => 120000,
            'commission_amount_minor' => 14400,
            'commission_tax_amount_minor' => 2592,
            'statutory_deductions_minor' => 120,
            'refund_adjustments_minor' => 0,
            'relocation_adjustments_minor' => 0,
            'other_adjustments_minor' => 0,
            'net_settlement_amount_minor' => 102888,
            'status' => SettlementStatus::Draft,
        ]);

        return [
            'ownerA' => $ownerA,
            'ownerB' => $ownerB,
            'payment' => $payment,
            'refund' => $refund,
            'settlement' => $settlement,
        ];
    }

    public function test_unauthenticated_and_non_finance_roles_are_denied_across_all_cashfree_payment_refund_settlement_and_export_endpoints(): void
    {
        $fx = $this->seedFinancialFixtures();
        $ownerA = $fx['ownerA'];
        $payment = $fx['payment'];
        $refund = $fx['refund'];
        $settlement = $fx['settlement'];

        $customer = $this->createCustomerUser();

        $verificationAdmin = Admin::factory()->create([
            'role' => AdminRole::PropertyVerification,
            'is_active' => true,
            'two_factor_secret' => 'verify-2fa-secret',
            'two_factor_confirmed_at' => now(),
        ]);

        $supportAdmin = Admin::factory()->create([
            'role' => AdminRole::CustomerSupport,
            'is_active' => true,
            'two_factor_secret' => 'support-2fa-secret',
            'two_factor_confirmed_at' => now(),
        ]);

        $unconfirmedFinanceAdmin = Admin::factory()->create([
            'role' => AdminRole::Finance,
            'is_active' => true,
            'two_factor_secret' => null,
            'two_factor_confirmed_at' => null,
        ]);

        $financeAdmin = Admin::factory()->create([
            'role' => AdminRole::Finance,
            'is_active' => true,
            'two_factor_secret' => 'finance-2fa-secret',
            'two_factor_confirmed_at' => now(),
        ]);

        $adminFinancialEndpoints = [
            // Cashfree vendor synchronization & status refresh
            ['POST', route('admin.partners.financial.sync-cashfree-vendor', $ownerA), []],
            ['POST', route('admin.partners.financial.refresh-cashfree-vendor', $ownerA), []],
            // Partner financial profiles
            ['GET', route('admin.partners.financial.index'), []],
            ['GET', route('admin.partners.financial.show', $ownerA), []],
            ['POST', route('admin.partners.financial.verify', $ownerA), []],
            ['POST', route('admin.partners.financial.reject', $ownerA), ['reason' => 'Incomplete']],
            // Payments & refunds
            ['GET', route('admin.payments.index'), []],
            ['GET', route('admin.payments.show', $payment), []],
            ['POST', route('admin.payments.refund', $payment), ['amount_minor' => 10000, 'reason' => 'Test']],
            ['POST', route('admin.payments.refunds.reconcile', [$payment, $refund]), []],
            // Settlements
            ['GET', route('admin.settlements.index'), []],
            ['POST', route('admin.settlements.store'), ['owner_id' => $ownerA->id]],
            ['GET', route('admin.settlements.show', $settlement), []],
            ['POST', route('admin.settlements.approve', $settlement), []],
            ['POST', route('admin.settlements.hold', $settlement), ['reason' => 'Review']],
            ['POST', route('admin.settlements.release', $settlement), []],
            // Financial exports & reconciliation
            ['GET', route('admin.settlements.export-csv', $settlement), []],
            ['GET', route('admin.financial-reconciliation.index'), []],
            ['GET', route('admin.financial-reconciliation.export'), []],
            ['POST', route('admin.financial-reconciliation.resolve', $settlement), ['notes' => 'Checked']],
            ['GET', route('admin.reports.export', ['report' => 'payments']), []],
            ['GET', route('admin.reports.export', ['report' => 'settlements']), []],
        ];

        // 1. Unauthenticated guests must be redirected to admin login (never 200)
        foreach ($adminFinancialEndpoints as [$method, $url, $data]) {
            $this->call($method, $url, $data)
                ->assertRedirect(route('admin.login'));
        }

        // 2. Authenticated customers and partners must never reach admin financial endpoints
        foreach ([[$customer, 'web'], [$ownerA, 'owner']] as [$actor, $guard]) {
            foreach ([
                ['POST', route('admin.partners.financial.sync-cashfree-vendor', $ownerA)],
                ['POST', route('admin.partners.financial.refresh-cashfree-vendor', $ownerA)],
                ['GET', route('admin.payments.index')],
                ['POST', route('admin.payments.refund', $payment)],
                ['GET', route('admin.settlements.index')],
                ['GET', route('admin.financial-reconciliation.export')],
            ] as [$method, $url]) {
                $this->actingAs($actor, $guard)
                    ->call($method, $url)
                    ->assertRedirect(route('admin.login'));
            }
        }

        // 3a. PropertyVerification Admin (zero payment/financial permissions) must receive HTTP 403 on ALL 22 financial endpoints
        foreach ($adminFinancialEndpoints as [$method, $url, $data]) {
            $this->actingAs($verificationAdmin, 'admin')
                ->call($method, $url, $data)
                ->assertForbidden();
        }

        // 3b. CustomerSupport Admin (read-only payments.view only) must receive HTTP 403 on all Cashfree vendor, refund, partner financial, settlement, reconciliation & export endpoints
        foreach ($adminFinancialEndpoints as [$method, $url, $data]) {
            if ($method === 'GET' && in_array($url, [route('admin.payments.index'), route('admin.payments.show', $payment)], true)) {
                $this->actingAs($supportAdmin, 'admin')->call($method, $url, $data)->assertOk();

                continue;
            }

            $this->actingAs($supportAdmin, 'admin')
                ->call($method, $url, $data)
                ->assertForbidden();
        }

        // 4. Finance Admin WITHOUT confirmed TOTP 2FA must be redirected to 2FA setup
        foreach ([
            ['POST', route('admin.partners.financial.sync-cashfree-vendor', $ownerA)],
            ['GET', route('admin.payments.index')],
            ['GET', route('admin.settlements.index')],
            ['GET', route('admin.financial-reconciliation.export')],
        ] as [$method, $url]) {
            $this->actingAs($unconfirmedFinanceAdmin, 'admin')
                ->call($method, $url)
                ->assertRedirect(route('admin.two-factor.setup'));
        }

        // 5. Authorized Finance Admin WITH confirmed TOTP 2FA can access financial read & export endpoints
        $this->actingAs($financeAdmin, 'admin')->get(route('admin.payments.index'))->assertOk();
        $this->actingAs($financeAdmin, 'admin')->get(route('admin.partners.financial.index'))->assertOk();
        $this->actingAs($financeAdmin, 'admin')->get(route('admin.settlements.index'))->assertOk();
        $this->actingAs($financeAdmin, 'admin')->get(route('admin.financial-reconciliation.export'))->assertOk();
        $this->actingAs($financeAdmin, 'admin')->get(route('admin.reports.export', ['report' => 'payments']))->assertOk();
    }

    public function test_cross_partner_and_unauthenticated_access_to_partner_financial_endpoints_is_rejected(): void
    {
        $fx = $this->seedFinancialFixtures();
        $ownerA = $fx['ownerA'];
        $ownerB = $fx['ownerB'];
        $settlementA = $fx['settlement'];
        $customer = $this->createCustomerUser();

        // Unauthenticated API requests receive 401
        app('auth')->forgetGuards();
        $this->flushSession();
        $this->getJson('/api/v1/owner/financial-profile')->assertUnauthorized();
        $this->getJson('/api/v1/owner/financial/summary')->assertUnauthorized();
        $this->getJson("/api/v1/owner/settlements/{$settlementA->settlement_reference}")->assertUnauthorized();

        // Customer Sanctum token rejected on partner financial APIs with 403
        $customerToken = $customer->createToken('customer-probe')->plainTextToken;
        $this->withHeader('Authorization', 'Bearer '.$customerToken)
            ->getJson('/api/v1/owner/financial-profile')
            ->assertForbidden();
        $this->withHeader('Authorization', 'Bearer '.$customerToken)
            ->getJson("/api/v1/owner/settlements/{$settlementA->settlement_reference}")
            ->assertForbidden();

        // Cross-partner (Owner B) rejected on Owner A's settlement web pages, statement, CSV export & API
        $this->actingAs($ownerB, 'owner')
            ->get(route('owner.settlements.show', $settlementA->settlement_reference))
            ->assertForbidden();
        $this->actingAs($ownerB, 'owner')
            ->get(route('owner.settlements.statement', $settlementA->settlement_reference))
            ->assertForbidden();
        $this->actingAs($ownerB, 'owner')
            ->get(route('owner.settlements.export-csv', $settlementA->settlement_reference))
            ->assertForbidden();

        $ownerBToken = $ownerB->createToken('owner-b-probe')->plainTextToken;
        app('auth')->forgetGuards();
        $this->flushSession();
        $this->withHeader('Authorization', 'Bearer '.$ownerBToken)
            ->getJson("/api/v1/owner/settlements/{$settlementA->settlement_reference}")
            ->assertNotFound();

        // Owner A can access own financial profile and settlement exports
        $this->actingAs($ownerA, 'owner')
            ->get(route('owner.settlements.export-csv', $settlementA->settlement_reference))
            ->assertOk();
        $ownerAToken = $ownerA->createToken('owner-a-valid')->plainTextToken;
        app('auth')->forgetGuards();
        $this->flushSession();
        $this->withHeader('Authorization', 'Bearer '.$ownerAToken)
            ->getJson("/api/v1/owner/settlements/{$settlementA->settlement_reference}")
            ->assertOk();
    }
}
