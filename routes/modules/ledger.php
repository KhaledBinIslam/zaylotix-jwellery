<?php

use App\Http\Controllers\App\AccountsController;
use App\Http\Controllers\App\KhataController;
use App\Http\Controllers\App\LedgerController;
use Illuminate\Support\Facades\Route;

/*
 * Customer ledger, the books (accounts) and the daily khata. Included inside the `app.` group of routes/web.php.
 * Every write is a ledger posting made by App\Support\LedgerScreens\LedgerActions, which re-checks the permission.
 */

Route::middleware('perm:ledger.view')->group(function () {
    Route::get('ledger', [LedgerController::class, 'index'])->name('ledger.index');
    Route::get('ledger/{party}', [LedgerController::class, 'show'])->whereNumber('party')->name('ledger.show');
});
Route::post('ledger/{party}/collect', [LedgerController::class, 'collect'])->middleware(['perm:ledger.collect', 'throttle:60,1'])->whereNumber('party')->name('ledger.collect');
Route::post('ledger/{party}/adjust', [LedgerController::class, 'adjust'])->middleware(['perm:ledger.adjust', 'throttle:60,1'])->whereNumber('party')->name('ledger.adjust');
Route::post('ledger/{party}/opening', [LedgerController::class, 'opening'])->middleware(['perm:ledger.adjust', 'throttle:60,1'])->whereNumber('party')->name('ledger.opening');

Route::middleware('perm:accounts.view')->group(function () {
    Route::get('accounts', [AccountsController::class, 'index'])->name('accounts.index');
    Route::get('accounts/journals/{journal}', [AccountsController::class, 'show'])->whereNumber('journal')->name('accounts.show');
});
Route::post('accounts/journals', [AccountsController::class, 'manual'])->middleware(['perm:accounts.journal', 'throttle:60,1'])->name('accounts.manual');
Route::post('accounts/journals/{journal}/reverse', [AccountsController::class, 'reverse'])->middleware(['perm:accounts.correct', 'throttle:30,1'])->whereNumber('journal')->name('accounts.reverse');
Route::patch('accounts/lock', [AccountsController::class, 'lock'])->middleware('owner')->name('accounts.lock');
Route::patch('accounts/{account}', [AccountsController::class, 'renameAccount'])->middleware('perm:accounts.journal')->whereNumber('account')->name('accounts.rename');

Route::middleware('perm:khata.view')->group(function () {
    Route::get('khata', [KhataController::class, 'index'])->name('khata.index');
});
Route::post('khata', [KhataController::class, 'store'])->middleware(['perm:khata.manage', 'throttle:60,1'])->name('khata.store');
Route::post('khata/close', [KhataController::class, 'close'])->middleware(['perm:khata.manage', 'throttle:30,1'])->name('khata.close');
