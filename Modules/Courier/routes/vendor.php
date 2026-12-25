<?php

use Illuminate\Support\Facades\Route;
use Modules\Courier\app\Http\Controllers\Admin\CourierDispatchController;
use Modules\Courier\app\Http\Controllers\Admin\CourierLocationController;
use Modules\Courier\app\Http\Controllers\Vendor\CourierConfigController;

Route::middleware('seller')->prefix('vendor/courier')->name('vendor.courier.')->group(function () {
    Route::middleware('vendor_delivery_partner_config')->group(function () {
        Route::get('config', [CourierConfigController::class, 'index'])->name('config.index');
        Route::put('config', [CourierConfigController::class, 'update'])->name('config.update');
        Route::post('config/connection-test', [CourierConfigController::class, 'testConnection'])->name('config.connection-test')->middleware('throttle:10,1');
    });

    Route::middleware('vendor_delivery_partner_setup')->group(function () {
        Route::post('dispatch', [CourierDispatchController::class, 'store'])->name('dispatch');
        Route::post('revise', [CourierDispatchController::class, 'revise'])->name('revise');
        Route::post('estimate', [CourierDispatchController::class, 'estimate'])->name('estimate');

        Route::get('locations/stores', [CourierLocationController::class, 'stores'])->name('locations.stores');
        Route::get('locations/cities', [CourierLocationController::class, 'cities'])->name('locations.cities');
        Route::get('locations/zones/{cityId}', [CourierLocationController::class, 'zones'])->name('locations.zones');
        Route::get('locations/areas/{zoneId}', [CourierLocationController::class, 'areas'])->name('locations.areas');
    });

    Route::get('track/{consignmentId}', [CourierDispatchController::class, 'track'])->name('track');
});
