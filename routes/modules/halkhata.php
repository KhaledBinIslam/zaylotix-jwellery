<?php

use App\Http\Controllers\App\HalkhataController;
use Illuminate\Support\Facades\Route;

/*
 * Halkhata / CRM (docs/jewellery/12_HALKHATA.md). Included inside the `app.` group of routes/web.php.
 * Nothing here sends a message on its own: `message` records a wa.me click / copy made by the user, `send` is an
 * explicit, confirmed WhatsApp Business API send (messages.send, rate limited, every attempt logged).
 */

Route::middleware('perm:ledger.collect')->group(function () {
    Route::get('halkhata', [HalkhataController::class, 'index'])->name('halkhata.index');
    Route::post('halkhata/messages', [HalkhataController::class, 'message'])->middleware('throttle:120,1')->name('halkhata.message');
});
Route::post('halkhata/send', [HalkhataController::class, 'send'])->middleware(['perm:ledger.collect', 'perm:messages.send', 'throttle:10,1'])->name('halkhata.send');
