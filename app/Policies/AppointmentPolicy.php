<?php

namespace App\Policies;

use App\Models\Appointment;
use App\Models\User;

class AppointmentPolicy
{
    private function isActive(User $user): bool
    {
        return $user->is_active;
    }

    /**
     * Determine whether the user can view any appointments.
     */
    public function viewAny(User $user): bool
    {
        return $this->isActive($user) && (
            $user->isPatient()
            || $user->isDoctor()
            || $user->isReceptionist()
            || $user->isAdmin()
        );
    }

    /**
     * Determine whether the user can view the appointment.
     */
    public function view(User $user, Appointment $appointment): bool
    {
        if (! $this->isActive($user)) {
            return false;
        }
        
         // Admin can view any appointment.
        if ($user->isAdmin()) {
            return true;
        }

        // Patient can view their own appointments.
        if ($user->isPatient()) {
            return $appointment->patient_id === $user->patient?->id;
        }

        // Doctor can view appointments assigned to them.
        if ($user->isDoctor()) {
            return $appointment->appointmentSlot?->doctor_id === $user->doctor?->id;
        }

        // Receptionist can view appointments in their active clinics.
        if ($user->isReceptionist()) {
            return $user->clinicStaff()
                ->where('is_active', true)
                ->whereHas('clinic', function ($query) use ($appointment) {
                    $query->where('clinics.id', $appointment->appointmentSlot?->clinic_id);
                })
                ->exists();
        }

        return false;
    }

    /**
     * Determine whether the user can create appointments.
     */
    public function create(User $user): bool
    {
        return $this->isActive($user) && (
            $user->isPatient()
            || $user->isReceptionist()
            || $user->isAdmin()
        );
    }

    /**
     * Determine whether the user can update the appointment.
     */
    public function update(User $user, Appointment $appointment): bool
    {
        return false;
    }

    /**
     * Determine whether the user can delete the appointment.
     */
    public function delete(User $user, Appointment $appointment): bool
    {
        return false;
    }

    /**
     * Determine whether the user can restore the appointment.
     */
    public function restore(User $user, Appointment $appointment): bool
    {
        return false;
    }

    /**
     * Determine whether the user can permanently delete the appointment.
     */
    public function forceDelete(User $user, Appointment $appointment): bool
    {
        return false;
    }

    /**
     * Determine whether the user can cancel the appointment.
     */
    public function cancel(User $user, Appointment $appointment): bool
    {
        if (! $this->isActive($user)) {
            return false;
        }

        if ($user->isAdmin()) {
            return true;
        }

        if ($user->isPatient()) {
            return $appointment->patient_id === $user->patient?->id;
        }

        if ($user->isDoctor()) {
            return $appointment->appointmentSlot?->doctor_id === $user->doctor?->id;
        }
        
        if ($user->isReceptionist()) {
            return $user->clinicStaff()
                ->where('is_active', true)
                ->whereHas('clinic', function ($query) use ($appointment) {
                    $query->where('clinics.id', $appointment->appointmentSlot?->clinic_id);
                })
                ->exists();
        }

        return false;
    }

    /**
     * Determine whether the user can reschedule the appointment.
     */
    public function reschedule(User $user, Appointment $appointment): bool
    {
        if (! $this->isActive($user)) {
            return false;
        }

        if ($user->isAdmin()) {
            return true;
        }

        if ($user->isPatient()) {
            return $appointment->patient_id === $user->patient?->id;
        }

        if ($user->isDoctor()) {
            return $appointment->appointmentSlot?->doctor_id === $user->doctor?->id;
        }

        if ($user->isReceptionist()) {
            return $user->clinicStaff()
                ->where('is_active', true)
                ->where('clinic_id', $appointment->appointmentSlot?->clinic_id)
                ->exists();
        }

        return false;
    }

    /**
     * Determine whether the user can confirm the appointment.
     */
    public function confirm(User $user, Appointment $appointment): bool
    {
        return $this->canManageAppointment($user, $appointment);
    }

    /**
     * Determine whether the user can reject the appointment.
     */
    public function reject(User $user, Appointment $appointment): bool
    {
        return $this->canManageAppointment($user, $appointment);
    }

    /**
     * Determine whether the user can check in the appointment.
     */
    public function checkIn(User $user, Appointment $appointment): bool
    {
        if (! $this->isActive($user)) {
            return false;
        }

        if ($user->isAdmin()) {
            return true;
        }

        if ($user->isDoctor()) {
            return $appointment->appointmentSlot?->doctor_id === $user->doctor?->id
                && $user->doctor?->clinics()
                    ->where('clinics.id', $appointment->appointmentSlot->clinic_id)
                    ->wherePivot('is_active', true)
                    ->exists();
        }

        if ($user->isReceptionist()) {
            return $user->clinicStaff()
                ->where('is_active', true)
                ->where('clinic_id', $appointment->appointmentSlot?->clinic_id)
                ->exists();
        }
        return false;
    }

    /**
     * Determine whether the user can start the appointment.
     */
    public function start(User $user, Appointment $appointment): bool
    {
        if (! $this->isActive($user)) {
            return false;
        }

        if (! $user->isDoctor()) {
            return false;
        }

        return $appointment->appointmentSlot?->doctor_id === $user->doctor?->id
            && $user->doctor?->clinics()
                ->where('clinics.id', $appointment->appointmentSlot->clinic_id)
                ->wherePivot('is_active', true)
                ->exists();
    }

    /**
     * Determine whether the user can complete the appointment.
     */
    public function complete(User $user, Appointment $appointment): bool
    {
        if (! $this->isActive($user)) {
            return false;
        }

        if (! $user->isDoctor()) {
            return false;
        }

        return $appointment->appointmentSlot?->doctor_id === $user->doctor?->id
            && $user->doctor?->clinics()
                ->where('clinics.id', $appointment->appointmentSlot->clinic_id)
                ->wherePivot('is_active', true)
                ->exists();
    }
    

    private function canManageAppointment(User $user, Appointment $appointment): bool
    {
        if (! $this->isActive($user)) {
            return false;
        }

        if ($user->isAdmin()) {
            return true;
        }

        if ($user->isDoctor()) {
            return $appointment->appointmentSlot?->doctor_id === $user->doctor?->id;
        }

        if ($user->isReceptionist()) {
            return $user->clinicStaff()
                ->where('is_active', true)
                ->where('clinic_id', $appointment->appointmentSlot?->clinic_id)
                ->exists();
        }

        return false;
    }
}
