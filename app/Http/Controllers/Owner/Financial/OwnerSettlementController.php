<?php

declare(strict_types=1);

namespace App\Http\Controllers\Owner\Financial;

use App\Enums\SettlementStatus;
use App\Http\Controllers\Controller;
use App\Models\Owner;
use App\Models\PartnerSettlement;
use App\Models\PartnerSettlementItem;
use App\Models\PlatformSetting;
use App\Services\Analytics\PartnerAnalyticsService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

class OwnerSettlementController extends Controller
{
    public function __construct(
        private readonly PartnerAnalyticsService $analytics,
    ) {}

    public function index(Request $request): Response
    {
        /** @var Owner $owner */
        $owner = $request->user('owner');

        $validated = $request->validate([
            'status' => ['nullable', 'string', Rule::in(array_map(static fn (SettlementStatus $s): string => $s->value, SettlementStatus::cases()))],
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d'],
            'property_id' => ['nullable'],
        ]);

        $rawPropertyId = $validated['property_id'] ?? null;
        $propertyId = null;
        if ($rawPropertyId !== null && $rawPropertyId !== '' && $rawPropertyId !== 'all' && ctype_digit((string) $rawPropertyId) && (int) $rawPropertyId > 0) {
            $propertyId = (int) $rawPropertyId;
        }

        $scope = $this->analytics->resolveAuthorizedPropertyScope($owner, $propertyId);

        $query = $owner->settlements()->with(['items:id,partner_settlement_id,reservation_id'])->latest('period_end');

        if (! empty($validated['status'])) {
            $query->where('status', $validated['status']);
        }

        if (! empty($validated['from'])) {
            $query->whereDate('period_end', '>=', $validated['from']);
        }

        if (! empty($validated['to'])) {
            $query->whereDate('period_end', '<=', $validated['to']);
        }

        if ($propertyId !== null) {
            $query->whereHas('items.reservation', static fn (Builder $q) => $q->where('property_id', $propertyId));
        }

        $settlements = $query->paginate(15)->withQueryString();
        $buckets = $this->analytics->buildAuthoritativeSettlementBuckets($owner, $propertyId);

        return Inertia::render('owner/settlements/index', [
            'settlements' => [
                'data' => $settlements->getCollection()->map(fn (PartnerSettlement $s): array => [
                    'id' => $s->id,
                    'settlement_reference' => $s->settlement_reference,
                    'period_start' => $s->period_start->toDateString(),
                    'period_end' => $s->period_end->toDateString(),
                    'currency' => $s->currency,
                    'gross_booking_value_minor' => $s->gross_booking_value_minor,
                    'commission_amount_minor' => $s->commission_amount_minor,
                    'commission_tax_amount_minor' => $s->commission_tax_amount_minor,
                    'statutory_deductions_minor' => $s->statutory_deductions_minor,
                    'refund_adjustments_minor' => $s->refund_adjustments_minor,
                    'relocation_adjustments_minor' => $s->relocation_adjustments_minor,
                    'other_adjustments_minor' => $s->other_adjustments_minor,
                    'net_settlement_amount_minor' => $s->net_settlement_amount_minor,
                    'status' => $s->status->value,
                    'status_label' => $s->status->label(),
                    'gateway' => $s->gateway ?? 'cashfree',
                    'provider_status' => $s->provider_status,
                    'provider_utr' => $s->provider_utr,
                    'settled_at' => $s->settled_at?->toIso8601String(),
                    'created_at' => $s->created_at?->toIso8601String(),
                    'items_count' => $s->items->pluck('reservation_id')->unique()->count(),
                    'line_items_count' => $s->items->count(),
                ]),
                'current_page' => $settlements->currentPage(),
                'last_page' => $settlements->lastPage(),
                'per_page' => $settlements->perPage(),
                'total' => $settlements->total(),
            ],
            'metrics' => [
                'settled_total_minor' => (int) $buckets['settled_gross_minor'],
                'received_settled_minor' => (int) $buckets['received_settled_minor'],
                'reversed_transfers_minor' => (int) $buckets['reversed_transfers_minor'],
                'approved_total_minor' => (int) $buckets['approved_minor'],
                'transfer_pending_total_minor' => (int) $buckets['transfer_in_progress_minor'],
                'pending_total_minor' => (int) $buckets['draft_minor'] + (int) $buckets['pending_approval_minor'],
                'on_hold_total_minor' => (int) $buckets['on_hold_minor'],
                'failed_total_minor' => (int) $buckets['failed_minor'],
                'unsettled_total_minor' => (int) $buckets['unsettled_total_minor'],
                'commission_paid_minor' => (int) $buckets['commission_minor'],
                'commission_gst_minor' => (int) $buckets['commission_gst_minor'],
                'tax_deducted_minor' => (int) $buckets['tds_minor'],
            ],
            'properties' => $scope['properties']->map(static fn ($p): array => [
                'id' => $p->id,
                'name' => $p->name,
            ])->values()->all(),
            'filters' => [
                'status' => $validated['status'] ?? null,
                'from' => $validated['from'] ?? null,
                'to' => $validated['to'] ?? null,
                'property_id' => $propertyId,
            ],
        ]);
    }

    public function show(PartnerSettlement $settlement, Request $request): Response
    {
        /** @var Owner $owner */
        $owner = $request->user('owner');

        if ($settlement->owner_id !== $owner->id) {
            abort(403);
        }

        $settlement->loadMissing(['items.reservation.property', 'financialProfile', 'providerTransfers']);

        return Inertia::render('owner/settlements/show', [
            'settlement' => [
                'id' => $settlement->id,
                'settlement_reference' => $settlement->settlement_reference,
                'period_start' => $settlement->period_start->toDateString(),
                'period_end' => $settlement->period_end->toDateString(),
                'currency' => $settlement->currency,
                'gross_booking_value_minor' => $settlement->gross_booking_value_minor,
                'commission_amount_minor' => $settlement->commission_amount_minor,
                'commission_tax_amount_minor' => $settlement->commission_tax_amount_minor,
                'statutory_deductions_minor' => $settlement->statutory_deductions_minor,
                'refund_adjustments_minor' => $settlement->refund_adjustments_minor,
                'relocation_adjustments_minor' => $settlement->relocation_adjustments_minor,
                'other_adjustments_minor' => $settlement->other_adjustments_minor,
                'net_settlement_amount_minor' => $settlement->net_settlement_amount_minor,
                'status' => $settlement->status->value,
                'status_label' => $settlement->status->label(),
                'gateway' => $settlement->gateway ?? 'cashfree',
                'provider_transfer_id' => $settlement->provider_transfer_id,
                'provider_utr' => $settlement->provider_utr,
                'provider_status' => $settlement->provider_status,
                'failure_reason' => $settlement->failure_reason,
                'settled_at' => $settlement->settled_at?->toIso8601String(),
                'transfer_initiated_at' => $settlement->transfer_initiated_at?->toIso8601String(),
                'created_at' => $settlement->created_at?->toIso8601String(),
                'bank_account_masked' => $settlement->financialProfile?->bank_account_number_masked,
                'bank_name' => $settlement->financialProfile?->bank_name,
                'bank_ifsc' => $settlement->financialProfile?->bank_ifsc,
                'items' => $settlement->items->map(fn (PartnerSettlementItem $item): array => [
                    'id' => $item->id,
                    'booking_reference' => $item->reservation->booking_reference,
                    'property_name' => $item->reservation->property?->name,
                    'stay_dates' => $item->reservation->check_in_date->format('M d, Y').' – '.$item->reservation->effectiveCheckoutDate()->format('M d, Y'),
                    'item_type' => $item->item_type->value,
                    'item_type_label' => $item->item_type->label(),
                    'gross_amount_minor' => $item->gross_amount_minor,
                    'commission_amount_minor' => $item->commission_amount_minor,
                    'commission_tax_amount_minor' => $item->commission_tax_amount_minor,
                    'tax_deduction_minor' => $item->tax_deduction_minor,
                    'refund_deduction_minor' => $item->refund_deduction_minor,
                    'net_payable_minor' => $item->net_payable_minor,
                    'notes' => $item->notes,
                ]),
            ],
        ]);
    }

    public function statement(PartnerSettlement $settlement, Request $request): Response
    {
        /** @var Owner $owner */
        $owner = $request->user('owner');

        if ($settlement->owner_id !== $owner->id) {
            abort(403);
        }

        $settlement->loadMissing(['items.reservation.property', 'financialProfile']);

        return Inertia::render('owner/settlements/statement', [
            'settlement' => [
                'settlement_reference' => $settlement->settlement_reference,
                'period_start' => $settlement->period_start->toDateString(),
                'period_end' => $settlement->period_end->toDateString(),
                'currency' => $settlement->currency,
                'gross_booking_value_minor' => $settlement->gross_booking_value_minor,
                'commission_amount_minor' => $settlement->commission_amount_minor,
                'commission_tax_amount_minor' => $settlement->commission_tax_amount_minor,
                'statutory_deductions_minor' => $settlement->statutory_deductions_minor,
                'refund_adjustments_minor' => $settlement->refund_adjustments_minor,
                'relocation_adjustments_minor' => $settlement->relocation_adjustments_minor,
                'other_adjustments_minor' => $settlement->other_adjustments_minor,
                'net_settlement_amount_minor' => $settlement->net_settlement_amount_minor,
                'status' => $settlement->status->value,
                'status_label' => $settlement->status->label(),
                'provider_status' => $settlement->provider_status,
                'settled_at' => $settlement->settled_at?->format('F d, Y'),
                'created_at' => $settlement->created_at?->format('F d, Y'),
                'platform_legal_name' => (string) PlatformSetting::get('financial.platform_legal_name', config('malon.settlements.platform_legal_name', 'MalonStays (Legal Entity Pending Owner Approval)')),
                'platform_gstin' => (string) PlatformSetting::get('financial.platform_gstin', config('malon.settlements.platform_gstin', 'PENDING-OWNER-APPROVAL')),
                'partner_name' => $settlement->financialProfile?->legal_business_name ?? $owner->name,
                'partner_pan' => $settlement->financialProfile?->pan_number,
                'partner_gstin' => $settlement->financialProfile?->gstin,
                'partner_bank_masked' => $settlement->financialProfile?->bank_account_number_masked,
                'partner_bank_ifsc' => $settlement->financialProfile?->bank_ifsc,
                'items' => $settlement->items->map(fn (PartnerSettlementItem $item): array => [
                    'booking_reference' => $item->reservation->booking_reference,
                    'property_name' => $item->reservation->property?->name,
                    'stay_dates' => $item->reservation->check_in_date->format('d/m/Y').' - '.$item->reservation->effectiveCheckoutDate()->format('d/m/Y'),
                    'item_type' => $item->item_type->value,
                    'item_type_label' => $item->item_type->label(),
                    'gross_amount_minor' => $item->gross_amount_minor,
                    'commission_amount_minor' => $item->commission_amount_minor,
                    'commission_tax_amount_minor' => $item->commission_tax_amount_minor,
                    'tax_deduction_minor' => $item->tax_deduction_minor,
                    'refund_deduction_minor' => $item->refund_deduction_minor,
                    'net_payable_minor' => $item->net_payable_minor,
                ]),
            ],
        ]);
    }

    public function exportCsv(PartnerSettlement $settlement, Request $request): StreamedResponse
    {
        /** @var Owner $owner */
        $owner = $request->user('owner');

        if ($settlement->owner_id !== $owner->id) {
            abort(403);
        }

        $settlement->loadMissing(['items.reservation.property', 'financialProfile']);

        $filename = sprintf('settlement-%s.csv', $settlement->settlement_reference);

        $headers = [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => sprintf('attachment; filename="%s"', $filename),
            'Pragma' => 'no-cache',
            'Cache-Control' => 'must-revalidate, post-check=0, pre-check=0',
            'Expires' => '0',
        ];

        $callback = function () use ($settlement, $owner): void {
            $file = fopen('php://output', 'w');
            // Add UTF-8 BOM for Microsoft Excel compatibility
            fprintf($file, chr(0xEF).chr(0xBB).chr(0xBF));

            // Metadata section
            fputcsv($file, ['MalonStays PARTNER SETTLEMENT STATEMENT']);
            fputcsv($file, ['Settlement Reference', $settlement->settlement_reference]);
            fputcsv($file, ['Billing Period', sprintf('%s to %s', $settlement->period_start->toDateString(), $settlement->period_end->toDateString())]);
            fputcsv($file, ['Settlement Status', $settlement->status->label()]);
            fputcsv($file, ['Settled At', $settlement->settled_at?->format('Y-m-d H:i:s') ?? 'Pending Transfer']);
            fputcsv($file, ['Partner Legal Name', $this->sanitizeCsvCell($settlement->financialProfile?->legal_business_name ?? $owner->name)]);
            fputcsv($file, ['Partner PAN', $this->sanitizeCsvCell($settlement->financialProfile?->pan_number ?? 'N/A')]);
            fputcsv($file, ['Partner GSTIN', $this->sanitizeCsvCell($settlement->financialProfile?->gstin ?? 'N/A')]);
            fputcsv($file, ['Bank Beneficiary IFSC', $this->sanitizeCsvCell($settlement->financialProfile?->bank_ifsc ?? 'N/A')]);
            fputcsv($file, ['Bank Account (Masked)', $this->sanitizeCsvCell($settlement->financialProfile?->bank_account_number_masked ?? 'N/A')]);
            fputcsv($file, ['Platform Legal Name', $this->sanitizeCsvCell((string) PlatformSetting::get('financial.platform_legal_name', config('malon.settlements.platform_legal_name', 'MalonStays (Legal Entity Pending Owner Approval)')))]);
            fputcsv($file, ['Platform GSTIN', $this->sanitizeCsvCell((string) PlatformSetting::get('financial.platform_gstin', config('malon.settlements.platform_gstin', 'PENDING-OWNER-APPROVAL')))]);
            fputcsv($file, []);

            // Summary Totals
            fputcsv($file, ['FINANCIAL TOTALS (INR)']);
            fputcsv($file, ['Gross Booking Value (INR)', number_format($settlement->gross_booking_value_minor / 100, 2, '.', '')]);
            fputcsv($file, ['Platform Commission (INR)', number_format($settlement->commission_amount_minor / 100, 2, '.', '')]);
            fputcsv($file, ['GST on Commission (INR)', number_format($settlement->commission_tax_amount_minor / 100, 2, '.', '')]);
            fputcsv($file, ['TDS / Statutory Deductions (INR)', number_format($settlement->statutory_deductions_minor / 100, 2, '.', '')]);
            fputcsv($file, ['Refund & Dispute Adjustments (INR)', number_format($settlement->refund_adjustments_minor / 100, 2, '.', '')]);
            $this->writeCsvAdjustmentRows($file, $settlement);
            fputcsv($file, ['Net Settlement Amount Payable (INR)', number_format($settlement->net_settlement_amount_minor / 100, 2, '.', '')]);
            fputcsv($file, []);

            // Line items header
            fputcsv($file, [
                'Booking Reference',
                'Property Name',
                'Line Type',
                'Check-In Date',
                'Check-Out Date',
                'Gross Booking Amount (INR)',
                'Commission Fee (INR)',
                'Commission GST (INR)',
                'Tax Deduction TDS (INR)',
                'Refund Deduction (INR)',
                'Net Payable to Partner (INR)',
            ]);

            foreach ($settlement->items as $item) {
                fputcsv($file, [
                    $this->sanitizeCsvCell($item->reservation->booking_reference),
                    $this->sanitizeCsvCell($item->reservation->property?->name ?? 'N/A'),
                    $item->item_type->label(),
                    $item->reservation->check_in_date->toDateString(),
                    $item->reservation->effectiveCheckoutDate()->toDateString(),
                    number_format($item->gross_amount_minor / 100, 2, '.', ''),
                    number_format($item->commission_amount_minor / 100, 2, '.', ''),
                    number_format($item->commission_tax_amount_minor / 100, 2, '.', ''),
                    number_format($item->tax_deduction_minor / 100, 2, '.', ''),
                    number_format($item->refund_deduction_minor / 100, 2, '.', ''),
                    number_format($item->net_payable_minor / 100, 2, '.', ''),
                ]);
            }

            fclose($file);
        };

        return response()->stream($callback, 200, $headers);
    }

    /**
     * @param  resource|false  $file
     */
    private function writeCsvAdjustmentRows(mixed $file, PartnerSettlement $settlement): void
    {
        if (! is_resource($file)) {
            return;
        }

        fputcsv($file, ['Relocation Adjustments (INR)', number_format($settlement->relocation_adjustments_minor / 100, 2, '.', '')]);
        fputcsv($file, ['Other Adjustments (INR)', number_format($settlement->other_adjustments_minor / 100, 2, '.', '')]);
    }

    private function sanitizeCsvCell(?string $value): string
    {
        if ($value === null || $value === '') {
            return '';
        }

        return in_array($value[0], ['=', '+', '-', '@', "\t", "\r"], true) ? "'".$value : $value;
    }
}
