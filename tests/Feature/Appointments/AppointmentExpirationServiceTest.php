<?php

namespace Tests\Feature\Appointments;

use App\Enums\PaymentMethod;
use App\Enums\PaymentStatus;
use App\Enums\AppointmentSlotStatus;
use App\Enums\AppointmentStatus;
use App\Models\Appointment;
use App\Models\DoctorSchedule;
use App\Services\AppointmentExpirationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class AppointmentExpirationServiceTest extends TestCase
{
    use RefreshDatabase;

    private Appointment $appointment;

    private AppointmentExpirationService $expirationService;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-12-20 10:00:00', 'Africa/Algiers');

        $this->expirationService = app(AppointmentExpirationService::class);

        $this->appointment = Appointment::factory()->create([
            'status' => AppointmentStatus::PENDING,
            'payment_method' => PaymentMethod::CASH,
            'consultation_fee' => 1000,
            'expires_at' => now()->addMinutes(30),
        ]);

        $slot = $this->appointment->appointmentSlot;
        $clinic = $slot->clinic;
        $doctor = $slot->doctor;

        $slot->slot_date = '2026-12-20';
        $slot->start_time = '11:00:00';
        $slot->end_time = '11:30:00';
        $slot->status = AppointmentSlotStatus::AVAILABLE;
        $slot->save();

        $clinic->confirmation_timeout_minutes = 30;
        $clinic->payment_timeout_minutes = 15;
        $clinic->no_show_grace_period_minutes = 15;
        $clinic->timezone = 'Africa/Algiers';
        $clinic->is_active = true;
        $clinic->save();

        $schedule = new DoctorSchedule([
            'day_of_week' => $slot->slot_date->dayOfWeekIso,
            'start_time' => '08:00:00',
            'end_time' => '15:00:00',
            'slot_duration_minutes' => 30,
            'is_active' => true,
        ]);

        $schedule->doctor()->associate($doctor);
        $schedule->clinic()->associate($clinic);
        $schedule->save();

        $doctor->clinics()->syncWithoutDetaching([
            $clinic->id => [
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


    public function test_pending_appointment_expires_after_confirmation_deadline(): void
    {
        $this->appointment->update([
            'expires_at' => now()->subSecond(),
        ]);

        $result = $this->expirationService->expire($this->appointment);

        $this->assertTrue($result);

        $this->assertDatabaseHas('appointments', [
            'id' => $this->appointment->id,
            'status' => AppointmentStatus::EXPIRED->value,
            'expires_at' => null,
        ]);
    }

    public function test_pending_appointment_does_not_expire_before_deadline(): void
    {
        $this->appointment->update([
            'expires_at' => now()->addMinute(),
        ]);

        $result = $this->expirationService->expire($this->appointment);

        $this->assertFalse($result);

        $this->assertDatabaseHas('appointments', [
            'id' => $this->appointment->id,
            'status' => AppointmentStatus::PENDING->value,
        ]);
    }

    public function test_awaiting_payment_appointment_expires_after_payment_deadline(): void
    {
        $this->appointment->update([
            'status' => AppointmentStatus::AWAITING_PAYMENT,
            'payment_method' => PaymentMethod::ONLINE,
            'expires_at' => now()->subSecond(),
        ]);

        $result = $this->expirationService->expire($this->appointment);

        $this->assertTrue($result);

        $this->assertDatabaseHas('appointments', [
            'id' => $this->appointment->id,
            'status' => AppointmentStatus::EXPIRED->value,
            'expires_at' => null,
        ]);
    }

    public function test_pending_payment_is_cancelled_when_appointment_expires(): void
    {
        $payment = $this->appointment->payments()->create([
            'amount' => 1000,
            'currency' => 'DZD',
            'payment_method' => PaymentMethod::ONLINE,
            'status' => PaymentStatus::PENDING,
        ]);

        $this->appointment->update([
            'status' => AppointmentStatus::AWAITING_PAYMENT,
            'payment_method' => PaymentMethod::ONLINE,
            'expires_at' => now()->subSecond(),
        ]);

        $this->expirationService->expire($this->appointment);

        $this->assertDatabaseHas('payments', [
            'id' => $payment->id,
            'status' => PaymentStatus::CANCELLED->value,
        ]);

        $this->assertNotNull($payment->fresh()->cancelled_at);
    }

    public function test_slot_becomes_available_after_appointment_expires(): void
    {
        $slot = $this->appointment->appointmentSlot;

        $slot->update([
            'status' => AppointmentSlotStatus::BOOKED,
        ]);

        $this->appointment->update([
            'expires_at' => now()->subSecond(),
        ]);

        $this->expirationService->expire($this->appointment);

        $this->assertSame(AppointmentSlotStatus::AVAILABLE, $slot->fresh()->status);
    }

    public function test_appointment_without_expiration_date_does_not_expire(): void
    {
        $this->appointment->update([
            'expires_at' => null,
        ]);

        $result = $this->expirationService->expire($this->appointment);

        $this->assertFalse($result);

        $this->assertDatabaseHas('appointments', [
            'id' => $this->appointment->id,
            'status' => AppointmentStatus::PENDING->value,
            'expires_at' => null,
        ]);
    }

    public function test_confirmed_appointment_does_not_expire(): void
    {
        $this->appointment->update([
            'status' => AppointmentStatus::CONFIRMED,
            'expires_at' => now()->subMinute(),
        ]);

        $result = $this->expirationService->expire($this->appointment);

        $this->assertFalse($result);

        $this->assertDatabaseHas('appointments', [
            'id' => $this->appointment->id,
            'status' => AppointmentStatus::CONFIRMED->value,
        ]);
    }

    public function test_cancelled_appointment_does_not_expire(): void
    {
        $this->appointment->update([
            'status' => AppointmentStatus::CANCELLED,
            'expires_at' => now()->subMinute(),
        ]);

        $result = $this->expirationService->expire($this->appointment);

        $this->assertFalse($result);

        $this->assertDatabaseHas('appointments', [
            'id' => $this->appointment->id,
            'status' => AppointmentStatus::CANCELLED->value,
        ]);
    }

    public function test_expired_appointment_is_not_expired_again(): void
    {
        $this->appointment->update([
            'status' => AppointmentStatus::EXPIRED,
            'expires_at' => null,
        ]);

        $result = $this->expirationService->expire($this->appointment);

        $this->assertFalse($result);

        $this->assertDatabaseHas('appointments', [
            'id' => $this->appointment->id,
            'status' => AppointmentStatus::EXPIRED->value,
            'expires_at' => null,
        ]);
    }

    public function test_paid_payment_remains_unchanged_when_appointment_expires(): void
    {
        $payment = $this->appointment->payments()->create([
            'amount' => 1000,
            'currency' => 'DZD',
            'payment_method' => PaymentMethod::ONLINE,
            'status' => PaymentStatus::PAID,
            'paid_at' => now()->subMinutes(5),
        ]);

        $this->appointment->update([
            'status' => AppointmentStatus::AWAITING_PAYMENT,
            'payment_method' => PaymentMethod::ONLINE,
            'expires_at' => now()->subSecond(),
        ]);

        $result = $this->expirationService->expire($this->appointment);

        $this->assertTrue($result);

        $this->assertDatabaseHas('payments', [
            'id' => $payment->id,
            'status' => PaymentStatus::PAID->value,
        ]);
    }

    public function test_all_pending_payments_are_cancelled_when_appointment_expires(): void
    {
        $this->appointment->update([
            'status' => AppointmentStatus::AWAITING_PAYMENT,
            'payment_method' => PaymentMethod::ONLINE,
            'expires_at' => now()->subSecond(),
        ]);

        $firstPayment = $this->appointment->payments()->create([
            'amount' => 1000,
            'currency' => 'DZD',
            'payment_method' => PaymentMethod::ONLINE,
            'status' => PaymentStatus::PENDING,
        ]);

        $secondPayment = $this->appointment->payments()->create([
            'amount' => 1000,
            'currency' => 'DZD',
            'payment_method' => PaymentMethod::ONLINE,
            'status' => PaymentStatus::PENDING,
        ]);

        $result = $this->expirationService->expire($this->appointment);

        $this->assertTrue($result);

        $this->assertDatabaseHas('payments', [
            'id' => $firstPayment->id,
            'status' => PaymentStatus::CANCELLED->value,
        ]);

        $this->assertDatabaseHas('payments', [
            'id' => $secondPayment->id,
            'status' => PaymentStatus::CANCELLED->value,
        ]);
    }

    public function test_appointment_does_not_expire_one_second_before_deadline(): void
    {
        $this->appointment->update([
            'expires_at' => now()->addSecond(),
        ]);

        $result = $this->expirationService->expire($this->appointment);

        $this->assertFalse($result);

        $this->assertDatabaseHas('appointments', [
            'id' => $this->appointment->id,
            'status' => AppointmentStatus::PENDING->value,
        ]);
    }

    public function test_appointment_expires_exactly_at_deadline(): void
    {
        $this->appointment->update([
            'expires_at' => now(),
        ]);

        $result = $this->expirationService->expire($this->appointment);

        $this->assertTrue($result);

        $this->assertDatabaseHas('appointments', [
            'id' => $this->appointment->id,
            'status' => AppointmentStatus::EXPIRED->value,
            'expires_at' => null,
        ]);
    }

    public function test_manually_blocked_slot_remains_blocked_when_appointment_expires(): void
    {
        $slot = $this->appointment->appointmentSlot;

        $slot->update([
            'status' => AppointmentSlotStatus::BLOCKED,
        ]);

        $this->appointment->update([
            'expires_at' => now()->subSecond(),
        ]);

        $result = $this->expirationService->expire($this->appointment);

        $this->assertTrue($result);

        $this->assertSame(AppointmentSlotStatus::BLOCKED, $slot->fresh()->status);
    }

    public function test_expiring_appointment_does_not_affect_another_slot(): void
    {
        $slot = $this->appointment->appointmentSlot;
        $otherSlot = $this->appointment->appointmentSlot->replicate();

        $otherSlot->start_time = '11:30:00';
        $otherSlot->end_time = '12:00:00';
        $otherSlot->status = AppointmentSlotStatus::AVAILABLE;
        $otherSlot->save();
        
        $this->appointment->update([
            'expires_at' => now()->subSecond(),
        ]);

        $result = $this->expirationService->expire($this->appointment);

        $this->assertTrue($result);
        $this->assertSame(AppointmentSlotStatus::AVAILABLE, $otherSlot->fresh()->status);
    }

    public function test_failed_payment_remains_unchanged_when_appointment_expires(): void
    {
        $this->appointment->update([
            'status' => AppointmentStatus::AWAITING_PAYMENT,
            'payment_method' => PaymentMethod::ONLINE,
            'expires_at' => now()->subSecond(),
        ]);

        $payment = $this->appointment->payments()->create([
            'amount' => 1000,
            'currency' => 'DZD',
            'payment_method' => PaymentMethod::ONLINE,
            'status' => PaymentStatus::FAILED,
            'failed_at' => now()->subMinutes(5),
        ]);

        $result = $this->expirationService->expire($this->appointment);

        $this->assertTrue($result);

        $this->assertDatabaseHas('payments', [
            'id' => $payment->id,
            'status' => PaymentStatus::FAILED->value,
        ]);
    }

    public function test_refunded_payment_remains_unchanged_when_appointment_expires(): void
    {
        $this->appointment->update([
            'status' => AppointmentStatus::AWAITING_PAYMENT,
            'payment_method' => PaymentMethod::ONLINE,
            'expires_at' => now()->subSecond(),
        ]);

        $payment = $this->appointment->payments()->create([
            'amount' => 1000,
            'currency' => 'DZD',
            'payment_method' => PaymentMethod::ONLINE,
            'status' => PaymentStatus::REFUNDED,
            'refunded_at' => now()->subMinutes(5),
        ]);

        $result = $this->expirationService->expire($this->appointment);

        $this->assertTrue($result);

        $this->assertDatabaseHas('payments', [
            'id' => $payment->id,
            'status' => PaymentStatus::REFUNDED->value,
        ]);
    }
}
