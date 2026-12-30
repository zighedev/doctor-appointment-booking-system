<?php

use Illuminate\Support\Facades\Route;
use App\Http\Controllers\Api\AppointmentController;
use App\Http\Controllers\Api\ClinicController;
use App\Http\Controllers\Api\DoctorController;
use App\Http\Controllers\Api\ProfileController;
use App\Http\Controllers\Api\SpecialtyController;

Route::middleware('auth:sanctum')->group(function () {

    Route::get('profile', [ProfileController::class, 'show']);
    Route::patch('profile', [ProfileController::class, 'update']);

    // Specialty listing and details.
    Route::get('specialties', [SpecialtyController::class, 'index']);
    Route::get('specialties/{specialty}', [SpecialtyController::class, 'show']);

    // Clinic listing and details.
    Route::get('clinics', [ClinicController::class, 'index']);
    Route::get('clinics/{clinic}', [ClinicController::class, 'show']);

    // Doctor listing and details.
    Route::get('doctors', [DoctorController::class, 'index']);
    Route::get('doctors/{doctor}', [DoctorController::class, 'show']);

    // Appointment
    Route::get('appointments', [AppointmentController::class, 'index']);
    Route::get('appointments/{appointment}', [AppointmentController::class, 'show']);
    Route::post('appointments', [AppointmentController::class, 'store']);
    Route::post('appointments/{appointment}/cancel', [AppointmentController::class, 'cancel']);
    Route::post('appointments/{appointment}/confirm', [AppointmentController::class, 'confirm']);
    Route::post('appointments/{appointment}/reject', [AppointmentController::class, 'reject']);
    Route::post('appointments/{appointment}/check-in', [AppointmentController::class,'checkIn']);
    Route::post('appointments/{appointment}/start', [AppointmentController::class,'start']);
    Route::post('appointments/{appointment}/complete', [AppointmentController::class, 'complete']);
    Route::post('appointments/{appointment}/reschedule', [AppointmentController::class, 'reschedule']);
});