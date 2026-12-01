<?php

use App\Http\Controllers\Admin\KitchenController;
use App\Http\Controllers\Admin\RecipeController;
use App\Http\Controllers\Admin\WastageController;
use App\Http\Controllers\Admin\KitchenStationController;
use Illuminate\Support\Facades\Route;

/*
|------------------------------------------------------------------------------
| The kitchen: display, stations, recipes and wastage
|------------------------------------------------------------------------------
| Included from routes/web.php inside the signed-in back office group (superadmin prefix, `admin.` names,
| auth + tenant + module middleware). Routes match top to bottom, so web.php requires these files in the
| order the sections used to follow each other - do not reorder them.
*/

/*
|======================================================================
| The kitchen: the display and the stations behind it (§9)
|======================================================================
|
| Module-gated as `kitchen` through the permission prefix - separate
| from `dining`, because a cloud kitchen with no dining room still
| cooks. See config/modules.php.
*/

/*
| The board.
|
| `index` serves both the screen and the poll: with an X-Fragment
| header it returns the board on its own, which is what the wall
| screen re-fetches every few seconds. One route, so the two can
| never drift apart.
*/
Route::middleware('permission:kitchen.tickets.view')->group(function () {
    Route::get('kitchen', [KitchenController::class, 'index'])->name('kitchen.index');
    Route::get('kitchen/tickets/{order}/recall', [KitchenController::class, 'recallForm'])
        ->whereNumber('order')
        ->name('kitchen.recall-form');
});

Route::get('kitchen/tickets/{order}/kot', [KitchenController::class, 'kot'])
    ->whereNumber('order')
    ->middleware('permission:kitchen.tickets.print')
    ->name('kitchen.kot');

/*
| Straight at the printer beside the station - no dialog, nobody at a
| screen. Same right as the print page: whoever may print a ticket may
| print it on paper.
*/
Route::post('kitchen/tickets/{order}/kot/send', [KitchenController::class, 'sendKot'])
    ->whereNumber('order')
    ->middleware('permission:kitchen.tickets.print')
    ->name('kitchen.kot.send');

/*
| Bumping. PUT rather than POST: moving a ticket to Ready twice leaves
| it Ready, and a cook on a hot line double-taps.
*/
// `idempotent`: a bump whose answer was lost on a weak wifi is sent again by the screen with the same
// key (public/assets/js/kds.js) and gets the first answer, so a line is never moved two rungs.
Route::middleware(['permission:kitchen.tickets.advance', 'idempotent'])->group(function () {
    Route::put('kitchen/tickets/{order}/bump', [KitchenController::class, 'bumpTicket'])
        ->whereNumber('order')
        ->name('kitchen.bump');
    Route::put('kitchen/lines/{item}/bump', [KitchenController::class, 'bumpLine'])
        ->whereNumber('item')
        ->name('kitchen.bump-line');
});

/*
| Going back down the ladder. Its own right, because it rewrites the
| timestamps the preparation-time report is built from - §9's "reopen
| only for authorized staff".
*/
Route::put('kitchen/tickets/{order}/recall', [KitchenController::class, 'recall'])
    ->whereNumber('order')
    ->middleware('permission:kitchen.tickets.recall')
    ->name('kitchen.recall');

/*
| Stations. Plain CRUD, set up once when the outlet is configured.
*/
Route::middleware('permission:kitchen.stations.view')->group(function () {
    Route::get('kitchen-stations', [KitchenStationController::class, 'index'])
        ->name('kitchen-stations.index');
});

Route::middleware('permission:kitchen.stations.create')->group(function () {
    Route::get('kitchen-stations/create', [KitchenStationController::class, 'create'])
        ->name('kitchen-stations.create');
    Route::post('kitchen-stations', [KitchenStationController::class, 'store'])
        ->name('kitchen-stations.store');
});

Route::middleware('permission:kitchen.stations.edit')->group(function () {
    Route::get('kitchen-stations/{station}/edit', [KitchenStationController::class, 'edit'])
        ->whereNumber('station')
        ->name('kitchen-stations.edit');
    Route::put('kitchen-stations/{station}', [KitchenStationController::class, 'update'])
        ->whereNumber('station')
        ->name('kitchen-stations.update');
    Route::put('kitchen-stations/{station}/status', [KitchenStationController::class, 'toggleStatus'])
        ->whereNumber('station')
        ->name('kitchen-stations.status');
    Route::put('kitchen-stations/{station}/default', [KitchenStationController::class, 'makeDefault'])
        ->whereNumber('station')
        ->name('kitchen-stations.default');
});

Route::delete('kitchen-stations/{station}', [KitchenStationController::class, 'destroy'])
    ->whereNumber('station')
    ->middleware('permission:kitchen.stations.delete')
    ->name('kitchen-stations.destroy');

/*
|======================================================================
| Recipes: what a dish is made of (§10)
|======================================================================
|
| Gated by the `inventory` module through the permission prefix - a
| branch that keeps no stock has nothing to deduct from.
|
| `{product}` is the dish. Its ingredients are products too, so the
| route reads a little oddly until you remember that an ingredient is
| a product with `is_ingredient` set - see the migration.
*/
Route::middleware('permission:inventory.recipes.view')->group(function () {
    Route::get('recipes', [RecipeController::class, 'index'])->name('recipes.index');
    Route::get('recipes/{product}', [RecipeController::class, 'show'])
        ->whereNumber('product')
        ->name('recipes.show');
});

Route::get('recipes/export/csv', [RecipeController::class, 'export'])
    ->middleware('permission:inventory.recipes.export')
    ->name('recipes.export');

Route::middleware('permission:inventory.recipes.edit')->group(function () {
    Route::get('recipes/{product}/edit', [RecipeController::class, 'edit'])
        ->whereNumber('product')
        ->name('recipes.edit');
    Route::put('recipes/{product}', [RecipeController::class, 'update'])
        ->whereNumber('product')
        ->name('recipes.update');
});

/*
|======================================================================
| Wastage: what the kitchen threw away (§10)
|======================================================================
|
| A log, not a document - one row and one stock movement, immediately.
| See the migration for why it is not a stock adjustment.
*/
Route::middleware('permission:inventory.wastage.view')->group(function () {
    Route::get('wastage', [WastageController::class, 'index'])->name('wastage.index');
});
