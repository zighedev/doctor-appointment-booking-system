<?php

namespace App\Services;

use App\Enums\ScheduleExceptionType;
use App\Models\Clinic;
use App\Models\Doctor;
use App\Models\DoctorSchedule;
use App\Models\ScheduleException;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

class ScheduleExceptionService
{
    public function __construct(
    	private AppointmentSlotGenerator $slotGenerator,
    	private DoctorClinicLockService $doctorClinicLockService
    ) {}


    public function create(Doctor $doctor, Clinic $clinic, array $data): ScheduleException
    {
	    return DB::transaction(function () use ($doctor, $clinic, $data) {

	    	$this->doctorClinicLockService->lock($doctor->id, $clinic->id);

	    	$exceptionDate = Carbon::parse(
			    $data['exception_date'],
			    $clinic->timezone
			)->startOfDay();

			$today = Carbon::today($clinic->timezone);

			if ($exceptionDate->lt($today)) {
			    throw new \InvalidArgumentException(
			        'The exception date cannot be in the past.'
			    );
			}

			$type = $data['type'] instanceof ScheduleExceptionType
			    ? $data['type']
			    : ScheduleExceptionType::from($data['type']);

			if ($type === ScheduleExceptionType::SPECIAL_HOURS) {
			    $hasActiveSchedule = DoctorSchedule::query()
			        ->where('doctor_id', $doctor->id)
			        ->where('clinic_id', $clinic->id)
			        ->where('day_of_week', $exceptionDate->dayOfWeekIso)
			        ->where('is_active', true)
			        ->exists();

			    if (! $hasActiveSchedule) {
			        throw new \InvalidArgumentException(
			            'Special hours require an active weekly schedule for the same weekday and clinic.'
			        );
			    }
			}	    	

	        $exception = new ScheduleException($data);

	        $exception->doctor()->associate($doctor);
	        $exception->clinic()->associate($clinic);

	        $exception->save();

	        $this->slotGenerator->syncDate(
	            $doctor->id,
	            $clinic->id,
	            $exception->exception_date->toDateString()
	        );

	        return $exception->refresh();
	    });
	}

    public function update(ScheduleException $exception, array $data): ScheduleException
    {
    	return DB::transaction(function () use ($exception, $data) {

    		// Read identifiers without acquiring a row lock.
		    $exceptionReference = ScheduleException::query()
		        ->select(['id', 'doctor_id', 'clinic_id'])
		        ->findOrFail($exception->id);

		    // Lock the doctor-clinic association first.
		    $this->doctorClinicLockService->lock(
		        $exceptionReference->doctor_id,
		        $exceptionReference->clinic_id
		    );

		    // Lock the exception after the association.
		    $exception = ScheduleException::query()
		        ->lockForUpdate()
		        ->findOrFail($exceptionReference->id);

	        if (
			    isset($data['exception_date'])
			    && Carbon::parse($data['exception_date'], $exception->clinic->timezone)->toDateString()
			        !== $exception->exception_date->toDateString()
			) {
			    throw new \InvalidArgumentException(
			        'The exception date cannot be changed after creation.'
			    );
			}

		    $type = $data['type'] ?? $exception->type;

			$type = $type instanceof ScheduleExceptionType
			    ? $type
			    : ScheduleExceptionType::from($type);

			if ($type === ScheduleExceptionType::SPECIAL_HOURS) {
			    $hasActiveSchedule = DoctorSchedule::query()
			        ->where('doctor_id', $exception->doctor_id)
			        ->where('clinic_id', $exception->clinic_id)
			        ->where(
			            'day_of_week',
			            Carbon::parse(
						    $exception->exception_date->toDateString(),
						    $exception->clinic->timezone
						)->dayOfWeekIso
			        )
			        ->where('is_active', true)
			        ->exists();

			    if (! $hasActiveSchedule) {
			        throw new \InvalidArgumentException(
			            'Special hours require an active weekly schedule for the same weekday and clinic.'
			        );
			    }
			}

			if ($type === ScheduleExceptionType::CLOSED) {
			    $data['start_time'] = null;
			    $data['end_time'] = null;
			}

	        $exception->update($data);

	        $this->slotGenerator->syncDate(
	            $exception->doctor_id,
	            $exception->clinic_id,
	            $exception->exception_date->toDateString()
	        );

	        return $exception->refresh();
	    });
    }

    public function delete(ScheduleException $exception): void
	{
	    DB::transaction(function () use ($exception) {
	        
	        // Read identifiers without acquiring a row lock.
		    $exceptionReference = ScheduleException::query()
		        ->select(['id', 'doctor_id', 'clinic_id'])
		        ->findOrFail($exception->id);

		    // Lock the doctor-clinic association first.
		    $this->doctorClinicLockService->lock(
		        $exceptionReference->doctor_id,
		        $exceptionReference->clinic_id
		    );

		    // Lock the exception after the association.
		    $exception = ScheduleException::query()
		        ->lockForUpdate()
		        ->findOrFail($exceptionReference->id);

	        $doctorId = $exception->doctor_id;
	        $clinicId = $exception->clinic_id;
	        $date = $exception->exception_date->toDateString();

	        $exception->delete();

	        $this->slotGenerator->syncDate($doctorId, $clinicId, $date);
	    });
	}

}
