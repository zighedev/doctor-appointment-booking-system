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

    // Cancel
    public function test_patient_can_cancel_own_appointment(): void
    {
        $user = User::factory()->patient()->create([
            'is_active' => true,
        ]);

        $patient = $user->patient()->create();

        $appointment = Appointment::factory()->create([
            'patient_id' => $patient->id,
        ]);

        $policy = new AppointmentPolicy();

        $this->assertTrue($policy->cancel($user, $appointment));
    }

    public function test_patient_cannot_cancel_another_patient_appointment(): void
    {
        $user = User::factory()->patient()->create([
            'is_active' => true,
        ]);

        $anotherPatient = Patient::factory()->create();

        $appointment = Appointment::factory()->create([
            'patient_id' => $anotherPatient->id,
        ]);

        $policy = new AppointmentPolicy();

        $this->assertFalse($policy->cancel($user, $appointment));
    }

    public function test_inactive_patient_cannot_cancel_own_appointment(): void
    {
        $user = User::factory()->patient()->create([
            'is_active' => false,
        ]);

        $patient = $user->patient()->create();

        $appointment = Appointment::factory()->create([
            'patient_id' => $patient->id,
        ]);

        $policy = new AppointmentPolicy();

        $this->assertFalse($policy->cancel($user, $appointment));
    }

    public function test_doctor_can_cancel_assigned_appointment(): void
    {
        $doctor = Doctor::factory()->create();
        $user = $doctor->user;

        $user->is_active = true;
        $user->save();

        $slot = AppointmentSlot::factory()->create([
            'doctor_id' => $doctor->id,
        ]);

        $patient = Patient::factory()->create();

        $appointment = Appointment::factory()->create([
            'patient_id' => $patient->id,
            'appointment_slot_id' => $slot->id,
        ]);

        $policy = new AppointmentPolicy();

        $this->assertTrue($policy->cancel($user, $appointment));
    }

    public function test_doctor_cannot_cancel_another_doctor_appointment(): void
    {
        $doctor = Doctor::factory()->create();
        $otherDoctor = Doctor::factory()->create();

        $user = $doctor->user;
        $user->is_active = true;
        $user->save();

        $slot = AppointmentSlot::factory()->create([
            'doctor_id' => $otherDoctor->id,
        ]);

        $patient = Patient::factory()->create();

        $appointment = Appointment::factory()->create([
            'patient_id' => $patient->id,
            'appointment_slot_id' => $slot->id,
        ]);

        $policy = new AppointmentPolicy();

        $this->assertFalse($policy->cancel($user, $appointment));
    }

    public function test_inactive_doctor_cannot_cancel_assigned_appointment(): void
    {
        $doctor = Doctor::factory()->create();
        $user = $doctor->user;

        $user->is_active = false;
        $user->save();

        $slot = AppointmentSlot::factory()->create([
            'doctor_id' => $doctor->id,
        ]);

        $patient = Patient::factory()->create();

        $appointment = Appointment::factory()->create([
            'patient_id' => $patient->id,
            'appointment_slot_id' => $slot->id,
        ]);

        $policy = new AppointmentPolicy();

        $this->assertFalse($policy->cancel($user, $appointment));
    }

    public function test_receptionist_can_cancel_appointment_in_active_clinic(): void
    {
        $user = User::factory()->receptionist()->create([
            'is_active' => true,
        ]);

        $clinic = Clinic::factory()->create();

        $user->clinics()->attach($clinic->id, [
            'is_active' => true,
        ]);

        $doctor = Doctor::factory()->create();

        $slot = AppointmentSlot::factory()->create([
            'doctor_id' => $doctor->id,
            'clinic_id' => $clinic->id,
        ]);

        $patient = Patient::factory()->create();

        $appointment = Appointment::factory()->create([
            'patient_id' => $patient->id,
            'appointment_slot_id' => $slot->id,
        ]);

        $policy = new AppointmentPolicy();

        $this->assertTrue($policy->cancel($user, $appointment));
    }

    public function test_receptionist_cannot_cancel_appointment_with_inactive_clinic_assignment(): void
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
        ]);

        $patient = Patient::factory()->create();

        $appointment = Appointment::factory()->create([
            'patient_id' => $patient->id,
            'appointment_slot_id' => $slot->id,
        ]);

        $policy = new AppointmentPolicy();

        $this->assertFalse($policy->cancel($user, $appointment));
    }

    public function test_receptionist_cannot_cancel_appointment_in_unassigned_clinic(): void
    {
        $user = User::factory()->receptionist()->create([
            'is_active' => true,
        ]);

        $assignedClinic = Clinic::factory()->create();
        $otherClinic = Clinic::factory()->create();

        $user->clinics()->attach($assignedClinic->id, [
            'is_active' => true,
        ]);

        $doctor = Doctor::factory()->create();

        $slot = AppointmentSlot::factory()->create([
            'doctor_id' => $doctor->id,
            'clinic_id' => $otherClinic->id,
        ]);

        $patient = Patient::factory()->create();

        $appointment = Appointment::factory()->create([
            'patient_id' => $patient->id,
            'appointment_slot_id' => $slot->id,
        ]);

        $policy = new AppointmentPolicy();

        $this->assertFalse($policy->cancel($user, $appointment));
    }

    public function test_inactive_receptionist_cannot_cancel_appointment(): void
    {
        $user = User::factory()->receptionist()->create([
            'is_active' => false,
        ]);

        $assignedClinic = Clinic::factory()->create([
            'is_active' => true,
        ]);

        $user->clinics()->attach($assignedClinic->id, [
            'is_active' => true,
        ]);

        $doctor = Doctor::factory()->create();

        $slot = AppointmentSlot::factory()->create([
            'doctor_id' => $doctor->id,
            'clinic_id' => $assignedClinic->id,
        ]);

        $patient = Patient::factory()->create();

        $appointment = Appointment::factory()->create([
            'appointment_slot_id' => $slot->id,
        ]);

        $policy = new AppointmentPolicy();

        $this->assertFalse($policy->cancel($user, $appointment));
    }

    public function test_admin_can_cancel_any_appointment(): void
    {
        $user = User::factory()->admin()->create([
            'is_active' => true,
        ]);

        $appointment = Appointment::factory()->create();

        $policy = new AppointmentPolicy();

        $this->assertTrue($policy->cancel($user, $appointment));
    }

    public function test_inactive_admin_cannot_cancel_appointment(): void
    {
        $user = User::factory()->admin()->create([
            'is_active' => false,
        ]);

        $appointment = Appointment::factory()->create();

        $policy = new AppointmentPolicy();

        $this->assertFalse($policy->cancel($user, $appointment));
    }

    // Confirm
    public function test_patient_cannot_confirm_appointment(): void
    {
        $patient = Patient::factory()->create();
        $appointment = Appointment::factory()->create();

        $this->assertFalse($patient->user->can('confirm', $appointment));
    }

    public function test_assigned_doctor_can_confirm_appointment(): void
    {
        $doctor = Doctor::factory()->create();

        $appointment = Appointment::factory()->create([
            'appointment_slot_id' => AppointmentSlot::factory()->create([
                'doctor_id' => $doctor->id,
            ])->id,
        ]);

        $this->assertTrue($doctor->user->can('confirm', $appointment));
    }

    public function test_doctor_cannot_confirm_another_doctors_appointment(): void
    {
        $doctor = Doctor::factory()->create();
        $appointment = Appointment::factory()->create();

        $this->assertFalse($doctor->user->can('confirm', $appointment));
    }

    public function test_receptionist_can_confirm_appointment_in_active_clinic(): void
    {
        $user = User::factory()->receptionist()->create([
            'is_active' => true,
        ]);

        $appointment = Appointment::factory()->create();
        $clinicId = $appointment->appointmentSlot->clinic_id;

        $user->clinicStaff()->forceCreate([
            'clinic_id' => $clinicId,
            'is_active' => true,
        ]);

        $this->assertTrue($user->can('confirm', $appointment));
    }

    public function test_receptionist_cannot_confirm_appointment_in_inactive_clinic(): void
    {
        $user = User::factory()->receptionist()->create([
            'is_active' => true,
        ]);

        $appointment = Appointment::factory()->create();
        $clinicId = $appointment->appointmentSlot->clinic_id;

        $user->clinicStaff()->forceCreate([
            'clinic_id' => $clinicId,
            'is_active' => false,
        ]);

        $this->assertFalse($user->can('confirm', $appointment));
    }

    public function test_admin_can_confirm_any_appointment(): void
    {
        $admin = User::factory()->admin()->create([
            'is_active' => true,
        ]);

        $appointment = Appointment::factory()->create();

        $this->assertTrue($admin->can('confirm', $appointment));
    }

    // Reject
    public function test_patient_cannot_reject_appointment(): void
    {
        $patient = User::factory()->patient()->create([
            'is_active' => true,
        ]);

        $appointment = Appointment::factory()->create();

        $this->assertFalse($patient->can('reject', $appointment));
    }

    // CheckIn
    public function test_patient_cannot_check_in_appointment(): void
    {
        $patientUser = User::factory()->patient()->create([
            'is_active' => true,
        ]);

        $appointment = Appointment::factory()->create();

        $this->assertFalse($patientUser->can('checkIn', $appointment));
    }

    public function test_assigned_doctor_can_check_in_appointment(): void
    {
        $doctorUser = User::factory()->doctor()->create([
            'is_active' => true,
        ]);

        $doctor = Doctor::factory()->create([
            'user_id' => $doctorUser->id,
        ]);

        $appointment = Appointment::factory()->create();

        $appointment->appointmentSlot->doctor_id = $doctor->id;
        $appointment->appointmentSlot->save();

        $clinic = $appointment->appointmentSlot->clinic;

        $doctor->clinics()->attach($clinic->id, [
            'consultation_fee' => 1000,
            'is_active' => true,
        ]);

        $this->assertTrue($doctorUser->can('checkIn', $appointment));
    }

    public function test_doctor_cannot_check_in_another_doctors_appointment(): void
    {
        $doctorUser = User::factory()->doctor()->create([
            'is_active' => true,
        ]);

        $doctor = Doctor::factory()->create([
            'user_id' => $doctorUser->id,
        ]);

        $appointment = Appointment::factory()->create();

        $this->assertFalse($doctorUser->can('checkIn', $appointment));
    }

    public function test_receptionist_can_check_in_appointment_in_active_clinic(): void
    {
        $receptionist = User::factory()->receptionist()->create([
            'is_active' => true,
        ]);

        $appointment = Appointment::factory()->create();

        $clinicId = $appointment->appointmentSlot->clinic_id;

        $receptionist->clinicStaff()->forceCreate([
            'clinic_id' => $clinicId,
            'is_active' => true,
        ]);

        $this->assertTrue($receptionist->can('checkIn', $appointment));
    }

    public function test_receptionist_cannot_check_in_appointment_in_inactive_clinic(): void
    {
        $receptionist = User::factory()->receptionist()->create([
            'is_active' => true,
        ]);

        $appointment = Appointment::factory()->create();

        $receptionist->clinicStaff()->forceCreate([
            'clinic_id' => $appointment->appointmentSlot->clinic_id,
            'is_active' => false,
        ]);

        $this->assertFalse($receptionist->can('checkIn', $appointment));
    }

    public function test_admin_can_check_in_any_appointment(): void
    {
        $admin = User::factory()->admin()->create([
            'is_active' => true,
        ]);

        $appointment = Appointment::factory()->create();

        $this->assertTrue($admin->can('checkIn', $appointment));
    }

    public function test_inactive_admin_cannot_check_in_appointment(): void
    {
        $admin = User::factory()->admin()->create([
            'is_active' => false,
        ]);

        $appointment = Appointment::factory()->create();

        $this->assertFalse($admin->can('checkIn', $appointment));
    }

    // Start
    public function test_assigned_doctor_can_start_appointment(): void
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
        ]);

        $this->assertTrue($doctorUser->can('start', $appointment));
    }

    public function test_doctor_cannot_start_another_doctors_appointment(): void
    {
        $doctorUser = User::factory()->doctor()->create([
            'is_active' => true,
        ]);

        $doctor = Doctor::factory()->create([
            'user_id' => $doctorUser->id,
        ]);

        $appointment = Appointment::factory()->create();

        $this->assertFalse($doctorUser->can('start', $appointment));
    }

    public function test_inactive_assigned_doctor_cannot_start_appointment(): void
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
        ]);

        $this->assertFalse($doctorUser->can('start', $appointment));
    }

    public function test_doctor_cannot_start_appointment_in_inactive_clinic_association(): void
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
        ]);

        $this->assertFalse($doctorUser->can('start', $appointment));
    }

    public function test_patient_cannot_start_appointment(): void
    {
        $patientUser = User::factory()->patient()->create([
            'is_active' => true,
        ]);

        $patient = Patient::factory()->create([
            'user_id' => $patientUser->id,
        ]);

        $appointment = Appointment::factory()->create([
            'patient_id' => $patient->id,
        ]);

        $this->assertFalse($patientUser->can('start', $appointment));
    }

    public function test_receptionist_cannot_start_appointment(): void
    {
        $receptionist = User::factory()->receptionist()->create([
            'is_active' => true,
        ]);

        $appointment = Appointment::factory()->create();
        $clinicId = $appointment->appointmentSlot->clinic_id;

        $receptionist->clinicStaff()->forceCreate([
            'clinic_id' => $clinicId,
            'is_active' => true,
        ]);

        $this->assertFalse($receptionist->can('start', $appointment));
    }

    public function test_admin_cannot_start_appointment(): void
    {
        $admin = User::factory()->admin()->create([
            'is_active' => true,
        ]);

        $appointment = Appointment::factory()->create();

        $this->assertFalse($admin->can('start', $appointment));
    }

    // Complete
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
        ]);

        $this->assertTrue($doctorUser->can('complete', $appointment));
    }

    public function test_doctor_cannot_complete_another_doctors_appointment(): void
    {
        $doctorUser = User::factory()->doctor()->create([
            'is_active' => true,
        ]);

        $doctor = Doctor::factory()->create([
            'user_id' => $doctorUser->id,
        ]);

        $appointment = Appointment::factory()->create();

        $this->assertFalse($doctorUser->can('complete', $appointment));
    }

    public function test_inactive_assigned_doctor_cannot_complete_appointment(): void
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
        ]);

        $this->assertFalse($doctorUser->can('complete', $appointment));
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
        ]);

        $this->assertFalse($doctorUser->can('complete', $appointment));
    }

    public function test_patient_cannot_complete_appointment(): void
    {
        $patientUser = User::factory()->patient()->create([
            'is_active' => true,
        ]);

        $patient = Patient::factory()->create([
            'user_id' => $patientUser->id,
        ]);

        $appointment = Appointment::factory()->create([
            'patient_id' => $patient->id,
        ]);

        $this->assertFalse($patientUser->can('complete', $appointment));
    }

    public function test_receptionist_cannot_complete_appointment(): void
    {
        $receptionist = User::factory()->receptionist()->create([
            'is_active' => true,
        ]);

        $appointment = Appointment::factory()->create();
        $clinicId = $appointment->appointmentSlot->clinic_id;

        $receptionist->clinicStaff()->forceCreate([
            'clinic_id' => $clinicId,
            'is_active' => true,
        ]);

        $this->assertFalse($receptionist->can('complete', $appointment));
    }

    public function test_admin_cannot_complete_appointment(): void
    {
        $admin = User::factory()->admin()->create([
            'is_active' => true,
        ]);

        $appointment = Appointment::factory()->create();

        $this->assertFalse($admin->can('complete', $appointment));
    }

    // Reschedule
    public function test_patient_can_reschedule_own_appointment(): void
    {
        $patientUser = User::factory()->patient()->create([
            'is_active' => true,
        ]);

        $patient = $patientUser->patient()->create();

        $appointment = Appointment::factory()->create([
            'patient_id' => $patient->id,
        ]);

        $policy = new AppointmentPolicy();

        $this->assertTrue($policy->reschedule($patientUser, $appointment));
    }

    public function test_doctor_can_reschedule_assigned_appointment(): void
    {
        $doctorUser = User::factory()->doctor()->create([
            'is_active' => true,
        ]);

        $doctor = $doctorUser->doctor()->create();

        $slot = AppointmentSlot::factory()->create([
            'doctor_id' => $doctor->id,
        ]);

        $patient = Patient::factory()->create();

        $appointment = Appointment::factory()->create([
            'patient_id' => $patient->id,
            'appointment_slot_id' => $slot->id,
        ]);

        $policy = new AppointmentPolicy();

        $this->assertTrue($policy->reschedule($doctorUser, $appointment));
    }

    public function test_receptionist_can_reschedule_appointment_in_active_clinic(): void
    {
        $receptionist = User::factory()->receptionist()->create([
            'is_active' => true,
        ]);

        $clinic = Clinic::factory()->create();

        $receptionist->clinics()->attach($clinic->id, [
            'is_active' => true,
        ]);

        $doctor = Doctor::factory()->create();

        $slot = AppointmentSlot::factory()->create([
            'doctor_id' => $doctor->id,
            'clinic_id' => $clinic->id,
        ]);

        $patient = Patient::factory()->create();

        $appointment = Appointment::factory()->create([
            'patient_id' => $patient->id,
            'appointment_slot_id' => $slot->id,
        ]);

        $policy = new AppointmentPolicy();

        $this->assertTrue($policy->reschedule($receptionist, $appointment));
    }

    public function test_admin_can_reschedule_any_appointment(): void
    {
        $admin = User::factory()->admin()->create([
            'is_active' => true,
        ]);

        $appointment = Appointment::factory()->create();

        $policy = new AppointmentPolicy();

        $this->assertTrue($policy->reschedule($admin, $appointment));
    }

    public function test_patient_cannot_reschedule_another_patients_appointment(): void
    {
        $patientUser = User::factory()->patient()->create([
            'is_active' => true,
        ]);

        $patient = $patientUser->patient()->create();

        $anotherPatient = Patient::factory()->create();

        $appointment = Appointment::factory()->create([
            'patient_id' => $anotherPatient->id,
        ]);

        $policy = new AppointmentPolicy();

        $this->assertFalse($policy->reschedule($patientUser, $appointment));
    }

    public function test_doctor_cannot_reschedule_another_doctors_appointment(): void
    {
        $doctor = Doctor::factory()->create();
        $anotherDoctor = Doctor::factory()->create();

        $doctorUser = $doctor->user;
        $doctorUser->is_active = true;
        $doctorUser->save();

        $slot = AppointmentSlot::factory()->create([
            'doctor_id' => $anotherDoctor->id,
        ]);

        $appointment = Appointment::factory()->create([
            'appointment_slot_id' => $slot->id,
        ]);

        $policy = new AppointmentPolicy();

        $this->assertFalse($policy->reschedule($doctorUser, $appointment));
    }

    public function test_receptionist_cannot_reschedule_appointment_outside_active_clinic(): void
    {
        $receptionist = User::factory()->receptionist()->create([
            'is_active' => true,
        ]);

        $clinic = Clinic::factory()->create();
        $anotherClinic = Clinic::factory()->create();

        $receptionist->clinics()->attach($clinic->id, [
            'is_active' => true,
        ]);

        $doctor = Doctor::factory()->create();

        $slot = AppointmentSlot::factory()->create([
            'doctor_id' => $doctor->id,
            'clinic_id' => $anotherClinic->id,
        ]);

        $appointment = Appointment::factory()->create([
            'appointment_slot_id' => $slot->id,
        ]);

        $policy = new AppointmentPolicy();

        $this->assertFalse($policy->reschedule($receptionist, $appointment));
    }

    public function test_inactive_admin_cannot_reschedule_appointment(): void
    {
        $admin = User::factory()->admin()->create([
            'is_active' => false,
        ]);

        $appointment = Appointment::factory()->create();

        $policy = new AppointmentPolicy();

        $this->assertFalse($policy->reschedule($admin, $appointment));
    }
}
