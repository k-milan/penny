<?php

declare(strict_types=1);

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property-read int $number
 * @property-read int|null $transaction_id
 * @property-read CarbonImmutable $due_on
 * @property-read string $amount
 * @property-read Transaction|null $transaction
 */
final class InstallmentPayment extends Model
{
    /** @use HasFactory<\Database\Factories\InstallmentPaymentFactory> */
    use HasFactory;

    /** @return BelongsTo<Transaction, $this> */
    public function transaction(): BelongsTo
    {
        return $this->belongsTo(Transaction::class);
    }

    protected function casts(): array
    {
        return [
            'number' => 'integer',
            'due_on' => 'immutable_date',
            'amount' => 'decimal:2',
        ];
    }
}
