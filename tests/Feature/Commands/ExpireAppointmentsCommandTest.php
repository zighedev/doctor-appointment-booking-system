<?php

namespace Tests\Feature\Commands;

use App\Enums\AppointmentStatus;
use App\Models\Appointment;
use Illuminate\Support\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ExpireAppointmentsCommandTest extends TestCase
{
    use RefreshDatabase;

    private Appointment $appointment;

    public function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow(Carbon::parse('2026-12-20 10:00:00', 'Africa/Algiers'));

        $this->appointment = Appointment::factory()->create([
            'status' => AppointmentStatus::PENDING,
            'expires_at' => now()->subMinute(),
        ]);

        $slot = $this->appointment->appointmentSlot;

        $slot->update([
            'slot_date' => '2026-12-20',
            'start_time' => '11:00:00',
            'end_time' => '11:30:00',
        ]);

        $slot->clinic->update([
            'is_active' => true,
            'timezone' => 'Africa/Algiers',
            'no_show_grace_period_minutes' => 15,
        ]);

        $slot->doctor->clinics()->syncWithoutDetaching([
            $slot->clinic_id => [
                'consultation_fee' => 1000,
                'is_active' => true,
            ],
        ]);
    }

    public function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }


    public function test_command_expires_pending_appointments_past_their_deadline(): void
    {
        $this->artisan('appointments:expire')
            ->assertExitCode(0);

        $this->assertDatabaseHas('appointments', [
            'id' => $this->appointment->id,
            'status' => AppointmentStatus::EXPIRED->value,
            'expires_at' => null,
        ]);
    }

    public function test_command_does_not_expire_pending_appointments_before_deadline(): void
    {
        $this->appointment->update([
            'expires_at' => now()->addMinutes(5),
        ]);

        $this->artisan('appointments:expire')
            ->assertExitCode(0);

        $this->assertDatabaseHas('appointments', [
            'id' => $this->appointment->id,
            'status' => AppointmentStatus::PENDING->value,
        ]);
    }

    public function test_command_expires_awaiting_payment_appointments_past_their_deadline(): void
    {
        $this->appointment->update([
            'status' => AppointmentStatus::AWAITING_PAYMENT,
        ]);

        $this->artisan('appointments:expire')
            ->assertExitCode(0);

        $this->assertDatabaseHas('appointments', [
            'id' => $this->appointment->id,
            'status' => AppointmentStatus::EXPIRED->value,
            'expires_at' => null,
        ]);
    }

    public function test_command_does_not_expire_confirmed_appointments(): void
    {
        $this->appointment->update([
            'status' => AppointmentStatus::CONFIRMED,
        ]);

        $this->artisan('appointments:expire')
            ->assertExitCode(0);

        $this->assertDatabaseHas('appointments', [
            'id' => $this->appointment->id,
            'status' => AppointmentStatus::CONFIRMED->value,
        ]);
    }

    public function test_command_ignores_appointments_without_expiration_date(): void
    {
        $this->appointment->update([
            'expires_at' => null,
        ]);

        $this->artisan('appointments:expire')
            ->assertExitCode(0);

        $this->assertDatabaseHas('appointments', [
            'id' => $this->appointment->id,
            'status' => AppointmentStatus::PENDING->value,
            'expires_at' => null,
        ]);
    }

    public function test_command_expires_multiple_eligible_appointments(): void
    {
        $secondAppointment = $this->appointment->replicate();
        $secondAppointment->status = AppointmentStatus::AWAITING_PAYMENT;
        $secondAppointment->save();

        $this->artisan('appointments:expire')
            ->assertExitCode(0);

        $this->assertDatabaseHas('appointments', [
            'id' => $this->appointment->id,
            'status' => AppointmentStatus::EXPIRED->value,
        ]);

        $this->assertDatabaseHas('appointments', [
            'id' => $secondAppointment->id,
            'status' => AppointmentStatus::EXPIRED->value,
        ]);
    }

    public function test_command_does_not_expire_cancelled_appointments(): void
    {
        $this->appointment->update([
            'status' => AppointmentStatus::CANCELLED,
        ]);

        $this->artisan('appointments:expire')
            ->assertExitCode(0);

        $this->assertDatabaseHas('appointments', [
            'id' => $this->appointment->id,
            'status' => AppointmentStatus::CANCELLED->value,
        ]);
    }

    public function test_command_does_not_expire_rejected_appointments(): void
    {
        $this->appointment->update([
            'status' => AppointmentStatus::REJECTED,
        ]);

        $this->artisan('appointments:expire')
            ->assertExitCode(0);

        $this->assertDatabaseHas('appointments', [
            'id' => $this->appointment->id,
            'status' => AppointmentStatus::REJECTED->value,
        ]);
    }

    public function test_command_displays_the_number_of_expired_appointments(): void
    {
        $this->artisan('appointments:expire')
            ->expectsOutput('Expired appointments: 1')
            ->assertExitCode(0);
    }
        

        
}
