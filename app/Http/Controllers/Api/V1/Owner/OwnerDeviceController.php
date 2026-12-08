<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Owner;

use App\Http\Controllers\Api\V1\ApiController;
use App\Models\MobileDevice;
use App\Models\Owner;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class OwnerDeviceController extends ApiController
{
    public function register(Request $request): JsonResponse
    {
        /** @var Owner $owner */
        $owner = $request->user();

        $validated = $request->validate([
            'device_installation_id' => ['required', 'string', 'max:255'],
            'push_token' => ['nullable', 'string', 'max:500'],
            'platform' => ['required', 'string', 'in:android,ios'],
            'app_version' => ['nullable', 'string', 'max:50'],
            'device_name' => ['nullable', 'string', 'max:100'],
        ]);

        $pushToken = $validated['push_token'] ?? null;
        $pushTokenHash = $pushToken ? hash('sha256', $pushToken) : null;

        $device = DB::transaction(static function () use ($owner, $validated, $pushToken, $pushTokenHash): MobileDevice {
            // Lock existing registrations for this installation+account to serialize concurrent requests.
            $existing = MobileDevice::query()
                ->where('device_installation_id', $validated['device_installation_id'])
                ->where('notifiable_type', $owner->getMorphClass())
                ->where('notifiable_id', $owner->id)
                ->lockForUpdate()
                ->first();

            MobileDevice::query()
                ->where('is_active', true)
                ->where(function (Builder $query) use ($validated, $pushTokenHash): void {
                    $query->where('device_installation_id', $validated['device_installation_id']);
                    if ($pushTokenHash !== null) {
                        $query->orWhere('push_token_hash', $pushTokenHash);
                    }
                })
                ->when($existing !== null, fn (Builder $query) => $query->whereKeyNot($existing->id))
                ->update([
                    'is_active' => false,
                    'revoked_at' => now(),
                ]);

            if ($existing instanceof MobileDevice) {
                $existing->update([
                    'platform' => $validated['platform'],
                    'push_token' => $pushToken,
                    'push_token_hash' => $pushTokenHash,
                    'app_version' => $validated['app_version'] ?? null,
                    'device_name' => $validated['device_name'] ?? null,
                    'is_active' => true,
                    'last_used_at' => now(),
                    'revoked_at' => null,
                ]);

                return $existing->fresh();
            }

            return MobileDevice::query()->create([
                'device_installation_id' => $validated['device_installation_id'],
                'notifiable_type' => $owner->getMorphClass(),
                'notifiable_id' => $owner->id,
                'platform' => $validated['platform'],
                'push_token' => $pushToken,
                'push_token_hash' => $pushTokenHash,
                'app_version' => $validated['app_version'] ?? null,
                'device_name' => $validated['device_name'] ?? null,
                'is_active' => true,
                'registered_at' => now(),
                'last_used_at' => now(),
            ]);
        }, 3);

        return $this->success([
            'id' => $device->id,
            'device_installation_id' => $device->device_installation_id,
            'platform' => $device->platform,
            'is_active' => $device->is_active,
        ], 'Partner device registered successfully.');
    }

    public function unregister(Request $request): JsonResponse
    {
        /** @var Owner $owner */
        $owner = $request->user();

        $validated = $request->validate([
            'device_installation_id' => ['required', 'string'],
        ]);

        MobileDevice::query()
            ->where('device_installation_id', $validated['device_installation_id'])
            ->where('notifiable_type', $owner->getMorphClass())
            ->where('notifiable_id', $owner->id)
            ->update([
                'is_active' => false,
                'revoked_at' => now(),
            ]);

        return $this->success(null, 'Partner device unregistered successfully.');
    }
}
