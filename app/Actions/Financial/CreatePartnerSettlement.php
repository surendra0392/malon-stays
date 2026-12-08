<?php

declare(strict_types=1);

namespace App\Actions\Financial;

use App\Enums\CommissionSnapshotStatus;
use App\Enums\SettlementStatus;
use App\Models\Admin;
use App\Models\Owner;
use App\Models\PartnerSettlement;
use App\Models\PartnerSettlementItem;
use App\Models\Reservation;
use App\Models\ReservationExtension;
use App\Services\Financial\SettlementCalculationService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class CreatePartnerSettlement
{
    public function __construct(
        private readonly SettlementCalculationService $calculationService,
    ) {}

    /**
     * @param  list<int>|null  $reservationIds
     */
    public function execute(
        Owner $owner,
        Admin $admin,
        ?array $reservationIds = null,
        ?CarbonImmutable $periodStart = null,
        ?CarbonImmutable $periodEnd = null,
    ): PartnerSettlement {
        abort_unless($admin->hasPermission('settlements.manage'), 403);

        $profile = $owner->financialProfile;
        if ($profile === null || ! $profile->isSettlementEligible()) {
            throw ValidationException::withMessages([
                'settlement' => 'Partner does not have an active, verified financial profile or linked account.',
            ]);
        }

        $eligible = $this->calculationService->getEligibleReservations($owner);
        if ($reservationIds !== null) {
            $eligible = $eligible->whereIn('id', $reservationIds);
        }

        if ($eligible->isEmpty()) {
            throw ValidationException::withMessages([
                'settlement' => 'No eligible confirmed reservations found for settlement under current hold policies.',
            ]);
        }

        $currencies = $eligible
            ->map(fn (Reservation $res): string => strtoupper(trim((string) ($res->currency_code ?: 'INR'))))
            ->unique()
            ->values();

        if ($currencies->count() > 1) {
            throw ValidationException::withMessages([
                'settlement' => 'All reservations in a partner settlement batch must share a single transaction currency.',
            ]);
        }

        $now = CarbonImmutable::now();
        $start = $periodStart ?? $eligible->min('check_in_date') ?? $now;
        $end = $periodEnd ?? $eligible->map(static fn (Reservation $res): CarbonImmutable => $res->effectiveCheckoutDate())->max() ?? $now;

        $summary = $this->calculationService->calculateSettlementSummary($owner, $eligible, $now);

        if ($summary['items'] === []) {
            throw ValidationException::withMessages([
                'settlement' => 'No unsettled booking or extension items remain eligible for settlement.',
            ]);
        }

        return DB::transaction(function () use ($owner, $profile, $admin, $eligible, $summary, $start, $end, $now): PartnerSettlement {
            // Lock reservations & extensions under InnoDB row lock to prevent concurrent settlement generation races
            $baseReservationIds = array_values(array_unique(array_map(
                static fn (array $item): int => (int) $item['reservation_id'],
                array_filter($summary['items'], static fn (array $item): bool => ($item['reservation_extension_id'] ?? null) === null),
            )));
            $extensionIds = array_values(array_unique(array_filter(array_map(
                static fn (array $item): ?int => $item['reservation_extension_id'] ?? null,
                $summary['items'],
            ))));

            $lockedReservations = Reservation::query()
                ->whereIn('id', $eligible->pluck('id'))
                ->orderBy('id')
                ->lockForUpdate()
                ->get()
                ->keyBy('id');

            foreach ($baseReservationIds as $resId) {
                $res = $lockedReservations->get($resId);
                if ($res !== null && ($res->commission_status === CommissionSnapshotStatus::SettlementPending
                    || $res->commission_status === CommissionSnapshotStatus::Settled)) {
                    throw ValidationException::withMessages([
                        'settlement' => 'One or more selected reservations are already undergoing settlement processing or have been settled.',
                    ]);
                }
            }

            $lockedExtensions = $extensionIds !== []
                ? ReservationExtension::query()
                    ->whereIn('id', $extensionIds)
                    ->orderBy('id')
                    ->lockForUpdate()
                    ->get()
                    ->keyBy('id')
                : collect();

            foreach ($extensionIds as $extId) {
                $ext = $lockedExtensions->get($extId);
                if ($ext !== null && ($ext->commission_status === CommissionSnapshotStatus::SettlementPending
                    || $ext->commission_status === CommissionSnapshotStatus::Settled)) {
                    throw ValidationException::withMessages([
                        'settlement' => 'One or more selected stay extensions are already undergoing settlement processing or have been settled.',
                    ]);
                }
            }

            $ref = 'TPS-'.$now->format('Y').'-'.strtoupper(Str::ulid()->toBase32());
            $adminNotes = 'Draft settlement generated by admin '.$admin->name;
            if ($summary['funding_review_required'] && $summary['funding_review_reasons'] !== []) {
                $adminNotes .= "\nFunding Review Required: ".implode(' ', $summary['funding_review_reasons']);
            }

            /** @var PartnerSettlement $settlement */
            $settlement = PartnerSettlement::create([
                'settlement_reference' => $ref,
                'owner_id' => $owner->id,
                'owner_financial_profile_id' => $profile->id,
                'gateway' => 'cashfree',
                'period_start' => $start,
                'period_end' => $end,
                'currency' => $summary['currency'],
                'gross_booking_value_minor' => $summary['gross_booking_value_minor'],
                'commission_amount_minor' => $summary['commission_amount_minor'],
                'commission_tax_amount_minor' => $summary['commission_tax_amount_minor'],
                'statutory_deductions_minor' => $summary['statutory_deductions_minor'],
                'refund_adjustments_minor' => $summary['refund_adjustments_minor'],
                'relocation_adjustments_minor' => 0,
                'other_adjustments_minor' => 0,
                'net_settlement_amount_minor' => $summary['net_settlement_amount_minor'],
                'status' => SettlementStatus::Draft,
                'admin_notes' => $adminNotes,
            ]);

            foreach ($summary['items'] as $item) {
                PartnerSettlementItem::create([
                    'partner_settlement_id' => $settlement->id,
                    'reservation_id' => $item['reservation_id'],
                    'reservation_payment_id' => $item['reservation_payment_id'],
                    'reservation_extension_id' => $item['reservation_extension_id'] ?? null,
                    'item_type' => $item['item_type'],
                    'settlement_scope_key' => $item['settlement_scope_key'] ?? 'base',
                    'gross_amount_minor' => $item['gross_amount_minor'],
                    'commission_amount_minor' => $item['commission_amount_minor'],
                    'commission_tax_amount_minor' => $item['commission_tax_amount_minor'],
                    'tax_deduction_minor' => $item['tax_deduction_minor'],
                    'refund_deduction_minor' => $item['refund_deduction_minor'],
                    'net_payable_minor' => $item['net_payable_minor'],
                    'notes' => $item['notes'],
                ]);
            }

            // Mark included base reservations and stay extensions as settlement pending
            foreach ($baseReservationIds as $resId) {
                $lockedReservations->get($resId)?->forceFill(['commission_status' => CommissionSnapshotStatus::SettlementPending])->save();
            }

            foreach ($extensionIds as $extId) {
                $lockedExtensions->get($extId)?->forceFill(['commission_status' => CommissionSnapshotStatus::SettlementPending])->save();
            }

            return $settlement;
        });
    }
}
