<?php

declare(strict_types=1);

use App\Actions\CreateTransaction;
use App\Actions\LinkConversionCredit;
use App\Models\InstallmentPlan;
use App\Models\Transaction;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::transaction(function (): void {
            $credit = Transaction::query()->find(2237);
            $original = Transaction::query()->find(2038);
            if (! $credit || ! $original || $original->user_id !== $credit->user_id ||
                hash('sha256', $credit->created_at->getTimestamp().'|'.$credit->description.'|'.$original->description) !== '4a3d366806285f3dac28506c58669ceba1649083473e088fdf615616778ce9f1') {
                return;
            }
            $plans = InstallmentPlan::query()->whereIn('id', [1, 2])->whereHas('account', fn ($q) => $q->where('user_id', $credit->user_id))->lockForUpdate()->get()->keyBy('id');
            if ($plans->count() !== 2 || $plans->every(fn ($plan) => $plan->conversion_credit_id !== null)) {
                return;
            }
            $purchase = $plans[1];
            $conversion = $plans[2];
            foreach ([[$purchase, 2225], [$conversion, 2239]] as [$plan,$paymentId]) {
                if ($plan->conversion_credit_id !== null || $plan->posted_count !== 1 || $plan->installment_count !== 12
                    || $plan->allocation_id !== 38 || $plan->payments()->sole()->transaction_id !== $paymentId
                    || $plan->next_due_on?->toDateString() !== '2027-01-01') {
                    throw new RuntimeException('Installment schedule changed since reconciliation.');
                }
            }
            $card = $purchase->account()->lockForUpdate()->firstOrFail();
            $amount = bcsub('0', $original->transactionAccounts()->where('account_id', $card->id)->sole()->amount, 2);
            $difference = bcsub($amount, bcmul($purchase->monthlyCharge(), (string) $purchase->installment_count, 2), 2);
            $fingerprint = hash('sha256', implode('|', [
                $credit->created_at->getTimestamp(), $card->balance, $card->id, $amount,
                $original->transactionAccounts()->where('account_id', '!=', $card->id)->sole()->amount,
                $purchase->monthlyCharge(), $conversion->account_id, $credit->transactionAccounts()->sole()->amount,
                $conversion->amount, $conversion->monthly_interest, $difference,
            ]));
            if ($fingerprint !== '557c989c7175d12357b515c942231ab788dd14448e4f02a678e82348eee88abd') {
                throw new RuntimeException('Card entries changed since reconciliation.');
            }
            $link = app(LinkConversionCredit::class);
            $link->handle($conversion, $credit->id);
            $reversal = app(CreateTransaction::class)->handle($card->user, [
                'date' => $purchase->first_due_on,
                'description' => $purchase->description.' conversion credit',
                'note' => 'Reclassifies the original card charge #'.$original->id.' including interest. Date follows the first posting. Scheduled payments exceed credit by '.mb_ltrim($difference, '-').' pending reconciliation.',
                'accounts' => [['account_id' => $card->id, 'amount' => $amount]],
                'allocations' => [['allocation_id' => $purchase->allocation_id, 'amount' => $amount]],
            ]);
            $link->handle($purchase, $reversal->id, $difference);
        });
    }

    public function down(): void
    {
        if (InstallmentPlan::query()->where('conversion_credit_id', 2237)->exists()) {
            throw new RuntimeException('Reverse the matched card reconciliation before rolling back.');
        }
    }
};
