<?php

namespace App\Http\Controllers\Api;

use App\Http\Requests\Appointment\RescheduleAppointmentRequest;

use App\Enums\PaymentMethod;
use App\Models\Appointment;
use App\Models\AppointmentSlot;
use App\Http\Controllers\Controller;
use App\Http\Requests\Appointment\CompleteAppointmentRequest;
use App\Http\Requests\Appointment\CheckInAppointmentRequest;
use App\Http\Requests\Appointment\ConfirmAppointmentRequest;
use App\Http\Requests\Appointment\CancelAppointmentRequest;
use App\Http\Requests\Appointment\RejectAppointmentRequest;
use App\Http\Requests\Appointment\StartAppointmentRequest;
use App\Http\Requests\Appointment\StoreAppointmentRequest;
use App\Http\Resources\Appointment\AppointmentListResource;
use App\Http\Resources\Appointment\AppointmentResource;
use App\Queries\Appointment\AppointmentQuery;
use App\Services\AppointmentReschedulingService;
use App\Services\AppointmentCancellationService;
use App\Services\AppointmentConfirmationService;
use App\Services\AppointmentCompletionService;
use App\Services\AppointmentCheckInService;
use App\Services\AppointmentStartService;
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

    public function cancel(
        CancelAppointmentRequest $request,
        Appointment $appointment,
        AppointmentCancellationService $cancellationService
    ): AppointmentResource {
        $appointment = $cancellationService->cancel(
            $appointment,
            $request->user(),
            $request->validated('cancellation_reason')
        );

        return new AppointmentResource($appointment->load($this->appointmentRelations()));
    }

    public function confirm(
        ConfirmAppointmentRequest $request,
        Appointment $appointment,
        AppointmentConfirmationService $confirmationService
    ): AppointmentResource {
        $appointment = $confirmationService->confirm($appointment);

        return new AppointmentResource($appointment->load($this->appointmentRelations()));
    }

    public function reject(
        RejectAppointmentRequest $request,
        Appointment $appointment,
        AppointmentConfirmationService $confirmationService
    ): AppointmentResource {
        $appointment = $confirmationService->reject(
            $appointment,
            $request->validated('rejection_reason')
        );

        return new AppointmentResource($appointment->load($this->appointmentRelations()));
    }

    public function checkIn(
        CheckInAppointmentRequest $request,
        Appointment $appointment,
        AppointmentCheckInService $service
    ): AppointmentResource {
        $appointment = $service->checkIn(
            $appointment,
            $request->user()
        );

        return new AppointmentResource($appointment->load($this->appointmentRelations()));
    }

    public function start(
        StartAppointmentRequest $request,
        Appointment $appointment,
        AppointmentStartService $service
    ): AppointmentResource {
        $appointment = $service->start(
            $appointment,
            $request->user()
        );

        return new AppointmentResource($appointment->load($this->appointmentRelations()));
    }

    public function complete(
        CompleteAppointmentRequest $request,
        Appointment $appointment,
        AppointmentCompletionService $service
    ): AppointmentResource {
        $appointment = $service->complete(
            $appointment,
            $request->user(),
            $request->validated('doctor_notes')
        );

        return new AppointmentResource($appointment->load($this->appointmentRelations()));
    }

    public function reschedule(
        RescheduleAppointmentRequest $request,
        Appointment $appointment,
        AppointmentReschedulingService $service
    ): AppointmentResource {
        $newSlot = AppointmentSlot::findOrFail($request->validated('new_slot_id'));

        $appointment = $service->reschedule(
            $appointment,
            $newSlot,
            $request->user(),
            $request->validated('reason')
        );

        return new AppointmentResource($appointment->load($this->appointmentRelations()));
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
