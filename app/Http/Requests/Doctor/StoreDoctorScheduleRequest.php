<?php

namespace App\Http\Requests\Doctor;

use Illuminate\Validation\Rule;

class StoreDoctorScheduleRequest extends DoctorRequest
{
    
    public function rules(): array
    {
        return [
            'day_of_week' => [
                'required',
                'integer',
                'between:1,7',
                Rule::unique('doctor_schedules', 'day_of_week')
                    ->where('doctor_id', $this->user()->doctor->id)
                    ->where('clinic_id', $this->route('clinic')->id),
            ],

            'start_time' => ['required', 'date_format:H:i'],

            'end_time' => [
                'required',
                'date_format:H:i',
                'after:start_time',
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
                'after:start_time',
                'before:end_time',
            ],

            'break_end' => [
                'nullable',
                'required_with:break_start',
                'date_format:H:i',
                'after:break_start',
                'before:end_time',
            ],

            'is_active' => ['sometimes', 'boolean'],
        ];
    }
}
