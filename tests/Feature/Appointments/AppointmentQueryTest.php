<?php

namespace Tests\Feature\Appointments;

use App\Models\Appointment;
use App\Models\AppointmentSlot;
use App\Models\Clinic;
use App\Models\ClinicStaff;
use App\Models\Doctor;
use App\Models\Patient;
use App\Models\User;
use App\Queries\Appointment\AppointmentQuery;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AppointmentQueryTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_can_see_all_appointments(): void
    {
        $admin = User::factory()->admin()->create([
            'is_active' => true,
        ]);

        Appointment::factory()->count(3)->create();

        $appointments = app(AppointmentQuery::class)
            ->forUser($admin)
            ->get();

        $this->assertCount(3, $appointments);
    }

    public function test_patient_can_see_own_appointments_only(): void
    {
        $patientUser = User::factory()->patient()->create();
        $patient = Patient::factory()->create([
            'user_id' => $patientUser->id,
        ]);

        $anotherPatientUser = User::factory()->patient()->create();
        $anotherPatient = Patient::factory()->create([
            'user_id' => $anotherPatientUser->id,
        ]);

        Appointment::factory()->count(2)->create([
            'patient_id' => $patient->id,
        ]);

        Appointment::factory()->create([
            'patient_id' => $anotherPatient->id,
        ]);

        $appointments = app(AppointmentQuery::class)
            ->forUser($patientUser)
            ->get();

        $this->assertCount(2, $appointments);
        $this->assertTrue(
            $appointments->every(
                fn (Appointment $appointment) => $appointment->patient_id === $patient->id
            )
        );
    }

    public function test_doctor_can_see_own_appointments_only(): void
    {
        $doctorUser = User::factory()->doctor()->create();

        $doctor = Doctor::factory()->create([
            'user_id' => $doctorUser->id,
        ]);

        $anotherDoctor = Doctor::factory()->create();

        Appointment::factory()->count(2)->create([
            'appointment_slot_id' => AppointmentSlot::factory()->create([
                'doctor_id' => $doctor->id,
            ])->id,
        ]);

        Appointment::factory()->create([
            'appointment_slot_id' => AppointmentSlot::factory()->create([
                'doctor_id' => $anotherDoctor->id,
            ])->id,
        ]);

        $appointments = app(AppointmentQuery::class)
            ->forUser($doctorUser)
            ->get();

        $this->assertCount(2, $appointments);

        $this->assertTrue(
            $appointments->every(
                fn (Appointment $appointment) => $appointment->appointmentSlot->doctor_id === $doctor->id
            )
        );
    }

    public function test_receptionist_can_see_appointments_in_active_clinics_only(): void
    {
        $receptionist = User::factory()->receptionist()->create();

        $clinic = Clinic::factory()->create();
        $anotherClinic = Clinic::factory()->create();

        $staff = new ClinicStaff();
        $staff->clinic_id = $clinic->id;
        $staff->user_id = $receptionist->id;
        $staff->is_active = true;
        $staff->save();

        $activeClinicAppointment = Appointment::factory()->create([
            'appointment_slot_id' => AppointmentSlot::factory()->create([
                'clinic_id' => $clinic->id,
            ])->id,
        ]);

        Appointment::factory()->create([
            'appointment_slot_id' => AppointmentSlot::factory()->create([
                'clinic_id' => $anotherClinic->id,
            ])->id,
        ]);

        $appointments = app(AppointmentQuery::class)
            ->forUser($receptionist)
            ->get();

        $this->assertCount(1, $appointments);
        $this->assertSame($activeClinicAppointment->id, $appointments->first()->id);
    }

    public function test_receptionist_cannot_see_appointments_in_inactive_clinic_assignment(): void
    {
        $receptionist = User::factory()->receptionist()->create();

        $clinic = Clinic::factory()->create();

        $staff = new ClinicStaff();
        $staff->clinic_id = $clinic->id;
        $staff->user_id = $receptionist->id;
        $staff->is_active = false;
        $staff->save();

        Appointment::factory()->create([
            'appointment_slot_id' => AppointmentSlot::factory()->create([
                'clinic_id' => $clinic->id,
            ])->id,
        ]);

        $appointments = app(AppointmentQuery::class)
            ->forUser($receptionist)
            ->get();

        $this->assertCount(0, $appointments);
    }

    public function test_receptionist_can_see_appointments_in_inactive_clinic(): void
    {
        $receptionist = User::factory()->receptionist()->create();

        $clinic = Clinic::factory()->inactive()->create();

        $staff = new ClinicStaff();
        $staff->clinic_id = $clinic->id;
        $staff->user_id = $receptionist->id;
        $staff->is_active = true;
        $staff->save();

        $appointment = Appointment::factory()->create([
            'appointment_slot_id' => AppointmentSlot::factory()->create([
                'clinic_id' => $clinic->id,
            ])->id,
        ]);

        $appointments = app(AppointmentQuery::class)
            ->forUser($receptionist)
            ->get();

        $this->assertCount(1, $appointments);
        $this->assertSame($appointment->id, $appointments->first()->id);
    }
}
