<?php

use App\Http\Controllers\App\InvoiceController;
use App\Http\Controllers\App\PosController;
use Illuminate\Support\Facades\Route;

/*
 * Module 4 — jewellery POS and invoices. Included inside the `app.` group of routes/web.php.
 * Selling is pos.sell; discount / manual rate (sales.discount), due (sales.credit) are checked again inside
 * App\Support\Sales\InvoiceService so no endpoint can skip them. Reading invoices is sales.view; cancelling sales.cancel.
 */

Route::middleware('perm:pos.sell')->group(function () {
    Route::get('pos', [PosController::class, 'index'])->name('pos.index');
    Route::get('pos/lookup', [PosController::class, 'lookup'])->middleware('throttle:240,1')->name('pos.lookup');
    Route::post('pos/quote', [PosController::class, 'quote'])->middleware('throttle:240,1')->name('pos.quote');
    Route::post('pos/issue', [PosController::class, 'issue'])->middleware('throttle:60,1')->name('pos.issue');
});

Route::middleware('perm:sales.view')->group(function () {
    Route::get('invoices', [InvoiceController::class, 'index'])->name('invoices.index');
    Route::get('invoices/{invoice}', [InvoiceController::class, 'show'])->whereNumber('invoice')->name('invoices.show');
    Route::get('invoices/{invoice}/print', [InvoiceController::class, 'print'])->whereNumber('invoice')->name('invoices.print');
});

Route::post('invoices/{invoice}/cancel', [InvoiceController::class, 'cancel'])->middleware('perm:sales.cancel')->whereNumber('invoice')->name('invoices.cancel');
