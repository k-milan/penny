<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('installment_payments', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('installment_plan_id')->constrained()->cascadeOnDelete();
            $table->foreignId('transaction_id')->nullable()->constrained()->nullOnDelete();
            $table->unsignedSmallInteger('number');
            $table->date('due_on');
            $table->decimal('amount', 15, 2);
            $table->timestamps();
            $table->unique(['installment_plan_id', 'number']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('installment_payments');
    }
};
