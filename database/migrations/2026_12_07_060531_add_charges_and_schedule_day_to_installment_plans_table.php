<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('installment_plans', function (Blueprint $table): void {
            $table->decimal('installment_fee', 15, 2)->default(0);
            $table->decimal('monthly_interest', 15, 2)->default(0);
            $table->unsignedTinyInteger('schedule_day')->nullable();
            $table->date('last_posted_on')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('installment_plans', function (Blueprint $table): void {
            $table->dropColumn(['installment_fee', 'monthly_interest', 'schedule_day', 'last_posted_on']);
        });
    }
};
