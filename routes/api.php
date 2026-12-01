<?php

use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\MenuController;
use App\Http\Controllers\Api\OwnerController;
use App\Http\Controllers\Api\OrderController;
use App\Http\Controllers\Api\TableController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| The API (§2, §15, §21)
|--------------------------------------------------------------------------
|
| §2 lists an API under Settings & Integrations, and §21 names the two things
| that would consume one: a captain's Android app, and third-party delivery
| aggregators. Those two want almost the same handful of endpoints -
|
|     read the menu          an aggregator syncs it; a captain browses it
|     read the tables        a captain only
|     create an order        both
|     read an order's state  both
|     move an order along    both
|
| - and this is that handful. It is deliberately small. An API built to cover
| everything the admin panel can do would be a second product to maintain,
| and most of it would never be called.
|
| ---------------------------------------------------------------------------
| Abilities, and the person behind them
| ---------------------------------------------------------------------------
|
| Every token carries abilities, and every route names the one it needs. An
| aggregator gets `menu:read` and `orders:write` and can do nothing else -
| not read another restaurant's tables, not cancel yesterday's orders.
|
| A token is also never more than the person who minted it. `api.user` checks,
| on every call, that they are still an active administrator and still hold
| the permission each ability stands for (App\Support\ApiAbilities) - which
| is also how the branch's modules apply here as they do on the screens.
|
| The shop a token belongs to comes from the user it was minted for, through
| CurrentShop, exactly as it does for a browser session. There is no shop id
| in any URL here, and that is on purpose: an id a caller can edit is an id a
| caller will edit.
|
| ---------------------------------------------------------------------------
| Throttled by token
| ---------------------------------------------------------------------------
|
| An aggregator polling the menu every thirty seconds is normal; one polling
| it every second is a bug on their side that becomes a bill on ours.
|
| ---------------------------------------------------------------------------
| The same doors as the admin panel
| ---------------------------------------------------------------------------
|
| A token is a way in, so it answers to what a browser answers to: a
| suspended business, a lapsed outlet subscription and a module the outlet
| does not run all refuse here exactly as they do in the panel. Otherwise an
| account switched off for not paying keeps trading through its integrations.
|
*/

/*
| Signing in from the owner's phone app. Outside the token group (there is no token yet), so it carries its own
| limit per address, on top of the five-attempts-per-account limit inside the controller.
*/
/*
| Where browsers report what the Content-Security-Policy would have blocked. No sign-in (the browser sends it by
| itself), so it is throttled per address, read-only apart from one log line, and answers 204 to everything.
*/
Route::post('csp-report', \App\Http\Controllers\Api\CspReportController::class)->middleware('throttle:20,1')->name('api.csp-report');

Route::post('auth/login', [AuthController::class, 'login'])->middleware('throttle:20,1')->name('api.auth.login');

Route::middleware(['auth:sanctum', 'api.user', 'throttle:api', 'tenant.active', 'shop.subscribed'])->group(function () {

    Route::post('auth/logout', [AuthController::class, 'logout'])->name('api.auth.logout');

    /* ------------------------------------------------------- the owner's app */

    Route::prefix('owner')->group(function () {
        Route::get('dashboard', [OwnerController::class, 'dashboard'])->middleware('api.user:dashboard:read')->name('api.owner.dashboard');
        Route::get('sales', [OwnerController::class, 'sales'])->middleware('api.user:reports:read')->name('api.owner.sales');
        Route::get('alerts', [OwnerController::class, 'alerts'])->middleware('api.user:alerts:read')->name('api.owner.alerts');
        Route::post('alerts/{alert}/read', [OwnerController::class, 'readAlert'])->whereNumber('alert')->middleware('api.user:alerts:read')->name('api.owner.alerts.read');
        Route::get('staff', [OwnerController::class, 'staff'])->middleware('api.user:staff:read')->name('api.owner.staff');
        Route::post('devices', [OwnerController::class, 'registerDevice'])->middleware('api.user:alerts:read')->name('api.owner.devices.store');
        Route::post('devices/webpush', [OwnerController::class, 'registerWebPush'])->middleware('api.user:alerts:read')->name('api.owner.webpush.store');
        Route::delete('devices/webpush', [OwnerController::class, 'unregisterWebPush'])->middleware('api.user:alerts:read')->name('api.owner.webpush.destroy');
        Route::delete('devices', [OwnerController::class, 'unregisterDevice'])->middleware('api.user:alerts:read')->name('api.owner.devices.destroy');
    });

    /*
    | Who am I. The first call any integrator makes, and the one that tells
    | them whether their token works before they debug anything else.
    */
    Route::get('me', function (\Illuminate\Http\Request $request) {
        $user = $request->user();

        return response()->json([
            'name' => $user->name,
            'shop' => \App\Support\CurrentShop::get()?->name,
            'abilities' => $user->currentAccessToken()?->abilities ?? [],
        ]);
    })->name('api.me');

    /* ------------------------------------------------------------- menu */

    Route::middleware('api.user:menu:read')->group(function () {
        Route::get('menu', [MenuController::class, 'index'])->name('api.menu.index');
        Route::get('menu/{product}', [MenuController::class, 'show'])
            ->whereNumber('product')
            ->name('api.menu.show');
    });

    /*
    | Sold out, from the other side.
    |
    | Its own ability: an aggregator that can mark a dish unavailable is
    | useful, and one that can do it while only holding read access is a way
    | to close a restaurant's menu from outside.
    */
    Route::put('menu/{product}/availability', [MenuController::class, 'availability'])
        ->whereNumber('product')
        ->middleware('api.user:menu:write')
        ->name('api.menu.availability');

    /* ----------------------------------------------------------- tables */

    Route::middleware('api.user:tables:read')->group(function () {
        Route::get('tables', [TableController::class, 'index'])->name('api.tables.index');
    });

    /* ----------------------------------------------------------- orders */

    Route::middleware('api.user:orders:read')->group(function () {
        Route::get('orders', [OrderController::class, 'index'])->name('api.orders.index');
        Route::get('orders/{order}', [OrderController::class, 'show'])
            ->whereNumber('order')
            ->name('api.orders.show');
    });

    Route::post('orders', [OrderController::class, 'store'])
        ->middleware('api.user:orders:write')
        ->name('api.orders.store');

    // Moving an order along is an edit, as it is on the online-orders screen.
    Route::put('orders/{order}/status', [OrderController::class, 'status'])
        ->whereNumber('order')
        ->middleware('api.user:orders:write,sales.orders.edit')
        ->name('api.orders.status');
});
