<?php

declare(strict_types=1);

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property-read int $id
 * @property-read bool $interest_in_credit
 * @property-read int|null $conversion_credit_id
 * @property-read numeric-string $principal_rounding
 * @property-read int $account_id
 * @property-read int $allocation_id
 * @property-read string $description
 * @property-read numeric-string $amount
 * @property-read numeric-string $installment_fee
 * @property-read numeric-string $monthly_interest
 * @property-read int|null $schedule_day
 * @property-read CarbonImmutable|null $last_posted_on
 * @property-read int $installment_count
 * @property-read int $posted_count
 * @property-read CarbonImmutable $first_due_on
 * @property-read CarbonImmutable|null $next_due_on
 * @property-read Account $account
 * @property-read Allocation $allocation
 * @property-read \Illuminate\Database\Eloquent\Collection<int, InstallmentPayment> $payments
 */
final class InstallmentPlan extends Model
{
    /** @use HasFactory<\Database\Factories\InstallmentPlanFactory> */
    use HasFactory;

    /** @return numeric-string */
    public function remainingPrincipal(): string
    {
        $remaining = $this->next_due_on === null ? 0 : max(0, $this->installment_count - $this->posted_count);

        return $remaining === 0 ? '0.00' : bcadd(bcmul($this->interest_in_credit ? $this->monthlyCharge() : $this->amount, (string) $remaining, 2), $this->principal_rounding ?? '0.00', 2);
    }

    /** @return numeric-string */
    public function principalFor(int $number): string
    {
        return bcadd($this->amount, ! $this->interest_in_credit && $number === $this->installment_count ? ($this->principal_rounding ?? '0.00') : '0.00', 2);
    }

    /** @return numeric-string */
    public function monthlyCharge(): string
    {
        return bcadd($this->amount, $this->monthly_interest, 2);
    }

    /** @return BelongsTo<Account, $this> */
    public function account(): BelongsTo
    {
        return $this->belongsTo(Account::class);
    }

    /** @return BelongsTo<Allocation, $this> */
    public function allocation(): BelongsTo
    {
        return $this->belongsTo(Allocation::class);
    }

    /** @return numeric-string */
    public function chargeFor(int $number): string
    {
        return bcadd(bcadd($this->principalFor($number), $this->monthly_interest, 2), $number === 1 ? $this->installment_fee : '0.00', 2);
    }

    public function dateAfter(CarbonImmutable $date): CarbonImmutable
    {
        $month = $date->startOfMonth()->addMonth();
        $day = $this->schedule_day ?? $this->first_due_on->day;

        return $month->day(min($day, $month->daysInMonth));
    }

    /** @return HasMany<InstallmentPayment, $this> */
    public function payments(): HasMany
    {
        return $this->hasMany(InstallmentPayment::class);
    }

    /** @return list<array{number: int, date: string, amount: string, status: 'posted'|'removed'|'scheduled'}> */
    public function paymentSchedule(): array
    {
        $rows = [];
        foreach ($this->payments->sortBy('number') as $payment) {
            $rows[] = [
                'number' => $payment->number,
                'date' => $payment->due_on->toDateString(),
                'amount' => $payment->amount,
                'status' => $payment->transaction_id === null ? 'removed' : 'posted',
            ];
        }

        $date = $this->next_due_on;
        for ($number = $this->posted_count + 1; $date !== null && $number <= $this->installment_count; $number++) {
            $rows[] = [
                'number' => $number,
                'date' => $date->toDateString(),
                'amount' => $this->chargeFor($number),
                'status' => 'scheduled',
            ];
            $date = $this->dateAfter($date);
        }

        return $rows;
    }

    protected function casts(): array
    {
        return [
            'interest_in_credit' => 'boolean',
            'principal_rounding' => 'decimal:2',
            'amount' => 'decimal:2',
            'installment_fee' => 'decimal:2',
            'monthly_interest' => 'decimal:2',
            'schedule_day' => 'integer',
            'last_posted_on' => 'immutable_date',
            'installment_count' => 'integer',
            'posted_count' => 'integer',
            'first_due_on' => 'immutable_date',
            'next_due_on' => 'immutable_date',
        ];
    }
}
