<?php

namespace App\Services;

use App\Enums\AppointmentStatus;
use App\Models\Appointment;
use App\Models\AppointmentSlot;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

class AppointmentNoShowService
{
	public function __construct(
	    private DoctorClinicLockService $doctorClinicLockService
	) {}


	public function markAsNoShow(Appointment $appointment): bool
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

			if ($appointment->status !== AppointmentStatus::CONFIRMED) {
			    return false;
			}

			$slot = $appointment->appointmentSlot;
			$clinic = $slot->clinic;

			$endDateTime = Carbon::parse(
			    $slot->slot_date->toDateString() . ' ' . $slot->end_time,
			    $clinic->timezone
			);

			$noShowDeadline = $endDateTime->copy()
			    ->addMinutes($clinic->no_show_grace_period_minutes);

			if (now($clinic->timezone)->lessThan($noShowDeadline)) {
			    return false;
			}

			$appointment->update([
			    'status' => AppointmentStatus::NO_SHOW,
			]);

			return true;

	    });
	}
}
