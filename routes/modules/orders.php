<?php

use App\Http\Controllers\App\CustomOrderController;
use Illuminate\Support\Facades\Route;

/*
 * Module 11 - custom orders. Included inside the `app.` group of routes/web.php. Every route needs the business feature
 * `custom_orders` AND a permission; App\Support\Orders\OrderService checks the permission again.
 *   orders.view    list, show, print, photos, customer lookup
 *   orders.manage  take an order, receive an advance, mark ready, deliver (also needs pos.sell, checked by InvoiceService), cancel
 */
Route::middleware('feature:custom_orders')->group(function () {
    Route::middleware('perm:orders.view')->group(function () {
        Route::get('orders', [CustomOrderController::class, 'index'])->name('orders.index');
        Route::get('orders/lookup', [CustomOrderController::class, 'lookup'])->middleware('throttle:240,1')->name('orders.lookup');
        Route::get('orders/{order}', [CustomOrderController::class, 'show'])->whereNumber('order')->name('orders.show');
        Route::get('orders/{order}/print', [CustomOrderController::class, 'print'])->whereNumber('order')->name('orders.print');
        Route::get('orders/{order}/photos/{n}', [CustomOrderController::class, 'photo'])->whereNumber(['order', 'n'])->name('orders.photo');
    });

    Route::middleware('perm:orders.manage')->group(function () {
        Route::get('orders/create', [CustomOrderController::class, 'create'])->name('orders.create');
        Route::post('orders', [CustomOrderController::class, 'store'])->middleware('throttle:60,1')->name('orders.store');
        Route::post('orders/{order}/advance', [CustomOrderController::class, 'advance'])->whereNumber('order')->name('orders.advance');
        Route::post('orders/{order}/ready', [CustomOrderController::class, 'ready'])->whereNumber('order')->name('orders.ready');
        Route::post('orders/{order}/deliver', [CustomOrderController::class, 'deliver'])->whereNumber('order')->name('orders.deliver');
        Route::post('orders/{order}/cancel', [CustomOrderController::class, 'cancel'])->whereNumber('order')->name('orders.cancel');
    });
});
