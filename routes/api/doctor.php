<?php

use App\Http\Controllers\Api\DoctorController;
use App\Http\Controllers\Api\DoctorScheduleController;
use App\Http\Controllers\Api\ScheduleExceptionController;

Route::middleware(['auth:sanctum', 'role:doctor'])
    ->prefix('doctor')
    ->group(function () {

        Route::get('profile', [DoctorController::class, 'myProfile']);
        Route::patch('profile', [DoctorController::class, 'updateMyProfile']);
        Route::get('clinics', [DoctorController::class, 'clinics']);
        Route::patch(
            'appointment-availability',
            [DoctorController::class, 'updateAppointmentAvailability']
        );

        // Doctor schedules
        Route::post('clinics/{clinic}/schedules', [DoctorScheduleController::class, 'store']);
        Route::patch('schedules/{schedule}', [DoctorScheduleController::class, 'update']);
        Route::delete('schedules/{schedule}', [DoctorScheduleController::class, 'destroy']);

        // Schedule exceptions
        Route::post('clinics/{clinic}/schedule-exceptions', [ScheduleExceptionController::class, 'store']);
        Route::patch('schedule-exceptions/{exception}',[ScheduleExceptionController::class, 'update']);
        Route::delete('schedule-exceptions/{exception}', [ScheduleExceptionController::class, 'destroy']);

    });
    