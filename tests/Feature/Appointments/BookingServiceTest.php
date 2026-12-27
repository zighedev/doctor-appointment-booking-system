<?php

namespace Tests\Feature\Appointments;

use App\Enums\UserRole;
use App\Enums\PaymentMethod;
use App\Enums\PaymentPolicy;
use App\Enums\PaymentStatus;
use App\Enums\AppointmentStatus;
use App\Enums\AppointmentSlotStatus;
use App\Enums\BookingConfirmationMode;
use App\Models\AppointmentSlot;
use App\Models\Clinic;
use App\Models\ClinicStaff;
use App\Models\Doctor;
use App\Models\Patient;
use App\Models\User;
use App\Services\BookingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class BookingServiceTest extends TestCase
{
    use RefreshDatabase;

    private BookingService $bookingService;

    private User $user;
	private Patient $patient;
	private Doctor $doctor;
	private Clinic $clinic;
	private AppointmentSlot $slot;

	protected function setUp(): void
	{
	    parent::setUp();

	    Carbon::setTestNow('2026-12-11 10:00:00');

	    $this->bookingService = app(BookingService::class);

	    $this->user = User::factory()->patient()->create([
	        'is_active' => true,
	    ]);

	    $this->patient = Patient::factory()->create([
	        'user_id' => $this->user->id,
	    ]);

	    $this->doctor = Doctor::factory()->create([
	        'is_verified' => true,
	        'is_accepting_appointments' => true,
	    ]);

	    $this->clinic = Clinic::factory()->create([
	        'is_active' => true,
	        'booking_confirmation_mode' => BookingConfirmationMode::AUTO_CONFIRM,
	        'payment_policy' => PaymentPolicy::PAY_AT_CLINIC,
	        'payment_methods' => ['cash', 'card'],
	        'timezone' => 'Africa/Algiers',
	    ]);

	    $this->doctor->clinics()->attach($this->clinic->id, [
	        'consultation_fee' => 1000,
	        'is_active' => true,
	    ]);

	    $this->slot = AppointmentSlot::factory()->create([
	        'doctor_id' => $this->doctor->id,
	        'clinic_id' => $this->clinic->id,
	        'slot_date' => '2026-12-12',
	        'start_time' => '10:00:00',
	        'end_time' => '10:30:00',
	        'status' => AppointmentSlotStatus::AVAILABLE,
	    ]);
	}

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }


    public function test_it_creates_and_confirms_booking_with_cash_payment(): void
	{
	    $appointment = $this->bookingService->createBooking(
	        $this->user,
	        $this->slot->id,
	        PaymentMethod::CASH,
	        'General consultation'
	    );

	    $this->assertSame(AppointmentStatus::CONFIRMED, $appointment->status);
	    $this->assertSame($this->patient->id, $appointment->patient_id);
	    $this->assertSame($this->slot->id, $appointment->appointment_slot_id);
	    $this->assertEquals(1000, $appointment->consultation_fee);
	    $this->assertSame('General consultation', $appointment->patient_notes);

	    $this->assertNotNull($appointment->confirmed_at);
	    $this->assertNull($appointment->expires_at);

	    $this->assertDatabaseHas('appointment_slots', [
	        'id' => $this->slot->id,
	        'status' => AppointmentSlotStatus::BOOKED->value,
	    ]);

	    $this->assertDatabaseCount('payments', 0);
	}

	public function test_it_creates_booking_awaiting_payment_with_online_payment(): void
	{
	    $this->clinic->update([
	        'payment_policy' => PaymentPolicy::ONLINE_ONLY,
	        'payment_methods' => ['online'],
	    ]);

	    $appointment = $this->bookingService->createBooking(
	        $this->user,
	        $this->slot->id,
	        PaymentMethod::ONLINE
	    );

	    $this->assertSame(AppointmentStatus::AWAITING_PAYMENT, $appointment->status);
	    $this->assertNull($appointment->confirmed_at);
	    $this->assertEquals(now()->addMinutes(15), $appointment->expires_at);

	    $this->assertDatabaseHas('payments', [
	        'appointment_id' => $appointment->id,
	        'amount' => 1000,
	        'payment_method' => PaymentMethod::ONLINE->value,
	        'status' => PaymentStatus::PENDING->value,
	    ]);

	    $this->assertDatabaseHas('appointment_slots', [
	        'id' => $this->slot->id,
	        'status' => AppointmentSlotStatus::BOOKED->value,
	    ]);
	}

	public function test_it_creates_booking_awaiting_payment_with_bank_transfer(): void
	{
	    $this->clinic->update([
	        'payment_policy' => PaymentPolicy::ONLINE_ONLY,
	        'payment_methods' => ['bank_transfer'],
	    ]);

	    $appointment = $this->bookingService->createBooking(
	        $this->user,
	        $this->slot->id,
	        PaymentMethod::BANK_TRANSFER
	    );

	    $this->assertSame(AppointmentStatus::AWAITING_PAYMENT, $appointment->status);
	    $this->assertNull($appointment->confirmed_at);
	    $this->assertEquals(now()->addMinutes(15), $appointment->expires_at);

	    $this->assertDatabaseHas('payments', [
	        'appointment_id' => $appointment->id,
	        'amount' => 1000,
	        'payment_method' => PaymentMethod::BANK_TRANSFER->value,
	        'status' => PaymentStatus::PENDING->value,
	    ]);
	}

	public function test_it_creates_pending_booking_with_manual_confirmation(): void
	{
	    $this->clinic->update([
	        'booking_confirmation_mode' => BookingConfirmationMode::MANUAL_CONFIRMATION,
	    ]);

	    $appointment = $this->bookingService->createBooking(
	        $this->user,
	        $this->slot->id,
	        PaymentMethod::CASH
	    );

	    $this->assertSame(AppointmentStatus::PENDING, $appointment->status);
	    $this->assertNull($appointment->confirmed_at);
	    $this->assertEquals(now()->addMinutes(30), $appointment->expires_at);
	    $this->assertDatabaseCount('payments', 0);

	    $this->assertDatabaseHas('appointment_slots', [
	        'id' => $this->slot->id,
	        'status' => AppointmentSlotStatus::BOOKED->value,
	    ]);
	}

	public function test_it_creates_pending_booking_with_manual_confirmation_and_online_payment(): void
	{
	    $this->clinic->update([
	        'booking_confirmation_mode' => BookingConfirmationMode::MANUAL_CONFIRMATION,
	        'payment_policy' => PaymentPolicy::ONLINE_ONLY,
	        'payment_methods' => ['online'],
	    ]);

	    $appointment = $this->bookingService->createBooking(
	        $this->user,
	        $this->slot->id,
	        PaymentMethod::ONLINE
	    );

	    $this->assertSame(AppointmentStatus::PENDING, $appointment->status);
	    $this->assertNull($appointment->confirmed_at);
	    $this->assertEquals(now()->addMinutes(30), $appointment->expires_at);
	    $this->assertDatabaseCount('payments', 0);

	    $this->assertDatabaseHas('appointment_slots', [
	        'id' => $this->slot->id,
	        'status' => AppointmentSlotStatus::BOOKED->value,
	    ]);
	}

	public function test_it_confirms_free_booking_without_creating_payment(): void
	{
	    $this->doctor->clinics()->updateExistingPivot(
	        $this->clinic->id,
	        ['consultation_fee' => 0]
	    );

	    $appointment = $this->bookingService->createBooking(
	        $this->user,
	        $this->slot->id,
	        PaymentMethod::CASH
	    );

	    $this->assertSame(AppointmentStatus::CONFIRMED, $appointment->status);
	    $this->assertEquals(0, $appointment->consultation_fee);
	    $this->assertNotNull($appointment->confirmed_at);
	    $this->assertNull($appointment->expires_at);
	    $this->assertDatabaseCount('payments', 0);
	}

	public function test_it_confirms_free_booking_with_online_payment_without_creating_payment(): void
	{
	    $this->doctor->clinics()->updateExistingPivot(
	        $this->clinic->id,
	        ['consultation_fee' => 0]
	    );

	    $this->clinic->update([
	        'payment_policy' => PaymentPolicy::ONLINE_ONLY,
	        'payment_methods' => ['online'],
	    ]);

	    $appointment = $this->bookingService->createBooking(
	        $this->user,
	        $this->slot->id,
	        PaymentMethod::ONLINE
	    );

	    $this->assertSame(AppointmentStatus::CONFIRMED, $appointment->status);
	    $this->assertNotNull($appointment->confirmed_at);
	    $this->assertNull($appointment->expires_at);
	    $this->assertDatabaseCount('payments', 0);
	}

	public function test_it_creates_and_confirms_booking_with_card_payment(): void
	{
	    $appointment = $this->bookingService->createBooking(
	        $this->user,
	        $this->slot->id,
	        PaymentMethod::CARD
	    );

	    $this->assertSame(AppointmentStatus::CONFIRMED, $appointment->status);
	    $this->assertSame(PaymentMethod::CARD, $appointment->payment_method);
	    $this->assertNotNull($appointment->confirmed_at);
	    $this->assertNull($appointment->expires_at);
	    $this->assertDatabaseCount('payments', 0);

	    $this->assertDatabaseHas('appointment_slots', [
	        'id' => $this->slot->id,
	        'status' => AppointmentSlotStatus::BOOKED->value,
	    ]);
	}

	public function test_it_rejects_booking_for_inactive_user(): void
	{
	    $this->user->is_active = false;
	    $this->user->save();

	    $this->expectException(ValidationException::class);

	    $this->bookingService->createBooking(
	        $this->user,
	        $this->slot->id,
	        PaymentMethod::CASH
	    );
	}

	public function test_it_rejects_booking_for_non_patient_user(): void
	{
	    $this->user->role = UserRole::DOCTOR;
	    $this->user->save();

	    $this->expectException(ValidationException::class);

	    $this->bookingService->createBooking(
	        $this->user,
	        $this->slot->id,
	        PaymentMethod::CASH
	    );
	}

	public function test_it_rejects_booking_when_patient_profile_does_not_exist(): void
	{
	    $this->patient->delete();

	    $this->expectException(ValidationException::class);

	    $this->bookingService->createBooking(
	        $this->user,
	        $this->slot->id,
	        PaymentMethod::CASH
	    );
	}

	public function test_it_rejects_booking_when_slot_does_not_exist(): void
	{
	    $this->expectException(ValidationException::class);

	    $this->bookingService->createBooking(
	        $this->user,
	        PHP_INT_MAX,
	        PaymentMethod::CASH
	    );
	}

	public function test_it_rejects_booking_when_slot_is_already_booked(): void
	{
	    $this->slot->status = AppointmentSlotStatus::BOOKED;
	    $this->slot->save();

	    $this->expectException(ValidationException::class);

	    $this->bookingService->createBooking(
	        $this->user,
	        $this->slot->id,
	        PaymentMethod::CASH
	    );
	}

	public function test_it_rejects_booking_when_slot_is_blocked(): void
	{
	    $this->slot->status = AppointmentSlotStatus::BLOCKED;
	    $this->slot->save();

	    $this->expectException(ValidationException::class);

	    $this->bookingService->createBooking(
	        $this->user,
	        $this->slot->id,
	        PaymentMethod::CASH
	    );
	}

	public function test_it_rejects_booking_when_slot_is_in_the_past(): void
	{
	    $this->slot->slot_date = '2026-12-11';
	    $this->slot->start_time = '09:00:00';
	    $this->slot->end_time = '09:30:00';
	    $this->slot->save();

	    $this->expectException(ValidationException::class);

	    $this->bookingService->createBooking(
	        $this->user,
	        $this->slot->id,
	        PaymentMethod::CASH
	    );
	}

	public function test_it_rejects_booking_when_doctor_user_is_inactive(): void
	{
	    $doctorUser = $this->doctor->user;

	    $doctorUser->is_active = false;
	    $doctorUser->save();

	    $this->expectException(ValidationException::class);

	    $this->bookingService->createBooking(
	        $this->user,
	        $this->slot->id,
	        PaymentMethod::CASH
	    );
	}

	public function test_it_rejects_booking_when_doctor_is_not_verified(): void
	{
	    $this->doctor->is_verified = false;
	    $this->doctor->save();

	    $this->expectException(ValidationException::class);

	    $this->bookingService->createBooking(
	        $this->user,
	        $this->slot->id,
	        PaymentMethod::CASH
	    );
	}

	public function test_it_rejects_booking_when_doctor_is_not_accepting_appointments(): void
	{
	    $this->doctor->is_accepting_appointments = false;
	    $this->doctor->save();

	    $this->expectException(ValidationException::class);

	    $this->bookingService->createBooking(
	        $this->user,
	        $this->slot->id,
	        PaymentMethod::CASH
	    );
	}

	public function test_it_rejects_booking_when_clinic_is_inactive(): void
	{
	    $this->clinic->is_active = false;
	    $this->clinic->save();

	    $this->expectException(ValidationException::class);

	    $this->bookingService->createBooking(
	        $this->user,
	        $this->slot->id,
	        PaymentMethod::CASH
	    );
	}

	public function test_it_rejects_booking_when_doctor_clinic_association_is_inactive(): void
	{
	    $this->doctor->clinics()->updateExistingPivot($this->clinic->id, [
	        'is_active' => false,
	    ]);

	    $this->expectException(ValidationException::class);

	    $this->bookingService->createBooking(
	        $this->user,
	        $this->slot->id,
	        PaymentMethod::CASH
	    );
	}

	public function test_it_rejects_booking_when_payment_method_is_not_accepted_by_clinic(): void
	{
	    $this->clinic->payment_methods = ['cash'];
	    $this->clinic->save();

	    $this->expectException(ValidationException::class);

	    $this->bookingService->createBooking(
	        $this->user,
	        $this->slot->id,
	        PaymentMethod::CARD
	    );
	}

	public function test_it_rejects_booking_when_payment_method_violates_clinic_payment_policy(): void
	{
	    $this->clinic->payment_methods = ['cash', 'online'];
	    $this->clinic->payment_policy = PaymentPolicy::PAY_AT_CLINIC;
	    $this->clinic->save();

	    $this->expectException(ValidationException::class);

	    $this->bookingService->createBooking(
	        $this->user,
	        $this->slot->id,
	        PaymentMethod::ONLINE
	    );
	}

	public function test_it_creates_booking_with_online_or_clinic_payment_policy(): void
	{
	    $this->clinic->payment_policy = PaymentPolicy::ONLINE_OR_CLINIC;
	    $this->clinic->payment_methods = ['cash', 'online'];
	    $this->clinic->save();

	    $appointment = $this->bookingService->createBooking(
	        $this->user,
	        $this->slot->id,
	        PaymentMethod::ONLINE
	    );

	    $this->assertEquals(AppointmentStatus::AWAITING_PAYMENT, $appointment->status);

	    $this->assertDatabaseHas('payments', [
	        'appointment_id' => $appointment->id,
	        'payment_method' => PaymentMethod::ONLINE->value,
	        'status' => PaymentStatus::PENDING->value,
	    ]);
	}

	public function test_it_does_not_modify_slot_or_create_records_when_booking_fails(): void
	{
	    $this->doctor->is_verified = false;
	    $this->doctor->save();

	    try {
	        $this->bookingService->createBooking(
	            $this->user,
	            $this->slot->id,
	            PaymentMethod::CASH
	        );

	        $this->fail('Expected ValidationException was not thrown.');
	    } catch (ValidationException) {
	        $this->assertDatabaseHas('appointment_slots', [
	            'id' => $this->slot->id,
	            'status' => AppointmentSlotStatus::AVAILABLE->value,
	        ]);

	        $this->assertDatabaseCount('appointments', 0);
	        $this->assertDatabaseCount('payments', 0);
	    }
	}

	public function test_it_creates_booking_without_patient_notes(): void
	{
	    $appointment = $this->bookingService->createBooking(
	        $this->user,
	        $this->slot->id,
	        PaymentMethod::CASH
	    );

	    $this->assertNull($appointment->patient_notes);
	    $this->assertDatabaseHas('appointments', [
	        'id' => $appointment->id,
	        'patient_notes' => null,
	    ]);
	}

	public function test_it_preserves_consultation_fee_at_booking_time(): void
	{
	    $appointment = $this->bookingService->createBooking(
	        $this->user,
	        $this->slot->id,
	        PaymentMethod::CASH
	    );

	    $this->doctor->clinics()->updateExistingPivot($this->clinic->id, [
	        'consultation_fee' => 2000,
	    ]);

	    $appointment->refresh();

	    $this->assertEquals(1000, $appointment->consultation_fee);
	}

	public function test_it_rejects_booking_when_slot_starts_at_current_time(): void
	{
	    $this->slot->slot_date = '2026-12-11';
	    $this->slot->start_time = '10:00:00';
	    $this->slot->end_time = '10:30:00';
	    $this->slot->save();

	    $this->expectException(ValidationException::class);

	    $this->bookingService->createBooking(
	        $this->user,
	        $this->slot->id,
	        PaymentMethod::CASH
	    );
	}

	public function test_it_rejects_card_payment_when_clinic_is_online_only(): void
	{
	    $this->clinic->payment_policy = PaymentPolicy::ONLINE_ONLY;
	    $this->clinic->payment_methods = ['card'];
	    $this->clinic->save();

	    $this->expectException(ValidationException::class);

	    $this->bookingService->createBooking(
	        $this->user,
	        $this->slot->id,
	        PaymentMethod::CARD
	    );
	}

	public function test_it_rejects_cash_payment_when_clinic_is_online_only(): void
	{
	    $this->clinic->payment_policy = PaymentPolicy::ONLINE_ONLY;
	    $this->clinic->payment_methods = ['cash'];
	    $this->clinic->save();

	    $this->expectException(ValidationException::class);

	    $this->bookingService->createBooking(
	        $this->user,
	        $this->slot->id,
	        PaymentMethod::CASH
	    );
	}

	public function test_it_creates_pending_booking_for_free_appointment_with_manual_confirmation(): void
	{
	    $this->doctor->clinics()->updateExistingPivot($this->clinic->id, [
	        'consultation_fee' => 0,
	    ]);

	    $this->clinic->booking_confirmation_mode = BookingConfirmationMode::MANUAL_CONFIRMATION;
	    $this->clinic->save();

	    $appointment = $this->bookingService->createBooking(
	        $this->user,
	        $this->slot->id,
	        PaymentMethod::CASH
	    );

	    $this->assertEquals(AppointmentStatus::PENDING, $appointment->status);
	    $this->assertEquals(0, $appointment->consultation_fee);
	    $this->assertNull($appointment->confirmed_at);
	    $this->assertNotNull($appointment->expires_at);
	    $this->assertDatabaseCount('payments', 0);
	}

	public function test_it_uses_confirmation_timeout_for_manual_confirmation(): void
	{
	    $this->clinic->booking_confirmation_mode = BookingConfirmationMode::MANUAL_CONFIRMATION;
	    $this->clinic->confirmation_timeout_minutes = 45;
	    $this->clinic->payment_timeout_minutes = 10;
	    $this->clinic->save();

	    $appointment = $this->bookingService->createBooking(
	        $this->user,
	        $this->slot->id,
	        PaymentMethod::CASH
	    );

	    $this->assertEquals(now()->addMinutes(45)->timestamp, $appointment->expires_at->timestamp);
	}

	public function test_it_uses_payment_timeout_for_online_payment(): void
	{
	    $this->clinic->booking_confirmation_mode = BookingConfirmationMode::AUTO_CONFIRM;
	    $this->clinic->payment_policy = PaymentPolicy::ONLINE_ONLY;
	    $this->clinic->payment_methods = ['online'];
	    $this->clinic->payment_timeout_minutes = 20;
	    $this->clinic->confirmation_timeout_minutes = 45;
	    $this->clinic->save();

	    $appointment = $this->bookingService->createBooking(
	        $this->user,
	        $this->slot->id,
	        PaymentMethod::ONLINE
	    );

	    $this->assertEquals(now()->addMinutes(20)->timestamp, $appointment->expires_at->timestamp);
	    $this->assertEquals(AppointmentStatus::AWAITING_PAYMENT, $appointment->status);
	}

	public function test_it_rejects_booking_when_doctor_is_not_associated_with_clinic(): void
	{
	    $this->doctor->clinics()->detach($this->clinic->id);

	    $this->expectException(ValidationException::class);

	    $this->bookingService->createBooking(
	        $this->user,
	        $this->slot->id,
	        PaymentMethod::CASH
	    );
	}

	public function test_patient_can_book_appointment_for_themselves(): void
	{
	    $appointment = $this->bookingService->createBooking(
	        $this->user,
	        $this->slot->id,
	        PaymentMethod::CASH
	    ); 

	    $this->assertDatabaseHas('appointments', [
	        'id' => $appointment->id,
	        'patient_id' => $this->patient->id,
	        'booked_by_id' => $this->user->id,
	    ]);
	}

	public function test_patient_cannot_book_appointment_for_another_patient(): void
	{
	    $anotherUser = User::factory()->patient()->create([
	        'is_active' => true,
	    ]);

	    $anotherPatient = Patient::factory()->create([
	        'user_id' => $anotherUser->id,
	    ]);

	    $this->expectException(ValidationException::class);

	    $this->bookingService->createBooking(
	        $this->user,
	        $this->slot->id,
	        PaymentMethod::CASH,
	        null,
	        $anotherPatient->id
	    );
	}

	public function test_receptionist_can_book_appointment_for_another_patient_in_active_clinic(): void
	{
	    $receptionist = User::factory()->receptionist()->create([
	        'is_active' => true,
	    ]);

	    $staff = new ClinicStaff();
	    $staff->user_id = $receptionist->id;
	    $staff->clinic_id = $this->clinic->id;
	    $staff->is_active = true;
	    $staff->save();

	    $appointment = $this->bookingService->createBooking(
	        $receptionist,
	        $this->slot->id,
	        PaymentMethod::CASH,
	        null,
	        $this->patient->id
	    );

	    $this->assertDatabaseHas('appointments', [
	        'id' => $appointment->id,
	        'patient_id' => $this->patient->id,
	        'booked_by_id' => $receptionist->id,
	    ]);
	}

	public function test_receptionist_cannot_book_appointment_in_unassigned_clinic(): void
	{
	    $receptionist = User::factory()->receptionist()->create([
	        'is_active' => true,
	    ]);

	    $anotherClinic = Clinic::factory()->create([
	        'is_active' => true,
	        'booking_confirmation_mode' => BookingConfirmationMode::AUTO_CONFIRM,
	        'payment_policy' => PaymentPolicy::PAY_AT_CLINIC,
	        'payment_methods' => ['cash', 'card'],
	        'timezone' => 'Africa/Algiers',
	    ]);

	    $this->doctor->clinics()->attach($anotherClinic->id, [
	        'consultation_fee' => 1000,
	        'is_active' => true,
	    ]);

	    $anotherSlot = AppointmentSlot::factory()->create([
	        'doctor_id' => $this->doctor->id,
	        'clinic_id' => $anotherClinic->id,
	        'slot_date' => '2026-12-12',
	        'start_time' => '10:00:00',
	        'end_time' => '10:30:00',
	        'status' => AppointmentSlotStatus::AVAILABLE,
	    ]);

	    $this->expectException(ValidationException::class);

	    $this->bookingService->createBooking(
	        $receptionist,
	        $anotherSlot->id,
	        PaymentMethod::CASH,
	        null,
	        $this->patient->id
	    );
	}

	public function test_receptionist_cannot_book_appointment_when_clinic_assignment_is_inactive(): void
	{
	    $receptionist = User::factory()->receptionist()->create([
	        'is_active' => true,
	    ]);

	    $staff = new ClinicStaff();
	    $staff->user_id = $receptionist->id;
	    $staff->clinic_id = $this->clinic->id;
	    $staff->is_active = false;
	    $staff->save();

	    $this->expectException(ValidationException::class);

	    $this->bookingService->createBooking(
	        $receptionist,
	        $this->slot->id,
	        PaymentMethod::CASH,
	        null,
	        $this->patient->id
	    );
	}

	public function test_admin_can_book_appointment_for_another_patient(): void
	{
	    $admin = User::factory()->admin()->create([
	        'is_active' => true,
	    ]);

	    $appointment = $this->bookingService->createBooking(
	        $admin,
	        $this->slot->id,
	        PaymentMethod::CASH,
	        null,
	        $this->patient->id
	    );

	    $this->assertDatabaseHas('appointments', [
	        'id' => $appointment->id,
	        'patient_id' => $this->patient->id,
	        'booked_by_id' => $admin->id,
	    ]);
	}

	public function test_doctor_cannot_create_booking(): void
	{
	    $doctorUser = $this->doctor->user;

	    $this->expectException(ValidationException::class);

	    $this->bookingService->createBooking(
	        $doctorUser,
	        $this->slot->id,
	        PaymentMethod::CASH,
	        null,
	        $this->patient->id
	    );
	}

	public function test_receptionist_cannot_book_without_selecting_patient(): void
	{
	    $receptionist = User::factory()->receptionist()->create([
	        'is_active' => true,
	    ]);

	    $staff = new ClinicStaff();
	    $staff->user_id = $receptionist->id;
	    $staff->clinic_id = $this->clinic->id;
	    $staff->is_active = true;
	    $staff->save();

	    $this->expectException(ValidationException::class);

	    $this->bookingService->createBooking(
	        $receptionist,
	        $this->slot->id,
	        PaymentMethod::CASH
	    );
	}

	public function test_admin_cannot_book_without_selecting_patient(): void
	{
	    $admin = User::factory()->admin()->create([
	        'is_active' => true,
	    ]);

	    $this->expectException(ValidationException::class);

	    $this->bookingService->createBooking(
	        $admin,
	        $this->slot->id,
	        PaymentMethod::CASH
	    );
	}

	public function test_receptionist_cannot_book_for_inactive_patient(): void
	{
	    $receptionist = User::factory()->receptionist()->create([
	        'is_active' => true,
	    ]);

	    $staff = new ClinicStaff();
	    $staff->user_id = $receptionist->id;
	    $staff->clinic_id = $this->clinic->id;
	    $staff->is_active = true;
	    $staff->save();

	    $inactivePatientUser = User::factory()->patient()->create([
	        'is_active' => false,
	    ]);

	    $inactivePatient = Patient::factory()->create([
	        'user_id' => $inactivePatientUser->id,
	    ]);

	    $this->expectException(ValidationException::class);

	    $this->bookingService->createBooking(
	        $receptionist,
	        $this->slot->id,
	        PaymentMethod::CASH,
	        null,
	        $inactivePatient->id
	    );
	}

	public function test_receptionist_cannot_book_for_nonexistent_patient(): void
	{
	    $receptionist = User::factory()->receptionist()->create([
	        'is_active' => true,
	    ]);

	    $staff = new ClinicStaff();
	    $staff->user_id = $receptionist->id;
	    $staff->clinic_id = $this->clinic->id;
	    $staff->is_active = true;
	    $staff->save();

	    $this->expectException(ValidationException::class);

	    $this->bookingService->createBooking(
	        $receptionist,
	        $this->slot->id,
	        PaymentMethod::CASH,
	        null,
	        999999
	    );
	}

	public function test_inactive_receptionist_cannot_create_booking(): void
	{
	    $receptionist = User::factory()->receptionist()->create([
	        'is_active' => false,
	    ]);

	    $staff = new ClinicStaff();
	    $staff->user_id = $receptionist->id;
	    $staff->clinic_id = $this->clinic->id;
	    $staff->is_active = true;
	    $staff->save();

	    $this->expectException(ValidationException::class);

	    $this->bookingService->createBooking(
	        $receptionist,
	        $this->slot->id,
	        PaymentMethod::CASH,
	        null,
	        $this->patient->id
	    );
	}

	public function test_inactive_admin_cannot_create_booking(): void
	{
	    $admin = User::factory()->admin()->create([
	        'is_active' => false,
	    ]);

	    $this->expectException(ValidationException::class);

	    $this->bookingService->createBooking(
	        $admin,
	        $this->slot->id,
	        PaymentMethod::CASH,
	        null,
	        $this->patient->id
	    );
	}
}
