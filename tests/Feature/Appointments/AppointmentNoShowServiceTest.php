<?php

namespace Tests\Feature\Appointments;

use App\Enums\AppointmentStatus;
use App\Enums\PaymentMethod;
use App\Enums\PaymentStatus;
use App\Models\Appointment;
use App\Services\AppointmentNoShowService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class AppointmentNoShowServiceTest extends TestCase
{
    use RefreshDatabase;

    private Appointment $appointment;
    private AppointmentNoShowService $noShowService;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow(
            Carbon::parse('2026-12-19 10:00:00', 'Africa/Algiers')
        );

        $this->noShowService = app(AppointmentNoShowService::class);

        $this->appointment = Appointment::factory()->create([
            'status' => AppointmentStatus::CONFIRMED,
        ]);

        $slot = $this->appointment->appointmentSlot;

        $slot->update([
            'slot_date' => '2026-12-19',
            'start_time' => '09:00:00',
            'end_time' => '09:30:00',
        ]);

        $clinic = $slot->clinic;

        $clinic->update([
            'is_active' => true,
            'timezone' => 'Africa/Algiers',
            'no_show_grace_period_minutes' => 15,
        ]);

        $slot->doctor->clinics()->syncWithoutDetaching([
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


    public function test_confirmed_appointment_is_marked_as_no_show_after_grace_period(): void
    {
        $result = $this->noShowService->markAsNoShow(
            $this->appointment
        );

        $this->assertTrue($result);

        $this->assertDatabaseHas('appointments', [
            'id' => $this->appointment->id,
            'status' => AppointmentStatus::NO_SHOW->value,
        ]);
    }

    public function test_appointment_is_not_marked_as_no_show_before_grace_period_ends(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-19 09:44:59', 'Africa/Algiers'));

        $result = $this->noShowService->markAsNoShow(
            $this->appointment
        );

        $this->assertFalse($result);
        $this->assertSame(AppointmentStatus::CONFIRMED, $this->appointment->fresh()->status);
    }

    public function test_appointment_is_marked_as_no_show_exactly_at_grace_period_deadline(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-19 09:45:00', 'Africa/Algiers'));

        $result = $this->noShowService->markAsNoShow(
            $this->appointment
        );

        $this->assertTrue($result);

        $this->assertSame(AppointmentStatus::NO_SHOW, $this->appointment->fresh()->status);
    }

    public function test_checked_in_appointment_is_not_marked_as_no_show(): void
    {
        $this->appointment->update([
            'status' => AppointmentStatus::CHECKED_IN,
        ]);

        $result = $this->noShowService->markAsNoShow(
            $this->appointment
        );

        $this->assertFalse($result);

        $this->assertSame(AppointmentStatus::CHECKED_IN, $this->appointment->fresh()->status);
    }

    public function test_in_progress_appointment_is_not_marked_as_no_show(): void
    {
        $this->appointment->update([
            'status' => AppointmentStatus::IN_PROGRESS,
        ]);

        $result = $this->noShowService->markAsNoShow(
            $this->appointment
        );

        $this->assertFalse($result);
        $this->assertSame(AppointmentStatus::IN_PROGRESS, $this->appointment->fresh()->status);
    }

    public function test_completed_appointment_is_not_marked_as_no_show(): void
    {
        $this->appointment->update([
            'status' => AppointmentStatus::COMPLETED,
        ]);

        $result = $this->noShowService->markAsNoShow(
            $this->appointment
        );

        $this->assertFalse($result);
        $this->assertSame(AppointmentStatus::COMPLETED, $this->appointment->fresh()->status);
    }

    public function test_cancelled_appointment_is_not_marked_as_no_show(): void
    {
        $this->appointment->update([
            'status' => AppointmentStatus::CANCELLED,
        ]);

        $result = $this->noShowService->markAsNoShow(
            $this->appointment
        );

        $this->assertFalse($result);
        $this->assertSame(AppointmentStatus::CANCELLED, $this->appointment->fresh()->status);
    }

    public function test_rejected_appointment_is_not_marked_as_no_show(): void
    {
        $this->appointment->update([
            'status' => AppointmentStatus::REJECTED,
        ]);

        $result = $this->noShowService->markAsNoShow(
            $this->appointment
        );

        $this->assertFalse($result);
        $this->assertSame(AppointmentStatus::REJECTED, $this->appointment->fresh()->status);
    }

    public function test_expired_appointment_is_not_marked_as_no_show(): void
    {
        $this->appointment->update([
            'status' => AppointmentStatus::EXPIRED,
        ]);

        $result = $this->noShowService->markAsNoShow(
            $this->appointment
        );

        $this->assertFalse($result);
        $this->assertSame(AppointmentStatus::EXPIRED, $this->appointment->fresh()->status);
    }

    public function test_no_show_appointment_is_not_processed_again(): void
    {
        $this->appointment->update([
            'status' => AppointmentStatus::NO_SHOW,
        ]);

        $result = $this->noShowService->markAsNoShow(
            $this->appointment
        );

        $this->assertFalse($result);
        $this->assertSame(AppointmentStatus::NO_SHOW, $this->appointment->fresh()->status);
    }

    public function test_custom_grace_period_is_respected(): void
    {
        $this->appointment->appointmentSlot->clinic->update([
            'no_show_grace_period_minutes' => 30,
        ]);

        Carbon::setTestNow(
            Carbon::parse('2026-12-19 09:59:59', 'Africa/Algiers')
        );

        $result = $this->noShowService->markAsNoShow(
            $this->appointment
        );

        $this->assertFalse($result);
        $this->assertSame(AppointmentStatus::CONFIRMED, $this->appointment->fresh()->status);
    }

    public function test_inactive_clinic_does_not_prevent_no_show_marking(): void
    {
        $clinic = $this->appointment->appointmentSlot->clinic;
        $clinic->is_active = false;
        $clinic->save();

        $result = $this->noShowService->markAsNoShow(
            $this->appointment
        );

        $this->assertTrue($result);
        $this->assertSame(AppointmentStatus::NO_SHOW, $this->appointment->fresh()->status);
    }

    public function test_marking_no_show_does_not_change_appointment_slot_status(): void
    {
        $slot = $this->appointment->appointmentSlot;
        $originalStatus = $slot->status;

        $this->noShowService->markAsNoShow($this->appointment);

        $this->assertSame($originalStatus, $slot->fresh()->status);
    }

    public function test_marking_no_show_does_not_change_payment_status(): void
    {
        $payment = $this->appointment->payments()->create([
            'amount' => 1000,
            'currency' => 'DZD',
            'status' => PaymentStatus::PENDING,
            'payment_method' => PaymentMethod::CARD,
        ]);

        $this->noShowService->markAsNoShow($this->appointment);

        $this->assertSame(PaymentStatus::PENDING, $payment->fresh()->status);
    }

    public function test_zero_grace_period_marks_no_show_at_appointment_end(): void
    {
        $this->appointment->appointmentSlot->clinic->update([
            'no_show_grace_period_minutes' => 0,
        ]);

        Carbon::setTestNow(
            Carbon::parse('2026-12-19 09:30:00', 'Africa/Algiers')
        );

        $result = $this->noShowService->markAsNoShow(
            $this->appointment
        );

        $this->assertTrue($result);
        $this->assertSame(AppointmentStatus::NO_SHOW, $this->appointment->fresh()->status);
    }
}
