<?php

use App\Http\Controllers\App\ReportController;
use Illuminate\Support\Facades\Route;

/*
 * Module 9 - reports. Included inside the `app.` group of routes/web.php. Reading is reports.view; CSV export needs
 * reports.export as well (and is audited). The mortgage report also needs the business feature `mortgage`.
 * Branch scope (owner: any branch or all; others: their own branch only) is enforced by App\Support\Reports\ReportScope.
 */

Route::middleware('perm:reports.view')->group(function () {
    Route::get('reports', [ReportController::class, 'index'])->name('reports.index');
    Route::get('reports/sales', [ReportController::class, 'sales'])->name('reports.sales');
    Route::get('reports/stock', [ReportController::class, 'stock'])->name('reports.stock');
    Route::get('reports/dues', [ReportController::class, 'dues'])->name('reports.dues');
    Route::get('reports/old-gold', [ReportController::class, 'oldGold'])->name('reports.oldGold');
    Route::get('reports/daily', [ReportController::class, 'daily'])->name('reports.daily');
    Route::get('reports/mortgage', [ReportController::class, 'mortgage'])->middleware('feature:mortgage')->name('reports.mortgage');

    Route::middleware(['perm:reports.export', 'throttle:30,1'])->group(function () {
        foreach (['sales' => 'sales', 'stock' => 'stock', 'dues' => 'dues', 'old-gold' => 'oldGold', 'daily' => 'daily'] as $path => $key) {
            Route::get("reports/{$path}/export", [ReportController::class, 'export'])->defaults('report', $key)->name("reports.{$key}.export");
        }
        Route::get('reports/mortgage/export', [ReportController::class, 'export'])->middleware('feature:mortgage')->defaults('report', 'mortgage')->name('reports.mortgage.export');
    });
});
