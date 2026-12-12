<?php

declare(strict_types=1);

namespace App\Mcp\Tools;

use App\Models\InstallmentPlan;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;

#[Name('edit_installment_plan')]
#[Description('Edit an active installment plan. Omitted fields stay as entered. Changes apply to future postings only. Changing the next due date shifts the remaining monthly schedule.')]
#[IsDestructive]
final class EditInstallmentPlan extends InstallmentTool
{
    public function handle(Request $request): Response
    {
        $user = $this->user($request);
        $id = $this->planId($request);
        /** @var array<string, mixed> $changes */
        $changes = $request->only(['description', 'allocation_id', 'amount', 'installment_fee', 'monthly_interest', 'installment_count', 'next_due_on']);

        $plan = DB::transaction(function () use ($user, $id, $changes): InstallmentPlan {
            $plan = $this->requirePlan($this->plans($user)->lockForUpdate(), $id);
            if ($plan->next_due_on === null) {
                throw ValidationException::withMessages(['plan_id' => 'This installment plan is no longer active.']);
            }

            if ($plan->conversion_credit_id !== null && array_diff(array_keys($changes), ['next_due_on', 'description']) !== []) {
                throw ValidationException::withMessages(['plan_id' => 'Only the description and schedule dates of linked conversions can be edited.']);
            }

            $validated = $this->validatePlan($user, [
                'description' => $plan->description,
                'allocation_id' => $plan->allocation_id,
                'amount' => $plan->amount,
                'installment_fee' => $plan->installment_fee,
                'monthly_interest' => $plan->monthly_interest,
                'installment_count' => $plan->installment_count,
                ...$changes,
                'first_due_on' => array_key_exists('next_due_on', $changes) ? $changes['next_due_on'] : today()->toDateString(),
            ]);
            $fee = $validated['installment_fee'] ?? '0.00';
            if ($plan->posted_count > 0 && bccomp($fee, $plan->installment_fee, 2) !== 0) {
                throw ValidationException::withMessages(['installment_fee' => 'The first installment has already posted.']);
            }
            if ($validated['installment_count'] <= $plan->posted_count) {
                throw ValidationException::withMessages(['installment_count' => 'Keep at least one remaining installment.']);
            }

            $updates = array_intersect_key($validated, $changes);
            foreach (['installment_fee', 'monthly_interest'] as $field) {
                if (array_key_exists($field, $updates)) {
                    $updates[$field] ??= '0.00';
                }
            }

            if (array_key_exists('next_due_on', $changes)) {
                $date = CarbonImmutable::parse($validated['first_due_on']);
                $lastPosted = $plan->last_posted_on;
                if ($lastPosted === null && $plan->posted_count > 0) {
                    $lastPosted = $plan->first_due_on->addMonthsNoOverflow($plan->posted_count - 1);
                }
                if ($lastPosted !== null && $date->lessThanOrEqualTo($lastPosted)) {
                    throw ValidationException::withMessages(['next_due_on' => 'Choose a date after the last posted charge.']);
                }

                $updates['next_due_on'] = $date;
                $updates['schedule_day'] = $date->day;
                if ($plan->posted_count === 0) {
                    $updates['first_due_on'] = $date;
                }
            }

            $plan->update($updates);

            return $plan;
        }, attempts: 3);

        return $this->jsonResponse(['installment_plan' => $this->planData($plan)]);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'plan_id' => $schema->integer()->min(1)->required(),
            'next_due_on' => $schema->string()->description('Next posting date, YYYY-MM-DD. Later installments use the same day of the month.'),
            ...$this->planSchema($schema, false),
        ];
    }
}
