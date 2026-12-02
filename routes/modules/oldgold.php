<?php

use App\Http\Controllers\App\OldGoldController;
use Illuminate\Support\Facades\Route;

/*
 * Module 5 — old gold (purchase from a customer; exchange happens inside the POS invoice). Included inside the `app.`
 * group of routes/web.php. Reading is oldgold.view; buying, valuing and cancelling oldgold.manage — checked again inside
 * App\Support\OldGold\OldGoldService.
 */

Route::middleware('perm:oldgold.view')->group(function () {
    Route::get('old-gold', [OldGoldController::class, 'index'])->name('oldGold.index');
    Route::get('old-gold/{transaction}', [OldGoldController::class, 'show'])->whereNumber('transaction')->name('oldGold.show');
    Route::get('old-gold/{transaction}/print', [OldGoldController::class, 'print'])->whereNumber('transaction')->name('oldGold.print');
});

Route::middleware('perm:oldgold.manage')->group(function () {
    Route::get('old-gold/create', [OldGoldController::class, 'create'])->name('oldGold.create');
    Route::post('old-gold/quote', [OldGoldController::class, 'quote'])->middleware('throttle:240,1')->name('oldGold.quote');
    Route::post('old-gold', [OldGoldController::class, 'store'])->middleware('throttle:60,1')->name('oldGold.store');
    Route::post('old-gold/{transaction}/cancel', [OldGoldController::class, 'cancel'])->whereNumber('transaction')->name('oldGold.cancel');
});
