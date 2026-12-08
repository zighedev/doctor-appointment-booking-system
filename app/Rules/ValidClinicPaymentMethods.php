<?php

namespace App\Rules;

use App\Enums\PaymentMethod;
use App\Enums\PaymentPolicy;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Translation\PotentiallyTranslatedString;

class ValidClinicPaymentMethods implements ValidationRule
{

    public function __construct(
        private PaymentPolicy $policy
    ) {}

    /**
     * Run the validation rule.
     *
     * @param  Closure(string, ?string=): PotentiallyTranslatedString  $fail
     */
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_array($value) || empty($value)) {
            $fail('At least one payment method is required.');

            return;
        }

        foreach ($value as $method) {
            if (! is_string($method)) {
                $fail('Each payment method must be a string.');

                return;
            }
        }

        if (count($value) !== count(array_unique($value))) {
            $fail('Duplicate payment methods are not allowed.');

            return;
        }

        $allowedMethods = array_column(PaymentMethod::cases(), 'value');

        foreach ($value as $method) {
            if (! in_array($method, $allowedMethods, true)) {
                $fail('One or more payment methods are invalid.');

                return;
            }
        }

        $hasClinicPayment = count(array_intersect(
            $value,
            [
                PaymentMethod::CASH->value,
                PaymentMethod::CARD->value,
            ]
        )) > 0;

        $hasRemotePayment = count(array_intersect(
            $value,
            [
                PaymentMethod::ONLINE->value,
                PaymentMethod::BANK_TRANSFER->value,
            ]
        )) > 0;

        $isValid = match ($this->policy) {
            PaymentPolicy::PAY_AT_CLINIC => $hasClinicPayment,
            PaymentPolicy::ONLINE_ONLY => $hasRemotePayment,
            PaymentPolicy::ONLINE_OR_CLINIC => $hasClinicPayment && $hasRemotePayment,
        };

        if (! $isValid) {
            $fail('Payment methods do not match the clinic payment policy.');
        }
    }
}
