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
     * Determine whether the user can view any models.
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
     * Determine whether the user can view the model.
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
        if ($user->isPatient() && $appointment->patient?->user_id === $user->id) {
            return true;
        }

        // Doctor can view appointments assigned to them.
        if ($user->isDoctor() && $appointment->appointmentSlot?->doctor?->user_id === $user->id) {
            return true;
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
     * Determine whether the user can create models.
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
     * Determine whether the user can update the model.
     */
    public function update(User $user, Appointment $appointment): bool
    {
        return false;
    }

    /**
     * Determine whether the user can delete the model.
     */
    public function delete(User $user, Appointment $appointment): bool
    {
        return false;
    }

    /**
     * Determine whether the user can restore the model.
     */
    public function restore(User $user, Appointment $appointment): bool
    {
        return false;
    }

    /**
     * Determine whether the user can permanently delete the model.
     */
    public function forceDelete(User $user, Appointment $appointment): bool
    {
        return false;
    }
}
