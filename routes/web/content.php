<?php

use App\Http\Controllers\Admin\EmailLogController;
use App\Http\Controllers\Admin\EmailTemplateController;
use App\Http\Controllers\Admin\EventController;
use App\Http\Controllers\Admin\FaqController;
use App\Http\Controllers\Admin\ServiceController;
use App\Http\Controllers\Admin\SliderController;
use Illuminate\Support\Facades\Route;

/*
|------------------------------------------------------------------------------
| Services, FAQs, events, site pages and the email log
|------------------------------------------------------------------------------
| Included from routes/web.php inside the signed-in back office group (superadmin prefix, `admin.` names,
| auth + tenant + module middleware). Routes match top to bottom, so web.php requires these files in the
| order the sections used to follow each other - do not reorder them.
*/

/*
| Services and FAQs. Same shape as Categories: every screen answers
| a fragment when asked for one, so both run inside modals and an
| AJAX list.
*/
Route::middleware('permission:content.services.view')->group(function () {
    Route::get('services', [ServiceController::class, 'index'])->name('services.index');
    Route::get('services/{service}', [ServiceController::class, 'show'])
        ->whereNumber('service')
        ->name('services.show');
});

Route::middleware('permission:content.services.create')->group(function () {
    // Registered before the wildcard so "create" is not read as an id.
    Route::get('services/create', [ServiceController::class, 'create'])->name('services.create');
    Route::post('services', [ServiceController::class, 'store'])->name('services.store');
});

Route::middleware('permission:content.services.edit')->group(function () {
    Route::get('services/{service}/edit', [ServiceController::class, 'edit'])->name('services.edit');
    Route::put('services/{service}', [ServiceController::class, 'update'])->name('services.update');
    Route::put('services/{service}/status', [ServiceController::class, 'toggleStatus'])
        ->name('services.status');
    Route::delete('services/{service}/image', [ServiceController::class, 'destroyImage'])
        ->name('services.image.destroy');
});

Route::delete('services/{service}', [ServiceController::class, 'destroy'])
    ->middleware('permission:content.services.delete')
    ->name('services.destroy');

/* Events. */
Route::middleware('permission:content.events.view')->group(function () {
    Route::get('events', [EventController::class, 'index'])->name('events.index');
    Route::get('events/{event}', [EventController::class, 'show'])
        ->whereNumber('event')
        ->name('events.show');
});

Route::middleware('permission:content.events.create')->group(function () {
    // Registered before the wildcard so "create" is not read as an id.
    Route::get('events/create', [EventController::class, 'create'])->name('events.create');
    Route::post('events', [EventController::class, 'store'])->name('events.store');
});

Route::middleware('permission:content.events.edit')->group(function () {
    Route::get('events/{event}/edit', [EventController::class, 'edit'])->name('events.edit');
    Route::put('events/{event}', [EventController::class, 'update'])->name('events.update');
    Route::put('events/{event}/status', [EventController::class, 'toggleStatus'])
        ->name('events.status');
    Route::delete('events/{event}/image', [EventController::class, 'destroyImage'])
        ->name('events.image.destroy');
});

Route::delete('events/{event}', [EventController::class, 'destroy'])
    ->middleware('permission:content.events.delete')
    ->name('events.destroy');

Route::middleware('permission:content.sliders.view')->group(function () {
    Route::get('sliders', [SliderController::class, 'index'])->name('sliders.index');
    Route::get('sliders/{slider}', [SliderController::class, 'show'])
        ->whereNumber('slider')
        ->name('sliders.show');
});

Route::middleware('permission:content.sliders.create')->group(function () {
    // Registered before the wildcard so "create" is not read as an id.
    Route::get('sliders/create', [SliderController::class, 'create'])->name('sliders.create');
    Route::post('sliders', [SliderController::class, 'store'])->name('sliders.store');
    // Duplicate makes a new row, so it belongs to `create`.
    Route::post('sliders/{slider}/duplicate', [SliderController::class, 'duplicate'])
        ->name('sliders.duplicate');
});

Route::middleware('permission:content.sliders.edit')->group(function () {
    Route::get('sliders/{slider}/edit', [SliderController::class, 'edit'])->name('sliders.edit');
    Route::put('sliders/{slider}', [SliderController::class, 'update'])->name('sliders.update');
    Route::put('sliders/{slider}/status', [SliderController::class, 'toggleStatus'])
        ->name('sliders.status');
    Route::delete('sliders/{slider}/media/{slot}', [SliderController::class, 'destroyMedia'])
        ->name('sliders.media.destroy');
});

Route::delete('sliders/{slider}', [SliderController::class, 'destroy'])
    ->middleware('permission:content.sliders.delete')
    ->name('sliders.destroy');

// A restaurant's own storefront is a setting of its shop, so it rides on
// `settings.shops.*` (a Tenant Owner holds it); `content.*` is the
// platform's website and is closed to companies.
Route::middleware('permission:settings.shops.view')->group(function () {
    Route::get('storefront', [\App\Http\Controllers\Admin\StorefrontSettingsController::class, 'edit'])
        ->name('storefront.edit');
});

Route::middleware('permission:settings.shops.edit')->group(function () {
    Route::put('storefront', [\App\Http\Controllers\Admin\StorefrontSettingsController::class, 'update'])
        ->name('storefront.update');
    Route::put('storefront/slides/{slide}', [\App\Http\Controllers\Admin\StorefrontSettingsController::class, 'updateSlide'])
        ->whereNumber('slide')
        ->name('storefront.slides.update');
});

Route::post('storefront/slides', [\App\Http\Controllers\Admin\StorefrontSettingsController::class, 'storeSlide'])
    ->middleware('permission:settings.shops.edit')
    ->name('storefront.slides.store');

Route::delete('storefront/slides/{slide}', [\App\Http\Controllers\Admin\StorefrontSettingsController::class, 'destroySlide'])
    ->whereNumber('slide')
    ->middleware('permission:settings.shops.edit')
    ->name('storefront.slides.destroy');

/*
| Site pages: privacy, terms, refund policy. `settings.pages.*` rather
| than `content.*` so a Tenant Owner, who holds every content right,
| cannot rewrite the platform's legal pages.
*/
Route::middleware('permission:settings.pages.view')->group(function () {
    Route::get('pages', [\App\Http\Controllers\Admin\PageController::class, 'index'])->name('pages.index');
});

Route::middleware('permission:settings.pages.create')->group(function () {
    Route::get('pages/create', [\App\Http\Controllers\Admin\PageController::class, 'create'])->name('pages.create');
    Route::post('pages', [\App\Http\Controllers\Admin\PageController::class, 'store'])->name('pages.store');
});

Route::middleware('permission:settings.pages.edit')->group(function () {
    Route::get('pages/{page}/edit', [\App\Http\Controllers\Admin\PageController::class, 'edit'])
        ->whereNumber('page')->name('pages.edit');
    Route::put('pages/{page}', [\App\Http\Controllers\Admin\PageController::class, 'update'])
        ->whereNumber('page')->name('pages.update');
    Route::put('pages/{page}/status', [\App\Http\Controllers\Admin\PageController::class, 'toggleStatus'])
        ->whereNumber('page')->name('pages.status');
});

Route::delete('pages/{page}', [\App\Http\Controllers\Admin\PageController::class, 'destroy'])
    ->whereNumber('page')
    ->middleware('permission:settings.pages.delete')
    ->name('pages.destroy');

Route::middleware('permission:content.faqs.view')->group(function () {
    Route::get('faqs', [FaqController::class, 'index'])->name('faqs.index');
    Route::get('faqs/{faq}', [FaqController::class, 'show'])
        ->whereNumber('faq')
        ->name('faqs.show');
});

Route::middleware('permission:content.faqs.create')->group(function () {
    Route::get('faqs/create', [FaqController::class, 'create'])->name('faqs.create');
    Route::post('faqs', [FaqController::class, 'store'])->name('faqs.store');
});

Route::middleware('permission:content.faqs.edit')->group(function () {
    Route::get('faqs/{faq}/edit', [FaqController::class, 'edit'])->name('faqs.edit');
    Route::put('faqs/{faq}', [FaqController::class, 'update'])->name('faqs.update');
    Route::put('faqs/{faq}/status', [FaqController::class, 'toggleStatus'])->name('faqs.status');
});

Route::delete('faqs/{faq}', [FaqController::class, 'destroy'])
    ->middleware('permission:content.faqs.delete')
    ->name('faqs.destroy');

/*
| Email delivery log. Read-only apart from pruning: the rows are
| written by the mail listeners, and nothing here should be able to
| rewrite a record of what was sent.
*/
Route::prefix('email')->name('email.')->group(function () {

    /*
    | Email templates. A template is a starting point: using one
    | copies its content into a new campaign, so `use` is gated on
    | the right to create a campaign rather than merely to read a
    | template.
    */
    Route::middleware('permission:email.templates.view')->group(function () {
        Route::get('templates', [EmailTemplateController::class, 'index'])
            ->name('templates.index');
        Route::get('templates/{template}', [EmailTemplateController::class, 'show'])
            ->whereNumber('template')
            ->name('templates.show');
        // Rendered into a sandboxed iframe by the preview modal.
        Route::get('templates/{template}/preview', [EmailTemplateController::class, 'preview'])
            ->whereNumber('template')
            ->name('templates.preview');
        Route::get('templates/{template}/content', [EmailTemplateController::class, 'content'])
            ->whereNumber('template')
            ->name('templates.content');
    });

    Route::middleware('permission:email.templates.create')->group(function () {
        // Registered before the wildcard so "create" is not read as an id.
        Route::get('templates/create', [EmailTemplateController::class, 'create'])
            ->name('templates.create');
        Route::post('templates', [EmailTemplateController::class, 'store'])
            ->name('templates.store');
        // Duplicate makes a new row, so it belongs to `create`.
        Route::post('templates/{template}/duplicate', [EmailTemplateController::class, 'duplicate'])
            ->name('templates.duplicate');
    });

    Route::middleware('permission:email.templates.edit')->group(function () {
        Route::get('templates/{template}/edit', [EmailTemplateController::class, 'edit'])
            ->name('templates.edit');
        Route::put('templates/{template}', [EmailTemplateController::class, 'update'])
            ->name('templates.update');
        Route::put('templates/{template}/status', [EmailTemplateController::class, 'toggleStatus'])
            ->name('templates.status');

        Route::get('templates/{template}/test', [EmailTemplateController::class, 'testForm'])
            ->name('templates.test');
        Route::post('templates/{template}/test', [EmailTemplateController::class, 'sendTest'])
            ->name('templates.test.send');
    });

    Route::delete('templates/{template}', [EmailTemplateController::class, 'destroy'])
        ->middleware('permission:email.templates.delete')
        ->name('templates.destroy');

    Route::middleware('permission:email.logs.view')->group(function () {
        Route::get('logs', [EmailLogController::class, 'index'])->name('logs.index');
        Route::get('logs/{log}', [EmailLogController::class, 'show'])
            ->whereNumber('log')
            ->name('logs.show');
    });

    Route::get('logs/export', [EmailLogController::class, 'export'])
        ->middleware('permission:email.logs.export')
        ->name('logs.export');

    Route::delete('logs', [EmailLogController::class, 'destroy'])
        ->middleware('permission:email.logs.delete')
        ->name('logs.destroy');
});
