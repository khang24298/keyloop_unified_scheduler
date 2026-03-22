<?php

use App\Http\Controllers\Api\V1\AppointmentController;
use App\Http\Controllers\Api\V1\AvailabilityController;
use App\Http\Controllers\Api\V1\CustomerController;
use App\Http\Controllers\Api\V1\VehicleController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| API Routes — v1
|--------------------------------------------------------------------------
*/

Route::prefix('v1')->name('v1.')->group(function () {

    // ── Health ────────────────────────────────────────────────
    Route::get('/health', function () {
        $dbStatus = 'error';
        $cacheStatus = 'error';

        // Check database
        try {
            \Illuminate\Support\Facades\DB::connection()->getPdo();
            $dbStatus = 'ok';
        } catch (\Exception $e) {
            $dbStatus = 'error';
        }

        // Check cache
        try {
            \Illuminate\Support\Facades\Cache::store('redis')->put('health_check', 'ok', 5);
            $cacheStatus = \Illuminate\Support\Facades\Cache::store('redis')->get('health_check') === 'ok' ? 'ok' : 'error';
        } catch (\Exception $e) {
            $cacheStatus = 'error';
        }

        // Determine overall status
        $overallStatus = ($dbStatus === 'ok' && $cacheStatus === 'ok') ? 'ok' : 'degraded';
        $httpCode = ($overallStatus === 'ok') ? 200 : 503;

        return response()->json([
            'status' => $overallStatus,
            'db'     => $dbStatus,
            'cache'  => $cacheStatus,
        ], $httpCode);
    })->name('health');

    // ── Availability (public read — rate limited) ─────────────
    Route::prefix('availability')->name('availability.')->middleware('throttle:60,1')->group(function () {
        Route::get('/slots',        [AvailabilityController::class, 'slots'])->name('slots');
        Route::get('/technicians',  [AvailabilityController::class, 'technicians'])->name('technicians');
        Route::get('/service-bays', [AvailabilityController::class, 'serviceBays'])->name('service-bays');
    });

    // ── Authenticated routes (300 req/min per user) ──────────
    Route::middleware(['auth:sanctum', 'throttle:300,1'])->group(function () {

        // Appointments
        Route::prefix('appointments')->name('appointments.')->group(function () {
            Route::get('/',          [AppointmentController::class, 'index'])->name('index');
            Route::post('/',         [AppointmentController::class, 'store'])->name('store')->middleware('throttle:10,1');
            Route::get('/{uuid}',    [AppointmentController::class, 'show'])->name('show');
            Route::patch('/{uuid}/cancel',     [AppointmentController::class, 'cancel'])->name('cancel');
            Route::patch('/{uuid}/reschedule', [AppointmentController::class, 'reschedule'])->name('reschedule');
        });

        // Customers
        Route::prefix('customers')->name('customers.')->group(function () {
            Route::post('/',          [CustomerController::class, 'store'])->name('store');
            Route::get('/{uuid}',     [CustomerController::class, 'show'])->name('show');
            Route::patch('/{uuid}',   [CustomerController::class, 'update'])->name('update');
            Route::post('/{uuid}/vehicles',  [VehicleController::class, 'store'])->name('vehicles.store');
            Route::get('/{uuid}/vehicles',   [VehicleController::class, 'index'])->name('vehicles.index');
        });
    });
});
