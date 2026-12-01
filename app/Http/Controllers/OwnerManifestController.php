<?php

namespace App\Http\Controllers;

use App\Models\Setting;
use Illuminate\Http\JsonResponse;

/**
 * The manifest that puts the owner's app on a phone's home screen.
 *
 * Its own manifest and its own id, so it installs next to the staff app rather than replacing it. Public, like
 * the staff one: a browser may fetch it without any sign-in.
 */
class OwnerManifestController extends Controller
{
    public function __invoke(): JsonResponse
    {
        $name = Setting::get('company_name', config('app.name'));

        return response()->json([
            'id' => '/owner-app',
            'name' => $name.' Owner',
            'short_name' => 'Owner',
            'description' => 'Sales, kitchen, tables and alerts for the restaurant owner',
            'start_url' => '/owner-app?source=pwa',
            'scope' => '/owner-app',
            'display' => 'standalone',
            'orientation' => 'portrait',
            'theme_color' => '#f97316',
            'background_color' => '#faf7f2',
            'icons' => [
                ['src' => route('staff.icon', 192), 'sizes' => '192x192', 'type' => 'image/png', 'purpose' => 'any'],
                ['src' => route('staff.icon', 512), 'sizes' => '512x512', 'type' => 'image/png', 'purpose' => 'any'],
                ['src' => route('staff.icon', ['size' => 512, 'm' => 1]), 'sizes' => '512x512', 'type' => 'image/png', 'purpose' => 'maskable'],
            ],
        ], 200, ['Content-Type' => 'application/manifest+json'])->setPublic()->setMaxAge(300);
    }
}
