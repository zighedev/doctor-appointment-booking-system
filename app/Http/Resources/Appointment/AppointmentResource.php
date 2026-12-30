<?php

namespace App\Http\Resources\Appointment;

use App\Http\Resources\Patient\PatientAppointmentResource;
use App\Http\Resources\Doctor\DoctorAppointmentResource;
use App\Http\Resources\User\UserSummaryResource;
use App\Http\Resources\Payment\PaymentResource;
use App\Http\Resources\Clinic\ClinicResource;
use App\Http\Resources\Review\ReviewResource;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class AppointmentResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $user = $request->user();

        return [
            'id' => $this->id,
            'status' => $this->status?->value,
            'payment_method' => $this->payment_method?->value,
            'consultation_fee' => $this->consultation_fee,

            'reason' => $this->when(
                $this->canViewPatientAndDoctorDetails($user),
                $this->reason
            ),

            'patient_notes' => $this->when(
                $this->canViewPatientAndDoctorDetails($user),
                $this->patient_notes
            ),

            'doctor_notes' => $this->when(
                $this->canViewDoctorNotes($user),
                $this->doctor_notes
            ),

            'cancellation_reason' => $this->when(
                $this->canViewPatientAndDoctorDetails($user),
                $this->cancellation_reason
            ),

            'rejection_reason' => $this->when(
                $this->canViewPatientAndDoctorDetails($user),
                $this->rejection_reason
            ),

            'booked_by' => new UserSummaryResource($this->whenLoaded('bookedBy')),
            'cancelled_by' => new UserSummaryResource($this->whenLoaded('cancelledBy')),
            'checked_in_by' => new UserSummaryResource($this->whenLoaded('checkedInBy')),

            'patient' => new PatientAppointmentResource($this->whenLoaded('patient')),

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

            'payments' => $this->when(
                $this->canViewPayments($user) && $this->relationLoaded('payments'),
                PaymentResource::collection($this->payments)->resolve($request)
            ),

            'reschedulings' => $this->when(
                $this->relationLoaded('reschedulings'),
                AppointmentReschedulingResource::collection($this->reschedulings)->resolve($request)
            ),

            'review' => $this->whenLoaded('review', function () use ($user) {
                $review = $this->review;

                if (! $review) {
                    return null;
                }

                if (! $review->is_visible && ! $user?->isAdmin()) {
                    return null;
                }

                return new ReviewResource($review);
            }),

            'expires_at' => $this->expires_at?->toISOString(),
            'confirmed_at' => $this->confirmed_at?->toISOString(),
            'cancelled_at' => $this->cancelled_at?->toISOString(),
            'checked_in_at' => $this->checked_in_at?->toISOString(),
            'started_at' => $this->started_at?->toISOString(),
            'completed_at' => $this->completed_at?->toISOString(),

            'created_at' => $this->created_at?->toISOString(),
            'updated_at' => $this->updated_at?->toISOString(),
        ];
    }

    private function canViewPatientAndDoctorDetails(?User $user): bool
    {
        return $user?->isAdmin()
            || (
                $user?->isPatient()
                && $this->relationLoaded('patient')
                && $this->patient?->user_id === $user->id
            )
            || (
                $user?->isDoctor()
                && $this->relationLoaded('appointmentSlot')
                && $this->appointmentSlot?->relationLoaded('doctor')
                && $this->appointmentSlot->doctor?->user_id === $user->id
            );
    }

    private function canViewDoctorNotes(?User $user): bool
    {
        return $user?->isAdmin()
            || (
                $user?->isDoctor()
                && $this->relationLoaded('appointmentSlot')
                && $this->appointmentSlot?->relationLoaded('doctor')
                && $this->appointmentSlot->doctor?->user_id === $user->id
            );
    }

    private function canViewPayments(?User $user): bool
    {
        return $user?->isAdmin()
            || (
                $user?->isReceptionist()
                && $this->relationLoaded('appointmentSlot')
                && $this->appointmentSlot
                && $user->clinicStaff()
                    ->where('is_active', true)
                    ->where('clinic_id', $this->appointmentSlot->clinic_id)
                    ->exists()
            )
            || (
                $user?->isPatient()
                && $this->relationLoaded('patient')
                && $this->patient?->user_id === $user->id
            );
    }
}
