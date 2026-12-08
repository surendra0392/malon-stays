<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Properties;

use App\Http\Controllers\Controller;
use App\Models\Admin;
use App\Services\Analytics\PartnerAnalyticsService;
use App\Services\Analytics\PartnerReliabilityService;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

class AdminPartnerReliabilityController extends Controller
{
    public function __construct(
        private readonly PartnerReliabilityService $reliability,
    ) {}

    public function index(Request $request): Response
    {
        $admin = $request->user('admin');
        abort_unless($admin instanceof Admin, 401);

        $validated = $request->validate([
            'range' => ['nullable', 'string', Rule::in(PartnerAnalyticsService::SUPPORTED_RANGES)],
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d'],
            'city_id' => ['nullable', 'integer', 'exists:cities,id'],
            'search' => ['nullable', 'string', 'max:120'],
            'incidents_only' => ['nullable', 'boolean'],
        ]);

        $range = (string) ($validated['range'] ?? 'last_30_days');
        $customFrom = $validated['from'] ?? null;
        $customTo = $validated['to'] ?? null;
        $cityId = isset($validated['city_id']) ? (int) $validated['city_id'] : null;
        $search = isset($validated['search']) ? trim((string) $validated['search']) : null;
        $incidentsOnly = (bool) ($validated['incidents_only'] ?? false);

        $overview = $this->reliability->buildAdminOverview(
            range: $range,
            customFrom: $customFrom,
            customTo: $customTo,
            cityId: $cityId,
            search: $search,
            incidentsOnly: $incidentsOnly,
        );

        return Inertia::render('admin/properties/reliability', [
            'filters' => [
                ...$overview['filters'],
                'city_id' => $cityId,
                'search' => $search ?? '',
                'incidents_only' => $incidentsOnly,
            ],
            'platformTotals' => $overview['platform_totals'],
            'properties' => $overview['properties'],
            'owners' => $overview['owners'],
            'cities' => $overview['cities'],
        ]);
    }
}
