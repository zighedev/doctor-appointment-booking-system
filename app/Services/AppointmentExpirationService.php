<?php

namespace App\Services;

use App\Enums\AppointmentStatus;
use App\Enums\PaymentStatus;
use App\Models\Appointment;
use App\Models\AppointmentSlot;
use Illuminate\Support\Facades\DB;

class AppointmentExpirationService
{
    public function __construct(
        private AppointmentSlotGenerator $slotGenerator,
        private DoctorClinicLockService $doctorClinicLockService
    ) {}

    public function expire(Appointment $appointment): bool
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
                ->with('appointmentSlot')
                ->lockForUpdate()
                ->findOrFail($appointment->id);

            if (! in_array($appointment->status, [
                AppointmentStatus::PENDING,
                AppointmentStatus::AWAITING_PAYMENT,
            ], true)) {
                return false;
            }

            if (! $appointment->expires_at || now()->lessThan($appointment->expires_at)) {
                return false;
            }

            if (! $appointment->canTransitionTo(AppointmentStatus::EXPIRED)) {
                return false;
            }

            $appointment->status = AppointmentStatus::EXPIRED;
            $appointment->expires_at = null;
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

            return true;
        });
    }
}
