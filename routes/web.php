<?php

use App\Http\Controllers\Admin\LoginController;
use App\Http\Controllers\Admin\PasswordSetupController;
use App\Http\Controllers\PaymentWebhookController;
use App\Http\Controllers\TableFeedbackController;
use App\Http\Controllers\DemoRequestController;
use App\Http\Controllers\LandingController;
use App\Http\Controllers\TableManifestController;
use App\Http\Controllers\TableOrderController;
use App\Http\Controllers\TablePaymentController;
use App\Http\Controllers\TableReceiptController;
use App\Http\Controllers\TableVerifyController;
use App\Http\Controllers\TableScanController;
use Illuminate\Support\Facades\Route;

/*
| The public landing page.
|
| Was Laravel's stock welcome view. It is now a rendering of the admin panel's
| Content section - sliders, services, the menu, collections, events, blog,
| Instagram and FAQs - with the name, logo, address, hours and social links
| coming from Company Settings.
|
| Deliberately outside every auth and tenant middleware: nobody is signed in
| when a guest opens the front page. See App\Http\Controllers\LandingController
| for why that is safe, and for the one model it must not read because of it.
*/
Route::get('/', LandingController::class)->name('landing');

// What a search engine asks for first.
Route::get('robots.txt', [\App\Http\Controllers\SeoController::class, 'robots'])->name('seo.robots');
Route::get('sitemap.xml', [\App\Http\Controllers\SeoController::class, 'sitemap'])->name('seo.sitemap');

// The price list and the demo form each have a page of their own, rather than
// a #section of the landing page.
Route::get('pricing', \App\Http\Controllers\PricingController::class)->name('pricing');
Route::get('contact-support', \App\Http\Controllers\DemoPageController::class)->name('demo');
// The page used to live at /demo: old links, bookmarks and search results still land on it.
Route::get('demo', fn () => redirect()->route('demo', [], 301));
Route::get('how-it-works', [LandingController::class, 'section'])->defaults('section', 'how-it-works')
    ->name('landing.how');
Route::get('features', [LandingController::class, 'section'])->defaults('section', 'features')
    ->name('landing.features');
Route::get('billing', [LandingController::class, 'section'])->defaults('section', 'billing')
    ->name('landing.billing');
Route::get('faq', [LandingController::class, 'section'])->defaults('section', 'faq')
    ->name('landing.faq');

// Self-service sign-up: pick a plan, create a business, start the trial.
// "Login as owner", the restaurant's end: the Super Admin's one-time link signs
// the owner in on this side. See ImpersonationController.
Route::get('impersonate/accept/{token}', [\App\Http\Controllers\Admin\ImpersonationController::class, 'accept'])
    ->where('token', '[A-Za-z0-9]{64}')
    ->middleware('throttle:20,1')
    ->name('impersonate.accept');

// The lists behind the sign-up form's Country > State > City dropdowns.
Route::prefix('geo')->name('geo.')->middleware(['ip.allowed', 'throttle:geo-lists'])->group(function () {
    Route::get('countries', [\App\Http\Controllers\GeoController::class, 'countries'])->name('countries');
    Route::get('countries/{country}/states', [\App\Http\Controllers\GeoController::class, 'states'])
        ->whereNumber('country')->name('states');
    Route::get('states/{state}/cities', [\App\Http\Controllers\GeoController::class, 'cities'])
        ->whereNumber('state')->name('cities');
});

Route::middleware(['guest', 'ip.allowed'])->group(function () {
    Route::get('register', [\App\Http\Controllers\RegisterController::class, 'create'])->name('register');
    Route::post('register', [\App\Http\Controllers\RegisterController::class, 'store'])
        ->middleware('throttle:20,10')
        ->name('register.store');

    // The one-time code that confirms the email address before the form can be submitted.
    Route::post('register/otp/send', [\App\Http\Controllers\SignupOtpController::class, 'send'])
        ->middleware('throttle:signup-otp-send')
        ->name('register.otp.send');
    Route::post('register/otp/verify', [\App\Http\Controllers\SignupOtpController::class, 'verify'])
        ->middleware('throttle:signup-otp-verify')
        ->name('register.otp.verify');
});

/*
| The restaurants' sign-in: every owner and member of staff who works in a
| restaurant on the platform. /admin/login is the platform owner's alone -
| same accounts, same back office, a separate door; see
| LoginRequest::authenticate(). A restaurant's guests sign in on its own
| storefront at /shop/{slug}/login, on the `customer` guard.
*/
Route::middleware(['guest', 'ip.allowed'])->group(function () {
    Route::get('login', [LoginController::class, 'restaurant'])->name('login');
    Route::post('login', [LoginController::class, 'storeRestaurant'])->name('login.store');

    /*
    | Forgot password, for anybody who signs in here or at /admin/login. The
    | link goes to the address on the account; see PasswordResetController.
    */
    Route::get('forgot-password', [\App\Http\Controllers\PasswordResetController::class, 'request'])->name('password.request');
    Route::post('forgot-password', [\App\Http\Controllers\PasswordResetController::class, 'email'])
        ->middleware('throttle:5,10')
        ->name('password.email');
    Route::get('reset-password/{token}', [\App\Http\Controllers\PasswordResetController::class, 'edit'])->name('password.reset');
    Route::post('reset-password', [\App\Http\Controllers\PasswordResetController::class, 'update'])
        ->middleware('throttle:10,10')
        ->name('password.update');
});

// Policy and info pages edited under Site Pages in the admin.
Route::get('p/{slug}', [\App\Http\Controllers\PageController::class, 'show'])
    ->where('slug', '[a-z0-9-]+')
    ->middleware('throttle:120,1')
    ->name('page.show');

/*
| "Book a demo" (SS19).
|
| The only public write on this site outside the table-QR flow, so it is rate
| limited: six posts an hour from one IP is far more than any honest visitor
| needs and far less than a script wants. The honeypot inside the controller is
| the cheaper first line; this is what stops whatever ignores it.
*/
// The one-time code that confirms the email on a "Contact support" request.
Route::post('contact-support/otp/send', [\App\Http\Controllers\DemoOtpController::class, 'send'])
    ->middleware(['ip.allowed', 'throttle:demo-otp-send'])->name('demo.otp.send');
Route::post('contact-support/otp/verify', [\App\Http\Controllers\DemoOtpController::class, 'verify'])
    ->middleware(['ip.allowed', 'throttle:demo-otp-verify'])->name('demo.otp.verify');

Route::post('contact-support', [DemoRequestController::class, 'store'])
    ->middleware('throttle:6,60')
    ->name('demo-request.store');

// The old addresses of the same three endpoints: a page opened before the change still posts to them.
Route::post('demo/otp/send', [\App\Http\Controllers\DemoOtpController::class, 'send'])->middleware(['ip.allowed', 'throttle:demo-otp-send']);
Route::post('demo/otp/verify', [\App\Http\Controllers\DemoOtpController::class, 'verify'])->middleware(['ip.allowed', 'throttle:demo-otp-verify']);
Route::post('demo-request', [DemoRequestController::class, 'store'])->middleware('throttle:6,60');
use Illuminate\Support\Facades\Artisan;
/*
| Maintenance shortcut: clear caches and re-link storage.
|
| Was public, which let any visitor wipe the cache on demand. Now it needs a
| signed-in Super Admin, and failures are logged rather than echoed back.
*/
// Opening the address only shows a button. Anything that changes the server is a POST, so a link in an
// e-mail or an image on another site cannot clear the caches for a Super Admin who merely visited it.
Route::get('/clear-all', function () {
    abort_unless(auth()->user()?->isSuperAdmin(), 403);

    return response(
        '<!doctype html><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">'
        .'<title>Clear caches</title>'
        .'<body style="font-family:system-ui,sans-serif;max-width:420px;margin:12vh auto;padding:0 20px">'
        .'<h1 style="font-size:22px">Clear caches?</h1>'
        .'<p>Clears the config, route, view, event and application caches and re-links storage. The site keeps running; the next request after this rebuilds them.</p>'
        .'<form method="POST" action="'.e(route('maintenance.clear-all.run')).'">'.csrf_field()
        .'<button type="submit" style="font:inherit;padding:10px 20px;border:0;border-radius:6px;background:#c2410c;color:#fff;cursor:pointer">Clear now</button></form>'
    );
})->middleware(['auth', 'throttle:6,1'])->name('maintenance.clear-all');

Route::post('/clear-all', function () {
    abort_unless(auth()->user()?->isSuperAdmin(), 403);

    try {
        foreach (['config:clear', 'cache:clear', 'route:clear', 'view:clear', 'event:clear', 'optimize:clear', 'storage:link'] as $command) {
            Artisan::call($command);
        }

        return response()->json(['status' => true, 'message' => 'All cache cleared and storage linked successfully!']);
    } catch (\Throwable $e) {
        report($e);

        return response()->json(['status' => false, 'message' => 'Cache clear failed. Check the application log.'], 500);
    }
})->middleware(['auth', 'throttle:6,1'])->name('maintenance.clear-all.run');
/*
| The link in a sign-up's welcome email. Signed and short-lived instead of
| behind a sign-in, so it works from the inbox on whatever device opened it.
*/
// The sign-in page's "send the link again": asks for the password too, so an
// address cannot be mailed at by a stranger. Public (nobody is signed in yet).
Route::post('email/resend', [\App\Http\Controllers\Admin\EmailVerificationController::class, 'resend'])
    ->middleware(['ip.allowed', 'throttle:3,10'])
    ->name('verification.resend');

Route::get('email/verify/{id}/{hash}', [\App\Http\Controllers\Admin\EmailVerificationController::class, 'verify'])
    ->whereNumber('id')
    ->middleware(['signed', 'throttle:6,1'])
    ->name('verification.verify');

/*
|--------------------------------------------------------------------------
| Table QR landing (public)
|--------------------------------------------------------------------------
|
| What a phone opens when it scans the sticker on a table (§3.3 - §3.7).
|
| Unauthenticated and outside every tenant scope, because there is nobody
| signed in when a guest scans - the token identifies the branch by itself.
|
| Short path on purpose. The URL is encoded into a QR that gets printed at
| 25mm on a sticker; every character is another module in the grid, and a
| denser grid is what actually fails on a cheap camera in a dim dining room.
|
| Throttled, because it is reachable by anyone with a camera and it writes:
| a scan opens a session. Generous enough that a table of six all scanning at
| once is fine, tight enough that a script cannot open ten thousand sittings.
*/
Route::get('t/{token}', [TableScanController::class, 'scan'])
    ->where('token', '[A-Za-z0-9]{32}')
    ->middleware('throttle:guest-scan')
    ->name('table.scan');

/*
| The page the guest sits on. Takes no parameter: the session lives in their
| own cookie, so a screenshot of this URL in a group chat is worth nothing.
*/
Route::get('t', [TableScanController::class, 'show'])->name('table.show');

/*
| The cart and the order (§3.5 - §3.10).
|
| Every one of these resolves the sitting from the guest's own cookie. None
| takes a table or session id from the request: a field a phone can edit would
| let anybody in the room order onto anybody else's bill.
|
| Throttled together with the scan, and more tightly on the write that creates
| work in a kitchen.
*/
Route::get('t/cart', [TableOrderController::class, 'cart'])->name('table.cart');
Route::get('t/orders', [TableOrderController::class, 'orders'])->name('table.orders');

// Asked every few seconds by table-live.js on "Your orders". Read-only, and
// from the guest's own session cookie.
Route::get('t/orders/live', [TableOrderController::class, 'live'])
    ->middleware('throttle:guest-live')
    ->name('table.orders.live');

Route::middleware('throttle:guest-cart')->group(function () {
    Route::post('t/cart', [TableOrderController::class, 'add'])->name('table.cart.add');
    Route::put('t/cart/{item}', [TableOrderController::class, 'update'])
        ->whereNumber('item')
        ->name('table.cart.update');
    Route::delete('t/cart/{item}', [TableOrderController::class, 'remove'])
        ->whereNumber('item')
        ->name('table.cart.remove');
});

/*
| Sending the cart. Tighter, because each one puts a ticket on a kitchen
| screen and a stuck finger should not put twenty there.
*/
Route::post('t/order', [TableOrderController::class, 'place'])
    ->middleware(['throttle:guest-order', 'idempotent'])
    ->name('table.order.place');

/*
| The optional OTP step (§3.8).
|
| `send` is the tightest throttle on the guest journey, and it is the only one
| here where the cost of abuse lands on somebody else: every request is a text
| message the restaurant pays for, aimed at a number the sender chooses. Five
| a minute is generous for a person and useless for anybody else.
|
| OtpService throttles again per number, from the database rather than a cache,
| so a resend limit survives a deploy - see its comments.
|
| `confirm` is looser: a guest fumbling a six-digit code on a phone in a noisy
| restaurant is the normal case, and the attempt limit on the code itself is
| what actually stops guessing.
*/
Route::post('t/verify/send', [TableVerifyController::class, 'send'])
    ->middleware('throttle:guest-otp-send')
    ->name('table.verify.send');

Route::post('t/verify', [TableVerifyController::class, 'confirm'])
    ->middleware('throttle:guest-otp')
    ->name('table.verify.confirm');

Route::get('t/verify', [TableVerifyController::class, 'show'])->name('table.verify');

/*
| Paying from the table (§11).
|
| Throttled harder than the cart: opening a provider order costs an API call
| and leaves a row in their dashboard, and a stuck finger should not leave
| forty. The confirm is looser because a guest whose network dropped mid-
| payment will legitimately retry it.
|
| Neither takes a session id from the request - the sitting comes from the
| guest's own cookie, the same rule the rest of this flow follows.
*/
Route::middleware('throttle:guest-pay')->group(function () {
    Route::post('t/pay', [TablePaymentController::class, 'start'])->name('table.pay.start');
});

Route::post('t/pay/confirm', [TablePaymentController::class, 'confirm'])
    ->middleware('throttle:guest-pay-confirm')
    ->name('table.pay.confirm');

// The guest's browser reporting that the checkout failed, so the attempt is
// recorded as failed and Retry Payment opens a fresh one.
// A guest raising a hand: "Call a waiter" / "Ask for the bill". Alerts the staff; see TableCallController.
Route::post('t/call', [\App\Http\Controllers\TableCallController::class, 'store'])
    ->middleware('throttle:guest-call')
    ->name('table.call');

Route::post('t/pay/failed', [TablePaymentController::class, 'failed'])
    ->middleware('throttle:guest-pay-confirm')
    ->name('table.pay.failed');

/*
| The receipt: what opens the moment the table has paid, on the same phone.
| From the guest's own cookie like everything else here - no id in the URL.
*/
Route::middleware('throttle:guest-live')->group(function () {
    Route::get('t/receipt', [TableReceiptController::class, 'show'])->name('table.receipt');
    Route::get('t/receipt/download', [TableReceiptController::class, 'download'])->name('table.receipt.download');
});

/*
| The provider's webhook (§11).
|
| Outside every group on purpose: no session, no CSRF, no shop context and no
| authentication. The only thing between this URL and the internet is the
| signature, which the gateway checks before it reads anything else.
|
| Throttled generously rather than not at all - a provider retrying a backlog
| is normal, and a provider hammering us is not something to find out about
| by falling over.
*/
Route::post('payments/webhook', PaymentWebhookController::class)
    ->middleware('throttle:120,1')
    ->name('payments.webhook');

/*
| The same URL in a browser.
|
| "Is this URL live" is the first thing anybody does after copying it into a
| provider's dashboard, and a 405 exception page is a frightening answer to a
| reasonable question. It says in words that the route exists and that only a
| signed POST does anything - and nothing else, because there is nothing here
| worth telling a stranger.
*/
Route::get('payments/webhook', [PaymentWebhookController::class, 'show'])
    ->middleware('throttle:30,1')
    ->name('payments.webhook.check');

// Restaurants paying the platform for a plan. Separate secret, separate table.
Route::post('billing/webhook', \App\Http\Controllers\BillingWebhookController::class)
    ->middleware('throttle:120,1')
    ->name('billing.webhook');

/*
| How it was (§15).
|
| Reachable after the bill on purpose - most people rate a meal on the
| pavement outside, not at the table. The sitting comes from the guest's own
| cookie, and a closed sitting is still theirs.
|
| Throttled modestly: one guest changing their mind twice is normal, and the
| unique index on the sitting means volume buys an attacker nothing anyway.
*/
/*
| Installing the menu (§14).
|
| Generated rather than a static file, because the manifest is where branding
| has to be literal - the name on the home screen and the colour behind the
| splash both come from it. See TableManifestController.
*/
Route::get('t/manifest.json', TableManifestController::class)->name('table.manifest');

/*
| The staff app (PWA): its manifest and the page a phone shows with no connection.
| Public, like the guest menu's - see StaffManifestController. The service worker is
| the same public/sw.js the guest menu uses, so the two never replace each other.
*/
Route::get('app.webmanifest', \App\Http\Controllers\StaffManifestController::class)->name('staff.manifest');
Route::get('offline', fn () => response()->view('offline'))->name('offline');

// The owner's phone app: a page that signs in through the API (/api/v1, routes/api.php) and draws the day.
Route::get('owner-app', fn () => response()->view('owner.app')->header('Cache-Control', 'no-cache'))->name('owner.app');
Route::get('owner-app.webmanifest', \App\Http\Controllers\OwnerManifestController::class)->name('owner.manifest');
// Vouches for the Android apps (mobile/) so Chrome hides its address bar inside them - see config/mobile.php.
Route::get('.well-known/assetlinks.json', function () {
    return response()->json(collect(config('mobile.packages'))->map(fn (string $package) => [
        'relation' => ['delegate_permission/common.handle_all_urls'],
        'target' => [
            'namespace' => 'android_app',
            'package_name' => $package,
            'sha256_cert_fingerprints' => config('mobile.fingerprints'),
        ],
    ])->values()->all())->setPublic()->setMaxAge(3600);
})->name('assetlinks');
Route::get('app-icon/{size}.png', \App\Http\Controllers\StaffIconController::class)->whereNumber('size')->name('staff.icon');

Route::get('t/feedback', [TableFeedbackController::class, 'show'])->name('table.feedback');

Route::post('t/feedback', [TableFeedbackController::class, 'store'])
    ->middleware('throttle:guest-feedback')
    ->name('table.feedback.store');

Route::get('t/code-replaced', [TableScanController::class, 'retired'])->name('table.retired');
Route::get('t/not-serving', [TableScanController::class, 'closed'])->name('table.closed');
Route::get('t/session-ended', [TableScanController::class, 'expired'])->name('table.expired');

Route::prefix('superadmin')->name('admin.')->group(function () {

    // ip.allowed sits outside the controller so a globally blocked address
    // cannot use the form to probe which emails exist.
    Route::middleware(['guest', 'ip.allowed'])->group(function () {
        Route::get('login', [LoginController::class, 'create'])->name('login');
        Route::post('login', [LoginController::class, 'store'])->name('login.store');

        /*
        | The "set your password" link from the welcome email.
        |
        | Throttled: the token is the only secret, so the submit endpoint is
        | the one place someone could grind at it.
        */
        Route::get('password/set/{token}', [PasswordSetupController::class, 'edit'])
            ->name('password.set');
        Route::post('password/set', [PasswordSetupController::class, 'update'])
            ->middleware('throttle:10,1')
            ->name('password.set.store');
    });

    /*
    | The authenticated admin app.
    |
    | Four gates, in this order, and each answers a different question:
    |
    |   auth           is anybody signed in?
    |   admin          is this a back-office account at all?
    |   tenant.active  is their company still trading? A suspended tenant's
    |                  staff are signed out here rather than allowed to keep
    |                  working while the account is in dispute.
    |   module         does this branch run the line of business this route
    |                  belongs to? Derived from the route's own `permission:`
    |                  middleware, so it cannot drift from it.
    |
    | The permission itself is checked per route, below.
    */
    // The way back from "login as owner". Only `auth`, so it still works when
    // the company has been suspended or the owner must change a password.
    Route::post('impersonate/stop', [\App\Http\Controllers\Admin\ImpersonationController::class, 'stop'])
        ->middleware('auth')
        ->name('impersonate.stop');

    Route::middleware(['auth', 'admin', 'password.strong', 'tenant.active', 'shop.subscribed', 'module', 'fragment.page'])->group(function () {
        require __DIR__.'/web/core.php';

        require __DIR__.'/web/dining.php';

        require __DIR__.'/web/kitchen.php';

        require __DIR__.'/web/floor.php';

        require __DIR__.'/web/platform.php';

        require __DIR__.'/web/settings.php';

        require __DIR__.'/web/catalogue.php';

        require __DIR__.'/web/sales.php';

        require __DIR__.'/web/finance.php';

        require __DIR__.'/web/stock.php';

        require __DIR__.'/web/content.php';

        require __DIR__.'/web/reports.php';
    });
});
