<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Actions\PostDueInstallments;
use App\Models\InstallmentPlan;
use Illuminate\Database\Seeder;

final class InstallmentPaymentSeeder extends Seeder
{
    public function run(PostDueInstallments $postDueInstallments): void
    {
        if (app()->environment('local')) {
            $dueOn = today()->toDateString();
            $plan = InstallmentPlan::factory()->create([
                'description' => 'Example installment with history',
                'first_due_on' => $dueOn,
                'next_due_on' => $dueOn,
            ]);

            $postDueInstallments->handle($plan->id);
        }
    }
}
