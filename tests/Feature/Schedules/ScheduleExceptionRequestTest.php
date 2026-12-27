<?php

namespace Tests\Feature\Schedules;

use App\Models\User;
use App\Models\Doctor;
use App\Models\Clinic;
use App\Models\DoctorSchedule;
use App\Models\ScheduleException;
use Carbon\Carbon;
use Tests\TestCase;
use Illuminate\Foundation\Testing\RefreshDatabase;

class ScheduleExceptionRequestTest extends TestCase
{
    use RefreshDatabase;

    protected User $user;
    protected Doctor $doctor;
    protected Clinic $clinic;

    protected ScheduleException $closed_exception;
    protected ScheduleException $special_hours_exception;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-12-01 08:00:00');

        $this->user = User::factory()->doctor()->create();

        $this->doctor = Doctor::factory()->create([
            'user_id' => $this->user->id,
        ]);

        $this->clinic = Clinic::factory()->create();

        $this->doctor->clinics()->attach($this->clinic->id, [
            'consultation_fee' => 1000,
            'is_active' => true,
        ]);

        // Weekly schedule for Wednesday (2026-12-02)
        $schedule = new DoctorSchedule([
            'day_of_week' => 3,
            'start_time' => '09:00',
            'end_time' => '17:00',
            'slot_duration_minutes' => 30,
            'is_active' => true,
        ]);

        $schedule->doctor()->associate($this->doctor);
        $schedule->clinic()->associate($this->clinic);
        $schedule->save();

        // Closed exception
        $this->closed_exception = new ScheduleException([
            'exception_date' => '2026-12-01',
            'type' => 'closed',
            'start_time' => null,
            'end_time' => null,
            'reason' => 'Closed day',
        ]);

        $this->closed_exception->doctor()->associate($this->doctor);
        $this->closed_exception->clinic()->associate($this->clinic);
        $this->closed_exception->save();

        // Special hours exception
        $this->special_hours_exception = new ScheduleException([
            'exception_date' => '2026-12-02',
            'type' => 'special_hours',
            'start_time' => '10:00',
            'end_time' => '14:00',
            'reason' => 'Special working hours',
        ]);

        $this->special_hours_exception->doctor()->associate($this->doctor);
        $this->special_hours_exception->clinic()->associate($this->clinic);
        $this->special_hours_exception->save();

        $this->actingAs($this->user, 'sanctum');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }


    // Store
    public function test_it_requires_exception_date_when_creating_exception(): void
    {
        $response = $this->postJson(
            "/api/doctor/clinics/{$this->clinic->id}/schedule-exceptions",
            [
                'type' => 'closed',
            ]
        );

        $response->assertUnprocessable()
            ->assertJsonValidationErrors('exception_date');
    }

    public function test_it_rejects_past_exception_date_when_creating_exception(): void
    {
        $response = $this->postJson(
            "/api/doctor/clinics/{$this->clinic->id}/schedule-exceptions",
            [
                'exception_date' => '2026-11-30',
                'type' => 'closed',
            ]
        );

        $response->assertUnprocessable()
            ->assertJsonValidationErrors('exception_date');
    }

    public function test_it_rejects_invalid_exception_date_when_creating_exception(): void
    {
        $response = $this->postJson(
            "/api/doctor/clinics/{$this->clinic->id}/schedule-exceptions",
            [
                'exception_date' => 'not-a-date',
                'type' => 'closed',
            ]
        );

        $response->assertUnprocessable()
            ->assertJsonValidationErrors('exception_date');
    }

    public function test_it_requires_type_when_creating_exception(): void
    {
        $response = $this->postJson(
            "/api/doctor/clinics/{$this->clinic->id}/schedule-exceptions",
            [
                'exception_date' => '2026-12-03',
            ]
        );

        $response->assertUnprocessable()
            ->assertJsonValidationErrors('type');
    }

    public function test_it_rejects_invalid_type_when_creating_exception(): void
    {
        $response = $this->postJson(
            "/api/doctor/clinics/{$this->clinic->id}/schedule-exceptions",
            [
                'exception_date' => '2026-12-03',
                'type' => 'holiday',
            ]
        );

        $response->assertUnprocessable()
            ->assertJsonValidationErrors('type');
    }

    public function test_it_requires_start_time_for_special_hours_when_creating_exception(): void
    {
        $response = $this->postJson(
            "/api/doctor/clinics/{$this->clinic->id}/schedule-exceptions",
            [
                'exception_date' => '2026-12-02',
                'type' => 'special_hours',
                'end_time' => '14:00',
            ]
        );

        $response->assertUnprocessable()
            ->assertJsonValidationErrors('start_time');
    }

    public function test_it_requires_end_time_for_special_hours_when_creating_exception(): void
    {
        $response = $this->postJson(
            "/api/doctor/clinics/{$this->clinic->id}/schedule-exceptions",
            [
                'exception_date' => '2026-12-02',
                'type' => 'special_hours',
                'start_time' => '10:00',
            ]
        );

        $response->assertUnprocessable()
            ->assertJsonValidationErrors('end_time');
    }

    public function test_it_rejects_invalid_start_time_format_when_creating_special_hours(): void
    {
        $response = $this->postJson(
            "/api/doctor/clinics/{$this->clinic->id}/schedule-exceptions",
            [
                'exception_date' => '2026-12-02',
                'type' => 'special_hours',
                'start_time' => '10 AM',
                'end_time' => '14:00',
            ]
        );

        $response->assertUnprocessable()
            ->assertJsonValidationErrors('start_time');
    }

    public function test_it_rejects_invalid_end_time_format_when_creating_special_hours(): void
    {
        $response = $this->postJson(
            "/api/doctor/clinics/{$this->clinic->id}/schedule-exceptions",
            [
                'exception_date' => '2026-12-02',
                'type' => 'special_hours',
                'start_time' => '10:00',
                'end_time' => '2 PM',
            ]
        );

        $response->assertUnprocessable()
            ->assertJsonValidationErrors('end_time');
    }

    public function test_it_rejects_end_time_before_start_time_when_creating_special_hours(): void
    {
        $response = $this->postJson(
            "/api/doctor/clinics/{$this->clinic->id}/schedule-exceptions",
            [
                'exception_date' => '2026-12-03',
                'type' => 'special_hours',
                'start_time' => '14:00',
                'end_time' => '10:00',
            ]
        );

        $response->assertUnprocessable()
            ->assertJsonValidationErrors('end_time');
    }

    public function test_it_rejects_equal_start_and_end_times_when_creating_special_hours(): void
    {
        $response = $this->postJson(
            "/api/doctor/clinics/{$this->clinic->id}/schedule-exceptions",
            [
                'exception_date' => '2026-12-03',
                'type' => 'special_hours',
                'start_time' => '10:00',
                'end_time' => '10:00',
            ]
        );

        $response->assertUnprocessable()
            ->assertJsonValidationErrors('end_time');
    }

    public function test_it_rejects_start_time_for_closed_exception(): void
    {
        $response = $this->postJson(
            "/api/doctor/clinics/{$this->clinic->id}/schedule-exceptions",
            [
                'exception_date' => '2026-12-03',
                'type' => 'closed',
                'start_time' => '10:00',
            ]
        );

        $response->assertUnprocessable()
            ->assertJsonValidationErrors('start_time');
    }

    public function test_it_rejects_end_time_for_closed_exception(): void
    {
        $response = $this->postJson(
            "/api/doctor/clinics/{$this->clinic->id}/schedule-exceptions",
            [
                'exception_date' => '2026-12-03',
                'type' => 'closed',
                'end_time' => '14:00',
            ]
        );

        $response->assertUnprocessable()
            ->assertJsonValidationErrors('end_time');
    }

    public function test_it_accepts_valid_reason_when_creating_exception(): void
    {
        $response = $this->postJson(
            "/api/doctor/clinics/{$this->clinic->id}/schedule-exceptions",
            [
                'exception_date' => '2026-12-03',
                'type' => 'closed',
                'reason' => 'Public holiday',
            ]
        );

        $response->assertCreated()
            ->assertJsonPath('data.reason', 'Public holiday');
    }

    public function test_it_rejects_non_string_reason_when_creating_exception(): void
    {
        $response = $this->postJson(
            "/api/doctor/clinics/{$this->clinic->id}/schedule-exceptions",
            [
                'exception_date' => '2026-12-03',
                'type' => 'closed',
                'reason' => ['invalid'],
            ]
        );

        $response->assertUnprocessable()
            ->assertJsonValidationErrors('reason');
    }

    public function test_it_rejects_reason_longer_than_255_characters_when_creating_exception(): void
    {
        $response = $this->postJson(
            "/api/doctor/clinics/{$this->clinic->id}/schedule-exceptions",
            [
                'exception_date' => '2026-12-03',
                'type' => 'closed',
                'reason' => str_repeat('a', 256),
            ]
        );

        $response->assertUnprocessable()
            ->assertJsonValidationErrors('reason');
    }

    public function test_it_creates_closed_exception_without_reason(): void
    {
        $response = $this->postJson(
            "/api/doctor/clinics/{$this->clinic->id}/schedule-exceptions",
            [
                'exception_date' => '2026-12-03',
                'type' => 'closed',
            ]
        );

        $response->assertCreated()
            ->assertJsonPath('data.reason', null);
    }

    public function test_it_creates_special_hours_exception_with_valid_data(): void
    {
        $response = $this->postJson(
            "/api/doctor/clinics/{$this->clinic->id}/schedule-exceptions",
            [
                'exception_date' => '2026-12-09',
                'type' => 'special_hours',
                'start_time' => '10:00',
                'end_time' => '14:00',
                'reason' => 'Special working hours',
            ]
        );

        $response->assertCreated()
            ->assertJsonPath('data.type', 'special_hours')
            ->assertJsonPath('data.start_time', '10:00')
            ->assertJsonPath('data.end_time', '14:00');
    }

    public function test_it_rejects_special_hours_without_active_weekly_schedule(): void
    {
        $response = $this->postJson(
            "/api/doctor/clinics/{$this->clinic->id}/schedule-exceptions",
            [
                'exception_date' => '2026-12-03',
                'type' => 'special_hours',
                'start_time' => '10:00',
                'end_time' => '14:00',
            ]
        );

        $response->assertUnprocessable();
    }

    public function test_it_rejects_special_hours_when_weekly_schedule_is_inactive(): void
    {
        $this->doctor->schedules()
            ->where('clinic_id', $this->clinic->id)
            ->update(['is_active' => false]);

        $response = $this->postJson(
            "/api/doctor/clinics/{$this->clinic->id}/schedule-exceptions",
            [
                'exception_date' => '2026-12-09',
                'type' => 'special_hours',
                'start_time' => '10:00',
                'end_time' => '14:00',
            ]
        );

        $response->assertUnprocessable()
            ->assertJsonValidationErrors('exception_date');
    }

    public function test_it_rejects_duplicate_exception_for_same_date_and_clinic(): void
    {
        $data = [
            'exception_date' => '2026-12-03',
            'type' => 'closed',
        ];

        $this->postJson(
            "/api/doctor/clinics/{$this->clinic->id}/schedule-exceptions",
            $data
        )->assertCreated();

        

        $response = $this->postJson(
            "/api/doctor/clinics/{$this->clinic->id}/schedule-exceptions",
            $data
        );

        $response->assertUnprocessable()
            ->assertJsonValidationErrors('exception_date');
    }

    public function test_it_allows_same_exception_date_in_another_clinic(): void
    {
        $anotherClinic = Clinic::factory()->create();

        $this->doctor->clinics()->attach($anotherClinic->id, [
            'consultation_fee' => 1000,
            'is_active' => true,
        ]);

        $response = $this->postJson(
            "/api/doctor/clinics/{$anotherClinic->id}/schedule-exceptions",
            [
                'exception_date' => '2026-12-03',
                'type' => 'closed',
            ]
        );

        $response->assertCreated();
    }

    public function test_it_allows_another_doctor_to_create_exception_for_same_date_and_clinic(): void
    {
        $anotherUser = User::factory()->doctor()->create();

        $anotherDoctor = Doctor::factory()->create([
            'user_id' => $anotherUser->id,
        ]);

        $anotherDoctor->clinics()->attach($this->clinic->id, [
            'consultation_fee' => 1000,
            'is_active' => true,
        ]);

        // Authenticate as the other doctor
        $this->actingAs($anotherUser, 'sanctum');

        $response = $this->postJson(
            "/api/doctor/clinics/{$this->clinic->id}/schedule-exceptions",
            [
                'exception_date' => '2026-12-03',
                'type' => 'closed',
            ]
        );

        $response->assertCreated();
    }

    public function test_it_rejects_creating_exception_for_unrelated_clinic(): void
    {
        $anotherClinic = Clinic::factory()->create();

        $response = $this->postJson(
            "/api/doctor/clinics/{$anotherClinic->id}/schedule-exceptions",
            [
                'exception_date' => '2026-12-03',
                'type' => 'closed',
            ]
        );

        $response->assertForbidden();
    }

    public function test_it_prevents_non_doctor_from_creating_exception(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user, 'sanctum');

        $response = $this->postJson(
            "/api/doctor/clinics/{$this->clinic->id}/schedule-exceptions",
            [
                'exception_date' => '2026-12-09',
                'type' => 'closed',
                'reason' => 'Holiday',
            ]
        );

        $response->assertForbidden();
    }


    // Update
    public function test_it_rejects_changing_exception_date_when_updating_exception(): void
    {
        $response = $this->patchJson(
            "/api/doctor/schedule-exceptions/{$this->closed_exception->id}",
            [
                'exception_date' => '2026-12-05',
            ]
        );

        $response->assertUnprocessable()
            ->assertJsonValidationErrors('exception_date');
    }

    public function test_it_rejects_invalid_type_when_updating_exception(): void
    {
        $response = $this->patchJson(
            "/api/doctor/schedule-exceptions/{$this->closed_exception->id}",
            [
                'type' => 'holiday',
            ]
        );

        $response->assertUnprocessable()
            ->assertJsonValidationErrors('type');
    }

    public function test_it_rejects_invalid_start_time_format_when_updating_exception(): void
    {
        $response = $this->patchJson(
            "/api/doctor/schedule-exceptions/{$this->special_hours_exception->id}",
            [
                'start_time' => 'invalid',
            ]
        );

        $response->assertUnprocessable()
            ->assertJsonValidationErrors('start_time');
    }

    public function test_it_rejects_invalid_end_time_format_when_updating_exception(): void
    {
        $response = $this->patchJson(
            "/api/doctor/schedule-exceptions/{$this->special_hours_exception->id}",
            [
                'end_time' => 'invalid',
            ]
        );

        $response->assertUnprocessable()
            ->assertJsonValidationErrors('end_time');
    }

    public function test_it_rejects_end_time_before_start_time_when_updating_exception(): void
    {
        $response = $this->patchJson(
            "/api/doctor/schedule-exceptions/{$this->special_hours_exception->id}",
            [
                'start_time' => '14:00',
                'end_time' => '12:00',
            ]
        );

        $response->assertUnprocessable()
            ->assertJsonValidationErrors('end_time');
    }

    public function test_it_rejects_equal_start_and_end_times_when_updating_exception(): void
    {
        $response = $this->patchJson(
            "/api/doctor/schedule-exceptions/{$this->special_hours_exception->id}",
            [
                'start_time' => '12:00',
                'end_time' => '12:00',
            ]
        );

        $response->assertUnprocessable()
            ->assertJsonValidationErrors('end_time');
    }

    public function test_it_rejects_clearing_start_time_only_when_updating_special_hours(): void
    {
        $response = $this->patchJson(
            "/api/doctor/schedule-exceptions/{$this->special_hours_exception->id}",
            [
                'start_time' => null,
            ]
        );

        $response->assertUnprocessable()
            ->assertJsonValidationErrors('start_time');
    }

    public function test_it_rejects_clearing_end_time_only_when_updating_special_hours(): void
    {
        $response = $this->patchJson(
            "/api/doctor/schedule-exceptions/{$this->special_hours_exception->id}",
            [
                'end_time' => null,
            ]
        );

        $response->assertUnprocessable()
            ->assertJsonValidationErrors('end_time');
    }

    public function test_it_accepts_valid_start_and_end_times_when_updating_special_hours(): void
    {
        $response = $this->patchJson(
            "/api/doctor/schedule-exceptions/{$this->special_hours_exception->id}",
            [
                'start_time' => '11:00',
                'end_time' => '15:00',
            ]
        );

        $response->assertOk()
            ->assertJsonPath('data.start_time', '11:00')
            ->assertJsonPath('data.end_time', '15:00');
    }

    public function test_it_rejects_changing_closed_exception_to_special_hours_without_matching_schedule(): void
    {
        $response = $this->patchJson(
            "/api/doctor/schedule-exceptions/{$this->closed_exception->id}",
            [
                'type' => 'special_hours',
                'start_time' => '10:00',
                'end_time' => '14:00',
            ]
        );

        $response->assertUnprocessable()
            ->assertJsonValidationErrors('exception_date');
    }

    public function test_it_rejects_changing_closed_exception_to_special_hours_when_schedule_is_inactive(): void
    {
        $this->doctor->schedules()
            ->where('clinic_id', $this->clinic->id)
            ->update(['is_active' => false]);

        $response = $this->patchJson(
            "/api/doctor/schedule-exceptions/{$this->closed_exception->id}",
            [
                'type' => 'special_hours',
                'start_time' => '10:00',
                'end_time' => '14:00',
            ]
        );

        $response->assertUnprocessable()
            ->assertJsonValidationErrors('exception_date');
    }

    public function test_it_prevents_doctor_from_updating_another_doctors_exception(): void
    {
        $anotherUser = User::factory()->doctor()->create();

        $anotherDoctor = Doctor::factory()->create([
            'user_id' => $anotherUser->id,
        ]);

        $anotherException = new ScheduleException([
            'exception_date' => '2026-12-08',
            'type' => 'closed',
            'reason' => 'Another doctor exception',
        ]);

        $anotherException->doctor()->associate($anotherDoctor);
        $anotherException->clinic()->associate($this->clinic);
        $anotherException->save();

        $response = $this->patchJson(
            "/api/doctor/schedule-exceptions/{$anotherException->id}",
            [
                'reason' => 'Unauthorized update',
            ]
        );

        $response->assertForbidden();
    }

    public function test_it_accepts_changing_closed_exception_to_special_hours_with_matching_schedule(): void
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

        $response = $this->patchJson(
            "/api/doctor/schedule-exceptions/{$this->closed_exception->id}",
            [
                'type' => 'special_hours',
                'start_time' => '10:00',
                'end_time' => '14:00',
            ]
        );

        $response->assertOk()
            ->assertJsonPath('data.type', 'special_hours')
            ->assertJsonPath('data.start_time', '10:00')
            ->assertJsonPath('data.end_time', '14:00');
    }

    public function test_it_clears_times_when_changing_special_hours_to_closed(): void
    {
        $response = $this->patchJson(
            "/api/doctor/schedule-exceptions/{$this->special_hours_exception->id}",
            [
                'type' => 'closed',
            ]
        );

        $response->assertOk()
            ->assertJsonPath('data.type', 'closed')
            ->assertJsonPath('data.start_time', null)
            ->assertJsonPath('data.end_time', null);

        $this->assertDatabaseHas('schedule_exceptions', [
            'id' => $this->special_hours_exception->id,
            'type' => 'closed',
            'start_time' => null,
            'end_time' => null,
        ]);
    }

    public function test_it_rejects_start_time_when_updating_closed_exception(): void
    {
        $response = $this->patchJson(
            "/api/doctor/schedule-exceptions/{$this->closed_exception->id}",
            [
                'start_time' => '10:00',
            ]
        );

        $response->assertUnprocessable()
            ->assertJsonValidationErrors('start_time');
    }

    public function test_it_rejects_end_time_when_updating_closed_exception(): void
    {
        $response = $this->patchJson(
            "/api/doctor/schedule-exceptions/{$this->closed_exception->id}",
            [
                'end_time' => '14:00',
            ]
        );

        $response->assertUnprocessable()
            ->assertJsonValidationErrors('end_time');
    }

    public function test_it_accepts_valid_reason_when_updating_exception(): void
    {
        $response = $this->patchJson(
            "/api/doctor/schedule-exceptions/{$this->closed_exception->id}",
            [
                'reason' => 'Updated reason',
            ]
        );

        $response->assertOk()
            ->assertJsonPath('data.reason', 'Updated reason');
    }

    public function test_it_rejects_reason_longer_than_255_characters_when_updating_exception(): void
    {
        $response = $this->patchJson(
            "/api/doctor/schedule-exceptions/{$this->closed_exception->id}",
            [
                'reason' => str_repeat('a', 256),
            ]
        );

        $response->assertUnprocessable()
            ->assertJsonValidationErrors('reason');
    }

    public function test_it_rejects_non_string_reason_when_updating_exception(): void
    {
        $response = $this->patchJson(
            "/api/doctor/schedule-exceptions/{$this->closed_exception->id}",
            [
                'reason' => ['invalid'],
            ]
        );

        $response->assertUnprocessable()
            ->assertJsonValidationErrors('reason');
    }

    public function test_it_allows_clearing_reason_when_updating_exception(): void
    {
        $response = $this->patchJson(
            "/api/doctor/schedule-exceptions/{$this->closed_exception->id}",
            [
                'reason' => null,
            ]
        );

        $response->assertOk()
            ->assertJsonPath('data.reason', null);
    }

    public function test_it_prevents_non_doctor_from_updating_exception(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user, 'sanctum');

        $response = $this->patchJson(
            "/api/doctor/schedule-exceptions/{$this->closed_exception->id}",
            [
                'reason' => 'Updated reason',
            ]
        );

        $response->assertForbidden();
    }


    // Destroy
    public function test_it_allows_doctor_to_delete_own_exception(): void
    {
        $response = $this->deleteJson(
            "/api/doctor/schedule-exceptions/{$this->closed_exception->id}"
        );

        $response->assertNoContent();

        $this->assertDatabaseMissing('schedule_exceptions', [
            'id' => $this->closed_exception->id,
        ]);
    }

    public function test_it_prevents_doctor_from_deleting_another_doctors_exception(): void
    {
        $anotherUser = User::factory()->doctor()->create();

        $anotherDoctor = Doctor::factory()->create([
            'user_id' => $anotherUser->id,
        ]);

        $anotherException = new ScheduleException([
            'exception_date' => '2026-12-08',
            'type' => 'closed',
            'reason' => 'Another doctor exception',
        ]);

        $anotherException->doctor()->associate($anotherDoctor);
        $anotherException->clinic()->associate($this->clinic);
        $anotherException->save();

        $response = $this->deleteJson(
            "/api/doctor/schedule-exceptions/{$anotherException->id}"
        );

        $response->assertForbidden();

        $this->assertDatabaseHas('schedule_exceptions', [
            'id' => $anotherException->id,
        ]);
    }

    public function test_it_allows_doctor_to_delete_own_special_hours_exception(): void
    {
        $response = $this->deleteJson(
            "/api/doctor/schedule-exceptions/{$this->special_hours_exception->id}"
        );

        $response->assertNoContent();

        $this->assertDatabaseMissing('schedule_exceptions', [
            'id' => $this->special_hours_exception->id,
        ]);
    }

    public function test_it_prevents_non_doctor_from_deleting_exception(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user, 'sanctum');

        $response = $this->deleteJson(
            "/api/doctor/schedule-exceptions/{$this->closed_exception->id}"
        );

        $response->assertForbidden();

        $this->assertDatabaseHas('schedule_exceptions', [
            'id' => $this->closed_exception->id,
        ]);
    }

}