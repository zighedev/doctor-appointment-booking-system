<?php

namespace App\Services;

use App\Enums\AppointmentSlotBlockSource;
use App\Enums\AppointmentSlotStatus;
use App\Enums\AppointmentStatus;
use App\Models\AppointmentSlot;
use App\Models\DoctorSchedule;
use App\Models\ScheduleException;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

class AppointmentSlotGenerator
{
    public function __construct(
        private DoctorClinicLockService $doctorClinicLockService
    ){}


    /**
     * Generate appointment slots for the given date range.
     */
    public function generate(string $startDate, string $endDate): int
    {
        // Normalize the date range.
        $start = Carbon::parse($startDate)->startOfDay();
        $end = Carbon::parse($endDate)->startOfDay();

        // Validate the date range.
        if ($end->lt($start)) {
            throw new InvalidArgumentException(
                'The end date must be on or after the start date.'
            );
        }

        // Count all newly created appointment slots.
        $createdSlots = 0;

        // Iterate through every date in the requested range.
        for ($date = $start->copy(); $date->lte($end); $date->addDay()) {

            // Get all weekly schedules for the current weekday.
            // Include inactive schedules to synchronize their existing slots.
            $schedules = DoctorSchedule::query()
                ->where('day_of_week', $date->dayOfWeekIso)
                ->get();

            // Synchronize each doctor's schedule for the current date.
            foreach ($schedules as $schedule) {

                $createdSlots += $this->syncDate(
                    $schedule->doctor_id,
                    $schedule->clinic_id,
                    $date->toDateString()
                );
            }
        }

        // Return the total number of newly created slots.
        return $createdSlots;
    }

    /**
     * Synchronize appointment slots for a specific doctor, clinic, and date.
     *
     * Applies the active weekly schedule and any schedule exception,
     * blocks outdated slots, reactivates eligible slots, and creates
     * missing slots without modifying booked or manually blocked slots.
     *
     * @return int The number of newly created appointment slots.
     */
    public function syncDate(int $doctorId, int $clinicId, string $date): int 
    {
        $date = Carbon::parse($date)->startOfDay();

        return DB::transaction(function () use ($doctorId, $clinicId, $date) {

            $this->doctorClinicLockService->lock($doctorId, $clinicId);

            // Retrieve the active weekly schedule for this doctor, clinic, and weekday.
            $schedule = DoctorSchedule::query()
                ->where('doctor_id', $doctorId)
                ->where('clinic_id', $clinicId)
                ->where('day_of_week', $date->dayOfWeekIso)
                ->lockForUpdate()
                ->first();

            if ($schedule && $schedule->slot_duration_minutes <= 0) {
                throw new InvalidArgumentException(
                    'The slot duration must be greater than zero.'
                );
            }

            // Block all available slots when no active weekly schedule exists.
            if (! $schedule || ! $schedule->is_active) {
                AppointmentSlot::query()
                    ->where('doctor_id', $doctorId)
                    ->where('clinic_id', $clinicId)
                    ->whereDate('slot_date', $date->toDateString())
                    ->where('status', AppointmentSlotStatus::AVAILABLE->value)
                    ->update([
                        'status' => AppointmentSlotStatus::BLOCKED->value,
                        'block_source' => AppointmentSlotBlockSource::SCHEDULE->value,
                    ]);

                $this->blockOrphanedBookedSlots(
                    $doctorId,
                    $clinicId,
                    $date->toDateString()
                );

                return 0;
            }

            // Retrieve the schedule exception for this specific date, if any.
            $exception = ScheduleException::query()
                ->where('doctor_id', $doctorId)
                ->where('clinic_id', $clinicId)
                ->whereDate('exception_date', $date->toDateString())
                ->first();

            // Block all available slots when the date is marked as closed.
            if ($exception?->isClosed()) {
                AppointmentSlot::query()
                ->where('doctor_id', $doctorId)
                ->where('clinic_id', $clinicId)
                ->whereDate('slot_date', $date->toDateString())
                ->where('status', AppointmentSlotStatus::AVAILABLE->value)
                ->update([
                    'status' => AppointmentSlotStatus::BLOCKED->value,
                    'block_source' => AppointmentSlotBlockSource::SCHEDULE->value,
                ]);

                $this->blockOrphanedBookedSlots(
                    $doctorId,
                    $clinicId,
                    $date->toDateString()
                );

                return 0;
            }

            // Use special hours when an exception overrides the weekly schedule.
            $startTime = $exception?->hasSpecialHours()
                ? $exception->start_time
                : $schedule->start_time;

            $endTime = $exception?->hasSpecialHours()
                ? $exception->end_time
                : $schedule->end_time;

            // Ignore the regular weekly break when special hours are applied.
            $breakStart = $exception?->hasSpecialHours()
                ? null
                : $schedule->break_start;

            $breakEnd = $exception?->hasSpecialHours()
                ? null
                : $schedule->break_end;

            // Initialize the counter for newly created slots.
            $createdSlots = 0;

            // Convert the working hours into Carbon instances.
            $shiftStart = Carbon::parse($date->toDateString() . ' ' . $startTime);
            $shiftEnd = Carbon::parse($date->toDateString() . ' ' . $endTime);

            // Ensure the working period has a valid chronological order.
            if ($shiftEnd->lte($shiftStart)) {
                throw new InvalidArgumentException(
                    'The schedule end time must be later than the start time.'
                );
            }

            // Convert the break times into Carbon instances when available.
            $breakStartTime = $breakStart
                ? Carbon::parse($date->toDateString() . ' ' . $breakStart)
                : null;

            $breakEndTime = $breakEnd
                ? Carbon::parse($date->toDateString() . ' ' . $breakEnd)
                : null;

            // Build the list of slots required by the current schedule.
            $desiredSlots = [];

            $slotStart = $shiftStart->copy();

            while (true) {

                // Calculate the end time of the current slot.
                $slotEnd = $slotStart->copy()->addMinutes($schedule->slot_duration_minutes);

                // Stop if the remaining working time is insufficient for a full slot.
                if ($slotEnd->gt($shiftEnd)) {
                    break;
                }

                // Check whether the current slot overlaps with the break period.
                $overlapsBreak = $breakStartTime && $breakEndTime
                    && $slotStart->lt($breakEndTime)
                    && $slotEnd->gt($breakStartTime);

                // Include only slots that do not overlap with the break.
                if (! $overlapsBreak) {
                    $desiredSlots[] = [
                        'start_time' => $slotStart->format('H:i:s'),
                        'end_time' => $slotEnd->format('H:i:s'),
                    ];
                }

                // Move to the beginning of the next slot.
                $slotStart = $slotEnd;
            }

            // Index desired slots by their start time for efficient lookup.
            $desiredSlotsByStartTime = collect($desiredSlots)->keyBy('start_time');

            $orphanedBookedSlots = AppointmentSlot::query()
                ->where('doctor_id', $doctorId)
                ->where('clinic_id', $clinicId)
                ->whereDate('slot_date', $date->toDateString())
                ->where('status', AppointmentSlotStatus::BOOKED->value)
                ->whereDoesntHave('appointment', function ($query) {
                    $query->whereIn('status', [
                        AppointmentStatus::PENDING->value,
                        AppointmentStatus::AWAITING_PAYMENT->value,
                        AppointmentStatus::CONFIRMED->value,
                        AppointmentStatus::CHECKED_IN->value,
                        AppointmentStatus::IN_PROGRESS->value,
                    ]);
                })
                ->get();

            AppointmentSlot::query()
                ->whereIn('id', $orphanedBookedSlots->pluck('id'))
                ->update([
                    'status' => AppointmentSlotStatus::BLOCKED,
                    'block_source' => AppointmentSlotBlockSource::SCHEDULE,
                ]);

            $orphanedBookedSlots->each->refresh();

            foreach ($orphanedBookedSlots as $bookedSlot) {
                $desiredSlot = $desiredSlotsByStartTime->get($bookedSlot->start_time);

                if (! $desiredSlot) {
                    $bookedSlot->update([
                        'status' => AppointmentSlotStatus::BLOCKED,
                        'block_source' => AppointmentSlotBlockSource::SCHEDULE,
                    ]);

                    continue;
                }

                $hasOverlap = AppointmentSlot::query()
                    ->where('doctor_id', $doctorId)
                    ->where('clinic_id', $clinicId)
                    ->whereDate('slot_date', $date->toDateString())
                    ->where('id', '!=', $bookedSlot->id)
                    ->where(function ($query) {
                        $query->where('status', '!=', AppointmentSlotStatus::BLOCKED->value)
                            ->orWhereNull('block_source')
                            ->orWhere('block_source', AppointmentSlotBlockSource::MANUAL->value)
                            ->orWhereHas('appointment', function ($appointmentQuery) {
                                $appointmentQuery->whereIn('status', [
                                    AppointmentStatus::PENDING->value,
                                    AppointmentStatus::AWAITING_PAYMENT->value,
                                    AppointmentStatus::CONFIRMED->value,
                                    AppointmentStatus::CHECKED_IN->value,
                                    AppointmentStatus::IN_PROGRESS->value,
                                ]);
                            });
                    })
                    ->where('start_time', '<', $desiredSlot['end_time'])
                    ->where('end_time', '>', $desiredSlot['start_time'])
                    ->exists();

                if ($hasOverlap) {
                    $bookedSlot->update([
                        'status' => AppointmentSlotStatus::BLOCKED,
                        'block_source' => AppointmentSlotBlockSource::SCHEDULE,
                    ]);

                    continue;
                }

                $bookedSlot->update([
                    'end_time' => $desiredSlot['end_time'],
                    'status' => AppointmentSlotStatus::AVAILABLE,
                    'block_source' => null,
                ]);

            }

            // Retrieve all currently available slots for this date.
            $existingSlots = AppointmentSlot::query()
                ->where('doctor_id', $doctorId)
                ->where('clinic_id', $clinicId)
                ->whereDate('slot_date', $date->toDateString())
                ->where('status', AppointmentSlotStatus::AVAILABLE->value)
                ->get();

            // Check whether existing slots still comply with the updated schedule.
            foreach ($existingSlots as $existingSlot) {

                // Find the desired slot with the same start time.
                $desiredSlot = $desiredSlotsByStartTime->get(
                    $existingSlot->start_time
                );

                // Block slots that are no longer part of the current schedule.
                if (! $desiredSlot) {
                    $existingSlot->update([
                        'status' => AppointmentSlotStatus::BLOCKED,
                        'block_source' => AppointmentSlotBlockSource::SCHEDULE,
                    ]);

                    continue;
                }

                // Check whether the updated slot would overlap with another slot.
                $hasOverlap = AppointmentSlot::query()
                    ->where('doctor_id', $doctorId)
                    ->where('clinic_id', $clinicId)
                    ->whereDate('slot_date', $date->toDateString())
                    ->where('id', '!=', $existingSlot->id)
                    ->where(function ($query) {
                        $query->where('status', '!=', AppointmentSlotStatus::BLOCKED->value)
                            ->orWhereNull('block_source')
                            ->orWhere('block_source', AppointmentSlotBlockSource::MANUAL->value)
                            ->orWhereHas('appointment', function ($appointmentQuery) {
                                $appointmentQuery->whereIn('status', [
                                    AppointmentStatus::PENDING->value,
                                    AppointmentStatus::AWAITING_PAYMENT->value,
                                    AppointmentStatus::CONFIRMED->value,
                                    AppointmentStatus::CHECKED_IN->value,
                                    AppointmentStatus::IN_PROGRESS->value,
                                ]);
                            });
                    })
                    ->where('start_time', '<', $desiredSlot['end_time'])
                    ->where('end_time', '>', $desiredSlot['start_time'])
                    ->exists();

                // Block the slot if the desired interval would cause an overlap.
                if ($hasOverlap) {
                    $existingSlot->update([
                        'status' => AppointmentSlotStatus::BLOCKED,
                        'block_source' => AppointmentSlotBlockSource::SCHEDULE,
                    ]);

                    continue;
                }

                // Update the slot end time to match the current schedule.
                if ($existingSlot->end_time !== $desiredSlot['end_time']) {
                    $existingSlot->update([
                        'end_time' => $desiredSlot['end_time'],
                    ]);
                }
            }

            // Retrieve slots previously blocked by the schedule.
            $scheduleBlockedSlots = AppointmentSlot::query()
                ->where('doctor_id', $doctorId)
                ->where('clinic_id', $clinicId)
                ->whereDate('slot_date', $date->toDateString())
                ->where('status', AppointmentSlotStatus::BLOCKED->value)
                ->where('block_source', AppointmentSlotBlockSource::SCHEDULE->value)
                ->get();

            // Reactivate only slots that do not overlap with any other slot.
            foreach ($scheduleBlockedSlots as $blockedSlot) {

                // Index desired slots by their start time for efficient lookup.
                $desiredSlot = $desiredSlotsByStartTime->get($blockedSlot->start_time);

                // Skip slots that are no longer part of the current schedule.
                if (! $desiredSlot) {
                    continue;
                }

                // Check whether another slot overlaps with the blocked slot.
                $hasOverlap = AppointmentSlot::query()
                ->where('doctor_id', $doctorId)
                ->where('clinic_id', $clinicId)
                ->whereDate('slot_date', $date->toDateString())
                ->where('id', '!=', $blockedSlot->id)
                ->where(function ($query) {
                    $query->where('status', '!=', AppointmentSlotStatus::BLOCKED->value)
                        ->orWhereNull('block_source')
                        ->orWhere('block_source', AppointmentSlotBlockSource::MANUAL->value)
                        ->orWhereHas('appointment', function ($appointmentQuery) {
                            $appointmentQuery->whereIn('status', [
                                AppointmentStatus::PENDING->value,
                                AppointmentStatus::AWAITING_PAYMENT->value,
                                AppointmentStatus::CONFIRMED->value,
                                AppointmentStatus::CHECKED_IN->value,
                                AppointmentStatus::IN_PROGRESS->value,
                            ]);
                        });
                })
                ->where('start_time', '<', $desiredSlot['end_time'])
                ->where('end_time', '>', $desiredSlot['start_time'])
                ->exists();

                // Check whether the slot has an active appointment.
                $hasActiveAppointment = $blockedSlot->appointment()
                    ->whereIn('status', [
                        AppointmentStatus::PENDING->value,
                        AppointmentStatus::AWAITING_PAYMENT->value,
                        AppointmentStatus::CONFIRMED->value,
                        AppointmentStatus::CHECKED_IN->value,
                        AppointmentStatus::IN_PROGRESS->value,
                    ])
                    ->exists();

                // Do not reactivate slots with an active appointment.
                if ($hasActiveAppointment) {
                    continue;
                }

                // Reactivate the slot only when no overlap exists.
                if (! $hasOverlap) {
                    $blockedSlot->update([
                        'end_time' => $desiredSlot['end_time'],
                        'status' => AppointmentSlotStatus::AVAILABLE,
                        'block_source' => null,
                    ]);
                }
            }

            // Create missing slots from the desired schedule.
            foreach ($desiredSlots as $desiredSlot) {

                // Check whether any existing slot overlaps with the desired slot.
                $hasOverlap = AppointmentSlot::query()
                    ->where('doctor_id', $doctorId)
                    ->where('clinic_id', $clinicId)
                    ->whereDate('slot_date', $date->toDateString())
                    ->where(function ($query) {
                        $query->where('status', '!=', AppointmentSlotStatus::BLOCKED->value)
                            ->orWhereNull('block_source')
                            ->orWhere('block_source', AppointmentSlotBlockSource::MANUAL->value)
                            ->orWhereHas('appointment', function ($appointmentQuery) {
                                $appointmentQuery->whereIn('status', [
                                    AppointmentStatus::PENDING->value,
                                    AppointmentStatus::AWAITING_PAYMENT->value,
                                    AppointmentStatus::CONFIRMED->value,
                                    AppointmentStatus::CHECKED_IN->value,
                                    AppointmentStatus::IN_PROGRESS->value,
                                ]);
                            });
                    })
                    ->where('start_time', '<', $desiredSlot['end_time'])
                    ->where('end_time', '>', $desiredSlot['start_time'])
                    ->exists();

                // Skip the slot if an overlapping slot already exists.
                if ($hasOverlap) {
                    continue;
                }

                $slot = new AppointmentSlot();

                $slot->doctor_id = $doctorId;
                $slot->clinic_id = $clinicId;
                $slot->slot_date = $date->toDateString();
                $slot->start_time = $desiredSlot['start_time'];
                $slot->end_time = $desiredSlot['end_time'];
                $slot->status = AppointmentSlotStatus::AVAILABLE;

                $slot->save();

                $createdSlots++;
            }

            // Return the number of newly created slots.
            return $createdSlots;

        });
    }


    private function blockOrphanedBookedSlots(int $doctorId, int $clinicId, string $date): void
    {
        AppointmentSlot::query()
            ->where('doctor_id', $doctorId)
            ->where('clinic_id', $clinicId)
            ->whereDate('slot_date', $date)
            ->where('status', AppointmentSlotStatus::BOOKED->value)
            ->whereDoesntHave('appointment', function ($query) {
                $query->whereIn('status', [
                    AppointmentStatus::PENDING->value,
                    AppointmentStatus::AWAITING_PAYMENT->value,
                    AppointmentStatus::CONFIRMED->value,
                    AppointmentStatus::CHECKED_IN->value,
                    AppointmentStatus::IN_PROGRESS->value,
                ]);
            })
            ->update([
                'status' => AppointmentSlotStatus::BLOCKED->value,
                'block_source' => AppointmentSlotBlockSource::SCHEDULE->value,
            ]);
    }
}
