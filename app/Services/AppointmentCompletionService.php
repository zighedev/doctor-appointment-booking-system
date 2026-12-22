<?php

namespace App\Services;

use App\Enums\AppointmentStatus;
use App\Models\Appointment;
use App\Models\AppointmentSlot;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class AppointmentCompletionService
{
    public function __construct(
        private DoctorClinicLockService $doctorClinicLockService
    ) {}


    public function complete(
        Appointment $appointment,
        User $user,
        ?string $doctorNotes = null
    ): Appointment {
        return DB::transaction(function () use ($appointment, $user, $doctorNotes) {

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
                ->with(['appointmentSlot.clinic', 'appointmentSlot.doctor'])
                ->lockForUpdate()
                ->findOrFail($appointment->id);

            if (! $user->is_active) {
                throw ValidationException::withMessages([
                    'user' => 'Your account is inactive.',
                ]);
            }

            $doctor = $appointment->appointmentSlot->doctor;

            if (! $user->isDoctor() || $doctor->user_id !== $user->id) {
                throw ValidationException::withMessages([
                    'user' => 'Only the appointment doctor can complete the consultation.',
                ]);
            }

            $clinic = $appointment->appointmentSlot->clinic;

            if (! $clinic->is_active) {
                throw ValidationException::withMessages([
                    'clinic' => 'This clinic is inactive.',
                ]);
            }

            $hasActiveAssociation = $doctor->clinics()
                ->where('clinics.id', $appointment->appointmentSlot->clinic_id)
                ->where('clinic_doctor.is_active', true)
                ->exists();

            if (! $hasActiveAssociation) {
                throw ValidationException::withMessages([
                    'doctor' => 'The doctor is not actively associated with this clinic.',
                ]);
            }

            if (! $appointment->canTransitionTo(AppointmentStatus::COMPLETED)) {
                throw ValidationException::withMessages([
                    'appointment' => 'This appointment cannot transition to completed.',
                ]);
            }

            $appointment->update([
                'status' => AppointmentStatus::COMPLETED,
                'completed_at' => now('UTC'),
                ...($doctorNotes !== null ? ['doctor_notes' => $doctorNotes] : []),
            ]);

            return $appointment->refresh();
        });
    }
}
