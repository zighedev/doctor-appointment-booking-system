<?php

namespace Tests\Feature\Clinics;

use App\Enums\PaymentPolicy;
use App\Models\Clinic;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

class StoreClinicRequestTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private array $validData;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = User::factory()->admin()->create();

        $this->validData = [
            'name' => 'Central Clinic',
            'address' => 'Main Street',
            'city' => 'Zitouna',
            'country' => 'Algeria',
            'payment_methods' => ['cash', 'online'],
        ];
    }

    private function createClinic(array $data = [])
    {
        return $this->actingAs($this->admin, 'sanctum')
            ->postJson('/api/admin/clinics', array_merge($this->validData, $data));
    }


    public function test_it_requires_name(): void
    {
        $this->createClinic(['name' => ''])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('name');
    }

    public function test_it_rejects_name_that_is_not_a_string(): void
    {
        $this->createClinic(['name' => 123])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('name');
    }

    public function test_it_rejects_name_longer_than_200_characters(): void
    {
        $this->createClinic(['name' => str_repeat('a', 201)])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('name');
    }

    public function test_it_accepts_null_phone(): void
    {
        $this->createClinic(['phone' => null])
            ->assertCreated();
    }

    public function test_it_rejects_phone_that_is_not_a_string(): void
    {
        $this->createClinic(['phone' => 123])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('phone');
    }

    public function test_it_rejects_phone_longer_than_30_characters(): void
    {
        $this->createClinic(['phone' => str_repeat('1', 31)])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('phone');
    }

    public function test_it_rejects_duplicate_phone(): void
    {
        Clinic::factory()->create([
            'phone' => '0555123456',
        ]);

        $this->createClinic(['phone' => '0555123456'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('phone');
    }

    public function test_it_accepts_unique_phone(): void
    {
        $this->createClinic(['phone' => '0555987654'])
            ->assertCreated();
    }

    public function test_it_accepts_null_email(): void
    {
        $this->createClinic(['email' => null])
            ->assertCreated();
    }

    public function test_it_rejects_invalid_email(): void
    {
        $this->createClinic(['email' => 'invalid-email'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('email');
    }

    public function test_it_rejects_email_longer_than_255_characters(): void
    {
        $email = str_repeat('a', 247) . '@test.com';

        $this->createClinic(['email' => $email])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('email');
    }

    public function test_it_rejects_duplicate_email(): void
    {
        Clinic::factory()->create([
            'email' => 'clinic@example.com',
        ]);

        $this->createClinic(['email' => 'clinic@example.com'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('email');
    }

    public function test_it_accepts_unique_email(): void
    {
        $this->createClinic(['email' => 'another@example.com'])
            ->assertCreated();
    }

    public function test_it_accepts_null_description(): void
    {
        $this->createClinic(['description' => null])
            ->assertCreated();
    }

    public function test_it_rejects_description_that_is_not_a_string(): void
    {
        $this->createClinic(['description' => 123])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('description');
    }

    public function test_it_requires_address(): void
    {
        $this->createClinic(['address' => ''])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('address');
    }

    public function test_it_rejects_address_that_is_not_a_string(): void
    {
        $this->createClinic(['address' => 123])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('address');
    }

    public function test_it_rejects_address_longer_than_255_characters(): void
    {
        $this->createClinic(['address' => str_repeat('a', 256)])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('address');
    }

    public function test_it_requires_city(): void
    {
        $this->createClinic(['city' => ''])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('city');
    }

    public function test_it_rejects_city_that_is_not_a_string(): void
    {
        $this->createClinic(['city' => 123])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('city');
    }

    public function test_it_rejects_city_longer_than_100_characters(): void
    {
        $this->createClinic(['city' => str_repeat('a', 101)])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('city');
    }

    public function test_it_accepts_null_state(): void
    {
        $this->createClinic(['state' => null])
            ->assertCreated();
    }

    public function test_it_rejects_state_that_is_not_a_string(): void
    {
        $this->createClinic(['state' => 123])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('state');
    }

    public function test_it_rejects_state_longer_than_100_characters(): void
    {
        $this->createClinic(['state' => str_repeat('a', 101)])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('state');
    }

    public function test_it_requires_country(): void
    {
        $this->createClinic(['country' => ''])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('country');
    }

    public function test_it_rejects_country_that_is_not_a_string(): void
    {
        $this->createClinic(['country' => 123])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('country');
    }

    public function test_it_rejects_country_longer_than_100_characters(): void
    {
        $this->createClinic(['country' => str_repeat('a', 101)])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('country');
    }

    public function test_it_accepts_null_latitude(): void
    {
        $this->createClinic(['latitude' => null])
            ->assertCreated();
    }

    public function test_it_rejects_non_numeric_latitude(): void
    {
        $this->createClinic(['latitude' => 'invalid'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('latitude');
    }

    public function test_it_rejects_latitude_below_minus_90(): void
    {
        $this->createClinic(['latitude' => -90.1])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('latitude');
    }

    public function test_it_rejects_latitude_above_90(): void
    {
        $this->createClinic(['latitude' => 90.1])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('latitude');
    }

    public function test_it_accepts_latitude_boundaries(): void
    {
        $this->createClinic(['latitude' => -90])
            ->assertCreated();

        $this->createClinic(['latitude' => 90])
            ->assertCreated();
    }

    public function test_it_accepts_null_longitude(): void
    {
        $this->createClinic(['longitude' => null])
            ->assertCreated();
    }

    public function test_it_rejects_non_numeric_longitude(): void
    {
        $this->createClinic(['longitude' => 'invalid'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('longitude');
    }

    public function test_it_rejects_longitude_below_minus_180(): void
    {
        $this->createClinic(['longitude' => -180.1])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('longitude');
    }

    public function test_it_rejects_longitude_above_180(): void
    {
        $this->createClinic(['longitude' => 180.1])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('longitude');
    }

    public function test_it_accepts_longitude_boundaries(): void
    {
        $this->createClinic(['longitude' => -180])
            ->assertCreated();

        $this->createClinic(['longitude' => 180])
            ->assertCreated();
    }

    public function test_it_accepts_null_timezone(): void
    {
        $this->createClinic(['timezone' => null])
            ->assertCreated();
    }

    public function test_it_rejects_invalid_timezone(): void
    {
        $this->createClinic(['timezone' => 'Invalid/Timezone'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('timezone');
    }

    public function test_it_accepts_valid_booking_confirmation_mode(): void
    {
        $this->createClinic([
            'booking_confirmation_mode' => 'auto_confirm',
        ])->assertCreated();
    }

    public function test_it_rejects_invalid_booking_confirmation_mode(): void
    {
        $this->createClinic([
            'booking_confirmation_mode' => 'invalid_mode',
        ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('booking_confirmation_mode');
    }

    public function test_it_accepts_valid_payment_policy(): void
    {
        $this->createClinic([
            'payment_policy' => PaymentPolicy::PAY_AT_CLINIC->value,
            'payment_methods' => ['cash'],
        ])->assertCreated();
    }
        
    public function test_it_accepts_valid_payment_methods_for_default_payment_policy(): void
    {
        $this->createClinic()
            ->assertCreated()
            ->assertJsonPath('data.payment_methods', ['cash', 'online']);
    }

    public function test_it_rejects_payment_methods_that_do_not_match_payment_policy(): void
    {
        $this->createClinic([
            'payment_policy' => 'online_only',
            'payment_methods' => ['cash', 'card'],
        ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('payment_methods');
    }

    #[DataProvider('invalidPaymentMethodsProvider')]
    public function test_it_rejects_invalid_payment_methods(array $paymentMethods): void
    {
        $this->createClinic(['payment_methods' => $paymentMethods])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('payment_methods');
    }

    public static function invalidPaymentMethodsProvider(): array
    {
        return [
            'empty' => [[]],
            'unknown method' => [['crypto']],
            'mixed valid and invalid methods' => [['cash', 'crypto']],
            'duplicate methods' => [['cash', 'cash', 'online']],
            'null method' => [['cash', null]],
            'numeric method' => [['cash', 123]],
        ];
    }

    public function test_it_rejects_invalid_payment_policy(): void
    {
        $this->createClinic(['payment_policy' => 'invalid_policy'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('payment_policy');
    }

    #[DataProvider('validPaymentPolicyProvider')]
    public function test_it_accepts_valid_payment_methods_for_each_policy(
        string $policy,
        array $methods
    ): void {

        $this->createClinic([
            'payment_policy' => $policy,
            'payment_methods' => $methods,
        ])->assertCreated();
    }

    public static function validPaymentPolicyProvider(): array
    {
        return [
            'pay at clinic'    => [ PaymentPolicy::PAY_AT_CLINIC->value, ['cash', 'card'] ],
            'online only'      => [ PaymentPolicy::ONLINE_ONLY->value, ['online', 'bank_transfer'] ],
            'online or clinic' => [ PaymentPolicy::ONLINE_OR_CLINIC->value, ['cash', 'online'] ],
        ];
    }

    #[DataProvider('invalidPaymentPolicyProvider')]
    public function test_it_rejects_payment_methods_incompatible_with_policy(
        string $policy,
        array $methods
    ): void {
        $this->createClinic([
            'payment_policy' => $policy,
            'payment_methods' => $methods,
        ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('payment_methods');
    }

    public static function invalidPaymentPolicyProvider(): array
    {
        return [
            'pay at clinic without clinic payment' => [
                PaymentPolicy::PAY_AT_CLINIC->value,
                ['online', 'bank_transfer'],
            ],
            'online only without remote payment' => [
                PaymentPolicy::ONLINE_ONLY->value,
                ['cash', 'card'],
            ],
            'online or clinic without remote payment' => [
                PaymentPolicy::ONLINE_OR_CLINIC->value,
                ['cash', 'card'],
            ],
            'online or clinic without clinic payment' => [
                PaymentPolicy::ONLINE_OR_CLINIC->value,
                ['online', 'bank_transfer'],
            ],
        ];
    }

    public function test_it_requires_payment_methods(): void
    {
        $data = $this->validData;
        unset($data['payment_methods']);

        $this->actingAs($this->admin, 'sanctum')
            ->postJson('/api/admin/clinics', $data)
            ->assertUnprocessable()
            ->assertJsonValidationErrors('payment_methods');
    }

    public function test_it_rejects_payment_methods_that_are_not_an_array(): void
    {
        $this->createClinic([
            'payment_methods' => 'cash',
        ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('payment_methods');
    }

    public function test_it_uses_default_payment_policy_when_not_provided(): void
    {
        $this->createClinic()
             ->assertCreated()
             ->assertJsonPath('data.payment_policy', PaymentPolicy::ONLINE_OR_CLINIC->value);
    }

    public function test_it_accepts_valid_reschedule_cutoff_hours(): void
    {
        $this->createClinic([
            'reschedule_cutoff_hours' => 24,
        ])->assertCreated();
    }

    public function test_it_rejects_non_integer_reschedule_cutoff_hours(): void
    {
        $this->createClinic([
            'reschedule_cutoff_hours' => 'abc',
        ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('reschedule_cutoff_hours');
    }

    public function test_it_rejects_reschedule_cutoff_hours_below_zero(): void
    {
        $this->createClinic([
            'reschedule_cutoff_hours' => -1,
        ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('reschedule_cutoff_hours');
    }

    public function test_it_rejects_reschedule_cutoff_hours_above_168(): void
    {
        $this->createClinic([
            'reschedule_cutoff_hours' => 169,
        ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('reschedule_cutoff_hours');
    }

    public function test_it_accepts_valid_confirmation_timeout_minutes(): void
    {
        $this->createClinic([
            'confirmation_timeout_minutes' => 30,
        ])->assertCreated();
    }

    public function test_it_rejects_non_integer_confirmation_timeout_minutes(): void
    {
        $this->createClinic([
            'confirmation_timeout_minutes' => 'abc',
        ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('confirmation_timeout_minutes');
    }

    public function test_it_rejects_confirmation_timeout_minutes_below_5(): void
    {
        $this->createClinic([
            'confirmation_timeout_minutes' => 4,
        ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('confirmation_timeout_minutes');
    }

    public function test_it_rejects_confirmation_timeout_minutes_above_1440(): void
    {
        $this->createClinic([
            'confirmation_timeout_minutes' => 1441,
        ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('confirmation_timeout_minutes');
    }

    public function test_it_accepts_valid_payment_timeout_minutes(): void
    {
        $this->createClinic([
            'payment_timeout_minutes' => 30,
        ])->assertCreated();
    }

    public function test_it_rejects_non_integer_payment_timeout_minutes(): void
    {
        $this->createClinic([
            'payment_timeout_minutes' => 'abc',
        ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('payment_timeout_minutes');
    }

    public function test_it_rejects_payment_timeout_minutes_below_5(): void
    {
        $this->createClinic([
            'payment_timeout_minutes' => 4,
        ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('payment_timeout_minutes');
    }

    public function test_it_rejects_payment_timeout_minutes_above_120(): void
    {
        $this->createClinic([
            'payment_timeout_minutes' => 121,
        ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('payment_timeout_minutes');
    }    

}