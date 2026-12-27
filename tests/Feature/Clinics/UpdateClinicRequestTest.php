<?php

namespace Tests\Feature\Clinics;

use App\Enums\PaymentPolicy;
use App\Models\Clinic;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class UpdateClinicRequestTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;
    private Clinic $clinic;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = User::factory()->admin()->create();
        $this->clinic = Clinic::factory()->create([
            'name' => 'Central Clinic',
            'phone' => '0555123456',
            'email' => 'clinic@example.com',
            'address' => 'Main Street',
            'city' => 'Zitouna',
            'country' => 'Algeria',
            'payment_methods' => ['cash', 'online'],
        ]);
    }

    private function updateClinic(array $data = [])
    {
        return $this->actingAs($this->admin, 'sanctum')
            ->patchJson("/api/admin/clinics/{$this->clinic->id}", $data);
    }

    public function test_it_rejects_empty_update_request(): void
    {
        $this->updateClinic()
            ->assertUnprocessable()
            ->assertJsonValidationErrors('request');
    }

    public function test_it_accepts_valid_name(): void
    {
        $this->updateClinic(['name' => 'New Clinic'])
            ->assertOk();
    }

    public function test_it_rejects_empty_name(): void
    {
        $this->updateClinic(['name' => ''])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('name');
    }

    public function test_it_rejects_name_longer_than_200_characters(): void
    {
        $this->updateClinic(['name' => str_repeat('a', 201)])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('name');
    }

    public function test_it_accepts_null_phone(): void
    {
        $this->updateClinic(['phone' => null])
            ->assertOk();
    }

    public function test_it_accepts_unchanged_phone(): void
    {
        $this->updateClinic(['phone' => '0555123456'])
            ->assertOk();
    }

    public function test_it_rejects_phone_that_is_not_a_string(): void
    {
        $this->updateClinic(['phone' => 123])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('phone');
    }

    public function test_it_rejects_phone_longer_than_30_characters(): void
    {
        $this->updateClinic(['phone' => str_repeat('1', 31)])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('phone');
    }

    public function test_it_rejects_phone_used_by_another_clinic(): void
    {
        Clinic::factory()->create([
            'phone' => '0555987654',
        ]);

        $this->updateClinic(['phone' => '0555987654'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('phone');
    }

    public function test_it_accepts_null_email(): void
    {
        $this->updateClinic(['email' => null])
            ->assertOk();
    }

    public function test_it_accepts_unchanged_email(): void
    {
        $this->updateClinic(['email' => 'clinic@example.com'])
            ->assertOk();
    }

    public function test_it_rejects_invalid_email(): void
    {
        $this->updateClinic(['email' => 'invalid-email'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('email');
    }

    public function test_it_rejects_email_longer_than_255_characters(): void
    {
        $email = str_repeat('a', 247) . '@test.com';

        $this->updateClinic(['email' => $email])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('email');
    }

    public function test_it_rejects_email_used_by_another_clinic(): void
    {
        Clinic::factory()->create([
            'email' => 'another@example.com',
        ]);

        $this->updateClinic(['email' => 'another@example.com'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('email');
    }

    public function test_it_accepts_null_description(): void
    {
        $this->updateClinic(['description' => null])
            ->assertOk();
    }

    public function test_it_rejects_description_that_is_not_a_string(): void
    {
        $this->updateClinic(['description' => 123])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('description');
    }

    public function test_it_accepts_valid_address(): void
    {
        $this->updateClinic(['address' => 'New Street'])
            ->assertOk();
    }

    public function test_it_rejects_empty_address(): void
    {
        $this->updateClinic(['address' => ''])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('address');
    }

    public function test_it_rejects_address_longer_than_255_characters(): void
    {
        $this->updateClinic(['address' => str_repeat('a', 256)])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('address');
    }

    public function test_it_accepts_valid_city(): void
    {
        $this->updateClinic(['city' => 'Algiers'])
            ->assertOk();
    }

    public function test_it_rejects_empty_city(): void
    {
        $this->updateClinic(['city' => ''])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('city');
    }

    public function test_it_rejects_city_that_is_not_a_string(): void
    {
        $this->updateClinic(['city' => 123])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('city');
    }

    public function test_it_rejects_city_longer_than_100_characters(): void
    {
        $this->updateClinic(['city' => str_repeat('a', 101)])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('city');
    }

    public function test_it_accepts_null_state(): void
    {
        $this->updateClinic(['state' => null])
            ->assertOk();
    }

    public function test_it_rejects_state_that_is_not_a_string(): void
    {
        $this->updateClinic(['state' => 123])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('state');
    }

    public function test_it_rejects_state_longer_than_100_characters(): void
    {
        $this->updateClinic(['state' => str_repeat('a', 101)])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('state');
    }

    public function test_it_accepts_valid_country(): void
    {
        $this->updateClinic(['country' => 'Morocco'])
            ->assertOk();
    }

    public function test_it_rejects_empty_country(): void
    {
        $this->updateClinic(['country' => ''])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('country');
    }

    public function test_it_rejects_country_that_is_not_a_string(): void
    {
        $this->updateClinic(['country' => 123])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('country');
    }

    public function test_it_rejects_country_longer_than_100_characters(): void
    {
        $this->updateClinic(['country' => str_repeat('a', 101)])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('country');
    }

    public function test_it_accepts_null_latitude(): void
    {
        $this->updateClinic(['latitude' => null])
            ->assertOk();
    }

    public function test_it_rejects_non_numeric_latitude(): void
    {
        $this->updateClinic(['latitude' => 'invalid'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('latitude');
    }

    public function test_it_rejects_latitude_below_minus_90(): void
    {
        $this->updateClinic(['latitude' => -90.1])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('latitude');
    }

    public function test_it_rejects_latitude_above_90(): void
    {
        $this->updateClinic(['latitude' => 90.1])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('latitude');
    }

    public function test_it_accepts_latitude_boundaries(): void
    {
        $this->updateClinic(['latitude' => -90])
            ->assertOk();

        $this->updateClinic(['latitude' => 90])
            ->assertOk();
    }

    public function test_it_accepts_null_longitude(): void
    {
        $this->updateClinic(['longitude' => null])
            ->assertOk();
    }

    public function test_it_rejects_non_numeric_longitude(): void
    {
        $this->updateClinic(['longitude' => 'invalid'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('longitude');
    }

    public function test_it_rejects_longitude_below_minus_180(): void
    {
        $this->updateClinic(['longitude' => -180.1])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('longitude');
    }

    public function test_it_rejects_longitude_above_180(): void
    {
        $this->updateClinic(['longitude' => 180.1])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('longitude');
    }

    public function test_it_accepts_longitude_boundaries(): void
    {
        $this->updateClinic(['longitude' => -180])
            ->assertOk();

        $this->updateClinic(['longitude' => 180])
            ->assertOk();
    }

    public function test_it_accepts_null_timezone(): void
    {
        $this->updateClinic(['timezone' => null])
            ->assertOk();
    }

    public function test_it_rejects_invalid_timezone(): void
    {
        $this->updateClinic(['timezone' => 'Invalid/Timezone'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('timezone');
    }

    public function test_it_accepts_valid_booking_confirmation_mode(): void
    {
        $this->updateClinic([
            'booking_confirmation_mode' => 'manual_confirmation',
        ])->assertOk();
    }

    public function test_it_rejects_invalid_booking_confirmation_mode(): void
    {
        $this->updateClinic([
            'booking_confirmation_mode' => 'invalid_mode',
        ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('booking_confirmation_mode');
    }

    public function test_it_accepts_valid_payment_policy_with_compatible_payment_methods(): void
    {
        $this->updateClinic([
            'payment_policy' => PaymentPolicy::PAY_AT_CLINIC->value,
            'payment_methods' => ['cash'],
        ])->assertOk();
    }

    public function test_it_rejects_invalid_payment_policy(): void
    {
        $this->updateClinic([
            'payment_policy' => 'invalid_policy',
            'payment_methods' => ['cash', 'online'],
        ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('payment_policy');
    }

    public function test_it_requires_payment_methods_when_payment_policy_changes(): void
    {
        $this->updateClinic([
            'payment_policy' => PaymentPolicy::PAY_AT_CLINIC->value,
        ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('payment_methods');
    }

    public function test_it_accepts_payment_methods_compatible_with_existing_policy(): void
    {
        $this->updateClinic([
            'payment_methods' => ['card', 'bank_transfer'],
        ])->assertOk();
    }

    public function test_it_rejects_payment_methods_incompatible_with_existing_policy(): void
    {
        $this->updateClinic([
            'payment_methods' => ['cash', 'card'],
        ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('payment_methods');
    }

    public function test_it_accepts_valid_reschedule_cutoff_hours(): void
    {
        $this->updateClinic(['reschedule_cutoff_hours' => 24])
            ->assertOk();
    }

    public function test_it_rejects_non_integer_reschedule_cutoff_hours(): void
    {
        $this->updateClinic(['reschedule_cutoff_hours' => 'invalid'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('reschedule_cutoff_hours');
    }

    public function test_it_rejects_reschedule_cutoff_hours_below_zero(): void
    {
        $this->updateClinic(['reschedule_cutoff_hours' => -1])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('reschedule_cutoff_hours');
    }

    public function test_it_rejects_reschedule_cutoff_hours_above_168(): void
    {
        $this->updateClinic(['reschedule_cutoff_hours' => 169])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('reschedule_cutoff_hours');
    }

    public function test_it_accepts_valid_confirmation_timeout_minutes(): void
    {
        $this->updateClinic(['confirmation_timeout_minutes' => 30])
            ->assertOk();
    }

    public function test_it_rejects_non_integer_confirmation_timeout_minutes(): void
    {
        $this->updateClinic(['confirmation_timeout_minutes' => 'invalid'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('confirmation_timeout_minutes');
    }

    public function test_it_rejects_confirmation_timeout_minutes_below_five(): void
    {
        $this->updateClinic(['confirmation_timeout_minutes' => 4])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('confirmation_timeout_minutes');
    }

    public function test_it_rejects_confirmation_timeout_minutes_above_1440(): void
    {
        $this->updateClinic(['confirmation_timeout_minutes' => 1441])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('confirmation_timeout_minutes');
    }

    public function test_it_accepts_valid_payment_timeout_minutes(): void
    {
        $this->updateClinic(['payment_timeout_minutes' => 30])
            ->assertOk();
    }

    public function test_it_rejects_non_integer_payment_timeout_minutes(): void
    {
        $this->updateClinic(['payment_timeout_minutes' => 'invalid'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('payment_timeout_minutes');
    }

    public function test_it_rejects_payment_timeout_minutes_below_5(): void
    {
        $this->updateClinic(['payment_timeout_minutes' => 4])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('payment_timeout_minutes');
    }

    public function test_it_rejects_payment_timeout_minutes_above_120(): void
    {
        $this->updateClinic(['payment_timeout_minutes' => 121])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('payment_timeout_minutes');
    }
                
                
}
