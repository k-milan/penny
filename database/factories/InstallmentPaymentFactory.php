<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\InstallmentPayment;
use App\Models\InstallmentPlan;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<InstallmentPayment> */
final class InstallmentPaymentFactory extends Factory
{
    public function definition(): array
    {
        return [
            'installment_plan_id' => InstallmentPlan::factory(),
            'number' => 1,
            'due_on' => today()->toDateString(),
            'amount' => '250.00',
        ];
    }
}
