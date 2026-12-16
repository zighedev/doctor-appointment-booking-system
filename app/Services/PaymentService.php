<?php

namespace App\Services;

use App\Enums\AppointmentStatus;
use App\Enums\PaymentMethod;
use App\Enums\PaymentStatus;
use App\Models\Appointment;
use App\Models\AppointmentSlot;
use App\Models\Payment;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class PaymentService
{
    public function __construct(
        private DoctorClinicLockService $doctorClinicLockService
    ) {}


    public function createPayment(Appointment $appointment): Payment
    {
        return DB::transaction(function () use ($appointment) {

            // Read appointment and slot identifiers without locks.
            $appointmentReference = Appointment::query()
                ->select(['id', 'appointment_slot_id'])
                ->findOrFail($appointment->id);

            $slotReference = AppointmentSlot::query()
                ->select(['id', 'doctor_id', 'clinic_id'])
                ->findOrFail($appointmentReference->appointment_slot_id);

            // Lock doctor-clinic first.
            $this->doctorClinicLockService->lock(
                $slotReference->doctor_id,
                $slotReference->clinic_id
            );

            // Lock appointment.
            $appointment = Appointment::query()
                ->lockForUpdate()
                ->findOrFail($appointmentReference->id);

            // Validate appointment status.
            if ($appointment->status !== AppointmentStatus::AWAITING_PAYMENT) {
                throw ValidationException::withMessages([
                    'appointment' => 'The appointment is not awaiting payment.',
                ]);
            }

            if ((float) $appointment->consultation_fee <= 0) {
                throw ValidationException::withMessages([
                    'amount' => 'Payment is not required for this appointment.',
                ]);
            }

            if (! in_array($appointment->payment_method, [
                PaymentMethod::ONLINE,
                PaymentMethod::BANK_TRANSFER,
            ], true)) {
                throw ValidationException::withMessages([
                    'payment_method' => 'This payment method does not support remote payment.',
                ]);
            }

            if (! $appointment->expires_at || $appointment->expires_at->isPast()) {
                throw ValidationException::withMessages([
                    'appointment' => 'The payment period has expired.',
                ]);
            }

            // Lock existing payment attempts.
            $payments = $appointment->payments()
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            if ($payments->contains(
                fn (Payment $payment) => $payment->status === PaymentStatus::PAID
            )) {
                throw ValidationException::withMessages([
                    'payment' => 'This appointment has already been paid.',
                ]);
            }

            $pendingPayment = $payments->first(
                fn (Payment $payment) => $payment->status === PaymentStatus::PENDING
            );

            if ($pendingPayment) {
                return $pendingPayment;
            }

            // Create a new payment attempt.
            return $appointment->payments()->create([
                'amount' => $appointment->consultation_fee,
                'payment_method' => $appointment->payment_method,
                'status' => PaymentStatus::PENDING,
            ]);
        });
    }

    public function markAsPaid(Payment $payment): Payment
    {
        return DB::transaction(function () use ($payment) {

            // Read payment reference without acquiring a lock.
            $paymentReference = Payment::query()
                ->select(['id', 'appointment_id'])
                ->findOrFail($payment->id);

            // Read appointment reference without acquiring a lock.
            $appointmentReference = Appointment::query()
                ->select(['id', 'appointment_slot_id'])
                ->findOrFail($paymentReference->appointment_id);

            $slotReference = AppointmentSlot::query()
                ->select(['id', 'doctor_id', 'clinic_id'])
                ->findOrFail($appointmentReference->appointment_slot_id);

            // Lock doctor-clinic first.
            $this->doctorClinicLockService->lock(
                $slotReference->doctor_id,
                $slotReference->clinic_id
            );

            // Lock appointment.
            $appointment = Appointment::query()
                ->lockForUpdate()
                ->findOrFail($appointmentReference->id);

            // Lock payment after appointment.
            $payment = Payment::query()
                ->whereKey($paymentReference->id)
                ->lockForUpdate()
                ->firstOrFail();

            if ((int) $payment->appointment_id !== (int) $appointment->id) {
                throw ValidationException::withMessages([
                    'payment' => 'The payment appointment has changed. Please try again.',
                ]);
            }

            if ($payment->status !== PaymentStatus::PENDING) {
                throw ValidationException::withMessages([
                    'payment' => 'Only pending payments can be marked as paid.',
                ]);
            }

            if ($appointment->status !== AppointmentStatus::AWAITING_PAYMENT) {
                throw ValidationException::withMessages([
                    'appointment' => 'The appointment is not awaiting payment.',
                ]);
            }

            if (! $appointment->expires_at || $appointment->expires_at->isPast()) {
                throw ValidationException::withMessages([
                    'appointment' => 'The payment period has expired.',
                ]);
            }

            // Mark payment as paid.
            $payment->status = PaymentStatus::PAID;
            $payment->paid_at = now();
            $payment->save();

            // Confirm appointment.
            $appointment->status = AppointmentStatus::CONFIRMED;
            $appointment->confirmed_at = now();
            $appointment->expires_at = null;
            $appointment->save();

            return $payment->refresh();
        });
    }

    public function markAsFailed(Payment $payment): Payment
    {
        return DB::transaction(function () use ($payment) {

            $paymentReference = Payment::query()
                ->select(['id', 'appointment_id'])
                ->findOrFail($payment->id);

            $appointmentReference = Appointment::query()
                ->select(['id', 'appointment_slot_id'])
                ->findOrFail($paymentReference->appointment_id);

            $slotReference = AppointmentSlot::query()
                ->select(['id', 'doctor_id', 'clinic_id'])
                ->findOrFail($appointmentReference->appointment_slot_id);

            $this->doctorClinicLockService->lock(
                $slotReference->doctor_id,
                $slotReference->clinic_id
            );

            $appointment = Appointment::query()
                ->lockForUpdate()
                ->findOrFail($appointmentReference->id);

            $payment = Payment::query()
                ->whereKey($paymentReference->id)
                ->lockForUpdate()
                ->firstOrFail();

            if ((int) $payment->appointment_id !== (int) $appointment->id) {
                throw ValidationException::withMessages([
                    'payment' => 'The payment appointment has changed. Please try again.',
                ]);
            }

            if ($payment->status !== PaymentStatus::PENDING) {
                throw ValidationException::withMessages([
                    'payment' => 'Only pending payments can be marked as failed.',
                ]);
            }

            $payment->status = PaymentStatus::FAILED;
            $payment->failed_at = now();
            $payment->save();

            return $payment->refresh();
        });
    }

    public function cancel(Payment $payment): Payment
    {
        return DB::transaction(function () use ($payment) {

            $paymentReference = Payment::query()
                ->select(['id', 'appointment_id'])
                ->findOrFail($payment->id);

            $appointmentReference = Appointment::query()
                ->select(['id', 'appointment_slot_id'])
                ->findOrFail($paymentReference->appointment_id);

            $slotReference = AppointmentSlot::query()
                ->select(['id', 'doctor_id', 'clinic_id'])
                ->findOrFail($appointmentReference->appointment_slot_id);

            $this->doctorClinicLockService->lock(
                $slotReference->doctor_id,
                $slotReference->clinic_id
            );

            $appointment = Appointment::query()
                ->lockForUpdate()
                ->findOrFail($appointmentReference->id);

            $payment = Payment::query()
                ->whereKey($paymentReference->id)
                ->lockForUpdate()
                ->firstOrFail();

            if ((int) $payment->appointment_id !== (int) $appointment->id) {
                throw ValidationException::withMessages([
                    'payment' => 'The payment appointment has changed. Please try again.',
                ]);
            }

            if ($payment->status !== PaymentStatus::PENDING) {
                throw ValidationException::withMessages([
                    'payment' => 'Only pending payments can be cancelled.',
                ]);
            }

            $payment->status = PaymentStatus::CANCELLED;
            $payment->cancelled_at = now();
            $payment->save();

            return $payment->refresh();
        });
    }

    public function refund(Payment $payment): Payment
    {
        return DB::transaction(function () use ($payment) {

            $paymentReference = Payment::query()
                ->select(['id', 'appointment_id'])
                ->findOrFail($payment->id);

            $appointmentReference = Appointment::query()
                ->select(['id', 'appointment_slot_id'])
                ->findOrFail($paymentReference->appointment_id);

            $slotReference = AppointmentSlot::query()
                ->select(['id', 'doctor_id', 'clinic_id'])
                ->findOrFail($appointmentReference->appointment_slot_id);

            $this->doctorClinicLockService->lock(
                $slotReference->doctor_id,
                $slotReference->clinic_id
            );

            $appointment = Appointment::query()
                ->lockForUpdate()
                ->findOrFail($appointmentReference->id);

            $payment = Payment::query()
                ->whereKey($paymentReference->id)
                ->lockForUpdate()
                ->firstOrFail();

            if ((int) $payment->appointment_id !== (int) $appointment->id) {
                throw ValidationException::withMessages([
                    'payment' => 'The payment appointment has changed. Please try again.',
                ]);
            }

            if ($payment->status !== PaymentStatus::PAID) {
                throw ValidationException::withMessages([
                    'payment' => 'Only paid payments can be refunded.',
                ]);
            }

            $payment->status = PaymentStatus::REFUNDED;
            $payment->refunded_at = now();
            $payment->save();

            return $payment->refresh();
        });
    }
}