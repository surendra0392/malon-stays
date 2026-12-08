<?php

declare(strict_types=1);

namespace App\Actions\Reservations;

use App\Enums\PaymentPurpose;
use App\Enums\PaymentStatus;
use App\Enums\ReservationExtensionStatus;
use App\Models\Property;
use App\Models\Reservation;
use App\Models\ReservationExtension;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class CancelStayExtension
{
    public function execute(ReservationExtension $extension, User $user): ReservationExtension
    {
        return DB::transaction(function () use ($extension, $user): ReservationExtension {
            Property::query()->whereKey($extension->property_id)->lockForUpdate()->firstOrFail();
            Reservation::query()->whereKey($extension->reservation_id)->lockForUpdate()->firstOrFail();

            $locked = ReservationExtension::query()->whereKey($extension->id)->lockForUpdate()->firstOrFail();

            if ($locked->user_id !== $user->id) {
                throw ValidationException::withMessages([
                    'extension' => 'You are not authorized to cancel this extension request.',
                ]);
            }

            if ($locked->status === ReservationExtensionStatus::Cancelled) {
                return $locked;
            }

            if ($locked->status !== ReservationExtensionStatus::AwaitingPayment) {
                throw ValidationException::withMessages([
                    'extension' => 'Only pending unpaid extension requests can be cancelled.',
                ]);
            }

            $hasCaptured = $locked->payments()
                ->where('payment_purpose', PaymentPurpose::StayExtension->value)
                ->whereIn('status', [
                    PaymentStatus::Captured->value,
                    PaymentStatus::RefundPending->value,
                    PaymentStatus::PartiallyRefunded->value,
                    PaymentStatus::Refunded->value,
                ])
                ->exists();

            if ($hasCaptured) {
                throw ValidationException::withMessages([
                    'extension' => 'This extension already has a captured payment and cannot be cancelled as unpaid.',
                ]);
            }

            $locked->forceFill([
                'status' => ReservationExtensionStatus::Cancelled->value,
                'cancelled_at' => now(),
                'failure_reason' => 'Cancelled by customer prior to payment completion.',
            ])->save();

            $locked->payments()
                ->whereIn('status', [
                    PaymentStatus::Created->value,
                    PaymentStatus::Pending->value,
                    PaymentStatus::Authorized->value,
                ])
                ->update(['status' => PaymentStatus::Cancelled->value]);

            return $locked->fresh() ?? $locked;
        }, 3);
    }
}
