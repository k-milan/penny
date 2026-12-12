<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Actions\CreateTransaction;
use App\Enums\AccountType;
use App\Models\Transaction;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;

#[Name('record_installment_payment')]
#[Description('Backfill a missing first installment on an active plan before any scheduled charges post. Creates the historical ledger transaction and links it to the plan. Keeps all future dates and increases the total installment count by one. Use only when the historical charge is missing from the ledger.')]
#[IsDestructive(false)]
final class RecordInstallmentPayment extends InstallmentTool
{
    public function handle(Request $request, CreateTransaction $createTransaction): Response
    {
        $user = $this->user($request);
        $id = $this->planId($request);
        /** @var array{date: string} $data */
        $data = $request->validate(['date' => ['required', 'date_format:Y-m-d', 'before:today']]);
        $date = CarbonImmutable::parse($data['date']);

        [$plan, $transaction] = DB::transaction(function () use ($user, $id, $date, $createTransaction): array {
            $plan = $this->requirePlan($this->plans($user)->lockForUpdate(), $id);
            $recorded = $plan->payments()->whereDate('due_on', $date)->first();
            if ($recorded?->transaction !== null) {
                return [$plan, $recorded->transaction];
            }

            if ($plan->conversion_credit_id !== null || $plan->next_due_on === null || $plan->posted_count !== 0 || $plan->installment_count >= 120
                || $date->greaterThanOrEqualTo($plan->next_due_on)
                || $plan->account->type !== AccountType::CreditCard) {
                throw ValidationException::withMessages(['plan_id' => 'Only a missing first payment before an active plan’s next date can be backfilled.']);
            }

            $charge = $plan->chargeFor(1);
            $amount = bcsub('0.00', $charge, 2);
            $existing = Transaction::query()
                ->where('user_id', $user->id)
                ->whereDate('date', $date)
                ->whereHas('transactionAccounts', fn ($lines) => $lines->where('account_id', $plan->account_id)->where('amount', $amount))
                ->exists();
            if ($existing) {
                throw ValidationException::withMessages(['date' => 'A matching card charge already exists on that date.']);
            }

            $transaction = $createTransaction->handle($user, [
                'date' => $date,
                'description' => $plan->description,
                'note' => 'Historical installment 1 of '.($plan->installment_count + 1).'.',
                'accounts' => [['account_id' => $plan->account_id, 'amount' => $amount]],
                'allocations' => [['allocation_id' => $plan->allocation_id, 'amount' => $amount]],
            ]);

            $plan->payments()->create([
                'transaction_id' => $transaction->id,
                'number' => 1,
                'due_on' => $date,
                'amount' => $charge,
            ]);
            $plan->update([
                'schedule_day' => $plan->schedule_day ?? $plan->first_due_on->day,
                'first_due_on' => $date,
                'last_posted_on' => $date,
                'posted_count' => 1,
                'installment_count' => $plan->installment_count + 1,
            ]);

            return [$plan, $transaction];
        }, attempts: 3);

        return $this->jsonResponse([
            'installment_plan' => $this->planData($plan),
            'transaction_id' => $transaction->id,
        ]);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'plan_id' => $schema->integer()->min(1)->required(),
            'date' => $schema->string()->description('The actual historical charge date, YYYY-MM-DD.')->required(),
        ];
    }
}
