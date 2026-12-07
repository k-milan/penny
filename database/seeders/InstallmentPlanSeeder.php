<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Models\InstallmentPlan;
use Illuminate\Database\Seeder;

final class InstallmentPlanSeeder extends Seeder
{
    public function run(): void
    {
        if (app()->environment('local')) {
            InstallmentPlan::factory()->create(['description' => 'Example installment']);
        }
    }
}
