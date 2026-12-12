<?php

declare(strict_types=1);

namespace App\Actions;

use App\Models\InstallmentPayment;
use App\Models\InstallmentPlan;
use App\Models\Transaction;
use Illuminate\Support\Facades\DB;
use RuntimeException;

final readonly class ReconcileCompletedConversion
{
    public function __construct(private LinkConversionCredit $link) {}

    /** @param list<int> $paymentIds */
    public function handle(int $creditId, array $paymentIds, string $fingerprint): void
    {
        DB::transaction(function () use ($creditId, $paymentIds, $fingerprint): void {
            $ids = [$creditId, ...$paymentIds];
            $entries = Transaction::query()->whereKey($ids)->lockForUpdate()->get()->keyBy('id');
            if ($entries->count() !== count($ids) || InstallmentPlan::query()->where('conversion_credit_id', $creditId)->exists()) {
                return;
            }
            $fields = [];
            foreach ($ids as $id) {
                $entry = $entries[$id];
                $account = $entry->transactionAccounts()->lockForUpdate()->first();
                $allocation = $entry->transactionAllocations()->lockForUpdate()->first();
                array_push($fields, $id, $entry->date->toDateString(), $entry->created_at->format('Y-m-d\TH:i:s'), $entry->description, $account?->account_id, $account?->amount, $allocation?->allocation_id);
            }
            if (! hash_equals($fingerprint, hash('sha256', implode('|', $fields)))) {
                return;
            }
            if (InstallmentPayment::query()->whereIn('transaction_id', $ids)->exists()) {
                throw new RuntimeException('Payment already belongs to another plan.');
            }

            $credit = $entries[$creditId];
            $line = $credit->transactionAccounts()->sole();
            $source = $credit->transactionAllocations()->sole()->allocation;
            $before = $source->balance;
            $count = count($paymentIds);
            $principal = bcdiv($line->amount, (string) $count, 2);
            $first = $entries[$paymentIds[0]];
            $plan = InstallmentPlan::query()->create([
                'account_id' => $line->account_id, 'allocation_id' => $source->id,
                'description' => $credit->description, 'amount' => $principal,
                'monthly_interest' => bcsub(bcsub('0', $first->transactionAccounts()->sole()->amount, 2), $principal, 2),
                'installment_count' => $count, 'posted_count' => $count, 'next_due_on' => null,
                'first_due_on' => $first->date, 'last_posted_on' => $entries[$paymentIds[$count - 1]]->date,
            ]);
            foreach ($paymentIds as $index => $id) {
                $payment = $entries[$id];
                $plan->payments()->create(['transaction_id' => $id, 'number' => $index + 1, 'due_on' => $payment->date,
                    'amount' => bcsub('0', $payment->transactionAccounts()->sole()->amount, 2)]);
            }
            $this->link->handle($plan, $creditId);
            if ($source->refresh()->balance !== $before) {
                throw new RuntimeException('Completed conversion did not balance.');
            }
        });
    }
}
