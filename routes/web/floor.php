<?php

use App\Http\Controllers\Admin\LiveOrderController;
use App\Http\Controllers\Admin\WastageController;
use App\Http\Controllers\Admin\TableBillController;
use Illuminate\Support\Facades\Route;

/*
|------------------------------------------------------------------------------
| Live orders and settling a table
|------------------------------------------------------------------------------
| Included from routes/web.php inside the signed-in back office group (superadmin prefix, `admin.` names,
| auth + tenant + module middleware). Routes match top to bottom, so web.php requires these files in the
| order the sections used to follow each other - do not reorder them.
*/

/*
|======================================================================
| Live orders (§4, §5)
|======================================================================
|
| The manager's screen, not the cook's - see LiveOrderController. It
| reads `sales.orders.view` rather than a right of its own, because it
| is the same orders the history screen shows, filtered to the ones
| somebody is still waiting for. A second permission over the same rows
| would only be a second thing to forget to grant.
|
| `index` serves both the screen and the poll: with an X-Fragment
| header it returns the list alone.
*/
Route::get('live-orders', [LiveOrderController::class, 'index'])
    ->middleware('permission:sales.orders.view')
    ->name('live-orders.index');

Route::get('wastage/export/csv', [WastageController::class, 'export'])
    ->middleware('permission:inventory.wastage.export')
    ->name('wastage.export');

Route::middleware('permission:inventory.wastage.create')->group(function () {
    Route::get('wastage/create', [WastageController::class, 'create'])->name('wastage.create');
    Route::post('wastage', [WastageController::class, 'store'])->name('wastage.store');
});

/*
| Reversing puts stock back, so it is its own right: being able to
| un-record a loss is being able to hide one.
*/
Route::delete('wastage/{wastage}', [WastageController::class, 'destroy'])
    ->whereNumber('wastage')
    ->middleware('permission:inventory.wastage.delete')
    ->name('wastage.destroy');

/*
|======================================================================
| Settling a table (§6)
|======================================================================
|
| The counter's other half. Gated by the `dining` module through the
| `pos.tables` prefix, because billing a table needs tables - see
| config/modules.php.
|
| Every id here is a table *session*, not a table. A table is a piece
| of furniture that has seated a hundred parties; the sitting is the
| thing that owes money, and routing by table would make "bill table
| four" ambiguous the moment two parties have sat at it in one evening.
*/
Route::middleware('permission:pos.tables.view')->group(function () {
    Route::get('table-bills', [TableBillController::class, 'index'])
        ->name('table-bills.index');
    Route::get('table-bills/{session}', [TableBillController::class, 'show'])
        ->whereNumber('session')
        ->name('table-bills.show');
    Route::get('table-bills/{session}/split', [TableBillController::class, 'splitForm'])
        ->whereNumber('session')
        ->name('table-bills.split-form');
});

/*
| Raising the bill - in full or as one part of a split. One endpoint
| for both; see the controller.
*/
Route::post('table-bills/{session}/settle', [TableBillController::class, 'settle'])
    ->whereNumber('session')
    ->middleware('permission:pos.tables.settle')
    ->name('table-bills.settle');

/*
| Taking an order at the table.
|
| The same two steps the guest's phone takes - add to the sitting's
| cart, then send the lot to the kitchen - because they are the same
| cart and the same rules. A captain with a pad and a guest with a
| phone must not be able to put different things on one table.
*/
Route::middleware('permission:pos.tables.order')->group(function () {
    Route::get('table-bills/{session}/order', [TableBillController::class, 'orderForm'])
        ->whereNumber('session')
        ->name('table-bills.order-form');
    Route::post('table-bills/{session}/cart', [TableBillController::class, 'addToCart'])
        ->whereNumber('session')
        ->name('table-bills.cart');
    Route::delete('table-bills/{session}/cart/{item}', [TableBillController::class, 'removeFromCart'])
        ->whereNumber('session')
        ->whereNumber('item')
        ->name('table-bills.cart-remove');
    Route::post('table-bills/{session}/send', [TableBillController::class, 'send'])
        ->whereNumber('session')
        ->name('table-bills.send');
});

/*
| Moving food between tables. `move` covers both a single ticket and a
| whole table folded into another, because they are the same act at two
| sizes and nobody should hold one without the other.
*/
Route::middleware('permission:pos.tables.move')->group(function () {
    Route::get('table-bills/{session}/merge', [TableBillController::class, 'mergeForm'])
        ->whereNumber('session')
        ->name('table-bills.merge-form');
    Route::put('table-bills/{session}/merge', [TableBillController::class, 'merge'])
        ->whereNumber('session')
        ->name('table-bills.merge');
    Route::put('table-bills/{session}/move', [TableBillController::class, 'move'])
        ->whereNumber('session')
        ->name('table-bills.move');
});

/*
| Clearing a table that left without paying. Its own right, because it
| is the only action here that ends a sitting with money owed and no
| document raised.
*/
Route::middleware('permission:pos.tables.write_off')->group(function () {
    Route::get('table-bills/{session}/write-off', [TableBillController::class, 'writeOffForm'])
        ->whereNumber('session')
        ->name('table-bills.write-off-form');
    Route::put('table-bills/{session}/write-off', [TableBillController::class, 'writeOff'])
        ->whereNumber('session')
        ->name('table-bills.write-off');
});
