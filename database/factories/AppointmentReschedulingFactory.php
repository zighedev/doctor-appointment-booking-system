<?php

namespace Database\Factories;

use App\Models\Appointment;
use App\Models\AppointmentSlot;
use App\Models\User;
use App\Models\AppointmentRescheduling;
use Illuminate\Database\Eloquent\Factories\Factory;

class AppointmentReschedulingFactory extends Factory
{
    public function definition(): array
    {
        return [
            'appointment_id' => Appointment::factory(),
            'old_slot_id' => AppointmentSlot::factory(),
            'new_slot_id' => AppointmentSlot::factory(),
            'changed_by_id' => User::factory(),
            'reason' => fake()->optional()->sentence(),
        ];
    }
}
