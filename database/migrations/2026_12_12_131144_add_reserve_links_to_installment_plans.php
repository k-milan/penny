<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('allocations', function (Blueprint $table): void {
            $table->foreignId('reserve_card_id')->nullable()->unique()->constrained('accounts')->restrictOnDelete();
        });
        Schema::table('installment_plans', function (Blueprint $table): void {
            $table->foreignId('conversion_credit_id')->nullable()->unique()->constrained('transactions')->restrictOnDelete();
            $table->decimal('principal_rounding', 15, 2)->default(0);
            $table->boolean('interest_in_credit')->default(false);
        });
    }

    public function down(): void
    {
        if (DB::table('allocations')->whereNotNull('reserve_card_id')->exists()) {
            throw new RuntimeException('Reconcile installment reserves before removing reserve links.');
        }
        Schema::table('installment_plans', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('conversion_credit_id');
            $table->dropColumn(['principal_rounding', 'interest_in_credit']);
        });
        Schema::table('allocations', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('reserve_card_id');
        });
    }
};
