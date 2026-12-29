<?php

namespace App\Services;

use App\Enums\AppointmentStatus;
use App\Models\Appointment;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class AppointmentCheckInService
{
    public function __construct(
        private DoctorClinicLockService $doctorClinicLockService
    ) {}


    public function checkIn(Appointment $appointment, User $user): Appointment
    {
        return DB::transaction(function () use ($appointment, $user) {

            $appointment = Appointment::query()
                ->with('appointmentSlot')
                ->findOrFail($appointment->id);

            // Lock the doctor-clinic association first.
            $this->doctorClinicLockService->lock(
                $appointment->appointmentSlot->doctor_id,
                $appointment->appointmentSlot->clinic_id
            );

            $appointment = Appointment::query()
                ->with(['appointmentSlot.clinic'])
                ->lockForUpdate()
                ->findOrFail($appointment->id);

            if (! $user->is_active) {
                throw ValidationException::withMessages([
                    'user' => 'Your account is inactive.',
                ]);
            }

            if (! $appointment->canTransitionTo(AppointmentStatus::CHECKED_IN)) {
                throw ValidationException::withMessages([
                    'appointment' => 'This appointment cannot transition to checked-in.',
                ]);
            }

            $clinicId = $appointment->appointmentSlot->clinic_id;

            $hasAccess = match (true) {
                $user->isAdmin() => true,
                
                $user->isDoctor() => $user->doctor()
                    ->whereKey($appointment->appointmentSlot->doctor_id)
                    ->whereHas('clinics', function ($query) use ($clinicId) {
                        $query->where('clinics.id', $clinicId)
                            ->where('clinic_doctor.is_active', true);
                    })
                    ->exists(),

                $user->isReceptionist() => $user->clinics()
                    ->where('clinics.id', $clinicId)
                    ->where('clinic_staff.is_active', true)
                    ->exists(),

                default => false,
            };

            if (! $hasAccess) {
                throw ValidationException::withMessages([
                    'user' => 'You are not authorized to check in this appointment.',
                ]);
            }

            $slot = $appointment->appointmentSlot;
            $clinic = $slot->clinic;

            if (! $clinic->is_active) {
                throw ValidationException::withMessages([
                    'clinic' => 'This clinic is inactive.',
                ]);
            }

            $endDateTime = Carbon::parse(
                $slot->slot_date->toDateString() . ' ' . $slot->end_time,
                $clinic->timezone
            );

            if (now($clinic->timezone)->greaterThanOrEqualTo($endDateTime)) {
                throw ValidationException::withMessages([
                    'appointment' => 'The check-in time window has ended.',
                ]);
            }
            
            $appointment->fill([
                'status' => AppointmentStatus::CHECKED_IN,
                'checked_in_at' => now('UTC'),
                'expires_at' => null,
            ]);

            $appointment->checked_in_by_id = $user->id;

            $appointment->save();

            return $appointment->refresh();
        });
    }
}