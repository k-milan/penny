<?php

declare(strict_types=1);

namespace App\Actions;

use App\Models\InstallmentPlan;
use App\Models\User;

final readonly class GetInstallmentReserves
{
    /** @return list<array{account_id:int, name:string, balance:string, plans:list<array{id:int,description:string,principal:string}>}> */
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
            $cards[$id]['plans'][] = ['id' => $plan->id, 'description' => $plan->description, 'principal' => $principal];
        }

        return array_values($cards);
    }
}
