<?php

namespace Tests\Feature\Commands;

use App\Enums\AppointmentStatus;
use App\Models\Appointment;
use Illuminate\Support\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class MarkAppointmentsAsNoShowCommandTest extends TestCase
{
    use RefreshDatabase;

    private Appointment $appointment;

    public function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow(Carbon::parse('2026-12-20 10:00:00', 'Africa/Algiers'));

        $this->appointment = Appointment::factory()->create([
            'status' => AppointmentStatus::CONFIRMED,
        ]);

        $slot = $this->appointment->appointmentSlot;

        $slot->update([
            'slot_date' => '2026-12-20',
            'start_time' => '09:00:00',
            'end_time' => '09:30:00',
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


    public function test_command_marks_eligible_appointments_as_no_show(): void
    {
        $this->artisan('appointments:mark-no-show')
            ->expectsOutput('Marked 1 appointments as no-show.')
            ->assertExitCode(0);

        $this->assertSame(AppointmentStatus::NO_SHOW, $this->appointment->fresh()->status);
    }

    public function test_command_does_not_mark_appointments_before_grace_period_ends(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-20 09:44:59', 'Africa/Algiers'));
        
        $this->artisan('appointments:mark-no-show')
            ->expectsOutput('Marked 0 appointments as no-show.')
            ->assertExitCode(0);

        $this->assertSame(AppointmentStatus::CONFIRMED, $this->appointment->fresh()->status);
    }

    public function test_command_ignores_cancelled_appointments(): void
    {
        $this->appointment->update([
            'status' => AppointmentStatus::CANCELLED,
        ]);

        $this->artisan('appointments:mark-no-show')
            ->expectsOutput('Marked 0 appointments as no-show.')
            ->assertExitCode(0);

        $this->assertSame(AppointmentStatus::CANCELLED, $this->appointment->fresh()->status);
    }

    public function test_command_marks_only_eligible_appointments(): void
    {
        $eligibleAppointment = $this->appointment;
        $ineligibleAppointment = Appointment::factory()->create([
            'status' => AppointmentStatus::CANCELLED,
        ]);

        $this->artisan('appointments:mark-no-show')
            ->expectsOutput('Marked 1 appointments as no-show.')
            ->assertExitCode(0);

        $this->assertSame(AppointmentStatus::NO_SHOW, $eligibleAppointment->fresh()->status);
        $this->assertSame(AppointmentStatus::CANCELLED, $ineligibleAppointment->fresh()->status);
    }

    public function test_command_processes_appointments_across_multiple_chunks(): void
    {
        for ($i = 0; $i < 101; $i++) {
            $appointment = Appointment::factory()->create([
                'status' => AppointmentStatus::CONFIRMED,
            ]);

            $slot = $appointment->appointmentSlot;

            $slot->update([
                'slot_date' => '2026-12-20',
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

        $this->artisan('appointments:mark-no-show')
            ->expectsOutput('Marked 102 appointments as no-show.')
            ->assertExitCode(0);

        $this->assertSame(
            102,
            Appointment::query()
                ->where('status', AppointmentStatus::NO_SHOW)
                ->count()
        );
    }
}
