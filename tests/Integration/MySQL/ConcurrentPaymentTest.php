<?php

namespace Tests\Integration\MySQL;

use App\Enums\AppointmentSlotStatus;
use App\Enums\AppointmentStatus;
use App\Enums\PaymentMethod;
use App\Enums\PaymentStatus;
use App\Models\Appointment;
use App\Models\AppointmentSlot;
use App\Models\Clinic;
use App\Models\Doctor;
use App\Models\Patient;
use App\Models\Payment;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Process\Process;
use Tests\TestCase;

class ConcurrentPaymentTest extends TestCase
{
    public function test_only_one_concurrent_payment_confirmation_can_succeed(): void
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
            'timezone' => 'Africa/Algiers',
        ]);

        $doctor->clinics()->attach($clinic->id, [
            'consultation_fee' => 1500,
            'is_active' => true,
        ]);

        $slot = AppointmentSlot::factory()->create([
            'doctor_id' => $doctor->id,
            'clinic_id' => $clinic->id,
            'slot_date' => '2026-12-17',
            'start_time' => '10:00:00',
            'end_time' => '10:30:00',
            'status' => AppointmentSlotStatus::BOOKED,
        ]);

        $appointment = Appointment::factory()->create([
            'patient_id' => $patient->id,
            'appointment_slot_id' => $slot->id,
            'status' => AppointmentStatus::AWAITING_PAYMENT,
            'payment_method' => PaymentMethod::ONLINE,
            'consultation_fee' => 1500,
            'expires_at' => Carbon::parse('2026-12-16 10:15:00'),
        ]);

        $payment = $appointment->payments()->create([
            'amount' => 1500,
            'payment_method' => PaymentMethod::ONLINE,
            'status' => PaymentStatus::PENDING,
        ]);

        $directory = sys_get_temp_dir()
            . DIRECTORY_SEPARATOR
            . 'payment-test-'
            . bin2hex(random_bytes(8));

        mkdir($directory);

        $readyFiles = [
            $directory . DIRECTORY_SEPARATOR . 'worker1.ready',
            $directory . DIRECTORY_SEPARATOR . 'worker2.ready',
        ];

        $goFile = $directory . DIRECTORY_SEPARATOR . 'go';

        $workerScript = __DIR__ . '/Support/payment_worker.php';

        $processes = [];

        try {
            foreach ([0, 1] as $index) {
                $processes[$index] = new Process([
                    PHP_BINARY,
                    $workerScript,
                    (string) $payment->id,
                    $readyFiles[$index],
                    $goFile,
                ]);

                $processes[$index]->start();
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
                PaymentStatus::PAID->value,
                DB::table('payments')
                    ->where('id', $payment->id)
                    ->value('status')
            );

            $this->assertSame(
                AppointmentStatus::CONFIRMED->value,
                DB::table('appointments')
                    ->where('id', $appointment->id)
                    ->value('status')
            );

            $this->assertSame(
                1,
                DB::table('payments')
                    ->where('appointment_id', $appointment->id)
                    ->where('status', PaymentStatus::PAID->value)
                    ->count()
            );
        } finally {
            Carbon::setTestNow();

            foreach ($processes as $process) {
                if ($process->isRunning()) {
                    $process->stop();
                }
            }

            DB::table('appointment_reschedulings')
                ->where('appointment_id', $appointment->id)
                ->delete();

            DB::table('payments')
                ->where('appointment_id', $appointment->id)
                ->delete();

            DB::table('appointments')
                ->where('id', $appointment->id)
                ->delete();

            DB::table('clinic_doctor')
                ->where('doctor_id', $doctor->id)
                ->where('clinic_id', $clinic->id)
                ->delete();

            $slot->delete();

            $patient->delete();
            $doctor->delete();
            $clinic->delete();

            User::whereIn('id', [
                $user->id,
                $doctorUserId,
            ])->delete();

            foreach (glob($directory . DIRECTORY_SEPARATOR . '*') ?: [] as $file) {
                unlink($file);
            }

            rmdir($directory);
        }
    }
}
