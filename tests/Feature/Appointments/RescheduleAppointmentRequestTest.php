<?php

namespace Tests\Feature\Appointments;

use App\Models\Appointment;
use App\Models\AppointmentSlot;
use App\Models\Doctor;
use App\Models\Clinic;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class RescheduleAppointmentRequestTest extends TestCase
{
	use RefreshDatabase;

	private Appointment $appointment;
	private AppointmentSlot $newSlot;
	private Clinic $clinic;
	private Doctor $doctor;
	private User $doctorUser;
	

	protected function setUp(): void
	{
		parent::setUp();

		$this->doctorUser = User::factory()->doctor()->create([
            'is_active' => true,
        ]);

		$this->doctor = Doctor::factory()->create([
            'user_id' => $this->doctorUser->id,
            'is_verified' => true,
            'is_accepting_appointments' => true,
        ]);

        $this->clinic = Clinic::factory()->create();

        $this->doctor->clinics()->attach($this->clinic->id, [
            'consultation_fee' => 1000,
            'is_active' => true,
        ]);

        $this->newSlot = AppointmentSlot::factory()->create([
            'doctor_id' => $this->doctor->id,
            'clinic_id' => $this->clinic->id,
            'start_time' => '11:00',
            'end_time' => '11:30',
        ]);

        $slot = AppointmentSlot::factory()->create([
            'doctor_id' => $this->doctor->id,
            'clinic_id' => $this->clinic->id,
            'start_time' => '09:00',
            'end_time' => '09:30',
        ]);

		$this->appointment = Appointment::factory()->create([
            'appointment_slot_id' => $slot->id,
        ]);
	}

	public function test_assigned_doctor_can_reschedule_appointment(): void
    {
        $this->actingAs($this->doctorUser)
            ->postJson("/api/appointments/{$this->appointment->id}/reschedule", [
            	'new_slot_id' => $this->newSlot->id,
            	'reason' => 'Reschedule Reason',
            ])
            ->assertOk();
    }

    public function test_another_doctor_cannot_authorize_reschedule_request(): void
    {
        
        $otherDoctorUser = User::factory()->doctor()->create([
            'is_active' => true,
        ]);

        $this->actingAs($otherDoctorUser)
            ->postJson("/api/appointments/{$this->appointment->id}/reschedule", [
            	'new_slot_id' => $this->newSlot->id,
            ])
            ->assertForbidden();
    }

	public function test_patient_can_reschedule_own_appointment_request(): void
	{
	    $patientUser = User::factory()->patient()->create([
	        'is_active' => true,
	    ]);

	    $patient = $patientUser->patient()->create();

	    $this->appointment->patient_id = $patient->id;
	    $this->appointment->save();

	    $this->actingAs($patientUser)
	    	->postJson("/api/appointments/{$this->appointment->id}/reschedule", [
            	'new_slot_id' => $this->newSlot->id,
        	])
	    	->assertOk();
	}

	public function test_patient_cannot_reschedule_another_patient_appointment(): void
	{
	    $patientUser = User::factory()->patient()->create([
	        'is_active' => true,
	    ]);

	    $this->actingAs($patientUser)
	    	->postJson("/api/appointments/{$this->appointment->id}/reschedule", [
            	'new_slot_id' => $this->newSlot->id,
        	])
        	->assertForbidden();
	}

	public function test_receptionist_can_authorize_reschedule_request(): void
    {       
        $receptionist = User::factory()->receptionist()->create([
            'is_active' => true,
        ]);

        $receptionist->clinicStaff()->forceCreate([
            'clinic_id' => $this->clinic->id,
            'is_active' => true,
        ]);

        $this->actingAs($receptionist)
            ->postJson("/api/appointments/{$this->appointment->id}/reschedule", [
            	'new_slot_id' => $this->newSlot->id,
        	])
            ->assertOk();
    }

    public function test_admin_can_authorize_reschedule_request(): void
    {
        $admin = User::factory()->admin()->create([
            'is_active' => true,
        ]);
       
        $this->actingAs($admin)
            ->postJson("/api/appointments/{$this->appointment->id}/reschedule", [
            	'new_slot_id' => $this->newSlot->id,
        	])
            ->assertOk();
    }

	public function test_guest_cannot_reschedule_appointment(): void
	{
        $this->postJson("/api/appointments/{$this->appointment->id}/reschedule", [
            	'new_slot_id' => $this->newSlot->id,
        	])
            ->assertUnauthorized();
	}

	public function test_new_slot_is_require(): void
	{
	    $this->actingAs($this->doctorUser)
		    ->postJson("/api/appointments/{$this->appointment->id}/reschedule")
		    ->assertUnprocessable()
		    ->assertJsonValidationErrors('new_slot_id');
	}

	public function test_new_slot_must_be_integer(): void
	{
	    $this->actingAs($this->doctorUser)
		    ->postJson("/api/appointments/{$this->appointment->id}/reschedule", [
		        'new_slot_id' => 'invalid',
		    ])
		    ->assertUnprocessable()
		    ->assertJsonValidationErrors('new_slot_id');
	}

	public function test_new_slot_must_be_exist(): void
	{
	    $this->actingAs($this->doctorUser)
		    ->postJson("/api/appointments/{$this->appointment->id}/reschedule", [
		        'new_slot_id' => 99999,
		    ])
		    ->assertUnprocessable()
		    ->assertJsonValidationErrors('new_slot_id');
	}

	public function test_reason_must_be_a_string(): void
	{
	    $this->actingAs($this->doctorUser)
		    ->postJson("/api/appointments/{$this->appointment->id}/reschedule", [
		        'new_slot_id' => $this->newSlot->id,
		        'reason' => ['invalid']
		    ])
		    ->assertUnprocessable()
		    ->assertJsonValidationErrors('reason');
	}
}
