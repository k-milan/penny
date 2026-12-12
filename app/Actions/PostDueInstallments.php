<?php

declare(strict_types=1);

namespace App\Actions;

use App\Enums\AccountType;
use App\Models\Account;
use App\Models\InstallmentPlan;
use Illuminate\Support\Facades\DB;

final readonly class PostDueInstallments
{
    public function __construct(private CreateTransaction $createTransaction, private MoveInstallmentPrincipal $move) {}

    public function handle(?int $planId = null): int
    {
        $today = today();
        $todayDate = $today->toDateString();
        $tomorrowDate = $today->addDay()->toDateString();
        $posted = 0;

        $duePlans = InstallmentPlan::query()->where('next_due_on', '<', $tomorrowDate);
        if ($planId !== null) {
            $duePlans->whereKey($planId);
        }

        foreach ($duePlans->lazyById() as $candidate) {
            $posted += DB::transaction(function () use ($candidate, $todayDate, $tomorrowDate): int {
                $plan = InstallmentPlan::query()
                    ->where('next_due_on', '<', $tomorrowDate)
                    ->lockForUpdate()
                    ->find($candidate->id);

                if ($plan === null) {
                    return 0;
                }

                $account = Account::query()->lockForUpdate()->findOrFail($plan->account_id);
                if ($account->type !== AccountType::CreditCard) {
                    return 0;
                }

                $user = $account->user;
                $count = 0;

                while ($plan->next_due_on !== null && $plan->next_due_on->toDateString() <= $todayDate) {
                    $number = $plan->posted_count + 1;
                    $fee = $number === 1 ? $plan->installment_fee : '0.00';
                    $charge = $plan->chargeFor($number);
                    $amount = bcsub('0.00', $charge, 2);
                    $note = "Scheduled installment {$number} of {$plan->installment_count}.";
                    if ($fee !== '0.00' || $plan->monthly_interest !== '0.00') {
                        $note .= " Principal: {$plan->principalFor($number)}. Interest: {$plan->monthly_interest}. Installment fee: {$fee}.";
                    }

                    $transaction = $this->createTransaction->handle($user, [
                        'date' => $plan->next_due_on,
                        'description' => $plan->description,
                        'note' => $note,
                        'accounts' => [['account_id' => $plan->account_id, 'amount' => $amount]],
                        'allocations' => [['allocation_id' => $plan->allocation_id, 'amount' => $amount]],
                    ]);
                    if ($plan->conversion_credit_id !== null) {
                        $this->move->handle($plan, $transaction, $number);
                    }
                    $plan->payments()->create([
                        'transaction_id' => $transaction->id,
                        'number' => $number,
                        'due_on' => $plan->next_due_on,
                        'amount' => $charge,
                    ]);
                    $plan->update([
                        'posted_count' => $number,
                        'last_posted_on' => $plan->next_due_on,
                        'next_due_on' => $number < $plan->installment_count
                            ? $plan->dateAfter($plan->next_due_on)
                            : null,
                    ]);
                    $count++;
                }

                return $count;
            }, attempts: 3);
        }

        return $posted;
    }
}
