<?php

namespace Tests\Integration\MySQL;

use App\Enums\AppointmentSlotStatus;
use App\Enums\AppointmentStatus;
use App\Enums\BookingConfirmationMode;
use App\Enums\PaymentPolicy;
use App\Models\Appointment;
use App\Models\AppointmentSlot;
use App\Models\Clinic;
use App\Models\Doctor;
use App\Models\Patient;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Process\Process;
use Tests\TestCase;

class ConcurrentBookingTest extends TestCase
{
    public function test_only_one_concurrent_booking_can_reserve_the_same_slot(): void
    {
        Carbon::setTestNow('2026-12-16 10:00:00');

        $user = User::factory()
            ->patient()
            ->create(['is_active' => true]);

        $patient = Patient::factory()->create([
            'user_id' => $user->id,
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

        $slot = AppointmentSlot::factory()->create([
            'doctor_id' => $doctor->id,
            'clinic_id' => $clinic->id,
            'slot_date' => '2026-12-17',
            'start_time' => '10:00:00',
            'end_time' => '10:30:00',
            'status' => AppointmentSlotStatus::AVAILABLE,
        ]);

        $directory = sys_get_temp_dir()
            . DIRECTORY_SEPARATOR
            . 'booking-test-'
            . bin2hex(random_bytes(8));

        mkdir($directory);

        $readyFiles = [
            $directory . DIRECTORY_SEPARATOR . 'worker1.ready',
            $directory . DIRECTORY_SEPARATOR . 'worker2.ready',
        ];

        $goFile = $directory . DIRECTORY_SEPARATOR . 'go';

        $workerScript = __DIR__ . '/Support/booking_worker.php';

        $processes = [];

        try {
            foreach ([0, 1] as $index) {
                $processes[$index] = new Process([
                    PHP_BINARY,
                    $workerScript,
                    (string) $user->id,
                    (string) $slot->id,
                    $readyFiles[$index],
                    $goFile,
                ]);

                $processes[$index]->start();
            }

            $timeout = microtime(true) + 30;

            while (! file_exists($readyFiles[0]) || ! file_exists($readyFiles[1])) {
                foreach ($processes as $process) {
                    if (! $process->isRunning() && ! $process->isSuccessful()) {
                        $this->fail($process->getErrorOutput() . $process->getOutput());
                    }
                }

                if (microtime(true) > $timeout) {
                    $this->fail('Workers did not become ready in time.');
                }

                usleep(10000);
            }

            // Release both workers at the same time.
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

            $this->assertSame(
                1,
                Appointment::where('appointment_slot_id', $slot->id)
                    ->whereIn('status', [
                        AppointmentStatus::PENDING,
                        AppointmentStatus::AWAITING_PAYMENT,
                        AppointmentStatus::CONFIRMED,
                        AppointmentStatus::CHECKED_IN,
                        AppointmentStatus::IN_PROGRESS,
                    ])
                    ->count()
            );

            $this->assertSame(
                AppointmentSlotStatus::BOOKED->value,
                DB::table('appointment_slots')
                    ->where('id', $slot->id)
                    ->value('status')
            );
        } finally {
            Carbon::setTestNow();

            foreach ($processes as $process) {
                if ($process->isRunning()) {
                    $process->stop();
                }
            }

            // Find appointments created by this test.
            $appointmentIds = DB::table('appointments')
                ->where('appointment_slot_id', $slot->id)
                ->where('patient_id', $patient->id)
                ->pluck('id');

            // Delete dependent records first.
            DB::table('appointment_reschedulings')
                ->whereIn('appointment_id', $appointmentIds)
                ->delete();

            DB::table('payments')
                ->whereIn('appointment_id', $appointmentIds)
                ->delete();

            DB::table('appointments')
                ->whereIn('id', $appointmentIds)
                ->delete();

            // Delete the doctor-clinic association.
            DB::table('clinic_doctor')
                ->where('doctor_id', $doctor->id)
                ->where('clinic_id', $clinic->id)
                ->delete();

            // Delete the appointment slot.
            $slot->delete();

            // Delete profiles before their users.
            $patient->delete();
            $doctor->delete();

            // Delete clinic and users.
            $clinic->delete();

            User::whereIn('id', [
                $user->id,
                $doctorUserId,
            ])->delete();

            // Remove temporary synchronization files.
            foreach (glob($directory . DIRECTORY_SEPARATOR . '*') ?: [] as $file) {
                unlink($file);
            }

            rmdir($directory);
        }
    }
}
