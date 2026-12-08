<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Admin;
use App\Models\City;
use App\Models\PropertyCategory;
use App\Services\Admin\AdminActivityFeedService;
use App\Services\Admin\AdminDashboardMetricsService;
use App\Services\Admin\AdminOperationsQueueService;
use App\Services\Admin\AdminSystemHealthService;
use App\Services\Analytics\PartnerAnalyticsService;
use App\Services\Analytics\PartnerReliabilityService;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class DashboardController extends Controller
{
    public function __construct(
        private readonly AdminDashboardMetricsService $metricsService,
        private readonly AdminOperationsQueueService $queueService,
        private readonly AdminActivityFeedService $activityFeedService,
        private readonly AdminSystemHealthService $healthService,
        private readonly PartnerAnalyticsService $analyticsService,
        private readonly PartnerReliabilityService $reliabilityService,
    ) {}

    public function __invoke(Request $request): Response
    {
        /** @var Admin $admin */
        $admin = $request->user('admin');

        $validated = $request->validate([
            'range' => ['sometimes', 'in:today,last_7_days,last_30_days,this_month,previous_month,custom'],
            'city_id' => ['nullable', 'integer'],
            'category_id' => ['nullable', 'integer'],
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d'],
        ]);
        $range = $validated['range'] ?? 'last_30_days';
        $cityId = $request->filled('city_id') ? (int) $request->query('city_id') : null;
        $categoryId = $request->filled('category_id') ? (int) $request->query('category_id') : null;
        $customFrom = $validated['from'] ?? null;
        $customTo = $validated['to'] ?? null;
        if ($range === 'custom' && $customFrom !== null && $customTo !== null && $customFrom > $customTo) {
            throw ValidationException::withMessages(['to' => 'Choose an end date on or after the start date.']);
        }

        // Permissions
        $canViewFinance = $admin->hasPermission('*') || $admin->hasPermission('settlements.view') || $admin->hasPermission('partners.financial.view');
        $canViewOperations = $admin->hasPermission('*') || $admin->hasPermission('operations.manage') || $admin->hasPermission('properties.view') || $admin->hasPermission('properties.verify');
        $canViewProtection = $admin->hasPermission('*') || $admin->hasPermission('support.manage') || $admin->hasPermission('operations.manage');
        $canViewReservations = $admin->hasPermission('*') || $admin->hasPermission('bookings.view') || $admin->hasPermission('bookings.manage');
        $canViewPartners = $admin->hasPermission('*') || $admin->hasPermission('partners.view');
        $canViewProperties = $admin->hasPermission('*') || $admin->hasPermission('properties.view');

        // Metrics
        $metrics = $this->metricsService->getMetrics(
            range: $range,
            cityId: $cityId,
            categoryId: $categoryId,
            customFrom: $customFrom,
            customTo: $customTo,
            canViewFinance: $canViewFinance,
        );

        // Operational queues
        $queues = $this->queueService->getQueues($canViewFinance, $canViewFinance && $admin->hasPermission('payments.view'));
        if (! $canViewOperations && ! $canViewPartners) {
            $queues['partner_onboarding'] = [];
            $queues['property_approval'] = [];
        }
        if (! $canViewProtection) {
            $queues['customer_protection'] = [];
        }
        if (! $canViewReservations) {
            $queues['reservation_operations'] = [];
        }

        // Activity feed & System health
        $activities = $this->activityFeedService->getRecentActivities(20, $canViewFinance, $canViewReservations, $canViewProtection, $canViewPartners, $admin->hasPermission('reviews.view'));
        $systemHealth = $this->healthService->getHealthSummary();

        // Reference lists for filter controls
        $cities = City::query()->select(['id', 'name', 'state'])->orderBy('name')->get();
        $categories = PropertyCategory::query()->select(['id', 'name'])->orderBy('name')->get();

        $reliabilityPeriod = $this->analyticsService->resolveDateRange(
            $range === 'previous_month' ? 'last_month' : $range,
            $customFrom,
            $customTo,
        );
        $reliabilitySummary = ($canViewOperations || $canViewProtection || $canViewProperties)
            ? $this->reliabilityService->buildAdminDashboardSummary($reliabilityPeriod, $cityId)
            : null;

        return Inertia::render('admin/dashboard', [
            'filters' => [
                'range' => $range,
                'city_id' => $cityId,
                'category_id' => $categoryId,
                'from' => $customFrom,
                'to' => $customTo,
            ],
            'filterMetadata' => $metrics['filter_metadata'],
            'marketplaceOverview' => $metrics['marketplace_overview'],
            'reservationMetrics' => $metrics['reservation_metrics'],
            'paymentMetrics' => $metrics['payment_metrics'],
            'revenueBreakdown' => $metrics['revenue_breakdown'],
            'customerProtectionMetrics' => $metrics['customer_protection_metrics'],
            'reliabilitySummary' => $reliabilitySummary,
            'financialOperations' => $metrics['financial_operations'],
            'trends' => $metrics['trends'],
            'cityDistribution' => $metrics['city_distribution'],
            'queues' => $queues,
            'recentActivities' => $activities,
            'systemHealth' => $systemHealth,
            'cities' => $cities,
            'categories' => $categories,
            'securitySummary' => [
                'twoFactorEnabled' => $admin->hasTwoFactorEnabled(),
                'twoFactorConfirmedAt' => $admin->two_factor_confirmed_at?->toISOString(),
                'recoveryCodesRemaining' => count($admin->recoveryCodes()),
                'guard' => 'admin',
            ],
            'capabilities' => [
                'canViewFinance' => $canViewFinance,
                'canViewOperations' => $canViewOperations,
                'canViewProtection' => $canViewProtection,
                'canViewReservations' => $canViewReservations,
                'canViewPartners' => $canViewPartners,
                'canViewProperties' => $canViewProperties,
            ],
        ]);
    }
}
