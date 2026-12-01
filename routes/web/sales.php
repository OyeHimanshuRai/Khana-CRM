<?php

use App\Http\Controllers\Admin\BarcodeLabelController;
use App\Http\Controllers\Admin\CashRegisterController;
use App\Http\Controllers\Admin\GoodsReceiptController;
use App\Http\Controllers\Admin\InvoiceController;
use App\Http\Controllers\Admin\PosController;
use App\Http\Controllers\Admin\PurchaseInvoiceController;
use App\Http\Controllers\Admin\PurchaseOrderController;
use App\Http\Controllers\Admin\PurchaseReturnController;
use App\Http\Controllers\Admin\ScannerController;
use Illuminate\Support\Facades\Route;

/*
|------------------------------------------------------------------------------
| The counter, cash register, invoices and purchasing
|------------------------------------------------------------------------------
| Included from routes/web.php inside the signed-in back office group (superadmin prefix, `admin.` names,
| auth + tenant + module middleware). Routes match top to bottom, so web.php requires these files in the
| order the sections used to follow each other - do not reorder them.
*/

/*
| The counter.
|
| One endpoint raises both the POS receipt and the manual invoice -
| they are the same document. The elevated rights the SRS separates
| out (discount override, credit sale) are checked inside the
| controller rather than here, because whether they apply depends on
| what was actually typed into the sale.
*/
Route::get('pos', [PosController::class, 'terminal'])
    ->middleware('permission:pos.terminal.view')
    ->name('pos.terminal');

Route::get('invoices/create', [PosController::class, 'manual'])
    ->middleware('permission:sales.invoices.create')
    ->name('pos.manual');

// `idempotent`: a sale answered over a bad connection and pressed again is one sale.
Route::post('pos', [PosController::class, 'store'])
    ->middleware(['permission:pos.terminal.create', 'idempotent'])
    ->name('pos.store');

/*
| Hold and resume (§6).
|
| Same right as completing a sale: anybody who may bill may put a
| basket down and pick it up again. It is not an elevated action -
| nothing is numbered, no stock moves and no ledger is written.
|
| `parked` is registered before the wildcard so "parked" is never read
| as an id.
*/
Route::middleware('permission:pos.terminal.create')->group(function () {
    Route::get('pos/parked', [PosController::class, 'parked'])->name('pos.parked');
    Route::post('pos/park', [PosController::class, 'park'])->middleware('idempotent')->name('pos.park');
    Route::post('pos/parked/{sale}/resume', [PosController::class, 'resume'])
        ->whereNumber('sale')
        ->name('pos.resume');
    Route::delete('pos/parked/{sale}', [PosController::class, 'discard'])
        ->whereNumber('sale')
        ->name('pos.discard');
});

/*
| The barcode scanner module - see ScannerController and
| app/Services/ScannerService.php. One endpoint for USB, Bluetooth
| and camera scans alike; throttled because a stuck/looping scanner
| (or a bug in scanner.js) should degrade gracefully, not hammer the
| database.
*/
Route::post('api/scanner/product', [ScannerController::class, 'product'])
    ->middleware(['throttle:120,1', 'permission:pos.terminal.view'])
    ->name('scanner.product');

/*
| Barcode/price sticker sheets. Nothing here is a document - see
| BarcodeLabelController's docblock - so there is no store/show/index
| pair, just a picker and a print action.
*/
Route::get('labels', [BarcodeLabelController::class, 'index'])
    ->middleware('permission:pos.labels.view')
    ->name('labels.index');

Route::post('labels/print', [BarcodeLabelController::class, 'print'])
    ->middleware('permission:pos.labels.print')
    ->name('labels.print');

/*
| Cash register / day close - one session per shop per business day.
| See CashRegisterController's docblock.
*/
Route::prefix('registers')->name('registers.')->group(function () {
    Route::get('export', [CashRegisterController::class, 'export'])
        ->middleware('permission:pos.registers.export')
        ->name('export');

    Route::middleware('permission:pos.registers.view')->group(function () {
        Route::get('/', [CashRegisterController::class, 'index'])->name('index');
        Route::get('{register}', [CashRegisterController::class, 'show'])
            ->whereNumber('register')
            ->name('show');
    });

    Route::post('/', [CashRegisterController::class, 'store'])
        ->middleware('permission:pos.registers.create')
        ->name('store');

    Route::put('{register}/close', [CashRegisterController::class, 'close'])
        ->whereNumber('register')
        ->middleware('permission:pos.registers.edit')
        ->name('close');

    Route::put('{register}/approve', [CashRegisterController::class, 'approve'])
        ->whereNumber('register')
        ->middleware('permission:pos.registers.approve')
        ->name('approve');
});

/*
| Invoices, after the sale. Deliberately no edit route: an invoice
| that has been handed over and taken stock off a shelf is corrected
| by cancelling and re-raising, never by rewriting.
*/
Route::get('invoices/export', [InvoiceController::class, 'export'])
    ->middleware('permission:sales.invoices.export')
    ->name('invoices.export');

Route::middleware('permission:sales.invoices.view')->group(function () {
    Route::get('invoices', [InvoiceController::class, 'index'])->name('invoices.index');
    Route::get('invoices/{invoice}', [InvoiceController::class, 'show'])
        ->whereNumber('invoice')
        ->name('invoices.show');
});

Route::post('invoices/{invoice}/send-to-printer', [InvoiceController::class, 'sendToPrinter'])
    ->whereNumber('invoice')
    ->middleware('permission:sales.invoices.print')
    ->name('invoices.send-to-printer');

Route::get('invoices/{invoice}/print', [InvoiceController::class, 'print'])
    ->whereNumber('invoice')
    ->middleware('permission:sales.invoices.print')
    ->name('invoices.print');

Route::middleware('permission:sales.invoices.cancel')->group(function () {
    Route::get('invoices/{invoice}/cancel', [InvoiceController::class, 'cancelForm'])
        ->whereNumber('invoice')
        ->name('invoices.cancel.form');
    Route::put('invoices/{invoice}/cancel', [InvoiceController::class, 'cancel'])
        ->whereNumber('invoice')
        ->name('invoices.cancel');
});

/*
| Purchase orders. An intention: nothing here moves stock or money,
| and the order's status follows the receipts raised against it.
*/
Route::prefix('purchase-orders')->name('purchase-orders.')->group(function () {
    Route::middleware('permission:purchasing.purchase_orders.view')->group(function () {
        Route::get('/', [PurchaseOrderController::class, 'index'])->name('index');
        Route::get('{order}', [PurchaseOrderController::class, 'show'])
            ->whereNumber('order')
            ->name('show');
    });

    Route::middleware('permission:purchasing.purchase_orders.create')->group(function () {
        // Registered before the wildcard so "create" is not read as an id.
        Route::get('create', [PurchaseOrderController::class, 'create'])->name('create');
        Route::post('/', [PurchaseOrderController::class, 'store'])->name('store');
    });

    Route::middleware('permission:purchasing.purchase_orders.edit')->group(function () {
        Route::get('{order}/edit', [PurchaseOrderController::class, 'edit'])->name('edit');
        Route::put('{order}', [PurchaseOrderController::class, 'update'])->name('update');
        Route::put('{order}/cancel', [PurchaseOrderController::class, 'cancel'])->name('cancel');
    });

    Route::put('{order}/approve', [PurchaseOrderController::class, 'approve'])
        ->middleware('permission:purchasing.purchase_orders.approve')
        ->name('approve');

    Route::delete('{order}', [PurchaseOrderController::class, 'destroy'])
        ->middleware('permission:purchasing.purchase_orders.delete')
        ->name('destroy');
});

/*
| Goods receipts. Posting one is the point of no return - it is when
| stock lands and the supplier is billed - so it is gated on
| `approve` rather than on `create`.
*/
Route::prefix('receipts')->name('receipts.')->group(function () {
    Route::get('export', [GoodsReceiptController::class, 'export'])
        ->middleware('permission:purchasing.receipts.view')
        ->name('export');

    Route::middleware('permission:purchasing.receipts.view')->group(function () {
        Route::get('/', [GoodsReceiptController::class, 'index'])->name('index');
        Route::get('{receipt}', [GoodsReceiptController::class, 'show'])
            ->whereNumber('receipt')
            ->name('show');
    });

    Route::middleware('permission:purchasing.receipts.create')->group(function () {
        Route::get('create', [GoodsReceiptController::class, 'create'])->name('create');
        Route::post('/', [GoodsReceiptController::class, 'store'])->middleware('idempotent')->name('store');
    });

    Route::middleware('permission:purchasing.receipts.edit')->group(function () {
        Route::get('{receipt}/edit', [GoodsReceiptController::class, 'edit'])->name('edit');
        Route::put('{receipt}', [GoodsReceiptController::class, 'update'])->name('update');
    });

    Route::put('{receipt}/post', [GoodsReceiptController::class, 'post'])
        ->middleware('permission:purchasing.receipts.approve')
        ->name('post');

    Route::middleware('permission:purchasing.receipts.delete')->group(function () {
        Route::get('{receipt}/cancel', [GoodsReceiptController::class, 'cancelForm'])
            ->whereNumber('receipt')
            ->name('cancel.form');
        Route::put('{receipt}/cancel', [GoodsReceiptController::class, 'cancel'])
            ->whereNumber('receipt')
            ->name('cancel');
        Route::delete('{receipt}', [GoodsReceiptController::class, 'destroy'])->name('destroy');
    });
});

/*
| Purchase invoices - a bills register over posted receipts, not a
| document of its own. See PurchaseInvoiceController's docblock.
*/
Route::prefix('purchase-invoices')->name('purchase-invoices.')->group(function () {
    Route::get('export', [PurchaseInvoiceController::class, 'export'])
        ->middleware('permission:purchasing.bills.export')
        ->name('export');

    Route::get('/', [PurchaseInvoiceController::class, 'index'])
        ->middleware('permission:purchasing.bills.view')
        ->name('index');

    Route::get('{receipt}/print', [PurchaseInvoiceController::class, 'print'])
        ->whereNumber('receipt')
        ->middleware('permission:purchasing.bills.print')
        ->name('print');
});

/*
| Purchase returns. The mirror of sales-returns, on the other side of
| the counter - see PurchaseReturnController's docblock. Approving is
| what moves anything, so it is gated on `approve` like every other
| accept/reject pair in this file.
*/
Route::prefix('purchase-returns')->name('purchase-returns.')->group(function () {
    Route::middleware('permission:purchasing.returns.view')->group(function () {
        Route::get('/', [PurchaseReturnController::class, 'index'])->name('index');
        Route::get('{return}', [PurchaseReturnController::class, 'show'])
            ->whereNumber('return')
            ->name('show');
    });

    Route::middleware('permission:purchasing.returns.create')->group(function () {
        // Registered before the wildcard so "create" is not read as an id.
        Route::get('create', [PurchaseReturnController::class, 'create'])->name('create');
        Route::post('/', [PurchaseReturnController::class, 'store'])->name('store');
    });

    Route::put('{return}/approve', [PurchaseReturnController::class, 'approve'])
        ->middleware('permission:purchasing.returns.approve')
        ->name('approve');

    Route::middleware('permission:purchasing.returns.reject')->group(function () {
        Route::get('{return}/reject', [PurchaseReturnController::class, 'rejectForm'])
            ->whereNumber('return')
            ->name('reject.form');
        Route::put('{return}/reject', [PurchaseReturnController::class, 'reject'])
            ->whereNumber('return')
            ->name('reject');
    });

    Route::delete('{return}', [PurchaseReturnController::class, 'destroy'])
        ->middleware('permission:purchasing.returns.delete')
        ->name('destroy');
});
