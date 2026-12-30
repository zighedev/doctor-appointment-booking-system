<?php

namespace Tests\Feature\Appointment;

use App\Enums\AppointmentStatus;
use App\Models\Appointment;
use App\Models\AppointmentSlot;
use App\Models\Clinic;
use App\Models\Doctor;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CompleteAppointmentRequestTest extends TestCase
{
    use RefreshDatabase;

    public function test_assigned_doctor_can_complete_appointment(): void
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
            'status' => AppointmentStatus::IN_PROGRESS->value,
        ]);

        $this->actingAs($doctorUser)
            ->postJson("/api/appointments/{$appointment->id}/complete")
            ->assertOk();
    }

    public function test_another_doctor_cannot_authorize_complete_request(): void
    {
        $assignedDoctorUser = User::factory()->doctor()->create();
        $assignedDoctor = Doctor::factory()->create([
            'user_id' => $assignedDoctorUser->id,
        ]);

        $otherDoctorUser = User::factory()->doctor()->create([
            'is_active' => true,
        ]);

        $clinic = Clinic::factory()->create();

        $assignedDoctor->clinics()->attach($clinic->id, [
            'consultation_fee' => 1000,
            'is_active' => true,
        ]);

        $slot = AppointmentSlot::factory()->create([
            'doctor_id' => $assignedDoctor->id,
            'clinic_id' => $clinic->id,
        ]);

        $appointment = Appointment::factory()->create([
            'appointment_slot_id' => $slot->id,
            'status' => AppointmentStatus::IN_PROGRESS->value,
        ]);

        $this->actingAs($otherDoctorUser)
            ->postJson("/api/appointments/{$appointment->id}/complete")
            ->assertForbidden();
    }

    public function test_inactive_assigned_doctor_cannot_authorize_complete_request(): void
    {
        $doctorUser = User::factory()->doctor()->create([
            'is_active' => false,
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
            'status' => AppointmentStatus::IN_PROGRESS->value,
        ]);

        $this->actingAs($doctorUser)
            ->postJson("/api/appointments/{$appointment->id}/complete")
            ->assertForbidden();
    }

    public function test_doctor_cannot_complete_appointment_in_inactive_clinic_association(): void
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
            'is_active' => false,
        ]);

        $slot = AppointmentSlot::factory()->create([
            'doctor_id' => $doctor->id,
            'clinic_id' => $clinic->id,
        ]);

        $appointment = Appointment::factory()->create([
            'appointment_slot_id' => $slot->id,
            'status' => AppointmentStatus::IN_PROGRESS->value,
        ]);

        $this->actingAs($doctorUser)
            ->postJson("/api/appointments/{$appointment->id}/complete")
            ->assertForbidden();
    }

    public function test_patient_cannot_authorize_complete_request(): void
    {
        $patientUser = User::factory()->patient()->create([
            'is_active' => true,
        ]);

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
            'status' => AppointmentStatus::IN_PROGRESS->value,
        ]);

        $this->actingAs($patientUser)
            ->postJson("/api/appointments/{$appointment->id}/complete")
            ->assertForbidden();
    }

    public function test_receptionist_cannot_authorize_complete_request(): void
    {
        $receptionist = User::factory()->receptionist()->create([
            'is_active' => true,
        ]);

        $appointment = Appointment::factory()->create();

        $this->actingAs($receptionist)
            ->postJson("/api/appointments/{$appointment->id}/complete")
            ->assertForbidden();
    }

    public function test_admin_cannot_authorize_complete_request(): void
    {
        $admin = User::factory()->admin()->create([
            'is_active' => true,
        ]);

        $appointment = Appointment::factory()->create();

        $this->actingAs($admin)
            ->postJson("/api/appointments/{$appointment->id}/complete")
            ->assertForbidden();
    }

    public function test_guest_cannot_authorize_complete_request(): void
    {
        $appointment = Appointment::factory()->create();

        $this->postJson("/api/appointments/{$appointment->id}/complete")
            ->assertUnauthorized();
    }

    public function test_doctor_notes_must_be_a_string(): void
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
            'status' => AppointmentStatus::IN_PROGRESS->value,
        ]);

        $response = $this->actingAs($doctorUser)->postJson(
            "/api/appointments/{$appointment->id}/complete",
            ['doctor_notes' => ['invalid']]
        );

        $response->assertUnprocessable()
            ->assertJsonValidationErrors('doctor_notes');
    }
}
