<?php

namespace Tests\Feature\Schedules;

use App\Enums\AppointmentSlotStatus;
use App\Enums\AppointmentSlotBlockSource;
use App\Enums\AppointmentStatus;
use App\Enums\PaymentMethod;
use App\Enums\ScheduleExceptionType;
use App\Models\Appointment;
use App\Models\AppointmentSlot;
use App\Models\Doctor;
use App\Models\Clinic;
use App\Models\DoctorSchedule;
use App\Models\Patient;
use App\Models\ScheduleException;
use App\Services\AppointmentSlotGenerator;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AppointmentSlotGeneratorTest extends TestCase
{
    use RefreshDatabase;

    public function test_it_generates_slots_from_the_doctors_weekly_schedule(): void
    {
        $doctor = Doctor::factory()->create();
        $clinic = Clinic::factory()->create();

        $doctor->clinics()->attach($clinic->id, [
            'consultation_fee' => 1000,
            'is_active' => true,
        ]);

        $date = now()->next('Monday')->toDateString();

        $schedule = new DoctorSchedule([
            'day_of_week' => 1,
            'start_time' => '09:00:00',
            'end_time' => '11:00:00',
            'slot_duration_minutes' => 30,
            'is_active' => true,
        ]);

        $schedule->doctor()->associate($doctor);
        $schedule->clinic()->associate($clinic);
        $schedule->save();

        $generator = app(AppointmentSlotGenerator::class);

        $createdSlots = $generator->syncDate($doctor->id, $clinic->id, $date);

        $this->assertSame(4, $createdSlots);

        $this->assertDatabaseCount('appointment_slots', 4);

        $this->assertDatabaseHas('appointment_slots', [
            'doctor_id' => $doctor->id,
            'clinic_id' => $clinic->id,
            'slot_date' => $date . ' 00:00:00',
            'start_time' => '09:00:00',
            'end_time' => '09:30:00',
            'status' => 'available',
        ]);
    }

    public function test_it_generates_slots_while_respecting_the_break_period(): void
    {
        $doctor = Doctor::factory()->create();
        $clinic = Clinic::factory()->create();

        $doctor->clinics()->attach($clinic->id, [
            'consultation_fee' => 1000,
            'is_active' => true,
        ]);

        $date = now()->next('Monday')->toDateString();

        $schedule = new DoctorSchedule([
            'day_of_week' => 1,
            'start_time' => '09:00:00',
            'end_time' => '15:00:00',
            'slot_duration_minutes' => 30,
            'break_start' => '12:00:00',
            'break_end' => '13:00:00',
            'is_active' => true,
        ]);

        $schedule->doctor()->associate($doctor);
        $schedule->clinic()->associate($clinic);
        $schedule->save();

        $generator = app(AppointmentSlotGenerator::class);

        $createdSlots = $generator->syncDate($doctor->id, $clinic->id, $date);

        $this->assertSame(10, $createdSlots);
        $this->assertDatabaseCount('appointment_slots', 10);

        $this->assertDatabaseMissing('appointment_slots', [
            'doctor_id' => $doctor->id,
            'clinic_id' => $clinic->id,
            'start_time' => '12:00:00',
        ]);

        $this->assertDatabaseHas('appointment_slots', [
            'doctor_id' => $doctor->id,
            'clinic_id' => $clinic->id,
            'start_time' => '13:00:00',
            'end_time' => '13:30:00',
            'status' => 'available',
        ]);
    }

    public function test_it_does_not_generate_slots_for_an_inactive_schedule(): void
    {
        $doctor = Doctor::factory()->create();
        $clinic = Clinic::factory()->create();

        $doctor->clinics()->attach($clinic->id, [
            'consultation_fee' => 1000,
            'is_active' => true,
        ]);

        $date = now()->next('Monday')->toDateString();

        $schedule = new DoctorSchedule([
            'day_of_week' => 1,
            'start_time' => '09:00:00',
            'end_time' => '11:00:00',
            'slot_duration_minutes' => 30,
            'is_active' => false,
        ]);

        $schedule->doctor()->associate($doctor);
        $schedule->clinic()->associate($clinic);
        $schedule->save();

        $generator = app(AppointmentSlotGenerator::class);

        $createdSlots = $generator->syncDate($doctor->id, $clinic->id, $date);

        $this->assertSame(0, $createdSlots);
        $this->assertDatabaseCount('appointment_slots', 0);
    }

    public function test_it_blocks_existing_available_slots_when_schedule_becomes_inactive(): void
    {
        $doctor = Doctor::factory()->create();
        $clinic = Clinic::factory()->create();

        $doctor->clinics()->attach($clinic->id, [
            'consultation_fee' => 1000,
            'is_active' => true,
        ]);

        $date = now()->next('Monday')->toDateString();

        $schedule = new DoctorSchedule([
            'day_of_week' => 1,
            'start_time' => '09:00:00',
            'end_time' => '11:00:00',
            'slot_duration_minutes' => 30,
            'is_active' => true,
        ]);

        $schedule->doctor()->associate($doctor);
        $schedule->clinic()->associate($clinic);
        $schedule->save();

        $generator = app(AppointmentSlotGenerator::class);

        $createdSlots = $generator->syncDate($doctor->id, $clinic->id, $date);

        $this->assertSame(4, $createdSlots);

        $schedule->update(['is_active' => false]);

        $createdSlots = $generator->syncDate($doctor->id, $clinic->id, $date);

        $this->assertSame(0, $createdSlots);

        $this->assertDatabaseCount('appointment_slots', 4);

        $this->assertDatabaseHas('appointment_slots', [
            'doctor_id' => $doctor->id,
            'clinic_id' => $clinic->id,
            'status' => 'blocked',
            'block_source' => 'schedule',
        ]);
    }

    public function test_it_does_not_generate_slots_when_schedule_exception_is_closed(): void
    {
        $doctor = Doctor::factory()->create();
        $clinic = Clinic::factory()->create();

        $doctor->clinics()->attach($clinic->id, [
            'consultation_fee' => 1000,
            'is_active' => true,
        ]);

        $date = now()->next('Monday')->toDateString();

        $schedule = new DoctorSchedule([
            'day_of_week' => 1,
            'start_time' => '09:00:00',
            'end_time' => '11:00:00',
            'slot_duration_minutes' => 30,
            'is_active' => true,
        ]);

        $schedule->doctor()->associate($doctor);
        $schedule->clinic()->associate($clinic);
        $schedule->save();

        $exception = new ScheduleException([
            'exception_date' => $date,
            'type' => 'closed',
            'reason' => 'Day off',
        ]);

        $exception->doctor()->associate($doctor);
        $exception->clinic()->associate($clinic);
        $exception->save();

        $generator = app(AppointmentSlotGenerator::class);

        $createdSlots = $generator->syncDate($doctor->id, $clinic->id, $date);

        $this->assertSame(0, $createdSlots);
        $this->assertDatabaseCount('appointment_slots', 0);
    }

    public function test_special_hours_replace_the_weekly_schedule_completely(): void
    {
        $doctor = Doctor::factory()->create();
        $clinic = Clinic::factory()->create();

        $doctor->clinics()->attach($clinic->id, [
            'consultation_fee' => 1000,
            'is_active' => true,
        ]);

        $date = now()->next('Monday')->toDateString();

        $schedule = new DoctorSchedule([
            'day_of_week' => 1,
            'start_time' => '09:00:00',
            'end_time' => '15:00:00',
            'slot_duration_minutes' => 30,
            'break_start' => '11:00:00',
            'break_end' => '12:00:00',
            'is_active' => true,
        ]);

        $schedule->doctor()->associate($doctor);
        $schedule->clinic()->associate($clinic);
        $schedule->save();

        $exception = new ScheduleException([
            'exception_date' => $date,
            'type' => 'special_hours',
            'start_time' => '10:00:00',
            'end_time' => '12:00:00',
        ]);

        $exception->doctor()->associate($doctor);
        $exception->clinic()->associate($clinic);
        $exception->save();

        $generator = app(AppointmentSlotGenerator::class);

        $createdSlots = $generator->syncDate($doctor->id, $clinic->id, $date);

        $this->assertSame(4, $createdSlots);
        $this->assertDatabaseCount('appointment_slots', 4);

        $this->assertDatabaseHas('appointment_slots', [
            'doctor_id' => $doctor->id,
            'clinic_id' => $clinic->id,
            'start_time' => '10:00:00',
            'end_time' => '10:30:00',
            'status' => 'available',
        ]);

        $this->assertDatabaseHas('appointment_slots', [
            'doctor_id' => $doctor->id,
            'clinic_id' => $clinic->id,
            'start_time' => '11:30:00',
            'end_time' => '12:00:00',
            'status' => 'available',
        ]);

        $this->assertDatabaseMissing('appointment_slots', [
            'doctor_id' => $doctor->id,
            'clinic_id' => $clinic->id,
            'start_time' => '09:00:00',
        ]);
    }

    public function test_it_does_not_generate_slots_for_special_hours_without_an_active_weekly_schedule_on_that_day(): void
    {
        $doctor = Doctor::factory()->create();
        $clinic = Clinic::factory()->create();

        $doctor->clinics()->attach($clinic->id, [
            'consultation_fee' => 1000,
            'is_active' => true,
        ]);

        // The doctor works on Monday only.
        $schedule = new DoctorSchedule([
            'day_of_week' => 1,
            'start_time' => '09:00',
            'end_time' => '11:00',
            'slot_duration_minutes' => 30,
            'is_active' => true,
        ]);

        $schedule->doctor()->associate($doctor);
        $schedule->clinic()->associate($clinic);
        $schedule->save();

        // Special hours are defined for Tuesday, when the doctor has no schedule.
        $date = now()->next('Tuesday')->toDateString();

        $exception = new ScheduleException([
            'exception_date' => $date,
            'type' => ScheduleExceptionType::SPECIAL_HOURS,
            'start_time' => '10:00',
            'end_time' => '12:00',
        ]);

        $exception->doctor()->associate($doctor);
        $exception->clinic()->associate($clinic);
        $exception->save();

        $createdSlots = app(AppointmentSlotGenerator::class)->syncDate($doctor->id, $clinic->id, $date);

        $this->assertSame(0, $createdSlots);

        $this->assertDatabaseCount('appointment_slots', 0);
    }

    public function test_it_updates_existing_slots_when_special_hours_are_added(): void
    {
        $doctor = Doctor::factory()->create();
        $clinic = Clinic::factory()->create();

        $doctor->clinics()->attach($clinic->id, [
            'consultation_fee' => 1000,
            'is_active' => true,
        ]);

        $date = now()->next('Monday')->toDateString();

        $schedule = new DoctorSchedule([
            'day_of_week' => 1,
            'start_time' => '09:00',
            'end_time' => '15:00',
            'slot_duration_minutes' => 30,
            'break_start' => '11:00',
            'break_end' => '12:00',
            'is_active' => true,
        ]);

        $schedule->doctor()->associate($doctor);
        $schedule->clinic()->associate($clinic);
        $schedule->save();

        $generator = app(AppointmentSlotGenerator::class);

        // Generate slots using the weekly schedule.
        $this->assertSame(10, $generator->syncDate($doctor->id, $clinic->id, $date));

        $exception = new ScheduleException([
            'exception_date' => $date,
            'type' => ScheduleExceptionType::SPECIAL_HOURS,
            'start_time' => '10:00',
            'end_time' => '12:00',
        ]);

        $exception->doctor()->associate($doctor);
        $exception->clinic()->associate($clinic);
        $exception->save();

        // Synchronize again using the special hours.
        $this->assertSame(2, $generator->syncDate($doctor->id, $clinic->id, $date));

        $this->assertDatabaseHas('appointment_slots', [
            'doctor_id' => $doctor->id,
            'clinic_id' => $clinic->id,
            'slot_date' => $date . ' 00:00:00',
            'start_time' => '09:00:00',
            'status' => 'blocked',
            'block_source' => 'schedule',
        ]);

        $this->assertDatabaseHas('appointment_slots', [
            'doctor_id' => $doctor->id,
            'clinic_id' => $clinic->id,
            'slot_date' => $date . ' 00:00:00',
            'start_time' => '10:00:00',
            'status' => 'available',
        ]);

        $this->assertDatabaseHas('appointment_slots', [
            'doctor_id' => $doctor->id,
            'clinic_id' => $clinic->id,
            'slot_date' => $date . ' 00:00:00',
            'start_time' => '13:00:00',
            'status' => 'blocked',
            'block_source' => 'schedule',
        ]);
    }

    public function test_it_does_not_reactivate_manually_blocked_slots_during_sync(): void
    {
        $doctor = Doctor::factory()->create();
        $clinic = Clinic::factory()->create();

        $doctor->clinics()->attach($clinic->id, [
            'consultation_fee' => 1000,
            'is_active' => true,
        ]);

        $date = now()->next('Monday')->toDateString();

        $schedule = new DoctorSchedule([
            'day_of_week' => 1,
            'start_time' => '09:00',
            'end_time' => '11:00',
            'slot_duration_minutes' => 30,
            'is_active' => true,
        ]);

        $schedule->doctor()->associate($doctor);
        $schedule->clinic()->associate($clinic);
        $schedule->save();

        $generator = app(AppointmentSlotGenerator::class);

        $generator->syncDate($doctor->id, $clinic->id, $date);

        $slot = AppointmentSlot::query()
            ->where('doctor_id', $doctor->id)
            ->where('clinic_id', $clinic->id)
            ->whereDate('slot_date', $date)
            ->where('start_time', '09:00:00')
            ->firstOrFail();

        $slot->update([
            'status' => AppointmentSlotStatus::BLOCKED,
            'block_source' => AppointmentSlotBlockSource::MANUAL,
        ]);

        $generator->syncDate($doctor->id, $clinic->id, $date);

        $this->assertDatabaseHas('appointment_slots', [
            'id' => $slot->id,
            'status' => 'blocked',
            'block_source' => 'manual',
        ]);
    }

    public function test_it_does_not_modify_booked_slots_when_schedule_changes(): void
    {
        $doctor = Doctor::factory()->create();
        $clinic = Clinic::factory()->create();
        $patient = Patient::factory()->create();

        $doctor->clinics()->attach($clinic->id, [
            'consultation_fee' => 1000,
            'is_active' => true,
        ]);

        $date = now()->next('Monday')->toDateString();

        $schedule = new DoctorSchedule([
            'day_of_week' => 1,
            'start_time' => '09:00',
            'end_time' => '11:00',
            'slot_duration_minutes' => 30,
            'is_active' => true,
        ]);

        $schedule->doctor()->associate($doctor);
        $schedule->clinic()->associate($clinic);
        $schedule->save();

        $generator = app(AppointmentSlotGenerator::class);

        $generator->syncDate($doctor->id, $clinic->id, $date);

        $slot = AppointmentSlot::query()
            ->where('doctor_id', $doctor->id)
            ->where('clinic_id', $clinic->id)
            ->whereDate('slot_date', $date)
            ->where('start_time', '09:00:00')
            ->firstOrFail();

        $slot->update([
            'status' => AppointmentSlotStatus::BOOKED,
        ]);

        Appointment::factory()->confirmed()->create([
            'appointment_slot_id' => $slot->id,
            'patient_id' => $patient->id,
        ]);

        // Shorten the weekly schedule so the booked slot is outside working hours.
        $schedule->update([
            'start_time' => '10:00',
            'end_time' => '12:00',
        ]);

        $generator->syncDate($doctor->id, $clinic->id, $date);

        $this->assertDatabaseHas('appointment_slots', [
            'id' => $slot->id,
            'start_time' => '09:00:00',
            'end_time' => '09:30:00',
            'status' => 'booked',
        ]);
    }

    public function test_it_reactivates_orphaned_booked_slots_when_the_schedule_allows_them(): void
    {
        $doctor = Doctor::factory()->create();
        $clinic = Clinic::factory()->create();

        $doctor->clinics()->attach($clinic->id, [
            'consultation_fee' => 1000,
            'is_active' => true,
        ]);

        $date = now()->next('Monday')->toDateString();

        $schedule = new DoctorSchedule([
            'day_of_week' => 1,
            'start_time' => '09:00',
            'end_time' => '11:00',
            'slot_duration_minutes' => 30,
            'is_active' => true,
        ]);

        $schedule->doctor()->associate($doctor);
        $schedule->clinic()->associate($clinic);
        $schedule->save();

        // Create a booked slot without an associated appointment.
        $slot = new AppointmentSlot([
            'slot_date' => $date,
            'start_time' => '09:00:00',
            'end_time' => '09:30:00',
            'status' => AppointmentSlotStatus::BOOKED,
        ]);

        $slot->doctor()->associate($doctor);
        $slot->clinic()->associate($clinic);
        $slot->save();

        app(AppointmentSlotGenerator::class)->syncDate(
            $doctor->id,
            $clinic->id,
            $date
        );

        $this->assertDatabaseHas('appointment_slots', [
            'id' => $slot->id,
            'status' => 'available',
            'block_source' => null,
        ]);
    }

    public function test_it_blocks_orphaned_booked_slots_when_no_active_schedule_exists(): void
    {
        $doctor = Doctor::factory()->create();
        $clinic = Clinic::factory()->create();

        $doctor->clinics()->attach($clinic->id, [
            'consultation_fee' => 1000,
            'is_active' => true,
        ]);

        $date = now()->next('Monday')->toDateString();

        // Create a booked slot without an associated appointment.
        $slot = new AppointmentSlot([
            'slot_date' => $date,
            'start_time' => '09:00:00',
            'end_time' => '09:30:00',
            'status' => AppointmentSlotStatus::BOOKED,
        ]);

        $slot->doctor()->associate($doctor);
        $slot->clinic()->associate($clinic);
        $slot->save();

        app(AppointmentSlotGenerator::class)->syncDate(
            $doctor->id,
            $clinic->id,
            $date
        );

        $this->assertDatabaseHas('appointment_slots', [
            'id' => $slot->id,
            'status' => AppointmentSlotStatus::BLOCKED,
            'block_source' => AppointmentSlotBlockSource::SCHEDULE,
        ]);
    }

    public function test_it_blocks_orphaned_booked_slots_when_schedule_exception_is_closed(): void
    {
        $doctor = Doctor::factory()->create();
        $clinic = Clinic::factory()->create();

        $doctor->clinics()->attach($clinic->id, [
            'consultation_fee' => 1000,
            'is_active' => true,
        ]);

        $date = now()->next('Monday')->toDateString();

        $schedule = new DoctorSchedule([
            'day_of_week' => 1,
            'start_time' => '09:00',
            'end_time' => '11:00',
            'slot_duration_minutes' => 30,
            'is_active' => true,
        ]);

        $schedule->doctor()->associate($doctor);
        $schedule->clinic()->associate($clinic);
        $schedule->save();

        $exception = new ScheduleException([
            'exception_date' => $date,
            'type' => ScheduleExceptionType::CLOSED,
        ]);

        $exception->doctor()->associate($doctor);
        $exception->clinic()->associate($clinic);
        $exception->save();

        // Create a booked slot without an associated appointment.
        $slot = new AppointmentSlot([
            'slot_date' => $date,
            'start_time' => '09:00:00',
            'end_time' => '09:30:00',
            'status' => AppointmentSlotStatus::BOOKED,
        ]);

        $slot->doctor()->associate($doctor);
        $slot->clinic()->associate($clinic);
        $slot->save();

        app(AppointmentSlotGenerator::class)->syncDate(
            $doctor->id,
            $clinic->id,
            $date
        );

        $this->assertDatabaseHas('appointment_slots', [
            'id' => $slot->id,
            'status' => AppointmentSlotStatus::BLOCKED,
            'block_source' => AppointmentSlotBlockSource::SCHEDULE,
        ]);
    }

    public function test_it_does_not_reactivate_orphaned_booked_slots_that_overlap_with_manually_blocked_slots(): void
    {
        $doctor = Doctor::factory()->create();
        $clinic = Clinic::factory()->create();

        $doctor->clinics()->attach($clinic->id, [
            'consultation_fee' => 1000,
            'is_active' => true,
        ]);

        $date = now()->next('Monday')->toDateString();

        $schedule = new DoctorSchedule([
            'day_of_week' => 1,
            'start_time' => '09:00',
            'end_time' => '11:00',
            'slot_duration_minutes' => 30,
            'is_active' => true,
        ]);

        $schedule->doctor()->associate($doctor);
        $schedule->clinic()->associate($clinic);
        $schedule->save();

        // Create a booked slot without an associated appointment.
        $slot = new AppointmentSlot([
            'slot_date' => $date,
            'start_time' => '09:00:00',
            'end_time' => '09:30:00',
            'status' => AppointmentSlotStatus::BOOKED,
        ]);

        $slot->doctor()->associate($doctor);
        $slot->clinic()->associate($clinic);
        $slot->save();

        AppointmentSlot::factory()->blocked()->create([
            'doctor_id' => $doctor->id,
            'clinic_id' => $clinic->id,
            'slot_date' => $date,
            'start_time' => '09:15:00',
            'end_time' => '10:00:00',
            'block_source' => AppointmentSlotBlockSource::MANUAL,
        ]);

        app(AppointmentSlotGenerator::class)->syncDate(
            $doctor->id,
            $clinic->id,
            $date
        );

        $this->assertDatabaseHas('appointment_slots', [
            'id' => $slot->id,
            'status' => AppointmentSlotStatus::BLOCKED,
            'block_source' => AppointmentSlotBlockSource::SCHEDULE,
        ]);
    }

    public function test_it_does_not_reactivate_overlapping_orphaned_booked_slots(): void
    {
        $doctor = Doctor::factory()->create();
        $clinic = Clinic::factory()->create();

        $doctor->clinics()->attach($clinic->id, [
            'consultation_fee' => 1000,
            'is_active' => true,
        ]);

        $date = now()->next('Monday')->toDateString();

        $schedule = new DoctorSchedule([
            'day_of_week' => 1,
            'start_time' => '09:00',
            'end_time' => '11:00',
            'slot_duration_minutes' => 45,
            'is_active' => true,
        ]);

        $schedule->doctor()->associate($doctor);
        $schedule->clinic()->associate($clinic);
        $schedule->save();

        // Create 02 booked slots without an associated appointment.
        $slot_A = new AppointmentSlot([
            'slot_date' => $date,
            'start_time' => '09:00:00',
            'end_time' => '09:45:00',
            'status' => AppointmentSlotStatus::BOOKED,
        ]);

        $slot_A->doctor()->associate($doctor);
        $slot_A->clinic()->associate($clinic);
        $slot_A->save();

        $slot_B = new AppointmentSlot([
            'slot_date' => $date,
            'start_time' => '09:15:00',
            'end_time' => '10:00:00',
            'status' => AppointmentSlotStatus::BOOKED,
        ]);

        $slot_B->doctor()->associate($doctor);
        $slot_B->clinic()->associate($clinic);
        $slot_B->save();

        app(AppointmentSlotGenerator::class)->syncDate(
            $doctor->id,
            $clinic->id,
            $date
        );

        $availableCount = AppointmentSlot::query()
            ->whereIn('id', [$slot_A->id, $slot_B->id])
            ->where('status', AppointmentSlotStatus::AVAILABLE)
            ->count();

        $this->assertSame(1, $availableCount);
    }

    public function test_it_does_not_generate_slots_that_overlap_with_existing_booked_slots(): void
    {
        $doctor = Doctor::factory()->create();
        $clinic = Clinic::factory()->create();
        $patient = Patient::factory()->create();

        $doctor->clinics()->attach($clinic->id, [
            'consultation_fee' => 1000,
            'is_active' => true,
        ]);

        $date = now()->next('Monday')->toDateString();

        $schedule = new DoctorSchedule([
            'day_of_week' => 1,
            'start_time' => '09:00',
            'end_time' => '11:00',
            'slot_duration_minutes' => 30,
            'is_active' => true,
        ]);

        $schedule->doctor()->associate($doctor);
        $schedule->clinic()->associate($clinic);
        $schedule->save();

        // An existing booked slot overlaps with the desired 09:00–09:30 slot.
        $bookedSlot = new AppointmentSlot([
            'slot_date' => $date,
            'start_time' => '09:00',
            'end_time' => '09:45',
            'status' => AppointmentSlotStatus::BOOKED,
        ]);

        $bookedSlot->doctor()->associate($doctor);
        $bookedSlot->clinic()->associate($clinic);
        $bookedSlot->save();

        Appointment::factory()->confirmed()->create([
            'appointment_slot_id' => $bookedSlot->id,
            'patient_id' => $patient->id,
        ]);

        $createdSlots = app(AppointmentSlotGenerator::class)->syncDate(
            $doctor->id,
            $clinic->id,
            $date
        );

        $this->assertSame(2, $createdSlots);

        $this->assertDatabaseHas('appointment_slots', [
            'id' => $bookedSlot->id,
            'start_time' => '09:00',
            'end_time' => '09:45',
            'status' => 'booked',
        ]);

        $this->assertDatabaseMissing('appointment_slots', [
            'doctor_id' => $doctor->id,
            'clinic_id' => $clinic->id,
            'slot_date' => $date . ' 00:00:00',
            'start_time' => '09:30:00',
        ]);

        $this->assertDatabaseHas('appointment_slots', [
            'doctor_id' => $doctor->id,
            'clinic_id' => $clinic->id,
            'slot_date' => $date . ' 00:00:00',
            'start_time' => '10:00:00',
            'end_time' => '10:30:00',
            'status' => 'available',
        ]);
    }

    public function test_it_does_not_create_duplicate_slots_when_syncing_the_same_date_twice(): void
    {
        $doctor = Doctor::factory()->create();
        $clinic = Clinic::factory()->create();

        $doctor->clinics()->attach($clinic->id, [
            'consultation_fee' => 1000,
            'is_active' => true,
        ]);

        $date = now()->next('Monday')->toDateString();

        $schedule = new DoctorSchedule([
            'day_of_week' => 1,
            'start_time' => '09:00',
            'end_time' => '11:00',
            'slot_duration_minutes' => 30,
            'is_active' => true,
        ]);

        $schedule->doctor()->associate($doctor);
        $schedule->clinic()->associate($clinic);
        $schedule->save();

        $generator = app(AppointmentSlotGenerator::class);

        $firstCreated = $generator->syncDate($doctor->id, $clinic->id, $date);

        $secondCreated = $generator->syncDate($doctor->id, $clinic->id, $date);

        $this->assertSame(4, $firstCreated);
        $this->assertSame(0, $secondCreated);

        $this->assertDatabaseCount('appointment_slots', 4);
    }

    public function test_it_reactivates_schedule_blocked_slots_when_schedule_becomes_active_again(): void
    {
        $doctor = Doctor::factory()->create();
        $clinic = Clinic::factory()->create();

        $doctor->clinics()->attach($clinic->id, [
            'consultation_fee' => 1000,
            'is_active' => true,
        ]);

        $date = now()->next('Monday')->toDateString();

        $schedule = new DoctorSchedule([
            'day_of_week' => 1,
            'start_time' => '09:00',
            'end_time' => '11:00',
            'slot_duration_minutes' => 30,
            'is_active' => true,
        ]);

        $schedule->doctor()->associate($doctor);
        $schedule->clinic()->associate($clinic);
        $schedule->save();

        $generator = app(AppointmentSlotGenerator::class);

        $generator->syncDate($doctor->id, $clinic->id, $date);

        $schedule->update([
            'is_active' => false,
        ]);

        $generator->syncDate($doctor->id, $clinic->id, $date);

        $schedule->update([
            'is_active' => true,
        ]);

        $createdSlots = $generator->syncDate($doctor->id, $clinic->id, $date);

        $this->assertSame(0, $createdSlots);

        $this->assertDatabaseCount('appointment_slots', 4);

        $this->assertDatabaseHas('appointment_slots', [
            'doctor_id' => $doctor->id,
            'clinic_id' => $clinic->id,
            'slot_date' => $date . ' 00:00:00',
            'start_time' => '09:00:00',
            'end_time' => '09:30:00',
            'status' => 'available',
            'block_source' => null,
        ]);
    }

    public function test_it_keeps_manually_blocked_slots_blocked_when_schedule_becomes_active_again(): void
    {
        $doctor = Doctor::factory()->create();
        $clinic = Clinic::factory()->create();

        $doctor->clinics()->attach($clinic->id, [
            'consultation_fee' => 1000,
            'is_active' => true,
        ]);

        $date = now()->next('Monday')->toDateString();

        $schedule = new DoctorSchedule([
            'day_of_week' => 1,
            'start_time' => '09:00',
            'end_time' => '11:00',
            'slot_duration_minutes' => 30,
            'is_active' => true,
        ]);

        $schedule->doctor()->associate($doctor);
        $schedule->clinic()->associate($clinic);
        $schedule->save();

        $generator = app(AppointmentSlotGenerator::class);

        $generator->syncDate($doctor->id, $clinic->id, $date);

        $slot = AppointmentSlot::query()
            ->where('doctor_id', $doctor->id)
            ->where('clinic_id', $clinic->id)
            ->whereDate('slot_date', $date)
            ->where('start_time', '09:00:00')
            ->firstOrFail();

        $slot->update([
            'status' => AppointmentSlotStatus::BLOCKED,
            'block_source' => AppointmentSlotBlockSource::MANUAL,
        ]);

        $schedule->update([
            'is_active' => false,
        ]);

        $generator->syncDate($doctor->id, $clinic->id, $date);

        $schedule->update([
            'is_active' => true,
        ]);

        $generator->syncDate($doctor->id, $clinic->id, $date);

        $this->assertDatabaseHas('appointment_slots', [
            'id' => $slot->id,
            'status' => 'blocked',
            'block_source' => 'manual',
        ]);
    }

    public function test_it_blocks_existing_available_slots_when_schedule_exception_becomes_closed(): void
    {
        $doctor = Doctor::factory()->create();
        $clinic = Clinic::factory()->create();

        $doctor->clinics()->attach($clinic->id, [
            'consultation_fee' => 1000,
            'is_active' => true,
        ]);

        $date = now()->next('Monday')->toDateString();

        $schedule = new DoctorSchedule([
            'day_of_week' => 1,
            'start_time' => '09:00',
            'end_time' => '11:00',
            'slot_duration_minutes' => 30,
            'is_active' => true,
        ]);

        $schedule->doctor()->associate($doctor);
        $schedule->clinic()->associate($clinic);
        $schedule->save();

        $generator = app(AppointmentSlotGenerator::class);

        $this->assertSame(4, $generator->syncDate($doctor->id, $clinic->id, $date));

        $exception = new ScheduleException([
            'exception_date' => $date,
            'type' => ScheduleExceptionType::CLOSED,
        ]);

        $exception->doctor()->associate($doctor);
        $exception->clinic()->associate($clinic);
        $exception->save();

        $this->assertSame(0, $generator->syncDate($doctor->id, $clinic->id, $date));

        $this->assertDatabaseCount('appointment_slots', 4);

        $this->assertDatabaseHas('appointment_slots', [
            'doctor_id' => $doctor->id,
            'clinic_id' => $clinic->id,
            'slot_date' => $date . ' 00:00:00',
            'start_time' => '09:00:00',
            'status' => 'blocked',
            'block_source' => 'schedule',
        ]);
    }

    public function test_it_reactivates_slots_when_closed_exception_is_deleted(): void
    {
        $doctor = Doctor::factory()->create();
        $clinic = Clinic::factory()->create();

        $doctor->clinics()->attach($clinic->id, [
            'consultation_fee' => 1000,
            'is_active' => true,
        ]);

        $date = now()->next('Monday')->toDateString();

        $schedule = new DoctorSchedule([
            'day_of_week' => 1,
            'start_time' => '09:00',
            'end_time' => '11:00',
            'slot_duration_minutes' => 30,
            'is_active' => true,
        ]);

        $schedule->doctor()->associate($doctor);
        $schedule->clinic()->associate($clinic);
        $schedule->save();

        $generator = app(AppointmentSlotGenerator::class);

        $generator->syncDate($doctor->id, $clinic->id, $date);

        $exception = new ScheduleException([
            'exception_date' => $date,
            'type' => ScheduleExceptionType::CLOSED,
        ]);

        $exception->doctor()->associate($doctor);
        $exception->clinic()->associate($clinic);
        $exception->save();

        $generator->syncDate($doctor->id, $clinic->id, $date);

        // Remove the closure exception.
        $exception->delete();

        $createdSlots = $generator->syncDate($doctor->id, $clinic->id, $date);

        $this->assertSame(0, $createdSlots);

        $this->assertDatabaseCount('appointment_slots', 4);

        $this->assertDatabaseHas('appointment_slots', [
            'doctor_id' => $doctor->id,
            'clinic_id' => $clinic->id,
            'slot_date' => $date . ' 00:00:00',
            'start_time' => '09:00:00',
            'status' => 'available',
            'block_source' => null,
        ]);
    }

    public function test_it_updates_existing_slots_when_special_hours_change(): void
    {
        $doctor = Doctor::factory()->create();
        $clinic = Clinic::factory()->create();

        $doctor->clinics()->attach($clinic->id, [
            'consultation_fee' => 1000,
            'is_active' => true,
        ]);

        $date = now()->next('Monday')->toDateString();

        $schedule = new DoctorSchedule([
            'day_of_week' => 1,
            'start_time' => '09:00',
            'end_time' => '15:00',
            'slot_duration_minutes' => 30,
            'is_active' => true,
        ]);

        $schedule->doctor()->associate($doctor);
        $schedule->clinic()->associate($clinic);
        $schedule->save();

        $generator = app(AppointmentSlotGenerator::class);

        $generator->syncDate($doctor->id, $clinic->id, $date);

        $exception = new ScheduleException([
            'exception_date' => $date,
            'type' => ScheduleExceptionType::SPECIAL_HOURS,
            'start_time' => '10:00',
            'end_time' => '12:00',
        ]);

        $exception->doctor()->associate($doctor);
        $exception->clinic()->associate($clinic);
        $exception->save();

        $generator->syncDate($doctor->id, $clinic->id, $date);

        // Change special hours from 10:00–12:00 to 11:00–13:00.
        $exception->update([
            'start_time' => '11:00',
            'end_time' => '13:00',
        ]);

        $createdSlots = $generator->syncDate($doctor->id, $clinic->id, $date);

        $this->assertSame(0, $createdSlots);

        $this->assertDatabaseHas('appointment_slots', [
            'doctor_id' => $doctor->id,
            'clinic_id' => $clinic->id,
            'slot_date' => $date . ' 00:00:00',
            'start_time' => '10:00:00',
            'status' => 'blocked',
            'block_source' => 'schedule',
        ]);

        $this->assertDatabaseHas('appointment_slots', [
            'doctor_id' => $doctor->id,
            'clinic_id' => $clinic->id,
            'slot_date' => $date . ' 00:00:00',
            'start_time' => '11:00:00',
            'status' => 'available',
        ]);

        $this->assertDatabaseHas('appointment_slots', [
            'doctor_id' => $doctor->id,
            'clinic_id' => $clinic->id,
            'slot_date' => $date . ' 00:00:00',
            'start_time' => '12:30:00',
            'status' => 'available',
        ]);
    }

    public function test_it_does_not_reactivate_schedule_blocked_slots_with_active_appointments(): void
    {
        $doctor = Doctor::factory()->create();
        $clinic = Clinic::factory()->create();
        $patient = Patient::factory()->create();

        $doctor->clinics()->attach($clinic->id, [
            'consultation_fee' => 1000,
            'is_active' => true,
        ]);

        $date = now()->next('Monday')->toDateString();

        $schedule = new DoctorSchedule([
            'day_of_week' => 1,
            'start_time' => '09:00',
            'end_time' => '11:00',
            'slot_duration_minutes' => 30,
            'is_active' => true,
        ]);

        $schedule->doctor()->associate($doctor);
        $schedule->clinic()->associate($clinic);
        $schedule->save();

        $generator = app(AppointmentSlotGenerator::class);

        $generator->syncDate($doctor->id, $clinic->id, $date);

        $slot = AppointmentSlot::query()
            ->where('doctor_id', $doctor->id)
            ->where('clinic_id', $clinic->id)
            ->whereDate('slot_date', $date)
            ->where('start_time', '09:00:00')
            ->firstOrFail();

        $slot->update([
            'status' => AppointmentSlotStatus::BLOCKED,
            'block_source' => AppointmentSlotBlockSource::SCHEDULE,
        ]);

        $appointment = new Appointment([
            'status' => AppointmentStatus::CONFIRMED,
            'payment_method' => PaymentMethod::CASH,
            'consultation_fee' => 1000,
        ]);

        $appointment->patient()->associate($patient);
        $appointment->appointmentSlot()->associate($slot);
        $appointment->save();

        // Reactivate the weekly schedule.
        $generator->syncDate($doctor->id, $clinic->id, $date);

        $this->assertDatabaseHas('appointment_slots', [
            'id' => $slot->id,
            'status' => 'blocked',
            'block_source' => 'schedule',
        ]);

        $this->assertDatabaseHas('appointments', [
            'id' => $appointment->id,
            'appointment_slot_id' => $slot->id,
            'status' => 'confirmed',
        ]);
    }

    public function test_it_reactivates_schedule_blocked_slots_when_their_appointments_are_cancelled(): void
    {
        $doctor = Doctor::factory()->create();
        $clinic = Clinic::factory()->create();
        $patient = Patient::factory()->create();

        $doctor->clinics()->attach($clinic->id, [
            'consultation_fee' => 1000,
            'is_active' => true,
        ]);

        $date = now()->next('Monday')->toDateString();

        $schedule = new DoctorSchedule([
            'day_of_week' => 1,
            'start_time' => '09:00',
            'end_time' => '11:00',
            'slot_duration_minutes' => 30,
            'is_active' => true,
        ]);

        $schedule->doctor()->associate($doctor);
        $schedule->clinic()->associate($clinic);
        $schedule->save();

        $generator = app(AppointmentSlotGenerator::class);

        $generator->syncDate($doctor->id, $clinic->id, $date);

        $slot = AppointmentSlot::query()
            ->where('doctor_id', $doctor->id)
            ->where('clinic_id', $clinic->id)
            ->whereDate('slot_date', $date)
            ->where('start_time', '09:00:00')
            ->firstOrFail();

        $slot->update([
            'status' => AppointmentSlotStatus::BLOCKED,
            'block_source' => AppointmentSlotBlockSource::SCHEDULE,
        ]);

        $appointment = new Appointment([
            'status' => AppointmentStatus::CANCELLED,
            'payment_method' => PaymentMethod::CASH,
            'consultation_fee' => 1000,
        ]);

        $appointment->patient()->associate($patient);
        $appointment->appointmentSlot()->associate($slot);
        $appointment->save();

        $generator->syncDate($doctor->id, $clinic->id, $date);

        $this->assertDatabaseHas('appointment_slots', [
            'id' => $slot->id,
            'status' => 'available',
            'block_source' => null,
        ]);

        $this->assertDatabaseHas('appointments', [
            'id' => $appointment->id,
            'appointment_slot_id' => $slot->id,
            'status' => 'cancelled',
        ]);
    }

    public function test_it_does_not_generate_slots_that_overlap_with_manually_blocked_slots(): void
    {
        $doctor = Doctor::factory()->create();
        $clinic = Clinic::factory()->create();

        $doctor->clinics()->attach($clinic->id, [
            'consultation_fee' => 1000,
            'is_active' => true,
        ]);

        $date = now()->next('Monday')->toDateString();

        $schedule = new DoctorSchedule([
            'day_of_week' => 1,
            'start_time' => '09:00',
            'end_time' => '11:00',
            'slot_duration_minutes' => 30,
            'is_active' => true,
        ]);

        $schedule->doctor()->associate($doctor);
        $schedule->clinic()->associate($clinic);
        $schedule->save();

        // A manual block overlaps with the desired 09:00–09:30 slot.
        $blockedSlot = new AppointmentSlot([
            'slot_date' => $date,
            'start_time' => '09:00',
            'end_time' => '09:45',
            'status' => AppointmentSlotStatus::BLOCKED,
            'block_source' => AppointmentSlotBlockSource::MANUAL,
        ]);

        $blockedSlot->doctor()->associate($doctor);
        $blockedSlot->clinic()->associate($clinic);
        $blockedSlot->save();

        $createdSlots = app(AppointmentSlotGenerator::class)->syncDate($doctor->id, $clinic->id, $date);

        $this->assertSame(2, $createdSlots);

        $this->assertDatabaseHas('appointment_slots', [
            'id' => $blockedSlot->id,
            'start_time' => '09:00',
            'end_time' => '09:45',
            'status' => 'blocked',
            'block_source' => 'manual',
        ]);

        $this->assertDatabaseMissing('appointment_slots', [
            'doctor_id' => $doctor->id,
            'clinic_id' => $clinic->id,
            'slot_date' => $date . ' 00:00:00',
            'start_time' => '09:30:00',
        ]);
    }

    public function test_it_does_not_reactivate_schedule_blocked_slots_that_overlap_with_manually_blocked_slots(): void
    {
        $doctor = Doctor::factory()->create();
        $clinic = Clinic::factory()->create();

        $doctor->clinics()->attach($clinic->id, [
            'consultation_fee' => 1000,
            'is_active' => true,
        ]);

        $date = now()->next('Monday')->toDateString();

        $schedule = new DoctorSchedule([
            'day_of_week' => 1,
            'start_time' => '09:00',
            'end_time' => '11:00',
            'slot_duration_minutes' => 30,
            'is_active' => true,
        ]);

        $schedule->doctor()->associate($doctor);
        $schedule->clinic()->associate($clinic);
        $schedule->save();

        $scheduleBlockedSlot = new AppointmentSlot([
            'slot_date' => $date,
            'start_time' => '09:00',
            'end_time' => '09:30',
            'status' => AppointmentSlotStatus::BLOCKED,
            'block_source' => AppointmentSlotBlockSource::SCHEDULE,
        ]);

        $scheduleBlockedSlot->doctor()->associate($doctor);
        $scheduleBlockedSlot->clinic()->associate($clinic);
        $scheduleBlockedSlot->save();

        $manualBlockedSlot = new AppointmentSlot([
            'slot_date' => $date,
            'start_time' => '09:15',
            'end_time' => '09:45',
            'status' => AppointmentSlotStatus::BLOCKED,
            'block_source' => AppointmentSlotBlockSource::MANUAL,
        ]);

        $manualBlockedSlot->doctor()->associate($doctor);
        $manualBlockedSlot->clinic()->associate($clinic);
        $manualBlockedSlot->save();

        $createdSlots = app(AppointmentSlotGenerator::class)->syncDate($doctor->id, $clinic->id, $date);

        $this->assertSame(2, $createdSlots);

        $this->assertDatabaseHas('appointment_slots', [
            'id' => $scheduleBlockedSlot->id,
            'status' => 'blocked',
            'block_source' => 'schedule',
        ]);

        $this->assertDatabaseHas('appointment_slots', [
            'id' => $manualBlockedSlot->id,
            'status' => 'blocked',
            'block_source' => 'manual',
        ]);
    }

    public function test_it_does_not_generate_slots_that_overlap_with_schedule_blocked_slots_with_active_appointments(): void
    {
        $doctor = Doctor::factory()->create();
        $clinic = Clinic::factory()->create();

        $doctor->clinics()->attach($clinic->id, [
            'consultation_fee' => 1000,
            'is_active' => true,
        ]);

        $patient = Patient::factory()->create();

        $date = now()->next('Monday')->toDateString();

        $schedule = new DoctorSchedule([
            'day_of_week' => 1,
            'start_time' => '09:00',
            'end_time' => '11:00',
            'slot_duration_minutes' => 30,
            'is_active' => true,
        ]);

        $schedule->doctor()->associate($doctor);
        $schedule->clinic()->associate($clinic);
        $schedule->save();

        $blockedSlot = new AppointmentSlot([
            'slot_date' => $date,
            'start_time' => '09:00',
            'end_time' => '09:45',
            'status' => AppointmentSlotStatus::BLOCKED,
            'block_source' => AppointmentSlotBlockSource::SCHEDULE,
        ]);

        $blockedSlot->doctor()->associate($doctor);
        $blockedSlot->clinic()->associate($clinic);
        $blockedSlot->save();

        Appointment::factory()->create([
            'appointment_slot_id' => $blockedSlot->id,
            'patient_id' => $patient->id,
            'status' => AppointmentStatus::CONFIRMED,
        ]);

        $createdSlots = app(AppointmentSlotGenerator::class)->syncDate($doctor->id, $clinic->id, $date);

        $this->assertSame(2, $createdSlots);

        $this->assertDatabaseHas('appointment_slots', [
            'id' => $blockedSlot->id,
            'status' => 'blocked',
            'block_source' => 'schedule',
        ]);

        $this->assertDatabaseMissing('appointment_slots', [
            'doctor_id' => $doctor->id,
            'clinic_id' => $clinic->id,
            'slot_date' => $date . ' 00:00:00',
            'start_time' => '09:30:00',
        ]);
    }

    public function test_it_updates_existing_slot_end_time_when_schedule_duration_changes(): void
    {
        $doctor = Doctor::factory()->create();
        $clinic = Clinic::factory()->create();

        $doctor->clinics()->attach($clinic->id, [
            'consultation_fee' => 1000,
            'is_active' => true,
        ]);

        $date = now()->next('Monday')->toDateString();

        $schedule = new DoctorSchedule([
            'day_of_week' => 1,
            'start_time' => '09:00',
            'end_time' => '11:00',
            'slot_duration_minutes' => 30,
            'is_active' => true,
        ]);

        $schedule->doctor()->associate($doctor);
        $schedule->clinic()->associate($clinic);
        $schedule->save();

        $generator = app(AppointmentSlotGenerator::class);

        $generator->syncDate($doctor->id, $clinic->id, $date);

        $slot = AppointmentSlot::query()
            ->where('doctor_id', $doctor->id)
            ->where('clinic_id', $clinic->id)
            ->whereDate('slot_date', $date)
            ->where('start_time', '09:00:00')
            ->firstOrFail();

        $schedule->update([
            'end_time' => '10:30',
        ]);

        $createdSlots = $generator->syncDate($doctor->id, $clinic->id, $date);

        $this->assertSame(0, $createdSlots);

        $this->assertDatabaseHas('appointment_slots', [
            'id' => $slot->id,
            'start_time' => '09:00:00',
            'end_time' => '09:30:00',
            'status' => 'available',
        ]);

        $this->assertDatabaseCount('appointment_slots', 4);
    }

    public function test_it_creates_new_slots_when_schedule_hours_are_extended(): void
    {
        $doctor = Doctor::factory()->create();
        $clinic = Clinic::factory()->create();

        $doctor->clinics()->attach($clinic->id, [
            'consultation_fee' => 1000,
            'is_active' => true,
        ]);

        $date = now()->next('Monday')->toDateString();

        $schedule = new DoctorSchedule([
            'day_of_week' => 1,
            'start_time' => '09:00',
            'end_time' => '10:00',
            'slot_duration_minutes' => 30,
            'is_active' => true,
        ]);

        $schedule->doctor()->associate($doctor);
        $schedule->clinic()->associate($clinic);
        $schedule->save();

        $generator = app(AppointmentSlotGenerator::class);

        $firstCreatedSlots = $generator->syncDate(
            $doctor->id,
            $clinic->id,
            $date
        );

        $schedule->update([
            'end_time' => '11:00',
        ]);

        $secondCreatedSlots = $generator->syncDate($doctor->id, $clinic->id, $date);

        $this->assertSame(2, $firstCreatedSlots);
        $this->assertSame(2, $secondCreatedSlots);
        $this->assertDatabaseCount('appointment_slots', 4);

        $this->assertDatabaseHas('appointment_slots', [
            'doctor_id' => $doctor->id,
            'clinic_id' => $clinic->id,
            'slot_date' => $date . ' 00:00:00',
            'start_time' => '10:00:00',
            'end_time' => '10:30:00',
            'status' => 'available',
        ]);
    }

    public function test_it_resynchronizes_slots_when_slot_duration_changes(): void
    {
        $doctor = Doctor::factory()->create();
        $clinic = Clinic::factory()->create();

        $doctor->clinics()->attach($clinic->id, [
            'consultation_fee' => 1000,
            'is_active' => true,
        ]);

        $date = now()->next('Monday')->toDateString();

        $schedule = new DoctorSchedule([
            'day_of_week' => 1,
            'start_time' => '09:00',
            'end_time' => '11:00',
            'slot_duration_minutes' => 30,
            'is_active' => true,
        ]);

        $schedule->doctor()->associate($doctor);
        $schedule->clinic()->associate($clinic);
        $schedule->save();

        $generator = app(AppointmentSlotGenerator::class);

        $generator->syncDate($doctor->id, $clinic->id, $date);

        $schedule->update([
            'slot_duration_minutes' => 60,
        ]);

        $createdSlots = $generator->syncDate($doctor->id, $clinic->id, $date);

        $this->assertSame(0, $createdSlots);
        $this->assertDatabaseCount('appointment_slots', 4);

        $this->assertDatabaseHas('appointment_slots', [
            'doctor_id' => $doctor->id,
            'clinic_id' => $clinic->id,
            'slot_date' => $date . ' 00:00:00',
            'start_time' => '09:00:00',
            'end_time' => '10:00:00',
            'status' => 'available',
        ]);

        $this->assertDatabaseHas('appointment_slots', [
            'doctor_id' => $doctor->id,
            'clinic_id' => $clinic->id,
            'slot_date' => $date . ' 00:00:00',
            'start_time' => '10:00:00',
            'end_time' => '11:00:00',
            'status' => 'available',
        ]);
    }

    public function test_it_reactivates_slots_when_slot_duration_decreases(): void
    {
        $doctor = Doctor::factory()->create();
        $clinic = Clinic::factory()->create();

        $doctor->clinics()->attach($clinic->id, [
            'consultation_fee' => 1000,
            'is_active' => true,
        ]);

        $date = now()->next('Monday')->toDateString();

        $schedule = new DoctorSchedule([
            'day_of_week' => 1,
            'start_time' => '09:00',
            'end_time' => '11:00',
            'slot_duration_minutes' => 60,
            'is_active' => true,
        ]);

        $schedule->doctor()->associate($doctor);
        $schedule->clinic()->associate($clinic);
        $schedule->save();

        $generator = app(AppointmentSlotGenerator::class);

        $generator->syncDate($doctor->id, $clinic->id, $date);

        $schedule->update([
            'slot_duration_minutes' => 30,
        ]);

        $createdSlots = $generator->syncDate($doctor->id, $clinic->id, $date);

        $this->assertSame(2, $createdSlots);
        $this->assertDatabaseCount('appointment_slots', 4);

        $this->assertDatabaseHas('appointment_slots', [
            'doctor_id' => $doctor->id,
            'clinic_id' => $clinic->id,
            'slot_date' => $date . ' 00:00:00',
            'start_time' => '09:30:00',
            'end_time' => '10:00:00',
            'status' => 'available',
            'block_source' => null,
        ]);

        $this->assertDatabaseHas('appointment_slots', [
            'doctor_id' => $doctor->id,
            'clinic_id' => $clinic->id,
            'slot_date' => $date . ' 00:00:00',
            'start_time' => '10:30:00',
            'end_time' => '11:00:00',
            'status' => 'available',
            'block_source' => null,
        ]);
    }

    public function test_it_resynchronizes_slots_when_schedule_start_time_changes(): void
    {
        $doctor = Doctor::factory()->create();
        $clinic = Clinic::factory()->create();

        $doctor->clinics()->attach($clinic->id, [
            'consultation_fee' => 1000,
            'is_active' => true,
        ]);

        $date = now()->next('Monday')->toDateString();

        $schedule = new DoctorSchedule([
            'day_of_week' => 1,
            'start_time' => '09:00',
            'end_time' => '11:00',
            'slot_duration_minutes' => 30,
            'is_active' => true,
        ]);

        $schedule->doctor()->associate($doctor);
        $schedule->clinic()->associate($clinic);
        $schedule->save();

        $generator = app(AppointmentSlotGenerator::class);

        $generator->syncDate($doctor->id, $clinic->id, $date);

        $schedule->update([
            'start_time' => '10:00',
        ]);

        $createdSlots = $generator->syncDate($doctor->id, $clinic->id, $date);

        $this->assertSame(0, $createdSlots);
        $this->assertDatabaseCount('appointment_slots', 4);

        $this->assertDatabaseHas('appointment_slots', [
            'doctor_id' => $doctor->id,
            'clinic_id' => $clinic->id,
            'slot_date' => $date . ' 00:00:00',
            'start_time' => '09:00:00',
            'status' => 'blocked',
            'block_source' => 'schedule',
        ]);

        $this->assertDatabaseHas('appointment_slots', [
            'doctor_id' => $doctor->id,
            'clinic_id' => $clinic->id,
            'slot_date' => $date . ' 00:00:00',
            'start_time' => '10:00:00',
            'end_time' => '10:30:00',
            'status' => 'available',
        ]);
    }

    public function test_it_reactivates_slots_when_schedule_start_time_moves_earlier(): void
    {
        $doctor = Doctor::factory()->create();
        $clinic = Clinic::factory()->create();

        $doctor->clinics()->attach($clinic->id, [
            'consultation_fee' => 1000,
            'is_active' => true,
        ]);

        $date = now()->next('Monday')->toDateString();

        $schedule = new DoctorSchedule([
            'day_of_week' => 1,
            'start_time' => '10:00',
            'end_time' => '11:00',
            'slot_duration_minutes' => 30,
            'is_active' => true,
        ]);

        $schedule->doctor()->associate($doctor);
        $schedule->clinic()->associate($clinic);
        $schedule->save();

        $generator = app(AppointmentSlotGenerator::class);

        $generator->syncDate($doctor->id, $clinic->id, $date);

        $schedule->update([
            'start_time' => '09:00',
        ]);

        $createdSlots = $generator->syncDate($doctor->id, $clinic->id, $date);

        $this->assertSame(2, $createdSlots);
        $this->assertDatabaseCount('appointment_slots', 4);

        $this->assertDatabaseHas('appointment_slots', [
            'doctor_id' => $doctor->id,
            'clinic_id' => $clinic->id,
            'slot_date' => $date . ' 00:00:00',
            'start_time' => '09:00:00',
            'end_time' => '09:30:00',
            'status' => 'available',
            'block_source' => null,
        ]);

        $this->assertDatabaseHas('appointment_slots', [
            'doctor_id' => $doctor->id,
            'clinic_id' => $clinic->id,
            'slot_date' => $date . ' 00:00:00',
            'start_time' => '09:30:00',
            'end_time' => '10:00:00',
            'status' => 'available',
            'block_source' => null,
        ]);
    }

    public function test_it_blocks_existing_slots_when_a_break_period_is_added(): void
    {
        $doctor = Doctor::factory()->create();
        $clinic = Clinic::factory()->create();

        $doctor->clinics()->attach($clinic->id, [
            'consultation_fee' => 1000,
            'is_active' => true,
        ]);

        $date = now()->next('Monday')->toDateString();

        $schedule = new DoctorSchedule([
            'day_of_week' => 1,
            'start_time' => '09:00',
            'end_time' => '13:00',
            'slot_duration_minutes' => 30,
            'is_active' => true,
        ]);

        $schedule->doctor()->associate($doctor);
        $schedule->clinic()->associate($clinic);
        $schedule->save();

        $generator = app(AppointmentSlotGenerator::class);

        $generator->syncDate($doctor->id, $clinic->id, $date);

        $schedule->update([
            'break_start' => '11:00',
            'break_end' => '12:00',
        ]);

        $createdSlots = $generator->syncDate($doctor->id, $clinic->id, $date);

        $this->assertSame(0, $createdSlots);
        $this->assertDatabaseCount('appointment_slots', 8);

        $this->assertDatabaseHas('appointment_slots', [
            'doctor_id' => $doctor->id,
            'clinic_id' => $clinic->id,
            'slot_date' => $date . ' 00:00:00',
            'start_time' => '11:00:00',
            'status' => 'blocked',
            'block_source' => 'schedule',
        ]);

        $this->assertDatabaseHas('appointment_slots', [
            'doctor_id' => $doctor->id,
            'clinic_id' => $clinic->id,
            'slot_date' => $date . ' 00:00:00',
            'start_time' => '10:30:00',
            'status' => 'available',
        ]);

        $this->assertDatabaseHas('appointment_slots', [
            'doctor_id' => $doctor->id,
            'clinic_id' => $clinic->id,
            'slot_date' => $date . ' 00:00:00',
            'start_time' => '12:00:00',
            'status' => 'available',
        ]);
    }

    public function test_it_reactivates_slots_when_a_break_period_is_removed(): void
    {
        $doctor = Doctor::factory()->create();
        $clinic = Clinic::factory()->create();

        $doctor->clinics()->attach($clinic->id, [
            'consultation_fee' => 1000,
            'is_active' => true,
        ]);

        $date = now()->next('Monday')->toDateString();

        $schedule = new DoctorSchedule([
            'day_of_week' => 1,
            'start_time' => '09:00',
            'end_time' => '13:00',
            'slot_duration_minutes' => 30,
            'break_start' => '11:00',
            'break_end' => '12:00',
            'is_active' => true,
        ]);

        $schedule->doctor()->associate($doctor);
        $schedule->clinic()->associate($clinic);
        $schedule->save();

        $generator = app(AppointmentSlotGenerator::class);

        $generator->syncDate($doctor->id, $clinic->id, $date);

        $schedule->update([
            'break_start' => null,
            'break_end' => null,
        ]);

        $createdSlots = $generator->syncDate($doctor->id, $clinic->id, $date);

        $this->assertSame(2, $createdSlots);
        $this->assertDatabaseCount('appointment_slots', 8);

        $this->assertDatabaseHas('appointment_slots', [
            'doctor_id' => $doctor->id,
            'clinic_id' => $clinic->id,
            'slot_date' => $date . ' 00:00:00',
            'start_time' => '11:00:00',
            'end_time' => '11:30:00',
            'status' => 'available',
            'block_source' => null,
        ]);

        $this->assertDatabaseHas('appointment_slots', [
            'doctor_id' => $doctor->id,
            'clinic_id' => $clinic->id,
            'slot_date' => $date . ' 00:00:00',
            'start_time' => '11:30:00',
            'end_time' => '12:00:00',
            'status' => 'available',
            'block_source' => null,
        ]);
    }

    public function test_it_updates_slots_when_break_period_changes(): void
    {
        $doctor = Doctor::factory()->create();
        $clinic = Clinic::factory()->create();

        $doctor->clinics()->attach($clinic->id, [
            'consultation_fee' => 1000,
            'is_active' => true,
        ]);

        $date = now()->next('Monday')->toDateString();

        $schedule = new DoctorSchedule([
            'day_of_week' => 1,
            'start_time' => '09:00',
            'end_time' => '15:00',
            'slot_duration_minutes' => 30,
            'break_start' => '11:00',
            'break_end' => '12:00',
            'is_active' => true,
        ]);

        $schedule->doctor()->associate($doctor);
        $schedule->clinic()->associate($clinic);
        $schedule->save();

        $generator = app(AppointmentSlotGenerator::class);

        $generator->syncDate($doctor->id, $clinic->id, $date);

        $schedule->update([
            'break_start' => '13:00',
            'break_end' => '14:00',
        ]);

        $createdSlots = $generator->syncDate($doctor->id, $clinic->id, $date);

        $this->assertSame(2, $createdSlots);
        $this->assertDatabaseCount('appointment_slots', 12);

        $this->assertDatabaseHas('appointment_slots', [
            'doctor_id' => $doctor->id,
            'clinic_id' => $clinic->id,
            'slot_date' => $date . ' 00:00:00',
            'start_time' => '11:00:00',
            'end_time' => '11:30:00',
            'status' => 'available',
            'block_source' => null,
        ]);

        $this->assertDatabaseHas('appointment_slots', [
            'doctor_id' => $doctor->id,
            'clinic_id' => $clinic->id,
            'slot_date' => $date . ' 00:00:00',
            'start_time' => '13:00:00',
            'status' => 'blocked',
            'block_source' => 'schedule',
        ]);
    }

    public function test_it_does_not_modify_booked_slots_when_a_break_period_is_added(): void
    {
        $doctor = Doctor::factory()->create();
        $clinic = Clinic::factory()->create();

        $doctor->clinics()->attach($clinic->id, [
            'consultation_fee' => 1000,
            'is_active' => true,
        ]);

        $patient = Patient::factory()->create();

        $date = now()->next('Monday')->toDateString();

        $schedule = new DoctorSchedule([
            'day_of_week' => 1,
            'start_time' => '09:00',
            'end_time' => '13:00',
            'slot_duration_minutes' => 30,
            'is_active' => true,
        ]);

        $schedule->doctor()->associate($doctor);
        $schedule->clinic()->associate($clinic);
        $schedule->save();

        $generator = app(AppointmentSlotGenerator::class);

        $generator->syncDate($doctor->id, $clinic->id, $date);

        $bookedSlot = AppointmentSlot::query()
            ->where('doctor_id', $doctor->id)
            ->where('clinic_id', $clinic->id)
            ->whereDate('slot_date', $date)
            ->where('start_time', '11:00:00')
            ->firstOrFail();

        $bookedSlot->update([
            'status' => AppointmentSlotStatus::BOOKED,
        ]);

        Appointment::factory()->create([
            'appointment_slot_id' => $bookedSlot->id,
            'patient_id' => $patient->id,
            'status' => AppointmentStatus::CONFIRMED,
        ]);

        $schedule->update([
            'break_start' => '11:00',
            'break_end' => '12:00',
        ]);

        $createdSlots = $generator->syncDate($doctor->id, $clinic->id, $date);

        $this->assertSame(0, $createdSlots);

        $this->assertDatabaseHas('appointment_slots', [
            'id' => $bookedSlot->id,
            'start_time' => '11:00:00',
            'end_time' => '11:30:00',
            'status' => 'booked',
        ]);
    }

    public function test_it_does_not_modify_manually_blocked_slots_when_a_break_period_is_added(): void
    {
        $doctor = Doctor::factory()->create();
        $clinic = Clinic::factory()->create();

        $doctor->clinics()->attach($clinic->id, [
            'consultation_fee' => 1000,
            'is_active' => true,
        ]);

        $date = now()->next('Monday')->toDateString();

        $schedule = new DoctorSchedule([
            'day_of_week' => 1,
            'start_time' => '09:00',
            'end_time' => '13:00',
            'slot_duration_minutes' => 30,
            'is_active' => true,
        ]);

        $schedule->doctor()->associate($doctor);
        $schedule->clinic()->associate($clinic);
        $schedule->save();

        $generator = app(AppointmentSlotGenerator::class);

        $generator->syncDate($doctor->id, $clinic->id, $date);

        $manualBlockedSlot = AppointmentSlot::query()
            ->where('doctor_id', $doctor->id)
            ->where('clinic_id', $clinic->id)
            ->whereDate('slot_date', $date)
            ->where('start_time', '11:00:00')
            ->firstOrFail();

        $manualBlockedSlot->update([
            'status' => AppointmentSlotStatus::BLOCKED,
            'block_source' => AppointmentSlotBlockSource::MANUAL,
        ]);

        $schedule->update([
            'break_start' => '11:00',
            'break_end' => '12:00',
        ]);

        $createdSlots = $generator->syncDate($doctor->id, $clinic->id, $date);

        $this->assertSame(0, $createdSlots);

        $this->assertDatabaseHas('appointment_slots', [
            'id' => $manualBlockedSlot->id,
            'start_time' => '11:00:00',
            'end_time' => '11:30:00',
            'status' => 'blocked',
            'block_source' => 'manual',
        ]);
    }

    public function test_it_throws_an_exception_when_slot_duration_is_zero(): void
    {
        $doctor = Doctor::factory()->create();
        $clinic = Clinic::factory()->create();

        $doctor->clinics()->attach($clinic->id, [
            'consultation_fee' => 1000,
            'is_active' => true,
        ]);

        $date = now()->next('Monday')->toDateString();

        $schedule = new DoctorSchedule([
            'day_of_week' => 1,
            'start_time' => '09:00',
            'end_time' => '11:00',
            'slot_duration_minutes' => 0,
            'is_active' => true,
        ]);

        $schedule->doctor()->associate($doctor);
        $schedule->clinic()->associate($clinic);
        $schedule->save();

        $this->expectException(\InvalidArgumentException::class);

        app(AppointmentSlotGenerator::class)->syncDate($doctor->id, $clinic->id, $date);
    }

    public function test_it_throws_an_exception_when_schedule_end_time_equals_start_time(): void
    {
        $doctor = Doctor::factory()->create();
        $clinic = Clinic::factory()->create();

        $doctor->clinics()->attach($clinic->id, [
            'consultation_fee' => 1000,
            'is_active' => true,
        ]);

        $date = now()->next('Monday')->toDateString();

        $schedule = new DoctorSchedule([
            'day_of_week' => 1,
            'start_time' => '09:00',
            'end_time' => '09:00',
            'slot_duration_minutes' => 30,
            'is_active' => true,
        ]);

        $schedule->doctor()->associate($doctor);
        $schedule->clinic()->associate($clinic);
        $schedule->save();

        $this->expectException(\InvalidArgumentException::class);

        app(AppointmentSlotGenerator::class)->syncDate($doctor->id, $clinic->id, $date);
    }

    public function test_it_does_not_generate_a_partial_slot_at_the_end_of_the_schedule(): void
    {
        $doctor = Doctor::factory()->create();
        $clinic = Clinic::factory()->create();

        $doctor->clinics()->attach($clinic->id, [
            'consultation_fee' => 1000,
            'is_active' => true,
        ]);

        $date = now()->next('Monday')->toDateString();

        $schedule = new DoctorSchedule([
            'day_of_week' => 1,
            'start_time' => '09:00',
            'end_time' => '10:50',
            'slot_duration_minutes' => 30,
            'is_active' => true,
        ]);

        $schedule->doctor()->associate($doctor);
        $schedule->clinic()->associate($clinic);
        $schedule->save();

        $created = app(AppointmentSlotGenerator::class)->syncDate($doctor->id, $clinic->id, $date);

        $this->assertSame(3, $created);

        $this->assertDatabaseMissing('appointment_slots', [
            'doctor_id' => $doctor->id,
            'clinic_id' => $clinic->id,
            'slot_date' => $date . ' 00:00:00',
            'start_time' => '10:30:00',
        ]);
    }

    public function test_it_generates_slots_for_all_scheduled_days_in_the_date_range(): void
    {
        $doctor = Doctor::factory()->create();
        $clinic = Clinic::factory()->create();

        $doctor->clinics()->attach($clinic->id, [
            'consultation_fee' => 1000,
            'is_active' => true,
        ]);

        $monday = Carbon::parse('2026-11-23');
        $wednesday = Carbon::parse('2026-11-25');

        foreach ([1, 3] as $dayOfWeek) {
            $schedule = new DoctorSchedule([
                'day_of_week' => $dayOfWeek,
                'start_time' => '09:00',
                'end_time' => '11:00',
                'slot_duration_minutes' => 30,
                'is_active' => true,
            ]);

            $schedule->doctor()->associate($doctor);
            $schedule->clinic()->associate($clinic);
            $schedule->save();
        }

        $created = app(AppointmentSlotGenerator::class)->generate(
            $monday->toDateString(),
            $wednesday->toDateString()
        );

        $this->assertSame(8, $created);

        $this->assertSame(4, AppointmentSlot::whereDate(
            'slot_date',
            $monday->toDateString()
        )->count());

        $this->assertSame(4, AppointmentSlot::whereDate(
            'slot_date',
            $wednesday->toDateString()
        )->count());
    }

    public function test_it_generates_slots_when_start_date_and_end_date_are_the_same(): void
    {
        $doctor = Doctor::factory()->create();
        $clinic = Clinic::factory()->create();

        $doctor->clinics()->attach($clinic->id, [
            'consultation_fee' => 1000,
            'is_active' => true,
        ]);

        $date = Carbon::parse('2026-11-23');

        $schedule = new DoctorSchedule([
            'day_of_week' => 1,
            'start_time' => '09:00',
            'end_time' => '11:00',
            'slot_duration_minutes' => 30,
            'is_active' => true,
        ]);

        $schedule->doctor()->associate($doctor);
        $schedule->clinic()->associate($clinic);
        $schedule->save();

        $created = app(AppointmentSlotGenerator::class)->generate(
            $date->toDateString(),
            $date->toDateString()
        );

        $this->assertSame(4, $created);

        $this->assertSame(4, AppointmentSlot::whereDate(
            'slot_date',
            $date->toDateString()
        )->count());
    }

    public function test_it_throws_an_exception_when_end_date_is_before_start_date(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        app(AppointmentSlotGenerator::class)->generate('2026-11-25', '2026-11-23');
    }

    public function test_it_does_not_create_duplicate_slots_when_generating_the_same_date_range_twice(): void
    {
        $doctor = Doctor::factory()->create();
        $clinic = Clinic::factory()->create();

        $doctor->clinics()->attach($clinic->id, [
            'consultation_fee' => 1000,
            'is_active' => true,
        ]);

        $date = Carbon::parse('2026-11-23')->toDateString();

        $schedule = new DoctorSchedule([
            'day_of_week' => 1,
            'start_time' => '09:00',
            'end_time' => '11:00',
            'slot_duration_minutes' => 30,
            'is_active' => true,
        ]);

        $schedule->doctor()->associate($doctor);
        $schedule->clinic()->associate($clinic);
        $schedule->save();

        $generator = app(AppointmentSlotGenerator::class);

        $firstRun = $generator->generate($date, $date);
        $secondRun = $generator->generate($date, $date);

        $this->assertSame(4, $firstRun);
        $this->assertSame(0, $secondRun);

        $this->assertSame(4, AppointmentSlot::whereDate(
            'slot_date',
            $date
        )->count());
    }

    public function test_it_blocks_existing_slots_for_inactive_schedules_during_generation(): void
    {
        $doctor = Doctor::factory()->create();
        $clinic = Clinic::factory()->create();

        $doctor->clinics()->attach($clinic->id, [
            'consultation_fee' => 1000,
            'is_active' => true,
        ]);

        $date = Carbon::parse('2026-11-23')->toDateString();

        $schedule = new DoctorSchedule([
            'day_of_week' => 1,
            'start_time' => '09:00',
            'end_time' => '11:00',
            'slot_duration_minutes' => 30,
            'is_active' => true,
        ]);

        $schedule->doctor()->associate($doctor);
        $schedule->clinic()->associate($clinic);
        $schedule->save();

        $generator = app(AppointmentSlotGenerator::class);

        $this->assertSame(4, $generator->generate($date, $date));

        $schedule->update(['is_active' => false]);

        $this->assertSame(0, $generator->generate($date, $date));

        $this->assertSame(4, AppointmentSlot::whereDate(
            'slot_date',
            $date
        )->where('status', AppointmentSlotStatus::BLOCKED->value)
            ->where('block_source', AppointmentSlotBlockSource::SCHEDULE->value)
            ->count());
    }

    public function test_it_generates_slots_for_multiple_doctors_and_clinics_on_the_same_day(): void
    {
        $doctorOne = Doctor::factory()->create();
        $clinicOne = Clinic::factory()->create();

        $doctorTwo = Doctor::factory()->create();
        $clinicTwo = Clinic::factory()->create();

        $doctorOne->clinics()->attach($clinicOne->id, [
            'consultation_fee' => 1000,
            'is_active' => true,
        ]);

        $doctorTwo->clinics()->attach($clinicTwo->id, [
            'consultation_fee' => 1200,
            'is_active' => true,
        ]);

        $date = Carbon::parse('2026-11-23')->toDateString();

        foreach ([[$doctorOne, $clinicOne], [$doctorTwo, $clinicTwo]] as [$doctor, $clinic]) {
            $schedule = new DoctorSchedule([
                'day_of_week' => 1,
                'start_time' => '09:00',
                'end_time' => '11:00',
                'slot_duration_minutes' => 30,
                'is_active' => true,
            ]);

            $schedule->doctor()->associate($doctor);
            $schedule->clinic()->associate($clinic);
            $schedule->save();
        }

        $created = app(AppointmentSlotGenerator::class)->generate($date, $date);

        $this->assertSame(8, $created);

        $this->assertSame(4, AppointmentSlot::where('doctor_id', $doctorOne->id)
            ->where('clinic_id', $clinicOne->id)
            ->whereDate('slot_date', $date)
            ->count());

        $this->assertSame(4, AppointmentSlot::where('doctor_id', $doctorTwo->id)
            ->where('clinic_id', $clinicTwo->id)
            ->whereDate('slot_date', $date)
            ->count());
    }

}
