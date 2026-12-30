<?php

namespace Tests\Feature\Appointments;

use App\Models\Appointment;
use App\Models\AppointmentSlot;
use App\Models\Doctor;
use App\Models\Clinic;
use App\Models\Patient;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CancelAppointmentRequestTest extends TestCase
{
	use RefreshDatabase;

	public function test_patient_cannot_cancel_another_patient_appointment(): void
	{
	    $user = User::factory()->patient()->create([
	        'is_active' => true,
	    ]);

	    $anotherPatient = Patient::factory()->create();

	    $appointment = Appointment::factory()->create([
	        'patient_id' => $anotherPatient->id,
	    ]);

	    $response = $this->actingAs($user)->postJson(
	        "/api/appointments/{$appointment->id}/cancel"
	    );

	    $response->assertForbidden();
	}

	public function test_patient_can_cancel_own_appointment_request(): void
	{
	    $user = User::factory()->patient()->create([
	        'is_active' => true,
	    ]);

	    $patient = $user->patient()->create();

	    $doctor = Doctor::factory()->create();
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
	        'patient_id' => $patient->id,
	        'appointment_slot_id' => $slot->id,
	    ]);

	    $response = $this->actingAs($user)->postJson(
	        "/api/appointments/{$appointment->id}/cancel"
	    );

	    $response->assertOk();
	}

	public function test_reason_must_be_a_string(): void
	{
	    $user = User::factory()->patient()->create([
	        'is_active' => true,
	    ]);

	    $patient = $user->patient()->create();

	    $doctor = Doctor::factory()->create();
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
	        'patient_id' => $patient->id,
	        'appointment_slot_id' => $slot->id,
	    ]);

	    $response = $this->actingAs($user)->postJson(
	        "/api/appointments/{$appointment->id}/cancel",
	        ['cancellation_reason' => ['invalid']]
	    );

	    $response->assertUnprocessable()
	        ->assertJsonValidationErrors('cancellation_reason');
	}

	public function test_reason_is_optional(): void
	{
	    $user = User::factory()->patient()->create([
	        'is_active' => true,
	    ]);

	    $patient = $user->patient()->create();

	    $doctor = Doctor::factory()->create();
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
	        'patient_id' => $patient->id,
	        'appointment_slot_id' => $slot->id,
	    ]);

	    $response = $this->actingAs($user)->postJson(
	        "/api/appointments/{$appointment->id}/cancel"
	    );

	    $response->assertOk();
	}

	public function test_guest_cannot_cancel_appointment(): void
	{
		$appointment = Appointment::factory()->create();

        $this->postJson("/api/appointments/{$appointment->id}/cancel")
            ->assertUnauthorized();
	}
}
