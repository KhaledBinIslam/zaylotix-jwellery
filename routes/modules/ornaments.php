<?php

use App\Http\Controllers\App\OrnamentController;
use Illuminate\Support\Facades\Route;

/*
 * Ornaments (imitation / fashion / jorowa jewellery sold by the piece) — docs/jewellery/15_ORNAMENTS.md.
 * Included inside the `app.` group of routes/web.php. Everything is behind the `ornaments` feature; a shop without it gets
 * a 403 here and sees nothing in the menu. Permissions are the existing stock keys, checked again in OrnamentService.
 */

Route::middleware('feature:ornaments')->group(function () {
    Route::middleware('perm:inventory.view')->group(function () {
        Route::get('ornaments', [OrnamentController::class, 'index'])->name('ornaments.index');
        Route::get('ornaments/{product}', [OrnamentController::class, 'show'])->whereNumber('product')->name('ornaments.show');
    });

    Route::get('ornaments/{id}/photo', [\App\Http\Controllers\App\ProductPhotoController::class, 'ornament'])->middleware('perm:inventory.view')->whereNumber('id')->name('ornaments.photo');

    Route::middleware('perm:inventory.manage')->group(function () {
        Route::post('ornaments/{id}/photo', [\App\Http\Controllers\App\ProductPhotoController::class, 'storeOrnament'])->middleware('throttle:60,1')->whereNumber('id')->name('ornaments.photo.store');
        Route::delete('ornaments/{id}/photo', [\App\Http\Controllers\App\ProductPhotoController::class, 'removeOrnament'])->whereNumber('id')->name('ornaments.photo.destroy');
        Route::post('ornaments', [OrnamentController::class, 'store'])->middleware('throttle:60,1')->name('ornaments.store');
        Route::patch('ornaments/{product}', [OrnamentController::class, 'update'])->whereNumber('product')->name('ornaments.update');
        Route::post('ornaments/{product}/receive', [OrnamentController::class, 'receive'])->whereNumber('product')->middleware('throttle:120,1')->name('ornaments.receive');
    });

    Route::post('ornaments/{product}/adjust', [OrnamentController::class, 'adjust'])->middleware('perm:inventory.adjust')->whereNumber('product')->name('ornaments.adjust');
    Route::post('ornaments/{product}/transfer', [OrnamentController::class, 'transfer'])->middleware('perm:inventory.transfer')->whereNumber('product')->name('ornaments.transfer');
    Route::get('ornaments/labels', [OrnamentController::class, 'labels'])->middleware('perm:barcode.print')->name('ornaments.labels');
    Route::get('ornaments/lookup', [OrnamentController::class, 'lookup'])->middleware(['perm:pos.sell', 'throttle:240,1'])->name('ornaments.lookup');
});
