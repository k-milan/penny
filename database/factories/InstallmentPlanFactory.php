<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Enums\AccountType;
use App\Enums\AllocationType;
use App\Models\Account;
use App\Models\Allocation;
use App\Models\InstallmentPlan;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<InstallmentPlan> */
final class InstallmentPlanFactory extends Factory
{
    public function definition(): array
    {
        $firstDue = today()->addMonthNoOverflow()->toDateString();

        return [
            'account_id' => static fn (): int => Account::query()->create([
                'user_id' => User::factory()->create()->id,
                'name' => 'Credit card',
                'type' => AccountType::CreditCard,
                'balance' => '0.00',
            ])->id,
            'allocation_id' => static fn (array $attributes): int => Allocation::query()->create([
                'user_id' => Account::query()->where('id', $attributes['account_id'])->firstOrFail()->user_id,
                'name' => 'Installments',
                'type' => AllocationType::Normal,
                'balance' => '0.00',
            ])->id,
            'description' => fake()->words(3, true),
            'amount' => '250.00',
            'installment_count' => 3,
            'first_due_on' => $firstDue,
            'next_due_on' => $firstDue,
        ];
    }
}
