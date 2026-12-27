<?php

namespace Tests\Feature\Clinics;

use App\Models\Doctor;
use App\Models\Clinic;
use App\Services\DoctorClinicLockService;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class DoctorClinicLockServiceTest extends TestCase
{
	use DatabaseMigrations;
	
    public function test_it_requires_an_active_database_transaction(): void
    {
        $service = app(DoctorClinicLockService::class);

        $this->expectException(\LogicException::class);

        $service->lock(1, 1);
    }

    public function test_it_can_lock_an_existing_doctor_clinic_inside_a_transaction(): void
	{
	    $doctor = Doctor::factory()->create();
	    $clinic = Clinic::factory()->create();

	    $doctor->clinics()->attach($clinic->id, [
	        'consultation_fee' => 1000,
	        'is_active' => true,
	    ]);

	    $service = app(DoctorClinicLockService::class);

	    DB::transaction(function () use ($service, $doctor, $clinic) {
	        $service->lock($doctor->id, $clinic->id);

	        $this->assertTrue(DB::transactionLevel() > 0);
	    });
	}
}
