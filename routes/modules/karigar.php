<?php

use App\Http\Controllers\App\KarigarController;
use App\Http\Controllers\App\WorkOrderController;
use Illuminate\Support\Facades\Route;

/*
 * Module 8 - karigar (goldsmith) and work orders. Included inside the `app.` group of routes/web.php. Every route needs the
 * business feature `karigar` AND a permission; App\Support\Karigar\KarigarService checks the permission again.
 *   karigar.view    karigar list / profile (gold still with them, wages owed), work order list / show / print
 *   karigar.manage  add / edit karigars, create work orders, pay wages, complete, cancel
 *   karigar.gold    issue gold to / receive gold and finished work from a karigar (sensitive); also needed to accept an
 *                   over-limit wastage at completion and to cancel an order that has gold issued (service check)
 */
Route::middleware('feature:karigar')->group(function () {
    Route::middleware('perm:karigar.view')->group(function () {
        Route::get('karigars', [KarigarController::class, 'index'])->name('karigars.index');
        Route::get('karigars/{karigar}', [KarigarController::class, 'show'])->whereNumber('karigar')->name('karigars.show');
        Route::get('work-orders', [WorkOrderController::class, 'index'])->name('workOrders.index');
        Route::get('work-orders/{workOrder}', [WorkOrderController::class, 'show'])->whereNumber('workOrder')->name('workOrders.show');
        Route::get('work-orders/{workOrder}/print', [WorkOrderController::class, 'print'])->whereNumber('workOrder')->name('workOrders.print');
    });

    Route::middleware('perm:karigar.manage')->group(function () {
        Route::post('karigars', [KarigarController::class, 'store'])->middleware('throttle:60,1')->name('karigars.store');
        Route::put('karigars/{karigar}', [KarigarController::class, 'update'])->whereNumber('karigar')->name('karigars.update');
        Route::get('work-orders/create', [WorkOrderController::class, 'create'])->name('workOrders.create');
        Route::post('work-orders', [WorkOrderController::class, 'store'])->middleware('throttle:60,1')->name('workOrders.store');
        Route::post('work-orders/{workOrder}/pay', [WorkOrderController::class, 'pay'])->whereNumber('workOrder')->name('workOrders.pay');
        Route::post('work-orders/{workOrder}/complete', [WorkOrderController::class, 'complete'])->whereNumber('workOrder')->name('workOrders.complete');
        Route::post('work-orders/{workOrder}/cancel', [WorkOrderController::class, 'cancel'])->whereNumber('workOrder')->name('workOrders.cancel');
    });

    Route::middleware('perm:karigar.gold')->group(function () {
        Route::post('work-orders/{workOrder}/issue', [WorkOrderController::class, 'issue'])->whereNumber('workOrder')->name('workOrders.issue');
        Route::post('work-orders/{workOrder}/receive', [WorkOrderController::class, 'receive'])->whereNumber('workOrder')->name('workOrders.receive');
    });
});
