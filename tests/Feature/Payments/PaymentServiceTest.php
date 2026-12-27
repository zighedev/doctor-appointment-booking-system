<?php

namespace Tests\Feature\Payments;

use App\Enums\AppointmentStatus;
use App\Enums\PaymentMethod;
use App\Enums\PaymentStatus;
use App\Models\Appointment;
use App\Services\PaymentService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class PaymentServiceTest extends TestCase
{
    use RefreshDatabase;

    private PaymentService $service;
    private Appointment $appointment;

    protected function setUp(): void
    {
        parent::setUp();

        $this->service = app(PaymentService::class);

        $this->appointment = Appointment::factory()->create([
            'status' => AppointmentStatus::AWAITING_PAYMENT,
            'payment_method' => PaymentMethod::ONLINE,
            'consultation_fee' => 1500,
            'expires_at' => now()->addMinutes(15),
        ]);

        $slot = $this->appointment->appointmentSlot;

        $slot->doctor->clinics()->syncWithoutDetaching([
            $slot->clinic_id => [
                'consultation_fee' => 1500,
                'is_active' => true,
            ],
        ]);
    }

    // Create payment
    public function test_it_creates_a_pending_payment_for_an_appointment_awaiting_payment(): void
    {
        $payment = $this->service->createPayment($this->appointment);

        $this->assertDatabaseHas('payments', [
            'id' => $payment->id,
            'appointment_id' => $this->appointment->id,
            'amount' => 1500,
            'payment_method' => PaymentMethod::ONLINE->value,
            'status' => PaymentStatus::PENDING->value,
        ]);

        $this->assertSame(PaymentStatus::PENDING, $payment->status);
    }

    public function test_it_rejects_payment_creation_for_an_appointment_not_awaiting_payment(): void
    {
        $this->appointment->update([
            'status' => AppointmentStatus::PENDING,
        ]);

        $this->expectException(ValidationException::class);

        $this->service->createPayment($this->appointment);
    }

    public function test_it_rejects_payment_creation_for_a_free_appointment(): void
    {
        $this->appointment->update([
            'consultation_fee' => 0,
        ]);

        $this->expectException(ValidationException::class);

        $this->service->createPayment($this->appointment);
    }

    public function test_it_rejects_payment_creation_for_cash_payment_method(): void
    {
        $this->appointment->update([
            'payment_method' => PaymentMethod::CASH,
        ]);

        $this->expectException(ValidationException::class);

        $this->service->createPayment($this->appointment);
    }

    public function test_it_rejects_payment_creation_after_payment_expiration(): void
    {
        $this->appointment->update([
            'expires_at' => now()->subMinute(),
        ]);

        $this->expectException(ValidationException::class);

        $this->service->createPayment($this->appointment);
    }

    public function test_it_rejects_new_payment_when_appointment_is_already_paid(): void
    {
        $this->appointment->payments()->create([
            'amount' => 1500,
            'payment_method' => PaymentMethod::ONLINE,
            'status' => PaymentStatus::PAID,
            'paid_at' => now(),
        ]);

        $this->expectException(ValidationException::class);

        $this->service->createPayment($this->appointment);
    }

    public function test_it_returns_existing_pending_payment_instead_of_creating_another(): void
    {
        $existingPayment = $this->appointment->payments()->create([
            'amount' => 1500,
            'payment_method' => PaymentMethod::ONLINE,
            'status' => PaymentStatus::PENDING,
        ]);

        $payment = $this->service->createPayment($this->appointment);

        $this->assertSame($existingPayment->id, $payment->id);
        $this->assertDatabaseCount('payments', 1);
    }

    public function test_it_creates_a_new_payment_after_previous_attempt_failed(): void
    {
        $failedPayment = $this->appointment->payments()->create([
            'amount' => 1500,
            'payment_method' => PaymentMethod::ONLINE,
            'status' => PaymentStatus::FAILED,
            'failed_at' => now(),
        ]);

        $payment = $this->service->createPayment($this->appointment);

        $this->assertNotSame($failedPayment->id, $payment->id);
        $this->assertSame(PaymentStatus::PENDING, $payment->status);
        $this->assertDatabaseCount('payments', 2);
    }

    public function test_it_creates_a_new_payment_after_previous_attempt_was_cancelled(): void
    {
        $cancelledPayment = $this->appointment->payments()->create([
            'amount' => 1500,
            'payment_method' => PaymentMethod::ONLINE,
            'status' => PaymentStatus::CANCELLED,
            'cancelled_at' => now(),
        ]);

        $payment = $this->service->createPayment($this->appointment);

        $this->assertNotSame($cancelledPayment->id, $payment->id);
        $this->assertSame(PaymentStatus::PENDING, $payment->status);
        $this->assertDatabaseCount('payments', 2);
    }


    // Mark as paid
    public function test_it_marks_pending_payment_as_paid(): void
    {
        $payment = $this->appointment->payments()->create([
            'amount' => 1500,
            'payment_method' => PaymentMethod::ONLINE,
            'status' => PaymentStatus::PENDING,
        ]);

        $result = $this->service->markAsPaid($payment);

        $this->assertSame(PaymentStatus::PAID, $result->status);
        $this->assertNotNull($result->paid_at);
    }

    public function test_it_confirms_appointment_when_payment_is_marked_as_paid(): void
    {
        $payment = $this->appointment->payments()->create([
            'amount' => 1500,
            'payment_method' => PaymentMethod::ONLINE,
            'status' => PaymentStatus::PENDING,
        ]);

        $this->service->markAsPaid($payment);

        $this->appointment->refresh();

        $this->assertSame(AppointmentStatus::CONFIRMED, $this->appointment->status);
        $this->assertNotNull($this->appointment->confirmed_at);
        $this->assertNull($this->appointment->expires_at);
    }

    public function test_it_rejects_marking_an_already_paid_payment_as_paid(): void
    {
        $payment = $this->appointment->payments()->create([
            'amount' => 1500,
            'payment_method' => PaymentMethod::ONLINE,
            'status' => PaymentStatus::PAID,
            'paid_at' => now(),
        ]);

        $this->expectException(ValidationException::class);

        $this->service->markAsPaid($payment);
    }

    public function test_it_rejects_marking_payment_as_paid_after_expiration(): void
    {
        $this->appointment->update([
            'expires_at' => now()->subMinute(),
        ]);

        $payment = $this->appointment->payments()->create([
            'amount' => 1500,
            'payment_method' => PaymentMethod::ONLINE,
            'status' => PaymentStatus::PENDING,
        ]);

        $this->expectException(ValidationException::class);

        $this->service->markAsPaid($payment);
    }

    public function test_it_rejects_marking_payment_as_paid_when_appointment_is_not_awaiting_payment(): void
    {
        $this->appointment->update([
            'status' => AppointmentStatus::CONFIRMED,
        ]);

        $payment = $this->appointment->payments()->create([
            'amount' => 1500,
            'payment_method' => PaymentMethod::ONLINE,
            'status' => PaymentStatus::PENDING,
        ]);

        $this->expectException(ValidationException::class);

        $this->service->markAsPaid($payment);
    }


    // Mark as failed
    public function test_it_marks_pending_payment_as_failed(): void
    {
        $payment = $this->appointment->payments()->create([
            'amount' => 1500,
            'payment_method' => PaymentMethod::ONLINE,
            'status' => PaymentStatus::PENDING,
        ]);

        $result = $this->service->markAsFailed($payment);

        $this->assertSame(PaymentStatus::FAILED, $result->status);
        $this->assertNotNull($result->failed_at);

        $this->appointment->refresh();

        $this->assertSame(AppointmentStatus::AWAITING_PAYMENT, $this->appointment->status);
    }

    public function test_it_rejects_marking_an_already_failed_payment_as_failed(): void
    {
        $payment = $this->appointment->payments()->create([
            'amount' => 1500,
            'payment_method' => PaymentMethod::ONLINE,
            'status' => PaymentStatus::FAILED,
            'failed_at' => now(),
        ]);

        $this->expectException(ValidationException::class);

        $this->service->markAsFailed($payment);
    }


    // Cancel
    public function test_it_cancels_pending_payment_without_cancelling_appointment(): void
    {
        $payment = $this->appointment->payments()->create([
            'amount' => 1500,
            'payment_method' => PaymentMethod::ONLINE,
            'status' => PaymentStatus::PENDING,
        ]);

        $result = $this->service->cancel($payment);

        $this->assertSame(PaymentStatus::CANCELLED, $result->status);
        $this->assertNotNull($result->cancelled_at);

        $this->appointment->refresh();

        $this->assertSame(AppointmentStatus::AWAITING_PAYMENT, $this->appointment->status);
    }

    public function test_it_rejects_cancelling_an_already_cancelled_payment(): void
    {
        $payment = $this->appointment->payments()->create([
            'amount' => 1500,
            'payment_method' => PaymentMethod::ONLINE,
            'status' => PaymentStatus::CANCELLED,
            'cancelled_at' => now(),
        ]);

        $this->expectException(ValidationException::class);

        $this->service->cancel($payment);
    }


    // Refund
    public function test_it_refunds_a_paid_payment(): void
    {
        $payment = $this->appointment->payments()->create([
            'amount' => 1500,
            'payment_method' => PaymentMethod::ONLINE,
            'status' => PaymentStatus::PAID,
            'paid_at' => now(),
        ]);

        $result = $this->service->refund($payment);

        $this->assertSame(PaymentStatus::REFUNDED, $result->status);
        $this->assertNotNull($result->refunded_at);
    }

    public function test_it_rejects_refunding_a_pending_payment(): void
    {
        $payment = $this->appointment->payments()->create([
            'amount' => 1500,
            'payment_method' => PaymentMethod::ONLINE,
            'status' => PaymentStatus::PENDING,
        ]);

        $this->expectException(ValidationException::class);

        $this->service->refund($payment);
    }

    public function test_it_rejects_refunding_an_already_refunded_payment(): void
    {
        $payment = $this->appointment->payments()->create([
            'amount' => 1500,
            'payment_method' => PaymentMethod::ONLINE,
            'status' => PaymentStatus::REFUNDED,
            'paid_at' => now()->subDay(),
            'refunded_at' => now(),
        ]);

        $this->expectException(ValidationException::class);

        $this->service->refund($payment);
    }
}
