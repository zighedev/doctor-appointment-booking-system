<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Doctor\StoreDoctorScheduleRequest;
use App\Http\Requests\Doctor\UpdateDoctorScheduleRequest;
use App\Http\Resources\Doctor\DoctorScheduleResource;
use App\Models\Clinic;
use App\Models\Doctor;
use App\Models\DoctorSchedule;
use App\Services\DoctorScheduleService;
use Illuminate\Http\Request;

class DoctorScheduleController extends Controller
{
    public function __construct(
        private DoctorScheduleService $scheduleService
    ) {}

    public function store(StoreDoctorScheduleRequest $request, Clinic $clinic)
    {
        $doctor = $request->user()->doctor;

        abort_unless($doctor->clinics()->whereKey($clinic->id)->exists(), 403);

        $schedule = $this->scheduleService->create($doctor, $clinic, $request->validated());

        return new DoctorScheduleResource($schedule);
    }

    public function update(UpdateDoctorScheduleRequest $request, DoctorSchedule $schedule)
    {
        abort_unless($schedule->doctor_id === $request->user()->doctor->id, 403);

        $schedule = $this->scheduleService->update($schedule, $request->validated());

        return new DoctorScheduleResource($schedule);
    }

    public function destroy(Request $request, DoctorSchedule $schedule)
    {
        abort_unless($schedule->doctor_id === $request->user()->doctor->id, 403);

        $this->scheduleService->deactivate($schedule);

        return response()->noContent();
    }

}