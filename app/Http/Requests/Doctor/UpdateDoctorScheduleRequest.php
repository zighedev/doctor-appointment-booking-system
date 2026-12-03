<?php

namespace App\Http\Requests\Doctor;

use Carbon\Carbon;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class UpdateDoctorScheduleRequest extends DoctorRequest
{
    public function rules(): array
    {
        return [
            'day_of_week' => [
                'sometimes',
                'integer',
                'between:1,7',
                Rule::unique('doctor_schedules', 'day_of_week')
                    ->where('doctor_id', $this->user()->doctor->id)
                    ->where('clinic_id', $this->route('schedule')->clinic_id)
                    ->ignore($this->route('schedule')->id),
            ],

            'start_time' => ['sometimes', 'required', 'date_format:H:i'],

            'end_time' => [
                'sometimes',
                'required',
                'date_format:H:i',
            ],

            'slot_duration_minutes' => [
                'sometimes',
                'integer',
                'min:1',
            ],

            'break_start' => [
                'nullable',
                'required_with:break_end',
                'date_format:H:i',
            ],

            'break_end' => [
                'nullable',
                'required_with:break_start',
                'date_format:H:i',
            ],

            'is_active' => ['sometimes', 'boolean'],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator) {
            $schedule = $this->route('schedule');

            if (! $schedule) {
                return;
            }

            $startTime = $this->input('start_time', $schedule->start_time);
            $endTime = $this->input('end_time', $schedule->end_time);

            $start = $this->normalizeTime($startTime);
            $end = $this->normalizeTime($endTime);

            if ($start && $end && $end <= $start) {
                $validator->errors()->add(
                    'end_time',
                    'The end time must be after the start time.'
                );
            }

            $breakStart = $this->normalizeTime(
                $this->input('break_start', $schedule->break_start)
            );

            $breakEnd = $this->normalizeTime(
                $this->input('break_end', $schedule->break_end)
            );

            if (($breakStart === null) !== ($breakEnd === null)) {
                $validator->errors()->add(
                    $breakStart === null ? 'break_start' : 'break_end',
                    'Both break start and break end must be provided together.'
                );

                return;
            }

            if ($breakStart && $breakEnd) {
                if ($breakStart <= $start || $breakEnd >= $end) {
                    $validator->errors()->add(
                        'break_start',
                        'The break must be within the working hours.'
                    );
                }

                if ($breakEnd <= $breakStart) {
                    $validator->errors()->add(
                        'break_end',
                        'The break end must be after the break start.'
                    );
                }
            }
        });
    }

    private function normalizeTime(?string $time): ?string
    {
        if (! $time) {
            return null;
        }

        try {
            return Carbon::parse($time)->format('H:i');
        } catch (\Throwable) {
            return null;
        }
    }
}
