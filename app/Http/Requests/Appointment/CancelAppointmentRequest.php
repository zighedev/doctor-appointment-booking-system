<?php

namespace App\Http\Requests\Appointment;

use App\Models\Appointment;
use Illuminate\Foundation\Http\FormRequest;

class CancelAppointmentRequest extends FormRequest
{
    public function authorize(): bool
    {
        $appointment = $this->route('appointment');

        return $appointment instanceof Appointment
            && ($this->user()?->can('cancel', $appointment) ?? false);
    }

    public function rules(): array
    {
        return [
            'cancellation_reason' => ['nullable', 'string'],
        ];
    }
}
