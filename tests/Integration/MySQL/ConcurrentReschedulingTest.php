<?php

namespace Tests\Integration\MySQL;

use App\Enums\AppointmentSlotStatus;
use App\Enums\AppointmentStatus;
use App\Enums\BookingConfirmationMode;
use App\Enums\PaymentMethod;
use App\Enums\PaymentPolicy;
use App\Models\Appointment;
use App\Models\AppointmentSlot;
use App\Models\Clinic;
use App\Models\Doctor;
use App\Models\Patient;
use App\Models\User;
use App\Services\BookingService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Process\Process;
use Tests\TestCase;

class ConcurrentReschedulingTest extends TestCase
{
    public function test_two_concurrent_reschedulings_cannot_reserve_the_same_slot(): void
    {
        Carbon::setTestNow('2026-12-16 10:00:00');

        $firstUser = User::factory()
            ->patient()
            ->create(['is_active' => true]);

        $firstPatient = Patient::factory()->create([
            'user_id' => $firstUser->id,
        ]);

        $secondUser = User::factory()
            ->patient()
            ->create(['is_active' => true]);

        $secondPatient = Patient::factory()->create([
            'user_id' => $secondUser->id,
        ]);

        $doctor = Doctor::factory()->create([
            'is_verified' => true,
            'is_accepting_appointments' => true,
        ]);

        $doctorUserId = $doctor->user_id;

        $clinic = Clinic::factory()->create([
            'is_active' => true,
            'booking_confirmation_mode' => BookingConfirmationMode::AUTO_CONFIRM,
            'payment_policy' => PaymentPolicy::PAY_AT_CLINIC,
            'payment_methods' => ['cash', 'card'],
            'timezone' => 'Africa/Algiers',
        ]);

        $doctor->clinics()->attach($clinic->id, [
            'consultation_fee' => 1000,
            'is_active' => true,
        ]);

        $oldSlot = AppointmentSlot::factory()->create([
            'doctor_id' => $doctor->id,
            'clinic_id' => $clinic->id,
            'slot_date' => '2026-12-17',
            'start_time' => '10:00:00',
            'end_time' => '10:30:00',
            'status' => AppointmentSlotStatus::AVAILABLE,
        ]);

        $secondOldSlot = AppointmentSlot::factory()->create([
            'doctor_id' => $doctor->id,
            'clinic_id' => $clinic->id,
            'slot_date' => '2026-12-17',
            'start_time' => '12:00:00',
            'end_time' => '12:30:00',
            'status' => AppointmentSlotStatus::AVAILABLE,
        ]);

        $targetSlot = AppointmentSlot::factory()->create([
            'doctor_id' => $doctor->id,
            'clinic_id' => $clinic->id,
            'slot_date' => '2026-12-17',
            'start_time' => '11:00:00',
            'end_time' => '11:30:00',
            'status' => AppointmentSlotStatus::AVAILABLE,
        ]);

        // Create the appointment that will be rescheduled.
        $appointment = app(BookingService::class)->createBooking(
            $firstUser,
            $oldSlot->id,
            PaymentMethod::CASH,
            'Initial appointment'
        );

        // Create the second appointment that will be rescheduled.
        $secondAppointment = app(BookingService::class)->createBooking(
            $secondUser,
            $secondOldSlot->id,
            PaymentMethod::CASH,
            'Second initial appointment'
        );

        $this->assertSame(
            AppointmentStatus::CONFIRMED->value,
            DB::table('appointments')
                ->where('id', $appointment->id)
                ->value('status')
        );

        $this->assertSame(
            AppointmentStatus::CONFIRMED->value,
            DB::table('appointments')
                ->where('id', $secondAppointment->id)
                ->value('status')
        );

        $directory = sys_get_temp_dir()
            . DIRECTORY_SEPARATOR
            . 'booking-reschedule-test-'
            . bin2hex(random_bytes(8));

        mkdir($directory);

        $readyFiles = [
            $directory . DIRECTORY_SEPARATOR . 'first-reschedule.ready',
            $directory . DIRECTORY_SEPARATOR . 'second-reschedule.ready',
        ];

        $goFile = $directory . DIRECTORY_SEPARATOR . 'go';

        $processes = [];

        try {
            // Worker 1: reschedule to the target slot.
            $processes[0] = new Process([
                PHP_BINARY,
                __DIR__ . '/Support/reschedule_worker.php',
                (string) $appointment->id,
                (string) $targetSlot->id,
                (string) $firstUser->id,
                $readyFiles[0],
                $goFile,
            ]);
            // Worker 2: reschedule to the same slot.
            $processes[1] = new Process([
                PHP_BINARY,
                __DIR__ . '/Support/reschedule_worker.php',
                (string) $secondAppointment->id,
                (string) $targetSlot->id,
                (string) $secondUser->id,
                $readyFiles[1],
                $goFile,
            ]);

            foreach ($processes as $process) {
                $process->start();
            }

            $timeout = microtime(true) + 30;

            while (! file_exists($readyFiles[0]) || ! file_exists($readyFiles[1])) {
                foreach ($processes as $process) {
                    if (! $process->isRunning() && ! $process->isSuccessful()) {
                        $this->fail(
                            $process->getErrorOutput() . $process->getOutput()
                        );
                    }
                }

                if (microtime(true) > $timeout) {
                    $this->fail('Workers did not become ready in time.');
                }

                usleep(10000);
            }

            // Release both workers.
            file_put_contents($goFile, 'go');

            foreach ($processes as $process) {
                $process->wait();

                $this->assertTrue(
                    $process->isSuccessful(),
                    $process->getErrorOutput() . $process->getOutput()
                );
            }

            $results = array_map(
                fn (Process $process) => json_decode(
                    $process->getOutput(),
                    true,
                    512,
                    JSON_THROW_ON_ERROR
                ),
                $processes
            );

            $statuses = array_column($results, 'status');

            $this->assertSame(1, count(array_filter(
                $statuses,
                fn ($status) => $status === 'success'
            )));

            $this->assertSame(1, count(array_filter(
                $statuses,
                fn ($status) => $status === 'rejected'
            )));

            // Exactly one active appointment must own the target slot.
            $this->assertSame(
                1,
                Appointment::where('appointment_slot_id', $targetSlot->id)
                    ->whereIn('status', [
                        AppointmentStatus::PENDING->value,
                        AppointmentStatus::AWAITING_PAYMENT->value,
                        AppointmentStatus::CONFIRMED->value,
                        AppointmentStatus::CHECKED_IN->value,
                        AppointmentStatus::IN_PROGRESS->value,
                    ])
                    ->count()
            );
        } finally {
            Carbon::setTestNow();

            foreach ($processes as $process) {
                if ($process->isRunning()) {
                    $process->stop();
                }
            }

            $appointmentIds = DB::table('appointments')
                ->whereIn('patient_id', [
                    $firstPatient->id,
                    $secondPatient->id,
                ])
                ->pluck('id');

            DB::table('appointment_reschedulings')
                ->whereIn('appointment_id', $appointmentIds)
                ->delete();

            DB::table('payments')
                ->whereIn('appointment_id', $appointmentIds)
                ->delete();

            DB::table('appointments')
                ->whereIn('id', $appointmentIds)
                ->delete();

            DB::table('clinic_doctor')
                ->where('doctor_id', $doctor->id)
                ->where('clinic_id', $clinic->id)
                ->delete();

            DB::table('appointment_slots')
                ->where('doctor_id', $doctor->id)
                ->where('clinic_id', $clinic->id)
                ->whereDate('slot_date', '2026-12-17')
                ->delete();

            $firstPatient->delete();
            $secondPatient->delete();
            $doctor->delete();
            $clinic->delete();

            User::whereIn('id', [
                $firstUser->id,
                $secondUser->id,
                $doctorUserId,
            ])->delete();

            foreach (glob($directory . DIRECTORY_SEPARATOR . '*') ?: [] as $file) {
                unlink($file);
            }

            rmdir($directory);
        }
    }
}
