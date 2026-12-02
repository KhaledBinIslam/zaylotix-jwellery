<?php

use App\Http\Controllers\App\PartyController;
use Illuminate\Support\Facades\Route;

/*
 * Parties: customers and suppliers (mahajan) are one record with role flags (see App\Models\Party).
 * Included inside the `app.` group of routes/web.php. The `role` default tells the shared controller which
 * list/profile a request belongs to; a record without that role is a 404 on that side.
 */

// reading
Route::middleware('perm:customers.view')->group(function () {
    Route::get('customers', [PartyController::class, 'index'])->defaults('role', 'customer')->name('customers.index');
    Route::get('customers/{party}', [PartyController::class, 'show'])->defaults('role', 'customer')->name('customers.show');
    Route::get('suppliers', [PartyController::class, 'index'])->defaults('role', 'supplier')->name('suppliers.index');
});

// writing
Route::middleware('perm:customers.manage')->group(function () {
    Route::post('customers', [PartyController::class, 'store'])->defaults('role', 'customer')->name('customers.store');
    Route::put('customers/{party}', [PartyController::class, 'update'])->defaults('role', 'customer')->name('customers.update');
    Route::patch('customers/{party}/toggle', [PartyController::class, 'toggle'])->defaults('role', 'customer')->name('customers.toggle');
    Route::delete('customers/{party}', [PartyController::class, 'destroy'])->defaults('role', 'customer')->name('customers.destroy');

    Route::post('suppliers', [PartyController::class, 'store'])->defaults('role', 'supplier')->name('suppliers.store');
    Route::put('suppliers/{party}', [PartyController::class, 'update'])->defaults('role', 'supplier')->name('suppliers.update');
    Route::patch('suppliers/{party}/toggle', [PartyController::class, 'toggle'])->defaults('role', 'supplier')->name('suppliers.toggle');
    Route::delete('suppliers/{party}', [PartyController::class, 'destroy'])->defaults('role', 'supplier')->name('suppliers.destroy');
});
