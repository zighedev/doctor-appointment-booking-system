<?php

namespace App\Http\Requests\Appointment;

use App\Models\Appointment;
use Illuminate\Foundation\Http\FormRequest;

class RejectAppointmentRequest extends FormRequest
{
    public function authorize(): bool
    {
        $appointment = $this->route('appointment');

        return $appointment instanceof Appointment
            && ($this->user()?->can('reject', $appointment) ?? false);
    }

    public function rules(): array
    {
        return [
            'rejection_reason' => ['nullable', 'string'],
        ];
    }
}
