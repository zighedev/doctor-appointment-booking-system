<?php

namespace App\Http\Resources\Appointment;

use App\Http\Resources\Patient\PatientAppointmentResource;
use App\Http\Resources\Doctor\DoctorAppointmentResource;
use App\Http\Resources\Clinic\ClinicResource;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class AppointmentListResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'status' => $this->status?->value,
            'payment_method' => $this->payment_method?->value,
            'consultation_fee' => $this->consultation_fee,

            'patient' => new PatientAppointmentResource(
                $this->whenLoaded('patient')
            ),

            'appointment_slot' => $this->whenLoaded(
                'appointmentSlot',
                function () {
                    $slot = $this->appointmentSlot;

                    return [
                        'date' => $slot->slot_date?->toDateString(),
                        'start_time' => $slot->start_time,
                        'end_time' => $slot->end_time,

                        'doctor' => $slot->relationLoaded('doctor')
                            ? new DoctorAppointmentResource($slot->doctor)
                            : null,

                        'clinic' => $slot->relationLoaded('clinic')
                            ? new ClinicResource($slot->clinic)
                            : null,
                    ];
                }
            ),

            'created_at' => $this->created_at?->toISOString(),
        ];
    }
}
