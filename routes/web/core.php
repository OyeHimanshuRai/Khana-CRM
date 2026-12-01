<?php

use App\Http\Controllers\Admin\AlertController;
use App\Http\Controllers\Admin\DashboardController;
use App\Http\Controllers\Admin\LoginController;
use App\Http\Controllers\Admin\ProfileController;
use App\Http\Controllers\Admin\ShopSwitchController;
use App\Http\Controllers\Admin\TenantSwitchController;
use Illuminate\Support\Facades\Route;

/*
|------------------------------------------------------------------------------
| Own account, shops and companies, notifications and devices
|------------------------------------------------------------------------------
| Included from routes/web.php inside the signed-in back office group (superadmin prefix, `admin.` names,
| auth + tenant + module middleware). Routes match top to bottom, so web.php requires these files in the
| order the sections used to follow each other - do not reorder them.
*/

// A Super Admin's home is the platform overview; a restaurant's is its own dashboard.
Route::get('/', fn () => redirect()->route(\App\Support\Realm::isPlatform() ? 'admin.platform.dashboard' : 'admin.dashboard'));
Route::post('logout', [LoginController::class, 'destroy'])->name('logout');

Route::get('dashboard', DashboardController::class)
    ->middleware('permission:dashboard.overview.view')
    ->name('dashboard');

/*
| Own-account screen. Ungated on purpose - it only ever reads and
| writes $request->user(), so every admin may reach their own.
*/
Route::get('profile', [ProfileController::class, 'edit'])->name('profile.edit');
Route::put('profile', [ProfileController::class, 'update'])->name('profile.update');
Route::put('profile/password', [ProfileController::class, 'updatePassword'])
    ->name('profile.password');
Route::post('profile/avatar', [ProfileController::class, 'updateAvatar'])
    ->name('profile.avatar');
Route::delete('profile/avatar', [ProfileController::class, 'destroyAvatar'])
    ->name('profile.avatar.destroy');

/*
| Every route below is gated on a permission from
| config/permissions.php. Route-level guards are the outer defence;
| the views additionally hide controls the user cannot use, and the
| controllers re-check anything destructive.
*/

/*
| Shops (tenants).
|
| The switcher is the one endpoint here with no permission guard:
| every admin may change which of *their own* shops they are working
| in, and CurrentShop::set() refuses anything they have no pivot row
| for. Authorisation is the data, not a permission name.
*/
Route::post('shops/switch', ShopSwitchController::class)->name('shops.switch');

/*
| Companies (tenants) - the tier above shops.
|
| Same reasoning for the switcher: unguarded by middleware, because
| CurrentTenant::set() refuses anything outside accessible(), and for
| everyone except a Super Admin that list holds exactly one row.
*/
Route::post('tenants/switch', TenantSwitchController::class)->name('tenants.switch');

/*
|----------------------------------------------------------------------
| Notifications (SRS 15)
|----------------------------------------------------------------------
|
| Ungated, like the profile screens above, and for a stricter reason:
| the gating is per row. Each alert carries the permission that entitles
| somebody to see it, so a user with no rights gets an empty bell rather
| than a 403 on the header of every page in the system.
*/
Route::get('alerts/bell', [AlertController::class, 'bell'])->name('alerts.bell');

// Profile > Notifications: everybody's own, so ungated like the profile.
Route::get('profile/notifications', [\App\Http\Controllers\Admin\NotificationPreferenceController::class, 'edit'])
    ->name('profile.notifications');
Route::put('profile/notifications', [\App\Http\Controllers\Admin\NotificationPreferenceController::class, 'update'])
    ->name('profile.notifications.update');

// Polled by alerts-live.js every few seconds per open tab, hence the
// generous but finite throttle.
Route::get('alerts/feed', [AlertController::class, 'feed'])
    ->middleware('throttle:30,1')
    ->name('alerts.feed');

/*
| "Notify me on this device" (Firebase). Ungated like the bell: anybody
| may register their own device, and what it is then sent is decided per
| alert, by the same rule as the bell.
*/
Route::post('devices/fcm', [\App\Http\Controllers\Admin\DeviceTokenController::class, 'storeFcm'])
    ->middleware('throttle:20,1')
    ->name('devices.fcm');

// The installed app's door and its Web Push registration (see public/assets/js/staff-app.js).
Route::get('app', function () {
    return redirect()->route(\App\Support\StaffHome::routeFor(request()->user()));
})->name('app.home');
Route::post('devices/webpush', [\App\Http\Controllers\Admin\DeviceTokenController::class, 'storeWebPush'])
    ->middleware('throttle:20,1')
    ->name('devices.webpush');
Route::delete('devices/webpush', [\App\Http\Controllers\Admin\DeviceTokenController::class, 'destroyWebPush'])
    ->middleware('throttle:20,1')
    ->name('devices.webpush.destroy');
Route::get('alerts', [AlertController::class, 'index'])->name('alerts.index');
Route::put('alerts/read-all', [AlertController::class, 'readAll'])->name('alerts.read-all');
Route::put('alerts/{alert}/read', [AlertController::class, 'read'])
    ->whereNumber('alert')
    ->name('alerts.read');
