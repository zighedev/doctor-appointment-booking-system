<?php

namespace Tests\Feature\Appointments;

use App\Enums\AppointmentStatus;
use App\Enums\AppointmentSlotStatus;
use App\Enums\BookingConfirmationMode;
use App\Enums\PaymentMethod;
use App\Enums\PaymentPolicy;
use App\Models\Appointment;
use App\Models\AppointmentSlot;
use App\Models\Clinic;
use App\Models\Doctor;
use App\Models\Patient;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class AppointmentControllerTest extends TestCase
{
    use RefreshDatabase;


    private User $patientUser;
    private User $doctorUser;
    private User $receptionistUser;
    private User $adminUser;
    private Doctor $doctor;
    private Patient $patient;

    protected function setUp(): void
    {
        parent::setUp();

        $this->patientUser = User::factory()->patient()->create([
            'is_active' => true,
        ]);

        $this->doctorUser = User::factory()->doctor()->create([
            'is_active' => true,
        ]);

        $this->receptionistUser = User::factory()->receptionist()->create([
            'is_active' => true,
        ]);

        $this->adminUser = User::factory()->admin()->create([
            'is_active' => true,
        ]);

        $this->doctor = Doctor::factory()->create([
            'user_id' => $this->doctorUser->id,
        ]);

        $this->patient = Patient::factory()->create([
            'user_id' => $this->patientUser->id,
        ]);
    }

    // index
    public function test_guest_cannot_view_appointments(): void
    {
        $response = $this->getJson('/api/appointments');

        $response->assertUnauthorized();
    }

    public function test_patient_can_only_view_own_appointments(): void
    {
        $ownAppointment = Appointment::factory()->create([
            'patient_id' => $this->patient->id,
        ]);

        $anotherPatientUser = User::factory()->patient()->create([
            'is_active' => true,
        ]);

        $anotherPatient = Patient::factory()->create([
            'user_id' => $anotherPatientUser->id,
        ]);

        Appointment::factory()->create([
            'patient_id' => $anotherPatient->id,
        ]);

        $response = $this->actingAs($this->patientUser)
            ->getJson('/api/appointments');

        $response->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonFragment([
                'id' => $ownAppointment->id,
            ]);
    }

    public function test_doctor_can_only_view_own_appointments(): void
    {
        $anotherDoctorUser = User::factory()->doctor()->create([
            'is_active' => true,
        ]);

        $anotherDoctor = Doctor::factory()->create([
            'user_id' => $anotherDoctorUser->id,
        ]);

        $clinic = Clinic::factory()->create();

        $slot = AppointmentSlot::factory()->create([
            'doctor_id' => $this->doctor->id,
            'clinic_id' => $clinic->id,
        ]);

        $anotherSlot = AppointmentSlot::factory()->create([
            'doctor_id' => $anotherDoctor->id,
            'clinic_id' => $clinic->id,
        ]);

        $anotherPatient = Patient::factory()->create();

        $ownAppointment = Appointment::factory()->create([
            'patient_id' => $this->patient->id,
            'appointment_slot_id' => $slot->id,
        ]);

        Appointment::factory()->create([
            'patient_id' => $anotherPatient->id,
            'appointment_slot_id' => $anotherSlot->id,
        ]);

        $response = $this->actingAs($this->doctorUser)
            ->getJson('/api/appointments');

        $response->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonFragment([
                'id' => $ownAppointment->id,
            ]);
    }

    public function test_receptionist_can_only_view_appointments_in_assigned_active_clinics(): void
    {
        $clinic = Clinic::factory()->create();
        $anotherClinic = Clinic::factory()->create();

        $this->receptionistUser->clinics()->attach($clinic->id, [
            'is_active' => true,
        ]);

        $doctorSlot = AppointmentSlot::factory()->create([
            'doctor_id' => $this->doctor->id,
            'clinic_id' => $clinic->id,
        ]);

        $anotherSlot = AppointmentSlot::factory()->create([
            'doctor_id' => $this->doctor->id,
            'clinic_id' => $anotherClinic->id,
        ]);

        $ownAppointment = Appointment::factory()->create([
            'patient_id' => $this->patient->id,
            'appointment_slot_id' => $doctorSlot->id,
        ]);

        Appointment::factory()->create([
            'patient_id' => $this->patient->id,
            'appointment_slot_id' => $anotherSlot->id,
        ]);

        $response = $this->actingAs($this->receptionistUser)
            ->getJson('/api/appointments');

        $response->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonFragment([
                'id' => $ownAppointment->id,
            ]);
    }

    public function test_admin_can_view_all_appointments(): void
    {
        $clinic = Clinic::factory()->create();
        $anotherClinic = Clinic::factory()->create();

        $slot = AppointmentSlot::factory()->create([
            'doctor_id' => $this->doctor->id,
            'clinic_id' => $clinic->id,
        ]);

        $anotherSlot = AppointmentSlot::factory()->create([
            'doctor_id' => $this->doctor->id,
            'clinic_id' => $anotherClinic->id,
        ]);

        $appointmentOne = Appointment::factory()->create([
            'patient_id' => $this->patient->id,
            'appointment_slot_id' => $slot->id,
        ]);

        $appointmentTwo = Appointment::factory()->create([
            'patient_id' => $this->patient->id,
            'appointment_slot_id' => $anotherSlot->id,
        ]);

        $response = $this->actingAs($this->adminUser)
            ->getJson('/api/appointments');

        $response->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonFragment(['id' => $appointmentOne->id])
            ->assertJsonFragment(['id' => $appointmentTwo->id]);
    }

    public function test_listing_returns_basic_appointment_data_and_private_data_is_omitted(): void
    {
        $clinic = Clinic::factory()->create();

        $slot = AppointmentSlot::factory()->create([
            'doctor_id' => $this->doctor->id,
            'clinic_id' => $clinic->id,
        ]);

        $appointment = Appointment::factory()->create([
            'patient_id' => $this->patient->id,
            'appointment_slot_id' => $slot->id,
        ]);

        $response = $this->actingAs($this->adminUser)
            ->getJson('/api/appointments');

        $response->assertOk()
            ->assertJsonPath('data.0.id', $appointment->id)
            ->assertJsonPath('data.0.status', $appointment->status)
            ->assertJsonPath('data.0.payment_method', $appointment->payment_method)
            ->assertJsonPath('data.0.consultation_fee', $appointment->consultation_fee)
            ->assertJsonPath('data.0.patient.id', $appointment->patient->id)
            ->assertJsonPath('data.0.appointment_slot.date',$appointment->appointmentSlot->slot_date->toDateString())
            ->assertJsonPath('data.0.appointment_slot.doctor.id', $this->doctor->id)
            ->assertJsonPath('data.0.appointment_slot.clinic.id', $clinic->id)

            ->assertJsonMissingPath('doctor_notes')
            ->assertJsonMissingPath('patient_notes')
            ->assertJsonMissingPath('payments')
            ->assertJsonMissingPath('reason')
            ->assertJsonMissingPath('review')
            ->assertJsonMissingPath('data.0.booked_by')
            ->assertJsonMissingPath('data.0.cancelled_by')
            ->assertJsonMissingPath('data.0.checked_in_by')
            ->assertJsonMissingPath('data.0.reschedulings')
            ->assertJsonMissingPath('data.0.cancellation_reason')
            ->assertJsonMissingPath('data.0.rejection_reason')
            ->assertJsonMissingPath('data.0.expires_at')
            ->assertJsonMissingPath('data.0.confirmed_at');
    }

    public function test_inactive_user_cannot_view_appointments(): void
    {
        $this->patientUser->is_active = false;
        $this->patientUser->save();

        $response = $this->actingAs($this->patientUser)
            ->getJson('/api/appointments');

        $response->assertForbidden();
    }

    public function test_user_without_allowed_role_cannot_view_appointments(): void
    {
        $user = User::factory()->create([
            'is_active' => true,
        ]);

        $response = $this->actingAs($user)
            ->getJson('/api/appointments');

        $response->assertForbidden();
    }

    public function test_receptionist_cannot_view_appointments_in_inactive_clinic_assignment(): void
    {
        $clinic = Clinic::factory()->create();

        $this->receptionistUser->clinics()->attach($clinic->id, [
            'is_active' => false,
        ]);

        $slot = AppointmentSlot::factory()->create([
            'doctor_id' => $this->doctor->id,
            'clinic_id' => $clinic->id,
        ]);

        Appointment::factory()->create([
            'patient_id' => $this->patient->id,
            'appointment_slot_id' => $slot->id,
        ]);

        $response = $this->actingAs($this->receptionistUser)
            ->getJson('/api/appointments');

        $response->assertOk()
            ->assertJsonCount(0, 'data');
    }

    public function test_appointments_are_paginated(): void
    {
        Appointment::factory()
            ->count(16)
            ->create([
                'patient_id' => $this->patient->id,
            ]);

        $response = $this->actingAs($this->patientUser)
            ->getJson('/api/appointments');

        $response->assertOk()
            ->assertJsonCount(15, 'data')
            ->assertJsonPath('meta.per_page', 15)
            ->assertJsonPath('meta.total', 16)
            ->assertJsonPath('meta.current_page', 1);
    }

    public function test_appointments_can_be_viewed_on_second_page(): void
    {
        Appointment::factory()
            ->count(16)
            ->create([
                'patient_id' => $this->patient->id,
            ]);

        $response = $this->actingAs($this->patientUser)
            ->getJson('/api/appointments?page=2');

        $response->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('meta.current_page', 2)
            ->assertJsonPath('meta.total', 16);
    }

    public function test_appointments_are_ordered_by_latest_created_at(): void
    {
        $olderAppointment = Appointment::factory()->create([
            'patient_id' => $this->patient->id,
            'created_at' => now()->subDays(2),
        ]);

        $newerAppointment = Appointment::factory()->create([
            'patient_id' => $this->patient->id,
            'created_at' => now()->subDay(),
        ]);

        $response = $this->actingAs($this->patientUser)
            ->getJson('/api/appointments');

        $response->assertOk()
            ->assertJsonPath('data.0.id', $newerAppointment->id)
            ->assertJsonPath('data.1.id', $olderAppointment->id);
    }

    // show
    public function test_patient_can_view_own_appointment(): void
    {
        $appointment = Appointment::factory()->create([
            'patient_id' => $this->patient->id,
        ]);

        $response = $this->actingAs($this->patientUser)
            ->getJson("/api/appointments/{$appointment->id}");

        $response->assertOk()
            ->assertJsonPath('data.id', $appointment->id);
    }

    public function test_patient_cannot_view_another_patients_appointment(): void
    {
        $anotherPatientUser = User::factory()->patient()->create([
            'is_active' => true,
        ]);
        $anotherPatient = Patient::factory()->create([
            'user_id' => $anotherPatientUser->id,
        ]);

        $appointment = Appointment::factory()->create([
            'patient_id' => $anotherPatient->id,
        ]);

        $response = $this->actingAs($this->patientUser)
            ->getJson("/api/appointments/{$appointment->id}");

        $response->assertForbidden();
    }

    public function test_doctor_cannot_view_another_doctors_appointment(): void
    {
        $anotherDoctorUser = User::factory()->doctor()->create([
            'is_active' => true,
        ]);

        $anotherDoctor = Doctor::factory()->create([
            'user_id' => $anotherDoctorUser->id,
        ]);

        $clinic = Clinic::factory()->create();

        $slot = AppointmentSlot::factory()->create([
            'doctor_id' => $anotherDoctor->id,
            'clinic_id' => $clinic->id,
        ]);

        $appointment = Appointment::factory()->create([
            'patient_id' => $this->patient->id,
            'appointment_slot_id' => $slot->id,
        ]);

        $response = $this->actingAs($this->doctorUser)
            ->getJson("/api/appointments/{$appointment->id}");

        $response->assertForbidden();
    }

    public function test_doctor_can_view_own_appointment(): void
    {
        $clinic = Clinic::factory()->create();

        $slot = AppointmentSlot::factory()->create([
            'doctor_id' => $this->doctor->id,
            'clinic_id' => $clinic->id,
        ]);

        $appointment = Appointment::factory()->create([
            'patient_id' => $this->patient->id,
            'appointment_slot_id' => $slot->id,
        ]);

        $response = $this->actingAs($this->doctorUser)
            ->getJson("/api/appointments/{$appointment->id}");

        $response->assertOk()
            ->assertJsonPath('data.id', $appointment->id);
    }

    public function test_receptionist_can_view_appointment_in_assigned_active_clinic(): void
    {
        $clinic = Clinic::factory()->create();

        $this->receptionistUser->clinics()->attach($clinic->id, [
            'is_active' => true,
        ]);

        $slot = AppointmentSlot::factory()->create([
            'doctor_id' => $this->doctor->id,
            'clinic_id' => $clinic->id,
        ]);

        $appointment = Appointment::factory()->create([
            'patient_id' => $this->patient->id,
            'appointment_slot_id' => $slot->id,
        ]);

        $response = $this->actingAs($this->receptionistUser)
            ->getJson("/api/appointments/{$appointment->id}");

        $response->assertOk()
            ->assertJsonPath('data.id', $appointment->id);
    }

    public function test_receptionist_cannot_view_appointment_in_another_clinic(): void
    {
        $clinic = Clinic::factory()->create();
        $anotherClinic = Clinic::factory()->create();

        $this->receptionistUser->clinics()->attach($clinic->id, [
            'is_active' => true,
        ]);

        $slot = AppointmentSlot::factory()->create([
            'doctor_id' => $this->doctor->id,
            'clinic_id' => $anotherClinic->id,
        ]);

        $appointment = Appointment::factory()->create([
            'patient_id' => $this->patient->id,
            'appointment_slot_id' => $slot->id,
        ]);

        $response = $this->actingAs($this->receptionistUser)
            ->getJson("/api/appointments/{$appointment->id}");

        $response->assertForbidden();
    }

    public function test_receptionist_cannot_view_appointment_with_inactive_clinic_assignment(): void
    {
        $clinic = Clinic::factory()->create();

        $this->receptionistUser->clinics()->attach($clinic->id, [
            'is_active' => false,
        ]);

        $slot = AppointmentSlot::factory()->create([
            'doctor_id' => $this->doctor->id,
            'clinic_id' => $clinic->id,
        ]);

        $appointment = Appointment::factory()->create([
            'patient_id' => $this->patient->id,
            'appointment_slot_id' => $slot->id,
        ]);

        $response = $this->actingAs($this->receptionistUser)
            ->getJson("/api/appointments/{$appointment->id}");

        $response->assertForbidden();
    }

    public function test_admin_can_view_any_appointment(): void
    {
        $clinic = Clinic::factory()->create();

        $slot = AppointmentSlot::factory()->create([
            'doctor_id' => $this->doctor->id,
            'clinic_id' => $clinic->id,
        ]);

        $appointment = Appointment::factory()->create([
            'patient_id' => $this->patient->id,
            'appointment_slot_id' => $slot->id,
        ]);

        $response = $this->actingAs($this->adminUser)
            ->getJson("/api/appointments/{$appointment->id}");

        $response->assertOk()
            ->assertJsonPath('data.id', $appointment->id);
    }

    public function test_inactive_user_cannot_view_appointment(): void
    {
        $this->patientUser->is_active = false;
        $this->patientUser->save();

        $appointment = Appointment::factory()->create([
            'patient_id' => $this->patient->id,
        ]);

        $response = $this->actingAs($this->patientUser)
            ->getJson("/api/appointments/{$appointment->id}");

        $response->assertForbidden();
    }

    public function test_show_returns_404_when_appointment_does_not_exist(): void
    {
        $response = $this->actingAs($this->patientUser)
            ->getJson('/api/appointments/99999');

        $response->assertNotFound();
    }

    public function test_show_returns_loaded_appointment_relationships(): void
    {
        $clinic = Clinic::factory()->create();

        $this->doctor->clinics()->attach($clinic->id, [
            'is_active' => true,
        ]);

        $slot = AppointmentSlot::factory()->create([
            'doctor_id' => $this->doctor->id,
            'clinic_id' => $clinic->id,
        ]);

        $appointment = Appointment::factory()->create([
            'patient_id' => $this->patient->id,
            'appointment_slot_id' => $slot->id,
        ]);

        $response = $this->actingAs($this->patientUser)
            ->getJson("/api/appointments/{$appointment->id}");

        $response->assertOk()
            ->assertJsonPath('data.patient.id', $appointment->patient_id)
            ->assertJsonPath('data.patient.user.id', $appointment->patient->user->id)
            ->assertJsonPath('data.appointment_slot.date', $slot->slot_date->toDateString())
            ->assertJsonPath('data.appointment_slot.doctor.id', $slot->doctor->id)
            ->assertJsonPath('data.appointment_slot.doctor.user.id', $slot->doctor->user->id)
            ->assertJsonPath('data.appointment_slot.clinic.id', $slot->clinic->id)
            ->assertJsonPath('data.booked_by', null)
            ->assertJsonPath('data.cancelled_by', null)
            ->assertJsonPath('data.checked_in_by', null)
            ->assertJsonPath('data.payments', [])
            ->assertJsonPath('data.reschedulings', [])
            ->assertJsonPath('data.review', null);
    }


    // Store
    public function test_patient_can_create_own_appointment(): void
    {
        Carbon::setTestNow('2026-12-25 10:00:00');

        try {
            $clinic = Clinic::factory()->create([
                'is_active' => true,
                'booking_confirmation_mode' => BookingConfirmationMode::AUTO_CONFIRM,
                'payment_policy' => PaymentPolicy::PAY_AT_CLINIC,
                'payment_methods' => ['cash', 'card'],
                'timezone' => 'Africa/Algiers',
            ]);

            $this->doctor->is_verified = true;
            $this->doctor->is_accepting_appointments = true;
            $this->doctor->save();

            $this->doctor->clinics()->attach($clinic->id, [
                'consultation_fee' => 1000,
                'is_active' => true,
            ]);

            $slot = AppointmentSlot::factory()->create([
                'doctor_id' => $this->doctor->id,
                'clinic_id' => $clinic->id,
                'slot_date' => '2026-12-26',
                'start_time' => '10:00:00',
                'end_time' => '10:30:00',
                'status' => AppointmentSlotStatus::AVAILABLE,
            ]);

            $response = $this->actingAs($this->patientUser)
                ->postJson('/api/appointments', [
                    'slot_id' => $slot->id,
                    'payment_method' => PaymentMethod::CASH->value,
                    'patient_notes' => 'General consultation',
                ]);

            $response->assertCreated()
                ->assertJsonPath('data.patient.id', $this->patient->id)
                ->assertJsonPath('data.appointment_slot.date', '2026-12-26')
                ->assertJsonPath('data.status', AppointmentStatus::CONFIRMED->value);

            $this->assertDatabaseHas('appointments', [
                'patient_id' => $this->patient->id,
                'appointment_slot_id' => $slot->id,
                'booked_by_id' => $this->patientUser->id,
            ]);

            $this->assertDatabaseHas('appointment_slots', [
                'id' => $slot->id,
                'status' => AppointmentSlotStatus::BOOKED->value,
            ]);
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_patient_can_create_appointment_without_patient_notes(): void
    {
        Carbon::setTestNow('2026-12-25 10:00:00');

        try {
            $clinic = Clinic::factory()->create([
                'is_active' => true,
                'booking_confirmation_mode' => BookingConfirmationMode::AUTO_CONFIRM,
                'payment_policy' => PaymentPolicy::PAY_AT_CLINIC,
                'payment_methods' => ['cash', 'card'],
                'timezone' => 'Africa/Algiers',
            ]);

            $this->doctor->is_verified = true;
            $this->doctor->is_accepting_appointments = true;
            $this->doctor->save();

            $this->doctor->clinics()->attach($clinic->id, [
                'consultation_fee' => 1000,
                'is_active' => true,
            ]);

            $slot = AppointmentSlot::factory()->create([
                'doctor_id' => $this->doctor->id,
                'clinic_id' => $clinic->id,
                'slot_date' => '2026-12-26',
                'start_time' => '10:00:00',
                'end_time' => '10:30:00',
                'status' => AppointmentSlotStatus::AVAILABLE,
            ]);

            $response = $this->actingAs($this->patientUser)
                ->postJson('/api/appointments', [
                    'slot_id' => $slot->id,
                    'payment_method' => PaymentMethod::CASH->value,
                ]);

            $response->assertCreated()
                ->assertJsonPath('data.patient.id', $this->patient->id)
                ->assertJsonPath('data.appointment_slot.date', '2026-12-26')
                ->assertJsonPath('data.status', AppointmentStatus::CONFIRMED->value);

            $this->assertDatabaseHas('appointments', [
                'patient_id' => $this->patient->id,
                'appointment_slot_id' => $slot->id,
                'patient_notes' => null,
                'booked_by_id' => $this->patientUser->id,
            ]);
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_patient_can_create_appointment_with_null_patient_id(): void
    {
        Carbon::setTestNow('2026-12-25 10:00:00');

        try {
            $clinic = Clinic::factory()->create([
                'is_active' => true,
                'booking_confirmation_mode' => BookingConfirmationMode::AUTO_CONFIRM,
                'payment_policy' => PaymentPolicy::PAY_AT_CLINIC,
                'payment_methods' => ['cash', 'card'],
                'timezone' => 'Africa/Algiers',
            ]);

            $this->doctor->is_verified = true;
            $this->doctor->is_accepting_appointments = true;
            $this->doctor->save();

            $this->doctor->clinics()->attach($clinic->id, [
                'consultation_fee' => 1000,
                'is_active' => true,
            ]);

            $slot = AppointmentSlot::factory()->create([
                'doctor_id' => $this->doctor->id,
                'clinic_id' => $clinic->id,
                'slot_date' => '2026-12-26',
                'start_time' => '10:00:00',
                'end_time' => '10:30:00',
                'status' => AppointmentSlotStatus::AVAILABLE,
            ]);

            $response = $this->actingAs($this->patientUser)
                ->postJson('/api/appointments', [
                    'slot_id' => $slot->id,
                    'payment_method' => PaymentMethod::CASH->value,
                    'patient_notes' => 'General consultation',
                    'patient_id' => null,
                ]);

            $response->assertCreated()
                ->assertJsonPath('data.patient.id', $this->patient->id)
                ->assertJsonPath('data.appointment_slot.date', '2026-12-26')
                ->assertJsonPath('data.status', AppointmentStatus::CONFIRMED->value);

            $this->assertDatabaseHas('appointments', [
                'patient_id' => $this->patient->id,
                'appointment_slot_id' => $slot->id,
                'booked_by_id' => $this->patientUser->id,
            ]);

            $this->assertDatabaseHas('appointment_slots', [
                'id' => $slot->id,
                'status' => AppointmentSlotStatus::BOOKED->value,
            ]);
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_guest_cannot_create_appointment(): void
    {
        $response = $this->postJson('/api/appointments', [
            'slot_id' => 1,
            'payment_method' => 'cash',
        ]);

        $response->assertUnauthorized();
    }

    public function test_doctor_cannot_create_appointment(): void
    {
        $response = $this->actingAs($this->doctorUser)
            ->postJson('/api/appointments', [
                'slot_id' => 1,
                'payment_method' => 'cash',
            ]);

        $response->assertForbidden();
    }

    public function test_inactive_patient_cannot_create_appointment(): void
    {
        $this->patientUser->is_active = false;
        $this->patientUser->save();

        $response = $this->actingAs($this->patientUser)
            ->postJson('/api/appointments', [
                'slot_id' => 1,
                'payment_method' => 'cash',
            ]);

        $response->assertForbidden();
    }

    public function test_patient_cannot_create_appointment_without_required_fields(): void
    {
        $response = $this->actingAs($this->patientUser)
            ->postJson('/api/appointments', []);

        $response->assertUnprocessable()
            ->assertJsonValidationErrors([
                'slot_id',
                'payment_method',
            ]);
    }

    public function test_patient_cannot_create_appointment_with_invalid_payment_method(): void
    {
        $response = $this->actingAs($this->patientUser)
            ->postJson('/api/appointments', [
                'slot_id' => 1,
                'payment_method' => 'bitcoin',
            ]);

        $response->assertUnprocessable()
            ->assertJsonValidationErrors('payment_method');
    }

    public function test_patient_cannot_create_appointment_with_nonexistent_slot(): void
    {
        $response = $this->actingAs($this->patientUser)
            ->postJson('/api/appointments', [
                'slot_id' => 1,
                'payment_method' => 'cash',
            ]);

        $response->assertUnprocessable()
            ->assertJsonValidationErrors('slot_id');
    }

    public function test_patient_cannot_create_appointment_with_non_string_notes(): void
    {
        $response = $this->actingAs($this->patientUser)
            ->postJson('/api/appointments', [
                'slot_id' => 1,
                'payment_method' => 'cash',
                'patient_notes' => ['invalid'],
            ]);

        $response->assertUnprocessable()
            ->assertJsonValidationErrors('patient_notes');
    }

    public function test_patient_cannot_create_appointment_with_nonexistent_patient_id(): void
    {
        $response = $this->actingAs($this->patientUser)
            ->postJson('/api/appointments', [
                'slot_id' => 1,
                'payment_method' => 'cash',
                'patient_notes' => 'General consultation',
                'patient_id' => 9999,
            ]);

        $response->assertUnprocessable()
            ->assertJsonValidationErrors('patient_id');
    }

    public function test_patient_cannot_book_for_another_patient(): void
    {
        $anotherPatientUser = User::factory()->patient()->create([
            'is_active' => true,
        ]);

        $anotherPatient = Patient::factory()->create([
            'user_id' => $anotherPatientUser->id,
        ]);

        $clinic = Clinic::factory()->create();

        $this->doctor->clinics()->attach($clinic->id, [
            'consultation_fee' => 1000,
            'is_active' => true,
        ]);

        $slot = AppointmentSlot::factory()->create([
            'doctor_id' => $this->doctor->id,
            'clinic_id' => $clinic->id,
        ]);

        $response = $this->actingAs($this->patientUser)
            ->postJson('/api/appointments', [
                'slot_id' => $slot->id,
                'payment_method' => 'cash',
                'patient_id' => $anotherPatient->id,
            ]);

        $response->assertUnprocessable()
            ->assertJsonValidationErrors('patient');
    }

    public function test_receptionist_can_create_appointment_for_another_patient(): void
    {
        Carbon::setTestNow('2026-12-25 10:00:00');

        try {
            $clinic = Clinic::factory()->create([
                'is_active' => true,
                'booking_confirmation_mode' => BookingConfirmationMode::AUTO_CONFIRM,
                'payment_policy' => PaymentPolicy::PAY_AT_CLINIC,
                'payment_methods' => ['cash', 'card'],
                'timezone' => 'Africa/Algiers',
            ]);

            $this->doctor->is_verified = true;
            $this->doctor->is_accepting_appointments = true;
            $this->doctor->save();

            $this->doctor->clinics()->attach($clinic->id, [
                'consultation_fee' => 1000,
                'is_active' => true,
            ]);

            $this->receptionistUser->clinics()->attach($clinic->id, [
                'is_active' => true,
            ]);

            $slot = AppointmentSlot::factory()->create([
                'doctor_id' => $this->doctor->id,
                'clinic_id' => $clinic->id,
                'slot_date' => '2026-12-26',
                'start_time' => '10:00:00',
                'end_time' => '10:30:00',
                'status' => AppointmentSlotStatus::AVAILABLE,
            ]);

            $response = $this->actingAs($this->receptionistUser)
                ->postJson('/api/appointments', [
                    'slot_id' => $slot->id,
                    'payment_method' => PaymentMethod::CASH->value,
                    'patient_id' => $this->patient->id,
                    'patient_notes' => 'General consultation',
                ]);

            $response->assertCreated()
                ->assertJsonPath('data.patient.id', $this->patient->id)
                ->assertJsonPath('data.status', AppointmentStatus::CONFIRMED->value);

            $this->assertDatabaseHas('appointments', [
                'patient_id' => $this->patient->id,
                'appointment_slot_id' => $slot->id,
                'booked_by_id' => $this->receptionistUser->id,
            ]);
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_receptionist_cannot_create_appointment_for_unassigned_clinic(): void
    {
        Carbon::setTestNow('2026-12-25 10:00:00');

        try {
            $clinic = Clinic::factory()->create([
                'is_active' => true,
                'booking_confirmation_mode' => BookingConfirmationMode::AUTO_CONFIRM,
                'payment_policy' => PaymentPolicy::PAY_AT_CLINIC,
                'payment_methods' => ['cash', 'card'],
                'timezone' => 'Africa/Algiers',
            ]);

            $this->doctor->is_verified = true;
            $this->doctor->is_accepting_appointments = true;
            $this->doctor->save();

            $this->doctor->clinics()->attach($clinic->id, [
                'consultation_fee' => 1000,
                'is_active' => true,
            ]);

            $slot = AppointmentSlot::factory()->create([
                'doctor_id' => $this->doctor->id,
                'clinic_id' => $clinic->id,
                'slot_date' => '2026-12-26',
                'start_time' => '10:00:00',
                'end_time' => '10:30:00',
                'status' => AppointmentSlotStatus::AVAILABLE,
            ]);

            $response = $this->actingAs($this->receptionistUser)
                ->postJson('/api/appointments', [
                    'slot_id' => $slot->id,
                    'payment_method' => PaymentMethod::CASH->value,
                    'patient_id' => $this->patient->id,
                    'patient_notes' => 'General consultation',
                ]);

            $response->assertUnprocessable()
                ->assertJsonValidationErrors('clinic');
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_receptionist_cannot_create_appointment_for_inactive_clinic_assignment(): void
    {
        Carbon::setTestNow('2026-12-25 10:00:00');

        try {
            $clinic = Clinic::factory()->create([
                'is_active' => true,
                'booking_confirmation_mode' => BookingConfirmationMode::AUTO_CONFIRM,
                'payment_policy' => PaymentPolicy::PAY_AT_CLINIC,
                'payment_methods' => ['cash', 'card'],
                'timezone' => 'Africa/Algiers',
            ]);

            $this->doctor->is_verified = true;
            $this->doctor->is_accepting_appointments = true;
            $this->doctor->save();

            $this->doctor->clinics()->attach($clinic->id, [
                'consultation_fee' => 1000,
                'is_active' => true,
            ]);

            $this->receptionistUser->clinics()->attach($clinic->id, [
                'is_active' => false,
            ]);

            $slot = AppointmentSlot::factory()->create([
                'doctor_id' => $this->doctor->id,
                'clinic_id' => $clinic->id,
                'slot_date' => '2026-12-26',
                'start_time' => '10:00:00',
                'end_time' => '10:30:00',
                'status' => AppointmentSlotStatus::AVAILABLE,
            ]);

            $response = $this->actingAs($this->receptionistUser)
                ->postJson('/api/appointments', [
                    'slot_id' => $slot->id,
                    'payment_method' => PaymentMethod::CASH->value,
                    'patient_id' => $this->patient->id,
                    'patient_notes' => 'General consultation',
                ]);

            $response->assertUnprocessable()
                ->assertJsonValidationErrors('clinic');
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_admin_can_create_appointment_for_another_patient(): void
    {
        Carbon::setTestNow('2026-12-25 10:00:00');

        try {
            $clinic = Clinic::factory()->create([
                'is_active' => true,
                'booking_confirmation_mode' => BookingConfirmationMode::AUTO_CONFIRM,
                'payment_policy' => PaymentPolicy::PAY_AT_CLINIC,
                'payment_methods' => ['cash', 'card'],
                'timezone' => 'Africa/Algiers',
            ]);

            $this->doctor->is_verified = true;
            $this->doctor->is_accepting_appointments = true;
            $this->doctor->save();

            $this->doctor->clinics()->attach($clinic->id, [
                'consultation_fee' => 1000,
                'is_active' => true,
            ]);

            $slot = AppointmentSlot::factory()->create([
                'doctor_id' => $this->doctor->id,
                'clinic_id' => $clinic->id,
                'slot_date' => '2026-12-26',
                'start_time' => '10:00:00',
                'end_time' => '10:30:00',
                'status' => AppointmentSlotStatus::AVAILABLE,
            ]);

            $response = $this->actingAs($this->adminUser)
                ->postJson('/api/appointments', [
                    'slot_id' => $slot->id,
                    'payment_method' => PaymentMethod::CASH->value,
                    'patient_id' => $this->patient->id,
                    'patient_notes' => 'General consultation',
                ]);

            $response->assertCreated()
                ->assertJsonPath('data.patient.id', $this->patient->id)
                ->assertJsonPath('data.status', AppointmentStatus::CONFIRMED->value);

            $this->assertDatabaseHas('appointments', [
                'patient_id' => $this->patient->id,
                'appointment_slot_id' => $slot->id,
                'booked_by_id' => $this->adminUser->id,
            ]);
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_receptionist_cannot_create_appointment_without_patient_id(): void
    {
        $response = $this->actingAs($this->receptionistUser)
            ->postJson('/api/appointments', [
                'slot_id' => 1,
                'payment_method' => 'cash',
            ]);

        $response->assertUnprocessable()
            ->assertJsonValidationErrors('patient_id');
    }

    public function test_admin_cannot_create_appointment_without_patient_id(): void
    {
        $response = $this->actingAs($this->adminUser)
            ->postJson('/api/appointments', [
                'slot_id' => 1,
                'payment_method' => 'cash',
            ]);

        $response->assertUnprocessable()
            ->assertJsonValidationErrors('patient_id');
    }

    public function test_receptionist_cannot_create_appointment_for_nonexistent_patient(): void
    {
        $response = $this->actingAs($this->receptionistUser)
            ->postJson('/api/appointments', [
                'slot_id' => 1,
                'payment_method' => 'cash',
                'patient_id' => 999999,
            ]);

        $response->assertUnprocessable()
            ->assertJsonValidationErrors('patient_id');
    }

    public function test_admin_cannot_create_appointment_for_nonexistent_patient(): void
    {
        $response = $this->actingAs($this->adminUser)
            ->postJson('/api/appointments', [
                'slot_id' => 1,
                'payment_method' => 'cash',
                'patient_id' => 999999,
            ]);

        $response->assertUnprocessable()
            ->assertJsonValidationErrors('patient_id');
    }

    public function test_receptionist_cannot_create_appointment_for_inactive_patient(): void
    {
        Carbon::setTestNow('2026-12-25 10:00:00');

        try {
            $clinic = Clinic::factory()->create([
                'is_active' => true,
                'booking_confirmation_mode' => BookingConfirmationMode::AUTO_CONFIRM,
                'payment_policy' => PaymentPolicy::PAY_AT_CLINIC,
                'payment_methods' => ['cash', 'card'],
                'timezone' => 'Africa/Algiers',
            ]);

            $this->patientUser->is_active = false;
            $this->patientUser->save();

            $this->doctor->is_verified = true;
            $this->doctor->is_accepting_appointments = true;
            $this->doctor->save();

            $this->doctor->clinics()->attach($clinic->id, [
                'consultation_fee' => 1000,
                'is_active' => true,
            ]);

            $this->receptionistUser->clinics()->attach($clinic->id, [
                'is_active' => true,
            ]);

            $slot = AppointmentSlot::factory()->create([
                'doctor_id' => $this->doctor->id,
                'clinic_id' => $clinic->id,
                'slot_date' => '2026-12-26',
                'start_time' => '10:00:00',
                'end_time' => '10:30:00',
                'status' => AppointmentSlotStatus::AVAILABLE,
            ]);

            $response = $this->actingAs($this->receptionistUser)
                ->postJson('/api/appointments', [
                    'slot_id' => $slot->id,
                    'payment_method' => PaymentMethod::CASH->value,
                    'patient_id' => $this->patient->id,
                ]);

            $response->assertUnprocessable()
                ->assertJsonValidationErrors('patient');
        } finally {
            Carbon::setTestNow();
        }        
    }

    public function test_admin_cannot_create_appointment_for_inactive_patient(): void
    {
        Carbon::setTestNow('2026-12-25 10:00:00');

        try {
            $clinic = Clinic::factory()->create([
                'is_active' => true,
                'booking_confirmation_mode' => BookingConfirmationMode::AUTO_CONFIRM,
                'payment_policy' => PaymentPolicy::PAY_AT_CLINIC,
                'payment_methods' => ['cash', 'card'],
                'timezone' => 'Africa/Algiers',
            ]);

            $this->patientUser->is_active = false;
            $this->patientUser->save();

            $this->doctor->is_verified = true;
            $this->doctor->is_accepting_appointments = true;
            $this->doctor->save();

            $this->doctor->clinics()->attach($clinic->id, [
                'consultation_fee' => 1000,
                'is_active' => true,
            ]);

            $slot = AppointmentSlot::factory()->create([
                'doctor_id' => $this->doctor->id,
                'clinic_id' => $clinic->id,
                'slot_date' => '2026-12-26',
                'start_time' => '10:00:00',
                'end_time' => '10:30:00',
                'status' => AppointmentSlotStatus::AVAILABLE,
            ]);

            $response = $this->actingAs($this->adminUser)
                ->postJson('/api/appointments', [
                    'slot_id' => $slot->id,
                    'payment_method' => PaymentMethod::CASH->value,
                    'patient_id' => $this->patient->id,
                ]);

            $response->assertUnprocessable()
                ->assertJsonValidationErrors('patient');
        } finally {
            Carbon::setTestNow();
        }        
    }

    public function test_inactive_receptionist_cannot_create_appointment(): void
    {
        $this->receptionistUser->is_active = false;
        $this->receptionistUser->save();

        $response = $this->actingAs($this->receptionistUser)
            ->postJson('/api/appointments', [
                'slot_id' => 1,
                'payment_method' => 'cash',
                'patient_id' => $this->patient->id,
            ]);

        $response->assertForbidden();
    }

    public function test_inactive_admin_cannot_create_appointment(): void
    {
        $this->adminUser->is_active = false;
        $this->adminUser->save();

        $response = $this->actingAs($this->adminUser)
            ->postJson('/api/appointments', [
                'slot_id' => 1,
                'payment_method' => 'cash',
                'patient_id' => $this->patient->id,
            ]);

        $response->assertForbidden();
    }
}
