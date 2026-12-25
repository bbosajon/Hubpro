<?php

use Illuminate\Support\Facades\Route;
use Modules\Courier\app\Http\Controllers\Admin\CourierConfigController;
use Modules\Courier\app\Http\Controllers\Admin\CourierDispatchController;
use Modules\Courier\app\Http\Controllers\Admin\CourierLocationController;

Route::middleware('admin')->prefix('admin/settings/courier')->name('admin.settings.courier.')->group(function () {
    Route::middleware(['delivery_partner_config', 'module:settings.third_party'])->group(function () {
        Route::get('config', [CourierConfigController::class, 'index'])->name('config.index');
        Route::put('config', [CourierConfigController::class, 'update'])->name('config.update');
        Route::post('config/connection-test', [CourierConfigController::class, 'testConnection'])->name('config.connection-test')->middleware('throttle:10,1');
    });

    Route::middleware(['delivery_partner_service', 'module:retail.orders,wholesale.orders'])->group(function () {
        Route::get('locations/stores', [CourierLocationController::class, 'stores'])->name('locations.stores');
        Route::get('locations/cities', [CourierLocationController::class, 'cities'])->name('locations.cities');
        Route::get('locations/zones/{cityId}', [CourierLocationController::class, 'zones'])->name('locations.zones');
        Route::get('locations/areas/{zoneId}', [CourierLocationController::class, 'areas'])->name('locations.areas');

        Route::post('dispatch', [CourierDispatchController::class, 'store'])->name('dispatch');
        Route::post('revise', [CourierDispatchController::class, 'revise'])->name('revise');
        Route::post('estimate', [CourierDispatchController::class, 'estimate'])->name('estimate');
        Route::post('cod-remittance', [CourierDispatchController::class, 'recordCodRemittance'])->name('cod-remittance');
    });

    Route::get('track/{consignmentId}', [CourierDispatchController::class, 'track'])->middleware('module:retail.orders,wholesale.orders')->name('track');
});
