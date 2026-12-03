<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Doctor\StoreScheduleExceptionRequest;
use App\Http\Requests\Doctor\UpdateScheduleExceptionRequest;
use App\Http\Resources\Doctor\ScheduleExceptionResource;
use App\Models\Clinic;
use App\Models\Doctor;
use App\Models\ScheduleException;
use App\Services\ScheduleExceptionService;
use Illuminate\Http\Request;

class ScheduleExceptionController extends Controller
{
    public function __construct(
        private ScheduleExceptionService $exceptionService
    ) {}

    public function store(StoreScheduleExceptionRequest $request, Clinic $clinic)
    {
        $doctor = $request->user()->doctor;

        abort_unless($doctor->clinics()->whereKey($clinic->id)->exists(), 403);

        $exception = $this->exceptionService->create($doctor, $clinic, $request->validated());

        return new ScheduleExceptionResource($exception);
    }

    public function update(UpdateScheduleExceptionRequest $request, ScheduleException $exception)
    {
        abort_unless($exception->doctor_id === $request->user()->doctor->id, 403);

        $exception = $this->exceptionService->update($exception, $request->validated());

        return new ScheduleExceptionResource($exception);
    }

    public function destroy(Request $request, ScheduleException $exception)
    {
        abort_unless($exception->doctor_id === $request->user()->doctor->id, 403);

        $this->exceptionService->delete($exception);

        return response()->noContent();
    }

}