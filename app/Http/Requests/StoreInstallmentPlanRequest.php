<?php

declare(strict_types=1);

namespace App\Http\Requests;

use App\Enums\AccountType;
use App\Models\Account;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

final class StoreInstallmentPlanRequest extends FormRequest
{
    /** @return array<string, list<mixed>> */
    public static function rulesFor(?int $userId): array
    {
        return [
            'conversion_credit_id' => ['nullable', 'integer', 'min:1'],
            'description' => ['required', 'string', 'max:255'],
            'allocation_id' => ['required', 'integer', Rule::exists('allocations', 'id')->whereNull('reserve_card_id')->where('user_id', $userId)],
            'amount' => ['required', 'regex:/^\d{1,13}(?:\.\d{1,2})?$/', 'numeric', 'gt:0'],
            'installment_fee' => ['nullable', 'regex:/^\d{1,13}(?:\.\d{1,2})?$/'],
            'monthly_interest' => ['nullable', 'regex:/^\d{1,13}(?:\.\d{1,2})?$/'],
            'installment_count' => ['required', 'integer', 'between:1,120'],
            'first_due_on' => ['required', 'date_format:Y-m-d', 'after_or_equal:today'],
        ];
    }

    public static function validateTotal(Validator $validator): void
    {
        if ($validator->errors()->isNotEmpty()) {
            return;
        }

        $principal = $validator->getData()['amount'] ?? null;
        $interest = $validator->getData()['monthly_interest'] ?? '0';
        $fee = $validator->getData()['installment_fee'] ?? '0';
        if (is_numeric($principal) && is_numeric($interest) && is_numeric($fee)
            && bccomp(bcadd(bcadd((string) $principal, (string) $interest, 2), (string) $fee, 2), '9999999999999.99', 2) > 0) {
            $validator->errors()->add('amount', 'The combined charge is too large.');
        }
    }

    public function authorize(): bool
    {
        $account = $this->route('account');

        return $account instanceof Account
            && $account->type === AccountType::CreditCard
            && $account->user_id === $this->user()?->id;
    }

    /** @return array<string, list<mixed>> */
    public function rules(): array
    {
        return self::rulesFor($this->user()?->id);
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(self::validateTotal(...));
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return [
            'allocation_id.exists' => 'Choose one of your allocations.',
            'installment_fee.regex' => 'Enter a nonnegative fee with up to two decimal places.',
            'monthly_interest.regex' => 'Enter nonnegative monthly interest with up to two decimal places.',
            'amount.regex' => 'Enter a positive amount with up to two decimal places.',
            'first_due_on.after_or_equal' => 'Choose today or a future date for the first charge.',
        ];
    }

    protected function prepareForValidation(): void
    {
        $this->mergeIfMissing(['first_due_on' => today()->toDateString()]);
    }
}
