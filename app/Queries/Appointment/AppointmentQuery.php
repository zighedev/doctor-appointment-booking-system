<?php

namespace App\Queries\Appointment;

use App\Models\Appointment;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;

class AppointmentQuery
{
    public function forUser(User $user): Builder
    {
        $query = Appointment::query();

        if ($user->isAdmin()) {
            return $query;
        }

        if ($user->isPatient()) {
            return $query->where('patient_id', $user->patient?->id);
        }

        if ($user->isDoctor()) {
            return $query->whereHas('appointmentSlot', function (Builder $q) use ($user) {
                $q->where('doctor_id', $user->doctor?->id);
            });
        }

        if ($user->isReceptionist()) {
            $clinicIds = $user->clinicStaff()
                ->where('is_active', true)
                ->pluck('clinic_id');

            return $query->whereHas('appointmentSlot', function (Builder $q) use ($clinicIds) {
                $q->whereIn('clinic_id', $clinicIds);
            });
        }

        return $query->whereRaw('1 = 0');
    }
}
