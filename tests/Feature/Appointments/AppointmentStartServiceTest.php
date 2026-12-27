<?php

namespace Tests\Feature\Appointments;

use App\Enums\AppointmentStatus;
use App\Models\Appointment;
use App\Models\User;
use App\Services\AppointmentStartService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class AppointmentStartServiceTest extends TestCase
{
    use RefreshDatabase;

    private Appointment $appointment;
    private AppointmentStartService $startService;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-12-17 10:00:00', 'UTC');

        $this->startService = app(AppointmentStartService::class);

        $this->appointment = Appointment::factory()->create([
            'status' => AppointmentStatus::CHECKED_IN,
        ]);

        $slot = $this->appointment->appointmentSlot;

        $slot->update([
            'slot_date' => '2026-12-18',
            'start_time' => '13:00:00',
            'end_time' => '13:30:00',
        ]);

        $clinic = $slot->clinic;
        $doctor = $slot->doctor;

        $doctor->clinics()->syncWithoutDetaching([
            $clinic->id => [
                'consultation_fee' => 1000,
                'is_active' => true,
            ],
        ]);

        $clinic->update([
            'is_active' => true,
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }


    public function test_doctor_can_start_checked_in_appointment(): void
    {
        $doctor = $this->appointment->appointmentSlot->doctor->user;

        $result = $this->startService->start(
            $this->appointment,
            $doctor
        );

        $this->assertSame(AppointmentStatus::IN_PROGRESS, $result->status);

        $this->assertDatabaseHas('appointments', [
            'id' => $this->appointment->id,
            'status' => AppointmentStatus::IN_PROGRESS->value,
        ]);
    }

    public function test_receptionist_cannot_start_appointment(): void
    {
        $receptionist = User::factory()->receptionist()->create(['is_active' => true]);

        $this->expectException(ValidationException::class);

        $this->startService->start(
            $this->appointment,
            $receptionist
        );
    }   

    public function test_patient_cannot_start_appointment(): void
    {
        $patient = User::factory()->patient()->create(['is_active' => true]);

        $this->expectException(ValidationException::class);

        $this->startService->start(
            $this->appointment,
            $patient
        );
    }

    public function test_another_doctor_cannot_start_appointment(): void
    {
        $anotherDoctor = User::factory()->doctor()->create(['is_active' => true]);

        $this->expectException(ValidationException::class);

        $this->startService->start(
            $this->appointment,
            $anotherDoctor
        );
    }

    public function test_inactive_doctor_cannot_start_appointment(): void
    {
        $doctor = $this->appointment->appointmentSlot->doctor->user;

        $doctor->is_active = false;
        $doctor->save();

        $this->expectException(ValidationException::class);

        $this->startService->start(
            $this->appointment,
            $doctor
        );
    }

    public function test_doctor_cannot_start_appointment_when_clinic_is_inactive(): void
    {
        $doctor = $this->appointment->appointmentSlot->doctor->user;
        $clinic = $this->appointment->appointmentSlot->clinic;

        $clinic->is_active = false;
        $clinic->save();

        $this->expectException(ValidationException::class);

        $this->startService->start(
            $this->appointment,
            $doctor
        );
    }

    public function test_doctor_with_inactive_clinic_association_cannot_start_appointment(): void
    {
        $doctor = $this->appointment->appointmentSlot->doctor;
        $user = $doctor->user;
        $clinic = $this->appointment->appointmentSlot->clinic;

        $doctor->clinics()->updateExistingPivot($clinic->id, [
            'is_active' => false,
        ]);

        $this->expectException(ValidationException::class);

        $this->startService->start(
            $this->appointment,
            $user
        );
    }

    public function test_doctor_cannot_start_appointment_before_check_in(): void
    {
        $doctor = $this->appointment->appointmentSlot->doctor->user;

        $this->appointment->update([
            'status' => AppointmentStatus::CONFIRMED,
        ]);

        $this->expectException(ValidationException::class);

        $this->startService->start(
            $this->appointment,
            $doctor
        );
    }

    public function test_appointment_cannot_be_started_twice(): void
    {
        $doctor = $this->appointment->appointmentSlot->doctor->user;

        $this->startService->start(
            $this->appointment,
            $doctor
        );

        $this->expectException(ValidationException::class);

        $this->startService->start(
            $this->appointment,
            $doctor
        );
    }

    public function test_cancelled_appointment_cannot_be_started(): void
    {
        $doctor = $this->appointment->appointmentSlot->doctor->user;

        $this->appointment->update([
            'status' => AppointmentStatus::CANCELLED,
        ]);

        $this->expectException(ValidationException::class);

        $this->startService->start(
            $this->appointment,
            $doctor
        );
    }

    public function test_rejected_appointment_cannot_be_started(): void
    {
        $doctor = $this->appointment->appointmentSlot->doctor->user;

        $this->appointment->update([
            'status' => AppointmentStatus::REJECTED,
        ]);

        $this->expectException(ValidationException::class);

        $this->startService->start(
            $this->appointment,
            $doctor
        );
    }

    public function test_completed_appointment_cannot_be_started(): void
    {
        $doctor = $this->appointment->appointmentSlot->doctor->user;

        $this->appointment->update([
            'status' => AppointmentStatus::COMPLETED,
        ]);

        $this->expectException(ValidationException::class);

        $this->startService->start(
            $this->appointment,
            $doctor
        );
    }

    public function test_no_show_appointment_cannot_be_started(): void
    {
        $doctor = $this->appointment->appointmentSlot->doctor->user;

        $this->appointment->update([
            'status' => AppointmentStatus::NO_SHOW,
        ]);

        $this->expectException(ValidationException::class);

        $this->startService->start(
            $this->appointment,
            $doctor
        );
    }

    public function test_expired_appointment_cannot_be_started(): void
    {
        $doctor = $this->appointment->appointmentSlot->doctor->user;

        $this->appointment->update([
            'status' => AppointmentStatus::EXPIRED,
        ]);

        $this->expectException(ValidationException::class);

        $this->startService->start(
            $this->appointment,
            $doctor
        );
    }

    public function test_start_returns_updated_appointment(): void
    {
        $doctor = $this->appointment->appointmentSlot->doctor->user;

        $result = $this->startService->start(
            $this->appointment,
            $doctor
        );

        $this->assertInstanceOf(Appointment::class, $result);
        $this->assertSame(AppointmentStatus::IN_PROGRESS, $result->status);
        $this->assertNotNull($result->started_at);
    }

    public function test_start_records_started_at(): void
    {
        $doctor = $this->appointment->appointmentSlot->doctor->user;

        $result = $this->startService->start(
            $this->appointment,
            $doctor
        );

        $this->assertNotNull($result->started_at);

        $this->assertSame(
            '2026-12-17 10:00:00',
            $result->started_at->format('Y-m-d H:i:s')
        );
        

    }
}
