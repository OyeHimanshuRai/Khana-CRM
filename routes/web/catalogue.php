<?php

use App\Http\Controllers\Admin\BrandController;
use App\Http\Controllers\Admin\CategoryController;
use App\Http\Controllers\Admin\ModifierController;
use App\Http\Controllers\Admin\ProductController;
use App\Http\Controllers\Admin\TaxRateController;
use App\Http\Controllers\Admin\UnitController;
use App\Http\Controllers\Admin\WarehouseController;
use Illuminate\Support\Facades\Route;

/*
|------------------------------------------------------------------------------
| The catalogue: categories, products, import, brands, units, tax, modifiers and warehouses
|------------------------------------------------------------------------------
| Included from routes/web.php inside the signed-in back office group (superadmin prefix, `admin.` names,
| auth + tenant + module middleware). Routes match top to bottom, so web.php requires these files in the
| order the sections used to follow each other - do not reorder them.
*/

/*
| Categories. Every screen answers a fragment when asked for one, so
| the whole module runs inside modals and an AJAX list.
*/
Route::middleware('permission:inventory.categories.view')->group(function () {
    Route::get('categories', [CategoryController::class, 'index'])->name('categories.index');
    Route::get('categories/{category}', [CategoryController::class, 'show'])
        ->whereNumber('category')
        ->name('categories.show');
});

Route::middleware('permission:inventory.categories.create')->group(function () {
    // Registered before the wildcard so "create" is not read as an id.
    Route::get('categories/create', [CategoryController::class, 'create'])->name('categories.create');
    Route::post('categories', [CategoryController::class, 'store'])->name('categories.store');
});

Route::middleware('permission:inventory.categories.edit')->group(function () {
    Route::get('categories/{category}/edit', [CategoryController::class, 'edit'])->name('categories.edit');
    Route::put('categories/{category}', [CategoryController::class, 'update'])->name('categories.update');
    Route::put('categories/{category}/status', [CategoryController::class, 'toggleStatus'])
        ->name('categories.status');
    Route::delete('categories/{category}/image', [CategoryController::class, 'destroyImage'])
        ->name('categories.image.destroy');
});

Route::delete('categories/{category}', [CategoryController::class, 'destroy'])
    ->middleware('permission:inventory.categories.delete')
    ->name('categories.destroy');

/*
| Products. Global catalogue, but every price and stock figure the
| screens show is read for the shop in context.
*/
Route::get('products/export', [ProductController::class, 'export'])
    ->middleware('permission:inventory.products.export')
    ->name('products.export');

/*
| Bulk menu import (§8).
|
| `template` is a GET so it can be a plain link, and it is the *same*
| row builder the export uses - a file that downloads with different
| columns from the ones the import reads is the commonest way a bulk
| import wastes an afternoon.
*/
Route::middleware('permission:inventory.products.import')->group(function () {
    Route::get('products/import', [ProductController::class, 'importForm'])
        ->name('products.import-form');
    Route::get('products/import/template', [ProductController::class, 'template'])
        ->name('products.template');
    Route::post('products/import', [ProductController::class, 'import'])
        ->name('products.import');
});

Route::get('products/lookup', [ProductController::class, 'lookup'])
    ->middleware('permission:inventory.products.view|inventory.products.create')
    ->name('products.lookup');

Route::middleware('permission:inventory.products.view')->group(function () {
    Route::get('products', [ProductController::class, 'index'])->name('products.index');
    Route::get('products/{product}', [ProductController::class, 'show'])
        ->whereNumber('product')
        ->name('products.show');
});

Route::middleware('permission:inventory.products.create')->group(function () {
    // Registered before the wildcard so "create" is not read as an id.
    Route::get('products/create', [ProductController::class, 'create'])->name('products.create');
    Route::post('products', [ProductController::class, 'store'])->name('products.store');
    Route::post('products/quick-scan', [ProductController::class, 'quickScan'])->name('products.quick-scan');
});

Route::middleware('permission:inventory.products.edit')->group(function () {
    Route::get('products/{product}/edit', [ProductController::class, 'edit'])->name('products.edit');
    Route::put('products/{product}', [ProductController::class, 'update'])->name('products.update');
    /*
    | Sold out rides on `edit` rather than having a right of its own.
    | Whoever may change a dish may take it off the menu for the
    | evening, and a kitchen that had to wait for a manager would
    | simply keep selling what it has run out of.
    */
    Route::put('products/{product}/sold-out', [ProductController::class, 'toggleSoldOut'])
        ->whereNumber('product')
        ->name('products.sold-out');

    Route::put('products/{product}/status', [ProductController::class, 'toggleStatus'])
        ->name('products.status');
    Route::put('products/{product}/published', [ProductController::class, 'togglePublished'])
        ->name('products.published');
    Route::delete('products/{product}/image', [ProductController::class, 'destroyImage'])
        ->name('products.image.destroy');
    Route::delete('products/{product}/gallery/{image}', [ProductController::class, 'destroyGalleryImage'])
        ->name('products.gallery.destroy');
});

Route::delete('products/{product}', [ProductController::class, 'destroy'])
    ->middleware('permission:inventory.products.delete')
    ->name('products.destroy');

/*
| Brands, Units and Tax slabs. Catalogue masters, so none of them is
| shop-scoped - the same brand and the same GST slab serve every
| branch. All three follow the Categories shape exactly.
*/
Route::middleware('permission:inventory.brands.view')->group(function () {
    Route::get('brands', [BrandController::class, 'index'])->name('brands.index');
    Route::get('brands/{brand}', [BrandController::class, 'show'])
        ->whereNumber('brand')
        ->name('brands.show');
});

Route::middleware('permission:inventory.brands.create')->group(function () {
    // Registered before the wildcard so "create" is not read as an id.
    Route::get('brands/create', [BrandController::class, 'create'])->name('brands.create');
    Route::post('brands', [BrandController::class, 'store'])->name('brands.store');
});

Route::middleware('permission:inventory.brands.edit')->group(function () {
    Route::get('brands/{brand}/edit', [BrandController::class, 'edit'])->name('brands.edit');
    Route::put('brands/{brand}', [BrandController::class, 'update'])->name('brands.update');
    Route::put('brands/{brand}/status', [BrandController::class, 'toggleStatus'])
        ->name('brands.status');
    Route::delete('brands/{brand}/logo', [BrandController::class, 'destroyLogo'])
        ->name('brands.logo.destroy');
});

Route::delete('brands/{brand}', [BrandController::class, 'destroy'])
    ->middleware('permission:inventory.brands.delete')
    ->name('brands.destroy');

Route::middleware('permission:inventory.units.view')->group(function () {
    Route::get('units', [UnitController::class, 'index'])->name('units.index');
    Route::get('units/{unit}', [UnitController::class, 'show'])
        ->whereNumber('unit')
        ->name('units.show');
});

Route::middleware('permission:inventory.units.create')->group(function () {
    Route::get('units/create', [UnitController::class, 'create'])->name('units.create');
    Route::post('units', [UnitController::class, 'store'])->name('units.store');
});

Route::middleware('permission:inventory.units.edit')->group(function () {
    Route::get('units/{unit}/edit', [UnitController::class, 'edit'])->name('units.edit');
    Route::put('units/{unit}', [UnitController::class, 'update'])->name('units.update');
    Route::put('units/{unit}/status', [UnitController::class, 'toggleStatus'])
        ->name('units.status');
});

/*
| Add-ons and modifiers (§8).
|
| A question and its answers are written together - see the
| controller - so there is no separate options endpoint to guard.
*/
Route::middleware('permission:inventory.modifiers.view')->group(function () {
    Route::get('modifiers', [ModifierController::class, 'index'])->name('modifiers.index');
    Route::get('modifiers/{modifier}', [ModifierController::class, 'show'])
        ->whereNumber('modifier')
        ->name('modifiers.show');
});

Route::middleware('permission:inventory.modifiers.create')->group(function () {
    Route::get('modifiers/create', [ModifierController::class, 'create'])->name('modifiers.create');
    Route::post('modifiers', [ModifierController::class, 'store'])->name('modifiers.store');
});

Route::middleware('permission:inventory.modifiers.edit')->group(function () {
    Route::get('modifiers/{modifier}/edit', [ModifierController::class, 'edit'])
        ->whereNumber('modifier')
        ->name('modifiers.edit');
    Route::put('modifiers/{modifier}', [ModifierController::class, 'update'])
        ->whereNumber('modifier')
        ->name('modifiers.update');
    Route::put('modifiers/{modifier}/status', [ModifierController::class, 'toggleStatus'])
        ->whereNumber('modifier')
        ->name('modifiers.status');
});

Route::delete('modifiers/{modifier}', [ModifierController::class, 'destroy'])
    ->whereNumber('modifier')
    ->middleware('permission:inventory.modifiers.delete')
    ->name('modifiers.destroy');

Route::delete('units/{unit}', [UnitController::class, 'destroy'])
    ->middleware('permission:inventory.units.delete')
    ->name('units.destroy');

// Filed under Finance rather than Inventory: a GST slab is an
// accounting decision, and the people who set it are not the people
// who name the products.
Route::middleware('permission:finance.taxes.view')->group(function () {
    Route::get('taxes', [TaxRateController::class, 'index'])->name('taxes.index');
    Route::get('taxes/{tax}', [TaxRateController::class, 'show'])
        ->whereNumber('tax')
        ->name('taxes.show');
});

Route::middleware('permission:finance.taxes.create')->group(function () {
    Route::get('taxes/create', [TaxRateController::class, 'create'])->name('taxes.create');
    Route::post('taxes', [TaxRateController::class, 'store'])->name('taxes.store');
});

Route::middleware('permission:finance.taxes.edit')->group(function () {
    Route::get('taxes/{tax}/edit', [TaxRateController::class, 'edit'])->name('taxes.edit');
    Route::put('taxes/{tax}', [TaxRateController::class, 'update'])->name('taxes.update');
    Route::put('taxes/{tax}/status', [TaxRateController::class, 'toggleStatus'])
        ->name('taxes.status');
});

Route::delete('taxes/{tax}', [TaxRateController::class, 'destroy'])
    ->middleware('permission:finance.taxes.delete')
    ->name('taxes.destroy');

/* Warehouses. Shop-scoped: a location belongs to one branch. */
Route::middleware('permission:inventory.warehouses.view')->group(function () {
    Route::get('warehouses', [WarehouseController::class, 'index'])->name('warehouses.index');
    Route::get('warehouses/{warehouse}', [WarehouseController::class, 'show'])
        ->whereNumber('warehouse')
        ->name('warehouses.show');
});

Route::middleware('permission:inventory.warehouses.create')->group(function () {
    Route::get('warehouses/create', [WarehouseController::class, 'create'])
        ->name('warehouses.create');
    Route::post('warehouses', [WarehouseController::class, 'store'])->name('warehouses.store');
});

Route::middleware('permission:inventory.warehouses.edit')->group(function () {
    Route::get('warehouses/{warehouse}/edit', [WarehouseController::class, 'edit'])
        ->name('warehouses.edit');
    Route::put('warehouses/{warehouse}', [WarehouseController::class, 'update'])
        ->name('warehouses.update');
    Route::put('warehouses/{warehouse}/status', [WarehouseController::class, 'toggleStatus'])
        ->name('warehouses.status');
    Route::put('warehouses/{warehouse}/default', [WarehouseController::class, 'makeDefault'])
        ->name('warehouses.default');
});

Route::delete('warehouses/{warehouse}', [WarehouseController::class, 'destroy'])
    ->middleware('permission:inventory.warehouses.delete')
    ->name('warehouses.destroy');
