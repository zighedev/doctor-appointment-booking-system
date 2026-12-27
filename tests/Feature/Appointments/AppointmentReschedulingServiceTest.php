<?php

namespace Tests\Feature\Appointments;

use App\Enums\AppointmentSlotStatus;
use App\Enums\AppointmentStatus;
use App\Enums\PaymentMethod;
use App\Enums\PaymentStatus;
use App\Enums\UserRole;
use App\Models\Appointment;
use App\Models\AppointmentRescheduling;
use App\Models\AppointmentSlot;
use App\Models\Clinic;
use App\Models\Doctor;
use App\Models\DoctorSchedule;
use App\Models\Patient;
use App\Models\Payment;
use App\Models\User;
use App\Services\AppointmentReschedulingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class AppointmentReschedulingServiceTest extends TestCase
{
    use RefreshDatabase;

    private AppointmentReschedulingService $service;
    private Appointment $appointment;
    private AppointmentSlot $newSlot;
    private User $changedBy;
    private Patient $patient;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-12-12 10:00:00');

        $this->service = app(AppointmentReschedulingService::class);

        $this->changedBy = User::factory()->patient()->create([
            'is_active' => true,
        ]);

        $this->patient = Patient::factory()->create([
            'user_id' => $this->changedBy->id,
        ]);

        $this->appointment = Appointment::factory()->create([
            'patient_id' => $this->patient->id,
            'status' => AppointmentStatus::PENDING,
            'payment_method' => PaymentMethod::CASH,
            'consultation_fee' => 1000,
            'expires_at' => now()->addMinutes(30),
        ]);

        $this->appointment->appointmentSlot->update([
            'status' => AppointmentSlotStatus::BOOKED,
        ]);

        $clinic = $this->appointment->appointmentSlot->clinic;

        $clinic->is_active = true;
        $clinic->reschedule_cutoff_hours = 2;
        $clinic->timezone = 'Africa/Algiers';
        $clinic->save();

        $oldSlot = $this->appointment->appointmentSlot;

        $this->newSlot = AppointmentSlot::factory()->create([
            'doctor_id' => $oldSlot->doctor_id,
            'clinic_id' => $oldSlot->clinic_id,
            'slot_date' => '2026-12-15',
            'start_time' => '14:00:00',
            'end_time' => '14:30:00',
        ]);

        $doctor = $oldSlot->doctor;

        $doctor->is_verified = true;
        $doctor->is_accepting_appointments = true;
        $doctor->save();

        $doctor->user->is_active = true;
        $doctor->user->save();

        $doctor->clinics()->syncWithoutDetaching([
            $oldSlot->clinic_id => [
                'consultation_fee' => 1000,
                'is_active' => true,
            ],
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }


    public function test_patient_can_reschedule_appointment_before_cutoff(): void
    {
        $appointment = $this->service->reschedule(
            $this->appointment,
            $this->newSlot,
            $this->changedBy
        );

        $this->assertSame($this->appointment->patient_id, $appointment->patient_id);
        $this->assertSame($this->appointment->consultation_fee, $appointment->consultation_fee);
        $this->assertSame($this->appointment->payment_method, $appointment->payment_method);
        $this->assertSame(
            $this->appointment->expires_at?->toDateTimeString(),
            $appointment->expires_at?->toDateTimeString()
        );
        $this->assertSame(
            $this->appointment->confirmed_at?->toDateTimeString(),
            $appointment->confirmed_at?->toDateTimeString()
        );

        $this->assertSame($this->newSlot->id, $appointment->appointment_slot_id);
        $this->assertSame(AppointmentStatus::PENDING, $appointment->status);

        $this->assertDatabaseHas('appointment_slots', [
            'id' => $this->newSlot->id,
            'status' => AppointmentSlotStatus::BOOKED->value,
        ]);

        $this->assertDatabaseHas('appointment_reschedulings', [
            'appointment_id' => $appointment->id,
            'old_slot_id' => $this->appointment->appointment_slot_id,
            'new_slot_id' => $this->newSlot->id,
            'changed_by_id' => $this->changedBy->id,
        ]);
    }

    public function test_patient_cannot_reschedule_appointment_after_cutoff(): void
    {
        $oldSlot = $this->appointment->appointmentSlot;

        $oldSlot->update([
            'slot_date' => '2026-12-12',
            'start_time' => '11:00:00',
            'end_time' => '11:30:00',
        ]);

        try {
            $this->service->reschedule(
                $this->appointment,
                $this->newSlot,
                $this->changedBy
            );

            $this->fail('Expected ValidationException was not thrown.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('appointment', $e->errors());
        }

        $this->assertDatabaseHas('appointments', [
            'id' => $this->appointment->id,
            'appointment_slot_id' => $this->appointment->appointment_slot_id,
        ]);

        $this->assertDatabaseCount('appointment_reschedulings', 0);
    }

    public function test_patient_cannot_reschedule_appointment_exactly_at_cutoff(): void
    {
        $oldSlot = $this->appointment->appointmentSlot;

        $oldSlot->update([
            'slot_date' => '2026-12-12',
            'start_time' => '12:00:00',
            'end_time' => '12:30:00',
        ]);

        $this->expectException(ValidationException::class);

        $this->service->reschedule(
            $this->appointment,
            $this->newSlot,
            $this->changedBy
        );
    }

    public function test_cannot_reschedule_to_a_slot_starting_exactly_now(): void
    {
        $this->newSlot->update([
            'slot_date' => '2026-12-12',
            'start_time' => '10:00:00',
            'end_time' => '10:30:00',
        ]);

        $this->expectException(ValidationException::class);

        $this->service->reschedule(
            $this->appointment,
            $this->newSlot,
            $this->changedBy
        );
    }

    public function test_doctor_can_reschedule_appointment_after_cutoff(): void
    {
        $oldSlot = $this->appointment->appointmentSlot;

        $oldSlot->update([
            'slot_date' => '2026-12-12',
            'start_time' => '11:00:00',
            'end_time' => '11:30:00',
        ]);

        $doctorUser = $oldSlot->doctor->user;

        $doctorUser->role = UserRole::DOCTOR;
        $doctorUser->save();

        $appointment = $this->service->reschedule(
            $this->appointment,
            $this->newSlot,
            $doctorUser
        );

        $this->assertSame($this->newSlot->id, $appointment->appointment_slot_id);
    }

    public function test_completed_appointment_cannot_be_rescheduled(): void
    {
        $oldSlot = $this->appointment->appointmentSlot;

        $this->appointment->status = AppointmentStatus::COMPLETED;
        $this->appointment->save();

        try {
            $this->service->reschedule(
                $this->appointment,
                $this->newSlot,
                $this->changedBy
            );

            $this->fail('Expected ValidationException was not thrown.');
        } catch (ValidationException $e) {
            $this->assertEquals(
                AppointmentStatus::COMPLETED,
                $this->appointment->fresh()->status
            );

            $this->assertEquals(
                $oldSlot->id,
                $this->appointment->fresh()->appointment_slot_id
            );

            $this->assertEquals(AppointmentSlotStatus::BOOKED, $oldSlot->fresh()->status);
            $this->assertEquals(AppointmentSlotStatus::AVAILABLE, $this->newSlot->fresh()->status);
            $this->assertDatabaseCount('appointment_reschedulings', 0);
        }
    }

    public function test_cancelled_appointment_cannot_be_rescheduled(): void
    {
        $oldSlot = $this->appointment->appointmentSlot;

        $this->appointment->status = AppointmentStatus::CANCELLED;
        $this->appointment->save();

        try {
            $this->service->reschedule(
                $this->appointment,
                $this->newSlot,
                $this->changedBy
            );

            $this->fail('Expected ValidationException was not thrown.');
        } catch (ValidationException $e) {
            $this->assertEquals(
                AppointmentStatus::CANCELLED,
                $this->appointment->fresh()->status
            );

            $this->assertEquals($oldSlot->id, $this->appointment->fresh()->appointment_slot_id);
            $this->assertEquals(AppointmentSlotStatus::BOOKED, $oldSlot->fresh()->status);
            $this->assertEquals(AppointmentSlotStatus::AVAILABLE, $this->newSlot->fresh()->status);
            $this->assertDatabaseCount('appointment_reschedulings', 0);
        }
    }

    public function test_rejected_appointment_cannot_be_rescheduled(): void
    {
        $oldSlot = $this->appointment->appointmentSlot;

        $this->appointment->status = AppointmentStatus::REJECTED;
        $this->appointment->save();

        try {
            $this->service->reschedule(
                $this->appointment,
                $this->newSlot,
                $this->changedBy
            );

            $this->fail('Expected ValidationException was not thrown.');
        } catch (ValidationException $e) {
            $this->assertEquals(AppointmentStatus::REJECTED, $this->appointment->fresh()->status);
            $this->assertEquals($oldSlot->id, $this->appointment->fresh()->appointment_slot_id);
            $this->assertEquals(AppointmentSlotStatus::BOOKED, $oldSlot->fresh()->status);
            $this->assertEquals(AppointmentSlotStatus::AVAILABLE, $this->newSlot->fresh()->status);
            $this->assertDatabaseCount('appointment_reschedulings', 0);
        }
    }

    public function test_expired_appointment_cannot_be_rescheduled(): void
    {
        $oldSlot = $this->appointment->appointmentSlot;

        $this->appointment->status = AppointmentStatus::EXPIRED;
        $this->appointment->save();

        try {
            $this->service->reschedule(
                $this->appointment,
                $this->newSlot,
                $this->changedBy
            );

            $this->fail('Expected ValidationException was not thrown.');
        } catch (ValidationException $e) {
            $this->assertEquals(AppointmentStatus::EXPIRED, $this->appointment->fresh()->status);
            $this->assertEquals($oldSlot->id, $this->appointment->fresh()->appointment_slot_id);
            $this->assertEquals(AppointmentSlotStatus::BOOKED, $oldSlot->fresh()->status);
            $this->assertEquals(AppointmentSlotStatus::AVAILABLE, $this->newSlot->fresh()->status);
            $this->assertDatabaseCount('appointment_reschedulings', 0);
        }
    }

    public function test_no_show_appointment_cannot_be_rescheduled(): void
    {
        $oldSlot = $this->appointment->appointmentSlot;

        $this->appointment->status = AppointmentStatus::NO_SHOW;
        $this->appointment->save();

        try {
            $this->service->reschedule(
                $this->appointment,
                $this->newSlot,
                $this->changedBy
            );

            $this->fail('Expected ValidationException was not thrown.');
        } catch (ValidationException $e) {
            $this->assertEquals(AppointmentStatus::NO_SHOW, $this->appointment->fresh()->status);
            $this->assertEquals($oldSlot->id, $this->appointment->fresh()->appointment_slot_id);
            $this->assertEquals(AppointmentSlotStatus::BOOKED, $oldSlot->fresh()->status);
            $this->assertEquals(AppointmentSlotStatus::AVAILABLE, $this->newSlot->fresh()->status);
            $this->assertDatabaseCount('appointment_reschedulings', 0);
        }
    }

    public function test_checked_in_appointment_cannot_be_rescheduled(): void
    {
        $oldSlot = $this->appointment->appointmentSlot;

        $this->appointment->status = AppointmentStatus::CHECKED_IN;
        $this->appointment->save();

        try {
            $this->service->reschedule(
                $this->appointment,
                $this->newSlot,
                $this->changedBy
            );

            $this->fail('Expected ValidationException was not thrown.');
        } catch (ValidationException $e) {
            $this->assertEquals(AppointmentStatus::CHECKED_IN, $this->appointment->fresh()->status);
            $this->assertEquals($oldSlot->id, $this->appointment->fresh()->appointment_slot_id);
            $this->assertEquals(AppointmentSlotStatus::BOOKED, $oldSlot->fresh()->status);
            $this->assertEquals(AppointmentSlotStatus::AVAILABLE, $this->newSlot->fresh()->status);
            $this->assertDatabaseCount('appointment_reschedulings', 0);
        }
    }

    public function test_in_progress_appointment_cannot_be_rescheduled(): void
    {
        $oldSlot = $this->appointment->appointmentSlot;

        $this->appointment->status = AppointmentStatus::IN_PROGRESS;
        $this->appointment->save();

        try {
            $this->service->reschedule(
                $this->appointment,
                $this->newSlot,
                $this->changedBy
            );

            $this->fail('Expected ValidationException was not thrown.');
        } catch (ValidationException $e) {
            $this->assertEquals(AppointmentStatus::IN_PROGRESS, $this->appointment->fresh()->status);
            $this->assertEquals($oldSlot->id, $this->appointment->fresh()->appointment_slot_id);
            $this->assertEquals(AppointmentSlotStatus::BOOKED, $oldSlot->fresh()->status);
            $this->assertEquals(AppointmentSlotStatus::AVAILABLE,$this->newSlot->fresh()->status);
            $this->assertDatabaseCount('appointment_reschedulings', 0);
        }
    }

    public function test_cannot_reschedule_to_the_same_slot(): void
    {
        $oldSlot = $this->appointment->appointmentSlot;

        $originalAppointmentSlotId = $this->appointment->appointment_slot_id;
        $originalOldSlotStatus = $oldSlot->fresh()->status;

        try {
            $this->service->reschedule(
                $this->appointment,
                $oldSlot,
                $this->changedBy
            );

            $this->fail('Expected ValidationException was not thrown.');
        } catch (ValidationException $e) {
            $this->assertEquals(
                $originalAppointmentSlotId,
                $this->appointment->fresh()->appointment_slot_id
            );

            $this->assertEquals($originalOldSlotStatus, $oldSlot->fresh()->status);
            $this->assertDatabaseCount('appointment_reschedulings', 0);
        }
    }

    public function test_cannot_reschedule_to_a_booked_slot(): void
    {
        $oldSlot = $this->appointment->appointmentSlot;

        $originalAppointmentSlotId = $this->appointment->appointment_slot_id;
        $originalOldSlotStatus = $oldSlot->fresh()->status;

        $this->newSlot->update([
            'status' => AppointmentSlotStatus::BOOKED,
        ]);

        try {
            $this->service->reschedule(
                $this->appointment,
                $this->newSlot,
                $this->changedBy
            );

            $this->fail('Expected ValidationException was not thrown.');
        } catch (ValidationException $e) {
            $this->assertEquals(
                $originalAppointmentSlotId,
                $this->appointment->fresh()->appointment_slot_id
            );

            $this->assertEquals($originalOldSlotStatus, $oldSlot->fresh()->status);
            $this->assertEquals(AppointmentSlotStatus::BOOKED, $this->newSlot->fresh()->status);
            $this->assertDatabaseCount('appointment_reschedulings', 0);
        }
    }

    public function test_cannot_reschedule_to_a_past_slot(): void
    {
        $originalAppointmentSlotId = $this->appointment->appointment_slot_id;
        $oldSlot = $this->appointment->appointmentSlot;
        $originalOldSlotStatus = $oldSlot->fresh()->status;

        $this->newSlot->update([
            'slot_date' => '2026-12-11',
            'start_time' => '09:00:00',
            'end_time' => '09:30:00',
        ]);

        try {
            $this->service->reschedule(
                $this->appointment,
                $this->newSlot,
                $this->changedBy
            );

            $this->fail('Expected ValidationException was not thrown.');
        } catch (ValidationException $e) {
            $this->assertEquals(
                $originalAppointmentSlotId,
                $this->appointment->fresh()->appointment_slot_id
            );

            $this->assertEquals($originalOldSlotStatus, $oldSlot->fresh()->status);
            $this->assertEquals(AppointmentSlotStatus::AVAILABLE, $this->newSlot->fresh()->status);
            $this->assertDatabaseCount('appointment_reschedulings', 0);
        }
    }

    public function test_cannot_reschedule_when_doctor_user_is_inactive(): void
    {
        $oldSlot = $this->appointment->appointmentSlot;

        $originalAppointmentSlotId = $this->appointment->appointment_slot_id;
        $originalOldSlotStatus = $oldSlot->fresh()->status;

        $doctorUser = $this->newSlot->doctor->user;

        $doctorUser->is_active = false;
        $doctorUser->save();

        try {
            $this->service->reschedule(
                $this->appointment,
                $this->newSlot,
                $this->changedBy
            );

            $this->fail('Expected ValidationException was not thrown.');
        } catch (ValidationException $e) {
            $this->assertEquals(
                $originalAppointmentSlotId,
                $this->appointment->fresh()->appointment_slot_id
            );

            $this->assertEquals($originalOldSlotStatus, $oldSlot->fresh()->status);
            $this->assertEquals(AppointmentSlotStatus::AVAILABLE, $this->newSlot->fresh()->status);
            $this->assertDatabaseCount('appointment_reschedulings', 0);
        }
    }

    public function test_cannot_reschedule_when_doctor_is_not_verified(): void
    {
        $oldSlot = $this->appointment->appointmentSlot;

        $originalAppointmentSlotId = $this->appointment->appointment_slot_id;
        $originalOldSlotStatus = $oldSlot->fresh()->status;

        $doctor = $this->newSlot->doctor;

        $doctor->is_verified = false;
        $doctor->save();

        try {
            $this->service->reschedule(
                $this->appointment,
                $this->newSlot,
                $this->changedBy
            );

            $this->fail('Expected ValidationException was not thrown.');
        } catch (ValidationException $e) {
            $this->assertEquals(
                $originalAppointmentSlotId,
                $this->appointment->fresh()->appointment_slot_id
            );

            $this->assertEquals($originalOldSlotStatus, $oldSlot->fresh()->status);
            $this->assertEquals(AppointmentSlotStatus::AVAILABLE, $this->newSlot->fresh()->status);
            $this->assertDatabaseCount('appointment_reschedulings', 0);
        }
    }

    public function test_cannot_reschedule_when_doctor_is_not_accepting_appointments(): void
    {
        $oldSlot = $this->appointment->appointmentSlot;

        $originalAppointmentSlotId = $this->appointment->appointment_slot_id;
        $originalOldSlotStatus = $oldSlot->fresh()->status;

        $doctor = $this->newSlot->doctor;

        $doctor->is_accepting_appointments = false;
        $doctor->save();

        try {
            $this->service->reschedule(
                $this->appointment,
                $this->newSlot,
                $this->changedBy
            );

            $this->fail('Expected ValidationException was not thrown.');
        } catch (ValidationException $e) {
            $this->assertEquals(
                $originalAppointmentSlotId,
                $this->appointment->fresh()->appointment_slot_id
            );

            $this->assertEquals($originalOldSlotStatus, $oldSlot->fresh()->status);
            $this->assertEquals(AppointmentSlotStatus::AVAILABLE, $this->newSlot->fresh()->status);
            $this->assertDatabaseCount('appointment_reschedulings', 0);
        }
    }

    public function test_cannot_reschedule_when_clinic_is_inactive(): void
    {
        $oldSlot = $this->appointment->appointmentSlot;

        $originalAppointmentSlotId = $this->appointment->appointment_slot_id;
        $originalOldSlotStatus = $oldSlot->fresh()->status;

        $clinic = $this->newSlot->clinic;

        $clinic->is_active = false;
        $clinic->save();

        try {
            $this->service->reschedule(
                $this->appointment,
                $this->newSlot,
                $this->changedBy
            );

            $this->fail('Expected ValidationException was not thrown.');
        } catch (ValidationException $e) {
            $this->assertEquals(
                $originalAppointmentSlotId,
                $this->appointment->fresh()->appointment_slot_id
            );

            $this->assertEquals( $originalOldSlotStatus, $oldSlot->fresh()->status);
            $this->assertEquals(AppointmentSlotStatus::AVAILABLE, $this->newSlot->fresh()->status);
            $this->assertDatabaseCount('appointment_reschedulings', 0);
        }
    }

    public function test_cannot_reschedule_when_doctor_clinic_association_is_inactive(): void
    {
        $oldSlot = $this->appointment->appointmentSlot;

        $originalAppointmentSlotId = $this->appointment->appointment_slot_id;
        $originalOldSlotStatus = $oldSlot->fresh()->status;

        $doctor = $this->newSlot->doctor;
        $clinic = $this->newSlot->clinic;

        $doctor->clinics()->updateExistingPivot($clinic->id, [
            'is_active' => false,
        ]);

        try {
            $this->service->reschedule(
                $this->appointment,
                $this->newSlot,
                $this->changedBy
            );

            $this->fail('Expected ValidationException was not thrown.');
        } catch (ValidationException $e) {
            $this->assertEquals(
                $originalAppointmentSlotId,
                $this->appointment->fresh()->appointment_slot_id
            );

            $this->assertEquals($originalOldSlotStatus, $oldSlot->fresh()->status);
            $this->assertEquals(AppointmentSlotStatus::AVAILABLE, $this->newSlot->fresh()->status);
            $this->assertDatabaseCount('appointment_reschedulings', 0);
        }
    }

    public function test_cannot_reschedule_to_slot_of_another_doctor(): void
    {
        $oldSlot = $this->appointment->appointmentSlot;

        $originalAppointmentSlotId = $this->appointment->appointment_slot_id;
        $originalOldSlotStatus = $oldSlot->fresh()->status;

        $anotherDoctor = Doctor::factory()->create();

        $anotherSlot = AppointmentSlot::factory()->create([
            'doctor_id' => $anotherDoctor->id,
            'clinic_id' => $this->newSlot->clinic_id,
            'slot_date' => '2026-12-16',
            'start_time' => '14:00:00',
            'end_time' => '14:30:00',
        ]);

        try {
            $this->service->reschedule(
                $this->appointment,
                $anotherSlot,
                $this->changedBy
            );

            $this->fail('Expected ValidationException was not thrown.');
        } catch (ValidationException $e) {
            $this->assertEquals(
                $originalAppointmentSlotId,
                $this->appointment->fresh()->appointment_slot_id
            );

            $this->assertEquals($originalOldSlotStatus, $oldSlot->fresh()->status);
            $this->assertEquals(AppointmentSlotStatus::AVAILABLE, $anotherSlot->fresh()->status);
            $this->assertDatabaseCount('appointment_reschedulings', 0);
        }
    }

    public function test_cannot_reschedule_to_slot_of_another_clinic(): void
    {
        $oldSlot = $this->appointment->appointmentSlot;

        $originalAppointmentSlotId = $this->appointment->appointment_slot_id;
        $originalOldSlotStatus = $oldSlot->fresh()->status;

        $anotherClinic = Clinic::factory()->create([
            'is_active' => true,
        ]);

        $anotherSlot = AppointmentSlot::factory()->create([
            'doctor_id' => $this->newSlot->doctor_id,
            'clinic_id' => $anotherClinic->id,
            'slot_date' => '2026-12-16',
            'start_time' => '14:00:00',
            'end_time' => '14:30:00',
        ]);

        try {
            $this->service->reschedule(
                $this->appointment,
                $anotherSlot,
                $this->changedBy
            );

            $this->fail('Expected ValidationException was not thrown.');
        } catch (ValidationException $e) {
            $this->assertEquals(
                $originalAppointmentSlotId,
                $this->appointment->fresh()->appointment_slot_id
            );

            $this->assertEquals($originalOldSlotStatus, $oldSlot->fresh()->status);
            $this->assertEquals(AppointmentSlotStatus::AVAILABLE, $anotherSlot->fresh()->status);
            $this->assertDatabaseCount('appointment_reschedulings', 0);
        }
    }

    public function test_can_reschedule_multiple_times_and_preserve_history(): void
    {
        $originalSlotId = $this->appointment->appointment_slot_id;

        $thirdSlot = AppointmentSlot::factory()->create([
            'doctor_id' => $this->newSlot->doctor_id,
            'clinic_id' => $this->newSlot->clinic_id,
            'slot_date' => '2026-12-16',
            'start_time' => '14:00:00',
            'end_time' => '14:30:00',
        ]);

        // First rescheduling: original slot → new slot.
        $this->service->reschedule(
            $this->appointment,
            $this->newSlot,
            $this->changedBy
        );

        // Second rescheduling: new slot → third slot.
        $this->service->reschedule(
            $this->appointment,
            $thirdSlot,
            $this->changedBy
        );

        $this->appointment->refresh();

        $this->assertEquals($thirdSlot->id, $this->appointment->appointment_slot_id);
        $this->assertDatabaseCount('appointment_reschedulings', 2);

        // First history record.
        $this->assertDatabaseHas('appointment_reschedulings', [
            'appointment_id' => $this->appointment->id,
            'old_slot_id' => $originalSlotId,
            'new_slot_id' => $this->newSlot->id,
            'changed_by_id' => $this->changedBy->id,
        ]);

        // Second history record.
        $this->assertDatabaseHas('appointment_reschedulings', [
            'appointment_id' => $this->appointment->id,
            'old_slot_id' => $this->newSlot->id,
            'new_slot_id' => $thirdSlot->id,
            'changed_by_id' => $this->changedBy->id,
        ]);
    }

    public function test_can_reschedule_appointment_awaiting_payment(): void
    {
        $originalSlotId = $this->appointment->appointment_slot_id;
        $originalPatientId = $this->appointment->patient_id;
        $originalFee = $this->appointment->consultation_fee;
        $originalPaymentMethod = $this->appointment->payment_method;
        $originalExpiresAt = $this->appointment->expires_at?->toDateTimeString();
        $originalConfirmedAt = $this->appointment->confirmed_at?->toDateTimeString();

        $this->appointment->status = AppointmentStatus::AWAITING_PAYMENT;
        $this->appointment->save();

        $this->service->reschedule(
            $this->appointment,
            $this->newSlot,
            $this->changedBy
        );

        $this->appointment->refresh();

        $this->assertEquals(AppointmentStatus::AWAITING_PAYMENT, $this->appointment->status);
        $this->assertEquals($this->newSlot->id, $this->appointment->appointment_slot_id);
        $this->assertEquals($originalPatientId, $this->appointment->patient_id);
        $this->assertEquals($originalFee, $this->appointment->consultation_fee);
        $this->assertEquals($originalPaymentMethod, $this->appointment->payment_method);
        $this->assertEquals($originalExpiresAt, $this->appointment->expires_at?->toDateTimeString());
        $this->assertEquals($originalConfirmedAt, $this->appointment->confirmed_at?->toDateTimeString());

        $this->assertDatabaseHas('appointment_slots', [
            'id' => $this->newSlot->id,
            'status' => AppointmentSlotStatus::BOOKED->value,
        ]);

        $this->assertDatabaseHas('appointment_reschedulings', [
            'appointment_id' => $this->appointment->id,
            'old_slot_id' => $originalSlotId,
            'new_slot_id' => $this->newSlot->id,
            'changed_by_id' => $this->changedBy->id,
        ]);
    }

    public function test_can_reschedule_confirmed_appointment_without_changing_status(): void
    {
        $originalSlotId = $this->appointment->appointment_slot_id;
        $originalPatientId = $this->appointment->patient_id;
        $originalFee = $this->appointment->consultation_fee;
        $originalPaymentMethod = $this->appointment->payment_method;
        $originalExpiresAt = $this->appointment->expires_at?->toDateTimeString();
        $originalConfirmedAt = $this->appointment->confirmed_at?->toDateTimeString();

        $this->appointment->status = AppointmentStatus::CONFIRMED;
        $this->appointment->save();

        $this->service->reschedule(
            $this->appointment,
            $this->newSlot,
            $this->changedBy
        );

        $this->appointment->refresh();

        $this->assertEquals(AppointmentStatus::CONFIRMED, $this->appointment->status);
        $this->assertEquals($this->newSlot->id, $this->appointment->appointment_slot_id);
        $this->assertEquals($originalPatientId, $this->appointment->patient_id);
        $this->assertEquals($originalFee, $this->appointment->consultation_fee);
        $this->assertEquals($originalPaymentMethod, $this->appointment->payment_method);
        $this->assertEquals($originalExpiresAt, $this->appointment->expires_at?->toDateTimeString());
        $this->assertEquals($originalConfirmedAt, $this->appointment->confirmed_at?->toDateTimeString());
        
        $this->assertDatabaseHas('appointment_slots', [
            'id' => $this->newSlot->id,
            'status' => AppointmentSlotStatus::BOOKED->value,
        ]);

        $this->assertDatabaseHas('appointment_reschedulings', [
            'appointment_id' => $this->appointment->id,
            'old_slot_id' => $originalSlotId,
            'new_slot_id' => $this->newSlot->id,
            'changed_by_id' => $this->changedBy->id,
        ]);
    }

    public function test_rescheduling_does_not_modify_existing_payment(): void
    {
        $payment = new Payment([
            'amount' => 1000,
            'currency' => 'DZD',
            'payment_method' => PaymentMethod::CASH,
            'status' => PaymentStatus::PENDING,
        ]);

        $this->appointment->payments()->save($payment);

        $originalPayment = $payment->only([
            'amount',
            'currency',
            'payment_method',
            'status',
        ]);

        $this->service->reschedule(
            $this->appointment,
            $this->newSlot,
            $this->changedBy
        );

        $payment->refresh();

        $this->assertEquals(
            $originalPayment,
            $payment->only([
                'amount',
                'currency',
                'payment_method',
                'status',
            ])
        );
    }

    public function test_old_slot_becomes_available_after_rescheduling(): void
    {
        $oldSlot = $this->appointment->appointmentSlot;

        DoctorSchedule::factory()->create([
            'doctor_id' => $oldSlot->doctor_id,
            'clinic_id' => $oldSlot->clinic_id,
            'day_of_week' => $oldSlot->slot_date->dayOfWeekIso,
            'start_time' => $oldSlot->start_time,
            'end_time' => $oldSlot->end_time,
            'slot_duration_minutes' => 30,
            'break_start' => null,
            'break_end' => null,
            'is_active' => true,
        ]);

        $this->service->reschedule(
            $this->appointment,
            $this->newSlot,
            $this->changedBy
        );

        $oldSlot->refresh();
        $this->newSlot->refresh();

        $this->assertEquals(AppointmentSlotStatus::AVAILABLE, $oldSlot->status);
        $this->assertEquals(AppointmentSlotStatus::BOOKED, $this->newSlot->status);

        $this->assertDatabaseMissing('appointments', [
            'id' => $this->appointment->id,
            'appointment_slot_id' => $oldSlot->id,
        ]);
    }

    public function test_old_slot_becomes_blocked_when_no_active_schedule_exists(): void
    {
        $oldSlot = $this->appointment->appointmentSlot;

        $this->service->reschedule(
            $this->appointment,
            $this->newSlot,
            $this->changedBy
        );

        $oldSlot->refresh();

        $this->assertEquals(AppointmentSlotStatus::BLOCKED, $oldSlot->status);
    }

    public function test_new_slot_remains_booked_after_rescheduling(): void
    {
        $this->service->reschedule(
            $this->appointment,
            $this->newSlot,
            $this->changedBy
        );

        $this->newSlot->refresh();

        $this->assertEquals(AppointmentSlotStatus::BOOKED, $this->newSlot->status);
    }

    public function test_rescheduling_saves_reason(): void
    {
        $reason = 'Patient requested a different appointment date.';

        $oldSlotId = $this->appointment->appointment_slot_id;

        $this->service->reschedule(
            $this->appointment,
            $this->newSlot,
            $this->changedBy,
            $reason
        );

        $this->assertDatabaseHas('appointment_reschedulings', [
            'appointment_id' => $this->appointment->id,
            'old_slot_id' => $oldSlotId,
            'new_slot_id' => $this->newSlot->id,
            'reason' => $reason,
        ]);
    }

    public function test_can_reschedule_without_reason(): void
    {
        $oldSlotId = $this->appointment->appointment_slot_id;

        $this->service->reschedule(
            $this->appointment,
            $this->newSlot,
            $this->changedBy
        );

        $this->assertDatabaseHas('appointment_reschedulings', [
            'appointment_id' => $this->appointment->id,
            'old_slot_id' => $oldSlotId,
            'new_slot_id' => $this->newSlot->id,
            'reason' => null,
        ]);
    }

    public function test_failed_rescheduling_does_not_modify_either_slot(): void
    {
        $oldSlot = $this->appointment->appointmentSlot;

        $this->newSlot->status = AppointmentSlotStatus::BOOKED;
        $this->newSlot->save();

        $this->expectException(ValidationException::class);

        try {
            $this->service->reschedule(
                $this->appointment,
                $this->newSlot,
                $this->changedBy
            );
        } finally {
            $oldSlot->refresh();
            $this->newSlot->refresh();
            $this->appointment->refresh();

            $this->assertEquals($oldSlot->id, $this->appointment->appointment_slot_id);
            $this->assertEquals(AppointmentSlotStatus::BOOKED, $oldSlot->status);
            $this->assertEquals(AppointmentSlotStatus::BOOKED, $this->newSlot->status);
            $this->assertDatabaseCount('appointment_reschedulings', 0);
        }
    }

    public function test_rescheduling_saves_the_user_who_made_the_change(): void
    {
        $this->service->reschedule(
            $this->appointment,
            $this->newSlot,
            $this->changedBy
        );

        $this->assertDatabaseHas('appointment_reschedulings', [
            'appointment_id' => $this->appointment->id,
            'changed_by_id' => $this->changedBy->id,
        ]);
    }

    public function test_rescheduling_does_not_change_appointment_patient(): void
    {
        $patientId = $this->appointment->patient_id;

        $this->service->reschedule(
            $this->appointment,
            $this->newSlot,
            $this->changedBy
        );

        $this->appointment->refresh();

        $this->assertEquals($patientId, $this->appointment->patient_id);
    }

    public function test_rescheduling_by_doctor_does_not_change_appointment_patient(): void
    {
        $patientId = $this->appointment->patient_id;

        $doctorUser = $this->appointment->appointmentSlot->doctor->user;

        $this->service->reschedule(
            $this->appointment,
            $this->newSlot,
            $doctorUser
        );

        $this->appointment->refresh();

        $this->assertEquals($patientId, $this->appointment->patient_id);
    }

    public function test_rescheduling_does_not_change_consultation_fee(): void
    {
        $consultationFee = $this->appointment->consultation_fee;

        $this->service->reschedule(
            $this->appointment,
            $this->newSlot,
            $this->changedBy
        );

        $this->appointment->refresh();

        $this->assertEquals($consultationFee, $this->appointment->consultation_fee);
    }

    public function test_rescheduling_does_not_change_payment_method(): void
    {
        $paymentMethod = $this->appointment->payment_method;

        $this->service->reschedule(
            $this->appointment,
            $this->newSlot,
            $this->changedBy
        );

        $this->appointment->refresh();

        $this->assertEquals($paymentMethod, $this->appointment->payment_method);
    }

    public function test_rescheduling_does_not_change_pending_appointment_status(): void
    {
        $status = $this->appointment->status;

        $this->service->reschedule(
            $this->appointment,
            $this->newSlot,
            $this->changedBy
        );

        $this->appointment->refresh();

        $this->assertEquals($status, $this->appointment->status);
    }

    public function test_rescheduling_does_not_change_awaiting_payment_status(): void
    {
        $this->appointment->update([
            'status' => AppointmentStatus::AWAITING_PAYMENT,
        ]);

        $this->service->reschedule(
            $this->appointment,
            $this->newSlot,
            $this->changedBy
        );

        $this->appointment->refresh();

        $this->assertEquals(AppointmentStatus::AWAITING_PAYMENT, $this->appointment->status);
    }

    public function test_rescheduling_does_not_change_confirmed_status(): void
    {
        $this->appointment->update([
            'status' => AppointmentStatus::CONFIRMED,
        ]);

        $this->service->reschedule(
            $this->appointment,
            $this->newSlot,
            $this->changedBy
        );

        $this->appointment->refresh();

        $this->assertEquals(AppointmentStatus::CONFIRMED, $this->appointment->status);
    }

    public function test_rescheduling_does_not_change_appointment_expiration(): void
    {
        $originalExpiresAt = $this->appointment->expires_at;

        $this->service->reschedule(
            $this->appointment,
            $this->newSlot,
            $this->changedBy
        );

        $this->appointment->refresh();

        $this->assertEquals($originalExpiresAt, $this->appointment->expires_at);
    }

    public function test_rescheduling_does_not_change_confirmed_at(): void
    {
        $confirmedAt = now()->subHour();

        $this->appointment->status = AppointmentStatus::CONFIRMED;
        $this->appointment->confirmed_at = $confirmedAt;
        $this->appointment->save();

        $this->service->reschedule(
            $this->appointment,
            $this->newSlot,
            $this->changedBy
        );

        $this->appointment->refresh();

        $this->assertEquals(
            $confirmedAt->toDateTimeString(),
            $this->appointment->confirmed_at->toDateTimeString()
        );
    }

    public function test_rescheduling_does_not_change_appointment_created_at(): void
    {
        $createdAt = $this->appointment->created_at;

        $this->service->reschedule(
            $this->appointment,
            $this->newSlot,
            $this->changedBy
        );

        $this->appointment->refresh();

        $this->assertEquals($createdAt, $this->appointment->created_at);
    }

    public function test_rescheduling_updates_appointment_updated_at(): void
    {
        $updatedAt = $this->appointment->updated_at;

        Carbon::setTestNow(now()->addMinute());

        $this->service->reschedule(
            $this->appointment,
            $this->newSlot,
            $this->changedBy
        );

        $this->appointment->refresh();

        $this->assertNotEquals($updatedAt, $this->appointment->updated_at);
    }

    public function test_rescheduling_creates_exactly_one_history_record(): void
    {
        $oldSlotId = $this->appointment->appointment_slot_id;

        $this->service->reschedule(
            $this->appointment,
            $this->newSlot,
            $this->changedBy
        );

        $this->assertDatabaseCount('appointment_reschedulings', 1);

        $this->assertDatabaseHas('appointment_reschedulings', [
            'appointment_id' => $this->appointment->id,
            'old_slot_id' => $oldSlotId,
            'new_slot_id' => $this->newSlot->id,
            'changed_by_id' => $this->changedBy->id,
        ]);
    }

    public function test_rescheduling_history_has_created_at(): void
    {
        $this->service->reschedule(
            $this->appointment,
            $this->newSlot,
            $this->changedBy
        );

        $history = AppointmentRescheduling::query()
            ->where('appointment_id', $this->appointment->id)
            ->first();

        $this->assertNotNull($history);
        $this->assertNotNull($history->created_at);
    }

    public function test_rescheduling_does_not_modify_previous_history_record(): void
    {
        $this->service->reschedule(
            $this->appointment,
            $this->newSlot,
            $this->changedBy
        );

        $firstHistory = AppointmentRescheduling::query()
            ->where('appointment_id', $this->appointment->id)
            ->firstOrFail();

        $firstCreatedAt = $firstHistory->created_at;
        $firstUpdatedAt = $firstHistory->updated_at;

        $thirdSlot = AppointmentSlot::factory()->create([
            'doctor_id' => $this->newSlot->doctor_id,
            'clinic_id' => $this->newSlot->clinic_id,
            'slot_date' => '2026-12-16',
            'start_time' => '14:00:00',
            'end_time' => '14:30:00',
        ]);

        $this->service->reschedule(
            $this->appointment,
            $thirdSlot,
            $this->changedBy
        );

        $firstHistory->refresh();

        $this->assertEquals($firstCreatedAt, $firstHistory->created_at);
        $this->assertEquals($firstUpdatedAt, $firstHistory->updated_at);
    }

    public function test_consecutive_rescheduling_history_preserves_slot_sequence(): void
    {
        $this->service->reschedule(
            $this->appointment,
            $this->newSlot,
            $this->changedBy
        );

        $firstHistory = AppointmentRescheduling::query()
            ->where('appointment_id', $this->appointment->id)
            ->firstOrFail();

        $thirdSlot = AppointmentSlot::factory()->create([
            'doctor_id' => $this->newSlot->doctor_id,
            'clinic_id' => $this->newSlot->clinic_id,
            'slot_date' => '2026-12-16',
            'start_time' => '14:00:00',
            'end_time' => '14:30:00',
        ]);

        $this->service->reschedule(
            $this->appointment,
            $thirdSlot,
            $this->changedBy
        );

        $secondHistory = AppointmentRescheduling::query()
            ->where('appointment_id', $this->appointment->id)
            ->orderByDesc('id')
            ->firstOrFail();

        $this->assertEquals($firstHistory->new_slot_id, $secondHistory->old_slot_id);
        $this->assertEquals($thirdSlot->id, $secondHistory->new_slot_id);
    }

    public function test_rescheduling_by_doctor_records_doctor_as_changed_by(): void
    {
        $doctorUser = $this->appointment->appointmentSlot->doctor->user;

        $this->service->reschedule(
            $this->appointment,
            $this->newSlot,
            $doctorUser
        );

        $this->assertDatabaseHas('appointment_reschedulings', [
            'appointment_id' => $this->appointment->id,
            'changed_by_id' => $doctorUser->id,
        ]);
    }

    public function test_doctor_can_reschedule_after_old_slot_start_time(): void
    {
        $oldSlot = $this->appointment->appointmentSlot;

        $oldSlot->update([
            'slot_date' => '2026-12-12',
            'start_time' => '09:00:00',
            'end_time' => '09:30:00',
        ]);

        $doctorUser = $oldSlot->doctor->user;

        $appointment = $this->service->reschedule(
            $this->appointment,
            $this->newSlot,
            $doctorUser
        );

        $this->assertSame(
            $this->newSlot->id,
            $appointment->appointment_slot_id
        );
    }

    public function test_rescheduling_by_doctor_records_correct_slot_ids(): void
    {
        $oldSlot = $this->appointment->appointmentSlot;
        $doctorUser = $oldSlot->doctor->user;

        $appointment = $this->service->reschedule(
            $this->appointment,
            $this->newSlot,
            $doctorUser
        );

        $this->assertDatabaseHas('appointment_reschedulings', [
            'appointment_id' => $appointment->id,
            'old_slot_id' => $oldSlot->id,
            'new_slot_id' => $this->newSlot->id,
            'changed_by_id' => $doctorUser->id,
        ]);
    }

    public function test_doctor_can_reschedule_awaiting_payment_appointment_after_cutoff(): void
    {
        $this->appointment->update([
            'status' => AppointmentStatus::AWAITING_PAYMENT,
        ]);

        $oldSlot = $this->appointment->appointmentSlot;

        $oldSlot->update([
            'slot_date' => '2026-12-12',
            'start_time' => '11:00:00',
            'end_time' => '11:30:00',
        ]);

        $doctorUser = $oldSlot->doctor->user;

        $appointment = $this->service->reschedule(
            $this->appointment,
            $this->newSlot,
            $doctorUser
        );

        $this->assertSame(AppointmentStatus::AWAITING_PAYMENT, $appointment->status);
        $this->assertSame($this->newSlot->id, $appointment->appointment_slot_id);
    }

    public function test_doctor_can_reschedule_confirmed_appointment_after_cutoff(): void
    {
        $this->appointment->update([
            'status' => AppointmentStatus::CONFIRMED,
        ]);

        $oldSlot = $this->appointment->appointmentSlot;

        $oldSlot->update([
            'slot_date' => '2026-12-12',
            'start_time' => '11:00:00',
            'end_time' => '11:30:00',
        ]);

        $doctorUser = $oldSlot->doctor->user;

        $appointment = $this->service->reschedule(
            $this->appointment,
            $this->newSlot,
            $doctorUser
        );

        $this->assertSame(AppointmentStatus::CONFIRMED, $appointment->status);
        $this->assertSame($this->newSlot->id, $appointment->appointment_slot_id);
    }

    public function test_rescheduling_by_doctor_does_not_change_expires_at(): void
    {
        $this->appointment->update([
            'status' => AppointmentStatus::AWAITING_PAYMENT,
        ]);

        $expiresAt = $this->appointment->expires_at;

        $doctorUser = $this->appointment->appointmentSlot->doctor->user;

        $appointment = $this->service->reschedule(
            $this->appointment,
            $this->newSlot,
            $doctorUser
        );

        $this->assertEquals($expiresAt, $appointment->expires_at);
    }

    public function test_rescheduling_by_doctor_does_not_change_confirmed_at(): void
    {
        $this->appointment->update([
            'status' => AppointmentStatus::CONFIRMED,
            'confirmed_at' => now()->subDay(),
        ]);

        $confirmedAt = $this->appointment->confirmed_at;

        $doctorUser = $this->appointment->appointmentSlot->doctor->user;

        $appointment = $this->service->reschedule(
            $this->appointment,
            $this->newSlot,
            $doctorUser
        );

        $this->assertEquals($confirmedAt, $appointment->confirmed_at);
    }

    public function test_rescheduling_by_doctor_does_not_create_payment(): void
    {
        $paymentsCount = $this->appointment->payments()->count();

        $doctorUser = $this->appointment->appointmentSlot->doctor->user;

        $this->service->reschedule(
            $this->appointment,
            $this->newSlot,
            $doctorUser
        );

        $this->assertSame($paymentsCount, $this->appointment->payments()->count());
    }

    public function test_rescheduling_by_doctor_does_not_change_pending_payment_status(): void
    {
        $payment = new Payment([
            'amount' => 1000,
            'currency' => 'DZD',
            'payment_method' => PaymentMethod::CASH,
            'status' => PaymentStatus::PENDING,
        ]);

        $this->appointment->payments()->save($payment);

        $doctorUser = $this->appointment->appointmentSlot->doctor->user;

        $this->service->reschedule(
            $this->appointment,
            $this->newSlot,
            $doctorUser
        );

        $payment->refresh();

        $this->assertEquals(PaymentStatus::PENDING, $payment->status);
    }

    public function test_rescheduling_by_doctor_does_not_change_payment_amount(): void
    {
        $payment = new Payment([
            'amount' => 1000,
            'currency' => 'DZD',
            'payment_method' => PaymentMethod::CASH,
            'status' => PaymentStatus::PENDING,
        ]);

        $this->appointment->payments()->save($payment);

        $doctorUser = $this->appointment->appointmentSlot->doctor->user;

        $this->service->reschedule(
            $this->appointment,
            $this->newSlot,
            $doctorUser
        );

        $payment->refresh();

        $this->assertEquals(1000, $payment->amount);
    }

    public function test_rescheduling_by_doctor_does_not_change_payment_record_method(): void
    {
        $payment = new Payment([
            'amount' => 1000,
            'currency' => 'DZD',
            'payment_method' => PaymentMethod::CASH,
            'status' => PaymentStatus::PENDING,
        ]);

        $this->appointment->payments()->save($payment);

        $doctorUser = $this->appointment->appointmentSlot->doctor->user;

        $this->service->reschedule(
            $this->appointment,
            $this->newSlot,
            $doctorUser
        );

        $payment->refresh();

        $this->assertEquals(PaymentMethod::CASH, $payment->payment_method);
    }

    public function test_rescheduling_by_doctor_does_not_change_payment_currency(): void
    {
        $payment = new Payment([
            'amount' => 1000,
            'currency' => 'DZD',
            'payment_method' => PaymentMethod::CASH,
            'status' => PaymentStatus::PENDING,
        ]);

        $this->appointment->payments()->save($payment);

        $doctorUser = $this->appointment->appointmentSlot->doctor->user;

        $this->service->reschedule(
            $this->appointment,
            $this->newSlot,
            $doctorUser
        );

        $payment->refresh();

        $this->assertSame('DZD', $payment->currency);
    }

    public function test_rescheduling_by_doctor_does_not_change_payment_transaction_id(): void
    {
        $payment = new Payment([
            'amount' => 1000,
            'currency' => 'DZD',
            'payment_method' => PaymentMethod::CASH,
            'status' => PaymentStatus::PENDING,
            'transaction_id' => 'TXN-12345',
        ]);

        $this->appointment->payments()->save($payment);

        $doctorUser = $this->appointment->appointmentSlot->doctor->user;

        $this->service->reschedule(
            $this->appointment,
            $this->newSlot,
            $doctorUser
        );

        $payment->refresh();

        $this->assertSame('TXN-12345', $payment->transaction_id);
    }

    public function test_rescheduling_by_doctor_does_not_change_paid_payment_status(): void
    {
        $payment = new Payment([
            'amount' => 1000,
            'currency' => 'DZD',
            'payment_method' => PaymentMethod::CASH,
            'status' => PaymentStatus::PAID,
            'transaction_id' => 'TXN-PAID-123',
        ]);

        $this->appointment->payments()->save($payment);

        $doctorUser = $this->appointment->appointmentSlot->doctor->user;

        $this->service->reschedule(
            $this->appointment,
            $this->newSlot,
            $doctorUser
        );

        $payment->refresh();

        $this->assertSame(PaymentStatus::PAID, $payment->status);
    }

    public function test_rescheduling_by_doctor_does_not_change_failed_payment_status(): void
    {
        $payment = new Payment([
            'amount' => 1000,
            'currency' => 'DZD',
            'payment_method' => PaymentMethod::ONLINE,
            'status' => PaymentStatus::FAILED,
        ]);

        $this->appointment->payments()->save($payment);

        $doctorUser = $this->appointment->appointmentSlot->doctor->user;

        $this->service->reschedule(
            $this->appointment,
            $this->newSlot,
            $doctorUser
        );

        $payment->refresh();

        $this->assertSame(PaymentStatus::FAILED, $payment->status);
    }

    public function test_rescheduling_by_doctor_does_not_change_cancelled_payment_status(): void
    {
        $payment = new Payment([
            'amount' => 1000,
            'currency' => 'DZD',
            'payment_method' => PaymentMethod::ONLINE,
            'status' => PaymentStatus::CANCELLED,
        ]);

        $this->appointment->payments()->save($payment);

        $doctorUser = $this->appointment->appointmentSlot->doctor->user;

        $this->service->reschedule(
            $this->appointment,
            $this->newSlot,
            $doctorUser
        );

        $payment->refresh();

        $this->assertSame(PaymentStatus::CANCELLED, $payment->status);
    }

    public function test_rescheduling_by_doctor_does_not_change_refunded_payment_status(): void
    {
        $payment = new Payment([
            'amount' => 1000,
            'currency' => 'DZD',
            'payment_method' => PaymentMethod::ONLINE,
            'status' => PaymentStatus::REFUNDED,
        ]);

        $this->appointment->payments()->save($payment);

        $doctorUser = $this->appointment->appointmentSlot->doctor->user;

        $this->service->reschedule(
            $this->appointment,
            $this->newSlot,
            $doctorUser
        );

        $payment->refresh();

        $this->assertSame(PaymentStatus::REFUNDED, $payment->status);
    }

    public function test_rescheduling_by_doctor_does_not_delete_existing_payments(): void
    {
        $payment1 = new Payment([
            'amount' => 1000,
            'currency' => 'DZD',
            'payment_method' => PaymentMethod::CASH,
            'status' => PaymentStatus::PAID,
        ]);

        $payment2 = new Payment([
            'amount' => 1000,
            'currency' => 'DZD',
            'payment_method' => PaymentMethod::ONLINE,
            'status' => PaymentStatus::FAILED,
        ]);

        $this->appointment->payments()->saveMany([
            $payment1,
            $payment2,
        ]);

        $this->service->reschedule(
            $this->appointment,
            $this->newSlot,
            $this->appointment->appointmentSlot->doctor->user
        );

        $this->assertDatabaseCount('payments', 2);
    }

    public function test_cannot_reschedule_to_available_slot_that_has_an_active_appointment(): void
    {
        $oldSlot = $this->appointment->appointmentSlot;

        $originalAppointmentSlotId = $this->appointment->appointment_slot_id;
        $originalOldSlotStatus = $oldSlot->fresh()->status;

        $existingAppointment = Appointment::factory()->create([
            'appointment_slot_id' => $this->newSlot->id,
            'status' => AppointmentStatus::CONFIRMED,
        ]);

        $this->assertEquals(AppointmentSlotStatus::AVAILABLE, $this->newSlot->fresh()->status);

        try {
            $this->service->reschedule(
                $this->appointment,
                $this->newSlot,
                $this->changedBy
            );

            $this->fail('Expected ValidationException was not thrown.');
        } catch (ValidationException $e) {
            $this->assertEquals(
                $originalAppointmentSlotId,
                $this->appointment->fresh()->appointment_slot_id
            );

            $this->assertEquals($originalOldSlotStatus, $oldSlot->fresh()->status);
            $this->assertEquals(AppointmentSlotStatus::AVAILABLE, $this->newSlot->fresh()->status);
            $this->assertEquals(AppointmentStatus::CONFIRMED, $existingAppointment->fresh()->status);
            $this->assertDatabaseCount('appointment_reschedulings', 0);
        }
    }
}
