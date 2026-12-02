<?php

use App\Http\Controllers\App\MortgageController;
use Illuminate\Support\Facades\Route;

/*
 * Module 7 - gold mortgage (bondhok). Included inside the `app.` group of routes/web.php. Every route needs the business
 * feature `mortgage` AND a permission; App\Support\Mortgage\MortgageService checks the permission again.
 *   mortgage.view    list, show, statement, print, photos
 *   mortgage.manage  open, pay (interest / part repayment), accrue, increase principal, forfeit
 *   mortgage.redeem  redeem, renew / extend
 *   mortgage.edit    cancel (sensitive: reverses every journal)
 */
Route::middleware('feature:mortgage')->group(function () {
    Route::middleware('perm:mortgage.view')->group(function () {
        Route::get('mortgages', [MortgageController::class, 'index'])->name('mortgages.index');
        Route::get('mortgages/{mortgage}', [MortgageController::class, 'show'])->whereNumber('mortgage')->name('mortgages.show');
        Route::get('mortgages/{mortgage}/statement', [MortgageController::class, 'statement'])->whereNumber('mortgage')->name('mortgages.statement');
        Route::get('mortgages/{mortgage}/print', [MortgageController::class, 'print'])->whereNumber('mortgage')->name('mortgages.print');
        Route::get('mortgages/{mortgage}/items/{item}/photo', [MortgageController::class, 'photo'])->whereNumber(['mortgage', 'item'])->name('mortgages.photo');
    });

    Route::middleware('perm:mortgage.manage')->group(function () {
        Route::get('mortgages/create', [MortgageController::class, 'create'])->name('mortgages.create');
        Route::post('mortgages', [MortgageController::class, 'store'])->middleware('throttle:60,1')->name('mortgages.store');
        Route::post('mortgages/{mortgage}/pay', [MortgageController::class, 'pay'])->whereNumber('mortgage')->name('mortgages.pay');
        Route::post('mortgages/{mortgage}/accrue', [MortgageController::class, 'accrue'])->whereNumber('mortgage')->name('mortgages.accrue');
        Route::post('mortgages/{mortgage}/increase', [MortgageController::class, 'increase'])->whereNumber('mortgage')->name('mortgages.increase');
        Route::post('mortgages/{mortgage}/forfeit', [MortgageController::class, 'forfeit'])->whereNumber('mortgage')->name('mortgages.forfeit');
    });

    Route::middleware('perm:mortgage.redeem')->group(function () {
        Route::post('mortgages/{mortgage}/renew', [MortgageController::class, 'renew'])->whereNumber('mortgage')->name('mortgages.renew');
        Route::post('mortgages/{mortgage}/redeem', [MortgageController::class, 'redeem'])->whereNumber('mortgage')->name('mortgages.redeem');
    });

    Route::post('mortgages/{mortgage}/cancel', [MortgageController::class, 'cancel'])->middleware('perm:mortgage.edit')->whereNumber('mortgage')->name('mortgages.cancel');
});
