<?php

namespace Tests\Feature\Schedules;

use App\Enums\AppointmentSlotStatus;
use App\Enums\AppointmentStatus;
use App\Enums\AppointmentSlotBlockSource;
use App\Enums\ScheduleExceptionType;
use App\Models\Appointment;
use App\Models\AppointmentSlot;
use App\Models\Doctor;
use App\Models\DoctorSchedule;
use App\Models\Clinic;
use App\Models\Patient;
use App\Models\ScheduleException;
use App\Services\AppointmentSlotGenerator;
use App\Services\ScheduleExceptionService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;


class ScheduleExceptionServiceTest extends TestCase
{
    use RefreshDatabase;

    private Doctor $doctor;
    private Clinic $clinic;
    private Patient $patient;

    private DoctorSchedule $schedule;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-11-27 08:00:00');

        $this->doctor = Doctor::factory()->create();
        $this->clinic = Clinic::factory()->create();
        $this->patient = Patient::factory()->create();

        $this->doctor->clinics()->attach($this->clinic->id, [
            'consultation_fee' => 0,
            'is_active' => true,
        ]);

        $this->schedule = new DoctorSchedule([
            'day_of_week' => 2,// Tusday
            'start_time' => '09:00',
            'end_time' => '11:00',
            'slot_duration_minutes' => 30,
            'is_active' => true,
        ]);

        $this->schedule->doctor()->associate($this->doctor);
        $this->schedule->clinic()->associate($this->clinic);
        $this->schedule->save();
    }

    protected function tearDown(): void
    {
        parent::tearDown();

        Carbon::setTestNow();
    }


    // Create
    public function test_it_creates_a_closed_schedule_exception(): void
    {
        $service = app(ScheduleExceptionService::class);

        $exception = $service->create($this->doctor, $this->clinic, [
            'exception_date' => now('Africa/Algiers')->addDay()->toDateString(),
            'type' => 'closed',
            'reason' => 'Public holiday',
        ]);

        $this->assertInstanceOf(ScheduleException::class, $exception);

        $this->assertTrue(
            ScheduleException::query()
                ->whereKey($exception->id)
                ->where('doctor_id', $this->doctor->id)
                ->where('clinic_id', $this->clinic->id)
                ->whereDate('exception_date', now('Africa/Algiers')->addDay()->toDateString())
                ->where('type', 'closed')
                ->where('reason', 'Public holiday')
                ->exists()
        );
    }
    
    public function test_it_blocks_available_slots_when_a_closed_exception_is_created(): void
    {
        $generator = app(AppointmentSlotGenerator::class);

        $date = '2026-12-01';

        $generator->syncDate($this->doctor->id, $this->clinic->id, $date);

        $service = app(ScheduleExceptionService::class);

        $service->create($this->doctor, $this->clinic, [
            'exception_date' => $date,
            'type' => 'closed',
            'reason' => 'Public holiday',
        ]);

        $this->assertSame(
            0,
            AppointmentSlot::query()
                ->where('doctor_id', $this->doctor->id)
                ->where('clinic_id', $this->clinic->id)
                ->whereDate('slot_date', $date)
                ->where('status', AppointmentSlotStatus::AVAILABLE)
                ->count()
        );

        $this->assertGreaterThan(
            0,
            AppointmentSlot::query()
                ->where('doctor_id', $this->doctor->id)
                ->where('clinic_id', $this->clinic->id)
                ->whereDate('slot_date', $date)
                ->where('status', AppointmentSlotStatus::BLOCKED)
                ->where('block_source', AppointmentSlotBlockSource::SCHEDULE)
                ->count()
        );
    }

    public function test_it_does_not_modify_booked_slots_when_a_closed_exception_is_created(): void
    {
        $date = '2026-12-01';

        $generator = app(AppointmentSlotGenerator::class);

        $generator->syncDate($this->doctor->id, $this->clinic->id, $date);

        $bookedSlot = AppointmentSlot::query()
            ->where('doctor_id', $this->doctor->id)
            ->where('clinic_id', $this->clinic->id)
            ->whereDate('slot_date', $date)
            ->where('start_time', '10:00:00')
            ->firstOrFail();

        $bookedSlot->update([
            'status' => AppointmentSlotStatus::BOOKED,
        ]);

        Appointment::factory()->create([
            'appointment_slot_id' => $bookedSlot->id,
            'patient_id' => $this->patient->id,
            'status' => AppointmentStatus::CONFIRMED,
        ]);

        $service = app(ScheduleExceptionService::class);

        $service->create($this->doctor, $this->clinic, [
            'exception_date' => $date,
            'type' => 'closed',
            'reason' => 'Public holiday',
        ]);

        $this->assertDatabaseHas('appointment_slots', [
            'id' => $bookedSlot->id,
            'start_time' => '10:00:00',
            'end_time' => '10:30:00',
            'status' => 'booked',
        ]);
    }

    public function test_it_preserves_manually_blocked_slots_when_a_closed_exception_is_created(): void
    {
        $date = '2026-12-01';

        $generator = app(AppointmentSlotGenerator::class);
        $generator->syncDate($this->doctor->id, $this->clinic->id, $date);

        $manualBlockedSlot = AppointmentSlot::query()
            ->where('doctor_id', $this->doctor->id)
            ->where('clinic_id', $this->clinic->id)
            ->whereDate('slot_date', $date)
            ->where('start_time', '10:00:00')
            ->firstOrFail();

        $manualBlockedSlot->update([
            'status' => AppointmentSlotStatus::BLOCKED,
            'block_source' => AppointmentSlotBlockSource::MANUAL,
        ]);

        $service = app(ScheduleExceptionService::class);

        $service->create($this->doctor, $this->clinic, [
            'exception_date' => $date,
            'type' => 'closed',
            'reason' => 'Public holiday',
        ]);

        $this->assertDatabaseHas('appointment_slots', [
            'id' => $manualBlockedSlot->id,
            'status' => 'blocked',
            'block_source' => 'manual',
        ]);
    }

    public function test_it_does_not_allow_special_hours_without_an_active_weekly_schedule(): void
    {
        $service = app(ScheduleExceptionService::class);

        $this->expectException(\InvalidArgumentException::class);

        $service->create($this->doctor, $this->clinic, [
            'exception_date' => now('Africa/Algiers')->addDay()->toDateString(),
            'type' => 'special_hours',
            'start_time' => '10:00',
            'end_time' => '14:00',
        ]);
    }

    public function test_it_allows_special_hours_with_an_active_weekly_schedule(): void
    {
        $this->schedule->fill([
            'end_time' => '17:00',
        ]);

        $service = app(ScheduleExceptionService::class);

        $exception = $service->create($this->doctor, $this->clinic, [
            'exception_date' => '2026-12-01',
            'type' => 'special_hours',
            'start_time' => '10:00',
            'end_time' => '14:00',
        ]);

        $this->assertInstanceOf(ScheduleException::class, $exception);

        $this->assertSame(
            ScheduleExceptionType::SPECIAL_HOURS,
            $exception->type
        );
    }

    public function test_it_uses_special_hours_instead_of_weekly_schedule(): void
    {
        $this->schedule->fill([
            'end_time' => '17:00',
            'slot_duration_minutes' => 60,
            'break_start' => '12:00',
            'break_end' => '13:00',
        ]);

        $this->schedule->save();

        $service = app(ScheduleExceptionService::class);

        $service->create($this->doctor, $this->clinic, [
            'exception_date' => '2026-12-01',
            'type' => 'special_hours',
            'start_time' => '10:00',
            'end_time' => '14:00',
        ]);

        $slots = AppointmentSlot::query()
            ->where('doctor_id', $this->doctor->id)
            ->where('clinic_id', $this->clinic->id)
            ->whereDate('slot_date', '2026-12-01')
            ->where('status', AppointmentSlotStatus::AVAILABLE)
            ->orderBy('start_time')
            ->get();

        $this->assertSame(
            ['10:00:00', '11:00:00', '12:00:00', '13:00:00'],
            $slots->pluck('start_time')->all()
        );
    }

    public function test_it_does_not_allow_special_hours_with_an_inactive_weekly_schedule(): void
    {
        $this->schedule->fill([
            'end_time' => '17:00',
            'is_active' => false,
        ]);

        $this->schedule->save();

        $service = app(ScheduleExceptionService::class);

        $this->expectException(\InvalidArgumentException::class);

        $service->create($this->doctor, $this->clinic, [
            'exception_date' => '2026-12-01',
            'type' => 'special_hours',
            'start_time' => '10:00',
            'end_time' => '14:00',
        ]);
    }

    public function test_it_does_not_allow_special_hours_for_a_different_weekday(): void
    {
        $this->schedule->fill([
            'day_of_week' => 3, // Wednesday
            'end_time' => '17:00',
        ]);

        $this->schedule->save();

        $service = app(ScheduleExceptionService::class);

        $this->expectException(\InvalidArgumentException::class);

        $service->create($this->doctor, $this->clinic, [
            'exception_date' => '2026-12-01', // Tuesday
            'type' => 'special_hours',
            'start_time' => '10:00',
            'end_time' => '14:00',
        ]);
    }

    public function test_it_does_not_allow_duplicate_schedule_exceptions(): void
    {
        $service = app(ScheduleExceptionService::class);

        $service->create($this->doctor, $this->clinic, [
            'exception_date' => '2026-12-01',
            'type' => 'closed',
            'reason' => 'Public holiday',
        ]);

        $this->expectException(\Illuminate\Database\QueryException::class);

        $service->create($this->doctor, $this->clinic, [
            'exception_date' => '2026-12-01',
            'type' => 'closed',
            'reason' => 'Another reason',
        ]);
    }

    public function test_it_does_not_create_special_hours_when_end_time_is_before_start_time(): void
    {
        $this->schedule->fill([
            'end_time' => '17:00',
        ]);

        $this->schedule->save();

        $service = app(ScheduleExceptionService::class);

        $this->expectException(\InvalidArgumentException::class);

        $service->create($this->doctor, $this->clinic, [
            'exception_date' => '2026-12-01',
            'type' => 'special_hours',
            'start_time' => '14:00',
            'end_time' => '10:00',
        ]);
    }    

    // Update
    public function test_it_updates_the_reason_of_a_schedule_exception(): void
    {
        $service = app(ScheduleExceptionService::class);

        $exception = $service->create($this->doctor, $this->clinic, [
            'exception_date' => '2026-12-01',
            'type' => 'closed',
            'reason' => 'Public holiday',
        ]);

        $updatedException = $service->update($exception, [
            'reason' => 'Doctor is unavailable',
        ]);

        $this->assertSame('Doctor is unavailable', $updatedException->reason);
        $this->assertSame(ScheduleExceptionType::CLOSED, $updatedException->type);
        $this->assertSame('2026-12-01', $updatedException->exception_date->toDateString());
    }

    public function test_it_syncs_slots_when_a_closed_exception_is_updated_to_special_hours(): void
    {
        $this->schedule->fill([
            'slot_duration_minutes' => 60,
            'end_time' => '17:00',
        ]);

        $this->schedule->save();

        $generator = app(AppointmentSlotGenerator::class);
        $generator->syncDate($this->doctor->id, $this->clinic->id, '2026-12-01');

        $service = app(ScheduleExceptionService::class);

        $exception = $service->create($this->doctor, $this->clinic, [
            'exception_date' => '2026-12-01',
            'type' => 'closed',
        ]);

        $updatedException = $service->update($exception, [
            'type' => 'special_hours',
            'start_time' => '10:00',
            'end_time' => '14:00',
        ]);

        $this->assertSame(ScheduleExceptionType::SPECIAL_HOURS, $updatedException->type);

        $availableSlots = AppointmentSlot::query()
            ->where('doctor_id', $this->doctor->id)
            ->where('clinic_id', $this->clinic->id)
            ->whereDate('slot_date', '2026-12-01')
            ->where('status', AppointmentSlotStatus::AVAILABLE)
            ->orderBy('start_time')
            ->pluck('start_time')
            ->all();

        $this->assertSame(['10:00:00', '11:00:00', '12:00:00', '13:00:00'], $availableSlots);
    }

    public function test_it_blocks_available_slots_when_special_hours_are_updated_to_closed(): void
    {
        $this->schedule->fill([
            'slot_duration_minutes' => 60,
            'end_time' => '17:00',
        ]);

        $this->schedule->save();

        $service = app(ScheduleExceptionService::class);

        $exception = $service->create($this->doctor, $this->clinic, [
            'exception_date' => '2026-12-01',
            'type' => 'special_hours',
            'start_time' => '10:00',
            'end_time' => '14:00',
        ]);

        $service->update($exception, [
            'type' => 'closed',
            'start_time' => null,
            'end_time' => null,
        ]);

        $availableCount = AppointmentSlot::query()
            ->where('doctor_id', $this->doctor->id)
            ->where('clinic_id', $this->clinic->id)
            ->whereDate('slot_date', '2026-12-01')
            ->where('status', AppointmentSlotStatus::AVAILABLE)
            ->count();

        $this->assertSame(0, $availableCount);

        $blockedCount = AppointmentSlot::query()
            ->where('doctor_id', $this->doctor->id)
            ->where('clinic_id', $this->clinic->id)
            ->whereDate('slot_date', '2026-12-01')
            ->where('status', AppointmentSlotStatus::BLOCKED)
            ->where('block_source', AppointmentSlotBlockSource::SCHEDULE)
            ->count();

        $this->assertGreaterThan(0, $blockedCount);
    }

    public function test_it_does_not_allow_updating_to_special_hours_without_an_active_weekly_schedule(): void
    {
        $service = app(ScheduleExceptionService::class);

        $exception = $service->create($this->doctor, $this->clinic, [
            'exception_date' => '2026-12-02',
            'type' => 'closed',
        ]);

        $this->expectException(\InvalidArgumentException::class);

        $service->update($exception, [
            'type' => 'special_hours',
            'start_time' => '10:00',
            'end_time' => '14:00',
        ]);
    }

    public function test_it_does_not_allow_updating_to_special_hours_with_an_inactive_weekly_schedule(): void
    {
        $this->schedule->fill([
            'end_time' => '17:00',
            'is_active' => false,
        ]);

        $this->schedule->save();

        $service = app(ScheduleExceptionService::class);

        $exception = $service->create($this->doctor, $this->clinic, [
            'exception_date' => '2026-12-01',
            'type' => 'closed',
        ]);

        $this->expectException(\InvalidArgumentException::class);

        $service->update($exception, [
            'type' => 'special_hours',
            'start_time' => '10:00',
            'end_time' => '14:00',
        ]);
    }

    public function test_it_preserves_booked_slots_when_a_special_hours_exception_is_updated_to_closed(): void
    {
        $this->schedule->fill([
            'end_time' => '17:00',
        ]);

        $this->schedule->save();

        $service = app(ScheduleExceptionService::class);

        $exception = $service->create($this->doctor, $this->clinic, [
            'exception_date' => '2026-12-01',
            'type' => 'special_hours',
            'start_time' => '10:00',
            'end_time' => '14:00',
        ]);

        $bookedSlot = AppointmentSlot::query()
            ->where('doctor_id', $this->doctor->id)
            ->where('clinic_id', $this->clinic->id)
            ->whereDate('slot_date', '2026-12-01')
            ->where('start_time', '10:00:00')
            ->firstOrFail();

        $bookedSlot->update([
            'status' => AppointmentSlotStatus::BOOKED,
        ]);

        Appointment::factory()->create([
            'appointment_slot_id' => $bookedSlot->id,
            'patient_id' => $this->patient->id,
            'status' => AppointmentStatus::CONFIRMED,
        ]);

        $service->update($exception, [
            'type' => 'closed',
            'start_time' => null,
            'end_time' => null,
        ]);

        $this->assertDatabaseHas('appointment_slots', [
            'id' => $bookedSlot->id,
            'status' => 'booked',
        ]);
    }

    public function test_it_preserves_manually_blocked_slots_when_a_special_hours_exception_is_updated_to_closed(): void
    {
        $this->schedule->fill([
            'end_time' => '17:00',
            'slot_duration_minutes' => 60,
        ]);

        $this->schedule->save();

        $service = app(ScheduleExceptionService::class);

        $exception = $service->create($this->doctor, $this->clinic, [
            'exception_date' => '2026-12-01',
            'type' => 'special_hours',
            'start_time' => '10:00',
            'end_time' => '14:00',
        ]);

        $slot = AppointmentSlot::query()
            ->where('doctor_id', $this->doctor->id)
            ->where('clinic_id', $this->clinic->id)
            ->whereDate('slot_date', '2026-12-01')
            ->where('start_time', '11:00:00')
            ->firstOrFail();

        $slot->update([
            'status' => AppointmentSlotStatus::BLOCKED,
            'block_source' => AppointmentSlotBlockSource::MANUAL,
        ]);

        $service->update($exception, [
            'type' => 'closed',
            'start_time' => null,
            'end_time' => null,
        ]);

        $this->assertDatabaseHas('appointment_slots', [
            'id' => $slot->id,
            'status' => 'blocked',
            'block_source' => 'manual',
        ]);
    }

    public function test_it_does_not_allow_changing_exception_date(): void
    {
        $exception = new ScheduleException([
            'exception_date' => '2026-12-01',
            'type' => 'closed',
            'reason' => 'Public holiday',
        ]);

        $exception->doctor()->associate($this->doctor);
        $exception->clinic()->associate($this->clinic);
        $exception->save();

        $service = app(ScheduleExceptionService::class);

        $this->expectException(\InvalidArgumentException::class);

        $service->update($exception, [
            'exception_date' => '2026-12-02',
        ]);
    }

    public function test_it_does_not_update_closed_exception_to_special_hours_without_active_schedule(): void
    {
        $exception = new ScheduleException([
            'exception_date' => '2026-12-02',
            'type' => 'closed',
            'reason' => 'Public holiday',
        ]);

        $exception->doctor()->associate($this->doctor);
        $exception->clinic()->associate($this->clinic);
        $exception->save();

        $service = app(ScheduleExceptionService::class);

        $this->expectException(\InvalidArgumentException::class);

        $service->update($exception, [
            'type' => 'special_hours',
            'start_time' => '10:00',
            'end_time' => '14:00',
        ]);
    }

    public function test_it_allows_updating_special_hours_to_closed_without_active_schedule(): void
    {
        $exception = new ScheduleException([
            'exception_date' => '2026-12-01',
            'type' => 'special_hours',
            'start_time' => '10:00',
            'end_time' => '14:00',
        ]);

        $exception->doctor()->associate($this->doctor);
        $exception->clinic()->associate($this->clinic);
        $exception->save();

        $service = app(ScheduleExceptionService::class);

        $updatedException = $service->update($exception, [
            'type' => 'closed',
            'start_time' => null,
            'end_time' => null,
        ]);

        $this->assertSame(
            ScheduleExceptionType::CLOSED,
            $updatedException->type
        );
    }

    public function test_it_syncs_slots_when_special_hours_are_updated(): void
    {
        $this->schedule->fill([
            'end_time' => '17:00',
        ]);

        $this->schedule->save();

        $exception = new ScheduleException([
            'exception_date' => '2026-12-01',
            'type' => 'special_hours',
            'start_time' => '10:00',
            'end_time' => '14:00',
        ]);

        $exception->doctor()->associate($this->doctor);
        $exception->clinic()->associate($this->clinic);
        $exception->save();

        $generator = app(AppointmentSlotGenerator::class);

        $generator->syncDate(
            $this->doctor->id,
            $this->clinic->id,
            '2026-12-01'
        );

        $service = app(ScheduleExceptionService::class);

        $service->update($exception, [
            'start_time' => '11:00',
            'end_time' => '15:00',
        ]);

        $this->assertTrue(
            AppointmentSlot::query()
                ->where('doctor_id', $this->doctor->id)
                ->where('clinic_id', $this->clinic->id)
                ->whereDate('slot_date', '2026-12-01')
                ->where('start_time', '11:00:00')
                ->where('status', AppointmentSlotStatus::AVAILABLE)
                ->exists()
        );

        $this->assertTrue(
            AppointmentSlot::query()
                ->where('doctor_id', $this->doctor->id)
                ->where('clinic_id', $this->clinic->id)
                ->whereDate('slot_date', '2026-12-01')
                ->where('start_time', '14:30:00')
                ->where('status', AppointmentSlotStatus::AVAILABLE)
                ->exists()
        );
    }

    public function test_it_does_not_modify_booked_slots_when_special_hours_are_updated(): void
    {
        $this->schedule->fill([
            'end_time' => '17:00',
        ]);

        $this->schedule->save();

        $exception = new ScheduleException([
            'exception_date' => '2026-12-01',
            'type' => 'special_hours',
            'start_time' => '10:00',
            'end_time' => '14:00',
        ]);

        $exception->doctor()->associate($this->doctor);
        $exception->clinic()->associate($this->clinic);
        $exception->save();

        $generator = app(AppointmentSlotGenerator::class);

        $generator->syncDate(
            $this->doctor->id,
            $this->clinic->id,
            '2026-12-01',
        );

        $bookedSlot = AppointmentSlot::query()
            ->where('doctor_id', $this->doctor->id)
            ->where('clinic_id', $this->clinic->id)
            ->whereDate('slot_date', '2026-12-01')
            ->where('start_time', '10:00:00')
            ->firstOrFail();

        $bookedSlot->update([
            'status' => AppointmentSlotStatus::BOOKED,
        ]);

        Appointment::factory()->create([
            'appointment_slot_id' => $bookedSlot->id,
            'patient_id' => $this->patient->id,
            'status' => AppointmentStatus::CONFIRMED,
        ]);

        $service = app(ScheduleExceptionService::class);

        $service->update($exception, [
            'start_time' => '11:00',
            'end_time' => '15:00',
        ]);

        $this->assertDatabaseHas('appointment_slots', [
            'id' => $bookedSlot->id,
            'start_time' => '10:00:00',
            'status' => 'booked',
        ]);
    }

    public function test_it_preserves_manually_blocked_slots_when_special_hours_are_updated(): void
    {
        $this->schedule->fill([
            'end_time' => '17:00',
        ]);

        $this->schedule->save();

        $exception = new ScheduleException([
            'exception_date' => '2026-12-01',
            'type' => 'special_hours',
            'start_time' => '10:00',
            'end_time' => '14:00',
        ]);

        $exception->doctor()->associate($this->doctor);
        $exception->clinic()->associate($this->clinic);
        $exception->save();

        $generator = app(AppointmentSlotGenerator::class);

        $generator->syncDate(
            $this->doctor->id,
            $this->clinic->id,
            '2026-12-01',
        );

        $blockedSlot = AppointmentSlot::query()
            ->where('doctor_id', $this->doctor->id)
            ->where('clinic_id', $this->clinic->id)
            ->whereDate('slot_date', '2026-12-01')
            ->where('start_time', '10:00:00')
            ->firstOrFail();

        $blockedSlot->update([
            'status' => AppointmentSlotStatus::BLOCKED,
            'block_source' => AppointmentSlotBlockSource::MANUAL,
        ]);

        $service = app(ScheduleExceptionService::class);

        $service->update($exception, [
            'start_time' => '09:00',
            'end_time' => '15:00',
        ]);

        $blockedSlot->refresh();

        $this->assertSame(
            AppointmentSlotStatus::BLOCKED,
            $blockedSlot->status
        );

        $this->assertSame(
            AppointmentSlotBlockSource::MANUAL,
            $blockedSlot->block_source
        );
    }

    public function test_it_does_not_modify_slots_belonging_to_another_doctor_or_clinic_when_exception_is_updated(): void
    {
        $otherDoctor = Doctor::factory()->create();
        $otherClinic = Clinic::factory()->create();

        // Create an active weekly schedule for the main doctor.
        $this->schedule->fill([
            'end_time' => '15:00',
        ]);

        $this->schedule->save();

        $exception = new ScheduleException([
            'exception_date' => '2026-12-01',
            'type' => ScheduleExceptionType::CLOSED,
        ]);

        $exception->doctor()->associate($this->doctor);
        $exception->clinic()->associate($this->clinic);
        $exception->save();

        // Create a slot belonging to another doctor and clinic.
        $otherSlot = AppointmentSlot::factory()->create([
            'doctor_id' => $otherDoctor->id,
            'clinic_id' => $otherClinic->id,
            'slot_date' => '2026-12-01',
            'start_time' => '09:00',
            'end_time' => '09:30',
            'status' => AppointmentSlotStatus::AVAILABLE,
        ]);

        $service = app(ScheduleExceptionService::class);

        $service->update($exception, [
            'reason' => 'Updated reason',
        ]);

        $this->assertDatabaseHas('appointment_slots', [
            'id' => $otherSlot->id,
            'status' => AppointmentSlotStatus::AVAILABLE->value,
        ]);
    }

    // Delete
    public function test_it_restores_weekly_schedule_slots_when_a_closed_exception_is_deleted(): void
    {
        $service = app(ScheduleExceptionService::class);

        $exception = $service->create($this->doctor, $this->clinic, [
            'exception_date' => '2026-12-01',
            'type' => 'closed',
        ]);

        $service->delete($exception);

        $availableSlots = AppointmentSlot::query()
            ->where('doctor_id', $this->doctor->id)
            ->where('clinic_id', $this->clinic->id)
            ->whereDate('slot_date', '2026-12-01')
            ->where('status', AppointmentSlotStatus::AVAILABLE)
            ->orderBy('start_time')
            ->pluck('start_time')
            ->all();

        $this->assertSame(
            ['09:00:00', '09:30:00', '10:00:00', '10:30:00'],
            $availableSlots
        );

        $this->assertDatabaseMissing('schedule_exceptions', [
            'id' => $exception->id,
        ]);
    }

    public function test_it_restores_weekly_schedule_slots_when_special_hours_are_deleted(): void
    {
        $this->schedule->fill([
            'end_time' => '17:00',
            'slot_duration_minutes' => 60,
            'break_start' => '12:00',
            'break_end' => '13:00',
        ]);

        $this->schedule->save();

        $service = app(ScheduleExceptionService::class);

        $exception = $service->create($this->doctor, $this->clinic, [
            'exception_date' => '2026-12-01',
            'type' => 'special_hours',
            'start_time' => '10:00',
            'end_time' => '14:00',
        ]);

        $service->delete($exception);

        $availableSlots = AppointmentSlot::query()
            ->where('doctor_id', $this->doctor->id)
            ->where('clinic_id', $this->clinic->id)
            ->whereDate('slot_date', '2026-12-01')
            ->where('status', AppointmentSlotStatus::AVAILABLE)
            ->orderBy('start_time')
            ->pluck('start_time')
            ->all();

        $this->assertSame(
            [
                '09:00:00',
                '10:00:00',
                '11:00:00',
                '13:00:00',
                '14:00:00',
                '15:00:00',
                '16:00:00',
            ],
            $availableSlots
        );

        $this->assertDatabaseMissing('schedule_exceptions', [
            'id' => $exception->id,
        ]);
    }

    public function test_it_preserves_booked_slots_when_a_schedule_exception_is_deleted(): void
    {
        $this->schedule->fill([
            'end_time' => '17:00',
            'slot_duration_minutes' => 60,
        ]);

        $this->schedule->save();

        $service = app(ScheduleExceptionService::class);

        $exception = $service->create($this->doctor, $this->clinic, [
            'exception_date' => '2026-12-01',
            'type' => 'closed',
        ]);

        // Create a booked slot that must survive exception deletion.
        $bookedSlot = AppointmentSlot::factory()->create([
            'doctor_id' => $this->doctor->id,
            'clinic_id' => $this->clinic->id,
            'slot_date' => '2026-12-01',
            'start_time' => '10:00',
            'end_time' => '11:00',
            'status' => AppointmentSlotStatus::BOOKED,
        ]);

        Appointment::factory()->create([
            'appointment_slot_id' => $bookedSlot->id,
            'patient_id' => $this->patient->id,
            'status' => AppointmentStatus::CONFIRMED,
        ]);

        $service->delete($exception);

        $this->assertDatabaseHas('appointment_slots', [
            'id' => $bookedSlot->id,
            'status' => 'booked',
        ]);
    }

    public function test_it_preserves_manually_blocked_slots_when_a_schedule_exception_is_deleted(): void
    {
         $this->schedule->fill([
            'end_time' => '17:00',
            'slot_duration_minutes' => 60,
        ]);

        $this->schedule->save();

        $service = app(ScheduleExceptionService::class);

        $exception = $service->create($this->doctor, $this->clinic, [
            'exception_date' => '2026-12-01',
            'type' => 'closed',
        ]);

        $slot = AppointmentSlot::factory()->create([
            'doctor_id' => $this->doctor->id,
            'clinic_id' => $this->clinic->id,
            'slot_date' => '2026-12-01',
            'start_time' => '10:00',
            'end_time' => '11:00',
            'status' => AppointmentSlotStatus::BLOCKED,
            'block_source' => AppointmentSlotBlockSource::MANUAL,
        ]);

        $service->delete($exception);

        $this->assertDatabaseHas('appointment_slots', [
            'id' => $slot->id,
            'status' => 'blocked',
            'block_source' => 'manual',
        ]);
    }

    public function test_it_does_not_modify_booked_slots_when_closed_exception_is_deleted(): void
    {
         $this->schedule->fill([
            'end_time' => '12:00',
        ]);

        $this->schedule->save();

        $generator = app(AppointmentSlotGenerator::class);

        // Generate the weekly schedule slots first.
        $generator->syncDate($this->doctor->id, $this->clinic->id, '2026-12-01');

        $bookedSlot = AppointmentSlot::query()
            ->where('doctor_id', $this->doctor->id)
            ->where('clinic_id', $this->clinic->id)
            ->whereDate('slot_date', '2026-12-01')
            ->where('start_time', '09:00:00')
            ->firstOrFail();

        $bookedSlot->update([
            'status' => AppointmentSlotStatus::BOOKED,
        ]);

        Appointment::factory()->create([
            'appointment_slot_id' => $bookedSlot->id,
            'patient_id' => $this->patient->id,
            'status' => AppointmentStatus::CONFIRMED,
        ]);

        // Create and apply the CLOSED exception.
        $exception = new ScheduleException([
            'exception_date' => '2026-12-01',
            'type' => 'closed',
            'reason' => 'Public holiday',
        ]);

        $exception->doctor()->associate($this->doctor);
        $exception->clinic()->associate($this->clinic);
        $exception->save();

        $generator->syncDate($this->doctor->id, $this->clinic->id, '2026-12-01');

        // Delete the exception.
        $service = app(ScheduleExceptionService::class);
        $service->delete($exception);

        $bookedSlot->refresh();

        $this->assertSame(
            AppointmentSlotStatus::BOOKED,
            $bookedSlot->status
        );

        $this->assertDatabaseHas('appointments', [
            'appointment_slot_id' => $bookedSlot->id,
            'patient_id' => $this->patient->id,
            'status' => AppointmentStatus::CONFIRMED->value,
        ]);
    }

    public function test_it_preserves_manually_blocked_slots_when_closed_exception_is_deleted(): void
    {
         $this->schedule->fill([
            'end_time' => '12:00',
        ]);

        $this->schedule->save();

        $generator = app(AppointmentSlotGenerator::class);

        $generator->syncDate($this->doctor->id, $this->clinic->id, '2026-12-01');

        $manuallyBlockedSlot = AppointmentSlot::query()
            ->where('doctor_id', $this->doctor->id)
            ->where('clinic_id', $this->clinic->id)
            ->whereDate('slot_date', '2026-12-01')
            ->where('start_time', '09:00:00')
            ->firstOrFail();

        // Manually block the slot.
        $manuallyBlockedSlot->update([
            'status' => AppointmentSlotStatus::BLOCKED,
            'block_source' => AppointmentSlotBlockSource::MANUAL,
        ]);

        // Apply the CLOSED exception.
        $exception = new ScheduleException([
            'exception_date' => '2026-12-01',
            'type' => 'closed',
            'reason' => 'Public holiday',
        ]);

        $exception->doctor()->associate($this->doctor);
        $exception->clinic()->associate($this->clinic);
        $exception->save();

        $generator->syncDate($this->doctor->id, $this->clinic->id, '2026-12-01');

        // Delete the exception.
        $service = app(ScheduleExceptionService::class);
        $service->delete($exception);

        $manuallyBlockedSlot->refresh();

        $this->assertSame(
            AppointmentSlotStatus::BLOCKED,
            $manuallyBlockedSlot->status
        );

        $this->assertSame(
            AppointmentSlotBlockSource::MANUAL,
            $manuallyBlockedSlot->block_source
        );
    }

    public function test_it_does_not_modify_booked_slots_when_special_hours_exception_is_deleted(): void
    {
        $this->schedule->fill([
            'end_time' => '17:00',
        ]);

        $this->schedule->save();

        $exception = new ScheduleException([
            'exception_date' => '2026-12-01',
            'type' => 'special_hours',
            'start_time' => '11:00',
            'end_time' => '13:00',
        ]);

        $exception->doctor()->associate($this->doctor);
        $exception->clinic()->associate($this->clinic);
        $exception->save();

        $generator = app(AppointmentSlotGenerator::class);

        $generator->syncDate($this->doctor->id, $this->clinic->id, '2026-12-01');

        // Select a slot inside special hours but outside the weekly schedule.
        $bookedSlot = AppointmentSlot::query()
            ->where('doctor_id', $this->doctor->id)
            ->where('clinic_id', $this->clinic->id)
            ->whereDate('slot_date', '2026-12-01')
            ->where('start_time', '11:00:00')
            ->firstOrFail();

        $bookedSlot->update([
            'status' => AppointmentSlotStatus::BOOKED,
        ]);

        Appointment::factory()->create([
            'appointment_slot_id' => $bookedSlot->id,
            'patient_id' => $this->patient->id,
            'status' => AppointmentStatus::CONFIRMED,
        ]);

        // Delete the special hours exception.
        $service = app(ScheduleExceptionService::class);
        $service->delete($exception);

        $bookedSlot->refresh();

        $this->assertSame(
            AppointmentSlotStatus::BOOKED,
            $bookedSlot->status
        );

        $this->assertDatabaseHas('appointments', [
            'appointment_slot_id' => $bookedSlot->id,
            'patient_id' => $this->patient->id,
            'status' => AppointmentStatus::CONFIRMED->value,
        ]);
    }

    public function test_it_does_not_modify_slots_belonging_to_another_doctor_or_clinic_when_exception_is_deleted(): void
    {
        $otherDoctor = Doctor::factory()->create();
        $otherClinic = Clinic::factory()->create();

        $otherDoctor->clinics()->attach($otherClinic->id, [
            'is_active' => true,
        ]);

         $this->schedule->fill([
            'end_time' => '12:00',
        ]);

        $this->schedule->save();

        $otherSchedule = new DoctorSchedule([
            'day_of_week' => 2,
            'start_time' => '10:00',
            'end_time' => '13:00',
            'slot_duration_minutes' => 30,
            'is_active' => true,
        ]);

        $otherSchedule->doctor()->associate($otherDoctor);
        $otherSchedule->clinic()->associate($otherClinic);
        $otherSchedule->save();

        $generator = app(AppointmentSlotGenerator::class);

        $generator->syncDate($this->doctor->id, $this->clinic->id, '2026-12-01');
        $generator->syncDate($otherDoctor->id, $otherClinic->id, '2026-12-01');

        $otherSlot = AppointmentSlot::query()
            ->where('doctor_id', $otherDoctor->id)
            ->where('clinic_id', $otherClinic->id)
            ->whereDate('slot_date', '2026-12-01')
            ->where('start_time', '10:00:00')
            ->firstOrFail();

        $exception = new ScheduleException([
            'exception_date' => '2026-12-01',
            'type' => 'closed',
            'reason' => 'Public holiday',
        ]);

        $exception->doctor()->associate($this->doctor);
        $exception->clinic()->associate($this->clinic);
        $exception->save();

        $generator->syncDate($this->doctor->id, $this->clinic->id, '2026-12-01');

        $service = app(ScheduleExceptionService::class);
        $service->delete($exception);

        $otherSlot->refresh();

        $this->assertSame(
            AppointmentSlotStatus::AVAILABLE,
            $otherSlot->status
        );
    }

}
