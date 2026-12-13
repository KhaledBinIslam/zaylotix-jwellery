<?php

use App\Http\Controllers\App\ItemAdjustmentController;
use App\Http\Controllers\App\ItemCategoryController;
use App\Http\Controllers\App\ItemController;
use App\Http\Controllers\App\TransferController;
use Illuminate\Support\Facades\Route;

/*
 * Module 5 — jewellery stock: items & tags, adjustments (maker–checker), branch transfers, labels.
 * Included inside the `app.` group of routes/web.php. {item} is always numeric so /items/create and /items/labels
 * can never be mistaken for an id.
 */

// reading stock
Route::middleware('perm:inventory.view')->group(function () {
    Route::get('items', [ItemController::class, 'index'])->name('items.index');
    Route::post('items/estimate', [ItemController::class, 'estimate'])->middleware('throttle:120,1')->name('items.estimate');
});

// adding and editing pieces, categories, write-offs
Route::middleware('perm:inventory.manage')->group(function () {
    Route::get('items/create', [ItemController::class, 'create'])->name('items.create');
    Route::post('items', [ItemController::class, 'store'])->name('items.store');
    Route::patch('items/{item}', [ItemController::class, 'update'])->whereNumber('item')->name('items.update');
    Route::post('items/{item}/writeoff', [ItemController::class, 'writeoff'])->whereNumber('item')->name('items.writeoff');
    Route::post('item-categories', [ItemCategoryController::class, 'store'])->name('itemCategories.store');
    Route::patch('item-categories/{category}', [ItemCategoryController::class, 'update'])->name('itemCategories.update');
});

// barcode labels (browser print)
Route::middleware('perm:barcode.print')->group(function () {
    Route::get('items/labels', [ItemController::class, 'labels'])->name('items.labels');
    Route::post('items/labels/print', [ItemController::class, 'labelsPrint'])->middleware('throttle:30,1')->name('items.labels.print');
});

// weight / purity / cost corrections: request, then a DIFFERENT person decides (enforced in StockService)
Route::post('items/{item}/adjustments', [ItemAdjustmentController::class, 'store'])->middleware('perm:inventory.adjust')->whereNumber('item')->name('items.adjustments.store');
Route::middleware('perm:inventory.approve_adjust')->group(function () {
    Route::post('items/{item}/adjustments/{adjustment}/approve', [ItemAdjustmentController::class, 'approve'])->whereNumber('item')->name('items.adjustments.approve');
    Route::post('items/{item}/adjustments/{adjustment}/reject', [ItemAdjustmentController::class, 'reject'])->whereNumber('item')->name('items.adjustments.reject');
});

// branch transfers
Route::middleware('perm:inventory.transfer')->group(function () {
    Route::get('transfers', [TransferController::class, 'index'])->name('transfers.index');
    Route::post('transfers', [TransferController::class, 'store'])->name('transfers.store');
    Route::post('transfers/{transfer}/accept', [TransferController::class, 'accept'])->name('transfers.accept');
    Route::post('transfers/{transfer}/reject', [TransferController::class, 'reject'])->name('transfers.reject');
    Route::post('transfers/{transfer}/cancel', [TransferController::class, 'cancel'])->name('transfers.cancel');
});

// one item (the numeric constraint keeps it from swallowing /items/create or /items/labels)
// product pictures (private files)
Route::get('items/{id}/photo', [\App\Http\Controllers\App\ProductPhotoController::class, 'item'])->middleware('perm:inventory.view')->whereNumber('id')->name('items.photo');
Route::middleware('perm:inventory.manage')->group(function () {
    Route::post('items/{id}/photo', [\App\Http\Controllers\App\ProductPhotoController::class, 'storeItem'])->middleware('throttle:60,1')->whereNumber('id')->name('items.photo.store');
    Route::delete('items/{id}/photo', [\App\Http\Controllers\App\ProductPhotoController::class, 'removeItem'])->whereNumber('id')->name('items.photo.destroy');
});

// one item
Route::get('items/{item}', [ItemController::class, 'show'])->middleware('perm:inventory.view')->whereNumber('item')->name('items.show');
