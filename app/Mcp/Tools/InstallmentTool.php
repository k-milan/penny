<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Http\Requests\StoreInstallmentPlanRequest;
use App\Models\InstallmentPlan;
use App\Models\User;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Request;

abstract class InstallmentTool extends PennyTool
{
    /** @return Builder<InstallmentPlan> */
    protected function plans(User $user): Builder
    {
        return InstallmentPlan::query()->whereHas('account', fn ($query) => $query->where('user_id', $user->id));
    }

    protected function planId(Request $request): int
    {
        /** @var array{plan_id: int|numeric-string} $data */
        $data = $request->validate(['plan_id' => ['required', 'integer', 'min:1']]);

        return (int) $data['plan_id'];
    }

    /** @param Builder<InstallmentPlan> $query */
    protected function requirePlan(Builder $query, int $id): InstallmentPlan
    {
        $plan = $query->find($id);
        if (! $plan instanceof InstallmentPlan) {
            throw ValidationException::withMessages(['plan_id' => 'Installment plan not found.']);
        }

        return $plan;
    }

    /** @param array<string, mixed> $data
     * @return array{description: string, allocation_id: int|numeric-string, amount: numeric-string, installment_count: int|numeric-string, installment_fee?: numeric-string|null, monthly_interest?: numeric-string|null, first_due_on: string}
     */
    protected function validatePlan(User $user, array $data): array
    {
        $rules = StoreInstallmentPlanRequest::rulesFor($user->id);
        foreach (['amount', 'installment_fee', 'monthly_interest'] as $field) {
            $rules[$field][] = 'string';
        }
        $validator = Validator::make($data, $rules);
        $validator->after(StoreInstallmentPlanRequest::validateTotal(...));

        /** @var array{description: string, allocation_id: int|numeric-string, amount: numeric-string, installment_count: int|numeric-string, installment_fee?: numeric-string|null, monthly_interest?: numeric-string|null, first_due_on: string} $validated */
        $validated = $validator->validate();

        return $validated;
    }

    /** @return array<string, mixed> */
    protected function planData(InstallmentPlan $plan): array
    {
        $plan->loadMissing(['account', 'allocation', 'payments']);

        return [
            'id' => $plan->id,
            'account_id' => $plan->account_id,
            'account_name' => $plan->account->name,
            'allocation_id' => $plan->allocation_id,
            'allocation_name' => $plan->allocation->name,
            'description' => $plan->description,
            'amount' => $plan->amount,
            'reserved_principal' => $plan->remainingPrincipal(),
            'conversion_credit_id' => $plan->conversion_credit_id,
            'interest_in_credit' => (bool) $plan->interest_in_credit,
            'installment_fee' => $plan->installment_fee,
            'monthly_interest' => $plan->monthly_interest,
            'monthly_charge' => $plan->monthlyCharge(),
            'installment_count' => $plan->installment_count,
            'posted_count' => $plan->posted_count,
            'first_due_on' => $plan->first_due_on->toDateString(),
            'next_due_on' => $plan->next_due_on?->toDateString(),
            'status' => $plan->next_due_on !== null ? 'active' : ($plan->posted_count === $plan->installment_count ? 'complete' : 'stopped'),
            'payments' => $plan->paymentSchedule(),
        ];
    }

    /** @return array<string, mixed> */
    protected function planSchema(JsonSchema $schema, bool $required): array
    {
        $fields = [
            'description' => $schema->string()->max(255),
            'allocation_id' => $schema->integer()->min(1),
            'amount' => $schema->string()->description('Monthly principal, as a positive decimal string.'),
            'installment_fee' => $schema->string()->description('Optional one-time fee charged with the first installment.'),
            'monthly_interest' => $schema->string()->description('Optional fixed interest amount added to each installment.'),
            'installment_count' => $schema->integer()->min(1)->max(120)->description('Total number of monthly installments, including any already posted.'),
        ];
        if ($required) {
            foreach (['description', 'allocation_id', 'amount', 'installment_count'] as $field) {
                $fields[$field]->required();
            }
        }

        return $fields;
    }
}
