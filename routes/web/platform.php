<?php

use App\Http\Controllers\Admin\PlanController;
use App\Http\Controllers\Admin\LicenseActivationController;
use App\Http\Controllers\Admin\LicenseController;
use App\Http\Controllers\Admin\SubscriptionController;
use App\Http\Controllers\Admin\TenantController;
use Illuminate\Support\Facades\Route;

/*
|------------------------------------------------------------------------------
| The platform: companies, plans, licences, subscriptions and billing
|------------------------------------------------------------------------------
| Included from routes/web.php inside the signed-in back office group (superadmin prefix, `admin.` names,
| auth + tenant + module middleware). Routes match top to bottom, so web.php requires these files in the
| order the sections used to follow each other - do not reorder them.
*/

/*
| The company master (SRS 10.1).
|
| The permission opens the screen; TenantController decides *whose*
| companies are on it. A tenant owner holding settings.tenants.view
| sees one row - their own - and creating or removing a business is
| refused there as a platform action.
*/
Route::prefix('platform')->name('platform.')->group(function () {
    Route::get('/', [\App\Http\Controllers\Admin\PlatformController::class, 'dashboard'])
        ->middleware('permission:platform.overview.view')
        ->name('dashboard');

    Route::middleware('permission:platform.shops.view')->group(function () {
        Route::get('shops', [\App\Http\Controllers\Admin\PlatformController::class, 'shops'])->name('shops');
        Route::get('shops/{shop}', [\App\Http\Controllers\Admin\PlatformController::class, 'shop'])
            ->whereNumber('shop')
            ->name('shops.show');
    });

    Route::get('shops/export', [\App\Http\Controllers\Admin\PlatformController::class, 'exportShops'])
        ->middleware('permission:platform.shops.export')
        ->name('shops.export');

    Route::get('finance', [\App\Http\Controllers\Admin\PlatformController::class, 'finance'])
        ->middleware('permission:platform.finance.view')
        ->name('finance');
    Route::get('finance/export', [\App\Http\Controllers\Admin\PlatformController::class, 'exportFinance'])
        ->middleware('permission:platform.finance.export')
        ->name('finance.export');
});

Route::middleware('permission:settings.tenants.view')->group(function () {
    Route::get('tenants', [TenantController::class, 'index'])->name('tenants.index');
    Route::get('tenants/{tenant}', [TenantController::class, 'show'])
        ->whereNumber('tenant')
        ->name('tenants.show');
});

Route::post('tenants/{tenant}/impersonate', [\App\Http\Controllers\Admin\ImpersonationController::class, 'start'])
    ->whereNumber('tenant')
    ->middleware('permission:settings.tenants.create')
    ->name('tenants.impersonate');

Route::middleware('permission:settings.tenants.create')->group(function () {
    // Registered before the wildcard so "create" is not read as an id.
    Route::get('tenants/create', [TenantController::class, 'create'])->name('tenants.create');
    Route::post('tenants', [TenantController::class, 'store'])->name('tenants.store');
});

Route::middleware('permission:settings.tenants.edit')->group(function () {
    Route::get('tenants/{tenant}/edit', [TenantController::class, 'edit'])
        ->whereNumber('tenant')
        ->name('tenants.edit');
    Route::put('tenants/{tenant}', [TenantController::class, 'update'])
        ->whereNumber('tenant')
        ->name('tenants.update');
    Route::put('tenants/{tenant}/status', [TenantController::class, 'toggleStatus'])
        ->whereNumber('tenant')
        ->name('tenants.status');
    Route::delete('tenants/{tenant}/logo', [TenantController::class, 'destroyLogo'])
        ->whereNumber('tenant')
        ->name('tenants.logo.destroy');
});

Route::delete('tenants/{tenant}', [TenantController::class, 'destroy'])
    ->whereNumber('tenant')
    ->middleware('permission:settings.tenants.delete')
    ->name('tenants.destroy');

/*
| What the platform sells (§21).
|
| Super Admin's catalogue. Nothing here is shop-scoped or
| tenant-scoped, because a price list belongs to the platform rather
| than to any business on it.
*/
Route::middleware('permission:settings.plans.view')->group(function () {
    Route::get('plans', [PlanController::class, 'index'])->name('plans.index');
    // Every module against every plan. No id, so it cannot be read as one.
    Route::get('plans/modules', [PlanController::class, 'modules'])->name('plans.modules');
    Route::get('plans/{plan}', [PlanController::class, 'show'])
        ->whereNumber('plan')
        ->name('plans.show');
});

Route::middleware('permission:settings.plans.create')->group(function () {
    // Before the wildcard, so "create" is not read as an id.
    Route::get('plans/create', [PlanController::class, 'create'])->name('plans.create');
    Route::post('plans', [PlanController::class, 'store'])->name('plans.store');
});

Route::middleware('permission:settings.plans.edit')->group(function () {
    Route::put('plans/modules', [PlanController::class, 'updateModules'])->name('plans.modules.update');
    Route::get('plans/{plan}/edit', [PlanController::class, 'edit'])
        ->whereNumber('plan')
        ->name('plans.edit');
    Route::put('plans/{plan}', [PlanController::class, 'update'])
        ->whereNumber('plan')
        ->name('plans.update');
    Route::put('plans/{plan}/status', [PlanController::class, 'toggleStatus'])
        ->whereNumber('plan')
        ->name('plans.status');
});

Route::delete('plans/{plan}', [PlanController::class, 'destroy'])
    ->whereNumber('plan')
    ->middleware('permission:settings.plans.delete')
    ->name('plans.destroy');

/*
| Licences.
|
| The customer's own page (`license`, singular) is registered first so
| it is never read as a licence id. Reading the platform's list is
| `settings.licenses.view`; every write is `settings.licenses.edit`,
| and the customer's single write - presenting a key - needs the same
| right as paying for the plan, which only a company owner holds.
*/
Route::middleware('permission:settings.subscriptions.view')->group(function () {
    Route::get('license', [LicenseActivationController::class, 'show'])->name('license.show');
    Route::get('license/status', [LicenseActivationController::class, 'status'])->name('license.status');
});
Route::post('license/request-key', [LicenseActivationController::class, 'requestKey'])
    ->middleware(['permission:settings.subscriptions.pay', 'throttle:10,1'])
    ->name('license.request-key');
Route::post('license/activate', [LicenseActivationController::class, 'activate'])
    ->middleware(['permission:settings.subscriptions.pay', 'throttle:20,1'])
    ->name('license.activate');

// A company's license lives inside the Companies screen: a modal, not a page of its own.
Route::get('tenants/{tenant}/license', [LicenseController::class, 'forTenant'])
    ->whereNumber('tenant')
    ->middleware('permission:settings.licenses.view')
    ->name('tenants.license');
Route::middleware('permission:settings.licenses.edit')->group(function () {
    Route::post('licenses', [LicenseController::class, 'store'])->name('licenses.store');
    Route::post('licenses/{license}/{action}', [LicenseController::class, 'act'])
        ->whereNumber('license')
        ->where('action', '[a-z-]+')
        ->name('licenses.act');
});

/*
| Subscriptions and billing (§4, §21).
|
| One permission opens the screens; the controller decides whose
| businesses are on them. A Tenant Owner holding
| settings.subscriptions.view sees their own company and nobody
| else's - and every write below is gated on `.edit`, which they do
| not hold, because renewing your own subscription is not a feature.
|
| `subscription` (singular) is the restaurant's own screen, and is
| registered before the wildcard so it is not read as a tenant id.
*/
Route::middleware('permission:settings.subscriptions.view')->group(function () {
    Route::get('subscription', [SubscriptionController::class, 'mine'])->name('subscription.mine');
    Route::get('subscription/invoices/{payment}', [\App\Http\Controllers\Admin\BillingController::class, 'invoice'])
        ->whereNumber('payment')
        ->name('subscription.invoice');

    Route::get('subscriptions', [SubscriptionController::class, 'index'])->name('subscriptions.index');
    Route::get('subscriptions/{tenant}', [SubscriptionController::class, 'show'])
        ->whereNumber('tenant')
        ->name('subscriptions.show');
    Route::get('subscriptions/{tenant}/assign', [SubscriptionController::class, 'assign'])
        ->whereNumber('tenant')
        ->name('subscriptions.assign');
    Route::get('subscriptions/{tenant}/payment', [SubscriptionController::class, 'paymentForm'])
        ->whereNumber('tenant')
        ->name('subscriptions.payment');
});

/*
| A business paying for its own plan, online. Not the `edit` right
| above: that one lets a platform operator move a term without
| money changing hands. This one can only buy time with a payment
| the provider has signed for.
*/
Route::middleware('permission:settings.subscriptions.pay')->prefix('subscription')->name('subscription.')->group(function () {
    Route::get('quote', [\App\Http\Controllers\Admin\BillingController::class, 'quote'])
        ->middleware('throttle:30,1')->name('quote');
    Route::post('checkout', [\App\Http\Controllers\Admin\BillingController::class, 'checkout'])
        ->middleware('throttle:10,1')->name('checkout');
    Route::post('verify', [\App\Http\Controllers\Admin\BillingController::class, 'verify'])
        ->middleware('throttle:20,1')->name('verify');
    Route::put('cancel', [\App\Http\Controllers\Admin\BillingController::class, 'cancel'])
        ->middleware('throttle:10,1')->name('cancel');
    Route::put('resume', [\App\Http\Controllers\Admin\BillingController::class, 'resume'])
        ->middleware('throttle:10,1')->name('resume');
    // Where nothing is paid online: ask for the renewal from the billing screen.
    Route::post('renewal-request', [\App\Http\Controllers\Admin\BillingController::class, 'requestRenewal'])
        ->middleware('throttle:5,10')->name('renewal-request');
});

Route::middleware('permission:settings.subscriptions.edit')->group(function () {
    Route::post('subscriptions/{tenant}', [SubscriptionController::class, 'store'])
        ->whereNumber('tenant')
        ->name('subscriptions.store');
    Route::post('subscriptions/{tenant}/payment', [SubscriptionController::class, 'recordPayment'])
        ->whereNumber('tenant')
        ->name('subscriptions.payment.store');
    Route::put('subscriptions/{tenant}/extend-trial', [SubscriptionController::class, 'extendTrial'])
        ->whereNumber('tenant')
        ->middleware('throttle:30,1')
        ->name('subscriptions.extend-trial');
    Route::put('subscriptions/{tenant}/cancel', [SubscriptionController::class, 'cancel'])
        ->whereNumber('tenant')
        ->name('subscriptions.cancel');
    Route::put('subscriptions/{tenant}/extend', [SubscriptionController::class, 'extend'])
        ->whereNumber('tenant')->name('subscriptions.extend');
    Route::put('subscriptions/{tenant}/validity', [SubscriptionController::class, 'validity'])
        ->whereNumber('tenant')->name('subscriptions.validity');
    Route::put('subscriptions/{tenant}/suspend', [SubscriptionController::class, 'suspend'])
        ->whereNumber('tenant')->name('subscriptions.suspend');
    Route::put('subscriptions/{tenant}/reactivate', [SubscriptionController::class, 'reactivate'])
        ->whereNumber('tenant')->name('subscriptions.reactivate');
    Route::put('subscriptions/{tenant}/resume', [SubscriptionController::class, 'resume'])
        ->whereNumber('tenant')
        ->name('subscriptions.resume');
});
