<?php

namespace App\Http\Controllers;

use App\Models\Setting;
use App\Support\CurrentShop;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The manifest that lets staff put the back office on a phone's home screen.
 *
 * Generated, not a static file, for the same reason the guest menu's is: the
 * name under the icon is the restaurant's own. It opens /app, which sends each
 * person to their own screen (App\Support\StaffHome) - a cook's icon opens the
 * kitchen, a captain's the tables - and its long-press shortcuts are only the
 * ones that person may open.
 *
 * Public on purpose: a browser fetches a manifest without the page's login
 * state in some situations, and a 302 to the sign-in page there would silently
 * turn the install off. Anyone not signed in simply gets the generic one.
 */
class StaffManifestController extends Controller
{
    public function __invoke(Request $request): JsonResponse
    {
        $user = $request->user();
        $shop = $user ? CurrentShop::get() : null;

        $name = $shop?->name ?: Setting::get('company_name', config('app.name'));

        $shortcuts = [];

        if ($user) {
            foreach ([
                ['Kitchen', 'kitchen.tickets.view', 'admin.kitchen.index'],
                ['Tables', 'pos.tables.view', 'admin.table-bills.index'],
                ['Counter', 'pos.terminal.view', 'admin.pos.terminal'],
            ] as [$label, $permission, $route]) {
                if ($user->can($permission) && \Illuminate\Support\Facades\Route::has($route)) {
                    $shortcuts[] = [
                        'name' => $label,
                        'url' => \App\Support\Realm::customerUrl(route($route, absolute: false)),
                        'icons' => [['src' => route('staff.icon', 192), 'sizes' => '192x192', 'type' => 'image/png']],
                    ];
                }
            }
        }

        return response()->json([
            'id' => '/app',
            'name' => $name.' Staff',
            'short_name' => mb_substr($name, 0, 12),
            'description' => 'Kitchen, tables and counter for '.$name,
            'start_url' => '/app?source=pwa',
            'scope' => '/',
            'display' => 'standalone',
            'orientation' => 'any',
            'theme_color' => '#f97316',
            'background_color' => '#ffffff',
            // The restaurant's own logo, the one the sidebar shows (see StaffIconController).
            'icons' => [
                ['src' => route('staff.icon', 192), 'sizes' => '192x192', 'type' => 'image/png', 'purpose' => 'any'],
                ['src' => route('staff.icon', 512), 'sizes' => '512x512', 'type' => 'image/png', 'purpose' => 'any'],
                ['src' => route('staff.icon', ['size' => 512, 'm' => 1]), 'sizes' => '512x512', 'type' => 'image/png', 'purpose' => 'maskable'],
            ],
            'shortcuts' => $shortcuts,
        ], 200, ['Content-Type' => 'application/manifest+json'])->setPublic()->setMaxAge(300);
    }
}
