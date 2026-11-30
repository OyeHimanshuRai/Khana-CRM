<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\DeviceToken;
use App\Models\User;
use App\Support\CurrentShop;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/**
 * "Notify me on this device": the browser hands over its Firebase token.
 *
 * Anybody signed in may register their own device - like the bell, what
 * they are then sent is gated per alert (Alert::isVisibleTo), not here.
 *
 * The token is the device's identity, hashed into the same unique index the
 * Web Push endpoints use, so re-registering on every page load (which
 * firebase-push.js does, to pick up a token Google rotated) updates one row
 * rather than piling up copies.
 */
class DeviceTokenController extends Controller
{
    public function storeFcm(Request $request): JsonResponse
    {
        $data = $request->validate([
            'token' => ['required', 'string', 'min:20', 'max:500'],
            'label' => ['nullable', 'string', 'max:120'],
        ]);

        /** @var User $user */
        $user = $request->user();

        $shopId = CurrentShop::id() ?? $user->current_shop_id ?? CurrentShop::accessibleIds()[0] ?? null;

        if ($shopId === null) {
            return json_error('Pick a branch first, then turn notifications on.');
        }

        DeviceToken::query()->withoutGlobalScopes()->updateOrCreate(
            ['endpoint_hash' => DeviceToken::hashFor($data['token'])],
            [
                'shop_id' => $shopId,
                'user_id' => $user->id,
                'kind' => DeviceToken::FCM,
                'endpoint' => $data['token'],
                'label' => $data['label'] ?? null,
                'user_agent' => Str::limit((string) $request->userAgent(), 250, ''),
                'last_used_at' => now(),
            ],
        );

        return json_success('This device will now get notifications.');
    }

    /**
     * Register this browser for Web Push (the PWA path, no Firebase involved).
     *
     * The endpoint is the device's identity, exactly as the FCM token is, so a
     * browser that subscribes twice is one row. Anybody may register their own
     * device; what it is sent is decided per alert by the bell's own rules.
     */
    public function storeWebPush(Request $request): JsonResponse
    {
        $data = $request->validate([
            'endpoint' => ['required', 'url:https', 'max:1000'],
            'keys.p256dh' => ['required', 'string', 'max:200'],
            'keys.auth' => ['required', 'string', 'max:100'],
            'label' => ['nullable', 'string', 'max:120'],
        ]);

        $user = $request->user();
        $shopId = CurrentShop::id() ?? $user->current_shop_id ?? CurrentShop::accessibleIds()[0] ?? null;

        if ($shopId === null) {
            return json_error('Pick a branch first, then turn notifications on.');
        }

        DeviceToken::query()->withoutGlobalScopes()->updateOrCreate(
            ['endpoint_hash' => DeviceToken::hashFor($data['endpoint'])],
            [
                'shop_id' => $shopId,
                'user_id' => $user->id,
                'kind' => DeviceToken::WEB_PUSH,
                'endpoint' => $data['endpoint'],
                'p256dh' => $data['keys']['p256dh'],
                'auth' => $data['keys']['auth'],
                'label' => $data['label'] ?? null,
                'user_agent' => Str::limit((string) $request->userAgent(), 250, ''),
                'last_used_at' => now(),
            ],
        );

        return json_success('This device will now get notifications.');
    }

    /** Forget this browser's subscription (it turned notifications off). Only the owner's own row. */
    public function destroyWebPush(Request $request): JsonResponse
    {
        $data = $request->validate(['endpoint' => ['required', 'string', 'max:1000']]);

        DeviceToken::query()->withoutGlobalScopes()
            ->where('endpoint_hash', DeviceToken::hashFor($data['endpoint']))
            ->where('user_id', $request->user()->id)
            ->delete();

        return json_success('Notifications are off on this device.');
    }
}
