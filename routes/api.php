<?php

use App\Http\Controllers\Api\V1\AppointmentController;
use App\Http\Controllers\Api\V1\AuthController;
use App\Http\Controllers\Api\V1\AvailabilityController;
use App\Http\Controllers\Api\V1\CustomerController;
use App\Http\Controllers\Api\V1\TechnicianController;
use App\Http\Controllers\Api\V1\VehicleController;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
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
            DB::connection()->getPdo();
            $dbStatus = 'ok';
        } catch (Exception $e) {
            $dbStatus = 'error';
        }

        // Check cache
        try {
            Cache::store('redis')->put('health_check', 'ok', 5);
            $cacheStatus = Cache::store('redis')->get('health_check') === 'ok' ? 'ok' : 'error';
        } catch (Exception $e) {
            $cacheStatus = 'error';
        }

        // Determine overall status
        $overallStatus = ($dbStatus === 'ok' && $cacheStatus === 'ok') ? 'ok' : 'degraded';
        $httpCode = ($overallStatus === 'ok') ? 200 : 503;

        return response()->json([
            'status' => $overallStatus,
            'db' => $dbStatus,
            'cache' => $cacheStatus,
        ], $httpCode);
    })->name('health');

    // ── Authentication (public — rate limited) ────────────────
    Route::post('/login', [AuthController::class, 'login'])
        ->name('login')
        ->middleware('throttle:60,1');

    // ── Availability (public read — rate limited) ─────────────
    Route::prefix('availability')->name('availability.')->middleware('throttle:60,1')->group(function () {
        Route::get('/slots', [AvailabilityController::class, 'slots'])->name('slots');
        Route::get('/technicians', [AvailabilityController::class, 'technicians'])->name('technicians');
        Route::get('/service-bays', [AvailabilityController::class, 'serviceBays'])->name('service-bays');
    });

    // ── Customer registration (public — rate limited) ─────────
    Route::post('/customers', [CustomerController::class, 'store'])
        ->name('customers.store')
        ->middleware('throttle:60,1');

    // ── Authenticated routes (300 req/min per user) ──────────
    Route::middleware(['auth:sanctum', 'throttle:300,1'])->group(function () {

        // Auth endpoints
        Route::post('/logout', [AuthController::class, 'logout'])->name('logout');
        Route::get('/me', [AuthController::class, 'me'])->name('me');

        // Appointments
        Route::prefix('appointments')->name('appointments.')->group(function () {
            Route::get('/pending', [AppointmentController::class, 'pending'])->name('pending');
            Route::get('/', [AppointmentController::class, 'index'])->name('index');
            Route::post('/', [AppointmentController::class, 'store'])->name('store')->middleware('throttle:30,1');
            Route::get('/{uuid}', [AppointmentController::class, 'show'])->name('show');
            Route::patch('/{uuid}/confirm', [AppointmentController::class, 'confirm'])->name('confirm');
            Route::patch('/{uuid}/cancel', [AppointmentController::class, 'cancel'])->name('cancel');
            Route::patch('/{uuid}/reschedule', [AppointmentController::class, 'reschedule'])->name('reschedule');
        });

        // Customers (authenticated)
        Route::prefix('customers')->name('customers.')->group(function () {
            Route::get('/{uuid}', [CustomerController::class, 'show'])->name('show');
            Route::patch('/{uuid}', [CustomerController::class, 'update'])->name('update');
            Route::post('/{uuid}/vehicles', [VehicleController::class, 'store'])->name('vehicles.store');
            Route::get('/{uuid}/vehicles', [VehicleController::class, 'index'])->name('vehicles.index');
        });

        // Technicians (service_advisor only)
        Route::post('/technicians', [TechnicianController::class, 'store'])
            ->name('technicians.store')
            ->middleware('role:service_advisor');
    });
});
