<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class DoctorClinicLockService
{
    public function lock(int $doctorId, int $clinicId): void
    {
        if (DB::transactionLevel() === 0) {
            throw new \LogicException(
                'DoctorClinicLockService::lock() must be called inside a database transaction.'
            );
        }
    
        $doctorClinic = DB::table('clinic_doctor')
            ->where('doctor_id', $doctorId)
            ->where('clinic_id', $clinicId)
            ->lockForUpdate()
            ->first();

        if (! $doctorClinic) {
            throw ValidationException::withMessages([
                'doctor' => 'The doctor is not associated with this clinic.',
            ]);
        }
    }
}
