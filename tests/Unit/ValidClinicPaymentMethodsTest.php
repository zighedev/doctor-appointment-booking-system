<?php

namespace Tests\Unit;

use App\Enums\PaymentPolicy;
use App\Rules\ValidClinicPaymentMethods;
use Illuminate\Support\Facades\Validator;
use Tests\TestCase;

class ValidClinicPaymentMethodsTest extends TestCase
{
    public function test_it_accepts_cash_and_card_for_pay_at_clinic(): void
    {
        $validator = Validator::make(
            [
                'payment_methods' => ['cash', 'card'],
            ],
            [
                'payment_methods' => [
                    new ValidClinicPaymentMethods(
                        PaymentPolicy::PAY_AT_CLINIC
                    ),
                ],
            ]
        );

        $this->assertTrue($validator->passes());
    }

    public function test_it_accepts_online_and_bank_transfer_for_online_only(): void
    {
        $validator = Validator::make(
            [
                'payment_methods' => ['online', 'bank_transfer'],
            ],
            [
                'payment_methods' => [
                    new ValidClinicPaymentMethods(
                        PaymentPolicy::ONLINE_ONLY
                    ),
                ],
            ]
        );

        $this->assertTrue($validator->passes());
    }

    public function test_it_accepts_clinic_and_remote_payment_methods_for_online_or_clinic(): void
    {
        $validator = Validator::make(
            [
                'payment_methods' => ['cash', 'card', 'online', 'bank_transfer'],
            ],
            [
                'payment_methods' => [
                    new ValidClinicPaymentMethods(
                        PaymentPolicy::ONLINE_OR_CLINIC
                    ),
                ],
            ]
        );

        $this->assertTrue($validator->passes());
    }

    public function test_it_rejects_clinic_payment_methods_for_online_only(): void
    {
        $validator = Validator::make(
            [
                'payment_methods' => ['cash', 'card'],
            ],
            [
                'payment_methods' => [
                    new ValidClinicPaymentMethods(
                        PaymentPolicy::ONLINE_ONLY
                    ),
                ],
            ]
        );

        $this->assertFalse($validator->passes());
        $this->assertTrue(
            $validator->errors()->has('payment_methods')
        );
    }

    public function test_it_rejects_unknown_payment_methods(): void
    {
        $validator = Validator::make(
            [
                'payment_methods' => ['cash', 'bitcoin'],
            ],
            [
                'payment_methods' => [
                    new ValidClinicPaymentMethods(
                        PaymentPolicy::PAY_AT_CLINIC
                    ),
                ],
            ]
        );

        $this->assertFalse($validator->passes());

        $this->assertTrue(
            $validator->errors()->has('payment_methods')
        );
    }

    public function test_it_rejects_duplicate_payment_methods(): void
    {
        $validator = Validator::make(
            [
                'payment_methods' => ['cash', 'cash'],
            ],
            [
                'payment_methods' => [
                    new ValidClinicPaymentMethods(
                        PaymentPolicy::PAY_AT_CLINIC
                    ),
                ],
            ]
        );

        $this->assertFalse($validator->passes());

        $this->assertTrue(
            $validator->errors()->has('payment_methods')
        );
    }

    public function test_it_rejects_empty_payment_methods(): void
    {
        $validator = Validator::make(
            [
                'payment_methods' => [],
            ],
            [
                'payment_methods' => [
                    new ValidClinicPaymentMethods(
                        PaymentPolicy::PAY_AT_CLINIC
                    ),
                ],
            ]
        );

        $this->assertFalse($validator->passes());

        $this->assertTrue(
            $validator->errors()->has('payment_methods')
        );
    }

    public function test_it_rejects_non_string_payment_methods(): void
    {
        $validator = Validator::make(
            [
                'payment_methods' => ['cash', 123],
            ],
            [
                'payment_methods' => [
                    new ValidClinicPaymentMethods(
                        PaymentPolicy::PAY_AT_CLINIC
                    ),
                ],
            ]
        );

        $this->assertFalse($validator->passes());

        $this->assertTrue(
            $validator->errors()->has('payment_methods')
        );
    }

}