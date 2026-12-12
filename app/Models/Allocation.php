<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\AllocationType;
use App\Models\Concerns\ForCurrentUser;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property-read \Illuminate\Database\Eloquent\Collection<int, InstallmentPlan> $activeInstallments
 * @property-read int $id
 * @property-read int|null $reserve_card_id
 * @property-read Account|null $reserveCard
 * @property-read int $user_id
 * @property-read string $name
 * @property-read AllocationType $type
 * @property-read CarbonInterface|null $due_date
 * @property-read int|null $due_day
 * @property-read string|null $goal_amount
 * @property-read string $balance
 * @property-read bool $is_unallocated
 * @property-read bool $is_pinned
 * @property-read CarbonInterface $created_at
 * @property-read CarbonInterface $updated_at
 * @property-read User $user
 * @property-read \Illuminate\Database\Eloquent\Collection<int, TransactionAllocation> $transactionAllocations
 * @property-read \Illuminate\Database\Eloquent\Collection<int, BillPeriod> $billPeriods
 */
final class Allocation extends Model
{
    use ForCurrentUser;

    protected $with = ['activeInstallments'];

    protected $hidden = ['activeInstallments'];

    /** @return BelongsTo<Account, $this> */
    public function reserveCard(): BelongsTo
    {
        return $this->belongsTo(Account::class, 'reserve_card_id');
    }

    /** @return HasMany<InstallmentPlan, $this> */
    public function activeInstallments(): HasMany
    {
        return $this->hasMany(InstallmentPlan::class)->whereNotNull('next_due_on')->whereNull('conversion_credit_id')
            ->select(['id', 'allocation_id', 'amount', 'posted_count', 'installment_count', 'next_due_on', 'interest_in_credit', 'principal_rounding', 'monthly_interest']);
    }

    public function reservedPrincipal(): string
    {
        $total = '0.00';
        foreach ($this->activeInstallments as $plan) {
            $total = bcadd($total, $plan->remainingPrincipal(), 2);
        }

        return $total;
    }

    public function availableBalance(): string
    {
        return bcsub($this->balance, $this->reservedPrincipal(), 2);
    }

    /**
     * @return array<string, string>
     */
    public function casts(): array
    {
        return [
            'id' => 'integer',
            'user_id' => 'integer',
            'name' => 'string',
            'type' => AllocationType::class,
            'due_date' => 'date',
            'due_day' => 'integer',
            'goal_amount' => 'decimal:2',
            'balance' => 'decimal:2',
            'is_unallocated' => 'bool',
            'is_pinned' => 'bool',
            'created_at' => 'datetime',
            'updated_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * @return HasMany<TransactionAllocation, $this>
     */
    public function transactionAllocations(): HasMany
    {
        return $this->hasMany(TransactionAllocation::class);
    }

    /**
     * @return HasMany<BillPeriod, $this>
     */
    public function billPeriods(): HasMany
    {
        return $this->hasMany(BillPeriod::class);
    }

    protected static function booted(): void
    {
        self::addGlobalScope('spendable', function (\Illuminate\Database\Eloquent\Builder $query): void {
            $query->whereNull('allocations.reserve_card_id');
        });
    }
}
