<?php

use App\Http\Controllers\AdminController;
use App\Http\Controllers\AuthController;
use App\Http\Controllers\AutomationController;
use App\Http\Controllers\DataStreamController;
use App\Http\Controllers\DeviceShareController;
use App\Http\Controllers\MqttHandler;
use App\Http\Controllers\NotificationController;
use App\Http\Controllers\SecretKey;
use App\Http\Controllers\UserController;
use App\Http\Controllers\VirtualPinController;
use App\Http\Controllers\WidgetConfigController;
use App\Models\VirtualPin;
use App\Http\Controllers\LightController;
use Illuminate\Support\Facades\Route;

Route::prefix('v1')->group(function () {
    Route::prefix('users')->group(function () {
        Route::post('/', [UserController::class, 'create'])->middleware('throttle:10,1');
        Route::put('/{id}', [UserController::class, 'update'])->middleware('jwt');
    });

    Route::post('/login', [AuthController::class, 'login'])->middleware('throttle:10,1');
    Route::middleware('jwt')->get('/profile', [AuthController::class, 'profile']);
    Route::middleware('jwt')->post('/logout', [AuthController::class, 'logout']);

    Route::prefix('device-shares')->middleware('jwt')->group(function () {
        Route::get('/incoming', [DeviceShareController::class, 'incoming']);
        Route::post('/join', [DeviceShareController::class, 'joinByCode']);
        Route::get('/device/{deviceId}', [DeviceShareController::class, 'listByDevice']);
        Route::post('/device/{deviceId}/invite', [DeviceShareController::class, 'invite']);
        Route::post('/{shareId}/accept', [DeviceShareController::class, 'accept']);
        Route::post('/{shareId}/decline', [DeviceShareController::class, 'decline']);
        Route::delete('/{shareId}', [DeviceShareController::class, 'revoke']);
    });

    Route::prefix('widget-config')->middleware('jwt')->group(function () {
        Route::get('/', [WidgetConfigController::class, 'show']);
        Route::put('/', [WidgetConfigController::class, 'update']);
    });

    Route::prefix('notifications')->middleware('jwt')->group(function () {
        Route::get('/', [NotificationController::class, 'index']);
        Route::post('/read-all', [NotificationController::class, 'markAllRead']);
        Route::post('/{id}/read', [NotificationController::class, 'markRead']);
    });

    Route::prefix('admin')->middleware(['jwt', 'admin'])->group(function () {
        Route::get('/overview', [AdminController::class, 'overview']);

        Route::get('/users', [AdminController::class, 'listUsers']);
        Route::post('/users', [AdminController::class, 'createUser']);
        Route::put('/users/{id}', [AdminController::class, 'updateUser']);
        Route::delete('/users/{id}', [AdminController::class, 'deleteUser']);

        Route::get('/access', [AdminController::class, 'listAccess']);
        Route::post('/access', [AdminController::class, 'createAccess']);
        Route::put('/access/{id}', [AdminController::class, 'updateAccess']);
        Route::delete('/access/{id}', [AdminController::class, 'deleteAccess']);

        Route::get('/devices', [AdminController::class, 'listDevices']);
        Route::post('/devices', [AdminController::class, 'createDevice']);
        Route::put('/devices/{id}', [AdminController::class, 'updateDevice']);
        Route::delete('/devices/{id}', [AdminController::class, 'deleteDevice']);

        Route::post('/devices/{deviceId}/pins', [AdminController::class, 'createPin']);
        Route::put('/pins/{pinId}', [AdminController::class, 'updatePin']);
        Route::delete('/pins/{pinId}', [AdminController::class, 'deletePin']);
    });

    Route::prefix('secret-keys')->middleware('jwt')->group(function () {
        Route::get('/', [SecretKey::class, 'index']);
        Route::post('/generate', [SecretKey::class, 'generate']);
        Route::delete('/{id}', [SecretKey::class, 'destroy']);
        Route::get('/find/{id}', [SecretKey::class, 'findDeviceById']);
    });

    Route::prefix('virtual-pins')->middleware('jwt')->group(function () {
        Route::post('/create', [VirtualPinController::class, 'create']);
        Route::get('/{device_id}', [VirtualPinController::class, 'index']);
        Route::get('/find/{id}', [VirtualPinController::class, 'find']);
    });

    Route::prefix('data-streams')->middleware('jwt')->group(function () {
        Route::get('/', [DataStreamController::class, 'index']);
        Route::post('/', [DataStreamController::class, 'create']);
    });

    Route::prefix('automation')
        ->middleware('jwt')
        ->group(function () {
            Route::get('/device-infos', [AutomationController::class, 'populateDeviceInfo']);
            Route::get('/', [AutomationController::class, 'index']);
            Route::post('/', [AutomationController::class, 'store']);
            Route::get('/{id}', [AutomationController::class, 'show']);
            Route::put('/{id}', [AutomationController::class, 'update']);
            Route::delete('/{id}', [AutomationController::class, 'destroy']);
            Route::patch('/{id}/toggle', [AutomationController::class, 'toggleStatus']);
            Route::post('/{id}/trigger', [AutomationController::class, 'trigger']);
        });

    Route::get('/mutate-state', [DataStreamController::class, 'mutateState']);
    Route::get('/get-device-state', [DataStreamController::class, 'getDeviceStates']);

    Route::get('/mutate-state-by-key', [DataStreamController::class, 'mutateByApiKey']);

    Route::prefix('mqtt')->middleware('jwt')->group(function () {
        Route::post('/publish', [MqttHandler::class, 'publish']);
    });

    Route::prefix('light')->middleware('api.key')->group(function () {
        Route::get('/on', [LightController::class, 'on']);
        Route::get('/off', [LightController::class, 'off']);
        Route::get('/status', [LightController::class, 'status']);
    });
});
