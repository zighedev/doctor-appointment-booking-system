<?php

namespace App\Http\Requests\Doctor;

use App\Enums\ScheduleExceptionType;
use App\Models\DoctorSchedule;
use Carbon\Carbon;
use Illuminate\Validation\Validator;

class UpdateScheduleExceptionRequest extends DoctorRequest
{
    public function rules(): array
    {
        return [
            'exception_date' => ['prohibited'],

            'type' => [
                'sometimes',
                'in:closed,special_hours',
            ],

            'start_time' => [
                'sometimes',
                'nullable',
                'date_format:H:i',
            ],

            'end_time' => [
                'sometimes',
                'nullable',
                'date_format:H:i',
            ],

            'reason' => [
                'sometimes',
                'nullable',
                'string',
                'max:255',
            ],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator) {
            $exception = $this->route('exception');

            if (! $exception) {
                return;
            }

            $type = $this->input('type', $exception->type);

            if ($type instanceof ScheduleExceptionType) {
                $type = $type->value;
            }

            if ($type === ScheduleExceptionType::CLOSED->value) {
                foreach (['start_time', 'end_time'] as $field) {
                    if ($this->filled($field)) {
                        $validator->errors()->add(
                            $field,
                            'Time fields are not allowed for closed exceptions.'
                        );
                    }
                }

                return;
            }

            if ($type !== ScheduleExceptionType::SPECIAL_HOURS->value) {
                return;
            }

            $date = Carbon::parse($exception->exception_date);

            $hasActiveSchedule = DoctorSchedule::query()
                ->where('doctor_id', $exception->doctor_id)
                ->where('clinic_id', $exception->clinic_id)
                ->where('day_of_week', $date->dayOfWeekIso)
                ->where('is_active', true)
                ->exists();

            if (! $hasActiveSchedule) {
                $validator->errors()->add(
                    'exception_date',
                    'Special hours require an active weekly schedule for the same weekday and clinic.'
                );

                return;
            }

            $startTime = $this->input('start_time', $exception->start_time);
            $endTime = $this->input('end_time', $exception->end_time);

            if (! $startTime) {
                $validator->errors()->add(
                    'start_time',
                    'Start time is required for special hours.'
                );
            }

            if (! $endTime) {
                $validator->errors()->add(
                    'end_time',
                    'End time is required for special hours.'
                );
            }

            if ($validator->errors()->has('start_time') || $validator->errors()->has('end_time')) {
                return;
            }

            $start = Carbon::parse($startTime)->format('H:i');
            $end = Carbon::parse($endTime)->format('H:i');

            if ($end <= $start) {
                $validator->errors()->add(
                    'end_time',
                    'The end time must be after the start time.'
                );
            }
        });
    }
}
