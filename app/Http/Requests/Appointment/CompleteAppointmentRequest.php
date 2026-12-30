<?php

namespace App\Http\Requests\Appointment;

use App\Models\Appointment;
use Illuminate\Foundation\Http\FormRequest;

class CompleteAppointmentRequest extends FormRequest
{
    public function authorize(): bool
    {
        $appointment = $this->route('appointment');

        return $appointment instanceof Appointment
            && ($this->user()?->can('complete', $appointment) ?? false);
    }

    public function rules(): array
    {
        return [
            'doctor_notes' => ['nullable', 'string'],
        ];
    }
}
