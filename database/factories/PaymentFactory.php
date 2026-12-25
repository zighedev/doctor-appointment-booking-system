<?php

namespace Database\Factories;

use App\Enums\PaymentMethod;
use App\Enums\PaymentStatus;
use App\Models\Appointment;
use App\Models\Payment;
use Illuminate\Database\Eloquent\Factories\Factory;

class PaymentFactory extends Factory
{
    public function definition(): array
    {
        return [
            'appointment_id' => Appointment::factory(),
            'amount' => fake()->randomFloat(2, 100, 5000),
            'currency' => 'DZD',
            'payment_method' => fake()->randomElement(
                array_column(PaymentMethod::cases(), 'value')
            ),
            'transaction_id' => fake()->unique()->uuid(),
            'status' => PaymentStatus::PENDING->value,
        ];
    }
}
