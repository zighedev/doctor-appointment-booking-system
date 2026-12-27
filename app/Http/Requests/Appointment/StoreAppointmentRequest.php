<?php

namespace App\Http\Requests\Appointment;

use App\Enums\PaymentMethod;
use App\Models\Appointment;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreAppointmentRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('create', Appointment::class) ?? false;
    }

    public function rules(): array
    {
        return [
            'slot_id' => ['required', 'integer', 'exists:appointment_slots,id'],
            'payment_method' => ['required', Rule::enum(PaymentMethod::class)],
            'patient_notes' => ['nullable', 'string'],
            'patient_id' => [
                Rule::requiredIf(
                    fn () => $this->user()->isReceptionist()
                        || $this->user()->isAdmin()
                ),
                'nullable',
                'integer',
                'exists:patients,id',
            ],
        ];
    }
}
