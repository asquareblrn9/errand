<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\DeviceToken;
use App\Models\User;
use App\Services\AuthService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Push notification device tokens (FCM registration tokens).
 *
 * The mobile app registers its token after sign-in and on every launch
 * (which also keeps it "active" — tokens unused for 30 days are skipped),
 * and removes it before signing out.
 */
class DeviceTokenController extends Controller
{
    public function __construct(
        private readonly AuthService $authService,
    ) {}

    /** POST /me/device-tokens */
    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'token' => ['required', 'string', 'max:500'],
            'device_type' => ['required', 'string', 'in:android,ios,web'],
            'device_name' => ['nullable', 'string', 'max:100'],
        ]);

        /** @var User $user */
        $user = $request->user();
        $device = $this->authService->registerDeviceToken(
            $user,
            $validated['token'],
            $validated['device_type'],
            $validated['device_name'] ?? null,
        );

        return response()->json([
            'success' => true,
            'data' => ['id' => $device->id, 'device_type' => $device->device_type],
        ], 201);
    }

    /** DELETE /me/device-tokens — body: { token } */
    public function destroy(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'token' => ['required', 'string', 'max:500'],
        ]);

        DeviceToken::where('user_id', $request->user()->id)
            ->where('token', $validated['token'])
            ->delete();

        return response()->json(['success' => true]);
    }
}
