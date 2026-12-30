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

class CheckInAppointmentRequestTest extends TestCase
{
    use RefreshDatabase;

    public function test_assigned_doctor_can_check_in_request(): void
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
            'status' => AppointmentStatus::CONFIRMED,
        ]);

        $this->actingAs($doctorUser)
            ->postJson("/api/appointments/{$appointment->id}/check-in")
            ->assertOk();
    }

    public function test_patient_cannot_authorize_check_in_request(): void
    {
        $patient = User::factory()->patient()->create([
            'is_active' => true,
        ]);

        $appointment = Appointment::factory()->create();

        $this->actingAs($patient)
            ->postJson("/api/appointments/{$appointment->id}/check-in")
            ->assertForbidden();
    }

    public function test_guest_cannot_authorize_check_in_request(): void
    {
        $appointment = Appointment::factory()->create();

        $this->postJson("/api/appointments/{$appointment->id}/check-in")
            ->assertUnauthorized();
    }

    public function test_receptionist_can_authorize_check_in_request(): void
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
            'status' => AppointmentStatus::CONFIRMED->value,
        ]);

        $this->actingAs($receptionist)
            ->postJson("/api/appointments/{$appointment->id}/check-in")
            ->assertOk();
    }

    public function test_receptionist_cannot_authorize_check_in_request_in_inactive_clinic(): void
    {
        $receptionist = User::factory()->receptionist()->create([
            'is_active' => true,
        ]);

        $clinic = Clinic::factory()->create();

        $receptionist->clinicStaff()->forceCreate([
            'clinic_id' => $clinic->id,
            'is_active' => false,
        ]);

        $doctor = Doctor::factory()->create();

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

        $this->actingAs($receptionist)
            ->postJson("/api/appointments/{$appointment->id}/check-in")
            ->assertForbidden();
    }

    public function test_admin_can_authorize_check_in_request(): void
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
            'status' => AppointmentStatus::CONFIRMED->value,
        ]);

        $this->actingAs($admin)
            ->postJson("/api/appointments/{$appointment->id}/check-in")
            ->assertOk();
    }

    public function test_inactive_admin_cannot_authorize_check_in_request(): void
    {
        $admin = User::factory()->admin()->create([
            'is_active' => false,
        ]);

        $appointment = Appointment::factory()->create();

        $this->actingAs($admin)
            ->postJson("/api/appointments/{$appointment->id}/check-in")
            ->assertForbidden();
    }
}
