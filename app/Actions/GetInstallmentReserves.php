<?php

declare(strict_types=1);

namespace App\Actions;

use App\Models\Allocation;
use App\Models\InstallmentPlan;
use App\Models\User;

final readonly class GetInstallmentReserves
{
    /** @return list<array<string,mixed>> */
    public function handle(User $user): array
    {
        $cards = [];
        $plans = InstallmentPlan::query()->whereNotNull('next_due_on')
            ->whereHas('account', fn ($query) => $query->where('user_id', $user->id))
            ->with('account:id,name')->orderBy('id')->get();

        foreach ($plans as $plan) {
            $id = $plan->account_id;
            $principal = $plan->remainingPrincipal();
            $cards[$id] ??= ['account_id' => $id, 'name' => $plan->account->name, 'balance' => '0.00', 'plans' => []];
            $cards[$id]['balance'] = bcadd($cards[$id]['balance'], $principal, 2);
            $cards[$id]['plans'][] = ['id' => $plan->id, 'description' => $plan->description, 'principal' => $principal, 'difference' => $plan->interest_in_credit ? $plan->principal_rounding : '0.00'];
        }

        $reserves = Allocation::withoutGlobalScope('spendable')->where('user_id', $user->id)
            ->whereNotNull('reserve_card_id')->with(['transactionAllocations.transaction', 'reserveCard'])->get();
        foreach ($reserves as $reserve) {
            $id = $reserve->reserve_card_id;
            $cards[$id] ??= ['account_id' => $id, 'name' => $reserve->reserveCard->name, 'balance' => '0.00', 'plans' => []];
            $cards[$id]['history'] = $reserve->transactionAllocations->sortByDesc(fn ($line) => [$line->transaction->date->toDateString(), $line->transaction_id])->map(fn ($line) => [
                'id' => $line->transaction_id, 'description' => $line->transaction->description,
                'date' => $line->transaction->date->toDateString(), 'amount' => $line->amount,
            ])->values()->all();
            $cards[$id]['ledger_balance'] = $reserve->balance;
            $cards[$id]['reserve_id'] = $reserve->id;
            if ($cards[$id]['plans'] === []) {
                $cards[$id]['balance'] = $reserve->balance;
            }
        }

        return array_values($cards);
    }
}
