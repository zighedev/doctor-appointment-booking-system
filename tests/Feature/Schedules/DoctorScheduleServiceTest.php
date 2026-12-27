<?php

namespace Tests\Feature\Schedules;

use App\Enums\AppointmentSlotBlockSource;
use App\Enums\AppointmentSlotStatus;
use App\Enums\AppointmentStatus;
use App\Models\Appointment;
use App\Models\AppointmentSlot;
use App\Models\Clinic;
use App\Models\Doctor;
use App\Models\DoctorSchedule;
use App\Models\Patient;
use App\Models\ScheduleException;
use App\Services\AppointmentSlotGenerator;
use App\Services\DoctorScheduleService;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class DoctorScheduleServiceTest extends TestCase
{
    use RefreshDatabase;

    private Doctor $doctor;
    private Clinic $clinic;
    private DoctorScheduleService $service;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-11-27 08:00:00');

        $this->doctor = Doctor::factory()->create();
        $this->clinic = Clinic::factory()->create();

        $this->doctor->clinics()->attach($this->clinic->id, [
            'consultation_fee' => 0,
            'is_active' => true,
        ]);

        $this->service = app(DoctorScheduleService::class);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }


    // Create
    public function test_it_creates_a_doctor_schedule(): void
    {  
        $schedule = $this->service->create($this->doctor, $this->clinic, [
            'day_of_week' => 1,
            'start_time' => '09:00',
            'end_time' => '16:00',
            'slot_duration_minutes' => 30,
            'break_start' => '12:00',
            'break_end' => '13:00',
            'is_active' => true,
        ]);

        $this->assertDatabaseHas('doctor_schedules', [
            'id' => $schedule->id,
            'doctor_id' => $this->doctor->id,
            'clinic_id' => $this->clinic->id,
            'day_of_week' => 1,
            'start_time' => '09:00',
            'end_time' => '16:00',
        ]);

        $this->assertTrue($schedule->doctor->is($this->doctor));
        $this->assertTrue($schedule->clinic->is($this->clinic));
    }

    public function test_it_does_not_allow_duplicate_schedule_for_same_doctor_clinic_and_day(): void
    {
        $data = [
            'day_of_week' => 1,
            'start_time' => '09:00',
            'end_time' => '16:00',
            'slot_duration_minutes' => 30,
            'is_active' => true,
        ];

        $this->service->create($this->doctor, $this->clinic, $data);

        $this->expectException(QueryException::class);

        $this->service->create($this->doctor, $this->clinic, $data);
    }

    public function test_it_generates_slots_for_matching_weekdays_only(): void
    {
        $this->service->create($this->doctor, $this->clinic, [
            'day_of_week' => 1, // Monday
            'start_time' => '09:00',
            'end_time' => '10:00',
            'slot_duration_minutes' => 30,
            'is_active' => true,
        ]);

        $slots = AppointmentSlot::query()
            ->where('doctor_id', $this->doctor->id)
            ->where('clinic_id', $this->clinic->id)
            ->orderBy('slot_date')
            ->get();

        $this->assertCount(8, $slots);
        $this->assertTrue($slots->every(fn ($slot) => $slot->slot_date->dayOfWeekIso === 1));
    }

    public function test_it_does_not_generate_slots_for_inactive_schedule(): void
    {
        $this->service->create($this->doctor, $this->clinic, [
            'day_of_week' => 1,
            'start_time' => '09:00',
            'end_time' => '10:00',
            'slot_duration_minutes' => 30,
            'is_active' => false,
        ]);

        $this->assertDatabaseCount('appointment_slots', 0);
    }

    // Update
    public function test_it_updates_existing_slots_when_schedule_hours_change(): void
    {
        $schedule = $this->service->create($this->doctor, $this->clinic, [
            'day_of_week' => 1,
            'start_time' => '09:00',
            'end_time' => '11:00',
            'slot_duration_minutes' => 30,
            'is_active' => true,
        ]);

        $this->service->update($schedule, [
            'start_time' => '10:00',
            'end_time' => '12:00',
        ]);

        $slots = AppointmentSlot::query()
            ->where('doctor_id', $this->doctor->id)
            ->where('clinic_id', $this->clinic->id)
            ->get();

        $this->assertCount(24, $slots);

        $this->assertDatabaseHas('appointment_slots', [
            'doctor_id' => $this->doctor->id,
            'clinic_id' => $this->clinic->id,
            'start_time' => '10:00:00',
            'end_time' => '10:30:00',
            'status' => 'available',
        ]);

        $this->assertDatabaseHas('appointment_slots', [
            'doctor_id' => $this->doctor->id,
            'clinic_id' => $this->clinic->id,
            'start_time' => '11:30:00',
            'end_time' => '12:00:00',
            'status' => 'available',
        ]);
    }

    public function test_it_resynchronizes_slots_when_day_of_week_changes(): void
    {
        $schedule = $this->service->create($this->doctor, $this->clinic, [
            'day_of_week' => 1,
            'start_time' => '09:00',
            'end_time' => '10:00',
            'slot_duration_minutes' => 30,
            'is_active' => true,
        ]);

        $this->service->update($schedule, [
            'day_of_week' => 2,
        ]);

        $mondaySlots = AppointmentSlot::query()
            ->where('doctor_id', $this->doctor->id)
            ->where('clinic_id', $this->clinic->id)
            ->whereRaw("strftime('%w', slot_date) = '1'")
            ->get();

        $tuesdaySlots = AppointmentSlot::query()
            ->where('doctor_id', $this->doctor->id)
            ->where('clinic_id', $this->clinic->id)
            ->whereRaw("strftime('%w', slot_date) = '2'")
            ->get();

        $this->assertTrue(
            $mondaySlots->every(fn ($slot) => $slot->status === AppointmentSlotStatus::BLOCKED)
        );

        $this->assertCount(8, $tuesdaySlots);
        $this->assertTrue(
            $tuesdaySlots->every(fn ($slot) => $slot->status === AppointmentSlotStatus::AVAILABLE)
        );
    }

    public function test_it_does_not_modify_booked_slots_when_schedule_is_updated(): void
    {
        $patient = Patient::factory()->create();

        $schedule = $this->service->create($this->doctor, $this->clinic, [
            'day_of_week' => 1,
            'start_time' => '09:00',
            'end_time' => '13:00',
            'slot_duration_minutes' => 30,
            'is_active' => true,
        ]);

        $date = '2026-11-30';

        $bookedSlot = AppointmentSlot::query()
            ->where('doctor_id', $this->doctor->id)
            ->where('clinic_id', $this->clinic->id)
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

        $this->service->update($schedule, [
            'break_start' => '11:00',
            'break_end' => '12:00',
        ]);

        $this->assertDatabaseHas('appointment_slots', [
            'id' => $bookedSlot->id,
            'start_time' => '11:00:00',
            'end_time' => '11:30:00',
            'status' => 'booked',
        ]);
    }

    public function test_it_preserves_manually_blocked_slots_when_schedule_is_updated(): void
    {
        $schedule = $this->service->create($this->doctor, $this->clinic, [
            'day_of_week' => 1,
            'start_time' => '09:00',
            'end_time' => '13:00',
            'slot_duration_minutes' => 30,
            'is_active' => true,
        ]);

        $date = '2026-11-30';

        $manualBlockedSlot = AppointmentSlot::query()
            ->where('doctor_id', $this->doctor->id)
            ->where('clinic_id', $this->clinic->id)
            ->whereDate('slot_date', $date)
            ->where('start_time', '11:00:00')
            ->firstOrFail();

        $manualBlockedSlot->update([
            'status' => AppointmentSlotStatus::BLOCKED,
            'block_source' => AppointmentSlotBlockSource::MANUAL,
        ]);

        $this->service->update($schedule, [
            'break_start' => '11:00',
            'break_end' => '12:00',
        ]);

        $this->assertDatabaseHas('appointment_slots', [
            'id' => $manualBlockedSlot->id,
            'start_time' => '11:00:00',
            'end_time' => '11:30:00',
            'status' => 'blocked',
            'block_source' => 'manual',
        ]);
    }

    // Deactivate
    public function test_it_deactivates_schedule_and_blocks_available_slots(): void
    {
        $schedule = $this->service->create($this->doctor, $this->clinic, [
            'day_of_week' => 1,
            'start_time' => '09:00',
            'end_time' => '10:00',
            'slot_duration_minutes' => 30,
            'is_active' => true,
        ]);

        $date = '2026-11-30';

       $this->assertTrue(
            AppointmentSlot::query()
                ->where('doctor_id', $this->doctor->id)
                ->where('clinic_id', $this->clinic->id)
                ->whereDate('slot_date', $date)
                ->where('start_time', '09:00:00')
                ->where('status', AppointmentSlotStatus::AVAILABLE)
                ->exists()
        );

        $this->service->deactivate($schedule);

        $this->assertDatabaseHas('doctor_schedules', [
            'id' => $schedule->id,
            'is_active' => false,
        ]);

        $this->assertTrue(
            AppointmentSlot::query()
                ->where('doctor_id', $this->doctor->id)
                ->where('clinic_id', $this->clinic->id)
                ->whereDate('slot_date', $date)
                ->where('start_time', '09:00:00')
                ->where('status', AppointmentSlotStatus::BLOCKED)
                ->where('block_source', AppointmentSlotBlockSource::SCHEDULE)
                ->exists()
        );
    }

    public function test_it_does_not_modify_booked_slots_when_schedule_is_deactivated(): void
    {
        $patient = Patient::factory()->create();

        $schedule = $this->service->create($this->doctor, $this->clinic, [
            'day_of_week' => 1,
            'start_time' => '09:00',
            'end_time' => '11:00',
            'slot_duration_minutes' => 30,
            'is_active' => true,
        ]);

        $date = '2026-11-30';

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
            'patient_id' => $patient->id,
            'status' => AppointmentStatus::CONFIRMED,
        ]);

        $this->service->deactivate($schedule);

        $this->assertDatabaseHas('appointment_slots', [
            'id' => $bookedSlot->id,
            'start_time' => '10:00:00',
            'end_time' => '10:30:00',
            'status' => 'booked',
        ]);
    }

    public function test_it_preserves_manually_blocked_slots_when_schedule_is_deactivated(): void
    {
        $schedule = $this->service->create($this->doctor, $this->clinic, [
            'day_of_week' => 1,
            'start_time' => '09:00',
            'end_time' => '11:00',
            'slot_duration_minutes' => 30,
            'is_active' => true,
        ]);

        $date = '2026-11-30';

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

        $this->service->deactivate($schedule);

        $this->assertDatabaseHas('appointment_slots', [
            'id' => $manualBlockedSlot->id,
            'status' => 'blocked',
            'block_source' => 'manual',
        ]);
    }

    public function test_it_does_not_modify_past_slots_when_schedule_is_deactivated(): void
    {
        $schedule = $this->service->create($this->doctor, $this->clinic, [
            'day_of_week' => 1,
            'start_time' => '09:00',
            'end_time' => '10:00',
            'slot_duration_minutes' => 30,
            'is_active' => true,
        ]);

        $pastDate = '2026-11-23';

        app(AppointmentSlotGenerator::class)->syncDate(
            $this->doctor->id,
            $this->clinic->id,
            $pastDate
        );

        $pastSlot = AppointmentSlot::query()
            ->where('doctor_id', $this->doctor->id)
            ->where('clinic_id', $this->clinic->id)
            ->whereDate('slot_date', $pastDate)
            ->where('start_time', '09:00:00')
            ->firstOrFail();

        $this->service->deactivate($schedule);

        $this->assertDatabaseHas('appointment_slots', [
            'id' => $pastSlot->id,
            'status' => 'available',
        ]);
    }

    public function test_it_does_not_allow_changing_weekday_when_future_special_hours_exception_exists(): void
    {

        $schedule = new DoctorSchedule([
            'day_of_week' => 2, // Tuesday
            'start_time' => '09:00',
            'end_time' => '17:00',
            'slot_duration_minutes' => 30,
            'is_active' => true,
        ]);

        $schedule->doctor()->associate($this->doctor);
        $schedule->clinic()->associate($this->clinic);
        $schedule->save();

        $exception = new ScheduleException([
            'exception_date' => '2026-12-01',
            'type' => 'special_hours',
            'start_time' => '10:00',
            'end_time' => '14:00',
        ]);

        $exception->doctor()->associate($this->doctor);
        $exception->clinic()->associate($this->clinic);
        $exception->save();

        $this->expectException(\InvalidArgumentException::class);

        $this->service->update($schedule, [
            'day_of_week' => 3, // Wednesday
        ]);
    }

    public function test_it_does_not_deactivate_schedule_when_future_special_hours_exception_exists(): void
    {
        $schedule = new DoctorSchedule([
            'day_of_week' => 2,
            'start_time' => '09:00',
            'end_time' => '17:00',
            'slot_duration_minutes' => 30,
            'is_active' => true,
        ]);

        $schedule->doctor()->associate($this->doctor);
        $schedule->clinic()->associate($this->clinic);
        $schedule->save();

        $exception = new ScheduleException([
            'exception_date' => '2026-12-01',
            'type' => 'special_hours',
            'start_time' => '10:00',
            'end_time' => '14:00',
        ]);

        $exception->doctor()->associate($this->doctor);
        $exception->clinic()->associate($this->clinic);
        $exception->save();

        $this->expectException(\InvalidArgumentException::class);

        $this->service->deactivate($schedule);
    }

    public function test_it_does_not_allow_deactivating_schedule_via_update_when_future_special_hours_exception_exists(): void
    {
        $schedule = new DoctorSchedule([
            'day_of_week' => 2,
            'start_time' => '09:00',
            'end_time' => '17:00',
            'slot_duration_minutes' => 30,
            'is_active' => true,
        ]);

        $schedule->doctor()->associate($this->doctor);
        $schedule->clinic()->associate($this->clinic);
        $schedule->save();

        $exception = new ScheduleException([
            'exception_date' => '2026-12-01',
            'type' => 'special_hours',
            'start_time' => '10:00',
            'end_time' => '14:00',
        ]);

        $exception->doctor()->associate($this->doctor);
        $exception->clinic()->associate($this->clinic);
        $exception->save();

        $this->expectException(\InvalidArgumentException::class);

        $this->service->update($schedule, [
            'is_active' => false,
        ]);
    }

}