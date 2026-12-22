<?php

namespace App\Console\Commands;

use App\Enums\AppointmentStatus;
use App\Models\Appointment;
use App\Services\AppointmentNoShowService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('appointments:mark-no-show')]
#[Description('Mark eligible confirmed appointments as no-show')]
class MarkAppointmentsAsNoShowCommand extends Command
{
    /**
     * Execute the console command.
     */
    public function handle(AppointmentNoShowService $noShowService): int
    {
        $markedCount = 0;

        Appointment::query()
            ->where('status', AppointmentStatus::CONFIRMED)
            ->select('id')
            ->chunkById(100, function ($appointments) use ($noShowService, &$markedCount) {
                foreach ($appointments as $appointment) {
                    if ($noShowService->markAsNoShow($appointment)) {
                        $markedCount++;
                    }
                }
            });

        $this->info("Marked {$markedCount} appointments as no-show.");

        return self::SUCCESS;
    }
}
