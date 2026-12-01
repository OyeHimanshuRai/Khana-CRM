<?php

use App\Http\Controllers\Admin\CouponController;
use App\Http\Controllers\Admin\CustomerLedgerController;
use App\Http\Controllers\Admin\ExpenseController;
use App\Http\Controllers\Admin\SalesReturnController;
use App\Http\Controllers\Admin\OnlineOrderController;
use App\Http\Controllers\Admin\PaymentController;
use App\Http\Controllers\Admin\PaymentReminderController;
use Illuminate\Support\Facades\Route;

/*
|------------------------------------------------------------------------------
| Payments, reminders, expenses, ledger, sales returns, online orders and coupons
|------------------------------------------------------------------------------
| Included from routes/web.php inside the signed-in back office group (superadmin prefix, `admin.` names,
| auth + tenant + module middleware). Routes match top to bottom, so web.php requires these files in the
| order the sections used to follow each other - do not reorder them.
*/

/*
| Payments. No update route, deliberately: a recorded payment is a
| statement about money that changed hands, and correcting it means
| reversing it so both entries stay visible.
|
| Bounce and reverse are gated on `adjust` rather than `edit` -
| both rewrite a customer's balance, which the SRS wants granted
| separately and audited.
*/
Route::prefix('payments')->name('payments.')->group(function () {
    Route::get('export', [PaymentController::class, 'export'])
        ->middleware('permission:finance.payments.export')
        ->name('export');

    Route::middleware('permission:finance.payments.view')->group(function () {
        Route::get('/', [PaymentController::class, 'index'])->name('index');
        Route::get('{payment}', [PaymentController::class, 'show'])
            ->whereNumber('payment')
            ->name('show');
        Route::get('{payment}/action', [PaymentController::class, 'actionForm'])
            ->whereNumber('payment')
            ->name('action');
    });

    Route::middleware('permission:finance.payments.create')->group(function () {
        // Registered before the wildcard so "create" is not read as an id.
        Route::get('create', [PaymentController::class, 'create'])->name('create');
        Route::post('/', [PaymentController::class, 'store'])->middleware('idempotent')->name('store');
    });

    Route::put('{payment}/clear', [PaymentController::class, 'clear'])
        ->middleware('permission:finance.payments.approve')
        ->name('clear');

    Route::middleware('permission:finance.payments.adjust')->group(function () {
        Route::put('{payment}/bounce', [PaymentController::class, 'bounce'])->name('bounce');
        Route::put('{payment}/reverse', [PaymentController::class, 'reverse'])->name('reverse');
    });
});

/*
| Payment reminders. Mostly a log; the three write actions are the
| ones a person needs when the nightly run did not do what they
| wanted.
*/
Route::prefix('reminders')->name('reminders.')->group(function () {
    Route::get('export', [PaymentReminderController::class, 'export'])
        ->middleware('permission:crm.reminders.export')
        ->name('export');

    Route::middleware('permission:crm.reminders.view')->group(function () {
        Route::get('/', [PaymentReminderController::class, 'index'])->name('index');
        Route::get('{reminder}', [PaymentReminderController::class, 'show'])
            ->whereNumber('reminder')
            ->name('show');
    });

    // Raising the schedule creates rows, so it belongs to `create`.
    Route::post('run', [PaymentReminderController::class, 'runScheduler'])
        ->middleware('permission:crm.reminders.create')
        ->name('run');

    Route::put('{reminder}/send', [PaymentReminderController::class, 'send'])
        ->middleware('permission:crm.reminders.edit')
        ->name('send');

    Route::put('{reminder}/cancel', [PaymentReminderController::class, 'cancel'])
        ->middleware('permission:crm.reminders.delete')
        ->name('cancel');
});

/*
| Expenses. Approving is what records the money going out, so it is
| gated on `approve` rather than on `edit` - an expense somebody
| typed in should not appear in the day's cash until it is agreed.
*/
Route::prefix('expenses')->name('expenses.')->group(function () {
    Route::get('export', [ExpenseController::class, 'export'])
        ->middleware('permission:finance.expenses.export')
        ->name('export');

    Route::middleware('permission:finance.expenses.view')->group(function () {
        Route::get('/', [ExpenseController::class, 'index'])->name('index');
        Route::get('{expense}', [ExpenseController::class, 'show'])
            ->whereNumber('expense')
            ->name('show');
        // The bill, from the private disk - never a public link.
        Route::get('{expense}/attachment', [ExpenseController::class, 'attachment'])
            ->whereNumber('expense')
            ->name('attachment');
    });

    Route::middleware('permission:finance.expenses.create')->group(function () {
        // Registered before the wildcard so "create" is not read as an id.
        Route::get('create', [ExpenseController::class, 'create'])->name('create');
        Route::post('/', [ExpenseController::class, 'store'])->name('store');
    });

    Route::middleware('permission:finance.expenses.edit')->group(function () {
        Route::get('{expense}/edit', [ExpenseController::class, 'edit'])->name('edit');
        Route::put('{expense}', [ExpenseController::class, 'update'])->name('update');
    });

    Route::middleware('permission:finance.expenses.approve')->group(function () {
        Route::put('{expense}/approve', [ExpenseController::class, 'approve'])->name('approve');
        Route::put('{expense}/reject', [ExpenseController::class, 'reject'])->name('reject');
    });

    Route::delete('{expense}', [ExpenseController::class, 'destroy'])
        ->middleware('permission:finance.expenses.delete')
        ->name('destroy');
});

/* The customer account: statement, dues, write-offs. */
Route::middleware('permission:crm.ledger.view')->group(function () {
    Route::get('ledger', [CustomerLedgerController::class, 'index'])->name('ledger.index');
});

Route::get('ledger/{customer}/statement', [CustomerLedgerController::class, 'statement'])
    ->whereNumber('customer')
    ->middleware('permission:crm.ledger.print')
    ->name('ledger.statement');

Route::get('dues/export', [CustomerLedgerController::class, 'export'])
    ->middleware('permission:crm.dues.export')
    ->name('dues.export');

Route::get('dues', [CustomerLedgerController::class, 'dues'])
    ->middleware('permission:crm.dues.view')
    ->name('dues.index');

// Its own right: this is the one operation that makes a debt vanish
// without anyone paying it.
Route::middleware('permission:crm.dues.write_off')->group(function () {
    Route::get('dues/{customer}/write-off', [CustomerLedgerController::class, 'writeOffForm'])
        ->whereNumber('customer')
        ->name('dues.write-off.form');
    Route::post('dues/{customer}/write-off', [CustomerLedgerController::class, 'writeOff'])
        ->whereNumber('customer')
        ->name('dues.write-off');
});

/*
| Sales returns. Approving is what moves anything - until then it is
| a claim, not an event - so it is gated on `approve`, and only
| goods marked resalable go back into sellable stock.
*/
Route::prefix('sales-returns')->name('sales-returns.')->group(function () {
    Route::middleware('permission:sales.returns.view')->group(function () {
        Route::get('/', [SalesReturnController::class, 'index'])->name('index');
        Route::get('{return}', [SalesReturnController::class, 'show'])
            ->whereNumber('return')
            ->name('show');
    });

    Route::middleware('permission:sales.returns.create')->group(function () {
        // Registered before the wildcard so "create" is not read as an id.
        Route::get('create', [SalesReturnController::class, 'create'])->name('create');
        Route::post('/', [SalesReturnController::class, 'store'])->name('store');
    });

    Route::put('{return}/approve', [SalesReturnController::class, 'approve'])
        ->middleware('permission:sales.returns.approve')
        ->name('approve');

    Route::middleware('permission:sales.returns.reject')->group(function () {
        Route::get('{return}/reject', [SalesReturnController::class, 'rejectForm'])
            ->whereNumber('return')
            ->name('reject.form');
        Route::put('{return}/reject', [SalesReturnController::class, 'reject'])
            ->whereNumber('return')
            ->name('reject');
    });

    Route::delete('{return}', [SalesReturnController::class, 'destroy'])
        ->middleware('permission:sales.returns.delete')
        ->name('destroy');
});

/*
| Online orders placed on a shop's storefront. The document itself is
| App\Models\Order, not Invoice - see its docblock. `approve` gates
| both confirm and mark-paid: mark-paid is the one that raises the
| real Invoice and takes the stock, so it needs the same authority as
| accepting the order in the first place.
*/
Route::prefix('orders')->name('orders.')->group(function () {
    Route::get('export', [OnlineOrderController::class, 'export'])
        ->middleware('permission:sales.orders.export')
        ->name('export');

    Route::middleware('permission:sales.orders.view')->group(function () {
        Route::get('/', [OnlineOrderController::class, 'index'])->name('index');
        Route::get('{order}', [OnlineOrderController::class, 'show'])
            ->whereNumber('order')
            ->name('show');
    });

    Route::get('{order}/print', [OnlineOrderController::class, 'print'])
        ->whereNumber('order')
        ->middleware('permission:sales.orders.print')
        ->name('print');

    Route::middleware('permission:sales.orders.approve')->group(function () {
        Route::put('{order}/confirm', [OnlineOrderController::class, 'confirm'])
            ->whereNumber('order')
            ->name('confirm');
        Route::put('{order}/mark-paid', [OnlineOrderController::class, 'markPaid'])
            ->whereNumber('order')
            ->name('mark-paid');
        Route::put('{order}/deliver', [OnlineOrderController::class, 'markDelivered'])
            ->whereNumber('order')
            ->name('deliver');
    });

    Route::put('{order}/status', [OnlineOrderController::class, 'updateStatus'])
        ->whereNumber('order')
        ->middleware('permission:sales.orders.edit')
        ->name('status');

    Route::put('{order}/cancel', [OnlineOrderController::class, 'cancel'])
        ->whereNumber('order')
        ->middleware('permission:sales.orders.reject')
        ->name('cancel');
});

/*
| Coupons & offers, applied at storefront checkout - App\Models\Coupon.
*/
Route::prefix('coupons')->name('coupons.')->group(function () {
    Route::get('export', [CouponController::class, 'export'])
        ->middleware('permission:sales.coupons.export')
        ->name('export');

    Route::middleware('permission:sales.coupons.view')->group(function () {
        Route::get('/', [CouponController::class, 'index'])->name('index');
        Route::get('{coupon}', [CouponController::class, 'show'])
            ->whereNumber('coupon')
            ->name('show');
    });

    Route::middleware('permission:sales.coupons.create')->group(function () {
        Route::get('create', [CouponController::class, 'create'])->name('create');
        Route::post('/', [CouponController::class, 'store'])->name('store');
    });

    Route::middleware('permission:sales.coupons.edit')->group(function () {
        Route::get('{coupon}/edit', [CouponController::class, 'edit'])
            ->whereNumber('coupon')
            ->name('edit');
        Route::put('{coupon}', [CouponController::class, 'update'])
            ->whereNumber('coupon')
            ->name('update');
        Route::put('{coupon}/status', [CouponController::class, 'toggleStatus'])
            ->whereNumber('coupon')
            ->name('status');
    });

    Route::delete('{coupon}', [CouponController::class, 'destroy'])
        ->whereNumber('coupon')
        ->middleware('permission:sales.coupons.delete')
        ->name('destroy');
});
