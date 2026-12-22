<?php

namespace App\Services;

use App\Enums\AppointmentStatus;
use App\Enums\PaymentMethod;
use App\Models\Appointment;
use App\Models\AppointmentSlot;
use App\Services\AppointmentSlotGenerator;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class AppointmentConfirmationService
{
	public function __construct(
	    private AppointmentSlotGenerator $slotGenerator,
        private DoctorClinicLockService $doctorClinicLockService,
        private PaymentService $paymentService
	) {}


	public function confirm(Appointment $appointment): Appointment
	{
		return DB::transaction(function () use ($appointment) {

			$appointmentReference = Appointment::query()
		        ->select(['id', 'appointment_slot_id'])
		        ->findOrFail($appointment->id);

		    $slotReference = AppointmentSlot::query()
		        ->select(['id', 'doctor_id', 'clinic_id'])
		        ->findOrFail($appointmentReference->appointment_slot_id);

		    $this->doctorClinicLockService->lock(
		        $slotReference->doctor_id,
		        $slotReference->clinic_id
		    );

			$appointment = Appointment::query()
			    ->with(['appointmentSlot.clinic'])
			    ->lockForUpdate()
			    ->findOrFail($appointment->id);

			$isFreeAppointment = (float) $appointment->consultation_fee === 0.0;

			$isClinicPayment = in_array($appointment->payment_method, [
			    PaymentMethod::CASH,
			    PaymentMethod::CARD,
			], true);

			$nextStatus = ($isFreeAppointment || $isClinicPayment)
			    ? AppointmentStatus::CONFIRMED
			    : AppointmentStatus::AWAITING_PAYMENT;

			if (! $appointment->canTransitionTo($nextStatus)) {
			    throw ValidationException::withMessages([
			        'appointment' => 'This appointment cannot transition to the requested status.',
			    ]);
			}

			if ($appointment->expires_at && $appointment->expires_at->isPast()) {
			    throw ValidationException::withMessages([
			        'appointment' => 'The appointment confirmation period has expired.',
			    ]);
			}

			$clinic = $appointment->appointmentSlot->clinic;

			if (! $clinic->is_active) {
			    throw ValidationException::withMessages([
			        'clinic' => 'The clinic is inactive and cannot confirm this appointment.',
			    ]);
			}

			$isRemotePayment = in_array($appointment->payment_method, [
			    PaymentMethod::ONLINE,
			    PaymentMethod::BANK_TRANSFER,
			], true);

			if ($isFreeAppointment || $isClinicPayment) {
			    $appointment->status = AppointmentStatus::CONFIRMED;
			    $appointment->confirmed_at = now();
			    $appointment->expires_at = null;
			} else {
			    $appointment->status = AppointmentStatus::AWAITING_PAYMENT;
			    $appointment->expires_at = now()->addMinutes(
			        $clinic->payment_timeout_minutes
			    );
			}

			$appointment->save();

			if (! $isFreeAppointment && $isRemotePayment) {
			    $this->paymentService->createPayment($appointment);
			}

			return $appointment->load([
			    'patient.user',
			    'appointmentSlot.doctor.user',
			    'appointmentSlot.clinic',
			    'payments',
			]);
    	});
	}

	public function reject(Appointment $appointment, ?string $reason = null): Appointment
	{
		return DB::transaction(function () use ($appointment, $reason) {

			$appointmentReference = Appointment::query()
		        ->select(['id', 'appointment_slot_id'])
		        ->findOrFail($appointment->id);

		    $slotReference = AppointmentSlot::query()
		        ->select(['id', 'doctor_id', 'clinic_id'])
		        ->findOrFail($appointmentReference->appointment_slot_id);

		    $this->doctorClinicLockService->lock(
		        $slotReference->doctor_id,
		        $slotReference->clinic_id
		    );

			$appointment = Appointment::query()
		    ->with('appointmentSlot')
		    ->lockForUpdate()
		    ->findOrFail($appointment->id);

		    if (! $appointment->canTransitionTo(AppointmentStatus::REJECTED)) {
			    throw ValidationException::withMessages([
			        'appointment' => 'This appointment cannot be rejected from its current status.',
			    ]);
			}

			if ($appointment->expires_at && $appointment->expires_at->isPast()) {
			    throw ValidationException::withMessages([
			        'appointment' => 'The appointment confirmation period has expired.',
			    ]);
			}

			$appointment->status = AppointmentStatus::REJECTED;
			$appointment->rejection_reason = $reason;
			$appointment->expires_at = null;
			$appointment->save();

			$slot = $appointment->appointmentSlot()
			    ->lockForUpdate()
			    ->firstOrFail();

			$this->slotGenerator->syncDate(
			    $slot->doctor_id,
			    $slot->clinic_id,
			    $slot->slot_date->toDateString()
			);

			return $appointment->load([
			    'patient.user',
			    'appointmentSlot.doctor.user',
			    'appointmentSlot.clinic',
			    'payments',
			]);

	    });
	}
}
