<?php

use App\Http\Controllers\App\CalculatorController;
use App\Http\Controllers\App\RateController;
use Illuminate\Support\Facades\Route;

/*
 * Module 2 (gold & silver rates) and Module 3 (weight/price calculator).
 * Included inside the `app.` group of routes/web.php, so names resolve to app.rates.index etc.
 */

// reading the rate book
Route::middleware('perm:rates.view')->group(function () {
    Route::get('rates', [RateController::class, 'index'])->name('rates.index');
});

// entering rates and managing purities (sensitive: every use is audited)
Route::middleware('perm:rates.update')->group(function () {
    Route::post('rates', [RateController::class, 'store'])->middleware('throttle:30,1')->name('rates.store');
    Route::post('purities', [RateController::class, 'storePurity'])->name('purities.store');
    Route::patch('purities/{purity}', [RateController::class, 'updatePurity'])->name('purities.update');
});

// deciding pending rates (maker–checker; the author can never decide their own rate — enforced in RateBook)
Route::middleware('perm:rates.approve')->group(function () {
    Route::post('rates/{rate}/approve', [RateController::class, 'approve'])->name('rates.approve');
    Route::post('rates/{rate}/reject', [RateController::class, 'reject'])->name('rates.reject');
});

// calculator: the page and the exact server-side quote
Route::middleware('perm:calculator.use')->group(function () {
    Route::get('calculator', [CalculatorController::class, 'index'])->name('calculator.index');
    Route::post('calculator/quote', [CalculatorController::class, 'quote'])->middleware('throttle:120,1')->name('calculator.quote');

    // karat converter: how much pure gold / alloy to add (calculation only)
    Route::get('converter', [\App\Http\Controllers\App\KaratConverterController::class, 'index'])->name('converter.index');
    Route::post('converter/calculate', [\App\Http\Controllers\App\KaratConverterController::class, 'calculate'])->middleware('throttle:120,1')->name('converter.calculate');
});
