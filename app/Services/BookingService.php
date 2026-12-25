<?php

namespace App\Services;

use App\Enums\AppointmentStatus;
use App\Enums\AppointmentSlotStatus;
use App\Enums\BookingConfirmationMode;
use App\Enums\PaymentMethod;
use App\Enums\PaymentPolicy;
use App\Enums\PaymentStatus;
use App\Models\Appointment;
use App\Models\AppointmentSlot;
use App\Models\Patient;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class BookingService
{
    public function __construct(
        private DoctorClinicLockService $doctorClinicLockService
    ){}


    public function createBooking(
        User $bookedBy,
        int $slotId,
        PaymentMethod $paymentMethod,
        ?string $patientNotes = null,
        ?int $patientId = null
    ): Appointment {
        return DB::transaction(function () use (
                $bookedBy, 
                $slotId, 
                $paymentMethod, 
                $patientNotes, 
                $patientId
            ) {
            
            if (! $bookedBy->is_active) {
                throw ValidationException::withMessages([
                    'user' => 'Inactive users cannot create bookings.',
                ]);
            }

            if ($bookedBy->isPatient()) {
                if ($patientId !== null) {
                    throw ValidationException::withMessages([
                        'patient' => 'Patients can only book appointments for themselves.',
                    ]);
                }

                $patient = $bookedBy->patient;
            } elseif ($bookedBy->isReceptionist() || $bookedBy->isAdmin()) {
                if ($patientId === null) {
                    throw ValidationException::withMessages([
                        'patient' => 'A patient must be selected for this booking.',
                    ]);
                }

                $patient = Patient::query()->with('user')->find($patientId);
            } else {
                throw ValidationException::withMessages([
                    'user' => 'You are not allowed to create bookings.',
                ]);
            }

            if (! $patient || ! $patient->user?->is_active) {
                throw ValidationException::withMessages([
                    'patient' => 'The selected patient is unavailable or inactive.',
                ]);
            }

            // Read the slot identifiers without acquiring a row lock.
            $slotReference = AppointmentSlot::query()
                ->select(['id', 'doctor_id', 'clinic_id'])
                ->find($slotId);

            if (! $slotReference) {
                throw ValidationException::withMessages([
                    'slot' => 'The selected appointment slot does not exist.',
                ]);
            }

            // Lock the doctor-clinic association first.
            $this->doctorClinicLockService->lock(
                $slotReference->doctor_id,
                $slotReference->clinic_id
            );

            // Lock and reload the slot after acquiring the association lock.
            $slot = AppointmentSlot::query()
                ->with(['doctor.user', 'clinic'])
                ->lockForUpdate()
                ->find($slotId);

            if (! $slot) {
                throw ValidationException::withMessages([
                    'slot' => 'The selected appointment slot does not exist.',
                ]);
            }

            if (
                $slot->doctor_id !== $slotReference->doctor_id ||
                $slot->clinic_id !== $slotReference->clinic_id
            ) {
                throw ValidationException::withMessages([
                    'slot' => 'The selected appointment slot has changed. Please try again.',
                ]);
            }

            if (! $slot->canBeBooked()) {
                throw ValidationException::withMessages([
                    'slot' => 'The selected appointment slot is no longer available.',
                ]);
            }

            $timezone = $slot->clinic->timezone;

            $slotDateTime = Carbon::parse(
                $slot->slot_date->format('Y-m-d') . ' ' . $slot->start_time,
                $timezone
            );

            if ($slotDateTime->lessThanOrEqualTo(now($timezone))) {
                throw ValidationException::withMessages([
                    'slot' => 'The selected appointment slot is in the past.',
                ]);
            }

            $doctor = $slot->doctor;

            if (! $doctor->user->is_active) {
                throw ValidationException::withMessages([
                    'doctor' => 'The doctor account is inactive.',
                ]);
            }

            if (! $doctor->is_verified) {
                throw ValidationException::withMessages([
                    'doctor' => 'The doctor is not verified.',
                ]);
            }

            if (! $doctor->is_accepting_appointments) {
                throw ValidationException::withMessages([
                    'doctor' => 'The doctor is not currently accepting appointments.',
                ]);
            }

            $clinic = $slot->clinic;

            if (! $clinic->is_active) {
                throw ValidationException::withMessages([
                    'clinic' => 'The clinic is inactive.',
                ]);
            }

            if (
                $bookedBy->isReceptionist()
                && ! $bookedBy->clinics()
                    ->whereKey($clinic->id)
                    ->wherePivot('is_active', true)
                    ->exists()
            ) {
                throw ValidationException::withMessages([
                    'clinic' => 'You are not authorized to create bookings for this clinic.',
                ]);
            }

            $doctorClinic = $doctor->clinics()
                ->whereKey($clinic->id)
                ->wherePivot('is_active', true)
                ->first();

            if (! $doctorClinic) {
                throw ValidationException::withMessages([
                    'clinic' => 'The doctor is not actively associated with this clinic.',
                ]);
            }

            $consultationFee = $doctorClinic->pivot->consultation_fee;

            $isFreeAppointment = (float) $consultationFee === 0.0;

            $isClinicPayment = in_array($paymentMethod, [
                PaymentMethod::CASH,
                PaymentMethod::CARD,
            ], true);

            $isRemotePayment = in_array($paymentMethod, [
                PaymentMethod::ONLINE,
                PaymentMethod::BANK_TRANSFER,
            ], true);

            $isAllowedByPolicy = match ($clinic->payment_policy) {
                PaymentPolicy::PAY_AT_CLINIC => $isClinicPayment,
                PaymentPolicy::ONLINE_ONLY => $isRemotePayment,
                PaymentPolicy::ONLINE_OR_CLINIC => true,
            };

            if (! $clinic->acceptsPaymentMethod($paymentMethod) || ! $isAllowedByPolicy) {
                throw ValidationException::withMessages([
                    'payment_method' => 'The selected payment method is not available at this clinic.',
                ]);
            }

            $now = now();

            if (
                $clinic->booking_confirmation_mode
                === BookingConfirmationMode::MANUAL_CONFIRMATION
            ) {
                $appointmentStatus = AppointmentStatus::PENDING;

                $expiresAt = $now->copy()->addMinutes(
                    $clinic->confirmation_timeout_minutes
                );

                $confirmedAt = null;
            } else {
                if ($isFreeAppointment || $isClinicPayment) {
                    $appointmentStatus = AppointmentStatus::CONFIRMED;

                    $expiresAt = null;
                    $confirmedAt = $now;
                } else {
                    $appointmentStatus = AppointmentStatus::AWAITING_PAYMENT;

                    $expiresAt = $now->copy()->addMinutes(
                        $clinic->payment_timeout_minutes
                    );

                    $confirmedAt = null;
                }
            }

            $appointment = $patient->appointments()->make([
                'status' => $appointmentStatus,
                'payment_method' => $paymentMethod,
                'consultation_fee' => $consultationFee,
                'patient_notes' => $patientNotes,
                'expires_at' => $expiresAt,
                'confirmed_at' => $confirmedAt,
            ]);

            $appointment->bookedBy()->associate($bookedBy);

            $slot->appointment()->save($appointment);

            $slot->update([
                'status' => AppointmentSlotStatus::BOOKED,
            ]);

            if (
                ! $isFreeAppointment
                && $isRemotePayment
                && $appointmentStatus === AppointmentStatus::AWAITING_PAYMENT
            ) {
                $appointment->payments()->create([
                    'amount' => $consultationFee,
                    'payment_method' => $paymentMethod,
                    'status' => PaymentStatus::PENDING,
                ]);
            }

            return $appointment->load([
                'patient.user',
                'appointmentSlot.doctor.user',
                'appointmentSlot.clinic',
            ]);
        });
    }

}
