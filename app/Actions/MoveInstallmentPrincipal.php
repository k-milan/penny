<?php

declare(strict_types=1);

namespace App\Actions;

use App\Models\Allocation;
use App\Models\InstallmentPlan;
use App\Models\Transaction;
use Illuminate\Validation\ValidationException;

final readonly class MoveInstallmentPrincipal
{
    public function __construct(private AddToAllocationBalance $balances) {}

    public function handle(InstallmentPlan $plan, Transaction $transaction, int $number): void
    {
        $card = $plan->account;
        $source = $transaction->transactionAllocations()->lockForUpdate()->sole();
        $cardLine = $transaction->transactionAccounts()->sole();
        $credit = $number === 0;
        $amount = $credit ? $source->amount : bcsub('0', $plan->interest_in_credit ? $plan->monthlyCharge() : $plan->principalFor($number), 2);

        if ($transaction->user_id !== $card->user_id || $cardLine->account_id !== $card->id
            || $source->allocation_id !== $plan->allocation_id || $cardLine->amount !== $source->amount
            || ($credit ? bccomp($amount, '0', 2) <= 0 : bccomp($source->amount, $amount, 2) > 0)
            || $transaction->bill_allocation_id !== null || $transaction->billSplit()->exists()) {
            throw ValidationException::withMessages(['conversion_credit_id' => 'The transaction does not match the plan card and allocation.']);
        }

        $reserve = Allocation::withoutGlobalScope('spendable')->lockForUpdate()->firstOrCreate(
            ['reserve_card_id' => $card->id, 'user_id' => $card->user_id],
            ['name' => mb_substr($card->name, 0, 230).' installment reserve', 'type' => 'installment_reserve', 'balance' => '0.00']
        );
        $rest = bcsub($source->amount, $amount, 2);
        $this->balances->handle($source->allocation_id, bcsub('0', $amount, 2));
        $reserve->update(['balance' => bcadd($reserve->balance, $amount, 2)]);
        if ($rest === '0.00') {
            $source->update(['allocation_id' => $reserve->id]);
        } else {
            $source->update(['amount' => $rest]);
            $transaction->transactionAllocations()->create(['allocation_id' => $reserve->id, 'amount' => $amount]);
        }
    }
}
