<?php

use App\Http\Controllers\Accounting\AccountingController;
use App\Support\Roles;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth', Roles::middleware(Roles::ACCOUNTING_VIEWERS)])->prefix('contabilidad')->name('accounting.')->group(function () {
    Route::get('/', [AccountingController::class, 'index'])->name('index');
    Route::get('exportar', [AccountingController::class, 'export'])->middleware('throttle:20,1')->name('export');
});

Route::middleware(['auth', Roles::middleware(Roles::ACCOUNTING_EDITORS)])->prefix('contabilidad')->name('accounting.')->group(function () {
    Route::post('traer-datos', [AccountingController::class, 'backfill'])->middleware('throttle:6,1')->name('backfill');
    Route::post('{registration}/factura', [AccountingController::class, 'markSent'])->name('invoice.mark');
    Route::delete('{registration}/factura', [AccountingController::class, 'unmarkSent'])->name('invoice.unmark');
    Route::put('{registration}/datos-factura', [AccountingController::class, 'updateParty'])->name('invoice.party');
});
