<?php

namespace Tests\Feature\Appointments;

use App\Models\AppointmentSlot;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class StoreAppointmentRequestTest extends TestCase
{
    use RefreshDatabase;

    public function test_user_without_allowed_role_is_not_authorized(): void
    {
        $user = User::factory()->create([
            'is_active' => true,
        ]);

        $response = $this->actingAs($user)
            ->postJson('/api/appointments', []);

        $response->assertForbidden();
    }

    public function test_inactive_patient_is_not_authorized(): void
    {
        $user = User::factory()->patient()->create([
            'is_active' => false,
        ]);

        $response = $this->actingAs($user)
            ->postJson('/api/appointments', []);

        $response->assertForbidden();
    }

    public function test_active_patient_is_authorized(): void
    {
        $user = User::factory()->patient()->create([
            'is_active' => true,
        ]);

        $response = $this->actingAs($user)
            ->postJson('/api/appointments', []);

        $response->assertUnprocessable();
    }

    public function test_active_receptionist_is_authorized(): void
    {
        $user = User::factory()->receptionist()->create([
            'is_active' => true,
        ]);

        $response = $this->actingAs($user)
            ->postJson('/api/appointments', []);

        $response->assertUnprocessable();
    }

    public function test_active_admin_is_authorized(): void
    {
        $user = User::factory()->admin()->create([
            'is_active' => true,
        ]);

        $response = $this->actingAs($user)
            ->postJson('/api/appointments', []);

        $response->assertUnprocessable();
    }

    public function test_active_doctor_is_not_authorized(): void
    {
        $user = User::factory()->doctor()->create([
            'is_active' => true,
        ]);

        $response = $this->actingAs($user)
            ->postJson('/api/appointments', []);

        $response->assertForbidden();
    }

    public function test_patient_must_provide_slot_id_and_payment_method(): void
    {
        $user = User::factory()->patient()->create([
            'is_active' => true,
        ]);

        $response = $this->actingAs($user)
            ->postJson('/api/appointments', []);

        $response->assertUnprocessable()
            ->assertJsonValidationErrors(['slot_id', 'payment_method'])
            ->assertJsonMissingValidationErrors('patient_id');
    }

    public function test_receptionist_must_provide_patient_id(): void
    {
        $user = User::factory()->receptionist()->create([
            'is_active' => true,
        ]);

        $response = $this->actingAs($user)
            ->postJson('/api/appointments', []);

        $response->assertUnprocessable()
            ->assertJsonValidationErrors(['slot_id', 'payment_method', 'patient_id']);
    }

    public function test_admin_must_provide_patient_id(): void
    {
        $user = User::factory()->admin()->create([
            'is_active' => true,
        ]);

        $response = $this->actingAs($user)
            ->postJson('/api/appointments', []);

        $response->assertUnprocessable()
            ->assertJsonValidationErrors(['slot_id', 'payment_method', 'patient_id']);
    }

    public function test_slot_id_must_be_an_existing_integer(): void
    {
        $user = User::factory()->patient()->create([
            'is_active' => true,
        ]);

        $response = $this->actingAs($user)
            ->postJson('/api/appointments', [
                'slot_id' => 'invalid',
                'payment_method' => 'cash',
            ]);

        $response->assertUnprocessable()
            ->assertJsonValidationErrors(['slot_id']);
    }

    public function test_slot_id_must_exist(): void
    {
        $user = User::factory()->patient()->create([
            'is_active' => true,
        ]);

        $response = $this->actingAs($user)
            ->postJson('/api/appointments', [
                'slot_id' => 999999,
                'payment_method' => 'cash',
            ]);

        $response->assertUnprocessable()
            ->assertJsonValidationErrors(['slot_id']);
    }

    public function test_payment_method_must_be_valid(): void
    {
        $user = User::factory()->patient()->create([
            'is_active' => true,
        ]);

        $response = $this->actingAs($user)
            ->postJson('/api/appointments', [
                'slot_id' => AppointmentSlot::factory()->create()->id,
                'payment_method' => 'invalid',
            ]);

        $response->assertUnprocessable()
            ->assertJsonValidationErrors('payment_method');
    }

    #[DataProvider('validPaymentMethods')]
    public function test_payment_method_accepts_valid_values(string $method): void
    {
        $user = User::factory()->patient()->create([
            'is_active' => true,
        ]);

        $response = $this->actingAs($user)
            ->postJson('/api/appointments', [
                'slot_id' => AppointmentSlot::factory()->create()->id,
                'payment_method' => $method,
            ]);

        $response->assertJsonMissingValidationErrors('payment_method');
    }

    public static function validPaymentMethods(): array
    {
        return [
            'cash' => ['cash'],
            'card' => ['card'],
            'online' => ['online'],
            'bank transfer' => ['bank_transfer'],
        ];
    }

    public function test_patient_notes_must_be_a_string(): void
    {
        $user = User::factory()->patient()->create([
            'is_active' => true,
        ]);

        $response = $this->actingAs($user)
            ->postJson('/api/appointments', [
                'slot_id' => AppointmentSlot::factory()->create()->id,
                'payment_method' => 'cash',
                'patient_notes' => ['invalid'],
            ]);

        $response->assertUnprocessable()
            ->assertJsonValidationErrors('patient_notes');
    }

    public function test_patient_notes_can_be_null(): void
    {
        $user = User::factory()->patient()->create([
            'is_active' => true,
        ]);

        $response = $this->actingAs($user)
            ->postJson('/api/appointments', [
                'slot_id' => AppointmentSlot::factory()->create()->id,
                'payment_method' => 'cash',
                'patient_notes' => null,
            ]);

        $response->assertJsonMissingValidationErrors('patient_notes');
    }

    public function test_patient_id_must_be_an_integer(): void
    {
        $user = User::factory()->receptionist()->create([
            'is_active' => true,
        ]);

        $response = $this->actingAs($user)
            ->postJson('/api/appointments', [
                'slot_id' => AppointmentSlot::factory()->create()->id,
                'payment_method' => 'cash',
                'patient_id' => 'invalid',
            ]);

        $response->assertUnprocessable()
            ->assertJsonValidationErrors('patient_id');
    }

    public function test_patient_id_must_exist(): void
    {
        $user = User::factory()->receptionist()->create([
            'is_active' => true,
        ]);

        $response = $this->actingAs($user)
            ->postJson('/api/appointments', [
                'slot_id' => AppointmentSlot::factory()->create()->id,
                'payment_method' => 'cash',
                'patient_id' => 999999,
            ]);

        $response->assertUnprocessable()
            ->assertJsonValidationErrors('patient_id');
    }

    public function test_patient_id_can_be_null_for_patient(): void
    {
        $user = User::factory()->patient()->create([
            'is_active' => true,
        ]);

        $response = $this->actingAs($user)
            ->postJson('/api/appointments', [
                'slot_id' => AppointmentSlot::factory()->create()->id,
                'payment_method' => 'cash',
                'patient_id' => null,
            ]);

        $response->assertJsonMissingValidationErrors('patient_id');
    }

    public function test_receptionist_cannot_provide_null_patient_id(): void
    {
        $user = User::factory()->receptionist()->create([
            'is_active' => true,
        ]);

        $response = $this->actingAs($user)
            ->postJson('/api/appointments', [
                'slot_id' => AppointmentSlot::factory()->create()->id,
                'payment_method' => 'cash',
                'patient_id' => null,
            ]);

        $response->assertUnprocessable()
            ->assertJsonValidationErrors('patient_id');
    }

    public function test_admin_cannot_provide_null_patient_id(): void
    {
        $user = User::factory()->admin()->create([
            'is_active' => true,
        ]);

        $response = $this->actingAs($user)
            ->postJson('/api/appointments', [
                'slot_id' => AppointmentSlot::factory()->create()->id,
                'payment_method' => 'cash',
                'patient_id' => null,
            ]);

        $response->assertUnprocessable()
            ->assertJsonValidationErrors('patient_id');
    }
}