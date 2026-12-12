<?php

declare(strict_types=1);

namespace App\Actions;

use App\Models\Transaction;
use App\Support\TransactionLineAmounts;
use Illuminate\Support\Facades\DB;

final readonly class UpdateTransaction
{
    public function __construct(
        private AddToAccountBalance $addToAccountBalance,
        private AddToAllocationBalance $addToAllocationBalance,
        private ApplyImplicitUnallocatedFromTransactionNets $applyImplicitUnallocated,
    ) {
        //
    }

    /**
     * @param  array{
     *     date: \Carbon\CarbonInterface|string,
     *     description: string,
     *     note: string|null,
     *     bill_allocation_id?: int|null,
     *     bill_period_id?: int|null,
     *     accounts: array<int, array{account_id: int, amount: string|float|int}>,
     *     allocations: array<int, array{allocation_id: int, amount: string|float|int}>,
     * }  $data
     */
    public function handle(Transaction $transaction, array $data): Transaction
    {
        return DB::transaction(function () use ($transaction, $data): Transaction {
            $transaction = $transaction
                ->newQuery()
                ->lockForUpdate()
                ->whereKey($transaction->id)
                ->with(['transactionAccounts', 'transactionAllocations'])
                ->firstOrFail();

            if ($transaction->transactionAllocations()->whereHas('allocation', fn ($query) => $query->withoutGlobalScope('spendable')->whereNotNull('reserve_card_id'))->exists()) {
                throw \Illuminate\Validation\ValidationException::withMessages(['transaction' => 'This transaction belongs to an installment reserve.']);
            }

            foreach ($transaction->transactionAccounts as $line) {
                $lineAmount = (string) $line->amount;
                assert(is_numeric($lineAmount));
                $neg = bcsub('0.00', $lineAmount, 2);
                $this->addToAccountBalance->handle($line->account_id, $neg);
            }
            foreach ($transaction->transactionAllocations as $line) {
                $lineAmount = (string) $line->amount;
                assert(is_numeric($lineAmount));
                $neg = bcsub('0.00', $lineAmount, 2);
                $this->addToAllocationBalance->handle($line->allocation_id, $neg);
            }

            $oldAccountLines = [];
            if ($transaction->transactionAllocations()->whereHas('allocation', fn ($query) => $query->withoutGlobalScope('spendable')->whereNotNull('reserve_card_id'))->exists()) {
                throw \Illuminate\Validation\ValidationException::withMessages(['transaction' => 'This transaction belongs to an installment reserve.']);
            }

            foreach ($transaction->transactionAccounts as $line) {
                $oldAccountLines[] = ['amount' => (string) $line->amount];
            }
            $oldAllocationLines = [];
            foreach ($transaction->transactionAllocations as $line) {
                $oldAllocationLines[] = ['amount' => (string) $line->amount];
            }
            $oldNet = TransactionLineAmounts::implicitUnallocatedNet(
                $oldAccountLines,
                $oldAllocationLines
            );
            $this->applyImplicitUnallocated->applySignedNetForUser(
                (int) $transaction->user_id,
                bcsub('0.00', $oldNet, 2)
            );

            $transaction->transactionAccounts()->delete();
            $transaction->transactionAllocations()->delete();

            $transaction->update([
                'date' => $data['date'],
                'description' => $data['description'],
                'note' => $data['note'] ?? null,
                'bill_allocation_id' => $data['bill_allocation_id'] ?? null,
                'bill_period_id' => $data['bill_period_id'] ?? null,
                'bill_payment_amount' => $this->billPaymentAmount($data),
            ]);

            foreach ($data['accounts'] as $row) {
                $amount = (string) $row['amount'];
                $transaction->transactionAccounts()->create([
                    'account_id' => $row['account_id'],
                    'amount' => $amount,
                ]);
                $this->addToAccountBalance->handle($row['account_id'], $amount);
            }

            foreach ($data['allocations'] as $row) {
                $amount = (string) $row['amount'];
                $transaction->transactionAllocations()->create([
                    'allocation_id' => $row['allocation_id'],
                    'amount' => $amount,
                ]);
                $this->addToAllocationBalance->handle($row['allocation_id'], $amount);
            }

            $this->applyImplicitUnallocated->applyForUser(
                (int) $transaction->user_id,
                $data['accounts'],
                $data['allocations'],
            );

            $transaction->refresh();

            return $transaction->load(['transactionAccounts.account', 'transactionAllocations.allocation']);
        });
    }

    /**
     * @param  array{bill_allocation_id?: int|null, bill_period_id?: int|null, accounts: array<int, array{amount: string|float|int}>, allocations: array<int, array{allocation_id: int, amount: string|float|int}>}  $data
     */
    private function billPaymentAmount(array $data): ?string
    {
        $billAllocationId = $data['bill_allocation_id'] ?? null;
        if ($billAllocationId === null && ($data['bill_period_id'] ?? null) === null) {
            return null;
        }

        if ($billAllocationId !== null) {
            foreach ($data['allocations'] as $row) {
                if ($row['allocation_id'] === $billAllocationId && bccomp((string) $row['amount'], '0.00', 2) !== 0) {
                    return number_format(abs((float) $row['amount']), 2, '.', '');
                }
            }
        }

        $largest = '0.00';
        foreach (array_merge($data['accounts'], $data['allocations']) as $row) {
            $absolute = number_format(abs((float) $row['amount']), 2, '.', '');
            if (bccomp($absolute, $largest, 2) > 0) {
                $largest = $absolute;
            }
        }

        return $largest;
    }
}
