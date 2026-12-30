<?php

namespace Tests\Feature\Requests\Appointment;

use App\Enums\AppointmentStatus;
use App\Enums\PaymentMethod;
use App\Models\Appointment;
use App\Models\AppointmentSlot;
use App\Models\Clinic;
use App\Models\Doctor;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class RejectAppointmentRequestTest extends TestCase
{
    use RefreshDatabase;

    public function test_assigned_doctor_can_reject_appointment(): void
    {
        $doctorUser = User::factory()->doctor()->create([
            'is_active' => true,
        ]);

        $doctor = Doctor::factory()->create([
            'user_id' => $doctorUser->id,
        ]);

        $clinic = Clinic::factory()->create();

        $doctor->clinics()->attach($clinic->id, [
            'consultation_fee' => 1000,
            'is_active' => true,
        ]);

        $slot = AppointmentSlot::factory()->create([
            'doctor_id' => $doctor->id,
            'clinic_id' => $clinic->id,
        ]);

        $appointment = Appointment::factory()->create([
            'appointment_slot_id' => $slot->id,
            'status' => AppointmentStatus::PENDING,
            'payment_method' => PaymentMethod::CASH,
        ]);

        $this->actingAs($doctorUser)
            ->postJson("/api/appointments/{$appointment->id}/reject")
            ->assertOk();
    }

    public function test_patient_cannot_authorize_rejection_request(): void
    {
        $patientUser = User::factory()->patient()->create([
            'is_active' => true,
        ]);

        $appointment = Appointment::factory()->create();

        $this->actingAs($patientUser)
            ->postJson("/api/appointments/{$appointment->id}/reject")
            ->assertForbidden();
    }

    public function test_receptionist_can_authorize_rejection_request(): void
    {
        $clinic = Clinic::factory()->create();
        $doctor = Doctor::factory()->create();

        $doctor->clinics()->attach($clinic->id, [
            'consultation_fee' => 1000,
            'is_active' => true,
        ]);

        $receptionist = User::factory()->receptionist()->create([
            'is_active' => true,
        ]);

        $receptionist->clinicStaff()->forceCreate([
            'clinic_id' => $clinic->id,
            'is_active' => true,
        ]);

        $slot = AppointmentSlot::factory()->create([
            'doctor_id' => $doctor->id,
            'clinic_id' => $clinic->id,
        ]);

        $appointment = Appointment::factory()->create([
            'appointment_slot_id' => $slot->id,
        ]);

        $this->actingAs($receptionist)
            ->postJson("/api/appointments/{$appointment->id}/reject")
            ->assertOk();
    }

    public function test_admin_can_authorize_rejection_request(): void
    {
        $clinic = Clinic::factory()->create();
        $doctor = Doctor::factory()->create();

        $admin = User::factory()->admin()->create([
            'is_active' => true,
        ]);

        $doctor->clinics()->attach($clinic->id, [
            'consultation_fee' => 1000,
            'is_active' => true,
        ]);

        $slot = AppointmentSlot::factory()->create([
            'doctor_id' => $doctor->id,
            'clinic_id' => $clinic->id,
        ]);

        $appointment = Appointment::factory()->create([
            'appointment_slot_id' => $slot->id,
        ]);

        $this->actingAs($admin)
            ->postJson("/api/appointments/{$appointment->id}/reject")
            ->assertOk();
    }

    public function test_guest_cannot_authorize_rejection_request(): void
    {
        $appointment = Appointment::factory()->create();

        $this->postJson("/api/appointments/{$appointment->id}/reject")
            ->assertUnauthorized();
    }

    public function test_rejection_reason_must_be_a_string(): void
    {
        $doctorUser = User::factory()->doctor()->create([
            'is_active' => true,
        ]);

        $doctor = Doctor::factory()->create([
            'user_id' => $doctorUser->id,
        ]);

        $clinic = Clinic::factory()->create();

        $doctor->clinics()->attach($clinic->id, [
            'consultation_fee' => 1000,
            'is_active' => true,
        ]);

        $slot = AppointmentSlot::factory()->create([
            'doctor_id' => $doctor->id,
            'clinic_id' => $clinic->id,
        ]);

        $appointment = Appointment::factory()->create([
            'appointment_slot_id' => $slot->id,
            'status' => AppointmentStatus::PENDING,
            'payment_method' => PaymentMethod::CASH,
        ]);

        $this->actingAs($doctorUser)
            ->postJson("/api/appointments/{$appointment->id}/reject", [
                'rejection_reason' => ['invalid'],
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('rejection_reason');
    }

    public function test_rejection_reason_is_optional(): void
    {
        $doctorUser = User::factory()->doctor()->create([
            'is_active' => true,
        ]);

        $doctor = Doctor::factory()->create([
            'user_id' => $doctorUser->id,
        ]);

        $clinic = Clinic::factory()->create();

        $doctor->clinics()->attach($clinic->id, [
            'consultation_fee' => 1000,
            'is_active' => true,
        ]);

        $slot = AppointmentSlot::factory()->create([
            'doctor_id' => $doctor->id,
            'clinic_id' => $clinic->id,
        ]);

        $appointment = Appointment::factory()->create([
            'appointment_slot_id' => $slot->id,
            'status' => AppointmentStatus::PENDING,
            'payment_method' => PaymentMethod::CASH,
        ]);

        $this->actingAs($doctorUser)
            ->postJson("/api/appointments/{$appointment->id}/reject")
            ->assertOk()
            ->assertJsonPath('data.rejection_reason', null);
    }
}
