<?php

use App\Http\Controllers\Admin\ActivityLogController;
use App\Http\Controllers\Admin\ReportController;
use App\Http\Controllers\Admin\RoleController;
use App\Http\Controllers\Admin\DemoRequestController as AdminDemoRequestController;
use App\Http\Controllers\Admin\IntegrationController;
use App\Http\Controllers\Admin\LandingStatController;
use App\Http\Controllers\Admin\OutletTypeController;
use App\Http\Controllers\Admin\ShowcaseController;
use App\Http\Controllers\Admin\SupportTicketController;
use App\Http\Controllers\Admin\TestimonialController;
use App\Http\Controllers\Admin\SystemHealthController;
use App\Http\Controllers\Admin\UserController;
use App\Http\Controllers\Admin\UserSecurityController;
use Illuminate\Support\Facades\Route;

/*
|------------------------------------------------------------------------------
| Reports, users security, landing content, demo requests, system health, support and messages
|------------------------------------------------------------------------------
| Included from routes/web.php inside the signed-in back office group (superadmin prefix, `admin.` names,
| auth + tenant + module middleware). Routes match top to bottom, so web.php requires these files in the
| order the sections used to follow each other - do not reorder them.
*/

/*
| Reports.
|
| One controller for all of them - they share the date range, the
| shop scope, the export shape and the permission pattern, and each
| report declares what it is once in ReportController::REPORTS. The
| per-report permission is checked inside, because the route cannot
| know which one it is until it reads the parameter.
*/
Route::get('reports', [ReportController::class, 'index'])->name('reports.index');

/*
| The Tally file. Registered before the {report} wildcard, which would
| otherwise read "tally" as the name of a report.
*/
Route::get('reports/tally', [\App\Http\Controllers\Admin\TallyExportController::class, 'index'])
    ->middleware('permission:reports.tally_export.view')
    ->name('reports.tally');

Route::get('reports/tally/download', [\App\Http\Controllers\Admin\TallyExportController::class, 'download'])
    ->middleware(['permission:reports.tally_export.download', 'throttle:10,1'])
    ->name('reports.tally.download');

Route::get('reports/{report}/export', [ReportController::class, 'export'])
    ->where('report', '[a-z\-]+')
    ->name('reports.export');

Route::get('reports/{report}', [ReportController::class, 'show'])
    ->where('report', '[a-z\-]+')
    ->name('reports.show');

Route::middleware('permission:settings.roles.view')->group(function () {
    Route::get('roles', [RoleController::class, 'index'])->name('roles.index');
    Route::get('roles/{role}/edit', [RoleController::class, 'edit'])->name('roles.edit');
});

Route::middleware('permission:settings.roles.create')->group(function () {
    Route::get('roles/create', [RoleController::class, 'create'])->name('roles.create');
    Route::post('roles', [RoleController::class, 'store'])->name('roles.store');
    Route::post('roles/{role}/clone', [RoleController::class, 'clone'])->name('roles.clone');
});

Route::middleware('permission:settings.roles.edit')->group(function () {
    Route::put('roles/{role}', [RoleController::class, 'update'])->name('roles.update');
    Route::post('roles/{role}/permissions', [RoleController::class, 'sync'])->name('roles.permissions');
});

Route::delete('roles/{role}', [RoleController::class, 'destroy'])
    ->middleware('permission:settings.roles.delete')
    ->name('roles.destroy');

Route::middleware('permission:settings.users.view')->group(function () {
    Route::get('users', [UserController::class, 'index'])->name('users.index');
    Route::get('users/{user}/edit', [UserController::class, 'edit'])->name('users.edit');
});

Route::get('users/export', [UserController::class, 'export'])
    ->middleware('permission:settings.users.export')
    ->name('users.export');

Route::middleware('permission:settings.users.create')->group(function () {
    Route::get('users/create', [UserController::class, 'create'])->name('users.create');
    Route::post('users', [UserController::class, 'store'])->name('users.store');
});

Route::middleware('permission:settings.users.edit')->group(function () {
    Route::put('users/{user}', [UserController::class, 'update'])->name('users.update');
    Route::post('users/{user}/permissions', [UserController::class, 'syncPermissions'])
        ->name('users.permissions');
    // Fresh link when the first email bounced or the old one expired.
    Route::post('users/{user}/welcome', [UserController::class, 'resendWelcome'])
        ->name('users.welcome');
});

/*
| Security side of a user. Split from the CRUD permissions above:
| seeing where someone is signed in, and ending it, is a different
| responsibility from editing their name.
*/
Route::middleware('permission:settings.sessions.view')->group(function () {
    Route::get('users/{user}/security', [UserSecurityController::class, 'show'])
        ->name('users.security');
});

Route::put('users/{user}/status', [UserSecurityController::class, 'toggleStatus'])
    ->middleware('permission:settings.sessions.edit')
    ->name('users.status');

Route::middleware('permission:settings.sessions.delete')->group(function () {
    Route::delete('users/{user}/sessions/{session}', [UserSecurityController::class, 'destroySession'])
        ->name('users.sessions.destroy');
    Route::delete('users/{user}/sessions', [UserSecurityController::class, 'destroyAllSessions'])
        ->name('users.sessions.destroy-all');
    Route::post('users/{user}/blocked-ips', [UserSecurityController::class, 'blockIp'])
        ->name('users.ips.block');
    Route::delete('users/{user}/blocked-ips/{block}', [UserSecurityController::class, 'unblockIp'])
        ->name('users.ips.unblock');
});

Route::middleware('permission:settings.users.delete')->group(function () {
    // Registered before the wildcard so "bulk" is not read as an id.
    Route::delete('users/bulk', [UserController::class, 'bulkDestroy'])->name('users.bulk-destroy');
    Route::delete('users/{user}', [UserController::class, 'destroy'])->name('users.destroy');
});

Route::get('activity', [ActivityLogController::class, 'index'])
    ->middleware('permission:settings.activity_logs.view')
    ->name('activity.index');

Route::get('activity/export', [ActivityLogController::class, 'export'])
    ->middleware('permission:settings.activity_logs.export')
    ->name('activity.export');

Route::delete('activity', [ActivityLogController::class, 'destroy'])
    ->middleware('permission:settings.activity_logs.delete')
    ->name('activity.destroy');

/*
| The landing page's content (§19).
|
| Five lists that all behave identically - see
| Admin\LandingContentController - so they are registered from one
| table rather than five near-identical blocks. Each entry is
| [segment, controller, permission-suffix, has-image].
|
| `{id}` is a plain integer rather than a bound model: the shared
| controller does not know which class it is resolving, so it looks the
| row up itself.
*/
$landing = [
    ['testimonials', TestimonialController::class, 'testimonials', true],
    ['outlet-types', OutletTypeController::class, 'outlet_types', false],
    ['integrations', IntegrationController::class, 'integrations', true],
    ['showcases', ShowcaseController::class, 'showcases', true],
    ['landing-stats', LandingStatController::class, 'stats', false],
];

foreach ($landing as [$segment, $controller, $perm, $hasImage]) {
    Route::prefix($segment)->name($segment.'.')->group(function () use ($controller, $perm, $hasImage) {
        Route::get('/', [$controller, 'index'])
            ->middleware("permission:content.{$perm}.view")->name('index');

        Route::middleware("permission:content.{$perm}.create")->group(function () use ($controller) {
            // Before the wildcard, or "create" is read as an id.
            Route::get('create', [$controller, 'create'])->name('create');
            Route::post('/', [$controller, 'store'])->name('store');
        });

        Route::middleware("permission:content.{$perm}.edit")->group(function () use ($controller, $hasImage) {
            Route::get('{id}/edit', [$controller, 'edit'])->whereNumber('id')->name('edit');
            Route::put('{id}', [$controller, 'update'])->whereNumber('id')->name('update');
            Route::put('{id}/status', [$controller, 'toggleStatus'])->whereNumber('id')->name('status');

            if ($hasImage) {
                Route::delete('{id}/image', [$controller, 'destroyImage'])
                    ->whereNumber('id')->name('image.destroy');
            }
        });

        Route::delete('{id}', [$controller, 'destroy'])
            ->whereNumber('id')
            ->middleware("permission:content.{$perm}.delete")
            ->name('destroy');
    });
}

/*
| Demo requests (§19).
|
| No create route: these arrive from the public form at
| `demo-request.store`. Nobody types a lead in by hand.
*/
Route::prefix('demo-requests')->name('demo-requests.')->group(function () {
    Route::middleware('permission:content.demo_requests.view')->group(function () {
        Route::get('/', [AdminDemoRequestController::class, 'index'])->name('index');

        Route::get('export', [AdminDemoRequestController::class, 'export'])
            ->middleware('permission:content.demo_requests.export')
            ->name('export');

        Route::get('{demoRequest}', [AdminDemoRequestController::class, 'show'])
            ->whereNumber('demoRequest')->name('show');
    });

    Route::put('{demoRequest}', [AdminDemoRequestController::class, 'update'])
        ->whereNumber('demoRequest')
        ->middleware('permission:content.demo_requests.edit')
        ->name('update');

    Route::delete('{demoRequest}', [AdminDemoRequestController::class, 'destroy'])
        ->whereNumber('demoRequest')
        ->middleware('permission:content.demo_requests.delete')
        ->name('destroy');
});

/*
| System health (§17).
|
| Reading is one right; acting is three more. Retrying a failed job
| re-runs whatever it was - a payment webhook, a campaign send - so it
| cannot ride along with "may open the screen", and discarding one
| destroys the only record of what went wrong.
*/
Route::prefix('health')->name('health.')->group(function () {
    Route::get('/', [SystemHealthController::class, 'index'])
        ->middleware('permission:settings.health.view')
        ->name('index');

    Route::post('backup', [SystemHealthController::class, 'backup'])
        ->middleware('permission:settings.health.create')
        ->name('backup');

    Route::middleware('permission:settings.health.edit')->group(function () {
        Route::post('jobs/retry', [SystemHealthController::class, 'retry'])->name('jobs.retry');
        Route::post('jobs/retry-all', [SystemHealthController::class, 'retryAll'])->name('jobs.retry-all');
    });

    Route::delete('jobs', [SystemHealthController::class, 'discard'])
        ->middleware('permission:settings.health.delete')
        ->name('jobs.discard');
});

/*
| The support desk (§2).
|
| Two audiences on one set of routes - a restaurant raising a ticket
| and the platform staff answering it. The `view` right is enough to
| reach every screen here, because the *scope* of what a person sees is
| decided by SupportTicket::scopeVisibleTo() rather than by the route:
| without `support.tickets.manage` the same URL returns only their own
| company's tickets, and a ticket belonging to anybody else 404s.
|
| That is deliberate and it is the reason these are not two route
| groups. Splitting them would have put the tenant boundary in the
| router, where it would have to be repeated on every action and would
| be missing from the one somebody adds next year. It lives in the
| model instead, and the router only asks the cheaper question.
*/
/*
| Direct messages. Participation, not the permission, decides what a
| thread shows: MessageController looks every conversation up through
| the caller's own threads.
*/
Route::prefix('messages')->name('messages.')->group(function () {
    Route::middleware('permission:messages.chat.view')->group(function () {
        Route::get('/', [\App\Http\Controllers\Admin\MessageController::class, 'index'])->name('index');
        Route::get('conversations', [\App\Http\Controllers\Admin\MessageController::class, 'conversations'])
            ->middleware('throttle:120,1')->name('conversations');
        Route::get('contacts', [\App\Http\Controllers\Admin\MessageController::class, 'contacts'])
            ->middleware('throttle:60,1')->name('contacts');
        Route::get('unread', [\App\Http\Controllers\Admin\MessageController::class, 'unread'])
            ->middleware('throttle:120,1')->name('unread');
        Route::get('conversations/{conversation}', [\App\Http\Controllers\Admin\MessageController::class, 'show'])
            ->whereNumber('conversation')->middleware('throttle:240,1')->name('show');
    });
    Route::middleware('permission:messages.chat.create')->group(function () {
        Route::post('conversations', [\App\Http\Controllers\Admin\MessageController::class, 'start'])
            ->middleware('throttle:30,1')->name('start');
        Route::post('conversations/{conversation}/messages', [\App\Http\Controllers\Admin\MessageController::class, 'send'])
            ->whereNumber('conversation')->middleware('throttle:60,1')->name('send');
    });
});

Route::prefix('support')->name('support.')->group(function () {
    Route::middleware('permission:support.tickets.view')->group(function () {
        Route::get('/', [SupportTicketController::class, 'index'])->name('index');

        // Before the wildcard, or "export" is read as a ticket id.
        Route::get('export', [SupportTicketController::class, 'export'])
            ->middleware('permission:support.tickets.export')
            ->name('export');

        Route::get('create', [SupportTicketController::class, 'create'])
            ->middleware('permission:support.tickets.create')
            ->name('create');

        Route::get('{ticket}', [SupportTicketController::class, 'show'])
            ->whereNumber('ticket')
            ->name('show');
    });

    Route::post('/', [SupportTicketController::class, 'store'])
        ->middleware('permission:support.tickets.create')
        ->name('store');

    /*
    | Replying needs `view`, not `edit`.
    |
    | A restaurant that may read its own ticket must be able to answer
    | the question the desk asked it; requiring `edit` would mean the
    | owner granting their manager the right to reassign and reprioritise
    | just so they could say "yes, Tuesday works".
    |
    | Whether the reply is posted as support, and whether an internal
    | note is allowed at all, is decided in the controller from
    | `manage` - never from the form.
    */
    Route::post('{ticket}/replies', [SupportTicketController::class, 'reply'])
        ->whereNumber('ticket')
        ->middleware('permission:support.tickets.view')
        ->name('reply');

    Route::middleware('permission:support.tickets.edit')->group(function () {
        Route::put('{ticket}/resolve', [SupportTicketController::class, 'resolve'])
            ->whereNumber('ticket')->name('resolve');
        Route::put('{ticket}/close', [SupportTicketController::class, 'close'])
            ->whereNumber('ticket')->name('close');
        Route::put('{ticket}/reopen', [SupportTicketController::class, 'reopen'])
            ->whereNumber('ticket')->name('reopen');
    });

    /*
    | Desk-only. Gated twice on purpose: the route asks for `manage`,
    | and the controller asks again - because these two are the actions
    | whose whole point is that a customer cannot perform them, and a
    | route file is an easier thing to edit by accident than a guard
    | sitting next to the code it protects.
    */
    Route::middleware('permission:support.tickets.manage')->group(function () {
        Route::put('{ticket}/assign', [SupportTicketController::class, 'assign'])
            ->whereNumber('ticket')->name('assign');
        Route::put('{ticket}/priority', [SupportTicketController::class, 'priority'])
            ->whereNumber('ticket')->name('priority');
    });

    Route::delete('{ticket}', [SupportTicketController::class, 'destroy'])
        ->whereNumber('ticket')
        ->middleware('permission:support.tickets.delete')
        ->name('destroy');
});
