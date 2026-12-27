<?php

namespace App\Http\Controllers\Api;

use App\Enums\PaymentMethod;
use App\Models\Appointment;
use App\Http\Controllers\Controller;
use App\Http\Requests\Appointment\StoreAppointmentRequest;
use App\Http\Resources\Appointment\AppointmentListResource;
use App\Http\Resources\Appointment\AppointmentResource;
use App\Queries\Appointment\AppointmentQuery;
use App\Services\BookingService;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

class AppointmentController extends Controller
{
    public function index(Request $request, AppointmentQuery $appointmentQuery): AnonymousResourceCollection
    {
        Gate::authorize('viewAny', Appointment::class);

        return AppointmentListResource::collection(
            $appointmentQuery->forUser($request->user())
                ->with($this->appointmentListRelations())
                ->latest()
                ->paginate(15)
        );
    }

    public function show(Appointment $appointment): AppointmentResource
    {
        Gate::authorize('view', $appointment);

        return new AppointmentResource($appointment->load($this->appointmentRelations()));
    }

    public function store(StoreAppointmentRequest $request, BookingService $bookingService): JsonResponse
    {
        $validated = $request->validated();

        $appointment = $bookingService->createBooking(
            $request->user(),
            (int) $validated['slot_id'],
            PaymentMethod::from($validated['payment_method']),
            $validated['patient_notes'] ?? null,
            isset($validated['patient_id']) ? (int) $validated['patient_id'] : null,
        );

        return (new AppointmentResource(
            $appointment->load($this->appointmentRelations())
        ))->response()->setStatusCode(201);
    }


    private function appointmentRelations(): array
    {
        return [
            'patient.user',
            'appointmentSlot.doctor.user',
            'appointmentSlot.clinic',
            'bookedBy',
            'cancelledBy',
            'checkedInBy',
            'payments',
            'reschedulings.oldSlot',
            'reschedulings.newSlot',
            'reschedulings.changedBy',
            'review',
        ];
    }

    private function appointmentListRelations(): array
    {
        return [
            'patient.user',
            'appointmentSlot.doctor.user',
            'appointmentSlot.clinic',
        ];
    }
}
