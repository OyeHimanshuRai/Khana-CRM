<?php

use App\Http\Controllers\Admin\ApiTokenController;
use App\Http\Controllers\Admin\CampaignController;
use App\Http\Controllers\Admin\CompanySettingController;
use App\Http\Controllers\Admin\FeedbackController;
use App\Http\Controllers\Admin\LoyaltyController;
use App\Http\Controllers\Admin\OnlinePaymentController;
use App\Http\Controllers\Admin\PriceListController;
use App\Http\Controllers\Admin\PrinterController;
use App\Http\Controllers\Admin\ShopController;
use Illuminate\Support\Facades\Route;

/*
|------------------------------------------------------------------------------
| Printers, loyalty, price lists, campaigns, online payments, API tokens, Firebase and branches
|------------------------------------------------------------------------------
| Included from routes/web.php inside the signed-in back office group (superadmin prefix, `admin.` names,
| auth + tenant + module middleware). Routes match top to bottom, so web.php requires these files in the
| order the sections used to follow each other - do not reorder them.
*/

/*
| Printers and devices (§4, §6, §8, §21).
|
| Not module-gated: a printer is a fact about the premises, not a line
| of business. A shop with no dining room still prints bills.
|
| The log is a separate screen rather than a tab, because it is read
| for a different reason - "why did the tandoor never get that ticket"
| - and usually by somebody who is not configuring anything.
*/
/*
| Loyalty and guest feedback (§15, §21).
|
| Module-gated as `customers` through the permission prefix: a counter
| that keeps no customer records has nobody to give points to.
|
| `adjust` is separated from `edit` on purpose - it is the one action
| that creates value out of nothing, and a till operator who could
| grant themselves points is a fraud waiting to be found by an
| accountant.
*/
/*
| Price lists and happy hours (§8, §16).
|
| Every write forgets the price memo - a memo that outlived an edit
| would keep an offer running after somebody switched it off.
*/
Route::middleware('permission:inventory.price_lists.view')->group(function () {
    Route::get('price-lists', [PriceListController::class, 'index'])->name('price-lists.index');
    // Before the wildcard, so "create" is not read as an id.
    Route::get('price-lists/create', [PriceListController::class, 'create'])
        ->middleware('permission:inventory.price_lists.create')
        ->name('price-lists.create');
    Route::get('price-lists/{priceList}/edit', [PriceListController::class, 'edit'])
        ->whereNumber('priceList')
        ->middleware('permission:inventory.price_lists.edit')
        ->name('price-lists.edit');
});

Route::post('price-lists', [PriceListController::class, 'store'])
    ->middleware('permission:inventory.price_lists.create')
    ->name('price-lists.store');

Route::put('price-lists/{priceList}', [PriceListController::class, 'update'])
    ->whereNumber('priceList')
    ->middleware('permission:inventory.price_lists.edit')
    ->name('price-lists.update');

Route::put('price-lists/{priceList}/toggle', [PriceListController::class, 'toggle'])
    ->whereNumber('priceList')
    ->middleware('permission:inventory.price_lists.edit')
    ->name('price-lists.toggle');

Route::delete('price-lists/{priceList}', [PriceListController::class, 'destroy'])
    ->whereNumber('priceList')
    ->middleware('permission:inventory.price_lists.delete')
    ->name('price-lists.destroy');

Route::middleware('permission:crm.loyalty.view')->group(function () {
    Route::get('loyalty', [LoyaltyController::class, 'index'])->name('loyalty.index');
    // Before the wildcard, so "settings" is not read as a customer id.
    Route::get('loyalty/settings', [LoyaltyController::class, 'settings'])->name('loyalty.settings');
    Route::get('loyalty/{customer}', [LoyaltyController::class, 'show'])
        ->whereNumber('customer')
        ->name('loyalty.show');
});

Route::put('loyalty/settings', [LoyaltyController::class, 'save'])
    ->middleware('permission:crm.loyalty.edit')
    ->name('loyalty.save');

Route::post('loyalty/{customer}/adjust', [LoyaltyController::class, 'adjust'])
    ->whereNumber('customer')
    ->middleware('permission:crm.loyalty.adjust')
    ->name('loyalty.adjust');

/*
| Campaigns (§15, §21).
|
| `approve` is what sends, and it is deliberately not `edit`: writing
| a draft costs nothing, and a message that has gone to four hundred
| people cannot be recalled.
*/
Route::middleware('permission:crm.campaigns.view')->group(function () {
    Route::get('campaigns', [CampaignController::class, 'index'])->name('campaigns.index');
    // Before the wildcard, so neither is read as an id.
    Route::get('campaigns/create', [CampaignController::class, 'create'])
        ->middleware('permission:crm.campaigns.create')
        ->name('campaigns.create');
    Route::post('campaigns/preview', [CampaignController::class, 'preview'])->name('campaigns.preview');
    Route::get('campaigns/{campaign}', [CampaignController::class, 'show'])
        ->whereNumber('campaign')
        ->name('campaigns.show');
    Route::get('campaigns/{campaign}/edit', [CampaignController::class, 'edit'])
        ->whereNumber('campaign')
        ->middleware('permission:crm.campaigns.edit')
        ->name('campaigns.edit');
});

Route::post('campaigns', [CampaignController::class, 'store'])
    ->middleware('permission:crm.campaigns.create')
    ->name('campaigns.store');

Route::put('campaigns/{campaign}', [CampaignController::class, 'update'])
    ->whereNumber('campaign')
    ->middleware('permission:crm.campaigns.edit')
    ->name('campaigns.update');

Route::post('campaigns/{campaign}/send', [CampaignController::class, 'send'])
    ->whereNumber('campaign')
    ->middleware('permission:crm.campaigns.approve')
    ->name('campaigns.send');

Route::put('campaigns/{campaign}/cancel', [CampaignController::class, 'cancel'])
    ->whereNumber('campaign')
    ->middleware('permission:crm.campaigns.approve')
    ->name('campaigns.cancel');

Route::delete('campaigns/{campaign}', [CampaignController::class, 'destroy'])
    ->whereNumber('campaign')
    ->middleware('permission:crm.campaigns.delete')
    ->name('campaigns.destroy');

Route::middleware('permission:crm.feedback.view')->group(function () {
    Route::get('feedback', [FeedbackController::class, 'index'])->name('feedback.index');
    Route::get('feedback/{feedback}', [FeedbackController::class, 'show'])
        ->whereNumber('feedback')
        ->name('feedback.show');
});

Route::put('feedback/{feedback}', [FeedbackController::class, 'respond'])
    ->whereNumber('feedback')
    ->middleware('permission:crm.feedback.edit')
    ->name('feedback.respond');

Route::delete('feedback/{feedback}', [FeedbackController::class, 'destroy'])
    ->whereNumber('feedback')
    ->middleware('permission:crm.feedback.delete')
    ->name('feedback.destroy');

/*
| Online payments, refunds and settlement (§4, §11).
|
| Separate from the customer-ledger payment screens: this is the
| gateway's side - what guests paid from their phones, what went back,
| and whether the provider's statement agrees.
|
| The refund is gated on its own right because it sends real money out
| of the restaurant's account.
*/
Route::middleware('permission:finance.online_payments.view')->group(function () {
    Route::get('online-payments', [OnlinePaymentController::class, 'index'])
        ->name('online-payments.index');
    Route::get('online-payments/refunds', [OnlinePaymentController::class, 'refunds'])
        ->name('online-payments.refunds');
    Route::get('online-payments/settlements', [OnlinePaymentController::class, 'settlements'])
        ->name('online-payments.settlements');
    Route::get('online-payments/{intent}/refund', [OnlinePaymentController::class, 'refundForm'])
        ->whereNumber('intent')
        ->name('online-payments.refund-form');
});

/*
| A restaurant's own Razorpay account. The owner-level right to edit the company's own details (a Tenant Owner has
| it, a manager does not); always the signed-in person's own company - see OnlinePaymentSettingsController.
*/
Route::middleware('permission:settings.tenants.edit')->group(function () {
    Route::get('online-payments/settings', [\App\Http\Controllers\Admin\OnlinePaymentSettingsController::class, 'edit'])
        ->name('online-payments.settings');
    Route::put('online-payments/settings', [\App\Http\Controllers\Admin\OnlinePaymentSettingsController::class, 'update'])
        ->name('online-payments.settings.update');
    Route::post('online-payments/settings/verify', [\App\Http\Controllers\Admin\OnlinePaymentSettingsController::class, 'verify'])
        ->middleware('throttle:10,1')
        ->name('online-payments.settings.verify');
});

Route::post('online-payments/{intent}/refund', [OnlinePaymentController::class, 'refund'])
    ->whereNumber('intent')
    ->middleware('permission:finance.online_payments.refund')
    ->name('online-payments.refund');

/*
| API tokens (§2, §21).
|
| Scoped to the caller's own tokens throughout - see
| ApiTokenController - so nobody can revoke a colleague's integration
| by guessing an id.
*/
/*
| Firebase (push notifications). Platform-only: settings.firebase.* is
| in PlatformAbilities, because there is one Firebase project for every
| restaurant on the platform.
*/
Route::get('settings/firebase', [\App\Http\Controllers\Admin\FirebaseSettingController::class, 'edit'])
    ->middleware('permission:settings.firebase.view')
    ->name('settings.firebase');

Route::put('settings/firebase', [\App\Http\Controllers\Admin\FirebaseSettingController::class, 'update'])
    ->middleware('permission:settings.firebase.edit')
    ->name('settings.firebase.update');

Route::post('settings/firebase/test', [\App\Http\Controllers\Admin\FirebaseSettingController::class, 'test'])
    ->middleware(['permission:settings.firebase.edit', 'throttle:6,1'])
    ->name('settings.firebase.test');

Route::get('api-tokens', [ApiTokenController::class, 'index'])
    ->middleware('permission:settings.api_tokens.view')
    ->name('api-tokens.index');

Route::post('api-tokens', [ApiTokenController::class, 'store'])
    ->middleware('permission:settings.api_tokens.create')
    ->name('api-tokens.store');

Route::delete('api-tokens/{token}', [ApiTokenController::class, 'destroy'])
    ->whereNumber('token')
    ->middleware('permission:settings.api_tokens.delete')
    ->name('api-tokens.destroy');

Route::middleware('permission:settings.printers.view')->group(function () {
    Route::get('printers', [PrinterController::class, 'index'])->name('printers.index');
    Route::get('printers/jobs', [PrinterController::class, 'jobs'])->name('printers.jobs');
});

Route::middleware('permission:settings.printers.create')->group(function () {
    // Registered before the wildcard so "create" is not read as an id.
    Route::get('printers/create', [PrinterController::class, 'create'])->name('printers.create');
    Route::post('printers', [PrinterController::class, 'store'])->name('printers.store');
});

Route::middleware('permission:settings.printers.edit')->group(function () {
    Route::get('printers/{printer}/edit', [PrinterController::class, 'edit'])
        ->whereNumber('printer')
        ->name('printers.edit');
    Route::put('printers/{printer}', [PrinterController::class, 'update'])
        ->whereNumber('printer')
        ->name('printers.update');
});

/*
| The test page. `print` rather than `edit`: a cashier should be able
| to check a printer is alive without also being able to re-address
| the tandoor's printer at the far end of the building.
*/
Route::post('printers/{printer}/test', [PrinterController::class, 'test'])
    ->whereNumber('printer')
    ->middleware('permission:settings.printers.print')
    ->name('printers.test');

Route::post('printers/jobs/{job}/retry', [PrinterController::class, 'retry'])
    ->whereNumber('job')
    ->middleware('permission:settings.printers.print')
    ->name('printers.retry');

Route::delete('printers/{printer}', [PrinterController::class, 'destroy'])
    ->whereNumber('printer')
    ->middleware('permission:settings.printers.delete')
    ->name('printers.destroy');

Route::middleware('permission:settings.shops.view')->group(function () {
    Route::get('shops', [ShopController::class, 'index'])->name('shops.index');
    Route::get('shops/{shop}', [ShopController::class, 'show'])
        ->whereNumber('shop')
        ->name('shops.show');
});

Route::middleware('permission:settings.shops.create')->group(function () {
    // Registered before the wildcard so "create" is not read as an id.
    Route::get('shops/create', [ShopController::class, 'create'])->name('shops.create');
    Route::post('shops', [ShopController::class, 'store'])->name('shops.store');
});

Route::middleware('permission:settings.shops.edit')->group(function () {
    Route::get('shops/{shop}/edit', [ShopController::class, 'edit'])->name('shops.edit');
    Route::put('shops/{shop}', [ShopController::class, 'update'])->name('shops.update');
    Route::put('shops/{shop}/status', [ShopController::class, 'toggleStatus'])
        ->name('shops.status');
    Route::delete('shops/{shop}/logo', [ShopController::class, 'destroyLogo'])
        ->name('shops.logo.destroy');
});

Route::delete('shops/{shop}', [ShopController::class, 'destroy'])
    ->middleware('permission:settings.shops.delete')
    ->name('shops.destroy');

Route::get('settings/company', [CompanySettingController::class, 'edit'])
    ->middleware('permission:settings.general.view')
    ->name('settings.company');

Route::middleware('permission:settings.general.edit')->group(function () {
    Route::post('settings/company/mail/test', [CompanySettingController::class, 'sendTestMail'])
        ->middleware('throttle:10,1')
        ->name('settings.company.test-mail');
    Route::put('settings/company/{section}', [CompanySettingController::class, 'update'])
        ->name('settings.company.update');
    Route::delete('settings/company/{section}/file/{key}', [CompanySettingController::class, 'destroyFile'])
        ->name('settings.company.file.destroy');
});
