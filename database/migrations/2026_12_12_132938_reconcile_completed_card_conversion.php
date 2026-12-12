<?php

declare(strict_types=1);

use App\Actions\ReconcileCompletedConversion;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    public function up(): void
    {
        app(ReconcileCompletedConversion::class)->handle(2229, [2230, 2231, 2232], 'ddb255a5d38c6d12b47347bc6ed2823a08554b9f20eb7afcf68965ef504f0990');
    }

    public function down(): void
    {
        // Reverting application code must preserve posted financial history.
    }
};
