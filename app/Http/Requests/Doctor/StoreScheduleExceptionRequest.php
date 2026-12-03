<?php

namespace App\Http\Requests\Doctor;

use App\Models\DoctorSchedule;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Validator;

class StoreScheduleExceptionRequest extends DoctorRequest
{
    public function rules(): array
    {
        return [
            'exception_date' => [
                'required',
                'date',
                'after:today',
            ],

            'type' => [
                'required',
                'in:closed,special_hours',
            ],

            'start_time' => [
                'prohibited_if:type,closed',
                'required_if:type,special_hours',
                'nullable',
                'date_format:H:i',
                'required_with:end_time',
            ],

            'end_time' => [
                'prohibited_if:type,closed',
                'required_if:type,special_hours',
                'nullable',
                'date_format:H:i',
                'after:start_time',
            ],

            'reason' => [
                'nullable',
                'string',
                'max:255',
            ],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator) {

            if ($validator->errors()->isNotEmpty()) {
                return;
            }

            $date = Carbon::parse($this->input('exception_date'));

            $doctorId = $this->user()->doctor->id;
            $clinicId = $this->route('clinic')->id;

            // Check duplicate exception
            $exists = \Illuminate\Support\Facades\DB::table('schedule_exceptions')
                ->where('doctor_id', $doctorId)
                ->where('clinic_id', $clinicId)
                ->whereDate('exception_date', $date->toDateString())
                ->exists();

            if ($exists) {
                $validator->errors()->add(
                    'exception_date',
                    'An exception already exists for this date and clinic.'
                );

                return;
            }

            // Special hours validation
            if ($this->input('type') !== 'special_hours') {
                return;
            }

            $hasActiveSchedule = DoctorSchedule::query()
                ->where('doctor_id', $doctorId)
                ->where('clinic_id', $clinicId)
                ->where('day_of_week', $date->dayOfWeekIso)
                ->where('is_active', true)
                ->exists();

            if (! $hasActiveSchedule) {
                $validator->errors()->add(
                    'exception_date',
                    'Special hours require an active weekly schedule for the same weekday and clinic.'
                );
            }
        });
    }
        
}
