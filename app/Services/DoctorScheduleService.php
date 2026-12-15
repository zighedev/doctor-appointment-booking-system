<?php

namespace App\Services;

use App\Enums\ScheduleExceptionType;
use App\Models\Clinic;
use App\Models\Doctor;
use App\Models\DoctorSchedule;
use App\Models\ScheduleException;
use App\Services\AppointmentSlotGenerator;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

class DoctorScheduleService
{

    public function __construct(
        private AppointmentSlotGenerator $slotGenerator,
        private DoctorClinicLockService $doctorClinicLockService
    ) {}


    public function create(Doctor $doctor, Clinic $clinic, array $data): DoctorSchedule
    {
        return DB::transaction(function () use ($doctor, $clinic, $data) {

            $this->doctorClinicLockService->lock($doctor->id, $clinic->id);

            $schedule = new DoctorSchedule($data);

            $schedule->doctor()->associate($doctor);
            $schedule->clinic()->associate($clinic);

            $schedule->save();

            $startDate = Carbon::tomorrow($clinic->timezone);
            $endDate = $startDate->copy()->addDays(29);

            for ($date = $startDate->copy(); $date->lte($endDate); $date->addDay()) {
                if ($date->dayOfWeekIso === $schedule->day_of_week) {
                    $this->slotGenerator->syncDate($doctor->id, $clinic->id, $date->toDateString());
                }
            }

            return $schedule->refresh();
        });
    }

    public function update(DoctorSchedule $schedule, array $data): DoctorSchedule
    {
        return DB::transaction(function () use ($schedule, $data) {

            // Read identifiers without acquiring a row lock.
            $scheduleReference = DoctorSchedule::query()
                ->select(['id', 'doctor_id', 'clinic_id'])
                ->findOrFail($schedule->id);

            // Lock the doctor-clinic association first.
            $this->doctorClinicLockService->lock(
                $scheduleReference->doctor_id,
                $scheduleReference->clinic_id
            );

            // Lock the schedule after the association.
            $schedule = DoctorSchedule::query()
                ->whereKey($scheduleReference->id)
                ->lockForUpdate()
                ->firstOrFail();

            if (
                isset($data['day_of_week'])
                && (int) $data['day_of_week'] !== $schedule->day_of_week
            ) {
                $hasFutureSpecialHours = ScheduleException::query()
                    ->where('doctor_id', $schedule->doctor_id)
                    ->where('clinic_id', $schedule->clinic_id)
                    ->where('type', ScheduleExceptionType::SPECIAL_HOURS->value)
                    ->whereDate(
                        'exception_date', 
                        '>', 
                        Carbon::today()->toDateString($schedule->clinic->timezone)
                    )
                    ->get(['exception_date'])
                    ->contains(
                        fn ($exception) =>
                            $exception->exception_date->dayOfWeekIso === $schedule->day_of_week
                    );

                if ($hasFutureSpecialHours) {
                    throw new \InvalidArgumentException(
                        'Cannot change the weekday while future special hours exceptions exist.'
                    );
                }
            }

            if (
                isset($data['is_active'])
                && ! (bool) $data['is_active']
                && $schedule->is_active
            ) {
                $hasFutureSpecialHours = ScheduleException::query()
                    ->where('doctor_id', $schedule->doctor_id)
                    ->where('clinic_id', $schedule->clinic_id)
                    ->where('type', ScheduleExceptionType::SPECIAL_HOURS->value)
                    ->whereDate(
                        'exception_date', 
                        '>', 
                        Carbon::today($schedule->clinic->timezone)->toDateString()
                    )
                    ->get(['exception_date'])
                    ->contains(
                        fn ($exception) =>
                            $exception->exception_date->dayOfWeekIso === $schedule->day_of_week
                    );

                if ($hasFutureSpecialHours) {
                    throw new \InvalidArgumentException(
                        'Cannot deactivate schedule while future special hours exceptions exist.'
                    );
                }
            }

            $oldDayOfWeek = $schedule->day_of_week;

            $schedule->update($data);

            $schedule->refresh();

            $affectedDays = array_unique([
                $oldDayOfWeek,
                $schedule->day_of_week,
            ]);

            $startDate = Carbon::tomorrow($schedule->clinic->timezone);
            $endDate = $startDate->copy()->addDays(29);

            for ($date = $startDate->copy(); $date->lte($endDate); $date->addDay()) {
                if (in_array($date->dayOfWeekIso, $affectedDays, true)) {
                    $this->slotGenerator->syncDate(
                        $schedule->doctor_id,
                        $schedule->clinic_id,
                        $date->toDateString()
                    );
                }
            }

            return $schedule;
        });
    }

    public function deactivate(DoctorSchedule $schedule): void
    {
        DB::transaction(function () use ($schedule) {

            // Read identifiers without acquiring a row lock.
            $scheduleReference = DoctorSchedule::query()
                ->select(['id', 'doctor_id', 'clinic_id'])
                ->findOrFail($schedule->id);

            // Lock the doctor-clinic association first.
            $this->doctorClinicLockService->lock(
                $scheduleReference->doctor_id,
                $scheduleReference->clinic_id
            );

            // Lock the schedule after the association.
            $schedule = DoctorSchedule::query()
                ->whereKey($scheduleReference->id)
                ->lockForUpdate()
                ->firstOrFail();

            if (! $schedule->is_active) {
                return;
            }

            $hasFutureSpecialHours = ScheduleException::query()
                ->where('doctor_id', $schedule->doctor_id)
                ->where('clinic_id', $schedule->clinic_id)
                ->where('type', ScheduleExceptionType::SPECIAL_HOURS->value)
                ->whereDate(
                    'exception_date', 
                    '>', 
                    Carbon::today($schedule->clinic->timezone)->toDateString()
                )
                ->get(['exception_date'])
                ->contains(
                    fn ($exception) =>
                        $exception->exception_date->dayOfWeekIso === $schedule->day_of_week
                );

            if ($hasFutureSpecialHours) {
                throw new \InvalidArgumentException(
                    'Cannot deactivate schedule while future special hours exceptions exist.'
                );
            }

            $schedule->update([
                'is_active' => false,
            ]);

            $startDate = Carbon::tomorrow($schedule->clinic->timezone);
            $endDate = $startDate->copy()->addDays(29);

            for ($date = $startDate->copy(); $date->lte($endDate); $date->addDay())
            {
                if ($date->dayOfWeekIso === $schedule->day_of_week) {
                    $this->slotGenerator->syncDate(
                        $schedule->doctor_id,
                        $schedule->clinic_id,
                        $date->toDateString()
                    );
                }
            }
        });
    }
    
}