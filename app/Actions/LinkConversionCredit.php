<?php

declare(strict_types=1);

namespace App\Actions;

use App\Models\InstallmentPlan;
use App\Models\Transaction;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final readonly class LinkConversionCredit
{
    public function __construct(private MoveInstallmentPrincipal $move) {}

    public function handle(InstallmentPlan $plan, int $creditId, ?string $agreedDifference = null): void
    {
        DB::transaction(function () use ($plan, $creditId, $agreedDifference): void {
            $includesInterest = $agreedDifference !== null;
            $plan = InstallmentPlan::query()->lockForUpdate()->findOrFail($plan->id);
            $card = $plan->account()->lockForUpdate()->firstOrFail();
            $credit = Transaction::query()->where('user_id', $card->user_id)->lockForUpdate()->find($creditId);
            if (! $credit || $plan->conversion_credit_id !== null || $credit->transactionAccounts()->count() !== 1
                || $credit->transactionAllocations()->count() !== 1 || $plan->payments()->count() !== $plan->posted_count
                || InstallmentPlan::query()->where('conversion_credit_id', $creditId)->exists()) {
                throw ValidationException::withMessages(['conversion_credit_id' => 'Choose an unused conversion credit with one card and one allocation.']);
            }
            $expected = bcmul($includesInterest ? $plan->monthlyCharge() : $plan->amount, (string) $plan->installment_count, 2);
            $delta = bcsub($credit->transactionAccounts()->sole()->amount, $expected, 2);
            $limit = bcmul('0.01', (string) $plan->installment_count, 2);
            if (($includesInterest ? $delta !== $agreedDifference : bccomp(mb_ltrim($delta, '-'), $limit, 2) > 0) || bccomp(bcadd($plan->amount, $delta, 2), '0', 2) <= 0) {
                throw ValidationException::withMessages(['conversion_credit_id' => 'The credit does not match the scheduled amount.']);
            }
            $plan->update(['conversion_credit_id' => $creditId, 'principal_rounding' => $delta, 'interest_in_credit' => $includesInterest]);
            $this->move->handle($plan, $credit, 0);
            foreach ($plan->payments as $payment) {
                $this->move->handle($plan, $payment->transaction()->lockForUpdate()->firstOrFail(), $payment->number);
            }
        });
    }
}
