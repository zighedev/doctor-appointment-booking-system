<?php

namespace Tests\Feature\Schedules;

use App\Models\User;
use App\Models\Doctor;
use App\Models\Clinic;
use App\Models\DoctorSchedule;
use Tests\TestCase;
use Illuminate\Foundation\Testing\RefreshDatabase;

class DoctorScheduleRequestTest extends TestCase
{
    use RefreshDatabase;

    protected User $user;
    protected Doctor $doctor;
    protected Clinic $clinic;
    protected DoctorSchedule $schedule;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = User::factory()->doctor()->create();
        $this->doctor = Doctor::factory()->create(['user_id' => $this->user->id,]);
        $this->clinic = Clinic::factory()->create();
        $this->schedule = new DoctorSchedule([
            'day_of_week' => 2,
            'start_time' => '09:00',
            'end_time' => '17:00',
            'slot_duration_minutes' => 30,
            'is_active' => true,
        ]);

        $this->schedule->doctor()->associate($this->doctor);
        $this->schedule->clinic()->associate($this->clinic);
        $this->schedule->save();

        $this->doctor->clinics()->attach($this->clinic->id, [
            'consultation_fee' => 1000,
            'is_active' => true,
        ]);

        $this->actingAs($this->user, 'sanctum');
    }

    // Store
    public function test_it_requires_day_of_week_when_creating_schedule(): void
    {
        $response = $this->postJson(
            "/api/doctor/clinics/{$this->clinic->id}/schedules",
            [
                'start_time' => '09:00',
                'end_time' => '17:00',
            ]
        );

        $response->assertUnprocessable()
            ->assertJsonValidationErrors('day_of_week');
    }

    public function test_it_rejects_invalid_day_of_week_when_creating_schedule(): void
    {
        $response = $this->postJson(
            "/api/doctor/clinics/{$this->clinic->id}/schedules",
            [
                'day_of_week' => 8,
                'start_time' => '09:00',
                'end_time' => '17:00',
            ]
        );

        $response->assertUnprocessable()
            ->assertJsonValidationErrors('day_of_week');
    }

    public function test_it_rejects_non_integer_day_of_week_when_creating_schedule(): void
    {
        $response = $this->postJson(
            "/api/doctor/clinics/{$this->clinic->id}/schedules",
            [
                'day_of_week' => 'Monday',
                'start_time' => '09:00',
                'end_time' => '17:00',
            ]
        );

        $response->assertUnprocessable()
            ->assertJsonValidationErrors('day_of_week');
    }

    public function test_it_requires_start_time_when_creating_schedule(): void
    {
        $response = $this->postJson(
            "/api/doctor/clinics/{$this->clinic->id}/schedules",
            [
                'day_of_week' => 2,
                'end_time' => '17:00',
            ]
        );

        $response->assertUnprocessable()
            ->assertJsonValidationErrors('start_time');
    }

    public function test_it_requires_end_time_when_creating_schedule(): void
    {
        $response = $this->postJson(
            "/api/doctor/clinics/{$this->clinic->id}/schedules",
            [
                'day_of_week' => 2,
                'start_time' => '09:00',
            ]
        );

        $response->assertUnprocessable()
            ->assertJsonValidationErrors('end_time');
    }

    public function test_it_rejects_end_time_before_start_time_when_creating_schedule(): void
    {
        $response = $this->postJson(
            "/api/doctor/clinics/{$this->clinic->id}/schedules",
            [
                'day_of_week' => 2,
                'start_time' => '17:00',
                'end_time' => '09:00',
            ]
        );

        $response->assertUnprocessable()
            ->assertJsonValidationErrors('end_time');
    }

    public function test_it_rejects_invalid_start_time_format_when_creating_schedule(): void
    {
        $response = $this->postJson(
            "/api/doctor/clinics/{$this->clinic->id}/schedules",
            [
                'day_of_week' => 3,
                'start_time' => '9:abc',
                'end_time' => '17:00',
            ]
        );

        $response->assertUnprocessable()
            ->assertJsonValidationErrors('start_time');
    }

    public function test_it_rejects_invalid_end_time_format_when_creating_schedule(): void
    {
        $response = $this->postJson(
            "/api/doctor/clinics/{$this->clinic->id}/schedules",
            [
                'day_of_week' => 3,
                'start_time' => '09:00',
                'end_time' => '17:abc',
            ]
        );

        $response->assertUnprocessable()
            ->assertJsonValidationErrors('end_time');
    }

    public function test_it_rejects_equal_start_and_end_times_when_creating_schedule(): void
    {
        $response = $this->postJson(
            "/api/doctor/clinics/{$this->clinic->id}/schedules",
            [
                'day_of_week' => 3,
                'start_time' => '09:00',
                'end_time' => '09:00',
            ]
        );

        $response->assertUnprocessable()
            ->assertJsonValidationErrors('end_time');
    }

    public function test_it_accepts_valid_slot_duration_when_creating_schedule(): void
    {
        $response = $this->postJson(
            "/api/doctor/clinics/{$this->clinic->id}/schedules",
            [
                'day_of_week' => 3,
                'start_time' => '09:00',
                'end_time' => '17:00',
                'slot_duration_minutes' => 45,
            ]
        );

        $response->assertCreated()
            ->assertJsonPath('data.slot_duration_minutes', 45);
    }

    public function test_it_rejects_zero_slot_duration_when_creating_schedule(): void
    {
        $response = $this->postJson(
            "/api/doctor/clinics/{$this->clinic->id}/schedules",
            [
                'day_of_week' => 2,
                'start_time' => '09:00',
                'end_time' => '17:00',
                'slot_duration_minutes' => 0,
            ]
        );

        $response->assertUnprocessable()
            ->assertJsonValidationErrors('slot_duration_minutes');
    }

    public function test_it_rejects_non_integer_slot_duration_when_creating_schedule(): void
    {
        $response = $this->postJson(
            "/api/doctor/clinics/{$this->clinic->id}/schedules",
            [
                'day_of_week' => 3,
                'start_time' => '09:00',
                'end_time' => '17:00',
                'slot_duration_minutes' => 'abc',
            ]
        );

        $response->assertUnprocessable()
            ->assertJsonValidationErrors('slot_duration_minutes');
    }

    public function test_it_accepts_valid_break_times_when_creating_schedule(): void
    {
        $response = $this->postJson(
            "/api/doctor/clinics/{$this->clinic->id}/schedules",
            [
                'day_of_week' => 4,
                'start_time' => '09:00',
                'end_time' => '17:00',
                'break_start' => '12:00',
                'break_end' => '13:00',
            ]
        );

        $response->assertCreated()
            ->assertJsonPath('data.break_start', '12:00')
            ->assertJsonPath('data.break_end', '13:00');
    }

    public function test_it_rejects_break_start_without_break_end_when_creating_schedule(): void
    {
        $response = $this->postJson(
            "/api/doctor/clinics/{$this->clinic->id}/schedules",
            [
                'day_of_week' => 2,
                'start_time' => '09:00',
                'end_time' => '17:00',
                'break_start' => '12:00',
            ]
        );

        $response->assertUnprocessable()
            ->assertJsonValidationErrors('break_end');
    }

    public function test_it_rejects_break_end_without_break_start_when_creating_schedule(): void
    {
        $response = $this->postJson(
            "/api/doctor/clinics/{$this->clinic->id}/schedules",
            [
                'day_of_week' => 2,
                'start_time' => '09:00',
                'end_time' => '17:00',
                'break_end' => '13:00',
            ]
        );

        $response->assertUnprocessable()
            ->assertJsonValidationErrors('break_start');
    }

    public function test_it_rejects_break_outside_working_hours_when_creating_schedule(): void
    {
        $response = $this->postJson(
            "/api/doctor/clinics/{$this->clinic->id}/schedules",
            [
                'day_of_week' => 2,
                'start_time' => '09:00',
                'end_time' => '17:00',
                'break_start' => '08:00',
                'break_end' => '10:00',
            ]
        );

        $response->assertUnprocessable()
            ->assertJsonValidationErrors('break_start');
    }

    public function test_it_rejects_break_end_after_working_hours_when_creating_schedule(): void
    {
        $response = $this->postJson(
            "/api/doctor/clinics/{$this->clinic->id}/schedules",
            [
                'day_of_week' => 2,
                'start_time' => '09:00',
                'end_time' => '17:00',
                'break_start' => '15:00',
                'break_end' => '18:00',
            ]
        );

        $response->assertUnprocessable()
            ->assertJsonValidationErrors('break_end');
    }

    public function test_it_rejects_break_end_before_break_start_when_creating_schedule(): void
    {
        $response = $this->postJson(
            "/api/doctor/clinics/{$this->clinic->id}/schedules",
            [
                'day_of_week' => 2,
                'start_time' => '09:00',
                'end_time' => '17:00',
                'break_start' => '13:00',
                'break_end' => '12:00',
            ]
        );

        $response->assertUnprocessable()
            ->assertJsonValidationErrors('break_end');
    }

    public function test_it_rejects_break_end_equal_to_work_end_when_creating_schedule(): void
    {
        $response = $this->postJson(
            "/api/doctor/clinics/{$this->clinic->id}/schedules",
            [
                'day_of_week' => 4,
                'start_time' => '09:00',
                'end_time' => '17:00',
                'break_start' => '15:00',
                'break_end' => '17:00',
            ]
        );

        $response->assertUnprocessable()
            ->assertJsonValidationErrors('break_end');
    }

    public function test_it_rejects_break_start_equal_to_work_end_when_creating_schedule(): void
    {
        $response = $this->postJson(
            "/api/doctor/clinics/{$this->clinic->id}/schedules",
            [
                'day_of_week' => 3,
                'start_time' => '09:00',
                'end_time' => '17:00',
                'break_start' => '17:00',
                'break_end' => '17:30',
            ]
        );

        $response->assertUnprocessable()
            ->assertJsonValidationErrors('break_start');
    }

    public function test_it_rejects_break_start_equal_to_work_start_when_creating_schedule(): void
    {
        $response = $this->postJson(
            "/api/doctor/clinics/{$this->clinic->id}/schedules",
            [
                'day_of_week' => 4,
                'start_time' => '09:00',
                'end_time' => '17:00',
                'break_start' => '09:00',
                'break_end' => '10:00',
            ]
        );

        $response->assertUnprocessable()
            ->assertJsonValidationErrors('break_start');
    }

    public function test_it_rejects_invalid_break_start_format_when_creating_schedule(): void
    {
        $response = $this->postJson(
            "/api/doctor/clinics/{$this->clinic->id}/schedules",
            [
                'day_of_week' => 3,
                'start_time' => '09:00',
                'end_time' => '17:00',
                'break_start' => '12:abc',
                'break_end' => '13:00',
            ]
        );

        $response->assertUnprocessable()
            ->assertJsonValidationErrors('break_start');
    }

    public function test_it_rejects_invalid_break_end_format_when_creating_schedule(): void
    {
        $response = $this->postJson(
            "/api/doctor/clinics/{$this->clinic->id}/schedules",
            [
                'day_of_week' => 3,
                'start_time' => '09:00',
                'end_time' => '17:00',
                'break_start' => '12:00',
                'break_end' => '13:abc',
            ]
        );

        $response->assertUnprocessable()
            ->assertJsonValidationErrors('break_end');
    }

    public function test_it_rejects_equal_break_start_and_end_when_creating_schedule(): void
    {
        $response = $this->postJson(
            "/api/doctor/clinics/{$this->clinic->id}/schedules",
            [
                'day_of_week' => 4,
                'start_time' => '09:00',
                'end_time' => '17:00',
                'break_start' => '12:00',
                'break_end' => '12:00',
            ]
        );

        $response->assertUnprocessable()
            ->assertJsonValidationErrors('break_end');
    }

    public function test_it_accepts_valid_is_active_when_creating_schedule(): void
    {
        $response = $this->postJson(
            "/api/doctor/clinics/{$this->clinic->id}/schedules",
            [
                'day_of_week' => 3,
                'start_time' => '09:00',
                'end_time' => '17:00',
                'is_active' => false,
            ]
        );

        $response->assertCreated()
            ->assertJsonPath('data.is_active', false);
    }

    public function test_it_creates_schedule_with_valid_data(): void
    {
        $response = $this->postJson(
            "/api/doctor/clinics/{$this->clinic->id}/schedules",
            [
                'day_of_week' => 3,
                'start_time' => '09:00',
                'end_time' => '17:00',
                'slot_duration_minutes' => 30,
                'break_start' => '12:00',
                'break_end' => '13:00',
                'is_active' => true,
            ]
        );

        $response->assertCreated()
            ->assertJsonPath('data.day_of_week', 3)
            ->assertJsonPath('data.start_time', '09:00')
            ->assertJsonPath('data.end_time', '17:00')
            ->assertJsonPath('data.break_start', '12:00')
            ->assertJsonPath('data.break_end', '13:00')
            ->assertJsonPath('data.is_active', true);

        $this->assertDatabaseHas('doctor_schedules', [
            'doctor_id' => $this->doctor->id,
            'clinic_id' => $this->clinic->id,
            'day_of_week' => 3,
        ]);
    }

    public function test_it_creates_schedule_without_break_times(): void
    {
        $response = $this->postJson(
            "/api/doctor/clinics/{$this->clinic->id}/schedules",
            [
                'day_of_week' => 3,
                'start_time' => '09:00',
                'end_time' => '17:00',
            ]
        );

        $response->assertCreated()
            ->assertJsonPath('data.break_start', null)
            ->assertJsonPath('data.break_end', null);
    }

    public function test_it_rejects_creating_schedule_for_unrelated_clinic(): void
    {
        $unrelatedClinic = Clinic::factory()->create();

        $response = $this->postJson(
            "/api/doctor/clinics/{$unrelatedClinic->id}/schedules",
            [
                'day_of_week' => 3,
                'start_time' => '09:00',
                'end_time' => '17:00',
            ]
        );

        $response->assertForbidden();
    }

    public function test_it_rejects_duplicate_schedule_for_same_clinic_and_day(): void
    {
        $response = $this->postJson(
            "/api/doctor/clinics/{$this->clinic->id}/schedules",
            [
                'day_of_week' => 2,
                'start_time' => '10:00',
                'end_time' => '18:00',
            ]
        );

        $response->assertUnprocessable()
            ->assertJsonValidationErrors('day_of_week');
    }

    public function test_it_allows_same_day_schedule_in_another_clinic(): void
    {
        $anotherClinic = Clinic::factory()->create();

        $this->doctor->clinics()->attach($anotherClinic->id, [
            'consultation_fee' => 1000,
            'is_active' => true,
        ]);

        $response = $this->postJson(
            "/api/doctor/clinics/{$anotherClinic->id}/schedules",
            [
                'day_of_week' => 2,
                'start_time' => '09:00',
                'end_time' => '17:00',
            ]
        );

        $response->assertCreated();
    }

    public function test_it_allows_schedule_on_another_day_in_same_clinic(): void
    {
        $response = $this->postJson(
            "/api/doctor/clinics/{$this->clinic->id}/schedules",
            [
                'day_of_week' => 4,
                'start_time' => '09:00',
                'end_time' => '17:00',
            ]
        );

        $response->assertCreated();

        $this->assertDatabaseHas('doctor_schedules', [
            'doctor_id' => $this->doctor->id,
            'clinic_id' => $this->clinic->id,
            'day_of_week' => 4,
        ]);
    }

    public function test_it_uses_default_slot_duration_when_not_provided(): void
    {
        $response = $this->postJson(
            "/api/doctor/clinics/{$this->clinic->id}/schedules",
            [
                'day_of_week' => 4,
                'start_time' => '09:00',
                'end_time' => '17:00',
            ]
        );

        $response->assertCreated()
            ->assertJsonPath('data.slot_duration_minutes', 30);
    }

    public function test_it_prevents_non_doctor_from_creating_schedule(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user, 'sanctum');

        $response = $this->postJson(
            "/api/doctor/clinics/{$this->clinic->id}/schedules",
            [
                'day_of_week' => 3,
                'start_time' => '09:00',
                'end_time' => '17:00',
            ]
        );

        $response->assertForbidden();
    }




    // Update
    public function test_it_accepts_valid_day_of_week(): void
    {
        $response = $this->patchJson(
            "/api/doctor/schedules/{$this->schedule->id}",
            ['day_of_week' => 3]
        );

        $response->assertOk()
            ->assertJsonPath('data.day_of_week', 3);
    }

    public function test_it_rejects_invalid_day_of_week(): void
    {
        $response = $this->patchJson(
            "/api/doctor/schedules/{$this->schedule->id}",
            ['day_of_week' => 8]
        );

        $response->assertUnprocessable()
            ->assertJsonValidationErrors(['day_of_week']);
    }

    public function test_it_rejects_non_integer_day_of_week(): void
    {
        $response = $this->patchJson(
            "/api/doctor/schedules/{$this->schedule->id}",
            ['day_of_week' => 'Monday']
        );

        $response->assertUnprocessable()
            ->assertJsonValidationErrors(['day_of_week']);
    }

    public function test_it_accepts_valid_slot_duration(): void
    {
        $response = $this->patchJson(
            "/api/doctor/schedules/{$this->schedule->id}",
            ['slot_duration_minutes' => 45]
        );

        $response->assertOk()
            ->assertJsonPath('data.slot_duration_minutes', 45);
    }

    public function test_it_rejects_zero_slot_duration(): void
    {
        $response = $this->patchJson(
            "/api/doctor/schedules/{$this->schedule->id}",
            ['slot_duration_minutes' => 0]
        );

        $response->assertUnprocessable()
            ->assertJsonValidationErrors(['slot_duration_minutes']);
    }

    public function test_it_rejects_non_integer_slot_duration(): void
    {
        $response = $this->patchJson(
            "/api/doctor/schedules/{$this->schedule->id}",
            ['slot_duration_minutes' => 'abc']
        );

        $response->assertUnprocessable()
            ->assertJsonValidationErrors(['slot_duration_minutes']);
    }

    public function test_it_rejects_end_time_before_existing_start_time(): void
    {
        $response = $this->patchJson(
            "/api/doctor/schedules/{$this->schedule->id}",
            ['end_time' => '08:00']
        );

        $response->assertUnprocessable()
            ->assertJsonValidationErrors(['end_time']);
    }

    public function test_it_rejects_start_time_after_existing_end_time(): void
    {
        $response = $this->patchJson(
            "/api/doctor/schedules/{$this->schedule->id}",
            ['start_time' => '18:00']
        );

        $response->assertUnprocessable()
            ->assertJsonValidationErrors(['end_time']);
    }

    public function test_it_accepts_valid_end_time_without_start_time(): void
    {
        $response = $this->patchJson(
            "/api/doctor/schedules/{$this->schedule->id}",
            ['end_time' => '18:00']
        );

        $response->assertOk()
            ->assertJsonPath('data.end_time', '18:00');
    }

    public function test_it_accepts_valid_start_time_without_end_time(): void
    {
        $response = $this->patchJson(
            "/api/doctor/schedules/{$this->schedule->id}",
            ['start_time' => '08:00']
        );

        $response->assertOk()
            ->assertJsonPath('data.start_time', '08:00');
    }

    public function test_it_rejects_equal_start_and_end_times(): void
    {
        $response = $this->patchJson(
            "/api/doctor/schedules/{$this->schedule->id}",
            [
                'start_time' => '09:00',
                'end_time' => '09:00',
            ]
        );

        $response->assertUnprocessable()
            ->assertJsonValidationErrors('end_time');
    }

    public function test_it_rejects_invalid_working_hours_when_updating_both_times(): void
    {
        $response = $this->patchJson(
            "/api/doctor/schedules/{$this->schedule->id}",
            [
                'start_time' => '18:00',
                'end_time' => '17:00',
            ]
        );

        $response->assertUnprocessable()
            ->assertJsonValidationErrors('end_time');
    }

    public function test_it_rejects_invalid_start_time_format(): void
    {
        $response = $this->patchJson(
            "/api/doctor/schedules/{$this->schedule->id}",
            ['start_time' => '9:abc']
        );

        $response->assertUnprocessable()
            ->assertJsonValidationErrors(['start_time']);
    }

    public function test_it_rejects_invalid_end_time_format(): void
    {
        $response = $this->patchJson(
            "/api/doctor/schedules/{$this->schedule->id}",
            ['end_time' => '17:abc']
        );

        $response->assertUnprocessable()
            ->assertJsonValidationErrors(['end_time']);
    }

    public function test_it_rejects_break_outside_existing_working_hours(): void
    {
        $response = $this->patchJson(
            "/api/doctor/schedules/{$this->schedule->id}",
            [
                'break_start' => '08:00',
                'break_end' => '10:00',
            ]
        );

        $response->assertUnprocessable()
            ->assertJsonValidationErrors(['break_start']);
    }

    public function test_it_rejects_break_start_without_break_end(): void
    {
        $response = $this->patchJson(
            "/api/doctor/schedules/{$this->schedule->id}",
            ['break_start' => '12:00']
        );

        $response->assertUnprocessable()
            ->assertJsonValidationErrors(['break_end']);
    }

    public function test_it_rejects_equal_break_start_and_end_when_updating_schedule(): void
    {
        $response = $this->patchJson(
            "/api/doctor/schedules/{$this->schedule->id}",
            [
                'break_start' => '12:00',
                'break_end' => '12:00',
            ]
        );

        $response->assertUnprocessable()
            ->assertJsonValidationErrors('break_end');
    }

    public function test_it_rejects_break_start_equal_to_work_start(): void
    {
        $response = $this->patchJson(
            "/api/doctor/schedules/{$this->schedule->id}",
            [
                'break_start' => '09:00',
                'break_end' => '10:00',
            ]
        );

        $response->assertUnprocessable()
            ->assertJsonValidationErrors('break_start');
    }

    public function test_it_rejects_break_end_without_break_start(): void
    {
        $response = $this->patchJson(
            "/api/doctor/schedules/{$this->schedule->id}",
            ['break_end' => '13:00']
        );

        $response->assertUnprocessable()
            ->assertJsonValidationErrors(['break_start']);
    }

    public function test_it_rejects_invalid_break_time_format(): void
    {
        $response = $this->patchJson(
            "/api/doctor/schedules/{$this->schedule->id}",
            [
                'break_start' => '12:abc',
                'break_end' => '13:00',
            ]
        );

        $response->assertUnprocessable()
            ->assertJsonValidationErrors(['break_start']);
    }

    public function test_it_rejects_break_end_before_break_start(): void
    {
        $response = $this->patchJson(
            "/api/doctor/schedules/{$this->schedule->id}",
            [
                'break_start' => '13:00',
                'break_end' => '12:00',
            ]
        );

        $response->assertUnprocessable()
            ->assertJsonValidationErrors(['break_end']);
    }

    public function test_it_rejects_break_end_after_existing_end_time(): void
    {
        $response = $this->patchJson(
            "/api/doctor/schedules/{$this->schedule->id}",
            [
                'break_start' => '15:00',
                'break_end' => '18:00',
            ]
        );

        $response->assertUnprocessable()
            ->assertJsonValidationErrors(['break_start']);
    }

    public function test_it_rejects_break_end_equal_to_work_end(): void
    {
        $response = $this->patchJson(
            "/api/doctor/schedules/{$this->schedule->id}",
            [
                'break_start' => '15:00',
                'break_end' => '17:00',
            ]
        );

        $response->assertUnprocessable()
            ->assertJsonValidationErrors('break_start');
    }

    public function test_it_allows_clearing_both_break_times(): void
    {
        $this->schedule->update([
            'break_start' => '12:00',
            'break_end' => '13:00',
        ]);

        $response = $this->patchJson(
            "/api/doctor/schedules/{$this->schedule->id}",
            [
                'break_start' => null,
                'break_end' => null,
            ]
        );

        $response->assertOk()
            ->assertJsonPath('data.break_start', null)
            ->assertJsonPath('data.break_end', null);
    }

    public function test_it_rejects_clearing_only_one_break_time(): void
    {
        $this->schedule->update([
            'break_start' => '12:00',
            'break_end' => '13:00',
        ]);

        $response = $this->patchJson(
            "/api/doctor/schedules/{$this->schedule->id}",
            ['break_start' => null]
        );

        $response->assertUnprocessable()
            ->assertJsonValidationErrors(['break_start']);
    }

    public function test_it_accepts_valid_is_active_value(): void
    {
        $response = $this->patchJson(
            "/api/doctor/schedules/{$this->schedule->id}",
            ['is_active' => false]
        );

        $response->assertOk()
            ->assertJsonPath('data.is_active', false);
    }

    public function test_it_rejects_invalid_is_active_value(): void
    {
        $response = $this->patchJson(
            "/api/doctor/schedules/{$this->schedule->id}",
            ['is_active' => 'invalid']
        );

        $response->assertUnprocessable()
            ->assertJsonValidationErrors(['is_active']);
    }

    public function test_it_accepts_valid_day_and_working_hours_update_together(): void
    {
        $response = $this->patchJson(
            "/api/doctor/schedules/{$this->schedule->id}",
            [
                'day_of_week' => 4,
                'start_time' => '08:00',
                'end_time' => '18:00',
                'break_start' => '12:00',
                'break_end' => '13:00',
            ]
        );

        $response->assertOk()
            ->assertJsonPath('data.day_of_week', 4)
            ->assertJsonPath('data.start_time', '08:00')
            ->assertJsonPath('data.end_time', '18:00')
            ->assertJsonPath('data.break_start', '12:00')
            ->assertJsonPath('data.break_end', '13:00');
    }

    public function test_it_prevents_doctor_from_updating_another_doctors_schedule(): void
    {
        $anotherUser = User::factory()->doctor()->create();

        $anotherDoctor = Doctor::factory()->create([
            'user_id' => $anotherUser->id,
        ]);

        $anotherSchedule = new DoctorSchedule([
            'day_of_week' => 3,
            'start_time' => '09:00',
            'end_time' => '17:00',
            'slot_duration_minutes' => 30,
            'is_active' => true,
        ]);

        $anotherSchedule->doctor()->associate($anotherDoctor);
        $anotherSchedule->clinic()->associate($this->clinic);
        $anotherSchedule->save();

        $response = $this->patchJson(
            "/api/doctor/schedules/{$anotherSchedule->id}",
            ['end_time' => '18:00']
        );

        $response->assertForbidden();

        $this->assertDatabaseHas('doctor_schedules', [
            'id' => $anotherSchedule->id,
            'end_time' => '17:00',
        ]);
    }

    public function test_it_rejects_duplicate_day_when_updating_schedule(): void
    {
        $anotherSchedule = new DoctorSchedule([
            'day_of_week' => 3,
            'start_time' => '09:00',
            'end_time' => '17:00',
            'slot_duration_minutes' => 30,
            'is_active' => true,
        ]);

        $anotherSchedule->doctor()->associate($this->doctor);
        $anotherSchedule->clinic()->associate($this->clinic);
        $anotherSchedule->save();

        $response = $this->patchJson(
            "/api/doctor/schedules/{$this->schedule->id}",
            ['day_of_week' => 3]
        );

        $response->assertUnprocessable()
            ->assertJsonValidationErrors('day_of_week');
    }

    public function test_it_allows_updating_schedule_without_changing_day(): void
    {
        $response = $this->patchJson(
            "/api/doctor/schedules/{$this->schedule->id}",
            [
                'day_of_week' => 2,
                'end_time' => '18:00',
            ]
        );

        $response->assertOk()
            ->assertJsonPath('data.day_of_week', 2)
            ->assertJsonPath('data.end_time', '18:00');
    }

    public function test_it_allows_same_day_in_another_clinic_when_updating_schedule(): void
    {
        $anotherClinic = Clinic::factory()->create();

        $this->doctor->clinics()->attach($anotherClinic->id, [
            'consultation_fee' => 2000,
            'is_active' => true,
        ]);

        $anotherSchedule = new DoctorSchedule([
            'day_of_week' => 3,
            'start_time' => '09:00',
            'end_time' => '17:00',
            'slot_duration_minutes' => 30,
            'is_active' => true,
        ]);

        $anotherSchedule->doctor()->associate($this->doctor);
        $anotherSchedule->clinic()->associate($anotherClinic);
        $anotherSchedule->save();

        $response = $this->patchJson(
            "/api/doctor/schedules/{$this->schedule->id}",
            ['day_of_week' => 3]
        );

        $response->assertOk()
            ->assertJsonPath('data.day_of_week', 3);
    }

    public function test_it_prevents_non_doctor_from_updating_schedule(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user, 'sanctum');

        $response = $this->patchJson(
            "/api/doctor/schedules/{$this->schedule->id}",
            [
                'start_time' => '10:00',
                'end_time' => '18:00',
            ]
        );

        $response->assertForbidden();
    }



    // Destroy
    public function test_it_deactivates_schedule_when_destroyed(): void
    {
        $response = $this->deleteJson(
            "/api/doctor/schedules/{$this->schedule->id}"
        );

        $response->assertNoContent();

        $this->assertDatabaseHas('doctor_schedules', [
            'id' => $this->schedule->id,
            'is_active' => false,
        ]);
    }

    public function test_it_prevents_doctor_from_deactivating_another_doctors_schedule(): void
    {
        $anotherUser = User::factory()->doctor()->create();

        $anotherDoctor = Doctor::factory()->create([
            'user_id' => $anotherUser->id,
        ]);

        $anotherSchedule = new DoctorSchedule([
            'day_of_week' => 3,
            'start_time' => '09:00',
            'end_time' => '17:00',
            'slot_duration_minutes' => 30,
            'is_active' => true,
        ]);

        $anotherSchedule->doctor()->associate($anotherDoctor);
        $anotherSchedule->clinic()->associate($this->clinic);
        $anotherSchedule->save();

        $response = $this->deleteJson(
            "/api/doctor/schedules/{$anotherSchedule->id}"
        );

        $response->assertForbidden();

        $this->assertDatabaseHas('doctor_schedules', [
            'id' => $anotherSchedule->id,
            'is_active' => true,
        ]);
    }

    public function test_it_rejects_invalid_is_active_when_creating_schedule(): void
    {
        $response = $this->postJson(
            "/api/doctor/clinics/{$this->clinic->id}/schedules",
            [
                'day_of_week' => 3,
                'start_time' => '09:00',
                'end_time' => '17:00',
                'is_active' => 'invalid',
            ]
        );

        $response->assertUnprocessable()
            ->assertJsonValidationErrors('is_active');
    }

    public function test_it_prevents_non_doctor_from_deactivating_schedule(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user, 'sanctum');

        $response = $this->deleteJson(
            "/api/doctor/schedules/{$this->schedule->id}"
        );

        $response->assertForbidden();

        $this->assertDatabaseHas('doctor_schedules', [
            'id' => $this->schedule->id,
            'is_active' => true,
        ]);
    }

}