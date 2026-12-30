<?php

namespace Tests\Feature\Appointments;

use App\Enums\PaymentStatus;
use App\Models\Appointment;
use App\Models\AppointmentSlot;
use App\Models\AppointmentRescheduling;
use App\Models\Doctor;
use App\Models\Patient;
use App\Models\Payment;
use App\Models\Review;
use App\Models\User;
use App\Http\Resources\Appointment\AppointmentListResource;
use App\Http\Resources\Appointment\AppointmentResource;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AppointmentResourceTest extends TestCase
{
    use RefreshDatabase;

    private User $patientUser;
    private User $doctorUser;
    private User $receptionistUser;
    private User $adminUser;
    private Doctor $doctor;
    private Patient $patient;

    protected function setUp(): void
    {
        parent::setUp();

        $this->patientUser = User::factory()->patient()->create([
            'is_active' => true,
        ]);

        $this->doctorUser = User::factory()->doctor()->create([
            'is_active' => true,
        ]);

        $this->receptionistUser = User::factory()->receptionist()->create([
            'is_active' => true,
        ]);

        $this->adminUser = User::factory()->admin()->create([
            'is_active' => true,
        ]);

        $this->doctor = Doctor::factory()->create([
            'user_id' => $this->doctorUser->id,
        ]);

        $this->patient = Patient::factory()->create([
            'user_id' => $this->patientUser->id,
        ]);
    }


    public function test_resource_returns_basic_appointment_fields(): void
    {
        $appointment = Appointment::factory()->create();

        $data = (new AppointmentResource($appointment))->resolve();

        $this->assertSame($appointment->id, $data['id']);
        $this->assertSame($appointment->status->value, $data['status']);
        $this->assertSame($appointment->payment_method->value, $data['payment_method']);
        $this->assertSame($appointment->consultation_fee, $data['consultation_fee']);
    }

    public function test_patient_can_view_own_reason_and_patient_notes(): void
    {
        $appointment = Appointment::factory()->create([
            'patient_id' => $this->patient->id,
            'reason' => 'Headache',
            'patient_notes' => 'Pain for two days',
        ]);

        $request = request();
        $request->setUserResolver(fn () => $this->patientUser);

        $data = (new AppointmentResource($appointment->load('patient')))->resolve($request);

        $this->assertSame('Headache', $data['reason']);
        $this->assertSame('Pain for two days', $data['patient_notes']);
    }

    public function test_patient_cannot_view_another_patient_reason_and_notes(): void
    {
        $anotherPatientUser = User::factory()->patient()->create();
        $anotherPatient = Patient::factory()->create([
            'user_id' => $anotherPatientUser->id,
        ]);

        $appointment = Appointment::factory()->create([
            'patient_id' => $anotherPatient->id,
            'reason' => 'Headache',
            'patient_notes' => 'Pain for two days',
        ]);

        $request = request();
        $request->setUserResolver(fn () => $this->patientUser);

        $data = (new AppointmentResource($appointment->load('patient')))->resolve($request);

        $this->assertArrayNotHasKey('reason', $data);
        $this->assertArrayNotHasKey('patient_notes', $data);
    }

    public function test_patient_cannot_view_doctor_notes(): void
    {
        $appointment = Appointment::factory()->create([
            'patient_id' => $this->patient->id,
            'doctor_notes' => 'Confidential medical notes',
        ]);

        $request = request();
        $request->setUserResolver(fn () => $this->patientUser);

        $data = (new AppointmentResource($appointment))->resolve($request);

        $this->assertArrayNotHasKey('doctor_notes', $data);
    }

    public function test_assigned_doctor_can_view_appointment_notes(): void
    {
        $slot = AppointmentSlot::factory()->create([
            'doctor_id' => $this->doctor->id,
        ]);

        $appointment = Appointment::factory()->create([
            'appointment_slot_id' => $slot->id,
            'reason' => 'Headache',
            'patient_notes' => 'Pain for two days',
            'doctor_notes' => 'Needs further examination',
        ]);

        $request = request();
        $request->setUserResolver(fn () => $this->doctorUser);

        $data = (new AppointmentResource($appointment->load('appointmentSlot.doctor')))->resolve($request);

        $this->assertSame('Headache', $data['reason']);
        $this->assertSame('Pain for two days', $data['patient_notes']);
        $this->assertSame('Needs further examination', $data['doctor_notes']);
    }

    public function test_doctor_cannot_view_another_doctor_appointment_notes(): void
    {
        $anotherDoctorUser = User::factory()->doctor()->create();
        $anotherDoctor = Doctor::factory()->create([
            'user_id' => $anotherDoctorUser->id,
        ]);

        $slot = AppointmentSlot::factory()->create([
            'doctor_id' => $anotherDoctor->id,
        ]);

        $appointment = Appointment::factory()->create([
            'appointment_slot_id' => $slot->id,
            'reason' => 'Headache',
            'patient_notes' => 'Pain for two days',
            'doctor_notes' => 'Needs further examination',
        ]);

        $request = request();
        $request->setUserResolver(fn () => $this->doctorUser);

        $data = (new AppointmentResource($appointment->load('appointmentSlot.doctor')))->resolve($request);

        $this->assertArrayNotHasKey('reason', $data);
        $this->assertArrayNotHasKey('patient_notes', $data);
        $this->assertArrayNotHasKey('doctor_notes', $data);
    }

    public function test_receptionist_cannot_view_appointment_notes(): void
    {
        $appointment = Appointment::factory()->create([
            'reason' => 'Headache',
            'patient_notes' => 'Pain for two days',
            'doctor_notes' => 'Needs further examination',
        ]);

        $request = request();
        $request->setUserResolver(fn () => $this->receptionistUser);

        $data = (new AppointmentResource($appointment))->resolve($request);

        $this->assertArrayNotHasKey('reason', $data);
        $this->assertArrayNotHasKey('patient_notes', $data);
        $this->assertArrayNotHasKey('doctor_notes', $data);
    }

    public function test_admin_can_view_all_appointment_notes(): void
    {
        $appointment = Appointment::factory()->create([
            'reason' => 'Headache',
            'patient_notes' => 'Pain for two days',
            'doctor_notes' => 'Needs further examination',
        ]);

        $request = request();
        $request->setUserResolver(fn () => $this->adminUser);

        $data = (new AppointmentResource($appointment))->resolve($request);

        $this->assertSame('Headache', $data['reason']);
        $this->assertSame('Pain for two days', $data['patient_notes']);
        $this->assertSame('Needs further examination', $data['doctor_notes']);
    }

    public function test_admin_can_view_cancellation_and_rejection_reasons(): void
    {
        $appointment = Appointment::factory()->create([
            'cancellation_reason' => 'Patient requested cancellation',
            'rejection_reason' => 'Doctor unavailable',
        ]);

        $request = request();
        $request->setUserResolver(fn () => $this->adminUser);

        $data = (new AppointmentResource($appointment))->resolve($request);

        $this->assertSame('Patient requested cancellation', $data['cancellation_reason']);
        $this->assertSame('Doctor unavailable', $data['rejection_reason']);
    }

    public function test_patient_can_view_own_cancellation_and_rejection_reasons(): void
    {
        $appointment = Appointment::factory()->create([
            'patient_id' => $this->patient->id,
            'cancellation_reason' => 'Patient requested cancellation',
            'rejection_reason' => 'Doctor unavailable',
        ]);

        $request = request();
        $request->setUserResolver(fn () => $this->patientUser);

        $data = (new AppointmentResource($appointment->load('patient')))->resolve($request);

        $this->assertSame('Patient requested cancellation', $data['cancellation_reason']);
        $this->assertSame('Doctor unavailable', $data['rejection_reason']);
    }

    public function test_receptionist_cannot_view_cancellation_and_rejection_reasons(): void
    {
        $appointment = Appointment::factory()->create([
            'cancellation_reason' => 'Patient requested cancellation',
            'rejection_reason' => 'Doctor unavailable',
        ]);

        $request = request();
        $request->setUserResolver(fn () => $this->receptionistUser);

        $data = (new AppointmentResource($appointment))->resolve($request);

        $this->assertArrayNotHasKey('cancellation_reason', $data);
        $this->assertArrayNotHasKey('rejection_reason', $data);
    }

    public function test_assigned_doctor_can_view_cancellation_and_rejection_reasons(): void
    {
        $slot = AppointmentSlot::factory()->create([
            'doctor_id' => $this->doctor->id,
        ]);

        $appointment = Appointment::factory()->create([
            'appointment_slot_id' => $slot->id,
            'cancellation_reason' => 'Patient requested cancellation',
            'rejection_reason' => 'Doctor unavailable',
        ]);

        $request = request();
        $request->setUserResolver(fn () => $this->doctorUser);

        $data = (new AppointmentResource($appointment->load('appointmentSlot.doctor')))->resolve($request);

        $this->assertSame('Patient requested cancellation', $data['cancellation_reason']);
        $this->assertSame('Doctor unavailable', $data['rejection_reason']);
    }

    public function test_doctor_cannot_view_appointment_payments(): void
    {
        $appointment = Appointment::factory()->create();

        $request = request();
        $request->setUserResolver(fn () => $this->doctorUser);

        $data = (new AppointmentResource($appointment->load('payments')))->resolve($request);

        $this->assertArrayNotHasKey('payments', $data);
    }

    public function test_patient_can_view_own_appointment_payments(): void
    {
        $appointment = Appointment::factory()->create([
            'patient_id' => $this->patient->id,
        ]);

        $request = request();
        $request->setUserResolver(fn () => $this->patientUser);

        $data = (new AppointmentResource($appointment->load('patient', 'payments')))->resolve($request);

        $this->assertArrayHasKey('payments', $data);
        $this->assertIsArray($data['payments']);
    }

    public function test_admin_can_view_appointment_payments(): void
    {
        $appointment = Appointment::factory()->create();

        $request = request();
        $request->setUserResolver(fn () => $this->adminUser);

        $data = (new AppointmentResource($appointment->load('payments')))->resolve($request);

        $this->assertArrayHasKey('payments', $data);
        $this->assertIsArray($data['payments']);
    }

    public function test_payment_resource_returns_allowed_fields_without_transaction_id(): void
    {
        $appointment = Appointment::factory()->create([
            'patient_id' => $this->patient->id,
        ]);

        $payment = Payment::factory()->create([
            'appointment_id' => $appointment->id,
            'amount' => 1500,
            'currency' => 'DZD',
            'status' => PaymentStatus::PAID->value,
        ]);

        $request = request();
        $request->setUserResolver(fn () => $this->patientUser);

        $data = (new AppointmentResource($appointment->load('patient', 'payments')))->resolve($request);
        $paymentData = $data['payments'][0];

        $this->assertEquals($payment->id, $paymentData['id']);
        $this->assertEquals('1500.00', $paymentData['amount']);
        $this->assertEquals('DZD', $paymentData['currency']);
        $this->assertEquals(PaymentStatus::PAID->value, $paymentData['status']);
        $this->assertArrayNotHasKey('transaction_id', $paymentData);
    }

    public function test_payments_are_omitted_for_doctor_even_when_loaded(): void
    {
        $appointment = Appointment::factory()->create([
            'appointment_slot_id' => AppointmentSlot::factory()->create([
                'doctor_id' => $this->doctor->id,
            ])->id,
        ]);

        Payment::factory()->create([
            'appointment_id' => $appointment->id,
        ]);

        $request = request();
        $request->setUserResolver(fn () => $this->doctorUser);

        $data = (new AppointmentResource(
            $appointment->load('payments', 'appointmentSlot.doctor')
        ))->resolve($request);

        $this->assertArrayNotHasKey('payments', $data);
    }

    public function test_receptionist_can_view_appointment_payments(): void
    {
        $appointment = Appointment::factory()->create();

        Payment::factory()->create([
            'appointment_id' => $appointment->id,
        ]);

        $this->receptionistUser->clinicStaff()->forceCreate([
            'clinic_id' => $appointment->appointmentSlot->clinic_id,
            'is_active' => true,
        ]);

        $request = request();
        $request->setUserResolver(fn () => $this->receptionistUser);

        $data = (new AppointmentResource($appointment->load('payments')))->resolve($request);

        $this->assertCount(1, $data['payments']);
    }

    public function test_receptionist_cannot_view_payments_from_another_clinic(): void
    {
        $appointment = Appointment::factory()->create();

        Payment::factory()->create([
            'appointment_id' => $appointment->id,
        ]);

        $request = request();
        $request->setUserResolver(fn () => $this->receptionistUser);

        $data = (new AppointmentResource($appointment->load('payments')))->resolve($request);

        $this->assertArrayNotHasKey('payments', $data);
    }

    public function test_receptionist_cannot_view_payments_with_inactive_clinic_membership(): void
    {
        $appointment = Appointment::factory()->create();

        Payment::factory()->create([
            'appointment_id' => $appointment->id,
        ]);

        $this->receptionistUser->clinicStaff()->forceCreate([
            'clinic_id' => $appointment->appointmentSlot->clinic_id,
            'is_active' => false,
        ]);

        $request = request();
        $request->setUserResolver(fn () => $this->receptionistUser);

        $data = (new AppointmentResource($appointment->load('payments')))->resolve($request);

        $this->assertArrayNotHasKey('payments', $data);
    }

    public function test_patient_cannot_view_another_patient_payments(): void
    {
        $anotherPatient = Patient::factory()->create();

        $appointment = Appointment::factory()->create([
            'patient_id' => $anotherPatient->id,
        ]);

        Payment::factory()->create([
            'appointment_id' => $appointment->id,
        ]);

        $request = request();
        $request->setUserResolver(fn () => $this->patientUser);

        $data = (new AppointmentResource($appointment->load('patient', 'payments')))->resolve($request);

        $this->assertArrayNotHasKey('payments', $data);
    }

    public function test_payments_are_omitted_when_relationship_is_not_loaded(): void
    {
        $appointment = Appointment::factory()->create([
            'patient_id' => $this->patient->id,
        ]);

        $request = request();
        $request->setUserResolver(fn () => $this->patientUser);

        $data = (new AppointmentResource($appointment))->resolve($request);

        $this->assertArrayNotHasKey('payments', $data);
    }

    public function test_visible_review_is_returned(): void
    {
        $appointment = Appointment::factory()->create();

        $review = Review::factory()->create([
            'appointment_id' => $appointment->id,
            'is_visible' => true,
            'rating' => 5,
            'comment' => 'Excellent service',
        ]);

        $request = request();
        $request->setUserResolver(fn () => $this->patientUser);

        $data = (new AppointmentResource($appointment->load('review')))->resolve($request);

        $this->assertSame(5, $data['review']['rating']);
        $this->assertSame('Excellent service', $data['review']['comment']);
    }

    public function test_hidden_review_is_not_returned_to_patient(): void
    {
        $appointment = Appointment::factory()->create([
            'patient_id' => $this->patient->id,
        ]);

        Review::factory()->hidden()->create([
            'appointment_id' => $appointment->id,
        ]);

        $request = request();
        $request->setUserResolver(fn () => $this->patientUser);

        $data = (new AppointmentResource($appointment->load('patient', 'review')))->resolve($request);

        $this->assertNull($data['review']);
    }

    public function test_admin_can_view_hidden_review(): void
    {
        $appointment = Appointment::factory()->create();

        Review::factory()->hidden()->create([
            'appointment_id' => $appointment->id,
        ]);

        $request = request();
        $request->setUserResolver(fn () => $this->adminUser);

        $data = (new AppointmentResource($appointment->load('review')))->resolve($request);

        $this->assertNotNull($data['review']);
    }

    public function test_review_is_null_when_appointment_has_no_review(): void
    {
        $appointment = Appointment::factory()->create();

        $request = request();
        $request->setUserResolver(fn () => $this->patientUser);

        $data = (new AppointmentResource($appointment->load('review')))->resolve($request);

        $this->assertNull($data['review']);
    }

    public function test_review_is_omitted_when_relationship_is_not_loaded(): void
    {
        $appointment = Appointment::factory()->create();

        $request = request();
        $request->setUserResolver(fn () => $this->patientUser);

        $data = (new AppointmentResource($appointment))->resolve($request);

        $this->assertArrayNotHasKey('review', $data);
    }

    public function test_appointment_slot_returns_doctor_and_clinic(): void
    {
        $slot = AppointmentSlot::factory()->create([
            'doctor_id' => $this->doctor->id,
        ]);

        $appointment = Appointment::factory()->create([
            'appointment_slot_id' => $slot->id,
            'patient_id' => $this->patient->id,
        ]);

        $request = request();
        $request->setUserResolver(fn () => $this->patientUser);

        $data = (new AppointmentResource(
            $appointment->load([
                'appointmentSlot.doctor.user',
                'appointmentSlot.clinic',
            ])
        ))->resolve($request);

        $this->assertEquals($this->doctor->id, $data['appointment_slot']['doctor']['id']);
        $this->assertEquals($this->doctorUser->id, $data['appointment_slot']['doctor']['user']['id']);
        $this->assertEquals($slot->clinic_id, $data['appointment_slot']['clinic']['id']);
    }

    public function test_patient_relationship_returns_patient_and_user_summary(): void
    {
        $appointment = Appointment::factory()->create([
            'patient_id' => $this->patient->id,
        ]);

        $request = request();
        $request->setUserResolver(fn () => $this->patientUser);

        $data = (new AppointmentResource($appointment->load('patient.user')))->resolve($request);

        $this->assertEquals($this->patient->id, $data['patient']['id']);
        $this->assertEquals($this->patientUser->id, $data['patient']['user']['id']);
        $this->assertEquals($this->patientUser->name, $data['patient']['user']['name']);
    }

    public function test_booked_by_returns_user_summary(): void
    {
        $appointment = Appointment::factory()->create([
            'booked_by_id' => $this->receptionistUser->id,
        ]);

        $request = request();
        $request->setUserResolver(fn () => $this->patientUser);

        $data = (new AppointmentResource($appointment->load('bookedBy')))->resolve($request);

        $this->assertEquals($this->receptionistUser->id, $data['booked_by']['id']);
        $this->assertEquals($this->receptionistUser->name, $data['booked_by']['name']);
    }

    public function test_cancelled_by_returns_user_summary(): void
    {
        $appointment = Appointment::factory()->create([
            'cancelled_by_id' => $this->doctorUser->id,
        ]);

        $request = request();
        $request->setUserResolver(fn () => $this->patientUser);

        $data = (new AppointmentResource($appointment->load('cancelledBy')))->resolve($request);

        $this->assertEquals($this->doctorUser->id, $data['cancelled_by']['id']);
        $this->assertEquals($this->doctorUser->name, $data['cancelled_by']['name']);
    }

    public function test_checked_in_by_returns_user_summary(): void
    {
        $appointment = Appointment::factory()->create([
            'checked_in_by_id' => $this->receptionistUser->id,
        ]);

        $request = request();
        $request->setUserResolver(fn () => $this->patientUser);

        $data = (new AppointmentResource($appointment->load('checkedInBy')))->resolve($request);

        $this->assertEquals($this->receptionistUser->id, $data['checked_in_by']['id']);
        $this->assertEquals($this->receptionistUser->name, $data['checked_in_by']['name']);
    }

    public function test_reschedulings_returns_old_slot_new_slot_and_changed_by(): void
    {
        $appointment = Appointment::factory()->create();

        $rescheduling = AppointmentRescheduling::factory()->create([
            'appointment_id' => $appointment->id,
            'changed_by_id' => $this->receptionistUser->id,
        ]);

        $request = request();
        $request->setUserResolver(fn () => $this->patientUser);

        $data = (new AppointmentResource(
            $appointment->load([
                'reschedulings.oldSlot',
                'reschedulings.newSlot',
                'reschedulings.changedBy',
            ])
        ))->resolve($request);

        $item = $data['reschedulings'][0];

        $this->assertEquals($rescheduling->id, $item['id']);
        
        $this->assertEquals($rescheduling->oldSlot->slot_date->toDateString(), $item['old_slot']['date']);
        $this->assertEquals($rescheduling->oldSlot->start_time, $item['old_slot']['start_time']);
        $this->assertEquals($rescheduling->oldSlot->end_time, $item['old_slot']['end_time']);

        $this->assertEquals($rescheduling->newSlot->slot_date->toDateString(), $item['new_slot']['date']);
        $this->assertEquals($rescheduling->newSlot->start_time, $item['new_slot']['start_time']);
        $this->assertEquals($rescheduling->newSlot->end_time, $item['new_slot']['end_time']);

        $this->assertEquals($this->receptionistUser->id, $item['changed_by']['id']);
        $this->assertEquals($this->receptionistUser->name, $item['changed_by']['name']);
    }

    public function test_reschedulings_are_omitted_when_relationship_is_not_loaded(): void
    {
        $appointment = Appointment::factory()->create();

        $request = request();
        $request->setUserResolver(fn () => $this->patientUser);

        $data = (new AppointmentResource($appointment))->resolve($request);

        $this->assertArrayNotHasKey('reschedulings', $data);
    }

    public function test_reschedulings_returns_empty_array_when_none_exist(): void
    {
        $appointment = Appointment::factory()->create();

        $request = request();
        $request->setUserResolver(fn () => $this->patientUser);

        $data = (new AppointmentResource($appointment->load('reschedulings')))->resolve($request);

        $this->assertSame([], $data['reschedulings']);
    }

    public function test_rescheduling_changed_by_is_null_when_no_user_is_associated(): void
    {
        $appointment = Appointment::factory()->create();

        $rescheduling = AppointmentRescheduling::factory()->create([
            'appointment_id' => $appointment->id,
            'changed_by_id' => null,
        ]);

        $request = request();
        $request->setUserResolver(fn () => $this->patientUser);

        $data = (new AppointmentResource($appointment->load('reschedulings.changedBy')))->resolve($request);

        $this->assertNull($data['reschedulings'][0]['changed_by']);
    }

    public function test_private_patient_data_is_omitted_whene_listing(): void
    {
        $appointment = Appointment::factory()->create();

        $request = request();
        $request->setUserResolver(fn () => $this->patientUser);

        $data = (new AppointmentListResource(
            $appointment->load([
                'payments',
                'reschedulings',
                'review',
            ])
        ))->resolve($request);

        $this->assertArrayNotHasKey('reason', $data);
        $this->assertArrayNotHasKey('patient_notes', $data);
        $this->assertArrayNotHasKey('doctor_notes', $data);
        $this->assertArrayNotHasKey('payments', $data);
        $this->assertArrayNotHasKey('reschedulings', $data);
        $this->assertArrayNotHasKey('review', $data);
    }

    public function test_listing_returns_basic_appointment_data(): void
    {
        $appointment = Appointment::factory()->create();

        $request = request();
        $request->setUserResolver(fn () => $this->patientUser);

        $data = (new AppointmentListResource($appointment))->resolve($request);

        $this->assertSame($appointment->id, $data['id']);
        $this->assertSame($appointment->status->value, $data['status']);
        $this->assertSame($appointment->payment_method->value, $data['payment_method']);
        $this->assertArrayHasKey('consultation_fee', $data);
        $this->assertArrayHasKey('created_at', $data);
    }

    public function test_listing_returns_appointment_slot_doctor_and_clinic(): void
    {
        $appointment = Appointment::factory()->create();

        $request = request();
        $request->setUserResolver(fn () => $this->patientUser);

        $data = (new AppointmentListResource(
            $appointment->load([
                'appointmentSlot.doctor.user',
                'appointmentSlot.clinic',
            ])
        ))->resolve($request);   

        $this->assertArrayHasKey('appointment_slot', $data);
        $this->assertArrayHasKey('date', $data['appointment_slot']);
        $this->assertArrayHasKey('start_time', $data['appointment_slot']);
        $this->assertArrayHasKey('end_time', $data['appointment_slot']);
        $this->assertArrayHasKey('doctor', $data['appointment_slot']);
        $this->assertArrayHasKey('clinic', $data['appointment_slot']);
        $this->assertNotNull($data['appointment_slot']['doctor']);
        $this->assertNotNull($data['appointment_slot']['clinic']);

        $this->assertSame(
            $appointment->appointmentSlot->doctor->id,
            $data['appointment_slot']['doctor']['id']
        );

        $this->assertSame(
            $appointment->appointmentSlot->clinic->id,
            $data['appointment_slot']['clinic']['id']
        );        
    }

    public function test_listing_returns_null_doctor_and_clinic_when_nested_relations_are_not_loaded(): void
    {
        $appointment = Appointment::factory()->create();

        $request = request();
        $request->setUserResolver(fn () => $this->patientUser);

        $data = (new AppointmentListResource(
            $appointment->load('appointmentSlot')
        ))->resolve($request);   

        $this->assertArrayHasKey('appointment_slot', $data);
        $this->assertNull($data['appointment_slot']['doctor']);
        $this->assertNull($data['appointment_slot']['clinic']);
    }
}
