<?php

namespace Tests\Feature;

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

    // Create
    public function test_it_creates_a_closed_schedule_exception(): void
    {
        $doctor = Doctor::factory()->create();
        $clinic = Clinic::factory()->create();

        $service = app(ScheduleExceptionService::class);

        $exception = $service->create($doctor, $clinic, [
            'exception_date' => '2026-12-01',
            'type' => 'closed',
            'reason' => 'Public holiday',
        ]);

        $this->assertInstanceOf(ScheduleException::class, $exception);

        $this->assertTrue(
            ScheduleException::query()
                ->whereKey($exception->id)
                ->where('doctor_id', $doctor->id)
                ->where('clinic_id', $clinic->id)
                ->whereDate('exception_date', '2026-12-01')
                ->where('type', 'closed')
                ->where('reason', 'Public holiday')
                ->exists()
        );
    }
    
    public function test_it_blocks_available_slots_when_a_closed_exception_is_created(): void
    {
        Carbon::setTestNow('2026-11-27 08:00:00');

        $doctor = Doctor::factory()->create();
        $clinic = Clinic::factory()->create();

        $schedule = new DoctorSchedule([
            'day_of_week' => 2,
            'start_time' => '09:00',
            'end_time' => '11:00',
            'slot_duration_minutes' => 30,
            'is_active' => true,
        ]);

        $schedule->doctor()->associate($doctor);
        $schedule->clinic()->associate($clinic);
        $schedule->save();

        $generator = app(AppointmentSlotGenerator::class);

        $date = '2026-12-01';

        $generator->syncDate($doctor->id, $clinic->id, $date);

        $service = app(ScheduleExceptionService::class);

        $service->create($doctor, $clinic, [
            'exception_date' => $date,
            'type' => 'closed',
            'reason' => 'Public holiday',
        ]);

        $this->assertSame(
            0,
            AppointmentSlot::query()
                ->where('doctor_id', $doctor->id)
                ->where('clinic_id', $clinic->id)
                ->whereDate('slot_date', $date)
                ->where('status', AppointmentSlotStatus::AVAILABLE)
                ->count()
        );

        $this->assertGreaterThan(
            0,
            AppointmentSlot::query()
                ->where('doctor_id', $doctor->id)
                ->where('clinic_id', $clinic->id)
                ->whereDate('slot_date', $date)
                ->where('status', AppointmentSlotStatus::BLOCKED)
                ->where('block_source', AppointmentSlotBlockSource::SCHEDULE)
                ->count()
        );

        Carbon::setTestNow();
    }

    public function test_it_does_not_modify_booked_slots_when_a_closed_exception_is_created(): void
    {
        Carbon::setTestNow('2026-11-27 08:00:00');

        $doctor = Doctor::factory()->create();
        $clinic = Clinic::factory()->create();
        $patient = Patient::factory()->create();

        $schedule = new DoctorSchedule([
            'day_of_week' => 2,
            'start_time' => '09:00',
            'end_time' => '11:00',
            'slot_duration_minutes' => 30,
            'is_active' => true,
        ]);

        $schedule->doctor()->associate($doctor);
        $schedule->clinic()->associate($clinic);
        $schedule->save();

        $date = '2026-12-01';

        $generator = app(AppointmentSlotGenerator::class);

        $generator->syncDate($doctor->id, $clinic->id, $date);

        $bookedSlot = AppointmentSlot::query()
            ->where('doctor_id', $doctor->id)
            ->where('clinic_id', $clinic->id)
            ->whereDate('slot_date', $date)
            ->where('start_time', '10:00:00')
            ->firstOrFail();

        $bookedSlot->update([
            'status' => AppointmentSlotStatus::BOOKED,
        ]);

        Appointment::factory()->create([
            'appointment_slot_id' => $bookedSlot->id,
            'patient_id' => $patient->id,
            'status' => AppointmentStatus::CONFIRMED,
        ]);

        $service = app(ScheduleExceptionService::class);

        $service->create($doctor, $clinic, [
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

        Carbon::setTestNow();
    }

    public function test_it_preserves_manually_blocked_slots_when_a_closed_exception_is_created(): void
    {
        Carbon::setTestNow('2026-11-27 08:00:00');

        $doctor = Doctor::factory()->create();
        $clinic = Clinic::factory()->create();

        $schedule = new DoctorSchedule([
            'day_of_week' => 2,
            'start_time' => '09:00',
            'end_time' => '11:00',
            'slot_duration_minutes' => 30,
            'is_active' => true,
        ]);

        $schedule->doctor()->associate($doctor);
        $schedule->clinic()->associate($clinic);
        $schedule->save();

        $date = '2026-12-01';

        $generator = app(AppointmentSlotGenerator::class);
        $generator->syncDate($doctor->id, $clinic->id, $date);

        $manualBlockedSlot = AppointmentSlot::query()
            ->where('doctor_id', $doctor->id)
            ->where('clinic_id', $clinic->id)
            ->whereDate('slot_date', $date)
            ->where('start_time', '10:00:00')
            ->firstOrFail();

        $manualBlockedSlot->update([
            'status' => AppointmentSlotStatus::BLOCKED,
            'block_source' => AppointmentSlotBlockSource::MANUAL,
        ]);

        $service = app(ScheduleExceptionService::class);

        $service->create($doctor, $clinic, [
            'exception_date' => $date,
            'type' => 'closed',
            'reason' => 'Public holiday',
        ]);

        $this->assertDatabaseHas('appointment_slots', [
            'id' => $manualBlockedSlot->id,
            'status' => 'blocked',
            'block_source' => 'manual',
        ]);

        Carbon::setTestNow();
    }

    public function test_it_does_not_allow_special_hours_without_an_active_weekly_schedule(): void
    {
        $doctor = Doctor::factory()->create();
        $clinic = Clinic::factory()->create();

        $service = app(ScheduleExceptionService::class);

        $this->expectException(\InvalidArgumentException::class);

        $service->create($doctor, $clinic, [
            'exception_date' => '2026-12-01',
            'type' => 'special_hours',
            'start_time' => '10:00',
            'end_time' => '14:00',
        ]);
    }

    public function test_it_allows_special_hours_with_an_active_weekly_schedule(): void
    {
        $doctor = Doctor::factory()->create();
        $clinic = Clinic::factory()->create();

        $schedule = new DoctorSchedule([
            'day_of_week' => 2, // Tuesday
            'start_time' => '09:00',
            'end_time' => '17:00',
            'slot_duration_minutes' => 30,
            'is_active' => true,
        ]);

        $schedule->doctor()->associate($doctor);
        $schedule->clinic()->associate($clinic);
        $schedule->save();

        $service = app(ScheduleExceptionService::class);

        $exception = $service->create($doctor, $clinic, [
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
        Carbon::setTestNow('2026-11-27 08:00:00');

        $doctor = Doctor::factory()->create();
        $clinic = Clinic::factory()->create();

        $schedule = new DoctorSchedule([
            'day_of_week' => 2,
            'start_time' => '09:00',
            'end_time' => '17:00',
            'slot_duration_minutes' => 60,
            'break_start' => '12:00',
            'break_end' => '13:00',
            'is_active' => true,
        ]);

        $schedule->doctor()->associate($doctor);
        $schedule->clinic()->associate($clinic);
        $schedule->save();

        $service = app(ScheduleExceptionService::class);

        $service->create($doctor, $clinic, [
            'exception_date' => '2026-12-01',
            'type' => 'special_hours',
            'start_time' => '10:00',
            'end_time' => '14:00',
        ]);

        $slots = AppointmentSlot::query()
            ->where('doctor_id', $doctor->id)
            ->where('clinic_id', $clinic->id)
            ->whereDate('slot_date', '2026-12-01')
            ->where('status', AppointmentSlotStatus::AVAILABLE)
            ->orderBy('start_time')
            ->get();

        $this->assertSame(
            ['10:00:00', '11:00:00', '12:00:00', '13:00:00'],
            $slots->pluck('start_time')->all()
        );

        Carbon::setTestNow();
    }

    public function test_it_does_not_allow_special_hours_with_an_inactive_weekly_schedule(): void
    {
        $doctor = Doctor::factory()->create();
        $clinic = Clinic::factory()->create();

        $schedule = new DoctorSchedule([
            'day_of_week' => 2,
            'start_time' => '09:00',
            'end_time' => '17:00',
            'slot_duration_minutes' => 30,
            'is_active' => false,
        ]);

        $schedule->doctor()->associate($doctor);
        $schedule->clinic()->associate($clinic);
        $schedule->save();

        $service = app(ScheduleExceptionService::class);

        $this->expectException(\InvalidArgumentException::class);

        $service->create($doctor, $clinic, [
            'exception_date' => '2026-12-01',
            'type' => 'special_hours',
            'start_time' => '10:00',
            'end_time' => '14:00',
        ]);
    }

    public function test_it_does_not_allow_special_hours_for_a_different_weekday(): void
    {
        $doctor = Doctor::factory()->create();
        $clinic = Clinic::factory()->create();

        $schedule = new DoctorSchedule([
            'day_of_week' => 3, // Wednesday
            'start_time' => '09:00',
            'end_time' => '17:00',
            'slot_duration_minutes' => 30,
            'is_active' => true,
        ]);

        $schedule->doctor()->associate($doctor);
        $schedule->clinic()->associate($clinic);
        $schedule->save();

        $service = app(ScheduleExceptionService::class);

        $this->expectException(\InvalidArgumentException::class);

        $service->create($doctor, $clinic, [
            'exception_date' => '2026-12-01', // Tuesday
            'type' => 'special_hours',
            'start_time' => '10:00',
            'end_time' => '14:00',
        ]);
    }

    public function test_it_does_not_allow_duplicate_schedule_exceptions(): void
    {
        $doctor = Doctor::factory()->create();
        $clinic = Clinic::factory()->create();

        $service = app(ScheduleExceptionService::class);

        $service->create($doctor, $clinic, [
            'exception_date' => '2026-12-01',
            'type' => 'closed',
            'reason' => 'Public holiday',
        ]);

        $this->expectException(\Illuminate\Database\QueryException::class);

        $service->create($doctor, $clinic, [
            'exception_date' => '2026-12-01',
            'type' => 'closed',
            'reason' => 'Another reason',
        ]);
    }

    public function test_it_does_not_create_special_hours_when_end_time_is_before_start_time(): void
    {
        $doctor = Doctor::factory()->create();
        $clinic = Clinic::factory()->create();

        $date = Carbon::now()->next('Monday')->toDateString();

        $schedule = new DoctorSchedule([
            'day_of_week' => Carbon::parse($date)->dayOfWeekIso,
            'start_time' => '09:00',
            'end_time' => '17:00',
            'slot_duration_minutes' => 30,
            'is_active' => true,
        ]);

        $schedule->doctor()->associate($doctor);
        $schedule->clinic()->associate($clinic);
        $schedule->save();

        $service = app(ScheduleExceptionService::class);

        $this->expectException(\InvalidArgumentException::class);

        $service->create($doctor, $clinic, [
            'exception_date' => $date,
            'type' => 'special_hours',
            'start_time' => '14:00',
            'end_time' => '10:00',
        ]);
    }    

    // Update
    public function test_it_updates_the_reason_of_a_schedule_exception(): void
    {
        $doctor = Doctor::factory()->create();
        $clinic = Clinic::factory()->create();

        $service = app(ScheduleExceptionService::class);

        $exception = $service->create($doctor, $clinic, [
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
        Carbon::setTestNow('2026-11-27 08:00:00');

        $doctor = Doctor::factory()->create();
        $clinic = Clinic::factory()->create();

        $schedule = new DoctorSchedule([
            'day_of_week' => 2,
            'start_time' => '09:00',
            'end_time' => '17:00',
            'slot_duration_minutes' => 60,
            'is_active' => true,
        ]);

        $schedule->doctor()->associate($doctor);
        $schedule->clinic()->associate($clinic);
        $schedule->save();

        $generator = app(AppointmentSlotGenerator::class);
        $generator->syncDate($doctor->id, $clinic->id, '2026-12-01');

        $service = app(ScheduleExceptionService::class);

        $exception = $service->create($doctor, $clinic, [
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
            ->where('doctor_id', $doctor->id)
            ->where('clinic_id', $clinic->id)
            ->whereDate('slot_date', '2026-12-01')
            ->where('status', AppointmentSlotStatus::AVAILABLE)
            ->orderBy('start_time')
            ->pluck('start_time')
            ->all();

        $this->assertSame(['10:00:00', '11:00:00', '12:00:00', '13:00:00'], $availableSlots);

        Carbon::setTestNow();
    }

    public function test_it_blocks_available_slots_when_special_hours_are_updated_to_closed(): void
    {
        Carbon::setTestNow('2026-11-27 08:00:00');

        $doctor = Doctor::factory()->create();
        $clinic = Clinic::factory()->create();

        $schedule = new DoctorSchedule([
            'day_of_week' => 2,
            'start_time' => '09:00',
            'end_time' => '17:00',
            'slot_duration_minutes' => 60,
            'is_active' => true,
        ]);

        $schedule->doctor()->associate($doctor);
        $schedule->clinic()->associate($clinic);
        $schedule->save();

        $service = app(ScheduleExceptionService::class);

        $exception = $service->create($doctor, $clinic, [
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
            ->where('doctor_id', $doctor->id)
            ->where('clinic_id', $clinic->id)
            ->whereDate('slot_date', '2026-12-01')
            ->where('status', AppointmentSlotStatus::AVAILABLE)
            ->count();

        $this->assertSame(0, $availableCount);

        $blockedCount = AppointmentSlot::query()
            ->where('doctor_id', $doctor->id)
            ->where('clinic_id', $clinic->id)
            ->whereDate('slot_date', '2026-12-01')
            ->where('status', AppointmentSlotStatus::BLOCKED)
            ->where('block_source', AppointmentSlotBlockSource::SCHEDULE)
            ->count();

        $this->assertGreaterThan(0, $blockedCount);

        Carbon::setTestNow();
    }

    public function test_it_does_not_allow_updating_to_special_hours_without_an_active_weekly_schedule(): void
    {
        $doctor = Doctor::factory()->create();
        $clinic = Clinic::factory()->create();

        $service = app(ScheduleExceptionService::class);

        $exception = $service->create($doctor, $clinic, [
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

    public function test_it_does_not_allow_updating_to_special_hours_with_an_inactive_weekly_schedule(): void
    {
        $doctor = Doctor::factory()->create();
        $clinic = Clinic::factory()->create();

        $schedule = new DoctorSchedule([
            'day_of_week' => 2,
            'start_time' => '09:00',
            'end_time' => '17:00',
            'slot_duration_minutes' => 30,
            'is_active' => false,
        ]);

        $schedule->doctor()->associate($doctor);
        $schedule->clinic()->associate($clinic);
        $schedule->save();

        $service = app(ScheduleExceptionService::class);

        $exception = $service->create($doctor, $clinic, [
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
        Carbon::setTestNow('2026-11-27 08:00:00');

        $doctor = Doctor::factory()->create();
        $clinic = Clinic::factory()->create();
        $patient = Patient::factory()->create();

        $schedule = new DoctorSchedule([
            'day_of_week' => 2,
            'start_time' => '09:00',
            'end_time' => '17:00',
            'slot_duration_minutes' => 60,
            'is_active' => true,
        ]);

        $schedule->doctor()->associate($doctor);
        $schedule->clinic()->associate($clinic);
        $schedule->save();

        $service = app(ScheduleExceptionService::class);

        $exception = $service->create($doctor, $clinic, [
            'exception_date' => '2026-12-01',
            'type' => 'special_hours',
            'start_time' => '10:00',
            'end_time' => '14:00',
        ]);

        $bookedSlot = AppointmentSlot::query()
            ->where('doctor_id', $doctor->id)
            ->where('clinic_id', $clinic->id)
            ->whereDate('slot_date', '2026-12-01')
            ->where('start_time', '10:00:00')
            ->firstOrFail();

        $bookedSlot->update([
            'status' => AppointmentSlotStatus::BOOKED,
        ]);

        Appointment::factory()->create([
            'appointment_slot_id' => $bookedSlot->id,
            'patient_id' => $patient->id,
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

        Carbon::setTestNow();
    }

    public function test_it_preserves_manually_blocked_slots_when_a_special_hours_exception_is_updated_to_closed(): void
    {
        Carbon::setTestNow('2026-11-27 08:00:00');

        $doctor = Doctor::factory()->create();
        $clinic = Clinic::factory()->create();

        $schedule = new DoctorSchedule([
            'day_of_week' => 2,
            'start_time' => '09:00',
            'end_time' => '17:00',
            'slot_duration_minutes' => 60,
            'is_active' => true,
        ]);

        $schedule->doctor()->associate($doctor);
        $schedule->clinic()->associate($clinic);
        $schedule->save();

        $service = app(ScheduleExceptionService::class);

        $exception = $service->create($doctor, $clinic, [
            'exception_date' => '2026-12-01',
            'type' => 'special_hours',
            'start_time' => '10:00',
            'end_time' => '14:00',
        ]);

        $slot = AppointmentSlot::query()
            ->where('doctor_id', $doctor->id)
            ->where('clinic_id', $clinic->id)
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

        Carbon::setTestNow();
    }

    public function test_it_does_not_allow_changing_exception_date(): void
    {
        $doctor = Doctor::factory()->create();
        $clinic = Clinic::factory()->create();

        $exception = new ScheduleException([
            'exception_date' => '2026-12-01',
            'type' => 'closed',
            'reason' => 'Public holiday',
        ]);

        $exception->doctor()->associate($doctor);
        $exception->clinic()->associate($clinic);
        $exception->save();

        $service = app(ScheduleExceptionService::class);

        $this->expectException(\InvalidArgumentException::class);

        $service->update($exception, [
            'exception_date' => '2026-12-02',
        ]);
    }

    public function test_it_does_not_update_closed_exception_to_special_hours_without_active_schedule(): void
    {
        $doctor = Doctor::factory()->create();
        $clinic = Clinic::factory()->create();

        $exception = new ScheduleException([
            'exception_date' => '2026-12-01',
            'type' => 'closed',
            'reason' => 'Public holiday',
        ]);

        $exception->doctor()->associate($doctor);
        $exception->clinic()->associate($clinic);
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
        $doctor = Doctor::factory()->create();
        $clinic = Clinic::factory()->create();

        $exception = new ScheduleException([
            'exception_date' => '2026-12-01',
            'type' => 'special_hours',
            'start_time' => '10:00',
            'end_time' => '14:00',
        ]);

        $exception->doctor()->associate($doctor);
        $exception->clinic()->associate($clinic);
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
        Carbon::setTestNow('2026-11-30 08:00:00');

        $doctor = Doctor::factory()->create();
        $clinic = Clinic::factory()->create();

        $schedule = new DoctorSchedule([
            'day_of_week' => 2,
            'start_time' => '09:00',
            'end_time' => '17:00',
            'slot_duration_minutes' => 30,
            'is_active' => true,
        ]);

        $schedule->doctor()->associate($doctor);
        $schedule->clinic()->associate($clinic);
        $schedule->save();

        $exception = new ScheduleException([
            'exception_date' => '2026-12-01',
            'type' => 'special_hours',
            'start_time' => '10:00',
            'end_time' => '14:00',
        ]);

        $exception->doctor()->associate($doctor);
        $exception->clinic()->associate($clinic);
        $exception->save();

        $generator = app(AppointmentSlotGenerator::class);

        $generator->syncDate(
            $doctor->id,
            $clinic->id,
            '2026-12-01'
        );

        $service = app(ScheduleExceptionService::class);

        $service->update($exception, [
            'start_time' => '11:00',
            'end_time' => '15:00',
        ]);

        $this->assertTrue(
            AppointmentSlot::query()
                ->where('doctor_id', $doctor->id)
                ->where('clinic_id', $clinic->id)
                ->whereDate('slot_date', '2026-12-01')
                ->where('start_time', '11:00:00')
                ->where('status', AppointmentSlotStatus::AVAILABLE)
                ->exists()
        );

        $this->assertTrue(
            AppointmentSlot::query()
                ->where('doctor_id', $doctor->id)
                ->where('clinic_id', $clinic->id)
                ->whereDate('slot_date', '2026-12-01')
                ->where('start_time', '14:30:00')
                ->where('status', AppointmentSlotStatus::AVAILABLE)
                ->exists()
        );
    }

    public function test_it_does_not_modify_booked_slots_when_special_hours_are_updated(): void
    {
        Carbon::setTestNow('2026-11-30 08:00:00');

        $doctor = Doctor::factory()->create();
        $clinic = Clinic::factory()->create();
        $patient = Patient::factory()->create();

        $schedule = new DoctorSchedule([
            'day_of_week' => 2,
            'start_time' => '09:00',
            'end_time' => '17:00',
            'slot_duration_minutes' => 30,
            'is_active' => true,
        ]);

        $schedule->doctor()->associate($doctor);
        $schedule->clinic()->associate($clinic);
        $schedule->save();

        $exception = new ScheduleException([
            'exception_date' => '2026-12-01',
            'type' => 'special_hours',
            'start_time' => '10:00',
            'end_time' => '14:00',
        ]);

        $exception->doctor()->associate($doctor);
        $exception->clinic()->associate($clinic);
        $exception->save();

        $generator = app(AppointmentSlotGenerator::class);

        $generator->syncDate(
            $doctor->id,
            $clinic->id,
            '2026-12-01'
        );

        $bookedSlot = AppointmentSlot::query()
            ->where('doctor_id', $doctor->id)
            ->where('clinic_id', $clinic->id)
            ->whereDate('slot_date', '2026-12-01')
            ->where('start_time', '10:00:00')
            ->firstOrFail();

        $bookedSlot->update([
            'status' => AppointmentSlotStatus::BOOKED,
        ]);

        Appointment::factory()->create([
            'appointment_slot_id' => $bookedSlot->id,
            'patient_id' => $patient->id,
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
        Carbon::setTestNow('2026-11-30 08:00:00');

        $doctor = Doctor::factory()->create();
        $clinic = Clinic::factory()->create();

        $schedule = new DoctorSchedule([
            'day_of_week' => 2,
            'start_time' => '09:00',
            'end_time' => '17:00',
            'slot_duration_minutes' => 30,
            'is_active' => true,
        ]);

        $schedule->doctor()->associate($doctor);
        $schedule->clinic()->associate($clinic);
        $schedule->save();

        $exception = new ScheduleException([
            'exception_date' => '2026-12-01',
            'type' => 'special_hours',
            'start_time' => '10:00',
            'end_time' => '14:00',
        ]);

        $exception->doctor()->associate($doctor);
        $exception->clinic()->associate($clinic);
        $exception->save();

        $generator = app(AppointmentSlotGenerator::class);

        $generator->syncDate(
            $doctor->id,
            $clinic->id,
            '2026-12-01'
        );

        $blockedSlot = AppointmentSlot::query()
            ->where('doctor_id', $doctor->id)
            ->where('clinic_id', $clinic->id)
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
        Carbon::setTestNow('2026-11-30 08:00:00');

        $doctor = Doctor::factory()->create();
        $clinic = Clinic::factory()->create();

        $otherDoctor = Doctor::factory()->create();
        $otherClinic = Clinic::factory()->create();

        // Create an active weekly schedule for the main doctor.
        $schedule = new DoctorSchedule([
            'day_of_week' => 2,
            'start_time' => '09:00',
            'end_time' => '15:00',
            'slot_duration_minutes' => 30,
            'is_active' => true,
        ]);

        $schedule->doctor()->associate($doctor);
        $schedule->clinic()->associate($clinic);
        $schedule->save();

        $exception = new ScheduleException([
            'exception_date' => '2026-12-01',
            'type' => ScheduleExceptionType::CLOSED,
        ]);

        $exception->doctor()->associate($doctor);
        $exception->clinic()->associate($clinic);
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
        Carbon::setTestNow('2026-11-27 08:00:00');

        $doctor = Doctor::factory()->create();
        $clinic = Clinic::factory()->create();

        $schedule = new DoctorSchedule([
            'day_of_week' => 2,
            'start_time' => '09:00',
            'end_time' => '11:00',
            'slot_duration_minutes' => 30,
            'is_active' => true,
        ]);

        $schedule->doctor()->associate($doctor);
        $schedule->clinic()->associate($clinic);
        $schedule->save();

        $service = app(ScheduleExceptionService::class);

        $exception = $service->create($doctor, $clinic, [
            'exception_date' => '2026-12-01',
            'type' => 'closed',
        ]);

        $service->delete($exception);

        $availableSlots = AppointmentSlot::query()
            ->where('doctor_id', $doctor->id)
            ->where('clinic_id', $clinic->id)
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

        Carbon::setTestNow();
    }

    public function test_it_restores_weekly_schedule_slots_when_special_hours_are_deleted(): void
    {
        Carbon::setTestNow('2026-11-27 08:00:00');

        $doctor = Doctor::factory()->create();
        $clinic = Clinic::factory()->create();

        $schedule = new DoctorSchedule([
            'day_of_week' => 2,
            'start_time' => '09:00',
            'end_time' => '17:00',
            'slot_duration_minutes' => 60,
            'break_start' => '12:00',
            'break_end' => '13:00',
            'is_active' => true,
        ]);

        $schedule->doctor()->associate($doctor);
        $schedule->clinic()->associate($clinic);
        $schedule->save();

        $service = app(ScheduleExceptionService::class);

        $exception = $service->create($doctor, $clinic, [
            'exception_date' => '2026-12-01',
            'type' => 'special_hours',
            'start_time' => '10:00',
            'end_time' => '14:00',
        ]);

        $service->delete($exception);

        $availableSlots = AppointmentSlot::query()
            ->where('doctor_id', $doctor->id)
            ->where('clinic_id', $clinic->id)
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

        Carbon::setTestNow();
    }

    public function test_it_preserves_booked_slots_when_a_schedule_exception_is_deleted(): void
    {
        Carbon::setTestNow('2026-11-27 08:00:00');

        $doctor = Doctor::factory()->create();
        $clinic = Clinic::factory()->create();
        $patient = Patient::factory()->create();

        $schedule = new DoctorSchedule([
            'day_of_week' => 2,
            'start_time' => '09:00',
            'end_time' => '17:00',
            'slot_duration_minutes' => 60,
            'is_active' => true,
        ]);

        $schedule->doctor()->associate($doctor);
        $schedule->clinic()->associate($clinic);
        $schedule->save();

        $service = app(ScheduleExceptionService::class);

        $exception = $service->create($doctor, $clinic, [
            'exception_date' => '2026-12-01',
            'type' => 'closed',
        ]);

        // Create a booked slot that must survive exception deletion.
        $bookedSlot = AppointmentSlot::factory()->create([
            'doctor_id' => $doctor->id,
            'clinic_id' => $clinic->id,
            'slot_date' => '2026-12-01',
            'start_time' => '10:00',
            'end_time' => '11:00',
            'status' => AppointmentSlotStatus::BOOKED,
        ]);

        Appointment::factory()->create([
            'appointment_slot_id' => $bookedSlot->id,
            'patient_id' => $patient->id,
            'status' => AppointmentStatus::CONFIRMED,
        ]);

        $service->delete($exception);

        $this->assertDatabaseHas('appointment_slots', [
            'id' => $bookedSlot->id,
            'status' => 'booked',
        ]);

        Carbon::setTestNow();
    }

    public function test_it_preserves_manually_blocked_slots_when_a_schedule_exception_is_deleted(): void
    {
        Carbon::setTestNow('2026-11-27 08:00:00');

        $doctor = Doctor::factory()->create();
        $clinic = Clinic::factory()->create();

        $schedule = new DoctorSchedule([
            'day_of_week' => 2,
            'start_time' => '09:00',
            'end_time' => '17:00',
            'slot_duration_minutes' => 60,
            'is_active' => true,
        ]);

        $schedule->doctor()->associate($doctor);
        $schedule->clinic()->associate($clinic);
        $schedule->save();

        $service = app(ScheduleExceptionService::class);

        $exception = $service->create($doctor, $clinic, [
            'exception_date' => '2026-12-01',
            'type' => 'closed',
        ]);

        $slot = AppointmentSlot::factory()->create([
            'doctor_id' => $doctor->id,
            'clinic_id' => $clinic->id,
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

        Carbon::setTestNow();
    }

    public function test_it_does_not_modify_booked_slots_when_closed_exception_is_deleted(): void
    {
        Carbon::setTestNow('2026-11-30 08:00:00');

        $doctor = Doctor::factory()->create();
        $clinic = Clinic::factory()->create();
        $patient = Patient::factory()->create();

        $schedule = new DoctorSchedule([
            'day_of_week' => 2,
            'start_time' => '09:00',
            'end_time' => '12:00',
            'slot_duration_minutes' => 30,
            'is_active' => true,
        ]);

        $schedule->doctor()->associate($doctor);
        $schedule->clinic()->associate($clinic);
        $schedule->save();

        $generator = app(AppointmentSlotGenerator::class);

        // Generate the weekly schedule slots first.
        $generator->syncDate($doctor->id, $clinic->id, '2026-12-01');

        $bookedSlot = AppointmentSlot::query()
            ->where('doctor_id', $doctor->id)
            ->where('clinic_id', $clinic->id)
            ->whereDate('slot_date', '2026-12-01')
            ->where('start_time', '09:00:00')
            ->firstOrFail();

        $bookedSlot->update([
            'status' => AppointmentSlotStatus::BOOKED,
        ]);

        Appointment::factory()->create([
            'appointment_slot_id' => $bookedSlot->id,
            'patient_id' => $patient->id,
            'status' => AppointmentStatus::CONFIRMED,
        ]);

        // Create and apply the CLOSED exception.
        $exception = new ScheduleException([
            'exception_date' => '2026-12-01',
            'type' => 'closed',
            'reason' => 'Public holiday',
        ]);

        $exception->doctor()->associate($doctor);
        $exception->clinic()->associate($clinic);
        $exception->save();

        $generator->syncDate($doctor->id, $clinic->id, '2026-12-01');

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
            'patient_id' => $patient->id,
            'status' => AppointmentStatus::CONFIRMED->value,
        ]);
    }

    public function test_it_preserves_manually_blocked_slots_when_closed_exception_is_deleted(): void
    {
        Carbon::setTestNow('2026-11-30 08:00:00');

        $doctor = Doctor::factory()->create();
        $clinic = Clinic::factory()->create();

        $schedule = new DoctorSchedule([
            'day_of_week' => 2,
            'start_time' => '09:00',
            'end_time' => '12:00',
            'slot_duration_minutes' => 30,
            'is_active' => true,
        ]);

        $schedule->doctor()->associate($doctor);
        $schedule->clinic()->associate($clinic);
        $schedule->save();

        $generator = app(AppointmentSlotGenerator::class);

        $generator->syncDate($doctor->id, $clinic->id, '2026-12-01');

        $manuallyBlockedSlot = AppointmentSlot::query()
            ->where('doctor_id', $doctor->id)
            ->where('clinic_id', $clinic->id)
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

        $exception->doctor()->associate($doctor);
        $exception->clinic()->associate($clinic);
        $exception->save();

        $generator->syncDate($doctor->id, $clinic->id, '2026-12-01');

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
        Carbon::setTestNow('2026-11-30 08:00:00');

        $doctor = Doctor::factory()->create();
        $clinic = Clinic::factory()->create();
        $patient = Patient::factory()->create();

        $schedule = new DoctorSchedule([
            'day_of_week' => 2,
            'start_time' => '09:00',
            'end_time' => '17:00',
            'slot_duration_minutes' => 30,
            'is_active' => true,
        ]);

        $schedule->doctor()->associate($doctor);
        $schedule->clinic()->associate($clinic);
        $schedule->save();

        $exception = new ScheduleException([
            'exception_date' => '2026-12-01',
            'type' => 'special_hours',
            'start_time' => '11:00',
            'end_time' => '13:00',
        ]);

        $exception->doctor()->associate($doctor);
        $exception->clinic()->associate($clinic);
        $exception->save();

        $generator = app(AppointmentSlotGenerator::class);

        $generator->syncDate($doctor->id, $clinic->id, '2026-12-01');

        // Select a slot inside special hours but outside the weekly schedule.
        $bookedSlot = AppointmentSlot::query()
            ->where('doctor_id', $doctor->id)
            ->where('clinic_id', $clinic->id)
            ->whereDate('slot_date', '2026-12-01')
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
            'patient_id' => $patient->id,
            'status' => AppointmentStatus::CONFIRMED->value,
        ]);
    }

    public function test_it_does_not_modify_slots_belonging_to_another_doctor_or_clinic_when_exception_is_deleted(): void
    {
        Carbon::setTestNow('2026-11-30 08:00:00');

        $doctor = Doctor::factory()->create();
        $clinic = Clinic::factory()->create();

        $otherDoctor = Doctor::factory()->create();
        $otherClinic = Clinic::factory()->create();

        $schedule = new DoctorSchedule([
            'day_of_week' => 2,
            'start_time' => '09:00',
            'end_time' => '12:00',
            'slot_duration_minutes' => 30,
            'is_active' => true,
        ]);

        $schedule->doctor()->associate($doctor);
        $schedule->clinic()->associate($clinic);
        $schedule->save();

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

        $generator->syncDate($doctor->id, $clinic->id, '2026-12-01');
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

        $exception->doctor()->associate($doctor);
        $exception->clinic()->associate($clinic);
        $exception->save();

        $generator->syncDate($doctor->id, $clinic->id, '2026-12-01');

        $service = app(ScheduleExceptionService::class);
        $service->delete($exception);

        $otherSlot->refresh();

        $this->assertSame(
            AppointmentSlotStatus::AVAILABLE,
            $otherSlot->status
        );
    }

}
