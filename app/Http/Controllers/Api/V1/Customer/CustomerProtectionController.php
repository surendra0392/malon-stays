<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Customer;

use App\Actions\Protection\AddCaseMessage;
use App\Actions\Protection\CreateProtectionCase;
use App\Actions\Protection\ProcessRelocationDecision;
use App\Enums\CaseCategory;
use App\Enums\RelocationStatus;
use App\Http\Controllers\Api\V1\ApiController;
use App\Models\CustomerProtectionCase;
use App\Models\Reservation;
use App\Models\ReservationRelocation;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;

class CustomerProtectionController extends ApiController
{
    public function index(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        $cases = CustomerProtectionCase::query()
            ->where('user_id', $user->id)
            ->with(['reservation', 'property'])
            ->latest('created_at')
            ->paginate(10);

        return $this->success(
            $cases->items(),
            'Customer protection cases retrieved',
            200,
            [
                'current_page' => $cases->currentPage(),
                'last_page' => $cases->lastPage(),
                'total' => $cases->total(),
            ]
        );
    }

    public function show(Request $request, string $reference): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        $case = CustomerProtectionCase::query()
            ->where('case_reference', $reference)
            ->where('user_id', $user->id)
            ->with(['reservation', 'property', 'messages', 'relocations.destinationProperty', 'relocations.destinationRoomType'])
            ->first();

        if ($case === null) {
            return $this->error("Case '{$reference}' not found.", 'CASE_NOT_FOUND', 404);
        }

        return $this->success([
            'id' => $case->id,
            'case_reference' => $case->case_reference,
            'category' => $case->category->value,
            'status' => $case->status->value,
            'priority' => $case->priority->value,
            'property_name' => $case->property->name,
            'booking_reference' => $case->reservation->booking_reference,
            'description' => $case->description,
            'relocation_offers' => $case->relocations
                ->filter(fn (ReservationRelocation $offer): bool => $offer->status === RelocationStatus::Offered && ! $offer->isExpired())
                ->map(fn (ReservationRelocation $offer): array => [
                    'id' => $offer->id,
                    'property_name' => $offer->destinationProperty->name,
                    'locality' => $offer->destinationProperty->locality,
                    'room_type' => $offer->destinationRoomType->name,
                    'check_in' => $offer->offered_check_in_date->toDateString(),
                    'checkout' => $offer->offered_checkout_date->toDateString(),
                    'expires_at' => $offer->offer_expires_at->toIso8601String(),
                    'price_difference_minor' => $offer->price_difference_minor,
                ])->values(),
            'resolution_summary' => $case->resolution_summary,
            'first_action_due_at' => $case->first_action_due_at->toIso8601String(),
            'first_action_target_hours' => $case->first_action_target_hours,
            'acknowledgement_due_at' => $case->acknowledgement_due_at->toIso8601String(),
            'resolution_due_at' => $case->resolution_due_at->toIso8601String(),
            'sla_due_at' => $case->sla_due_at?->toIso8601String(),
            'created_at' => $case->created_at->toIso8601String(),
            'messages' => $case->messages
                ->where('is_internal_note', false)
                ->map(fn ($m) => [
                    'id' => $m->id,
                    'sender_type' => $m->sender_type,
                    'sender_name' => $m->sender_name,
                    'message' => $m->message,
                    'attachment_url' => $m->attachment_path
                        ? URL::temporarySignedRoute('api.v1.customer.case-downloads.show', now()->addMinutes(5), ['reference' => $case->case_reference, 'message' => $m->id])
                        : null,
                    'created_at' => $m->created_at->toIso8601String(),
                ])
                ->values(),
        ]);
    }

    public function decideRelocation(Request $request, int $relocation, ProcessRelocationDecision $action): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();
        $offer = ReservationRelocation::query()->whereKey($relocation)
            ->whereRelation('sourceReservation', 'user_id', $user->id)->firstOrFail();
        $validated = $request->validate(['decision' => ['required', 'in:accepted,declined']]);
        $updated = $action->execute($offer, $user, $validated['decision']);

        return $this->success([
            'status' => $updated->status->value,
            'booking_reference' => $updated->replacementReservation?->booking_reference,
        ]);
    }

    public function downloadAttachment(Request $request, string $reference, int $message): StreamedResponse
    {
        $case = CustomerProtectionCase::query()->where('case_reference', $reference)
            ->when(! $request->routeIs('api.v1.customer.case-downloads.show'), fn ($query) => $query->where('user_id', $request->user()?->getAuthIdentifier()))->firstOrFail();
        $attachment = $case->messages()->where('is_internal_note', false)->whereKey($message)->firstOrFail();
        $disk = Storage::disk((string) config('malon.customer_protection.attachments.disk', 'local'));
        abort_unless($attachment->attachment_path && $disk->exists($attachment->attachment_path), 404);

        return $disk->download($attachment->attachment_path, $attachment->attachment_name, ['Cache-Control' => 'private, no-store']);
    }

    public function addMessage(
        Request $request,
        string $reference,
        AddCaseMessage $action,
    ): JsonResponse {
        /** @var User $user */
        $user = $request->user();

        $case = CustomerProtectionCase::query()
            ->where('case_reference', $reference)
            ->where('user_id', $user->id)
            ->first();

        if ($case === null) {
            return $this->error("Support case '{$reference}' not found.", 'CASE_NOT_FOUND', 404);
        }

        $validated = $request->validate([
            'message' => ['required', 'string', 'max:3000'],
            'attachment' => ['nullable', 'file', 'max:5120', 'mimes:jpeg,jpg,png,webp,pdf'],
        ]);

        try {
            $msg = $action->execute($case, $user, [
                'message' => $validated['message'],
                'attachment' => $request->file('attachment'),
            ]);
        } catch (ValidationException $e) {
            return $this->error($e->getMessage(), 'VALIDATION_ERROR', 422, $e->errors());
        }

        return $this->success([
            'id' => $msg->id,
            'sender_type' => $msg->sender_type,
            'sender_name' => $msg->sender_name,
            'message' => $msg->message,
            'created_at' => $msg->created_at->toIso8601String(),
        ], 'Response submitted successfully.', 201);
    }

    public function store(Request $request, CreateProtectionCase $action): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        $validated = $request->validate([
            'booking_reference' => ['required', 'string'],
            'category' => ['required', 'string', Rule::enum(CaseCategory::class)],
            'description' => ['required', 'string', 'min:20', 'max:3000'],
        ]);

        $reservation = Reservation::query()
            ->where('booking_reference', $validated['booking_reference'])
            ->where('user_id', $user->id)
            ->with(['property'])
            ->first();

        if ($reservation === null) {
            return $this->error('The specified reservation does not exist.', 'RESERVATION_NOT_FOUND', 404);
        }

        $category = CaseCategory::from($validated['category']);

        try {
            $case = $action->execute($reservation, $user, [
                'category' => $category->value,
                'description' => $validated['description'],
            ]);
        } catch (ValidationException $e) {
            return $this->error($e->getMessage(), 'VALIDATION_ERROR', 422, $e->errors());
        }

        return $this->success([
            'id' => $case->id,
            'case_reference' => $case->case_reference,
            'status' => $case->status->value,
            'category' => $case->category->value,
            'priority' => $case->priority->value,
        ], 'Customer protection case submitted. Our operations team will respond promptly.', 201);
    }
}
