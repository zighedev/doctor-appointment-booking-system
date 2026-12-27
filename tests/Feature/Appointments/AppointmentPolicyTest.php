<?php

namespace Tests\Feature\Appointments;

use App\Enums\AppointmentSlotStatus;
use App\Models\Appointment;
use App\Models\AppointmentSlot;
use App\Models\Clinic;
use App\Models\Doctor;
use App\Models\Patient;
use App\Models\User;
use App\Policies\AppointmentPolicy;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AppointmentPolicyTest extends TestCase
{
    use RefreshDatabase;

    public function test_active_user_can_view_any_appointments(): void
    {
        $user = User::factory()->patient()->create([
            'is_active' => true,
        ]);

        $policy = new AppointmentPolicy();

        $this->assertTrue($policy->viewAny($user));
    }

    public function test_inactive_user_cannot_view_any_appointments(): void
    {
        $user = User::factory()->create([
            'is_active' => false,
        ]);

        $policy = new AppointmentPolicy();

        $this->assertFalse($policy->viewAny($user));
    }

    public function test_active_user_without_allowed_role_cannot_view_any_appointments(): void
    {
        $user = User::factory()->create([
            'is_active' => true,
        ]);

        $policy = new AppointmentPolicy();

        $this->assertFalse($policy->viewAny($user));
    }

    public function test_active_patient_can_create_appointment(): void
    {
        $user = User::factory()->patient()->create([
            'is_active' => true,
        ]);

        $policy = new AppointmentPolicy();

        $this->assertTrue($policy->create($user));
    }

    public function test_inactive_patient_cannot_create_appointment(): void
    {
        $user = User::factory()->patient()->create([
            'is_active' => false,
        ]);

        $policy = new AppointmentPolicy();

        $this->assertFalse($policy->create($user));
    }

    public function test_active_receptionist_can_create_appointment(): void
    {
        $user = User::factory()->receptionist()->create([
            'is_active' => true,
        ]);

        $policy = new AppointmentPolicy();

        $this->assertTrue($policy->create($user));
    }

    public function test_active_admin_can_create_appointment(): void
    {
        $user = User::factory()->admin()->create([
            'is_active' => true,
        ]);

        $policy = new AppointmentPolicy();

        $this->assertTrue($policy->create($user));
    }

    public function test_active_doctor_cannot_create_appointment(): void
    {
        $user = User::factory()->doctor()->create([
            'is_active' => true,
        ]);

        $policy = new AppointmentPolicy();

        $this->assertFalse($policy->create($user));
    }

    public function test_patient_can_view_own_appointment(): void
    {
        $user = User::factory()->patient()->create([
            'is_active' => true,
        ]);

        $patient = $user->patient()->create();

        $appointment = Appointment::factory()->create([
            'patient_id' => $patient->id,
        ]);

        $policy = new AppointmentPolicy();

        $this->assertTrue($policy->view($user, $appointment));
    }

    public function test_inactive_patient_cannot_view_own_appointment(): void
    {
        $user = User::factory()->patient()->create([
            'is_active' => false,
        ]);

        $patient = $user->patient()->create();

        $appointment = Appointment::factory()->create([
            'patient_id' => $patient->id,
        ]);

        $policy = new AppointmentPolicy();

        $this->assertFalse($policy->view($user, $appointment));
    }

    public function test_patient_cannot_view_another_patients_appointment(): void
    {
        $user = User::factory()->patient()->create([
            'is_active' => true,
        ]);

        $anotherPatient = Patient::factory()->create();

        $appointment = Appointment::factory()->create([
            'patient_id' => $anotherPatient->id,
        ]);

        $policy = new AppointmentPolicy();

        $this->assertFalse($policy->view($user, $appointment));
    }

    public function test_doctor_can_view_appointment_assigned_to_him(): void
    {
        $doctor = Doctor::factory()->create();

        $user = $doctor->user;
        $user->is_active = true;
        $user->save();

        $clinic = Clinic::factory()->create([
            'is_active' => true,
        ]);

        $slot = AppointmentSlot::factory()->create([
            'doctor_id' => $doctor->id,
            'clinic_id' => $clinic->id,
            'slot_date' => '2026-12-23',
            'start_time' => '10:00:00',
            'end_time' => '10:30:00',
            'status' => AppointmentSlotStatus::AVAILABLE,
        ]);

        $patient = Patient::factory()->create();

        $appointment = Appointment::factory()->create([
            'patient_id' => $patient->id,
            'appointment_slot_id' => $slot->id,
        ]);

        $policy = new AppointmentPolicy();

        $this->assertTrue($policy->view($user, $appointment));
    }

    public function test_doctor_cannot_view_appointment_assigned_to_another_doctor(): void
    {
        $doctor = Doctor::factory()->create();
        $user = $doctor->user;
        $user->is_active = true;
        $user->save();

        $anotherDoctor = Doctor::factory()->create();
        $anotherDoctor->user->is_active = true;
        $anotherDoctor->user->save();

        $clinic = Clinic::factory()->create([
            'is_active' => true,
        ]);

        $slot = AppointmentSlot::factory()->create([
            'doctor_id' => $anotherDoctor->id,
            'clinic_id' => $clinic->id,
            'slot_date' => '2026-12-23',
            'start_time' => '10:00:00',
            'end_time' => '10:30:00',
            'status' => AppointmentSlotStatus::AVAILABLE,
        ]);

        $patient = Patient::factory()->create();

        $appointment = Appointment::factory()->create([
            'patient_id' => $patient->id,
            'appointment_slot_id' => $slot->id,
        ]);

        $policy = new AppointmentPolicy();

        $this->assertFalse($policy->view($user, $appointment));
    }

    public function test_receptionist_can_view_appointment_in_his_active_clinic(): void
    {
        $user = User::factory()->receptionist()->create([
            'is_active' => true,
        ]);

        $clinic = Clinic::factory()->create([
            'is_active' => true,
        ]);

        $user->clinics()->attach($clinic->id, [
            'is_active' => true,
        ]);

        $doctor = Doctor::factory()->create();

        $slot = AppointmentSlot::factory()->create([
            'doctor_id' => $doctor->id,
            'clinic_id' => $clinic->id,
            'slot_date' => '2026-12-23',
            'start_time' => '10:00:00',
            'end_time' => '10:30:00',
            'status' => AppointmentSlotStatus::AVAILABLE,
        ]);

        $patient = Patient::factory()->create();

        $appointment = Appointment::factory()->create([
            'patient_id' => $patient->id,
            'appointment_slot_id' => $slot->id,
        ]);

        $policy = new AppointmentPolicy();

        $this->assertTrue($policy->view($user, $appointment));
    }

    public function test_receptionist_cannot_view_appointment_in_another_clinic(): void
    {
        $user = User::factory()->receptionist()->create([
            'is_active' => true,
        ]);

        $assignedClinic = Clinic::factory()->create();
        $appointmentClinic = Clinic::factory()->create();

        $user->clinics()->attach($assignedClinic->id, [
            'is_active' => true,
        ]);

        $doctor = Doctor::factory()->create();

        $slot = AppointmentSlot::factory()->create([
            'doctor_id' => $doctor->id,
            'clinic_id' => $appointmentClinic->id,
            'slot_date' => '2026-12-23',
            'start_time' => '10:00:00',
            'end_time' => '10:30:00',
            'status' => AppointmentSlotStatus::AVAILABLE,
        ]);

        $patient = Patient::factory()->create();

        $appointment = Appointment::factory()->create([
            'patient_id' => $patient->id,
            'appointment_slot_id' => $slot->id,
        ]);

        $policy = new AppointmentPolicy();

        $this->assertFalse($policy->view($user, $appointment));
    }

    public function test_receptionist_cannot_view_appointment_in_inactive_clinic(): void
    {
        $user = User::factory()->receptionist()->create([
            'is_active' => true,
        ]);

        $clinic = Clinic::factory()->create();

        $user->clinics()->attach($clinic->id, [
            'is_active' => false,
        ]);

        $doctor = Doctor::factory()->create();

        $slot = AppointmentSlot::factory()->create([
            'doctor_id' => $doctor->id,
            'clinic_id' => $clinic->id,
            'slot_date' => '2026-12-23',
            'start_time' => '10:00:00',
            'end_time' => '10:30:00',
            'status' => AppointmentSlotStatus::AVAILABLE,
        ]);

        $patient = Patient::factory()->create();

        $appointment = Appointment::factory()->create([
            'patient_id' => $patient->id,
            'appointment_slot_id' => $slot->id,
        ]);

        $policy = new AppointmentPolicy();

        $this->assertFalse($policy->view($user, $appointment));
    }

    public function test_admin_can_view_any_appointment(): void
    {
        $user = User::factory()->admin()->create([
            'is_active' => true,
        ]);

        $patient = Patient::factory()->create();

        $appointment = Appointment::factory()->create([
            'patient_id' => $patient->id,
        ]);

        $policy = new AppointmentPolicy();

        $this->assertTrue($policy->view($user, $appointment));
    }

    public function test_inactive_admin_cannot_view_any_appointment(): void
    {
        $user = User::factory()->admin()->create([
            'is_active' => false,
        ]);

        $patient = Patient::factory()->create();

        $appointment = Appointment::factory()->create([
            'patient_id' => $patient->id,
        ]);

        $policy = new AppointmentPolicy();

        $this->assertFalse($policy->view($user, $appointment));
    }

    public function test_users_cannot_update_appointments(): void
    {
        $user = User::factory()->admin()->create([
            'is_active' => true,
        ]);

        $patient = Patient::factory()->create();

        $appointment = Appointment::factory()->create([
            'patient_id' => $patient->id,
        ]);

        $policy = new AppointmentPolicy();

        $this->assertFalse($policy->update($user, $appointment));
    }

    public function test_users_cannot_delete_appointments(): void
    {
        $user = User::factory()->admin()->create([
            'is_active' => true,
        ]);

        $patient = Patient::factory()->create();

        $appointment = Appointment::factory()->create([
            'patient_id' => $patient->id,
        ]);

        $policy = new AppointmentPolicy();

        $this->assertFalse($policy->delete($user, $appointment));
    }

    public function test_users_cannot_restore_appointments(): void
    {
        $user = User::factory()->admin()->create([
            'is_active' => true,
        ]);

        $patient = Patient::factory()->create();

        $appointment = Appointment::factory()->create([
            'patient_id' => $patient->id,
        ]);

        $policy = new AppointmentPolicy();

        $this->assertFalse($policy->restore($user, $appointment));
    }

    public function test_users_cannot_force_delete_appointments(): void
    {
        $user = User::factory()->admin()->create([
            'is_active' => true,
        ]);

        $patient = Patient::factory()->create();

        $appointment = Appointment::factory()->create([
            'patient_id' => $patient->id,
        ]);

        $policy = new AppointmentPolicy();

        $this->assertFalse($policy->forceDelete($user, $appointment));
    }
}
