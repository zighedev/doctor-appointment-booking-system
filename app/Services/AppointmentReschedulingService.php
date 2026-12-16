<?php

namespace App\Services;

use App\Enums\AppointmentStatus;
use App\Enums\AppointmentSlotStatus;
use App\Models\Appointment;
use App\Models\AppointmentRescheduling;
use App\Models\AppointmentSlot;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class AppointmentReschedulingService
{
    public function __construct(
        private AppointmentSlotGenerator $slotGenerator,
        private DoctorClinicLockService $doctorClinicLockService,
    ) {}


    public function reschedule(
        Appointment $appointment,
        AppointmentSlot $newSlot,
        User $changedBy,
        ?string $reason = null
    ): Appointment {
        return DB::transaction(function () use ($appointment, $newSlot, $changedBy, $reason) {

            $appointmentReference = Appointment::query()
                ->select(['id', 'appointment_slot_id'])
                ->findOrFail($appointment->id);

            $slotReferences = AppointmentSlot::query()
                ->whereIn('id', [
                    $appointmentReference->appointment_slot_id,
                    $newSlot->id,
                ])
                ->orderBy('id')
                ->get(['id', 'doctor_id', 'clinic_id'])
                ->keyBy('id');

            $oldSlotReference = $slotReferences->get($appointmentReference->appointment_slot_id);
            $newSlotReference = $slotReferences->get($newSlot->id);

            if (! $oldSlotReference || ! $newSlotReference) {
                throw ValidationException::withMessages([
                    'slot' => 'One of the selected appointment slots does not exist.',
                ]);
            }

            if (
                $oldSlotReference->doctor_id !== $newSlotReference->doctor_id ||
                $oldSlotReference->clinic_id !== $newSlotReference->clinic_id
            ) {
                throw ValidationException::withMessages([
                    'new_slot' => 'The new slot must belong to the same doctor and clinic.',
                ]);
            }

            $this->doctorClinicLockService->lock(
                $oldSlotReference->doctor_id,
                $oldSlotReference->clinic_id
            );

            $appointment = Appointment::query()
                ->with('patient', 'appointmentSlot.clinic')
                ->lockForUpdate()
                ->findOrFail($appointment->id);

            if (! in_array($appointment->status, [
                AppointmentStatus::PENDING,
                AppointmentStatus::AWAITING_PAYMENT,
                AppointmentStatus::CONFIRMED,
            ], true)) {
                throw ValidationException::withMessages([
                    'appointment' => 'This appointment cannot be rescheduled.',
                ]);
            }

            if ((int) $appointment->appointment_slot_id === (int) $newSlot->id) {
                throw ValidationException::withMessages([
                    'new_slot' => 'The new slot must be different from the current slot.',
                ]);
            }

            $oldSlot = $appointment->appointmentSlot;

            $slots = AppointmentSlot::query()
                ->with(['doctor.user', 'clinic'])
                ->whereIn('id', [
                    $oldSlot->id,
                    $newSlot->id,
                ])
                ->orderBy('id')
                ->lockForUpdate()
                ->get()
                ->keyBy('id');

            $oldSlot = $slots->get($oldSlot->id);
            $newSlot = $slots->get($newSlot->id);

            if (! $oldSlot || ! $newSlot) {
                throw ValidationException::withMessages([
                    'slot' => 'One of the selected appointment slots does not exist.',
                ]);
            }

            if (
                (int) $oldSlot->doctor_id !== (int) $oldSlotReference->doctor_id ||
                (int) $oldSlot->clinic_id !== (int) $oldSlotReference->clinic_id ||
                (int) $newSlot->doctor_id !== (int) $newSlotReference->doctor_id ||
                (int) $newSlot->clinic_id !== (int) $newSlotReference->clinic_id
            ) {
                throw ValidationException::withMessages([
                    'slot' => 'One of the selected appointment slots has changed. Please try again.',
                ]);
            }

            if ((int) $appointment->appointment_slot_id !== (int) $oldSlot->id) {
                throw ValidationException::withMessages([
                    'appointment' => 'The appointment slot has changed. Please try again.',
                ]);
            }            

            if (! $oldSlot->appointment()->whereKey($appointment->id)->exists()) {
                throw ValidationException::withMessages([
                    'appointment' => 'The current appointment slot is not correctly assigned.',
                ]);
            }

            $isPatient = $appointment->patient->user_id === $changedBy->id;

            if ($isPatient) {
                $clinic = $oldSlot->clinic;

                $cutoffTime = Carbon::parse(
                    $oldSlot->slot_date->toDateString() . ' ' . $oldSlot->start_time,
                    $clinic->timezone
                )->subHours($clinic->reschedule_cutoff_hours);

                if (now($clinic->timezone)->greaterThanOrEqualTo($cutoffTime)) {
                    throw ValidationException::withMessages([
                        'appointment' => 'The rescheduling deadline has passed.',
                    ]);
                }
            }

            if (
                (int) $newSlot->doctor_id !== (int) $oldSlot->doctor_id ||
                (int) $newSlot->clinic_id !== (int) $oldSlot->clinic_id
            ) {
                throw ValidationException::withMessages([
                    'new_slot' => 'The new slot must belong to the same doctor and clinic.',
                ]);
            }

            if (! $newSlot->canBeBooked()) {
                throw ValidationException::withMessages([
                    'new_slot' => 'The selected appointment slot is no longer available.',
                ]);
            }

            $clinic = $newSlot->clinic;

            $newSlotDateTime = Carbon::parse(
                $newSlot->slot_date->toDateString() . ' ' . $newSlot->start_time,
                $clinic->timezone
            );

            if ($newSlotDateTime->lessThanOrEqualTo(now($clinic->timezone))) {
                throw ValidationException::withMessages([
                    'new_slot' => 'The selected appointment slot is in the past.',
                ]);
            }

            $doctor = $newSlot->doctor;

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

            $clinic = $newSlot->clinic;

            if (! $clinic->is_active) {
                throw ValidationException::withMessages([
                    'clinic' => 'The clinic is inactive.',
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

            $appointment->appointment_slot_id = $newSlot->id;
            $appointment->save();

            $newSlot->update([
                'status' => AppointmentSlotStatus::BOOKED,
            ]);

            $this->slotGenerator->syncDate(
                $oldSlot->doctor_id,
                $oldSlot->clinic_id,
                $oldSlot->slot_date->toDateString()
            );

            $rescheduling = new AppointmentRescheduling([
                'reason' => $reason,
            ]);

            $rescheduling->old_slot_id = $oldSlot->id;
            $rescheduling->new_slot_id = $newSlot->id;
            $rescheduling->changed_by_id = $changedBy->id;

            $appointment->reschedulings()->save($rescheduling);

            return $appointment->load([
                'patient.user',
                'appointmentSlot.doctor.user',
                'appointmentSlot.clinic',
                'payments',
                'reschedulings.oldSlot',
                'reschedulings.newSlot',
                'reschedulings.changedBy',
            ]);

        });
    }
}
