<?php

namespace App\Console\Commands;

use App\Enums\AppointmentStatus;
use App\Models\Appointment;
use App\Services\AppointmentExpirationService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('appointments:expire')]
#[Description('Expire appointments whose deadlines have passed')]
class ExpireAppointmentsCommand extends Command
{
    /**
     * Execute the console command.
     */
    public function handle(AppointmentExpirationService $expirationService): int
    {
        $expiredCount = 0;

        Appointment::query()
            ->whereIn('status', [
                AppointmentStatus::PENDING,
                AppointmentStatus::AWAITING_PAYMENT,
            ])
            ->whereNotNull('expires_at')
            ->where('expires_at', '<=', now())
            ->chunkById(100, function ($appointments) use ($expirationService, &$expiredCount) {
                foreach ($appointments as $appointment) {
                    if ($expirationService->expire($appointment)) {
                        $expiredCount++;
                    }
                }
            });

        $this->info("Expired appointments: {$expiredCount}");

        return self::SUCCESS;
    }
}
