<?php

use App\Http\Controllers\Admin\BatchController;
use App\Http\Controllers\Admin\CustomerController;
use App\Http\Controllers\Admin\StockAdjustmentController;
use App\Http\Controllers\Admin\StockController;
use App\Http\Controllers\Admin\StockRestockController;
use App\Http\Controllers\Admin\StockTransferController;
use App\Http\Controllers\Admin\SupplierController;
use Illuminate\Support\Facades\Route;

/*
|------------------------------------------------------------------------------
| Stock, adjustments, transfers, customers and suppliers
|------------------------------------------------------------------------------
| Included from routes/web.php inside the signed-in back office group (superadmin prefix, `admin.` names,
| auth + tenant + module middleware). Routes match top to bottom, so web.php requires these files in the
| order the sections used to follow each other - do not reorder them.
*/

/*
| Stock on hand. Read-only: every quantity change belongs to a
| document, and going through one is what leaves the explanation.
*/
Route::get('stock/export', [StockController::class, 'export'])
    ->middleware('permission:inventory.stock.export')
    ->name('stock.export');

Route::middleware('permission:inventory.stock.view')->group(function () {
    Route::get('stock', [StockController::class, 'index'])->name('stock.index');
    Route::get('stock/{product}/movements', [StockController::class, 'movements'])
        ->whereNumber('product')
        ->name('stock.movements');
});

// Adding stock from the item itself. Its own right: there is no document
// and no approval step, so being able to view stock does not grant it.
Route::middleware('permission:inventory.stock.restock')->group(function () {
    Route::get('stock/{product}/restock', [StockRestockController::class, 'create'])
        ->whereNumber('product')
        ->name('stock.restock.form');
    Route::post('stock/{product}/restock', [StockRestockController::class, 'store'])
        ->middleware('idempotent')
        ->whereNumber('product')
        ->name('stock.restock');
});

/* Batches and expiry. */
Route::get('batches/export', [BatchController::class, 'export'])
    ->middleware('permission:inventory.batches.export')
    ->name('batches.export');

Route::middleware('permission:inventory.batches.view')->group(function () {
    Route::get('batches', [BatchController::class, 'index'])->name('batches.index');
    Route::get('batches/{batch}', [BatchController::class, 'show'])
        ->whereNumber('batch')
        ->name('batches.show');
});

Route::middleware('permission:inventory.batches.create')->group(function () {
    Route::get('batches/create', [BatchController::class, 'create'])->name('batches.create');
    Route::post('batches', [BatchController::class, 'store'])->name('batches.store');
});

Route::middleware('permission:inventory.batches.edit')->group(function () {
    Route::get('batches/{batch}/edit', [BatchController::class, 'edit'])->name('batches.edit');
    Route::put('batches/{batch}', [BatchController::class, 'update'])->name('batches.update');
    Route::put('batches/{batch}/status', [BatchController::class, 'toggleStatus'])
        ->name('batches.status');
});

Route::delete('batches/{batch}', [BatchController::class, 'destroy'])
    ->middleware('permission:inventory.batches.delete')
    ->name('batches.destroy');

/*
| Stock adjustments. Full-page documents rather than modals: line
| items need room, and a reference is something people quote.
|
| Approve and reject are gated on `approve`, not `edit`. Applying an
| adjustment is the irreversible act and deserves its own right.
*/
Route::prefix('stock-adjustments')->name('stock-adjustments.')->group(function () {
    Route::middleware('permission:inventory.adjustments.view')->group(function () {
        Route::get('/', [StockAdjustmentController::class, 'index'])->name('index');
        // Warehouse-scoped product lookup for the count sheet.
        Route::get('lookup', [StockAdjustmentController::class, 'lookup'])->name('lookup');
        Route::get('{adjustment}', [StockAdjustmentController::class, 'show'])
            ->whereNumber('adjustment')
            ->name('show');
    });

    Route::middleware('permission:inventory.adjustments.create')->group(function () {
        // Registered before the wildcard so "create" is not read as an id.
        Route::get('create', [StockAdjustmentController::class, 'create'])->name('create');
        Route::post('/', [StockAdjustmentController::class, 'store'])->name('store');
    });

    Route::middleware('permission:inventory.adjustments.edit')->group(function () {
        Route::get('{adjustment}/edit', [StockAdjustmentController::class, 'edit'])->name('edit');
        Route::put('{adjustment}', [StockAdjustmentController::class, 'update'])->name('update');
        Route::put('{adjustment}/cancel', [StockAdjustmentController::class, 'cancel'])->name('cancel');
    });

    Route::put('{adjustment}/approve', [StockAdjustmentController::class, 'approve'])
        ->middleware('permission:inventory.adjustments.approve')
        ->name('approve');

    Route::put('{adjustment}/reject', [StockAdjustmentController::class, 'reject'])
        ->middleware('permission:inventory.adjustments.reject')
        ->name('reject');

    Route::delete('{adjustment}', [StockAdjustmentController::class, 'destroy'])
        ->middleware('permission:inventory.adjustments.delete')
        ->name('destroy');
});

/*
| Stock transfers. Same document shape as adjustments, with a longer
| lifecycle: approve, dispatch, receive.
|
| `receive` is gated on `edit` rather than `approve` because it is
| the receiving shop's clerk who books a consignment in, and the
| controller separately refuses anyone without access to the
| destination shop.
*/
Route::prefix('stock-transfers')->name('stock-transfers.')->group(function () {
    Route::middleware('permission:inventory.transfers.view')->group(function () {
        Route::get('/', [StockTransferController::class, 'index'])->name('index');
        Route::get('lookup', [StockTransferController::class, 'lookup'])->name('lookup');
        Route::get('{transfer}', [StockTransferController::class, 'show'])
            ->whereNumber('transfer')
            ->name('show');
    });

    Route::middleware('permission:inventory.transfers.create')->group(function () {
        // Registered before the wildcard so "create" is not read as an id.
        Route::get('create', [StockTransferController::class, 'create'])->name('create');
        Route::post('/', [StockTransferController::class, 'store'])->name('store');
    });

    Route::middleware('permission:inventory.transfers.edit')->group(function () {
        Route::get('{transfer}/edit', [StockTransferController::class, 'edit'])->name('edit');
        Route::put('{transfer}', [StockTransferController::class, 'update'])->name('update');
        Route::put('{transfer}/dispatch', [StockTransferController::class, 'dispatchGoods'])
            ->name('dispatch');
        Route::put('{transfer}/receive', [StockTransferController::class, 'receive'])
            ->name('receive');
        Route::put('{transfer}/cancel', [StockTransferController::class, 'cancel'])->name('cancel');
    });

    Route::put('{transfer}/approve', [StockTransferController::class, 'approve'])
        ->middleware('permission:inventory.transfers.approve')
        ->name('approve');

    Route::put('{transfer}/reject', [StockTransferController::class, 'reject'])
        ->middleware('permission:inventory.transfers.reject')
        ->name('reject');

    Route::delete('{transfer}', [StockTransferController::class, 'destroy'])
        ->middleware('permission:inventory.transfers.delete')
        ->name('destroy');
});

/*
| Customers. Shop-scoped, and the one master the counter reaches for
| mid-sale - hence the JSON lookup endpoint alongside the CRUD.
*/
Route::get('customers/export', [CustomerController::class, 'export'])
    ->middleware('permission:crm.customers.export')
    ->name('customers.export');

Route::middleware('permission:crm.customers.view')->group(function () {
    Route::get('customers', [CustomerController::class, 'index'])->name('customers.index');
    // Type-ahead for POS and invoice forms; same right as reading the list.
    Route::get('customers/lookup', [CustomerController::class, 'lookup'])->name('customers.lookup');
    Route::get('customers/{customer}', [CustomerController::class, 'show'])
        ->whereNumber('customer')
        ->name('customers.show');
});

Route::middleware('permission:crm.customers.create')->group(function () {
    // Registered before the wildcard so "create" is not read as an id.
    Route::get('customers/create', [CustomerController::class, 'create'])->name('customers.create');
    Route::post('customers', [CustomerController::class, 'store'])->name('customers.store');
});

Route::middleware('permission:crm.customers.edit')->group(function () {
    Route::get('customers/{customer}/edit', [CustomerController::class, 'edit'])
        ->name('customers.edit');
    Route::put('customers/{customer}', [CustomerController::class, 'update'])
        ->name('customers.update');
    Route::put('customers/{customer}/status', [CustomerController::class, 'toggleStatus'])
        ->name('customers.status');
    Route::delete('customers/{customer}/image', [CustomerController::class, 'destroyImage'])
        ->name('customers.image.destroy');
});

Route::delete('customers/{customer}', [CustomerController::class, 'destroy'])
    ->middleware('permission:crm.customers.delete')
    ->name('customers.destroy');

/* Suppliers. Same shape as customers, on the purchasing side. */
Route::get('suppliers/export', [SupplierController::class, 'export'])
    ->middleware('permission:purchasing.suppliers.export')
    ->name('suppliers.export');

Route::middleware('permission:purchasing.suppliers.view')->group(function () {
    Route::get('suppliers', [SupplierController::class, 'index'])->name('suppliers.index');
    Route::get('suppliers/lookup', [SupplierController::class, 'lookup'])->name('suppliers.lookup');
    Route::get('suppliers/{supplier}', [SupplierController::class, 'show'])
        ->whereNumber('supplier')
        ->name('suppliers.show');
});

Route::middleware('permission:purchasing.suppliers.create')->group(function () {
    Route::get('suppliers/create', [SupplierController::class, 'create'])->name('suppliers.create');
    Route::post('suppliers', [SupplierController::class, 'store'])->name('suppliers.store');
});

Route::middleware('permission:purchasing.suppliers.edit')->group(function () {
    Route::get('suppliers/{supplier}/edit', [SupplierController::class, 'edit'])
        ->name('suppliers.edit');
    Route::put('suppliers/{supplier}', [SupplierController::class, 'update'])
        ->name('suppliers.update');
    Route::put('suppliers/{supplier}/status', [SupplierController::class, 'toggleStatus'])
        ->name('suppliers.status');
});

Route::delete('suppliers/{supplier}', [SupplierController::class, 'destroy'])
    ->middleware('permission:purchasing.suppliers.delete')
    ->name('suppliers.destroy');
