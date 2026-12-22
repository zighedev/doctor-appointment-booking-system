<?php

namespace App\Services;

use App\Enums\AppointmentStatus;
use App\Enums\PaymentStatus;
use App\Models\Appointment;
use App\Models\AppointmentSlot;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class AppointmentCancellationService
{
    public function __construct(
        private AppointmentSlotGenerator $slotGenerator,
        private DoctorClinicLockService $doctorClinicLockService
    ) {}

    public function cancel(
        Appointment $appointment,
        User $cancelledBy,
        ?string $reason = null
    ): Appointment {
        return DB::transaction(function () use ($appointment, $cancelledBy, $reason) {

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
                ->with(['patient', 'appointmentSlot.clinic'])
                ->lockForUpdate()
                ->findOrFail($appointment->id);

            if (! $appointment->canTransitionTo(AppointmentStatus::CANCELLED)) {
                throw ValidationException::withMessages([
                    'appointment' => 'This appointment cannot be cancelled from its current status.',
                ]);
            }

            $isPatient = $appointment->patient->user_id === $cancelledBy->id;

            if ($isPatient) {
                $slot = $appointment->appointmentSlot;
                $clinic = $slot->clinic;

                $cutoffTime = Carbon::parse(
                    $slot->slot_date->toDateString() . ' ' . $slot->start_time,
                    $clinic->timezone
                )->subHours($clinic->cancellation_cutoff_hours);

                if (now($clinic->timezone)->greaterThanOrEqualTo($cutoffTime)) {
                    throw ValidationException::withMessages([
                        'appointment' => 'The cancellation deadline has passed.',
                    ]);
                }
            }

            $appointment->fill([
                'status' => AppointmentStatus::CANCELLED,
                'cancelled_at' => now(),
                'cancellation_reason' => $reason,
                'expires_at' => null,
            ]);

            $appointment->cancelled_by_id = $cancelledBy->id;

            $appointment->save();
            
            $appointment->payments()
                ->where('status', PaymentStatus::PENDING->value)
                ->lockForUpdate()
                ->get()
                ->each(function ($payment) {
                    $payment->status = PaymentStatus::CANCELLED;
                    $payment->cancelled_at = now();
                    $payment->save();
                });

            $slot = $appointment->appointmentSlot;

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
