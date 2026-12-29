<?php

namespace Tests\Feature\Services\Appointments;

use App\Enums\AppointmentStatus;
use App\Models\Appointment;
use App\Models\Doctor;
use App\Models\User;
use App\Services\AppointmentCheckInService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class AppointmentCheckInServiceTest extends TestCase
{
    use RefreshDatabase;

    private Appointment $appointment;

    private AppointmentCheckInService $checkInService;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow(Carbon::parse('2026-12-17 10:00:00', 'Africa/Algiers'));

        $this->checkInService = app(AppointmentCheckInService::class);

        $this->appointment = Appointment::factory()->create([
            'status' => AppointmentStatus::CONFIRMED,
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
            'timezone' => 'Africa/Algiers',
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }


    public function test_admin_can_check_in_any_appointment(): void
    {
        $admin = User::factory()->admin()->create([
            'is_active' => true,
        ]);

        $result = $this->checkInService->checkIn(
            $this->appointment,
            $admin
        );

        $this->assertSame(AppointmentStatus::CHECKED_IN, $result->status);
        $this->assertNotNull($result->checked_in_at);
        $this->assertEquals($admin->id, $result->checked_in_by_id);
    }

    public function test_doctor_can_check_in_confirmed_appointment(): void
    {
        $doctorUser = $this->appointment->appointmentSlot->doctor->user;

        $result = $this->checkInService->checkIn(
            $this->appointment,
            $doctorUser
        );

        $this->assertSame(AppointmentStatus::CHECKED_IN, $result->status);
        $this->assertNotNull($result->checked_in_at);
        $this->assertEquals($doctorUser->id, $result->checked_in_by_id);
    }
 
    public function test_doctor_cannot_check_in_another_doctors_appointment(): void
    {
        $doctorUser = User::factory()->doctor()->create([
            'is_active' => true,
        ]);

        $doctor = Doctor::factory()->create([
            'user_id' => $doctorUser->id,
        ]);

        $this->expectException(ValidationException::class);

        $this->checkInService->checkIn(
            $this->appointment,
            $doctorUser
        );
    }

    public function test_receptionist_can_check_in_confirmed_appointment(): void
    {
        $receptionist = User::factory()->receptionist()->create(['is_active' => true]);

        $clinic = $this->appointment->appointmentSlot->clinic;

        $clinic->staffUsers()->syncWithoutDetaching([
            $receptionist->id => [
                'is_active' => true,
            ],
        ]);

        $result = $this->checkInService->checkIn(
            $this->appointment,
            $receptionist
        );

        $this->assertSame(AppointmentStatus::CHECKED_IN, $result->status);
        $this->assertNotNull($result->checked_in_at);
        $this->assertEquals($receptionist->id, $result->checked_in_by_id);
    }

    public function test_patient_cannot_check_in_appointment(): void
    {
        $patientUser = $this->appointment->patient->user;

        $this->expectException(ValidationException::class);

        $this->checkInService->checkIn(
            $this->appointment,
            $patientUser
        );
    }

    public function test_doctor_with_inactive_clinic_association_cannot_check_in(): void
    {
        $slot = $this->appointment->appointmentSlot;
        $doctorUser = $slot->doctor->user;

        $doctorUser->doctor->clinics()->updateExistingPivot(
            $slot->clinic_id,
            ['is_active' => false]
        );

        $this->expectException(ValidationException::class);

        $this->checkInService->checkIn(
            $this->appointment,
            $doctorUser
        );
    }

    public function test_doctor_cannot_check_in_appointment_at_unassociated_clinic(): void
    {
        $doctorUser = $this->appointment->appointmentSlot->doctor->user;

        $doctorUser->doctor->clinics()->detach(
            $this->appointment->appointmentSlot->clinic_id
        );

        $this->expectException(ValidationException::class);

        $this->checkInService->checkIn(
            $this->appointment,
            $doctorUser
        );
    }

    public function test_receptionist_with_inactive_clinic_association_cannot_check_in(): void
    {
        $receptionist = User::factory()->receptionist()->create(['is_active' => true]);

        $clinic = $this->appointment->appointmentSlot->clinic;

        $clinic->staffUsers()->syncWithoutDetaching([
            $receptionist->id => [
                'is_active' => false,
            ],
        ]);

        $this->expectException(ValidationException::class);

        $this->checkInService->checkIn(
            $this->appointment,
            $receptionist
        );
    }

    public function test_receptionist_cannot_check_in_appointment_at_unassociated_clinic(): void
    {
        $receptionist = User::factory()->receptionist()->create(['is_active' => true]);

        $this->expectException(ValidationException::class);

        $this->checkInService->checkIn(
            $this->appointment,
            $receptionist
        );
    }

    public function test_inactive_doctor_cannot_check_in_appointment(): void
    {
        $doctorUser = $this->appointment->appointmentSlot->doctor->user;

        $doctorUser->is_active = false;
        $doctorUser->save();

        $this->expectException(ValidationException::class);

        $this->checkInService->checkIn(
            $this->appointment,
            $doctorUser
        );
    }

    public function test_inactive_receptionist_cannot_check_in_appointment(): void
    {
        $receptionist = User::factory()->receptionist()->create(['is_active' => false]);

        $clinic = $this->appointment->appointmentSlot->clinic;

        $clinic->staffUsers()->syncWithoutDetaching([
            $receptionist->id => [
                'is_active' => true,
            ],
        ]);

        $this->expectException(ValidationException::class);

        $this->checkInService->checkIn(
            $this->appointment,
            $receptionist
        );
    }

    public function test_appointment_cannot_be_checked_in_twice(): void
    {
        $doctorUser = $this->appointment->appointmentSlot->doctor->user;

        $this->checkInService->checkIn(
            $this->appointment,
            $doctorUser
        );

        $this->expectException(ValidationException::class);

        $this->checkInService->checkIn(
            $this->appointment,
            $doctorUser
        );
    }

    public function test_it_rejects_check_in_at_or_after_appointment_end_time(): void
    {
        $slot = $this->appointment->appointmentSlot;

        $slot->update([
            'slot_date' => '2026-12-17',
            'start_time' => '09:30:00',
            'end_time' => '10:00:00',
        ]);

        $doctorUser = $slot->doctor->user;

        $this->expectException(ValidationException::class);

        $this->checkInService->checkIn(
            $this->appointment,
            $doctorUser
        );
    }

    public function test_doctor_can_check_in_patient_after_appointment_start_time(): void
    {        
        $slot = $this->appointment->appointmentSlot;

        $slot->update([
            'slot_date' => '2026-12-17',
            'start_time' => '09:30:00',
            'end_time' => '10:30:00',
        ]);

        $doctorUser = $slot->doctor->user;

        $result = $this->checkInService->checkIn(
            $this->appointment,
            $doctorUser
        );

        $this->assertSame(AppointmentStatus::CHECKED_IN, $result->status);
        $this->assertNotNull($result->checked_in_at);
    }

    public function test_doctor_can_check_in_patient_before_appointment_start_time(): void
    {
        $slot = $this->appointment->appointmentSlot;

        $slot->update([
            'slot_date' => '2026-12-17',
            'start_time' => '10:30:00',
            'end_time' => '11:00:00',
        ]);

        $doctorUser = $slot->doctor->user;

        $result = $this->checkInService->checkIn(
            $this->appointment,
            $doctorUser
        );

        $this->assertSame(AppointmentStatus::CHECKED_IN, $result->status);
        $this->assertNotNull($result->checked_in_at);
    }

    public function test_it_rejects_check_in_when_clinic_is_inactive(): void
    {
        $slot = $this->appointment->appointmentSlot;

        $slot->clinic->is_active = false;
        $slot->clinic->save();

        $doctorUser = $slot->doctor->user;

        $this->expectException(ValidationException::class);

        $this->checkInService->checkIn(
            $this->appointment,
            $doctorUser
        );
    }

    public function test_it_rejects_check_in_for_pending_appointment(): void
    {
        $this->appointment->update([
            'status' => AppointmentStatus::PENDING,
        ]);

        $doctorUser = $this->appointment->appointmentSlot->doctor->user;

        $this->expectException(ValidationException::class);

        $this->checkInService->checkIn(
            $this->appointment,
            $doctorUser
        );
    }

    public function test_it_rejects_check_in_for_awaiting_payment_appointment(): void
    {
        $this->appointment->update([
            'status' => AppointmentStatus::AWAITING_PAYMENT,
        ]);

        $doctorUser = $this->appointment->appointmentSlot->doctor->user;

        $this->expectException(ValidationException::class);

        $this->checkInService->checkIn(
            $this->appointment,
            $doctorUser
        );
    }

    public function test_it_rejects_check_in_for_cancelled_appointment(): void
    {
        $this->appointment->update([
            'status' => AppointmentStatus::CANCELLED,
        ]);

        $doctor = $this->appointment->appointmentSlot->doctor->user;

        $this->expectException(ValidationException::class);

        $this->checkInService->checkIn(
            $this->appointment,
            $doctor
        );
    }

    public function test_it_rejects_check_in_for_rejected_appointment(): void
    {
        $this->appointment->update([
            'status' => AppointmentStatus::REJECTED,
        ]);

        $doctor = $this->appointment->appointmentSlot->doctor->user;

        $this->expectException(ValidationException::class);

        $this->checkInService->checkIn(
            $this->appointment,
            $doctor
        );
    }

    public function test_it_rejects_check_in_for_completed_appointment(): void
    {
        $this->appointment->update([
            'status' => AppointmentStatus::COMPLETED,
        ]);

        $doctor = $this->appointment->appointmentSlot->doctor->user;

        $this->expectException(ValidationException::class);

        $this->checkInService->checkIn(
            $this->appointment,
            $doctor
        );
    }

    public function test_it_rejects_check_in_for_no_show_appointment(): void
    {
        $this->appointment->update([
            'status' => AppointmentStatus::NO_SHOW,
        ]);

        $doctor = $this->appointment->appointmentSlot->doctor->user;

        $this->expectException(ValidationException::class);

        $this->checkInService->checkIn(
            $this->appointment,
            $doctor
        );
    }

    public function test_check_in_returns_updated_appointment(): void
    {
        $doctor = $this->appointment->appointmentSlot->doctor->user;

        $result = $this->checkInService->checkIn(
            $this->appointment,
            $doctor
        );

        $this->assertInstanceOf(Appointment::class, $result);
        $this->assertSame(AppointmentStatus::CHECKED_IN, $result->status);
        $this->assertNotNull($result->checked_in_at);
    }

    public function test_check_in_records_time_in_clinic_timezone(): void
    {
        $doctor = $this->appointment->appointmentSlot->doctor->user;

        $result = $this->checkInService->checkIn(
            $this->appointment,
            $doctor
        );

        $this->assertSame(
            '2026-12-17 09:00:00',
            $result->checked_in_at->format('Y-m-d H:i:s')
        );
    }
}
