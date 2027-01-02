<?php

namespace App\Http\Controllers;

use App\Models\PushSubscription;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class PushSubscriptionController extends Controller
{
    public function publicKey(): JsonResponse
    {
        return response()->json(['public_key' => config('services.web_push.public_key')]);
    }

    public function store(Request $request): JsonResponse
    {
        abort_unless($request->user()?->canManageReservations(), 403);
        $validated = $request->validate([
            'endpoint' => ['required', 'url', 'max:2048'],
            'keys.p256dh' => ['required', 'string', 'max:500'],
            'keys.auth' => ['required', 'string', 'max:500'],
        ]);
        $endpoint = $validated['endpoint'];
        $endpointHash = hash('sha256', $endpoint);
        $owner = PushSubscription::query()->where('endpoint_hash', $endpointHash)->first();
        abort_if($owner && $owner->user_id !== $request->user()->id, 409);

        $subscription = $request->user()->pushSubscriptions()->updateOrCreate(
            ['endpoint_hash' => $endpointHash],
            [
                'user_id' => $request->user()->id,
                'endpoint' => $endpoint,
                'public_key' => $validated['keys']['p256dh'],
                'auth_token' => $validated['keys']['auth'],
                'user_agent' => substr((string) $request->userAgent(), 0, 500),
                'last_used_at' => now(),
            ],
        );

        return response()->json(['id' => $subscription->id], 201);
    }

    public function destroy(Request $request): JsonResponse
    {
        $validated = $request->validate(['endpoint' => ['required', 'url', 'max:2048']]);
        $request->user()?->pushSubscriptions()
            ->where('endpoint_hash', hash('sha256', $validated['endpoint']))
            ->delete();

        return response()->json(status: 204);
    }
}
