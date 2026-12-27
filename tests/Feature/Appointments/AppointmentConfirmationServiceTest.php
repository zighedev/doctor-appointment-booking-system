<?php

namespace Tests\Feature\Appointments;

use App\Enums\PaymentMethod;
use App\Enums\PaymentStatus;
use App\Enums\AppointmentStatus;
use App\Enums\AppointmentSlotStatus;
use App\Models\Appointment;
use App\Models\DoctorSchedule;
use App\Services\AppointmentConfirmationService;
use App\Services\PaymentService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class AppointmentConfirmationServiceTest extends TestCase
{
    use RefreshDatabase;

    private Appointment $appointment;

    private AppointmentConfirmationService $confirmationService;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-12-10 10:00:00');

        $this->confirmationService = app(AppointmentConfirmationService::class);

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
        $clinic->save();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    // Confirm
    public function test_it_confirms_pending_appointment_with_clinic_payment(): void
    {
        $appointment = $this->confirmationService->confirm($this->appointment);

        $this->assertSame(AppointmentStatus::CONFIRMED, $appointment->status);
        $this->assertNotNull($appointment->confirmed_at);
        $this->assertNull($appointment->expires_at);
        $this->assertDatabaseCount('payments', 0);
    }

    public function test_it_moves_pending_appointment_to_awaiting_payment_for_online_payment(): void
    {
        $this->appointment->update([
            'payment_method' => PaymentMethod::ONLINE,
        ]);

        $appointment = $this->confirmationService->confirm($this->appointment);

        $this->assertSame(AppointmentStatus::AWAITING_PAYMENT, $appointment->status);
        $this->assertNull($appointment->confirmed_at);
        $this->assertEquals(now()->addMinutes(15), $appointment->expires_at);

        $this->assertDatabaseHas('payments', [
            'appointment_id' => $appointment->id,
            'amount' => 1000,
            'payment_method' => PaymentMethod::ONLINE->value,
            'status' => PaymentStatus::PENDING->value,
        ]);
    }

    public function test_it_creates_pending_payment_for_bank_transfer(): void
    {
        $this->appointment->update([
            'payment_method' => PaymentMethod::BANK_TRANSFER,
        ]);

        $appointment = $this->confirmationService->confirm($this->appointment);

        $this->assertSame(AppointmentStatus::AWAITING_PAYMENT, $appointment->status);
        $this->assertEquals(now()->addMinutes(15), $appointment->expires_at);

        $this->assertDatabaseHas('payments', [
            'appointment_id' => $appointment->id,
            'amount' => 1000,
            'payment_method' => PaymentMethod::BANK_TRANSFER->value,
            'status' => PaymentStatus::PENDING->value,
        ]);
    }

    public function test_it_confirms_free_appointment_without_creating_payment(): void
    {
        $this->appointment->update([
            'payment_method' => PaymentMethod::ONLINE,
            'consultation_fee' => 0,
        ]);

        $appointment = $this->confirmationService->confirm($this->appointment);

        $this->assertSame(AppointmentStatus::CONFIRMED, $appointment->status);
        $this->assertNotNull($appointment->confirmed_at);
        $this->assertNull($appointment->expires_at);
        $this->assertDatabaseCount('payments', 0);
    }

    public function test_it_confirms_pending_appointment_with_card_payment(): void
    {
        $this->appointment->update([
            'payment_method' => PaymentMethod::CARD,
        ]);

        $appointment = $this->confirmationService->confirm($this->appointment);

        $this->assertSame(AppointmentStatus::CONFIRMED, $appointment->status);
        $this->assertNotNull($appointment->confirmed_at);
        $this->assertNull($appointment->expires_at);
        $this->assertDatabaseCount('payments', 0);
    }

    public function test_it_cannot_confirm_appointment_when_clinic_is_inactive(): void
    {
        $clinic = $this->appointment->appointmentSlot->clinic;
        $clinic->is_active = false;
        $clinic->save();

        $this->expectException(ValidationException::class);

        $this->confirmationService->confirm($this->appointment);
    }

    public function test_it_cannot_confirm_expired_pending_appointment(): void
    {
        $this->appointment->update([
            'expires_at' => now()->subMinute(),
        ]);

        $this->expectException(ValidationException::class);

        $this->confirmationService->confirm($this->appointment);
    }

    public function test_it_cannot_confirm_an_already_confirmed_appointment(): void
    {
        $this->appointment->update([
            'status' => AppointmentStatus::CONFIRMED,
        ]);

        $this->expectException(ValidationException::class);

        $this->confirmationService->confirm($this->appointment);
    }

    public function test_confirmation_is_rolled_back_if_payment_creation_fails(): void
    {
         $this->appointment->update([
            'status' => AppointmentStatus::PENDING,
            'payment_method' => PaymentMethod::ONLINE,
            'consultation_fee' => 1500,
        ]);

        $this->mock(PaymentService::class)
            ->shouldReceive('createPayment')
            ->once()
            ->andThrow(new \RuntimeException('Payment creation failed.'));

        $this->confirmationService = app(AppointmentConfirmationService::class);

        try {
            $this->confirmationService->confirm($this->appointment);
            $this->fail('Expected payment creation to fail.');
        } catch (\RuntimeException $exception) {
            $this->assertSame('Payment creation failed.', $exception->getMessage());
        }

        $this->assertDatabaseHas('appointments', [
            'id' => $this->appointment->id,
            'status' => AppointmentStatus::PENDING->value,
        ]);
    }


    // Reject
    public function test_it_cannot_reject_a_confirmed_appointment(): void
    {
        $this->appointment->update([
            'status' => AppointmentStatus::CONFIRMED,
        ]);

        $this->expectException(ValidationException::class);

        $this->confirmationService->reject($this->appointment);
    }

    public function test_it_cannot_reject_an_expired_pending_appointment(): void
    {
        $this->appointment->update([
            'expires_at' => now()->subMinute(),
        ]);

        $this->expectException(ValidationException::class);

        $this->confirmationService->reject($this->appointment);
    }

    public function test_it_rejects_pending_appointment_and_saves_reason(): void
    {
        $reason = 'Doctor is unavailable.';

        $appointment = $this->confirmationService->reject(
            $this->appointment,
            $reason
        );

        $this->assertSame(AppointmentStatus::REJECTED, $appointment->status);
        $this->assertSame($reason, $appointment->rejection_reason);
        $this->assertNull($appointment->expires_at);

        $this->assertDatabaseHas('appointments', [
            'id' => $appointment->id,
            'status' => AppointmentStatus::REJECTED->value,
            'rejection_reason' => $reason,
            'expires_at' => null,
        ]);
    }

    public function test_it_syncs_slot_after_rejecting_appointment(): void
    {
        $slot = $this->appointment->appointmentSlot;

        $schedule = new DoctorSchedule([
            'day_of_week' => $slot->slot_date->dayOfWeekIso,
            'start_time' => $slot->start_time,
            'end_time' => $slot->end_time,
            'slot_duration_minutes' => 30,
            'is_active' => true,
        ]);

        $schedule->doctor()->associate($slot->doctor);
        $schedule->clinic()->associate($slot->clinic);
        $schedule->save();

        $slot->update([
            'status' => AppointmentSlotStatus::BOOKED,
        ]);

        $this->confirmationService->reject($this->appointment);

        $slot->refresh();

        $this->assertSame(
            AppointmentSlotStatus::AVAILABLE,
            $slot->status
        );
    }

    public function test_it_rejects_pending_appointment_without_reason(): void
    {
        $appointment = $this->confirmationService->reject($this->appointment);

        $this->assertSame(AppointmentStatus::REJECTED, $appointment->status);
        $this->assertNull($appointment->rejection_reason);
    }

    public function test_it_does_not_create_payment_when_rejecting_appointment(): void
    {
        $this->appointment->update([
            'payment_method' => PaymentMethod::ONLINE,
        ]);

        $this->confirmationService->reject($this->appointment);

        $this->assertDatabaseCount('payments', 0);
    }
}
