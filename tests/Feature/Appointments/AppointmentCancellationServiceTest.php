<?php

namespace Tests\Feature\Appointments;

use App\Enums\PaymentMethod;
use App\Enums\PaymentStatus;
use App\Enums\AppointmentStatus;
use App\Enums\AppointmentSlotStatus;
use App\Models\User;
use App\Models\Appointment;
use App\Models\DoctorSchedule;
use App\Services\AppointmentCancellationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class AppointmentCancellationServiceTest extends TestCase
{
    use RefreshDatabase;

    private Appointment $appointment;

    private AppointmentCancellationService $cancellationService;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-12-11 10:00:00');

        $this->cancellationService = app(AppointmentCancellationService::class);

        $this->appointment = Appointment::factory()->create([
            'status' => AppointmentStatus::PENDING,
            'payment_method' => PaymentMethod::CASH,
            'consultation_fee' => 1000,
            'expires_at' => now()->addMinutes(30),
        ]);

        $clinic = $this->appointment->appointmentSlot->clinic;
        $doctor = $this->appointment->appointmentSlot->doctor;

        $doctor->clinics()->syncWithoutDetaching([
            $clinic->id => [
                'consultation_fee' => 1000,
                'is_active' => true,
            ],
        ]);

        $clinic->is_active = true;
        $clinic->payment_timeout_minutes = 15;
        $clinic->cancellation_cutoff_hours = 2;
        $clinic->timezone = 'Africa/Algiers';
        $clinic->save();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }


    public function test_patient_can_cancel_pending_appointment_before_cancellation_deadline(): void
    {
        $slot = $this->appointment->appointmentSlot;

        $slot->update([
            'slot_date' => '2026-12-12',
            'start_time' => '13:00:00',
        ]);

        $patientUser = $this->appointment->patient->user;

        $result = $this->cancellationService->cancel(
            $this->appointment,
            $patientUser,
            'Personal reasons'
        );

        $this->assertEquals(AppointmentStatus::CANCELLED, $result->status);
        $this->assertNotNull($result->cancelled_at);
        $this->assertEquals($patientUser->id, $result->cancelled_by_id);
        $this->assertEquals('Personal reasons', $result->cancellation_reason);
        $this->assertNull($result->expires_at);
    }

    public function test_it_cancels_pending_payments_when_appointment_is_cancelled(): void
    {
        $slot = $this->appointment->appointmentSlot;

        $slot->update([
            'slot_date' => '2026-12-12',
            'start_time' => '13:00:00',
        ]);

        $payment1 = $this->appointment->payments()->create([
            'amount' => 1000,
            'currency' => 'DZD',
            'payment_method' => PaymentMethod::ONLINE,
            'status' => PaymentStatus::PENDING,
        ]);

        $payment2 = $this->appointment->payments()->create([
            'amount' => 1000,
            'currency' => 'DZD',
            'payment_method' => PaymentMethod::BANK_TRANSFER,
            'status' => PaymentStatus::PENDING,
        ]);

        $this->cancellationService->cancel(
            $this->appointment,
            $this->appointment->patient->user
        );

        $this->assertEquals(PaymentStatus::CANCELLED, $payment1->fresh()->status);
        $this->assertEquals(PaymentStatus::CANCELLED, $payment2->fresh()->status);
        $this->assertNotNull($payment1->fresh()->cancelled_at);
        $this->assertNotNull($payment2->fresh()->cancelled_at);
    }

    public function test_it_does_not_change_paid_payments_when_appointment_is_cancelled(): void
    {
        $slot = $this->appointment->appointmentSlot;

        $slot->update([
            'slot_date' => '2026-12-12',
            'start_time' => '13:00:00',
        ]);

        $payment = $this->appointment->payments()->create([
            'amount' => 1000,
            'currency' => 'DZD',
            'payment_method' => PaymentMethod::CARD,
            'status' => PaymentStatus::PAID,
        ]);

        $this->cancellationService->cancel(
            $this->appointment,
            $this->appointment->patient->user
        );

        $this->assertEquals(PaymentStatus::PAID,$payment->fresh()->status
        );
    }

    public function test_patient_cannot_cancel_appointment_after_cancellation_deadline(): void
    {
        $slot = $this->appointment->appointmentSlot;

        $slot->update([
            'slot_date' => '2026-12-11',
            'start_time' => '12:00:00',
        ]);

        $this->expectException(ValidationException::class);

        $this->cancellationService->cancel(
            $this->appointment,
            $this->appointment->patient->user
        );
    }

    public function test_doctor_can_cancel_appointment_after_patient_cancellation_deadline(): void
    {
        $slot = $this->appointment->appointmentSlot;

        $slot->update([
            'slot_date' => '2026-12-11',
            'start_time' => '12:00:00',
        ]);

        $doctorUser = $slot->doctor->user;

        $result = $this->cancellationService->cancel(
            $this->appointment,
            $doctorUser
        );

        $this->assertEquals(AppointmentStatus::CANCELLED, $result->status);
        $this->assertEquals($doctorUser->id, $result->cancelled_by_id);
    }

    public function test_receptionist_can_cancel_appointment_after_patient_cancellation_deadline(): void
    {
        $slot = $this->appointment->appointmentSlot;

        $slot->update([
            'slot_date' => '2026-12-11',
            'start_time' => '12:00:00',
        ]);

        $receptionist = User::factory()->receptionist()->create();

        $this->appointment->update([
            'status' => AppointmentStatus::CONFIRMED,
        ]);

        $this->cancellationService->cancel(
            $this->appointment,
            $receptionist
        );

        $this->assertEquals(AppointmentStatus::CANCELLED, $this->appointment->fresh()->status);
        $this->assertEquals($receptionist->id, $this->appointment->fresh()->cancelled_by_id);
    }

    public function test_it_rejects_cancellation_of_completed_appointment(): void
    {
        $this->appointment->update([
            'status' => AppointmentStatus::COMPLETED,
        ]);

        $this->expectException(ValidationException::class);

        $this->cancellationService->cancel(
            $this->appointment,
            $this->appointment->appointmentSlot->doctor->user
        );
    }

    public function test_patient_can_cancel_awaiting_payment_appointment(): void
    {
        $slot = $this->appointment->appointmentSlot;

        $slot->update([
            'slot_date' => '2026-12-12',
            'start_time' => '13:00:00',
        ]);

        $this->appointment->update([
            'status' => AppointmentStatus::AWAITING_PAYMENT,
        ]);

        $result = $this->cancellationService->cancel(
            $this->appointment,
            $this->appointment->patient->user
        );

        $this->assertEquals(AppointmentStatus::CANCELLED, $result->status);
    }

    public function test_it_does_not_change_failed_cancelled_or_refunded_payments(): void
    {
        $slot = $this->appointment->appointmentSlot;

        $slot->update([
            'slot_date' => '2026-12-12',
            'start_time' => '13:00:00',
        ]);

        $statuses = [
            PaymentStatus::FAILED,
            PaymentStatus::CANCELLED,
            PaymentStatus::REFUNDED,
        ];

        foreach ($statuses as $status) {
            $payment = $this->appointment->payments()->create([
                'amount' => 1000,
                'currency' => 'DZD',
                'payment_method' => PaymentMethod::CARD,
                'status' => $status,
            ]);

            $payments[] = $payment;
        }

        $this->cancellationService->cancel(
            $this->appointment,
            $this->appointment->patient->user
        );

        foreach ($payments as $payment) {
            $this->assertEquals($payment->status, $payment->fresh()->status);
        }
    }

    public function test_it_can_cancel_appointment_without_payments(): void
    {
        $slot = $this->appointment->appointmentSlot;

        $slot->update([
            'slot_date' => '2026-12-12',
            'start_time' => '13:00:00',
        ]);

        $result = $this->cancellationService->cancel(
            $this->appointment,
            $this->appointment->patient->user
        );

        $this->assertEquals(AppointmentStatus::CANCELLED, $result->status);
        $this->assertCount(0, $result->payments);
    }

    public function test_it_makes_slot_available_after_cancelling_appointment(): void
    {
        $slot = $this->appointment->appointmentSlot;

        $slot->update([
            'slot_date' => '2026-12-12',
            'start_time' => '10:00:00',
            'end_time' => '10:30:00',
            'status' => AppointmentSlotStatus::BOOKED,
        ]);

        DoctorSchedule::factory()->create([
            'doctor_id' => $slot->doctor_id,
            'clinic_id' => $slot->clinic_id,
            'day_of_week' => Carbon::parse('2026-12-12')->dayOfWeekIso,
            'start_time' => '08:00:00',
            'end_time' => '12:00:00',
            'slot_duration_minutes' => 30,
            'break_start' => null,
            'break_end' => null,
            'is_active' => true,
        ]);

        $this->cancellationService->cancel(
            $this->appointment,
            $this->appointment->patient->user
        );

        $this->assertEquals(AppointmentSlotStatus::AVAILABLE, $slot->fresh()->status);
        $this->assertNull($slot->fresh()->block_source);
    }

    public function test_it_does_not_make_slot_available_without_active_schedule(): void
    {
        $slot = $this->appointment->appointmentSlot;

        $slot->update([
            'slot_date' => '2026-12-12',
            'start_time' => '10:00:00',
            'end_time' => '10:30:00',
            'status' => AppointmentSlotStatus::BOOKED,
        ]);

        DoctorSchedule::factory()->create([
            'doctor_id' => $slot->doctor_id,
            'clinic_id' => $slot->clinic_id,
            'day_of_week' => Carbon::parse('2026-12-12')->dayOfWeekIso,
            'is_active' => false,
        ]);

        $this->cancellationService->cancel(
            $this->appointment,
            $this->appointment->patient->user
        );

        $this->assertEquals(AppointmentSlotStatus::BLOCKED, $slot->fresh()->status);
    }

    public function test_patient_cannot_cancel_confirmed_appointment_after_cancellation_deadline(): void
    {
        $slot = $this->appointment->appointmentSlot;

        $slot->update([
            'slot_date' => '2026-12-11',
            'start_time' => '12:00:00',
        ]);

        $this->appointment->update([
            'status' => AppointmentStatus::CONFIRMED,
        ]);

        $this->expectException(ValidationException::class);

        $this->cancellationService->cancel(
            $this->appointment,
            $this->appointment->patient->user
        );
    }

    public function test_patient_can_cancel_confirmed_appointment_before_cancellation_deadline(): void
    {
        $slot = $this->appointment->appointmentSlot;

        $slot->update([
            'slot_date' => '2026-12-12',
            'start_time' => '13:00:00',
        ]);

        $this->appointment->update([
            'status' => AppointmentStatus::CONFIRMED,
        ]);

        $this->cancellationService->cancel(
            $this->appointment,
            $this->appointment->patient->user
        );

        $this->assertEquals(AppointmentStatus::CANCELLED, $this->appointment->fresh()->status);
    }

    public function test_it_rejects_cancellation_of_rejected_appointment(): void
    {
        $this->appointment->update([
            'status' => AppointmentStatus::REJECTED,
        ]);

        $this->expectException(ValidationException::class);

        $this->cancellationService->cancel(
            $this->appointment,
            $this->appointment->appointmentSlot->doctor->user
        );
    }

    public function test_it_rejects_cancellation_of_expired_appointment(): void
    {
        $this->appointment->update([
            'status' => AppointmentStatus::EXPIRED,
        ]);

        $this->expectException(ValidationException::class);

        $this->cancellationService->cancel(
            $this->appointment,
            $this->appointment->appointmentSlot->doctor->user
        );
    }

    public function test_it_rejects_cancellation_of_no_show_appointment(): void
    {
        $this->appointment->update([
            'status' => AppointmentStatus::NO_SHOW,
        ]);

        $this->expectException(ValidationException::class);

        $this->cancellationService->cancel(
            $this->appointment,
            $this->appointment->appointmentSlot->doctor->user
        );
    }

    public function test_it_cancels_pending_payment_when_awaiting_payment_appointment_is_cancelled(): void
    {
        $slot = $this->appointment->appointmentSlot;

        $slot->update([
            'slot_date' => '2026-12-12',
            'start_time' => '13:00:00',
        ]);

        $this->appointment->update([
            'status' => AppointmentStatus::AWAITING_PAYMENT,
        ]);

        $payment = $this->appointment->payments()->create([
            'amount' => 1000,
            'currency' => 'DZD',
            'payment_method' => PaymentMethod::ONLINE,
            'status' => PaymentStatus::PENDING,
        ]);

        $this->cancellationService->cancel(
            $this->appointment,
            $this->appointment->patient->user
        );

        $this->assertEquals(PaymentStatus::CANCELLED, $payment->fresh()->status);
    }

    public function test_it_uses_clinic_cancellation_cutoff_hours(): void
    {
        $slot = $this->appointment->appointmentSlot;
        $clinic = $slot->clinic;

        $clinic->update([
            'cancellation_cutoff_hours' => 4,
        ]);

        $slot->update([
            'slot_date' => '2026-12-11',
            'start_time' => '13:00:00',
        ]);

        $this->expectException(ValidationException::class);

        $this->cancellationService->cancel(
            $this->appointment,
            $this->appointment->patient->user
        );
    }

    public function test_cancelling_appointment_updates_pending_payment_cancelled_at(): void
    {
        $patientUser = $this->appointment->patient->user;

        $payment = $this->appointment->payments()->create([
            'amount' => 1500,
            'currency' => 'DZD',
            'payment_method' => PaymentMethod::ONLINE,
            'status' => PaymentStatus::PENDING,
        ]);

        $this->cancellationService->cancel($this->appointment, $patientUser);

        $payment->refresh();

        $this->assertSame(PaymentStatus::CANCELLED, $payment->status);
        $this->assertNotNull($payment->cancelled_at);
    }
}
