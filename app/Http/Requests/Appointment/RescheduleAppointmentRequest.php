<?php

namespace App\Http\Requests\Appointment;

use App\Models\Appointment;
use Illuminate\Foundation\Http\FormRequest;

class RescheduleAppointmentRequest extends FormRequest
{
    public function authorize(): bool
    {
        $appointment = $this->route('appointment');

        return $appointment instanceof Appointment
            && ($this->user()?->can('reschedule', $appointment) ?? false);
    }

    public function rules(): array
    {
        return [
            'new_slot_id' => ['required', 'integer', 'exists:appointment_slots,id'],
            'reason' => ['nullable', 'string'],
        ];
    }
}
