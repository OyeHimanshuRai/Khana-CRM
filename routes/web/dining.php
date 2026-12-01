<?php

use App\Http\Controllers\Admin\FloorController;
use App\Http\Controllers\Admin\RestaurantTableController;
use App\Http\Controllers\Admin\TableQrController;
use App\Http\Controllers\Admin\ReservationController;
use Illuminate\Support\Facades\Route;

/*
|------------------------------------------------------------------------------
| The room: dining areas, tables, QR codes and reservations
|------------------------------------------------------------------------------
| Included from routes/web.php inside the signed-in back office group (superadmin prefix, `admin.` names,
| auth + tenant + module middleware). Routes match top to bottom, so web.php requires these files in the
| order the sections used to follow each other - do not reorder them.
*/

/*
|======================================================================
| The room: dining areas, tables and their QR codes (§4, §7)
|======================================================================
|
| Module-gated as `dining` through the permission prefix, so a branch
| that takes no dine-in orders has none of this in its sidebar or at
| its URLs. See config/modules.php.
*/

/*
| Dining areas. Plain CRUD - the interesting behaviour is all on the
| tables that hang off them.
*/
Route::middleware('permission:dining.floors.view')->group(function () {
    Route::get('floors', [FloorController::class, 'index'])->name('floors.index');
});

Route::middleware('permission:dining.floors.create')->group(function () {
    Route::get('floors/create', [FloorController::class, 'create'])->name('floors.create');
    Route::post('floors', [FloorController::class, 'store'])->name('floors.store');
});

Route::middleware('permission:dining.floors.edit')->group(function () {
    Route::get('floors/{floor}/edit', [FloorController::class, 'edit'])
        ->whereNumber('floor')
        ->name('floors.edit');
    Route::put('floors/{floor}', [FloorController::class, 'update'])
        ->whereNumber('floor')
        ->name('floors.update');
    Route::put('floors/{floor}/status', [FloorController::class, 'toggleStatus'])
        ->whereNumber('floor')
        ->name('floors.status');
});

Route::delete('floors/{floor}', [FloorController::class, 'destroy'])
    ->whereNumber('floor')
    ->middleware('permission:dining.floors.delete')
    ->name('floors.destroy');

/*
| Tables.
|
| `plan` is declared before `{table}` so "plan" is never swallowed as
| a table id, and every id route says whereNumber for the same reason.
*/
Route::middleware('permission:dining.tables.view')->group(function () {
    Route::get('tables', [RestaurantTableController::class, 'index'])->name('tables.index');
    Route::get('tables/plan', [RestaurantTableController::class, 'plan'])->name('tables.plan');
    Route::get('tables/{table}', [RestaurantTableController::class, 'show'])
        ->whereNumber('table')
        ->name('tables.show');
});

Route::middleware('permission:dining.tables.create')->group(function () {
    Route::get('tables/create', [RestaurantTableController::class, 'create'])->name('tables.create');
    Route::post('tables', [RestaurantTableController::class, 'store'])->name('tables.store');
});

Route::middleware('permission:dining.tables.edit')->group(function () {
    Route::get('tables/{table}/edit', [RestaurantTableController::class, 'edit'])
        ->whereNumber('table')
        ->name('tables.edit');
    Route::put('tables/{table}', [RestaurantTableController::class, 'update'])
        ->whereNumber('table')
        ->name('tables.update');
    Route::put('tables/{table}/service', [RestaurantTableController::class, 'toggleStatus'])
        ->whereNumber('table')
        ->name('tables.service');
});

/*
| Seating, clearing and holding a table, and moving it on the plan.
|
| `adjust` rather than `edit`, because this is what the front of house
| does all evening and renumbering the restaurant is not. A captain
| holds this and not the one above it.
*/
Route::middleware('permission:dining.tables.adjust')->group(function () {
    Route::put('tables/{table}/status', [RestaurantTableController::class, 'setStatus'])
        ->whereNumber('table')
        ->name('tables.status');
    Route::put('tables/{table}/position', [RestaurantTableController::class, 'setPosition'])
        ->whereNumber('table')
        ->name('tables.position');
});

Route::delete('tables/{table}', [RestaurantTableController::class, 'destroy'])
    ->whereNumber('table')
    ->middleware('permission:dining.tables.delete')
    ->name('tables.destroy');

/*
| QR codes.
|
| Issuing and regenerating share `dining.qr.create`: both put a new
| code on a table, and the only difference is whether one was there
| before. Withdrawing is `delete` because from the table's point of
| view that is what it is.
*/
Route::middleware('permission:dining.qr.view')->group(function () {
    Route::get('qr', [TableQrController::class, 'index'])->name('qr.index');
    Route::get('qr/{table}', [TableQrController::class, 'show'])
        ->whereNumber('table')
        ->name('qr.show');
});

Route::get('qr/sheet/print', [TableQrController::class, 'sheet'])
    ->middleware('permission:dining.qr.print')
    ->name('qr.sheet');

Route::middleware('permission:dining.qr.create')->group(function () {
    Route::post('qr/issue-missing', [TableQrController::class, 'issueMissing'])
        ->name('qr.issue-missing');
    Route::post('qr/{table}/regenerate', [TableQrController::class, 'regenerate'])
        ->whereNumber('table')
        ->name('qr.regenerate');
});

Route::delete('qr/{table}', [TableQrController::class, 'revoke'])
    ->whereNumber('table')
    ->middleware('permission:dining.qr.delete')
    ->name('qr.revoke');

/*
| Reservations (§7, §21).
|
| Module-gated as `dining` through the permission prefix: a shop with
| no floor plan has no table to promise anybody.
|
| `adjust` rather than `edit` on seating, no-shows and closing. That
| split is the whole reason the permission has six actions: a host at
| the door must be able to seat a party without also being able to
| rewrite the evening's book.
*/
Route::middleware('permission:dining.reservations.view')->group(function () {
    Route::get('reservations', [ReservationController::class, 'index'])->name('reservations.index');
    Route::get('reservations/{reservation}', [ReservationController::class, 'show'])
        ->whereNumber('reservation')
        ->name('reservations.show');
});

Route::middleware('permission:dining.reservations.create')->group(function () {
    // Before the wildcard, so "create" is not read as an id.
    Route::get('reservations/create', [ReservationController::class, 'create'])->name('reservations.create');
    Route::post('reservations', [ReservationController::class, 'store'])->name('reservations.store');
});

Route::middleware('permission:dining.reservations.edit')->group(function () {
    // Guests booking from the storefront: this branch's times, party size and advance.
    Route::get('reservations/online', [\App\Http\Controllers\Admin\OnlineBookingController::class, 'edit'])->name('reservations.online');
    Route::put('reservations/online', [\App\Http\Controllers\Admin\OnlineBookingController::class, 'update'])->name('reservations.online.update');
    Route::get('reservations/{reservation}/edit', [ReservationController::class, 'edit'])
        ->whereNumber('reservation')
        ->name('reservations.edit');
    Route::put('reservations/{reservation}', [ReservationController::class, 'update'])
        ->whereNumber('reservation')
        ->name('reservations.update');
});

Route::middleware('permission:dining.reservations.adjust')->group(function () {
    Route::put('reservations/{reservation}/confirm', [ReservationController::class, 'confirm'])
        ->whereNumber('reservation')
        ->name('reservations.confirm');
    Route::put('reservations/{reservation}/seat', [ReservationController::class, 'seat'])
        ->whereNumber('reservation')
        ->name('reservations.seat');
    Route::put('reservations/{reservation}/complete', [ReservationController::class, 'complete'])
        ->whereNumber('reservation')
        ->name('reservations.complete');
    Route::put('reservations/{reservation}/no-show', [ReservationController::class, 'noShow'])
        ->whereNumber('reservation')
        ->name('reservations.no-show');
    Route::put('reservations/{reservation}/cancel', [ReservationController::class, 'cancel'])
        ->whereNumber('reservation')
        ->name('reservations.cancel');
});

Route::delete('reservations/{reservation}', [ReservationController::class, 'destroy'])
    ->whereNumber('reservation')
    ->middleware('permission:dining.reservations.delete')
    ->name('reservations.destroy');
